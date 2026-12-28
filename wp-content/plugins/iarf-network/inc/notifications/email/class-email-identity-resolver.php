<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Resolves stream identities from safe, non-secret site configuration.
 *
 * The option is intentionally only a convenience layer.  A host can lock
 * values with constants, and those values always take precedence.
 */
class IARF_Email_Identity_Resolver {
    private static $last_errors = [];

    public static function resolve( $stream_key = '', $context = [], $stored_settings = null ) {
        // Errors describe this resolution only. A safe fallback identity may
        // still be returned, but callers must be able to inspect these errors.
        self::$last_errors = [];
        $stream_key = self::normalize_key( $stream_key );
        if ( '' === $stream_key ) $stream_key = IARF_Email_Stream_Registry::default_stream();
        $stream = IARF_Email_Stream_Registry::get( $stream_key );
        if ( ! $stream ) {
            self::$last_errors = [ 'stream' => 'Unknown email stream.' ];
            return false;
        }

        $settings = func_num_args() > 2 ? self::settings( $stored_settings ) : self::settings();
        $identity_key = $stream['identity'];
        if ( isset( $settings['streams'][ $stream_key ]['identity'] ) && is_scalar( $settings['streams'][ $stream_key ]['identity'] ) && '' !== (string) $settings['streams'][ $stream_key ]['identity'] ) {
            $candidate = self::normalize_key( $settings['streams'][ $stream_key ]['identity'] );
            if ( self::known_identity( $candidate ) ) {
                $identity_key = $candidate;
            } else {
                self::$last_errors[ 'streams.' . $stream_key . '.identity' ] = 'Unknown identity.';
            }
        }
        if ( ! empty( $context['identity_key'] ) && is_scalar( $context['identity_key'] ) ) {
            $candidate = self::normalize_key( $context['identity_key'] );
            if ( self::known_identity( $candidate ) ) {
                $identity_key = $candidate;
            }
        }

        $defaults = self::default_identity( $identity_key );
        $configured = [];
        if ( isset( $settings['identities'][ $identity_key ] ) && is_array( $settings['identities'][ $identity_key ] ) ) {
            $configured = $settings['identities'][ $identity_key ];
        }
        $values = array_merge( $defaults, $configured );
        $host_overrides = self::host_identity_overrides();
        if ( isset( $host_overrides[ $identity_key ] ) && is_array( $host_overrides[ $identity_key ] ) ) {
            $values = array_merge( $values, $host_overrides[ $identity_key ] );
        }

        $errors = IARF_Email_Identity::validate( $identity_key, $values, [
            'allowed_domains' => self::allowed_domains(),
        ] );
        if ( ! empty( $errors ) ) {
            foreach ( $errors as $field => $message ) {
                self::$last_errors[ 'identities.' . $identity_key . '.' . $field ] = $message;
            }
            return IARF_Email_Identity::from_array( $identity_key, $defaults, [
                'allowed_domains' => self::allowed_domains(),
            ] );
        }

        return IARF_Email_Identity::from_array( $identity_key, $values, [
            'allowed_domains' => self::allowed_domains(),
        ] );
    }

    public static function settings( $stored_settings = null ) {
        $settings = [];
        if ( func_num_args() > 0 ) {
            $settings = $stored_settings;
        } elseif ( function_exists( 'get_option' ) ) {
            $settings = get_option( 'iarf_email_settings_v1', [] );
        }
        if ( ! is_array( $settings ) ) $settings = [];
        if ( function_exists( 'apply_filters' ) ) {
            /**
             * Changes the saved e-mail settings before a sender identity is resolved from them.
             * Return the full settings array, as any value that is not an array is ignored.
             */
            $filtered = apply_filters( 'iarf_email_settings', $settings );
            if ( is_array( $filtered ) ) $settings = $filtered;
        }
        if ( defined( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) && is_array( constant( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) ) ) {
            $settings = self::deep_merge( $settings, constant( 'IARF_EMAIL_SETTINGS_OVERRIDE' ) );
        } elseif ( function_exists( 'apply_filters' ) ) {
            /**
             * Overrides the saved e-mail settings from code, unless the IARF_EMAIL_SETTINGS_OVERRIDE constant is defined.
             * Return the settings array with your changes, as a value that is not an array is ignored.
             */
            $filtered = apply_filters( 'iarf_email_settings_override', $settings );
            if ( is_array( $filtered ) ) $settings = $filtered;
        }
        self::validate_settings( $settings );
        return $settings;
    }

