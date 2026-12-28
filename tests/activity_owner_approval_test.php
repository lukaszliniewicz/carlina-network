<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['activity_approval_current_user'] = 7;
$GLOBALS['activity_approval_blog_id'] = 1;
$GLOBALS['activity_approval_options'] = [ 'iarf_registration_approval_cutoff_v1' => '2026-10-12 18:00:00' ];
$GLOBALS['activity_approval_user_meta'] = [
    7  => [ 'iarf_approval_status' => 'approved' ],
    8  => [ 'iarf_approval_status' => 'pending' ],
    9  => [ 'iarf_approval_status' => 'suspended' ],
    10 => [ 'iarf_approval_status' => 'pending' ],
    13 => [ 'iarf_approval_status' => 'approved' ],
];
$GLOBALS['activity_approval_users'] = [
    7  => (object) [ 'ID' => 7, 'user_registered' => '2020-01-01 00:00:00' ],
    8  => (object) [ 'ID' => 8, 'user_registered' => '2026-10-12 18:01:00' ],
    9  => (object) [ 'ID' => 9, 'user_registered' => '2026-10-12 18:02:00' ],
    10 => (object) [ 'ID' => 10, 'user_registered' => '2026-10-12 18:03:00' ],
    11 => (object) [ 'ID' => 11, 'user_registered' => '2020-02-01 00:00:00' ],
    12 => (object) [ 'ID' => 12, 'user_registered' => '2026-10-12 18:00:00' ],
    13 => (object) [ 'ID' => 13, 'user_registered' => '2020-03-01 00:00:00' ],
];
$GLOBALS['activity_approval_caps'] = [ 10 => [ 'bp_moderate' => true ], 99 => [ 'manage_options' => true ] ];
$GLOBALS['activity_approval_query_args'] = [];
$GLOBALS['activity_approval_query_responses'] = [];
$GLOBALS['activity_approval_cache_batches'] = [];
$GLOBALS['activity_approval_actions'] = [];
$GLOBALS['activity_approval_filters'] = [];
$GLOBALS['activity_approval_writes'] = 0;

final class Activity_Approval_DB {
    public string $last_error = '';
}
$GLOBALS['wpdb'] = new Activity_Approval_DB();

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
}

final class WP_User_Query {
    private $results;

    public function __construct( array $args ) {
        $GLOBALS['activity_approval_query_args'][] = $args;
        $this->results = array_shift( $GLOBALS['activity_approval_query_responses' ] ) ?? [];
    }

    public function get_results() {
        if ( 'database_error' === $this->results ) {
            $GLOBALS['wpdb']->last_error = 'fixture database error';
            return [];
        }
        return $this->results;
    }
}

final class Activity_Approval_Request {
    public function get_param( string $name ) { return null; }
}

