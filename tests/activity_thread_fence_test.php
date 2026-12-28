<?php
/** Focused, SQL-aware protocol checks for the real activity thread fence. */
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private array $errors = array();
		private array $data = array();
		public function __construct( string $code = '', string $message = '', $data = null ) { if ( $code !== '' ) $this->add( $code, $message, $data ); }
		public function add( string $code, string $message, $data = null ): void { $this->errors[$code] = $message; $this->data[$code] = $data; }
		public function get_error_code(): string { return (string) ( array_key_first( $this->errors ) ?? '' ); }
		public function get_error_message(): string { return (string) ( reset( $this->errors ) ?: '' ); }
		public function get_error_data() { return $this->data[$this->get_error_code()] ?? null; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ): bool { return $value instanceof WP_Error; } }
$GLOBALS['fence_hooks'] = array();
function add_action( string $hook, $callback, int $priority, int $args ): void { $GLOBALS['fence_hooks'][$hook] = array( $callback, $priority, $args ); }
function wp_cache_delete( $key, string $group ): bool { return true; }
function buddypress() { return (object) array( 'activity' => (object) array( 'table_name' => 'wp_bp_activity' ) ); }
$GLOBALS['fence_participate_calls'] = array();
if ( ! function_exists( 'iarf_user_can_participate_in_activity' ) ) {
	function iarf_user_can_participate_in_activity( $activity, $user_id = null ): bool {
		$root_id = (int) $activity; $uid = (int) $user_id;
		$GLOBALS['fence_participate_calls'][] = array( $root_id, $uid );
		// Fixture rule: user 8 is the read-only course reader for root 1 only.
		return !( 1 === $root_id && 8 === $uid );
	}
}

final class FenceShared {
	/** @var array<string,int> */ public array $locks = array();
	/** @var array<int,array<string,mixed>> */ public array $rows = array();
	/** @var array<int,array<string,mixed>> */ public array $events = array();
	public function __construct() {
		$this->rows = array(
			1 => array( 'id' => 1, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0, 'hide_sitewide' => 1 ),
			2 => array( 'id' => 2, 'type' => 'activity_comment', 'component' => 'activity', 'item_id' => 1, 'secondary_item_id' => 1, 'hide_sitewide' => 1 ),
			3 => array( 'id' => 3, 'type' => 'activity_comment', 'component' => 'activity', 'item_id' => 4, 'secondary_item_id' => 4, 'hide_sitewide' => 0 ),
			4 => array( 'id' => 4, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0, 'hide_sitewide' => 0 ),
		);
	}
}