    public static function validate_settings( $settings ) {
        $errors = [];
        if ( ! is_array( $settings ) ) {
            self::$last_errors = [ 'settings' => 'Email settings must be an array.' ];
            return self::$last_errors;
        }

        $known = [ 'schema_version', 'brand', 'identities', 'streams' ];
        foreach ( array_keys( $settings ) as $key ) {
            if ( ! in_array( $key, $known, true ) ) $errors[ $key ] = 'Unknown email setting.';
        }
        if ( isset( $settings['schema_version'] ) && ( ! is_scalar( $settings['schema_version'] ) || 1 !== (int) $settings['schema_version'] ) ) {
            $errors['schema_version'] = 'Unsupported email settings schema.';
        }

        if ( isset( $settings['brand'] ) ) {
            if ( ! is_array( $settings['brand'] ) ) {
                $errors['brand'] = 'Brand settings must be an array.';
            } else {
                $brand_keys = [ 'organisation_name', 'legal_name', 'postal_address', 'logo_url', 'support_email', 'preference_center_url' ];
                foreach ( array_keys( $settings['brand'] ) as $key ) {
                    if ( ! in_array( $key, $brand_keys, true ) ) $errors[ 'brand.' . $key ] = 'Unknown brand setting.';
                    elseif ( ! is_scalar( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'Brand setting must be text.';
                    elseif ( IARF_Email_Identity::has_line_break( $settings['brand'][ $key ] ) ) $errors[ 'brand.' . $key ] = 'Line breaks are not permitted.';
                }
                if ( ! empty( $settings['brand']['support_email'] ) && ! IARF_Email_Identity::is_valid_address( $settings['brand']['support_email'] ) ) {
                    $errors['brand.support_email'] = 'Support email is invalid.';
                }
            }
        }

        if ( isset( $settings['identities'] ) ) {
            if ( ! is_array( $settings['identities'] ) ) {
                $errors['identities'] = 'Identities must be an array.';
            } else {
                foreach ( $settings['identities'] as $key => $identity ) {
                    if ( ! self::known_identity( $key ) ) {
                        $errors[ 'identities.' . $key ] = 'Unknown identity.';
                        continue;
                    }
                    $identity_errors = IARF_Email_Identity::validate( $key, $identity, [ 'allowed_domains' => self::allowed_domains() ] );
                    foreach ( $identity_errors as $field => $message ) $errors[ 'identities.' . $key . '.' . $field ] = $message;
                }
            }
        }

        if ( isset( $settings['streams'] ) ) {
            if ( ! is_array( $settings['streams'] ) ) {
                $errors['streams'] = 'Streams must be an array.';
            } else {
                foreach ( $settings['streams'] as $key => $stream ) {
                    if ( ! IARF_Email_Stream_Registry::has( $key ) ) {
                        $errors[ 'streams.' . $key ] = 'Unknown stream.';
                        continue;
                    }
                    if ( ! is_array( $stream ) ) {
                        $errors[ 'streams.' . $key ] = 'Stream settings must be an array.';
                        continue;
                    }
                    foreach ( array_keys( $stream ) as $field ) {
                        if ( ! in_array( $field, [ 'identity', 'transport', 'enabled' ], true ) ) $errors[ 'streams.' . $key . '.' . $field ] = 'Unknown stream setting.';
                    }
                    if ( isset( $stream['identity'] ) && ( ! is_scalar( $stream['identity'] ) || ! self::known_identity( $stream['identity'] ) ) ) $errors[ 'streams.' . $key . '.identity' ] = 'Unknown identity.';
                }
            }
        }
        self::$last_errors = $errors;
        return $errors;
    }

    public static function errors() {
        return self::$last_errors;
    }

    public static function allowed_domains() {
        $has_host_value = defined( 'IARF_EMAIL_ALLOWED_FROM_DOMAINS' );
        $domains = $has_host_value ? constant( 'IARF_EMAIL_ALLOWED_FROM_DOMAINS' ) : [];
        /**
         * Sets the domains allowed in sender and reply addresses and list IDs, unless IARF_EMAIL_ALLOWED_FROM_DOMAINS is defined.
         * Return a list or comma-separated string of domain names; an empty value allows any domain.
         */
        if ( ! $has_host_value && function_exists( 'apply_filters' ) ) $domains = apply_filters( 'iarf_email_allowed_from_domains', $domains );
        return IARF_Email_Identity::normalize_domains( $domains );
    }

    public static function known_identity( $key ) {
        $key = self::normalize_key( $key );
        return in_array( $key, [ 'account', 'notifications', 'updates', 'newsletter' ], true );
    }

    private static function default_identity( $key ) {
        $site_name = function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '';
        $site_name = trim( (string) $site_name );
        if ( '' === $site_name ) $site_name = 'Network';
        $from = self::safe_site_address();
        $reply = $from;
        // A deployment can preserve its existing identities by setting
        // these protected constants. Generic/open-source installs must never
        // silently inherit a site address.
        if ( defined( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' ) ) $from = (string) constant( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' );
        if ( defined( 'IARF_EMAIL_DEFAULT_REPLY_TO' ) ) $reply = (string) constant( 'IARF_EMAIL_DEFAULT_REPLY_TO' );
        return [
            'from_name' => $site_name,
            'from_address' => $from,
            'fixed_reply_to' => $reply,
            'list_id' => '',
        ];
    }

    private static function host_identity_overrides() {
        $has_host_value = defined( 'IARF_EMAIL_IDENTITY_OVERRIDES' );
        $overrides = $has_host_value ? constant( 'IARF_EMAIL_IDENTITY_OVERRIDES' ) : [];
        /**
         * Overrides sender identity fields, such as names and addresses, unless IARF_EMAIL_IDENTITY_OVERRIDES is defined.
         * Return an array keyed by identity (account, notifications, updates, newsletter) holding the fields to replace.
         */
        if ( ! $has_host_value && function_exists( 'apply_filters' ) ) $overrides = apply_filters( 'iarf_email_identity_overrides', $overrides );
        $overrides = is_array( $overrides ) ? $overrides : [];
        // Default identity constants are host-managed locks, not editable
        // option defaults. Apply them after stored settings below.
        foreach ( [ 'account', 'notifications', 'updates', 'newsletter' ] as $key ) {
            // A deployment-wide default fills only unset identities. An
            // explicit per-identity override is more specific and must win.
            if ( defined( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' ) && ( ! isset( $overrides[ $key ]['from_address'] ) || '' === (string) $overrides[ $key ]['from_address'] ) ) {
                $overrides[ $key ]['from_address'] = (string) constant( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS' );
            }
            if ( defined( 'IARF_EMAIL_DEFAULT_REPLY_TO' ) && ( ! isset( $overrides[ $key ]['fixed_reply_to'] ) || '' === (string) $overrides[ $key ]['fixed_reply_to'] ) ) {
                $overrides[ $key ]['fixed_reply_to'] = (string) constant( 'IARF_EMAIL_DEFAULT_REPLY_TO' );
            }
        }
        return $overrides;
    }

    private static function safe_site_address() {
        $url = function_exists( 'home_url' ) ? home_url() : '';
        $host = '';
        if ( function_exists( 'wp_parse_url' ) ) $host = (string) wp_parse_url( $url, PHP_URL_HOST );
        elseif ( function_exists( 'parse_url' ) ) $host = (string) parse_url( $url, PHP_URL_HOST );
        $host = strtolower( trim( (string) $host ) );
        if ( '' === $host || 1 !== preg_match( '/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/i', $host ) ) return '';
        $address = 'wordpress@' . $host;
        return IARF_Email_Identity::is_valid_address( $address ) ? $address : '';
    }

    private static function normalize_key( $key ) {
        $key = (string) $key;
        return function_exists( 'sanitize_key' )
            ? sanitize_key( $key )
            : strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
    }

    private static function deep_merge( $base, $extra ) {
        if ( ! is_array( $base ) || ! is_array( $extra ) ) return $extra;
        foreach ( $extra as $key => $value ) {
            $base[ $key ] = is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] )
                ? self::deep_merge( $base[ $key ], $value )
                : $value;
        }
        return $base;
    }
}
