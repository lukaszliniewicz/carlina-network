<?php

declare(strict_types=1);

require __DIR__ . '/stubs/group_navigation_stubs.php';

function group_page_navigation_index( array $items ): array {
    $indexed = [];
    foreach ( $items as $item ) $indexed[ (int) $item['id'] ] = $item;
    return $indexed;
}

function group_page_navigation_revision( object $page ): string {
    return hash( 'sha256', implode( "\n", [
        (string) $page->post_title,
        (string) $page->post_content,
        (string) $page->post_parent,
        (string) $page->post_status,
        (string) get_post_meta( $page->ID, '_iarf_code_mode', true ),
        (string) get_post_meta( $page->ID, '_iarf_page_type', true ),
        (string) get_post_meta( $page->ID, '_iarf_custom_link', true ),
        (string) get_post_meta( $page->ID, '_iarf_navigation_slug', true ),
        (string) $page->post_modified_gmt,
    ] ) );
}

$service = new IARF_Group_Service();
$pages = group_page_navigation_index( $service->get_pages( 10 ) );
group_page_navigation_assert( $pages[1]['slug'] === 'duplicate' && $pages[2]['slug'] === 'duplicate-2', 'duplicate titles retain WordPress-unique post_name values' );
group_page_navigation_assert( $pages[3]['slug'] === 'page-3', 'reserved native slugs receive a stable page-ID route' );
group_page_navigation_assert( $pages[5]['slug'] === 'page-5', 'legacy empty post_name receives a stable page-ID fallback' );
group_page_navigation_assert( $pages[6]['slug'] === 'unsafe-legacy-link', 'reserved stored navigation metadata fails closed and re-resolves from post_name' );
group_page_navigation_assert( iarf_group_page_navigation_slug( (object) [ 'ID' => 99, 'post_name' => 'calendar' ] ) === 'page-99', 'virtual BuddyPress route slugs also receive an ID route' );
group_page_navigation_assert(
    iarf_group_page_navigation_slug( (object) [ 'ID' => 3, 'post_name' => 'manage' ], [ (object) [ 'ID' => 3, 'post_name' => 'manage' ], (object) [ 'ID' => 8, 'post_name' => 'page-3' ] ] ) === 'page-3-2'
    && iarf_group_page_navigation_slug( (object) [ 'ID' => 8, 'post_name' => 'page-3' ], [ (object) [ 'ID' => 3, 'post_name' => 'manage' ], (object) [ 'ID' => 8, 'post_name' => 'page-3' ] ] ) === 'page-8',
    'ID fallbacks cannot collide with a real group-page post_name'
);
group_page_navigation_assert( $pages[2]['parent_id'] === 1 && $pages[5]['parent_id'] === 4, 'flat serialization preserves arbitrary acyclic parent depth' );
group_page_navigation_assert( $pages[2]['page_type'] === 'heading' && $pages[4]['page_type'] === 'link', 'page types survive page-list serialization' );
group_page_navigation_assert( $pages[2]['custom_link'] === '' && $pages[4]['custom_link'] === '/resources' && $pages[6]['custom_link'] === '', 'page-list serialization keeps headings non-linking and rejects unsafe legacy targets' );

