<?php
/**
 * Stateful artifact creation versus meeting deletion fixture. The fake models
 * named-lock ownership per synthetic connection; it is not a native concurrency
 * test and never contacts a real provider or database.
 *
 * Run with: php tests/meeting_artifact_deletion_race_test.php [--case=healthy]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$raceRoot = getenv( 'IARF_MEETING_ARTIFACT_RACE_TEST_ROOT' );
if ( ! is_string( $raceRoot ) || '' === $raceRoot ) $raceRoot = dirname( __DIR__ );
$raceRoot = realpath( $raceRoot ) ?: $raceRoot;
$raceFixtureRoot = realpath( dirname( __DIR__ ) ) ?: dirname( __DIR__ );
$raceScratch = '/var/tmp/iarf-meeting-artifact-deletion-race/fixture';
$raceStorageRoot = $raceScratch . '/storage-' . getmypid();
$raceCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $raceArg ) {
	if ( str_starts_with( $raceArg, '--case=' ) ) $raceCase = substr( $raceArg, 7 );
}
if ( 'all' === $raceCase ) {
	$envCase = getenv( 'IARF_MEETING_ARTIFACT_RACE_CASE' );
	if ( is_string( $envCase ) && '' !== $envCase ) $raceCase = $envCase;
}
if ( ! is_dir( $raceScratch ) && ! mkdir( $raceScratch, 0700, true ) && ! is_dir( $raceScratch ) ) {
	throw new RuntimeException( 'Could not create the private artifact race fixture directory.' );
}
putenv( 'IARF_MEETING_CREATION_TEST_ROOT=' . $raceFixtureRoot );
putenv( 'IARF_MEETING_CREATION_SERVICE_ROOT=' . $raceRoot );
putenv( 'IARF_MEETING_ARTIFACT_COMMAND_TEST_ROOT=' . $raceRoot );
if ( ! defined( 'IARF_NETWORK_MEETING_STORAGE_DIR' ) ) define( 'IARF_NETWORK_MEETING_STORAGE_DIR', $raceStorageRoot );

/** Test-only Drive boundary with observations at the real provider call sites. */
if ( ! class_exists( 'IARF_GDrive_Service', false ) ) {
	class IARF_GDrive_Service {
    public function resolve_meeting_object( $object_id, $group_id, $allow_root = true ) {
        if ( '' === (string) $object_id || isset( $GLOBALS['meeting_creation_drive']['outside'][ $object_id ] ) ) {
            return new WP_Error( 'gdrive_object_unavailable', 'That Google Drive item is not available to this group.', [ 'status' => 404 ] );
        }
        return (string) $object_id;
    }
		public function is_active(): bool {
			$GLOBALS['meeting_creation_drive']['active_checks']++;
			return (bool) ( $GLOBALS['meeting_creation_drive_active'] ?? false );
		}
		public function create_folder( string $name, string $parentId ): mixed {
			return $this->folder( 'create_folder', $name, $parentId );
		}
		public function create_unique_folder( string $name, string $parentId ): mixed {
			return $this->folder( 'create_unique_folder', $name, $parentId );
		}
		public function create_google_file( string $name, string $mimeType, string $parentId ): mixed {
			$this->record( 'create_google_file', [ 'name' => $name, 'mime_type' => $mimeType, 'parent_id' => $parentId ] );
			$mode = $this->take_mode( 'create_google_file' );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive file fault' );
			if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
			$fileId = 'drive-race-file-' . ( count( $GLOBALS['meeting_creation_drive']['files'] ) + 1 );
			$file = (object) [ 'id' => $fileId, 'name' => $name, 'mimeType' => $mimeType, 'webViewLink' => 'https://drive.example.test/file/' . $fileId ];
			$GLOBALS['meeting_creation_drive']['files'][ $fileId ] = clone $file;
			return $file;
		}
		public function delete_file( string $fileId ): bool|WP_Error {
			$this->record( 'delete_file', [ 'file_id_sha256' => hash( 'sha256', $fileId ) ] );
			$mode = $this->take_mode( 'delete_file' );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive delete fault' );
			if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
			unset( $GLOBALS['meeting_creation_drive']['files'][ $fileId ], $GLOBALS['meeting_creation_drive']['folders'][ $fileId ] );
			return true;
		}
		public function get_file_metadata( string $fileId ): mixed {
			$this->record( 'get_file_metadata', [ 'file_id_sha256' => hash( 'sha256', $fileId ) ] );
			$file = $GLOBALS['meeting_creation_drive']['files'][ $fileId ] ?? null;
			return is_object( $file ) ? clone $file : new WP_Error( 'gdrive_fixture_not_found', 'Private Drive fixture error.', [ 'status' => 404 ] );
		}
		public function copy_file( string $fileId, string $name, string $parentId ): mixed {
			$this->record( 'copy_file', [ 'file_id_sha256' => hash( 'sha256', $fileId ), 'name' => $name, 'parent_id' => $parentId ] );
			return $this->create_google_file( $name, 'application/pdf', $parentId );
		}
		public function create_shortcut( string $name, string $targetId, string $parentId ): mixed {
			$this->record( 'create_shortcut', [ 'target_id_sha256' => hash( 'sha256', $targetId ), 'name' => $name, 'parent_id' => $parentId ] );
			return $this->create_google_file( $name, 'application/vnd.google-apps.shortcut', $parentId );
		}
		public function upload_file( array $file, string $parentId ): mixed {
			$name = (string) ( $file['name'] ?? '' );
			$this->record( 'upload_file', [ 'name' => $name, 'parent_id' => $parentId ] );
			return $this->create_google_file( $name, (string) ( $file['type'] ?? 'application/octet-stream' ), $parentId );
		}
		private function folder( string $method, string $name, string $parentId ): mixed {
			$this->record( $method, [ 'name' => $name, 'parent_id' => $parentId ] );
			$mode = $this->take_mode( $method );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Drive folder fault' );
			if ( 'error' === $mode ) return new WP_Error( 'gdrive_fixture_failed', 'Private Drive fixture error.', [ 'status' => 503 ] );
			$folderId = 'drive-race-folder-' . ( count( $GLOBALS['meeting_creation_drive']['folders'] ) + 1 );
			$folder = (object) [ 'id' => $folderId, 'name' => $name, 'mimeType' => 'application/vnd.google-apps.folder' ];
			$GLOBALS['meeting_creation_drive']['folders'][ $folderId ] = clone $folder;
			return $folder;
		}
		private function record( string $method, array $details ): void {
			$GLOBALS['meeting_creation_drive']['calls'][] = array_merge( [ 'method' => $method ], $details );
			$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'drive_' . $method ];
			$observation = [
				'method' => $method,
				'calendar_lock_held' => meeting_artifact_race_lock_held( 'calendar', 'primary', 500 ),
				'storage_lock_held' => meeting_artifact_race_lock_held( 'storage', 'primary', 500 ),
			];
			$GLOBALS['meeting_artifact_race']['provider_observations'][] = $observation;
			$hook = $GLOBALS['meeting_artifact_race']['provider_hook'] ?? null;
			if ( is_callable( $hook ) ) $hook( $method, $details );
		}
		private function take_mode( string $method ): string {
			$modes = &$GLOBALS['meeting_creation_drive_modes'][ $method ];
			return empty( $modes ) ? 'normal' : (string) array_shift( $modes );
		}
	}
}

