<?php
/**
 * Stateful artifact command fixture using the real meeting facade, command,
 * storage and media services. All database, registry, local-storage and Drive
 * boundaries are isolated in memory or below the private scratch directory.
 *
 * Run with: php tests/meeting_artifact_command_persistence_test.php [--case=healthy]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$artifactRoot = getenv( 'IARF_MEETING_ARTIFACT_COMMAND_TEST_ROOT' );
if ( ! is_string( $artifactRoot ) || '' === $artifactRoot ) $artifactRoot = dirname( __DIR__ );
$artifactRoot = realpath( $artifactRoot ) ?: $artifactRoot;
$artifactFixtureRoot = realpath( dirname( __DIR__ ) ) ?: dirname( __DIR__ );
// The plugin files below exit silently without ABSPATH, so it is defined before they are required.
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $artifactFixtureRoot, '/\\' ) . DIRECTORY_SEPARATOR );
// A stored picture passes through the picture copy, as in the plugin; a document passes through it unchanged.
require_once $artifactFixtureRoot . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once $artifactFixtureRoot . '/wp-content/plugins/iarf-network/inc/services/class-media-picture-copy.php';
putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $artifactFixtureRoot );
putenv( 'IARF_MEETING_CREATION_SERVICE_ROOT=' . $artifactRoot );
$artifactCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $artifactArg ) {
	if ( str_starts_with( $artifactArg, '--case=' ) ) $artifactCase = substr( $artifactArg, 7 );
}
$artifactScratch = '/var/tmp/iarf-meeting-artifact-command-acceptance/fixture';
$artifactStorageRoot = $artifactScratch . '/private-storage-' . getmypid();
$artifactProtectedRoot = $artifactScratch . '/protected-outside-' . getmypid();
if ( ! is_dir( $artifactScratch ) && ! mkdir( $artifactScratch, 0700, true ) && ! is_dir( $artifactScratch ) ) throw new RuntimeException( 'Could not create the artifact fixture scratch directory.' );
if ( ! defined( 'WP_CONTENT_DIR' ) ) define( 'WP_CONTENT_DIR', $artifactRoot . '/wp-content' );
if ( ! defined( 'IARF_NETWORK_MEETING_STORAGE_DIR' ) ) define( 'IARF_NETWORK_MEETING_STORAGE_DIR', $artifactStorageRoot );
define( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY', true );
require_once $artifactFixtureRoot . '/tests/meeting_creation_persistence_test.php';

function meeting_artifact_test_path( string $suffix = '' ): string {
	$base = (string) IARF_NETWORK_MEETING_STORAGE_DIR;
	return '' === $suffix ? $base : $base . '/' . ltrim( $suffix, '/\\' );
}

function meeting_artifact_test_remove_tree( string $path ): void {
	$root = rtrim( (string) IARF_NETWORK_MEETING_STORAGE_DIR, '/\\' );
	$path = rtrim( $path, '/\\' );
	if ( $path === '' || $root === '' || ( $path !== $root && ! str_starts_with( $path, $root . DIRECTORY_SEPARATOR ) ) || ! file_exists( $path ) ) return;
	if ( is_file( $path ) || is_link( $path ) ) { @unlink( $path ); return; }
	foreach ( scandir( $path ) ?: [] as $entry ) if ( $entry !== '.' && $entry !== '..' ) meeting_artifact_test_remove_tree( $path . DIRECTORY_SEPARATOR . $entry );
	@rmdir( $path );
}

register_shutdown_function( static function() use ( $artifactStorageRoot ): void { meeting_artifact_test_remove_tree( $artifactStorageRoot ); } );
register_shutdown_function( static function() use ( $artifactProtectedRoot, $artifactScratch ): void {
	$expectedRoot = rtrim( $artifactScratch, '/\\' ) . '/protected-outside-' . getmypid();
	if ( $artifactProtectedRoot !== $expectedRoot || dirname( $artifactProtectedRoot ) !== rtrim( $artifactScratch, '/\\' ) || ! is_dir( $artifactProtectedRoot ) ) return;
	$ownedFile = $artifactProtectedRoot . '/retained-outside.pdf';
	if ( is_file( $ownedFile ) && ! is_link( $ownedFile ) ) @unlink( $ownedFile );
	@rmdir( $artifactProtectedRoot );
});

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( string $target ): bool { return is_dir( $target ) || @mkdir( $target, 0700, true ) || is_dir( $target ); }
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
}
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( string $name ): string { return preg_replace( '/[^A-Za-z0-9._-]+/', '-', basename( $name ) ) ?? 'upload.bin'; }
}
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( string $file ): void { if ( is_file( $file ) ) unlink( $file ); }
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	function rest_sanitize_boolean( mixed $value ): bool {
		if ( is_string( $value ) && in_array( strtolower( $value ), [ 'false', '0' ], true ) ) return false;
		return (bool) $value;
	}
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( mixed $value ): string { return trim( str_replace( "\0", '', strip_tags( (string) $value ) ) ); }
}
if ( ! function_exists( 'wp_check_filetype' ) ) {
	function wp_check_filetype( string $file, array $mimes = [] ): array {
		$extension = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
		foreach ( $mimes as $extensions => $mime ) if ( in_array( $extension, explode( '|', (string) $extensions ), true ) ) return [ 'ext' => $extension, 'type' => $mime ];
		return [ 'ext' => '', 'type' => '' ];
	}
}
if ( ! function_exists( 'wp_unique_filename' ) ) {
	function wp_unique_filename( string $dir, string $filename ): string {
		$filename = sanitize_file_name( $filename );
		$base = pathinfo( $filename, PATHINFO_FILENAME ); $extension = pathinfo( $filename, PATHINFO_EXTENSION ); $candidate = $filename; $counter = 1;
		while ( file_exists( trailingslashit( $dir ) . $candidate ) ) $candidate = $base . '-' . $counter++ . ( '' === $extension ? '' : '.' . $extension );
		return $candidate;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['meeting_artifact_fixture_options'][$name] ?? $default; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $name, mixed $value, mixed $autoload = null ): bool { unset( $autoload ); $GLOBALS['meeting_artifact_fixture_options'][$name] = $value; return true; }
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( string $hook, array $args = [] ): int|false { unset( $hook, $args ); return false; }
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool { $GLOBALS['meeting_artifact_fixture']['cron'][] = [ 'timestamp' => $timestamp, 'hook' => $hook, 'args' => $args ]; return true; }
}
if ( ! function_exists( 'iarf_meetings_sanitize_artifact_kind' ) ) {
	function iarf_meetings_sanitize_artifact_kind( mixed $kind ): string {
		$kind = sanitize_key( (string) $kind );
		return in_array( $kind, [ 'agenda', 'minutes', 'transcript', 'recording', 'package', 'substantive', 'other' ], true ) ? $kind : 'other';
	}
}
/** The meeting's type; tests/meeting_type_sharing_test.php checks how it is read. */
function iarf_meetings_type_shares_artifact( mixed $group_id, mixed $type_id, mixed $kind ): bool {
	unset( $type_id );
	return 42 === (int) $group_id && in_array( $kind, $GLOBALS['meeting_artifact_type_shares'] ?? [], true );
}

function meeting_artifact_registry_mode( string $operation ): string {
	$modes = &$GLOBALS['meeting_artifact_fixture']['registry_modes'];
	if ( empty( $modes[$operation] ) ) return 'normal';
	return (string) array_shift( $modes[$operation] );
}

if ( ! class_exists( 'IARF_Media_Registry', false ) ) {
	final class IARF_Media_Registry {
		public static function create_object( array $data ): array|WP_Error {
			$state = &$GLOBALS['meeting_artifact_fixture']['registry']; $state['calls'][] = 'create_object';
			$mode = meeting_artifact_registry_mode( 'create_object' );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture registry create fault' );
			if ( in_array( $mode, [ 'error', 'false' ], true ) ) return new WP_Error( 'fixture_registry_failed', 'Private media registry failure.', [ 'status' => 503 ] );
			$id = $state['next_id']++; $uuid = (string) ( $data['uuid'] ?? wp_generate_uuid4() );
			$object = array_merge( [ 'id' => $id, 'uuid' => $uuid, 'storage_driver' => 'fixture', 'storage_key' => '', 'encryption_key_id' => '', 'source_generation' => 1, 'policy_generation' => 1 ], $data, [ 'id' => $id, 'uuid' => $uuid ] );
			$state['objects'][$id] = $object;
			return $object;
		}
		public static function get_object( mixed $id ): array|null {
			$GLOBALS['meeting_artifact_fixture']['registry']['calls'][] = 'get_object';
			$mode = meeting_artifact_registry_mode( 'get_object' );
			if ( 'null' === $mode ) return null;
			$object = $GLOBALS['meeting_artifact_fixture']['registry']['objects'][(int) $id] ?? null;
			if ( 'stale' === $mode && is_array( $object ) ) return array_merge( $object, [ 'state' => 'copying' ] );
			return is_array( $object ) ? $object : null;
		}
		public static function get_object_by_uuid( mixed $uuid ): array|null {
			$GLOBALS['meeting_artifact_fixture']['registry']['calls'][] = 'get_object_by_uuid';
			foreach ( $GLOBALS['meeting_artifact_fixture']['registry']['objects'] as $object ) if ( hash_equals( (string) $object['uuid'], (string) $uuid ) ) return $object;
			return null;
		}
		public static function update_object( mixed $id, array $data ): array|WP_Error {
			$state = &$GLOBALS['meeting_artifact_fixture']['registry']; $state['calls'][] = 'update_object';
			$mode = meeting_artifact_registry_mode( 'update_object' );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture registry update fault' );
			if ( in_array( $mode, [ 'error', 'false' ], true ) ) return new WP_Error( 'fixture_registry_failed', 'Private media registry failure.', [ 'status' => 503 ] );
			$id = (int) $id; if ( ! isset( $state['objects'][$id] ) ) return new WP_Error( 'fixture_registry_missing', 'Private media registry failure.', [ 'status' => 503 ] );
			if ( 'stale_orphan' === $mode && 'orphaned' === ( $data['state'] ?? '' ) ) return array_merge( $state['objects'][$id], [ 'state' => 'ready' ] );
			$state['objects'][$id] = array_merge( $state['objects'][$id], $data );
			if ( 'changed_id' === $mode ) return array_merge( $state['objects'][$id], [ 'id' => $id + 1 ] );
			return $state['objects'][$id];
		}
		public static function upsert_reference( mixed $objectId, array $data ): int|WP_Error {
			$state = &$GLOBALS['meeting_artifact_fixture']['registry']; $state['calls'][] = 'upsert_reference';
			$mode = meeting_artifact_registry_mode( 'upsert_reference' );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture registry reference fault' );
			if ( in_array( $mode, [ 'error', 'false' ], true ) ) return new WP_Error( 'fixture_reference_failed', 'Private media registry failure.', [ 'status' => 503 ] );
			$id = (int) $objectId; if ( ! isset( $state['objects'][$id] ) ) return new WP_Error( 'fixture_registry_missing', 'Private media registry failure.', [ 'status' => 503 ] );
			$identity = implode( '|', [ $id, (string) ( $data['reference_type'] ?? '' ), (int) ( $data['reference_id'] ?? 0 ), (int) ( $data['reference_sub_id'] ?? 0 ), (string) ( $data['role'] ?? '' ) ] );
			$state['references'][$identity] = array_merge( [ 'id' => count( $state['references'] ) + 1, 'object_id' => $id ], $data );
			return (int) $state['references'][$identity]['id'];
		}
		public static function get_references( mixed $objectId ): array {
			$GLOBALS['meeting_artifact_fixture']['registry']['calls'][] = 'get_references';
			$rows = array_values( array_filter( $GLOBALS['meeting_artifact_fixture']['registry']['references'], static fn( array $row ): bool => (int) $row['object_id'] === (int) $objectId ) );
			if ( 'wrong_scope' === meeting_artifact_registry_mode( 'get_references' ) && isset( $rows[0] ) ) $rows[0]['group_id'] = 43;
			return $rows;
		}
		public static function delete_all_references( mixed $objectId ): bool {
			$state = &$GLOBALS['meeting_artifact_fixture']['registry']; $state['calls'][] = 'delete_all_references';
			if ( 'false' === meeting_artifact_registry_mode( 'delete_all_references' ) ) return false;
			foreach ( $state['references'] as $key => $row ) if ( (int) $row['object_id'] === (int) $objectId ) unset( $state['references'][$key] );
			return true;
		}
		public static function upsert_variant( mixed $objectId, mixed $profile, array $data ): array|WP_Error { unset( $objectId, $profile, $data ); return new WP_Error( 'fixture_variant_unavailable', 'Private media registry failure.', [ 'status' => 503 ] ); }
		public static function get_variant( mixed $objectId, mixed $profile ): null { unset( $objectId, $profile ); return null; }
	}
}

