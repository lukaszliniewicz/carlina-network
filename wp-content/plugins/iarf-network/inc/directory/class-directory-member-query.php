<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/services/class-member-identity-search.php';
require_once dirname( __DIR__ ) . '/services/class-member-query-privacy-service.php';
require_once __DIR__ . '/class-directory-answer-match.php';

/** Chooses a directory page with one lean BuddyPress member query. */
final class IARF_Directory_Member_Query {
    /** @var list<array{field:int,values:list<string>}> */
    private array $multi_filters = [];

    /**
     * Return the member query arguments and totals contract used before execution.
     *
     * @return array|WP_Error
     */
    public function arguments( array $params, array $query ): array|WP_Error {
        $this->multi_filters = [];
        if (
            ! class_exists( 'BP_User_Query' )
            || ! class_exists( 'IARF_Member_Query_Privacy_Service' )
            || ! class_exists( 'WP_REST_Request' )
            || ! function_exists( 'bp_core_get_status_sql' )
            || ! function_exists( 'add_filter' )
            || ! function_exists( 'remove_filter' )
        ) return $this->unavailable();
        try {
            $search = $params['search'] ?? '';
            if ( ! is_string( $search ) ) return $this->unavailable();
            $search = trim( $search );
            $identity_ids = null;
            if ( '' !== $search ) {
                $identity_result = IARF_Member_Identity_Search::ids( $search );
                if ( is_wp_error( $identity_result ) ) return $identity_result;
                $identity_ids = $identity_result;
            }
            $database = $GLOBALS['wpdb'] ?? null;
            if (
                ! is_object( $database )
                || ! property_exists( $database, 'users' )
                || ! is_string( $database->users )
                || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $database->users )
                || $this->database_has_error( $database )
            ) return $this->unavailable();

            $args = [
                // BuddyPress finds "active" and "newest" people through their last visit, so it leaves out
                // everybody who has never signed in. Without a type it starts from all accounts.
                'type' => 'alphabetical' === ( $params['type'] ?? '' ) ? 'alphabetical' : '',
                'user_id' => null,
                'user_ids' => false,
                'xprofile_query' => [] === $query ? false : $query,
                'include' => false,
                'exclude' => false,
                'populate_extras' => false,
                'member_type' => (string) ( $params['member_type'] ?? '' ),
                'search_terms' => false,
                'per_page' => (int) ( $params['per_page'] ?? 20 ),
                'page' => (int) ( $params['page'] ?? 1 ),
            ];
            $request = new WP_REST_Request( 'GET', '/iarf/v1/directory/members' );
            $privacy = IARF_Member_Query_Privacy_Service::instance();
            $args = $privacy->filter_member_query_args( $args, $request );
            // The privacy service lets in nobody when it cannot tell whom to leave out.
            if ( ! is_array( $args ) || [ 0 ] === ( $args['include'] ?? null ) ) return $this->unavailable();
            if ( false === ( $args['exclude'] ?? false ) ) $args['exclude'] = [];
            if ( null !== $identity_ids ) $args = IARF_Member_Identity_Search::constrain( $args, $identity_ids );
            if ( is_array( $args['xprofile_query'] ?? null ) ) {
                $native_query = $this->separate_multi( $args['xprofile_query'] );
                $has_clauses = [] !== array_diff_key( $native_query, [ 'relation' => true ] );
                $args['xprofile_query'] = $has_clauses ? $native_query : false;
            }
            return $args;
        } catch ( Throwable $error ) {
            return $this->unavailable();
        }
    }

    /** @return array<int|string,mixed> */
    private function separate_multi( array $query ): array {
        $out = [];
        foreach ( $query as $key => $clause ) {
            if ( 'relation' === $key ) { $out[ $key ] = $clause; continue; }
            if ( is_array( $clause ) && array_key_exists( 'field', $clause ) ) {
                if ( 'LIKE' === ( $clause['compare'] ?? null ) ) {
                    $field = (int) $clause['field'];
                    $values = array_values( array_filter( (array) ( $clause['value'] ?? [] ), static fn( $value ): bool => is_string( $value ) && '' !== $value ) );
                    // Leaving a condition out would show more people than were asked for.
                    if ( $field < 1 || [] === $values ) throw new RuntimeException( 'Multiple-choice filter is unavailable.' );
                    $this->multi_filters[] = [ 'field' => $field, 'values' => $values ];
                    continue;
                }
                $out[] = $clause;
                continue;
            }
            if ( is_array( $clause ) ) {
                $nested = $this->separate_multi( $clause );
                if ( [] !== array_diff_key( $nested, [ 'relation' => true ] ) ) $out[] = $nested;
                continue;
            }
            $out[ $key ] = $clause;
        }
        return $out;
    }

    /** @return array|WP_Error */
    public function members( array $params, array $query ): array|WP_Error {
        $args = $this->arguments( $params, $query );
        if ( is_wp_error( $args ) ) return $args;
        try {
            $database = $GLOBALS['wpdb'];
            $users_table = $database->users;
            $status_sql = bp_core_get_status_sql( 'u.' );
            if ( ! is_string( $status_sql ) || '' === trim( $status_sql ) ) return $this->unavailable();
            $multi_filters = $this->multi_filters;
            $order = $this->order( (string) ( $params['type'] ?? '' ) );
            $target = null;
            $applied = false;
            $arm = static function ( $candidate ) use ( &$target ) {
                if ( null === $target ) $target = $candidate;
                return $candidate;
            };
            $constrain = static function ( $sql, $user_query ) use ( &$target, &$applied, $status_sql, $users_table, $multi_filters, $order ) {
                if ( null === $target ) $target = $user_query;
                if ( $user_query !== $target ) return $sql;
                if ( ! is_array( $sql ) || ! isset( $sql['where'] ) || ! is_array( $sql['where'] ) ) {
                    throw new RuntimeException( 'Member query clauses are unavailable.' );
                }
                $sql['where'][] = "u.{$user_query->uid_name} IN (SELECT u.ID FROM {$users_table} u WHERE {$status_sql})";
                array_push( $sql['where'], ...self::multi_choice_clauses( $multi_filters, $user_query->uid_name ) );
                // Two people with one name keep their places from page to page.
                $order ??= [ 'orderby' => "{$sql['orderby']} {$sql['order']}, u.{$user_query->uid_name}", 'order' => 'ASC' ];
                $sql = array_merge( $sql, $order );
                $applied = true;
                return $sql;
            };
            // Each query forgets the error of the one before, so the list and the count are looked at one by one.
            $failed = false;
            $after_list = function ( $sql, $user_query ) use ( &$target, &$failed, $database ) {
                if ( $user_query === $target && $this->database_has_error( $database ) ) $failed = true;
                return $sql;
            };
            $after_count = function ( $args, $user_query ) use ( &$target, &$failed, $database ) {
                if ( $user_query !== $target ) return $args;
                if ( $this->database_has_error( $database ) ) $failed = true;
                return [ 'cache_results' => false ] + $args;
            };
            add_filter( 'bp_found_user_query', $after_list, 10, 2 );
            add_filter( 'bp_wp_user_query_args', $after_count, 10, 2 );
            add_filter( 'bp_pre_user_query_construct', $arm, PHP_INT_MIN, 1 );
            add_filter( 'bp_user_query_uid_clauses', $constrain, 10, 2 );
            try {
                $member_query = new BP_User_Query( $args );
            } finally {
                remove_filter( 'bp_pre_user_query_construct', $arm, PHP_INT_MIN );
                remove_filter( 'bp_user_query_uid_clauses', $constrain, 10 );
                remove_filter( 'bp_found_user_query', $after_list, 10 );
                remove_filter( 'bp_wp_user_query_args', $after_count, 10 );
            }
            if ( ! $applied || $failed || $this->database_has_error( $database ) ) return $this->unavailable();
            $per_page = (int) $args['per_page'];
            $total = max( 0, (int) $member_query->total_users );
            $total_pages = $total > 0 && $per_page > 0 ? (int) ceil( $total / $per_page ) : 0;
            $results = array_values( (array) $member_query->results );
            $ids = [];
            foreach ( $results as $row ) {
                $id = (int) ( $row->ID ?? 0 );
                if ( $id < 1 ) return $this->unavailable();
                $ids[] = $id;
            }
            if ( [] !== $ids ) {
                cache_users( $ids );
                if ( class_exists( 'IARF_User_Avatar_Media_Service' ) ) {
                    IARF_User_Avatar_Media_Service::prime_user_avatars( $ids, [ 'full', 'thumb' ] );
                }
            }
            $types = self::prefetch_member_types( $ids );
            $labels = self::member_type_objects();
            $items = [];
            foreach ( $results as $row ) {
                $id = (int) $row->ID;
                $user = get_userdata( $id );
                if ( ! is_object( $user ) || '' === (string) $user->user_nicename ) return $this->unavailable();
                $member_types = $types[ $id ] ?? [];
                $display = [];
                foreach ( $member_types as $slug ) {
                    $object = $labels[ $slug ] ?? null;
                    if ( is_object( $object ) && ! empty( $object->show_label ) ) {
                        $singular = $object->labels['singular_name'] ?? null;
                        if ( ! is_string( $singular ) || '' === $singular ) $singular = $object->labels['name'] ?? $slug;
                        $display[] = (string) $singular;
                    }
                }
                $item = [
                    'id' => $id,
                    'name' => (string) ( $user->display_name ?? '' ),
                    'slug' => $user->user_nicename,
                    'mention_name' => function_exists( 'bp_activity_get_user_mentionname' )
                        ? (string) bp_activity_get_user_mentionname( $id )
                        : (string) $user->user_nicename,
                    'member_types' => $member_types,
                    'member_types_display' => $display,
                ];
                $this->add_avatar( $item, $id );
                $items[] = $item;
            }
            return [ 'items' => $items, 'total' => $total, 'total_pages' => $total_pages ];
        } catch ( Throwable $error ) {
            return $this->unavailable();
        }
    }

    /** @param list<array{field:int,values:list<string>}> $filters @return list<string> One condition for each filter. */
    private static function multi_choice_clauses( array $filters, string $uid_name ): array {
        if ( [] === $filters ) return [];
        $database = $GLOBALS['wpdb'];
        $table = buddypress()->profile->table_name_data ?? null;
        if ( ! is_string( $table ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $table ) ) throw new RuntimeException( 'Profile data table is unavailable.' );
        $clauses = [];
        foreach ( $filters as $filter ) {
            $patterns = [];
            foreach ( $filter['values'] as $answer ) array_push( $patterns, ...IARF_Directory_Answer_Match::patterns( $answer, $database ) );
            $clauses[] = $database->prepare(
                "EXISTS (SELECT 1 FROM {$table} m WHERE m.user_id = u.{$uid_name} AND m.field_id = %d AND (" . implode( ' OR ', array_fill( 0, count( $patterns ), 'm.value LIKE %s' ) ) . '))',
                $filter['field'],
                ...$patterns
            );
        }
        return $clauses;
    }

    /** @return array{orderby:string,order:string}|null Null where BuddyPress's own order serves. */
    private function order( string $type ): ?array {
        if ( 'newest' === $type ) return [ 'orderby' => 'ORDER BY u.ID', 'order' => 'DESC' ];
        if ( 'active' !== $type ) return null;
        $members = buddypress()->members;
        $visits  = $members->table_name_last_activity ?? null;
        if ( ! is_string( $visits ) || 1 !== preg_match( '/\A[A-Za-z0-9_]+\z/D', $visits ) ) throw new RuntimeException( 'Last visits are unavailable.' );
        // Nobody's visit is NULL, which a descending order puts last.
        $last_visit = $GLOBALS['wpdb']->prepare(
            "( SELECT MAX(v.date_recorded) FROM {$visits} v WHERE v.user_id = u.ID AND v.component = %s AND v.type = 'last_activity' )",
            (string) $members->id
        );
        return [ 'orderby' => "ORDER BY {$last_visit} DESC, u.ID", 'order' => 'DESC' ];
    }

    /**
     * Prime BuddyPress member-type caches for a batch of owners.
     *
     * @param int[] $member_ids
     * @return array<int, string[]>
     */
    public static function prefetch_member_types( array $member_ids ): array {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $member_ids ) ) ) );
        $types = [];
        if ( [] === $ids || ! function_exists( 'bp_get_member_type' ) ) return array_fill_keys( $ids, [] );
        $uncached = [];
        foreach ( $ids as $id ) {
            $cached = function_exists( 'wp_cache_get' ) ? wp_cache_get( $id, 'bp_member_member_type' ) : false;
            if ( false === $cached ) $uncached[] = $id;
            else $types[ $id ] = is_array( $cached ) ? array_values( $cached ) : [];
        }
        if ( [] !== $uncached ) {
            $terms = null;
            if ( function_exists( 'bp_get_object_terms' ) && function_exists( 'bp_get_member_type_tax_name' ) ) {
                try {
                    $terms = bp_get_object_terms( $uncached, bp_get_member_type_tax_name(), [ 'fields' => 'all_with_object_id' ] );
                } catch ( Throwable $error ) {
                    $terms = null;
                }
            }
            // A failed lookup is not remembered as "no member type".
            $found = is_array( $terms );
            if ( ! $found ) $terms = [];
            $keyed = [];
            foreach ( $terms as $term ) {
                if ( ! is_object( $term ) || ! isset( $term->object_id, $term->name ) ) continue;
                $owner = (int) $term->object_id;
                if ( in_array( $owner, $uncached, true ) && is_string( $term->name ) && '' !== $term->name ) $keyed[ $owner ][] = $term->name;
            }
            foreach ( $uncached as $id ) {
                $value = $keyed[ $id ] ?? '';
                if ( $found && function_exists( 'wp_cache_set' ) ) wp_cache_set( $id, $value, 'bp_member_member_type' );
                $types[ $id ] = is_array( $value ) ? $value : [];
            }
        }
        foreach ( $ids as $id ) {
            $types[ $id ] ??= [];
            $actual = bp_get_member_type( $id, false );
            $types[ $id ] = is_array( $actual ) ? array_values( array_filter( $actual, 'is_string' ) ) : [];
        }
        return $types;
    }

    /** @return array<string, object> */
    private static function member_type_objects(): array {
        if ( ! function_exists( 'bp_get_member_types' ) ) return [];
        try {
            $objects = bp_get_member_types( [], 'objects' );
        } catch ( Throwable $error ) {
            return [];
        }
        return is_array( $objects ) ? $objects : [];
    }

    private function add_avatar( array &$item, int $user_id ): void {
        $item['avatar_urls'] = [];
        if ( function_exists( 'bp_get_user_has_avatar' ) && ! bp_get_user_has_avatar( $user_id ) ) {
            return;
        }
        $bp = function_exists( 'buddypress' ) ? buddypress() : null;
        $show = is_object( $bp ) && isset( $bp->avatar->show_avatars ) && $bp->avatar->show_avatars;
        if ( $show && function_exists( 'bp_core_fetch_avatar' ) ) {
            $item['avatar_urls'] = [
                'full' => bp_core_fetch_avatar( [ 'item_id' => $user_id, 'html' => false, 'type' => 'full' ] ),
                'thumb' => bp_core_fetch_avatar( [ 'item_id' => $user_id, 'html' => false, 'type' => 'thumb' ] ),
            ];
        }
    }

    /** @phpstan-impure Reads mutable wpdb error state on each call. */
    private function database_has_error( $database ): bool {
        if ( ! is_object( $database ) || ! property_exists( $database, 'last_error' ) ) return true;
        $last_error = $database->last_error;
        return ! is_string( $last_error ) || '' !== $last_error;
    }

    private function unavailable(): WP_Error {
        return new WP_Error( 'directory_read_unavailable', 'Directory member data is unavailable.', [ 'status' => 503 ] );
    }
}
