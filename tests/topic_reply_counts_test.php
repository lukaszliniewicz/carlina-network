<?php
/**
 * Topic counts and latest lines include replies, in group topics as in sitewide ones.
 *
 * BuddyPress files a reply under component 'activity' with its post's id as `item_id`, never the
 * group's, and replies written before October 2026 carry no topic meta of their own. The index
 * query and the repository's latest and visible-stats queries once looked for replies by the
 * group id and the reply's own meta, so a group topic counted only its posts: its stored
 * `post_count` stayed 1 and the topic card hid the latest reply for everyone.
 *
 * These are the real queries run on SQLite (a thin `wpdb` stand-in binds placeholders, drops
 * `FOR UPDATE` and splits the parenthesised UNION ALL); the dev database ran them too (see the
 * packet notes).
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

final class Topic_Reply_Counts_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public PDO $pdo;
    /** @var array<string, array> Rows the index upsert wrote, by "group:title". */
    public array $index = [];

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INT, component TEXT, type TEXT, content TEXT DEFAULT "", item_id INT DEFAULT 0, secondary_item_id INT DEFAULT 0, hide_sitewide INT DEFAULT 0, is_spam INT DEFAULT 0, date_recorded TEXT)' );
        $this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INT, meta_key TEXT, meta_value TEXT)' );
    }

    public function prepare( string $format, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $index = 0;
        $sql = preg_replace_callback( '/%([isd])/', function ( $match ) use ( $args, &$index ) {
            if ( ! array_key_exists( $index, $args ) ) throw new RuntimeException( 'Missing SQL parameter.' );
            $value = $args[ $index++ ];
            if ( '%i' === $match[0] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            if ( '%d' === $match[0] ) return (string) (int) $value;
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $format );
        if ( ! is_string( $sql ) || $index !== count( $args ) ) throw new RuntimeException( 'Placeholders and arguments differ: ' . $format );
        return $sql;
    }

    /** @return array<int, array> */
    private function run( string $sql ): array {
        $sql = trim( (string) preg_replace( '/\s+FOR UPDATE\s*$/', '', trim( $sql ) ) );
        $members = preg_split( '/\)\s*UNION ALL\s*\(/', $sql );
        if ( str_starts_with( $members[0], '(' ) ) {
            $members[0] = substr( $members[0], 1 );
            $last = count( $members ) - 1;
            $members[ $last ] = substr( rtrim( $members[ $last ] ), 0, -1 );
        }
        $rows = [];
        foreach ( $members as $member ) {
            $rows = array_merge( $rows, $this->pdo->query( $member )->fetchAll( PDO::FETCH_ASSOC ) );
        }
        return $rows;
    }

    public function get_results( string $sql, $format = null ) {
        $rows = $this->run( $sql );
        return ARRAY_A === $format ? $rows : array_map( static fn( $row ) => (object) $row, $rows );
    }

    public function get_row( string $sql, $format = null ) {
        $rows = $this->run( $sql );
        if ( ! $rows ) return null;
        return ARRAY_A === $format ? $rows[0] : (object) $rows[0];
    }

    public function query( string $sql ) {
        $pattern = "/^\s*INSERT INTO `wp_iarf_topics_index` \(title, group_id, theme_slug, author_id, post_count, last_active\)\s+VALUES \('((?:[^']|'')*)', (\d+), '((?:[^']|'')*)', (\d+), (\d+), '((?:[^']|'')*)'\)\s+ON DUPLICATE KEY UPDATE/";
        if ( ! preg_match( $pattern, $sql, $m ) ) throw new RuntimeException( 'Unexpected write: ' . $sql );
        $this->index[ $m[2] . ':' . str_replace( "''", "'", $m[1] ) ] = [
            'author_id' => (int) $m[4], 'post_count' => (int) $m[5], 'last_active' => $m[6],
        ];
        return 1;
    }

    public function delete( string $table, array $where ) {
        unset( $this->index[ (int) $where['group_id'] . ':' . $where['title'] ] );
        return 1;
    }

    public function add( int $id, int $user, string $component, string $type, int $item, int $secondary, string $date, array $extra = [], ?string $topic = null ): void {
        $row = array_merge( [ 'hide_sitewide' => 0, 'is_spam' => 0, 'content' => "post $id" ], $extra );
        $this->pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, content, item_id, secondary_item_id, hide_sitewide, is_spam, date_recorded) VALUES (?,?,?,?,?,?,?,?,?,?)' )
            ->execute( [ $id, $user, $component, $type, $row['content'], $item, $secondary, $row['hide_sitewide'], $row['is_spam'], $date ] );
        if ( null !== $topic ) {
            $this->pdo->prepare( "INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, 'iarf_topic_title', ?)" )->execute( [ $id, $topic ] );
        }
    }
}

