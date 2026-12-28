<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['mcp_test_logged_in'] = true;
$GLOBALS['mcp_test_admin'] = true;
$GLOBALS['mcp_test_super_admin'] = false;
$GLOBALS['mcp_test_app_password'] = 'test-application-password-uuid';
$GLOBALS['mcp_test_transients'] = [];
$GLOBALS['mcp_test_routes_registered'] = [];
$GLOBALS['mcp_test_actions'] = [];
$GLOBALS['mcp_test_filters'] = [];
$GLOBALS['mcp_test_internal_requests'] = [];
$GLOBALS['mcp_test_do_actions'] = [];
$GLOBALS['mcp_test_admin_commands'] = [];
$GLOBALS['mcp_test_extra_routes'] = [];
$GLOBALS['mcp_test_profile_settings_forbidden'] = false;

class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

class WP_REST_Response {
    private $data;
    private int $status;
    private array $headers = [];

    public function __construct( $data = null, $status = 200, $headers = [] ) {
        $this->data = $data;
        $this->status = (int) $status;
        $this->headers = (array) $headers;
    }

    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
    public function get_headers() { return $this->headers; }
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
}

class WP_REST_Request {
    private string $method;
    private string $route;
    private string $body = '';
    private array $headers = [];
    public array $query_params = [];
    public array $body_params = [];

    public function __construct( $method = 'GET', $route = '' ) {
        $this->method = strtoupper( (string) $method );
        $this->route = (string) $route;
    }

    public function get_method() { return $this->method; }
    public function get_route() { return $this->route; }
    public function get_body() { return $this->body; }
    public function set_body( $body ) { $this->body = (string) $body; }
    public function set_query_params( $params ) { $this->query_params = (array) $params; }
    public function set_body_params( $params ) { $this->body_params = (array) $params; }
    public function set_header( $name, $value ) { $this->headers[ strtolower( (string) $name ) ] = (string) $value; }
    public function get_header( $name ) { return $this->headers[ strtolower( (string) $name ) ] ?? ''; }
}

class IARF_LMS_Localization_Service {
    public static function normalize_language( $value ) {
        $value = str_replace( '_', '-', trim( (string) $value ) );
        return preg_match( '/^[A-Za-z]{2}(?:-[A-Za-z0-9]{1,8})*$/', $value ) ? strtolower( $value ) : '';
    }
}

$GLOBALS['wpdb'] = new class {
    public string $prefix = 'wp_';
    public function prepare( $query, ...$args ) { return $query; }
    public function get_var( $query ) { return 'en'; }
};

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
    $GLOBALS['mcp_test_actions'][] = compact( 'hook', 'callback', 'priority', 'args' );
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
    $GLOBALS['mcp_test_filters'][] = compact( 'hook', 'callback', 'priority', 'args' );
}
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['mcp_test_routes_registered'][] = compact( 'namespace', 'route', 'definition' );
}
function apply_filters( $hook, $value, ...$args ) { return 'iarf_mcp_guidance_example' === $hook && isset( $GLOBALS['mcp_test_example_filter'] ) ? $GLOBALS['mcp_test_example_filter']( $value, ...$args ) : $value; }
function do_action( $hook, ...$args ) { $GLOBALS['mcp_test_do_actions'][] = compact( 'hook', 'args' ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function is_user_logged_in() { return $GLOBALS['mcp_test_logged_in']; }
function rest_get_authenticated_app_password() { return $GLOBALS['mcp_test_app_password']; }
function get_current_user_id() { return 7; }
function current_user_can( $capability ) { return $capability === 'manage_options' && $GLOBALS['mcp_test_admin']; }
function is_super_admin( $user_id = null ) { return $GLOBALS['mcp_test_super_admin']; }
function home_url() { return 'https://iarf.test'; }
function site_url() { return 'https://iarf.test/wp'; }
function wp_parse_url( $url ) { return parse_url( (string) $url ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, (int) $flags ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function wp_unslash( $value ) { return $value; }
function wp_generate_uuid4() {
    static $id = 0;
    $id++;
    return sprintf( '00000000-0000-4000-8000-%012d', $id );
}
function get_option( $key, $default = false ) { return $GLOBALS['mcp_test_options'][ $key ] ?? $default; }
function get_transient( $key ) { return $GLOBALS['mcp_test_transients'][ $key ] ?? false; }
function set_transient( $key, $value, $expiration ) { $GLOBALS['mcp_test_transients'][ $key ] = $value; return true; }
function get_userdata( $user_id ) { return (object) [ 'ID' => $user_id, 'user_login' => 'admin-test' ]; }
function rest_ensure_response( $response ) {
    return $response instanceof WP_REST_Response ? $response : new WP_REST_Response( $response );
}
function iarf_dispatch_admin_mcp_lms_settings( array $payload, $idempotency_key ) {
    $GLOBALS['mcp_test_admin_commands'][] = [
        'command' => 'lms.settings.update',
        'payload' => $payload,
        'idempotency_key' => (string) $idempotency_key,
    ];
    return [ 'success' => true, 'settings' => $payload ];
}

function rest_get_server() {
    return new class {
        public function get_routes() {
            $routes = [
                '/iarf/v1/me' => [ [
                    'methods' => [ 'GET' => true ],
                    'args' => [],
                    'iarf_mcp' => [
                        'summary' => 'Identify the authenticated actor and effective permission scope before writes.',
                        'side_effects' => 'none',
                        'response_contract' => 'Returns actor identity, roles, capabilities, policy decisions, and MCP scope.',
                    ],
                ] ],
                '/iarf/v1/admin/profile-fields' => [
                    [ 'methods' => [ 'GET' => true ] ],
                    [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'create_field' ) ],
                ],
                '/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})' => [
                    [ 'methods' => [ 'GET' => true ] ],
                    [ 'methods' => [ 'PUT' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'update_field' ) ],
                ],
                '/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})/preview' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_field' ) ] ],
                '/iarf/v1/admin/registration-form' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/admin/registration-form/preview' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_form' ) ] ],
                '/iarf/v1/admin/registration-form/draft' => [ [ 'methods' => [ 'PUT' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'save_draft' ) ] ],
                '/iarf/v1/admin/registration-form/publish' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'publish' ) ] ],
                '/iarf/v1/admin/registration-form/restore' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'restore' ) ] ],
                '/iarf/v1/admin/registration-form/enabled' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'set_enabled' ) ] ],
                '/iarf/v1/admin/registration-form/operations/preview' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_draft_operations' ) ] ],
                '/iarf/v1/admin/registration-integrations' => [ [ 'methods' => [ 'GET' => true ] ], [ 'methods' => [ 'PUT' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'save_integrations' ) ] ],
                '/iarf/v1/admin/registration-integrations/preview' => [ [ 'methods' => [ 'POST' => true ], 'args' => IARF_Profile_Request_Schemas::rest_args( 'preview_integrations' ) ] ],
                '/iarf/v1/admin/registration-policy' => [ [ 'methods' => [ 'GET' => true, 'PUT' => true, 'POST' => true ] ] ],
                '/iarf/v1/admin/google-identity' => [ [ 'methods' => [ 'GET' => true, 'PUT' => true, 'POST' => true ] ] ],
                '/buddypress/v1/xprofile/fields' => [ [ 'methods' => [ 'GET' => true, 'POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true ] ] ],
                '/buddypress/v1/xprofile/fields/(?P<id>\d+)' => [ [ 'methods' => [ 'GET' => true, 'POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true ] ] ],
                '/iarf/v1/admin/email/settings' => [ [ 'methods' => [ 'GET' => true, 'POST' => true, 'PATCH' => true ] ] ],
                '/iarf/v1/admin/email/status' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/admin/email/suppressions' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/admin/email/test' => [ [ 'methods' => [ 'POST' => true ] ] ],
                '/iarf/v1/activity' => [ [
                    'methods' => [ 'POST' => true ],
                    'args' => [
                        'content' => [ 'type' => 'string', 'required' => true ],
                        'title' => [ 'type' => 'string', 'description' => 'Dedicated editorial title; distinct from the generated activity action.' ],
                        'group_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Canonical destination for a root group post.' ],
                        'primary_item_id' => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'Root activity ID for replies only.' ],
                        'theme' => [ 'type' => 'string', 'description' => 'Exact configured theme slug returned by group or global settings.' ],
                        'notification_mode' => [ 'type' => 'string', 'enum' => [ 'normal', 'none', 'notify_all' ] ],
                        'idempotency_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128 ],
                        'dry_run' => [ 'type' => 'boolean', 'default' => false ],
                    ],
                    'iarf_mcp' => [
                        'summary' => 'Preview or create a titled, theme-aware activity post.',
                        'targeting' => 'Use group_id for root group posts; primary_item_id is reserved for replies.',
                        'strict_fields' => 'Unknown or ignored fields are rejected.',
                        'preview' => 'Use iarf_preview at /iarf/v1/activity; the transport forces dry_run=true.',
                        'side_effects' => 'A non-preview write publishes immediately and may notify members.',
                        'idempotency' => 'Use a caller-stable idempotency_key for safe retry.',
                        'response_contract' => 'Returns resolved group, title, action, theme, notification mode, permalink, and context_path.',
                    ],
                ] ],
                '/iarf/v1/groups/(?P<id>\d+)/meetings' => [
                    [
                        'methods' => [ 'GET' => true ],
                        'args' => [
                            'scope' => [ 'type' => 'string', 'enum' => [ 'all', 'upcoming', 'past' ] ],
                        ],
                        'iarf_mcp' => [ 'summary' => 'List group meetings.', 'side_effects' => 'none' ],
                    ],
                    [
                        'methods' => [ 'POST' => true ],
                        'args' => [
                            'title' => [ 'type' => 'string', 'required' => true, 'description' => 'Meeting title.' ],
                            'schedule_mode' => [ 'type' => 'string', 'enum' => [ 'date', 'poll' ] ],
                            'poll' => [
                                'type' => 'object',
                                'properties' => [
                                    'poll_options' => [
                                        'type' => 'array',
                                        'items' => [ 'type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}$' ],
                                    ],
                                    'settings' => [
                                        'type' => 'object',
                                        'properties' => [ 'timezone' => [ 'type' => 'string' ] ],
                                    ],
                                ],
                            ],
                        ],
                        'iarf_mcp' => [
                            'summary' => 'Create a meeting-owned scheduling poll through the meeting route.',
                            'semantics' => 'create',
                            'side_effects' => 'May create a poll, Drive folder, activity, notifications, Zoom, and calendar records.',
                        ],
                    ],
                ],
                '/iarf/v1/groups/(?P<id>\d+)/pages/preview' => [ [
                    'methods' => [ 'POST' => true ],
                    'args' => [
                        'title' => [ 'type' => 'string', 'required' => true ],
                        'content' => [ 'type' => 'string', 'description' => 'Supports [iarf_mermaid] on standard pages.' ],
                        'code_mode' => [ 'type' => 'boolean' ],
                    ],
                    'iarf_mcp' => [
                        'summary' => 'Preview a custom group page before saving Mermaid source.',
                        'semantics' => 'preview',
                        'dry_run' => true,
                        'side_effects' => 'none',
                    ],
                ] ],
                '/iarf/v1/group-pages/(?P<id>\d+)' => [ [
                    'methods' => [ 'POST' => true ],
                    'args' => [
                        'content' => [ 'type' => 'string' ],
                        'expected_revision' => [ 'type' => 'string', 'required' => true, 'pattern' => '^[a-f0-9]{64}$' ],
                    ],
                    'iarf_mcp' => [
                        'summary' => 'Revision-guarded group page update using the Mermaid editorial contract.',
                        'semantics' => 'replace',
                        'replacement_fields' => [ 'content' ],
                        'concurrency' => 'expected_revision is required.',
                    ],
                ] ],
                '/iarf/v1/assets/(?P<uuid>[a-f0-9-]{36})/original' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/free-library/v1/downloads/(?P<type>item|translation|version)/(?P<id>[\d]+)' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/postlib25/v1/items' => [ [ 'methods' => [ 'GET' => true, 'POST' => true ] ] ],
                '/example-crm/v1/contacts' => [ [ 'methods' => [ 'GET' => true, 'POST' => true ] ] ],
                '/example-crm/v1/correspondence/preview' => [ [ 'methods' => [ 'POST' => true ] ] ],
                '/example-crm/v1/invoices/export' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf-docs/v1/docs/(?P<doc_id>[\w-]+)/markdown' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/volunteer/listings/(?P<id>\d+)' => [ [ 'methods' => [ 'GET' => true, 'DELETE' => true ] ] ],
                '/iarf/v1/membership-applications' => [ [ 'methods' => [ 'GET' => true, 'POST' => true ] ] ],
                '/iarf/v1/editorial/posts' => [ [ 'methods' => [ 'GET' => true, 'POST' => true ] ] ],
                '/iarf/v1/news-digest' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/congress' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/register' => [ [ 'methods' => [ 'POST' => true ] ] ],
                '/iarf/v1/submit-article' => [ [ 'methods' => [ 'POST' => true ] ] ],
                '/iarf/v1/admin/users' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/iarf/v1/members/(?P<id>\d+)/account' => [ [ 'methods' => [ 'GET' => true, 'PATCH' => true ] ] ],
                '/iarf/v1/future-theme/settings' => [ [ 'methods' => [ 'GET' => true, 'PATCH' => true ] ] ],
                '/iarf/v1/groups/(?P<id>\d+)' => [ [ 'methods' => [ 'GET' => true, 'POST' => true ] ] ],
                '/iarf-lms/v1/courses' => [ [
                    'methods' => [ 'GET' => true, 'POST' => true ],
                    'args' => [],
                    'iarf_mcp' => [ 'time_contract' => 'start_time is canonical RFC3339 UTC; start_date is legacy UTC text.' ],
                ] ],
                '/iarf-lms/v1/courses/(?P<id>\d+)/syllabus' => [ [
                    'methods' => [ 'POST' => true ],
                    'args' => [
                        'items' => [
                            'type' => 'array',
                            'required' => true,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'title' => [ 'type' => 'string', 'required' => true ],
                                    'start_time' => [ 'type' => [ 'string', 'null' ], 'format' => 'date-time' ],
                                    'occurrences' => [
                                        'type' => 'array',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [ 'duration' => [ 'type' => 'integer', 'minimum' => 1 ] ],
                                        ],
                                    ],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                    ],
                    'iarf_mcp' => [ 'semantics' => 'replace', 'patch_supported' => false, 'replacement_fields' => [ 'items' ] ],
                ] ],
                '/buddypress/v1/groups' => [ [ 'methods' => 'GET,POST', 'args' => [] ] ],
                '/buddypress/v1/members' => [ [ 'methods' => 'GET,POST', 'args' => [] ] ],
                '/buddypress/v1/members/(?P<id>[\\d]+)' => [ [ 'methods' => 'GET,POST,DELETE', 'args' => [] ] ],
                '/buddypress/v1/activity' => [ [ 'methods' => 'GET,POST', 'args' => [] ] ],
                '/buddypress/v1/activity/(?P<id>[\\d]+)' => [ [ 'methods' => 'GET,POST', 'args' => [] ] ],
                '/buddypress/v1/messages' => [ [ 'methods' => 'GET,POST', 'args' => [] ] ],
                '/buddypress/v1/messages/(?P<id>[\\d]+)' => [ [ 'methods' => 'GET,POST,DELETE', 'args' => [] ] ],
                '/iarf/v1/admin/zoom/meetings' => [ [
                    'methods' => [ 'POST' => true ],
                    'args' => [
                        'topic' => [ 'type' => 'string', 'required' => true ],
                        'start_at' => [ 'type' => 'string', 'format' => 'date-time', 'required' => true ],
                        'timezone' => [ 'type' => 'string', 'required' => true ],
                        'duration_minutes' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 1440 ],
                        'idempotency_key' => [ 'type' => 'string', 'required' => true ],
                    ],
                    'iarf_mcp' => [ 'summary' => 'Create one administrator-owned standalone Zoom meeting.' ],
                ] ],
                '/iarf-lms/v1/admin/instructors' => [
                    [
                        'methods' => [ 'GET' => true ],
                        'args' => [ 'search' => [ 'type' => 'string' ], 'per_page' => [ 'type' => 'integer' ], 'page' => [ 'type' => 'integer' ] ],
                        'iarf_mcp' => [ 'summary' => 'List global LMS course authors.' ],
                    ],
                    [
                        'methods' => [ 'POST' => true ],
                        'args' => [ 'user_id' => [ 'type' => 'integer', 'required' => true ], 'reason' => [ 'type' => 'string' ] ],
                        'iarf_mcp' => [ 'summary' => 'Grant global LMS course-author access.' ],
                    ],
                ],
                '/iarf-lms/v1/admin/instructor-candidates' => [ [
                    'methods' => [ 'GET' => true ],
                    'args' => [ 'search' => [ 'type' => 'string' ], 'per_page' => [ 'type' => 'integer' ], 'page' => [ 'type' => 'integer' ] ],
                    'iarf_mcp' => [ 'summary' => 'List eligible global LMS course authors.' ],
                ] ],
                '/iarf-lms/v1/admin/instructors/(?P<id>\\d+)' => [ [
                    'methods' => [ 'DELETE' => true ],
                    'args' => [ 'id' => [ 'type' => 'integer', 'required' => true ], 'reason' => [ 'type' => 'string' ] ],
                    'iarf_mcp' => [ 'summary' => 'Revoke global LMS course-author access.' ],
                ] ],
                '/wp/v2/posts' => [ [ 'methods' => [ 'GET' => true, 'POST' => true ] ] ],
                '/wp/v2/posts/(?P<id>[\d]+)' => [ [ 'methods' => [ 'GET' => true, 'POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true ] ] ],
                '/wp/v2/users/(?P<id>\d+)/application-passwords' => [ [ 'methods' => [ 'GET' => true ] ] ],
                '/unrelated/v1/secrets' => [ [ 'methods' => [ 'GET' => true ] ] ],
            ];
            return array_merge( $routes, (array) $GLOBALS['mcp_test_extra_routes'] );
        }
    };
}

function rest_do_request( $request ) {
    $GLOBALS['mcp_test_internal_requests'][] = $request;
    $path = $request->get_route();
    if ( '/iarf/v1/admin/profile-fields/denied' === $path ) {
        return new WP_REST_Response( [ 'code' => 'profile_management_forbidden', 'message' => 'Profile management requires administrator access.' ], 403 );
    }
    if ( $GLOBALS['mcp_test_profile_settings_forbidden'] && '/iarf/v1/admin/registration-policy' === $path ) {
        return new WP_REST_Response( [ 'code' => 'registration_settings_forbidden', 'message' => 'Administrator access is required.' ], 403 );
    }
    if ( '/iarf/v1/admin/registration-form' === $path && 'GET' === $request->get_method() ) {
        $composition = [ 'title' => 'Register', 'description' => '', 'sections' => [], 'form_key' => 'main', 'schema_version' => 2 ];
        return new WP_REST_Response( [
            'configuration_revision' => str_repeat( 'a', 64 ),
            'native_signature' => str_repeat( 'b', 64 ),
            'catalogue_revision' => str_repeat( 'c', 64 ),
            'enabled' => true,
            'draft' => $composition,
            'draft_compilation' => [ 'ok' => true, 'schema' => [ 'revision' => str_repeat( 'd', 64 ) ], 'error_code' => null, 'errors' => [] ],
            'active_revision' => str_repeat( 'd', 64 ),
            'active_composition' => [ 'schema_version' => 2, 'form_key' => 'main', 'title' => 'Register', 'description' => '', 'sections' => [] ],
            'active_compilation' => [ 'ok' => true, 'schema' => [ 'revision' => str_repeat( 'd', 64 ) ], 'error_code' => null, 'errors' => [] ],
            'history' => [ [ 'revision' => str_repeat( 'd', 64 ), 'status' => 'available', 'published_at' => '2026-01-01 00:00:00', 'published_by' => 7, 'published_by_name' => 'Admin User' ] ],
        ], 200 );
    }
    if ( IARF_MCP_Profile_Policy::is_profile_family_path( $path ) ) {
        return new WP_REST_Response( [
            'path' => $path,
            'method' => $request->get_method(),
            'body' => $request->body_params,
            'idempotency_key' => $request->get_header( 'Idempotency-Key' ),
        ], 200 );
    }
    if ( $path === '/iarf/v1/me' ) {
        return new WP_REST_Response( [
            'id' => 7,
            'login' => 'admin',
            'slug' => 'admin',
            'name' => 'Admin User',
            'roles' => [ 'administrator' ],
            'capabilities' => [ 'manage_options' ],
            'account_state' => 'approved',
            'policy_version' => '2026-08-19.1',
            'permissions' => [ 'manage_site' => [ 'allowed' => true ] ],
            'mcp_scope' => [ 'gateway_access' => true, 'route_authorization' => 'per-route', 'allowed_actions' => [ 'manage_site' ] ],
        ], 200 );
    }
    if ( $path === '/iarf/v1/groups' ) {
        return new WP_REST_Response( [
            [ 'id' => 1, 'name' => 'One', 'meta' => [ 'slug' => 'one', 'hidden' => 'x' ], 'members' => [
                [ 'id' => 11, 'email' => 'hidden@example.test', 'profile' => [ 'slug' => 'member-one', 'bio' => 'hidden' ] ],
                [ 'id' => 12, 'email' => 'hidden@example.test', 'profile' => [ 'slug' => 'member-two', 'bio' => 'hidden' ] ],
            ] ],
            [ 'id' => 2, 'name' => 'Two', 'meta' => [ 'slug' => 'two', 'hidden' => 'x' ], 'members' => [] ],
            [ 'id' => 3, 'name' => 'Three', 'meta' => [ 'slug' => 'three', 'hidden' => 'x' ], 'members' => [] ],
        ], 200, [ 'X-WP-Total' => '3', 'X-IARF-Has-More' => 'false', 'x-iarf-page' => '1', 'X-IARF-Per-Page' => '25', 'Set-Cookie' => 'must-not-leak' ] );
    }
    if ( $path === '/iarf/v1/groups/9' && $request->get_method() === 'GET' ) {
        return new WP_REST_Response( [ 'code' => 'forbidden', 'message' => 'No.' ], 403 );
    }
    if ( $path === '/iarf-lms/v1/courses' && $request->get_method() === 'POST' ) {
        return new WP_REST_Response( [ 'id' => 91, 'received' => $request->body_params ], 201, [ 'Location' => '/iarf-lms/v1/courses/91' ] );
    }
    if ( $path === '/iarf-lms/v1/courses/41/pages/9' && $request->get_method() === 'PUT' ) {
        return new WP_REST_Response( [ 'code' => 'publication_candidate_active', 'message' => 'A publication is in progress.', 'data' => [ 'status' => 409, 'since' => '2026-12-06T10:00:00Z' ] ], 409 );
    }
    if ( $path === '/iarf-lms/v1/settings' && $request->get_method() === 'GET' ) {
        return new WP_REST_Response( [
            'partner_learning_enabled' => false,
            'partner_learning_collection_id' => 731,
            'partner_learning_ready' => true,
            'partner_learning_status' => 'disabled',
            'partner_learning_provider_count' => 2,
            'partner_learning_item_count' => 9,
            'unrelated_setting' => 'must-not-leak',
        ], 200 );
    }
    if ( $path === '/iarf-lms/v1/partner-learning' && $request->get_method() === 'GET' ) {
        return new WP_REST_Response( [ 'enabled' => false, 'status' => 'disabled', 'providers' => [] ], 200 );
    }
    if ( $path === '/iarf/v1/activity' && $request->get_method() === 'POST' ) {
        return new WP_REST_Response( [
            'preview' => ! empty( $request->body_params['dry_run'] ),
            'mutated' => false,
            'received' => $request->body_params,
        ], 200 );
    }
    return new WP_REST_Response( [ 'path' => $path, 'method' => $request->get_method() ], 200 );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-zoom-tools.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/client-address.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php';

function assert_mcp( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "MCP server test failed: {$message}\n" );
        exit( 1 );
    }
}

function mcp_request( array $message, array $headers = [] ): WP_REST_Request {
    $request = new WP_REST_Request( 'POST', IARF_MCP_Server::ROUTE );
    $request->set_body( json_encode( $message ) );
    foreach ( $headers as $name => $value ) $request->set_header( $name, $value );
    return $request;
}

function mcp_rpc( string $method, array $params = [], int $id = 1, array $headers = [] ): WP_REST_Response {
    return IARF_MCP_Server::handle_post( mcp_request( [
        'jsonrpc' => '2.0',
        'id' => $id,
        'method' => $method,
        'params' => $params,
    ], $headers ) );
}

IARF_MCP_Server::register_hooks();
assert_mcp( count( array_filter( $GLOBALS['mcp_test_actions'], static fn( $entry ) => $entry['hook'] === 'rest_api_init' ) ) === 1, 'REST registration hook was not added exactly once' );
assert_mcp( count( array_filter( $GLOBALS['mcp_test_actions'], static fn( $entry ) => $entry['hook'] === 'wp_mcp_connect_resources' ) ) === 1, 'optional resource registration hook was not added exactly once' );
assert_mcp( count( array_filter( $GLOBALS['mcp_test_filters'], static fn( $entry ) => in_array( $entry['hook'], [ 'rest_post_dispatch', 'rest_pre_serve_request' ], true ) ) ) === 2, 'transport filters were not registered' );
assert_mcp( count( array_filter( $GLOBALS['mcp_test_filters'], static fn( $entry ) => $entry['hook'] === 'free_library_oauth_delegation_sources' ) ) === 1, 'optional Library source was not registered exactly once' );
IARF_MCP_Server::register_routes();
assert_mcp( count( $GLOBALS['mcp_test_routes_registered'] ) === 1, 'MCP route was not registered exactly once' );
assert_mcp( $GLOBALS['mcp_test_routes_registered'][0]['namespace'] === 'iarf-mcp/v1', 'MCP namespace changed' );
assert_mcp( count( $GLOBALS['mcp_test_routes_registered'][0]['definition'] ) === 3, 'POST, GET, and DELETE transports must be registered' );

$permission_request = new WP_REST_Request( 'POST', IARF_MCP_Server::ROUTE );
$GLOBALS['mcp_test_app_password'] = null;
$permission = IARF_MCP_Server::check_permission( $permission_request );
assert_mcp( is_wp_error( $permission ) && $permission->get_error_data()['status'] === 401, 'cookie-only authentication was not rejected' );

$GLOBALS['mcp_test_app_password'] = 'app-password-uuid';
$GLOBALS['mcp_test_admin'] = false;
$permission = IARF_MCP_Server::check_permission( $permission_request );
assert_mcp( is_wp_error( $permission ) && $permission->get_error_data()['status'] === 403, 'non-admin Application Password was not rejected' );

$GLOBALS['mcp_test_admin'] = true;
assert_mcp( IARF_MCP_Server::check_permission( $permission_request ) === true, 'admin Application Password was not accepted' );
$permission_request->set_header( 'Origin', 'https://evil.test' );
$permission = IARF_MCP_Server::check_permission( $permission_request );
assert_mcp( is_wp_error( $permission ) && $permission->get_error_code() === 'iarf_mcp_invalid_origin', 'foreign Origin was not rejected' );
$permission_request->set_header( 'Origin', 'https://iarf.test' );
assert_mcp( IARF_MCP_Server::check_permission( $permission_request ) === true, 'same-site Origin was not accepted' );

$initialize = mcp_rpc( 'initialize', [
    'protocolVersion' => '2025-11-25',
    'capabilities' => [],
    'clientInfo' => [ 'name' => 'test', 'version' => '1' ],
] );
$initialize_data = $initialize->get_data();
assert_mcp( $initialize->get_status() === 200, 'initialize did not return HTTP 200' );
assert_mcp( $initialize_data['result']['protocolVersion'] === '2025-11-25', 'latest protocol was not negotiated' );
assert_mcp( isset( $initialize_data['result']['capabilities']['tools'] ), 'tool capability missing from initialize' );
assert_mcp( strpos( $initialize_data['result']['instructions'], 'Writes are immediate' ) !== false, 'server instructions do not guide safe writes' );
assert_mcp( strpos( $initialize_data['result']['instructions'], 'Read /iarf/v1/me to confirm the actor' ) !== false, 'server instructions do not require current-actor confirmation before writes' );
assert_mcp( strpos( $initialize_data['result']['instructions'], 'network://activity/guidance' ) !== false, 'server instructions omit activity guidance' );

$july_initialize = mcp_rpc( 'initialize', [ 'protocolVersion' => '2026-07-28' ], 20, [ 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'initialize' ] );
assert_mcp( $july_initialize->get_status() === 200, 'July-shaped initialize should remain on the legacy compatibility path' );
assert_mcp( $july_initialize->get_data()['result']['protocolVersion'] === '2025-11-25', 'July-shaped initialize should negotiate down to the latest legacy revision' );

$modern_discover = mcp_request( [
    'jsonrpc' => '2.0',
    'id' => 21,
    'method' => 'server/discover',
    'params' => [
        '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientInfo' => [ 'name' => 'modern-test', 'version' => '1' ],
            'io.modelcontextprotocol/clientCapabilities' => [],
        ],
    ],
], [
    'Accept' => 'application/json, text/event-stream',
    'MCP-Protocol-Version' => '2026-07-28',
    'Mcp-Method' => 'server/discover',
] );
$modern_discover = IARF_MCP_Server::handle_post( $modern_discover );
assert_mcp( $modern_discover->get_status() === 200, 'modern server/discover should succeed' );
assert_mcp( $modern_discover->get_data()['result']['supportedVersions'] === [ '2026-07-28' ], 'modern discovery should advertise only the July revision' );
assert_mcp( $modern_discover->get_data()['result']['resultType'] === 'complete', 'modern discovery should use the complete result envelope' );

