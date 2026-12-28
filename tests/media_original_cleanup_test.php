<?php

declare(strict_types=1);

// Stored originals: the picture copy that every store uses, the cleanup that takes metadata out of
// originals stored before that step, and the attachment bridge. The real classes run over an in-memory
// SQLite database; the storage driver keeps its files in a temporary folder.

define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', dirname( __DIR__ ) . '/wp-content' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_ACTIVITY_UPLOAD_PENDING_META', '_iarf_activity_upload_pending' );

$strip_work = sys_get_temp_dir() . '/iarf-strip-' . getmypid();
define( 'IARF_NETWORK_MEDIA_WORK_DIR', $strip_work . '/work' );

$GLOBALS['strip_failures'] = [];
$GLOBALS['strip_checks'] = 0;
$GLOBALS['strip_meta'] = [];
$GLOBALS['strip_attached'] = [];

function strip_assert( bool $condition, string $message ): void {
	$GLOBALS['strip_checks']++;
	if ( ! $condition ) {
		$GLOBALS['strip_failures'][] = $message;
	}
}

function strip_remove_tree( string $path ): void {
	if ( is_dir( $path ) ) {
		foreach ( scandir( $path ) ?: [] as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				strip_remove_tree( $path . '/' . $entry );
			}
		}
		rmdir( $path );
	} elseif ( is_file( $path ) ) {
		unlink( $path );
	}
}

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function wp_normalize_path( $path ): string {
	return str_replace( '\\', '/', (string) $path );
}

function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function absint( $value ): int {
	return abs( (int) $value );
}

function sanitize_key( $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function sanitize_mime_type( $type ): string {
	return trim( (string) $type );
}

function sanitize_file_name( $name ): string {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $name ) );
}

function sanitize_textarea_field( $text ): string {
	return trim( strip_tags( (string) $text ) );
}

function wp_json_encode( $value ): string {
	return (string) json_encode( $value );
}

function wp_mkdir_p( $directory ): bool {
	return is_dir( $directory ) || mkdir( $directory, 0700, true );
}

function wp_delete_file( $file ): bool {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
	return true;
}

function apply_filters( string $hook, $value, ...$args ) {
	return $value;
}

function current_time( $type = 'mysql', $gmt = 0 ): string {
	return gmdate( 'Y-m-d H:i:s' );
}

function wp_generate_uuid4(): string {
	return sprintf( '%08x-%04x-4%03x-8%03x-%012x', random_int( 0, 0xffffffff ), random_int( 0, 0xffff ), random_int( 0, 0xfff ), random_int( 0, 0xfff ), random_int( 0, 0xffffffffffff ) );
}

function wp_parse_args( $args, $defaults = [] ): array {
	return array_merge( (array) $defaults, (array) $args );
}

function get_option( $name, $default = false ) {
	return $default;
}

function get_post_type( $id ) {
	return 'attachment';
}

function get_post_meta( $id, $key = '', $single = false ) {
	return $GLOBALS['strip_meta'][ (int) $id ][ $key ] ?? '';
}

function get_post_field( $field, $id ) {
	return 7;
}

function get_post_mime_type( $id ) {
	return 'image/jpeg';
}

function get_the_title( $id ) {
	return 'Photo';
}

function get_attached_file( $id ) {
	return $GLOBALS['strip_attached'][ (int) $id ] ?? false;
}

