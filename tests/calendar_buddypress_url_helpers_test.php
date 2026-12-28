<?php
/**
 * Calendar e-mails build their group and member links with the BuddyPress 12 helpers.
 * The old wrappers still answer, but each call logs a deprecation notice, so the new-event
 * group announcement and the personal reminder link must not reach them.
 */
declare( strict_types=1 );

$root     = dirname( __DIR__ );
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
$services = $root . '/wp-content/plugins/iarf-network/inc/services';

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $root . '/' );
}

$GLOBALS['deprecated_calls'] = array();
$GLOBALS['sent_emails']      = array();
$GLOBALS['push_calls']       = array();

function calendar_url_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar BuddyPress URL check failed: {$message}\n" );
        exit( 1 );
    }
}

function _deprecated_function( $function_name, $version, $replacement = '' ): void {
    $GLOBALS['deprecated_calls'][] = (string) $function_name;
}

function get_option( $name, $default = false ) {
    $options = array(
        'iarf_cal_notifications_disabled' => 0,
        'iarf_cal_event_url_base'         => 'event',
        'iarf_cal_default_page'           => 0,
    );
    return $options[ $name ] ?? $default;
}
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function home_url( $path = '' ): string { return 'https://example.test' . (string) $path; }
function trailingslashit( $value ): string { return rtrim( (string) $value, '/\\' ) . '/'; }
function get_bloginfo( $show = '' ): string { return 'Network'; }
function get_site_icon_url( $size = 0 ): string { return 'https://example.test/icon.png'; }
function get_user_meta( $user_id, $key = '', $single = false ) { return ''; }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ): string { return (string) $value; }
function esc_url_raw( $value ): string { return (string) $value; }
function iarf_canonical_iana_timezone( $timezone ): string { return (string) $timezone; }

function get_userdata( $user_id ) {
    return (object) array(
        'ID'            => (int) $user_id,
        'display_name'  => 'Ada Member',
        'user_email'    => 'ada@example.test',
        'user_nicename' => 'ada',
    );
}

function groups_get_group( $args ) {
    return (object) array( 'id' => 7, 'slug' => 'operations', 'name' => 'Operations' );
}

function groups_get_group_members( $args ) {
    return array( 'members' => array( (object) array( 'user_id' => 5 ) ) );
}

// BuddyPress 14 helpers, with the 12.0 deprecated wrappers behaving as bp-core/deprecated/12.0.php does.
function bp_get_group_url( $group = 0, $path_chunks = array() ): string {
    return 'https://example.test/network/groups/' . $group->slug . '/';
}
function bp_get_group_permalink( $group = false ): string {
    _deprecated_function( __FUNCTION__, '12.0.0', 'bp_get_group_url()' );
    return bp_get_group_url( $group );
}
function bp_members_get_user_slug( $user_id ): string { return 'ada'; }
function bp_core_get_username( $user_id = 0, $user_nicename = false, $user_login = false ): string {
    _deprecated_function( __FUNCTION__, '12.0.0', 'bp_members_get_user_slug()' );
    return 'ada';
}
function iarf_get_email_template( $args ): string { return (string) ( $args['content'] ?? '' ); }
function iarf_send_web_push( $user_id, $payload ): bool {
    $GLOBALS['push_calls'][] = array( 'user_id' => (int) $user_id, 'payload' => $payload );
    return true;
}

final class IARF_Outbound_Email {
    public array $data;
    public function __construct( array $data ) { $this->data = $data; }
}

final class IARF_Email_Delivery_Service {
    public static function dispatch( IARF_Outbound_Email $email ): bool {
        $GLOBALS['sent_emails'][] = $email->data;
        return true;
    }
}

require_once $calendar . '/includes/class-iarf-cal-helpers.php';
function iarf_member_message_timezone( int $user_id ): array { return array( 'zone' => 'UTC', 'source' => 'utc' ); }
function _x( $text, $context = '', $domain = '' ) { return $text; }
function __( $text, $domain = '' ) { return $text; }
function esc_html__( $text, $domain = '' ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function wp_date( $format, $timestamp, $timezone ) { return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone )->format( $format ); }
require_once dirname( $services ) . '/notifications/class-mail-locale.php';
require_once dirname( $services ) . '/notifications/calendar-time.php';
require_once $services . '/class-personal-calendar-reminder-service.php';

// New-event announcement to the working group.
$event = (object) array(
    'id'               => 11,
    'title'            => 'Spring planning',
    'description'      => 'Bring the draft agenda.',
    'slug'             => 'spring-planning',
    'start_date'       => '2027-03-01 18:00:00',
    'event_timezone'   => 'Europe/Warsaw',
    'all_day'          => 0,
    'recurrence_id'    => null,
    'recurrence_type'  => null,
    'working_group_id' => 7,
);
// Only the member visibility check is needed here; the database class itself is covered elsewhere.
final class IARF_Cal_Database {
	public static function user_can_view_event( $event, $user_id ) { return true; }
	public static function get_group_member_ids_after( $group_id, $after_user_id, $limit = 0 ) {
		$members = groups_get_group_members( array( 'group_id' => $group_id ) )['members'];
		return array_values( array_filter( array_map( static fn( $member ) => (int) $member->user_id, $members ), static fn( $id ) => $id > (int) $after_user_id ) );
	}
}
IARF_Cal_Helpers::send_new_group_event_notification( $event );

calendar_url_check( 1 === count( $GLOBALS['sent_emails'] ), 'the group announcement is sent to the member' );
calendar_url_check(
    str_contains( (string) $GLOBALS['sent_emails'][0]['plain_text'], 'View the group page:' . "\n" . 'https://example.test/network/groups/operations/' ),
    'the announcement links to the group page'
);
calendar_url_check( array() === $GLOBALS['deprecated_calls'], 'the announcement does not call a deprecated BuddyPress wrapper: ' . implode( ', ', $GLOBALS['deprecated_calls'] ) );

// Personal reminder: the profile link in the push payload is built from the member slug.
$GLOBALS['deprecated_calls'] = array();
$row = (object) array(
    'id'           => 3,
    'user_id'      => 5,
    'item_key'     => 'event:11',
    'event_id'     => 11,
    'meeting_id'   => 0,
    'syllabus_id'  => 0,
    'title'        => 'Spring planning',
    'start_at'     => '2027-03-01 17:00:00',
    'timezone'     => 'Europe/Warsaw',
    'all_day'      => 0,
    'action_url'   => '',
);
$send_channel = new ReflectionMethod( 'IARF_Personal_Calendar_Reminder_Service', 'send_channel' );
calendar_url_check( true === $send_channel->invoke( null, 'push', $row, array( 'timezone' => 'Europe/Warsaw' ) ), 'the reminder is handed to push delivery' );
calendar_url_check( 1 === count( $GLOBALS['push_calls'] ), 'one push notification is sent' );
calendar_url_check(
    'https://example.test/network/members/ada/calendar' === ( $GLOBALS['push_calls'][0]['payload']['url'] ?? '' ),
    'the reminder links to the member calendar by slug'
);
calendar_url_check( array() === $GLOBALS['deprecated_calls'], 'the reminder does not call a deprecated BuddyPress wrapper: ' . implode( ', ', $GLOBALS['deprecated_calls'] ) );

echo "Calendar BuddyPress URL helpers passed.\n";
