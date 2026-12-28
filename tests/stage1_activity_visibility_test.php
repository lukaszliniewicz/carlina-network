<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['visibility_groups'] = [
    10 => (object) [ 'id' => 10, 'status' => 'public' ],
    20 => (object) [ 'id' => 20, 'status' => 'private' ],
    30 => (object) [ 'id' => 30, 'status' => 'hidden' ],
];
$GLOBALS['visibility_members'] = [
    7 => [ 20 ],
];
$GLOBALS['visibility_admins'] = [ 99 => true ];
$GLOBALS['visibility_approved'] = [ 7 => true, 8 => true, 9 => true, 10 => false, 99 => true ];
$GLOBALS['visibility_topic_grants'] = [
    '20|Members topic|9' => true,
];
$GLOBALS['visibility_meta'] = [
    4 => [ 'iarf_topic_title' => 'Members topic' ],
];
$GLOBALS['visibility_activities'] = [];
$GLOBALS['visibility_current_user'] = 0;

final class Visibility_WPDB {
    public string $prefix = 'wp_';

    public function prepare( $query, ...$args ) { return [ 'query' => $query, 'args' => $args ]; }
    public function get_var( $prepared ) {
        $args = $prepared['args'] ?? [];
        $key = (int) ( $args[0] ?? 0 ) . '|' . (string) ( $args[1] ?? '' ) . '|' . (int) ( $args[2] ?? 0 );
        return ! empty( $GLOBALS['visibility_topic_grants'][$key] ) ? 1 : null;
    }
}
$GLOBALS['wpdb'] = new Visibility_WPDB();

final class BP_Activity_Activity {
    public function __construct( int $id ) {
        $source = $GLOBALS['visibility_activities'][$id] ?? null;
        if ( $source ) foreach ( get_object_vars( $source ) as $key => $value ) $this->{$key} = $value;
    }
}

function add_action( ...$args ): void {}
function get_option( $key, $default = false ) { return $default; }
function update_option( ...$args ): bool { return true; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function user_can( $user_id, $capability ): bool { return ! empty( $GLOBALS['visibility_admins'][(int) $user_id] ); }
function is_super_admin( $user_id = null ): bool { return ! empty( $GLOBALS['visibility_admins'][(int) $user_id] ); }
function groups_get_group( $args ) { return $GLOBALS['visibility_groups'][(int) ( $args['group_id'] ?? 0 )] ?? null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return false; }
function groups_is_user_mod( $user_id, $group_id ): bool { return false; }
function groups_is_user_member( $user_id, $group_id ): bool {
    return in_array( (int) $group_id, $GLOBALS['visibility_members'][(int) $user_id] ?? [], true );
}
function get_current_user_id(): int { return (int) $GLOBALS['visibility_current_user']; }
function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    return $GLOBALS['visibility_meta'][(int) $activity_id][(string) $key] ?? '';
}
function bp_activity_update_meta( ...$args ): bool { return true; }
function iarf_user_is_approved( $user_id ): bool { return ! empty( $GLOBALS['visibility_approved'][(int) $user_id] ); }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';

function visibility_activity(
    int $id,
    string $component,
    int $group_id,
    int $author_id,
    bool $hidden = false,
    bool $spam = false
): object {
    $activity = (object) [
        'id' => $id,
        'type' => 'activity_update',
        'component' => $component,
        'item_id' => $group_id,
        'user_id' => $author_id,
        'hide_sitewide' => $hidden ? 1 : 0,
        'is_spam' => $spam ? 1 : 0,
    ];
    $GLOBALS['visibility_activities'][$id] = $activity;
    return $activity;
}

function visibility_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$public_site = visibility_activity( 1, 'activity', 0, 6 );
$hidden_site = visibility_activity( 2, 'activity', 0, 6, true );
$public_group = visibility_activity( 3, 'groups', 10, 6 );
$private_group = visibility_activity( 4, 'groups', 20, 6, true );
$hidden_group = visibility_activity( 5, 'groups', 30, 6, true );
$spam = visibility_activity( 6, 'activity', 0, 6, false, true );

visibility_assert( iarf_user_can_view_activity( $public_site, 0 ), 'anonymous viewer sees public site activity' );
visibility_assert( ! iarf_user_can_view_activity( $hidden_site, 0 ), 'anonymous viewer cannot see hidden site activity' );
visibility_assert( iarf_user_can_view_activity( $hidden_site, 6 ), 'author sees own hidden activity' );
visibility_assert( iarf_user_can_view_activity( $public_group, 0 ), 'anonymous viewer sees public group activity' );
visibility_assert( ! iarf_user_can_view_activity( $private_group, 8 ), 'stranger cannot see private group activity' );
visibility_assert( iarf_user_can_view_activity( $private_group, 7 ), 'explicit member sees private group activity' );
visibility_assert( iarf_user_can_view_activity( $private_group, 9 ), 'topic guest sees granted private topic' );
visibility_assert( ! iarf_user_can_view_activity( $hidden_group, 9 ), 'topic guest cannot cross to another hidden group' );
visibility_assert( iarf_user_can_view_activity( $hidden_group, 99 ), 'site administrator can recover hidden activity' );
visibility_assert( ! iarf_user_can_view_activity( $spam, 99 ), 'spam is denied even to administrators' );

visibility_assert( iarf_user_can_reply_to_activity( $private_group, 7 ), 'approved member may reply' );
visibility_assert( iarf_user_can_reply_to_activity( $private_group, 9 ), 'approved topic guest may reply' );
visibility_assert( ! iarf_user_can_reply_to_activity( $private_group, 10 ), 'pending user may not reply' );
visibility_assert( iarf_activity_liker_identities_visible( $private_group, 7 ), 'approved authorized viewer sees liker identities' );
visibility_assert( ! iarf_activity_liker_identities_visible( $private_group, 8 ), 'stranger cannot enumerate liker identities' );
visibility_assert( ! iarf_activity_liker_identities_visible( $public_group, 10 ), 'pending user cannot enumerate public liker identities' );

echo "Stage 1 activity visibility tests passed.\n";