final class BP_Activity_Activity {
    public function __construct( int $id ) {
        $activity = $GLOBALS['activity_approval_activities'][ $id ] ?? null;
        if ( is_object( $activity ) ) foreach ( get_object_vars( $activity ) as $key => $value ) $this->{$key} = $value;
    }
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['activity_approval_actions'][ $hook ][] = [ $callback, $priority, $accepted_args ];
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['activity_approval_filters'][ $hook ][] = [ $callback, $priority, $accepted_args ];
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return (int) $GLOBALS['activity_approval_current_user']; }
function wp_is_serving_rest_request(): bool { return false; }
function get_current_blog_id(): int { return (int) $GLOBALS['activity_approval_blog_id']; }
function get_option( $key, $default = false ) { return $GLOBALS['activity_approval_options'][ (string) $key ] ?? $default; }
function get_user_meta( $user_id, $key, $single = true ) {
    return $GLOBALS['activity_approval_user_meta'][ (int) $user_id ][ (string) $key ] ?? '';
}
function get_userdata( $user_id ) { return $GLOBALS['activity_approval_users'][ (int) $user_id ] ?? false; }
function user_can( $user_id, $capability ): bool { return ! empty( $GLOBALS['activity_approval_caps'][ (int) $user_id ][ (string) $capability ] ); }
function is_super_admin( $user_id = null ): bool { return false; }
function cache_users( $user_ids ): void { $GLOBALS['activity_approval_cache_batches'][] = array_values( $user_ids ); }
function update_meta_cache( $object_type, $object_ids ): void {}
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function update_user_meta( ...$args ): bool { $GLOBALS['activity_approval_writes']++; return true; }
function add_user_meta( ...$args ): bool { $GLOBALS['activity_approval_writes']++; return true; }
function update_option( ...$args ): bool { $GLOBALS['activity_approval_writes']++; return true; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) { return ''; }
function groups_get_group( $args ) { return null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return false; }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }
function groups_is_user_member( $user_id, $group_id ): bool { return false; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-approval-guard.php';

function activity_approval_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

function activity_approval_reset_queries( array $responses ): void {
    $GLOBALS['activity_approval_query_args'] = [];
    $GLOBALS['activity_approval_query_responses'] = $responses;
    $GLOBALS['wpdb']->last_error = '';
}

function activity_approval_invalidate( string $hook, array $args = [] ): void {
    foreach ( $GLOBALS['activity_approval_actions'][ $hook ] ?? [] as [ $callback, $priority, $accepted_args ] ) {
        if ( $accepted_args === 3 && $hook === 'updated_user_meta' ) {
            $callback( ...$args );
        } else {
            $callback( ...$args );
        }
    }
}

function activity_approval_node( int $id, int $owner_id, array $children = [] ): object {
    return (object) [ 'id' => $id, 'user_id' => $owner_id, 'children' => $children ];
}

activity_approval_reset_queries( [ [ 8, 9, 10, 13 ], [ 12 ] ] );
$excluded = iarf_unapproved_user_ids();
activity_approval_assert( $excluded === [ 8, 9, 12 ], 'pending, rejected and post-cutoff missing-status owners are excluded while explicit approvals and moderators pass' );
activity_approval_assert( count( $GLOBALS['activity_approval_query_args'] ) === 2, 'the helper performs no per-owner queries' );
activity_approval_assert(
    $GLOBALS['activity_approval_query_args'][0]['number'] === 10001
        && $GLOBALS['activity_approval_query_args'][1]['number'] === 10001
        && $GLOBALS['activity_approval_query_args'][0]['fields'] === 'ID'
        && $GLOBALS['activity_approval_query_args'][1]['fields'] === 'ID',
    'both approval queries are ID-only and capped at 10,001 to detect overflow'
);
activity_approval_assert( count( $GLOBALS['activity_approval_cache_batches'] ) === 1, 'candidate user and metadata caches are primed in one batch' );
activity_approval_assert( count( $GLOBALS['activity_approval_cache_batches'][0] ) === 5, 'one cache batch covers the deduplicated candidate IDs' );
activity_approval_assert( iarf_unapproved_user_ids() === $excluded && count( $GLOBALS['activity_approval_query_args'] ) === 2, 'the result is cached within the request' );
activity_approval_assert( iarf_user_is_approved( 11 ), 'a legacy pre-cutoff account remains approved without a metadata write' );
activity_approval_assert( ! iarf_user_is_approved( 14 ), 'an unknown account at or after the cutoff is pending' );
activity_approval_assert( $GLOBALS['activity_approval_writes'] === 0, 'approval reads perform no writes' );

activity_approval_assert( ! iarf_activity_owner_is_visible( 8, 7 ), 'an ordinary viewer cannot see a pending owner' );
activity_approval_assert( iarf_activity_owner_is_visible( 8, 8 ), 'an owner may pass their own approval visibility check' );
activity_approval_assert( iarf_activity_owner_is_visible( 8, 99 ), 'a trusted administrator may pass the owner approval check' );
activity_approval_assert( iarf_activity_owner_is_visible( 0, 0 ), 'system activity with a nonpositive owner remains unchanged' );
activity_approval_assert( iarf_activity_owner_is_visible( 7, 0 ), 'anonymous viewers may see an approved owner' );

$metadata_invalidator = null;
foreach ( $GLOBALS['activity_approval_actions']['updated_user_meta'] ?? [] as [ $callback, $priority, $accepted_args ] ) {
    if ( $accepted_args === 3 ) $metadata_invalidator = $callback;
}
activity_approval_assert( is_callable( $metadata_invalidator ), 'approval metadata invalidation is registered once' );
$GLOBALS['activity_approval_user_meta'][8]['iarf_approval_status'] = 'approved';
activity_approval_reset_queries( [ [ 9, 10 ], [ 12 ] ] );
$metadata_invalidator( 1, 8, 'iarf_approval_status' );
activity_approval_assert( iarf_unapproved_user_ids() === [ 9, 12 ], 'approval metadata changes invalidate the request cache' );
activity_approval_assert( count( $GLOBALS['activity_approval_query_args'] ) === 2, 'metadata invalidation refreshes the shared list once' );

activity_approval_reset_queries( [ [], [] ] );
$metadata_invalidator( 2, 7, 'wp_capabilities' );
activity_approval_assert( iarf_unapproved_user_ids() === [], 'role and capability metadata changes invalidate the request cache' );
activity_approval_assert( count( $GLOBALS['activity_approval_query_args'] ) === 2, 'capability invalidation refreshes the shared list once' );

$deleted_meta_invalidator = null;
foreach ( $GLOBALS['activity_approval_actions']['deleted_user_meta'] ?? [] as [ $callback, $priority, $accepted_args ] ) {
    if ( $accepted_args === 3 ) $deleted_meta_invalidator = $callback;
}
activity_approval_assert( is_callable( $deleted_meta_invalidator ), 'deleted user metadata invalidation is registered' );
activity_approval_reset_queries( [ [], [] ] );
$deleted_meta_invalidator( 3, 7, 'iarf_approval_status' );
activity_approval_assert( iarf_unapproved_user_ids() === [], 'deleted approval metadata invalidates the request cache' );

$added_meta_invalidator = null;
foreach ( $GLOBALS['activity_approval_actions']['added_user_meta'] ?? [] as [ $callback, $priority, $accepted_args ] ) {
    if ( $accepted_args === 3 ) $added_meta_invalidator = $callback;
}
activity_approval_assert( is_callable( $added_meta_invalidator ), 'added user metadata invalidation is registered' );
activity_approval_reset_queries( [ [], [] ] );
$added_meta_invalidator( 4, 7, 'wp_user_level' );
activity_approval_assert( iarf_unapproved_user_ids() === [], 'added role metadata invalidates the request cache' );

activity_approval_reset_queries( [ [], [] ] );
$delete_invalidator = null;
foreach ( $GLOBALS['activity_approval_actions']['delete_user'] ?? [] as [ $callback, $priority, $accepted_args ] ) {
    if ( $callback instanceof Closure ) $delete_invalidator = $callback;
}
activity_approval_assert( is_callable( $delete_invalidator ), 'user deletion invalidation is registered' );
$delete_invalidator();
activity_approval_assert( iarf_unapproved_user_ids() === [], 'user deletion invalidates the request cache' );

activity_approval_reset_queries( [ [], [] ] );
activity_approval_invalidate( 'switch_blog', [ 1, 1, 'switch' ] );
activity_approval_assert( iarf_unapproved_user_ids() === [], 'a blog switch invalidates the request cache even when the new identity matches a prior request key' );

$GLOBALS['activity_approval_user_meta'][8]['iarf_approval_status'] = 'pending';
activity_approval_reset_queries( [ [ 8, 9 ], [ 12 ] ] );
activity_approval_invalidate( 'profile_update', [ 8 ] );
activity_approval_assert( in_array( 8, iarf_unapproved_user_ids(), true ), 'profile updates invalidate cached approval ownership' );

activity_approval_reset_queries( [ [ 9 ], [ 12 ] ] );
$GLOBALS['activity_approval_blog_id'] = 2;
activity_approval_assert( iarf_unapproved_user_ids() === [ 9, 12 ], 'the request cache is keyed by current blog identity' );
activity_approval_assert( count( $GLOBALS['activity_approval_query_args'] ) === 2, 'switching blog identity does not reuse another blog result' );

$GLOBALS['activity_approval_blog_id'] = 1;
$GLOBALS['activity_approval_options']['iarf_registration_approval_cutoff_v1'] = '2026-10-12 18:01:00';
activity_approval_reset_queries( [ [ 9 ], [] ] );
activity_approval_assert( iarf_unapproved_user_ids() === [ 9 ], 'the request cache is keyed by the cutoff value and applies the changed cutoff' );
activity_approval_assert( count( $GLOBALS['activity_approval_query_args'] ) === 2, 'a cutoff change runs a fresh bounded lookup' );

$GLOBALS['activity_approval_options']['iarf_registration_approval_cutoff_v1'] = '2026-10-12 18:00:00';
activity_approval_reset_queries( [ new WP_Error( 'query_failed', 'fixture query failure' ) ] );
activity_approval_invalidate( 'user_register', [ 20 ] );
activity_approval_assert( iarf_unapproved_user_ids() === false, 'a query error is unavailable, not an empty result' );
activity_approval_assert( ! iarf_activity_owner_is_visible( 7, 0 ), 'an ordinary viewer fails closed when the shared lookup is unavailable' );

activity_approval_reset_queries( [ 'database_error' ] );
activity_approval_invalidate( 'user_register', [ 21 ] );
activity_approval_assert( iarf_unapproved_user_ids() === false, 'a WordPress database query error fails closed' );

$guard = new IARF_Activity_Approval_Guard();
$guard->register_hooks();
$guard->register_hooks();
activity_approval_assert( count( $GLOBALS['activity_approval_filters']['bp_activity_get_where_conditions'] ?? [] ) === 1, 'guard hook registration is idempotent' );
// Lists (bp_activity_get) and a post opened on its own (bp_activity_get_specific) both end in the guard.
foreach ( [ 'bp_activity_get', 'bp_activity_get_specific' ] as $results_hook ) {
    $registered = $GLOBALS['activity_approval_filters'][ $results_hook ] ?? [];
    activity_approval_assert( count( $registered ) === 1 && $registered[0][0] === [ $guard, 'filter_activity_results' ] && $registered[0][1] === PHP_INT_MAX && $registered[0][2] === 2, "{$results_hook} results pass through the guard, last and once" );
}

$where_before = [ 'existing-condition' => 'a.is_spam = 0' ];
$where_failed = $guard->filter_where_conditions( $where_before );
activity_approval_assert( ( $where_failed['existing-condition'] ?? '' ) === 'a.is_spam = 0', 'the owner condition preserves existing query predicates' );
activity_approval_assert( in_array( '1=0', $where_failed, true ) || in_array( '1=0', array_values( $where_failed ), true ), 'an unavailable lookup adds an always-false query predicate' );
activity_approval_assert( $guard->filter_activity_read( false, 7, (object) [ 'user_id' => 8 ] ) === false, 'the item-read guard retains an earlier denial' );
activity_approval_assert( $guard->filter_activity_read( true, 7, (object) [ 'user_id' => 8 ] ) === false, 'the item-read guard denies an unapproved owner' );
activity_approval_assert( $guard->filter_activity_read( true, 7, (object) [ 'user_id' => 'malformed' ] ) === false, 'a malformed activity owner fails closed' );

activity_approval_reset_queries( [ [ 8, 9 ], [ 12 ] ] );
activity_approval_invalidate( 'profile_update', [ 8 ] );
$GLOBALS['activity_approval_current_user'] = 8;
$where = $guard->filter_where_conditions( $where_before );
$where_clause = implode( ' ', array_map( 'strval', array_values( $where ) ) );
activity_approval_assert( str_contains( $where_clause, 'a.user_id NOT IN (9,12)' ), 'the collection predicate excludes unapproved owners but removes the viewer from the exclusion list' );
activity_approval_assert( str_contains( $where_clause, 'a.is_spam = 0' ), 'the owner predicate preserves the original denial clause' );
activity_approval_assert( str_contains( $where_clause, "(a.component <> 'friends' OR (8 > 0 AND 8 IN (a.user_id, a.secondary_item_id)))" ), 'who became friends is told to the two of them only' );
$GLOBALS['activity_approval_current_user'] = 99;
activity_approval_assert( $guard->filter_where_conditions( $where_before ) === $where_before, 'trusted administrators skip the extra collection condition' );

$GLOBALS['activity_approval_current_user'] = 7;
activity_approval_invalidate( 'profile_update', [ 8 ] );
activity_approval_reset_queries( [ [ 8, 9, 10, 13 ], [ 12 ] ] );
$unapproved = iarf_unapproved_user_ids();
activity_approval_assert( $unapproved === [ 8, 9, 12 ], 'fixture restores its approval lookup before collection tests' );

$root_one = activity_approval_node( 100, 7, [
    activity_approval_node( 201, 8, [ activity_approval_node( 401, 7 ) ] ),
    activity_approval_node( 202, 7, [ activity_approval_node( 402, 12 ), activity_approval_node( 403, 13 ) ] ),
    activity_approval_node( 203, 9 ),
    activity_approval_node( 204, 0 ),
] );
$root_two = activity_approval_node( 101, 7, [ activity_approval_node( 501, 11 ) ] );
$native_result = [ 'activities' => [ $root_one, $root_two ], 'total' => 42, 'has_more_items' => true ];
$GLOBALS['activity_approval_cache_batches'] = [];
$projected = $guard->filter_activity_results( $native_result, [] );
activity_approval_assert( $projected['activities'][0] !== $root_one, 'the returned root is cloned before its subtree is projected' );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $projected['activities'][0]->children ) === [ 1 => 202, 3 => 204 ], 'pending and rejected children are removed while original list indexes and order remain stable' );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $projected['activities'][0]->children[1]->children ) === [ 1 => 403 ], 'pending descendants are removed while original nested indexes remain stable' );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $projected['activities'][1]->children ) === [ 0 => 501 ], 'legacy approved child activity remains visible at its original index' );
activity_approval_assert( $projected['total'] === 42 && $projected['has_more_items'] === true, 'root totals and pagination metadata are preserved' );
activity_approval_assert( count( $GLOBALS['activity_approval_cache_batches'] ) === 1, 'nested authors are primed in one cache_users batch' );
activity_approval_assert( count( $root_one->children ) === 4 && $root_one->children[0]->children[0]->id === 401, 'cached Native objects and comment subtrees are never mutated' );