if ( ! defined( 'IARF_MEETING_ARTIFACT_FIXTURE_LIBRARY_ONLY' ) ) define( 'IARF_MEETING_ARTIFACT_FIXTURE_LIBRARY_ONLY', true );
require_once $raceFixtureRoot . '/tests/meeting_artifact_command_persistence_test.php';

if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

/** Named-lock-aware view over the retained stateful wpdb fixture. */
final class Meeting_Artifact_Race_DB_Connection {
	private bool $suppress = false;
	public function __construct( private object $base, public string $connection_id ) {}
	public function __get( string $name ): mixed { return $this->base->{$name}; }
	public function __set( string $name, mixed $value ): void { $this->base->{$name} = $value; }
	public function __isset( string $name ): bool { return isset( $this->base->{$name} ); }
	public function __call( string $name, array $arguments ): mixed { return $this->base->{$name}( ...$arguments ); }
	public function suppress_errors( bool $suppress = true ): bool { $prior = $this->suppress; $this->suppress = $suppress; return $prior; }
	public function get_var( string $sql, int $column = 0 ): mixed {
		unset( $column );
		if ( preg_match( "/GET_LOCK\\(\\s*'((?:''|[^'])*)'\\s*,\\s*\\d+\\s*\\)/i", $sql, $match ) ) {
			$name = str_replace( "''", "'", $match[1] );
			$locks = &$GLOBALS['meeting_artifact_race']['locks'];
			$existing = $locks[ $name ] ?? null;
			if ( is_array( $existing ) && $existing['connection'] !== $this->connection_id ) {
				$this->record_lock_query( $sql, 'get', $name, 'busy' );
				return 0;
			}
			$previous = is_array( $existing ) ? $existing['depth'] : 0;
			$locks[ $name ] = [ 'connection' => $this->connection_id, 'depth' => $previous + 1 ];
			$result = $this->base->get_var( $sql );
			if ( 1 !== $result && '1' !== $result ) {
				if ( 0 === $previous ) unset( $locks[ $name ] );
				else $locks[ $name ]['depth'] = $previous;
				$GLOBALS['meeting_artifact_race']['lock_events'][] = [ 'action' => 'get', 'connection' => $this->connection_id, 'resource' => meeting_artifact_race_resource_from_name( $name ), 'ok' => false ];
				return $result;
			}
			$GLOBALS['meeting_artifact_race']['lock_events'][] = [ 'action' => 'get', 'connection' => $this->connection_id, 'resource' => meeting_artifact_race_resource_from_name( $name ), 'ok' => true ];
			return $result;
		}
		if ( preg_match( "/RELEASE_LOCK\\(\\s*'((?:''|[^'])*)'\\s*\\)/i", $sql, $match ) ) {
			$name = str_replace( "''", "'", $match[1] );
			$lock = $GLOBALS['meeting_artifact_race']['locks'][ $name ] ?? null;
			if ( ! is_array( $lock ) || $lock['connection'] !== $this->connection_id ) {
				$this->record_lock_query( $sql, 'release', $name, 'not_owner' );
				return null;
			}
			$result = $this->base->get_var( $sql );
			$ok = 1 === $result || '1' === $result;
			if ( $ok ) {
				if ( 1 >= $lock['depth'] ) unset( $GLOBALS['meeting_artifact_race']['locks'][ $name ] );
				else $GLOBALS['meeting_artifact_race']['locks'][ $name ]['depth']--;
			}
			$GLOBALS['meeting_artifact_race']['lock_events'][] = [ 'action' => 'release', 'connection' => $this->connection_id, 'resource' => meeting_artifact_race_resource_from_name( $name ), 'ok' => $ok ];
			return $result;
		}
		if ( str_contains( $sql, '@@session.autocommit' ) ) { $this->record_read( 'get_var', $sql ); return 1; }
		if ( preg_match( '/SELECT\\s+`?id`?\\s+FROM\\s+`?([\\w]+)`?\\s+WHERE\\s+`?id`?\\s*=\\s*(\\d+)/i', $sql, $match ) ) {
			$this->record_read( 'get_var', $sql );
			$table = $match[1]; $id = (int) $match[2];
			if ( str_ends_with( $table, 'iarf_group_meetings' ) ) return isset( $this->base->meetings[ $id ] ) ? $id : null;
			if ( str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return isset( $this->base->artifacts[ $id ] ) ? $id : null;
			if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) return null;
		}
		return $this->base->get_var( $sql );
	}
	public function get_results( string $sql ): mixed {
		if ( str_contains( $sql, 'information_schema.TABLES' ) ) {
			$this->record_read( 'get_results', $sql );
			return array_map( static fn( string $table ): object => (object) [ 'table_name' => $table, 'table_engine' => 'InnoDB' ], [
				$this->prefix . 'iarf_group_meetings', $this->prefix . 'iarf_group_meeting_artifacts', $this->prefix . 'iarf_group_meeting_participants',
			] );
		}
		return $this->base->get_results( $sql );
	}
	public function get_row( string $sql, mixed $output = null ): mixed {
		if ( str_contains( $sql, 'SHOW ERRORS' ) ) {
			unset( $output ); $this->record_read( 'get_row', $sql ); $this->base->last_error = '';
			$code = (int) ( $GLOBALS['meeting_artifact_race']['diagnostic_code'] ?? 1305 );
			return [ 'Code' => $code, 'Message' => 'synthetic savepoint diagnostic' ];
		}
		unset( $output );
		return $this->base->get_row( $sql );
	}
	public function query( string $sql ): mixed {
		if ( preg_match( '/^\\s*(START TRANSACTION|COMMIT AND NO CHAIN NO RELEASE|ROLLBACK AND NO CHAIN NO RELEASE)$/i', $sql, $match ) ) {
			$verb = strtoupper( $match[1] ); $this->record_write( $sql );
			if ( 'START TRANSACTION' === $verb ) {
				if ( ! empty( $GLOBALS['meeting_artifact_race']['transaction_active'] ) ) { $this->base->last_error = 'private fixture transaction state'; return false; }
				$GLOBALS['meeting_artifact_race']['transaction_snapshot'] = [
					'meetings' => $this->base->meetings, 'artifacts' => $this->base->artifacts, 'activities' => $this->base->activities,
				];
				$GLOBALS['meeting_artifact_race']['transaction_active'] = true;
			} elseif ( str_starts_with( $verb, 'COMMIT' ) ) {
				$GLOBALS['meeting_artifact_race']['transaction_active'] = false;
				$GLOBALS['meeting_artifact_race']['transaction_snapshot'] = null;
			} else {
				$snapshot = $GLOBALS['meeting_artifact_race']['transaction_snapshot'] ?? null;
				if ( is_array( $snapshot ) ) foreach ( $snapshot as $table => $rows ) $this->base->{$table} = $rows;
				$GLOBALS['meeting_artifact_race']['transaction_active'] = false;
				$GLOBALS['meeting_artifact_race']['transaction_snapshot'] = null;
			}
			$this->base->last_error = '';
			$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'transaction', 'verb' => $verb ];
			return 0;
		}
		if ( preg_match( '/^\\s*SAVEPOINT\\s+/i', $sql ) ) { $this->record_write( $sql ); return 0; }
		if ( preg_match( '/^\\s*RELEASE SAVEPOINT\\s+/i', $sql ) ) {
			$this->record_write( $sql );
			if ( ! empty( $GLOBALS['meeting_artifact_race']['transaction_active'] ) ) { $this->base->last_error = ''; return 0; }
			$this->base->last_error = 'synthetic no-savepoint diagnostic';
			$GLOBALS['meeting_artifact_race']['diagnostic_code'] = 1305;
			return false;
		}
		return $this->base->query( $sql );
	}
	private function record_lock_query( string $sql, string $action, string $name, string $mode ): void {
		$this->record_read( 'get_var', $sql );
		$this->base->lock_calls[] = [ 'method' => $action, 'name' => $name, 'mode' => $mode ];
		$GLOBALS['meeting_creation_trace'][] = [ 'kind' => 'lock_' . $action, 'mode' => $mode ];
		$GLOBALS['meeting_artifact_race']['lock_events'][] = [ 'action' => $action, 'connection' => $this->connection_id, 'resource' => meeting_artifact_race_resource_from_name( $name ), 'ok' => false ];
	}
	private function record_read( string $method, string $sql ): void { $this->base->read_count++; $this->base->queries[] = [ 'method' => $method, 'sql' => $sql ]; }
	private function record_write( string $sql ): void { $this->base->write_count++; $this->base->queries[] = [ 'method' => 'query', 'sql' => $sql ]; }
}

