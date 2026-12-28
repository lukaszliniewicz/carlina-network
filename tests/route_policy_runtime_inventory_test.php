<?php

/**
 * Gate for the generated route policy file, config/route-policy-inventory.php.
 *
 * The committed file must be what the builder writes from the JSON, and the JSON must pass its
 * validators. The same requests must get the same answers through both ways of loading. A damaged,
 * missing, unreadable or non-array generated file must be refused as a damaged JSON is, and a missing
 * one must fall back to the JSON, validated as before.
 */

declare( strict_types=1 );

$root = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $plugin . '/' );
}
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-route-policy-inventory.php',
    'class-cache-classification-matrix.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-projection-registry.php',
    'class-rest-policy-enforcer.php',
    'class-socket-policy-adapter.php',
    'class-frontend-capability-projection.php',
] as $file ) {
    require_once $plugin . '/inc/security/' . $file;
}
require_once $root . '/ops/route-policy-runtime-render.php';

$failures = [];
$check = static function ( bool $ok, string $label ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $label;
    }
};
$refused = static function ( callable $load ): bool {
    try {
        $load();
        return false;
    } catch ( Throwable $error ) {
        return true;
    }
};

/** A concrete path for a route pattern: each named group takes the sample value 1. */
function route_runtime_concrete_path( string $path ): string {
    while ( ( $start = strpos( $path, '(?P<' ) ) !== false ) {
        $depth = 0;
        $end = false;
        for ( $i = $start; $i < strlen( $path ); $i++ ) {
            if ( $path[ $i ] === '(' ) {
                $depth++;
            } elseif ( $path[ $i ] === ')' && --$depth === 0 ) {
                $end = $i;
                break;
            }
        }
        if ( $end === false ) {
            break;
        }
        $path = substr( $path, 0, $start ) . '1' . substr( $path, $end + 1 );
    }
    return $path;
}

/** The requests every entry answers, plus a changed method, a capitalised namespace and unknown routes. @return array<int,array{0:string,1:string}> */
function route_runtime_requests( IARF_Route_Policy_Inventory $inventory ): array {
    $requests = [];
    foreach ( $inventory->entries() as $entry ) {
        $methods = array_values( (array) $entry['methods'] );
        $namespace = (string) $entry['namespace'];
        $path = route_runtime_concrete_path( (string) $entry['path'] );
        foreach ( $methods as $method ) {
            $requests[] = [ $method, $path ];
        }
        if ( in_array( 'GET', $methods, true ) ) {
            $requests[] = [ 'HEAD', $path ];
        }
        $changed = array_values( array_diff( [ 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ], $methods ) );
        if ( $changed !== [] ) {
            $requests[] = [ $changed[0], $path ];
        }
        $requests[] = [ $methods[0], '/' . strtoupper( $namespace ) . substr( $path, strlen( '/' . $namespace ) ) ];
    }
    $requests[] = [ 'GET', '/iarf/v1/__no_such_route__' ];
    $requests[] = [ 'TRACE', '/iarf/v1/me' ];
    $requests[] = [ 'GET', '/unmanaged/v1/me' ];
    return $requests;
}

function route_runtime_policy_version( IARF_REST_Policy_Enforcer $enforcer ): string {
    return (string) ( new ReflectionProperty( IARF_REST_Policy_Enforcer::class, 'inventory' ) )
        ->getValue( $enforcer )
        ->policy_version();
}

