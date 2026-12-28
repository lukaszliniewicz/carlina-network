<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Official records, phase 3e: schema 5, agents acting for official records,
 * the stewards' sharing switch and the site administrators' review of what
 * stewards share, a site administrator's records outside groups, the history
 * of writes to the source with undo, its retention and erasure, and the
 * on-site notices to site administrators with their texts and catalogue
 * entries.
 *
 * The provider is the writable fake, which checks every argument the Network
 * sends; the Network must never call it inside a transaction.
 *
 *   php tests/group_contacts_officials_3e_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/fixtures/group_contacts_fake_provider.php';

const G = 5;
const PLAIN = 6;
const SITE_ADMIN = 1;
const GROUP_ADMIN = 2;
const STEWARD = 3;
const MEMBER = 4;
const OTHER_ADMIN = 7;
const LOCK = 'wp_iarf_gc_reconcile_5';

define( 'IARF_GROUP_CONTACTS_HMAC_KEY', 'fixture-dedicated-key-0123456789abcdef' );
$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-3e-log' );
ini_set( 'error_log', $error_log );

// --- BuddyPress notifications and the delivery ledger, as the Network calls them ---

function bp_notifications_add_notification( $args ) {
    $GLOBALS['notices'][] = $args;
    return count( $GLOBALS['notices'] );
}
function bp_notifications_delete_all_notifications_by_type( $item_id, $component_name, $component_action = false, $secondary_item_id = null ) {
    $GLOBALS['notices_deleted'][] = [ (int) $item_id, $component_name, $component_action ];
    $GLOBALS['notices'] = array_values( array_filter( $GLOBALS['notices'], static fn( $notice ) => ! ( (int) $notice['item_id'] === (int) $item_id && $notice['component_name'] === $component_name && ( false === $component_action || $notice['component_action'] === $component_action ) ) ) );
    return true;
}
function bp_core_current_time() { return gmdate( 'Y-m-d H:i:s' ); }
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) {
    $key = "{$source_type}:{$source_id}:{$recipient_id}:{$channel}";
    $GLOBALS['ledger_calls'][] = $key;
    if ( isset( $GLOBALS['ledger'][ $key ] ) ) return true;
    $GLOBALS['ledger'][ $key ] = true;
    return false !== $callback();
}
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity' ) {
    $GLOBALS['channel_checks'][] = [ (int) $user_id, $channel, $group_id, $context ];
    return ! in_array( (int) $user_id, $GLOBALS['in_app_off'], true );
}
function get_users( $args ) {
    $GLOBALS['get_users_args'][] = $args;
    $ids = [];
    foreach ( $GLOBALS['fixture_users'] as $id => $user ) {
        if ( in_array( $args['capability'] ?? '', $user['caps'], true ) ) $ids[] = (string) $id;
    }
    return array_slice( $ids, 0, (int) ( $args['number'] ?? 50 ) );
}

/** @var Group_Contacts_Fake_Writable_Provider|Group_Contacts_Fake_Provider|null */
$GLOBALS['officials_fake'] = null;

/** A site with an official group, its steward, three records from the fake, reconciled, and no notices. */
function officials_world( bool $writable = true ): Group_Contacts_Fake_Provider {
    contacts_world();
    IARF_Group_Contacts_Providers::reset_for_tests();
    IARF_Group_Contacts_Official_Store::forget();
    $GLOBALS['notices'] = $GLOBALS['notices_deleted'] = $GLOBALS['ledger'] = $GLOBALS['ledger_calls'] = [];
    $GLOBALS['channel_checks'] = $GLOBALS['get_users_args'] = $GLOBALS['in_app_off'] = [];
    $fake = $writable ? new Group_Contacts_Fake_Writable_Provider( 'fake' ) : new Group_Contacts_Fake_Provider( 'fake' );
    $GLOBALS['officials_fake'] = $fake;
    add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) {
        if ( 1 === $version ) $registry::register( $GLOBALS['officials_fake'] );
    }, 10, 2 );
    do_action( 'plugins_loaded' );
    $fake->scope_list = [ '7' => [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ] ];
    contacts_group( G, [ 'name' => 'Peace' ] );
    contacts_group( PLAIN, [ 'name' => 'Plain' ] );
    contacts_user( SITE_ADMIN, 'Sam Site', [ 'manage_options' ] );
    contacts_user( GROUP_ADMIN, 'Gale Admin' );
    contacts_user( STEWARD, 'Stella Steward' );
    contacts_user( MEMBER, 'Mo Member' );
    contacts_user( OTHER_ADMIN, 'Olga Other', [ 'manage_options' ] );
    contacts_member( G, SITE_ADMIN, 'admin' );
    contacts_member( G, GROUP_ADMIN, 'admin' );
    contacts_member( G, STEWARD );
    contacts_member( G, MEMBER );
    contacts_member( PLAIN, GROUP_ADMIN, 'admin' );
    contacts_configure( G, [], [ 'edit' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );
    IARF_Group_Contacts_Official_Store::insert_designation( G, 'fake', [ '7' ], [ '7' => 'UN Advocacy' ], SITE_ADMIN );
    IARF_Group_Contacts_Official_Store::replace_stewards( G, [ SITE_ADMIN, STEWARD ] );

    $fake->person( '1', 'Ada Example', [ 'emails' => [ 'ada@example.org' ], 'country' => 'GB' ], [ '7' ] );
    $fake->person( '2', 'Mem Ber', [ 'emails' => [ 'mem@example.org' ] ], [ '7' ] );
    $fake->records['contact:2']['admin_only'] = true;
    $fake->person( '30', 'Ida Individual', [ 'emails' => [ 'ida@example.org' ] ] );
    $fake->records['contact:30']['admin_only'] = true;
    $fake->person( '31', 'Ivo Individual' );
    $fake->records['contact:31']['admin_only'] = true;
    $fake->organisation( '9', 'Example Foundation', [ 'emails' => [ 'info@example.org' ] ], [ '7' ] );
    check_same( 'ok', IARF_Group_Contacts_Reconcile::run_group( G, 200 )['status'], 'the official group is filled' );
    $fake->calls = [];
    update_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION, '0' );
    register_controllers();
    as_user( STEWARD );
    return $fake;
}

function as_user( int $user_id, string $origin = IARF_Group_Contacts_Request_Origin::APP ): void {
    wp_set_current_user( $user_id );
    IARF_Group_Contacts_Request_Origin::override( $origin );
}

function set_switch( bool $on ): void {
    update_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION, $on ? '1' : '0' );
}

/** The group's own switch letting its stewards share members' and individuals' records. */
function set_stewards_share( bool $on ): void {
    $GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'stewards_share' => $on ? 1 : 0 ], [ 'group_id' => G ] );
    IARF_Group_Contacts_Official_Store::forget( G );
}

function set_api_access( string $access ): void {
    contacts_configure( G, [ 'api_access' => $access, 'api_full_until' => null ] );
    IARF_Group_Contacts_Settings::forget( G );
}

function status_of( $result ): int {
    if ( $result instanceof WP_Error ) return (int) ( $result->get_error_data()['status'] ?? 0 );
    return $result instanceof WP_REST_Response ? $result->get_status() : 0;
}

function data_of( $result, string $key ) {
    return $result instanceof WP_Error ? ( $result->get_error_data()[ $key ] ?? null ) : null;
}

function response_data( $result ) {
    return $result instanceof WP_REST_Response ? $result->get_data() : $result;
}

function outcome( $result ): string {
    return $result instanceof WP_Error ? $result->get_error_code() . ' ' . status_of( $result ) : 'ok';
}

function mirror( string $key ): int {
    return (int) ( IARF_Group_Contacts_Official_Store::links( G, 'fake' )[ $key ]['contact_id'] ?? 0 );
}

function contact_row( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
    return is_array( $row ) ? $row : null;
}

function link_raw( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . " WHERE contact_id = {$contact_id}", ARRAY_A );
    return is_array( $row ) ? $row : null;
}

/** @return list<array<string,mixed>> */
function change_rows( string $action, int $group_id = G ): array {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        'SELECT id, object_type, object_id, changed_fields, via, user_id FROM %i WHERE group_id = %d AND action = %s ORDER BY id ASC',
        IARF_Group_Contacts_Schema::table( 'changes' ),
        $group_id,
        $action
    ), ARRAY_A );
}

function sharing_of( string $type, string $id ): ?array {
    return IARF_Group_Contacts_Official_Store::sharing_for( G, 'fake', $type, $id );
}

/** @return list<array<string,mixed>> Every history row as the store reads it, oldest first. */
function history(): array {
    global $wpdb;
    $ids = $wpdb->get_col( 'SELECT id FROM ' . IARF_Group_Contacts_Schema::table( 'official_history' ) . ' ORDER BY id ASC' );
    return array_values( array_map( static fn( $id ) => IARF_Group_Contacts_Official_History::get( (int) $id ), (array) $ids ) );
}

function last_history(): ?array {
    $rows = history();
    return $rows ? $rows[ count( $rows ) - 1 ] : null;
}

function clear_due(): void {
    $GLOBALS['wpdb']->query( 'UPDATE ' . IARF_Group_Contacts_Schema::table( 'official' ) . ' SET due_at = NULL' );
    IARF_Group_Contacts_Official_Store::forget();
}

function is_due( int $group_id = G ): bool {
    IARF_Group_Contacts_Official_Store::forget( $group_id );
    return null !== IARF_Group_Contacts_Official_Store::get( $group_id )['due_at'];
}

/** @return list<array<string,mixed>> The notices standing now, of one action. */
function notices_of( string $action ): array {
    return array_values( array_filter( $GLOBALS['notices'], static fn( $notice ) => $action === $notice['component_action'] ) );
}

/** @return list<int> Who holds a notice of this action about this row. */
function notice_users( string $action, int $sharing_id ): array {
    $users = array_map( static fn( $notice ) => (int) $notice['user_id'], array_filter( notices_of( $action ), static fn( $notice ) => $sharing_id === (int) $notice['item_id'] ) );
    sort( $users );
    return array_values( $users );
}

/** One request to the group controller, permission callback first, as REST runs it. */
function group_route( string $method, string $route, array $params = [], array $body = [] ) {
    $controller = new IARF_Group_Contacts_Controller();
    foreach ( $GLOBALS['fixture_routes'] as $registered ) {
        if ( '/groups/(?P<id>\d+)' . $route !== $registered['route'] ) continue;
        foreach ( $registered['args'] as $handler ) {
            if ( $method !== $handler['methods'] ) continue;
            $request = rest_request_for( $method, $registered['route'], $params + [ 'id' => G ], $body );
            $allowed = $controller->{$handler['permission_callback'][1]}( $request );
            if ( true !== $allowed ) return $allowed;
            return $controller->{$handler['callback'][1]}( $request );
        }
    }
    throw new RuntimeException( "No route {$method} {$route}" );
}

function admin_route( string $permission, string $handler, string $method, array $params = [], array $body = [] ) {
    $controller = new IARF_Group_Contacts_Admin_Controller();
    $request = rest_request_for( $method, registered_route( $handler, $method ), $params, $body );
    $allowed = $controller->$permission( $request );
    if ( true !== $allowed ) return $allowed;
    return $controller->$handler( $request );
}

function register_controllers(): void {
    ( new IARF_Group_Contacts_Controller() )->register_routes();
    ( new IARF_Group_Contacts_Admin_Controller() )->register_routes();
}

function clean( Group_Contacts_Fake_Provider $fake, string $where ): void {
    check_same( [], $fake->in_transaction, "the provider was never called inside a transaction ({$where})" );
    if ( $fake instanceof Group_Contacts_Fake_Writable_Provider ) check_same( [], $fake->argument_faults, "every argument the Network sent kept to contract 3d ({$where})" );
}

/** @return array{role:string,user_id:int} */
function actor( string $role, int $user_id ): array {
    return [ 'role' => $role, 'user_id' => $user_id ];
}

// =========================================================================
// Schema 5
// =========================================================================

$fake = officials_world();
$db = $GLOBALS['wpdb'];
$official_table = IARF_Group_Contacts_Schema::table( 'official' );
$sharing_table = IARF_Group_Contacts_Schema::table( 'sharing' );
$history_table = IARF_Group_Contacts_Schema::table( 'official_history' );
check_same( '6', IARF_Group_Contacts_Schema::DB_VERSION, 'the contacts schema is at version 6' );
check( in_array( 'stewards_share', $db->columns( $official_table ), true ), 'an official group says whether its stewards may share members\' and individuals\' records' );
check_same( [], array_values( array_diff( [ 'steward_shared', 'reviewed_by', 'reviewed_at', 'created_role' ], $db->columns( $sharing_table ) ) ), 'a sharing row says whether a steward shared it, who reviewed it, and in which role it was made' );
check_same(
    [ 'id', 'group_id', 'contact_id', 'provider', 'external_type', 'external_id', 'display_name', 'fields_before', 'fields_after', 'revision_before', 'revision_after', 'user_id', 'role', 'via', 'created_at', 'undo_of', 'undone_by', 'undone_at' ],
    $db->columns( $history_table ),
    'the history table has its columns'
);
check_same( false, IARF_Group_Contacts_Official_Store::get( G )['stewards_share'], 'a new designation lets no steward share them' );

// An installation at version 4: no history table, none of the five columns,
// and sharing rows made by a site administrator and by a steward.
$db->pdo->exec( "DROP TABLE {$history_table}" );
$db->pdo->exec( "ALTER TABLE {$official_table} DROP COLUMN stewards_share" );
foreach ( [ 'steward_shared', 'reviewed_by', 'reviewed_at', 'created_role' ] as $column ) $db->pdo->exec( "ALTER TABLE {$sharing_table} DROP COLUMN {$column}" );
foreach ( [ '30' => [ 'exclude', SITE_ADMIN ], '31' => [ 'request', STEWARD ] ] as $external_id => [ $mode, $maker ] ) {
    $db->insert( $sharing_table, [ 'group_id' => G, 'provider' => 'fake', 'external_type' => 'contact', 'external_id' => (string) $external_id, 'mode' => $mode, 'display_name' => 'Before 5', 'created_by' => $maker, 'created_at' => IARF_Group_Contacts_Store::now() ] );
}
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '4' );
check_same( [ $history_table, "{$official_table}.stewards_share", "{$sharing_table}.steward_shared", "{$sharing_table}.reviewed_by", "{$sharing_table}.reviewed_at", "{$sharing_table}.created_role" ], IARF_Group_Contacts_Schema::missing(), 'version 4 lacks the history table and the five columns, each named' );
$db->fail_schema = $history_table;
IARF_Group_Contacts_Schema::maybe_install();
check_same( [ '4', [ $history_table ] ], [ get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), IARF_Group_Contacts_Schema::missing() ], 'a table that could not be created leaves the version at 4' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( [ '6', [] ], [ get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), IARF_Group_Contacts_Schema::missing() ], 'the next request creates it and reaches version 6' );
check_same( [ 'site_admin', 'steward' ], [ sharing_of( 'contact', '30' )['created_role'], sharing_of( 'contact', '31' )['created_role'] ], 'rows from before take, once, the role their maker holds at the upgrade' );
IARF_Group_Contacts_Official_Store::forget( G );
check_same( false, IARF_Group_Contacts_Official_Store::get( G )['stewards_share'], 'an official group from before is upgraded with the switch off' );