function meeting_artifact_race_lock_name( string $resource, int $meetingId ): string {
	return meeting_creation_lock_name( $resource, $meetingId );
}
function meeting_artifact_race_resource_from_name( string $name ): string {
	foreach ( [ 'calendar', 'storage', 'zoom', 'activity' ] as $resource ) if ( hash_equals( meeting_artifact_race_lock_name( $resource, 500 ), $name ) ) return $resource;
	return 'other';
}
function meeting_artifact_race_lock_held( string $resource, string $connection, int $meetingId ): bool {
	$lock = $GLOBALS['meeting_artifact_race']['locks'][ meeting_artifact_race_lock_name( $resource, $meetingId ) ] ?? null;
	return is_array( $lock ) && $connection === $lock['connection'] && (int) $lock['depth'] > 0;
}
function meeting_artifact_race_with_connection( string $connection, callable $callback ): mixed {
	$previous = $GLOBALS['wpdb'];
	$GLOBALS['wpdb'] = new Meeting_Artifact_Race_DB_Connection( $GLOBALS['meeting_artifact_race']['base_db'], $connection );
	try { return $callback(); } finally { $GLOBALS['wpdb'] = $previous; }
}
function meeting_artifact_race_reset( array $meetingOverrides = [] ): IARF_Meetings_Service {
	$service = meeting_artifact_reset( $meetingOverrides );
	$base = $GLOBALS['wpdb'];
	$GLOBALS['meeting_artifact_race'] = [
		'base_db' => $base, 'locks' => [], 'lock_events' => [], 'provider_observations' => [], 'provider_hook' => null,
		'interleavings' => [], 'transaction_active' => false, 'transaction_snapshot' => null, 'diagnostic_code' => 1305,
	];
	$GLOBALS['wpdb'] = new Meeting_Artifact_Race_DB_Connection( $base, 'primary' );
	return $service;
}
function meeting_artifact_race_assert( bool $condition, string $message ): void { meeting_artifact_assert( $condition, $message ); }
function meeting_artifact_race_error( mixed $result, int $status, ?bool $retryable = null, bool $scoped = true ): array {
	meeting_artifact_race_assert( is_wp_error( $result ), 'expected a safe artifact operation error' );
	$data = $result->get_error_data();
	meeting_artifact_race_assert( is_array( $data ) && $status === (int) ( $data['status'] ?? 0 ), 'artifact operation returned an unexpected error status' );
	if ( null !== $retryable ) meeting_artifact_race_assert( $retryable === ( $data['retryable'] ?? null ), 'artifact operation returned an unexpected retryability value' );
	if ( $scoped ) meeting_artifact_race_assert( 500 === (int) ( $data['meeting_id'] ?? 0 ) && 42 === (int) ( $data['group_id'] ?? 0 ), 'artifact error omitted its safe meeting scope' );
	$serialized = (string) wp_json_encode( [ 'message' => $result->get_error_message(), 'data' => $data ] );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture Drive', 'Private Drive fixture error.', 'private fixture read fault', (string) IARF_NETWORK_MEETING_STORAGE_DIR ] as $secret ) {
		meeting_artifact_race_assert( '' === $secret || ! str_contains( $serialized, $secret ), 'artifact error leaked a private diagnostic or local path' );
	}
	return $data;
}
function meeting_artifact_race_success( mixed $result, int $meetingId = 500, int $groupId = 42 ): array {
	meeting_artifact_race_assert( is_array( $result ) && (int) ( $result['id'] ?? 0 ) > 0, 'artifact create did not return a persisted artifact' );
	meeting_artifact_race_assert( $meetingId === (int) ( $result['meeting_id'] ?? 0 ) && $groupId === (int) ( $result['group_id'] ?? 0 ), 'artifact response scope was not preserved' );
	return $result;
}
function meeting_artifact_race_record( string $case, mixed $result, array $extra = [] ): void {
	meeting_artifact_record( $case, $result, $extra + [
		'provider_observations' => $GLOBALS['meeting_artifact_race']['provider_observations'],
		'lock_events' => $GLOBALS['meeting_artifact_race']['lock_events'],
		'outstanding_locks' => count( $GLOBALS['meeting_artifact_race']['locks'] ),
	] );
}
function meeting_artifact_race_no_artifact_effects(): bool {
	$state = $GLOBALS['meeting_artifact_fixture'];
	return [] === $GLOBALS['wpdb']->artifacts && [] === $GLOBALS['meeting_creation_drive']['calls']
		&& [] === $state['registry']['objects'] && [] === $state['registry']['references']
		&& [] === $state['driver']['blobs'] && [] === $state['job_calls'] && [] === $state['jobs'];
}
function meeting_artifact_race_balanced(): bool {
	return [] === $GLOBALS['meeting_artifact_race']['locks'];
}
function meeting_artifact_race_observe_insert( object $base ): void {
	$base->after_insert = static function ( object $db, string $table, array $data ): bool {
		if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false;
		$GLOBALS['meeting_artifact_race']['interleavings']['artifact_insert'] = [
			'calendar_lock_held' => meeting_artifact_race_lock_held( 'calendar', 'primary', 500 ),
			'meeting_id' => (int) ( $data['meeting_id'] ?? 0 ), 'group_id' => (int) ( $data['group_id'] ?? 0 ),
		];
		return true;
	};
}
function meeting_artifact_race_observe_registration( object $base, ?callable $onRegistration = null ): void {
	$base->before_update = static function ( object $db, string $table, array $data ) use ( $onRegistration ): bool {
		if ( str_ends_with( $table, 'iarf_group_meeting_artifacts' ) && ! empty( $data['media_object_uuid'] ) ) {
			$GLOBALS['meeting_artifact_race']['interleavings']['media_registration_write'] = [
				'calendar_lock_held' => meeting_artifact_race_lock_held( 'calendar', 'primary', 500 ),
				'has_media_uuid' => true,
			];
			if ( is_callable( $onRegistration ) ) $onRegistration( $db, $data );
			return true;
		}
		return false;
	};
}