function wp_attachment_is_image( $id ): bool {
	return true;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-picture-copy.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-original-cleanup.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php';

final class Strip_Database {
	public string $prefix = 'wp_';
	public string $last_error = '';

	public function __construct( private PDO $pdo ) {}

	public function prepare( string $query, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( &$index, $args ): string {
			$value = $args[ $index++ ] ?? '';
			return 'd' === $match[0][1] ? (string) (int) $value : $this->pdo->quote( (string) $value );
		}, $query );
	}

	public function get_var( string $query ) {
		$statement = $this->run( $query );
		$value = $statement ? $statement->fetchColumn( 0 ) : false;
		return false === $value ? null : $value;
	}

	public function get_row( string $query, string $output = 'OBJECT' ) {
		$statement = $this->run( $query );
		$row = $statement ? $statement->fetch( PDO::FETCH_ASSOC ) : false;
		return false === $row ? null : $row;
	}

	public function get_results( string $query, string $output = 'OBJECT' ): array {
		$statement = $this->run( $query );
		return $statement ? $statement->fetchAll( PDO::FETCH_ASSOC ) : [];
	}

	public function query( string $query ) {
		$statement = $this->run( $query );
		return $statement ? $statement->rowCount() : false;
	}

	public function delete( string $table, array $where ) {
		return $this->query( sprintf( 'DELETE FROM %s WHERE %s', $table, $this->conditions( $where ) ) );
	}

	public function update( string $table, array $data, array $where ) {
		$assignments = [];
		foreach ( $data as $column => $value ) {
			$assignments[] = $column . ' = ' . $this->value( $value );
		}
		return $this->query( sprintf( 'UPDATE %s SET %s WHERE %s', $table, implode( ', ', $assignments ), $this->conditions( $where ) ) );
	}

	private function conditions( array $where ): string {
		$parts = [];
		foreach ( $where as $column => $value ) {
			$parts[] = $column . ' = ' . $this->value( $value );
		}
		return implode( ' AND ', $parts );
	}

	private function run( string $sql ): ?PDOStatement {
		$this->last_error = '';
		try {
			$statement = $this->pdo->query( $sql );
			return $statement ?: null;
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return null;
		}
	}

	private function value( $value ): string {
		return is_int( $value ) ? (string) $value : $this->pdo->quote( (string) $value );
	}

	public int $insert_id = 0;

	public function insert( string $table, array $data ) {
		$columns = implode( ', ', array_keys( $data ) );
		$values = implode( ', ', array_map( fn( $value ) => $this->value( $value ), array_values( $data ) ) );
		$result = $this->query( sprintf( 'INSERT INTO %s (%s) VALUES (%s)', $table, $columns, $values ) );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $result;
	}
}

/** Keeps stored files in a folder and can refuse writes, as a full disk would. */
final class Strip_Driver implements IARF_Media_Storage_Driver {
	public bool $refuse_puts = false;

	public function __construct( private string $root ) {}

	public function id() {
		return 'local_private';
	}

	public function is_available() {
		return true;
	}

	public function put( $storage_key, $source_path ) {
		if ( $this->refuse_puts ) {
			return new WP_Error( 'disk_full', 'The fake driver refuses writes.' );
		}
		$target = $this->path_for( $storage_key );
		wp_mkdir_p( dirname( $target ) );
		copy( $source_path, $target );
		return [
			'driver'            => 'local_private',
			'storage_key'       => $storage_key,
			'checksum_sha256'   => (string) hash_file( 'sha256', $target ),
			'bytes'             => (int) filesize( $target ),
			'encryption_key_id' => '',
		];
	}

	public function stat( $storage_key ) {
		return is_file( $this->path_for( $storage_key ) ) ? [ 'bytes' => (int) filesize( $this->path_for( $storage_key ) ) ] : false;
	}

	public function read_range( $storage_key, $offset, $length, callable $sink ) {
		return false;
	}

	public function materialize( $storage_key ) {
		$path = $this->path_for( $storage_key );
		return is_file( $path ) ? [ 'path' => $path, 'cleanup' => false ] : new WP_Error( 'media_storage_not_found', 'The stored object was not found.' );
	}

	public function delete( $storage_key ) {
		$path = $this->path_for( $storage_key );
		return ! is_file( $path ) || unlink( $path );
	}

	public function exists( $storage_key ) {
		return is_file( $this->path_for( $storage_key ) );
	}

	public function path_for( $storage_key ): string {
		return $this->root . '/' . str_replace( '..', '', (string) $storage_key );
	}
}

