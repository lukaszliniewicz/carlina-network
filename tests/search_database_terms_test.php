<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

/*
 * Stored text is compared the way utf8mb4_unicode_ci compares it: accents do not count,
 * but ł, ø, ß and æ are not read as l, o, s or ae. The stand-ins below follow that rule,
 * and the search terms reach them as the providers send them.
 */
function database_collate( string $text ): string {
    return strtr( mb_strtolower( $text ), [ 'ü' => 'u', 'ö' => 'o', 'ä' => 'a', 'é' => 'e', 'á' => 'a', 'ó' => 'o', 'ú' => 'u' ] );
}

function database_like( string $stored, string $pattern ): bool {
    return str_contains( database_collate( $stored ), database_collate( trim( $pattern, '%' ) ) );
}

$GLOBALS['test_locale'] = 'en_US';

function __( $text, $domain = 'default' ) {
    unset( $domain );
    return $text;
}
function _x( $text, $context, $domain = 'default' ) {
    unset( $context, $domain );
    return $text;
}
function _n( $single, $plural, $number, $domain = 'default' ) {
    unset( $domain );
    return (int) $number === 1 ? $single : $plural;
}
function get_locale() {
    return $GLOBALS['test_locale'];
}
/** WordPress folds ß to s and ł, ø, đ, æ to plain letters; German locales fold umlauts to two letters. */
function remove_accents( $text ) {
    $chars = [
        'á' => 'a', 'é' => 'e', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ö' => 'o', 'ä' => 'a',
        'ß' => 's', 'ł' => 'l', 'Ł' => 'L', 'ø' => 'o', 'æ' => 'ae', 'đ' => 'd',
    ];
    if ( str_starts_with( get_locale(), 'de' ) ) {
        $chars = array_merge( $chars, [ 'ü' => 'ue', 'ö' => 'oe', 'ä' => 'ae', 'ß' => 'ss' ] );
    }
    return strtr( (string) $text, $chars );
}
function wp_unslash( $value ) {
    return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_strip_all_tags( $value ) {
    return strip_tags( (string) $value );
}
function strip_shortcodes( $value ) {
    return (string) $value;
}
function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function sanitize_text_field( $value ) {
    return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
}
function apply_filters( $hook, $value ) {
    unset( $hook );
    return $value;
}
function do_action( $hook, ...$args ) {
    unset( $hook, $args );
}
function rest_sanitize_boolean( $value ) {
    return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
}
function wp_generate_uuid4() {
    return 'database-terms-test';
}
function wp_parse_url( $value ) {
    return parse_url( (string) $value );
}
function esc_url_raw( $value, $protocols = null ) {
    unset( $protocols );
    return trim( (string) $value );
}
function untrailingslashit( $value ) {
    return rtrim( (string) $value, '/\\' );
}
function home_url( $path = '' ) {
    return 'https://iarf.test' . $path;
}
function get_current_user_id() {
    return 2;
}
function current_user_can( $capability ) {
    unset( $capability );
    return false;
}
function is_super_admin( $user_id = 0 ) {
    unset( $user_id );
    return false;
}
function iarf_user_approval_status( $user_id ) {
    unset( $user_id );
    return 'approved';
}
function get_option( $key, $default = false ) {
    return $key === 'date_format' ? 'Y-m-d' : $default;
}
function date_i18n( $format, $timestamp ) {
    return gmdate( (string) $format, (int) $timestamp );
}
function wp_timezone() {
    return new DateTimeZone( 'UTC' );
}
function wp_date( $format, $timestamp = null, $timezone = null ) {
    $moment = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
    return $moment->setTimezone( $timezone ?? wp_timezone() )->format( (string) $format );
}
function get_avatar_url( $id, $args = [] ) {
    unset( $id, $args );
    return '';
}
function bp_core_fetch_avatar( $args ) {
    unset( $args );
    return '';
}
function get_userdata( $user_id ) {
    return $GLOBALS['test_users'][ (int) $user_id ] ?? false;
}
function iarf_user_can_view_activity( $activity, $user_id ) {
    unset( $activity, $user_id );
    return true;
}
function iarf_activity_root_object( $activity ) {
    return $GLOBALS['test_root_objects'][ (int) $activity->id ] ?? $activity;
}
function buddypress() {
    return (object) [
        'activity' => (object) [
            'table_name'      => 'wp_bp_activity',
            'table_name_meta' => 'wp_bp_activity_meta',
        ],
    ];
}
function bp_activity_get( $args ) {
    if ( isset( $args['in'] ) ) {
        $ids = array_map( 'intval', (array) $args['in'] );
        return [ 'activities' => array_values( array_filter(
            $GLOBALS['test_activities'],
            static fn( $activity ) => in_array( (int) $activity->id, $ids, true )
        ) ) ];
    }
    $term = (string) ( $args['search_terms'] ?? '' );
    return [ 'activities' => array_values( array_filter(
        $GLOBALS['test_activities'],
        static fn( $activity ) => database_like( (string) $activity->content, $term )
    ) ) ];
}
function groups_get_groups( $args ) {
    $term = (string) ( $args['search_terms'] ?? '' );
    return [ 'groups' => array_values( array_filter(
        $GLOBALS['test_groups'],
        static fn( $group ) => database_like( (string) $group->name, $term )
    ) ) ];
}

class WP_Error {}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

class BP_User_Query {
    public $results = [];

    public function __construct( array $args ) {
        $term = (string) ( $args['search_terms'] ?? '' );
        foreach ( $GLOBALS['test_users'] as $user ) {
            if ( database_like( (string) $user->display_name, $term ) ) {
                $this->results[] = (object) [ 'ID' => (int) $user->ID ];
            }
        }
    }
}

/** Stands in for IARF_Meetings_Service::search_meetings(), which matches title, description and type in the database. */
class IARF_Meetings_Service {
    public function search_meetings( $group_id, $term, $limit = 40 ) {
        unset( $group_id, $limit );
        return array_values( array_filter(
            $GLOBALS['test_meetings'],
            static fn( $meeting ) => database_like( (string) $meeting['title'], (string) $term )
        ) );
    }
}

/** Answers the three activity lookups the discussion search sends to the database. */
class Database_Terms_Test_Database {
    public $prefix = 'wp_';
    public $users = 'wp_users';

    public function esc_like( $text ) {
        return (string) $text;
    }

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $likes = array_values( array_filter( $args, static fn( $arg ) => is_string( $arg ) && str_starts_with( $arg, '%' ) ) );
        return (object) [ 'query' => (string) $query, 'likes' => $likes ];
    }

    public function get_results( $prepared ) {
        if ( ! str_contains( $prepared->query, 'm.content' ) ) {
            return [];
        }
        $rows = [];
        foreach ( $GLOBALS['test_messages'] as $message ) {
            foreach ( $prepared->likes as $like ) {
                if (
                    database_like( (string) $message->content, $like )
                    || database_like( (string) $message->subject, $like )
                    || database_like( (string) $message->sender_name, $like )
                ) {
                    $rows[] = $message;
                    break;
                }
            }
        }
        return $rows;
    }

    public function get_col( $prepared ) {
        if ( ! str_contains( $prepared->query, 'c.content' ) ) {
            return [];
        }
        $ids = [];
        foreach ( $GLOBALS['test_activities'] as $activity ) {
            if ( ( $activity->type ?? '' ) !== 'activity_comment' ) {
                continue;
            }
            foreach ( $prepared->likes as $like ) {
                if ( database_like( (string) $activity->content, $like ) ) {
                    $ids[] = (int) $activity->id;
                    break;
                }
            }
        }
        return $ids;
    }
}

