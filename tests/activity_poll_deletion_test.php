<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['activity_poll_deletion_actions'] = [];
$GLOBALS['activity_poll_deletion_meta'] = [];

function add_action( mixed $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): void {
    $GLOBALS['activity_poll_deletion_actions'][] = compact( 'hook', 'callback', 'priority', 'accepted_args' );
}

function bp_activity_get_meta( int $activity_id, string $key, bool $single = true ): mixed {
    return $GLOBALS['activity_poll_deletion_meta'][ $activity_id ][ $key ] ?? '';
}

final class Activity_Poll_Deletion_Test_DB {
    public string $prefix = 'wp_';
    public array $rows = [];
    public array $deletes = [];
    public array $failures = [];

    public function delete( string $table, array $where, array $formats ): int|false {
        $this->deletes[] = compact( 'table', 'where', 'formats' );
        $poll_id = (int) ( $where['poll_id'] ?? $where['id'] ?? 0 );
        if ( in_array( [ $table, $poll_id ], $this->failures, true ) ) return false;

        $deleted = 0;
        foreach ( $this->rows[ $table ] ?? [] as $index => $row ) {
            $matches = true;
            foreach ( $where as $column => $value ) {
                if ( (int) ( $row[ $column ] ?? 0 ) !== (int) $value ) {
                    $matches = false;
                    break;
                }
            }
            if ( $matches ) {
                unset( $this->rows[ $table ][ $index ] );
                $deleted++;
            }
        }
        $this->rows[ $table ] = array_values( $this->rows[ $table ] ?? [] );
        return $deleted;
    }
}

function activity_poll_deletion_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Activity poll deletion test failed: {$message}\n" );
        exit( 1 );
    }
}

if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/polls-core.php';

$registered = array_values( array_filter(
    $GLOBALS['activity_poll_deletion_actions'],
    static fn( array $action ): bool => $action['hook'] === 'bp_activity_after_delete'
        && $action['callback'] === 'iarf_cleanup_deleted_activity_polls'
) );
activity_poll_deletion_assert( count( $registered ) === 1, 'cleanup callback must register once on bp_activity_after_delete' );
activity_poll_deletion_assert( $registered[0]['priority'] === 10 && $registered[0]['accepted_args'] === 1, 'cleanup hook registration must use priority 10 and one argument' );

$db = new Activity_Poll_Deletion_Test_DB();
$GLOBALS['wpdb'] = $db;
$poll_table = 'wp_iarf_activity_polls';
$options_table = 'wp_iarf_activity_poll_options';
$votes_table = 'wp_iarf_activity_poll_votes';
$tracking_table = 'wp_iarf_activity_poll_tracking';
$scheduler_table = 'wp_iarf_polls';
$db->rows = [
    $poll_table => [ [ 'id' => 7 ], [ 'id' => 8 ], [ 'id' => 9 ], [ 'id' => 11 ] ],
    $options_table => [ [ 'poll_id' => 7 ], [ 'poll_id' => 8 ], [ 'poll_id' => 9 ], [ 'poll_id' => 11 ] ],
    $votes_table => [ [ 'poll_id' => 7 ], [ 'poll_id' => 8 ], [ 'poll_id' => 9 ], [ 'poll_id' => 11 ] ],
    $tracking_table => [ [ 'poll_id' => 7 ], [ 'poll_id' => 8 ], [ 'poll_id' => 9 ], [ 'poll_id' => 11 ] ],
    $scheduler_table => [ [ 'poll_id' => 77 ] ],
];
$GLOBALS['activity_poll_deletion_meta'] = [
    101 => [ 'iarf_poll_id' => 7 ],
    102 => [ 'iarf_poll_id' => 7 ],
    103 => [ 'iarf_poll_id' => 8 ],
    104 => [ 'iarf_poll_id' => 9 ],
    105 => [ 'iarf_poll_id' => 8 ],
    106 => [ 'iarf_poll_id' => 11 ],
    107 => [ 'iarf_poll_id' => 9 ],
    108 => [ 'iarf_poll_id' => 11 ],
    110 => [ 'iarf_poll_id' => 0 ],
];

iarf_cleanup_deleted_activity_polls( [
    (object) [ 'id' => 101, 'type' => 'iarf_poll' ],
    (object) [ 'id' => 102, 'type' => 'iarf_poll' ],
    (object) [ 'id' => 103, 'type' => 'iarf_poll' ],
    (object) [ 'id' => 106, 'type' => 'activity_update' ],
    (object) [ 'id' => 107, 'type' => 'activity_comment' ],
    (object) [ 'id' => 108, 'type' => 'new_scheduling_poll' ],
    (object) [ 'id' => 109, 'type' => 'iarf_poll' ],
    (object) [ 'id' => 0, 'type' => 'iarf_poll' ],
    (object) [ 'id' => 110, 'type' => 'iarf_poll' ],
] );

