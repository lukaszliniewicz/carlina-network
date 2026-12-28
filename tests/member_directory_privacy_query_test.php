<?php

declare(strict_types=1);

require_once __DIR__ . '/fixture-cli-case.php';
global $argv;
$privacy_mode = iarf_test_fixture_case(
	array_slice( $argv, 1 ),
	'canonical',
	array( 'canonical', 'no_visibility_api' )
);

define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['privacy_current_user'] = 7;
$GLOBALS['privacy_manage_options'] = false;
$GLOBALS['privacy_filter_callbacks'] = [];
$GLOBALS['privacy_filter_id'] = 0;
$GLOBALS['privacy_admin_ids'] = [ 99 ];
$GLOBALS['privacy_all_user_ids'] = range( 1, 331 );
$GLOBALS['privacy_approval_ids'] = [ 9 ];
$GLOBALS['privacy_wp_user_queries'] = [];
$GLOBALS['privacy_hidden_calls'] = [];
$GLOBALS['privacy_meta_reads'] = [];
$GLOBALS['privacy_meta_prime_calls'] = 0;
$GLOBALS['privacy_meta_primed'] = [];
$GLOBALS['privacy_friend_pairs'] = [ '3:7' => true ];
$GLOBALS['privacy_field_meta'] = [
    13 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
    14 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
    15 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
    16 => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'disabled' ],
    17 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    18 => [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'disabled' ],
    19 => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ],
    20 => [ 'default_visibility' => '', 'allow_custom_visibility' => 'allowed' ],
    27 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
];
$GLOBALS['privacy_visibility_rows'] = [];
foreach ( [
    2 => [ 17 => 'friends' ],
    3 => [ 17 => 'friends' ],
    4 => [ 15 => 'adminsonly' ], // Ignored: field 15 disallows custom visibility.
    5 => [ 17 => 'public' ],
    8 => [ 17 => 'adminsonly' ],
] as $owner_id => $levels ) {
    $GLOBALS['privacy_visibility_rows'][] = (object) [ 'user_id' => $owner_id, 'meta_value' => serialize( $levels ) ];
}
for ( $owner_id = 20; $owner_id <= 28; $owner_id++ ) {
    $GLOBALS['privacy_visibility_rows'][] = (object) [ 'user_id' => $owner_id, 'meta_value' => serialize( [ 17 => 'adminsonly' ] ) ];
}

final class MemberPrivacyWpdb {
    public string $last_error = '';
    public bool $fail_levels = false;
    public bool $fail_users = false;
    public string $usermeta = 'wp_usermeta';
    public int $visibility_queries = 0;
    public array $prepared_args = [];
    public array $visibility_prepared_args = [];
    private array $last_args = [];

    public function prepare( $query, ...$args ) {
        $this->last_args = $args;
        if ( false !== strpos( (string) $query, 'usermeta' ) && 'bp_xprofile_visibility_levels' === ( $args[0] ?? null ) ) {
            $this->visibility_prepared_args[] = $args;
            return str_replace( '%s', "'" . addslashes( (string) ( $args[0] ?? '' ) ) . "'", (string) $query );
        } else {
            $this->prepared_args[] = $args;
        }
        return (string) $query;
    }

    public function get_var( $query ) {
        $map = [
            'Country' => 15,
            'IARF Chapter' => 17,
            'Chapter' => 17,
            'IARF Member Organisation' => 27,
            'Member Organisation' => 27,
            'Organisation' => 27,
            'Function' => 14,
            'Biography' => 13,
            'Bio' => 13,
        ];
        foreach ( $this->last_args as $arg ) {
            if ( isset( $map[ $arg ] ) ) return $map[ $arg ];
        }
        return null;
    }

