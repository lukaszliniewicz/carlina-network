<?php
/**
 * Transaction-aware meeting deletion fixture over the real Meeting services.
 * All database/provider/media effects are isolated to stateful local doubles.
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$meetingDeletionRoot = getenv( 'IARF_MEETING_DELETION_TEST_ROOT' );
if ( ! is_string( $meetingDeletionRoot ) || '' === $meetingDeletionRoot ) $meetingDeletionRoot = dirname( __DIR__ );
$meetingDeletionRoot = realpath( $meetingDeletionRoot ) ?: $meetingDeletionRoot;
$meetingDeletionCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $meetingDeletionArg ) {
	if ( str_starts_with( $meetingDeletionArg, '--case=' ) ) $meetingDeletionCase = substr( $meetingDeletionArg, 7 );
}
if ( 'all' === $meetingDeletionCase ) {
	$meetingDeletionEnvCase = getenv( 'IARF_MEETING_DELETION_CASE' );
	if ( is_string( $meetingDeletionEnvCase ) && '' !== $meetingDeletionEnvCase ) $meetingDeletionCase = $meetingDeletionEnvCase;
}
$meetingDeletionScratch = '/var/tmp/iarf-meeting-deletion-acceptance/fixture';
$meetingDeletionStorage = $meetingDeletionScratch . '/private-storage-' . getmypid();
$meetingDeletionProtectedDir = $meetingDeletionScratch . '/protected-outside-' . getmypid();
$meetingDeletionTmp = $meetingDeletionScratch . '/tmp';
if ( ! is_dir( $meetingDeletionScratch ) && ! mkdir( $meetingDeletionScratch, 0700, true ) && ! is_dir( $meetingDeletionScratch ) ) throw new RuntimeException( 'Could not create the deletion fixture scratch directory.' );
if ( ! is_dir( $meetingDeletionTmp ) && ! mkdir( $meetingDeletionTmp, 0700, true ) && ! is_dir( $meetingDeletionTmp ) ) throw new RuntimeException( 'Could not create the deletion fixture temporary directory.' );
putenv( 'TMPDIR=' . $meetingDeletionTmp );
putenv( 'IARF_MEETING_ARTIFACT_COMMAND_TEST_ROOT=' . $meetingDeletionRoot );
if ( ! defined( 'WP_CONTENT_DIR' ) ) define( 'WP_CONTENT_DIR', $meetingDeletionRoot . '/wp-content' );
if ( ! defined( 'IARF_NETWORK_MEETING_STORAGE_DIR' ) ) define( 'IARF_NETWORK_MEETING_STORAGE_DIR', $meetingDeletionStorage );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
define( 'IARF_MEETING_ARTIFACT_FIXTURE_LIBRARY_ONLY', true );
// The plugin files this loads exit silently without ABSPATH, so it is defined before they are required.
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $meetingDeletionRoot, '/\\' ) . DIRECTORY_SEPARATOR );
require_once __DIR__ . '/meeting_artifact_command_persistence_test.php';
$GLOBALS['meeting_creation_assertions'] = 0;
$GLOBALS['meeting_deletion_assertions'] = 0;
$GLOBALS['meeting_deletion_cases'] = [];

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	final class Meeting_Deletion_Fixture_Request {
		private string $method;
		private string $route;
		private array $params = [];
		public function __construct( string $method, string $route ) { $this->method = strtoupper( $method ); $this->route = $route; }
		public function get_method(): string { return $this->method; }
		public function get_route(): string { return $this->route; }
		public function set_param( string $key, mixed $value ): void { $this->params[$key] = $value; }
		public function get_param( string $key ): mixed { return $this->params[$key] ?? null; }
	}
	class_alias( Meeting_Deletion_Fixture_Request::class, 'WP_REST_Request' );
}

if ( ! class_exists( 'WP_REST_Response', false ) ) {
	final class Meeting_Deletion_Fixture_Response {
		public function __construct( private mixed $data = null, private int $status = 200 ) {}
		public function is_error(): bool { return is_wp_error( $this->data ) || $this->status >= 400; }
		public function as_error(): mixed { return is_wp_error( $this->data ) ? $this->data : null; }
		public function get_data(): mixed { return $this->data; }
		public function get_status(): int { return $this->status; }
	}
	class_alias( Meeting_Deletion_Fixture_Response::class, 'WP_REST_Response' );
}

if ( ! class_exists( 'IARF_Events_Service', false ) ) {
	/** Opaque in-memory source dispatcher used only by the actual Calendar owner. */
	final class IARF_Events_Service {
		public static function find_event_by_source( string $type, int $sourceId, int $groupId, int $eventId = 0 ): mixed {
			$GLOBALS['meeting_deletion_events_calls'][] = [ 'method' => 'find', 'type' => $type, 'source_id' => $sourceId, 'group_id' => $groupId, 'event_id' => $eventId ];
			$events = $GLOBALS['meeting_deletion_events'] ?? [];
			$found = [];
			foreach ( $events as $id => $event ) {
				if ( (int) ( $event['source_id'] ?? 0 ) !== $sourceId || (int) ( $event['source_sub_id'] ?? 0 ) !== $groupId || (string) ( $event['source_type'] ?? '' ) !== $type ) continue;
				if ( $eventId > 0 && (int) $id !== $eventId ) continue;
				$found[] = (int) $id;
			}
			sort( $found );
			return $found[0] ?? 0;
		}

		public static function dispatch_request( object $request ): WP_REST_Response {
			$route = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
			$method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : '';
			$GLOBALS['meeting_deletion_events_calls'][] = [ 'method' => $method, 'route_sha256' => hash( 'sha256', $route ) ];
			if ( 'DELETE' !== $method || ! preg_match( '#^/iarf-cal/v1/events/(\d+)$#D', $route, $match ) ) {
				return new WP_REST_Response( new WP_Error( 'private_fixture_route', 'The fixture route was not expected.', [ 'status' => 400 ] ), 400 );
			}
			$id = (int) $match[1];
			$mode = (string) ( $GLOBALS['meeting_deletion_event_delete_mode'] ?? 'normal' );
			if ( 'throw' === $mode ) throw new RuntimeException( 'private fixture Calendar request failed' );
			if ( 'false' === $mode || 'error' === $mode ) return new WP_REST_Response( new WP_Error( 'private_fixture_event_delete', 'Private Calendar fixture error.', [ 'status' => 503 ] ), 503 );
			if ( 'normal' === $mode ) unset( $GLOBALS['meeting_deletion_events'][$id] );
			return new WP_REST_Response( [ 'id' => $id, 'success' => true ], 200 );
		}
	}
}

register_shutdown_function( static function() use ( $meetingDeletionStorage, $meetingDeletionScratch ): void {
	$expected = rtrim( $meetingDeletionScratch, '/\\' ) . '/private-storage-' . getmypid();
	if ( $meetingDeletionStorage !== $expected || dirname( $meetingDeletionStorage ) !== rtrim( $meetingDeletionScratch, '/\\' ) || ! file_exists( $meetingDeletionStorage ) ) return;
	meeting_artifact_test_remove_tree( $meetingDeletionStorage );
} );
register_shutdown_function( static function() use ( $meetingDeletionProtectedDir, $meetingDeletionScratch ): void {
	$expected = rtrim( $meetingDeletionScratch, '/\\' ) . '/protected-outside-' . getmypid();
	if ( $meetingDeletionProtectedDir !== $expected || dirname( $meetingDeletionProtectedDir ) !== rtrim( $meetingDeletionScratch, '/\\' ) || ! is_dir( $meetingDeletionProtectedDir ) ) return;
	$path = $meetingDeletionProtectedDir . '/retained-delete-fixture.bin';
	if ( is_file( $path ) && ! is_link( $path ) ) @unlink( $path );
	@rmdir( $meetingDeletionProtectedDir );
} );

/** Local SQL adapter that models transaction state and delegates row semantics. */
final class Meeting_Deletion_Fixture_DB {
	private Meeting_Creation_Fixture_DB $base;
	private array $baseSnapshot = [];
	private array $savepoints = [];
	private array $extension = [];
	public bool $autocommit = true;
	public bool $inTransaction = false;
	public mixed $autocommitValue = 1;
	public array $engines = [
		'wp_iarf_group_meetings' => 'InnoDB',
		'wp_iarf_group_meeting_artifacts' => 'InnoDB',
		'wp_iarf_group_meeting_participants' => 'InnoDB',
	];
	public array $participants = [];
	public array $pollResponses = [];
	public array $transactionModes = [];
	public array $probeModes = [];
	public array $deleteModes = [];
	public array $readModes = [];
	public array $trace = [];
	public array $tableReads = [];
	public array $tableWrites = [];
	public array $transactionResults = [ 'start' => [], 'commit' => [], 'rollback' => [] ];
	public ?int $lastErrorCode = null;
	public bool $errorsSuppressed = false;
	public mixed $afterStart = null;
	public mixed $afterCommit = null;
	public int $transactionStarts = 0;
	public int $transactionCommits = 0;
	public int $transactionRollbacks = 0;
	public int $probeCount = 0;

	public function __construct( Meeting_Creation_Fixture_DB $base ) { $this->base = $base; }

	public function &__get( string $name ): mixed {
		if ( property_exists( $this->base, $name ) ) return $this->base->{$name};
		if ( ! array_key_exists( $name, $this->extension ) ) $this->extension[$name] = null;
		return $this->extension[$name];
	}

	public function __set( string $name, mixed $value ): void {
		if ( property_exists( $this->base, $name ) ) { $this->base->{$name} = $value; return; }
		$this->extension[$name] = $value;
	}

	public function __isset( string $name ): bool {
		return property_exists( $this->base, $name ) ? isset( $this->base->{$name} ) : isset( $this->extension[$name] );
	}

	public function prepare( string $query, mixed ...$args ): string { return $this->base->prepare( $query, ...$args ); }
	public function esc_like( string $value ): string { return $this->base->esc_like( $value ); }
	public function insert( string $table, array $data, array $formats = [] ): mixed { return $this->base->insert( $table, $data, $formats ); }
	public function update( string $table, array $data, array $where, array $formats = [], array $whereFormats = [] ): mixed { return $this->base->update( $table, $data, $where, $formats, $whereFormats ); }
	public function get_col( string $sql ): array { return $this->base->get_col( $sql ); }

	public function suppress_errors( bool $suppress = true ): bool {
		$previous = $this->errorsSuppressed;
		$this->errorsSuppressed = $suppress;
		return $previous;
	}

