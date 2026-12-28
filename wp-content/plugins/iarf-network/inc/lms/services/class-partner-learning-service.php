<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Public, LMS-owned projection of curated partner learning from the Library.
 *
 * This is intentionally a REST consumer.  It must not use the Library's tables,
 * implementation classes, caches, or version counters: the public REST shape is
 * the only compatibility boundary shared by the two plugins.
 */
final class IARF_LMS_Partner_Learning_Service {
    /** The catalogue is deliberately bounded: at most 12 providers × 8 items. */
    public const MAX_PROVIDERS = 12;
    public const ITEMS_PER_PAGE = 4;
    public const MAX_ITEM_PAGES = 2;

    /** @var array<string,array<string,mixed>> */
    private static $request_cache = [];

    /** Test and settings-update seam; no Library state is touched. */
    public static function reset_cache() {
        self::$request_cache = [];
    }

    /** Retire legacy Network transients and clear request memoization after settings updates. */
    public static function invalidate_cache( $previous_collection_id = 0 ) {
        $ids = [ self::positive_id( $previous_collection_id ), self::collection_id() ];
        foreach ( array_unique( $ids ) as $id ) {
            if ( $id > 0 && function_exists( 'delete_transient' ) ) {
                delete_transient( self::transient_key( $id ) );
            }
        }
        self::reset_cache();
    }

    public function settings_projection( $inspect = false ) {
        $is_admin = function_exists( 'current_user_can' ) && current_user_can( 'manage_options' );
        // A normal catalogue visit, including an administrator's visit, must not
        // traverse the partner catalogue merely to draw its discovery card.
        if ( ! $inspect || ! $is_admin ) {
            return [
                'partner_learning_enabled' => self::enabled(),
                'partner_learning_collection_id' => self::collection_id() ?: null,
                'partner_learning_ready' => false,
                'partner_learning_status' => self::enabled() ? 'not_loaded' : 'disabled',
                'partner_learning_provider_count' => 0,
                'partner_learning_item_count' => 0,
                'partner_learning_collection_url' => null,
            ];
        }
        // Settings is a public route. Only site administrators may inspect a
        // configured collection before enabling its public LMS projection.
        $projection = $this->build_projection( $is_admin && ! self::enabled() );
        return [
            'partner_learning_enabled' => self::enabled(),
            'partner_learning_collection_id' => self::collection_id() ?: null,
            'partner_learning_ready' => 'ready' === $projection['status'],
            'partner_learning_status' => $projection['status'],
            'partner_learning_provider_count' => $projection['provider_count'],
            'partner_learning_item_count' => $projection['item_count'],
            'partner_learning_collection_url' => $is_admin ? ( $projection['root']['permalink'] ?? null ) : null,
        ];
    }

    /** Public projection; request parameters can never opt into admin inspection. */
    public function projection() {
        return $this->build_projection( false );
    }

