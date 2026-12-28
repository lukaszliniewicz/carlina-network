<?php

declare(strict_types=1);

// Every stored picture is measured from its header before anything decodes it. The real limits class reads small
// pictures that GD writes, and the headers of pictures too large to make. The real ingest service refuses an
// oversized picture before it copies it anywhere: its storage stand-ins record any call, and there must be none.

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_data(): mixed {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function _wp_image_editor_choose( $args = [] ) {
	unset( $args );
	return $GLOBALS['picture_limit_editor'] ?? 'WP_Image_Editor_GD';
}

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	unset( $accepted_args );
	$GLOBALS['picture_limit_hooks'][] = [ $hook, $callback, $priority ];
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	unset( $args );
	return array_key_exists( $hook, $GLOBALS['picture_limit_filters'] ?? [] ) ? $GLOBALS['picture_limit_filters'][ $hook ] : $value;
}

function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}

function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_file_name( $value ): string {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $value ) );
}

function sanitize_mime_type( $value ): string {
	return trim( (string) $value );
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function wp_delete_file( $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
}

function wp_parse_args( $args, $defaults = [] ): array {
	return array_merge( $defaults, is_array( $args ) ? $args : [] );
}

/** Storage stand-ins: the ingest service must refuse before any of them is used, so every call is recorded. */
final class IARF_Media_Attachment_Bridge {
	public static function __callStatic( string $name, array $arguments ) {
		$GLOBALS['picture_limit_storage_calls'][] = 'IARF_Media_Attachment_Bridge::' . $name;
		return new WP_Error( 'storage_stub_called', 'The storage stand-in was used.' );
	}
}

final class IARF_Media_Registry {
	public static function __callStatic( string $name, array $arguments ) {
		$GLOBALS['picture_limit_storage_calls'][] = 'IARF_Media_Registry::' . $name;
		return new WP_Error( 'storage_stub_called', 'The storage stand-in was used.' );
	}
}

final class IARF_Media_Storage_Manager {
	public static function __callStatic( string $name, array $arguments ) {
		$GLOBALS['picture_limit_storage_calls'][] = 'IARF_Media_Storage_Manager::' . $name;
		return new WP_Error( 'storage_stub_called', 'The storage stand-in was used.' );
	}
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-media-image-normaliser.php';
require_once $services . 'class-network-media-image-helper.php';
require_once $services . 'class-media-picture-limits.php';
require_once $services . 'class-protected-media-ingest-service.php';

$GLOBALS['picture_limit_storage_calls'] = [];
$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$directory = sys_get_temp_dir() . '/iarf-picture-limits-' . bin2hex( random_bytes( 6 ) );
mkdir( $directory, 0700 );
$write = static function ( string $name, string $bytes ) use ( $directory ): string {
	$path = $directory . '/' . $name;
	file_put_contents( $path, $bytes );
	return $path;
};

/** A PNG whose header states the size. It has no picture data, so nothing can be decoded from it. */
$png_header = static function ( int $width, int $height ): string {
	$ihdr = 'IHDR' . pack( 'N', $width ) . pack( 'N', $height ) . "\x08\x02\x00\x00\x00";
	return "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . $ihdr . pack( 'N', crc32( $ihdr ) );
};

/** A GIF of $frames frames, each $width by $height, with a one-byte image each. */
$gif = static function ( int $width, int $height, int $frames ): string {
	$bytes = 'GIF89a' . pack( 'v', $width ) . pack( 'v', $height ) . "\x00\x00\x00";
	for ( $i = 0; $i < $frames; $i++ ) {
		$bytes .= "\x2C" . pack( 'v', 0 ) . pack( 'v', 0 ) . pack( 'v', $width ) . pack( 'v', $height ) . "\x00" . "\x02" . "\x02\x4C\x01" . "\x00";
	}
	return $bytes . "\x3B";
};

// 1. Pictures within the limits are measured from the header.
$gd = imagecreatetruecolor( 40, 30 );
ob_start();
imagepng( $gd );
$small_png = $write( 'small.png', (string) ob_get_clean() );
imagedestroy( $gd );
$measured = IARF_Media_Picture_Limits::inspect( $small_png );
$check( is_array( $measured ) && 40 === $measured['width'] && 30 === $measured['height'] && 1 === $measured['frames'] && 'image/png' === $measured['mime'], 'a small PNG must be measured as 40 by 30, one frame' );

$check( is_array( IARF_Media_Picture_Limits::inspect( $write( 'edge-side.png', $png_header( 12000, 3333 ) ) ) ), 'a picture exactly at the side limit within the pixel limit must be accepted' );

// 2. A side over 12,000 pixels, and a picture over the still limit, are refused with their code and data.
$refused = IARF_Media_Picture_Limits::inspect( $write( 'wide.png', $png_header( 12001, 1 ) ) );
$check( is_wp_error( $refused ) && 'image_import_dimensions_exceeded' === $refused->get_error_code(), 'a picture 12,001 pixels wide must be refused with the dimensions code' );
if ( is_wp_error( $refused ) ) {
	$data = $refused->get_error_data();
	$check( 413 === ( $data['status'] ?? null ), 'the refusal must carry the status 413' );
	$check( 12001 === ( $data['params']['width'] ?? null ) && 12000 === ( $data['params']['maximum_dimension'] ?? null ), 'the refusal must name the width and the maximum in data.params' );
	$check( str_contains( $refused->get_error_message(), 'smaller picture' ), 'the refusal must ask for a smaller picture' );
}
// The still limit is 80 million where ImageMagick decodes, and 40 million where PHP decodes with GD. Each case sets the
// cwebp path and the WordPress editor for WebP, as a server would, so each converter state is tested.
$set_converter = static function ( string $cwebp, string $editor ): void {
	( new ReflectionProperty( IARF_Network_Media_Image_Helper::class, 'cwebp_path' ) )->setValue( null, $cwebp );
	$GLOBALS['picture_limit_editor'] = $editor;
};
$still = static fn( string $name, int $width, int $height ) => IARF_Media_Picture_Limits::inspect( $write( $name, $png_header( $width, $height ) ) );
$imagick = IARF_Media_Image_Normaliser::imagick_available();

// No cwebp and WordPress converts with GD: PHP decodes with GD, so 40 million, whether or not ImageMagick is loaded.
$set_converter( '', 'WP_Image_Editor_GD' );
$gd_still = $still( 'still-60m-gd.png', 8000, 7500 );
$check( is_wp_error( $gd_still ) && 'image_import_dimensions_exceeded' === $gd_still->get_error_code(), 'where PHP decodes with GD, a still of 60 million pixels must be refused' );
$check( is_wp_error( $gd_still ) && 40000000 === ( $gd_still->get_error_data()['params']['maximum_pixels'] ?? null ), 'where PHP decodes with GD, the refusal must name the 40 million limit in data.params' );
$check( is_wp_error( $still( 'phone-gd.png', 8160, 6120 ) ), 'where PHP decodes with GD, a 50-megapixel phone picture must be refused' );
$check( is_array( $still( 'within-gd.png', 8000, 5000 ) ), 'where PHP decodes with GD, a still of exactly 40 million pixels must be accepted' );

// WordPress converts with ImageMagick: the still limit is 80 million where ImageMagick is loaded to decode.
$set_converter( '', 'WP_Image_Editor_Imagick' );
$check( $imagick === is_array( $still( 'phone.png', 8160, 6120 ) ), 'a 50-megapixel phone picture (8,160 by 6,120) must be accepted only where ImageMagick is loaded' );
$check( $imagick === is_array( $still( 'still-60m.png', 8000, 7500 ) ), 'a still of 60 million pixels must be accepted only where ImageMagick is loaded' );
$over = $still( 'over-limit.png', 12000, 6667 );
$check( is_wp_error( $over ) && 'image_import_dimensions_exceeded' === $over->get_error_code(), 'a still of 80,004,000 pixels must be refused although each side is within the limit' );
$nine = $still( 'nine.png', 12000, 9000 );
$check( is_wp_error( $nine ) && 'This picture is too large for this server to process. Please choose a smaller picture.' === $nine->get_error_message(), 'a 12,000 by 9,000 picture must be refused with the sentence that asks for a smaller picture' );
$check( is_wp_error( $nine ) && ( $imagick ? 80000000 : 40000000 ) === ( $nine->get_error_data()['params']['maximum_pixels'] ?? null ), 'the refusal must name the still limit that applies in data.params' );

// cwebp converts but only encodes, so PHP still decodes with GD where ImageMagick is not loaded.
$set_converter( '/usr/bin/cwebp', 'WP_Image_Editor_GD' );
$check( $imagick === is_array( $still( 'cwebp-60m.png', 8000, 7500 ) ), 'where cwebp converts, a still of 60 million pixels must be accepted only where ImageMagick is loaded' );
$set_converter( '', 'WP_Image_Editor_GD' );

// 3. Animations are counted from the header, and their expanded size is checked against 40 million.
$check( is_wp_error( IARF_Media_Picture_Limits::inspect( $write( 'long.gif', $gif( 1, 1, 101 ) ) ) ), 'an animation of 101 frames must be refused' );
$long = IARF_Media_Picture_Limits::inspect( $write( 'hundred.gif', $gif( 1, 1, 100 ) ) );
$check( is_array( $long ) && 100 === $long['frames'], 'an animation of 100 frames must be accepted and counted' );
$expanded = IARF_Media_Picture_Limits::inspect( $write( 'expanded.gif', $gif( 4000, 5001, 2 ) ) );
$check( is_wp_error( $expanded ) && 'image_import_animation_expansion_exceeded' === $expanded->get_error_code(), 'two frames of 20,004,000 pixels must be refused as an expanded animation' );
if ( is_wp_error( $expanded ) ) {
	$check( 40008000 === ( $expanded->get_error_data()['params']['expanded_pixels'] ?? null ), 'the expanded animation refusal must name its expanded pixels' );
}
$check( is_array( IARF_Media_Picture_Limits::inspect( $write( 'within.gif', $gif( 4000, 4999, 2 ) ) ) ), 'two frames of 19,996,000 pixels must be accepted' );

// An animation's expanded size is held to 40 million on its own, and a still is never expanded.
$forty_one = IARF_Media_Picture_Limits::inspect( $write( 'forty-one.gif', $gif( 1000, 1000, 41 ) ) );
$check( is_wp_error( $forty_one ) && 'image_import_animation_expansion_exceeded' === $forty_one->get_error_code(), 'an animation of 1,000 by 1,000 with 41 frames must be refused as an expanded animation' );
$check( is_wp_error( $forty_one ) && 41000000 === ( $forty_one->get_error_data()['params']['expanded_pixels'] ?? null ), 'the refusal of 41 frames must name its 41 million expanded pixels' );
$check( is_array( IARF_Media_Picture_Limits::inspect( $write( 'forty.gif', $gif( 1000, 1000, 40 ) ) ) ), 'an animation of exactly 40 million expanded pixels must be accepted' );
$GLOBALS['picture_limit_filters']['iarf_image_import_max_expanded_pixels'] = 50000000;
$raised = IARF_Media_Picture_Limits::inspect( $write( 'raised.gif', $gif( 1000, 1000, 41 ) ) );
unset( $GLOBALS['picture_limit_filters']['iarf_image_import_max_expanded_pixels'] );
$check( is_array( $raised ), 'the expanded-pixel filter must still be able to raise the animation limit' );

// 4. A file that is not a picture cannot be checked, so it is refused rather than decoded.
$unreadable = IARF_Media_Picture_Limits::inspect( $write( 'text.png', 'not a picture at all' ) );
$check( is_wp_error( $unreadable ) && 'image_import_invalid_content' === $unreadable->get_error_code(), 'bytes with a picture name and no picture header must be refused' );

// 5. A JPEG whose size reader stops at a bad segment is still measured by its frame header, as the normaliser
// measures it. The limits must not refuse a picture that can be read.
$frame = "\xFF\xC0" . pack( 'n', 17 ) . "\x08" . pack( 'n', 30 ) . pack( 'n', 40 ) . "\x03" . "\x01\x22\x00" . "\x02\x11\x01" . "\x03\x11\x01";
$bad_segment = IARF_Media_Picture_Limits::inspect( $write( 'bad-segment.jpg', "\xFF\xD8" . "\xFF\xE0" . "\xFF\xFF" . 'junk' . $frame . "\xFF\xD9" ) );
$check( is_array( $bad_segment ) && 40 === $bad_segment['width'] && 30 === $bad_segment['height'], 'a JPEG whose size reader stops at a bad segment must be measured as 40 by 30 from its frame header' );

// 6. The real ingest service refuses an oversized picture before it stores anything.
$ingested = IARF_Protected_Media_Ingest_Service::ingest_file( $write( 'huge-ingest.png', $png_header( 12001, 1 ) ), [
	'filename'  => 'huge.png',
	'mime_type' => 'image/png',
	'owner_user_id' => 7,
] );
$check( is_wp_error( $ingested ) && 'image_import_dimensions_exceeded' === $ingested->get_error_code(), 'ingest must refuse a picture over the size limits with its code' );
$check( [] === $GLOBALS['picture_limit_storage_calls'], 'ingest must refuse the picture before any storage is used, but it called: ' . implode( ', ', $GLOBALS['picture_limit_storage_calls'] ) );

// 7. ImageMagick runs an animation under the memory and map limits, and the limits it replaces are put back.
if ( class_exists( 'Imagick' ) ) {
	$before = [ (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MEMORY ), (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MAP ) ];
	$previous = IARF_Media_Picture_Limits::apply_imagick_limits();
	$check( 536870912 === (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MEMORY ) && 1073741824 === (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MAP ), 'the decode must run under a 512 MiB memory and a 1 GiB map limit' );
	IARF_Media_Picture_Limits::restore_imagick_limits( $previous );
	$check( $before === [ (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MEMORY ), (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_MAP ) ], 'the ImageMagick limits must be put back after the decode' );
} else {
	echo "Imagick is not installed, so its limits are not checked.\n";
}

// 8. A photo over the limits is refused before WordPress stores it, with the sentence in its upload error. The REST
// route then answers with the refusal itself, in place of BuddyPress's wrapped message. Other faults pass as before.
$avatar_file = static fn( string $name, string $bytes, int $error = 0 ): array => [ 'name' => $name, 'type' => 'image/png', 'size' => strlen( $bytes ), 'error' => $error, 'tmp_name' => $write( $name, $bytes ) ];
$avatar_big = IARF_Media_Picture_Limits::refuse_avatar_upload( $avatar_file( 'big-photo.png', $png_header( 12001, 1 ) ) );
$check( 'This picture is too large for this server to process. Please choose a smaller picture.' === ( $avatar_big['error'] ?? null ), 'a photo over the dimension limit must be refused in its upload error with the sentence' );
$bp_error = new WP_Error( 'bp_rest_attachments_group_avatar_upload_error', 'Upload failed! Error was: Sorry, that file cannot be used.', [ 'status' => 500, 'reason' => 'upload_error' ] );
$answer = IARF_Media_Picture_Limits::avatar_refusal_response( $bp_error );
$check( $answer instanceof WP_Error && 'image_import_dimensions_exceeded' === $answer->get_error_code() && 'This picture is too large for this server to process. Please choose a smaller picture.' === $answer->get_error_message() && 413 === ( $answer->get_error_data()['status'] ?? null ), 'the avatar route must answer a refused photo with the refusal itself, status 413' );
$avatar_big = IARF_Media_Picture_Limits::refuse_avatar_upload( $avatar_file( 'big-photo.png', $png_header( 12001, 1 ) ) );
$other = new WP_Error( 'rest_forbidden', 'Not allowed.' );
$check( $other === IARF_Media_Picture_Limits::avatar_refusal_response( $other ), 'an error from another route must pass through unchanged' );
$check( 0 === ( IARF_Media_Picture_Limits::refuse_avatar_upload( $avatar_file( 'small-photo.png', $png_header( 40, 30 ) ) )['error'] ?? null ), 'a photo within the limits must be left as WordPress has it' );
$check( 0 === ( IARF_Media_Picture_Limits::refuse_avatar_upload( $avatar_file( 'not-a-picture.png', 'not a picture at all' ) )['error'] ?? null ), 'a file that is not a picture must be left for BuddyPress and WordPress to report as before' );
$check( 2 === ( IARF_Media_Picture_Limits::refuse_avatar_upload( $avatar_file( 'typed.png', $png_header( 12001, 1 ), 2 ) )['error'] ?? null ), 'a file that already has an error must keep it' );
IARF_Media_Picture_Limits::register_hooks();
$hooked = array_column( $GLOBALS['picture_limit_hooks'], 0 );
$check( in_array( 'bp_avatar_upload_prefilter', $hooked, true ) && in_array( 'rest_request_after_callbacks', $hooked, true ), 'the picture limits must be wired to the avatar prefilter and to the REST route' );

foreach ( glob( $directory . '/*' ) ?: [] as $file ) {
	unlink( $file );
}
rmdir( $directory );

if ( $failures ) {
	fwrite( STDERR, "Media picture size limits test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Media picture size limits test passed ({$checks} checks).\n";
