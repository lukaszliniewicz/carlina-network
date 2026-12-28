<?php
/**
 * Disposable WordPress/BuddyPress doubles for the directory read tests.
 *
 * @package IARF
 */

require_once __DIR__ . '/fixture-cli-case.php';
global $argv;
$GLOBALS['dr_mode'] = iarf_test_fixture_case(
    array_slice( $argv, 1 ),
    'normal',
    array(
        'normal',
        'no_hidden',
        'no_visibility',
        'missing_status_sql',
        'missing_wp_user_query',
    )
);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['dr_viewer'] = 7;
$GLOBALS['dr_hooks'] = [];
$GLOBALS['wp_filter'] = [];
$GLOBALS['dr_wp_cache'] = [];
$GLOBALS['dr_inactive_ids'] = [ 4, 8 ];
$GLOBALS['dr_user_meta'] = [];
$GLOBALS['dr_query_error_after'] = false;
$GLOBALS['dr_reads'] = [];
$GLOBALS['dr_dispatches'] = 0;
$GLOBALS['dr_status_sql_mode'] = 'normal';
$GLOBALS['dr_status_sql_calls'] = 0;
$GLOBALS['dr_user_query_mode'] = 'normal';
$GLOBALS['dr_user_query_calls'] = [];
$GLOBALS['dr_userdata_mode'] = 'normal';
$GLOBALS['dr_cache_users'] = [];
$GLOBALS['dr_member_type_queries'] = 0;
$GLOBALS['dr_member_type_labels'] = [];
$GLOBALS['dr_avatar_checks'] = [];
$GLOBALS['dr_avatar_calls'] = [];
$GLOBALS['dr_has_avatar'] = [];
$GLOBALS['dr_media_primed'] = [];
$GLOBALS['dr_queries'] = [];
$GLOBALS['dr_uid_clauses'] = [];
$GLOBALS['dr_field_list_error'] = false;
$GLOBALS['dr_values'] = [
    15 => [ 1 => 'Alpha', 2 => 'Private', 3 => 'Pending', 4 => 'Spam', 5 => 'Individual member', 6 => 'Not a member museum', 8 => 'Alpha' ],
    16 => [ 1 => '<b>Visible biography</b>', 2 => 'SECRET BIOGRAPHY' ],
    17 => [ 1 => 'Work', 6 => 'Museum' ],
    99 => [ 1 => 'all', 2 => 'all', 3 => 'all', 4 => 'all', 5 => 'all', 6 => 'all', 8 => 'all' ],
];
$GLOBALS['dr_identity_records'] = [
    1 => [ 'display_name' => 'Alice Alpha', 'user_login' => 'alice_login', 'user_nicename' => 'alice-alpha', 'user_email' => 'emailonly88@example.org', 'user_url' => 'https://alice.example' ],
    2 => [ 'display_name' => 'Bob Club', 'user_login' => 'bobclub', 'user_nicename' => 'bob-club', 'user_email' => 'privatemail88@example.org', 'user_url' => '' ],
    3 => [ 'display_name' => 'Pending Member', 'user_login' => 'pending3', 'user_nicename' => 'pending-member', 'user_email' => 'pending@example.org', 'user_url' => '' ],
    4 => [ 'display_name' => 'Spam Account', 'user_login' => 'spam4', 'user_nicename' => 'spam-account', 'user_email' => 'spam@example.org', 'user_url' => '' ],
    5 => [ 'display_name' => 'Individual Member', 'user_login' => 'individual5', 'user_nicename' => 'individual-member', 'user_email' => 'individual@example.org', 'user_url' => '' ],
    6 => [ 'display_name' => 'North Club', 'user_login' => 'northclub', 'user_nicename' => 'north-club', 'user_email' => 'north@example.org', 'user_url' => '' ],
    8 => [ 'display_name' => 'Another Member', 'user_login' => 'another8', 'user_nicename' => 'another-member', 'user_email' => 'another@example.org', 'user_url' => '' ],
];
$GLOBALS['dr_member_types'] = [
    1 => [ 'member' ], 2 => [ 'member' ], 3 => [ 'member' ], 4 => [ 'member' ],
    5 => [ 'member' ], 6 => [ 'member' ], 8 => [ 'member' ],
];
$GLOBALS['dr_member_type_objects'] = [
    'member' => (object) [ 'name' => 'member', 'show_label' => true, 'labels' => [ 'name' => 'Members', 'singular_name' => 'Member' ] ],
    'hidden' => (object) [ 'name' => 'hidden', 'show_label' => false, 'labels' => [ 'name' => 'Hidden', 'singular_name' => 'Hidden' ] ],
];
$GLOBALS['dr_meta'] = [
    15 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    16 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    17 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    99 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
];
$GLOBALS['dr_field_types'] = [];
$GLOBALS['dr_visibility_levels'] = [ 2 => [ 15 => 'adminsonly', 16 => 'adminsonly' ] ];
$GLOBALS['dr_friends'] = [];

