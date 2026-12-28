<?php
/**
 * Personal calendar reminders through the real reminder service, over a small
 * in-memory table. All-day items count from the start of their day in the
 * member's zone, their reminders keep the all-day flag, and a reminder stored
 * before the flag existed is corrected when it is next delivered.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['cal_items'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['email'] = null;
$GLOBALS['member_zone'] = [ 'zone' => 'America/New_York', 'source' => 'calendar' ];

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) {
    $locale = class_exists( 'IARF_Mail_Locale' ) ? IARF_Mail_Locale::active_locale() : null;
    return $GLOBALS['catalogue'][ $locale ][ $text ] ?? $text;
}
function get_user_meta( $user_id, $key, $single = false ) { return 'locale' === $key ? ( $GLOBALS['user_locale'][ (int) $user_id ] ?? '' ) : ''; }
function get_available_languages() { return [ 'de_DE' ]; }
function iarf_send_web_push( $user_id, $payload ) { $GLOBALS['push'] = [ $user_id, $payload ]; return true; }
function _x( $text, $context = '', $domain = '' ) { return $text; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( (string) $value ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function esc_url_raw( $value ) { return (string) $value; }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_trim_words( $text, $words = 55, $more = '...' ) { return $text; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function current_time( $type, $gmt = false ) { return '2026-12-25 12:00:00'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_site_icon_url( $size = 512 ) { return 'https://example.test/icon.png'; }
function get_bloginfo( $key ) { return 'Network'; }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function get_userdata( $id ) { return (object) [ 'ID' => (int) $id, 'user_email' => 'member@example.test', 'display_name' => 'Alice', 'user_nicename' => 'alice' ]; }
function wp_date( $format, $time, $timezone ) { return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $timezone )->format( $format ); }
function iarf_canonical_iana_timezone( string $zone ): string { return in_array( $zone, [ 'UTC', 'Europe/Warsaw', 'America/New_York' ], true ) ? $zone : ''; }
function iarf_member_message_timezone( int $user_id ): array { return $GLOBALS['member_zone']; }
function iarf_calendar_timed_delivery_identity( $kind, $source_id, $start_at, $lead ) { return [ 'source_type' => (string) $kind, 'source_id' => (int) $source_id ]; }
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) { return $callback(); }
function iarf_build_html_email_cta_row( $url, $text ) { return '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>'; }
function iarf_get_email_template( $args ) { return '<main>' . $args['content'] . '</main>'; }
function as_schedule_single_action( $timestamp, $hook, $args, $group, $unique = false ) { $GLOBALS['scheduled'][] = [ $timestamp, $hook, $args, $group ]; return 1; }
function as_has_scheduled_action( $hook, $args = null, $group = '' ) { return false; }
function as_unschedule_all_actions( $hook, $args = null, $group = '' ) { return true; }

class IARF_Email_Delivery_Service {
    public static function dispatch( $email ) { $GLOBALS['email'] = $email->payload; return true; }
}
class IARF_Outbound_Email {
    public function __construct( public array $payload ) {}
}
class IARF_Personal_Calendar_Preferences_Service {
    public function get_preferences( $user_id ) { return [ 'revision' => 1, 'timezone' => 'America/New_York' ]; }
}
class IARF_Personal_Calendar_Service {
    public function get_calendar( $user_id ) { return [ 'items' => $GLOBALS['cal_items'][ (int) $user_id ] ?? [] ]; }
}

/** Rows of the reminder table, matched by the few statements the service runs. */
final class ReminderTestDb {
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';
    /** @var array<int, object> */
    public array $rows = [];
    private int $next_id = 1;

