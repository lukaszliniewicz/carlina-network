<?php

declare(strict_types=1);

// Pictures stored by Network are turned upright and lose their metadata (position, XMP, IPTC,
// comments), and keep their colour profile. The real normaliser runs on pictures built as phones and
// desktops write them, once with Imagick and once with GD where both exist.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['normaliser_failures'] = [];
$GLOBALS['normaliser_checks'] = 0;

function normaliser_assert( bool $condition, string $message ): void {
	$GLOBALS['normaliser_checks']++;
	if ( ! $condition ) {
		$GLOBALS['normaliser_failures'][] = $message;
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

function wp_delete_file( $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';

/** The smallest colour profile that the picture libraries accept: a header and no entries. */
function normaliser_icc(): string {
	$head = "TEST\2\x10\0\0mntrRGB XYZ " . pack( 'n6', 2026, 1, 1, 0, 0, 0 ) . 'acsp' . str_repeat( "\0", 28 )
		. pack( 'N3', 0xF6D6, 0x10000, 0xD32D ) . str_repeat( "\0", 48 );
	return pack( 'N', 4 + strlen( $head ) + 4 ) . $head . pack( 'N', 0 );
}

/** A 40 by 20 picture: red top left, green top right, blue bottom left, white bottom right. */
function normaliser_gd_quadrants(): GdImage {
	$image = imagecreatetruecolor( 40, 20 );
	$colours = [
		'red'   => imagecolorallocate( $image, 230, 20, 20 ),
		'green' => imagecolorallocate( $image, 20, 210, 30 ),
		'blue'  => imagecolorallocate( $image, 20, 30, 230 ),
		'white' => imagecolorallocate( $image, 250, 250, 250 ),
	];
	imagefilledrectangle( $image, 0, 0, 19, 9, $colours['red'] );
	imagefilledrectangle( $image, 20, 0, 39, 9, $colours['green'] );
	imagefilledrectangle( $image, 0, 10, 19, 19, $colours['blue'] );
	imagefilledrectangle( $image, 20, 10, 39, 19, $colours['white'] );
	return $image;
}

/** A TIFF block with an orientation, a description and a position pointer, as cameras write it. */
function normaliser_tiff( int $orientation ): string {
	$description = "Kitchen window, 52.2297N 21.0122E\0";
	$directory = 8;
	$description_at = $directory + 2 + 3 * 12 + 4;
	$position_at = $description_at + strlen( $description );
	$entries = pack( 'vvVv', 0x0112, 3, 1, $orientation ) . "\0\0"
		. pack( 'vvVV', 0x010E, 2, strlen( $description ), $description_at )
		. pack( 'vvVV', 0x8825, 4, 1, $position_at );
	$position = pack( 'v', 1 ) . pack( 'vvV', 0x0001, 2, 2 ) . "N\0\0\0" . pack( 'V', 0 );
	return 'II' . pack( 'v', 42 ) . pack( 'V', $directory ) . pack( 'v', 3 ) . $entries . pack( 'V', 0 ) . $description . $position;
}

function normaliser_jpeg_segment( int $marker, string $payload ): string {
	return "\xFF" . chr( $marker ) . pack( 'n', strlen( $payload ) + 2 ) . $payload;
}

/** A JPEG as a camera writes it: JFIF, then the EXIF block, then the colour profile in APP2 pieces. */
function normaliser_camera_jpeg( GdImage $picture, int $orientation, string $icc ): string {
	ob_start();
	imagejpeg( $picture, null, 90 );
	$jpeg = (string) ob_get_clean();
	$jfif_end = 2 + 2 + unpack( 'n', substr( $jpeg, 4, 2 ) )[1];
	$segments = normaliser_jpeg_segment( 0xE1, "Exif\0\0" . normaliser_tiff( $orientation ) );
	$pieces = str_split( $icc, 65519 );
	foreach ( $pieces as $index => $piece ) {
		$segments .= normaliser_jpeg_segment( 0xE2, "ICC_PROFILE\0" . chr( $index + 1 ) . chr( count( $pieces ) ) . $piece );
	}
	$segments .= normaliser_jpeg_segment( 0xFE, 'Taken at the allotment' );
	return substr( $jpeg, 0, $jfif_end ) . $segments . substr( $jpeg, $jfif_end );
}

function normaliser_png_chunk( string $type, string $data ): string {
	return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
}

/** A PNG with a position block, a text comment and the colour profile, placed the way encoders place them. */
function normaliser_camera_png( GdImage $picture, int $orientation, string $icc ): string {
	ob_start();
	imagepng( $picture );
	$png = (string) ob_get_clean();
	$after_header = 8 + 8 + 13 + 4;
	$inserted = normaliser_png_chunk( 'eXIf', normaliser_tiff( $orientation ) )
		. normaliser_png_chunk( 'tEXt', "Comment\0Taken at the allotment" )
		. normaliser_png_chunk( 'iCCP', "ICC Profile\0\0" . gzcompress( $icc ) );
	return substr( $png, 0, $after_header ) . $inserted . substr( $png, $after_header );
}

/** Puts chunks in right after the VP8X header, which must exist, and sets the flags they need. */
function normaliser_webp_with_chunks( string $webp, array $chunks, int $flags ): string {
	$body = substr( $webp, 12 );
	$out = '';
	for ( $pos = 0; $pos < strlen( $body ); ) {
		$id = substr( $body, $pos, 4 );
		$size = unpack( 'V', substr( $body, $pos + 4, 4 ) )[1];
		$raw = substr( $body, $pos, 8 + $size + ( $size & 1 ) );
		$pos += strlen( $raw );
		$out .= $raw;
		if ( 'VP8X' === $id ) {
			$out = substr( $out, 0, -strlen( $raw ) ) . substr( $raw, 0, 8 ) . chr( ord( $raw[8] ) | $flags ) . substr( $raw, 9 ) . implode( '', $chunks );
		}
	}
	return 'RIFF' . pack( 'V', 4 + strlen( $out ) ) . 'WEBP' . $out;
}

/** A still WebP as a camera or an app writes it: VP8X, then the profile, then the EXIF block, then the picture. */
function normaliser_camera_webp( GdImage $picture, int $orientation, string $icc ): string {
	ob_start();
	imagewebp( $picture, null, 90 );
	$simple = (string) ob_get_clean();
	$width = imagesx( $picture ) - 1;
	$height = imagesy( $picture ) - 1;
	$canvas = substr( pack( 'V', $width ), 0, 3 ) . substr( pack( 'V', $height ), 0, 3 );
	$header = 'VP8X' . pack( 'V', 10 ) . chr( 0 ) . "\0\0\0" . $canvas;
	$body = substr( $simple, 12 );
	$exif = 'EXIF' . pack( 'V', strlen( "Exif\0\0" . normaliser_tiff( $orientation ) ) ) . "Exif\0\0" . normaliser_tiff( $orientation );
	$exif .= ( strlen( $exif ) & 1 ) ? "\0" : '';
	$profile = 'ICCP' . pack( 'V', strlen( $icc ) ) . $icc . ( strlen( $icc ) & 1 ? "\0" : '' );
	$out = $header . $profile . $exif . $body;
	// The header says EXIF and ICC are present; the flags are the ones the bits name.
	$out = substr( $out, 0, 8 ) . chr( 0x20 | 0x08 ) . substr( $out, 9 );
	return 'RIFF' . pack( 'V', 4 + strlen( $out ) ) . 'WEBP' . $out;
}

/** Colour of the picture at one point, named for the four quadrant colours. */
function normaliser_colour_at( string $bytes, int $x, int $y ): string {
	$picture = imagecreatefromstring( $bytes );
	if ( false === $picture ) {
		return 'unreadable';
	}
	// A palette picture gives palette indexes from imagecolorat(), not colours.
	if ( ! imageistruecolor( $picture ) ) {
		imagepalettetotruecolor( $picture );
	}
	$rgb = imagecolorat( $picture, $x, $y );
	$r = ( $rgb >> 16 ) & 0xFF;
	$g = ( $rgb >> 8 ) & 0xFF;
	$b = $rgb & 0xFF;
	if ( $r > 180 && $g > 180 && $b > 180 ) {
		return 'white';
	}
	if ( $r > 170 && $g < 90 && $b < 90 ) {
		return 'red';
	}
	if ( $g > 170 && $r < 90 && $b < 90 ) {
		return 'green';
	}
	if ( $b > 170 && $r < 90 && $g < 90 ) {
		return 'blue';
	}
	return 'other';
}

/** Names of the colours at the centres of the four quadrants: top left, top right, bottom left, bottom right. */
function normaliser_quadrants( string $bytes ): array {
	$size = getimagesizefromstring( $bytes );
	$w = (int) $size[0];
	$h = (int) $size[1];
	return [
		normaliser_colour_at( $bytes, intdiv( $w, 4 ), intdiv( $h, 4 ) ),
		normaliser_colour_at( $bytes, intdiv( 3 * $w, 4 ), intdiv( $h, 4 ) ),
		normaliser_colour_at( $bytes, intdiv( $w, 4 ), intdiv( 3 * $h, 4 ) ),
		normaliser_colour_at( $bytes, intdiv( 3 * $w, 4 ), intdiv( 3 * $h, 4 ) ),
	];
}

/** Writes a normalised picture to a fresh file and returns its bytes, or the error. */
function normaliser_run( string $dir, string $name, string $bytes, string $engine ) {
	$source = $dir . '/' . $name . '.src';
	$destination = $dir . '/' . $name . '.out';
	file_put_contents( $source, $bytes );
	$result = IARF_Media_Image_Normaliser::normalise( $source, $destination, $engine );
	if ( ! is_array( $result ) ) {
		return $result;
	}
	$stored = (string) file_get_contents( $result['path'] );
	return [ 'bytes' => $stored, 'result' => $result ];
}

function normaliser_has( string $bytes, string $needle ): bool {
	return str_contains( $bytes, $needle );
}

$dir = sys_get_temp_dir() . '/iarf-normaliser-' . getmypid();
mkdir( $dir, 0700, true );
$icc = normaliser_icc();
$engines = [ 'gd' ];
if ( class_exists( 'Imagick' ) && method_exists( 'Imagick', 'autoOrient' ) ) {
	$engines[] = 'imagick';
}

// Upright camera JPEG: its metadata goes, its pixels do not change.
$upright = normaliser_camera_jpeg( normaliser_gd_quadrants(), 1, $icc );
normaliser_assert( normaliser_has( $upright, "Exif\0\0" ) && normaliser_has( $upright, 'Taken at the allotment' ), 'The test picture does not carry its metadata.' );
$out = normaliser_run( $dir, 'upright-jpeg', $upright, 'auto' );
normaliser_assert( is_array( $out ), 'An upright JPEG was refused.' );
if ( is_array( $out ) ) {
	normaliser_assert( ! normaliser_has( $out['bytes'], "Exif\0\0" ), 'An upright JPEG kept its EXIF block.' );
	normaliser_assert( ! normaliser_has( $out['bytes'], 'Kitchen window' ) && ! normaliser_has( $out['bytes'], 'Taken at the allotment' ), 'An upright JPEG kept its description or comment.' );
	normaliser_assert( normaliser_has( $out['bytes'], "ICC_PROFILE\0" ), 'An upright JPEG lost its colour profile.' );
	normaliser_assert( 40 === $out['result']['width'] && 20 === $out['result']['height'], 'An upright JPEG changed its size.' );
	$before = imagecreatefromstring( $upright );
	$after = imagecreatefromstring( $out['bytes'] );
	$same = true;
	for ( $y = 0; $y < 20 && $same; $y++ ) {
		for ( $x = 0; $x < 40; $x++ ) {
			if ( imagecolorat( $before, $x, $y ) !== imagecolorat( $after, $x, $y ) ) {
				$same = false;
				break;
			}
		}
	}
	normaliser_assert( $same, 'Taking the metadata out of an upright JPEG changed its pixels.' );
}

foreach ( $engines as $engine ) {
	// Turned JPEG: a 40 by 20 picture stored with orientation 6 stands 20 by 40, with red at top right.
	$turned = normaliser_camera_jpeg( normaliser_gd_quadrants(), 6, $icc );
	$out = normaliser_run( $dir, 'turned-jpeg-' . $engine, $turned, $engine );
	normaliser_assert( is_array( $out ), "A JPEG that needs turning was refused by $engine." );
	if ( is_array( $out ) ) {
		normaliser_assert( 20 === $out['result']['width'] && 40 === $out['result']['height'], "A JPEG turned by $engine has the wrong size." );
		normaliser_assert( ! normaliser_has( $out['bytes'], "Exif\0\0" ) && ! normaliser_has( $out['bytes'], 'Kitchen window' ), "A turned JPEG kept its metadata with $engine." );
		normaliser_assert( normaliser_has( $out['bytes'], "ICC_PROFILE\0" ), "A turned JPEG lost its colour profile with $engine." );
		$expected = [ 'blue', 'red', 'white', 'green' ];
		normaliser_assert( normaliser_quadrants( $out['bytes'] ) === $expected, "A JPEG turned by $engine is not upright: " . implode( ',', normaliser_quadrants( $out['bytes'] ) ) );
	}

	// Turned PNG with a position block, a comment and a colour profile.
	$png = normaliser_camera_png( normaliser_gd_quadrants(), 6, $icc );
	$out = normaliser_run( $dir, 'turned-png-' . $engine, $png, $engine );
	normaliser_assert( is_array( $out ), "A PNG that needs turning was refused by $engine." );
	if ( is_array( $out ) ) {
		normaliser_assert( 20 === $out['result']['width'] && 40 === $out['result']['height'], "A PNG turned by $engine has the wrong size." );
		normaliser_assert( ! normaliser_has( $out['bytes'], 'eXIf' ) && ! normaliser_has( $out['bytes'], 'Taken at the allotment' ), "A turned PNG kept its metadata with $engine." );
		normaliser_assert( normaliser_has( $out['bytes'], 'iCCP' ), "A turned PNG lost its colour profile with $engine." );
		normaliser_assert( normaliser_quadrants( $out['bytes'] ) === [ 'blue', 'red', 'white', 'green' ], "A PNG turned by $engine is not upright." );
	}
	// A damaged colour profile does not stand in the way of the turn.
	$out = normaliser_run( $dir, 'damaged-profile-png-' . $engine, normaliser_camera_png( normaliser_gd_quadrants(), 6, 'no profile' ), $engine );
	normaliser_assert( is_array( $out ) && normaliser_quadrants( $out['bytes'] ) === [ 'blue', 'red', 'white', 'green' ], "A PNG with a damaged colour profile was not turned by $engine." );

	// Turned still WebP: the EXIF chunk goes, the profile stays, the size is turned.
	$webp = normaliser_camera_webp( normaliser_gd_quadrants(), 6, $icc );
	$out = normaliser_run( $dir, 'turned-webp-' . $engine, $webp, $engine );
	normaliser_assert( is_array( $out ), "A WebP that needs turning was refused by $engine." );
	if ( is_array( $out ) ) {
		normaliser_assert( 20 === $out['result']['width'] && 40 === $out['result']['height'], "A WebP turned by $engine has the wrong size." );
		normaliser_assert( ! normaliser_has( $out['bytes'], 'EXIF' ) && ! normaliser_has( $out['bytes'], 'Exif' ), "A turned WebP kept its EXIF block with $engine." );
		normaliser_assert( normaliser_has( $out['bytes'], 'ICCP' ), "A turned WebP lost its colour profile with $engine." );
		normaliser_assert( normaliser_quadrants( $out['bytes'] ) === [ 'blue', 'red', 'white', 'green' ], "A WebP turned by $engine is not upright." );
	}

	// Every orientation, turned the same way by both engines.
	if ( 'gd' === $engine && count( $engines ) > 1 ) {
		foreach ( range( 2, 8 ) as $orientation ) {
			$jpeg = normaliser_camera_jpeg( normaliser_gd_quadrants(), $orientation, $icc );
			$by_gd = normaliser_run( $dir, "orientation-$orientation-gd", $jpeg, 'gd' );
			$by_imagick = normaliser_run( $dir, "orientation-$orientation-imagick", $jpeg, 'imagick' );
			normaliser_assert( is_array( $by_gd ) && is_array( $by_imagick ), "Orientation $orientation was refused by an engine." );
			if ( is_array( $by_gd ) && is_array( $by_imagick ) ) {
				normaliser_assert( $by_gd['result']['width'] === $by_imagick['result']['width'] && $by_gd['result']['height'] === $by_imagick['result']['height'], "Orientation $orientation gives different sizes in GD and Imagick." );
				normaliser_assert( normaliser_quadrants( $by_gd['bytes'] ) === normaliser_quadrants( $by_imagick['bytes'] ), "Orientation $orientation turns differently in GD and Imagick." );
			}
		}
	}
}

// Animated WebP stays animated: upright and turned, with Imagick. GD cannot turn it, so it is refused there.
if ( in_array( 'imagick', $engines, true ) ) {
	$frames = new Imagick();
	foreach ( [ 'red', 'blue' ] as $colour ) {
		$frame = new Imagick();
		$frame->newImage( 40, 20, new ImagickPixel( $colour ) );
		$frame->setImageDelay( 10 );
		$frame->setImageFormat( 'WEBP' );
		$frames->addImage( $frame );
	}
	$animation = $frames->getImagesBlob();
	$frames->clear();
	$frames->destroy();
	$tagged = normaliser_webp_with_chunks( $animation, [ 'EXIF' . pack( 'V', strlen( "Exif\0\0" . normaliser_tiff( 1 ) ) ) . "Exif\0\0" . normaliser_tiff( 1 ) . ( ( strlen( "Exif\0\0" . normaliser_tiff( 1 ) ) & 1 ) ? "\0" : '' ) ], 0x08 );
	$out = normaliser_run( $dir, 'animated-webp-upright', $tagged, 'imagick' );
	normaliser_assert( is_array( $out ), 'An upright animated WebP was refused.' );
	if ( is_array( $out ) ) {
		normaliser_assert( ! normaliser_has( $out['bytes'], 'EXIF' ), 'An animated WebP kept its EXIF chunk.' );
		$count = new Imagick();
		$count->pingImage( $out['result']['path'] );
		normaliser_assert( 2 === $count->getNumberImages(), 'An upright animated WebP lost its animation.' );
		$count->clear();
		$count->destroy();
	}
	$tagged_turned = normaliser_webp_with_chunks( $animation, [ 'EXIF' . pack( 'V', strlen( "Exif\0\0" . normaliser_tiff( 6 ) ) ) . "Exif\0\0" . normaliser_tiff( 6 ) . ( ( strlen( "Exif\0\0" . normaliser_tiff( 6 ) ) & 1 ) ? "\0" : '' ) ], 0x08 );
	$out = normaliser_run( $dir, 'animated-webp-turned', $tagged_turned, 'imagick' );
	normaliser_assert( is_array( $out ), 'A turned animated WebP was refused by Imagick.' );
	if ( is_array( $out ) ) {
		normaliser_assert( 20 === $out['result']['width'] && 40 === $out['result']['height'], 'A turned animated WebP has the wrong size.' );
		$count = new Imagick();
		$count->pingImage( $out['result']['path'] );
		normaliser_assert( 2 === $count->getNumberImages(), 'A turned animated WebP lost its animation.' );
		$count->clear();
		$count->destroy();
	}
	// GD cannot turn an animation: it is stored unturned and still animated, with only its orientation from the metadata.
	$gd_animated = normaliser_run( $dir, 'animated-webp-gd', $tagged_turned, 'gd' );
	$gd_exif_at = is_array( $gd_animated ) ? strpos( $gd_animated['bytes'], 'EXIF' ) : false;
	normaliser_assert( is_array( $gd_animated ) && normaliser_has( $gd_animated['bytes'], 'ANIM' ) && false !== $gd_exif_at && 6 === IARF_Media_Image_Normaliser::exif_orientation( substr( $gd_animated['bytes'], $gd_exif_at + 8 ) ) && ! normaliser_has( $gd_animated['bytes'], 'Kitchen window' ), 'GD did not store an animated WebP unturned, still animated, with its orientation and without its description.' );
}

// An animated PNG keeps its animation chunks as they are.
if ( in_array( 'imagick', $engines, true ) ) {
	// Put together here, because ImageMagick needs ffmpeg to write one.
	$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	$control = static fn( int $number ): string => $chunk( 'fcTL', pack( 'N5n2C2', $number, 40, 20, 0, 0, 10, 100, 0, 0 ) );
	$pixels = static fn( string $colour ): string => (string) gzcompress( str_repeat( "\0" . str_repeat( $colour, 40 ), 20 ) );
	$apng = "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'N2C5', 40, 20, 8, 2, 0, 0, 0 ) ) . $chunk( 'acTL', pack( 'N2', 2, 0 ) )
		. $control( 0 ) . $chunk( 'IDAT', $pixels( "\xff\0\0" ) )
		. $control( 1 ) . $chunk( 'fdAT', pack( 'N', 2 ) . $pixels( "\0\0\xff" ) ) . $chunk( 'IEND', '' );
	$out = normaliser_run( $dir, 'apng-upright', $apng, 'auto' );
	normaliser_assert( is_array( $out ) && normaliser_has( $out['bytes'], 'acTL' ) && normaliser_has( $out['bytes'], 'fcTL' ), 'An upright APNG lost its animation.' );
}

// Refusals: a picture that cannot be read is refused, anything that is not a picture is left alone.
$truncated = substr( $upright, 0, strlen( $upright ) - 2 );
$without_end = normaliser_run( $dir, 'truncated-jpeg', $truncated, 'auto' );
normaliser_assert( is_array( $without_end ) && "\xFF\xD9" === substr( (string) file_get_contents( $without_end['result']['path'] ), -2 ), 'A JPEG without its end marker was refused or stored without one.' );
$png_unknown = normaliser_camera_png( normaliser_gd_quadrants(), 1, $icc );
$png_unknown = substr( $png_unknown, 0, 8 + 8 + 13 + 4 ) . normaliser_png_chunk( 'ZZZZ', 'not a standard chunk' ) . substr( $png_unknown, 8 + 8 + 13 + 4 );
normaliser_assert( is_wp_error( normaliser_run( $dir, 'png-unknown-critical', $png_unknown, 'auto' ) ), 'A PNG with an unknown critical chunk was not refused.' );
$video = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";
normaliser_assert( null === normaliser_run( $dir, 'not-a-picture', $video, 'auto' ), 'A file that is not a picture was handled as one.' );

// Never overwrite: a destination that exists is left as it was.
$existing = $dir . '/existing.out';
file_put_contents( $existing, 'keep me' );
$source = $dir . '/existing.src';
file_put_contents( $source, $upright );
$refused = IARF_Media_Image_Normaliser::normalise( $source, $existing, 'auto' );
normaliser_assert( is_wp_error( $refused ) && 'keep me' === file_get_contents( $existing ), 'An existing file was overwritten.' );

// The orientation of a stored picture, big-endian as well as little-endian.
normaliser_assert( 8 === IARF_Media_Image_Normaliser::exif_orientation( 'MM' . "\0*" . pack( 'N', 8 ) . pack( 'n', 1 ) . pack( 'nnN', 0x0112, 3, 1 ) . pack( 'n', 8 ) . "\0\0" ), 'A big-endian orientation was not read.' );
normaliser_assert( 1 === IARF_Media_Image_Normaliser::exif_orientation( 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 0 ) ), 'A block without an orientation was not read as upright.' );

foreach ( glob( $dir . '/*' ) ?: [] as $file ) {
	unlink( $file );
}
rmdir( $dir );

if ( $GLOBALS['normaliser_failures'] !== [] ) {
	foreach ( $GLOBALS['normaliser_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Media image normaliser (' . implode( ', ', $engines ) . '): ' . $GLOBALS['normaliser_checks'] . " checks passed.\n";
