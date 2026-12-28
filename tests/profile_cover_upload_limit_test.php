<?php
/** A cover picture that PHP refused for its size is reported as too large, not as the wrong file type. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'MB_IN_BYTES', 1048576 );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

final class WP_REST_Request implements ArrayAccess {
	/** @param array<string, string> $headers */
	public function __construct( private array $params, private array $files = [], private array $headers = [] ) {}
	public function get_header( string $name ): ?string { return $this->headers[ $name ] ?? null; }
	public function get_file_params(): array { return $this->files; }
	public function offsetExists( mixed $key ): bool { return array_key_exists( $key, $this->params ); }
	public function offsetGet( mixed $key ): mixed { return $this->params[ $key ] ?? null; }
	public function offsetSet( mixed $key, mixed $value ): void { $this->params[ $key ] = $value; }
	public function offsetUnset( mixed $key ): void { unset( $this->params[ $key ] ); }
}

$GLOBALS['cover_limit_max_upload'] = 2 * MB_IN_BYTES;

function __( string $text, string $domain = 'default' ): string { return $text; }
function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }
function wp_max_upload_size(): int { return $GLOBALS['cover_limit_max_upload']; }
function size_format( int $bytes ): string { return intdiv( $bytes, MB_IN_BYTES ) . ' MB'; }
function wp_convert_hr_to_bytes( string $value ): int {
	$value = strtolower( trim( $value ) );
	$number = (int) $value;
	return match ( substr( $value, -1 ) ) {
		'g' => $number * 1024 ** 3,
		'm' => $number * 1024 ** 2,
		'k' => $number * 1024,
		default => $number,
	};
}

function cover_limit_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-cover-image.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-cover.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-profile-cover-picture-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-profile-cover-controller.php';

$refused_by_php = static fn( int $error ): array => [ 'tmp_name' => '', 'name' => 'holiday.jpg', 'type' => 'image/jpeg', 'size' => 0, 'error' => $error ];

// PHP refused the file for its size: the message names the server's limit when that is the smaller one.
$refused = IARF_Profile_Cover_Picture_Service::upload( 7, $refused_by_php( UPLOAD_ERR_INI_SIZE ), 50, 50 );
cover_limit_assert( $refused instanceof WP_Error, 'A picture refused for its size is an error.' );
cover_limit_assert( 'profile_cover_too_large' === $refused->get_error_code(), 'A picture refused for its size is reported as too large, not as the wrong type.' );
cover_limit_assert( 'Choose a picture no larger than 2 MB.' === $refused->get_error_message(), 'The message names the server limit: ' . $refused->get_error_message() );

// The Network's own 10 MB limit applies where the server allows more.
$GLOBALS['cover_limit_max_upload'] = 64 * MB_IN_BYTES;
$capped = IARF_Profile_Cover_Picture_Service::upload( 7, $refused_by_php( UPLOAD_ERR_FORM_SIZE ), 50, 50 );
cover_limit_assert( 'Choose a picture no larger than 10 MB.' === $capped->get_error_message(), 'The message names the smaller of the two limits: ' . $capped->get_error_message() );

// Other upload faults keep the file-type message.
$other = IARF_Profile_Cover_Picture_Service::upload( 7, $refused_by_php( UPLOAD_ERR_PARTIAL ), 50, 50 );
cover_limit_assert( 'profile_cover_missing' === $other->get_error_code(), 'A partial upload keeps its own message.' );

// PHP empties a request over post_max_size: no file and no fields arrive, only the length of the body.
$GLOBALS['cover_limit_max_upload'] = 2 * MB_IN_BYTES;
$post_limit = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
$controller = new IARF_Profile_Cover_Controller();
if ( $post_limit > 0 ) {
	$oversized = new WP_REST_Request( [ 'id' => 7 ], [], [ 'content-length' => (string) ( $post_limit + 1 ) ] );
	$response = $controller->upload_picture( $oversized );
	cover_limit_assert( $response instanceof WP_Error && 'profile_cover_too_large' === $response->get_error_code(), 'A request over post_max_size is reported as too large.' );
	cover_limit_assert( 'Choose a picture no larger than 2 MB.' === $response->get_error_message(), 'The request limit message names the server limit.' );
} else {
	echo "post_max_size is unlimited on this PHP; the request check does not apply.\n";
}

// A small request without a file keeps the file-type message.
$small = new WP_REST_Request( [ 'id' => 7 ], [], [ 'content-length' => '120' ] );
$missing = $controller->upload_picture( $small );
cover_limit_assert( $missing instanceof WP_Error && 'profile_cover_missing' === $missing->get_error_code(), 'A small request without a file keeps the file-type message.' );

echo "Profile cover upload limit tests passed.\n";
