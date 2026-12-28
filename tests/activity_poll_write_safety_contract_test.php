<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$source = file_get_contents(
    $root . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-write-operations.php'
);
if ( false === $source ) {
    fwrite( STDERR, "Could not read activity poll write operations.\n" );
    exit( 1 );
}

$checks = [
    'poll row insert result is checked' => str_contains( $source, '$poll_inserted = $this->insert_poll_row(' )
        && str_contains( $source, "return \$wpdb->insert( \$wpdb->prefix . 'iarf_activity_polls'" )
        && str_contains( $source, '$poll_id = false === $poll_inserted ? 0 : (int) $wpdb->insert_id' ),
    'each option insert result is checked' => str_contains( $source, '$option_inserted = $wpdb->insert' )
        && str_contains( $source, "false === \$option_inserted" ),
    'partial option writes are compensated' => str_contains( $source, "poll_options_create_failed" )
        && str_contains( $source, '$this->cleanup_failed_activity_poll( $poll_id )' ),
    'failed activity creation removes its poll' => preg_match(
        '/if \( ! \$activity_id \) \{[\s\S]*cleanup_failed_activity_poll\( \$poll_id \)/',
        $source
    ) === 1,
    'poll-to-activity metadata is checked' => str_contains(
        $source,
        "false === bp_activity_update_meta( \$activity_id, 'iarf_poll_id', \$poll_id )"
    ),
    'metadata failure removes both activity and poll' => preg_match(
        '/poll_link_failed[\s\S]*cleanup_failed_activity_poll|cleanup_failed_activity_poll[\s\S]*poll_link_failed/',
        $source
    ) === 1,
    'cleanup deletes children before the poll row' => strpos( $source, "iarf_activity_poll_options', [ 'poll_id' => \$poll_id ]" )
        < strpos( $source, "iarf_activity_polls', [ 'id' => \$poll_id ]" ),
    'failed compensation preserves idempotency claim' => str_contains( $source, '! $this->cleanup_failed_activity_poll( $poll_id )' )
        && str_contains( $source, '! $activity_deleted || ! $poll_deleted' )
        && str_contains( $source, '$idempotency_primary_created = true' ),
    'cleanup reports database failures' => str_contains( $source, 'private function cleanup_failed_activity_poll( int $poll_id ): bool' )
        && str_contains( $source, 'false !== $options_deleted && false !== $poll_deleted' ),
];

$failures = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
if ( $failures ) {
    fwrite( STDERR, "Activity poll write safety contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Activity poll write safety contract passed (' . count( $checks ) . " checks).\n";