	public function get_row( string $sql, mixed $output = null ): mixed {
		if ( preg_match( '/^\s*SHOW\s+ERRORS\s+LIMIT\s+1\s*$/i', $sql ) ) {
			$this->trace[] = [ 'kind' => 'diagnostic_read', 'code' => $this->lastErrorCode ];
			if ( null === $this->lastErrorCode ) return null;
			return [ 'Code' => $this->lastErrorCode, 'Message' => 'private fixture server diagnostic' ];
		}
		if ( preg_match( '/^\s*SELECT\s+IS_USED_LOCK\(/i', $sql ) && str_contains( strtoupper( $sql ), 'CONNECTION_ID()' ) ) {
			return $this->base->get_row( $sql, $output );
		}
		$table = self::table_name( $sql );
		$this->tableReads[$table] = ( $this->tableReads[$table] ?? 0 ) + 1;
		$this->trace[] = [ 'kind' => 'read', 'table' => $table, 'locked' => (bool) preg_match( '/\\bFOR\\s+UPDATE\\b/i', $sql ) ];
		$mode = $this->take_mode( $this->readModes, $table );
		if ( null !== $mode ) {
			$this->base->last_error = (string) ( $mode['error'] ?? '' );
			if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture scoped read failure' );
			if ( array_key_exists( 'result', $mode ) ) return $mode['result'];
		}
		return $this->base->get_row( $sql, $output );
	}

