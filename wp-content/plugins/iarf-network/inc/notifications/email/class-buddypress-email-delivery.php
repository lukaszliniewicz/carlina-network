<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Route BuddyPress mail through the Network email policy and transport. */
class IARF_BuddyPress_Email_Delivery implements BP_Email_Delivery {
    private static $registered = false;

    public static function register() {
        if ( self::$registered || ! function_exists( 'add_filter' ) ) return;

        add_filter( 'bp_email_use_wp_mail', '__return_false', 100, 1 );
        add_filter( 'bp_send_email_delivery_class', [ __CLASS__, 'delivery_class' ], 100, 1 );
        add_filter( 'bp_email_validate', [ __CLASS__, 'validation' ], 100, 2 );
        self::$registered = true;
    }

    public static function delivery_class( $class ) {
        unset( $class );
        return __CLASS__;
    }

    public static function validation( $result, $email ) {
        if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) return $result;
        if ( ! $email instanceof BP_Email ) return $result;

        $suppressed_types = [
            'activity-at-message',
            'activity-comment',
            'activity-comment-author',
            'groups-activity-new-update',
            'groups-at-message',
            'messages-unread',
        ];
        $type = $email->get( 'type' );
        if ( is_string( $type ) && in_array( $type, $suppressed_types, true ) ) {
            return new WP_Error( 'iarf_native_email_replaced', 'This BuddyPress email is handled by Network notifications.' );
        }