    public function prepare( $sql, ...$args ) { return [ (string) $sql, $args ]; }
    public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }

    public function get_row( $prepared ) {
        [ $sql, $args ] = $prepared;
        if ( str_contains( $sql, 'WHERE id = %d AND user_id = %d' ) ) {
            return $this->first( fn( $r ) => (int) $r->id === (int) $args[0] && (int) $r->user_id === (int) $args[1] );
        }
        if ( str_contains( $sql, 'WHERE id = %d' ) ) {
            return $this->first( fn( $r ) => (int) $r->id === (int) $args[0] );
        }
        if ( str_contains( $sql, 'WHERE user_id = %d AND item_key = %s AND lead_minutes = %d' ) ) {
            return $this->first( fn( $r ) => (int) $r->user_id === (int) $args[0] && $r->item_key === $args[1] && (int) $r->lead_minutes === (int) $args[2] );
        }
        return null;
    }

    public function get_results( $prepared ) {
        [ $sql, $args ] = $prepared;
        if ( preg_match( '/WHERE (event_id|meeting_id|course_id) = %d/', $sql, $match ) ) {
            return $this->all( fn( $r ) => (int) $r->{$match[1]} === (int) $args[0] && in_array( $r->status, [ 'active', 'failed', 'suspended' ], true ) );
        }
        if ( str_contains( $sql, 'WHERE item_key = %s' ) ) {
            return $this->all( fn( $r ) => $r->item_key === $args[0] && in_array( $r->status, [ 'active', 'failed', 'suspended' ], true ) );
        }
        return [];
    }

    public function get_var( $prepared ) {
        [ $sql, $args ] = $prepared;
        if ( str_contains( $sql, 'COUNT(*)' ) ) {
            return count( $this->all( fn( $r ) => (int) $r->user_id === (int) $args[0] && $r->status === $args[1] ) );
        }
        return null;
    }

    public function insert( $table, $data ) {
        $id = $this->next_id++;
        $this->rows[ $id ] = (object) array_merge( [ 'id' => $id ], $data );
        $this->insert_id = $id;
        return 1;
    }

    public function update( $table, $data, $where ) {
        $count = 0;
        foreach ( $this->rows as $row ) {
            foreach ( $where as $column => $value ) {
                if ( (string) $row->{$column} !== (string) $value ) continue 2;
            }
            foreach ( $data as $column => $value ) $row->{$column} = $value;
            $count++;
        }
        return $count;
    }

    public function delete( $table, $where ) {
        $count = 0;
        foreach ( $this->rows as $id => $row ) {
            foreach ( $where as $column => $value ) {
                if ( (string) $row->{$column} !== (string) $value ) continue 2;
            }
            unset( $this->rows[ $id ] );
            $count++;
        }
        return $count;
    }

    public function query( $prepared ) {
        [ $sql, $args ] = $prepared;
        if ( str_contains( $sql, 'SET status = %s, attempts = attempts + 1, last_error = NULL' ) ) {
            foreach ( $this->rows as $row ) {
                if ( (int) $row->id === (int) $args[3] && (int) $row->revision === (int) $args[4] ) {
                    $row->status = $args[0];
                    $row->sent_at = $args[1];
                    $row->last_error = null;
                    $row->attempts = (int) $row->attempts + 1;
                }
            }
        }
        return 1;
    }

    private function first( callable $test ) {
        foreach ( $this->rows as $row ) {
            if ( $test( $row ) ) return $row;
        }
        return null;
    }

    private function all( callable $test ) {
        return array_values( array_filter( $this->rows, $test ) );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php';

function reminder_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
}

$GLOBALS['wpdb'] = new ReminderTestDb();
$service = new IARF_Personal_Calendar_Reminder_Service();