// WordPress permits identical post_name values under different parents for
// hierarchical post types. Creating the later page must pin the established
// route before resolving the new page into the flat group namespace.
$created_duplicate = $service->create_page( 10, [ 'title' => 'Duplicate', 'content' => '', 'parent_id' => 5 ], false );
group_page_navigation_assert( ! is_wp_error( $created_duplicate ) && (int) $created_duplicate['id'] === 7, 'cross-parent duplicate page creation succeeds' );
group_page_navigation_assert( get_post_meta( 6, '_iarf_navigation_slug', true ) === 'unsafe-legacy-link', 'managed writes repair invalid stored navigation metadata before adding routes' );
$collision_pages = group_page_navigation_index( $service->get_pages( 10 ) );
group_page_navigation_assert( $collision_pages[1]['slug'] === 'duplicate' && $collision_pages[7]['slug'] === 'page-7', 'later cross-parent duplicates retain the established route and receive an ID route' );
$reorder = $service->reorder_pages( 10, [ [ 'id' => 7, 'parent_id' => 0, 'menu_order' => 0 ] ] );
group_page_navigation_assert( ! is_wp_error( $reorder ), 'managed hierarchy changes pin the existing navigation route before moving a page' );
$GLOBALS['group_page_navigation_posts'][7]->post_title = 'Renamed duplicate branch';
$GLOBALS['group_page_navigation_posts'][7]->post_name = 'renamed-duplicate-branch';
$moved_collision_pages = group_page_navigation_index( $service->get_pages( 10 ) );
group_page_navigation_assert( $moved_collision_pages[1]['slug'] === 'duplicate' && $moved_collision_pages[7]['slug'] === 'page-7', 'collision routes remain stable across title and parent changes' );
$trashed = $service->delete_page( 7, $moved_collision_pages[7]['expected_revision'] );
group_page_navigation_assert( ! is_wp_error( $trashed ) && $trashed['status'] === 'trash', 'a pinned custom-page route can be trashed' );
$GLOBALS['group_page_navigation_posts'][7]->post_name = 'restored-page-name';
$restored = $service->restore_page( 7, group_page_navigation_revision( $GLOBALS['group_page_navigation_posts'][7] ) );
group_page_navigation_assert( ! is_wp_error( $restored ) && $restored['status'] === 'publish', 'a trashed custom page can be restored' );
$restored_pages = group_page_navigation_index( $service->get_pages( 10 ) );
group_page_navigation_assert( $restored_pages[7]['slug'] === 'page-7', 'route remains stable when a legacy page is restored into the group namespace' );

// Trashed routes remain reserved because restoration must never create a
// duplicate destination or silently change an established permalink.
$latest_before_trash = group_page_navigation_index( $service->get_pages( 10 ) );
$trashed_established = $service->delete_page( 1, $latest_before_trash[1]['expected_revision'] );
group_page_navigation_assert( ! is_wp_error( $trashed_established ), 'an established route can be moved to trash' );
$created_while_trashed = $service->create_page( 10, [ 'title' => 'Duplicate', 'content' => '', 'parent_id' => 5 ], false );
group_page_navigation_assert( ! is_wp_error( $created_while_trashed ) && (int) $created_while_trashed['id'] === 8, 'a page can be created while a colliding route is in trash' );
$restored_established = $service->restore_page( 1, group_page_navigation_revision( $GLOBALS['group_page_navigation_posts'][1] ) );
group_page_navigation_assert( ! is_wp_error( $restored_established ), 'the established route can be restored after a colliding creation' );
$trash_collision_pages = group_page_navigation_index( $service->get_pages( 10 ) );
group_page_navigation_assert( $trash_collision_pages[1]['slug'] === 'duplicate' && $trash_collision_pages[8]['slug'] === 'page-8', 'trash reserves the established route and forces the later page to an ID route' );

$response = new Group_Page_Navigation_Test_Response( [ 'id' => 10 ] );
$enriched = IARF_API_Enrichment::instance()->enrich_group( $response, new Group_Page_Navigation_Test_Request(), (object) [ 'id' => 10 ] );
$nav = group_page_navigation_index( array_values( array_filter( $enriched->get_data()['nav_items'], static fn( $item ): bool => isset( $item['id'] ) ) ) );
group_page_navigation_assert( $nav[1]['link'] === 'https://example.test/network/groups/test-group/duplicate/' && $nav[7]['link'] === 'https://example.test/network/groups/test-group/page-7/' && $nav[8]['link'] === 'https://example.test/network/groups/test-group/page-8/', 'navigation applies the same group-wide cross-parent collision resolver' );
group_page_navigation_assert( $nav[2]['page_type'] === 'heading' && $nav[2]['link'] === '', 'headings are serialized as non-destinations' );
group_page_navigation_assert( $nav[4]['page_type'] === 'link' && $nav[4]['link'] === '/resources', 'validated custom links remain custom destinations' );
group_page_navigation_assert( $nav[6]['page_type'] === 'link' && $nav[6]['link'] === '', 'unsafe legacy custom links fail closed instead of becoming destinations' );
group_page_navigation_assert( $nav[3]['slug'] === 'page-3' && $nav[5]['slug'] === 'page-5', 'navigation uses the same reserved and legacy fallback strategy' );
group_page_navigation_assert( $nav[5]['parent_id'] === 4, 'navigation retains deep parent relationships for recursive rendering' );

