<?php
/** One final-response bulk translation projection; original native content is retained. */
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'IARF_Translation_Language_Policy', false ) ) {
	require_once __DIR__ . '/class-translation-language-policy.php';
}

final class IARF_Activity_Translation_Projection {
    public static function register_hooks(): void {
        add_filter( 'rest_endpoints', [ __CLASS__, 'query_metadata' ], 100 );
        add_filter( 'rest_post_dispatch', [ __CLASS__, 'project' ], PHP_INT_MAX, 3 );
    }

    public static function supports( string $route ): bool {
        return 1 === preg_match( '#^(?:/buddypress/v1/activity(?:/\d+)?|/iarf/v1/groups/\d+/topics/shared-thread|/iarf/v1/activity/pinned)$#', rtrim( $route, '/' ) );
    }

    public static function query_metadata( array $endpoints ): array {
        foreach ( $endpoints as $route => &$handlers ) {
            $probe = preg_replace( '/\(\?P<[^>]+>[^)]+\)/', '1', $route );
            if ( ! self::supports( $probe ) ) continue;
            foreach ( $handlers as &$handler ) {
                if ( ! is_array( $handler ) ) continue;
                $methods = $handler['methods'] ?? [];
                $get = is_string( $methods ) ? in_array( 'GET', preg_split( '/[\s,|]+/', $methods ), true ) : ! empty( $methods['GET'] ) || in_array( 'GET', $methods, true );
                if ( $get ) $handler['args']['translation_language'] = [ 'type' => 'string', 'enum' => self::served_languages(), 'required' => false, 'description' => 'Optional body translation into a launched language; native content and visibility remain authoritative.' ];
            }
            unset( $handler );
        }
        unset( $handlers );
        return $endpoints;
    }

    /**
     * Launched target languages for this public read, excluding the native source.
     *
     * @return list<string> Lowercase primary subtags.
     */
    private static function served_languages(): array {
        $launched = function_exists( 'iarf_network_public_content_languages' ) ? iarf_network_public_content_languages() : [];
        $languages = [];
        foreach ( $launched as $language ) {
            $primary = strtolower( explode( '-', trim( $language ) )[0] );
            if ( '' === $primary || IARF_Translation_Language_Policy::source_language() === $primary || in_array( $primary, $languages, true ) ) continue;
            $languages[] = $primary;
        }
        return $languages;
    }

    public static function project( $response, $server, $request, $service = null ) {
        if ( ! $response instanceof WP_REST_Response ) return $response;
        $route = $request->get_route();
        // Include permission and schema errors, which bypass the controller handler.
        if ( str_starts_with( $route, '/iarf/v1/translations/' ) ) return self::private_response( $response );
        $language = strtolower( (string) $request->get_param( 'translation_language' ) );
        if ( 'GET' !== $request->get_method() || ! self::supports( $route ) || ! in_array( $language, self::served_languages(), true ) ) return $response;
        $response = self::private_response( $response );
        if ( $response->get_status() < 200 || $response->get_status() >= 300 ) return $response;
        $state = IARF_Activity_Translation_Schema::status();
        if ( empty( $state['ready'] ) || empty( $state['enabled'] ) ) return $response;
        $data = $response->get_data();
        $nodes = []; $ids = []; $visited = 0;
        if ( ! self::gather( $data, $nodes, $ids, $visited, 0 ) || [] === $ids ) return $response;
        $service = $service ?? new IARF_Activity_Translation_Service();
        // The service reads at most 100 units per call; each call loads its own roots and parents.
        $translations = [];
        foreach ( array_chunk( array_keys( $ids ), 100 ) as $chunk ) {
            $part = $service->resolve_for_view( $chunk, $language, get_current_user_id() );
            // Never partially project on a failed authority/source lookup.
            if ( is_wp_error( $part ) || ! is_array( $part ) ) return $response;
            $translations += $part;
        }
        foreach ( $ids as $id => $_ ) {
            if ( ! isset( $translations[ $id ] ) || ! is_array( $translations[ $id ] ) || ! in_array( $translations[ $id ]['status'] ?? '', [ 'active', 'unavailable', 'stale' ], true ) ) return $response;
        }
        $suggestible = self::suggestible( $translations, $service );
        foreach ( $nodes as &$node ) {
            $id = (int) ( is_object( $node ) ? $node->id : $node['id'] );
            $translation = $translations[ $id ];
            // Emit only the fixed view contract, never incidental management state.
            $safe = array_intersect_key( $translation, array_fill_keys( [ 'status', 'language', 'source_language', 'html', 'title', 'active_revision', 'reason' ], true ) );
            if ( 'active' !== $safe['status'] ) unset( $safe['html'], $safe['title'] );
            if ( isset( $safe['title'] ) && ( ! is_string( $safe['title'] ) || '' === trim( $safe['title'] ) ) ) unset( $safe['title'] );
            if ( 'active' === $safe['status'] && ! empty( $safe['html'] ) && function_exists( 'iarf_authorize_activity_inline_media_html' ) ) $safe['html'] = iarf_authorize_activity_inline_media_html( $safe['html'] );
            $safe['suggestible'] = 'active' === $safe['status'] && isset( $suggestible[ $id ] );
            if ( is_object( $node ) ) $node->content_translation = $safe;
            else $node['content_translation'] = $safe;
        }
        unset( $node );
        $response->set_data( $data );
        return $response;
    }

