<?php
/**
 * Discussions are found by their title and by their replies, and only by people who may see them.
 *
 * BuddyPress matches a search word against an activity's content, while a discussion's title is kept
 * in its iarf_topic_title meta. A discussion whose body does not repeat the words never reached the
 * provider, so searching for it by name found nothing. The provider now adds a bounded lookup of the
 * discussions whose title matches, merges the candidates and runs each one through the same
 * iarf_user_can_view_activity() check as before.
 *
 * BuddyPress files a reply under component 'activity', with the opening post as its item_id, so the
 * group filter never saw the replies to a group's discussions. The provider now looks them up in one
 * bounded query of their own.
 *
 * The provider's SQL runs on SQLite behind a thin wpdb stand-in. The bp_activity_get() stand-in applies
 * the where-clauses BuddyPress applies to the arguments the provider sends. The access guard, the group
 * rules, the search query and the provider are the real classes.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

const SEARCH_ACTIVITY_OUTSIDER   = 8;
const SEARCH_ACTIVITY_MEMBER     = 7;
const SEARCH_ACTIVITY_UNAPPROVED = 5;

$GLOBALS['search_activity_user']    = SEARCH_ACTIVITY_OUTSIDER;
$GLOBALS['search_activity_checks']  = 0;
$GLOBALS['search_activity_groups']  = [
    10 => (object) [ 'id' => 10, 'status' => 'public', 'slug' => 'readers', 'name' => 'Readers' ],
    20 => (object) [ 'id' => 20, 'status' => 'private', 'slug' => 'board', 'name' => 'Board' ],
];
$GLOBALS['search_activity_members'] = [ SEARCH_ACTIVITY_MEMBER => [ 20 ] ];

/** wpdb stand-in: the provider's own statements run on SQLite, with values quoted as MySQL would. */
final class Search_Activity_WPDB {
    public string $prefix = 'wp_';
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:' );
        $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
        $this->pdo->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INT, component TEXT, type TEXT, action TEXT, content TEXT, primary_link TEXT, item_id INT, secondary_item_id INT, date_recorded TEXT, hide_sitewide INT, is_spam INT)' );
        $this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INT, meta_key TEXT, meta_value TEXT)' );
    }

    public function esc_like( string $text ): string {
        return addcslashes( $text, '_%\\' );
    }

    public function prepare( string $format, ...$args ): string {
        if ( 1 === count( $args ) && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        $sql = preg_replace_callback( '/%([sd])/', function ( array $match ) use ( $args, &$index ): string {
            if ( ! array_key_exists( $index, $args ) ) {
                throw new RuntimeException( 'Missing SQL parameter.' );
            }
            $value = $args[ $index++ ];
            return $match[1] === 'd' ? (string) (int) $value : $this->pdo->quote( (string) $value );
        }, $format );
        if ( ! is_string( $sql ) || $index !== count( $args ) ) {
            throw new RuntimeException( 'Placeholders and arguments differ.' );
        }
        return $sql;
    }

    /** @return array<int, array<string, mixed>> */
    public function rows( string $sql ): array {
        // MySQL escapes LIKE with a backslash by default; SQLite needs the escape character named.
        $sql = (string) preg_replace_callback(
            "/ LIKE ('(?:[^']|'')*')/",
            static fn( array $match ): string => ' LIKE ' . $match[1] . " ESCAPE '\\'",
            $sql
        );
        return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
    }

    public function get_col( string $sql ): array {
        return array_map( static fn( array $row ) => reset( $row ), $this->rows( $sql ) );
    }

    public function get_var( string $sql ) {
        // The topic-grant table is not part of these fixtures, so a lookup of it finds no grant.
        if ( str_contains( $sql, 'iarf_topic_access' ) ) {
            return null;
        }
        $rows = $this->rows( $sql );
        if ( $rows === [] ) {
            return null;
        }
        $first = $rows[0];
        return reset( $first );
    }
}

$GLOBALS['wpdb'] = new Search_Activity_WPDB();

final class BP_Activity_Activity {
    public function __construct( int $id ) {
        $statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT * FROM wp_bp_activity WHERE id = ?' );
        $statement->execute( [ $id ] );
        $row = $statement->fetch( PDO::FETCH_ASSOC );
        if ( ! $row ) {
            return;
        }
        foreach ( $row as $field => $value ) {
            $this->{$field} = in_array( $field, [ 'id', 'user_id', 'item_id', 'secondary_item_id', 'hide_sitewide', 'is_spam' ], true )
                ? (int) $value
                : $value;
        }
    }
}