$GLOBALS['wpdb'] = new Topic_Reply_Counts_DB();

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public $data = null ) {}
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function buddypress() {
    return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function dbDelta( string $sql ): array { return []; }
function bp_activity_get_meta( int $activity_id, string $key, bool $single = false ) {
    $statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' );
    $statement->execute( [ $activity_id, $key ] );
    $value = $statement->fetchColumn();
    return false === $value ? '' : $value;
}
/** BuddyPress leaves replies out of bp_activity_get() unless display_comments is asked for. */
function bp_activity_get( array $args ) {
    $in = (int) ( $args['in'] ?? 0 );
    $statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT id, type, component, item_id FROM wp_bp_activity WHERE id = ?' );
    $statement->execute( [ $in ] );
    $row = $statement->fetch( PDO::FETCH_OBJ );
    if ( ! $row ) return [ 'activities' => [] ];
    if ( 'activity_comment' === $row->type && empty( $args['display_comments'] ) ) return [ 'activities' => [] ];
    return [ 'activities' => [ $row ] ];
}
function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ) {
    $GLOBALS['scheduled_recalcs'][] = [ $hook, $args ];
    return true;
}
$GLOBALS['scheduled_recalcs'] = [];

final class BP_Activity_Activity {
    public $id = 0;
    public $type = '';
    public $component = '';
    public $item_id = 0;
    public function __construct( $id ) {
        $statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT id, type, component, item_id FROM wp_bp_activity WHERE id = ?' );
        $statement->execute( [ (int) $id ] );
        $row = $statement->fetch( PDO::FETCH_ASSOC );
        if ( $row ) foreach ( $row as $field => $value ) $this->$field = $value;
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-activity-topic-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-index-core.php';

function reply_counts_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$db = $GLOBALS['wpdb'];

/*
 * Group 5, topic "Alpha": two posts (1 and 5) and replies as BuddyPress stores them (component
 * 'activity', item_id = the post). Authors: 10 posts 1 and replies 6 and 13; 11 posts 5 and
 * replies 2, 4 and 14; 12 is pending and replies 3.
 */
$g = 'groups';
$a = 'activity';
$c = 'activity_comment';
$db->add( 1, 10, $g, 'activity_update', 5, 0, '2026-11-01 10:00:00', [ 'hide_sitewide' => 1 ], 'Alpha' );
$db->add( 2, 11, $a, $c, 1, 1, '2026-11-02 10:00:00', [ 'hide_sitewide' => 1 ] );                // no meta of its own
$db->add( 3, 12, $a, $c, 1, 1, '2026-11-03 10:00:00', [ 'hide_sitewide' => 1 ] );                // pending author
$db->add( 4, 11, $a, $c, 1, 3, '2026-11-04 10:00:00', [ 'hide_sitewide' => 1 ] );                // under the pending reply
$db->add( 5, 11, $g, 'activity_update', 5, 0, '2026-11-05 10:00:00', [ 'hide_sitewide' => 1 ], 'Alpha' );
$db->add( 6, 10, $a, $c, 5, 5, '2026-11-06 10:00:00', [ 'hide_sitewide' => 1 ], 'Alpha' );       // with meta, as since October
$db->add( 13, 10, $a, $c, 1, 1, '2026-11-02 12:00:00', [ 'hide_sitewide' => 1, 'is_spam' => 1 ] ); // spam: never counted
$db->add( 14, 11, $a, $c, 1, 1, '2026-11-02 13:00:00', [ 'hide_sitewide' => 1 ], 'Beta' );       // meta names another topic
// The same title in another group: its replies are not Alpha's of group 5.
$db->add( 20, 10, $g, 'activity_update', 6, 0, '2026-11-07 10:00:00', [ 'hide_sitewide' => 1 ], 'Alpha' );
$db->add( 21, 11, $a, $c, 20, 20, '2026-11-08 10:00:00', [ 'hide_sitewide' => 1 ] );
// Sitewide topic "Beta": a post and three replies (one with meta of its own, two without).
$db->add( 30, 10, $a, 'activity_update', 0, 0, '2026-11-09 10:00:00', [], 'Beta' );
$db->add( 31, 11, $a, $c, 30, 30, '2026-11-10 10:00:00' );
$db->add( 33, 10, $a, $c, 30, 30, '2026-11-10 12:00:00' );
$db->add( 32, 11, $a, $c, 30, 31, '2026-11-11 10:00:00', [], 'Beta' );
// A group post whose item_id (its group) equals the id of post 1 is not a reply to it.
$db->add( 70, 10, $g, 'activity_update', 1, 0, '2026-11-16 10:00:00', [ 'hide_sitewide' => 1 ] );
// A spam post of the topic, with a reply that is not spam itself: neither is counted.
$db->add( 71, 10, $g, 'activity_update', 5, 0, '2026-11-17 10:00:00', [ 'hide_sitewide' => 1, 'is_spam' => 1 ], 'Alpha' );
$db->add( 72, 11, $a, $c, 71, 71, '2026-11-17 11:00:00', [ 'hide_sitewide' => 1 ] );
// A sitewide post of "Beta" hidden from the sitewide feed, with a reply: out of Beta's count.
$db->add( 73, 10, $a, 'activity_update', 0, 0, '2026-11-18 10:00:00', [ 'hide_sitewide' => 1 ], 'Beta' );
$db->add( 74, 11, $a, $c, 73, 73, '2026-11-18 11:00:00', [ 'hide_sitewide' => 1 ] );
// A group whose post id differs from the group id (8): its reply's item_id is the post's id (80), not 8.
$db->add( 80, 10, $g, 'activity_update', 8, 0, '2026-11-19 10:00:00', [ 'hide_sitewide' => 1 ], 'Epsilon' );
$db->add( 81, 11, $a, $c, 80, 80, '2026-11-19 11:00:00', [ 'hide_sitewide' => 1 ] );
// A topic in a private group (hidden from sitewide lists) and one with a hidden sitewide post.
$db->add( 40, 10, $g, 'activity_update', 7, 0, '2026-11-12 10:00:00', [ 'hide_sitewide' => 1 ], 'Gamma' );
$db->add( 41, 11, $a, $c, 40, 40, '2026-11-13 10:00:00', [ 'hide_sitewide' => 1 ] );
$db->add( 50, 10, $a, 'activity_update', 0, 0, '2026-11-14 10:00:00', [ 'hide_sitewide' => 1 ], 'Delta' );
$db->add( 51, 11, $a, $c, 50, 50, '2026-11-15 10:00:00', [ 'hide_sitewide' => 1 ] );

$repository = new IARF_Activity_Topic_Repository();
$rows = [
    (object) [ 'title' => 'Alpha', 'group_id' => '5' ],
    (object) [ 'title' => 'Alpha', 'group_id' => '6' ],
    (object) [ 'title' => 'Beta', 'group_id' => '0' ],
    (object) [ 'title' => 'Gamma', 'group_id' => '7' ],
    (object) [ 'title' => 'Delta', 'group_id' => '0' ],
];
$scopes = $repository->scopes_for_rows( $rows );
$alpha5 = $repository->row_key( 'Alpha', 5 );
$alpha6 = $repository->row_key( 'Alpha', 6 );
$beta = $repository->row_key( 'Beta', 0 );
$gamma = $repository->row_key( 'Gamma', 7 );
$delta = $repository->row_key( 'Delta', 0 );

// Nobody hidden (administrators): group topic "Alpha" in group 5 has 2 posts and replies 2, 3, 4, 6
// and 14 (a reply follows its post, not its own meta); spam 13 and group 6's reply 21 are not its.
$stats = $repository->visible_stats( $scopes, false, [] );
reply_counts_assert( 7 === $stats[ $alpha5 ]->post_count, 'group topic counts its posts and replies, got ' . $stats[ $alpha5 ]->post_count );
reply_counts_assert( '2026-11-06 10:00:00' === $stats[ $alpha5 ]->last_active, 'group topic last activity is its latest reply' );
reply_counts_assert( 2 === $stats[ $alpha6 ]->post_count, 'the same title in another group counts only that group, got ' . $stats[ $alpha6 ]->post_count );
reply_counts_assert( 2 === $stats[ $gamma ]->post_count, 'private group topic (group list rule) counts its reply too, got ' . $stats[ $gamma ]->post_count );

// The global and tag lists drop what is hidden from the sitewide feed: the post's flag decides.
$stats = $repository->visible_stats( $scopes, true, [] );
reply_counts_assert( 0 === $stats[ $gamma ]->post_count, 'a hidden group post and its replies are out of the sitewide lists' );
reply_counts_assert( 0 === $stats[ $delta ]->post_count, 'a hidden sitewide post and its replies are out of the sitewide lists' );
reply_counts_assert( 4 === $stats[ $beta ]->post_count, 'the sitewide lists count a sitewide topic\'s post and all its replies, not the one in group 5 that names it, nor a hidden post and its reply, got ' . $stats[ $beta ]->post_count );

// Latest line: the newest post or reply a reader can see.
$latest = $repository->latest_rows( $scopes, false, [] );
reply_counts_assert( 6 === (int) $latest[ $alpha5 ]->id && 'activity_comment' === $latest[ $alpha5 ]->type, 'group topic shows its latest reply' );
reply_counts_assert( 21 === (int) $latest[ $alpha6 ]->id, 'the other group shows its own reply' );
$latest_sitewide = $repository->latest_rows( $scopes, true, [] );   // the sitewide lists' rule: hidden posts out
reply_counts_assert( 32 === (int) $latest_sitewide[ $beta ]->id, 'sitewide topic shows its latest reply, not the hidden post\'s' );

// Member for whom 12 is hidden: that reply and the one under it (4) go; the rest stays.
$stats = $repository->visible_stats( $scopes, false, [ 12 ] );
reply_counts_assert( 5 === $stats[ $alpha5 ]->post_count, 'a hidden author takes their reply and what is under it, got ' . $stats[ $alpha5 ]->post_count );
$latest = $repository->latest_rows( $scopes, false, [ 12 ] );
reply_counts_assert( 6 === (int) $latest[ $alpha5 ]->id, 'latest line unchanged when the hidden author is not the latest' );

// 10 hidden: post 1, its replies, and reply 6 under post 5 go; post 5 stays alone.
$stats = $repository->visible_stats( $scopes, false, [ 10 ] );
reply_counts_assert( 1 === $stats[ $alpha5 ]->post_count, 'replies under a hidden post go with it, got ' . $stats[ $alpha5 ]->post_count );
$latest = $repository->latest_rows( $scopes, false, [ 10 ] );
reply_counts_assert( 5 === (int) $latest[ $alpha5 ]->id, 'latest line falls back to the visible post' );

// 11 hidden: only 10's post 1 and 12's reply 3 survive in group 5 ... and nothing under 3 (author 11).
$stats = $repository->visible_stats( $scopes, false, [ 11 ] );
reply_counts_assert( 2 === $stats[ $alpha5 ]->post_count, 'post 1 and reply 3 remain when 11 is hidden, got ' . $stats[ $alpha5 ]->post_count );

// The stored index (what administrators and members without anyone hidden read).
reply_counts_assert( true === iarf_recalculate_topic_index( 'Alpha', 5 ), 'recalculation of the group topic succeeds' );
reply_counts_assert( 7 === $db->index['5:Alpha']['post_count'], 'stored count of a group topic includes replies, got ' . $db->index['5:Alpha']['post_count'] );
reply_counts_assert( '2026-11-06 10:00:00' === $db->index['5:Alpha']['last_active'], 'stored last activity follows the latest reply' );
reply_counts_assert( 10 === $db->index['5:Alpha']['author_id'], 'stored starter is the first post' );
reply_counts_assert( true === iarf_recalculate_topic_index( 'Alpha', 6 ) && 2 === $db->index['6:Alpha']['post_count'], 'the same title in another group has its own count' );
reply_counts_assert( true === iarf_recalculate_topic_index( 'Beta', 0 ) && 4 === $db->index['0:Beta']['post_count'], 'stored count of a sitewide topic: post and its replies, got ' . ( $db->index['0:Beta']['post_count'] ?? 'none' ) );
reply_counts_assert( true === iarf_recalculate_topic_index( 'Delta', 0 ), 'a topic with only a hidden sitewide post recalculates' );
reply_counts_assert( ! isset( $db->index['0:Delta'] ), 'a topic with no sitewide post leaves no index row' );

// A new reply in the group updates the stored count (what saving a reply triggers).
$db->add( 60, 11, $a, $c, 5, 5, '2026-11-20 10:00:00', [ 'hide_sitewide' => 1 ] );
reply_counts_assert( true === iarf_trigger_index_sync_for_activity( 60 ), 'syncing a reply succeeds' );
reply_counts_assert( 8 === $db->index['5:Alpha']['post_count'] && '2026-11-20 10:00:00' === $db->index['5:Alpha']['last_active'], 'a new group reply raises the stored count and last activity' );

// The group of a reply is its post's, so deleting one refreshes the group topic and not the sitewide one.
$reply = new BP_Activity_Activity( 60 );
reply_counts_assert( 5 === iarf_topic_index_group_id_for_activity( $reply ), 'a group reply belongs to its post\'s group' );
reply_counts_assert( 0 === iarf_topic_index_group_id_for_activity( new BP_Activity_Activity( 31 ) ), 'a sitewide reply belongs to no group' );
reply_counts_assert( 5 === iarf_topic_index_group_id_for_activity( new BP_Activity_Activity( 1 ) ), 'a group post belongs to its group' );
reply_counts_assert( 8 === iarf_topic_index_group_id_for_activity( new BP_Activity_Activity( 81 ) ), 'a reply takes its post\'s group (8), not its own item_id (the post, 80)' );
reply_counts_assert( 8 === iarf_topic_index_group_id_for_activity( new BP_Activity_Activity( 80 ) ), 'a post belongs to the group in its item_id' );
reply_counts_assert( 0 === iarf_topic_index_group_id_for_activity( new BP_Activity_Activity( 999 ) ), 'an unknown activity belongs to no group' );

// Deleting a reply must reach the recalculation of its topic: BuddyPress hides replies from
// bp_activity_get() unless asked, so the hook asks.
$scheduled = static function ( array $args ) {
    $GLOBALS['scheduled_recalcs'] = [];
    iarf_schedule_topic_recalc_for_deleted_activities( $args );
    return $GLOBALS['scheduled_recalcs'];
};
reply_counts_assert( [ [ 'iarf_async_recalc_topic', [ 'Alpha', 5 ] ] ] === $scheduled( [ 'id' => 60 ] ), 'deleting a group reply schedules its group topic' );
reply_counts_assert( [ [ 'iarf_async_recalc_topic', [ 'Alpha', 5 ] ] ] === $scheduled( [ 'id' => 1 ] ), 'deleting a group post schedules its topic' );
reply_counts_assert( [ [ 'iarf_async_recalc_topic', [ 'Epsilon', 8 ] ] ] === $scheduled( [ 'id' => 81 ] ), 'a reply is scheduled in its post\'s group, not the one in its item_id' );
reply_counts_assert( [ [ 'iarf_async_recalc_topic', [ 'Beta', 0 ] ] ] === $scheduled( [ 'id' => 31 ] ), 'deleting a sitewide reply schedules the sitewide topic' );
reply_counts_assert( [] === $scheduled( [ 'id' => 999 ] ) && [] === $scheduled( [] ), 'nothing to schedule for an unknown activity or empty arguments' );

echo "topic reply counts test passed\n";
