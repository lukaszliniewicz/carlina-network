<?php
/**
 * The image importer turns a photo upright before it strips the metadata, and the stripped copy
 * keeps no camera or location data. Uses the real Imagick extension on a 40 x 20 JPEG tagged
 * Orientation 6 (turn 90 degrees clockwise), left half red, right half blue, with a GPS block.
 * Fails where Imagick is not installed; the PHP job installs it.
 */

declare(strict_types=1);

if ( ! class_exists( 'Imagick' ) ) {
    fwrite( STDERR, "Image import orientation needs the Imagick extension.\n" );
    exit( 1 );
}

$scratch = sys_get_temp_dir() . '/iarf-image-orientation-' . getmypid();
if ( ! mkdir( $scratch, 0700, true ) ) {
    fwrite( STDERR, "Could not create the orientation fixture directory.\n" );
    exit( 1 );
}
define( 'ABSPATH', $scratch . '/wordpress/' );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
final class IARF_Media_Storage_Manager {
    public static function prepare_work_dir( string $purpose ): string {
        $dir = $GLOBALS['orientation_scratch'] . '/work-' . $purpose;
        if ( ! is_dir( $dir ) ) mkdir( $dir, 0700, true );
        return $dir;
    }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( string $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $value ) ); }
function sanitize_file_name( string $value ): string { return preg_replace( '/[^A-Za-z0-9._-]/', '-', $value ); }
function apply_filters( string $tag, $value ) { return $value; }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function wp_delete_file( string $path ): void { if ( is_file( $path ) ) unlink( $path ); }
function wp_generate_password( int $length = 12, bool $special = true, bool $extra = false ): string { return str_repeat( 'a', $length ); }

$GLOBALS['orientation_scratch'] = $scratch;
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';

$failures = 0;
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) { $failures++; fwrite( STDERR, "FAIL: {$message}\n" ); }
};

$source = $scratch . '/rotated.jpg';
file_put_contents( $source, base64_decode( '/9j/4AAQSkZJRgABAQAAAQABAAD/4QCoRXhpZgAATU0AKgAAAAgAAwEPAAIAAAAIAAAAMgESAAMAAAABAAYAAIglAAQAAAABAAAAOgAAAABUZXN0Q2FtAAAEAAEAAgAAAAJOAAAAAAIABQAAAAMAAABwAAMAAgAAAAJFAAAAAAQABQAAAAMAAACIAAAAAAAAADQAAAABAAAADQAAAAEAAAAAAAAAAQAAABUAAAABAAAAAAAAAAEAAAAeAAAAAf/bAEMAAgEBAQEBAgEBAQICAgICBAMCAgICBQQEAwQGBQYGBgUGBgYHCQgGBwkHBgYICwgJCgoKCgoGCAsMCwoMCQoKCv/bAEMBAgICAgICBQMDBQoHBgcKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCgoKCv/AABEIABQAKAMBIgACEQEDEQH/xAAfAAABBQEBAQEBAQAAAAAAAAAAAQIDBAUGBwgJCgv/xAC1EAACAQMDAgQDBQUEBAAAAX0BAgMABBEFEiExQQYTUWEHInEUMoGRoQgjQrHBFVLR8CQzYnKCCQoWFxgZGiUmJygpKjQ1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4eLj5OXm5+jp6vHy8/T19vf4+fr/xAAfAQADAQEBAQEBAQEBAAAAAAAAAQIDBAUGBwgJCgv/xAC1EQACAQIEBAMEBwUEBAABAncAAQIDEQQFITEGEkFRB2FxEyIygQgUQpGhscEJIzNS8BVictEKFiQ04SXxFxgZGiYnKCkqNTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqCg4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2dri4+Tl5ufo6ery8/T19vf4+fr/2gAMAwEAAhEDEQA/APluiiiv5/P9fDzn4/8A/MJ/7b/+0685r0b4/wD/ADCf+2//ALTrzmv9ffouf8mKyj/uY/8AUqsf5a/SN/5PNmn/AHA/9R6IUUUV+/n4ifRlFFFf4Bn+3B5z8f8A/mE/9t//AGnXnNFFf6+/Rc/5MVlH/cx/6lVj/LX6Rv8AyebNP+4H/qPRCiiiv38/ET//2Q==' ) );
$before = new Imagick( $source );
$check( 40 === $before->getImageWidth() && Imagick::ORIENTATION_RIGHTTOP === $before->getImageOrientation(), 'the fixture is 40 x 20 and tagged to turn clockwise' );
$check( '' !== (string) $before->getImageProperty( 'exif:GPSLatitude' ), 'the fixture carries a location' );

$service = ( new ReflectionClass( 'IARF_Image_Import_Service' ) )->newInstanceWithoutConstructor();
$sanitize = new ReflectionMethod( 'IARF_Image_Import_Service', 'sanitize_image' );
$sanitize->setAccessible( true );
$result = $sanitize->invoke( $service, [ 'path' => $source, 'filename' => 'rotated.jpg', 'mime_type' => 'image/jpeg' ] );
$check( is_array( $result ) && is_file( (string) ( $result['path'] ?? '' ) ), 'the importer wrote a sanitised copy' );

if ( is_array( $result ) && is_file( (string) $result['path'] ) ) {
    $after = new Imagick( $result['path'] );
    $check( 20 === $after->getImageWidth() && 40 === $after->getImageHeight(), 'the photo is turned upright: 20 x 40, not 40 x 20' );
    $check( in_array( $after->getImageOrientation(), [ Imagick::ORIENTATION_UNDEFINED, Imagick::ORIENTATION_TOPLEFT ], true ), 'no orientation tag is left to turn it again' );
    $top = $after->getImagePixelColor( 10, 5 )->getColor();
    $bottom = $after->getImagePixelColor( 10, 35 )->getColor();
    $check( $top['r'] > 150 && $top['b'] < 100, 'red, the stored left half, is now on top' );
    $check( $bottom['b'] > 150 && $bottom['r'] < 100, 'blue, the stored right half, is now at the bottom' );
    $check( [] === $after->getImageProperties( 'exif:*' ), 'no camera or location data survives' );
    $check( false === strpos( (string) file_get_contents( $result['path'] ), 'TestCam' ), 'the camera make is gone from the bytes' );
    $after->clear();
    unlink( $result['path'] );
}
$before->clear();
$remove = static function ( string $path ) use ( &$remove ): void {
    if ( is_dir( $path ) && ! is_link( $path ) ) {
        foreach ( scandir( $path ) ?: [] as $entry ) if ( '.' !== $entry && '..' !== $entry ) $remove( $path . '/' . $entry );
        rmdir( $path );
    } elseif ( file_exists( $path ) ) {
        unlink( $path );
    }
};
$remove( $scratch );

if ( $failures ) {
    fwrite( STDERR, "image import orientation: {$failures} failure(s).\n" );
    exit( 1 );
}
echo "PASS image import orientation (Imagick " . phpversion( 'imagick' ) . ").\n";
