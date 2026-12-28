<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Immutable-ish normalized application mail envelope.
 */
class IARF_Outbound_Email {
    private $stream;
    private $to;
    private $subject;
    private $html;
    private $plain_text;
    private $headers;
    private $identity;
    private $recipient_user_id;
    private $reply_to;
    private $message_id;
    private $media;
    private $attachments;
    private $metadata;
    private $valid = true;

    public function __construct( $args = [] ) {
        $args = is_array( $args ) ? $args : [];
        $this->stream = self::normalize_key( $args['stream'] ?? IARF_Email_Stream_Registry::default_stream() );
        $this->to = $args['to'] ?? '';
        $invalid_header_value = false;
        $this->subject = self::safe_header_value( $args['subject'] ?? '', $invalid_header_value );
        $this->html = (string) ( $args['html'] ?? '' );
        $this->plain_text = isset( $args['plain_text'] ) && '' !== trim( (string) $args['plain_text'] )
            ? self::plain_text_from_value( $args['plain_text'] )
            : self::plain_text_from_html( $this->html );
        $invalid_headers = false;
        $this->headers = self::normalize_headers( $args['headers'] ?? [], $invalid_headers );
        $this->valid = ! $invalid_headers && ! $invalid_header_value;
        $this->identity = $args['identity'] ?? null;
        $this->recipient_user_id = (int) ( $args['recipient_user_id'] ?? 0 );
        $invalid_reply = false;
        $invalid_message = false;
        $this->reply_to = isset( $args['reply_to'] ) ? self::safe_header_value( $args['reply_to'], $invalid_reply ) : '';
        $this->message_id = isset( $args['message_id'] ) ? self::safe_header_value( $args['message_id'], $invalid_message ) : '';
        $this->valid = $this->valid && ! $invalid_reply && ! $invalid_message;
        $this->media = is_array( $args['media'] ?? null ) ? $args['media'] : [];
        $this->attachments = $args['attachments'] ?? [];
        $this->metadata = is_array( $args['metadata'] ?? null ) ? $args['metadata'] : [];
    }

    public function stream() { return $this->stream; }
    public function to() { return $this->to; }
    public function subject() { return $this->subject; }
    public function html() { return $this->html; }
    public function plain_text() { return $this->plain_text; }
    public function headers() { return $this->headers; }
    public function identity() { return $this->identity; }
    public function recipient_user_id() { return $this->recipient_user_id; }
    public function reply_to() { return $this->reply_to; }
    public function message_id() { return $this->message_id; }
    public function media() { return $this->media; }
    public function attachments() { return $this->attachments; }
    public function metadata() { return $this->metadata; }
    public function is_valid() { return $this->valid; }

    public function has_valid_recipients() {
        return self::is_valid_recipient_list( $this->to );
    }

    public function with_html( $html ) {
        $copy = clone $this;
        $copy->html = (string) $html;
        if ( '' === trim( $copy->plain_text ) ) $copy->plain_text = self::plain_text_from_html( $copy->html );
        return $copy;
    }

    public function with_plain_text( $plain_text ) {
        $copy = clone $this;
        $copy->plain_text = self::plain_text_from_value( $plain_text );
        return $copy;
    }

    public function with_identity( $identity ) {
        $copy = clone $this;
        $copy->identity = $identity;
        return $copy;
    }

    public function with_headers( $headers ) {
        $copy = clone $this;
        $copy->headers = self::normalize_headers( $headers );
        return $copy;
    }

    public function with_message_id( $message_id ) {
        $copy = clone $this;
        $invalid = false;
        $copy->message_id = self::safe_header_value( $message_id, $invalid );
        if ( $invalid ) $copy->message_id = '';
        $copy->valid = $copy->valid && ! $invalid;
        return $copy;
    }

    public function has_header( $name ) {
        return '' !== $this->header( $name );
    }

    public function header( $name ) {
        $needle = strtolower( trim( (string) $name ) ) . ':';
        foreach ( $this->headers as $header ) {
            if ( 0 === strcasecmp( substr( (string) $header, 0, strlen( $needle ) ), $needle ) ) {
                return trim( substr( (string) $header, strlen( $needle ) ) );
            }
        }
        return '';
    }

