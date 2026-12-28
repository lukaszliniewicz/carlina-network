<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-media-private-folder.php';

class IARF_Local_Private_Storage_Driver implements IARF_Media_Storage_Driver {
    const PRIVATE_DIRECTORY_MODE = 0700;
    const PRIVATE_FILE_MODE = 0600;

    private $base_dir;

    public function __construct( $base_dir = '' ) {
        $this->base_dir = (string) $base_dir;
    }

    public function id() {
        return 'local_private';
    }

    public function is_available() {
        $base = $this->ensure_base_dir();
        return ! is_wp_error( $base );
    }

    public function put( $storage_key, $source_path ) {
        $source_path = (string) $source_path;
        if ( ! is_file( $source_path ) || ! is_readable( $source_path ) ) {
            return new WP_Error( 'media_storage_source_missing', 'The source file cannot be read.' );
        }

        $base = $this->ensure_base_dir();
        if ( is_wp_error( $base ) ) return $base;

        $target = $this->resolve_path( $storage_key, true );
        if ( is_wp_error( $target ) ) {
            return $target;
        }

        $expected_checksum = hash_file( 'sha256', $source_path );
        if ( is_file( $target ) ) {
            $target_safety = self::verify_private_file( $target, $base );
            if ( is_wp_error( $target_safety ) ) return $target_safety;
            if ( hash_file( 'sha256', $target ) === $expected_checksum ) {
                return $this->write_result( $storage_key, $target, $expected_checksum );
            }
            return new WP_Error( 'media_storage_key_collision', 'The immutable storage key already contains different data.' );
        }

        $temporary = $target . '.part-' . bin2hex( random_bytes( 8 ) );
        $input = fopen( $source_path, 'rb' );
        $output = fopen( $temporary, 'xb' );
        if ( false === $input || false === $output ) {
            if ( is_resource( $input ) ) fclose( $input );
            if ( is_resource( $output ) ) fclose( $output );
            @unlink( $temporary );
            return new WP_Error( 'media_storage_write_open_failed', 'Could not open the atomic storage write.' );
        }

        if ( ! self::secure_new_file( $temporary, $output ) ) {
            fclose( $input );
            fclose( $output );
            @unlink( $temporary );
            return new WP_Error( 'media_storage_file_protection_failed', 'Could not protect the atomic storage write.' );
        }

        $hash = hash_init( 'sha256' );
        $bytes = 0;
        while ( ! feof( $input ) ) {
            $chunk = fread( $input, 1024 * 1024 );
            if ( false === $chunk ) {
                fclose( $input );
                fclose( $output );
                @unlink( $temporary );
                return new WP_Error( 'media_storage_read_failed', 'Could not read the source file.' );
            }
            if ( '' === $chunk ) continue;
            hash_update( $hash, $chunk );
            $written = fwrite( $output, $chunk );
            if ( false === $written || $written !== strlen( $chunk ) ) {
                fclose( $input );
                fclose( $output );
                @unlink( $temporary );
                return new WP_Error( 'media_storage_write_failed', 'Could not complete the atomic storage write.' );
            }
            $bytes += $written;
        }
        fclose( $input );
        if ( function_exists( 'fsync' ) ) fsync( $output );
        fclose( $output );

        $checksum = hash_final( $hash );
        if ( $checksum !== $expected_checksum
            || $bytes !== filesize( $source_path )
            || is_wp_error( self::verify_private_file( $temporary, $base ) )
        ) {
            @unlink( $temporary );
            return new WP_Error( 'media_storage_promote_failed', 'Could not verify and promote the atomic storage write.' );
        }

        return $this->publish_without_replace( $storage_key, $target, $temporary, $base, $checksum );
    }

    public function stat( $storage_key ) {
        $path = $this->resolve_path( $storage_key, false );
        if ( is_wp_error( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'media_storage_not_found', 'The stored object was not found.' );
        }
        return [
            'bytes'             => (int) filesize( $path ),
            'modified'          => (int) filemtime( $path ),
            'encryption_key_id' => '',
        ];
    }

