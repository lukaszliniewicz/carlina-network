<?php

declare(strict_types=1);

// The fallback folder for protected files is trusted only when the web server does not return a test file from it.
// Two real web servers run here, PHP's built-in server: one serves every file, as a server that ignores the
// folder rules would, and one refuses the folder, as a server that honours them would. The probe and the Site
// Health result run over real HTTP, with the real folders and permissions of a WordPress tree whose parent folder
// the website cannot write to.

if ( ! function_exists( 'stream_socket_server' ) || ! function_exists( 'proc_open' ) ) {
    fwrite( STDERR, "The fallback check test needs stream sockets and proc_open.\n" );
    exit( 1 );
}
if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
    echo "Fallback check test skipped: root ignores the folder permissions this test depends on.\n";
    exit( 0 );
}

$base = sys_get_temp_dir() . '/iarf-fallback-check-' . bin2hex( random_bytes( 4 ) );
$www = $base . '/www';
$site = $www . '/site';
mkdir( $site . '/wp-content/uploads', 0755, true );
define( 'ABSPATH', $site . '/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
$_SERVER['DOCUMENT_ROOT'] = $site;

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-private-folder.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-site-health.php';

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '' ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function apply_filters( $hook, $value ) { return $value; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', (string) $path ); }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function wp_mkdir_p( $target ) { return is_dir( $target ) || mkdir( $target, 0755, true ); }

$GLOBALS['fallback_test_options'] = [];
function get_option( $name, $default = false ) { return $GLOBALS['fallback_test_options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['fallback_test_options'][ $name ] = $value; return true; }
function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $name, $GLOBALS['fallback_test_options'] ) ) return false;
    $GLOBALS['fallback_test_options'][ $name ] = $value;
    return true;
}

function wp_upload_dir() {
    return [
        'basedir' => ABSPATH . 'wp-content/uploads',
        'baseurl' => $GLOBALS['fallback_test_base_url'],
        'error'   => false,
    ];
}

// A real HTTP request: the body comes back for any status, a refused connection is an error.
function wp_remote_get( $url, $args = [] ) {
    $context = stream_context_create( [ 'http' => [
        'method'        => 'GET',
        'timeout'       => (int) ( $args['timeout'] ?? 5 ),
        'ignore_errors' => true,
        'follow_location' => 0,
    ] ] );
    $body = @file_get_contents( $url, false, $context );
    if ( false === $body ) {
        return new WP_Error( 'http_request_failed', 'The connection to the test address failed.' );
    }
    $status = 0;
    foreach ( $http_response_header ?? [] as $line ) {
        if ( preg_match( '#^HTTP/\S+\s+(\d{3})#', $line, $match ) ) {
            $status = (int) $match[1];
        }
    }
    return [ 'response' => [ 'code' => $status ], 'body' => $body ];
}
function wp_remote_retrieve_response_code( $response ) { return (int) ( $response['response']['code'] ?? 0 ); }
function wp_remote_retrieve_body( $response ) { return (string) ( $response['body'] ?? '' ); }

function fallback_test_free_port(): int {
    $server = stream_socket_server( 'tcp://127.0.0.1:0' );
    $name = (string) stream_socket_get_name( $server, false );
    fclose( $server );
    return (int) substr( $name, strrpos( $name, ':' ) + 1 );
}

// The router refuses the fallback folders, as a server with the rules closes them.
file_put_contents( $site . '/router-served.php', "<?php\nreturn false;\n" );
file_put_contents( $site . '/router-closed.php', "<?php\nif ( preg_match( '#^/wp-content/uploads/[a-f0-9]{32}/#', \$_SERVER['REQUEST_URI'] ) ) {\n    http_response_code( 403 );\n    echo 'Forbidden';\n    return true;\n}\nreturn false;\n" );

function fallback_test_start_server( string $docroot, string $router, int $port ) {
    $process = proc_open(
        [ PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docroot, $router ],
        [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', '/dev/null', 'a' ], 2 => [ 'file', '/dev/null', 'a' ] ],
        $pipes
    );
    for ( $attempt = 0; $attempt < 100; $attempt++ ) {
        $socket = @fsockopen( '127.0.0.1', $port, $code, $message, 0.2 );
        if ( $socket ) {
            fclose( $socket );
            return $process;
        }
        usleep( 50000 );
    }
    proc_terminate( $process );
    return null;
}

$failures = [];
$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "Fallback check test failed: {$message}\n" );
    }
};

$served_port = fallback_test_free_port();
$closed_port = fallback_test_free_port();
$served = fallback_test_start_server( $site, $site . '/router-served.php', $served_port );
$closed = fallback_test_start_server( $site, $site . '/router-closed.php', $closed_port );
$check( null !== $served && null !== $closed, 'the two test web servers must start' );

// The parent folder is read-only for the website, so the folder beside WordPress cannot be made.
chmod( $www, 0555 );

if ( $served && $closed ) {
    $GLOBALS['fallback_test_base_url'] = 'http://127.0.0.1:' . $served_port . '/wp-content/uploads';
    $root = IARF_Media_Private_Folder::fallback_root();
    $check( is_string( $root ), 'the fallback folder must be created in the uploads directory' );

    if ( is_string( $root ) ) {
        $probe = IARF_Media_Site_Health::probe_fallback_root( $root );
        $check( 'served' === $probe['result'], 'a server that returns the test file must be reported as serving the folder, got ' . $probe['result'] );
        $check( [] === glob( $root . '/probe-*' ), 'the test file must be removed after the probe' );

        $result = IARF_Media_Site_Health::private_folder_result();
        $check( 'critical' === $result['status'], 'Site Health must turn red when the web serves the fallback, got ' . $result['status'] );
        $check( false === IARF_Media_Private_Folder::fallback_verified( $root ), 'a served fallback must not be verified' );

        $GLOBALS['fallback_test_base_url'] = 'http://127.0.0.1:' . $closed_port . '/wp-content/uploads';
        $probe = IARF_Media_Site_Health::probe_fallback_root( $root );
        $check( 'closed' === $probe['result'], 'a server that refuses the folder must be reported as closed, got ' . $probe['result'] );
        $result = IARF_Media_Site_Health::private_folder_result();
        $check( 'good' === $result['status'], 'Site Health must be green when the web refuses the fallback, got ' . $result['status'] );
        $check( IARF_Media_Private_Folder::fallback_verified( $root ), 'a closed fallback must be verified for the uploads' );

        $dead_port = fallback_test_free_port();
        $GLOBALS['fallback_test_base_url'] = 'http://127.0.0.1:' . $dead_port . '/wp-content/uploads';
        $result = IARF_Media_Site_Health::private_folder_result();
        $check( 'recommended' === $result['status'], 'a check that gets no answer must be an advisory, got ' . $result['status'] );
        $check( ! IARF_Media_Private_Folder::fallback_verified( $root ), 'a check without an answer must not verify the fallback' );
    }
}

if ( $served ) {
    proc_terminate( $served );
    proc_close( $served );
}
if ( $closed ) {
    proc_terminate( $closed );
    proc_close( $closed );
}
chmod( $www, 0700 );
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
echo "Fallback check test passed ({$checks} checks).\n";