// =========================================================================
// Agents acting for official records
// =========================================================================

$fake = officials_world();
register_controllers();
$ada_id = mirror( 'contact:1' );
$mem_id = mirror( 'contact:2' );
// Only the group admin is in the edit audience: a steward edits as a steward.
contacts_configure( G, [], [ 'edit' => [ 'roles' => [], 'users' => [ GROUP_ADMIN ] ] ] );
IARF_Group_Contacts_Settings::forget( G );

foreach ( [
    'a steward in the app'                                     => [ STEWARD, 'app', true, 'full', false, true ],
    'a steward\'s agent, site switch off'                      => [ STEWARD, 'agent', false, 'full', false, false ],
    'a steward\'s agent, the group gives agents add and edit'   => [ STEWARD, 'agent', true, 'read_write', false, false ],
    'a steward\'s agent, full rights and the site switch on'   => [ STEWARD, 'agent', true, 'full', true, true ],
    'a steward\'s API client, full rights and the site switch on' => [ STEWARD, 'api', true, 'full', true, true ],
    'a site administrator\'s agent, site switch off'           => [ SITE_ADMIN, 'agent', false, 'read_write', false, true ],
    'a site administrator\'s agent, site switch on'            => [ SITE_ADMIN, 'agent', true, 'read_write', true, true ],
    'a member\'s agent, full rights and the site switch on'    => [ MEMBER, 'agent', true, 'full', false, false ],
] as $who => [ $user_id, $via, $switch, $access, $allowed, $edits ] ) {
    set_switch( $switch );
    set_api_access( $access );
    $policy = contacts_policy( G, $user_id, $via );
    check_same( $allowed, $policy->official_agent_allowed(), "{$who}: may act for official records through an agent" );
    check_same( 'app' === $via ? null !== $policy->steward_role() : $allowed, $policy->can_steward(), "{$who}: may act as a steward on this route" );
    check_same( $edits, $policy->can_edit(), "{$who}: edits records as a steward, or as the group's admin" );
}

// The stewards' routes: refused to an agent that may not act, in the new words.
set_switch( false );
set_api_access( 'full' );
as_user( STEWARD, 'agent' );
$refused = group_route( 'GET', '/contacts/official' );
check_same(
    [ 'contacts_steward_app_only', 403, 'Agents and connected apps can do this only where the site lets agents change official records and, for a steward\'s agent, the group gives agents full rights.' ],
    [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ],
    'a steward\'s agent is refused while the site switch is off'
);
set_switch( true );
$view = response_data( group_route( 'GET', '/contacts/official' ) );
check_same( [ 'steward', false ], [ $view['role'] ?? null, $view['may_share_admin_only'] ?? null ], 'with the switch on and full rights, the steward\'s agent reads the steward view' );
check_same( true, response_data( group_route( 'GET', '/contacts' ) )['rights']['steward'] ?? null, 'and the list says it may act as a steward' );
check_same( false, response_data( group_route( 'GET', '/contacts' ) )['rights']['share_admin_only'] ?? null, 'but not share members\' and individuals\' records' );
set_api_access( 'read_write' );
check_error( group_route( 'GET', '/contacts/official' ), 'contacts_steward_app_only', 'a steward\'s agent in a group that gives agents only add and edit is refused' );
set_api_access( 'read' );
check_error( group_route( 'POST', '/contacts/official/search', [], [ 'text' => 'Ada' ] ), 'contacts_steward_app_only', 'so is one in a group whose agents may only read' );
set_api_access( 'off' );
$refused = group_route( 'GET', '/contacts/official' );
check_same( [ 'contacts_not_found', 404 ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'read', status_of( $refused ) ], 'and one in a group closed to agents meets the group\'s own refusal first: there is nothing to see' );

// A steward's allowed agent searches, includes and links as the steward does in the app.
set_api_access( 'full' );
$fake->person( '40', 'Pat Partner', [ 'emails' => [ 'pat@example.org' ] ] );
$fake->person( '41', 'Lou Linked' );
$fake->hits = [ [ 'type' => 'contact', 'id' => '40', 'kind' => 'person', 'display_name' => 'Pat Partner', 'organisation_name' => '', 'country' => '', 'admin_only' => false, 'emails' => [] ] ];
$fake->calls = [];
$found = response_data( group_route( 'POST', '/contacts/official/search', [], [ 'text' => 'Pat' ] ) );
check_same( [ [ '40' ], [ 'Pat', '', actor( 'steward', STEWARD ), 10 ] ], [ array_map( static fn( $hit ) => $hit['id'], $found ), $fake->calls_of( 'search' )[0] ?? null ], 'the agent searches as the steward' );
check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '40', 'mode' => 'include' ] ) ), 'includes a record' );
check_same( [ 'include', false, STEWARD ], [ sharing_of( 'contact', '40' )['mode'], sharing_of( 'contact', '40' )['steward_shared'], sharing_of( 'contact', '40' )['created_by'] ], 'an ordinary record, not marked for review' );
check_same( [ 'agent', (string) STEWARD ], [ change_rows( 'sharing_include' )[0]['via'] ?? null, change_rows( 'sharing_include' )[0]['user_id'] ?? null ], 'the change log keeps the agent\'s route' );
$lou_id = contacts_record( G, 'Lou Local' );
$linked = group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $lou_id ], [ 'type' => 'contact', 'external_id' => '41' ] );
check_same( [ 'ok', 'Lou Linked' ], [ outcome( $linked ), response_data( $linked )['display_name'] ?? null ], 'and links a group record' );
check_same( [ 'include', STEWARD, false ], [ sharing_of( 'contact', '41' )['mode'], sharing_of( 'contact', '41' )['created_by'], sharing_of( 'contact', '41' )['steward_shared'] ], 'the include the link writes is the steward\'s' );
check_same( 'agent', change_rows( 'linked' )[0]['via'] ?? null, 'logged with the agent\'s route' );

// A site administrator's agent in a group whose agents may only read writes nothing there.
set_api_access( 'read' );
as_user( SITE_ADMIN, 'agent' );
check_same( 'ok', outcome( group_route( 'GET', '/contacts/official' ) ), 'a site administrator\'s agent reads the official view in a group whose agents may read' );
$calls = count( $fake->calls );
$refused = group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'include' ] );
check_same( 'contacts_forbidden 403', outcome( $refused ), 'but includes nothing there' );
check_same( 'contacts_forbidden 403', outcome( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => 1 ] ) ), 'removes nothing' );
check_same( 'contacts_forbidden 403', outcome( group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $ada_id ], [ 'type' => 'contact', 'external_id' => '1' ] ) ), 'and links nothing' );
check_same( [ $calls, null ], [ count( $fake->calls ), sharing_of( 'contact', '31' ) ], 'and the provider was not asked to change anything' );

// Writing through as an allowed agent: the provider receives the person's role; the Network keeps the route.
set_api_access( 'full' );
as_user( STEWARD, 'agent' );
$service = new IARF_Group_Contacts_Records_Service();
$fake->calls = [];
$saved = $service->update( contacts_policy( G, STEWARD, 'agent' ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Agent' ] );
check_same( 'Ada Agent', $saved['display_name'] ?? null, 'a steward\'s allowed agent writes a linked record\'s name through' );
check_same( [ [ 'ref' => [ 'type' => 'contact', 'id' => '1' ], 'fields' => [ 'display_name' => 'Ada Agent' ], 'expected_revision' => 1, 'actor' => actor( 'steward', STEWARD ) ] ], $fake->updates(), 'the provider receives the steward as the actor' );
check_same( [ 'steward', 'agent', STEWARD ], [ last_history()['role'] ?? null, last_history()['via'] ?? null, last_history()['user_id'] ?? null ], 'and the history keeps the role, the agent\'s route and the person' );
check_error( $service->update( contacts_policy( G, STEWARD, 'agent' ), $mem_id, (int) contact_row( $mem_id )['revision'], [ 'country' => 'FR' ] ), 'contacts_field_official', 'a steward\'s agent never writes a member\'s record' );
set_switch( false );
check_error( $service->update( contacts_policy( G, STEWARD, 'agent' ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Off' ] ), 'contacts_forbidden', 'with the site switch off a steward outside the edit audience edits nothing through an agent' );
contacts_configure( G, [], [ 'edit' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );
IARF_Group_Contacts_Settings::forget( G );
check_error( $service->update( contacts_policy( G, STEWARD, 'agent' ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Off' ] ), 'contacts_field_official', 'with the site switch off the agent writes nothing through' );
set_switch( true );
as_user( SITE_ADMIN, 'agent' );
$saved = $service->update( contacts_policy( G, SITE_ADMIN, 'agent' ), $mem_id, (int) contact_row( $mem_id )['revision'], [ 'country' => 'NO' ] );
check_same( [ 'NO', actor( 'site_admin', SITE_ADMIN ), 'agent' ], [ $saved['country'] ?? null, $fake->updates()[ count( $fake->updates() ) - 1 ]['actor'] ?? null, last_history()['via'] ?? null ], 'a site administrator\'s agent writes a member\'s record through, as site_admin' );
clean( $fake, 'agents' );

// =========================================================================
// The stewards' sharing switch
// =========================================================================

$fake = officials_world();
register_controllers();
as_user( SITE_ADMIN );
$revision = IARF_Group_Contacts_Official_Store::get( G )['revision'];
$designate = static fn( array $extra ) => admin_route( 'can_change_official', 'designate', 'PUT', [ 'group_id' => G ], [ 'expected_revision' => IARF_Group_Contacts_Official_Store::get( G )['revision'], 'provider' => 'fake', 'scopes' => [ '7' ], 'stewards' => [ SITE_ADMIN, STEWARD ] ] + $extra );
foreach ( [ 'yes', 1, null ] as $wrong ) {
    $refused = $designate( [ 'stewards_share_admin_only' => $wrong ] );
    check_same(
        [ 'contacts_invalid', 400, 'stewards_share_admin_only', 'Say whether stewards may share members\' and individuals\' records, as true or false.' ],
        [ $refused instanceof WP_Error ? $refused->get_error_code() : 'saved', status_of( $refused ), data_of( $refused, 'field' ), $refused instanceof WP_Error ? $refused->get_error_message() : '' ],
        'the switch is a JSON boolean only, not ' . json_encode( $wrong )
    );
}
$view = response_data( $designate( [ 'stewards_share_admin_only' => true ] ) );
check_same( [ true, $revision + 1 ], [ $view['official']['stewards_share_admin_only'] ?? null, $view['official']['revision'] ?? null ], 'a site administrator lets the group\'s stewards share them: a new revision' );
check_same( 'stewards_share', change_rows( 'official_changed' )[0]['changed_fields'] ?? null, 'logged as a change of stewards_share' );
$view = response_data( $designate( [] ) );
check_same( [ true, $revision + 1 ], [ $view['official']['stewards_share_admin_only'], $view['official']['revision'] ], 'left out, the switch stays as it is and nothing is saved' );
$view = response_data( $designate( [ 'stewards_share_admin_only' => true ] ) );
check_same( $revision + 1, $view['official']['revision'], 'sent again as it stands, nothing is saved' );
$view = response_data( $designate( [ 'stewards_share_admin_only' => false ] ) );
check_same( [ false, $revision + 2 ], [ $view['official']['stewards_share_admin_only'], $view['official']['revision'] ], 'and switched off again' );
$new = ( new IARF_Group_Contacts_Official_Service() )->designate( PLAIN, 0, 'fake', [ '7' ], [ GROUP_ADMIN ], SITE_ADMIN, true );
check_same( true, $new['official']['stewards_share_admin_only'] ?? null, 'a new official group can start with the switch on' );
check_same( 'provider,scopes,stewards,stewards_share', change_rows( 'official_set', PLAIN )[0]['changed_fields'] ?? null, 'which its log names' );
$new = ( new IARF_Group_Contacts_Official_Service() )->designate( PLAIN, 1, 'fake', [ '7' ], [ GROUP_ADMIN ], SITE_ADMIN );
check_same( [ true, 1 ], [ $new['official']['stewards_share_admin_only'], $new['official']['revision'] ], 'and a later save that does not say keeps it' );

// Switch off: a steward asks for a member's record, and a site administrator is told.
as_user( STEWARD );
$official_view = static fn() => response_data( group_route( 'GET', '/contacts/official' ) );
check_same( false, $official_view()['may_share_admin_only'], 'the steward view says the steward may not share them' );
check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'request' ] ) ), 'a steward asks for an individual\'s record' );
$request_id = sharing_of( 'contact', '30' )['id'];
check_same( 'contacts_official_admin_only', group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'include' ] )->get_error_code(), 'and may not include one' );

// Switch on.
set_stewards_share( true );
check_same( true, $official_view()['may_share_admin_only'], 'the steward view says the steward may share them now' );
check_same( true, response_data( group_route( 'GET', '/contacts' ) )['rights']['share_admin_only'], 'and so do the rights' );
$calls = count( $fake->calls );
$refused = group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'request' ] );
check_same( [ 'contacts_request_not_needed', 400, $calls ], [ $refused->get_error_code(), status_of( $refused ), count( $fake->calls ) ], 'a request is not needed, and the source is not asked' );
$view = $official_view();
check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'include' ] ) ), 'a steward includes an individual\'s record' );
$included = sharing_of( 'contact', '31' );
check_same( [ 'include', true, STEWARD, null, null, null ], [ $included['mode'], $included['steward_shared'], $included['created_by'], $included['approved_by'], $included['reviewed_by'], $included['reviewed_at'] ], 'marked as shared by a steward, waiting for review' );
$row = array_values( array_filter( $official_view()['sharing'], static fn( $row ) => '31' === $row['external_id'] ) )[0];
check_same( [ true, null, null ], [ $row['steward_shared'], $row['reviewed_by'], $row['reviewed_at'] ], 'and the steward view shows it so' );
check_same( [ SITE_ADMIN, OTHER_ADMIN ], notice_users( 'contacts_steward_shared', $included['id'] ), 'every site administrator gets a notice' );