$keyed_root = activity_approval_node( 1100, 7, [
    301 => activity_approval_node( 301, 8, [ 401 => activity_approval_node( 401, 7 ) ] ),
    302 => activity_approval_node( 302, 13, [ 402 => activity_approval_node( 402, 13 ), 403 => activity_approval_node( 403, 12 ) ] ),
    303 => activity_approval_node( 303, 7 ),
] );
$keyed_result = [ 'activities' => [ $keyed_root ], 'total' => 3 ];
$keyed_projection = $guard->filter_activity_results( $keyed_result, [] );
$keyed_children = $keyed_projection['activities'][0]->children;
activity_approval_assert( array_keys( $keyed_children ) === [ 302, 303 ], 'Native ID-keyed children retain exact keys while pending subtrees are removed' );
activity_approval_assert( array_keys( $keyed_children[302]->children ) === [ 402 ], 'nested Native ID-keyed children retain approved keys and remove pending descendants' );
activity_approval_assert( $keyed_children[302]->id === 302 && $keyed_children[303]->id === 303, 'approved and viewer-owned Native keyed children remain visible' );
activity_approval_assert( array_keys( $keyed_root->children ) === [ 301, 302, 303 ] && array_keys( $keyed_root->children[302]->children ) === [ 402, 403 ], 'Native source maps retain all original child keys' );
activity_approval_assert( $keyed_root->children[301]->children[401]->id === 401 && $keyed_root->children[302]->children[403]->id === 403, 'Native source subtrees remain unchanged after keyed projection' );

