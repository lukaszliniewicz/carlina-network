<?php
/** Profile covers: drawings, a member's own picture, its storage, privacy and refusals. */

declare( strict_types = 1 );

$scratch = sys_get_temp_dir() . '/iarf-profile-cover-' . bin2hex( random_bytes( 6 ) );
mkdir( $scratch . '/public/wordpress', 0700, true );
mkdir( $scratch . '/public/wp-content', 0700, true );
mkdir( $scratch . '/private', 0700, true );
mkdir( $scratch . '/work', 0700, true );
define( 'ABSPATH', $scratch . '/public/wordpress/' );
function iarf_network_name(): string { return 'IARF Network'; }
define( 'WP_CONTENT_DIR', $scratch . '/public/wp-content' );
define( 'IARF_NETWORK_MEDIA_WORK_DIR', $scratch . '/work' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
final class WP_REST_Response {
	public function __construct( public mixed $data ) {}
	public function get_data(): mixed { return $this->data; }
	public function set_data( mixed $data ): void { $this->data = $data; }
}
final class WP_REST_Request implements ArrayAccess {
	public function __construct( private array $params, private array $files = [] ) {}
	public function offsetExists( mixed $key ): bool { return array_key_exists( $key, $this->params ); }
	public function offsetGet( mixed $key ): mixed { return $this->params[ $key ] ?? null; }
	public function offsetSet( mixed $key, mixed $value ): void { $this->params[ $key ] = $value; }
	public function offsetUnset( mixed $key ): void { unset( $this->params[ $key ] ); }
	public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
	public function get_file_params(): array { return $this->files; }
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

$GLOBALS['cover_users'] = [
	7 => 'approved',
	8 => 'approved',
	9 => 'pending',
	10 => 'suspended',
	11 => 'approved',
	12 => 'approved',
];
$GLOBALS['cover_admins'] = [ 12 => true ];
$GLOBALS['cover_meta'] = [];
$GLOBALS['cover_meta_writable'] = true;
$GLOBALS['cover_meta_delete_fail'] = false;
$GLOBALS['cover_fresh_meta'] = [];
$GLOBALS['cover_meanwhile'] = null;
$GLOBALS['cover_viewer'] = 7;
$GLOBALS['cover_routes'] = [];
$GLOBALS['cover_rate_limited'] = false;
$GLOBALS['cover_rate_calls'] = [];
$GLOBALS['cover_storage_drivers'] = [];

function __( string $text, string $domain ): string { return $text; }
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( mixed $data ): WP_REST_Response { return new WP_REST_Response( $data ); }
function register_rest_route( string $namespace, string $path, array $route ): void {
	$GLOBALS['cover_routes'][ $path ][ $route['methods'] ] = $route;
}
function get_current_user_id(): int { return $GLOBALS['cover_viewer']; }
function iarf_user_is_approved( int $user_id ): bool { return ( $GLOBALS['cover_users'][ $user_id ] ?? 'deleted' ) === 'approved'; }
function iarf_user_is_site_administrator( int $user_id ): bool { return ! empty( $GLOBALS['cover_admins'][ $user_id ] ); }
function user_can( int $user_id, string $capability ): bool { return 'manage_options' === $capability && ! empty( $GLOBALS['cover_admins'][ $user_id ] ); }
function get_userdata( int $user_id ): object|false {
	$state = $GLOBALS['cover_users'][ $user_id ] ?? 'deleted';
	return 'deleted' === $state ? false : (object) [ 'ID' => $user_id ];
}
function get_user_meta( int $user_id, string $key, bool $single = true ): mixed { return $GLOBALS['cover_meta'][ $user_id ][ $key ] ?? ''; }
function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	if ( ! $GLOBALS['cover_meta_writable'] ) return false;
	if ( isset( $GLOBALS['cover_meta'][ $user_id ][ $key ] ) && $GLOBALS['cover_meta'][ $user_id ][ $key ] === $value ) return false;
	$GLOBALS['cover_meta'][ $user_id ][ $key ] = $value;
	return true;
}
function delete_user_meta( int $user_id, string $key ): bool {
	if ( $GLOBALS['cover_meta_delete_fail'] ) return false;
	if ( ! isset( $GLOBALS['cover_meta'][ $user_id ][ $key ] ) ) return false;
	unset( $GLOBALS['cover_meta'][ $user_id ][ $key ] );
	return true;
}
function wp_cache_delete( int $user_id, string $group ): bool {
	$GLOBALS['cover_fresh_meta'][] = [ $user_id, $group ];
	if ( null !== $GLOBALS['cover_meanwhile'] ) ( $GLOBALS['cover_meanwhile'] )();
	return true;
}
function iarf_rate_limit_current_user( string $bucket, int $limit, int $window ): bool|WP_Error {
	$GLOBALS['cover_rate_calls'][] = [ $bucket, $limit, $window ];
	return $GLOBALS['cover_rate_limited'] ? new WP_Error( 'rate_limited', 'Too many requests. Please try again shortly.', [ 'status' => 429 ] ) : false;
}
function sanitize_key( string $value ): string { return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ); }
function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
function sanitize_textarea_field( string $value ): string { return trim( strip_tags( $value ) ); }
function sanitize_file_name( string $value ): string { return (string) preg_replace( '/[^A-Za-z0-9._-]/', '-', $value ); }
function sanitize_mime_type( string $value ): string { return $value; }
function wp_json_encode( mixed $value ): string|false { return json_encode( $value ); }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	unset( $args );
	return 'iarf_network_media_storage_drivers' === $hook ? $GLOBALS['cover_storage_drivers'] : $value;
}
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): void {}
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function untrailingslashit( string $value ): string { return rtrim( $value, '/\\' ); }
function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function wp_mkdir_p( string $path ): bool { return is_dir( $path ) || mkdir( $path, 0700, true ); }
function wp_upload_dir(): array { return [ 'basedir' => WP_CONTENT_DIR . '/uploads' ]; }
function get_temp_dir(): string { return sys_get_temp_dir() . '/'; }
function get_option( string $key, mixed $default = false ): mixed { return $default; }
function update_option( string $key, mixed $value, bool $autoload = true ): bool { return true; }
function get_current_blog_id(): int { return 1; }
function wp_parse_args( array $args, array $defaults = [] ): array { return array_merge( $defaults, $args ); }
function wp_generate_uuid4(): string {
	$hex = bin2hex( random_bytes( 16 ) );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-4' . substr( $hex, 13, 3 ) . '-8' . substr( $hex, 17, 3 ) . '-' . substr( $hex, 20, 12 );
}
function wp_salt( string $scheme = 'auth' ): string { return 'cover-test-salt'; }
function esc_url_raw( string $url ): string { return $url; }
function rest_url( string $path = '' ): string { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
function add_query_arg( array $args, string $url ): string { return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ); }
function wp_validate_auth_cookie( string $cookie = '', string $scheme = '' ): int { return 0; }