check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'include' ] ) ), 'a steward includes over the pending request' );
$decided = sharing_of( 'contact', '30' );
check_same( [ $request_id, 'include', STEWARD, STEWARD, true ], [ $decided['id'], $decided['mode'], $decided['created_by'], $decided['approved_by'], $decided['steward_shared'] ], 'which decides the request: who asked stays, the steward decided' );
check_same( 1, count( change_rows( 'request_approved' ) ), 'logged as an approval' );
check_same( [ [], [ SITE_ADMIN, OTHER_ADMIN ] ], [ notice_users( 'contacts_request', $request_id ), notice_users( 'contacts_steward_shared', $request_id ) ], 'the request\'s notices go and the include is announced' );

check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'contact_id' => $mem_id, 'mode' => 'exclude' ] ) ), 'a steward keeps out a member\'s record the group holds' );
check_same( [ 'exclude', false ], [ sharing_of( 'contact', '2' )['mode'], sharing_of( 'contact', '2' )['steward_shared'] ], 'an exclude is never marked shared' );
check_same( [], notice_users( 'contacts_steward_shared', sharing_of( 'contact', '2' )['id'] ), 'and announces nothing' );
check_same( 'ok', outcome( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => sharing_of( 'contact', '2' )['id'] ] ) ), 'a steward removes the exclude of a member\'s record' );
$removed_id = $included['id'];
check_same( 'ok', outcome( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => $removed_id ] ) ), 'and the include of an individual\'s record' );
check_same( [ null, [] ], [ sharing_of( 'contact', '31' ), notice_users( 'contacts_steward_shared', $removed_id ) ], 'whose notices go with it' );

// Linking to a member's record.
$fake->person( '32', 'Lin Individual', [ 'emails' => [ 'lin@example.org' ] ] );
$fake->records['contact:32']['admin_only'] = true;
$lin_id = contacts_record( G, 'Lin Local' );
$linked = group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $lin_id ], [ 'type' => 'contact', 'external_id' => '32' ] );
check_same( [ 'ok', 'Lin Individual' ], [ outcome( $linked ), response_data( $linked )['display_name'] ?? null ], 'a steward links a group record to an individual\'s record' );
$link_row = sharing_of( 'contact', '32' );
check_same( [ 'include', true ], [ $link_row['mode'], $link_row['steward_shared'] ], 'the include it writes is marked shared by a steward' );
check_same( [ SITE_ADMIN, OTHER_ADMIN ], notice_users( 'contacts_steward_shared', $link_row['id'] ), 'and announced' );
check_same( [], IARF_Group_Contacts_Mirror_Rules::official( IARF_Group_Contacts_Official_Store::link_for_contact( $lin_id ), contacts_policy( G, STEWARD ) )['writable'], 'its details stay with site administrators' );
check_error( ( new IARF_Group_Contacts_Records_Service() )->update( contacts_policy( G, STEWARD ), $lin_id, (int) contact_row( $lin_id )['revision'], [ 'country' => 'FR' ] ), 'contacts_field_official', 'so the steward writes none of them' );
check_same( true, IARF_Group_Contacts_Mirror_Rules::official( IARF_Group_Contacts_Official_Store::link_for_contact( $lin_id ), contacts_policy( G, STEWARD ) )['can_remove'], 'but may stop sharing it' );

// Switch off again: nothing changes in the rows, the steward loses the rights.
$before = IARF_Group_Contacts_Official_Store::sharing( G, 'fake' );
set_stewards_share( false );
check_same( $before, IARF_Group_Contacts_Official_Store::sharing( G, 'fake' ), 'turning the switch off changes no row' );
check_error( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'include' ] ), 'contacts_official_admin_only', 'the steward may not include an individual\'s record again' );
check_error( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => $request_id ] ), 'contacts_official_admin_only', 'nor remove the include it made' );
check_same( false, IARF_Group_Contacts_Mirror_Rules::official( IARF_Group_Contacts_Official_Store::link_for_contact( $lin_id ), contacts_policy( G, STEWARD ) )['can_remove'], 'nor stop sharing the linked record' );
clean( $fake, 'the switch' );

// =========================================================================
// What stewards shared, and keeping it
// =========================================================================

as_user( SITE_ADMIN );
$shared = response_data( admin_route( 'can_read_official', 'list_shared', 'GET' ) );
check_same( [ $request_id, $link_row['id'] ], array_map( static fn( $item ) => $item['id'], $shared['items'] ), 'the review list holds the steward\'s includes waiting, oldest first' );
check_same( [
    'id'           => $link_row['id'],
    'group'        => [ 'id' => G, 'name' => 'Peace' ],
    'type'         => 'contact',
    'external_id'  => '32',
    'display_name' => 'Lin Individual',
    'shared_by'    => [ 'id' => STEWARD, 'name' => 'Stella Steward' ],
    'shared_at'    => IARF_Group_Contacts_Store::iso( $link_row['created_at'] ),
    'contact_id'   => $lin_id,
], $shared['items'][1], 'each names the group, the record, who shared it, when, and the group\'s linked record' );
check_same( [ STEWARD, IARF_Group_Contacts_Store::iso( $decided['approved_at'] ), null ], [ $shared['items'][0]['shared_by']['id'], $shared['items'][0]['shared_at'], $shared['items'][0]['contact_id'] ], 'an include over a request was shared by who decided it, when they did' );
check_same( [ $request_id ], array_map( static fn( $item ) => $item['id'], response_data( admin_route( 'can_read_official', 'list_shared', 'GET', [ 'limit' => 1 ] ) )['items'] ), 'a limit is kept' );
foreach ( [ 0, 101, 'many' ] as $limit ) {
    $refused = admin_route( 'can_read_official', 'list_shared', 'GET', [ 'limit' => $limit ] );
    check_same( [ 'rest_invalid_param', [ 'limit' => 'Ask for 1 to 100 items.' ] ], [ $refused->get_error_code(), data_of( $refused, 'params' ) ], 'a limit of ' . json_encode( $limit ) . ' is refused' );
}

$kept = admin_route( 'can_change_official', 'keep_shared', 'POST', [ 'group_id' => G, 'sharing_id' => $link_row['id'] ] );
$kept_row = array_values( array_filter( response_data( $kept )['sharing'], static fn( $row ) => $row['id'] === $link_row['id'] ) )[0] ?? [];
check_same( [ true, [ 'id' => SITE_ADMIN, 'name' => 'Sam Site' ] ], [ $kept_row['steward_shared'] ?? null, $kept_row['reviewed_by'] ?? null ], 'a site administrator keeps it: the admin view names who reviewed it' );
check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ( $kept_row['reviewed_at'] ?? '' ) ), 'and when' );
check_same( [ 1, (string) SITE_ADMIN ], [ count( change_rows( 'sharing_kept' ) ), change_rows( 'sharing_kept' )[0]['user_id'] ?? null ], 'logged as sharing_kept' );
check_same( [], notice_users( 'contacts_steward_shared', $link_row['id'] ), 'its notices go' );
check_same( [ $request_id ], array_map( static fn( $item ) => $item['id'], response_data( admin_route( 'can_read_official', 'list_shared', 'GET' ) )['items'] ), 'and it leaves the review list' );
$refused = admin_route( 'can_change_official', 'keep_shared', 'POST', [ 'group_id' => G, 'sharing_id' => $link_row['id'] ] );
check_same( [ 'contacts_sharing_not_review', 409, 'This record is not waiting for a review.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'kept again: not waiting for a review' );
( new IARF_Group_Contacts_Sharing_Service() )->add( G, 'contact', '31', 'include', SITE_ADMIN );
check_same( 'contacts_sharing_not_review 409', outcome( admin_route( 'can_change_official', 'keep_shared', 'POST', [ 'group_id' => G, 'sharing_id' => sharing_of( 'contact', '31' )['id'] ] ) ), 'a site administrator\'s own include is not waiting either' );
check_same( 'contacts_sharing_not_found 404', outcome( admin_route( 'can_change_official', 'keep_shared', 'POST', [ 'group_id' => G, 'sharing_id' => 9999 ] ) ), 'a row that does not exist' );
as_user( SITE_ADMIN, 'agent' );
set_switch( false );
check_same( 'contacts_site_routes_app_only 403', outcome( admin_route( 'can_change_official', 'keep_shared', 'POST', [ 'group_id' => G, 'sharing_id' => $request_id ] ) ), 'an agent keeps nothing while the site switch is off' );
check_same( 'ok', outcome( admin_route( 'can_read_official', 'list_shared', 'GET' ) ), 'but may read the list' );
as_user( SITE_ADMIN );
// A site administrator's include over the steward's replaces it: no longer waiting.
( new IARF_Group_Contacts_Sharing_Service() )->add( G, 'contact', '30', 'exclude', SITE_ADMIN );
check_same( [ [], [] ], [ response_data( admin_route( 'can_read_official', 'list_shared', 'GET' ) )['items'], notice_users( 'contacts_steward_shared', $request_id ) ], 'an exclude in its place empties the list and clears its notices' );

// =========================================================================
// A site administrator's records outside groups
// =========================================================================

$fake = officials_world();
as_user( SITE_ADMIN );
$ada_id = mirror( 'contact:1' );
$read = response_data( admin_route( 'can_read_official', 'get_source_record', 'GET', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '1' ] ) );
check_same( [ 'record' => [
    'provider'     => 'fake',
    'type'         => 'contact',
    'external_id'  => '1',
    'revision'     => 1,
    'admin_only'   => false,
    'fields'       => [ 'display_name' => 'Ada Example', 'emails' => [ 'ada@example.org' ], 'phones' => [], 'website' => '', 'web_profiles' => [], 'country' => 'GB', 'languages' => [], 'verified_month' => '' ],
    'organisation' => null,
    'holders'      => [ [ 'group' => [ 'id' => G, 'name' => 'Peace' ], 'contact_id' => $ada_id ] ],
] ], $read, 'a record is read by its reference: the fields the Network writes, its organisation and the groups that hold it' );
check_same( [ [ [ 'type' => 'contact', 'id' => '1' ] ], actor( 'site_admin', SITE_ADMIN ) ], $fake->calls_of( 'records' )[0] ?? null, 'read as the site administrator' );
check_same( 'contacts_provider_not_found 404', outcome( admin_route( 'can_read_official', 'get_source_record', 'GET', [ 'provider' => 'nope', 'type' => 'contact', 'external_id' => '1' ] ) ), 'an unknown source' );
check_same( 'contacts_provider_record_not_found 404', outcome( admin_route( 'can_read_official', 'get_source_record', 'GET', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '404' ] ) ), 'a record the source does not have' );
check_same( 'contacts_invalid_ref 400', outcome( ( new IARF_Group_Contacts_Official_Records_Service() )->source_record( 'fake', 'contact', '', SITE_ADMIN ) ), 'a reference that is not one' );
$fake->faults['records'] = new WP_Error( 'down', 'Down' );
check_same( 'contacts_provider_unavailable 503', outcome( admin_route( 'can_read_official', 'get_source_record', 'GET', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '1' ] ) ), 'a source that cannot answer' );
unset( $fake->faults['records'] );

$patch = static fn( array $body, string $id = '1' ) => admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => $id ], $body );
foreach ( [
    'no fields'                     => [ [ 'expected_revision' => 1 ], 'fields' ],
    'an empty object'               => [ [ 'expected_revision' => 1, 'fields' => [] ], 'fields' ],
    'a list'                        => [ [ 'expected_revision' => 1, 'fields' => [ 'Ada' ] ], 'fields' ],
    'a field the source owns alone' => [ [ 'expected_revision' => 1, 'fields' => [ 'organisation' => null ] ], 'fields' ],
    'an address as a string'        => [ [ 'expected_revision' => 1, 'fields' => [ 'emails' => 'ada@example.org' ] ], 'emails' ],
    'a country as a number'         => [ [ 'expected_revision' => 1, 'fields' => [ 'country' => 44 ] ], 'country' ],
    'a phone without its label'     => [ [ 'expected_revision' => 1, 'fields' => [ 'phones' => [ [ 'number' => '+44 1' ] ] ] ], 'phones' ],
    'a phone with more'             => [ [ 'expected_revision' => 1, 'fields' => [ 'phones' => [ [ 'number' => '+44 1', 'label' => '', 'note' => 'x' ] ] ] ], 'phones' ],
    'a profile label as a number'   => [ [ 'expected_revision' => 1, 'fields' => [ 'web_profiles' => [ [ 'url' => 'https://example.org', 'label' => 1 ] ] ] ], 'web_profiles' ],
    'languages as an object'        => [ [ 'expected_revision' => 1, 'fields' => [ 'languages' => [ 'en' => 'en' ] ] ], 'languages' ],
    // The contract's own limits, as the provider calls check them (3e-N2, fix 1).
    'a blank name'                  => [ [ 'expected_revision' => 1, 'fields' => [ 'display_name' => '   ' ] ], 'display_name' ],
    'a name of 256 characters'      => [ [ 'expected_revision' => 1, 'fields' => [ 'display_name' => str_repeat( 'a', 256 ) ] ], 'display_name' ],
    'four addresses'                => [ [ 'expected_revision' => 1, 'fields' => [ 'emails' => [ 'a@example.org', 'b@example.org', 'c@example.org', 'd@example.org' ] ] ], 'emails' ],
    'eleven phones'                 => [ [ 'expected_revision' => 1, 'fields' => [ 'phones' => array_fill( 0, 11, [ 'number' => '+44 1', 'label' => '' ] ) ] ], 'phones' ],
    'eleven web profiles'           => [ [ 'expected_revision' => 1, 'fields' => [ 'web_profiles' => array_fill( 0, 11, [ 'url' => 'https://example.org', 'label' => '' ] ) ] ], 'web_profiles' ],
    'eleven languages'              => [ [ 'expected_revision' => 1, 'fields' => [ 'languages' => array_fill( 0, 11, 'en' ) ] ], 'languages' ],
] as $what => [ $body, $field ] ) {
    $refused = $patch( $body );
    check_same(
        [ 'contacts_invalid', 400, $field, 'Give the fields to change as an object of the source\'s fields, each in its own format.' ],
        [ $refused instanceof WP_Error ? $refused->get_error_code() : 'saved', status_of( $refused ), data_of( $refused, 'field' ), $refused instanceof WP_Error ? $refused->get_error_message() : '' ],
        "{$what} is refused, naming {$field}"
    );
}
check_same( [ 'Ada', [ 'a@example.org' ] ], [ IARF_Group_Contacts_Provider_Calls::checked_field( 'display_name', ' Ada ' ), IARF_Group_Contacts_Provider_Calls::checked_field( 'emails', [ ' A@Example.org ' ] ) ], 'the provider calls\' own check, shared, gives each field as they send it' );
check_same( [ null, null ], [ IARF_Group_Contacts_Provider_Calls::checked_field( 'organisation', 'x' ), IARF_Group_Contacts_Provider_Calls::checked_field( 'languages', array_fill( 0, 11, 'en' ) ) ], 'and refuses what they would refuse' );
check_same( 'contacts_invalid 400', outcome( $patch( [ 'fields' => [ 'country' => 'FR' ] ] ) ), 'a write without expected_revision is refused' );
check_same( [], $fake->calls_of( 'update' ), 'and no refusal reached the source' );

