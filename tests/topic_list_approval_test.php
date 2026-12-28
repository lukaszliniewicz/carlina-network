<?php
/**
 * Topic lists hide what the approval guard hides: posts by pending or rejected authors, and the
 * replies under them. Checks the SQL each list builds and how index rows take the reader's
 * figures; the queries themselves were run against dev's database (see the packet notes).
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class Topic_List_Approval_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<int, array{sql: string, args: array}> */
    public array $queries = [];
    /** @var array<int, array> */
    public array $results = [];
    public $var = 0;

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $this->queries[] = [ 'sql' => (string) $query, 'args' => $args ];
        return (string) $query;
    }
    public function get_results( $query ) {
        return array_shift( $this->results ) ?? [];
    }
    public function get_var( $query ) {
        return $this->var;
    }
}
$GLOBALS['wpdb'] = new Topic_List_Approval_DB();

function buddypress() {
    return (object) [
        'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ],
    ];
}
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-activity-topic-repository.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';

function topic_list_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}
function topic_list_last_sql(): string {
    $queries = $GLOBALS['wpdb']->queries;
    return (string) ( end( $queries )['sql'] ?? '' );
}

$repository = new IARF_Activity_Topic_Repository();
$rows = [
    (object) [ 'title' => 'Alpha', 'group_id' => '5', 'author_id' => '8', 'post_count' => '5', 'last_active' => '2026-11-20 10:00:00' ],
    (object) [ 'title' => 'Beta', 'group_id' => '0', 'author_id' => '7', 'post_count' => '3', 'last_active' => '2026-11-18 08:00:00' ],
    (object) [ 'title' => 'Gamma', 'group_id' => '5', 'author_id' => '9', 'post_count' => '2', 'last_active' => '2026-11-17 08:00:00' ],
];
$scopes = $repository->scopes_for_rows( $rows );
$alpha = $repository->row_key( 'Alpha', 5 );
$beta = $repository->row_key( 'Beta', 0 );
$gamma = $repository->row_key( 'Gamma', 5 );

// Nobody hidden (administrators, or no unapproved accounts): the queries are as before.
$repository->root_rows( $scopes, false, [] );
$plain_root = topic_list_last_sql();
$repository->latest_rows( $scopes, false, [] );
$plain_latest = topic_list_last_sql();
topic_list_assert( ! str_contains( $plain_root . $plain_latest, 'NOT IN' ) && ! str_contains( $plain_latest, 'thread_root' ), 'with nobody hidden the first-post and latest queries carry no owner filter' );
topic_list_assert( $repository->visible_root_exists_sql( 't.title', 't.group_id', [] ) === '', 'with nobody hidden the lists need no visible first post' );

// Someone hidden: no first post, latest line or count from them, nor from replies under them.
$hidden = [ 8, 9, '9', 0, -3 ];
$repository->root_rows( $scopes, false, $hidden );
$root_sql = topic_list_last_sql();
topic_list_assert( substr_count( $root_sql, 'AND a.user_id NOT IN (8,9)' ) === 3, 'each topic\'s first post skips hidden owners (ids cleaned and deduplicated)' );
topic_list_assert( str_contains( $root_sql, 'SELECT %s AS topic_key, a.content, a.user_id' ), 'the first post brings its author, who becomes the topic\'s starter' );
// A reply moves its post's date_recorded to the reply's time; the first post is the first created.
topic_list_assert( substr_count( $root_sql, 'ORDER BY COALESCE(created_meta.meta_value, a.date_recorded) ASC, a.id ASC' ) === 3 && substr_count( $plain_root, "created_meta.meta_key = 'iarf_created_at'" ) === 3, 'the first post is ordered by when it was posted, not by its latest reply' );
topic_list_assert( ! str_contains( $root_sql, 'thread_root' ), 'first posts are never replies, so they need no thread joins' );

$reply_filter = "AND ( a.type != 'activity_comment' OR ( thread_root.user_id NOT IN (8,9) AND thread_parent.user_id NOT IN (8,9) ) )";
$repository->latest_rows( $scopes, true, $hidden );
$latest_sql = topic_list_last_sql();
topic_list_assert( substr_count( $latest_sql, 'AND a.user_id NOT IN (8,9)' ) === 3, 'the latest line skips hidden authors' );
topic_list_assert( substr_count( $latest_sql, $reply_filter ) === 3, 'the latest line skips replies under a hidden post or a hidden reply' );
topic_list_assert(
    str_contains( $latest_sql, "LEFT JOIN wp_bp_activity thread_root ON a.type = 'activity_comment' AND thread_root.id = a.item_id" )
        && str_contains( $latest_sql, "LEFT JOIN wp_bp_activity thread_parent ON a.type = 'activity_comment' AND thread_parent.id = a.secondary_item_id" ),
    'a reply is joined to its post (item_id) and to its parent (secondary_item_id)'
);