/** A phone photo, 40 by 20 as stored and held upright by orientation 6, with a GPS position block. */
function strip_phone_photo(): string {
	$picture = imagecreatetruecolor( 40, 20 );
	imagefilledrectangle( $picture, 0, 0, 19, 19, imagecolorallocate( $picture, 230, 20, 20 ) );
	imagefilledrectangle( $picture, 20, 0, 39, 19, imagecolorallocate( $picture, 20, 30, 230 ) );
	ob_start();
	imagejpeg( $picture, null, 90 );
	$jpeg = (string) ob_get_clean();
	$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 2 )
		. pack( 'vvVv', 0x0112, 3, 1, 6 ) . "\0\0"
		. pack( 'vvVV', 0x8825, 4, 1, 8 + 2 + 24 + 4 )
		. pack( 'V', 0 )
		. pack( 'v', 1 ) . pack( 'vvV', 0x0001, 2, 2 ) . "N\0\0\0" . pack( 'V', 0 );
	$exif = "\xFF\xE1" . pack( 'n', 2 + 6 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
	$jfif_end = 2 + 2 + unpack( 'n', substr( $jpeg, 4, 2 ) )[1];
	return substr( $jpeg, 0, $jfif_end ) . $exif . substr( $jpeg, $jfif_end );
}

mkdir( $strip_work, 0700, true );
mkdir( IARF_Media_Storage_Manager::work_dir( 'picture-copies' ), 0700, true );
$root = $strip_work . '/store';
mkdir( $root, 0700, true );

$dirty_path = $strip_work . '/phone.jpg';
file_put_contents( $dirty_path, strip_phone_photo() );
$dirty = (string) file_get_contents( $dirty_path );
strip_assert( str_contains( $dirty, "Exif\0\0" ), 'The test photo does not carry its position block.' );

$clean_path = $strip_work . '/expected.jpg';
strip_assert( is_array( IARF_Media_Image_Normaliser::normalise( $dirty_path, $clean_path ) ), 'The expected copy could not be made.' );
$clean = (string) file_get_contents( $clean_path );
$clean_checksum = (string) hash_file( 'sha256', $clean_path );

// 1. The picture copy is upright and without the position block; a document is used as it is.
$copy = IARF_Media_Picture_Copy::prepare( $dirty_path );
strip_assert( ! is_wp_error( $copy ), 'A phone photo could not be prepared for storage.' );
if ( ! is_wp_error( $copy ) ) {
	$copy_path = $copy->path();
	strip_assert( $copy_path !== $dirty_path && is_file( $copy_path ), 'The picture copy is not a separate file.' );
	strip_assert( ! str_contains( (string) file_get_contents( $copy_path ), "Exif\0\0" ), 'The picture copy kept its position block.' );
	$size = getimagesize( $copy_path );
	strip_assert( is_array( $size ) && 20 === $size[0] && 40 === $size[1], 'The picture copy is not upright.' );
	// Preparing the same picture again gives the same bytes, so the bridge's checksum comparison holds across syncs.
	$again = IARF_Media_Picture_Copy::prepare( $dirty_path );
	strip_assert( ! is_wp_error( $again ) && hash_file( 'sha256', $again->path() ) === hash_file( 'sha256', $copy_path ), 'Preparing the same picture twice gave different bytes.' );
	unset( $again );
	unset( $copy );
	strip_assert( ! is_file( $copy_path ), 'The picture copy was left behind.' );
}
$pdf_path = $strip_work . '/note.pdf';
file_put_contents( $pdf_path, "%PDF-1.4\nnot a picture\n" );
$same = IARF_Media_Picture_Copy::prepare( $pdf_path );
strip_assert( ! is_wp_error( $same ) && $same->path() === $pdf_path, 'A document was given a copy.' );
unset( $same );
strip_assert( is_file( $pdf_path ), 'A document was removed.' );