$stale = $patch( [ 'expected_revision' => 0, 'fields' => [ 'country' => 'FR' ] ] );
check_same( [ 'contacts_official_conflict', 409, 1 ], [ $stale->get_error_code(), status_of( $stale ), data_of( $stale, 'current_revision' ) ], 'a stale revision is a conflict with the source\'s revision' );
check_same( [], history(), 'and no history' );
$fake->refuse['update'] = [ 'code' => 'provider_invalid_fields', 'data' => [ 'status' => 400, 'fields' => [ 'country' ] ], 'message' => 'Not a country.' ];
$refused = $patch( [ 'expected_revision' => 1, 'fields' => [ 'country' => 'Atlantis' ] ] );
check_same( [ 'contacts_invalid', 'country', 'Not a country.' ], [ $refused->get_error_code(), data_of( $refused, 'field' ), $refused->get_error_message() ], 'the source\'s refusals map as the group write-through maps them' );
unset( $fake->refuse['update'] );

clear_due();
$fake->calls = [];
$written = response_data( $patch( [ 'expected_revision' => 1, 'fields' => [ 'country' => 'FR', 'emails' => [ 'ADA@example.org', 'ada2@example.org' ] ] ] ) );
check_same( [ 2, 'FR', [ 'ada@example.org', 'ada2@example.org' ] ], [ $written['record']['revision'] ?? null, $written['record']['fields']['country'] ?? null, $written['record']['fields']['emails'] ?? null ], 'the source is written and the record answered after the write' );
check_same( [ 'records', 'update' ], array_map( static fn( $call ) => $call['method'], $fake->calls ), 'read first, then written' );
check_same( [ [ 'ref' => [ 'type' => 'contact', 'id' => '1' ], 'fields' => [ 'country' => 'FR', 'emails' => [ 'ada@example.org', 'ada2@example.org' ] ], 'expected_revision' => 1, 'actor' => actor( 'site_admin', SITE_ADMIN ) ] ], $fake->updates(), 'as the site administrator, with addresses lower-cased' );
$row = last_history();
check_same(
    [ 0, null, 'fake', 'contact', '1', 'Ada Example', [ 'emails' => [ 'ada@example.org' ], 'country' => 'GB' ], [ 'emails' => [ 'ada@example.org', 'ada2@example.org' ], 'country' => 'FR' ], 1, 2, SITE_ADMIN, 'site_admin', 'app', null ],
    [ $row['group_id'], $row['contact_id'], $row['provider'], $row['type'], $row['external_id'], $row['display_name'], $row['before'], $row['after'], $row['revision_before'], $row['revision_after'], $row['user_id'], $row['role'], $row['via'], $row['undo_of'] ],
    'the history keeps the write outside any group, with exactly the keys written, in their order'
);
check_same( true, is_due( G ), 'every group that holds the record is due for a reconcile' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 'FR', contact_row( $ada_id )['country'], 'which brings its record up to date' );
$count = count( history() );
$same = response_data( $patch( [ 'expected_revision' => 2, 'fields' => [ 'country' => 'FR' ] ] ) );
check_same( [ 2, $count ], [ $same['record']['revision'], count( history() ) ], 'a write that changes nothing leaves no history' );
as_user( SITE_ADMIN, 'agent' );
check_same( 'contacts_site_routes_app_only 403', outcome( $patch( [ 'expected_revision' => 2, 'fields' => [ 'country' => 'DE' ] ] ) ), 'an agent writes nothing there while the site switch is off' );
check_same( 'ok', outcome( admin_route( 'can_read_official', 'get_source_record', 'GET', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '1' ] ) ), 'but reads' );
set_switch( true );
check_same( [ 'ok', 'agent', 'site_admin' ], [ outcome( $patch( [ 'expected_revision' => 2, 'fields' => [ 'country' => 'DE' ] ] ) ), last_history()['via'], last_history()['role'] ], 'and writes once it is on, its route kept in the history' );
as_user( SITE_ADMIN );
clean( $fake, 'records outside groups' );

$fake = officials_world( false );
as_user( SITE_ADMIN );
$refused = admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '1' ], [ 'expected_revision' => 1, 'fields' => [ 'country' => 'FR' ] ] );
check_same( [ 'contacts_official_read_only', 409 ], [ $refused->get_error_code(), status_of( $refused ) ], 'a source that takes no writes' );

// =========================================================================
// The history of writes
// =========================================================================

$fake = officials_world();
as_user( STEWARD );
$service = new IARF_Group_Contacts_Records_Service();
$ada_id = mirror( 'contact:1' );
$org_id = mirror( 'entity:9' );
$fake->calls = [];
$saved = $service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Renamed', 'country' => 'IE', 'notes' => 'group notes' ] );
check_same( 'Ada Renamed', $saved['display_name'] ?? null, 'a steward writes a linked record through' );
check_same( [ 'records', 'update' ], array_slice( array_map( static fn( $call ) => $call['method'], $fake->calls ), 0, 2 ), 'the record is read from the source directly before the write' );
check_same( [ [ [ 'type' => 'contact', 'id' => '1' ] ], IARF_Group_Contacts_Reconcile::SYSTEM_ACTOR ], $fake->calls_of( 'records' )[0], 'as the reconcile reads it' );
$row = last_history();
check_same(
    [ G, $ada_id, 'fake', 'contact', '1', 'Ada Renamed', [ 'display_name' => 'Ada Example', 'country' => 'GB' ], [ 'display_name' => 'Ada Renamed', 'country' => 'IE' ], 1, 2, STEWARD, 'steward', 'app', null, null, null ],
    [ $row['group_id'], $row['contact_id'], $row['provider'], $row['type'], $row['external_id'], $row['display_name'], $row['before'], $row['after'], $row['revision_before'], $row['revision_after'], $row['user_id'], $row['role'], $row['via'], $row['undo_of'], $row['undone_by'], $row['undone_at'] ],
    'the write is in the history: the group, the record, the keys sent before and after, both revisions and who'
);
$stored = $db = $GLOBALS['wpdb'];
check_same( '{"display_name":"Ada Example","country":"GB"}', $db->get_var( 'SELECT fields_before FROM ' . IARF_Group_Contacts_Schema::table( 'official_history' ) . ' WHERE id = ' . $row['id'] ), 'kept as a JSON object' );

// No write without the values before it.
$fake->faults['records'] = new WP_Error( 'down', 'Down' );
$updates = count( $fake->updates() );
$count = count( history() );
$refused = $service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Unread' ] );
check_same( [ 'contacts_provider_unavailable', $updates, $count, 'Ada Renamed' ], [ $refused->get_error_code(), count( $fake->updates() ), count( history() ), contact_row( $ada_id )['display_name'] ], 'a record that cannot be read first is not written, and nothing is saved' );
unset( $fake->faults['records'] );
$fake->set( 'contact:1', [ 'website' => 'https://ada.example.org' ], 5 );
$refused = $service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Stale' ] );
check_same( [ 'contacts_official_conflict', $updates, 'https://ada.example.org', '5' ], [ $refused->get_error_code(), count( $fake->updates() ), contact_row( $ada_id )['website'], (string) link_raw( $ada_id )['external_revision'] ], 'a revision the group has not seen is a conflict before any write, and the record takes the source\'s values' );

// A write the history cannot record still stands.
$db->fail_sql = 'iarf_group_contact_official_history';
$saved = $service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Unrecorded' ] );
check_same( [ 'Ada Unrecorded', $count ], [ $saved['display_name'] ?? null, count( history() ) ], 'a history row that cannot be written does not undo the write' );
check( str_contains( (string) file_get_contents( $error_log ), 'was not recorded in its history (group ' . G . ', contact ' . $ada_id . ', provider fake)' ), 'and is logged, naming the group and the record, never a value' );
check( ! str_contains( (string) file_get_contents( $error_log ), 'Ada Unrecorded' ), 'no value is logged' );

// Same revision back: the source had these values already.
$fake->set( 'contact:1', [ 'country' => 'NO' ] );
$count = count( history() );
$saved = $service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'country' => 'NO' ] );
check_same( [ 'NO', $count ], [ $saved['country'] ?? null, count( history() ) ], 'a write that changes nothing in the source leaves no history' );
$service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'website' => 'https://ada.example.net' ] );

// More rows: an organisation's write, and one outside the group.
$service->update( contacts_policy( G, STEWARD ), $org_id, (int) contact_row( $org_id )['revision'], [ 'website' => 'https://foundation.example.org' ] );
as_user( SITE_ADMIN );
admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '2' ], [ 'expected_revision' => 1, 'fields' => [ 'verified_month' => '2026-11' ] ] );
$rows = history();
check_same( 4, count( $rows ), 'four writes are in the history' );

$page = response_data( admin_route( 'can_read_official', 'list_history', 'GET' ) );
check_same( array_reverse( array_map( static fn( $row ) => $row['id'], $rows ) ), array_map( static fn( $item ) => $item['id'], $page['items'] ), 'the history reads newest first' );
check_same( null, $page['next_before_id'], 'with nothing after the last page' );
$first = $rows[0];
$item = array_values( array_filter( $page['items'], static fn( $item ) => $item['id'] === $first['id'] ) )[0];
check_same( [
    'id'           => $first['id'],
    'group'        => [ 'id' => G, 'name' => 'Peace' ],
    'contact_id'   => $ada_id,
    'provider'     => 'fake',
    'type'         => 'contact',
    'external_id'  => '1',
    'display_name' => 'Ada Renamed',
    'fields'       => [ 'display_name', 'country' ],
    'before'       => [ 'display_name' => 'Ada Example', 'country' => 'GB' ],
    'after'        => [ 'display_name' => 'Ada Renamed', 'country' => 'IE' ],
    'by'           => [ 'id' => STEWARD, 'name' => 'Stella Steward' ],
    'role'         => 'steward',
    'via'          => 'app',
    'at'           => IARF_Group_Contacts_Store::iso( $first['created_at'] ),
    'undo_of'      => null,
    'undone'       => null,
    'can_undo'     => false,
], $item, 'an item is exactly the change, and an earlier change of a record changed since cannot be undone' );
$by_id = [];
foreach ( $page['items'] as $item ) $by_id[ $item['id'] ] = $item;
check_same( [ true, true, true ], [ $by_id[ $rows[1]['id'] ]['can_undo'], $by_id[ $rows[2]['id'] ]['can_undo'], $by_id[ $rows[3]['id'] ]['can_undo'] ], 'the latest change of each record can be undone' );
check_same( [ null, null, [ 'verified_month' ] ], [ $by_id[ $rows[3]['id'] ]['group'], $by_id[ $rows[3]['id'] ]['contact_id'], $by_id[ $rows[3]['id'] ]['fields'] ], 'a change outside any group has no group and no record' );
$one = response_data( admin_route( 'can_read_official', 'list_history', 'GET', [ 'limit' => 1 ] ) );
check_same( [ [ $rows[3]['id'] ], $rows[3]['id'] ], [ array_map( static fn( $item ) => $item['id'], $one['items'] ), $one['next_before_id'] ], 'a page of one says where the next starts' );
$next = response_data( admin_route( 'can_read_official', 'list_history', 'GET', [ 'limit' => 2, 'before_id' => $one['next_before_id'] ] ) );
check_same( [ [ $rows[2]['id'], $rows[1]['id'] ], $rows[1]['id'] ], [ array_map( static fn( $item ) => $item['id'], $next['items'] ), $next['next_before_id'] ], 'and the next page follows it' );
$group_page = response_data( admin_route( 'can_read_official', 'list_history', 'GET', [ 'group_id' => G ] ) );
check_same( [ $rows[2]['id'], $rows[1]['id'], $rows[0]['id'] ], array_map( static fn( $item ) => $item['id'], $group_page['items'] ), 'one group\'s changes only' );
foreach ( [
    [ [ 'limit' => 0 ], 'limit', 'Ask for 1 to 100 items.' ],
    [ [ 'limit' => 101 ], 'limit', 'Ask for 1 to 100 items.' ],
    [ [ 'before_id' => 0 ], 'before_id', 'Give the id of a change, as a whole number.' ],
    [ [ 'before_id' => 'x' ], 'before_id', 'Give the id of a change, as a whole number.' ],
    [ [ 'group_id' => -1 ], 'group_id', 'Name the group by its id.' ],
] as [ $params, $param, $message ] ) {
    $refused = admin_route( 'can_read_official', 'list_history', 'GET', $params );
    check_same( [ 'rest_invalid_param', [ $param => $message ] ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'read', data_of( $refused, 'params' ) ], 'the history refuses ' . json_encode( $params ) );
}
$db->query( 'DELETE FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $org_id );
$item = array_values( array_filter( response_data( admin_route( 'can_read_official', 'list_history', 'GET' ) )['items'], static fn( $item ) => $item['id'] === $rows[2]['id'] ) )[0];
check_same( null, $item['contact_id'], 'a record that no longer exists is not named' );
clean( $fake, 'history' );

// =========================================================================
// Undo
// =========================================================================

$fake = officials_world();
$db = $GLOBALS['wpdb'];
as_user( STEWARD );
$service = new IARF_Group_Contacts_Records_Service();
$ada_id = mirror( 'contact:1' );
$service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Renamed', 'emails' => [ [ 'email' => 'ada@example.org', 'is_primary' => true ], [ 'email' => 'second@example.org' ] ] ] );
$written = last_history();
as_user( SITE_ADMIN );
$fake->calls = [];
$db->statements = [];
clear_due();
wp_clear_scheduled_hook( IARF_Group_Contacts_Reconcile::CRON_HOOK );
$undone = response_data( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $written['id'] ] ) );
check( contacts_cron_run_in( 30 ), 'an undo starts the reconcile of the groups that hold the record' );
check_same( [ 'records', 'update' ], array_map( static fn( $call ) => $call['method'], $fake->calls ), 'an undo reads the record, then writes' );
check_same( [ [ 'ref' => [ 'type' => 'contact', 'id' => '1' ], 'fields' => [ 'display_name' => 'Ada Example', 'emails' => [ 'ada@example.org' ] ], 'expected_revision' => $written['revision_after'], 'actor' => actor( 'site_admin', SITE_ADMIN ) ] ], $fake->updates(), 'the values before, guarded by the revision the change left, as the site administrator' );
check( in_array( "SELECT GET_LOCK('" . LOCK . "', 5)", $db->statements, true ) && in_array( "SELECT RELEASE_LOCK('" . LOCK . "')", $db->statements, true ), 'under the group\'s reconcile lock, while the record is still linked' );
$undo = last_history();
check_same(
    [ G, $ada_id, $written['id'], 'site_admin', SITE_ADMIN, 'app', [ 'display_name' => 'Ada Renamed', 'emails' => [ 'ada@example.org', 'second@example.org' ] ], [ 'display_name' => 'Ada Example', 'emails' => [ 'ada@example.org' ] ] ],
    [ $undo['group_id'], $undo['contact_id'], $undo['undo_of'], $undo['role'], $undo['user_id'], $undo['via'], $undo['before'], $undo['after'] ],
    'the undo is a change of its own, of the same group and record'
);
check_same( [ $written['id'], [ 'id' => SITE_ADMIN, 'name' => 'Sam Site' ], false ], [ $undone['undone']['id'], $undone['undone']['undone']['by'], $undone['undone']['can_undo'] ], 'the change is marked undone, by whom' );
check_same( [ $undo['id'], $written['id'], true ], [ $undone['undo']['id'], $undone['undo']['undo_of'], $undone['undo']['can_undo'] ], 'and the answer gives the undo, which can be undone in turn' );
check_same( [ 'Ada Example', (string) $fake->records['contact:1']['revision'] ], [ contact_row( $ada_id )['display_name'], (string) link_raw( $ada_id )['external_revision'] ], 'the group\'s record takes the source\'s answer at once' );
check_same( [ 'contact', (string) $ada_id, 'display_name,emails', (string) SITE_ADMIN ], array_values( array_intersect_key( change_rows( 'official_undone' )[0] ?? [], array_flip( [ 'object_type', 'object_id', 'changed_fields', 'user_id' ] ) ) ), 'logged as official_undone with the fields' );
check_same( true, is_due( G ), 'and every group holding the record is due' );

