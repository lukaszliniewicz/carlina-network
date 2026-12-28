<?php

declare(strict_types=1);

// Meeting files are stored where the web cannot reach them, and a local original is removed only once its stored
// copy reads back the same. Each scenario runs as a child process with its own WordPress paths and constants, on real
// folders with real permissions.

const MEETING_STORAGE_SCENARIOS = [ 'iarf_layout', 'document_root_above_site', 'explicit_public_folder', 'retire_verified', 'retire_mismatch', 'count_only' ];
const MEETING_TEST_UUID_A = '3f1c2d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f';
const MEETING_TEST_UUID_B = '4a2d3e5f-6b7c-4d8e-9f0a-1b2c3d4e5f60';

$scenario = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--scenario=' ) ) {
        $scenario = substr( $argument, strlen( '--scenario=' ) );
    }
}

if ( null === $scenario ) {
    $failed = [];
    foreach ( MEETING_STORAGE_SCENARIOS as $name ) {
        $output = [];
        $code = 0;
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --scenario=' . $name . ' 2>&1', $output, $code );
        if ( 0 !== $code ) {
            $failed[] = $name;
            fwrite( STDERR, "[{$name}] exit {$code}\n" . implode( "\n", $output ) . "\n" );
        }
    }
    if ( $failed ) {
        fwrite( STDERR, 'Meeting storage test failed: ' . implode( ', ', $failed ) . "\n" );
        exit( 1 );
    }
    echo 'Meeting storage test passed (' . count( MEETING_STORAGE_SCENARIOS ) . " scenarios).\n";
    exit( 0 );
}

$base = sys_get_temp_dir() . '/iarf-meeting-storage-' . $scenario . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $base, 0700, true );

