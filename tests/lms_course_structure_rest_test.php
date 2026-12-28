<?php
/**
 * Course sections over REST (P7): the working structure read, the structure
 * save and its dry run, heading-translation reads and writes, request plumbing
 * (query-string expected_revision, boolean coercion, the language in the path),
 * statuses, and the route/inventory/MCP metadata of every new route.
 *
 * Reuses the section service test fixture (classes and helpers only).
 *
 *   php ../tests/lms_course_structure_rest_test.php     (from frontend/)
 */

declare(strict_types=1);

define( 'IARF_SECTION_FIXTURE_ONLY', true );
require __DIR__ . '/lms_course_section_service_test.php';

$db = new Section_Service_Test_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['iarf_test_options'] = array( 'iarf_lms_course_structure_canary_course_ids' => array( 5 ) );
$db->courses[5] = array( 'id' => 5, 'title' => 'Course C', 'status' => 'published', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 3, 'published_revision_id' => 50, 'publication_state' => 'published', 'sync_state' => 'idle' );
$db->courses[6] = array( 'id' => 6, 'title' => 'Other', 'status' => 'draft', 'manager_user_id' => 7, 'instructor_id' => 7, 'access_mode' => 'members', 'requires_enrollment' => 0, 'source_language' => 'en', 'content_revision' => 1, 'published_revision_id' => 0, 'publication_state' => 'draft', 'sync_state' => 'idle' );
$titles = array( 1 => 'Foundations', 2 => 'Reading the sources', 3 => 'Ritual', 4 => 'Practice', 5 => 'Chant', 6 => 'Recap', 7 => 'Question hour' );
foreach ( $titles as $index => $title ) {
	$db->syllabus[ 10 + $index ] = array( 'id' => 10 + $index, 'course_id' => 5, 'parent_id' => 0, 'sort_order' => $index - 1, 'title' => $title, 'description' => '', 'start_date' => null, 'duration_minutes' => 60, 'publish_to_calendar' => 0, 'library_sync_mode' => 'owned' );
}
$db->languages[5] = array( 'de', 'fr' );
$service    = new IARF_LMS_Section_Service();
$controller = new IARF_LMS_Structure_Controller( $service );
as_user( 7 );

$checks = 0;
function rest_check( bool $condition, string $message ): void {
	global $checks;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
	++$checks;
}
function rest_error( $result, string $code, int $status ): bool {
	return is_wp_error( $result ) && $code === $result->get_error_code() && $status === ( $result->get_error_data()['status'] ?? null );
}
function rest_status( $response ): ?int {
	return $response instanceof WP_REST_Response ? $response->status : null;
}

// --- The working read ---------------------------------------------------------------
$read = $controller->get_structure( new WP_REST_Request( array( 'id' => 5 ) ) );
rest_check( $read instanceof WP_REST_Response && 200 === rest_status( $read ), 'the structure read is not 200' );
rest_check( array( 'course_id', 'content_revision', 'structure', 'structure_revision' ) === array_keys( $read->data ), 'the structure read keys differ: ' . json_encode( array_keys( $read->data ) ) );
rest_check( 1 === preg_match( '/\A[a-f0-9]{64}\z/', (string) $read->data['structure_revision'] ), 'the structure read carries no structure_revision token' );
rest_check( 3 === $read->data['content_revision'] && array( 'sections', 'no_meeting', 'available_at', 'empty_sections' ) === array_keys( $read->data['structure'] ), 'the working structure block keys differ' );

