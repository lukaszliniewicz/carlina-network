<?php
/**
 * A stand-in of IARF_Attendance_Replies with the signatures of the replies contract, for tests that run the calendar,
 * the reminders and the mails without the replies service. It is declared only where the real class is not loaded.
 *
 * Answers are set by the test: a "no" for a start, and the people who may answer a gathering. The rules of
 * gathering_of_event() are those of the contract, so an event's gathering follows its row as it would in production.
 */
declare(strict_types=1);

if ( ! class_exists( 'IARF_Attendance_Replies', false ) ) {
	final class IARF_Attendance_Replies {
		public const KINDS   = array( 'meeting', 'private_meeting', 'event' );
		public const ANSWERS = array( 'yes', 'maybe', 'no' );

		/** @var array<string,bool> "kind:object:user:start" keys of a "no" for that start. */
		public static array $declined = array();
		/** @var array<string,bool> "kind:object:user" keys of a person who may answer now. */
		public static array $may_answer = array();

		public static function gathering_of_event( object $event ): ?array {
			if ( 'iarf_meeting' === (string) ( $event->source_type ?? '' ) ) {
				return array( 'kind' => 'meeting', 'id' => (int) $event->source_id );
			}
			if (
				! empty( $event->ask_attendance )
				&& 'single' === (string) ( $event->event_type ?? '' )
				&& empty( $event->parent_id )
				&& '' === (string) ( $event->recurrence_id ?? '' )
				&& ! in_array( (string) ( $event->source_type ?? '' ), array( 'iarf_lms', 'iarf_meeting' ), true )
			) {
				return array( 'kind' => 'event', 'id' => (int) $event->id );
			}
			return null;
		}

		public static function declined( string $kind, int $object_id, int $user_id, string $start_utc ): bool {
			return isset( self::$declined[ $kind . ':' . $object_id . ':' . $user_id . ':' . $start_utc ] );
		}

		public static function declined_event( object $event, int $user_id ): bool {
			$gathering = self::gathering_of_event( $event );
			return null !== $gathering && self::declined( $gathering['kind'], $gathering['id'], $user_id, (string) $event->start_date );
		}

		public static function can_answer( string $kind, int $object_id, int $user_id ): bool {
			return isset( self::$may_answer[ $kind . ':' . $object_id . ':' . $user_id ] );
		}
	}
}
