<?php

declare(strict_types=1);

// A work folder that is refused gives no path to the callers that write derivatives, read staged sources or repair
// attachment paths. Each scenario runs as a child process with its own WordPress paths, on real folders.

const WORK_FOLDER_SCENARIOS = [ 'iarf_layout', 'document_root_above_site' ];

$scenario = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--scenario=' ) ) {
        $scenario = substr( $argument, strlen( '--scenario=' ) );
    }
}

if ( null === $scenario ) {
    $failed = [];
    foreach ( WORK_FOLDER_SCENARIOS as $name ) {
        $output = [];
        $code = 0;
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --scenario=' . $name . ' 2>&1', $output, $code );
        if ( 0 !== $code ) {
            $failed[] = $name;
            fwrite( STDERR, "[{$name}] exit {$code}\n" . implode( "\n", $output ) . "\n" );
        }
    }
    if ( $failed ) {
        fwrite( STDERR, 'Work folder refusal test failed: ' . implode( ', ', $failed ) . "\n" );
        exit( 1 );
    }
    echo 'Work folder refusal test passed (' . count( WORK_FOLDER_SCENARIOS ) . " scenarios).\n";
    exit( 0 );
}

$base = sys_get_temp_dir() . '/iarf-work-folder-' . $scenario . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $base, 0700, true );

if ( 'iarf_layout' === $scenario ) {
    // The site as IARF runs it: the folders beside it, and the document root is the site folder.
    $site = $base . '/home/u/htdocs/site';
    mkdir( $site . '/wp-content', 0755, true );
    define( 'ABSPATH', $site . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    $_SERVER['DOCUMENT_ROOT'] = $site;
} else {
    // A subdirectory install: the default work folder lies inside the document root, so it is refused.
    $site = $base . '/www/site';
    mkdir( $site . '/wp-content/uploads', 0755, true );
    define( 'ABSPATH', $site . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    $_SERVER['DOCUMENT_ROOT'] = $base . '/www';
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services';
require_once $services . '/class-media-storage-driver.php';
require_once $services . '/class-media-private-folder.php';
require_once $services . '/class-local-private-storage-driver.php';
require_once $services . '/class-encrypted-local-storage-driver.php';
require_once $services . '/class-media-storage-manager.php';
require_once $services . '/class-network-media-image-helper.php';
require_once $services . '/class-media-derivative-service.php';
require_once $services . '/class-meeting-artifact-media-service.php';
require_once $services . '/class-group-avatar-derivative-service.php';
require_once $services . '/class-protected-media-attached-file-repair.php';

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
function wp_generate_uuid4() { return '3f1c2d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f'; }
function wp_upload_dir() {
    return [
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://site.example/wp-content/uploads',
        'error'   => false,
    ];
}
function get_option( $name, $default = false ) { return $GLOBALS['work_test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['work_test_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['work_test_options'] ?? [] ) ) return false;
    $GLOBALS['work_test_options'][ $name ] = $value;
    return true;
}
$GLOBALS['work_test_options'] = [];

// The group is private, so the legacy avatars are staged; the staged source is set by the test.
function groups_get_group( $group_id ) { return (object) [ 'id' => (int) $group_id, 'status' => 'private' ]; }
function groups_get_groupmeta( $group_id, $key = '', $single = false ) {
    return $GLOBALS['work_test_staged'] ?? '';
}

function work_folder_call( string $class, string $method, ...$args ) {
    return ( new ReflectionMethod( $class, $method ) )->invokeArgs( null, $args );
}

$failures = [];
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "Work folder refusal test failed: {$message}\n" );
    }
};

// A picture that sits outside the quarantine folder, as a staged source written by an earlier save would name it.
$outside = $base . '/outside';
mkdir( $outside, 0755, true );
imagepng( imagecreatetruecolor( 2, 2 ), $outside . '/avatar.png' );
$GLOBALS['work_test_staged'] = [ 'path' => $outside . '/avatar.png' ];

if ( 'iarf_layout' === $scenario ) {
    $folder = $base . '/home/u/htdocs/.iarf-network-media-work';
    $check( str_starts_with( (string) work_folder_call( 'IARF_Media_Derivative_Service', 'attachment_dir', 5 ), $folder . '/app-media/attachment-5' ), 'the app media folder must stay where IARF has it' );
    $check( str_starts_with( (string) work_folder_call( 'IARF_Meeting_Artifact_Media_Service', 'artifact_derivative_dir', 5 ), $folder . '/meeting-artifacts/artifact-5' ), 'the meeting derivative folder must stay where IARF has it' );
    $check( str_starts_with( (string) work_folder_call( 'IARF_Group_Avatar_Derivative_Service', 'derivative_dir', 3 ), $folder . '/group-avatars/group-3' ), 'the group avatar folder must stay where IARF has it' );
    $check( $folder === IARF_Protected_Media_Attached_File_Repair::work_base_dir(), 'the repair tool must read the folder IARF has' );
    $check( null === work_folder_call( 'IARF_Group_Avatar_Derivative_Service', 'get_staged_source', 3 ), 'a staged source outside the quarantine folder must not be accepted' );
    $check( null === work_folder_call( 'IARF_Media_Storage_Manager', 'work_refusal' ), 'the work folder of the IARF layout must not be refused' );
    $check( 'Could not create Network derivative directory.' === work_folder_call( 'IARF_Media_Derivative_Service', 'folder_refusal_message' ), 'a picture whose folder is not refused keeps the plain message' );
} else {
    $check( '' === work_folder_call( 'IARF_Media_Derivative_Service', 'attachment_dir', 5 ), 'no app media folder may be given while the work folder is refused' );
    $check( '' === work_folder_call( 'IARF_Meeting_Artifact_Media_Service', 'artifact_derivative_dir', 5 ), 'no meeting derivative folder may be given while the work folder is refused' );
    $check( '' === work_folder_call( 'IARF_Group_Avatar_Derivative_Service', 'derivative_dir', 3 ), 'no group avatar folder may be given while the work folder is refused' );
    $check( '' === IARF_Protected_Media_Attached_File_Repair::work_base_dir(), 'the repair tool must not repair paths when the work folder is refused' );
    $check( null === work_folder_call( 'IARF_Group_Avatar_Derivative_Service', 'get_staged_source', 3 ), 'a staged source must not be accepted when the quarantine folder is refused' );
    $refusal = work_folder_call( 'IARF_Media_Storage_Manager', 'work_refusal' );
    $check( is_wp_error( $refusal ), 'the work folder must report its refusal when it lies under the document root' );
    $check( is_wp_error( $refusal ) && $refusal->get_error_message() === work_folder_call( 'IARF_Media_Derivative_Service', 'folder_refusal_message' ), 'a picture must be told why its folder is refused' );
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
echo "Work folder refusal scenario {$scenario} passed ({$checks} checks).\n";