    public function get_results( $query ) {
        if ( false !== strpos( (string) $query, 'parent_id = 0' ) ) {
            $rows = [];
            foreach ( $GLOBALS['privacy_field_meta'] as $field_id => $meta ) {
                foreach ( $meta as $key => $value ) $rows[] = (object) [ 'id' => $field_id, 'type' => $GLOBALS['privacy_field_types'][ $field_id ] ?? 'textbox', 'meta_key' => $key, 'meta_value' => $value ];
            }
            return $rows;
        }
        $this->visibility_queries++;
        // As the real class: a failed query notes its error and comes back empty.
        $this->last_error = $this->fail_levels ? 'Synthetic failure' : '';
        if ( $this->fail_levels ) return [];
        if ( false === strpos( (string) $query, 'bp_xprofile_visibility_levels' ) ) return [];
        return $GLOBALS['privacy_visibility_rows'];
    }
}
$GLOBALS['wpdb'] = new MemberPrivacyWpdb();

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ][] = [ $callback, $accepted_args ];
    $GLOBALS['privacy_filter_id']++;
    $GLOBALS['wp_filter'][ $hook ] ??= (object) [ 'callbacks' => [] ];
    $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ 'cb' . $GLOBALS['privacy_filter_id'] ] = [
        'function' => $callback,
        'accepted_args' => $accepted_args,
    ];
    return true;
}
function has_filter( $hook, $callback = false ) {
    if ( empty( $GLOBALS['privacy_filter_callbacks'][ $hook ] ) ) return false;
    $priorities = array_keys( $GLOBALS['privacy_filter_callbacks'][ $hook ] );
    sort( $priorities );
    if ( false === $callback ) return reset( $priorities );
    foreach ( $priorities as $priority ) {
        foreach ( $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] as [ $registered_callback ] ) {
            if ( $registered_callback === $callback ) return $priority;
        }
    }
    return false;
}
function apply_filters( $hook, $value, ...$args ) {
    if ( empty( $GLOBALS['privacy_filter_callbacks'][ $hook ] ) ) return $value;
    $priorities = array_keys( $GLOBALS['privacy_filter_callbacks'][ $hook ] );
    sort( $priorities );
    foreach ( $priorities as $priority ) {
        foreach ( $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] as [ $callback, $accepted_args ] ) {
            $callback_args = array_slice( array_merge( [ $value ], $args ), 0, max( 1, (int) $accepted_args ) );
            $value = call_user_func_array( $callback, $callback_args );
        }
    }
    return $value;
}
function remove_filter( $hook, $callback, $priority = 10 ) {
    if ( empty( $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] ) ) return false;
    $before = count( $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] );
    $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] = array_values( array_filter(
        $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ],
        static function( $registration ) use ( $callback ) { return $registration[0] !== $callback; }
    ) );
    foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? [] as $id => $entry ) {
        if ( ( $entry['function'] ?? null ) === $callback ) {
            unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] );
        }
    }
    if ( ! $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] ) unset( $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] );
    if ( empty( $GLOBALS['privacy_filter_callbacks'][ $hook ] ) ) unset( $GLOBALS['privacy_filter_callbacks'][ $hook ] );
    return count( $GLOBALS['privacy_filter_callbacks'][ $hook ][ $priority ] ?? [] ) < $before;
}
function add_action( ...$args ) { return true; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id() { return (int) $GLOBALS['privacy_current_user']; }
function current_user_can( $capability ) {
    return 'manage_options' === $capability && ! empty( $GLOBALS['privacy_manage_options'] );
}
function iarf_user_is_site_administrator( $user_id ) {
    return in_array( (int) $user_id, $GLOBALS['privacy_admin_ids'], true );
}
function iarf_user_is_approved( $user_id ) { return 9 !== (int) $user_id; }
function bp_xprofile_get_meta( $field_id, $object_type, $meta_key ) {
    $GLOBALS['privacy_meta_reads'][] = [ (int) $field_id, $meta_key ];
    return $GLOBALS['privacy_field_meta'][ (int) $field_id ][ $meta_key ] ?? '';
}
function bp_xprofile_get_groups( $args = [] ) {
    $fields = [];
    foreach ( array_keys( $GLOBALS['privacy_field_meta'] ) as $field_id ) {
        $fields[] = (object) [ 'id' => (int) $field_id, 'name' => 'Field ' . $field_id ];
    }
    return [ (object) [ 'id' => 1, 'name' => 'Profile', 'fields' => $fields ] ];
}
function update_meta_cache( $meta_type, $object_ids ) {
    $GLOBALS['privacy_meta_prime_calls']++;
    foreach ( (array) $object_ids as $object_id ) {
        $GLOBALS['privacy_meta_primed'][ (int) $object_id ] = true;
    }
    return [];
}
function get_user_meta( $user_id, $meta_key = '', $single = false ) {
    if ( 'bp_xprofile_visibility_levels' !== $meta_key ) return '';
    $user_id = (int) $user_id;
    foreach ( $GLOBALS['privacy_visibility_rows'] as $row ) {
        if ( (int) ( $row->user_id ?? 0 ) === $user_id ) {
            return maybe_unserialize( $row->meta_value ?? '' );
        }
    }
    return '';
}
function bp_is_active( $component ) {
    return 'friends' === $component;
}
function friends_get_friend_user_ids( $user_id ) {
    $friends = [];
    foreach ( array_keys( $GLOBALS['privacy_friend_pairs'] ) as $pair ) {
        [ $owner_id, $viewer_id ] = array_map( 'intval', explode( ':', (string) $pair ) );
        if ( $viewer_id === (int) $user_id ) $friends[] = $owner_id;
    }
    return array_values( array_unique( $friends ) );
}
function bp_xprofile_fullname_field_id() {
    return 1;
}
function maybe_unserialize( $value ) {
    if ( ! is_string( $value ) ) return $value;
    $decoded = @unserialize( $value );
    return false === $decoded && 'b:0;' !== $value ? $value : $decoded;
}
function xprofile_get_field_visibility_level( $field_id, $owner_id ) {
    $field_id = (int) $field_id;
    $owner_id = (int) $owner_id;
    $field = $GLOBALS['privacy_field_meta'][ $field_id ] ?? [];
    $default = $field['default_visibility'] ?? '';
    if ( 'disabled' === ( $field['allow_custom_visibility'] ?? '' ) ) return $default;

    foreach ( $GLOBALS['privacy_visibility_rows'] as $row ) {
        if ( (int) $row->user_id !== $owner_id ) continue;
        $levels = maybe_unserialize( $row->meta_value );
        if ( is_array( $levels ) && array_key_exists( $field_id, $levels ) ) return $levels[ $field_id ];
    }
    return $default;
}
if ( 'no_visibility_api' !== $privacy_mode ) {
    function bp_xprofile_get_hidden_fields_for_user( $owner_id, $viewer_id ) {
        $owner_id = (int) $owner_id;
        $viewer_id = (int) $viewer_id;
        $GLOBALS['privacy_hidden_calls'][] = [ $owner_id, $viewer_id ];
        if ( $owner_id === $viewer_id ) return [];

        $hidden_levels = 0 === $viewer_id
            ? [ 'friends', 'loggedin', 'adminsonly' ]
            : ( isset( $GLOBALS['privacy_friend_pairs'][ $owner_id . ':' . $viewer_id ] ) ? [ 'adminsonly' ] : [ 'friends', 'adminsonly' ] );
        $hidden = [];
        foreach ( $GLOBALS['privacy_field_meta'] as $field_id => $_meta ) {
            $level = xprofile_get_field_visibility_level( $field_id, $owner_id );
            if ( '' === $level ) $level = 'adminsonly'; // Unknown policy is hidden in the canonical double.
            if ( in_array( $level, $hidden_levels, true ) ) $hidden[] = (int) $field_id;
        }
        return apply_filters( 'bp_xprofile_get_hidden_fields_for_user', $hidden, $owner_id, $viewer_id );
    }
}
function xprofile_get_field_data( $field, $owner_id ) {
    if ( ! is_numeric( $field ) ) return false;
    return 'value-' . (int) $field . '-user-' . (int) $owner_id;
}
function bp_get_user_has_avatar( $user_id ) { return true; }
function buddypress() {
    return (object) [ 'profile' => (object) [ 'table_name_fields' => 'wp_bp_xprofile_fields', 'table_name_meta' => 'wp_bp_xprofile_meta' ] ];
}

function iarf_unapproved_user_ids(): array|false {
    return array_values( array_filter( $GLOBALS['privacy_all_user_ids'], static fn( $id ) => ! iarf_user_is_approved( $id ) ) );
}

final class WP_User_Query {
    private array $args;
    public function __construct( array $args ) {
        $this->args = $args;
        $GLOBALS['privacy_wp_user_queries'][] = $args;
        // Every query starts by forgetting the last one's error.
        $GLOBALS['wpdb']->last_error = $GLOBALS['wpdb']->fail_users ? 'read failed' : '';
    }
    public function get_results() {
        if ( $GLOBALS['wpdb']->fail_users ) return [];
        if ( isset( $this->args['meta_query'] ) ) return $GLOBALS['privacy_approval_ids'];
        return $GLOBALS['privacy_all_user_ids'];
    }
}

final class MemberPrivacyRequest {
    public function __construct( private array $params = [] ) {}
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}
final class MemberPrivacyGroupRequest {
    public function get_param( $name ) { return null; }
    public function get_route(): string { return ''; }
}
final class MemberPrivacyResponse {
    public function __construct( private array $data ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ) { $this->data = $data; }
}

function member_privacy_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Member directory privacy-query test failed: {$message}\n" );
        exit( 1 );
    }
}

