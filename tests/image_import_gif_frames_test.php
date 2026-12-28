<?php

declare(strict_types=1);

// A still GIF is one image, however many bytes of its compressed data happen to equal an image separator.
// The real importer class runs on GIFs that GD writes, on a two-frame GIF joined from two of them, and on
// a truncated copy. Imagick is not consulted by the frame counter, so the fallback used without it is what
// is tested: run without Imagick with `php -n -d extension=gd.so` to reach the importer's own check.

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';

$checks = 0;
$failures = [];
$assert = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "GIF frame test failed: {$message}\n" );
    }
};

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
    fwrite( STDERR, "The GIF frame test needs the GD extension.\n" );
    exit( 1 );
}

function gif_frames_test_still( int $seed ): string {
    mt_srand( $seed );
    $image = imagecreatetruecolor( 240, 240 );
    for ( $y = 0; $y < 240; $y++ ) {
        for ( $x = 0; $x < 240; $x++ ) {
            imagesetpixel( $image, $x, $y, mt_rand( 0, 0xFFFFFF ) );
        }
    }
    ob_start();
    imagegif( $image );
    return (string) ob_get_clean();
}

function gif_frames_test_header_length( string $gif ): int {
    $packed = ord( $gif[10] );
    return 13 + ( ( $packed & 0x80 ) ? 3 * ( 1 << ( ( $packed & 0x07 ) + 1 ) ) : 0 );
}

$still = gif_frames_test_still( 7 );
$assert( substr_count( $still, "\x2C" ) > 100, 'the fixture must contain many separator bytes, or it does not show the fault' );

// The importer's own counter, reached through the private method with the bytes on disk. With Imagick loaded
// the importer asks Imagick instead, so this check only runs where the fallback is the one in use.
if ( ! class_exists( 'Imagick' ) ) {
    $directory = sys_get_temp_dir() . '/iarf-gif-frames-' . bin2hex( random_bytes( 6 ) );
    mkdir( $directory, 0700 );
    $path = $directory . '/still.gif';
    file_put_contents( $path, $still );
    $method = new ReflectionMethod( IARF_Media_Picture_Limits::class, 'frame_count' );
    $assert( $method->invoke( null, $path, 'image/gif' ) === 1, 'the importer must not report a still GIF as animated' );
    unlink( $path );
    rmdir( $directory );
}

$assert( IARF_Media_Picture_Limits::gif_image_count( $still ) === 1, 'a still GIF must count as one image, not as its separator bytes' );

$second = gif_frames_test_still( 11 );
$animated = substr( $still, 0, -1 ) . substr( $second, gif_frames_test_header_length( $second ), -1 ) . "\x3B";
$assert( IARF_Media_Picture_Limits::gif_image_count( $animated ) === 2, 'two image blocks must count as two frames' );

// A graphic control extension (0x21 0xF9, four data bytes, a terminator) before the image adds no frame.
$header = gif_frames_test_header_length( $still );
$control = "\x21\xF9\x04\x00\x0A\x00\x00\x00";
$with_control = substr( $still, 0, $header ) . $control . substr( $still, $header );
$assert( IARF_Media_Picture_Limits::gif_image_count( $with_control ) === 1, 'an extension block must not be counted as an image' );

$truncated = substr( $still, 0, (int) floor( strlen( $still ) / 2 ) );
$assert( IARF_Media_Picture_Limits::gif_image_count( $truncated ) === 1, 'a truncated image must still count the image whose descriptor is present' );

$assert( IARF_Media_Picture_Limits::gif_image_count( 'not a gif at all, just bytes' ) === 0, 'bytes without a GIF header must count as no image' );

if ( $failures ) {
    exit( 1 );
}

echo 'GIF frame test passed (' . $checks . " checks, Imagick " . ( class_exists( 'Imagick' ) ? 'loaded' : 'not loaded' ) . ").\n";
