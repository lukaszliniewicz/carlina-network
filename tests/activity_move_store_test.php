<?php
declare(strict_types=1);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! class_exists( 'WP_Error' ) ) {
	final class WP_Error {
		private string $code; private string $message; private $data;
		public function __construct( string $code, string $message, $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_data() { return $this->data; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $x ): bool { return $x instanceof WP_Error; } }
$GLOBALS['move_fixture_user'] = 7;
$GLOBALS['move_fixture_admin'] = true;
$GLOBALS['move_fixture_cache'] = array();
function get_current_user_id(): int { return $GLOBALS['move_fixture_user']; }
function current_user_can( string $cap ): bool { return $GLOBALS['move_fixture_admin'] && $cap === 'manage_options'; }
function groups_is_user_admin( int $user, int $group ): bool { return false; }
function current_time( string $type, bool $gmt = false ) { return $type === 'timestamp' ? 1780000000 : '2026-05-28 18:13:20'; }
function wp_cache_delete( $key, string $group ): bool { if ( ! empty( $GLOBALS['move_fixture_cache_fails'] ) ) throw new RuntimeException( 'Injected cache fault.' ); $GLOBALS['move_fixture_cache'][] = array( $group, $key ); return true; }
function do_action( string $name ): void { $GLOBALS['move_fixture_cache'][] = array( 'action', $name ); }

/** A strict wpdb-shaped adapter: real SQLite executes every business read/write. */
final class MoveDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $calls = array();
	public array $engines = array( 'wp_bp_activity' => 'InnoDB', 'wp_bp_activity_meta' => 'InnoDB', 'wp_iarf_topics_index' => 'InnoDB', 'wp_iarf_topic_access' => 'InnoDB' );
	public bool $autocommit = true;
	public bool $fail_start = false;
	public bool $fail_commit_ack = false;
	public bool $fail_rollback = false;
	public int $fail_write_number = 0;
	public string $fail_read_contains = '';
	public string $omit_row_contains = '';
	public $on_first_lock = null;
	private int $write_number = 0;
	private PDO $pdo;
	private bool $suppressed = false;
	private int $diagnostic = 0;
	private array $locks = array();
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		foreach ( array(
			'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, type TEXT, component TEXT, item_id INTEGER, secondary_item_id INTEGER, date_recorded TEXT, hide_sitewide INTEGER, is_spam INTEGER, user_id INTEGER, mptt_left INTEGER DEFAULT 0, mptt_right INTEGER DEFAULT 0)',
			'CREATE INDEX activity_item ON wp_bp_activity(item_id)',
			'CREATE INDEX activity_component ON wp_bp_activity(component)',
			'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER, meta_key TEXT, meta_value TEXT)',
			'CREATE INDEX meta_activity ON wp_bp_activity_meta(activity_id)',
			'CREATE TABLE wp_iarf_topics_index (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, group_id INTEGER, theme_slug TEXT, author_id INTEGER, post_count INTEGER, last_active TEXT)',
			'CREATE UNIQUE INDEX idx_title ON wp_iarf_topics_index(substr(title,1,191),group_id)',
			'CREATE TABLE wp_iarf_topic_access (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, topic_title TEXT, user_id INTEGER, granted_by INTEGER, source_activity_id INTEGER, status TEXT, created_at TEXT, updated_at TEXT)',
			'CREATE UNIQUE INDEX idx_grant ON wp_iarf_topic_access(group_id,substr(topic_title,1,191),user_id)',
		) as $sql ) $this->pdo->exec( $sql );
	}
	public function suppress_errors( bool $yes ): bool { $prior = $this->suppressed; $this->suppressed = $yes; return $prior; }
	public function prepare( string $format, ...$args ): string {
		$n = 0;
		return preg_replace_callback( '/%[sdi]/', function ( $m ) use ( &$n, $args ) {
			if ( ! array_key_exists( $n, $args ) ) throw new RuntimeException( 'Missing SQL parameter.' );
			$v = $args[$n++];
			return $m[0] === '%d' ? (string) (int) $v : ( $m[0] === '%i' ? '"' . str_replace( '"', '""', (string) $v ) . '"' : $this->pdo->quote( (string) $v ) );
		}, $format );
	}
	private function normalize( string $sql ): string {
		$sql = preg_replace( '/ FROM wp_bp_activity FORCE INDEX \(PRIMARY\)/i', ' FROM wp_bp_activity', $sql );
		$sql = preg_replace( '/ FOR UPDATE$/i', '', $sql );
		$sql = preg_replace( '/LEFT\(([^,]+), 191\)/i', 'substr($1,1,191)', $sql );
		return $sql;
	}
	private function allow_select( string $sql ): bool {
		if ( str_contains( $sql, ';' ) ) return false;
		foreach ( array(
			'/^SELECT DISTINCT a\.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON m\.activity_id = a\.id WHERE a\.component = \'[^\']+\' AND a\.type != \'activity_comment\'(?: AND a\.item_id = \d+)? AND m\.meta_key = \'iarf_topic_title\' AND m\.meta_value IN \(\'[^\']*\'(?:, \'[^\']*\')*\) ORDER BY a\.id$/',
			'/^SELECT \* FROM wp_bp_activity FORCE INDEX \(PRIMARY\) WHERE id IN \([0-9, ]+\) ORDER BY id FOR UPDATE$/',
			'/^SELECT (id,mptt_left,mptt_right|id,type,hide_sitewide,is_spam,user_id,date_recorded) FROM wp_bp_activity WHERE id IN \([0-9, ]+\) ORDER BY id$/',
			'/^SELECT activity_id, id, meta_key, meta_value FROM wp_bp_activity_meta WHERE activity_id IN \([0-9, ]+\) ORDER BY activity_id, id( FOR UPDATE)?$/',
			'/^SELECT \* FROM wp_bp_activity WHERE id = \d+( FOR UPDATE)?$/',
			'/^SELECT a\.\* FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON /',
			'/^SELECT \* FROM wp_bp_activity WHERE component = /',
			'/^SELECT \* FROM wp_bp_activity WHERE item_id = \d+ AND type = /',
			'/^SELECT id FROM wp_bp_activity WHERE type = /',
			'/^SELECT (id, meta_key, meta_value|id, meta_value|id|meta_value) FROM wp_bp_activity_meta WHERE /',
			'/^SELECT \* FROM wp_iarf_topics_index WHERE /',
			'/^SELECT \* FROM wp_iarf_topic_access WHERE /',
		) as $pattern ) if ( preg_match( $pattern, $sql ) ) return true;
		return false;
	}
	private function select( string $sql, string $mode ) {
		$this->calls[] = $sql;
		if ( $this->fail_read_contains !== '' && str_contains( $sql, $this->fail_read_contains ) ) { $this->last_error = 'injected read fault'; return $mode === 'rows' ? false : null; }
		if ( $sql === 'SELECT @@session.autocommit' ) return $mode === 'var' ? ( $this->autocommit ? 1 : 0 ) : null;
		if ( $sql === 'SHOW ERRORS LIMIT 1' ) return array( 'Code' => $this->diagnostic );
		if ( preg_match( '/^SELECT ENGINE FROM information_schema.TABLES .*TABLE_NAME = (.+)$/', $sql, $m ) ) {
			$name = trim( $m[1], "'" ); return $this->engines[$name] ?? null;
		}
		if ( preg_match( '/^SELECT GET_LOCK\((.+),0\)$/', $sql, $m ) ) { $this->locks[$m[1]] = true; if ( $this->on_first_lock ) { $hook = $this->on_first_lock; $this->on_first_lock = null; $hook( $this ); } return 1; }
		if ( preg_match( '/^SELECT RELEASE_LOCK\((.+)\)$/', $sql, $m ) ) { unset( $this->locks[$m[1]] ); return 1; }
		if ( preg_match( '/^SELECT IS_USED_LOCK\((.+)\) AS owner,CONNECTION_ID\(\) AS connection$/', $sql, $m ) ) return array( 'owner' => isset( $this->locks[$m[1]] ) ? 25 : null, 'connection' => 25 );
		if ( ! $this->allow_select( $sql ) ) throw new RuntimeException( 'Unexpected fixture SQL: ' . $sql );
		try {
			$stmt = $this->pdo->query( $this->normalize( $sql ) );
			$rows = $stmt->fetchAll( PDO::FETCH_ASSOC );
			if ( $mode === 'rows' && $this->omit_row_contains !== '' && str_contains( $sql, $this->omit_row_contains ) ) array_pop( $rows );
			return $mode === 'rows' ? $rows : ( $mode === 'row' ? ( $rows[0] ?? null ) : ( $rows[0][array_key_first( $rows[0] )] ?? null ) );
		} catch ( Throwable $e ) { $this->last_error = 'fixture SQL failure'; return $mode === 'rows' ? false : null; }
	}
	public function get_var( string $sql ) { return $this->select( $sql, 'var' ); }
	public function get_row( string $sql, $format = null ) { return $this->select( $sql, 'row' ); }
	public function get_results( string $sql, $format = null ) { return $this->select( $sql, 'rows' ); }
	public function query( string $sql ) {
		$this->calls[] = $sql;
		if ( str_starts_with( $sql, 'SAVEPOINT ' ) ) return 0;
		if ( str_starts_with( $sql, 'RELEASE SAVEPOINT ' ) ) { if ( ! $this->pdo->inTransaction() ) { $this->last_error = 'savepoint absent'; $this->diagnostic = 1305; return false; } return 0; }
		if ( $sql === 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) return 0;
		if ( $sql === 'START TRANSACTION' ) { if ( $this->fail_start ) { $this->last_error = 'start fault'; return false; } $this->pdo->beginTransaction(); return 0; }
		if ( $sql === 'COMMIT AND NO CHAIN NO RELEASE' ) { $this->pdo->commit(); return $this->fail_commit_ack ? false : 0; }
		if ( $sql === 'ROLLBACK AND NO CHAIN NO RELEASE' ) { if ( $this->fail_rollback ) { $this->last_error = 'rollback fault'; return false; } $this->pdo->rollBack(); return 0; }
		if ( str_contains( $sql, ';' ) || ! preg_match( '/^(UPDATE|INSERT INTO|DELETE FROM) (wp_bp_activity|wp_bp_activity_meta|wp_iarf_topics_index|wp_iarf_topic_access)\b/', $sql ) ) throw new RuntimeException( 'Unexpected fixture mutation: ' . $sql );
		$this->write_number++;
		if ( $this->fail_write_number === $this->write_number ) { $this->last_error = 'injected write fault'; return false; }
		try { return $this->pdo->exec( $this->normalize( $sql ) ); }
		catch ( Throwable $e ) { $this->last_error = 'fixture SQL failure'; return false; }
	}
	public function seed( string $sql ): void { $this->pdo->exec( $sql ); }
	public function snapshot(): array {
		$out = array();
		foreach ( array( 'wp_bp_activity', 'wp_bp_activity_meta', 'wp_iarf_topics_index', 'wp_iarf_topic_access' ) as $table ) $out[$table] = $this->pdo->query( "SELECT * FROM $table ORDER BY id" )->fetchAll( PDO::FETCH_ASSOC );
		return $out;
	}
	public function active(): bool { return $this->pdo->inTransaction(); }
	public function writes(): int { return $this->write_number; }
	public function begin_external(): void { $this->pdo->beginTransaction(); }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/activity/class-activity-move-store.php';
$checks = 0;
$assert = static function ( bool $ok, string $label ) use ( &$checks ): void { $checks++; if ( ! $ok ) throw new RuntimeException( $label ); };
$fixture = static function (): MoveDB {
	$db = new MoveDB();
	$db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id,mptt_left,mptt_right) VALUES
	(1,'activity_update','groups',3,0,'2026-01-01 00:00:00',1,0,7,1,6),
	(2,'activity_comment','activity',1,1,'2026-01-02 00:00:00',1,0,8,2,5),
	(3,'activity_comment','activity',1,2,'2026-01-03 00:00:00',1,0,9,3,4),
	(4,'activity_update','groups',3,0,'2026-02-01 00:00:00',0,0,10,1,4),
	(5,'activity_comment','activity',4,4,'2026-02-02 00:00:00',0,0,11,2,3)" );
	$db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (1,'iarf_topic_title','Old'),(4,'iarf_topic_title','Target'),(2,'mpath','1:2:'),(3,'mpath','1:2:3:'),(4,'bp_activity_comment_count','1')" );
	$db->seed( "INSERT INTO wp_iarf_topic_access (group_id,topic_title,user_id,granted_by,source_activity_id,status,created_at,updated_at) VALUES (3,'Old',8,7,1,'active','2026-01-01','2026-01-01')" );
	return $db;
};
$activity_lock_batches = static function ( MoveDB $db ): array {
	$batches = array();
	foreach ( $db->calls as $sql ) {
		if ( preg_match( '/^SELECT \* FROM wp_bp_activity FORCE INDEX \(PRIMARY\) WHERE id IN \(([0-9, ]+)\) ORDER BY id FOR UPDATE$/', $sql, $match ) ) {
			$batches[] = array_map( 'intval', preg_split( '/\s*,\s*/', $match[1] ) );
		}
	}
	return $batches;
};
$db = $fixture(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( is_array( $result ) && $result['descendants_moved'] === 2, 'Root move did not include both descendants' );
$state = $db->snapshot(); $activity = array_column( $state['wp_bp_activity'], null, 'id' );
$assert( (int) $activity[5]['secondary_item_id'] === 4 && (int) $activity[5]['mptt_left'] === 8, 'Existing destination child was not preserved' );
$assert( (int) $activity[1]['item_id'] === 4 && (int) $activity[2]['secondary_item_id'] === 4 && (int) $activity[3]['secondary_item_id'] === 4, 'Subtree was not flattened' );
$assert( (int) $activity[1]['hide_sitewide'] === 0 && (int) $activity[2]['hide_sitewide'] === 0 && $activity[1]['date_recorded'] > $activity[4]['date_recorded'], 'Privacy/date rules were not applied' );
$assert( count( $state['wp_iarf_topic_access'] ) === 0, 'Guests of the moved post reached the existing target topic, or the old topic kept its grant' );
$assert( count( $state['wp_iarf_topics_index'] ) === 1 && (int) $state['wp_iarf_topics_index'][0]['author_id'] === 10 && (int) $state['wp_iarf_topics_index'][0]['post_count'] === 5, 'Canonical target index was not recalculated' );
$assert( count( $GLOBALS['move_fixture_cache'] ) > 0, 'Committed rows were not invalidated' );
$db = $fixture(); $before = $db->snapshot(); $db->fail_write_number = 4; $GLOBALS['move_fixture_cache'] = array();
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_failed' && $result->get_error_data()['rolled_back'] === true, 'Write fault lacked verified rollback' );
$assert( $db->snapshot() === $before && $GLOBALS['move_fixture_cache'] === array(), 'Write fault changed logical state or cache' );
$db = $fixture(); $db->begin_external(); $before = $db->snapshot();
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_busy' && $db->active() && $db->snapshot() === $before, 'Borrowed transaction was changed' );
$db = $fixture(); $db->engines['wp_iarf_topic_access'] = 'MyISAM';
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_storage_unavailable' && ! in_array( 'START TRANSACTION', $db->calls, true ), 'Unsafe schema was admitted' );
$db = $fixture(); $db->engines['wp_iarf_topics_index'] = '';
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_storage_unavailable', 'Missing projection schema was admitted' );
$db = $fixture(); $db->autocommit = false;
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_unavailable' && ! in_array( 'START TRANSACTION', $db->calls, true ), 'Unknown caller state was admitted' );
$db = $fixture(); $db->fail_start = true; $before = $db->snapshot();
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_unavailable' && $db->snapshot() === $before && ! in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->calls, true ), 'Failed START closed or changed caller state' );
$db = $fixture(); $db->fail_commit_ack = true; $GLOBALS['move_fixture_cache'] = array();
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_commit_uncertain' && $result->get_error_data()['reconciliation_required'] === true && !$db->active() && !in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->calls, true ), 'Lost COMMIT acknowledgment was mislabeled or rolled back' );
$db = $fixture(); $GLOBALS['move_fixture_cache_fails'] = true;
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_cache_unavailable' && $result->get_error_data()['committed'] === true && $result->get_error_data()['reconciliation_required'] === true && !$db->active(), 'Postcommit cache fault was claimed rolled back' );
$GLOBALS['move_fixture_cache_fails'] = false;
$db = $fixture(); $db->fail_write_number = 2; $db->fail_rollback = true;
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_rollback_uncertain' && $result->get_error_data()['reconciliation_required'] === true && $db->active(), 'Failed ROLLBACK was claimed complete' );
$db = $fixture(); $after_external_write = null; $db->on_first_lock = static function ( MoveDB $db ) use ( &$after_external_write ): void { $db->seed( "UPDATE wp_bp_activity SET secondary_item_id = 4 WHERE id = 2" ); $after_external_write = $db->snapshot(); };
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 2, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_conflict' && $db->snapshot() === $after_external_write, 'Stale source tuple was accepted after fence' );
$db = $fixture(); $db->fail_read_contains = 'FROM wp_bp_activity WHERE id = 1';
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_unavailable', 'Failed source read was treated as missing' );
$db = $fixture(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 999, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_not_found', 'Missing source was not 404' );
$db = $fixture(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, '', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_topic_required', 'Empty title was accepted' );
$db = $fixture(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Old', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_self', 'Self-root target was accepted' );
$db = $fixture(); $db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id) VALUES (9,'activity_update','groups',9,0,'2026-02-03',0,0,7)" );
$db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (9,'iarf_topic_title','Other Group')" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Other Group', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_target_missing', 'Cross-group target was accepted' );
$db = $fixture(); $db->seed( "UPDATE wp_bp_activity SET component='blogs' WHERE id=1" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_unsupported', 'Unsupported context was accepted' );
$db = $fixture(); $GLOBALS['move_fixture_admin'] = false;
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_forbidden', 'Unauthorized actor was accepted' );
$GLOBALS['move_fixture_admin'] = true;
$db = $fixture(); $db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (2,'mpath','old duplicate'),(2,'iarf_topic_title','Old'),(2,'iarf_topic_title','Old')" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 2, 'Target', 7 );
$assert( is_array( $result ) && $result['descendants_moved'] === 1, 'Comment subtree did not move' );
$state = $db->snapshot(); $comment_meta = array_values( array_filter( $state['wp_bp_activity_meta'], static fn( $r ) => (int) $r['activity_id'] === 2 && $r['meta_key'] === 'iarf_topic_title' ) );
$assert( count( $comment_meta ) === 2 && $comment_meta[0]['meta_value'] === 'Target' && $comment_meta[1]['meta_value'] === 'Target', 'Duplicate scalar metadata was not updated consistently' );
$db = $fixture(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 2, 'Old', 7 );
$state = $db->snapshot(); $activity = array_column( $state['wp_bp_activity'], null, 'id' );
$assert( is_array( $result ) && $result['descendants_moved'] === 1 && (int) $activity[2]['secondary_item_id'] === 1 && (int) $activity[3]['secondary_item_id'] === 1, 'Same-root flatten failed' );
$db = $fixture(); $db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id) VALUES (6,'activity_update','groups',3,0,'2026-01-04',1,0,12)" );
$db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (6,'iarf_topic_title','Old')" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$state = $db->snapshot(); $old_grant = array_values( array_filter( $state['wp_iarf_topic_access'], static fn( $r ) => $r['topic_title'] === 'Old' ) );
$assert( is_array( $result ) && count( $old_grant ) === 1, 'Other old root did not retain old grants' );
$db = $fixture(); $long = str_repeat( 'A', 191 );
$db->seed( "INSERT INTO wp_iarf_topics_index (title,group_id,theme_slug,author_id,post_count,last_active) VALUES ('{$long}different',3,'',1,1,'2026-01-01')" );
$db->seed( "UPDATE wp_bp_activity_meta SET meta_value='{$long}target' WHERE activity_id=4 AND meta_key='iarf_topic_title'" );
$before = $db->snapshot(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, $long . 'target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_collision' && $db->snapshot() === $before, 'Prefix index collision overwrote another title' );
$db = $fixture(); $long = str_repeat( 'B', 191 );
$db->seed( "UPDATE wp_bp_activity_meta SET meta_value='{$long}target' WHERE activity_id=4 AND meta_key='iarf_topic_title'" );
$db->seed( "INSERT INTO wp_iarf_topic_access (group_id,topic_title,user_id,granted_by,source_activity_id,status,created_at,updated_at) VALUES (3,'{$long}different',8,22,0,'revoked','2026-01-01','2026-01-01')" );
$before = $db->snapshot(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, $long . 'target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_collision' && $db->snapshot() === $before, 'Prefix grant collision overwrote another title' );
$db = $fixture(); $db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id) VALUES (20,'activity_comment','activity',4,2,'2026-02-03',0,0,11)" );
$before = $db->snapshot(); $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 2, 'Target', 7 );
$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_conflict' && $db->snapshot() === $before, 'Cross-root structural child was silently dropped' );
foreach ( array( 1, 3, 8, 16, 20 ) as $fault ) {
	$db = $fixture(); $before = $db->snapshot(); $db->fail_write_number = $fault; $GLOBALS['move_fixture_cache'] = array();
	$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
	$assert( $result instanceof WP_Error && $result->get_error_code() === 'activity_move_failed' && $db->snapshot() === $before && $GLOBALS['move_fixture_cache'] === array(), 'Nth write failure changed logical snapshot at ' . $fault . ' (writes=' . $db->writes() . ', result=' . ( $result instanceof WP_Error ? $result->get_error_code() : 'success' ) . ')' );
}
foreach ( array( 'new_course', 'new_group_meeting', 'new_scheduling_poll' ) as $type ) {
    $db = $fixture(); $db->seed( $db->prepare( 'UPDATE wp_bp_activity SET type=%s,secondary_item_id=55 WHERE id=1', $type ) ); $before = $db->snapshot();
    $result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
    $assert( is_wp_error( $result ) && $result->get_error_code() === 'activity_move_resource_owned' && $result->get_error_data()['status'] === 409 && $db->snapshot() === $before && ! in_array( 'START TRANSACTION', $db->calls, true ), 'Resource card binding was converted: ' . $type );
}
foreach ( array( 'SELECT id,mptt_left,mptt_right', 'SELECT id,type,hide_sitewide,is_spam,user_id,date_recorded' ) as $readback ) {
	foreach ( array( 'fail_read_contains', 'omit_row_contains' ) as $fault ) {
		$db = $fixture(); $before = $db->snapshot(); $db->$fault = $readback; $GLOBALS['move_fixture_cache'] = array();
		$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
		$assert( is_wp_error( $result ) && $result->get_error_code() === 'activity_move_failed' && $result->get_error_data()['rolled_back'] === true && $db->writes() > 0, 'Failed/partial batched readback was admitted: ' . $fault . ' ' . $readback );
		$assert( $db->snapshot() === $before && !$db->active() && $GLOBALS['move_fixture_cache'] === array(), 'Batched readback fault changed state or cache' );
	}
}
$db = $fixture();
for ( $id = 1000; $id < 1250; $id++ ) {
	$db->seed( $db->prepare( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id) VALUES (%d,'activity_comment','activity',4,5,'2026-02-03 00:00:00',0,0,11)", $id ) );
	$db->seed( $db->prepare( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (%d,'mpath','4:5:')", $id ) );
}
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$state = $db->snapshot(); $bounds = array(); $nested = true;
foreach ( $state['wp_bp_activity'] as $row ) {
	$bounds[] = (int) $row['mptt_left']; $bounds[] = (int) $row['mptt_right'];
	if ( (int) $row['id'] >= 1000 ) $nested = $nested && (int) $row['item_id'] === 4 && (int) $row['secondary_item_id'] === 5;
}
sort( $bounds, SORT_NUMERIC );
$assert( is_array( $result ) && $result['descendants_moved'] === 2 && count( $state['wp_bp_activity'] ) === 255 && $nested, 'Large destination lost or reparented existing replies' );
$assert( $bounds === range( 1, 510 ), 'Large destination tree bounds are incomplete or duplicated' );
$assert( count( $state['wp_iarf_topics_index'] ) === 1 && (int) $state['wp_iarf_topics_index'][0]['post_count'] === 255, 'Large destination topic projection is incomplete' );
$db = $fixture();
$db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id,mptt_left,mptt_right) VALUES (9,'activity_update','groups',3,0,'2026-03-01 00:00:00',0,0,14,1,2)" );
$db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (9,'iarf_topic_title','Unrelated A'),(9,'iarf_topic_title','Unrelated B')" );
$before_unrelated_meta = array_values( array_filter( $db->snapshot()['wp_bp_activity_meta'], static fn( $row ) => (int) $row['activity_id'] === 9 && $row['meta_key'] === 'iarf_topic_title' ) );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( is_array( $result ), 'An unrelated root with conflicting title metadata blocked the move' );
$batches = $activity_lock_batches( $db ); $locked_ids = $batches ? array_merge( ...$batches ) : array();
$assert( ! in_array( 9, $locked_ids, true ), 'Exact activity lock batch included an unrelated same-group root' );
$start_at = array_search( 'START TRANSACTION', $db->calls, true ); $discovery_at = null; $lock_at = null;
foreach ( $db->calls as $i => $sql ) {
	if ( null === $discovery_at && str_starts_with( $sql, 'SELECT DISTINCT a.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON' ) ) $discovery_at = $i;
	if ( null === $lock_at && str_starts_with( $sql, 'SELECT * FROM wp_bp_activity FORCE INDEX (PRIMARY) WHERE id IN (' ) ) $lock_at = $i;
}
$assert( false !== $start_at && null !== $discovery_at && null !== $lock_at && $start_at < $discovery_at && $discovery_at < $lock_at, 'Plain root discovery did not precede exact activity locking inside the transaction' );
$after_unrelated_meta = array_values( array_filter( $db->snapshot()['wp_bp_activity_meta'], static fn( $row ) => (int) $row['activity_id'] === 9 && $row['meta_key'] === 'iarf_topic_title' ) );
$assert( $after_unrelated_meta === $before_unrelated_meta, 'Unrelated conflicting title metadata was consulted or rewritten' );
$db = $fixture();
$db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id,mptt_left,mptt_right) VALUES (6,'activity_update','groups',3,0,'2026-01-04 00:00:00',1,0,12,1,2),(7,'activity_update','groups',3,0,'2026-03-01 00:00:00',0,0,13,1,2)" );
$db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (6,'iarf_topic_title','Old'),(7,'iarf_topic_title','Target')" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$state = $db->snapshot(); $index_by_title = array_column( $state['wp_iarf_topics_index'], null, 'title' );
$grant_titles = array_column( $state['wp_iarf_topic_access'], 'topic_title' );
$assert( is_array( $result ) && in_array( 'Old', $grant_titles, true ), 'The remaining old topic lost its access grant' );
$assert( isset( $index_by_title['Old'], $index_by_title['Target'] ) && (int) $index_by_title['Old']['post_count'] === 1 && (int) $index_by_title['Target']['post_count'] === 6, 'Multiple old/target roots produced incorrect aggregate index counts' );
$db = $fixture();
$db->seed( "INSERT INTO wp_bp_activity (id,type,component,item_id,secondary_item_id,date_recorded,hide_sitewide,is_spam,user_id,mptt_left,mptt_right) VALUES (6,'activity_update','groups',3,0,'2026-03-01 00:00:00',0,0,12,1,2)" );
$db->seed( "INSERT INTO wp_bp_activity_meta (activity_id,meta_key,meta_value) VALUES (6,'iarf_topic_title','Target'),(6,'iarf_topic_title','Target')" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$batches = $activity_lock_batches( $db ); $locked_ids = $batches ? array_merge( ...$batches ) : array(); $discovery_sql = array_values( array_filter( $db->calls, static fn( $sql ) => str_starts_with( $sql, 'SELECT DISTINCT a.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON' ) ) );
$assert( is_array( $result ) && count( $discovery_sql ) === 1 && count( array_filter( $locked_ids, static fn( $id ) => 6 === $id ) ) === 1, 'Duplicate matching title metadata duplicated or rejected its locked root' );
$db = $fixture();
$db->seed( "UPDATE wp_bp_activity SET component='activity',item_id=0 WHERE id IN (1,4)" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$state = $db->snapshot(); $activity = array_column( $state['wp_bp_activity'], null, 'id' ); $index_by_title = array_column( $state['wp_iarf_topics_index'], null, 'title' );
$global_discovery = array_values( array_filter( $db->calls, static fn( $sql ) => str_starts_with( $sql, "SELECT DISTINCT a.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON m.activity_id = a.id WHERE a.component = 'activity'" ) ) );
$assert( is_array( $result ) && $result['descendants_moved'] === 2 && (string) $activity[1]['component'] === 'activity' && (int) $activity[1]['item_id'] === 4, 'Activity-component global context did not move successfully' );
$assert( count( $global_discovery ) === 1 && ! str_contains( $global_discovery[0], 'a.item_id =' ) && isset( $index_by_title['Target'] ) && (int) $index_by_title['Target']['group_id'] === 0 && (int) $index_by_title['Target']['post_count'] === 5, 'Global activity context was not discovered and indexed independently of a group' );
$db = $fixture();
$db->seed( "DELETE FROM wp_bp_activity_meta WHERE activity_id=1 AND meta_key='iarf_topic_title'" );
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$batches = $activity_lock_batches( $db ); $locked_ids = $batches ? array_merge( ...$batches ) : array(); $state = $db->snapshot();
$source_titles = array_values( array_filter( $state['wp_bp_activity_meta'], static fn( $row ) => (int) $row['activity_id'] === 1 && $row['meta_key'] === 'iarf_topic_title' ) );
$assert( is_array( $result ) && in_array( 1, $locked_ids, true ) && count( $source_titles ) === 1 && $source_titles[0]['meta_value'] === 'Target', 'Missing old-topic metadata omitted the mandatory source from locking or movement' );
$db = $fixture(); $before = $db->snapshot(); $GLOBALS['move_fixture_cache'] = array();
$db->fail_read_contains = 'SELECT DISTINCT a.id FROM wp_bp_activity a JOIN wp_bp_activity_meta m ON';
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( is_wp_error( $result ) && $result->get_error_code() === 'activity_move_failed' && $result->get_error_data()['rolled_back'] === true && $db->writes() === 0, 'Failed root discovery was admitted or lacked a verified rollback' );
$assert( $db->snapshot() === $before && ! $db->active() && in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->calls, true ) && $GLOBALS['move_fixture_cache'] === array(), 'Root discovery failure changed state, left a transaction open, or invalidated cache' );
$db = $fixture(); $before = $db->snapshot(); $GLOBALS['move_fixture_cache'] = array();
$db->omit_row_contains = 'FORCE INDEX (PRIMARY) WHERE id IN (';
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( is_wp_error( $result ) && $result->get_error_code() === 'activity_move_conflict' && $db->writes() === 0, 'A missing exact-lock row was admitted or lacked a verified rollback' );
$assert( $db->snapshot() === $before && ! $db->active() && in_array( 'ROLLBACK AND NO CHAIN NO RELEASE', $db->calls, true ) && $GLOBALS['move_fixture_cache'] === array(), 'Missing exact-lock row changed state, left a transaction open, or invalidated cache' );
$db = $fixture(); $after_title_change = null; $GLOBALS['move_fixture_cache'] = array();
$db->on_first_lock = static function ( MoveDB $db ) use ( &$after_title_change ): void {
	$db->seed( "UPDATE wp_bp_activity_meta SET meta_value='Changed while waiting' WHERE activity_id=1 AND meta_key='iarf_topic_title'" );
	$after_title_change = $db->snapshot();
};
$result = ( new IARF_Activity_Move_Store( $db, 'wp_bp_activity', 'wp_bp_activity_meta' ) )->move( 1, 'Target', 7 );
$assert( is_wp_error( $result ) && $result->get_error_code() === 'activity_move_conflict' && $db->writes() === 0 && $db->snapshot() === $after_title_change && $GLOBALS['move_fixture_cache'] === array(), 'Source title mutation at the first named lock escaped revalidation' );
echo json_encode( array( 'status' => 'passed', 'checks' => $checks, 'scope' => 'Store through strict SQLite-backed wpdb adapter; no MariaDB or BuddyPress runtime claim' ), JSON_THROW_ON_ERROR ) . "\n";
