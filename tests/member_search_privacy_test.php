<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['member_search_filters'] = [];

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
    $GLOBALS['member_search_filters'][ $hook ][ $priority ][] = $callback;
    return true;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
    return add_filter( $hook, $callback, $priority, $accepted_args );
}
function remove_filter( $hook, $callback, $priority = 10 ): bool {
    $kept = array_filter(
        $GLOBALS['member_search_filters'][ $hook ][ $priority ] ?? [],
        static fn( $registered ) => $registered !== $callback
    );
    $GLOBALS['member_search_filters'][ $hook ][ $priority ] = array_values( $kept );
    return true;
}
function member_search_run( string $hook, ...$args ): mixed {
    $value = $args[0] ?? null;
    $callbacks = $GLOBALS['member_search_filters'][ $hook ] ?? [];
    ksort( $callbacks );
    foreach ( array_merge( ...array_values( $callbacks ) ) as $callback ) {
        $value = $callback( $value, ...array_slice( $args, 1 ) );
    }
    return $value;
}
function wp_kses_normalize_entities( $text ): string { return (string) $text; }
function wp_unslash( $value ) { return stripslashes( $value ); }

/** Stands in for BuddyPress's own callback, which matches every profile value. */
function bp_xprofile_bp_user_query_search( $sql, $query ): array {
    $GLOBALS['wpdb']->queries[] = 'SELECT user_id FROM wp_bp_xprofile_data WHERE value LIKE ' . $query->query_vars['search_terms'];
    $sql['where']['search'] = "( u.user_id IN (666) OR {$sql['where']['search']} )";
    return $sql;
}

final class MemberSearchWpdb {
    public string $users = 'wp_users';
    public string $last_error = '';
    public array $queries = [];
    /** @var array<int, string> */
    public array $names = [ 3 => 'Ada Lovelace', 5 => 'Lovell Adair', 8 => '50% Ada_x', 9 => "Mary O'Brien" ];

    public function esc_like( $text ): string { return addcslashes( (string) $text, '_%\\' ); }
    public function prepare( $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = preg_replace_callback( '/%s/', static fn() => "'" . $arg . "'", (string) $query, 1 );
        }
        return (string) $query;
    }
    public function get_col( $query ): array {
        $this->queries[] = (string) $query;
        preg_match_all( "/display_name LIKE '(.*?)'(?= OR|$)/", (string) $query, $found );
        $ids = [];
        foreach ( $this->names as $id => $name ) {
            foreach ( $found[1] as $pattern ) {
                $regex = '';
                foreach ( preg_split( '/(\\\\.|%)/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE ) as $piece ) {
                    $regex .= '%' === $piece ? '.*' : preg_quote( str_starts_with( $piece, '\\' ) ? substr( $piece, 1 ) : $piece, '/' );
                }
                if ( preg_match( '/\A' . $regex . '\z/i', $name ) ) $ids[ $id ] = (string) $id;
            }
        }
        return array_values( $ids );
    }
}

function member_search_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Member search privacy test failed: {$message}\n" );
        exit( 1 );
    }
}
function member_search_where( string $term, string $wildcard = 'both', string $uid = 'user_id' ): string {
    $query = (object) [ 'query_vars' => [ 'search_terms' => $term, 'search_wildcard' => $wildcard ], 'uid_name' => $uid ];
    $sql = [ 'where' => [ 'search' => "u.{$uid} IN (1)" ] ];
    return member_search_run( 'bp_user_query_uid_clauses', $sql, $query )['where']['search'];
}

$wpdb = new MemberSearchWpdb();
$GLOBALS['wpdb'] = $wpdb;

// BuddyPress registers its search while loading, before bp_init.
add_filter( 'bp_user_query_uid_clauses', 'bp_xprofile_bp_user_query_search', 10, 2 );
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-identity-search.php';
IARF_Member_Identity_Search::register_hooks();
member_search_run( 'bp_init' );

$by_phone = member_search_where( '+4860' );
member_search_assert( $by_phone === 'u.user_id IN (1)', 'a search for a phone number found somebody by a profile value' );
member_search_assert( ! str_contains( implode( ' ', $wpdb->queries ), 'xprofile' ), 'member search still reads profile values' );

member_search_assert( member_search_where( 'love' ) === '( u.user_id IN (1) OR u.user_id IN (3,5) )', 'a name is no longer found anywhere in the display name' );
member_search_assert( member_search_where( 'love', 'right' ) === '( u.user_id IN (1) OR u.user_id IN (3,5) )', 'suggestions no longer find the start of a first or last name' );
member_search_assert( member_search_where( 'lace', 'right' ) === 'u.user_id IN (1)', 'suggestions match the middle of a name' );
member_search_assert( member_search_where( 'adair', 'left' ) === '( u.user_id IN (1) OR u.user_id IN (5) )', 'a search for the end of a name changed' );
member_search_assert( member_search_where( 'love', 'both', 'ID' ) === '( u.ID IN (1) OR u.ID IN (3,5) )', 'the user column of the query was not respected' );
member_search_assert( member_search_where( '%' ) === '( u.user_id IN (1) OR u.user_id IN (8) )', 'a wildcard in the search was not escaped' );

member_search_assert( member_search_where( "O\\'Br", 'right' ) === '( u.user_id IN (1) OR u.user_id IN (9) )', 'a slashed apostrophe from admin-ajax hid a name' );

$without_search = [ 'where' => [ 'status' => 'x' ] ];
$query = (object) [ 'query_vars' => [ 'search_terms' => false ], 'uid_name' => 'user_id' ];
member_search_assert( member_search_run( 'bp_user_query_uid_clauses', $without_search, $query ) === $without_search, 'a query without a search was changed' );

echo "Member search privacy test passed.\n";