function meeting_artifact_race_run_healthy(): void {
	$service = meeting_artifact_race_reset();
	$base = $GLOBALS['meeting_artifact_race']['base_db'];
	$external = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/handout', 'title' => 'External handout' ] );
	$external = meeting_artifact_race_success( $external );
	meeting_artifact_race_record( 'external', $external );
	meeting_artifact_race_assert( 1 === count( $base->artifacts ) && 'External handout' === $base->artifacts[600]->title, 'external artifact was not persisted against the fresh parent' );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'external artifact left a named lock held' );

	$service = meeting_artifact_race_reset();
	$google = $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'title' => 'Google document' ] );
	$google = meeting_artifact_race_success( $google );
	meeting_artifact_race_record( 'google', $google );
	meeting_artifact_race_assert( 'gdrive' === $GLOBALS['wpdb']->artifacts[600]->provider && 1 === count( $GLOBALS['meeting_creation_drive']['files'] ), 'Google artifact did not retain its provider resource and row' );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'Google artifact left a named lock held' );

	$service = meeting_artifact_race_reset();
	$base = $GLOBALS['meeting_artifact_race']['base_db'];
	meeting_artifact_race_observe_insert( $base );
	meeting_artifact_race_observe_registration( $base );
	$local = meeting_artifact_upload_local( $service );
	$local = meeting_artifact_race_success( $local );
	meeting_artifact_race_record( 'local_upload', $local, [
		'insert_observation' => $GLOBALS['meeting_artifact_race']['interleavings']['artifact_insert'] ?? null,
		'registration_observation' => $GLOBALS['meeting_artifact_race']['interleavings']['media_registration_write'] ?? null,
	] );
	meeting_artifact_race_assert( 'local' === $base->artifacts[600]->provider && '' !== (string) $base->artifacts[600]->media_object_uuid, 'local upload was not registered on its canonical row' );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'local upload left a named lock held' );

	$service = meeting_artifact_race_reset( [ 'type_id' => 7, 'storage_provider' => 'local', 'gdrive_parent_id' => '', 'gdrive_folder_id' => '', 'gdrive_folder_name' => '', 'publish_activity' => 0, 'activity_id' => 0 ] );
	$base = $GLOBALS['meeting_artifact_race']['base_db'];
	$base->read_modes['wp_iarf_group_meeting_types'][] = [ 'result' => (object) [ 'id' => 7, 'group_id' => 42, 'default_export_to_calendar' => 0, 'default_calendar_audience' => 'network_members', 'default_calendar_category_id' => 0, 'default_share_zoom' => 1, 'default_shared_artifacts' => '["agenda"]' ] ];
	$params = [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'root-fixture', 'create_agenda' => true ];
	$agenda = $service->update_meeting( 42, 500, $params );
	meeting_artifact_race_assert( is_array( $agenda ) && 500 === (int) ( $agenda['id'] ?? 0 ), 'published storage update with agenda did not return a meeting' );
	$agendaRows = array_values( $base->artifacts );
	meeting_artifact_race_assert( 1 === count( $agendaRows ) && 'agenda' === $agendaRows[0]->kind && 42 === (int) $agendaRows[0]->group_id, 'agenda artifact was not persisted in the meeting scope' );
	meeting_artifact_race_assert( 1 === (int) $agendaRows[0]->shared_with_calendar, 'published storage update retains the selected type default_shared_artifacts agenda setting' );
	meeting_artifact_race_record( 'agenda_nested_storage', $agenda, [
		'operation' => 'published_storage_update',
		'agenda_row' => [ 'id' => (int) $agendaRows[0]->id, 'group_id' => (int) $agendaRows[0]->group_id, 'folder_id_sha256' => hash( 'sha256', (string) $base->meetings[500]->gdrive_folder_id ) ],
	] );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'agenda nested locks were not balanced' );
}