// --- The save, its dry run and the response shape -----------------------------------
$save = $controller->save_structure( new WP_REST_Request( array( 'id' => 5 ), array(), array(
	'sections'          => array(
		array( 'title' => 'Module 1', 'description' => 'Foundations', 'unit_ids' => array( 11, 12, 13, 14 ) ),
		array( 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ),
	),
	'no_meeting'        => array( 17 ),
	'expected_revision' => 3,
	'dry_run'           => 'true',
) ) );
rest_check( $save instanceof WP_REST_Response && 200 === rest_status( $save ) && true === $save->data['dry_run'], 'a dry run is not 200 with dry_run true' );
rest_check( array( 'structure', 'content_revision', 'checks', 'dry_run', 'structure_revision' ) === array_keys( $save->data ), 'the save response keys differ: ' . json_encode( array_keys( $save->data ) ) );
rest_check( $read->data['structure_revision'] === $save->data['structure_revision'], 'a dry run reports a different structure_revision than the read' );
rest_check( 2 === count( $save->data['structure']['sections'] ) && array( 17 ) === $save->data['structure']['no_meeting'], 'the dry-run structure differs' );
rest_check( 3 === (int) $db->courses[5]['content_revision'], 'a dry run advanced the revision' );

// A query-string expected_revision and a JSON body add up as on the page routes.
$written = $controller->save_structure( new WP_REST_Request(
	array( 'id' => 5 ),
	array( 'expected_revision' => '3' ),
	array( 'sections' => array( array( 'title' => 'Module 1', 'unit_ids' => array( 11, 12, 13, 14 ) ), array( 'title' => 'Module 2', 'unit_ids' => array( 15, 16, 17 ) ) ), 'no_meeting' => array( 17 ) )
) );
rest_check( $written instanceof WP_REST_Response && 200 === rest_status( $written ) && 4 === $written->data['content_revision'] && false === $written->data['dry_run'], 'a save with expected_revision in the query string failed' );
$module_one = $written->data['structure']['sections'][0]['id'];
$module_two = $written->data['structure']['sections'][1]['id'];

// --- Statuses over the controller ----------------------------------------------------
rest_check( rest_error( $controller->save_structure( new WP_REST_Request( array( 'id' => 5 ), array(), array( 'sections' => array() ) ) ), 'expected_revision_required', 428 ), 'a save without expected_revision is not 428' );
rest_check( rest_error( $controller->save_structure( new WP_REST_Request( array( 'id' => 5 ), array(), array( 'expected_revision' => 4 ) ) ), 'structure_sections_required', 422 ), 'a missing sections list is not 422' );
rest_check( rest_error( $controller->save_structure( new WP_REST_Request( array( 'id' => 5 ), array(), array( 'sections' => array( array( 'id' => 999, 'title' => 'x', 'unit_ids' => array() ) ), 'expected_revision' => 4 ) ) ), 'structure_section_unknown', 422 ), 'an unknown section is not 422' );
rest_check( rest_error( $controller->save_structure( new WP_REST_Request( array( 'id' => 6 ), array(), array( 'sections' => array(), 'expected_revision' => 1 ) ) ), 'course_structure_disabled', 403 ), 'the switch off is not 403 over REST (course 6 has no canary entry)' );

