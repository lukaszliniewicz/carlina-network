<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Application outbound email boundary.
 */
class IARF_Email_Delivery_Service {
    private static $instance;
    private $transport;

    public function __construct( ?IARF_Email_Transport $transport = null ) {
        if ( $transport ) {
            $this->transport = $transport;
        } elseif ( class_exists( 'IARF_Wp_Mail_Transport' ) ) {
            $this->transport = new IARF_Wp_Mail_Transport();
        }
    }

    public static function instance() {
        if ( ! self::$instance ) self::$instance = new self();
        return self::$instance;
    }

    public static function dispatch( $email ) {
        return self::instance()->send( $email );
    }

    public static function deliver_static( $email ) {
        return self::instance()->deliver( $email );
    }

    public function send( $email ) {
        $result = $this->deliver( $email );
        return $result instanceof IARF_Email_Transport_Result && $result->is_success();
    }

    public function deliver( $email ) {
        if ( ! $email instanceof IARF_Outbound_Email ) {
            $email = new IARF_Outbound_Email( is_array( $email ) ? $email : [] );
        }
        self::record_attempt( $email, $this->transport );
        if ( ! $this->transport || ! method_exists( $this->transport, 'send' ) ) {
            return self::finish_result( $email, IARF_Email_Transport_Result::failed( 'transport_unavailable', 'No email transport is configured.' ), $this->transport );
        }

        try {
            $normalized = $this->normalize( $email );
        } catch ( Throwable $error ) {
            return self::finish_result( $email, IARF_Email_Transport_Result::failed( 'normalization_exception', 'Email normalization failed.', [ 'retryable' => false ] ), $this->transport );
        }
        if ( ! $normalized instanceof IARF_Outbound_Email ) return self::finish_result( $email, $normalized, $this->transport );

        // A suspended member gets no mail from the Network, except the notice about the suspension itself.
        if ( ! IARF_Account_Suspension::may_receive_mail( $normalized->recipient_user_id(), $normalized->metadata() ) ) {
            return self::finish_result(
                $normalized,
                IARF_Email_Transport_Result::skipped( 'account_suspended', [
                    'suppression_reason' => 'account_suspended',
                    'scope' => 'account',
                ] ),
                $this->transport
            );
        }

        try {
            if ( self::stream_is_disabled( $normalized->stream() ) ) {
                return self::finish_result(
                    $normalized,
                    IARF_Email_Transport_Result::skipped( 'stream_disabled', [
                        'suppression_reason' => 'stream_disabled',
                        'scope' => 'stream:' . sanitize_key( (string) $normalized->stream() ),
                    ] ),
                    $this->transport
                );
            }
        } catch ( Throwable $error ) {
            return self::finish_result(
                $normalized,
                IARF_Email_Transport_Result::failed( 'email_configuration_unavailable', 'Email stream configuration could not be resolved.', [ 'retryable' => true ] ),
                $this->transport
            );
        }

        if ( class_exists( 'IARF_Email_Subscription_Service' ) ) {
            try {
                $prepared = IARF_Email_Subscription_Service::prepare_static( $normalized );
            } catch ( Throwable $error ) {
                return self::finish_result( $normalized, IARF_Email_Transport_Result::failed( 'email_policy_exception', 'Email policy preflight failed.', [ 'retryable' => true ] ), $this->transport );
            }
            $status = (string) ( $prepared['status'] ?? 'fail' );
            if ( 'skip' === $status ) {
                $result = IARF_Email_Transport_Result::skipped(
                    (string) ( $prepared['reason'] ?? 'suppressed' ),
                    [
                        'suppression_reason' => (string) ( $prepared['suppression_reason'] ?? 'suppressed' ),
                        'scope' => (string) ( $prepared['scope'] ?? '' ),
                    ]
                );
                return self::finish_result( $normalized, $result, $this->transport );
            }
            if ( 'send' !== $status || !( ( $prepared['email'] ?? null ) instanceof IARF_Outbound_Email ) ) {
                $result = IARF_Email_Transport_Result::failed(
                    (string) ( $prepared['reason'] ?? 'email_policy_rejected' ),
                    'Email policy preflight failed.',
                    [ 'retryable' => ! empty( $prepared['retryable'] ) ]
                );
                return self::finish_result( $normalized, $result, $this->transport );
            }
            $normalized = $prepared['email'];
        }

        try {
            $result = $this->transport->send( $normalized );
            if ( $result instanceof IARF_Email_Transport_Result ) {
                return self::finish_result( $normalized, $result, $this->transport );
            }
            $result = false === $result
                ? IARF_Email_Transport_Result::failed( 'transport_rejected', 'Email transport rejected the message.' )
                : IARF_Email_Transport_Result::accepted();
            return self::finish_result( $normalized, $result, $this->transport );
        } catch ( Throwable $error ) {
            $result = IARF_Email_Transport_Result::failed( 'transport_exception', 'Email transport raised an exception.', [ 'retryable' => true ] );
            return self::finish_result( $normalized, $result, $this->transport );
        }
    }

