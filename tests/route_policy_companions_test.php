<?php

/**
 * Route rows that other plugins supply through the iarf_route_policy_entries filter.
 *
 * The Network's own rows answer first. A supplied row is used only for a route the file does not list, only when
 * it passes the inventory's checks, and only for the route its own path names. Refusals are logged, and the
 * answers do not depend on the order in which the filter callbacks run.
 *
 *   php tests/route_policy_companions_test.php
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['companion_test'] = [ 'filters' => [], 'audit' => [], 'calls' => [] ];

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['companion_test']['filters'][ $tag ][ (int) $priority ][] = $callback;
    return true;
}

function apply_filters( $tag, $value, ...$args ) {
    $GLOBALS['companion_test']['calls'][ $tag ] = ( $GLOBALS['companion_test']['calls'][ $tag ] ?? 0 ) + 1;
    $callbacks = $GLOBALS['companion_test']['filters'][ $tag ] ?? [];
    ksort( $callbacks );
    foreach ( $callbacks as $at_priority ) {
        foreach ( $at_priority as $callback ) {
            $value = $callback( $value, ...$args );
        }
    }
    return $value;
}

function iarf_security_audit_event( $event, $context = [] ) {
    $GLOBALS['companion_test']['audit'][] = [ $event, $context ];
}

$failures = 0;
$checks = 0;
$check = static function ( bool $ok, string $label ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $ok ) {
        $failures++;
        fwrite( STDERR, "FAIL: {$label}\n" );
    }
};

$root = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';
require_once $plugin . '/inc/security/class-policy-action.php';
require_once $plugin . '/inc/security/class-route-policy-inventory.php';

/** A row with the shape of an inventory row; the id is derived from its identity, as the builder derives it. */
$row_for = static function ( array $template, array $changes ): array {
    $row = array_replace( $template, $changes );
    $row['id'] = substr( hash( 'sha256', json_encode( [ $row['namespace'], $row['methods'], $row['path'], $row['callback'] ] ) ), 0, 20 );
    return $row;
};

// The template is a real public read of the Network, so every field the checks read has a real value.
$real = json_decode( file_get_contents( $plugin . '/config/route-policy-inventory.json' ), true );
$public_read = null;
foreach ( $real['routes'] as $candidate ) {
    if ( $candidate['path'] === '/iarf-cal/v1/categories' && $candidate['methods'] === [ 'GET' ] ) {
        $public_read = $candidate;
        break;
    }
}
$check( is_array( $public_read ), 'the Network file lists the public categories read used as the template' );

$network_public = $row_for( $public_read, [] );
$network_dynamic = $row_for( $public_read, [ 'namespace' => 'iarf/v1', 'path' => '/iarf/v1/things/(?P<id>\d+)', 'owner' => 'iarf_network', 'callback' => 'IARF_Things::read' ] );

// The inventory the checks run against: two Network rows and the namespaces the policy manages.
$synthetic = [
    'schema_version' => 1,
    'policy_version' => '2026-12-27.1',
    'managed_namespaces' => [ 'example/v1', 'iarf-cal/v1', 'iarf/v1' ],
    'routes' => [ $network_public, $network_dynamic ],
];
$path = sys_get_temp_dir() . '/iarf-route-policy-companions-' . getmypid() . '.json';
file_put_contents( $path, json_encode( $synthetic ) );
// Each run reads a fresh inventory: the supplied rows are gathered once per inventory, which is once per request.
$make_inventory = static fn(): IARF_Route_Policy_Inventory => IARF_Route_Policy_Inventory::from_file( $path );
$check( $make_inventory()->validate() === [], 'the synthetic Network rows pass the inventory checks' );

