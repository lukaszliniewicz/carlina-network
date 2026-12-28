<?php
/**
 * Share links: the token, the visitor's cookie, and what they open.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the links a visitor has opened and says what they still allow.
 *
 * A link is an address with the token in its fragment, which browsers never
 * send. The page posts the token once and gets it back as a cookie the page's
 * scripts cannot read, because a video, a caption file or an image can carry
 * nothing else. The database holds only the selector: the rest of the token is
 * a MAC, so a copy of the table opens nothing, and the person who made a link
 * can still copy it again.
 *
 * Every read looks the link up afresh. It stops working at once when it is
 * ended, when it runs out, when the site switch goes off, and when the person
 * who made it could no longer make it.
 */
final class IARF_LMS_Share_Access {
	const OPTION = 'iarf_lms_share_links_enabled';
	const COOKIE = 'iarf_lms_share';

	/** Links one browser holds at a time; the oldest goes first. */
	const MAX_TOKENS = 5;

	/** As long as the longest link: the page says until when, and every read asks again. */
	const COOKIE_DAYS = 365;

	/**
	 * Live links by course, for this request.
	 *
	 * @var array<int,object[]>
	 */
	private static $links = array();

	/**
	 * Whether login-free links are switched on and their table is there.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return '1' === (string) get_option( self::OPTION, '0' )
			&& class_exists( 'IARF_LMS_Share_Link_Schema' )
			&& IARF_LMS_Share_Link_Schema::ready();
	}

	/**
	 * A new selector: 16 characters, 96 random bits.
	 *
	 * @return string
	 */
	public static function new_selector() {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe text for random bytes.
		return strtr( base64_encode( random_bytes( 12 ) ), '+/', '-_' );
	}

	/**
	 * The token of a stored link.
	 *
	 * @param object $link Link row.
	 * @return string
	 */
	public static function token( $link ) {
		$message = implode( '|', array( 'iarf-lms-share-v1', $link->selector, (int) $link->id, (int) $link->course_id, (int) $link->syllabus_id ) );
		return $link->selector . substr( hash_hmac( 'sha256', $message, wp_salt( 'auth' ) ), 0, 32 );
	}