if ( ! class_exists( 'Meeting_Artifact_Fixture_Driver', false ) ) {
	final class Meeting_Artifact_Fixture_Driver {
		public function is_available(): bool { return true; }
		public function exists( string $key ): bool { return array_key_exists( $key, $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ); }
		public function put( string $key, string $path ): array|WP_Error {
			$driver = &$GLOBALS['meeting_artifact_fixture']['driver']; $driver['calls'][] = [ 'method' => 'put', 'key_sha256' => hash( 'sha256', $key ) ];
			if ( 'put_error' === ( $driver['mode'] ?? '' ) ) return new WP_Error( 'fixture_storage_failed', 'Private media storage failure.', [ 'status' => 503 ] );
			$contents = @file_get_contents( $path ); if ( ! is_string( $contents ) ) return new WP_Error( 'fixture_storage_failed', 'Private media storage failure.', [ 'status' => 503 ] );
			$driver['blobs'][$key] = $contents;
			$bytes = 'fractional_bytes' === ( $driver['mode'] ?? '' ) ? strlen( $contents ) + 0.5 : strlen( $contents );
			return [ 'driver' => 'fixture', 'storage_key' => $key, 'encryption_key_id' => '', 'checksum_sha256' => hash( 'sha256', $contents ), 'bytes' => $bytes ];
		}
		public function delete( string $key ): bool { $GLOBALS['meeting_artifact_fixture']['driver']['calls'][] = [ 'method' => 'delete', 'key_sha256' => hash( 'sha256', $key ) ]; unset( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'][$key] ); return true; }
	}
}

if ( ! class_exists( 'IARF_Media_Storage_Manager', false ) ) {
	final class IARF_Media_Storage_Manager {
		public static function driver( mixed $name = '' ): Meeting_Artifact_Fixture_Driver|WP_Error { unset( $name ); return new Meeting_Artifact_Fixture_Driver(); }
		public static function preferred_driver(): Meeting_Artifact_Fixture_Driver { return new Meeting_Artifact_Fixture_Driver(); }
		public static function object_key( string $uuid, string $variant, int $generation ): string { return $uuid . '/' . $variant . '/' . $generation; }
		public static function work_dir( string $name ): string { return meeting_artifact_test_path( 'work/' . sanitize_file_name( $name ) ); }
		public static function prepare_work_dir( string $name ): string {
			$dir = meeting_artifact_test_path( 'work/' . sanitize_file_name( $name ) );
			if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) throw new RuntimeException( 'Could not create the fixture work directory.' );
			return $dir;
		}
	}
}

if ( ! class_exists( 'IARF_Media_Delivery_Service', false ) ) {
	final class IARF_Media_Delivery_Service {
		public static function url_for( array $object, string $variant ): string { return 'https://media.example.test/' . hash( 'sha256', (string) ( $object['uuid'] ?? '' ) . '|' . $variant ); }
	}
}

if ( ! class_exists( 'IARF_Network_Media_Image_Helper', false ) ) {
	final class IARF_Network_Media_Image_Helper {
		public static function is_supported_image_mime( string $mime ): bool { return in_array( $mime, [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ], true ); }
		public static function build_fingerprint( string $path ): array { return [ 'sha256' => hash_file( 'sha256', $path ) ?: '' ]; }
		public static function detect_cwebp_binary(): string { return ''; }
	}
}

if ( ! class_exists( 'IARF_Media_Job_Dispatcher', false ) ) {
	final class IARF_Media_Job_Dispatcher {
		public const MAX_ATTEMPTS = 5;
		public static function schedule_meeting_artifact( mixed $id, mixed $reason = 'updated', mixed $attempt = 0, mixed $delay = 0 ): bool {
			unset( $attempt, $delay ); $id = (int) $id;
			$GLOBALS['meeting_artifact_fixture']['jobs'][$id] = [ 'reason' => (string) $reason ];
			$GLOBALS['meeting_artifact_fixture']['job_calls'][] = [ 'method' => 'schedule', 'id' => $id, 'registered_at_call' => meeting_artifact_fixture_is_registered( $id ) ];
			return true;
		}
		public static function has_meeting_artifact( mixed $id ): bool { return isset( $GLOBALS['meeting_artifact_fixture']['jobs'][(int) $id] ); }
		public static function cancel_meeting_artifact( mixed $id ): void {
			$id = (int) $id; $GLOBALS['meeting_artifact_fixture']['job_calls'][] = [ 'method' => 'cancel', 'id' => $id, 'row_absent' => ! isset( $GLOBALS['wpdb']->artifacts[$id] ) ];
			unset( $GLOBALS['meeting_artifact_fixture']['jobs'][$id] );
		}
	}
}

function meeting_artifact_fixture_is_registered( int $artifactId ): bool {
	$row = $GLOBALS['wpdb']->artifacts[$artifactId] ?? null;
	if ( ! is_object( $row ) || '' === (string) ( $row->media_object_uuid ?? '' ) ) return false;
	$object = IARF_Media_Registry::get_object_by_uuid( $row->media_object_uuid );
	if ( ! is_array( $object ) ) return false;
	foreach ( IARF_Media_Registry::get_references( $object['id'] ) as $reference ) {
		if ( 'meeting_artifact' === ( $reference['reference_type'] ?? '' ) && (int) ( $reference['reference_id'] ?? 0 ) === $artifactId && 'group_private' === ( $reference['visibility'] ?? '' ) && (int) ( $reference['group_id'] ?? 0 ) === (int) $row->group_id ) return true;
	}
	return false;
}

function meeting_artifact_assert( bool $condition, string $message ): void {
	meeting_creation_assert( $condition, $message );
}

function meeting_artifact_reset( array $meetingOverrides = [] ): IARF_Meetings_Service {
	meeting_creation_reset();
	// The site's answer on who may open group documents is already decided: members only.
	$GLOBALS['meeting_artifact_fixture_options'] = [ 'iarf_docs_open_to' => 'members' ];
	$GLOBALS['meeting_artifact_fixture'] = [
		'registry' => [ 'next_id' => 1000, 'objects' => [], 'references' => [], 'calls' => [] ],
		'registry_modes' => [ 'create_object' => [], 'update_object' => [], 'upsert_reference' => [], 'get_object' => [], 'get_references' => [], 'delete_all_references' => [] ],
		'driver' => [ 'blobs' => [], 'calls' => [], 'mode' => 'normal' ],
		'jobs' => [], 'job_calls' => [], 'cron' => [],
	];
	meeting_creation_seed_meeting( array_merge( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'parent-fixture', 'gdrive_folder_id' => 'folder-fixture-42', 'gdrive_folder_name' => 'Fixture folder' ], $meetingOverrides ) );
	$GLOBALS['meeting_creation_drive_active'] = true;
	return new IARF_Meetings_Service();
}

function meeting_artifact_test_file( string $name, string $contents ): array {
	$directory = meeting_artifact_test_path( 'incoming' );
	if ( ! is_dir( $directory ) && ! mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) throw new RuntimeException( 'Could not create the private artifact fixture file directory.' );
	$path = $directory . '/' . sanitize_file_name( $name );
	if ( false === file_put_contents( $path, $contents ) ) throw new RuntimeException( 'Could not write a private artifact fixture file.' );
	return [ 'name' => $name, 'tmp_name' => $path, 'size' => strlen( $contents ), 'type' => 'image/png', 'error' => 0 ];
}

function meeting_artifact_test_protected_file( string $contents ): array {
	$directory = dirname( (string) IARF_NETWORK_MEETING_STORAGE_DIR ) . '/protected-outside-' . getmypid();
	if ( dirname( $directory ) !== '/var/tmp/iarf-meeting-artifact-command-acceptance/fixture' ) throw new RuntimeException( 'Protected path escaped the designated fixture scratch directory.' );
	if ( ! is_dir( $directory ) && ! mkdir( $directory, 0700, true ) && ! is_dir( $directory ) ) throw new RuntimeException( 'Could not create the protected artifact fixture directory.' );
	$path = $directory . '/retained-outside.pdf';
	if ( false === file_put_contents( $path, $contents ) ) throw new RuntimeException( 'Could not create the protected artifact fixture file.' );
	return [ 'path' => $path, 'sha256' => hash_file( 'sha256', $path ) ?: '' ];
}