switch ( $scenario ) {
    case 'iarf_layout':
        // The site as IARF runs it: the folders beside it, and the document root is the site folder.
        $site = $base . '/home/u/htdocs/site';
        mkdir( $site . '/wp-content', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $site;
        break;
    case 'document_root_above_site':
        // A subdirectory install: the document root is the parent of WordPress, so the default folder is served.
        $site = $base . '/www/site';
        mkdir( $site . '/wp-content/uploads', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $base . '/www';
        break;
    case 'explicit_public_folder':
        $site = $base . '/www/site';
        mkdir( $site . '/wp-content', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        define( 'IARF_NETWORK_MEETING_STORAGE_DIR', $base . '/www/meetings-public' );
        $_SERVER['DOCUMENT_ROOT'] = $base . '/www';
        break;
    default:
        // The verification scenarios keep both folders outside the site, in folders of this test.
        $site = $base . '/home/u/htdocs/site';
        mkdir( $site . '/wp-content', 0755, true );
        define( 'ABSPATH', $site . '/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        define( 'IARF_NETWORK_MEETING_STORAGE_DIR', $base . '/private/meetings' );
        define( 'IARF_NETWORK_MEDIA_PRIVATE_DIR', $base . '/private/media' );
        $_SERVER['DOCUMENT_ROOT'] = $site;
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services';
require_once $plugin . '/class-media-storage-driver.php';
require_once $plugin . '/class-media-private-folder.php';
require_once $plugin . '/class-local-private-storage-driver.php';
require_once $plugin . '/class-encrypted-local-storage-driver.php';
require_once $plugin . '/class-media-storage-manager.php';
require_once $plugin . '/class-network-media-image-helper.php';
require_once $plugin . '/class-meeting-artifact-media-service.php';

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function apply_filters( $hook, $value ) { return $value; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_file_name( $name ) { return basename( (string) $name ); }
function wp_unique_filename( $dir, $name ) { return $name; }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function wp_mkdir_p( $target ) { return is_dir( $target ) || mkdir( $target, 0755, true ); }
function wp_check_filetype( $name, $mimes = [] ) {
    $ext = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
    $types = [ 'jpg' => 'image/jpeg', 'pdf' => 'application/pdf' ];
    return isset( $types[ $ext ] ) ? [ 'ext' => $ext, 'type' => $types[ $ext ] ] : [ 'ext' => '', 'type' => '' ];
}
function wp_upload_dir() {
    return [
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://site.example/wp-content/uploads',
        'error'   => false,
    ];
}
function get_option( $name, $default = false ) { return $GLOBALS['meeting_test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['meeting_test_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['meeting_test_options'] ?? [] ) ) return false;
    $GLOBALS['meeting_test_options'][ $name ] = $value;
    return true;
}
$GLOBALS['meeting_test_options'] = [];

// The registry is stubbed in memory: the tests check what the service writes to a record, not the table.
final class IARF_Media_Registry {
    public static array $objects = [];
    public static function get_object_by_uuid( $uuid ) {
        foreach ( self::$objects as $object ) {
            if ( $object['uuid'] === $uuid ) return $object;
        }
        return null;
    }
    public static function update_object( $object_id, $fields ) {
        foreach ( self::$objects as $uuid => $object ) {
            if ( (int) $object['id'] === (int) $object_id ) {
                self::$objects[ $uuid ] = array_merge( $object, $fields );
                return self::$objects[ $uuid ];
            }
        }
        return false;
    }
}

// Rows of the local artifact table, filtered the way the command's query filters them.
final class Meeting_Test_Wpdb {
    public string $prefix = 'wp_';
    public array $rows = [];
    public function prepare( $sql, ...$args ) { return [ 'sql' => $sql, 'args' => $args ]; }
    public function get_row( $prepared ) {
        $id = (int) $prepared['args'][0];
        foreach ( $this->rows as $row ) {
            if ( (int) $row->id === $id ) return $row;
        }
        return null;
    }
    public function get_results( $prepared ) {
        $cursor = (int) $prepared['args'][0];
        $limit = (int) $prepared['args'][1];
        $matched = array_values( array_filter( $this->rows, static fn( $row ) => 'local' === $row->provider && (int) $row->id > $cursor ) );
        return array_slice( $matched, 0, $limit );
    }
}
$GLOBALS['wpdb'] = new Meeting_Test_Wpdb();

// Copies of a picture under a folder. The closed fallback folder has rule files in it, so the picture itself is counted.
function meeting_test_copies_under( string $dir, string $content ): int {
    if ( ! is_dir( $dir ) ) return 0;
    $count = 0;
    foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
        if ( $file->isFile() && file_get_contents( $file->getPathname() ) === $content ) $count++;
    }
    return $count;
}

// An upload as the request handler gives it: a temporary file that the service moves into the meeting folder.
function meeting_test_upload( string $base, string $name, string $content ) {
    $tmp = $base . '/upload-' . bin2hex( random_bytes( 4 ) ) . '.' . pathinfo( $name, PATHINFO_EXTENSION );
    file_put_contents( $tmp, $content );
    return IARF_Meeting_Artifact_Media_Service::store_local_upload(
        (object) [ 'id' => 7, 'group_id' => 3 ],
        [ 'tmp_name' => $tmp, 'name' => $name, 'size' => strlen( $content ) ]
    );
}

// The record the registration writes: the stored copy in the private driver, and the checksum of the local file.
function meeting_test_register( array $upload, string $uuid, int $id ): object {
    $driver = IARF_Media_Storage_Manager::driver( 'local_private' );
    $stored = $driver->put( IARF_Media_Storage_Manager::object_key( $uuid, 'original', 1 ), $upload['path'] );
    IARF_Media_Registry::$objects[ $uuid ] = [
        'id' => $id,
        'uuid' => $uuid,
        'state' => 'ready',
        'storage_driver' => $stored['driver'],
        'storage_key' => $stored['storage_key'],
        'encryption_key_id' => $stored['encryption_key_id'],
        'checksum_sha256' => $stored['checksum_sha256'],
        'bytes' => $stored['bytes'],
        'metadata' => [ 'artifact_id' => $id, 'meeting_id' => 7, 'group_id' => 3, 'legacy_source_retained' => true ],
    ];
    return (object) [
        'id' => $id,
        'meeting_id' => 7,
        'group_id' => 3,
        'provider' => 'local',
        'path' => $upload['path'],
        'media_object_uuid' => $uuid,
        'mime_type' => $upload['mime_type'],
        'file_name' => basename( $upload['path'] ),
        'created_by' => 1,
    ];
}

function meeting_test_stored_path( string $uuid ): string {
    $driver = IARF_Media_Storage_Manager::driver( 'local_private' );
    $found = $driver->materialize( IARF_Media_Registry::$objects[ $uuid ]['storage_key'] );
    return is_wp_error( $found ) ? '' : (string) $found['path'];
}

$failures = [];
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "Meeting storage test failed: {$message}\n" );
    }
};

$picture = str_repeat( 'minutes picture ', 80 );

switch ( $scenario ) {
    case 'iarf_layout':
        $upload = meeting_test_upload( $base, 'minutes.jpg', $picture );
        $check( is_array( $upload ), 'the upload must be stored in the folder beside WordPress as before' );
        if ( is_array( $upload ) ) {
            $check( str_starts_with( $upload['path'], $base . '/home/u/htdocs/.iarf-network-meetings/group-3/meeting-7/' ), 'the meeting folder beside WordPress must stay where IARF has it' );
            $check( is_file( $upload['path'] ) && file_get_contents( $upload['path'] ) === $picture, 'the stored file must be the uploaded file' );
            $check( IARF_Meeting_Artifact_Media_Service::is_safe_local_path( $upload['path'] ), 'the stored file must stay accepted by the meeting download' );
        }
        break;

    case 'document_root_above_site':
        $upload = meeting_test_upload( $base, 'minutes.jpg', $picture );
        $check( is_wp_error( $upload ) && 'media_fallback_unverified' === $upload->get_error_code(), 'a meeting file must be refused when the default folder is inside the document root' );
        $check( 0 === meeting_test_copies_under( $base . '/www', $picture ), 'no meeting file may be stored where the web can reach it' );
        break;

    case 'explicit_public_folder':
        $upload = meeting_test_upload( $base, 'minutes.jpg', $picture );
        $check( is_wp_error( $upload ) && 'media_folder_public' === $upload->get_error_code(), 'a meeting folder named inside the document root must be refused' );
        $check( 0 === meeting_test_copies_under( $base . '/www', $picture ), 'no meeting file may be stored in a folder the web can reach' );
        break;

    case 'retire_verified':
        $upload = meeting_test_upload( $base, 'minutes.jpg', $picture );
        $check( is_array( $upload ), 'the upload must be stored before it can be verified' );
        if ( is_array( $upload ) ) {
            $artifact = meeting_test_register( $upload, MEETING_TEST_UUID_A, 11 );
            $check( true === IARF_Meeting_Artifact_Media_Service::retire_local_original( $artifact ), 'a local original whose stored copy reads back the same must be removed' );
            $check( ! file_exists( $upload['path'] ), 'the local original must be gone after it is retired' );
            $check( false === IARF_Media_Registry::$objects[ MEETING_TEST_UUID_A ]['metadata']['legacy_source_retained'], 'the record must say that the local original was removed' );
            $source = IARF_Meeting_Artifact_Media_Service::get_artifact_source( $artifact );
            $check( ! is_wp_error( $source ) && is_file( $source['path'] ) && file_get_contents( $source['path'] ) === $picture, 'the stored copy must serve the picture once the local original is gone' );
            $GLOBALS['wpdb']->rows = [ $artifact ];
            $registered = IARF_Meeting_Artifact_Media_Service::register_local_artifact( 11, true );
            $check( is_array( $registered ) && MEETING_TEST_UUID_A === ( $registered['uuid'] ?? '' ), 'a forced rebuild after retirement must use the existing registration, not fail on the missing local file' );
        }
        break;

    case 'retire_mismatch':
        $upload = meeting_test_upload( $base, 'changed.jpg', 'first version of the picture' );
        $check( is_array( $upload ), 'the upload must be stored before it can be verified' );
        if ( is_array( $upload ) ) {
            $artifact = meeting_test_register( $upload, MEETING_TEST_UUID_A, 12 );
            file_put_contents( $upload['path'], 'second version of the picture' );
            $result = IARF_Meeting_Artifact_Media_Service::retire_local_original( $artifact );
            $check( is_wp_error( $result ) && 'meeting_artifact_local_differs' === $result->get_error_code(), 'a local original that differs from its stored copy must be kept' );
            $check( is_file( $upload['path'] ), 'a differing local original must not be removed' );

            file_put_contents( $upload['path'], 'first version of the picture' );
            file_put_contents( meeting_test_stored_path( MEETING_TEST_UUID_A ), 'damaged stored copy' );
            $result = IARF_Meeting_Artifact_Media_Service::retire_local_original( $artifact );
            $check( is_wp_error( $result ) && 'meeting_artifact_stored_copy_differs' === $result->get_error_code(), 'a stored copy that differs from its record must not be trusted' );
            $check( is_file( $upload['path'] ), 'the local original must be kept while its stored copy is damaged' );
        }
        break;

    case 'count_only':
        $first = meeting_test_upload( $base, 'a.jpg', 'picture a' );
        $second = meeting_test_upload( $base, 'b.jpg', 'picture b' );
        $check( is_array( $first ) && is_array( $second ), 'both uploads must be stored before they can be counted' );
        if ( is_array( $first ) && is_array( $second ) ) {
            $first_artifact = meeting_test_register( $first, MEETING_TEST_UUID_A, 21 );
            $second_artifact = meeting_test_register( $second, MEETING_TEST_UUID_B, 22 );
            file_put_contents( meeting_test_stored_path( MEETING_TEST_UUID_B ), 'damaged stored copy' );
            $GLOBALS['wpdb']->rows = [ $first_artifact, $second_artifact ];

            $report = IARF_Meeting_Artifact_Media_Service::local_originals_report( false );
            $check( false === $report['applied'] && 2 === $report['local_originals'] && 1 === $report['verified'] && 1 === $report['unverified'] && 0 === $report['removed'], 'the count must report both local originals and remove nothing' );
            $check( is_file( $first['path'] ) && is_file( $second['path'] ), 'a count must not remove any local original' );

            $report = IARF_Meeting_Artifact_Media_Service::local_originals_report( true );
            $check( true === $report['applied'] && 1 === $report['removed'] && 0 === $report['failed'], 'with apply the verified original must be removed' );
            $check( ! file_exists( $first['path'] ) && is_file( $second['path'] ), 'with apply an original that cannot be verified must be kept' );
        }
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
echo "Meeting storage scenario {$scenario} passed ({$checks} checks).\n";
