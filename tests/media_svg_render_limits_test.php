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
function apply_filters( $hook, $value ) {
    return 'iarf_network_svg_render_timeout' === $hook ? $GLOBALS['render_limit_test_timeout'] : $value;
}
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . DIRECTORY_SEPARATOR; }

$plugin_root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require $plugin_root . '/vendor/autoload.php';
require $plugin_root . '/inc/services/class-network-media-svg-helper.php';

function render_limit_fail( string $message ): void {
    fwrite( STDERR, 'FAIL: ' . $message . "\n" );
    exit( 1 );
}

function render_limit_assert( bool $condition, string $message ): void {
    if ( ! $condition ) render_limit_fail( $message );
}

const RENDER_LIMIT_REFUSAL = 'The SVG renderer did not produce a usable PNG.';

/** Remove the test workspace, including after a failed assertion. */
function render_limit_cleanup( string $work ): void {
    foreach ( glob( $work . DIRECTORY_SEPARATOR . '*' ) ?: [] as $entry ) {
        if ( is_dir( $entry ) ) {
            foreach ( glob( $entry . DIRECTORY_SEPARATOR . '*' ) ?: [] as $inner ) @unlink( $inner );
            @rmdir( $entry );
        } else {
            @unlink( $entry );
        }
    }
    @rmdir( $work );
}

$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iarf-svg-render-limits-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $work, 0700 ) ) render_limit_fail( 'The test workspace could not be created.' );
register_shutdown_function( static fn() => render_limit_cleanup( $work ) );

// A stand-in renderer: it answers the version probe, records its arguments and then either
// fails at once or runs for IARF_TEST_RESVG_SLEEP seconds, so the timeout can be exercised.
$log = $work . DIRECTORY_SEPARATOR . 'args.log';
$stub = $work . DIRECTORY_SEPARATOR . 'resvg';
file_put_contents(
    $stub,
    "#!/bin/sh\n"
    . "if [ \"\$1\" = \"--version\" ]; then echo \"resvg 0.45.0\"; exit 0; fi\n"
    . "printf '%s\\n' \"\$@\" > \"\$IARF_TEST_RESVG_LOG\"\n"
    . "if [ -n \"\$IARF_TEST_RESVG_SLEEP\" ]; then exec sleep \"\$IARF_TEST_RESVG_SLEEP\"; fi\n"
    . "exit 1\n"
);
chmod( $stub, 0700 );
putenv( 'IARF_TEST_RESVG_LOG=' . $log );
putenv( 'IARF_TEST_RESVG_SLEEP' );
define( 'IARF_RESVG_PATH', $stub );

$source = $work . DIRECTORY_SEPARATOR . 'source.svg';
file_put_contents( $source, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1600 900"><rect width="10" height="10"/></svg>' );

$checks = 0;

// The renderer is given a height that keeps the render inside MAX_RASTER_PIXELS for the
// requested width (12,000,000 / 1600 = 7500), so a tall or wide viewBox cannot exceed it.
$GLOBALS['render_limit_test_timeout'] = 20;
$refused = IARF_Network_Media_SVG_Helper::build_profile( $source, 'card', [ 'width' => 1600 ], $work );
render_limit_assert( is_array( $refused ) && RENDER_LIMIT_REFUSAL === ( $refused['raster_error'] ?? '' ), 'A renderer that fails is refused with the raster error.' );
$checks += 2;
render_limit_assert( str_contains( (string) @file_get_contents( $log ), "--width\n1600\n--height\n7500\n" ), 'The renderer is given the width and the pixel budget as its height.' );
$checks++;

// A run that outlives its limit is stopped and refused, and its workspace is removed.
$GLOBALS['render_limit_test_timeout'] = 1;
putenv( 'IARF_TEST_RESVG_SLEEP=15' );
$started = microtime( true );
$stopped = IARF_Network_Media_SVG_Helper::build_profile( $source, 'card', [ 'width' => 1600 ], $work );
$elapsed = microtime( true ) - $started;
putenv( 'IARF_TEST_RESVG_SLEEP' );
render_limit_assert( is_array( $stopped ) && RENDER_LIMIT_REFUSAL === ( $stopped['raster_error'] ?? '' ), 'A renderer that runs past its time limit is refused.' );
$checks++;
$timeoutInstalled = '' !== trim( (string) shell_exec( 'command -v timeout 2>/dev/null' ) );
if ( $timeoutInstalled ) {
    render_limit_assert( $elapsed < 10.0, 'A renderer that runs past its time limit is stopped at the limit (took ' . round( $elapsed, 1 ) . ' s).' );
    $checks++;
}
render_limit_assert( [] === glob( $work . DIRECTORY_SEPARATOR . '*-svg-render-*' ), 'The workspace of a stopped render is removed.' );
$checks++;
render_limit_assert( [] === array_merge( glob( $work . DIRECTORY_SEPARATOR . '*.png' ) ?: [], glob( $work . DIRECTORY_SEPARATOR . '*.webp' ) ?: [] ), 'A stopped render leaves no raster derivative.' );
$checks++;

echo "SVG render limit tests passed ({$checks} assertions).\n";