    public function read_range( $storage_key, $offset, $length, callable $sink ) {
        $path = $this->resolve_path( $storage_key, false );
        if ( is_wp_error( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'media_storage_not_found', 'The stored object was not found.' );
        }

        $size = (int) filesize( $path );
        $offset = max( 0, (int) $offset );
        $length = null === $length ? $size - $offset : max( 0, (int) $length );
        if ( $offset > $size || $length > $size - $offset ) {
            return new WP_Error( 'media_storage_range_invalid', 'The requested byte range is invalid.' );
        }

        $handle = fopen( $path, 'rb' );
        if ( false === $handle || ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) ) {
            if ( is_resource( $handle ) ) fclose( $handle );
            return new WP_Error( 'media_storage_read_failed', 'Could not open the stored object.' );
        }

        $remaining = $length;
        $delivered = 0;
        while ( $remaining > 0 ) {
            $chunk = fread( $handle, min( 1024 * 1024, $remaining ) );
            if ( false === $chunk || '' === $chunk ) {
                fclose( $handle );
                return new WP_Error( 'media_storage_read_failed', 'Could not read the complete stored range.' );
            }
            $sink( $chunk );
            $chunk_bytes = strlen( $chunk );
            $remaining -= $chunk_bytes;
            $delivered += $chunk_bytes;
        }
        fclose( $handle );
        return $delivered;
    }

    public function materialize( $storage_key ) {
        $path = $this->resolve_path( $storage_key, false );
        if ( is_wp_error( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'media_storage_not_found', 'The stored object was not found.' );
        }
        return [ 'path' => $path, 'cleanup' => false ];
    }

    public function delete( $storage_key ) {
        $path = $this->resolve_path( $storage_key, false );
        if ( is_wp_error( $path ) ) return false;
        return ! is_file( $path ) || @unlink( $path );
    }

    public function exists( $storage_key ) {
        $path = $this->resolve_path( $storage_key, false );
        return ! is_wp_error( $path ) && is_file( $path );
    }

    public function base_dir() {
        return $this->base_dir;
    }

    private function write_result( $storage_key, $path, $checksum ) {
        return [
            'driver'            => $this->id(),
            'storage_key'       => (string) $storage_key,
            'bytes'             => (int) filesize( $path ),
            'checksum_sha256'   => (string) $checksum,
            'modified'          => (int) filemtime( $path ),
            'encryption_key_id' => '',
        ];
    }

    /**
     * Publish without replacing an object another writer may have won.
     * Hard links are required because rename() replaces an existing target.
     */
    private function publish_without_replace( $storage_key, $target, $temporary, $base, $checksum ) {
        if ( ! function_exists( 'link' ) || ! @link( $temporary, $target ) ) {
            if ( is_link( $target ) || file_exists( $target ) ) {
                $target_safety = self::verify_private_file( $target, $base );
                if ( ! is_wp_error( $target_safety ) && hash_file( 'sha256', $target ) === $checksum ) {
                    @unlink( $temporary );
                    return $this->write_result( $storage_key, $target, $checksum );
                }
                @unlink( $temporary );
                if ( ! is_wp_error( $target_safety ) ) {
                    return new WP_Error( 'media_storage_key_collision', 'The immutable storage key already contains different data.' );
                }
                return new WP_Error( 'media_storage_promote_failed', 'Could not verify and promote the atomic storage write.' );
            }
            @unlink( $temporary );
            return new WP_Error( 'media_storage_promote_failed', 'Could not atomically publish the storage object without replacement.' );
        }

        $temporary_removed = @unlink( $temporary );
        $target_safety = self::verify_private_file( $target, $base );
        if ( ! $temporary_removed || is_wp_error( $target_safety ) ) {
            return new WP_Error( 'media_storage_promote_failed', 'Could not verify and promote the atomic storage write.' );
        }
        return $this->write_result( $storage_key, $target, $checksum );
    }

    private function resolve_path( $storage_key, $create_parent ) {
        $base = $this->ensure_base_dir();
        if ( is_wp_error( $base ) ) return $base;

        $key = self::normalize_key( $storage_key );
        if ( '' === $key ) {
            return new WP_Error( 'media_storage_key_invalid', 'The storage key is invalid.' );
        }
        $parts = explode( '/', $key );
        $filename = array_pop( $parts );
        $directory = $base;
        foreach ( $parts as $part ) {
            $directory .= DIRECTORY_SEPARATOR . $part;
            $directory_result = $this->ensure_child_directory( $directory, (bool) $create_parent, $base );
            if ( is_wp_error( $directory_result ) ) return $directory_result;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if ( is_link( $path ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage path contains a symbolic link.' );
        }
        if ( is_dir( $path ) ) {
            return new WP_Error( 'media_storage_directory_failed', 'The storage path is a directory.' );
        }
        if ( is_file( $path ) ) {
            $safety = self::verify_private_file( $path, $base );
            if ( is_wp_error( $safety ) ) return $safety;
        }
        return $path;
    }

    private function ensure_base_dir() {
        $explicit = $this->base_dir !== '' ? $this->base_dir : IARF_Media_Private_Folder::constant_value( 'IARF_NETWORK_MEDIA_PRIVATE_DIR' );
        $chosen = IARF_Media_Private_Folder::choose( $explicit, self::default_base_dir(), 'private-media' );
        if ( is_wp_error( $chosen ) ) {
            return $chosen;
        }
        if ( self::has_symlink_component( $chosen ) ) {
            return new WP_Error( 'media_storage_not_private', 'The local storage directory cannot be a symbolic link.' );
        }

        $base = realpath( $chosen );
        if ( false === $base ) {
            return new WP_Error( 'media_storage_not_private', 'The local storage directory cannot be verified outside public roots.' );
        }
        $safety = self::verify_private_directory( $base );
        if ( is_wp_error( $safety ) ) return $safety;
        if ( ! is_writable( $base ) ) {
            return new WP_Error( 'media_storage_unavailable', 'The private storage directory is not writable.' );
        }
        return rtrim( $base, '/\\' );
    }

    private function ensure_child_directory( $path, $create, $base ) {
        if ( is_link( $path ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage path contains a symbolic link.' );
        }
        if ( is_dir( $path ) ) {
            return self::verify_private_directory( $path, $base );
        }
        if ( file_exists( $path ) ) {
            return new WP_Error( 'media_storage_directory_failed', 'The storage path component is not a directory.' );
        }
        if ( ! $create ) return false;
        if ( ! @mkdir( $path, self::PRIVATE_DIRECTORY_MODE ) ) {
            if ( is_link( $path ) ) {
                return new WP_Error( 'media_storage_not_private', 'The storage path contains a symbolic link.' );
            }
            if ( ! is_dir( $path ) ) {
                return new WP_Error( 'media_storage_directory_failed', 'Could not create the storage directory.' );
            }
            return self::verify_private_directory( $path, $base );
        }
        if ( ! self::secure_new_directory( $path, $base ) ) {
            @rmdir( $path );
            return new WP_Error( 'media_storage_not_private', 'The storage directory could not be protected.' );
        }
        return true;
    }

    private static function secure_new_directory( $path, $base = '' ) {
        if ( ! @chmod( $path, self::PRIVATE_DIRECTORY_MODE ) && self::supports_posix_security() ) return false;
        return ! is_wp_error( self::verify_private_directory( $path, $base ) );
    }

    private static function secure_new_file( $path, $handle ) {
        if ( is_resource( $handle ) && function_exists( 'fchmod' ) && ! @fchmod( $handle, self::PRIVATE_FILE_MODE ) && self::supports_posix_security() ) return false;
        if ( ! @chmod( $path, self::PRIVATE_FILE_MODE ) && self::supports_posix_security() ) return false;
        return ! is_wp_error( self::verify_private_file( $path ) );
    }

    private static function verify_private_directory( $path, $base = '' ) {
        if ( is_link( $path ) || ! is_dir( $path ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage directory cannot be verified as private.' );
        }
        $real = realpath( $path );
        if ( false === $real || ( '' !== $base && ! self::path_is_within( $real, $base ) ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage directory cannot be verified as private.' );
        }
        if ( ! IARF_Media_Private_Folder::is_owner_only( $real ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage directory permissions are not private.' );
        }
        return rtrim( $real, '/\\' );
    }

    private static function verify_private_file( $path, $base = '' ) {
        if ( is_link( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage file cannot be verified as private.' );
        }
        $real = realpath( $path );
        if ( false === $real || ( '' !== $base && ! self::path_is_within( $real, $base ) ) ) {
            return new WP_Error( 'media_storage_not_private', 'The storage file cannot be verified as private.' );
        }
        if ( self::supports_posix_security() ) {
            $permissions = @fileperms( $real );
            if ( false === $permissions || ( $permissions & 0777 ) !== self::PRIVATE_FILE_MODE ) {
                return new WP_Error( 'media_storage_not_private', 'The storage file permissions are not private.' );
            }
        }
        return true;
    }

    private static function supports_posix_security() {
        // Windows has no portable PHP API for POSIX ownership or ACL inspection;
        // chmod is still attempted there, while mode and owner checks remain best effort.
        if ( defined( 'PHP_OS_FAMILY' ) ) return 'Windows' !== PHP_OS_FAMILY;
        return DIRECTORY_SEPARATOR === '/';
    }

    private static function has_symlink_component( $path ) {
        $candidate = self::absolute_candidate_path( $path );
        if ( '' === $candidate ) return false;
        $prefix = self::path_root_prefix( $candidate );
        $remainder = substr( $candidate, strlen( $prefix ) );
        $current = $prefix;
        foreach ( array_filter( explode( '/', trim( $remainder, '/' ) ), static function( $part ) {
            return '' !== $part;
        } ) as $part ) {
            $current = ( '/' === $current || str_ends_with( $current, ':/' ) )
                ? $current . $part
                : $current . '/' . $part;
            if ( is_link( $current ) ) return true;
            if ( ! file_exists( $current ) && ! is_dir( $current ) ) break;
        }
        return false;
    }

    private static function absolute_candidate_path( $path ) {
        $path = str_replace( '\\', '/', trim( (string) $path ) );
        if ( '' === $path ) return '';
        if ( '/' !== $path[0] && ! preg_match( '/^[A-Za-z]:\//', $path ) ) {
            $path = str_replace( '\\', '/', (string) getcwd() ) . '/' . $path;
        }
        $prefix = self::path_root_prefix( $path );
        $parts = [];
        foreach ( explode( '/', substr( $path, strlen( $prefix ) ) ) as $part ) {
            if ( '' === $part || '.' === $part ) continue;
            if ( '..' === $part ) {
                if ( $parts ) array_pop( $parts );
                continue;
            }
            $parts[] = $part;
        }
        if ( '/' === $prefix ) return '/' . implode( '/', $parts );
        if ( str_ends_with( $prefix, ':/' ) ) return $prefix . implode( '/', $parts );
        return implode( '/', $parts );
    }

    private static function path_root_prefix( $path ) {
        if ( preg_match( '/^[A-Za-z]:\//', $path ) ) return substr( $path, 0, 3 );
        return '/' === ( $path[0] ?? '' ) ? '/' : '';
    }

    private static function path_is_within( $path, $root ) {
        $path = self::absolute_candidate_path( $path );
        $root = self::absolute_candidate_path( $root );
        if ( '' === $path || '' === $root ) return false;
        if ( defined( 'PHP_OS_FAMILY' ) && 'Windows' === PHP_OS_FAMILY ) {
            $path = strtolower( $path );
            $root = strtolower( $root );
        }
        return $path === $root || 0 === strpos( $path, rtrim( $root, '/' ) . '/' );
    }

    private static function normalize_key( $storage_key ) {
        $storage_key = str_replace( '\\', '/', trim( (string) $storage_key ) );
        if ( '' === $storage_key || strpos( $storage_key, "\0" ) !== false ) return '';
        $parts = explode( '/', trim( $storage_key, '/' ) );
        foreach ( $parts as $part ) {
            if ( '' === $part || '.' === $part || '..' === $part || ! preg_match( '/^[a-zA-Z0-9_.-]+$/', $part ) ) return '';
        }
        return implode( '/', $parts );
    }

    private static function default_base_dir() {
        return IARF_Media_Private_Folder::default_dir( 'private-media' );
    }
}
