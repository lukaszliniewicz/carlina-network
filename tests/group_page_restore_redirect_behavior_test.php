<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function restore_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group page restore redirect behavior failed: {$message}\n" );
        exit( 1 );
    }
}

/** A focused route-boundary double: `$restore_manual_alias_conflict` models a
 * durable manual source claim already accepted by the redirect registry. */
final class IARF_Group_Page_Redirects {
    public static array $calls = [];
    private static array $authorized_revision_restores = [];
    public static function mutate_page_with_navigation_slug( $page, $group, $old_slug, $new_slug, $mutator ) {
        self::$calls[] = [ (int) $page->ID, (string) $old_slug, (string) $new_slug ];
        if ( ! empty( $GLOBALS['restore_manual_alias_conflict'] ) ) {
            return new WP_Error( 'navigation_slug_redirect_conflict', 'A manual redirect owns this canonical route.' );
        }
        return $mutator();
    }
    public static function current_navigation_slug( $page, $group_id ) {
        return get_post_meta( $page->ID, '_iarf_navigation_slug', true ) ?: $page->post_name;
    }
    public static function validate_live_canonical_restore( $page, $group, $slug ) {
        return self::mutate_page_with_navigation_slug( $page, $group, $slug, $slug, static fn() => true );
    }
    public static function authorize_revision_meta_restore( $post_id, $revision_id ): void {
        self::$authorized_revision_restores[ (int) $post_id . ':' . (int) $revision_id ] = true;
    }
    public static function revoke_revision_meta_restore( $post_id, $revision_id ): void {
        unset( self::$authorized_revision_restores[ (int) $post_id . ':' . (int) $revision_id ] );
    }
    public static function revision_meta_restore_is_authorized( $post_id, $revision_id ): bool {
        return ! empty( self::$authorized_revision_restores[ (int) $post_id . ':' . (int) $revision_id ] );
    }
}

