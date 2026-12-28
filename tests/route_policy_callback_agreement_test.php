<?php

/**
 * The group route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_test.php
 *
 * Family "groups": group routes, group page routes and group parent links. The real IARF_Group_Controller checks
 * answer for the thirteen actors of the actor matrix, over the matrix's world. The rules are in
 * tests/fixtures/route_policy_callback_agreement_support.php; the list is in
 * tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/group-access.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-group-controller.php';

function get_current_user_id() {
    return (int) $GLOBALS['route_policy_callback_user'];
}

function is_user_logged_in() {
    return (int) $GLOBALS['route_policy_callback_user'] > 0;
}

// A single site's super administrator is one who may delete users, as WordPress reports it: the site administrator.
function is_super_admin( $user_id = 0 ) {
    $user_id = $user_id ?: get_current_user_id();
    return (int) $user_id === 42;
}

function current_user_can( $capability ) {
    return $capability === 'manage_options' && (int) $GLOBALS['route_policy_callback_user'] === 42;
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

function groups_get_groupmeta( $group_id, $key = '', $single = true ) {
    return '';
}

function get_post( $post_id ) {
    return (int) $post_id === 1001 ? (object) [ 'ID' => 1001, 'post_type' => 'bp_group_page' ] : null;
}

function get_post_meta( $post_id, $key = '', $single = false ) {
    return $key === '_bp_group_id' ? 1001 : '';
}

$controller = ( new ReflectionClass( 'IARF_Group_Controller' ) )->newInstanceWithoutConstructor();

route_policy_agreement_run(
    'groups',
    static fn( array $entry ): bool => ( $entry['auth_class'] ?? '' ) === 'relationship'
        && in_array( $entry['resource']['type'] ?? '', [ 'group', 'group_page' ], true ),
    [
        'IARF_Group_Controller::check_group_access'       => static fn( object $request ) => $controller->check_group_access( $request ),
        'IARF_Group_Controller::check_group_member'       => static fn( object $request ) => $controller->check_group_member( $request ),
        'IARF_Group_Controller::check_group_admin'        => static fn( object $request ) => $controller->check_group_admin( $request ),
        'IARF_Group_Controller::check_page_admin'         => static fn( object $request ) => $controller->check_page_admin( $request ),
        'IARF_Group_Controller::check_docs_access'        => static fn( object $request ) => $controller->check_docs_access( $request ),
        'IARF_Group_Controller::check_docs_write_access'  => static fn( object $request ) => $controller->check_docs_write_access( $request ),
        'IARF_Group_Controller::check_docs_settings_access' => static fn( object $request ) => $controller->check_docs_settings_access( $request ),
    ]
);
