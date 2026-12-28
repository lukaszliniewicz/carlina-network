<?php
/**
 * `wp iarf-lms share-links-schema preflight | apply --yes | verify` and the
 * share link schema installer against an in-memory $wpdb that applies the
 * command's own DDL.
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WP_CLI', true );

final class WP_Error {
	public function __construct( private string $code, private string $message = '', private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function get_option( $name, $default = false ) { return $GLOBALS['test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['test_options'][ $name ] = $value;
	$GLOBALS['test_option_writes'][]  = $name;
	return true;
}
function dbDelta( $sql ) {
	$GLOBALS['test_db']->apply_ddl( (string) $sql );
	return array();
}

final class WP_CLI_Exception extends RuntimeException {
	public function __construct( public string $kind, string $message ) { parent::__construct( $message ); }
}
final class WP_CLI {
	public static array $lines = array();
	public static array $commands = array();
	public static function line( $message = '' ): void { self::$lines[] = (string) $message; }
	public static function success( $message = '' ): void { self::$lines[] = 'SUCCESS: ' . (string) $message; }
	public static function warning( $message = '' ): void { self::$lines[] = 'WARNING: ' . (string) $message; }
	public static function error( $message ): void { throw new WP_CLI_Exception( 'error', (string) $message ); }
	public static function add_command( $name, $callable ): void { self::$commands[ $name ] = $callable; }
}

final class Share_Link_Schema_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public bool $lock_free = true;
	public array $tables = array();
	public array $ddl = array();

	public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$index = 0;
		return (string) preg_replace_callback( '/%([isd])/i', static function ( $m ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? '';
			if ( 'i' === strtolower( $m[1] ) ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
			if ( 'd' === strtolower( $m[1] ) ) return (string) (int) $value;
			return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
		}, $query );
	}

	public function get_var( string $sql ) {
		$this->last_error = '';
		if ( str_contains( $sql, 'GET_LOCK' ) ) return $this->lock_free ? '1' : '0';
		if ( str_contains( $sql, 'RELEASE_LOCK' ) ) return '1';
		if ( str_contains( $sql, 'SHOW TABLES LIKE' ) ) {
			preg_match( "/'([^']+)'/", $sql, $match );
			$table = $match[1] ?? '';
			return isset( $this->tables[ $table ] ) ? $table : null;
		}
		return null;
	}

	public function get_results( string $sql, $output = null ) {
		unset( $output );
		$this->last_error = '';
		if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', $sql, $match ) ) {
			return $this->tables[ $match[1] ]['columns'] ?? array();
		}
		if ( preg_match( '/SHOW INDEX FROM `([^`]+)`/', $sql, $match ) ) {
			return $this->tables[ $match[1] ]['indexes'] ?? array();
		}
		return array();
	}

	public function apply_ddl( string $sql ): void {
		$this->ddl[] = $sql;
		if ( ! preg_match( '/CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?\s*\((.*)\)\s*ENGINE=InnoDB/si', $sql, $match ) ) return;
		$table   = $match[1];
		$columns = array();
		$indexes = array();
		$add_index = static function( string $name, int $non_unique, string $list ) use ( &$indexes ): void {
			$seq = 1;
			foreach ( explode( ',', $list ) as $column ) {
				$column = trim( $column, " \t\n\r\0\x0B`" );
				if ( '' === $column ) continue;
				$indexes[] = array(
					'Key_name'     => $name,
					'Non_unique'   => $non_unique,
					'Seq_in_index' => $seq++,
					'Column_name'  => $column,
				);
			}
		};
		foreach ( preg_split( '/\r?\n/', $match[2] ) as $line ) {
			$line = trim( $line, " \t\r\n," );
			if ( '' === $line ) continue;
			if ( preg_match( '/^PRIMARY KEY\s*\(([^)]+)\)/i', $line, $key ) ) {
				$add_index( 'PRIMARY', 0, $key[1] );
				continue;
			}
			if ( preg_match( '/^UNIQUE KEY\s+`?([A-Za-z0-9_]+)`?\s*\(([^)]+)\)/i', $line, $key ) ) {
				$add_index( $key[1], 0, $key[2] );
				continue;
			}
			if ( preg_match( '/^KEY\s+`?([A-Za-z0-9_]+)`?\s*\(([^)]+)\)/i', $line, $key ) ) {
				$add_index( $key[1], 1, $key[2] );
				continue;
			}
			if ( preg_match( '/^([a-z_][a-z0-9_]*)\s+([a-z]+(?:\([^)]*\))?(?:\s+unsigned)?)\s*(.*)$/i', $line, $column ) ) {
				$rest    = ' ' . $column[3];
				$null    = preg_match( '/\bNOT NULL\b/i', $rest ) ? 'NO' : 'YES';
				$default = null;
				if ( preg_match( "/\bDEFAULT\s+'((?:[^']|'')*)'/i", $rest, $default_match ) ) {
					$default = str_replace( "''", "'", $default_match[1] );
				} elseif ( preg_match( '/\bDEFAULT\s+([^\s,]+)/i', $rest, $default_match ) && 'NULL' !== strtoupper( $default_match[1] ) ) {
					$default = $default_match[1];
				}
				$columns[] = array(
					'Field'   => $column[1],
					'Type'    => $column[2],
					'Null'    => $null,
					'Default' => $default,
					'Extra'   => preg_match( '/\bAUTO_INCREMENT\b/i', $rest ) ? 'auto_increment' : '',
				);
			}
		}
		$this->tables[ $table ] = array( 'columns' => $columns, 'indexes' => $indexes );
	}
}

function share_link_schema_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Share link schema test failed: {$message}\n" );
		exit( 1 );
	}
}
function share_link_schema_run( callable $call ): ?string {
	try {
		$call();
		return null;
	} catch ( WP_CLI_Exception $error ) {
		return $error->getMessage();
	}
}
function share_link_schema_report(): array {
	foreach ( array_reverse( WP_CLI::$lines ) as $line ) {
		$decoded = json_decode( (string) $line, true );
		if ( is_array( $decoded ) && isset( $decoded['table'] ) ) return $decoded;
	}
	return array();
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms';
require_once $root . '/class-lms-share-link-schema-command.php';

$db = new Share_Link_Schema_Test_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['test_db'] = $db;
$GLOBALS['test_options'] = array();
$GLOBALS['test_option_writes'] = array();
$command = new IARF_LMS_Share_Link_Schema_Command();

share_link_schema_assert( 'IARF_LMS_Share_Link_Schema_Command' === ( WP_CLI::$commands['iarf-lms share-links-schema'] ?? null ), 'the command is not registered' );
share_link_schema_assert( 'wp_iarf_lms_share_links' === IARF_LMS_Share_Link_Schema::table(), 'the table name is wrong' );
share_link_schema_assert( false === IARF_LMS_Share_Link_Schema::ready(), 'the schema reports ready before it is stamped' );

/* Preflight on an empty database reports what apply would create and changes nothing. */
WP_CLI::$lines = array();
share_link_schema_assert( null === share_link_schema_run( static fn() => $command->preflight( array(), array() ) ), 'preflight failed on an empty database' );
$report = share_link_schema_report();
share_link_schema_assert( false === $report['table_present'] && true === $report['would_create'] && false === $report['verified'] && array() === $report['blockers'], 'preflight did not report the missing share links table' );
share_link_schema_assert( array() === $db->ddl && array() === $GLOBALS['test_options'], 'preflight created something or stamped the marker' );

