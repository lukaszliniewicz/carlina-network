<?php
/**
 * Fresh-site probe, run by driver.py as `wp eval-file probe.php <member_id>`.
 *
 * Compares the tables the package's CREATE TABLE statements name (expected-tables.json,
 * made by tables.py) with the database, and creates the BuddyPress group the HTTP steps
 * write into. Prints one JSON object on the last line.
 */

global $wpdb;

$expected = json_decode( (string) file_get_contents( '/opt/iarf-fresh/expected-tables.json' ), true );
$present  = array_flip( $wpdb->get_col( 'SHOW TABLES' ) );
$missing  = [];
foreach ( $expected['tables'] as $row ) {
	$name = str_replace( '{prefix}', $wpdb->prefix, $row['table'] );
	if ( ! isset( $present[ $name ] ) ) {
		$missing[] = [ 'table' => $name, 'created_by' => $row['source'] ];
	}
}

// The tables the plugin names for its removal are the tables of this site: every plugin table here is the Network's own.
$list     = WP_PLUGIN_DIR . '/iarf-network/inc/uninstall-tables.php';
$unlisted = [];
if ( is_readable( $list ) ) {
	require_once $list;
	$listed   = iarf_network_uninstall_table_names( $wpdb );
	$own      = array_filter( array_keys( $present ), static fn( $name ): bool => str_starts_with( (string) $name, $wpdb->prefix . 'iarf' ) );
	$unlisted = array_values( array_diff( $own, $listed ) );
	// A table that tables.py names as made on demand may be missing here.
	$on_demand = [];
	foreach ( $expected['excluded'] ?? [] as $row ) {
		foreach ( $row['tables'] ?? [] as $name ) $on_demand[] = str_replace( '{prefix}', $wpdb->prefix, $name );
	}
	foreach ( array_diff( $listed, $own, array_column( $missing, 'table' ), $on_demand ) as $name ) {
		$missing[] = [ 'table' => $name, 'created_by' => 'inc/uninstall-tables.php' ];
	}
}

$admin_ids = get_users( [ 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1, 'fields' => 'ID' ] );
$admin_id  = (int) ( $admin_ids[0] ?? 0 );
$member_id = (int) ( $args[0] ?? 0 );

$group_id = function_exists( 'groups_create_group' ) ? groups_create_group(
	[
		'creator_id'  => $admin_id,
		'name'        => 'Fresh site check group',
		'description' => 'Created by the fresh-site check.',
		'status'      => 'public',
	]
) : false;
$joined = $group_id && $member_id ? (bool) groups_join_group( (int) $group_id, $member_id ) : false;

echo wp_json_encode(
	[
		'table_names'    => count( $expected['tables'] ),
		'excluded'       => count( $expected['excluded'] ?? [] ),
		'missing_tables' => $missing,
		'unlisted_tables' => $unlisted,
		'admin_id'       => $admin_id,
		'group_id'       => (int) $group_id,
		'member_joined'  => $joined,
	]
) . "\n";