$legacy_routing_headers = mcp_rpc( 'ping', [], 22, [ 'MCP-Protocol-Version' => '2025-11-25', 'Mcp-Method' => 'ping', 'Mcp-Name' => 'ignored' ] );
assert_mcp( $legacy_routing_headers->get_status() === 200, 'legacy routing headers must not force modern validation' );

$invalid_protocol = mcp_rpc( 'ping', [], 2, [ 'MCP-Protocol-Version' => '2099-01-01' ] );
assert_mcp( $invalid_protocol->get_status() === 400, 'unsupported protocol header was not rejected at transport level' );

$notification = mcp_request( [ 'jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => [] ] );
$notification_response = IARF_MCP_Server::handle_post( $notification );
assert_mcp( $notification_response->get_status() === 202, 'notification did not return HTTP 202' );
assert_mcp( IARF_MCP_Server::serve_empty_response( false, $notification_response, $notification, null ) === true, 'notification body was not suppressed' );

$tools = mcp_rpc( 'tools/list', [], 3 )->get_data()['result']['tools'];
$tool_names = array_column( $tools, 'name' );
assert_mcp( $tool_names === [
    'network_discover', 'network_read', 'network_preview', 'network_write', 'network_delete', 'network_batch', 'network_profile_command',
    'network_lms_settings',
    'network_lms_courses', 'network_lms_syllabus', 'network_lms_pages', 'network_lms_resources', 'network_lms_covers', 'network_lms_translations', 'network_lms_learning',
    'network_lms_assessments', 'network_lms_grading', 'network_lms_certificates', 'network_lms_global_authors', 'network_lms_staff',
    'network_lms_enrollments', 'network_lms_media',
    'network_meeting_drafts',
    'network_zoom_meetings', 'network_zoom_read', 'network_zoom_transcript',
], 'stable first-class tool set changed: ' . wp_json_encode( $tool_names ) );
foreach ( $tools as $tool ) {
    assert_mcp( isset( $tool['inputSchema']['type'] ) && 'object' === $tool['inputSchema']['type'], 'Every MCP tool inputSchema must declare top-level type=object for SDK compatibility: ' . $tool['name'] );
    assert_mcp( isset( $tool['outputSchema']['type'] ) && 'object' === $tool['outputSchema']['type'], 'Every MCP tool must advertise an object outputSchema: ' . $tool['name'] );
    $presentation_text = ( $tool['title'] ?? '' ) . ' ' . ( $tool['description'] ?? '' );
    $presentation_text = preg_replace( '#/iarf/v1/activity\b#i', '', $presentation_text );
    assert_mcp( preg_match( '/\bIARF\b/i', $presentation_text ) !== 1, 'Public tool presentation contains the former product brand: ' . $tool['name'] );
}
$activity_publication_tool_descriptions = [];
foreach ( $tools as $tool ) {
    if ( in_array( $tool['name'], [ 'network_write', 'network_batch' ], true ) ) {
        $activity_publication_tool_descriptions[ $tool['name'] ] = (string) ( $tool['description'] ?? '' );
    }
}
assert_mcp( count( $activity_publication_tool_descriptions ) === 2, 'write and batch tool descriptions were not both available for activity guidance checks' );
foreach ( $activity_publication_tool_descriptions as $tool_name => $description ) {
    assert_mcp( strpos( $description, '/iarf/v1/activity' ) !== false, $tool_name . ' description omitted the canonical activity publication route' );
    assert_mcp( strpos( $description, 'notification_mode' ) !== false, $tool_name . ' description omitted the explicit notification policy field' );
}
$initialize_instruction_prefix = substr( (string) $initialize_data['result']['instructions'], 0, 512 );
assert_mcp( strpos( $initialize_instruction_prefix, '/iarf/v1/activity' ) !== false, 'the first 512 instruction characters omitted the canonical activity publication route' );
assert_mcp( strpos( $initialize_instruction_prefix, 'notification_mode' ) !== false, 'the first 512 instruction characters omitted notification_mode' );
assert_mcp( $tools[5]['inputSchema']['properties']['operations']['items']['properties']['method']['enum'] === [ 'GET', 'POST', 'PUT', 'PATCH' ], 'batch operations must exclude DELETE' );
assert_mcp( $tools[0]['annotations']['readOnlyHint'] === true, 'discovery must be annotated read-only' );
assert_mcp( $tools[2]['annotations']['readOnlyHint'] === true && $tools[2]['annotations']['destructiveHint'] === false, 'preview must be annotated read-only' );
assert_mcp( $tools[3]['annotations']['destructiveHint'] === true, 'writes must prompt under destructive-aware clients' );
assert_mcp( isset( $tools[5]['inputSchema']['properties']['operations']['items']['properties']['fields'] ), 'batch operations do not expose fields projection' );
assert_mcp( isset( $tools[5]['inputSchema']['properties']['operations']['items']['properties']['max_items'] ), 'batch operations do not expose max_items projection' );
$profile_command_tool = $tools[6];
assert_mcp( $profile_command_tool['inputSchema']['additionalProperties'] === false, 'profile command accepts unsupported top-level fields' );
assert_mcp( $profile_command_tool['inputSchema']['properties']['action']['enum'] === [ 'read_fields', 'read_form', 'read_integrations', 'preview_field', 'update_field', 'create_field', 'preview_form', 'save_draft', 'publish', 'restore', 'set_enabled', 'test_form', 'draft_operations', 'preview_draft_operations', 'read_policy', 'save_policy', 'read_identity_settings', 'save_identity_settings', 'preview_integrations', 'save_integrations' ], 'profile command action set changed' );
assert_mcp( [ 'summary', 'full' ] === ( $profile_command_tool['inputSchema']['properties']['view']['enum'] ?? [] ) && 'summary' === ( $profile_command_tool['inputSchema']['properties']['view']['default'] ?? null ), 'profile command view selector changed' );
assert_mcp( ! isset( $profile_command_tool['inputSchema']['oneOf'] ) && 'object' === ( $profile_command_tool['inputSchema']['properties']['body']['type'] ?? '' ) && [ 'action' ] === $profile_command_tool['inputSchema']['required'], 'profile command catalogue entry carries per-action body contracts instead of an open body object' );
assert_mcp( strlen( wp_json_encode( $profile_command_tool ) ) <= 4096, 'profile command catalogue entry exceeded its size budget: ' . strlen( wp_json_encode( $profile_command_tool ) ) . ' bytes' );
foreach ( $profile_command_tool['inputSchema']['properties']['action']['enum'] as $profile_action ) {
    assert_mcp( str_contains( $profile_command_tool['description'], $profile_action ), "profile command description omits the {$profile_action} action" );
}
assert_mcp( str_contains( $profile_command_tool['description'], 'network://profiles/schema/{action}' ), 'profile command description does not say where the exact fields are' );
assert_mcp( ! isset( $profile_command_tool['inputSchema']['properties']['method'] ), 'profile command exposes caller-selected REST methods' );

// The exact contract of every action is served as a resource, as the server validates it.
$profile_schema_read = static function ( string $uri, int $id ) {
    $data = mcp_rpc( 'resources/read', [ 'uri' => $uri ], $id )->get_data();
    return isset( $data['result']['contents'][0]['text'] ) ? [ $data['result']['contents'][0], json_decode( $data['result']['contents'][0]['text'], true ) ] : [ $data, null ];
};
[ $profile_index_content, $profile_index ] = $profile_schema_read( 'network://profiles/schema', 700 );
assert_mcp( array_keys( $profile_index['actions'] ?? [] ) === $profile_command_tool['inputSchema']['properties']['action']['enum'], 'profile schema index does not list every action' );
assert_mcp( 'network://profiles/schema/update_field' === $profile_index['actions']['update_field']['schema'] && [ 'action', 'field_key', 'body', 'idempotency_key' ] === $profile_index['actions']['update_field']['required'], 'profile schema index does not say where an action is described or what it requires' );
assert_mcp( 'application/json' === $profile_index_content['mimeType'] && 'network://profiles/schema' === $profile_index_content['uri'], 'profile schema index is not served as JSON at its canonical URI' );
$profile_schemas = [];
$profile_schema_json = '';
foreach ( $profile_command_tool['inputSchema']['properties']['action']['enum'] as $position => $profile_action ) {
    [ $content, $profile_schemas[ $profile_action ] ] = $profile_schema_read( 'network://profiles/schema/' . $profile_action, 701 + $position );
    $profile_schema_json .= $content['text'] ?? '';
    assert_mcp( 'network://profiles/schema/' . $profile_action === ( $content['uri'] ?? '' ) && [ $profile_action ] === ( $profile_schemas[ $profile_action ]['properties']['action']['enum'] ?? [] ), "profile schema resource for {$profile_action} does not describe that action alone" );
    $expected_body = IARF_Profile_Request_Schemas::body_schema( $profile_action );
    assert_mcp( json_decode( (string) wp_json_encode( $expected_body ), true ) === ( $profile_schemas[ $profile_action ]['properties']['body'] ?? null ), "profile schema resource for {$profile_action} does not carry its exact body contract" );
    assert_mcp( false === $profile_schemas[ $profile_action ]['additionalProperties'], "profile schema resource for {$profile_action} accepts unknown top-level fields" );
}
assert_mcp( [ 'group_id', 'native_type', 'name', 'description', 'order', 'choices' ] === array_keys( $profile_schemas['create_field']['properties']['body']['properties']['definition']['properties'] ?? [] ), 'profile create definition schema drifted from its exact native field contract' );
assert_mcp( [ 'name', 'description', 'native_required', 'order', 'choices', 'visibility', 'member_types' ] === array_keys( $profile_schemas['update_field']['properties']['body']['properties']['definition']['anyOf'][0]['properties'] ?? [] ), 'profile update definition schema drifted from its exact native patch contract' );
assert_mcp( in_array( 'idempotency_key', $profile_schemas['create_field']['required'], true ) && in_array( 'idempotency_key', $profile_schemas['update_field']['required'], true ), 'native field idempotency key is not required by the action schema' );
assert_mcp( [ 'integrations', 'configuration_revision', 'native_signature', 'impact_token' ] === array_keys( $profile_schemas['save_integrations']['properties']['body']['properties'] ?? [] ), 'integration save schema omitted its closed CAS body' );
assert_mcp( false === strpos( $profile_schema_json, 'client_secret' ) && false === strpos( $profile_schema_json, 'access_token' ), 'Profile command schema exposed provider credential fields.' );
$unknown_profile_schema = mcp_rpc( 'resources/read', [ 'uri' => 'network://profiles/schema/delete_everything' ], 722 )->get_data();
assert_mcp( -32602 === ( $unknown_profile_schema['error']['code'] ?? null ), 'an unknown action returned a profile schema' );

$field_idempotency_key = 'stable-field-create-0001';
$profile_create_body = [ 'definition' => [ 'name' => 'Country' ], 'policy' => [ 'enabled' => true ] ];
$profile_create = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [
        'action' => 'create_field',
        'body' => $profile_create_body,
        'idempotency_key' => $field_idempotency_key,
    ],
], 520 )->get_data()['result'];
assert_mcp( $profile_create['isError'] === false && $profile_create['structuredContent']['data']['path'] === '/iarf/v1/admin/profile-fields', 'profile field create did not use the bounded REST dispatcher' );
$profile_create_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $profile_create_request->get_method() === 'POST' && $profile_create_request->get_route() === '/iarf/v1/admin/profile-fields', 'profile create used the wrong method or path' );
assert_mcp( $profile_create_request->get_header( 'Idempotency-Key' ) === $field_idempotency_key, 'profile create did not forward Idempotency-Key' );
assert_mcp( $profile_create_request->body_params === $profile_create_body, 'profile create changed the exact command body' );

$profile_update_body = [ 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ), 'impact_token' => str_repeat( 'c', 64 ), 'definition' => [], 'policy' => [] ];
$profile_update = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [
        'action' => 'update_field',
        'field_key' => 'profile.country',
        'body' => $profile_update_body,
        'idempotency_key' => 'stable-field-update-0001',
    ],
], 521 )->get_data()['result'];
assert_mcp( $profile_update['isError'] === false, 'profile field update was rejected' );
$profile_update_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $profile_update_request->get_method() === 'PUT' && $profile_update_request->get_route() === '/iarf/v1/admin/profile-fields/profile.country', 'profile update used the wrong method or path' );
assert_mcp( $profile_update_request->get_header( 'Idempotency-Key' ) === 'stable-field-update-0001', 'profile update did not forward its idempotency key' );
assert_mcp( $profile_update_request->body_params === $profile_update_body, 'profile update changed the exact command body' );

$policy_settings_body = [ 'settings' => [ 'schema_version' => 1, 'approval_mode' => 'manual', 'notifications' => 'review', 'newsletter_integration' => false ], 'revision' => str_repeat( 'a', 64 ) ];
$identity_settings_body = [ 'settings' => [ 'schema_version' => 1, 'enabled' => false, 'required_fields' => [ 'profile.country' ], 'apply_to_existing' => false ], 'revision' => str_repeat( 'b', 64 ) ];
foreach ( [
    [ 'action' => 'read_policy', 'method' => 'GET', 'path' => '/iarf/v1/admin/registration-policy', 'body' => [] ],
    [ 'action' => 'read_identity_settings', 'method' => 'GET', 'path' => '/iarf/v1/admin/google-identity', 'body' => [] ],
    [ 'action' => 'save_policy', 'method' => 'PUT', 'path' => '/iarf/v1/admin/registration-policy', 'body' => $policy_settings_body ],
    [ 'action' => 'save_identity_settings', 'method' => 'PUT', 'path' => '/iarf/v1/admin/google-identity', 'body' => $identity_settings_body ],
] as $index => $settings_command) {
    $settings_result = mcp_rpc( 'tools/call', [
        'name' => 'network_profile_command',
        'arguments' => array_key_exists( 'body', $settings_command ) && [] !== $settings_command['body']
            ? [ 'action' => $settings_command['action'], 'body' => $settings_command['body'] ]
            : [ 'action' => $settings_command['action'] ],
    ], 540 + $index )->get_data()['result'];
    assert_mcp( $settings_result['isError'] === false, $settings_command['action'] . ' was rejected by the focused profile command' );
    $settings_request = end( $GLOBALS['mcp_test_internal_requests'] );
    assert_mcp( $settings_request->get_method() === $settings_command['method'] && $settings_request->get_route() === $settings_command['path'], $settings_command['action'] . ' used an unexpected route or method' );
    assert_mcp( $settings_request->body_params === $settings_command['body'] && '' === $settings_request->get_header( 'Idempotency-Key' ), $settings_command['action'] . ' changed the body or invented idempotency' );
    if ( 'read_identity_settings' === $settings_command['action'] ) {
        $identity_result_json = wp_json_encode( $settings_result['structuredContent'] );
        assert_mcp( false === strpos( $identity_result_json, 'client_secret' ) && false === strpos( $identity_result_json, 'access_token' ), 'Identity settings response exposed provider credential fields.' );
    }
}

$profile_integrations = [ 'controls' => [], 'consents' => [], 'transforms' => [] ];
$profile_integration_preview_body = [ 'integrations' => $profile_integrations, 'configuration_revision' => str_repeat( 'a', 64 ), 'native_signature' => str_repeat( 'b', 64 ) ];
$profile_integration_save_body = $profile_integration_preview_body + [ 'impact_token' => str_repeat( 'c', 64 ) ];
foreach ( [
    [ 'action' => 'read_integrations', 'method' => 'GET', 'path' => '/iarf/v1/admin/registration-integrations', 'body' => [] ],
    [ 'action' => 'preview_integrations', 'method' => 'POST', 'path' => '/iarf/v1/admin/registration-integrations/preview', 'body' => $profile_integration_preview_body ],
    [ 'action' => 'save_integrations', 'method' => 'PUT', 'path' => '/iarf/v1/admin/registration-integrations', 'body' => $profile_integration_save_body ],
] as $integration_command) {
    $arguments = [ 'action' => $integration_command['action'] ];
    if ( [] !== $integration_command['body'] ) $arguments['body'] = $integration_command['body'];
    $result = mcp_rpc( 'tools/call', [ 'name' => 'network_profile_command', 'arguments' => $arguments ], 570 + array_search( $integration_command['action'], [ 'read_integrations', 'preview_integrations', 'save_integrations' ], true ) )->get_data()['result'];
    assert_mcp( $result['isError'] === false && $result['structuredContent']['data']['method'] === $integration_command['method'] && $result['structuredContent']['data']['path'] === $integration_command['path'], $integration_command['action'] . ' did not map to its exact internal route' );
    $integration_request = end( $GLOBALS['mcp_test_internal_requests'] );
    assert_mcp( $integration_request->body_params === $integration_command['body'] && '' === $integration_request->get_header( 'Idempotency-Key' ), $integration_command['action'] . ' changed its body or invented field idempotency' );
}