$deleted_tables = array_map( static fn( array $delete ): string => $delete['table'], $db->deletes );
activity_poll_deletion_assert( count( $db->deletes ) === 8, 'a single and a duplicate activity must produce one cleanup for each of two poll IDs' );
activity_poll_deletion_assert( count( array_filter( $db->deletes, static fn( array $delete ): bool => $delete['table'] === $poll_table ) ) === 2, 'each qualifying poll must delete its parent once' );
activity_poll_deletion_assert( [ 9, 11 ] === array_map( 'intval', array_column( $db->rows[ $poll_table ], 'id' ) ), 'ordinary activities and forged metadata must not delete unrelated opinion-poll rows' );
activity_poll_deletion_assert( [ 9, 11 ] === array_map( 'intval', array_column( $db->rows[ $options_table ], 'poll_id' ) ), 'option children must be removed only for qualifying poll IDs' );
activity_poll_deletion_assert( [ 9, 11 ] === array_map( 'intval', array_column( $db->rows[ $votes_table ], 'poll_id' ) ), 'vote children must be removed only for qualifying poll IDs' );
activity_poll_deletion_assert( [ 9, 11 ] === array_map( 'intval', array_column( $db->rows[ $tracking_table ], 'poll_id' ) ), 'tracking children must be removed only for qualifying poll IDs' );
activity_poll_deletion_assert( [ [ 'poll_id' => 77 ] ] === $db->rows[ $scheduler_table ], 'scheduling-poll rows must remain untouched' );
activity_poll_deletion_assert( array_unique( array_map( static fn( array $delete ): string => implode( ':', [ $delete['table'], (int) ( $delete['where']['poll_id'] ?? $delete['where']['id'] ) ] ), $db->deletes ) ) === array_values( array_map( static fn( array $delete ): string => implode( ':', [ $delete['table'], (int) ( $delete['where']['poll_id'] ?? $delete['where']['id'] ) ] ), $db->deletes ) ), 'batch cleanup must deduplicate poll IDs' );
foreach ( $db->deletes as $delete ) {
    activity_poll_deletion_assert( $delete['formats'] === [ '%d' ], 'poll deletion predicates must use explicit %d formats' );
}

$before_ignored = count( $db->deletes );
iarf_cleanup_deleted_activity_polls( [
    (object) [ 'id' => 0, 'type' => 'iarf_poll' ],
    (object) [ 'id' => -1, 'type' => 'iarf_poll' ],
    (object) [ 'id' => 106, 'type' => 'activity_update' ],
    (object) [ 'id' => 106, 'type' => 'activity_update' ],
    (object) [ 'id' => 107, 'type' => 'activity_comment' ],
    (object) [ 'id' => 108, 'type' => 'new_scheduling_poll' ],
] );
activity_poll_deletion_assert( count( $db->deletes ) === $before_ignored, 'absent and invalid IDs plus ordinary activities must be ignored' );

$db->rows[ $poll_table ][] = [ 'id' => 10 ];
$db->rows[ $options_table ][] = [ 'poll_id' => 10 ];
$db->rows[ $votes_table ][] = [ 'poll_id' => 10 ];
$db->rows[ $tracking_table ][] = [ 'poll_id' => 10 ];
$GLOBALS['activity_poll_deletion_meta'][111] = [ 'iarf_poll_id' => 10 ];
$db->failures = [ [ $votes_table, 10 ] ];
$before_failure_rows = $db->rows;
iarf_cleanup_deleted_activity_polls( [ (object) [ 'id' => 111, 'type' => 'iarf_poll' ] ] );
activity_poll_deletion_assert( count( $db->rows[ $poll_table ] ) === count( $before_failure_rows[ $poll_table ] ) && (int) end( $db->rows[ $poll_table ] )['id'] === 10, 'a child deletion failure must leave the parent poll row' );
$db->failures = [];

$db->rows[ $options_table ] = array_values( array_filter( $db->rows[ $options_table ], static fn( array $row ): bool => (int) $row['poll_id'] !== 10 ) );
$db->rows[ $votes_table ] = array_values( array_filter( $db->rows[ $votes_table ], static fn( array $row ): bool => (int) $row['poll_id'] !== 10 ) );
$db->rows[ $tracking_table ] = array_values( array_filter( $db->rows[ $tracking_table ], static fn( array $row ): bool => (int) $row['poll_id'] !== 10 ) );
iarf_cleanup_deleted_activity_polls( [ (object) [ 'id' => 111, 'type' => 'iarf_poll' ] ] );
activity_poll_deletion_assert( [ 9, 11 ] === array_map( 'intval', array_column( $db->rows[ $poll_table ], 'id' ) ), 'already-absent child rows must be idempotent and still remove the parent' );
iarf_cleanup_deleted_activity_polls( [ (object) [ 'id' => 111, 'type' => 'iarf_poll' ] ] );
activity_poll_deletion_assert( [ 9, 11 ] === array_map( 'intval', array_column( $db->rows[ $poll_table ], 'id' ) ), 'repeating cleanup after all rows are absent must remain idempotent' );

echo "Activity poll deletion test passed.\n";
