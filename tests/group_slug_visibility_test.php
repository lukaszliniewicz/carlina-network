<?php

declare(strict_types=1);

// Runs the real class and the real route filter over a small stand-in for BuddyPress's group query.
define( 'ABSPATH', __DIR__ );

$filters = [];
$groups = [
    1 => (object) [ 'slug' => 'open', 'status' => 'public', 'is_visible' => true ],
    2 => (object) [ 'slug' => 'mine', 'status' => 'hidden', 'is_visible' => true ],
    3 => (object) [ 'slug' => 'theirs', 'status' => 'hidden', 'is_visible' => false ],
];

function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['filters'][ $hook ][] = $callback; }
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void { add_filter( $hook, $callback, $priority, $args ); }
function remove_filter( string $hook, callable $callback ): void {
    $GLOBALS['filters'][ $hook ] = array_values( array_filter( $GLOBALS['filters'][ $hook ] ?? [], static fn( $known ): bool => $known !== $callback ) );
}
function apply_filters( string $hook, $value, ...$rest ) {
    foreach ( $GLOBALS['filters'][ $hook ] ?? [] as $callback ) $value = $callback( $value, ...$rest );
    return $value;
}
function wp_parse_list( $list ): array { return is_array( $list ) ? $list : preg_split( '/[\s,]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY ); }
function groups_get_id( string $slug ): int {
    foreach ( $GLOBALS['groups'] as $id => $group ) if ( $group->slug === $slug ) return $id;
    return 0;
}
function groups_get_group( int $id ): object { return $GLOBALS['groups'][ $id ]; }

final class Group_Slug_Request {
    public function __construct( private $slug ) {}
    public function get_param( string $name ) { return 'slug' === $name ? $this->slug : null; }
}

/** The part of BuddyPress that matters: 14.5.7 excludes hidden groups after its route filter, 14.5.0 does not. */
function query_groups( $slug, bool $excludes_hidden ): array {
    $args = apply_filters( 'bp_rest_groups_get_items_query_args', [ 'show_hidden' => false ], new Group_Slug_Request( $slug ) );
    if ( $excludes_hidden ) {
        $args['show_hidden'] = false;
        $args['status__not_in'] = [ 'hidden' ];
    }
    return run_group_query( $args );
}
function run_group_query( array $args ): array {
    $args = apply_filters( 'bp_before_groups_get_groups_parse_args', $args );
    $found = [];
    foreach ( $GLOBALS['groups'] as $group ) {
        if ( ! empty( $args['slug'] ) && ! in_array( $group->slug, (array) $args['slug'], true ) ) continue;
        if ( in_array( $group->status, (array) ( $args['status__not_in'] ?? [] ), true ) ) continue;
        if ( 'hidden' === $group->status && empty( $args['show_hidden'] ) ) continue;
        $found[] = $group->slug;
    }
    return $found;
}
function check( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Group slug visibility failed: {$message}\n" ); exit( 1 ); }
    $GLOBALS['checks'] = ( $GLOBALS['checks'] ?? 0 ) + 1;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/types-manager.php';

foreach ( [ '14.5.0' => false, '14.5.7' => true ] as $version => $excludes_hidden ) {
    check( [ 'mine' ] === query_groups( 'mine', $excludes_hidden ), "a member opens their hidden group ({$version})" );
    check( [] === query_groups( 'theirs', $excludes_hidden ), "a hidden group stays unknown to others ({$version})" );
    check( [ 'open' ] === query_groups( 'open', $excludes_hidden ), "a public group opens ({$version})" );
    check( [ 'open' ] === query_groups( [ 'open', 'theirs' ], $excludes_hidden ), "a mixed request does not reveal a hidden group ({$version})" );
    check( [ 'open' ] === query_groups( [ 'mine', 'open', 'theirs' ], $excludes_hidden ), "one unknown hidden group withdraws the exception ({$version})" );
    check( [ 'open' ] === query_groups( '', $excludes_hidden ), "the directory lists no hidden group ({$version})" );
}

// The exception belongs to one query and does not wait for a later one.
apply_filters( 'bp_rest_groups_get_items_query_args', [], new Group_Slug_Request( 'mine' ) );
check( [ 'open' ] === run_group_query( [ 'status__not_in' => [ 'hidden' ] ] ), 'another query is untouched' );
check( [ 'mine' ] === run_group_query( [ 'slug' => [ 'mine' ], 'status__not_in' => [ 'hidden' ] ] ), 'the prepared query is admitted' );
check( [] === run_group_query( [ 'slug' => [ 'mine' ], 'status__not_in' => [ 'hidden' ] ] ), 'the exception is spent' );

// An archived group opens by its address; the lists keep leaving archived groups out.
$by_address = apply_filters( 'bp_rest_groups_get_items_query_args', [ 'show_hidden' => false ], new Group_Slug_Request( 'open' ) );
check( ! in_array( 'archived', (array) ( $by_address['group_type__not_in'] ?? [] ), true ), 'an archived group opens by its address' );
$listed = apply_filters( 'bp_rest_groups_get_items_query_args', [ 'show_hidden' => false ], new Group_Slug_Request( '' ) );
check( in_array( 'archived', (array) ( $listed['group_type__not_in'] ?? [] ), true ), 'the lists leave archived groups out' );

echo "Group slug visibility passed ({$GLOBALS['checks']} checks).\n";