class WP_Error {
    public function __construct( public string $code, public string $message = '', public array $data = [] ) {}
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function dr_assert( bool $condition, string $message ): void { if ( ! $condition ) throw new RuntimeException( $message ); }
function get_current_user_id() { return $GLOBALS['dr_viewer']; }
function get_userdata( $user_id ) {
    if ( 'missing' === $GLOBALS['dr_userdata_mode'] ) return false;
    $user_id = (int) $user_id;
    $record = $GLOBALS['dr_identity_records'][ $user_id ] ?? null;
    if ( ! is_array( $record ) ) return false;
    if ( 'empty_nicename' === $GLOBALS['dr_userdata_mode'] ) $record['user_nicename'] = '';
    return (object) $record;
}
function current_user_can( $capability ) { return 99 === get_current_user_id(); }
function iarf_user_is_site_administrator( $id ) { return 99 === $id; }
function iarf_unapproved_user_ids() { return $GLOBALS['dr_unapproved'] ?? [ 3 ]; }
function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function maybe_unserialize( $value ) {
    if ( ! is_string( $value ) ) return $value;
    $decoded = @unserialize( $value );
    return false === $decoded && 'b:0;' !== $value ? $value : $decoded;
}
function dr_callback_id( $callback ) {
    return is_array( $callback )
        ? ( is_object( $callback[0] ) ? (string) spl_object_id( $callback[0] ) : (string) $callback[0] ) . ':' . $callback[1]
        : ( is_object( $callback ) ? (string) spl_object_id( $callback ) : (string) $callback );
}
function add_filter( $hook, $callback, $priority = 10, $accepted = 1 ) {
    $GLOBALS['dr_hooks'][ $hook ][ $priority ][ dr_callback_id( $callback ) ] = [ $callback, $accepted ];
    $GLOBALS['wp_filter'][ $hook ] ??= (object) [ 'callbacks' => [] ];
    $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ dr_callback_id( $callback ) ] = [ 'function' => $callback, 'accepted_args' => $accepted ];
    return true;
}
function add_action( $hook, $callback, $priority = 10, $accepted = 1 ) {
    return add_filter( $hook, $callback, $priority, $accepted );
}
function remove_filter( $hook, $callback, $priority = 10 ) {
    unset( $GLOBALS['dr_hooks'][ $hook ][ $priority ][ dr_callback_id( $callback ) ] );
    if ( isset( $GLOBALS['dr_hooks'][ $hook ][ $priority ] ) && [] === $GLOBALS['dr_hooks'][ $hook ][ $priority ] ) unset( $GLOBALS['dr_hooks'][ $hook ][ $priority ] );
    if ( isset( $GLOBALS['dr_hooks'][ $hook ] ) && [] === $GLOBALS['dr_hooks'][ $hook ] ) unset( $GLOBALS['dr_hooks'][ $hook ] );
    unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ dr_callback_id( $callback ) ] );
    if ( isset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ) && [] === $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ) unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] );
}
function has_filter( $hook, $callback = false ) {
    foreach ( $GLOBALS['dr_hooks'][ $hook ] ?? [] as $priority => $callbacks ) {
        if ( false === $callback && $callbacks ) return $priority;
        if ( false !== $callback && isset( $callbacks[ dr_callback_id( $callback ) ] ) ) return $priority;
    }
    return false;
}
function apply_filters( $hook, $value, ...$args ) {
    $groups = $GLOBALS['dr_hooks'][ $hook ] ?? [];
    ksort( $groups );
    foreach ( $groups as $callbacks ) {
        foreach ( $callbacks as [ $callback, $accepted ] ) {
            $value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
        }
    }
    return $value;
}
function apply_filters_ref_array( $hook, $args ) {
    $value = $args[0] ?? null;
    return apply_filters( $hook, $value, ...array_slice( $args, 1 ) );
}
function dr_fire_action( $hook ) {
    $groups = $GLOBALS['dr_hooks'][ $hook ] ?? [];
    ksort( $groups );
    foreach ( $groups as $callbacks ) foreach ( $callbacks as [ $callback, $accepted ] ) $callback();
}
function wp_cache_get( $key, $group = '' ) {
    return $GLOBALS['dr_wp_cache'][ $group ][ $key ] ?? false;
}
function wp_cache_set( $key, $value, $group = '' ) {
    $GLOBALS['dr_wp_cache'][ $group ][ $key ] = $value;
    return true;
}
function bp_xprofile_get_meta( $id, $kind, $key, $single = true ) {
    $value = $GLOBALS['dr_meta'][ $id ][ $key ] ?? ( 'member_type' === $key ? [] : '' );
    if ( $single ) return $value;
    return is_array( $value ) ? $value : ( '' === $value ? false : [ $value ] );
}
function bp_xprofile_get_groups( $args = [] ) {
    $fields = [];
    foreach ( array_keys( $GLOBALS['dr_meta'] ) as $field_id ) $fields[] = (object) [ 'id' => (int) $field_id, 'name' => 'Field ' . $field_id ];
    return [ (object) [ 'id' => 1, 'name' => 'Profile', 'fields' => $fields ] ];
}
function update_meta_cache( $meta_type, $object_ids ) { return []; }
function get_user_meta( $user_id, $meta_key = '', $single = false ) {
    if ( 'bp_xprofile_visibility_levels' !== $meta_key ) return '';
    return $GLOBALS['dr_visibility_levels'][ (int) $user_id ] ?? '';
}
function bp_get_user_meta( $user_id, $key, $single = false ) {
    $values = $GLOBALS['dr_user_meta'][ (int) $user_id ][ $key ] ?? '';
    return $single ? $values : ( '' === $values ? [] : [ $values ] );
}
function bp_is_active( $component ) { return 'friends' === $component; }
function friends_get_friend_user_ids( $user_id ) { return $GLOBALS['dr_friends'][ (int) $user_id ] ?? []; }
function bp_xprofile_fullname_field_id() { return 1; }
if ( 'no_hidden' !== $GLOBALS['dr_mode'] && 'no_visibility' !== $GLOBALS['dr_mode'] ) {
    function bp_xprofile_get_hidden_fields_for_user( $owner, $viewer ) {
        return apply_filters( 'bp_xprofile_get_hidden_fields_for_user', [], $owner, $viewer );
    }
}
if ( 'no_visibility' !== $GLOBALS['dr_mode'] ) {
    function xprofile_get_field_visibility_level( $id, $owner ) {
        if ( 2 === (int) $owner ) return 'adminsonly';
        if ( 1 === (int) $owner ) return 'public';
        return 'public';
    }
}
function xprofile_get_field_data( $id, $owner ) {
    $GLOBALS['dr_reads'][] = [ $id, $owner ];
    return $GLOBALS['dr_values'][ $id ][ $owner ] ?? '';
}
function buddypress() {
    return (object) [
        'profile' => (object) [
            'table_name_fields' => 'wp_bp_xprofile_fields',
            'table_name_meta' => 'wp_bp_xprofile_meta',
            'table_name_data' => 'wp_bp_xprofile_data',
        ],
        'members' => (object) [ 'id' => 'members', 'table_name_last_activity' => 'wp_bp_activity' ],
        'avatar' => (object) [ 'show_avatars' => true ],
    ];
}
if ( 'missing_status_sql' !== $GLOBALS['dr_mode'] ) {
    function bp_core_get_status_sql( $prefix = '' ) {
        $GLOBALS['dr_status_sql_calls']++;
        if ( 'throw' === $GLOBALS['dr_status_sql_mode'] ) throw new RuntimeException( 'Synthetic native status predicate failure' );
        if ( 'malformed' === $GLOBALS['dr_status_sql_mode'] ) return [ 'not SQL' ];
        return $prefix . 'user_status = 0 AND ' . $prefix . 'spam = 0 AND ' . $prefix . 'deleted = 0';
    }
}
function cache_users( $user_ids ) {
    $GLOBALS['dr_cache_users'][] = array_values( array_map( 'intval', (array) $user_ids ) );
}
function bp_get_member_type_tax_name() { return 'bp_member_type'; }
function bp_get_object_terms( $object_ids, $taxonomies, $args = [] ) {
    $GLOBALS['dr_member_type_queries']++;
    $terms = [];
    foreach ( (array) $object_ids as $id ) {
        foreach ( $GLOBALS['dr_member_types'][ (int) $id ] ?? [] as $slug ) {
            $terms[] = (object) [ 'object_id' => (int) $id, 'name' => $slug, 'slug' => $slug, 'taxonomy' => 'bp_member_type' ];
        }
    }
    return $terms;
}
function bp_get_member_type( $user_id, $single = true, $use_db = true ) {
    $types = isset( $GLOBALS['dr_member_types'][ (int) $user_id ] ) ? $GLOBALS['dr_member_types'][ (int) $user_id ] : [];
    if ( ! is_array( $types ) || [] === $types ) return false;
    return $single ? end( $types ) : array_values( $types );
}
function bp_get_member_types( $args = [], $output = 'names', $operator = 'and' ) {
    if ( 'names' === $output ) return array_keys( $GLOBALS['dr_member_type_objects'] );
    return $GLOBALS['dr_member_type_objects'];
}
function bp_activity_find_mentions( $content ) { return []; }
function bp_activity_get_user_mentionname( $user_id ) {
    $record = $GLOBALS['dr_identity_records'][ (int) $user_id ] ?? [];
    return $record['user_nicename'] ?? 'user' . (int) $user_id;
}
function bp_core_fetch_avatar( $args ) {
    $id = (int) ( $args['item_id'] ?? 0 );
    $type = (string) ( $args['type'] ?? 'thumb' );
    $GLOBALS['dr_avatar_calls'][] = [ $id, $type ];
    return 'https://example.org/avatar/' . $id . '-' . $type . '.png';
}
function bp_get_user_has_avatar( $user_id ) {
    $user_id = (int) $user_id;
    $GLOBALS['dr_avatar_checks'][] = $user_id;
    return $GLOBALS['dr_has_avatar'][ $user_id ] ?? true;
}
class IARF_User_Avatar_Media_Service {
    public static function prime_user_avatars( $user_ids, $profiles = [ 'thumb' ] ) {
        $GLOBALS['dr_media_primed'][] = [ array_values( array_map( 'intval', (array) $user_ids ) ), array_values( (array) $profiles ) ];
    }
}
if ( 'missing_wp_user_query' !== $GLOBALS['dr_mode'] ) {
    class WP_User_Query {
        private array $args;
        public function __construct( $args ) {
            $this->args = $args;
            $GLOBALS['dr_user_query_calls'][] = $args;
            if ( 'throw_constructor' === $GLOBALS['dr_user_query_mode'] ) throw new RuntimeException( 'Synthetic WP_User_Query constructor failure' );
        }
        public function get_results() {
            if ( 'throw' === $GLOBALS['dr_user_query_mode'] ) throw new RuntimeException( 'Synthetic WP_User_Query result failure' );
            if ( 'null' === $GLOBALS['dr_user_query_mode'] ) return null;
            if ( 'associative' === $GLOBALS['dr_user_query_mode'] ) return [ 'owner' => 2 ];
            if ( 'malformed_id' === $GLOBALS['dr_user_query_mode'] ) return [ '2 OR 1=1' ];
            if ( 'over_cap' === $GLOBALS['dr_user_query_mode'] ) return array_fill( 0, 10001, 2 );
            if ( 'after_error' === $GLOBALS['dr_user_query_mode'] ) {
                $GLOBALS['wpdb']->last_error = 'Synthetic identity query database failure';
                return [ 2 ];
            }
            if ( 'empty' === $GLOBALS['dr_user_query_mode'] ) return [];
            $search = $this->args['search'] ?? '';
            if ( ! is_string( $search ) || strlen( $search ) < 2 || '*' !== $search[0] || '*' !== $search[strlen( $search ) - 1] ) return [];
            $term = substr( $search, 1, -1 );
            $columns = $this->args['search_columns'] ?? [ 'display_name', 'user_login', 'user_nicename', 'user_email' ];
            $matches = [];
            foreach ( $GLOBALS['dr_identity_records'] as $id => $record ) {
                foreach ( $columns as $column ) {
                    $value = $record[ $column ] ?? null;
                    if ( is_string( $value ) && '' !== $term && false !== stripos( $value, $term ) ) {
                        $matches[] = (string) $id;
                        break;
                    }
                }
            }
            return $matches;
        }
    }
}
class WP_REST_Request {
    private array $params = [];
    public function __construct( public string $method = 'GET', public string $route = '' ) {}
    public function set_param( $key, $value ) { $this->params[ $key ] = $value; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function get_query_params() { return $this->params; }
}
class DirectoryRuntimeResponse {
    public function __construct( private $data, private array $headers = [], private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function get_headers() { return $this->headers; }
    public function get_status() { return $this->status; }
}
class DirectoryRuntimeDatabase {
    public string $users = 'wp_users';
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';
    public array $args = [];
    public string $sql = '';
    public array $pending = [];
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function prepare( $sql, ...$args ) {
        $this->pending = [ 'sql' => (string) $sql, 'args' => $args ];
        $this->sql = (string) $sql;
        $this->args = $args;
        if ( str_contains( (string) $sql, 'EXISTS (SELECT 1 FROM' ) && str_contains( (string) $sql, 'LIKE' ) ) {
            $index = 0;
            return preg_replace_callback( '/%[ds]/', static function( $match ) use ( &$index, $args ) {
                $value = $args[ $index ] ?? null;
                $index++;
                if ( '%d' === $match[0] ) return (string) (int) $value;
                return "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], (string) $value ) . "'";
            }, (string) $sql );
        }
        return (string) $sql;
    }
    public function get_results( $sql ) {
        $this->last_error = '';
        $prepared = $this->pending;
        $this->pending = [];
        $GLOBALS['dr_queries'][] = [ 'sql' => (string) $sql, 'args' => $prepared['args'] ?? [] ];
        $sql = (string) $sql;
        if ( str_contains( $sql, 'wp_bp_xprofile_meta' ) ) {
            if ( ! empty( $GLOBALS['dr_field_list_error'] ) ) {
                $this->last_error = 'Synthetic field list failure';
                return [];
            }
            $rows = [];
            foreach ( $GLOBALS['dr_meta'] as $field_id => $meta ) {
                $has_meta = false;
                foreach ( $meta as $key => $value ) {
                    $rows[] = (object) [ 'id' => (string) $field_id, 'type' => $GLOBALS['dr_field_types'][ $field_id ] ?? 'textbox', 'meta_key' => $key, 'meta_value' => $value ];
                    $has_meta = true;
                }
                if ( ! $has_meta ) $rows[] = (object) [ 'id' => (string) $field_id, 'type' => $GLOBALS['dr_field_types'][ $field_id ] ?? 'textbox', 'meta_key' => null, 'meta_value' => null ];
            }
            return $rows;
        }
        if ( str_contains( $sql, 'wp_usermeta' ) && in_array( 'bp_xprofile_visibility_levels', $prepared['args'] ?? [], true ) ) {
            $rows = [];
            foreach ( $GLOBALS['dr_visibility_levels'] as $owner => $levels ) {
                if ( is_array( $levels ) ) $rows[] = (object) [ 'user_id' => (int) $owner, 'meta_value' => $levels ];
            }
            return $rows;
        }
        $args = $prepared['args'] ?? [];
        $inactive = $GLOBALS['dr_inactive_ids'] ?? [ 4, 8 ];
        if ( str_contains( $sql, 'd.field_id IN (' ) && str_contains( $sql, 'ORDER BY d.field_id ASC' ) ) {
            $rows = [];
            foreach ( $args as $field_id ) {
                $field_id = (int) $field_id;
                foreach ( $GLOBALS['dr_values'][ $field_id ] ?? [] as $user_id => $value ) {
                    if ( in_array( (int) $user_id, $inactive, true ) ) continue;
                    if ( '' === (string) $value || ! is_string( $value ) ) continue;
                    $rows[] = (object) [ 'field_id' => $field_id, 'user_id' => (int) $user_id, 'value' => $value ];
                }
            }
            usort( $rows, static fn( $a, $b ) => [ $a->field_id, $a->value ] <=> [ $b->field_id, $b->value ] );
            return $rows;
        }
        if ( preg_match_all( '/\( d\.field_id = %d AND d\.user_id IN \(([^)]*)\) \)/', $sql, $matches ) ) {
            $rows = [];
            $offset = 0;
            foreach ( $matches[1] as $index => $list ) {
                $field_id = (int) ( $args[ $offset ] ?? 0 );
                $offset++;
                $count = substr_count( $list, '%d' );
                $owners = array_slice( $args, $offset, $count );
                $offset += $count;
                foreach ( $owners as $owner ) {
                    $owner = (int) $owner;
                    $value = $GLOBALS['dr_values'][ $field_id ][ $owner ] ?? null;
                    if ( is_string( $value ) && '' !== $value ) $rows[] = (object) [ 'field_id' => $field_id, 'user_id' => $owner, 'value' => $value ];
                }
            }
            return $rows;
        }
        if ( str_contains( $sql, '(d.field_id = %d AND d.value = %s)' ) ) {
            $rows = [];
            foreach ( array_chunk( $args, 2 ) as $pair ) {
                $field_id = (int) ( $pair[0] ?? 0 );
                $value = (string) ( $pair[1] ?? '' );
                foreach ( $GLOBALS['dr_values'][ $field_id ] ?? [] as $user_id => $stored ) {
                    if ( in_array( (int) $user_id, $inactive, true ) ) continue;
                    if ( $stored === $value ) $rows[] = (object) [ 'field_id' => $field_id, 'user_id' => (int) $user_id, 'value' => $stored ];
                }
            }
            return $rows;
        }
        return [];
    }
    public function get_col( $sql ) {
        $GLOBALS['dr_queries'][] = [ 'sql' => (string) $sql, 'args' => $this->pending['args'] ?? [] ];
        return [];
    }
    public function get_var( $sql ) { return null; }
}
$GLOBALS['wpdb'] = new DirectoryRuntimeDatabase();
class DirectoryRuntimeUser {
    public function __construct( private int $id ) {}
    public function __get( $name ) {
        if ( 'ID' === $name ) return $this->id;
        $record = $GLOBALS['dr_identity_records'][ $this->id ] ?? [];
        if ( 'display_name' === $name ) return $record['display_name'] ?? 'Member ' . $this->id;
        if ( array_key_exists( $name, $record ) ) return $record[ $name ];
        return '';
    }
}
class BP_User_Query {
    public array $query_vars;
    public array $results = [];
    public int $total_users = 0;
    public array $user_ids = [];
    public array $uid_clauses = [];
    public string $uid_table = 'wp_users';
    public string $uid_name = 'ID';
    public function __construct( $args ) {
        $this->query_vars = $args;
        $GLOBALS['dr_bp_user_query_calls'][] = $args;
        apply_filters( 'bp_pre_user_query_construct', $this );
        $sql = [ 'select' => 'SELECT u.ID as id FROM wp_users u', 'where' => [ '1=1' ], 'orderby' => '', 'order' => '', 'limit' => '' ];
        $this->uid_name = 'ID';
        $this->uid_table = 'wp_users';
        $this->uid_clauses = apply_filters( 'bp_user_query_uid_clauses', $sql, $this );
        $GLOBALS['dr_uid_clauses'][] = [ $this->uid_clauses, $this->query_vars ];
        $fails_at = $GLOBALS['dr_query_fails_at'] ?? '';
        $GLOBALS['wpdb']->last_error = 'list' === $fails_at ? 'Synthetic list failure' : '';
        apply_filters( 'bp_found_user_query', 'SELECT COUNT(u.ID) FROM wp_users u', $this );
        $GLOBALS['wpdb']->last_error = 'count' === $fails_at ? 'Synthetic count failure' : '';
        apply_filters( 'bp_wp_user_query_args', [], $this );
        $GLOBALS['wpdb']->last_error = ! empty( $GLOBALS['dr_query_error_after'] ) ? 'Synthetic member query failure' : '';
        $status_constrained = false;
        foreach ( (array) ( $this->uid_clauses['where'] ?? [] ) as $clause ) {
            if ( is_string( $clause ) && str_contains( $clause, 'IN (SELECT u.ID FROM wp_users u WHERE' ) ) $status_constrained = true;
        }
        if ( ! $status_constrained ) $status_constrained = ! empty( $GLOBALS['dr_inactive_ids'] ) ? false : true;
        $multi_clauses = [];
        foreach ( (array) ( $this->uid_clauses['where'] ?? [] ) as $clause ) {
            if ( ! is_string( $clause ) || ! str_contains( $clause, 'EXISTS (SELECT 1 FROM' ) ) continue;
            if ( ! preg_match( '/m\.field_id = (\d+)/', $clause, $field_match ) ) continue;
            $patterns = [];
            $offset = 0;
            $needle = "m.value LIKE '";
            while ( false !== ( $start = strpos( $clause, $needle, $offset ) ) ) {
                $index = $start + strlen( $needle );
                $pattern = '';
                for ( $length = strlen( $clause ); $index < $length; $index++ ) {
                    $character = $clause[ $index ];
                    if ( '\\' === $character && $index + 1 < $length ) {
                        $pattern .= $clause[ ++$index ];
                        continue;
                    }
                    if ( "'" === $character ) break;
                    $pattern .= $character;
                }
                $patterns[] = $pattern;
                $offset = $index + 1;
            }
            if ( [] !== $patterns ) $multi_clauses[ (int) $field_match[1] ] = $patterns;
        }
        $ids = [];
        foreach ( array_keys( $GLOBALS['dr_identity_records'] ) as $id ) {
            if ( $status_constrained && in_array( $id, $GLOBALS['dr_inactive_ids'] ?? [ 4, 8 ], true ) ) continue;
            if ( isset( $args['include'] ) && is_array( $args['include'] ) ) {
                if ( [ 0 ] === $args['include'] || ! in_array( $id, array_map( 'intval', $args['include'] ), true ) ) continue;
            }
            if ( isset( $args['exclude'] ) && is_array( $args['exclude'] ) && in_array( $id, array_map( 'intval', $args['exclude'] ), true ) ) continue;
            if ( ! empty( $args['member_type'] ) && ! in_array( $args['member_type'], $GLOBALS['dr_member_types'][ $id ] ?? [], true ) ) continue;
            if ( ! empty( $args['xprofile_query'] ) && ! self::matches( $args['xprofile_query'], $id ) ) continue;
            if ( ! self::matches_multi( $multi_clauses, $id ) ) continue;
            $ids[] = $id;
        }
        $type = (string) ( $args['type'] ?? 'active' );
        if ( 'alphabetical' === $type ) usort( $ids, static fn( $a, $b ) => strcmp( $GLOBALS['dr_identity_records'][ $a ]['display_name'], $GLOBALS['dr_identity_records'][ $b ]['display_name'] ) );
        elseif ( 'newest' === $type ) rsort( $ids, SORT_NUMERIC );
        $this->total_users = count( $ids );
        $page = max( 1, (int) ( $args['page'] ?? 1 ) );
        $per_page = (int) ( $args['per_page'] ?? 20 );
        $this->user_ids = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
        foreach ( $this->user_ids as $id ) $this->results[ $id ] = new DirectoryRuntimeUser( (int) $id );
    }
    private static function matches_multi( array $clauses, int $owner ): bool {
        foreach ( $clauses as $field_id => $patterns ) {
            $stored = $GLOBALS['dr_values'][ $field_id ][ $owner ] ?? null;
            if ( ! is_string( $stored ) ) return false;
            $matched = false;
            foreach ( $patterns as $pattern ) {
                $regex = '';
                for ( $i = 0, $length = strlen( $pattern ); $i < $length; $i++ ) {
                    $character = $pattern[ $i ];
                    if ( '\\' === $character && $i + 1 < $length ) {
                        $regex .= preg_quote( $pattern[ ++$i ], '/' );
                    } elseif ( '%' === $character ) {
                        $regex .= '.*';
                    } elseif ( '_' === $character ) {
                        $regex .= '.';
                    } else {
                        $regex .= preg_quote( $character, '/' );
                    }
                }
                if ( 1 === preg_match( '/^' . $regex . '$/s', $stored ) ) {
                    $matched = true;
                    break;
                }
            }
            if ( ! $matched ) return false;
        }
        return true;
    }
    private static function matches( $query, int $owner ): bool {
        if ( ! is_array( $query ) ) return true;
        if ( array_key_exists( 'field', $query ) ) {
            $value = $query['value'] ?? null;
            $stored = $GLOBALS['dr_values'][ (int) $query['field'] ][ $owner ] ?? null;
            if ( is_array( $value ) ) return in_array( $stored, $value, true );
            return $stored === $value;
        }
        $results = [];
        foreach ( $query as $key => $clause ) {
            if ( 'relation' === $key || ! is_array( $clause ) ) continue;
            $results[] = self::matches( $clause, $owner );
        }
        return 'OR' === ( $query['relation'] ?? 'AND' ) ? in_array( true, $results, true ) : ! in_array( false, $results, true );
    }
}
$dr_base = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require_once $dr_base . 'directory/class-directory-configuration.php';
require_once $dr_base . 'directory/class-directory-schema.php';
require_once $dr_base . 'directory/class-directory-member-query.php';
require_once $dr_base . 'directory/class-directory-member-values.php';
require_once $dr_base . 'directory/class-directory-field-options.php';
require_once $dr_base . 'directory/class-directory-service.php';
function iarf_rest_is_client_request( $request ) { unset( $request ); return true; }
require_once $dr_base . 'services/class-member-query-privacy-service.php';
IARF_Member_Query_Privacy_Service::instance();
IARF_Profile_Visibility::register_hooks();
function dr_field( string $key = 'community.region', int $id = 15, ?string $role = null ): array {
    return [
        'field_key' => $key,
        'source' => [ 'provider' => 'buddypress', 'field_id' => $id ],
        'semantic_role' => $role,
        'name' => 'Region',
        'kind' => 'single_choice',
        'policy' => [ 'enabled' => true, 'archived' => false ],
        'visibility' => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
        'member_types' => [],
        'choices' => [ [ 'value' => 'Alpha', 'label' => 'Declared Alpha' ], [ 'value' => 'Individual member', 'label' => 'Individual' ] ],
    ];
}
function dr_composition( string $key = 'community.region' ): array {
    $composition = IARF_Directory_Configuration::empty();
    $composition['filters'] = [ [ 'field_key' => $key, 'label' => '' ] ];
    $composition['details'] = [ [ 'field_key' => $key, 'label' => '', 'icon' => 'globe' ], [ 'field_key' => 'community.bio', 'label' => '', 'icon' => 'user' ] ];
    $composition['summary_field'] = 'community.bio';
    $composition['member_types'] = [ [ 'slug' => 'member', 'label' => '' ] ];
    $composition['value_rules'] = [ [ 'field_key' => $key, 'excluded_values' => [ 'Individual member' ], 'labels' => [ [ 'value' => 'Not a member museum', 'label' => 'Museum' ] ], 'badges' => [ [ 'value' => 'Individual member', 'id' => 'individual', 'label' => 'Individual', 'icon' => 'user' ] ] ] ];
    return $composition;
}
class DirectoryRuntimeCatalogue {
    public array $applicability = [];
    public function is_applicable( array $field, int $owner ): bool {
        return $this->applicability[ $field['field_key'] . ':' . $owner ] ?? true;
    }
}
class DirectoryRuntimeSettings {
    public int $reads = 0;
    public array $context;
    public function __construct( string $key = 'community.region', ?string $role = null ) {
        $bio = dr_field( 'community.bio', 16 );
        $bio['kind'] = 'textarea';
        $bio['name'] = 'Biography';
        $bio['choices'] = [];
        $this->context = [
            'snapshot' => [ 'configuration' => [ 'registration' => [ 'enabled' => false ] ], 'revision' => 'config-1' ],
            'catalogue' => [ 'fields' => [ $key => dr_field( $key, 15, $role ), 'community.bio' => $bio ], 'catalogue_revision' => 'catalogue-1' ],
            'composition' => dr_composition( $key ),
            'source' => 'configured',
            'member_types' => [ [ 'id' => 'member', 'label' => 'Registered member' ] ],
        ];
    }
    public function current() { $this->reads++; return $this->context; }
}
