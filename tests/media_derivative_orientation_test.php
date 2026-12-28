<?php

declare(strict_types=1);

// Thumbnails, cards and email pictures are cut from the picture as the viewer sees it. A phone photo
// stored with an EXIF orientation of 6 is 40 by 20 in its pixels and stands 20 by 40. The real image
// helper runs with cwebp, and with the image-editor fallback that WordPress uses when cwebp is missing.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['orientation_failures'] = [];
$GLOBALS['orientation_checks'] = 0;
$GLOBALS['orientation_editor'] = true;

function orientation_assert( bool $condition, string $message ): void {
	$GLOBALS['orientation_checks']++;
	if ( ! $condition ) {
		$GLOBALS['orientation_failures'][] = $message;
	}
}

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function wp_delete_file( $file ): bool {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
	return true;
}

/** The image editor WordPress uses when cwebp is not there: it fits a picture into a box and saves it. */
final class Orientation_Test_Editor {
	private $image;
	private int $quality = 82;

	public function __construct( string $path ) {
		$this->image = imagecreatefromstring( (string) file_get_contents( $path ) );
	}

	public function set_quality( $quality ): bool {
		$this->quality = (int) $quality;
		return true;
	}

	public function resize( $width, $height, $crop = false ): bool {
		$source_width = imagesx( $this->image );
		$source_height = imagesy( $this->image );
		$scale = min( 1, $width / $source_width, $height / $source_height );
		$new_width = max( 1, (int) round( $source_width * $scale ) );
		$new_height = max( 1, (int) round( $source_height * $scale ) );
		$resized = imagecreatetruecolor( $new_width, $new_height );
		imagecopyresampled( $resized, $this->image, 0, 0, 0, 0, $new_width, $new_height, $source_width, $source_height );
		$this->image = $resized;
		return true;
	}

	public function save( $destination, $mime ) {
		ob_start();
		match ( $mime ) {
			'image/webp' => imagewebp( $this->image, null, $this->quality ),
			'image/png' => imagepng( $this->image ),
			default => imagejpeg( $this->image, null, $this->quality ),
		};
		file_put_contents( $destination, (string) ob_get_clean() );
		return [ 'path' => $destination, 'mime-type' => $mime ];
	}
}

