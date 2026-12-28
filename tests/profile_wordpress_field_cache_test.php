<?php

declare(strict_types=1);

/** An edited or erased biography must not go on being read from BuddyPress's cache. */

define( 'ABSPATH', __DIR__ . '/' );

$hooks = [];
$deleted = [];
$buddypress = (object) [ 'profile' => (object) [ 'table_name_fields' => 'wp_bp_xprofile_fields' ] ];

function add_action( string $hook, callable $callback, int $priority = 10, int $arguments = 1 ): void {
	$GLOBALS['hooks'][ $hook ][] = [ $callback, $arguments ];
}
function fire( string $hook, mixed ...$arguments ): void {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? [] as [ $callback, $count ] ) {
		$callback( ...array_slice( $arguments, 0, $count ) );
	}
}
function buddypress(): object {
	return $GLOBALS['buddypress'];
}
function bp_xprofile_get_wp_user_keys(): array {
	return [ 'first_name', 'last_name', 'user_url', 'description' ];
}
function wp_cache_delete( mixed $key, string $group ): void {
	$GLOBALS['deleted'][] = $group . '/' . $key;
}

$wpdb = new class() {
	public int $queries = 0;
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( string $query, mixed ...$values ): string {
		return $query . ' ' . implode( ' ', $values );
	}
	public function get_col( string $query ): array {
		++$this->queries;
		assert_same( true, str_ends_with( $query, 'wp_bp_xprofile_fields wp-%' ), 'only fields WordPress stores are asked for' );
		return [ '13', '21' ];
	}
};

function assert_same( mixed $expected, mixed $actual, string $message ): void {
	if ( $expected !== $actual ) {
		fwrite( STDERR, "FAIL: $message\n" . var_export( $actual, true ) . "\n" );
		exit( 1 );
	}
}

require __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-wordpress-field-cache.php';
IARF_Profile_WordPress_Field_Cache::register_hooks();

$expected = [ 'bp_user_mid/7', 'bp_xprofile_data/7:13', 'bp_xprofile_data/7:21' ];
fire( 'updated_user_meta', 90, 7, 'description', 'New text' );
assert_same( $expected, $deleted, 'an edited biography leaves the cache' );

$deleted = [];
fire( 'deleted_user_meta', [ 90 ], 7, 'description', '' );
assert_same( $expected, $deleted, 'an erased biography leaves the cache' );

$deleted = [];
fire( 'added_user_meta', 91, 7, 'description', 'First text' );
assert_same( $expected, $deleted, 'a first biography leaves the cache' );

$deleted = [];
fire( 'profile_update', 7, (object) [], [] );
assert_same( $expected, $deleted, 'a changed website address leaves the cache' );

$deleted = [];
$before = $wpdb->queries;
fire( 'updated_user_meta', 92, 7, 'last_activity', 'now' );
fire( 'profile_update', 0 );
assert_same( [ [], $before ], [ $deleted, $wpdb->queries ], 'other changes cost nothing' );

$buddypress = (object) [];
fire( 'profile_update', 7 );
assert_same( [], $deleted, 'without profile fields nothing happens' );

echo "Profile WordPress field cache: ok\n";