function member_privacy_hide_public_owner( $hidden_field_ids, $owner_id, $viewer_id ) {
    if ( 11 === (int) $owner_id ) $hidden_field_ids[] = 17;
    return array_values( array_unique( $hidden_field_ids ) );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';
function iarf_rest_is_client_request( $request ): bool { unset( $request ); return true; }
function wp_unslash( $value ) { return $value; }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-card-lines.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';
IARF_Profile_Visibility::register_hooks();

$service = IARF_Member_Query_Privacy_Service::instance();
$api = IARF_API_Enrichment::instance();

if ( 'no_visibility_api' === $privacy_mode ) {
    // Without BuddyPress's Extended Profiles no field can be checked, so a filter on one finds nobody.
    foreach ( [
        [ [ 'xprofile_query' => [ 'field' => 17, 'value' => 'Visible Chapter' ] ], [] ],
        [ [ 'xprofile_query' => [ 'field' => 15, 'value' => 'match' ] ], [] ],
        [ [], [ 'profile_fields' => [ 'chapter' => 'Visible Chapter' ] ] ],
    ] as [ $query, $parameters ] ) {
        $refused = $service->filter_member_query_args( $query, new MemberPrivacyRequest( $parameters ) );
        member_privacy_assert( [ 0 ] === ( $refused['include'] ?? null ), 'a filter found members although no field visibility can be read' );
    }
    $unfiltered = $service->filter_member_query_args( [], new MemberPrivacyRequest() );
    member_privacy_assert( ! isset( $unfiltered['include'] ), 'a list without a profile filter was emptied' );
    member_privacy_assert( in_array( 9, $unfiltered['exclude'], true ), 'a pending member was not excluded from an unfiltered list' );
} else {
    // A friendly Chapter filter and a nested native OR clause both resolve to the
    // same protected field, while preserving the native query tree.
    $filtered = $service->filter_member_query_args(
        [
            'exclude' => [ 6 ],
            'xprofile_query' => [
                'relation' => 'OR',
                [ 'field' => 17, 'value' => 'Hidden Chapter', 'compare' => '=' ],
                [ 'field' => 'IARF Chapter', 'value' => 'Visible Chapter', 'compare' => '=' ],
            ],
        ],
        new MemberPrivacyRequest( [ 'profile_fields' => [ 'chapter' => 'Visible Chapter' ] ] )
    );
    member_privacy_assert( 'AND' === $filtered['xprofile_query']['relation'], 'friendly query did not AND with native xprofile semantics' );
    member_privacy_assert( $filtered['xprofile_query'][0]['relation'] === 'OR', 'native OR group was not preserved' );
    member_privacy_assert( in_array( 2, $filtered['exclude'], true ) && in_array( 8, $filtered['exclude'], true ), 'hidden Chapter owners were not excluded before BP pagination' );
    member_privacy_assert( ! in_array( 3, $filtered['exclude'], true ), 'a visible friends-only Chapter was excluded from its friend' );
    member_privacy_assert( ! in_array( 5, $filtered['exclude'], true ), 'a public Chapter override was excluded' );
    member_privacy_assert( in_array( 9, $filtered['exclude'], true ), 'pending owner was not excluded alongside hidden-field owners' );
    member_privacy_assert( in_array( 6, $filtered['exclude'], true ), 'native excludes were dropped' );

    $native_only = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 17, 'value' => 'Hidden Chapter' ] ],
        new MemberPrivacyRequest()
    );
    $friendly_only = $service->filter_member_query_args(
        [],
        new MemberPrivacyRequest( [ 'profile_fields' => [ 'chapter' => 'Hidden Chapter' ] ] )
    );
    member_privacy_assert( in_array( 2, $native_only['exclude'], true ), 'native Chapter filter can match a hidden field' );
    member_privacy_assert( in_array( 2, $friendly_only['exclude'], true ), 'friendly Chapter filter can match a hidden field' );
    $several_answers = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'relation' => 'AND', [ 'field' => 17, 'value' => [ 'Visible Chapter', 'Hidden Chapter' ], 'compare' => 'IN' ] ] ],
        new MemberPrivacyRequest()
    );
    $multi_choice = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'relation' => 'OR', [ 'field' => 17, 'value' => [ '%s:15:"Visible Chapter";%' ], 'compare' => 'LIKE' ] ] ],
        new MemberPrivacyRequest()
    );
    member_privacy_assert( in_array( 2, $several_answers['exclude'], true ) && in_array( 2, $multi_choice['exclude'], true ), 'several or multiple-choice answers did not exclude owners hiding the field' );
    member_privacy_assert( ! in_array( 3, $several_answers['exclude'], true ) && ! in_array( 3, $multi_choice['exclude'], true ), 'friends-only answer was excluded from its friend' );

    // When the stored levels cannot be read, the filter must still not match hidden values.
    $GLOBALS['wpdb']->fail_levels = true;
    $unreadable = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 17, 'value' => 'Hidden Chapter' ] ],
        new MemberPrivacyRequest()
    );
    member_privacy_assert( in_array( 2, $unreadable['exclude'], true ), 'a failed read of the stored levels let a filter match a hidden field' );
    $GLOBALS['wpdb']->fail_users = true;
    $unreadable = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 17, 'value' => 'Hidden Chapter' ] ],
        new MemberPrivacyRequest()
    );
    member_privacy_assert( [ 0 ] === ( $unreadable['include'] ?? null ), 'with neither levels nor members readable, a filter still found somebody' );
    $GLOBALS['wpdb']->fail_users = false;
    $GLOBALS['wpdb']->fail_levels = false;
    $GLOBALS['wpdb']->last_error = '';

    // The resulting exclusion is applied before matching totals/pages are computed.
    $synthetic_matches = [ 2, 3, 5, 8, 9 ];
    $visible_matches = array_values( array_diff( $synthetic_matches, $filtered['exclude'] ) );
    $page_size = 2;
    $page_one = array_slice( $visible_matches, 0, $page_size );
    member_privacy_assert( $page_one === [ 3, 5 ], 'the first page still contains a hidden Chapter or pending owner' );
    member_privacy_assert( count( $visible_matches ) === 2, 'hidden/pending owners inflated the pre-pagination total' );

    // For 331 site accounts with public default visibility, the fast path reads
    // the visibility rows once and only checks owners with relevant hidden overrides.
    $GLOBALS['privacy_wp_user_queries'] = [];
    $GLOBALS['privacy_hidden_calls'] = [];
    $GLOBALS['privacy_meta_reads'] = [];
    $GLOBALS['privacy_meta_prime_calls'] = 0;
    $GLOBALS['privacy_meta_primed'] = [];
    $GLOBALS['wpdb']->visibility_queries = 0;
    $GLOBALS['wpdb']->prepared_args = [];
    $GLOBALS['wpdb']->visibility_prepared_args = [];
    $bounded = $service->filter_member_query_args( [], new MemberPrivacyRequest( [ 'profile_fields' => [ 'chapter' => 'Any Chapter' ] ] ) );
    $all_owner_queries = array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } );
    member_privacy_assert( 1 === $GLOBALS['wpdb']->visibility_queries, 'visibility overrides were not read in one bounded SQL query' );
    member_privacy_assert( 1 === count( $GLOBALS['wpdb']->visibility_prepared_args ) && [ 'bp_xprofile_visibility_levels' ] === $GLOBALS['wpdb']->visibility_prepared_args[0], 'visibility metadata key was not prepared' );
    member_privacy_assert( 2 === count( $GLOBALS['privacy_meta_reads'] ), 'requested field default/custom metadata was not read once each' );
    member_privacy_assert( 0 === count( $GLOBALS['privacy_hidden_calls'] ), 'batched visibility still called BuddyPress once per candidate owner' );
    member_privacy_assert( 1 === $GLOBALS['privacy_meta_prime_calls'] && 12 === count( $GLOBALS['privacy_meta_primed'] ), 'candidate levels were not primed in one read for the 12 relevant owners' );
    member_privacy_assert( 0 === count( $all_owner_queries ), 'public-default fast path queried all 331 owner IDs' );
    member_privacy_assert( in_array( 2, $bounded['exclude'], true ) && in_array( 8, $bounded['exclude'], true ), 'fast-path candidates were not checked canonically' );

    // Public and logged-in defaults stay on the fast path. A disabled custom
    // override is ignored even when stale usermeta says the field is private.
    foreach ( [ 15, 16 ] as $visible_default_field ) {
        $before_visibility_queries = $GLOBALS['wpdb']->visibility_queries;
        $before_all_owner_queries = count( array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } ) );
        $public_args = $service->filter_member_query_args(
            [ 'xprofile_query' => [ 'field' => $visible_default_field, 'value' => 'match' ] ],
            new MemberPrivacyRequest()
        );
        $after_all_owner_queries = count( array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } ) );
        member_privacy_assert( $before_all_owner_queries === $after_all_owner_queries, 'public/logged-in default triggered a site-wide owner query' );
        if ( 15 === $visible_default_field ) {
            member_privacy_assert( $before_visibility_queries === $GLOBALS['wpdb']->visibility_queries, 'disabled-only field queried visibility usermeta rows' );
        }
        member_privacy_assert( ! in_array( 4, $public_args['exclude'], true ), 'disabled field override was treated as effective' );
    }

    // Installed BuddyPress filters may hide fields without a visibility-meta row.
    // Their presence requires canonical checks across all owners for the query.
    $GLOBALS['privacy_wp_user_queries'] = [];
    $GLOBALS['privacy_hidden_calls'] = [];
    add_filter( 'bp_xprofile_get_hidden_fields_for_user', 'member_privacy_hide_public_owner', 10, 3 );
    member_privacy_assert( false !== has_filter( 'bp_xprofile_get_hidden_fields_for_user' ), 'synthetic BuddyPress filter was not registered' );
    $hook_hidden_owner = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 17, 'value' => 'hidden by extension' ] ],
        new MemberPrivacyRequest()
    );
    $hook_all_owner_queries = array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } );
    member_privacy_assert( count( $hook_all_owner_queries ) === 1, 'installed BuddyPress filter did not trigger a single site-wide candidate query' );
    member_privacy_assert( in_array( 11, $hook_hidden_owner['exclude'], true ), 'canonical filter-hidden owner without a metadata override was not excluded' );
    member_privacy_assert( in_array( [ 11, 7 ], $GLOBALS['privacy_hidden_calls'], true ), 'canonical visibility checks did not include the filter-hidden owner' );
    remove_filter( 'bp_xprofile_get_hidden_fields_for_user', 'member_privacy_hide_public_owner', 10 );

    // Friends-only/hidden or unknown defaults require the bounded site-ID query,
    // followed by canonical per-owner checks that preserve friend and self access.
    $before_friends_queries = count( array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } ) );
    $friends_default = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 18, 'value' => 'match' ] ],
        new MemberPrivacyRequest()
    );
    $friends_owner_queries = array_values( array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } ) );
    member_privacy_assert( count( $friends_owner_queries ) === $before_friends_queries + 1, 'friends-only default did not use one site-bounded candidate query' );
    member_privacy_assert( ! in_array( 3, $friends_default['exclude'], true ), 'friends-only default excluded an actual friend' );
    member_privacy_assert( ! in_array( 7, $friends_default['exclude'], true ), 'friends-only default excluded the viewer from their own profile' );
    member_privacy_assert( in_array( 2, $friends_default['exclude'], true ), 'friends-only default did not exclude a non-friend' );

    $before_unknown_default_queries = count( array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } ) );
    $unknown_default = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 20, 'value' => 'match' ] ],
        new MemberPrivacyRequest()
    );
    member_privacy_assert( ! in_array( 7, $unknown_default['exclude'], true ), 'unknown default defeated canonical self visibility' );
    member_privacy_assert(
        count( array_filter( $GLOBALS['privacy_wp_user_queries'], static function( $args ) { return ! isset( $args['meta_query'] ); } ) ) === $before_unknown_default_queries + 1,
        'unknown default did not use its own all-owner fallback'
    );

    // Unknown field labels fail closed instead of allowing a native query to match
    // a field whose visibility policy cannot be identified.
    $unknown_field = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'field' => 'Unmapped profile field', 'value' => 'match' ] ],
        new MemberPrivacyRequest()
    );
    member_privacy_assert( count( $unknown_field['exclude'] ) >= 330, 'unresolved query field did not fail closed for site owners' );

    // BuddyPress also admits value-only clauses, which could match any hidden field.
    $fieldless_query = $service->filter_member_query_args(
        [ 'xprofile_query' => [ 'relation' => 'AND', [ 'value' => 'private-only-marker', 'compare' => '=' ] ] ],
        new MemberPrivacyRequest()
    );
    member_privacy_assert( count( $fieldless_query['exclude'] ?? [] ) >= 330, 'a value-only query bypassed field visibility admission' );
}

