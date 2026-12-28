<?php
/**
 * `wp iarf-lms learner-note-schema preflight | apply --yes | verify`
 * against an in-memory $wpdb that parses the command's own DDL.
 *
 *   php ../tests/lms_learner_note_schema_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class Learner_Note_Schema_Stop extends RuntimeException {}
final class WP_CLI {
	public static $lines = array();
	public static $commands = array();
	public static function line( $text ) { self::$lines[] = (string) $text; }
	public static function success( $text ) { self::$lines[] = 'Success: ' . $text; }
	public static function error( $text ) { throw new Learner_Note_Schema_Stop( (string) $text ); }
	public static function add_command( $name, $class ) { self::$commands[ $name ] = $class; }
}
$GLOBALS['options'] = array();
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }

final class Learner_Note_Schema_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $tables = array();
	public $ddl = array();
	public function __construct() {
		$this->tables['wp_iarf_lms_assessment_attempts'] = array( 'columns' => array(
			array( 'Field' => 'id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => null, 'Extra' => 'auto_increment' ),
			array( 'Field' => 'passed', 'Type' => 'tinyint(1)', 'Null' => 'YES', 'Default' => null, 'Extra' => '' ),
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
		if ( preg_match( "/^SHOW COLUMNS FROM `([^`]+)` LIKE '(learner_note)'/", $sql, $m ) ) {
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
		if ( ! preg_match( '/^ALTER TABLE `([^`]+)` ADD COLUMN `learner_note` text DEFAULT NULL AFTER `passed`$/', $sql, $m ) ) {
			throw new RuntimeException( 'Unexpected query ' . $sql );
		}
		$this->ddl[] = $sql;
		$this->tables[ $m[1] ]['columns'][] = array( 'Field' => 'learner_note', 'Type' => 'text', 'Null' => 'YES', 'Default' => null, 'Extra' => '' );
		return 0;
	}
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
$db   = new Learner_Note_Schema_DB();
$GLOBALS['wpdb'] = $db;
require_once $root . '/class-lms-learner-note-command.php';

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
	} catch ( Learner_Note_Schema_Stop $stop ) {
		return $stop->getMessage();
	}
}

schema_check( 'IARF_LMS_Learner_Note_Command' === ( WP_CLI::$commands['iarf-lms learner-note-schema'] ?? null ), 'the command is not registered' );
$command = new IARF_LMS_Learner_Note_Command();
$installer = (string) file_get_contents( $root . '/helpers/lms-db-installer.php' );
schema_check( str_contains( $installer, "LEARNER_NOTE_SCHEMA_OPTION = '" . IARF_LMS_Learner_Note_Command::VERSION_OPTION . "'" ) && str_contains( $installer, "LEARNER_NOTE_SCHEMA_VERSION = '" . IARF_LMS_Learner_Note_Command::VERSION . "'" ), 'the command and the installer store different markers' );
schema_check( str_contains( $installer, 'learner_note text DEFAULT NULL,' ), 'the installer creates another column shape' );
schema_check( str_contains( (string) file_get_contents( $root . '/class-lms-loader.php' ), "'class-lms-learner-note-command.php'" ), 'the loader does not load the command' );

// Preflight reports the missing column and changes nothing.
schema_check( null === schema_run( static fn() => $command->preflight( array(), array() ) ), 'preflight failed on a site without the column' );
$report = $command->audit();
schema_check( true === $report['table_present'] && false === $report['column_present'] && true === $report['would_add'] && false === $report['verified'] && array() === $report['blockers'], 'preflight did not report the missing column' );
schema_check( array() === $db->ddl && array() === $GLOBALS['options'], 'preflight changed something' );
schema_check( is_string( schema_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed without the column' );
schema_check( 'Explicit --yes is required.' === schema_run( static fn() => $command->apply( array(), array() ) ) && array() === $db->ddl, 'apply ran without --yes' );

// Apply adds the column once, stores the version, and verifies.
schema_check( null === schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed on a site without the column' );
schema_check( 1 === count( $db->ddl ) && str_contains( $db->ddl[0], 'ADD COLUMN `learner_note` text DEFAULT NULL AFTER `passed`' ), 'apply did not add exactly the learner_note column' );
schema_check( '1.14.10' === $GLOBALS['options'][ IARF_LMS_Learner_Note_Command::VERSION_OPTION ], 'apply did not store the version' );
schema_check( true === $command->audit()['verified'], 'the applied column does not verify' );
schema_check( null === schema_run( static fn() => $command->verify( array(), array() ) ), 'verify failed after apply' );
schema_check( null === schema_run( static fn() => $command->preflight( array(), array() ) ), 'preflight failed after apply' );

// A second apply is idempotent: no further DDL.
schema_check( null === schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) && 1 === count( $db->ddl ), 'a second apply issued DDL' );

// A conflicting existing column fails closed, with no DDL.
$db->tables['wp_iarf_lms_assessment_attempts']['columns'] = array(
	array( 'Field' => 'id', 'Type' => 'bigint(20)', 'Null' => 'NO', 'Default' => null, 'Extra' => 'auto_increment' ),
	array( 'Field' => 'learner_note', 'Type' => 'text', 'Null' => 'NO', 'Default' => '', 'Extra' => '' ),
);
$report = $command->audit();
schema_check( false === $report['verified'] && false === $report['column_ready'] && array() !== $report['blockers'], 'a conflicting column shape verified' );
schema_check( is_string( schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) ) && 1 === count( $db->ddl ), 'apply ran against a conflicting column' );
schema_check( is_string( schema_run( static fn() => $command->preflight( array(), array() ) ) ), 'preflight passed against a conflicting column' );

// An unsupported version option is a blocker.
$db->tables['wp_iarf_lms_assessment_attempts']['columns'][1] = array( 'Field' => 'learner_note', 'Type' => 'text', 'Null' => 'YES', 'Default' => null, 'Extra' => '' );
$GLOBALS['options'][ IARF_LMS_Learner_Note_Command::VERSION_OPTION ] = '9.9.9';
schema_check( in_array( 'Unsupported learner note schema version option', $command->audit()['blockers'], true ), 'an unknown version option was accepted' );
$GLOBALS['options'][ IARF_LMS_Learner_Note_Command::VERSION_OPTION ] = '1.14.10';
schema_check( true === $command->audit()['verified'], 'the restored column does not verify at its version' );

// A missing attempts table fails closed.
$db->tables = array();
$report = $command->audit();
schema_check( false === $report['table_present'] && array() !== $report['blockers'] && false === $report['verified'], 'a missing attempts table was not a blocker' );
schema_check( is_string( schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) ) && 1 === count( $db->ddl ), 'apply ran without the attempts table' );

echo "LMS learner note schema command: {$checks} checks passed.\n";
