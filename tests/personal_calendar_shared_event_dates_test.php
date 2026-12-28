<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

if ( ! class_exists( 'IARF_Cal_Helpers' ) ) {
    final class IARF_Cal_Helpers {
        public static function get_event_url( $event ) {
            return 'https://example.test/calendar-event/' . (int) $event->id;
        }
    }
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $text ) {
        return strip_tags( (string) $text );
    }
}

if ( ! function_exists( 'wp_trim_words' ) ) {
    function wp_trim_words( $text, $num_words = 55 ) {
        $words = preg_split( '/\s+/', trim( (string) $text ) );
        return implode( ' ', array_slice( $words ?: array(), 0, (int) $num_words ) );
    }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
    }
}

$default_source = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';
$source_path = getenv( 'PERSONAL_CALENDAR_SOURCE' ) ?: $default_source;
if ( ! is_file( $source_path ) || ! is_readable( $source_path ) ) {
    fwrite( STDERR, "Could not read calendar service source: {$source_path}\n" );
    exit( 1 );
}
require $source_path;

$service = new IARF_Personal_Calendar_Service();
$event_item = new ReflectionMethod( IARF_Personal_Calendar_Service::class, 'calendar_event_item' );
$event_item->setAccessible( true );
$mysql_utc = new ReflectionMethod( IARF_Personal_Calendar_Service::class, 'mysql_utc' );
$mysql_utc->setAccessible( true );

$checks = 0;
$failures = array();
$check = static function ( bool $condition, string $name, string $detail = '' ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( $condition ) {
        echo "PASS {$name}\n";
        return;
    }
    $failures[] = $name;
    fwrite( STDERR, 'FAIL ' . $name . ( '' !== $detail ? ': ' . $detail : '' ) . "\n" );
};
$same = static function ( $expected, $actual, string $name ) use ( $check ): void {
    $check( $expected === $actual, $name, 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
};
$make_event = static function ( array $overrides = array() ): object {
    return (object) array_merge( array(
        'id' => 501,
        'title' => 'Shared &amp; public event',
        'description' => '<p>Calendar description</p>',
        'start_date' => '2026-02-28 15:30:00',
        'end_date' => '2026-02-28 15:30:00',
        'all_day' => 1,
        'event_timezone' => 'Asia/Tokyo',
        'working_group_id' => 17,
        'source_type' => 'iarf_lms',
        'source_id' => 82,
        'source_sub_id' => 3,
        'location_detail' => 'Main room',
        'category_name' => 'Gathering',
    ), $overrides );
};
$project = static function ( array $overrides = array() ) use ( $event_item, $service, $make_event ): array {
    return $event_item->invoke( $service, $make_event( $overrides ), false );
};

echo "Calendar service source: {$source_path}\n";

$east = $project( array(
    'id' => 601,
    'start_date' => '2026-02-28 15:30:00',
    'end_date' => '2026-02-28 15:30:00',
    'event_timezone' => 'Asia/Tokyo',
) );
$same( '2026-03-01', $east['start'], 'east-of-UTC all-day start uses event date' );

$west = $project( array(
    'id' => 602,
    'start_date' => '2026-03-01 07:30:00',
    'end_date' => '2026-03-01 07:30:00',
    'event_timezone' => 'America/Los_Angeles',
) );
$same( '2026-02-28', $west['start'], 'west-of-UTC all-day start uses event date' );

$dst_span = $project( array(
    'id' => 603,
    'start_date' => '2026-03-28 12:00:00',
    'end_date' => '2026-03-29 12:00:00',
    'event_timezone' => 'Europe/Paris',
) );
$same( '2026-03-28', $dst_span['start'], 'multi-day event start across DST' );
$same( '2026-03-30', $dst_span['end'], 'inclusive all-day end advances one local calendar day across DST' );

$single_day = $project( array(
    'id' => 604,
    'start_date' => '2026-06-15 12:00:00',
    'end_date' => '',
    'event_timezone' => 'Europe/Paris',
) );
$same( '2026-06-15', $single_day['start'], 'all-day start with absent end' );
$same( '2026-06-16', $single_day['end'], 'absent all-day end produces one-day exclusive end' );

$utc_fallback = $project( array(
    'id' => 607,
    'start_date' => '2026-04-10 23:30:00',
    'end_date' => '2026-04-10 23:30:00',
    'event_timezone' => '',
) );
$same( '2026-04-10', $utc_fallback['start'], 'missing event timezone falls back to UTC for all-day start' );
$same( '2026-04-11', $utc_fallback['end'], 'missing event timezone falls back to UTC for all-day end' );
$same( 'UTC', $utc_fallback['timezone'], 'missing event timezone remains reported as UTC' );

$timed = $project( array(
    'id' => 605,
    'start_date' => '2026-02-28 23:30:00',
    'end_date' => '2026-03-01 01:15:00',
    'all_day' => 0,
    'event_timezone' => 'Asia/Tokyo',
) );
$same( '2026-02-28T23:30:00Z', $timed['start'], 'timed start stays UTC' );
$same( '2026-03-01T01:15:00Z', $timed['end'], 'timed end stays UTC' );

$same( '2026-01-01', $mysql_utc->invoke( $service, '2026-01-01 23:30:00', true ), 'default date-only timezone remains UTC' );
$same( null, $mysql_utc->invoke( $service, '' ), 'empty timestamp returns null' );
$same( null, $mysql_utc->invoke( $service, 'not a valid date', true ), 'invalid timestamp returns null' );

$same( true, $mysql_utc->getNumberOfParameters() >= 4, 'the source helper takes an output timezone' );
$invalid_zone = $project( array(
    'id' => 606,
    'event_timezone' => 'Mars/Olympus',
) );
$same( null, $invalid_zone['start'], 'invalid all-day output timezone returns null' );
$same( null, $invalid_zone['end'], 'invalid all-day output timezone end returns null' );

$same( 'event:601', $east['id'], 'event ID remains stable' );
$same( 601, $east['event_id'], 'numeric event ID remains stable' );
$same( 'Asia/Tokyo', $east['timezone'], 'event timezone remains exposed unchanged' );
$same( 17, $east['group_id'], 'group reference remains stable' );
$same( 82, $east['course_id'], 'course source ID remains stable' );
$same( 'iarf_lms', $east['source_type'], 'source type remains stable' );
$same( 82, $east['source_id'], 'source ID remains stable' );
$same( 3, $east['source_sub_id'], 'source sub-ID remains stable' );
$same( array( 'calendar_event', 'group_event', 'course' ), $east['sources'], 'source list remains stable' );
$same( array(
    array( 'type' => 'calendar_event', 'id' => 601, 'label' => 'Event', 'url' => 'https://example.test/calendar-event/601' ),
    array( 'type' => 'group_event', 'id' => 17, 'label' => 'Group event', 'url' => 'https://example.test/calendar-event/601' ),
), $east['source_refs'], 'source references remain stable' );

if ( $failures ) {
    fwrite( STDERR, 'Personal calendar shared event dates failed (' . count( $failures ) . '/' . $checks . " checks).\n" );
    exit( 1 );
}

echo "Personal calendar shared event dates passed ({$checks} checks).\n";