// The notify time of a reminder, counted as the service counts it.
$notify = new ReflectionMethod( IARF_Personal_Calendar_Reminder_Service::class, 'notify_timestamp' );
$notify->setAccessible( true );
$at = static fn( ...$args ) => gmdate( 'Y-m-d\TH:i:s\Z', $notify->invoke( null, ...$args ) );
reminder_assert( $at( '2027-01-05 00:00:00', 1440, true, 'America/New_York' ) === '2027-01-04T14:00:00Z', 'one day before an all-day item goes out at 9:00 on the day before, in the member zone' );
reminder_assert( $at( '2027-01-05 00:00:00', 0, true, 'Europe/Warsaw' ) === '2027-01-05T07:00:00Z', 'on the day goes out at 8:00 in the member zone' );
reminder_assert( $at( '2027-01-05 00:00:00', 10080, true, 'America/New_York' ) === '2026-12-29T14:00:00Z', 'a week before counts whole days back and goes out at 9:00' );
reminder_assert( $at( '2027-01-05 12:00:00', 60, false, 'Europe/Warsaw' ) === '2027-01-05T11:00:00Z', 'a timed item still counts back from its start' );

// A new reminder for an all-day item.
$GLOBALS['cal_items'][5] = [ [
    'id' => 'personal:42', 'event_id' => 0, 'meeting_id' => 0, 'course_id' => 0, 'syllabus_id' => 0, 'group_id' => 0,
    'title' => 'Community day', 'action_url' => '', 'url' => '', 'allDay' => true, 'start' => '2027-01-05', 'end' => '2027-01-06',
    'timezone' => 'Europe/Warsaw',
] ];
$saved = $service->upsert_reminder( 5, [ 'item_id' => 'personal:42', 'lead_minutes' => 1440, 'channels' => [ 'email' ] ] );
reminder_assert( ! is_wp_error( $saved ) && $saved['notify_at'] === '2027-01-04T14:00:00Z', 'a new all-day reminder is timed from the member zone' );
$row = $GLOBALS['wpdb']->rows[ $saved['id'] ];
reminder_assert( (int) $row->all_day === 1, 'the stored reminder keeps the all-day flag' );

// The reminder names the date only.
$send = new ReflectionMethod( IARF_Personal_Calendar_Reminder_Service::class, 'send_channel' );
$send->setAccessible( true );
$send->invoke( null, 'email', $row, $GLOBALS['cal_items'][5][0] );
$html = (string) ( $GLOBALS['email']['html'] ?? '' );
reminder_assert( str_contains( $html, 'Tue, Jan 5, 2027' ), 'an all-day reminder names the day it is for' );
reminder_assert( ! preg_match( '/\d{1,2}:\d{2}/', $html ) && ! str_contains( $html, 'EST' ), 'an all-day reminder names no clock time' );

// A reminder stored before the flag existed is corrected when it is delivered.
$old_id = $GLOBALS['wpdb']->insert( 'wp_iarf_personal_calendar_reminders', [
    'user_id' => 5, 'item_key' => 'personal:42', 'event_id' => 0, 'meeting_id' => 0, 'course_id' => 0, 'syllabus_id' => 0,
    'group_id' => 0, 'title' => 'Community day', 'action_url' => '', 'lead_minutes' => 1440, 'notify_at' => '2027-01-04 00:00:00',
    'start_at' => '2027-01-05 00:00:00', 'timezone' => 'America/New_York', 'channels' => '["email"]', 'status' => 'active',
    'revision' => 1, 'attempts' => 0, 'all_day' => 0, 'created_at' => '2026-12-25 12:00:00', 'updated_at' => '2026-12-25 12:00:00',
] ) ? $GLOBALS['wpdb']->insert_id : 0;
$GLOBALS['email'] = null;
$GLOBALS['scheduled'] = [];
IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder( $old_id, 1 );
$corrected = $GLOBALS['wpdb']->rows[ $old_id ];
reminder_assert( (int) $corrected->all_day === 1 && $corrected->notify_at === '2027-01-04 14:00:00' && (int) $corrected->revision === 2, 'an old all-day reminder is retimed and marked when it is next delivered' );
reminder_assert( $GLOBALS['scheduled'] !== [] && end( $GLOBALS['scheduled'] )[2] === [ $old_id, 2 ], 'the corrected reminder is scheduled under its new revision' );
reminder_assert( $GLOBALS['email'] === null, 'correcting a reminder sends nothing' );

