<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps member uploads out of WordPress's own media addresses and media lists.
 *
 * The files have their own access check. WordPress still treats their library
 * entries as published, so it would tell anyone their names and uploaders.
 */
final class IARF_Member_Upload_Visibility {
    /** Restricted Network uploads for each viewer, found once per request. */
    private static array $restricted_by_viewer = [];

    public static function register_hooks(): void {
        add_filter( 'rest_pre_dispatch', [ self::class, 'restrict_rest_reads' ], 6, 3 );
        add_filter( 'rest_attachment_query', [ self::class, 'restrict_rest_list' ], 20, 2 );
        add_filter( 'ajax_query_attachments_args', [ self::class, 'restrict_library_list' ] );
        add_action( 'pre_get_posts', [ self::class, 'restrict_admin_list' ] );
        add_filter( 'oembed_request_post_id', [ self::class, 'restrict_embed' ] );
        add_action( 'template_redirect', [ self::class, 'restrict_page' ], 1 );
    }

    /**
     * The library's list is for signed-in accounts; one entry follows its file's access.
     *
     * @param mixed $result Response so far.
     * @param mixed $server REST server.
     * @param mixed $request Request.
     * @return mixed
     */
    public static function restrict_rest_reads( $result, $server, $request ) {
        if ( is_wp_error( $result ) || ! iarf_rest_is_client_request( $request ) ) return $result;
        if ( ! in_array( strtoupper( (string) $request->get_method() ), [ 'GET', 'HEAD' ], true ) ) return $result;
        if ( ! preg_match( '#\A/wp/v2/media(?:/(\d+))?/?\z#i', (string) $request->get_route(), $match ) ) return $result;

        if ( ! isset( $match[1] ) ) {
            return get_current_user_id() > 0
                ? $result
                : new WP_Error( 'rest_not_logged_in', 'Authentication is required.', [ 'status' => 401 ] );
        }
        return self::is_hidden( (int) $match[1] )
            ? new WP_Error( 'rest_post_invalid_id', 'Invalid post ID.', [ 'status' => 404 ] )
            : $result;
    }

    /**
     * The REST list leaves out the entries the viewer may not open, as the single entry route does.
     *
     * @param mixed $args Query arguments.
     * @param mixed $request Request.
     * @return mixed
     */
    public static function restrict_rest_list( $args, $request ) {
        if ( ! iarf_rest_is_client_request( $request ) ) return $args;
        return self::without_hidden( (array) $args );
    }

    /** The media library's own query, which the editor and the media modal use. */
    public static function restrict_library_list( $args ) {
        return self::without_hidden( (array) $args );
    }

    /** The Media screen runs its list as the main query. */
    public static function restrict_admin_list( $query ): void {
        if ( ! is_admin() || ! $query->is_main_query() || 'attachment' !== $query->get( 'post_type' ) ) return;
        $args = self::without_hidden( [
            'p'             => $query->get( 'p' ),
            'attachment_id' => $query->get( 'attachment_id' ),
            'page_id'       => $query->get( 'page_id' ),
            'post__in'      => $query->get( 'post__in' ),
            'post__not_in'  => $query->get( 'post__not_in' ),
        ] );
        foreach ( $args as $name => $value ) $query->set( $name, $value );
    }

    /**
     * WordPress answers a single post (p, attachment_id or page_id) before it reads a named list, and it reads the
     * excluded list (post__not_in) only when the named list is empty. So a hidden single ID is cleared and the list
     * names ID 0, which matches nothing; a named list loses its hidden IDs, and an emptied one names ID 0 too.
     *
     * @param array<string,mixed> $args Query arguments.
     * @return array<string,mixed>
     */
    private static function without_hidden( array $args ): array {
        $hidden = self::restricted_uploads();
        if ( ! $hidden ) return $args;

        foreach ( [ 'p', 'attachment_id', 'page_id' ] as $single ) {
            if ( ! in_array( (int) ( $args[ $single ] ?? 0 ), $hidden, true ) ) continue;
            $args[ $single ]  = 0;
            $args['post__in'] = [ 0 ];
        }
        if ( ! empty( $args['post__in'] ) ) {
            $named = array_values( array_diff( array_map( 'intval', (array) $args['post__in'] ), $hidden ) );
            $args['post__in'] = $named ?: [ 0 ];
            return $args;
        }
        $args['post__not_in'] = self::merged_excludes( $args['post__not_in'] ?? [], $hidden );
        return $args;
    }

    /**
     * The Network uploads left out of the viewer's lists. Visitors have no list to narrow. For everyone else the
     * answer is kept for the rest of the request, because each list asks for it again.
     *
     * @return int[]
     */
    private static function restricted_uploads(): array {
        $viewer = get_current_user_id();
        if ( $viewer <= 0 ) return [];
        if ( ! array_key_exists( $viewer, self::$restricted_by_viewer ) ) {
            self::$restricted_by_viewer[ $viewer ] = self::find_restricted_uploads();
        }
        return self::$restricted_by_viewer[ $viewer ];
    }

    /**
     * Only the Network uploads are checked: their posts and meta come in one batch, their registry objects one lookup
     * each, and their references in one batch. The cost follows the number of Network uploads, not the library.
     *
     * @return int[]
     */
    private static function find_restricted_uploads(): array {
        $ids = IARF_Media_Derivative_Service::network_attachment_ids();
        if ( ! $ids ) return [];

        _prime_post_caches( $ids, false, true );
        $object_ids = [];
        foreach ( $ids as $id ) {
            $object = IARF_Media_Registry::get_object_by_attachment_id( $id );
            if ( is_array( $object ) ) $object_ids[] = (int) $object['id'];
        }
        IARF_Media_Registry::prime_references( $object_ids );

        $restricted = array_values( array_filter(
            $ids,
            static fn( int $id ): bool => self::is_hidden( $id )
        ) );
        sort( $restricted );
        return $restricted;
    }

    /**
     * @param mixed $existing Excluded IDs the query already has.
     * @param int[] $hidden Further IDs to leave out.
     * @return int[]
     */
    private static function merged_excludes( $existing, array $hidden ): array {
        $ids = array_merge( array_map( 'intval', (array) $existing ), $hidden );
        return array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
    }

    /**
     * @param mixed $post_id Post to describe in an embed.
     * @return mixed
     */
    public static function restrict_embed( $post_id ) {
        return self::is_hidden( (int) $post_id ) ? 0 : $post_id;
    }

    public static function restrict_page(): void {
        if ( ! is_attachment() || ! self::is_hidden( (int) get_queried_object_id() ) ) return;
        $GLOBALS['wp_query']->set_404();
        // Its guess at the intended page would put the file's name in the address.
        remove_action( 'template_redirect', 'redirect_canonical' );
        status_header( 404 );
        nocache_headers();
    }

    /**
     * An administrator looks after the whole library, broken uploads included. Only the files of private
     * conversations the administrator takes no part in are left out for them too.
     */
    private static function is_hidden( int $attachment_id ): bool {
        return $attachment_id > 0
            && IARF_Media_Derivative_Service::is_restricted_attachment( $attachment_id )
            && ( ! IARF_Media_Access_Policy::is_media_administrator() || IARF_Media_Derivative_Service::is_chat_attachment( $attachment_id ) );
    }
}