function meeting_artifact_measurements(): array {
	$db = $GLOBALS['wpdb']; $fixture = $GLOBALS['meeting_artifact_fixture']; $drive = $GLOBALS['meeting_creation_drive'];
	$driveMethods = [];
	foreach ( $drive['calls'] as $call ) $driveMethods[$call['method']] = ( $driveMethods[$call['method']] ?? 0 ) + 1;
	$registryMethods = [];
	foreach ( $fixture['registry']['calls'] as $method ) $registryMethods[$method] = ( $registryMethods[$method] ?? 0 ) + 1;
	$driverMethods = [];
	foreach ( $fixture['driver']['calls'] as $call ) $driverMethods[$call['method']] = ( $driverMethods[$call['method']] ?? 0 ) + 1;
	return [
		'database' => [
			'reads' => $db->read_count,
			'writes' => $db->write_count,
			'artifact_inserts' => count( array_filter( $db->inserts, static fn( array $row ): bool => str_ends_with( $row['table'], 'iarf_group_meeting_artifacts' ) ) ),
			'artifact_updates' => count( array_filter( $db->updates, static fn( array $row ): bool => 'artifact' === ( $row['purpose'] ?? '' ) ) ),
			'artifact_deletes' => count( array_filter( $db->deletes, static fn( array $row ): bool => str_ends_with( $row['table'], 'iarf_group_meeting_artifacts' ) ) ),
		],
		'drive_methods' => $driveMethods,
		'registry_methods' => $registryMethods,
		'registry_objects' => count( $fixture['registry']['objects'] ),
		'registry_references' => count( $fixture['registry']['references'] ),
		'driver_methods' => $driverMethods,
		'driver_blobs' => count( $fixture['driver']['blobs'] ),
		'job_calls' => count( $fixture['job_calls'] ),
		'queued_jobs' => count( $fixture['jobs'] ),
		'calendar_calls' => count( $GLOBALS['meeting_creation_effects']['calendar_calls'] ),
		'activity_adds' => count( $GLOBALS['meeting_creation_effects']['activity_adds'] ),
		'notifications' => count( $GLOBALS['meeting_creation_effects']['notifications'] ),
	];
}

function meeting_artifact_normalized_result( mixed $result ): array {
	if ( is_wp_error( $result ) ) {
		$data = $result->get_error_data(); $data = is_array( $data ) ? $data : [];
		$normalized = [ 'error' => $result->get_error_code(), 'status' => (int) ( $data['status'] ?? 0 ), 'retryable' => $data['retryable'] ?? null, 'reconciliation_required' => $data['reconciliation_required'] ?? null, 'reconciliation_stage' => $data['reconciliation_stage'] ?? null ];
		foreach ( [ 'meeting_id', 'group_id', 'artifact_id', 'file_id', 'primary_deleted' ] as $field ) if ( array_key_exists( $field, $data ) ) $normalized[$field] = in_array( $field, [ 'file_id' ], true ) ? hash( 'sha256', (string) $data[$field] ) : $data[$field];
		return $normalized;
	}
	if ( ! is_array( $result ) ) return [ 'type' => get_debug_type( $result ) ];
	$normalized = [];
	foreach ( [ 'id', 'meeting_id', 'group_id', 'kind', 'title', 'provider', 'origin', 'file_name', 'mime_type', 'size', 'shared_with_calendar', 'sort_order', 'created_by', 'success' ] as $field ) if ( array_key_exists( $field, $result ) ) $normalized[$field] = $result[$field];
	foreach ( [ 'file_id', 'url', 'download_url' ] as $field ) if ( array_key_exists( $field, $result ) ) $normalized[$field . '_sha256'] = hash( 'sha256', (string) $result[$field] );
	return $normalized;
}

function meeting_artifact_row_observations(): array {
	$rows = [];
	foreach ( $GLOBALS['wpdb']->artifacts as $row ) {
		$rows[] = [
			'id' => (int) $row->id, 'meeting_id' => (int) $row->meeting_id, 'group_id' => (int) $row->group_id,
			'kind' => (string) $row->kind, 'title' => (string) $row->title, 'provider' => (string) $row->provider, 'origin' => (string) $row->origin,
			'file_id_sha256' => hash( 'sha256', (string) $row->file_id ), 'file_name' => (string) ( $row->file_name ?? '' ), 'mime_type' => (string) $row->mime_type,
			'url_sha256' => hash( 'sha256', (string) ( $row->url ?? '' ) ), 'path_sha256' => hash( 'sha256', (string) ( $row->path ?? '' ) ),
			'size' => (int) $row->size, 'media_uuid_sha256' => hash( 'sha256', (string) $row->media_object_uuid ),
			'shared_with_calendar' => (int) $row->shared_with_calendar, 'sort_order' => (int) $row->sort_order,
		];
	}
	return $rows;
}

function meeting_artifact_record( string $case, mixed $result, array $extra = [] ): void {
	$api = meeting_artifact_normalized_result( $result );
	$apiHash = is_array( $result ) ? hash( 'sha256', (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) ) : '';
	$GLOBALS['meeting_artifact_cases'][$case] = [ 'result' => $api, 'api_sha256' => $apiHash, 'rows' => meeting_artifact_row_observations(), 'measurements' => meeting_artifact_measurements() ] + $extra;
}

function meeting_artifact_assert_safe_error( mixed $result, int $meetingId = 500, int $groupId = 42, ?int $artifactId = null, bool $reconciliation = true ): array {
	meeting_artifact_assert( is_wp_error( $result ), 'artifact failure was reported as success' );
	$data = $result->get_error_data();
	meeting_artifact_assert( is_array( $data ) && in_array( (int) ( $data['status'] ?? 0 ), [ 400, 404, 409, 503 ], true ), 'artifact failure omitted its bounded HTTP status' );
	if ( $meetingId > 0 ) meeting_artifact_assert( $meetingId === (int) ( $data['meeting_id'] ?? 0 ), 'artifact failure omitted its scoped meeting ID' );
	if ( $groupId > 0 ) meeting_artifact_assert( $groupId === (int) ( $data['group_id'] ?? 0 ), 'artifact failure omitted its scoped group ID' );
	if ( null !== $artifactId ) meeting_artifact_assert( $artifactId === (int) ( $data['artifact_id'] ?? 0 ), 'artifact failure omitted its known artifact ID' );
	if ( $reconciliation ) meeting_artifact_assert( true === ( $data['reconciliation_required'] ?? false ) && false === ( $data['retryable'] ?? true ), 'artifact failure omitted safe reconciliation flags' );
	$serialized = (string) wp_json_encode( [ 'message' => $result->get_error_message(), 'data' => $data ] );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture Drive', 'Private Drive fixture error.', 'private fixture registry', 'private fixture media storage', 'private-provider-diagnostic.example.test', (string) IARF_NETWORK_MEETING_STORAGE_DIR ] as $secret ) {
		meeting_artifact_assert( '' === $secret || ! str_contains( $serialized, $secret ), 'artifact error exposed a private fixture diagnostic, provider value, or local path' );
	}
	return $data;
}

function meeting_artifact_seed_row( array $overrides = [] ): object {
	$id = $GLOBALS['wpdb']->next_artifact_id++;
	$base = [
		'id' => $id, 'meeting_id' => 500, 'group_id' => 42, 'kind' => 'other', 'title' => 'Seed artifact', 'provider' => 'external',
		'origin' => 'external_link', 'file_id' => '', 'file_name' => null, 'mime_type' => '', 'url' => 'https://vendor.example.test/original', 'path' => null,
		'size' => 0, 'media_object_uuid' => '', 'shared_with_calendar' => 0, 'sort_order' => 0, 'created_by' => 77,
		'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ),
	];
	$row = (object) array_merge( $base, $overrides );
	$GLOBALS['wpdb']->artifacts[$id] = clone $row;
	return clone $row;
}

/** A real 1x1 picture, because the picture copy re-encodes stored pictures and rejects a header with no image data. */
function meeting_artifact_test_png(): string {
	return (string) base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQImWNgYGAAAAAEAAGjChXjAAAAAElFTkSuQmCC', true );
}

function meeting_artifact_upload_local( IARF_Meetings_Service $service, ?string $contents = null, string $name = 'handout.png' ): mixed {
	$file = meeting_artifact_test_file( $name, $contents ?? meeting_artifact_test_png() );
	return $service->upload_artifact( 42, 500, [ 'file' => $file ], [ 'provider' => 'local', 'kind' => 'other', 'title' => 'Private handout' ] );
}

function meeting_artifact_effects_empty(): bool {
	$effects = $GLOBALS['meeting_creation_effects'];
	return [] === $effects['calendar_calls'] && [] === $effects['activity_adds'] && [] === $effects['notifications']
		&& [] === array_filter( $effects['hooks'], static fn( array $row ): bool => 'iarf_group_meeting_changed' === $row['hook'] );
}