    public static function normalize_headers( $headers, &$invalid = null ) {
        $invalid = false;
        if ( is_string( $headers ) ) {
            $headers = preg_split( '/\r?\n/', $headers, -1, PREG_SPLIT_NO_EMPTY );
        }
        if ( ! is_array( $headers ) ) return [];
        $normalized = [];
        foreach ( $headers as $header ) {
            if ( is_array( $header ) || IARF_Email_Identity::has_line_break( $header ) ) {
                $invalid = true;
                continue;
            }
            $header = trim( (string) $header );
            if ( '' === $header || false === strpos( $header, ':' ) ) continue;
            $normalized[] = $header;
        }
        return $normalized;
    }

    public static function plain_text_from_html( $html ) {
        $html = (string) $html;
        if ( function_exists( 'strip_shortcodes' ) ) $html = strip_shortcodes( $html );
        $html = preg_replace( '/<\s*br\s*\/?>/i', "\n", $html );
        $html = preg_replace( '/<\/(?:p|div|li|h[1-6]|tr)>/i', "\n", $html );
        $html = preg_replace_callback( '/<a\b([^>]*)>(.*?)<\/a\s*>/is', static fn( array $link ): string => self::link_as_text( $link ), $html );
        if ( function_exists( 'wp_strip_all_tags' ) ) {
            $text = wp_strip_all_tags( $html );
        } else {
            $text = strip_tags( $html );
        }
        $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( "/[ \t]+/", ' ', $text );
        $text = preg_replace( "/\n[ \t]+/", "\n", $text );
        $text = preg_replace( "/\n{3,}/", "\n\n", $text );
        return trim( $text );
    }

    public static function is_valid_recipient_list( $recipients ) {
        if ( is_string( $recipients ) ) {
            if ( IARF_Email_Identity::has_line_break( $recipients ) ) return false;
            $recipients = preg_split( '/,(?=(?:[^\"]*\"[^\"]*\")*[^\"]*$)/', $recipients );
        }
        if ( ! is_array( $recipients ) || empty( $recipients ) ) return false;

        $found = false;
        foreach ( $recipients as $recipient ) {
            if ( ! is_string( $recipient ) || IARF_Email_Identity::has_line_break( $recipient ) ) return false;
            $recipient = trim( $recipient );
            if ( '' === $recipient ) return false;

            if ( preg_match( '/<([^<>]+)>\s*$/', $recipient, $matches ) ) {
                $recipient = trim( $matches[1] );
            }
            if ( ! IARF_Email_Identity::is_valid_address( $recipient ) ) return false;
            $found = true;
        }
        return $found;
    }

    private static function plain_text_from_value( $value ) {
        return self::plain_text_from_html( (string) $value );
    }

    /**
     * A link keeps its address in the text part as "label (address)". When
     * the label already is the address, or the link has no address to give
     * (an in-page or script link), only the label is kept.
     */
    private static function link_as_text( array $link ): string {
        $label = trim( strip_tags( $link[2] ) );
        $href = '';
        if ( preg_match( '/\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', ' ' . $link[1], $found ) ) {
            $href = trim( ( $found[1] ?? '' ) . ( $found[2] ?? '' ) . ( $found[3] ?? '' ) );
        }
        if ( '' === $href || '#' === $href[0] || 1 === preg_match( '/\A(?:javascript|data|vbscript):/i', $href ) ) {
            return $label;
        }
        $address = preg_replace( '/\Amailto:/i', '', $href ) ?? $href;
        if ( '' === $label ) return $address;
        return $label === $address || $label === $href ? $label : $label . ' (' . $address . ')';
    }

    private static function safe_header_value( $value, &$invalid = null ) {
        $invalid = false;
        $value = (string) $value;
        if ( IARF_Email_Identity::has_line_break( $value ) ) {
            $invalid = true;
            return '';
        }
        return trim( $value );
    }

    private static function normalize_key( $key ) {
        $key = (string) $key;
        return function_exists( 'sanitize_key' )
            ? sanitize_key( $key )
            : strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $key ) );
    }
}
