<?php
/**
 * A mention of a person outside a private group gives them access to the discussion only when the
 * author answered yes to the guest question on that post. Runs the real mention handler and the real
 * grant over an SQLite copy of the grant and activity tables; group roles and notifications are stand-ins.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );

final class GuestMentionDB {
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

$GLOBALS['wpdb'] = new GuestMentionDB();

final class BP_Activity_Activity {
	public int $id = 0;
	public int $user_id = 0;
	public string $component = '';
	public string $type = '';
	public int $item_id = 0;
	public string $content = '';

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

function bp_activity_delete_meta( $activity_id, $key ) {
	$GLOBALS['wpdb']->pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	return true;
}

function bp_activity_update_meta( $activity_id, $key, $value ) {
	$pdo = $GLOBALS['wpdb']->pdo;
	$pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	$stored = ( is_array( $value ) || is_object( $value ) ) ? serialize( $value ) : (string) $value;
	$pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' )->execute( [ (int) $activity_id, (string) $key, $stored ] );
	return true;
}

function bp_activity_find_mentions( $content ) {
	preg_match_all( '/data-user="(\d+)"/', (string) $content, $matches );
	return array_fill_keys( array_map( 'intval', $matches[1] ), true );
}

function buddypress() {
	return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}

function groups_get_group( $args ) { return $GLOBALS['groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return 'admin' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_mod( $user_id, $group_id ): bool { return 'mod' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_member( $user_id, $group_id ): bool { return in_array( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '', [ 'member', 'mod', 'admin' ], true ); }
function groups_get_groupmeta( $group_id, $key, $single = true ) { return ''; }
function user_can( $user_id, $capability ): bool { return 'manage_options' === $capability && in_array( (int) $user_id, $GLOBALS['site_admins'], true ); }
function bp_core_get_user_displayname( $user_id ) { return 'User ' . (int) $user_id; }
function current_time( $type ) { return sprintf( '2026-12-25 10:%02d:00', ++$GLOBALS['clock'] ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function do_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }

/** The notification batch is the boundary: the real cohort code stops here, and the test records who was told and why. */
function iarf_notification_defer_until_activity_quiet( $activity_id, $hook, $args ) {
	if ( 'iarf_async_notify_cohort_batch' === $hook ) {
		$GLOBALS['cohorts'][] = [ (string) $args[5], array_values( array_map( 'intval', (array) $args[0] ) ) ];
		return 'deferred';
	}
	return 'ready';
}
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_channel_is_enabled( ...$args ) { return true; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0, ...$rest ) {
	$GLOBALS['scheduled'][] = [ $hook, $args ];
	return true;
}

final class WP_Error {
	public function __construct( private string $code, private string $message, private array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function wp_kses( $content, $allowed = [] ) { return (string) $content; }
function iarf_allowed_activity_tags( $tags = [] ) { return []; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Topic guest mention grant test failed: {$message}\n" );
		exit( 1 );
	}
}

function add_activity( int $id, int $user_id, string $type, int $item_id, string $content, array $meta = [] ): void {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, item_id, content) VALUES (?, ?, ?, ?, ?, ?)' )
		->execute( [ $id, $user_id, 'groups', $type, $item_id, $content ] );
	foreach ( $meta as $key => $value ) {
		bp_activity_update_meta( $id, $key, $value );
	}
}

function active_grant( int $user_id ): int {
	return (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
		"SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = %d AND topic_title = %s AND user_id = %d AND status = 'active'",
		7,
		'Budget',
		$user_id
	) );
}

function granted_at( int $user_id ): string {
	return (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare(
		"SELECT created_at FROM wp_iarf_topic_access WHERE group_id = %d AND topic_title = %s AND user_id = %d",
		7,
		'Budget',
		$user_id
	) );
}

function invited( int $user_id ): bool {
	foreach ( $GLOBALS['cohorts'] as [ $type, $users ] ) {
		if ( 'topic_discussion_invite' === $type && in_array( $user_id, $users, true ) ) return true;
	}
	return false;
}

