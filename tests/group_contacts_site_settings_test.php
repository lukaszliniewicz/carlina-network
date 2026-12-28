<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Admin > Contacts: the site switch and suppression, read and changed by
 * site administrators only, changed in the app only, guarded by a revision,
 * with the usage counts and the key status a site administrator needs.
 *
 *   php tests/group_contacts_site_settings_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once "{$inc}/contacts/class-group-contacts-site-service.php";
require_once "{$inc}/api/class-group-contacts-admin-controller.php";

function site_request( string $method, array $body = [] ): WP_REST_Request {
    $request = new WP_REST_Request( $method, '/iarf/v1/admin/contacts/settings' );
    if ( $body ) $request->set_json( $body );
    return $request;
}

/** Runs the permission callback, then the handler, as WordPress does. */
function site_call( IARF_Group_Contacts_Admin_Controller $controller, WP_REST_Request $request ) {
    $allowed = $controller->can_administer( $request );
    if ( true !== $allowed ) return $allowed;
    return 'GET' === $request->get_method() ? $controller->get_settings( $request ) : $controller->update_settings( $request );
}

function site_status( $result ): int {
    if ( $result instanceof WP_Error ) return (int) ( $result->get_error_data()['status'] ?? 0 );
    return $result instanceof WP_REST_Response ? $result->get_status() : 0;
}

$db = contacts_world();
unset( $GLOBALS['fixture_options'][ IARF_Group_Contacts_Settings::SITE_OPTION ] );
$controller = new IARF_Group_Contacts_Admin_Controller();
$admin = contacts_user( 1, 'Site Admin', [ 'manage_options' ] );
$member = contacts_user( 2, 'Member' );

// Who may read and change.
check_same( 401, site_status( site_call( $controller, site_request( 'GET' ) ) ), 'a visitor is refused' );
wp_set_current_user( $member );
check_same( 403, site_status( site_call( $controller, site_request( 'GET' ) ) ), 'a member who is not a site administrator is refused' );
check_same( 403, site_status( site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 0, 'available' => true ] ) ) ), 'a member cannot switch contacts on' );
check_same( '', (string) get_option( IARF_Group_Contacts_Settings::SITE_OPTION, '' ), 'the refused change left the switch unset' );

wp_set_current_user( $admin );
$read = site_call( $controller, site_request( 'GET' ) );
check_same( 200, site_status( $read ), 'a site administrator reads the settings' );
$data = $read->get_data();
check_same( 0, $data['revision'], 'a site that never saved here is at revision 0' );
check_same( false, $data['available'], 'contacts are off until switched on' );
check_same( true, $data['suppression']['enabled'], 'suppression is on unless switched off' );
check_same( 'derived', $data['suppression']['key'], 'without the constant the key is derived from AUTH_KEY' );
check_same( false, $data['suppression']['dedicated_key_rejected'], 'no dedicated key was offered' );
check_same( [ 'site' => 0, 'groups' => 0 ], $data['suppression']['kept_out'], 'nothing is kept out yet' );
check_same( [], $data['groups'], 'no group uses contacts yet' );
check_same( null, $data['updated_by'], 'nobody changed the settings here yet' );

// Agents and API clients read, never change.
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::AGENT );
check_same( 200, site_status( site_call( $controller, site_request( 'GET' ) ) ), 'an agent working for a site administrator reads the settings' );
$agent_write = site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 0, 'available' => true ] ) );
check_same( 403, site_status( $agent_write ), 'an agent cannot switch contacts on' );
check_same( 'contacts_settings_app_only', $agent_write->get_error_code(), 'the refusal says the app is the place' );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::API );
check_same( 403, site_status( site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 0, 'suppression' => false ] ) ) ), 'an API client cannot switch suppression off' );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );
check_same( '', (string) get_option( IARF_Group_Contacts_Settings::SITE_OPTION, '' ), 'nothing changed through an agent or API client' );