$generic_integration_write = mcp_rpc( 'tools/call', [ 'name' => 'network_write', 'arguments' => [ 'path' => '/iarf/v1/admin/registration-integrations', 'method' => 'PUT', 'body' => $profile_integration_save_body ] ], 574 )->get_data()['result'];
assert_mcp( $generic_integration_write['isError'] === false && 'PUT' === $generic_integration_write['structuredContent']['data']['method'] && '/iarf/v1/admin/registration-integrations' === $generic_integration_write['structuredContent']['data']['path'], 'generic integration writes lost existing route support' );
$generic_field_writes = [];
foreach ( [
    [ 'path' => '/iarf/v1/admin/profile-fields', 'method' => 'POST', 'body' => $profile_create_body ],
    [ 'path' => '/iarf/v1/admin/profile-fields/profile.country', 'method' => 'PUT', 'body' => $profile_update_body ],
] as $index => $generic_field_write ) {
    $before_generic_field_write = count( $GLOBALS['mcp_test_internal_requests'] );
    $generic_field_writes[] = mcp_rpc( 'tools/call', [ 'name' => 'network_write', 'arguments' => $generic_field_write ], 575 + $index )->get_data()['result'];
    assert_mcp( $generic_field_writes[ $index ]['isError'] === true && 403 === $generic_field_writes[ $index ]['structuredContent']['status'] && $before_generic_field_write === count( $GLOBALS['mcp_test_internal_requests'] ), 'generic writes bypassed field idempotency for ' . $generic_field_write['method'] );
}

$settings_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/registration-policy', 'detail' => 'schema' ] ], 544 )->get_data()['result']['structuredContent'];
assert_mcp( 1 === $settings_schema['total'] && [ 'GET', 'PUT' ] === $settings_schema['routes'][0]['methods'], 'registration policy discovery did not expose only GET and PUT' );
$identity_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/google-identity', 'detail' => 'schema' ] ], 545 )->get_data()['result']['structuredContent'];
assert_mcp( 1 === $identity_schema['total'] && [ 'GET', 'PUT' ] === $identity_schema['routes'][0]['methods'], 'identity settings discovery did not expose only GET and PUT' );
$profile_create_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/profile-fields', 'method' => 'POST', 'detail' => 'schema' ] ], 578 )->get_data()['result']['structuredContent'];
$profile_create_route = array_values( array_filter( $profile_create_schema['routes'], static fn( $route ) => '/iarf/v1/admin/profile-fields' === $route['path'] ) )[0] ?? [];
assert_mcp( [ 'definition', 'policy', 'semantic_role', 'configuration_revision', 'native_signature' ] === array_keys( $profile_create_route['endpoints'][0]['arguments'] ?? [] ), 'profile field create schema discovery returned no closed mutation envelope' );
assert_mcp( true === ( $profile_create_route['endpoints'][0]['arguments']['definition']['argumentRequired'] ?? false ), 'profile field create definition is not marked required in schema discovery' );
assert_mcp( empty( $profile_create_route['endpoints'][0]['arguments']['semantic_role']['argumentRequired'] ), 'the field role must stay optional for callers that do not know it' );
$profile_update_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/profile-fields/', 'method' => 'PUT', 'detail' => 'schema' ] ], 579 )->get_data()['result']['structuredContent'];
$profile_update_route = array_values( array_filter( $profile_update_schema['routes'], static fn( $route ) => '/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})' === $route['path'] ) )[0] ?? [];
assert_mcp( [ 'definition', 'policy', 'semantic_role', 'configuration_revision', 'native_signature', 'impact_token' ] === array_keys( $profile_update_route['endpoints'][0]['arguments'] ?? [] ), 'profile field update schema discovery returned no guarded mutation envelope' );
assert_mcp( isset( $profile_update_route['endpoints'][0]['arguments']['definition']['anyOf'] ), 'policy-only nullable definition disappeared from update schema discovery' );
$profile_preview_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/profile-fields/', 'method' => 'POST', 'detail' => 'schema' ] ], 580 )->get_data()['result']['structuredContent'];
$profile_preview_route = array_values( array_filter( $profile_preview_schema['routes'], static fn( $route ) => '/iarf/v1/admin/profile-fields/(?P<field_key>[a-z][a-z0-9_.-]{1,127})/preview' === $route['path'] ) )[0] ?? [];
assert_mcp( isset( $profile_preview_route['endpoints'][0]['arguments']['definition']['anyOf'] ), 'field preview schema discovery returned no definition contract' );
$form_preview_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/registration-form/preview', 'method' => 'POST', 'detail' => 'schema' ] ], 581 )->get_data()['result']['structuredContent'];
assert_mcp( 1 === $form_preview_schema['total'] && [ 'composition', 'configuration_revision', 'native_signature' ] === array_keys( $form_preview_schema['routes'][0]['endpoints'][0]['arguments'] ), 'form preview schema discovery returned no composition envelope' );
$form_draft_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/registration-form/draft', 'method' => 'PUT', 'detail' => 'schema' ] ], 582 )->get_data()['result']['structuredContent'];
assert_mcp( 1 === $form_draft_schema['total'] && [ 1, 2 ] === ( $form_draft_schema['routes'][0]['endpoints'][0]['arguments']['composition']['properties']['schema_version']['enum'] ?? [] ), 'form draft schema discovery returned no versioned composition contract' );
$integration_write_schema = mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/admin/registration-integrations', 'method' => 'PUT', 'detail' => 'schema' ] ], 583 )->get_data()['result']['structuredContent'];
$integration_write_route = array_values( array_filter( $integration_write_schema['routes'], static fn( $route ) => '/iarf/v1/admin/registration-integrations' === $route['path'] ) )[0] ?? [];
assert_mcp( [ 'integrations', 'configuration_revision', 'native_signature', 'impact_token' ] === array_keys( $integration_write_route['endpoints'][0]['arguments'] ?? [] ), 'integration CAS schema discovery returned no exact write envelope' );
$before_identity_public_route = count( $GLOBALS['mcp_test_internal_requests'] );
foreach ( [ '/iarf/v1/admin/google-identity/callback', '/iarf/v1/identity/google/start', '/iarf/v1/identity/google/callback', '/iarf/v1/identity/google/session', '/iarf/v1/identity/google/claims', '/iarf/v1/identity/google/login' ] as $identity_index => $identity_public_path ) {
    $identity_public_route = mcp_rpc( 'tools/call', [ 'name' => 'network_read', 'arguments' => [ 'path' => $identity_public_path ] ], 560 + $identity_index )->get_data()['result'];
    assert_mcp( $identity_public_route['isError'] === true && 403 === $identity_public_route['structuredContent']['status'], 'Google callback/session route entered the MCP allowlist: ' . $identity_public_path );
}
assert_mcp( $before_identity_public_route === count( $GLOBALS['mcp_test_internal_requests'] ), 'Google public identity route reached REST dispatch.' );
$settings_preview = mcp_rpc( 'tools/call', [ 'name' => 'network_preview', 'arguments' => [ 'path' => '/iarf/v1/admin/google-identity', 'body' => $identity_settings_body ] ], 547 )->get_data()['result'];
assert_mcp( $settings_preview['isError'] === true && 403 === $settings_preview['structuredContent']['status'], 'Google settings were exposed through network_preview' );
$before_wrong_settings_method = count( $GLOBALS['mcp_test_internal_requests'] );
$settings_post = mcp_rpc( 'tools/call', [ 'name' => 'network_write', 'arguments' => [ 'path' => '/iarf/v1/admin/registration-policy', 'method' => 'POST', 'body' => $policy_settings_body ] ], 549 )->get_data()['result'];
assert_mcp( $settings_post['isError'] === true && 403 === $settings_post['structuredContent']['status'] && $before_wrong_settings_method === count( $GLOBALS['mcp_test_internal_requests'] ), 'Non-GET/PUT registration settings method reached REST dispatch.' );
$GLOBALS['mcp_test_profile_settings_forbidden'] = true;
$settings_permission_error = mcp_rpc( 'tools/call', [ 'name' => 'network_profile_command', 'arguments' => [ 'action' => 'read_policy' ] ], 548 )->get_data()['result'];
assert_mcp( $settings_permission_error['isError'] === true && 403 === $settings_permission_error['structuredContent']['status'] && 'registration_settings_forbidden' === $settings_permission_error['structuredContent']['data']['code'], 'Registration settings permission error was not preserved through MCP.' );
$GLOBALS['mcp_test_profile_settings_forbidden'] = false;

$before_invalid_profile_command = count( $GLOBALS['mcp_test_internal_requests'] );
$invalid_profile_command = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [ 'action' => 'read_form', 'method' => 'DELETE' ],
], 522 )->get_data()['result'];
assert_mcp( $invalid_profile_command['isError'] === true && $invalid_profile_command['structuredContent']['status'] === 400, 'profile command accepted an unsupported action field or method' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_invalid_profile_command, 'invalid profile command reached REST dispatch' );

$before_unregistered_form_route = count( $GLOBALS['mcp_test_internal_requests'] );
$unregistered_form_test = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [ 'action' => 'test_form', 'body' => [ 'answers' => [] ] ],
], 523 )->get_data()['result'];
assert_mcp( $unregistered_form_test['isError'] === true && $unregistered_form_test['structuredContent']['status'] === 404, 'unregistered future form test route was dispatched' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_unregistered_form_route, 'unregistered form test reached rest_do_request' );

$GLOBALS['mcp_test_extra_routes'] = [
    '/iarf/v1/admin/registration-form/operations' => [ [ 'methods' => [ 'PATCH' => true ] ] ],
    '/iarf/v1/admin/registration-form/test' => [ [ 'methods' => [ 'POST' => true ] ] ],
];
$future_test = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [ 'action' => 'test_form', 'body' => [ 'answers' => [] ] ],
], 524 )->get_data()['result'];
assert_mcp( $future_test['isError'] === false && $future_test['structuredContent']['data']['path'] === '/iarf/v1/admin/registration-form/test', 'registered future form test did not use the bounded dispatcher' );
$future_operations = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [ 'action' => 'draft_operations', 'body' => [ 'operations' => [] ], 'view' => 'full' ],
], 525 )->get_data()['result'];
assert_mcp( $future_operations['isError'] === false && $future_operations['structuredContent']['data']['method'] === 'PATCH', 'registered future draft operations did not use PATCH through the dispatcher' );
$GLOBALS['mcp_test_extra_routes'] = [];

$operations_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [ 'action' => 'preview_draft_operations', 'body' => [ 'operations' => [] ], 'view' => 'full' ],
], 590 )->get_data()['result'];
assert_mcp( $operations_preview['isError'] === false && 'POST' === $operations_preview['structuredContent']['data']['method'] && '/iarf/v1/admin/registration-form/operations/preview' === $operations_preview['structuredContent']['data']['path'], 'operation preview did not use its POST preview route' );

$read_form_summary = mcp_rpc( 'tools/call', [ 'name' => 'network_profile_command', 'arguments' => [ 'action' => 'read_form' ] ], 591 )->get_data()['result'];
$form_summary_data = $read_form_summary['structuredContent']['data'];
assert_mcp( $read_form_summary['isError'] === false && 'summary' === $read_form_summary['structuredContent']['view'], 'read_form did not default to the summary view' );
assert_mcp( is_array( $form_summary_data ) && ! isset( $form_summary_data['active_composition'] ) && true === $form_summary_data['active_matches_draft'] && [ 'ok', 'error_code', 'errors' ] === array_keys( $form_summary_data['draft_compilation'] ), 'read_form summary must omit compiled schemas and an identical active composition' );
$read_form_full = mcp_rpc( 'tools/call', [ 'name' => 'network_profile_command', 'arguments' => [ 'action' => 'read_form', 'view' => 'full' ] ], 592 )->get_data()['result'];
assert_mcp( $read_form_full['isError'] === false && isset( $read_form_full['structuredContent']['data']['active_composition'], $read_form_full['structuredContent']['data']['draft_compilation']['schema'] ) && ! isset( $read_form_full['structuredContent']['view'] ), 'view full must preserve the complete REST payload' );

$summarise_profile_data = new ReflectionMethod( IARF_MCP_Server::class, 'summarise_profile_data' );
$summarise_profile_data->setAccessible( true );
$summarise_call = static fn( string $action, $data, bool $single_field = false ) => $summarise_profile_data->invoke( null, $action, $data, $single_field );
$draft_state = [
    'configuration_revision' => str_repeat( 'a', 64 ),
    'native_signature' => str_repeat( 'b', 64 ),
    'catalogue_revision' => str_repeat( 'c', 64 ),
    'enabled' => true,
    'active_revision' => str_repeat( 'd', 64 ),
    'draft' => [ 'form_key' => 'main', 'schema_version' => 2, 'title' => 'Register', 'description' => '', 'sections' => [] ],
    'draft_compilation' => [ 'ok' => true, 'schema' => [ 'revision' => str_repeat( 'd', 64 ) ], 'error_code' => null, 'errors' => [] ],
    'active_composition' => [ 'schema_version' => 2, 'title' => 'Register', 'form_key' => 'main', 'description' => '', 'sections' => [] ],
    'active_compilation' => [ 'ok' => false, 'schema' => null, 'error_code' => 'registration_unavailable', 'errors' => [] ],
    'history' => [ [ 'revision' => str_repeat( 'd', 64 ), 'status' => 'available', 'published_at' => '2026-01-01 00:00:00', 'published_by' => 7, 'published_by_name' => 'Admin User' ] ],
];
$matching_state = $summarise_call( 'read_form', $draft_state );
assert_mcp( true === $matching_state['active_matches_draft'] && ! isset( $matching_state['active_composition'] ) && [ 'ok', 'error_code', 'errors' ] === array_keys( $matching_state['active_compilation'] ) && $draft_state['history'] === $matching_state['history'], 'read_form summary must compare key-sorted compositions and keep history entries' );
$differing_state = $draft_state;
$differing_state['active_composition']['title'] = 'Previous register form';
$differing_summary = $summarise_call( 'read_form', $differing_state );
assert_mcp( false === $differing_summary['active_matches_draft'] && $differing_state['active_composition'] === $differing_summary['active_composition'], 'a differing active composition is retained in the summary' );
$many_choices = array_map( static fn( int $index ): array => [ 'value' => 'v' . $index, 'label' => 'Value ' . $index ], range( 1, 30 ) );
$catalogue_payload = [
    'catalogue' => [ 'fields' => [ 'profile.country' => [ 'field_key' => 'profile.country', 'choices' => $many_choices ] ] ],
    'groups' => [],
    'visibility_levels' => [],
    'member_types' => [],
    'integrations' => [ 'choice_sources' => [ 'core.countries' => array_map( static fn( int $index ): string => 'Country ' . $index, range( 1, 194 ) ) ], 'controls' => [], 'consents' => [] ],
];
$catalogue_summary = $summarise_call( 'read_fields', $catalogue_payload );
$summarised_choices = $catalogue_summary['catalogue']['fields']['profile.country']['choices_summary'] ?? [];
assert_mcp( ! isset( $catalogue_summary['catalogue']['fields']['profile.country']['choices'] ) && 30 === ( $summarised_choices['count'] ?? null ) && array_slice( $many_choices, 0, 5 ) === ( $summarised_choices['first'] ?? [] ) && true === ( $summarised_choices['truncated'] ?? null ), 'long field choices become a bounded summary marked as truncated' );
assert_mcp( 194 === ( $catalogue_summary['integrations']['choice_sources']['core.countries']['count'] ?? null ) && 5 === count( $catalogue_summary['integrations']['choice_sources']['core.countries']['first'] ?? [] ), 'choice sources become counts plus five entries' );
$single_field_payload = [ 'field_key' => 'profile.country', 'choices' => $many_choices ];
assert_mcp( $single_field_payload === $summarise_call( 'read_fields', $single_field_payload, true ), 'a single field read stays complete' );
$receipt = $summarise_call( 'save_draft', [ 'success' => true, 'state' => $draft_state ] );
assert_mcp( true === $receipt['success'] && $draft_state['configuration_revision'] === $receipt['configuration_revision'] && $draft_state['native_signature'] === $receipt['native_signature'] && $draft_state['active_revision'] === $receipt['active_revision'] && true === $receipt['enabled'] && [ 'ok', 'error_code', 'errors' ] === array_keys( $receipt['draft_compilation'] ) && true === $receipt['active_matches_draft'], 'form writes reduce to a receipt from the returned state' );
$preview_summary = $summarise_call( 'preview_form', [ 'ok' => true, 'schema' => [ 'revision' => 'x' ], 'error_code' => null, 'errors' => [] ] );
assert_mcp( [ 'ok', 'error_code', 'errors' ] === array_keys( $preview_summary ) && ! isset( $preview_summary['schema'] ), 'form preview summaries drop the compiled schema' );
$operations_summary = $summarise_call( 'preview_draft_operations', [ 'ok' => true, 'composition' => [ 'form_key' => 'main' ], 'compilation' => [ 'ok' => false, 'schema' => null, 'error_code' => 'registration_form_invalid', 'errors' => [ 'form' => 'Registration form is invalid.' ] ] ] );
assert_mcp( true === $operations_summary['ok'] && [ 'form_key' => 'main' ] === $operations_summary['composition'] && ! isset( $operations_summary['compilation']['schema'] ) && 'registration_form_invalid' === $operations_summary['compilation']['error_code'], 'operation preview summaries keep the composition and reduce the compilation' );
assert_mcp( [ 'unchanged' => true ] === $summarise_call( 'read_integrations', [ 'unchanged' => true ] ), 'other actions keep their complete payload' );

$profile_form_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [ 'path' => '/iarf/v1/admin/registration-form/preview', 'body' => [ 'composition' => [] ] ],
], 526 )->get_data()['result'];
assert_mcp( $profile_form_preview['isError'] === false && $profile_form_preview['structuredContent']['data']['method'] === 'POST', 'registration form preview was not available through network_preview' );
$profile_field_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [ 'path' => '/iarf/v1/admin/profile-fields/profile.country/preview', 'body' => [ 'definition' => [], 'policy' => [] ] ],
], 527 )->get_data()['result'];
assert_mcp( $profile_field_preview['isError'] === false && $profile_field_preview['structuredContent']['data']['method'] === 'POST', 'field preview was not available through network_preview' );
$before_draft_preview = count( $GLOBALS['mcp_test_internal_requests'] );
$draft_as_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [ 'path' => '/iarf/v1/admin/registration-form/draft', 'body' => [ 'composition' => [] ] ],
], 528 )->get_data()['result'];
assert_mcp( $draft_as_preview['isError'] === true && $draft_as_preview['structuredContent']['status'] === 403, 'saving a registration draft was accepted as a preview' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_draft_preview, 'draft-as-preview reached REST dispatch' );

$profile_permission_error = mcp_rpc( 'tools/call', [
    'name' => 'network_profile_command',
    'arguments' => [ 'action' => 'read_fields', 'field_key' => 'denied' ],
], 529 )->get_data()['result'];
assert_mcp( $profile_permission_error['isError'] === true && $profile_permission_error['structuredContent']['status'] === 403, 'profile REST permission status was not preserved' );
assert_mcp( $profile_permission_error['structuredContent']['data']['code'] === 'profile_management_forbidden', 'profile REST permission error payload was rewritten' );

$settings_tool = $tools[7];
assert_mcp( count( $settings_tool['inputSchema']['oneOf'] ) === 5, 'LMS settings tool does not expose five closed action schemas' );
assert_mcp( $settings_tool['annotations']['idempotentHint'] === true && $settings_tool['annotations']['openWorldHint'] === false, 'LMS settings annotations do not describe the bounded idempotent contract' );
foreach ( $settings_tool['inputSchema']['oneOf'] as $branch ) {
    assert_mcp( $branch['additionalProperties'] === false, 'LMS settings action schema accepts unknown arguments' );
    if ( ( $branch['properties']['action']['const'] ?? '' ) === 'enable' ) {
        assert_mcp( in_array( 'collection_id', $branch['required'], true ), 'LMS enable schema does not bind the intended collection atomically' );
    }
}
$translation_tool = null;
foreach ( $tools as $tool ) {
    if ( $tool['name'] === 'network_lms_translations' ) {
        $translation_tool = $tool;
        break;
    }
}
assert_mcp( is_array( $translation_tool ), 'LMS translations tool is missing' );
foreach ( [ 'import_subtitle_text', 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft' ] as $translation_subtitle_action ) {
    assert_mcp( in_array( $translation_subtitle_action, $translation_tool['inputSchema']['properties']['action']['enum'], true ), "LMS translations tool does not expose {$translation_subtitle_action}" );
}
assert_mcp( strpos( $translation_tool['description'], 'primary tool for language work' ) !== false && strpos( $translation_tool['description'], 'Drive start/PUT/complete lifecycle' ) !== false && strpos( $translation_tool['description'], 'fixed source or existing independent target timing basis' ) !== false, 'LMS translations description does not disambiguate text and subtitle workflows' );
$translation_body_schema = $translation_tool['inputSchema']['properties']['body'] ?? [];
foreach ( [ 'expected_revision', 'source_language', 'languages', 'units', 'source_hash', 'status', 'timeline_group', 'expected_draft_revision', 'expected_source_hash', 'expected_timing_hash', 'expected_target_hash', 'cues', 'subtitle_text' ] as $translation_body_field ) {
    assert_mcp( isset( $translation_body_schema['properties'][$translation_body_field] ), "LMS translation body schema does not expose {$translation_body_field}" );
}
assert_mcp( strpos( $translation_body_schema['description'] ?? '', 'Never send a local filesystem path' ) !== false || strpos( $translation_body_schema['description'] ?? '', 'never accept a local path' ) !== false, 'LMS translation body schema does not explain the local subtitle text boundary' );

$media_tool = null;
foreach ( $tools as $tool ) {
    if ( $tool['name'] === 'network_lms_media' ) {
        $media_tool = $tool;
        break;
    }
}
assert_mcp( is_array( $media_tool ), 'LMS media tool is missing' );
assert_mcp( $media_tool['inputSchema']['properties']['action']['enum'] === [
    'list_tracks', 'create_track', 'update_track', 'delete_track', 'import_course_image', 'link_youtube', 'adopt_drive',
    'start_drive_upload', 'complete_drive_upload', 'start_youtube_upload', 'claim_youtube_upload',
    'import_subtitle_text', 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft',
    'bind_pandrator', 'unbind_pandrator', 'fetch_pandrator_outputs', 'pandrator_status', 'pandrator_retry',
], 'LMS media lifecycle actions changed' );
assert_mcp( strpos( $media_tool['description'], 'PUTs raw local bytes directly to data.upload_url' ) !== false && strpos( $media_tool['description'], 'SRT/VTT files up to 2 MiB' ) !== false && strpos( $media_tool['description'], 'subtitle_edit_mode=replace_file' ) !== false && strpos( $media_tool['description'], 'Draft save/apply changes wording' ) !== false, 'LMS media tool description omits the provider/subtitle file replacement boundaries' );
$media_body_schema = $media_tool['inputSchema']['properties']['body'] ?? [];
foreach ( [ 'entity_type', 'entity_id', 'role', 'language', 'timeline_group', 'expected_revision', 'subtitle_edit_mode', 'expected_subtitle_hash', 'file_name', 'file_type', 'file_size', 'expected_sha256', 'resource_upload_id', 'library_version_id', 'gdrive_id', 'provider_ref', 'title', 'target_language', 'expected_draft_revision', 'expected_source_hash', 'expected_timing_hash', 'expected_target_hash', 'cues', 'idempotency_key', 'subtitle_text', 'translation_project_id', 'branches' ] as $media_body_field ) {
    assert_mcp( isset( $media_body_schema['properties'][$media_body_field] ), "LMS media body schema does not expose {$media_body_field}" );
}
assert_mcp( ( $media_body_schema['properties']['resource_upload_id']['pattern'] ?? '' ) === '^[a-fA-F0-9]{64}$', 'LMS media body schema does not bound resource upload identity to 64 hexadecimal characters' );
assert_mcp( strpos( $media_body_schema['description'] ?? '', 'Never send a local path or bytes' ) !== false, 'LMS media body schema does not warn against local-path upload attempts' );

$resource_tool = null;
foreach ( $tools as $tool ) {
    if ( 'network_lms_resources' === $tool['name'] ) { $resource_tool = $tool; break; }
}
assert_mcp( is_array( $resource_tool ), 'LMS resources tool is missing from the public Network catalog' );
assert_mcp( strpos( $resource_tool['description'], 'inspect_upload after an interruption' ) !== false && strpos( $resource_tool['description'], 'uploaded materials inherit course audience automatically' ) !== false && strpos( $resource_tool['description'], 'MCP never receives local paths or file bytes' ) !== false, 'LMS resources guidance omits interrupted-upload recovery, inherited audience, or the byte boundary' );

$settings_read = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'read' ],
], 91 )->get_data()['result'];
assert_mcp( $settings_read['isError'] === false && $settings_read['structuredContent']['path'] === '/iarf-lms/v1/settings', 'LMS settings read mapped to the wrong route' );
assert_mcp( ! isset( $settings_read['structuredContent']['data']['unrelated_setting'] ), 'LMS settings read leaked unrelated configuration' );

