<?php

/**
 * Write the route policy actor matrix beside the inventory.
 *
 *   php ops/build-route-policy-actor-matrix.php
 *
 * tests/route_policy_actor_matrix_test.php renders the same matrix and fails when the committed
 * file differs. Review the diff of tests/fixtures/route-policy-actor-matrix.txt before committing it.
 */

$root = dirname( __DIR__ );
require_once $root . '/tests/fixtures/route_policy_actor_matrix_fixture.php';

$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);
$target = $root . '/tests/fixtures/route-policy-actor-matrix.txt';

if ( file_put_contents( $target, route_policy_actor_matrix_render( $inventory ) ) === false ) {
    fwrite( STDERR, "The actor matrix could not be written to {$target}.\n" );
    exit( 1 );
}

fwrite( STDOUT, "Wrote {$target}\n" );
