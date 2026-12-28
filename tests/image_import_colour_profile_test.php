<?php
/**
 * The image importer removes camera and location data but keeps the colour profile, so a wide-gamut photo
 * keeps its colours. Uses the real Imagick extension on a JPEG that carries an ICC profile and a camera make.
 * Fails where Imagick is not installed; the PHP job installs it.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

if ( ! class_exists( 'Imagick' ) ) {
    fwrite( STDERR, "Image import colour profile needs the Imagick extension.\n" );
    exit( 1 );
}

$scratch = sys_get_temp_dir() . '/iarf-image-colour-profile-' . getmypid();
if ( ! mkdir( $scratch, 0700, true ) ) {
    fwrite( STDERR, "Could not create the colour profile fixture directory.\n" );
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
        $dir = $GLOBALS['colour_profile_scratch'] . '/work-' . $purpose;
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

$GLOBALS['colour_profile_scratch'] = $scratch;
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';

$failures = 0;
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) { $failures++; fwrite( STDERR, "FAIL: {$message}\n" ); }
};

// The profile is opaque to this test: the importer copies its bytes, and Imagick stores them as given.
$profile = "ICC-PROFILE-STAND-IN\x00\x01\x7e" . str_repeat( 'wide-gamut', 20 );
$source = $scratch . '/photo.jpg';
$photo = new Imagick();
$photo->newImage( 40, 20, new ImagickPixel( 'red' ) );
$photo->setImageFormat( 'jpeg' );
$photo->setImageProfile( 'icc', $profile );
// A minimal TIFF block that says the camera make is TestCam.
$make = "TestCam\0";
// ImageMagick 6 reads it only behind the header that a JPEG file has there.
$exif = "Exif\0\0II*\0" . pack( 'V', 8 ) . pack( 'v', 1 )
    . pack( 'v', 0x010F ) . pack( 'v', 2 ) . pack( 'V', strlen( $make ) ) . pack( 'V', 26 )
    . pack( 'V', 0 ) . $make;
$photo->setImageProfile( 'exif', $exif );
$photo->writeImage( $source );
$photo->clear();
$photo->destroy();

$before = new Imagick( $source );
$check( ( $before->getImageProfiles( 'icc', true )['icc'] ?? '' ) === $profile, 'the fixture carries its colour profile' );
$check( 'TestCam' === $before->getImageProperty( 'exif:Make' ), 'the fixture carries a camera make' );
$before->clear();

$service = ( new ReflectionClass( 'IARF_Image_Import_Service' ) )->newInstanceWithoutConstructor();
$sanitize = new ReflectionMethod( 'IARF_Image_Import_Service', 'sanitize_image' );
$sanitize->setAccessible( true );
$result = $sanitize->invoke( $service, [ 'path' => $source, 'filename' => 'photo.jpg', 'mime_type' => 'image/jpeg' ] );
$check( is_array( $result ) && is_file( (string) ( $result['path'] ?? '' ) ), 'the importer wrote a sanitised copy' );

if ( is_array( $result ) && is_file( (string) $result['path'] ) ) {
    $after = new Imagick( $result['path'] );
    $check( ( $after->getImageProfiles( 'icc', true )['icc'] ?? '' ) === $profile, 'the colour profile is kept unchanged' );
    $check( [] === $after->getImageProperties( 'exif:*' ), 'no camera data survives' );
    $check( false === strpos( (string) file_get_contents( $result['path'] ), 'TestCam' ), 'the camera make is gone from the bytes' );
    $after->clear();
    unlink( $result['path'] );
}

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
    fwrite( STDERR, "image import colour profile: {$failures} failure(s).\n" );
    exit( 1 );
}
echo "PASS image import colour profile (Imagick " . phpversion( 'imagick' ) . ").\n";
