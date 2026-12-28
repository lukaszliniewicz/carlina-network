<?php
/**
 * A guest of a private group discussion, and someone invited to its meeting, take part in that discussion
 * and nothing else in the group, and a ban takes that away even while the grant or the invitation stays.
 * Someone invited to a meeting of a public group may still edit and delete their own reply there. Runs the real
 * REST policy enforcer, repository and kernel, with the real topic-access grants and the real discussion facts
 * read from the root post, over an SQLite copy of the tables.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class DiscussionDB {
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

	/** Translates the MySQL-only parts of the statements the grant code runs. */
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

$GLOBALS['wpdb'] = new DiscussionDB();

final class WP_Error {
	public function __construct( private string $code, private string $message, private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): array { return $this->data; }
}

final class EnforcerRequest {
	public function __construct( private string $method, private string $route, private array $params = [] ) {}
	public function get_method(): string { return $this->method; }
	public function get_route(): string { return $this->route; }
	public function get_param( $name ) { return $this->params[ (string) $name ] ?? null; }
	public function get_json_params(): array { return $this->params; }
	public function get_body_params(): array { return $this->params; }
	public function get_params(): array { return $this->params; }
	public function get_header( $name ): string { return ''; }
}

final class BP_Activity_Activity {
	public int $id = 0;
	public int $user_id = 0;
	public string $component = '';
	public string $type = '';
	public int $item_id = 0;
	public string $content = '';
	public int $is_spam = 0;

	public function __construct( int $id = 0 ) {
		$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT id, user_id, component, type, item_id, content FROM wp_bp_activity WHERE id = ?' );
		$statement->execute( [ $id ] );
		$row = $statement->fetch( PDO::FETCH_ASSOC );
		if ( ! $row ) return;
		$this->id = (int) $row['id'];
		$this->user_id = (int) $row['user_id'];
		$this->component = (string) $row['component'];
		$this->type = (string) $row['type'];
		$this->item_id = (int) $row['item_id'];
		$this->content = (string) $row['content'];
	}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id(): int { return (int) $GLOBALS['viewer']; }
function current_user_can( $capability ): bool { return false; }
function user_can( $user_id, $capability ): bool { return false; }
function add_filter( ...$args ) { return true; }
function remove_filter( ...$args ) { return true; }
function add_action( ...$args ) { return true; }
function iarf_security_audit_event( $event, $context = [] ): void {}
function iarf_rate_limit_identity( $bucket, $identity, $limit, $window_seconds ) { return false; }
function bp_core_get_user_displayname( $user_id ) { return 'User ' . (int) $user_id; }
function current_time( $type ) { return sprintf( '2026-12-25 10:%02d:00', ++$GLOBALS['clock'] ); }
function groups_get_group( $args ) { return $GLOBALS['groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function groups_is_user_member( $user_id, $group_id ): bool { return in_array( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '', [ 'member', 'admin' ], true ); }
function groups_is_user_admin( $user_id, $group_id ): bool { return 'admin' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }
function groups_check_user_has_invite( $user_id, $group_id ): bool { return false; }
function groups_get_groupmeta( $group_id, $key, $single = true ) { return ''; }
function buddypress() {
	return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}
function iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id ): bool {
	return in_array( [ (int) $user_id, (int) $meeting_id, (int) $group_id ], $GLOBALS['meeting_participants'], true );
}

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

$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/class-course-tags.php';
require $root . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
foreach ( [
	'class-policy-action.php',
	'class-access-context.php',
	'class-resource-reference.php',
	'class-policy-decision.php',
	'class-policy-kernel.php',
	'class-route-policy-inventory.php',
	'class-service-authentication-context.php',
	'class-policy-repository.php',
	'class-projection-registry.php',
	'class-rest-policy-enforcer.php',
] as $file ) {
	require $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Activity discussion guest enforcer test failed: {$message} (last refusal: " . ( $GLOBALS['last_denial'] ?? 'none' ) . ")\n" );
		exit( 1 );
	}
}

/** Runs the real enforcer's authorization for one request; true when the request is let through. */
function admitted( string $method, string $route, array $params, int $user ): bool {
	$GLOBALS['viewer'] = $user;
	$result = $GLOBALS['enforcer']->authorize( null, new EnforcerRequest( $method, $route, $params ), $route, [] );
	$GLOBALS['last_denial'] = is_wp_error( $result ) ? $result->get_error_code() : 'none';
	return null === $result;
}

/** The kernel's decision for an action the routes do not expose, on the same resolved resource. */
function kernel_allows( string $method, string $route, array $params, int $user, string $action ): bool {
	$GLOBALS['viewer'] = $user;
	$request = new EnforcerRequest( $method, $route, $params );
	[ $actor, $resource ] = $GLOBALS['repository']->resolve( $request, $GLOBALS['inventory']->find( $method, $route ) );
	return $GLOBALS['kernel']->decide( $actor, $resource, $action )->is_allowed();
}

/** Leaves the person's row in the group's member table with the ban set, as BuddyPress does after a ban. */
function set_banned( int $group_id, int $user_id ): void {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_banned) VALUES (?, ?, 1)' )
		->execute( [ $group_id, $user_id ] );
}
function add_activity( int $id, int $user_id, string $type, int $item_id, array $meta = [] ): void {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, item_id, content) VALUES (?, ?, ?, ?, ?, ?)' )
		->execute( [ $id, $user_id, 'groups', $type, $item_id, '<p>text</p>' ] );
	foreach ( $meta as $key => $value ) {
		bp_activity_update_meta( $id, $key, $value );
	}
}

