<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** WordPress core transport; SMTP/API plugins remain deployment choices. */
class IARF_Wp_Mail_Transport implements IARF_Email_Transport {
    /** Run after ordinary plugin phpmailer_init callbacks for admin probes. */
    const DIAGNOSTIC_HOOK_PRIORITY = 99999;

    public function key() {
        return 'wp_mail';
    }

    public function capabilities() {
        return [
            'custom_headers' => true,
            'custom_reply_to' => true,
            'html' => true,
            'plain_text' => true,
            'attachments' => true,
            'cid_media' => true,
            'provider_message_id' => false,
            'delivery_events' => false,
        ];
    }

    public function send( IARF_Outbound_Email $email ) {
        if ( ! function_exists( 'wp_mail' ) ) {
            return IARF_Email_Transport_Result::failed( 'wp_mail_unavailable', 'WordPress mail function is unavailable.' );
        }

        $content_type = trim( (string) $email->header( 'Content-Type' ) );
        $use_plain_text = 0 === stripos( $content_type, 'text/plain' );
        $message_body = $use_plain_text ? $email->plain_text() : $email->html();
        $media_started = false;
        $failure = null;
        $failure_hook = null;
        $altbody_hook = null;
        $message_id_hook = null;
        $phpmailer_instance = null;
        $final_header_hook = null;
        $final_headers = null;
        $capture_final_headers = self::is_admin_test( $email );

        try {
            if ( ! $use_plain_text && class_exists( 'IARF_Email_Media_Service' ) && method_exists( 'IARF_Email_Media_Service', 'begin_transport' ) ) {
                $media_started = (bool) IARF_Email_Media_Service::begin_transport();
                if ( $media_started && method_exists( 'IARF_Email_Media_Service', 'prepare_for_transport' ) ) {
                    $message_body = IARF_Email_Media_Service::prepare_for_transport( $email );
                }
            }

            if ( function_exists( 'add_action' ) ) {
                $failure_hook = static function( $error ) use ( &$failure ) {
                    $failure = $error;
                };
                add_action( 'wp_mail_failed', $failure_hook, 10, 1 );

                $plain_text = $email->plain_text();
                if ( '' !== trim( $plain_text ) ) {
                    $altbody_hook = static function( $phpmailer ) use ( $plain_text ) {
                        if ( is_object( $phpmailer ) ) $phpmailer->AltBody = $plain_text;
                    };
                    add_action( 'phpmailer_init', $altbody_hook, 25, 1 );
                }

                $message_id = trim( (string) $email->message_id() );
                if ( '' !== $message_id && preg_match( '/\A<[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+>\z/', $message_id ) ) {
                    $message_id_hook = static function( $phpmailer ) use ( $message_id, &$phpmailer_instance ) {
                        if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'MessageID' ) ) {
                            $phpmailer->MessageID = $message_id;
                            $phpmailer_instance = $phpmailer;
                        }
                    };
                    add_action( 'phpmailer_init', $message_id_hook, 30, 1 );
                }

                // The admin test is deliberately the only send that installs
                // this late probe. Ordinary mail never observes or retains a
                // PHPMailer reference or diagnostic state.
                if ( $capture_final_headers ) {
                    $final_header_hook = static function( $phpmailer ) use ( &$final_headers ) {
                        try {
                            $final_headers = self::capture_final_headers( $phpmailer );
                        } catch ( Throwable $error ) {
                            $final_headers = [ 'captured' => false, 'values' => [] ];
                        }
                    };
                    add_action( 'phpmailer_init', $final_header_hook, self::DIAGNOSTIC_HOOK_PRIORITY, 1 );
                }
            }

            $accepted = wp_mail(
                $email->to(),
                $email->subject(),
                $message_body,
                $email->headers(),
                $email->attachments()
            );

            if ( false === $accepted ) {
                return IARF_Email_Transport_Result::failed(
                    self::error_code( $failure ),
                    'WordPress mail transport rejected the message.',
                    self::diagnostic_metadata( $email, $final_headers )
                );
            }

