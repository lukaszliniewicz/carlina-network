<?php

declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

// A site that already runs keeps its folders beside the website, whatever mode each of them has: here one at 0700, one
// at 0750 and two at 0755, all owned by the account that runs the website, in a parent folder at 0755. Each
// purpose stores, reads and deletes a file through the real storage code, and no folder changes its mode.
// The other scenarios check that a folder others can read is used and reported, and that folders the code creates
// are private from the start. Only the WordPress functions are stand-ins. Each scenario runs in its own PHP process,
// since the folder constants are read once.

const EXISTING_LAYOUT_SCENARIOS = [ 'existing_layout', 'refusals_kept', 'shared_folder_used_and_reported', 'new_folders_private' ];

// The four folders of such a site, each with a mode of its own.
const EXISTING_FOLDERS = [
    '.iarf-network-media'      => 0700,
    '.iarf-calendar-media'     => 0750,
    '.iarf-network-media-work' => 0755,
    '.iarf-network-meetings'   => 0755,
];

$scenario = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--scenario=' ) ) {
        $scenario = substr( $argument, strlen( '--scenario=' ) );
    }
}

if ( null === $scenario ) {
    $failed = [];
    foreach ( EXISTING_LAYOUT_SCENARIOS as $name ) {
        $output = [];
        $code = 0;
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --scenario=' . $name . ' 2>&1', $output, $code );
        if ( 0 !== $code ) {
            $failed[] = $name;
            fwrite( STDERR, "[{$name}] exit {$code}\n" . implode( "\n", $output ) . "\n" );
        }
    }
    if ( $failed ) {
        fwrite( STDERR, 'Existing layout test failed: ' . implode( ', ', $failed ) . "\n" );
        exit( 1 );
    }
    echo 'Existing layout test passed (' . count( EXISTING_LAYOUT_SCENARIOS ) . " scenarios).\n";
    exit( 0 );
}

if ( ! in_array( $scenario, EXISTING_LAYOUT_SCENARIOS, true ) ) {
    fwrite( STDERR, "Unknown scenario {$scenario}.\n" );
    exit( 1 );
}

