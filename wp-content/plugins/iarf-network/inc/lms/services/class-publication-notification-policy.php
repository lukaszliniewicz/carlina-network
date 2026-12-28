<?php
/** Durable publication notification choices and published-send guards. */
// phpcs:ignoreFile WordPress.Files.FileName.InvalidClassFileName -- This service's filename is fixed by the publication contract.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-published-snapshot-reader.php';

/** Request-scoped publication choices and durable published-send guards. */
final class IARF_LMS_Publication_Notification_Policy {
	/** @var SplObjectStorage<WP_REST_Request,array>|null */
	private static $bound_requests = null;

	/** Bind one exact internal request to its immutable publication choice. */
	public static function bind_request( WP_REST_Request $request, array $policy ) {
		$normalized = self::normalize_request( $policy );
		if ( is_wp_error( $normalized ) ) return $normalized;
		if ( null === self::$bound_requests ) self::$bound_requests = new SplObjectStorage();
		self::$bound_requests[ $request ] = $normalized;
		return true;
	}

	/** Remove the binding immediately after one in-process dispatch. */
	public static function unbind_request( WP_REST_Request $request ) {
		if ( null !== self::$bound_requests && self::$bound_requests->offsetExists( $request ) ) self::$bound_requests->offsetUnset( $request );
	}

	/** Return the exact request's trusted policy, or null for ordinary REST calls. */
	public static function bound_request_policy( WP_REST_Request $request ) {
		if ( null === self::$bound_requests || ! self::$bound_requests->offsetExists( $request ) ) return null;
		return self::$bound_requests[ $request ];
	}
	/** Return legacy publication choices. */
	public static function defaults() {
		return array(
			'announcements' => 'default',
			'reminders'     => 'inherit',
		);
	}

	/**
	 * Validate an explicit request object; absent members keep their defaults.
	 *
	 * @param mixed $value Explicit request object.
	 * @return array|WP_Error Normalized policy or a validation error.
	 */
	public static function normalize_request( $value ) {
		if ( ! is_array( $value ) || ( function_exists( 'array_is_list' ) && array_is_list( $value ) && array() !== $value ) ) {
			return new WP_Error( 'publication_notification_policy_invalid', 'Notification policy must be an object.', array( 'status' => 400 ) );
		}
		foreach ( $value as $key => $choice ) {
			if ( ! in_array( $key, array( 'announcements', 'reminders' ), true )
				|| ! is_string( $choice )
				|| ( 'announcements' === $key && ! in_array( $choice, array( 'default', 'suppress' ), true ) )
				|| ( 'reminders' === $key && ! in_array( $choice, array( 'inherit', 'suppress' ), true ) ) ) {
				return new WP_Error( 'publication_notification_policy_invalid', 'Notification policy contains an unsupported choice.', array( 'status' => 400 ) );
			}
		}
		return array_merge( self::defaults(), $value );
	}

	/** Read a normalized policy from an immutable publication snapshot. */
	public static function from_snapshot( $snapshot ) {
		$stored     = is_array( $snapshot ) ? ( $snapshot['publication_options']['notification_policy'] ?? array() ) : array();
		$normalized = self::normalize_request( $stored );
		return is_wp_error( $normalized ) ? self::defaults() : $normalized;
	}

	/** Read the policy of a course's last published release, which still applies while the course is back in draft. */
	public static function for_course( $course_id ) {
		if ( (int) $course_id < 1 ) {
			return self::defaults();
		}
		return self::from_snapshot( ( new IARF_LMS_Published_Snapshot_Reader() )->get( (int) $course_id, false ) );
	}

	/** Resolve a Calendar event or child event to its published LMS policy. */
	public static function for_event( $event ) {
		if ( ! is_object( $event ) ) {
			return self::defaults();
		}
		if ( 'iarf_lms' === (string) ( $event->source_type ?? '' ) && (int) ( $event->source_id ?? 0 ) > 0 ) {
			return self::for_course( (int) $event->source_id );
		}
		if ( (int) ( $event->parent_id ?? 0 ) > 0 && class_exists( 'IARF_Cal_Database' ) ) {
			$parent = IARF_Cal_Database::get_event( (int) $event->parent_id );
			if ( $parent && 'iarf_lms' === (string) ( $parent->source_type ?? '' ) ) {
				return self::for_course( (int) $parent->source_id );
			}
		}
		return self::defaults();
	}

	/** Describe effects without claiming any downstream queueing. */
	public static function admission_receipt( $policy ) {
		return array(
			'announcements' => array( 'status' => 'suppress' === $policy['announcements'] ? 'suppressed' : 'eligible' ),
			'reminders'     => array( 'status' => 'suppress' === $policy['reminders'] ? 'suppressed' : 'eligible' ),
		);
	}
}