// 2. The bridge stores the picture without its position block, with the checksum of what it stored.
$pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY, created_at TEXT, updated_at TEXT, uuid TEXT NOT NULL DEFAULT \'\', legacy_attachment_id INTEGER NOT NULL DEFAULT 0, owner_user_id INTEGER NOT NULL DEFAULT 0, kind TEXT NOT NULL DEFAULT \'\', original_name TEXT NOT NULL DEFAULT \'\', mime_type TEXT NOT NULL DEFAULT \'\', bytes INTEGER NOT NULL DEFAULT 0, checksum_sha256 TEXT NOT NULL DEFAULT \'\', storage_driver TEXT NOT NULL DEFAULT \'\', storage_key TEXT NOT NULL DEFAULT \'\', encryption_key_id TEXT NOT NULL DEFAULT \'\', state TEXT NOT NULL DEFAULT \'ready\', source_generation INTEGER NOT NULL DEFAULT 1, policy_generation INTEGER NOT NULL DEFAULT 1, metadata TEXT NOT NULL DEFAULT \'{}\')' );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_variants (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT, object_id INTEGER NOT NULL, profile TEXT NOT NULL, source_generation INTEGER NOT NULL DEFAULT 1, mime_type TEXT NOT NULL DEFAULT \'\', width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, bytes INTEGER NOT NULL DEFAULT 0, checksum_sha256 TEXT NOT NULL DEFAULT \'\', storage_driver TEXT NOT NULL DEFAULT \'\', storage_key TEXT NOT NULL DEFAULT \'\', encryption_key_id TEXT NOT NULL DEFAULT \'\', state TEXT NOT NULL DEFAULT \'ready\', error TEXT NOT NULL DEFAULT \'\')' );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT, object_id INTEGER NOT NULL, reference_type TEXT NOT NULL, reference_id INTEGER NOT NULL DEFAULT 0, reference_sub_id INTEGER NOT NULL DEFAULT 0, role TEXT NOT NULL DEFAULT \'\', visibility TEXT NOT NULL DEFAULT \'user_private\', owner_user_id INTEGER NOT NULL DEFAULT 0, group_id INTEGER NOT NULL DEFAULT 0)' );
$GLOBALS['strip_pdo'] = $pdo;
$GLOBALS['wpdb'] = new Strip_Database( $pdo );
$driver = new Strip_Driver( $root );
( new ReflectionProperty( IARF_Media_Storage_Manager::class, 'drivers' ) )->setValue( null, [ 'local_private' => $driver ] );

$GLOBALS['strip_attached'][501] = $dirty_path;
$GLOBALS['strip_meta'][501]['_iarf_app_media'] = 1;
$bridged = IARF_Media_Attachment_Bridge::register_attachment( 501 );
strip_assert( is_array( $bridged ), 'The bridge refused a phone photo: ' . ( is_wp_error( $bridged ) ? $bridged->get_error_message() : '' ) );
$row = IARF_Media_Registry::get_object_by_attachment_id( 501 );
strip_assert( is_array( $row ) && hash_equals( $clean_checksum, (string) ( $row['checksum_sha256'] ?? '' ) ), 'The bridge recorded the checksum of the photo with its position block.' );
if ( is_array( $row ) ) {
	$stored = $driver->path_for( (string) $row['storage_key'] );
	strip_assert( is_file( $stored ) && ! str_contains( (string) file_get_contents( $stored ), "Exif\0\0" ), 'The bridge stored the photo with its position block.' );
}
strip_assert( is_file( $dirty_path ), 'The bridge removed the attachment source.' );

// 3. The cleanup counts without writing, then strips and verifies the new original before removing the old one.
$store_object = static function ( int $id, string $source, string $checksum ) use ( $driver, $pdo ): void {
	$key = 'objects/' . $id . '/original';
	$driver->put( $key, $source );
	$pdo->exec( sprintf(
		"INSERT INTO wp_iarf_media_objects (id, uuid, legacy_attachment_id, owner_user_id, kind, original_name, mime_type, bytes, checksum_sha256, storage_driver, storage_key, state, source_generation) VALUES (%d, %s, 0, 7, 'user_private', 'phone.jpg', 'image/jpeg', %d, %s, 'local_private', %s, 'ready', 1)",
		$id,
		$pdo->quote( sprintf( '00000000-0000-4000-8000-%012d', $id ) ),
		(int) filesize( $source ),
		$pdo->quote( $checksum ),
		$pdo->quote( $key )
	) );
};
$store_object( 301, $dirty_path, (string) hash_file( 'sha256', $dirty_path ) );
$counted = IARF_Media_Original_Cleanup::run( false );
strip_assert( is_array( $counted ) && 2 === $counted['checked'] && 1 === $counted['pending'] && 0 === $counted['stripped'], 'The count did not report the photo with its position block as pending.' );
$unchanged = IARF_Media_Registry::get_object( 301 );
strip_assert( is_array( $unchanged ) && hash_equals( (string) hash_file( 'sha256', $dirty_path ), (string) $unchanged['checksum_sha256'] ), 'The count without --apply changed a record.' );
strip_assert( is_file( $driver->path_for( 'objects/301/original' ) ), 'The count without --apply removed a stored original.' );

