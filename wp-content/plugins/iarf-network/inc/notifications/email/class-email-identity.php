<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A visible sender identity.  This value is intentionally independent of a
 * transport account or provider credential.
 */
class IARF_Email_Identity {
    private $key;
    private $from_name;
    private $from_address;
    private $fixed_reply_to;
    private $list_id;

    public function __construct( $key, $from_name, $from_address, $fixed_reply_to = '', $list_id = '' ) {
        $this->key = (string) $key;
        $this->from_name = (string) $from_name;
        $this->from_address = (string) $from_address;
        $this->fixed_reply_to = (string) $fixed_reply_to;
        $this->list_id = self::canonical_list_id( $list_id );
    }

    public static function from_array( $key, $values, $constraints = [] ) {
        $errors = self::validate( $key, $values, $constraints );
        if ( ! empty( $errors ) ) {
            return false;
        }

        return new self(
            $key,
            $values['from_name'],
            $values['from_address'],
            $values['fixed_reply_to'] ?? '',
            $values['list_id'] ?? ''
        );
    }

    public static function validate( $key, $values, $constraints = [] ) {
        $errors = [];
        if ( ! is_string( $key ) || '' === trim( $key ) ) {
            $errors['key'] = 'Identity key is required.';
        } elseif ( preg_match( '/[^a-z0-9_\-]/i', $key ) ) {
            $errors['key'] = 'Identity key contains unsupported characters.';
        }

        if ( ! is_array( $values ) ) {
            return array_merge( $errors, [ 'identity' => 'Identity configuration must be an array.' ] );
        }

        $allowed = [ 'from_name', 'from_address', 'fixed_reply_to', 'list_id' ];
        foreach ( array_keys( $values ) as $field ) {
            if ( ! in_array( $field, $allowed, true ) ) {
                $errors[ $field ] = 'Unknown identity setting.';
            }
        }

        foreach ( [ 'from_name', 'from_address', 'fixed_reply_to', 'list_id' ] as $field ) {
            if ( isset( $values[ $field ] ) && ! is_scalar( $values[ $field ] ) ) {
                $errors[ $field ] = 'Identity setting must be text.';
            } elseif ( isset( $values[ $field ] ) && self::has_line_break( $values[ $field ] ) ) {
                $errors[ $field ] = 'Line breaks are not permitted.';
            }
        }

        if ( empty( $values['from_name'] ) || ! is_string( $values['from_name'] ) ) {
            $errors['from_name'] = 'From name is required.';
        } elseif ( strlen( $values['from_name'] ) > 160 ) {
            $errors['from_name'] = 'From name is too long.';
        }
        if ( empty( $values['from_address'] ) || ! self::is_valid_address( $values['from_address'] ) ) {
            $errors['from_address'] = 'From address is invalid.';
        } elseif ( strlen( $values['from_address'] ) > 254 ) {
            $errors['from_address'] = 'From address is too long.';
        }
        if ( ! empty( $values['fixed_reply_to'] ) && ! self::is_valid_address( $values['fixed_reply_to'] ) ) {
            $errors['fixed_reply_to'] = 'Fixed Reply-To address is invalid.';
        } elseif ( ! empty( $values['fixed_reply_to'] ) && strlen( $values['fixed_reply_to'] ) > 254 ) {
            $errors['fixed_reply_to'] = 'Fixed Reply-To address is too long.';
        }
        if ( ! empty( $values['list_id'] ) && ! self::is_valid_list_id( $values['list_id'] ) ) {
            $errors['list_id'] = 'List-ID is invalid.';
        }

        $allowed_domains = [];
        if ( isset( $constraints['allowed_domains'] ) ) {
            $allowed_domains = self::normalize_domains( $constraints['allowed_domains'] );
        }
        if ( ! empty( $allowed_domains ) ) {
            foreach ( [ 'from_address', 'fixed_reply_to' ] as $field ) {
                if ( ! empty( $values[ $field ] ) && ! self::address_matches_domains( $values[ $field ], $allowed_domains ) ) {
                    $errors[ $field ] = 'Address domain is not allowed.';
                }
            }
            if ( ! empty( $values['list_id'] ) && ! self::list_id_matches_domains( $values['list_id'], $allowed_domains ) ) {
                $errors['list_id'] = 'List-ID domain is not allowed.';
            }
        }

        return $errors;
    }

