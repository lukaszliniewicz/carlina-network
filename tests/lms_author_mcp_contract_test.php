<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = array() ) {}
	public function get_error_code() { return $this->code; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function absint( $value ): int { return abs( (int) $value ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';

$routes_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$controller_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$service_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php' );

function lms_author_mcp_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "LMS author MCP contract test failed: {$message}\n" );
		exit( 1 );
	}
}

$definition = null;
foreach ( IARF_MCP_LMS_Tools::tool_definitions() as $candidate ) {
		if ( 'iarf_lms_courses' === $candidate['name'] ) $definition = $candidate;
}
lms_author_mcp_assert( is_array( $definition ), 'course tool definition is missing' );
lms_author_mcp_assert( in_array( 'search_authors', $definition['inputSchema']['properties']['action']['enum'], true ), 'search_authors is not advertised' );
lms_author_mcp_assert( in_array( 'ensure_author', $definition['inputSchema']['properties']['action']['enum'], true ), 'ensure_author is not advertised' );
lms_author_mcp_assert( isset( $definition['inputSchema']['properties']['search'], $definition['inputSchema']['properties']['per_page'], $definition['inputSchema']['properties']['course_id'], $definition['inputSchema']['properties']['user_id'] ), 'canonical author payload fields are not advertised' );
lms_author_mcp_assert( is_string( $routes_source ) && str_contains( $routes_source, "'/library/authors/ensure-network-user/(?P<user_id>\\d+)'" ) && str_contains( $routes_source, "'callback' => [\$controller, 'ensure_network_user_author']" ) && str_contains( $routes_source, "'include_network_candidates' => [ 'type' => 'boolean', 'default' => false ]" ), 'dedicated author routes do not preserve default search compatibility and Network ensure dispatch' );
lms_author_mcp_assert( is_string( $controller_source ) && str_contains( $controller_source, 'public function ensure_network_user_author(' ) && str_contains( $controller_source, 'public function search_library_authors(' ) && str_contains( $controller_source, 'return rest_ensure_response( $authors );' ) && str_contains( $controller_source, "'network_candidates' => \$network_candidates" ) && str_contains( $controller_source, "'duplicate_preview' => \$preview['likely_duplicates']" ), 'author search/ensure controller actions do not preserve their existing response contracts' );
lms_author_mcp_assert( is_string( $service_source ) && str_contains( $service_source, 'public function search_network_candidates(' ) && str_contains( $service_source, "WHERE u.display_name LIKE %s\n" ) && ! str_contains( $service_source, 'user_login' ) && str_contains( $service_source, 'min( 50, (int) $limit )' ) && str_contains( $service_source, "'mapping_status' => \$mapping_status" ) && ! str_contains( $service_source, 'MIN(id)' ), 'Network candidates are not bounded and fail-closed for ambiguous mappings' );
$candidate_start = is_string( $service_source ) ? strpos( $service_source, 'public function search_network_candidates(' ) : false;
$candidate_end = false !== $candidate_start ? strpos( $service_source, 'public function preview_author_creation(', $candidate_start ) : false;
$candidate_body = false !== $candidate_start && false !== $candidate_end ? substr( $service_source, $candidate_start, $candidate_end - $candidate_start ) : '';
lms_author_mcp_assert( false !== $candidate_start && false !== $candidate_end && ! str_contains( $candidate_body, 'user_email' ) && ! str_contains( $candidate_body, 'roles' ), 'Network candidates must not expose email or roles' );

$search = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_courses', array( 'action' => 'search_authors', 'search' => 'Ada', 'per_page' => 12, 'course_id' => 0 ) );
lms_author_mcp_assert( $search['method'] === 'GET' && $search['arguments']['path'] === '/iarf-lms/v1/library/authors', 'search_authors mapped to the wrong route' );
lms_author_mcp_assert( $search['arguments']['query'] === array( 'search' => 'Ada', 'per_page' => 12, 'course_id' => 0, 'include_network_candidates' => true ), 'search_authors did not opt into the bounded Network candidate field' );

$add = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_enrollments', array( 'action' => 'add', 'course_id' => 41, 'user_ids' => array( 7, 8 ) ) );
lms_author_mcp_assert( ! is_wp_error( $add ) && '/iarf-lms/v1/courses/41/management/enrollments' === $add['arguments']['path'] && array( 'user_ids' => array( 7, 8 ) ) === $add['arguments']['body'], 'the people to add do not reach the request' );
$ensure = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_courses', array( 'action' => 'ensure_author', 'user_id' => 7, 'course_id' => 41 ) );
lms_author_mcp_assert( $ensure['method'] === 'POST' && $ensure['arguments']['path'] === '/iarf-lms/v1/library/authors/ensure-network-user/7', 'ensure_author did not dispatch through the Network gateway route' );
lms_author_mcp_assert( $ensure['arguments']['body'] === array( 'user_id' => 7, 'course_id' => 41 ) && false === $ensure['preview'], 'ensure_author changed the existing mutation dispatch framework' );

$empty_search = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_courses', array( 'action' => 'search_authors', 'search' => '', 'per_page' => 20, 'course_id' => 0 ) );
lms_author_mcp_assert( is_wp_error( $empty_search ) && 'iarf_mcp_lms_author_search_required' === $empty_search->get_error_code(), 'empty author searches must fail before REST dispatch' );

$negative_user = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_courses', array( 'action' => 'ensure_author', 'user_id' => -7, 'course_id' => 0 ) );
lms_author_mcp_assert( is_wp_error( $negative_user ) && 'iarf_mcp_lms_author_user_required' === $negative_user->get_error_code(), 'negative user IDs must not be normalized into another identity' );

echo "LMS author MCP contract test passed.\n";