$malformed_keyed_trees = [
    [ 'invalid' => activity_approval_node( 1201, 7 ) ],
    [ -1 => activity_approval_node( 1202, 7 ) ],
];
foreach ( $malformed_keyed_trees as $malformed_children ) {
    $malformed_keyed_root = activity_approval_node( 1200, 7, $malformed_children );
    $malformed_keyed_projection = $guard->filter_activity_results( [ 'activities' => [ $malformed_keyed_root ], 'total' => 1 ], [] );
    activity_approval_assert( $malformed_keyed_projection['activities'][0] !== $malformed_keyed_root && $malformed_keyed_projection['activities'][0]->children === [], 'arbitrary string and nonpositive Native-map keys fail closed on a cloned root' );
    activity_approval_assert( array_keys( $malformed_keyed_root->children ) === array_keys( $malformed_children ), 'malformed keyed source maps remain unchanged' );
}

$GLOBALS['activity_approval_current_user'] = 99;
$cache_batch_count = count( $GLOBALS['activity_approval_cache_batches'] );
activity_approval_assert( $guard->filter_activity_results( $native_result, [] ) === $native_result, 'administrators skip approval redaction of activity trees' );
activity_approval_assert( count( $GLOBALS['activity_approval_cache_batches'] ) === $cache_batch_count, 'administrator projection does not prime or alter shared trees' );
$GLOBALS['activity_approval_current_user'] = 7;