// The reminder reads in the member's language, and the locale is restored afterwards.
$GLOBALS['catalogue'] = [
    'de_DE' => [
        'Reminder: %s' => 'Erinnerung: %s',
        'Hi %s,' => 'Hallo %s,',
        'View calendar item' => 'Termin ansehen',
        'Upcoming calendar item' => 'Termin im Kalender',
        '%1$s starts %2$s.' => '%s beginnt %s.',
    ],
];
$GLOBALS['user_locale'] = [ 5 => 'de_DE' ];
$GLOBALS['email'] = null;
$send->invoke( null, 'email', $row, $GLOBALS['cal_items'][5][0] );
reminder_assert( ( $GLOBALS['email']['subject'] ?? '' ) === 'Erinnerung: Community day', 'the reminder subject follows the member language' );
reminder_assert( str_contains( (string) $GLOBALS['email']['html'], 'Hallo Alice,' ) && str_contains( (string) $GLOBALS['email']['html'], 'Termin ansehen' ), 'the reminder body and button follow the member language' );
$GLOBALS['push'] = null;
$send->invoke( null, 'push', $row, $GLOBALS['cal_items'][5][0] );
reminder_assert( ( $GLOBALS['push'][1]['title'] ?? '' ) === 'Termin im Kalender' && str_contains( (string) ( $GLOBALS['push'][1]['body'] ?? '' ), 'Community day beginnt' ), 'the push text follows the member language' );
reminder_assert( IARF_Mail_Locale::active_locale() === null, 'the member language is restored after the reminder' );
$GLOBALS['user_locale'] = [];
$GLOBALS['email'] = null;
$send->invoke( null, 'email', $row, $GLOBALS['cal_items'][5][0] );
reminder_assert( ( $GLOBALS['email']['subject'] ?? '' ) === 'Reminder: Community day', 'a member with no language choice reads English' );

// A reminder follows its item when the meeting moves onto the calendar and back off it.
$meeting_item = [ 'id' => 'meeting:7', 'event_id' => 0, 'meeting_id' => 7, 'course_id' => 0, 'syllabus_id' => 0, 'group_id' => 3, 'title' => 'Council', 'action_url' => 'https://example.test/network/groups/council/meetings/7', 'url' => '', 'allDay' => false, 'start' => '2027-02-01T10:00:00Z', 'timezone' => 'UTC' ];
$calendar_event = [ 'id' => 'event:9', 'event_id' => 9, 'meeting_id' => 7, 'course_id' => 0, 'syllabus_id' => 0, 'group_id' => 3, 'title' => 'Council', 'action_url' => 'https://example.test/network/calendar/9', 'url' => '', 'allDay' => false, 'start' => '2027-02-01T10:00:00Z', 'timezone' => 'UTC' ];
$GLOBALS['cal_items'][7] = [ $meeting_item ];
$meeting_reminder = $service->upsert_reminder( 7, [ 'item_id' => 'meeting:7', 'lead_minutes' => 60, 'channels' => [ 'email' ] ] );
reminder_assert( ! is_wp_error( $meeting_reminder ), 'a reminder can be set on a meeting' );
$tracked = (int) $meeting_reminder['id'];

$GLOBALS['cal_items'][7] = [ $calendar_event ];
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'updated' );
reminder_assert( $GLOBALS['wpdb']->rows[ $tracked ]->item_key === 'event:9' && (int) $GLOBALS['wpdb']->rows[ $tracked ]->event_id === 9 && $GLOBALS['wpdb']->rows[ $tracked ]->status === 'active', 'a reminder follows its meeting onto the calendar' );

$GLOBALS['cal_items'][7] = [ $meeting_item ];
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'updated' );
reminder_assert( $GLOBALS['wpdb']->rows[ $tracked ]->item_key === 'meeting:7' && $GLOBALS['wpdb']->rows[ $tracked ]->status === 'active', 'a reminder follows its meeting back off the calendar' );

