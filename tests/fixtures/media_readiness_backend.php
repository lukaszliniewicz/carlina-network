<?php

declare(strict_types=1);

// Shared by the tests of picture readiness. The plugin's own registry, job dispatcher and media services run over
// in-memory SQLite tables. What a readiness check can cost is counted here: database reads and writes, copies taken
// from the private store, bytes read through counted://, files looked for there, and questions to the job queue.

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MB_IN_BYTES', 1048576 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'WP_CONTENT_DIR', __DIR__ . '/wp-content' );
define( 'IARF_NETWORK_MEDIA_WORK_DIR', readiness_dir() . '/work' );

const READINESS_VIEWER = 22;
const READINESS_OWNER = 7;

$GLOBALS['readiness_meta'] = [];
$GLOBALS['readiness_jobs'] = [];
$GLOBALS['readiness_failures'] = [];
$GLOBALS['readiness_checks'] = 0;
readiness_reset_counts();

/** This run's own folder. It is removed when the test ends. */
function readiness_dir( string $child = '' ): string {
	static $dir = null;
	if ( null === $dir ) {
		$dir = sys_get_temp_dir() . '/iarf-readiness-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
		mkdir( $dir, 0700, true );
		register_shutdown_function( static fn() => readiness_remove( $dir ) );
	}
	$path = $dir . ( '' === $child ? '' : '/' . $child );
	if ( ! is_dir( $path ) ) {
		mkdir( $path, 0700, true );
	}
	return $path;
}

function readiness_remove( string $path ): void {
	if ( is_dir( $path ) ) {
		foreach ( array_diff( scandir( $path ) ?: [], [ '.', '..' ] ) as $entry ) {
			readiness_remove( $path . '/' . $entry );
		}
		rmdir( $path );
	} elseif ( is_file( $path ) ) {
		unlink( $path );
	}
}

function readiness_reset_counts(): void {
	$GLOBALS['readiness_counts'] = array_fill_keys( [ 'db_reads', 'db_writes', 'store_copies', 'store_writes', 'bytes_read', 'files_looked_for', 'option_reads', 'job_lookups', 'jobs_scheduled' ], 0 );
}

/** What $call costs. */
function readiness_cost( callable $call ): array {
	readiness_reset_counts();
	$call();
	return $GLOBALS['readiness_counts'];
}

function readiness_check( bool $condition, string $message ): void {
	$GLOBALS['readiness_checks']++;
	if ( ! $condition ) {
		$GLOBALS['readiness_failures'][] = $message;
	}
}

function readiness_finish( string $name, array $lines ): never {
	foreach ( $lines as $line ) {
		echo $line . "\n";
	}
	if ( $GLOBALS['readiness_failures'] ) {
		fwrite( STDERR, $name . " failed:\n- " . implode( "\n- ", $GLOBALS['readiness_failures'] ) . "\n" );
		exit( 1 );
	}
	echo $name . ': ' . $GLOBALS['readiness_checks'] . " checks passed.\n";
	exit( 0 );
}

/** Runs the job that waits longest. It counts as present while it runs, as it does in Action Scheduler. */
function readiness_run_job(): void {
	[ $hook, $args ] = $GLOBALS['readiness_jobs'][0];
	if ( IARF_Media_Job_Dispatcher::MEETING_ARTIFACT_HOOK === $hook ) {
		IARF_Media_Job_Dispatcher::process_meeting_artifact( ...$args );
	} else {
		IARF_Media_Job_Dispatcher::process_media_derivative( ...$args );
	}
	array_shift( $GLOBALS['readiness_jobs'] );
}

/** counted://name is the file of that name in this run's folder; reading it and looking for it are counted. */
final class Readiness_Counted_Stream {
	public $context;
	private $handle;

	private static function path( string $url ): string {
		return readiness_dir() . '/' . substr( $url, strlen( 'counted://' ) );
	}

	public function stream_open( string $url, string $mode ): bool {
		$this->handle = fopen( self::path( $url ), $mode );
		return false !== $this->handle;
	}

	public function stream_read( int $count ): string {
		$bytes = (string) fread( $this->handle, $count );
		$GLOBALS['readiness_counts']['bytes_read'] += strlen( $bytes );
		return $bytes;
	}

	public function stream_eof(): bool {
		return feof( $this->handle );
	}

	public function stream_seek( int $offset, int $whence ): bool {
		return 0 === fseek( $this->handle, $offset, $whence );
	}

	public function stream_tell(): int {
		return (int) ftell( $this->handle );
	}

