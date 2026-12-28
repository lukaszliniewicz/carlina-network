<?php

declare(strict_types=1);

// BuddyPress' AJAX writes are unhooked; its reads, and the Network's own guards, stay.
define( 'ABSPATH', __DIR__ );

$GLOBALS['ajax_hooks'] = [];
$GLOBALS['ajax_priorities'] = [];

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	return true;
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['ajax_hooks'][ $hook ][] = $callback;
	$GLOBALS['ajax_priorities'][ $hook ] = $priority;
	return true;
}
function remove_all_actions( $hook, $priority = false ) {
	unset( $GLOBALS['ajax_hooks'][ $hook ] );
	return true;
}
function sanitize_key( $key ) {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

function ajax_writes_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// Handlers as the BuddyPress template packs register them, plus the Network's own guard on the favourite action.
add_action( 'wp_ajax_post_update', 'bp_legacy_theme_post_update' );
add_action( 'wp_ajax_nopriv_joinleave_group', 'bp_legacy_theme_ajax_joinleave_group' );
add_action( 'wp_ajax_messages_send_message', 'bp_nouveau_ajax_messages_send_message' );
add_action( 'wp_ajax_activity_get_older_updates', 'bp_legacy_theme_activity_template_loader' );
add_action( 'wp_ajax_activity_mark_fav', [ 'IARF_Activity_BuddyPress_Write_Adapter', 'favorite_ajax_guard' ], 0 );

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security-core.php';

ajax_writes_assert( 999 === ($GLOBALS['ajax_priorities']['wp_loaded'] ?? null), 'The unhooking runs on wp_loaded, after BuddyPress has registered its handlers on init.' );

iarf_unhook_buddypress_ajax_writes();

ajax_writes_assert( [] === ( $GLOBALS['ajax_hooks']['wp_ajax_post_update'] ?? [] ), 'A post through BuddyPress\' AJAX handler is no longer reachable.' );
ajax_writes_assert( [] === ( $GLOBALS['ajax_hooks']['wp_ajax_nopriv_joinleave_group'] ?? [] ), 'Joining a group through BuddyPress\' AJAX handler is no longer reachable.' );
ajax_writes_assert( [] === ( $GLOBALS['ajax_hooks']['wp_ajax_messages_send_message'] ?? [] ), 'Sending a message through BuddyPress\' AJAX handler is no longer reachable.' );
ajax_writes_assert( 1 === count( $GLOBALS['ajax_hooks']['wp_ajax_activity_get_older_updates'] ?? [] ), 'BuddyPress\' AJAX reads keep their handler.' );
ajax_writes_assert( 1 === count( $GLOBALS['ajax_hooks']['wp_ajax_activity_mark_fav'] ?? [] ), 'The Network\'s own favourite guard stays registered.' );

echo "BuddyPress AJAX writes are unhooked: ok\n";
