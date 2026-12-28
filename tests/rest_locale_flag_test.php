<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

/** Stores parameters by source, as core's WP_REST_Request does. */
final class WP_REST_Request {
    public int $query_writes = 0;
    private array $params;

    public function __construct( array $query = [], array $body = [] ) {
        $this->params = [ 'URL' => [], 'GET' => $query, 'POST' => $body, 'FILES' => [], 'JSON' => null, 'defaults' => [] ];
    }
    public function get_query_params(): array { return $this->params['GET']; }
    public function set_query_params( $params ): void { $this->query_writes++; $this->params['GET'] = $params; }
    public function get_body_params(): array { return $this->params['POST']; }
    public function get_params(): array { return array_merge( $this->params['POST'], $this->params['GET'] ); }
}

$filters = [];
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {
    $GLOBALS['filters'][] = [ $hook, $callback, $priority, $accepted_args ];
}
function add_action( ...$args ): void {}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once $root . '/inc/localisation.php';

$failures = [];
$checks   = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $condition ) $failures[] = $message;
};

$hook = array_values( array_filter(
    $filters,
    static fn( array $filter ): bool => $filter[0] === 'rest_pre_dispatch' && $filter[1] === 'iarf_network_drop_rest_locale_flag_v1'
) );
$assert( count( $hook ) === 1 && $hook[0][2] === 0 && $hook[0][3] === 3, 'The flag is dropped on rest_pre_dispatch at priority 0 with three arguments.' );

// Every other Network pre-dispatch check (approval, uploads) must already see the request without the flag.
$later = [];
$sources = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/inc', FilesystemIterator::SKIP_DOTS ) );
foreach ( $sources as $file ) {
    if ( $file->getExtension() !== 'php' ) continue;
    preg_match_all( "/add_filter\(\s*'rest_pre_dispatch'\s*,\s*([^,]+?)\s*(?:,\s*(-?\d+))?\s*(?:,\s*\d+\s*)?\)/", (string) file_get_contents( $file->getPathname() ), $matches, PREG_SET_ORDER );
    foreach ( $matches as $match ) {
        if ( str_contains( $match[1], 'iarf_network_drop_rest_locale_flag_v1' ) ) continue;
        $later[] = (int) ( $match[2] ?? 10 );
    }
}
$assert( $later !== [] && min( $later ) > 0, 'Every other Network rest_pre_dispatch filter runs after the flag is dropped.' );

$request = new WP_REST_Request( [ '_locale' => 'user', 'page' => '2' ], [ 'content' => 'x' ] );
$assert( iarf_network_drop_rest_locale_flag_v1( null, null, $request ) === null, 'An undecided dispatch stays undecided.' );
$assert( $request->get_query_params() === [ 'page' => '2' ], 'The flag leaves the query; other query parameters stay.' );
$assert( $request->get_body_params() === [ 'content' => 'x' ], 'The body is untouched.' );

$only_flag = new WP_REST_Request( [ '_locale' => 'user' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $only_flag );
$assert( $only_flag->get_query_params() === [] && $only_flag->get_params() === [], 'A read that sent only the flag reaches routes that refuse any query parameter as a read with none.' );

$other_value = new WP_REST_Request( [ '_locale' => 'pl_PL' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $other_value );
$assert( $other_value->get_query_params() === [], 'Any value of the flag is dropped; WordPress honours only "user".' );

$plain = new WP_REST_Request( [ 'page' => '1' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $plain );
$assert( $plain->query_writes === 0, 'A request without the flag is not rewritten.' );

// TR-69: the page-language flag Site Platform reads from $_GET leaves the request the same way.
$page = new WP_REST_Request( [ '_locale' => 'user', '_iarf_locale' => 'pl_PL', 'page' => '2' ], [ 'content' => 'x' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $page );
$assert( $page->get_query_params() === [ 'page' => '2' ], 'Both flags leave the query exactly as the app sends them; other parameters stay.' );
$assert( $page->get_body_params() === [ 'content' => 'x' ], 'The body is untouched when both flags are dropped.' );
$assert( $page->query_writes === 1, 'Both flags are dropped in one write.' );

$page_only = new WP_REST_Request( [ '_iarf_locale' => 'de_DE_formal' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $page_only );
$assert( $page_only->get_params() === [], 'The page flag alone is dropped, so strict routes see a request with no parameters.' );

// Plain permalinks: WordPress copies $_GET, rest_route included, into the query. The route is not an argument of the request.
$plain_permalinks = new WP_REST_Request( [ 'rest_route' => '/iarf-cal/v1/worship-series/abc/revise', '_locale' => 'user', 'page' => '2' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $plain_permalinks );
$assert( $plain_permalinks->get_query_params() === [ 'page' => '2' ], 'rest_route leaves the query with the language flags; other parameters stay.' );

$rest_route_only = new WP_REST_Request( [ 'rest_route' => '/iarf-cal/v1/worship-series/abc/revise' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $rest_route_only );
$assert( $rest_route_only->get_params() === [], 'A plain-permalink request with no parameter of its own reaches strict routes with none.' );

$rm_locale = new WP_REST_Request( [ 'locale' => 'pl_PL', '_iarf_locale' => 'pl_PL' ] );
iarf_network_drop_rest_locale_flag_v1( null, null, $rm_locale );
$assert( $rm_locale->get_query_params() === [ 'locale' => 'pl_PL' ], 'Another plugin’s own `locale` parameter is untouched.' );

$decided = new stdClass();
$assert( iarf_network_drop_rest_locale_flag_v1( $decided, null, $request ) === $decided, 'An earlier dispatch result is passed through.' );
$assert( iarf_network_drop_rest_locale_flag_v1( null, null, new stdClass() ) === null, 'Anything other than a REST request is ignored.' );

if ( $failures ) {
    fwrite( STDERR, "REST locale flag test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "REST locale flag test passed ({$checks} checks).\n";