// Changing the switches.
$on = site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 0, 'available' => true ] ) );
check_same( 200, site_status( $on ), 'a site administrator switches contacts on in the app' );
check_same( true, $on->get_data()['available'], 'the answer shows contacts on' );
check_same( 1, $on->get_data()['revision'], 'the revision moved to 1' );
check_same( '1', get_option( IARF_Group_Contacts_Settings::SITE_OPTION ), 'the option phase 1 reads is set' );
check( IARF_Group_Contacts_Settings::site_available(), 'the site offers contacts' );
check_same( [ 'id' => 1, 'name' => 'Site Admin' ], $on->get_data()['updated_by'], 'the answer names who changed it' );
check( is_string( $on->get_data()['updated_at'] ) && '' !== $on->get_data()['updated_at'], 'the answer says when' );

$stale = site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 0, 'available' => false ] ) );
check_same( 409, site_status( $stale ), 'a stale revision is a conflict' );
check_same( 1, $stale->get_error_data()['current_revision'] ?? null, 'the conflict gives the current revision' );
check( IARF_Group_Contacts_Settings::site_available(), 'the stale change did nothing' );

$bad = [
    [ [ 'expected_revision' => 1, 'available' => 'yes' ], 'a string is not a boolean' ],
    [ [ 'expected_revision' => 1, 'available' => 1 ], 'a number is not a boolean' ],
    [ [ 'expected_revision' => 1, 'calendar' => 'off' ], 'a group setting cannot be changed here' ],
    [ [ 'expected_revision' => 1 ], 'an empty change is refused' ],
    [ [ 'expected_revision' => '1', 'available' => false ], 'a revision sent as a string is refused' ],
    [ [ 'available' => false ], 'a change without a revision is refused' ],
];
foreach ( $bad as [ $body, $why ] ) {
    check_same( 400, site_status( site_call( $controller, site_request( 'PATCH', $body ) ) ), $why );
}
check( IARF_Group_Contacts_Settings::site_available(), 'no refused change switched contacts off' );

$off = site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 1, 'suppression' => false ] ) );
check_same( 200, site_status( $off ), 'suppression can be switched off' );
check_same( false, $off->get_data()['suppression']['enabled'], 'the answer shows suppression off' );
check_same( false, $off->get_data()['suppression']['available'], 'with suppression off nothing is kept out' );
check_same( true, $off->get_data()['available'], 'switching suppression off left contacts on' );
check_same( 2, $off->get_data()['revision'], 'the revision moved to 2' );
$both = site_call( $controller, site_request( 'PATCH', [ 'expected_revision' => 2, 'suppression' => true, 'available' => true ] ) );
check_same( [ true, true, 3 ], [ $both->get_data()['available'], $both->get_data()['suppression']['enabled'], $both->get_data()['revision'] ], 'both switches change in one request' );

