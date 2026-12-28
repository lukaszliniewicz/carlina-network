<?php
function iarf_network_name(): string { return 'IARF Network'; }

// The orphan sweep over the real registry and removal, on SQLite. An object that loses its last reference is stamped;
// after thirty days the sweep removes it, but only once it is armed by the command. Until then it counts and logs.

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

$base = sys_get_temp_dir() . '/iarf-orphan-sweep-' . bin2hex( random_bytes( 6 ) );
mkdir( $base . '/storage', 0700, true );
mkdir( $base . '/www', 0755, true );
$_SERVER['DOCUMENT_ROOT'] = $base . '/www';
ini_set( 'error_log', $base . '/error.log' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}

	public function get_error_message(): string {
		return $this->message;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function add_action( ...$args ): void {}

function wp_next_scheduled( $hook ) {
	return true;
}

function wp_schedule_event( ...$args ): bool {
	return true;
}

function get_option( $name, $default = false ) {
	return $GLOBALS['sweep_test_options'][ $name ] ?? $default;
}

function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['sweep_test_options'][ $name ] = $value;
	return true;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

function sanitize_key( $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_file_name( $name ): string {
	return preg_replace( '/[^A-Za-z0-9._\-]/', '', (string) $name );
}

function sanitize_mime_type( $mime ): string {
	return preg_replace( '/[^a-z0-9\/.+\-]/', '', strtolower( (string) $mime ) );
}

function sanitize_textarea_field( $value ): string {
	return trim( (string) $value );
}

function wp_parse_args( $args, $defaults = [] ): array {
	return array_merge( $defaults, (array) $args );
}

function wp_cache_delete( ...$args ): bool {
	return true;
}

function wp_cache_get( ...$args ) {
	return false;
}

function wp_cache_set( ...$args ): bool {
	return true;
}

final class WP_CLI {
	public static function line( $message = '' ): void {
		echo $message . "\n";
	}

	public static function warning( $message ): void {
		echo 'WARNING: ' . $message . "\n";
	}

	public static function error( $message ): void {
		throw new RuntimeException( (string) $message );
	}

	public static function add_command( ...$args ): void {}
}

/**
 * The tables the registry reads and writes, on SQLite. The methods are the ones the registry calls.
 */
final class Sweep_Test_Wpdb {
	public string $prefix = 'wp_';
	public int $insert_id = 0;
	public string $last_error = '';
	private PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT, legacy_attachment_id INTEGER DEFAULT 0, owner_user_id INTEGER DEFAULT 0, kind TEXT DEFAULT \'\', original_name TEXT DEFAULT \'\', mime_type TEXT DEFAULT \'\', bytes INTEGER DEFAULT 0, checksum_sha256 TEXT DEFAULT \'\', storage_driver TEXT DEFAULT \'\', storage_key TEXT DEFAULT \'\', source_generation INTEGER DEFAULT 1, policy_generation INTEGER DEFAULT 1, metadata TEXT DEFAULT \'{}\', state TEXT DEFAULT \'ready\', created_at TEXT DEFAULT \'\', updated_at TEXT DEFAULT \'\')' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_media_variants (id INTEGER PRIMARY KEY AUTOINCREMENT, object_id INTEGER, profile TEXT, bytes INTEGER DEFAULT 0, storage_driver TEXT DEFAULT \'\', storage_key TEXT DEFAULT \'\', state TEXT DEFAULT \'ready\')' );
		$this->pdo->exec( 'CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY AUTOINCREMENT, object_id INTEGER, reference_type TEXT DEFAULT \'\', reference_id INTEGER DEFAULT 0, reference_sub_id INTEGER DEFAULT 0, role TEXT DEFAULT \'\', visibility TEXT DEFAULT \'\', owner_user_id INTEGER DEFAULT 0, group_id INTEGER DEFAULT 0, root_activity_id INTEGER DEFAULT 0, created_at TEXT DEFAULT \'\')' );
	}

	/** Inserts a row with the given columns and returns its id; used to lay out the fixtures. */
	public function seed( string $table, array $row ): int {
		$this->insert( $table, $row );
		return $this->insert_id;
	}

	public function prepare( string $query, ...$args ): string {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( &$index, $args ): string {
			$value = $args[ $index++ ] ?? null;
			return '%d' === $match[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
		}, $query );
	}

	public function get_var( string $sql ) {
		$row = $this->fetch( $sql, PDO::FETCH_NUM );
		return null === $row ? null : ( $row[0] ?? null );
	}

	public function get_row( string $sql, $output = 'ARRAY_A' ) {
		return $this->fetch( $sql, PDO::FETCH_ASSOC );
	}

	public function get_results( string $sql, $output = 'ARRAY_A' ) {
		try {
			$this->last_error = '';
			return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
	}

	public function query( string $sql ) {
		try {
			$this->last_error = '';
			return $this->pdo->exec( $sql );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	public function insert( string $table, array $data, $format = null ): int {
		$columns = array_keys( $data );
		$values = array_map( fn( $value ) => $this->quote_value( $value ), array_values( $data ) );
		$sql = 'INSERT INTO ' . $table . ' (' . implode( ', ', $columns ) . ') VALUES (' . implode( ', ', $values ) . ')';
		$this->query( $sql );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return 1;
	}

	public function update( string $table, array $data, array $where, $format = null, $where_format = null ) {
		$set = [];
		foreach ( $data as $column => $value ) {
			$set[] = $column . ' = ' . $this->quote_value( $value );
		}
		return $this->query( 'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ' WHERE ' . $this->where( $where ) );
	}

	public function delete( string $table, array $where, $where_format = null ) {
		return $this->query( 'DELETE FROM ' . $table . ' WHERE ' . $this->where( $where ) );
	}

	private function fetch( string $sql, int $mode ) {
		try {
			$this->last_error = '';
			$row = $this->pdo->query( $sql )->fetch( $mode );
			return false === $row ? null : $row;
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
	}

	private function where( array $where ): string {
		$parts = [];
		foreach ( $where as $column => $value ) {
			$parts[] = $column . ' = ' . $this->quote_value( $value );
		}
		return implode( ' AND ', $parts );
	}

	private function quote_value( $value ): string {
		return null === $value ? 'NULL' : $this->pdo->quote( is_array( $value ) ? json_encode( $value ) : (string) $value );
	}

	public function table_row( string $table, int $id ): ?array {
		return $this->fetch( "SELECT * FROM $table WHERE id = $id", PDO::FETCH_ASSOC ) ?: null;
	}
}

$GLOBALS['wpdb'] = new Sweep_Test_Wpdb();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-local-private-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-object-removal.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-orphan-sweep.php';

// The local driver keeps its files under a folder of this test's own.
$storage = new IARF_Local_Private_Storage_Driver( $base . '/storage' );
$drivers = new ReflectionProperty( IARF_Media_Storage_Manager::class, 'drivers' );
$drivers->setValue( null, [ 'local_private' => $storage ] );

$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$now = time();
$days = static fn( int $days ): int => $now - $days * 86400;
$wpdb = $GLOBALS['wpdb'];

/** An object with its stored file, in the registry's stored shape. */
$object = static function ( int $id, string $state, array $metadata, int $attachment = 0 ) use ( $wpdb, $base ): void {
	$key = 'objects/' . $id . '/original';
	@mkdir( $base . '/storage/objects/' . $id, 0700, true );
	file_put_contents( $base . '/storage/' . $key, str_repeat( 'x', 120 ) );
	chmod( $base . '/storage/' . $key, 0600 );
	$wpdb->insert( 'wp_iarf_media_objects', [
		'id'                   => $id,
		'uuid'                 => sprintf( '00000000-0000-4000-8000-%012d', $id ),
		'legacy_attachment_id' => $attachment,
		'bytes'                => 120,
		'storage_driver'       => 'local_private',
		'storage_key'          => $key,
		'state'                => $state,
		'metadata'             => json_encode( $metadata ),
	] );
};

$reference = static function ( int $id, int $object_id, string $type, int $owner ) use ( $wpdb ): void {
	$wpdb->insert( 'wp_iarf_media_references', [
		'id'             => $id,
		'object_id'      => $object_id,
		'reference_type' => $type,
		'reference_id'   => $owner,
	] );
};

$metadata_of = static function ( int $object_id ) use ( $wpdb ): array {
	$row = $wpdb->table_row( 'wp_iarf_media_objects', $object_id );
	$data = json_decode( (string) ( $row['metadata'] ?? '' ), true );
	return is_array( $data ) ? $data : [];
};

// 1. Losing the last reference stamps the object; losing one of two does not.
$object( 1, 'ready', [] );
$reference( 101, 1, 'lms_figure', 5 );
IARF_Media_Registry::delete_reference( 101 );
$check( abs( (int) ( $metadata_of( 1 )['unreferenced_at'] ?? 0 ) - $now ) < 5, 'an object that loses its last reference must record when' );

$object( 2, 'ready', [] );
$reference( 102, 2, 'course_image', 6 );
$reference( 103, 2, 'course_image', 7 );
IARF_Media_Registry::delete_reference( 102 );
$check( ! isset( $metadata_of( 2 )['unreferenced_at'] ), 'an object that keeps a reference must not be stamped' );

$object( 3, 'ready', [] );
$reference( 104, 3, 'course_image', 8 );
IARF_Media_Registry::delete_references_by_context( 'course_image', 8 );
$check( ! empty( $metadata_of( 3 )['unreferenced_at'] ), 'removing a context of references must stamp the objects it leaves unreferenced' );

// 2. The plan: only an object that lost its reference thirty days ago and has no attachment is eligible.
$object( 10, 'ready', [ 'unreferenced_at' => $days( 40 ) ] );               // eligible
$object( 11, 'ready', [ 'unreferenced_at' => $days( 5 ) ] );                // waiting
$object( 12, 'ready', [] );                                                 // no record
$object( 13, 'ready', [ 'unreferenced_at' => $days( 40 ) ], 777 );          // attached
$object( 14, 'ready', [ 'unreferenced_at' => $days( 40 ) ] );               // referenced again
$reference( 114, 14, 'lms_figure', 9 );
$object( 15, 'pending', [ 'unreferenced_at' => $days( 40 ) ] );             // still uploading
$plan = IARF_Media_Orphan_Sweep::plan( $now );
$check( is_array( $plan ), 'the plan must be readable' );
$check( is_array( $plan ) && [ 10 ] === $plan['eligible'], 'only the object unreferenced for thirty days may be eligible' );
// Objects 1 and 3 lost their references just now, so they wait with 11.
$check( is_array( $plan ) && 3 === $plan['waiting'] && 1 === $plan['no_record'] && 1 === $plan['attached'], 'the counts must separate waiting, no-record and attached objects' );
$check( is_array( $plan ) && $plan['eligible_bytes'] === 120, 'the eligible bytes must be the object\'s bytes' );

// 3. Not armed: the daily job counts and logs, and removes nothing.
IARF_Media_Orphan_Sweep::run_daily();
$check( null !== $wpdb->table_row( 'wp_iarf_media_objects', 10 ), 'an unarmed sweep must not remove an eligible object' );
$check( is_file( $base . '/storage/objects/10/original' ), 'an unarmed sweep must not remove its file' );
$report = $GLOBALS['sweep_test_options'][ IARF_Media_Orphan_Sweep::REPORT_OPTION ] ?? [];
$check( false === ( $report['armed'] ?? true ) && 1 === ( $report['plan']['eligible'] ?? 0 ), 'the unarmed run must store its counts and say it is not armed' );
$check( str_contains( (string) @file_get_contents( $base . '/error.log' ), 'counted only' ), 'the unarmed run must log its count' );

// 4. The command without --apply counts only.
IARF_Media_Orphan_Sweep::cli_sweep( [], [] );
$check( null !== $wpdb->table_row( 'wp_iarf_media_objects', 10 ) && empty( $GLOBALS['sweep_test_options'][ IARF_Media_Orphan_Sweep::ARMED_OPTION ] ), 'the command without --apply must count and must not arm the job' );

// 5. The command with --apply removes the eligible object, keeps the others, and arms the daily job.
IARF_Media_Orphan_Sweep::cli_sweep( [], [ 'apply' => true ] );
$check( null === $wpdb->table_row( 'wp_iarf_media_objects', 10 ), 'the command with --apply must remove the eligible object' );
$check( ! is_file( $base . '/storage/objects/10/original' ), 'the command with --apply must remove the eligible object\'s file' );
foreach ( [ 11, 12, 13, 14, 15 ] as $kept ) {
	$check( null !== $wpdb->table_row( 'wp_iarf_media_objects', $kept ), "object {$kept} must be kept by the sweep" );
}
$check( 1 === ( $GLOBALS['sweep_test_options'][ IARF_Media_Orphan_Sweep::ARMED_OPTION ] ?? 0 ), 'the command with --apply must arm the daily job' );

// 6. Armed: the daily job removes an object that becomes eligible later, and the removal re-checks its references.
$object( 16, 'orphaned', [ 'unreferenced_at' => $days( 31 ) ] );
$object( 17, 'ready', [ 'unreferenced_at' => $days( 31 ) ] );
$reference( 117, 17, 'lms_figure', 10 );
IARF_Media_Orphan_Sweep::run_daily();
$check( null === $wpdb->table_row( 'wp_iarf_media_objects', 16 ), 'an armed daily job must remove an eligible object' );
$check( null !== $wpdb->table_row( 'wp_iarf_media_objects', 17 ), 'an armed daily job must keep an object that has a reference' );
$kept = IARF_Media_Orphan_Sweep::remove( [ 17 ] );
$check( 1 === $kept['kept'] && 0 === $kept['removed'], 'a referenced object given to the removal must be kept, even when it was planned' );

// Clean up the fixtures this test wrote.
copy_sweep_test_remove_tree( $base );

/** Removes the temporary folder this test made, and nothing outside it. */
function copy_sweep_test_remove_tree( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}
	rmdir( $dir );
}

if ( $failures ) {
	fwrite( STDERR, "Media orphan sweep test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Media orphan sweep test passed ({$checks} checks).\n";