$malformed_tree = [ 'activities' => [ activity_approval_node( 600, 7, [ (object) [ 'id' => 601 ] ] ) ], 'total' => 1 ];
$malformed_projection = $guard->filter_activity_results( $malformed_tree, [] );
activity_approval_assert( $malformed_projection['activities'][0] !== $malformed_tree['activities'][0] && $malformed_projection['activities'][0]->children === [], 'malformed child trees fail closed on cloned roots' );
activity_approval_assert( count( $malformed_tree['activities'][0]->children ) === 1, 'malformed cached source trees remain unchanged' );

// A post with no replies gets `children = false` when BuddyPress's "no replies" marker comes from
// the object cache. One such post on a page must not clear every other post's replies.
$no_replies = (object) [ 'id' => 650, 'user_id' => 7, 'children' => false ];
$no_value = (object) [ 'id' => 651, 'user_id' => 7, 'children' => null ];
$with_replies = activity_approval_node( 652, 7, [
    (object) [ 'id' => 653, 'user_id' => 11, 'children' => false ],
    activity_approval_node( 654, 8 ),
] );
$mixed = $guard->filter_activity_results( [ 'activities' => [ $no_replies, $no_value, $with_replies ], 'total' => 3 ], [] );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $mixed['activities'][2]->children ) === [ 0 => 653 ], 'posts with no replies (children false or null) leave the other posts\' replies in place, still without unapproved authors' );
activity_approval_assert( false === $mixed['activities'][0]->children && null === $mixed['activities'][1]->children && false === $mixed['activities'][2]->children[0]->children, 'the no-replies marker is passed on as BuddyPress set it' );
$odd_marker = $guard->filter_activity_results( [ 'activities' => [ (object) [ 'id' => 655, 'user_id' => 7, 'children' => 'x' ], $with_replies ], 'total' => 2 ], [] );
activity_approval_assert( $odd_marker['activities'][1]->children === [], 'any other value that is not a list of replies still fails closed' );
// The marker is read only after the author check: a pending or rejected author's reply goes,
// whatever its own replies look like.
$pending_leaves = activity_approval_node( 656, 7, [
    (object) [ 'id' => 657, 'user_id' => 8, 'children' => false ],
    (object) [ 'id' => 658, 'user_id' => 9, 'children' => null ],
    (object) [ 'id' => 659, 'user_id' => 12 ],
    activity_approval_node( 660, 7, [ (object) [ 'id' => 661, 'user_id' => 8, 'children' => false ] ] ),
] );
$pending_projection = $guard->filter_activity_results( [ 'activities' => [ $pending_leaves ], 'total' => 1 ], [] );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $pending_projection['activities'][0]->children ) === [ 3 => 660 ] && $pending_projection['activities'][0]->children[3]->children === [], 'replies by pending or rejected authors are removed even when they carry the no-replies marker' );

