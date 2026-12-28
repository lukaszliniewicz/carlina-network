<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Encryption_Keyring {
    const OPTION_KEYS = 'iarf_network_media_encryption_keys';

    public static function current() {
        if ( ! function_exists( 'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' ) ) {
            return new WP_Error( 'media_encryption_unavailable', 'The Sodium XChaCha20-Poly1305 implementation is unavailable.' );
        }

        $configured = self::configured_keys();
        $has_configured_keys = ( defined( 'IARF_NETWORK_MEDIA_ENCRYPTION_KEYS' ) && is_array( IARF_NETWORK_MEDIA_ENCRYPTION_KEYS ) )
            || ( defined( 'IARF_NETWORK_MEDIA_ENCRYPTION_KEY' ) && IARF_NETWORK_MEDIA_ENCRYPTION_KEY );
        if ( $has_configured_keys && empty( $configured['keys'] ) ) {
            return new WP_Error( 'media_encryption_key_invalid', 'The configured media encryption key set is invalid.' );
        }
        if ( ! empty( $configured['keys'] ) ) {
            $id = $configured['current'];
            return [ 'id' => $id, 'key' => $configured['keys'][ $id ], 'source' => 'constant' ];
        }

        $keys = get_option( self::OPTION_KEYS, [] );
        if ( ! is_array( $keys ) || empty( $keys['current'] ) || empty( $keys['keys'][ $keys['current'] ] ) ) {
            $id = 'k' . gmdate( 'YmdHis' ) . strtolower( bin2hex( random_bytes( 3 ) ) );
            $keys = [
                'current' => $id,
                'keys'    => [ $id => base64_encode( random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ) ) ],
            ];
            if ( function_exists( 'add_option' ) ) {
                $added = add_option( self::OPTION_KEYS, $keys, '', 'no' );
                if ( ! $added ) {
                    $keys = get_option( self::OPTION_KEYS, [] );
                }
            } else {
                update_option( self::OPTION_KEYS, $keys, false );
            }
        }

        $id = sanitize_key( (string) $keys['current'] );
        $decoded = isset( $keys['keys'][ $id ] ) ? base64_decode( (string) $keys['keys'][ $id ], true ) : false;
        if ( false === $decoded || strlen( $decoded ) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ) {
            return new WP_Error( 'media_encryption_key_invalid', 'The generated media encryption key is invalid or missing.' );
        }
        return [ 'id' => $id, 'key' => $decoded, 'source' => 'option' ];
    }

    public static function get( $key_id ) {
        $key_id = sanitize_key( (string) $key_id );
        $configured = self::configured_keys();
        if ( isset( $configured['keys'][ $key_id ] ) ) return $configured['keys'][ $key_id ];

        $current = self::current();
        if ( is_wp_error( $current ) ) return $current;
        if ( $current['id'] === $key_id ) return $current['key'];

        $keys = get_option( self::OPTION_KEYS, [] );
        $encoded = is_array( $keys ) && isset( $keys['keys'][ $key_id ] ) ? $keys['keys'][ $key_id ] : '';
        $decoded = base64_decode( (string) $encoded, true );
        if ( false === $decoded || strlen( $decoded ) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ) {
            return new WP_Error( 'media_encryption_key_missing', 'The media object encryption key is unavailable.' );
        }
        return $decoded;
    }

    private static function configured_keys() {
        $encoded_keys = [];
        if ( defined( 'IARF_NETWORK_MEDIA_ENCRYPTION_KEYS' ) && is_array( IARF_NETWORK_MEDIA_ENCRYPTION_KEYS ) ) {
            $encoded_keys = IARF_NETWORK_MEDIA_ENCRYPTION_KEYS;
        } elseif ( defined( 'IARF_NETWORK_MEDIA_ENCRYPTION_KEY' ) && IARF_NETWORK_MEDIA_ENCRYPTION_KEY ) {
            $id = defined( 'IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID' ) ? sanitize_key( (string) IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID ) : 'configured';
            $encoded_keys[ $id ?: 'configured' ] = IARF_NETWORK_MEDIA_ENCRYPTION_KEY;
        }
        if ( empty( $encoded_keys ) ) return [ 'current' => '', 'keys' => [] ];

        $keys = [];
        foreach ( $encoded_keys as $id => $encoded ) {
            $id = sanitize_key( (string) $id );
            $decoded = base64_decode( (string) $encoded, true );
            if ( '' === $id || false === $decoded || strlen( $decoded ) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES ) {
                continue;
            }
            $keys[ $id ] = $decoded;
        }
        $current = defined( 'IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID' )
            ? sanitize_key( (string) IARF_NETWORK_MEDIA_ENCRYPTION_KEY_ID )
            : (string) array_key_first( $keys );
        if ( empty( $keys ) || ! isset( $keys[ $current ] ) ) return [ 'current' => '', 'keys' => [] ];
        return [ 'current' => $current, 'keys' => $keys ];
    }
}