	public function stream_stat(): array|false {
		return fstat( $this->handle );
	}

	public function stream_close(): void {
		fclose( $this->handle );
	}

	public function url_stat( string $url, int $flags ): array|false {
		$GLOBALS['readiness_counts']['files_looked_for']++;
		$path = self::path( $url );
		clearstatcache( true, $path );
		return file_exists( $path ) ? stat( $path ) : false;
	}

	public function unlink( string $url ): bool {
		return unlink( self::path( $url ) );
	}
}
stream_wrapper_register( 'counted', Readiness_Counted_Stream::class );

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public mixed $data = [] ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_REST_Request implements ArrayAccess {
	public function __construct( private array $params ) {}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}

	public function get_method(): string {
		return 'GET';
	}

	public function get_header( $key ) {
		return null;
	}

	public function offsetExists( mixed $offset ): bool {
		return isset( $this->params[ $offset ] );
	}

	public function offsetGet( mixed $offset ): mixed {
		return $this->params[ $offset ] ?? null;
	}

	public function offsetSet( mixed $offset, mixed $value ): void {
		$this->params[ $offset ] = $value;
	}

	public function offsetUnset( mixed $offset ): void {
		unset( $this->params[ $offset ] );
	}
}

/** Thrown where a route starts to send a file, in place of the bytes and exit. */
final class Readiness_Delivered extends RuntimeException {}

/** wpdb over SQLite. The plugin's SQL runs, and rows come back as text, as they do from MySQL. */
final class Readiness_Database {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	private PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true ] );
		$this->pdo->exec( "CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '', uuid TEXT NOT NULL UNIQUE, legacy_attachment_id INTEGER DEFAULT 0, owner_user_id INTEGER DEFAULT 0, kind TEXT NOT NULL, original_name TEXT, mime_type TEXT DEFAULT '', bytes INTEGER DEFAULT 0, checksum_sha256 TEXT DEFAULT '', storage_driver TEXT DEFAULT '', storage_key TEXT DEFAULT '', encryption_key_id TEXT DEFAULT '', state TEXT DEFAULT 'pending', source_generation INTEGER DEFAULT 1, policy_generation INTEGER DEFAULT 1, metadata TEXT)" );
		$this->pdo->exec( "CREATE TABLE wp_iarf_media_variants (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '', object_id INTEGER NOT NULL, profile TEXT NOT NULL, source_generation INTEGER DEFAULT 1, mime_type TEXT DEFAULT '', width INTEGER DEFAULT 0, height INTEGER DEFAULT 0, bytes INTEGER DEFAULT 0, checksum_sha256 TEXT DEFAULT '', storage_driver TEXT DEFAULT '', storage_key TEXT DEFAULT '', encryption_key_id TEXT DEFAULT '', state TEXT DEFAULT 'pending', error TEXT, UNIQUE (object_id, profile))" );
		$this->pdo->exec( "CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '', object_id INTEGER NOT NULL, reference_type TEXT NOT NULL, reference_id INTEGER DEFAULT 0, reference_sub_id INTEGER DEFAULT 0, role TEXT DEFAULT 'attachment', visibility TEXT DEFAULT 'user_private', owner_user_id INTEGER DEFAULT 0, group_id INTEGER DEFAULT 0)" );
	}

	public function exec( string $sql ): void {
		$this->pdo->exec( $sql );
	}

	public function prepare( string $query, ...$args ): string {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		$index = 0;
		return (string) preg_replace_callback( '/%[dsi]/', function ( array $match ) use ( &$index, $args ): string {
			$value = $args[ $index++ ] ?? '';
			return match ( $match[0] ) {
				'%d' => (string) (int) $value,
				'%i' => (string) $value,
				default => $this->pdo->quote( (string) $value ),
			};
		}, $query );
	}

	public function get_var( string $query ) {
		$row = $this->read( $query )[0] ?? null;
		return null === $row ? null : reset( $row );
	}

	public function get_row( string $query, string $output = 'OBJECT' ) {
		return $this->get_results( $query, $output )[0] ?? null;
	}

	public function get_results( string $query, string $output = 'OBJECT' ): array {
		$rows = $this->read( $query );
		return ARRAY_A === $output ? $rows : array_map( static fn( array $row ): object => (object) $row, $rows );
	}

	public function query( string $query ): int|false {
		$GLOBALS['readiness_counts']['db_writes']++;
		$statement = $this->run( $query );
		return $statement ? $statement->rowCount() : false;
	}

	public function insert( string $table, array $data ): int|false {
		$done = $this->query( sprintf( 'INSERT INTO %s (%s) VALUES (%s)', $table, implode( ', ', array_keys( $data ) ), implode( ', ', array_map( [ $this, 'value' ], $data ) ) ) );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $done;
	}

	public function update( string $table, array $data, array $where ): int|false {
		return $this->query( sprintf( 'UPDATE %s SET %s WHERE %s', $table, $this->pairs( $data, ', ' ), $this->pairs( $where, ' AND ' ) ) );
	}

	public function delete( string $table, array $where ): int|false {
		return $this->query( sprintf( 'DELETE FROM %s WHERE %s', $table, $this->pairs( $where, ' AND ' ) ) );
	}

	private function pairs( array $values, string $glue ): string {
		return implode( $glue, array_map( fn( $column, $value ): string => $column . ' = ' . $this->value( $value ), array_keys( $values ), $values ) );
	}

	private function value( $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		return is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value );
	}

	private function read( string $sql ): array {
		$GLOBALS['readiness_counts']['db_reads']++;
		$statement = $this->run( $sql );
		return $statement ? $statement->fetchAll( PDO::FETCH_ASSOC ) : [];
	}

	private function run( string $sql ): ?PDOStatement {
		$this->last_error = '';
		try {
			return $this->pdo->query( $sql ) ?: null;
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
	}
}
$GLOBALS['wpdb'] = new Readiness_Database();

