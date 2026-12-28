<?php
/**
 * Persistence fixture for linked resource-activity synchronization.
 * The real helper and Poll/Course public callers run against local WordPress,
 * BuddyPress, and wpdb doubles only; no provider or live database is used.
 *
 * Run with: php tests/resource_activity_sync_test.php [--case=all]
 */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$resourceActivityRoot = getenv( 'IARF_RESOURCE_ACTIVITY_TEST_ROOT' );
if ( ! is_string( $resourceActivityRoot ) || '' === $resourceActivityRoot ) $resourceActivityRoot = dirname( __DIR__ );
$resourceActivityRoot = realpath( $resourceActivityRoot ) ?: $resourceActivityRoot;
$resourceActivityCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $resourceActivityArg ) {
	if ( str_starts_with( $resourceActivityArg, '--case=' ) ) $resourceActivityCase = substr( $resourceActivityArg, 7 );
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $resourceActivityRoot, '/\\' ) . DIRECTORY_SEPARATOR );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

require_once __DIR__ . '/fixtures/activity_mutation_database.php';

class IARF_Resource_Activity_Fixture_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error extends IARF_Resource_Activity_Fixture_Error {}
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return 77; }
function current_time( string $type, bool $gmt = false ): mixed { return 'timestamp' === $type ? 1791288000 : '2026-10-06 12:00:00'; }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?? ''; }
function remove_accents( string $text ): string { return $text; }
function sanitize_title( mixed $value ): string { return trim( preg_replace( '/[^a-z0-9]+/i', '-', strtolower( (string) $value ) ) ?? '', '-' ); }
function sanitize_text_field( mixed $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ?? '' ); }
function wp_kses_post( mixed $value ): string { return (string) $value; }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
function __( string $text, string $domain = 'default' ): string { return $text; }
function home_url( string $path = '' ): string { return 'https://fixture.invalid' . $path; }
function user_can( int $userId, string $capability ): bool { return false; }
function is_super_admin( int $userId = 0 ): bool { return false; }
function groups_is_user_member( int $userId, int $groupId ): bool { return 77 === $userId && 42 === $groupId; }
function groups_is_user_admin( int $userId, int $groupId ): bool { return 77 === $userId && 42 === $groupId; }
function groups_is_user_mod( int $userId, int $groupId ): bool { return false; }
function groups_get_group( array $args ): object { $id = (int) ( $args['group_id'] ?? 0 ); return (object) [ 'id' => $id, 'status' => 'public', 'name' => 'Fixture group' ]; }
function bp_core_get_userlink( int $userId ): string { return '<a href="/member/' . $userId . '">Fixture member</a>'; }
function add_action( string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): bool {
	$GLOBALS['iarf_resource_activity_test_action_sequence'] = ( $GLOBALS['iarf_resource_activity_test_action_sequence'] ?? 0 ) + 1;
	$GLOBALS['iarf_resource_activity_test_action_registry'][$hook][] = [ 'callback' => $callback, 'priority' => $priority, 'accepted_args' => $acceptedArgs, 'sequence' => $GLOBALS['iarf_resource_activity_test_action_sequence'] ];
	return true;
}
function do_action( string $hook, mixed ...$args ): void {
	$GLOBALS['iarf_resource_activity_test_effects']['actions'][] = [ 'hook' => $hook, 'args' => $args ];
	$callbacks = $GLOBALS['iarf_resource_activity_test_action_registry'][$hook] ?? [];
	usort( $callbacks, static fn( array $left, array $right ): int => [ $left['priority'], $left['sequence'] ] <=> [ $right['priority'], $right['sequence'] ] );
	foreach ( $callbacks as $entry ) call_user_func_array( $entry['callback'], array_slice( $args, 0, $entry['accepted_args'] ) );
}
// Unrelated global capability/HTML filters are registered while loading real helpers.
function add_filter( string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1 ): bool { return true; }
function wp_slash( mixed $value ): mixed {
	if ( is_array( $value ) ) return array_map( 'wp_slash', $value );
	return is_string( $value ) ? addcslashes( $value, "\\\"'\0" ) : $value;
}
function wp_unslash( mixed $value ): mixed {
	if ( is_array( $value ) ) return array_map( 'wp_unslash', $value );
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_cache_delete( int|string $key, string $group = '' ): bool { return true; }

$GLOBALS['iarf_resource_activity_test_action_registry'] = [];
$GLOBALS['iarf_resource_activity_test_action_sequence'] = 0;

if ( ! class_exists( 'IARF_LMS_Contributor_Service', false ) ) {
	class IARF_LMS_Contributor_Service {
		public function public_actor_user_id( int $courseId ): int { return 88; }
	}
}

function buddypress(): object {
	return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}

function bp_activity_get_meta( int $activityId, string $key, bool $single = true ): mixed {
	$value = $GLOBALS['wpdb']->meta[$activityId][$key] ?? '';
	if ( $single && is_array( $value ) ) return $value[0] ?? '';
	return $value;
}
function bp_activity_update_meta( int $activityId, string $key, mixed $value ): bool {
	$value = wp_unslash( $value );
	$mode = (string) ( $GLOBALS['iarf_resource_activity_test_meta_mode'] ?? 'success' );
	$GLOBALS['iarf_resource_activity_test_effects']['meta_attempts'][] = [ 'activity_id' => $activityId, 'key' => $key, 'mode' => $mode ];
	$GLOBALS['wpdb']->metadata_writes[] = [ 'activity_id' => $activityId, 'key' => $key, 'value_sha256' => hash( 'sha256', (string) $value ) ];
	if ( 'throw_before_apply' === $mode ) throw new RuntimeException( 'private resource activity metadata failure before apply' );
	if ( 'false_noapply' === $mode ) return false;
	if ( 'unchanged_false' === $mode && ( $GLOBALS['wpdb']->meta[$activityId][$key] ?? null ) === $value ) return false;
	if ( 'conflicting_duplicates' === $mode ) $GLOBALS['wpdb']->meta[$activityId][$key] = [ $value, (string) $value . ' conflicting duplicate' ];
	else $GLOBALS['wpdb']->meta[$activityId][$key] = $value;
	$GLOBALS['iarf_resource_activity_test_effects']['meta_writes'][] = [ 'activity_id' => $activityId, 'key' => $key ];
	if ( 'throw_after_apply' === $mode ) throw new RuntimeException( 'private resource activity metadata failure after apply' );
	if ( 'read_failure_after_apply' === $mode ) $GLOBALS['wpdb']->fail_next_meta_read = true;
	if ( 'unchanged_false' === $mode ) return false;
	return true;
}
function bp_activity_delete_meta( int $activityId, string $key ): bool {
	unset( $GLOBALS['wpdb']->meta[$activityId][$key] );
	$GLOBALS['iarf_resource_activity_test_effects']['meta_deletes'][] = [ 'activity_id' => $activityId, 'key' => $key ];
	return true;
}
function iarf_trigger_index_sync_for_activity( int $activityId ): void {
	$GLOBALS['iarf_resource_activity_test_effects']['index_syncs'][] = $activityId;
}
function iarf_recalculate_topic_index( string $title, int $groupId = 0 ): void {
	$GLOBALS['iarf_resource_activity_test_effects']['topic_recalculations'][] = [ 'title' => $title, 'group_id' => $groupId ];
}
function iarf_notification_schedule_action( string $hook, array $args, int $delay = 0, string $group = 'iarf-notifications' ): bool {
	$GLOBALS['iarf_resource_activity_test_effects']['scheduled_actions'][] = [
		'hook' => $hook,
		'args' => $args,
		'delay' => $delay,
		'group' => $group,
		'metadata_at_schedule' => $GLOBALS['wpdb']->meta[(int) ( $args[0] ?? 0 )] ?? [],
	];
	return true;
}

final class IARF_Resource_Activity_Fixture_DB {
	public string $prefix = 'wp_';
	public string $dbname = 'iarf_resource_fixture';
	public string $last_error = '';
	public array $activities = [];
	public array $rows = [];
	public array $meta = [];
	public array $polls = [];
	public array $courses = [];
	public array $prepared = [];
	public array $writes = [];
	public array $metadata_writes = [];
	public array $sql_events = [];
	public int $connection;
	public ActivityMutationDatabaseState $state;
	private ActivityMutationDatabase $strict;
	public bool $fail_next_meta_read = false;
	private ?array $poll_transaction_snapshot = null;

	public function __construct( ?ActivityMutationDatabaseState $state = null, int $connection = 1 ) {
		$this->state = $state ?? new ActivityMutationDatabaseState();
		$this->connection = $connection;
		if ( null === $state ) $this->state->bind( $this->rows, $this->meta );
		else {
			$this->rows =& $this->state->rows;
			$this->meta =& $this->state->meta;
		}
		$this->strict = new ActivityMutationDatabase( $this->state, $connection );
		$this->sync_from_state();
	}

	private function sync_to_state(): void {
		foreach ( $this->activities as $id => $row ) {
			if ( is_object( $row ) ) $this->rows[(int) $id] = get_object_vars( $row );
		}
	}

	private function sync_from_state(): void {
		foreach ( $this->rows as $id => $row ) if ( is_array( $row ) ) $this->activities[(int) $id] = (object) $row;
	}

	private function decode_sql_string( string $value ): string { return str_replace( "''", "'", $value ); }

	private function read_custom( string $query ): void {
		if ( $this->fail_next_meta_read || $this->strict->fail_next_read ) {
			$this->fail_next_meta_read = false;
			$this->strict->fail_next_read = false;
			$this->last_error = 'fixture read failure';
			throw new RuntimeException( 'private resource activity fixture metadata read failure' );
		}
		$hook = $this->state->before_read;
		if ( $hook !== null ) $hook( $query, $this->state, $this->strict );
		$this->sync_from_state();
	}

	public function prepare( string $query, mixed ...$args ): string {
		$this->prepared[] = [ 'query' => $query, 'args' => $args ];
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$this->last_error = '';
		$result = $this->strict->prepare( $query, ...$args );
		$this->last_error = $this->strict->last_error;
		return $result;
	}

	public function query( string $query ): int {
		$this->last_error = '';
		if ( 'START TRANSACTION' === $query && null === $this->poll_transaction_snapshot ) {
			$this->poll_transaction_snapshot = array_map( static fn( object $row ): object => clone $row, $this->polls );
			return 1;
		}
		if ( 'COMMIT' === $query && null !== $this->poll_transaction_snapshot ) {
			$this->poll_transaction_snapshot = null;
			return 1;
		}
		if ( 'ROLLBACK' === $query ) {
			if ( null !== $this->poll_transaction_snapshot ) $this->polls = $this->poll_transaction_snapshot;
			$this->poll_transaction_snapshot = null;
			return 1;
		}
		throw new RuntimeException( 'Unexpected poll transaction SQL: ' . $query );
	}

	public function get_var( string $query ): mixed {
		$this->last_error = '';
		$this->sync_from_state();
		if ( preg_match( "/^SELECT GET_LOCK\\('((?:[^']|'')*)',\\s*(\\d+)\\)$/", trim( $query ), $match ) && '5' === $match[2] ) {
			$this->sql_events[] = [ 'kind' => 'legacy_get_lock_timeout', 'timeout' => 5 ];
			$query = "SELECT GET_LOCK('" . $match[1] . "',0)";
			$this->sql_events[] = [ 'kind' => 'get_lock_timeout5' ];
			$result = $this->strict->get_var( $query );
			$this->last_error = $this->strict->last_error;
			return $result;
		}
		if ( str_starts_with( trim( $query ), 'SELECT GET_LOCK(' ) || str_starts_with( trim( $query ), 'SELECT RELEASE_LOCK(' ) ) {
			$result = $this->strict->get_var( trim( $query ) );
			$this->last_error = $this->strict->last_error;
			return $result;
		}
		if ( preg_match( "/SELECT\\s+id\\s+FROM\\s+`?wp_bp_activity`?.*?type\\s*=\\s*'((?:''|[^'])*)'.*?secondary_item_id\\s*=\\s*(\\d+)/is", $query, $match ) ) {
			$type = $this->decode_sql_string( $match[1] );
			$resourceId = (int) $match[2];
			$ids = [];
			foreach ( $this->activities as $row ) {
				if ( $type === (string) ( $row->type ?? '' ) && $resourceId === (int) ( $row->secondary_item_id ?? 0 ) && 0 === (int) ( $row->is_spam ?? 0 ) ) $ids[] = (int) $row->id;
			}
			if ( $ids ) { sort( $ids ); return (string) $ids[0]; }
			return null;
		}
		if ( preg_match( '/SELECT\\s+COUNT\\s*\\(/i', $query ) && str_contains( $query, 'iarf_poll_responses' ) ) return '0';
		throw new RuntimeException( 'Unexpected scalar SQL: ' . $query );
	}

	public function get_row( string $query, mixed $output = null ): mixed {
		$this->last_error = '';
		if ( str_starts_with( trim( $query ), 'SELECT IS_USED_LOCK(' ) ) {
			$this->sync_to_state();
			$result = $this->strict->get_row( trim( $query ), $output );
			$this->last_error = $this->strict->last_error;
			return is_array( $result ) ? ( ARRAY_A === $output ? $result : (object) $result ) : null;
		}
		if ( str_starts_with( trim( $query ), 'SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM `wp_bp_activity` WHERE id=' ) ) {
			$this->sync_to_state();
			$result = $this->strict->get_row( trim( $query ), $output );
			$this->last_error = $this->strict->last_error;
			$this->sync_from_state();
			return is_array( $result ) ? ( ARRAY_A === $output ? $result : (object) $result ) : null;
		}
		if ( str_contains( $query, 'iarf_polls' ) && preg_match( '/poll_id\s*=\s*(\d+)/i', $query, $match ) ) {
			$row = $this->polls[(int) $match[1]] ?? null;
			return is_object( $row ) ? clone $row : null;
		}
		if ( str_contains( $query, 'iarf_lms_courses' ) && preg_match( '/\bid\s*=\s*(\d+)/i', $query, $match ) ) {
			$row = $this->courses[(int) $match[1]] ?? null;
			return is_object( $row ) ? clone $row : null;
		}
		if ( preg_match( "/^SELECT \* FROM wp_iarf_poll_responses WHERE poll_id = [1-9][0-9]* AND participant_key = 'user:[1-9][0-9]*' LIMIT 1$/", trim( $query ) ) ) return null;
		throw new RuntimeException( 'Unexpected row SQL: ' . $query );
	}

	public function get_results( string $query, mixed $output = null ): array {
		$this->last_error = '';
		$this->sync_to_state();
		if ( preg_match( "/^SELECT meta_value FROM `wp_bp_activity_meta` WHERE activity_id=(\\d+) AND meta_key='((?:[^']|'')*)' ORDER BY id( FOR UPDATE)?$/", trim( $query ), $match ) ) {
			$this->read_custom( $query );
			$id = (int) $match[1];
			$key = $this->decode_sql_string( $match[2] );
			$values = $this->meta[$id][$key] ?? [];
			if ( ! is_array( $values ) ) $values = [ $values ];
			$this->sql_events[] = [ 'kind' => 'raw_meta_read', 'activity_id' => $id, 'key' => $key, 'locked' => ! empty( $match[3] ), 'row_count' => count( $values ) ];
			return array_map( static fn( $value ): array => [ 'meta_value' => $value ], $values );
		}
		if ( preg_match( '/FROM `?wp_iarf_poll_responses`?/i', $query ) ) return [];
		if ( preg_match( '/FROM `?wp_free_library_item_versions`?/i', $query ) ) return [];
		$result = $this->strict->get_results( trim( $query ), $output );
		$this->last_error = $this->strict->last_error;
		$this->sync_from_state();
		return $result;
	}

	public function update( string $table, array $data, array $where, array $formats = [], array $whereFormats = [] ): int|false {
		unset( $formats, $whereFormats );
		$this->last_error = '';
		$this->writes[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
		if ( str_ends_with( $table, 'iarf_polls' ) ) {
			$id = (int) ( $where['poll_id'] ?? 0 );
			$row = $this->polls[$id] ?? null;
			if ( ! is_object( $row ) ) return 0;
			$changed = false;
			foreach ( $data as $key => $value ) {
				if ( ! property_exists( $row, (string) $key ) || $row->{$key} !== $value ) $changed = true;
				$row->{$key} = $value;
			}
			return $changed ? 1 : 0;
		}
		throw new RuntimeException( 'Unexpected update table: ' . $table );
	}
}

if ( ! class_exists( 'BP_Activity_Activity', false ) ) {
	class BP_Activity_Activity {
		public int $id = 0;
		public int $user_id = 0;
		public int $item_id = 0;
		public int $secondary_item_id = 0;
		public string $component = '';
		public string $type = '';
		public string $content = '';
		public string $action = '';
		public int $hide_sitewide = 0;
		public int $is_spam = 0;

		public function __construct( int $activityId ) {
			$row = $GLOBALS['wpdb']->activities[$activityId] ?? null;
			if ( ! is_object( $row ) ) return;
			foreach ( [ 'id', 'user_id', 'item_id', 'secondary_item_id', 'component', 'type', 'content', 'action', 'hide_sitewide', 'is_spam' ] as $field ) {
				if ( property_exists( $row, $field ) ) $this->{$field} = $row->{$field};
			}
		}

		public function save(): bool {
			if ( $this->id < 1 ) return false;
			$GLOBALS['iarf_resource_activity_test_effects']['save_attempts'][] = $this->id;
			do_action( 'bp_activity_before_save', $this );
			if ( '' === $this->component ) return false;
			$mode = (string) ( $GLOBALS['iarf_resource_activity_test_save_mode'] ?? 'success' );
			if ( 'false' === $mode ) return false;
			if ( 'throw_before_apply' === $mode ) throw new RuntimeException( 'private resource activity fixture save failure before apply' );
			$GLOBALS['wpdb']->activities[$this->id] = (object) get_object_vars( $this );
			$GLOBALS['iarf_resource_activity_test_effects']['save_applies'][] = $this->id;
			do_action( 'bp_activity_after_save', $GLOBALS['wpdb']->activities[$this->id] );
			if ( 'throw_after_apply' === $mode ) throw new RuntimeException( 'private resource activity fixture save failure after apply' );
			return true;
		}
	}
}

function bp_activity_add( array $args ): int|false|WP_Error {
	$GLOBALS['iarf_resource_activity_test_effects']['add_attempts'][] = [ 'type' => $args['type'] ?? '', 'secondary_item_id' => (int) ( $args['secondary_item_id'] ?? 0 ) ];
	$mode = (string) ( $GLOBALS['iarf_resource_activity_test_add_mode'] ?? 'success' );
	if ( 'false' === $mode ) return false;
	if ( 'wp_error' === $mode ) return new WP_Error( 'bp_activity_add_failed', 'private resource activity fixture add failure', [ 'status' => 500 ] );
	if ( 'throw_before_apply' === $mode ) throw new RuntimeException( 'private resource activity add failure before apply' );
	$id = (int) ( $GLOBALS['iarf_resource_activity_test_next_activity_id'] ?? 1001 );
	$GLOBALS['iarf_resource_activity_test_next_activity_id'] = $id + 1;
	$args['user_id'] = (int) ( $args['user_id'] ?? 0 );
	$args['item_id'] = (int) ( $args['item_id'] ?? 0 );
	$args['secondary_item_id'] = (int) ( $args['secondary_item_id'] ?? 0 );
	$args['hide_sitewide'] = empty( $args['hide_sitewide'] ) ? 0 : 1;
	$row = (object) array_merge( [ 'id' => 0, 'is_spam' => 0 ], $args );
	do_action( 'bp_activity_before_save', $row );
	if ( '' === (string) ( $row->component ?? '' ) ) return false;
	$row->id = $id;
	$GLOBALS['wpdb']->activities[$id] = $row;
	$GLOBALS['iarf_resource_activity_test_effects']['add_applies'][] = $id;
	do_action( 'bp_activity_after_save', $row );
	if ( 'throw_after_apply' === $mode ) throw new RuntimeException( 'private resource activity add failure after apply' );
	return $id;
}

$pluginRoot = $resourceActivityRoot . '/wp-content/plugins/iarf-network';
require_once $pluginRoot . '/inc/helpers.php';
require_once $pluginRoot . '/inc/services/class-polls-service.php';
require_once $pluginRoot . '/inc/lms/services/class-course-service.php';
$resourceActivityServiceFile = $pluginRoot . '/inc/services/activity/class-resource-activity-service.php';
$resourceActivityCandidate = is_file( $resourceActivityServiceFile );
if ( $resourceActivityCandidate ) {
	require_once $resourceActivityServiceFile;
	add_action( 'bp_activity_before_save', 'iarf_resource_activity_test_before_guard_observer', PHP_INT_MAX - 1, 1 );
	IARF_Activity_Thread_Fence::register_hooks();
	add_action( 'bp_activity_before_save', 'iarf_resource_activity_test_after_guard_observer', PHP_INT_MAX, 1 );
}
$GLOBALS['iarf_resource_activity_test_candidate'] = $resourceActivityCandidate;
if ( is_file( $pluginRoot . '/inc/notifications/handlers-mentions.php' ) ) require_once $pluginRoot . '/inc/notifications/handlers-mentions.php';

function iarf_resource_activity_test_before_guard_observer( mixed $activity ): void {
	$GLOBALS['iarf_resource_activity_test_effects']['before_save_order'][] = [ 'phase' => 'before_guard', 'activity_id' => (int) ( $activity->id ?? 0 ), 'component' => (string) ( $activity->component ?? '' ) ];
}
function iarf_resource_activity_test_after_guard_observer( mixed $activity ): void {
	$GLOBALS['iarf_resource_activity_test_effects']['before_save_order'][] = [ 'phase' => 'after_guard', 'activity_id' => (int) ( $activity->id ?? 0 ), 'component' => (string) ( $activity->component ?? '' ) ];
}
function iarf_resource_activity_test_after_save_observer( mixed $activity ): void {
	if ( ! is_object( $activity ) || ! isset( $GLOBALS['wpdb'] ) || ! class_exists( 'IARF_Activity_Thread_Fence', false ) ) return;
	$id = (int) ( $activity->id ?? 0 );
	$rootName = 'iarf-act-' . substr( hash( 'sha256', 'wp_bp_activity|' . $id ), 0, 48 );
	$GLOBALS['iarf_resource_activity_test_effects']['after_save_order'][] = [
		'activity_id' => $id,
		'root_admitted_before_observer' => (int) ( $GLOBALS['wpdb']->state->locks[$rootName] ?? 0 ) === $GLOBALS['wpdb']->connection,
		'topic_title_ready' => '' !== (string) ( $GLOBALS['wpdb']->meta[$id]['iarf_topic_title'] ?? '' ),
		'activity_tags_ready' => '' !== (string) ( $GLOBALS['wpdb']->meta[$id]['iarf_activity_tags'] ?? '' ),
	];
}
add_action( 'bp_activity_after_save', 'iarf_resource_activity_test_after_save_observer', 5, 1 );

function iarf_resource_activity_test_assert( bool $condition, string $message ): void {
	$GLOBALS['iarf_resource_activity_test_assertions']++;
	if ( ! $condition ) throw new RuntimeException( $message );
}

function iarf_resource_activity_test_result_summary( mixed $result ): string {
	if ( is_wp_error( $result ) ) return (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'data' => $result->get_error_data() ] );
	return (string) wp_json_encode( [ 'type' => get_debug_type( $result ), 'value' => is_scalar( $result ) ? $result : null ] );
}

function iarf_resource_activity_test_reset(): void {
	if ( class_exists( 'IARF_Activity_Thread_Fence', false ) && isset( $GLOBALS['wpdb'] ) ) IARF_Activity_Thread_Fence::release_request();
	$GLOBALS['wpdb'] = new IARF_Resource_Activity_Fixture_DB();
	$GLOBALS['iarf_resource_activity_test_meta'] =& $GLOBALS['wpdb']->meta;
	$GLOBALS['iarf_resource_activity_test_save_mode'] = 'success';
	$GLOBALS['iarf_resource_activity_test_add_mode'] = 'success';
	$GLOBALS['iarf_resource_activity_test_meta_mode'] = 'success';
	$GLOBALS['iarf_resource_activity_test_next_activity_id'] = 1001;
	$GLOBALS['iarf_resource_activity_test_effects'] = [ 'add_attempts' => [], 'add_applies' => [], 'save_attempts' => [], 'save_applies' => [], 'meta_attempts' => [], 'meta_writes' => [], 'meta_deletes' => [], 'index_syncs' => [], 'topic_recalculations' => [], 'scheduled_actions' => [], 'actions' => [], 'before_save_order' => [], 'after_save_order' => [] ];
}

function iarf_resource_activity_test_seed_activity( int $activityId, string $type, int $resourceId, array $overrides = [] ): object {
	$row = (object) array_merge( [ 'id' => $activityId, 'user_id' => 31, 'component' => 'groups', 'type' => $type, 'item_id' => 12, 'secondary_item_id' => $resourceId, 'action' => 'Original resource action', 'content' => 'Original resource content', 'hide_sitewide' => 0, 'is_spam' => 0 ], $overrides );
	$GLOBALS['wpdb']->activities[$activityId] = clone $row;
	return clone $row;
}

function iarf_resource_activity_test_meta_snapshot( int $activityId ): array {
	return $GLOBALS['iarf_resource_activity_test_meta'][$activityId] ?? [];
}

function iarf_resource_activity_test_effect_counts(): array {
	$effects = $GLOBALS['iarf_resource_activity_test_effects'];
	return [
		'primary_activity_add_attempts' => count( $effects['add_attempts'] ),
		'primary_activity_add_applications' => count( $effects['add_applies'] ),
		'save_attempts' => count( $effects['save_attempts'] ),
		'save_applies' => count( $effects['save_applies'] ),
		'metadata_attempts' => count( $effects['meta_attempts'] ),
		'metadata_writes' => count( $effects['meta_writes'] ) + count( $effects['meta_deletes'] ),
		'activity_index_syncs' => count( $effects['index_syncs'] ),
		'topic_recalculations' => count( $effects['topic_recalculations'] ),
		'new_activity_dispatches' => count( array_filter( $effects['actions'], static fn( array $event ): bool => 'iarf_new_activity' === $event['hook'] ) ),
		'mention_scans_scheduled' => count( array_filter( $effects['scheduled_actions'], static fn( array $event ): bool => 'iarf_async_mention_scan' === $event['hook'] ) ),
	];
}

function iarf_resource_activity_test_error( mixed $result, string $code, int $status, int $activityId, int $resourceId, string $type ): array {
	iarf_resource_activity_test_assert( is_wp_error( $result ), 'resource activity save failure was reported as success' );
	iarf_resource_activity_test_assert( $code === $result->get_error_code(), 'resource activity returned an unexpected finite error code' );
	$data = $result->get_error_data();
	iarf_resource_activity_test_assert( is_array( $data ) && $status === (int) ( $data['status'] ?? 0 ), 'resource activity error omitted its finite status' );
	iarf_resource_activity_test_assert( false === ( $data['retryable'] ?? null ) && true === ( $data['reconciliation_required'] ?? null ), 'resource activity error omitted reconciliation policy' );
	iarf_resource_activity_test_assert( 'activity' === ( $data['reconciliation_stage'] ?? '' ) && $activityId === (int) ( $data['activity_id'] ?? 0 ), 'resource activity error omitted activity reconciliation identity' );
	iarf_resource_activity_test_assert( $resourceId === (int) ( $data['resource_id'] ?? 0 ) && $type === ( $data['resource_type'] ?? '' ), 'resource activity error omitted resource reconciliation identity' );
	$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
	iarf_resource_activity_test_assert( ! str_contains( $encoded, 'private resource activity fixture' ) && ! str_contains( $encoded, 'PRIVATE' ), 'resource activity error exposed a private fixture diagnostic' );
	iarf_resource_activity_test_assert( ! str_contains( strtolower( $result->get_error_message() ), 'rollback' ), 'resource activity error claimed the after-apply row was rolled back' );
	return $data;
}

function iarf_resource_activity_test_direct_failure( string $name, string $mode ): void {
	$activityId = 301;
	$resourceId = 401;
	$type = 'fixture_resource';
	iarf_resource_activity_test_reset();
	$before = iarf_resource_activity_test_seed_activity( $activityId, $type, $resourceId );
	$GLOBALS['iarf_resource_activity_test_meta'][$activityId] = [ 'iarf_topic_title' => 'Old resource topic' ];
	$args = [ 'action' => 'Updated resource action', 'content' => '<p>Updated resource payload</p>', 'component' => 'groups', 'item_id' => 12, 'user_id' => 99, 'hide_sitewide' => true, 'iarf_topic_title' => 'New resource topic' ];
	$GLOBALS['iarf_resource_activity_test_save_mode'] = $mode;
	$result = iarf_sync_resource_activity( $type, $resourceId, $args );
	$data = iarf_resource_activity_test_error( $result, 'resource_activity_save_failed', 503, $activityId, $resourceId, $type );
	$expectedContent = 'throw_after_apply' === $mode ? $args['content'] : $before->content;
	$expectedAction = 'throw_after_apply' === $mode ? $args['action'] : $before->action;
	$expectedActor = 'throw_after_apply' === $mode ? (int) $args['user_id'] : (int) $before->user_id;
	iarf_resource_activity_test_assert( $expectedContent === $GLOBALS['wpdb']->activities[$activityId]->content && $expectedAction === $GLOBALS['wpdb']->activities[$activityId]->action && $expectedActor === (int) $GLOBALS['wpdb']->activities[$activityId]->user_id, "{$name} retained an unexpected primary activity row or actor" );
	iarf_resource_activity_test_assert( [ 'iarf_topic_title' => 'Old resource topic' ] === iarf_resource_activity_test_meta_snapshot( $activityId ), "{$name} changed helper-owned topic metadata before an accepted save" );
	iarf_resource_activity_test_assert( [] === $GLOBALS['iarf_resource_activity_test_effects']['meta_writes'] && [] === $GLOBALS['iarf_resource_activity_test_effects']['meta_deletes'] && [] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'] && [] === $GLOBALS['iarf_resource_activity_test_effects']['topic_recalculations'], "{$name} continued into helper-owned effects after a failed save" );
	$GLOBALS['iarf_resource_activity_test_cases'][$name] = [ 'error' => $result->get_error_code(), 'status' => (int) $data['status'], 'retryable' => (bool) $data['retryable'], 'reconciliation_stage' => $data['reconciliation_stage'], 'after_apply_row_retained' => 'throw_after_apply' === $mode, 'measurements' => iarf_resource_activity_test_effect_counts() ];
}

function iarf_resource_activity_test_run_direct_healthy(): void {
	$activityId = 302;
	$resourceId = 402;
	$type = 'fixture_resource';
	iarf_resource_activity_test_reset();
	iarf_resource_activity_test_seed_activity( $activityId, $type, $resourceId );
	$GLOBALS['iarf_resource_activity_test_meta'][$activityId] = [ 'iarf_topic_title' => 'Old resource topic' ];
	$result = iarf_sync_resource_activity( $type, $resourceId, [ 'action' => 'Updated resource action', 'content' => '<p>Updated resource payload</p>', 'component' => 'groups', 'item_id' => 12, 'user_id' => 99, 'hide_sitewide' => true, 'iarf_topic_title' => 'New resource topic' ] );
	$row = $GLOBALS['wpdb']->activities[$activityId];
	iarf_resource_activity_test_assert( $activityId === $result, 'healthy resource activity sync did not return its existing activity ID' );
	iarf_resource_activity_test_assert( 'Updated resource action' === $row->action && '<p>Updated resource payload</p>' === $row->content && 99 === (int) $row->user_id && 1 === (int) $row->hide_sitewide, 'healthy resource activity sync lost its accepted payload' );
	iarf_resource_activity_test_assert( [ 'iarf_topic_title' => 'New resource topic' ] === iarf_resource_activity_test_meta_snapshot( $activityId ), 'healthy resource activity sync did not update its topic metadata' );
	iarf_resource_activity_test_assert( [ $activityId ] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'] && [ [ 'title' => 'Old resource topic', 'group_id' => 12 ] ] === $GLOBALS['iarf_resource_activity_test_effects']['topic_recalculations'], 'healthy resource activity sync omitted expected index effects' );
	$GLOBALS['iarf_resource_activity_test_cases']['healthy'] = [ 'activity_id' => $activityId, 'content_sha256' => hash( 'sha256', (string) $row->content ), 'action_sha256' => hash( 'sha256', (string) $row->action ), 'metadata' => iarf_resource_activity_test_meta_snapshot( $activityId ), 'measurements' => iarf_resource_activity_test_effect_counts() ];
}

function iarf_resource_activity_test_run_missing_source(): void {
	iarf_resource_activity_test_reset();
	$result = iarf_sync_resource_activity( 'fixture_resource', 403, [ 'content' => 'Ignored payload', 'iarf_topic_title' => 'Ignored topic' ] );
	iarf_resource_activity_test_assert( 0 === $result && [] === $GLOBALS['wpdb']->activities && [] === $GLOBALS['iarf_resource_activity_test_effects']['save_attempts'] && [] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'], 'missing resource activity source did not preserve its existing zero result' );
	$GLOBALS['iarf_resource_activity_test_cases']['missing_source'] = [ 'result' => 0, 'measurements' => iarf_resource_activity_test_effect_counts() ];
}

function iarf_resource_activity_test_seed_poll(): void {
	$GLOBALS['wpdb']->polls[901] = (object) [ 'poll_id' => 901, 'title' => 'Old poll title', 'description' => 'Old poll content', 'bp_group_id' => 0, 'meeting_id' => 0, 'created_by' => 77, 'status' => 'open', 'poll_options' => '[]', 'settings' => '{"require_login":true}', 'timezone' => 'UTC', 'slug' => 'fixture-poll', 'token' => '', 'created_at' => '2026-10-06 10:00:00', 'updated_at' => '2026-10-06 10:00:00' ];
	iarf_resource_activity_test_seed_activity( 911, 'new_scheduling_poll', 901, [ 'component' => 'activity', 'item_id' => 0, 'action' => 'Old poll action', 'content' => 'Old poll content', 'hide_sitewide' => 0 ] );
	$GLOBALS['iarf_resource_activity_test_meta'][911] = [ 'iarf_topic_title' => 'Old poll title' ];
}

function iarf_resource_activity_test_run_poll_sync( bool $fail ): void {
	iarf_resource_activity_test_reset();
	iarf_resource_activity_test_seed_poll();
	if ( $fail ) $GLOBALS['iarf_resource_activity_test_save_mode'] = 'false';
	$result = ( new IARF_Polls_Service() )->update_scheduler_poll( 901, [ 'title' => 'Updated poll title', 'description' => '<p>Updated poll content</p>' ], 77 );
	$poll = $GLOBALS['wpdb']->polls[901];
	iarf_resource_activity_test_assert( 'Updated poll title' === $poll->title && '<p>Updated poll content</p>' === $poll->description, 'poll activity synchronization changed or rolled back the canonical poll update' );
	if ( $fail ) {
		iarf_resource_activity_test_assert( is_wp_error( $result ) && 'poll_activity_sync_failed' === $result->get_error_code(), 'poll public caller did not return its finite activity synchronization error' );
		$data = $result->get_error_data();
		iarf_resource_activity_test_assert( is_array( $data ) && 503 === (int) ( $data['status'] ?? 0 ) && true === ( $data['primary_saved'] ?? false ) && 901 === (int) ( $data['poll_id'] ?? 0 ) && true === ( $data['reconciliation_required'] ?? false ) && 'activity' === ( $data['reconciliation_stage'] ?? '' ), 'poll public caller omitted primary-save reconciliation context' );
		iarf_resource_activity_test_assert( false === ( $data['retryable'] ?? null ) && 'Old poll content' === $GLOBALS['wpdb']->activities[911]->content && [ 'iarf_topic_title' => 'Old poll title' ] === iarf_resource_activity_test_meta_snapshot( 911 ), 'failed poll sync retried or changed activity projections before save acceptance' );
		$encoded = (string) wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $data ] );
		iarf_resource_activity_test_assert( ! str_contains( $encoded, 'private resource activity fixture' ), 'poll public caller exposed a private activity diagnostic' );
		$GLOBALS['iarf_resource_activity_test_cases']['poll_sync_failure'] = [ 'error' => $result->get_error_code(), 'status' => (int) $data['status'], 'primary_saved' => (bool) $data['primary_saved'], 'poll_id' => (int) $data['poll_id'], 'reconciliation_stage' => $data['reconciliation_stage'], 'canonical_title' => $poll->title, 'measurements' => iarf_resource_activity_test_effect_counts() ];
		return;
	}
	iarf_resource_activity_test_assert( is_object( $result ) && 901 === (int) $result->poll_id, 'healthy poll activity synchronization did not return the updated poll' );
	iarf_resource_activity_test_assert( '<p>Updated poll content</p>' === $GLOBALS['wpdb']->activities[911]->content && 'Updated poll title' === iarf_resource_activity_test_meta_snapshot( 911 )['iarf_topic_title'], 'healthy poll activity synchronization did not project the updated content and topic' );
	iarf_resource_activity_test_assert( [ 911 ] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'], 'healthy poll activity synchronization omitted its activity index update' );
	$GLOBALS['iarf_resource_activity_test_cases']['poll_healthy'] = [ 'poll_id' => (int) $result->poll_id, 'canonical_title' => $poll->title, 'activity_id' => 911, 'activity_content_sha256' => hash( 'sha256', (string) $GLOBALS['wpdb']->activities[911]->content ), 'measurements' => iarf_resource_activity_test_effect_counts() ];
}

/** The published revision of course 920: its card shows this text, never the working row. */
final class IARF_LMS_Publication_Service {
	public function get_published_snapshot( $course_id ) {
		if ( 920 !== (int) $course_id ) return null;
		return [ 'course' => [ 'id' => 920, 'status' => 'published', 'description' => '<p>Updated course content</p>' ] ];
	}
}

function iarf_resource_activity_test_seed_course(): void {
	$GLOBALS['wpdb']->courses[920] = (object) [ 'id' => 920, 'title' => 'Fixture course', 'description' => '<p>Updated course content</p>', 'status' => 'published', 'instructor_id' => 88, 'manager_user_id' => 77 ];
	iarf_resource_activity_test_seed_activity( 921, 'new_course', 920, [ 'component' => 'iarf_rich_media', 'item_id' => 0, 'user_id' => 88, 'action' => 'Old course action', 'content' => 'Old course content' ] );
	$GLOBALS['iarf_resource_activity_test_meta'][921] = [ 'iarf_topic_title' => 'Course topic' ];
}

function iarf_resource_activity_test_run_course_sync(): void {
	iarf_resource_activity_test_reset();
	iarf_resource_activity_test_seed_course();
	$service = new IARF_Course_Service();
	$GLOBALS['iarf_resource_activity_test_save_mode'] = 'false';
	$failed = $service->sync_publication_activity( 920 );
	$warning = $service->get_publication_warning();
	iarf_resource_activity_test_assert( is_wp_error( $failed ) && 'resource_activity_save_failed' === $failed->get_error_code(), 'course public caller did not forward the resource activity save error' );
	iarf_resource_activity_test_assert( is_array( $warning ) && $warning === [ 'code' => $failed->get_error_code(), 'message' => $failed->get_error_message() ], 'course publication warning did not forward the synchronization error code and message' );
	iarf_resource_activity_test_assert( 'Old course content' === $GLOBALS['wpdb']->activities[921]->content && 'Course topic' === iarf_resource_activity_test_meta_snapshot( 921 )['iarf_topic_title'], 'failed course sync changed activity primary or topic state' );

	$GLOBALS['iarf_resource_activity_test_save_mode'] = 'success';
	$healthy = $service->sync_publication_activity( 920 );
	iarf_resource_activity_test_assert( 921 === $healthy && null === $service->get_publication_warning(), 'healthy course synchronization did not clear its previous publication warning' );
	$row = $GLOBALS['wpdb']->activities[921];
	iarf_resource_activity_test_assert( '<p>Updated course content</p>' === $row->content && 88 === (int) $row->user_id && str_contains( $row->action, '/member/88' ), 'healthy course synchronization did not project the inert course actor and content' );
	iarf_resource_activity_test_assert( [ 921 ] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'], 'healthy course synchronization omitted its activity index update' );
	$GLOBALS['iarf_resource_activity_test_cases']['course_warning_forward_and_clear'] = [ 'failure_error' => $failed->get_error_code(), 'forwarded_warning' => $warning, 'healthy_activity_id' => $healthy, 'warning_after_healthy_call' => $service->get_publication_warning(), 'activity_content_sha256' => hash( 'sha256', (string) $row->content ), 'measurements' => iarf_resource_activity_test_effect_counts() ];
}

function iarf_resource_activity_test_scope_lock_name( string $label ): string {
	return 'iarf-act-' . substr( hash( 'sha256', 'wp_bp_activity|' . $label ), 0, 48 );
}

function iarf_resource_activity_test_resource_args( int $resourceId, string $title = 'Poll topic', array $overrides = [] ): array {
	return array_merge( [
		'type' => 'new_scheduling_poll',
		'secondary_item_id' => $resourceId,
		'user_id' => 77,
		'action' => 'Fixture poll actor created a scheduling poll.',
		'content' => 'Poll card content.',
		'component' => 'groups',
		'item_id' => 42,
		'hide_sitewide' => true,
		'iarf_topic_title' => $title,
		'iarf_activity_tags' => [ 'poll-' . $resourceId, 'featured' ],
		'ensure_activity_delivery' => true,
	], $overrides );
}

function iarf_resource_activity_test_finite_error( mixed $result, ?string $code = null, ?int $status = null ): array {
	iarf_resource_activity_test_assert( is_wp_error( $result ), 'resource activity admission did not return a finite WP_Error' );
	if ( null !== $code ) iarf_resource_activity_test_assert( $code === $result->get_error_code(), 'resource activity admission returned an unexpected error code' );
	$data = $result->get_error_data();
	iarf_resource_activity_test_assert( is_array( $data ) && (int) ( $data['status'] ?? 0 ) > 0, 'resource activity admission omitted finite error status data' );
	if ( null !== $status ) iarf_resource_activity_test_assert( $status === (int) $data['status'], 'resource activity admission returned the wrong finite status' );
	iarf_resource_activity_test_assert( ! str_contains( strtolower( $result->get_error_message() ), 'rollback' ), 'resource activity error claimed a row was rolled back' );
	return $data;
}

function iarf_resource_activity_test_assert_no_projection_effects( string $label, int $expectedMetadataAttempts = 0 ): void {
	$effects = $GLOBALS['iarf_resource_activity_test_effects'];
	iarf_resource_activity_test_assert( $expectedMetadataAttempts === count( $effects['meta_attempts'] ) && [] === $effects['index_syncs'] && [] === $effects['topic_recalculations'], "{$label} ran unexpected metadata or index projection" );
	iarf_resource_activity_test_assert( 0 === iarf_resource_activity_test_effect_counts()['new_activity_dispatches'] && 0 === iarf_resource_activity_test_effect_counts()['mention_scans_scheduled'], "{$label} dispatched activity or mention effects after failure" );
}

function iarf_resource_activity_test_measurements(): array {
	$rows = [];
	foreach ( $GLOBALS['wpdb']->activities as $id => $row ) {
		$rows[] = [
			'id' => (int) $id,
			'type' => (string) ( $row->type ?? '' ),
			'component' => (string) ( $row->component ?? '' ),
			'item_id' => (int) ( $row->item_id ?? 0 ),
			'secondary_item_id' => (int) ( $row->secondary_item_id ?? 0 ),
			'user_id' => (int) ( $row->user_id ?? 0 ),
			'content_sha256' => hash( 'sha256', (string) ( $row->content ?? '' ) ),
		];
	}
	return [
		'effects' => iarf_resource_activity_test_effect_counts(),
		'lease_events' => $GLOBALS['wpdb']->state->events,
		'fixture_sql_events' => $GLOBALS['wpdb']->sql_events,
		'final_rows' => $rows,
		'final_metadata' => $GLOBALS['wpdb']->meta,
	];
}

function iarf_resource_activity_test_create_conflict( string $kind ): void {
	$resourceId = 'topic_writer' === $kind ? 6101 : 6102;
	$title = 'Competing resource topic';
	$args = iarf_resource_activity_test_resource_args( $resourceId, $title );
	iarf_resource_activity_test_reset();
	$args['ensure_activity_delivery'] = false;
	$args['content'] = 'Original conflict row.';
	$args['action'] = 'Original conflict action.';
	$activityId = 1200 + $resourceId;
	iarf_resource_activity_test_seed_activity( $activityId, 'new_scheduling_poll', $resourceId, [ 'item_id' => 42, 'content' => 'Original conflict row.' ] );
	$GLOBALS['wpdb']->meta[$activityId] = [ 'iarf_topic_title' => 'Old conflict topic', 'iarf_activity_tags' => 'poll-' . $resourceId ];
	$second = new IARF_Resource_Activity_Fixture_DB( $GLOBALS['wpdb']->state, 2 );
	$writer = new IARF_Activity_Thread_Fence( $second, 'wp_bp_activity' );
	$held = 'topic_writer' === $kind
		? $writer->hold_topics( [ [ 'component' => 'groups', 'group_id' => 42, 'title' => $title ] ] )
		: $writer->hold_root( $activityId );
	iarf_resource_activity_test_assert( true === $held, "{$kind} fixture could not hold its competing lease" );
	$before = clone $GLOBALS['wpdb']->activities[$activityId];
	$result = 'topic_writer' === $kind
		? iarf_ensure_resource_activity( $args )
		: iarf_sync_resource_activity( 'new_scheduling_poll', $resourceId, [ 'content' => 'Updated conflict row.', 'component' => 'groups', 'item_id' => 42, 'iarf_topic_title' => $title ] );
	$data = iarf_resource_activity_test_finite_error( $result, 'activity_thread_busy', 409 );
	iarf_resource_activity_test_assert( $before == $GLOBALS['wpdb']->activities[$activityId], "{$kind} conflict mutated the existing primary row" );
	iarf_resource_activity_test_assert_no_projection_effects( $kind );
	IARF_Activity_Thread_Fence::release_request();
	iarf_resource_activity_test_assert( [] === $GLOBALS['wpdb']->state->locks, "{$kind} fixture did not release the competing lease" );
	if ( 'topic_writer' === $kind ) {
		$admitted = iarf_ensure_resource_activity( $args );
		iarf_resource_activity_test_assert( $activityId === $admitted, 'existing resource card was not admitted after topic release' );
	} else {
		$admitted = iarf_sync_resource_activity( 'new_scheduling_poll', $resourceId, [ 'content' => 'Updated conflict row.', 'component' => 'groups', 'item_id' => 42, 'iarf_topic_title' => $title ] );
		iarf_resource_activity_test_assert( $activityId === $admitted, 'existing resource card was not admitted after root release' );
	}
	$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['competing_' . $kind] = [ 'blocked_code' => $result->get_error_code(), 'blocked_status' => (int) $data['status'], 'admitted_after_release' => $admitted, 'measurements' => iarf_resource_activity_test_measurements() ];
}

function iarf_resource_activity_test_run_resource_admission(): void {
	if ( ! $GLOBALS['iarf_resource_activity_test_candidate'] ) {
		$GLOBALS['iarf_resource_activity_test_cases']['resource_admission'] = [ 'status' => 'candidate_only_skipped', 'reason' => 'resource service is absent from the frozen baseline root' ];
		return;
	}
	$GLOBALS['iarf_resource_activity_test_cases']['resource_admission'] = [];

	// Healthy Poll-card creation, adoption, retained admission, and mention ordering.
	iarf_resource_activity_test_reset();
	$args = iarf_resource_activity_test_resource_args( 6001, 'Poll topic' );
	$id = iarf_ensure_resource_activity( $args );
	iarf_resource_activity_test_assert( is_int( $id ) && $id > 0, 'healthy Poll-card ensure did not create its stable activity ID: ' . iarf_resource_activity_test_result_summary( $id ) );
	$row = $GLOBALS['wpdb']->activities[$id] ?? null;
	iarf_resource_activity_test_assert( is_object( $row ) && 'new_scheduling_poll' === $row->type && 6001 === (int) $row->secondary_item_id, 'healthy Poll-card create did not persist its actual resource tuple' );
	iarf_resource_activity_test_assert( 'Poll topic' === $GLOBALS['wpdb']->meta[$id]['iarf_topic_title'] && 'poll-6001,featured' === $GLOBALS['wpdb']->meta[$id]['iarf_activity_tags'], 'healthy Poll-card metadata was not checked and persisted' );
	$resourceLock = IARF_Activity_Thread_Fence::resource_lock_name( $GLOBALS['wpdb'], 'new_scheduling_poll', 6001 );
	$topicLock = iarf_resource_activity_test_scope_lock_name( 'topic|groups|42|Poll topic' );
	$rootLock = iarf_resource_activity_test_scope_lock_name( (string) $id );
	foreach ( [ $resourceLock, $topicLock, $rootLock ] as $lockName ) iarf_resource_activity_test_assert( (int) ( $GLOBALS['wpdb']->state->locks[$lockName] ?? 0 ) === 1, 'healthy create did not retain resource/topic/root request lease' );
	$observer = $GLOBALS['iarf_resource_activity_test_effects']['after_save_order'][0] ?? [];
	$beforeSave = $GLOBALS['iarf_resource_activity_test_effects']['before_save_order'];
	iarf_resource_activity_test_assert( [ 'phase' => 'before_guard', 'activity_id' => 0, 'component' => 'groups' ] === ( $beforeSave[0] ?? null ) && [ 'phase' => 'after_guard', 'activity_id' => 0, 'component' => 'groups' ] === ( $beforeSave[1] ?? null ) && $id === (int) ( $observer['activity_id'] ?? 0 ) && true === ( $observer['root_admitted_before_observer'] ?? false ) && false === ( $observer['topic_title_ready'] ?? null ) && false === ( $observer['activity_tags_ready'] ?? null ), 'new activity did not pass before-save with ID zero, then reach after-save with its assigned ID/root lease before metadata' );
	$scheduled = array_values( array_filter( $GLOBALS['iarf_resource_activity_test_effects']['scheduled_actions'], static fn( array $event ): bool => 'iarf_async_mention_scan' === $event['hook'] ) );
	iarf_resource_activity_test_assert( 1 === count( $scheduled ) && 'Poll topic' === ( $scheduled[0]['metadata_at_schedule']['iarf_topic_title'] ?? null ) && 'poll-6001,featured' === ( $scheduled[0]['metadata_at_schedule']['iarf_activity_tags'] ?? null ), 'mention scan was not deferred until checked topic and tags were ready' );
	$adopted = iarf_ensure_resource_activity( $args );
	iarf_resource_activity_test_assert( $id === $adopted && 1 === count( $GLOBALS['iarf_resource_activity_test_effects']['add_attempts'] ), 'resource ensure adoption created a duplicate instead of returning its stable ID' );
	iarf_resource_activity_test_assert( 1 === iarf_resource_activity_test_effect_counts()['new_activity_dispatches'] && 1 === iarf_resource_activity_test_effect_counts()['mention_scans_scheduled'], 'completed delivery replay repeated dispatch or mention scheduling' );
	$retainedLocks = array_keys( $GLOBALS['wpdb']->state->locks );
	IARF_Activity_Thread_Fence::release_request();
	iarf_resource_activity_test_assert( [] === $GLOBALS['wpdb']->state->locks, 'resource/topic/root request leases were not cleaned at the end of the fixture request' );
	$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['healthy_poll_create_adopt'] = [ 'created_id' => $id, 'adopted_id' => $adopted, 'retained_lock_names' => $retainedLocks, 'locks_cleaned' => true, 'measurements' => iarf_resource_activity_test_measurements() ];

	// A competing owner blocks the same resource before add; a distinct ID remains independent.
	iarf_resource_activity_test_reset();
	$second = new IARF_Resource_Activity_Fixture_DB( $GLOBALS['wpdb']->state, 2 );
	$otherFence = new IARF_Activity_Thread_Fence( $second, 'wp_bp_activity' );
	$held = $otherFence->hold_resource( 'new_scheduling_poll', 6002 );
	iarf_resource_activity_test_assert( true === $held, 'second connection could not hold the competing resource lease' );
	$blocked = iarf_ensure_resource_activity( iarf_resource_activity_test_resource_args( 6002 ) );
	$blockedData = iarf_resource_activity_test_finite_error( $blocked, 'activity_thread_busy', 409 );
	iarf_resource_activity_test_assert( [] === $GLOBALS['wpdb']->activities && [] === $GLOBALS['iarf_resource_activity_test_effects']['add_attempts'], 'same-resource contender added a duplicate before admission' );
	$rowsAfterSameResourceBlock = count( $GLOBALS['wpdb']->activities );
	IARF_Activity_Thread_Fence::release_request();
	$second = new IARF_Resource_Activity_Fixture_DB( $GLOBALS['wpdb']->state, 2 );
	$otherFence = new IARF_Activity_Thread_Fence( $second, 'wp_bp_activity' );
	$held = $otherFence->hold_resource( 'new_scheduling_poll', 6003 );
	iarf_resource_activity_test_assert( true === $held, 'second connection could not hold the independent resource lease' );
	$independent = iarf_ensure_resource_activity( iarf_resource_activity_test_resource_args( 6004 ) );
	iarf_resource_activity_test_assert( is_int( $independent ) && 1 === count( $GLOBALS['iarf_resource_activity_test_effects']['add_attempts'] ), 'independent resource ID was not admitted while another resource was held' );
	$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['resource_contention'] = [ 'blocked_code' => $blocked->get_error_code(), 'blocked_status' => (int) $blockedData['status'], 'rows_after_same_resource_block' => $rowsAfterSameResourceBlock, 'independent_id' => $independent, 'measurements' => iarf_resource_activity_test_measurements() ];

	// Topic/root writers block existing-card projection and allow it after release.
	iarf_resource_activity_test_create_conflict( 'topic_writer' );
	iarf_resource_activity_test_create_conflict( 'root_writer' );

	// Source and topic changes after initial lookup are detected under admitted rereads.
	foreach ( [ 'stale_source', 'stale_topic' ] as $kind ) {
		$args = iarf_resource_activity_test_resource_args( 'stale_source' === $kind ? 6201 : 6202, 'Replacement topic' );
		iarf_resource_activity_test_reset();
		$activityId = 1400 + (int) $args['secondary_item_id'];
		iarf_resource_activity_test_seed_activity( $activityId, 'new_scheduling_poll', (int) $args['secondary_item_id'], [ 'item_id' => 42 ] );
		$GLOBALS['wpdb']->meta[$activityId] = [ 'iarf_topic_title' => 'Prior topic', 'iarf_activity_tags' => 'old-tag' ];
		$changed = false;
		$GLOBALS['wpdb']->state->before_read = static function ( string $sql, ActivityMutationDatabaseState $state ) use ( &$changed, $kind, $activityId ): void {
			if ( $changed ) return;
			if ( 'stale_source' === $kind && str_starts_with( $sql, 'SELECT meta_value FROM `wp_bp_activity_meta`' ) ) {
				$state->rows[$activityId]['component'] = 'activity';
				$changed = true;
			} elseif ( 'stale_topic' === $kind && str_starts_with( $sql, 'SELECT DISTINCT a.id FROM' ) ) {
				$state->meta[$activityId]['iarf_topic_title'] = 'Concurrent topic';
				$changed = true;
			}
		};
		$result = iarf_ensure_resource_activity( $args );
		$data = iarf_resource_activity_test_finite_error( $result, 'activity_thread_changed', 409 );
		iarf_resource_activity_test_assert( $changed, "{$kind} concurrency seam did not mutate state after initial lookup" );
		iarf_resource_activity_test_assert_no_projection_effects( $kind );
		$GLOBALS['iarf_resource_activity_test_cases']['resource_admission'][$kind] = [ 'error' => $result->get_error_code(), 'status' => (int) $data['status'], 'concurrent_state_retained' => true, 'measurements' => iarf_resource_activity_test_measurements() ];
	}

	// Existing-card identity arguments are checked against the admitted tuple.
	iarf_resource_activity_test_reset();
	$args = iarf_resource_activity_test_resource_args( 6301, 'Identity topic' );
	$activityId = 1501;
	iarf_resource_activity_test_seed_activity( $activityId, 'new_scheduling_poll', 6301, [ 'item_id' => 42 ] );
	$GLOBALS['wpdb']->meta[$activityId] = [ 'iarf_topic_title' => 'Identity topic', 'iarf_activity_tags' => 'old' ];
	$result = iarf_ensure_resource_activity( array_merge( $args, [ 'component' => 'activity' ] ) );
	$data = iarf_resource_activity_test_finite_error( $result, 'resource_activity_changed', 409 );
	iarf_resource_activity_test_assert( true === ( $data['reconciliation_required'] ?? false ) && [] === $GLOBALS['iarf_resource_activity_test_effects']['meta_attempts'] && [] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'], 'explicit mismatched resource identity was projected instead of refused' );
	$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['explicit_identity_mismatch'] = [ 'error' => $result->get_error_code(), 'status' => (int) $data['status'], 'measurements' => iarf_resource_activity_test_measurements() ];

	// Checked metadata failure modes retain the primary row and stop all later projections.
	$metadataModes = [ 'false_noapply', 'throw_before_apply', 'throw_after_apply', 'conflicting_duplicates', 'read_failure_after_apply' ];
	foreach ( $metadataModes as $mode ) {
		iarf_resource_activity_test_reset();
		$GLOBALS['iarf_resource_activity_test_meta_mode'] = $mode;
		$result = iarf_ensure_resource_activity( iarf_resource_activity_test_resource_args( 6400 + count( $GLOBALS['iarf_resource_activity_test_cases']['resource_admission'] ), 'Unaccepted title' ) );
		$data = iarf_resource_activity_test_finite_error( $result, 'resource_activity_projection_failed', 503 );
		iarf_resource_activity_test_assert( true === ( $data['reconciliation_required'] ?? false ) && false === ( $data['retryable'] ?? null ) && 'metadata' === ( $data['reconciliation_stage'] ?? '' ), "{$mode} omitted finite metadata reconciliation policy" );
		iarf_resource_activity_test_assert( count( $GLOBALS['wpdb']->activities ) === 1 && 1 === iarf_resource_activity_test_effect_counts()['primary_activity_add_applications'], "{$mode} did not retain the primary activity row" );
		iarf_resource_activity_test_assert_no_projection_effects( $mode, 1 );
		if ( 'throw_after_apply' === $mode || 'read_failure_after_apply' === $mode ) iarf_resource_activity_test_assert( 'Unaccepted title' === ( $GLOBALS['wpdb']->meta[1001]['iarf_topic_title'] ?? null ), "{$mode} did not retain its already-applied metadata write" );
		if ( 'conflicting_duplicates' === $mode ) iarf_resource_activity_test_assert( is_array( $GLOBALS['wpdb']->meta[1001]['iarf_topic_title'] ?? null ) && 2 === count( $GLOBALS['wpdb']->meta[1001]['iarf_topic_title'] ), 'conflicting raw metadata duplicates were not retained for reconciliation' );
		$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['metadata_' . $mode] = [ 'error' => $result->get_error_code(), 'status' => (int) $data['status'], 'metadata_after_failure' => $GLOBALS['wpdb']->meta[1001]['iarf_topic_title'] ?? null, 'measurements' => iarf_resource_activity_test_measurements() ];
	}

	// An unchanged-value false is accepted only by exact raw readback; slash/Unicode survives.
	iarf_resource_activity_test_reset();
	$title = 'Café \\ 日本語 topic';
	$activityId = 1601;
	iarf_resource_activity_test_seed_activity( $activityId, 'new_scheduling_poll', 6501, [ 'item_id' => 42 ] );
	$GLOBALS['wpdb']->meta[$activityId] = [ 'iarf_topic_title' => $title, 'iarf_activity_tags' => 'poll-6501,featured' ];
	$GLOBALS['iarf_resource_activity_test_meta_mode'] = 'unchanged_false';
	$healthy = iarf_ensure_resource_activity( iarf_resource_activity_test_resource_args( 6501, $title ) );
	iarf_resource_activity_test_assert( $activityId === $healthy && $title === $GLOBALS['wpdb']->meta[$activityId]['iarf_topic_title'], 'unchanged-value false metadata result failed exact raw readback or altered a literal slash/Unicode title' );
	iarf_resource_activity_test_assert( [ $activityId ] === $GLOBALS['iarf_resource_activity_test_effects']['index_syncs'] && [] === $GLOBALS['iarf_resource_activity_test_effects']['topic_recalculations'], 'unchanged healthy adoption omitted expected index behavior or recalculated an unchanged topic' );
	$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['unchanged_false_raw_readback'] = [ 'activity_id' => $healthy, 'title_sha256' => hash( 'sha256', $title ), 'measurements' => iarf_resource_activity_test_measurements() ];

	// Failed primary adds are finite. A post-apply throw is adopted on retry without duplicate add.
	foreach ( [ 'false', 'wp_error', 'throw_after_apply' ] as $mode ) {
		iarf_resource_activity_test_reset();
		$GLOBALS['iarf_resource_activity_test_add_mode'] = $mode;
		$resourceId = 6600 + array_search( $mode, [ 'false', 'wp_error', 'throw_after_apply' ], true );
		$result = iarf_ensure_resource_activity( iarf_resource_activity_test_resource_args( $resourceId, 'Retry topic' ) );
		$data = iarf_resource_activity_test_finite_error( $result, null, null );
		iarf_resource_activity_test_assert( '' !== $result->get_error_code() && (int) $data['status'] > 0, "{$mode} primary add did not return a finite failure" );
		$firstId = (int) ( $data['activity_id'] ?? 0 );
		$retained = count( $GLOBALS['wpdb']->activities );
		iarf_resource_activity_test_assert_no_projection_effects( "{$mode} primary add failure" );
		if ( 'throw_after_apply' === $mode ) iarf_resource_activity_test_assert( 1 === $retained && $firstId > 0, 'throw-after-row primary add did not preserve its actual activity identity' );
		else iarf_resource_activity_test_assert( 0 === $retained, "{$mode} primary add unexpectedly retained an activity row" );
		$retryArgs = iarf_resource_activity_test_resource_args( $resourceId, 'Retry topic' );
		$GLOBALS['iarf_resource_activity_test_add_mode'] = 'success';
		$retried = iarf_ensure_resource_activity( $retryArgs );
		iarf_resource_activity_test_assert( is_int( $retried ) && $retried > 0 && 1 === count( $GLOBALS['wpdb']->activities ), "{$mode} primary add retry did not produce or adopt one stable activity" );
		if ( 'throw_after_apply' === $mode ) iarf_resource_activity_test_assert( $firstId === $retried && 1 === iarf_resource_activity_test_effect_counts()['primary_activity_add_attempts'], 'throw-after-row retry duplicated the primary activity instead of adopting it' );
		else iarf_resource_activity_test_assert( 2 === iarf_resource_activity_test_effect_counts()['primary_activity_add_attempts'], "{$mode} no-row retry did not make exactly one later primary add" );
		$replay = iarf_ensure_resource_activity( $retryArgs );
		iarf_resource_activity_test_assert( $retried === $replay && 1 === iarf_resource_activity_test_effect_counts()['new_activity_dispatches'] && 1 === iarf_resource_activity_test_effect_counts()['mention_scans_scheduled'], "{$mode} completed retry replay repeated dispatch/mention effects" );
		$GLOBALS['iarf_resource_activity_test_cases']['resource_admission']['primary_add_' . $mode] = [ 'failure_code' => $result->get_error_code(), 'status' => (int) $data['status'], 'retained_rows_at_failure' => $retained, 'retry_id' => $retried, 'measurements' => iarf_resource_activity_test_measurements() ];
	}
}

/** Existing helper API reproducer; does not require the new owner's API. */
function iarf_resource_activity_test_admission_contention(): void {
    iarf_resource_activity_test_reset();
    $second = new IARF_Resource_Activity_Fixture_DB( $GLOBALS['wpdb']->state, 2 );
    $name = iarf_resource_activity_lock_name( 'new_scheduling_poll', 6701 );
    $held = $second->get_var( $second->prepare( 'SELECT GET_LOCK(%s,0)', $name ) );
    iarf_resource_activity_test_assert( 1 === $held, 'baseline-compatible competitor did not acquire the resource lock' );
    $result = iarf_ensure_resource_activity( iarf_resource_activity_test_resource_args( 6701 ) );
    iarf_resource_activity_test_finite_error( $result, 'activity_thread_busy', 409 );
    iarf_resource_activity_test_assert( [] === $GLOBALS['wpdb']->activities && [] === $GLOBALS['iarf_resource_activity_test_effects']['add_attempts'], 'resource contention reached primary creation' );
    $second->get_var( $second->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
    $GLOBALS['iarf_resource_activity_test_cases']['admission_contention'] = [ 'status' => 'passed', 'measurements' => iarf_resource_activity_test_measurements() ];
}

function iarf_resource_activity_test_run_case( string $case ): void {
	$allowed = [ 'all', 'false_before_write', 'throw_before_write', 'throw_after_apply', 'healthy', 'missing_source', 'poll_sync_failure', 'poll_healthy', 'course_warning_forward_and_clear', 'resource_admission', 'admission_contention' ];
	if ( ! in_array( $case, $allowed, true ) ) throw new RuntimeException( 'Unsupported resource activity fixture selector: ' . $case );
	$GLOBALS['iarf_resource_activity_test_assertions'] = 0;
	$GLOBALS['iarf_resource_activity_test_cases'] = [];
	if ( 'admission_contention' === $case ) { iarf_resource_activity_test_admission_contention(); return; }
	$GLOBALS['iarf_resource_activity_test_candidate'] = $GLOBALS['iarf_resource_activity_test_candidate'] ?? false;
	$cases = [
		'false_before_write' => static fn() => iarf_resource_activity_test_direct_failure( 'false_before_write', 'false' ),
		'throw_before_write' => static fn() => iarf_resource_activity_test_direct_failure( 'throw_before_write', 'throw_before_apply' ),
		'throw_after_apply' => static fn() => iarf_resource_activity_test_direct_failure( 'throw_after_apply', 'throw_after_apply' ),
		'healthy' => 'iarf_resource_activity_test_run_direct_healthy',
		'missing_source' => 'iarf_resource_activity_test_run_missing_source',
		'poll_sync_failure' => static fn() => iarf_resource_activity_test_run_poll_sync( true ),
		'poll_healthy' => static fn() => iarf_resource_activity_test_run_poll_sync( false ),
		'course_warning_forward_and_clear' => 'iarf_resource_activity_test_run_course_sync',
		'resource_admission' => 'iarf_resource_activity_test_run_resource_admission',
	];
	foreach ( $cases as $name => $callback ) if ( 'all' === $case || $case === $name ) $callback();
}

try {
	$GLOBALS['wpdb'] = new IARF_Resource_Activity_Fixture_DB();
	iarf_resource_activity_test_run_case( $resourceActivityCase );
	echo wp_json_encode( [ 'fixture' => 'resource_activity_sync', 'root' => $resourceActivityRoot, 'case' => $resourceActivityCase, 'assertions' => $GLOBALS['iarf_resource_activity_test_assertions'], 'cases' => $GLOBALS['iarf_resource_activity_test_cases'] ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
	fwrite( STDERR, 'Resource activity sync fixture failed: ' . $throwable->getMessage() . PHP_EOL );
	exit( 1 );
}