	public function get_results( string $sql, mixed $output = null ): mixed {
		$table = self::table_name( $sql );
		$this->tableReads[$table] = ( $this->tableReads[$table] ?? 0 ) + 1;
		$this->trace[] = [ 'kind' => 'read_rows', 'table' => $table, 'locked' => (bool) preg_match( '/\\bFOR\\s+UPDATE\\b/i', $sql ) ];
		if ( str_contains( strtolower( $sql ), 'show table status' ) || str_contains( strtolower( $sql ), 'information_schema.tables' ) ) {
			$rows = [];
			foreach ( $this->engines as $name => $engine ) $rows[] = (object) [ 'table_name' => $name, 'table_engine' => $engine, 'Name' => $name, 'TABLE_NAME' => $name, 'Engine' => $engine, 'ENGINE' => $engine ];
			return $rows;
		}
		$mode = $this->take_mode( $this->readModes, $table );
		if ( null !== $mode ) {
			$this->base->last_error = (string) ( $mode['error'] ?? '' );
			if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture scoped read failure' );
			if ( array_key_exists( 'result', $mode ) ) return $mode['result'];
		}
		if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) {
			$rows = array_values( array_map( static fn( object $row ): object => clone $row, array_filter( $this->participants, fn( object $row ): bool => self::matches_where( $row, self::parse_where( $sql ) ) ) ) );
			$this->trace[array_key_last( $this->trace )]['selected_rows'] = array_map( static fn( object $row ): array => [ (int) $row->id, (int) $row->meeting_id, (int) $row->group_id ], $rows );
			$this->trace[array_key_last( $this->trace )]['where'] = self::parse_where( $sql );
			return $rows;
		}
		if ( str_ends_with( $table, 'iarf_poll_responses' ) ) {
			return array_values( array_map( static fn( object $row ): object => clone $row, array_filter( $this->pollResponses, fn( object $row ): bool => self::matches_where( $row, self::parse_where( $sql ) ) ) ) );
		}
		$rows = $this->base->get_results( $sql, $output );
		if ( is_array( $rows ) ) $this->trace[array_key_last( $this->trace )]['selected_rows'] = array_map( static fn( object $row ): array => [ (int) $row->id, (int) $row->meeting_id, (int) $row->group_id ], array_filter( $rows, 'is_object' ) );
		return $rows;
	}

	public function get_var( string $sql ): mixed {
		$this->probeCount++;
		$lower = strtolower( $sql );
		if ( str_contains( $lower, 'autocommit' ) ) return $this->probe( 'autocommit', $this->autocommitValue );
		if ( str_contains( $lower, 'in_transaction' ) || str_contains( $lower, 'in transaction' ) ) {
			$state = $this->inTransaction ? 1 : 0;
			return $this->probe( 'transaction_state', $state );
		}
		if ( preg_match( '/SHOW\\s+TABLES\\s+LIKE/i', $sql ) ) return $this->base->get_var( $sql );
		if ( str_contains( $lower, 'get_lock(' ) || str_contains( $lower, 'release_lock(' ) ) return $this->base->get_var( $sql );
		if ( str_contains( $lower, 'count(*)' ) && str_contains( $lower, 'poll_responses' ) ) return count( $this->pollResponses );
		if ( str_contains( $lower, 'iarf_poll_responses' ) ) {
			$where = self::parse_where( $sql );
			$rows = array_values( array_filter( $this->pollResponses, fn( object $row ): bool => self::matches_where( $row, $where ) ) );
			$field = self::selected_field( $sql );
			return isset( $rows[0] ) && property_exists( $rows[0], $field ) ? $rows[0]->{$field} : null;
		}
		$table = self::table_name( $sql );
		if ( str_ends_with( $table, 'bp_activity' ) ) {
			$id = self::parse_where( $sql )['id'] ?? null;
			if ( null !== $id && 'deleted' === ( $GLOBALS['meeting_creation_activity_delete_state'][(int) $id] ?? '' ) ) return null;
			return $this->base->get_var( $sql );
		}
		if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) {
			$rows = array_values( array_filter( $this->participants, fn( object $row ): bool => self::matches_where( $row, self::parse_where( $sql ) ) ) );
			$field = self::selected_field( $sql );
			return isset( $rows[0] ) && property_exists( $rows[0], $field ) ? $rows[0]->{$field} : null;
		}
		if ( $this->is_fixture_table( $table ) ) {
			$row = $this->get_row( $sql );
			$field = self::selected_field( $sql );
			return is_object( $row ) && property_exists( $row, $field ) ? $row->{$field} : null;
		}
		return $this->base->get_var( $sql );
	}

	public function query( string $sql ): mixed {
		$this->base->last_error = '';
		$this->lastErrorCode = null;
		$normalized = strtoupper( trim( preg_replace( '/\\s+/', ' ', $sql ) ?? $sql ) );
		if ( preg_match( '/^(START TRANSACTION|BEGIN)(?:\\s|$)/', $normalized ) ) return $this->start_transaction( $sql );
		if ( preg_match( '/^COMMIT(?:\\s|$)/', $normalized ) ) return $this->commit_transaction( $sql );
		if ( preg_match( '/^ROLLBACK(?:\\s|$)/', $normalized ) && ! preg_match( '/^ROLLBACK\\s+TO\\b/', $normalized ) ) return $this->rollback_transaction( $sql );
		if ( preg_match( '/^SAVEPOINT\\s+`?([A-Z0-9_]+)`?/i', trim( $sql ), $match ) ) return $this->savepoint( $sql, $match[1] );
		if ( preg_match( '/^RELEASE\\s+SAVEPOINT\\s+`?([A-Z0-9_]+)`?/i', trim( $sql ), $match ) ) return $this->release_savepoint( $sql, $match[1] );
		if ( preg_match( '/^DELETE\\s+FROM\\s+`?([\\w]+)`?/i', trim( $sql ), $match ) ) {
			$table = $match[1];
			$this->tableWrites[$table] = ( $this->tableWrites[$table] ?? 0 ) + 1;
			$this->trace[] = [ 'kind' => 'delete', 'table' => $table ];
			$mode = $this->take_mode( $this->deleteModes, $table );
			if ( null !== $mode ) {
				$result = $this->apply_delete_mode( $mode, $table, $sql );
				$this->trace[] = [ 'kind' => 'delete_result', 'table' => $table, 'result' => is_int( $result ) ? $result : get_debug_type( $result ) ];
				return $result;
			}
			if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) {
				$result = $this->delete_participants_sql( $table, $sql );
				$this->trace[] = [ 'kind' => 'delete_result', 'table' => $table, 'result' => $result ];
				return $result;
			}
			if ( str_ends_with( $table, 'iarf_poll_responses' ) ) {
				$result = $this->delete_poll_responses_sql( $sql );
				$this->trace[] = [ 'kind' => 'delete_result', 'table' => $table, 'result' => $result ];
				return $result;
			}
			$result = $this->base->query( $sql );
			$this->trace[] = [ 'kind' => 'delete_result', 'table' => $table, 'result' => is_int( $result ) ? $result : get_debug_type( $result ) ];
			return $result;
		}
		return $this->base->query( $sql );
	}

	public function delete( string $table, array $where, array $whereFormats = [] ): mixed {
		$this->base->last_error = '';
		$this->tableWrites[$table] = ( $this->tableWrites[$table] ?? 0 ) + 1;
		$this->trace[] = [ 'kind' => 'delete_api', 'table' => $table ];
		$mode = $this->take_mode( $this->deleteModes, $table );
		if ( null !== $mode ) {
			if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture scoped delete failure' );
			if ( ! empty( $mode['apply'] ) ) {
				if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) $result = $this->delete_participants_where( $where, $table );
				else $result = $this->base->delete( $table, $where, $whereFormats );
				unset( $result );
			}
			if ( array_key_exists( 'error', $mode ) ) $this->base->last_error = (string) $mode['error'];
			return array_key_exists( 'result', $mode ) ? $mode['result'] : false;
		}
		if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) {
			return $this->delete_participants_where( $where, $table );
		}
		if ( str_ends_with( $table, 'iarf_poll_responses' ) ) {
			return $this->delete_responses_where( $where );
		}
		return $this->base->delete( $table, $where, $whereFormats );
	}

	private function probe( string $name, mixed $healthyValue ): mixed {
		$this->trace[] = [ 'kind' => 'probe', 'name' => $name ];
		$mode = $this->take_mode( $this->probeModes, $name );
		if ( null === $mode ) return $healthyValue;
		$this->base->last_error = (string) ( $mode['error'] ?? '' );
		if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture connection-state probe failure' );
		return array_key_exists( 'result', $mode ) ? $mode['result'] : null;
	}

	private function start_transaction( string $sql ): mixed {
		$this->trace[] = [ 'kind' => 'start', 'sql_sha256' => hash( 'sha256', $sql ) ];
		$this->transactionStarts++;
		$this->lastErrorCode = null;
		$mode = $this->take_mode( $this->transactionModes, 'start' );
		if ( null !== $mode && isset( $mode['result'] ) && ! empty( $mode['no_state_change'] ) ) return $this->record_transaction_result( 'start', $mode['result'] );
		if ( null !== $mode && ! empty( $mode['throw'] ) ) { $this->transactionResults['start'][] = 'throw'; throw new RuntimeException( 'private fixture START failure' ); }
		if ( null !== $mode && array_key_exists( 'result', $mode ) && ! in_array( $mode['result'], [ 0, 1, '0', '1' ], true ) ) return $this->record_transaction_result( 'start', $mode['result'] );
		if ( ! $this->autocommit || $this->inTransaction ) { $this->base->last_error = 'private fixture transaction admission diagnostic'; return $this->record_transaction_result( 'start', false ); }
		$this->baseSnapshot = $this->capture_state();
		$this->inTransaction = true;
		if ( is_callable( $this->afterStart ) ) ( $this->afterStart )( $this );
		return $this->record_transaction_result( 'start', null !== $mode && array_key_exists( 'result', $mode ) ? $mode['result'] : 0 );
	}

	private function commit_transaction( string $sql ): mixed {
		$this->trace[] = [ 'kind' => 'commit', 'sql_sha256' => hash( 'sha256', $sql ) ];
		$this->transactionCommits++;
		$this->lastErrorCode = null;
		$mode = $this->take_mode( $this->transactionModes, 'commit' );
		if ( null !== $mode && ! empty( $mode['throw'] ) ) { $this->transactionResults['commit'][] = 'throw'; throw new RuntimeException( 'private fixture COMMIT failure' ); }
		if ( ! $this->inTransaction ) { $this->base->last_error = 'private fixture commit without active transaction'; return $this->record_transaction_result( 'commit', false ); }
		$committed = null === $mode || ! empty( $mode['apply'] );
		if ( $committed ) { $this->baseSnapshot = []; $this->savepoints = []; $this->inTransaction = false; }
		if ( is_callable( $this->afterCommit ) ) ( $this->afterCommit )( $this, $committed );
		if ( null !== $mode ) {
			$this->base->last_error = (string) ( $mode['error'] ?? '' );
			return $this->record_transaction_result( 'commit', $mode['result'] ?? false );
		}
		return $this->record_transaction_result( 'commit', 0 );
	}

	private function rollback_transaction( string $sql ): mixed {
		$this->trace[] = [ 'kind' => 'rollback', 'sql_sha256' => hash( 'sha256', $sql ) ];
		$this->transactionRollbacks++;
		$this->lastErrorCode = null;
		$mode = $this->take_mode( $this->transactionModes, 'rollback' );
		if ( null !== $mode && ! empty( $mode['throw'] ) ) { $this->transactionResults['rollback'][] = 'throw'; throw new RuntimeException( 'private fixture ROLLBACK failure' ); }
		if ( null !== $mode && array_key_exists( 'result', $mode ) && 0 !== $mode['result'] ) return $this->record_transaction_result( 'rollback', $mode['result'] );
		if ( $this->inTransaction && $this->baseSnapshot ) $this->restore_state( $this->baseSnapshot );
		$this->baseSnapshot = []; $this->savepoints = []; $this->inTransaction = false;
		$this->base->last_error = (string) ( $mode['error'] ?? '' );
		return $this->record_transaction_result( 'rollback', null !== $mode && array_key_exists( 'result', $mode ) ? $mode['result'] : 0 );
	}

	private function record_transaction_result( string $operation, mixed $result ): mixed {
		$this->transactionResults[$operation][] = is_scalar( $result ) || null === $result ? $result : get_debug_type( $result );
		$this->trace[array_key_last( $this->trace )]['result_type'] = get_debug_type( $result );
		$this->trace[array_key_last( $this->trace )]['result'] = is_scalar( $result ) || null === $result ? $result : get_debug_type( $result );
		$this->trace[array_key_last( $this->trace )]['active_after'] = $this->inTransaction;
		return $result;
	}

	private function savepoint( string $sql, string $name ): mixed {
		$this->trace[] = [ 'kind' => 'savepoint', 'name_sha256' => hash( 'sha256', $name ) ];
		$mode = $this->take_mode( $this->transactionModes, 'savepoint' );
		if ( null !== $mode && ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture SAVEPOINT failure' );
		$this->lastErrorCode = null;
		if ( ! $this->inTransaction ) {
			// MySQL/MariaDB accept this statement as a no-op when idle. The
			// subsequent RELEASE error is the only idle-state evidence.
			if ( null !== $mode && array_key_exists( 'result', $mode ) ) return $mode['result'];
			return 0;
		}
		$this->savepoints[$name] = $this->capture_state();
		return null !== $mode && array_key_exists( 'result', $mode ) ? $mode['result'] : 0;
	}

	private function release_savepoint( string $sql, string $name ): mixed {
		$this->trace[] = [ 'kind' => 'release_savepoint', 'name_sha256' => hash( 'sha256', $name ) ];
		$mode = $this->take_mode( $this->transactionModes, 'release_savepoint' );
		if ( null !== $mode && ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture savepoint release failure' );
		$this->lastErrorCode = null;
		if ( ! $this->inTransaction ) {
			$this->base->last_error = 'private fixture unknown savepoint';
			$this->lastErrorCode = 1305;
			return false;
		}
		if ( ! isset( $this->savepoints[$name] ) ) { $this->base->last_error = 'private fixture unknown savepoint'; $this->lastErrorCode = 1305; return false; }
		unset( $this->savepoints[$name] );
		return null !== $mode && array_key_exists( 'result', $mode ) ? $mode['result'] : 0;
	}

	private function apply_delete_mode( array $mode, string $table, string $sql ): mixed {
		if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private fixture scoped delete failure' );
		if ( ! empty( $mode['apply'] ) ) {
			if ( str_ends_with( $table, 'iarf_group_meeting_participants' ) ) $this->delete_participants_sql( $table, $sql );
			elseif ( str_ends_with( $table, 'iarf_poll_responses' ) ) $this->delete_poll_responses_sql( $sql );
			else $this->base->query( $sql );
		}
		if ( array_key_exists( 'error', $mode ) ) $this->base->last_error = (string) $mode['error'];
		return array_key_exists( 'result', $mode ) ? $mode['result'] : false;
	}

	private function delete_participants_sql( string $table, string $sql ): int {
		$where = self::parse_where( $sql );
		return $this->delete_participants_where( $where, $table );
	}

	private function delete_participants_where( array $where, string $table ): int {
		$deleted = 0;
		foreach ( $this->participants as $key => $row ) {
			if ( self::matches_where( $row, $where ) ) { unset( $this->participants[$key] ); $deleted++; }
		}
		$this->trace[] = [ 'kind' => 'delete_applied', 'table' => $table, 'rows' => $deleted ];
		return $deleted;
	}

	private function delete_poll_responses_sql( string $sql ): int {
		return $this->delete_responses_where( self::parse_where( $sql ) );
	}

	private function delete_responses_where( array $where ): int {
		$deleted = 0;
		foreach ( $this->pollResponses as $key => $row ) if ( self::matches_where( $row, $where ) ) { unset( $this->pollResponses[$key] ); $deleted++; }
		return $deleted;
	}

	private function capture_state(): array {
		$state = [];
		foreach ( [ 'meetings', 'artifacts', 'polls', 'activities', 'claims' ] as $property ) $state[$property] = self::clone_rows( $this->base->{$property} );
		$state['participants'] = self::clone_rows( $this->participants );
		$state['pollResponses'] = self::clone_rows( $this->pollResponses );
		return $state;
	}

	private function restore_state( array $state ): void {
		foreach ( [ 'meetings', 'artifacts', 'polls', 'activities', 'claims' ] as $property ) $this->base->{$property} = self::clone_rows( $state[$property] ?? [] );
		$this->participants = self::clone_rows( $state['participants'] ?? [] );
		$this->pollResponses = self::clone_rows( $state['pollResponses'] ?? [] );
	}

	private static function clone_rows( array $rows ): array {
		$copy = [];
		foreach ( $rows as $key => $row ) $copy[$key] = is_object( $row ) ? clone $row : $row;
		return $copy;
	}

	public static function clone_rows_for_report( array $rows ): array {
		$copy = [];
		foreach ( $rows as $key => $row ) {
			if ( is_object( $row ) ) $copy[$key] = clone $row;
			elseif ( is_array( $row ) ) $copy[$key] = self::clone_rows_for_report( $row );
			else $copy[$key] = $row;
		}
		return $copy;
	}

	private function take_mode( array &$modes, string $key ): ?array {
		if ( empty( $modes[$key] ) ) return null;
		$mode = array_shift( $modes[$key] );
		if ( is_string( $mode ) ) return match ( $mode ) {
			'throw' => [ 'throw' => true ], 'false' => [ 'result' => false ], 'null' => [ 'result' => null ],
			'zero_drop' => [ 'result' => 0 ], 'two' => [ 'result' => 2 ], 'string_one' => [ 'result' => '1' ],
			'malformed' => [ 'result' => [ 'affected_rows' => 1 ] ],
			'diagnostic' => [ 'result' => 0, 'apply' => true, 'error' => 'private fixture SQL diagnostic' ],
			'diagnostic_no_write' => [ 'result' => 0, 'error' => 'private fixture SQL diagnostic' ],
			default => [ 'result' => $mode ],
		};
		return is_array( $mode ) ? $mode : [ 'result' => null ];
	}

	private static function is_fixture_table( string $table ): bool {
		return str_ends_with( $table, 'iarf_group_meetings' ) || str_ends_with( $table, 'iarf_group_meeting_artifacts' ) || str_ends_with( $table, 'iarf_group_meeting_participants' ) || str_ends_with( $table, 'iarf_polls' );
	}

	private static function table_name( string $sql ): string {
		if ( preg_match( '/(?:FROM|UPDATE|DELETE\\s+FROM)\\s+`?([\\w]+)`?/i', $sql, $match ) ) return $match[1];
		return '';
	}

	private static function selected_field( string $sql ): string {
		return preg_match( '/SELECT\\s+(?:[a-z]+\\.)?`?([a-z_][a-z0-9_]*)`?/i', $sql, $match ) ? $match[1] : 'id';
	}

	private static function parse_where( string $sql ): array {
		$where = [];
		if ( ! preg_match( '/\\bWHERE\\b(.+?)(?:\\bORDER\\s+BY\\b|\\bLIMIT\\b|\\bFOR\\s+UPDATE\\b|$)/is', $sql, $whereMatch ) ) return $where;
		$clause = trim( $whereMatch[1] );
		if ( preg_match_all( "/(?:^|\\bAND\\s+)(?:[a-z]+\\.)?`?([a-z_][a-z0-9_]*)`?\\s*(?:=\\s*|IS\\s+)(NULL|-?\\d+|'(?:''|[^'])*')/i", $clause, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) $where[$match[1]] = self::decode_value( $match[2] );
		}
		if ( preg_match_all( "/CAST\\s*\\(\\s*(?:[a-z]+\\.)?`?([a-z_][a-z0-9_]*)`?\\s+AS\\s+BINARY\\s*\\)\\s*=\\s*CAST\\s*\\(\\s*(NULL|-?\\d+|'(?:''|[^'])*')\\s+AS\\s+BINARY\\s*\\)/i", $clause, $binaryMatches, PREG_SET_ORDER ) ) {
			foreach ( $binaryMatches as $match ) $where[$match[1]] = self::decode_value( $match[2] );
		}
		return $where;
	}

	private static function decode_value( string $value ): mixed {
		if ( 'NULL' === strtoupper( $value ) ) return null;
		if ( preg_match( '/^-?\\d+$/', $value ) ) return (int) $value;
		if ( strlen( $value ) >= 2 && "'" === $value[0] && "'" === substr( $value, -1 ) ) return str_replace( "''", "'", substr( $value, 1, -1 ) );
		return $value;
	}

	private static function matches_where( object $row, array $where ): bool {
		$numeric = [ 'id', 'meeting_id', 'group_id', 'user_id', 'poll_id', 'bp_group_id', 'created_by', 'updated_by', 'response_id' ];
		foreach ( $where as $field => $expected ) {
			if ( ! property_exists( $row, (string) $field ) ) return false;
			$actual = $row->{$field};
			if ( null === $expected ) { if ( null !== $actual ) return false; }
			elseif ( in_array( (string) $field, $numeric, true ) ) { if ( null === $actual || (int) $actual !== (int) $expected ) return false; }
			elseif ( (string) $actual !== (string) $expected ) return false;
		}
		return true;
	}
}

function meeting_deletion_assert( bool $condition, string $message ): void {
	$GLOBALS['meeting_deletion_assertions']++;
	if ( ! $condition ) throw new RuntimeException( $message );
}

function meeting_deletion_snapshot_rows( array $rows, callable $predicate ): array {
	$snapshot = [];
	foreach ( $rows as $key => $row ) {
		if ( ! is_object( $row ) || ! $predicate( $row ) ) continue;
		$values = get_object_vars( clone $row );
		ksort( $values );
		$snapshot[(int) ( $row->id ?? $row->poll_id ?? $key )] = $values;
	}
	ksort( $snapshot );
	return $snapshot;
}

function meeting_deletion_fixture_seed( array $meetingOverrides = [], bool $includeArtifact = true ): array {
	$meeting = array_merge( [
		'id' => 500, 'group_id' => 42, 'title' => 'Deletion fixture meeting', 'storage_provider' => 'gdrive',
		'gdrive_parent_id' => 'root-fixture', 'gdrive_folder_id' => 'meeting-folder-500', 'gdrive_folder_name' => 'Meeting folder',
		'activity_id' => 900, 'calendar_event_id' => 0, 'export_to_calendar' => 0, 'scheduling_poll_id' => 700,
	], $meetingOverrides );
	$service = meeting_artifact_reset( $meeting );
	$base = $GLOBALS['wpdb'];
	meeting_creation_seed_meeting( [ 'id' => 501, 'group_id' => 43, 'title' => 'Foreign meeting', 'storage_provider' => 'local', 'local_storage_key' => 'group-43/meeting-501', 'activity_id' => 901, 'calendar_event_id' => 0, 'scheduling_poll_id' => 701 ] );
	meeting_creation_seed_activity( 900, [ 'user_id' => 77, 'item_id' => 42, 'secondary_item_id' => 500, 'type' => 'new_group_meeting', 'content' => 'Target activity bytes.' ] );
	meeting_creation_seed_activity( 901, [ 'user_id' => 88, 'item_id' => 43, 'secondary_item_id' => 501, 'type' => 'new_group_meeting', 'content' => 'Foreign activity bytes.' ] );
	$base->polls[700] = (object) [ 'poll_id' => 700, 'bp_group_id' => 42, 'meeting_id' => 500, 'created_by' => 77, 'title' => 'Target scheduling poll', 'status' => 'open' ];
	$base->polls[701] = (object) [ 'poll_id' => 701, 'bp_group_id' => 43, 'meeting_id' => 501, 'created_by' => 88, 'title' => 'Foreign scheduling poll', 'status' => 'open' ];
	$GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] = (object) [ 'id' => 'meeting-folder-500', 'name' => 'Meeting folder', 'mimeType' => 'application/vnd.google-apps.folder' ];
	$db = new Meeting_Deletion_Fixture_DB( $base );
	$GLOBALS['wpdb'] = $db;
	$db->participants = [
		100 => (object) [ 'id' => 100, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 77, 'role' => 'host', 'status' => 'active' ],
		101 => (object) [ 'id' => 101, 'meeting_id' => 500, 'group_id' => 42, 'user_id' => 78, 'role' => 'invitee', 'status' => 'invited' ],
		102 => (object) [ 'id' => 102, 'meeting_id' => 501, 'group_id' => 43, 'user_id' => 88, 'role' => 'host', 'status' => 'active' ],
	];
	$db->pollResponses = [
		800 => (object) [ 'id' => 800, 'response_id' => 800, 'poll_id' => 700, 'user_id' => 77, 'response' => '2026-10-04 09:00:00' ],
		801 => (object) [ 'id' => 801, 'response_id' => 801, 'poll_id' => 701, 'user_id' => 88, 'response' => '2026-10-05 09:00:00' ],
	];
	$GLOBALS['meeting_creation_activity_deletes'] = [];
	$GLOBALS['meeting_creation_activity_delete_state'] = [];
	$GLOBALS['meeting_creation_bp_activity_delete_mode'] = 'normal';
	$GLOBALS['meeting_deletion_target_id'] = 500;
	if ( $includeArtifact ) [ $upload, $artifact ] = meeting_artifact_seed_registered_local( $service );
	else { $upload = null; $artifact = null; }
	$foreignArtifact = meeting_artifact_seed_row( [ 'meeting_id' => 501, 'group_id' => 43, 'provider' => 'external', 'origin' => 'external_link', 'title' => 'Foreign artifact', 'url' => 'https://vendor.example.test/foreign' ] );
	$sourcePath = is_object( $artifact ) ? (string) $artifact->path : '';
	$derivativePath = '';
	if ( is_object( $artifact ) ) {
		$derivativePath = meeting_artifact_test_path( 'work/meeting-artifacts/artifact-' . (int) $artifact->id . '/deletion-fixture-derivative.bin' );
		$derivativeDir = dirname( $derivativePath );
		if ( ! is_dir( $derivativeDir ) && ! mkdir( $derivativeDir, 0700, true ) && ! is_dir( $derivativeDir ) ) throw new RuntimeException( 'Could not create the derivative fixture directory.' );
		if ( false === file_put_contents( $derivativePath, 'synthetic derivative bytes' ) ) throw new RuntimeException( 'Could not create the derivative fixture file.' );
		$GLOBALS['meeting_artifact_fixture']['jobs'][(int) $artifact->id] = [ 'reason' => 'deletion_fixture' ];
	}
	$GLOBALS['meeting_deletion_events'] = [
		990 => [ 'id' => 990, 'source_type' => 'iarf_meeting', 'source_id' => 500, 'source_sub_id' => 42, 'title' => 'Target event' ],
		991 => [ 'id' => 991, 'source_type' => 'iarf_meeting', 'source_id' => 501, 'source_sub_id' => 43, 'title' => 'Foreign event' ],
	];
	$GLOBALS['meeting_deletion_events_calls'] = [];
	$GLOBALS['meeting_deletion_event_delete_mode'] = 'normal';
	return [
		'service' => $service,
		'db' => $db,
		'base' => $base,
		'meeting' => clone $base->meetings[500],
		'artifact' => is_object( $artifact ) ? clone $base->artifacts[(int) $artifact->id] : null,
		'artifact_upload' => $upload,
		'foreign_artifact' => clone $base->artifacts[(int) $foreignArtifact->id],
		'source_path' => $sourcePath,
		'source_sha256' => '' !== $sourcePath ? ( hash_file( 'sha256', $sourcePath ) ?: '' ) : '',
		'derivative_path' => $derivativePath,
		'derivative_sha256' => '' !== $derivativePath ? ( hash_file( 'sha256', $derivativePath ) ?: '' ) : '',
		'media_object' => is_object( $artifact ) ? IARF_Media_Registry::get_object_by_uuid( (string) $artifact->media_object_uuid ) : null,
	];
}

