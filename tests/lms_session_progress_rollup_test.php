<?php

declare(strict_types=1);

// The participant progress rollup counts sessions, not syllabus rows. A
// session offered at several times is a parent row with one child row per
// time slot; a learner attends one slot, so the session is complete when the
// learner marked it or any of its slots.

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
    function current_time( $type, $gmt = false ): string { return '2026-11-18 12:00:00'; }
}

function assert_session_progress( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS session progress rollup test failed: {$message}\n" );
        exit( 1 );
    }
}

/**
 * In-memory tables for the rollup's reads. It answers single-table selects
 * by their FROM table and simple equality / status filters, so the test does
 * not depend on the exact SQL text of either the old or the new query shape.
 */
final class Session_Progress_Fake_Wpdb {
    public $prefix = 'wp_';
    public $updates = [];
    private $tables;

    public function __construct( array $syllabus, array $items ) {
        $this->tables = [ 'iarf_lms_syllabus' => $syllabus, 'iarf_lms_learner_item_progress' => $items ];
    }

    public function prepare( $query, ...$args ) {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $query = preg_replace( '/%[ds]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 );
        }
        return $query;
    }

    public function query( $query ) {
        if ( str_contains( $query, 'iarf_lms_participant_rollups' ) && str_starts_with( ltrim( $query ), 'INSERT' ) ) return 1;
        $this->unexpected( $query );
    }

    public function get_var( $query ) {
        if ( str_contains( $query, 'SELECT CONCAT( published_revision_id' ) ) return null; // No version: nothing is remembered between reads.
        if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'$/", $query, $match ) ) return $match[1];
        $rows = $this->select( $query );
        if ( preg_match( '/SELECT\s+COUNT\(\*\)/i', $query ) ) return (string) count( $rows );
        if ( preg_match( '/SELECT\s+MAX\(last_activity_at\)/i', $query ) ) {
            $values = array_filter( array_column( $rows, 'last_activity_at' ) );
            return $values ? max( $values ) : null;
        }
        $this->unexpected( $query );
    }

    public function get_row( $query, $output = null ) {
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
        if ( preg_match( '/\bJOIN\b/i', $query ) ) $this->unexpected( $query );
        $rows = $this->tables[ $match[1] ];
        foreach ( [ 'course_id', 'enrollment_id', 'parent_id' ] as $column ) {
            if ( preg_match( '/\b' . $column . '\s*=\s*(\d+)/', $query, $filter ) ) {
                $rows = array_filter( $rows, static function ( array $row ) use ( $column, $filter ) { return (int) $row[ $column ] === (int) $filter[1]; } );
            }
        }
        if ( preg_match( '/status\s+IN\s*\(([^)]*)\)/i', $query, $filter ) ) {
            $statuses = array_map( static function ( string $status ) { return trim( $status, " '" ); }, explode( ',', $filter[1] ) );
            $rows = array_filter( $rows, static function ( array $row ) use ( $statuses ) { return in_array( $row['status'], $statuses, true ); } );
        }
        // wpdb returns every column as a string.
        return array_map( static function ( array $row ) { return array_map( 'strval', $row ); }, array_values( $rows ) );
    }

    private function unexpected( string $query ): void {
        fwrite( STDERR, "LMS session progress rollup test failed: unexpected query {$query}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php';
if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) { return abs( (int) $value ); }
}

if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
	/** Stands in for the publication service: the published rows are the fixture's rows, so every row here is published. */
	final class IARF_LMS_Publication_Service {
		public function get_published_snapshots( array $course_ids, $include_archived = false ) {
			unset( $include_archived );
			$found = array();
			foreach ( $course_ids as $course_id ) {
				$found[ (int) $course_id ] = $this->get_published_snapshot( $course_id );
			}
			return $found;
		}

		public function get_published_snapshot( $course_id ) {
			return array( 'syllabus' => (array) $GLOBALS['wpdb']->get_results( 'SELECT id,parent_id,title,sort_order FROM wp_iarf_lms_syllabus WHERE course_id = ' . (int) $course_id, ARRAY_A ) );
		}
	}
}

// Two sessions with two time slots each (as the Free-Religion Colloquium),
// a slot whose session was removed, and another course's rows.
$syllabus = [
    [ 'id' => 11, 'parent_id' => 0, 'course_id' => 7 ],
    [ 'id' => 12, 'parent_id' => 0, 'course_id' => 7 ],
    [ 'id' => 21, 'parent_id' => 11, 'course_id' => 7 ],
    [ 'id' => 22, 'parent_id' => 11, 'course_id' => 7 ],
    [ 'id' => 23, 'parent_id' => 12, 'course_id' => 7 ],
    [ 'id' => 24, 'parent_id' => 12, 'course_id' => 7 ],
    [ 'id' => 31, 'parent_id' => 99, 'course_id' => 7 ],
    [ 'id' => 41, 'parent_id' => 0, 'course_id' => 8 ],
    [ 'id' => 42, 'parent_id' => 0, 'course_id' => 8 ],
    [ 'id' => 43, 'parent_id' => 0, 'course_id' => 8 ],
];

