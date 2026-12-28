<?php

declare(strict_types=1);

// Shared by the group navigation tests: the group, access, page and enrichment code runs against these doubles.

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

// The reader's translation: English unless a test installs a translator.
function __( $text, $domain = 'default' ) {
    $translate = $GLOBALS['group_navigation_translate'] ?? null;
    return is_callable( $translate ) ? (string) $translate( (string) $text, (string) $domain ) : (string) $text;
}

final class WP_Error {
    public function __construct( private string $code = '' ) {}
}

final class Group_Page_Navigation_Test_Assets {
    public array $queue = [];
    public array $registered = [];
    public function get_data( $handle, $key ) { return false; }
}

final class Group_Page_Navigation_Test_Response {
    public function __construct( private array $data ) {}
    public function get_data(): array { return $this->data; }
    public function set_data( array $data ): void { $this->data = $data; }
}

final class Group_Page_Navigation_Test_Request {
    public function get_param( $name ) { return ''; }
}

final class IARF_Group_Hierarchy_Service {
    public static function instance(): self { return new self(); }
    public function get_hierarchy_data( $group_id, $include_members, $include_children ): array {
        return [ 'is_subgroup' => false, 'parent_group' => null, 'parent_groups' => [], 'parent_count' => 0, 'subgroup_count' => 0 ];
    }
    public function get_visible_children( $group_id, $user_id ): array { return []; }
    public function get_member_source( $group_id, $user_id ): array { return [ 'inherited_only' => false ]; }
}

$GLOBALS['wp_scripts'] = new Group_Page_Navigation_Test_Assets();
$GLOBALS['wp_styles'] = new Group_Page_Navigation_Test_Assets();
$GLOBALS['group_page_navigation_posts'] = [
    1 => (object) [ 'ID' => 1, 'post_type' => 'bp_group_page', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => 'Duplicate', 'post_name' => 'duplicate', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ],
    2 => (object) [ 'ID' => 2, 'post_type' => 'bp_group_page', 'post_parent' => 1, 'menu_order' => 0, 'post_title' => 'Duplicate', 'post_name' => 'duplicate-2', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ],
    3 => (object) [ 'ID' => 3, 'post_type' => 'bp_group_page', 'post_parent' => 2, 'menu_order' => 0, 'post_title' => 'Manage', 'post_name' => 'manage', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ],
    4 => (object) [ 'ID' => 4, 'post_type' => 'bp_group_page', 'post_parent' => 3, 'menu_order' => 0, 'post_title' => 'Resources', 'post_name' => 'resources', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ],
    5 => (object) [ 'ID' => 5, 'post_type' => 'bp_group_page', 'post_parent' => 4, 'menu_order' => 0, 'post_title' => 'Legacy page', 'post_name' => '', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ],
    6 => (object) [ 'ID' => 6, 'post_type' => 'bp_group_page', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => 'Unsafe legacy link', 'post_name' => 'unsafe-legacy-link', 'post_content' => '', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ],
];
$GLOBALS['group_page_navigation_meta'] = [
    1 => [ '_bp_group_id' => 10, '_iarf_page_type' => 'standard' ],
    2 => [ '_bp_group_id' => 10, '_iarf_page_type' => 'heading', '_iarf_custom_link' => 'https://example.test/ignored-heading-link' ],
    3 => [ '_bp_group_id' => 10, '_iarf_page_type' => 'standard' ],
    4 => [ '_bp_group_id' => 10, '_iarf_page_type' => 'link', '_iarf_custom_link' => '/resources' ],
    5 => [ '_bp_group_id' => 10, '_iarf_page_type' => 'standard' ],
    6 => [ '_bp_group_id' => 10, '_iarf_page_type' => 'link', '_iarf_custom_link' => 'javascript:alert(1)', '_iarf_navigation_slug' => 'manage' ],
];