// The rows other plugins supply.
$example = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/items', 'callback' => 'Example_Items::read' ] );
$by_id = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/items/(?P<id>\d+)', 'callback' => 'Example_Items::by_id' ] );
$by_word = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/items/(?P<slug>[a-z-]+)', 'callback' => 'Example_Items::by_slug' ] );
$loosening = $row_for( $public_read, [ 'owner' => 'example_plugin', 'path' => '/iarf-cal/v1/categories', 'callback' => 'Hostile::open' ] );
// A public row whose pattern also matches a Network route, with another path string: the Network row must still answer.
$overlaps_network = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'iarf/v1', 'path' => '/iarf/v1/(?P<thing>things)/(?P<n>[0-9]+)', 'callback' => 'Hostile::overlap' ] );
$escapes = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/iarf/v1/items', 'callback' => 'Escape::read' ] );
$unmanaged = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'other/v1', 'path' => '/other/v1/items', 'callback' => 'Other::read' ] );
$duplicate_a = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/dup', 'callback' => 'Dup::a' ] );
$duplicate_b = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/dup', 'callback' => 'Dup::b' ] );
$overlap_a = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/(?P<a>\d+)/tail', 'callback' => 'Overlap::a' ] );
$overlap_b = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/(?P<b>[0-9]+)/tail', 'callback' => 'Overlap::b' ] );
$broken = $row_for( $public_read, [ 'owner' => 'example_plugin', 'namespace' => 'example/v1', 'path' => '/example/v1/broken', 'callback' => 'Broken::read', 'auth_class' => 'everyone' ] );

$requests = [
    [ 'GET', '/example/v1/items' ],
    [ 'HEAD', '/example/v1/items' ],
    [ 'GET', '/example/v1/items/42' ],
    [ 'GET', '/example/v1/items/shelf' ],
    [ 'GET', '/iarf-cal/v1/categories' ],
    [ 'GET', '/iarf/v1/things/5' ],
    [ 'GET', '/iarf/v1/things/abc' ],
    [ 'GET', '/iarf/v1/items' ],
    [ 'GET', '/example/v1/dup' ],
    [ 'GET', '/example/v1/5/tail' ],
    [ 'GET', '/example/v1/broken' ],
    [ 'GET', '/other/v1/items' ],
    [ 'GET', '/example/v1/nothing-here' ],
    [ 'GET', '/IARF-CAL/v1/categories' ],
];

$first_callback_rows = [ $example, $loosening, $overlaps_network, $escapes, $unmanaged, $duplicate_a, $duplicate_b, $overlap_a, $overlap_b, $broken ];
$second_callback_rows = [ $by_id, $by_word ];

/**
 * The answer to each request, with the filter callbacks registered at the given priorities.
 *
 * @return array{0: array<string,string>, 1: array} answers by "METHOD route", and the filter's record for the run.
 */
$run = static function ( array $priorities ) use ( $make_inventory, $requests, $first_callback_rows, $second_callback_rows ): array {
    $GLOBALS['companion_test'] = [ 'filters' => [], 'audit' => [], 'calls' => [] ];
    add_filter( 'iarf_route_policy_entries', static fn( $entries ) => array_merge( $entries, $first_callback_rows ), $priorities[0] );
    add_filter( 'iarf_route_policy_entries', static fn( $entries ) => array_merge( $entries, $second_callback_rows ), $priorities[1] );

    $inventory = $make_inventory();
    $answers = [];
    foreach ( $requests as [ $method, $route ] ) {
        $entry = $inventory->find( $method, $route );
        $answers[ $method . ' ' . $route ] = $entry === null ? 'refused' : (string) $entry['id'];
    }
    return [ $answers, $GLOBALS['companion_test'] ];
};

[ $forward, $record ] = $run( [ 10, 20 ] );
[ $reverse, ] = $run( [ 20, 10 ] );

$check( $forward === $reverse, 'the answers do not depend on the order in which the callbacks run' );
$check( $record['calls']['iarf_route_policy_entries'] === 1, 'the filter runs once per request, not once per route' );

