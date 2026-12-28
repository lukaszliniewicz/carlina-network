<?php
/**
 * Isolated REST transport fixture for meeting drafts and participant audience selection.
 * Run with: php tests/meeting_draft_rest_test.php
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function __( string $text, string $domain = 'default' ): string { return $text; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function is_user_logged_in() { return ! empty( $GLOBALS['meeting_draft_logged_in'] ); }
function get_current_user_id() { return (int) ( $GLOBALS['meeting_draft_user_id'] ?? 0 ); }
function iarf_meetings_user_can_manage_group( $user_id, $group_id ) {
    return ! empty( $GLOBALS['meeting_draft_can_manage'] ) && 7 === (int) $user_id && 42 === (int) $group_id;
}
function rest_url( $route ) { return 'https://example.test/wp-json/' . ltrim( $route, '/' ); }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value, 200 );
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['meeting_draft_filters'][ $hook ][] = [ $callback, $priority, $accepted_args ];
}
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['meeting_draft_routes'][] = [ $namespace, $route, $definition ];
}

class WP_REST_Response {
    public $data;
    public $status;
    private $headers = [];

    public function __construct( $data = null, $status = 200 ) {
        $this->data = $data;
        $this->status = $status;
    }

    public function header( $name, $value, $replace = true ) {
        $key = strtolower( (string) $name );
        if ( ! $replace && isset( $this->headers[ $key ] ) ) {
            $this->headers[ $key ] .= ', ' . (string) $value;
            return;
        }
        $this->headers[ $key ] = (string) $value;
    }

    public function get_data() { return $this->data; }
    public function get_headers() { return $this->headers; }
}

class WP_REST_Request implements ArrayAccess {
    private $route;
    private $params;
    private $json;
    private $query;
    private $body;

    public function __construct( $route, array $params = [], $json = [], array $query = [], $body = '' ) {
        $this->route = $route;
        $this->params = $params;
        $this->json = $json;
        $this->query = $query;
        $this->body = $body;
    }

    public function get_route() { return $this->route; }
    public function get_json_params() { return $this->json; }
    public function get_query_params() { return $this->query; }
    public function get_body() { return $this->body; }
    public function offsetExists( $offset ): bool { return isset( $this->params[ $offset ] ); }
    public function offsetGet( $offset ): mixed { return $this->params[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
}

class IARF_Meeting_Draft_Service {
    public $calls = [];
    public $create_result = [ 'draft_id' => 81, 'revision' => 1, 'state' => 'draft' ];

    public function create( $group_id, array $params ) {
        $this->calls[] = [ 'create', $group_id, $params ];
        return $this->create_result;
    }
    public function get( $group_id, $draft_id ) {
        $this->calls[] = [ 'get', $group_id, $draft_id ];
        return [ 'draft_id' => $draft_id ];
    }
    public function page( $group_id, array $params = [] ) {
        $this->calls[] = [ 'page', $group_id, $params ];
        return [ 'items' => [], 'page' => $params['page'], 'per_page' => $params['per_page'] ];
    }
    public function update( $group_id, $draft_id, array $params ) {
        $this->calls[] = [ 'update', $group_id, $draft_id, $params ];
        return [ 'draft_id' => $draft_id, 'revision' => 2 ];
    }
    public function delete( $group_id, $draft_id, $expected_revision ) {
        $this->calls[] = [ 'delete', $group_id, $draft_id, $expected_revision ];
        return true;
    }
}

class IARF_Meeting_Draft_Publication_Service {
    public $calls = [];
    public $publish_result = [ 'operation_id' => 9001, 'state' => 'publishing', 'meeting_id' => 700 ];
    public $retry_result = [ 'operation_id' => 9001, 'state' => 'completed', 'meeting_id' => 700 ];

    public function preview( $group_id, $draft_id, $expected_revision ) {
        $this->calls[] = [ 'preview', $group_id, $draft_id, $expected_revision ];
        return [ 'ready' => true, 'preview_hash' => str_repeat( 'a', 64 ) ];
    }
    public function publish( $group_id, $draft_id, array $params ) {
        $this->calls[] = [ 'publish', $group_id, $draft_id, $params ];
        return $this->publish_result;
    }
    public function get_status( $group_id, $draft_id ) {
        $this->calls[] = [ 'get_status', $group_id, $draft_id ];
        return [ 'state' => 'publishing', 'meeting_id' => 700 ];
    }
    public function retry( $group_id, $draft_id, array $params = [] ) {
        $this->calls[] = [ 'retry', $group_id, $draft_id, $params ];
        return $this->retry_result;
    }
}

class IARF_Meetings_Service {
    public $calls = [];

    public function replace_participants( $group_id, $meeting_id, $user_ids, $notify_new = true, $notification_audience = null ) {
        $this->calls[] = [ 'replace_participants', $group_id, $meeting_id, $user_ids, $notify_new, $notification_audience ];
        return [ 'ok' => true ];
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-meeting-drafts-controller.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php';

function meeting_draft_rest_assert( $condition, $message ) {
    static $count = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $count++;
    $GLOBALS['meeting_draft_rest_assertions'] = $count;
}

function meeting_draft_rest_same( $expected, $actual, $message ) {
    meeting_draft_rest_assert( $expected === $actual, $message . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}

function meeting_draft_rest_no_store( $response, $message ) {
    $headers = $response->get_headers();
    meeting_draft_rest_same( 'private, no-store, max-age=0', $headers['cache-control'] ?? null, $message . ' cache control' );
    meeting_draft_rest_same( 'no-cache', $headers['pragma'] ?? null, $message . ' pragma' );
}

$GLOBALS['meeting_draft_logged_in'] = true;
$GLOBALS['meeting_draft_user_id'] = 7;
$GLOBALS['meeting_draft_can_manage'] = true;
$GLOBALS['meeting_draft_routes'] = [];
$GLOBALS['meeting_draft_filters'] = [];

$draft_service = new IARF_Meeting_Draft_Service();
$publication_service = new IARF_Meeting_Draft_Publication_Service();
$controller = new IARF_Meeting_Drafts_Controller( $draft_service, $publication_service );
$controller->register_routes();

$registered_routes = array_column( $GLOBALS['meeting_draft_routes'], 1 );
foreach ( [
    '/groups/(?P<id>\d+)/meeting-drafts',
    '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)',
    '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication-preview',
    '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publish',
    '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication',
    '/groups/(?P<id>\d+)/meeting-drafts/(?P<draft_id>\d+)/publication/retry',
] as $expected_route ) {
    meeting_draft_rest_assert( in_array( $expected_route, $registered_routes, true ), 'registered draft route ' . $expected_route );
}

$create_request = new WP_REST_Request(
    '/iarf/v1/groups/42/meeting-drafts',
    [ 'id' => 42 ],
    [ 'title' => 'Council', 'id' => 901, 'group_id' => 999, 'draft_id' => 902, 'context' => [ 'role' => 'admin' ] ],
    [],
    '{"title":"Council"}'
);
$response = $controller->create_draft( $create_request );
meeting_draft_rest_same( 201, $response->status, 'create returns 201' );
meeting_draft_rest_same( [ 'create', 42, [ 'title' => 'Council' ] ], $draft_service->calls[0], 'create passes only JSON payload and strips transport/server fields' );
meeting_draft_rest_no_store( $response, 'create response' );

$page_request = new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts', [ 'id' => 42 ], [], [ 'page' => '2', 'per_page' => '100' ] );
$response = $controller->page_drafts( $page_request );
meeting_draft_rest_same( 200, $response->status, 'page returns 200' );
meeting_draft_rest_same( [ 'page', 42, [ 'page' => 2, 'per_page' => 100 ] ], $draft_service->calls[1], 'page passes only bounded query pagination' );

$response = $controller->page_drafts( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts', [ 'id' => 42 ], [], [ 'page' => '101', 'per_page' => '25' ] ) );
meeting_draft_rest_same( 200, $response->status, 'page above 100 is accepted' );
meeting_draft_rest_same( [ 'page', 42, [ 'page' => 101, 'per_page' => 25 ] ], $draft_service->calls[2], 'page has no arbitrary maximum' );
$calls_before_invalid_page = count( $draft_service->calls );
$response = $controller->page_drafts( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts', [ 'id' => 42 ], [], [ 'page' => '0', 'per_page' => '25' ] ) );
meeting_draft_rest_same( 400, $response->status, 'zero page returns 400' );
meeting_draft_rest_same( 'meeting_draft_invalid', $response->data['code'] ?? null, 'invalid page uses draft invalid code' );
meeting_draft_rest_same( '/page', $response->data['data']['path'] ?? null, 'invalid page identifies its field path' );
meeting_draft_rest_same( $calls_before_invalid_page, count( $draft_service->calls ), 'invalid pagination does not call the service' );
meeting_draft_rest_no_store( $response, 'invalid pagination response' );
$response = $controller->page_drafts( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts', [ 'id' => 42 ], [], [ 'page' => '1', 'per_page' => '101' ] ) );
meeting_draft_rest_same( '/per_page', $response->data['data']['path'] ?? null, 'out-of-range page size identifies its field path' );

$calls_before_invalid_json = count( $draft_service->calls );
$response = $controller->create_draft( new WP_REST_Request(
    '/iarf/v1/groups/42/meeting-drafts',
    [ 'id' => 42 ],
    new WP_Error( 'rest_invalid_json', 'Malformed JSON.', [ 'status' => 400 ] ),
    [],
    '{'
) );
meeting_draft_rest_same( 400, $response->status, 'malformed JSON uses the draft transport error status' );
meeting_draft_rest_same( 'meeting_draft_invalid', $response->data['code'] ?? null, 'malformed JSON uses the draft invalid code' );
meeting_draft_rest_same( '/', $response->data['data']['path'] ?? null, 'malformed JSON identifies the body path' );
meeting_draft_rest_same( $calls_before_invalid_json, count( $draft_service->calls ), 'malformed JSON does not call the service' );

$response = $controller->get_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ] ) );
meeting_draft_rest_same( [ 'get', 42, 81 ], $draft_service->calls[3], 'get dispatches group and draft route IDs' );
meeting_draft_rest_same( 200, $response->status, 'get returns 200' );

$response = $controller->update_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ], [ 'title' => 'Updated' ] ) );
meeting_draft_rest_same( 400, $response->status, 'update requires expected_revision' );
meeting_draft_rest_same( '/expected_revision', $response->data['data']['path'] ?? null, 'missing update revision identifies its field path' );
$response = $controller->update_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ], [ 'title' => 'Updated', 'expected_revision' => '1' ] ) );
meeting_draft_rest_same( 400, $response->status, 'update requires a JSON integer revision' );
$response = $controller->update_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ], [ 'title' => 'Updated', 'expected_revision' => 1, 'id' => 903, 'context' => 'ignored' ] ) );
meeting_draft_rest_same( [ 'update', 42, 81, [ 'title' => 'Updated', 'expected_revision' => 1 ] ], $draft_service->calls[4], 'update passes JSON fields and revision without transport/server fields' );
meeting_draft_rest_same( 200, $response->status, 'update returns 200' );

$response = $controller->delete_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ], [ 'expected_revision' => 2 ] ) );
meeting_draft_rest_same( [ 'delete', 42, 81, 2 ], $draft_service->calls[5], 'delete dispatches required revision' );
meeting_draft_rest_same( 200, $response->status, 'delete returns 200' );
$response = $controller->delete_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ], [] ) );
meeting_draft_rest_same( 400, $response->status, 'delete requires expected_revision' );
meeting_draft_rest_same( '/expected_revision', $response->data['data']['path'] ?? null, 'missing delete revision identifies its field path' );

$response = $controller->preview_publication( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publication-preview', [ 'id' => 42, 'draft_id' => 81 ], [ 'expected_revision' => 2 ] ) );
meeting_draft_rest_same( [ 'preview', 42, 81, 2 ], $publication_service->calls[0], 'preview dispatches only its required revision' );
meeting_draft_rest_same( 200, $response->status, 'preview returns 200' );
$response = $controller->preview_publication( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publication-preview', [ 'id' => 42, 'draft_id' => 81 ], [] ) );
meeting_draft_rest_same( 400, $response->status, 'preview requires expected_revision' );
meeting_draft_rest_same( '/expected_revision', $response->data['data']['path'] ?? null, 'missing preview revision identifies its field path' );

$missing_revision = $controller->publish_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publish', [ 'id' => 42, 'draft_id' => 81 ], [ 'preview_hash' => str_repeat( 'a', 64 ), 'idempotency_key' => 'stable-key' ] ) );
meeting_draft_rest_same( '/expected_revision', $missing_revision->data['data']['path'] ?? null, 'publish requires expected_revision' );
$invalid_publish = $controller->publish_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publish', [ 'id' => 42, 'draft_id' => 81 ], [ 'expected_revision' => 2, 'preview_hash' => 'bad', 'idempotency_key' => 'k' ] ) );
meeting_draft_rest_same( 400, $invalid_publish->status, 'publish validates preview hash before dispatch' );
meeting_draft_rest_same( '/preview_hash', $invalid_publish->data['data']['path'] ?? null, 'invalid preview hash identifies its field path' );
$missing_key = $controller->publish_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publish', [ 'id' => 42, 'draft_id' => 81 ], [ 'expected_revision' => 2, 'preview_hash' => str_repeat( 'a', 64 ) ] ) );
meeting_draft_rest_same( '/idempotency_key', $missing_key->data['data']['path'] ?? null, 'publish requires an idempotency key' );
$long_key = $controller->publish_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publish', [ 'id' => 42, 'draft_id' => 81 ], [ 'expected_revision' => 2, 'preview_hash' => str_repeat( 'a', 64 ), 'idempotency_key' => str_repeat( 'x', 129 ) ] ) );
meeting_draft_rest_same( '/idempotency_key', $long_key->data['data']['path'] ?? null, 'publish caps idempotency keys at 128 characters' );

$pending_publish = $controller->publish_draft( new WP_REST_Request(
    '/iarf/v1/groups/42/meeting-drafts/81/publish',
    [ 'id' => 42, 'draft_id' => 81 ],
    [ 'expected_revision' => 2, 'preview_hash' => str_repeat( 'a', 64 ), 'idempotency_key' => 'stable-key', 'id' => 903 ]
) );
meeting_draft_rest_same( [ 'publish', 42, 81, [ 'expected_revision' => 2, 'preview_hash' => str_repeat( 'a', 64 ), 'idempotency_key' => 'stable-key' ] ], $publication_service->calls[1], 'publish dispatches only the JSON contract fields' );
meeting_draft_rest_same( 202, $pending_publish->status, 'publication with a meeting ID but unfinished state returns 202' );
meeting_draft_rest_same( '2', $pending_publish->get_headers()['retry-after'] ?? null, 'pending publication asks clients to retry after two seconds' );
meeting_draft_rest_assert( str_ends_with( $pending_publish->data['status_url'] ?? '', '/groups/42/meeting-drafts/81/publication' ), 'pending response includes the status URL' );

$publication_service->publish_result = [ 'operation_id' => 9001, 'state' => 'completed', 'meeting_id' => 700 ];
$completed_publish = $controller->publish_draft( new WP_REST_Request(
    '/iarf/v1/groups/42/meeting-drafts/81/publish',
    [ 'id' => 42, 'draft_id' => 81 ],
    [ 'expected_revision' => 2, 'preview_hash' => str_repeat( 'b', 64 ), 'idempotency_key' => 'stable-key' ]
) );
meeting_draft_rest_same( 200, $completed_publish->status, 'completed publication returns 200' );
meeting_draft_rest_assert( ! isset( $completed_publish->get_headers()['retry-after'] ), 'completed publication omits Retry-After' );

$response = $controller->get_publication( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publication', [ 'id' => 42, 'draft_id' => 81 ] ) );
meeting_draft_rest_same( [ 'get_status', 42, 81 ], $publication_service->calls[3], 'publication status dispatches correct IDs' );
meeting_draft_rest_same( 200, $response->status, 'publication status returns 200' );

$response = $controller->retry_publication( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publication/retry', [ 'id' => 42, 'draft_id' => 81 ], [] ) );
meeting_draft_rest_same( [ 'retry', 42, 81, [] ], $publication_service->calls[4], 'retry accepts omitted optional revision and idempotency key' );
meeting_draft_rest_same( 200, $response->status, 'completed retry returns 200' );
$response = $controller->retry_publication( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81/publication/retry', [ 'id' => 42, 'draft_id' => 81 ], [ 'expected_revision' => 0 ] ) );
meeting_draft_rest_same( 400, $response->status, 'retry rejects an invalid optional revision' );

$draft_service->create_result = new WP_Error( 'draft_conflict', 'The draft changed.', [ 'status' => 409, 'detail' => 'preserved' ] );
$service_error = $controller->create_draft( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts', [ 'id' => 42 ], [] ) );
meeting_draft_rest_same( 409, $service_error->status, 'service error preserves its HTTP status' );
meeting_draft_rest_same( 'draft_conflict', $service_error->data['code'] ?? null, 'service error preserves its code' );
meeting_draft_rest_same( 'The draft changed.', $service_error->data['message'] ?? null, 'service error preserves its message' );
meeting_draft_rest_same( 409, $service_error->data['data']['status'] ?? null, 'service error preserves data.status' );
meeting_draft_rest_same( 'preserved', $service_error->data['data']['detail'] ?? null, 'service error preserves other error data' );
meeting_draft_rest_no_store( $service_error, 'service error response' );

$GLOBALS['meeting_draft_logged_in'] = false;
$permission_error = $controller->can_manage( new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts', [ 'id' => 42 ] ) );
meeting_draft_rest_same( 'meeting_draft_forbidden', $permission_error->get_error_code(), 'permission error uses the draft forbidden code' );
meeting_draft_rest_same( 403, $permission_error->get_error_data()['status'] ?? null, 'permission error returns 403' );
meeting_draft_rest_same( 'Only group admins and moderators can manage meeting drafts.', $permission_error->get_error_message(), 'permission error uses the exact message' );
$permission_response = $controller->set_no_store_headers(
    $permission_error,
    null,
    new WP_REST_Request( '/iarf/v1/groups/42/meeting-drafts/81', [ 'id' => 42, 'draft_id' => 81 ] )
);
meeting_draft_rest_same( 403, $permission_response->status, 'permission error is converted to a REST response' );
meeting_draft_rest_no_store( $permission_response, 'permission error response' );
$unrelated = new WP_REST_Response( [ 'ok' => true ], 200 );
$unrelated = $controller->set_no_store_headers( $unrelated, null, new WP_REST_Request( '/iarf/v1/groups/42/meetings', [ 'id' => 42 ] ) );
meeting_draft_rest_assert( ! isset( $unrelated->get_headers()['cache-control'] ), 'no-store filter does not change non-draft routes' );

$GLOBALS['meeting_draft_logged_in'] = true;
$meeting_service = new IARF_Meetings_Service();
$meetings_controller = new IARF_Meetings_Controller( $meeting_service );
$meetings_controller->register_routes();
$meeting_routes = array_values( array_filter( $GLOBALS['meeting_draft_routes'], static function( $route ) {
    return 'iarf/v1' === $route[0] && '/groups/(?P<id>\d+)/meetings' === $route[1];
} ) );
$participant_routes = array_values( array_filter( $GLOBALS['meeting_draft_routes'], static function( $route ) {
    return 'iarf/v1' === $route[0] && '/groups/(?P<id>\d+)/meetings/(?P<meeting_id>\d+)/participants' === $route[1];
} ) );
meeting_draft_rest_same( [ 'group', 'selected' ], $meeting_routes[0][2][1]['args']['notification_audience']['enum'] ?? null, 'create route exposes the notification audience enum' );
meeting_draft_rest_same( [ 'group', 'selected' ], $participant_routes[0][2][1]['args']['notification_audience']['enum'] ?? null, 'participant replacement route exposes the notification audience enum' );
$meetings_controller->replace_participants( new WP_REST_Request(
    '/iarf/v1/groups/42/meetings/77/participants',
    [ 'id' => 42, 'meeting_id' => 77 ],
    [ 'user_ids' => [ 7, 8 ], 'notification_audience' => 'selected' ]
) );
meeting_draft_rest_same( [ 'replace_participants', 42, 77, [ 7, 8 ], true, 'selected' ], $meeting_service->calls[0], 'participant callback preserves notify_new and forwards selected audience' );
$meetings_controller->replace_participants( new WP_REST_Request(
    '/iarf/v1/groups/42/meetings/77/participants',
    [ 'id' => 42, 'meeting_id' => 77 ],
    [ 'user_ids' => [ 7, 8 ] ]
) );
meeting_draft_rest_same( null, $meeting_service->calls[1][5], 'participant callback forwards null when audience is absent' );

echo 'Meeting draft REST fixture passed (' . (int) $GLOBALS['meeting_draft_rest_assertions'] . " assertions).\n";