// Usage: groups with contacts on, and groups that hold records with contacts off.
contacts_group( 11, [ 'name' => 'International Engagement', 'slug' => 'international-engagement' ] );
contacts_group( 12, [ 'name' => 'Advocacy', 'slug' => 'advocacy' ] );
contacts_group( 13, [ 'name' => 'Old Working Group', 'slug' => 'old-working-group', 'enabled' => false ] );
contacts_group( 14, [ 'name' => 'Not Using It', 'enabled' => false ] );
$now = IARF_Group_Contacts_Store::now();
$table = IARF_Group_Contacts_Schema::table( 'contacts' );
foreach ( [ [ 11, null ], [ 11, null ], [ 11, $now ], [ 13, null ] ] as $i => [ $group_id, $deleted_at ] ) {
    $row = [ 'group_id' => $group_id, 'kind' => 'person', 'display_name' => "Person {$i}", 'sort_name' => "person {$i}", 'revision' => 1, 'created_by' => 1, 'created_at' => $now, 'updated_by' => 1, 'updated_at' => $now ];
    if ( null !== $deleted_at ) $row += [ 'deleted_at' => $deleted_at, 'deleted_by' => 1 ];
    check( false !== $db->insert( $table, $row ), "record {$i} stored" );
}
$usage = site_call( $controller, site_request( 'GET' ) )->get_data();
check_same( [ 'groups_enabled' => 2, 'records' => 3, 'trashed' => 1 ], $usage['totals'], 'the totals count enabled groups, records and the trash' );
// Groups without members, levels or settings of their own.
$no_access = static fn( int $general ): array => [ 'viewers' => 0, 'levels' => [], 'general_records' => $general, 'admins' => [], 'api_access' => 'read_write', 'api_full_until' => null, 'statement_required' => false ];
check_same(
    [
        [ 'id' => 11, 'name' => 'International Engagement', 'slug' => 'international-engagement', 'enabled' => true, 'records' => 2, 'trashed' => 1, 'official' => null ] + $no_access( 2 ),
        [ 'id' => 12, 'name' => 'Advocacy', 'slug' => 'advocacy', 'enabled' => true, 'records' => 0, 'trashed' => 0, 'official' => null ] + $no_access( 0 ),
        [ 'id' => 13, 'name' => 'Old Working Group', 'slug' => 'old-working-group', 'enabled' => false, 'records' => 1, 'trashed' => 0, 'official' => null ] + $no_access( 1 ),
    ],
    $usage['groups'],
    'groups using contacts come first by records, then a group that holds records with contacts off; a group with neither is left out'
);

// Who has access, per group: computed from the policy, nothing stored.
contacts_user( 21, 'Ann Admin' );
contacts_user( 22, 'Bo Viewer' );
contacts_user( 23, 'Cy Member' );
contacts_member( 11, 21, 'admin' );
contacts_member( 11, 22 );
contacts_member( 11, 23 );
contacts_member( 13, 22 );
contacts_configure( 11, [
    'api_access' => 'full',
    'api_full_until' => '2099-01-01 00:00:00',
    'statement' => 'What is written here stays here.',
    'statement_required' => true,
    'statement_version' => 1,
], [
    'view' => [ 'roles' => [], 'users' => [ 22 ] ],
    'edit' => [ 'roles' => [], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [] ],
] );
$confidential = contacts_label( 11, 'Confidential', [ 'rank' => 1 ] );
$secret = contacts_label( 11, 'Secret', [ 'rank' => 2 ] );
contacts_label( 11, 'Press' );
$records_11 = array_map( 'intval', $db->get_col( "SELECT id FROM {$table} WHERE group_id = 11 ORDER BY id" ) );
$map = IARF_Group_Contacts_Schema::table( 'label_map' );
$db->insert( $map, [ 'contact_id' => $records_11[0], 'label_id' => $confidential ] );
$db->insert( $map, [ 'contact_id' => $records_11[2], 'label_id' => $secret ] );
$access = site_call( $controller, site_request( 'GET' ) )->get_data()['groups'];
$group_11 = $access[0];
check_same( 11, $group_11['id'], 'the group with most records still comes first' );
check_same( 2, $group_11['viewers'], 'viewers counts the admin, who manages, and the one member named to view; the statement does not change it' );
check_same(
    [ [ 'rank' => 1, 'name' => 'Confidential', 'records' => 1 ], [ 'rank' => 2, 'name' => 'Secret', 'records' => 0 ] ],
    $group_11['levels'],
    'each level, lowest first, with its live records; a record in the trash and an ordinary label do not count'
);
check_same( 1, $group_11['general_records'], 'a live record with no level is General' );
check_same( [ [ 'id' => 21, 'name' => 'Ann Admin' ] ], $group_11['admins'], 'the group admins are named' );
check_same( [ 'full', '2099-01-01T00:00:00Z', true ], [ $group_11['api_access'], $group_11['api_full_until'], $group_11['statement_required'] ], 'with the agent setting, its end and whether the statement is required' );
check_same( 1, $access[2]['viewers'], 'a group with contacts off counts who would open them once switched on' );