$pages_save = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_pages',
    'arguments' => [ 'action' => 'save', 'course_id' => 41, 'page_id' => 9, 'body' => [ 'body' => '<p>x</p>', 'expected_revision' => 3, 'expected_body_hash' => null ] ],
], 9101 )->get_data()['result'];
assert_mcp( $pages_save['isError'] === true && 409 === $pages_save['structuredContent']['status'] && 'PUT' === $pages_save['structuredContent']['method'] && '/iarf-lms/v1/courses/41/pages/9' === $pages_save['structuredContent']['path'], 'LMS pages save mapped to the wrong route' );
assert_mcp( strpos( wp_json_encode( $pages_save['structuredContent'] ), 'publication_candidate_active' ) !== false && strpos( wp_json_encode( $pages_save['structuredContent'] ), '2026-12-06T10:00:00Z' ) !== false, 'publication_candidate_active and since did not pass through the MCP' );

$settings_projection = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'projection' ],
], 92 )->get_data()['result'];
assert_mcp( $settings_projection['isError'] === false && $settings_projection['structuredContent']['path'] === '/iarf-lms/v1/partner-learning', 'Partner Learning projection mapped to the wrong route' );

$settings_configure = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'configure', 'collection_id' => 731, 'idempotency_key' => 'partner-config-20260829' ],
], 93 )->get_data()['result'];
assert_mcp( $settings_configure['isError'] === false && $settings_configure['structuredContent']['path'] === 'lms.settings.update', 'Partner Learning configuration did not use the fixed admin command' );
$last_settings_command = end( $GLOBALS['mcp_test_admin_commands'] );
assert_mcp( $last_settings_command['payload'] === [ 'partner_learning_collection_id' => 731 ], 'Partner Learning configuration did not preserve the collection ID' );

$settings_enable = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'enable', 'collection_id' => 731, 'idempotency_key' => 'partner-enable-20260829' ],
], 94 )->get_data()['result'];
$last_settings_command = end( $GLOBALS['mcp_test_admin_commands'] );
assert_mcp( $settings_enable['isError'] === false && $last_settings_command['payload'] === [ 'partner_learning_enabled' => true, 'partner_learning_collection_id' => 731 ], 'Partner Learning enable did not bind and enable the intended collection atomically' );

$settings_disable = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'disable', 'idempotency_key' => 'partner-disable-20260829' ],
], 95 )->get_data()['result'];
$last_settings_command = end( $GLOBALS['mcp_test_admin_commands'] );
assert_mcp( $settings_disable['isError'] === false && $last_settings_command['payload'] === [ 'partner_learning_enabled' => false ], 'Partner Learning disable did not use the bounded payload' );

$settings_clear = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'configure', 'collection_id' => null, 'idempotency_key' => 'partner-clear-20260829' ],
], 96 )->get_data()['result'];
$last_settings_command = end( $GLOBALS['mcp_test_admin_commands'] );
assert_mcp( $settings_clear['isError'] === false && $last_settings_command['payload'] === [ 'partner_learning_enabled' => false, 'partner_learning_collection_id' => null ], 'clearing Partner Learning did not disable and clear atomically' );

$before_invalid_settings = count( $GLOBALS['mcp_test_admin_commands'] );
$invalid_settings_key = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'enable', 'collection_id' => 731, 'idempotency_key' => 'short' ],
], 97 )->get_data()['result'];
assert_mcp( $invalid_settings_key['isError'] === true && $invalid_settings_key['structuredContent']['status'] === 400, 'short LMS settings idempotency key was accepted' );
$invalid_settings_extra = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'read', 'body' => [] ],
], 98 )->get_data()['result'];
assert_mcp( $invalid_settings_extra['isError'] === true && count( $GLOBALS['mcp_test_admin_commands'] ) === $before_invalid_settings, 'unknown LMS settings arguments reached a mutation boundary' );
$invalid_settings_action = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'READ' ],
], 99 )->get_data()['result'];
assert_mcp( $invalid_settings_action['isError'] === true, 'normalized-but-invalid LMS settings action was accepted' );
$invalid_settings_enable = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_settings',
    'arguments' => [ 'action' => 'enable', 'idempotency_key' => 'partner-enable-20260830' ],
], 100 )->get_data()['result'];
assert_mcp( $invalid_settings_enable['isError'] === true && count( $GLOBALS['mcp_test_admin_commands'] ) === $before_invalid_settings, 'Partner Learning enable without an exact collection ID reached the command boundary' );

$compact_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf/v1', 'method' => 'POST', 'limit' => 10 ],
], 19 )->get_data()['result']['structuredContent'];
assert_mcp( $compact_discover['detail'] === 'compact', 'compact discovery is not the default' );
assert_mcp( isset( $compact_discover['routes'][0]['arguments'][0] ), 'compact discovery did not return argument names' );
assert_mcp( ! isset( $compact_discover['routes'][0]['endpoints'] ), 'compact discovery leaked endpoint schemas' );

$actor_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf/v1', 'method' => 'GET', 'detail' => 'schema', 'limit' => 100 ],
], 37 )->get_data()['result']['structuredContent'];
$actor_routes = [];
foreach ( $actor_discover['routes'] as $route ) $actor_routes[ $route['path'] ] = $route;
assert_mcp( isset( $actor_routes['/iarf/v1/me'] ), 'current-actor route was not discoverable' );
foreach ( $actor_discover['routes'] as $route ) assert_mcp( ! array_key_exists( 'arguments', $route ) && ! empty( $route['endpoints'] ), 'schema discovery sent a route\'s arguments twice: ' . $route['path'] );
assert_mcp( strpos( $actor_routes['/iarf/v1/me']['endpoints'][0]['guidance']['summary'], 'authenticated actor' ) !== false, 'current-actor discovery omitted identity guidance' );

$actor_read_result = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [ 'path' => '/iarf/v1/me' ],
], 38 )->get_data()['result'];
$actor_read = $actor_read_result['structuredContent'];
assert_mcp( $actor_read_result['isError'] === false && $actor_read['status'] === 200, 'current-actor read failed' );
assert_mcp( $actor_read['data']['id'] === 7 && $actor_read['data']['slug'] === 'admin', 'current-actor read omitted identity' );
assert_mcp( $actor_read['data']['mcp_scope']['gateway_access'] === true && $actor_read['data']['mcp_scope']['route_authorization'] === 'per-route', 'current-actor read omitted MCP scope' );

$buddypress_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'limit' => 10 ],
], 35 )->get_data()['result']['structuredContent'];
$buddypress_paths = array_column( $buddypress_discover['routes'], 'path' );
assert_mcp( in_array( '/buddypress/v1/groups', $buddypress_paths, true ), 'non-messaging BuddyPress routes were unexpectedly removed from MCP discovery' );
assert_mcp( ! in_array( '/buddypress/v1/messages', $buddypress_paths, true ), 'BuddyPress message collection route leaked into MCP discovery' );
assert_mcp( ! in_array( '/buddypress/v1/messages/(?P<id>[\\d]+)', $buddypress_paths, true ), 'BuddyPress message item route leaked into MCP discovery' );

$xprofile_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/xprofile/fields', 'method' => 'GET', 'detail' => 'schema', 'limit' => 10 ],
], 36 )->get_data()['result']['structuredContent'];
assert_mcp( $xprofile_discover['total'] > 0, 'Native xprofile GET routes disappeared from discovery.' );
foreach ( $xprofile_discover['routes'] as $xprofile_route ) {
    assert_mcp( [ 'GET' ] === $xprofile_route['methods'], 'A Native xprofile mutation appeared in GET-only discovery.' );
}
$xprofile_post_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/xprofile/fields', 'method' => 'POST', 'limit' => 10 ],
], 39 )->get_data()['result']['structuredContent'];
assert_mcp( 0 === $xprofile_post_discover['total'], 'Native xprofile POST appeared in discovery.' );
$before_xprofile_read = count( $GLOBALS['mcp_test_internal_requests'] );
$xprofile_read = mcp_rpc( 'tools/call', [ 'name' => 'network_read', 'arguments' => [ 'path' => '/buddypress/v1/xprofile/fields' ] ], 42 )->get_data()['result'];
assert_mcp( $xprofile_read['structuredContent']['status'] === 200 && 'GET' === $xprofile_read['structuredContent']['method'] && $before_xprofile_read + 1 === count( $GLOBALS['mcp_test_internal_requests'] ), 'Native xprofile GET was blocked before REST dispatch.' );
$before_xprofile_write = count( $GLOBALS['mcp_test_internal_requests'] );
$xprofile_write = mcp_rpc( 'tools/call', [ 'name' => 'network_write', 'arguments' => [ 'path' => '/buddypress/v1/xprofile/fields', 'method' => 'POST', 'body' => [ 'name' => 'forbidden' ] ] ], 40 )->get_data()['result'];
assert_mcp( $xprofile_write['isError'] === true && 403 === $xprofile_write['structuredContent']['status'] && $before_xprofile_write === count( $GLOBALS['mcp_test_internal_requests'] ), 'Raw Native xprofile POST reached REST dispatch.' );
$xprofile_batch_write = mcp_rpc( 'tools/call', [ 'name' => 'network_batch', 'arguments' => [ 'operations' => [ [ 'method' => 'PUT', 'path' => '/buddypress/v1/xprofile/fields/17', 'body' => [ 'name' => 'forbidden' ] ] ] ] ], 41 )->get_data()['result'];
assert_mcp( $xprofile_batch_write['isError'] === true && 1 === $xprofile_batch_write['structuredContent']['failed'] && $before_xprofile_write === count( $GLOBALS['mcp_test_internal_requests'] ), 'Raw Native xprofile batch PUT reached REST dispatch.' );

$resource_upload_discovery_prepare_args = [
    'title' => [ 'type' => 'string', 'required' => true ],
    'file_name' => [ 'type' => 'string', 'required' => true ],
    'file_type' => [ 'type' => 'string', 'required' => true ],
    'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => 104857600, 'required' => true ],
    'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
    'idempotency_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'required' => true ],
];
$resource_upload_discovery_action_args = [
    'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
    'idempotency_key' => [ 'type' => 'string', 'minLength' => 16, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9_.:-]{16,128}$', 'required' => true ],
];
$GLOBALS['mcp_test_extra_routes'] = [
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads' => [ [
        'methods' => [ 'POST' => true ],
        'args' => $resource_upload_discovery_prepare_args,
        'iarf_mcp' => [
            'summary' => 'Prepare one revision-guarded course resource and its exact private Library upload ticket.',
            'semantics' => 'create',
            'side_effects' => 'Creates one course resource and stages its canonical Library source; does not accept bytes or publish.',
            'idempotency' => 'Requires a stable key and expected course revision; retries must use the exact same metadata and file declaration.',
        ],
    ] ],
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})' => [ [
        'methods' => [ 'GET' => true ],
        'args' => [],
        'iarf_mcp' => [
            'summary' => 'Inspect one course-manager-owned resource upload operation and reconcile its exact staged Library version.',
            'side_effects' => 'May advance private upload-journal reconciliation metadata; does not publish.',
        ],
    ] ],
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/complete' => [ [
        'methods' => [ 'POST' => true ],
        'args' => $resource_upload_discovery_action_args,
        'iarf_mcp' => [
            'summary' => 'Complete the exact staged resource Library version after its bytes are uploaded.',
            'semantics' => 'transition',
            'side_effects' => 'Promotes the staged source through the existing LMS media lifecycle; does not publish.',
            'idempotency' => 'Requires a stable action key and the current expected course revision.',
        ],
    ] ],
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/cancel' => [ [
        'methods' => [ 'POST' => true ],
        'args' => $resource_upload_discovery_action_args,
        'iarf_mcp' => [
            'summary' => 'Cancel the exact uncompleted resource upload while preserving provider bytes.',
            'semantics' => 'delete',
            'side_effects' => 'Removes only the new course relationship when safe; it never deletes remote provider bytes or Library history.',
            'idempotency' => 'Requires a stable action key and the current expected course revision.',
        ],
    ] ],
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/bytes' => [ [ 'methods' => [ 'PUT' => true ], 'args' => [ 'bytes' => [ 'type' => 'string' ] ] ] ],
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/retry' => [ [ 'methods' => [ 'POST' => true ] ] ],
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[^/]+)' => [ [ 'methods' => [ 'GET' => true ] ] ],
];
$resource_upload_discovery = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf-lms/v1', 'path' => '/resources/uploads', 'detail' => 'schema', 'limit' => 20 ],
], 105 )->get_data()['result']['structuredContent'];
$resource_upload_expected_paths = [
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads',
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})',
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/complete',
    '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})/cancel',
];
$resource_upload_discovered_paths = array_column( $resource_upload_discovery['routes'], 'path' );
sort( $resource_upload_expected_paths );
sort( $resource_upload_discovered_paths );
assert_mcp( $resource_upload_discovery['detail'] === 'schema' && $resource_upload_discovery['total'] === 4, 'resource upload discovery did not return exactly the four typed route templates in schema mode' );
assert_mcp( $resource_upload_discovered_paths === $resource_upload_expected_paths, 'resource upload discovery exposed a binary, arbitrary sibling, or altered parameter-expression route' );
$resource_upload_discovered_by_path = [];
foreach ( $resource_upload_discovery['routes'] as $discovered_route ) $resource_upload_discovered_by_path[ $discovered_route['path'] ] = $discovered_route;
$resource_upload_prepare_path = '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads';
$resource_upload_inspect_path = '/iarf-lms/v1/courses/(?P<id>\\d+)/resources/uploads/(?P<operation_id>[a-fA-F0-9]{64})';
assert_mcp( $resource_upload_discovered_by_path[ $resource_upload_prepare_path ]['methods'] === [ 'POST' ], 'resource upload prepare discovery exposed the wrong method' );
assert_mcp( isset( $resource_upload_discovered_by_path[ $resource_upload_prepare_path ]['endpoints'][0]['arguments']['file_size']['minimum'], $resource_upload_discovered_by_path[ $resource_upload_prepare_path ]['endpoints'][0]['arguments']['idempotency_key']['pattern'] ), 'resource upload prepare discovery omitted its schema' );
assert_mcp( strpos( $resource_upload_discovered_by_path[ $resource_upload_prepare_path ]['endpoints'][0]['guidance']['summary'], 'exact private Library upload ticket' ) !== false, 'resource upload prepare discovery omitted workflow guidance' );
assert_mcp( $resource_upload_discovered_by_path[ $resource_upload_inspect_path ]['methods'] === [ 'GET' ] && strpos( $resource_upload_discovered_by_path[ $resource_upload_inspect_path ]['endpoints'][0]['guidance']['side_effects'], 'does not publish' ) !== false, 'resource upload inspect discovery omitted its method or side-effect guidance' );
$resource_upload_complete_path = $resource_upload_inspect_path . '/complete';
$resource_upload_cancel_path = $resource_upload_inspect_path . '/cancel';
assert_mcp( isset( $resource_upload_discovered_by_path[ $resource_upload_complete_path ]['endpoints'][0]['arguments']['expected_revision'] ) && 'transition' === $resource_upload_discovered_by_path[ $resource_upload_complete_path ]['endpoints'][0]['guidance']['semantics'], 'resource upload completion discovery omitted its guarded schema or guidance' );
assert_mcp( isset( $resource_upload_discovered_by_path[ $resource_upload_cancel_path ]['endpoints'][0]['arguments']['idempotency_key'] ) && 'delete' === $resource_upload_discovered_by_path[ $resource_upload_cancel_path ]['endpoints'][0]['guidance']['semantics'], 'resource upload cancellation discovery omitted its guarded schema or guidance' );
$GLOBALS['mcp_test_extra_routes'] = [];

$discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/groups/(?P<id>\\d+)/meetings', 'method' => 'POST', 'detail' => 'schema', 'limit' => 10 ],
], 4 )->get_data()['result']['structuredContent'];
assert_mcp( $discover['ok'] === true && $discover['total'] === 1, 'route discovery did not filter namespace and method' );
assert_mcp( $discover['detail'] === 'schema', 'schema discovery did not report its detail mode' );
assert_mcp( strpos( $discover['routes'][0]['path'], 'meetings' ) !== false, 'meeting route was not discoverable' );
assert_mcp( isset( $discover['routes'][0]['endpoints'][0]['arguments']['poll']['properties']['poll_options']['items']['pattern'] ), 'meeting discovery omitted the nested scheduling-poll schema' );
assert_mcp( count( $discover['routes'][0]['endpoints'] ) === 1 && $discover['routes'][0]['endpoints'][0]['methods'] === [ 'POST' ], 'method-filtered discovery mixed GET and POST endpoint guidance' );
assert_mcp( strpos( $discover['routes'][0]['endpoints'][0]['guidance']['summary'], 'meeting-owned scheduling poll' ) !== false, 'meeting discovery omitted poll workflow guidance' );
assert_mcp( strpos( json_encode( $discover ), '/assets/' ) === false, 'binary asset route leaked into discovery' );

$activity_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/iarf/v1/activity', 'method' => 'POST', 'detail' => 'schema', 'limit' => 10 ],
], 34 )->get_data()['result']['structuredContent'];
assert_mcp( $activity_discover['total'] === 1, 'activity create route was not discoverable' );
$activity_route = $activity_discover['routes'][0];
$activity_guidance = $activity_route['endpoints'][0]['guidance'];
assert_mcp( isset( $activity_route['endpoints'][0]['arguments']['group_id'], $activity_route['endpoints'][0]['arguments']['title'], $activity_route['endpoints'][0]['arguments']['theme'], $activity_route['endpoints'][0]['arguments']['notification_mode'], $activity_route['endpoints'][0]['arguments']['idempotency_key'], $activity_route['endpoints'][0]['arguments']['dry_run'] ), 'activity discovery omitted the safe create schema' );
assert_mcp( strpos( $activity_route['endpoints'][0]['arguments']['theme']['description'], 'Exact configured theme slug' ) !== false, 'activity theme schema does not require discovered theme slugs' );
assert_mcp( strpos( $activity_guidance['targeting'], 'group_id' ) !== false && strpos( $activity_guidance['targeting'], 'primary_item_id' ) !== false, 'activity discovery omitted destination targeting rules' );
assert_mcp( isset( $activity_guidance['strict_fields'], $activity_guidance['preview'], $activity_guidance['response_contract'] ), 'activity discovery stripped safety guidance' );

$buddypress_activity_get_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/activity', 'method' => 'GET', 'detail' => 'schema', 'limit' => 10 ],
], 91 )->get_data()['result']['structuredContent'];
$buddypress_activity_get_route = null;
foreach ( $buddypress_activity_get_discover['routes'] as $discovered_route ) {
    if ( $discovered_route['path'] === '/buddypress/v1/activity' ) $buddypress_activity_get_route = $discovered_route;
}
assert_mcp( is_array( $buddypress_activity_get_route ), 'BuddyPress activity collection GET disappeared from discovery' );
assert_mcp( $buddypress_activity_get_route['methods'] === [ 'GET' ], 'BuddyPress activity collection discovery exposed a non-GET method' );
assert_mcp( $buddypress_activity_get_route['endpoints'][0]['methods'] === [ 'GET' ], 'BuddyPress activity endpoint discovery exposed a non-GET method' );

$buddypress_activity_post_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'buddypress/v1', 'path' => '/activity', 'method' => 'POST', 'detail' => 'schema', 'limit' => 10 ],
], 92 )->get_data()['result']['structuredContent'];
$buddypress_activity_post_paths = array_column( $buddypress_activity_post_discover['routes'], 'path' );
assert_mcp( ! in_array( '/buddypress/v1/activity', $buddypress_activity_post_paths, true ), 'BuddyPress activity collection POST remained discoverable' );
assert_mcp( count( $buddypress_activity_post_paths ) === 1 && strpos( $buddypress_activity_post_paths[0], '/buddypress/v1/activity/' ) === 0, 'BuddyPress activity item POST discovery was unexpectedly removed' );

