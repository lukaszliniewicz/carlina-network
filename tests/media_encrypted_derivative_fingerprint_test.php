<?php

declare(strict_types=1);

// An original kept encrypted is decrypted to a new temporary file at every read. Its fingerprint used that file's
// name, so the derivatives were never recognised as current and the picture was queued again at every view. The
// audit must name the same fingerprint for the same stored original however often it is read, a different one when
// the stored original changes, and the fingerprint a local original always had. The real derivative service runs on
// real images; only the registry lookup and the encrypted driver are stand-ins.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['fp_checks'] = 0;
$GLOBALS['fp_failures'] = [];
$GLOBALS['fp_meta'] = [];
$GLOBALS['fp_object'] = null;
$GLOBALS['fp_path'] = '';
$GLOBALS['fp_stored'] = '';

class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $thing ): bool { return $thing instanceof WP_Error; }
function get_attached_file( $attachment_id ) { return $GLOBALS['fp_path']; }
function get_post_mime_type( $attachment_id ) { return 'image/jpeg'; }
function get_post_type( $attachment_id ) { return 'attachment'; }
function wp_attachment_is_image( $attachment_id ) { return true; }
function wp_delete_file( $file ) { if ( is_file( $file ) ) { unlink( $file ); } }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function get_post_meta( $attachment_id, $key, $single = false ) {
	$value = $GLOBALS['fp_meta'][ $attachment_id ][ $key ] ?? '';
	return $single ? $value : [ $value ];
}
function update_post_meta( $attachment_id, $key, $value ) { $GLOBALS['fp_meta'][ $attachment_id ][ $key ] = $value; return true; }
function delete_post_meta( $attachment_id, $key ) { unset( $GLOBALS['fp_meta'][ $attachment_id ][ $key ] ); return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( ...$args ): void {}
function add_action( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function get_option( $name, $default = false ) { return $default; }

/** The registry knows the encrypted original by its record, as the plugin's registry does. */
class IARF_Media_Registry {
	public static function get_object_by_attachment_id( $attachment_id ) { return $GLOBALS['fp_object']; }
}

/** Nothing is queued in this test, so every audit is about the fingerprint alone. */
class IARF_Media_Job_Dispatcher {
	public static function has_media_derivative( $attachment_id ): bool { return false; }
}

class IARF_Media_Storage_Manager {
	public static function driver( $name ) { return new Fp_Encrypted_Driver(); }
}

/** Each read decrypts the stored original to a new temporary file, as the encrypted driver does. */
final class Fp_Encrypted_Driver {
	public function materialize( $storage_key ) {
		$copy = tempnam( sys_get_temp_dir(), 'fp' );
		copy( $GLOBALS['fp_stored'], $copy );
		return [ 'path' => $copy, 'cleanup' => true ];
	}
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-network-media-image-helper.php';
require_once $services . 'class-network-media-svg-helper.php';
require_once $services . 'class-media-derivative-service.php';

function fp_check( bool $condition, string $message ): void {
	$GLOBALS['fp_checks']++;
	if ( ! $condition ) {
		$GLOBALS['fp_failures'][] = $message;
	}
}

function fp_picture( string $path, int $red ): void {
	$image = imagecreatetruecolor( 40, 20 );
	imagefilledrectangle( $image, 0, 0, 39, 19, imagecolorallocate( $image, $red, 40, 40 ) );
	imagejpeg( $image, $path, 90 );
}

$dir = sys_get_temp_dir() . '/fp-encrypted-' . bin2hex( random_bytes( 4 ) );
mkdir( $dir );
$stored = $dir . '/stored-original.jpg';
$local = $dir . '/local-original.jpg';
fp_picture( $stored, 200 );
fp_picture( $local, 90 );

$encrypted_id = 42;
$local_id = 43;
// The picture belongs to the Network, as the upload path marks it.
update_post_meta( $encrypted_id, '_iarf_app_media', 1 );
update_post_meta( $local_id, '_iarf_app_media', 1 );

// The original is not in the uploads folder: it is decrypted from the registry at every read.
$GLOBALS['fp_path'] = $dir . '/not-on-disk.jpg';
$GLOBALS['fp_stored'] = $stored;
$GLOBALS['fp_object'] = [
	'state'           => 'ready',
	'storage_driver'  => 'encrypted_local',
	'storage_key'     => 'originals/42',
	'checksum_sha256' => hash_file( 'sha256', $stored ),
	'source_generation' => 1,
];

$first = IARF_Media_Derivative_Service::get_audit_payload( $encrypted_id );
$second = IARF_Media_Derivative_Service::get_audit_payload( $encrypted_id );
fp_check( '' !== $first['fingerprint'], 'the decrypted original is found and fingerprinted' );
fp_check(
	$first['fingerprint'] === $second['fingerprint'],
	'the same stored original has the same fingerprint at every read, so its derivatives can be current'
);

// A new stored original, with a new generation and content, must change the fingerprint.
$replacement = $dir . '/replacement.jpg';
fp_picture( $replacement, 20 );
$GLOBALS['fp_stored'] = $replacement;
$GLOBALS['fp_object']['source_generation'] = 2;
$GLOBALS['fp_object']['checksum_sha256'] = hash_file( 'sha256', $replacement );
$changed = IARF_Media_Derivative_Service::get_audit_payload( $encrypted_id );
fp_check(
	'' !== $changed['fingerprint'] && $changed['fingerprint'] !== $first['fingerprint'],
	'a replaced original gets a new fingerprint, so its derivatives are made again'
);

// A local original keeps the fingerprint it has always had, so existing registries still match.
$GLOBALS['fp_path'] = $local;
$GLOBALS['fp_object'] = null;
$local_audit = IARF_Media_Derivative_Service::get_audit_payload( $local_id );
$expected_local = md5(
	IARF_Network_Media_Image_Helper::build_fingerprint( $local ) . '|profile-schema:'
	. IARF_Media_Derivative_Service::PROFILE_SCHEMA_VERSION
);
fp_check(
	$expected_local === $local_audit['fingerprint'],
	'a local original keeps the fingerprint of its file, as before'
);

array_map( 'unlink', glob( $dir . '/*' ) ?: [] );
rmdir( $dir );

if ( ! empty( $GLOBALS['fp_failures'] ) ) {
	fwrite( STDERR, "Media encrypted derivative fingerprint failed:\n" );
	foreach ( $GLOBALS['fp_failures'] as $failure ) {
		fwrite( STDERR, '- ' . $failure . "\n" );
	}
	exit( 1 );
}

echo 'Media encrypted derivative fingerprint checks passed (' . $GLOBALS['fp_checks'] . " checks).\n";