// Accounts are read a group at a time and names all at once, not member by member (review, 5 December).
contacts_user( 24, 'Di Admin' );
contacts_user( 25, 'Ed Admin' );
contacts_user( 26, 'Flo Admin' );
contacts_member( 12, 24, 'admin' );
contacts_member( 12, 25, 'admin' );
contacts_member( 13, 26, 'admin' );
$GLOBALS['fixture_user_cache'] = [];
$GLOBALS['fixture_user_reads'] = 0;
$listed = site_call( $controller, site_request( 'GET' ) )->get_data()['groups'];
$admins_by_group = array_combine( array_column( $listed, 'id' ), array_column( $listed, 'admins' ) );
check_same( [ [ 'id' => 24, 'name' => 'Di Admin' ], [ 'id' => 25, 'name' => 'Ed Admin' ] ], $admins_by_group[12] ?? null, 'review: every group\'s admins are named' );
check_same( [ [ 'id' => 26, 'name' => 'Flo Admin' ] ], $admins_by_group[13] ?? null, 'review: a group with contacts off included' );
check( $GLOBALS['fixture_user_reads'] <= count( $listed ) + 1, 'review: accounts are read once per group listed, never once per member (' . $GLOBALS['fixture_user_reads'] . ' reads)' );

// An incomplete schema is reported, and the figures read from its new parts left out (second review).
$current_read = site_call( $controller, site_request( 'GET' ) )->get_data();
check_same( [ true, [] ], [ $current_read['schema_current'] ?? null, $current_read['schema_missing'] ?? null ], 'review 2: a complete schema is reported as current, with nothing missing' );
$db->pdo->exec( 'DROP TABLE ' . IARF_Group_Contacts_Schema::table( 'acknowledgements' ) );
$db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( 'labels' ) . ' DROP COLUMN `rank`' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
$partial_read = site_call( $controller, site_request( 'GET' ) )->get_data();
check_same( false, $partial_read['schema_current'] ?? null, 'review 2: an incomplete schema is reported as not current' );
check_same( [ IARF_Group_Contacts_Schema::table( 'acknowledgements' ), IARF_Group_Contacts_Schema::table( 'labels' ) . '.rank' ], $partial_read['schema_missing'] ?? null, 'review 2: naming the missing table and column' );
$partial_11 = array_values( array_filter( $partial_read['groups'] ?? [], static fn( $group ) => 11 === $group['id'] ) )[0] ?? [];
check_same( [ 'id', 'name', 'slug', 'enabled', 'records', 'trashed', 'official', 'admins' ], array_keys( $partial_11 ), 'review 2: each group keeps its counts and admins, without the figures the new parts hold' );
check_same( [ [ 'id' => 21, 'name' => 'Ann Admin' ] ], $partial_11['admins'] ?? null, 'review 2: the admins are still named' );
IARF_Group_Contacts_Schema::install();
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, IARF_Group_Contacts_Schema::DB_VERSION );
check( array_key_exists( 'viewers', site_call( $controller, site_request( 'GET' ) )->get_data()['groups'][0] ?? [] ), 'review 2: and the figures come back once it is complete' );

// Suppression counts.
IARF_Group_Contacts_Suppression::suppress( IARF_Group_Contacts_Suppression::SITE_WIDE, 'erased@example.org', IARF_Group_Contacts_Suppression::ERASED );
IARF_Group_Contacts_Suppression::suppress( 11, 'objected@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
IARF_Group_Contacts_Suppression::suppress( 12, 'objected@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
check_same( [ 'site' => 1, 'groups' => 2 ], site_call( $controller, site_request( 'GET' ) )->get_data()['suppression']['kept_out'], 'kept-out addresses are counted site-wide and per group' );

finish( 'group_contacts_site_settings_test' );
