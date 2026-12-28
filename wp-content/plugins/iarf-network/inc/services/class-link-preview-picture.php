<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The picture of a link preview, copied into the uploads of the member who asked for the preview.
 *
 * A preview remembers its picture for the member it was returned to, for an hour. The copy accepts only an address
 * that such a preview has returned, so the route cannot be used to fetch any other address.
 */
final class IARF_Link_Preview_Picture {
    const TTL = HOUR_IN_SECONDS;
    const MAX_BYTES = 4194304;
    const TIMEOUT_MS = 5000;
    const MAX_ADDRESS_LENGTH = 2048;
    const EXTENSIONS = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' ];

    /** Remembers the picture address of a preview that was returned to this member. */
    public static function remember( int $user_id, string $picture_url ): void {
        if ( $user_id > 0 && self::is_web_address( $picture_url ) ) {
            set_transient( self::key( $user_id, $picture_url ), 1, self::TTL );
        }
    }

    /** Whether a preview returned this picture address to this member, and the address is http or https. */
    public static function allowed( int $user_id, string $picture_url ): bool {
        return $user_id > 0
            && self::is_web_address( $picture_url )
            && false !== get_transient( self::key( $user_id, $picture_url ) );
    }

    /**
     * The copy this member already has of the address, while that copy still exists, still belongs to the member and
     * is still a pending upload. Once a post holds it, a new preview makes a new copy.
     */
    public static function existing_copy( int $user_id, string $picture_url ): int {
        if ( $user_id <= 0 || ! self::is_web_address( $picture_url ) ) {
            return 0;
        }
        $attachment_id = (int) get_transient( self::copy_key( $user_id, $picture_url ) );
        if ( $attachment_id <= 0 ) {
            return 0;
        }
        $attachment = get_post( $attachment_id );
        $owned = is_object( $attachment ) && 'attachment' === $attachment->post_type && (int) $attachment->post_author === $user_id;
        return $owned && get_post_meta( $attachment_id, IARF_ACTIVITY_UPLOAD_PENDING_META, true ) ? $attachment_id : 0;
    }

    /**
     * Fetches the picture, checks it by its content and stores it as the member's pending upload. A member keeps one
     * copy of an address while that copy is pending, so a second preview of the address gets the same attachment.
     *
     * @param callable|null $store Stores the checked file as an upload, by default the function the upload route uses.
     * @return int|WP_Error The attachment id, or the refusal.
     */
    public static function copy( int $user_id, string $picture_url, ?IARF_Safe_HTTP_Client $client = null, ?callable $store = null ) {
        if ( ! self::allowed( $user_id, $picture_url ) ) {
            return new WP_Error( 'link_preview_picture_unknown', __( 'This picture does not belong to a link preview.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $existing = self::existing_copy( $user_id, $picture_url );
        if ( $existing > 0 ) {
            return $existing;
        }
        $limited = iarf_activity_upload_pending_limit_error( true );
        if ( is_wp_error( $limited ) ) {
            return $limited;
        }
        $client = $client ?? ( $GLOBALS['iarf_safe_http_client'] ?? null );
        if ( ! $client instanceof IARF_Safe_HTTP_Client ) {
            return new WP_Error( 'safe_http_unavailable', 'The public-resource fetch service is unavailable.', [ 'status' => 503 ] );
        }

        $resource = $client->get_public_resource( $picture_url, [
            'maximum_bytes'     => self::MAX_BYTES,
            'content_types'     => array_keys( self::EXTENSIONS ),
            'timeout_ms'        => self::TIMEOUT_MS,
            'maximum_redirects' => 3,
        ] );
        if ( is_wp_error( $resource ) ) {
            return $resource;
        }

        // WordPress loads this file in wp-admin only.
        if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
        $temporary = wp_tempnam( 'iarf-link-preview' );
        if ( ! is_string( $temporary ) || '' === $temporary ) {
            return new WP_Error( 'link_preview_picture_unavailable', __( 'The picture could not be copied.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        try {
            $attachment_id = self::store_checked( (string) $resource['body'], $temporary, $store );
        } finally {
            wp_delete_file( $temporary );
        }
        if ( is_int( $attachment_id ) && $attachment_id > 0 ) {
            set_transient( self::copy_key( $user_id, $picture_url ), $attachment_id, self::TTL );
        }
        return $attachment_id;
    }

    /** @return int|WP_Error */
    private static function store_checked( string $body, string $path, ?callable $store ) {
        if ( false === file_put_contents( $path, $body ) ) {
            return new WP_Error( 'link_preview_picture_unavailable', __( 'The picture could not be copied.', 'iarf-network' ), [ 'status' => 503 ] );
        }
        $mime = IARF_Media_Image_Normaliser::picture_mime( $path );
        if ( null === $mime || ! isset( self::EXTENSIONS[ $mime ] ) ) {
            return new WP_Error( 'link_preview_picture_type', __( 'The picture of this link is not a JPEG, PNG or WebP picture.', 'iarf-network' ), [ 'status' => 415 ] );
        }
        $measured = IARF_Media_Picture_Limits::inspect( $path );
        if ( is_wp_error( $measured ) ) {
            return $measured;
        }

        $file = [
            'name'     => 'link-preview.' . self::EXTENSIONS[ $mime ],
            'type'     => $mime,
            'tmp_name' => $path,
            'size'     => strlen( $body ),
            'error'    => UPLOAD_ERR_OK,
        ];
        return ( $store ?? 'iarf_store_app_media_file' )( $file, true );
    }

    private static function is_web_address( string $url ): bool {
        if ( '' === $url || strlen( $url ) > self::MAX_ADDRESS_LENGTH ) {
            return false;
        }
        $parts = wp_parse_url( $url );
        return is_array( $parts ) && in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true ) && '' !== ( $parts['host'] ?? '' );
    }

    private static function key( int $user_id, string $picture_url ): string {
        return 'iarf_lp_pic_' . md5( $user_id . '|' . $picture_url );
    }

    private static function copy_key( int $user_id, string $picture_url ): string {
        return 'iarf_lp_copy_' . md5( $user_id . '|' . $picture_url );
    }
}