$update = $service->update_page( 1, [
    'title' => 'A renamed duplicate',
    'content' => '',
    'parent_id' => 0,
    'expected_revision' => $trash_collision_pages[1]['expected_revision'],
], false );
group_page_navigation_assert( ! is_wp_error( $update ) && $update['slug'] === 'duplicate', 'update responses keep the stable group-wide collision route after a title change' );

foreach ( [
    'wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php',
    'wp-content/plugins/iarf-network/inc/services/class-group-service.php',
    'wp-content/plugins/iarf-network/inc/group-custom-pages.php',
    'wp-content/plugins/iarf-network/inc/services/class-search-provider-group-pages.php',
] as $relative ) {
    $source = file_get_contents( dirname( __DIR__ ) . '/' . $relative );
    group_page_navigation_assert( $source !== false && ! str_contains( $source, 'sanitize_title( $page->post_title' ) && ! str_contains( $source, 'sanitize_title( $p->post_title' ), "{$relative} does not rebuild routes from display titles" );
}

$search_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-search-provider-group-pages.php' );
group_page_navigation_assert( str_contains( $search_source, "if ( \$page_type === 'heading' ) continue;" ), 'search excludes non-destination heading pages' );
group_page_navigation_assert( str_contains( $search_source, "if ( \$page_type === 'link' && \$custom_link === '' ) continue;" ), 'search excludes links whose legacy target fails validation' );
group_page_navigation_assert( str_contains( $search_source, 'iarf_group_page_navigation_slug( $page, $pages )' ), 'search uses the canonical group-page navigation slug with the whole group tree' );

$redirect_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-page-redirects.php' );
group_page_navigation_assert( str_contains( $redirect_source, "add_action( 'init', [ __CLASS__, 'maybe_redirect_request' ], 0 )" ) && str_contains( $redirect_source, "add_action( 'parse_request', [ __CLASS__, 'maybe_redirect_request' ], 0 )" ) && str_contains( $redirect_source, "add_action( 'template_redirect', [ __CLASS__, 'maybe_redirect_request' ], 0 )" ), 'server redirects are intercepted before BuddyPress can collapse an unknown group action, with later fallbacks' );
group_page_navigation_assert( str_contains( $redirect_source, "'post_status'      => \$published_only ? 'publish'") && str_contains( $redirect_source, "'_iarf_page_type'") && str_contains( $redirect_source, 'find_live_canonical_group_page' ), 'aliases target only exact published standard custom pages' );
group_page_navigation_assert( str_contains( $redirect_source, "'legacy'  => '/groups/'") && str_contains( $redirect_source, "'network' => '/network/groups/'" ), 'automatic aliases cover Network and safe pre-Network group paths' );
group_page_navigation_assert(
    str_contains( $redirect_source, "add_action( 'deleted_post', [ __CLASS__, 'delete_automatic_redirects_for_page' ], 10, 2 )" )
        && str_contains( $redirect_source, "[ 'page_id' => \$post_id, 'origin' => self::ORIGIN_AUTOMATIC ]" ),
    'permanent page deletion releases only that page’s automatic aliases while leaving manual redirects admin-owned'
);