final class Profile_Cover_Test_Wpdb {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public int $insert_id = 0;
	public int $object_seq = 0;
	public int $variant_seq = 0;
	public int $reference_seq = 0;
	public array $objects = [];
	public array $variants = [];
	public array $references = [];
	public array $lock_events = [];
	public bool $fail_lock = false;
	public bool $fail_reads = false;

	public function esc_like( string $value ): string { return $value; }
	public function prepare( string $query, mixed ...$args ): array { return [ 'query' => $query, 'args' => $args ]; }
	public function get_var( mixed $prepared ): mixed {
		if ( ! is_array( $prepared ) ) return null;
		$sql = (string) $prepared['query'];
		$args = (array) $prepared['args'];
		if ( str_contains( $sql, 'GET_LOCK' ) ) {
			$this->lock_events[] = 'acquire:' . (string) $args[0];
			return $this->fail_lock ? '0' : '1';
		}
		if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
			$this->lock_events[] = 'release:' . (string) $args[0];
			return '1';
		}
		if ( str_contains( $sql, 'wp_iarf_media_variants' ) && str_contains( $sql, 'SELECT id' ) ) {
			foreach ( $this->variants as $variant ) {
				if ( (int) $variant['object_id'] === (int) $args[0] && $variant['profile'] === $args[1] ) return $variant['id'];
			}
			return null;
		}
		return null;
	}
	public function get_row( mixed $prepared ): mixed {
		$sql = (string) ( $prepared['query'] ?? '' );
		$args = (array) ( $prepared['args'] ?? [] );
		if ( str_contains( $sql, 'FROM wp_iarf_media_objects' ) ) {
			foreach ( $this->objects as $object ) {
				if ( str_contains( $sql, 'WHERE uuid = %s' ) && $object['uuid'] === $args[0] ) return $object;
				if ( str_contains( $sql, 'WHERE id = %d' ) && (int) $object['id'] === (int) $args[0] ) return $object;
				if ( str_contains( $sql, 'WHERE legacy_attachment_id = %d' ) && (int) $object['legacy_attachment_id'] === (int) $args[0] ) return $object;
			}
			return null;
		}
		if ( str_contains( $sql, 'FROM wp_iarf_media_variants' ) ) {
			foreach ( $this->variants as $variant ) {
				if ( (int) $variant['object_id'] === (int) $args[0] && $variant['profile'] === $args[1] ) return $variant;
			}
			return null;
		}
		if ( str_contains( $sql, 'FROM wp_iarf_media_references' ) ) {
			foreach ( $this->references as $reference ) {
				if ( str_contains( $sql, 'WHERE object_id = %d AND reference_type = %s' ) ) {
					if ( (int) $reference['object_id'] === (int) $args[0]
						&& $reference['reference_type'] === $args[1]
						&& (int) $reference['reference_id'] === (int) $args[2]
						&& (int) $reference['reference_sub_id'] === (int) $args[3]
						&& $reference['role'] === $args[4]
					) return $reference;
				}
			}
			return null;
		}
		return null;
	}
	public function get_results( mixed $prepared ): array {
		$sql = (string) ( $prepared['query'] ?? '' );
		$args = (array) ( $prepared['args'] ?? [] );
		if ( str_contains( $sql, 'FROM wp_iarf_media_references' ) && str_contains( $sql, 'WHERE object_id = %d' ) ) {
			return array_values( array_filter( $this->references, static fn( array $reference ): bool => (int) $reference['object_id'] === (int) $args[0] ) );
		}
		if ( str_contains( $sql, 'SELECT storage_driver, storage_key FROM wp_iarf_media_objects' ) ) {
			// As in WordPress, a failed query answers with an empty list and leaves its error behind.
			$this->last_error = $this->fail_reads ? 'read failed' : '';
			if ( $this->fail_reads ) return [];
			$rows = array_merge(
				array_filter( $this->objects, static fn( array $row ): bool => (int) $row['id'] === (int) $args[0] ),
				array_filter( $this->variants, static fn( array $row ): bool => (int) $row['object_id'] === (int) $args[1] )
			);
			$files = array_map( static fn( array $row ): array => [ 'storage_driver' => $row['storage_driver'] ?? '', 'storage_key' => $row['storage_key'] ?? '' ], $rows );
			return array_values( array_filter( $files, static fn( array $file ): bool => '' !== $file['storage_key'] ) );
		}
		return [];
	}
	public function get_col( mixed $prepared ): array {
		$args = (array) ( $prepared['args'] ?? [] );
		$this->last_error = $this->fail_reads ? 'read failed' : '';
		if ( $this->fail_reads ) return [];
		return array_column( array_filter( $this->objects, static fn( array $row ): bool => (int) $row['owner_user_id'] === (int) $args[0] && in_array( $row['kind'], array_slice( $args, 1 ), true ) ), 'id' );
	}
	public function insert( string $table, array $data ): int {
		$this->insert_id = 0;
		if ( 'wp_iarf_media_objects' === $table ) {
			$data['id'] = ++$this->object_seq;
			$data['created_at'] = '2026-12-23 10:00:00';
			$data['updated_at'] = '2026-12-23 10:00:00';
			$this->objects[ $data['id'] ] = $data;
			$this->insert_id = $data['id'];
		} elseif ( 'wp_iarf_media_variants' === $table ) {
			$data['id'] = ++$this->variant_seq;
			$this->variants[ $data['id'] ] = $data;
			$this->insert_id = $data['id'];
		} elseif ( 'wp_iarf_media_references' === $table ) {
			$data['id'] = ++$this->reference_seq;
			$this->references[ $data['id'] ] = $data;
			$this->insert_id = $data['id'];
		}
		return 1;
	}
	public function update( string $table, array $data, array $where ): int {
		$rows =& $this->rows( $table );
		foreach ( $rows as $id => $row ) {
			if ( isset( $where['id'] ) && (int) $row['id'] !== (int) $where['id'] ) continue;
			if ( isset( $where['object_id'] ) && (int) $row['object_id'] !== (int) $where['object_id'] ) continue;
			if ( isset( $where['profile'] ) && $row['profile'] !== $where['profile'] ) continue;
			$rows[ $id ] = array_merge( $row, $data );
			return 1;
		}
		return 0;
	}
	public function delete( string $table, array $where ): int {
		$rows =& $this->rows( $table );
		$count = 0;
		foreach ( $rows as $id => $row ) {
			$match = true;
			foreach ( $where as $key => $value ) {
				if ( ! isset( $row[ $key ] ) || (string) $row[ $key ] !== (string) $value ) { $match = false; break; }
			}
			if ( $match ) { unset( $rows[ $id ] ); $count++; }
		}
		return $count;
	}
	public function query( mixed $prepared ): int {
		$sql = (string) ( $prepared['query'] ?? $prepared );
		$args = (array) ( $prepared['args'] ?? [] );
		if ( str_contains( $sql, 'SET policy_generation = policy_generation + 1 WHERE id = %d' ) ) {
			$id = (int) $args[0];
			if ( isset( $this->objects[ $id ] ) ) { $this->objects[ $id ]['policy_generation']++; return 1; }
		}
		return 0;
	}
	private function &rows( string $table ): array {
		if ( 'wp_iarf_media_objects' === $table ) return $this->objects;
		if ( 'wp_iarf_media_variants' === $table ) return $this->variants;
		if ( 'wp_iarf_media_references' === $table ) return $this->references;
		$empty = [];
		return $empty;
	}
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
foreach ( [
	'services/class-media-storage-driver.php',
	'services/class-local-private-storage-driver.php',
	'services/class-media-encryption-keyring.php',
	'services/class-encrypted-local-storage-driver.php',
	'services/class-media-storage-manager.php',
	'services/class-media-registry.php',
	'services/class-media-object-removal.php',
	'services/class-media-access-policy.php',
	'services/class-session-cookie-rule.php',
	'services/class-media-url-signer.php',
	'services/class-media-delivery-service.php',
	'profiles/class-profile-cover-image.php',
	'profiles/class-profile-cover.php',
	'services/class-profile-cover-picture-service.php',
	'api/class-profile-cover-controller.php',
	'privacy/class-personal-data-support.php',
] as $file ) {
	require_once $plugin . '/' . $file;
}