        return $result;
    }

    public static function stream_for_type( $type ) {
        $type = is_scalar( $type ) ? (string) $type : '';

        if ( 'settings-verify-email-change' === $type ) return 'security';
        if (
            0 === strpos( $type, 'core-user-' )
            || 0 === strpos( $type, 'members-membership-request' )
            || 0 === strpos( $type, 'bp-members-invitation' )
        ) {
            return 'account';
        }
        if ( 'messages-unread' === $type ) return 'conversation';

        return 'activity';
    }

    public function bp_email( BP_Email $email ) {
        try {
            $type = $email->get( 'type' );
            if ( ! is_string( $type ) ) return self::error( 'iarf_buddypress_email_invalid' );

            $recipients = self::recipients( $email );
            if ( is_wp_error( $recipients ) ) return $recipients;
            if ( empty( $recipients ) ) return self::error( 'iarf_buddypress_email_recipients_missing' );

            $content_type = $email->get_content_type();
            if ( ! in_array( $content_type, [ 'html', 'plaintext' ], true ) ) {
                return self::error( 'iarf_buddypress_email_content_invalid' );
            }
            $is_plaintext = 'plaintext' === $content_type;

            $subject = $email->get_subject( 'replace-tokens' );
            $plain_text = $email->get_content_plaintext( 'replace-tokens' );
            $html = $is_plaintext ? $plain_text : $email->get( 'template', 'add-content' );
            if ( ! self::valid_content( $subject, $plain_text, $html ) ) {
                return self::error( 'iarf_buddypress_email_content_invalid' );
            }

            $reply_to = self::reply_to( $email );
            if ( is_wp_error( $reply_to ) ) return $reply_to;

            $headers = self::custom_headers( $email->get_headers() );
            if ( is_wp_error( $headers ) ) return $headers;
            $headers[] = 'Content-Type: ' . ( $is_plaintext ? 'text/plain' : 'text/html' ) . '; charset=UTF-8';

            $metadata_type = function_exists( 'sanitize_key' ) ? sanitize_key( $type ) : strtolower( preg_replace( '/[^a-z0-9_-]/i', '', $type ) );
            $metadata = [ 'buddypress_email_type' => substr( (string) $metadata_type, 0, 96 ) ];
            $envelopes = [];
            foreach ( $recipients as $recipient ) {
                $envelope = new IARF_Outbound_Email( [
                    'stream' => self::stream_for_type( $type ),
                    'to' => $recipient['address'],
                    'subject' => (string) $subject,
                    'html' => (string) $html,
                    'plain_text' => $plain_text,
                    'headers' => $headers,
                    'reply_to' => $reply_to,
                    'recipient_user_id' => $recipient['user_id'],
                    'metadata' => $metadata,
                ] );
                if ( ! $envelope->is_valid() || ! $envelope->has_valid_recipients() ) {
                    return self::error( 'iarf_buddypress_email_invalid' );
                }
                $envelopes[] = $envelope;
            }

            $failed = false;
            foreach ( $envelopes as $envelope ) {
                try {
                    $result = IARF_Email_Delivery_Service::deliver_static( $envelope );
                } catch ( Throwable $error ) {
                    $failed = true;
                    continue;
                }
                if ( ! $result instanceof IARF_Email_Transport_Result || ! $result->is_success() ) {
                    $failed = true;
                }
            }

            return $failed ? self::error( 'iarf_buddypress_email_delivery_failed' ) : true;
        } catch ( Throwable $error ) {
            return self::error( 'iarf_buddypress_email_delivery_failed' );
        }
    }

    private static function recipients( BP_Email $email ) {
        $recipients = [];
        $seen = [];
        foreach ( [ 'get_to', 'get_cc', 'get_bcc' ] as $getter ) {
            $list = $email->$getter();
            if ( null === $list || [] === $list ) continue;
            $normalized = self::normalize_recipient_list( $list, $seen );
            if ( is_wp_error( $normalized ) ) return $normalized;
            $recipients = array_merge( $recipients, $normalized );
        }

        return $recipients;
    }

    private static function normalize_recipient_list( $list, &$seen ) {
        if ( ! is_array( $list ) ) return self::error( 'iarf_buddypress_email_recipients_invalid' );

        $normalized = [];
        foreach ( $list as $recipient ) {
            if ( ! $recipient instanceof BP_Email_Recipient ) {
                return self::error( 'iarf_buddypress_email_recipients_invalid' );
            }
            $address = self::normalize_address( $recipient->get_address(), 'iarf_buddypress_email_recipients_invalid' );
            if ( is_wp_error( $address ) ) return $address;

            $key = strtolower( $address );
            if ( isset( $seen[ $key ] ) ) continue;
            $seen[ $key ] = true;
            $user = $recipient->get_user();
            $normalized[] = [
                'address' => $address,
                // An address without a user object may still be a member's account, which the suspension gate needs.
                'user_id' => $user instanceof WP_User ? (int) $user->ID : (int) email_exists( $address ),
            ];
        }

        return $normalized;
    }

    private static function reply_to( BP_Email $email ) {
        return self::normalize_reply_to( $email->get_reply_to() );
    }

    private static function normalize_reply_to( $recipient ) {
        if ( null === $recipient ) return '';
        if ( ! $recipient instanceof BP_Email_Sender && ! $recipient instanceof BP_Email_Recipient ) {
            return self::error( 'iarf_buddypress_email_reply_to_invalid' );
        }

        $address = self::normalize_address( $recipient->get_address(), 'iarf_buddypress_email_reply_to_invalid' );
        if ( is_wp_error( $address ) ) return $address;
        return self::format_reply_to( $address, $recipient->get_name() );
    }

    private static function normalize_address( $address, $error_code ) {
        if ( ! is_string( $address ) || preg_match( '/[\r\n]/', $address ) || '' === trim( $address ) ) {
            return self::error( $error_code );
        }
        $address = trim( $address );
        if ( ! function_exists( 'is_email' ) || false === is_email( $address ) ) return self::error( $error_code );
        return $address;
    }

    private static function format_reply_to( $address, $name ) {
        if ( ! is_string( $name ) ) return self::error( 'iarf_buddypress_email_reply_to_invalid' );
        $name = trim( $name );
        if ( preg_match( '/[\r\n<>]/', $name ) || strlen( $name ) > 160 ) {
            return self::error( 'iarf_buddypress_email_reply_to_invalid' );
        }
        $name = IARF_Email_Identity::reply_display_name( $name );
        return '' === $name ? $address : $name . ' <' . $address . '>';
    }

    private static function valid_content( $subject, $plain_text, $html ) {
        return is_scalar( $subject ) && is_string( $plain_text ) && is_string( $html );
    }

    private static function custom_headers( $headers ) {
        if ( ! is_array( $headers ) ) return self::error( 'iarf_buddypress_email_headers_invalid' );

        $protected = [
            'from', 'sender', 'return-path', 'to', 'cc', 'bcc',
            'resent-to', 'resent-cc', 'resent-bcc', 'reply-to',
            'content-type', 'mime-version', 'content-transfer-encoding',
            'content-id', 'content-description', 'content-disposition',
        ];
        $lines = [];
        foreach ( $headers as $name => $value ) {
            if ( ! is_scalar( $value ) ) return self::error( 'iarf_buddypress_email_headers_invalid' );
            $name = (string) $name;
            if ( in_array( strtolower( trim( $name ) ), $protected, true ) ) continue;
            $lines[] = $name . ': ' . (string) $value;
        }

        return $lines;
    }

    private static function error( $code ) {
        return new WP_Error( $code, 'The BuddyPress email could not be processed by Network.' );
    }
}
