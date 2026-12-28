<?php

declare(strict_types=1);

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value, ...$args ) {
        unset( $hook, $args );
        return $value;
    }
}
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = '' ) {
        unset( $domain );
        return $text;
    }
}

// A picture that a member sends is stored upright and without its position, whichever way it came in.
// The real protected media ingest and picture normaliser run; the attachment and storage layers are
// stand-ins that record what they are given, so the test sees the bytes that would be kept.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['ingest_failures'] = [];
$GLOBALS['ingest_checks'] = 0;
$GLOBALS['ingest_attachments'] = 0;
$GLOBALS['ingest_stored'] = [];
$GLOBALS['ingest_meta'] = [];
$GLOBALS['ingest_files'] = [];

function ingest_assert( bool $condition, string $message ): void {
	$GLOBALS['ingest_checks']++;
	if ( ! $condition ) {
		$GLOBALS['ingest_failures'][] = $message;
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

function sanitize_text_field( $value ): string {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_textarea_field( $value ): string {
	return trim( strip_tags( (string) $value ) );
}

function sanitize_mime_type( $value ): string {
	return trim( (string) $value );
}

function sanitize_file_name( $value ): string {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $value ) );
}

function wp_parse_args( $args, $defaults = [] ): array {
	return array_merge( (array) $defaults, (array) $args );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function wp_kses_post( $value ): string {
	return (string) $value;
}

function esc_url_raw( $value ): string {
	return (string) $value;
}

function wp_json_encode( $value ): string {
	return (string) json_encode( $value );
}

function wp_delete_file( $file ): bool {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
	return true;
}

function update_post_meta( $id, $key, $value ): bool {
	$GLOBALS['ingest_meta'][ (int) $id ][ $key ] = $value;
	return true;
}

function wp_insert_attachment( $data, $file, $parent = 0, $wp_error = false ) {
	$GLOBALS['ingest_attachments']++;
	$id = 900 + $GLOBALS['ingest_attachments'];
	$GLOBALS['ingest_files'][ $id ] = (string) $file;
	return $id;
}

function wp_update_attachment_metadata( $id, $metadata ): bool {
	$GLOBALS['ingest_meta'][ (int) $id ]['_attachment_metadata'] = $metadata;
	return true;
}

/** The bridge would copy the staged file into canonical storage and read its checksum back. */
final class IARF_Media_Attachment_Bridge {
	public static function register_attachment( $attachment_id ) {
		$path = $GLOBALS['ingest_files'][ (int) $attachment_id ] ?? '';
		$bytes = is_file( $path ) ? (string) file_get_contents( $path ) : '';
		$GLOBALS['ingest_stored'][ (int) $attachment_id ] = $bytes;
		return [ 'id' => 5000 + (int) $attachment_id, 'metadata' => [] ];
	}
}

final class IARF_Media_Registry {
	public static function update_object( $object_id, $fields ) {
		return [ 'id' => (int) $object_id, 'metadata' => [] ];
	}

	public static function upsert_reference( $object_id, $args ): int {
		return 1;
	}
}

final class IARF_Media_Storage_Manager {
	public static function prepare_work_dir( $namespace ) {
		return $GLOBALS['ingest_work'];
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-protected-media-ingest-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';

$work = sys_get_temp_dir() . '/iarf-ingest-' . getmypid();
mkdir( $work, 0700, true );
$GLOBALS['ingest_work'] = $work;

/** A phone photo: 40 by 20 as stored, held upright by orientation 6, with a position and a colour profile. */
function ingest_phone_photo( string $icc ): string {
	$picture = imagecreatetruecolor( 40, 20 );
	imagefilledrectangle( $picture, 0, 0, 19, 19, imagecolorallocate( $picture, 230, 20, 20 ) );
	imagefilledrectangle( $picture, 20, 0, 39, 19, imagecolorallocate( $picture, 20, 30, 230 ) );
	ob_start();
	imagejpeg( $picture, null, 90 );
	$jpeg = (string) ob_get_clean();
	$tiff = 'II' . pack( 'v', 42 ) . pack( 'V', 8 ) . pack( 'v', 2 )
		. pack( 'vvVv', 0x0112, 3, 1, 6 ) . "\0\0"
		. pack( 'vvVV', 0x8825, 4, 1, 8 + 2 + 24 + 4 )
		. pack( 'V', 0 )
		. pack( 'v', 1 ) . pack( 'vvV', 0x0001, 2, 2 ) . "N\0\0\0" . pack( 'V', 0 );
	$exif = "\xFF\xE1" . pack( 'n', 2 + 6 + strlen( $tiff ) ) . "Exif\0\0" . $tiff;
	$profile = "\xFF\xE2" . pack( 'n', 2 + 12 + 2 + strlen( $icc ) ) . "ICC_PROFILE\0\x01\x01" . $icc;
	$jfif_end = 2 + 2 + unpack( 'n', substr( $jpeg, 4, 2 ) )[1];
	return substr( $jpeg, 0, $jfif_end ) . $exif . $profile . substr( $jpeg, $jfif_end );
}

function ingest_source( string $name, string $bytes ): string {
	$path = $GLOBALS['ingest_work'] . '/' . $name;
	file_put_contents( $path, $bytes );
	return $path;
}

$icc = is_file( '/usr/share/color/icc/colord/sRGB.icc' ) ? (string) file_get_contents( '/usr/share/color/icc/colord/sRGB.icc' ) : str_repeat( "\x5A", 3000 );
$photo = ingest_phone_photo( $icc );
ingest_assert( str_contains( $photo, 'II' . pack( 'v', 42 ) ) && str_contains( $photo, 'ICC_PROFILE' ), 'The test photo does not carry its position and profile.' );

// A phone photo sent to a group: it is stored upright, without its position, with its profile, sized as stored.
$ingested = IARF_Protected_Media_Ingest_Service::ingest_file( ingest_source( 'photo.jpg', $photo ), [
	'filename'  => 'photo.jpg',
	'mime_type' => 'image/jpeg',
	'width'     => 40,
	'height'    => 20,
	'owner_user_id' => 7,
] );
ingest_assert( is_array( $ingested ), 'A phone photo was refused by ingest: ' . ( is_array( $ingested ) ? '' : $ingested->get_error_message() ) );
if ( is_array( $ingested ) ) {
	$attachment = (int) $ingested['attachment_id'];
	$stored = $GLOBALS['ingest_stored'][ $attachment ] ?? '';
	ingest_assert( ! str_contains( $stored, "Exif\0\0" ), 'The stored photo kept its position block.' );
	ingest_assert( str_contains( $stored, "ICC_PROFILE\0" ), 'The stored photo lost its colour profile.' );
	ingest_assert( hash( 'sha256', $stored ) === $ingested['checksum_sha256'] && strlen( $stored ) === (int) $ingested['bytes'], 'The checksum and size returned are not those of the stored photo.' );
	$size = getimagesizefromstring( $stored );
	ingest_assert( 20 === (int) $size[0] && 40 === (int) $size[1], 'The stored photo is not upright.' );
	$meta = $GLOBALS['ingest_meta'][ $attachment ]['_attachment_metadata'] ?? [];
	ingest_assert( 20 === (int) ( $meta['width'] ?? 0 ) && 40 === (int) ( $meta['height'] ?? 0 ), 'The attachment records the unturned size.' );
}

// A caller's checksum is still checked against the file it sent, before anything is stored.
$wrong = ingest_source( 'wrong.jpg', $photo );
$before = $GLOBALS['ingest_attachments'];
$refused = IARF_Protected_Media_Ingest_Service::ingest_file( $wrong, [
	'filename'  => 'wrong.jpg',
	'mime_type' => 'image/jpeg',
	'checksum_sha256' => str_repeat( 'a', 64 ),
] );
ingest_assert( is_wp_error( $refused ) && $before === $GLOBALS['ingest_attachments'], 'A picture with the wrong checksum was stored.' );

// A picture missing only its end marker is stored with one, as browsers show it.
$no_end = ingest_source( 'no-end.jpg', substr( $photo, 0, strlen( $photo ) - 2 ) );
$no_end_stored = IARF_Protected_Media_Ingest_Service::ingest_file( $no_end, [ 'filename' => 'no-end.jpg', 'mime_type' => 'image/jpeg' ] );
ingest_assert( is_array( $no_end_stored ) && "\xFF\xD9" === substr( (string) $GLOBALS['ingest_stored'][ (int) $no_end_stored['attachment_id'] ], -2 ), 'A picture without its end marker was refused or stored without one.' );

// A picture that cannot be read at all is refused, and nothing is stored for it.
$truncated = ingest_source( 'truncated.jpg', substr( $photo, 0, 300 ) );
$before = $GLOBALS['ingest_attachments'];
$refused = IARF_Protected_Media_Ingest_Service::ingest_file( $truncated, [
	'filename'  => 'truncated.jpg',
	'mime_type' => 'image/jpeg',
] );
ingest_assert( is_wp_error( $refused ) && $before === $GLOBALS['ingest_attachments'], 'A picture that cannot be read was stored.' );

// A document is not a picture: it is stored exactly as it was sent.
$document = "%PDF-1.4\n% not a picture, with a note the author wrote\n";
$stored_document = ingest_source( 'note.pdf', $document );
$ingested = IARF_Protected_Media_Ingest_Service::ingest_file( $stored_document, [
	'filename'  => 'note.pdf',
	'mime_type' => 'application/pdf',
] );
ingest_assert( is_array( $ingested ) && hash( 'sha256', $document ) === $ingested['checksum_sha256'] && strlen( $document ) === (int) $ingested['bytes'], 'A document was changed on the way in.' );

foreach ( array_merge( glob( $work . '/*' ) ?: [], glob( $work . '/.[!.]*' ) ?: [] ) as $file ) {
	unlink( $file );
}
rmdir( $work );

if ( $GLOBALS['ingest_failures'] !== [] ) {
	foreach ( $GLOBALS['ingest_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Media picture ingest: ' . $GLOBALS['ingest_checks'] . " checks passed.\n";
