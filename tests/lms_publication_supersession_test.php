<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

class WP_Error {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

$GLOBALS['supersession_unscheduled'] = [];
function as_unschedule_all_actions( $hook, $args, $group ) {
    $GLOBALS['supersession_unscheduled'][] = [ 'transport' => 'action_scheduler', 'hook' => $hook, 'args' => $args, 'group' => $group ];
}
function wp_clear_scheduled_hook( $hook, $args ) {
    $GLOBALS['supersession_unscheduled'][] = [ 'transport' => 'wp_cron', 'hook' => $hook, 'args' => $args ];
}

final class IARF_Supersession_Test_DB {
    public string $prefix = 'wp_';
    public int $conditional_update_result;
    public array $queries = [];
    public array $updates = [];

    public function __construct( int $conditional_update_result ) {
        $this->conditional_update_result = $conditional_update_result;
    }

    public function prepare( string $query, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[dfs]/',
                static function( array $match ) use ( $arg ): string {
                    if ( '%d' === $match[0] ) return (string) (int) $arg;
                    if ( '%f' === $match[0] ) return (string) (float) $arg;
                    return "'" . str_replace( "'", "''", (string) $arg ) . "'";
                },
                $query,
                1
            );
        }
        return $query;
    }

    public function get_col( string $query ): array {
        $this->queries[] = $query;
        if ( false !== strpos( $query, 'iarf_lms_course_revisions' ) ) return [ '18' ];
        return [];
    }

    /** Runnable jobs with no journal: the supersession cancels both. */
    public function get_results( string $query ): array {
        $this->queries[] = $query;
        if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) ) return [ (object) [ 'id' => '44', 'before_state' => null ], (object) [ 'id' => '45', 'before_state' => null ] ];
        return [];
    }

    public function get_var( string $query ) {
        $this->queries[] = $query;
        return false !== strpos( $query, 'published_revision_id' ) ? '17' : null;
    }

    public function query( string $query ): int {
        $this->queries[] = $query;
        if ( false !== strpos( $query, 'UPDATE wp_iarf_lms_course_revisions' ) ) return $this->conditional_update_result;
        if ( false !== strpos( $query, 'UPDATE wp_iarf_lms_sync_jobs' ) ) return 2;
        return 1;
    }

    public function update( string $table, array $data, array $where ): int {
        $this->updates[] = compact( 'table', 'data', 'where' );
        return 1;
    }
}

function assert_supersession( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS publication supersession test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new IARF_Supersession_Test_DB( 1 );
$GLOBALS['wpdb'] = $db;
$GLOBALS['supersession_unscheduled'] = [];
$count = ( new IARF_LMS_Publication_Service() )->supersede_stale_candidates( 74, 8 );

assert_supersession( $count === 1, 'older candidate was not superseded' );
$sql = implode( "\n", $db->queries );
assert_supersession( false !== strpos( $sql, "content_revision < 8 AND revision_state IN ('candidate','failed')" ), 'candidate discovery is not scoped to older mutable revisions' );
assert_supersession( false !== strpos( $sql, "WHERE id = 18 AND course_id = 74 AND revision_state IN ('candidate','failed')" ), 'supersession update can overwrite a concurrently published revision' );
assert_supersession( false !== strpos( $sql, "job_status IN ('queued','failed')" ), 'runnable job cancellation is not terminal-state aware' );
assert_supersession( count( $GLOBALS['supersession_unscheduled'] ) === 4, 'both schedulers were not cleared for every queued retry' );
assert_supersession( count( $db->updates ) === 1, 'course publication state was not restored once' );
assert_supersession( $db->updates[0]['data']['publication_state'] === 'published' && $db->updates[0]['data']['sync_state'] === 'dirty', 'last-known-good published state was not restored' );
assert_supersession( $db->updates[0]['where']['content_revision'] === 8, 'course-state restoration lacks a current-revision guard' );

$raced = new IARF_Supersession_Test_DB( 0 );
$GLOBALS['wpdb'] = $raced;
$GLOBALS['supersession_unscheduled'] = [];
$count = ( new IARF_LMS_Publication_Service() )->supersede_stale_candidates( 74, 8 );
assert_supersession( $count === 0, 'concurrently terminal revision was reported as superseded' );
assert_supersession( $raced->updates === [], 'concurrently terminal revision changed the course state' );
assert_supersession( $GLOBALS['supersession_unscheduled'] === [], 'concurrently terminal revision lost its scheduled work' );

echo "LMS publication supersession test passed.\n";