function __( $text, $domain = 'default' ) {
    return $text;
}
function _x( $text, $context, $domain = 'default' ) {
    return $text;
}
function add_action( ...$args ): void {}
function add_filter( ...$args ): void {}
function apply_filters( $hook, $value, ...$args ) {
    return $value;
}
function wp_unslash( $value ) {
    return $value;
}
function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}
function strip_shortcodes( $value ) {
    return (string) $value;
}
function remove_accents( $value ) {
    return (string) $value;
}
function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}
function sanitize_key( $value ): string {
    return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}
function rest_sanitize_boolean( $value ): bool {
    return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
}
function home_url( $path = '' ): string {
    return 'https://example.test' . $path;
}
function add_query_arg( array $args, string $url ): string {
    return $url . '?' . http_build_query( $args );
}
function get_current_user_id(): int {
    return (int) $GLOBALS['search_activity_user'];
}
function current_user_can( $capability ): bool {
    return false;
}
function user_can( $user_id, $capability ): bool {
    return false;
}
function is_super_admin( $user_id = 0 ): bool {
    return false;
}
function get_user_meta( $user_id, $key, $single = false ) {
    return $key === 'iarf_approval_status' && (int) $user_id === SEARCH_ACTIVITY_UNAPPROVED ? 'pending' : '';
}
function groups_get_group( $args ) {
    return $GLOBALS['search_activity_groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
function groups_is_user_member( $user_id, $group_id ): bool {
    return in_array( (int) $group_id, $GLOBALS['search_activity_members'][ (int) $user_id ] ?? [], true );
}
function groups_is_user_admin( $user_id, $group_id ): bool {
    return false;
}
function groups_is_user_mod( $user_id, $group_id ): bool {
    return false;
}
function buddypress() {
    return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ];
}
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    $statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ? ORDER BY id LIMIT 1' );
    $statement->execute( [ (int) $activity_id, (string) $key ] );
    $value = $statement->fetchColumn();
    return false === $value ? '' : $value;
}

/** BuddyPress's bp_activity_get(), for the arguments the provider sends. */
function bp_activity_get( array $args ): array {
    $db = $GLOBALS['wpdb'];
    $filter = $args['filter'] ?? [];
    $where = [ 'a.is_spam = 0' ];
    if ( empty( $args['show_hidden'] ) ) {
        $where[] = 'a.hide_sitewide = 0';
    }
    if ( ! empty( $filter['object'] ) ) {
        $where[] = 'a.component = ' . $db->pdo->quote( (string) $filter['object'] );
    }
    if ( ! empty( $filter['primary_id'] ) ) {
        $where[] = 'a.item_id = ' . (int) $filter['primary_id'];
    }
    if ( ! empty( $args['search_terms'] ) ) {
        $where[] = 'a.content LIKE ' . $db->pdo->quote( '%' . $db->esc_like( (string) $args['search_terms'] ) . '%' );
    }
    if ( ! empty( $args['in'] ) ) {
        $where[] = 'a.id IN (' . implode( ',', array_map( 'intval', (array) $args['in'] ) ) . ')';
    }
    if ( empty( $args['display_comments'] ) || $args['display_comments'] === 'threaded' ) {
        $where[] = "a.type != 'activity_comment'";
    }
    if ( empty( $filter['object'] ) ) {
        $where[] = "a.type != 'last_activity'";
    }
    $sql = 'SELECT a.* FROM wp_bp_activity a WHERE ' . implode( ' AND ', $where )
        . ' ORDER BY a.date_recorded DESC, a.id DESC LIMIT ' . (int) ( $args['per_page'] ?? 25 );

    $activities = [];
    foreach ( $db->rows( $sql ) as $row ) {
        $activities[] = (object) array_merge( $row, [
            'id'                => (int) $row['id'],
            'user_id'           => (int) $row['user_id'],
            'item_id'           => (int) $row['item_id'],
            'secondary_item_id' => (int) $row['secondary_item_id'],
            'hide_sitewide'     => (int) $row['hide_sitewide'],
            'is_spam'           => (int) $row['is_spam'],
        ] );
    }
    return [ 'activities' => $activities ];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-query.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-access-context.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-base.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-activity.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';

/** An opening post, or a reply when $secondary names its parent. */
function seed( int $id, int $user, string $component, string $type, int $item, int $secondary, string $date, string $content, ?string $topic = null ): void {
    $pdo = $GLOBALS['wpdb']->pdo;
    $pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, action, content, primary_link, item_id, secondary_item_id, date_recorded, hide_sitewide, is_spam) VALUES (?,?,?,?,?,?,?,?,?,?,0,0)' )
        ->execute( [ $id, $user, $component, $type, 'Member posted in a group', $content, '', $item, $secondary, $date ] );
    if ( $topic !== null ) {
        $pdo->prepare( "INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, 'iarf_topic_title', ?)" )
            ->execute( [ $id, $topic ] );
    }
}