// Site administrators bypass the ordinary-viewer visibility exclusion path.
$before_admin_queries = count( $GLOBALS['privacy_wp_user_queries'] );
$GLOBALS['privacy_current_user'] = 99;
$admin_args = $service->filter_member_query_args(
    [ 'xprofile_query' => [ 'field' => 19, 'value' => 'match' ] ],
    new MemberPrivacyRequest()
);
member_privacy_assert( count( $GLOBALS['privacy_wp_user_queries'] ) === $before_admin_queries, 'site administrator ran member visibility/approval exclusion queries' );
member_privacy_assert( ! isset( $admin_args['exclude'] ), 'site administrator query was constrained by ordinary-viewer visibility' );

// An ordinary viewer receives neither raw nor rendered values for hidden native
// fields. Missing/mismatched field IDs are removed as well.
$GLOBALS['privacy_current_user'] = 7;
$GLOBALS['privacy_hidden_calls'] = [];
$response = new MemberPrivacyResponse( [
    'id' => 2,
    'xprofile' => [
        'groups' => [
            1 => [
                'name' => 'Network profile',
                'fields' => [
                    15 => [ 'id' => 15, 'name' => 'Country', 'value' => [ 'raw' => 'NL', 'rendered' => 'Netherlands' ] ],
                    17 => [ 'id' => 17, 'name' => 'Chapter', 'value' => [ 'raw' => 'SECRET_RAW_CHAPTER', 'rendered' => 'SECRET_RENDERED_CHAPTER' ] ],
                    22 => [ 'name' => 'Missing field ID', 'value' => [ 'raw' => 'SECRET_MISSING_RAW', 'rendered' => 'SECRET_MISSING_RENDERED' ] ],
                    23 => [ 'id' => 24, 'name' => 'Mismatched field ID', 'value' => [ 'raw' => 'SECRET_MISMATCH_RAW', 'rendered' => 'SECRET_MISMATCH_RENDERED' ] ],
                ],
            ],
        ],
    ],
] );
$enriched_response = apply_filters( 'bp_rest_members_prepare_value', $response, new stdClass(), (object) [ 'ID' => 2 ] );
$enriched = $enriched_response->get_data();
member_privacy_assert( isset( $enriched['xprofile']['groups'][1]['fields'][15] ), 'public native field was removed' );
member_privacy_assert( ! isset( $enriched['xprofile']['groups'][1]['fields'][17] ), 'hidden native Chapter field was not removed' );
member_privacy_assert( ! isset( $enriched['xprofile']['groups'][1]['fields'][22] ) && ! isset( $enriched['xprofile']['groups'][1]['fields'][23] ), 'unknown/mismatched field IDs were not removed' );
member_privacy_assert( false === strpos( var_export( $enriched, true ), 'SECRET_' ), 'hidden raw/rendered field values remain in the native projection' );
member_privacy_assert( false === $enriched['iarf_extended']['chapter'], 'extended Chapter projection did not reuse native hidden-field policy' );
if ( 'no_visibility_api' !== $privacy_mode ) {
    member_privacy_assert( 1 === count( $GLOBALS['privacy_hidden_calls'] ), 'native and extended projections did not share one canonical hidden-field lookup' );
}

