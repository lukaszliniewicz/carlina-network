<?php
/**
 * The iCalendar files of the event export, the personal calendar and the meeting files, compared with the fixtures
 * recorded beside this test. Only the DTSTAMP values differ from run to run, and the fixtures hold them masked.
 * The second half checks the shared writer's rules on their own: escaping, folding, property order and line endings.
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/ics/render.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-ics-writer.php';

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "iCalendar writer test failed: {$message}\n" );
        exit( 1 );
    }
};

$first_difference = static function ( string $actual, string $expected ): int {
    $length = min( strlen( $actual ), strlen( $expected ) );
    for ( $offset = 0; $offset < $length; $offset++ ) {
        if ( $actual[ $offset ] !== $expected[ $offset ] ) {
            return $offset;
        }
    }
    return $length;
};

$outputs  = ics_fixture_render();
$recorded = [];
foreach ( glob( __DIR__ . '/fixtures/ics/recorded/*.ics' ) ?: [] as $file ) {
    $recorded[ basename( $file, '.ics' ) ] = (string) file_get_contents( $file );
}
ksort( $recorded );

$assert( array_keys( $outputs ) === array_keys( $recorded ), 'the writers and the recorded fixtures cover different cases' );
foreach ( $outputs as $name => $ics ) {
    $expected = $recorded[ $name ];
    $assert(
        $ics === $expected,
        sprintf( '%s differs from its fixture at byte %d', $name, $first_difference( $ics, $expected ) )
    );
}

// The shared writer on its own.
$check_fold = static function ( string $line, string $label ) use ( $assert ): void {
    $parts = IARF_ICS_Writer::fold( $line );
    foreach ( $parts as $index => $part ) {
        $assert( strlen( $part ) <= 75, "{$label}: part " . ( $index + 1 ) . ' is longer than 75 octets' );
        if ( $index > 0 ) {
            $assert( str_starts_with( $part, ' ' ), "{$label}: continuation " . ( $index + 1 ) . ' does not start with a space' );
        }
    }
    $pieces = array_map( static fn( string $part, int $index ): string => 0 === $index ? $part : substr( $part, 1 ), $parts, array_keys( $parts ) );
    $assert( implode( '', $pieces ) === $line, "{$label}: the parts do not join back to the line" );
    if ( mb_check_encoding( $line, 'UTF-8' ) ) {
        foreach ( $pieces as $index => $piece ) {
            $assert( mb_check_encoding( $piece, 'UTF-8' ), "{$label}: part " . ( $index + 1 ) . ' splits a character' );
        }
    }
};

$assert( array( str_repeat( 'a', 75 ) ) === IARF_ICS_Writer::fold( str_repeat( 'a', 75 ) ), 'a 75-octet line is not folded' );
$assert( 2 === count( IARF_ICS_Writer::fold( str_repeat( 'a', 76 ) ) ), 'a 76-octet line folds once' );
$assert( 3 === count( IARF_ICS_Writer::fold( str_repeat( 'a', 150 ) ) ), 'a 150-octet line folds into three parts' );
$check_fold( str_repeat( 'a', 76 ), 'a 76-octet line' );
$check_fold( str_repeat( 'a', 150 ), 'a 150-octet line' );
$check_fold( str_repeat( "\u{e9}", 40 ), 'two-octet characters' );
$check_fold( str_repeat( "\u{1F389}", 30 ), 'four-octet characters' );
$check_fold( str_repeat( "\xC3", 80 ), 'bytes that are not UTF-8' );

$assert( 'a\\\\b\\;c\\,d' === IARF_ICS_Writer::text( 'a\\b;c,d' ), 'text escapes the backslash, the semicolon and the comma' );
$assert( 'x\\ny\\nz\\nw' === IARF_ICS_Writer::text( "x\r\ny\rz\nw" ), 'text writes each kind of line break as \\n' );

$assert(
    array( 'BEGIN:VEVENT', 'UID:u1', 'DTSTAMP:S', 'DTSTART:20260101T100000Z', 'DTEND:20260101T110000Z', 'SUMMARY:Tea\\, cake\\; more', 'END:VEVENT' )
        === IARF_ICS_Writer::event( array( 'uid' => 'u1', 'stamp' => 'S', 'start' => '20260101T100000Z', 'end' => '20260101T110000Z', 'summary' => 'Tea, cake; more' ) ),
    'an event with only its required fields keeps the order and leaves out the optional ones'
);
$assert(
    array(
        'BEGIN:VEVENT', 'UID:u2', 'DTSTAMP:S', 'SEQUENCE:0', 'DTSTART;VALUE=DATE:20260101', 'DTEND;VALUE=DATE:20260102',
        'SUMMARY:Day', 'DESCRIPTION:', 'LOCATION:Hall', 'URL:', 'CATEGORIES:x\\,y', 'STATUS:CONFIRMED', 'TRANSP:OPAQUE', 'END:VEVENT',
    ) === IARF_ICS_Writer::event(
        array(
            'uid' => 'u2', 'stamp' => 'S', 'all_day' => true, 'start' => '20260101', 'end' => '20260102', 'sequence' => 0,
            'summary' => 'Day', 'description' => '', 'location' => 'Hall', 'url' => '', 'categories' => 'x,y',
            'status' => 'CONFIRMED', 'transp' => 'OPAQUE',
        )
    ),
    'optional properties keep their order, an empty text is written and a null one is left out'
);

$calendar = IARF_ICS_Writer::calendar(
    array( 'PRODID:-//Test//EN', 'X-WR-CALNAME:' . IARF_ICS_Writer::text( 'Calendar, one' ) ),
    array( array( 'uid' => 'u3', 'stamp' => 'S', 'start' => '20260101T100000Z', 'end' => '20260101T110000Z', 'summary' => 'Long ' . str_repeat( 'x', 90 ) ) )
);
$assert( str_starts_with( $calendar, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nX-WR-CALNAME:Calendar\\, one\r\n" ), 'the calendar opens with its version and the envelope the caller gave' );
$assert( str_ends_with( $calendar, "END:VCALENDAR\r\n" ), 'the calendar ends with END:VCALENDAR and CRLF' );
$assert( ! preg_match( '/(?<!\r)\n|\r(?!\n)/', $calendar ), 'every line ends with CRLF and no bare LF or CR is left' );
$assert( str_contains( $calendar, "\r\n " ), 'a long summary is folded with a leading space' );
foreach ( explode( "\r\n", rtrim( $calendar, "\r\n" ) ) as $line ) {
    $assert( strlen( $line ) <= 75, 'a calendar line is longer than 75 octets' );
}

// The meeting file, where it differs from the old writer on purpose: a lone carriage return is a line break (it was
// dropped), a long line is folded (it was not), and the file ends with CRLF (it did not).
$meeting_ics = (string) ( new IARF_Meetings_Service() )->generate_ics_file(
    array(
        'id'               => 9,
        'title'            => 'Board',
        'start_at'         => '2026-08-12 13:00:00',
        'duration_minutes' => 60,
        'description'      => "one\rtwo",
        'zoom_join_url'    => 'https://zoom.example.test/j/123456789?pwd=' . str_repeat( 'x', 60 ),
    )
);
$assert( str_contains( $meeting_ics, 'DESCRIPTION:one\\ntwo' ), 'a lone carriage return in a meeting description is written as a line break' );
$assert( str_ends_with( $meeting_ics, "END:VCALENDAR\r\n" ), 'the meeting file ends with CRLF' );
foreach ( explode( "\r\n", rtrim( $meeting_ics, "\r\n" ) ) as $line ) {
    $assert( strlen( $line ) <= 75, 'a meeting file line is longer than 75 octets' );
}

// A feed event whose timed date cannot be read is left out; the events around it stay.
$feed_service = new IARF_Personal_Calendar_Service();
$feed_to_ics  = new ReflectionMethod( IARF_Personal_Calendar_Service::class, 'calendar_to_ics' );
$feed         = (string) $feed_to_ics->invoke(
    $feed_service,
    array(
        array( 'start' => '2026-08-12T13:00:00Z', 'end' => 'not a date', 'title' => 'Broken', 'ics_uid' => 'broken@test' ),
        array( 'start' => '2026-08-13T13:00:00Z', 'end' => '2026-08-13T14:00:00Z', 'title' => 'Kept', 'ics_uid' => 'kept@test' ),
    ),
    'Bad dates'
);
$assert( ! str_contains( $feed, 'broken@test' ) && str_contains( $feed, 'kept@test' ), 'an event with a date that cannot be read is left out of the feed' );
$assert( 1 === substr_count( $feed, 'BEGIN:VEVENT' ), 'only the readable event is written' );

echo "iCalendar writer test passed.\n";
