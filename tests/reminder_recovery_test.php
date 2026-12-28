<?php
declare(strict_types=1);

define( 'MINUTE_IN_SECONDS', 60 );

define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['options'] = [];
$GLOBALS['sent_reminders'] = [];
$GLOBALS['transport_ok'] = true;
$GLOBALS['identity_filter'] = null;

function get_option( $key, $default = false ) { return $GLOBALS['options'][$key] ?? $default; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function absint( $value ) { return abs( (int) $value ); }
function add_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) {
    return 'iarf_calendar_timed_delivery_source' === $hook && is_callable( $GLOBALS['identity_filter'] )
        ? ( $GLOBALS['identity_filter'] )( $value, ...$args ) : $value;
}
function recovery_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

final class IARF_Cal_Database {
    public static array $notifications = [];
    public static function release_stale_claims() {
        return 0;
    }
    public static array $events = [];
    public static int $reads = 0;
    public static function get_pending_notifications() {
        ++self::$reads;
        $due = array_filter( self::$notifications, static fn( $row ) => 'pending' === $row->status && strtotime( $row->notify_at . ' UTC' ) <= time() );
        return array_map( static fn( $row ) => clone $row, $due );
    }
    public static function get_event( $id ) { return self::$events[$id] ?? null; }
    public static function set_notification_status( $id, $status ) { self::$notifications[$id]->status = $status; }
    public static function queue_notification_retry( $id, $retry_at ) { self::$notifications[$id]->status = 'pending'; self::$notifications[$id]->notify_at = $retry_at; }
    // The waits are asserted in calendar_reminder_retry_test.php.
    public static function reminder_retry_wait_minutes( $tries ) { return [ 5, 30, 120 ][ (int) $tries - 1 ] ?? null; }
    public static function claim_notification( $id ) {
        $row = self::$notifications[$id] ?? null;
        if ( ! $row || 'pending' !== $row->status || strtotime( $row->notify_at . ' UTC' ) > time() ) return false;
        $row->status = 'sending';
        $row->attempts = (int) $row->attempts + 1;
        return true;
    }
    // Visibility and account resolution are covered by calendar_reminder_visibility_test.php.
    public static function calendar_mail_recipient( $user_id, $email ) { return [ 'user_id' => (int) $user_id, 'email' => (string) $email ]; }
    public static function user_can_view_event( $event, $user_id ) { return true; }
    // Which rule asked for a reminder is covered by calendar_reminder_window_test.php.
    public static function reminder_still_wanted( $notification, $event ) { return empty( $notification->rule_stopped ); }
}
final class IARF_LMS_Publication_Notification_Policy {
    public static function for_event( $event ) { return [ 'reminders' => $event->policy ?? 'inherit' ]; }
}
final class IARF_Cal_Helpers {
    public static function send_event_reminder_notification( $row, $event ) {
        $GLOBALS['sent_reminders'][] = $row->id;
        return $GLOBALS['transport_ok'];
    }
}