function meeting_deletion_foreign_snapshot( Meeting_Deletion_Fixture_DB $db ): array {
	return [
		'meeting' => meeting_creation_row_snapshot( $db->meetings[501] ),
		'artifacts' => meeting_deletion_snapshot_rows( $db->artifacts, static fn( object $row ): bool => 501 === (int) $row->meeting_id ),
		'participants' => meeting_deletion_snapshot_rows( $db->participants, static fn( object $row ): bool => 501 === (int) $row->meeting_id ),
		'poll' => meeting_creation_row_snapshot( $db->polls[701] ),
		'poll_responses' => meeting_deletion_snapshot_rows( $db->pollResponses, static fn( object $row ): bool => 701 === (int) $row->poll_id ),
		'activity' => meeting_creation_row_snapshot( $db->activities[901] ),
	];
}

function meeting_deletion_local_snapshot( Meeting_Deletion_Fixture_DB $db, int $meetingId = 500 ): array {
	return [
		'meeting' => isset( $db->meetings[$meetingId] ) ? meeting_creation_row_snapshot( $db->meetings[$meetingId] ) : null,
		'artifacts' => meeting_deletion_snapshot_rows( $db->artifacts, static fn( object $row ): bool => $meetingId === (int) $row->meeting_id ),
		'participants' => meeting_deletion_snapshot_rows( $db->participants, static fn( object $row ): bool => $meetingId === (int) $row->meeting_id ),
		'polls' => meeting_deletion_snapshot_rows( $db->polls, static fn( object $row ): bool => $meetingId === (int) $row->meeting_id ),
	];
}

function meeting_deletion_capture_state( array $seed ): array {
	$db = $seed['db'];
	$base = $seed['base'];
	return [
		'local_rows' => meeting_deletion_local_snapshot( $db ),
		'foreign_rows' => meeting_deletion_foreign_snapshot( $db ),
		'activities' => meeting_deletion_snapshot_rows( $base->activities, static fn( object $row ): bool => in_array( (int) $row->secondary_item_id, [ 500, 501 ], true ) ),
		'poll_responses' => meeting_deletion_snapshot_rows( $db->pollResponses, static fn( object $row ): bool => in_array( (int) $row->poll_id, [ 700, 701 ], true ) ),
		'events' => $GLOBALS['meeting_deletion_events'],
		'drive_files' => Meeting_Deletion_Fixture_DB::clone_rows_for_report( $GLOBALS['meeting_creation_drive']['files'] ),
		'registry' => Meeting_Deletion_Fixture_DB::clone_rows_for_report( $GLOBALS['meeting_artifact_fixture']['registry'] ),
		'driver_blobs' => Meeting_Deletion_Fixture_DB::clone_rows_for_report( $GLOBALS['meeting_artifact_fixture']['driver']['blobs'] ),
		'jobs' => $GLOBALS['meeting_artifact_fixture']['jobs'],
		'activity_delete_state' => $GLOBALS['meeting_creation_activity_delete_state'],
		'files' => [
			'source_exists' => '' !== $seed['source_path'] && is_file( $seed['source_path'] ),
			'source_sha256' => '' !== $seed['source_path'] && is_file( $seed['source_path'] ) ? ( hash_file( 'sha256', $seed['source_path'] ) ?: '' ) : '',
			'derivative_exists' => '' !== $seed['derivative_path'] && is_file( $seed['derivative_path'] ),
			'derivative_sha256' => '' !== $seed['derivative_path'] && is_file( $seed['derivative_path'] ) ? ( hash_file( 'sha256', $seed['derivative_path'] ) ?: '' ) : '',
		],
	];
}