$readiness_services = dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $readiness_services . 'class-media-storage-driver.php';

/** The private store. Like the encrypted driver, it hands out a new copy at every read. */
final class Readiness_Store implements IARF_Media_Storage_Driver {
	/** Called at every write, so that a test can look at the picture while its job is still storing. */
	public ?Closure $on_put = null;

	public function id() {
		return 'encrypted_local';
	}

	public function is_available() {
		return true;
	}

	public function put( $storage_key, $source_path ) {
		$GLOBALS['readiness_counts']['store_writes']++;
		if ( $this->on_put ) {
			( $this->on_put )();
		}
		copy( $source_path, $this->file( $storage_key ) );
		return [
			'driver'            => $this->id(),
			'storage_key'       => (string) $storage_key,
			'bytes'             => (int) filesize( $this->file( $storage_key ) ),
			'checksum_sha256'   => (string) hash_file( 'sha256', $this->file( $storage_key ) ),
			'encryption_key_id' => 'key-1',
		];
	}

	public function stat( $storage_key ) {
		return $this->exists( $storage_key )
			? [ 'bytes' => (int) filesize( $this->file( $storage_key ) ), 'modified' => 1 ]
			: new WP_Error( 'media_storage_not_found', 'The stored object was not found.' );
	}

	public function read_range( $storage_key, $offset, $length, callable $sink ) {
		return new WP_Error( 'unsupported', 'The tests stop before a range is read.' );
	}

	public function materialize( $storage_key ) {
		if ( ! $this->exists( $storage_key ) ) {
			return new WP_Error( 'media_storage_not_found', 'The stored object was not found.' );
		}
		$GLOBALS['readiness_counts']['store_copies']++;
		$copy = bin2hex( random_bytes( 8 ) ) . '.jpg';
		copy( $this->file( $storage_key ), readiness_dir( 'copies' ) . '/' . $copy );
		return [ 'path' => 'counted://copies/' . $copy, 'cleanup' => true ];
	}

	public function delete( $storage_key ) {
		return ! $this->exists( $storage_key ) || unlink( $this->file( $storage_key ) );
	}

	public function exists( $storage_key ) {
		return is_file( $this->file( $storage_key ) );
	}

	public function file( $storage_key ): string {
		return readiness_dir( 'store' ) . '/' . str_replace( '/', '_', (string) $storage_key );
	}
}

/** The image editor of WordPress, as far as the small versions need it. */
final class Readiness_Editor {
	private GdImage $image;

	public function __construct( string $bytes ) {
		$this->image = imagecreatefromstring( $bytes );
	}

	public function resize( $width, $height, $crop = false ): bool {
		$this->image = imagescale( $this->image, max( 1, (int) $width ), max( 1, (int) $height ) );
		return true;
	}

	public function save( $destination, $mime ): array {
		'image/webp' === $mime ? imagewebp( $this->image, $destination ) : imagejpeg( $this->image, $destination );
		return [ 'path' => $destination, 'mime-type' => $mime ];
	}
}