final class Profile_Cover_Test_Driver extends IARF_Local_Private_Storage_Driver {
	public bool $fail_put = false;
	public bool $fail_delete = false;
	public function put( $storage_key, $source_path ) {
		if ( $this->fail_put ) return new WP_Error( 'storage_test_put', 'The storage test refused the write.' );
		return parent::put( $storage_key, $source_path );
	}
	public function delete( $storage_key ) {
		if ( $this->fail_delete ) return false;
		return parent::delete( $storage_key );
	}
}

$driver = new Profile_Cover_Test_Driver( $scratch . '/private' );
$GLOBALS['cover_driver'] = $driver;
$GLOBALS['cover_storage_drivers'] = [ 'local_private' => $driver ];
$wpdb = new Profile_Cover_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

function cover_files( string $directory ): array {
	if ( ! is_dir( $directory ) ) return [];
	$files = [];
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $iterator as $item ) {
		if ( $item->isFile() ) $files[] = $item->getPathname();
	}
	sort( $files );
	return $files;
}

function cover_picture( int $width, int $height, string $type, string $path, bool $two_halves = false ): string {
	$image = imagecreatetruecolor( $width, $height );
	$left = imagecolorallocate( $image, 220, 20, 20 );
	$right = imagecolorallocate( $image, 20, 20, 220 );
	if ( $two_halves ) {
		imagefilledrectangle( $image, 0, 0, (int) floor( $width / 2 ) - 1, $height - 1, $left );
		imagefilledrectangle( $image, (int) floor( $width / 2 ), 0, $width - 1, $height - 1, $right );
	} else {
		imagefill( $image, 0, 0, $left );
		imagefilledrectangle( $image, 0, 0, (int) floor( $width / 3 ), $height - 1, $right );
	}
	if ( 'image/jpeg' === $type ) imagejpeg( $image, $path, 90 );
	elseif ( 'image/png' === $type ) imagepng( $image, $path );
	else imagewebp( $image, $path, 90 );
	return $path;
}

