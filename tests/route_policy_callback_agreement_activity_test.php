<?php

/**
 * The activity route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_activity_test.php
 *
 * Family "activity": the activity, topic, tag and theme routes of iarf/v1 (the poll routes are in the polls family).
 * The real IARF_Activity_Controller and IARF_Activity_Service decide over a BuddyPress activity double that holds
 * activity 1001 of the matrix world (owner 37, in private group 1001). Login-only closures are compared with
 * their kernel answers or, where the handler decides, listed as decided in the handler. Routes whose kernel answer
 * reads the body are not covered here. The rules are in tests/fixtures/route_policy_callback_agreement_support.php;
 * the list is in tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';

function __( $text, $domain = 'default' ) {
    return $text;
}

function absint( $value ) {
    return abs( (int) $value );
}

function add_action( ...$args ) {
    return true;
}

function add_filter( ...$args ) {
    return true;
}

function apply_filters( $hook, $value, ...$args ) {
    return $value;
}

function do_action( ...$args ) {
}

function get_option( $name, $default = false ) {
    return $default;
}

function update_option( ...$args ) {
    return true;
}

function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}

function get_current_user_id() {
    return (int) $GLOBALS['route_policy_callback_user'];
}

function is_user_logged_in() {
    return (int) $GLOBALS['route_policy_callback_user'] > 0;
}

function activity_callback_has_capability( $user_id, $capability ) {
    $capabilities = [
        41 => [ 'edit_posts' ],
        42 => [ 'edit_posts', 'edit_others_posts', 'manage_options', 'bp_moderate' ],
    ];
    return in_array( $capability, $capabilities[ (int) $user_id ] ?? [], true );
}

function current_user_can( $capability ) {
    return activity_callback_has_capability( get_current_user_id(), $capability );
}

function user_can( $user_id, $capability ) {
    return activity_callback_has_capability( $user_id, $capability );
}

function is_super_admin( $user_id = 0 ) {
    return (int) ( $user_id ?: get_current_user_id() ) === 42;
}

function groups_is_user_member( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['members'] ?? [], true );
}

function groups_is_user_admin( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['admins'] ?? [], true );
}

function groups_is_user_mod( $user_id, $group_id ) {
    return in_array( (int) $user_id, route_policy_actor_matrix_groups()[ (int) $group_id ]['mods'] ?? [], true );
}

function groups_get_group( $args ) {
    $group_id = (int) ( $args['group_id'] ?? 0 );
    $group = route_policy_actor_matrix_groups()[ $group_id ] ?? null;
    return $group === null ? false : (object) [ 'id' => $group_id, 'status' => $group['visibility'] ];
}

function bp_activity_get_meta( $activity_id, $key, $single = true ) {
    return '';
}

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

// The approval meta of the matrix world: account 31 is pending, every other account is approved.
function get_user_meta( $user_id, $key, $single = false ) {
    if ( $key === 'iarf_approval_status' ) {
        return (int) $user_id === 31 ? 'pending' : 'approved';
    }
    return '';
}

/** The BuddyPress activity records of the matrix world: activity 1001 is a post in private group 1001 by actor 37. */
function activity_callback_world(): array {
    return [
        1001 => [ 'id' => 1001, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 1001, 'user_id' => 37 ],
    ];
}

final class BP_Activity_Activity {
    public $id = 0;
    public $type = '';
    public $component = '';
    public $item_id = 0;
    public $user_id = 0;

    public function __construct( int $id ) {
        foreach ( activity_callback_world()[ $id ] ?? [] as $key => $value ) {
            $this->{$key} = $value;
        }
    }
}

require $plugin . '/inc/security-core.php';
require $plugin . '/inc/api/class-activity-controller.php';
require $plugin . '/inc/services/class-activity-service.php';

$activity = ( new ReflectionClass( 'IARF_Activity_Controller' ) )->newInstanceWithoutConstructor();
$service = ( new ReflectionClass( 'IARF_Activity_Service' ) )->newInstanceWithoutConstructor();

route_policy_agreement_run(
    'activity',
    static fn( array $entry ): bool => str_starts_with( (string) $entry['path'], '/iarf/v1/activity/' )
        || $entry['path'] === '/iarf/v1/activity'
        || str_starts_with( (string) $entry['path'], '/iarf/v1/groups/' ) && str_contains( (string) $entry['path'], '/topics' )
        || str_starts_with( (string) $entry['path'], '/iarf/v1/tags' )
        || str_starts_with( (string) $entry['path'], '/iarf/v1/themes/' )
        || $entry['path'] === '/iarf/v1/submit-article'
        || $entry['path'] === '/iarf/v1/topics'
        || str_starts_with( (string) $entry['path'], '/iarf/v1/admin/stats/activity' )
        || str_contains( (string) $entry['path'], '/meetings/(?P<meeting_id>\d+)/activity' ),
    [
        'IARF_Activity_Controller::check_activity_context_admin' => static fn( object $request ) => $activity->check_activity_context_admin( $request ),
        'IARF_Activity_Controller::check_group_admin'            => static fn( object $request ) => $activity->check_group_admin( $request ),
        'IARF_Activity_Service::check_update_activity_permissions' => static fn( object $request ) => $service->check_update_activity_permissions( $request ),
        'iarf_rest_require_approved_user'                        => static fn( object $request ) => iarf_rest_require_approved_user(),
    ],
    [
        'GET /iarf/v1/activity/(?P<id>\d+)/context',
        'GET /iarf/v1/groups/(?P<id>\d+)/topics/shared-thread',
    ],
    [
        // Closures of the registrations in inc/api/class-activity-controller.php and inc/activity-uploads.php, each
        // `function () { return is_user_logged_in(); }`, or `current_user_can( 'manage_options' )` for the admin route.
        'POST /iarf/v1/themes/subscribe'                              => static fn( object $request ) => is_user_logged_in(),
        'GET /iarf/v1/themes/subscriptions'                           => static fn( object $request ) => is_user_logged_in(),
        'POST /iarf/v1/submit-article'                                => static fn( object $request ) => is_user_logged_in(),
        'GET /iarf/v1/admin/stats/activity'                           => static fn( object $request ) => current_user_can( 'manage_options' ),
    ]
);
