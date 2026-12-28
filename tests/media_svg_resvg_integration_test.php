<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

class WP_Error {
    private string $code;
    private string $message;

    public function __construct( $code = '', $message = '' ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function apply_filters( $hook, $value ) { unset( $hook ); return $value; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . DIRECTORY_SEPARATOR; }

$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin_root . '/vendor/autoload.php';
require $plugin_root . '/inc/services/class-network-media-svg-helper.php';

$configured_renderer = getenv( 'IARF_RESVG_PATH' );
if ( ! $configured_renderer ) {
    echo "Media SVG resvg integration test skipped (IARF_RESVG_PATH is not set).\n";
    exit( 0 );
}

function fail_resvg_integration( string $message, string $temp_dir = '' ): void {
    if ( $temp_dir && is_dir( $temp_dir ) ) {
        foreach ( glob( $temp_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $path ) @unlink( $path );
        @rmdir( $temp_dir );
    }
    fwrite( STDERR, "Media SVG resvg integration test failed: {$message}\n" );
    exit( 1 );
}

$status = IARF_Network_Media_SVG_Helper::resvg_status();
if ( empty( $status['compatible'] ) || (string) $status['path'] !== (string) $configured_renderer ) {
    fail_resvg_integration( 'the configured renderer is not recognized as compatible' );
}

$diagram = <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 500">
  <style>
    svg { --paper: #faf8f2; --ink: #1f1d18; --accent: #246fbd; --surface: #ffffff; }
    .node { fill: var(--surface); stroke: var(--accent); stroke-width: 3; }
    .label { fill: var(--ink); font-family: sans-serif; font-size: 32px; }
  </style>
  <rect width="800" height="500" fill="var(--paper)"/>
  <rect class="node" x="60" y="80" width="280" height="140" rx="12"/>
  <rect class="node" x="460" y="280" width="280" height="140" rx="12"/>
  <path d="M340 150 C420 150 380 350 460 350" fill="none" stroke="var(--accent)" stroke-width="5"/>
  <text class="label" x="100" y="160">Input</text>
  <text class="label" x="500" y="360">Output</text>
</svg>
SVG;
$fixture_path = getenv( 'IARF_SVG_FIXTURE_PATH' );
if ( $fixture_path ) {
    $fixture_svg = @file_get_contents( $fixture_path );
    if ( ! is_string( $fixture_svg ) || '' === trim( $fixture_svg ) ) {
        fail_resvg_integration( 'the requested SVG fixture could not be read' );
    }
    $diagram = $fixture_svg;
}

$sanitized = IARF_Network_Media_SVG_Helper::sanitize_string( $diagram );
if ( is_wp_error( $sanitized ) || stripos( (string) ( $sanitized['svg'] ?? '' ), 'var(' ) !== false ) {
    fail_resvg_integration( 'the CSS-variable fixture was not normalized' );
}

$temp_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iarf-resvg-integration-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $temp_dir, 0700 ) && ! is_dir( $temp_dir ) ) {
    fail_resvg_integration( 'the temporary directory could not be created' );
}
$svg_path = $temp_dir . DIRECTORY_SEPARATOR . 'diagram.svg';
$png_path = $temp_dir . DIRECTORY_SEPARATOR . 'diagram.png';
file_put_contents( $svg_path, $sanitized['svg'] );

$output = [];
$code = 1;
$command = escapeshellarg( (string) $status['path'] )
    . ' --width 600 --background ' . escapeshellarg( '#ffffff' )
    . IARF_Network_Media_SVG_Helper::resvg_font_arguments()
    . ' ' . escapeshellarg( $svg_path )
    . ' ' . escapeshellarg( $png_path ) . ' 2>&1';
exec( $command, $output, $code );
if ( 0 !== $code || ! is_file( $png_path ) ) {
    fail_resvg_integration( 'resvg did not produce a PNG: ' . implode( ' ', $output ), $temp_dir );
}
if ( preg_match( '/Failed to parse (?:fill|stroke|paint) value/i', implode( "\n", $output ) ) ) {
    fail_resvg_integration( 'resvg reported an unresolved paint value', $temp_dir );
}
if ( preg_match( '/No match for .*font-family/i', implode( "\n", $output ) ) ) {
    fail_resvg_integration( 'resvg could not resolve the configured font families', $temp_dir );
}
$quality = IARF_Network_Media_SVG_Helper::validate_rasterized_png( $png_path, $sanitized['svg'] );
if ( is_wp_error( $quality ) ) {
    fail_resvg_integration( $quality->get_error_message(), $temp_dir );
}

// The pixel budget is a fit inside the box: a 16:9 image keeps its shape, and a 1:1000 strip is bounded by the height limit.
foreach ( [ [ '0 0 1600 900', 1600, 900 ], [ '0 0 1 1000', 8, 7500 ] ] as [ $fit_view_box, $fit_width, $fit_height ] ) {
    $fit_svg = $temp_dir . DIRECTORY_SEPARATOR . 'fit.svg';
    $fit_png = $temp_dir . DIRECTORY_SEPARATOR . 'fit.png';
    file_put_contents( $fit_svg, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . $fit_view_box . '"><rect width="1" height="1"/></svg>' );
    $fit_output = [];
    $fit_code = 1;
    @exec( escapeshellarg( $configured_renderer ) . ' --width 1600 --height 7500 ' . escapeshellarg( $fit_svg ) . ' ' . escapeshellarg( $fit_png ) . ' 2>&1', $fit_output, $fit_code );
    if ( 0 !== $fit_code || ! is_file( $fit_png ) ) {
        fail_resvg_integration( "resvg could not render the {$fit_view_box} fixture within the pixel budget", $temp_dir );
    }
    $fit_size = unpack( 'Nwidth/Nheight', (string) file_get_contents( $fit_png, false, null, 16, 8 ) );
    if ( (int) $fit_size['width'] !== $fit_width || (int) $fit_size['height'] !== $fit_height ) {
        fail_resvg_integration( "resvg fitted {$fit_view_box} to {$fit_size['width']}x{$fit_size['height']}, expected {$fit_width}x{$fit_height}", $temp_dir );
    }
}

foreach ( glob( $temp_dir . DIRECTORY_SEPARATOR . '*' ) ?: [] as $path ) @unlink( $path );
@rmdir( $temp_dir );
echo "Media SVG resvg integration test passed with resvg {$status['version']}.\n";