/** Presence marker for the optional Library navigation fixture. */
final class Free_Library {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- The composed fixture requires this native plugin presence marker beside its existing host doubles.
$GLOBALS['group_page_navigation_library_marker'] = '1';
$GLOBALS['group_page_navigation_home']           = 'https://example.test/site';
$library_response                                = new Group_Page_Navigation_Test_Response( array( 'id' => 10 ) );
$library_enrichment                              = IARF_API_Enrichment::instance();
$library_enrichment->enrich_group( $library_response, new Group_Page_Navigation_Test_Request(), (object) array( 'id' => 10 ) );
$library_items = array_values( array_filter( $library_response->get_data()['nav_items'], static fn( $item ) => 'library' === $item['slug'] ) );
group_page_navigation_assert( 1 === count( $library_items ) && 'https://example.test/site/network/groups/test-group/library/' === $library_items[0]['link'], 'Library navigation uses the canonical application route and home subpath.' );
$GLOBALS['group_page_navigation_library_marker'] = '0';
$disabled_library_response                       = new Group_Page_Navigation_Test_Response( array( 'id' => 10 ) );
$library_enrichment->enrich_group( $disabled_library_response, new Group_Page_Navigation_Test_Request(), (object) array( 'id' => 10 ) );
group_page_navigation_assert( array() === array_values( array_filter( $disabled_library_response->get_data()['nav_items'], static fn( $item ) => 'library' === $item['slug'] ) ), 'Disabling the Library feature removes its navigation destination immediately.' );
// A private group's custom pages, their links and its forum themes are for its members. A signed-out visitor gets the
// navigation without them, and a member gets all of it.
$GLOBALS['group_page_navigation_status'][11] = 'private';
$GLOBALS['group_page_navigation_library_marker'] = '1';
$GLOBALS['group_page_navigation_current_group']  = 11;
$GLOBALS['group_page_navigation_members']    = [ [ 5, 11 ] ];
$GLOBALS['group_page_navigation_themes']     = [ 'general' => 'General discussion' ];
$GLOBALS['group_page_navigation_posts'][900] = (object) [
    'ID' => 900, 'post_type' => 'bp_group_page', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => 'Shared folder',
    'post_name' => 'shared-folder', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00',
];
$GLOBALS['group_page_navigation_meta'][900]  = [ '_bp_group_id' => 11, '_iarf_page_type' => 'link', '_iarf_custom_link' => 'https://drive.example.test/shared' ];

$GLOBALS['group_page_navigation_viewer'] = 0;
$visitor = IARF_API_Enrichment::instance()->enrich_group( new Group_Page_Navigation_Test_Response( [ 'id' => 11 ] ), new Group_Page_Navigation_Test_Request(), (object) [ 'id' => 11 ] )->get_data();
group_page_navigation_assert( [] === array_values( array_filter( $visitor['nav_items'], static fn( $item ): bool => isset( $item['id'] ) ) ), 'custom pages of a private group were listed to a signed-out visitor' );
group_page_navigation_assert( [] === $visitor['iarf_settings']['forum_themes'], 'forum themes of a private group were listed to a signed-out visitor' );
group_page_navigation_assert( ! in_array( 'library', array_column( $visitor['nav_items'], 'slug' ), true ), 'the Library tab of a private group was listed to a signed-out visitor' );

$GLOBALS['group_page_navigation_viewer'] = 5;
$member = IARF_API_Enrichment::instance()->enrich_group( new Group_Page_Navigation_Test_Response( [ 'id' => 11 ] ), new Group_Page_Navigation_Test_Request(), (object) [ 'id' => 11 ] )->get_data();
group_page_navigation_assert( [ 900 ] === array_keys( group_page_navigation_index( array_values( array_filter( $member['nav_items'], static fn( $item ): bool => isset( $item['id'] ) ) ) ) ), 'a member of a private group does not see its custom page' );
group_page_navigation_assert( $GLOBALS['group_page_navigation_themes'] === $member['iarf_settings']['forum_themes'], 'a member of a private group does not see its forum themes' );
group_page_navigation_assert( in_array( 'library', array_column( $member['nav_items'], 'slug' ), true ), 'a member of a private group does not see its Library tab' );

$GLOBALS['group_page_navigation_viewer'] = 0;
group_page_navigation_assert( ! iarf_viewer_can_access_group( groups_get_group( [ 'group_id' => 11 ] ) ) && iarf_viewer_can_access_group( groups_get_group( [ 'group_id' => 10 ] ) ), 'the group access rule keeps a private group from a signed-out visitor and opens a public group' );
$GLOBALS['group_page_navigation_viewer'] = 5;
group_page_navigation_assert( iarf_viewer_can_access_group( groups_get_group( [ 'group_id' => 11 ] ) ) && ! iarf_viewer_can_access_group( null ), 'the group access rule opens a private group to its member and refuses a missing group' );

// The classic group navigation takes its Library and custom-page tabs from the same rule.
$GLOBALS['group_page_navigation_posts'][901] = (object) [
    'ID' => 901, 'post_type' => 'bp_group_page', 'post_parent' => 0, 'menu_order' => 1, 'post_title' => 'Private notes',
    'post_name' => 'private-notes', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00',
];
$GLOBALS['group_page_navigation_meta'][901] = [ '_bp_group_id' => 11, '_iarf_page_type' => 'standard' ];
$subnav_names_for = static function ( int $viewer ): array {
    $GLOBALS['group_page_navigation_viewer'] = $viewer;
    $GLOBALS['group_page_navigation_subnav'] = [];
    ( $GLOBALS['group_page_navigation_nav'] )();
    return array_column( $GLOBALS['group_page_navigation_subnav'], 'name' );
};
group_page_navigation_assert( [] === $subnav_names_for( 0 ), 'the classic navigation shows no Library or custom-page tab of a private group to a signed-out visitor' );
group_page_navigation_assert( [ 'Library', 'Private notes' ] === $subnav_names_for( 5 ), 'the classic navigation gives a member of a private group its Library and standard custom-page tabs' );

// A directory listing (a paged list with no id or slug) carries each group's summary. Its navigation, custom pages and
// forum themes are not read for it, so a listing of several groups makes no page query. A single group read keeps them.
final class Group_Page_Navigation_Listing_Request {
    public function get_param( $name ) { return 'per_page' === $name ? '10' : ''; }
}
$GLOBALS['group_page_navigation_page_queries'] = 0;
$listed = [];
foreach ( [ 10, 11 ] as $listed_id ) {
    $listed[] = IARF_API_Enrichment::instance()->enrich_group( new Group_Page_Navigation_Test_Response( [ 'id' => $listed_id ] ), new Group_Page_Navigation_Listing_Request(), (object) [ 'id' => $listed_id ] )->get_data();
}
group_page_navigation_assert( 0 === $GLOBALS['group_page_navigation_page_queries'], 'a listing makes no custom-page query, got ' . $GLOBALS['group_page_navigation_page_queries'] );
group_page_navigation_assert( [] === $listed[0]['nav_items'] && [] === $listed[1]['nav_items'], 'a listing carries no navigation items' );
group_page_navigation_assert( [] === $listed[0]['iarf_settings']['forum_themes'], 'a listing carries no forum themes' );
group_page_navigation_assert( array_key_exists( 'parent_groups', $listed[0] ) && array_key_exists( 'subgroup_count', $listed[0] ), 'a listing keeps the hierarchy fields' );
$GLOBALS['group_page_navigation_page_queries'] = 0;
$single = IARF_API_Enrichment::instance()->enrich_group( new Group_Page_Navigation_Test_Response( [ 'id' => 10 ] ), new Group_Page_Navigation_Test_Request(), (object) [ 'id' => 10 ] )->get_data();
group_page_navigation_assert( 1 === $GLOBALS['group_page_navigation_page_queries'], 'a single group read still reads its custom pages once, got ' . $GLOBALS['group_page_navigation_page_queries'] );
group_page_navigation_assert( count( $single['nav_items'] ) > 0, 'a single group read keeps its navigation' );

echo "Group page navigation contract passed.\n";