// Self and site-admin projections retain the native fields and extended values.
$full_projection = [
    'groups' => [
        1 => [
            'name' => 'Network profile',
            'fields' => [
                15 => [ 'id' => 15, 'name' => 'Country', 'value' => [ 'raw' => 'NL', 'rendered' => 'Netherlands' ] ],
                17 => [ 'id' => 17, 'name' => 'Chapter', 'value' => [ 'raw' => 'Private Chapter', 'rendered' => 'Private Chapter' ] ],
            ],
        ],
    ],
];
$self_response = new MemberPrivacyResponse( [ 'id' => 7, 'xprofile' => $full_projection ] );
$self_result = apply_filters( 'bp_rest_members_prepare_value', $self_response, new stdClass(), (object) [ 'ID' => 7 ] )->get_data();
member_privacy_assert( isset( $self_result['xprofile']['groups'][1]['fields'][17] ), 'self projection lost a private native field' );
member_privacy_assert( false !== $self_result['iarf_extended']['chapter'], 'self extended projection was redacted' );

$GLOBALS['privacy_current_user'] = 99;
$admin_response = new MemberPrivacyResponse( [ 'id' => 2, 'xprofile' => $full_projection ] );
$admin_result = apply_filters( 'bp_rest_members_prepare_value', $admin_response, new stdClass(), (object) [ 'ID' => 2 ] )->get_data();
member_privacy_assert( isset( $admin_result['xprofile']['groups'][1]['fields'][17] ), 'site administrator lost a private native field' );
member_privacy_assert( false !== $admin_result['iarf_extended']['chapter'], 'site administrator extended projection was redacted' );
$GLOBALS['privacy_current_user'] = 7;

