<?php

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['member_filter_hooks'] = [];
$GLOBALS['member_filter_current_user'] = 0;
$GLOBALS['member_filter_manage_options'] = false;
$GLOBALS['member_filter_admin_ids'] = [ 44, 99 ];
$GLOBALS['member_filter_unapproved_ids'] = [ 4, 5, 99 ];
$GLOBALS['member_filter_user_queries'] = [];
$GLOBALS['member_filter_hidden_calls'] = [];
$GLOBALS['member_filter_visibility_sql_reads'] = 0;

final class MemberFilterWpdb {
    public string $usermeta = 'wp_usermeta';
    public function prepare( $query, ...$args ) { return (string) $query; }
    public function get_results( $query ) {
        $GLOBALS['member_filter_visibility_sql_reads']++;
        return [];
    }
}
$GLOBALS['wpdb'] = new MemberFilterWpdb();

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $hook, $callback, $priority, $accepted_args ); }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['member_filter_hooks'][ $hook ] = [ $callback, $priority, $accepted_args ];
}
function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}
function get_current_user_id() { return (int) $GLOBALS['member_filter_current_user']; }
function current_user_can( $capability ) {
    return 'manage_options' === $capability && ! empty( $GLOBALS['member_filter_manage_options'] );
}
function iarf_user_is_site_administrator( $user_id ) {
    return in_array( (int) $user_id, $GLOBALS['member_filter_admin_ids'], true );
}
function iarf_user_is_approved( $user_id ) {
    return in_array( (int) $user_id, [ 99 ], true );
}
function bp_xprofile_get_meta( $field_id, $object_type, $meta_key ) {
    if ( ! in_array( (int) $field_id, [ 7, 8, 9, 10, 12 ], true ) ) return '';
    return 'default_visibility' === $meta_key ? 'public' : 'disabled';
}
function bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id ) {
    $GLOBALS['member_filter_hidden_calls'][] = [ (int) $user_id, (int) $viewer_id ];
    return [];
}
final class WP_User_Query {
    private array $args;
    public function __construct( array $args ) {
        $this->args = $args;
        $GLOBALS['member_filter_user_queries'][] = $args;
    }
    public function get_results() {
        return $GLOBALS['member_filter_unapproved_ids'];
    }
}
function iarf_unapproved_user_ids(): array|false {
    return array_values( array_filter( $GLOBALS['member_filter_unapproved_ids'], static fn( $id ) => ! iarf_user_is_approved( $id ) ) );
}
function iarf_get_xprofile_field_id( $names ) {
    $map = [
        'Country' => 7,
        'Chapter' => 8,
        'Member Organisation' => 9,
        'Function' => 10,
    ];
    foreach ( (array) $names as $name ) {
        if ( isset( $map[ $name ] ) ) return $map[ $name ];
    }
    return 0;
}
if (!function_exists('apply_filters')) {
    function apply_filters(string $tag, $value, ...$args) { return $value; }
}

final class Member_Filter_Request {
    private array $params;
    public function __construct( array $params ) {
        $this->params = $params;
    }
    public function get_param( $name ) {
        return $this->params[ $name ] ?? null;
    }
}

function member_filter_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function iarf_rest_is_client_request( $request ): bool { unset( $request ); return true; }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';

$service = IARF_Member_Query_Privacy_Service::instance();
member_filter_assert( isset( $GLOBALS['member_filter_hooks']['bp_rest_members_collection_params'] ), 'collection parameters hook was not registered' );
member_filter_assert( isset( $GLOBALS['member_filter_hooks']['bp_rest_members_get_items_query_args'] ), 'member query hook was not registered' );

$params = $service->member_collection_params( [] );
member_filter_assert( $params['countries']['maxItems'] === 25, 'country filter is not bounded' );
member_filter_assert( $params['profile_fields']['additionalProperties'] === false, 'arbitrary profile fields are exposed' );
member_filter_assert( $service->validate_member_profile_fields( [ 'chapter' => 'Dutch Chapter' ] ), 'approved exact field was rejected' );
member_filter_assert( ! $service->validate_member_profile_fields( [ 'phone' => '+31 123' ] ), 'private profile field was accepted' );

$native = [
    'exclude' => [ 11 ],
    'xprofile_query' => [
        'relation' => 'OR',
        [ 'field' => 12, 'value' => 'one', 'compare' => '=' ],
        [ 'field' => 12, 'value' => 'two', 'compare' => '=' ],
    ],
];
$filtered = $service->filter_member_query_args(
    $native,
    new Member_Filter_Request( [
        'countries' => [ 'UA' ],
        'profile_fields' => [ 'chapter' => 'Dutch Chapter' ],
    ] )
);

member_filter_assert( $filtered['xprofile_query']['relation'] === 'AND', 'friendly filters were not ANDed with the native query' );
member_filter_assert( $filtered['xprofile_query'][0] === $native['xprofile_query'], 'native nested xprofile semantics were not preserved' );
$friendly = $filtered['xprofile_query'][1];
member_filter_assert( $friendly[0]['field'] === 7, 'country field ID was not resolved' );
member_filter_assert( $friendly[0]['value'] === [ 'UA', 'Ukraine' ], 'ISO country was not expanded to the stored Network value' );
member_filter_assert( $friendly[1] === [ 'field' => 8, 'value' => 'Dutch Chapter', 'compare' => '=' ], 'exact chapter filter is incorrect' );
member_filter_assert( $filtered['exclude'] === [ 11, 4, 5 ], 'unapproved IDs were not added while preserving native excludes and approved site administrators' );

$by_name = $service->filter_member_query_args(
    [],
    new Member_Filter_Request( [ 'countries' => [ 'ukraine' ] ] )
);
member_filter_assert(
    $by_name['xprofile_query'][0]['value'] === [ 'ukraine', 'Ukraine', 'UA' ],
    'country-name input did not retain input and add canonical name/code'
);

$empty_filters = $service->filter_member_query_args(
    [ 'exclude' => '10, 11' ],
    new Member_Filter_Request( [] )
);
member_filter_assert( $empty_filters['exclude'] === [ 10, 11, 4, 5 ], 'approval exclusion was skipped when no friendly profile filters were supplied' );
member_filter_assert( ! isset( $empty_filters['xprofile_query'] ), 'empty friendly filters changed native xprofile semantics' );

$query_count_before_admin = count( $GLOBALS['member_filter_user_queries'] );
$GLOBALS['member_filter_current_user'] = 44;
$GLOBALS['member_filter_manage_options'] = true;
$administrator_args = $service->filter_member_query_args( [ 'exclude' => [ 10 ] ], new Member_Filter_Request( [] ) );
member_filter_assert( count( $GLOBALS['member_filter_user_queries'] ) === $query_count_before_admin, 'administrator directory queries unnecessarily ran the ordinary-viewer approval filter' );
member_filter_assert( $administrator_args['exclude'] === [ 10 ], 'administrator directory queries were prevented from seeing pending users' );

echo "Member query filters test passed.\n";
