<?php
/**
 * The by-slug course read addresses the slug in its URL, never a supplied id.
 *
 * get_course() serves both /courses/{id} and /courses/by-slug/{slug} and
 * used to prefer a merged-bag id over the slug, so ?id=999 on a by-slug read
 * loaded course 999 instead of the slug's course. The controller now reads
 * the identifier from the route's own segment. A recording course-service
 * double captures the identifier the controller asks for; it answers with a
 * marker error so the read stops at the service boundary.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}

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

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return 7; }
function rest_ensure_response( $value ) { return $value; }

/** Request double with URL segments kept apart from query parameters. */
final class By_Slug_Request {
    /**
     * @param array<string,mixed>|null $url   URL parameters, or null for a
     *                                        double without get_url_params().
     * @param array<string,mixed>      $query Query parameters.
     */
    public function __construct(
        private ?array $url,
        private array $query = []
    ) {}

    public function get_param( $name ) {
        if ( isset( $this->query[ (string) $name ] ) ) return $this->query[ (string) $name ];
        return $this->url[ (string) $name ] ?? null;
    }

    public function get_url_params(): array {
        // Doubles below that omit URL support use a separate class; this
        // double always carries a URL bag, possibly empty.
        return $this->url ?? [];
    }
}

/** Legacy double with no URL parameters at all (get_param() bag only). */
final class By_Slug_Bag_Request {
    /** @param array<string,mixed> $params */
    public function __construct( private array $params = [] ) {}

    public function get_param( $name ) { return $this->params[ (string) $name ] ?? null; }
}

final class By_Slug_Recording_Course_Service {
    /** @var array<int,mixed> */
    public array $identifiers = [];

    public function get_course( $identifier, $user_id = 0, $view = '', $language = '' ) {
        $this->identifiers[] = $identifier;
        // Marker: the controller returns service errors unchanged, which
        // stops this fixture at the boundary under test.
        return new WP_Error( 'by_slug_fixture_stop', 'Fixture boundary reached.' );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

$passes = 0;
function by_slug_assert( bool $condition, string $message ): void {
    global $passes;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
}

$controller_reflection = new ReflectionClass( 'IARF_LMS_API_Controller' );
$controller = $controller_reflection->newInstanceWithoutConstructor();
$service = new By_Slug_Recording_Course_Service();
$service_property = new ReflectionProperty( 'IARF_LMS_API_Controller', 'course_service' );
$service_property->setAccessible( true );
$service_property->setValue( $controller, $service );

// By-slug route: a query id must not redirect the read to another course.
$result = $controller->get_course( new By_Slug_Request(
    [ 'slug' => 'published-course' ],
    [ 'id' => '999' ]
) );
by_slug_assert( $result instanceof WP_Error, 'the by-slug read reaches the course service' );
by_slug_assert(
    'published-course' === ( $service->identifiers[0] ?? null ),
    'the by-slug read asks for the URL slug, not the query id'
);

// Id route: the URL id decides, a query slug must not redirect it either.
$result = $controller->get_course( new By_Slug_Request(
    [ 'id' => '74' ],
    [ 'slug' => 'other-course' ]
) );
by_slug_assert(
    '74' === ( $service->identifiers[1] ?? null ),
    'the id read asks for the URL id, not a query slug'
);

// A caller with no URL parameters keeps the merged-bag read.
$result = $controller->get_course( new By_Slug_Bag_Request( [ 'id' => 11 ] ) );
by_slug_assert(
    11 === ( $service->identifiers[2] ?? null ),
    'a parameter-bag caller without URL parameters still reads by id'
);

echo "LMS by-slug route parameter tests passed ({$passes} assertions).\n";