    public function key() {
        return $this->key;
    }

    public function from_name() {
        return $this->from_name;
    }

    public function from_address() {
        return $this->from_address;
    }

    public function fixed_reply_to() {
        return $this->fixed_reply_to;
    }

    public function list_id() {
        return $this->list_id;
    }

    public function to_array() {
        return [
            'from_name' => $this->from_name,
            'from_address' => $this->from_address,
            'fixed_reply_to' => $this->fixed_reply_to,
            'list_id' => $this->list_id,
        ];
    }

    public static function has_line_break( $value ) {
        return false !== strpos( (string) $value, "\r" ) || false !== strpos( (string) $value, "\n" );
    }

    /**
     * A display name for a Reply-To header. WordPress splits Reply-To at
     * commas and keeps only what follows the first one, so the name keeps no
     * commas, quotes, semicolons, angle brackets or control characters.
     */
    public static function reply_display_name( $name ) {
        $name = preg_replace( '/[\x00-\x1f\x7f<>,;"\\\\]+/u', ' ', (string) $name ) ?? '';
        return trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' );
    }

    public static function is_valid_address( $address ) {
        if ( ! is_string( $address ) || self::has_line_break( $address ) ) return false;
        $address = trim( $address );
        if ( '' === $address ) return false;
        if ( function_exists( 'is_email' ) ) return false !== is_email( $address );
        return false !== filter_var( $address, FILTER_VALIDATE_EMAIL );
    }

    public static function is_valid_list_id( $list_id ) {
        if ( ! is_string( $list_id ) || self::has_line_break( $list_id ) ) return false;
        $list_id = self::canonical_list_id( $list_id );
        if ( '' === $list_id || strlen( $list_id ) > 255 ) return false;

        // RFC 2919 List-IDs are domain-style identifiers, not mailboxes.
        // Keep the configurable subset deliberately conservative so the
        // value remains safe and predictable across mail providers.
        return (bool) preg_match( '/^[a-z0-9](?:[a-z0-9._+-]*[a-z0-9])?$/i', $list_id )
            && false !== strpos( $list_id, '.' )
            && false === strpos( $list_id, '..' );
    }

    public static function canonical_list_id( $list_id ) {
        $list_id = trim( (string) $list_id );
        if ( preg_match( '/<([^<>]+)>\s*$/', $list_id, $matches ) ) {
            $list_id = trim( $matches[1] );
        }
        return strtolower( $list_id );
    }

    public static function normalize_domains( $domains ) {
        if ( is_string( $domains ) ) {
            $domains = preg_split( '/\s*,\s*/', $domains, -1, PREG_SPLIT_NO_EMPTY );
        }
        if ( ! is_array( $domains ) ) return [];

        $normalized = [];
        foreach ( $domains as $domain ) {
            if ( ! is_scalar( $domain ) ) continue;
            $domain = strtolower( trim( (string) $domain ) );
            $domain = ltrim( $domain, '@' );
            if ( '' !== $domain && false === strpos( $domain, '..' ) && '.' !== $domain[0] && '.' !== substr( $domain, -1 ) && preg_match( '/^[a-z0-9.-]+$/', $domain ) ) {
                $normalized[] = $domain;
            }
        }
        return array_values( array_unique( $normalized ) );
    }

    private static function address_matches_domains( $address, $domains ) {
        $at = strrpos( (string) $address, '@' );
        if ( false === $at ) return false;
        return in_array( strtolower( substr( (string) $address, $at + 1 ) ), $domains, true );
    }

    private static function list_id_matches_domains( $list_id, $domains ) {
        $list_id = self::canonical_list_id( $list_id );
        foreach ( $domains as $domain ) {
            if ( $list_id === $domain || substr( $list_id, -( strlen( $domain ) + 1 ) ) === '.' . $domain ) {
                return true;
            }
        }
        return false;
    }
}