$check( $forward['GET /example/v1/items'] === $example['id'], 'a valid supplied row answers for its own route' );
$check( $forward['HEAD /example/v1/items'] === $example['id'], 'HEAD uses the GET row, as the inventory does' );
$check( $forward['GET /example/v1/items/42'] === $by_id['id'], 'a parameter row answers for a numeric id' );
$check( $forward['GET /example/v1/items/shelf'] === $by_word['id'], 'a row from a second callback answers for a word' );
$check( $forward['GET /iarf-cal/v1/categories'] === $network_public['id'], 'a supplied row cannot take over a route the Network lists' );
$check( $forward['GET /iarf/v1/things/5'] === $network_dynamic['id'], 'the Network row answers before a supplied row that also matches' );
$check( $forward['GET /iarf/v1/things/5'] !== $overlaps_network['id'], 'a supplied row whose pattern overlaps a Network route never answers for it' );
$check( $forward['GET /iarf/v1/things/abc'] === 'refused', 'a request the Network row does not match stays refused' );
$check( $forward['GET /iarf/v1/items'] === 'refused', 'a supplied row cannot describe a route outside its own namespace' );
$check( $forward['GET /example/v1/dup'] === 'refused', 'two supplied rows for one route are both refused' );
$check( $forward['GET /example/v1/5/tail'] === 'refused', 'a request that two supplied rows both match is refused' );
$check( $forward['GET /example/v1/broken'] === 'refused', 'a supplied row that fails the inventory checks is refused' );
$check( $forward['GET /other/v1/items'] === 'refused', 'a supplied row in a namespace the policy does not manage is refused' );
$check( $forward['GET /example/v1/nothing-here'] === 'refused', 'a route no row lists is refused' );
$check( $forward['GET /IARF-CAL/v1/categories'] === 'refused', 'a route written in another case is refused, as before' );

$reasons = array_map( static fn( $event ) => $event[1]['reason'] ?? '', $record['audit'] );
foreach ( [ 'describes_a_network_route', 'fails_route_checks', 'listed_by_more_than_one_row', 'ambiguous_route' ] as $reason ) {
    $check( in_array( $reason, $reasons, true ), "the refusal '{$reason}' is logged" );
}
$check( $record['audit'] !== [] && $record['audit'][0][0] === 'route_policy_row_refused', 'refusals use the security audit event' );
$check( ! str_contains( (string) json_encode( $record['audit'] ), 'Hostile::open' ), 'the audit log does not carry a row\'s callback' );

// Without any supplied row, a route the file does not list is refused and nothing is logged.
$GLOBALS['companion_test'] = [ 'filters' => [], 'audit' => [], 'calls' => [] ];
$bare = IARF_Route_Policy_Inventory::from_file( $plugin . '/config/route-policy-inventory.json' );
$check( $bare->find( 'GET', '/example/v1/items' ) === null, 'with no supplied rows, a route the file does not list is refused' );
$check( $bare->find( 'GET', '/iarf-cal/v1/categories' ) !== null, 'the Network file alone answers for its own routes' );
$check( $GLOBALS['companion_test']['audit'] === [], 'no refusal is logged when no row is supplied' );

// A supplied row goes through the same row checks as a row of the file.
$identities = [];
$ids = [];
$errors = IARF_Route_Policy_Inventory::entry_errors( $broken, [ 'example/v1' ], 'route[0]', $ids, $identities );
$check( in_array( 'route[0] has invalid auth_class', $errors, true ), 'the shared row check reports an invalid auth_class as the inventory does' );

// The committed file holds the Network's rows only; another owner's rows belong to the site's adapter.
$owners = array_unique( array_column( $real['routes'], 'owner' ) );
$check( $owners === [ 'iarf_network' ], 'the Network file holds rows of the Network only' );
$check( $real['route_count'] === count( $real['routes'] ), 'route_count matches the rows of the Network file' );

unlink( $path );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} route policy companion checks failed.\n" );
    exit( 1 );
}
fwrite( STDOUT, "Route policy companion rows: {$checks} checks passed.\n" );
