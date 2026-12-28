<?php

declare(strict_types=1);

require __DIR__ . '/stubs/group_navigation_stubs.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-lms-connections.php';

// A group's Documents tab follows the Library and the group's folder. It does not wait for Drive's authorisation: the
// Drive API class is absent here, as it is when the authorisation has lapsed, and the tab stays for the page to explain.

/** The Documents tab in a group's navigation, or null when the group has none. */
function group_documents_tab( int $group_id ): ?array {
    $response = new Group_Page_Navigation_Test_Response( [ 'id' => $group_id ] );
    $data     = IARF_API_Enrichment::instance()->enrich_group( $response, new Group_Page_Navigation_Test_Request(), (object) [ 'id' => $group_id ] )->get_data();
    $tabs     = array_values( array_filter( $data['nav_items'], static fn( $item ): bool => 'documents' === $item['slug'] ) );
    return $tabs[0] ?? null;
}

// Each group is read once, so the enrichment's per-process meta cache never answers for another case.
$GLOBALS['group_page_navigation_groupmeta'] = [
    10 => [ 'iarf_gdrive_folder_id' => 'folder-10' ],
    12 => [],
    13 => [ 'iarf_gdrive_folder_id' => 'folder-13', 'iarf_docs_enabled' => '0' ],
];

group_page_navigation_assert( null === group_documents_tab( 10 ), 'a group with a folder has no Documents tab without the Library' );

require __DIR__ . '/stubs/free_library_stub.php';

group_page_navigation_assert( null !== group_documents_tab( 10 ), 'a group with a folder has its Documents tab with the Library' );
group_page_navigation_assert( null === group_documents_tab( 12 ), 'a group without a folder has no Documents tab' );
group_page_navigation_assert( null === group_documents_tab( 13 ), 'a group that has switched its documents off has no Documents tab' );

echo "Group documents menu entry passed.\n";
