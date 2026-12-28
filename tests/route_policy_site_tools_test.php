<?php
declare( strict_types = 1 );

/**
 * The route policy tools for a site whose own plugin has REST routes: the export, the builder and the coverage check.
 *
 * The export records which namespaces the site adds to the policy. The builder and the coverage check run without
 * WordPress, so they take those names from the export, and what the site has reviewed from the rows it supplies.
 *
 *   php tests/route_policy_site_tools_test.php
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
$root = dirname( __DIR__ );

// The site, in a process of its own: the exporter runs over the registrations and the answer that the test wrote down.
if ( ( $argv[1] ?? '' ) === '--site' ) {
    define( 'WP_CLI', true );
    $GLOBALS['site'] = json_decode( (string) file_get_contents( $argv[2] ), true, 512, JSON_THROW_ON_ERROR );
    function apply_filters( string $tag, mixed $value ): mixed {
        return $tag === 'iarf_route_policy_namespaces' ? $GLOBALS['site']['answer'] : $value;
    }
    function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
        return json_encode( $value, $flags );
    }
    function rest_get_server(): object {
        return new class {
            public function get_routes(): array {
                $routes = [];
                foreach ( $GLOBALS['site']['routes'] as $route ) {
                    $route['methods'] = array_fill_keys( $route['methods'], true );
                    $routes[ $route['path'] ][] = $route;
                }
                return $routes;
            }
        };
    }
    require $root . '/ops/export-route-inventory.php';
    exit( 0 );
}

$checks = 0;
$check = static function ( bool $ok, string $label ) use ( &$checks ): void {
    $checks++;
    if ( ! $ok ) {
        throw new RuntimeException( $label );
    }
};
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$inventory = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
$folder = sys_get_temp_dir() . '/iarf-site-tools-' . bin2hex( random_bytes( 6 ) );
mkdir( $folder, 0700 );
$write = static function ( string $name, string $content ) use ( $folder ): string {
    file_put_contents( $folder . '/' . $name, $content );
    return $folder . '/' . $name;
};
$write_json = static fn( string $name, array $document ): string => $write( $name, json_encode( $document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) );
$write_rows = static fn( string $name, array $rows ): string => $write( $name, "<?php\nif ( ! defined( 'ABSPATH' ) ) exit;\nreturn " . var_export( $rows, true ) . ";\n" );
/** Run a PHP command: its exit code, what it printed, and its errors. */
$run = static function ( string ...$command ): array {
    $process = proc_open( [ PHP_BINARY, ...$command ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
    $output = (string) stream_get_contents( $pipes[1] );
    $errors = (string) stream_get_contents( $pipes[2] );
    fclose( $pipes[1] );
    fclose( $pipes[2] );
    return [ proc_close( $process ), $output, $errors ];
};
$export = static function ( array $routes, mixed $answer ) use ( $run, $write_json ): array {
    [ $status, $output, $errors ] = $run( __FILE__, '--site', $write_json( 'site.json', [ 'routes' => $routes, 'answer' => $answer ] ) );
    if ( $status !== 0 ) throw new RuntimeException( 'The export failed: ' . $errors );
    return json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
};
/** The builder's inventory and the rows it wrote for the site, by path. */
$build = static function ( array $exported, ?array $site_rows ) use ( $run, $root, $folder, $write_json, $write_rows ): array {
    $command = [ $root . '/ops/build-route-policy-inventory.php', $write_json( 'export.json', $exported ), $folder . '/built-rows.php' ];
    if ( $site_rows !== null ) $command[] = $write_rows( 'rows-' . bin2hex( random_bytes( 4 ) ) . '.php', $site_rows );
    [ $status, $output, $errors ] = $run( ...$command );
    if ( $status !== 0 ) throw new RuntimeException( 'The builder failed: ' . $errors );
    $rows = require $folder . '/built-rows.php';
    return [ json_decode( $output, true, 512, JSON_THROW_ON_ERROR ), array_column( $rows, null, 'path' ) ];
};
/** The coverage check's exit code, its summary and its errors. */
$cover = static function ( array $exported, ?array $site_rows ) use ( $run, $root, $inventory_path, $write_json, $write_rows ): array {
    $command = [ $root . '/ops/check-route-policy-coverage.php', $write_json( 'export.json', $exported ), $inventory_path ];
    if ( $site_rows !== null ) $command[] = $write_rows( 'rows-' . bin2hex( random_bytes( 4 ) ) . '.php', array_values( $site_rows ) );
    [ $status, $output, $errors ] = $run( ...$command );
    return [ $status, json_decode( $output, true ) ?? [], $errors ];
};

try {
    $registration = static fn( array $row ): array => [
        'path'                => $row['path'],
        'methods'             => $row['methods'],
        'callback'            => $row['callback'],
        'permission_callback' => $row['permission_callback'],
        'args'                => $row['schema']['request'],
    ];
    $network = array_map( $registration, array_slice( $inventory['routes'], 0, 5 ) );
    $network_methods = array_sum( array_map( static fn( array $route ): int => count( $route['methods'] ), $network ) );
    $reviewed = [
        'path'                => '/example-records/v1/items',
        'methods'             => [ 'GET' ],
        'callback'            => 'Example_Records_Controller::items',
        'permission_callback' => 'Example_Records_Controller::can_read',
        'args'                => [ 'search' => [ 'required' => false, 'type' => 'string' ] ],
    ];
    $new = [
        'path'                => '/example-records/v1/items/(?P<id>[\d]+)',
        'methods'             => [ 'POST' ],
        'callback'            => 'Example_Records_Controller::update',
        'permission_callback' => 'Example_Records_Controller::can_write',
        'args'                => [ 'id' => [ 'required' => true, 'type' => 'integer' ] ],
    ];
    $foreign = [ 'path' => '/third-party/v1/status', 'methods' => [ 'GET' ], 'callback' => 'Third_Party::status', 'permission_callback' => '__return_true', 'args' => [] ];
    $decision = [
        'owner'               => 'example_records',
        'permission_model'    => 'approved_account',
        'auth_class'          => 'approved_member',
        'resource'            => [ 'type' => 'record_collection', 'resolver' => 'collection', 'scope' => '' ],
        'action'              => 'list',
        'data_class'          => 'member',
        'projection'          => 'record_collection.member',
        'cache_policy'        => 'private',
        'rate_policy'         => 'member-read',
        'idempotency'         => 'safe',
        'classification_rule' => 'example-records-members',
        'public_mutation'     => false,
        'required_capability' => null,
        'service_scope'       => null,
    ];
    // The row the site supplies for the first route. Its argument list is from before the plugin gained the search.
    $row = [
        'id'                  => substr( hash( 'sha256', 'example-records/v1|GET|/example-records/v1/items|Example_Records_Controller::items' ), 0, 20 ),
        'namespace'           => 'example-records/v1',
        'methods'             => [ 'GET' ],
        'path'                => $reviewed['path'],
        'callback'            => $reviewed['callback'],
        'permission_callback' => $reviewed['permission_callback'],
        'schema'              => [ 'source' => 'registered_args', 'request' => [], 'response' => 'projection:record_collection.member' ],
    ] + $decision;

    // 1. The export holds the routes of the namespaces the site adds, and records its answer.
    $exported = $export( [ ...$network, $reviewed, $new, $foreign ], [ 'example-records' ] );
    $check( $exported['site_namespaces'] === [ 'example-records' ], 'the export records the site\'s answer' );
    $check( array_column( $exported['routes'], 'path' ) === [ $reviewed['path'], $new['path'], ...array_column( $network, 'path' ) ], 'the export holds the site\'s routes and the Network\'s, and no route of another plugin' );
    $silent = $export( [ ...$network, $reviewed, $foreign ], [] );
    $check( $silent['site_namespaces'] === [] && array_column( $silent['routes'], 'path' ) === array_column( $network, 'path' ), 'without an answer the export holds the Network\'s routes' );
    $check( $export( [ $reviewed, $foreign ], [ '/example-records/v1/', 5 ] )['site_namespaces'] === [ '/example-records/v1/' ], 'an entry that is no text is left out of the record' );

    // 2. The builder keeps what the site has reviewed, for exactly that registration.
    [ $built, $rows ] = $build( $exported, [ $row ] );
    $check( array_unique( array_column( $built['routes'], 'owner' ) ) === [ 'iarf_network' ] && count( $built['routes'] ) === count( $network ), 'the inventory holds the Network\'s rows only' );
    $check( $built['managed_namespaces'] === $inventory['managed_namespaces'], 'the inventory keeps the Network\'s own list of namespaces' );
    $check( array_intersect_key( $rows[ $reviewed['path'] ], $decision ) == $decision && $rows[ $reviewed['path'] ]['id'] === $row['id'], 'a route with a row keeps its owner and its classification' );
    $check( $rows[ $reviewed['path'] ]['schema'] === [ 'source' => 'registered_args', 'request' => $reviewed['args'], 'response' => 'projection:record_collection.member' ], 'its arguments are those the plugin registers now' );
    $without_row = [ 'owner' => 'example_records', 'auth_class' => 'role_capability', 'data_class' => 'administrator', 'cache_policy' => 'no-store', 'classification_rule' => 'administrator-capability', 'required_capability' => 'route_permission', 'public_mutation' => false ];
    $check( array_intersect_key( $rows[ $new['path'] ], $without_row ) == $without_row, 'a route without a row is administrators\' data that the plugin\'s own check guards' );
    foreach ( [ 'permission_callback' => '__return_empty_string', 'callback' => 'Example_Records_Controller::everything', 'methods' => [ 'GET', 'HEAD' ] ] as $field => $value ) {
        [ , $changed ] = $build( $export( [ [ $field => $value ] + $reviewed ], [ 'example-records' ] ), [ $row ] );
        $check( $changed[ $reviewed['path'] ]['classification_rule'] === 'administrator-capability', "a route whose {$field} changed does not keep the classification" );
    }
    [ , $first ] = $build( $exported, null );
    $check( count( $first ) === 2 && array_unique( array_column( $first, 'owner' ) ) === [ 'example-records' ], 'the first rows of a new namespace come from the export alone, owned by its name' );
    unset( $exported['site_namespaces'] );
    [ , $by_rows ] = $build( $exported, [ $row ] );
    $check( $by_rows === $rows, 'an export without the record goes by the namespaces of the rows' );
    [ , $none ] = $build( $exported, null );
    $check( $none === [], 'without a record and without rows the site adds nothing' );
    [ $status, , $errors ] = $run( $root . '/ops/build-route-policy-inventory.php', $write_json( 'export.json', $exported ), $folder . '/built-rows.php', $write( 'no-rows.php', '<?php return "rows";' ) );
    $check( $status === 1 && str_contains( $errors, 'returns a list of rows' ), 'a rows file that returns no list is refused' );

    // 3. The coverage check holds the site's routes against the site's rows.
    $exported['site_namespaces'] = [ 'example-records' ];
    [ $status, $summary ] = $cover( $exported, $rows );
    $check( $status === 0 && $summary['checked_method_routes'] === $network_methods + 2, 'the builder\'s rows cover the site\'s routes' );
    [ $status, $summary ] = $cover( $exported, [ $rows[ $reviewed['path'] ] ] );
    $check( $status === 1 && array_column( $summary['missing_routes'], 'path' ) === [ $new['path'] ], 'a route of the site without a row is reported' );
    [ $status, $summary ] = $cover( $exported, [ $row, $rows[ $new['path'] ] ] );
    $check( $status === 1 && array_column( $summary['request_schema_drift'], 'path' ) === [ $reviewed['path'] ], 'arguments that changed since the review are reported' );
    [ $status, $summary ] = $cover( $exported, null );
    $check( $status === 1 && count( $summary['missing_routes'] ) === 2, 'without the site\'s rows both of its routes are reported' );
    $exported['site_namespaces'] = [];
    [ $status, , $errors ] = $cover( $exported, $rows );
    $check( $status === 2 && str_contains( $errors, 'unmanaged namespace: example-records/v1' ), 'rows in a namespace the site does not add to the policy fail the check' );
    unset( $exported['site_namespaces'] );
    [ $status, $summary ] = $cover( $exported, $rows );
    $check( $status === 0 && $summary['checked_method_routes'] === $network_methods + 2, 'an export without the record is checked by the rows' );
} finally {
    array_map( 'unlink', glob( $folder . '/*' ) ?: [] );
    rmdir( $folder );
}

fwrite( STDOUT, "Route policy tools for a site's own plugin: {$checks} checks passed.\n" );