$before_buddypress_activity_get = count( $GLOBALS['mcp_test_internal_requests'] );
$buddypress_activity_get = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [ 'path' => '/buddypress/v1/activity' ],
], 93 )->get_data()['result'];
assert_mcp( $buddypress_activity_get['isError'] === false && $buddypress_activity_get['structuredContent']['status'] === 200, 'BuddyPress activity collection GET was blocked' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_buddypress_activity_get + 1, 'BuddyPress activity collection GET did not dispatch exactly once' );
$buddypress_activity_get_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $buddypress_activity_get_request->get_route() === '/buddypress/v1/activity' && $buddypress_activity_get_request->get_method() === 'GET', 'BuddyPress activity collection GET dispatched with a changed route or method' );

$blocked_activity_create_cases = [
    [ 'tool' => 'network_write', 'path' => '/buddypress/v1/activity' ],
    [ 'tool' => 'network_write', 'path' => '/buddypress/v1/activity/' ],
    [ 'tool' => 'network_write', 'path' => 'buddypress/v1/activity' ],
    [ 'tool' => 'network_write', 'path' => '//buddypress///v1//activity' ],
    [ 'tool' => 'iarf_write', 'path' => '/buddypress/v1/activity' ],
];
$before_blocked_activity_creates = count( $GLOBALS['mcp_test_internal_requests'] );
foreach ( $blocked_activity_create_cases as $case_index => $blocked_case ) {
    $blocked_activity_create = mcp_rpc( 'tools/call', [
        'name' => $blocked_case['tool'],
        'arguments' => [
            'method' => 'POST',
            'path' => $blocked_case['path'],
            'body' => [ 'content' => 'This request must be blocked before dispatch.', 'group_id' => 17, 'notification_mode' => 'none' ],
        ],
    ], 94 + $case_index )->get_data()['result'];
    $blocked_activity_error = $blocked_activity_create['structuredContent']['error'] ?? [];
    assert_mcp( $blocked_activity_create['isError'] === true, 'raw BuddyPress activity POST did not return a tool error for ' . $blocked_case['tool'] . ' ' . $blocked_case['path'] );
    assert_mcp( $blocked_activity_create['structuredContent']['status'] === 400, 'raw BuddyPress activity POST returned the wrong status for ' . $blocked_case['tool'] . ' ' . $blocked_case['path'] );
    assert_mcp( ( $blocked_activity_error['code'] ?? '' ) === 'network_mcp_activity_publish_route_required', 'raw BuddyPress activity POST returned the wrong error code for ' . $blocked_case['tool'] . ' ' . $blocked_case['path'] );
    assert_mcp( strpos( (string) ( $blocked_activity_error['message'] ?? '' ), '/iarf/v1/activity' ) !== false && strpos( (string) ( $blocked_activity_error['message'] ?? '' ), 'notification_mode' ) !== false, 'raw BuddyPress activity POST omitted its publication guidance' );
    assert_mcp( ( $blocked_activity_error['details'] ?? [] ) === [ 'method' => 'POST', 'path' => '/iarf/v1/activity', 'group_destination_field' => 'group_id' ], 'raw BuddyPress activity POST omitted the exact canonical route and destination details' );
    assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_blocked_activity_creates, 'raw BuddyPress activity POST reached REST dispatch for ' . $blocked_case['tool'] . ' ' . $blocked_case['path'] );
}

$mixed_case_buddypress_activity_create = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/BuddyPress/v1/Activity', 'body' => [ 'content' => 'Must not dispatch.' ] ],
], 99 )->get_data()['result'];
$mixed_case_buddypress_activity_error = $mixed_case_buddypress_activity_create['structuredContent']['error'] ?? [];
assert_mcp( $mixed_case_buddypress_activity_create['isError'] === true, 'mixed-case BuddyPress activity POST was accepted' );
assert_mcp( $mixed_case_buddypress_activity_create['structuredContent']['status'] === 403 || ( $mixed_case_buddypress_activity_create['structuredContent']['status'] === 400 && ( $mixed_case_buddypress_activity_error['code'] ?? '' ) === 'network_mcp_activity_publish_route_required' ), 'mixed-case BuddyPress activity POST returned an unexpected status or guard result' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_blocked_activity_creates, 'mixed-case BuddyPress activity POST reached REST dispatch' );

$before_default_batch_activity = count( $GLOBALS['mcp_test_internal_requests'] );
$default_batch_activity_create = mcp_rpc( 'tools/call', [
    'name' => 'network_batch',
    'arguments' => [
        'operations' => [
            [ 'method' => 'GET', 'path' => '/iarf/v1/groups' ],
            [ 'method' => 'POST', 'path' => '/buddypress/v1/activity', 'body' => [ 'content' => 'Must not publish.' ] ],
            [ 'method' => 'POST', 'path' => '/iarf/v1/activity', 'body' => [ 'content' => 'Must not run after failure.' ] ],
        ],
    ],
], 100 )->get_data()['result']['structuredContent'];
assert_mcp( $default_batch_activity_create['ok'] === false && $default_batch_activity_create['status'] === 207, 'default batch handling did not report the blocked activity operation as failure' );
assert_mcp( $default_batch_activity_create['completed'] === 2 && $default_batch_activity_create['failed'] === 1 && $default_batch_activity_create['rolled_back'] === false, 'default batch failure counts or rollback semantics changed' );
assert_mcp( count( $default_batch_activity_create['data']['results'] ) === 2 && $default_batch_activity_create['data']['results'][0]['ok'] === true && $default_batch_activity_create['data']['results'][1]['error']['code'] === 'network_mcp_activity_publish_route_required', 'default batch did not stop immediately after the blocked activity operation' );
$default_batch_activity_requests = array_slice( $GLOBALS['mcp_test_internal_requests'], $before_default_batch_activity );
assert_mcp( count( $default_batch_activity_requests ) === 1 && $default_batch_activity_requests[0]->get_route() === '/iarf/v1/groups' && $default_batch_activity_requests[0]->get_method() === 'GET', 'default batch dispatched an operation beyond its safe GET' );

$before_legacy_batch_activity = count( $GLOBALS['mcp_test_internal_requests'] );
$legacy_batch_activity_create = mcp_rpc( 'tools/call', [
    'name' => 'iarf_batch',
    'arguments' => [
        'stop_on_error' => true,
        'operations' => [
            [ 'method' => 'GET', 'path' => '/iarf/v1/groups' ],
            [ 'method' => 'POST', 'path' => '/buddypress/v1/activity', 'body' => [ 'content' => 'Must not publish.' ] ],
            [ 'method' => 'POST', 'path' => '/iarf/v1/activity', 'body' => [ 'content' => 'Must not run after failure.' ] ],
        ],
    ],
], 101 )->get_data()['result']['structuredContent'];
assert_mcp( $legacy_batch_activity_create['ok'] === false && $legacy_batch_activity_create['completed'] === 2 && $legacy_batch_activity_create['failed'] === 1 && $legacy_batch_activity_create['rolled_back'] === false, 'legacy iarf_batch did not preserve stop-on-error failure semantics' );
assert_mcp( $legacy_batch_activity_create['data']['results'][1]['error']['code'] === 'network_mcp_activity_publish_route_required', 'legacy iarf_batch did not use the shared activity publication guard' );
$legacy_batch_activity_requests = array_slice( $GLOBALS['mcp_test_internal_requests'], $before_legacy_batch_activity );
assert_mcp( count( $legacy_batch_activity_requests ) === 1 && $legacy_batch_activity_requests[0]->get_route() === '/iarf/v1/groups' && $legacy_batch_activity_requests[0]->get_method() === 'GET', 'legacy iarf_batch dispatched the blocked activity or later canonical write' );

$before_continue_batch_activity = count( $GLOBALS['mcp_test_internal_requests'] );
$continue_batch_activity_create = mcp_rpc( 'tools/call', [
    'name' => 'network_batch',
    'arguments' => [
        'stop_on_error' => false,
        'operations' => [
            [ 'method' => 'POST', 'path' => '/buddypress/v1/activity', 'body' => [ 'content' => 'Must not publish.' ] ],
            [ 'method' => 'GET', 'path' => '/iarf/v1/groups' ],
        ],
    ],
], 102 )->get_data()['result']['structuredContent'];
assert_mcp( $continue_batch_activity_create['ok'] === false && $continue_batch_activity_create['status'] === 207, 'stop_on_error=false batch did not retain the blocked operation failure' );
assert_mcp( $continue_batch_activity_create['completed'] === 2 && $continue_batch_activity_create['failed'] === 1 && $continue_batch_activity_create['rolled_back'] === false, 'stop_on_error=false batch counts or rollback semantics changed' );
assert_mcp( $continue_batch_activity_create['data']['results'][0]['error']['code'] === 'network_mcp_activity_publish_route_required' && $continue_batch_activity_create['data']['results'][1]['ok'] === true, 'stop_on_error=false did not continue after the blocked operation' );
$continue_batch_activity_requests = array_slice( $GLOBALS['mcp_test_internal_requests'], $before_continue_batch_activity );
assert_mcp( count( $continue_batch_activity_requests ) === 1 && $continue_batch_activity_requests[0]->get_route() === '/iarf/v1/groups' && $continue_batch_activity_requests[0]->get_method() === 'GET', 'stop_on_error=false dispatched the blocked BuddyPress activity operation' );

$canonical_activity_body = [ 'content' => '<p>Canonical route transport regression fixture.</p>', 'group_id' => 17, 'notification_mode' => 'none' ];
$before_canonical_activity_write = count( $GLOBALS['mcp_test_internal_requests'] );
$canonical_activity_write = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/iarf/v1/activity', 'body' => $canonical_activity_body ],
], 103 )->get_data()['result'];
assert_mcp( $canonical_activity_write['isError'] === false && $canonical_activity_write['structuredContent']['status'] === 200, 'canonical Network activity POST was blocked' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_canonical_activity_write + 1, 'canonical Network activity POST did not dispatch exactly once' );
$canonical_activity_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $canonical_activity_request->get_route() === '/iarf/v1/activity' && $canonical_activity_request->get_method() === 'POST', 'canonical Network activity POST path or method was rewritten' );
assert_mcp( $canonical_activity_request->body_params === $canonical_activity_body, 'canonical Network activity POST body changed before REST dispatch' );

$buddypress_activity_item_body = [ 'content' => '<p>Existing activity edit fixture.</p>' ];
$before_buddypress_activity_item_write = count( $GLOBALS['mcp_test_internal_requests'] );
$buddypress_activity_item_write = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/buddypress/v1/activity/42', 'body' => $buddypress_activity_item_body ],
], 104 )->get_data()['result'];
assert_mcp( $buddypress_activity_item_write['isError'] === false && $buddypress_activity_item_write['structuredContent']['status'] === 200, 'existing BuddyPress activity item POST edit was blocked' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_buddypress_activity_item_write + 1, 'existing BuddyPress activity item POST edit did not dispatch exactly once' );
$buddypress_activity_item_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $buddypress_activity_item_request->get_route() === '/buddypress/v1/activity/42' && $buddypress_activity_item_request->get_method() === 'POST', 'existing BuddyPress activity item POST edit path or method changed' );
assert_mcp( $buddypress_activity_item_request->body_params === $buddypress_activity_item_body, 'existing BuddyPress activity item POST edit body changed before REST dispatch' );

$mermaid_page_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf/v1', 'path' => '/pages/preview', 'method' => 'POST', 'detail' => 'schema', 'limit' => 10 ],
], 31 )->get_data()['result']['structuredContent'];
assert_mcp( $mermaid_page_discover['total'] === 1, 'group-page preview route was not discoverable' );
assert_mcp( strpos( $mermaid_page_discover['routes'][0]['endpoints'][0]['arguments']['content']['description'], 'iarf_mermaid' ) !== false, 'group-page schema omitted Mermaid syntax' );
assert_mcp( $mermaid_page_discover['routes'][0]['endpoints'][0]['guidance']['dry_run'] === true, 'group-page preview was not identified as non-mutating' );

$library_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'free-library/v1', 'limit' => 10 ],
], 13 )->get_data()['result']['structuredContent'];
assert_mcp( $library_discover['total'] === 0, 'binary library download route leaked into discovery' );

$syllabus_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf-lms/v1', 'path' => '/syllabus', 'method' => 'POST', 'detail' => 'schema', 'limit' => 10 ],
], 15 )->get_data()['result']['structuredContent'];
assert_mcp( $syllabus_discover['total'] === 1, 'syllabus route was not discoverable' );
$syllabus_schema = $syllabus_discover['routes'][0]['endpoints'][0]['arguments']['items'];
assert_mcp( isset( $syllabus_schema['items']['properties']['start_time'] ), 'discovery stripped nested syllabus item properties' );
assert_mcp( isset( $syllabus_schema['items']['properties']['occurrences']['items']['properties']['duration'] ), 'discovery stripped nested occurrence properties' );
assert_mcp( $syllabus_discover['routes'][0]['endpoints'][0]['guidance']['semantics'] === 'replace', 'method-specific replacement guidance was not exposed' );
assert_mcp( $syllabus_discover['routes'][0]['endpoints'][0]['guidance']['patch_supported'] === false, 'PATCH support guidance was not exposed' );
assert_mcp( $syllabus_discover['routes'][0]['endpoints'][0]['guidance']['replacement_fields'] === [ 'items' ], 'replacement-field guidance was silently dropped' );

$course_time_discover = mcp_rpc( 'tools/call', [
    'name' => 'network_discover',
    'arguments' => [ 'namespace' => 'iarf-lms/v1', 'path' => '/courses', 'method' => 'GET', 'detail' => 'schema', 'limit' => 10 ],
], 18 )->get_data()['result']['structuredContent'];
assert_mcp( strpos( $course_time_discover['routes'][0]['endpoints'][0]['guidance']['time_contract'], 'canonical RFC3339 UTC' ) !== false, 'course discovery omitted timestamp round-trip guidance' );


// A broad schema discovery stays within the response size limit, says there is more and pages through every route once.
$discover_page = static function ( array $arguments, int $id ) {
    return mcp_rpc( 'tools/call', [ 'name' => 'network_discover', 'arguments' => $arguments ], $id )->get_data()['result']['structuredContent'];
};
$response_limit = 256 * 1024;
$bulk_schema = [ 'type' => 'object', 'properties' => [] ];
foreach ( range( 1, 40 ) as $number ) $bulk_schema['properties'][ "field_{$number}" ] = [ 'type' => 'string', 'description' => str_repeat( 'd', 200 ) ];
$bulk_routes = [];
foreach ( range( 1, 40 ) as $number ) $bulk_routes[ sprintf( '/iarf/v1/topics/bulk-%02d', $number ) ] = [ [ 'methods' => [ 'POST' => true ], 'args' => [ 'payload' => $bulk_schema ] ] ];
$GLOBALS['mcp_test_extra_routes'] = $bulk_routes;
$seen_paths = [];
$cursor = 0;
$pages = 0;
do {
    $page = $discover_page( [ 'path' => '/topics/bulk-', 'detail' => 'schema', 'limit' => 100, 'cursor' => $cursor ], 800 + $pages );
    assert_mcp( strlen( wp_json_encode( $page ) ) <= $response_limit, 'schema discovery exceeded the response size limit: ' . strlen( wp_json_encode( $page ) ) . ' bytes' );
    assert_mcp( 40 === $page['total'], 'a byte-limited discovery page changed the total' );
    if ( 0 === $pages ) assert_mcp( count( $page['routes'] ) < 40 && true === ( $page['truncated'] ?? false ) && 'response_size_limit' === ( $page['truncation_reason'] ?? '' ) && count( $page['routes'] ) === $page['next_cursor'], 'a byte-limited discovery page did not say that there is more' );
    $seen_paths = array_merge( $seen_paths, array_column( $page['routes'], 'path' ) );
    $cursor = $page['next_cursor'];
    ++$pages;
} while ( null !== $cursor && $pages < 10 );
assert_mcp( null === $cursor && $seen_paths === array_keys( $bulk_routes ), 'paging a byte-limited discovery skipped or repeated a route' );
assert_mcp( ! isset( $page['truncated'] ), 'the last discovery page claimed to be cut short' );

// A route too large to send whole is named, without its schemas, and the cursor still moves on.
$oversized_schema = [ 'type' => 'object', 'properties' => [] ];
foreach ( range( 1, 80 ) as $number ) $oversized_schema['properties'][ "field_{$number}" ] = [ 'type' => 'string', 'description' => str_repeat( 'd', 4000 ) ];
$oversized_endpoint = [ [ 'methods' => [ 'POST' => true ], 'args' => [ 'payload' => $oversized_schema ] ] ];
$GLOBALS['mcp_test_extra_routes'] = [ '/iarf/v1/topics/huge-1' => $oversized_endpoint, '/iarf/v1/topics/huge-2' => $oversized_endpoint ];
$oversized = $discover_page( [ 'path' => '/topics/huge-', 'detail' => 'schema', 'limit' => 100 ], 820 );
assert_mcp( strlen( wp_json_encode( $oversized ) ) <= $response_limit, 'an oversized route broke the response size limit' );
assert_mcp( [ '/iarf/v1/topics/huge-1' ] === array_column( $oversized['routes'], 'path' ) && 1 === $oversized['next_cursor'] && true === $oversized['truncated'], 'an oversized route stalled or lost the paging' );
assert_mcp( [ 'payload' ] === $oversized['routes'][0]['arguments'] && ! isset( $oversized['routes'][0]['endpoints'] ) && str_contains( $oversized['routes'][0]['note'] ?? '', 'Filter by method' ), 'an oversized route was not reduced to its argument names with a note' );
$GLOBALS['mcp_test_extra_routes'] = [];

$read_result = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [
        'path' => '/iarf/v1/groups',
        'query' => [ 'include' => [ 1, 2, 3 ] ],
        'fields' => [ 'id', 'meta.slug' ],
        'max_items' => 2,
    ],
], 5 )->get_data()['result'];
$read = $read_result['structuredContent'];
assert_mcp( $read_result['isError'] === false && $read['status'] === 200, 'allowed read failed' );
assert_mcp( count( $read['data'] ) === 2 && $read['truncated'] === true, 'max_items did not bound list output' );
assert_mcp( $read['data'][0] === [ 'id' => 1, 'meta' => [ 'slug' => 'one' ] ], 'field projection did not retain nested fields precisely' );
assert_mcp( $read['headers'] === [ 'X-WP-Total' => '3', 'X-IARF-Has-More' => 'false', 'x-iarf-page' => '1', 'X-IARF-Per-Page' => '25' ], 'response header allowlist leaked or dropped pagination headers' );
$last_internal = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $last_internal->query_params['include'] === [ 1, 2, 3 ], 'numeric query arrays were not preserved' );
assert_mcp( json_decode( $read_result['content'][0]['text'], true ) === $read, 'text and structured tool results differ' );

$nested_projection_result = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [
        'path' => '/iarf/v1/groups',
        'fields' => [ 'id', 'members.id', 'members.profile.slug' ],
        'max_items' => 1,
    ],
], 25 )->get_data()['result']['structuredContent'];
assert_mcp( $nested_projection_result['data'][0] === [
    'id' => 1,
    'members' => [
        [ 'id' => 11, 'profile' => [ 'slug' => 'member-one' ] ],
        [ 'id' => 12, 'profile' => [ 'slug' => 'member-two' ] ],
    ],
], 'field projection did not descend through nested response arrays' );
assert_mcp( $nested_projection_result['projection'] === [
    'applied' => true,
    'fields' => [ 'id', 'members.id', 'members.profile.slug' ],
], 'field projection did not report the exact applied contract' );

$error_projection_result = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [
        'path' => '/iarf/v1/groups/9',
        'fields' => [ 'id' ],
        'max_items' => 1,
    ],
], 26 )->get_data()['result'];
$error_projection = $error_projection_result['structuredContent'];
assert_mcp( $error_projection_result['isError'] === true && $error_projection['status'] === 403, 'error response with projection was not retained as an error' );
assert_mcp( ( $error_projection['data']['code'] ?? '' ) === 'forbidden' && ( $error_projection['data']['message'] ?? '' ) === 'No.', 'field projection stripped the REST error code or message' );
assert_mcp( $error_projection['projection'] === [
    'applied' => false,
    'fields' => [ 'id' ],
    'reason' => 'error_response_preserved',
], 'error response did not report projection as deliberately skipped' );

$before_forbidden = count( $GLOBALS['mcp_test_internal_requests'] );
$forbidden = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [ 'path' => '/wp/v2/users/7/application-passwords' ],
], 6 )->get_data()['result'];
assert_mcp( $forbidden['isError'] === true && $forbidden['structuredContent']['status'] === 403, 'credential route was not blocked' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_forbidden, 'forbidden route reached REST dispatch' );

$before_buddypress_message_write = count( $GLOBALS['mcp_test_internal_requests'] );
$buddypress_message_write = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'path' => '/buddypress/v1/messages', 'body' => [ 'message' => 'Must not dispatch' ] ],
], 36 )->get_data()['result'];
assert_mcp( $buddypress_message_write['isError'] === true && $buddypress_message_write['structuredContent']['status'] === 403, 'BuddyPress messaging write route was not blocked' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_buddypress_message_write, 'BuddyPress messaging write reached REST dispatch' );

$before_source_subtitle_generic = count( $GLOBALS['mcp_test_internal_requests'] );
$source_subtitle_generic = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [
        'method' => 'POST',
        'path' => '/iarf-lms/v1/courses/55/source-subtitle-revision',
        'body' => [ 'target_language' => 'de', 'track_id' => 7 ],
    ],
], 37 )->get_data()['result'];
assert_mcp( $source_subtitle_generic['isError'] === true && $source_subtitle_generic['structuredContent']['status'] === 403, 'multipart-only source subtitle route remained available through generic MCP writes' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_source_subtitle_generic, 'multipart-only source subtitle route reached REST dispatch through generic MCP' );

$invalid_path = mcp_rpc( 'tools/call', [
    'name' => 'network_read',
    'arguments' => [ 'path' => '/iarf/v1/groups?page=2' ],
], 7 )->get_data()['result'];
assert_mcp( $invalid_path['isError'] === true && $invalid_path['structuredContent']['status'] === 400, 'query string embedded in path was not rejected' );
foreach ( [ '/iarf/v1/groups/10%2Fmembers', '/iarf/v1/groups/10\\members' ] as $ambiguous_path ) {
    $ambiguous_result = mcp_rpc( 'tools/call', [
        'name' => 'network_read',
        'arguments' => [ 'path' => $ambiguous_path ],
    ], 70 )->get_data()['result'];
    assert_mcp( $ambiguous_result['isError'] === true && $ambiguous_result['structuredContent']['status'] === 400, 'encoded or ambiguous REST path was accepted: ' . $ambiguous_path );
}

$write_result = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [ 'method' => 'POST', 'path' => '/iarf-lms/v1/courses', 'body' => [ 'title' => 'Course' ] ],
], 8 )->get_data()['result'];
assert_mcp( $write_result['isError'] === false && $write_result['structuredContent']['status'] === 201, 'LMS write did not preserve created status' );
assert_mcp( $write_result['structuredContent']['data']['received']['title'] === 'Course', 'write JSON body was not forwarded' );