    public function transport() {
        return $this->transport;
    }

    public function set_transport( IARF_Email_Transport $transport ) {
        $this->transport = $transport;
        return $this;
    }

    public static function reset_for_tests() {
        self::$instance = null;
    }

    private static function record_delivery_context( $result ) {
        if ( ! $result instanceof IARF_Email_Transport_Result ) return;
        if ( isset( $GLOBALS['iarf_notification_delivery_context'] ) && is_array( $GLOBALS['iarf_notification_delivery_context'] ) ) {
            $GLOBALS['iarf_notification_delivery_context']['email_delivery_result'] = $result->to_array();
            if ( $result->is_skipped() ) {
                $metadata = $result->metadata();
                $GLOBALS['iarf_notification_delivery_context']['email_skip_reason'] = sanitize_key( $metadata['suppression_reason'] ?? 'suppressed' );
            }
        }
    }

    private static function record_attempt( IARF_Outbound_Email $email, $transport ) {
        if ( ! class_exists( 'IARF_Email_Event_Recorder' ) ) return;
        $stream = sanitize_key( (string) $email->stream() );
        if ( ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) ) $stream = 'unknown';
        $identity = $email->identity();
        $identity_key = $identity instanceof IARF_Email_Identity ? $identity->key() : '';
        if ( '' === $identity_key && class_exists( 'IARF_Email_Stream_Registry' ) ) {
            $policy = IARF_Email_Stream_Registry::get( $stream );
            $identity_key = is_array( $policy ) ? (string) ( $policy['identity'] ?? '' ) : '';
        }
        if ( '' === $identity_key ) $identity_key = 'unknown';
        IARF_Email_Event_Recorder::attempt_static( [
            'stream' => $stream,
            'identity_key' => $identity_key,
            'transport_key' => self::transport_key( $transport ),
            'source_identity' => 'stream:' . $stream,
        ] );
    }

    private static function finish_result( IARF_Outbound_Email $email, $result, $transport = null ) {
        if ( ! $result instanceof IARF_Email_Transport_Result ) {
            $result = IARF_Email_Transport_Result::failed( 'delivery_result_invalid', 'Email delivery returned an invalid result.' );
        }
        self::record_delivery_context( $result );
        if ( class_exists( 'IARF_Email_Event_Recorder' ) ) {
            $stream = sanitize_key( (string) $email->stream() );
            if ( ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) ) $stream = 'unknown';
            $identity = $email->identity();
            $identity_key = $identity instanceof IARF_Email_Identity ? $identity->key() : '';
            if ( '' === $identity_key && class_exists( 'IARF_Email_Stream_Registry' ) ) {
                $policy = IARF_Email_Stream_Registry::get( $stream );
                $identity_key = is_array( $policy ) ? (string) ( $policy['identity'] ?? '' ) : '';
            }
            if ( '' === $identity_key ) $identity_key = 'unknown';
            $skipped = $result->is_skipped();
            $code = sanitize_key( (string) $result->code() );
            $category = self::failure_category( $code, $skipped );
            IARF_Email_Event_Recorder::record_static( [
                'stream' => $stream,
                'identity_key' => $identity_key,
                'outcome' => $skipped ? 'suppressed' : ( $result->is_success() ? 'submitted' : 'failed' ),
                'failure_code' => $skipped ? 'suppressed' : $code,
                'failure_category' => $category,
                'retryable' => $result->is_retryable(),
                'provider_message_id' => $result->provider_message_id(),
                'source_identity' => 'stream:' . $stream,
                'transport_key' => self::transport_key( $transport ),
            ] );
        }
        return $result;
    }

    private static function transport_key( $transport ) {
        if ( is_object( $transport ) && method_exists( $transport, 'key' ) ) {
            $key = (string) $transport->key();
            if ( '' !== $key ) return $key;
        }
        return is_object( $transport ) ? strtolower( preg_replace( '/[^a-zA-Z0-9_-]/', '_', get_class( $transport ) ) ) : 'unknown';
    }

    private static function stream_is_disabled( $stream ) {
        $stream = sanitize_key( (string) $stream );
        // Mandatory streams remain deliverable even if a stale option or
        // protected override says enabled=false. Settings validation rejects
        // new attempts, but delivery must fail safe for existing storage.
        if ( class_exists( 'IARF_Email_Stream_Registry' ) && IARF_Email_Stream_Registry::is_mandatory( $stream ) ) return false;
        if ( ! class_exists( 'IARF_Email_Settings_Service' ) ) return false;
        $settings = IARF_Email_Settings_Service::effective_settings();
        return is_array( $settings )
            && isset( $settings['streams'][ $stream ] )
            && is_array( $settings['streams'][ $stream ] )
            && array_key_exists( 'enabled', $settings['streams'][ $stream ] )
            && false === $settings['streams'][ $stream ]['enabled'];
    }

    private static function failure_category( $code, $skipped = false ) {
        if ( $skipped || 0 === strpos( $code, 'suppression' ) || 'suppressed' === $code ) return 'suppression';
        if ( 0 === strpos( $code, 'invalid_' ) || 0 === strpos( $code, 'identity_' ) || 'normalization_' === substr( $code, 0, 14 ) || 'delivery_result_invalid' === $code ) return 'normalization';
        if ( 0 === strpos( $code, 'email_policy_' ) ) return 'policy';
        if ( 0 === strpos( $code, 'transport_' ) || 0 === strpos( $code, 'wp_mail_' ) ) return 'transport';
        if ( 0 === strpos( $code, 'unsubscribe_' ) ) return 'configuration';
        return 'unknown';
    }

    private function normalize( IARF_Outbound_Email $email ) {
        if ( ! $email->is_valid() ) {
            return IARF_Email_Transport_Result::failed( 'invalid_headers', 'Email headers contain invalid line breaks.' );
        }
        if ( ! $email->has_valid_recipients() ) {
            return IARF_Email_Transport_Result::failed( 'invalid_recipient', 'Email recipient is invalid.' );
        }
        $identity = $email->identity();
        if ( ! $identity instanceof IARF_Email_Identity ) {
            $identity = IARF_Email_Identity_Resolver::resolve( $email->stream(), $email->metadata() );
        }
        if ( ! $identity instanceof IARF_Email_Identity ) {
            return IARF_Email_Transport_Result::failed( 'identity_invalid', 'No valid email identity is configured.' );
        }

        $header_policy = self::caller_headers( $email->headers() );
        if ( $header_policy instanceof IARF_Email_Transport_Result ) return $header_policy;
        $headers = $header_policy;
        if ( ! $email->has_header( 'Content-Type' ) ) {
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
        }
        $headers[] = self::format_address_header( 'From', $identity->from_name(), $identity->from_address() );

        // A capability Reply-To carried by the typed envelope is
        // authoritative. Generic caller headers cannot override identity or
        // recipient policy.
        $reply_to = $email->reply_to();
        if ( '' === $reply_to ) $reply_to = $identity->fixed_reply_to();
        if ( '' !== $reply_to ) {
            if ( ! self::valid_reply_to( $reply_to ) ) {
                return IARF_Email_Transport_Result::failed( 'invalid_reply_to', 'Reply-To address is invalid.' );
            }
            $headers[] = self::format_reply_header( $identity->from_name(), $reply_to );
        }
        if ( '' !== $identity->list_id() ) {
            $headers[] = 'List-ID: <' . $identity->list_id() . '>';
        }
        $message_id = $email->message_id();
        if ( '' === $message_id && function_exists( 'iarf_notification_current_message_id_header' ) ) {
            $message_id = iarf_notification_current_message_id_header();
        }
        if ( '' !== $message_id && self::valid_message_id_header( $message_id ) ) {
            // PHPMailer writes Message-ID itself; pass the value through the
            // envelope so the transport sets its single MessageID property.
            $trimmed_message_id = trim( $message_id );
            $email = $email->with_message_id( substr( $trimmed_message_id, strpos( $trimmed_message_id, '<' ) ) );
        }

        return $email->with_identity( $identity )->with_headers( $headers );
    }

    /**
     * Keep presentation headers, but reserve identity, subscription, and
     * recipient-bearing headers for the application kernel. Additional
     * recipients in Cc/Bcc would otherwise bypass suppression checks.
     */
    private static function caller_headers( $headers ) {
        $safe = [];
        $reserved = [
            'from', 'sender', 'return-path', 'reply-to', 'list-id',
            'list-unsubscribe', 'list-unsubscribe-post', 'message-id',
            'dkim-signature', 'authentication-results',
        ];
        $recipient_headers = [ 'to', 'cc', 'bcc', 'resent-to', 'resent-cc', 'resent-bcc' ];
        foreach ( (array) $headers as $header ) {
            $separator = strpos( (string) $header, ':' );
            if ( false === $separator ) return IARF_Email_Transport_Result::failed( 'invalid_headers', 'Email header is invalid.' );
            $name = strtolower( trim( substr( (string) $header, 0, $separator ) ) );
            if ( ! preg_match( '/\A[a-z0-9-]+\z/', $name ) ) {
                return IARF_Email_Transport_Result::failed( 'invalid_headers', 'Email header is invalid.' );
            }
            if ( in_array( $name, $recipient_headers, true ) ) {
                return IARF_Email_Transport_Result::failed( 'recipient_header_unsupported', 'Additional recipient headers are not supported.' );
            }
            if ( in_array( $name, $reserved, true ) ) continue;
            $safe[] = $header;
        }
        return $safe;
    }

    private static function valid_reply_to( $value ) {
        $value = trim( (string) $value );
        if ( '' === $value || strlen( $value ) > 420 || IARF_Email_Identity::has_line_break( $value ) ) return false;
        if ( IARF_Email_Identity::is_valid_address( $value ) ) return true;
        if ( ! preg_match( '/\A([^<>]{1,160})<\s*([^<>\s]+)\s*>\z/', $value, $matches ) ) return false;
        return IARF_Email_Identity::is_valid_address( trim( $matches[2] ) );
    }

    private static function valid_message_id_header( $value ) {
        $value = trim( (string) $value );
        return strlen( $value ) <= 320
            && 1 === preg_match( '/\AMessage-ID:\s*<[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+>\z/i', $value );
    }

    private static function format_address_header( $header, $name, $address ) {
        $name = trim( preg_replace( '/[\r\n<>]+/', ' ', (string) $name ) );
        $address = trim( preg_replace( '/[\r\n<>]+/', '', (string) $address ) );
        // WordPress extracts the display name from this parser-facing header
        // and passes it to PHPMailer. Do not pre-quote it: WordPress treats
        // those quote characters as literal name content (for example,
        // `"Example"` becomes a displayed name containing the quotes).
        return $header . ': ' . ( '' !== $name ? $name . ' ' : '' ) . '<' . $address . '>';
    }

    private static function format_reply_header( $name, $reply_to ) {
        if ( preg_match( '/\A([^<>]+)<\s*([^<>\s]+)\s*>\z/', trim( (string) $reply_to ), $matches ) ) {
            return self::format_address_header( 'Reply-To', IARF_Email_Identity::reply_display_name( $matches[1] ), trim( $matches[2] ) );
        }
        return self::format_address_header( 'Reply-To', IARF_Email_Identity::reply_display_name( $name ), $reply_to );
    }
}