function meeting_artifact_run_healthy(): void {
	$observations = [];
	$service = meeting_artifact_reset();
	$wrongGroup = $service->create_artifact( 43, 500, [ 'create_google_file' => true, 'title' => 'Denied wrong scope' ] );
	meeting_artifact_assert( is_wp_error( $wrongGroup ) && 404 === meeting_creation_error_status( $wrongGroup ) && [] === $GLOBALS['meeting_creation_drive']['calls'] && [] === $GLOBALS['wpdb']->artifacts, 'wrong-group artifact request reached provider or mutated storage' );
	$GLOBALS['meeting_creation_actor'] = 61;
	$denied = $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'title' => 'Denied actor' ] );
	meeting_artifact_assert( is_wp_error( $denied ) && 403 === meeting_creation_error_status( $denied ) && [] === $GLOBALS['meeting_creation_drive']['calls'] && [] === $GLOBALS['wpdb']->artifacts, 'unauthorized artifact request reached provider or mutated storage' );
	$observations['denials'] = [ 'wrong_group' => meeting_artifact_normalized_result( $wrongGroup ), 'actor' => meeting_artifact_normalized_result( $denied ), 'drive_calls' => count( $GLOBALS['meeting_creation_drive']['calls'] ), 'artifact_rows' => count( $GLOBALS['wpdb']->artifacts ) ];

	$service = meeting_artifact_reset( [ 'gdrive_folder_id' => '', 'gdrive_parent_id' => '' ] );
	$external = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'kind' => 'minutes', 'title' => 'External minutes', 'url' => 'https://vendor.example.test/meeting/minutes' ] );
	meeting_artifact_assert( is_array( $external ) && 'external' === ( $external['provider'] ?? '' ) && 'external_link' === ( $external['origin'] ?? '' ), 'external link artifact did not preserve its public response and canonical provider/origin' );
	meeting_artifact_assert( is_array( $external ) && array_key_exists( 'calendar_warning', $external ) && null === $external['calendar_warning'], 'a document change answers calendar_warning, as null when the calendar is not affected' );
	meeting_artifact_assert( 500 === (int) $GLOBALS['wpdb']->artifacts[(int) $external['id']]->meeting_id && 42 === (int) $GLOBALS['wpdb']->artifacts[(int) $external['id']]->group_id, 'external artifact was not stored in its exact meeting/group scope' );
	meeting_artifact_record( 'external', $external );
	$observations['external'] = $GLOBALS['meeting_artifact_cases']['external'];

	$service = meeting_artifact_reset();
	$google = $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'google_type' => 'doc', 'kind' => 'agenda', 'title' => 'Shared agenda', 'shared_with_calendar' => true ] );
	meeting_artifact_assert( is_array( $google ) && 'created_google' === ( $google['origin'] ?? '' ) && 'gdrive' === ( $google['provider'] ?? '' ) && true === ( $google['shared_with_calendar'] ?? false ), 'Google-created artifact mapping or response changed' );
	meeting_artifact_assert( 1 === count( $GLOBALS['meeting_creation_drive']['files'] ) && 1 === count( $GLOBALS['wpdb']->artifacts ), 'Google create did not retain its provider resource and canonical row' );
	meeting_artifact_record( 'google_create', $google );
	$observations['google_create'] = $GLOBALS['meeting_artifact_cases']['google_create'];

	$service = meeting_artifact_reset( [ 'gdrive_folder_id' => '', 'gdrive_parent_id' => '' ] );
	$originalId = 'existing-file-fixture-01';
	$GLOBALS['meeting_creation_drive']['files'][$originalId] = (object) [ 'id' => $originalId, 'name' => 'Borrowed paper.pdf', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.example.test/file/' . $originalId ];
	$linkStart = count( $GLOBALS['meeting_creation_drive']['calls'] );
	$link = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => $originalId, 'link_existing' => true, 'kind' => 'other' ] );
	$linkCalls = array_slice( $GLOBALS['meeting_creation_drive']['calls'], $linkStart );
	$methods = array_column( $linkCalls, 'method' );
	meeting_artifact_assert( is_array( $link ) && $originalId === ( $GLOBALS['wpdb']->artifacts[(int) $link['id']]->file_id ?? '' ) && 'existing_gdrive' === ( $link['origin'] ?? '' ), 'in-place Drive link did not preserve the original file identity and origin' );
	meeting_artifact_assert( [ 'get_file_metadata' ] === $methods && isset( $GLOBALS['meeting_creation_drive']['files'][$originalId] ), 'in-place link without a meeting folder copied, created, uploaded, or replaced the provider file' );
	$observations['link_existing'] = [ 'result' => meeting_artifact_normalized_result( $link ), 'source_retained' => isset( $GLOBALS['meeting_creation_drive']['files'][$originalId] ), 'drive_methods' => $methods ];
	$GLOBALS['meeting_artifact_cases']['link_existing'] = $observations['link_existing'];
	$borrowedId = (int) $link['id'];
	$deletedLink = $service->delete_artifact( 42, 500, $borrowedId );
	meeting_artifact_assert( is_array( $deletedLink ) && ! isset( $GLOBALS['wpdb']->artifacts[$borrowedId] ) && isset( $GLOBALS['meeting_creation_drive']['files'][$originalId] ), 'deleting a borrowed Drive reference deleted its provider file or retained its primary row' );
	meeting_artifact_assert( ! in_array( 'delete_file', array_column( $GLOBALS['meeting_creation_drive']['calls'], 'method' ), true ), 'deleting a borrowed Drive reference called provider deletion' );

	$service = meeting_artifact_reset();
	$sourceId = 'selected-file-fixture-02';
	$GLOBALS['meeting_creation_drive']['files'][$sourceId] = (object) [ 'id' => $sourceId, 'name' => 'Selected paper.pdf', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.example.test/file/' . $sourceId ];
	$copy = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => $sourceId, 'title' => 'Copied paper', 'kind' => 'minutes' ] );
	meeting_artifact_assert( is_array( $copy ) && 'selected_gdrive' === ( $copy['origin'] ?? '' ) && 2 === count( $GLOBALS['meeting_creation_drive']['files'] ), 'Drive copy did not retain source and create a distinct canonical object' );
	$observations['copy'] = [ 'result' => meeting_artifact_normalized_result( $copy ), 'drive_methods' => array_column( $GLOBALS['meeting_creation_drive']['calls'], 'method' ) ];

	$service = meeting_artifact_reset();
	$sourceId = 'shortcut-target-fixture-03';
	$GLOBALS['meeting_creation_drive']['files'][$sourceId] = (object) [ 'id' => $sourceId, 'name' => 'Shortcut target.pdf', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.example.test/file/' . $sourceId ];
	$shortcut = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => $sourceId, 'create_shortcut' => true, 'kind' => 'other', 'title' => 'Reference' ] );
	meeting_artifact_assert( is_array( $shortcut ) && 'shortcut_gdrive' === ( $shortcut['origin'] ?? '' ) && 2 === count( $GLOBALS['meeting_creation_drive']['files'] ), 'Drive shortcut did not persist the new shortcut reference' );
	$observations['shortcut'] = [ 'result' => meeting_artifact_normalized_result( $shortcut ), 'drive_methods' => array_column( $GLOBALS['meeting_creation_drive']['calls'], 'method' ) ];

	$service = meeting_artifact_reset();
	$driveUpload = $service->upload_artifact( 42, 500, [ 'file' => [ 'name' => 'slides.pdf', 'tmp_name' => '/synthetic/in-memory-upload.pdf', 'size' => 17, 'type' => 'application/pdf' ] ], [ 'title' => 'Slides' ] );
	meeting_artifact_assert( is_array( $driveUpload ) && 'uploaded_gdrive' === ( $driveUpload['origin'] ?? '' ) && 'gdrive' === ( $driveUpload['provider'] ?? '' ), 'Drive upload did not retain the expected provider mapping' );
	$observations['drive_upload'] = [ 'result' => meeting_artifact_normalized_result( $driveUpload ), 'drive_methods' => array_column( $GLOBALS['meeting_creation_drive']['calls'], 'method' ) ];

	$service = meeting_artifact_reset();
	$local = meeting_artifact_upload_local( $service );
	meeting_artifact_assert( is_array( $local ) && 'local' === ( $local['provider'] ?? '' ) && 'uploaded_local' === ( $local['origin'] ?? '' ), 'local upload did not return its public artifact payload' );
	$localId = (int) $local['id']; $localRow = $GLOBALS['wpdb']->artifacts[$localId] ?? null;
	meeting_artifact_assert( is_object( $localRow ) && '' !== (string) $localRow->media_object_uuid && meeting_artifact_fixture_is_registered( $localId ), 'local source row did not have a verified ready object and exact private meeting reference' );
	$registeredObject = IARF_Media_Registry::get_object_by_uuid( $localRow->media_object_uuid );
	meeting_artifact_assert( is_array( $registeredObject ) && 'ready' === ( $registeredObject['state'] ?? '' ) && hash_equals( (string) ( $registeredObject['checksum_sha256'] ?? '' ), hash_file( 'sha256', (string) $localRow->path ) ), 'registered media object does not match the retained source bytes' );
	meeting_artifact_assert( ! empty( $GLOBALS['meeting_artifact_fixture']['job_calls'][0]['registered_at_call'] ), 'image work was not queued only after media registration was verified' );
	$beforeUpdate = clone $localRow;
	$updated = $service->update_artifact( 42, 500, $localId, [ 'title' => 'Renamed local handout' ] );
	$afterUpdate = $GLOBALS['wpdb']->artifacts[$localId];
	meeting_artifact_assert( is_array( $updated ) && 'Renamed local handout' === $afterUpdate->title && $beforeUpdate->path === $afterUpdate->path && $beforeUpdate->media_object_uuid === $afterUpdate->media_object_uuid, 'checked local metadata update changed resource identity or missed the requested title' );
	$observations['local_upload_update'] = [ 'upload' => meeting_artifact_normalized_result( $local ), 'update' => meeting_artifact_normalized_result( $updated ), 'registered' => true, 'checksum_sha256' => hash( 'sha256', (string) $registeredObject['checksum_sha256'] ), 'queue_after_registration' => true, 'row' => meeting_artifact_row_observations()[0] ];
	meeting_artifact_record( 'healthy', $updated, [ 'observations' => $observations ] );
}

