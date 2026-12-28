<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The Network's Pandrator connection settings (TR-63a1, design sections 1
 * and 7): whether the connection is on, where Pandrator is reached, who is
 * told when reviewed subtitles are applied, and which Pandrator account is
 * which WordPress user. The credentials themselves are host-configuration
 * secrets (see IARF_Pandrator_Client and the secret provider's Pandrator
 * purposes), never options, and never leave the server.
 */
final class IARF_Pandrator_Settings {
    public const OPTION = 'iarf_pandrator_settings';
    public const STATE_OPTION = 'iarf_pandrator_connection_state';

    public const PURPOSE_TOKEN = 'pandrator_token';
    public const PURPOSE_ACCESS_CLIENT_ID = 'pandrator_access_client_id';
    public const PURPOSE_ACCESS_CLIENT_SECRET = 'pandrator_access_client_secret';

    /** @return array{enabled:bool,origin:string,notify_user_ids:list<int>,account_map:array<string,int>} */
    public static function get() {
        $stored = get_option( self::OPTION, [] );
        if ( ! is_array( $stored ) ) $stored = [];
        return [
            'enabled' => ! empty( $stored['enabled'] ),
            'origin' => (string) ( $stored['origin'] ?? '' ),
            'notify_user_ids' => array_key_exists( 'notify_user_ids', $stored )
                ? self::clean_user_ids( $stored['notify_user_ids'] )
                : self::administrator_ids(),
            'account_map' => self::clean_account_map( $stored['account_map'] ?? [] ),
        ];
    }

    /**
     * Merge validated fields over the stored settings. Omitted fields keep
     * their stored values, so a partial save cannot clear what it did not
     * mention.
     *
     * @return array|WP_Error
     */
    public static function save( $params ) {
        if ( ! is_array( $params ) ) {
            return new WP_Error( 'pandrator_settings_invalid', 'Pandrator settings must be an object.', [ 'status' => 422 ] );
        }
        $settings = self::get();
        if ( array_key_exists( 'enabled', $params ) ) {
            $settings['enabled'] = (bool) $params['enabled'];
        }
        if ( array_key_exists( 'origin', $params ) ) {
            $origin = self::clean_origin( $params['origin'] );
            $valid = self::validate_origin( $origin );
            if ( is_wp_error( $valid ) ) return $valid;
            $settings['origin'] = $origin;
        }
        if ( array_key_exists( 'notify_user_ids', $params ) ) {
            $settings['notify_user_ids'] = self::clean_user_ids( $params['notify_user_ids'] );
        }
        if ( array_key_exists( 'account_map', $params ) ) {
            $settings['account_map'] = self::clean_account_map( $params['account_map'] );
        }
        update_option( self::OPTION, $settings, false );
        return self::get();
    }

    /** Trim and remove a trailing slash; validation decides the rest. */
    public static function clean_origin( $origin ) {
        $origin = trim( (string) $origin );
        return '' === $origin ? '' : rtrim( $origin, '/' );
    }