function meeting_artifact_race_run_admission(): void {
	$service = meeting_artifact_race_reset();
	$base = $GLOBALS['meeting_artifact_race']['base_db'];
	$lockName = meeting_artifact_race_lock_name( 'calendar', 500 );
	meeting_artifact_race_with_connection( 'deletion-holder', static function () use ( $lockName ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lockName ) );
	} );
	$create = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/blocked', 'title' => 'Blocked external' ] );
	$file = meeting_artifact_test_file( 'blocked.png', "\x89PNG\r\nfixture" );
	$upload = $service->upload_artifact( 42, 500, [ 'file' => $file ], [ 'provider' => 'local', 'title' => 'Blocked local' ] );
	$agenda = ( new IARF_Meeting_Artifact_Command_Service() )->create_agenda( 500, 42, 'folder-fixture-42' );
	meeting_artifact_race_record( 'held_calendar_lock', [ 'create' => meeting_artifact_normalized_result( $create ), 'upload' => meeting_artifact_normalized_result( $upload ), 'agenda' => meeting_artifact_normalized_result( $agenda ) ], [
		'provider_observations' => $GLOBALS['meeting_artifact_race']['provider_observations'],
		'locked_by_secondary' => true,
	] );
	foreach ( [ $create, $upload, $agenda ] as $result ) {
		meeting_artifact_race_error( $result, 409, true );
		meeting_artifact_race_assert( 'completion_resource_busy' === $result->get_error_code(), 'busy calendar lock did not return the resource-busy error' );
	}
	meeting_artifact_race_assert( meeting_artifact_race_no_artifact_effects(), 'busy calendar lock allowed provider, local storage, row, registry, or queue effects' );
	meeting_artifact_race_with_connection( 'deletion-holder', static function () use ( $lockName ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lockName ) );
	} );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'the synthetic blocker did not release its calendar lock' );
}

