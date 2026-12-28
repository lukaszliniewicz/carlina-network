<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-session-cookie-rule.php';

class IARF_Media_URL_Signer {
    const SIGNATURE_VERSION = 1;
    const DEFAULT_TTL = 15 * MINUTE_IN_SECONDS;
    const MAX_TTL = HOUR_IN_SECONDS;

    public static function build_url( $url, $resource_type, $resource_id, $variant, $viewer_id, $policy_generation, $content_version = 0, $ttl = null ) {
        $resource_type = sanitize_key( (string) $resource_type );
        $resource_id = self::normalize_resource_id( $resource_id );
        $variant = sanitize_key( (string) $variant );
        $viewer_id = (int) $viewer_id;
        $policy_generation = max( 1, (int) $policy_generation );
        $content_version = max( 0, (int) $content_version );

        $args = [
            'policy' => $policy_generation,
        ];
        if ( $content_version > 0 ) {
            $args['v'] = $content_version;
        }

        if ( $viewer_id > 0 ) {
            $ttl = null === $ttl ? self::DEFAULT_TTL : (int) $ttl;
            if ( function_exists( 'apply_filters' ) ) {
                /**
                 * Sets how many seconds a signed media URL for a signed-in viewer stays valid.
                 * Return a number of seconds, which is kept between one second and one hour.
                 */
                $ttl = (int) apply_filters( 'iarf_network_media_signed_url_ttl', $ttl, $resource_type, $resource_id, $variant, $viewer_id );
            }
            $ttl = max( 1, min( self::MAX_TTL, $ttl ) );
            $expires = self::expiration_for( time(), $ttl );

            $args['sigv'] = self::SIGNATURE_VERSION;
            $args['viewer'] = $viewer_id;
            $args['expires'] = $expires;
            $args['signature'] = self::signature(
                $resource_type,
                $resource_id,
                $variant,
                $viewer_id,
                $expires,
                $policy_generation,
                $content_version
            );
        }

        return esc_url_raw( add_query_arg( $args, $url ) );
    }

    private static function expiration_for( $now, $ttl ) {
        // Reuse signed URLs across projections so the browser can reuse image
        // responses. Round down, never up: the configured TTL remains a ceiling.
        // Short custom TTLs retain at least two thirds of their validity.
        $window = min( 5 * MINUTE_IN_SECONDS, max( 1, intdiv( $ttl, 3 ) ) );
        return intdiv( $now, $window ) * $window + $ttl;
    }

    /**
     * The viewer to decide for, or 0 for an account that may not use members' media.
     *
     * Site administrators and approved accounts keep their identity. A pending
     * or suspended account is a visitor here, and so is any account when the
     * approval check is not available (IARF_Session_Cookie_Rule::approved()).
     */
    public static function approved_viewer_id( $user_id ): int {
        return IARF_Session_Cookie_Rule::approved( $user_id );
    }

    /**
     * The member behind a media request, or 0 for a visitor.
     *
     * A request that already carries a user (a REST nonce, an application
     * password) keeps it. An image, a video or a link opened in the browser
     * sends the session cookie but no nonce, so WordPress runs it as user 0:
     * for a read-only request, take the member from that cookie and let the
     * caller decide under the current resource policy rather than an old
     * URL's viewer.
     *
     * The cookie counts as IARF_Session_Cookie_Rule says: for the site's own
     * pages and for a page the member opens from elsewhere, never for a
     * script, an embed or a frame on another site, which gets the visitor's
     * answer (WordPress returns a refusal with its CORS headers, and an image
     * or a frame shows whether it loaded, so the member's answer would tell
     * that site what the member may open), and never for a pending or
     * suspended account.
     */
    public static function authenticated_viewer_id( $request ) {
        $current_user_id = get_current_user_id();
        if ( $current_user_id > 0 ) {
            return self::approved_viewer_id( $current_user_id );
        }

        if ( ! is_object( $request ) || ! method_exists( $request, 'get_method' )
            || ! in_array( strtoupper( (string) $request->get_method() ), [ 'GET', 'HEAD' ], true )
        ) {
            return 0;
        }

        return IARF_Session_Cookie_Rule::member_id( $request );
    }

    public static function resolve_viewer_id( $request, $resource_type, $resource_id, $variant, $policy_generation ) {
        $current_user_id = self::authenticated_viewer_id( $request );
        if ( $current_user_id > 0 ) {
            return $current_user_id;
        }

        $resource_type = sanitize_key( (string) $resource_type );
        $resource_id = self::normalize_resource_id( $resource_id );
        $variant = sanitize_key( (string) $variant );
        $policy_generation = max( 1, (int) $policy_generation );

        $signature_version = absint( $request->get_param( 'sigv' ) );
        $viewer_id = absint( $request->get_param( 'viewer' ) );
        $expires = (int) $request->get_param( 'expires' );
        $request_policy = max( 0, (int) $request->get_param( 'policy' ) );
        $content_version = max( 0, (int) $request->get_param( 'v' ) );
        $signature = sanitize_text_field( (string) $request->get_param( 'signature' ) );
        $now = time();

        if ( self::SIGNATURE_VERSION !== $signature_version
            || $viewer_id <= 0
            || $request_policy !== $policy_generation
            || $expires < $now
            || $expires > $now + self::MAX_TTL
            || strlen( $signature ) !== 64
        ) {
            return 0;
        }

        $expected = self::signature(
            $resource_type,
            $resource_id,
            $variant,
            $viewer_id,
            $expires,
            $policy_generation,
            $content_version
        );

        // An address minted before the account was suspended stops working at once.
        return hash_equals( $expected, $signature ) ? self::approved_viewer_id( $viewer_id ) : 0;
    }

    private static function signature( $resource_type, $resource_id, $variant, $viewer_id, $expires, $policy_generation, $content_version ) {
        $payload = implode( '|', [
            'v' . self::SIGNATURE_VERSION,
            function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1,
            sanitize_key( (string) $resource_type ),
            self::normalize_resource_id( $resource_id ),
            sanitize_key( (string) $variant ),
            (int) $viewer_id,
            (int) $expires,
            max( 1, (int) $policy_generation ),
            max( 0, (int) $content_version ),
        ] );

        $key = hash_hmac( 'sha256', 'iarf-network-media-url-v1', wp_salt( 'auth' ), true );
        return hash_hmac( 'sha256', $payload, $key );
    }

    private static function normalize_resource_id( $resource_id ) {
        $resource_id = strtolower( trim( (string) $resource_id ) );
        return preg_match( '/^[a-z0-9_.-]{1,80}$/', $resource_id ) ? $resource_id : '';
    }
}
