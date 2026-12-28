<?php

// A deleted picture takes its protected copy and queue entry along, and an event's picture goes with its last event.
// The real calendar class writes the copies through sync_event(); WordPress functions and $wpdb are small stand-ins.
// Anything in a copy's folder that is not the picture's own file keeps the folder in place.

$base = sys_get_temp_dir() . '/iarf-cal-copy-' . bin2hex( random_bytes( 6 ) );
mkdir( $base . '/www', 0755, true );
mkdir( $base . '/home/site/wp-content/uploads', 0755, true );
mkdir( $base . '/private', 0700, true );
define( 'ABSPATH', $base . '/home/site/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'IARF_CAL_PROTECTED_MEDIA_DIR', $base . '/private/cal-media' );
$_SERVER['DOCUMENT_ROOT'] = $base . '/www';

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}

	public function get_error_code(): string {
		return $this->code;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}

function apply_filters( $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
	$GLOBALS['copy_test_hooks'][ $hook ][] = [ $callback, (int) $accepted_args ];
	return true;
}

function do_action( $hook, ...$args ): void {
	foreach ( $GLOBALS['copy_test_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
		call_user_func_array( $callback, array_slice( $args, 0, $accepted ) );
	}
}

function sanitize_key( $key ): string {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

function wp_normalize_path( $path ): string {
	return str_replace( '\\', '/', (string) $path );
}

function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' ) . '/';
}

function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}

function wp_mkdir_p( $target ): bool {
	return is_dir( $target ) || mkdir( $target, 0755, true );
}

function wp_basename( $path, $suffix = '' ): string {
	return basename( (string) $path, $suffix );
}

function wp_upload_dir(): array {
	return [ 'basedir' => ABSPATH . 'wp-content/uploads', 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => false ];
}

function wp_get_upload_dir(): array {
	return wp_upload_dir();
}

function wp_next_scheduled( $hook ) {
	return false !== ( $GLOBALS['copy_test_scheduled'][ $hook ] ?? false );
}

function wp_schedule_single_event( $timestamp, $hook, $args = [] ): bool {
	$GLOBALS['copy_test_scheduled'][ $hook ] = $timestamp;
	return true;
}

function get_option( $name, $default = false ) {
	return $GLOBALS['copy_test_options'][ $name ] ?? $default;
}

function update_option( $name, $value, $autoload = null ): bool {
	$GLOBALS['copy_test_options'][ $name ] = $value;
	return true;
}

function get_post_meta( $post_id, $key, $single = false ) {
	return $GLOBALS['copy_test_meta'][ (int) $post_id ][ $key ] ?? '';
}

function update_post_meta( $post_id, $key, $value ): bool {
	$GLOBALS['copy_test_meta'][ (int) $post_id ][ $key ] = $value;
	return true;
}

function delete_post_meta( $post_id, $key ): bool {
	unset( $GLOBALS['copy_test_meta'][ (int) $post_id ][ $key ] );
	return true;
}

function get_attached_file( $attachment_id ) {
	return $GLOBALS['copy_test_sources'][ (int) $attachment_id ] ?? '';
}

function get_post_status( $post_id ) {
	return $GLOBALS['copy_test_post_status'][ (int) $post_id ] ?? 'inherit';
}

function wp_update_post( array $data ): int {
	$GLOBALS['copy_test_post_status'][ (int) $data['ID'] ] = $data['post_status'];
	return (int) $data['ID'];
}

function get_post_mime_type( $attachment_id ): string {
	unset( $attachment_id );
	return 'image/jpeg';
}

/**
 * The events table, as the calendar queries it: each row keeps the picture an event uses. The query shapes are the
 * ones the module sends for a picture's reference count and for the pictures of a set of events.
 */
final class Calendar_Copy_Test_Wpdb {
	public string $prefix = 'wp_';

	public function prepare( string $query, ...$args ): string {
		return vsprintf( str_replace( '%i', '%s', $query ), $args );
	}

	public function get_var( string $sql ) {
		if ( ! preg_match( '/image_id = (\d+)/', $sql, $match ) ) {
			return 0;
		}
		$picture = (int) $match[1];
		return count( array_filter( $GLOBALS['copy_test_event_rows'], static fn( array $row ): bool => (int) $row['image_id'] === $picture ) );
	}