function wp_get_image_editor( $path ) {
	return new Readiness_Editor( (string) file_get_contents( $path ) );
}

/** A small photo, as a file's bytes. */
function readiness_photo( int $red ): string {
	$image = imagecreatetruecolor( 48, 32 );
	imagefilledrectangle( $image, 0, 0, 47, 31, imagecolorallocate( $image, $red, 60, 60 ) );
	ob_start();
	imagejpeg( $image, null, 90 );
	return (string) ob_get_clean();
}

function as_has_scheduled_action( $hook, $args = null, $group = '' ): bool {
	$GLOBALS['readiness_counts']['job_lookups']++;
	return in_array( [ $hook, $args ], $GLOBALS['readiness_jobs'], true );
}

function as_schedule_single_action( $timestamp, $hook, $args = [], $group = '', $unique = false ): int {
	$GLOBALS['readiness_counts']['jobs_scheduled']++;
	$GLOBALS['readiness_jobs'][] = [ $hook, $args ];
	return count( $GLOBALS['readiness_jobs'] );
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function add_action( ...$args ): bool {
	return true;
}

function add_filter( ...$args ): bool {
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	return $value;
}

function get_option( $name, $default = false ) {
	$GLOBALS['readiness_counts']['option_reads']++;
	return $default;
}

function absint( $value ): int {
	return abs( (int) $value );
}

function wp_parse_args( $args, $defaults = [] ): array {
	return array_merge( (array) $defaults, (array) $args );
}

function wp_json_encode( $value ): string {
	return (string) json_encode( $value );
}

function wp_generate_uuid4(): string {
	return sprintf( '%s-%s-4%s-8%s-%s', bin2hex( random_bytes( 4 ) ), bin2hex( random_bytes( 2 ) ), substr( bin2hex( random_bytes( 2 ) ), 1 ), substr( bin2hex( random_bytes( 2 ) ), 1 ), bin2hex( random_bytes( 6 ) ) );
}

function sanitize_key( $value ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function sanitize_textarea_field( $value ): string {
	return trim( (string) $value );
}

function sanitize_mime_type( $value ): string {
	return (string) $value;
}

function sanitize_file_name( $value ): string {
	return basename( (string) $value );
}

function wp_basename( $path ): string {
	return basename( (string) $path );
}

function wp_normalize_path( $path ): string {
	return str_replace( '\\', '/', (string) $path );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

function wp_mkdir_p( $directory ): bool {
	return is_dir( $directory ) || mkdir( $directory, 0700, true );
}

function wp_delete_file( $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
}

function current_time( $type ): string {
	return gmdate( 'Y-m-d H:i:s' );
}

function rest_url( $path ): string {
	return 'https://example.test/wp-json/' . $path;
}

function esc_url_raw( $url ): string {
	return (string) $url;
}

function add_query_arg( $args, $value, $url = null ): string {
	if ( ! is_array( $args ) ) {
		$args = [ $args => $value ];
		$value = $url;
	}
	return $value . ( str_contains( (string) $value, '?' ) ? '&' : '?' ) . http_build_query( $args );
}

function wp_salt( $scheme = 'auth' ): string {
	return 'test-session-secret';
}

function wp_create_nonce( $action ): string {
	return 'nonce';
}

function get_current_user_id(): int {
	return READINESS_VIEWER;
}

function user_can( $user_id, $capability ): bool {
	return false;
}

function iarf_user_is_approved( $user_id ): bool {
	return true;
}

function nocache_headers(): void {
	throw new Readiness_Delivered( 'file' );
}

function status_header( $status ): void {
	throw new Readiness_Delivered( 'asset' );
}

require_once $readiness_services . 'class-media-storage-manager.php';
require_once $readiness_services . 'class-media-registry.php';
require_once $readiness_services . 'class-media-access-policy.php';
require_once $readiness_services . 'class-media-url-signer.php';
require_once $readiness_services . 'class-media-delivery-service.php';
require_once $readiness_services . 'class-media-image-normaliser.php';
require_once $readiness_services . 'class-media-picture-copy.php';
require_once $readiness_services . 'class-network-media-image-helper.php';
require_once $readiness_services . 'class-network-media-svg-helper.php';
require_once $readiness_services . 'class-media-job-dispatcher.php';

$GLOBALS['readiness_store'] = new Readiness_Store();
( new ReflectionProperty( IARF_Media_Storage_Manager::class, 'drivers' ) )->setValue( null, [ 'encrypted_local' => $GLOBALS['readiness_store'] ] );