$rollup = static function ( int $course_id, array $marks ) use ( $syllabus ): array {
    $items = [];
    foreach ( $marks as $syllabus_id => $status ) {
        $items[] = [
            'enrollment_id' => 5, 'course_id' => $course_id, 'user_id' => 9, 'syllabus_id' => $syllabus_id,
            'status' => $status, 'last_activity_at' => '2026-11-18 10:00:' . str_pad( (string) ( $syllabus_id % 60 ), 2, '0', STR_PAD_LEFT ),
        ];
    }
    // Another learner's marks must never count.
    $items[] = [ 'enrollment_id' => 6, 'course_id' => $course_id, 'user_id' => 10, 'syllabus_id' => 12, 'status' => 'completed', 'last_activity_at' => '2026-11-18 11:00:00' ];
    $GLOBALS['wpdb'] = new Session_Progress_Fake_Wpdb( $syllabus, $items );
    $result = ( new IARF_LMS_Learning_Repository() )->recompute_progress_rollup( [ 'id' => 5, 'course_id' => $course_id, 'user_id' => 9 ] );
    assert_session_progress( true === $result, 'the rollup did not save' );
    $updates = $GLOBALS['wpdb']->updates;
    assert_session_progress( 1 === count( $updates ) && 'wp_iarf_lms_participant_rollups' === $updates[0]['table'] && [ 'enrollment_id' => 5 ] === $updates[0]['where'], 'the rollup update did not target the enrollment' );
    return $updates[0]['data'];
};

$one_slot = $rollup( 7, [ 22 => 'completed' ] );
assert_session_progress( 2 === $one_slot['required_items'], 'time slots were counted as required sessions (required ' . $one_slot['required_items'] . ')' );
assert_session_progress( 1 === $one_slot['completed_required_items'] && '50.0000' === $one_slot['progress_percent'], 'attending one time slot did not complete its session' );
assert_session_progress( 'in_progress' === $one_slot['completion_status'] && null === $one_slot['completion_decided_at'], 'one of two sessions was not in progress' );

$both_sessions = $rollup( 7, [ 21 => 'completed', 24 => 'completed' ] );
assert_session_progress( 2 === $both_sessions['completed_required_items'] && '100.0000' === $both_sessions['progress_percent'], 'a slot of each session did not reach 100%' );
assert_session_progress( 'completed' === $both_sessions['completion_status'] && '2026-11-18 12:00:00' === $both_sessions['completion_decided_at'], 'a slot of each session did not complete the course' );

$same_session = $rollup( 7, [ 11 => 'completed', 21 => 'completed', 22 => 'waived' ] );
assert_session_progress( 1 === $same_session['completed_required_items'] && '50.0000' === $same_session['progress_percent'], 'a session and its slots were counted more than once' );

$parent_and_waived = $rollup( 7, [ 11 => 'completed', 12 => 'waived' ] );
assert_session_progress( 2 === $parent_and_waived['completed_required_items'] && 'completed' === $parent_and_waived['completion_status'], 'marking or waiving the sessions themselves no longer counted' );

$unmarked = $rollup( 7, [ 21 => 'not_started' ] );
assert_session_progress( 0 === $unmarked['completed_required_items'] && 'not_started' === $unmarked['completion_status'], 'an unmarked slot counted as completed' );

$orphans = $rollup( 7, [ 31 => 'completed', 999 => 'completed' ] );
assert_session_progress( 2 === $orphans['required_items'], 'a slot whose session is missing was counted as a session' );
assert_session_progress( 0 === $orphans['completed_required_items'] && 'not_started' === $orphans['completion_status'], 'a hidden slot or a deleted item counted as progress' );
assert_session_progress( '2026-11-18 10:00:39' === $orphans['last_activity_at'], 'last activity no longer reflects all item evidence' );

// A course without repeated sessions keeps its previous figures.
$plain = $rollup( 8, [ 41 => 'completed' ] );
assert_session_progress( 3 === $plain['required_items'] && 1 === $plain['completed_required_items'] && '33.3333' === $plain['progress_percent'], 'a course without time slots changed its progress figures' );
assert_session_progress( 'in_progress' === $plain['completion_status'] && 1 === $plain['calculation_version'], 'a course without time slots changed its completion state' );

echo "LMS session progress rollup test passed.\n";