	public function get_col( string $sql ): array {
		preg_match_all( '/IN \(([\d,]+)\)/', $sql, $lists );
		$ids = array_map( 'intval', explode( ',', $lists[1][0] ?? '' ) );
		$found = [];
		foreach ( $GLOBALS['copy_test_event_rows'] as $row ) {
			if ( ( in_array( (int) $row['id'], $ids, true ) || in_array( (int) ( $row['parent_id'] ?? 0 ), $ids, true ) ) && (int) $row['image_id'] > 0 ) {
				$found[ (int) $row['image_id'] ] = (int) $row['image_id'];
			}
		}
		return array_values( $found );
	}
}
$GLOBALS['wpdb'] = new Calendar_Copy_Test_Wpdb();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php';

/** Removes the temporary folder this test made, and nothing outside it. */
function copy_test_remove_tree( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $items as $item ) {
		$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}
	rmdir( $dir );
}

$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
	$checks++;
	if ( ! $condition ) {
		$failures[] = $message;
	}
};

/** Writes a picture for the attachment and gives it a protected copy, as an event save does. */
$protect = static function ( int $attachment_id, int $event_id ) use ( $base ): void {
	$source = $base . "/picture-{$attachment_id}.jpg";
	file_put_contents( $source, str_repeat( "picture {$attachment_id} ", 80 ) );
	$GLOBALS['copy_test_sources'][ $attachment_id ] = $source;
	IARF_Cal_Protected_Media::sync_event( (object) [ 'id' => $event_id, 'image_id' => $attachment_id, 'wp_post_id' => 0 ] );
};

$copy_folder = static function ( int $attachment_id ) use ( $base ): string {
	return $base . '/private/cal-media/' . $attachment_id;
};

$queued = static function ( int $attachment_id ): bool {
	return array_key_exists( $attachment_id, $GLOBALS['copy_test_options'][ IARF_Cal_Protected_Media::QUEUE_OPTION ] ?? [] );
};

IARF_Cal_Protected_Media::register_hooks();

// 1. A deleted picture takes its copy and its queue entry along; another picture's copy stays.
$GLOBALS['copy_test_event_rows'] = [];
$protect( 12, 5 );
$protect( 13, 6 );
$check( is_file( $copy_folder( 12 ) . '/original.jpg' ), 'the copy of picture 12 must exist before the picture is deleted' );
$check( $queued( 12 ), 'the copy of picture 12 must be queued before the picture is deleted' );
do_action( 'delete_attachment', 12, null );
$check( ! is_dir( $copy_folder( 12 ) ), 'a deleted picture must take its protected folder along' );
$check( ! $queued( 12 ), 'a deleted picture must take its queue entry along' );
$check( is_file( $copy_folder( 13 ) . '/original.jpg' ), 'deleting one picture must leave the copy of another' );
$check( $queued( 13 ), 'deleting one picture must leave the queue entry of another' );

// 2. An event deleted while another event still uses its picture keeps the copy.
$GLOBALS['copy_test_event_rows'] = [ [ 'id' => 6, 'parent_id' => 0, 'image_id' => 13 ] ];
$check( method_exists( 'IARF_Cal_Protected_Media', 'release_unused_pictures' ), 'an event release must exist for the event deletes to call' );
if ( method_exists( 'IARF_Cal_Protected_Media', 'release_unused_pictures' ) ) {
	IARF_Cal_Protected_Media::release_unused_pictures( [ 13 ] );
}
$check( is_file( $copy_folder( 13 ) . '/original.jpg' ), 'a picture another event still uses must keep its protected copy' );

// 3. Once the last event using a picture is gone, its copy goes; a zero or repeated id is harmless.
$GLOBALS['copy_test_event_rows'] = [];
if ( method_exists( 'IARF_Cal_Protected_Media', 'release_unused_pictures' ) ) {
	IARF_Cal_Protected_Media::release_unused_pictures( [ 13, 13, 0 ] );
}
$check( ! is_dir( $copy_folder( 13 ) ), 'a picture no event uses must lose its protected folder with its last event' );
$check( ! $queued( 13 ), 'a picture no event uses must lose its queue entry with its last event' );

// 4. A folder with anything besides the picture's own file is left in place, its file included.
$protect( 14, 7 );
mkdir( $copy_folder( 14 ) . '/unexpected', 0700 );
do_action( 'delete_attachment', 14, null );
$check( is_file( $copy_folder( 14 ) . '/original.jpg' ), 'a copy folder holding something other than the picture must not be emptied' );
$check( ! $queued( 14 ), 'the queue entry of a deleted picture must go even when its folder is left' );

copy_test_remove_tree( $base );

if ( $failures ) {
	fwrite( STDERR, "Calendar protected copy removal test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}
echo "Calendar protected copy removal test passed ({$checks} checks).\n";