// A post opened on its own: BuddyPress's bp_activity_get_specific result, through the callback
// registered for that hook, with the arguments BuddyPress passes.
$single_post = activity_approval_node( 800, 7, [
    activity_approval_node( 801, 8, [ activity_approval_node( 803, 7 ) ] ),
    activity_approval_node( 802, 11, [ activity_approval_node( 804, 9 ) ] ),
] );
$single_hook = $GLOBALS['activity_approval_filters']['bp_activity_get_specific'][0];
$single_result = call_user_func( $single_hook[0], [ 'activities' => [ $single_post ], 'total' => 1 ], [ 'activity_ids' => [ 800 ], 'display_comments' => true ], [ 'in' => [ 800 ], 'display_comments' => true ] );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $single_result['activities'][0]->children ) === [ 1 => 802 ] && $single_result['activities'][0]->children[1]->children === [], 'a post opened on its own loses replies by pending or rejected authors, with everything under them' );
activity_approval_assert( count( $single_post->children ) === 2, 'the single post\'s cached source tree is unchanged' );

$deep = activity_approval_node( 700, 7 );
$deep_cursor = $deep;
for ( $index = 0; $index < 21; $index++ ) {
    $child = activity_approval_node( 701 + $index, 7 );
    $deep_cursor->children = [ $child ];
    $deep_cursor = $child;
}
$deep_result = $guard->filter_activity_results( [ 'activities' => [ $deep ], 'total' => 1 ], [] );
activity_approval_assert( $deep_result['activities'][0]->children === [], 'comment traversal beyond depth 20 fails closed' );

