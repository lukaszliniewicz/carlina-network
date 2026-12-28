<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Central optional-mail policy boundary.  It performs suppression checks for
 * every stream and enriches one-click subscription mail with opaque RFC 8058
 * capabilities when the feature gate is enabled.
 */
class IARF_Email_Subscription_Service {
    private static $instance;
    private $suppressions;
    private $tokens;
    private $url_builder;

    public function __construct( $suppressions = null, $tokens = null, $url_builder = null ) {
        $this->suppressions = $suppressions ?: new IARF_Email_Suppression_Repository();
        $this->tokens = $tokens ?: new IARF_Email_Unsubscribe_Token_Store();
        $this->url_builder = is_callable( $url_builder ) ? $url_builder : null;
    }

    public static function instance() {
        if ( ! self::$instance ) self::$instance = new self();
        return self::$instance;
    }

    public static function set_instance_for_tests( $instance ) { self::$instance = $instance; }
    public static function reset_for_tests() { self::$instance = null; }

    public static function prepare_static( $email ) {
        return self::instance()->prepare( $email );
    }

    public static function cleanup_static() { self::instance()->cleanup(); }

    /**
     * Return a normalized preparation result:
     *   send: ['status' => 'send', 'email' => IARF_Outbound_Email]
     *   skip: ['status' => 'skip', 'reason' => bounded code]
     *   fail: ['status' => 'fail', 'reason' => bounded code, 'retryable' => bool]
     */
    public function prepare( $email ) {
        if ( ! $email instanceof IARF_Outbound_Email ) return [ 'status' => 'fail', 'reason' => 'invalid_email', 'retryable' => false ];
        $stream = sanitize_key( $email->stream() );
        $policy = class_exists( 'IARF_Email_Stream_Registry' ) ? IARF_Email_Stream_Registry::get( $stream ) : null;
        if ( ! is_array( $policy ) ) return [ 'status' => 'fail', 'reason' => 'invalid_stream', 'retryable' => false ];

        $recipient = $this->single_recipient( $email->to() );
        if ( '' === $recipient && ! empty( $policy['optional'] ) ) {
            return [ 'status' => 'fail', 'reason' => 'suppression_recipient_unavailable', 'retryable' => false ];
        }
        $user_id = $this->recipient_account( $email, $recipient );
        $check = $this->suppressions->check( $recipient, $stream, $user_id );
        if ( empty( $check['available'] ) ) {
            if ( ! empty( $policy['optional'] ) ) return [ 'status' => 'fail', 'reason' => 'suppression_unavailable', 'retryable' => true ];
        } elseif ( ! empty( $check['suppressed'] ) ) {
            return [
                'status' => 'skip',
                'reason' => 'suppressed',
                'suppression_reason' => $this->bounded_reason( $check['reason'] ?? 'manual' ),
                'scope' => $this->bounded_scope( $check['scope'] ?? '' ),
            ];
        }

        if ( empty( $policy['optional'] ) ) {
            return [ 'status' => 'send', 'email' => $this->without_unsubscribe_headers( $email ) ];
        }
        if ( ! self::enabled() || empty( $policy['one_click'] ) ) {
            $manage_uri = $this->manage_uri();
            return [ 'status' => 'send', 'email' => '' === $manage_uri ? $this->without_unsubscribe_headers( $email ) : $this->append_visible_link( $this->without_unsubscribe_headers( $email ), $manage_uri, $user_id ) ];
        }
        if ( '' === $recipient ) return [ 'status' => 'fail', 'reason' => 'unsubscribe_recipient_invalid', 'retryable' => false ];
        if ( ! $this->tokens->is_available() ) return [ 'status' => 'fail', 'reason' => 'unsubscribe_token_unavailable', 'retryable' => true ];
        $copy = $this->one_click_copy( $user_id, $stream );
        if ( null === $copy ) return [ 'status' => 'fail', 'reason' => 'unsubscribe_copy_unavailable', 'retryable' => false ];

        $hash = IARF_Email_Suppression_Repository::hash_email( $recipient );
        $scope = 'stream:' . $stream;
        $issued = $this->tokens->issue( [
            'email_hash' => $hash,
            'user_id' => $user_id,
            'stream' => $stream,
            'scope' => $scope,
            'message_identity' => $email->message_id(),
        ] );
        if ( ! is_array( $issued ) || ! preg_match( '/\A[a-f0-9]{64}\z/', (string) ( $issued['token'] ?? '' ) ) ) {
            return [ 'status' => 'fail', 'reason' => 'unsubscribe_token_unavailable', 'retryable' => true ];
        }

        $uri = $this->unsubscribe_uri( (string) $issued['token'] );
        if ( '' === $uri ) return [ 'status' => 'fail', 'reason' => 'unsubscribe_uri_unavailable', 'retryable' => true ];
        $headers = [];
        foreach ( $email->headers() as $header ) {
            $name = strtolower( trim( strtok( (string) $header, ':' ) ) );
            if ( in_array( $name, [ 'list-unsubscribe', 'list-unsubscribe-post' ], true ) ) continue;
            $headers[] = $header;
        }
        $headers[] = 'List-Unsubscribe: <' . $uri . '>';
        $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';

        $unsubscribe_label = $copy['unsubscribe'];
        $manage_uri = $this->manage_uri();
        $html = $this->append_html_link( $email->html(), $uri, $unsubscribe_label, 'unsubscribe' );
        if ( '' !== $manage_uri ) $html = $this->append_html_link( $html, $manage_uri, $copy['manage'], 'manage' );
        $plain = $email->plain_text();
        $plain .= "\n\n" . $unsubscribe_label . ': ' . $uri;
        if ( '' !== $manage_uri ) $plain .= "\n" . $copy['manage'] . ': ' . $manage_uri;
        $prepared = $email->with_html( $html )->with_plain_text( $plain )->with_headers( $headers );
        return [ 'status' => 'send', 'email' => $prepared ];
    }