function route_runtime_remove_tree( string $dir ): void {
    if ( ! is_dir( $dir ) ) {
        return;
    }
    foreach ( scandir( $dir ) ?: [] as $item ) {
        if ( $item === '.' || $item === '..' ) {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir( $path ) ? route_runtime_remove_tree( $path ) : @unlink( $path );
    }
    @rmdir( $dir );
}

$json = IARF_Route_Policy_Inventory::from_file( $plugin . '/config/route-policy-inventory.json' );
$matrix = IARF_Cache_Classification_Matrix::from_file( $plugin . '/config/cache-classification-matrix.json' );
$generated_path = $plugin . '/config/route-policy-inventory.php';

// 1. The committed file is exactly what the builder writes from the committed JSON.
$check(
    is_file( $generated_path ) && file_get_contents( $generated_path ) === route_policy_runtime_render( $json ),
    'config/route-policy-inventory.php is out of date: run php ops/build-route-policy-runtime.php and commit the result'
);

// 2. The JSON passes its validators, and the cache matrix covers every route.
$errors = $json->validate();
$check( [] === $errors, 'the route inventory fails validation: ' . implode( '; ', array_slice( $errors, 0, 3 ) ) );
$check( [] === $matrix->validate_inventory( $json ), 'the cache classification matrix does not cover the route inventory' );

// 3. The same requests get the same answers from the JSON and from the generated file.
$runtime = IARF_Route_Policy_Inventory::from_runtime_document( require $generated_path );
$check( $runtime->policy_version() === $json->policy_version(), 'the generated file has another policy version' );
$check( $runtime->count() === $json->count() && $runtime->managed_namespaces() === $json->managed_namespaces(), 'the generated file has other routes or namespaces' );
$requests = route_runtime_requests( $json );
$mismatches = 0;
$answered = 0;
foreach ( $requests as [ $method, $route ] ) {
    $from_json = $json->find( $method, $route );
    if ( $from_json !== null ) {
        $answered++;
    }
    if ( $from_json !== $runtime->find( $method, $route ) || $json->is_managed_route( $route ) !== $runtime->is_managed_route( $route ) ) {
        $mismatches++;
    }
}
$check( 0 === $mismatches, "{$mismatches} of " . count( $requests ) . ' requests get a different answer from the generated file' );
$check( $answered > 1000, "only {$answered} requests reached a route; the table does not exercise the policy" );
$check( null === $runtime->find( 'GET', '/iarf/v1/__no_such_route__' ) && null === $runtime->find( 'TRACE', '/iarf/v1/me' ), 'an unknown route or method is answered by the generated file' );

// 4. Damaged, missing and unreadable files, on a copy of the config directory.
$tmp = sys_get_temp_dir() . '/iarf-route-runtime-' . bin2hex( random_bytes( 6 ) );
$config = $tmp . '/config';
$copy_config = static function () use ( $plugin, $config ): void {
    mkdir( $config, 0700, true );
    copy( $plugin . '/config/route-policy-inventory.json', $config . '/route-policy-inventory.json' );
    copy( $plugin . '/config/cache-classification-matrix.json', $config . '/cache-classification-matrix.json' );
};
$generated_source = (string) file_get_contents( $generated_path );

$copy_config();
$enforcer = IARF_REST_Policy_Enforcer::from_plugin_path( $tmp );
$check( route_runtime_policy_version( $enforcer ) === $json->policy_version(), 'a missing generated file did not fall back to the JSON' );

// The file that is present is the one served, so a change in it is what a request sees.
file_put_contents( $config . '/route-policy-inventory.php', str_replace( "'policy_version' => '" . $json->policy_version() . "'", "'policy_version' => '2099-01-01.1'", $generated_source ) );
$enforcer = IARF_REST_Policy_Enforcer::from_plugin_path( $tmp );
$check( route_runtime_policy_version( $enforcer ) === '2099-01-01.1', 'a present generated file was not the one served' );

file_put_contents( $config . '/route-policy-inventory.php', substr( $generated_source, 0, 1000 ) );
$check( $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $tmp ) ), 'a damaged generated file was not refused' );

file_put_contents( $config . '/route-policy-inventory.php', "<?php\nreturn 'not a document';\n" );
$check( $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $tmp ) ), 'a generated file that is not an array was not refused' );

file_put_contents( $config . '/route-policy-inventory.php', "<?php\nreturn [ 'schema_version' => 1, 'policy_version' => '1', 'managed_namespaces' => [], 'entries' => [] ];\n" );
$check( $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $tmp ) ), 'a generated file without its indexes was not refused' );

if ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== 0 ) {
    file_put_contents( $config . '/route-policy-inventory.php', $generated_source );
    chmod( $config . '/route-policy-inventory.php', 0000 );
    $check( $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $tmp ) ), 'an unreadable generated file was not refused' );
    chmod( $config . '/route-policy-inventory.php', 0644 );
}

// With no generated file, the JSON is read and validated as before: a bad route is refused.
unlink( $config . '/route-policy-inventory.php' );
file_put_contents( $config . '/route-policy-inventory.json', 'not json' );
$check( $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $tmp ) ), 'an invalid JSON was not refused without the generated file' );

$document = json_decode( (string) file_get_contents( $plugin . '/config/route-policy-inventory.json' ), true );
$document['routes'][0]['auth_class'] = 'not_a_class';
file_put_contents( $config . '/route-policy-inventory.json', json_encode( $document ) );
$check( $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $tmp ) ), 'a route that fails validation was served from the JSON' );

route_runtime_remove_tree( $tmp );

// 5. The real install loads the generated file and does not refuse it.
$check( ! $refused( static fn() => IARF_REST_Policy_Enforcer::from_plugin_path( $plugin ) ), 'the committed plugin install was refused' );

if ( $failures !== [] ) {
    fwrite( STDERR, "Route policy runtime inventory contract failed:\n - " . implode( "\n - ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Route policy runtime inventory contract passed: ' . count( $requests ) . " requests answered the same by both loadings.\n";