$applied = IARF_Media_Original_Cleanup::run( true );
strip_assert( is_array( $applied ) && 1 === $applied['stripped'] && 0 === $applied['failed'], 'The cleanup did not strip the stored original.' );
$after = IARF_Media_Registry::get_object( 301 );
strip_assert( is_array( $after ) && hash_equals( $clean_checksum, (string) $after['checksum_sha256'] ) && 2 === (int) $after['source_generation'], 'The record does not point at the stripped original.' );
if ( is_array( $after ) ) {
	strip_assert( ! is_file( $driver->path_for( 'objects/301/original' ) ), 'The previous original was not removed after the stripped one was verified.' );
	strip_assert( is_file( $driver->path_for( (string) $after['storage_key'] ) ) && $clean === file_get_contents( $driver->path_for( (string) $after['storage_key'] ) ), 'The stored original is not the stripped copy.' );
}

// The smaller versions follow: they can still be sent, and one that is the original's own file points at the new one.
$store_variant = static function ( int $object_id, string $profile, string $key, int $generation, string $state = 'ready' ) use ( $pdo ): void {
	$pdo->exec( sprintf(
		"INSERT INTO wp_iarf_media_variants (object_id, profile, source_generation, mime_type, width, height, bytes, checksum_sha256, storage_driver, storage_key, state) VALUES (%d, %s, %d, 'image/webp', 40, 20, 10, %s, 'local_private', %s, %s)",
		$object_id, $pdo->quote( $profile ), $generation, $pdo->quote( str_repeat( 'a', 64 ) ), $pdo->quote( $key ), $pdo->quote( $state )
	) );
};
$variant_row = static fn( int $object_id, string $profile ): array => $pdo->query( 'SELECT * FROM wp_iarf_media_variants WHERE object_id = ' . $object_id . ' AND profile = ' . $pdo->quote( $profile ) )->fetch( PDO::FETCH_ASSOC );
$store_object( 304, $dirty_path, (string) hash_file( 'sha256', $dirty_path ) );
$pdo->exec( 'UPDATE wp_iarf_media_objects SET source_generation = 3 WHERE id = 304' );
$store_variant( 304, 'thumb', 'objects/304/thumb', 3 );
$store_variant( 304, 'full', 'objects/304/original', 3 );
$store_variant( 304, 'older', 'objects/304/older', 2 );
$store_variant( 304, 'broken', 'objects/304/broken', 3, 'failed' );
$with_versions = IARF_Media_Original_Cleanup::run( true );
$picture = IARF_Media_Registry::get_object( 304 );
strip_assert( is_array( $with_versions ) && 1 === $with_versions['stripped'] && is_array( $picture ) && 4 === (int) $picture['source_generation'], 'The picture with smaller versions was not stripped.' );
IARF_Media_Registry::release_request_cache_for_object( 304 );
strip_assert( [ 'thumb' => true, 'full' => true, 'older' => false, 'broken' => false ] === IARF_Media_Registry::variants_ready( (array) $picture, [ 'thumb', 'full', 'older', 'broken' ] ), 'The smaller versions did not follow the stripped original, or one made from an earlier original did.' );
$full = $variant_row( 304, 'full' );
strip_assert( $full['storage_key'] === $picture['storage_key'] && $full['checksum_sha256'] === $clean_checksum && (int) $full['bytes'] === strlen( $clean ) && 20 === (int) $full['width'] && 40 === (int) $full['height'], 'The version that is the original itself does not describe the new file.' );
strip_assert( 'objects/304/thumb' === $variant_row( 304, 'thumb' )['storage_key'], 'A smaller version was moved although its file did not change.' );

