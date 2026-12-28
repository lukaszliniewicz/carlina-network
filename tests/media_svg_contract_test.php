<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$uploads = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/activity-uploads.php' );
$svg_helper = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-network-media-svg-helper.php' );
$derivatives = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php' );
$delivery = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php' );
$email = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-email-media-service.php' );
$bridge = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php' );
$composer = file_get_contents( $root . '/wp-content/plugins/iarf-network/composer.json' );
if ( false === $uploads || false === $svg_helper || false === $derivatives || false === $delivery || false === $email || false === $bridge || false === $composer ) {
    fwrite( STDERR, "Cannot read SVG media sources.\n" );
    exit( 1 );
}

$sanitize_position = strpos( $uploads, 'IARF_Network_Media_SVG_Helper::sanitize_upload' );
$storage_position = false !== $sanitize_position ? strpos( $uploads, 'IARF_Protected_Media_Ingest_Service::ingest_file', $sanitize_position ) : false;
$checks = [
    'SVG sanitizer is pinned as a Composer dependency' => [ $composer, '/enshrined\\/svg-sanitize/' ],
    'Network upload allow-list accepts SVG' => [ $uploads, "/'svg'\s*=>\s*'image\\/svg\+xml'/" ],
    'core WordPress upload MIME filtering removes SVG bypasses' => [ $uploads, '~unset\( \$mimes\[ \$extension_pattern \] \)~' ],
    'sanitized SVG bypasses generic public upload storage' => [ $uploads, "/IARF_Protected_Media_Ingest_Service::ingest_file/" ],
    'read-only REST media queries can discover sanitized SVGs' => [ $uploads, "/function iarf_is_svg_media_library_read_request[\s\S]*REQUEST_METHOD[\s\S]*\/wp\/v2\/media/" ],
    'generic and write upload paths still remove SVG' => [ $uploads, "/if \( ! iarf_is_svg_media_library_read_request\(\) \) \{\s*unset\(/" ],
    'SVG is sanitized before protected upload storage' => [ (string) ( $sanitize_position !== false && $storage_position !== false && $sanitize_position < $storage_position ), '/^1$/' ],
    'client inline metadata cannot claim another author media' => [ $uploads, '/function iarf_activity_can_reference_inline_attachment/' ],
    'sanitizer rejects document types and entities' => [ $svg_helper, '/svg_unsafe_xml/' ],
    'sanitizer rejects scripts and event handlers' => [ $svg_helper, '/svg_active_content/' ],
    'sanitizer rejects foreignObject HTML' => [ $svg_helper, '/svg_foreign_object/' ],
    'sanitizer bounds document complexity' => [ $svg_helper, '/svg_too_complex/' ],
    'sanitizer strips remote references' => [ $svg_helper, '/removeRemoteReferences\( true \)/' ],
    'sanitizer expands static CSS custom properties' => [ $svg_helper, '/resolve_static_custom_properties[\s\S]*svg_unresolved_custom_property/' ],
    'derivative service builds SVG profiles' => [ $derivatives, '/IARF_Network_Media_SVG_Helper::build_profile/' ],
    'derivative schema invalidates incomplete SVG raster profiles' => [ $derivatives, '/PROFILE_SCHEMA_VERSION = 5/' ],
    'SVG raster derivatives reject near-uniform output' => [ $svg_helper, '/validate_rasterized_png[\s\S]*svg_raster_near_uniform/' ],
    'SVG text rasterization uses explicit fallback fonts and rejects missing families' => [ $svg_helper, '/svg_raster_font_failed[\s\S]*DejaVu Sans[\s\S]*resvg_font_arguments/' ],
    'REST SVG preview sizes use the canonical vector URL' => [ $derivatives, '/if \( \$is_svg \|\| self::is_protected_app_media_url/' ],
    'activity SVG cards use the canonical vector URL' => [ $derivatives, '/if \( \$is_svg \) \{\s*\$large = \$file_url;\s*\$card = \$file_url;\s*\$thumb = \$file_url;/' ],
    'resvg rasterization can be configured' => [ $svg_helper, '/IARF_RESVG_PATH/' ],
    'media status reports sanitizer plus resvg version, compatibility, and fonts' => [ $bridge, "/'sanitizer_available'[\s\S]*'resvg_available'[\s\S]*'resvg_compatible'[\s\S]*'resvg_version'[\s\S]*'resvg_font_families'/" ],
    'resvg rejects binaries below the minimum version' => [ $svg_helper, '/MIN_RESVG_VERSION[\s\S]*version_compare/' ],
    'SVG delivery is protected by a restrictive CSP' => [ $delivery, "/Content-Security-Policy: default-src 'none'/" ],
    'SVG delivery opts out of cross-origin embedding' => [ $delivery, '/Cross-Origin-Resource-Policy: same-origin/' ],
    'SVG delivery denies legacy frame embedding' => [ $delivery, '/X-Frame-Options: DENY/' ],
    'canonical files have explicit download URLs' => [ $delivery, '/public static function download_url_for/' ],
    'email does not embed vector fallback SVG' => [ $email, '/Interactive diagram available in the app/' ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "SVG media contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'SVG media contract passed (' . count( $checks ) . " checks).\n";