// A group's member list carries the same summary and follows the same rule.
$group_member = static function( int $viewer_id ) use ( $api ): array {
    $GLOBALS['privacy_current_user'] = $viewer_id;
    $member = new MemberPrivacyResponse( [ 'id' => 2 ] );
    return $api->enrich_group_member( $member, new MemberPrivacyGroupRequest(), (object) [ 'ID' => 2 ] )->get_data()['iarf_extended'];
};
member_privacy_assert( false === $group_member( 7 )['chapter'], 'a group member list exposed a hidden Chapter' );
member_privacy_assert( false !== $group_member( 2 )['chapter'], 'a group member list hid a member\'s own Chapter from them' );
member_privacy_assert( false !== $group_member( 99 )['chapter'], 'a group member list hid a Chapter from a site administrator' );
$GLOBALS['privacy_current_user'] = 7;

if ( 'no_visibility_api' === $privacy_mode ) {
    member_privacy_assert( isset( $enriched['xprofile']['groups'][1]['fields'][15] ), 'explicitly public native field was removed in fallback mode' );
    member_privacy_assert( ! isset( $enriched['xprofile']['groups'][1]['fields'][17] ), 'non-public native field survived fallback mode' );
}

echo "Member directory privacy-query test passed ({$privacy_mode}).\n";