$GLOBALS['restore_posts'] = [
    31 => (object) [
        'ID' => 31,
        'post_type' => 'bp_group_page',
        'post_parent' => 0,
        'post_title' => 'Old mandate',
        'post_name' => 'mandate',
        'post_content' => 'Current link-page body',
        'post_status' => 'trash',
        'post_modified_gmt' => '2026-08-10 00:00:00',
    ],
    91 => (object) [
        'ID' => 91,
        'post_type' => 'revision',
        'post_parent' => 31,
        'post_title' => 'Historic standard mandate',
        'post_name' => 'mandate',
        'post_content' => 'Historic standard body',
        'post_status' => 'inherit',
        'post_modified_gmt' => '2026-08-09 00:00:00',
    ],
];
$GLOBALS['restore_meta'] = [
    31 => [ '_bp_group_id' => 7, '_iarf_page_type' => 'standard', '_iarf_navigation_slug' => 'mandate' ],
    91 => [ '_iarf_page_type' => 'standard' ],
];
$GLOBALS['restore_untrash_calls'] = 0;
$GLOBALS['restore_revision_calls'] = 0;
$GLOBALS['restore_actions'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
    $GLOBALS['restore_actions'][ (string) $hook ][] = [
        'callback' => $callback,
        'priority' => (int) $priority,
        'accepted_args' => (int) $accepted_args,
    ];
}
function restore_do_action( $hook, ...$args ): void {
    $actions = $GLOBALS['restore_actions'][ (string) $hook ] ?? [];
    usort( $actions, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
    foreach ( $actions as $action ) {
        call_user_func_array( $action['callback'], array_slice( $args, 0, $action['accepted_args'] ) );
    }
}
function get_post( $id ) { return $GLOBALS['restore_posts'][ (int) $id ] ?? null; }
function get_post_meta( $id, $key, $single = true ) { return $GLOBALS['restore_meta'][ (int) $id ][ (string) $key ] ?? ''; }
function update_post_meta( $id, $key, $value ): bool { $GLOBALS['restore_meta'][ (int) $id ][ (string) $key ] = $value; return true; }
function delete_post_meta( $id, $key ): bool { unset( $GLOBALS['restore_meta'][ (int) $id ][ (string) $key ] ); return true; }
function get_metadata( $type, $id, $key, $single = true ) { return get_post_meta( $id, $key, $single ); }
function get_posts( $args ): array {
    return array_values( array_filter( $GLOBALS['restore_posts'], static function( $post ) use ( $args ): bool {
        if ( $post->post_type !== ( $args['post_type'] ?? '' ) ) return false;
        if ( isset( $args['meta_key'] ) && (int) get_post_meta( $post->ID, $args['meta_key'], true ) !== (int) ( $args['meta_value'] ?? 0 ) ) return false;
        $statuses = $args['post_status'] ?? 'publish';
        return is_array( $statuses ) ? in_array( $post->post_status, $statuses, true ) : $post->post_status === $statuses;
    } ) );
}
function groups_get_group( $args ) { return (object) [ 'id' => (int) ( $args['group_id'] ?? 0 ), 'slug' => 'by-laws-working-group' ]; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function get_current_user_id(): int { return 1; }
function wp_save_post_revision( $post_id ): void {}
function wp_update_post( $data, $wp_error = false ) {
    $post = get_post( (int) ( $data['ID'] ?? 0 ) );
    if ( ! $post ) return $wp_error ? new WP_Error( 'not_found', 'Post not found.' ) : 0;
    foreach ( $data as $key => $value ) if ( $key !== 'ID' ) $post->{$key} = $value;
    return $post->ID;
}
function wp_untrash_post( $post_id ) {
    $GLOBALS['restore_untrash_calls']++;
    $post = get_post( $post_id );
    if ( ! $post ) return false;
    $post->post_status = 'publish';
    return $post->ID;
}
function wp_get_post_revision( $revision_id ) {
    $revision = get_post( $revision_id );
    return $revision && $revision->post_type === 'revision' ? $revision : null;
}
function wp_restore_post_revision( $revision_id ) {
    $GLOBALS['restore_revision_calls']++;
    $revision = wp_get_post_revision( $revision_id );
    $post = $revision ? get_post( $revision->post_parent ) : null;
    if ( ! $post ) return false;
    $post->post_title = $revision->post_title;
    $post->post_content = $revision->post_content;
    $post->post_status = 'publish';
    restore_do_action( 'wp_restore_post_revision', $post->ID, $revision_id );
    return $post->ID;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-custom-pages.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

function restore_expected_revision( object $page ): string {
    return hash( 'sha256', implode( "\n", [
        (string) $page->post_title,
        (string) $page->post_content,
        (string) $page->post_parent,
        (string) $page->post_status,
        (string) get_post_meta( $page->ID, '_iarf_code_mode', true ),
        (string) get_post_meta( $page->ID, '_iarf_page_type', true ),
        (string) get_post_meta( $page->ID, '_iarf_custom_link', true ),
        (string) get_post_meta( $page->ID, '_iarf_navigation_slug', true ),
        (string) $page->post_modified_gmt,
    ] ) );
}

$service = new IARF_Group_Service();
$GLOBALS['restore_manual_alias_conflict'] = true;
$trash_restore = $service->restore_page( 31, restore_expected_revision( get_post( 31 ) ) );
restore_assert(
    is_wp_error( $trash_restore ) && get_post( 31 )->post_status === 'trash' && $GLOBALS['restore_untrash_calls'] === 0,
    'trash → manual alias → restore fails before wp_untrash_post can revive the canonical route'
);

// A nonstandard live page is allowed to coexist with a manual source. A
// standard revision must be blocked before Core changes its body or metadata.
get_post( 31 )->post_status = 'publish';
$GLOBALS['restore_meta'][31]['_iarf_page_type'] = 'link';
$GLOBALS['restore_meta'][31]['_iarf_custom_link'] = '/safe-destination';
$before_content = get_post( 31 )->post_content;
$before_type = get_post_meta( 31, '_iarf_page_type', true );
$revision_restore = $service->restore_page_revision( 31, 91, restore_expected_revision( get_post( 31 ) ) );
restore_assert(
    is_wp_error( $revision_restore ) && $GLOBALS['restore_revision_calls'] === 0
        && get_post( 31 )->post_content === $before_content && get_post_meta( 31, '_iarf_page_type', true ) === $before_type,
    'link/heading → manual alias → standard revision restore fails before Core changes content or type'
);

$GLOBALS['restore_manual_alias_conflict'] = false;
// With both current and historic page metadata standard, this is the ordinary
// content-only restore path: route identity is unchanged and Core restores
// the revision body normally.
$GLOBALS['restore_meta'][31]['_iarf_page_type'] = 'standard';
unset( $GLOBALS['restore_meta'][31]['_iarf_custom_link'] );
get_post( 31 )->post_content = 'Current standard body';
$ordinary_restore = $service->restore_page_revision( 31, 91, restore_expected_revision( get_post( 31 ) ) );
restore_assert(
    ! is_wp_error( $ordinary_restore ) && $GLOBALS['restore_revision_calls'] === 1
        && get_post( 31 )->post_content === 'Historic standard body'
        && get_post_meta( 31, '_iarf_page_type', true ) === 'standard',
    'ordinary content-only standard revision restore still invokes Core unchanged when no route conflict exists'
);

// A caller can also invoke Core directly. The post-restore action runs after
// Core has copied fields, so a failed route check must at least remove a live
// standard canonical owner rather than leaving the manual redirect hijacked.
$GLOBALS['restore_manual_alias_conflict'] = true;
get_post( 31 )->post_status = 'publish';
$GLOBALS['restore_meta'][31]['_iarf_page_type'] = 'standard';
get_post( 31 )->post_content = 'Direct Core-restored body';
restore_do_action( 'wp_restore_post_revision', 31, 91 );
restore_assert(
    get_post( 31 )->post_status === 'draft' && get_post_meta( 31, '_iarf_page_type', true ) === 'standard',
    'a direct conflicting Core restore drafts an already-standard page so it cannot publish a hijacked canonical route'
);

restore_assert(
    isset( $GLOBALS['restore_actions']['wp_restore_post_revision'] ),
    'the defensive non-service revision hook is registered'
);

echo "Group page restore redirect behavior passed.\n";