function meeting_deletion_digest( mixed $value ): string {
	return hash( 'sha256', serialize( $value ) );
}

function meeting_deletion_assert_state_equal( array $expected, array $actual, string $message ): void {
	meeting_deletion_assert( serialize( $expected ) === serialize( $actual ), $message );
}

function meeting_deletion_assert_locks_balanced( Meeting_Deletion_Fixture_DB $db ): void {
	meeting_deletion_assert( 0 === array_sum( $db->locks ), 'meeting deletion leaked a named resource lock' );
	$gets = array_values( array_filter( $db->lock_calls, static fn( array $call ): bool => 'get' === $call['method'] ) );
	$releases = array_values( array_filter( $db->lock_calls, static fn( array $call ): bool => 'release' === $call['method'] ) );
	meeting_deletion_assert( count( $gets ) === count( $releases ), 'meeting deletion acquired and released different numbers of locks' );
}

function meeting_deletion_assert_safe_error( mixed $result, array $known = [] ): array {
	meeting_deletion_assert( is_wp_error( $result ), 'meeting deletion failure was reported as success' );
	$data = $result->get_error_data();
	meeting_deletion_assert( is_array( $data ), 'meeting deletion error omitted structured context' );
	foreach ( $known as $field => $value ) meeting_deletion_assert( array_key_exists( $field, $data ) && (string) $data[$field] === (string) $value, "meeting deletion error omitted known {$field}" );
	$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
	foreach ( [ 'private fixture SQL diagnostic', 'private fixture scoped delete', 'private fixture scoped read', 'private fixture GDrive', 'Private Drive fixture error.', 'private fixture activity deletion fault', (string) IARF_NETWORK_MEETING_STORAGE_DIR, 'https://drive.example.test', 'https://vendor.example.test' ] as $secret ) meeting_deletion_assert( '' === $secret || ! str_contains( $encoded, $secret ), 'meeting deletion error exposed a private diagnostic, provider URL, or local path' );
	return $data;
}

function meeting_deletion_no_external_effects(): bool {
	return [] === $GLOBALS['meeting_creation_drive']['calls']
		&& [] === ( $GLOBALS['meeting_creation_activity_deletes'] ?? [] )
		&& [] === ( $GLOBALS['meeting_deletion_events_calls'] ?? [] )
		&& [] === ( $GLOBALS['meeting_creation_effects']['calendar_calls'] ?? [] )
		&& [] === array_filter( $GLOBALS['meeting_creation_effects']['hooks'] ?? [], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' )
		&& [] === array_filter( $GLOBALS['meeting_artifact_fixture']['driver']['calls'] ?? [], static fn( array $call ): bool => 'delete' === ( $call['method'] ?? '' ) );
}

function meeting_deletion_measurements( Meeting_Deletion_Fixture_DB $db ): array {
	$drive = [];
	foreach ( $GLOBALS['meeting_creation_drive']['calls'] as $call ) $drive[$call['method']] = ( $drive[$call['method']] ?? 0 ) + 1;
	$driver = [];
	foreach ( $GLOBALS['meeting_artifact_fixture']['driver']['calls'] as $call ) $driver[$call['method']] = ( $driver[$call['method']] ?? 0 ) + 1;
	$registry = [];
	foreach ( $GLOBALS['meeting_artifact_fixture']['registry']['calls'] as $call ) $registry[$call] = ( $registry[$call] ?? 0 ) + 1;
	return [
		'database' => [ 'delegated_reads' => $db->read_count, 'delegated_writes' => $db->write_count, 'adapter_table_reads' => $db->tableReads, 'adapter_table_writes' => $db->tableWrites, 'queries' => count( $db->queries ), 'transaction_starts' => $db->transactionStarts, 'commits' => $db->transactionCommits, 'rollbacks' => $db->transactionRollbacks, 'active_transaction' => $db->inTransaction, 'connection_probes' => $db->probeCount ],
		'provider_calls' => $drive,
		'calendar_source_calls' => count( $GLOBALS['meeting_deletion_events_calls'] ?? [] ),
		'registry_calls' => $registry,
		'driver_calls' => $driver,
		'queued_jobs' => count( $GLOBALS['meeting_artifact_fixture']['jobs'] ),
		'job_calls' => count( $GLOBALS['meeting_artifact_fixture']['job_calls'] ),
		'activity_deletes' => count( $GLOBALS['meeting_creation_activity_deletes'] ?? [] ),
		'locks' => [ 'gets' => count( array_filter( $db->lock_calls, static fn( array $call ): bool => 'get' === $call['method'] ) ), 'releases' => count( array_filter( $db->lock_calls, static fn( array $call ): bool => 'release' === $call['method'] ) ), 'outstanding' => array_sum( $db->locks ) ],
	];
}

function meeting_deletion_record( string $name, mixed $result, Meeting_Deletion_Fixture_DB $db, array $extra = [] ): void {
	$normalized = is_wp_error( $result )
		? [ 'error' => $result->get_error_code(), 'status' => (int) ( ( is_array( $result->get_error_data() ) ? $result->get_error_data() : [] )['status'] ?? 0 ), 'error_data' => array_intersect_key( is_array( $result->get_error_data() ) ? $result->get_error_data() : [], array_flip( [ 'meeting_id', 'group_id', 'artifact_ids', 'scheduling_poll_id', 'calendar_event_id', 'activity_id', 'primary_deleted', 'reconciliation_required', 'reconciliation_stage', 'stage', 'retryable', 'rollback_failed', 'primary_state' ] ) ) ]
		: ( is_array( $result ) ? [ 'success' => $result['success'] ?? null ] : [ 'type' => get_debug_type( $result ) ] );
	$GLOBALS['meeting_deletion_cases'][$name] = [ 'result' => $normalized, 'measurements' => meeting_deletion_measurements( $db ), 'operation_trace' => $db->trace ] + $extra;
}

function meeting_deletion_assert_cleanup_error( mixed $result, string $stage, array $known = [] ): array {
	$data = meeting_deletion_assert_safe_error( $result, $known );
	meeting_deletion_assert( 'meeting_deletion_cleanup_failed' === $result->get_error_code(), 'post-commit cleanup did not use its stable error code' );
	meeting_deletion_assert( 503 === (int) ( $data['status'] ?? 0 ) && false === ( $data['retryable'] ?? true ) && true === ( $data['primary_deleted'] ?? false ) && true === ( $data['reconciliation_required'] ?? false ), 'post-commit cleanup error omitted its safe primary-deleted reconciliation state' );
	meeting_deletion_assert( $stage === ( $data['reconciliation_stage'] ?? '' ), 'post-commit cleanup error reported the wrong failing stage' );
	meeting_deletion_assert( isset( $data['artifact_ids'] ) && is_array( $data['artifact_ids'] ) && in_array( 600, array_map( 'intval', $data['artifact_ids'] ), true ), 'post-commit cleanup error omitted the known artifact identity' );
	return $data;
}

function meeting_deletion_assert_store_error( mixed $result, string $stage, array $known = [] ): array {
	$data = meeting_deletion_assert_safe_error( $result, $known );
	meeting_deletion_assert( 'meeting_deletion_failed' === $result->get_error_code() && 503 === (int) ( $data['status'] ?? 0 ), 'transactional deletion failure did not use its safe unavailable response' );
	meeting_deletion_assert( false === ( $data['retryable'] ?? true ) && true === ( $data['reconciliation_required'] ?? false ) && $stage === ( $data['stage'] ?? '' ), 'transactional deletion failure omitted its bounded reconciliation context' );
	return $data;
}

function meeting_deletion_run_group_deleted(): void {
	// The poll's row refuses to go, as it does for a meeting deletion (meeting_deletion_run_cleanup).
	// A deleted group does not ask for its meetings' polls at all: the group's polls are removed with it.
	$seed = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 990, 'export_to_calendar' => 1 ] );
	$db = $seed['db'];
	$db->deleteModes['wp_iarf_polls'][] = 'zero_drop';
	$meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( 42, 500 );
	meeting_deletion_assert( is_object( $meeting ), 'the fixture meeting reads back in the shape a deletion receives' );
	$result = $seed['service']->delete_meeting_of_deleted_group( $meeting );
	meeting_deletion_record( 'group_deleted', $result, $db, [ 'retained_poll_row' => isset( $db->polls[700] ), 'source_exists' => is_file( $seed['source_path'] ) ] );
	meeting_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'a meeting of a deleted group is not blocked by its poll' );
	meeting_deletion_assert( ! isset( $db->meetings[500] ) && ! isset( $db->artifacts[600] ) && ! isset( $db->participants[100] ), 'the meeting, its artifact and its participants were not all removed' );
	meeting_deletion_assert( isset( $db->polls[700] ), 'the scheduling poll was removed by the meeting deletion rather than left for the polls step' );
	meeting_deletion_assert( isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ), 'the meeting folder was trashed in Google when its group was deleted' );
	meeting_deletion_assert( ! isset( $GLOBALS['meeting_deletion_events'][990] ) && isset( $GLOBALS['meeting_deletion_events'][991] ), 'the calendar entry of the meeting was not removed, or a foreign source event was' );
	meeting_deletion_assert( 1 === count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' ) ), 'the deletion was not announced exactly once' );
	meeting_deletion_assert_locks_balanced( $db );
}

