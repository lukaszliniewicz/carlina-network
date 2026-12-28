<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Search BuddyPress users by public identity fields before member pagination. */
final class IARF_Member_Identity_Search {
    private const MAX_RESULTS = 10000;

    public static function register_hooks(): void {
        add_action( 'bp_init', [ self::class, 'limit_native_search_to_names' ] );
    }

    /**
     * BuddyPress's own member searches (group members, suggestions) match every
     * profile value and ignore who may see it, so part of a hidden phone number
     * finds its owner. Search names instead.
     */
    public static function limit_native_search_to_names(): void {
        remove_filter( 'bp_user_query_uid_clauses', 'bp_xprofile_bp_user_query_search', 10 );
        add_filter( 'bp_user_query_uid_clauses', [ self::class, 'match_display_names' ], 10, 2 );
    }

    /** Add display names to BuddyPress's search, which covers logins and slugs only. */
    public static function match_display_names( array $sql, object $query ): array {
        $search = $query->query_vars['search_terms'] ?? false;
        if ( ! is_scalar( $search ) || empty( $search ) || empty( $sql['where']['search'] ) ) return $sql;

        $database = $GLOBALS['wpdb'];
        $term = $database->esc_like( wp_kses_normalize_entities( wp_unslash( (string) $search ) ) );
        $patterns = match ( $query->query_vars['search_wildcard'] ?? 'both' ) {
            'left'  => [ '%' . $term, '%' . $term . ' %' ],
            'right' => [ $term . '%', '% ' . $term . '%' ],
            default => [ '%' . $term . '%', '%' . $term . '%' ],
        };
        $ids = $database->get_col( $database->prepare(
            "SELECT ID FROM {$database->users} WHERE display_name LIKE %s OR display_name LIKE %s",
            ...$patterns
        ) );
        if ( $ids ) {
            $matches = implode( ',', array_map( 'intval', $ids ) );
            $sql['where']['search'] = "( {$sql['where']['search']} OR u.{$query->uid_name} IN ({$matches}) )";
        }
        return $sql;
    }

    /**
     * Return IDs matching a public identity term, or fail closed when the native query is unavailable.
     *
     * @return array|WP_Error
     */
    public static function ids( string $search ): array|WP_Error {
        $term = trim( $search );
        if ( '' === $term ) return [];

        $database = $GLOBALS['wpdb'] ?? null;
        try {
            if ( self::database_has_error( $database ) || ! class_exists( 'WP_User_Query' ) ) return self::unavailable();

            $query = new WP_User_Query( [
                'search'         => '*' . $term . '*',
                'search_columns' => [ 'display_name', 'user_login', 'user_nicename' ],
                'fields'         => 'ID',
                'number'         => self::MAX_RESULTS + 1,
                'count_total'    => false,
                'cache_results'  => false,
                'orderby'        => 'ID',
                'order'          => 'ASC',
            ] );
            $results = self::query_results( $query );
            if ( self::database_has_error( $database ) || ! is_array( $results ) || ! array_is_list( $results ) || count( $results ) > self::MAX_RESULTS ) return self::unavailable();

            $ids = [];
            foreach ( $results as $result ) {
                $id = self::positive_id( $result );
                if ( null === $id ) return self::unavailable();
                $ids[] = $id;
            }
            return array_values( array_unique( $ids ) );
        } catch ( Throwable $error ) {
            return self::unavailable();
        }
    }

    /** Narrow an existing BuddyPress include list without widening prior constraints. */
    public static function constrain( array $args, array $ids ): array {
        if ( ! array_is_list( $ids ) || count( $ids ) > self::MAX_RESULTS ) {
            $args['include'] = [ 0 ];
            return $args;
        }

        $matched_ids = [];
        foreach ( $ids as $id ) {
            $id = self::positive_id( $id );
            if ( null === $id ) {
                $args['include'] = [ 0 ];
                return $args;
            }
            $matched_ids[] = $id;
        }
        $matched_ids = array_values( array_unique( $matched_ids ) );
        if ( [] === $matched_ids ) {
            $args['include'] = [ 0 ];
            return $args;
        }

        $existing_include = array_key_exists( 'include', $args ) ? $args['include'] : null;
        if ( false === $existing_include || null === $existing_include ) {
            $args['include'] = $matched_ids;
            return $args;
        }
        if ( [ 0 ] === $existing_include ) {
            $args['include'] = [ 0 ];
            return $args;
        }
        if ( ! is_array( $existing_include ) || ! array_is_list( $existing_include ) ) {
            $args['include'] = [ 0 ];
            return $args;
        }

        $intersection = [];
        foreach ( $existing_include as $existing_id ) {
            $existing_id = self::positive_id( $existing_id );
            if ( null === $existing_id ) {
                $args['include'] = [ 0 ];
                return $args;
            }
            if ( in_array( $existing_id, $matched_ids, true ) ) $intersection[] = $existing_id;
        }
        $intersection = array_values( array_unique( $intersection ) );
        $args['include'] = [] !== $intersection ? $intersection : [ 0 ];
        return $args;
    }

    /** Keep the external query result mixed until its runtime shape is validated. */
    private static function query_results( $query ): mixed {
        if ( ! is_object( $query ) || ! method_exists( $query, 'get_results' ) ) return null;
        return $query->get_results();
    }

    /** @phpstan-impure Reads mutable wpdb error state on each call. */
    private static function database_has_error( $database ): bool {
        if ( ! is_object( $database ) || ! property_exists( $database, 'last_error' ) ) return true;
        $last_error = $database->last_error;
        return ! is_string( $last_error ) || '' !== $last_error;
    }

    private static function positive_id( $value ): ?int {
        if ( is_string( $value ) && 1 === preg_match( '/\A[0-9]+\z/D', $value ) ) {
            $value = ltrim( $value, '0' );
            if ( '' === $value ) return null;
            $maximum = (string) PHP_INT_MAX;
            if ( strlen( $value ) > strlen( $maximum ) || ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 ) ) return null;
            $value = (int) $value;
        }
        return is_int( $value ) && $value > 0 ? $value : null;
    }

    private static function unavailable(): WP_Error {
        return new WP_Error( 'member_identity_search_unavailable', 'Member identity search is unavailable.', [ 'status' => 503 ] );
    }
}
