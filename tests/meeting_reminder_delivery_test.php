<?php
/** Channel wiring and permission-safe notification presentation without real transports. */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $text, $domain = '' ) {
    $locale = class_exists( 'IARF_Mail_Locale' ) ? IARF_Mail_Locale::active_locale() : null;
    return $GLOBALS['catalogue'][ $locale ][ $text ] ?? $text;
}
function get_user_meta( $user_id, $key, $single = false ) { return 'locale' === $key ? ( $GLOBALS['user_locale'][ (int) $user_id ] ?? '' ) : ''; }
function get_available_languages() { return [ 'de_DE' ]; }
function get_current_user_id() { return 9; }
function groups_get_group( $args ) { return (object) [ 'slug' => 'council' ]; }
function home_url( $path ) { return 'https://example.test' . $path; }
function get_userdata( $id ) { return (object) [ 'ID' => $id, 'user_email' => 'member@example.test', 'display_name' => 'Alice & Bob', 'user_nicename' => 'alice' ]; }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function wp_kses_post( $value ) { return $value; }
/** Stand-in for WordPress's paragraph function: blank lines split paragraphs, and text that is already a paragraph is left as it is. */
function wpautop( string $text ): string {
    if ( str_starts_with( trim( $text ), '<p' ) ) return $text;
    $paragraphs = preg_split( "/\n\s*\n/", trim( $text ) ) ?: [];
    return implode( "\n", array_map( static fn( string $paragraph ): string => '<p>' . $paragraph . '</p>', $paragraphs ) );
}
function wp_date( $format, $time, $timezone ) { return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $timezone )->format( $format ); }
function get_site_icon_url( $size ) { return 'https://example.test/icon.png'; }
function current_time( $type, $gmt = false ) { return '2027-01-01 12:00:00'; }
function _x( $text, $context = '', $domain = '' ) { return $text; }
function iarf_canonical_iana_timezone( $zone ) { return in_array( $zone, [ 'UTC', 'Europe/Warsaw', 'America/New_York' ], true ) ? $zone : ''; }
function iarf_member_message_timezone( int $user_id ): array { return $GLOBALS['member_zone'] ?? [ 'zone' => 'UTC', 'source' => 'utc' ]; }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function iarf_send_web_push( $id, $payload ) { $GLOBALS['push'] = [ $id, $payload ]; return true; }
function bp_notifications_add_notification( $payload ) { $GLOBALS['in_app'] = $payload; return 12; }
function iarf_build_html_email_cta_row( $url, $text ) { return '<a href="' . esc_url( $url ) . '">' . esc_html( $text ) . '</a>'; }
/** The reply row is built and tested with the real mail module in attendance_mail_test.php; this test asks nobody. */
function iarf_email_meeting_reply_row( int $meeting_id, int $user_id, string $meeting_url ): string { return ''; }
function iarf_build_plain_email_reply_text( string $meeting_url ): string { return ''; }
function iarf_get_email_template( $args ) { $GLOBALS['template'] = $args; return '<main>' . $args['content'] . '</main>'; }
class IARF_Outbound_Email {
    public function __construct( public array $payload ) {}
    /** The real conversion is read in attendance_mail_test.php. */
    public static function plain_text_from_html( $html ) { return trim( strip_tags( str_replace( '</p>', "\n", $html ) ) ); }
}
class IARF_Email_Delivery_Service {
    public static function dispatch( $email ) { $GLOBALS['email'] = $email->payload; return true; }
}
class IARF_Meeting_Artifact_Read_Store {
    public function rows( $meeting, $group ) { return $GLOBALS['artifact_error'] ?? [ (object) [ 'id' => 1 ], (object) [ 'id' => 2 ] ]; }
}
class IARF_Meetings_Service {
    public function get_artifact_payload( $artifact ) {
        return $artifact->id === 1 ? [ 'title' => 'Agenda & notes', 'url' => 'https://docs.google.com/document/d/doc/edit' ] : [ 'file_name' => 'Brief.pdf', 'provider' => 'local', 'download_url' => 'https://example.test/protected-download/2' ];
    }
}
class IARF_Meeting_Reminder_Service {
    public static function notification_snapshot( $id, $recipient ) { return $GLOBALS['snapshot']; }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/meeting-reminders.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
function meeting_delivery_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
}
$meeting = (object) [ 'id' => 7, 'group_id' => 42, 'title' => 'Quarterly planning', 'timezone' => 'Europe/Warsaw', 'start_at' => '2027-01-15 12:00:00', 'description' => '<p>Discuss the plan.</p>' ];
$occurrence = (object) [ 'id' => 90 ];
$url = 'https://example.test/network/groups/council/meetings/7';
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'email', 9, $meeting, $occurrence ), 'email uses the existing delivery service' );
meeting_delivery_assert( $GLOBALS['email']['stream'] === 'reminder' && $GLOBALS['email']['recipient_user_id'] === 9, 'email retains recipient and reminder stream' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], 'Alice &amp; Bob' ), 'email escapes the recipient name' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], '1:00 PM CET' ) && ! str_contains( $GLOBALS['email']['html'], 'UTC' ), 'a member with no known zone reads the meeting timezone, never UTC' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], 'Agenda &amp; notes' ), 'an external material is linked by its own address' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], 'href="' . $url . '">Brief.pdf<' ), 'a stored file is linked through the meeting page, where access is checked' );
meeting_delivery_assert( ! str_contains( $GLOBALS['email']['html'], 'protected-download' ), 'a stored file is never mailed with its own download address' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], $url ) && str_contains( $GLOBALS['template']['footer_link'], '/members/alice/settings/notifications' ), 'meeting and notification preference links are usable' );
$plainMeeting = (object) array_merge( (array) $meeting, [ 'description' => "Agenda:\nItem one\n\nItem two" ] );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'email', 9, $plainMeeting, $occurrence ), 'email sends a meeting with a plain description' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], "<p>Agenda:\nItem one</p>\n<p>Item two</p>" ) && ! str_contains( $GLOBALS['email']['html'], '<p><p>' ), 'line breaks in a plain description become paragraphs once' );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'push', 9, $meeting, $occurrence ) && $GLOBALS['push'][1]['url'] === $url && $GLOBALS['push'][1]['tag'] === 'meeting-reminder-90', 'push links and occurrence tags are scoped' );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'in_app', 9, $meeting, $occurrence ) && $GLOBALS['in_app']['secondary_item_id'] === 90 && $GLOBALS['in_app']['component_action'] === 'meeting_reminder', 'in-app delivery points to the occurrence formatter' );
$GLOBALS['snapshot'] = [ 'title' => 'Quarterly planning', 'url' => $url ];
meeting_delivery_assert( iarf_format_notification_manual( 'groups', 'meeting_reminder', 7, 90 )['link'] === $url, 'authorized snapshot formats the reminder' );
$GLOBALS['snapshot'] = new WP_Error();
$formatted = iarf_format_notification_manual( 'groups', 'meeting_reminder', 7, 90 );
meeting_delivery_assert( $formatted['text'] === 'Meeting reminder' && ! str_contains( $formatted['link'], '/meetings/7' ), 'lost access reveals no meeting title or link' );
$GLOBALS['artifact_error'] = new WP_Error();
meeting_delivery_assert( ! iarf_send_meeting_reminder_channel( 'email', 9, $meeting, $occurrence ), 'material read failures remain retryable instead of silently omitting materials' );
unset( $GLOBALS['artifact_error'] );
$GLOBALS['member_zone'] = [ 'zone' => 'America/New_York', 'source' => 'calendar' ];
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'email', 9, $meeting, $occurrence ), 'email sends for a member with a known zone' );
meeting_delivery_assert( str_contains( $GLOBALS['email']['html'], 'Fri, Jan 15, 2027 7:00 AM EST (1:00 PM CET)' ), 'the member zone comes first and the meeting zone follows in brackets' );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'push', 9, $meeting, $occurrence ) && str_contains( $GLOBALS['push'][1]['body'], 'Fri, Jan 15, 2027 7:00 AM EST (1:00 PM CET)' ), 'push text uses the same member-first time' );
$GLOBALS['member_zone'] = [ 'zone' => 'Europe/Warsaw', 'source' => 'calendar' ];
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'push', 9, $meeting, $occurrence ) && str_contains( $GLOBALS['push'][1]['body'], 'starts Fri, Jan 15, 2027 1:00 PM CET.' ), 'no brackets when the member and the meeting share the clock time' );
$GLOBALS['catalogue'] = [
    'de_DE' => [
        'Hi %s,' => 'Hallo %s,',
        'Reminder: %s' => 'Erinnerung: %s',
        'Meeting reminder' => 'Besprechungserinnerung',
        'View meeting' => 'Besprechung ansehen',
        '%1$s starts %2$s.' => '%s beginnt %s.',
    ],
];
$GLOBALS['user_locale'] = [ 9 => 'de_DE' ];
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'email', 9, $meeting, $occurrence ), 'email sends in the member language' );
meeting_delivery_assert( $GLOBALS['email']['subject'] === 'Erinnerung: Quarterly planning' && str_contains( $GLOBALS['email']['html'], 'Hallo Alice &amp; Bob,' ) && str_contains( $GLOBALS['email']['html'], 'Besprechung ansehen' ), 'email subject, greeting and button follow the member locale' );
meeting_delivery_assert( $GLOBALS['template']['header_label'] === 'Besprechungserinnerung', 'the email frame label follows the member locale' );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'push', 9, $meeting, $occurrence ) && $GLOBALS['push'][1]['title'] === 'Besprechungserinnerung' && str_contains( $GLOBALS['push'][1]['body'], 'Quarterly planning beginnt' ), 'push title and body follow the member locale' );
meeting_delivery_assert( IARF_Mail_Locale::active_locale() === null, 'the member locale is restored after the reminder' );
$GLOBALS['user_locale'] = [];
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'push', 9, $meeting, $occurrence ) && $GLOBALS['push'][1]['title'] === 'Meeting reminder', 'a member with no language choice reads English' );
define( 'HOUR_IN_SECONDS', 3600 );
$soon = (object) array_merge( (array) $meeting, [ 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 1800 ), 'zoom_join_url' => 'https://zoom.us/j/123?pwd=abc', 'zoom_passcode' => 'p4ss' ] );
$later = (object) array_merge( (array) $meeting, [ 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ), 'zoom_join_url' => 'https://zoom.us/j/123?pwd=abc', 'zoom_passcode' => 'p4ss' ] );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'email', 9, $soon, $occurrence ) && str_contains( $GLOBALS['email']['html'], 'https://zoom.us/j/123?pwd=abc' ) && str_contains( $GLOBALS['email']['html'], 'Join meeting' ) && str_contains( $GLOBALS['email']['html'], 'Passcode: p4ss' ), 'a reminder sent an hour or less before the start carries the join button and passcode' );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'email', 9, $later, $occurrence ) && ! str_contains( $GLOBALS['email']['html'], 'zoom.us' ) && ! str_contains( $GLOBALS['email']['html'], 'Join meeting' ), 'a reminder sent a day ahead carries no join button' );
meeting_delivery_assert( iarf_send_meeting_reminder_channel( 'push', 9, $soon, $occurrence ) && ! str_contains( json_encode( $GLOBALS['push'][1] ), 'zoom.us' ) && ! str_contains( json_encode( $GLOBALS['push'][1] ), 'p4ss' ), 'the join address and the passcode never go into a push message' );
echo "Meeting reminder delivery tests passed.\n";