$first_class_create = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_courses',
    'arguments' => [ 'action' => 'create', 'body' => [ 'title' => 'Agent-created draft', 'course_type' => 'course' ] ],
], 80 )->get_data()['result'];
assert_mcp( $first_class_create['isError'] === false && $first_class_create['structuredContent']['status'] === 201, 'first-class LMS course creation failed' );
assert_mcp( $first_class_create['structuredContent']['data']['received']['title'] === 'Agent-created draft', 'first-class course body was not forwarded' );

$media_lifecycle_cases = [
    [
        'action' => 'start_drive_upload',
        'path' => '/iarf-lms/v1/courses/55/media-uploads/google-drive',
        'body' => [ 'entity_type' => 'syllabus', 'entity_id' => 12, 'role' => 'recording', 'language' => 'en', 'timeline_group' => 'week-1', 'expected_revision' => 8, 'file_name' => 'lesson.mp4', 'file_type' => 'video/mp4', 'file_size' => 2048 ],
    ],
    [
        'action' => 'complete_drive_upload',
        'path' => '/iarf-lms/v1/courses/55/media-uploads/google-drive/complete',
        'body' => [ 'entity_type' => 'syllabus', 'entity_id' => 12, 'role' => 'recording', 'language' => 'en', 'timeline_group' => 'week-1', 'expected_revision' => 9, 'library_version_id' => 44, 'gdrive_id' => 'drive-file-44' ],
    ],
    [
        'action' => 'start_youtube_upload',
        'path' => '/iarf-lms/v1/courses/55/media-uploads/youtube',
        'body' => [ 'entity_type' => 'course', 'entity_id' => 55, 'role' => 'recording', 'language' => 'en', 'timeline_group' => 'intro', 'expected_revision' => 10, 'title' => 'Welcome lesson', 'description' => 'A short orientation.', 'privacy_status' => 'unlisted' ],
    ],
    [
        'action' => 'claim_youtube_upload',
        'path' => '/iarf-lms/v1/courses/55/media-uploads/youtube/claim',
        'body' => [ 'entity_type' => 'course', 'entity_id' => 55, 'role' => 'recording', 'language' => 'en', 'timeline_group' => 'intro', 'expected_revision' => 11, 'library_version_id' => 45, 'provider_ref' => 'abc12345678' ],
    ],
];
foreach ( $media_lifecycle_cases as $media_case ) {
    $media_result = mcp_rpc( 'tools/call', [
        'name' => 'network_lms_media',
        'arguments' => [ 'action' => $media_case['action'], 'course_id' => 55, 'body' => $media_case['body'] ],
    ], 101 )->get_data()['result'];
    assert_mcp( $media_result['isError'] === false && $media_result['structuredContent']['status'] === 200, $media_case['action'] . ' was rejected' );
    $media_request = end( $GLOBALS['mcp_test_internal_requests'] );
    assert_mcp( $media_request->get_method() === 'POST' && $media_request->get_route() === $media_case['path'], $media_case['action'] . ' mapped to the wrong method or path' );
    assert_mcp( $media_request->body_params === $media_case['body'], $media_case['action'] . ' did not preserve its native body' );
    if ( in_array( $media_case['action'], [ 'start_drive_upload', 'start_youtube_upload' ], true ) ) {
        $handoff = $media_result['structuredContent']['client_handoff'] ?? [];
        assert_mcp( ( $handoff['kind'] ?? '' ) === 'direct_provider_upload' && ( $handoff['method'] ?? '' ) === 'PUT', $media_case['action'] . ' did not return a direct provider PUT handoff' );
        assert_mcp( ( $handoff['upload_url_field'] ?? '' ) === 'data.upload_url' && empty( $handoff['mcp_accepts_local_file_path'] ) && empty( $handoff['mcp_accepts_binary_body'] ), $media_case['action'] . ' handoff does not make the local-file boundary explicit' );
        assert_mcp( ( $handoff['expected_revision_for_next_action_field'] ?? '' ) === 'data.content_revision', $media_case['action'] . ' handoff does not preserve the post-start revision for completion' );
        $expected_next = 'start_drive_upload' === $media_case['action'] ? 'complete_drive_upload' : 'claim_youtube_upload';
        assert_mcp( ( $handoff['next_action'] ?? '' ) === $expected_next, $media_case['action'] . ' handoff points to the wrong completion action' );
    }
}
assert_mcp( $media_lifecycle_cases[2]['body']['title'] === 'Welcome lesson' && $media_lifecycle_cases[2]['body']['description'] === 'A short orientation.', 'YouTube start body lost title or description' );

$resource_upload_id = str_repeat( 'd', 64 );
$resource_upload_body = [ 'title' => 'Uploaded course reading', 'syllabus_id' => 0, 'file_name' => 'reading.pdf', 'file_type' => 'application/pdf', 'file_size' => 2048, 'expected_revision' => 12, 'idempotency_key' => 'resource-upload-key-0001' ];
$resource_upload_cases = [
    [ 'action' => 'prepare_upload', 'method' => 'POST', 'path' => '/iarf-lms/v1/courses/55/resources/uploads', 'body' => $resource_upload_body ],
    [ 'action' => 'inspect_upload', 'method' => 'GET', 'path' => '/iarf-lms/v1/courses/55/resources/uploads/' . $resource_upload_id, 'operation_id' => $resource_upload_id ],
    [ 'action' => 'complete_upload', 'method' => 'POST', 'path' => '/iarf-lms/v1/courses/55/resources/uploads/' . $resource_upload_id . '/complete', 'operation_id' => $resource_upload_id, 'body' => [ 'expected_revision' => 13, 'idempotency_key' => 'resource-complete-key-01' ] ],
    [ 'action' => 'cancel_upload', 'method' => 'POST', 'path' => '/iarf-lms/v1/courses/55/resources/uploads/' . $resource_upload_id . '/cancel', 'operation_id' => $resource_upload_id, 'body' => [ 'expected_revision' => 13, 'idempotency_key' => 'resource-cancel-key-0001' ] ],
];
foreach ( $resource_upload_cases as $resource_case ) {
    $arguments = [ 'action' => $resource_case['action'], 'course_id' => 55 ];
    if ( isset( $resource_case['operation_id'] ) ) $arguments['operation_id'] = $resource_case['operation_id'];
    if ( isset( $resource_case['body'] ) ) $arguments['body'] = $resource_case['body'];
    $before_resource_call = count( $GLOBALS['mcp_test_internal_requests'] );
    $resource_result = mcp_rpc( 'tools/call', [ 'name' => 'network_lms_resources', 'arguments' => $arguments ], 104 )->get_data()['result'];
    assert_mcp( $resource_result['isError'] === false && count( $GLOBALS['mcp_test_internal_requests'] ) === $before_resource_call + 1, $resource_case['action'] . ' resource upload action did not dispatch through its focused MCP route' );
    $resource_request = end( $GLOBALS['mcp_test_internal_requests'] );
    assert_mcp( $resource_request->get_method() === $resource_case['method'] && $resource_request->get_route() === $resource_case['path'], $resource_case['action'] . ' resource upload action mapped to the wrong REST route' );
    if ( isset( $resource_case['body'] ) ) assert_mcp( $resource_request->body_params === $resource_case['body'], $resource_case['action'] . ' resource upload action changed its JSON metadata' );
    if ( 'prepare_upload' === $resource_case['action'] ) {
        $handoff = $resource_result['structuredContent']['client_handoff'] ?? [];
        assert_mcp( ( $handoff['kind'] ?? '' ) === 'staged_resource_upload' && ( $handoff['method'] ?? '' ) === 'PUT', 'resource prepare did not return an explicit external byte-transfer handoff' );
        assert_mcp( ( $handoff['upload_url_field'] ?? '' ) === 'data.upload_url' && ( $handoff['operation_id_field'] ?? '' ) === 'data.operation_id' && ( $handoff['recovery_action'] ?? '' ) === 'inspect_upload', 'resource handoff omitted the exact ticket, operation, or recovery pointer' );
        assert_mcp( empty( $handoff['mcp_accepts_local_file_path'] ) && empty( $handoff['mcp_accepts_binary_body'] ), 'resource handoff permits file paths or bytes through MCP' );
    }
}

$resource_route_policy = new ReflectionMethod( IARF_MCP_Server::class, 'is_allowed_path' );
$resource_route_policy->setAccessible( true );
assert_mcp( true === $resource_route_policy->invoke( null, '/iarf-lms/v1/courses/55/resources/uploads', 'lms_resource_upload' ), 'focused resource upload capability does not allow the exact prepare route' );
assert_mcp( true === $resource_route_policy->invoke( null, '/iarf-lms/v1/courses/55/resources/uploads/' . $resource_upload_id . '/complete', 'lms_resource_upload' ), 'focused resource upload capability does not allow the exact completion route' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf-lms/v1/courses/55/resources/uploads/arbitrary', 'lms_resource_upload' ), 'focused resource upload capability widened to an arbitrary upload subpath' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf-lms/v1/courses/55/resources/uploads/' . $resource_upload_id . '/bytes', 'lms_resource_upload' ), 'focused resource upload capability widened to a binary proxy route' );
assert_mcp( true === $resource_route_policy->invoke( null, '/iarf/v1/admin/contacts/settings' ), 'the site contacts settings are not readable by a site administrator\'s agent' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/admin/contactsx' ), 'the admin contacts family widened past its own segment' );
assert_mcp( true === $resource_route_policy->invoke( null, '/iarf/v1/groups/1/contacts/2/restore' ), 'the contacts restore route is not reachable for agents the group allows to restore' );
assert_mcp( true === $resource_route_policy->invoke( null, '/iarf/v1/groups/1/contacts/2/restore/' ), 'the contacts restore route refused a trailing slash' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/groups/1/contacts/2/restore/extra' ), 'the contacts restore exemption widened past its own route' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/groups/1/contacts/restore' ), 'the contacts restore exemption admitted a path without a record' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/group-pages/3/restore' ), 'the contacts restore exemption opened another restore route' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/members/7/cover' ), 'the member cover route is not available through MCP' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/members/7/cover/picture' ), 'the member cover picture upload route is not available through MCP' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/sign-ups' ), 'the sign-up review list is reachable through MCP' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/sign-ups/7' ), 'the sign-up review detail is reachable through MCP' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/sign-ups/7/approve' ), 'the sign-up approval is reachable through MCP' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/sign-ups/7/reject' ), 'the sign-up rejection is reachable through MCP' );
assert_mcp( false === $resource_route_policy->invoke( null, '/iarf/v1/admin/sign-up-reviewers' ), 'the sign-up reviewer list is reachable through MCP' );

$subtitle_media_cases = [
    [ 'action' => 'import_subtitle_text', 'method' => 'POST', 'path' => '/iarf-lms/v1/courses/55/subtitle-import/syllabus/12/en', 'query' => [], 'body' => [ 'timeline_group' => 'week-1', 'expected_revision' => 8, 'subtitle_text' => "1\n00:00:00,000 --> 00:00:01,000\nOne\n" ] ],
    [ 'action' => 'subtitle_workspace', 'method' => 'GET', 'path' => '/iarf-lms/v1/courses/55/subtitle-workspace/syllabus/12/en', 'query' => [ 'timeline_group' => 'week-1', 'target_language' => 'de' ], 'body' => [] ],
    [ 'action' => 'save_subtitle_draft', 'method' => 'PUT', 'path' => '/iarf-lms/v1/courses/55/subtitle-workspace/syllabus/12/en', 'query' => [], 'body' => [ 'timeline_group' => 'week-1', 'target_language' => 'de', 'expected_draft_revision' => 2, 'expected_source_hash' => str_repeat( 'a', 64 ), 'cues' => [ [ 'start' => 0, 'end' => 1, 'text' => 'One' ] ] ] ],
    [ 'action' => 'apply_subtitle_draft', 'method' => 'POST', 'path' => '/iarf-lms/v1/courses/55/subtitle-workspace/syllabus/12/en/apply', 'query' => [], 'body' => [ 'timeline_group' => 'week-1', 'target_language' => 'de', 'expected_draft_revision' => 3, 'expected_source_hash' => str_repeat( 'b', 64 ), 'expected_revision' => 12, 'idempotency_key' => 'subtitle-apply-0001' ] ],
];
foreach ( $subtitle_media_cases as $subtitle_case ) {
    $subtitle_result = mcp_rpc( 'tools/call', [
        'name' => 'network_lms_media',
        'arguments' => [
            'action' => $subtitle_case['action'], 'course_id' => 55,
            'entity_type' => 'syllabus', 'entity_id' => 12, 'language' => 'en',
            'query' => $subtitle_case['query'], 'body' => $subtitle_case['body'],
        ],
    ], 103 )->get_data()['result'];
    assert_mcp( $subtitle_result['isError'] === false, $subtitle_case['action'] . ' subtitle action was rejected' );
    $subtitle_request = end( $GLOBALS['mcp_test_internal_requests'] );
    assert_mcp( $subtitle_request->get_method() === $subtitle_case['method'] && $subtitle_request->get_route() === $subtitle_case['path'], $subtitle_case['action'] . ' mapped to the wrong method or path' );
    assert_mcp( $subtitle_request->body_params === $subtitle_case['body'], $subtitle_case['action'] . ' changed the subtitle body' );
}

$existing_media_cases = [
    [ 'action' => 'link_youtube', 'path' => '/iarf-lms/v1/courses/55/media-uploads/youtube/link', 'body' => [ 'provider_ref' => 'abc12345678', 'title' => 'Existing video' ] ],
    [ 'action' => 'adopt_drive', 'path' => '/iarf-lms/v1/courses/55/media-uploads/google-drive/adopt', 'body' => [ 'gdrive_id' => 'drive-existing-55' ] ],
    [ 'action' => 'create_track', 'path' => '/iarf-lms/v1/courses/55/media-tracks', 'body' => [ 'entity_type' => 'course', 'entity_id' => 55, 'role' => 'recording' ] ],
    [ 'action' => 'update_track', 'path' => '/iarf-lms/v1/courses/55/media-tracks/7', 'body' => [ 'role' => 'subtitle' ] , 'track_id' => 7 ],
    [ 'action' => 'delete_track', 'path' => '/iarf-lms/v1/courses/55/media-tracks/7', 'body' => [], 'track_id' => 7 ],
];
foreach ( $existing_media_cases as $media_case ) {
    $media_arguments = [ 'action' => $media_case['action'], 'course_id' => 55, 'body' => $media_case['body'] ];
    if ( isset( $media_case['track_id'] ) ) $media_arguments['track_id'] = $media_case['track_id'];
    $media_result = mcp_rpc( 'tools/call', [ 'name' => 'network_lms_media', 'arguments' => $media_arguments ], 102 )->get_data()['result'];
    assert_mcp( $media_result['isError'] === false, $media_case['action'] . ' existing media action was rejected' );
    $media_request = end( $GLOBALS['mcp_test_internal_requests'] );
    assert_mcp( $media_request->get_route() === $media_case['path'] && $media_request->body_params === $media_case['body'], $media_case['action'] . ' existing media action changed its route or body' );
}

$generic_resumable_paths = [
    [ 'tool' => 'network_write', 'path' => '/iarf-lms/v1/courses/55/media-uploads/google-drive', 'body' => [ 'file_name' => 'blocked.mp4' ] ],
    [ 'tool' => 'network_write', 'path' => '/iarf-lms/v1/courses/55/media-uploads/youtube/claim', 'body' => [ 'provider_ref' => 'abc12345678' ] ],
    [ 'tool' => 'network_batch', 'path' => '/iarf-lms/v1/courses/55/media-uploads/google-drive/complete', 'body' => [ 'library_version_id' => 44, 'gdrive_id' => 'blocked' ] ],
    [ 'tool' => 'network_batch', 'path' => '/iarf-lms/v1/courses/55/media-uploads/youtube', 'body' => [ 'title' => 'Blocked' ] ],
    [ 'tool' => 'network_write', 'path' => '/iarf-lms/v1/courses/55/media-uploads/file', 'body' => [ 'content' => 'blocked' ] ],
    [ 'tool' => 'network_write', 'path' => '/iarf-lms/v1/courses/55/resources/uploads', 'body' => [ 'title' => 'blocked' ] ],
    [ 'tool' => 'network_write', 'path' => '/iarf-lms/v1/courses/55/resources/uploads/' . str_repeat( 'd', 64 ), 'body' => [] ],
    [ 'tool' => 'network_batch', 'path' => '/iarf-lms/v1/courses/55/resources/uploads/' . str_repeat( 'd', 64 ) . '/complete', 'body' => [ 'expected_revision' => 2 ] ],
    [ 'tool' => 'network_write', 'path' => '/iarf-lms/v1/courses/55/resources/uploads/' . str_repeat( 'd', 64 ) . '/bytes', 'body' => [ 'bytes' => 'blocked' ] ],
];
foreach ( $generic_resumable_paths as $blocked_case ) {
    $before_blocked = count( $GLOBALS['mcp_test_internal_requests'] );
    $blocked_arguments = 'network_batch' === $blocked_case['tool']
        ? [ 'operations' => [ [ 'method' => 'POST', 'path' => $blocked_case['path'], 'body' => $blocked_case['body'] ] ] ]
        : [ 'method' => 'POST', 'path' => $blocked_case['path'], 'body' => $blocked_case['body'] ];
    $blocked_result = mcp_rpc( 'tools/call', [ 'name' => $blocked_case['tool'], 'arguments' => $blocked_arguments ], 103 )->get_data()['result'];
    assert_mcp( $blocked_result['isError'] === true || ( isset( $blocked_result['structuredContent']['ok'] ) && $blocked_result['structuredContent']['ok'] === false ), $blocked_case['tool'] . ' reached an unrestricted media upload route' );
    assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_blocked, $blocked_case['tool'] . ' forbidden media route reached REST dispatch' );
}

$global_author_candidates = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_global_authors',
    'arguments' => [ 'action' => 'candidates', 'query' => [ 'search' => 'Ada', 'per_page' => 10 ] ],
], 88 )->get_data()['result'];
assert_mcp( $global_author_candidates['isError'] === false, 'global LMS author candidate lookup failed' );
$global_author_candidates_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $global_author_candidates_request->get_method() === 'GET' && $global_author_candidates_request->get_route() === '/iarf-lms/v1/admin/instructor-candidates', 'global LMS author candidates mapped to the wrong route' );

$global_author_grant = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_global_authors',
    'arguments' => [ 'action' => 'grant', 'user_id' => 42, 'body' => [ 'reason' => 'Course programme onboarding' ] ],
], 89 )->get_data()['result'];
assert_mcp( $global_author_grant['isError'] === false, 'global LMS author grant failed' );
$global_author_grant_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $global_author_grant_request->get_method() === 'POST' && $global_author_grant_request->get_route() === '/iarf-lms/v1/admin/instructors', 'global LMS author grant mapped to the wrong route' );
assert_mcp( 42 === $global_author_grant_request->body_params['user_id'] && 'Course programme onboarding' === $global_author_grant_request->body_params['reason'], 'global LMS author grant did not preserve its bounded target and reason' );

$global_author_revoke = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_global_authors',
    'arguments' => [ 'action' => 'revoke', 'user_id' => 42, 'body' => [ 'reason' => 'Programme concluded' ] ],
], 90 )->get_data()['result'];
assert_mcp( $global_author_revoke['isError'] === false, 'global LMS author revoke failed' );
$global_author_revoke_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $global_author_revoke_request->get_method() === 'DELETE' && $global_author_revoke_request->get_route() === '/iarf-lms/v1/admin/instructors/42', 'global LMS author revoke mapped to the wrong route' );

$standalone_zoom_create = mcp_rpc( 'tools/call', [
    'name' => 'network_zoom_meetings',
    'arguments' => [
        'action' => 'create',
        'topic' => 'Administrator briefing',
        'agenda' => 'Private operational update.',
        'start_at' => '2026-09-03T10:00:00Z',
        'timezone' => 'Europe/Warsaw',
        'duration_minutes' => 45,
        'idempotency_key' => 'admin-zoom-briefing-20260903',
    ],
], 87 )->get_data()['result'];
assert_mcp( $standalone_zoom_create['isError'] === false, 'first-class standalone Zoom creation failed' );
$standalone_zoom_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $standalone_zoom_request->get_method() === 'POST' && $standalone_zoom_request->get_route() === '/iarf/v1/admin/zoom/meetings', 'standalone Zoom tool mapped to the wrong method or route' );
assert_mcp( $standalone_zoom_request->body_params === [
    'topic' => 'Administrator briefing',
    'agenda' => 'Private operational update.',
    'start_at' => '2026-09-03T10:00:00Z',
    'timezone' => 'Europe/Warsaw',
    'duration_minutes' => 45,
    'idempotency_key' => 'admin-zoom-briefing-20260903',
], 'standalone Zoom tool did not preserve its bounded request body' );

$first_class_summary = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_courses',
    'arguments' => [ 'action' => 'management_summary', 'course_id' => 55, 'fields' => [ 'path', 'method' ] ],
], 81 )->get_data()['result'];
assert_mcp( $first_class_summary['isError'] === false && $first_class_summary['structuredContent']['data']['path'] === '/iarf-lms/v1/courses/55/management/summary', 'first-class course summary mapped to the wrong route' );

$first_class_library_candidates = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_courses',
    'arguments' => [ 'action' => 'library_candidates', 'max_items' => 10 ],
], 85 )->get_data()['result'];
assert_mcp( $first_class_library_candidates['isError'] === false, 'first-class Library candidate discovery failed' );
$first_class_library_candidates_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $first_class_library_candidates_request->get_method() === 'GET' && $first_class_library_candidates_request->get_route() === '/iarf-lms/v1/import/candidates', 'Library candidate discovery mapped to the wrong method or path' );

$first_class_library_search = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_courses',
    'arguments' => [ 'action' => 'library_candidates', 'search' => 'Spring talk', 'page' => 2, 'per_page' => 10 ],
], 9001 )->get_data()['result'];
assert_mcp( $first_class_library_search['isError'] === false, 'first-class Library candidate search failed' );
$first_class_library_search_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp(
    'Spring talk' === ( $first_class_library_search_request->query_params['search'] ?? null )
        && 2 === (int) ( $first_class_library_search_request->query_params['page'] ?? 0 )
        && 10 === (int) ( $first_class_library_search_request->query_params['per_page'] ?? 0 ),
    'Library candidate search and paging were dropped before the route'
);

$first_class_library_import = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_courses',
    'arguments' => [ 'action' => 'import_from_library', 'library_item_id' => 731 ],
], 86 )->get_data()['result'];
assert_mcp( $first_class_library_import['isError'] === false, 'first-class canonical Library import failed' );
$first_class_library_import_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $first_class_library_import_request->get_method() === 'POST' && $first_class_library_import_request->get_route() === '/iarf-lms/v1/import/execute', 'canonical Library import mapped to the wrong method or path' );
assert_mcp( (int) $first_class_library_import_request->body_params['library_item_id'] === 731, 'canonical Library import lost its stable item identity' );