/* Verify fails before the table exists. */
share_link_schema_assert( is_string( share_link_schema_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed without the share links table' );

/* Apply refuses without --yes. */
share_link_schema_assert( 'Explicit --yes is required.' === share_link_schema_run( static fn() => $command->apply( array(), array() ) ), 'apply without --yes gave the wrong refusal' );
share_link_schema_assert( array() === $db->ddl && array() === $db->tables && array() === $GLOBALS['test_options'], 'apply without --yes changed something' );

/* Fresh install creates the table, verifies it and stamps the marker. */
share_link_schema_assert( true === IARF_LMS_Share_Link_Schema::install(), 'fresh install failed' );
share_link_schema_assert( 1 === count( $db->ddl ) && str_contains( $db->ddl[0], 'CREATE TABLE wp_iarf_lms_share_links' ), 'fresh install did not create the share links table' );
share_link_schema_assert( str_contains( $db->ddl[0], 'ENGINE=InnoDB' ) && str_contains( $db->ddl[0], 'selector char(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL' ) && str_contains( $db->ddl[0], 'UNIQUE KEY selector (selector)' ) && str_contains( $db->ddl[0], 'KEY course_links (course_id, revoked_at, expires_at)' ), 'fresh install issued incomplete DDL' );
share_link_schema_assert( isset( $db->tables['wp_iarf_lms_share_links'] ) && true === IARF_LMS_Share_Link_Schema::ready(), 'fresh install did not create and stamp the table' );
share_link_schema_assert( IARF_LMS_Share_Link_Schema::VERSION === ( $GLOBALS['test_options'][ IARF_LMS_Share_Link_Schema::OPTION ] ?? null ) && true === IARF_LMS_Share_Link_Schema::verify(), 'fresh install marker or verification disagrees' );
WP_CLI::$lines = array();
share_link_schema_assert( null === share_link_schema_run( static fn() => $command->verify( array(), array() ) ), 'verify failed after fresh install' );
share_link_schema_assert( true === ( share_link_schema_report()['verified'] ?? null ), 'verify report is not verified after fresh install' );

/* A second install is idempotent: no DDL and the marker remains. */
$db->ddl = array();
share_link_schema_assert( true === IARF_LMS_Share_Link_Schema::install(), 'second install failed' );
share_link_schema_assert( array() === $db->ddl, 'second install ran DDL again: ' . json_encode( $db->ddl ) );
share_link_schema_assert( IARF_LMS_Share_Link_Schema::VERSION === ( $GLOBALS['test_options'][ IARF_LMS_Share_Link_Schema::OPTION ] ?? null ), 'second install changed the marker' );

/* Not ready until stamped, even with a verified table. */
$GLOBALS['test_options'] = array();
share_link_schema_assert( false === IARF_LMS_Share_Link_Schema::ready(), 'ready ignores a missing marker' );
share_link_schema_assert( true === IARF_LMS_Share_Link_Schema::verify(), 'the existing table no longer verifies' );
share_link_schema_assert( true === IARF_LMS_Share_Link_Schema::install(), 'installing over a verified table failed' );
share_link_schema_assert( array() === $db->ddl && true === IARF_LMS_Share_Link_Schema::ready(), 'stamping a verified existing table ran DDL or failed' );

/* Apply stamps an existing verified table through the command as well. */
$GLOBALS['test_options'] = array();
$db->ddl = array();
WP_CLI::$lines = array();
share_link_schema_assert( null === share_link_schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ), 'apply failed over a verified table' );
share_link_schema_assert( array() === $db->ddl && true === IARF_LMS_Share_Link_Schema::ready(), 'apply over a verified table ran DDL or left it unstamped' );
share_link_schema_assert( true === ( share_link_schema_report()['verified'] ?? null ), 'apply report did not verify' );

/* A wrong column shape is refused without DDL and without a stamp. */
$db->tables['wp_iarf_lms_share_links']['columns'] = array_values( array_filter(
	$db->tables['wp_iarf_lms_share_links']['columns'],
	static fn( $column ) => 'note' !== $column['Field']
) );
$GLOBALS['test_options'] = array();
$GLOBALS['test_option_writes'] = array();
$db->ddl = array();
$wrong_columns = IARF_LMS_Share_Link_Schema::install();
share_link_schema_assert( is_wp_error( $wrong_columns ), 'a table with a missing column was accepted' );
share_link_schema_assert( array() === $db->ddl && array() === $GLOBALS['test_option_writes'], 'a wrong-shaped table was altered or stamped' );
share_link_schema_assert( false === IARF_LMS_Share_Link_Schema::ready() && is_wp_error( IARF_LMS_Share_Link_Schema::verify() ), 'a wrong-shaped table reported ready or verified' );
share_link_schema_assert( is_string( share_link_schema_run( static fn() => $command->verify( array(), array() ) ) ), 'verify passed with a missing column' );
share_link_schema_assert( is_string( share_link_schema_run( static fn() => $command->apply( array(), array( 'yes' => true ) ) ) ) && array() === $db->ddl && false === IARF_LMS_Share_Link_Schema::ready(), 'apply changed or stamped a wrong-shaped table' );

/* A wrong key shape (non-unique selector) is refused as well. */
$db = new Share_Link_Schema_Test_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['test_db'] = $db;
$db->apply_ddl( IARF_LMS_Share_Link_Schema::table_sql() );
$db->ddl = array();
foreach ( $db->tables['wp_iarf_lms_share_links']['indexes'] as &$index_row ) {
	if ( 'selector' === $index_row['Key_name'] ) $index_row['Non_unique'] = 1;
}
unset( $index_row );
$GLOBALS['test_options'] = array();
$GLOBALS['test_option_writes'] = array();
share_link_schema_assert( is_wp_error( IARF_LMS_Share_Link_Schema::verify() ), 'a non-unique selector key verified' );
share_link_schema_assert( is_wp_error( IARF_LMS_Share_Link_Schema::install() ) && array() === $db->ddl && array() === $GLOBALS['test_option_writes'], 'a non-unique selector key was altered or stamped' );

echo "Share link schema test passed.\n";
