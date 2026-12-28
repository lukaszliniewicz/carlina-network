<?php

declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

// Deleting an attachment removes its stored files and variants, unless something else still uses
// the object. The real attachment bridge, media registry, object removal and job dispatcher run over
// an in-memory SQLite database. The storage driver is a fake that records deletes and can refuse one.

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

// The driver interface must exist before the fake driver below implements it.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-object-removal.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-job-dispatcher.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php';

$GLOBALS['object_removal_failures'] = [];
$GLOBALS['object_removal_checks'] = 0;
$GLOBALS['object_removal_scheduled'] = [];

function object_removal_assert( bool $condition, string $message ): void {
	$GLOBALS['object_removal_checks']++;
	if ( ! $condition ) {
		$GLOBALS['object_removal_failures'][] = $message;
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

function sanitize_key( $key ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
}

function sanitize_file_name( $name ): string {
	return (string) $name;
}

function sanitize_mime_type( $type ): string {
	return (string) $type;
}

function sanitize_textarea_field( $text ): string {
	return (string) $text;
}

function wp_json_encode( $value ): string {
	return (string) json_encode( $value );
}

function apply_filters( string $hook, $value, ...$args ) {
	return $value;
}

function wp_next_scheduled( string $hook, array $args = [] ) {
	foreach ( $GLOBALS['object_removal_scheduled'] as [ $scheduled_hook, $scheduled_args, $timestamp ] ) {
		if ( $scheduled_hook === $hook && $scheduled_args === $args ) {
			return $timestamp;
		}
	}
	return false;
}

function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
	$GLOBALS['object_removal_scheduled'][] = [ $hook, $args, $timestamp ];
	return true;
}

/** A wpdb stand-in on SQLite, with the calls the media registry makes. */
final class Object_Removal_Database {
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
}

/** Records every delete and refuses the keys listed in $refuse, as a disk that cannot unlink would. */
final class Object_Removal_Driver implements IARF_Media_Storage_Driver {
	/** @var array<string,true> */
	public array $files = [];
	/** @var string[] */
	public array $refuse = [];

	public function id() {
		return 'local_private';
	}

	public function is_available() {
		return true;
	}

	public function put( $storage_key, $source_path ) {
		return new WP_Error( 'unsupported', 'The fake driver does not store uploads.' );
	}

	public function stat( $storage_key ) {
		return false;
	}

	public function read_range( $storage_key, $offset, $length, callable $sink ) {
		return false;
	}

	public function materialize( $storage_key ) {
		return new WP_Error( 'unsupported', 'The fake driver does not materialise files.' );
	}

	public function delete( $storage_key ) {
		if ( in_array( $storage_key, $this->refuse, true ) ) {
			return false;
		}
		unset( $this->files[ $storage_key ] );
		return true;
	}

	public function exists( $storage_key ) {
		return isset( $this->files[ $storage_key ] );
	}
}

/**
 * Member 7 owns attachments 101 to 110. Object 201 is used by nothing else, 202 is also in a group,
 * 203's disk refuses to delete its original, 204 is a pending upload. Objects 220 and 222 are left
 * over from before, 221 is orphaned but still used by a group.
 */
function object_removal_start(): Object_Removal_Driver {
	$pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY, created_at TEXT, updated_at TEXT, uuid TEXT NOT NULL DEFAULT \'\', legacy_attachment_id INTEGER NOT NULL DEFAULT 0, owner_user_id INTEGER NOT NULL DEFAULT 0, kind TEXT NOT NULL DEFAULT \'\', original_name TEXT NOT NULL DEFAULT \'\', mime_type TEXT NOT NULL DEFAULT \'\', bytes INTEGER NOT NULL DEFAULT 0, checksum_sha256 TEXT NOT NULL DEFAULT \'\', storage_driver TEXT NOT NULL DEFAULT \'\', storage_key TEXT NOT NULL DEFAULT \'\', encryption_key_id TEXT NOT NULL DEFAULT \'\', state TEXT NOT NULL DEFAULT \'ready\', source_generation INTEGER NOT NULL DEFAULT 1, policy_generation INTEGER NOT NULL DEFAULT 1, metadata TEXT NOT NULL DEFAULT \'{}\')' );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_variants (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT, object_id INTEGER NOT NULL, profile TEXT NOT NULL, source_generation INTEGER NOT NULL DEFAULT 1, mime_type TEXT NOT NULL DEFAULT \'\', width INTEGER NOT NULL DEFAULT 0, height INTEGER NOT NULL DEFAULT 0, bytes INTEGER NOT NULL DEFAULT 0, checksum_sha256 TEXT NOT NULL DEFAULT \'\', storage_driver TEXT NOT NULL DEFAULT \'\', storage_key TEXT NOT NULL DEFAULT \'\', encryption_key_id TEXT NOT NULL DEFAULT \'\', state TEXT NOT NULL DEFAULT \'ready\', error TEXT NOT NULL DEFAULT \'\')' );
	$pdo->exec( 'CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT, updated_at TEXT, object_id INTEGER NOT NULL, reference_type TEXT NOT NULL, reference_id INTEGER NOT NULL DEFAULT 0, reference_sub_id INTEGER NOT NULL DEFAULT 0, role TEXT NOT NULL DEFAULT \'\', visibility TEXT NOT NULL DEFAULT \'user_private\', owner_user_id INTEGER NOT NULL DEFAULT 0, group_id INTEGER NOT NULL DEFAULT 0)' );

	$objects = $pdo->prepare( 'INSERT INTO wp_iarf_media_objects (id, uuid, legacy_attachment_id, owner_user_id, kind, original_name, mime_type, bytes, storage_driver, storage_key, state) VALUES (?, ?, ?, 7, \'image\', ?, \'image/jpeg\', ?, \'local_private\', ?, ?)' );
	foreach ( [
		[ 201, 'object-201', 101, 'one.jpg', 1000, 'objects/201/original', 'ready' ],
		[ 202, 'object-202', 102, 'two.jpg', 1000, 'objects/202/original', 'ready' ],
		[ 203, 'object-203', 103, 'three.jpg', 300, 'objects/203/original', 'ready' ],
		[ 204, 'object-204', 110, 'pending.jpg', 400, 'objects/204/original', 'ready' ],
		[ 220, 'object-220', 0, 'old.jpg', 500, 'objects/220/original', 'orphaned' ],
		[ 221, 'object-221', 0, 'kept.jpg', 800, 'objects/221/original', 'orphaned' ],
		[ 222, 'object-222', 0, 'failed.jpg', 70, 'objects/222/original', 'deleted' ],
	] as [ $id, $uuid, $legacy, $name, $bytes, $key, $state ] ) {
		$objects->execute( [ $id, $uuid, $legacy, $name, $bytes, $key, $state ] );
	}

	$variants = $pdo->prepare( 'INSERT INTO wp_iarf_media_variants (object_id, profile, bytes, storage_driver, storage_key) VALUES (?, ?, ?, \'local_private\', ?)' );
	foreach ( [
		[ 201, 'card', 100, 'derivatives/201/card.webp' ],
		[ 201, 'email', 200, 'derivatives/201/email.jpg' ],
		[ 202, 'card', 50, 'derivatives/202/card.webp' ],
		[ 203, 'card', 30, 'derivatives/203/card.webp' ],
		[ 220, 'card', 50, 'derivatives/220/card.webp' ],
		[ 221, 'card', 80, 'derivatives/221/card.webp' ],
	] as $row ) {
		$variants->execute( $row );
	}

	// A member's own entry in their library, which the attachment bridge writes for every upload.
	$references = $pdo->prepare( 'INSERT INTO wp_iarf_media_references (object_id, reference_type, reference_id, role, visibility, owner_user_id, group_id) VALUES (?, ?, ?, ?, ?, ?, ?)' );
	foreach ( [ 201, 202, 203 ] as $object_id ) {
		$references->execute( [ $object_id, 'user_library', 7, 'master', 'user_private', 7, 0 ] );
	}
	$references->execute( [ 204, 'user_library', 7, 'master', 'user_private', 7, 0 ] );
	$references->execute( [ 204, 'activity_pending', 110, 'attachment', 'user_private', 7, 0 ] );
	$references->execute( [ 202, 'group_media', 4, 'attachment', 'group', 7, 4 ] );
	$references->execute( [ 221, 'group_media', 4, 'attachment', 'group', 7, 4 ] );

	$driver = new Object_Removal_Driver();
	foreach ( [
		'objects/201/original',
		'derivatives/201/card.webp',
		'derivatives/201/email.jpg',
		'objects/202/original',
		'derivatives/202/card.webp',
		'objects/203/original',
		'derivatives/203/card.webp',
		'objects/204/original',
		'objects/220/original',
		'derivatives/220/card.webp',
		'objects/221/original',
		'derivatives/221/card.webp',
		'objects/222/original',
	] as $key ) {
		$driver->files[ $key ] = true;
	}

	$GLOBALS['object_removal_pdo'] = $pdo;
	$GLOBALS['wpdb'] = new Object_Removal_Database( $pdo );
	// The storage manager caches its drivers, so the fake is put in place before first use.
	( new ReflectionProperty( IARF_Media_Storage_Manager::class, 'drivers' ) )->setValue( null, [ 'local_private' => $driver ] );
	return $driver;
}

