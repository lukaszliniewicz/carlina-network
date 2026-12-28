<?php

declare(strict_types=1);

// One account state for every access check: suspension first, then administrators, then the stored status, then the cutoff.

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

$GLOBALS['account_state_assertions'] = 0;
$GLOBALS['account_state_meta'] = [];
$GLOBALS['account_state_caps'] = [];
$GLOBALS['account_state_options'] = [];
$GLOBALS['account_state_registered'] = [];

function get_user_meta( $user_id, $key = '', $single = false ) {
	return $GLOBALS['account_state_meta'][ (int) $user_id ][ $key ] ?? '';
}

function get_option( $name, $default = false ) {
	return $GLOBALS['account_state_options'][ $name ] ?? $default;
}

function get_userdata( $user_id ) {
	$registered = $GLOBALS['account_state_registered'][ (int) $user_id ] ?? null;
	return null === $registered ? false : (object) [ 'user_registered' => $registered ];
}

function user_can( $user_id, $capability ) {
	return in_array( $capability, $GLOBALS['account_state_caps'][ (int) $user_id ] ?? [], true );
}

function is_super_admin( $user_id ) {
	return false;
}

function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php';

function account_state_assert( bool $condition, string $message ): void {
	$GLOBALS['account_state_assertions']++;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function account_state_user( int $id, array $meta = [], array $caps = [], string $registered = '2026-07-01 00:00:00' ): void {
	$GLOBALS['account_state_meta'][ $id ] = $meta;
	$GLOBALS['account_state_caps'][ $id ] = $caps;
	$GLOBALS['account_state_registered'][ $id ] = $registered;
}

$GLOBALS['account_state_options']['iarf_registration_approval_cutoff_v1'] = '2026-06-01 00:00:00';

// A stored pending status does not stop an administrator, however the account was created.
account_state_user( 1, [ 'iarf_approval_status' => 'pending' ], [ 'manage_options' ] );
account_state_assert( 'approved' === iarf_user_approval_status( 1 ) && true === iarf_user_is_approved( 1 ), 'An administrator stored as pending is approved.' );

// Suspension wins over the administrator role.
account_state_user( 2, [ 'iarf_approval_status' => 'suspended' ], [ 'manage_options' ] );
account_state_assert( 'suspended' === iarf_user_approval_status( 2 ) && false === iarf_user_is_approved( 2 ), 'A suspended administrator stays suspended.' );

account_state_user( 3, [ 'iarf_approval_status' => 'deleted' ], [ 'bp_moderate' ] );
account_state_assert( 'deleted' === iarf_user_approval_status( 3 ), 'A deleted moderator stays deleted.' );

// Members follow their stored status.
account_state_user( 4, [ 'iarf_approval_status' => 'pending' ] );
account_state_assert( 'pending' === iarf_user_approval_status( 4 ) && false === iarf_user_is_approved( 4 ), 'A stored pending member is pending.' );
account_state_user( 5, [ 'iarf_approval_status' => 'approved' ] );
account_state_assert( true === iarf_user_is_approved( 5 ), 'A stored approved member is approved.' );
account_state_user( 6, [ 'iarf_approval_status' => 'rejected' ] );
account_state_assert( 'rejected' === iarf_user_approval_status( 6 ) && false === iarf_user_is_approved( 6 ), 'A rejected member is not approved.' );

// Without a stored status the cutoff decides: later accounts wait, earlier (historical) ones stay approved.
account_state_user( 7, [], [], '2026-07-01 00:00:00' );
account_state_assert( 'pending' === iarf_user_approval_status( 7 ), 'A member created after the cutoff without a status waits for approval.' );
account_state_user( 8, [], [], '2026-01-01 00:00:00' );
account_state_assert( 'approved' === iarf_user_approval_status( 8 ), 'A historical member without a status stays approved.' );

// An administrator created without any stored status (WP-CLI, another plugin) is approved.
account_state_user( 9, [], [ 'manage_options' ], '2026-07-01 00:00:00' );
account_state_assert( 'approved' === iarf_user_approval_status( 9 ), 'An administrator created without a status is approved.' );

account_state_assert( 'anonymous' === iarf_user_approval_status( 0 ) && false === iarf_user_is_approved( 0 ), 'A signed-out visitor is anonymous and not approved.' );

printf( "Account state tests passed (%d assertions).\n", $GLOBALS['account_state_assertions'] );