            return IARF_Email_Transport_Result::accepted( self::diagnostic_metadata( $email, $final_headers ) );
        } catch ( Throwable $error ) {
            return IARF_Email_Transport_Result::failed( 'transport_exception', 'WordPress mail transport raised an exception.' );
        } finally {
            if ( function_exists( 'remove_action' ) ) {
                if ( $failure_hook ) remove_action( 'wp_mail_failed', $failure_hook, 10 );
                if ( $altbody_hook ) remove_action( 'phpmailer_init', $altbody_hook, 25 );
                if ( $message_id_hook ) remove_action( 'phpmailer_init', $message_id_hook, 30 );
                if ( $final_header_hook ) remove_action( 'phpmailer_init', $final_header_hook, self::DIAGNOSTIC_HOOK_PRIORITY );
            }
            if ( is_object( $phpmailer_instance ) && property_exists( $phpmailer_instance, 'MessageID' ) ) {
                $phpmailer_instance->MessageID = '';
            }
            if ( $media_started && class_exists( 'IARF_Email_Media_Service' ) && method_exists( 'IARF_Email_Media_Service', 'end_transport' ) ) {
                IARF_Email_Media_Service::end_transport();
            }
        }
    }

    private static function error_code( $error ) {
        if ( is_object( $error ) && method_exists( $error, 'get_error_code' ) ) {
            $code = sanitize_key( (string) $error->get_error_code() );
            if ( '' !== $code ) return substr( $code, 0, 64 );
        }
        return 'wp_mail_failed';
    }

    private static function is_admin_test( IARF_Outbound_Email $email ) {
        $metadata = $email->metadata();
        return isset( $metadata['admin_test'] ) && true === $metadata['admin_test'];
    }

    private static function diagnostic_metadata( IARF_Outbound_Email $email, $captured ) {
        if ( ! self::is_admin_test( $email ) ) return [];
        return [ 'header_conformance' => self::compare_final_headers( $email, $captured ) ];
    }

    /**
     * Read only the final visible identity/subscription headers from
     * PHPMailer. Values are kept private and compared before being redacted.
     */
    private static function capture_final_headers( $phpmailer ) {
        if ( ! is_object( $phpmailer ) ) return [ 'captured' => false, 'values' => [] ];

        $from = [ 'name' => '', 'address' => '' ];
        try {
            $from['name'] = isset( $phpmailer->FromName ) ? (string) $phpmailer->FromName : '';
            $from['address'] = isset( $phpmailer->From ) ? (string) $phpmailer->From : '';
        } catch ( Throwable $error ) {
            $from = [ 'name' => '', 'address' => '' ];
        }

        $reply_to = [];
        try {
            $reply_to_addresses = null;
            if ( is_callable( [ $phpmailer, 'getReplyToAddresses' ] ) ) {
                // PHPMailer keeps ReplyTo protected; use its public accessor
                // whenever the runtime provides one.
                $reply_to_addresses = $phpmailer->getReplyToAddresses();
            } elseif ( isset( $phpmailer->ReplyTo ) && is_array( $phpmailer->ReplyTo ) ) {
                // Keep compatibility with older PHPMailer versions and test
                // doubles that expose the historical public property.
                $reply_to_addresses = $phpmailer->ReplyTo;
            }
            $reply_to = self::normalize_reply_to_addresses( $reply_to_addresses );
        } catch ( Throwable $error ) {
            $reply_to = [];
        }

        $custom = self::custom_headers( $phpmailer );
        return [
            'captured' => true,
            'values' => [
                'from' => $from,
                'reply_to' => $reply_to,
                'list_id' => self::custom_header_values( $custom, 'list-id' ),
                'list_unsubscribe' => self::custom_header_values( $custom, 'list-unsubscribe' ),
                'list_unsubscribe_post' => self::custom_header_values( $custom, 'list-unsubscribe-post' ),
            ],
        ];
    }

    private static function custom_headers( $phpmailer ) {
        $headers = [];
        try {
            if ( method_exists( $phpmailer, 'getCustomHeaders' ) ) {
                $headers = $phpmailer->getCustomHeaders();
            } elseif ( isset( $phpmailer->CustomHeader ) ) {
                $headers = $phpmailer->CustomHeader;
            }
        } catch ( Throwable $error ) {
            return [];
        }
        return is_array( $headers ) ? $headers : [];
    }

    private static function normalize_reply_to_addresses( $addresses ) {
        $normalized = [];
        if ( ! is_array( $addresses ) ) return $normalized;
        foreach ( $addresses as $address => $name ) {
            if ( is_array( $name ) ) {
                $normalized[] = [
                    'name' => (string) ( $name['name'] ?? $name[1] ?? '' ),
                    'address' => (string) ( $name['address'] ?? $name[0] ?? $address ),
                ];
            } elseif ( is_int( $address ) ) {
                // Accept list-shaped accessors that return bare addresses.
                $normalized[] = [ 'name' => '', 'address' => (string) $name ];
            } else {
                $normalized[] = [ 'name' => (string) $name, 'address' => (string) $address ];
            }
        }
        return $normalized;
    }

    private static function custom_header_values( $headers, $wanted ) {
        $values = [];
        foreach ( $headers as $header ) {
            if ( ! is_array( $header ) ) continue;
            $name = strtolower( trim( (string) ( $header['name'] ?? $header[0] ?? '' ) ) );
            if ( $name !== strtolower( $wanted ) ) continue;
            $value = $header['value'] ?? $header[1] ?? '';
            if ( is_scalar( $value ) ) $values[] = (string) $value;
        }
        return $values;
    }

    private static function compare_final_headers( IARF_Outbound_Email $email, $captured ) {
        $expected = self::expected_headers( $email );
        $actual = is_array( $captured ) && ! empty( $captured['captured'] ) && is_array( $captured['values'] ?? null )
            ? $captured['values']
            : [];
        $mismatches = [];
        foreach ( [ 'from', 'reply_to', 'list_id', 'list_unsubscribe', 'list_unsubscribe_post' ] as $field ) {
            if ( self::comparable_header( $field, $expected[ $field ] ?? null ) !== self::comparable_header( $field, $actual[ $field ] ?? null ) ) {
                $mismatches[] = $field;
            }
        }

        $captured_ok = is_array( $captured ) && ! empty( $captured['captured'] );
        $status = ! $captured_ok ? 'unavailable' : ( empty( $mismatches ) ? 'pass' : 'mismatch' );
        $diagnostic = [
            'status' => $status,
            'checked' => true,
            'redacted' => true,
            'mismatches' => $mismatches,
            'expected' => self::redact_headers( $expected ),
            'actual' => self::redact_headers( $actual ),
        ];
        if ( ! $captured_ok ) $diagnostic['reason'] = 'phpmailer_not_observed';
        return $diagnostic;
    }

    private static function expected_headers( IARF_Outbound_Email $email ) {
        $identity = $email->identity();
        $from_name = $identity instanceof IARF_Email_Identity ? $identity->from_name() : '';
        $from_address = $identity instanceof IARF_Email_Identity ? $identity->from_address() : '';
        $reply_value = $email->reply_to();
        if ( '' === $reply_value && $identity instanceof IARF_Email_Identity ) $reply_value = $identity->fixed_reply_to();
        $reply_to = [];
        if ( '' !== trim( (string) $reply_value ) ) $reply_to[] = self::parse_address( $reply_value, $from_name );
        $list_id = $identity instanceof IARF_Email_Identity ? $identity->list_id() : '';
        return [
            'from' => [ 'name' => $from_name, 'address' => $from_address ],
            'reply_to' => $reply_to,
            'list_id' => '' === $list_id ? [] : [ '<' . $list_id . '>' ],
            'list_unsubscribe' => self::email_header_values( $email, 'List-Unsubscribe' ),
            'list_unsubscribe_post' => self::email_header_values( $email, 'List-Unsubscribe-Post' ),
        ];
    }

    private static function email_header_values( IARF_Outbound_Email $email, $wanted ) {
        $value = $email->header( $wanted );
        return '' === $value ? [] : [ $value ];
    }

    private static function parse_address( $value, $fallback_name = '' ) {
        $value = trim( (string) $value );
        if ( preg_match( '/\A([^<>]*)<\s*([^<>\s]+)\s*>\z/', $value, $matches ) ) {
            return [ 'name' => trim( trim( $matches[1] ), '"' ), 'address' => trim( $matches[2] ) ];
        }
        return [ 'name' => (string) $fallback_name, 'address' => $value ];
    }

    private static function comparable_header( $field, $value ) {
        if ( 'from' === $field ) return self::comparable_address( is_array( $value ) ? $value : [] );
        if ( 'reply_to' === $field ) {
            $values = is_array( $value ) ? $value : [];
            $out = [];
            foreach ( $values as $item ) $out[] = self::comparable_address( is_array( $item ) ? $item : [] );
            return $out;
        }
        $values = is_array( $value ) ? $value : [];
        $out = [];
        foreach ( $values as $item ) {
            $item = trim( (string) $item );
            if ( 'list_id' === $field ) $item = IARF_Email_Identity::canonical_list_id( $item );
            elseif ( 'list_unsubscribe_post' === $field ) $item = strtolower( preg_replace( '/\s+/', '', $item ) );
            else $item = self::normalize_uri_header( $item );
            $out[] = $item;
        }
        return $out;
    }

    private static function comparable_address( $value ) {
        return [
            'name' => preg_replace( '/\s+/', ' ', trim( (string) ( $value['name'] ?? '' ) ) ),
            'address' => strtolower( trim( (string) ( $value['address'] ?? '' ) ) ),
        ];
    }

    private static function normalize_uri_header( $value ) {
        $value = trim( (string) $value );
        if ( preg_match( '/\A<([^<>]+)>\z/', $value, $matches ) ) return '<' . trim( $matches[1] ) . '>';
        return $value;
    }

    private static function redact_headers( $headers ) {
        $headers = is_array( $headers ) ? $headers : [];
        return [
            'from' => self::redact_addresses( [ $headers['from'] ?? [] ] ),
            'reply_to' => self::redact_addresses( $headers['reply_to'] ?? [] ),
            'list_id' => self::redact_list_ids( $headers['list_id'] ?? [] ),
            'list_unsubscribe' => self::redact_unsubscribe( $headers['list_unsubscribe'] ?? [] ),
            'list_unsubscribe_post' => self::redact_unsubscribe_post( $headers['list_unsubscribe_post'] ?? [] ),
        ];
    }

    private static function redact_addresses( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            $value = is_array( $value ) ? $value : [];
            $address = trim( (string) ( $value['address'] ?? '' ) );
            $out[] = [
                'present' => '' !== $address,
                'name_present' => '' !== trim( (string) ( $value['name'] ?? '' ) ),
                'domain' => self::address_domain( $address ),
            ];
        }
        return $out;
    }

    private static function redact_list_ids( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            $value = IARF_Email_Identity::canonical_list_id( $value );
            $out[] = [ 'present' => '' !== $value, 'domain' => self::safe_domain( $value ) ];
        }
        return $out;
    }

    private static function redact_unsubscribe( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            $value = trim( (string) $value );
            if ( preg_match( '/\A<([^<>]+)>\z/', $value, $matches ) ) $value = $matches[1];
            $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $value ) : parse_url( $value );
            $query_keys = [];
            if ( is_array( $parts ) && isset( $parts['query'] ) ) {
                parse_str( (string) $parts['query'], $query );
                $query_keys = array_values( array_map( 'strtolower', array_keys( is_array( $query ) ? $query : [] ) ) );
            }
            $out[] = [
                'present' => '' !== $value,
                'scheme' => self::safe_component( is_array( $parts ) ? ( $parts['scheme'] ?? '' ) : '' ),
                'host' => self::safe_domain( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ),
                'path_present' => '' !== (string) ( is_array( $parts ) ? ( $parts['path'] ?? '' ) : '' ),
                'query_keys' => $query_keys,
            ];
        }
        return $out;
    }

    private static function redact_unsubscribe_post( $values ) {
        $out = [];
        foreach ( (array) $values as $value ) {
            $value = strtolower( preg_replace( '/\s+/', '', (string) $value ) );
            $out[] = [ 'present' => '' !== $value, 'one_click' => 'list-unsubscribe=one-click' === $value ];
        }
        return $out;
    }

    private static function address_domain( $address ) {
        $at = strrpos( (string) $address, '@' );
        return false === $at ? '' : self::safe_domain( substr( (string) $address, $at + 1 ) );
    }

    private static function safe_domain( $domain ) {
        $domain = strtolower( trim( (string) $domain ) );
        return preg_match( '/\A[a-z0-9.-]{1,253}\z/', $domain ) ? $domain : '';
    }

    private static function safe_component( $value ) {
        return preg_match( '/\A[a-z0-9+.-]{1,16}\z/i', (string) $value ) ? strtolower( (string) $value ) : '';
    }

}
