<?php
/** Network registration for independently packaged appearance v1. */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function iarf_network_register_appearance_v1() {
    $directory = __DIR__ . '/appearance-v1/';
    $manifest = $directory . 'manifest.json';
    $script = $directory . 'bootstrap.js';
    $provider = $directory . 'provider.php';
    if ( ! is_file( $manifest ) || ! is_file( $script ) || ! is_file( $provider ) ) {
        return;
    }
    $manifest_json = file_get_contents( $manifest );
    $data = is_string( $manifest_json ) ? json_decode( $manifest_json, true ) : null;
    $hash = is_array( $data ) ? ( $data['files']['bootstrap.js'] ?? null ) : null;
    $actual_hash = hash_file( 'sha256', $script );
    if ( '1.0.0' !== ( $data['contract'] ?? null ) || ! is_string( $hash )
        || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) || ! is_string( $actual_hash ) || ! hash_equals( $hash, $actual_hash ) ) {
        return;
    }
    require_once $provider;
    iarf_appearance_v1_register( array(
        'id' => 'iarf-network', 'role' => 'product', 'contract' => '1.0.0',
        'assetUrl' => plugin_dir_url( dirname( __DIR__ ) . '/iarf-network.php' ) . 'inc/appearance-v1/bootstrap.js',
        'assetHash' => $hash, 'storagePolicy' => 'allowed',
    ) );
}
add_action( 'plugins_loaded', 'iarf_network_register_appearance_v1', 0 );
