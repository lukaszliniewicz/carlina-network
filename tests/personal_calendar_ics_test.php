<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['iarf_calendar_test_meta'] = [];

function absint( $value ) { return abs( (int) $value ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_trim_words( $text, $words = 55, $more = '...' ) {
    $parts = preg_split( '/\s+/', trim( (string) $text ), -1, PREG_SPLIT_NO_EMPTY );
    return count( $parts ) > $words ? implode( ' ', array_slice( $parts, 0, $words ) ) . $more : implode( ' ', $parts );
}
function esc_url_raw( $value ) { return (string) $value; }
function home_url( $path = '/' ) { return 'https://www.example.org' . $path; }
function rest_url( $path = '' ) { return 'https://www.example.org/wp-json/' . ltrim( (string) $path, '/' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_salt( $scheme = 'auth' ) { return 'test-only-calendar-' . $scheme; }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'display_name' => 'Calendar Owner' ]; }
function get_bloginfo( $field = '' ) { return 'language' === $field ? 'en' : 'Generic Community'; }
function get_user_meta( $user_id, $key, $single = false ) {
    unset( $single );
    return $GLOBALS['iarf_calendar_test_meta'][ (int) $user_id ][ (string) $key ] ?? '';
}
function update_user_meta( $user_id, $key, $value ) {
    $GLOBALS['iarf_calendar_test_meta'][ (int) $user_id ][ (string) $key ] = $value;
    return true;
}
function add_user_meta( $user_id, $key, $value, $unique = false ) {
    if ( $unique && isset( $GLOBALS['iarf_calendar_test_meta'][ (int) $user_id ][ (string) $key ] ) ) {
        return false;
    }
    $GLOBALS['iarf_calendar_test_meta'][ (int) $user_id ][ (string) $key ] = $value;
    return true;
}
function delete_user_meta( $user_id, $key ) {
    $exists = isset( $GLOBALS['iarf_calendar_test_meta'][ (int) $user_id ][ (string) $key ] );
    unset( $GLOBALS['iarf_calendar_test_meta'][ (int) $user_id ][ (string) $key ] );
    return $exists;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Personal calendar ICS test failed: {$message}\n" );
        exit( 1 );
    }
};

$service = new IARF_Personal_Calendar_Service();
$method = new ReflectionMethod( $service, 'calendar_to_ics' );
$method->setAccessible( true );

$items = [
    [
        'id' => 'event:41',
        'ics_uid' => 'member37@example.org',
        'title' => 'A long multilingual title — Zażółć gęślą jaźń, with commas; and semicolons ' . str_repeat( 'x', 55 ),
        'description' => "First line\nSecond line, with punctuation;",
        'start' => '2026-08-12T12:30:00Z',
        'end' => '2026-08-12T13:45:00Z',
        'allDay' => false,
        'location' => 'Warsaw, Poland',
        'category' => 'Meeting',
        'action_url' => 'https://www.example.org/network/groups/test/meetings/41',
    ],
    [
        'id' => 'course:9',
        'ics_uid' => 'member38@example.org',
        'title' => 'All-day course',
        'description' => '',
        'start' => '2026-09-01',
        'end' => '2026-09-03',
        'allDay' => true,
        'location' => '',
        'category' => 'Course',
        'action_url' => 'https://www.example.org/network/courses/test',
    ],
];

$ics = $method->invoke( $service, $items, 'Calendar Owner — IARF Network', true );
$assert( str_starts_with( $ics, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n" ), 'missing RFC 5545 envelope' );
$assert( str_ends_with( $ics, "END:VCALENDAR\r\n" ), 'calendar does not end with CRLF' );
$assert( substr_count( $ics, 'BEGIN:VEVENT' ) === 2, 'wrong VEVENT count' );
$assert( str_contains( $ics, 'UID:member37@example.org' ), 'stable event UID missing' );
$assert( str_contains( $ics, 'DTSTART:20260812T123000Z' ), 'timed UTC start is incorrect' );
$assert( str_contains( $ics, 'DTSTART;VALUE=DATE:20260901' ), 'all-day start is incorrect' );
$assert( str_contains( $ics, 'DTEND;VALUE=DATE:20260903' ), 'exclusive all-day end was not preserved' );
$assert( str_contains( $ics, 'REFRESH-INTERVAL;VALUE=DURATION:PT6H' ), 'subscription refresh hint missing' );
$assert( str_contains( $ics, 'DESCRIPTION:First line\\nSecond line\\, with punctuation\\;' ), 'text escaping is incorrect' );
$assert( str_contains( $ics, 'PRODID:-//Generic Community//Calendar//EN' ), 'calendar product identity is not derived from the site brand' );

foreach ( explode( "\r\n", rtrim( $ics, "\r\n" ) ) as $line ) {
    $assert( strlen( $line ) <= 75, 'content line exceeds 75 octets' );
}

$feed = $service->activate_feed( 17 );
$assert( ! empty( $feed['active'] ), 'feed did not activate' );
$assert(
    preg_match( '#/calendar/feed/17/([a-f0-9]{24}\.[a-f0-9]{64})\.ics$#', (string) $feed['feed_url'], $matches ) === 1,
    'feed URL does not use the expected revocable bearer shape'
);
$validate = new ReflectionMethod( $service, 'validate_feed_token' );
$validate->setAccessible( true );
$assert( true === $validate->invoke( $service, 17, $matches[1] ), 'active feed token did not validate' );
$assert( false === $validate->invoke( $service, 18, $matches[1] ), 'feed token crossed user boundary' );
$service->revoke_feed( 17 );
$assert( false === $validate->invoke( $service, 17, $matches[1] ), 'revoked feed token still validates' );

// A private event's description reaches the feed whole, with its entities decoded. A list shows the short text of the
// same event, 36 words with an ellipsis, and the feed's location is decoded as well.
$personal = new ReflectionMethod( $service, 'personal_event_item' );
$personal->setAccessible( true );
$words = array_map( static fn( int $n ): string => 'word' . $n, range( 1, 50 ) );
$private = $personal->invoke( $service, [
    'id' => 7,
    'title' => 'Planning',
    'description' => '<p>Welcome.</p><p>Q&amp;A with the team ' . implode( ' ', $words ) . ' &lt;end&gt;</p>',
    'location' => 'Room &amp; hall',
    'starts_at' => '2026-08-12 12:30:00',
    'ends_at' => '2026-08-12 13:30:00',
    'all_day' => 0,
    'timezone' => 'UTC',
    'revision' => 1,
] );
$private_ics = preg_replace( "/\r\n[ \t]/", '', $method->invoke( $service, [ $private ], 'Planning' ) );
$assert( str_contains( $private_ics, 'word50 <end>' ), 'the feed must carry the whole description' );
$assert( str_contains( $private_ics, 'DESCRIPTION:Welcome.\\nQ&A with the team' ), 'the feed must decode entities and keep the paragraphs of the description' );
$assert( ! str_contains( $private_ics, '&amp;' ) && ! str_contains( $private_ics, '&lt;' ), 'the feed must not show entities' );
$assert( str_contains( $private_ics, 'LOCATION:Room & hall' ), 'the feed must decode entities in the location' );

$list_text = new ReflectionMethod( $service, 'list_text' );
$list_text->setAccessible( true );
$short = (string) $list_text->invoke( $service, $private['description'] );
$assert( str_ends_with( $short, '…' ), 'a list must end its short text with an ellipsis' );
$assert( 36 === count( preg_split( '/\s+/', trim( str_replace( '…', '', $short ) ) ) ), 'a list must show 36 words' );
$assert( str_contains( $short, 'Q&A with the team' ) && ! str_contains( $short, 'word50' ), 'a list must show decoded text, shortened' );

echo "Personal calendar ICS test passed.\n";
