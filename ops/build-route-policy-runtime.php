<?php

/**
 * Write config/route-policy-inventory.php from the JSON inventory, once its validators pass.
 *
 *   php ops/build-route-policy-runtime.php
 *
 * Run it after every change to config/route-policy-inventory.json and review the diff of the
 * generated file. tests/route_policy_runtime_inventory_test.php fails while the two differ.
 */

$root = dirname( __DIR__ );
$config = $root . '/wp-content/plugins/iarf-network/config';
// The plugin's classes exit unless WordPress has defined ABSPATH; this command is not WordPress.
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $root . '/wp-content/plugins/iarf-network/' );
}
require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-policy-action.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-route-policy-inventory.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-cache-classification-matrix.php';
require_once $root . '/ops/route-policy-runtime-render.php';

$inventory = IARF_Route_Policy_Inventory::from_file( $config . '/route-policy-inventory.json' );
$matrix = IARF_Cache_Classification_Matrix::from_file( $config . '/cache-classification-matrix.json' );
$errors = array_merge( $inventory->validate(), $matrix->validate_inventory( $inventory ) );
if ( $errors !== [] ) {
    fwrite( STDERR, "The generated route policy file was not written. The inventory fails:\n - " . implode( "\n - ", $errors ) . "\n" );
    exit( 1 );
}

$target = $config . '/route-policy-inventory.php';
if ( file_put_contents( $target, route_policy_runtime_render( $inventory ) ) === false ) {
    fwrite( STDERR, "The route policy runtime file could not be written to {$target}.\n" );
    exit( 1 );
}

fwrite( STDOUT, "Wrote {$target}\n" );