function meeting_artifact_race_run_interleaving(): void {
	$service = meeting_artifact_race_reset();
	$base = $GLOBALS['meeting_artifact_race']['base_db'];
	$authorizedSnapshot = clone $base->meetings[500];
	unset( $base->meetings[500] );
	$missing = ( new IARF_Meeting_Artifact_Command_Service() )->create( $authorizedSnapshot, [
		'provider' => 'external', 'url' => 'https://docs.example.test/missing', 'title' => 'Missing parent',
	] );
	$observedResult = ! is_wp_error( $missing ) && is_object( $missing ) ? (array) $missing : $missing;
	meeting_artifact_race_record( 'parent_removed_after_caller_read', $observedResult, [
		'parent_exists_after' => isset( $base->meetings[500] ), 'artifact_row_count' => count( $base->artifacts ),
	] );
	if ( is_wp_error( $missing ) ) {
		meeting_artifact_race_error( $missing, 404 );
		meeting_artifact_race_assert( meeting_artifact_race_no_artifact_effects(), 'removed parent allowed a provider or artifact side effect' );
	} else {
		meeting_artifact_race_success( $observedResult );
		meeting_artifact_race_assert( ! isset( $base->meetings[500] ) && 1 === count( $base->artifacts ), 'baseline control did not retain evidence of the removed-parent artifact write' );
		meeting_artifact_race_assert( false, 'artifact command created an artifact from an authorized stale meeting snapshot after primary removal' );
	}

	$mutations = [
		'wrong_group' => [ 'seed' => [], 'change' => static function ( object $row ): void { $row->group_id = 43; }, 'upload' => false ],
		'folder_case' => [ 'seed' => [ 'gdrive_folder_id' => 'folder-Fixture-42' ], 'change' => static function ( object $row ): void { $row->gdrive_folder_id = 'Folder-Fixture-42'; }, 'upload' => false ],
		'folder_null_empty' => [ 'seed' => [ 'gdrive_folder_id' => null ], 'change' => static function ( object $row ): void { $row->gdrive_folder_id = ''; }, 'upload' => false ],
		'folder_empty_null' => [ 'seed' => [ 'gdrive_folder_id' => '' ], 'change' => static function ( object $row ): void { $row->gdrive_folder_id = null; }, 'upload' => false ],
		'local_key_null_empty' => [ 'seed' => [ 'local_storage_key' => null ], 'change' => static function ( object $row ): void { $row->local_storage_key = ''; }, 'upload' => true ],
		'local_key_changed' => [ 'seed' => [ 'local_storage_key' => 'group-42/meeting-500' ], 'change' => static function ( object $row ): void { $row->local_storage_key = 'group-42/meeting-other'; }, 'upload' => true ],
	];
	foreach ( $mutations as $name => $case ) {
		$service = meeting_artifact_race_reset( $case['seed'] ); $base = $GLOBALS['meeting_artifact_race']['base_db'];
		$base->after_lock = static function ( object $db, string $lockName ) use ( $case ): bool {
			if ( meeting_artifact_race_resource_from_name( $lockName ) !== 'calendar' ) return false;
			$case['change']( $db->meetings[500] ); return true;
		};
		$result = $case['upload']
			? meeting_artifact_upload_local( $service, "\x89PNG\r\nfixture", 'race.png' )
			: $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/' . $name, 'title' => 'Changed parent' ] );
		meeting_artifact_race_record( $name, $result );
		meeting_artifact_race_error( $result, 409, true );
		meeting_artifact_race_assert( meeting_artifact_race_no_artifact_effects(), $name . ' parent change allowed an artifact effect' );
	}

	foreach ( [ 'diagnostic' => [ 'error' => 'private fixture SQL diagnostic', 'result' => null ], 'throw' => [ 'throw' => true ] ] as $name => $mode ) {
		$service = meeting_artifact_race_reset(); $base = $GLOBALS['meeting_artifact_race']['base_db'];
		$base->after_lock = static function ( object $db, string $lockName ) use ( $mode ): bool {
			if ( meeting_artifact_race_resource_from_name( $lockName ) !== 'calendar' ) return false;
			$db->read_modes['meeting'][] = $mode; return true;
		};
		$result = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/read-error', 'title' => 'Read error' ] );
		meeting_artifact_race_record( 'parent_read_' . $name, $result );
		meeting_artifact_race_error( $result, 503, true );
		meeting_artifact_race_assert( meeting_artifact_race_no_artifact_effects(), 'parent read fault allowed provider or persistence effects' );
	}

	$service = meeting_artifact_race_reset(); $base = $GLOBALS['meeting_artifact_race']['base_db'];
	$base->after_lock = static function ( object $db, string $lockName ): bool {
		if ( meeting_artifact_race_resource_from_name( $lockName ) !== 'calendar' ) return false;
		$db->meetings[500]->title = 'Metadata changed while waiting';
		$db->meetings[500]->updated_at = '2099-01-01 00:00:00';
		return true;
	};
	$metadataOnly = $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/metadata-only', 'title' => 'Metadata only' ] );
	$metadataOnly = meeting_artifact_race_success( $metadataOnly );
	meeting_artifact_race_record( 'metadata_only_change_allowed', $metadataOnly, [ 'fresh_title' => $base->meetings[500]->title, 'fresh_updated_at' => $base->meetings[500]->updated_at ] );
	meeting_artifact_race_assert( 1 === count( $base->artifacts ) && 'Metadata only' === $base->artifacts[600]->title, 'non-storage title/timestamp change blocked artifact creation' );

	$service = meeting_artifact_race_reset();
	$base = $GLOBALS['meeting_artifact_race']['base_db'];
	meeting_artifact_race_observe_insert( $base );
	$deleteAttempt = null;
	meeting_artifact_race_observe_registration( $base, static function ( object $db ) use ( $service, &$deleteAttempt ): void {
		$beforeDeletes = count( array_filter( $GLOBALS['meeting_creation_drive']['calls'], static fn( array $call ): bool => 'delete_file' === $call['method'] ) );
		$delete = meeting_artifact_race_with_connection( 'deletion-connection', static fn() => $service->delete_meeting( 42, 500 ) );
		$afterDeletes = count( array_filter( $GLOBALS['meeting_creation_drive']['calls'], static fn( array $call ): bool => 'delete_file' === $call['method'] ) );
		meeting_artifact_race_error( $delete, 409, true, false );
		meeting_artifact_race_assert( 'completion_resource_busy' === $delete->get_error_code(), 'deletion from media registration did not report the held calendar resource' );
		$deleteAttempt = [
			'result' => meeting_artifact_normalized_result( $delete ),
			'parent_still_exists' => isset( $db->meetings[500] ),
			'source_row_still_exists' => isset( $db->artifacts[600] ),
			'provider_delete_delta' => $afterDeletes - $beforeDeletes,
		];
	} );
	$localInterleaving = meeting_artifact_upload_local( $service, "\x89PNG\r\ninterleaving", 'interleaving.png' );
	meeting_artifact_race_record( 'local_upload_delete_during_registration', $localInterleaving, [
		'interleavings' => $GLOBALS['meeting_artifact_race']['interleavings'],
	] );
	$localInterleaving = meeting_artifact_race_success( $localInterleaving );
	$localInterleavingObservations = $GLOBALS['meeting_artifact_race']['interleavings'];
	$localRow = $base->artifacts[ (int) $localInterleaving['id'] ] ?? null;
	$localMetrics = meeting_artifact_measurements();
	meeting_artifact_race_record( 'local_upload_delete_during_registration', $localInterleaving, [
		'insert_observation' => $localInterleavingObservations['artifact_insert'] ?? null,
		'registration_observation' => $localInterleavingObservations['media_registration_write'] ?? null,
		'delete_attempt' => $deleteAttempt,
	] );
	meeting_artifact_race_assert( true === ( $localInterleavingObservations['artifact_insert']['calendar_lock_held'] ?? false ), 'local artifact insert did not observe the calendar lock held' );
	meeting_artifact_race_assert( true === ( $localInterleavingObservations['media_registration_write']['calendar_lock_held'] ?? false ) && true === ( $localInterleavingObservations['media_registration_write']['has_media_uuid'] ?? false ), 'media registration did not observe the calendar lock held' );
	meeting_artifact_race_assert( is_array( $deleteAttempt ) && 'completion_resource_busy' === ( $deleteAttempt['result']['error'] ?? '' ) && 409 === (int) ( $deleteAttempt['result']['status'] ?? 0 ) && true === ( $deleteAttempt['result']['retryable'] ?? false ), 'registration-time deletion did not fail with a retryable busy-lock error' );
	meeting_artifact_race_assert( true === $deleteAttempt['parent_still_exists'] && true === $deleteAttempt['source_row_still_exists'], 'registration-time deletion removed or lost the meeting or artifact source row' );
	meeting_artifact_race_assert( 0 === (int) $deleteAttempt['provider_delete_delta'], 'registration-time deletion performed provider cleanup while upload held the calendar lock' );
	meeting_artifact_race_assert( is_object( $localRow ) && '' !== (string) $localRow->media_object_uuid && is_string( $localRow->path ) && is_file( $localRow->path ), 'local upload did not finish with its artifact source row and local bytes retained' );
	meeting_artifact_race_assert( 1 === $localMetrics['registry_objects'] && 1 === $localMetrics['registry_references'] && 1 === $localMetrics['driver_blobs'] && 1 === $localMetrics['queued_jobs'], 'local upload did not retain its media object, reference, bytes, and queued job' );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'local upload/deletion interleaving left a named lock held' );

	$service = meeting_artifact_race_reset();
	$base = $GLOBALS['meeting_artifact_race']['base_db']; $base->meetings[500]->gdrive_folder_id = 'folder-fixture-42';
	$base->after_insert = static function ( object $db, string $table, array $data ) use ( $service ): bool {
		if ( ! str_ends_with( $table, 'iarf_group_meeting_artifacts' ) ) return false;
		$GLOBALS['meeting_artifact_race']['interleavings']['artifact_insert'] = [ 'calendar_lock_held' => meeting_artifact_race_lock_held( 'calendar', 'primary', 500 ) ];
		return true;
	};
	$GLOBALS['meeting_artifact_race']['provider_hook'] = static function ( string $method ) use ( $service ): void {
		if ( 'create_google_file' !== $method || isset( $GLOBALS['meeting_artifact_race']['interleavings']['delete_while_locked'] ) ) return;
		$beforeDeletes = count( array_filter( $GLOBALS['meeting_creation_drive']['calls'], static fn( array $call ): bool => 'delete_file' === $call['method'] ) );
		$delete = meeting_artifact_race_with_connection( 'deletion-connection', static fn() => $service->delete_meeting( 42, 500 ) );
		$afterDeletes = count( array_filter( $GLOBALS['meeting_creation_drive']['calls'], static fn( array $call ): bool => 'delete_file' === $call['method'] ) );
		$GLOBALS['meeting_artifact_race']['interleavings']['delete_while_locked'] = [
			'result' => meeting_artifact_normalized_result( $delete ), 'parent_still_exists' => isset( $GLOBALS['meeting_artifact_race']['base_db']->meetings[500] ),
			'provider_delete_delta' => $afterDeletes - $beforeDeletes,
		];
	};
	$google = $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'title' => 'Locked creation' ] );
	$google = meeting_artifact_race_success( $google );
	$interleaving = $GLOBALS['meeting_artifact_race']['interleavings']['delete_while_locked'] ?? [];
	meeting_artifact_race_record( 'whole_delete_during_artifact_command', $google, [ 'delete_attempt' => $interleaving, 'insert_observation' => $GLOBALS['meeting_artifact_race']['interleavings']['artifact_insert'] ?? null ] );
	meeting_artifact_race_assert( 409 === (int) ( $interleaving['result']['status'] ?? 0 ) && true === ( $interleaving['parent_still_exists'] ?? false ) && 0 === (int) ( $interleaving['provider_delete_delta'] ?? -1 ), 'whole-meeting deletion from a second connection was not blocked while artifact creation held calendar lock' );
	meeting_artifact_race_assert( true === ( $GLOBALS['meeting_artifact_race']['provider_observations'][0]['calendar_lock_held'] ?? false ), 'Drive provider callback did not observe the calendar lock held' );
	meeting_artifact_race_assert( true === ( $GLOBALS['meeting_artifact_race']['interleavings']['artifact_insert']['calendar_lock_held'] ?? false ), 'artifact insert callback did not observe the calendar lock held' );
	meeting_artifact_race_assert( meeting_artifact_race_balanced(), 'artifact creation left a calendar lock held before the deletion retry' );
	$deleted = meeting_artifact_race_with_connection( 'deletion-connection', static fn() => $service->delete_meeting( 42, 500 ) );
	meeting_artifact_race_record( 'post_release_delete', $deleted, [ 'meeting_still_exists' => isset( $GLOBALS['meeting_artifact_race']['base_db']->meetings[500] ) ] );
	meeting_artifact_race_assert( is_array( $deleted ) && true === ( $deleted['success'] ?? false ) && ! isset( $GLOBALS['meeting_artifact_race']['base_db']->meetings[500] ), 'whole-meeting deletion did not proceed after the artifact command released its lock' );
	meeting_artifact_race_assert( 1 === count( array_filter( $GLOBALS['meeting_creation_drive']['calls'], static fn( array $call ): bool => 'delete_file' === $call['method'] ) ), 'the post-release deletion did not clean the Drive folder exactly once' );
	$GLOBALS['meeting_artifact_race_cases']['post_release_delete'] = [ 'result' => [ 'success' => true ], 'provider_delete_calls' => 1, 'lock_events' => $GLOBALS['meeting_artifact_race']['lock_events'] ];

	$service = meeting_artifact_race_reset( [ 'storage_provider' => 'local', 'gdrive_parent_id' => '', 'gdrive_folder_id' => '', 'gdrive_folder_name' => '', 'publish_activity' => 0, 'activity_id' => 0 ] ); $base = $GLOBALS['meeting_artifact_race']['base_db'];
	$agendaParams = [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'root-fixture', 'create_agenda' => true ];
	$agenda = $service->update_meeting( 42, 500, $agendaParams );
	meeting_artifact_race_assert( is_array( $agenda ) && 500 === (int) ( $agenda['id'] ?? 0 ), 'published storage update nested storage and agenda control did not complete' );
	$googleObservations = array_values( array_filter( $GLOBALS['meeting_artifact_race']['provider_observations'], static fn( array $row ): bool => 'create_google_file' === $row['method'] ) );
	meeting_artifact_race_record( 'agenda_nested_lock_order', $agenda, [ 'operation' => 'published_storage_update', 'google_observations' => $googleObservations ] );
	meeting_artifact_race_assert( isset( $googleObservations[0] ) && true === $googleObservations[0]['calendar_lock_held'] && true === $googleObservations[0]['storage_lock_held'], 'agenda Drive provider call did not run while both resource locks were held' );
	$gets = array_values( array_filter( $GLOBALS['meeting_artifact_race']['lock_events'], static fn( array $event ): bool => 'get' === $event['action'] && true === $event['ok'] ) );
	$releases = array_values( array_filter( $GLOBALS['meeting_artifact_race']['lock_events'], static fn( array $event ): bool => 'release' === $event['action'] && true === $event['ok'] ) );
	meeting_artifact_race_assert( [ 'storage', 'calendar' ] === array_column( $gets, 'resource' ) && [ 'calendar', 'storage' ] === array_column( $releases, 'resource' ) && meeting_artifact_race_balanced(), 'agenda did not balance storage-then-calendar lock nesting' );
}