function meeting_artifact_run_writes(): void {
	$observations = [];
	foreach ( [ 'false', 'zero', 'two', 'string_one', 'throw', 'invalid_id', 'stale_id', 'diagnostic_no_write', 'diagnostic' ] as $mode ) {
		$service = meeting_artifact_reset();
		$GLOBALS['wpdb']->faults['insert:wp_iarf_group_meeting_artifacts'][] = $mode;
		$result = $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'kind' => 'minutes', 'title' => 'Generated record' ] );
		$data = meeting_artifact_assert_safe_error( $result );
		meeting_artifact_assert( 'artifact_reference' === ( $data['reconciliation_stage'] ?? '' ), "artifact insert {$mode} did not identify the reference reconciliation stage" );
		meeting_artifact_assert( 1 === count( $GLOBALS['meeting_creation_drive']['files'] ), "artifact insert {$mode} discarded the already-created provider object" );
		if ( in_array( $mode, [ 'diagnostic', 'invalid_id', 'stale_id' ], true ) ) meeting_artifact_assert( 1 === count( $GLOBALS['wpdb']->artifacts ), "artifact insert {$mode} did not retain its possibly committed row" );
		else meeting_artifact_assert( 0 === count( $GLOBALS['wpdb']->artifacts ), "artifact insert {$mode} mutated the canonical row despite a no-write fault" );
		meeting_artifact_assert( meeting_artifact_effects_empty() && 0 === count( $GLOBALS['meeting_artifact_fixture']['job_calls'] ) && 0 === count( $GLOBALS['meeting_artifact_fixture']['registry']['calls'] ), "artifact insert {$mode} ran media or follow-up effects" );
		meeting_artifact_record( 'insert_' . $mode, $result );
		$observations['insert_' . $mode] = $GLOBALS['meeting_artifact_cases']['insert_' . $mode];
	}

	foreach ( [ 'throw', 'diagnostic', 'missing', 'malformed', 'wrong_scope' ] as $mode ) {
		$service = meeting_artifact_reset();
		$GLOBALS['wpdb']->after_insert = static function( Meeting_Creation_Fixture_DB $db, string $table ) use ( $mode ): bool {
			if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false;
			if ( 'throw' === $mode ) $db->read_modes['artifact'][] = [ 'throw' => true ];
			elseif ( 'diagnostic' === $mode ) $db->read_modes['artifact'][] = [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ];
			elseif ( 'missing' === $mode ) $db->read_modes['artifact'][] = [ 'result' => null ];
			elseif ( 'malformed' === $mode ) $db->read_modes['artifact'][] = [ 'result' => [ 'id' => 600 ] ];
			else $db->artifacts[600]->group_id = 43;
			return true;
		};
		$result = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://vendor.example.test/faulted' ] );
		$data = meeting_artifact_assert_safe_error( $result );
		meeting_artifact_assert( 'artifact_reference' === ( $data['reconciliation_stage'] ?? '' ) && count( $GLOBALS['wpdb']->artifacts ) === 1, "artifact readback {$mode} did not preserve its written row and reference-stage context" );
		meeting_artifact_assert( meeting_artifact_effects_empty() && 0 === count( $GLOBALS['meeting_artifact_fixture']['job_calls'] ), "artifact readback {$mode} allowed later effects" );
		meeting_artifact_record( 'create_read_' . $mode, $result );
		$observations['create_read_' . $mode] = $GLOBALS['meeting_artifact_cases']['create_read_' . $mode];
	}

	$updateModes = [ 'false', 'null', 'zero_drop', 'throw', 'two', 'string_one', 'diagnostic_no_write', 'diagnostic' ];
	foreach ( $updateModes as $mode ) {
		$service = meeting_artifact_reset();
		$row = meeting_artifact_seed_row();
		$before = clone $row;
		$GLOBALS['wpdb']->faults['update:artifact'][] = $mode;
		$result = $service->update_artifact( 42, 500, (int) $row->id, [ 'title' => 'Changed title' ] );
		$data = meeting_artifact_assert_safe_error( $result, 500, 42, (int) $row->id, 'zero_drop' !== $mode );
		if ( 'zero_drop' === $mode ) meeting_artifact_assert( 409 === (int) ( $data['status'] ?? 0 ) && false === ( $data['retryable'] ?? true ), 'dropped compare-and-save write was not classified as a checked conflict' );
		meeting_artifact_assert( isset( $GLOBALS['wpdb']->artifacts[(int) $row->id] ), "artifact update {$mode} discarded the retained canonical row" );
		if ( 'diagnostic' === $mode ) meeting_artifact_assert( 'Changed title' === $GLOBALS['wpdb']->artifacts[(int) $row->id]->title, 'after-write diagnostic did not model its committed write' );
		else meeting_artifact_assert( $before->title === $GLOBALS['wpdb']->artifacts[(int) $row->id]->title, "artifact update {$mode} fabricated a write or clobbered the row" );
		if ( 'zero_drop' !== $mode ) meeting_artifact_assert( isset( $data['reconciliation_required'] ) && false === $data['retryable'], "artifact update {$mode} omitted its no-retry outcome" );
		meeting_artifact_record( 'update_' . $mode, $result ); $observations['update_' . $mode] = $GLOBALS['meeting_artifact_cases']['update_' . $mode];
	}

	$service = meeting_artifact_reset();
	$GLOBALS['meeting_creation_drive_modes']['create_google_file'][] = 'malformed_id';
	$badProvider = $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'kind' => 'minutes', 'title' => 'Invalid remote ID' ] );
	$badProviderData = meeting_artifact_assert_safe_error( $badProvider, 500, 42, null, false );
	meeting_artifact_assert( 'artifact_provider' === ( $badProviderData['reconciliation_stage'] ?? '' ) && ! array_key_exists( 'file_id', $badProviderData ) && 1 === count( $GLOBALS['meeting_creation_drive']['files'] ) && [] === $GLOBALS['wpdb']->artifacts, 'malformed provider ID was persisted, leaked, or lost its retained provider reconciliation context' );
	$observations['malformed_provider_id'] = [ 'result' => meeting_artifact_normalized_result( $badProvider ), 'remote_objects_retained' => count( $GLOBALS['meeting_creation_drive']['files'] ), 'artifact_rows' => count( $GLOBALS['wpdb']->artifacts ) ];

	$service = meeting_artifact_reset();
	$row = meeting_artifact_seed_row();
	$result = $service->update_artifact( 42, 500, (int) $row->id, [ 'title' => 'Seed artifact' ] );
	meeting_artifact_assert( is_array( $result ) && 'Seed artifact' === $result['title'] && 0 === $GLOBALS['wpdb']->updates[array_key_last( $GLOBALS['wpdb']->updates )]['result'], 'matched zero-row no-op update was not accepted after an exact readback' );
	meeting_artifact_record( 'update_matching_zero', $result ); $observations['update_matching_zero'] = $GLOBALS['meeting_artifact_cases']['update_matching_zero'];

	foreach ( [ 'case_change', 'null_to_empty', 'read_fault' ] as $mode ) {
		$service = meeting_artifact_reset();
		$initial = meeting_artifact_seed_row( 'case_change' === $mode ? [ 'provider' => 'gdrive', 'origin' => 'existing_gdrive', 'file_id' => 'FileID', 'file_name' => 'Paper.pdf', 'mime_type' => 'application/pdf', 'url' => 'https://drive.example.test/file/FileID' ] : ( 'null_to_empty' === $mode ? [ 'provider' => 'gdrive', 'origin' => 'existing_gdrive', 'file_id' => 'NullFile', 'file_name' => 'Paper.pdf', 'mime_type' => 'application/pdf', 'url' => null ] : [] ) );
		if ( 'read_fault' === $mode ) {
			$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table ) use ( $initial ): bool { if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false; $db->read_modes['artifact'][] = [ 'throw' => true ]; return true; };
		} else {
			$GLOBALS['wpdb']->before_update = static function( Meeting_Creation_Fixture_DB $db, string $table ) use ( $initial, $mode ): bool {
				if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false;
				if ( 'case_change' === $mode ) $db->artifacts[(int) $initial->id]->file_id = 'fileid';
				else $db->artifacts[(int) $initial->id]->path = '';
				return true;
			};
		}
		$result = $service->update_artifact( 42, 500, (int) $initial->id, [ 'title' => 'Winner must remain' ] );
	$data = meeting_artifact_assert_safe_error( $result, 500, 42, (int) $initial->id, 'read_fault' === $mode );
		if ( 'read_fault' !== $mode ) meeting_artifact_assert( 409 === (int) ( $data['status'] ?? 0 ) && false === ( $data['retryable'] ?? true ), "concurrent {$mode} resource change was not reported as a checked conflict" );
		$winner = $GLOBALS['wpdb']->artifacts[(int) $initial->id];
		if ( 'case_change' === $mode ) meeting_artifact_assert( 'fileid' === $winner->file_id && 'Seed artifact' === $winner->title, 'binary case-only resource identity race was clobbered' );
		elseif ( 'null_to_empty' === $mode ) meeting_artifact_assert( '' === $winner->path && 'Seed artifact' === $winner->title, 'NULL-to-empty resource identity race was clobbered' );
		else meeting_artifact_assert( 'Winner must remain' === $winner->title, 'postwrite readback fault did not retain the actual primary write' );
		$update = $GLOBALS['wpdb']->updates[array_key_last( $GLOBALS['wpdb']->updates )];
		foreach ( [ 'id', 'meeting_id', 'group_id', 'provider', 'origin', 'file_id', 'path', 'media_object_uuid', 'updated_at' ] as $field ) meeting_artifact_assert( array_key_exists( $field, $update['where'] ), "artifact compare-and-save omitted actual predicate {$field}" );
		meeting_artifact_record( 'update_' . $mode, $result ); $observations['update_' . $mode] = $GLOBALS['meeting_artifact_cases']['update_' . $mode];
	}

	$fixture = __DIR__ . '/meeting_creation_agenda_test.php';
	$pipes = [];
	$process = proc_open( [ PHP_BINARY, $fixture, '--case=external' ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, dirname( __DIR__ ) );
	meeting_artifact_assert( is_resource( $process ), 'isolated initial external artifact SQL fixture did not start' );
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
	$exit = proc_close( $process );
	meeting_artifact_assert( 0 === $exit, 'isolated initial external artifact SQL fixture failed: ' . trim( (string) $stderr ) );
	$report = json_decode( (string) $stdout, true );
	meeting_artifact_assert( is_array( $report ) && true === ( $report['passed'] ?? false ) && (int) ( $report['assertions'] ?? 0 ) > 0 && 'external' === ( $report['case'] ?? '' ), 'isolated external artifact SQL fixture omitted its passing assertion report' );
	$GLOBALS['meeting_artifact_cases']['initial_artifact_failure'] = $report;
	$observations['initial_artifact_failure'] = $report;
	$GLOBALS['meeting_artifact_cases']['writes'] = [ 'observations' => $observations, 'measurements' => meeting_artifact_measurements() ];
}

function meeting_artifact_seed_registered_local( IARF_Meetings_Service $service ): array {
	$result = meeting_artifact_upload_local( $service );
	meeting_artifact_assert( is_array( $result ), 'local setup upload failed before the selected delete/media control' );
	$id = (int) $result['id']; $row = $GLOBALS['wpdb']->artifacts[$id] ?? null;
	meeting_artifact_assert( is_object( $row ) && meeting_artifact_fixture_is_registered( $id ), 'local setup did not complete canonical registration' );
	return [ $result, clone $row ];
}