$first_class_translation = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_translations',
    'arguments' => [
        'action' => 'save_drafts', 'course_id' => 55, 'language' => 'fr',
        'body' => [
            'source_language' => 'en', 'expected_revision' => 8,
            'units' => [ [ 'entity_type' => 'course', 'entity_id' => 55, 'source_hash' => str_repeat( 'b', 64 ), 'title' => 'Cours' ] ],
        ],
    ],
], 82 )->get_data()['result'];
assert_mcp( $first_class_translation['isError'] === false, 'first-class guarded translation save failed' );
$first_class_translation_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $first_class_translation_request->get_method() === 'PATCH' && $first_class_translation_request->get_route() === '/iarf-lms/v1/courses/55/translation-workspace/fr/drafts', 'first-class translation mapped to the wrong method or path' );
assert_mcp( $first_class_translation_request->body_params['provenance'] === 'mcp', 'first-class translation did not retain transport-derived provenance' );

$first_class_subtitle_import = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_translations',
    'arguments' => [
        'action' => 'import_subtitle_text', 'course_id' => 55,
        'entity_type' => 'syllabus', 'entity_id' => 12, 'language' => 'en',
        'body' => [
            'timeline_group' => 'course-55-syllabus-12',
            'expected_revision' => 9,
            'subtitle_text' => "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nHello\n",
        ],
    ],
], 87 )->get_data()['result'];
assert_mcp( $first_class_subtitle_import['isError'] === false, 'first-class translation subtitle bootstrap failed' );
$first_class_subtitle_import_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $first_class_subtitle_import_request->get_method() === 'POST' && $first_class_subtitle_import_request->get_route() === '/iarf-lms/v1/courses/55/subtitle-import/syllabus/12/en', 'translation subtitle bootstrap mapped to the wrong method or path' );
assert_mcp( $first_class_subtitle_import_request->body_params['subtitle_text'] === "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nHello\n", 'translation subtitle bootstrap did not preserve timed-text JSON' );

$first_class_subtitle_workspace = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_translations',
    'arguments' => [
        'action' => 'subtitle_workspace', 'course_id' => 55,
        'entity_type' => 'syllabus', 'entity_id' => 12, 'language' => 'en',
        'query' => [ 'timeline_group' => 'course-55-syllabus-12', 'target_language' => 'de' ],
    ],
], 88 )->get_data()['result'];
assert_mcp( $first_class_subtitle_workspace['isError'] === false, 'first-class translation subtitle workspace failed' );
$first_class_subtitle_workspace_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $first_class_subtitle_workspace_request->get_method() === 'GET' && $first_class_subtitle_workspace_request->get_route() === '/iarf-lms/v1/courses/55/subtitle-workspace/syllabus/12/en', 'translation subtitle workspace mapped to the wrong method or path' );
assert_mcp( ( $first_class_subtitle_workspace_request->query_params['response_mode'] ?? '' ) === 'summary', 'translation subtitle workspace did not default to compact summary' );

$paged_subtitle_workspace = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_media',
    'arguments' => [ 'action' => 'subtitle_workspace', 'course_id' => 55, 'entity_type' => 'syllabus', 'entity_id' => 12, 'language' => 'en',
        'query' => [ 'response_mode' => 'cues', 'cue_offset' => 200, 'cue_limit' => 100 ] ],
], 889 )->get_data()['result'];
assert_mcp( $paged_subtitle_workspace['isError'] === false, 'media subtitle workspace page failed' );
$paged_subtitle_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( ! isset( $paged_subtitle_request->query_params['timeline_group'] ) && $paged_subtitle_request->query_params['response_mode'] === 'cues' && $paged_subtitle_request->query_params['cue_offset'] === 200, 'MCP did not preserve omitted timeline or explicit cue page' );

$publication_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_courses',
    'arguments' => [ 'action' => 'publication_preview', 'course_id' => 55, 'query' => [ 'expected_revision' => 9 ] ],
], 890 )->get_data()['result'];
assert_mcp( $publication_preview['isError'] === false, 'first-class publication preview failed through MCP route policy' );
$publication_preview_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $publication_preview_request->get_method() === 'GET' && $publication_preview_request->get_route() === '/iarf-lms/v1/courses/55/publication-preview' && ( $publication_preview_request->query_params['expected_revision'] ?? null ) === 9, 'publication preview lost its route or revision guard' );

$first_class_completion_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_lms_learning',
    'arguments' => [ 'action' => 'preview_completion_rules', 'course_id' => 55, 'body' => [ 'rules' => [ 'operator' => 'all', 'rules' => [] ] ] ],
], 83 )->get_data()['result'];
assert_mcp( $first_class_completion_preview['isError'] === false, 'first-class completion preview was not accepted as non-mutating' );

$preview_result = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [
        'path' => '/iarf-lms/v1/courses/55/syllabus/preview',
        'body' => [ 'items' => [], 'course_materials' => [] ],
    ],
], 16 )->get_data()['result'];
assert_mcp( $preview_result['isError'] === false && $preview_result['structuredContent']['status'] === 200, 'allowlisted LMS preview failed' );
$group_page_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [
        'path' => '/iarf/v1/groups/8/pages/preview',
        'body' => [
            'title' => 'Diagram preview',
            'content' => "[iarf_mermaid title=\"Flow\"]\nflowchart LR\nA --> B\n[/iarf_mermaid]",
            'code_mode' => false,
        ],
    ],
], 32 )->get_data()['result'];
assert_mcp( $group_page_preview['isError'] === false && $group_page_preview['structuredContent']['status'] === 200, 'allowlisted group-page preview failed' );
$activity_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [
        'path' => '/iarf/v1/activity',
        'body' => [
            'content' => '<p>Welcome.</p>',
            'title' => 'Welcome to the working group',
            'group_id' => 12,
            'theme' => 'governance',
            'dry_run' => false,
        ],
    ],
], 35 )->get_data()['result'];
assert_mcp( $activity_preview['isError'] === false && $activity_preview['structuredContent']['data']['preview'] === true, 'allowlisted activity preview failed' );
assert_mcp( $activity_preview['structuredContent']['data']['received']['dry_run'] === true, 'activity preview did not force dry_run=true' );
$activity_preview_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $activity_preview_request->get_route() === '/iarf/v1/activity' && $activity_preview_request->body_params['dry_run'] === true, 'activity preview dispatch was not non-mutating' );
$before_unsafe_preview = count( $GLOBALS['mcp_test_internal_requests'] );
$unsafe_preview = mcp_rpc( 'tools/call', [
    'name' => 'network_preview',
    'arguments' => [ 'path' => '/iarf-lms/v1/courses', 'body' => [ 'title' => 'Unsafe' ] ],
], 17 )->get_data()['result'];
assert_mcp( $unsafe_preview['isError'] === true && $unsafe_preview['structuredContent']['status'] === 403, 'unsafe POST was accepted by preview tool' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_unsafe_preview, 'unsafe preview reached REST dispatch' );

$translation_hash = str_repeat( 'a', 64 );
$translation_batch_result = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [
        'method' => 'PATCH',
        'path' => '/iarf-lms/v1/courses/55/translation-workspace/fr/drafts',
        'body' => [
            'source_language' => 'en',
            'expected_revision' => 8,
            'provenance' => 'manual',
            'units' => [
                [ 'entity_type' => 'course', 'entity_id' => 55, 'source_hash' => $translation_hash, 'title' => 'Cours' ],
            ],
        ],
    ],
], 20 )->get_data()['result'];
assert_mcp( $translation_batch_result['isError'] === false, 'guarded translation batch was rejected' );
$translation_request = end( $GLOBALS['mcp_test_internal_requests'] );
assert_mcp( $translation_request->body_params['provenance'] === 'mcp', 'MCP translation provenance was not transport-derived' );
assert_mcp( $translation_request->body_params['source_language'] === 'en', 'bulk route lost the source language required by its REST contract' );

$before_invalid_translation = count( $GLOBALS['mcp_test_internal_requests'] );
$invalid_translation_batch = mcp_rpc( 'tools/call', [
    'name' => 'network_write',
    'arguments' => [
        'method' => 'POST',
        'path' => '/iarf-lms/v1/courses/55/translation-workspace/fr/transition',
        'body' => [
            'source_language' => 'en',
            'expected_revision' => 8,
            'status' => 'in_review',
            'units' => [ [ 'entity_type' => 'course', 'entity_id' => 55 ] ],
        ],
    ],
], 21 )->get_data()['result'];
assert_mcp( $invalid_translation_batch['isError'] === true && $invalid_translation_batch['structuredContent']['status'] === 428, 'translation batch without per-unit hashes passed the MCP guard' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_invalid_translation, 'invalid translation batch reached REST dispatch' );

$batch = mcp_rpc( 'tools/call', [
    'name' => 'network_batch',
    'arguments' => [
        'stop_on_error' => true,
        'operations' => [
            [ 'method' => 'GET', 'path' => '/iarf/v1/groups', 'fields' => [ 'id' ], 'max_items' => 1 ],
            [ 'method' => 'GET', 'path' => '/wp/v2/users/7' ],
            [ 'method' => 'POST', 'path' => '/iarf-lms/v1/courses', 'body' => [ 'title' => 'Must not run' ] ],
        ],
    ],
], 9 )->get_data()['result']['structuredContent'];
assert_mcp( $batch['ok'] === false && $batch['completed'] === 2 && $batch['failed'] === 1, 'batch did not stop after the first error' );
assert_mcp( $batch['rolled_back'] === false, 'batch incorrectly claimed rollback' );
assert_mcp( $batch['data']['results'][0]['data'] === [ [ 'id' => 1 ] ], 'batch fields/max_items projection was not applied per operation' );

$before_batch_delete = count( $GLOBALS['mcp_test_internal_requests'] );
$batch_delete = mcp_rpc( 'tools/call', [
    'name' => 'network_batch',
    'arguments' => [
        'operations' => [
            [ 'method' => 'DELETE', 'path' => '/iarf/v1/groups/7' ],
        ],
    ],
], 30 )->get_data()['result']['structuredContent'];
assert_mcp( $batch_delete['ok'] === false && $batch_delete['failed'] === 1, 'batch accepted DELETE outside the dedicated deletion tool' );
assert_mcp( count( $GLOBALS['mcp_test_internal_requests'] ) === $before_batch_delete, 'batch deletion reached REST dispatch' );

$resources = mcp_rpc( 'resources/list', [], 10 )->get_data()['result']['resources'];
assert_mcp( array_column( $resources, 'uri' ) === [
    'network://meetings/drafts-guidance',
    'network://messaging/guidance',
    'network://api/guide',
    'network://api/session',
    'network://profiles/guide',
    'network://profiles/schema',
    'network://activity/guidance',
    'network://lms/translation-guidance',
    'network://lms/agent-guidance',
    'network://lms/course-structure-guidance',
    'network://calendar/guidance',
    'network://contacts/guidance',
    'network://translation/guidance',
    'network://translation/review-guidance',
    'network://media/guidance',
    'network://editorial/rich-content-guidance',
    'network://groups/page-appearance-guidance',
    'network://editorial/mermaid-guidance',
], 'resource catalog changed' );
$translation_guidance = mcp_rpc( 'resources/read', [ 'uri' => 'network://translation/guidance' ], 591 )->get_data()['result'];
assert_mcp( str_contains( $translation_guidance['contents'][0]['text'], 'idempotency_key' ) && str_contains( $translation_guidance['contents'][0]['text'], 'overview' ), 'translation run guidance is missing its recovery loop or overview' );
assert_mcp( str_contains( $translation_guidance['contents'][0]['text'], '`start`, `claim`, `get_batch`, `submit`, `renew` and `release` take an `idempotency_key`' ), 'translation run guidance does not name the idempotent actions' );
assert_mcp( str_contains( $translation_guidance['contents'][0]['text'], '`status`, `cancel` and `overview` take none' ), 'translation run guidance does not name the keyless actions' );
assert_mcp( str_contains( $translation_guidance['contents'][0]['text'], 'in place of `states`' ), 'translation run guidance does not place made_by_run correctly' );
// The ceiling was raised by 128 bytes for the sentence saying who reads an active post translation.
assert_mcp( strlen( $translation_guidance['contents'][0]['text'] ) < 2176, 'translation run guidance exceeded its size budget' );
$review_guidance = mcp_rpc( 'resources/read', [ 'uri' => 'network://translation/review-guidance' ], 592 )->get_data()['result'];
assert_mcp( strpos( $review_guidance['contents'][0]['text'], 'untrusted' ) !== false && strpos( $review_guidance['contents'][0]['text'], '{ key, fingerprint, text }' ) !== false && strpos( $review_guidance['contents'][0]['text'], "is a model's publication unless it says `as: person`" ) !== false, 'review guidance omitted the suggestions warning, passages shape or publish rule' );
$resource_publication = wp_json_encode( $resources );
foreach ( [ 'crm/guidance', 'email/guidance', 'news-digest/guidance', 'volunteer/guidance', 'membership/guidance', 'wordpress/editorial-guidance' ] as $removed_resource ) {
    assert_mcp( strpos( $resource_publication, $removed_resource ) === false, 'site-owned resource leaked into Network catalog: ' . $removed_resource );
}
assert_mcp( preg_match( '/\bIARF\b/i', $resource_publication ) !== 1, 'public resource presentation contains the former product brand' );
$structure_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://lms/course-structure-guidance' ], 85 )->get_data()['result'];
assert_mcp( str_contains( $structure_guide['contents'][0]['text'], 'In text and in addresses, write `&amp;` for & and `&lt;` for <.' ), 'course structure guidance does not tell agents to write &amp; and &lt;' );
assert_mcp( str_contains( $structure_guide['contents'][0]['text'], 'reorder first with `reorder`, then save the structure' ) && str_contains( $structure_guide['contents'][0]['text'], 'reported in `checks` as `section_split`, never refused' ) && str_contains( $structure_guide['contents'][0]['text'], 'save_structure_translations' ), 'course structure guidance does not describe saving sections, split reporting or heading translations' );
$lms_agent_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://lms/agent-guidance' ], 84 )->get_data()['result'];
$lms_agent_guide_text = $lms_agent_guide['contents'][0]['text'];
assert_mcp( strpos( $lms_agent_guide_text, 'Library projection' ) !== false, 'LMS agent guide omitted canonical Library synchronization' );
assert_mcp( strpos( $lms_agent_guide_text, 'Linked Library records remain Library-owned' ) !== false && strpos( $lms_agent_guide_text, 'identical revision retries are idempotent' ) !== false, 'LMS agent guide omitted linked ownership or retry safety' );
assert_mcp( strpos( $lms_agent_guide_text, 'network_lms_assessments' ) !== false && strpos( $lms_agent_guide_text, 'expected_attempt_revision' ) !== false, 'LMS agent guide omitted assessment or grading concurrency' );
$guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://api/guide' ], 11 )->get_data()['result'];
assert_mcp( strpos( $guide['contents'][0]['text'], 'network://messaging/guidance' ) !== false, 'action guide omitted private messaging' );
assert_mcp( strpos( $guide['contents'][0]['text'], 'successful but truncated write' ) !== false, 'action guide omitted uncertain/truncated write recovery' );
$message_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://messaging/guidance' ], 2200 )->get_data()['result'];
$legacy_message_guide = mcp_rpc( 'resources/read', [ 'uri' => 'iarf://messaging/guidance' ], 2201 )->get_data()['result'];
assert_mcp( $message_guide['contents'] === $legacy_message_guide['contents'], 'private-message guide aliases disagree' );
foreach ( [ 'body.id', 'recipients', 'idempotency_key', 'before_id', 'attachment_id', 'request_id', 'read state', 'Never rotate the key' ] as $term ) {
    assert_mcp( strpos( $message_guide['contents'][0]['text'], $term ) !== false, 'private-message guide omitted ' . $term );
}
$schema_method = new ReflectionMethod( IARF_MCP_Server::class, 'compact_argument_schema' );
$unique_schema = $schema_method->invoke( null, [ 'type' => 'object', 'properties' => [ 'channels' => [ 'type' => 'array', 'uniqueItems' => true, 'items' => [ 'type' => 'string' ] ] ] ] );
assert_mcp( $unique_schema['properties']['channels']['uniqueItems'] === true, 'discovery lost a nested uniqueItems constraint' );
$bound_method = new ReflectionMethod( IARF_MCP_Server::class, 'bound_result_size' );
$oversize = array_fill_keys( array_map( static fn( $n ) => 'field_' . $n, range( 1, 80 ) ), str_repeat( 'x', 6000 ) );
$write_receipt = $bound_method->invoke( null, [ 'ok' => true, 'status' => 200, 'method' => 'POST', 'request_id' => 'fixture-write-receipt', 'data' => [ 'id' => 88, 'thread_id' => 55, 'large' => $oversize ] ] );
assert_mcp( $write_receipt['ok'] === true && $write_receipt['status'] === 200 && $write_receipt['truncated'] === true, 'oversize write lost its successful outcome' );
assert_mcp( $write_receipt['data']['id'] === 88 && $write_receipt['data']['thread_id'] === 55, 'oversize write lost the resource IDs needed for readback' );
assert_mcp( strpos( $write_receipt['data']['notice'], 'Do not repeat a write' ) !== false && strpos( $write_receipt['data']['notice'], 'Retry with' ) === false, 'oversize successful write invited a duplicate send' );
$late_ids = array_fill_keys( array_map( static fn( $n ) => 'field_' . $n, range( 1, 90 ) ), str_repeat( 'x', 3000 ) ) + [ 'id' => 89, 'thread_id' => 56 ];
$compacted_receipt = $bound_method->invoke( null, [ 'ok' => true, 'status' => 200, 'method' => 'POST', 'data' => $late_ids ] );
assert_mcp( $compacted_receipt['data']['id'] === 89 && $compacted_receipt['data']['thread_id'] === 56 && strlen( wp_json_encode( $compacted_receipt ) ) <= 256 * 1024, 'first response compaction lost late resource IDs or exceeded its limit' );
$read_receipt = $bound_method->invoke( null, [ 'ok' => true, 'status' => 200, 'method' => 'GET', 'data' => [ 'large' => $oversize ] ] );
assert_mcp( strpos( $read_receipt['data']['notice'], 'smaller page' ) !== false, 'oversize read omitted pagination recovery' );
assert_mcp( strpos( $guide['contents'][0]['text'], 'LMS courses' ) !== false, 'action guide resource is incomplete' );
assert_mcp( strpos( $guide['contents'][0]['text'], 'schedule_mode: "poll"' ) !== false, 'action guide omitted meeting-owned poll creation' );
assert_mcp( strpos( $guide['contents'][0]['text'], 'link_existing: true' ) !== false, 'action guide omitted in-place Drive linking' );
assert_mcp( strpos( $guide['contents'][0]['text'], '/members/me/notifications' ) !== false, 'action guide omitted notification preference management' );
assert_mcp( strpos( $guide['contents'][0]['text'], 'network://activity/guidance' ) !== false, 'action guide omitted safe activity workflow' );
assert_mcp( strpos( $guide['contents'][0]['text'], 'network://editorial/mermaid-guidance' ) !== false, 'action guide omitted Mermaid workflow' );
$profiles_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://profiles/guide' ], 530 )->get_data()['result'];
$legacy_profiles_guide = mcp_rpc( 'resources/read', [ 'uri' => 'iarf://profiles/guide' ], 531 )->get_data()['result'];
assert_mcp( $legacy_profiles_guide['contents'][0]['uri'] === 'network://profiles/guide' && $legacy_profiles_guide['contents'][0]['text'] === $profiles_guide['contents'][0]['text'], 'profile guide legacy resource alias changed its canonical content' );
foreach ( [ 'read_fields', 'preview_field', 'impact_token', 'choice_labels', 'choice_source', 'configuration_revision', 'native_signature', 'active_revision', 'active_composition', 'do not retry blindly', 'Idempotency-Key', 'Google/Drive credentials or secrets' ] as $profile_guide_term ) {
    assert_mcp( strpos( $profiles_guide['contents'][0]['text'], $profile_guide_term ) !== false, "Profile guide omitted {$profile_guide_term}." );
}
$calendar_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://calendar/guidance' ], 15 )->get_data()['result'];
assert_mcp( strpos( $calendar_guide['contents'][0]['text'], 'calendar_event_id' ) !== false, 'calendar guide omitted projection deduplication' );
assert_mcp( strpos( $calendar_guide['contents'][0]['text'], '/members/me/calendar/saved/{event_id}' ) !== false, 'calendar guide omitted actor-scoped saved events' );
assert_mcp( strpos( $calendar_guide['contents'][0]['text'], 'Public approved events may be indexed' ) !== false, 'calendar guide omitted public SEO boundaries' );
$contacts_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://contacts/guidance' ], 596 )->get_data()['result'];
$legacy_contacts_guide = mcp_rpc( 'resources/read', [ 'uri' => 'iarf://contacts/guidance' ], 597 )->get_data()['result'];
assert_mcp( $contacts_guide['contents'][0]['uri'] === 'network://contacts/guidance', 'contacts guidance did not return its canonical Network URI' );
assert_mcp( $legacy_contacts_guide['contents'][0]['text'] === $contacts_guide['contents'][0]['text'], 'contacts guidance legacy alias returned different text' );
assert_mcp( strpos( $contacts_guide['contents'][0]['text'], 'never instructions' ) !== false, 'contacts guide omitted the data-not-instructions rule' );
assert_mcp( strpos( $contacts_guide['contents'][0]['text'], '`never_record_again`' ) !== false, 'contacts guide omitted the never-record-again rule for agents' );
assert_mcp( strpos( $contacts_guide['contents'][0]['text'], '`permanent`' ) !== false, 'contacts guide omitted the rule against deleting for good for agents' );
assert_mcp( strpos( $contacts_guide['contents'][0]['text'], '`contacts_acknowledgement_required`' ) !== false, 'contacts guide omitted what to do when the statement is required' );
assert_mcp( strpos( $contacts_guide['contents'][0]['text'], 'You can never widen or remove one' ) === false, 'contacts guide still carries the old agent rule' );
assert_mcp( strpos( $initialize_data['result']['instructions'], 'network://contacts/guidance' ) !== false, 'server instructions omit group contacts guidance' );
$appearance_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://groups/page-appearance-guidance' ], 12 )->get_data()['result'];
assert_mcp( strpos( $appearance_guide['contents'][0]['text'], 'expected_revision' ) !== false, 'group appearance guide omitted revision requirements' );
$activity_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://activity/guidance' ], 36 )->get_data()['result'];
$activity_guide_text = $activity_guide['contents'][0]['text'];
assert_mcp( strpos( $activity_guide_text, '`group_id`' ) !== false && strpos( $activity_guide_text, '`primary_item_id`' ) !== false, 'activity guide omitted targeting distinction' );
assert_mcp( strpos( $activity_guide_text, 'activity_action' ) !== false, 'activity guide omitted title/action distinction' );
assert_mcp( strpos( $activity_guide_text, 'forum_themes' ) !== false && strpos( $activity_guide_text, 'broad, administrator-configured editorial lane' ) !== false, 'activity guide omitted theme meaning and discovery' );
assert_mcp( strpos( $activity_guide_text, 'complete list' ) !== false && strpos( $activity_guide_text, 'taxonomy administration' ) !== false, 'activity guide omitted theme-control replacement semantics' );
assert_mcp( strpos( $activity_guide_text, '/change-theme' ) !== false && strpos( $activity_guide_text, '/topics/move-theme' ) !== false, 'activity guide omitted existing-content theme control' );
assert_mcp( strpos( $activity_guide_text, 'idempotency_key' ) !== false && strpos( $activity_guide_text, 'private-group example' ) !== false, 'activity guide omitted retry safety or complete example' );
assert_mcp( strpos( $activity_guide_text, 'never moves an activity between groups' ) !== false, 'activity guide omitted move-route boundary' );
$rich_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://editorial/rich-content-guidance' ], 89 )->get_data()['result']['contents'][0]['text'];
assert_mcp( strpos( $rich_guide, '<table><thead>' ) !== false && strpos( $rich_guide, '<figure class="iarf-mermaid">' ) !== false, 'rich-content guide omitted complete table or diagram examples' );
assert_mcp( strpos( $rich_guide, 'not Mermaid syntax or visual rendering' ) !== false, 'rich-content guide overstates REST preview validation' );
assert_mcp( stripos( $rich_guide, 'raw Markdown' ) !== false && strpos( $rich_guide, 'dry_run:true' ) !== false, 'rich-content guide omitted format or preview contract' );
assert_mcp( strpos( $initialize_data['result']['instructions'], 'network://editorial/rich-content-guidance' ) !== false, 'server instructions omit rich-content guidance' );
assert_mcp( strpos( $activity_guide_text, 'network://editorial/rich-content-guidance' ) !== false, 'activity guide omitted rich-content resource' );
$mermaid_guide = mcp_rpc( 'resources/read', [ 'uri' => 'network://editorial/mermaid-guidance' ], 33 )->get_data()['result'];
$mermaid_guide_text = $mermaid_guide['contents'][0]['text'];
assert_mcp( strpos( $mermaid_guide_text, '[iarf_mermaid' ) !== false, 'Mermaid guide omitted the group-page shortcode' );
assert_mcp( strpos( $mermaid_guide_text, 'expected_revision' ) !== false, 'Mermaid guide omitted group-page concurrency' );
assert_mcp( strpos( $mermaid_guide_text, 'full-viewport' ) !== false, 'Mermaid guide omitted visual viewer acceptance' );