    /**
     * The posts a signed-in reader may suggest a correction on (contract section 7.6): an
     * active translation of a post an anonymous visitor may read, while the review provider
     * takes suggestions. The visibility half is the rule the suggestion routes use, read in
     * bulk, so the feed never asks per post. A failure reads as none: the action hides.
     *
     * @param array<int,array<string,mixed>> $translations
     * @return array<int,true>
     */
    private static function suggestible( array $translations, $service ): array {
        if ( get_current_user_id() <= 0 || ! method_exists( $service, 'publicly_readable' ) ) return [];
        if ( ! class_exists( 'IARF_Translation_Review_Provider', false ) ) return [];
        try {
            if ( ! IARF_Translation_Review_Provider::ready() ) return [];
        } catch ( Throwable $error ) {
            return [];
        }
        $active = [];
        foreach ( $translations as $id => $translation ) {
            if ( 'active' === ( $translation['status'] ?? '' ) ) $active[] = (int) $id;
        }
        $out = [];
        foreach ( array_chunk( $active, 100 ) as $chunk ) {
            foreach ( $service->publicly_readable( $chunk ) as $id ) $out[ (int) $id ] = true;
        }
        return $out;
    }

    private static function private_response( WP_REST_Response $response ): WP_REST_Response {
        $headers = $response->get_headers();
        $vary = [ 'Authorization', 'Cookie' ];
        foreach ( array_keys( $headers ) as $key ) {
            if ( 'vary' === strtolower( $key ) ) $vary = array_merge( $vary, array_map( 'trim', explode( ',', (string) $headers[ $key ] ) ) );
            if ( in_array( strtolower( $key ), [ 'etag', 'last-modified', 'expires', 'cache-control', 'vary' ], true ) ) unset( $headers[ $key ] );
        }
        $response->set_headers( $headers );
        $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
        $response->header( 'Vary', implode( ', ', array_unique( $vary ) ) );
        return $response;
    }

    /** Only descend through native activity containers, never authors/media/index rows. */
    private static function gather( &$value, array &$nodes, array &$ids, int &$visited, int $depth ): bool {
        if ( ++$visited > 10000 || $depth > 64 ) return false;
        if ( is_object( $value ) ) $value = clone $value;
        if ( ! is_array( $value ) && ! is_object( $value ) ) return true;
        $fields = is_object( $value ) ? get_object_vars( $value ) : $value;
        if ( isset( $fields['id'] ) && (int) $fields['id'] > 0 && array_key_exists( 'content', $fields ) ) {
            $ids[ (int) $fields['id'] ] = true;
            if ( count( $ids ) > 300 ) return false;
            $nodes[] =& $value;
        }
        $keys = array_is_list( $fields ) ? array_keys( $fields ) : array_values( array_filter( array_keys( $fields ), static fn( $key ) => is_int( $key ) || ctype_digit( (string) $key ) || in_array( $key, [ 'activity', 'activities', 'comments' ], true ) ) );
        foreach ( $keys as $key ) {
            if ( is_object( $value ) ) { if ( ! self::gather( $value->$key, $nodes, $ids, $visited, $depth + 1 ) ) return false; }
            elseif ( ! self::gather( $value[ $key ], $nodes, $ids, $visited, $depth + 1 ) ) return false;
        }
        return true;
    }
}
