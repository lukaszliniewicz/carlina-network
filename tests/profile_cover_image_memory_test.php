<?php
/** A cover picture is refused before it is opened when this request has too little memory to open it. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );
define( 'MB_IN_BYTES', 1048576 );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}

$GLOBALS['cover_memory_raised'] = [];

function __( string $text, string $domain = 'default' ): string { return $text; }
function wp_raise_memory_limit( string $context = 'admin' ): bool {
	$GLOBALS['cover_memory_raised'][] = $context;
	return true;
}
function wp_convert_hr_to_bytes( string $value ): int {
	$value = strtolower( trim( $value ) );
	$bytes = (int) $value;
	if ( str_contains( $value, 'g' ) ) {
		$bytes *= 1073741824;
	} elseif ( str_contains( $value, 'm' ) ) {
		$bytes *= 1048576;
	} elseif ( str_contains( $value, 'k' ) ) {
		$bytes *= 1024;
	}
	return max( $bytes, 0 );
}

function cover_memory_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** A PNG whose header states the size; the picture itself is never decoded by inspect(). */
function cover_memory_png( string $path, int $width, int $height ): void {
	$ihdr = pack( 'NN', $width, $height ) . "\x08\x02\x00\x00\x00";
	file_put_contents( $path, "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . $ihdr . pack( 'N', 0 ) . pack( 'N', 0 ) . 'IEND' . pack( 'N', 0 ) );
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-cover-image.php';

$scratch = sys_get_temp_dir() . '/iarf-cover-memory-' . bin2hex( random_bytes( 6 ) );
mkdir( $scratch, 0700, true );
$large = $scratch . '/large.png';
$modest = $scratch . '/modest.png';
cover_memory_png( $large, 4000, 3000 );
cover_memory_png( $modest, 2000, 2000 );

// With 64 MB, 32 MB is kept free and four bytes per pixel leave room for about eight megapixels.
ini_set( 'memory_limit', '64M' );
$refused = IARF_Profile_Cover_Image::inspect( $large );
cover_memory_assert( $refused instanceof WP_Error, 'A 12 megapixel picture is refused where memory cannot open it.' );
cover_memory_assert( 'profile_cover_pixels' === $refused->get_error_code(), 'The refusal is the picture-size refusal.' );
cover_memory_assert( 1 === preg_match( '/no larger than (\d+) megapixels\./', $refused->get_error_message(), $matches ), 'The message states the megapixels this request can open: ' . $refused->get_error_message() );
cover_memory_assert( (int) $matches[1] >= 7 && (int) $matches[1] <= 9, 'About eight megapixels fit in 64 MB: ' . $refused->get_error_message() );
cover_memory_assert( [ 'image' ] === $GLOBALS['cover_memory_raised'], 'The memory limit is raised for images before it is measured.' );

$accepted = IARF_Profile_Cover_Image::inspect( $modest );
cover_memory_assert( is_array( $accepted ) && 2000 === $accepted['width'], 'A 4 megapixel picture is opened with this memory.' );

// Where PHP has no limit, the type's own cap applies: 12 megapixels is well within it.
ini_set( 'memory_limit', '-1' );
$unlimited = IARF_Profile_Cover_Image::inspect( $large );
cover_memory_assert( is_array( $unlimited ), 'Without a memory limit the type cap decides.' );

foreach ( [ $large, $modest ] as $file ) {
	@unlink( $file );
}
@rmdir( $scratch );

echo "Profile cover memory tests passed.\n";
