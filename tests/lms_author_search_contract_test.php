<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	public function get_error_code() { return $this->code; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }
function rest_sanitize_boolean( $value ): bool { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
function rest_ensure_response( $value ) { return $value; }
function get_current_user_id(): int { return 7; }
function get_userdata( $user_id ) { return 7 === (int) $user_id ? (object) array( 'ID' => 7 ) : null; }
function __( $value, $domain = null ): string { return $value; }

final class IARF_LMS_Library_Author_Identity_Gateway {
	public static function authorize( $course_id, $actor_id ): array {
		return array( 'contract_version' => 1, 'decision' => 'allow', 'course_id' => (int) $course_id, 'actor_id' => (int) $actor_id );
	}
}

final class LMS_Author_Search_Request {
	public function __construct( protected array $params ) {}
	public function get_param( $key ) { return $this->params[ $key ] ?? null; }
	public function get_json_params(): array { return $this->params; }
	public function set_param( $key, $value ): void { $this->params[ $key ] = $value; }
}

final class WP_REST_Response {
	public function __construct( private $data ) {}
	public function get_data() { return $this->data; }
}

final class LMS_Author_Search_Service {
	public int $candidate_calls = 0;

	public function search_authors( $term, $limit ): array {
		return array( array( 'library_author_id' => 4, 'name' => 'Ada Example' ) );
	}

	public function search_network_candidates( $term, $limit ): array {
		$this->candidate_calls++;
		return array( array( 'network_user_id' => 7, 'display_name' => 'Ada Example', 'library_author_id' => null, 'mapping_status' => 'unlinked', 'match_basis' => 'display_name' ) );
	}

	public function preview_author_creation( $data ): array {
		return array( 'likely_duplicates' => array( array( 'id' => 2, 'name' => 'Ada Custom' ) ) );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

final class LMS_Author_Create_Controller extends IARF_LMS_API_Controller {
	public static array $ensure_payload = array();

	public function ensure_network_user_author( $request ) {
		return new WP_REST_Response( self::$ensure_payload );
	}
}

function lms_author_search_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS author search contract test failed: {$message}\n" );
		exit( 1 );
	}
}

$controller_reflection = new ReflectionClass( 'IARF_LMS_API_Controller' );
$controller = $controller_reflection->newInstanceWithoutConstructor();
$service = new LMS_Author_Search_Service();
$service_property = $controller_reflection->getProperty( 'contributor_service' );
$service_property->setAccessible( true );
$service_property->setValue( $controller, $service );

$default = $controller->search_library_authors( new LMS_Author_Search_Request( array(
	'search' => 'Ada',
	'per_page' => 20,
	'course_id' => 0,
	'include_network_candidates' => false,
) ) );
lms_author_search_assert( $default === array( array( 'library_author_id' => 4, 'name' => 'Ada Example' ) ), 'default search response must remain the canonical author array' );
lms_author_search_assert( 0 === $service->candidate_calls, 'default search must not execute the Network candidate query' );

$expanded = $controller->search_library_authors( new LMS_Author_Search_Request( array(
	'search' => 'Ada',
	'per_page' => 20,
	'course_id' => 0,
	'include_network_candidates' => true,
) ) );
lms_author_search_assert( is_array( $expanded ) && isset( $expanded['authors'], $expanded['network_candidates'] ), 'opt-in search must expose separate canonical and Network candidate fields' );
lms_author_search_assert( 1 === $service->candidate_calls, 'opt-in search must execute the Network candidate query once' );

final class LMS_Author_Search_WPDB {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public $rows = array();

	public function esc_like( string $value ): string { return addcslashes( $value, "\\%_" ); }
	public function prepare( string $query, ...$args ): string { return $query; }
	public function get_results( string $query ) { return $this->rows; }
}

$GLOBALS['wpdb'] = new LMS_Author_Search_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php';
$GLOBALS['wpdb']->rows = array(
	(object) array( 'network_user_id' => 7, 'display_name' => 'Ada Example', 'library_author_id' => 11, 'mapping_status' => 'linked', 'match_basis' => 'display_name' ),
	(object) array( 'network_user_id' => 8, 'display_name' => 'Ada Conflict', 'library_author_id' => null, 'mapping_status' => 'conflict', 'match_basis' => 'user_login' ),
	(object) array( 'network_user_id' => 9, 'display_name' => 'Ada Unlinked', 'library_author_id' => null, 'mapping_status' => 'unlinked', 'match_basis' => 'display_name' ),
);
$candidate_rows = ( new IARF_LMS_Contributor_Service() )->search_network_candidates( 'Ada', 50 );
lms_author_search_assert( is_array( $candidate_rows ) && 3 === count( $candidate_rows ), 'bounded Network candidate rows should be returned' );
lms_author_search_assert( 11 === $candidate_rows[0]['library_author_id'] && 'linked' === $candidate_rows[0]['mapping_status'], 'one Network mapping should return its canonical ID' );
lms_author_search_assert( null === $candidate_rows[1]['library_author_id'] && 'conflict' === $candidate_rows[1]['mapping_status'], 'ambiguous mappings must fail closed without selecting an author' );
lms_author_search_assert( null === $candidate_rows[2]['library_author_id'] && 'unlinked' === $candidate_rows[2]['mapping_status'], 'unmapped users must remain explicitly unlinked' );

$GLOBALS['wpdb']->rows = null;
$lookup_failure = ( new IARF_LMS_Contributor_Service() )->search_authors( 'Ada', 20 );
lms_author_search_assert( is_wp_error( $lookup_failure ) && 'lms_author_search_failed' === $lookup_failure->get_error_code(), 'null database search results must be errors' );

$create_reflection = new ReflectionClass( 'LMS_Author_Create_Controller' );
$create_controller = $create_reflection->newInstanceWithoutConstructor();
$create_service_property = ( new ReflectionClass( 'IARF_LMS_API_Controller' ) )->getProperty( 'contributor_service' );
$create_service_property->setAccessible( true );
$create_service_property->setValue( $create_controller, $service );
LMS_Author_Create_Controller::$ensure_payload = array(
	'success' => true,
	'created' => true,
	'identity' => array( 'network_user_id' => 7, 'library_author_id' => 17, 'linked' => true ),
	'author' => array( 'id' => 17, 'name' => 'Ada Example' ),
);
$created = $create_controller->create_library_author( new LMS_Author_Search_Request( array( 'name' => 'Ada Example', 'network_user_id' => 7, 'apply' => true, 'course_id' => 0 ) ) );
lms_author_search_assert( is_array( $created ) && true === $created['success'] && isset( $created['author'], $created['duplicate_preview'], $created['identity'], $created['created'] ), 'Network author apply must preserve the existing create envelope while adding identity fields' );
lms_author_search_assert( 17 === $created['author']['id'] && 17 === $created['identity']['library_author_id'], 'Network author apply must return a matching positive canonical ID' );

LMS_Author_Create_Controller::$ensure_payload['identity']['library_author_id'] = 19;
$mismatched = $create_controller->create_library_author( new LMS_Author_Search_Request( array( 'name' => 'Ada Example', 'network_user_id' => 7, 'apply' => true, 'course_id' => 0 ) ) );
lms_author_search_assert( is_wp_error( $mismatched ) && 'library_author_ensure_failed' === $mismatched->get_error_code(), 'mismatched Network author identity must be rejected' );

echo "LMS author search contract test passed.\n";
