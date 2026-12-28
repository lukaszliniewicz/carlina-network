<?php
/**
 * Shared-thread reads through the real handler and the real topic-access functions. A meeting
 * opens the thread of its own root post, under that post's title, and no other title.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class WP_Error {
	public function __construct( private string $code, private string $message, private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function add_action( ...$args ) {}
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function get_current_user_id(): int { return $GLOBALS['shared_thread_user']; }
function user_can( $user, $capability ): bool { return false; }
function groups_get_group( $args ) { return (object) [ 'id' => 3, 'slug' => 'circle', 'name' => 'Circle', 'status' => 'private' ]; }
function groups_is_user_admin( $user, $group ): bool { return false; }
function groups_is_user_mod( $user, $group ): bool { return false; }
function groups_is_user_member( $user, $group ): bool { return false; }
function bp_activity_get_meta( $id, $key, $single = false ) { return $GLOBALS['shared_thread_meta'][ (int) $id ][ $key ] ?? ''; }
function iarf_meetings_user_is_participant( $user, $meeting, $group ): bool { return in_array( [ (int) $user, (int) $meeting, (int) $group ], $GLOBALS['shared_thread_participants'], true ); }

/** Answers the one grant lookup of iarf_get_group_topic_access_mode() from a list of grants. */
final class SharedThreadDB {
	public string $prefix = 'wp_';
	public function prepare( string $sql, ...$args ): string { return json_encode( [ $sql, $args ] ); }
	public function get_var( string $prepared ) {
		[ , $args ] = json_decode( $prepared, true );
		return in_array( [ (int) $args[0], (string) $args[1], (int) $args[2] ], $GLOBALS['shared_thread_grants'], true ) ? 1 : null;
	}
}
$GLOBALS['wpdb'] = new SharedThreadDB();

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';

/** The handler's trait, with the root lookup recorded instead of run (that lookup has its own tests). */
final class SharedThreadService {
	use IARF_Activity_Topic_Endpoints_Trait;
	public array $root_lookups = [];
	private function get_group_topic_root_id( $group_id, $topic_title, $requested_root_id = 0 ) {
		$this->root_lookups[] = [ $topic_title, (int) $requested_root_id ];
		return 0;
	}
	private function format_activity_tree_for_response( $activity ) { return []; }
}

final class SharedThreadRequest implements ArrayAccess {
	public function __construct( private array $params ) {}
	public function get_param( string $name ) { return $this->params[ $name ] ?? null; }
	public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void {}
	public function offsetUnset( mixed $offset ): void {}
}

/** Runs the real handler once and returns its refusal code (or 'ok'), status and root lookups. */
function shared_thread_run( array $params, int $user, array $participants, array $grants ): array {
	$GLOBALS['shared_thread_user'] = $user;
	$GLOBALS['shared_thread_participants'] = $participants;
	$GLOBALS['shared_thread_grants'] = $grants;
	$GLOBALS['shared_thread_meta'] = [ 9 => [ 'iarf_topic_title' => 'Plan', 'iarf_meeting_id' => 4 ] ];
	$service = new SharedThreadService();
	$result = $service->get_shared_group_topic_thread( new SharedThreadRequest( [ 'id' => 3 ] + $params ) );
	if ( is_wp_error( $result ) ) {
		return [ $result->get_error_code(), $result->get_error_data()['status'] ?? null, $service->root_lookups ];
	}
	return [ 'ok', null, $service->root_lookups ];
}

$checks = 0;
$assert = static function ( bool $ok, string $label ) use ( &$checks ): void {
	$checks++;
	if ( ! $ok ) throw new RuntimeException( $label );
};
$participant = [ [ 7, 4, 3 ] ];

// A meeting participant asks for another title with the meeting's root post: refused, and no thread is looked up.
[ $code, $status, $lookups ] = shared_thread_run( [ 'root_id' => 9, 'topic' => 'Other' ], 7, $participant, [] );
$assert( 'rest_forbidden' === $code && 403 === $status && [] === $lookups, 'A meeting opened a different topic of the group (' . $code . ')' );

// The same participant, with the root post's own title: the thread is read from that root.
[ $code, $status, $lookups ] = shared_thread_run( [ 'root_id' => 9, 'topic' => 'Plan' ], 7, $participant, [] );
$assert( 'topic_not_found' === $code && [ [ 'Plan', 9 ] ] === $lookups, 'The meeting thread was refused for its own title (' . $code . ')' );

// Without a topic, the title comes from the root post.
[ $code, $status, $lookups ] = shared_thread_run( [ 'root_id' => 9 ], 7, $participant, [] );
$assert( 'topic_not_found' === $code && [ [ 'Plan', 9 ] ] === $lookups, 'The title was not taken from the root post (' . $code . ')' );

// A user who is not invited to the meeting gets nothing with the root post.
[ $code, $status, $lookups ] = shared_thread_run( [ 'root_id' => 9, 'topic' => 'Plan' ], 8, $participant, [] );
$assert( 'rest_forbidden' === $code && [] === $lookups, 'A non-participant read a meeting thread (' . $code . ')' );

// A guest with a grant for another title keeps reading that title, and only that one.
[ $code, $status, $lookups ] = shared_thread_run( [ 'root_id' => 9, 'topic' => 'Other' ], 7, $participant, [ [ 3, 'Other', 7 ] ] );
$assert( 'topic_not_found' === $code && [ [ 'Other', 9 ] ] === $lookups, 'A grant for another topic was lost' );

echo json_encode( [ 'fixture' => 'activity_shared_thread_access', 'assertions' => $checks ] ) . "\n";