function meeting_deletion_run_healthy(): void {
	$seed = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 990, 'export_to_calendar' => 1 ] );
	$db = $seed['db'];
	$beforeForeign = meeting_deletion_foreign_snapshot( $db );
	$beforeForeignHash = meeting_deletion_digest( [ $beforeForeign, $GLOBALS['meeting_deletion_events'][991] ] );
	$GLOBALS['meeting_creation_activity_delete_state'] = [];
	$db->afterStart = static function( Meeting_Deletion_Fixture_DB $connection ): void {
		$GLOBALS['meeting_deletion_start_was_active'] = $connection->inTransaction;
	};
	$result = $seed['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'healthy', $result, $db, [ 'initial_observation' => [ 'state_sha256' => meeting_deletion_digest( meeting_deletion_capture_state( $seed ) ), 'source_exists' => is_file( $seed['source_path'] ), 'derivative_exists' => is_file( $seed['derivative_path'] ) ] ] );
	meeting_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'healthy public meeting deletion did not return the established success response' );
	meeting_deletion_assert( [ 'meeting' => null, 'artifacts' => [], 'participants' => [], 'polls' => [] ] === meeting_deletion_local_snapshot( $db ), 'healthy deletion did not remove the target meeting and both locked child sets' );
	meeting_deletion_assert( [] === array_filter( $db->pollResponses, static fn( object $row ): bool => 700 === (int) $row->poll_id ) && ! isset( $db->polls[700] ), 'healthy deletion did not remove the linked poll and its responses' );
	meeting_deletion_assert( ! isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ), 'healthy deletion did not trash the tracked Drive folder' );
	meeting_deletion_assert( ! isset( $GLOBALS['meeting_deletion_events'][990] ) && isset( $GLOBALS['meeting_deletion_events'][991] ), 'healthy Calendar cleanup deleted the wrong source event or retained the target source event' );
	meeting_deletion_assert( 'deleted' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ), 'healthy deletion did not verify the target activity source as absent' );
	meeting_deletion_assert( ! is_file( $seed['source_path'] ) && ! is_file( $seed['derivative_path'] ), 'healthy deletion retained a local artifact source or derivative file' );
	meeting_deletion_assert( ! isset( $GLOBALS['meeting_artifact_fixture']['jobs'][600] ), 'healthy deletion did not cancel queued artifact derivative work' );
	$mediaObject = IARF_Media_Registry::get_object_by_uuid( (string) $seed['artifact']->media_object_uuid );
	meeting_deletion_assert( is_array( $mediaObject ) && 'orphaned' === ( $mediaObject['state'] ?? '' ) && [] === IARF_Media_Registry::get_references( (int) $mediaObject['id'] ), 'healthy deletion did not detach and orphan the local media object' );
	$foreignAfter = meeting_deletion_foreign_snapshot( $db );
	meeting_deletion_assert_state_equal( $beforeForeign, $foreignAfter, 'healthy deletion mutated foreign meeting, artifact, participant, poll, response, or activity data' );
	meeting_deletion_assert( $beforeForeignHash === meeting_deletion_digest( [ $foreignAfter, $GLOBALS['meeting_deletion_events'][991] ] ), 'healthy deletion changed a foreign Calendar source event' );
	$activityTrace = $GLOBALS['meeting_creation_activity_deletes'][0] ?? [];
	if ( class_exists( 'IARF_Meeting_Deletion_Service', false ) ) {
		meeting_deletion_assert( 900 === (int) ( $activityTrace['id'] ?? 0 ) && true === ( $activityTrace['meeting_absent'] ?? false ) && true === ( $activityTrace['artifacts_absent'] ?? false ) && true === ( $activityTrace['participants_absent'] ?? false ), 'activity cleanup ran before all target SQL rows were committed absent' );
	}
	if ( class_exists( 'IARF_Meeting_Deletion_Store', false ) ) {
		meeting_deletion_assert( true === ( $GLOBALS['meeting_deletion_start_was_active'] ?? false ) && [ 0 ] === $db->transactionResults['start'] && [ 0 ] === $db->transactionResults['commit'], 'healthy transaction did not accept and verify a zero-valued START and COMMIT' );
		$canonicalChildTables = [ 'wp_iarf_group_meeting_artifacts', 'wp_iarf_group_meeting_participants' ];
		$lockedChildReads = array_values( array_filter( $db->trace, static fn( array $entry ): bool => 'read_rows' === ( $entry['kind'] ?? '' ) && true === ( $entry['locked'] ?? false ) && in_array( $entry['table'] ?? '', $canonicalChildTables, true ) ) );
		meeting_deletion_assert( 2 === count( $lockedChildReads ) && [ 'wp_iarf_group_meeting_artifacts', 'wp_iarf_group_meeting_participants' ] === array_column( $lockedChildReads, 'table' ), 'deletion did not lock and scope both canonical child sets' );
		$probeKinds = array_column( $db->trace, 'kind' );
		$savepointPosition = array_search( 'savepoint', $probeKinds, true );
		$releasePosition = array_search( 'release_savepoint', $probeKinds, true );
		$diagnosticPosition = array_search( 'diagnostic_read', $probeKinds, true );
		meeting_deletion_assert( is_int( $savepointPosition ) && is_int( $releasePosition ) && is_int( $diagnosticPosition ) && $savepointPosition < $releasePosition && $releasePosition < $diagnosticPosition && 1305 === ( $db->trace[$diagnosticPosition]['code'] ?? null ), 'idle connection proof did not use successful SAVEPOINT followed by 1305 RELEASE evidence' );
	}
	meeting_deletion_assert_locks_balanced( $db );
	meeting_deletion_record( 'healthy', $result, $db, [
		'api_sha256' => hash( 'sha256', (string) wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
		'foreign_snapshot_sha256' => $beforeForeignHash,
		'activity_delete_observation' => array_intersect_key( $activityTrace, array_flip( [ 'id', 'meeting_absent', 'artifacts_absent', 'participants_absent', 'mode', 'result' ] ) ),
		'final_target_absent' => true,
		'linked_poll_absent' => true,
		'calendar_target_absent' => true,
		'provider_folder_absent' => true,
		'artifact_source_absent' => true,
	] );

	if ( class_exists( 'IARF_Meeting_Deletion_Service', false ) ) {
		$control = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 0 ] );
		$seen = [];
		$checks = [];
		$callbacks = [];
		foreach ( [ 'poll', 'calendar', 'activity', 'zoom', 'folder' ] as $stage ) {
			$callbacks[$stage] = static function( object $deleted ) use ( $stage, &$seen, &$checks ): bool {
				$db = $GLOBALS['wpdb'];
				$seen[] = $stage;
				$checks[] = [
					'stage' => $stage,
					'meeting_absent' => ! isset( $db->meetings[(int) $deleted->id] ),
					'artifacts_absent' => [] === array_filter( $db->artifacts, static fn( object $row ): bool => (int) $row->meeting_id === (int) $deleted->id ),
					'participants_absent' => [] === array_filter( $db->participants, static fn( object $row ): bool => (int) $row->meeting_id === (int) $deleted->id ),
					'transaction_idle' => ! $db->inTransaction,
				];
				return true;
			};
		}
		$coordinated = ( new IARF_Meeting_Deletion_Service() )->delete( $control['meeting'], $callbacks );
		meeting_deletion_assert( is_array( $coordinated ) && true === ( $coordinated['success'] ?? false ) && [ 'poll', 'calendar', 'activity', 'zoom', 'folder' ] === $seen, 'coordinator did not invoke cleanup callbacks in their fixed order after commit' );
		foreach ( $checks as $check ) meeting_deletion_assert( true === $check['meeting_absent'] && true === $check['artifacts_absent'] && true === $check['participants_absent'] && true === $check['transaction_idle'], 'a post-commit cleanup callback ran before transaction and global child absence were verified' );
		$GLOBALS['meeting_deletion_cases']['healthy']['coordinator_barrier'] = [ 'success' => is_array( $coordinated ) && true === ( $coordinated['success'] ?? false ), 'callback_checks' => $checks ];
	}
}

function meeting_deletion_run_admission(): void {
	$scenarios = [
		'caller_transaction' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->inTransaction = true; },
		'autocommit_disabled' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->autocommitValue = 0; },
		'nontransactional_engine' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->engines['wp_iarf_group_meeting_artifacts'] = 'MyISAM'; },
		'preflight_throw' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->probeModes['autocommit'][] = [ 'throw' => true ]; },
		'preflight_diagnostic' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->probeModes['autocommit'][] = [ 'result' => 1, 'error' => 'private fixture SQL diagnostic' ]; },
		'start_false' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->transactionModes['start'][] = 'false'; },
		'start_zero_no_state' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->transactionModes['start'][] = [ 'result' => 0, 'no_state_change' => true ]; },
		'start_throw' => static function( Meeting_Deletion_Fixture_DB $db ): void { $db->transactionModes['start'][] = 'throw'; },
		'start_state_unverified' => static function( Meeting_Deletion_Fixture_DB $db ): void {
			$db->afterStart = static function( Meeting_Deletion_Fixture_DB $started ): void { $started->transactionModes['savepoint'][] = [ 'result' => false ]; };
		},
	];
	foreach ( $scenarios as $name => $configure ) {
		$seed = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 0 ] );
		$db = $seed['db'];
		$before = meeting_deletion_capture_state( $seed );
		$configure( $db );
		$result = $seed['service']->delete_meeting( 42, 500 );
		$stage = in_array( $name, [ 'caller_transaction', 'autocommit_disabled', 'preflight_throw', 'preflight_diagnostic' ], true ) ? 'connection' : ( 'nontransactional_engine' === $name ? 'engine' : 'start' );
		$data = meeting_deletion_assert_store_error( $result, $stage, [ 'meeting_id' => 500, 'group_id' => 42 ] );
		$after = meeting_deletion_capture_state( $seed );
		if ( 'start_state_unverified' !== $name ) meeting_deletion_assert_state_equal( $before, $after, "{$name} changed a meeting resource before transaction admission completed" );
		meeting_deletion_assert( meeting_deletion_no_external_effects(), "{$name} dispatched resource cleanup before transaction admission" );
		if ( 'caller_transaction' === $name ) {
			meeting_deletion_assert( 0 === $db->transactionStarts && 0 === $db->transactionCommits && 0 === $db->transactionRollbacks && true === $db->inTransaction, 'caller-owned transaction was committed, rolled back, or replaced' );
		}
		if ( in_array( $name, [ 'autocommit_disabled', 'nontransactional_engine', 'preflight_throw', 'preflight_diagnostic' ], true ) ) {
			meeting_deletion_assert( 0 === $db->transactionStarts && 0 === $db->transactionCommits && 0 === $db->transactionRollbacks, "{$name} issued a transaction command after failing its preflight" );
		}
		if ( str_starts_with( $name, 'start_' ) ) meeting_deletion_assert( 1 === $db->transactionStarts && 0 === $db->transactionCommits && ! $db->inTransaction, "{$name} did not reject and safely close only its own failed transaction start" );
		meeting_deletion_assert_locks_balanced( $db );
		meeting_deletion_record( 'admission_' . $name, $result, $db, [ 'error_stage' => $data['stage'] ?? '', 'state_sha256' => meeting_deletion_digest( $after ) ] );
	}

	$emptyChildren = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 0 ], false );
	$emptyDb = $emptyChildren['db'];
	$emptyDb->participants = [];
	$emptyDb->deleteModes['wp_iarf_group_meeting_artifacts'][] = 'zero_drop';
	$emptyDb->deleteModes['wp_iarf_group_meeting_participants'][] = 'zero_drop';
	if ( class_exists( 'IARF_Meeting_Deletion_Store', false ) ) {
		$storeResult = ( new IARF_Meeting_Deletion_Store() )->delete( $emptyChildren['meeting'] );
		meeting_deletion_assert( is_array( $storeResult ) && [] === $storeResult['artifacts'] && [] === $storeResult['participants'] && ! isset( $emptyDb->meetings[500] ), 'a genuine zero-row child DELETE did not succeed for empty locked child sets' );
		meeting_deletion_assert( count( array_filter( $emptyDb->trace, static fn( array $entry ): bool => 'delete_result' === ( $entry['kind'] ?? '' ) && 0 === ( $entry['result'] ?? null ) ) ) >= 2, 'empty child controls did not model actual zero-row DELETE results' );
		$GLOBALS['meeting_deletion_cases']['admission_start_state_unverified']['empty_children_zero'] = [ 'success' => true, 'zero_deleted_child_rows' => count( array_filter( $emptyDb->trace, static fn( array $entry ): bool => 'delete_result' === ( $entry['kind'] ?? '' ) && 0 === ( $entry['result'] ?? null ) ) ) ];
	}
}

