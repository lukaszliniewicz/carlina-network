<?php
/**
 * Records course audience events and keeps monthly people markers.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-audience-published-course.php';
require_once __DIR__ . '/class-audience-store.php';

/**
 * Validates, authorizes and writes audience events.
 *
 * Nothing is kept that names a visitor. Members are counted once per object,
 * metric and month with a monthly HMAC marker; the marker is replaced by the
 * plain totals when the month's key is removed.
 */
final class IARF_Audience_Recorder {
	const OPTION = 'iarf_audience_enabled';

	/** Accepted client object types and the metrics each may send. */
	const METRICS = array(
		'course'   => array( 'open' ),
		'session'  => array( 'open' ),
		'text'     => array( 'open' ),
		'resource' => array( 'open' ),
		'video'    => array( 'start', 'reached_25', 'reached_50', 'reached_75', 'finished' ),
	);

	/**
	 * Whether audience statistics are switched on and the schema is ready.
	 *
	 * @return bool
	 */
	public static function enabled() {
		if ( ! IARF_Audience_Schema::ready() ) {
			return false;
		}
		if ( '0' === (string) get_option( self::OPTION, '1' ) ) {
			return false;
		}
		/**
		 * Lets code switch audience statistics off while the saved option has them on.
		 * Return false to stop recording.
		 */
		return (bool) apply_filters( 'iarf_audience_enabled', true );
	}

	/**
	 * Forget month keys cached in this request (tests and after purge).
	 *
	 * @return void
	 */
	public static function reset() {
		IARF_Audience_Store::reset();
	}

	/**
	 * Whether the request's user agent is a known crawler.
	 *
	 * @return bool
	 */
	public static function is_crawler() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.NotUnslashed -- Only matched against a crawler pattern after unslashing.
		$raw   = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] )
			? $_SERVER['HTTP_USER_AGENT']
			: '';
		$agent = function_exists( 'wp_unslash' ) ? (string) wp_unslash( $raw ) : $raw;
		$agent = trim( $agent );
		if ( '' === $agent ) {
			return false;
		}
		return 1 === preg_match(
			'/bot|crawler|spider|slurp|bingpreview|facebookexternalhit|embedly|quora link preview|pinterest|google-structured-data|mediapartners-google|adsbot-google|apis-google|feedfetcher|google-inspectiontool|yandex|baiduspider|duckduckbot|twitterbot|linkedinbot|slackbot|discordbot|telegrambot|whatsapp|skypeuripreview|applebot|semrush|ahrefs|mj12bot|dotbot|petalbot|bytespider|ia_archiver/i',
			$agent
		);
	}

	/**
	 * Record one request's events and return how many distinct events counted.
	 *
	 * @param int   $course_id Course id.
	 * @param array $events    Event rows from the counting route.
	 * @param int   $user_id   Current user id, or 0 for a visitor.
	 * @return int
	 */
	public static function record( $course_id, array $events, $user_id ) {
		$course_id = (int) $course_id;
		$user_id   = (int) $user_id;

		if ( ! self::enabled() || self::is_crawler() || $course_id < 1 || ! $events ) {
			return 0;
		}

		$course = IARF_LMS_Access_Policy::course( $course_id );
		if ( ! is_object( $course ) || ! IARF_LMS_Access_Policy::is_published_lifecycle( $course ) ) {
			return 0;
		}

		$member = $user_id > 0;
		if ( $member ) {
			if ( ! self::is_approved_member( $user_id )
				|| self::is_excluded( $user_id )
				|| IARF_LMS_Access_Policy::can_manage( $course, $user_id )
				|| IARF_LMS_Access_Policy::is_course_staff( $course, $user_id ) ) {
				return 0;
			}
		}

		$open     = null;
		$accepted = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$object = isset( $event['object'] ) && is_string( $event['object'] ) ? $event['object'] : '';
			$metric = isset( $event['metric'] ) && is_string( $event['metric'] ) ? $event['metric'] : '';
			$id     = isset( $event['id'] ) && is_int( $event['id'] ) ? $event['id'] : 0;
			if ( $id < 1 || ! in_array( $metric, self::METRICS[ $object ] ?? array(), true ) ) {
				continue;
			}
			if ( 'course' === $object ) {
				$counts = $id === $course_id && IARF_LMS_Access_Policy::can_view_overview( $course, $user_id );
			} else {
				$open   = $open ?? IARF_Audience_Published_Course::open_to( $course, $user_id );
				$counts = isset( $open[ 'video' === $object ? 'session' : $object ][ $id ] );
			}
			if ( $counts ) {
				$accepted[ $object . '|' . $id . '|' . $metric ] = array(
					'object' => $object,
					'id'     => $id,
					'metric' => $metric,
				);
			}
		}
		if ( ! $accepted ) {
			return 0;
		}
		// Always in the same order, so that two requests at once wait for each other instead of
		// deadlocking on the rows they share.
		ksort( $accepted );
		$accepted = array_values( $accepted );

		$day = (string) current_time( 'Y-m-d' );
		if ( strlen( $day ) < 10 ) {
			return 0;
		}
		$day   = substr( $day, 0, 10 );
		$month = substr( $day, 0, 7 ) . '-01';

		if ( false === IARF_Audience_Store::write_daily( $course_id, $day, $accepted, $member ? 'member' : 'visitor' ) ) {
			return 0;
		}
		if ( $member ) {
			IARF_Audience_Store::write_monthly( $course_id, $month, $accepted, $user_id );
		}
		return count( $accepted );
	}

	/**
	 * Whether a signed-in account is an approved member.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private static function is_approved_member( $user_id ) {
		if ( function_exists( 'iarf_user_is_approved' ) ) {
			return (bool) iarf_user_is_approved( $user_id );
		}
		if ( function_exists( 'get_user_meta' ) ) {
			return get_user_meta( $user_id, 'iarf_approval_status', true ) !== 'pending';
		}
		return true;
	}

	/**
	 * Whether the statistics settings exclude this account.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	private static function is_excluded( $user_id ) {
		if ( function_exists( 'iarf_is_user_excluded' ) ) {
			return (bool) iarf_is_user_excluded( $user_id );
		}
		$excluded = get_option( 'iarf_analytics_excluded_users', array() );
		return is_array( $excluded ) && in_array( $user_id, $excluded );
	}

	/**
	 * Remove markers and keys of months before the current site month.
	 *
	 * @return void
	 */
	public static function prune() {
		IARF_Audience_Store::prune();
	}

	/**
	 * Empty all audience tables and remove every month key.
	 *
	 * @return true|WP_Error
	 */
	public static function purge() {
		return IARF_Audience_Store::purge();
	}
}
