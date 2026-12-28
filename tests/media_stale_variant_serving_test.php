<?php

declare(strict_types=1);

// A picture made under an older profile schema keeps answering with the variants on disk while the new ones are
// made. The display payload and the delivery route both serve them; a missing variant is refused as it was before;
// a picture that is failed or has no stored variants is unchanged. The real derivative service runs against a real
// JPEG and real variant files. The route ends its response with readfile() and exit, so a successful delivery is
// checked in a child process that sends the bytes to a file.

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'IARF_NETWORK_MEDIA_VISIBILITY_META', '_iarf_network_media_visibility' );

const STALE_ATTACHMENT = 42;
const STALE_PROFILES = [
	'thumbnail' => [ 150, 100 ],
	'medium'    => [ 300, 200 ],
	'large'     => [ 1024, 683 ],
	'card'      => [ 600, 400 ],
	'email'     => [ 600, 400 ],
];

$GLOBALS['stale_meta'] = [];
$GLOBALS['stale_scheduled'] = [];
$GLOBALS['stale_source'] = '';
$GLOBALS['stale_checks'] = 0;
$GLOBALS['stale_failures'] = [];

class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_REST_Request implements ArrayAccess {
	public function __construct( private array $params ) {}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}

	public function offsetExists( mixed $offset ): bool {
		return isset( $this->params[ $offset ] );
	}

	public function offsetGet( mixed $offset ): mixed {
		return $this->params[ $offset ] ?? null;
	}

	public function offsetSet( mixed $offset, mixed $value ): void {
		$this->params[ $offset ] = $value;
	}

	public function offsetUnset( mixed $offset ): void {
		unset( $this->params[ $offset ] );
	}
}

class IARF_Media_Registry {
	public static function get_object_by_attachment_id( $id ) {
		return null;
	}

	public static function get_object_by_uuid( $uuid ) {
		return null;
	}

	public static function get_references( $id ) {
		return [];
	}
}

class IARF_Media_Storage_Manager {
	public static function driver( $driver ) {
		throw new RuntimeException( 'The canonical store must not be read for a picture with its source file.' );
	}
}

class IARF_Media_Job_Dispatcher {
	public static function has_media_derivative( $attachment_id ) {
		return false;
	}

