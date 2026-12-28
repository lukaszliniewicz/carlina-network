<?php

declare(strict_types=1);

// A picture made for the Network's private folders is closed to other accounts: its file is 0600, whichever
// encoder wrote it. The real derivative service builds the profile over a real PNG, with cwebp when it is
// installed and the image-editor fallback otherwise. The umask is 0022 so that a file left as it was made shows.

define( 'ABSPATH', __DIR__ . '/' );
umask( 0022 );

$GLOBALS['profile_mode_failures'] = [];
$GLOBALS['profile_mode_checks'] = 0;

function profile_mode_assert( bool $condition, string $message ): void {
	$GLOBALS['profile_mode_checks']++;
	if ( ! $condition ) {
		$GLOBALS['profile_mode_failures'][] = $message;
	}
}

final class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}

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

function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

function wp_delete_file( $file ): bool {
	if ( is_file( $file ) ) {
		unlink( $file );
	}
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}

/** The image editor WordPress uses when cwebp is not there: it fits a picture into a box and saves it. */
final class Profile_Mode_Test_Editor {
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
	return new Profile_Mode_Test_Editor( (string) $path );
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services';
require_once $plugin . '/class-media-private-folder.php';
require_once $plugin . '/class-media-storage-manager.php';
require_once $plugin . '/class-media-derivative-service.php';
require_once $plugin . '/class-media-image-normaliser.php';
require_once $plugin . '/class-network-media-svg-helper.php';
require_once $plugin . '/class-network-media-image-helper.php';

$base = sys_get_temp_dir() . '/iarf-profile-mode-' . bin2hex( random_bytes( 4 ) );
mkdir( $base, 0700, true );

$source = $base . '/source.png';
$picture = imagecreatetruecolor( 40, 20 );
imagefilledrectangle( $picture, 0, 0, 39, 19, imagecolorallocate( $picture, 200, 40, 40 ) );
imagepng( $picture, $source );

$dir = $base . '/attachment-5';
mkdir( $dir, 0700, true );

$built = ( new ReflectionMethod( IARF_Media_Derivative_Service::class, 'build_profile' ) )->invokeArgs(
	null,
	[ 5, [ 'path' => $source, 'mime' => 'image/png' ], 'thumb', [ 'width' => 20, 'height' => 20, 'quality' => 82, 'crop' => false ], $dir ]
);

profile_mode_assert( is_array( $built ) && ! empty( $built['path'] ) && is_file( $built['path'] ), 'the thumbnail could not be made' );
if ( is_array( $built ) && ! empty( $built['path'] ) && is_file( $built['path'] ) ) {
	$mode = fileperms( $built['path'] ) & 0777;
	profile_mode_assert( 0600 === $mode, sprintf( 'the thumbnail file is %04o, not 0600', $mode ) );
}

$remove = static function ( string $path ) use ( &$remove ): void {
	if ( is_file( $path ) || is_link( $path ) ) {
		@unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) ?: [] as $item ) {
		if ( '.' !== $item && '..' !== $item ) {
			$remove( $path . '/' . $item );
		}
	}
	@rmdir( $path );
};
$remove( $base );

if ( $GLOBALS['profile_mode_failures'] ) {
	fwrite( STDERR, 'Media profile file mode test failed: ' . implode( '; ', $GLOBALS['profile_mode_failures'] ) . "\n" );
	exit( 1 );
}
echo "Media profile file mode test passed ({$GLOBALS['profile_mode_checks']} checks).\n";
