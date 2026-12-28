<?php

/**
 * The group contacts route callbacks and the policy kernel agree, or the pair is listed.
 *
 *   php tests/route_policy_callback_agreement_contacts_test.php
 *
 * Family "contacts": the group contacts routes (iarf/v1/groups/{id}/contacts and the settings collection). The real
 * IARF_Group_Contacts_Controller and IARF_Group_Contacts_Admin_Controller decide over the in-memory group world of the
 * contacts fixture, which holds the matrix's accounts and groups: group 1001 (private; members 33, moderator 34,
 * administrator 35) and group 1002 (private; administrator 36). The settings are the defaults with contacts switched on.
 * The rules are in tests/fixtures/route_policy_callback_agreement_support.php; the list is in
 * tests/fixtures/route-policy-known-differences.json.
 */

declare(strict_types=1);

require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';

$contacts_inc = __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts';
foreach ( [ 'records-service', 'entries-service', 'labels-service', 'settings-service', 'changes-service' ] as $contacts_file ) {
    require_once $contacts_inc . '/class-group-contacts-' . $contacts_file . '.php';
}
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-group-contacts-controller.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-group-contacts-admin-controller.php';
require_once __DIR__ . '/fixtures/route_policy_callback_agreement_support.php';

contacts_world();
contacts_group( 1001, [ 'status' => 'private' ] );
contacts_group( 1002, [ 'status' => 'private' ] );
contacts_user( 31, 'Pending account', [], '', 'pending' );
contacts_user( 32, 'Member without relation' );
contacts_user( 33, 'Group member' );
contacts_member( 1001, 33 );
contacts_user( 34, 'Group moderator' );
contacts_member( 1001, 34, 'mod' );
contacts_user( 35, 'Group administrator' );
contacts_member( 1001, 35, 'admin' );
contacts_user( 36, 'Parent group administrator' );
contacts_member( 1002, 36, 'admin' );
contacts_user( 37, 'Owner' );
contacts_user( 38, 'Topic guest' );
contacts_user( 39, 'Course author' );
contacts_user( 40, 'Course staff' );
contacts_user( 41, 'Editor', [ 'edit_posts' ] );
contacts_user( 42, 'Site administrator', [ 'edit_posts', 'edit_others_posts', 'manage_options', 'bp_moderate' ] );

$controller = new IARF_Group_Contacts_Controller();
$admin_controller = new IARF_Group_Contacts_Admin_Controller();

/**
 * Answers the controller's permission method for the acting account of the runner. The fixture reads the acting
 * account from its own global, so the account is set here before the call.
 */
function contacts_callback_answer( object $controller, string $method, object $request ): bool {
    wp_set_current_user( (int) $GLOBALS['route_policy_callback_user'] );
    $result = $controller->{$method}( $request );
    return route_policy_agreement_answer( $result );
}

$answers = [];
foreach ( [ 'can_view', 'can_edit', 'can_manage', 'can_steward', 'can_administer', 'can_acknowledge' ] as $method ) {
    $answers[ 'IARF_Group_Contacts_Controller::' . $method ] = static fn( object $request ) => contacts_callback_answer( $controller, $method, $request );
}
foreach ( [ 'can_administer', 'can_change_official', 'can_read_official' ] as $method ) {
    $answers[ 'IARF_Group_Contacts_Admin_Controller::' . $method ] = static fn( object $request ) => contacts_callback_answer( $admin_controller, $method, $request );
}

route_policy_agreement_run(
    'contacts',
    static fn( array $entry ): bool => str_starts_with( (string) $entry['permission_callback'], 'IARF_Group_Contacts_Controller::' )
        || str_starts_with( (string) $entry['permission_callback'], 'IARF_Group_Contacts_Admin_Controller::' ),
    $answers
);