function meeting_deletion_run_writes(): void {
	$cases = [
		'artifact_false' => [ 'table' => 'wp_iarf_group_meeting_artifacts', 'mode' => 'false' ],
		'participant_throw' => [ 'table' => 'wp_iarf_group_meeting_participants', 'mode' => 'throw' ],
		'meeting_diagnostic' => [ 'table' => 'wp_iarf_group_meetings', 'mode' => 'diagnostic_no_write' ],
	];
	foreach ( $cases as $name => $fault ) {
		$seed = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 0 ] );
		$db = $seed['db'];
		$before = meeting_deletion_capture_state( $seed );
		$db->deleteModes[$fault['table']][] = $fault['mode'];
		$result = $seed['service']->delete_meeting( 42, 500 );
		meeting_deletion_record( $name, $result, $db, [ 'observed_state_sha256' => meeting_deletion_digest( meeting_deletion_capture_state( $seed ) ) ] );
		meeting_deletion_assert_store_error( $result, 'delete', [ 'meeting_id' => 500, 'group_id' => 42 ] );
		meeting_deletion_assert_state_equal( $before, meeting_deletion_capture_state( $seed ), "{$name} did not roll back the primary and child rows" );
		meeting_deletion_assert( meeting_deletion_no_external_effects(), "{$name} started cleanup before the delete transaction committed" );
		meeting_deletion_assert_locks_balanced( $db );
		meeting_deletion_record( $name, $result, $db, [ 'retained_state_sha256' => meeting_deletion_digest( meeting_deletion_capture_state( $seed ) ) ] );
	}
}

function meeting_deletion_run_completion(): void {
	$commit = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 0 ] );
	$commitDb = $commit['db'];
	$commitBefore = meeting_deletion_capture_state( $commit );
	$commitDb->transactionModes['commit'][] = [ 'result' => 0, 'apply' => true, 'error' => 'private fixture SQL diagnostic' ];
	$commitResult = $commit['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'commit_applied_diagnostic', $commitResult, $commitDb, [ 'pre_operation_state_sha256' => meeting_deletion_digest( $commitBefore ), 'possible_primary_absence' => ! isset( $commitDb->meetings[500] ) ] );
	$commitData = meeting_deletion_assert_store_error( $commitResult, 'commit', [ 'meeting_id' => 500, 'group_id' => 42 ] );
	meeting_deletion_assert( 'unknown' === ( $commitData['primary_state'] ?? '' ), 'commit uncertainty was incorrectly classified as a confirmed deletion' );
	meeting_deletion_assert( ! isset( $commitDb->meetings[500] ) && [] === array_filter( $commitDb->artifacts, static fn( object $row ): bool => 500 === (int) $row->meeting_id ) && [] === array_filter( $commitDb->participants, static fn( object $row ): bool => 500 === (int) $row->meeting_id ), 'applied but diagnostically failed COMMIT did not leave its possible deletion visible for reconciliation' );
	meeting_deletion_assert( [] === $GLOBALS['meeting_creation_drive']['calls'] && [] === $GLOBALS['meeting_creation_activity_deletes'] && [] === $GLOBALS['meeting_deletion_events_calls'] && [] === array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' ), 'uncertain COMMIT triggered cleanup or a false deleted hook' );
	meeting_deletion_assert_locks_balanced( $commitDb );
	meeting_deletion_record( 'commit_applied_diagnostic', $commitResult, $commitDb, [ 'pre_operation_state_sha256' => meeting_deletion_digest( $commitBefore ), 'possible_primary_absence' => true ] );

	$postRead = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 0 ] );
	$postReadDb = $postRead['db'];
	$postReadDb->afterCommit = static function( Meeting_Deletion_Fixture_DB $db, bool $committed ): void {
		if ( $committed ) $db->readModes['wp_iarf_group_meetings'][] = [ 'throw' => true ];
	};
	$postReadResult = $postRead['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'postcommit_read_throw', $postReadResult, $postReadDb, [ 'primary_absent_but_unverified' => ! isset( $postReadDb->meetings[500] ) ] );
	$postReadData = meeting_deletion_assert_store_error( $postReadResult, 'post_commit', [ 'meeting_id' => 500, 'group_id' => 42 ] );
	meeting_deletion_assert( 'unknown' === ( $postReadData['primary_state'] ?? '' ) && ! isset( $postReadDb->meetings[500] ), 'postcommit global read failure was treated as verified absence or as a retained canonical row' );
	meeting_deletion_assert( [] === $GLOBALS['meeting_creation_drive']['calls'] && [] === $GLOBALS['meeting_creation_activity_deletes'] && [] === $GLOBALS['meeting_deletion_events_calls'], 'postcommit verification failure dispatched cleanup' );
	meeting_deletion_assert( [] === array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' ), 'postcommit read uncertainty emitted a completed-deletion hook' );
	meeting_deletion_assert_locks_balanced( $postReadDb );
	meeting_deletion_record( 'postcommit_read_throw', $postReadResult, $postReadDb, [ 'primary_absent_but_unverified' => true ] );
}

function meeting_deletion_run_cleanup(): void {
	$poll = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 990, 'export_to_calendar' => 1 ] );
	$pollDb = $poll['db'];
	$pollDb->deleteModes['wp_iarf_polls'][] = 'zero_drop';
	$pollResult = $poll['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'cleanup_poll_false_success', $pollResult, $pollDb, [ 'retained_poll_row' => isset( $pollDb->polls[700] ), 'source_exists' => is_file( $poll['source_path'] ) ] );
	meeting_deletion_assert_cleanup_error( $pollResult, 'poll', [ 'meeting_id' => 500, 'group_id' => 42, 'scheduling_poll_id' => 700 ] );
	meeting_deletion_assert( ! isset( $pollDb->meetings[500] ) && ! isset( $pollDb->artifacts[600] ) && ! isset( $pollDb->participants[100] ) && isset( $pollDb->polls[700] ) && [] === array_filter( $pollDb->pollResponses, static fn( object $row ): bool => 700 === (int) $row->poll_id ), 'a successful legacy poll DELETE result with a retained poll row was not detected by global verification' );
	meeting_deletion_assert( ! isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ) && ! isset( $GLOBALS['meeting_deletion_events'][990] ) && 1 === count( $GLOBALS['meeting_creation_activity_deletes'] ) && is_file( $poll['source_path'] ), 'a failed poll cleanup stopped the other steps, or removed the artefact files' );
	meeting_deletion_assert( 1 === count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' ) ), 'committed deletion with poll cleanup failure omitted its deleted hook' );
	meeting_deletion_assert_locks_balanced( $pollDb );
	meeting_deletion_record( 'cleanup_poll_false_success', $pollResult, $pollDb, [ 'retained_poll_row' => true, 'response_rows_removed' => true, 'later_cleanup_stopped' => true ] );

	$drive = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 990, 'export_to_calendar' => 1 ] );
	$driveDb = $drive['db'];
	$driveBefore = meeting_deletion_capture_state( $drive );
	$GLOBALS['meeting_creation_drive_modes']['delete_file'][] = 'error';
	$driveResult = $drive['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'cleanup_drive_error', $driveResult, $driveDb, [ 'observed_state_sha256' => meeting_deletion_digest( meeting_deletion_capture_state( $drive ) ), 'source_exists' => is_file( $drive['source_path'] ) ] );
	meeting_deletion_assert_cleanup_error( $driveResult, 'folder', [ 'meeting_id' => 500, 'group_id' => 42 ] );
	meeting_deletion_assert( ! isset( $driveDb->meetings[500] ) && ! isset( $driveDb->polls[700] ) && ! isset( $driveDb->artifacts[600] ) && is_file( $drive['source_path'] ) && is_file( $drive['derivative_path'] ), 'Drive cleanup failure did not retain the primary-committed local bytes for reconciliation' );
	meeting_deletion_assert( isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ) && ! isset( $GLOBALS['meeting_deletion_events'][990] ) && 1 === count( $GLOBALS['meeting_creation_activity_deletes'] ), 'a failed Drive cleanup did not stop the calendar and feed card cleanup' );
	meeting_deletion_assert( 1 === count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' ) ), 'committed deletion with failed folder cleanup omitted its deleted hook' );
	meeting_deletion_assert( [] === array_filter( $GLOBALS['meeting_artifact_fixture']['driver']['calls'], static fn( array $call ): bool => 'delete' === ( $call['method'] ?? '' ) ), 'Drive cleanup failure removed artifact bytes before their cleanup stage' );
	meeting_deletion_assert_locks_balanced( $driveDb );
	meeting_deletion_record( 'cleanup_drive_error', $driveResult, $driveDb, [ 'pre_operation_state_sha256' => meeting_deletion_digest( $driveBefore ), 'source_retained' => true, 'derivative_retained' => true ] );

	$activity = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 990, 'export_to_calendar' => 1 ] );
	$activityDb = $activity['db'];
	$GLOBALS['meeting_creation_bp_activity_delete_mode'] = 'retain';
	$activityResult = $activity['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'cleanup_activity_retained', $activityResult, $activityDb, [ 'activity_source_retained' => 'retained' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ), 'source_exists' => is_file( $activity['source_path'] ) ] );
	meeting_deletion_assert_cleanup_error( $activityResult, 'activity', [ 'meeting_id' => 500, 'group_id' => 42, 'activity_id' => 900 ] );
	meeting_deletion_assert( ! isset( $activityDb->meetings[500] ) && ! isset( $activityDb->polls[700] ) && ! isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ) && ! isset( $GLOBALS['meeting_deletion_events'][990] ), 'activity failure did not preserve the completed earlier cleanup stages' );
	meeting_deletion_assert( isset( $activityDb->activities[900] ) && 'retained' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ) && is_file( $activity['source_path'] ) && is_file( $activity['derivative_path'] ), 'activity source retention failure proceeded into artifact cleanup' );
	meeting_deletion_assert( [] === array_filter( $GLOBALS['meeting_artifact_fixture']['driver']['calls'], static fn( array $call ): bool => 'delete' === ( $call['method'] ?? '' ) ), 'activity failure deleted local artifact bytes before the artifact cleanup stage' );
	meeting_deletion_assert( 1 === count( array_filter( $GLOBALS['meeting_creation_effects']['hooks'], static fn( array $hook ): bool => ( $hook['args'][1] ?? '' ) === 'deleted' ) ), 'committed deletion with failed activity cleanup omitted its deleted hook' );
	meeting_deletion_assert_locks_balanced( $activityDb );
	meeting_deletion_record( 'cleanup_activity_retained', $activityResult, $activityDb, [ 'activity_source_retained' => true, 'source_retained' => true ] );

	$artifact = meeting_deletion_fixture_seed( [ 'calendar_event_id' => 990, 'export_to_calendar' => 1 ] );
	$artifactDb = $artifact['db'];
	$referencesBefore = IARF_Media_Registry::get_references( (int) $artifact['media_object']['id'] );
	$GLOBALS['meeting_artifact_fixture']['registry_modes']['delete_all_references'][] = 'false';
	$artifactResult = $artifact['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'cleanup_artifact_reference_failure', $artifactResult, $artifactDb, [ 'source_exists' => is_file( $artifact['source_path'] ), 'derivative_exists' => is_file( $artifact['derivative_path'] ) ] );
	meeting_deletion_assert_cleanup_error( $artifactResult, 'artifacts', [ 'meeting_id' => 500, 'group_id' => 42 ] );
	meeting_deletion_assert( ! isset( $artifactDb->meetings[500] ) && ! isset( $artifactDb->polls[700] ) && ! isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ) && ! isset( $GLOBALS['meeting_deletion_events'][990] ) && 'deleted' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ), 'artifact cleanup failure did not occur after all prerequisite cleanup stages' );
	meeting_deletion_assert( 'deleted' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ) && is_file( $artifact['source_path'] ) && is_file( $artifact['derivative_path'] ), 'artifact cleanup failure lost the source bytes or failed to observe prior activity cleanup' );
	meeting_deletion_assert( $referencesBefore === IARF_Media_Registry::get_references( (int) $artifact['media_object']['id'] ), 'failed orphan/reference cleanup removed the media reference before verification' );
	meeting_deletion_assert( ! empty( $GLOBALS['meeting_artifact_fixture']['job_calls'] ) && ! isset( $GLOBALS['meeting_artifact_fixture']['jobs'][600] ), 'artifact cleanup failure did not record that earlier queue cancellation occurred' );
	meeting_deletion_assert_locks_balanced( $artifactDb );
	meeting_deletion_record( 'cleanup_artifact_reference_failure', $artifactResult, $artifactDb, [ 'source_retained' => true, 'derivative_retained' => true, 'references_retained' => true ] );
}

