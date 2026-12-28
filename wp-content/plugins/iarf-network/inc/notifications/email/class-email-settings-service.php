<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Validates and resolves non-secret email identity/brand settings.
 *
 * Public callers should consume IARF_Email_Brand and
 * IARF_Email_Identity_Resolver. This service is the admin/storage boundary.
 * Hosts may define IARF_EMAIL_SETTINGS_OVERRIDE for a protected complete
 * settings tree or IARF_EMAIL_BRAND_OVERRIDE for protected brand fields;
 * these values override the option and are reported as locked metadata.
 */
final class IARF_Email_Settings_Service {
    const OPTION = IARF_Email_Settings_Store::OPTION;
    const SCHEMA_VERSION = 1;

    public static function default_settings( $stored_settings = null ) {
        $has_stored_settings = func_num_args() > 0;
        $brand = class_exists( 'IARF_Email_Brand' ) ? IARF_Email_Brand::defaults() : [];
        $identities = [];
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $key ) {
            $stream = $key === 'account' ? 'account' : 'activity';
            $context = [ 'identity_key' => $key ];
            $identity = $has_stored_settings
                ? IARF_Email_Identity_Resolver::resolve( $stream, $context, $stored_settings )
                : IARF_Email_Identity_Resolver::resolve( $stream, $context );
            $identities[ $key ] = $identity instanceof IARF_Email_Identity ? $identity->to_array() : [
                'from_name' => $brand['organisation_name'] ?? 'Network',
                'from_address' => '',
                'fixed_reply_to' => '',
                'list_id' => '',
            ];
        }
        $streams = [];
        foreach ( IARF_Email_Stream_Registry::all() as $key => $stream ) {
            $streams[ $key ] = [
                'identity' => $stream['identity'],
                'transport' => 'wp_mail',
                'enabled' => 'newsletter' !== $key,
            ];
        }
        return [ 'schema_version' => self::SCHEMA_VERSION, 'brand' => $brand, 'identities' => $identities, 'streams' => $streams ];
    }

    public static function stored_settings() {
        $value = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
        return is_array( $value ) ? $value : [];
    }

    public static function effective_settings( $stored_settings = null ) {
        $stored = func_num_args() > 0 ? $stored_settings : self::stored_settings();
        if ( ! is_array( $stored ) ) $stored = [];
        $defaults = self::default_settings( $stored );
        $settings = self::deep_merge( $defaults, $stored );
        if ( defined( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) ) ) {
            $settings = self::deep_merge( $settings, constant( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) );
        } elseif ( function_exists( 'apply_filters' ) ) {
            $filtered = apply_filters( 'iarf_email_settings_override', $settings );
            if ( is_array( $filtered ) ) $settings = self::deep_merge( $settings, $filtered );
        }
        if ( defined( 'IARF_EMAIL_BRAND_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) ) ) {
            $settings['brand'] = self::deep_merge( $settings['brand'] ?? [], constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) );
        }
        $settings = self::apply_identity_locks( $settings );
        $settings = self::enforce_mandatory_streams( $settings );
        return $settings;
    }

    public static function locks() {
        $locks = [];
        if ( defined( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) ) ) {
            foreach ( self::flatten_keys( constant( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) ) as $key ) $locks[ $key ] = 'protected_settings';
        }
        if ( defined( 'IARF_EMAIL_BRAND_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) ) ) {
            foreach ( array_keys( constant( 'IARF_EMAIL_BRAND_OVERRIDE' ) ) as $key ) $locks[ 'brand.' . $key ] = 'protected_brand';
        }
        if ( defined( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' ) ) {
            foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity ) {
                $path = 'identities.' . $identity . '.from_address';
                if ( ! isset( $locks[ $path ] ) ) $locks[ $path ] = 'protected_default_from';
            }
        }
        if ( defined( 'IARF_EMAIL_DEFAULT_REPLY_TO' ) ) {
            foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity ) {
                $path = 'identities.' . $identity . '.fixed_reply_to';
                if ( ! isset( $locks[ $path ] ) ) $locks[ $path ] = 'protected_default_reply';
            }
        }
        if ( defined( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) && is_array( constant( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) ) ) {
            foreach ( constant( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) as $identity => $values ) {
                foreach ( array_keys( is_array( $values ) ? $values : [] ) as $field ) $locks[ 'identities.' . $identity . '.' . $field ] = 'protected_identity';
            }
        }
        return $locks;
    }

    public static function is_locked( $path ) { return isset( self::locks()[ (string) $path ] ); }

    public static function validate( $settings ) {
        $errors = [];
        if ( ! is_array( $settings ) ) return [ 'settings' => 'Email settings must be an object.' ];
        $allowed = [ 'schema_version', 'brand', 'identities', 'streams' ];
        foreach ( array_keys( $settings ) as $key ) if ( ! in_array( $key, $allowed, true ) ) $errors[ $key ] = 'Unknown email setting.';
        if ( ! is_scalar( $settings['schema_version'] ?? null ) || (int) $settings['schema_version'] !== self::SCHEMA_VERSION ) $errors['schema_version'] = 'Unsupported email settings schema.';

        $brand_keys = [ 'organisation_name', 'legal_name', 'postal_address', 'logo_url', 'support_email', 'preference_center_url' ];
        if ( ! is_array( $settings['brand'] ?? null ) ) $errors['brand'] = 'Brand settings are required.';
        else {
            foreach ( array_keys( $settings['brand'] ) as $key ) {
                if ( ! in_array( $key, $brand_keys, true ) ) $errors[ 'brand.' . $key ] = 'Unknown brand setting.';
                elseif ( ! is_scalar( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'Brand setting must be text.';
                elseif ( IARF_Email_Identity::has_line_break( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'Line breaks are not permitted.';
            }
            foreach ( [ 'organisation_name' => 160, 'legal_name' => 200, 'postal_address' => 1000 ] as $key => $max ) {
                if ( ! isset( $settings['brand'][ $key ] ) || ! is_string( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'This field must be text.';
                elseif ( in_array( $key, [ 'organisation_name', 'legal_name' ], true ) && '' === trim( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'This field is required.';
                elseif ( strlen( $settings['brand'][ $key ] ) > $max ) $errors[ 'brand.' . $key ] = 'This field is too long.';
            }
            foreach ( [ 'logo_url', 'preference_center_url' ] as $key ) {
                if ( ! empty( $settings['brand'][ $key ] ) && ! self::valid_url( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'URL must be absolute HTTP(S).';
            }
            if ( ! empty( $settings['brand']['support_email'] ) && ! IARF_Email_Identity::is_valid_address( $settings['brand']['support_email'] ) ) $errors['brand.support_email'] = 'Support email is invalid.';
        }

        $identity_keys = [ 'account', 'notifications', 'updates', 'newsletter' ];
        if ( ! is_array( $settings['identities'] ?? null ) ) $errors['identities'] = 'All four email identities are required.';
        else {
            foreach ( array_keys( $settings['identities'] ) as $key ) if ( ! in_array( $key, $identity_keys, true ) ) $errors[ 'identities.' . $key ] = 'Unknown identity.';
            foreach ( $identity_keys as $key ) {
                if ( ! isset( $settings['identities'][ $key ] ) ) { $errors[ 'identities.' . $key ] = 'Identity is required.'; continue; }
                foreach ( IARF_Email_Identity::validate( $key, $settings['identities'][ $key ], [ 'allowed_domains' => IARF_Email_Identity_Resolver::allowed_domains() ] ) as $field => $message ) $errors[ 'identities.' . $key . '.' . $field ] = $message;
            }
        }

        $stream_keys = IARF_Email_Stream_Registry::keys();
        if ( ! is_array( $settings['streams'] ?? null ) ) $errors['streams'] = 'Every email stream requires an identity mapping.';
        else {
            foreach ( array_keys( $settings['streams'] ) as $key ) if ( ! in_array( $key, $stream_keys, true ) ) $errors[ 'streams.' . $key ] = 'Unknown stream.';
            foreach ( $stream_keys as $key ) {
                $stream = $settings['streams'][ $key ] ?? null;
                if ( ! is_array( $stream ) ) { $errors[ 'streams.' . $key ] = 'Stream settings are required.'; continue; }
                foreach ( array_keys( $stream ) as $field ) if ( ! in_array( $field, [ 'identity', 'transport', 'enabled' ], true ) ) $errors[ 'streams.' . $key . '.' . $field ] = 'Unknown stream setting.';
                if ( ! isset( $stream['identity'] ) || ! is_string( $stream['identity'] ) || ! IARF_Email_Identity_Resolver::known_identity( $stream['identity'] ) ) $errors[ 'streams.' . $key . '.identity' ] = 'Identity mapping is invalid.';
                if ( array_key_exists( 'transport', $stream ) && ( ! is_string( $stream['transport'] ) || ! in_array( $stream['transport'], [ 'wp_mail' ], true ) ) ) $errors[ 'streams.' . $key . '.transport' ] = 'Only the built-in wp_mail transport is currently supported.';
                if ( array_key_exists( 'enabled', $stream ) && ! is_bool( $stream['enabled'] ) ) $errors[ 'streams.' . $key . '.enabled' ] = 'Enabled must be boolean.';
                if ( IARF_Email_Stream_Registry::is_mandatory( $key ) && false === ( $stream['enabled'] ?? true ) ) $errors[ 'streams.' . $key . '.enabled' ] = 'This stream is mandatory and cannot be disabled.';
            }
        }
        return $errors;
    }

    public static function save( $settings, $snapshot = null, $expected_revision = null ) {
        $errors = self::validate( $settings );
        if ( ! empty( $errors ) ) return self::save_failure( 400, $errors );

        if ( null === $snapshot ) $snapshot = ( new IARF_Email_Settings_Store() )->read();
        if ( ! is_array( $snapshot ) || empty( $snapshot['ok'] ) || ! is_array( $snapshot['settings'] ?? null ) ) {
            return self::save_failure( 503, [ 'settings' => 'Email settings storage is unavailable.' ] );
        }

        $stored = $snapshot['settings'];
        $effective = self::effective_settings( $stored );
        $current_public = self::project_public_settings( $snapshot, $effective );
        if ( null !== $expected_revision && ( ! is_string( $expected_revision ) || ! hash_equals( $current_public['revision'], $expected_revision ) ) ) {
            return self::save_failure( 409, [ 'expected_revision' => 'Email settings changed after this revision was read.' ] );
        }

        $errors = self::locked_value_errors( $settings, $effective );
        if ( ! empty( $errors ) ) return self::save_failure( 400, $errors );

        // What the site computes with nothing stored. A field the save leaves at this value is not written.
        $baseline = self::project_public_settings( $snapshot, self::effective_settings( [] ) );
        $store = new IARF_Email_Settings_Store();
        $write = $store->write( $snapshot, $settings, static function( $candidate ) use ( $effective ) {
            $errors = self::validate( $candidate );
            if ( ! empty( $errors ) ) return $errors;
            return self::locked_value_errors( $candidate, $effective );
        }, static function( $candidate ) use ( $stored, $current_public, $baseline ) {
            return self::persisted_settings( $candidate, $stored, $current_public, $baseline );
        } );
        if ( empty( $write['ok'] ) ) return self::save_failure( $write['status'] ?? 503, $write['errors'] ?? [] );

        $committed_snapshot = $write['snapshot'];
        $committed_effective = self::effective_settings( $committed_snapshot['settings'] );
        $committed_public = self::project_public_settings( $committed_snapshot, $committed_effective );
        return [
            'ok' => true,
            'status' => 200,
            'errors' => [],
            'snapshot' => $committed_snapshot,
            'settings' => $committed_public,
            'effective' => $committed_effective,
        ];
    }

    public static function public_settings( $snapshot = null ) {
        if ( null === $snapshot ) $snapshot = ( new IARF_Email_Settings_Store() )->read();
        if ( ! is_array( $snapshot ) || empty( $snapshot['ok'] ) || ! is_array( $snapshot['settings'] ?? null ) ) return [];
        $effective = self::effective_settings( $snapshot['settings'] );
        return self::project_public_settings( $snapshot, $effective );
    }

    private static function project_public_settings( $snapshot, $effective ) {
        $identity_fields = [ 'from_name', 'from_address', 'fixed_reply_to', 'list_id' ];
        $identities = [];
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity ) {
            $identities[ $identity ] = [];
            foreach ( $identity_fields as $field ) $identities[ $identity ][ $field ] = is_scalar( $effective['identities'][ $identity ][ $field ] ?? null ) ? (string) $effective['identities'][ $identity ][ $field ] : '';
        }
        $streams = [];
        foreach ( IARF_Email_Stream_Registry::all() as $stream => $policy ) {
            $values = is_array( $effective['streams'][ $stream ] ?? null ) ? $effective['streams'][ $stream ] : [];
            $streams[ $stream ] = [
                'identity' => self::known_identity_value( $values['identity'] ?? $policy['identity'] ),
                'transport' => 'wp_mail',
                // Mandatory streams are always presented as enabled even if
                // a stale option or protected override contains false.
                'enabled' => IARF_Email_Stream_Registry::is_mandatory( $stream ) || ( isset( $values['enabled'] ) ? (bool) $values['enabled'] : true ),
            ];
        }
        $public_settings = [
            'schema_version' => self::SCHEMA_VERSION,
            'brand' => IARF_Email_Brand::effective( $effective ),
            'identities' => $identities,
            'streams' => $streams,
            'locks' => self::public_locks(),
        ];
        $public_settings['revision'] = self::revision( $snapshot, $public_settings );
        return $public_settings;
    }

    private static function revision( $snapshot, $public_settings ) {
        $exists = ! empty( $snapshot['exists'] );
        $value = [
            $exists,
            $exists ? ( $snapshot['raw'] ?? null ) : null,
            $public_settings,
        ];
        $value = self::sort_associative_keys( $value );
        $encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value ) : json_encode( $value );
        if ( ! is_string( $encoded ) ) $encoded = serialize( $value );
        return hash( 'sha256', $encoded );
    }

    private static function sort_associative_keys( $value ) {
        if ( ! is_array( $value ) ) return $value;
        foreach ( $value as $key => $item ) $value[ $key ] = self::sort_associative_keys( $item );
        if ( [] !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) ksort( $value, SORT_STRING );
        return $value;
    }

    private static function locked_value_errors( $settings, $effective ) {
        $errors = [];
        foreach ( self::locks() as $path => $reason ) {
            $incoming = self::get_path( $settings, $path );
            $configured = self::get_path( $effective, $path );
            if ( null !== $incoming && null !== $configured && ( is_scalar( $incoming ) && is_scalar( $configured ) ? (string) $incoming !== (string) $configured : $incoming !== $configured ) ) {
                $errors[ $path ] = 'This field is locked by protected host configuration.';
            }
        }
        return $errors;
    }

    private static function save_failure( $status, $errors ) {
        return [ 'ok' => false, 'status' => (int) $status, 'errors' => $errors ];
    }

    private static function public_locks() {
        $known = [];
        foreach ( [ 'organisation_name', 'legal_name', 'postal_address', 'logo_url', 'support_email', 'preference_center_url' ] as $field ) $known[ 'brand.' . $field ] = true;
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity ) foreach ( [ 'from_name', 'from_address', 'fixed_reply_to', 'list_id' ] as $field ) $known[ 'identities.' . $identity . '.' . $field ] = true;
        foreach ( IARF_Email_Stream_Registry::keys() as $stream ) foreach ( [ 'identity', 'transport', 'enabled' ] as $field ) $known[ 'streams.' . $stream . '.' . $field ] = true;
        $locks = [];
        foreach ( self::locks() as $path => $reason ) if ( isset( $known[ $path ] ) ) $locks[ $path ] = self::safe_lock_reason( $reason );
        return $locks;
    }

    private static function known_identity_value( $value ) {
        $value = sanitize_key( (string) $value );
        return IARF_Email_Identity_Resolver::known_identity( $value ) ? $value : 'account';
    }

    private static function safe_lock_reason( $reason ) {
        $reason = preg_replace( '/[^a-z0-9_-]/i', '', (string) $reason );
        return substr( $reason, 0, 64 );
    }

    private static function deep_merge( $base, $extra ) {
        if ( ! is_array( $base ) || ! is_array( $extra ) ) return $extra;
        foreach ( $extra as $key => $value ) $base[ $key ] = is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) ? self::deep_merge( $base[ $key ], $value ) : $value;
        return $base;
    }

    private static function flatten_keys( $values, $prefix = '' ) {
        $keys = [];
        foreach ( $values as $key => $value ) {
            $path = '' === $prefix ? (string) $key : $prefix . '.' . $key;
            if ( is_array( $value ) && ! empty( $value ) ) $keys = array_merge( $keys, self::flatten_keys( $value, $path ) );
            else $keys[] = $path;
        }
        return $keys;
    }

    private static function apply_identity_locks( $settings ) {
        if ( ! is_array( $settings['identities'] ?? null ) ) $settings['identities'] = [];
        $overrides = defined( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) && is_array( constant( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) )
            ? constant( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) : [];
        foreach ( array_keys( $settings['identities'] ) as $identity ) {
            if ( defined( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' ) ) $settings['identities'][ $identity ]['from_address'] = (string) constant( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' );
            if ( defined( 'IARF_EMAIL_DEFAULT_REPLY_TO' ) ) $settings['identities'][ $identity ]['fixed_reply_to'] = (string) constant( 'IARF_EMAIL_DEFAULT_REPLY_TO' );
        }
        foreach ( $overrides as $identity => $values ) {
            if ( isset( $settings['identities'][ $identity ] ) && is_array( $values ) ) $settings['identities'][ $identity ] = self::deep_merge( $settings['identities'][ $identity ], $values );
        }
        return $settings;
    }

    /**
     * Keep safety-critical streams enabled when old or malformed storage
     * contains an attempted disablement. Validation still rejects new writes
     * that explicitly set a mandatory stream to false.
     */
    private static function enforce_mandatory_streams( $settings ) {
        if ( ! is_array( $settings['streams'] ?? null ) ) return $settings;
        foreach ( IARF_Email_Stream_Registry::all() as $key => $policy ) {
            if ( ! empty( $policy['optional'] ) ) continue;
            if ( ! isset( $settings['streams'][ $key ] ) || ! is_array( $settings['streams'][ $key ] ) ) {
                $settings['streams'][ $key ] = [
                    'identity' => $policy['identity'],
                    'transport' => 'wp_mail',
                    'enabled' => true,
                ];
                continue;
            }
            $settings['streams'][ $key ]['enabled'] = true;
        }
        return $settings;
    }

    /**
     * The tree a save stores. The option keeps what it already holds, except
     * the fields the save changed: a changed field is stored unless it equals
     * what the site computes with nothing stored, and then it is removed, so it
     * follows the host again. A field the save left alone is never written, so
     * an address derived from the domain or a protected override is not frozen.
     */
    private static function persisted_settings( $candidate, $stored, $before, $baseline ) {
        $persisted = $stored;
        $persisted['schema_version'] = self::SCHEMA_VERSION;
        foreach ( self::stored_field_paths() as $path ) {
            if ( ! self::has_path( $candidate, $path ) ) continue;
            $value = self::get_path( $candidate, $path );
            if ( $value === self::get_path( $before, $path ) ) continue;
            $persisted = $value === self::get_path( $baseline, $path )
                ? self::unset_path( $persisted, $path )
                : self::set_path( $persisted, $path, $value );
        }
        return $persisted;
    }

    private static function stored_field_paths() {
        $paths = [];
        foreach ( [ 'organisation_name', 'legal_name', 'postal_address', 'logo_url', 'support_email', 'preference_center_url' ] as $field ) {
            $paths[] = 'brand.' . $field;
        }
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $identity ) {
            foreach ( [ 'from_name', 'from_address', 'fixed_reply_to', 'list_id' ] as $field ) {
                $paths[] = 'identities.' . $identity . '.' . $field;
            }
        }
        foreach ( IARF_Email_Stream_Registry::keys() as $stream ) {
            foreach ( [ 'identity', 'transport', 'enabled' ] as $field ) {
                $paths[] = 'streams.' . $stream . '.' . $field;
            }
        }
        return $paths;
    }

    private static function has_path( $values, $path ) {
        foreach ( explode( '.', (string) $path ) as $key ) {
            if ( ! is_array( $values ) || ! array_key_exists( $key, $values ) ) return false;
            $values = $values[ $key ];
        }
        return true;
    }

    private static function set_path( $values, $path, $value ) {
        [ $head, $rest ] = array_pad( explode( '.', (string) $path, 2 ), 2, null );
        if ( null === $rest ) {
            $values[ $head ] = $value;
            return $values;
        }
        $child = is_array( $values[ $head ] ?? null ) ? $values[ $head ] : [];
        $values[ $head ] = self::set_path( $child, $rest, $value );
        return $values;
    }

    /** Removes a stored field, and any section that the removal leaves empty. */
    private static function unset_path( $values, $path ) {
        [ $head, $rest ] = array_pad( explode( '.', (string) $path, 2 ), 2, null );
        if ( ! is_array( $values ) || ! array_key_exists( $head, $values ) ) return $values;
        if ( null === $rest ) {
            unset( $values[ $head ] );
            return $values;
        }
        if ( is_array( $values[ $head ] ) ) {
            $values[ $head ] = self::unset_path( $values[ $head ], $rest );
            if ( [] === $values[ $head ] ) unset( $values[ $head ] );
        }
        return $values;
    }

    private static function get_path( $values, $path ) {
        foreach ( explode( '.', (string) $path ) as $key ) {
            if ( ! is_array( $values ) || ! array_key_exists( $key, $values ) ) return null;
            $values = $values[ $key ];
        }
        return $values;
    }

    private static function valid_url( $url ) {
        if ( ! is_string( $url ) || IARF_Email_Identity::has_line_break( $url ) ) return false;
        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
        return is_array( $parts ) && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true ) && '' !== (string) ( $parts['host'] ?? '' ) && empty( $parts['user'] ) && empty( $parts['pass'] );
    }
}