/** @return array<int, array<string, mixed>> Provider results for a viewer. */
function search_activity_run( int $viewer, string $term, string $scope = 'global', int $group_id = 0 ): array {
    $GLOBALS['search_activity_user'] = $viewer;
    $context = IARF_Search_Access_Context::current();
    $query = IARF_Search_Query::from_values( [ 'term' => $term, 'scope' => $scope, 'group_id' => $group_id ] );
    $group = $scope === 'group' ? $GLOBALS['search_activity_groups'][ $group_id ] : null;
    return ( new IARF_Search_Provider_Activity() )->search( $query, $context, $group );
}

/** @param array<int, array<string, mixed>> $results @return int[] */
function search_activity_ids( array $results ): array {
    $ids = array_map( static fn( array $result ): int => (int) $result['id'], $results );
    sort( $ids );
    return $ids;
}

function search_activity_expect( array $expected, array $actual, string $label ): void {
    sort( $expected );
    if ( $expected !== $actual ) {
        fwrite( STDERR, "FAIL: {$label}: expected " . json_encode( $expected ) . ', got ' . json_encode( $actual ) . "\n" );
        exit( 1 );
    }
    $GLOBALS['search_activity_checks']++;
}

function search_activity_check( bool $condition, string $label ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$label}\n" );
        exit( 1 );
    }
    $GLOBALS['search_activity_checks']++;
}

// Opening posts. Post 103 matches in its body and in its title; 102 sits in the private board.
seed( 101, 3, 'groups', 'activity_update', 10, 0, '2026-12-01 10:00:00', 'Please find the attached plan.', 'Spring budget' );
seed( 102, 3, 'groups', 'activity_update', 20, 0, '2026-12-02 10:00:00', 'Agenda attached.', 'Budget for the board' );
seed( 103, 3, 'groups', 'activity_update', 10, 0, '2026-12-03 10:00:00', 'Budget review notes are attached.', 'Budget review' );
seed( 104, 3, 'groups', 'activity_update', 10, 0, '2026-12-04 10:00:00', 'Welcome to the group.', 'Garden plans' );
seed( 105, 4, 'groups', 'activity_update', 10, 0, '2026-12-05 10:00:00', 'Newsletter draft is out.', null );

$outsider = SEARCH_ACTIVITY_OUTSIDER;
$member = SEARCH_ACTIVITY_MEMBER;

search_activity_expect( [ 101, 103 ], search_activity_ids( search_activity_run( $outsider, 'budget' ) ), 'a signed-in outsider finds the title match and the body match across the network' );
search_activity_expect( [ 101, 103 ], search_activity_ids( search_activity_run( $outsider, 'budget', 'group', 10 ) ), 'inside Readers, the title match is found' );
search_activity_expect( [], search_activity_ids( search_activity_run( $outsider, 'budget', 'group', 20 ) ), 'a private board title never shows to an outsider' );
search_activity_expect( [ 102 ], search_activity_ids( search_activity_run( $member, 'budget', 'group', 20 ) ), 'a member of the private board finds its title' );
search_activity_expect( [ 101, 102, 103 ], search_activity_ids( search_activity_run( $member, 'budget' ) ), 'a member finds board titles across the network' );

$found = [];
foreach ( search_activity_run( $outsider, 'budget' ) as $result ) {
    $found[ (int) $result['id'] ] = $result;
}
search_activity_check( ( $found[101]['type'] ?? '' ) === 'topic', 'a discussion found by its title is typed as a topic' );
search_activity_check( ( $found[101]['title'] ?? '' ) === 'Spring budget', 'a discussion found by its title shows the title' );