function cover_jpeg_with_gps_and_orientation( string $path, bool $stored_width_first = false ): string {
	$temp = $path . '.plain.jpg';
	cover_picture( 600, 1200, 'image/jpeg', $temp, true );
	$plain = (string) file_get_contents( $temp );
	unlink( $temp );
	$tiff = "II\x2A\x00\x08\x00\x00\x00";
	$tiff .= pack( 'v', 2 );
	$tiff .= pack( 'v', 0x0112 ) . pack( 'v', 3 ) . pack( 'V', 1 ) . pack( 'v', 6 ) . pack( 'v', 0 );
	$tiff .= pack( 'v', 0x8825 ) . pack( 'V', 0x00000004 ) . pack( 'V', 1 ) . pack( 'V', 38 );
	$tiff .= pack( 'V', 0 );
	$tiff .= pack( 'v', 1 );
	$tiff .= pack( 'v', 0x0001 ) . pack( 'v', 2 ) . pack( 'V', 2 ) . "N\x00\x00\x00";
	$tiff .= pack( 'V', 0 );
	$app1 = "Exif\x00\x00" . $tiff;
	$app1_segment = "\xFF\xE1" . pack( 'n', strlen( $app1 ) + 2 ) . $app1;
	$comment = "SecretCameraName GPSLatitude";
	$com_segment = "\xFF\xFE" . pack( 'n', strlen( $comment ) + 2 ) . $comment;
	$jpeg = substr( $plain, 0, 2 ) . $app1_segment . $com_segment . substr( $plain, 2 );
	file_put_contents( $path, $jpeg );
	return $path;
}

function cover_webp_chunks( string $path ): array {
	$data = (string) file_get_contents( $path );
	$chunks = [];
	$offset = 12;
	while ( $offset + 8 <= strlen( $data ) ) {
		$type = substr( $data, $offset, 4 );
		$length = unpack( 'Vlength', substr( $data, $offset + 4, 4 ) )['length'] ?? 0;
		$chunks[] = $type;
		$offset += 8 + $length + ( $length % 2 );
	}
	return $chunks;
}

$controller = new IARF_Profile_Cover_Controller();
$controller->register_routes();
$put_route = $GLOBALS['cover_routes']['/members/(?P<id>\d+)/cover']['PUT'];
$post_route = $GLOBALS['cover_routes']['/members/(?P<id>\d+)/cover/picture']['POST'];
$delete_route = $GLOBALS['cover_routes']['/members/(?P<id>\d+)/cover']['DELETE'];

// Drawing cover and permissions.
$own = new WP_REST_Request( [ 'id' => '7', 'art' => 'tide' ] );
$assert( null === IARF_Profile_Cover::read( 7, 7 ), 'Nobody has chosen before choosing.' );
$assert( ( $put_route['permission_callback'] )( $own ), 'Members choose their own cover.' );
$assert( [ 'cover' => [ 'art' => 'tide' ] ] === ( $put_route['callback'] )( $own )->data, 'The answer is what was stored.' );
$assert( [ 'art' => 'tide' ] === IARF_Profile_Cover::read( 7, 7 ), 'The choice is kept.' );
$assert( ! ( $put_route['permission_callback'] )( new WP_REST_Request( [ 'id' => '8', 'art' => 'tide' ] ) ), 'Nobody chooses for somebody else.' );
foreach ( [ 0, 9 ] as $viewer ) {
	$GLOBALS['cover_viewer'] = $viewer;
	$assert( ! ( $put_route['permission_callback'] )( new WP_REST_Request( [ 'id' => (string) $viewer, 'art' => 'tide' ] ) ), 'Visitors and accounts awaiting approval have no cover to choose.' );
}
$GLOBALS['cover_viewer'] = 7;
foreach ( [ '', 'Tide', '-tide', "tide\n", '<svg>', str_repeat( 'a', 33 ) ] as $name ) {
	$assert( ! IARF_Profile_Cover::choose( 7, $name ), 'Not a name: ' . json_encode( $name ) );
}
$GLOBALS['cover_meta'][7][ IARF_Profile_Cover::META_KEY ] = '"><script>';
$assert( null === IARF_Profile_Cover::read( 7, 7 ), 'Anything else stored as a drawing is not shown.' );
$GLOBALS['cover_meta_writable'] = false;
$assert( 500 === ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'art' => 'tide' ] ) )->data['status'], 'A choice that was not stored is not reported as saved.' );
$GLOBALS['cover_meta_writable'] = true;
IARF_Profile_Cover::choose( 7, 'tide' );

// Uploading, validating and serving a picture of one's own.
$valid_jpeg = cover_jpeg_with_gps_and_orientation( $scratch . '/upright.jpg' );
$upload = static fn( int $id, array $file, mixed $x = null, mixed $y = null ): mixed => ( $post_route['callback'] )( new WP_REST_Request( [ 'id' => (string) $id, 'x' => $x, 'y' => $y ], [ 'file' => $file ] ) );
$file_entry = static fn( string $path, string $name = 'picture.jpg', string $claimed = 'text/plain' ): array => [ 'tmp_name' => $path, 'name' => $name, 'type' => $claimed, 'size' => is_file( $path ) ? filesize( $path ) : 0, 'error' => 0 ];

