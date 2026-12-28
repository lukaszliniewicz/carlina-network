<?php
/** Audience schema install, verification, lock and failure backoff. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['audience_schema_options'] ) ? $GLOBALS['audience_schema_options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['audience_schema_option_writes'][] = $name;
	$GLOBALS['audience_schema_options'][ $name ] = $value;
	return true;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $name, $GLOBALS['audience_schema_options'] ) ) return false;
	$GLOBALS['audience_schema_options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	unset( $GLOBALS['audience_schema_options'][ $name ] );
	return true;
}

final class Audience_Schema_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $tables = array();
	public array $ddl = array();
	public int $column_reads = 0;

	public function get_charset_collate(): string { return 'DEFAULT CHARACTER SET utf8mb4'; }

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$index = 0;
		return (string) preg_replace_callback(
			'/%([isd])/i',
			static function ( $m ) use ( $args, &$index ) {
				$value = $args[ $index++ ] ?? '';
				if ( 'i' === strtolower( $m[1] ) ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
				if ( 'd' === strtolower( $m[1] ) ) return (string) (int) $value;
				return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
			},
			(string) $query
		);
	}

	public function get_var( $query ) {
		$this->last_error = '';
		if ( str_contains( (string) $query, 'SHOW TABLES LIKE' ) ) {
			preg_match( "/'([^']+)'/", (string) $query, $match );
			$table = $match[1] ?? '';
			return isset( $this->tables[ $table ] ) ? $table : null;
		}
		return null;
	}

	public function get_results( $query, $output = null ) {
		unset( $output );
		$this->last_error = '';
		if ( preg_match( '/SHOW COLUMNS FROM `([^`]+)`/', (string) $query, $match ) ) {
			$this->column_reads++;
			return $this->tables[ $match[1] ]['columns'] ?? array();
		}
		if ( preg_match( '/SHOW INDEX FROM `([^`]+)`/', (string) $query, $match ) ) {
			return $this->tables[ $match[1] ]['indexes'] ?? array();
		}
		return array();
	}

	public function apply_ddl( string $sql ): void {
		$this->ddl[] = $sql;
		if ( ! preg_match( '/CREATE TABLE (?:IF NOT EXISTS )?`?([A-Za-z0-9_]+)`?\s*\((.*)\)\s*ENGINE=InnoDB/si', $sql, $match ) ) return;
		$table = $match[1];
		$columns = array();
		$indexes = array();
		$add_index = static function ( string $name, int $non_unique, string $list ) use ( &$indexes ): void {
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
				$rest = ' ' . $column[3];
				$null = preg_match( '/\bNOT NULL\b/i', $rest ) ? 'NO' : 'YES';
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
function dbDelta( $sql ) {
	$GLOBALS['audience_schema_db']->apply_ddl( (string) $sql );
	return array();
}

function audience_schema_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['audience_schema_options'] = array();
$GLOBALS['audience_schema_option_writes'] = array();
$db = new Audience_Schema_Test_DB();
$GLOBALS['audience_schema_db'] = $db;
$GLOBALS['wpdb'] = $db;
$wpdb = $db;

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/audience/class-audience-schema.php';

audience_schema_assert( false === IARF_Audience_Schema::ready(), 'schema is not ready before its marker' );

/* First init installs the three tables and stamps the marker only after verification. */
IARF_Audience_Schema::maybe_install();
audience_schema_assert( true === IARF_Audience_Schema::ready(), 'first init did not stamp the verified schema' );
audience_schema_assert( 3 === count( $db->ddl ), 'first init did not create all three tables' );
audience_schema_assert( isset( $db->tables['wp_iarf_audience_daily'], $db->tables['wp_iarf_audience_monthly'], $db->tables['wp_iarf_audience_markers'] ), 'the three audience tables are missing' );
audience_schema_assert( true === IARF_Audience_Schema::verify(), 'the installed schema does not verify' );
audience_schema_assert( '1' === (string) $GLOBALS['audience_schema_options'][ IARF_Audience_Schema::OPTION ], 'the schema marker has the wrong value' );
audience_schema_assert( ! isset( $GLOBALS['audience_schema_options'][ IARF_Audience_Schema::LOCK_OPTION ] ), 'the install lock was not released' );
audience_schema_assert( ! isset( $GLOBALS['audience_schema_options'][ IARF_Audience_Schema::BACKOFF_OPTION ] ), 'a successful install left a backoff' );

/* A second init does no DDL at all. */
$db->ddl = array();
IARF_Audience_Schema::maybe_install();
audience_schema_assert( array() === $db->ddl, 'ready schema ran the installer again' );

/* The version is not written when a table's columns or keys do not verify. */
$GLOBALS['audience_schema_options'] = array();
$db->ddl = array();
$db->tables['wp_iarf_audience_markers']['columns'] = array_values( array_filter(
	$db->tables['wp_iarf_audience_markers']['columns'],
	static fn( array $column ): bool => 'marker' !== $column['Field']
) );
$failed = IARF_Audience_Schema::install();
audience_schema_assert( is_wp_error( $failed ), 'a table with a missing column was accepted' );
audience_schema_assert( false === IARF_Audience_Schema::ready(), 'the version was written for a broken schema' );
audience_schema_assert( ! isset( $GLOBALS['audience_schema_options'][ IARF_Audience_Schema::OPTION ] ), 'the version option exists after a failed verify' );
audience_schema_assert( array() === $db->ddl, 'a wrong-shaped existing table was altered or recreated' );

/* A failed init backs off rather than trying dbDelta on every request. */
$column_reads = $db->column_reads;
IARF_Audience_Schema::maybe_install();
audience_schema_assert( isset( $GLOBALS['audience_schema_options'][ IARF_Audience_Schema::BACKOFF_OPTION ] ), 'failed init did not set a backoff' );
audience_schema_assert( ! isset( $GLOBALS['audience_schema_options'][ IARF_Audience_Schema::OPTION ] ), 'failed init wrote the version' );
$reads_after_failure = $db->column_reads;
IARF_Audience_Schema::maybe_install();
audience_schema_assert( $reads_after_failure === $db->column_reads, 'backoff did not stop a second verification attempt' );
audience_schema_assert( $reads_after_failure > $column_reads, 'failed init did not attempt verification' );

/* A held lock stops concurrent installers; a stale lock is replaced. */
$GLOBALS['audience_schema_options'] = array(
	IARF_Audience_Schema::LOCK_OPTION => time(),
);
$db->tables = array();
$db->ddl = array();
IARF_Audience_Schema::maybe_install();
audience_schema_assert( array() === $db->ddl && false === IARF_Audience_Schema::ready(), 'a held install lock did not serialise the installer' );
$GLOBALS['audience_schema_options'][ IARF_Audience_Schema::LOCK_OPTION ] = time() - 3600;
IARF_Audience_Schema::maybe_install();
audience_schema_assert( 3 === count( $db->ddl ) && true === IARF_Audience_Schema::ready(), 'a stale install lock was not replaced' );

/* A wrong key shape also blocks the version. */
$GLOBALS['audience_schema_options'] = array();
$db->tables['wp_iarf_audience_daily']['indexes'] = array_values( array_filter(
	$db->tables['wp_iarf_audience_daily']['indexes'],
	static fn( array $index ): bool => 'date_course' !== $index['Key_name']
) );
$wrong_key = IARF_Audience_Schema::install();
audience_schema_assert( is_wp_error( $wrong_key ), 'a table with a missing key was accepted' );
audience_schema_assert( false === IARF_Audience_Schema::ready(), 'the version was written with a missing key' );

echo "Audience schema test passed.\n";
