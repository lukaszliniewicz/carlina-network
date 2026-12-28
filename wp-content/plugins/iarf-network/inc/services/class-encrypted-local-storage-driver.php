<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Encrypted_Local_Storage_Driver implements IARF_Media_Storage_Driver {
    const MAGIC = 'IARFMED1';
    const CHUNK_SIZE = 1048576;
    const NONCE_PREFIX_BYTES = 16;

    private $base_dir;

    public function __construct( $base_dir = '' ) {
        $this->base_dir = $base_dir !== ''
            ? (string) $base_dir
            : WP_CONTENT_DIR . DIRECTORY_SEPARATOR . 'iarf-network-encrypted';
    }

    public function id() {
        return 'encrypted_local';
    }

    public function is_available() {
        if ( ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) return false;
        $key = IARF_Media_Encryption_Keyring::current();
        if ( is_wp_error( $key ) ) return false;
        return ! is_wp_error( $this->ensure_base_dir() );
    }

    public function put( $storage_key, $source_path ) {
        if ( ! $this->is_available() ) {
            return new WP_Error( 'media_encrypted_storage_unavailable', 'Encrypted local media storage is unavailable.' );
        }
        if ( ! is_file( $source_path ) || ! is_readable( $source_path ) ) {
            return new WP_Error( 'media_storage_source_missing', 'The source file cannot be read.' );
        }

        $target = $this->resolve_path( $storage_key, true );
        if ( is_wp_error( $target ) ) return $target;
        if ( is_file( $target ) ) {
            $source_checksum = hash_file( 'sha256', $source_path );
            $existing_checksum = $this->plaintext_checksum( $storage_key );
            if ( ! is_wp_error( $existing_checksum ) && hash_equals( $source_checksum, $existing_checksum ) ) {
                $stat = $this->stat( $storage_key );
                return is_wp_error( $stat ) ? $stat : [
                    'driver'            => $this->id(),
                    'storage_key'       => (string) $storage_key,
                    'bytes'             => $stat['bytes'],
                    'checksum_sha256'   => $existing_checksum,
                    'modified'          => $stat['modified'],
                    'encryption_key_id' => $stat['encryption_key_id'],
                ];
            }
            return new WP_Error( 'media_storage_key_collision', 'The immutable encrypted storage key already contains different data.' );
        }

        $key_record = IARF_Media_Encryption_Keyring::current();
        if ( is_wp_error( $key_record ) ) return $key_record;
        $plaintext_size = (int) filesize( $source_path );
        $nonce_prefix = random_bytes( self::NONCE_PREFIX_BYTES );
        $header = self::build_header( $plaintext_size, $key_record['id'], $nonce_prefix );
        $temporary = $target . '.part-' . bin2hex( random_bytes( 8 ) );
        $input = fopen( $source_path, 'rb' );
        $output = fopen( $temporary, 'xb' );
        if ( false === $input || false === $output ) {
            if ( is_resource( $input ) ) fclose( $input );
            if ( is_resource( $output ) ) fclose( $output );
            @unlink( $temporary );
            return new WP_Error( 'media_storage_write_open_failed', 'Could not open the encrypted atomic write.' );
        }

        if ( fwrite( $output, $header ) !== strlen( $header ) ) {
            fclose( $input );
            fclose( $output );
            @unlink( $temporary );
            return new WP_Error( 'media_storage_write_failed', 'Could not write the encrypted media header.' );
        }

        $hash = hash_init( 'sha256' );
        $chunk_index = 0;
        $bytes = 0;
        while ( ! feof( $input ) ) {
            $plaintext = fread( $input, self::CHUNK_SIZE );
            if ( false === $plaintext ) {
                fclose( $input );
                fclose( $output );
                @unlink( $temporary );
                return new WP_Error( 'media_storage_read_failed', 'Could not read the source file for encryption.' );
            }
            if ( '' === $plaintext ) continue;

            hash_update( $hash, $plaintext );
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $plaintext,
                self::additional_data( $key_record['id'], $plaintext_size, $chunk_index ),
                self::chunk_nonce( $nonce_prefix, $chunk_index ),
                $key_record['key']
            );
            if ( fwrite( $output, $ciphertext ) !== strlen( $ciphertext ) ) {
                sodium_memzero( $plaintext );
                fclose( $input );
                fclose( $output );
                @unlink( $temporary );
                return new WP_Error( 'media_storage_write_failed', 'Could not write an encrypted media chunk.' );
            }
            $bytes += strlen( $plaintext );
            sodium_memzero( $plaintext );
            $chunk_index++;
        }
        fclose( $input );
        if ( function_exists( 'fsync' ) ) fsync( $output );
        fclose( $output );

        $checksum = hash_final( $hash );
        if ( $bytes !== $plaintext_size || ! @rename( $temporary, $target ) ) {
            @unlink( $temporary );
            return new WP_Error( 'media_storage_promote_failed', 'Could not verify and promote the encrypted media object.' );
        }

        return [
            'driver'            => $this->id(),
            'storage_key'       => (string) $storage_key,
            'bytes'             => $plaintext_size,
            'checksum_sha256'   => $checksum,
            'modified'          => (int) filemtime( $target ),
            'encryption_key_id' => $key_record['id'],
        ];
    }

    public function stat( $storage_key ) {
        $path = $this->resolve_path( $storage_key, false );
        if ( is_wp_error( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'media_storage_not_found', 'The encrypted media object was not found.' );
        }
        $header = $this->read_header_from_path( $path );
        if ( is_wp_error( $header ) ) return $header;
        return [
            'bytes'             => $header['plaintext_size'],
            'modified'          => (int) filemtime( $path ),
            'encryption_key_id' => $header['key_id'],
        ];
    }

    public function read_range( $storage_key, $offset, $length, callable $sink ) {
        $path = $this->resolve_path( $storage_key, false );
        if ( is_wp_error( $path ) || ! is_file( $path ) ) {
            return new WP_Error( 'media_storage_not_found', 'The encrypted media object was not found.' );
        }
        $handle = fopen( $path, 'rb' );
        if ( false === $handle ) {
            return new WP_Error( 'media_storage_read_failed', 'Could not open the encrypted media object.' );
        }
        $header = self::read_header( $handle );
        if ( is_wp_error( $header ) ) {
            fclose( $handle );
            return $header;
        }
        $key = IARF_Media_Encryption_Keyring::get( $header['key_id'] );
        if ( is_wp_error( $key ) ) {
            fclose( $handle );
            return $key;
        }

        $size = $header['plaintext_size'];
        $offset = max( 0, (int) $offset );
        $length = null === $length ? $size - $offset : max( 0, (int) $length );
        if ( $offset > $size || $length > $size - $offset ) {
            fclose( $handle );
            return new WP_Error( 'media_storage_range_invalid', 'The requested encrypted byte range is invalid.' );
        }
        if ( 0 === $length ) {
            fclose( $handle );
            return 0;
        }

        $first_chunk = intdiv( $offset, $header['chunk_size'] );
        $last_chunk = intdiv( $offset + $length - 1, $header['chunk_size'] );
        $request_end = $offset + $length;
        $delivered = 0;

        for ( $chunk_index = $first_chunk; $chunk_index <= $last_chunk; $chunk_index++ ) {
            $plain_chunk_start = $chunk_index * $header['chunk_size'];
            $plain_chunk_length = min( $header['chunk_size'], $size - $plain_chunk_start );
            $cipher_length = $plain_chunk_length + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;
            $cipher_offset = $header['header_length'] + ( $chunk_index * ( $header['chunk_size'] + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES ) );
            if ( 0 !== fseek( $handle, $cipher_offset ) ) {
                fclose( $handle );
                return new WP_Error( 'media_storage_read_failed', 'Could not seek to the encrypted media chunk.' );
            }
            $ciphertext = self::read_exact( $handle, $cipher_length );
            if ( false === $ciphertext ) {
                fclose( $handle );
                return new WP_Error( 'media_storage_read_failed', 'Could not read the complete encrypted media chunk.' );
            }
            try {
                $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
                    $ciphertext,
                    self::additional_data( $header['key_id'], $size, $chunk_index ),
                    self::chunk_nonce( $header['nonce_prefix'], $chunk_index ),
                    $key
                );
            } catch ( Throwable $error ) {
                $plaintext = false;
            }
            if ( false === $plaintext ) {
                fclose( $handle );
                return new WP_Error( 'media_storage_integrity_failed', 'Encrypted media integrity verification failed.' );
            }

            $slice_start = max( $offset, $plain_chunk_start ) - $plain_chunk_start;
            $slice_end = min( $request_end, $plain_chunk_start + $plain_chunk_length ) - $plain_chunk_start;
            $slice = substr( $plaintext, $slice_start, $slice_end - $slice_start );
            $sink( $slice );
            $delivered += strlen( $slice );
            sodium_memzero( $plaintext );
        }
        fclose( $handle );
        return $delivered;
    }

    public function materialize( $storage_key ) {
        $stat = $this->stat( $storage_key );
        if ( is_wp_error( $stat ) ) return $stat;
        $path = tempnam( get_temp_dir(), 'iarf-media-' );
        $output = $path ? fopen( $path, 'wb' ) : false;
        if ( false === $output ) {
            if ( $path ) @unlink( $path );
            return new WP_Error( 'media_storage_temp_failed', 'Could not create a temporary media file.' );
        }
        $result = $this->read_range( $storage_key, 0, $stat['bytes'], static function( $chunk ) use ( $output ) {
            fwrite( $output, $chunk );
        } );
        fclose( $output );
        if ( is_wp_error( $result ) ) {
            @unlink( $path );
            return $result;
        }
        return [ 'path' => $path, 'cleanup' => true ];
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

    private function read_header_from_path( $path ) {
        $handle = fopen( $path, 'rb' );
        if ( false === $handle ) return new WP_Error( 'media_storage_read_failed', 'Could not open the encrypted media object.' );
        $header = self::read_header( $handle );
        fclose( $handle );
        return $header;
    }

    private function plaintext_checksum( $storage_key ) {
        $stat = $this->stat( $storage_key );
        if ( is_wp_error( $stat ) ) return $stat;
        $hash = hash_init( 'sha256' );
        $result = $this->read_range( $storage_key, 0, $stat['bytes'], static function( $chunk ) use ( $hash ) {
            hash_update( $hash, $chunk );
        } );
        return is_wp_error( $result ) ? $result : hash_final( $hash );
    }

    private static function build_header( $plaintext_size, $key_id, $nonce_prefix ) {
        $key_id = sanitize_key( (string) $key_id );
        $high = intdiv( (int) $plaintext_size, 4294967296 );
        $low = (int) $plaintext_size % 4294967296;
        return self::MAGIC
            . pack( 'N', self::CHUNK_SIZE )
            . pack( 'N2', $high, $low )
            . pack( 'n', strlen( $key_id ) )
            . $key_id
            . $nonce_prefix;
    }

    private static function read_header( $handle ) {
        $fixed = self::read_exact( $handle, 22 );
        if ( false === $fixed || substr( $fixed, 0, 8 ) !== self::MAGIC ) {
            return new WP_Error( 'media_storage_format_invalid', 'The encrypted media header is invalid.' );
        }
        $chunk = unpack( 'Nsize', substr( $fixed, 8, 4 ) );
        $size_parts = unpack( 'Nhigh/Nlow', substr( $fixed, 12, 8 ) );
        $key_length = unpack( 'nlength', substr( $fixed, 20, 2 ) );
        $chunk_size = (int) ( $chunk['size'] ?? 0 );
        $key_length = (int) ( $key_length['length'] ?? 0 );
        if ( $chunk_size !== self::CHUNK_SIZE || $key_length <= 0 || $key_length > 80 ) {
            return new WP_Error( 'media_storage_format_invalid', 'The encrypted media parameters are invalid.' );
        }
        $key_id = self::read_exact( $handle, $key_length );
        $nonce_prefix = self::read_exact( $handle, self::NONCE_PREFIX_BYTES );
        if ( false === $key_id || false === $nonce_prefix ) {
            return new WP_Error( 'media_storage_format_invalid', 'The encrypted media header is incomplete.' );
        }
        $plaintext_size = ( (int) $size_parts['high'] * 4294967296 ) + (int) $size_parts['low'];
        return [
            'chunk_size'     => $chunk_size,
            'plaintext_size' => (int) $plaintext_size,
            'key_id'         => sanitize_key( $key_id ),
            'nonce_prefix'   => $nonce_prefix,
            'header_length'  => 22 + $key_length + self::NONCE_PREFIX_BYTES,
        ];
    }

    private static function read_exact( $handle, $length ) {
        $data = '';
        while ( strlen( $data ) < $length && ! feof( $handle ) ) {
            $chunk = fread( $handle, $length - strlen( $data ) );
            if ( false === $chunk || '' === $chunk ) break;
            $data .= $chunk;
        }
        return strlen( $data ) === $length ? $data : false;
    }

    private static function chunk_nonce( $nonce_prefix, $chunk_index ) {
        $high = intdiv( (int) $chunk_index, 4294967296 );
        $low = (int) $chunk_index % 4294967296;
        return $nonce_prefix . pack( 'N2', $high, $low );
    }

    private static function additional_data( $key_id, $plaintext_size, $chunk_index ) {
        return implode( '|', [ self::MAGIC, sanitize_key( (string) $key_id ), (int) $plaintext_size, (int) $chunk_index ] );
    }

    private function resolve_path( $storage_key, $create_parent ) {
        $base = $this->ensure_base_dir();
        if ( is_wp_error( $base ) ) return $base;
        $key = self::normalize_key( $storage_key );
        if ( '' === $key ) return new WP_Error( 'media_storage_key_invalid', 'The storage key is invalid.' );
        $path = $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $key ) . '.enc';
        if ( $create_parent && ! is_dir( dirname( $path ) ) && ! wp_mkdir_p( dirname( $path ) ) ) {
            return new WP_Error( 'media_storage_directory_failed', 'Could not create the encrypted storage directory.' );
        }
        return $path;
    }

    private function ensure_base_dir() {
        if ( ! is_dir( $this->base_dir ) && ! wp_mkdir_p( $this->base_dir ) ) {
            return new WP_Error( 'media_storage_unavailable', 'The encrypted storage directory is not writable.' );
        }
        $base = realpath( $this->base_dir );
        return false !== $base && is_writable( $base )
            ? rtrim( $base, '/\\' )
            : new WP_Error( 'media_storage_unavailable', 'The encrypted storage directory is not writable.' );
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
}
