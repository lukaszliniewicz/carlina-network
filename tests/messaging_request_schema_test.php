<?php

declare( strict_types=1 );

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code, string $message, array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class IARF_Messaging_Service {
    public array $sent_messages = [];
    public array $thread_requests = [];

    public function send_message_custom( int $user_id, array $params ) {
        $this->sent_messages[] = [ $user_id, $params ];
        return [ 'sent' => true ];
    }

    public function get_single_thread( int $thread_id, int $user_id, int $before_id = 0 ) {
        $this->thread_requests[] = [ $thread_id, $user_id, $before_id ];
        return [ 'thread_id' => $thread_id ];
    }
}

final class IARF_Request_Idempotency_Store {
    public static int $calls = 0;
    public static string $next_key = '';
    public static array $last_params = [];

    public static function key_from_request( $request, array $params = [] ): string {
        self::$calls++;
        self::$last_params = $params;
        return self::$next_key;
    }
}

final class Messaging_Request_Schema_Test_Request implements ArrayAccess {
    public function __construct(
        private $json_params = null,
        private array $path_params = [],
        private array $query_params = [],
        private array $headers = []
    ) {}

    public function get_json_params() { return $this->json_params; }
    public function get_query_params(): array { return $this->query_params; }
    public function get_param( string $key ) { return $this->query_params[ $key ] ?? $this->path_params[ $key ] ?? null; }
    public function get_header( string $name ): string { return $this->headers[ $name ] ?? ''; }

    public function offsetExists( mixed $offset ): bool {
        return array_key_exists( $offset, $this->path_params ) || array_key_exists( $offset, $this->query_params );
    }

    public function offsetGet( mixed $offset ): mixed {
        return $this->path_params[ $offset ] ?? $this->query_params[ $offset ] ?? null;
    }

    public function offsetSet( mixed $offset, mixed $value ): void {
        $this->path_params[ $offset ] = $value;
    }

    public function offsetUnset( mixed $offset ): void {
        unset( $this->path_params[ $offset ], $this->query_params[ $offset ] );
    }
}

$GLOBALS['messaging_request_schema_routes'] = [];
function register_rest_route( string $namespace, string $route, array $definition ): bool {
    $GLOBALS['messaging_request_schema_routes'][] = [
        'namespace' => $namespace,
        'route' => $route,
        'definition' => $definition,
    ];
    return true;
}
function is_user_logged_in(): bool { return true; }
function get_current_user_id(): int { return 41; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

function messaging_request_schema_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Messaging request schema test failed: {$message}\n" );
        exit( 1 );
    }
}