$GLOBALS['wpdb']->results[] = [ (object) [ 'topic_key' => $alpha, 'post_count' => '2', 'last_active' => '2026-11-19 09:00:00' ], (object) [ 'topic_key' => $beta, 'post_count' => '3', 'last_active' => '2026-11-18 08:00:00' ] ];
$stats = $repository->visible_stats( $scopes, false, $hidden );
$stats_sql = topic_list_last_sql();
topic_list_assert( $stats[ $alpha ]->post_count === 2 && $stats[ $beta ]->post_count === 3 && $stats[ $alpha ]->last_active === '2026-11-19 09:00:00', 'visible counts and last activity come back by topic' );
topic_list_assert( substr_count( $stats_sql, 'COUNT(DISTINCT a.id) AS post_count, MAX(a.date_recorded) AS last_active' ) === 3 && substr_count( $stats_sql, $reply_filter ) === 3, 'counts and last activity are worked out as the index does, without hidden posts and the replies under them' );

$exists = $repository->visible_root_exists_sql( 't.title', 't.group_id', $hidden );
topic_list_assert(
    str_contains( $exists, 'AND EXISTS (' )
        && str_contains( $exists, 'visible_root.user_id NOT IN (8,9)' )
        && str_contains( $exists, "visible_root.type != 'activity_comment'" )
        && str_contains( $exists, 'visible_topic.meta_value = t.title' )
        && str_contains( $exists, "(t.group_id > 0 AND visible_root.component = 'groups' AND visible_root.item_id = t.group_id)" ),
    'an index row needs a first post by an owner the reader can see, in its own scope'
);
topic_list_assert( ! str_contains( $exists, 'item_id = t.group_id AND visible_root.hide_sitewide = 0' ), 'the group list counts posts hidden sitewide, as its first-post query does' );
topic_list_assert( str_contains( $repository->visible_root_exists_sql( 't.title', 't.group_id', $hidden, true ), 'item_id = t.group_id AND visible_root.hide_sitewide = 0' ), 'the global list needs a first post shown sitewide, as its first-post query does, so no page comes back short' );

// Index rows take the reader's starter, count and last activity; a row with nothing visible goes.
$GLOBALS['wpdb']->results[] = [ (object) [ 'topic_key' => $alpha, 'post_count' => '2', 'last_active' => '2026-11-19 09:00:00' ] ];
$roots = [
    $alpha => (object) [ 'topic_key' => $alpha, 'content' => 'Second post', 'user_id' => '11' ],
    $beta => (object) [ 'topic_key' => $beta, 'content' => 'Opening', 'user_id' => '7' ],
];
$visible = $repository->visible_index_rows( $rows, $scopes, $roots, false, $hidden );
topic_list_assert( array_map( static fn( $row ) => $row->title, $visible ) === [ 'Alpha', 'Beta' ], 'a topic with only hidden posts leaves the list; the others keep their order' );
topic_list_assert( $visible[0]->author_id === 11 && $visible[0]->post_count === 2 && $visible[0]->last_active === '2026-11-19 09:00:00', 'a topic opened by a hidden author is shown as started by the first visible poster, with the visible count and latest activity' );
topic_list_assert( $visible[1]->author_id === 7 && $visible[1]->post_count === 1 && $visible[1]->last_active === '2026-11-18 08:00:00', 'a topic with no counted row shows at least its first post, and keeps its time when nothing newer is visible' );
topic_list_assert( ! array_filter( $visible, static fn( $row ) => $row->title === 'Gamma' ) && $rows[2]->author_id === '9', 'the dropped row is left as it was' );

// Topic guests open a topic at the first post they can see.
iarf_topic_access_get_root_activity_id( 5, 'Alpha', [ 8, 0 ] );
topic_list_assert( str_contains( topic_list_last_sql(), 'AND a.user_id NOT IN (8)' ), 'a topic thread opens at the first post by a visible owner' );
topic_list_assert( str_contains( topic_list_last_sql(), 'ORDER BY COALESCE(created_meta.meta_value, a.date_recorded) ASC, a.id ASC' ), 'and at the first one posted, not the one replied to last' );
iarf_topic_access_get_root_activity_id( 5, 'Alpha' );
topic_list_assert( ! str_contains( topic_list_last_sql(), 'NOT IN' ), 'other callers of the root lookup are unchanged' );

echo "Topic list approval tests passed.\n";
