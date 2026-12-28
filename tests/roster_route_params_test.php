<?php
/**
 * Roster routes must address the roster named in their own URL segment.
 *
 * check_read_permission previously preferred a roster_id from the merged
 * parameter bag over the route id, generate_blocks fell back to a body
 * roster_id the containers route never names, and get_roster served whatever
 * it loaded without rechecking read access. These fixtures drive the real
 * controller with an in-memory $wpdb: roster 74 belongs to a private group
 * the caller cannot read, roster 75 to a public group anyone can.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private $data = []
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
}

class WP_REST_Controller {
    protected $namespace = '';
    protected $rest_base = '';
}

final class WP_REST_Server {
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
    public const EDITABLE = 'POST, PUT, PATCH';
    public const DELETABLE = 'DELETE';
}

/**
 * Request double keeping URL, query, body and JSON sources apart, with
 * WordPress merged-bag access (JSON, then body, then query, then URL).
 */
final class Roster_Route_Request implements ArrayAccess {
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
    public function get_header( $name ) { return null; }

    public function get_param( $name ) {
        foreach ( [ $this->json, $this->body, $this->query, $this->url ] as $source ) {
            if ( isset( $source[ (string) $name ] ) ) return $source[ (string) $name ];
        }
        return null;
    }

    public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
    public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
    public function offsetSet( $offset, $value ): void { $this->json[ (string) $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->json[ (string) $offset ] ); }
}

final class Roster_Route_WPDB {
    public string $prefix = 'wp_';

    /** @var array<int,object> */
    public array $rosters = [];

    public function prepare( $query, ...$args ): array {
        return [ 'query' => (string) $query, 'args' => $args ];
    }

    public function get_var( $prepared ) {
        $id = (int) ( $prepared['args'][0] ?? 0 );
        $roster = $this->rosters[ $id ] ?? null;
        return $roster ? (string) $roster->group_id : null;
    }

    public function get_row( $prepared ) {
        $id = (int) ( $prepared['args'][0] ?? 0 );
        return $this->rosters[ $id ] ?? null;
    }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'default' ) { return $text; }
function add_action( ...$args ): void {}
function get_current_user_id(): int { return 7; }
function is_user_logged_in(): bool { return true; }
function current_user_can( $capability ): bool { return false; }
final class IARF_Cal_Database { public static function current_user_can_moderate_events(): bool { return false; } }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function groups_get_group( $args ) {
    $groups = [
        30 => (object) [ 'id' => 30, 'status' => 'private' ],
        31 => (object) [ 'id' => 31, 'status' => 'public' ],
    ];
    return $groups[ (int) ( $args['group_id'] ?? 0 ) ] ?? null;
}
function groups_is_user_member( $user_id, $group_id ): bool { return false; }
// User 7 administers group 31 (roster 75) only.
function groups_is_user_admin( $user_id, $group_id ): bool { return 7 === (int) $user_id && 31 === (int) $group_id; }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }

$GLOBALS['wpdb'] = new Roster_Route_WPDB();
$GLOBALS['wpdb']->rosters = [
    74 => (object) [ 'id' => 74, 'group_id' => 30 ],
    75 => (object) [ 'id' => 75, 'group_id' => 31 ],
];

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-roster-controller.php';

$passes = 0;
function roster_route_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

$controller = new IARF_Cal_REST_Roster_Controller();

// check_read_permission on /rosters/{id}: a query roster_id naming a public
// roster must not lend its readability to the private roster in the URL.
$request = new Roster_Route_Request(
    'GET',
    '/iarf-cal/v1/rosters/74',
    [ 'id' => '74' ],
    [ 'roster_id' => '75' ]
);
roster_route_assert(
    false === $controller->check_read_permission( $request ),
    'the roster read permission is decided for the URL id, not a query roster_id'
);