$GLOBALS['groups'] = [
	7 => (object) [ 'id' => 7, 'slug' => 'board', 'name' => 'Board', 'status' => 'private' ],
	8 => (object) [ 'id' => 8, 'slug' => 'open', 'name' => 'Open', 'status' => 'public' ],
];
$GLOBALS['roles'] = [ 7 => [ 5 => 'admin', 6 => 'member' ] ];
$GLOBALS['meeting_participants'] = [ [ 44, 9, 7 ] ];
$GLOBALS['clock'] = 0;
$GLOBALS['viewer'] = 0;

// A root post under "Budget" by the admin, with a guest's reply and a member's reply.
add_activity( 11, 5, 'activity_update', 7, [ 'iarf_topic_title' => 'Budget' ] );
add_activity( 12, 42, 'activity_comment', 11 );
add_activity( 13, 6, 'activity_comment', 11 );
// A post under another title, and a meeting post under "Planning" whose root names meeting 9.
add_activity( 20, 5, 'activity_update', 7, [ 'iarf_topic_title' => 'Other' ] );
add_activity( 30, 5, 'activity_update', 7, [ 'iarf_topic_title' => 'Planning', 'iarf_meeting_id' => 9 ] );

check( true === iarf_topic_access_grant( 7, 'Budget', 42, 5, 11 ), 'Setup: the guest was not granted access' );