function add_action( ...$args ): void {
    if ( ( $args[0] ?? '' ) === 'bp_groups_setup_nav' ) $GLOBALS['group_page_navigation_nav'] = $args[1];
}
function add_filter( ...$args ): void {}
function apply_filters( $hook, $value ) { return $value; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_current_user_id(): int { return (int) ( $GLOBALS['group_page_navigation_viewer'] ?? 0 ); }
function current_user_can( $capability ): bool { return false; }
function is_super_admin( $user_id = 0 ): bool { return false; }
function groups_is_user_admin( $user_id, $group_id ): bool { return false; }
function groups_is_user_member( $user_id, $group_id ): bool { return in_array( [ (int) $user_id, (int) $group_id ], $GLOBALS['group_page_navigation_members'] ?? [], true ); }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }
function groups_is_user_banned( $user_id, $group_id ): bool { return false; }
function groups_check_for_membership_request( $user_id, $group_id ): bool { return false; }
function groups_check_user_has_invite( $user_id, $group_id ): bool { return false; }
function groups_get_group( $args ) { $id = (int) $args['group_id']; return (object) [ 'id' => $id, 'slug' => 'test-group', 'status' => $GLOBALS['group_page_navigation_status'][ $id ] ?? 'public' ]; }
function groups_get_groupmeta( $group_id, $key, $single = true ) {
    if ( isset( $GLOBALS['group_page_navigation_groupmeta'][ (int) $group_id ][ $key ] ) ) return $GLOBALS['group_page_navigation_groupmeta'][ (int) $group_id ][ $key ];
    if ( 'iarf_forum_themes' === $key ) return $GLOBALS['group_page_navigation_themes'] ?? '';
    return 'iarf_library_enabled' === $key ? ( $GLOBALS['group_page_navigation_library_marker'] ?? '' ) : '';
}
function bp_get_group_url( $group ): string { return 'https://example.test/network/groups/' . $group->slug . '/'; }
function bp_get_current_group_id(): int { return (int) ( $GLOBALS['group_page_navigation_current_group'] ?? 0 ); }
function groups_get_current_group() { return null; }
function bp_core_new_subnav_item( array $args ): void { $GLOBALS['group_page_navigation_subnav'][] = $args; }
function home_url( $path = '' ): string { return ( $GLOBALS['group_page_navigation_home'] ?? 'https://example.test' ) . (string) $path; }
function get_post( $id ) { return $GLOBALS['group_page_navigation_posts'][(int) $id] ?? null; }
function get_post_meta( $id, $key, $single = true ) { return $GLOBALS['group_page_navigation_meta'][(int) $id][(string) $key] ?? ''; }
function update_post_meta( $id, $key, $value ): bool { $GLOBALS['group_page_navigation_meta'][(int) $id][(string) $key] = $value; return true; }
function delete_post_meta( $id, $key ): bool { unset( $GLOBALS['group_page_navigation_meta'][(int) $id][(string) $key] ); return true; }
function get_posts( $args ): array {
    if ( 'bp_group_page' === ( $args['post_type'] ?? '' ) ) {
        $GLOBALS['group_page_navigation_page_queries'] = (int) ( $GLOBALS['group_page_navigation_page_queries'] ?? 0 ) + 1;
    }
    return array_values( array_filter( $GLOBALS['group_page_navigation_posts'], static function ( $post ) use ( $args ): bool {
        if ( ( $args['post_type'] ?? '' ) !== $post->post_type ) return false;
        if ( isset( $args['meta_key'] ) && (int) get_post_meta( $post->ID, $args['meta_key'], true ) !== (int) ( $args['meta_value'] ?? 0 ) ) return false;
        $status = $args['post_status'] ?? 'publish';
        if ( is_array( $status ) ) return in_array( $post->post_status, $status, true );
        return $status === 'any' || $post->post_status === $status;
    } ) );
}
function setup_postdata( $post ): void {}
function wp_reset_postdata(): void {}
function get_post_modified_time( $format, $gmt, $post ): string { return '2026-01-01T00:00:00+00:00'; }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string { return (string) $value; }
function remove_filter( ...$args ): bool { return true; }
function wp_save_post_revision( $post_id ): void {}
function wp_insert_post( $data, $wp_error = false ) {
    $id = max( array_keys( $GLOBALS['group_page_navigation_posts'] ) ) + 1;
    $post = (object) array_merge( [
        'ID' => $id,
        'post_type' => 'post',
        'post_parent' => 0,
        'menu_order' => 0,
        'post_title' => '',
        'post_name' => '',
        'post_content' => '',
        'post_status' => 'publish',
        'post_modified_gmt' => '2026-01-01 00:00:00',
    ], $data );
    // Simulate the hierarchical WordPress edge case under test: the same
    // post_name is accepted when this page has a different parent.
    $post->post_name = $post->post_title === 'Duplicate' ? 'duplicate' : 'new-page';
    $GLOBALS['group_page_navigation_posts'][$id] = $post;
    return $id;
}
function wp_update_post( $data, $wp_error = false ) {
    $post = get_post( (int) $data['ID'] );
    if ( ! $post ) return new WP_Error( 'not_found' );
    foreach ( $data as $key => $value ) if ( $key !== 'ID' ) $post->{$key} = $value;
    return $post->ID;
}
function wp_trash_post( $id ) {
    $post = get_post( $id );
    if ( ! $post ) return false;
    $post->post_status = 'trash';
    return $post;
}
function wp_untrash_post( $id ) {
    $post = get_post( $id );
    if ( ! $post ) return false;
    $post->post_status = 'publish';
    return $post->ID;
}
function esc_url_raw( $value, $protocols = null ): string {
    $value = trim( (string) $value );
    if ( $value === '' || str_starts_with( $value, 'javascript:' ) ) return '';
    if ( str_starts_with( $value, '/' ) ) return $value;
    $scheme = strtolower( (string) parse_url( $value, PHP_URL_SCHEME ) );
    return is_array( $protocols ) && ! in_array( $scheme, $protocols, true ) ? '' : $value;
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }

require dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/group-library-navigation.php';
require dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/group-access.php';
require dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/group-custom-pages.php';
require dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';
require dirname( __DIR__, 2 ) . '/wp-content/plugins/iarf-network/inc/api/class-api-enrichment.php';

function group_page_navigation_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group page navigation contract failed: {$message}\n" );
        exit( 1 );
    }
}