$GLOBALS['groups'] = [ 7 => (object) [ 'id' => 7, 'name' => 'Board', 'status' => 'private' ] ];
$GLOBALS['roles'] = [ 7 => [ 5 => 'admin', 6 => 'member' ] ];
$GLOBALS['site_admins'] = [];
$GLOBALS['cohorts'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['clock'] = 0;

// 1. The admin posts under a title and mentions an outsider, without answering the guest question.
add_activity( 11, 5, 'activity_update', 7, '<p><a data-user="42">Outsider</a> please read this</p>', [ 'iarf_topic_title' => 'Budget' ] );
iarf_handle_mentions( 11 );
check( 0 === active_grant( 42 ), 'A mention without the answer gave the outsider access to the discussion' );
check( ! invited( 42 ), 'A mention without the answer sent the outsider an invitation' );
check( ! in_array( 'user:42', bp_activity_get_meta( 11, 'iarf_processed_mentions', true ) ?: [], true ), 'A mention without the answer was marked as handled, so a later answer could not grant it' );

// 2. The same mention with the author's yes grants access and invites the outsider.
add_activity( 12, 5, 'activity_update', 7, '<p><a data-user="42">Outsider</a> please read this</p>', [ 'iarf_topic_title' => 'Budget', '_iarf_grant_guest_access' => '1' ] );
iarf_handle_mentions( 12 );
check( 1 === active_grant( 42 ), 'A mention with the answer did not grant the outsider access' );
check( invited( 42 ), 'A mention with the answer did not invite the outsider' );
check( in_array( 42, (array) bp_activity_get_meta( 12, 'iarf_activity_subscribers', true ), true ), 'The outsider was not made a follower of the post that granted access' );

// 3. A member who cannot invite guests gives no access even with the answer.
add_activity( 13, 6, 'activity_update', 7, '<p><a data-user="43">Other</a></p>', [ 'iarf_topic_title' => 'Budget', '_iarf_grant_guest_access' => '1' ] );
iarf_handle_mentions( 13 );
check( 0 === active_grant( 43 ), 'A member who cannot invite guests gave a non-member access' );

// 4. A reply with the answer grants access under the title of the post it answers.
add_activity( 14, 5, 'activity_comment', 12, '<p><a data-user="44">Third</a></p>', [ '_iarf_grant_guest_access' => '1' ] );
iarf_handle_mentions( 14 );
check( 1 === active_grant( 44 ), 'A reply with the answer did not grant access under the title of its root post' );
check( 14 === (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT source_activity_id FROM wp_iarf_topic_access WHERE user_id = %d", 44 ) ), 'The grant does not name the reply that gave it' );

// 5. The first version of a post grants access. An edit without the answer clears the mark, but the grant stays, and
// a later yes for someone who is already a guest keeps the date they got access.
add_activity( 15, 5, 'activity_update', 7, '<p><a data-user="45">Fourth</a> please read this</p>', [ 'iarf_topic_title' => 'Budget', '_iarf_grant_guest_access' => '1' ] );
iarf_handle_mentions( 15 );
check( 1 === active_grant( 45 ), 'The first version of the post did not grant access' );
$granted_at = granted_at( 45 );
iarf_topic_access_remember_guest_answer( 15, false );
iarf_handle_mentions( 15 );
check( '' === bp_activity_get_meta( 15, '_iarf_grant_guest_access', true ), 'An edit without the answer left the mark of a yes' );
check( 1 === active_grant( 45 ), 'An edit without the answer took away the access the first version gave' );
add_activity( 16, 5, 'activity_update', 7, '<p><a data-user="45">Fourth</a> again</p>', [ 'iarf_topic_title' => 'Budget', '_iarf_grant_guest_access' => '1' ] );
iarf_handle_mentions( 16 );
check( 1 === active_grant( 45 ) && $granted_at === granted_at( 45 ), 'A later yes for an existing guest changed the date they got access' );

// 6. The request contract accepts the answer, and only a JSON true counts as yes.
$base = [ 'content' => 'Hello', 'type' => 'activity_update', 'component' => 'groups', 'group_id' => 7 ];
$answered = IARF_Activity_Write_Contract::normalize( $base + [ 'grant_guest_access' => true ] );
check( ! is_wp_error( $answered ) && true === $answered['grant_guest_access'], 'The request contract refused or dropped a yes answer' );
$typed = IARF_Activity_Write_Contract::normalize( $base + [ 'grant_guest_access' => 'false' ] );
check( ! is_wp_error( $typed ) && false === $typed['grant_guest_access'], 'A string "false" was counted as a yes answer' );
$absent = IARF_Activity_Write_Contract::normalize( $base );
check( ! is_wp_error( $absent ) && false === $absent['grant_guest_access'], 'A post without the answer was counted as a yes answer' );

// 7. A reply carries the answer through the request contract too, so a reply can bring someone in as well.
$reply = [ 'content' => 'Hello', 'type' => 'activity_comment', 'component' => 'groups', 'primary_item_id' => 12, 'secondary_item_id' => 12 ];
$reply_answered = IARF_Activity_Write_Contract::normalize( $reply + [ 'grant_guest_access' => true ] );
check( ! is_wp_error( $reply_answered ) && true === $reply_answered['grant_guest_access'], 'The request contract refused or dropped a yes answer on a reply' );
$reply_plain = IARF_Activity_Write_Contract::normalize( $reply );
check( ! is_wp_error( $reply_plain ) && false === $reply_plain['grant_guest_access'], 'A reply without the answer was counted as a yes answer' );

echo "Topic guest mention grant test passed ({$checks} assertions).\n";
