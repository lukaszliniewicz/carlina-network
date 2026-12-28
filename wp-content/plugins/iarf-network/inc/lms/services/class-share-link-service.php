<?php
/**
 * Making, listing and ending share links.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Who may share what, and the links they have made.
 */
final class IARF_LMS_Share_Link_Service {
	const DAYS             = array( 7, 30, 90, 365 );
	const DEFAULT_DAYS     = 30;
	const SPEAKER_MAX_DAYS = 90;
	const MAX_ACTIVE       = 30;

	/** Course staff who may share; graders, assistants and analysts may not. */
	const STAFF_ROLES = array( 'course_manager', 'instructor' );

	/** Public roles of someone who gives a session, as against those who help or attend. */
	const SPEAKER_ROLES = array( 'instructor', 'speaker', 'leader', 'facilitator', 'host', 'moderator' );

	/**
	 * What a person may share in a course.
	 *
	 * @param object|null $course  Course row.
	 * @param int         $user_id Person.
	 * @return array{whole:bool,units:int[],live:bool,manage:bool}
	 */
	public static function rights( $course, $user_id ) {
		$none      = array(
			'whole'  => false,
			'units'  => array(),
			'live'   => false,
			'manage' => false,
		);
		$user_id   = (int) $user_id;
		$course_id = (int) ( $course->id ?? 0 );
		if ( $course_id < 1 || $user_id < 1 || ! IARF_Session_Cookie_Rule::approved( $user_id ) ) {
			return $none;
		}
		if ( IARF_LMS_Access_Policy::can_manage( $course, $user_id ) ) {
			return array(
				'whole'  => true,
				'units'  => array(),
				'live'   => true,
				'manage' => true,
			);
		}
		$staff = ( new IARF_LMS_Course_Staff_Repository() )->get( $course_id, $user_id, true );
		if ( $staff && in_array( $staff['role'] ?? '', self::STAFF_ROLES, true ) ) {
			return array_merge(
				$none,
				array(
					'whole' => true,
					'live'  => true,
				)
			);
		}
		$units = self::speaker_units( $course_id, $user_id );
		return array_merge(
			$none,
			array(
				'whole' => in_array( 0, $units, true ),
				'units' => array_values( array_filter( $units ) ),
			)
		);
	}

	/**
	 * Whether a person may share this session (0 = the whole item), with or without its live meeting.
	 *
	 * @param object|null $course       Course row.
	 * @param int         $user_id      Person.
	 * @param int         $unit_id      Session, or 0.
	 * @param bool        $include_live Whether visitors may join live meetings.
	 * @return bool
	 */
	public static function may_share( $course, $user_id, $unit_id, $include_live = false ) {
		$rights = self::rights( $course, $user_id );
		return ( $rights['live'] || ! $include_live )
			&& ( $rights['whole'] || ( $unit_id > 0 && in_array( (int) $unit_id, $rights['units'], true ) ) );
	}

