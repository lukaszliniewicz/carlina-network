<?php
/**
 * The worship relation table is created only when something supplies the worship catalogue. A site without one gets
 * no worship table; once a site supplies one, the table is created.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/tests/fixtures/worship-gate/' );
define( 'IARF_CAL_NETWORK_MODULE', true );

$GLOBALS['worship_filters']      = array();
$GLOBALS['worship_gate_dbdelta'] = 0;

function __( string $text, string $domain = '' ): string {
	return $text;
}

function apply_filters( string $tag, $value, ...$args ) {
	foreach ( $GLOBALS['worship_filters'][ $tag ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function do_action( $tag, ...$args ) {
	return null;
}

function get_transient( $key ) {
	return false;
}

function set_transient( $key, $value, $ttl = 0 ) {
	return true;
}

function delete_transient( $key ) {
	return true;
}

function update_option( $key, $value, $autoload = null ) {
	return true;
}

function get_option( $key, $default = false ) {
	return $default;
}

final class Worship_Gate_Wpdb {
	public string $prefix     = 'wp_';
	public string $last_error = '';

	public function get_charset_collate(): string {
		return 'DEFAULT CHARSET=utf8mb4';
	}

	public function prepare( string $sql, ...$args ): string {
		return $sql;
	}

	public function query( string $sql ) {
		return 0;
	}

	public function get_var( string $sql ) {
		return null;
	}

	public function get_row( string $sql ) {
		return null;
	}

	public function get_results( string $sql ) {
		return array();
	}

	public function get_col( string $sql ) {
		return array();
	}
}

$GLOBALS['wpdb'] = new Worship_Gate_Wpdb();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-relation.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

$assertions = 0;
function worship_gate_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

// 1. Nothing supplies the catalogue: the relation table is not created.
IARF_Cal_Worship_Relation::maybe_install();
worship_gate_assert( 0 === $GLOBALS['worship_gate_dbdelta'], 'a worship table was created while nothing supplies the worship catalogue' );

// 2. A site supplies the catalogue: the table is created.
$stand_in = new Worship_Source_Stand_In();
$GLOBALS['worship_filters']['iarf_cal_worship_source'][] = static fn( $value ) => $stand_in;
IARF_Cal_Worship_Relation::maybe_install();
worship_gate_assert( $GLOBALS['worship_gate_dbdelta'] >= 1, 'the worship table was not created once a site supplies the catalogue' );

echo "Calendar worship gate test passed ({$assertions} assertions).\n";
