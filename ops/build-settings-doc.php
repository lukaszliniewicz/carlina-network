<?php

/**
 * Write docs/SETTINGS.md from the code.
 *
 *   php ops/build-settings-doc.php
 */

$root = dirname( __DIR__ );
$plugin_dir = $root . '/wp-content/plugins/iarf-network';
require_once __DIR__ . '/settings-doc-render.php';

$target = $root . '/docs/SETTINGS.md';
if ( file_put_contents( $target, settings_doc_render( $plugin_dir ) ) === false ) {
    fwrite( STDERR, "The settings page could not be written to {$target}.\n" );
    exit( 1 );
}
fwrite( STDOUT, "Wrote {$target}\n" );
