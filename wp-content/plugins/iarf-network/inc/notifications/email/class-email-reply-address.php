<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Issues and validates opaque reply-by-email capability addresses.
 *
 * Reply domains are deployment configuration, not request data. The current
 * domain is used for issuance; accepted legacy domains are retained for the
 * lifetime of already-issued capabilities during a domain migration.
 */
final class IARF_Email_Reply_Address {
    /** The token a new address carries: 160 bits as 40 hex characters, so the local part stays within 64 octets. */
    const ISSUED_TOKEN_PATTERN = '[a-f0-9]{40}';
    /** Tokens an address may carry: the issued form and the 64-character form of earlier capabilities. */
    const TOKEN_PATTERN = '(?:[a-f0-9]{40}|[a-f0-9]{64})';

    public static function issue( $user_id, $context, $item_id ) {
        $user_id = (int) $user_id;
        $item_id = (int) $item_id;
        $context = self::normalize_key( $context );
        if (
            $user_id <= 0
            || $item_id <= 0
            || ! in_array( $context, [ 'activity', 'message' ], true )
        ) {
            return false;
        }

        $domain = self::current_domain();
        if ( ! is_string( $domain ) || '' === $domain ) return false;

        $store = $GLOBALS['iarf_email_reply_capability_store'] ?? null;
        $user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
        $sender = $user && ! empty( $user->user_email )
            ? self::normalize_sender( $user->user_email )
            : '';
        if ( ! $store instanceof IARF_Email_Reply_Capability_Store || '' === $sender ) {
            return false;
        }

        $ttl = defined( 'DAY_IN_SECONDS' ) ? 30 * DAY_IN_SECONDS : 2592000;
        $token = $store->issue( $user_id, $context, $item_id, $ttl, $sender );
        if ( ! is_string( $token ) || 1 !== preg_match( '/^' . self::ISSUED_TOKEN_PATTERN . '$/', $token ) ) {
            return false;
        }

        return self::format_normalized_token( $token, $domain );
    }

    /**
     * Parse a full reply address or a single display-name mailbox value.
     *
     * Returns a normalized address, token, and accepted domain, or false.
     */
    public static function parse( $value ) {
        if ( ! is_scalar( $value ) ) return false;
        $value = trim( (string) $value );
        if ( '' === $value || self::has_control_character( $value ) ) return false;
        if ( substr_count( $value, '<' ) > 0 || substr_count( $value, '>' ) > 0 ) {
            if ( 1 !== substr_count( $value, '<' ) || 1 !== substr_count( $value, '>' ) ) {
                return false;
            }
            if ( ! preg_match( '/^([^<>]+)<\s*([^<>\s]+)\s*>$/', $value, $matches ) ) {
                return false;
            }
            if ( '' === trim( $matches[1] ) ) return false;
            $value = $matches[2];
        }

        if ( false !== strpos( $value, ',' ) || false !== strpos( $value, ';' ) ) return false;
        if ( ! preg_match( '/^reply\+((?:[a-f0-9]{40}|[a-f0-9]{64}))@([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)$/i', $value, $matches ) ) {
            return false;
        }

        $token = strtolower( $matches[1] );
        $domain = self::normalize_domain( $matches[2] );
        if ( ! is_string( $domain ) || ! in_array( $domain, self::accepted_domains(), true ) ) {
            return false;
        }

        return [
            'address' => self::format_normalized_token( $token, $domain ),
            'token'   => $token,
            'domain'  => $domain,
        ];
    }

    public static function current_domain() {
        $has_host_value = defined( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN' );
        // Post-by-reply is an optional deployment capability. Open-source
        // installations must not silently issue addresses at an IARF-owned
        // domain (or at a guessed site domain) without a working inbound
        // mailbox route.
        $domain = $has_host_value ? constant( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN' ) : '';
        if ( ! $has_host_value && function_exists( 'apply_filters' ) ) {
            /**
             * Filters the domain of new reply-by-email addresses when IARF_EMAIL_REPLY_CURRENT_DOMAIN is not defined.
             * Return a domain name; an empty value, the default, leaves reply by email off.
             */
            $domain = apply_filters( 'iarf_email_reply_current_domain', $domain );
        }
        return self::normalize_domain( $domain );
    }

    public static function accepted_domains() {
        $current = self::current_domain();
        if ( ! is_string( $current ) || '' === $current ) return [];

        $has_host_value = defined( 'IARF_EMAIL_REPLY_ACCEPTED_DOMAINS' );
        $configured = $has_host_value ? constant( 'IARF_EMAIL_REPLY_ACCEPTED_DOMAINS' ) : [];
        if ( ! $has_host_value && function_exists( 'apply_filters' ) ) {
            /**
             * Filters the other domains whose reply addresses are still accepted when
             * IARF_EMAIL_REPLY_ACCEPTED_DOMAINS is not defined. Return a list or a comma-separated string; the
             * current domain is always accepted.
             */
            $configured = apply_filters( 'iarf_email_reply_accepted_domains', $configured );
        }
        $domains = [ $current ];
        foreach ( self::domain_values( $configured ) as $candidate ) {
            $candidate = self::normalize_domain( $candidate );
            if ( is_string( $candidate ) && '' !== $candidate && ! in_array( $candidate, $domains, true ) ) {
                $domains[] = $candidate;
            }
        }
        return $domains;
    }

    public static function format_token( $token ) {
        $token = strtolower( trim( (string) $token ) );
        return self::format_normalized_token( $token, self::current_domain() );
    }

    private static function format_normalized_token( $token, $domain ) {
        if (
            ! is_string( $domain )
            || '' === $domain
            || 1 !== preg_match( '/^' . self::TOKEN_PATTERN . '$/', $token )
        ) {
            return false;
        }
        return 'reply+' . $token . '@' . $domain;
    }

    private static function normalize_sender( $sender ) {
        $sender = strtolower( trim( (string) $sender ) );
        if ( function_exists( 'sanitize_email' ) ) $sender = strtolower( sanitize_email( $sender ) );
        if ( strlen( $sender ) > 254 || ! filter_var( $sender, FILTER_VALIDATE_EMAIL ) ) return '';
        return $sender;
    }

    private static function domain_values( $configured ) {
        if ( is_string( $configured ) ) return preg_split( '/\s*,\s*/', $configured, -1, PREG_SPLIT_NO_EMPTY );
        return is_array( $configured ) ? $configured : [];
    }

    private static function normalize_domain( $domain ) {
        if ( ! is_scalar( $domain ) ) return false;
        $domain = strtolower( trim( (string) $domain ) );
        if ( '' === $domain || self::has_control_character( $domain ) ) return false;
        $domain = rtrim( $domain, '.' );
        if ( strlen( $domain ) > 253 || '' === $domain ) return false;
        $labels = explode( '.', $domain );
        foreach ( $labels as $label ) {
            if ( '' === $label || strlen( $label ) > 63 || ! preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label ) ) {
                return false;
            }
        }
        return $domain;
    }

    private static function normalize_key( $value ) {
        return function_exists( 'sanitize_key' )
            ? sanitize_key( (string) $value )
            : strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) );
    }

    private static function has_control_character( $value ) {
        return 1 === preg_match( '/[\x00-\x1f\x7f]/', (string) $value );
    }
}
