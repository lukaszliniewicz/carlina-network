<?php

declare(strict_types=1);

// Protected files are kept in a folder that no other account can use and that the web does not reach. Each
// scenario runs in its own PHP process, since the folder constants are read once. A scenario builds a real
// tree in a temporary folder with real permissions and runs the real storage classes over it: private
// folders beside the site, a WordPress folder owned by root, a parent folder the website cannot write to, and a default
// folder that the web can reach. Only the WordPress functions are stand-ins.

const PRIVATE_FOLDER_SCENARIOS = [ 'folders_beside_site', 'root_owned_site', 'parent_unwritable', 'web_reachable_default', 'explicit_web_folder', 'shared_folder' ];

$scenario = null;
foreach ( array_slice( $argv, 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--scenario=' ) ) {
        $scenario = substr( $argument, strlen( '--scenario=' ) );
    }
}

if ( null === $scenario ) {
    $failed = [];
    foreach ( PRIVATE_FOLDER_SCENARIOS as $name ) {
        $output = [];
        $code = 0;
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --scenario=' . $name . ' 2>&1', $output, $code );
        if ( 0 !== $code ) {
            $failed[] = $name;
            fwrite( STDERR, "[{$name}] exit {$code}\n" . implode( "\n", $output ) . "\n" );
        }
    }
    if ( $failed ) {
        fwrite( STDERR, 'Private folder test failed: ' . implode( ', ', $failed ) . "\n" );
        exit( 1 );
    }
    echo 'Private folder test passed (' . count( PRIVATE_FOLDER_SCENARIOS ) . " scenarios).\n";
    exit( 0 );
}

if ( ! in_array( $scenario, PRIVATE_FOLDER_SCENARIOS, true ) ) {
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
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }

function wp_mkdir_p( $target ) {
    $target = (string) $target;
    return is_dir( $target ) || mkdir( $target, 0755, true );
}

$GLOBALS['private_folder_options'] = [];
function get_option( $name, $default = false ) { return $GLOBALS['private_folder_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['private_folder_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['private_folder_options'] ) ) return false;
    $GLOBALS['private_folder_options'][ $name ] = $value;
    return true;
}

function wp_upload_dir() {
    return [
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => 'https://site.example/wp-content/uploads',
        'error'   => false,
    ];
}

// ---- The temporary tree for this scenario. ----

$failures = [];
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "Private folder test ({$GLOBALS['private_folder_scenario']}) failed: {$message}\n" );
    }
};
$GLOBALS['private_folder_scenario'] = $scenario;

$root = sys_get_temp_dir() . '/iarf-private-folder-' . $scenario . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $root, 0700 );
$cleanup = [];

function private_folder_test_tree( string $path ): void {
    if ( ! is_dir( $path ) ) mkdir( $path, 0755, true );
}

$skip_as_root = function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() && 'parent_unwritable' === $scenario;
if ( $skip_as_root ) {
    echo "[{$scenario}] skipped: root ignores the folder permissions this scenario depends on.\n";
    exit( 0 );
}