function meeting_artifact_race_run_release(): void {
	$cases = [
		'external' => static fn( IARF_Meetings_Service $service ) => $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/release', 'title' => 'Release external' ] ),
		'google' => static fn( IARF_Meetings_Service $service ) => $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'title' => 'Release Google' ] ),
		'local_upload' => static fn( IARF_Meetings_Service $service ) => meeting_artifact_upload_local( $service, "\x89PNG\r\nrelease", 'release.png' ),
		'agenda' => static fn() => ( new IARF_Meeting_Artifact_Command_Service() )->create_agenda( 500, 42, 'folder-fixture-42' ),
	];
	foreach ( $cases as $name => $operation ) {
		$service = meeting_artifact_race_reset();
		$base = $GLOBALS['meeting_artifact_race']['base_db']; $base->release_modes = [ 'throw' ];
		$result = 'agenda' === $name ? $operation() : $operation( $service );
		meeting_artifact_race_record( 'release_after_' . $name, $result );
		$data = meeting_artifact_race_error( $result, 503, false );
		meeting_artifact_race_assert( 'meeting_artifact_creation_incomplete' === $result->get_error_code() && true === ( $data['artifact_saved'] ?? false ) && 'artifact_resource_lock' === ( $data['reconciliation_stage'] ?? '' ) && true === ( $data['resource_lock_release_failed'] ?? false ), 'successful artifact was not reported as a saved release reconciliation failure' );
		meeting_artifact_race_assert( (int) ( $data['artifact_id'] ?? 0 ) > 0 && isset( $base->artifacts[ (int) $data['artifact_id'] ] ), 'release failure did not retain the verified artifact row and its scoped ID' );
		if ( in_array( $name, [ 'google', 'agenda' ], true ) ) {
			meeting_artifact_race_assert( is_string( $data['file_id'] ?? null ) && '' !== $data['file_id'] && isset( $GLOBALS['meeting_creation_drive']['files'][ $data['file_id'] ] ), 'release failure did not retain its known Drive file' );
		}
		if ( 'local_upload' === $name ) {
			$row = $base->artifacts[ (int) $data['artifact_id'] ];
			meeting_artifact_race_assert( is_string( $row->path ?? null ) && is_file( $row->path ) && '' !== (string) $row->media_object_uuid, 'release failure removed or failed to register the saved local upload' );
		}
		meeting_artifact_race_assert( [] === $GLOBALS['meeting_creation_effects']['calendar_calls'], 'release failure triggered facade Calendar follow-up' );
	}

	foreach ( [ 'provider' => static function( IARF_Meetings_Service $service, object $base ): mixed {
		$GLOBALS['meeting_creation_drive_modes']['create_google_file'] = [ 'error' ]; $base->release_modes = [ 'throw' ];
		return $service->create_artifact( 42, 500, [ 'create_google_file' => true, 'title' => 'Provider fails' ] );
	}, 'insert' => static function( IARF_Meetings_Service $service, object $base ): mixed {
		$base->faults['insert:wp_iarf_group_meeting_artifacts'] = [ 'false' ]; $base->release_modes = [ 'throw' ];
		return $service->create_artifact( 42, 500, [ 'provider' => 'external', 'url' => 'https://docs.example.test/insert-fault', 'title' => 'Insert fails' ] );
	} ] as $name => $operation ) {
		$service = meeting_artifact_race_reset(); $base = $GLOBALS['meeting_artifact_race']['base_db'];
		$result = $operation( $service, $base );
		meeting_artifact_race_record( 'release_preserves_' . $name . '_failure', $result );
		$data = meeting_artifact_race_error( $result, 503, false );
		meeting_artifact_race_assert( 'meeting_artifact_creation_incomplete' !== $result->get_error_code() && true === ( $data['resource_lock_release_failed'] ?? false ), 'lock release failure replaced the original provider or insert error' );
		meeting_artifact_race_assert( true === ( $data['reconciliation_required'] ?? false ) && [] === $base->artifacts && [] === $GLOBALS['meeting_creation_effects']['calendar_calls'], 'pre-save error did not preserve its safe error while preventing later effects' );
	}
}