function meeting_artifact_run_delete(): void {
	$observations = [];
	foreach ( [ 'false', 'zero_drop', 'throw', 'two', 'string_one', 'diagnostic_no_write', 'diagnostic' ] as $mode ) {
		$service = meeting_artifact_reset(); [ $upload, $row ] = meeting_artifact_seed_registered_local( $service );
		$path = (string) $row->path; $uuid = (string) $row->media_object_uuid; $object = IARF_Media_Registry::get_object_by_uuid( $uuid ); $referencesBefore = IARF_Media_Registry::get_references( $object['id'] );
		$GLOBALS['meeting_artifact_fixture']['jobs'][(int) $row->id] = [ 'reason' => 'fixture' ];
		$callsBeforeDelete = count( $GLOBALS['meeting_artifact_fixture']['job_calls'] );
		$GLOBALS['wpdb']->faults['delete:artifact'][] = $mode;
		$result = $service->delete_artifact( 42, 500, (int) $row->id );
		$data = meeting_artifact_assert_safe_error( $result, 500, 42, (int) $row->id, 'zero_drop' !== $mode );
		if ( 'zero_drop' === $mode ) meeting_artifact_assert( 409 === (int) ( $data['status'] ?? 0 ) && false === ( $data['retryable'] ?? true ), 'dropped delete with a retained row was not classified as a conflict' );
		meeting_artifact_assert( is_file( $path ) && is_array( IARF_Media_Registry::get_object_by_uuid( $uuid ) ) && $referencesBefore === IARF_Media_Registry::get_references( $object['id'] ), "failed artifact deletion {$mode} removed retained media bytes, registry object, or reference" );
		meeting_artifact_assert( isset( $GLOBALS['meeting_artifact_fixture']['jobs'][(int) $row->id] ) && $callsBeforeDelete === count( $GLOBALS['meeting_artifact_fixture']['job_calls'] ), "failed artifact deletion {$mode} cleaned or canceled queued work" );
		if ( 'diagnostic' === $mode ) meeting_artifact_assert( ! isset( $GLOBALS['wpdb']->artifacts[(int) $row->id] ), 'after-delete diagnostic did not model a committed primary delete' );
		else meeting_artifact_assert( isset( $GLOBALS['wpdb']->artifacts[(int) $row->id] ), "artifact deletion {$mode} mutated the primary row despite a no-delete outcome" );
		meeting_artifact_record( 'delete_' . $mode, $result ); $observations['delete_' . $mode] = $GLOBALS['meeting_artifact_cases']['delete_' . $mode];
	}

	foreach ( [ 'throw' => [ 'throw' => true ], 'diagnostic' => [ 'result' => null, 'error' => 'private fixture SQL diagnostic' ] ] as $mode => $readFault ) {
		$service = meeting_artifact_reset(); [ $upload, $row ] = meeting_artifact_seed_registered_local( $service ); $rowId = (int) $row->id; $path = (string) $row->path; $uuid = (string) $row->media_object_uuid;
		$object = IARF_Media_Registry::get_object_by_uuid( $uuid ); $referencesBefore = IARF_Media_Registry::get_references( $object['id'] );
		$GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] = [ 'reason' => 'fixture' ];
		$callsBeforeDelete = count( $GLOBALS['meeting_artifact_fixture']['job_calls'] );
		$GLOBALS['wpdb']->before_delete = static function( Meeting_Creation_Fixture_DB $db, string $table ) use ( $readFault ): bool {
			if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false;
			$db->read_modes['artifact'][] = $readFault;
			return true;
		};
		$result = $service->delete_artifact( 42, 500, $rowId );
		$data = meeting_artifact_assert_safe_error( $result, 500, 42, $rowId, true );
		meeting_artifact_assert( 503 === (int) ( $data['status'] ?? 0 ) && 'artifact_reference' === ( $data['reconciliation_stage'] ?? '' ), "post-delete {$mode} readback did not retain the checked-reference error context" );
		meeting_artifact_assert( ! isset( $GLOBALS['wpdb']->artifacts[$rowId] ) && is_file( $path ) && $referencesBefore === IARF_Media_Registry::get_references( $object['id'] ), "post-delete {$mode} readback incorrectly cleaned source bytes or registry references" );
		meeting_artifact_assert( isset( $GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] ) && $callsBeforeDelete === count( $GLOBALS['meeting_artifact_fixture']['job_calls'] ), "post-delete {$mode} readback canceled queued work before deletion was verified" );
		meeting_artifact_record( 'delete_readback_' . $mode, $result ); $observations['delete_readback_' . $mode] = $GLOBALS['meeting_artifact_cases']['delete_readback_' . $mode];
	}

	foreach ( [ 'delete_all_references_false', 'stale_orphan_state' ] as $mode ) {
		$service = meeting_artifact_reset(); [ $upload, $row ] = meeting_artifact_seed_registered_local( $service ); $rowId = (int) $row->id; $path = (string) $row->path; $uuid = (string) $row->media_object_uuid;
		$object = IARF_Media_Registry::get_object_by_uuid( $uuid ); $referencesBefore = IARF_Media_Registry::get_references( $object['id'] );
		$derivativeDir = meeting_artifact_test_path( 'work/meeting-artifacts/artifact-' . $rowId );
		if ( ! is_dir( $derivativeDir ) && ! mkdir( $derivativeDir, 0700, true ) && ! is_dir( $derivativeDir ) ) throw new RuntimeException( 'Could not create the derivative cleanup fixture directory.' );
		$derivativePath = $derivativeDir . '/retained-derivative.bin';
		if ( false === file_put_contents( $derivativePath, 'fixture derivative bytes' ) ) throw new RuntimeException( 'Could not create the derivative cleanup fixture file.' );
		$GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] = [ 'reason' => 'fixture' ];
		if ( 'delete_all_references_false' === $mode ) $GLOBALS['meeting_artifact_fixture']['registry_modes']['delete_all_references'][] = 'false';
		else $GLOBALS['meeting_artifact_fixture']['registry_modes']['update_object'][] = 'stale_orphan';
		$result = $service->delete_artifact( 42, 500, $rowId );
		$data = meeting_artifact_assert_safe_error( $result, 500, 42, $rowId, true );
		meeting_artifact_assert( 'meeting_artifact_cleanup_failed' === $result->get_error_code() && 503 === (int) ( $data['status'] ?? 0 ) && 'artifact_cleanup' === ( $data['reconciliation_stage'] ?? '' ) && true === ( $data['primary_deleted'] ?? false ), "{$mode} did not report cleanup failure after confirmed primary deletion" );
		meeting_artifact_assert( ! isset( $GLOBALS['wpdb']->artifacts[$rowId] ) && is_file( $path ) && is_file( $derivativePath ), "{$mode} removed local source or derivative files after cleanup failed" );
		$objectAfter = IARF_Media_Registry::get_object_by_uuid( $uuid );
		meeting_artifact_assert( is_array( $objectAfter ) && 'ready' === ( $objectAfter['state'] ?? '' ), "{$mode} falsely marked a cleanup failure as a completed orphan transition" );
		if ( 'delete_all_references_false' === $mode ) meeting_artifact_assert( $referencesBefore === IARF_Media_Registry::get_references( $object['id'] ), 'failed registry reference deletion changed the stored reference set' );
		else meeting_artifact_assert( [] === IARF_Media_Registry::get_references( $object['id'] ), 'stale orphan-state readback did not preserve the actually detached reference state' );
		$cancels = array_values( array_filter( $GLOBALS['meeting_artifact_fixture']['job_calls'], static fn( array $call ): bool => 'cancel' === $call['method'] ) );
		meeting_artifact_assert( true === ( $cancels[0]['row_absent'] ?? false ), "{$mode} began cleanup before canonical row absence was verified" );
		meeting_artifact_record( 'delete_cleanup_' . $mode, $result ); $observations['delete_cleanup_' . $mode] = $GLOBALS['meeting_artifact_cases']['delete_cleanup_' . $mode];
	}

	$service = meeting_artifact_reset(); [ $upload, $row ] = meeting_artifact_seed_registered_local( $service ); $rowId = (int) $row->id;
	$sourceBytes = file_get_contents( (string) $row->path );
	if ( ! is_string( $sourceBytes ) ) throw new RuntimeException( 'Could not read the source bytes for the protected-path control.' );
	$outside = meeting_artifact_test_protected_file( $sourceBytes );
	$GLOBALS['wpdb']->artifacts[$rowId]->path = $outside['path'];
	$result = $service->delete_artifact( 42, 500, $rowId );
	$data = meeting_artifact_assert_safe_error( $result, 500, 42, $rowId, true );
	meeting_artifact_assert( 'meeting_artifact_cleanup_failed' === $result->get_error_code() && 'artifact_cleanup' === ( $data['reconciliation_stage'] ?? '' ) && true === ( $data['primary_deleted'] ?? false ), 'outside-storage source deletion did not report a safe cleanup failure after primary deletion' );
	meeting_artifact_assert( ! isset( $GLOBALS['wpdb']->artifacts[$rowId] ) && is_file( $outside['path'] ) && hash_file( 'sha256', $outside['path'] ) === $outside['sha256'], 'unsafe external local path was deleted or its bytes changed' );
	meeting_artifact_record( 'delete_outside_storage', $result ); $observations['delete_outside_storage'] = $GLOBALS['meeting_artifact_cases']['delete_outside_storage'];

	$service = meeting_artifact_reset(); [ $upload, $row ] = meeting_artifact_seed_registered_local( $service ); $rowId = (int) $row->id; $path = (string) $row->path;
	$GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] = [ 'reason' => 'fixture' ];
	$callsBeforeDelete = count( $GLOBALS['meeting_artifact_fixture']['job_calls'] );
	$GLOBALS['wpdb']->before_delete = static function( Meeting_Creation_Fixture_DB $db, string $table ): bool { if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false; $db->artifacts[600]->group_id = 43; return true; };
	$moved = $service->delete_artifact( 42, 500, $rowId );
	$movedData = meeting_artifact_assert_safe_error( $moved, 500, 42, $rowId, false );
	meeting_artifact_assert( 409 === (int) ( $movedData['status'] ?? 0 ) && false === ( $movedData['retryable'] ?? true ), 'scope-moved artifact was not classified as a verified delete conflict' );
	meeting_artifact_assert( 43 === (int) $GLOBALS['wpdb']->artifacts[$rowId]->group_id && is_file( $path ) && isset( $GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] ) && $callsBeforeDelete === count( $GLOBALS['meeting_artifact_fixture']['job_calls'] ), 'moved-scope row was treated as deleted or its resources were cleaned up' );
	meeting_artifact_record( 'delete_moved_scope', $moved ); $observations['delete_moved_scope'] = $GLOBALS['meeting_artifact_cases']['delete_moved_scope'];

	$service = meeting_artifact_reset(); [ $upload, $row ] = meeting_artifact_seed_registered_local( $service ); $rowId = (int) $row->id; $path = (string) $row->path; $uuid = (string) $row->media_object_uuid;
	$GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] = [ 'reason' => 'fixture' ];
	$deleted = $service->delete_artifact( 42, 500, $rowId );
	$orphan = IARF_Media_Registry::get_object_by_uuid( $uuid );
	meeting_artifact_assert( is_array( $deleted ) && ! isset( $GLOBALS['wpdb']->artifacts[$rowId] ) && ! file_exists( $path ), 'verified artifact deletion did not remove the canonical row and safe local source' );
	meeting_artifact_assert( is_array( $orphan ) && 'orphaned' === ( $orphan['state'] ?? '' ) && [] === IARF_Media_Registry::get_references( $orphan['id'] ), 'verified primary deletion did not orphan and detach the registered media object' );
	$cancels = array_values( array_filter( $GLOBALS['meeting_artifact_fixture']['job_calls'], static fn( array $call ): bool => 'cancel' === $call['method'] ) );
	meeting_artifact_assert( ! isset( $GLOBALS['meeting_artifact_fixture']['jobs'][$rowId] ) && true === ( $cancels[0]['row_absent'] ?? false ), 'cleanup ran before checked primary absence or left derivative work queued' );
	meeting_artifact_record( 'delete_success', $deleted ); $observations['delete_success'] = $GLOBALS['meeting_artifact_cases']['delete_success'];
	$GLOBALS['meeting_artifact_cases']['delete'] = [ 'observations' => $observations, 'measurements' => meeting_artifact_measurements() ];
}

