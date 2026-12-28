<?php

declare(strict_types=1);

// Pictures the normaliser must still store: a JPEG whose end marker is missing or whose structure has stray
// bytes, a 48 megapixel photo that GD cannot turn (stored with its orientation in a minimal EXIF block), an
// animation that cannot be turned here, a WebP colour profile of odd length, and repeated normalisation.
// The real normaliser runs on real encoder output; the WordPress functions it calls are small stand-ins.

define( 'ABSPATH', __DIR__ . '/' );
define( 'NORMALISER_SRGB', '/usr/share/color/icc/colord/sRGB.icc' );

$GLOBALS['limits_failures'] = [];
$GLOBALS['limits_checks'] = 0;

function normaliser_assert( bool $condition, string $message ): void {
	$GLOBALS['limits_checks']++;
	if ( ! $condition ) {
		$GLOBALS['limits_failures'][] = $message;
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

function normaliser_icc(): string {
	return is_file( NORMALISER_SRGB ) ? (string) file_get_contents( NORMALISER_SRGB ) : str_repeat( "\x5A", 3000 );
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


/** Runs the normaliser on bytes written to the work folder. Returns its result: an array, a refusal or null. */
function limits_run( string $dir, string $name, string $bytes, string $engine ) {
	$source = $dir . '/' . $name . '.src';
	file_put_contents( $source, $bytes );
	return IARF_Media_Image_Normaliser::normalise( $source, $dir . '/' . $name . '.out', $engine );
}

/** The chunk types of a PNG, in order. */
function limits_png_chunk_types( string $png ): array {
	$types = [];
	for ( $pos = 8; $pos + 8 <= strlen( $png ); ) {
		$types[] = substr( $png, $pos + 4, 4 );
		$pos += 12 + unpack( 'N', substr( $png, $pos, 4 ) )[1];
	}
	return $types;
}

/** The WebP with its VP8X canvas and its VP8 frame header set to a size, so only the header says how big it is. */
function limits_webp_with_size( string $webp, int $width, int $height ): string {
	$vp8x = strpos( $webp, 'VP8X' );
	if ( false !== $vp8x ) {
		$webp = substr_replace( $webp, substr( pack( 'V', $width - 1 ), 0, 3 ) . substr( pack( 'V', $height - 1 ), 0, 3 ), $vp8x + 12, 6 );
	}
	$frame = strpos( $webp, 'VP8 ' );
	if ( false !== $frame ) {
		$webp = substr_replace( $webp, pack( 'v', $width ) . pack( 'v', $height ), $frame + 8 + 6, 4 );
	}
	return $webp;
}

function limits_has( string $bytes, string $needle ): bool {
	return str_contains( $bytes, $needle );
}

/** The data of the first WebP chunk with this id, read with the little-endian length the format uses. */
function limits_webp_chunk( string $webp, string $id ): ?string {
	for ( $pos = 12; $pos + 8 <= strlen( $webp ); ) {
		$chunk = substr( $webp, $pos, 4 );
		$size = unpack( 'V', substr( $webp, $pos + 4, 4 ) )[1];
		if ( $chunk === $id ) {
			return substr( $webp, $pos + 8, $size );
		}
		$pos += 8 + $size + ( $size & 1 );
	}
	return null;
}

$work = sys_get_temp_dir() . '/iarf-normaliser-limits-' . getmypid();
mkdir( $work, 0700, true );
$icc = normaliser_icc();
$camera = normaliser_camera_jpeg( normaliser_gd_quadrants(), 6, $icc );
$full = limits_run( $work, 'full', $camera, 'auto' );
normaliser_assert( is_array( $full ), 'The complete phone photo was refused.' );

// 1. A JPEG whose end marker is missing is stored with one, and comes out as the complete one does.
$cut = limits_run( $work, 'no-end', substr( $camera, 0, -2 ), 'auto' );
normaliser_assert( is_array( $cut ), 'A JPEG without its end marker was refused.' );
if ( is_array( $cut ) && is_array( $full ) ) {
	$cut_bytes = (string) file_get_contents( $cut['path'] );
	normaliser_assert( "\xFF\xD9" === substr( $cut_bytes, -2 ), 'A JPEG without its end marker was stored without one.' );
	normaliser_assert( $cut_bytes === (string) file_get_contents( $full['path'] ), 'A JPEG without its end marker does not come out as the complete one does.' );
}

// Stray bytes before the frame header: the structure cannot be followed, but both libraries read the picture,
// so it is read once more and written again.
$sof = (int) strpos( $camera, "\xFF\xC0" );
$stray = limits_run( $work, 'stray-bytes', substr( $camera, 0, $sof ) . "\0\0" . substr( $camera, $sof ), 'auto' );
normaliser_assert( is_array( $stray ), 'A JPEG with stray bytes before a marker was refused.' );
if ( is_array( $stray ) && is_array( $full ) ) {
	$stray_bytes = (string) file_get_contents( $stray['path'] );
	normaliser_assert( 20 === $stray['width'] && 40 === $stray['height'], 'A JPEG with stray bytes was not stored upright.' );
	normaliser_assert( normaliser_quadrants( $stray_bytes ) === normaliser_quadrants( (string) file_get_contents( $full['path'] ) ), 'A JPEG with stray bytes does not come out as the same picture.' );
	normaliser_assert( ! limits_has( $stray_bytes, 'Kitchen window' ) && ! limits_has( $stray_bytes, "Exif\0\0" ), 'A JPEG with stray bytes kept its metadata.' );
}

// 1. Bytes that no library reads are still refused.
normaliser_assert( is_wp_error( limits_run( $work, 'stray-after-header', substr( $camera, 0, 2 ) . "\0\0" . substr( $camera, 2 ), 'auto' ) ), 'A JPEG with stray bytes that no library reads was not refused.' );
normaliser_assert( is_wp_error( limits_run( $work, 'no-picture', "\xFF\xD8\xFF" . str_repeat( "\x5A", 300 ), 'auto' ) ), 'A JPEG that no library reads was not refused.' );

// 2 and 3. A 48 megapixel phone photo is beyond GD's limit. The limit is read from the header before any pixel is
// decoded, so the picture is stored without its metadata and with its orientation in a minimal EXIF block. The
// memory limit is set below what decoding it would need, so a decode would stop the run.
$huge_picture = imagecreate( 8000, 6000 );
imagefilledrectangle( $huge_picture, 0, 0, 7999, 5999, imagecolorallocate( $huge_picture, 200, 30, 30 ) );
$huge_source = $work . '/huge.src';
file_put_contents( $huge_source, normaliser_camera_jpeg( $huge_picture, 6, $icc ) );
unset( $huge_picture );
ini_set( 'memory_limit', '96M' );
$huge = IARF_Media_Image_Normaliser::normalise( $huge_source, $work . '/huge.out', 'gd' );
ini_set( 'memory_limit', '256M' );
normaliser_assert( is_array( $huge ), 'A 48 megapixel phone photo was refused instead of stored.' );
if ( is_array( $huge ) ) {
	$huge_bytes = (string) file_get_contents( $huge['path'] );
	normaliser_assert( 8000 === $huge['width'] && 6000 === $huge['height'], 'The 48 megapixel photo was not stored at its stored size.' );
	normaliser_assert( 6 === IARF_Media_Image_Normaliser::stored_orientation( $huge['path'] ), 'The 48 megapixel photo lost the orientation that shows it upright.' );
	normaliser_assert( 1 === substr_count( $huge_bytes, "Exif\0\0" ) && ! limits_has( $huge_bytes, 'Kitchen window' ), 'The 48 megapixel photo kept more than its orientation.' );
}

// 2. A 48 megapixel PNG cannot be turned here: it is stored stripped and unturned.
$huge_png_picture = imagecreate( 8000, 6000 );
imagefilledrectangle( $huge_png_picture, 0, 0, 7999, 5999, imagecolorallocate( $huge_png_picture, 30, 200, 30 ) );
$huge_png = normaliser_camera_png( $huge_png_picture, 6, $icc );
unset( $huge_png_picture );
$huge_png_out = limits_run( $work, 'huge-png', $huge_png, 'gd' );
normaliser_assert( is_array( $huge_png_out ), 'A 48 megapixel PNG was refused instead of stored.' );
if ( is_array( $huge_png_out ) ) {
	$png_bytes = (string) file_get_contents( $huge_png_out['path'] );
	normaliser_assert( 8000 === $huge_png_out['width'] && 6000 === $huge_png_out['height'], 'The 48 megapixel PNG was not stored at its stored size.' );
	$png_types = limits_png_chunk_types( $png_bytes );
	normaliser_assert( 6 === IARF_Media_Image_Normaliser::stored_orientation( $huge_png_out['path'] ), 'The 48 megapixel PNG lost the orientation that shows it upright.' );
	normaliser_assert( 1 === count( array_keys( $png_types, 'eXIf', true ) ) && ! in_array( 'tEXt', $png_types, true ) && ! limits_has( $png_bytes, 'Kitchen window' ), 'The 48 megapixel PNG kept more than its orientation.' );
}

// 2. A 48 megapixel WebP cannot be turned here either. Its headers say it is that size, so it is refused by size
// before any pixel is decoded, and it is stored with its orientation in an EXIF chunk and nothing else.
$webp_small = imagecreatetruecolor( 40, 30 );
imagefilledrectangle( $webp_small, 0, 0, 39, 29, imagecolorallocate( $webp_small, 90, 90, 200 ) );
$huge_webp = limits_webp_with_size( normaliser_camera_webp( $webp_small, 6, $icc ), 8000, 6000 );
unset( $webp_small );
$huge_webp_out = limits_run( $work, 'huge-webp', $huge_webp, 'gd' );
normaliser_assert( is_array( $huge_webp_out ), 'A 48 megapixel WebP was refused instead of stored.' );
if ( is_array( $huge_webp_out ) ) {
	$webp_bytes = (string) file_get_contents( $huge_webp_out['path'] );
	normaliser_assert( 6 === IARF_Media_Image_Normaliser::stored_orientation( $huge_webp_out['path'] ), 'The 48 megapixel WebP lost the orientation that shows it upright.' );
	normaliser_assert( null !== limits_webp_chunk( $webp_bytes, 'EXIF' ) && ! limits_has( $webp_bytes, 'Kitchen window' ) && ! limits_has( $webp_bytes, 'Lisbon' ), 'The 48 megapixel WebP kept more than its orientation.' );
}

// 2. An animation that cannot be turned by GD is stored unturned and still animated.
if ( class_exists( 'Imagick' ) ) {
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
	$exif = "Exif\0\0" . normaliser_tiff( 6 );
	$tagged = normaliser_webp_with_chunks( $animation, [ 'EXIF' . pack( 'V', strlen( $exif ) ) . $exif . ( strlen( $exif ) & 1 ? "\0" : '' ) ], 0x08 );
	$animated = limits_run( $work, 'animated-gd', $tagged, 'gd' );
	normaliser_assert( is_array( $animated ), 'An animation that GD cannot turn was refused instead of stored.' );
	if ( is_array( $animated ) ) {
		$animated_bytes = (string) file_get_contents( $animated['path'] );
		normaliser_assert( limits_has( $animated_bytes, 'ANIM' ) && 6 === IARF_Media_Image_Normaliser::stored_orientation( $animated['path'] ) && ! limits_has( $animated_bytes, 'Kitchen window' ), 'The stored animation lost its animation or its orientation, or kept its description.' );
		normaliser_assert( 40 === $animated['width'] && 20 === $animated['height'], 'The stored animation was not kept at its stored size.' );
	}
}

// 5. A WebP colour profile of odd length keeps exactly its own bytes, the pad byte left out.
$odd_profile = str_repeat( "\x5A\x3C", 1500 ) . "\x7E";
$odd = limits_run( $work, 'odd-profile', normaliser_camera_webp( normaliser_gd_quadrants(), 6, $odd_profile ), 'gd' );
normaliser_assert( is_array( $odd ), 'A WebP with an odd-sized colour profile was refused.' );
if ( is_array( $odd ) ) {
	normaliser_assert( $odd_profile === limits_webp_chunk( (string) file_get_contents( $odd['path'] ), 'ICCP' ), 'A WebP colour profile of odd length was not kept as it is.' );
	normaliser_assert( 20 === $odd['width'] && 40 === $odd['height'], 'A WebP with an odd-sized colour profile was not stored upright.' );
}

// 2. Over Imagick's own width limit (1200 pixels here), the turn fails: the picture is stored upright in a minimal EXIF block, not refused.
// The limit is set for this one picture and restored at once.
if ( class_exists( 'Imagick' ) ) {
	$previous_width = Imagick::getResourceLimit( Imagick::RESOURCETYPE_WIDTH );
	Imagick::setResourceLimit( Imagick::RESOURCETYPE_WIDTH, 1200 );
	$wide = imagecreatetruecolor( 1500, 1000 );
	imagefilledrectangle( $wide, 0, 0, 1499, 999, imagecolorallocate( $wide, 90, 90, 200 ) );
	$over_limit = limits_run( $work, 'imagick-limit', normaliser_camera_jpeg( $wide, 6, $icc ), 'imagick' );
	Imagick::setResourceLimit( Imagick::RESOURCETYPE_WIDTH, $previous_width );
	normaliser_assert( is_array( $over_limit ), 'A picture over Imagick\'s limit was refused instead of stored.' );
	if ( is_array( $over_limit ) ) {
		$over_bytes = (string) file_get_contents( $over_limit['path'] );
		normaliser_assert( 1500 === $over_limit['width'] && 1000 === $over_limit['height'], 'The picture over Imagick\'s limit was not stored at its stored size.' );
		normaliser_assert( 6 === IARF_Media_Image_Normaliser::stored_orientation( $over_limit['path'] ) && ! limits_has( $over_bytes, 'Kitchen window' ), 'The picture over Imagick\'s limit did not keep only its orientation.' );
	}
}

// 6. The same turned picture gives the same bytes every time, and a stored copy normalised again does not change.
$webp_camera = normaliser_camera_webp( normaliser_gd_quadrants(), 6, $icc );
foreach ( [ 'auto', 'gd' ] as $engine ) {
	foreach ( [ 'jpeg' => $camera, 'webp' => $webp_camera ] as $name => $source_bytes ) {
		$first = limits_run( $work, "repeat-1-$name-$engine", $source_bytes, $engine );
		$second = limits_run( $work, "repeat-2-$name-$engine", $source_bytes, $engine );
		normaliser_assert( is_array( $first ) && is_array( $second ), "A turned $name could not be normalised twice ($engine)." );
		if ( is_array( $first ) && is_array( $second ) ) {
			normaliser_assert( hash_file( 'sha256', $first['path'] ) === hash_file( 'sha256', $second['path'] ), "The same turned $name gave different bytes on a second run ($engine)." );
			$again = limits_run( $work, "repeat-3-$name-$engine", (string) file_get_contents( $first['path'] ), $engine );
			normaliser_assert( is_array( $again ) && hash_file( 'sha256', $again['path'] ) === hash_file( 'sha256', $first['path'] ), "A stored $name changed when it was normalised again ($engine)." );
		}
	}
}

foreach ( glob( $work . '/*' ) ?: [] as $entry ) {
	unlink( $entry );
}
rmdir( $work );

if ( $GLOBALS['limits_failures'] !== [] ) {
	foreach ( $GLOBALS['limits_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Media image normaliser limits: ' . $GLOBALS['limits_checks'] . " checks passed.\n";
