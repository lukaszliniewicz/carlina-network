<?php
/**
 * Group admins and moderators see who has guest access to a discussion, since when, and can remove a
 * guest, which also stops that guest being notified about the discussion. Members see the thread but
 * not the guest list. Runs the real topic-access functions, the real endpoint handlers and the real
 * route permission over an SQLite copy of the grant and activity tables.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class GuestManagementDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( "CREATE TABLE wp_iarf_topic_access (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, topic_title TEXT NOT NULL, user_id INTEGER NOT NULL, granted_by INTEGER NOT NULL DEFAULT 0, source_activity_id INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'active', created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE (group_id, topic_title, user_id))" );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL, type TEXT NOT NULL, item_id INTEGER NOT NULL, content TEXT NOT NULL)' );
		$this->pdo->exec( 'CREATE TABLE wp_bp_groups_members (group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_banned INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (group_id, user_id))' );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
	}

	public function prepare( string $sql, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[dsi]/', function ( array $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( '%d' === $match[0] ) return (string) (int) $value;
			if ( '%i' === $match[0] ) return '`' . str_replace( '`', '', (string) $value ) . '`';
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $sql );
	}

	/** Translates the MySQL-only parts of the statements the guest code runs. */
	private function sqlite( string $sql ): string {
		$sql = str_replace( ' FOR UPDATE', '', $sql );
		$sql = str_replace( 'ON DUPLICATE KEY UPDATE', 'ON CONFLICT (group_id, topic_title, user_id) DO UPDATE SET', $sql );
		return (string) preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $sql );
	}

	public function get_var( string $sql ) {
		$value = $this->pdo->query( $this->sqlite( $sql ) )->fetchColumn();
		return false === $value ? null : $value;
	}

	public function get_col( string $sql ): array {
		return $this->pdo->query( $this->sqlite( $sql ) )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_results( string $sql ): array {
		return $this->pdo->query( $this->sqlite( $sql ) )->fetchAll( PDO::FETCH_OBJ );
	}

	public function query( string $sql ) {
		try {
			return $this->pdo->exec( $this->sqlite( $sql ) );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
	}

	public function update( string $table, array $data, array $where ) {
		$set = implode( ', ', array_map( static fn( $column ) => "`{$column}` = ?", array_keys( $data ) ) );
		$cond = implode( ' AND ', array_map( static fn( $column ) => "`{$column}` = ?", array_keys( $where ) ) );
		$statement = $this->pdo->prepare( "UPDATE `{$table}` SET {$set} WHERE {$cond}" );
		$statement->execute( [ ...array_values( $data ), ...array_values( $where ) ] );
		return $statement->rowCount();
	}
}

$GLOBALS['wpdb'] = new GuestManagementDB();

final class WP_Error {
	public function __construct( private string $code, private string $message, private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
}

final class TopicRequest implements ArrayAccess {
	public function __construct( private array $params ) {}
	public function get_param( string $name ) { return $this->params[ $name ] ?? null; }
	public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
	public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
	public function offsetSet( mixed $offset, mixed $value ): void {}
	public function offsetUnset( mixed $offset ): void {}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id(): int { return (int) $GLOBALS['current_user']; }
function is_user_logged_in(): bool { return (int) $GLOBALS['current_user'] > 0; }
function current_user_can( $capability ): bool { return false; }
function user_can( $user_id, $capability ): bool { return 'manage_options' === $capability && in_array( (int) $user_id, $GLOBALS['site_admins'], true ); }
function groups_get_group( $args ) { return $GLOBALS['groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return 'admin' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_mod( $user_id, $group_id ): bool { return 'mod' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_member( $user_id, $group_id ): bool { return in_array( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '', [ 'member', 'mod', 'admin' ], true ); }
function groups_get_groupmeta( $group_id, $key, $single = true ) { return ''; }
function bp_core_get_user_displayname( $user_id ) { return 'User ' . (int) $user_id; }
function bp_activity_get_user_mentionname( $user_id ) { return 'mention-' . (int) $user_id; }
function current_time( $type ) { return sprintf( '2026-12-25 10:%02d:00', ++$GLOBALS['clock'] ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function do_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }

function maybe_unserialize( $value ) {
	$data = @unserialize( (string) $value );
	return ( false === $data && 'b:0;' !== $value ) ? $value : $data;
}

function bp_activity_get_meta( $activity_id, $key = '', $single = false ) {
	$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ? ORDER BY id' );
	$statement->execute( [ (int) $activity_id, (string) $key ] );
	$values = array_map( 'maybe_unserialize', $statement->fetchAll( PDO::FETCH_COLUMN ) );
	if ( ! $values ) return $single ? '' : [];
	return $single ? $values[0] : $values;
}

function bp_activity_update_meta( $activity_id, $key, $value ) {
	$pdo = $GLOBALS['wpdb']->pdo;
	$pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	$stored = ( is_array( $value ) || is_object( $value ) ) ? serialize( $value ) : (string) $value;
	$pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' )->execute( [ (int) $activity_id, (string) $key, $stored ] );
	return true;
}

function bp_activity_get( $args ) { return [ 'activities' => [ (object) [ 'id' => 11 ] ] ]; }

function buddypress() {
	return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/traits/trait-activity-topic-endpoints.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-activity-controller.php';

/** The handler's trait; the root lookup and the thread formatting have their own tests. */
final class TopicEndpointsService {
	use IARF_Activity_Topic_Endpoints_Trait;
	private function get_group_topic_root_id( $group_id, $topic_title, $requested_root_id = 0 ) { return 11; }
	private function format_activity_tree_for_response( $activity ) { return []; }
}

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Topic guest management test failed: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['groups'] = [ 7 => (object) [ 'id' => 7, 'slug' => 'board', 'name' => 'Board', 'status' => 'private' ] ];
$GLOBALS['roles'] = [ 7 => [ 5 => 'admin', 6 => 'member', 8 => 'mod' ] ];
$GLOBALS['site_admins'] = [];
$GLOBALS['current_user'] = 5;
$GLOBALS['clock'] = 0;

$pdo = $GLOBALS['wpdb']->pdo;
$pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, item_id, content) VALUES (?, ?, ?, ?, ?, ?)' )
	->execute( [ 11, 5, 'groups', 'activity_update', 7, '<p>Budget</p>' ] );
bp_activity_update_meta( 11, 'iarf_topic_title', 'Budget' );
bp_activity_update_meta( 11, 'iarf_activity_subscribers', [ 42, 43, 6 ] );

check( true === iarf_topic_access_grant( 7, 'Budget', 42, 5, 11 ), 'Setup: the first guest was not granted' );
check( true === iarf_topic_access_grant( 7, 'Budget', 43, 5, 11 ), 'Setup: the second guest was not granted' );
check( true === iarf_topic_access_grant( 7, 'Budget', 44, 5, 0 ), 'Setup: the removed guest was not granted' );
check( true === iarf_topic_access_revoke( 7, 'Budget', 44 ), 'Setup: the earlier removal did not revoke' );
check( true === iarf_topic_access_grant( 7, 'Other', 45, 5, 0 ), 'Setup: the guest of another topic was not granted' );
// A banned guest keeps the grant row, as after a ban until its removal runs. The row alone must not count.
check( true === iarf_topic_access_grant( 7, 'Budget', 46, 5, 11 ), 'Setup: the banned guest was not granted' );
$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_banned) VALUES (?, ?, 1)' )->execute( [ 7, 46 ] );

// 1. The guest list holds only the active guests of this topic, oldest grant first, with when each got access.
$guests = iarf_topic_access_guest_list( 7, 'Budget' );
check( [ 42, 43 ] === array_column( $guests, 'user_id' ), 'The guest list is not the active guests of this topic, oldest first' );
check( 'User 42' === $guests[0]['display_name'] && '' !== $guests[0]['since'], 'A guest in the list has no name or no grant time' );
check( 'mention-42' === $guests[0]['mention_name'], 'A guest in the list does not carry the name a mention uses' );
check( $guests[0]['since'] < $guests[1]['since'], 'The guest list does not show when each guest got access' );
check( ! in_array( 46, array_map( 'intval', iarf_get_topic_guest_user_ids( 7, 'Budget' ) ), true ), 'A banned guest still counts as a guest for notifications' );

// 2. Managers get the list in the thread; members get the thread without it.
$service = new TopicEndpointsService();
$GLOBALS['current_user'] = 5;
$thread = $service->get_shared_group_topic_thread( new TopicRequest( [ 'id' => 7, 'topic' => 'Budget' ] ) );
check( ! is_wp_error( $thread ), 'The group admin could not open the thread' );
check( [ 42, 43 ] === array_column( $thread['guests'], 'user_id' ), 'The group admin does not see the guests in the thread' );

$GLOBALS['current_user'] = 6;
$thread = $service->get_shared_group_topic_thread( new TopicRequest( [ 'id' => 7, 'topic' => 'Budget' ] ) );
check( ! is_wp_error( $thread ), 'A member could not open the thread' );
check( [] === $thread['guests'], 'A member sees the guest list' );

// The answer says whether this viewer may give guest access: managers only, and never in a public group.
check( false === $thread['can_manage_guests'], 'A member was told that guests can be managed' );
$GLOBALS['current_user'] = 5;
$admin_thread = $service->get_shared_group_topic_thread( new TopicRequest( [ 'id' => 7, 'topic' => 'Budget' ] ) );
check( true === $admin_thread['can_manage_guests'], 'A group admin was not told that guests can be managed in a private group' );
$GLOBALS['groups'][8] = (object) [ 'id' => 8, 'slug' => 'open', 'name' => 'Open', 'status' => 'public' ];
$GLOBALS['roles'][8] = [ 5 => 'admin' ];
$public_thread = $service->get_shared_group_topic_thread( new TopicRequest( [ 'id' => 8, 'topic' => 'Budget' ] ) );
check( ! is_wp_error( $public_thread ) && false === $public_thread['can_manage_guests'], 'A group admin was told that guests can be given in a public group' );
$GLOBALS['current_user'] = 5;

// 3. The route permission: group admins and moderators may manage guests, members and visitors may not.
$controller = ( new ReflectionClass( 'IARF_Activity_Controller' ) )->newInstanceWithoutConstructor();
$route_request = new TopicRequest( [ 'id' => 7 ] );
$GLOBALS['current_user'] = 5;
check( true === $controller->check_topic_guest_manager( $route_request ), 'A group admin may not manage guests' );
$GLOBALS['current_user'] = 8;
check( true === $controller->check_topic_guest_manager( $route_request ), 'A group moderator may not manage guests' );
$GLOBALS['current_user'] = 6;
check( false === $controller->check_topic_guest_manager( $route_request ), 'A plain member may manage guests' );
$GLOBALS['current_user'] = 0;
check( false === $controller->check_topic_guest_manager( $route_request ), 'A visitor may manage guests' );
$GLOBALS['current_user'] = 5;

// 4. Removing a guest revokes the access and stops notifications about the discussion, and changes nothing else.
$removed = $service->revoke_topic_guest( new TopicRequest( [ 'id' => 7, 'topic' => 'Budget', 'user_id' => 42 ] ) );
check( ! is_wp_error( $removed ) && true === $removed['revoked'] && 42 === $removed['user_id'], 'Removing a guest did not report success' );
check( 'none' === iarf_get_group_topic_access_mode( 42, 7, 'Budget' ) && false === iarf_can_view_group_topic( 42, 7, 'Budget' ), 'A removed guest can still view the discussion' );
check( [ 43 ] === array_column( iarf_topic_access_guest_list( 7, 'Budget' ), 'user_id' ), 'The removed guest is still in the guest list' );
check( [ 43, 6 ] === array_values( bp_activity_get_meta( 11, 'iarf_activity_subscribers', true ) ), 'The removed guest still follows the discussion, or another follower was dropped' );
check( 1 === (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = %d AND topic_title = %s AND user_id = %d AND status = %s', 7, 'Other', 45, 'active' ) ), 'Removing a guest changed a guest of another topic' );

// 5. Refusals: a person who is not a guest, and a request without a topic or guest.
$not_guest = $service->revoke_topic_guest( new TopicRequest( [ 'id' => 7, 'topic' => 'Budget', 'user_id' => 99 ] ) );
check( is_wp_error( $not_guest ) && 'guest_not_found' === $not_guest->get_error_code() && 404 === ( $not_guest->get_error_data()['status'] ?? 0 ), 'A person with no guest access was not refused as not found' );
$no_topic = $service->revoke_topic_guest( new TopicRequest( [ 'id' => 7, 'topic' => '', 'user_id' => 43 ] ) );
check( is_wp_error( $no_topic ) && 'invalid_guest_request' === $no_topic->get_error_code(), 'A removal without a topic was not refused' );
check( 1 === count( iarf_topic_access_guest_list( 7, 'Budget' ) ), 'A refused removal changed the guest list' );

echo "Topic guest management test passed ({$checks} assertions).\n";
