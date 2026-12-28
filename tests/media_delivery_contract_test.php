<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$delivery = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php' );
$legacy_delivery = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );
if ( false === $delivery || false === $legacy_delivery || false === $loader ) {
    fwrite( STDERR, "Cannot read media delivery sources.\n" );
    exit( 1 );
}

$checks = [
    'loader registers portable media delivery' => [ $loader, '/IARF_Media_Delivery_Service::register_hooks/' ],
    'delivery uses opaque asset URLs' => [ $delivery, "~/assets/\(\?P<uuid>~" ],
    'delivery accepts get and head' => [ $delivery, "/'methods'\s*=>\s*\[\s*'GET',\s*'HEAD'\s*\]/" ],
    'private delivery resolves signed viewers' => [ $delivery, '/IARF_Media_URL_Signer::resolve_viewer_id/' ],
    'delivery evaluates all media references' => [ $delivery, '/IARF_Media_Registry::get_references/' ],
    'delivery enforces the central access policy' => [ $delivery, '/IARF_Media_Access_Policy::can_view_object/' ],
    'delivery uses storage drivers rather than server acceleration' => [ $delivery, '/IARF_Media_Storage_Manager::driver/' ],
    'delivery supports range responses' => [ $delivery, '/status_header\( \$partial \? 206 : 200 \)/' ],
    'delivery reads conditional headers from the REST request' => [ $delivery, "/get_header\( 'if-none-match' \)/" ],
    'delivery accepts etag lists' => [ $delivery, "/explode\(\s*'[,]'/" ],
    'delivery accepts weak etags' => [ $delivery, "~preg_replace\(\s*'/\^W\\\\//i'~" ],
    'delivery exposes etags' => [ $delivery, "/header\( 'ETag: '/" ],
    'policy-bound public media has short caching' => [ $delivery, '/public, max-age=60, must-revalidate/' ],
    'private non-image downloads are not cached' => [ $delivery, '/private, no-store/' ],
    'delivery never references nginx acceleration' => [ $delivery, '/^(?![\s\S]*X-Accel-Redirect)/' ],
    'legacy delivery accepts get and head' => [ $legacy_delivery, "/'methods'\s*=>\s*\[\s*'GET',\s*'HEAD'\s*\]/" ],
    'legacy delivery reuses portable range parsing' => [ $legacy_delivery, '/IARF_Media_Delivery_Service::parse_range_header/' ],
    'legacy delivery streams bounded chunks' => [ $legacy_delivery, '/stream_file_range/' ],
    'legacy delivery never requires nginx acceleration' => [ $legacy_delivery, '/^(?![\s\S]*X-Accel-Redirect)/' ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "Media delivery contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Media delivery contract passed (' . count( $checks ) . " checks).\n";