    /**
     * An https origin, or loopback http only while WP_DEBUG is on in a
     * local environment (the development Pandrator on this workstation).
     * An empty origin is the unset state and validates.
     *
     * @return true|WP_Error
     */
    public static function validate_origin( $origin ) {
        $origin = self::clean_origin( $origin );
        if ( '' === $origin ) return true;
        $parts = parse_url( $origin );
        $invalid = static function( $message ) {
            return new WP_Error( 'pandrator_origin_invalid', $message, [ 'status' => 422 ] );
        };
        if ( false === $parts || ! isset( $parts['scheme'] ) || ! isset( $parts['host'] ) || '' === $parts['host'] ) {
            return $invalid( 'The Pandrator origin must be an https origin, for example https://pandrator.example.' );
        }
        if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
            return $invalid( 'The Pandrator origin must not carry credentials, a path, a query or a fragment.' );
        }
        if ( isset( $parts['path'] ) && '' !== $parts['path'] && '/' !== $parts['path'] ) {
            return $invalid( 'The Pandrator origin must not carry a path.' );
        }
        if ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) ) {
            return $invalid( 'The Pandrator origin port is out of range.' );
        }
        $scheme = strtolower( (string) $parts['scheme'] );
        if ( 'https' === $scheme ) return true;
        if ( 'http' === $scheme ) {
            $local = defined( 'WP_DEBUG' ) && WP_DEBUG
                && function_exists( 'wp_get_environment_type' )
                && 'local' === wp_get_environment_type();
            if ( $local && '127.0.0.1' === $parts['host'] && isset( $parts['port'] ) ) return true;
            return $invalid( 'Plain http is only allowed for 127.0.0.1 in a local WP_DEBUG environment.' );
        }
        return $invalid( 'The Pandrator origin must be an https origin, for example https://pandrator.example.' );
    }

    /** The WordPress user a Pandrator account is attributed to, if mapped. */
    public static function account_map_resolve( $pandrator_user_id ) {
        $map = self::get()['account_map'];
        $key = (string) $pandrator_user_id;
        return isset( $map[ $key ] ) ? (int) $map[ $key ] : null;
    }

    /** @return list<int> */
    public static function administrator_ids() {
        if ( ! function_exists( 'get_users' ) ) return [];
        $users = get_users( [ 'role' => 'administrator', 'fields' => 'ID' ] );
        $ids = [];
        foreach ( (array) $users as $user ) {
            $id = is_object( $user ) ? (int) ( $user->ID ?? 0 ) : (int) $user;
            if ( $id > 0 ) $ids[] = $id;
        }
        return array_values( array_unique( $ids ) );
    }

    /** @return list<int> */
    private static function clean_user_ids( $ids ) {
        if ( ! is_array( $ids ) && null !== $ids ) $ids = [ $ids ];
        $clean = [];
        foreach ( (array) $ids as $id ) {
            $id = absint( $id );
            if ( $id > 0 && ! in_array( $id, $clean, true ) ) $clean[] = $id;
        }
        return $clean;
    }

    /** @return array<string,int> Pandrator user id to WordPress user id. */
    private static function clean_account_map( $map ) {
        if ( ! is_array( $map ) ) return [];
        $clean = [];
        foreach ( $map as $pandrator_user_id => $wp_user_id ) {
            $pandrator_user_id = trim( (string) $pandrator_user_id );
            $wp_user_id = absint( $wp_user_id );
            if ( '' === $pandrator_user_id || strlen( $pandrator_user_id ) > 191 || $wp_user_id < 1 ) continue;
            $clean[ $pandrator_user_id ] = $wp_user_id;
        }
        return $clean;
    }

    public static function secret_provider() {
        return class_exists( 'IARF_Host_Config_Secret_Provider' ) ? new IARF_Host_Config_Secret_Provider() : null;
    }

    /**
     * Whether each Pandrator secret is configured, by purpose. Values are
     * never read here beyond the provider's own material check.
     *
     * @return array<string,bool>
     */
    public static function secrets_status( $provider = null ) {
        $provider = $provider ?: self::secret_provider();
        $status = [];
        foreach ( [ self::PURPOSE_TOKEN, self::PURPOSE_ACCESS_CLIENT_ID, self::PURPOSE_ACCESS_CLIENT_SECRET ] as $purpose ) {
            $configured = false;
            if ( $provider instanceof IARF_Secret_Provider ) {
                if ( method_exists( $provider, 'metadata' ) ) {
                    $metadata = $provider->metadata( $purpose );
                    $configured = ! empty( $metadata['current']['configured'] );
                } else {
                    $configured = $provider->get( $purpose ) instanceof IARF_Secret_Material;
                }
            }
            $status[ $purpose ] = $configured;
        }
        return $status;
    }

    /** The settings as a staff answer carries them: flags, never values. */
    public static function public_settings( $provider = null ) {
        $settings = self::get();
        $secrets = self::secrets_status( $provider );
        return [
            'enabled' => $settings['enabled'],
            'origin' => $settings['origin'],
            'notify_user_ids' => $settings['notify_user_ids'],
            'account_map' => (object) $settings['account_map'],
            'secrets' => [
                self::PURPOSE_TOKEN => [ 'configured' => $secrets[ self::PURPOSE_TOKEN ] ],
                self::PURPOSE_ACCESS_CLIENT_ID => [ 'configured' => $secrets[ self::PURPOSE_ACCESS_CLIENT_ID ] ],
                self::PURPOSE_ACCESS_CLIENT_SECRET => [ 'configured' => $secrets[ self::PURPOSE_ACCESS_CLIENT_SECRET ] ],
            ],
            'configured' => $settings['enabled'] && '' !== $settings['origin'] && $secrets[ self::PURPOSE_TOKEN ],
        ];
    }

    /** @return array{last_contact:string|null,last_failure:array{classification:string,pandrator_code:string,status:int,at:string}|null,outage_since:string|null,token_id:string|null} */
    public static function connection_state() {
        $state = get_option( self::STATE_OPTION, [] );
        if ( ! is_array( $state ) ) $state = [];
        return [
            'last_contact' => isset( $state['last_contact'] ) && is_string( $state['last_contact'] ) ? $state['last_contact'] : null,
            'last_failure' => isset( $state['last_failure'] ) && is_array( $state['last_failure'] ) ? $state['last_failure'] : null,
            'outage_since' => isset( $state['outage_since'] ) && is_string( $state['outage_since'] ) ? $state['outage_since'] : null,
            'token_id' => isset( $state['token_id'] ) && is_string( $state['token_id'] ) && '' !== $state['token_id'] ? $state['token_id'] : null,
        ];
    }

    public static function record_contact( $at ) {
        $state = self::connection_state();
        $state['last_contact'] = (string) $at;
        $state['outage_since'] = null;
        update_option( self::STATE_OPTION, $state, false );
    }

    /** Record this connection token's own Pandrator id, read when the settings were saved (fix 11). */
    public static function record_token_id( $token_id ) {
        $state = self::connection_state();
        $state['token_id'] = is_string( $token_id ) && '' !== $token_id ? $token_id : null;
        update_option( self::STATE_OPTION, $state, false );
    }

    public static function record_failure( $classification, $pandrator_code, $status, $at ) {
        $state = self::connection_state();
        // The first failure since the last contact starts the outage; later failures do not move it.
        $state['outage_since'] = $state['outage_since'] ?? (string) $at;
        $state['last_failure'] = [
            'classification' => (string) $classification,
            'pandrator_code' => (string) $pandrator_code,
            'status' => (int) $status,
            'at' => (string) $at,
        ];
        update_option( self::STATE_OPTION, $state, false );
    }
}