// --- Heading translations -------------------------------------------------------------
$listed = $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'de' ) ) );
rest_check( $listed instanceof WP_REST_Response && 200 === rest_status( $listed ), 'the heading translation read is not 200' );
rest_check( array( 'course_id', 'content_revision', 'language', 'sections', 'texts' ) === array_keys( $listed->data ), 'the heading read keys differ' );
rest_check( array() === $listed->data['texts'], 'the heading read lists no text statuses unless asked for them' );
rest_check( 'de' === $listed->data['language'] && 2 === count( $listed->data['sections'] ) && null === $listed->data['sections'][0]['title'], 'the heading read does not list every section' );
$saved = $controller->save_translations( new WP_REST_Request(
	array( 'id' => 5, 'language' => 'de' ),
	array( 'expected_revision' => (string) $db->courses[5]['content_revision'] ),
	array( 'sections' => array( array( 'id' => $module_one, 'title' => 'Modul 1', 'description' => 'Grundlagen', 'status' => 'ready' ), array( 'id' => $module_two, 'title' => null ) ) )
) );
rest_check( $saved instanceof WP_REST_Response && 200 === rest_status( $saved ), 'the heading save is not 200' );
rest_check( 'Modul 1' === $saved->data['sections'][0]['title'] && 'ready' === $saved->data['sections'][0]['status'] && null === $saved->data['sections'][1]['title'], 'the heading save response differs' );
rest_check( false === $saved->data['dry_run'] && array_key_exists( 'dry_run', $saved->data ), 'the heading save response lacks dry_run' );
// title null on a language with no row changes nothing and writes nothing.
$quiet = $controller->save_translations( new WP_REST_Request( array( 'id' => 5, 'language' => 'fr' ), array(), array( 'sections' => array( array( 'id' => $module_two, 'title' => null ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ) ) );
rest_check( $quiet instanceof WP_REST_Response && null === $quiet->data['sections'][1]['title'] && (int) $db->courses[5]['content_revision'] === $quiet->data['content_revision'], 'a no-op heading delete moved the revision' );
// Listing follows the page translations' read rule: the source language and a
// language the course no longer declares are readable, with no translations.
$source_read = $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'en' ) ) );
rest_check( $source_read instanceof WP_REST_Response && 200 === rest_status( $source_read ) && null === $source_read->data['sections'][0]['title'], 'the source language is not listable' );
rest_check( rest_error( $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => '!!' ) ) ), 'invalid_content_language', 400 ), 'an unreadable language is not 400' );
rest_check( rest_error( $controller->save_translations( new WP_REST_Request( array( 'id' => 5, 'language' => 'de' ), array(), array( 'sections' => array(), 'expected_revision' => 999 ) ) ), 'course_revision_conflict', 409 ), 'a stale heading save is not 409' );

// --- A declared reviewer lists headings in their language, and may not save ------------
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/review-v1/class-translation-review-v1.php';
$db->language_table = true;
$db->language_assignments = array(
	'5:de' => array( 'translator_user_id' => 41, 'reviewer_user_id' => 42 ),
	'5:fr' => array( 'translator_user_id' => 41, 'reviewer_user_id' => 0 ),
);
IARF_LMS_Translation_Access::reset_cache();
IARF_Translation_Review_V1::reset_request_cache();
as_user( 42 );
$reviewer_listed = $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'de' ) ) );
rest_check( $reviewer_listed instanceof WP_REST_Response && 200 === rest_status( $reviewer_listed ) && 'de' === $reviewer_listed->data['language'] && 'Modul 1' === $reviewer_listed->data['sections'][0]['title'], 'a declared reviewer cannot list their language\'s heading translations' );
rest_check( array( 'de' ) === ( new IARF_LMS_Page_Translation_Service() )->readable_translation_languages( 5, 42 ), 'a declared reviewer does not read only their reviewed language' );
rest_check( rest_error( $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'fr' ) ) ), 'forbidden', 403 ), 'a declared reviewer listed another language\'s headings' );
rest_check( rest_error( $controller->save_translations( new WP_REST_Request( array( 'id' => 5, 'language' => 'de' ), array(), array( 'sections' => array( array( 'id' => $module_one, 'title' => 'Rezensiert' ) ), 'expected_revision' => (int) $db->courses[5]['content_revision'] ) ) ), 'forbidden', 403 ), 'a declared reviewer saved a heading translation' );
// A session-scoped holder sees the source headings but not their working translations.
$GLOBALS['test_meta'][43]['iarf_translation_review_grants'] = json_encode( array( 'v' => 1, 'grants' => array( array(
	'id' => 'g000000000043', 'language' => 'de', 'role' => 'editor',
	'scope' => array( 'owner' => 'network', 'refs' => array( 'session.11' ) ),
	'expires_at' => null, 'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z',
	'granted_via' => 'person', 'assignment' => null, 'note' => '',
) ) ) );
IARF_LMS_Translation_Access::reset_cache();
IARF_Translation_Review_V1::reset_request_cache();
as_user( 43 );
rest_check( array( 'de' ) === ( new IARF_LMS_Page_Translation_Service() )->readable_translation_languages( 5, 43 ), 'a session-scoped holder does not read only their session language' );
$session_listed = $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'de' ) ) );
rest_check( $session_listed instanceof WP_REST_Response && 200 === rest_status( $session_listed ) && 'Module 1' === $session_listed->data['sections'][0]['source']['title'] && null === $session_listed->data['sections'][0]['title'], 'a session-scoped holder listed course heading translations' );
// A member with no role on the course gets nothing.
as_user( 99 );
rest_check( array() === ( new IARF_LMS_Page_Translation_Service() )->readable_translation_languages( 5, 99 ), 'a member with no course role reads a heading language' );
rest_check( rest_error( $controller->list_translations( new WP_REST_Request( array( 'id' => 5 ), array( 'language' => 'de' ) ) ), 'forbidden', 403 ), 'a member with no course role listed heading translations' );
as_user( 7 );

