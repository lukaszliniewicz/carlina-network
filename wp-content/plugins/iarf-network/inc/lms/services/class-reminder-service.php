<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-publication-notification-policy.php';

/** Owns LMS reminder scheduling, published-session selection, and source identity. */
final class IARF_LMS_Reminder_Service {
	private const CRON_HOOK = 'iarf_lms_check_reminders';
	private const CRON_SCHEDULE = 'iarf_lms_reminders_five_minutes';
	private const CRON_INTERVAL = 300;
	private const COURSE_PAGE_SIZE = 100;
	/** Occurrences of one session that start within this span of the first share one reminder. */
	private const OCCURRENCE_GROUP_SPAN = 172800;

	public static function register_hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
		add_filter( 'iarf_calendar_timed_delivery_source', array( __CLASS__, 'canonical_delivery_source' ), 10, 2 );
	}

	/** Register the internal five-minute recurrence. */
	public static function cron_schedules( $schedules ) {
		if ( ! is_array( $schedules ) ) $schedules = array();
		$schedules[self::CRON_SCHEDULE] = array(
			'interval' => self::CRON_INTERVAL,
			'display'  => 'LMS reminder recovery',
		);
		return $schedules;
	}

	/** Ensure existing and new installations have one recurring reminder event. */
	public static function ensure_schedule() {
		if ( ! function_exists( 'wp_get_scheduled_event' ) ) {
			self::log_schedule_failure( 'WordPress scheduled-event lookup is unavailable.' );
			return false;
		}

		$event = wp_get_scheduled_event( self::CRON_HOOK );
		if ( is_object( $event )
			&& self::CRON_SCHEDULE === (string) ( $event->schedule ?? '' )
			&& self::CRON_INTERVAL === (int) ( $event->interval ?? 0 ) ) {
			return true;
		}

		if ( $event ) {
			if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
				self::log_schedule_failure( 'WordPress scheduled-event clearing is unavailable.' );
				return false;
			}
			$cleared = wp_clear_scheduled_hook( self::CRON_HOOK, array(), true );
			if ( ! is_int( $cleared ) ) {
				self::log_schedule_failure( 'The previous reminder schedule could not be cleared.' );
				return false;
			}
		}

		$next_boundary = ( (int) floor( time() / self::CRON_INTERVAL ) + 1 ) * self::CRON_INTERVAL;
		$scheduled = wp_schedule_event( $next_boundary, self::CRON_SCHEDULE, self::CRON_HOOK, array(), true );
		if ( true !== $scheduled ) {
			self::log_schedule_failure( 'The five-minute reminder event could not be scheduled.' );
			return false;
		}

		return true;
	}

	/**
	 * Return due, active published sessions without consulting mutable syllabus timing.
	 *
	 * Repeated sessions publish one leaf row per occurrence (time slot). Their
	 * occurrences are grouped so that participants receive one reminder, timed
	 * to the first slot of the group and listing every slot in it. Groups are
	 * derived from the whole published schedule, including slots that have
	 * already started, so a later slot never becomes a new anchor as time passes.
	 *
	 * The lead defaults to the 24-hour reminder that existing callers expect.
	 * Pass a shorter lead, with $single_slot_only, for the optional
	 * hour-before reminder. That pass only selects courses whose published
	 * snapshot switches it on, on top of the 24-hour switch.
	 */
	public static function due_sessions( ?int $now = null, int $lead_seconds = DAY_IN_SECONDS, bool $single_slot_only = false ) {
		global $wpdb;

		$now = null === $now ? time() : $now;
		$lead_seconds = max( 0, $lead_seconds );
		$window_end = $now + $lead_seconds;
		$reader = new IARF_LMS_Published_Snapshot_Reader();
		$sessions = array();
		$last_course_id = 0;

		do {
			$course_ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT id FROM %i
				 WHERE id > %d AND status = %s AND published_revision_id > %d AND enable_reminders = %d
				 ORDER BY id ASC LIMIT %d",
				$wpdb->prefix . 'iarf_lms_courses',
				$last_course_id,
				'published',
				0,
				1,
				self::COURSE_PAGE_SIZE
			) );
			$course_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $course_ids ), static function ( $course_id ) use ( $last_course_id ) {
				return $course_id > $last_course_id;
			} ) ) );
			if ( empty( $course_ids ) ) break;
			sort( $course_ids, SORT_NUMERIC );
			$last_course_id = max( $course_ids );

			$snapshots = $reader->get_many( $course_ids );
			foreach ( $course_ids as $course_id ) {
				$snapshot = $snapshots[$course_id] ?? null;
				$course = is_array( $snapshot ) && is_array( $snapshot['course'] ?? null ) ? $snapshot['course'] : null;
				if ( ! $course || 1 !== (int) ( $course['enable_reminders'] ?? 0 ) ) continue;
				// The hour-before pass is per course, in the published snapshot
				// like the 24-hour switch above. Snapshots published before the
				// column existed carry no key and mean off.
				if ( $single_slot_only && 1 !== (int) ( $course['hour_before_reminder'] ?? 0 ) ) continue;
				if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::from_snapshot( $snapshot )['reminders'] ) continue;

				$rows_by_id = self::snapshot_rows_by_id( $snapshot );
				$leaves_by_session = array();
				foreach ( self::published_leaf_rows( $snapshot ) as $row ) {
					$leaves_by_session[self::session_source_id( $row )][] = $row;
				}

				foreach ( $leaves_by_session as $source_id => $leaves ) {
					// The hour-before reminder is for single-slot sessions only.
					// A repeated session has more than one time slot for members
					// to choose between, so it gets no hour-before reminder;
					// members can set their own calendar reminder for the slot
					// they choose.
					if ( $single_slot_only && 1 !== count( $leaves ) ) continue;
					foreach ( self::occurrence_groups( $leaves ) as $group ) {
						$row = $group[0];
						$start = self::start_timestamp( $row['start_date'] ?? null );
						if ( null === $start || $start <= $now || $start > $window_end ) continue;
						$notify_at = gmdate( 'Y-m-d H:i:s', $start - $lead_seconds );
						if ( self::recovery_suppresses( $notify_at ) ) continue;

						$parent_id = (int) ( $row['parent_id'] ?? 0 );
						$session = (object) $row;
						$session->id = (int) $row['id'];
						$session->course_id = (int) $course_id;
						$session->course_title = (string) ( $course['title'] ?? '' );
						$session->course_timezone = (string) ( $course['timezone'] ?? '' );
						$session->course_image = (string) ( $course['image_url'] ?? '' );
						$session->instructor_id = (int) ( $course['instructor_id'] ?? 0 );
						$session->reminder_source_kind = 'lms_session';
						$session->reminder_source_id = (int) $source_id;
						$session->series = $parent_id > 0 && isset( $rows_by_id[$parent_id] ) ? $rows_by_id[$parent_id] : null;
						$session->occurrences = $group;
						$sessions[] = $session;
					}
				}
			}
		} while ( count( $course_ids ) === self::COURSE_PAGE_SIZE );

		return $sessions;
	}

	/**
	 * Return single-slot sessions starting within the next hour.
	 *
	 * Only courses whose published snapshot has both reminder switches on
	 * are selected. Sessions that have already started are never included,
	 * and the same course filters and recovery suppression as the 24-hour
	 * reminder apply.
	 */
	public static function due_hour_before_sessions( ?int $now = null ) {
		return self::due_sessions( $now, 3600, true );
	}

	/**
	 * Split one session's dated leaves into reminder groups.
	 *
	 * A group opens at its earliest slot and takes every later slot that starts
	 * within OCCURRENCE_GROUP_SPAN of that first slot; a slot beyond the span
	 * opens the next group. Each group is ordered by start, then by ID.
	 *
	 * @param array<int,array> $rows Leaves of one session with valid start dates.
	 * @return array<int,array<int,array>> Ordered groups of rows.
	 */
	public static function occurrence_groups( array $rows ) {
		$dated = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) continue;
			$start = self::start_timestamp( $row['start_date'] ?? null );
			if ( null === $start ) continue;
			$dated[] = array( 'start' => $start, 'id' => (int) ( $row['id'] ?? 0 ), 'row' => $row );
		}
		usort( $dated, static function ( $left, $right ) {
			return array( $left['start'], $left['id'] ) <=> array( $right['start'], $right['id'] );
		} );

		$groups = array();
		$group_start = null;
		foreach ( $dated as $entry ) {
			if ( null === $group_start || $entry['start'] - $group_start > self::OCCURRENCE_GROUP_SPAN ) {
				$groups[] = array();
				$group_start = $entry['start'];
			}
			$groups[count( $groups ) - 1][] = $entry['row'];
		}

		return $groups;
	}

	/** Return the stable published session ID: the parent for an occurrence, else the row itself. */
	private static function session_source_id( array $row ) {
		$parent_id = (int) ( $row['parent_id'] ?? 0 );
		return $parent_id > 0 ? $parent_id : (int) ( $row['id'] ?? 0 );
	}

	/** Index published syllabus rows, including containers, by ID. */
	private static function snapshot_rows_by_id( $snapshot ) {
		$rows = is_array( $snapshot ) && is_array( $snapshot['syllabus'] ?? null ) ? $snapshot['syllabus'] : array();
		$indexed = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) continue;
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id > 0 ) $indexed[$id] = $row;
		}
		return $indexed;
	}

	/** Normalize provable LMS Calendar and personal-calendar sources to their published session tuple. */
	public static function canonical_delivery_source( $source, $start_at ) {
		if ( ! is_array( $source ) || ! isset( $source['kind'], $source['id'] ) ) return $source;
		$kind = (string) $source['kind'];
		$source_id = (int) $source['id'];
		$start = self::start_timestamp( $start_at );
		if ( null === $start || $source_id < 1 ) return $source;

		global $wpdb;
		if ( 'course_session' === $kind ) {
			$course_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT course_id FROM %i WHERE id = %d",
				$wpdb->prefix . 'iarf_lms_syllabus',
				$source_id
			) );
			if ( $course_id < 1 ) return $source;

			$snapshot = ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id, true );
			foreach ( self::published_leaf_rows( $snapshot ) as $row ) {
				if ( (int) $row['id'] !== $source_id ) continue;
				if ( self::start_timestamp( $row['start_date'] ?? null ) !== $start ) continue;
				return array(
					'kind' => 'lms_session',
					'id'   => (int) ( (int) ( $row['parent_id'] ?? 0 ) > 0 ? $row['parent_id'] : $row['id'] ),
				);
			}
			return $source;
		}

		if ( 'event' !== $kind ) return $source;
		if ( ! class_exists( 'IARF_Events_Repository' ) ) return $source;
		$event = IARF_Events_Repository::event_source( $source_id );
		$event = is_object( $event ) ? get_object_vars( $event ) : $event;
		if ( ! is_array( $event ) || 'iarf_lms' !== (string) ( $event['source_type'] ?? '' ) ) return $source;
		$course_id = (int) ( $event['source_id'] ?? 0 );
		$session_scope_id = (int) ( $event['source_sub_id'] ?? 0 );
		if ( $course_id < 1 || $session_scope_id < 1 ) return $source;

		$snapshot = ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id, true );
		foreach ( self::published_leaf_rows( $snapshot ) as $row ) {
			$row_id = (int) $row['id'];
			$parent_id = (int) ( $row['parent_id'] ?? 0 );
			$canonical_id = $parent_id > 0 ? $parent_id : $row_id;
			if ( $canonical_id !== $session_scope_id && $row_id !== $session_scope_id ) continue;
			if ( self::start_timestamp( $row['start_date'] ?? null ) !== $start ) continue;
			return array(
				'kind' => 'lms_session',
				'id'   => $canonical_id,
			);
		}

		return $source;
	}

	/** Return valid published leaf rows, excluding containers and orphaned children. */
	private static function published_leaf_rows( $snapshot ) {
		return IARF_LMS_Published_Snapshot_Reader::leaf_rows( $snapshot );
	}

	/** Convert supported UTC or offset date-time strings to a Unix instant. */
	private static function start_timestamp( $value ) {
		return IARF_LMS_Published_Snapshot_Reader::start_timestamp( $value );
	}

	/** Fail closed if recovery suppression has not been loaded. */
	private static function recovery_suppresses( $notify_at ) {
		if ( ! function_exists( 'iarf_reminder_is_suppressed_by_recovery' ) ) return true;
		return (bool) iarf_reminder_is_suppressed_by_recovery( $notify_at );
	}

	private static function log_schedule_failure( $message ) {
		error_log( 'iarf-network: LMS reminder scheduler: ' . $message );
	}
}
