<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN', 'example.org' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}

final class IARF_Messaging_Service {
    public array $calls = [];

    public function handle_inbound_python_reply( ...$args ) {
        $this->calls[] = $args;
        return [ 'success' => true ];
    }
}

final class Inbound_Payload_Request {
    public function __construct( private array $params ) {}
    public function get_json_params(): array { return $this->params; }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-messaging-controller.php';

function inbound_payload_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['inbound_payload_passes'] = ++$passes;
}

$token = str_repeat( 'a', 64 );
$source = 'email:' . str_repeat( 'b', 64 );
$base = [
    'address'   => "reply+{$token}@example.org",
    'sender'    => 'member@example.test',
    'source_id' => $source,
    'text'      => "Looks good.\n\nGeorge",
];
$service = new IARF_Messaging_Service();
$controller = new IARF_Messaging_Controller( $service );

$legacy = $controller->handle_inbound_python_reply( new Inbound_Payload_Request( $base ) );
inbound_payload_assert( $legacy['success'] === true, 'legacy payload compatibility was lost' );
inbound_payload_assert(
    $service->calls[0][4] === [ 'content_format' => 'plain', 'parser_version' => 'legacy' ],
    'legacy payload does not receive explicit parser context'
);

$versioned = $controller->handle_inbound_python_reply(
    new Inbound_Payload_Request( [
        'address'        => $base['address'],
        'content_format' => 'plain',
        'parser_version' => 'mailbox-v2',
        'sender'         => $base['sender'],
        'source_id'      => $base['source_id'],
        'text'           => $base['text'],
    ] )
);
inbound_payload_assert( $versioned['success'] === true, 'versioned plain payload was rejected' );
inbound_payload_assert(
    $service->calls[1][4] === [ 'content_format' => 'plain', 'parser_version' => 'mailbox-v2' ],
    'versioned parser context was not forwarded to the service'
);

// Group emails name their Reply-To after the group; the address as a mail
// program writes it back reaches the service as the bare capability.
$named = $controller->handle_inbound_python_reply(
    new Inbound_Payload_Request( [ 'address' => "Garden Committee (all 12 members) <reply+{$token}@example.org>" ] + $base )
);
inbound_payload_assert( $named['success'] === true, 'a reply to the group-named address was rejected' );
inbound_payload_assert(
    $service->calls[2][0] === "reply+{$token}@example.org",
    'the group-named address did not reach the service as the bare capability'
);

$html_document = $controller->handle_inbound_python_reply(
    new Inbound_Payload_Request( [
        'address'        => $base['address'],
        'content_format' => 'plain',
        'parser_version' => 'mailbox-v2',
        'sender'         => $base['sender'],
        'source_id'      => $base['source_id'],
        'text'           => '<html><body>Raw mail markup</body></html>',
    ] )
);
inbound_payload_assert(
    $html_document instanceof WP_Error
        && $html_document->get_error_code() === 'inbound_reply_requires_parser_upgrade'
        && ( $html_document->get_error_data()['status'] ?? 0 ) === 400,
    'an HTML document was accepted through the plain-text transport'
);

$legacy_html_document = $controller->handle_inbound_python_reply(
    new Inbound_Payload_Request( [
        'address'   => $base['address'],
        'sender'    => $base['sender'],
        'source_id' => $base['source_id'],
        'text'      => '<html><body>Legacy worker markup</body></html>',
    ] )
);
inbound_payload_assert(
    $legacy_html_document instanceof WP_Error
        && $legacy_html_document->get_error_code() === 'inbound_reply_requires_parser_upgrade'
        && ( $legacy_html_document->get_error_data()['status'] ?? 0 ) === 425,
    'a legacy HTML payload was not made safely retryable during rollout'
);

$html_format = $controller->handle_inbound_python_reply(
    new Inbound_Payload_Request( [
        'address'        => $base['address'],
        'content_format' => 'html',
        'parser_version' => 'mailbox-v2',
        'sender'         => $base['sender'],
        'source_id'      => $base['source_id'],
        'text'           => 'Raw mail markup',
    ] )
);
inbound_payload_assert(
    $html_format instanceof WP_Error
        && $html_format->get_error_code() === 'invalid_inbound_reply',
    'an unsupported HTML content contract was accepted'
);

$extra_field = $controller->handle_inbound_python_reply(
    new Inbound_Payload_Request( $base + [ 'unexpected' => 'value' ] )
);
inbound_payload_assert(
    $extra_field instanceof WP_Error
        && $extra_field->get_error_code() === 'invalid_inbound_reply_schema',
    'an unversioned payload with an extra field was accepted'
);

echo 'Inbound email payload contract tests passed (' .
    (int) $GLOBALS['inbound_payload_passes'] .
    " assertions).\n";