function meeting_artifact_run_agenda(): void {
	$fixture = __DIR__ . '/meeting_creation_agenda_test.php';
	$pipes = [];
	$process = proc_open( [ PHP_BINARY, $fixture, '--case=agenda' ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes, dirname( __DIR__ ) );
	meeting_artifact_assert( is_resource( $process ), 'isolated initial agenda SQL fixture did not start' );
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
	$exit = proc_close( $process );
	meeting_artifact_assert( 0 === $exit, 'isolated initial agenda SQL fixture failed: ' . trim( (string) $stderr ) );
	$report = json_decode( (string) $stdout, true );
	meeting_artifact_assert( is_array( $report ) && true === ( $report['passed'] ?? false ) && (int) ( $report['assertions'] ?? 0 ) > 0, 'isolated agenda SQL fixture omitted its passing assertion report' );
	$GLOBALS['meeting_artifact_cases']['agenda'] = [ 'observations' => array_merge( $report['observations'], [ 'initial_creation_sql' => $report ] ) ];
}

function meeting_artifact_run_media(): void {
	$observations = [];
	foreach ( [ 'changed_id', 'fractional_bytes', 'reference_error', 'artifact_bind_write_failure', 'reference_wrong_scope', 'final_object_null', 'final_object_stale' ] as $mode ) {
		$service = meeting_artifact_reset();
		if ( 'changed_id' === $mode ) $GLOBALS['meeting_artifact_fixture']['registry_modes']['update_object'][] = 'changed_id';
		if ( 'fractional_bytes' === $mode ) $GLOBALS['meeting_artifact_fixture']['driver']['mode'] = 'fractional_bytes';
		if ( 'reference_error' === $mode ) $GLOBALS['meeting_artifact_fixture']['registry_modes']['upsert_reference'][] = 'error';
		if ( 'artifact_bind_write_failure' === $mode ) $GLOBALS['wpdb']->faults['update:artifact'][] = 'false';
		if ( 'reference_wrong_scope' === $mode ) $GLOBALS['meeting_artifact_fixture']['registry_modes']['get_references'][] = 'wrong_scope';
		if ( 'final_object_null' === $mode ) $GLOBALS['meeting_artifact_fixture']['registry_modes']['get_object'][] = 'null';
		if ( 'final_object_stale' === $mode ) $GLOBALS['meeting_artifact_fixture']['registry_modes']['get_object'][] = 'stale';
		$result = meeting_artifact_upload_local( $service );
		$data = meeting_artifact_assert_safe_error( $result );
		meeting_artifact_assert( 'artifact_media' === ( $data['reconciliation_stage'] ?? '' ) && true === ( $data['reconciliation_required'] ?? false ), "local media {$mode} did not return its durable upload reconciliation context" );
		meeting_artifact_assert( 1 === count( $GLOBALS['wpdb']->artifacts ) && is_file( (string) $GLOBALS['wpdb']->artifacts[600]->path ), "local media {$mode} discarded the canonical row or retained source bytes" );
		meeting_artifact_assert( [] === $GLOBALS['meeting_artifact_fixture']['job_calls'], "local media {$mode} queued derivative work before verified registration" );
		if ( 'artifact_bind_write_failure' === $mode ) meeting_artifact_assert( 0 === count( $GLOBALS['meeting_artifact_fixture']['driver']['calls'] ) && count( $GLOBALS['meeting_artifact_fixture']['registry']['objects'] ) === 1, 'failed UUID bind transferred the source or discarded the prepared object' );
		if ( 'reference_error' === $mode ) meeting_artifact_assert( count( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ) === 1 && 0 === count( $GLOBALS['meeting_artifact_fixture']['registry']['references'] ), 'failed reference verification removed retained canonical bytes or invented a reference' );
		if ( 'fractional_bytes' === $mode ) meeting_artifact_assert( count( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ) === 1 && 0 === count( $GLOBALS['meeting_artifact_fixture']['registry']['references'] ), 'invalid provider byte count was accepted or retained media was cleaned up' );
		if ( 'changed_id' === $mode ) meeting_artifact_assert( count( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ) === 1 && 0 === count( $GLOBALS['meeting_artifact_fixture']['registry']['references'] ), 'mismatched registry object ID was accepted or source object was discarded' );
		if ( in_array( $mode, [ 'reference_wrong_scope', 'final_object_null', 'final_object_stale' ], true ) ) meeting_artifact_assert( 1 === count( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ) && 1 === count( $GLOBALS['meeting_artifact_fixture']['registry']['objects'] ) && 1 === count( $GLOBALS['meeting_artifact_fixture']['registry']['references'] ), "{$mode} discarded persisted bytes, registry object or reference after failed readback" );
		meeting_artifact_record( 'media_' . $mode, $result ); $observations[$mode] = $GLOBALS['meeting_artifact_cases']['media_' . $mode];
	}

	$service = meeting_artifact_reset();
	$GLOBALS['meeting_artifact_fixture']['registry_modes']['upsert_reference'][] = 'error';
	$failed = meeting_artifact_upload_local( $service );
	$failedData = meeting_artifact_assert_safe_error( $failed );
	$artifactId = (int) ( $failedData['artifact_id'] ?? 0 ); $row = $GLOBALS['wpdb']->artifacts[$artifactId] ?? null;
	meeting_artifact_assert( $artifactId > 0 && is_object( $row ) && '' !== $row->media_object_uuid && isset( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ), 'failed first registration did not retain its known row, UUID, and uploaded bytes' );
	$objectsBeforeRecovery = count( $GLOBALS['meeting_artifact_fixture']['registry']['objects'] );
	$putsBefore = count( array_filter( $GLOBALS['meeting_artifact_fixture']['driver']['calls'], static fn( array $call ): bool => 'put' === $call['method'] ) );
	$GLOBALS['meeting_artifact_fixture']['registry_modes']['upsert_reference'][] = 'normal';
	$recovered = IARF_Meeting_Artifact_Media_Service::register_local_artifact( $artifactId );
	meeting_artifact_assert( is_array( $recovered ) && 'ready' === ( $recovered['state'] ?? '' ) && meeting_artifact_fixture_is_registered( $artifactId ), 'retry did not complete checked registration for the retained local upload' );
	$putsAfter = count( array_filter( $GLOBALS['meeting_artifact_fixture']['driver']['calls'], static fn( array $call ): bool => 'put' === $call['method'] ) );
	meeting_artifact_assert( $putsAfter === $putsBefore, 'registration retry duplicated transfer of already-retained object bytes' );
	meeting_artifact_assert( 1 === $objectsBeforeRecovery && $objectsBeforeRecovery === count( $GLOBALS['meeting_artifact_fixture']['registry']['objects'] ), 'registration recovery created a duplicate media object for the same retained artifact UUID' );
	$observations['registration_recovery'] = [ 'first_error' => meeting_artifact_normalized_result( $failed ), 'recovered_state' => $recovered['state'], 'put_calls_before' => $putsBefore, 'put_calls_after' => $putsAfter, 'row' => meeting_artifact_row_observations()[0] ];
	$GLOBALS['meeting_artifact_cases']['media'] = [ 'observations' => $observations, 'measurements' => meeting_artifact_measurements() ];
}

function meeting_artifact_run_flags(): void {
	$stored = static fn( IARF_Meetings_Service $service, $result ): object => $GLOBALS['wpdb']->artifacts[ (int) $result['id'] ];

	$service = meeting_artifact_reset();
	$drive_upload = static fn( array $params ): mixed => $service->upload_artifact( 42, 500, [ 'file' => [ 'name' => 'minutes.pdf', 'tmp_name' => '/synthetic/in-memory-minutes.pdf', 'size' => 17, 'type' => 'application/pdf' ] ], $params );
	$unticked = $drive_upload( [ 'title' => 'Minutes', 'shared_with_calendar' => 'false' ] );
	meeting_artifact_assert( is_array( $unticked ) && 0 === (int) $stored( $service, $unticked )->shared_with_calendar, 'an unticked upload (sent as the text false) was stored as shared with the calendar' );

	$service = meeting_artifact_reset();
	$drive_upload = static fn( array $params ): mixed => $service->upload_artifact( 42, 500, [ 'file' => [ 'name' => 'minutes.pdf', 'tmp_name' => '/synthetic/in-memory-minutes.pdf', 'size' => 17, 'type' => 'application/pdf' ] ], $params );
	$ticked = $drive_upload( [ 'title' => 'Minutes', 'shared_with_calendar' => 'true' ] );
	meeting_artifact_assert( is_array( $ticked ) && 1 === (int) $stored( $service, $ticked )->shared_with_calendar, 'a ticked upload (sent as the text true) was not stored as shared with the calendar' );

	$service = meeting_artifact_reset();
	$drive_upload = static fn( array $params ): mixed => $service->upload_artifact( 42, 500, [ 'file' => [ 'name' => 'minutes.pdf', 'tmp_name' => '/synthetic/in-memory-minutes.pdf', 'size' => 17, 'type' => 'application/pdf' ] ], $params );
	$untitled = $drive_upload( [ 'title' => '', 'shared_with_calendar' => 'false' ] );
	meeting_artifact_assert( is_array( $untitled ) && 'minutes.pdf' === $stored( $service, $untitled )->title, 'an upload without a title was not named after its file' );

	$service = meeting_artifact_reset();
	$drive_upload = static fn( array $params ): mixed => $service->upload_artifact( 42, 500, [ 'file' => [ 'name' => 'minutes.pdf', 'tmp_name' => '/synthetic/in-memory-minutes.pdf', 'size' => 17, 'type' => 'application/pdf' ] ], $params );
	$blank = $drive_upload( [ 'title' => "   \t", 'shared_with_calendar' => false ] );
	meeting_artifact_assert( is_array( $blank ) && 'minutes.pdf' === $stored( $service, $blank )->title && 0 === (int) $stored( $service, $blank )->shared_with_calendar, 'a blank title or a boolean false flag was not handled' );

	$service = meeting_artifact_reset();
	$source_id = 'flags-copy-source-04';
	$GLOBALS['meeting_creation_drive']['files'][ $source_id ] = (object) [ 'id' => $source_id, 'name' => 'Board paper.pdf', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.example.test/file/' . $source_id ];
	$copied = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => $source_id, 'kind' => 'minutes', 'shared_with_calendar' => 'false' ] );
	meeting_artifact_assert( is_array( $copied ) && 0 === (int) $stored( $service, $copied )->shared_with_calendar, 'a Drive copy sent with an unticked flag was stored as shared with the calendar' );
	meeting_artifact_assert( 'Board paper.pdf' === $stored( $service, $copied )->title, 'a Drive copy without a title was not named after the Drive file' );

	$service = meeting_artifact_reset();
	$external = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'kind' => 'agenda', 'title' => '', 'url' => 'https://vendor.example.test/meeting/agenda', 'shared_with_calendar' => 'true' ] );
	meeting_artifact_assert( is_array( $external ) && 'Agenda' === $stored( $service, $external )->title && 1 === (int) $stored( $service, $external )->shared_with_calendar, 'an external link without a title did not fall back to its kind' );

	$service = meeting_artifact_reset();
	$shared = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'kind' => 'minutes', 'title' => 'Shared minutes', 'url' => 'https://vendor.example.test/meeting/minutes', 'shared_with_calendar' => true ] );
	$cleared = $service->update_artifact( 42, 500, (int) $shared['id'], [ 'shared_with_calendar' => 'false' ] );
	meeting_artifact_assert( is_array( $cleared ) && 0 === (int) $stored( $service, $cleared )->shared_with_calendar, 'an update sent as the text false kept the artifact shared with the calendar' );

	$GLOBALS['meeting_artifact_type_shares'] = [ 'recording' ];
	$link = static fn( array $more ): array => [ 'provider' => 'external', 'title' => 'Link', 'url' => 'https://vendor.example.test/meeting/link' ] + $more;
	foreach ( [ [ [ 'kind' => 'recording' ], 1 ], [ [ 'kind' => 'minutes' ], 0 ], [ [], 0 ], [ [ 'kind' => 'recording', 'shared_with_calendar' => false ], 0 ] ] as [ $sent, $expected ] ) {
		$service = meeting_artifact_reset();
		$result = $service->create_artifact( 42, 500, $link( $sent ) );
		meeting_artifact_assert( is_array( $result ) && $expected === (int) $stored( $service, $result )->shared_with_calendar, 'the meeting type did not decide where the request says nothing, or decided over it' );
	}
	$by_type = $drive_upload( [ 'title' => 'Recording', 'kind' => 'recording' ] );
	meeting_artifact_assert( is_array( $by_type ) && 1 === (int) $stored( $service, $by_type )->shared_with_calendar, 'an upload did not follow the meeting type' );
	unset( $GLOBALS['meeting_artifact_type_shares'] );
	meeting_artifact_record( 'flags', $cleared );
}

