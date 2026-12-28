<?php
/**
 * Export the registered IARF REST surface as deterministic JSON.
 *
 * Usage:
 *   wp eval-file ops/export-route-inventory.php
 *
 * The output contains callable names and argument schemas only. It deliberately
 * excludes option values, request data, credentials, and other runtime state.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    fwrite( STDERR, "Run this file with WP-CLI.\n" );
    exit( 1 );
}

/**
 * Return a stable, non-secret label for a REST callback.
 *
 * @param mixed $callback Registered callback value.
 */
function iarf_inventory_callable_name( $callback ) {
    if ( is_string( $callback ) ) {
        return $callback;
    }

    if ( $callback instanceof Closure ) {
        return 'Closure';
    }

    if ( is_array( $callback ) && count( $callback ) === 2 ) {
        $owner = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
        return $owner . '::' . (string) $callback[1];
    }

    if ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
        return get_class( $callback ) . '::__invoke';
    }

    return gettype( $callback );
}

require_once __DIR__ . '/route-inventory-schema.php';

$server = rest_get_server();

$export_all = getenv( 'IARF_ROUTE_EXPORT_ALL' ) === '1';
$ecosystem_path = '#^/(?:'
    . 'iarf(?:[-/]|$)'
    . '|community-tour/'
    . '|free-library/'
    . '|pandatask/'
    . '|postlib25/'
    . ')#i';
// The namespaces the site adds to the route policy. The filter itself is asked, because the Network that runs here may
// be older than this file. The export records the answer for the builder and the coverage check.
$site_namespaces = array_values( array_filter( (array) apply_filters( 'iarf_route_policy_namespaces', [] ), 'is_string' ) );
$is_site_path = static function ( string $path ) use ( $site_namespaces ): bool {
    foreach ( $site_namespaces as $namespace ) {
        if ( stripos( $path . '/', '/' . trim( $namespace, '/ ' ) . '/' ) === 0 ) {
            return true;
        }
    }
    return false;
};
$inventory = [];
foreach ( $server->get_routes() as $path => $handlers ) {
    if ( ! $export_all && ! preg_match( $ecosystem_path, (string) $path ) && ! $is_site_path( (string) $path ) ) {
        continue;
    }

    foreach ( (array) $handlers as $handler ) {
        if ( ! is_array( $handler ) || empty( $handler['methods'] ) ) {
            continue;
        }

        $methods = [];
        foreach ( (array) $handler['methods'] as $method => $enabled ) {
            if ( $enabled ) {
                $methods[] = strtoupper( (string) $method );
            }
        }
        sort( $methods, SORT_STRING );

        $args = [];
        foreach ( (array) ( $handler['args'] ?? [] ) as $name => $schema ) {
            $args[ (string) $name ] = iarf_inventory_compact_argument_schema( $schema );
        }
        ksort( $args, SORT_STRING );

        $segments = explode( '/', trim( (string) $path, '/' ) );
        $namespace = implode( '/', array_slice( $segments, 0, min( 2, count( $segments ) ) ) );

        $inventory[] = [
            'namespace'           => $namespace,
            'path'                => (string) $path,
            'methods'             => $methods,
            'callback'            => iarf_inventory_callable_name( $handler['callback'] ?? null ),
            'permission_callback' => iarf_inventory_callable_name( $handler['permission_callback'] ?? null ),
            'args'                => $args,
        ];
    }
}

usort(
    $inventory,
    static function ( array $left, array $right ) {
        return [
            $left['path'],
            implode( ',', $left['methods'] ),
            $left['callback'],
        ] <=> [
            $right['path'],
            implode( ',', $right['methods'] ),
            $right['callback'],
        ];
    }
);

echo wp_json_encode(
    [
        'schema_version'  => 1,
        'generated_at'    => gmdate( 'c' ),
        'site_namespaces' => $site_namespaces,
        'route_count'     => count( $inventory ),
        'routes'          => $inventory,
    ],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . PHP_EOL;