    /** @return array{enabled:bool,status:string,root:mixed,providers:array,provider_count:int,item_count:int} */
    private function build_projection( $inspect_disabled ) {
        $enabled = self::enabled();
        $collection_id = self::collection_id();
        $memo_key = ( $enabled ? '1' : '0' ) . ':' . $collection_id . ( $inspect_disabled ? ':inspect' : ':public' );
        if ( isset( self::$request_cache[ $memo_key ] ) ) return self::$request_cache[ $memo_key ];

        if ( ! $enabled && ! $inspect_disabled ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( false, 'disabled' );
        }
        if ( $collection_id < 1 ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'unconfigured' );
        }
        if ( ! class_exists( 'WP_REST_Request' ) || ! function_exists( 'rest_do_request' ) ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'library_unavailable' );
        }

        // Revalidate the public Library contract on every request. A transient
        // has no Library-owned revocation signal and could keep disclosing a
        // destination after its item, provider, or root becomes private. Request
        // memoization still shares the work between REST, settings, and SSR.
        $root_response = $this->library_get( '/free-library/v1/collections/' . $collection_id );
        if ( $root_response['state'] === 'missing' ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'collection_missing' );
        }
        if ( $root_response['state'] === 'forbidden' ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'collection_not_public' );
        }
        if ( $root_response['state'] !== 'ok' ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'library_unavailable' );
        }

        $root = self::normalize_value( $root_response['data'] );
        if ( ! is_array( $root ) || self::positive_id( $root['id'] ?? 0 ) !== $collection_id ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'library_unavailable' );
        }
        if ( ! array_key_exists( 'visibility', $root ) ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'library_unavailable' );
        }
        if ( ! self::is_public( $root ) ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'collection_not_public' );
        }
        if ( self::lower( $root['display_mode'] ?? '' ) !== 'subcollections' ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'collection_invalid' );
        }
        $root_projection = self::normalize_collection( $root );
        if ( null === $root_projection || ! array_key_exists( 'subcollections', $root ) || ! is_array( $root['subcollections'] ) ) {
            return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'library_unavailable' );
        }

        $providers = [];
        foreach ( $root['subcollections'] as $candidate ) {
            $candidate = self::normalize_value( $candidate );
            if ( ! is_array( $candidate ) || ! self::is_public( $candidate ) ) continue;
            $provider = self::normalize_collection( $candidate );
            if ( null !== $provider ) $providers[ $provider['id'] ] = $provider;
        }
        $providers = array_values( $providers );
        self::sort_by_title_and_id( $providers );
        $providers = array_slice( $providers, 0, self::MAX_PROVIDERS );

        $item_count = 0;
        $visible_providers = [];
        foreach ( $providers as $provider ) {
            $items = $this->provider_items( $provider['id'] );
            if ( null === $items ) {
                return self::$request_cache[ $memo_key ] = self::empty_projection( $enabled, 'library_unavailable' );
            }
            if ( empty( $items ) ) continue;
            $provider['items'] = $items;
            $item_count += count( $items );
            $visible_providers[] = $provider;
        }
        $providers = $visible_providers;

        $projection = [
            'enabled' => $enabled,
            'status' => 'ready',
            'root' => $root_projection,
            'providers' => $providers,
            'provider_count' => count( $providers ),
            'item_count' => $item_count,
        ];
        return self::$request_cache[ $memo_key ] = $projection;
    }

    /** @return array<int,array<string,mixed>>|null */
    private function provider_items( $provider_id ) {
        $items = [];
        for ( $page = 1; $page <= self::MAX_ITEM_PAGES; $page++ ) {
            $response = $this->library_get( '/free-library/v1/items', [
                'collections' => (string) $provider_id,
                'type' => 'course',
                'status' => 'publish',
                'is_recommendation' => 1,
                'page' => $page,
                'per_page' => self::ITEMS_PER_PAGE,
                'orderby' => 'menu_order',
                'order' => 'asc',
            ] );
            if ( $response['state'] !== 'ok' ) return null;
            $page_items = self::normalize_list( $response['data'] );
            if ( null === $page_items ) return null;
            foreach ( $page_items as $candidate ) {
                $item = self::normalize_item( $candidate );
                if ( null !== $item ) $items[ $item['id'] ] = $item;
            }
            // A short page is terminal.  Header pagination is intentionally not
            // trusted as a compatibility requirement; caps remain absolute.
            if ( count( $page_items ) < self::ITEMS_PER_PAGE ) break;
        }
        $items = array_values( $items );
        usort( $items, static function( $left, $right ) {
            $order = (int) ( $left['menu_order'] ?? 0 ) <=> (int) ( $right['menu_order'] ?? 0 );
            if ( 0 !== $order ) return $order;
            $title = strnatcasecmp( (string) ( $left['title'] ?? '' ), (string) ( $right['title'] ?? '' ) );
            return 0 !== $title ? $title : ( (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 ) );
        } );
        return array_slice( $items, 0, self::ITEMS_PER_PAGE * self::MAX_ITEM_PAGES );
    }

    /** @return array{state:string,data:mixed} */
    private function library_get( $route, array $params = [] ) {
        $previous_user_id = 0;
        $switched_user = false;
        try {
            $request = new WP_REST_Request( 'GET', $route );
            foreach ( $params as $name => $value ) $request->set_param( $name, $value );

            // rest_do_request() otherwise inherits the caller.  This projection
            // feeds a public endpoint, so every Library
            // read must be evaluated as an anonymous visitor even when an
            // administrator happens to trigger the first read.
            if ( function_exists( 'get_current_user_id' ) && function_exists( 'wp_set_current_user' ) ) {
                $previous_user_id = (int) get_current_user_id();
                if ( $previous_user_id > 0 ) {
                    wp_set_current_user( 0 );
                    $switched_user = true;
                }
            }
            $response = rest_do_request( $request );
            if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) return [ 'state' => 'error', 'data' => null ];
            if ( ! is_object( $response ) || ! method_exists( $response, 'get_data' ) ) return [ 'state' => 'error', 'data' => null ];
            $status = method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 200;
            $error = method_exists( $response, 'is_error' ) && $response->is_error();
            if ( $error || $status >= 400 ) {
                $data = $response->get_data();
                $code = is_array( $data ) ? ( $data['code'] ?? '' ) : '';
                $state = 403 === $status ? 'forbidden' : ( 404 === $status && 'rest_no_route' !== $code ? 'missing' : 'error' );
                return [ 'state' => $state, 'data' => null ];
            }
            return [ 'state' => 'ok', 'data' => $response->get_data() ];
        } catch ( Throwable $error ) {
            return [ 'state' => 'error', 'data' => null ];
        } finally {
            if ( $switched_user ) wp_set_current_user( $previous_user_id );
        }
    }

    private static function normalize_collection( array $collection ) {
        $id = self::positive_id( $collection['id'] ?? 0 );
        $title = self::text( $collection['title'] ?? '' );
        $permalink = self::local_permalink( $collection['permalink'] ?? '' );
        if ( $id < 1 || '' === $title || '' === $permalink ) return null;
        $normalized = [
            'id' => $id,
            'title' => $title,
            'description' => self::text( $collection['description'] ?? '' ),
            'permalink' => $permalink,
        ];
        $thumbnail = self::absolute_http_url( $collection['thumbnail_url'] ?? '' );
        if ( '' !== $thumbnail ) $normalized['thumbnail_url'] = $thumbnail;
        return $normalized;
    }

    private static function normalize_item( $candidate ) {
        $item = self::normalize_value( $candidate );
        if ( ! is_array( $item ) || ! self::is_public( $item ) ) return null;
        // Partner destinations are intentionally disclosed on a public Network
        // endpoint.  Only an explicit unconditional Library access override is
        // strong enough for that boundary: default and
        // public_view_private_access depend on mutable site/member policy.
        if ( 'public' !== self::lower( $item['access_level'] ?? '' ) ) return null;
        $id = self::positive_id( $item['id'] ?? 0 );
        $title = self::text( $item['title'] ?? '' );
        $permalink = self::local_permalink( $item['permalink'] ?? '' );
        if ( $id < 1 || '' === $title || '' === $permalink ) return null;
        if ( self::item_type_slug( $item ) !== 'course' || ! self::strict_true( $item['is_recommendation'] ?? null ) ) return null;
        $external_url = self::usable_main_url( $item['versions'] ?? null );
        if ( '' === $external_url ) return null;
        $normalized = [
            'id' => $id,
            'title' => $title,
            'description' => self::text( $item['description'] ?? '' ),
            'permalink' => $permalink,
            'type' => 'course',
            'external_url' => $external_url,
            'authors' => self::normalize_authors( $item['authors_full'] ?? $item['authors'] ?? $item['author'] ?? [] ),
            'menu_order' => isset( $item['menu_order'] ) ? (int) $item['menu_order'] : 0,
        ];
        $thumbnail = self::absolute_http_url( $item['thumbnail_url'] ?? '' );
        if ( '' !== $thumbnail ) $normalized['thumbnail_url'] = $thumbnail;
        $cover = self::absolute_http_url( $item['cover_url'] ?? '' );
        if ( '' !== $cover ) $normalized['cover_url'] = $cover;
        return $normalized;
    }

    private static function usable_main_url( $versions ) {
        $versions = self::normalize_list( $versions );
        if ( null === $versions ) return '';
        $primary = [];
        foreach ( $versions as $version ) {
            if ( ! is_array( $version ) ) continue;
            $role = self::lower( $version['version_role'] ?? $version['role'] ?? '' );
            $readiness = self::lower( $version['readiness_status'] ?? $version['readiness'] ?? '' );
            if ( 'main' === $role && 'ready' === $readiness && self::strict_true( $version['is_primary'] ?? null ) ) {
                $primary[] = $version;
            }
        }
        if ( 1 !== count( $primary ) || 'url' !== self::lower( $primary[0]['source_type'] ?? '' ) ) return '';
        $version = $primary[0];
        // Prefer the authorized public URL. Never reconstruct a redacted or
        // malformed current-contract URL from its raw source locator.
        $source = array_key_exists( 'url', $version )
            ? $version['url']
            : ( $version['source_url'] ?? $version['source_value'] ?? '' );
        return self::absolute_http_url( $source );
    }

    private static function normalize_authors( $authors ) {
        if ( is_scalar( $authors ) ) $authors = [ $authors ];
        $authors = self::normalize_list( $authors );
        if ( null === $authors ) return [];
        $normalized = [];
        foreach ( $authors as $author ) {
            if ( is_scalar( $author ) ) {
                $name = self::text( $author );
                if ( '' !== $name ) $normalized[] = [ 'name' => $name ];
                continue;
            }
            if ( ! is_array( $author ) ) continue;
            $name = self::text( $author['name'] ?? $author['display_name'] ?? $author['title'] ?? '' );
            if ( '' === $name ) continue;
            $row = [ 'name' => $name ];
            $id = self::positive_id( $author['id'] ?? 0 );
            if ( $id > 0 ) $row['id'] = $id;
            $permalink = self::local_permalink( $author['permalink'] ?? '' );
            if ( '' !== $permalink ) $row['permalink'] = $permalink;
            $normalized[] = $row;
        }
        return $normalized;
    }

    private static function is_public( array $record ) {
        // Every current public Library collection/item response carries an
        // explicit visibility value. Missing it means the contract is not the
        // one this projection was built to consume, so fail closed.
        if ( ! array_key_exists( 'visibility', $record ) || 'public' !== self::lower( $record['visibility'] ) ) return false;
        foreach ( [ 'is_unlisted', 'unlisted', 'is_hidden', 'hidden', 'is_private', 'private' ] as $field ) {
            if ( array_key_exists( $field, $record ) && self::strict_true( $record[ $field ] ) ) return false;
        }
        foreach ( [ 'is_public', 'public', 'discoverable', 'is_discoverable' ] as $field ) {
            if ( array_key_exists( $field, $record ) && ! self::strict_true( $record[ $field ] ) ) return false;
        }
        foreach ( [ 'visibility', 'visibility_status', 'discoverability' ] as $field ) {
            if ( array_key_exists( $field, $record ) && ! in_array( self::lower( $record[ $field ] ), [ 'public', 'discoverable', 'visible', 'published' ], true ) ) return false;
        }
        if ( array_key_exists( 'status', $record ) && ! in_array( self::lower( $record['status'] ), [ 'publish', 'published' ], true ) ) return false;
        return true;
    }

    private static function empty_projection( $enabled, $status ) {
        return [ 'enabled' => (bool) $enabled, 'status' => $status, 'root' => null, 'providers' => [], 'provider_count' => 0, 'item_count' => 0 ];
    }

    private static function enabled() { return function_exists( 'get_option' ) && get_option( 'iarf_lms_partner_learning_enabled', '0' ) === '1'; }
    private static function collection_id() { return function_exists( 'get_option' ) ? self::positive_id( get_option( 'iarf_lms_partner_learning_collection_id', 0 ) ) : 0; }
    private static function transient_key( $id ) { return 'iarf_lms_partner_learning_' . (int) $id . '_v1'; }
    private static function positive_id( $value ) { return ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^\d+$/', trim( $value ) ) ) ) && (int) $value > 0 ? (int) $value : 0; }
    private static function text( $value ) { return is_scalar( $value ) ? trim( (string) $value ) : ''; }
    private static function lower( $value ) { $value = self::text( $value ); return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value ); }
    private static function strict_true( $value ) { return $value === true || $value === 1 || $value === '1' || $value === 'true'; }
    private static function normalize_value( $value ) { if ( is_object( $value ) ) $value = get_object_vars( $value ); if ( is_array( $value ) ) foreach ( $value as $key => $child ) $value[ $key ] = self::normalize_value( $child ); return $value; }
    private static function normalize_list( $value ) { $value = self::normalize_value( $value ); return is_array( $value ) && array_is_list( $value ) ? $value : null; }
    private static function item_type_slug( array $item ) {
        $direct = self::lower( $item['type_slug'] ?? '' );
        if ( '' !== $direct ) return $direct;
        $types = self::normalize_list( $item['terms']['type'] ?? null );
        if ( null === $types ) return '';
        foreach ( $types as $type ) {
            if ( is_array( $type ) && '' !== self::lower( $type['slug'] ?? '' ) ) return self::lower( $type['slug'] );
        }
        return '';
    }
    private static function absolute_http_url( $value ) {
        $value = self::text( $value );
        // Browsers normalize backslashes and control characters differently
        // from PHP. Match the Library handoff's conservative URL boundary.
        if ( '' === $value || false !== strpos( $value, '\\' ) || preg_match( '/[\s\x00-\x1f\x7f]/', $value ) ) return '';
        $parts = false !== filter_var( $value, FILTER_VALIDATE_URL ) ? parse_url( $value ) : false;
        return is_array( $parts )
            && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            && ! empty( $parts['host'] ) && empty( $parts['user'] ) && empty( $parts['pass'] ) ? $value : '';
    }
    private static function local_permalink( $value ) {
        $url = self::absolute_http_url( $value );
        if ( '' === $url || ! function_exists( 'home_url' ) ) return '';
        $local = parse_url( home_url( '/' ) );
        $candidate = parse_url( $url );
        if ( ! is_array( $local ) || ! is_array( $candidate ) ) return '';
        $local_port = (int) ( $local['port'] ?? ( ( $local['scheme'] ?? '' ) === 'https' ? 443 : 80 ) );
        $candidate_port = (int) ( $candidate['port'] ?? ( ( $candidate['scheme'] ?? '' ) === 'https' ? 443 : 80 ) );
        if ( strtolower( (string) ( $local['scheme'] ?? '' ) ) !== strtolower( (string) ( $candidate['scheme'] ?? '' ) ) || strtolower( (string) ( $local['host'] ?? '' ) ) !== strtolower( (string) ( $candidate['host'] ?? '' ) ) || $local_port !== $candidate_port || ! empty( $candidate['query'] ) || ! empty( $candidate['fragment'] ) ) return '';
        return $url;
    }
    private static function sort_by_title_and_id( array &$rows ) {
        $collator = null;
        try {
            if ( class_exists( 'Collator' ) ) $collator = new Collator( 'root' );
        } catch ( Throwable $error ) {
            $collator = null;
        }
        if ( $collator ) {
            try {
                $collator->setStrength( Collator::PRIMARY );
            } catch ( Throwable $error ) {
                $collator = null;
            }
        }
        usort( $rows, static function( $left, $right ) use ( $collator ) {
            $left_title = self::lower( $left['title'] ?? '' );
            $right_title = self::lower( $right['title'] ?? '' );
            $compare = $collator ? $collator->compare( $left_title, $right_title ) : strnatcasecmp( $left_title, $right_title );
            return 0 !== $compare ? $compare : ( (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 ) );
        } );
    }
}
