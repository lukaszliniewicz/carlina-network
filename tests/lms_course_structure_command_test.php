<?php
/**
 * `wp iarf-lms course-structure preflight | apply --yes | verify` (P2 contract 1)
 * against an in-memory $wpdb that parses the command's own DDL.
 *
 *   php ../tests/lms_course_structure_command_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CLI', true );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class Structure_Command_Stop extends RuntimeException {}
final class WP_CLI {
	public static $lines = array();
	public static $commands = array();
	public static function line( $text ) { self::$lines[] = (string) $text; }
	public static function success( $text ) { self::$lines[] = 'Success: ' . $text; }
	public static function error( $text ) { throw new Structure_Command_Stop( (string) $text ); }
	public static function add_command( $name, $class ) { self::$commands[ $name ] = $class; }
}
$GLOBALS['options'] = array();
function get_option( $name, $default = false ) { return array_key_exists( $name, $GLOBALS['options'] ) ? $GLOBALS['options'][ $name ] : $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; return true; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class Structure_Command_DB {
	public $prefix = 'wp_';
	public $last_error = '';
	public $tables = array();
	public $ddl = array();
	public $detached = array();
	public $orphaned = array();
	public $empty_sections = array();
	public function __construct() {
		foreach ( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus' ) as $base ) $this->tables[ $base ] = array( 'engine' => 'InnoDB', 'columns' => array(), 'keys' => array() );
	}
	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci'; }
	public function esc_like( $value ) { return $value; }
	public function prepare( $query, ...$args ) {
		$index = 0;
		return (string) preg_replace_callback( '/%[sd]/', static function () use ( $args, &$index ) { return "'" . $args[ $index++ ] . "'"; }, $query );
	}
	public function get_var( $sql ) {
		$this->last_error = '';
		if ( str_starts_with( $sql, 'SELECT GET_LOCK' ) ) return '1';
		if ( str_starts_with( $sql, 'SELECT RELEASE_LOCK' ) ) return '1';
		if ( preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) return isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
		if ( preg_match( "/^SHOW COLUMNS FROM `([^`]+)` LIKE '([^']+)'/", $sql, $m ) ) {
			foreach ( (array) ( $this->tables[ $m[1] ]['columns'] ?? array() ) as $column ) {
				if ( ( $column['Field'] ?? null ) === $m[2] ) return $m[2];
			}
			return null;
		}
		throw new RuntimeException( 'Unexpected get_var ' . $sql );
	}
	public function get_results( $sql, $output = null ) {
		$this->last_error = '';
		if ( preg_match( "/^SHOW TABLE STATUS WHERE Name = '([^']+)'/", $sql, $m ) ) return array( array( 'Name' => $m[1], 'Engine' => $this->tables[ $m[1] ]['engine'] ) );
		if ( preg_match( '/^SHOW COLUMNS FROM `([^`]+)`/', $sql, $m ) ) return $this->tables[ $m[1] ]['columns'];
		if ( preg_match( '/^SHOW INDEX FROM `([^`]+)`/', $sql, $m ) ) return $this->tables[ $m[1] ]['keys'];
		if ( str_contains( $sql, 'FROM `wp_iarf_lms_unit_settings` u LEFT JOIN' ) ) return $this->orphaned;
		if ( str_contains( $sql, 'FROM `wp_iarf_lms_sections` c LEFT JOIN' ) ) return $this->empty_sections;
		if ( str_contains( $sql, 'LEFT JOIN' ) && str_contains( $sql, 's.parent_id = 0' ) && str_contains( $sql, 'WHERE s.id IS NULL' ) ) return $this->detached;
		throw new RuntimeException( 'Unexpected get_results ' . $sql );
	}
	public function query( $sql ) {
		$this->last_error = '';
		if ( preg_match( '/^ALTER TABLE `([^`]+)` ADD COLUMN `(\w+)` (.+)$/', $sql, $a ) ) {
			$this->ddl[] = $sql;
			$rest = $a[3];
			$null = str_contains( $rest, 'NOT NULL' ) ? 'NO' : 'YES';
			$type = trim( preg_replace( '/\s+(NOT NULL|NULL|DEFAULT NULL|DEFAULT .+)$/', '', $rest ) );
			$type = trim( preg_replace( '/\s+(NOT NULL|NULL)$/', '', $type ) );
			$default = null;
			if ( preg_match( "/DEFAULT '([^']*)'/", $rest, $d ) ) $default = $d[1];
			elseif ( preg_match( '/DEFAULT NULL/', $rest ) ) $default = null;
			elseif ( preg_match( '/DEFAULT (\S+)/', $rest, $d ) ) $default = $d[1];
			$this->tables[ $a[1] ]['columns'][] = array( 'Field' => $a[2], 'Type' => $type, 'Null' => $null, 'Default' => $default );
			return 0;
		}
		if ( ! preg_match( '/^CREATE TABLE IF NOT EXISTS `([^`]+)` \((.*)\) ENGINE=InnoDB (.*)$/s', $sql, $m ) ) throw new RuntimeException( 'Unexpected query ' . $sql );
		$this->ddl[] = $sql;
		$table       = array( 'engine' => 'InnoDB', 'columns' => array(), 'keys' => array(), 'charset' => $m[3] );
		foreach ( array_map( 'trim', explode( "\n", trim( $m[2] ) ) ) as $line ) {
			$line = rtrim( $line, ',' );
			if ( preg_match( '/^(PRIMARY KEY|UNIQUE KEY (\w+)|KEY (\w+))\s+\(([^)]+)\)$/', $line, $k ) ) {
				$name = 'PRIMARY KEY' === $k[1] ? 'PRIMARY' : ( '' !== $k[2] ? $k[2] : $k[3] );
				foreach ( array_map( 'trim', explode( ',', $k[4] ) ) as $seq => $column ) {
					$table['keys'][] = array( 'Key_name' => $name, 'Non_unique' => str_starts_with( $k[1], 'KEY' ) ? '1' : '0', 'Seq_in_index' => (string) ( $seq + 1 ), 'Column_name' => $column );
				}
			} elseif ( preg_match( '/^(\w+) (.+?) (NOT NULL|DEFAULT NULL)/', $line, $c ) ) {
				// Report MySQL 5.7 display widths to exercise the type comparison.
				$type    = preg_replace( array( '/^bigint/', '/^int/' ), array( 'bigint(20)', 'int(11)' ), $c[2] );
				$default = null;
				if ( preg_match( "/DEFAULT '([^']*)'/", $line, $d ) ) $default = $d[1];
				elseif ( preg_match( '/DEFAULT (\d+)/', $line, $d ) ) $default = $d[1];
				$table['columns'][] = array( 'Field' => $c[1], 'Type' => $type, 'Null' => 'NOT NULL' === $c[3] ? 'NO' : 'YES', 'Default' => $default );
			}
		}
		$this->tables[ $m[1] ] = $table;
		return 0;
	}
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
$db   = new Structure_Command_DB();
$GLOBALS['wpdb'] = $db;
require_once $root . '/class-lms-course-structure-command.php';

$checks = 0;
function command_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function command_run( callable $call ): ?string {
	try {
		$call();
		return null;
	} catch ( Structure_Command_Stop $stop ) {
		return $stop->getMessage();
	}
}

command_check( 'IARF_LMS_Course_Structure_Command' === ( WP_CLI::$commands['iarf-lms course-structure'] ?? null ), 'the command is not registered' );
$command = new IARF_LMS_Course_Structure_Command();

// Preflight reports and changes nothing.
command_check( null === command_run( static fn() => $command->preflight( array(), array() ) ), 'preflight failed on an empty site' );
$report = $command->audit();
command_check( array( 'wp_iarf_lms_pages', 'wp_iarf_lms_page_versions', 'wp_iarf_lms_page_translations', 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' ) === $report['would_create'] && false === $report['verified'] && array() === $db->ddl && array() === $GLOBALS['options'], 'preflight changed something or misreported' );
command_check( is_string( command_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed without tables' );
command_check( 'Explicit --yes is required.' === command_run( static fn() => $command->apply( array(), array() ) ) && array() === $db->ddl, 'apply ran without --yes' );

// A version-1 site keeps serving texts: pages ready, translations and sections
// not, and apply on it creates only the new tables and writes version 3.
$v1 = $command->create_statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' );
$db->query( $v1['iarf_lms_pages'] );
$db->query( $v1['iarf_lms_page_versions'] );
$db->ddl = array();
$GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] = 1;
IARF_LMS_Course_Structure_Schema::reset_cache();
command_check( true === IARF_LMS_Course_Structure_Schema::pages_ready( $db ) && false === IARF_LMS_Course_Structure_Schema::translations_ready( $db ) && false === IARF_LMS_Course_Structure_Schema::sections_ready( $db ), 'a version-1 site does not keep texts and refuse translations and sections' );
command_check( null === command_run( static fn() => $command->preflight( array(), array() ) ), 'preflight on a version-1 site reported a blocker' );
command_check( is_string( command_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed on a version-1 site' );
$report = $command->audit();
command_check( array( 'wp_iarf_lms_page_translations', 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' ) === $report['would_create'] && false === $report['translations_ready'] && false === $report['sections_ready'] && false === $report['tables_ready'] && true === IARF_LMS_Course_Structure_Schema::pages_ready( $db ), 'a version-1 audit misreports the later tables or the v1 tables' );
command_check( null === command_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed on a version-1 site' );
command_check( 5 === count( $db->ddl ) && str_contains( $db->ddl[0], 'iarf_lms_page_translations' ) && str_contains( $db->ddl[0], 'PRIMARY KEY  (page_id, language_code)' ) && str_contains( $db->ddl[0], 'KEY course_language (course_id, language_code)' ) && str_contains( $db->ddl[1], 'iarf_lms_sections' ) && str_contains( $db->ddl[2], 'section_id bigint unsigned DEFAULT NULL' ) && str_contains( $db->ddl[2], 'available_at datetime DEFAULT NULL' ) && str_contains( $db->ddl[2], 'KEY course_section (course_id, section_id)' ) && str_contains( $db->ddl[3], 'iarf_lms_section_translations' ) && str_contains( $db->ddl[4], 'ALTER TABLE `wp_iarf_lms_courses` ADD COLUMN `units_open`' ), 'apply on a version-1 site did not create exactly the newer tables and the courses progression column' );
command_check( 4 === (int) $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ], 'apply did not write version 4' );
command_check( true === IARF_LMS_Course_Structure_Schema::pages_ready( $db ) && true === IARF_LMS_Course_Structure_Schema::translations_ready( $db ) && true === IARF_LMS_Course_Structure_Schema::sections_ready( $db ) && true === IARF_LMS_Course_Structure_Schema::progression_ready( $db ), 'apply did not reset every schema cache' );
command_check( null === command_run( static fn() => $command->verify( array(), array() ) ), 'verify failed after apply' );
command_check( null === command_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) && 5 === count( $db->ddl ), 'a second apply issued DDL' );

// A version-2 site keeps texts and translations: apply creates only the section
// tables and stamps 3.
// Start again from a version-2 site: texts and translations present, sections not.
$db->tables = array();
foreach ( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus' ) as $base ) $db->tables[ $base ] = array( 'engine' => 'InnoDB', 'columns' => array(), 'keys' => array() );
$v2 = $command->create_statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4' );
foreach ( array( 'iarf_lms_pages', 'iarf_lms_page_versions', 'iarf_lms_page_translations' ) as $suffix ) $db->query( $v2[ $suffix ] );
$db->ddl = array();
$GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] = 2;
IARF_LMS_Course_Structure_Schema::reset_cache();
$report = $command->audit();
command_check( array( 'wp_iarf_lms_sections', 'wp_iarf_lms_unit_settings', 'wp_iarf_lms_section_translations' ) === $report['would_create'] && true === $report['translations_ready'] && false === $report['sections_ready'], 'a version-2 audit misreports the section tables' );
command_check( null === command_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed on a version-2 site' );
command_check( 4 === count( $db->ddl ) && str_contains( $db->ddl[0], 'iarf_lms_sections' ) && str_contains( $db->ddl[1], 'iarf_lms_unit_settings' ) && str_contains( $db->ddl[2], 'iarf_lms_section_translations' ) && str_contains( $db->ddl[3], 'ADD COLUMN `units_open`' ), 'apply on a version-2 site did not create only the section tables and the courses alter' );
command_check( 4 === (int) $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] && true === IARF_LMS_Course_Structure_Schema::sections_ready( $db ), 'apply on a version-2 site did not stamp version 4' );

// Apply on an empty site creates all six tables with explicit DDL and the option.
$db->tables = array();
foreach ( array( 'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus' ) as $base ) $db->tables[ $base ] = array( 'engine' => 'InnoDB', 'columns' => array(), 'keys' => array() );
$db->ddl = array();
$GLOBALS['options'] = array();
IARF_LMS_Course_Structure_Schema::reset_cache();
command_check( null === command_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed on an empty site' );
command_check( 7 === count( $db->ddl ) && str_contains( $db->ddl[0], 'ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4' ) && str_contains( $db->ddl[1], 'UNIQUE KEY page_language_hash (page_id, language_code, body_hash)' ) && str_contains( $db->ddl[6], 'ADD COLUMN `units_open`' ), 'the DDL differs' );
command_check( 4 === (int) $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ], 'apply did not write version 4 on an empty site' );

// A version-3 site: preflight reports both missing progression columns and
// changes nothing; apply alters exactly those two columns and stamps 4.
$db->tables['wp_iarf_lms_unit_settings']['columns'] = array_values( array_filter( $db->tables['wp_iarf_lms_unit_settings']['columns'], static fn( $column ) => 'available_at' !== $column['Field'] ) );
$db->tables['wp_iarf_lms_courses']['columns'] = array_values( array_filter( $db->tables['wp_iarf_lms_courses']['columns'], static fn( $column ) => 'units_open' !== $column['Field'] ) );
$db->ddl = array();
$GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] = 3;
IARF_LMS_Course_Structure_Schema::reset_cache();
command_check( null === command_run( static fn() => $command->preflight( array(), array() ) ), 'preflight on a version-3 site reported a blocker' );
$report = $command->audit();
command_check( array( 'wp_iarf_lms_unit_settings.available_at', 'wp_iarf_lms_courses.units_open' ) === $report['would_alter'] && false === $report['progression_ready'] && false === $report['verified'] && array() === $db->ddl && 3 === (int) $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ], 'preflight on a version-3 site did not report exactly the two missing columns without changing anything' );
command_check( is_string( command_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed on a version-3 site' );
command_check( null === command_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed on a version-3 site' );
command_check( 2 === count( $db->ddl ) && str_contains( $db->ddl[0], 'ALTER TABLE `wp_iarf_lms_unit_settings` ADD COLUMN `available_at` datetime DEFAULT NULL' ) && str_contains( $db->ddl[1], "ALTER TABLE `wp_iarf_lms_courses` ADD COLUMN `units_open` varchar(16) NOT NULL DEFAULT 'all'" ), 'apply on a version-3 site did not alter exactly the two progression columns' );
command_check( 4 === (int) $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] && true === IARF_LMS_Course_Structure_Schema::progression_ready( $db ), 'apply on a version-3 site did not stamp version 4 with progression ready' );
command_check( null === command_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) && 2 === count( $db->ddl ), 'a second version-4 apply issued DDL' );
// A wrong progression shape blocks verification.
$progression_columns = $db->tables['wp_iarf_lms_courses']['columns'];
foreach ( $db->tables['wp_iarf_lms_courses']['columns'] as $index => $column ) {
	if ( 'units_open' === $column['Field'] ) $db->tables['wp_iarf_lms_courses']['columns'][ $index ]['Type'] = 'varchar(20)';
}
command_check( false === $command->audit()['verified'] && in_array( 'wp_iarf_lms_courses.units_open is varchar(20) (NO), expected varchar(16) NOT NULL', $command->audit()['blockers'], true ), 'a wrong units_open shape verified' );
$db->tables['wp_iarf_lms_courses']['columns'] = $progression_columns;

// Verify lists detached texts, orphaned settings rows and empty sections as information only.
$db->detached = array( array( 'id' => '4', 'course_id' => '5', 'syllabus_id' => '99', 'title' => 'Orphan' ) );
$db->orphaned = array( array( 'syllabus_id' => '12', 'course_id' => '5', 'section_id' => '3' ) );
$db->empty_sections = array( array( 'id' => '8', 'course_id' => '5', 'title' => 'Empty heading' ) );
$report       = $command->audit();
command_check( true === $report['verified'] && array( array( 'id' => 4, 'course_id' => 5, 'syllabus_id' => 99, 'title' => 'Orphan' ) ) === $report['detached_texts'], 'detached texts were not listed as information' );
command_check( array( array( 'syllabus_id' => 12, 'course_id' => 5, 'section_id' => 3 ) ) === $report['orphaned_settings'] && array( array( 'id' => 8, 'course_id' => 5, 'title' => 'Empty heading' ) ) === $report['empty_sections'], 'orphaned settings or empty sections were not listed as information' );

// Engine, columns, keys and the option are verified.
$db->tables['wp_iarf_lms_pages']['engine'] = 'MyISAM';
command_check( is_string( command_run( static fn() => $command->verify( array(), array() ) ) ) && in_array( 'wp_iarf_lms_pages is not InnoDB', $command->audit()['blockers'], true ), 'a MyISAM table verified' );
$db->tables['wp_iarf_lms_pages']['engine'] = 'InnoDB';
$keys = $db->tables['wp_iarf_lms_page_versions']['keys'];
$db->tables['wp_iarf_lms_page_versions']['keys'] = array_values( array_filter( $keys, static fn( $key ) => 'page_language_hash' !== $key['Key_name'] ) );
command_check( false === $command->audit()['verified'], 'a missing unique key verified' );
$db->tables['wp_iarf_lms_page_versions']['keys'] = $keys;
$columns = $db->tables['wp_iarf_lms_pages']['columns'];
$db->tables['wp_iarf_lms_pages']['columns'][7]['Type'] = 'int(11)';
command_check( false === $command->audit()['verified'], 'a signed word_count verified' );
$db->tables['wp_iarf_lms_pages']['columns'] = $columns;
$translation_keys = $db->tables['wp_iarf_lms_page_translations']['keys'];
$db->tables['wp_iarf_lms_page_translations']['keys'] = array_values( array_filter( $translation_keys, static fn( $key ) => 'course_language' !== $key['Key_name'] ) );
command_check( false === $command->audit()['verified'], 'a missing translation course_language key verified' );
$db->tables['wp_iarf_lms_page_translations']['keys'] = $translation_keys;
// Every reviewed version is accepted; any other value is a blocker.
foreach ( array( 1, 2, 3, 4 ) as $version ) {
	$GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] = $version;
	command_check( ! in_array( 'Unsupported course-structure schema version option', $command->audit()['blockers'], true ), "version {$version} was reported as unsupported" );
}
$GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] = 5;
command_check( in_array( 'Unsupported course-structure schema version option', $command->audit()['blockers'], true ), 'an unknown version option was accepted' );
unset( $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] );
$GLOBALS['options'] = array( IARF_LMS_Course_Structure_Schema::VERSION_OPTION => 4 );
command_check( true === $command->audit()['verified'], 'the applied schema does not verify at version 4' );
command_check( 'YES' === $db->tables['wp_iarf_lms_unit_settings']['columns'][2]['Null'], 'the parsed DDL does not declare section_id nullable' );
unset( $GLOBALS['options'][ IARF_LMS_Course_Structure_Schema::VERSION_OPTION ] );
command_check( false === $command->audit()['verified'] && true === $command->audit()['tables_ready'], 'verify passed without the version option' );
// A nullable column elsewhere is still refused, and section_id must stay nullable.
$settings_columns = $db->tables['wp_iarf_lms_unit_settings']['columns'];
$db->tables['wp_iarf_lms_unit_settings']['columns'][2]['Null'] = 'NO';
command_check( ! $command->audit()['verified'] && in_array( 'wp_iarf_lms_unit_settings.section_id is bigint unsigned (NO), expected bigint unsigned NULL', $command->audit()['blockers'], true ), 'a NOT NULL section_id verified' );
$db->tables['wp_iarf_lms_unit_settings']['columns'] = $settings_columns;
$section_columns = $db->tables['wp_iarf_lms_sections']['columns'];
$db->tables['wp_iarf_lms_sections']['columns'][2]['Null'] = 'YES';
command_check( ! $command->audit()['verified'], 'a nullable title on the sections table verified' );
$db->tables['wp_iarf_lms_sections']['columns'] = $section_columns;
command_check( 'bigint unsigned' === IARF_LMS_Course_Structure_Command::normalise_type( 'bigint(20) unsigned' ) && 'char(64)' === IARF_LMS_Course_Structure_Command::normalise_type( 'char(64)' ), 'type normalisation differs' );

echo "LMS course-structure command: {$checks} checks passed.\n";