$answer = $upload( 7, $file_entry( $valid_jpeg, 'photo.png', 'text/plain' ) );
$assert( $answer instanceof WP_REST_Response, 'A JPEG with GPS and orientation is accepted by its content: ' . ( is_wp_error( $answer ) ? $answer->code . ' ' . $answer->message : 'unexpected' ) );
$cover = $answer->data['cover'];
$assert( isset( $cover['picture'] ) && ! isset( $cover['art'] ), 'The cover becomes the uploaded picture.' );
$picture = $cover['picture'];
$assert( 1200 === $picture['width'] && 600 === $picture['height'], 'The picture is turned upright before measuring.' );
$assert( 50 === $picture['x'] && 50 === $picture['y'], 'The default position is the centre.' );
$assert( is_string( $picture['url'] ) && str_contains( $picture['url'], '/iarf/v1/assets/' ) && str_contains( $picture['url'], 'viewer=7' ), 'The address is signed for its viewer.' );
$assert( str_contains( $picture['srcset'], '1200w' ) && str_contains( $picture['srcset'], '640w' ) && ! str_contains( $picture['srcset'], '2400w' ), 'A 1200 wide original offers its own width, 1200 and 640.' );
$assert( '' === get_user_meta( 7, IARF_Profile_Cover::META_KEY, true ), 'Uploading a picture replaces a chosen drawing.' );
$files_after_first = cover_files( $scratch . '/private' );
$assert( 3 === count( $files_after_first ), 'Exactly three fresh WebP files are kept.' );
foreach ( $files_after_first as $file ) {
	$source = getimagesize( $file );
	$assert( 'image/webp' === ( $source['mime'] ?? '' ), 'Only WebP is kept.' );
	$bytes = (string) file_get_contents( $file );
	$assert( ! str_contains( $bytes, 'Exif' ) && ! str_contains( $bytes, 'SecretCameraName' ) && ! str_contains( $bytes, 'GPSLatitude' ), 'No metadata survives in the kept picture.' );
	$ids = cover_webp_chunks( $file );
	$assert( array_diff( $ids, [ 'VP8X', 'VP8 ', 'VP8L', 'ALPH' ] ) === [], 'The WebP has no metadata chunks.' );
}
$upright = imagecreatefromwebp( $files_after_first[0] );
$top = imagecolorsforindex( $upright, imagecolorat( $upright, (int) ( imagesx( $upright ) / 2 ), 10 ) );
$bottom = imagecolorsforindex( $upright, imagecolorat( $upright, (int) ( imagesx( $upright ) / 2 ), imagesy( $upright ) - 10 ) );
$assert( $top['red'] > 150 && $top['blue'] < 80 && $bottom['blue'] > 150 && $bottom['red'] < 80, 'EXIF orientation turned the picture upright.' );
$stored_uuid = IARF_Profile_Cover::stored_picture( 7 )['uuid'];
$stored_object = IARF_Media_Registry::get_object_by_uuid( $stored_uuid );
$assert( is_array( $stored_object ) && 'profile_cover' === $stored_object['kind'] && 'ready' === $stored_object['state'], 'The picture is a private profile-cover media object.' );
$refs = IARF_Media_Registry::get_references( (int) $stored_object['id'] );
$assert( 1 === count( $refs ) && 'members' === $refs[0]['visibility'] && 'profile_cover' === $refs[0]['reference_type'] && 7 === (int) $refs[0]['owner_user_id'], 'The picture has one member-visible cover reference.' );

// Visibility: signed-in approved members only, gone when the owner is suspended or deleted.
$assert( null === IARF_Profile_Cover::read( 7, 0 ), 'A visitor cannot read the picture.' );
$assert( null === IARF_Profile_Cover::read( 7, 9 ), 'An account awaiting approval cannot read the picture.' );
$assert( null === IARF_Profile_Cover::read( 7, 10 ), 'A suspended account cannot read the picture.' );
$assert( is_array( IARF_Profile_Cover::read( 7, 8 ) ), 'Another approved member can read the picture.' );
$assert( $picture['url'] !== IARF_Profile_Cover::read( 7, 8 )['picture']['url'], 'Addresses are signed for one viewer.' );
$assert( is_array( IARF_Profile_Cover::read( 7, 12 ) ), 'An approved site administrator can read the picture.' );
$assert( ! IARF_Media_Access_Policy::can_view_object( $stored_object, $refs, 0 ), 'The media policy refuses visitors.' );
$assert( ! IARF_Media_Access_Policy::can_view_object( $stored_object, $refs, 9 ), 'The media policy refuses accounts awaiting approval.' );
$assert( IARF_Media_Access_Policy::can_view_object( $stored_object, $refs, 8 ), 'The media policy allows approved members.' );
$GLOBALS['cover_users'][7] = 'suspended';
$assert( null === IARF_Profile_Cover::read( 7, 7 ) && null === IARF_Profile_Cover::read( 7, 12 ) && ! IARF_Media_Access_Policy::can_view_object( $stored_object, $refs, 12 ), 'A suspended owner takes the picture from everybody.' );
$assert( '' === IARF_Media_Delivery_Service::url_for( $stored_object, '2400', 12 ), 'No signed address is made for a suspended owner.' );
$GLOBALS['cover_users'][7] = 'approved';