function messaging_request_schema_route( string $path, string $method ): array {
    foreach ( $GLOBALS['messaging_request_schema_routes'] as $registered ) {
        if ( $registered['namespace'] === 'iarf/v1'
            && $registered['route'] === $path
            && $registered['definition']['methods'] === $method
        ) {
            return $registered['definition'];
        }
    }

    messaging_request_schema_assert( false, "missing {$method} {$path} route" );
    return [];
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-messaging-controller.php';

$service = new IARF_Messaging_Service();
$controller = new IARF_Messaging_Controller( $service );
$controller->register_routes();

$send_route = messaging_request_schema_route( '/messages', 'POST' );
$send_args = $send_route['args'];
$message_description = 'Message text or HTML. Required unless a positive attachment_id is supplied; use an empty string for an attachment-only message.';
$send_fields = [ 'message', 'id', 'recipients', 'attachment_id', 'idempotency_key' ];
messaging_request_schema_assert( array_keys( $send_args ) === $send_fields, 'canonical send args are present in declared order' );
foreach ( $send_fields as $field ) {
    messaging_request_schema_assert( array_key_exists( 'required', $send_args[ $field ] ) && $send_args[ $field ]['required'] === false, "{$field} remains optional at the property level" );
    messaging_request_schema_assert( ! array_key_exists( 'default', $send_args[ $field ] ), "{$field} has no default that would rewrite the payload" );
    messaging_request_schema_assert( array_key_exists( 'sanitize_callback', $send_args[ $field ] ) && $send_args[ $field ]['sanitize_callback'] === null, "{$field} explicitly disables sanitization while retaining its schema" );
    messaging_request_schema_assert( ( $send_args[ $field ]['validate_callback'] ?? null ) === 'rest_validate_request_arg', "{$field} keeps WordPress's schema check on the raw value" );
}
messaging_request_schema_assert( $send_args['message']['type'] === 'string' && $send_args['message']['description'] === $message_description, 'send message field has the conditional-use description' );
messaging_request_schema_assert( $send_args['id']['type'] === [ 'integer', 'null' ] && $send_args['id']['minimum'] === 0, 'send id accepts null or a nonnegative conversation ID' );
messaging_request_schema_assert( $send_args['id']['description'] === 'Existing conversation ID. Use the returned thread_id as body.id. Omit, use null, or use 0 when supplying recipients.', 'send id explains reply and new-conversation usage' );
messaging_request_schema_assert( $send_args['recipients']['type'] === 'array' && $send_args['recipients']['items'] === [ 'type' => 'integer', 'minimum' => 1 ], 'recipients declare positive integer items without a list-level minimum' );
messaging_request_schema_assert( $send_args['recipients']['description'] === 'Positive member user IDs. Required and non-empty when id is absent or 0. Omit when replying to an existing conversation.', 'recipients explain conditional use' );
messaging_request_schema_assert( $send_args['attachment_id']['type'] === [ 'integer', 'null' ] && $send_args['attachment_id']['minimum'] === 0, 'attachment_id accepts null or a nonnegative ID' );
messaging_request_schema_assert( $send_args['attachment_id']['description'] === 'Ready protected message attachment owned by the actor. Positive for an attachment-only message; null or 0 means no attachment.', 'attachment_id explains ownership and attachment-only use' );
messaging_request_schema_assert( $send_args['idempotency_key']['type'] === 'string' && $send_args['idempotency_key']['minLength'] === 16 && $send_args['idempotency_key']['maxLength'] === 128 && $send_args['idempotency_key']['pattern'] === '^[A-Za-z0-9_.:-]{16,128}$', 'idempotency key constraints are preserved' );
messaging_request_schema_assert( str_contains( $send_args['idempotency_key']['description'], 'Idempotency-Key' ) && str_contains( $send_args['idempotency_key']['description'], 'Generic MCP calls must use body.idempotency_key because they do not expose custom HTTP headers.' ), 'idempotency description preserves header guidance and explains generic MCP body keys' );
messaging_request_schema_assert( ! array_intersect( [ 'thread_id', 'recipient_ids', 'user_id' ], array_keys( $send_args ) ), 'send schema exposes no aliases or user_id' );

$mcp = $send_route['iarf_mcp'];
messaging_request_schema_assert( str_contains( $mcp['summary'], 'Immediately send' ) && str_contains( $mcp['summary'], 'body.id' ) && str_contains( $mcp['summary'], 'returned thread_id' ) && str_contains( $mcp['summary'], 'recipients' ), 'MCP summary explains immediate canonical send and reply/new-thread fields' );
messaging_request_schema_assert( str_contains( $mcp['side_effects'], 'Immediately' ), 'MCP side effects say sends happen immediately' );
messaging_request_schema_assert( str_starts_with( $mcp['idempotency'], 'Optional body.idempotency_key or Idempotency-Key header. Reuse the same key only for the same message request.' ) && str_contains( $mcp['idempotency'], 'Generic MCP calls must use body.idempotency_key' ) && str_contains( $mcp['idempotency'], 'identical payload' ), 'MCP idempotency guidance preserves prior wording and explains generic MCP retries' );

$thread_with = messaging_request_schema_route( '/messages/thread-with/(?P<ids>[\d,]+)', 'GET' );
messaging_request_schema_assert( $thread_with['args']['ids'] === [
    'type' => 'string',
    'required' => true,
    'pattern' => '^[1-9][0-9]*(,[1-9][0-9]*)*$',
    'description' => 'Comma-separated participant user IDs; the current actor is included automatically.',
], 'thread-with ids declare the canonical required positive comma-separated format' );

$message_path = '/messages/(?P<id>\d+)';
$message_id_schema = [ 'type' => 'integer', 'required' => true, 'minimum' => 1, 'description' => 'Message ID.' ];
foreach ( [ 'POST', 'DELETE' ] as $method ) {
    $definition = messaging_request_schema_route( $message_path, $method );
    messaging_request_schema_assert( $definition['args']['id'] === $message_id_schema, "{$method} message route declares a required positive message ID" );
}
$update_args = messaging_request_schema_route( $message_path, 'POST' )['args'];
messaging_request_schema_assert( $update_args['message'] === [
    'type' => 'string',
    'required' => false,
    'description' => 'Complete replacement text or HTML; omitted means empty. Include the current text when changing only an attachment.',
], 'message update schema describes complete replacement text' );
messaging_request_schema_assert( $update_args['attachment_id']['type'] === [ 'integer', 'null' ] && $update_args['attachment_id']['required'] === false && $update_args['attachment_id']['minimum'] === 0, 'message update declares optional attachment ID' );

$conversation_path = '/messages/thread/(?P<id>\d+)';
$conversation_id_schema = [ 'type' => 'integer', 'required' => true, 'minimum' => 1, 'description' => 'Conversation ID.' ];
foreach ( [ 'GET', 'DELETE' ] as $method ) {
    $definition = messaging_request_schema_route( $conversation_path, $method );
    messaging_request_schema_assert( $definition['args']['id'] === $conversation_id_schema, "{$method} thread route declares a required positive conversation ID" );
}
$thread_get_args = messaging_request_schema_route( $conversation_path, 'GET' )['args'];
messaging_request_schema_assert( $thread_get_args['before_id'] === [
    'type' => 'integer',
    'required' => false,
    'minimum' => 0,
    'description' => 'Return messages older than this message ID. Omit or use 0 for the latest page.',
], 'thread pagination schema accepts the existing zero sentinel for the latest page' );
$subject_args = messaging_request_schema_route( $conversation_path . '/subject', 'POST' )['args'];
messaging_request_schema_assert( $subject_args['id'] === $conversation_id_schema, 'subject route declares a required positive conversation ID' );
messaging_request_schema_assert( $subject_args['subject'] === [
    'type' => 'string',
    'required' => false,
    'description' => 'Complete conversation subject; an empty string clears it.',
], 'subject route describes full replacement and clearing' );
$leave_args = messaging_request_schema_route( $conversation_path . '/leave', 'POST' )['args'];
messaging_request_schema_assert( $leave_args['id'] === $conversation_id_schema, 'leave route declares a required positive conversation ID' );

$invalid_bodies = [ null, 'scalar', 42, false, new stdClass(), [ 'message', 'recipients' ] ];
foreach ( $invalid_bodies as $body ) {
    $before_key_calls = IARF_Request_Idempotency_Store::$calls;
    $before_send_calls = count( $service->sent_messages );
    $result = $controller->send_message_custom( new Messaging_Request_Schema_Test_Request( $body ) );
    messaging_request_schema_assert(
        $result instanceof WP_Error
        && $result->get_error_code() === 'invalid_message_request'
        && $result->get_error_message() === 'Provide a JSON object containing message and either id or recipients.'
        && $result->get_error_data()['status'] === 400,
        'non-object send body gets the specified invalid_message_request 400'
    );
    messaging_request_schema_assert( IARF_Request_Idempotency_Store::$calls === $before_key_calls, 'invalid body is rejected before idempotency key extraction' );
    messaging_request_schema_assert( count( $service->sent_messages ) === $before_send_calls, 'invalid body is rejected before message service send' );
}

$payload = [
    'message' => '<p>preserve me</p>',
    'recipients' => [ 8 ],
    'attachment_id' => null,
    'opaque_extension' => [ 'keep' => true ],
];
IARF_Request_Idempotency_Store::$next_key = 'header-retry-key-0001';
$accepted = $controller->send_message_custom( new Messaging_Request_Schema_Test_Request( $payload ) );
$expected_payload = $payload;
$expected_payload['idempotency_key'] = IARF_Request_Idempotency_Store::$next_key;
messaging_request_schema_assert( $accepted === [ 'sent' => true ], 'valid object reaches the message service' );
messaging_request_schema_assert( IARF_Request_Idempotency_Store::$last_params === $payload, 'key extraction receives the unchanged JSON object' );
messaging_request_schema_assert( end( $service->sent_messages ) === [ 41, $expected_payload ], 'valid payload is forwarded unchanged except for existing idempotency key injection' );

IARF_Request_Idempotency_Store::$next_key = '';
$empty_object_result = $controller->send_message_custom( new Messaging_Request_Schema_Test_Request( [] ) );
messaging_request_schema_assert( $empty_object_result === [ 'sent' => true ] && end( $service->sent_messages ) === [ 41, [] ], 'empty object representation is allowed through without adding defaults' );

$decimal_string_payload = [ 'message' => 'raw decimal strings', 'id' => '0', 'recipients' => [ '8', '9' ] ];
$decimal_string_result = $controller->send_message_custom( new Messaging_Request_Schema_Test_Request( $decimal_string_payload ) );
$forwarded_decimal_string_payload = end( $service->sent_messages )[1];
messaging_request_schema_assert( $decimal_string_result === [ 'sent' => true ] && $forwarded_decimal_string_payload === $decimal_string_payload, 'decimal-string IDs and recipients are forwarded without type coercion' );
messaging_request_schema_assert( IARF_Request_Idempotency_Store::$last_params === $decimal_string_payload, 'idempotency key extraction receives the original decimal-string values' );
messaging_request_schema_assert( is_string( $forwarded_decimal_string_payload['id'] ) && is_string( $forwarded_decimal_string_payload['recipients'][0] ) && is_string( $forwarded_decimal_string_payload['recipients'][1] ), 'decimal-string ID and recipient values remain strings' );

$_GET['before_id'] = '900';
$controller->get_single_thread( new Messaging_Request_Schema_Test_Request( null, [ 'id' => 73 ], [ 'before_id' => '24' ] ) );
$controller->get_single_thread( new Messaging_Request_Schema_Test_Request( null, [ 'id' => 73 ], [] ) );
$controller->get_single_thread( new Messaging_Request_Schema_Test_Request( null, [ 'id' => 73 ], [ 'before_id' => '0' ] ) );
$controller->get_single_thread( new Messaging_Request_Schema_Test_Request( null, [ 'id' => 73 ], [ 'before_id' => 0 ] ) );
messaging_request_schema_assert( $service->thread_requests[0] === [ 73, 41, 24 ], 'before_id comes from the request query when global GET differs' );
messaging_request_schema_assert( $service->thread_requests[1] === [ 73, 41, 0 ], 'absent request before_id does not inherit global GET' );
messaging_request_schema_assert( $service->thread_requests[2] === [ 73, 41, 0 ], 'the browser initial-page query string requests the latest page' );
messaging_request_schema_assert( $service->thread_requests[3] === [ 73, 41, 0 ], 'an explicit integer zero requests the latest page' );
unset( $_GET['before_id'] );

echo "Messaging request schema tests passed.\n";
