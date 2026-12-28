<?php
/**
 * The event card in a message: the labels follow the recipient's language, the
 * time reads in the recipient's zone with the event's zone beside it, and an
 * all-day event names its date only.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['card_locales'] = [ 12 => 'de_DE', 13 => '' ];
$GLOBALS['card_zones'] = [ 12 => [ 'zone' => 'America/New_York', 'source' => 'calendar' ] ];
$GLOBALS['card_event'] = null;
$GLOBALS['card_catalogue'] = [
    'de_DE' => [
        'Date:' => 'Datum:',
        'Event' => 'Veranstaltung',
        'Physical' => 'Physisch',
    ],
];

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) {
    $locale = class_exists( 'IARF_Mail_Locale' ) ? IARF_Mail_Locale::active_locale() : null;
    return $GLOBALS['card_catalogue'][ $locale ][ $text ] ?? $text;
}
function _x( $text, $context = '', $domain = '' ) { return $text; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function esc_url( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_trim_words( $text, $words = 55, $more = '...' ) { return $text; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function wp_date( $format, $time, $timezone ) { return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $timezone )->format( $format ); }
function get_user_meta( $user_id, $key, $single = false ) {
    return 'locale' === $key ? ( $GLOBALS['card_locales'][ (int) $user_id ] ?? '' ) : '';
}
function get_available_languages() { return [ 'de_DE' ]; }
function iarf_canonical_iana_timezone( string $zone ): string {
    return in_array( $zone, [ 'UTC', 'Europe/Warsaw', 'America/New_York' ], true ) ? $zone : '';
}
function iarf_member_message_timezone( int $user_id ): array {
    return $GLOBALS['card_zones'][ $user_id ] ?? [ 'zone' => 'UTC', 'source' => 'utc' ];
}

final class IARF_Cal_Database {
    public static function get_viewable_event( $id ) { return $GLOBALS['card_event']; }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

function card_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
}

$content = '[iarf-cal-activity-card event_id="5"]';
$GLOBALS['card_event'] = (object) [
    'id' => 5, 'title' => 'Sunrise Service', 'description' => '', 'start_date' => '2027-01-15 12:00:00',
    'event_timezone' => 'Europe/Warsaw', 'all_day' => 0, 'location_type' => 'physical', 'country' => 'Poland',
];

$english = iarf_render_notification_calendar_event_card( $content );
card_assert( str_contains( $english, '<strong>Date:</strong> Fri, Jan 15, 2027 1:00 PM CET' ), 'without a recipient the card reads the event zone' );

$german = iarf_render_notification_calendar_event_card( $content, null, 12 );
card_assert( str_contains( $german, '<strong>Datum:</strong>' ) && ! str_contains( $german, '<strong>Date:</strong>' ), 'the date label follows the recipient language' );
card_assert( str_contains( $german, 'Veranstaltung' ), 'the badge follows the recipient language' );
card_assert( str_contains( $german, 'Physisch (Poland)' ), 'the location type follows the recipient language' );
card_assert( str_contains( $german, 'Fri, Jan 15, 2027 7:00 AM EST (1:00 PM CET)' ), 'the recipient zone comes first and the event zone follows in brackets' );

$unknown = iarf_render_notification_calendar_event_card( $content, null, 13 );
card_assert( str_contains( $unknown, 'Fri, Jan 15, 2027 1:00 PM CET' ) && ! str_contains( $unknown, '(1:00 PM CET)' ) && ! str_contains( $unknown, 'UTC' ), 'a recipient with no known zone reads the event zone, never UTC' );

$GLOBALS['card_event'] = (object) [
    'id' => 6, 'title' => 'Retreat', 'description' => '', 'start_date' => '2027-01-15 05:00:00',
    'event_timezone' => 'America/New_York', 'all_day' => 1, 'location_type' => 'online', 'country' => '',
];
$all_day = iarf_render_notification_calendar_event_card( '[iarf-cal-activity-card event_id="6"]', null, 12 );
card_assert( str_contains( $all_day, 'Fri, Jan 15, 2027</div>' ) && ! str_contains( $all_day, ' AM' ) && ! str_contains( $all_day, ' PM' ), 'an all-day event names its date and no clock time' );
card_assert( str_contains( $all_day, 'Online Event' ), 'an online event keeps its location label' );

echo "Calendar event card locale and zone tests passed.\n";