// The calendar event is removed while the meeting remains: the reminder stays with the meeting.
$GLOBALS['cal_items'][7] = [ $calendar_event ];
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'updated' );
$GLOBALS['cal_items'][7] = [ $meeting_item ];
IARF_Personal_Calendar_Reminder_Service::event_changed( 9, 'deleted' );
reminder_assert( $GLOBALS['wpdb']->rows[ $tracked ]->item_key === 'meeting:7' && $GLOBALS['wpdb']->rows[ $tracked ]->status === 'active', 'a removed calendar event keeps the reminder on the meeting that remains' );

// Nothing the reminder follows remains: it is cancelled.
$GLOBALS['cal_items'][7] = [];
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'deleted' );
reminder_assert( $GLOBALS['wpdb']->rows[ $tracked ]->status === 'cancelled', 'a reminder is cancelled only when nothing it follows remains' );

// The item already has a reminder at the same lead: the moving one gives way, the other is kept.
$GLOBALS['cal_items'][7] = [ $meeting_item ];
$service->upsert_reminder( 7, [ 'item_id' => 'meeting:7', 'lead_minutes' => 60, 'channels' => [ 'email' ] ] );
$GLOBALS['cal_items'][7] = [ $calendar_event ];
$event_reminder = $service->upsert_reminder( 7, [ 'item_id' => 'event:9', 'lead_minutes' => 60, 'channels' => [ 'email' ] ] );
reminder_assert( ! is_wp_error( $event_reminder ), 'a reminder can be set on the calendar event' );
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'updated' );
reminder_assert( $GLOBALS['wpdb']->rows[ $tracked ]->status === 'cancelled' && $GLOBALS['wpdb']->rows[ (int) $event_reminder['id'] ]->status === 'active', 'a reminder whose item already has one at the same lead gives way to it' );

// A finished reminder for the same item and lead time gives up the key: the moving reminder takes it and the record is kept.
$GLOBALS['cal_items'][7] = [ $calendar_event ];
$finished_id = (int) $service->upsert_reminder( 7, [ 'item_id' => 'event:9', 'lead_minutes' => 120, 'channels' => [ 'email' ] ] )['id'];
$GLOBALS['wpdb']->rows[ $finished_id ]->status = 'sent';
$GLOBALS['cal_items'][7] = [ $meeting_item ];
$moving_id = (int) $service->upsert_reminder( 7, [ 'item_id' => 'meeting:7', 'lead_minutes' => 120, 'channels' => [ 'email' ] ] )['id'];
$GLOBALS['cal_items'][7] = [ $calendar_event ];
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'updated' );
reminder_assert( $GLOBALS['wpdb']->rows[ $moving_id ]->item_key === 'event:9' && $GLOBALS['wpdb']->rows[ $moving_id ]->status === 'active', 'a reminder takes the key of a finished reminder for the same item and lead time' );
reminder_assert( $GLOBALS['wpdb']->rows[ $finished_id ]->item_key === 'retired:' . $finished_id && $GLOBALS['wpdb']->rows[ $finished_id ]->status === 'sent', 'the finished reminder keeps its record under a retired key' );

// A due reminder whose item has moved on the calendar is sent under the item's new key, not expired.
$GLOBALS['cal_items'][7] = [ $meeting_item ];
$due_id = (int) $service->upsert_reminder( 7, [ 'item_id' => 'meeting:7', 'lead_minutes' => 15, 'channels' => [ 'email' ] ] )['id'];
$GLOBALS['cal_items'][7] = [ $calendar_event ];
$GLOBALS['wpdb']->rows[ $due_id ]->notify_at = gmdate( 'Y-m-d H:i:s', time() - 60 );
$GLOBALS['email'] = null;
IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder( $due_id, (int) $GLOBALS['wpdb']->rows[ $due_id ]->revision );
reminder_assert( is_array( $GLOBALS['email'] ) && $GLOBALS['wpdb']->rows[ $due_id ]->status === 'sent' && $GLOBALS['wpdb']->rows[ $due_id ]->item_key === 'event:9', 'a due reminder whose item moved is sent under the new key, not expired' );