// Load the actual callback without booting the monolithic WordPress entry point.
function recovery_load_callback( string $source, string $name ): void {
    $tokens = token_get_all( $source );
    $offset = 0;
    foreach ( $tokens as $index => $token ) {
        $text = is_array( $token ) ? $token[1] : $token;
        if ( is_array( $token ) && T_FUNCTION === $token[0] ) {
            $next = $index + 1;
            while ( isset( $tokens[$next] ) && is_array( $tokens[$next] ) && T_WHITESPACE === $tokens[$next][0] ) ++$next;
            if ( isset( $tokens[$next] ) && is_array( $tokens[$next] ) && $name === $tokens[$next][1] ) {
                $depth = 0;
                $started = false;
                $end = $offset;
                for ( $i = $index; isset( $tokens[$i] ); ++$i ) {
                    $end += strlen( is_array( $tokens[$i] ) ? $tokens[$i][1] : $tokens[$i] );
                    if ( '{' === $tokens[$i] ) { ++$depth; $started = true; }
                    if ( '}' === $tokens[$i] && $started && 0 === --$depth ) {
                        eval( substr( $source, $offset, $end - $offset ) );
                        return;
                    }
                }
            }
        }
        $offset += strlen( $text );
    }
    throw new RuntimeException( 'Production callback was not found.' );
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $root . 'notifications/delivery.php';
recovery_load_callback( file_get_contents( $root . 'modules/events/calendar/iarf-cal.php' ), 'iarf_cal_process_notifications' );

$cutoff = strtotime( '2026-10-23 03:00:00 UTC' );
recovery_assert( ! iarf_reminder_is_suppressed_by_recovery( '2026-10-22 08:00:00' ), 'No cutoff must preserve ordinary delivery.' );
$GLOBALS['options']['iarf_reminders_resume_after'] = $cutoff;
foreach ( [ '2026-10-22 08:00:00', '2026-10-23 03:00:00', '2026-10-23T05:00:00+02:00', 'invalid-date' ] as $due ) {
    recovery_assert( iarf_reminder_is_suppressed_by_recovery( $due ), 'Old, boundary and invalid recovery dates must remain suppressed.' );
}
recovery_assert( ! iarf_reminder_is_suppressed_by_recovery( '2026-10-23 03:00:01' ), 'A reminder after recovery must remain eligible.' );

$future = gmdate( 'Y-m-d H:i:s', time() + 86400 );
$past = gmdate( 'Y-m-d H:i:s', time() - 60 );
IARF_Cal_Database::$events = [
    1 => (object) [ 'id' => 1, 'start_date' => $future ],
    2 => (object) [ 'id' => 2, 'start_date' => $past ],
    3 => (object) [ 'id' => 3, 'start_date' => $future, 'policy' => 'suppress' ],
];
foreach ( [ 1 => [1, '2026-10-22 08:00:00', 1025], 2 => [1, '2026-10-23 03:00:00', 995], 3 => [1, '2026-10-23 03:00:01', 0], 4 => [2, '2026-10-23 03:00:01', 0], 5 => [3, '2026-10-23 03:00:01', 0], 6 => [999, '2026-10-23 03:00:01', 0] ] as $id => $values ) {
    IARF_Cal_Database::$notifications[$id] = (object) [ 'id' => $id, 'event_id' => $values[0], 'notify_at' => $values[1], 'user_id' => $values[2], 'status' => 'pending', 'attempts' => 0 ];
}
$GLOBALS['options']['iarf_cal_notifications_disabled'] = 1;
iarf_cal_process_notifications();
recovery_assert( 0 === IARF_Cal_Database::$reads, 'A disabled Calendar must not read or deliver queued reminders.' );
$GLOBALS['options']['iarf_cal_notifications_disabled'] = 0;
iarf_cal_process_notifications();
recovery_assert( [3] === $GLOBALS['sent_reminders'], 'Only an eligible future reminder may reach the transport callback.' );
foreach ( [1, 2, 4, 5, 6] as $id ) recovery_assert( 'cancelled' === IARF_Cal_Database::$notifications[$id]->status, 'Old, started, suppressed and deleted reminders must be cancelled.' );
recovery_assert( 'sent' === IARF_Cal_Database::$notifications[3]->status, 'An eligible callback success must be recorded.' );
iarf_cal_process_notifications();
recovery_assert( [3] === $GLOBALS['sent_reminders'], 'A repeated sweep must not replay cancelled or completed reminders.' );

IARF_Cal_Database::$notifications[7] = (object) [ 'id' => 7, 'event_id' => 1, 'notify_at' => '2026-10-23 03:00:01', 'user_id' => 0, 'status' => 'pending', 'attempts' => 0 ];
$GLOBALS['transport_ok'] = false;
iarf_cal_process_notifications();
recovery_assert( 'pending' === IARF_Cal_Database::$notifications[7]->status && 1 === IARF_Cal_Database::$notifications[7]->attempts, 'Transport failure must wait for its retry, not be recorded as delivery.' );

IARF_Cal_Database::$notifications[8] = (object) [ 'id' => 8, 'event_id' => 1, 'notify_at' => '2026-10-23 03:00:01', 'user_id' => 0, 'status' => 'pending', 'attempts' => 0, 'rule_stopped' => true ];
$GLOBALS['transport_ok'] = true;
iarf_cal_process_notifications();
recovery_assert( 'cancelled' === IARF_Cal_Database::$notifications[8]->status && ! in_array( 8, $GLOBALS['sent_reminders'], true ), 'A reminder whose rule was stopped after it was queued must not be sent.' );

$plain = iarf_calendar_timed_delivery_identity( 'event', 1275, $future, 1440 );
$GLOBALS['identity_filter'] = static fn( $source, $start ) => [ 'kind' => 'lms_session', 'id' => 151 ];
$canonical_event = iarf_calendar_timed_delivery_identity( 'event', 1275, $future, 1440 );
$canonical_course = iarf_calendar_timed_delivery_identity( 'course_session', 152, $future, 1440 );
recovery_assert( $canonical_event === $canonical_course && $plain !== $canonical_event, 'Owner-normalized reminder sources must share the same timed identity.' );
recovery_assert( $canonical_course !== iarf_calendar_timed_delivery_identity( 'course_session', 153, gmdate( 'Y-m-d H:i:s', time() + 90000 ), 1440 ), 'Separate occurrence instants must retain separate delivery keys.' );
echo "Reminder recovery tests passed.\n";