// Position changes.
$moved = ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'position' => [ 'x' => 20, 'y' => 75 ] ] ) );
$assert( $moved instanceof WP_REST_Response && 20 === $moved->data['cover']['picture']['x'] && 75 === $moved->data['cover']['picture']['y'], 'The picture position can be moved.' );
foreach ( [ [ -1, 50 ], [ 50, 101 ], [ 'abc', 50 ], [ 50, '5x' ] ] as [ $bad_x, $bad_y ] ) {
	$assert( 400 === ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'position' => [ 'x' => $bad_x, 'y' => $bad_y ] ] ) )->data['status'], 'A position outside 0..100 or not numeric is refused.' );
}
$assert( 400 === ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'position' => [ 'x' => 10 ] ] ) )->data['status'], 'A position needs both x and y.' );
$assert( 400 === ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '8', 'position' => [ 'x' => 10, 'y' => 10 ] ] ) )->data['status'], 'A position needs a picture in use.' );
$assert( 400 === ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'art' => 'tide', 'position' => [ 'x' => 10, 'y' => 10 ] ] ) )->data['status'], 'A request cannot choose both a drawing and a position.' );
$assert( 20 === IARF_Profile_Cover::read( 7, 7 )['picture']['x'], 'A refused position leaves the picture as it was.' );

// Privacy export of the picture address, size and date.
$export_item = IARF_Profile_Cover::picture_export_item( 7 );
$assert( is_array( $export_item ) && 'profile-cover-picture-7' === $export_item['item_id'] && 'iarf-network-media' === $export_item['group_id'], 'The picture is exported in the media group.' );
$export_values = array_column( $export_item['data'], 'value', 'name' );
$assert( str_contains( $export_values['Profile cover picture'], '/iarf/v1/assets/' ), 'The export lists the picture address.' );
$assert( str_contains( $export_values['Profile cover picture size'], '1200x600' ) && str_contains( $export_values['Profile cover picture size'], 'bytes' ), 'The export lists the picture size.' );
$assert( '2026-12-23 10:00:00' === $export_values['Profile cover picture date'], 'The export lists the picture date.' );

// Replacement, choosing a drawing, resetting and deletion remove the old files.
$replacement = cover_picture( 1600, 400, 'image/png', $scratch . '/wide.png' );
$second = $upload( 7, $file_entry( $replacement, 'wide.png', 'image/png' ), 10, 90 );
$assert( $second instanceof WP_REST_Response && 1600 === $second->data['cover']['picture']['width'] && 400 === $second->data['cover']['picture']['height'], 'A PNG picture replaces the previous one.' );
$assert( 10 === $second->data['cover']['picture']['x'] && 90 === $second->data['cover']['picture']['y'], 'The new upload keeps its own position.' );
$assert( null === IARF_Media_Registry::get_object_by_uuid( $stored_uuid ), 'The replaced picture record is gone.' );
$assert( 3 === count( cover_files( $scratch . '/private' ) ), 'Replacing leaves only the new picture files.' );
$new_uuid = IARF_Profile_Cover::stored_picture( 7 )['uuid'];
$assert( str_contains( $second->data['cover']['picture']['srcset'], '1600w' ) && str_contains( $second->data['cover']['picture']['srcset'], '1200w' ) && str_contains( $second->data['cover']['picture']['srcset'], '640w' ), 'A smaller-than-2400 original keeps its own largest width.' );

$large = cover_picture( 3000, 900, 'image/webp', $scratch . '/large.webp' );
$third = $upload( 7, $file_entry( $large, 'large.webp', 'application/octet-stream' ), 0, 100 );
$assert( $third instanceof WP_REST_Response && 2400 === $third->data['cover']['picture']['width'] && 720 === $third->data['cover']['picture']['height'], 'A WebP picture is accepted and capped at 2400 wide.' );
$assert( 0 === $third->data['cover']['picture']['x'] && 100 === $third->data['cover']['picture']['y'], 'The edge positions are accepted.' );
$assert( str_contains( $third->data['cover']['picture']['srcset'], '2400w' ), 'A large picture offers a 2400 candidate.' );
$assert( null === IARF_Media_Registry::get_object_by_uuid( $new_uuid ) && 3 === count( cover_files( $scratch . '/private' ) ), 'The previous PNG files are removed.' );
$latest_uuid = IARF_Profile_Cover::stored_picture( 7 )['uuid'];