// When the smaller versions cannot follow, the picture stays as it was, with every version usable.
$store_object( 305, $dirty_path, (string) hash_file( 'sha256', $dirty_path ) );
$store_variant( 305, 'full', 'objects/305/original', 1 );
$store_variant( 305, 'stuck', 'objects/305/stuck', 1 );
$pdo->exec( "CREATE TRIGGER stuck_variant BEFORE UPDATE ON wp_iarf_media_variants WHEN OLD.profile = 'stuck' AND NEW.source_generation = 2 BEGIN SELECT RAISE( ABORT, 'refused' ); END" );
$held_back = IARF_Media_Original_Cleanup::run( true );
$pdo->exec( 'DROP TRIGGER stuck_variant' );
IARF_Media_Registry::release_request_cache_for_object( 305 );
$picture = IARF_Media_Registry::get_object( 305 );
strip_assert( is_array( $held_back ) && 1 === $held_back['failed'] && 0 === $held_back['stripped'], 'A smaller version that could not follow was not reported as a failure.' );
strip_assert( is_array( $picture ) && 'objects/305/original' === $picture['storage_key'] && 1 === (int) $picture['source_generation'] && [ 'full' => true, 'stuck' => true ] === IARF_Media_Registry::variants_ready( $picture, [ 'full', 'stuck' ] ), 'A picture whose versions could not follow was not put back.' );
strip_assert( 'objects/305/original' === $variant_row( 305, 'full' )['storage_key'] && 40 === (int) $variant_row( 305, 'full' )['width'] && is_file( $driver->path_for( 'objects/305/original' ) ), 'The version that is the original itself was not put back.' );
$pdo->exec( 'DELETE FROM wp_iarf_media_objects WHERE id IN (304, 305)' );

// 4. A write that fails keeps the old original and its record. Clean originals are only counted.
$store_object( 302, $dirty_path, (string) hash_file( 'sha256', $dirty_path ) );
$store_object( 303, $clean_path, $clean_checksum );
$driver->refuse_puts = true;
$refused = IARF_Media_Original_Cleanup::run( true );
$driver->refuse_puts = false;
strip_assert( is_array( $refused ) && 1 === $refused['failed'] && 0 === $refused['stripped'], 'A refused write was not reported as a failure.' );
strip_assert( is_array( $refused ) && 3 === $refused['clean'], 'The clean originals were not counted as clean.' );
$kept = IARF_Media_Registry::get_object( 302 );
strip_assert( is_array( $kept ) && hash_equals( (string) hash_file( 'sha256', $dirty_path ), (string) $kept['checksum_sha256'] ) && 1 === (int) $kept['source_generation'], 'A failed write changed the record.' );
strip_assert( is_file( $driver->path_for( 'objects/302/original' ) ), 'A failed write removed the old original.' );

// 5. A picture that cannot be read is refused by the bridge and nothing is stored for it.
$broken = $strip_work . '/broken.jpg';
file_put_contents( $broken, substr( $dirty, 0, 200 ) );
$GLOBALS['strip_attached'][502] = $broken;
$GLOBALS['strip_meta'][502]['_iarf_app_media'] = 1;
$refusal = IARF_Media_Attachment_Bridge::register_attachment( 502 );
strip_assert( is_wp_error( $refusal ) && ! is_array( IARF_Media_Registry::get_object_by_attachment_id( 502 ) ), 'A picture that cannot be read was stored.' );

strip_remove_tree( $strip_work );

if ( $GLOBALS['strip_failures'] !== [] ) {
	foreach ( $GLOBALS['strip_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Stored originals: ' . $GLOBALS['strip_checks'] . " checks passed.\n";