// A group meeting that goes away is not matched to a private meeting that has the same number.
$GLOBALS['cal_items'][7] = [ $meeting_item ];
$group_id = (int) $service->upsert_reminder( 7, [ 'item_id' => 'meeting:7', 'lead_minutes' => 30, 'channels' => [ 'email' ] ] )['id'];
$GLOBALS['cal_items'][7] = [ array(
    'id' => 'personal-meeting:7', 'event_id' => 0, 'meeting_id' => 7, 'course_id' => 0, 'syllabus_id' => 0, 'group_id' => 0,
    'title' => 'Private', 'action_url' => '', 'url' => '', 'allDay' => false, 'start' => '2027-02-01T10:00:00Z', 'timezone' => 'UTC',
) ];
IARF_Personal_Calendar_Reminder_Service::meeting_changed( 7, 'deleted' );
reminder_assert( $GLOBALS['wpdb']->rows[ $group_id ]->status === 'cancelled' && $GLOBALS['wpdb']->rows[ $group_id ]->item_key === 'meeting:7', 'a group reminder is not moved onto a private meeting with the same number' );

// Replies. A member who said they cannot come to the present start of a private meeting gets no reminder, and the reminder
// waits for another start. The kind of the gathering comes from the item: a group meeting with the same number is another gathering.
$private_start = gmdate( 'Y-m-d\TH:i:s\Z', time() + 2 * 86400 );
$private_item  = array(
    'id' => 'personal-meeting:7', 'event_id' => 0, 'meeting_id' => 7, 'course_id' => 0, 'syllabus_id' => 0, 'group_id' => 0,
    'title' => 'Private', 'action_url' => '', 'url' => '', 'allDay' => false, 'start' => $private_start, 'timezone' => 'UTC',
    'attendance' => array( 'kind' => 'private_meeting', 'id' => 7 ),
);
$private_utc = gmdate( 'Y-m-d H:i:s', strtotime( $private_start ) );
$due_reminder = static function ( int $lead_minutes ) use ( $service ): int {
    $id = (int) $service->upsert_reminder( 7, array( 'item_id' => 'personal-meeting:7', 'lead_minutes' => $lead_minutes, 'channels' => array( 'email' ) ) )['id'];
    $GLOBALS['wpdb']->rows[ $id ]->notify_at = gmdate( 'Y-m-d H:i:s', time() - 60 );
    return $id;
};

IARF_Attendance_Replies::$declined = array( 'private_meeting:7:7:' . $private_utc => true );
$GLOBALS['cal_items'][7] = array( $private_item );
$declined_id = $due_reminder( 120 );
$GLOBALS['email'] = null;
IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder( $declined_id, (int) $GLOBALS['wpdb']->rows[ $declined_id ]->revision );
reminder_assert( null === $GLOBALS['email'] && 'suspended' === $GLOBALS['wpdb']->rows[ $declined_id ]->status, 'a member who said no for the present start is not reminded, and the reminder waits' );
// Another title changes nothing about it; another start does, for which the "no" does not count.
$GLOBALS['cal_items'][7] = array( array( 'title' => 'Renamed' ) + $private_item );
$GLOBALS['wpdb']->rows[ $declined_id ]->lead_minutes = 4 * 1440;
IARF_Personal_Calendar_Reminder_Service::personal_meeting_changed( 7, 'updated' );
reminder_assert( 'suspended' === $GLOBALS['wpdb']->rows[ $declined_id ]->status, 'a reminder held back by a no goes on waiting while the start stays' );
$later_start = gmdate( 'Y-m-d\TH:i:s\Z', time() + 9 * 86400 );
$GLOBALS['cal_items'][7] = array( array( 'start' => $later_start ) + $private_item );
IARF_Personal_Calendar_Reminder_Service::personal_meeting_changed( 7, 'updated' );
$followed = $GLOBALS['wpdb']->rows[ $declined_id ];
reminder_assert( 'active' === $followed->status && gmdate( 'Y-m-d H:i:s', strtotime( $later_start ) ) === $followed->start_at, 'and follows the meeting to a later start' );
unset( $GLOBALS['wpdb']->rows[ $declined_id ] );

