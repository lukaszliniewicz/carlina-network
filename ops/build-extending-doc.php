<?php

/**
 * Write docs/EXTENDING.md from the code.
 *
 *   php ops/build-extending-doc.php
 */

$root = dirname( __DIR__ );
$plugin_dir = $root . '/wp-content/plugins/iarf-network';
require_once __DIR__ . '/extending-doc-render.php';

$target = $root . '/docs/EXTENDING.md';
if ( file_put_contents( $target, extending_doc_render( $plugin_dir, $plugin_dir . '/iarf-network.php' ) ) === false ) {
    fwrite( STDERR, "The extension page could not be written to {$target}.\n" );
    exit( 1 );
}
fwrite( STDOUT, "Wrote {$target}\n" );
