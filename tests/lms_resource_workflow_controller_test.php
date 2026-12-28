<?php
declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );

final class WP_Error {
	private string $code;
	private string $message;
	private $data;
	public function __construct( string $code, string $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return (int) ( $GLOBALS['resource_actor'] ?? 8 ); }
function get_option( $name, $default = false ) { return $GLOBALS['resource_options'][$name] ?? $default; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function free_library_get_catalogue_url() { return $GLOBALS['resource_library_catalogue_url'] ?? null; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ): bool {
	if ( array_key_exists( $name, $GLOBALS['resource_options'] ) ) return false;
	$GLOBALS['resource_options'][$name] = $value;
	return true;
}
function update_option( $name, $value, $autoload = null ): bool { $GLOBALS['resource_options'][$name] = $value; return true; }

final class WP_REST_Response {
	private array $data;
	private int $status;
	public function __construct( array $data = [], int $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function get_data(): array { return $this->data; }
	public function get_status(): int { return $this->status; }
}

final class ResourceWorkflowRequest implements ArrayAccess {
	private array $route;
	private array $body;
	private array $query;
	public function __construct( array $route = [], array $body = [], array $query = [] ) { $this->route = $route; $this->body = $body; $this->query = $query; }
	public function get_json_params(): array { return $this->body; }
	public function get_query_params(): array { return $this->query; }
	public function get_param( $key ) { return $this->route[$key] ?? $this->body[$key] ?? $this->query[$key] ?? null; }
	public function offsetExists( $key ): bool { return array_key_exists( $key, $this->route ); }
	public function offsetGet( $key ): mixed { return $this->route[$key] ?? null; }
	public function offsetSet( $key, $value ): void { $this->route[$key] = $value; }
	public function offsetUnset( $key ): void { unset( $this->route[$key] ); }
}

final class WP_REST_Request {
	private string $method;
	private string $route;
	private array $url_params = [];
	private array $body_params = [];
	private array $headers = [];
	private string $body = '';
	public function __construct( $method = 'GET', $route = '' ) { $this->method = (string) $method; $this->route = (string) $route; }
	public function set_url_params( $params ): void { $this->url_params = (array) $params; }
	public function set_param( $key, $value ): void { $this->url_params[$key] = $value; }
	public function set_header( $key, $value ): void { $this->headers[strtolower( (string) $key )] = $value; }
	public function set_body( $body ): void { $this->body = (string) $body; }
	public function set_body_params( $params ): void { $this->body_params = (array) $params; }
	public function get_json_params(): array { return $this->body_params ?: (array) json_decode( $this->body, true ); }
	public function get_route(): string { return $this->route; }
	public function get_method(): string { return $this->method; }
	public function get_url_params(): array { return $this->url_params; }
}

final class ResourceWorkflowDatabase {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $search_rows = [];
	public bool $fail_search = false;
	public array $search_queries = array();
	public array $prepared_arguments = array();
	public bool $resource_exists = true;
	public int $content_revision = 8;
	public string $course_status = 'draft';
	public string $version_readiness = 'processing';
	public string $track_readiness = 'processing';
	public int $lock_calls = 0;
	public function prepare( $query, ...$args ): string {
		$this->prepared_arguments[] = $args;
		foreach ( $args as $argument ) {
			if ( is_string( $argument ) && 0 === strpos( $query, 'SELECT' ) && false !== strpos( $query, '%i' ) ) {
				$query = preg_replace( '/%i/', '`' . $argument . '`', $query, 1 );
				break;
			}
		}
		return (string) $query;
	}
	public function esc_like( $text ): string { return addcslashes( (string) $text, '_%\\' ); }
	public function get_results( $query ) {
		$this->last_error = '';
		if ( false !== strpos( $query, '`wp_free_library_items`' ) ) {
			$this->search_queries[] = $query;
			if ( $this->fail_search ) { $this->last_error = 'search failed'; return null; }
			return $this->search_rows;
		}
		if ( false !== strpos( $query, '`wp_iarf_lms_media_tracks`' ) ) {
			return [ (object) [
				'track_id' => 14,
				'track_readiness' => $this->track_readiness,
				'library_version_id' => 701,
				'source_readiness' => $this->version_readiness,
			] ];
		}
		$this->last_error = 'unexpected query';
		return null;
	}
	public function get_row( $query ) {
		$this->last_error = '';
		if ( false !== strpos( $query, '`wp_iarf_lms_courses`' ) ) return (object) [ 'id' => 5, 'content_revision' => $this->content_revision, 'status' => $this->course_status ];
		if ( false !== strpos( $query, '`wp_iarf_lms_attachments`' ) ) return $this->resource_exists ? (object) [ 'id' => 90 ] : null;
		if ( false !== strpos( $query, '`wp_free_library_item_versions`' ) ) return (object) [ 'id' => 701, 'readiness_status' => $this->version_readiness ];
		$this->last_error = 'unexpected query';
		return null;
	}
	public function get_var( $query ) { ++$this->lock_calls; $this->last_error = ''; return 1; }
}

final class Free_Library_Document_Resource_Service {
	public static array $calls = [];
	public static array $legacy_calls = [];
	public static array $errors = [];
	public static array $content_access = [ 11 => 'members_only', 14 => 'public' ];
	public static function describe_linkable_resource( $item_id, array $version_ids = [] ) {
		self::$calls[] = [ $item_id, $version_ids ];
		return self::$errors[$item_id] ?? [
			'item_id' => $item_id,
			'content_access' => self::$content_access[$item_id] ?? 'public',
			'versions' => [ [ 'id' => 701, 'file_type' => 'application/pdf', 'readiness_status' => 'ready', 'provider_path' => '/private/path.pdf', 'upload_url' => 'https://provider.example/token', 'locator' => 'private-locator' ] ],
		];
	}
	public static function describe_public_resource( $item_id, array $version_ids = [] ) {
		self::$legacy_calls[] = [ (int) $item_id, array_values( $version_ids ) ];
		return [ 'item_id' => (int) $item_id, 'versions' => [ [ 'id' => 701 ] ] ];
	}
}

final class Free_Library_Course_Resource_Copy_Service {
	public static array $calls = array();
	public static bool $fail = false;
	public static function describe_source( $item_id, array $pins = array() ) {
		self::$calls[] = array( $item_id, $pins, get_current_user_id() );
		if ( self::$fail ) return new WP_Error( 'private_lookup_failed', '', array( 'status' => 503 ) );
		if ( ! in_array( $item_id, array( 11, 13 ), true ) || 8 !== get_current_user_id() ) return new WP_Error( 'private_source_forbidden', '', array( 'status' => 403 ) );
		return array( 'item_id' => $item_id, 'content_access' => 'private', 'versions' => array( array( 'id' => 701, 'file_type' => 'pdf', 'provider_path' => 'secret' ) ) );
	}
	public static function stage_copy( $course_id, $resource_id, $item_id, $version_id ) { return array( 'version_id' => 999 ); }
}

final class ResourceNavigationStub {
	public array $calls = [];
	public $reader_path = '/sub/library/reader/701?reader_page=3';
	private function navigation_result( $version_id ) {
		return [
			'version_id' => $version_id,
			'availability' => 'ready',
			'reason' => 'navigation_ready',
			'reader_path' => $this->reader_path,
			'entries' => [ [
				'id' => 'toc_' . str_repeat( 'a', 24 ),
				'label' => 'Opening',
				'availability' => 'ready',
				'reason' => 'chapter_ready',
				'reader_path' => '/private/provider/nested-reader',
				'provider_path' => '/private/provider/source.epub',
				'upload_url' => 'https://provider.example/token',
				'locator' => 'private-locator',
				'target' => [ 'type' => 'pdf', 'page' => 3, 'url' => 'https://provider.example/token' ],
				'children' => [
					[
						'id' => 'toc_' . str_repeat( 'b', 24 ),
						'label' => 'Chapter two',
						'availability' => 'needs_preparation',
						'reason' => 'needs_preparation',
						'reader_path' => '/private/provider/nested-child-reader',
						'target' => [ 'type' => 'epub', 'href' => 'https://provider.example/token' ],
						'children' => [],
					],
					[
						'id' => 'toc_' . str_repeat( 'A', 24 ),
						'label' => 'Malformed metadata',
						'availability' => 'READY',
						'reason' => 'unsafe reason!',
						'children' => [],
					],
				],
			] ],
		];
	}
	public function read( $version_id, $course_id ) {
		$this->calls[] = [ 'read', $version_id, $course_id ];
		return $this->navigation_result( $version_id );
	}
	public function prepare( $version_id, $course_id ) {
		$this->calls[] = [ 'prepare', $version_id, $course_id ];
		$result = $this->navigation_result( $version_id );
		$result['status'] = 'ready';
		$result['provider_path'] = '/private/provider/path';
		return $result;
	}
	public function resolve_selection( $version_id, $entry_id, $revision, $fingerprint, $course_id ) {
		$this->calls[] = [ 'resolve_selection', $version_id, $entry_id, $revision, $fingerprint, $course_id ];
		return [ 'version_id' => $version_id, 'toc_entry_id' => $entry_id, 'toc_revision' => $revision, 'source_fingerprint' => $fingerprint, 'label' => 'Opening', 'availability' => 'ready', 'reason' => 'selection_ready', 'reader_path' => $this->reader_path, 'target' => [ 'type' => 'epub', 'href' => 'https://provider.example/token' ] ];
	}
}

final class ResourceUploadResourceControllerStub {
	public array $creates = [];
	public array $detaches = [];
	public function create_resource( $request ) {
		$this->creates[] = [ $request->get_method(), $request->get_route(), $request->get_url_params(), $request->get_json_params() ];
		return new WP_REST_Response( [ 'resource' => [ 'id' => 90 ], 'resource_id' => 90, 'content_revision' => 7 ] );
	}
	public function detach_resource( $request ) {
		$this->detaches[] = [ $request->get_method(), $request->get_route(), $request->get_url_params(), $request->get_json_params() ];
		$GLOBALS['wpdb']->content_revision = 9;
		return new WP_REST_Response( [ 'resource' => null, 'resource_id' => 90, 'content_revision' => 9 ] );
	}
}

final class ResourceUploadMediaControllerStub {
	public array $starts = [];
	public array $completes = [];
	public function start_course_media_drive_upload( $request ) {
		$body = $request->get_json_params();
		$this->starts[] = [ $request->get_method(), $request->get_route(), $request->get_url_params(), $body ];
		return new WP_REST_Response( [
			'upload_url' => 'https://upload.example/sensitive-ticket',
			'library_version_id' => 701,
			'staged_file_id' => 701,
			'content_revision' => 8,
			'media_track' => [
				'id' => 14, 'entity_type' => 'attachment', 'entity_id' => 90, 'role' => 'main', 'language_code' => 'en', 'timeline_group' => 'original',
				'sources' => [ [ 'id' => 20, 'library_version_id' => 701, 'readiness_status' => 'processing' ] ],
			],
		] );
	}
	public function complete_course_media_drive_upload( $request ) {
		$this->completes[] = [ $request->get_method(), $request->get_route(), $request->get_url_params(), $request->get_json_params() ];
		$GLOBALS['wpdb']->version_readiness = 'ready';
		$GLOBALS['wpdb']->track_readiness = 'ready';
		$GLOBALS['wpdb']->content_revision = 9;
		return new WP_REST_Response( [ 'library_version_id' => 701, 'content_revision' => 9 ] );
	}
}

final class IARF_LMS_Published_Snapshot_Reader {
	public function get_many( array $course_ids ): array {
		if ( ! empty( $GLOBALS['resource_snapshot_fail'] ) ) { $GLOBALS['wpdb']->last_error = 'snapshot unavailable'; return []; }
		if ( 'published' !== $GLOBALS['wpdb']->course_status && empty( $GLOBALS['resource_snapshot_present'] ) ) return [];
		return [ 5 => [ 'attachments' => $GLOBALS['resource_snapshot_attachments'] ?? [] ] ];
	}
}

function resource_workflow_assert( bool $condition, string $message ): void {
	if ( ! $condition ) { fwrite( STDERR, "FAIL: {$message}\n" ); exit( 1 ); }
}

// These uploads go through the Library's upload service, so the Library is declared present here.
if ( ! class_exists( 'Free_Library', false ) ) {
	require_once __DIR__ . '/stubs/free_library_stub.php';
}

require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-resource-library-controller.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-resource-workflow-controller.php';

$GLOBALS['resource_actor'] = 8;
$GLOBALS['resource_options'] = [];
$GLOBALS['resource_library_catalogue_url'] = 'https://library.example/sub/library/';
$GLOBALS['wpdb'] = new ResourceWorkflowDatabase();
Free_Library_Document_Resource_Service::$calls = [];
$GLOBALS['wpdb']->search_rows = [
	(object) [ 'id' => 11, 'title' => 'Public title', 'description' => 'Safe description', 'language_code' => 'en' ],
	(object) [ 'id' => 12, 'title' => 'Now private', 'description' => '', 'language_code' => 'fr' ],
	(object) [ 'id' => 14, 'title' => 'Listed public title', 'description' => '', 'language_code' => 'pl' ],
];
Free_Library_Document_Resource_Service::$errors = [ 12 => new WP_Error( 'private_item', 'Private.', [ 'status' => 403 ] ) ];
$permission_calls = 0;
$library = new IARF_LMS_Course_Resource_Library_Controller(
	static function( $course_id ) use ( &$permission_calls ) { ++$permission_calls; return 5 === (int) $course_id; },
	$navigation = new ResourceNavigationStub(),
	static function() { return true; }
);
$search = $library->search_library( new ResourceWorkflowRequest( [ 'id' => 5 ], [], [ 'search' => 'public title', 'per_page' => 2 ] ) );
resource_workflow_assert( $search instanceof WP_REST_Response && 2 === count( $search->get_data()['resources'] ), 'Library search returns both public and member-only candidates admitted by the canonical authority' );
$member_resource = $search->get_data()['resources'][0];
$public_resource = $search->get_data()['resources'][1];
resource_workflow_assert( 11 === $member_resource['library_item_id'] && 'members_only' === $member_resource['content_access'] && 701 === $member_resource['versions'][0]['id'], 'Library search projects the safe member-only item and version identities' );
resource_workflow_assert( 14 === $public_resource['library_item_id'] && 'public' === $public_resource['content_access'], 'Library search projects the exact public content-access enum' );
resource_workflow_assert( ! str_contains( json_encode( [ $member_resource, $public_resource ] ), 'provider_path' ) && ! str_contains( json_encode( [ $member_resource, $public_resource ] ), 'upload_url' ) && ! str_contains( json_encode( [ $member_resource, $public_resource ] ), 'private-locator' ), 'Library search removes provider locators and tickets' );
resource_workflow_assert( [ [ 11, [] ], [ 12, [] ], [ 14, [] ] ] === Free_Library_Document_Resource_Service::$calls && [] === Free_Library_Document_Resource_Service::$legacy_calls, 'Library search uses exact canonical admission calls and skips only currently unauthorized items' );

$GLOBALS['wpdb']->fail_search = true;
$failed_search = $library->search_library( new ResourceWorkflowRequest( [ 'id' => 5 ], [], [ 'search' => 'public title' ] ) );
resource_workflow_assert( is_wp_error( $failed_search ) && 503 === $failed_search->get_error_data()['status'], 'failed Library query fails closed with 503' );
$GLOBALS['wpdb']->fail_search = false;
$GLOBALS['wpdb']->search_rows = [
	(object) [ 'id' => 14, 'title' => 'First candidate', 'description' => '', 'language_code' => 'pl' ],
	(object) [ 'id' => 13, 'title' => 'Second candidate', 'description' => '', 'language_code' => 'en' ],
];
Free_Library_Document_Resource_Service::$calls = [];
Free_Library_Document_Resource_Service::$errors = [ 13 => new WP_Error( 'authority_down', 'Unavailable.', [ 'status' => 503 ] ) ];
$failed_candidate = $library->search_library( new ResourceWorkflowRequest( [ 'id' => 5 ], [], [ 'search' => 'candidate' ] ) );
resource_workflow_assert( is_wp_error( $failed_candidate ) && 503 === $failed_candidate->get_error_data()['status'] && [ [ 14, [] ], [ 13, [] ] ] === Free_Library_Document_Resource_Service::$calls, 'later Library admission failure returns no partial candidate response' );

$nav = $library->read_navigation( new ResourceWorkflowRequest( [ 'id' => 5, 'version_id' => 701 ] ) );
resource_workflow_assert( $nav instanceof WP_REST_Response && [ 'read', 701, 5 ] === $navigation->calls[0], 'navigation read delegates with exact version and course IDs' );
$nav_json = json_encode( $nav->get_data() );
resource_workflow_assert( '/sub/library/reader/701?reader_page=3' === $nav->get_data()['navigation']['reader_path'], 'PDF navigation retains the validated subpath reader page' );
$nav_entries = $nav->get_data()['navigation']['entries'];
resource_workflow_assert( 'toc_' . str_repeat( 'a', 24 ) === $nav_entries[0]['id'] && 'ready' === $nav_entries[0]['availability'] && 'chapter_ready' === $nav_entries[0]['reason'], 'navigation retains valid opaque entry identity and availability metadata' );
resource_workflow_assert( 'toc_' . str_repeat( 'b', 24 ) === $nav_entries[0]['children'][0]['id'] && 'needs_preparation' === $nav_entries[0]['children'][0]['availability'], 'navigation retains hierarchical child identities and availability' );
resource_workflow_assert( ! isset( $nav_entries[0]['children'][1]['id'] ) && ! isset( $nav_entries[0]['children'][1]['availability'] ) && ! isset( $nav_entries[0]['children'][1]['reason'] ), 'malformed opaque identity and availability metadata are omitted' );
resource_workflow_assert( ! isset( $nav_entries[0]['reader_path'] ) && ! isset( $nav_entries[0]['children'][0]['reader_path'] ) && ! str_contains( $nav_json, 'provider_path' ) && ! str_contains( $nav_json, 'upload_url' ) && ! str_contains( $nav_json, 'locator' ) && ! str_contains( $nav_json, 'provider.example' ), 'navigation preserves only the validated top-level path and redacts nested/provider locators' );
$nav_target = $nav_entries[0]['target'];
resource_workflow_assert( [ 'type' => 'pdf', 'page' => 3 ] === $nav_target && ! isset( $nav_entries[0]['children'][0]['target']['href'] ), 'PDF page target remains safe while EPUB href is omitted' );
$prepared_nav = $library->prepare_navigation( new ResourceWorkflowRequest( [ 'id' => 5, 'version_id' => 701 ], [] ) );
resource_workflow_assert( $prepared_nav instanceof WP_REST_Response && [ 'prepare', 701, 5 ] === $navigation->calls[1] && '/sub/library/reader/701?reader_page=3' === $prepared_nav->get_data()['navigation']['reader_path'], 'navigation preparation retains the hierarchical navigation and validated reader path after authoring readiness' );
$prepared_entries = $prepared_nav->get_data()['navigation']['entries'];
resource_workflow_assert( 'toc_' . str_repeat( 'b', 24 ) === $prepared_entries[0]['children'][0]['id'] && 'needs_preparation' === $prepared_entries[0]['children'][0]['availability'], 'prepared navigation retains child entry identity and availability' );
$toc_revision = str_repeat( 'b', 64 );
$fingerprint = str_repeat( 'c', 64 );
$navigation->reader_path = '/sub/library/reader/701?reader_href=Text%2Fchapter-one.xhtml%3Ffoo%3Dbar%23section&view=working_draft&lms_course_id=5';
$resolved = $library->resolve_selection( new ResourceWorkflowRequest( [ 'id' => 5, 'version_id' => 701 ], [ 'toc_entry_id' => 'toc_' . str_repeat( 'a', 24 ), 'toc_revision' => $toc_revision, 'source_fingerprint' => $fingerprint ] ) );
resource_workflow_assert( $resolved instanceof WP_REST_Response && [ 'resolve_selection', 701, 'toc_' . str_repeat( 'a', 24 ), $toc_revision, $fingerprint, 5 ] === $navigation->calls[2], 'reading-start selection delegates exact opaque identities to Library' );
resource_workflow_assert( '/sub/library/reader/701?reader_href=Text%2Fchapter-one.xhtml%3Ffoo%3Dbar%23section&view=working_draft&lms_course_id=5' === $resolved->get_data()['selection']['reader_path'], 'resolved selection retains its validated working-draft EPUB path pinned to the requested course' );
resource_workflow_assert( ! isset( $resolved->get_data()['selection']['target']['href'] ) && ! str_contains( json_encode( $resolved->get_data() ), 'provider.example' ), 'resolved projection excludes raw EPUB delivery hrefs' );

$malicious_reader_paths = [
	'absolute external' => 'https://evil.example/sub/library/reader/701?reader_page=3',
	'protocol relative' => '//evil.example/sub/library/reader/701?reader_page=3',
	'wrong version' => '/sub/library/reader/702?reader_page=3',
	'private provider path' => '/private/provider/path',
	'unknown token query' => '/sub/library/reader/701?token=secret',
	'raw control character' => "/sub/library/reader/701?reader_page=3\n",
	'raw backslash' => '/sub\\library/reader/701?reader_page=3',
	'absolute reader href' => '/sub/library/reader/701?reader_href=%2Fetc%2Fpasswd',
	'schemed reader href' => '/sub/library/reader/701?reader_href=javascript%3Aalert%281%29',
	'mismatched working course' => '/sub/library/reader/701?reader_href=Text%2Fchapter.xhtml&view=working_draft&lms_course_id=6',
	'working view without course' => '/sub/library/reader/701?reader_href=Text%2Fchapter.xhtml&view=working_draft',
	'non-scalar query value' => '/sub/library/reader/701?reader_page%5B%5D=3',
];
foreach ( $malicious_reader_paths as $fixture => $reader_path ) {
	$navigation->reader_path = $reader_path;
	$unsafe_navigation = $library->read_navigation( new ResourceWorkflowRequest( [ 'id' => 5, 'version_id' => 701 ] ) );
	$unsafe_data = $unsafe_navigation instanceof WP_REST_Response ? $unsafe_navigation->get_data()['navigation'] : [];
	resource_workflow_assert( ! array_key_exists( 'reader_path', $unsafe_data ) && 'toc_' . str_repeat( 'a', 24 ) === ( $unsafe_data['entries'][0]['id'] ?? null ), 'invalid reader path omitted without weakening TOC metadata: ' . $fixture );
}
$navigation->reader_path = '/sub/library/reader/701?reader_page=3';
$GLOBALS['resource_library_catalogue_url'] = 'invalid catalogue base';
$invalid_catalogue_path = $library->read_navigation( new ResourceWorkflowRequest( [ 'id' => 5, 'version_id' => 701 ] ) );
resource_workflow_assert( ! array_key_exists( 'reader_path', $invalid_catalogue_path->get_data()['navigation'] ), 'invalid configured Library base omits reader path' );
$GLOBALS['resource_library_catalogue_url'] = 'https://library.example/sub/library/';

$denied_library = new IARF_LMS_Course_Resource_Library_Controller( static function() { return false; }, $navigation );
$denied_search = $denied_library->search_library( new ResourceWorkflowRequest( [ 'id' => 5 ], [], [ 'search' => 'private' ] ) );
resource_workflow_assert( is_wp_error( $denied_search ) && 403 === $denied_search->get_error_data()['status'], 'Library search enforces fresh course edit permission' );
$invalid_search = $library->search_library( new ResourceWorkflowRequest( [ 'id' => 5 ], [], [ 'search' => 'x', 'provider_path' => '/secret' ] ) );
resource_workflow_assert( is_wp_error( $invalid_search ) && 400 === $invalid_search->get_error_data()['status'], 'Library search rejects unknown query fields' );

$GLOBALS['wpdb'] = new ResourceWorkflowDatabase();
$GLOBALS['resource_options'] = [];
$GLOBALS['resource_snapshot_fail'] = false;
$GLOBALS['resource_snapshot_present'] = false;
$GLOBALS['resource_snapshot_attachments'] = [];
$GLOBALS['resource_permission_allowed'] = true;
$upload_resource = new ResourceUploadResourceControllerStub();
$upload_media = new ResourceUploadMediaControllerStub();
$events = [];
$auth_calls = 0;
$workflow = new IARF_LMS_Course_Resource_Workflow_Controller(
	static function( $course_id ) use ( &$auth_calls, &$events ) { ++$auth_calls; $events[] = 'permission'; return 5 === (int) $course_id && ! empty( $GLOBALS['resource_permission_allowed'] ); },
	$upload_resource,
	$upload_media,
	null,
	static function( $feature, $course_id ) { return 'localization_editor' === $feature && 5 === (int) $course_id; },
	static function() { return true; },
	static function() use ( &$events ) { return new class( $events ) { private array $events; public function __construct( array &$events ) { $this->events =& $events; } public function require_idle() { $this->events[] = 'idle'; return true; } }; }
);
$prepare_body = [ 'title' => 'Local reading', 'description' => 'Course note', 'syllabus_id' => 3, 'file_name' => 'reading.pdf', 'file_type' => 'application/pdf', 'file_size' => 1024, 'expected_sha256' => str_repeat( 'e', 64 ), 'expected_revision' => 6, 'idempotency_key' => 'resource-upload-key-01' ];
$prepared = $workflow->prepare_upload( new ResourceWorkflowRequest( [ 'id' => 5 ], $prepare_body ) );
resource_workflow_assert( $prepared instanceof WP_REST_Response && 'uploading' === $prepared->get_data()['phase'] && 'https://upload.example/sensitive-ticket' === $prepared->get_data()['upload_url'], 'upload prepare returns the exact private staged ticket' );
resource_workflow_assert( 'POST' === $upload_resource->creates[0][0] && '/iarf-lms/v1/courses/5/resources' === $upload_resource->creates[0][1], 'journal create callback reuses the canonical resource POST route' );
resource_workflow_assert( [ 'title' => 'Local reading', 'description' => 'Course note', 'syllabus_id' => 3, 'library_sync_mode' => 'owned', 'expected_revision' => 6, 'idempotency_key' => $upload_resource->creates[0][3]['idempotency_key'] ] === $upload_resource->creates[0][3], 'journal forwards only the canonical create body through the resource controller' );
$start_call = $upload_media->starts[0];
resource_workflow_assert( 'POST' === $start_call[0] && '/iarf-lms/v1/courses/5/media-uploads/google-drive' === $start_call[1], 'journal start callback reuses the existing Drive media route' );
resource_workflow_assert( 'attachment' === $start_call[3]['entity_type'] && 90 === $start_call[3]['entity_id'] && 'main' === $start_call[3]['role'] && 'original' === $start_call[3]['timeline_group'] && 'resource-upload:' . $prepared->get_data()['operation_id'] . ':create' === $upload_resource->creates[0][3]['idempotency_key'], 'upload stages a typed attachment track and stable child create key' );
resource_workflow_assert( ! array_key_exists( 'path', $start_call[3] ) && ! array_key_exists( 'bytes', $start_call[3] ) && ! array_key_exists( 'file_contents', $start_call[3] ), 'the API journal callback never forwards a local path or file bytes' );
resource_workflow_assert( in_array( 'idle', $events, true ) && 'permission' === $events[0], 'upload checks fresh permission before the idle-connection proof' );

$operation_id = $prepared->get_data()['operation_id'];
$GLOBALS['resource_actor'] = 9;
$foreign_owner = $workflow->inspect_upload( new ResourceWorkflowRequest( [ 'id' => 5, 'operation_id' => $operation_id ] ) );
resource_workflow_assert( is_wp_error( $foreign_owner ) && 404 === $foreign_owner->get_error_data()['status'], 'a different manager cannot inspect another actor upload ticket' );
$GLOBALS['resource_actor'] = 8;
$GLOBALS['resource_permission_allowed'] = false;
$permission_revoked = $workflow->inspect_upload( new ResourceWorkflowRequest( [ 'id' => 5, 'operation_id' => $operation_id ] ) );
resource_workflow_assert( is_wp_error( $permission_revoked ) && 403 === $permission_revoked->get_error_data()['status'], 'fresh permission revocation blocks inspection before journal replay' );
$GLOBALS['resource_permission_allowed'] = true;
$inspected = $workflow->inspect_upload( new ResourceWorkflowRequest( [ 'id' => 5, 'operation_id' => $operation_id ] ) );
resource_workflow_assert( $inspected instanceof WP_REST_Response && 'uploading' === $inspected->get_data()['phase'], 'owner can inspect a staged upload operation' );
$completed = $workflow->complete_upload( new ResourceWorkflowRequest( [ 'id' => 5, 'operation_id' => $operation_id ], [ 'expected_revision' => 8, 'idempotency_key' => 'resource-complete-key-01' ] ) );
resource_workflow_assert( $completed instanceof WP_REST_Response && 'completed' === $completed->get_data()['phase'] && 701 === $completed->get_data()['library_version_id'], 'completion promotes only the version returned by prepare' );
resource_workflow_assert( 'POST' === $upload_media->completes[0][0] && '/iarf-lms/v1/courses/5/media-uploads/google-drive/complete' === $upload_media->completes[0][1] && 701 === $upload_media->completes[0][3]['library_version_id'] && $operation_id === $upload_media->completes[0][3]['resource_upload_id'] && str_repeat( 'e', 64 ) === $upload_media->completes[0][3]['expected_sha256'], 'journal completion callback uses the exact Library version, checksum and operation identity through the existing media route' );
resource_workflow_assert( ! array_key_exists( 'upload_url', $upload_media->completes[0][3] ) || 'https://upload.example/sensitive-ticket' === $upload_media->completes[0][3]['upload_url'], 'completion uses only the exact operation ticket metadata' );

$cancel_prepare_body = $prepare_body;
$cancel_prepare_body['idempotency_key'] = 'resource-upload-cancel-01';
$GLOBALS['wpdb']->version_readiness = 'processing';
$GLOBALS['wpdb']->track_readiness = 'processing';
$GLOBALS['wpdb']->content_revision = 8;
$cancel_prepared = $workflow->prepare_upload( new ResourceWorkflowRequest( [ 'id' => 5 ], $cancel_prepare_body ) );
$cancelled = $workflow->cancel_upload( new ResourceWorkflowRequest( [ 'id' => 5, 'operation_id' => $cancel_prepared->get_data()['operation_id'] ], [ 'expected_revision' => 8, 'idempotency_key' => 'resource-cancel-action-01' ] ) );
resource_workflow_assert( $cancelled instanceof WP_REST_Response && 'canceled' === $cancelled->get_data()['phase'], 'cancel removes only a pending course relationship' );
resource_workflow_assert( 9 === $cancelled->get_data()['content_revision'] && 9 === $cancelled->get_data()['receipt']['content_revision'], 'cancel response and receipt use the canonical post-detach content revision' );
resource_workflow_assert( 'DELETE' === $upload_resource->detaches[0][0] && '/iarf-lms/v1/courses/5/resources/90' === $upload_resource->detaches[0][1], 'journal cancellation calls canonical course-resource detach' );
resource_workflow_assert( ! array_key_exists( 'resource_upload_id', $upload_resource->detaches[0][3] ), 'journal-only operation metadata is not forwarded to the strict resource detach contract' );
resource_workflow_assert( 1 === count( $upload_media->completes ) && 1 === count( $upload_resource->detaches ), 'cancel uses relationship detach and does not invoke an additional media completion' );

$GLOBALS['wpdb']->resource_exists = false;
$cancel_prepare_body['idempotency_key'] = 'resource-upload-missing-01';
$missing_prepare = $workflow->prepare_upload( new ResourceWorkflowRequest( [ 'id' => 5 ], $cancel_prepare_body ) );
$missing_inspection = $workflow->inspect_upload( new ResourceWorkflowRequest( [ 'id' => 5, 'operation_id' => $missing_prepare->get_data()['operation_id'] ] ) );
$inspect_proof = new ReflectionMethod( IARF_LMS_Course_Resource_Workflow_Controller::class, 'inspect_canonical_source' );
$inspect_proof->setAccessible( true );
$missing_source_proof = $inspect_proof->invoke( $workflow, 5, 999, 701 );
resource_workflow_assert( $missing_inspection instanceof WP_REST_Response && is_array( $missing_source_proof ) && false === $missing_source_proof['exists'], 'missing resources inspect as absent without creating or deleting anything' );

$fake_upload_service = new class {
	public int $calls = 0;
	public function prepare( ...$args ) { ++$this->calls; return [ 'ok' => true ]; }
};
$blocked = new IARF_LMS_Course_Resource_Workflow_Controller(
	static function() { return true; }, $upload_resource, $upload_media, $fake_upload_service,
	static function() { return false; }, static function() { return true; },
	static function() { return new class { public function require_idle() { throw new RuntimeException( 'idle must not be checked before permission and feature gates' ); } }; }
);
$blocked_result = $blocked->prepare_upload( new ResourceWorkflowRequest( [ 'id' => 5 ], $prepare_body ) );
resource_workflow_assert( is_wp_error( $blocked_result ) && 503 === $blocked_result->get_error_data()['status'] && 0 === $fake_upload_service->calls, 'disabled upload feature stops before journal claim or mutation' );


// Empty private browsing still uses exact actor ownership and canonical admission.
$GLOBALS['resource_actor'] = 8;
$GLOBALS['wpdb']->search_rows = array( (object) array( 'id' => 11, 'title' => 'Own private published source' ), (object) array( 'id' => 12, 'title' => 'Foreign readable source' ), (object) array( 'id' => 13, 'title' => 'Own private draft source' ), (object) array( 'id' => 15, 'title' => 'Archived or ineligible source' ) );
$private_search = $library->search_library( new ResourceWorkflowRequest( array( 'id' => 5 ), array(), array( 'scope' => 'private', 'search' => '' ) ) );
resource_workflow_assert( $private_search instanceof WP_REST_Response && 2 === count( $private_search->get_data()['resources'] ) && 'private' === $private_search->get_data()['resources'][0]['content_access'], 'private browse excludes foreign merely-readable sources and projects private access' );
resource_workflow_assert( str_contains( end( $GLOBALS['wpdb']->search_queries ), 'status IN (%s,%s)' ) && str_contains( end( $GLOBALS['wpdb']->search_queries ), 'author_id = %d' ) && in_array( array( 'wp_free_library_items', 'publish', 'draft', 'private', 8, '%%' ), $GLOBALS['wpdb']->prepared_arguments, true ), 'private query admits only publish/draft statuses with the current native actor owner and empty browse term' );
resource_workflow_assert( ! str_contains( json_encode( $private_search->get_data() ), 'provider_path' ), 'private browse uses the existing redacted projection' );
resource_workflow_assert( array( 11, 13 ) === array_column( $private_search->get_data()['resources'], 'library_item_id' ), 'private browse includes the owned ready draft while filtering foreign/ineligible candidates' );
$library->search_library( new ResourceWorkflowRequest( array( 'id' => 5 ), array(), array( 'search' => 'catalogue status' ) ) );
resource_workflow_assert( str_contains( end( $GLOBALS['wpdb']->search_queries ), 'status = %s' ) && ! str_contains( end( $GLOBALS['wpdb']->search_queries ), 'status IN' ) && in_array( array( 'wp_free_library_items', 'publish', 'public', 0, '%catalogue status%' ), $GLOBALS['wpdb']->prepared_arguments, true ), 'catalogue status remains publish-only' );
$empty_catalogue = $library->search_library( new ResourceWorkflowRequest( array( 'id' => 5 ), array(), array( 'search' => '' ) ) );
resource_workflow_assert( is_wp_error( $empty_catalogue ) && 400 === $empty_catalogue->get_error_data()['status'], 'catalogue minimum search stays unchanged' );
Free_Library_Course_Resource_Copy_Service::$fail = true;
$failed_private = $library->search_library( new ResourceWorkflowRequest( array( 'id' => 5 ), array(), array( 'scope' => 'private', 'search' => '' ) ) );
resource_workflow_assert( is_wp_error( $failed_private ) && 503 === $failed_private->get_error_data()['status'], 'private canonical lookup failure fails closed without partial results' );
Free_Library_Course_Resource_Copy_Service::$fail = false;
$GLOBALS['wpdb']->fail_search = true;
$failed_private = $library->search_library( new ResourceWorkflowRequest( array( 'id' => 5 ), array(), array( 'scope' => 'private', 'search' => '' ) ) );
resource_workflow_assert( is_wp_error( $failed_private ) && 503 === $failed_private->get_error_data()['status'], 'private candidate query failure fails closed' );
$GLOBALS['wpdb']->fail_search = false;
fwrite( STDOUT, "PASS: LMS resource Library and upload workflow controller contract\n" );