// Stands in for the durable queue that retries a Zoom deletion when Zoom cannot be reached.
if ( ! class_exists( 'IARF_Personal_Meeting_Zoom_Cleanup_Service', false ) ) {
	final class IARF_Personal_Meeting_Zoom_Cleanup_Service {
		public static function enqueue( $zoomMeetingId, $reason, $effectKey = '' ) {
			$GLOBALS['meeting_deletion_zoom_queue'][] = [ 'zoom_meeting_id' => (string) $zoomMeetingId, 'reason' => (string) $reason ];
			return 'fail' === ( $GLOBALS['meeting_deletion_zoom_queue_mode'] ?? 'normal' ) ? false : count( $GLOBALS['meeting_deletion_zoom_queue'] );
		}
	}
}

function meeting_deletion_zoom_reset(): void {
	$GLOBALS['meeting_creation_zoom_deletes'] = [];
	$GLOBALS['meeting_creation_zoom_delete_mode'] = 'normal';
	$GLOBALS['meeting_deletion_zoom_queue'] = [];
	$GLOBALS['meeting_deletion_zoom_queue_mode'] = 'normal';
}

// Deleting a meeting deletes the Zoom meeting the Network created for it, never a Zoom link the organiser pasted in.
function meeting_deletion_run_zoom(): void {
	meeting_deletion_zoom_reset();
	$created = meeting_deletion_fixture_seed( [ 'zoom_created' => 1, 'zoom_meeting_id' => '81234567890' ] );
	$result = $created['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'zoom_created', $result, $created['db'] );
	meeting_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'deleting a meeting with a Network-created Zoom meeting did not succeed' );
	meeting_deletion_assert( [ '81234567890' ] === array_column( $GLOBALS['meeting_creation_zoom_deletes'], 'zoom_meeting_id' ) && [] === $GLOBALS['meeting_deletion_zoom_queue'], 'the Network-created Zoom meeting was not deleted exactly once' );
	meeting_deletion_assert_locks_balanced( $created['db'] );

	meeting_deletion_zoom_reset();
	$linked = meeting_deletion_fixture_seed( [ 'zoom_created' => 0, 'zoom_meeting_id' => '82222222222' ] );
	$result = $linked['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'zoom_linked', $result, $linked['db'] );
	meeting_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ) && [] === $GLOBALS['meeting_creation_zoom_deletes'], 'a Zoom meeting the organiser linked was deleted with the meeting' );

	meeting_deletion_zoom_reset();
	$queued = meeting_deletion_fixture_seed( [ 'zoom_created' => 1, 'zoom_meeting_id' => '83333333333' ] );
	$GLOBALS['meeting_creation_zoom_delete_mode'] = 'error';
	$result = $queued['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'zoom_queued', $result, $queued['db'] );
	meeting_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ), 'a Zoom outage failed a meeting deletion the cleanup queue could take over' );
	meeting_deletion_assert( [ [ 'zoom_meeting_id' => '83333333333', 'reason' => 'group_meeting_deleted' ] ] === $GLOBALS['meeting_deletion_zoom_queue'], 'a failed Zoom deletion was not handed to the durable cleanup queue' );

	meeting_deletion_zoom_reset();
	$lost = meeting_deletion_fixture_seed( [ 'zoom_created' => 1, 'zoom_meeting_id' => '84444444444' ] );
	$GLOBALS['meeting_creation_zoom_delete_mode'] = 'error';
	$GLOBALS['meeting_deletion_zoom_queue_mode'] = 'fail';
	$result = $lost['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'zoom_unrecorded', $result, $lost['db'] );
	meeting_deletion_assert_cleanup_error( $result, 'zoom', [ 'meeting_id' => 500, 'group_id' => 42, 'zoom_meeting_id' => '84444444444' ] );
	meeting_deletion_assert( ! isset( $GLOBALS['meeting_creation_drive']['files']['meeting-folder-500'] ) && 'deleted' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ), 'a failed Zoom cleanup did not stop the folder and feed card cleanup' );
	meeting_deletion_assert_locks_balanced( $lost['db'] );

	meeting_deletion_zoom_reset();
	$early = meeting_deletion_fixture_seed( [ 'zoom_created' => 1, 'zoom_meeting_id' => '85555555555' ] );
	$GLOBALS['meeting_creation_drive_modes']['delete_file'][] = 'error';
	$result = $early['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'folder_failure_after_zoom', $result, $early['db'] );
	meeting_deletion_assert_cleanup_error( $result, 'folder', [ 'meeting_id' => 500, 'group_id' => 42 ] );
	meeting_deletion_assert( ! array_key_exists( 'zoom_meeting_id', $result->get_error_data() ), 'a Zoom meeting that was deleted is reported as left behind' );
	meeting_deletion_assert( [ '85555555555' ] === array_column( $GLOBALS['meeting_creation_zoom_deletes'], 'zoom_meeting_id' ), 'a failed Drive cleanup stopped the Zoom meeting from being deleted' );

	meeting_deletion_zoom_reset();
	$gone = meeting_deletion_fixture_seed();
	$GLOBALS['meeting_creation_drive_modes']['delete_file'][] = 'missing';
	$result = $gone['service']->delete_meeting( 42, 500 );
	meeting_deletion_record( 'folder_already_gone', $result, $gone['db'] );
	meeting_deletion_assert( is_array( $result ) && true === ( $result['success'] ?? false ) && 'deleted' === ( $GLOBALS['meeting_creation_activity_delete_state'][900] ?? '' ), 'a Drive folder removed by hand made the meeting deletion fail' );
}

$meetingDeletionRunners = [
	'healthy' => 'meeting_deletion_run_healthy',
	'admission' => 'meeting_deletion_run_admission',
	'writes' => 'meeting_deletion_run_writes',
	'completion' => 'meeting_deletion_run_completion',
	'cleanup' => 'meeting_deletion_run_cleanup',
	'group_deleted' => 'meeting_deletion_run_group_deleted',
	'zoom' => 'meeting_deletion_run_zoom',
];
$meetingDeletionStarted = hrtime( true );
try {
	if ( 'all' === $meetingDeletionCase ) {
		foreach ( $meetingDeletionRunners as $runner ) $runner();
	} elseif ( isset( $meetingDeletionRunners[$meetingDeletionCase] ) ) {
		$meetingDeletionRunners[$meetingDeletionCase]();
	} else {
		throw new InvalidArgumentException( 'Unknown meeting-deletion fixture selector.' );
	}
	echo wp_json_encode( [ 'fixture' => 'meeting_deletion_persistence', 'status' => 'passed', 'case' => $meetingDeletionCase, 'assertions' => (int) ( $GLOBALS['meeting_deletion_assertions'] ?? 0 ), 'cases' => $GLOBALS['meeting_deletion_cases'] ?? [], 'elapsed_ms' => ( hrtime( true ) - $meetingDeletionStarted ) / 1000000 ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	$failure = [ 'fixture' => 'meeting_deletion_persistence', 'status' => 'failed', 'case' => $meetingDeletionCase, 'assertions' => (int) ( $GLOBALS['meeting_deletion_assertions'] ?? 0 ), 'message' => $throwable->getMessage(), 'cases' => $GLOBALS['meeting_deletion_cases'] ?? [], 'elapsed_ms' => ( hrtime( true ) - $meetingDeletionStarted ) / 1000000 ];
	echo wp_json_encode( $failure, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . PHP_EOL;
	exit( 1 );
}
