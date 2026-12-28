<?php
/**
 * Runs when an administrator deletes the plugin. The data stays, unless the site's owner has written
 *
 *     define( 'IARF_NETWORK_DELETE_DATA_ON_UNINSTALL', true );
 *
 * into wp-config.php before. Then the plugin's tables are dropped, on every site of a network. Settings, uploaded files,
 * BuddyPress groups and posts stay in any case.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
if ( ! defined( 'IARF_NETWORK_DELETE_DATA_ON_UNINSTALL' ) || true !== IARF_NETWORK_DELETE_DATA_ON_UNINSTALL ) {
	return;
}

require_once __DIR__ . '/inc/uninstall-tables.php';

/** Drops the plugin's tables of the current site. */
function iarf_network_uninstall_drop_tables(): void {
	global $wpdb;
	foreach ( iarf_network_uninstall_table_names( $wpdb ) as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}
}

if ( ! is_multisite() ) {
	iarf_network_uninstall_drop_tables();
	return;
}
foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $iarf_network_site_id ) {
	switch_to_blog( (int) $iarf_network_site_id );
	iarf_network_uninstall_drop_tables();
	restore_current_blog();
}
