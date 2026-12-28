<?php

// An app-media file that has no registry object yet is read by the decision the file route makes, and it cannot
// be copied into the public editorial library. The real importer and derivative service run here; the WordPress
// functions they call are small stand-ins over the attachments below.

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'IARF_NETWORK_MEDIA_VISIBILITY_META', '_iarf_network_media_visibility' );
define( 'IARF_NETWORK_MEDIA_OBJECT_META', '_iarf_network_media_object_id' );
define( 'IARF_NETWORK_MEDIA_GROUP_META', '_iarf_network_media_group_id' );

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

function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}

function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function sanitize_file_name( $value ): string {
	return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $value ) );
}

function sanitize_mime_type( $value ): string {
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

/** The users: 7 owns the attachments and is a member; 8 is another member, who may upload. */
const ACCESS_OWNER = 7;
const ACCESS_OTHER = 8;

$GLOBALS['access_current_user'] = ACCESS_OTHER;
$GLOBALS['access_meta'] = [];
$GLOBALS['access_file'] = [];

function get_current_user_id(): int {
	return (int) $GLOBALS['access_current_user'];
}

function get_post_type( $id ): string {
	return isset( $GLOBALS['access_file'][ (int) $id ] ) ? 'attachment' : '';
}

function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['access_meta'][ (int) $id ][ $key ] ?? '';
}

function get_post_field( $field, $id ) {
	return 'post_author' === $field ? ACCESS_OWNER : '';
}

function get_post_mime_type( $id ): string {
	return 'image/png';
}

function get_attached_file( $id ) {
	return $GLOBALS['access_file'][ (int) $id ] ?? false;
}

function get_the_title( $id ): string {
	return 'Attachment ' . (int) $id;
}

/** Members may upload; only the owner may read an attachment that is not shared. */
function user_can( $user_id, $capability, $object = null ): bool {
	if ( 'upload_files' === $capability ) {
		return true;
	}
	return 'read_post' === $capability && (int) $user_id === ACCESS_OWNER && null !== $object;
}

/** The registry knows no object yet: these attachments were never migrated. */
final class IARF_Media_Registry {
	public static function get_object_by_attachment_id( $attachment_id ) {
		return null;
	}

	public static function get_references( $object_id ): array {
		return [];
	}
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-media-access-policy.php';
require_once $services . 'class-media-derivative-service.php';
require_once $services . 'class-image-import-service.php';

$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

$directory = sys_get_temp_dir() . '/iarf-import-access-' . bin2hex( random_bytes( 6 ) );
mkdir( $directory, 0700 );
$private_file = $directory . '/private.png';
$ordinary_file = $directory . '/ordinary.png';
file_put_contents( $private_file, str_repeat( 'p', 64 ) );
file_put_contents( $ordinary_file, str_repeat( 'o', 64 ) );

// Attachment 501: an app-media upload, private to its owner, with no registry object.
$GLOBALS['access_file'][501] = $private_file;
$GLOBALS['access_meta'][501] = [ '_iarf_app_media' => '1', IARF_NETWORK_MEDIA_VISIBILITY_META => 'user_private' ];
// Attachment 502: an ordinary media library file, which keeps the WordPress rules.
$GLOBALS['access_file'][502] = $ordinary_file;

$importer = new IARF_Image_Import_Service();
$copy = new ReflectionMethod( IARF_Image_Import_Service::class, 'copy_attachment_source' );
$copy->setAccessible( true );
$target = $directory . '/target.bin';
$copy_as = static function ( int $user, int $attachment_id, string $destination ) use ( $importer, $copy, $target ) {
	$GLOBALS['access_current_user'] = $user;
	@unlink( $target );
	return $copy->invoke( $importer, $attachment_id, $target, $user, 1000000, $destination );
};

$other_protected = $copy_as( ACCESS_OTHER, 501, IARF_Image_Import_Service::DESTINATION_PROTECTED );
$check(
	is_wp_error( $other_protected ) && 'rest_forbidden' === $other_protected->get_error_code(),
	'a member who cannot read a private app-media file must not copy it, even though members may upload'
);

$owner_protected = $copy_as( ACCESS_OWNER, 501, IARF_Image_Import_Service::DESTINATION_PROTECTED );
$check( is_array( $owner_protected ) && 'image/png' === $owner_protected['content_type'], 'the owner of an app-media file must be able to copy it' );

$owner_editorial = $copy_as( ACCESS_OWNER, 501, IARF_Image_Import_Service::DESTINATION_EDITORIAL );
$check(
	is_wp_error( $owner_editorial ) && 'image_import_privacy_boundary' === $owner_editorial->get_error_code(),
	'an app-media file must not be copied into the public editorial library, even when it has no registry object'
);

$ordinary = $copy_as( ACCESS_OTHER, 502, IARF_Image_Import_Service::DESTINATION_PROTECTED );
$check( is_array( $ordinary ) && 'image/png' === $ordinary['content_type'], 'an ordinary media library file keeps the WordPress rules: a member who may upload can copy it' );

@unlink( $target );
@unlink( $private_file );
@unlink( $ordinary_file );
rmdir( $directory );

if ( $failures ) {
	fwrite( STDERR, "Image import attachment access test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Image import attachment access test passed ({$checks} checks).\n";
