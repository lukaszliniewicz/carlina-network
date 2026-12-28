<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Public RFC 8058 capability endpoint. GET is deliberately non-mutating. */
class IARF_Email_Unsubscribe_Controller {
    public static function register_routes() {
        register_rest_route( 'iarf/v1', '/email/unsubscribe', [
            'methods' => 'GET',
            'callback' => [ __CLASS__, 'get' ],
            'permission_callback' => '__return_true',
            'args' => [ 'token' => [ 'required' => true, 'type' => 'string', 'maxLength' => 64, 'pattern' => '^[a-f0-9]{64}$' ] ],
        ] );
        register_rest_route( 'iarf/v1', '/email/unsubscribe', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'post' ],
            'permission_callback' => '__return_true',
            'args' => [
                'token' => [ 'required' => true, 'type' => 'string', 'maxLength' => 64, 'pattern' => '^[a-f0-9]{64}$' ],
                'List-Unsubscribe' => [ 'required' => true, 'type' => 'string', 'enum' => [ 'One-Click' ] ],
            ],
        ] );
    }

    public static function get( $request ) {
        $token = self::request_token( $request );
        // Inspecting the capability is safe, but no state mutation occurs.
        if ( class_exists( 'IARF_Email_Subscription_Service' ) ) IARF_Email_Subscription_Service::instance()->token_status( $token );
        return self::response( [ 'success' => true, 'message' => 'Use the unsubscribe action to update email subscriptions.' ] );
    }

    public static function post( $request ) {
        $body = self::body_params( $request );
        if ( (string) ( $body['List-Unsubscribe'] ?? '' ) !== 'One-Click' ) {
            return self::response( [ 'success' => false, 'message' => 'The unsubscribe request could not be completed.' ], 400 );
        }
        $token = self::request_token( $request );
        if ( ! class_exists( 'IARF_Email_Subscription_Service' ) ) return self::response( [ 'success' => false, 'message' => 'The unsubscribe request could not be completed.' ], 503 );
        $result = IARF_Email_Subscription_Service::instance()->consume_token( $token );
        $status = (string) ( $result['status'] ?? '' );
        if ( in_array( $status, [ 'consumed', 'replay' ], true ) ) {
            return self::response( [ 'success' => true, 'message' => 'Your email subscription preferences have been updated.' ] );
        }
        if ( 'unavailable' === $status || 'failed' === $status ) return self::response( [ 'success' => false, 'message' => 'The unsubscribe request could not be completed.' ], 503 );
        return self::response( [ 'success' => false, 'message' => 'The unsubscribe request could not be completed.' ], 400 );
    }

    private static function request_token( $request ) {
        if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) return (string) $request->get_param( 'token' );
        return '';
    }

    private static function body_params( $request ) {
        if ( is_object( $request ) && method_exists( $request, 'get_body_params' ) ) return (array) $request->get_body_params();
        if ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) return (array) $request->get_json_params();
        return [];
    }

    private static function response( array $data, $status = 200 ) {
        $response = class_exists( 'WP_REST_Response' ) ? new WP_REST_Response( $data, $status ) : $data;
        if ( is_object( $response ) && method_exists( $response, 'header' ) ) {
            $response->header( 'Cache-Control', 'no-store, private' );
            $response->header( 'Referrer-Policy', 'no-referrer' );
        }
        return $response;
    }

    /**
     * Render only this exact route for browser navigations. REST clients keep
     * the normal JSON response and no unmanaged HTML endpoint is introduced.
     */
    public static function serve_browser_response( $served, $result, $request, $server = null ) {
        if ( $served || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || '/iarf/v1/email/unsubscribe' !== $request->get_route() ) return $served;
        $accept = method_exists( $request, 'get_header' ) ? (string) $request->get_header( 'Accept' ) : '';
        if ( false === stripos( $accept, 'text/html' ) ) return $served;

        $method = method_exists( $request, 'get_method' ) ? strtoupper( (string) $request->get_method() ) : 'GET';
        if ( 'GET' === $method ) {
            $page = self::token_page( $request );
        } else {
            $data = is_object( $result ) && method_exists( $result, 'get_data' ) ? $result->get_data() : $result;
            $success = is_array( $data ) && ! empty( $data['success'] );
            $page = [ 'state' => $success ? 'updated' : 'not_completed', 'user_id' => 0, 'scope' => '', 'stream' => '', 'action' => '' ];
        }
        $html = self::render_browser_page( $page );

        if ( ! headers_sent() ) {
            header( 'Content-Type: text/html; charset=UTF-8' );
            header( 'Cache-Control: no-store, private' );
            header( 'Referrer-Policy: no-referrer' );
            header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
        }
        echo $html;
        return true;
    }

    /**
     * What the page for a token says. Only a link that can still be used gets the button.
     */
    private static function token_page( $request ): array {
        $token = self::request_token( $request );
        $status = class_exists( 'IARF_Email_Subscription_Service' )
            ? IARF_Email_Subscription_Service::instance()->token_status( $token )
            : [ 'status' => 'unavailable' ];
        $state = (string) ( $status['status'] ?? '' );
        $record = is_array( $status['record'] ?? null ) ? $status['record'] : [];
        return [
            'state'   => in_array( $state, [ 'valid', 'replay', 'expired', 'invalid' ], true ) ? $state : 'unavailable',
            'user_id' => (int) ( $record['user_id'] ?? 0 ),
            'scope'   => (string) ( $record['scope'] ?? '' ),
            'stream'  => (string) ( $record['stream'] ?? '' ),
            'action'  => 'valid' === $state ? self::browser_action( $request ) : '',
        ];
    }

    /**
     * The page, in the recipient's language when the link names one.
     */
    private static function render_browser_page( array $page ): string {
        $render = static function () use ( $page ) {
            [ $title, $message ] = self::page_words( $page );
            $form = '';
            if ( 'valid' === $page['state'] ) {
                $form = '<form method="post" action="' . self::escape( $page['action'], true ) . '">'
                    . '<input type="hidden" name="List-Unsubscribe" value="One-Click">'
                    . '<button type="submit">' . self::escape( __( 'Unsubscribe', 'iarf-network' ) ) . '</button></form>';
            }
            $brand = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
            if ( '' === $brand ) $brand = 'Network';
            $preferences = function_exists( 'home_url' ) ? rtrim( home_url(), '/' ) . '/network/members/me/settings/notifications' : '';
            $language = function_exists( 'get_locale' ) ? str_replace( '_', '-', (string) get_locale() ) : 'en';
            return '<!doctype html><html lang="' . self::escape( $language, true ) . '"><head><meta charset="utf-8">'
                . '<meta name="robots" content="noindex,nofollow,noarchive">'
                . '<meta name="referrer" content="no-referrer">'
                . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                . '<title>' . self::escape( $title ) . '</title><style>' . self::page_css() . '</style></head><body>'
                . '<main><p class="brand">' . self::escape( $brand ) . '</p><h1>' . self::escape( $title ) . '</h1>'
                . '<p>' . self::escape( $message ) . '</p>' . $form
                . ( '' !== $preferences ? '<p><a href="' . self::escape( $preferences, true ) . '">' . self::escape( __( 'Open the preference centre', 'iarf-network' ) ) . '</a></p>' : '' )
                . '</main></body></html>';
        };
        return $page['user_id'] > 0 && class_exists( 'IARF_Mail_Locale' )
            ? (string) IARF_Mail_Locale::in_locale( (int) $page['user_id'], $render )
            : (string) $render();
    }

    /**
     * The title and the text of each state. The sentence that names the kind of mail says what the button stops.
     */
    private static function page_words( array $page ): array {
        switch ( $page['state'] ) {
            case 'valid':
                return [
                    self::stop_sentence( $page['scope'], $page['stream'] ),
                    __( 'Press the button to stop these emails. Your other email preferences stay as they are.', 'iarf-network' ),
                ];
            case 'replay':
                return [
                    __( 'This link has already been used', 'iarf-network' ),
                    __( 'Your email preferences were already updated with this link. You can review them in the preference centre.', 'iarf-network' ),
                ];
            case 'expired':
                return [
                    __( 'This link has expired', 'iarf-network' ),
                    __( 'Open the preference centre to manage your email subscriptions.', 'iarf-network' ),
                ];
            case 'invalid':
                return [
                    __( 'This link is not valid', 'iarf-network' ),
                    __( 'Open the preference centre to manage your email subscriptions.', 'iarf-network' ),
                ];
            case 'updated':
                return [
                    __( 'Email preferences updated', 'iarf-network' ),
                    __( 'Your email subscription preferences have been updated.', 'iarf-network' ),
                ];
            case 'not_completed':
                return [
                    __( 'Email preference request not completed', 'iarf-network' ),
                    __( 'The unsubscribe request could not be completed. You can change your choices in the preference centre.', 'iarf-network' ),
                ];
            default:
                return [
                    __( 'Email preferences are unavailable right now', 'iarf-network' ),
                    __( 'Try again later, or open the preference centre.', 'iarf-network' ),
                ];
        }
    }

    private static function stop_sentence( string $scope, string $stream ): string {
        if ( 'global_all' === $scope ) return __( 'Stop all email updates', 'iarf-network' );
        if ( 'global_optional' === $scope ) return __( 'Stop the optional email updates', 'iarf-network' );
        switch ( $stream ) {
            case 'digest':
                return __( 'Stop the summary email', 'iarf-network' );
            case 'activity':
                return __( 'Stop the activity email', 'iarf-network' );
            case 'conversation':
                return __( 'Stop the message email', 'iarf-network' );
            case 'reminder':
                return __( 'Stop the reminder email', 'iarf-network' );
            case 'coursework':
                return __( 'Stop the coursework email', 'iarf-network' );
            default:
                return __( 'Stop these email updates', 'iarf-network' );
        }
    }

    private static function page_css(): string {
        return 'body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;color:#111827;background:#fff;max-width:36rem;margin:3rem auto;padding:0 1.25rem;font-size:1rem;line-height:1.5}'
            . 'h1{font-size:1.5rem;margin:.25rem 0 1rem}p{margin:0 0 1rem}.brand{color:#4b5563;font-size:.875rem}'
            . 'button{font:inherit;font-weight:600;padding:.6rem 1.1rem;border:0;border-radius:.375rem;background:#1f4e8c;color:#fff;cursor:pointer}'
            . 'a{color:#1f4e8c}';
    }

    private static function browser_action( $request ) {
        $token = self::request_token( $request );
        $base = function_exists( 'rest_url' )
            ? rest_url( 'iarf/v1/email/unsubscribe' )
            : ( function_exists( 'home_url' ) ? rtrim( home_url(), '/' ) . '/wp-json/iarf/v1/email/unsubscribe' : '/iarf/v1/email/unsubscribe' );
        return $base . ( preg_match( '/\A[a-f0-9]{64}\z/', $token ) ? '?token=' . rawurlencode( $token ) : '' );
    }

    private static function escape( $value, $attribute = false ) {
        if ( $attribute && function_exists( 'esc_attr' ) ) return esc_attr( $value );
        if ( ! $attribute && function_exists( 'esc_html' ) ) return esc_html( $value );
        return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
    }
}

if ( function_exists( 'add_action' ) ) add_action( 'rest_api_init', [ 'IARF_Email_Unsubscribe_Controller', 'register_routes' ], 20 );
if ( function_exists( 'add_filter' ) ) add_filter( 'rest_pre_serve_request', [ 'IARF_Email_Unsubscribe_Controller', 'serve_browser_response' ], 10, 4 );