$GLOBALS['wpdb'] = new Database_Terms_Test_Database();

$base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require $base . '/plain-text.php';
require $base . '/services/class-search-query.php';
require $base . '/services/class-search-access-context.php';
require $base . '/services/class-search-result.php';
require $base . '/services/class-search-provider.php';
require $base . '/services/class-search-provider-base.php';
require $base . '/services/class-search-provider-members.php';
require $base . '/services/class-search-provider-groups.php';
require $base . '/services/class-search-provider-meetings.php';
require $base . '/services/class-search-provider-messages.php';
require $base . '/services/class-search-provider-activity.php';

function database_terms_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['database_terms_passes'] = $passes;
}

/** @return int[] */
function database_terms_ids( array $results ): array {
    $ids = array_map( 'intval', array_column( $results, 'id' ) );
    sort( $ids );
    return $ids;
}

$GLOBALS['test_users'] = [
    1 => (object) [ 'ID' => 1, 'display_name' => 'Łukasz Kowalski', 'user_nicename' => 'lukasz-kowalski', 'spam' => 0, 'deleted' => 0 ],
    2 => (object) [ 'ID' => 2, 'display_name' => 'Lukasz Nowak', 'user_nicename' => 'lukasz-nowak', 'spam' => 0, 'deleted' => 0 ],
    3 => (object) [ 'ID' => 3, 'display_name' => 'Weiß Peter', 'user_nicename' => 'weiss-peter', 'spam' => 0, 'deleted' => 0 ],
    4 => (object) [ 'ID' => 4, 'display_name' => 'Müller Anna', 'user_nicename' => 'muller-anna', 'spam' => 0, 'deleted' => 0 ],
];
$context = IARF_Search_Access_Context::current();
$members = new IARF_Search_Provider_Members();