    /**
     * The member a message is for: the account the sender named, or else the
     * account that owns the recipient address. A refusal is then recorded
     * against that account, so it can follow the member to a new address and
     * the member can lift it.
     */
    private function recipient_account( IARF_Outbound_Email $email, $recipient ) {
        $user_id = max( 0, (int) $email->recipient_user_id() );
        if ( $user_id > 0 || '' === $recipient || ! function_exists( 'get_user_by' ) ) return $user_id;
        $user = get_user_by( 'email', $recipient );
        return is_object( $user ) ? max( 0, (int) ( $user->ID ?? 0 ) ) : 0;
    }

    /** Apply the token-bound scope without accepting caller-supplied identity. */
    public function apply_token_record( array $record ) {
        $stream = sanitize_key( $record['stream'] ?? '' );
        $scope = IARF_Email_Suppression_Repository::valid_scope( $record['scope'] ?? '' );
        if ( ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) || empty( IARF_Email_Stream_Registry::get( $stream )['one_click'] ) ) return false;
        if ( '' === $scope || 'stream:' . $stream !== $scope ) return false;
        $email_hash = (string) ( $record['email_hash'] ?? '' );
        $active = $this->suppressions->active_for_hash( $email_hash );
        if ( null === $active ) return false;
        // A used link applies again only where no such unsubscribe is in force yet.
        foreach ( $active as $row ) {
            if (
                IARF_Email_Suppression_Repository::valid_scope( $row['scope'] ?? '' ) === $scope
                && 'unsubscribe' === IARF_Email_Suppression_Repository::valid_reason( $row['reason'] ?? '' )
                && 'unsubscribe' === IARF_Email_Suppression_Repository::valid_source( $row['source'] ?? '' )
            ) {
                return true;
            }
        }
        return false !== $this->suppressions->add_hash(
            $email_hash,
            $scope,
            'unsubscribe',
            'unsubscribe',
            '',
            (int) ( $record['user_id'] ?? 0 )
        );
    }

    public function consume_token( $raw ) {
        return $this->tokens->consume( $raw, function( $record ) { return $this->apply_token_record( $record ); } );
    }

    public function token_status( $raw ) { return $this->tokens->inspect( $raw ); }

    public function cleanup() {
        $this->tokens->cleanup_expired( time() - 180 * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ), 5000 );
        $this->suppressions->cleanup_revoked( time() - 180 * ( defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400 ), 5000 );
    }

    public function suppression_repository() { return $this->suppressions; }
    public function token_store() { return $this->tokens; }

    public static function enabled() {
        if ( defined( 'IARF_EMAIL_UNSUBSCRIBE_ENABLED' ) ) return (bool) IARF_EMAIL_UNSUBSCRIBE_ENABLED;
        /**
         * Filters whether optional emails carry one-click unsubscribe headers and links. Return false to leave them
         * out; it is not applied when IARF_EMAIL_UNSUBSCRIBE_ENABLED is defined.
         */
        if ( function_exists( 'apply_filters' ) ) return (bool) apply_filters( 'iarf_email_unsubscribe_enabled', true );
        return true;
    }

    private function single_recipient( $to ) {
        if ( is_array( $to ) ) {
            if ( count( $to ) !== 1 ) return '';
            $to = reset( $to );
        }
        $to = trim( (string) $to );
        if ( false !== strpos( $to, ',' ) ) return '';
        return IARF_Email_Suppression_Repository::normalize_email( $to );
    }

    private function unsubscribe_uri( $token ) {
        if ( $this->url_builder ) $uri = call_user_func( $this->url_builder, $token );
        elseif ( function_exists( 'rest_url' ) ) $uri = rest_url( 'iarf/v1/email/unsubscribe' ) . '?token=' . rawurlencode( $token );
        elseif ( function_exists( 'home_url' ) ) $uri = rtrim( home_url(), '/' ) . '/wp-json/iarf/v1/email/unsubscribe?token=' . rawurlencode( $token );
        else $uri = '';
        $uri = trim( (string) $uri );
        if ( ! filter_var( $uri, FILTER_VALIDATE_URL ) ) return '';
        $scheme = strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) );
        $host = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
        if ( 'https' !== $scheme && ! $this->allow_http_host( $host ) ) return '';
        $path = (string) wp_parse_url( $uri, PHP_URL_PATH );
        $user = (string) wp_parse_url( $uri, PHP_URL_USER );
        $pass = (string) wp_parse_url( $uri, PHP_URL_PASS );
        $query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
        parse_str( $query, $query_args );
        if (
            ! preg_match( '#/iarf/v1/email/unsubscribe/?\z#', $path )
            || '' !== $user
            || '' !== $pass
            || [ 'token' ] !== array_keys( $query_args )
            || ! is_string( $query_args['token'] )
            || ! hash_equals( $token, $query_args['token'] )
        ) return '';
        return $uri;
    }

    private function allow_http_host( $host ) {
        if ( '' === $host ) return false;
        $home_host = function_exists( 'home_url' )
            ? strtolower( (string) ( function_exists( 'wp_parse_url' ) ? wp_parse_url( home_url(), PHP_URL_HOST ) : parse_url( home_url(), PHP_URL_HOST ) ) )
            : '';
        if ( '' !== $home_host && $host === $home_host ) return true;
        return in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true )
            || (bool) preg_match( '/\.local$/', $host );
    }

    private function append_html_link( $html, $uri, $label, $kind ) {
        $html = (string) $html;
        $class = 'unsubscribe' === $kind ? 'iarf-email-unsubscribe' : 'iarf-email-manage';
        if ( false !== strpos( $html, 'class="' . $class . '"' ) || false !== strpos( $html, "class='" . $class . "'" ) ) return $html;
        $href = function_exists( 'esc_url' ) ? esc_url( $uri ) : htmlspecialchars( $uri, ENT_QUOTES, 'UTF-8' );
        if ( '' !== $uri && ( false !== strpos( $html, $uri ) || false !== strpos( $html, $href ) ) ) return $html;
        $label = function_exists( 'esc_html' ) ? esc_html( $label ) : htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' );
        // Mail programs know no class names: the line gets the look of the card's own footer.
        $line = "\n<p class=\"" . $class . "\" style=\"margin: 0; padding: 0 24px 24px; text-align: center; font-family: sans-serif; font-size: 12px;\"><a href=\"" . $href . "\" style=\"color: #6B7280; text-decoration: underline;\">" . $label . "</a></p>";
        // The link goes inside the document's body, under the card, never after the closing html tag.
        $position = strripos( $html, '</body>' );
        if ( false === $position ) $position = strripos( $html, '</html>' );
        if ( false === $position ) return $html . $line;
        return substr( $html, 0, $position ) . $line . "\n" . substr( $html, $position );
    }

    private function append_visible_link( IARF_Outbound_Email $email, $uri, $user_id ) {
        $label = IARF_Mail_Locale::in_locale( (int) $user_id, static fn() => __( 'Manage email preferences', 'iarf-network' ) );
        $html = $this->append_html_link( $email->html(), $uri, $label, 'manage' );
        $plain = $email->plain_text();
        if ( false === strpos( $plain, $label . ':' ) ) $plain .= "\n\n" . $label . ': ' . $uri;
        return $email->with_html( $html )->with_plain_text( $plain );
    }

    /**
     * The two visible lines of a one-click mail. Each is a whole sentence,
     * worded in the recipient's mail locale, so that a translation can word
     * it in full. Caller content never becomes part of these labels.
     */
    private function one_click_copy( $user_id, $stream ) {
        return IARF_Mail_Locale::in_locale( (int) $user_id, function() use ( $stream ) {
            $unsubscribe = $this->unsubscribe_sentence( $stream );
            return null === $unsubscribe ? null : [ 'unsubscribe' => $unsubscribe, 'manage' => __( 'Manage email preferences', 'iarf-network' ) ];
        } );
    }

    /** Only the streams that carry a one-click unsubscribe have a sentence. */
    private function unsubscribe_sentence( $stream ) {
        switch ( sanitize_key( (string) $stream ) ) {
            case 'scheduling_poll':
                return __( 'Stop this scheduling poll email', 'iarf-network' );
            case 'coursework':
                return __( 'Stop these coursework emails', 'iarf-network' );
            case 'digest':
                return __( 'Stop this digest email', 'iarf-network' );
            case 'calendar_subscription':
                return __( 'Stop this calendar subscription email', 'iarf-network' );
            case 'newsletter':
                return __( 'Stop this newsletter email', 'iarf-network' );
        }
        return null;
    }

    private function without_unsubscribe_headers( IARF_Outbound_Email $email ) {
        $headers = [];
        foreach ( $email->headers() as $header ) {
            $name = strtolower( trim( strtok( (string) $header, ':' ) ) );
            if ( in_array( $name, [ 'list-unsubscribe', 'list-unsubscribe-post' ], true ) ) continue;
            $headers[] = $header;
        }
        return $email->with_headers( $headers );
    }

    private function manage_uri() {
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'preference_center_url' ) ) {
            $configured = trim( (string) IARF_Email_Brand::preference_center_url() );
            $safe = $this->safe_manage_uri( $configured );
            if ( '' !== $safe ) return $safe;
        }
        if ( function_exists( 'home_url' ) ) return $this->safe_manage_uri( rtrim( home_url(), '/' ) . '/network/members/me/settings/notifications' );
        return '';
    }

    private function safe_manage_uri( $uri ) {
        $uri = trim( (string) $uri );
        if ( '' === $uri || preg_match( '/[\x00-\x1F\x7F]/', $uri ) || ! filter_var( $uri, FILTER_VALIDATE_URL ) ) return '';
        $parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $uri ) : parse_url( $uri );
        if ( ! is_array( $parts )
            || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            || '' === (string) ( $parts['host'] ?? '' )
            || ! empty( $parts['user'] )
            || ! empty( $parts['pass'] ) ) return '';
        return $uri;
    }

    private function bounded_reason( $reason ) {
        $reason = sanitize_key( (string) $reason );
        return in_array( $reason, [ 'unsubscribe', 'hard_bounce', 'complaint', 'manual', 'provider' ], true ) ? $reason : 'suppressed';
    }

    private function bounded_scope( $scope ) {
        $scope = IARF_Email_Suppression_Repository::valid_scope( $scope );
        return '' === $scope ? 'global_optional' : $scope;
    }
}

if ( function_exists( 'add_action' ) ) {
    add_action( 'iarf_notification_cleanup_deliveries', [ 'IARF_Email_Subscription_Service', 'cleanup_static' ] );
}