/** Strict fake: all recognized SQL is parsed; unexpected SQL fails the fixture. */
final class FenceDB {
	public string $last_error = '';
	public string $dbname = 'fixture_database';
	public string $prefix = 'wp_';
	public int $lost_get_ack = 0;
	public int $lost_release_ack = 0;
	public int $owner_probe_failures = 0;
	public FenceShared $shared;
	public int $connection;
	public function __construct( FenceShared $shared, int $connection ) { $this->shared = $shared; $this->connection = $connection; }
	public function prepare( string $sql, ...$args ): string {
		$n = 0;
		return preg_replace_callback( '/%[isd]/', static function ( $match ) use ( $args, &$n ) {
			if ( ! array_key_exists( $n, $args ) ) throw new RuntimeException( 'Missing fixture parameter.' );
			$v = $args[$n++];
			if ( '%d' === $match[0] ) return (string) (int) $v;
			if ( '%i' === $match[0] ) return '`' . str_replace( '`', '``', (string) $v ) . '`';
			return "'" . str_replace( "'", "''", (string) $v ) . "'";
		}, $sql );
	}
	private function lock_name( string $sql, string $function ): string {
		$pattern = '/^SELECT ' . $function . "\('([^']+)'" . ( $function === 'GET_LOCK' ? ',0' : '' ) . '\)' . ( $function === 'IS_USED_LOCK' ? ' AS owner,CONNECTION_ID\(\) AS connection' : '' ) . '$/';
		if ( ! preg_match( $pattern, $sql, $match ) ) throw new RuntimeException( 'Unexpected fixture SQL: ' . $sql );
		return $match[1];
	}
	public function get_var( string $sql ) {
		if ( str_starts_with( $sql, 'SELECT GET_LOCK(' ) ) {
			$name = $this->lock_name( $sql, 'GET_LOCK' );
			$this->shared->events[] = array( 'GET', $this->connection, $name );
			if ( isset( $this->shared->locks[$name] ) && $this->shared->locks[$name] !== $this->connection ) return 0;
			$this->shared->locks[$name] = $this->connection;
			if ( $this->lost_get_ack > 0 ) { $this->lost_get_ack--; $this->last_error = 'lost get acknowledgment'; return null; }
			return 1;
		}
		if ( str_starts_with( $sql, 'SELECT RELEASE_LOCK(' ) ) {
			$name = $this->lock_name( $sql, 'RELEASE_LOCK' );
			$this->shared->events[] = array( 'RELEASE', $this->connection, $name );
			if ( ( $this->shared->locks[$name] ?? null ) !== $this->connection ) return 0;
			unset( $this->shared->locks[$name] );
			if ( $this->lost_release_ack > 0 ) { $this->lost_release_ack--; $this->last_error = 'lost release acknowledgment'; return null; }
			return 1;
		}
		throw new RuntimeException( 'Unexpected fixture scalar SQL: ' . $sql );
	}
	public function get_row( string $sql, $format = null ) {
		if ( str_starts_with( $sql, 'SELECT IS_USED_LOCK(' ) ) {
			$name = $this->lock_name( $sql, 'IS_USED_LOCK' );
			$this->shared->events[] = array( 'OWNER', $this->connection, $name );
			if ( $this->owner_probe_failures > 0 ) { $this->owner_probe_failures--; $this->last_error = 'lost owner probe'; return null; }
			return array( 'owner' => $this->shared->locks[$name] ?? null, 'connection' => $this->connection );
		}
		if ( preg_match( '/^SELECT id,type,component,item_id,secondary_item_id,hide_sitewide FROM `wp_bp_activity` WHERE id=(\d+) FOR UPDATE$/', $sql, $match ) ) {
			$this->shared->events[] = array( 'ROW', $this->connection, (int) $match[1] );
			return $this->shared->rows[(int) $match[1]] ?? null;
		}
		throw new RuntimeException( 'Unexpected fixture row SQL: ' . $sql );
	}
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/class-activity-thread-fence.php';
$checks = 0;
$assert = static function ( bool $ok, string $label ) use ( &$checks ): void { $checks++; if ( ! $ok ) throw new RuntimeException( $label ); };
$new = static function ( int $item, int $parent, bool $errors = true ): object { return (object) array( 'id' => 0, 'type' => 'activity_comment', 'component' => 'activity', 'item_id' => $item, 'secondary_item_id' => $parent, 'hide_sitewide' => 0, 'error_type' => $errors ? 'wp_error' : 'bool', 'errors' => $errors ? new WP_Error() : null ); };
$lock = static fn( int $root ): string => 'iarf-act-' . substr( hash( 'sha256', 'wp_bp_activity|' . $root ), 0, 48 );
$topic_lock = static fn( string $label ): string => 'iarf-act-' . substr( hash( 'sha256', 'wp_bp_activity|' . $label ), 0, 48 );
$shared = new FenceShared(); $a = new FenceDB( $shared, 101 ); $b = new FenceDB( $shared, 202 );
$fence_a = new IARF_Activity_Thread_Fence( $a, 'wp_bp_activity' ); $fence_b = new IARF_Activity_Thread_Fence( $b, 'wp_bp_activity' );
$resource_lock = static function ( string $type, int $resource_id ) use ( $a ): string {
	$database_name = defined( 'DB_NAME' ) ? DB_NAME : ( $a->dbname ?? '' );
	$identity = implode( '|', array( (string) $database_name, (string) ( $a->prefix ?? '' ), $type, $resource_id ) );
	return 'iarf_resource_activity_' . substr( hash( 'sha256', $identity ), 0, 40 );
};
$value = $fence_a->run( array( 4, 1, 4 ), static function () use ( $fence_a, $fence_b, $assert ): string {
	$nested = $fence_a->run( array( 4 ), static fn(): string => 'nested' );
	$assert( $nested === 'nested', 'Nested scope did not reuse its lock' );
	$called = false; $busy = $fence_b->run( array( 1 ), static function () use ( &$called ): void { $called = true; } );
	$assert( is_wp_error( $busy ) && $busy->get_error_code() === 'activity_thread_busy' && !$called, 'Second connection entered a held root' );
	return 'outer';
} );
$assert( $value === 'outer' && $shared->locks === array(), 'Outer scope did not release its roots' );
$gets = array_values( array_filter( $shared->events, static fn( $e ) => $e[0] === 'GET' && $e[1] === 101 ) );
$assert( count( $gets ) === 2 && $gets[0][2] === $lock( 1 ) && $gets[1][2] === $lock( 4 ), 'Roots were not sorted/deduplicated or nested GET repeated' );

$resource_type = 'calendar'; $resource_id = 501; $resource_name = $resource_lock( $resource_type, $resource_id );
$assert( IARF_Activity_Thread_Fence::resource_lock_name( $a, $resource_type, $resource_id ) === $resource_name, 'Resource lock name did not match the existing helper identity algorithm' );
$resource_event_offset = count( $shared->events ); $nested_resource_called = false; $busy_resource_called = false; $independent_resource_called = false;
$resource_result = $fence_a->run_resource( $resource_type, $resource_id, static function () use ( $fence_a, $fence_b, $resource_type, $resource_id, $resource_name, $shared, &$nested_resource_called, &$busy_resource_called, &$independent_resource_called, $assert ): string {
	$nested = $fence_a->run_resource( $resource_type, $resource_id, static function () use ( &$nested_resource_called ): string { $nested_resource_called = true; return 'nested resource'; } );
	$assert( $nested === 'nested resource' && $nested_resource_called && ( $shared->locks[$resource_name] ?? null ) === 101, 'Nested resource scope did not reuse and retain the outer lock' );
	$busy = $fence_b->run_resource( $resource_type, $resource_id, static function () use ( &$busy_resource_called ): void { $busy_resource_called = true; } );
	$assert( is_wp_error( $busy ) && $busy->get_error_code() === 'activity_thread_busy' && ! $busy_resource_called, 'Second connection entered a held resource' );
	$independent = $fence_b->run_resource( $resource_type, $resource_id + 1, static function () use ( &$independent_resource_called ): string { $independent_resource_called = true; return 'independent'; } );
	$assert( $independent === 'independent' && $independent_resource_called, 'An independent resource ID was blocked by another resource lock' );
	return 'resource';
} );
$resource_events = array_slice( $shared->events, $resource_event_offset );
$resource_a_gets = array_values( array_filter( $resource_events, static fn( $event ) => $event[0] === 'GET' && $event[1] === 101 && $event[2] === $resource_name ) );
$resource_a_releases = array_values( array_filter( $resource_events, static fn( $event ) => $event[0] === 'RELEASE' && $event[1] === 101 && $event[2] === $resource_name ) );
$assert( $resource_result === 'resource' && count( $resource_a_gets ) === 1 && count( $resource_a_releases ) === 1 && $shared->locks === array(), 'Nested resource calls repeated GET or failed balanced release' );
$later_resource_called = false;
$later_resource = $fence_b->run_resource( $resource_type, $resource_id, static function () use ( &$later_resource_called ): string { $later_resource_called = true; return 'admitted later'; } );
$assert( $later_resource === 'admitted later' && $later_resource_called && $shared->locks === array(), 'A released resource was not admitted by the competing connection' );

$ordered_topic_label = 'topic|groups|3|resource-order';
$ordered_topic = array( array( 'component' => 'groups', 'group_id' => 3, 'title' => 'resource-order' ) );
$ordering_offset = count( $shared->events );
$ordering_result = $fence_a->run_resource( 'meeting', 72, static function () use ( $fence_a, $ordered_topic ): mixed {
	return $fence_a->run_topics( $ordered_topic, static function () use ( $fence_a ): mixed { return $fence_a->run( array( 83, 82 ), static fn(): bool => true ); } );
} );
$ordered_gets = array_values( array_filter( array_slice( $shared->events, $ordering_offset ), static fn( $event ) => $event[0] === 'GET' && $event[1] === 101 ) );
$assert( $ordering_result === true && array_column( $ordered_gets, 2 ) === array( $resource_lock( 'meeting', 72 ), $topic_lock( $ordered_topic_label ), $lock( 82 ), $lock( 83 ) ) && $shared->locks === array(), 'Resource, topic, and sorted-root scopes were not acquired in order' );

$request_resource_type = 'document'; $request_resource_id = 88; $request_resource_name = $resource_lock( $request_resource_type, $request_resource_id );
$request_resource_result = $fence_a->run_resource( $request_resource_type, $request_resource_id, static function () use ( $fence_a, $request_resource_type, $request_resource_id ): bool {
	return true === $fence_a->hold_resource( $request_resource_type, $request_resource_id );
} );
$request_resource_busy_called = false;
$request_resource_busy = $fence_b->run_resource( $request_resource_type, $request_resource_id, static function () use ( &$request_resource_busy_called ): void { $request_resource_busy_called = true; } );
$assert( $request_resource_result === true && is_wp_error( $request_resource_busy ) && $request_resource_busy->get_error_code() === 'activity_thread_busy' && ! $request_resource_busy_called && ( $shared->locks[$request_resource_name] ?? null ) === 101, 'Resource request lease did not survive scoped-call release' );
IARF_Activity_Thread_Fence::release_request();
$assert( ! isset( $shared->locks[$request_resource_name] ), 'Resource request lease did not release through module cleanup' );
$request_resource_admitted = false;
$request_resource_after_release = $fence_b->run_resource( $request_resource_type, $request_resource_id, static function () use ( &$request_resource_admitted ): string { $request_resource_admitted = true; return 'admitted'; } );
$assert( $request_resource_after_release === 'admitted' && $request_resource_admitted && $shared->locks === array(), 'Resource request cleanup did not admit the competing connection' );

$invalid_resource_calls = array( array( '', 1 ), array( 'Calendar', 1 ), array( 'calendar/x', 1 ), array( "calendar\n", 1 ), array( 'calendar', 0 ), array( 'calendar', -1 ) );
$invalid_resource_callbacks = 0; $invalid_resource_ok = true;
$resource_get_count = count( array_filter( $shared->events, static fn( $event ) => $event[0] === 'GET' ) );
foreach ( $invalid_resource_calls as $invalid_resource ) {
	$invalid_result = $fence_a->run_resource( $invalid_resource[0], $invalid_resource[1], static function () use ( &$invalid_resource_callbacks ): void { $invalid_resource_callbacks++; } );
	if ( ! is_wp_error( $invalid_result ) || $invalid_result->get_error_code() !== 'activity_thread_unavailable' ) $invalid_resource_ok = false;
}
$invalid_resource_hold = $fence_a->hold_resource( 'invalid/type', 1 );
$assert( $invalid_resource_ok && is_wp_error( $invalid_resource_hold ) && $invalid_resource_hold->get_error_code() === 'activity_thread_unavailable' && $invalid_resource_callbacks === 0 && count( array_filter( $shared->events, static fn( $event ) => $event[0] === 'GET' ) ) === $resource_get_count && $shared->locks === array(), 'Invalid resource type or ID was not rejected without callback or lock acquisition' );

$a->lost_release_ack = 1;
$failed_resource_release = $fence_a->run_resource( 'document', 89, static fn(): string => 'callback ran' );
$failed_resource_data = is_wp_error( $failed_resource_release ) ? $failed_resource_release->get_error_data() : array();
$assert( is_wp_error( $failed_resource_release ) && $failed_resource_release->get_error_code() === 'activity_thread_release_failed' && is_array( $failed_resource_data ) && ( $failed_resource_data['status'] ?? null ) === 503 && ( $failed_resource_data['retryable'] ?? null ) === false && ( $failed_resource_data['reconciliation_required'] ?? null ) === true && $shared->locks === array(), 'Resource release acknowledgment failure did not use the safe release contract' );

$topic_scopes = array(
	array( 'component' => 'groups', 'group_id' => 3, 'title' => 'B' ),
	array( 'component' => 'activity', 'group_id' => 0, 'title' => 'thread' ),
	array( 'component' => 'groups', 'group_id' => 3, 'title' => 'A' ),
	array( 'component' => 'groups', 'group_id' => 3, 'title' => 'B' ),
	array( 'component' => 'groups', 'group_id' => 3, 'title' => '' ),
);
$topic_labels = array( 'topic|activity|0|thread', 'topic|groups|3|A', 'topic|groups|3|B' );
$event_offset = count( $shared->events );
$topic_result = $fence_a->run_topics( $topic_scopes, static function () use ( $fence_a, $assert ) {
	$nested = $fence_a->run_topics( array( array( 'component' => 'groups', 'group_id' => 3, 'title' => 'A' ) ), static fn(): string => 'nested topic' );
	$assert( $nested === 'nested topic', 'Nested topic scope did not reuse its lock' );
	return 'topics';
} );
$topic_gets = array_values( array_filter( array_slice( $shared->events, $event_offset ), static fn( $event ) => $event[0] === 'GET' && $event[1] === 101 ) );
$assert( $topic_result === 'topics' && array_column( $topic_gets, 2 ) === array_map( $topic_lock, $topic_labels ) && $shared->locks === array(), 'Topic scopes were not sorted/deduplicated or nested GET repeated' );

$gets_before_empty_topics = count( array_filter( $shared->events, static fn( $event ) => $event[0] === 'GET' ) );
$empty_topics_called = false;
$empty_topics_result = $fence_a->run_topics( array(), static function () use ( &$empty_topics_called ): string { $empty_topics_called = true; return 'empty'; } );
$ignored_topics_called = false;
$ignored_topics_result = $fence_a->run_topics( array( array( 'component' => 'groups', 'group_id' => 3, 'title' => '' ) ), static function () use ( &$ignored_topics_called ): string { $ignored_topics_called = true; return 'ignored'; } );
$assert( $empty_topics_result === 'empty' && $empty_topics_called && $ignored_topics_result === 'ignored' && $ignored_topics_called && count( array_filter( $shared->events, static fn( $event ) => $event[0] === 'GET' ) ) === $gets_before_empty_topics, 'Empty topic scopes did not call back directly' );

$invalid_topic_scopes = array(
	array( array( 'component' => 'other', 'group_id' => 3, 'title' => 'invalid' ) ),
	array( array( 'component' => 'groups', 'group_id' => 0, 'title' => 'invalid' ) ),
	array( array( 'component' => 'activity', 'group_id' => 1, 'title' => 'invalid' ) ),
	array( array( 'component' => 'groups', 'group_id' => '3', 'title' => 'invalid' ) ),
	array( array( 'component' => 'groups', 'group_id' => 3, 'title' => null ) ),
	array( array( 'component' => 'groups', 'group_id' => 3 ) ),
);
$invalid_topic_callback_calls = 0;
$invalid_topics_ok = true;
foreach ( $invalid_topic_scopes as $invalid_scopes ) {
	$invalid_result = $fence_a->run_topics( $invalid_scopes, static function () use ( &$invalid_topic_callback_calls ): void { $invalid_topic_callback_calls++; } );
	$data = is_wp_error( $invalid_result ) ? $invalid_result->get_error_data() : array();
	if ( ! is_wp_error( $invalid_result ) || $invalid_result->get_error_code() !== 'activity_thread_unavailable' || ! is_array( $data ) || ( $data['status'] ?? null ) !== 503 || ( $data['retryable'] ?? null ) !== false ) $invalid_topics_ok = false;
}
$invalid_hold = $fence_a->hold_topics( $invalid_topic_scopes[0] );
$assert( $invalid_topics_ok && is_wp_error( $invalid_hold ) && $invalid_hold->get_error_code() === 'activity_thread_unavailable' && $invalid_topic_callback_calls === 0 && $shared->locks === array(), 'Malformed topic scopes were not rejected as unavailable' );

$cross_root_topic = array( array( 'component' => 'groups', 'group_id' => 8, 'title' => 'shared-topic' ) );
$cross_root_topic_called = false;
$cross_root_result = $fence_a->run( array( 40 ), static function () use ( $fence_a, $fence_b, $cross_root_topic, &$cross_root_topic_called, $assert ) {
	return $fence_a->run_topics( $cross_root_topic, static function () use ( $fence_b, $cross_root_topic, &$cross_root_topic_called, $assert ) {
		$other_root = $fence_b->run( array( 41 ), static function () use ( $fence_b, $cross_root_topic, &$cross_root_topic_called ) {
			return $fence_b->run_topics( $cross_root_topic, static function () use ( &$cross_root_topic_called ): void { $cross_root_topic_called = true; } );
		} );
		$assert( is_wp_error( $other_root ) && $other_root->get_error_code() === 'activity_thread_busy', 'Same topic did not exclude a second connection across distinct roots' );
		return 'cross-root';
	} );
} );
$assert( $cross_root_result === 'cross-root' && ! $cross_root_topic_called && $shared->locks === array(), 'Cross-root topic exclusion called back or leaked locks' );

$partial_topic_a = 'topic|groups|5|A';
$partial_topic_b = 'topic|groups|5|Z';
$partial_topic_lock_a = $topic_lock( $partial_topic_a );
$partial_topic_lock_b = $topic_lock( $partial_topic_b );
$shared->locks[$partial_topic_lock_b] = 202;
$partial_topic_called = false;
$partial_topic_result = $fence_a->run_topics(
	array( array( 'component' => 'groups', 'group_id' => 5, 'title' => 'Z' ), array( 'component' => 'groups', 'group_id' => 5, 'title' => 'A' ) ),
	static function () use ( &$partial_topic_called ): void { $partial_topic_called = true; }
);
$assert( is_wp_error( $partial_topic_result ) && $partial_topic_result->get_error_code() === 'activity_thread_busy' && ! $partial_topic_called && ! isset( $shared->locks[$partial_topic_lock_a] ) && ( $shared->locks[$partial_topic_lock_b] ?? null ) === 202, 'Partial topic acquisition called back or released another connection lock' );
unset( $shared->locks[$partial_topic_lock_b] );

$preheld_topic = array( array( 'component' => 'groups', 'group_id' => 6, 'title' => 'A-held' ) );
$new_topic = array( array( 'component' => 'groups', 'group_id' => 6, 'title' => 'B-new' ) );
$busy_topic = array( array( 'component' => 'groups', 'group_id' => 6, 'title' => 'C-busy' ) );
$preheld_topic_lock = $topic_lock( 'topic|groups|6|A-held' );
$new_topic_lock = $topic_lock( 'topic|groups|6|B-new' );
$busy_topic_lock = $topic_lock( 'topic|groups|6|C-busy' );
$assert( $fence_a->hold_topics( $preheld_topic ) === true, 'Could not establish a pre-existing topic request hold' );
$shared->locks[$busy_topic_lock] = 202;
$partial_hold = $fence_a->hold_topics( array_merge( $busy_topic, $preheld_topic, $new_topic ) );
$assert( is_wp_error( $partial_hold ) && $partial_hold->get_error_code() === 'activity_thread_busy' && ( $shared->locks[$preheld_topic_lock] ?? null ) === 101 && ! isset( $shared->locks[$new_topic_lock] ) && ( $shared->locks[$busy_topic_lock] ?? null ) === 202, 'Partial topic hold did not preserve existing holds and clean up only acquired scopes' );
IARF_Activity_Thread_Fence::release_request();
$assert( $shared->locks === array( $busy_topic_lock => 202 ), 'Topic request cleanup touched another connection or left its module lock' );
unset( $shared->locks[$busy_topic_lock] );

$request_topic = array( array( 'component' => 'activity', 'group_id' => 0, 'title' => 'request-held' ) );
$topic_hold_result = $fence_a->run_topics( $request_topic, static function () use ( $fence_a, $request_topic ): bool { return true === $fence_a->hold_topics( $request_topic ); } );
$request_topic_called = false;
$request_topic_busy = $fence_b->run_topics( $request_topic, static function () use ( &$request_topic_called ): void { $request_topic_called = true; } );
$shared->locks['unrelated-ambient-lock'] = 101;
IARF_Activity_Thread_Fence::release_request();
$assert( $topic_hold_result === true && is_wp_error( $request_topic_busy ) && $request_topic_busy->get_error_code() === 'activity_thread_busy' && ! $request_topic_called && $shared->locks === array( 'unrelated-ambient-lock' => 101 ), 'Topic request hold did not survive scope release or cleanup touched an unrelated lock' );
unset( $shared->locks['unrelated-ambient-lock'] );

$root_hold_id = 17;
$root_hold_result = $fence_a->hold_root( $root_hold_id );
$root_hold_called = false;
$root_hold_busy = $fence_a->run( array( $root_hold_id ), static function () use ( &$root_hold_called ): void { $root_hold_called = true; }, true );
$root_hold_gets = array_values( array_filter( $shared->events, static fn( $event ) => $event[0] === 'GET' && $event[1] === 101 && $event[2] === $lock( $root_hold_id ) ) );
$assert( $root_hold_result === true && count( $root_hold_gets ) === 1 && ( $shared->locks[$lock( $root_hold_id )] ?? null ) === 101 && is_wp_error( $root_hold_busy ) && $root_hold_busy->get_error_code() === 'activity_thread_busy' && ! $root_hold_called, 'Root request hold changed its compatible lock name or allowed a fenced move' );
IARF_Activity_Thread_Fence::release_request();
$assert( $shared->locks === array(), 'Root request hold did not release through module cleanup' );

$GLOBALS['wpdb'] = $a;
IARF_Activity_Thread_Fence::register_hooks();
$assert( isset( $GLOBALS['fence_hooks']['bp_activity_before_save'] ), 'Save guard hook was not registered' );
$invalid_root_reply = $new( 0, 0 ); IARF_Activity_Thread_Fence::guard_save( $invalid_root_reply );
$assert( $invalid_root_reply->component === '' && $invalid_root_reply->errors->get_error_code() === 'activity_thread_changed' && $shared->locks === array(), 'Invalid root no longer retained the save guard conflict behavior' );
$reply = $new( 1, 1 ); IARF_Activity_Thread_Fence::guard_save( $reply );
$assert( $reply->component === 'activity' && $reply->hide_sitewide === 1 && $reply->errors->get_error_code() === '', 'Fresh reply root/privacy were rejected' );
$called = false; $busy = $fence_a->run( array( 1 ), static function () use ( &$called ): void { $called = true; }, true );
$assert( is_wp_error( $busy ) && $busy->get_error_code() === 'activity_thread_busy' && !$called && isset( $shared->locks[$lock( 1 )] ), 'Request lease did not persist through post-save and reject own move' );
$busy = $fence_b->run( array( 1 ), static fn(): string => 'wrong' );
$assert( is_wp_error( $busy ) && $busy->get_error_code() === 'activity_thread_busy', 'Request lease did not exclude second connection' );
$shared->locks['unrelated-ambient-lock'] = 101;
IARF_Activity_Thread_Fence::release_request();
$assert( $shared->locks === array( 'unrelated-ambient-lock' => 101 ), 'Request cleanup touched an unrelated lock or left its module lock' );
unset( $shared->locks['unrelated-ambient-lock'] );
$assert( $fence_b->run( array( 1 ), static fn(): string => 'released' ) === 'released', 'Request cleanup did not reopen the root' );

$reply = $new( 1, 2 ); IARF_Activity_Thread_Fence::guard_save( $reply );
$assert( $reply->component === 'activity' && $reply->hide_sitewide === 1, 'Same-root nested parent was rejected' );
IARF_Activity_Thread_Fence::release_request();
$reply = $new( 1, 999 ); IARF_Activity_Thread_Fence::guard_save( $reply );
$assert( $reply->component === '' && $reply->errors->get_error_code() === 'activity_thread_changed' && $reply->error_type === 'wp_error', 'Missing parent did not retain WP_Error convention' );
IARF_Activity_Thread_Fence::release_request();
$reply = $new( 1, 3, false ); IARF_Activity_Thread_Fence::guard_save( $reply );
$assert( $reply->component === '' && $reply->error_type === 'bool', 'Cross-root parent did not retain bool convention' );
IARF_Activity_Thread_Fence::release_request();

// A new reply from a read-only course reader is vetoed at the fence, the
// single choke point every BuddyPress comment save passes through.
$analyst_reply = $new( 1, 1 ); $analyst_reply->user_id = 8; $GLOBALS['fence_participate_calls'] = array();
IARF_Activity_Thread_Fence::guard_save( $analyst_reply );
$analyst_data = $analyst_reply->errors->get_error_data();
$assert( $analyst_reply->component === '' && $analyst_reply->errors->get_error_code() === 'discussion_read_only' && is_array( $analyst_data ) && ( $analyst_data['status'] ?? null ) === 403, 'Read-only course reader reply was not vetoed by the fence' );
$assert( $GLOBALS['fence_participate_calls'] === array( array( 1, 8 ) ), 'Fence did not resolve the new reply root and author for the participation rule' );
IARF_Activity_Thread_Fence::release_request();
$participant_reply = $new( 1, 1 ); $participant_reply->user_id = 7; $GLOBALS['fence_participate_calls'] = array();
IARF_Activity_Thread_Fence::guard_save( $participant_reply );
$assert( $participant_reply->component === 'activity' && $participant_reply->hide_sitewide === 1 && $participant_reply->errors->get_error_code() === '' && $GLOBALS['fence_participate_calls'] === array( array( 1, 7 ) ), 'Course participant reply was vetoed by the fence' );
IARF_Activity_Thread_Fence::release_request();
$ordinary_reply = $new( 4, 4 ); $ordinary_reply->user_id = 8; $GLOBALS['fence_participate_calls'] = array();
IARF_Activity_Thread_Fence::guard_save( $ordinary_reply );
$assert( $ordinary_reply->component === 'activity' && $ordinary_reply->errors->get_error_code() === '' && $GLOBALS['fence_participate_calls'] === array( array( 4, 8 ) ), 'Non-course root reply was vetoed by the fence' );
IARF_Activity_Thread_Fence::release_request();
$existing_comment = (object) array_merge( $shared->rows[2], array( 'secondary_item_id' => 4, 'errors' => new WP_Error(), 'error_type' => 'wp_error' ) );
IARF_Activity_Thread_Fence::guard_save( $existing_comment );
$assert( $existing_comment->component === '' && $existing_comment->errors->get_error_code() === 'activity_thread_changed', 'Stale existing comment assignment was accepted' );
IARF_Activity_Thread_Fence::release_request();
$existing_root = (object) array_merge( $shared->rows[1], array( 'item_id' => 9, 'errors' => new WP_Error(), 'error_type' => 'wp_error' ) );
IARF_Activity_Thread_Fence::guard_save( $existing_root );
$assert( $existing_root->component === '' && $existing_root->errors->get_error_code() === 'activity_thread_changed', 'Stale existing root assignment was accepted' );
IARF_Activity_Thread_Fence::release_request();

$shared->locks[$lock( 4 )] = 202; $called = false;
$busy = $fence_a->run( array( 1, 4 ), static function () use ( &$called ): void { $called = true; } );
$assert( is_wp_error( $busy ) && !$called && !isset( $shared->locks[$lock( 1 )] ) && $shared->locks[$lock( 4 )] === 202, 'Partial acquisition did not release only its own root' );
unset( $shared->locks[$lock( 4 )] );
$shared->locks[$lock( 4 )] = 202; $a->lost_release_ack = 1; $called = false;
$failed = $fence_a->run( array( 1, 4 ), static function () use ( &$called ): void { $called = true; } );
$data = is_wp_error( $failed ) ? $failed->get_error_data() : array();
$assert( is_wp_error( $failed ) && !$called && is_array( $data ) && ( $data['status'] ?? null ) === 503 && ( $data['retryable'] ?? null ) === false && ( $data['reconciliation_required'] ?? null ) === true && !isset( $shared->locks[$lock( 1 )] ), 'Partial acquisition cleanup failure lacked reconciliation result' );
unset( $shared->locks[$lock( 4 )] );
$a->lost_get_ack = 1; $called = false;
$failed = $fence_a->run( array( 1 ), static function () use ( &$called ): void { $called = true; } );
$assert( is_wp_error( $failed ) && !$called && !isset( $shared->locks[$lock( 1 )] ), 'Lost GET acknowledgment leaked a lock or called back' );
$a->owner_probe_failures = 2; $called = false;
$failed = $fence_a->run( array( 1 ), static function () use ( &$called ): void { $called = true; } );
$assert( is_wp_error( $failed ) && !$called && isset( $shared->locks[$lock( 1 )] ), 'Failed owner probe lost the reachable cleanup entry' );
IARF_Activity_Thread_Fence::release_request();
$assert( !isset( $shared->locks[$lock( 1 )] ), 'Reachable failed owner probe could not be cleaned' );
$a->lost_release_ack = 1;
$failed = $fence_a->run( array( 1 ), static fn(): string => 'callback ran' );
$data = is_wp_error( $failed ) ? $failed->get_error_data() : array();
$assert( is_wp_error( $failed ) && $failed->get_error_code() === 'activity_thread_release_failed' && $data['status'] === 503 && $data['retryable'] === false && $data['reconciliation_required'] === true, 'Lost RELEASE acknowledgment lacked finite reconciliation result' );
$assert( $shared->locks === array(), 'Lost RELEASE acknowledgment left an owned lock' );
$assert( count( array_filter( $shared->events, static fn( $e ) => in_array( $e[0], array( 'START', 'COMMIT', 'ROLLBACK' ), true ) ) ) === 0, 'Fence issued transaction controls' );
echo json_encode( array( 'status' => 'passed', 'checks' => $checks, 'scope' => 'real Fence with strict two-connection named-lock fake; no MariaDB/BuddyPress runtime claim' ), JSON_THROW_ON_ERROR ) . "\n";
