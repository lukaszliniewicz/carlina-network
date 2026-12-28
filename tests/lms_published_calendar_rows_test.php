<?php
/**
 * Members' Calendars and the summary email show published course dates only.
 *
 * Runs the real calendar projection and digest section against a strict wpdb
 * double whose working syllabus differs from the published snapshot: a moved
 * time, a new title and a new session exist only as unpublished edits.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) define( 'MINUTE_IN_SECONDS', 60 );
if ( ! defined( 'HOUR_IN_SECONDS' ) ) define( 'HOUR_IN_SECONDS', 3600 );
if ( ! defined( 'DAY_IN_SECONDS' ) ) define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'WEEK_IN_SECONDS' ) ) define( 'WEEK_IN_SECONDS', 604800 );

class WP_Error {
    public $code;
    public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function absint( $value ): int { return abs( (int) $value ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( $value ): string { return trim( (string) preg_replace( '/[^a-z0-9\-_]+/', '-', strtolower( (string) $value ) ), '-' ); }
function sanitize_key( $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function esc_html( $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_attr( $value ): string { return esc_html( $value ); }
function esc_url( $value ): string { return filter_var( (string) $value, FILTER_SANITIZE_URL ); }
function home_url( $path = '/' ): string { return 'https://example.test/' . ltrim( (string) $path, '/' ); }
function trailingslashit( $value ): string { return rtrim( (string) $value, '/\\' ) . '/'; }
function get_option( $key, $default = false ) { return $default; }
function get_user_meta( $user_id, $key, $single = false ) { return ''; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function wp_unslash( $value ) { return $value; }
function add_action( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function add_filter( ...$args ) {}

final class Published_Calendar_Rows_Wpdb {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<int,array{status:string,revision:int}> */
    public array $courses = [];
    /** @var array<int,string> */
    public array $revisions = [];
    /** @var array<int,array> Working syllabus, keyed by ID. */
    public array $working = [];
    public array $queries = [];

    public function prepare( $query, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
        $index = 0;
        return (string) preg_replace_callback( '/(?<!%)%([dsi])/', static function ( $match ) use ( &$index, $args ) {
            $value = $args[ $index++ ] ?? null;
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'i' === $match[1] ) return '`' . $value . '`';
            return "'" . addslashes( (string) $value ) . "'";
        }, (string) $query );
    }

    public function get_results( $query, $output = null ): array {
        $this->queries[] = (string) $query;
        if ( false !== strpos( (string) $query, 'SELECT c.id AS course_id,r.payload' ) ) {
            $with_archived = false !== strpos( (string) $query, "c.status IN ('published','archived')" );
            if ( ( ! $with_archived && false === strpos( (string) $query, "c.status = 'published'" ) ) || false === strpos( (string) $query, "r.revision_state = 'published'" ) ) {
                throw new RuntimeException( 'Snapshot read lost its published fences.' );
            }
            $statuses = $with_archived ? [ 'published', 'archived' ] : [ 'published' ];
            preg_match( '/c\.id IN \(([0-9,]+)\)/', (string) $query, $match );
            $rows = [];
            foreach ( array_map( 'intval', explode( ',', $match[1] ?? '' ) ) as $id ) {
                $course = $this->courses[ $id ] ?? null;
                if ( ! $course || ! in_array( $course['status'], $statuses, true ) || empty( $this->revisions[ $course['revision'] ] ) ) continue;
                $rows[] = [ 'course_id' => $id, 'payload' => $this->revisions[ $course['revision'] ] ];
            }
            return $rows;
        }
        if ( false !== strpos( (string) $query, 'SELECT id,start_date,reminder_sent FROM wp_iarf_lms_syllabus WHERE id IN' ) ) {
            preg_match( '/id IN \(([0-9,]+)\)/', (string) $query, $match );
            $rows = [];
            foreach ( array_map( 'intval', explode( ',', $match[1] ?? '' ) ) as $id ) {
                if ( isset( $this->working[ $id ] ) ) $rows[] = $this->working[ $id ];
            }
            return $rows;
        }
        throw new RuntimeException( 'Unexpected SQL: ' . $query );
    }

    public function get_var( $query ) {
        throw new RuntimeException( 'Unexpected scalar SQL: ' . $query );
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-permalink-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

$assertions = 0;
$check = static function ( bool $condition, string $message ) use ( &$assertions ): void {
    ++$assertions;
    if ( ! $condition ) {
        fwrite( STDERR, "Published calendar rows test failed: {$message}\n" );
        exit( 1 );
    }
};

$wpdb = new Published_Calendar_Rows_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$row = static function ( int $id, int $parent, ?string $start, string $title, array $extra = [] ): array {
    return array_merge( [
        'id' => $id,
        'course_id' => 10,
        'parent_id' => $parent,
        'slug' => 'slot-' . $id,
        'title' => $title,
        'description' => '',
        'start_date' => $start,
        'duration_minutes' => 60,
        'reminder_sent' => 0,
        'calendar_event_id' => 0,
        'zoom_join_url' => 'https://zoom.example/j/1',
    ], $extra );
};

// Course 10: published. Session 101 is single; 102 is repeated with two slots;
// 103 has no time ("to be confirmed").
$published = [
    'course' => [ 'id' => 10, 'slug' => 'peace-course', 'title' => 'Published course', 'timezone' => 'Europe/Warsaw' ],
    'syllabus' => [
        $row( 101, 0, '2026-12-03 09:00:00', 'Published single', [ 'description' => 'Single description' ] ),
        $row( 102, 0, '2026-12-05 09:00:00', 'Published repeated', [ 'description' => 'Repeated description' ] ),
        $row( 1021, 102, '2026-12-05 09:00:00', 'Morning slot' ),
        $row( 1022, 102, '2026-12-05 17:00:00', 'Evening slot', [ 'description' => 'Evening description' ] ),
        $row( 103, 0, null, 'To be confirmed' ),
    ],
];
$wpdb->courses[10] = [ 'status' => 'published', 'revision' => 501 ];
$wpdb->revisions[501] = (string) json_encode( $published );
// Unpublished edits: 101 moved and renamed, 1021 marked sent at its published
// time, a new session 104 that was never published.
$wpdb->working = [
    101 => [ 'id' => 101, 'start_date' => '2026-12-04 15:00:00', 'reminder_sent' => 1 ],
    102 => [ 'id' => 102, 'start_date' => '2026-12-05 09:00:00', 'reminder_sent' => 0 ],
    1021 => [ 'id' => 1021, 'start_date' => '2026-12-05 09:00:00', 'reminder_sent' => 1 ],
    1022 => [ 'id' => 1022, 'start_date' => '2026-12-05 17:00:00', 'reminder_sent' => 0 ],
    104 => [ 'id' => 104, 'start_date' => '2026-12-06 09:00:00', 'reminder_sent' => 0 ],
];
// Course 11: never published. Course 12: a draft that still has an old revision.
$wpdb->courses[11] = [ 'status' => 'published', 'revision' => 0 ];
$wpdb->courses[12] = [ 'status' => 'draft', 'revision' => 503 ];
$wpdb->revisions[503] = (string) json_encode( [
    'course' => [ 'id' => 12, 'slug' => 'draft-course', 'title' => 'Draft course' ],
    'syllabus' => [ $row( 121, 0, '2026-12-03 09:00:00', 'Draft session', [ 'course_id' => 12 ] ) ],
] );

// Course 13: archived. Its course page stays readable, so members keep its
// sessions, past ones included.
$wpdb->courses[13] = [ 'status' => 'archived', 'revision' => 504 ];
$wpdb->revisions[504] = (string) json_encode( [
    'course' => [ 'id' => 13, 'slug' => 'archived-course', 'title' => 'Archived course' ],
    'syllabus' => [
        $row( 131, 0, '2026-06-03 09:00:00', 'Archived past session', [ 'course_id' => 13 ] ),
        $row( 132, 0, '2026-12-10 09:00:00', 'Archived later session', [ 'course_id' => 13 ] ),
    ],
] );
$check( null === ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( [ 13 ] )[13], 'the default snapshot read stays active-only' );
$check( is_array( ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( [ 13 ], true )[13] ), 'the archived option reads an archived course\'s snapshot' );
$check( null === ( new IARF_LMS_Published_Snapshot_Reader() )->get_many( [ 12 ], true )[12], 'the archived option never reads a draft' );
$history = IARF_LMS_Course_Projection_Service::calendar_rows_for_courses( [ 13 ], '2025-06-01 00:00:00', '2026-12-31 00:00:00' );
$check( [ 131, 132 ] === array_map( static function ( $item ) { return (int) $item->id; }, $history ), 'an archived course keeps its past and later sessions in the Calendar' );
$check( 'Archived course' === $history[0]->course_title, 'an archived course\'s rows carry its snapshot title' );

$rows = IARF_LMS_Course_Projection_Service::calendar_rows_for_courses( [ 10, 11, 12 ], '2026-12-01 00:00:00', '2026-12-31 00:00:00' );
$ids = array_map( static function ( $item ) { return (int) $item->id; }, $rows );
$check( [ 101, 1021, 1022 ] === $ids, 'calendar rows are the published leaf slots in time order, got ' . implode( ',', $ids ) );
$by_id = [];
foreach ( $rows as $item ) $by_id[ (int) $item->id ] = $item;
$check( '2026-12-03 09:00:00' === $by_id[101]->start_date && 'Published single' === $by_id[101]->title, 'a moved and renamed session keeps its published time and title' );
$check( ! isset( $by_id[102] ), 'a repeated session never yields its parent row' );
$check( ! isset( $by_id[104] ), 'an unpublished new session is absent' );
$check( ! isset( $by_id[103] ), 'a session without a time is absent' );
$check( 'Published course' === $by_id[1021]->course_title && 'peace-course' === $by_id[1021]->course_slug && 'Europe/Warsaw' === $by_id[1021]->course_timezone, 'course fields come from the snapshot' );
$check( 10 === (int) $by_id[1021]->course_id && 102 === (int) $by_id[1021]->parent_id && 'slot-1021' === $by_id[1021]->slug, 'row keeps the syllabus row shape' );
$check( 1 === (int) $by_id[1021]->reminder_sent, 'delivery state is read from the working row at the published time' );
$check( 0 === (int) $by_id[101]->reminder_sent, 'delivery state of a working row at another time is not carried over' );
$check( ! array_filter( $rows, static function ( $item ) { return 12 === (int) $item->course_id || 11 === (int) $item->course_id; } ), 'never-published and draft courses are absent' );

$window = IARF_LMS_Course_Projection_Service::calendar_rows_for_courses( [ 10 ], '2026-12-05 09:30:00', '2026-12-05 12:00:00' );
$check( [ 1021 ] === array_map( static function ( $item ) { return (int) $item->id; }, $window ), 'a slot still running at the start of the range is included' );
$check( [] === IARF_LMS_Course_Projection_Service::calendar_rows_for_courses( [], '2026-12-01 00:00:00', '2026-12-31 00:00:00' ), 'no courses, no rows' );

// The summary email reads the same published slots.
$now = (int) strtotime( '2026-12-01 00:00:00 UTC' );
$next = (int) strtotime( '2026-12-31 00:00:00 UTC' );
$html = iarf_render_digest_upcoming_course_sessions( [ 10, 11, 12 ], 7, $now, $next );
$check( is_string( $html ), 'digest section renders' );
$check( str_contains( $html, 'Published single' ) && ! str_contains( $html, 'Draft session' ), 'digest uses published sessions of published courses' );
$check( 2 === substr_count( $html, 'Published repeated' ), 'digest lists each slot of a repeated session under its session title' );
$check( ! str_contains( $html, 'Morning slot' ) && ! str_contains( $html, 'To be confirmed' ), 'digest shows no parent row duplicate and no undated session' );
$check( str_contains( $html, 'Repeated description' ) && str_contains( $html, 'Evening description' ), 'an occurrence without a description falls back to its session description' );
$check( str_contains( $html, 'Thu, Dec 3, 2026 9:00 AM UTC' ) && ! str_contains( $html, 'Dec 4, 2026' ), 'digest uses the published time' );
$check( str_contains( $html, 'https://example.test/network/courses/peace-course/content/slot-1022/' ), 'digest links each slot to its own page' );
$check( ! str_contains( $html, 'zoom.example' ), 'digest never carries a join link' );
$check( strpos( $html, 'slot-101/' ) < strpos( $html, 'slot-1021/' ) && strpos( $html, 'slot-1021/' ) < strpos( $html, 'slot-1022/' ), 'digest cards are in time order' );
$check( null === iarf_render_digest_upcoming_course_sessions( [ 11, 12 ], 7, $now, $next ), 'no published course, no section' );
$archived_html = iarf_render_digest_upcoming_course_sessions( [ 13 ], 7, $now, $next );
$check( is_string( $archived_html ) && str_contains( $archived_html, 'Archived later session' ) && ! str_contains( $archived_html, 'Archived past session' ), 'the digest keeps an archived course\'s upcoming sessions' );

echo "Published calendar rows test passed ({$assertions} assertions).\n";