	/**
	 * Active links: all of them for a manager, otherwise the person's own.
	 *
	 * @param object $course  Course row.
	 * @param int    $user_id Person.
	 * @return array|WP_Error
	 */
	public static function list_links( $course, $user_id ) {
		global $wpdb;
		$rights = self::rights( $course, $user_id );
		$sql    = 'SELECT * FROM %i WHERE course_id = %d AND revoked_at IS NULL AND expires_at > %s';
		$args   = array( IARF_LMS_Share_Link_Schema::table(), (int) $course->id, gmdate( 'Y-m-d H:i:s' ) );
		if ( ! $rights['manage'] ) {
			$sql   .= ' AND created_by = %d';
			$args[] = (int) $user_id;
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed text with placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY id DESC LIMIT 100', $args ) );
		if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'share_links_unavailable', __( 'The links could not be read. Please try again.', 'iarf-network' ), array( 'status' => 503 ) );
		}
		return array_map(
			static function ( $link ) use ( $course, $user_id ) {
				return self::present( $link, $course, $user_id );
			},
			$rows
		);
	}

	/**
	 * Make a link.
	 *
	 * @param object $course  Course row.
	 * @param int    $user_id Maker.
	 * @param array  $input   Keys unit_id, days, include_live and note.
	 * @return array|WP_Error
	 */
	public static function create( $course, $user_id, array $input ) {
		global $wpdb;
		$course_id = (int) $course->id;
		$unit_id   = max( 0, (int) ( $input['unit_id'] ?? 0 ) );
		$days      = (int) ( $input['days'] ?? self::DEFAULT_DAYS );
		$live      = ! empty( $input['include_live'] );
		if ( ! self::may_share( $course, $user_id, $unit_id, $live ) ) {
			return new WP_Error( 'share_link_forbidden', __( 'You cannot make this kind of link here.', 'iarf-network' ), array( 'status' => 403 ) );
		}
		if ( ! in_array( $days, self::DAYS, true ) || ( $days > self::SPEAKER_MAX_DAYS && ! self::rights( $course, $user_id )['live'] ) ) {
			return new WP_Error( 'share_link_days_invalid', __( 'Please choose one of the listed end dates.', 'iarf-network' ), array( 'status' => 400 ) );
		}
		if ( ! self::is_published_unit( $course, $unit_id ) ) {
			return new WP_Error( 'share_link_not_published', __( 'Only published content can be shared. Please publish it first.', 'iarf-network' ), array( 'status' => 409 ) );
		}
		$table = IARF_LMS_Share_Link_Schema::table();
		$now   = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A current count.
		$active = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND revoked_at IS NULL AND expires_at > %s', $table, $course_id, gmdate( 'Y-m-d H:i:s', $now ) ) );
		if ( $active >= self::MAX_ACTIVE ) {
			return new WP_Error( 'share_link_limit', __( 'There are too many active links here. Please end one you no longer need.', 'iarf-network' ), array( 'status' => 409 ) );
		}
		$row = array(
			'course_id'    => $course_id,
			'syllabus_id'  => $unit_id,
			'selector'     => IARF_LMS_Share_Access::new_selector(),
			'include_live' => $live ? 1 : 0,
			'note'         => mb_substr( sanitize_text_field( (string) ( $input['note'] ?? '' ) ), 0, 190 ),
			'created_by'   => (int) $user_id,
			'created_at'   => gmdate( 'Y-m-d H:i:s', $now ),
			'expires_at'   => gmdate( 'Y-m-d H:i:s', $now + $days * DAY_IN_SECONDS ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Own table.
		if ( false === $wpdb->insert( $table, $row ) || (int) $wpdb->insert_id < 1 ) {
			return new WP_Error( 'share_link_not_saved', __( 'The link could not be made. Please try again.', 'iarf-network' ), array( 'status' => 503 ) );
		}
		$row['id']             = (int) $wpdb->insert_id;
		$row['open_count']     = 0;
		$row['last_opened_at'] = null;
		IARF_LMS_Learning_Audit_Service::record( 'share_link_created', $course_id, 'share_link', $row['id'], array( 'to' => $row['expires_at'] ), '', null, null, (int) $user_id );
		return self::present( (object) $row, $course, $user_id );
	}

	/**
	 * End a link: its maker, or anyone who manages the course.
	 *
	 * @param object $course  Course row.
	 * @param int    $user_id Person.
	 * @param int    $link_id Link.
	 * @return array|WP_Error
	 */
	public static function end( $course, $user_id, $link_id ) {
		global $wpdb;
		$sql  = 'UPDATE %i SET revoked_at = %s, revoked_by = %d WHERE id = %d AND course_id = %d AND revoked_at IS NULL';
		$args = array( IARF_LMS_Share_Link_Schema::table(), gmdate( 'Y-m-d H:i:s' ), (int) $user_id, (int) $link_id, (int) $course->id );
		if ( ! self::rights( $course, $user_id )['manage'] ) {
			$sql   .= ' AND created_by = %d';
			$args[] = (int) $user_id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed text with placeholders only.
		$ended = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		if ( false === $ended ) {
			return new WP_Error( 'share_link_not_ended', __( 'The link could not be ended. Please try again.', 'iarf-network' ), array( 'status' => 503 ) );
		}
		if ( 0 === $ended ) {
			return new WP_Error( 'share_link_not_found', __( 'That link is no longer active.', 'iarf-network' ), array( 'status' => 404 ) );
		}
		IARF_LMS_Share_Access::reset();
		IARF_LMS_Learning_Audit_Service::record( 'share_link_ended', (int) $course->id, 'share_link', (int) $link_id, array(), '', null, null, (int) $user_id );
		return array(
			'id'    => (int) $link_id,
			'ended' => true,
		);
	}

	/**
	 * Sessions this person gives: unit ids, with 0 for the whole item.
	 *
	 * The Library author record names the account. A time slot counts as its session.
	 *
	 * @param int $course_id Course id.
	 * @param int $user_id   Person.
	 * @return int[]
	 */
	private static function speaker_units( $course_id, $user_id ) {
		// Credits point at the Library's authors; without the Library there is no such table.
		if ( ! IARF_LMS_Connections::library() ) {
			return array();
		}
		global $wpdb;
		$roles   = implode( ',', array_fill( 0, count( self::SPEAKER_ROLES ), '%s' ) );
		$authors = $wpdb->prefix . 'free_library_authors';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per role; the current assignment decides.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT 0 AS unit_id FROM %i r INNER JOIN %i a ON a.id = r.library_author_id
				 WHERE r.course_id = %d AND a.network_user_id = %d AND a.author_type = 'network' AND r.role IN ({$roles})
				 UNION
				 SELECT IF(s.parent_id > 0, s.parent_id, s.id) FROM %i r INNER JOIN %i a ON a.id = r.library_author_id
				 INNER JOIN %i s ON s.id = r.syllabus_id AND s.course_id = r.course_id
				 WHERE r.course_id = %d AND a.network_user_id = %d AND a.author_type = 'network' AND r.role IN ({$roles})",
				array_merge(
					array( $wpdb->prefix . 'iarf_lms_course_contributors', $authors, $course_id, $user_id ),
					self::SPEAKER_ROLES,
					array( $wpdb->prefix . 'iarf_lms_syllabus_contributors', $authors, $wpdb->prefix . 'iarf_lms_syllabus', $course_id, $user_id ),
					self::SPEAKER_ROLES
				)
			)
		);
		// phpcs:enable
		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Whether the course, and the session if one is named, is published.
	 *
	 * @param object $course  Course row.
	 * @param int    $unit_id Session, or 0.
	 * @return bool
	 */
	private static function is_published_unit( $course, $unit_id ) {
		if ( ! IARF_LMS_Access_Policy::is_published_lifecycle( $course ) ) {
			return false;
		}
		$snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course->id );
		if ( ! is_array( $snapshot ) || empty( $snapshot['course'] ) ) {
			return false;
		}
		$units = IARF_LMS_Unit_Progression::unit_map( (array) ( $snapshot['syllabus'] ?? array() ) );
		return 0 === $unit_id || ( $units[ $unit_id ] ?? 0 ) === $unit_id;
	}

	/**
	 * One link as its maker or a manager sees it.
	 *
	 * @param object $link    Link row.
	 * @param object $course  Course row.
	 * @param int    $user_id Reader.
	 * @return array
	 */
	private static function present( $link, $course, $user_id ) {
		$maker = get_userdata( (int) $link->created_by );
		return array(
			'id'             => (int) $link->id,
			'token'          => IARF_LMS_Share_Access::token( $link ),
			'unit_id'        => (int) $link->syllabus_id,
			'include_live'   => ! empty( $link->include_live ),
			'note'           => (string) $link->note,
			'created_by'     => $maker ? $maker->display_name : '',
			'own'            => (int) $link->created_by === (int) $user_id,
			// False when its maker may no longer share this: the link has stopped.
			'works'          => self::may_share( $course, (int) $link->created_by, (int) $link->syllabus_id, ! empty( $link->include_live ) ),
			'created_at'     => IARF_LMS_Share_Grant::instant( $link->created_at ),
			'expires_at'     => IARF_LMS_Share_Grant::instant( $link->expires_at ),
			'open_count'     => (int) $link->open_count,
			'last_opened_at' => $link->last_opened_at ? IARF_LMS_Share_Grant::instant( $link->last_opened_at ) : null,
		);
	}
}