function meeting_artifact_run_scope(): void {
	$refused = static fn( mixed $result ): bool => is_wp_error( $result ) && 'gdrive_object_unavailable' === $result->get_error_code();
	$methods = static fn(): array => array_column( $GLOBALS['meeting_creation_drive']['calls'], 'method' );
	$foreign = static function(): void {
		$GLOBALS['meeting_creation_drive']['outside']['foreign-source-05'] = true;
		$GLOBALS['meeting_creation_drive']['files']['foreign-source-05'] = (object) [ 'id' => 'foreign-source-05', 'name' => 'Trustee paper.pdf', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.example.test/file/foreign-source-05' ];
	};
	$inside = static function(): void {
		$GLOBALS['meeting_creation_drive']['files']['inside-source-07'] = (object) [ 'id' => 'inside-source-07', 'name' => 'Board paper.pdf', 'mimeType' => 'application/pdf', 'webViewLink' => 'https://drive.example.test/file/inside-source-07' ];
	};

	$service = meeting_artifact_reset(); $foreign();
	$copy = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => 'foreign-source-05', 'kind' => 'minutes', 'title' => 'Copied paper' ] );
	meeting_artifact_assert( $refused( $copy ) && [] === $methods(), 'a copy of a Drive file outside the group was attempted' );

	$service = meeting_artifact_reset(); $foreign();
	$link = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => 'foreign-source-05', 'link_existing' => true, 'kind' => 'minutes' ] );
	meeting_artifact_assert( $refused( $link ) && [] === $methods(), 'a reference to a Drive file outside the group read its metadata' );

	$service = meeting_artifact_reset(); $foreign();
	$shortcut = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => 'foreign-source-05', 'create_shortcut' => true, 'kind' => 'other', 'title' => 'Reference' ] );
	meeting_artifact_assert( $refused( $shortcut ) && [] === $methods(), 'a shortcut to a Drive file outside the group was created' );

	$service = meeting_artifact_reset(); $inside();
	$GLOBALS['wpdb']->meetings[500]->gdrive_folder_id = 'outside-folder-06';
	$GLOBALS['meeting_creation_drive']['outside']['outside-folder-06'] = true;
	$intoOutside = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => 'inside-source-07', 'kind' => 'minutes', 'title' => 'Copied paper' ] );
	meeting_artifact_assert( $refused( $intoOutside ) && [] === $methods(), 'a copy was made into a Drive folder outside the group' );

	$service = meeting_artifact_reset();
	$GLOBALS['wpdb']->meetings[500]->gdrive_folder_id = 'outside-folder-06';
	$GLOBALS['meeting_creation_drive']['outside']['outside-folder-06'] = true;
	$uploadOutside = $service->upload_artifact( 42, 500, [ 'file' => [ 'name' => 'minutes.pdf', 'tmp_name' => '/synthetic/in-memory-minutes.pdf', 'size' => 17, 'type' => 'application/pdf' ] ], [ 'title' => 'Minutes' ] );
	meeting_artifact_assert( $refused( $uploadOutside ) && [] === $methods(), 'a file was uploaded into a Drive folder outside the group' );

	$service = meeting_artifact_reset(); $inside();
	$copied = $service->create_artifact( 42, 500, [ 'gdrive_file_id' => 'inside-source-07', 'kind' => 'minutes', 'title' => 'Copied paper' ] );
	meeting_artifact_assert( is_array( $copied ) && in_array( 'copy_file', $methods(), true ), 'a file inside the group could not be copied into the meeting folder' );
	meeting_artifact_record( 'scope', $copied );
}

function meeting_artifact_run_case( string $case ): void {
	$groups = [ 'healthy' => 'meeting_artifact_run_healthy', 'writes' => 'meeting_artifact_run_writes', 'delete' => 'meeting_artifact_run_delete', 'agenda' => 'meeting_artifact_run_agenda', 'media' => 'meeting_artifact_run_media', 'flags' => 'meeting_artifact_run_flags', 'scope' => 'meeting_artifact_run_scope' ];
	if ( ! in_array( $case, array_merge( [ 'all' ], array_keys( $groups ) ), true ) ) throw new RuntimeException( 'Unsupported artifact command fixture selector: ' . $case );
	$GLOBALS['meeting_creation_assertions'] = 0; $GLOBALS['meeting_artifact_cases'] = [];
	foreach ( $groups as $name => $function ) if ( 'all' === $case || $case === $name ) $function();
}

if ( ! defined( 'IARF_MEETING_ARTIFACT_FIXTURE_LIBRARY_ONLY' ) ) {
	try {
		meeting_artifact_run_case( $artifactCase );
		$report = [ 'fixture' => 'meeting_artifact_command_persistence', 'root_sha256' => hash( 'sha256', $artifactRoot ), 'case' => $artifactCase, 'assertions' => $GLOBALS['meeting_creation_assertions'], 'cases' => $GLOBALS['meeting_artifact_cases'] ];
		echo wp_json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
	} catch ( Throwable $throwable ) {
		$artifactSnapshot = [];
		if ( isset( $GLOBALS['wpdb']->artifacts ) && is_array( $GLOBALS['wpdb']->artifacts ) ) {
			foreach ( $GLOBALS['wpdb']->artifacts as $id => $row ) {
				$path = is_object( $row ) && is_string( $row->path ?? null ) ? $row->path : '';
				$artifactSnapshot[] = [ 'id' => (int) ( $row->id ?? $id ), 'source_file_exists' => '' !== $path && is_file( $path ) ];
			}
		}
		try { $measurements = meeting_artifact_measurements(); } catch ( Throwable $ignored ) { $measurements = []; }
		$partial = [ 'fixture' => 'meeting_artifact_command_persistence', 'case' => $artifactCase, 'assertions' => $GLOBALS['meeting_creation_assertions'] ?? 0, 'cases' => $GLOBALS['meeting_artifact_cases'] ?? [], 'failure_snapshot' => [ 'measurements' => $measurements, 'artifacts' => $artifactSnapshot ] ];
		fwrite( STDERR, wp_json_encode( [ 'failure' => $throwable->getMessage(), 'partial_report' => $partial ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL );
		exit( 1 );
	}
}
