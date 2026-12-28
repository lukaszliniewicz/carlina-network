<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The public address of a certificate, /certificate/{code}/. It shows what the
 * JSON verifier answers, marked noindex, and gives every unknown code the same
 * answer. A page of the site at such an address is left alone. Nothing is
 * written on this request.
 */
final class IARF_LMS_Certificate_Verify_Page {
    public static function register_hooks() {
        add_action( 'template_redirect', [ __CLASS__, 'maybe_render' ], 0 );
    }

    /** The code in a /certificate/{code}/ request under the site's home path, or '' for any other address. */
    public static function code_from_path( $request_uri, $home_path = '/' ) {
        $path   = (string) wp_parse_url( (string) $request_uri, PHP_URL_PATH );
        $prefix = rtrim( (string) $home_path, '/' );
        if ( '' !== $prefix && 0 === strpos( $path, $prefix . '/' ) ) $path = substr( $path, strlen( $prefix ) );
        return 1 === preg_match( '#^/certificate/([^/]+)/?$#', $path, $matches ) ? $matches[1] : '';
    }

    /** Status, headers and document for a code. Every unknown code gets the same document. */
    public static function response_for( $code, $service = null ) {
        $service = $service ?: new IARF_LMS_Certificate_Service();
        $result  = $service->verify( (string) $code );
        $headers = [ 'Content-Type' => 'text/html; charset=UTF-8', 'X-Robots-Tag' => 'noindex, nofollow' ];
        if ( is_wp_error( $result ) ) return [ 'status' => 404, 'headers' => $headers, 'body' => self::document( null ) ];
        return [ 'status' => 200, 'headers' => $headers, 'body' => self::document( $result ) ];
    }

    public static function maybe_render() {
        $code = self::code_from_path( $_SERVER['REQUEST_URI'] ?? '', (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
        if ( '' === $code || ! is_404() ) return;
        $response = self::response_for( $code );
        status_header( $response['status'] );
        nocache_headers();
        foreach ( $response['headers'] as $name => $value ) header( $name . ': ' . $value );
        echo $response['body']; // Every value in the document is escaped by document().
        exit;
    }

    private static function document( $result ) {
        if ( null === $result ) {
            $title = __( 'Certificate not found', 'iarf-network' );
            $main  = '<p>' . esc_html__( 'This certificate code is not recognised.', 'iarf-network' ) . '</p>';
        } else {
            $title = __( 'Certificate', 'iarf-network' );
            $main  = self::details( $result );
        }
        return '<!doctype html><html lang="' . esc_attr( str_replace( '_', '-', determine_locale() ) ) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
            . '<title>' . esc_html( $title ) . '</title>'
            . '<style>:root{color-scheme:light dark}body{margin:0;font:17px/1.5 Georgia,serif;color:#1d1d1b;background:#fbfaf6}'
            . 'main{max-width:36rem;margin:12vh auto;padding:0 1.25rem}h1{font-size:1.6rem;font-weight:normal;margin:0 0 .25rem}'
            . '.status{font-style:italic;margin:0 0 1.5rem}dl{display:grid;grid-template-columns:max-content 1fr;gap:.5rem 1.25rem;margin:0}'
            . 'dt{color:#6b6a63}dd{margin:0}@media(prefers-color-scheme:dark){body{color:#ece9e1;background:#1b1b19}dt{color:#b3b0a6}a{color:#9cc4e4}}</style></head><body><main>' . $main . '</main></body></html>';
    }

    private static function details( array $result ) {
        $status = (string) ( $result['status'] ?? '' );
        $labels = [
            'issued'  => _x( 'Valid', 'certificate', 'iarf-network' ),
            'revoked' => _x( 'Revoked', 'certificate', 'iarf-network' ),
            'expired' => _x( 'Expired', 'certificate', 'iarf-network' ),
        ];
        $issuer = (array) ( $result['issuer'] ?? [] );
        $issuer_html = esc_html( (string) ( $issuer['name'] ?? '' ) );
        if ( ! empty( $issuer['website'] ) ) {
            $issuer_html .= ' <a href="' . esc_url( (string) $issuer['website'] ) . '" rel="noopener">' . esc_html( (string) $issuer['website'] ) . '</a>';
        }
        $rows = [
            [ __( 'Recipient', 'iarf-network' ), esc_html( (string) ( $result['recipient'] ?? '' ) ) ],
            [ __( 'Course', 'iarf-network' ), esc_html( (string) ( $result['course'] ?? '' ) ) ],
            [ _x( 'Issued', 'certificate', 'iarf-network' ), esc_html( self::date( $result['issued_at'] ?? null ) ) ],
        ];
        if ( ! empty( $result['expires_at'] ) ) $rows[] = [ __( 'Valid until', 'iarf-network' ), esc_html( self::date( $result['expires_at'] ) ) ];
        if ( ! empty( $result['revoked_at'] ) ) $rows[] = [ __( 'Revoked on', 'iarf-network' ), esc_html( self::date( $result['revoked_at'] ) ) ];
        $rows[] = [ __( 'Issued by', 'iarf-network' ), $issuer_html ];

        $html = '<h1>' . esc_html__( 'Certificate', 'iarf-network' ) . '</h1><p class="status">' . esc_html( $labels[ $status ] ?? ucfirst( $status ) ) . '</p><dl>';
        foreach ( $rows as [ $label, $value ] ) {
            $html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . $value . '</dd>';
        }
        return $html . '</dl>';
    }

    private static function date( $value ) {
        $timestamp = $value ? strtotime( (string) $value ) : false;
        return $timestamp ? (string) wp_date( _x( 'j F Y', 'date on a certificate', 'iarf-network' ), $timestamp, new DateTimeZone( 'UTC' ) ) : '';
    }
}