$again = admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $written['id'] ] );
check_same( [ 'contacts_history_undone', 409, 'This change has already been undone.' ], [ $again->get_error_code(), status_of( $again ), $again->get_error_message() ], 'a change is undone once' );
$missing = admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => 99999 ] );
check_same( [ 'contacts_history_not_found', 404, 'This change is no longer in the history.' ], [ $missing->get_error_code(), status_of( $missing ), $missing->get_error_message() ], 'a change no longer in the history' );

$db->foreign_locks[ LOCK ] = true;
check_same( 'contacts_official_busy 409', outcome( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $undo['id'] ] ) ), 'a busy group answers busy' );
$db->foreign_locks = [];

$redo = response_data( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $undo['id'] ] ) );
check_same( [ 'Ada Renamed', $undo['id'] ], [ contact_row( $ada_id )['display_name'], $redo['undo']['undo_of'] ], 'the undo is undone in turn' );
$latest = $redo['undo']['id'];

$fake->change( 'contact:1', [ 'country' => 'PT' ] );
$updates = count( $fake->updates() );
$changed = admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $latest ] );
check_same(
    [ 'contacts_history_changed_since', 409, 'This record has changed since, so this change can no longer be undone here.', $fake->records['contact:1']['revision'], $updates ],
    [ $changed->get_error_code(), status_of( $changed ), $changed->get_error_message(), data_of( $changed, 'current_revision' ), count( $fake->updates() ) ],
    'a record changed since is not written'
);
$fake->set( 'contact:1', [], $redo['undo'] ? IARF_Group_Contacts_Official_History::get( $latest )['revision_after'] : 0 );
$fake->refuse['update'] = [ 'code' => 'provider_conflict', 'data' => [ 'status' => 409, 'current_revision' => 77 ], 'message' => 'Changed.' ];
$changed = admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $latest ] );
check_same( [ 'contacts_history_changed_since', 77 ], [ $changed->get_error_code(), data_of( $changed, 'current_revision' ) ], 'so is one the source says changed as it was written' );
$fake->refuse['update'] = [ 'code' => 'provider_forbidden', 'data' => [ 'status' => 403 ], 'message' => 'No.' ];
check_same( 'contacts_official_forbidden 403', outcome( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $latest ] ) ), 'other refusals map as the write-through maps them' );
unset( $fake->refuse['update'] );
check_same( null, IARF_Group_Contacts_Official_History::get( $latest )['undone_at'], 'and a refused undo leaves the change as it was' );

// An undo outside any group: no lock.
admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '2' ], [ 'expected_revision' => 1, 'fields' => [ 'country' => 'DK' ] ] );
$outside = last_history();
$db->statements = [];
clear_due();
$undone = response_data( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $outside['id'] ] ) );
check_same( [ null, '' ], [ $undone['undo']['group'], $fake->records['contact:2']['fields']['country'] ], 'a change outside any group is undone in the source' );
check( ! array_filter( $db->statements, static fn( $sql ) => str_contains( $sql, 'GET_LOCK' ) ), 'without a group lock' );
check_same( true, is_due( G ), 'and the groups holding the record follow' );

// The group is no longer official: no lock, no record to apply to.
$service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'website' => 'https://ada.example.org' ] );
$late = last_history();
$db->delete( IARF_Group_Contacts_Schema::table( 'official' ), [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::forget();
$db->statements = [];
$undone = response_data( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $late['id'] ] ) );
check_same( [ '', $late['id'] ], [ $fake->records['contact:1']['fields']['website'], $undone['undone']['id'] ], 'a change made through a group no longer official is undone in the source' );
check( ! array_filter( $db->statements, static fn( $sql ) => str_contains( $sql, 'GET_LOCK' ) ), 'without the lock' );
clean( $fake, 'undo' );

// Sources that are gone or take no writes.
IARF_Group_Contacts_Official_History::record( [ 'group_id' => 0, 'contact_id' => null, 'provider' => 'gone', 'type' => 'contact', 'external_id' => '1', 'display_name' => 'X', 'before' => [ 'country' => '' ], 'after' => [ 'country' => 'X' ], 'revision_before' => 1, 'revision_after' => 2, 'user_id' => SITE_ADMIN, 'role' => 'site_admin', 'via' => 'app' ] );
check_same( 'contacts_provider_not_found 404', outcome( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => last_history()['id'] ] ) ), 'a source no longer registered' );
$fake = officials_world( false );
as_user( SITE_ADMIN );
IARF_Group_Contacts_Official_History::record( [ 'group_id' => 0, 'contact_id' => null, 'provider' => 'fake', 'type' => 'contact', 'external_id' => '1', 'display_name' => 'X', 'before' => [ 'country' => '' ], 'after' => [ 'country' => 'X' ], 'revision_before' => 1, 'revision_after' => 2, 'user_id' => SITE_ADMIN, 'role' => 'site_admin', 'via' => 'app' ] );
check_same( 'contacts_official_read_only 409', outcome( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => last_history()['id'] ] ) ), 'a source that takes no writes' );

// =========================================================================
// Retention and erasure
// =========================================================================

$fake = officials_world();
$db = $GLOBALS['wpdb'];
$history_table = IARF_Group_Contacts_Schema::table( 'official_history' );
$ada_id = mirror( 'contact:1' );
$mem_id = mirror( 'contact:2' );
as_user( SITE_ADMIN );
$service = new IARF_Group_Contacts_Records_Service();
$service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'emails' => [ [ 'email' => 'Old.Ada@Example.org', 'is_primary' => true ] ] ] );
$old = last_history();
$service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'country' => 'FR' ] );
$recent = last_history();
$service->update( contacts_policy( G, SITE_ADMIN ), $mem_id, (int) contact_row( $mem_id )['revision'], [ 'country' => 'SE' ] );
$member = last_history();
clear_due();
wp_clear_scheduled_hook( IARF_Group_Contacts_Reconcile::CRON_HOOK );
admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => 'contact', 'external_id' => '1' ], [ 'expected_revision' => $fake->records['contact:1']['revision'], 'fields' => [ 'verified_month' => '2026-10' ] ] );
check( contacts_cron_run_in( 30 ), 'a change to a record outside groups starts the reconcile of the groups that hold it' );
$outside = last_history();
$db->update( $history_table, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 91 * DAY_IN_SECONDS ) ], [ 'id' => $recent['id'] ] );
$db->update( $history_table, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 89 * DAY_IN_SECONDS ) ], [ 'id' => $member['id'] ] );
check_same( 90, IARF_Group_Contacts_Official_History::DAYS, 'the history is kept for 90 days' );
IARF_Group_Contacts_Lifecycle::run_daily();
check_same( [ $old['id'], $member['id'], $outside['id'] ], array_map( static fn( $row ) => $row['id'], history() ), 'the daily job deletes the rows older than that, undone or not' );

// The privacy tools. Another person's address goes into the foundation's
// record with a new website: a change to someone else's record.
$org_id = mirror( 'entity:9' );
$service->update( contacts_policy( G, SITE_ADMIN ), $org_id, (int) contact_row( $org_id )['revision'], [ 'website' => 'https://foundation.example.org', 'emails' => [ [ 'email' => 'info@example.org', 'is_primary' => true ], [ 'email' => 'Pat@Example.org' ] ] ] );
$org_row = last_history();
$history_items = static fn( string $email ) => array_values( array_filter( IARF_Group_Contacts_Privacy::export( $email, 1 )['data'], static fn( $item ) => 'iarf-group-contacts-official-history' === $item['group_id'] ) );
$item_of = static fn( array $row, array $data ) => [ 'group_id' => 'iarf-group-contacts-official-history', 'group_label' => 'Changes to official records', 'item_id' => 'group-contact-official-change-' . $row['id'], 'data' => array_merge( [ [ 'name' => 'When', 'value' => IARF_Group_Contacts_Store::iso( $row['created_at'] ) ] ], $data ) ];
check_same( [
    $item_of( $old, [
        [ 'name' => 'Record', 'value' => 'Ada Example' ],
        [ 'name' => 'Fields changed', 'value' => 'Email addresses' ],
        [ 'name' => 'Your email address before', 'value' => 'no' ],
        [ 'name' => 'Your email address after', 'value' => 'yes' ],
    ] ),
    $item_of( $outside, [
        [ 'name' => 'Record', 'value' => 'Ada Example' ],
        [ 'name' => 'Fields changed', 'value' => 'Last verified' ],
        [ 'name' => 'Last verified after', 'value' => '2026-10' ],
    ] ),
], $history_items( 'old.ada@EXAMPLE.org' ), 'the export gives the changes that held the address, and every change to the official record the person\'s own record mirrors, whatever its case' );
check_same( [
    $item_of( IARF_Group_Contacts_Official_History::get( $member['id'] ), [
        [ 'name' => 'Record', 'value' => 'Mem Ber' ],
        [ 'name' => 'Fields changed', 'value' => 'Country' ],
        [ 'name' => 'Country after', 'value' => 'SE' ],
    ] ),
], $history_items( 'mem@example.org' ), 'a change to the person\'s own record that held no address of theirs is theirs too, with its values' );
check_same( [
    $item_of( $org_row, [
        [ 'name' => 'Record', 'value' => 'Example Foundation' ],
        [ 'name' => 'Fields changed', 'value' => 'Email addresses, Website' ],
        [ 'name' => 'Your email address before', 'value' => 'no' ],
        [ 'name' => 'Your email address after', 'value' => 'yes' ],
    ] ),
], $history_items( 'pat@example.org' ), 'of a change to someone else\'s record, only when, which fields, and whether their address was there: never another address or value' );

$erased = IARF_Group_Contacts_Privacy::erase( 'OLD.ADA@example.org', 1 );
check_same( true, $erased['items_removed'], 'the eraser counts them as removed' );
check_same( [ $member['id'], $org_row['id'] ], array_map( static fn( $row ) => $row['id'], history() ), 'and deletes the changes that held the address and every change to the record the person\'s own record mirrored, the one outside any group too, and nothing else' );

// Purges and the source's erasure.
check( IARF_Group_Contacts_Store::purge_contacts( [ $mem_id ] ), 'a record is purged' );
check_same( [ $org_row['id'] ], array_map( static fn( $row ) => $row['id'], history() ), 'with the history of writes made through it' );
admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => 'entity', 'external_id' => '9' ], [ 'expected_revision' => $fake->records['entity:9']['revision'], 'fields' => [ 'verified_month' => '2026-10' ] ] );
check_same( 2, count( history() ), 'a write to the foundation outside any group' );
$db->insert( IARF_Group_Contacts_Schema::table( 'erasures' ), [ 'provider' => 'fake', 'external_type' => 'entity', 'external_id' => '9', 'queued_at' => IARF_Group_Contacts_Store::now(), 'attempts' => 0 ] );
check_same( 1, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'the source erases a record' );
check_same( [], history(), 'and every row of it goes, the one written outside any group too' );
IARF_Group_Contacts_Official_History::record( [ 'group_id' => G, 'contact_id' => null, 'provider' => 'fake', 'type' => 'contact', 'external_id' => '2', 'display_name' => 'Mem Ber', 'before' => [ 'country' => '' ], 'after' => [ 'country' => 'DK' ], 'revision_before' => 2, 'revision_after' => 3, 'user_id' => SITE_ADMIN, 'role' => 'site_admin', 'via' => 'app' ] );
check( IARF_Group_Contacts_Store::purge_group( G ), 'a group is purged' );
check_same( [], history(), 'with its history' );
clean( $fake, 'retention and erasure' );

// =========================================================================
// Notices to site administrators
// =========================================================================