	public static function schedule_media_derivative( $attachment_id, $reason, $delay = 0, $attempt = 0 ) {
		$GLOBALS['stale_scheduled'][] = [ (int) $attachment_id, (string) $reason ];
		return true;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function get_post_type( $id ): string {
	return 'attachment';
}

function get_post_meta( $id, $key, $single = false ) {
	return $GLOBALS['stale_meta'][ (int) $id ][ $key ] ?? '';
}

function update_post_meta( $id, $key, $value ): bool {
	$GLOBALS['stale_meta'][ (int) $id ][ $key ] = $value;
	return true;
}

function delete_post_meta( $id, $key ): bool {
	unset( $GLOBALS['stale_meta'][ (int) $id ][ $key ] );
	return true;
}

function get_post_mime_type( $id ): string {
	return 'image/jpeg';
}

function get_attached_file( $id ): string {
	return $GLOBALS['stale_source'];
}

function get_post_field( $field, $id ) {
	return 9;
}

function wp_attachment_is_image( $id ): bool {
	return true;
}

function wp_get_attachment_url( $id ): string {
	return 'https://example.test/uploads/source.jpg';
}

function wp_delete_file( $file ): void {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
}

function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ): string {
	return trim( (string) $value );
}

function sanitize_mime_type( $value ): string {
	return (string) $value;
}

function absint( $value ): int {
	return abs( (int) $value );
}

function rest_url( $path ): string {
	return 'https://example.test/wp-json/' . $path;
}

function esc_url_raw( $url ): string {
	return (string) $url;
}

function wp_salt( $scheme = 'auth' ): string {
	return 'test-session-secret';
}

function apply_filters( $hook, $value, ...$args ) {
	return $value;
}

function add_query_arg( $args, $value, $url = null ) {
	if ( ! is_array( $args ) ) {
		$args = [ $args => $value ];
		$value = $url;
	}
	return $value . ( str_contains( $value, '?' ) ? '&' : '?' ) . http_build_query( $args );
}

function get_current_user_id(): int {
	return 0;
}

function wp_validate_auth_cookie( $cookie, $scheme ) {
	return false;
}

function nocache_headers(): void {}

function user_can( $user_id, $capability ): bool {
	return false;
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-network-media-image-helper.php';
require_once $services . 'class-network-media-svg-helper.php';
require_once $services . 'class-media-url-signer.php';
require_once $services . 'class-media-access-policy.php';
require_once $services . 'class-media-delivery-service.php';
require_once $services . 'class-media-derivative-service.php';

function stale_check( bool $condition, string $message ): void {
	$GLOBALS['stale_checks']++;
	if ( ! $condition ) {
		$GLOBALS['stale_failures'][] = $message;
	}
}

/** The source picture and the five variants, written once by the parent process. */
function stale_fixture( string $dir ): void {
	$source = imagecreatetruecolor( 40, 20 );
	imagefilledrectangle( $source, 0, 0, 39, 19, imagecolorallocate( $source, 200, 40, 40 ) );
	imagejpeg( $source, $dir . '/source.jpg', 90 );
	foreach ( array_keys( STALE_PROFILES ) as $profile ) {
		file_put_contents( $dir . '/' . $profile . '.webp', 'old-' . $profile . '-variant' );
	}
}

/**
 * The picture's metadata as an older schema left it: a registry fingerprinted with profile schema 4, every variant
 * present unless it has been removed, and the given status.
 */
function stale_setup( string $dir, string $meta_status ): void {
	$source = $dir . '/source.jpg';
	$profiles = [];
	foreach ( STALE_PROFILES as $profile => [ $width, $height ] ) {
		$path = $dir . '/' . $profile . '.webp';
		$profiles[ $profile ] = [
			'path'      => $path,
			'width'     => $width,
			'height'    => $height,
			'mime_type' => 'image/webp',
			'bytes'     => is_file( $path ) ? (int) filesize( $path ) : 0,
		];
	}
	$GLOBALS['stale_source'] = $source;
	$GLOBALS['stale_scheduled'] = [];
	$GLOBALS['stale_meta'] = [
		STALE_ATTACHMENT => [
			'_iarf_app_media'                                       => '1',
			IARF_NETWORK_MEDIA_VISIBILITY_META                      => 'public',
			IARF_Media_Derivative_Service::META_STATUS              => $meta_status,
			IARF_Media_Derivative_Service::META_REGISTRY            => [
				'fingerprint' => md5( IARF_Network_Media_Image_Helper::build_fingerprint( $source ) . '|profile-schema:4' ),
				'profiles'    => $profiles,
			],
			IARF_Media_Derivative_Service::META_UPDATED             => 1,
		],
	];
}

function stale_serve( string $profile ) {
	return IARF_Media_Derivative_Service::serve_derivative_route( new WP_REST_Request( [ 'id' => STALE_ATTACHMENT, 'profile' => $profile ] ) );
}

// The child process: the route either sends the bytes and exits, or returns a refusal, which is a failure here.
if ( ( $argv[1] ?? '' ) === '--deliver' ) {
	stale_setup( (string) $argv[2], 'ready' );
	$response = stale_serve( 'thumbnail' );
	fwrite( STDERR, 'refused: ' . ( $response instanceof WP_Error ? $response->code : 'unexpected' ) . "\n" );
	exit( 3 );
}

$dir = sys_get_temp_dir() . '/iarf-stale-variants-' . getmypid();
mkdir( $dir, 0700, true );
stale_fixture( $dir );

// A stale picture answers with the variants on disk and queues the new ones, as it did before for nothing else.
stale_setup( $dir, 'ready' );
$audit = IARF_Media_Derivative_Service::get_audit_payload( STALE_ATTACHMENT );
stale_check( 'stale' === $audit['status'], 'A picture made under the old schema is not reported as stale (' . $audit['status'] . ').' );
$display = IARF_Media_Derivative_Service::get_display_payload( STALE_ATTACHMENT );
stale_check( array_keys( STALE_PROFILES ) === array_keys( $display['profiles'] ), 'A stale picture does not answer with every variant on disk.' );
stale_check( 'ready' === $display['status'], 'A stale picture with variants on disk is not reported with them.' );
stale_check( 'thumbnail.webp' === ( $display['profiles']['thumbnail']['file'] ?? '' ) && strlen( 'old-thumbnail-variant' ) === ( $display['profiles']['thumbnail']['filesize'] ?? 0 ), 'The stale thumbnail is not described by the file on disk.' );
stale_check( [ [ STALE_ATTACHMENT, 'stale_profile_schema' ] ] === $GLOBALS['stale_scheduled'], 'A stale picture is not queued for its new variants.' );

// Queued (the state once the new variants are scheduled) keeps the same answer and does not queue again.
stale_setup( $dir, 'queued' );
$audit = IARF_Media_Derivative_Service::get_audit_payload( STALE_ATTACHMENT );
stale_check( 'queued' === $audit['status'], 'A picture waiting for its new variants is not reported as queued (' . $audit['status'] . ').' );
$display = IARF_Media_Derivative_Service::get_display_payload( STALE_ATTACHMENT );
stale_check( array_keys( STALE_PROFILES ) === array_keys( $display['profiles'] ), 'A queued picture does not answer with the variants on disk.' );
stale_check( [] === $GLOBALS['stale_scheduled'], 'A queued picture is queued again by a page view.' );

// A picture whose new variants could not be made keeps the ones it has, and is not queued by a page view.
stale_setup( $dir, 'failed' );
$display = IARF_Media_Derivative_Service::get_display_payload( STALE_ATTACHMENT );
stale_check( array_keys( STALE_PROFILES ) === array_keys( $display['profiles'] ), 'A picture that could not be made again loses the variants on disk.' );
stale_check( [] === $GLOBALS['stale_scheduled'], 'A failed picture is queued again by a page view.' );

// A variant that is missing is left out of the answer and refused by the route, as it was before.
unlink( $dir . '/card.webp' );
stale_setup( $dir, 'ready' );
$display = IARF_Media_Derivative_Service::get_display_payload( STALE_ATTACHMENT );
stale_check( [ 'thumbnail', 'medium', 'large', 'email' ] === array_keys( $display['profiles'] ), 'A missing variant of a stale picture is served or the others are dropped.' );
$response = stale_serve( 'card' );
stale_check( $response instanceof WP_Error && 'derivative_not_ready' === $response->code && 503 === $response->data['status'], 'A missing variant of a stale picture is not refused as before (' . ( $response instanceof WP_Error ? $response->code : 'no refusal' ) . ').' );
file_put_contents( $dir . '/card.webp', 'old-card-variant' );

// A profile the picture never made is refused, and so is a failed picture's variant that is not on disk.
stale_setup( $dir, 'ready' );
$response = stale_serve( 'poster' );
stale_check( $response instanceof WP_Error && 'derivative_not_ready' === $response->code && 503 === $response->data['status'], 'A profile the picture never made is not refused.' );
unlink( $dir . '/card.webp' );
stale_setup( $dir, 'failed' );
$response = stale_serve( 'card' );
stale_check( $response instanceof WP_Error && 'derivative_not_ready' === $response->code, 'A failed picture answers with a variant that is not on disk.' );
file_put_contents( $dir . '/card.webp', 'old-card-variant' );

// The route sends the stored thumbnail of a stale picture.
$delivered = $dir . '/delivered.bin';
$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --deliver ' . escapeshellarg( $dir )
	. ' > ' . escapeshellarg( $delivered ) . ' 2> ' . escapeshellarg( $dir . '/deliver.err' );
exec( $command, $unused, $code );
stale_check( 0 === $code && 'old-thumbnail-variant' === (string) @file_get_contents( $delivered ), 'The delivery route did not send the stored thumbnail of a stale picture (exit ' . $code . ').' );

foreach ( glob( $dir . '/*' ) ?: [] as $entry ) {
	unlink( $entry );
}
rmdir( $dir );

if ( $GLOBALS['stale_failures'] !== [] ) {
	foreach ( $GLOBALS['stale_failures'] as $failure ) {
		fwrite( STDERR, 'FAIL: ' . $failure . PHP_EOL );
	}
	exit( 1 );
}

echo 'Media stale variant serving: ' . $GLOBALS['stale_checks'] . " checks passed.\n";
