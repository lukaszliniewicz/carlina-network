<?php

declare(strict_types=1);

// Protected Calendar copies of event pictures are written only to a folder the web cannot reach, and a copy that
// fails is kept on the picture so the person who saved the event can be told. Each scenario runs as a child process
// with its own WordPress paths and constants, on real folders with real permissions.

const CALENDAR_STORAGE_SCENARIOS = [ 'iarf_layout', 'document_root_above_site', 'explicit_public_folder', 'refused_copy_recorded', 'save_responses' ];

$scenario = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--scenario=' ) ) {
        $scenario = substr( $argument, strlen( '--scenario=' ) );
    }
}

if ( null === $scenario ) {
    $failed = [];
    foreach ( CALENDAR_STORAGE_SCENARIOS as $name ) {
        $output = [];
        $code = 0;
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --scenario=' . $name . ' 2>&1', $output, $code );
        if ( 0 !== $code ) {
            $failed[] = $name;
            fwrite( STDERR, "[{$name}] exit {$code}\n" . implode( "\n", $output ) . "\n" );
        }
    }
    if ( $failed ) {
        fwrite( STDERR, 'Calendar protected storage test failed: ' . implode( ', ', $failed ) . "\n" );
        exit( 1 );
    }
    echo 'Calendar protected storage test passed (' . count( CALENDAR_STORAGE_SCENARIOS ) . " scenarios).\n";
    exit( 0 );
}

$base = sys_get_temp_dir() . '/iarf-calendar-storage-' . $scenario . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $base, 0700, true );

switch ( $scenario ) {
    case 'iarf_layout':
    case 'save_responses':
        $site = $base . '/home/u/htdocs/site';
        mkdir( $site . '/wp-content/uploads', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $site;
        break;
    case 'document_root_above_site':
    case 'refused_copy_recorded':
        // A subdirectory install: the document root is the parent of WordPress, so the default folder is served.
        $site = $base . '/www/site';
        mkdir( $site . '/wp-content/uploads', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $base . '/www';
        break;
    case 'explicit_public_folder':
        $site = $base . '/www/site';
        mkdir( $site . '/wp-content/uploads', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        define( 'IARF_CAL_PROTECTED_MEDIA_DIR', $base . '/www/cal-public' );
        $_SERVER['DOCUMENT_ROOT'] = $base . '/www';
        break;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php';
if ( ! class_exists( 'IARF_Cal_Protected_Media' ) ) {
    // The module exits quietly without WordPress paths; a silent exit must never count as a pass.
    fwrite( STDERR, "The protected media module did not load.\n" );
    exit( 1 );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function wp_mkdir_p( $target ) { return is_dir( $target ) || mkdir( $target, 0755, true ); }
function wp_basename( $path, $suffix = '' ) { return basename( (string) $path, $suffix ); }
function wp_upload_dir() {
    return [
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://site.example/wp-content/uploads',
        'error'   => false,
    ];
}
function wp_get_upload_dir() { return wp_upload_dir(); }
function get_option( $name, $default = false ) { return $GLOBALS['calendar_test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['calendar_test_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['calendar_test_options'] ?? [] ) ) return false;
    $GLOBALS['calendar_test_options'][ $name ] = $value;
    return true;
}
$GLOBALS['calendar_test_options'] = [];
$GLOBALS['calendar_test_meta'] = [];
function get_post_meta( $post_id, $key, $single = false ) { return $GLOBALS['calendar_test_meta'][ $post_id ][ $key ] ?? ''; }
function update_post_meta( $post_id, $key, $value ) { $GLOBALS['calendar_test_meta'][ $post_id ][ $key ] = $value; return true; }
function delete_post_meta( $post_id, $key ) { unset( $GLOBALS['calendar_test_meta'][ $post_id ][ $key ] ); return true; }
function get_attached_file( $attachment_id ) { return $GLOBALS['calendar_test_source']; }
function get_post_mime_type( $attachment_id ) { return 'image/jpeg'; }

// The folder call the protected copy makes, as the module makes it: a private method, reached without changing it.
function calendar_test_path_for_key( string $key, bool $must_exist ) {
    $method = new ReflectionMethod( 'IARF_Cal_Protected_Media', 'path_for_key' );
    return $method->invoke( null, $key, $must_exist );
}

// Copies of the picture under a folder. The closed fallback folder has rule files in it, so only the picture is counted.
function calendar_test_copies_under( string $dir, string $content ): int {
    if ( ! is_dir( $dir ) ) return 0;
    $count = 0;
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
        if ( $file->isFile() && file_get_contents( $file->getPathname() ) === $content ) $count++;
    }
    return $count;
}

$failures = [];
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "Calendar protected storage test failed: {$message}\n" );
    }
};

