<?php
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
class IARF_Activity_Service {}

$GLOBALS['group_topic_route_registrations'] = [];
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['group_topic_route_registrations'][] = compact( 'namespace', 'route', 'definition' );
}

function register_rest_field( ...$args ) {}

function group_topic_route_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "Group topic route test failed: {$message}\n" );
        exit( 1 );
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-activity-controller.php';
( new IARF_Activity_Controller( new IARF_Activity_Service() ) )->register_routes();

// Endpoints registered on the group topics path, keyed by HTTP method.
$endpoints = [];
foreach ( $GLOBALS['group_topic_route_registrations'] as $registration ) {
    if ( 'iarf/v1' !== $registration['namespace'] || '/groups/(?P<id>\d+)/topics' !== $registration['route'] ) continue;
    $definition = $registration['definition'];
    $endpoint_list = isset( $definition['methods'] ) ? [ $definition ] : $definition;
    foreach ( $endpoint_list as $endpoint ) {
        foreach ( (array) $endpoint['methods'] as $method ) {
            $endpoints[ $method ] = $endpoint;
        }
    }
}

// A POST here would publish a group post without the hidden-group rules that POST /iarf/v1/activity applies.
group_topic_route_assert(
    [ 'GET' ] === array_keys( $endpoints ),
    'The group topics path must expose only GET, found: ' . implode( ', ', array_keys( $endpoints ) ) . '.'
);
group_topic_route_assert(
    '__return_true' === $endpoints['GET']['permission_callback'] && 'get_group_topics' === $endpoints['GET']['callback'][1],
    'The GET group topics endpoint must keep its public read callback.'
);

echo "PASS group topics path exposes only its public GET endpoint\n";
