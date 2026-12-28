<?php
/**
 * A REST path whose namespace differs in letter case stays under the policy.
 *
 * WordPress matches routes without regard to case, so /wp-json/IARF/v1/...
 * reaches the /iarf/v1/... handler. The inventory must still treat such a
 * path as managed; it has no exact policy entry, so the enforcer refuses it
 * as unclassified (403) instead of skipping the policy.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
}

/**
 * Request double with WordPress parameter sources kept apart, so the test
 * can place the same name in URL, query, body and JSON independently.
 * get_param() follows core order with isset() semantics (null is skipped).
 */
final class Namespace_Case_Request {
    /**
     * @param array<string,mixed> $url   URL segment parameters.
     * @param array<string,mixed> $query Query parameters.
     * @param array<string,mixed> $body  Form body parameters.
     * @param array<string,mixed> $json  JSON body parameters.
     */
    public function __construct(
        private string $method,
        private string $route,
        private array $url = [],
        private array $query = [],
        private array $body = [],
        private array $json = []
    ) {}

    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_url_params(): array { return $this->url; }
    public function get_query_params(): array { return $this->query; }
    public function get_body_params(): array { return $this->body; }
    public function get_json_params(): array { return $this->json; }
    public function get_header( $name ): string { return ''; }

    public function get_param( $name ) {
        foreach ( [ $this->json, $this->body, $this->query, $this->url ] as $source ) {
            if ( isset( $source[ (string) $name ] ) ) return $source[ (string) $name ];
        }
        return null;
    }

    public function get_params(): array {
        return array_merge( $this->url, $this->query, $this->body, $this->json );
    }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function sanitize_key( $value ): string {
    return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_current_user_id(): int { return 7; }
function add_filter( ...$args ): void { $GLOBALS['namespace_case_filters'][] = $args; }
function add_action( ...$args ): void {}
function iarf_security_audit_event( $event, $context = [] ): void {
    $GLOBALS['namespace_case_audits'][] = [ $event, $context ];
}
function iarf_rate_limit_identity( ...$args ) { return false; }

$GLOBALS['namespace_case_audits'] = [];
// Capture hook registrations instead of discarding them.
$GLOBALS['namespace_case_filters'] = [];

$root = dirname( __DIR__ );
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-route-policy-inventory.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-projection-registry.php',
    'class-rest-policy-enforcer.php',
] as $file ) {
    require $root . '/wp-content/plugins/iarf-network/inc/security/' . $file;
}

function namespace_case_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['namespace_case_passes'] = $passes;
}

$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);
$enforcer = new IARF_REST_Policy_Enforcer(
    $inventory,
    new IARF_Policy_Repository(),
    new IARF_Policy_Kernel(),
    new IARF_Projection_Registry()
);

foreach ( [ '/IARF/v1/me', '/Iarf/v1/activity/74/context', '/IARF-CAL/v1/containers/74/generate-blocks', '/iarf-lms/V1/courses', '/PANDATASK/v1/tasks' ] as $mixed ) {
    namespace_case_assert( $inventory->is_managed_route( $mixed ), "a mixed-case path is still managed: {$mixed}" );
    namespace_case_assert( null === $inventory->find( 'GET', $mixed ), "a mixed-case path has no policy entry: {$mixed}" );
}
namespace_case_assert( $inventory->is_managed_route( '/iarf/v1/me' ), 'the lower-case path is managed' );
namespace_case_assert( is_array( $inventory->find( 'GET', '/iarf/v1/me' ) ), 'the lower-case path keeps its policy entry' );
namespace_case_assert( ! $inventory->is_managed_route( '/wp/v2/posts' ) && ! $inventory->is_managed_route( '/WP/v2/posts' ), 'an unmanaged namespace stays unmanaged in any case' );

foreach ( [ '/IARF/v1/activity/74/context', '/IARF-LMS/v1/courses', '/Iarf/v1/me' ] as $mixed ) {
    $GLOBALS['namespace_case_audits'] = [];
    $result = $enforcer->authorize( null, new Namespace_Case_Request( 'GET', $mixed ), $mixed, [] );
    namespace_case_assert(
        $result instanceof WP_Error && 'rest_forbidden' === $result->get_error_code() && 403 === ( $result->get_error_data()['status'] ?? null ),
        "authorize refuses a mixed-case namespace with 403: {$mixed}"
    );
    namespace_case_assert(
        'policy_route_unclassified' === ( $GLOBALS['namespace_case_audits'][0][0] ?? null ),
        "the refusal is audited as unclassified: {$mixed}"
    );
}

echo "Namespace case tests passed ({$GLOBALS['namespace_case_passes']} assertions).\n";