switch ( $scenario ) {
    case 'folders_beside_site':
        // The site folder with the private folders beside it.
        define( 'ABSPATH', $root . '/home/u/htdocs/site/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $root . '/home/u/htdocs/site';
        private_folder_test_tree( WP_CONTENT_DIR . '/uploads' );
        break;

    case 'root_owned_site':
        // WordPress files owned by root, as a deploy user or root installs them, with PHP running as another account.
        define( 'ABSPATH', '/var/tmp/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        define( 'IARF_NETWORK_MEDIA_PRIVATE_DIR', $root . '/private' );
        $_SERVER['DOCUMENT_ROOT'] = '/var/tmp/www';
        break;

    case 'parent_unwritable':
        // The folder beside WordPress cannot be created, as the parent folder is read-only for the website.
        define( 'ABSPATH', $root . '/www/wp/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $root . '/www/wp';
        private_folder_test_tree( WP_CONTENT_DIR . '/uploads' );
        chmod( $root . '/www', 0555 );
        $cleanup[] = $root . '/www';
        break;

    case 'web_reachable_default':
        // WordPress lives in a subfolder of the document root, so the folder beside it is inside the web's reach.
        define( 'ABSPATH', $root . '/www/wp/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $root . '/www';
        private_folder_test_tree( WP_CONTENT_DIR . '/uploads' );
        break;

    case 'explicit_web_folder':
        // A folder the site was told to use is inside the document root: it is refused, and not created.
        define( 'ABSPATH', $root . '/www/wp/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        define( 'IARF_NETWORK_MEDIA_PRIVATE_DIR', $root . '/www/private-explicit' );
        define( 'IARF_NETWORK_MEDIA_WORK_DIR', $root . '/www/work-explicit' );
        $_SERVER['DOCUMENT_ROOT'] = $root . '/www';
        private_folder_test_tree( WP_CONTENT_DIR . '/uploads' );
        break;

    case 'shared_folder':
        // A folder that exists with a mode other accounts can use is not changed, and not used.
        define( 'ABSPATH', $root . '/home/u/htdocs/site/' );
        define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
        $_SERVER['DOCUMENT_ROOT'] = $root . '/home/u/htdocs/site';
        private_folder_test_tree( WP_CONTENT_DIR . '/uploads' );
        private_folder_test_tree( $root . '/home/u/htdocs/.iarf-network-media' );
        chmod( $root . '/home/u/htdocs/.iarf-network-media', 0755 );
        break;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-private-folder.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-local-private-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php';

$source = $root . '/source.jpg';
file_put_contents( $source, str_repeat( 'protected picture bytes', 40 ) );
$key = IARF_Media_Storage_Manager::object_key( 'a3b2c1d0-1234-4abc-9def-0123456789ab', 'original', 1 );
$fallback_root = static function () {
    $root = IARF_Media_Private_Folder::fallback_root();
    return is_wp_error( $root ) ? '' : $root;
};

$driver = new IARF_Local_Private_Storage_Driver();

switch ( $scenario ) {
    case 'folders_beside_site':
        $default = $root . '/home/u/htdocs/.iarf-network-media';
        $stored = $driver->put( $key, $source );
        $check( is_array( $stored ), 'the private storage must accept the live layout: ' . ( is_wp_error( $stored ) ? $stored->get_error_message() : '' ) );
        $check( is_file( $default . '/objects/a3/a3b2c1d0-1234-4abc-9def-0123456789ab/g1-original' ), 'the object must be kept in the folder beside the site, where it is kept today' );
        $check( ( fileperms( $default ) & 0777 ) === 0700, 'the folder beside the site must be private' );
        $check( ! isset( $GLOBALS['private_folder_options'][ IARF_Media_Private_Folder::NAME_OPTION ] ), 'the uploads fallback must not be set up on the live layout' );
        $again = new IARF_Local_Private_Storage_Driver();
        $check( $again->exists( $key ), 'a later request must find the same object in the same folder' );
        $check( IARF_Media_Storage_Manager::work_dir( 'imports' ) === $root . '/home/u/htdocs/.iarf-network-media-work/imports', 'the work folder must keep its place beside the site' );
        $prepared = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
        $check( is_string( $prepared ) && is_dir( $prepared ) && ( fileperms( $prepared ) & 0777 ) === 0700, 'the work folder must be prepared private beside the site' );
        $check( true === IARF_Media_Storage_Manager::work_dir_health( 'imports' )['ready'], 'the work folder must report ready' );
        // A link inside the site that points at the content folder is public, though its name is not.
        symlink( WP_CONTENT_DIR, $root . '/home/u/htdocs/linked-content' );
        $check( IARF_Media_Private_Folder::is_public( $root . '/home/u/htdocs/linked-content/x' ), 'a link to a public folder must be public' );
        $check( ! IARF_Media_Private_Folder::is_public( $default . '/objects' ), 'the folder beside the site is not public' );
        break;

    case 'root_owned_site':
        $check( true === $driver->is_available(), 'a folder owned by another account must not block protected storage' );
        $stored = $driver->put( $key, $source );
        $check( is_array( $stored ) && is_file( $root . '/private/objects/a3/a3b2c1d0-1234-4abc-9def-0123456789ab/g1-original' ), 'the object must be kept in the configured private folder' );
        break;

    case 'parent_unwritable':
        $check( is_wp_error( IARF_Media_Private_Folder::choose( '', $root . '/www/.iarf-network-media', 'private-media' ) ), 'with no checked fallback, protected files must be refused' );
        $refused = $driver->put( $key, $source );
        $check( is_wp_error( $refused ), 'protected files must be refused until the fallback folder is checked' );
        $check( ! file_exists( $root . '/www/.iarf-network-media' ), 'the folder beside the site must not be created where its parent cannot be written' );
        $root_dir = $fallback_root();
        $check( '' !== $root_dir, 'the fallback folder must be created inside the uploads directory' );
        if ( '' !== $root_dir ) {
            $check( is_file( $root_dir . '/index.html' ) && '' === file_get_contents( $root_dir . '/index.html' ), 'the fallback must have an empty index' );
            $check( str_contains( (string) file_get_contents( $root_dir . '/.htaccess' ), 'Require all denied' ), 'the fallback must carry the Apache rules' );
            $check( str_contains( (string) file_get_contents( $root_dir . '/web.config' ), 'accessType="Deny"' ), 'the fallback must carry the IIS rules' );
            $check( 0700 === ( fileperms( $root_dir ) & 0777 ), 'the fallback folder must be private to the account' );
            $name = basename( $root_dir );
            $check( 32 === strlen( $name ) && ctype_xdigit( $name ), 'the fallback folder must have a random name' );
            IARF_Media_Private_Folder::record_check( $root_dir, 'served' );
            $check( false === $driver->is_available(), 'a fallback that the web serves must keep protected files refused' );
            IARF_Media_Private_Folder::record_check( $root_dir, 'closed' );
            $stored = $driver->put( $key, $source );
            $check( is_array( $stored ) && is_file( $root_dir . '/private-media/objects/a3/a3b2c1d0-1234-4abc-9def-0123456789ab/g1-original' ), 'once checked closed, protected files go in the fallback' );
            $check( '' !== IARF_Media_Storage_Manager::work_dir( 'imports' ) && str_starts_with( IARF_Media_Storage_Manager::work_dir( 'imports' ), $root_dir . '/work/' ), 'the work folder must use the checked fallback' );
        }
        break;

    case 'web_reachable_default':
        $check( false === $driver->is_available() || is_wp_error( $driver->put( $key, $source ) ), 'a folder the web reaches must never receive protected files' );
        $check( ! file_exists( $root . '/www/.iarf-network-media' ), 'the folder inside the document root must not be created' );
        $check( ! file_exists( $root . '/www/.iarf-network-media-work' ), 'the work folder inside the document root must not be created' );
        $prepared = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
        $check( is_wp_error( $prepared ), 'work folders must be refused where the web reaches the default folder' );
        $check( '' === IARF_Media_Storage_Manager::work_dir( 'imports' ), 'no work path may be given out inside the document root' );
        $check( ! file_exists( $root . '/www/.iarf-network-media-work' ), 'no folder may be created inside the document root by the work path' );
        $root_dir = $fallback_root();
        if ( '' !== $root_dir ) {
            IARF_Media_Private_Folder::record_check( $root_dir, 'closed' );
            $stored = $driver->put( $key, $source );
            $check( is_array( $stored ) && is_file( $root_dir . '/private-media/objects/a3/a3b2c1d0-1234-4abc-9def-0123456789ab/g1-original' ), 'once checked closed, the fallback takes the protected files' );
        }
        $check( ! file_exists( $root . '/www/.iarf-network-media' ), 'the folder inside the document root must stay absent after the fallback is used' );
        break;

    case 'explicit_web_folder':
        $check( is_wp_error( IARF_Media_Private_Folder::choose( $root . '/www/private-explicit', '', 'private-media' ) ), 'a configured folder inside the document root must be refused' );
        $check( false === $driver->is_available(), 'the private storage must not accept a configured folder inside the document root' );
        $check( ! file_exists( $root . '/www/private-explicit' ), 'a refused configured folder must not be created' );
        $prepared = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
        $check( is_wp_error( $prepared ), 'the work folder must be refused when its configured folder is inside the document root' );
        $check( ! file_exists( $root . '/www/work-explicit' ), 'a refused work folder must not be created' );
        break;

    case 'shared_folder':
        $folder = $root . '/home/u/htdocs/.iarf-network-media';
        $check( false === $driver->is_available(), 'a folder that other accounts can use must not be accepted' );
        clearstatcache();
        $check( ( fileperms( $folder ) & 0777 ) === 0755, 'a folder that other accounts can use must not be changed' );
        break;
}

foreach ( $cleanup as $path ) {
    chmod( $path, 0700 );
}
// Remove the temporary tree; the root-owned fixture is only read.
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
if ( str_starts_with( $root, sys_get_temp_dir() ) ) {
    chmod( $root, 0700 );
    $remove( $root );
}

if ( $failures ) {
    exit( 1 );
}
echo "[{$scenario}] {$checks} checks passed.\n";