$fake = officials_world();
register_controllers();
as_user( STEWARD );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'request' ] );
$request = sharing_of( 'contact', '30' );
$change_id = (int) change_rows( 'sharing_request' )[0]['id'];
check_same( [ [ 'capability' => 'manage_options', 'fields' => 'ID', 'number' => 50 ] ], $GLOBALS['get_users_args'], 'the site administrators are found by capability, at most 50' );
check_same( [ [ SITE_ADMIN, 'in_app', 0, 'transactional' ], [ OTHER_ADMIN, 'in_app', 0, 'transactional' ] ], $GLOBALS['channel_checks'], 'each one\'s in-app channel is asked, the steward\'s never' );
check_same( [ "group_contacts_contacts_request:{$change_id}:" . SITE_ADMIN . ':in_app', "group_contacts_contacts_request:{$change_id}:" . OTHER_ADMIN . ':in_app' ], $GLOBALS['ledger_calls'], 'each delivered once, keyed by the change' );
check_same( [
    'user_id'           => SITE_ADMIN,
    'item_id'           => $request['id'],
    'secondary_item_id' => G,
    'component_name'    => 'groups',
    'component_action'  => 'contacts_request',
    'is_new'            => 1,
], array_diff_key( notices_of( 'contacts_request' )[0], [ 'date_notified' => 1 ] ), 'a notice in the bell names the row and the group' );
$GLOBALS['ledger_calls'] = [];
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'request' ] );
check_same( [ [], 2 ], [ $GLOBALS['ledger_calls'], count( notices_of( 'contacts_request' ) ) ], 'a request sent again as it stands is not announced again' );
$GLOBALS['in_app_off'] = [ OTHER_ADMIN ];
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'request' ] );
check_same( [ SITE_ADMIN ], notice_users( 'contacts_request', sharing_of( 'contact', '31' )['id'] ), 'an administrator who turned in-app notices off gets none' );
$GLOBALS['in_app_off'] = [];
check_same( [ OTHER_ADMIN ], IARF_Group_Contacts_Official_Notices::recipients( SITE_ADMIN ), 'an administrator acting is never told of their own act' );

// The texts, built when read.
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/core.php';
as_user( SITE_ADMIN );
check_same( [ 'text' => 'Stella Steward asks to include Ida Individual in Peace.', 'link' => 'https://example.invalid/network/admin/contacts/' ], iarf_format_notification_manual( 'groups', 'contacts_request', $request['id'], G ), 'a site administrator reads who asks for which record in which group' );
as_user( STEWARD );
check_same( 'A steward\'s request about group contacts has been dealt with.', iarf_format_notification_manual( 'groups', 'contacts_request', $request['id'], G )['text'], 'anyone else reads the settled text' );

// Settled: the notices go.
as_user( SITE_ADMIN );
( new IARF_Group_Contacts_Sharing_Service() )->decide( G, $request['id'], 'decline', SITE_ADMIN );
check_same( [ [], [ [ $request['id'], 'groups', 'contacts_request' ], [ $request['id'], 'groups', 'contacts_steward_shared' ], [ $request['id'], 'groups', 'contacts_request_decided' ] ] ], [ notice_users( 'contacts_request', $request['id'] ), array_values( array_filter( $GLOBALS['notices_deleted'], static fn( $deleted ) => $request['id'] === $deleted[0] ) ) ], 'a decision removes the notices of every kind about the row, before the steward\'s own notice of the decision goes' );
check_same( 'A steward\'s request about group contacts has been dealt with.', iarf_format_notification_manual( 'groups', 'contacts_request', $request['id'], G )['text'], 'and one still shown reads as dealt with' );
as_user( STEWARD );
$withdrawn = sharing_of( 'contact', '31' )['id'];
group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => $withdrawn ] );
check_same( [], notice_users( 'contacts_request', $withdrawn ), 'a withdrawal removes them' );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'request' ] );
$replaced = sharing_of( 'contact', '31' )['id'];
( new IARF_Group_Contacts_Sharing_Service() )->add( G, 'contact', '31', 'exclude', SITE_ADMIN );
check_same( [], notice_users( 'contacts_request', $replaced ), 'so does another mode in its place' );

set_stewards_share( true );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'include' ] );
$shared_row = sharing_of( 'contact', '30' );
as_user( SITE_ADMIN );
check_same( 'Stella Steward included Ida Individual in Peace.', iarf_format_notification_manual( 'groups', 'contacts_steward_shared', $shared_row['id'], G )['text'], 'a steward\'s include reads who included which record in which group' );
admin_route( 'can_change_official', 'keep_shared', 'POST', [ 'group_id' => G, 'sharing_id' => $shared_row['id'] ] );
check_same( [ [], 'A record a steward included has been reviewed.' ], [ notice_users( 'contacts_steward_shared', $shared_row['id'] ), iarf_format_notification_manual( 'groups', 'contacts_steward_shared', $shared_row['id'], G )['text'] ], 'keeping it removes its notices, and one still shown reads as reviewed' );
as_user( STEWARD );
$standing = count( $GLOBALS['notices'] );
check_same( 'contacts_provider_record_not_found', group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '404', 'mode' => 'include' ] )->get_error_code(), 'a record the source does not have is not included' );
check_same( $standing, count( $GLOBALS['notices'] ), 'and announced to no one' );
$fake->person( '33', 'Una Individual' );
$fake->records['contact:33']['admin_only'] = true;
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '33', 'mode' => 'include' ] );
$held = sharing_of( 'contact', '33' );
check_same( [ SITE_ADMIN, OTHER_ADMIN ], notice_users( 'contacts_steward_shared', $held['id'] ), 'another individual\'s record a steward includes is announced' );
as_user( SITE_ADMIN );
( new IARF_Group_Contacts_Sharing_Service() )->remove( G, $held['id'], SITE_ADMIN );
check_same( [], notice_users( 'contacts_steward_shared', $held['id'] ), 'a site administrator removing it removes them' );
as_user( STEWARD );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '33', 'mode' => 'include' ] );
$held = sharing_of( 'contact', '33' );
$db = $GLOBALS['wpdb'];
$db->insert( IARF_Group_Contacts_Schema::table( 'erasures' ), [ 'provider' => 'fake', 'external_type' => 'contact', 'external_id' => '33', 'queued_at' => IARF_Group_Contacts_Store::now(), 'attempts' => 0 ] );
IARF_Group_Contacts_Reconcile::process_erasures( 10 );
check_same( [], notice_users( 'contacts_steward_shared', $held['id'] ), 'the source\'s erasure removes them' );
as_user( STEWARD );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'exclude' ] );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'include' ] );
$last = sharing_of( 'contact', '30' );
check_same( [ SITE_ADMIN, OTHER_ADMIN ], notice_users( 'contacts_steward_shared', $last['id'] ), 'an include made again is announced again' );
as_user( SITE_ADMIN );
( new IARF_Group_Contacts_Official_Service() )->end( G, IARF_Group_Contacts_Official_Store::get( G )['revision'], SITE_ADMIN );
check_same( [], notice_users( 'contacts_steward_shared', $last['id'] ), 'the end of the official status removes them' );
check_same( [], $GLOBALS['notices'], 'no notice is left standing' );
clean( $fake, 'notices' );

$core = (string) file_get_contents( __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/core.php' );
foreach ( [ '%1$s asks to include %2$s in %3$s.', '%1$s included %2$s in %3$s.' ] as $text ) {
    check( str_contains( $core, "/* translators: 1: the steward's name, 2: the record's name, 3: the group's name. */" ) && str_contains( $core, "__( '{$text}', 'iarf-network' )" ), "the text {$text} is translatable in the iarf-network domain, with a translator comment" );
}
foreach ( [ '%1$s approved your request to include %2$s in %3$s.', '%1$s declined your request to include %2$s in %3$s.' ] as $text ) {
    check( str_contains( $core, "/* translators: 1: the administrator's name, 2: the record's name, 3: the group's name. */" ) && str_contains( $core, "__( '{$text}', 'iarf-network' )" ), "the text {$text} is translatable in the iarf-network domain, with a translator comment" );
}
check( str_contains( $core, "__( 'A request about group contacts has changed since.', 'iarf-network' )" ), 'the settled text of a decision notice is translatable in the iarf-network domain' );

// The catalogue lists both, as on-site notices only.
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/class-notification-catalogue.php';
check_same( [], IARF_Notification_Catalogue::validate(), 'the catalogue validates' );
foreach ( [ 'group_contacts.contacts_request.v1', 'group_contacts.contacts_steward_shared.v1' ] as $event ) {
    $descriptor = IARF_Notification_Catalogue::get( $event );
    check_same( [ [], [ 'in_app' ], true, 'IARF_Group_Contacts_Official_Notices', '/network/admin/contacts/' ], [ IARF_Notification_Catalogue::validate( $descriptor ), $descriptor['channels'], $descriptor['in_app_only'], $descriptor['producer'], $descriptor['management_url'] ], "{$event} is an in-app notice of this producer for site administrators" );
}
$descriptor = IARF_Notification_Catalogue::get( 'group_contacts.contacts_request_decided.v1' );
check_same( [ [], [ 'in_app' ], true, 'IARF_Group_Contacts_Official_Notices', '/network/groups/', 'steward_who_asked_for_the_record' ], [ IARF_Notification_Catalogue::validate( $descriptor ), $descriptor['channels'], $descriptor['in_app_only'], $descriptor['producer'], $descriptor['management_url'], $descriptor['audience'] ], 'group_contacts.contacts_request_decided.v1 is an in-app notice of this producer for the requesting steward' );

// =========================================================================
// Notices to the requesting steward of a decision
// =========================================================================

$fake = officials_world();
register_controllers();
$sharing = new IARF_Group_Contacts_Sharing_Service();
foreach ( [ '34' => 'Nia New', '35' => 'Ola Old', '36' => 'Pia Self', '37' => 'Quinn Asked' ] as $id => $name ) {
    $fake->person( $id, $name );
    $fake->records[ 'contact:' . $id ]['admin_only'] = true;
}
$ask = static function ( string $id ) {
    as_user( STEWARD );
    group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => $id, 'mode' => 'request' ] );
    return sharing_of( 'contact', $id );
};

// Approved: only the steward who asked is told, once, keyed by the decision.
$request = $ask( '30' );
check_same( [ SITE_ADMIN, OTHER_ADMIN ], notice_users( 'contacts_request', $request['id'] ), 'site administrators are told of the request first' );
as_user( SITE_ADMIN );
$GLOBALS['ledger_calls'] = $GLOBALS['channel_checks'] = [];
$sharing->decide( G, $request['id'], 'approve', SITE_ADMIN );
$approved_change = (int) change_rows( 'request_approved' )[count( change_rows( 'request_approved' ) ) - 1]['id'];
check_same( [ [ STEWARD ], [] ], [ notice_users( 'contacts_request_decided', $request['id'] ), notice_users( 'contacts_request', $request['id'] ) ], 'approving tells only the requesting steward, and the administrators\' request notice goes' );
check_same( [ [ STEWARD, 'in_app', 0, 'transactional' ] ], $GLOBALS['channel_checks'], 'the steward\'s in-app transactional channel is the one asked' );
check_same( [ "group_contacts_contacts_request_decided:{$approved_change}:" . STEWARD . ':in_app' ], $GLOBALS['ledger_calls'], 'delivered once, keyed by the decision\'s change log row' );
check_same( [
    'user_id'           => STEWARD,
    'item_id'           => $request['id'],
    'secondary_item_id' => G,
    'component_name'    => 'groups',
    'component_action'  => 'contacts_request_decided',
    'is_new'            => 1,
], array_diff_key( notices_of( 'contacts_request_decided' )[0], [ 'date_notified' => 1 ] ), 'a notice in the bell names the row and the group' );
as_user( STEWARD );
check_same( [ 'text' => 'Sam Site approved your request to include Ida Individual in Peace.', 'link' => 'https://example.invalid/network/groups/group-5/address-book/official' ], iarf_format_notification_manual( 'groups', 'contacts_request_decided', $request['id'], G ), 'the steward reads who approved which record in which group, linked to the group\'s steward page' );
check_same( [ null, null ], [ IARF_Group_Contacts_Official_Notices::snapshot( 'contacts_request_decided', $request['id'], G, SITE_ADMIN ), IARF_Group_Contacts_Official_Notices::snapshot( 'contacts_request_decided', $request['id'], G, MEMBER ) ], 'the snapshot answers no other reader' );
// Nor does it answer the steward themself once their stewardship has gone.
IARF_Group_Contacts_Official_Store::replace_stewards( G, [ SITE_ADMIN ] );
check_same( [ null, 'A request about group contacts has changed since.' ], [ IARF_Group_Contacts_Official_Notices::snapshot( 'contacts_request_decided', $request['id'], G, STEWARD ), iarf_format_notification_manual( 'groups', 'contacts_request_decided', $request['id'], G )['text'] ], 'a former steward\'s decision notice reads as settled' );
IARF_Group_Contacts_Official_Store::replace_stewards( G, [ SITE_ADMIN, STEWARD ] );
check_same( 'Sam Site approved your request to include Ida Individual in Peace.', iarf_format_notification_manual( 'groups', 'contacts_request_decided', $request['id'], G )['text'], 'and a steward again, it is named again' );
as_user( SITE_ADMIN );
check_same( 'A request about group contacts has changed since.', iarf_format_notification_manual( 'groups', 'contacts_request_decided', $request['id'], G )['text'], 'and anyone else reads the settled text' );
// A retry sends nothing twice, by decision or by delivery.
check_error( $sharing->decide( G, $request['id'], 'approve', SITE_ADMIN ), 'contacts_request_not_pending', 'the same decision again is refused' );
check_same( 1, IARF_Group_Contacts_Official_Notices::send_decided( $request['id'], G, $approved_change, SITE_ADMIN ), 'sending the same decision again had already delivered' );
check_same( 1, count( notices_of( 'contacts_request_decided' ) ), 'and still only one notice stands' );

// Declined: the steward is told, in the declined words, until the row goes.
$declined = $ask( '31' );
as_user( OTHER_ADMIN );
$sharing->decide( G, $declined['id'], 'decline', OTHER_ADMIN );
check_same( [ STEWARD ], notice_users( 'contacts_request_decided', $declined['id'] ), 'declining tells only the requesting steward' );
as_user( STEWARD );
check_same( 'Olga Other declined your request to include Ivo Individual in Peace.', iarf_format_notification_manual( 'groups', 'contacts_request_decided', $declined['id'], G )['text'], 'in the declined words' );
check_same( true, $sharing->steward_remove( G, $declined['id'], actor( 'steward', STEWARD ) ), 'the steward clears the declined row' );
check_same( [ null, [] ], [ sharing_of( 'contact', '31' ), notice_users( 'contacts_request_decided', $declined['id'] ) ], 'and its decision notice goes with it' );
check_same( 'A request about group contacts has changed since.', iarf_format_notification_manual( 'groups', 'contacts_request_decided', $declined['id'], G )['text'], 'and one still shown reads as changed since' );

// A steward who turned in-app notices off gets none.
$asked = $ask( '34' );
$GLOBALS['in_app_off'] = [ STEWARD ];
as_user( SITE_ADMIN );
$sharing->decide( G, $asked['id'], 'approve', SITE_ADMIN );
check_same( [], notice_users( 'contacts_request_decided', $asked['id'] ), 'with the in-app transactional channel off, the steward is told nothing' );
$GLOBALS['in_app_off'] = [];

