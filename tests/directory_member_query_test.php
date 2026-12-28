<?php
require __DIR__ . '/directory_runtime_fixture.php';

function directory_old_query_args( array $params, array $query ): array {
    $old = [
        'type' => (string) ( $params['type'] ?? '' ),
        'user_id' => null,
        'user_ids' => false,
        'xprofile_query' => [] === $query ? false : $query,
        'include' => false,
        'exclude' => false,
        'populate_extras' => true,
        'member_type' => (string) ( $params['member_type'] ?? '' ),
        'search_terms' => false,
        'per_page' => (int) ( $params['per_page'] ?? 20 ),
        'page' => (int) ( $params['page'] ?? 1 ),
    ];
    $inactive = array_values( array_unique( array_map( 'intval', $GLOBALS['dr_inactive_ids'] ) ) );
    $old['exclude'] = array_values( array_unique( array_merge( $old['exclude'] === false ? [] : $old['exclude'], $inactive ) ) );
    $search = trim( (string) ( $params['search'] ?? '' ) );
    if ( '' !== $search ) {
        $ids = IARF_Member_Identity_Search::ids( $search );
        dr_assert( ! is_wp_error( $ids ), 'Old identity search failed in fixture' );
        $old = IARF_Member_Identity_Search::constrain( $old, $ids );
    }
    $privacy = IARF_Member_Query_Privacy_Service::instance();
    return $privacy->filter_member_query_args( $old, new WP_REST_Request( 'GET', '/buddypress/v1/members' ) );
}

$query = new IARF_Directory_Member_Query();
$filter = [ 'relation' => 'AND', [ 'field' => 15, 'value' => 'Alpha', 'compare' => '=' ] ];
$cases = [
    'unfiltered' => [
        'params' => [ 'page' => 1, 'per_page' => 20, 'type' => 'active', 'search' => '', 'populate_extras' => false ],
        'query' => [],
        'viewer' => 7,
    ],
    'filtered and newest' => [
        'params' => [ 'page' => 2, 'per_page' => 5, 'type' => 'newest', 'search' => '', 'member_type' => 'member', 'populate_extras' => false ],
        'query' => $filter,
        'viewer' => 7,
    ],
    'search' => [
        'params' => [ 'page' => 1, 'per_page' => 10, 'type' => 'alphabetical', 'search' => 'lic', 'populate_extras' => false ],
        'query' => [],
        'viewer' => 7,
    ],
    'administrator' => [
        'params' => [ 'page' => 1, 'per_page' => 20, 'type' => 'active', 'search' => '', 'populate_extras' => false ],
        'query' => $filter,
        'viewer' => 99,
    ],
];
foreach ( $cases as $name => $case ) {
    $GLOBALS['dr_viewer'] = $case['viewer'];
    $old = directory_old_query_args( $case['params'], $case['query'] );
    $new = $query->arguments( $case['params'], $case['query'] );
    dr_assert( is_array( $new ), 'New query arguments failed: ' . $name );
    dr_assert( [] === array_diff( array_keys( $old ), array_keys( $new ) ) && [] === array_diff( array_keys( $new ), array_keys( $old ) ), 'Old and new argument keys differ: ' . $name );
    $inactive = array_map( 'intval', $GLOBALS['dr_inactive_ids'] );
    foreach ( $old as $key => $old_value ) {
        if ( 'populate_extras' === $key ) {
            dr_assert( true === $old_value && false === $new[ $key ], 'New query did not turn extras off: ' . $name );
            continue;
        }
        if ( 'type' === $key ) {
            dr_assert( ( 'alphabetical' === $old_value ? 'alphabetical' : '' ) === $new[ $key ], 'A type that leaves out people who never signed in was passed on: ' . $name );
            continue;
        }
        if ( 'exclude' === $key ) {
            $expected = array_values( array_diff( $old_value, $inactive ) );
            dr_assert( $expected === $new[ $key ], 'New exclusions differ beyond the removed inactive list: ' . $name );
            dr_assert( [] === array_intersect( $inactive, $new[ $key ] ), 'Inactive IDs remained in the exclusion list: ' . $name );
            continue;
        }
        dr_assert( $old_value === $new[ $key ], 'Old and new argument differ at ' . $key . ': ' . $name );
    }
}
$GLOBALS['dr_viewer'] = 7;
$GLOBALS['dr_member_types'][1] = [ 'member', 'hidden' ];
$GLOBALS['dr_has_avatar'][2] = false;
$GLOBALS['dr_avatar_checks'] = [];
$GLOBALS['dr_avatar_calls'] = [];
$result = $query->members( [ 'page' => 1, 'per_page' => 20 ], [] );
dr_assert( ! is_wp_error( $result ) && [ 'Member' ] === $result['items'][0]['member_types_display'] && [ 'member', 'hidden' ] === $result['items'][0]['member_types'], 'Hidden or excluded member type labels changed' );
dr_assert( [] === $result['items'][1]['avatar_urls'] && count( $GLOBALS['dr_avatar_checks'] ) === 4, 'Photos were not checked in one batch or no-avatar member fetched photos' );
dr_assert( count( $GLOBALS['dr_avatar_calls'] ) === 6, 'Only members with avatars should fetch full and thumb photos' );

// Everybody has a place in every order, and the same place on every page.
$last_clauses = static function (): array { return end( $GLOBALS['dr_uid_clauses'] )[0]; };
$orders = [
    'active'       => [ 'v.user_id = u.ID', 'DESC, u.ID' ],
    'newest'       => [ 'ORDER BY u.ID' ],
    'alphabetical' => [ ', u.ID' ],
];
foreach ( $orders as $type => $parts ) {
    dr_assert( ! is_wp_error( $query->members( [ 'page' => 1, 'per_page' => 20, 'type' => $type ], [] ) ), 'Order failed: ' . $type );
    foreach ( $parts as $part ) dr_assert( str_contains( $last_clauses()['orderby'], $part ), 'Order lost ' . $part . ': ' . $type );
}

// A list or a count that failed is an error, although later queries succeed.
foreach ( [ 'list', 'count' ] as $step ) {
    $GLOBALS['dr_query_fails_at'] = $step;
    dr_assert( is_wp_error( $query->members( [ 'page' => 1, 'per_page' => 20, 'type' => 'active' ], [] ) ), 'A failed ' . $step . ' was answered as a result' );
}
$GLOBALS['dr_query_fails_at'] = '';

// Not knowing whom to leave out is an error too, not an empty directory.
$GLOBALS['dr_unapproved'] = false;
dr_assert( is_wp_error( $query->members( [ 'page' => 1, 'per_page' => 20, 'type' => 'active' ], [] ) ), 'An unreadable approval list was answered as an empty directory' );
$GLOBALS['dr_unapproved'] = [ 3 ];

// A condition that cannot be applied stops the request; without it more people would show.
foreach ( [ [ 'field' => 0, 'value' => [ 'Alpha' ] ], [ 'field' => 15, 'value' => [] ], [ 'field' => 15, 'value' => [ '' ] ] ] as $broken ) {
    dr_assert( is_wp_error( $query->members( [ 'page' => 1, 'per_page' => 20 ], [ 'relation' => 'AND', $broken + [ 'compare' => 'LIKE' ] ] ) ), 'A condition was left out' );
}
echo "Directory member query test passed. Differences from old arguments: populate_extras is false instead of true; everybody is listed in every order; inactive accounts are enforced by a scoped status subquery instead of IDs in exclude.\n";
