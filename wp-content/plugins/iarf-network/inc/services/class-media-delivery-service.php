<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Delivery_Service {
    private static $hooks_registered = false;

    public static function register_hooks() {
        if ( self::$hooks_registered ) return;
        self::$hooks_registered = true;
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    public static function register_routes() {
        register_rest_route( 'iarf/v1', '/assets/(?P<uuid>[a-f0-9-]{36})/(?P<profile>[a-z0-9_-]+)', [
            'methods'             => [ 'GET', 'HEAD' ],
            'callback'            => [ __CLASS__, 'serve' ],
            'permission_callback' => '__return_true',
        ] );
    }

    /**
     * Address of a media object for one viewer, or '' when they may not see it.
     *
     * `$shared` is for a course text read through a share link. That figure
     * keeps a private address: the access policy is not told about the link,
     * because its answer for user 0 also decides what is public.
     */
    public static function url_for( $object, $profile = 'original', $user_id = null, $shared = false ) {
        if ( ! is_array( $object ) || empty( $object['id'] ) || empty( $object['uuid'] ) || ( $object['state'] ?? '' ) !== 'ready' ) {
            return '';
        }

        $profile = sanitize_key( (string) $profile );
        $profile = '' !== $profile ? $profile : 'original';
        $references = IARF_Media_Registry::get_references( (int) $object['id'] );
        $public = IARF_Media_Access_Policy::is_public( $object, $references );
        $viewer_id = $public ? 0 : ( null === $user_id ? get_current_user_id() : (int) $user_id );
        if ( ! $public
            && ! IARF_Media_Access_Policy::can_view_object( $object, $references, $viewer_id )
            && ! ( $shared && self::opened_by_share_link( $references ) ) ) {
            return '';
        }

        $content_generation = (int) ( $object['source_generation'] ?? 1 );
        $checksum = (string) ( $object['checksum_sha256'] ?? '' );
        if ( 'original' !== $profile ) {
            $variant = IARF_Media_Registry::get_variant( (int) $object['id'], $profile );
            if ( ! is_array( $variant ) || ( $variant['state'] ?? '' ) !== 'ready' ) return '';
            $content_generation = (int) ( $variant['source_generation'] ?? $content_generation );
            $checksum = (string) ( $variant['checksum_sha256'] ?? '' );
        }

        $url = IARF_Media_URL_Signer::build_url(
            rest_url( sprintf( 'iarf/v1/assets/%s/%s', $object['uuid'], $profile ) ),
            'asset',
            $object['uuid'],
            $profile,
            $viewer_id,
            (int) ( $object['policy_generation'] ?? 1 ),
            max( 1, $content_generation )
        );

        if ( $public && preg_match( '/\A[a-f0-9]{64}\z/', $checksum ) ) {
            $url = add_query_arg( 'hash', $checksum, $url );
        }

        return $url;
    }

    public static function download_url_for( $object, $user_id = null ) {
        $url = self::url_for( $object, 'original', $user_id );
        return '' === $url ? '' : esc_url_raw( add_query_arg( 'download', '1', $url ) );
    }

    public static function serve( WP_REST_Request $request ) {
        $uuid = strtolower( (string) $request['uuid'] );
        $profile = sanitize_key( (string) $request['profile'] );
        $object = IARF_Media_Registry::get_object_by_uuid( $uuid );
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) {
            return self::not_found();
        }

        $references = IARF_Media_Registry::get_references( (int) $object['id'] );
        // A copied address of a profile cover opens nothing for somebody who is not signed in.
        $viewer_id = 'profile_cover' === ( $object['kind'] ?? '' )
            ? IARF_Media_URL_Signer::authenticated_viewer_id( $request )
            : IARF_Media_URL_Signer::resolve_viewer_id(
                $request,
                'asset',
                $uuid,
                $profile,
                (int) ( $object['policy_generation'] ?? 1 )
            );
        $shared = false;
        if ( ! IARF_Media_Access_Policy::can_view_object( $object, $references, $viewer_id ) ) {
            $shared = self::opened_by_share_link( $references );
            if ( ! $shared ) return self::not_found();
        }

        $record = self::delivery_record( $object, $profile );
        if ( is_wp_error( $record ) ) return $record;
        $requested_hash = $request->get_param( 'hash' );
        $hash_verified = false;
        if ( null !== $requested_hash ) {
            if ( ! is_string( $requested_hash ) || ! preg_match( '/\A[a-f0-9]{64}\z/i', $requested_hash ) ) {
                return self::not_found();
            }
            $record_checksum = strtolower( (string) ( $record['checksum_sha256'] ?? '' ) );
            $requested_hash = strtolower( $requested_hash );
            if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $record_checksum ) || ! hash_equals( $record_checksum, $requested_hash ) ) {
                return self::not_found();
            }
            $hash_verified = true;
        }

        $driver = IARF_Media_Storage_Manager::driver( $record['storage_driver'] );
        if ( is_wp_error( $driver ) || ! $driver->is_available() ) {
            return new WP_Error( 'media_storage_unavailable', 'The media storage provider is unavailable.', [ 'status' => 503 ] );
        }
        $stat = $driver->stat( $record['storage_key'] );
        if ( is_wp_error( $stat ) ) return self::not_found();

        $size = (int) $stat['bytes'];
        $modified = max( 1, (int) $stat['modified'] );
        $checksum = preg_match( '/^[a-f0-9]{64}$/', (string) $record['checksum_sha256'] )
            ? (string) $record['checksum_sha256']
            : hash( 'sha256', implode( '|', [ $uuid, $profile, $record['storage_driver'], $record['storage_key'], $size, $modified ] ) );
        $etag = '"' . $checksum . '"';
        $is_public = IARF_Media_Access_Policy::is_public( $object, $references );
        $cache_control = $shared
            ? 'private, no-store'
            : self::cache_control( $object, $references, $record['mime_type'], $is_public, $hash_verified );
        $range_header = trim( (string) $request->get_header( 'range' ) );
        if ( '' === $range_header && isset( $_SERVER['HTTP_RANGE'] ) ) {
            $range_header = trim( (string) wp_unslash( $_SERVER['HTTP_RANGE'] ) );
        }
        $range = self::parse_range_header( $range_header, $size );
        if ( is_wp_error( $range ) ) {
            status_header( 416 );
            header( 'Content-Range: bytes */' . $size );
            header( 'Accept-Ranges: bytes' );
            exit;
        }

        if ( '' === $range_header && self::is_not_modified( $request, $etag, $modified ) ) {
            status_header( 304 );
            header( 'ETag: ' . $etag );
            header( 'Cache-Control: ' . $cache_control );
            exit;
        }

        $offset = $range['start'];
        $length = $range['length'];
        $partial = $range['partial'];
        status_header( $partial ? 206 : 200 );
        header( 'Content-Type: ' . $record['mime_type'] );
        header( 'Content-Length: ' . $length );
        header( 'Accept-Ranges: bytes' );
        header( 'Cache-Control: ' . $cache_control );
        header( 'ETag: ' . $etag );
        header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $modified ) . ' GMT' );
        header( 'X-Content-Type-Options: nosniff' );
        self::send_robots_headers( $is_public && ! $shared && IARF_Media_Access_Policy::is_site_publication( $references ) );
        header( 'Referrer-Policy: no-referrer' );
        $force_download = (bool) $request->get_param( 'download' );
        header( self::content_disposition( $object, $record['mime_type'], $profile, $force_download ) );
        if ( IARF_Network_Media_SVG_Helper::is_svg_mime( $record['mime_type'] ) ) {
            self::send_svg_security_headers();
        }
        if ( $partial ) {
            header( sprintf( 'Content-Range: bytes %d-%d/%d', $offset, $offset + $length - 1, $size ) );
        }

        if ( strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) !== 'HEAD' && $length > 0 ) {
            $result = $driver->read_range( $record['storage_key'], $offset, $length, static function( $chunk ) {
                echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            } );
            if ( is_wp_error( $result ) ) {
                error_log( '[IARF media delivery] ' . $result->get_error_message() );
            }
        }
        exit;
    }

    public static function parse_range_header( $header, $size ) {
        $header = trim( (string) $header );
        $size = max( 0, (int) $size );
        if ( '' === $header ) {
            return [ 'start' => 0, 'length' => $size, 'partial' => false ];
        }
        if ( 0 === $size || ! preg_match( '/^bytes=(\d*)-(\d*)$/', $header, $matches ) || ( '' === $matches[1] && '' === $matches[2] ) ) {
            return new WP_Error( 'media_range_invalid', 'The requested byte range is invalid.' );
        }

        if ( '' === $matches[1] ) {
            $suffix = (int) $matches[2];
            if ( $suffix <= 0 ) return new WP_Error( 'media_range_invalid', 'The requested suffix range is invalid.' );
            $length = min( $suffix, $size );
            return [ 'start' => $size - $length, 'length' => $length, 'partial' => true ];
        }

        $start = (int) $matches[1];
        $end = '' === $matches[2] ? $size - 1 : (int) $matches[2];
        if ( $start >= $size || $end < $start ) {
            return new WP_Error( 'media_range_invalid', 'The requested byte range is not satisfiable.' );
        }
        $end = min( $end, $size - 1 );
        return [ 'start' => $start, 'length' => $end - $start + 1, 'partial' => true ];
    }

    /**
     * Whether the visitor holds a share link to a course whose published texts
     * use this figure. Figures are recorded per course, not per session.
     */
    private static function opened_by_share_link( $references ) {
        if ( ! class_exists( 'IARF_LMS_Share_Access' ) ) return false;
        foreach ( (array) $references as $reference ) {
            if ( 'lms_course' === ( $reference['reference_type'] ?? '' )
                && 'text_figure_published' === ( $reference['role'] ?? '' )
                && IARF_LMS_Share_Access::holds_link( $reference['reference_id'] ?? 0 ) ) {
                return true;
            }
        }
        return false;
    }

    private static function delivery_record( $object, $profile ) {
        if ( 'original' === $profile ) {
            if ( empty( $object['storage_driver'] ) || empty( $object['storage_key'] ) ) return self::not_found();
            return [
                'storage_driver' => sanitize_key( (string) $object['storage_driver'] ),
                'storage_key'    => (string) $object['storage_key'],
                'mime_type'      => sanitize_mime_type( (string) $object['mime_type'] ) ?: 'application/octet-stream',
                'checksum_sha256'=> (string) ( $object['checksum_sha256'] ?? '' ),
            ];
        }

        $variant = IARF_Media_Registry::get_variant( (int) $object['id'], $profile );
        if ( ! is_array( $variant )
            || ( $variant['state'] ?? '' ) !== 'ready'
            || (int) ( $variant['source_generation'] ?? 0 ) !== (int) ( $object['source_generation'] ?? 1 )
            || empty( $variant['storage_driver'] )
            || empty( $variant['storage_key'] )
        ) {
            return new WP_Error( 'media_variant_not_ready', 'The requested media variant is not ready.', [ 'status' => 503 ] );
        }
        return [
            'storage_driver' => sanitize_key( (string) $variant['storage_driver'] ),
            'storage_key'    => (string) $variant['storage_key'],
            'mime_type'      => sanitize_mime_type( (string) $variant['mime_type'] ) ?: 'application/octet-stream',
            'checksum_sha256'=> (string) ( $variant['checksum_sha256'] ?? '' ),
        ];
    }

    private static function cache_control( $object, $references, $mime_type, $is_public, $hash_verified = false ) {
        if ( $is_public ) {
            $permanent = ( $object['kind'] ?? '' ) === 'user_avatar';
            foreach ( (array) $references as $reference ) {
                if ( ( $reference['visibility'] ?? '' ) !== 'user_avatar_public' ) $permanent = false;
            }
            // The address of a public profile, course or catalogue picture changes with the
            // picture and with who may see it, so a browser need not ask again. A cache in
            // between asks every ten minutes, for a picture that is withdrawn.
            if ( $permanent && $hash_verified ) return 'public, max-age=31536000, s-maxage=600, immutable';
            $published = in_array( 'public', array_column( (array) $references, 'visibility' ), true );
            return $published && $hash_verified && 0 === strpos( (string) $mime_type, 'image/' )
                ? 'public, max-age=2592000, s-maxage=600, immutable'
                : 'public, max-age=60, must-revalidate';
        }
        return strpos( (string) $mime_type, 'image/' ) === 0
            ? 'private, max-age=300'
            : 'private, no-store';
    }

    private static function is_not_modified( WP_REST_Request $request, $etag, $modified ) {
        $if_none_match = trim( (string) $request->get_header( 'if-none-match' ) );
        if ( '' === $if_none_match && isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ) {
            $if_none_match = trim( (string) wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) );
        }
        foreach ( array_map( 'trim', explode( ',', $if_none_match ) ) as $candidate ) {
            if ( '*' === $candidate || hash_equals( $etag, preg_replace( '/^W\//i', '', $candidate ) ) ) return true;
        }
        $if_modified_header = trim( (string) $request->get_header( 'if-modified-since' ) );
        if ( '' === $if_modified_header && isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) {
            $if_modified_header = (string) wp_unslash( $_SERVER['HTTP_IF_MODIFIED_SINCE'] );
        }
        $if_modified_since = '' !== $if_modified_header ? strtotime( $if_modified_header ) : false;
        return false !== $if_modified_since && $if_modified_since >= $modified;
    }

    private static function content_disposition( $object, $mime_type, $profile, $force_download = false ) {
        $inline = ! $force_download && ( 0 === strpos( $mime_type, 'image/' ) || 0 === strpos( $mime_type, 'audio/' ) || 0 === strpos( $mime_type, 'video/' ) );
        $filename = sanitize_file_name( (string) ( $object['original_name'] ?? 'media' ) );
        if ( 'original' !== $profile ) {
            $extension = self::mime_extension( $mime_type );
            $filename = pathinfo( $filename, PATHINFO_FILENAME ) . '-' . $profile . ( $extension ? '.' . $extension : '' );
        }
        return sprintf(
            'Content-Disposition: %s; filename="%s"; filename*=UTF-8\'\'%s',
            $inline ? 'inline' : 'attachment',
            str_replace( [ '"', '\\' ], '', $filename ),
            rawurlencode( $filename )
        );
    }

    private static function mime_extension( $mime_type ) {
        $map = [ 'image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/svg+xml' => 'svg' ];
        return $map[ $mime_type ] ?? '';
    }

    /**
     * A picture the site publishes may be found in image search, as course covers are. Any other file,
     * members' portraits and pictures in posts included, and one opened through a share link, keeps the
     * noindex directive. WordPress adds its own noindex to REST answers, so it is removed for these only.
     *
     * @param bool     $public_file Whether the site publishes the file (see is_site_publication()).
     * @param callable $header      Sends a header line. Injected so that tests can read what is sent.
     * @param callable $remove      Removes a header line that was sent earlier.
     */
    public static function send_robots_headers( bool $public_file, $header = 'header', $remove = 'header_remove' ) {
        if ( $public_file ) {
            call_user_func( $remove, 'X-Robots-Tag' );
            return;
        }
        call_user_func( $header, 'X-Robots-Tag: noindex, noimageindex' );
    }

    public static function send_svg_security_headers() {
        header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'; sandbox" );
        header( 'Cross-Origin-Resource-Policy: same-origin' );
        header( 'X-Frame-Options: DENY' );
    }

    private static function not_found() {
        return new WP_Error( 'media_not_found', 'The requested media object was not found.', [ 'status' => 404 ] );
    }
}
