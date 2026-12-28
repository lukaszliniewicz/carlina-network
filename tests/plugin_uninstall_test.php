<?php

declare( strict_types = 1 );

// Deleting the plugin keeps its data unless wp-config.php asks for the deletion, and then drops only the listed tables.

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require_once $plugin . 'inc/uninstall-tables.php';

function uninstall_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Plugin uninstall test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Runs uninstall.php in a process of its own with the constant given as PHP source ('' leaves it out), and returns the queries. */
function uninstall_test_run( string $constant, bool $multisite = false ): array {
	global $plugin;
	$script = 'define( "WP_UNINSTALL_PLUGIN", "iarf-network/iarf-network.php" );'
		. ( '' === $constant ? '' : " define( 'IARF_NETWORK_DELETE_DATA_ON_UNINSTALL', {$constant} );" )
		. ' class Uninstall_Test_Database { public string $prefix = "wp_"; public array $queries = array();'
		. ' public function prepare( string $sql, string $name ) { return str_replace( "%i", "`" . $name . "`", $sql ); }'
		. ' public function query( string $sql ) { $this->queries[] = $sql; return 0; } }'
		. ' $GLOBALS["wpdb"] = new Uninstall_Test_Database();'
		. ' function is_multisite() { return ' . var_export( $multisite, true ) . '; }'
		. ' function get_sites( $query ) { return array( 1, 2 ); }'
		. ' function switch_to_blog( $id ) { $GLOBALS["wpdb"]->prefix = 1 === $id ? "wp_" : "wp_{$id}_"; }'
		. ' function restore_current_blog() { $GLOBALS["wpdb"]->prefix = "wp_"; }'
		. ' register_shutdown_function( static fn() => print( json_encode( $GLOBALS["wpdb"]->queries ) ) );'
		. ' require ' . var_export( $plugin . 'uninstall.php', true ) . ';';
	$process = proc_open( array( PHP_BINARY, '-r', $script ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	uninstall_test_assert( is_resource( $process ), 'the uninstall file can run in a separate process' );
	$output = (string) stream_get_contents( $pipes[1] );
	$errors = (string) stream_get_contents( $pipes[2] );
	proc_close( $process );
	uninstall_test_assert( '' === trim( $errors ), 'the uninstall file runs without errors: ' . trim( $errors ) );
	$queries = json_decode( $output, true );
	uninstall_test_assert( is_array( $queries ), 'the uninstall file reports its queries: ' . $output );
	return $queries;
}

$names = iarf_network_uninstall_table_names( (object) array( 'prefix' => 'wp_' ) );
$drops = static fn( string $prefix ): array => array_map(
	static fn( string $name ): string => "DROP TABLE IF EXISTS `{$name}`",
	iarf_network_uninstall_table_names( (object) array( 'prefix' => $prefix ) )
);

uninstall_test_assert( array() === uninstall_test_run( '' ), 'without the constant nothing is deleted' );
foreach ( array( 'false', '0', '1', "'yes'" ) as $value ) {
	uninstall_test_assert( array() === uninstall_test_run( $value ), "the value {$value} deletes nothing: only true does" );
}
uninstall_test_assert( $drops( 'wp_' ) === uninstall_test_run( 'true' ), 'with the constant exactly the listed tables are dropped' );
uninstall_test_assert( array_merge( $drops( 'wp_' ), $drops( 'wp_2_' ) ) === uninstall_test_run( 'true', true ), 'in a network each site loses its own tables' );

uninstall_test_assert( $names === array_unique( $names ), 'no table is listed twice' );
foreach ( $names as $name ) {
	uninstall_test_assert( 1 === preg_match( '/^wp_iarf_[a-z0-9_]+$/', $name ), "{$name} is a table name of the plugin" );
}
// Tables of other plugins that begin the same way.
foreach ( array( 'iarf_accounts', 'iarf_contacts', 'iarf_docs', 'iarf_ledger', 'iarf_membership_applications', 'iarf_platform_jobs', 'iarf_site_translations' ) as $foreign ) {
	uninstall_test_assert( ! in_array( 'wp_' . $foreign, $names, true ), "{$foreign} belongs to another plugin" );
}

echo 'Plugin uninstall test passed (' . count( $names ) . " tables).\n";