database_terms_assert(
    database_terms_ids( $members->search( IARF_Search_Query::from_values( [ 'term' => 'Łukasz' ] ), $context ) ) === [ 1, 2 ],
    'a typed Łukasz finds Łukasz names and plain Lukasz names alike'
);
database_terms_assert(
    database_terms_ids( $members->search( IARF_Search_Query::from_values( [ 'term' => 'Weiß' ] ), $context ) ) === [ 3 ],
    'a typed Weiß finds the member whose name keeps its ß'
);
$GLOBALS['test_locale'] = 'de_DE';
database_terms_assert(
    database_terms_ids( $members->search( IARF_Search_Query::from_values( [ 'term' => 'Müller' ] ), $context ) ) === [ 4 ],
    'on a German site a typed Müller finds the member whose name has the umlaut'
);
$GLOBALS['test_locale'] = 'en_US';

$GLOBALS['test_groups'] = [
    (object) [ 'id' => 5, 'name' => 'Łódź Youth Group', 'description' => 'Weekly meetings', 'status' => 'public', 'slug' => 'lodz-youth', 'total_member_count' => 12 ],
];
$groups = new IARF_Search_Provider_Groups();
database_terms_assert(
    database_terms_ids( $groups->search( IARF_Search_Query::from_values( [ 'term' => 'Łódź' ] ), $context ) ) === [ 5 ],
    'a group whose name has ł and ó is found by the word as typed'
);

$lighthouse = (object) [ 'id' => 9, 'slug' => 'lighthouse' ];
$GLOBALS['test_meetings'] = [
    [ 'id' => 31, 'title' => 'Łódź workshop', 'description' => '', 'type_name' => '', 'status' => 'scheduled', 'timezone' => 'Europe/Warsaw', 'start_at' => '2026-12-28 18:00:00' ],
];
$meetings = new IARF_Search_Provider_Meetings();
database_terms_assert(
    database_terms_ids( $meetings->search( IARF_Search_Query::from_values( [ 'term' => 'Łódź', 'scope' => 'group', 'group_id' => 9 ] ), $context, $lighthouse ) ) === [ 31 ],
    'a meeting whose title has ł is found by the word as typed'
);

$GLOBALS['test_messages'] = [
    (object) [ 'id' => 11, 'thread_id' => 7, 'content' => 'Spotkanie w Łodzi w piątek', 'created_at' => '2026-12-20 10:00:00', 'sender_id' => 3, 'subject' => 'Projekt', 'sender_name' => 'Ana' ],
    (object) [ 'id' => 12, 'thread_id' => 7, 'content' => 'Spotkanie w Lodzi w piątek', 'created_at' => '2026-12-20 11:00:00', 'sender_id' => 3, 'subject' => 'Projekt', 'sender_name' => 'Ana' ],
];
$messages = new IARF_Search_Provider_Messages();
database_terms_assert(
    database_terms_ids( $messages->search( IARF_Search_Query::from_values( [ 'term' => 'Łodzi' ] ), $context ) ) === [ 11, 12 ],
    'a message written with ł and one written with l are both found by the word as typed'
);

$GLOBALS['test_root_objects'] = [
    1200 => (object) [ 'id' => 1200, 'item_id' => 9, 'type' => 'activity_update', 'action' => 'Lighthouse discussion', 'content' => 'Welcome to the lighthouse group' ],
];
$GLOBALS['test_activities'] = [
    (object) [ 'id' => 1200, 'item_id' => 9, 'type' => 'activity_update', 'action' => 'Lighthouse discussion', 'content' => 'Welcome to the lighthouse group', 'user_id' => 3, 'date_recorded' => '2026-12-20 09:00:00' ],
    (object) [ 'id' => 1201, 'item_id' => 1200, 'type' => 'activity_comment', 'action' => 'Reply', 'content' => 'Lighthouse Łódź reply', 'user_id' => 3, 'date_recorded' => '2026-12-20 10:00:00' ],
];
$GLOBALS['test_root_objects'][1201] = $GLOBALS['test_root_objects'][1200];
$activity = new IARF_Search_Provider_Activity();
database_terms_assert(
    database_terms_ids( $activity->search( IARF_Search_Query::from_values( [ 'term' => 'Łódź', 'scope' => 'group', 'group_id' => 9 ] ), $context, $lighthouse ) ) === [ 1201 ],
    'a reply in a group discussion that has ł is found by the word as typed'
);

echo 'Database term tests passed (' . (int) $GLOBALS['database_terms_passes'] . " assertions).\n";