function wp_get_image_editor( $path ) {
	return $GLOBALS['orientation_editor'] ? new Orientation_Test_Editor( (string) $path ) : new WP_Error( 'no_editor', 'No image editor.' );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';

/** 40 by 20 stored: red top left, green top right, blue bottom left, white bottom right. */
function orientation_picture( int $orientation ): string {
	$picture = imagecreatetruecolor( 40, 20 );
	imagefilledrectangle( $picture, 0, 0, 19, 9, imagecolorallocate( $picture, 230, 20, 20 ) );
	imagefilledrectangle( $picture, 20, 0, 39, 9, imagecolorallocate( $picture, 20, 210, 30 ) );
	imagefilledrectangle( $picture, 0, 10, 19, 19, imagecolorallocate( $picture, 20, 30, 230 ) );
	imagefilledrectangle( $picture, 20, 10, 39, 19, imagecolorallocate( $picture, 250, 250, 250 ) );
	ob_start();
	imagejpeg( $picture, null, 92 );
	$jpeg = (string) ob_get_clean();
	if ( 1 === $orientation ) {
		return $jpeg;
	}
	$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 1 ) . pack( 'vvVv', 0x0112, 3, 1, $orientation ) . "\0\0" . pack( 'V', 0 );
	$exif = "\xFF\xE1" . pack( 'n', 2 + 6 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
	$jfif_end = 2 + 2 + unpack( 'n', substr( $jpeg, 4, 2 ) )[1];
	return substr( $jpeg, 0, $jfif_end ) . $exif . substr( $jpeg, $jfif_end );
}

function orientation_colour( string $path, int $x, int $y ): string {
	$picture = imagecreatefromstring( (string) file_get_contents( $path ) );
	if ( ! imageistruecolor( $picture ) ) {
		imagepalettetotruecolor( $picture );
	}
	$rgb = imagecolorat( $picture, $x, $y );
	$r = ( $rgb >> 16 ) & 0xFF;
	$g = ( $rgb >> 8 ) & 0xFF;
	$b = $rgb & 0xFF;
	if ( $r > 170 && $g < 100 && $b < 100 ) {
		return 'red';
	}
	if ( $b > 170 && $r < 100 && $g < 100 ) {
		return 'blue';
	}
	return 'other';
}

$dir = sys_get_temp_dir() . '/iarf-derivative-' . getmypid();
mkdir( $dir, 0700, true );
$source = $dir . '/stored.jpg';
file_put_contents( $source, orientation_picture( 6 ) );

$box = [ 'width' => 10, 'height' => 10, 'quality' => 90 ];

// The cwebp route, where the server has it.
if ( '' !== IARF_Network_Media_Image_Helper::detect_cwebp_binary() ) {
	$card = IARF_Network_Media_Image_Helper::build_webp_profile( $source, 'image/jpeg', 'card', $box, $dir );
	orientation_assert( is_array( $card ), 'A card could not be made with cwebp.' );
	if ( is_array( $card ) ) {
		orientation_assert( 5 === $card['width'] && 10 === $card['height'], 'A card made with cwebp is not cut from the picture as the viewer sees it.' );
		orientation_assert( 'red' === orientation_colour( $card['path'], 3, 2 ) && 'blue' === orientation_colour( $card['path'], 1, 2 ), 'A card made with cwebp is not the right way round.' );
	}
	foreach ( glob( $dir . '/card*' ) ?: [] as $file ) {
		unlink( $file );
	}
}

// The editor route, where cwebp is missing.
( new ReflectionProperty( IARF_Network_Media_Image_Helper::class, 'cwebp_path' ) )->setValue( null, '' );
$card = IARF_Network_Media_Image_Helper::build_webp_profile( $source, 'image/jpeg', 'card', $box, $dir );
orientation_assert( is_array( $card ), 'A card could not be made with the image editor.' );
if ( is_array( $card ) ) {
	orientation_assert( 5 === $card['width'] && 10 === $card['height'], 'A card made with the image editor is not cut from the picture as the viewer sees it.' );
	orientation_assert( 'red' === orientation_colour( $card['path'], 3, 2 ) && 'blue' === orientation_colour( $card['path'], 1, 2 ), 'A card made with the image editor is not the right way round.' );
}
orientation_assert( [] === glob( $dir . '/upright-*' ), 'The turned copy used for a card was left behind.' );

// Email pictures are turned as well.
$email = IARF_Network_Media_Image_Helper::build_email_profile( $source, 'image/jpeg', $dir );
orientation_assert( is_array( $email ), 'An email picture could not be made.' );
if ( is_array( $email ) ) {
	orientation_assert( 20 === $email['width'] && 40 === $email['height'], 'An email picture is not turned.' );
}
orientation_assert( [] === glob( $dir . '/upright-*' ), 'The turned copy used for an email picture was left behind.' );

// A picture that stands upright is cut as it is, with no copy made.
$upright = $dir . '/upright.jpg';
file_put_contents( $upright, orientation_picture( 1 ) );
$landscape = IARF_Network_Media_Image_Helper::build_webp_profile( $upright, 'image/jpeg', 'card', $box, $dir );
orientation_assert( is_array( $landscape ) && 10 === $landscape['width'] && 5 === $landscape['height'], 'An upright picture is not cut as it stands.' );
orientation_assert( [] === glob( $dir . '/upright-*' ), 'An upright picture was copied.' );

foreach ( glob( $dir . '/*' ) ?: [] as $file ) {
	unlink( $file );
}
rmdir( $dir );

if ( $GLOBALS['orientation_failures'] !== [] ) {
	foreach ( $GLOBALS['orientation_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Media derivative orientation: ' . $GLOBALS['orientation_checks'] . " checks passed.\n";