// A former steward is told nothing.
$asked = $ask( '35' );
IARF_Group_Contacts_Official_Store::replace_stewards( G, [ SITE_ADMIN ] );
$sharing->decide( G, $asked['id'], 'approve', SITE_ADMIN );
check_same( [], notice_users( 'contacts_request_decided', $asked['id'] ), 'a steward who is no longer a steward of the group is told nothing' );
IARF_Group_Contacts_Official_Store::replace_stewards( G, [ SITE_ADMIN, STEWARD ] );

// A site administrator who is also the requester gets none of their own decision.
IARF_Group_Contacts_Official_Store::save_sharing( G, 'fake', 'contact', '36', 'request', 'Pia Self', true, SITE_ADMIN, 'steward' );
$asked = sharing_of( 'contact', '36' );
$sharing->decide( G, $asked['id'], 'approve', SITE_ADMIN );
check_same( [], notice_users( 'contacts_request_decided', $asked['id'] ), 'deciding your own request tells you nothing' );

// A site administrator's include over a request is its approval, told the same way.
$asked = $ask( '37' );
as_user( SITE_ADMIN );
$sharing->add( G, 'contact', '37', 'include', SITE_ADMIN );
check_same( [ [ STEWARD ], [] ], [ notice_users( 'contacts_request_decided', $asked['id'] ), notice_users( 'contacts_request', $asked['id'] ) ], 'including over a request tells the steward it was approved, and the request notice goes' );
as_user( STEWARD );
check_same( 'Sam Site approved your request to include Quinn Asked in Peace.', iarf_format_notification_manual( 'groups', 'contacts_request_decided', $asked['id'], G )['text'], 'in the approved words' );

// Erasure takes the steward's notice with the row, and ending the official status takes the rest.
$db = $GLOBALS['wpdb'];
$db->insert( IARF_Group_Contacts_Schema::table( 'erasures' ), [ 'provider' => 'fake', 'external_type' => 'contact', 'external_id' => '30', 'queued_at' => IARF_Group_Contacts_Store::now(), 'attempts' => 0 ] );
check_same( 1, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'the source erases a record a steward asked for' );
check_same( [ null, [] ], [ sharing_of( 'contact', '30' ), notice_users( 'contacts_request_decided', $request['id'] ) ], 'whose decision notice goes with it' );
as_user( SITE_ADMIN );
( new IARF_Group_Contacts_Official_Service() )->end( G, IARF_Group_Contacts_Official_Store::get( G )['revision'], SITE_ADMIN );
check_same( [], notice_users( 'contacts_request_decided', $asked['id'] ), 'the end of the official status removes them' );
check_same( [], $GLOBALS['notices'], 'no notice is left standing' );
clean( $fake, 'steward decision notices' );

// =========================================================================
// After review (3e-N2): not found, conflicts outside groups, the daily job,
// site administrators' excludes, suppressed addresses, a steward's fresh read
// =========================================================================

// Fix 2: a source that answers without the record does not have it; only a
// source that cannot answer is unavailable.
$fake = officials_world();
$db = $GLOBALS['wpdb'];
as_user( SITE_ADMIN );
$ada_id = mirror( 'contact:1' );
$service = new IARF_Group_Contacts_Records_Service();
$patch = static fn( string $type, string $id, array $body ) => admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => $type, 'external_id' => $id ], $body );
$fake->refuse['update'] = [ 'code' => 'provider_not_found', 'data' => [ 'status' => 404 ], 'message' => 'Gone.' ];
check_same( 'contacts_provider_record_not_found 404', outcome( $patch( 'contact', '1', [ 'expected_revision' => 1, 'fields' => [ 'country' => 'FR' ] ] ) ), 'a record the source no longer has when it is written is not found, not unavailable' );
check_same( 'contacts_provider_record_not_found 404', outcome( $service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'country' => 'FR' ] ) ), 'through a group too' );
unset( $fake->refuse['update'] );
$kept = $fake->records['contact:1'];
unset( $fake->records['contact:1'] );
$updates = count( $fake->updates() );
check_same( 'contacts_provider_record_not_found 404', outcome( $service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'country' => 'FR' ] ) ), 'a record the source answers without, read before a write through a group, is not found' );
$fake->records['contact:1'] = $kept;
response_data( $patch( 'contact', '1', [ 'expected_revision' => 1, 'fields' => [ 'country' => 'FR' ] ] ) );
$written = last_history();
unset( $fake->records['contact:1'] );
check_same( 'contacts_provider_record_not_found 404', outcome( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $written['id'] ] ) ), 'an undo of a record the source no longer has is not found' );
$fake->records['contact:1'] = $kept;
$fake->faults['records'] = new WP_Error( 'down', 'Down' );
check_same( 'contacts_provider_unavailable 503', outcome( admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $written['id'] ] ) ), 'while a source that cannot answer is unavailable' );
unset( $fake->faults['records'] );
check_same( [ $updates + 1, null ], [ count( $fake->updates() ), IARF_Group_Contacts_Official_History::get( $written['id'] )['undone_at'] ], 'and none of them wrote or undid anything' );

// Fix 3: outside groups, the record read first decides, in this route's words.
$fake->change( 'contact:1', [ 'website' => 'https://changed.example.org' ] );
$current = $fake->records['contact:1']['revision'];
$updates = count( $fake->updates() );
$stale = $patch( 'contact', '1', [ 'expected_revision' => $current - 1, 'fields' => [ 'country' => 'DE' ] ] );
check_same(
    [ 'contacts_official_conflict', 409, 'This record changed in Fake records since you read it. Read it again before you change it.', $current ],
    [ $stale->get_error_code(), status_of( $stale ), $stale->get_error_message(), data_of( $stale, 'current_revision' ) ],
    'a revision older than the one just read is a conflict with the read\'s revision, in this route\'s words'
);
check_same( $updates, count( $fake->updates() ), 'and the source is not asked to write' );
$fake->refuse['update'] = [ 'code' => 'provider_conflict', 'data' => [ 'status' => 409, 'current_revision' => 77 ], 'message' => 'Changed.' ];
$raced = $patch( 'contact', '1', [ 'expected_revision' => $current, 'fields' => [ 'country' => 'DE' ] ] );
unset( $fake->refuse['update'] );
check_same( [ 'contacts_official_conflict', 'This record changed in Fake records since you read it. Read it again before you change it.', 77 ], [ $raced->get_error_code(), $raced->get_error_message(), data_of( $raced, 'current_revision' ) ], 'so does the source\'s own conflict, with its revision' );
clean( $fake, 'not found and conflicts' );

// Fix 4: the daily job empties the trash while the history table is missing.
$fake = officials_world();
$db = $GLOBALS['wpdb'];
$trashed = contacts_record( G, 'Long Gone', [ 'deleted_at' => gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS ) ] );
$db->pdo->exec( 'DROP TABLE ' . IARF_Group_Contacts_Schema::table( 'official_history' ) );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '4' );
check_same( [ false, true ], [ IARF_Group_Contacts_Schema::ready(), IARF_Group_Contacts_Schema::records_ready() ], 'without the history table the records\' own tables are ready' );
IARF_Group_Contacts_Lifecycle::run_daily();
check_same( null, contact_row( $trashed ), 'and the daily job still empties the trash' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( [ '6', true ], [ get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), IARF_Group_Contacts_Schema::ready() ], 'the next request brings the history table back' );

// Fix 5: a site administrator's exclude of a member's or an individual's
// record stays theirs, whatever the switch.
$fake = officials_world();
register_controllers();
set_stewards_share( true );
$fake->person( '33', 'Una Individual' );
$fake->records['contact:33']['admin_only'] = true;
$fake->person( '40', 'Pat Partner' );
$sharing = new IARF_Group_Contacts_Sharing_Service();
$sharing->add( G, 'contact', '30', 'exclude', SITE_ADMIN );
$sharing->add( G, 'contact', '40', 'exclude', SITE_ADMIN );
as_user( STEWARD );
check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'exclude' ] ) ), 'a steward keeps out an individual\'s record' );
set_stewards_share( false );
check_same( 'ok', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '33', 'mode' => 'request' ] ) ), 'and, with the switch off, asks for another' );
set_stewards_share( true );
$can_remove = static function () {
    $can = [];
    foreach ( response_data( group_route( 'GET', '/contacts/official' ) )['sharing'] as $row ) $can[ $row['external_id'] ] = $row['can_remove'] ?? 'missing';
    ksort( $can );
    return $can;
};
check_same( [ '30' => false, '31' => true, '33' => true, '40' => true ], $can_remove(), 'the steward view says which rows the steward may remove: not a site administrator\'s exclude of an individual\'s record' );
$excluded = sharing_of( 'contact', '30' );
$fake->calls = [];
$refused = group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => $excluded['id'] ] );
check_same(
    [ 'contacts_official_admin_only', 403, 'A site administrator kept this record out of the group. Only a site administrator can let it back in.' ],
    [ $refused instanceof WP_Error ? $refused->get_error_code() : 'removed', status_of( $refused ), $refused instanceof WP_Error ? $refused->get_error_message() : '' ],
    'a steward may not lift it'
);
check_same( [ [ [ 'type' => 'contact', 'id' => '30' ] ], actor( 'steward', STEWARD ) ], $fake->calls_of( 'records' )[0] ?? null, 'after asking the source afresh, as the steward' );
check_same( 'contacts_official_admin_only', ( $refused = group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'include' ] ) ) instanceof WP_Error ? $refused->get_error_code() : 'included', 'nor include over it' );
$ida_local = contacts_record( G, 'Ida Local' );
check_same( 'contacts_official_admin_only', ( $refused = group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $ida_local ], [ 'type' => 'contact', 'external_id' => '30' ] ) ) instanceof WP_Error ? $refused->get_error_code() : 'linked', 'nor link a record to it' );
check_same( [ 'exclude', SITE_ADMIN ], [ sharing_of( 'contact', '30' )['mode'], sharing_of( 'contact', '30' )['created_by'] ], 'the exclude stands as the site administrator made it' );
check_same( 'ok', outcome( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => sharing_of( 'contact', '40' )['id'] ] ) ), 'a site administrator\'s exclude of an ordinary record the steward lifts' );
check_same( 'ok', outcome( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => sharing_of( 'contact', '31' )['id'] ] ) ), 'and its own exclude of an individual\'s record' );
$fake->records['contact:30']['admin_only'] = false;
check_same( 'ok', outcome( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => $excluded['id'] ] ) ), 'the source\'s answer decides: a record no longer an individual\'s the steward may let back in' );
$fake->records['contact:30']['admin_only'] = true;
as_user( SITE_ADMIN );
$sharing->add( G, 'contact', '30', 'exclude', SITE_ADMIN );
check_same( [ '30' => true, '33' => true ], $can_remove(), 'a site administrator may remove every row' );
set_api_access( 'read' );
as_user( SITE_ADMIN, 'agent' );
set_switch( true );
check_same( [ '30' => false, '33' => false ], $can_remove(), 'a route that writes nothing in the group removes nothing' );
set_api_access( 'full' );
as_user( STEWARD );
set_stewards_share( false );
check_same( [ '30' => false, '33' => true ], $can_remove(), 'with the switch off, a steward withdraws a request and lifts no individual\'s record' );
clean( $fake, 'site administrators\' excludes' );