// --- Wiring: routes, inventory, MCP metadata -------------------------------------------
$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
$routes = (string) file_get_contents( $plugin . '/inc/lms/api/routes.php' );
$expected = array(
	array( 'GET', '/courses/(?P<id>\d+)/structure', 'get_structure', 'IARF_LMS_API_Controller::check_edit_permission' ),
	array( 'PUT', '/courses/(?P<id>\d+)/structure', 'save_structure', 'IARF_LMS_API_Controller::check_edit_permission' ),
	array( 'GET', '/courses/(?P<id>\d+)/structure/translations', 'list_translations', 'IARF_LMS_API_Controller::check_page_translation_permission' ),
	array( 'PUT', '/courses/(?P<id>\d+)/structure/translations/(?P<language>[A-Za-z0-9-]+)', 'save_translations', 'IARF_LMS_API_Controller::check_page_translation_permission' ),
);
$inventory = json_decode( (string) file_get_contents( $plugin . '/config/route-policy-inventory.json' ), true );
$by_id     = array();
foreach ( $inventory['routes'] as $entry ) $by_id[ $entry['id'] ] = $entry;
rest_check( count( $inventory['routes'] ) === $inventory['route_count'], 'route_count does not match the routes' );
foreach ( $expected as list( $method, $path, $callback, $permission ) ) {
	$permission_method = substr( $permission, (int) strrpos( $permission, '::' ) + 2 );
	$registered = "#register_rest_route\\(\\\$ns, '" . preg_quote( $path, '#' ) . "', \\[\\s*'methods' => '{$method}',\\s*'callback' => \\[" . preg_quote( '$structure_controller', '#' ) . ", '{$callback}'\\],\\s*'permission_callback' => \\[" . preg_quote( '$controller', '#' ) . ", '{$permission_method}'\\]#";
	$matched = preg_match( $registered, $routes, $match, PREG_OFFSET_CAPTURE );
	rest_check( 1 === $matched, "{$method} {$path} is not registered to {$callback} behind {$permission_method}" );
	rest_check( false !== strpos( substr( $routes, (int) $match[0][1], 700 ), "'iarf_mcp' => [" ), "{$method} {$path} lacks iarf_mcp metadata" );
}
$manifest = (string) file_get_contents( $plugin . '/inc/mcp/class-connect-manifest.php' );
rest_check( (bool) preg_match( "/'lms_syllabus' => \[\s*'GET' => \[[^\]]*'structure'[^\]]*'structure_translations'[^\]]*\].*?'PUT' => \[[^\]]*'preview_structure'[^\]]*'save_structure'[^\]]*'save_structure_translations'/s", $manifest ), 'the Connect manifest does not declare the section selectors' );

echo "LMS course structure REST: {$checks} checks passed.\n";