// Refused uploads leave the cover and files exactly as they were.
// The address carries an expiry that moves on every five minutes, so it is left out of the comparison.
$cover_now = static fn(): string => (string) preg_replace( '/(expires|signature)=[^&\\s"]+/', '$1', (string) json_encode( IARF_Profile_Cover::read( 7, 7 ) ) );
$baseline  = $cover_now();
$bad_text = $scratch . '/bad.jpg';
file_put_contents( $bad_text, 'not a picture' );
$gif = cover_picture( 1200, 400, 'image/png', $scratch . '/gif-source.png' );
$gif_path = $scratch . '/animated.gif';
$gif_image = imagecreatetruecolor( 1200, 400 );
imagegif( $gif_image, $gif_path );
$too_small = cover_picture( 1199, 300, 'image/png', $scratch . '/small.png' );
$too_short = cover_picture( 1200, 299, 'image/png', $scratch . '/short.png' );
$huge_png = $scratch . '/huge.png';
$ihdr = 'IHDR' . pack( 'NNCCCCC', 10000, 6000, 8, 2, 0, 0, 0 );
file_put_contents( $huge_png, "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . $ihdr . pack( 'N', crc32( $ihdr ) ) );
$very_tall = cover_picture( 1200, 16400, 'image/png', $scratch . '/tall.png' );
$apng = $scratch . '/animated.png';
$png_bytes = (string) file_get_contents( cover_picture( 1200, 400, 'image/png', $scratch . '/plain.png' ) );
$actl = 'acTL' . pack( 'NN', 2, 0 );
file_put_contents( $apng, substr( $png_bytes, 0, 33 ) . pack( 'N', 8 ) . $actl . pack( 'N', crc32( $actl ) ) . substr( $png_bytes, 33 ) );
$anim_webp = $scratch . '/animated.webp';
$vp8x_data = chr( 0x02 ) . "\0\0\0" . chr( 1199 & 0xff ) . chr( 0 ) . chr( 0 ) . chr( 299 & 0xff ) . chr( 0 ) . chr( 0 );
$vp8x = 'VP8X' . pack( 'V', 10 ) . $vp8x_data;
$anim = 'ANIM' . pack( 'V', 6 ) . pack( 'V', 0 ) . pack( 'v', 0 );
$body = 'WEBP' . $vp8x . $anim;
file_put_contents( $anim_webp, 'RIFF' . pack( 'V', strlen( $body ) ) . $body );
$too_big = cover_picture( 1200, 400, 'image/png', $scratch . '/big.png' );
file_put_contents( $too_big, str_repeat( "\0", 10 * 1024 * 1024 + 1 ), FILE_APPEND );
$refusals = [
	'no file' => $file_entry( $scratch . '/does-not-exist.jpg' ),
	'not a picture' => $file_entry( $bad_text ),
	'GIF' => $file_entry( $gif_path ),
	'narrow' => $file_entry( $too_small ),
	'short' => $file_entry( $too_short ),
	'over 25 megapixels' => $file_entry( $huge_png ),
	'too tall to store' => $file_entry( $very_tall ),
	'animated PNG' => $file_entry( $apng ),
	'animated WebP' => $file_entry( $anim_webp ),
	'over 10 MB' => $file_entry( $too_big ),
];
foreach ( $refusals as $label => $entry ) {
	$failed = $upload( 7, $entry );
	$assert( $failed instanceof WP_Error && 400 === $failed->data['status'], 'Refused upload: ' . $label );
	$assert( '' !== trim( $failed->message ) && ( str_contains( $failed->message, 'Choose a' ) || str_contains( $failed->message, 'Animated' ) ), 'The refusal says what to do: ' . $label );
	$assert( $baseline === $cover_now(), 'A refused upload leaves the cover as it was: ' . $label );
	$assert( 3 === count( cover_files( $scratch . '/private' ) ), 'A refused upload leaves no files: ' . $label );
}
$assert( 400 === ( $post_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'x' => 101 ], [ 'file' => $file_entry( $replacement ) ] ) )->data['status'], 'A refused position leaves the cover as it was.' );
$assert( $baseline === $cover_now() && 3 === count( cover_files( $scratch . '/private' ) ), 'The invalid position upload changed nothing.' );
$GLOBALS['cover_rate_limited'] = true;
$limited = $upload( 7, $file_entry( $replacement ) );
$assert( $limited instanceof WP_Error && 429 === $limited->data['status'], 'The existing per-user rate limiter stops uploads.' );
$assert( [ 'profile_cover_picture', 20, 3600 ] === end( $GLOBALS['cover_rate_calls'] ), 'The upload uses the member upload limit.' );
$GLOBALS['cover_rate_limited'] = false;
$assert( $baseline === $cover_now() && 3 === count( cover_files( $scratch . '/private' ) ), 'A rate-limited upload changed nothing.' );

// A failed commit or storage write leaves the old picture and no orphan.
$GLOBALS['cover_meta_writable'] = false;
$failed_commit = $upload( 7, $file_entry( $replacement ) );
$GLOBALS['cover_meta_writable'] = true;
$assert( $failed_commit instanceof WP_Error && 500 === $failed_commit->data['status'], 'A commit that cannot write answers an error.' );
$assert( $baseline === $cover_now() && 3 === count( cover_files( $scratch . '/private' ) ) && 1 === count( $wpdb->objects ), 'A failed commit leaves the old picture and no orphan.' );
$driver->fail_put = true;
$failed_put = $upload( 7, $file_entry( $replacement ) );
$driver->fail_put = false;
$assert( $failed_put instanceof WP_Error && 503 === $failed_put->data['status'], 'A storage write that fails answers an error.' );
$assert( $baseline === $cover_now() && 3 === count( cover_files( $scratch . '/private' ) ) && 1 === count( $wpdb->objects ), 'A failed storage write leaves the old picture and no orphan.' );
$assert( $wpdb->lock_events !== [] && str_contains( implode( ' ', $wpdb->lock_events ), 'acquire:iarf_profile_cover_1_7' ) && str_contains( implode( ' ', $wpdb->lock_events ), 'release:iarf_profile_cover_1_7' ), 'Cover changes are serialised with a per-member lock.' );
$wpdb->fail_lock = true;
$busy = $upload( 7, $file_entry( $replacement ) );
$wpdb->fail_lock = false;
$assert( $busy instanceof WP_Error && 503 === $busy->data['status'], 'A member cover change that cannot take the lock is refused.' );
$assert( $baseline === $cover_now() && 3 === count( cover_files( $scratch . '/private' ) ) && 1 === count( $wpdb->objects ), 'A refused lock leaves the old picture and no orphan.' );

// Another window's picture, stored while this upload waited for its turn, is not forgotten either.
$GLOBALS['cover_meanwhile'] = static function () use ( $upload, $file_entry, $large ): void {
	$GLOBALS['cover_meanwhile'] = null;
	$upload( 7, $file_entry( $large ) );
};
$after = $upload( 7, $file_entry( $replacement ) );
$assert( $after instanceof WP_REST_Response && 1600 === $after->data['cover']['picture']['width'], 'The last upload is the one that shows.' );
$assert( 1 === count( $wpdb->objects ) && 3 === count( cover_files( $scratch . '/private' ) ), 'Overlapping uploads leave one picture.' );
$assert( [ 7, 'user_meta' ] === end( $GLOBALS['cover_fresh_meta'] ), 'After waiting, the account is read afresh.' );
$latest_uuid = IARF_Profile_Cover::stored_picture( 7 )['uuid'];

