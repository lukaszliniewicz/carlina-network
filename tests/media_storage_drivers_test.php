<?php

declare(strict_types=1);

$test_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'iarf-media-storage-' . bin2hex( random_bytes( 6 ) );
$public_root = $test_root . DIRECTORY_SEPARATOR . 'public';
$content_root = $public_root . DIRECTORY_SEPARATOR . 'wp-content';
mkdir( $content_root, 0777, true );

define( 'ABSPATH', $public_root . DIRECTORY_SEPARATOR );
define( 'WP_CONTENT_DIR', $content_root );

$GLOBALS['iarf_test_options'] = [];

class WP_Error {
    private string $code;
    private string $message;

    public function __construct( $code, $message ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_message() {
        return $this->message;
    }
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function __( $text, $domain = '' ) {
    return $text;
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function wp_mkdir_p( $path ) {
    return is_dir( $path ) || mkdir( $path, 0777, true );
}

function wp_normalize_path( $path ) {
    return str_replace( '\\', '/', (string) $path );
}

function trailingslashit( $path ) {
    return rtrim( (string) $path, '/\\' ) . '/';
}

function untrailingslashit( $path ) {
    return rtrim( (string) $path, '/\\' );
}

function wp_upload_dir() {
    return [ 'basedir' => WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'uploads' ];
}

function get_option( $key, $default = false ) {
    return $GLOBALS['iarf_test_options'][ $key ] ?? $default;
}

function update_option( $key, $value, $autoload = null ) {
    $GLOBALS['iarf_test_options'][ $key ] = $value;
    return true;
}

function add_option( $key, $value, $deprecated = '', $autoload = 'yes' ) {
    if ( array_key_exists( $key, $GLOBALS['iarf_test_options'] ) ) return false;
    $GLOBALS['iarf_test_options'][ $key ] = $value;
    return true;
}

function get_temp_dir() {
    return sys_get_temp_dir() . DIRECTORY_SEPARATOR;
}

function apply_filters( $hook, $value ) {
    return $value;
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-local-private-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-encryption-keyring.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-encrypted-local-storage-driver.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php';

function assert_storage( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media storage driver test failed: {$message}\n" );
        cleanup_storage_test();
        exit( 1 );
    }
}

function cleanup_storage_test(): void {
    global $test_root;
    if ( ! is_dir( $test_root ) ) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $test_root, FilesystemIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $iterator as $item ) {
        if ( is_link( $item->getPathname() ) ) {
            unlink( $item->getPathname() );
        } elseif ( $item->isDir() ) {
            rmdir( $item->getPathname() );
        } else {
            unlink( $item->getPathname() );
        }
    }
    rmdir( $test_root );
}

$source = $test_root . DIRECTORY_SEPARATOR . 'source.bin';
$data = str_repeat( '0123456789abcdef', 150000 );
file_put_contents( $source, $data );
$storage_key = 'objects/a3/a3b2c1d0-1234-4abc-9def-0123456789ab/g1-original';

$private_base = $test_root . DIRECTORY_SEPARATOR . 'private';
$previous_umask = umask( 0022 );
$local = new IARF_Local_Private_Storage_Driver( $private_base );
assert_storage( $local->is_available(), 'a writable directory outside the public root must be available' );
assert_storage( ( fileperms( $private_base ) & 0777 ) === 0700, 'new private storage bases must be mode 0700 under a permissive umask' );
assert_storage( ! ( new IARF_Local_Private_Storage_Driver( WP_CONTENT_DIR . '/unsafe' ) )->is_available(), 'a directory inside wp-content must not be accepted as private' );

$unsafe_existing = $test_root . DIRECTORY_SEPARATOR . 'unsafe-existing';
mkdir( $unsafe_existing, 0755, true );
chmod( $unsafe_existing, 0755 );
$unsafe_existing_driver = new IARF_Local_Private_Storage_Driver( $unsafe_existing );
assert_storage( ! $unsafe_existing_driver->is_available(), 'existing private storage with group permissions must be rejected' );
assert_storage( ( fileperms( $unsafe_existing ) & 0777 ) === 0755, 'existing unsafe storage must not be silently chmodded' );

$symlink_target = $test_root . DIRECTORY_SEPARATOR . 'symlink-target';
$symlink_base = $test_root . DIRECTORY_SEPARATOR . 'private-link';
mkdir( $symlink_target, 0700, true );
if ( function_exists( 'symlink' ) && @symlink( $symlink_target, $symlink_base ) ) {
    assert_storage( ! ( new IARF_Local_Private_Storage_Driver( $symlink_base ) )->is_available(), 'a symlinked private base must be rejected' );
}

$local_result = $local->put( $storage_key, $source );
assert_storage( ! is_wp_error( $local_result ), 'local private storage must accept an atomic write' );
assert_storage( $local_result['checksum_sha256'] === hash( 'sha256', $data ), 'local storage must return the plaintext checksum' );
assert_storage( $local->exists( $storage_key ), 'local storage must report the stored object' );
$object_dir = $private_base . DIRECTORY_SEPARATOR . 'objects';
$shard_dir = $object_dir . DIRECTORY_SEPARATOR . 'a3';
$object_path = $shard_dir . DIRECTORY_SEPARATOR . 'a3b2c1d0-1234-4abc-9def-0123456789ab' . DIRECTORY_SEPARATOR . 'g1-original';
assert_storage( ( fileperms( $object_dir ) & 0777 ) === 0700, 'new storage key directories must be mode 0700' );
assert_storage( ( fileperms( $shard_dir ) & 0777 ) === 0700, 'new nested storage directories must be mode 0700' );
assert_storage( ( fileperms( dirname( $object_path ) ) & 0777 ) === 0700, 'new object directories must be mode 0700' );
assert_storage( ( fileperms( $object_path ) & 0777 ) === 0600, 'new canonical storage files must be mode 0600' );

$publish_method = new ReflectionMethod( 'IARF_Local_Private_Storage_Driver', 'publish_without_replace' );
$publish_method->setAccessible( true );
$collision_dir = $private_base . DIRECTORY_SEPARATOR . 'collision';
mkdir( $collision_dir, 0700, true );
chmod( $collision_dir, 0700 );
$collision_target = $collision_dir . DIRECTORY_SEPARATOR . 'winner';
$collision_temp = $collision_target . '.part-a';
file_put_contents( $collision_target, 'winner' );
file_put_contents( $collision_temp, 'candidate' );
chmod( $collision_target, 0600 );
chmod( $collision_temp, 0600 );
$collision_result = $publish_method->invoke( $local, 'collision/winner', $collision_target, $collision_temp, $private_base, hash( 'sha256', 'candidate' ) );
assert_storage( is_wp_error( $collision_result ) && $collision_result->get_error_code() === 'media_storage_key_collision', 'a distinct concurrent winner must be rejected without replacement' );
assert_storage( hash_file( 'sha256', $collision_target ) === hash( 'sha256', 'winner' ), 'a distinct concurrent winner must remain intact' );
assert_storage( ! file_exists( $collision_temp ), 'a rejected concurrent candidate must be cleaned up' );

$identical_target = $collision_dir . DIRECTORY_SEPARATOR . 'identical';
$identical_temp = $identical_target . '.part-b';
file_put_contents( $identical_target, 'same' );
file_put_contents( $identical_temp, 'same' );
chmod( $identical_target, 0600 );
chmod( $identical_temp, 0600 );
$identical_result = $publish_method->invoke( $local, 'collision/identical', $identical_target, $identical_temp, $private_base, hash( 'sha256', 'same' ) );
assert_storage( ! is_wp_error( $identical_result ), 'identical concurrent writers must both succeed' );
assert_storage( hash_file( 'sha256', $identical_target ) === hash( 'sha256', 'same' ), 'an identical concurrent winner must remain intact' );
assert_storage( ! file_exists( $identical_temp ), 'an accepted concurrent candidate must be cleaned up' );

chmod( $shard_dir, 0755 );
assert_storage( ! $local->exists( $storage_key ), 'existing unsafe nested directories must fail closed' );
assert_storage( ( fileperms( $shard_dir ) & 0777 ) === 0755, 'existing unsafe nested directories must not be silently chmodded' );
chmod( $shard_dir, 0700 );

$missing_parent = $private_base . DIRECTORY_SEPARATOR . 'missing';
$unrelated_path = $missing_parent . DIRECTORY_SEPARATOR . 'file';
mkdir( $missing_parent, 0700, true );
chmod( $missing_parent, 0700 );
file_put_contents( $unrelated_path, 'unrelated' );
chmod( $unrelated_path, 0600 );
assert_storage( ! $local->exists( 'missing/nested/file' ), 'missing nested keys must preserve every path component' );
assert_storage( $local->delete( 'missing/nested/file' ), 'deleting a missing nested key must remain idempotent' );
assert_storage( is_file( $unrelated_path ), 'missing nested key deletion must not remove a shorter unrelated path' );
assert_storage( is_wp_error( $local->put( $storage_key, __FILE__ ) ), 'immutable local keys must reject different data' );
assert_storage( is_wp_error( $local->put( '../escape', $source ) ), 'local storage keys must reject parent traversal' );

$nested_symlink = $private_base . DIRECTORY_SEPARATOR . 'linked-objects';
if ( function_exists( 'symlink' ) && @symlink( $symlink_target, $nested_symlink ) ) {
    assert_storage( is_wp_error( $local->put( 'linked-objects/file', $source ) ), 'storage keys must reject symlinked directory components' );
}

$local_range = '';
$range_offset = 1048500;
$range_length = 4096;
$read = $local->read_range( $storage_key, $range_offset, $range_length, static function( $chunk ) use ( &$local_range ) {
    $local_range .= $chunk;
} );
assert_storage( $read === $range_length, 'local storage must report the delivered range length' );
assert_storage( $local_range === substr( $data, $range_offset, $range_length ), 'local storage must deliver exact cross-boundary ranges' );

if ( function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
    $encrypted_base = WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'encrypted';
    $encrypted = new IARF_Encrypted_Local_Storage_Driver( $encrypted_base );
    assert_storage( $encrypted->is_available(), 'encrypted fallback must initialize when Sodium is available' );
    $encrypted_result = $encrypted->put( $storage_key, $source );
    assert_storage( ! is_wp_error( $encrypted_result ), 'encrypted fallback must accept an atomic write' );
    assert_storage( $encrypted_result['bytes'] === strlen( $data ), 'encrypted storage must retain the plaintext byte length' );
    assert_storage( $encrypted_result['encryption_key_id'] !== '', 'encrypted storage must record a key identifier' );
    $encrypted_repeat = $encrypted->put( $storage_key, $source );
    assert_storage( ! is_wp_error( $encrypted_repeat ) && $encrypted_repeat['checksum_sha256'] === $encrypted_result['checksum_sha256'], 'encrypted writes must be idempotent after an interrupted registry update' );

    $encrypted_file = glob( $encrypted_base . DIRECTORY_SEPARATOR . 'objects' . DIRECTORY_SEPARATOR . 'a3' . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*.enc' )[0] ?? '';
    assert_storage( is_file( $encrypted_file ), 'encrypted storage must create a ciphertext object' );
    $ciphertext = file_get_contents( $encrypted_file );
    assert_storage( strpos( $ciphertext, substr( $data, 1000, 128 ) ) === false, 'ciphertext must not expose plaintext samples' );

    $encrypted_range = '';
    $read = $encrypted->read_range( $storage_key, $range_offset, $range_length, static function( $chunk ) use ( &$encrypted_range ) {
        $encrypted_range .= $chunk;
    } );
    assert_storage( $read === $range_length, 'encrypted storage must report the delivered range length' );
    assert_storage( $encrypted_range === substr( $data, $range_offset, $range_length ), 'encrypted storage must decrypt only the requested cross-chunk range' );

    $materialized = $encrypted->materialize( $storage_key );
    assert_storage( ! is_wp_error( $materialized ) && hash_file( 'sha256', $materialized['path'] ) === hash( 'sha256', $data ), 'encrypted objects must materialize with verified plaintext' );
    unlink( $materialized['path'] );

    $tamper = fopen( $encrypted_file, 'r+b' );
    fseek( $tamper, -20, SEEK_END );
    $byte = fread( $tamper, 1 );
    fseek( $tamper, -1, SEEK_CUR );
    fwrite( $tamper, chr( ord( $byte ) ^ 0x01 ) );
    fclose( $tamper );
    $tampered = $encrypted->read_range( $storage_key, strlen( $data ) - 100, 100, static function() {} );
    assert_storage( is_wp_error( $tampered ) && $tampered->get_error_code() === 'media_storage_integrity_failed', 'tampered encrypted chunks must fail authentication' );
}

umask( $previous_umask );

$object_key = IARF_Media_Storage_Manager::object_key( 'a3b2c1d0-1234-4abc-9def-0123456789ab', 'medium', 2 );
assert_storage( $object_key === 'objects/a3/a3b2c1d0-1234-4abc-9def-0123456789ab/g2-medium', 'storage manager keys must be deterministic and generation-scoped' );

cleanup_storage_test();
echo "Media storage driver test passed.\n";
