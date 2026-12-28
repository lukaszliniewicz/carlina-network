<?php

declare(strict_types=1);

// Enrolling creates the learner's record with its counts: the sessions the course publishes are
// required items from the start, so a new learner reads "0 of 3 sessions", not "0 of 0".

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
        public function get_error_message(): string { return $this->message; }
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'current_time' ) ) {
    function current_time( $type, $gmt = false ): string { return '2026-12-20 12:00:00'; }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) { return abs( (int) $value ); }
}

function assert_enrolment_rollup( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS enrolment rollup test failed: {$message}\n" );
        exit( 1 );
    }
}

/** In-memory tables for the reads of enrolment and of the rollup, and a log of the writes. */
final class Enrolment_Rollup_Fake_Wpdb {
    public $prefix = 'wp_';
    public $inserts = [];
    public $updates = [];
    private $tables;

    public function __construct( array $syllabus ) {
        $this->tables = [ 'iarf_lms_syllabus' => $syllabus, 'iarf_lms_learner_item_progress' => [] ];
    }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $query = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }

    public function query( $query ) {
        if ( str_contains( $query, 'iarf_lms_participant_rollups' ) && str_starts_with( ltrim( $query ), 'INSERT' ) ) {
            $this->inserts[] = $query;
            return 1;
        }
        $this->unexpected( $query );
    }

    public function get_var( $query ) {
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $query, $match ) ) return $match[1];
        // The published version of the course, which the counts are kept for.
        if ( str_contains( $query, 'published_revision_id' ) ) return '31:published';
        // A new learner has no progress yet.
        if ( preg_match( '/SELECT\s+MAX\(last_activity_at\)/i', $query ) ) return null;
        $this->unexpected( $query );
    }

    public function get_row( $query, $output = null ) {
        if ( str_contains( $query, 'iarf_lms_enrollment' ) ) {
            preg_match( '/course_id = (\d+) AND user_id = (\d+)/', $query, $match );
            return [ 'id' => '5', 'course_id' => $match[1], 'user_id' => $match[2], 'status' => 'active', 'progress' => '' ];
        }
        // No record exists yet: the rollup is created by the enrolment.
        if ( str_contains( $query, 'iarf_lms_participant_rollups' ) ) return null;
        $this->unexpected( $query );
    }

    public function get_results( $query, $output = null ) {
        return $this->select( $query );
    }

    public function get_col( $query ) {
        if ( ! preg_match( '/SELECT\s+(?:\w+\.)?(\w+)/i', $query, $match ) ) $this->unexpected( $query );
        return array_map( static function ( array $row ) use ( $match ) { return (string) $row[ $match[1] ]; }, $this->select( $query ) );
    }

    public function update( $table, $data, $where ) {
        $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        return 1;
    }

    private function select( string $query ): array {
        if ( ! preg_match( '/FROM\s+wp_(iarf_lms_\w+)/', $query, $match ) || ! isset( $this->tables[ $match[1] ] ) ) $this->unexpected( $query );
        $rows = $this->tables[ $match[1] ];
        if ( preg_match( '/course_id\s*=\s*(\d+)/', $query, $filter ) ) {
            $rows = array_filter( $rows, static function ( array $row ) use ( $filter ) { return (int) $row['course_id'] === (int) $filter[1]; } );
        }
        return array_map( static function ( array $row ) { return array_map( 'strval', $row ); }, array_values( $rows ) );
    }

    private function unexpected( string $query ): void {
        fwrite( STDERR, "LMS enrolment rollup test failed: unexpected query {$query}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-progress-service.php';

if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
    /** The published rows are the fixture's rows: every row here is published. */
    final class IARF_LMS_Publication_Service {
        public function get_published_snapshots( array $course_ids, $include_archived = false ) {
            unset( $include_archived );
            $found = [];
            foreach ( $course_ids as $course_id ) {
                $found[ (int) $course_id ] = $this->get_published_snapshot( $course_id );
            }
            return $found;
        }

        public function get_published_snapshot( $course_id ) {
            return [ 'syllabus' => (array) $GLOBALS['wpdb']->get_results( 'SELECT id,parent_id,title,sort_order FROM wp_iarf_lms_syllabus WHERE course_id = ' . (int) $course_id, ARRAY_A ) ];
        }
    }
}

// Course 7: two sessions, each offered at two times. Course 8: no session has been published.
$syllabus = [
    [ 'id' => 11, 'parent_id' => 0, 'course_id' => 7, 'title' => 'Week one', 'sort_order' => 1 ],
    [ 'id' => 12, 'parent_id' => 0, 'course_id' => 7, 'title' => 'Week two', 'sort_order' => 2 ],
    [ 'id' => 21, 'parent_id' => 11, 'course_id' => 7, 'title' => 'Tuesday', 'sort_order' => 1 ],
    [ 'id' => 22, 'parent_id' => 11, 'course_id' => 7, 'title' => 'Thursday', 'sort_order' => 2 ],
    [ 'id' => 23, 'parent_id' => 12, 'course_id' => 7, 'title' => 'Tuesday', 'sort_order' => 1 ],
    [ 'id' => 24, 'parent_id' => 12, 'course_id' => 7, 'title' => 'Thursday', 'sort_order' => 2 ],
];

$enrol = static function ( int $course_id ) use ( $syllabus ): array {
    $GLOBALS['wpdb'] = new Enrolment_Rollup_Fake_Wpdb( $syllabus );
    IARF_LMS_Learning_Progress_Service::initialize_enrollment( $course_id, 9 );
    $updates = $GLOBALS['wpdb']->updates;
    assert_enrolment_rollup( 1 === count( $updates ) && 'wp_iarf_lms_participant_rollups' === $updates[0]['table'], 'enrolment did not count the course' );
    assert_enrolment_rollup( [ 'enrollment_id' => 5 ] === $updates[0]['where'], 'the count did not target the new enrollment' );
    return $updates[0]['data'];
};

$two_sessions = $enrol( 7 );
assert_enrolment_rollup( 2 === (int) $two_sessions['required_items'], 'a new learner of two sessions reads ' . $two_sessions['required_items'] . ' required' );
assert_enrolment_rollup( 0 === (int) $two_sessions['completed_required_items'], 'a new learner has completed sessions' );
assert_enrolment_rollup( 'not_started' === $two_sessions['completion_status'], 'a new learner is not shown as not started' );

$no_sessions = $enrol( 8 );
assert_enrolment_rollup( 0 === (int) $no_sessions['required_items'], 'a course with no published session reads a count' );

echo "LMS enrolment rollup test passed\n";
