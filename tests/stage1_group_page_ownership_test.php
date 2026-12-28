<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
}

$GLOBALS['group_posts'] = [
    1 => (object) [ 'ID' => 1, 'post_type' => 'bp_group_page', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => 'Root', 'post_content' => '' ],
    2 => (object) [ 'ID' => 2, 'post_type' => 'bp_group_page', 'post_parent' => 1, 'menu_order' => 1, 'post_title' => 'Child', 'post_content' => '' ],
    3 => (object) [ 'ID' => 3, 'post_type' => 'bp_group_page', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => 'Other group', 'post_content' => '' ],
    4 => (object) [ 'ID' => 4, 'post_type' => 'post', 'post_parent' => 0, 'menu_order' => 0, 'post_title' => 'Normal post', 'post_content' => '' ],
];
$GLOBALS['group_meta'] = [
    1 => [ '_bp_group_id' => 10 ],
    2 => [ '_bp_group_id' => 10 ],
    3 => [ '_bp_group_id' => 20 ],
];
$GLOBALS['group_updates'] = [];
$GLOBALS['group_inserts'] = [];
$GLOBALS['group_deletes'] = [];

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_post( $id ) { return $GLOBALS['group_posts'][(int) $id] ?? null; }
function get_post_meta( $id, $key, $single = true ) { return $GLOBALS['group_meta'][(int) $id][(string) $key] ?? ''; }
function get_posts( $args ): array {
    return array_values( array_filter(
        $GLOBALS['group_posts'],
        static function ( $post ) use ( $args ): bool {
            if ( $post->post_type !== ( $args['post_type'] ?? '' ) ) return false;
            $wanted = (int) ( $args['meta_value'] ?? 0 );
            return (int) get_post_meta( $post->ID, $args['meta_key'] ?? '', true ) === $wanted;
        }
    ) );
}
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function esc_url_raw( $value ): string { return (string) $value; }
function wp_kses_post( $value ): string { return strip_tags( (string) $value, '<p><strong><em>' ); }
function remove_filter( ...$args ): bool { return true; }
function add_filter( ...$args ): bool { return true; }
function get_current_user_id(): int { return 99; }
function iarf_security_audit_event( ...$args ): void {}
function update_post_meta( $id, $key, $value ): bool {
    $GLOBALS['group_meta'][(int) $id][(string) $key] = $value;
    return true;
}
function delete_post_meta( $id, $key ): bool {
    unset( $GLOBALS['group_meta'][(int) $id][(string) $key] );
    return true;
}
function wp_insert_post( $data, $wp_error = false ) {
    $id = max( array_keys( $GLOBALS['group_posts'] ) ) + 1;
    $post = (object) array_merge( [
        'ID' => $id,
        'post_type' => 'post',
        'post_parent' => 0,
        'menu_order' => 0,
        'post_title' => '',
        'post_content' => '',
    ], $data );
    $post->ID = $id;
    $GLOBALS['group_posts'][$id] = $post;
    $GLOBALS['group_inserts'][] = $id;
    return $id;
}
function wp_update_post( $data, $wp_error = false ) {
    $id = (int) ( $data['ID'] ?? 0 );
    if ( ! isset( $GLOBALS['group_posts'][$id] ) ) {
        return $wp_error ? new WP_Error( 'not_found' ) : 0;
    }
    foreach ( $data as $key => $value ) {
        if ( $key !== 'ID' ) $GLOBALS['group_posts'][$id]->{$key} = $value;
    }
    $GLOBALS['group_updates'][] = $data;
    return $id;
}
function wp_delete_post( $id, $force = false ) {
    if ( ! isset( $GLOBALS['group_posts'][(int) $id] ) ) return false;
    $post = $GLOBALS['group_posts'][(int) $id];
    unset( $GLOBALS['group_posts'][(int) $id] );
    $GLOBALS['group_deletes'][] = (int) $id;
    return $post;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

function group_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$service = new IARF_Group_Service();

$cross_group_create = $service->create_page( 10, [
    'title' => 'Invalid child',
    'content' => 'Content',
    'parent_id' => 3,
], false );
group_assert( is_wp_error( $cross_group_create ), 'cross-group create parent is rejected' );
group_assert( $GLOBALS['group_inserts'] === [], 'rejected create performs no insert' );

$valid_create = $service->create_page( 10, [
    'title' => 'Valid child',
    'content' => '<p>Content</p>',
    'parent_id' => 1,
], false );
group_assert( ! is_wp_error( $valid_create ), 'same-group parent is accepted' );
$created_id = (int) $valid_create['id'];
group_assert( (int) get_post_meta( $created_id, '_bp_group_id', true ) === 10, 'new page receives route group ownership' );

$GLOBALS['group_updates'] = [];
$cross_group_update = $service->update_page( 2, [
    'title' => 'Child',
    'content' => 'Changed',
    'parent_id' => 3,
], false );
group_assert( is_wp_error( $cross_group_update ), 'cross-group update parent is rejected' );
group_assert( $GLOBALS['group_updates'] === [], 'rejected update performs no mutation' );

$cycle_update = $service->update_page( 1, [
    'title' => 'Root',
    'content' => 'Changed',
    'parent_id' => 2,
], false );
group_assert( is_wp_error( $cycle_update ), 'single-page cycle is rejected' );
group_assert( $GLOBALS['group_updates'] === [], 'cycle update performs no mutation' );

$foreign_reorder = $service->reorder_pages( 10, [
    [ 'id' => 1, 'parent_id' => 0, 'menu_order' => 0 ],
    [ 'id' => 3, 'parent_id' => 0, 'menu_order' => 1 ],
] );
group_assert( is_wp_error( $foreign_reorder ), 'foreign page in reorder is rejected' );
group_assert( $GLOBALS['group_updates'] === [], 'foreign reorder preflight prevents all writes' );

$cycle_reorder = $service->reorder_pages( 10, [
    [ 'id' => 1, 'parent_id' => 2, 'menu_order' => 0 ],
    [ 'id' => 2, 'parent_id' => 1, 'menu_order' => 1 ],
] );
group_assert( is_wp_error( $cycle_reorder ), 'collective reorder cycle is rejected' );
group_assert( $GLOBALS['group_updates'] === [], 'cycle reorder preflight prevents all writes' );

$valid_reorder = $service->reorder_pages( 10, [
    [ 'id' => 1, 'parent_id' => 0, 'menu_order' => 2 ],
    [ 'id' => 2, 'parent_id' => 1, 'menu_order' => 3 ],
] );
group_assert( ! is_wp_error( $valid_reorder ), 'valid hierarchy reorder succeeds' );
group_assert( count( $GLOBALS['group_updates'] ) === 2, 'valid reorder applies every preflighted item' );

$normal_post_delete = $service->delete_page( 4 );
group_assert( is_wp_error( $normal_post_delete ), 'normal posts cannot be deleted through group page API' );
group_assert( $GLOBALS['group_deletes'] === [], 'invalid delete does not mutate content' );

echo "Stage 1 group page ownership tests passed.\n";
