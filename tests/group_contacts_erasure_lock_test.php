<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * A provider erasure waits while a reconcile runs for one of the provider's
 * official groups, because that run may have fetched the record before the
 * provider erased it. The erasure stays queued without counting an attempt,
 * runs once the group is free, and releases every lock it took.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';

const G = 5;

$db = contacts_world();
contacts_group( G );
$now = IARF_Group_Contacts_Store::now();
$db->insert( IARF_Group_Contacts_Schema::table( 'official' ), [
    'group_id'    => G,
    'provider'    => 'fake',
    'scopes'      => '[]',
    'official_at' => $now,
    'updated_at'  => $now,
] );
$db->insert( IARF_Group_Contacts_Schema::table( 'erasures' ), [
    'provider'      => 'fake',
    'external_type' => 'contact',
    'external_id'   => '33',
    'queued_at'     => $now,
    'attempts'      => 0,
] );
$queued = static fn() => (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . IARF_Group_Contacts_Schema::table( 'erasures' ) );
$attempts = static fn() => (int) $GLOBALS['wpdb']->get_var( 'SELECT attempts FROM ' . IARF_Group_Contacts_Schema::table( 'erasures' ) . ' LIMIT 1' );
$lock = 'wp_iarf_gc_reconcile_' . G;

// A reconcile of the group is running in another request.
$db->foreign_locks[ $lock ] = true;
check_same( 0, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'while the group reconciles, the erasure does not run' );
check_same( 1, $queued(), 'the erasure stays queued' );
check_same( 0, $attempts(), 'and that is not counted as an attempt' );
check_same( [], $db->locks, 'nothing is left locked' );

// The run ends.
unset( $db->foreign_locks[ $lock ] );
check_same( 1, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'once the group is free, the erasure runs' );
check_same( 0, $queued(), 'and leaves the queue' );
check_same( [], $db->locks, 'every lock it took is released' );

// A provider without official groups has nothing to wait for.
$db->insert( IARF_Group_Contacts_Schema::table( 'erasures' ), [
    'provider'      => 'other',
    'external_type' => 'contact',
    'external_id'   => '34',
    'queued_at'     => $now,
    'attempts'      => 0,
] );
check_same( 1, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'a provider with no official group is not held up' );

finish( 'group_contacts_erasure_lock_test' );
