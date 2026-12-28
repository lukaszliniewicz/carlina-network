<?php
declare( strict_types = 1 );

/**
 * REST namespaces that a site adds to the route policy with the iarf_route_policy_namespaces filter.
 *
 * The routes of the site's own plugin are then managed as the Network's own are: refused unless a row lists them, refused
 * when the policy cannot be read, and closed to a member who still has to complete their profile. The fixture holds what
 * a release decided that named such a namespace in its code, so the filter must lead to the same decisions.
 *
 *   php tests/route_policy_site_namespaces_test.php
 */

require __DIR__ . '/fixtures/route_policy_managed_names_fixture.php';

$GLOBALS['refused_rows'] = [];
function iarf_security_audit_event( string $event, array $context = [] ): void {
    $GLOBALS['refused_rows'][] = $context['reason'] ?? $event;
}

$failures = [];
$checks = 0;
$check = static function ( bool $ok, string $label ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $ok ) {
        $failures[] = $label;
    }
};
/** Give the site's answer to the filter; null when no callback is registered. */
$site_answers = static function ( mixed $answer, bool $registered = true ): void {
    $GLOBALS['managed_names']['filters']['iarf_route_policy_namespaces'] = [];
    if ( $registered ) {
        add_filter( 'iarf_route_policy_namespaces', static fn() => $answer );
    }
};
$site_rows = static function ( array $rows ): void {
    $GLOBALS['managed_names']['filters']['iarf_route_policy_entries'] = [];
    add_filter( 'iarf_route_policy_entries', static fn( array $entries ): array => array_merge( $entries, $rows ) );
};

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
managed_names_load( $plugin );
$expected = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/route-policy-managed-names.json' ), true, 16, JSON_THROW_ON_ERROR );
$document = json_decode( (string) file_get_contents( $plugin . '/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
/** Each run reads the inventory anew, as a request does: the supplied rows are gathered once for each inventory. */
$inventory = static fn(): IARF_Route_Policy_Inventory => IARF_Route_Policy_Inventory::from_config_dir( $plugin . '/config' );

// 1. The loader's fallback and the profile gate decide as the release did.
$site_answers( [ 'example-records' ] );
foreach ( $expected['decisions'] as $request => [ $fallback, $gate ] ) {
    [ $method, $route ] = explode( ' ', $request, 2 );
    $check( managed_names_fallback( $route ) === $fallback, "without a readable policy the loader leaves {$request} {$fallback}" );
    $check( managed_names_gate( $method, $route ) === $gate, "the profile gate leaves {$request} {$gate}" );
}

// 2. Every route of the Network's own inventory: refused by the fallback, and held by the gate unless the fixture lists it as
// let through. A route the gate is to let through from now on is added to that list.
foreach ( $document['routes'] as $row ) {
    $check( managed_names_fallback( $row['path'] ) === 'refused', "without a readable policy the loader refuses {$row['path']}" );
    foreach ( $row['methods'] as $method ) {
        $request = $method . ' ' . $row['path'];
        $gate = in_array( $request, $expected['let_through_by_the_gate'], true ) ? 'open' : 'held';
        $check( managed_names_gate( $method, $row['path'] ) === $gate, "the profile gate leaves {$request} {$gate}" );
    }
}

// 3. Without an answer nobody manages the namespace, and the Network's own decisions stay as they are.
$site_answers( null, false );
foreach ( $expected['decisions'] as $request => [ $fallback, $gate ] ) {
    [ $method, $route ] = explode( ' ', $request, 2 );
    if ( stripos( $route, '/example-records/' ) === 0 ) {
        [ $fallback, $gate ] = [ 'open', 'open' ];
    }
    $check( managed_names_fallback( $route ) === $fallback && managed_names_gate( $method, $route ) === $gate, "without an answer {$request} is {$fallback} and {$gate}" );
}

// 4. The policy itself: a namespace the site adds is managed, a row in it answers, and a route without a row is refused.
$row_for = static function ( string $namespace, string $path ) use ( $document ): array {
    $template = null;
    foreach ( $document['routes'] as $candidate ) {
        if ( $candidate['path'] === '/iarf-cal/v1/categories' && $candidate['methods'] === [ 'GET' ] ) $template = $candidate;
    }
    $row = array_replace( $template, [ 'owner' => 'example_records', 'namespace' => $namespace, 'path' => $path, 'callback' => 'Example_Records::read' ] );
    $row['id'] = substr( hash( 'sha256', implode( '|', [ $namespace, 'GET', $path, $row['callback'] ] ) ), 0, 20 );
    return $row;
};
$items = $row_for( 'example-records/v1', '/example-records/v1/items' );
$combined = tempnam( sys_get_temp_dir(), 'iarf-site-namespaces-' );
file_put_contents( $combined, json_encode( [ 'routes' => [ ...$document['routes'], $items ] ] + $document ) );
$site_rows( [ $items ] );

$site_answers( [ 'example-records' ] );
$policy = $inventory();
$check( $policy->is_managed_route( '/example-records/v1/items' ), 'a route in the namespace the site adds is managed' );
$check( $policy->is_managed_route( '/Example-Records/v1/items' ), 'and in any letter case, as WordPress matches routes' );
$check( ( $policy->find( 'GET', '/example-records/v1/items' )['id'] ?? '' ) === $items['id'], 'the row the site supplies answers for its route' );
$check( $policy->find( 'GET', '/example-records/v1/other' ) === null, 'a route of the namespace that no row lists has no entry, so it is refused' );
$check( IARF_Route_Policy_Inventory::from_file( $combined )->validate() === [], 'a row in the namespace passes the checks of the inventory' );
$check( ! in_array( 'example-records', $policy->runtime_document()['managed_namespaces'], true ), 'the generated policy file keeps the Network\'s own list' );
$check( count( array_diff( $document['managed_namespaces'], $policy->managed_namespaces() ) ) === 0 && in_array( 'example-records', $policy->managed_namespaces(), true ), 'the managed namespaces are the Network\'s and the site\'s' );

$site_answers( null, false );
$GLOBALS['refused_rows'] = [];
$policy = $inventory();
$check( ! $policy->is_managed_route( '/example-records/v1/items' ), 'without an answer the route is not managed' );
$check( $policy->find( 'GET', '/example-records/v1/items' ) === null && $GLOBALS['refused_rows'] === [ 'fails_route_checks' ], 'and the row the site supplies for it is refused and logged' );
$check( IARF_Route_Policy_Inventory::from_file( $combined )->validate() !== [], 'and the checks of the inventory report it' );
unlink( $combined );

// 5. The forms a site may write: the route they cover, and one they do not cover.
foreach ( [
    'a name' => [ 'example-records', '/example-records/v2/items', '/example-record/v2/items' ],
    'a version' => [ 'example-records/v1', '/example-records/v1/items', '/example-records/v2/items' ],
    'slashes around it' => [ '/example-records/v1/', '/example-records/v1/items', '/example-records/v10/items' ],
    'three parts' => [ 'example/records/v1', '/example/records/v1/items', '/example/other/v1/items' ],
    'a version of another kind' => [ 'example-records/1.0', '/example-records/1.0/items', '/example-records/1x0/items' ],
    'a character of a pattern' => [ 'example.records', '/example.records/v1/items', '/example-records/v1/items' ],
    'capitals' => [ 'ExampleRecords', '/ExampleRecords/v1/items', '/Example/v1/items' ],
] as $form => [ $answer, $covered, $other ] ) {
    $site_answers( [ $answer ] );
    $policy = $inventory();
    foreach ( [ [ $covered, true, 'refused', 'held' ], [ $other, false, 'open', 'open' ] ] as [ $route, $managed, $fallback, $gate ] ) {
        $check( $policy->is_managed_route( $route ) === $managed, "with {$form}, {$route} is " . ( $managed ? 'managed' : 'not managed' ) );
        $check( managed_names_fallback( $route ) === $fallback, "with {$form}, the loader leaves {$route} {$fallback}" );
        $check( managed_names_gate( 'GET', $route ) === $gate, "with {$form}, the profile gate leaves {$route} {$gate}" );
    }
    $parts = explode( '/', trim( $covered, '/' ) );
    $row = $row_for( $parts[0] . '/' . $parts[1], $covered );
    $site_rows( [ $row ] );
    $check( ( $inventory()->find( 'GET', $covered )['id'] ?? '' ) === $row['id'], "with {$form}, a row answers for {$covered}" );
}

// 6. An answer that is not a list of names adds nothing, and no answer takes a namespace of the Network away.
foreach ( [ 'null' => null, 'an empty list' => [], 'empty names' => [ '', '/', ' ' ], 'no names' => [ null, 5, false, [ 'example-records' ], new stdClass() ], 'patterns' => [ '.*', '(', '[a-z]+' ] ] as $label => $answer ) {
    $site_answers( $answer );
    $policy = $inventory();
    $check( ! $policy->is_managed_route( '/example-records/v1/items' ) && managed_names_fallback( '/example-records/v1/items' ) === 'open' && managed_names_gate( 'GET', '/example-records/v1/items' ) === 'open', "{$label}: a namespace the site did not name stays unmanaged" );
    foreach ( $document['managed_namespaces'] as $namespace ) {
        $check( $policy->is_managed_route( "/{$namespace}/items" ), "{$label}: {$namespace} stays managed" );
    }
}
$received = null;
$GLOBALS['managed_names']['filters']['iarf_route_policy_namespaces'] = [];
add_filter( 'iarf_route_policy_namespaces', static function ( $namespaces ) use ( &$received ) {
    $received = $namespaces;
    return $namespaces;
} );
$inventory()->is_managed_route( '/iarf/v1/me' );
$check( $received === [], 'the filter starts from an empty list, so the Network\'s own namespaces are not up for change' );

// 7. A callback registered after the policy was read counts too: a plugin may load later than the Network.
$site_answers( null, false );
$policy = $inventory();
$policy->is_managed_route( '/example-records/v1/items' );
$site_answers( [ 'example-records' ] );
$check( $policy->is_managed_route( '/example-records/v1/items' ), 'an answer given after the policy was read is used' );

if ( $failures !== [] ) {
    fwrite( STDERR, 'FAIL: ' . implode( "\nFAIL: ", $failures ) . "\n" . count( $failures ) . " of {$checks} checks of the site's namespaces failed.\n" );
    exit( 1 );
}
fwrite( STDOUT, "Route policy namespaces of a site: {$checks} checks passed.\n" );