// Choosing a drawing removes the picture at once.
$chosen = ( $put_route['callback'] )( new WP_REST_Request( [ 'id' => '7', 'art' => 'orbits' ] ) );
$assert( $chosen instanceof WP_REST_Response && [ 'art' => 'orbits' ] === $chosen->data['cover'], 'Choosing a drawing replaces the picture.' );
$assert( null === IARF_Media_Registry::get_object_by_uuid( $latest_uuid ) && null === IARF_Profile_Cover::stored_picture( 7 ), 'Choosing a drawing removes the old picture record and metadata.' );
$assert( [] === cover_files( $scratch . '/private' ), 'Choosing a drawing removes every old picture file.' );

// Resetting and deleting: owner or site administrator.
$assert( ( $delete_route['permission_callback'] )( new WP_REST_Request( [ 'id' => '7' ] ) ), 'An owner can reset their own cover.' );
$GLOBALS['cover_viewer'] = 12;
$assert( ( $delete_route['permission_callback'] )( new WP_REST_Request( [ 'id' => '7' ] ) ), 'A site administrator can reset another member cover.' );
$GLOBALS['cover_viewer'] = 8;
$assert( ! ( $delete_route['permission_callback'] )( new WP_REST_Request( [ 'id' => '7' ] ) ), 'Another member cannot reset a cover.' );
$GLOBALS['cover_viewer'] = 0;
$assert( ! ( $delete_route['permission_callback'] )( new WP_REST_Request( [ 'id' => '7' ] ) ), 'A visitor cannot reset a cover.' );
$GLOBALS['cover_viewer'] = 7;
$upload( 7, $file_entry( $replacement ) );
$GLOBALS['cover_viewer'] = 12;
$reset = ( $delete_route['callback'] )( new WP_REST_Request( [ 'id' => '7' ] ) );
$assert( $reset instanceof WP_REST_Response && [ 'cover' => null ] === $reset->data, 'Resetting answers with a null cover.' );
$assert( null === IARF_Profile_Cover::read( 7, 12 ) && [] === cover_files( $scratch . '/private' ) && [] === $GLOBALS['cover_meta'][7], 'Resetting removes every file and cover setting.' );
$GLOBALS['cover_viewer'] = 7;

// A deleted account loses its picture too.
$upload( 7, $file_entry( $replacement ) );
$deleted_uuid = IARF_Profile_Cover::stored_picture( 7 )['uuid'];
$GLOBALS['cover_users'][7] = 'deleted';
IARF_Profile_Cover::delete_account_cover( 7 );
$assert( null === IARF_Media_Registry::get_object_by_uuid( $deleted_uuid ) && [] === cover_files( $scratch . '/private' ), 'Deleting an account removes its picture files and records.' );
$assert( ! IARF_Media_Access_Policy::can_view_object( $stored_object, $refs, 12 ), 'A deleted owner takes the picture from everybody.' );
$GLOBALS['cover_users'][7] = 'approved';

// The eraser reports honestly when the private files cannot be removed.
$upload( 7, $file_entry( $replacement ) );
$driver->fail_delete = true;
$failed_erase = IARF_Profile_Cover::erase_picture( 7 );
$driver->fail_delete = false;
$assert( [ false, true ] === $failed_erase, 'An eraser that cannot delete the stored files reports failure.' );
$dead_object = $wpdb->objects[ array_key_first( $wpdb->objects ) ] ?? null;
$assert( is_array( $dead_object ) && 'deleted' === $dead_object['state'] && ! IARF_Media_Access_Policy::can_view_object( $dead_object, $refs, 12 ), 'A failed erase still leaves no known address open.' );
$assert( null === IARF_Profile_Cover::read( 7, 7 ) && null !== IARF_Profile_Cover::stored_picture( 7 ), 'Nobody sees the picture, and it is not forgotten.' );
$wpdb->fail_reads = true;
$assert( [ false, true ] === IARF_Profile_Cover::erase_picture( 7 ), 'Pictures that cannot be listed are not reported as erased.' );
$wpdb->fail_reads = false;
$assert( [ true, false ] === IARF_Profile_Cover::erase_picture( 7 ) && [] === cover_files( $scratch . '/private' ) && [] === $wpdb->objects, 'A second attempt finishes the work.' );
$assert( [ false, false ] === IARF_Profile_Cover::erase_picture( 7 ), 'Then there is nothing left to erase.' );
$GLOBALS['cover_meta_delete_fail'] = true;
$GLOBALS['cover_meta'][7][ IARF_Profile_Cover::PICTURE_KEY ] = [ 'uuid' => '11111111-1111-4111-8111-111111111111', 'x' => 50, 'y' => 50 ];
$assert( [ false, true ] === IARF_Profile_Cover::erase_picture( 7 ), 'A metadata deletion failure is reported as failed.' );
$GLOBALS['cover_meta_delete_fail'] = false;
unset( $GLOBALS['cover_meta'][7][ IARF_Profile_Cover::PICTURE_KEY ] );

$remove = static function ( string $path ) use ( &$remove ): void {
	if ( is_dir( $path ) && ! is_link( $path ) ) {
		foreach ( scandir( $path ) ?: [] as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) $remove( $path . '/' . $entry );
		}
		rmdir( $path );
	} elseif ( file_exists( $path ) ) {
		unlink( $path );
	}
};
$remove( $scratch );

echo "Profile cover checks passed.\n";