$source = $base . '/picture.jpg';
file_put_contents( $source, str_repeat( 'event picture ', 60 ) );
$GLOBALS['calendar_test_source'] = $source;
$event = (object) [ 'id' => 5, 'image_id' => 12, 'wp_post_id' => 0 ];

switch ( $scenario ) {
    case 'save_responses':
        // The controller is too large to load here, so the wiring is checked in its source: both saves answer with it.
        $controller = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php' );
        $check( 3 === substr_count( (string) $controller, 'add_picture_error(' ), 'the create and update saves must both answer with the picture error (one definition, two calls)' );
        $check( str_contains( (string) $controller, "\$response_data['picture_error'] = \$picture_error;" ), 'the minimal update answer must carry the picture error' );
        break;

    case 'iarf_layout':
        $folder = $base . '/home/u/htdocs/.iarf-calendar-media';
        $path = calendar_test_path_for_key( '12/original.jpg', false );
        $check( is_string( $path ) && str_starts_with( $path, $folder . '/' ), 'the protected copy must go to the folder beside WordPress as IARF has it' );
        $check( is_dir( $folder ), 'the folder beside WordPress must exist after the choice' );
        break;

    case 'document_root_above_site':
        $path = calendar_test_path_for_key( '12/original.jpg', false );
        $check( is_wp_error( $path ) && 'media_fallback_unverified' === $path->get_error_code(), 'a protected copy must be refused when the default folder is inside the document root' );
        $check( 0 === calendar_test_copies_under( $base . '/www', str_repeat( 'event picture ', 60 ) ), 'no protected copy may be written where the web can reach it' );
        break;

    case 'explicit_public_folder':
        $path = calendar_test_path_for_key( '12/original.jpg', false );
        $check( is_wp_error( $path ) && 'media_folder_public' === $path->get_error_code(), 'a protected folder named inside the document root must be refused' );
        $check( 0 === calendar_test_copies_under( $base . '/www', str_repeat( 'event picture ', 60 ) ), 'no protected copy may be written into the folder the web can reach' );
        break;

    case 'refused_copy_recorded':
        $result = IARF_Cal_Protected_Media::sync_event( $event );
        $check( is_wp_error( $result ), 'a picture whose copy is refused must report the refusal' );
        $check( 0 === calendar_test_copies_under( $base . '/www', str_repeat( 'event picture ', 60 ) ), 'a refused picture must not be copied into the folder the web can reach' );
        $message = IARF_Cal_Protected_Media::picture_error_for_event( $event );
        $check( '' !== $message, 'the failed copy must be kept on the picture for the person who saved the event' );
        $recorded = $GLOBALS['calendar_test_meta'][12][ IARF_Cal_Protected_Media::PICTURE_ERROR_META ] ?? [];
        $check( 'media_fallback_unverified' === ( $recorded['code'] ?? '' ), 'the kept failure must name its cause' );
        break;
}

$remove = static function ( string $path ) use ( &$remove ): void {
    if ( is_link( $path ) || is_file( $path ) ) {
        @unlink( $path );
        return;
    }
    if ( ! is_dir( $path ) ) return;
    foreach ( scandir( $path ) ?: [] as $item ) {
        if ( '.' !== $item && '..' !== $item ) $remove( $path . '/' . $item );
    }
    @rmdir( $path );
};
$remove( $base );

if ( $failures ) {
    exit( 1 );
}
echo "Calendar protected storage scenario {$scenario} passed ({$checks} checks).\n";