$GLOBALS['search_activity_user'] = SEARCH_ACTIVITY_UNAPPROVED;
$unapproved = IARF_Search_Access_Context::current();
search_activity_check( ! $unapproved->has_member_access(), 'an account awaiting approval has no member access' );
search_activity_check(
    ( new IARF_Search_Provider_Activity() )->descriptor( $unapproved, 'global' ) === null,
    'an account awaiting approval is not offered the discussions source, so it finds nothing'
);
$GLOBALS['search_activity_user'] = $outsider;
search_activity_check(
    ( new IARF_Search_Provider_Activity() )->descriptor( IARF_Search_Access_Context::current(), 'global' ) !== null,
    'an approved account is offered the discussions source'
);

// The title lookup is bounded like the content lookup: 130 matching titles give the newest candidate_limit().
for ( $i = 0; $i < 130; $i++ ) {
    seed( 1001 + $i, 3, 'groups', 'activity_update', 10, 0, gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-10 00:00:00 UTC' ) + $i ), "Round {$i} notes.", 'Budget round ' . $i );
}
search_activity_expect(
    range( 1011, 1130 ),
    search_activity_ids( search_activity_run( $outsider, 'budget' ) ),
    'the title lookup keeps the newest candidate_limit() matches and no more'
);

// Replies in a group's discussions. Reply 1203 is spam, reply 1204 sits under reply 1201, and 1202 is in the private board.
seed( 1200, 3, 'groups', 'activity_update', 10, 0, '2026-12-20 09:00:00', 'Walk planned for Saturday.', 'Harbour walk' );
seed( 1201, 4, 'activity', 'activity_comment', 1200, 1200, '2026-12-20 10:00:00', 'Shall we meet at the lighthouse?' );
seed( 1203, 6, 'activity', 'activity_comment', 1200, 1200, '2026-12-20 12:00:00', 'Lighthouse spam.' );
seed( 1204, 6, 'activity', 'activity_comment', 1200, 1201, '2026-12-20 11:00:00', 'The lighthouse steps are wet.' );
$GLOBALS['wpdb']->pdo->exec( 'UPDATE wp_bp_activity SET is_spam = 1 WHERE id = 1203' );
seed( 1205, 3, 'groups', 'activity_update', 20, 0, '2026-12-21 09:00:00', 'Papers for the board meeting.', 'Board agenda' );
seed( 1202, 4, 'activity', 'activity_comment', 1205, 1205, '2026-12-21 10:00:00', 'The lighthouse lease is on the agenda.' );

search_activity_expect( [ 1201, 1204 ], search_activity_ids( search_activity_run( $outsider, 'lighthouse', 'group', 10 ) ), 'inside Readers, replies are found, nested ones included, and spam is not' );
search_activity_expect( [], search_activity_ids( search_activity_run( $outsider, 'lighthouse', 'group', 20 ) ), 'a reply in the private board stays hidden from an outsider' );
search_activity_expect( [ 1202 ], search_activity_ids( search_activity_run( $member, 'lighthouse', 'group', 20 ) ), 'a member finds a reply in the private board' );
search_activity_expect( [ 1201, 1204 ], search_activity_ids( search_activity_run( $outsider, 'lighthouse' ) ), 'the network search finds the public replies only' );

$reply_urls = [];
foreach ( search_activity_run( $outsider, 'lighthouse', 'group', 10 ) as $result ) {
    $reply_urls[ (int) $result['id'] ] = (string) $result['url'];
}
search_activity_check( str_contains( $reply_urls[1201] ?? '', 'root=1200' ), 'a reply found in a group links to its discussion' );

// Bounded like the other lookups: 130 more replies leave the newest candidate_limit() of them.
for ( $i = 0; $i < 130; $i++ ) {
    seed( 1301 + $i, 6, 'activity', 'activity_comment', 1200, 1200, gmdate( 'Y-m-d H:i:s', strtotime( '2026-12-22 00:00:00 UTC' ) + $i ), "Lighthouse reply {$i}." );
}
search_activity_expect(
    range( 1311, 1430 ),
    search_activity_ids( search_activity_run( $outsider, 'lighthouse', 'group', 10 ) ),
    'the reply lookup keeps the newest candidate_limit() replies'
);

// An old discussion with the word in its title keeps its place among those 130 newer mentions.
seed( 1500, 3, 'groups', 'activity_update', 10, 0, '2026-01-05 09:00:00', 'Notes from the archive.', 'Lighthouse history' );
search_activity_check(
    in_array( 1500, search_activity_ids( search_activity_run( $outsider, 'lighthouse', 'group', 10 ) ), true ),
    'newer mentions do not push out the discussion with the word in its title'
);

fwrite( STDOUT, 'Discussion search by title and replies: ' . $GLOBALS['search_activity_checks'] . " checks passed.\n" );