$wide = activity_approval_node( 900, 7 );
for ( $index = 0; $index < 5000; $index++ ) $wide->children[] = activity_approval_node( 1000 + $index, 7 );
$wide_result = $guard->filter_activity_results( [ 'activities' => [ $wide ], 'total' => 1 ], [] );
activity_approval_assert( $wide_result['activities'][0]->children === [], 'comment traversal beyond 5,000 nodes fails closed' );

// One rule for BuddyPress queries and the Network's own SQL (topic lists).
activity_approval_assert( iarf_activity_hidden_owner_ids( 7 ) === [ 8, 9, 12 ], 'a member is hidden every pending or rejected owner' );
activity_approval_assert( iarf_activity_hidden_owner_ids( 8 ) === [ 9, 12 ], 'an unapproved owner is not hidden from themselves' );
activity_approval_assert( iarf_activity_hidden_owner_ids( 0 ) === [ 8, 9, 12 ], 'a signed-out reader is hidden every unapproved owner' );
activity_approval_assert( iarf_activity_hidden_owner_ids( 99 ) === [], 'administrators are hidden nobody' );

// Queued email jobs run as whoever started the queue runner. Inside the signed-out scope an
// administrator's request reads what a signed-out member reads, and only inside it.
$GLOBALS['activity_approval_current_user'] = 99;
$signed_out_where = IARF_Activity_Approval_Guard::as_signed_out_reader( static fn() => $guard->filter_where_conditions( $where_before ) );
activity_approval_assert( str_contains( implode( ' ', $signed_out_where ), '(0 > 0 AND ' ), 'a signed-out reader is told of no friendship' );
activity_approval_assert( str_contains( implode( ' ', array_map( 'strval', $signed_out_where ) ), 'a.user_id NOT IN (8,9,12)' ), 'an administrator\'s query in the signed-out scope leaves out every unapproved owner' );
$signed_out_tree = IARF_Activity_Approval_Guard::as_signed_out_reader( static fn() => $guard->filter_activity_results( $native_result, [] ) );
activity_approval_assert( array_map( static fn( $node ) => $node->id, $signed_out_tree['activities'][0]->children ) === [ 1 => 202, 3 => 204 ], 'an administrator\'s reply trees in the signed-out scope lose unapproved authors\' replies' );
$nested_where = IARF_Activity_Approval_Guard::as_signed_out_reader( static function () use ( $guard, $where_before ) {
    IARF_Activity_Approval_Guard::as_signed_out_reader( static fn() => null );
    return $guard->filter_where_conditions( $where_before );
} );
activity_approval_assert( $nested_where !== $where_before, 'leaving a nested scope keeps the outer scope signed out' );
try {
    IARF_Activity_Approval_Guard::as_signed_out_reader( static function () { throw new RuntimeException( 'fixture failure' ); } );
} catch ( RuntimeException $error ) {
}
activity_approval_assert( $guard->filter_where_conditions( $where_before ) === $where_before && $guard->filter_activity_results( $native_result, [] ) === $native_result, 'outside the scope, even after a failure inside it, the administrator reads as before' );

