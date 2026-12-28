<?php

declare(strict_types=1);

// A host that disables exec and shell_exec must not stop the picture work: no program is looked for, the
// WordPress image editor does the conversion, and Site Health says so. The child process below runs with
// those functions disabled by PHP itself, as on a shared host; the parent checks that the program search
// still finds cwebp where exec is allowed.

define( 'ABSPATH', __DIR__ . '/' );

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services';

if ( in_array( '--exec-disabled', $argv, true ) ) {
    require_once $root . '/class-network-media-image-helper.php';
    require_once $root . '/class-network-media-svg-helper.php';
    require_once $root . '/class-media-site-health.php';

    if ( function_exists( 'exec' ) || function_exists( 'shell_exec' ) ) {
        fwrite( STDERR, "The child process must run with exec and shell_exec disabled.\n" );
        exit( 1 );
    }

    function __( $text ) { return $text; }
    function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
    function _wp_image_editor_choose() { return 'WP_Image_Editor_GD'; }
    function wp_image_editor_supports( $args = [] ) { return true; }

    $failures = [];
    if ( '' !== IARF_Network_Media_Image_Helper::detect_cwebp_binary() ) {
        $failures[] = 'cwebp must not be reported where programs cannot run';
    }
    if ( false !== IARF_Network_Media_Image_Helper::convert_with_cwebp( __FILE__, sys_get_temp_dir() . '/unused.webp', 80 ) ) {
        $failures[] = 'the program conversion must report failure, not run a program';
    }
    if ( ! empty( IARF_Network_Media_SVG_Helper::resvg_status()['available'] ) ) {
        $failures[] = 'resvg must not be reported as available where programs cannot run';
    }
    $result = IARF_Media_Site_Health::picture_conversion_result();
    if ( 'good' !== $result['status'] || false === strpos( $result['description'], 'WP_Image_Editor_GD' ) || false === strpos( $result['description'], 'does not allow programs' ) ) {
        $failures[] = 'Site Health must say that the image editor converts pictures on a host without programs';
    }
    if ( $failures ) {
        fwrite( STDERR, "Exec-disabled media test failed:\n - " . implode( "\n - ", $failures ) . "\n" );
        exit( 1 );
    }
    echo "child ok\n";
    exit( 0 );
}

// Parent: exec is allowed here, so the search must find the program the shell finds.
require_once $root . '/class-network-media-image-helper.php';
$shell_path = trim( (string) shell_exec( 'command -v cwebp 2>/dev/null' ) );
$found = IARF_Network_Media_Image_Helper::detect_cwebp_binary();
if ( '' === $shell_path ) {
    echo "cwebp is not installed here; the search check is skipped.\n";
} elseif ( $found !== $shell_path ) {
    fwrite( STDERR, "Exec-enabled search must find {$shell_path}, got {$found}\n" );
    exit( 1 );
}

$command = escapeshellarg( PHP_BINARY ) . ' -d disable_functions=exec,shell_exec ' . escapeshellarg( __FILE__ ) . ' --exec-disabled 2>&1';
$output = [];
$code = 0;
exec( $command, $output, $code );
if ( 0 !== $code ) {
    fwrite( STDERR, "Exec-disabled media test failed (exit {$code}):\n" . implode( "\n", $output ) . "\n" );
    exit( 1 );
}

echo "Exec-disabled media test passed.\n";
