<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';

function assert_media_dimensions( array $actual, array $expected, string $message ): void {
    if ( $actual !== $expected ) {
        fwrite( STDERR, sprintf(
            "Media image helper test failed: %s (expected %s, got %s)\n",
            $message,
            json_encode( $expected ),
            json_encode( $actual )
        ) );
        exit( 1 );
    }
}

assert_media_dimensions(
    IARF_Network_Media_Image_Helper::normalize_contain_dimensions( 1600, 1600, [ 1600, 1200 ] ),
    [ 1600, 1200 ],
    'landscape images must retain their aspect ratio'
);
assert_media_dimensions(
    IARF_Network_Media_Image_Helper::normalize_contain_dimensions( 1600, 1600, [ 900, 1600 ] ),
    [ 900, 1600 ],
    'portrait images must retain their aspect ratio'
);
assert_media_dimensions(
    IARF_Network_Media_Image_Helper::normalize_contain_dimensions( 1600, 1600, [ 800, 600 ] ),
    [ 800, 600 ],
    'smaller images must not be upscaled'
);
assert_media_dimensions(
    IARF_Network_Media_Image_Helper::normalize_contain_dimensions( 600, 600, [ 1600, 1200 ] ),
    [ 600, 450 ],
    'bounded derivatives must fit within both dimensions'
);

echo "Media image helper test passed.\n";