$GLOBALS['activity_approval_current_user'] = 7;
$topic_activity = (object) [ 'id' => 1000, 'type' => 'activity_update', 'component' => 'activity', 'item_id' => 0, 'user_id' => 8, 'hide_sitewide' => 0, 'is_spam' => 0 ];
activity_approval_assert( ! iarf_user_can_view_activity( $topic_activity, 7 ), 'the topic access boundary rejects another unapproved owner before resource checks' );
activity_approval_assert( iarf_user_can_view_activity( $topic_activity, 8 ), 'the activity owner retains their own owner-approval access' );
$topic_activity->user_id = 7;
activity_approval_assert( iarf_user_can_view_activity( $topic_activity, 0 ), 'anonymous access to approved public activity remains available' );
$topic_activity->user_id = 0;
activity_approval_assert( iarf_user_can_view_activity( $topic_activity, 0 ), 'system-owned public activity remains unchanged' );
$topic_activity->user_id = 'malformed';
activity_approval_assert( ! iarf_user_can_view_activity( $topic_activity, 7 ), 'malformed root ownership fails closed when the guard is present' );

$GLOBALS['activity_approval_current_user'] = 7;
$api = IARF_Member_Query_Privacy_Service::instance();
$directory_args = $api->filter_member_query_args( [ 'exclude' => [ 44 ] ], new Activity_Approval_Request() );
activity_approval_assert( in_array( 8, $directory_args['exclude'] ?? [], true ) && in_array( 9, $directory_args['exclude'] ?? [], true ) && in_array( 12, $directory_args['exclude'] ?? [], true ), 'directory collection approval exclusions use the shared bounded helper' );
activity_approval_assert( in_array( 44, $directory_args['exclude'] ?? [], true ), 'directory approval exclusions preserve existing semantic/privacy exclusions' );

activity_approval_reset_queries( [ new WP_Error( 'query_failed', 'private fixture error' ) ] );
activity_approval_invalidate( 'profile_update', [ 8 ] );
$directory_failed = $api->filter_member_query_args( [ 'exclude' => [ 44 ] ], new Activity_Approval_Request() );
activity_approval_assert( ( $directory_failed['include'] ?? null ) === [ 0 ], 'directory collection returns no users when shared approval lookup is unavailable' );

$GLOBALS['activity_approval_options']['iarf_registration_approval_cutoff_v1'] = '2026-10-12 18:00:00';
activity_approval_invalidate( 'profile_update', [ 8 ] );
activity_approval_reset_queries( [ range( 1000, 11000 ) ] );
activity_approval_assert( iarf_unapproved_user_ids() === false, 'the 10,001st candidate triggers bounded fail-closed behavior' );
activity_approval_assert( count( $GLOBALS['activity_approval_query_args'] ) === 1, 'overflow is detected without a second or per-owner query' );

activity_approval_reset_queries( [ range( 1, 6000 ), range( 10000, 14999 ) ] );
activity_approval_invalidate( 'profile_update', [ 8 ] );
activity_approval_assert( iarf_unapproved_user_ids() === false, 'combined candidate overflow fails closed even when each bounded query is individually below 10,000' );

activity_approval_reset_queries( [ [ 'invalid-id' ] ] );
activity_approval_invalidate( 'profile_update', [ 8 ] );
activity_approval_assert( iarf_unapproved_user_ids() === false, 'malformed query results fail closed' );
activity_approval_assert( iarf_activity_hidden_owner_ids( 7 ) === false && iarf_activity_hidden_owner_ids( 0 ) === false, 'readers fail closed when the approval lookup is unavailable' );
activity_approval_assert( iarf_activity_hidden_owner_ids( 99 ) === [], 'administrators still read everything when the lookup is unavailable, as the guard lets them' );

activity_approval_invalidate( 'user_register', [ 1 ] );
activity_approval_reset_queries( [ [ '2', '4' ], [] ] );
$GLOBALS['wpdb']->last_error = 'a query of another plugin failed';
activity_approval_assert( is_array( iarf_unapproved_user_ids() ), 'a query that failed before this one does not hide everybody' );

activity_approval_reset_queries( [ [ 8 ], [ 12 ] ] );
activity_approval_invalidate( 'switch_blog', [ 1, 2, 'switch' ] );
$GLOBALS['activity_approval_options']['iarf_registration_approval_cutoff_v1'] = 'not-a-date';
activity_approval_assert( iarf_unapproved_user_ids() === false, 'a malformed configured cutoff fails closed' );

activity_approval_assert( $GLOBALS['activity_approval_writes'] === 0, 'approval lookup, guard and projection tests performed no writes' );

echo "Activity owner approval tests passed.\n";