// Fix 6: an address suppressed site-wide, or for the row's group, never
// enters the history and is never written back.
$fake = officials_world();
as_user( SITE_ADMIN );
$fake->change( 'contact:2', [ 'emails' => [ 'mem@example.org', 'gone@example.org' ] ] );
IARF_Group_Contacts_Suppression::suppress( IARF_Group_Contacts_Suppression::SITE_WIDE, 'gone@example.org', IARF_Group_Contacts_Suppression::ERASED );
$current = $fake->records['contact:2']['revision'];
$updates = count( $fake->updates() );
$refused = $patch( 'contact', '2', [ 'expected_revision' => $current, 'fields' => [ 'emails' => [ 'mem@example.org', 'GONE@example.org' ] ] ] );
check_same( [ 'contacts_address_unavailable', 409, $updates ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'saved', status_of( $refused ), count( $fake->updates() ) ], 'a write outside groups never sends an address suppressed site-wide' );
check_same( 'ok', outcome( $patch( 'contact', '2', [ 'expected_revision' => $current, 'fields' => [ 'emails' => [ 'new@example.org' ] ] ] ) ), 'one that drops it is written' );
check_same( [ [ 'mem@example.org' ], [ 'new@example.org' ] ], [ last_history()['before']['emails'], last_history()['after']['emails'] ], 'and the history does not keep the suppressed address it replaced' );
IARF_Group_Contacts_Suppression::suppress( G, 'group-only@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
$row = [ 'contact_id' => null, 'provider' => 'fake', 'type' => 'contact', 'external_id' => '31', 'display_name' => 'Ivo Individual', 'before' => [ 'emails' => [ 'a@example.org', 'group-only@example.org' ] ], 'after' => [ 'emails' => [ 'a@example.org' ] ], 'revision_before' => 1, 'revision_after' => 2, 'user_id' => SITE_ADMIN, 'role' => 'site_admin', 'via' => 'app' ];
$in_group = IARF_Group_Contacts_Official_History::record( [ 'group_id' => G ] + $row );
$outside = IARF_Group_Contacts_Official_History::record( [ 'group_id' => 0 ] + $row );
check_same( [ [ 'a@example.org' ], [ 'a@example.org', 'group-only@example.org' ] ], [ IARF_Group_Contacts_Official_History::get( (int) $in_group )['before']['emails'], IARF_Group_Contacts_Official_History::get( (int) $outside )['before']['emails'] ], 'an address suppressed for a group stays out of that group\'s rows; outside groups only site-wide suppression counts' );
// An undo of a change involving a suppressed address: see 3e-N3, fix 3.
clean( $fake, 'suppressed addresses' );

// Fix 8: a steward's write-through follows the source's answer, not the
// group's copy, on whether a record is a member's or an individual's.
$fake = officials_world();
as_user( STEWARD );
$ada_id = mirror( 'contact:1' );
$fake->records['contact:1']['admin_only'] = true;
$updates = count( $fake->updates() );
$refused = ( new IARF_Group_Contacts_Records_Service() )->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Steward' ] );
check_same( [ 'contacts_field_official', 403, [ 'display_name' ], $updates ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'saved', status_of( $refused ), data_of( $refused, 'fields' ), count( $fake->updates() ) ], 'a steward does not write a record the source now says is an individual\'s, and the source is not asked' );
as_user( SITE_ADMIN );
$saved = ( new IARF_Group_Contacts_Records_Service() )->update( contacts_policy( G, SITE_ADMIN ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Admin' ] );
check_same( 'Ada Admin', $saved['display_name'] ?? null, 'a site administrator still does' );
clean( $fake, 'a steward\'s fresh read' );

// =========================================================================
// After the second review (3e-N3): the role a sharing row was made in,
// erasure of every suppressed address, undo and suppressed addresses, a
// steward's request over an exclude, the link after a refused write
// =========================================================================

$suppress = static fn( string $email, int $group_id = IARF_Group_Contacts_Suppression::SITE_WIDE ) => IARF_Group_Contacts_Suppression::suppress( $group_id, $email, IARF_Group_Contacts_Suppression::ERASED );
$patch = static fn( string $type, string $id, array $body ) => admin_route( 'can_change_official', 'update_source_record', 'PATCH', [ 'provider' => 'fake', 'type' => $type, 'external_id' => $id ], $body );
$undo = static fn( int $history_id ) => admin_route( 'can_change_official', 'undo_history', 'POST', [ 'history_id' => $history_id ] );
$site_admin_exclude = 'A site administrator kept this record out of the group. Only a site administrator can let it back in.';

// Fix 1: an exclude a site administrator made stays theirs, whatever becomes
// of their role or account.
$fake = officials_world();
register_controllers();
set_stewards_share( true );
$sharing = new IARF_Group_Contacts_Sharing_Service();
$sharing->add( G, 'contact', '30', 'exclude', OTHER_ADMIN );
as_user( STEWARD );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'exclude' ] );
check_same( [ 'site_admin', 'steward' ], [ sharing_of( 'contact', '30' )['created_role'], sharing_of( 'contact', '31' )['created_role'] ], 'each row keeps the role its maker acted in' );
$ida_local = contacts_record( G, 'Ida Local' );
foreach ( [
    'after that site administrator loses the role' => static function () { $GLOBALS['fixture_users'][ OTHER_ADMIN ]['caps'] = []; },
    'after the account is deleted'                => static function () { unset( $GLOBALS['fixture_users'][ OTHER_ADMIN ] ); },
] as $when => $change ) {
    $change();
    check_same( false, IARF_Group_Contacts_Official_Locks::is_site_admin( OTHER_ADMIN ), "the maker is no site administrator {$when}" );
    $excluded = sharing_of( 'contact', '30' );
    $row = array_values( array_filter( response_data( group_route( 'GET', '/contacts/official' ) )['sharing'], static fn( $row ) => '30' === $row['external_id'] ) )[0];
    check_same( false, $row['can_remove'], "the steward view still offers no removal {$when}" );
    foreach ( [
        'remove it'    => group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => $excluded['id'] ] ),
        'include over' => group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'include' ] ),
        'link to it'   => group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $ida_local ], [ 'type' => 'contact', 'external_id' => '30' ] ),
    ] as $what => $refused ) {
        check_same( [ 'contacts_official_admin_only', $site_admin_exclude ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'done', $refused instanceof WP_Error ? $refused->get_error_message() : '' ], "a steward may not {$what} {$when}" );
    }
    check_same( [ 'exclude', OTHER_ADMIN, 'site_admin' ], [ sharing_of( 'contact', '30' )['mode'], sharing_of( 'contact', '30' )['created_by'], sharing_of( 'contact', '30' )['created_role'] ], "and the exclude stands {$when}" );
}
// The same link, when the rows cannot be read, is a storage failure, and it does not take the exclude over.
as_user( STEWARD );
$GLOBALS['wpdb']->fail_sql = '"' . IARF_Group_Contacts_Schema::table( 'sharing' ) . '" WHERE group_id = ' . G . ' AND provider';
$unread = group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $ida_local ], [ 'type' => 'contact', 'external_id' => '30' ] );
check_same( [ 'contacts_storage_unavailable', 'exclude', OTHER_ADMIN ], [ $unread instanceof WP_Error ? $unread->get_error_code() : 'done', sharing_of( 'contact', '30' )['mode'], sharing_of( 'contact', '30' )['created_by'] ], 'a steward\'s link over a site administrator\'s exclude, when the rows cannot be read, is a storage failure and keeps the exclude' );
contacts_user( OTHER_ADMIN, 'Olga Other', [ 'manage_options' ] );
as_user( SITE_ADMIN );
check_same( 'ok', outcome( group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $ida_local ], [ 'type' => 'contact', 'external_id' => '30' ] ) ), 'a site administrator lets it back in by a link' );
check_same( [ 'include', SITE_ADMIN, 'site_admin' ], [ sharing_of( 'contact', '30' )['mode'], sharing_of( 'contact', '30' )['created_by'], sharing_of( 'contact', '30' )['created_role'] ], 'and the include the link writes keeps that role' );
clean( $fake, 'the role a row was made in' );

// Fix 2: the eraser deletes every change holding any address it suppresses.
$fake = officials_world();
as_user( SITE_ADMIN );
$service = new IARF_Group_Contacts_Records_Service();
$ada_id = mirror( 'contact:1' );
$org_id = mirror( 'entity:9' );
$service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'emails' => [ [ 'email' => 'ada@example.org', 'is_primary' => true ], [ 'email' => 'Ada.Work@example.org' ] ] ] );
$service->update( contacts_policy( G, SITE_ADMIN ), $org_id, (int) contact_row( $org_id )['revision'], [ 'emails' => [ [ 'email' => 'info@example.org', 'is_primary' => true ], [ 'email' => 'ada.work@example.org' ] ] ] );
$org_row = last_history();
check_same( [ 'info@example.org', 'ada.work@example.org' ], $org_row['after']['emails'], 'the foundation\'s change holds Ada\'s second address' );
IARF_Group_Contacts_Privacy::erase( 'ada@example.org', 1 );
check_same( [ true, null ], [ IARF_Group_Contacts_Suppression::is_suppressed( G, 'ada.work@example.org' ), IARF_Group_Contacts_Official_History::get( $org_row['id'] ) ], 'erasing Ada by her first address suppresses the second and removes the foundation\'s change that held it' );
check_same( [], history(), 'so no change holds an address the eraser suppressed' );
clean( $fake, 'erasure of every suppressed address' );

// Fix 3: an undo refuses where an address the change involves is suppressed.
$fake = officials_world();
$db = $GLOBALS['wpdb'];
as_user( SITE_ADMIN );
$refusal = [ 'contacts_history_address_unavailable', 409, 'This change cannot be undone here, because an email address it involves must not be recorded again. Make any change still needed in Fake records.' ];
$refusal_of = static fn( $result ) => [ $result instanceof WP_Error ? $result->get_error_code() : 'undone', status_of( $result ), $result instanceof WP_Error ? $result->get_error_message() : '' ];
// (a) A change that removed an address suppressed since.
$fake->change( 'contact:31', [ 'emails' => [ 'ivo@example.org', 'late@example.org' ] ] );
check_same( 'ok', outcome( $patch( 'contact', '31', [ 'expected_revision' => $fake->records['contact:31']['revision'], 'fields' => [ 'emails' => [ 'ivo@example.org' ] ] ] ) ), 'a change removes an address' );
$removed = last_history();
$suppress( 'late@example.org' );
$updates = count( $fake->updates() );
check_same( $refusal, $refusal_of( $undo( $removed['id'] ) ), 'once that address is suppressed, the change is not undone' );
check_same( [ $updates, null ], [ count( $fake->updates() ), IARF_Group_Contacts_Official_History::get( $removed['id'] )['undone_at'] ], 'nothing is written, and the change is not marked undone' );
$db->delete( IARF_Group_Contacts_Schema::table( 'suppressions' ), [ 'email_hmac' => IARF_Group_Contacts_Suppression::hash( 'late@example.org' ) ] );
check_same( 'ok', outcome( $undo( $removed['id'] ) ), 'once the suppression is lifted, it can be undone' );
check_same( [ 'emails' => [ 'ivo@example.org', 'late@example.org' ] ], $fake->updates()[ count( $fake->updates() ) - 1 ]['fields'], 'putting the address back' );
// (b) A change that left a suppressed address in place.
$fake->change( 'entity:9', [ 'emails' => [ 'info@example.org', 'keep@example.org' ] ] );
check_same( 'ok', outcome( $patch( 'entity', '9', [ 'expected_revision' => $fake->records['entity:9']['revision'], 'fields' => [ 'emails' => [ 'info@example.org', 'keep@example.org', 'new9@example.org' ] ] ] ) ), 'a change adds an address beside one it keeps' );
$added = last_history();
$suppress( 'keep@example.org' );
$updates = count( $fake->updates() );
check_same( $refusal, $refusal_of( $undo( $added['id'] ) ), 'once the kept address is suppressed, the change is not undone' );
check_same( [ $updates, [ 'info@example.org', 'keep@example.org', 'new9@example.org' ] ], [ count( $fake->updates() ), $fake->records['entity:9']['fields']['emails'] ], 'the source is not asked to write, and keeps the address the change did not remove' );
// The source's record as read decides too: an address held before and
// after, which the history left out because it was suppressed already.
$suppress( 'quiet@example.org' );
$fake->set( 'contact:30', [ 'emails' => [ 'ida@example.org', 'quiet@example.org', 'b30@example.org' ] ], 7 );
$quiet = IARF_Group_Contacts_Official_History::record( [ 'group_id' => 0, 'contact_id' => null, 'provider' => 'fake', 'type' => 'contact', 'external_id' => '30', 'display_name' => 'Ida Individual', 'before' => [ 'emails' => [ 'ida@example.org', 'quiet@example.org' ] ], 'after' => [ 'emails' => [ 'ida@example.org', 'quiet@example.org', 'b30@example.org' ] ], 'revision_before' => 6, 'revision_after' => 7, 'user_id' => SITE_ADMIN, 'role' => 'site_admin', 'via' => 'app' ] );
check_same( [ 'ida@example.org' ], IARF_Group_Contacts_Official_History::get( (int) $quiet )['before']['emails'], 'the history left the suppressed address out' );
$updates = count( $fake->updates() );
check_same( $refusal, $refusal_of( $undo( (int) $quiet ) ), 'so the record as read refuses the undo, which would remove it from the source' );
check_same( $updates, count( $fake->updates() ), 'and nothing is written' );
// (c) A change without addresses is unaffected.
$fake->change( 'contact:2', [ 'emails' => [ 'mem@example.org', 'hush@example.org' ] ] );
check_same( 'ok', outcome( $patch( 'contact', '2', [ 'expected_revision' => $fake->records['contact:2']['revision'], 'fields' => [ 'country' => 'DK' ] ] ) ), 'a change of country' );
$country = last_history();
$suppress( 'hush@example.org' );
check_same( 'ok', outcome( $undo( $country['id'] ) ), 'is undone whatever addresses the record holds' );
check_same( [ 'country' => '' ], $fake->updates()[ count( $fake->updates() ) - 1 ]['fields'], 'writing back only the country' );
// (d) A change whose only difference was an address suppressed before it:
// the history holds the same list before and after, so nothing can be put back.
$suppress( 'gone@example.org' );
$fake->change( 'contact:31', [ 'emails' => [ 'ivo@example.org', 'gone@example.org' ] ] );
check_same( 'ok', outcome( $patch( 'contact', '31', [ 'expected_revision' => $fake->records['contact:31']['revision'], 'fields' => [ 'emails' => [ 'ivo@example.org' ] ] ] ) ), 'a change drops an address suppressed already' );
$dropped = last_history();
check_same( [ [ 'ivo@example.org' ], [ 'ivo@example.org' ] ], [ $dropped['before']['emails'], $dropped['after']['emails'] ], 'the history holds the same list before and after' );
$updates = count( $fake->updates() );
$nothing = $undo( $dropped['id'] );
check_same( [ 'contacts_history_nothing_to_undo', 409, 'The record already holds what this change replaced, so there is nothing to undo.' ], $refusal_of( $nothing ), 'the undo says there is nothing to put back' );
check_same( [ $updates, null ], [ count( $fake->updates() ), IARF_Group_Contacts_Official_History::get( $dropped['id'] )['undone_at'] ], 'writes nothing, and leaves the change not undone' );
clean( $fake, 'undo and suppressed addresses' );

// Fix 4: a steward's request over a site administrator's exclude.
$fake = officials_world();
register_controllers();
set_stewards_share( true );
( new IARF_Group_Contacts_Sharing_Service() )->add( G, 'contact', '30', 'exclude', SITE_ADMIN );
as_user( STEWARD );
$fake->calls = [];
$refused = group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '30', 'mode' => 'request' ] );
check_same( [ 'contacts_official_admin_only', 403, $site_admin_exclude ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a steward who may share is told a site administrator\'s exclude stands, not that no request is needed' );
check_same( [ [ [ 'type' => 'contact', 'id' => '30' ] ], actor( 'steward', STEWARD ) ], $fake->calls_of( 'records' )[0] ?? null, 'after reading the record as the include would' );
check_same( 'contacts_request_not_needed 400', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'request' ] ) ), 'without such an exclude, no request is needed' );
group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'exclude' ] );
check_same( 'contacts_request_not_needed 400', outcome( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '31', 'mode' => 'request' ] ) ), 'nor over the steward\'s own exclude' );
clean( $fake, 'a steward\'s request over an exclude' );

// Fix 5: a refused write-through leaves the link knowing what the source said.
$fake = officials_world();
register_controllers();
as_user( STEWARD );
$ada_id = mirror( 'contact:1' );
check( [] !== response_data( group_route( 'GET', '/contacts/(?P<contact_id>\d+)', [ 'contact_id' => $ada_id ] ) )['official']['writable'], 'the steward is offered the linked record\'s fields' );
$fake->records['contact:1']['admin_only'] = true;
check_error( ( new IARF_Group_Contacts_Records_Service() )->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'display_name' => 'Ada Steward' ] ), 'contacts_field_official', 'a write the source\'s fresh answer refuses' );
check_same( 1, (int) link_raw( $ada_id )['admin_only'], 'leaves the link marked as a member\'s or an individual\'s' );
check_same( [], response_data( group_route( 'GET', '/contacts/(?P<contact_id>\d+)', [ 'contact_id' => $ada_id ] ) )['official']['writable'], 'so the record no longer offers fields every write would refuse' );
clean( $fake, 'the link after a refused write' );

// The path names the group a designation is for, whatever the body says.
as_user( SITE_ADMIN );
$from_body = $designate( [ 'group_id' => 9999 ] );
check_same( 'ok', outcome( $from_body ), 'a body naming another group does not move a designation of the group in the path' );
check_same( null, IARF_Group_Contacts_Official_Store::get( 9999 ), 'and no official group is made for the group the body names' );

finish( 'group_contacts_officials_3e_test' );