IARF_Attendance_Replies::$declined = array( 'meeting:7:7:' . $private_utc => true );
$GLOBALS['cal_items'][7] = array( $private_item );
$other_id = $due_reminder( 60 );
$GLOBALS['email'] = null;
IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder( $other_id, (int) $GLOBALS['wpdb']->rows[ $other_id ]->revision );
reminder_assert( is_array( $GLOBALS['email'] ) && 'sent' === $GLOBALS['wpdb']->rows[ $other_id ]->status, 'a no to a group meeting with the same number does not stop the private meeting reminder' );

IARF_Attendance_Replies::$declined = array( 'private_meeting:7:7:' . gmdate( 'Y-m-d H:i:s', time() + 5 * 86400 ) => true );
$GLOBALS['cal_items'][7] = array( $private_item );
$moved_id = $due_reminder( 30 );
$GLOBALS['email'] = null;
IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder( $moved_id, (int) $GLOBALS['wpdb']->rows[ $moved_id ]->revision );
reminder_assert( is_array( $GLOBALS['email'] ) && 'sent' === $GLOBALS['wpdb']->rows[ $moved_id ]->status, 'a no for an earlier start of a moved item does not stop the reminder' );

// An all-day event starts at midnight in its own zone, which its item writes as a bare date. A "no" for that midnight counts.
if ( ! class_exists( 'IARF_Cal_Database', false ) ) {
    final class IARF_Cal_Database {
        public static ?object $event = null;
        public static function get_event( int $event_id ): ?object {
            return self::$event && $event_id === (int) self::$event->id ? self::$event : null;
        }
    }
}
$day      = gmdate( 'Y-m-d', time() + 3 * 86400 );
$midnight = ( new DateTimeImmutable( $day . ' 00:00:00', new DateTimeZone( 'Europe/Warsaw' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
$all_day_event = (object) array( 'id' => 9, 'start_date' => $midnight, 'event_type' => 'single', 'parent_id' => 0, 'recurrence_id' => '', 'source_type' => '', 'source_id' => 0, 'ask_attendance' => 1 );
$all_day_item  = array(
    'id' => 'event:9', 'event_id' => 9, 'meeting_id' => 0, 'course_id' => 0, 'syllabus_id' => 0, 'group_id' => 0,
    'title' => 'Open day', 'action_url' => '', 'url' => '', 'allDay' => true, 'start' => $day, 'timezone' => 'Europe/Warsaw',
    'attendance' => array( 'kind' => 'event', 'id' => 9 ),
);
IARF_Cal_Database::$event = $all_day_event;
foreach ( array( 'no' => array( 'event:9:7:' . $midnight => true ), 'nothing' => array() ) as $answer => $declined ) {
    IARF_Attendance_Replies::$declined = $declined;
    $GLOBALS['cal_items'][7] = array( $all_day_item );
    $id = (int) $service->upsert_reminder( 7, array( 'item_id' => 'event:9', 'lead_minutes' => 'no' === $answer ? 120 : 60, 'channels' => array( 'email' ) ) )['id'];
    $GLOBALS['wpdb']->rows[ $id ]->notify_at = gmdate( 'Y-m-d H:i:s', time() - 60 );
    $GLOBALS['email'] = null;
    IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder( $id, (int) $GLOBALS['wpdb']->rows[ $id ]->revision );
    reminder_assert( ( 'no' === $answer ) === ( null === $GLOBALS['email'] ), "an all-day event with the answer {$answer} is reminded only when nobody said no" );
}
IARF_Attendance_Replies::$declined = array();

echo "Personal calendar reminder all-day tests passed.\n";