// ---- Stand-ins for the WordPress functions the storage classes call. ----

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function apply_filters( $hook, $value ) { return $value; }
function add_filter( ...$arguments ) { return true; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_html__( $text, $domain = '' ) { return esc_html( $text ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_file_name( $name ) { return basename( (string) $name ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function wp_unique_filename( $dir, $name ) { return $name; }

// WordPress creates folders with the mode 0755 unless it is told otherwise.
function wp_mkdir_p( $target ) { return is_dir( $target ) || mkdir( $target, 0755, true ); }

function wp_check_filetype( $name, $mimes = [] ) {
    $extension = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
    $types = [ 'pdf' => 'application/pdf', 'jpg' => 'image/jpeg' ];
    return isset( $types[ $extension ] ) ? [ 'ext' => $extension, 'type' => $types[ $extension ] ] : [ 'ext' => '', 'type' => '' ];
}

function wp_upload_dir() {
    return [
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://site.example/wp-content/uploads',
        'error'   => false,
    ];
}

function wp_get_upload_dir() { return wp_upload_dir(); }

$GLOBALS['existing_layout_options'] = [];
function get_option( $name, $default = false ) { return $GLOBALS['existing_layout_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['existing_layout_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['existing_layout_options'] ) ) return false;
    $GLOBALS['existing_layout_options'][ $name ] = $value;
    return true;
}

// ---- The temporary tree and the checks. ----

$GLOBALS['existing_layout_scenario'] = $scenario;
$GLOBALS['existing_layout_failures'] = [];
$GLOBALS['existing_layout_checks'] = 0;

function expect( bool $condition, string $message ): void {
    $GLOBALS['existing_layout_checks']++;
    if ( ! $condition ) {
        $GLOBALS['existing_layout_failures'][] = $message;
        fwrite( STDERR, "Existing layout test ({$GLOBALS['existing_layout_scenario']}) failed: {$message}\n" );
    }
}

function mode_of( string $path ): string {
    $permissions = @fileperms( $path );
    return false === $permissions ? 'missing' : decoct( $permissions & 0777 );
}

function remove_tree( string $path ): void {
    if ( is_link( $path ) || is_file( $path ) ) {
        @unlink( $path );
        return;
    }
    if ( ! is_dir( $path ) ) {
        return;
    }
    foreach ( scandir( $path ) as $item ) {
        if ( '.' !== $item && '..' !== $item ) {
            remove_tree( $path . '/' . $item );
        }
    }
    @rmdir( $path );
}

// Build the website's folder and the folders beside it. The constants are defined here, before the classes load.
function build_live_tree( string $base, bool $with_folders ): string {
    $htdocs = $base . '/htdocs';
    $site = $htdocs . '/site';
    mkdir( $site . '/wp-content', 0755, true );
    chmod( $htdocs, 0755 );
    chmod( $site, 0755 );
    if ( $with_folders ) {
        foreach ( EXISTING_FOLDERS as $name => $mode ) {
            mkdir( $htdocs . '/' . $name, 0755 );
            chmod( $htdocs . '/' . $name, $mode );
        }
    }
    define( 'ABSPATH', $site . '/' );
    define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
    $_SERVER['DOCUMENT_ROOT'] = $site;
    return $htdocs;
}

function load_storage_classes(): void {
    $services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services';
    foreach ( [
        'class-media-storage-driver.php',
        'class-media-private-folder.php',
        'class-local-private-storage-driver.php',
        'class-encrypted-local-storage-driver.php',
        'class-media-storage-manager.php',
        'class-network-media-image-helper.php',
        'class-meeting-artifact-media-service.php',
        'class-media-site-health.php',
    ] as $file ) {
        if ( is_file( $services . '/' . $file ) ) {
            require_once $services . '/' . $file;
        }
    }
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php';
}

// The private functions of a class are run as they are written, with their arguments.
function private_call( string $class, string $method, array $arguments ) {
    return ( new ReflectionMethod( $class, $method ) )->invokeArgs( null, $arguments );
}

// ---- The purposes. Each stores, reads and deletes one file through the real storage code. ----

function check_private_media( string $base, string $content ): void {
    $driver = new IARF_Local_Private_Storage_Driver();
    $key = IARF_Media_Storage_Manager::object_key( '0f8c1b8e-2d3a-4c5b-9e6f-7a8b9c0d1e2f', 'original', 1 );
    $source = $base . '/driver-source.bin';
    file_put_contents( $source, $content );

    $stored = $driver->put( $key, $source );
    expect( ! is_wp_error( $stored ), 'private media: the driver stores its object' );

    $read = '';
    $sent = $driver->read_range( $key, 0, null, static function ( $chunk ) use ( &$read ) { $read .= $chunk; } );
    expect( ! is_wp_error( $sent ) && $read === $content, 'private media: the stored object reads back' );

    expect( true === $driver->delete( $key ) && ! $driver->exists( $key ), 'private media: the object is deleted' );
}

function check_meetings( string $base, string $content ): void {
    $upload = $base . '/meeting-upload.pdf';
    file_put_contents( $upload, $content );
    $stored = IARF_Meeting_Artifact_Media_Service::store_local_upload(
        (object) [ 'id' => 7, 'group_id' => 3 ],
        [ 'tmp_name' => $upload, 'name' => 'agenda.pdf', 'size' => strlen( $content ) ]
    );
    $path = is_array( $stored ) ? (string) ( $stored['path'] ?? '' ) : '';
    expect( '' !== $path && is_file( $path ), 'meetings: the service stores the upload' );
    expect( '' !== $path && is_file( $path ) && file_get_contents( $path ) === $content, 'meetings: the stored file reads back' );
    expect( '' !== $path && @unlink( $path ) && ! is_file( $path ), 'meetings: the stored file is deleted' );
}

function check_calendar( string $base, string $content ): void {
    $source = $base . '/picture.jpg';
    file_put_contents( $source, $content );
    $path = private_call( 'IARF_Cal_Protected_Media', 'path_for_key', [ 'live-event-5/picture.jpg', false ] );
    $copied = private_call( 'IARF_Cal_Protected_Media', 'copy_picture_file', [ $source, $path ] );
    expect( true === $copied && is_string( $path ) && is_file( $path ), 'calendar: the picture copy is stored' );
    expect( is_string( $path ) && is_file( $path ) && file_get_contents( $path ) === $content, 'calendar: the copy reads back' );
    expect( is_string( $path ) && @unlink( $path ) && ! is_file( $path ), 'calendar: the copy is deleted' );
}

// The import folder that the manager prepares; with $callers, also the folder the app media callers use.
function check_work( string $base, string $content, bool $callers ): void {
    $dir = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
    expect( is_string( $dir ) && '' !== $dir, 'work: the imports folder is prepared' );
    if ( is_string( $dir ) && '' !== $dir ) {
        file_put_contents( $dir . '/import.bin', $content );
        expect( file_get_contents( $dir . '/import.bin' ) === $content, 'work: the import reads back' );
        expect( @unlink( $dir . '/import.bin' ), 'work: the import is deleted' );
    }
    if ( ! $callers ) {
        return;
    }
    $app = IARF_Media_Storage_Manager::work_dir( 'app-media' );
    expect( '' !== $app, 'work: the app media folder is available' );
    if ( '' !== $app ) {
        wp_mkdir_p( $app . '/attachment-9' );
        file_put_contents( $app . '/attachment-9/original.bin', $content );
        expect( file_get_contents( $app . '/attachment-9/original.bin' ) === $content, 'work: the app media original reads back' );
        expect( @unlink( $app . '/attachment-9/original.bin' ), 'work: the app media original is deleted' );
    }
}

function check_existing_modes( string $htdocs, array $modes = EXISTING_FOLDERS ): void {
    foreach ( $modes as $name => $mode ) {
        expect( mode_of( $htdocs . '/' . $name ) === decoct( $mode ), "{$name} keeps its mode " . decoct( $mode ) );
    }
    expect( mode_of( $htdocs ) === '755', 'the parent folder keeps its mode 755' );
}

// The Site Health description of the folders others can open, or an empty string when the result is absent.
function folder_modes_detail(): string {
    $tests = IARF_Media_Site_Health::add_tests( [ 'direct' => [] ] );
    if ( ! isset( $tests['direct']['iarf_network_folder_modes'] ) ) {
        return '';
    }
    $result = call_user_func( $tests['direct']['iarf_network_folder_modes']['test'] );
    expect( ( $result['status'] ?? '' ) === 'recommended', 'the folder result is recommended, not critical' );
    return (string) ( $result['description'] ?? '' );
}

// ---- The scenarios. ----

$base = sys_get_temp_dir() . '/iarf-live-layout-' . $scenario . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $base, 0755, true );
register_shutdown_function( static function () use ( $base ): void {
    remove_tree( $base );
} );
$content = str_repeat( 'live layout ', 64 );

if ( 'existing_layout' === $scenario ) {
    $htdocs = build_live_tree( $base, true );
    load_storage_classes();
    check_private_media( $base, $content );
    check_meetings( $base, $content );
    check_calendar( $base, $content );
    check_work( $base, $content, true );
    check_existing_modes( $htdocs );
}

if ( 'shared_folder_used_and_reported' === $scenario ) {
    $htdocs = build_live_tree( $base, true );
    load_storage_classes();
    // The meeting folder is 0755, which is accepted, so its uploads are stored there.
    check_meetings( $base, $content );
    check_work( $base, $content, false );

    $detail = folder_modes_detail();
    expect( str_contains( $detail, $htdocs . '/.iarf-network-meetings (mode 0755)' ), 'the 0755 meeting folder is named' );
    expect( str_contains( $detail, $htdocs . '/.iarf-network-media-work (mode 0755)' ), 'the 0755 work folder is named' );
    expect( ! str_contains( $detail, $htdocs . '/.iarf-network-media (mode' ), 'the private media folder is not named' );
    expect( ! str_contains( $detail, $htdocs . '/.iarf-calendar-media (mode' ), 'the calendar folder at 0750 is not named' );
    expect( str_contains( $detail, 'set it to 0750' ), 'the result says to set the folder to 0750' );

    $private = IARF_Media_Site_Health::private_folder_result();
    expect( ( $private['status'] ?? '' ) === 'good', 'the private folder check stays good for the 0700 folder' );
    expect( IARF_Media_Private_Folder::last_check() === [], 'no web check is stored while the folders beside WordPress are used' );
    expect( get_option( IARF_Media_Private_Folder::NAME_OPTION, '' ) === '', 'no folder in the uploads directory is named while the folders beside WordPress are used' );
    check_existing_modes( $htdocs );

    // The calendar folder at 0755 is used as well, and its mode is not changed.
    chmod( $htdocs . '/.iarf-calendar-media', 0755 );
    check_calendar( $base, $content );
    expect( str_contains( folder_modes_detail(), $htdocs . '/.iarf-calendar-media (mode 0755)' ), 'the 0755 calendar folder is named' );
    check_existing_modes( $htdocs, array_merge( EXISTING_FOLDERS, [ '.iarf-calendar-media' => 0755 ] ) );
}

if ( 'refusals_kept' === $scenario ) {
    // A private media folder and an import folder that other accounts can open are refused, with their error codes,
    // and neither folder changes its mode.
    $htdocs = build_live_tree( $base, false );
    load_storage_classes();
    mkdir( $htdocs . '/.iarf-network-media-work', 0755 );
    chmod( $htdocs . '/.iarf-network-media-work', 0755 );
    foreach ( [ 0750, 0755 ] as $mode ) {
        $folder = $htdocs . '/.iarf-network-media';
        mkdir( $folder, 0755 );
        chmod( $folder, $mode );
        $source = $base . '/refused-source.bin';
        file_put_contents( $source, $content );
        $stored = ( new IARF_Local_Private_Storage_Driver() )->put( IARF_Media_Storage_Manager::object_key( '0f8c1b8e-2d3a-4c5b-9e6f-7a8b9c0d1e2f', 'original', 1 ), $source );
        expect( is_wp_error( $stored ) && 'media_storage_not_private' === $stored->get_error_code(), 'private media: a folder at ' . decoct( $mode ) . ' is refused' );
        expect( mode_of( $folder ) === decoct( $mode ), 'private media: the refused folder keeps its mode ' . decoct( $mode ) );
        remove_tree( $folder );

        $import = $htdocs . '/.iarf-network-media-work/imports';
        mkdir( $import, 0755 );
        chmod( $import, $mode );
        $prepared = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
        expect( is_wp_error( $prepared ) && 'media_work_dir_unavailable' === $prepared->get_error_code(), 'work: an import folder at ' . decoct( $mode ) . ' is refused' );
        expect( mode_of( $import ) === decoct( $mode ), 'work: the refused import folder keeps its mode ' . decoct( $mode ) );
        remove_tree( $import );
    }
}

if ( 'new_folders_private' === $scenario ) {
    $htdocs = build_live_tree( $base, false );
    load_storage_classes();
    check_private_media( $base, $content );
    check_meetings( $base, $content );
    check_calendar( $base, $content );
    check_work( $base, $content, false );

    foreach ( [ '.iarf-network-media', '.iarf-calendar-media', '.iarf-network-media-work', '.iarf-network-meetings' ] as $name ) {
        expect( mode_of( $htdocs . '/' . $name ) === '700', "{$name} is created with mode 700" );
    }
    expect( mode_of( $htdocs . '/.iarf-network-meetings/group-3' ) === '700', 'a meeting group folder is created with mode 700' );
    expect( mode_of( $htdocs . '/.iarf-network-meetings/group-3/meeting-7' ) === '700', 'a meeting folder is created with mode 700' );
    expect( mode_of( $htdocs . '/.iarf-network-media-work/imports' ) === '700', 'an import folder is created with mode 700' );
    expect( mode_of( $htdocs . '/.iarf-calendar-media/live-event-5' ) === '700', 'a calendar subfolder is created with mode 700' );

    $tests = IARF_Media_Site_Health::add_tests( [ 'direct' => [] ] );
    expect( ! isset( $tests['direct']['iarf_network_folder_modes'] ), 'no recommended result when no folder is readable by others' );
}

remove_tree( $base );

if ( $GLOBALS['existing_layout_failures'] ) {
    fwrite( STDERR, count( $GLOBALS['existing_layout_failures'] ) . " of {$GLOBALS['existing_layout_checks']} checks failed in {$scenario}.\n" );
    exit( 1 );
}
echo "Existing layout test ({$scenario}): {$GLOBALS['existing_layout_checks']} checks passed.\n";
exit( 0 );
