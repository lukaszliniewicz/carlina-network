<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'MB_IN_BYTES', 1048576 );

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function attachment_url_to_postid( $url ) { return 0; }
function get_post_type( $attachment_id ) { return in_array( (int) $attachment_id, [ 28664, 28665, 28666 ], true ) ? 'attachment' : ''; }
function get_post_meta( $attachment_id, $key, $single = false ) {
    unset( $single );
    if ( in_array( (int) $attachment_id, [ 28664, 28665, 28666 ], true ) && $key === '_iarf_app_media' ) return '1';
    if ( (int) $attachment_id === 28666 && $key === '_wp_attachment_image_alt' ) return 'Decision flow diagram';
    return '';
}
function get_post( $attachment_id ) {
    return get_post_type( $attachment_id ) === 'attachment'
        ? (object) [ 'post_type' => 'attachment', 'post_title' => (int) $attachment_id === 28666 ? 'Decision flow' : 'Image', 'post_excerpt' => '' ]
        : null;
}
function wp_get_attachment_url( $attachment_id ) { return 'https://example.test/uploads/' . (int) $attachment_id . ( (int) $attachment_id === 28666 ? '.svg' : '.png' ); }
function get_attached_file( $attachment_id ) { return '/tmp/' . (int) $attachment_id . ( (int) $attachment_id === 28666 ? '.svg' : '.png' ); }
function get_post_mime_type( $attachment_id ) { return (int) $attachment_id === 28666 ? 'image/svg+xml' : ( get_post_type( $attachment_id ) === 'attachment' ? 'image/png' : '' ); }
function wp_basename( $path ) { return basename( $path ); }
function wp_attachment_is_image( $attachment_id ) { return get_post_type( $attachment_id ) === 'attachment' && (int) $attachment_id !== 28666; }
function wp_get_attachment_image_src( $attachment_id, $size ) {
    unset( $size );
    return [ 'https://example.test/uploads/' . (int) $attachment_id . '-medium.png' ];
}
function esc_url_raw( $url ) { return (string) $url; }
function esc_url( $url ) { return (string) $url; }
function sanitize_text_field( $value ) { return (string) $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }

class IARF_Media_Registry {
    public static function get_object_by_uuid( $uuid ) {
        return $uuid === 'c980256c-99c7-447a-87a8-9562457deb5b'
            ? [ 'legacy_attachment_id' => 28665 ]
            : null;
    }
}

class IARF_Media_Derivative_Service {
    public static function register_hooks() {}

    public static function get_file_url( $attachment_id ) {
        return 'https://example.test/fresh/' . (int) $attachment_id . '/original';
    }

    public static function get_activity_attachment_fields( $attachment_id, $url, $thumbnail ) {
        unset( $url, $thumbnail );
        $is_diagram = (int) $attachment_id === 28666;
        return [
            'url' => 'https://example.test/fresh/' . (int) $attachment_id . ( $is_diagram ? '/large.svg' : '/large.webp' ),
            'original_url' => 'https://example.test/fresh/' . (int) $attachment_id . '/original',
            'card_url' => 'https://example.test/fresh/' . (int) $attachment_id . ( $is_diagram ? '/card.svg' : '/card.webp' ),
            'thumbnail' => 'https://example.test/fresh/' . (int) $attachment_id . ( $is_diagram ? '/medium.svg' : '/medium.webp' ),
            'viewer_url' => 'https://example.test/fresh/' . (int) $attachment_id . '/original',
            'download_url' => 'https://example.test/fresh/' . (int) $attachment_id . '/original?download=1',
            'media_kind' => $is_diagram ? 'diagram' : 'photo',
            'width' => $is_diagram ? 1600 : 0,
            'height' => $is_diagram ? 900 : 0,
            'aspect_ratio' => $is_diagram ? 16 / 9 : null,
            'derivative_status' => 'ready',
            'derivative_profiles' => [ 'large', 'medium' ],
        ];
    }
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/activity-uploads.php';

$legacy_url = 'https://example.test/wp-json/iarf/v1/media/28664/file?v=1&amp;viewer=1019&amp;expires=2&amp;signature=test';
if ( 28664 !== iarf_resolve_activity_attachment_id( $legacy_url ) ) {
    fwrite( STDERR, "Legacy signed activity media route did not resolve its attachment ID.\n" );
    exit( 1 );
}

$html = '<p>Post</p><img src="' . $legacy_url . '" alt="">';
if ( [ 28664 ] !== iarf_activity_inline_attachment_ids( $html ) ) {
    fwrite( STDERR, "Legacy signed activity media route was not discovered in inline HTML.\n" );
    exit( 1 );
}

$asset_url = 'https://example.test/wp-json/iarf/v1/assets/c980256c-99c7-447a-87a8-9562457deb5b/original?policy=2&amp;expires=2&amp;signature=test';
if ( 28665 !== iarf_resolve_activity_attachment_id( $asset_url ) ) {
    fwrite( STDERR, "Opaque activity asset route did not resolve its legacy attachment ID.\n" );
    exit( 1 );
}

$asset_html = '<p>Post</p><img src="' . $asset_url . '" alt="">';
if ( [ 28665 ] !== iarf_activity_inline_attachment_ids( $asset_html ) ) {
    fwrite( STDERR, "Opaque activity asset route was not discovered in inline HTML.\n" );
    exit( 1 );
}

$authorized_html = iarf_authorize_activity_inline_media_html( $asset_html );
if ( strpos( $authorized_html, 'https://example.test/fresh/28665/large.webp' ) === false
    || strpos( $authorized_html, '/iarf/v1/assets/' ) !== false
) {
    fwrite( STDERR, "Opaque activity asset route was not refreshed to a current derivative URL.\n" );
    exit( 1 );
}

$diagram_html = '<p>Diagram</p><img src="https://expired.example.test/diagram.svg" data-iarf-attachment-id="28666" data-iarf-media-kind="diagram" alt="Decision flow diagram">';
if ( [ 28666 ] !== iarf_activity_inline_attachment_ids( $diagram_html ) ) {
    fwrite( STDERR, "Stable inline SVG attachment metadata was not discovered.\n" );
    exit( 1 );
}
$diagram = iarf_prepare_activity_attachment( 28666 );
if ( ( $diagram['media_kind'] ?? '' ) !== 'diagram'
    || ( $diagram['type'] ?? '' ) !== 'image/svg+xml'
    || ( $diagram['viewer_url'] ?? '' ) !== 'https://example.test/fresh/28666/original'
    || ( $diagram['download_url'] ?? '' ) !== 'https://example.test/fresh/28666/original?download=1'
    || (int) ( $diagram['width'] ?? 0 ) !== 1600
) {
    fwrite( STDERR, "SVG activity attachment fields were not preserved.\n" );
    exit( 1 );
}

echo "Activity inline media test passed.\n";