// The same routes the other way round: roster_id is the segment (items), and
// a query id naming the private roster must not block the public roster read.
$request = new Roster_Route_Request(
    'GET',
    '/iarf-cal/v1/rosters/75/items',
    [ 'roster_id' => '75' ],
    [ 'id' => '74' ]
);
roster_route_assert(
    true === $controller->check_read_permission( $request ),
    'the roster read permission follows the roster_id segment where the route names it'
);

// get_roster refuses a roster the caller may not read, even when a query
// roster_id points at a readable one.
$request = new Roster_Route_Request(
    'GET',
    '/iarf-cal/v1/rosters/74',
    [ 'id' => '74' ],
    [ 'roster_id' => '75' ]
);
$result = $controller->get_roster( $request );
roster_route_assert( $result instanceof WP_Error, 'get_roster refuses an unreadable roster' );
roster_route_assert(
    'rest_forbidden' === $result->get_error_code() && 403 === ( $result->get_error_data()['status'] ?? 0 ),
    'get_roster refusal is a 403 rest_forbidden'
);

// generate_blocks on the containers route: a differing body roster_id is
// ignored. The URL roster exists, so generation proceeds to its count
// validation (400 invalid count for count=0) instead of loading the body
// roster, which does not exist and would have answered 404.
$request = new Roster_Route_Request(
    'POST',
    '/iarf-cal/v1/containers/74/generate-blocks',
    [ 'id' => '74' ],
    [],
    [],
    [ 'roster_id' => 999, 'start_date' => '2026-09-01', 'count' => 0, 'period_type' => 'daily', 'timezone' => 'Europe/Warsaw' ]
);
$result = $controller->generate_blocks( $request );
roster_route_assert(
    $result instanceof WP_Error && 'rest_invalid_count' === $result->get_error_code(),
    'generate_blocks ignores a differing body roster_id and uses the URL roster'
);

// And the mirror image: no URL roster, but an existing body roster_id. The
// handler must answer for the URL roster (404), never generate into the
// body roster.
$request = new Roster_Route_Request(
    'POST',
    '/iarf-cal/v1/containers/999/generate-blocks',
    [ 'id' => '999' ],
    [],
    [],
    [ 'roster_id' => 74, 'start_date' => '2026-09-01', 'count' => 1, 'period_type' => 'daily', 'timezone' => 'Europe/Warsaw' ]
);
$result = $controller->generate_blocks( $request );
roster_route_assert(
    $result instanceof WP_Error && 'rest_not_found' === $result->get_error_code(),
    'generate_blocks never generates into a body roster_id'
);

// A client that sends roster_id equal to the URL segment keeps working: on
// the roster generate route the segment itself is roster_id.
$request = new Roster_Route_Request(
    'POST',
    '/iarf-cal/v1/rosters/75/generate',
    [ 'roster_id' => '75' ],
    [],
    [],
    [ 'roster_id' => 75, 'start_date' => '2026-09-01', 'count' => 0, 'period_type' => 'daily', 'timezone' => 'Europe/Warsaw' ]
);
$result = $controller->generate_blocks( $request );
roster_route_assert(
    $result instanceof WP_Error && 'rest_invalid_count' === $result->get_error_code(),
    'an equal body roster_id on the roster generate route still reaches the URL roster'
);

// The container routes' permission callback reads the route's own id: the
// admin of roster 75's group is refused on roster 74 whatever the body says,
// and allowed on 75 whatever the body says.
$request = new Roster_Route_Request( 'POST', '/iarf-cal/v1/containers/74/generate-blocks', [ 'id' => '74' ], [], [], [ 'id' => 75 ] );
roster_route_assert( false === $controller->check_container_admin_permission( $request ), 'container permission ignores a body id naming an administered roster' );
$request = new Roster_Route_Request( 'PUT', '/iarf-cal/v1/containers/75', [ 'id' => '75' ], [ 'id' => '74' ] );
roster_route_assert( true === $controller->check_container_admin_permission( $request ), 'container permission follows the URL id, not a query id' );

echo "Roster route parameter tests passed ({$passes} assertions).\n";