$inventory = IARF_Route_Policy_Inventory::from_file( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' );
$GLOBALS['inventory'] = $inventory;
$GLOBALS['repository'] = new IARF_Policy_Repository();
$GLOBALS['kernel'] = new IARF_Policy_Kernel();
$GLOBALS['enforcer'] = new IARF_REST_Policy_Enforcer( $inventory, $GLOBALS['repository'], $GLOBALS['kernel'], new IARF_Projection_Registry() );

$reply = '/iarf/v1/activity';
$edit = static fn( int $id ): string => "/iarf/v1/activity/{$id}";
$context = static fn( int $id ): string => "/iarf/v1/activity/{$id}/context";
$follow = '/iarf/v1/activity/subscribe';
$reply_to = static fn( int $root_id ) => [ 'type' => 'activity_comment', 'primary_item_id' => $root_id, 'secondary_item_id' => $root_id, 'content' => 'Reply' ];

// 1. The guest of "Budget" takes part in that discussion.
check( admitted( 'POST', $reply, $reply_to( 11 ), 42 ), 'The guest of a discussion could not reply in it' );
check( admitted( 'GET', $context(12), [ 'id' => 12 ], 42 ), 'The guest of a discussion could not read it' );
check( admitted( 'POST', $follow, [ 'activity_id' => 11 ], 42 ), 'The guest of a discussion could not follow it' );
check( admitted( 'POST', $edit(12), [ 'id' => 12, 'content' => 'Edited' ], 42 ), 'The guest could not edit their own reply' );
check( kernel_allows( 'GET', $context(12), [ 'id' => 12 ], 42, 'delete' ), 'The guest could not delete their own reply' );
check( kernel_allows( 'GET', '/iarf/v1/activity/11/likes', [ 'id' => 11 ], 42, 'react' ), 'The guest of a discussion could not react in it' );

// 2. The guest takes nothing else: another member's reply, another title, the group itself.
check( ! admitted( 'POST', $edit(13), [ 'id' => 13, 'content' => 'Changed' ], 42 ), 'The guest could edit a reply that is not theirs' );
check( ! admitted( 'POST', $reply, $reply_to( 20 ), 42 ), 'The guest of "Budget" could reply under another title' );
check( ! kernel_allows( 'GET', $context(13), [ 'id' => 13 ], 42, 'delete' ), 'The guest could delete a reply that is not theirs' );
check( ! admitted( 'GET', '/iarf/v1/activity/20/context', [ 'id' => 20 ], 42 ), 'The guest of "Budget" could read another title' );

// 3. Someone invited to the meeting takes part in its discussion, and not in other discussions.
check( admitted( 'POST', $reply, $reply_to( 30 ), 44 ), 'A person invited to the meeting could not reply in its discussion' );
check( admitted( 'GET', $context(30), [ 'id' => 30 ], 44 ), 'A person invited to the meeting could not read its discussion' );
check( ! admitted( 'POST', $reply, $reply_to( 11 ), 44 ), 'A person invited to a meeting could reply in an unrelated discussion' );

// 4. Outsiders and ordinary members keep their rights.
check( ! admitted( 'POST', $reply, $reply_to( 11 ), 43 ), 'An outsider could reply in a private group discussion' );
check( ! admitted( 'POST', $follow, [ 'activity_id' => 11 ], 43 ), 'An outsider could follow a private group discussion' );
check( admitted( 'POST', $reply, $reply_to( 11 ), 6 ), 'A group member could no longer reply in the discussion' );

// 5. A guest whose access is removed a moment ago loses it at the next request, with no cached decision in between.
check( true === iarf_topic_access_revoke( 7, 'Budget', 42 ), 'Setup: the guest was not removed' );
check( ! admitted( 'POST', $reply, $reply_to( 11 ), 42 ), 'A guest removed a moment ago could still reply' );
check( ! admitted( 'GET', $context(12), [ 'id' => 12 ], 42 ), 'A guest removed a moment ago could still read the discussion' );
check( ! admitted( 'POST', $edit(12), [ 'id' => 12, 'content' => 'Again' ], 42 ), 'A guest removed a moment ago could still edit their reply' );
check( admitted( 'POST', $reply, $reply_to( 11 ), 6 ), 'Removing a guest changed what a group member may do' );

// 6. Someone invited to a meeting of a public group, who is no member, edits and deletes their own reply there, and nothing else.
$GLOBALS['meeting_participants'][] = [ 45, 10, 8 ];
add_activity( 50, 5, 'activity_update', 8, [ 'iarf_meeting_id' => 10 ] );
add_activity( 51, 45, 'activity_comment', 50 );
add_activity( 52, 6, 'activity_comment', 50 );
check( admitted( 'POST', $edit(51), [ 'id' => 51, 'content' => 'Edited' ], 45 ), 'An invitee who is no member of a public group could not edit their own reply' );
check( kernel_allows( 'GET', $context(51), [ 'id' => 51 ], 45, 'delete' ), 'An invitee who is no member of a public group could not delete their own reply' );
check( ! admitted( 'POST', $edit(52), [ 'id' => 52, 'content' => 'Changed' ], 45 ), 'An invitee who is no member of a public group could edit a reply that is not theirs' );
check( ! kernel_allows( 'GET', $context(52), [ 'id' => 52 ], 45, 'delete' ), 'An invitee who is no member of a public group could delete a reply that is not theirs' );

// 7. A ban leaves the grant or the invitation row in place. The banned person takes nothing from it, and an unbanned guest with the same grant keeps the access.
check( true === iarf_topic_access_grant( 7, 'Budget', 46, 5, 11 ), 'Setup: the banned guest was not granted access' );
check( true === iarf_topic_access_grant( 7, 'Budget', 48, 5, 11 ), 'Setup: the unbanned guest was not granted access' );
set_banned( 7, 46 );
$GLOBALS['meeting_participants'][] = [ 47, 9, 7 ];
set_banned( 7, 47 );
check( ! admitted( 'POST', $reply, $reply_to( 11 ), 46 ), 'A banned guest could still reply in the discussion' );
check( ! admitted( 'GET', $context(12), [ 'id' => 12 ], 46 ), 'A banned guest could still read the discussion' );
check( ! kernel_allows( 'GET', '/iarf/v1/activity/11/likes', [ 'id' => 11 ], 46, 'react' ), 'A banned guest could still react in the discussion' );
check( admitted( 'POST', $reply, $reply_to( 11 ), 48 ), 'An unbanned guest with the same grant could not reply, so the ban is not the only cause' );
check( ! admitted( 'POST', $reply, $reply_to( 30 ), 47 ), 'A banned person invited to the meeting could still reply in its discussion' );
check( ! admitted( 'GET', $context(30), [ 'id' => 30 ], 47 ), 'A banned person invited to the meeting could still read its discussion' );

echo "Activity discussion guest enforcer test passed ({$checks} assertions).\n";
