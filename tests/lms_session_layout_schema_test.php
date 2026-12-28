<?php
/**
 * `wp iarf-lms session-layout-schema preflight | apply --yes | verify`
 * against an in-memory $wpdb that parses the command's own DDL.
 *
 *   php ../tests/lms_session_layout_schema_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class Session_Layout_Schema_Stop extends RuntimeException {}
final class WP_CLI {
	public static $lines = array();
	public static $commands = array();
	public static function line( $text ) { self::$lines[] = (string) $text; }
	public static function success( $text ) { self::$lines[] = 'Success: ' . $text; }
	public static function error( $text ) { throw new Session_Layout_Schema_Stop( (string) $text ); }
	public static function add_command( $name, $class ) { self::$commands[ $name ] = $class; }
}
$GLOBALS['options'] = array();
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

final class Session_Layout_Schema_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $tables = array();
	public $ddl = array();
	public function __construct() {
		$this->tables['wp_iarf_lms_syllabus'] = array( 'columns' => array(
			array( 'Field' => 'id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => null, 'Extra' => 'auto_increment' ),
			array( 'Field' => 'image_fit', 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null, 'Extra' => '' ),
		) );
	}
	public function esc_like( $value ) { return $value; }
	public function prepare( $query, ...$args ) {
		$index = 0;
		return (string) preg_replace_callback( '/%([sid])/', static function ( $m ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( 'i' === $m[1] ) return '`' . $value . '`';
			if ( 'd' === $m[1] ) return (string) (int) $value;
			return "'" . $value . "'";
		}, $query );
	}
	public function get_var( $sql ) {
		$this->last_error = '';
		if ( str_starts_with( $sql, 'SELECT GET_LOCK' ) ) return '1';
		if ( str_starts_with( $sql, 'SELECT RELEASE_LOCK' ) ) return '1';
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) return isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
		if ( preg_match( "/^SHOW COLUMNS FROM `([^`]+)` LIKE '(header_layout)'/", $sql, $m ) ) {
			foreach ( $this->tables[ $m[1] ]['columns'] ?? array() as $row ) {
				if ( $m[2] === $row['Field'] ) return $row['Field'];
			}
			return null;
		}
		throw new RuntimeException( 'Unexpected get_var ' . $sql );
	}
	public function get_results( $sql, $output = null ) {
		$this->last_error = '';
		if ( preg_match( '/^SHOW COLUMNS FROM `([^`]+)`$/', $sql, $m ) ) return $this->tables[ $m[1] ]['columns'] ?? array();
		throw new RuntimeException( 'Unexpected get_results ' . $sql );
	}
	public function query( $sql ) {
		$this->last_error = '';
		if ( ! preg_match( '/^ALTER TABLE `([^`]+)` ADD COLUMN `header_layout` varchar\(20\) DEFAULT NULL AFTER `image_fit`$/', $sql, $m ) ) {
			throw new RuntimeException( 'Unexpected query ' . $sql );
		}
		$this->ddl[] = $sql;
		$this->tables[ $m[1] ]['columns'][] = array( 'Field' => 'header_layout', 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null, 'Extra' => '' );
		return 0;
	}
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
$db   = new Session_Layout_Schema_DB();
$GLOBALS['wpdb'] = $db;
require_once $root . '/class-lms-session-layout-command.php';

$checks = 0;
function schema_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function schema_run( callable $call ): ?string {
	try {
		$call();
		return null;
	} catch ( Session_Layout_Schema_Stop $stop ) {
		return $stop->getMessage();
	}
}

schema_check( 'IARF_LMS_Session_Layout_Command' === ( WP_CLI::$commands['iarf-lms session-layout-schema'] ?? null ), 'the command is not registered' );
$command = new IARF_LMS_Session_Layout_Command();

// Preflight reports the missing column and changes nothing.
schema_check( null === schema_run( static fn() => $command->preflight( array(), array() ) ), 'preflight failed on a site without the column' );
$report = $command->audit();
schema_check( true === $report['table_present'] && false === $report['column_present'] && true === $report['would_add'] && false === $report['verified'] && array() === $report['blockers'], 'preflight did not report the missing column' );
schema_check( array() === $db->ddl && array() === $GLOBALS['options'], 'preflight changed something' );
schema_check( false === IARF_LMS_Session_Header_Layout_Schema::column_ready( $db ), 'the probe reported ready without the column' );
schema_check( is_string( schema_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed without the column' );
schema_check( 'Explicit --yes is required.' === schema_run( static fn() => $command->apply( array(), array() ) ) && array() === $db->ddl, 'apply ran without --yes' );

// Apply adds the column once, stamps version 1, and verifies.
schema_check( null === schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed on a site without the column' );
schema_check( 1 === count( $db->ddl ) && str_contains( $db->ddl[0], 'ADD COLUMN `header_layout` varchar(20) DEFAULT NULL AFTER `image_fit`' ), 'apply did not add exactly the header_layout column' );
schema_check( 1 === (int) $GLOBALS['options'][ IARF_LMS_Session_Header_Layout_Schema::VERSION_OPTION ], 'apply did not stamp version 1' );
schema_check( true === $command->audit()['verified'] && true === IARF_LMS_Session_Header_Layout_Schema::column_ready( $db ), 'the applied column does not verify and probe ready' );
schema_check( null === schema_run( static fn() => $command->verify( array(), array() ) ), 'verify failed after apply' );
schema_check( null === schema_run( static fn() => $command->preflight( array(), array() ) ), 'preflight failed after apply' );

// A second apply is idempotent: no further DDL.
schema_check( null === schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) && 1 === count( $db->ddl ), 'a second apply issued DDL' );

// A conflicting existing column fails closed, with no DDL. (A NOT NULL
// column defaulting to the course value is the wrong physical shape:
// session layouts inherit through NULL.)
$db->tables['wp_iarf_lms_syllabus']['columns'] = array(
	array( 'Field' => 'id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => null, 'Extra' => 'auto_increment' ),
	array( 'Field' => 'header_layout', 'Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => 'immersive', 'Extra' => '' ),
);
IARF_LMS_Session_Header_Layout_Schema::reset_cache();
$report = $command->audit();
schema_check( false === $report['verified'] && false === $report['column_ready'] && array() !== $report['blockers'], 'a conflicting column shape verified' );
schema_check( is_string( schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) ) && 1 === count( $db->ddl ), 'apply ran against a conflicting column' );
schema_check( is_string( schema_run( static fn() => $command->preflight( array(), array() ) ) ), 'preflight passed against a conflicting column' );

// An unsupported version option is a blocker.
$db->tables['wp_iarf_lms_syllabus']['columns'][1] = array( 'Field' => 'header_layout', 'Type' => 'varchar(20)', 'Null' => 'YES', 'Default' => null, 'Extra' => '' );
$GLOBALS['options'][ IARF_LMS_Session_Header_Layout_Schema::VERSION_OPTION ] = 7;
schema_check( in_array( 'Unsupported session header layout schema version option', $command->audit()['blockers'], true ), 'an unknown version option was accepted' );
$GLOBALS['options'][ IARF_LMS_Session_Header_Layout_Schema::VERSION_OPTION ] = 1;
schema_check( true === $command->audit()['verified'], 'the restored column does not verify at version 1' );

// A missing syllabus table fails closed.
$db->tables = array();
$report = $command->audit();
schema_check( false === $report['table_present'] && array() !== $report['blockers'] && false === $report['verified'], 'a missing syllabus table was not a blocker' );
schema_check( is_string( schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) ) && 1 === count( $db->ddl ), 'apply ran without the syllabus table' );

schema_check( 'tinyint' === IARF_LMS_Session_Layout_Command::normalise_type( 'tinyint(1)' ) && 'varchar(20)' === IARF_LMS_Session_Layout_Command::normalise_type( 'varchar(20)' ), 'type normalisation differs' );

echo "LMS session header layout schema command: {$checks} checks passed.\n";