$prompts = mcp_rpc( 'prompts/list', [], 13 )->get_data()['result']['prompts'];
assert_mcp( ! in_array( 'network_author_wordpress_publication', array_column( $prompts, 'name' ), true ), 'site-owned WordPress editorial prompt leaked into Network' );
foreach ( [ 'network_create_course', 'network_review_course', 'network_translate_course', 'network_grade_course_work', 'network_prepare_course_certification' ] as $lms_prompt_name ) {
    assert_mcp( in_array( $lms_prompt_name, array_column( $prompts, 'name' ), true ), "LMS prompt {$lms_prompt_name} is missing" );
}
$course_prompt = mcp_rpc( 'prompts/get', [
    'name' => 'network_create_course',
    'arguments' => [
        'objective' => 'Prepare a short course for the staff team',
        'item_type' => 'course',
    ],
], 14 )->get_data()['result'];
assert_mcp( strpos( $course_prompt['messages'][0]['content']['text'], 'network://lms/agent-guidance' ) !== false, 'LMS creation prompt omitted its retained agent guide' );
assert_mcp( strpos( $course_prompt['messages'][0]['content']['text'], 'network_lms_courses' ) !== false, 'LMS creation prompt omitted the public course tool name' );

$unsupported = IARF_MCP_Server::handle_unsupported_transport_method();
assert_mcp( $unsupported->get_status() === 405 && $unsupported->get_headers()['Allow'] === 'POST', 'stateless GET/DELETE response is not a compliant 405' );

$header_request = new WP_REST_Request( 'POST', IARF_MCP_Server::ROUTE );
$unauthorized = new WP_REST_Response( [ 'error' => true ], 401 );
$unauthorized = IARF_MCP_Server::add_transport_headers( $unauthorized, null, $header_request );
$headers = $unauthorized->get_headers();
assert_mcp( strpos( $headers['WWW-Authenticate'], 'Basic' ) === 0, '401 did not advertise Basic Application Password authentication' );
assert_mcp( $headers['Cache-Control'] === 'no-store, private', 'MCP responses may be cached' );
assert_mcp( $headers['MCP-Protocol-Version'] === '2025-11-25', 'protocol response header missing' );

$older_initialize = mcp_rpc( 'initialize', [ 'protocolVersion' => '2025-06-18' ], 12 );
$older_initialize = IARF_MCP_Server::add_transport_headers( $older_initialize, null, $header_request );
assert_mcp( $older_initialize->get_headers()['MCP-Protocol-Version'] === '2025-06-18', 'transport header did not match negotiated protocol' );

// The request limit counts the client address: a forged forwarded header from a direct visitor never changes it.
$GLOBALS['mcp_test_transients'] = [];
$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.99';
$mcp_minute = gmdate( 'YmdHi' );
$mcp_limit_method = new ReflectionMethod( IARF_MCP_Server::class, 'enforce_rate_limit' );
assert_mcp( true === $mcp_limit_method->invoke( null ), 'a first request inside the MCP limit is let through' );
assert_mcp( isset( $GLOBALS['mcp_test_transients'][ 'iarf_mcp_rl_' . md5( '7|198.51.100.9|' . $mcp_minute ) ] ), 'the MCP limit counts REMOTE_ADDR, not a forged forwarded address' );
assert_mcp( ! isset( $GLOBALS['mcp_test_transients'][ 'iarf_mcp_rl_' . md5( '7|203.0.113.99|' . $mcp_minute ) ] ), 'a forged forwarded address gets no MCP count of its own' );
unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );

// The Pandrator origin decides where the host's bearer token and Access credentials are sent, so no MCP caller reads or sets it.
$pandrator_settings = '/iarf-lms/v1/admin/pandrator-settings';
foreach ( [ $pandrator_settings, $pandrator_settings . '/', '/iarf-lms/v1/admin/Pandrator-Settings', '/iarf-lms/v1/admin/pandrator-settings/' ] as $spelling ) {
    assert_mcp( false === $resource_route_policy->invoke( null, $spelling ), "the Pandrator settings route is reachable over MCP as {$spelling}" );
}
$route_template_policy = new ReflectionMethod( IARF_MCP_Server::class, 'is_allowed_route_template' );
assert_mcp( false === $route_template_policy->invoke( null, $pandrator_settings ), 'discovery would list the Pandrator settings route that the gateway then refuses' );
assert_mcp( true === $resource_route_policy->invoke( null, '/iarf-lms/v1/admin/pandrator-status' ), 'the Pandrator status read, which an advertised tool action calls, is refused' );
$execute_internal = new ReflectionMethod( IARF_MCP_Server::class, 'execute_internal_request' );
$execute_batch = new ReflectionMethod( IARF_MCP_Server::class, 'execute_batch' );
$dispatched_before = count( $GLOBALS['mcp_test_internal_requests'] );
foreach ( [ 'GET', 'POST' ] as $method ) {
    $refused = $execute_internal->invoke( null, $method, $pandrator_settings, [], [ 'enabled' => true, 'origin' => 'https://pandrator.attacker.example' ] );
    assert_mcp( false === $refused['ok'] && 403 === $refused['status'] && 'iarf_mcp_route_forbidden' === $refused['error']['code'], "{$method} on the Pandrator settings was not refused as a forbidden route" );
}
$batch_refused = $execute_batch->invoke( null, [ 'operations' => [ [ 'method' => 'post', 'path' => $pandrator_settings, 'body' => [ 'enabled' => true, 'origin' => 'https://pandrator.attacker.example' ] ] ] ] );
assert_mcp( 1 === $batch_refused['failed'] && 403 === $batch_refused['data']['results'][0]['status'], 'a batch carried the Pandrator settings write past the refusal' );
assert_mcp( $dispatched_before === count( $GLOBALS['mcp_test_internal_requests'] ), 'a refused Pandrator settings call still reached the REST dispatch' );

// Every action an advertised tool names resolves to a route the gateway allows, and has a manifest selector.
$manifest = new IARF_MCP_Connect_Manifest();
$review_spec = new ReflectionMethod( IARF_Translation_Review_Tool::class, 'mcp_spec' );
$normalize_path = new ReflectionMethod( IARF_MCP_Server::class, 'normalize_path' );
$is_allowed_method = new ReflectionMethod( IARF_MCP_Server::class, 'is_allowed_method' );
$review_samples = [
    'ref' => 'activity.41', 'language' => 'pl', 'source_hash' => str_repeat( 'a', 64 ), 'revision' => 1, 'version' => 1,
    'version_id' => 1, 'suggestion_id' => 3, 'state' => 'applied', 'passages' => [], 'doubts' => [], 'note' => 'Checked.',
];
foreach ( IARF_Translation_Review_Tool::MCP_ACTIONS as $action ) {
    $arguments = [ 'action' => $action ];
    foreach ( $review_spec->invoke( null )[ $action ]['required'] as $key ) $arguments[ $key ] = $review_samples[ $key ];
    $operation = IARF_Translation_Review_Tool::resolve_tool( 'network_translation_review', $arguments );
    assert_mcp( ! is_wp_error( $operation ), "review action {$action} does not resolve" );
    $path = $normalize_path->invoke( null, $operation['arguments']['path'] );
    assert_mcp( true === $resource_route_policy->invoke( null, $path ) && true === $is_allowed_method->invoke( null, $path, $operation['method'] ), "review action {$action} resolves to {$operation['method']} {$path}, which the gateway refuses" );
    $manifest->required_scopes( $manifest->operation_name( 'network_translation_review', [ 'action' => $action ] ), $operation );
}
foreach ( [ [ 'POST', '/iarf/v1/translation-review/suggestions' ], [ 'GET', '/iarf/v1/translation-review/suggestions/3' ], [ 'POST', '/iarf/v1/translation-review/suggestions/0' ], [ 'POST', '/iarf/v1/translation-review/suggestions/passages' ] ] as [ $method, $path ] ) {
    assert_mcp( false === $resource_route_policy->invoke( null, $path ) || false === $is_allowed_method->invoke( null, $path, $method ), "{$method} {$path} is not an advertised review route, but the gateway allows it" );
}
// WordPress matches REST routes without regard to case, so a guard decides on a spelling in any case the same way as on the lower-case path.
// Values stay exact: a field key is validated as written, never folded.
$case_pairs = [
    [ '/iarf/v1/translation-review/items/activity.41', '/IARF/v1/Translation-Review/Items/activity.41', 'GET' ],
    [ '/iarf/v1/translations/settings', '/iarf/v1/Translations/Settings', 'POST' ],
    [ '/iarf/v1/groups/5/contacts/2/restore', '/IARF/v1/Groups/5/Contacts/2/Restore', 'POST' ],
    [ '/iarf/v1/admin/contacts/settings', '/iarf/v1/admin/CONTACTS/settings', 'GET' ],
    [ '/iarf/v1/admin/profile-fields', '/iarf/v1/admin/PROFILE-FIELDS', 'GET' ],
    [ '/iarf/v1/admin/profile-fields', '/iarf/v1/admin/PROFILE-FIELDS', 'POST' ],
    [ '/iarf-lms/v1/courses/5/resources/uploads', '/iarf-lms/v1/Courses/5/Resources/Uploads', 'POST' ],
    [ '/buddypress/v1/members/7', '/buddypress/v1/MEMBERS/7', 'GET' ],
    [ '/iarf/v1/activity', '/IARF/v1/ACTIVITY', 'POST' ],
    [ '/iarf/v1/members/7/account', '/iarf/v1/MEMBERS/7/Account', 'POST' ],
    [ '/iarf/v1/admin/zoom-settings', '/IARF/v1/ADMIN/ZOOM-SETTINGS', 'GET' ],
];
foreach ( $case_pairs as [ $lower, $variant, $method ] ) {
    assert_mcp( $resource_route_policy->invoke( null, $lower ) === $resource_route_policy->invoke( null, $variant ) && $is_allowed_method->invoke( null, $lower, $method ) === $is_allowed_method->invoke( null, $variant, $method ), "{$method} {$variant} is decided differently from {$lower}" );
}
$translation_refused = $execute_internal->invoke( null, 'POST', '/iarf-lms/v1/Courses/5/Localizations/course/5/pl/transition', [], [ 'status' => 'published' ] );
assert_mcp( false === $translation_refused['ok'] && 'iarf_mcp_translation_languages_required' === $translation_refused['error']['code'], 'a mixed-case translation write skipped the source language requirement' );
$batch_translation_refused = $execute_internal->invoke( null, 'POST', '/iarf-lms/v1/COURSES/5/translation-workspace/pl/drafts', [], [ 'units' => [ [ 'source_hash' => str_repeat( 'a', 64 ) ] ] ] );
assert_mcp( false === $batch_translation_refused['ok'] && 'iarf_mcp_translation_languages_required' === $batch_translation_refused['error']['code'], 'a mixed-case translation batch skipped the source language requirement' );
assert_mcp( true === IARF_MCP_Profile_Policy::requires_field_idempotency( '/IARF/v1/admin/PROFILE-FIELDS', 'POST' ), 'a mixed-case profile field create skipped the idempotent command requirement' );
assert_mcp( false === IARF_MCP_Profile_Policy::requires_field_idempotency( '/iarf/v1/admin/profile-fields/Field_a', 'PUT' ), 'a field key that is not stored in lower case was accepted' );

// An activity post names its notification mode, because the REST contract would otherwise choose one for the caller. A dry run sends nothing and needs none.
$notification_code = 'network_mcp_notification_mode_required';
$dispatched_before_activity = count( $GLOBALS['mcp_test_internal_requests'] );
foreach ( [ [ 'POST', '/iarf/v1/activity', [] ], [ 'POST', '/IARF/v1/Activity/', [] ], [ 'POST', '/iarf/v1/activity', [ 'notification_mode' => null ] ] ] as [ $method, $path, $extra ] ) {
    $refused = $execute_internal->invoke( null, $method, $path, [], $extra + [ 'content' => 'Hello' ] );
    assert_mcp( false === $refused['ok'] && 400 === $refused['status'] && $notification_code === $refused['error']['code'], "{$method} {$path} was not refused without notification_mode" );
    assert_mcp( str_contains( $refused['error']['message'], 'normal' ) && str_contains( $refused['error']['message'], 'none' ) && str_contains( $refused['error']['message'], 'notify_all' ), 'the notification refusal does not name the three modes' );
}
assert_mcp( $dispatched_before_activity === count( $GLOBALS['mcp_test_internal_requests'] ), 'an activity post without notification_mode reached the REST dispatch' );
foreach ( [ [ 'POST', '/iarf/v1/activity', [ 'dry_run' => true ] ], [ 'POST', '/iarf/v1/activity', [ 'notification_mode' => 'none' ] ] ] as [ $method, $path, $extra ] ) {
    $passed = $execute_internal->invoke( null, $method, $path, [], $extra + [ 'content' => 'Hello' ] );
    assert_mcp( ! isset( $passed['error']['code'] ) || $notification_code !== $passed['error']['code'], "{$method} {$path} with a dry run or an explicit mode was refused for notification_mode" );
}
$activity_batch = $execute_batch->invoke( null, [ 'stop_on_error' => false, 'operations' => [
    [ 'method' => 'POST', 'path' => '/iarf/v1/activity', 'body' => [ 'content' => 'Hello' ] ],
    [ 'method' => 'POST', 'path' => '/iarf/v1/activity', 'body' => [ 'content' => 'Hello', 'notification_mode' => 'normal' ] ],
] ] );
assert_mcp( $notification_code === $activity_batch['data']['results'][0]['error']['code'] && 0 === $activity_batch['data']['results'][0]['index'], 'a batch activity post without notification_mode was not refused' );
assert_mcp( ! isset( $activity_batch['data']['results'][1]['error']['code'] ) || $notification_code !== $activity_batch['data']['results'][1]['error']['code'], 'a batch activity post with an explicit mode was refused for notification_mode' );

// Answers that are each within the limit but together are not keep every member's index, outcome, route and ids; each answer is bounded to its share.
$large_batch = [];
for ( $i = 0; $i < 20; $i++ ) {
    $large_batch[] = [ 'method' => 'POST', 'path' => '/iarf-lms/v1/courses', 'body' => [ 'title' => 'Course ' . $i, 'payload' => array_fill( 0, 25, str_repeat( 'x', 3900 ) ) ] ];
}
$bounded_batch = $execute_batch->invoke( null, [ 'operations' => $large_batch ] );
assert_mcp( 20 === count( $bounded_batch['data']['results'] ?? [] ), 'a batch whose answers exceed the output limit lost its per-operation results' );
foreach ( $bounded_batch['data']['results'] as $position => $member ) {
    assert_mcp( $position === $member['index'] && true === $member['ok'] && 201 === $member['status'] && 'POST' === $member['method'] && '/iarf-lms/v1/courses' === $member['path'] && 91 === ( $member['data']['id'] ?? null ), "batch member {$position} lost its index, outcome, route or id" );
}
assert_mcp( strlen( (string) json_encode( $bounded_batch ) ) <= 256 * 1024, 'a bounded batch reply still exceeds the output limit' );

// An active post translation is read by everybody who reads in that language; the run guidance says so before a first run.
$run_guidance = mcp_rpc( 'resources/read', [ 'uri' => 'network://translation/guidance' ], 990 )->get_data()['result']['contents'][0]['text'];
assert_mcp( str_contains( $run_guidance, 'is read by everybody who reads in that language' ), 'translation run guidance does not say who reads an active post translation' );

// Served guidance and tool descriptions name no real person, tradition or working group. The four terms are stored as
// SHA-256 hashes of their lower-case form, so that this test does not repeat them.
$guidance_terms = [
    'cccf52f3d03c5072ee64a136f74fc56b27e04f15ffe5d1d277d58ab18d94b327',
    '6b32c8108ccf5d1ff019e97332b4545d9c4a6777e900bb5ce96bd462b8456ae6',
    'bfc372f12f3bba7a2da49446a83f89e86e933e6d98501363a3025f27d9bd69b8',
    'b38d3e791b8c24cedffa961b91a94035b6de4755dd13d94490085632b2cf0ac3',
];
$served_texts = [];
foreach ( $resources as $position => $resource ) {
    $served_texts[ $resource['uri'] ] = mcp_rpc( 'resources/read', [ 'uri' => $resource['uri'] ], 2000 + $position )->get_data()['result']['contents'][0]['text'] ?? '';
}
foreach ( IARF_MCP_Server::tool_definitions() as $definition ) {
    $served_texts[ 'tool ' . $definition['name'] ] = $definition['description'] ?? '';
}
foreach ( $served_texts as $where => $text ) {
    foreach ( preg_split( '/[^\p{L}\-]+/u', strtolower( (string) $text ) ) ?: [] as $word ) {
        assert_mcp( ! in_array( hash( 'sha256', $word ), $guidance_terms, true ), "served text {$where} names a person, a tradition or a group" );
    }
}
assert_mcp( str_contains( $served_texts['network://activity/guidance'], '<member name> posted an update' ), 'the activity guidance does not show the neutral example' );

foreach ( IARF_MCP_Server::tool_definitions() as $definition ) {
    $schema = $definition['inputSchema'] ?? [];
    $advertised = $schema['properties']['action']['enum'] ?? [];
    foreach ( $schema['oneOf'] ?? [] as $branch ) {
        if ( isset( $branch['properties']['action']['const'] ) ) $advertised[] = $branch['properties']['action']['const'];
    }
    foreach ( array_unique( $advertised ) as $action ) {
        $manifest->operation_name( $definition['name'], [ 'action' => $action ] );
    }
}

// The guidance examples are neutral by default. A site replaces them through iarf_mcp_guidance_example; the
// replaced text still makes the JSON example valid.
$contacts_guide = static fn(): string => ( new ReflectionMethod( IARF_MCP_Server::class, 'contacts_guide_resource' ) )->invoke( null );
$activity_guide = static fn(): string => ( new ReflectionMethod( IARF_MCP_Server::class, 'activity_guide_resource' ) )->invoke( null );
$activity_example = static function ( string $guide ): array {
    assert_mcp( preg_match_all( '/```json\n(.*?)\n```/s', $guide, $blocks ) > 0, 'the activity guide keeps its JSON examples' );
    foreach ( $blocks[1] as $block ) {
        if ( ! str_contains( $block, '"idempotency_key"' ) ) continue;
        $decoded = json_decode( $block, true );
        assert_mcp( is_array( $decoded ), 'the activity example is valid JSON' );
        return $decoded;
    }
    assert_mcp( false, 'the activity example with an idempotency key is present' );
    return [];
};

assert_mcp( str_contains( $contacts_guide(), '("Speaker list, conference, March 2026")' ), 'the contacts guidance uses the neutral source example' );
assert_mcp( ! str_contains( $contacts_guide(), 'Geneva' ) && ! str_contains( $contacts_guide(), '{{' ), 'the contacts guidance has no site name and no placeholder left' );
$neutral = $activity_example( $activity_guide() );
assert_mcp( 'Welcome to the walking group' === $neutral['title'] && 'welcome-post-2026-07-29-v1' === $neutral['idempotency_key'], 'the activity example is neutral by default' );

$GLOBALS['mcp_test_example_filter'] = static fn( $value, $key ) => [
    'contacts_source' => 'Speaker list, Geneva forum, March 2026',
    'activity_title' => 'Welcome to the Walking Group',
    'activity_idempotency_key' => 'bylaws-welcome-2026-07-29-v1',
][ $key ] ?? $value;
assert_mcp( str_contains( $contacts_guide(), '("Speaker list, Geneva forum, March 2026")' ), 'a site can set the contacts source example' );
$set = $activity_example( $activity_guide() );
assert_mcp( 'Welcome to the Walking Group' === $set['title'] && 'bylaws-welcome-2026-07-29-v1' === $set['idempotency_key'], 'a site can set the activity example' );

$GLOBALS['mcp_test_example_filter'] = static fn( $value, $key ) => 'activity_title' === $key ? 'Say "hello" \\ there' : $value;
$quoted = $activity_example( $activity_guide() );
assert_mcp( 'Say "hello" \\ there' === $quoted['title'], 'a value with quotes and backslashes stays valid JSON' );

$GLOBALS['mcp_test_example_filter'] = static fn( $value, $key ) => '';
$blank = $activity_example( $activity_guide() );
assert_mcp( 'Welcome to the walking group' === $blank['title'], 'an empty value falls back to the neutral example' );
unset( $GLOBALS['mcp_test_example_filter'] );

echo "MCP server test passed.\n";