function object_removal_count( string $sql ): int {
	return (int) $GLOBALS['object_removal_pdo']->query( $sql )->fetchColumn();
}

function object_removal_state( int $object_id ): ?string {
	$state = $GLOBALS['object_removal_pdo']->query( 'SELECT state FROM wp_iarf_media_objects WHERE id = ' . $object_id )->fetchColumn();
	return false === $state ? null : (string) $state;
}

// Deleting attachment 101: its object, variants and files all go.
$driver = object_removal_start();
IARF_Media_Attachment_Bridge::handle_attachment_deleted( 101 );
object_removal_assert( 0 === object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_objects WHERE id = 201' ), 'An object used by nothing else keeps its registry row after its attachment is deleted.' );
object_removal_assert( ! $driver->exists( 'objects/201/original' ), 'The original of a deleted attachment stays on disk.' );
object_removal_assert( ! $driver->exists( 'derivatives/201/card.webp' ) && ! $driver->exists( 'derivatives/201/email.jpg' ), 'The variants of a deleted attachment stay on disk.' );
object_removal_assert( 0 === object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_references WHERE object_id = 201' ), 'References of a deleted object stay in the registry.' );

// Deleting attachment 102: the group still shows the picture, so its bytes and group reference stay.
IARF_Media_Attachment_Bridge::handle_attachment_deleted( 102 );
object_removal_assert( 'ready' === object_removal_state( 202 ), 'An object that a group still uses is orphaned after its attachment is deleted.' );
object_removal_assert( $driver->exists( 'objects/202/original' ) && $driver->exists( 'derivatives/202/card.webp' ), 'The bytes of an object that a group still uses were removed.' );
object_removal_assert( 1 === object_removal_count( "SELECT COUNT(*) FROM wp_iarf_media_references WHERE object_id = 202 AND reference_type = 'group_media'" ), 'The group reference of a kept object was removed.' );
object_removal_assert( 0 === object_removal_count( "SELECT COUNT(*) FROM wp_iarf_media_references WHERE object_id = 202 AND reference_type = 'user_library'" ), 'The deleted attachment left its owner entry on a kept object.' );

// A pending upload that was never submitted goes with its files, as the daily cleanup deletes it.
IARF_Media_Attachment_Bridge::handle_attachment_deleted( 110 );
object_removal_assert( 0 === object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_objects WHERE id = 204' ), 'A deleted pending upload keeps its registry row.' );
object_removal_assert( ! $driver->exists( 'objects/204/original' ), 'A deleted pending upload keeps its file on disk.' );

// Deleting attachment 103 while its disk refuses one file: the object is kept as deleted and retried.
$driver->refuse = [ 'objects/203/original' ];
IARF_Media_Attachment_Bridge::handle_attachment_deleted( 103 );
object_removal_assert( 'deleted' === object_removal_state( 203 ), 'A removal that failed does not keep its object as deleted for a later run.' );
object_removal_assert( null !== wp_next_scheduled( IARF_Media_Job_Dispatcher::OBJECT_REMOVAL_HOOK, [ 203, 1 ] ), 'A removal that failed is not scheduled for another attempt.' );

// The retry that the disk still refuses schedules the next attempt, and the one after succeeds.
IARF_Media_Job_Dispatcher::process_object_removal( 203, 1 );
object_removal_assert( null !== wp_next_scheduled( IARF_Media_Job_Dispatcher::OBJECT_REMOVAL_HOOK, [ 203, 2 ] ), 'A refused retry is not scheduled again.' );
$driver->refuse = [];
IARF_Media_Job_Dispatcher::process_object_removal( 203, 2 );
object_removal_assert( 0 === object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_objects WHERE id = 203' ), 'A retry that succeeds leaves the object row behind.' );
object_removal_assert( ! $driver->exists( 'objects/203/original' ), 'A retry that succeeds leaves the original on disk.' );

// The sweep counts what nothing refers to, with variant bytes, and removes only with apply.
$dry = IARF_Media_Attachment_Bridge::remove_orphaned_objects( false );
object_removal_assert( is_array( $dry ) && 2 === $dry['objects'] && 620 === $dry['bytes'], 'The sweep does not count the orphaned objects with their variants.' );
object_removal_assert( $driver->exists( 'objects/220/original' ), 'Counting the orphaned objects removed their files.' );
$applied = IARF_Media_Attachment_Bridge::remove_orphaned_objects( true );
object_removal_assert( is_array( $applied ) && 2 === $applied['removed'] && 0 === $applied['failed'], 'The sweep does not remove the orphaned objects when asked to.' );
object_removal_assert( ! $driver->exists( 'objects/220/original' ) && ! $driver->exists( 'objects/222/original' ), 'The sweep left the files of orphaned objects on disk.' );
object_removal_assert( 1 === object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_objects WHERE id = 221' ) && $driver->exists( 'objects/221/original' ), 'The sweep removed an object that a group still uses.' );

// A missing id does nothing.
$references_before = object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_references' );
object_removal_assert( false === IARF_Media_Object_Removal::remove( 0 ), 'Removing object 0 reports success.' );
object_removal_assert( $references_before === object_removal_count( 'SELECT COUNT(*) FROM wp_iarf_media_references' ), 'Removing object 0 changed the registry.' );

if ( $GLOBALS['object_removal_failures'] !== [] ) {
	foreach ( $GLOBALS['object_removal_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Media object removal on delete: ' . $GLOBALS['object_removal_checks'] . " checks passed.\n";
