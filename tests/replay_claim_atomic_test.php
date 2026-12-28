<?php

declare(strict_types=1);

// A replay claim must be won by one request only, even when another request inserts the same nonce after this one read it.
define( 'ABSPATH', __DIR__ );

$GLOBALS['replay_options'] = [];
$GLOBALS['replay_stale_reads'] = [];

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	return true;
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	return true;
}
function sanitize_key( $key ) {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}
function get_transient( $key ) {
	return false;
}
function set_transient( $key, $value, $ttl ) {
	return true;
}
function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
	return false;
}
function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
	return true;
}
function wp_cache_delete( $key, $group = '' ) {
	return true;
}
function get_option( $key, $default = false ) {
	if ( ! empty( $GLOBALS['replay_stale_reads'][ $key ] ) ) {
		unset( $GLOBALS['replay_stale_reads'][ $key ] );
		return $default;
	}
	return $GLOBALS['replay_options'][ $key ] ?? $default;
}
function delete_option( $key ) {
	unset( $GLOBALS['replay_options'][ $key ] );
	return true;
}
// Core's add_option() upserts on a duplicate key and reports success (wp-includes/option.php).
function add_option( $key, $value, $deprecated = '', $autoload = true ) {
	$GLOBALS['replay_options'][ $key ] = (string) $value;
	return true;
}

// The options table's unique key: an ignored insert affects no row, any other duplicate is an error.
final class Replay_Test_Database {
	public $options = 'wp_options';

	public function prepare( $sql, ...$args ) {
		return [ 'sql' => (string) $sql, 'args' => $args ];
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function query( $statement ) {
		if ( ! is_array( $statement ) || ! str_contains( $statement['sql'], 'INSERT' ) ) {
			return 0;
		}
		[ $name, $value ] = $statement['args'];
		if ( array_key_exists( $name, $GLOBALS['replay_options'] ) ) {
			return str_contains( $statement['sql'], 'INSERT IGNORE' ) ? 0 : false;
		}
		$GLOBALS['replay_options'][ $name ] = $value;
		return 1;
	}
}

$GLOBALS['wpdb'] = new Replay_Test_Database();

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/security-core.php';

function replay_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$clock = 1_800_000_000;

replay_assert( true === iarf_claim_replay_nonce( 'admin_confirmation', 'nonce-1', 600, $clock ), 'the first claim of a nonce wins' );
replay_assert( false === iarf_claim_replay_nonce( 'admin_confirmation', 'nonce-1', 600, $clock ), 'a second claim of the same nonce is refused' );

$stored = array_key_first( $GLOBALS['replay_options'] );
replay_assert( is_string( $stored ) && str_starts_with( $stored, '_iarf_replay_' ), 'the claim is one option row' );
$expiry = (int) $GLOBALS['replay_options'][ $stored ];

// Another request has inserted the row with a different expiry after this one read the option as absent.
$GLOBALS['replay_stale_reads'][ $stored ] = true;
replay_assert(
	false === iarf_claim_replay_nonce( 'admin_confirmation', 'nonce-1', 601, $clock ),
	'a claim that raced an insert for the same nonce is refused'
);
replay_assert( (int) $GLOBALS['replay_options'][ $stored ] === $expiry, 'the winning claim keeps its expiry' );

replay_assert(
	true === iarf_claim_replay_nonce( 'admin_confirmation', 'nonce-1', 600, $clock + 700 ),
	'an expired claim can be taken again'
);

echo "replay claims are atomic: ok\n";