function meeting_artifact_race_run_case( string $case ): void {
	$groups = [ 'healthy' => 'meeting_artifact_race_run_healthy', 'admission' => 'meeting_artifact_race_run_admission', 'interleaving' => 'meeting_artifact_race_run_interleaving', 'release' => 'meeting_artifact_race_run_release' ];
	if ( ! in_array( $case, array_merge( [ 'all' ], array_keys( $groups ) ), true ) ) throw new RuntimeException( 'Unsupported meeting artifact race fixture selector.' );
	$GLOBALS['meeting_creation_assertions'] = 0; $GLOBALS['meeting_artifact_cases'] = []; $GLOBALS['meeting_artifact_race_cases'] = [];
	foreach ( $groups as $name => $function ) if ( 'all' === $case || $case === $name ) $function();
}

register_shutdown_function( static function() use ( $raceStorageRoot, $raceScratch ): void {
	$expected = rtrim( $raceScratch, '/\\' ) . '/storage-' . getmypid();
	if ( $raceStorageRoot !== $expected || dirname( $raceStorageRoot ) !== rtrim( $raceScratch, '/\\' ) || ! str_starts_with( $raceStorageRoot, '/var/tmp/iarf-meeting-artifact-deletion-race/' ) ) return;
	meeting_artifact_test_remove_tree( $raceStorageRoot );
} );

try {
	meeting_artifact_race_run_case( $raceCase );
	$report = [
		'fixture' => 'meeting_artifact_deletion_race', 'root_sha256' => hash( 'sha256', $raceRoot ),
		'case' => $raceCase, 'assertions' => $GLOBALS['meeting_creation_assertions'], 'cases' => $GLOBALS['meeting_artifact_cases'],
	];
	echo wp_json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	try { $snapshot = meeting_artifact_measurements(); } catch ( Throwable $ignored ) { $snapshot = []; }
	$partial = [
		'fixture' => 'meeting_artifact_deletion_race', 'case' => $raceCase,
		'assertions' => $GLOBALS['meeting_creation_assertions'] ?? 0,
		'cases' => $GLOBALS['meeting_artifact_cases'] ?? [], 'measurements' => $snapshot,
		'lock_events' => $GLOBALS['meeting_artifact_race']['lock_events'] ?? [],
		'provider_observations' => $GLOBALS['meeting_artifact_race']['provider_observations'] ?? [],
	];
	fwrite( STDERR, wp_json_encode( [ 'fixture' => 'meeting_artifact_deletion_race', 'failure' => $throwable->getMessage(), 'partial_report' => $partial ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL );
	exit( 1 );
}