	/**
	 * Open a link: remember it in this browser and say where it leads.
	 *
	 * @param mixed $token Token from the address.
	 * @return array{course_id:int,unit_id:int,expires_at:string}|WP_Error
	 */
	public static function open( $token ) {
		$token = is_string( $token ) ? $token : '';
		$link  = self::enabled() ? current( self::live_links( array( $token ) ) ) : false;
		if ( ! $link ) {
			// One answer for every reason: a stranger learns nothing about old links.
			return new WP_Error( 'share_link_closed', __( 'This link no longer works. Please ask the person who sent it for a new one.', 'iarf-network' ), array( 'status' => 404 ) );
		}
		$held = self::cookie_tokens();
		if ( ! in_array( $token, $held, true ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A counter on one row.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET open_count = open_count + 1, last_opened_at = %s WHERE id = %d', IARF_LMS_Share_Link_Schema::table(), gmdate( 'Y-m-d H:i:s' ), (int) $link->id ) );
		}
		self::remember( array_slice( array_unique( array_merge( array( $token ), $held ) ), 0, self::MAX_TOKENS ) );
		return array(
			'course_id'  => (int) $link->course_id,
			'unit_id'    => (int) $link->syllabus_id,
			'expires_at' => IARF_LMS_Share_Grant::instant( $link->expires_at ),
		);
	}

	/**
	 * What this visitor's links open in a course's published snapshot.
	 *
	 * @param mixed      $course_id Course id.
	 * @param array|null $snapshot  Its published snapshot. Without one, nothing is shared.
	 * @return IARF_LMS_Share_Grant|null
	 */
	public static function grant_for( $course_id, $snapshot ) {
		$links = self::links_for( (int) $course_id );
		return $links ? IARF_LMS_Share_Grant::over( $links, $snapshot ) : null;
	}

	/**
	 * Whether this visitor holds any working link to a course.
	 *
	 * For the outer checks only (the route policy, a text's figure): what
	 * exactly is open is always decided against the published snapshot.
	 *
	 * @param mixed $course_id Course id.
	 * @return bool
	 */
	public static function holds_link( $course_id ) {
		return array() !== self::links_for( (int) $course_id );
	}

	/**
	 * Of the files these tracks use, those the Library keeps for its members.
	 *
	 * A course's own files go with the course. A work in the Library's catalogue
	 * keeps its own rule, which the Library applies when the file is asked for;
	 * knowing it here keeps the page from offering a download that will refuse.
	 *
	 * @param array $tracks Media tracks.
	 * @return int[] Version ids closed to this visitor.
	 */
	public static function members_only_versions( array $tracks ) {
		$ids = array();
		foreach ( $tracks as $track ) {
			foreach ( (array) ( ( (array) $track )['sources'] ?? array() ) as $source ) {
				$id = (int) ( ( (array) $source )['library_version_id'] ?? 0 );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}
		if ( ! $ids || ! class_exists( 'Free_Library_LMS_Projection_Classifier' ) || ! class_exists( 'Free_Library_Policy_Service' ) ) {
			return array();
		}
		global $wpdb;
		$places = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id; the current access rule decides.
		$items  = $wpdb->get_results( $wpdb->prepare( "SELECT v.id AS share_version_id, i.* FROM %i v INNER JOIN %i i ON i.id = v.item_id WHERE v.id IN ({$places})", array_merge( array( $wpdb->prefix . 'free_library_item_versions', $wpdb->prefix . 'free_library_items' ), array_values( $ids ) ) ) );
		$closed = array();
		foreach ( (array) $items as $item ) {
			$kind = Free_Library_LMS_Projection_Classifier::classify( $item )['kind'] ?? '';
			if ( 'owned' !== $kind && true !== ( Free_Library_Policy_Service::decide_item_content_download( $item )['allowed'] ?? null ) ) {
				$closed[] = (int) $item->share_version_id;
			}
		}
		return $closed;
	}

	/**
	 * Forget what this request has read (tests, and after a link changes).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$links = array();
	}

	/**
	 * Working links of one course among those the visitor holds.
	 *
	 * @param int $course_id Course id.
	 * @return object[]
	 */
	private static function links_for( $course_id ) {
		if ( $course_id < 1 || ! self::enabled() ) {
			return array();
		}
		if ( ! isset( self::$links[ $course_id ] ) ) {
			self::$links[ $course_id ] = array_values(
				array_filter(
					self::live_links( self::cookie_tokens() ),
					static function ( $link ) use ( $course_id ) {
						return (int) $link->course_id === $course_id;
					}
				)
			);
		}
		return self::$links[ $course_id ];
	}

	/**
	 * The links behind these tokens that work now.
	 *
	 * @param string[] $tokens Tokens.
	 * @return object[]
	 */
	private static function live_links( array $tokens ) {
		$by_selector = array();
		foreach ( $tokens as $token ) {
			if ( preg_match( '/\A[A-Za-z0-9_-]{16}[a-f0-9]{32}\z/', $token ) ) {
				$by_selector[ substr( $token, 0, 16 ) ] = $token;
			}
		}
		if ( ! $by_selector ) {
			return array();
		}
		global $wpdb;
		$places = implode( ',', array_fill( 0, count( $by_selector ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per selector; an ended link must stop at once, so nothing is cached.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE selector IN ({$places}) AND revoked_at IS NULL AND expires_at > %s",
				array_merge( array( IARF_LMS_Share_Link_Schema::table() ), array_map( 'strval', array_keys( $by_selector ) ), array( gmdate( 'Y-m-d H:i:s' ) ) )
			)
		);
		// phpcs:enable
		$live = array();
		foreach ( (array) $rows as $link ) {
			if ( ! hash_equals( self::token( $link ), $by_selector[ $link->selector ] ?? '' ) ) {
				continue;
			}
			$course = IARF_LMS_Access_Policy::course( (int) $link->course_id );
			if ( IARF_LMS_Access_Policy::is_published_lifecycle( $course ) && IARF_LMS_Share_Link_Service::may_share( $course, (int) $link->created_by, (int) $link->syllabus_id, ! empty( $link->include_live ) ) ) {
				$live[] = $link;
			}
		}
		return $live;
	}

	/**
	 * Tokens in the visitor's cookie, newest first.
	 *
	 * @return string[]
	 */
	private static function cookie_tokens() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each token is matched against its exact form before use.
		$value = isset( $_COOKIE[ self::COOKIE ] ) ? wp_unslash( $_COOKIE[ self::COOKIE ] ) : '';
		return is_string( $value ) && '' !== $value ? array_slice( explode( '.', $value ), 0, self::MAX_TOKENS ) : array();
	}

	/**
	 * Keep these tokens in the visitor's browser.
	 *
	 * @param string[] $tokens Tokens, newest first.
	 * @return void
	 */
	private static function remember( array $tokens ) {
		$value = implode( '.', $tokens );
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				$value,
				array(
					'expires'  => time() + self::COOKIE_DAYS * DAY_IN_SECONDS,
					'path'     => '/',
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Lax',
				)
			);
		}
		$_COOKIE[ self::COOKIE ] = $value;
		self::reset();
	}
}
