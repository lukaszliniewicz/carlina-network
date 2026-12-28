<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Official groups in Admin > Contacts: the conditions a group must meet, its
 * designation and stewards, ending it, includes and excludes, the provider
 * search, "run now", the site switches that go with them, the settings read
 * a group admin sees, and who may use each route: site administrators in the
 * app, their agents and API clients with the site's agent switch off and on,
 * and nobody else.
 *
 * The provider is N1's fake, so these tests also hold the Network to never
 * calling it inside a transaction.
 *
 *   php tests/group_contacts_official_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/fixtures/group_contacts_fake_provider.php';

const G = 5;
const PARENT_GROUP = 6;
const PLAIN = 7;
const SITE_ADMIN = 1;
const GROUP_ADMIN = 2;
const MEMBER = 3;
const MOD = 4;
const HEIR = 5;
const BANNED = 6;
const UNAPPROVED = 7;
const OUTSIDER = 8;
const INVITED = 9;
const EDGES = 'wp_iarf_group_hierarchy_edges';

$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-official-log' );
ini_set( 'error_log', $error_log );

function iarf_group_hierarchy_edges_table() { return EDGES; }

/** A fresh site with groups, people and the fake provider (unless $register is false). */
function official_world( bool $register = true ): Group_Contacts_Fake_Provider {
    $db = contacts_world();
    $db->pdo->exec( 'CREATE TABLE ' . EDGES . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, child_group_id INTEGER NOT NULL, parent_group_id INTEGER NOT NULL, status TEXT NOT NULL)' );
    IARF_Group_Contacts_Providers::reset_for_tests();
    IARF_Group_Contacts_Official_Store::forget();
    $fake = new Group_Contacts_Fake_Provider( 'fake' );
    if ( $register ) {
        add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) use ( $fake ) {
            if ( 1 === $version ) $registry::register( $fake );
        }, 10, 2 );
    }
    do_action( 'plugins_loaded' );
    $fake->scope_list = [
        '7' => [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ],
        '8' => [ 'id' => '8', 'label' => 'Peacebuilding', 'description' => 'Peace work' ],
    ];
    contacts_group( G, [ 'name' => 'Peace &amp; Justice' ] );
    contacts_group( PARENT_GROUP, [ 'name' => 'Parent' ] );
    contacts_group( PLAIN, [ 'name' => 'Plain' ] );
    contacts_user( SITE_ADMIN, 'Sam Site', [ 'manage_options' ] );
    contacts_user( GROUP_ADMIN, 'Gale Admin' );
    contacts_user( MEMBER, 'Mo Member' );
    contacts_user( MOD, 'Max Mod' );
    contacts_user( HEIR, 'Hal Heir' );
    contacts_user( BANNED, 'Ban Ned' );
    contacts_user( UNAPPROVED, 'Una Pending', [], '', 'pending' );
    contacts_user( OUTSIDER, 'Otto Outside' );
    contacts_user( INVITED, 'Ivy Invited' );
    contacts_member( G, GROUP_ADMIN, 'admin' );
    contacts_member( G, MEMBER );
    contacts_member( G, MOD, 'mod' );
    contacts_member( G, HEIR );
    contacts_grant( G, HEIR, 'parent' );
    contacts_member( G, BANNED, 'banned' );
    contacts_member( G, UNAPPROVED );
    contacts_member( G, INVITED, 'invited' );
    contacts_member( PLAIN, GROUP_ADMIN, 'admin' );
    wp_set_current_user( SITE_ADMIN );
    return $fake;
}

/** @return string[] Condition codes, the ones that do not refuse marked. */
function codes( array $conditions ): array {
    return array_map( static fn( $condition ) => $condition['code'] . ( $condition['blocking'] ? '' : ' (not blocking)' ), $conditions );
}

function blocked_by( $result ): ?array {
    return $result instanceof WP_Error && 'contacts_official_blocked' === $result->get_error_code() ? $result->get_error_data()['conditions'] : null;
}

function status_of( $result ): int {
    if ( $result instanceof WP_Error ) return (int) ( $result->get_error_data()['status'] ?? 0 );
    return $result instanceof WP_REST_Response ? $result->get_status() : 0;
}

function data_of( $result, string $key ) {
    return $result instanceof WP_Error ? ( $result->get_error_data()[ $key ] ?? null ) : null;
}

/** @return list<array<string,mixed>> */
function change_rows( int $group_id, string $action ): array {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        'SELECT object_type, object_id, changed_fields, via, user_id FROM %i WHERE group_id = %d AND action = %s ORDER BY id ASC',
        IARF_Group_Contacts_Schema::table( 'changes' ),
        $group_id,
        $action
    ), ARRAY_A );
}

function link_rows( int $group_id ): array {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare( 'SELECT contact_id, external_type, external_id, status FROM %i WHERE group_id = %d ORDER BY id ASC', IARF_Group_Contacts_Schema::table( 'external_links' ), $group_id ), ARRAY_A );
}

function contact_row( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
    return is_array( $row ) ? $row : null;
}

function mirror( int $group_id, string $key ): int {
    return (int) ( IARF_Group_Contacts_Official_Store::links( $group_id, 'fake' )[ $key ]['contact_id'] ?? 0 );
}

/** One request to a controller method, its permission callback first, as WordPress runs them. */
function call_route( IARF_Group_Contacts_Admin_Controller $controller, string $permission, string $handler, string $method, array $params = [], array $body = [] ) {
    $request = rest_request_for( $method, registered_route( $handler, $method ), $params, $body );
    $allowed = $controller->$permission( $request );
    if ( true !== $allowed ) return $allowed;
    return $controller->$handler( $request );
}

function response_data( $result ) {
    return $result instanceof WP_REST_Response ? $result->get_data() : $result;
}

// =========================================================================
// Conditions
// =========================================================================

$fake = official_world( false );
$service = new IARF_Group_Contacts_Official_Service();
check_same( [ 'provider_missing', 'key_not_dedicated' ], codes( $service->conditions( G ) ), 'with no provider registered and no dedicated key, both are listed' );
check_error( $service->designate( G, 0, 'fake', [ '7' ], [], SITE_ADMIN ), 'contacts_official_blocked', 'and a designation is refused' );

$fake = official_world();
$db = $GLOBALS['wpdb'];
check_same( [ 'key_not_dedicated' ], codes( $service->conditions( G ) ), 'without a dedicated suppression key, the key is the condition left' );
$refused = $service->designate( G, 0, 'fake', [ '7' ], [ MEMBER ], SITE_ADMIN );
check_error( $refused, 'contacts_official_blocked', 'a group is not made official without a dedicated key' );
check_same( [ 409, [ 'key_not_dedicated' ] ], [ status_of( $refused ), blocked_by( $refused ) ], 'a 409 naming the condition' );
check_same( [], $fake->calls_of( 'scopes' ), 'a refused designation does not ask the provider' );

define( 'IARF_GROUP_CONTACTS_HMAC_KEY', 'fixture-dedicated-key-0123456789abcdef' );
check_same( [], codes( $service->conditions( G ) ), 'with a dedicated key, nothing stands in the way' );

$conditions = [
    'contacts_unavailable' => [
        static fn() => update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '0' ),
        static fn() => update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '1' ),
    ],
    'schema_not_current'   => [
        static fn() => update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' ),
        static fn() => update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, IARF_Group_Contacts_Schema::DB_VERSION ),
    ],
    'group_public'         => [
        static function () { $GLOBALS['fixture_groups'][ G ]['status'] = 'public'; },
        static function () { $GLOBALS['fixture_groups'][ G ]['status'] = 'private'; },
    ],
    'group_has_parent'     => [
        static fn() => $db->insert( EDGES, [ 'child_group_id' => G, 'parent_group_id' => PARENT_GROUP, 'status' => 'pending' ] ),
        static fn() => $db->query( 'DELETE FROM ' . EDGES ),
    ],
    'include_inherited'    => [
        static fn() => contacts_configure( G, [ 'include_inherited' => true ] ),
        static fn() => contacts_configure( G, [ 'include_inherited' => false ] ),
    ],
    'suppression_off'      => [
        static fn() => update_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION, '0' ),
        static fn() => delete_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION ),
    ],
];
foreach ( $conditions as $code => [ $on, $off ] ) {
    $on();
    check_same( [ $code ], codes( $service->conditions( G ) ), "{$code} is listed when it holds" );
    $refused = $service->designate( G, 0, 'fake', [ '7' ], [ MEMBER ], SITE_ADMIN );
    check_same( [ 409, [ $code ] ], [ status_of( $refused ), blocked_by( $refused ) ], "{$code} refuses a designation" );
    $off();
    check_same( [], codes( $service->conditions( G ) ), "and is gone once it no longer holds ({$code})" );
}
$db->insert( EDGES, [ 'child_group_id' => G, 'parent_group_id' => PARENT_GROUP, 'status' => 'revoked' ] );
check_same( [], codes( $service->conditions( G ) ), 'a revoked parent is no parent' );
$refused = $service->designate( G, 0, 'other', [ '7' ], [ MEMBER ], SITE_ADMIN );
check_same( [ 409, [ 'provider_missing' ] ], [ status_of( $refused ), blocked_by( $refused ) ], 'a provider that is not registered refuses a designation' );
check_same( null, IARF_Group_Contacts_Official_Store::get( G ), 'nothing was saved by any refusal' );
check_same( [], change_rows( G, 'official_set' ), 'or logged' );

// =========================================================================
// The designation: its shape, stewards and scopes
// =========================================================================

check_error( $service->designate( 999, 0, 'fake', [ '7' ], [], SITE_ADMIN ), 'contacts_group_not_found', 'a group that does not exist' );
check_same( 404, status_of( $service->designate( 999, 0, 'fake', [ '7' ], [], SITE_ADMIN ) ), 'is a 404' );
$bad = $service->designate( G, 0, 'Not a key', [ '7' ], [], SITE_ADMIN );
check_same( [ 'contacts_invalid', 'provider' ], [ $bad->get_error_code(), data_of( $bad, 'field' ) ], 'a provider key outside its pattern' );
foreach ( [ 'an integer scope id' => [ 7 ], 'a scope twice' => [ '7', '7' ], 'too many scopes' => array_map( 'strval', range( 1, 21 ) ) ] as $what => $scopes ) {
    $bad = $service->designate( G, 0, 'fake', $scopes, [], SITE_ADMIN );
    check_same( [ 'contacts_invalid', 'scopes', 400 ], [ $bad->get_error_code(), data_of( $bad, 'field' ), status_of( $bad ) ], "{$what} is refused" );
}
foreach ( [ 'a steward twice' => [ MEMBER, MEMBER ], 'a steward that is not an id' => [ 'Mo' ], 'a steward id of 0' => [ 0 ], 'too many stewards' => range( 100, 120 ) ] as $what => $stewards ) {
    $bad = $service->designate( G, 0, 'fake', [ '7' ], $stewards, SITE_ADMIN );
    check_same( [ 'contacts_invalid', 'stewards' ], [ $bad->get_error_code(), data_of( $bad, 'field' ) ], "{$what} is refused" );
}
$stale = $service->designate( G, 1, 'fake', [ '7' ], [], SITE_ADMIN );
check_same( [ 'contacts_conflict', 0 ], [ $stale->get_error_code(), data_of( $stale, 'current_revision' ) ], 'a group that is not official is at revision 0' );

$refused = $service->designate( G, 0, 'fake', [ '7' ], [ MEMBER, OUTSIDER, BANNED, HEIR, UNAPPROVED, INVITED, 999 ], SITE_ADMIN );
check_error( $refused, 'contacts_official_steward_invalid', 'stewards must be approved, confirmed direct members' );
check_same( [ 400, [ HEIR, BANNED, UNAPPROVED, OUTSIDER, INVITED, 999 ] ], [ status_of( $refused ), data_of( $refused, 'user_ids' ) ], 'naming everyone refused: inherited only, banned, unapproved, not a member, invited, no account' );

$fake->calls = [];
$unknown = $service->designate( G, 0, 'fake', [ '7', '99' ], [ MEMBER ], SITE_ADMIN );
check_same( [ 'contacts_official_scope_unknown', 400, [ '99' ] ], [ $unknown->get_error_code(), status_of( $unknown ), data_of( $unknown, 'scopes' ) ], 'a scope the provider does not offer is named' );
check_same( [ 'scopes' ], array_column( $fake->calls, 'method' ), 'the provider is asked for its scopes once' );

$fake->faults['scopes'] = new WP_Error( 'down', 'Down' );
$down = $service->designate( G, 0, 'fake', [ '7' ], [ MEMBER ], SITE_ADMIN );
check_same( [ 'contacts_provider_unavailable', 503 ], [ $down->get_error_code(), status_of( $down ) ], 'a provider that cannot answer is a 503' );
$fake->faults['scopes'] = new RuntimeException( 'Broken' );
check_error( $service->designate( G, 0, 'fake', [ '7' ], [ MEMBER ], SITE_ADMIN ), 'contacts_provider_unavailable', 'and so is one that throws' );
unset( $fake->faults['scopes'] );
check_same( null, IARF_Group_Contacts_Official_Store::get( G ), 'still nothing saved' );

// Contacts switched off in the group are listed but do not refuse.
groups_update_groupmeta( G, IARF_Group_Contacts_Settings::FEATURE_META, '0' );
check_same( [ 'group_contacts_off (not blocking)' ], codes( $service->conditions( G ) ), 'a group with contacts off is listed, not blocking' );
$view = $service->designate( G, 0, 'fake', [ '8', '7' ], [ MEMBER, GROUP_ADMIN ], SITE_ADMIN );
check( is_array( $view ), 'a site administrator makes the group official' );
check_same( [ 'id' => G, 'name' => 'Peace & Justice', 'status' => 'private' ], $view['group'], 'the view names the group in plain text' );
$official = $view['official'];
check_same( [ 'fake', 'Fake records', 1 ], [ $official['provider'], $official['provider_name'], $official['revision'] ], 'with its source and revision 1' );
check_same( [ [ 'id' => '7', 'label' => 'UN Advocacy', 'known' => true ], [ 'id' => '8', 'label' => 'Peacebuilding', 'known' => true ] ], $official['scopes'], 'its scopes in order, labelled' );
check_same( [ 'id' => SITE_ADMIN, 'name' => 'Sam Site' ], $official['official_by'], 'who made it official' );
check( is_string( $official['official_at'] ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T/', $official['official_at'] ), 'and when, in ISO form' );
check_same( [ '', true, null, [], 0 ], [ $official['reconcile']['status'], $official['reconcile']['due'], $official['reconcile']['reconciled_at'], $official['reconcile']['unknown_scopes'], $official['reconcile']['suppressed'] ], 'due for its first reconcile' );
check_same( 0, array_sum( $official['reconcile']['counts'] ), 'with nothing counted yet' );
check_same( [ [ 'id' => GROUP_ADMIN, 'name' => 'Gale Admin' ], [ 'id' => MEMBER, 'name' => 'Mo Member' ] ], $view['stewards'], 'its stewards' );
check_same( [ [], [ 'linked' => 0, 'departed' => 0, 'remembered' => 0 ] ], [ $view['sharing'], $view['mirrors'] ], 'no includes or mirrors yet' );
check_same( [ 'group_contacts_off (not blocking)' ], codes( $view['conditions'] ), 'and its conditions' );
check_same( [
    [ 'id' => GROUP_ADMIN, 'name' => 'Gale Admin', 'role' => 'admin' ],
    [ 'id' => MOD, 'name' => 'Max Mod', 'role' => 'mod' ],
    [ 'id' => MEMBER, 'name' => 'Mo Member', 'role' => 'member' ],
], $view['members'], 'the steward candidates: approved, confirmed direct members, by name' );
$stored = IARF_Group_Contacts_Official_Store::get( G );
check_same( [ [ '7', '8' ], [ '7' => 'UN Advocacy', '8' => 'Peacebuilding' ] ], [ $stored['scopes'], $stored['scope_labels'] ], 'the scopes are stored sorted, with their labels' );
check_same( [ [ 'object_type' => 'settings', 'object_id' => null, 'changed_fields' => 'provider,scopes,stewards', 'via' => 'app', 'user_id' => '1' ] ], change_rows( G, 'official_set' ), 'one official_set row' );
check_same( [], $fake->in_transaction, 'the provider was never called inside a transaction' );
groups_update_groupmeta( G, IARF_Group_Contacts_Settings::FEATURE_META, '1' );

$fixed = $service->designate( G, 1, 'other', [ '7' ], [], SITE_ADMIN );
check_same( [ 'contacts_official_provider_fixed', 400, 'provider' ], [ $fixed->get_error_code(), status_of( $fixed ), data_of( $fixed, 'field' ) ], 'an official group keeps its provider' );
$stale = $service->designate( G, 0, 'fake', [ '7' ], [], SITE_ADMIN );
check_same( [ 'contacts_conflict', 409, 1 ], [ $stale->get_error_code(), status_of( $stale ), data_of( $stale, 'current_revision' ) ], 'a stale revision is a revision conflict, not a refusal' );
$same = $service->designate( G, 1, 'fake', [ '7', '8' ], [ GROUP_ADMIN, MEMBER ], SITE_ADMIN );
check_same( 1, $same['official']['revision'], 'sending it back unchanged keeps the revision' );
check_same( [], change_rows( G, 'official_changed' ), 'and logs nothing' );
$changed = $service->designate( G, 1, 'fake', [ '7' ], [ GROUP_ADMIN, MEMBER ], SITE_ADMIN );
check_same( [ 2, [ '7' ] ], [ $changed['official']['revision'], array_column( $changed['official']['scopes'], 'id' ) ], 'a scope removed moves the revision' );
$changed = $service->designate( G, 2, 'fake', [ '7' ], [ MEMBER ], SITE_ADMIN );
check_same( [ 3, [ [ 'id' => MEMBER, 'name' => 'Mo Member' ] ] ], [ $changed['official']['revision'], $changed['stewards'] ], 'so does a steward removed' );
check_same( [ 'scopes', 'stewards' ], array_column( change_rows( G, 'official_changed' ), 'changed_fields' ), 'each change logged with what changed' );

$GLOBALS['fixture_groups'][ G ]['status'] = 'public';
check_same( [ 'group_public' ], codes( $service->conditions( G ) ), 'a condition that stops holding on an official group is listed' );
check_same( [ 'group_public' ], blocked_by( $service->designate( G, 3, 'fake', [ '7', '8' ], [ MEMBER ], SITE_ADMIN ) ), 'and refuses a change until it holds again' );
$GLOBALS['fixture_groups'][ G ]['status'] = 'private';

// A scope the provider no longer lists keeps the label stored when chosen.
$service->designate( G, 3, 'fake', [ '7', '8' ], [ MEMBER ], SITE_ADMIN );
unset( $fake->scope_list['8'] );
$view = $service->view( G );
check_same( [ 'id' => '8', 'label' => 'Peacebuilding', 'known' => false ], $view['official']['scopes'][1], 'a scope the provider dropped shows its stored label, not known' );
$fake->scope_list['8'] = [ 'id' => '8', 'label' => 'Peacebuilding', 'description' => 'Peace work' ];

// =========================================================================
// Includes, excludes and the provider search
// =========================================================================

$sharing = new IARF_Group_Contacts_Sharing_Service( $service );
$ada = $fake->person( '1', 'Ada Example', [ 'emails' => [ 'ada@example.org' ] ], [ '7' ] );
$cy = $fake->person( '3', 'Cy Unscoped', [ 'emails' => [ 'cy@example.org' ] ] );
$foundation = $fake->organisation( '9', 'Example Foundation', [], [ '7' ] );

check_error( $sharing->add( PLAIN, 'contact', '3', 'include', SITE_ADMIN ), 'contacts_not_official', 'a group that is not official has nothing to include' );
check_error( $sharing->add( 999, 'contact', '3', 'include', SITE_ADMIN ), 'contacts_group_not_found', 'nor does one that does not exist' );
$bad = $sharing->add( G, 'contact', '3', 'share', SITE_ADMIN );
check_same( [ 'contacts_invalid', 'mode' ], [ $bad->get_error_code(), data_of( $bad, 'field' ) ], 'a mode other than include or exclude' );
check_same( [ 'contacts_invalid_ref', 400 ], [ $sharing->add( G, 'contact', 'not an id!', 'include', SITE_ADMIN )->get_error_code(), status_of( $sharing->add( G, 'Contact', '3', 'include', SITE_ADMIN ) ) ], 'a ref outside the contract' );
$missing = $sharing->add( G, 'contact', '404', 'include', SITE_ADMIN );
check_same( [ 'contacts_provider_record_not_found', 404 ], [ $missing->get_error_code(), status_of( $missing ) ], 'a record the provider does not hold' );
$fake->faults['records'] = new WP_Error( 'down', 'Down' );
check_same( 503, status_of( $sharing->add( G, 'contact', '3', 'include', SITE_ADMIN ) ), 'a provider that cannot answer' );
unset( $fake->faults['records'] );
check_same( [], IARF_Group_Contacts_Official_Store::sharing( G, 'fake' ), 'nothing was included by any refusal' );

$db->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'due_at' => null ], [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::forget( G );
$fake->calls = [];
$view = $sharing->add( G, 'contact', '3', 'include', SITE_ADMIN );
check_same( [ [
    'id'             => $view['sharing'][0]['id'],
    'mode'           => 'include',
    'type'           => 'contact',
    'external_id'    => '3',
    'display_name'   => 'Cy Unscoped',
    'linked'         => false,
    'admin_only'     => false,
    'created_by'     => [ 'id' => SITE_ADMIN, 'name' => 'Sam Site' ],
    'created_at'     => $view['sharing'][0]['created_at'],
    'decided_by'     => null,
    'decided_at'     => null,
    'steward_shared' => false,
    'reviewed_by'    => null,
    'reviewed_at'    => null,
    'contact_id'     => null,
] ], $view['sharing'], 'an include names the record as the provider does, who made it and whether only a site administrator may share it' );
check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $view['sharing'][0]['created_at'] ), 'and when, in ISO form' );
check_same( true, $view['official']['reconcile']['due'], 'and marks the group due' );
[ $read_refs, $read_actor ] = $fake->calls_of( 'records' )[0];
check_same( [ [ [ 'type' => 'contact', 'id' => '3' ] ], [ 'role' => 'site_admin', 'user_id' => SITE_ADMIN ] ], [ $read_refs, $read_actor ], 'the record is read as the site administrator' );
$include_id = $view['sharing'][0]['id'];
$view = $sharing->add( G, 'contact', '3', 'exclude', SITE_ADMIN );
check_same( [ [ $include_id, 'exclude' ] ], array_map( static fn( $row ) => [ $row['id'], $row['mode'] ], $view['sharing'] ), 'the other mode replaces the first, on the same row' );
$fake->calls = [];
$view = $sharing->add( G, 'contact', '3', 'exclude', SITE_ADMIN );
check_same( [ 1, [] ], [ count( $view['sharing'] ), $fake->calls_of( 'records' ) ], 'the same mode again changes nothing and asks the provider nothing' );
check_same( [ 1, 1 ], [ count( change_rows( G, 'sharing_include' ) ), count( change_rows( G, 'sharing_exclude' ) ) ], 'each change is logged once' );
check_same( [], $fake->in_transaction, 'the provider was never called inside a transaction' );

$view = $sharing->remove( G, $include_id, SITE_ADMIN );
check_same( [], $view['sharing'], 'an exclude is removed' );
check_same( 1, count( change_rows( G, 'sharing_removed' ) ), 'and logged' );
check_same( [ 'contacts_sharing_not_found', 404 ], [ $sharing->remove( G, $include_id, SITE_ADMIN )->get_error_code(), status_of( $sharing->remove( G, $include_id, SITE_ADMIN ) ) ], 'removing it again finds nothing' );
check_error( $sharing->remove( G, 0, SITE_ADMIN ), 'contacts_sharing_not_found', 'nor does an id of 0' );
$sharing->add( G, 'contact', '3', 'include', SITE_ADMIN );

// The search.
$admin_actor = [ 'role' => 'site_admin', 'user_id' => SITE_ADMIN ];
$hits = [
    [ 'type' => 'contact', 'id' => '1', 'kind' => 'person', 'display_name' => 'Ada Example', 'organisation_name' => 'Example Foundation', 'country' => 'GB', 'admin_only' => false, 'emails' => [ 'ada@example.org' ] ],
    [ 'type' => 'contact', 'id' => '3', 'kind' => 'person', 'display_name' => 'Cy Unscoped', 'organisation_name' => '', 'country' => '', 'admin_only' => true, 'emails' => [] ],
];
$fake->faults['search'] = static fn() => $hits;
$fake->calls = [];
$found = $sharing->search( 'fake', ' Ex ', 'person', 5, 0, $admin_actor );
check_same( $hits, $found, 'without a group, the hits as the provider gives them' );
check_same( [ [ 'Ex', 'person', [ 'role' => 'site_admin', 'user_id' => SITE_ADMIN ], 5 ] ], $fake->calls_of( 'search' ), 'searched as the site administrator, trimmed, with the limit' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$found = $sharing->search( 'fake', 'Ex', '', 10, G, $admin_actor );
$include = IARF_Group_Contacts_Official_Store::sharing( G, 'fake' )[0];
check_same( [
    [ 'held' => true, 'sharing' => '', 'sharing_id' => null, 'contact_id' => mirror( G, 'contact:1' ) ],
    [ 'held' => true, 'sharing' => 'include', 'sharing_id' => $include['id'], 'contact_id' => mirror( G, 'contact:3' ) ],
], array_column( $found, 'group' ), 'with a group, each hit says whether the group holds, includes or excludes it, and which record holds it' );
check_error( $sharing->search( 'other', 'Ex', '', 10, 0, $admin_actor ), 'contacts_provider_not_found', 'a provider that is not registered' );
check_same( 404, status_of( $sharing->search( 'other', 'Ex', '', 10, 0, $admin_actor ) ), 'is a 404' );
check_error( $sharing->search( 'fake', 'Ex', '', 10, 999, $admin_actor ), 'contacts_group_not_found', 'a group that does not exist' );
foreach ( [ 'text' => [ 'E', '', 10 ], 'kind' => [ 'Ex', 'robot', 10 ], 'limit' => [ 'Ex', '', 21 ] ] as $param => [ $text, $kind, $limit ] ) {
    $bad = $sharing->search( 'fake', $text, $kind, $limit, 0, $admin_actor );
    check_same( [ 'rest_invalid_param', [ $param ] ], [ $bad->get_error_code(), array_keys( (array) data_of( $bad, 'params' ) ) ], "an invalid {$param} is refused as a REST argument" );
}
$fake->faults['search'] = new WP_Error( 'down', 'Down' );
check_same( [ 'contacts_provider_unavailable', 503 ], [ $sharing->search( 'fake', 'Ex', '', 10, 0, $admin_actor )->get_error_code(), status_of( $sharing->search( 'fake', 'Ex', '', 10, 0, $admin_actor ) ) ], 'a provider that cannot search' );
unset( $fake->faults['search'] );

// The providers.
check_same( [ [ 'key' => 'fake', 'name' => 'Fake records', 'badge' => 'Fake record', 'scopes' => [
    [ 'id' => '8', 'label' => 'Peacebuilding', 'description' => 'Peace work' ],
    [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ],
], 'error' => '' ] ], $service->providers(), 'the providers with their scopes' );
$fake->faults['scopes'] = new WP_Error( 'down', 'Down' );
check_same( [ [], 'provider_unavailable' ], [ $service->providers()[0]['scopes'], $service->providers()[0]['error'] ], 'a provider that cannot list its scopes is listed with its error' );
unset( $fake->faults['scopes'] );

// =========================================================================
// Run now, the settings read, and ending the official status
// =========================================================================

$controller = new IARF_Group_Contacts_Admin_Controller();
$controller->register_routes();
for ( $i = 100; $i < 152; $i++ ) $fake->person( (string) $i, 'Person ' . $i, [], [ '8' ] );
$run = response_data( call_route( $controller, 'can_read_official', 'run_reconcile', 'POST', [ 'group_id' => G ] ) );
check_same( [ 'incomplete', true ], [ $run['result']['status'], $run['result']['remaining'] ], 'run now does a bounded part' );
check( false !== wp_next_scheduled( IARF_Group_Contacts_Reconcile::CRON_HOOK ), 'and leaves the rest to cron' );
check_same( true, $run['view']['official']['reconcile']['due'], 'the view says more is owed' );
$run = response_data( call_route( $controller, 'can_read_official', 'run_reconcile', 'POST', [ 'group_id' => G ] ) );
check_same( [ 'ok', false, false ], [ $run['result']['status'], $run['result']['remaining'], $run['view']['official']['reconcile']['due'] ], 'a second run finishes it' );
check_same( 55, $run['view']['mirrors']['linked'], 'every record in scope and the include is a mirror' );
check_same( [ 'contacts_not_official', 404 ], [ call_route( $controller, 'can_read_official', 'run_reconcile', 'POST', [ 'group_id' => PLAIN ] )->get_error_code(), status_of( call_route( $controller, 'can_read_official', 'run_reconcile', 'POST', [ 'group_id' => PLAIN ] ) ) ], 'run now on a group that is not official' );
check_error( call_route( $controller, 'can_read_official', 'get_official', 'GET', [ 'group_id' => 999 ] ), 'contacts_group_not_found', 'reading a group that does not exist' );
check_same( null, response_data( call_route( $controller, 'can_read_official', 'get_official', 'GET', [ 'group_id' => PLAIN ] ) )['official'], 'a group that is not official reads with official null' );

// What a group admin sees in the group's contacts settings.
$settings_service = new IARF_Group_Contacts_Settings_Service();
$read = $settings_service->get( contacts_policy( G, GROUP_ADMIN ) );
check_same( [ 'provider_name' => 'Fake records', 'badge' => 'Fake record', 'scopes' => [ 'UN Advocacy', 'Peacebuilding' ], 'stewards' => [ [ 'id' => MEMBER, 'name' => 'Mo Member' ] ] ], $read['official'], 'the settings read names the source, scopes and stewards' );
check_same( null, $settings_service->get( contacts_policy( PLAIN, GROUP_ADMIN ) )['official'], 'and is null for a group that is not official' );

// Ending it.
$ada_id = mirror( G, $ada );
$stewards_before = IARF_Group_Contacts_Official_Store::stewards( G );
check_same( [ MEMBER ], $stewards_before, 'the group has a steward before it ends' );
check_error( $service->end( PLAIN, 1, SITE_ADMIN ), 'contacts_not_official', 'a group that is not official cannot end' );
$stale = $service->end( G, 1, SITE_ADMIN );
check_same( [ 'contacts_conflict', 4 ], [ $stale->get_error_code(), data_of( $stale, 'current_revision' ) ], 'ending needs the current revision' );
$db->foreign_locks[ $db->prefix . 'iarf_gc_reconcile_' . G ] = true;
$busy = $service->end( G, 4, SITE_ADMIN );
check_same( [ 'contacts_official_busy', 409 ], [ $busy->get_error_code(), status_of( $busy ) ], 'a reconcile holding the group makes ending wait' );
check( IARF_Group_Contacts_Official_Store::is_official( G ), 'and the group is still official' );
$busy = $service->designate( G, 4, 'fake', [ '7' ], [ MEMBER ], SITE_ADMIN );
check_same( [ 'contacts_official_busy', 409 ], [ $busy->get_error_code(), status_of( $busy ) ], 'a designation waits for the lock too' );
check_error( $sharing->add( G, 'contact', '1', 'exclude', SITE_ADMIN ), 'contacts_official_busy', 'and so does an include or exclude' );
check_error( $sharing->remove( G, $include['id'], SITE_ADMIN ), 'contacts_official_busy', 'and its removal' );
IARF_Group_Contacts_Official_Store::forget( G );
check_same( [ 4, [ '7', '8' ], 1 ], [ IARF_Group_Contacts_Official_Store::get( G )['revision'], IARF_Group_Contacts_Official_Store::get( G )['scopes'], count( IARF_Group_Contacts_Official_Store::sharing( G, 'fake' ) ) ], 'none of them changed anything' );
$db->foreign_locks = [];

// A designation saved by another request between end()'s first check and its lock.
$db->while_locking = static fn() => $db->query( 'UPDATE ' . IARF_Group_Contacts_Schema::table( 'official' ) . ' SET revision = 5 WHERE group_id = ' . G );
$raced = $service->end( G, 4, SITE_ADMIN );
check_same( [ 'contacts_conflict', 409, 5 ], [ $raced instanceof WP_Error ? $raced->get_error_code() : 'ended', status_of( $raced ), data_of( $raced, 'current_revision' ) ], 'end() reads the designation again under the lock and answers the conflict' );
check_same( [ 'linked' => 55, 'departed' => 0, 'remembered' => 0 ], IARF_Group_Contacts_Official_Store::mirror_counts( G ), 'before any mirror departs' );
check_same( [ [], [] ], [ change_rows( G, 'official_ended' ), $db->locks ], 'nothing is logged and the lock is released' );
$db->query( 'UPDATE ' . IARF_Group_Contacts_Schema::table( 'official' ) . ' SET revision = 4 WHERE group_id = ' . G );
IARF_Group_Contacts_Official_Store::forget( G );

$view = $service->end( G, 4, SITE_ADMIN );
check_same( [ null, [], [] ], [ $view['official'], $view['stewards'], $view['sharing'] ], 'the group is no longer official, with no stewards or includes' );
check_same( [ 'linked' => 0, 'departed' => 55, 'remembered' => 0 ], $view['mirrors'], 'every mirror left, its link kept as departed' );
check_same( 55, count( array_filter( link_rows( G ), static fn( $row ) => 'departed' === $row['status'] ) ), 'the link rows stay' );
check( null !== contact_row( $ada_id )['deleted_at'], 'a mirror is in the trash' );
check_same( 55, count( array_filter( change_rows( G, 'official_ended' ), static fn( $row ) => 'contact' === $row['object_type'] && 'system' === $row['via'] ) ), 'each departure is logged as official_ended' );
check_same( [ [ 'object_type' => 'settings', 'object_id' => null, 'changed_fields' => '', 'via' => 'app', 'user_id' => '1' ] ], array_values( array_filter( change_rows( G, 'official_ended' ), static fn( $row ) => 'settings' === $row['object_type'] ) ), 'and the end itself once' );
check_same( [ [], [] ], [ IARF_Group_Contacts_Official_Store::stewards( G ), IARF_Group_Contacts_Official_Store::sharing( G, 'fake' ) ], 'stewards and includes are gone' );
check_same( [], $db->locks, 'the reconcile lock is released' );
check_same( [], $fake->in_transaction, 'the provider was never called inside a transaction' );

// A manager keeps a departed mirror as the group's own.
$records = new IARF_Group_Contacts_Records_Service();
$restored = $records->restore( contacts_policy( G, GROUP_ADMIN ), $ada_id );
check_same( "Restored as the group's own record. Its details from Fake records were removed.", $restored['notice'] ?? null, 'restoring a departed mirror says what was removed' );
check_same( [ '', null ], [ $restored['official']['url'], contact_row( $ada_id )['deleted_at'] ], 'it is out of the trash, with no link to open' );
check_same( 'remembered', $restored['official']['status'], 'its link is remembered' );
check_same( [], $restored['emails'], 'without the addresses the source owned' );

// =========================================================================
// The site's switches
// =========================================================================

$fake = official_world();
$db = $GLOBALS['wpdb'];
$site = new IARF_Group_Contacts_Site_Service();
$service = new IARF_Group_Contacts_Official_Service();
$read = $site->get();
check_same( [ false, [ [ 'key' => 'fake', 'name' => 'Fake records' ] ] ], [ $read['agents_site_routes'], $read['providers'] ], 'the agent switch is off, and the providers are listed' );
check_same( [ null, null, null ], array_column( $read['groups'], 'official' ), 'no group is official yet' );
$service->designate( PLAIN, 0, 'fake', [ '7' ], [], SITE_ADMIN );
$read = $site->get();
check_same( [ PLAIN, [ 'provider' => 'fake', 'status' => '', 'due' => true, 'requests' => 0 ] ], [ $read['groups'][0]['id'], $read['groups'][0]['official'] ], 'an official group is listed first, with its state' );
$changed = $site->update( 0, [ 'agents_site_routes' => true ], SITE_ADMIN );
check_same( [ true, 1, '1' ], [ $changed['agents_site_routes'], $changed['revision'], get_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION ) ], 'the agent switch is turned on' );
check_same( [ 'contacts_invalid', 'agents_site_routes' ], [ $site->update( 1, [ 'agents_site_routes' => 'yes' ], SITE_ADMIN )->get_error_code(), data_of( $site->update( 1, [ 'agents_site_routes' => 'yes' ], SITE_ADMIN ), 'field' ) ], 'only as a boolean' );
$refused = $site->update( 1, [ 'suppression' => false ], SITE_ADMIN );
check_same( [ 'contacts_suppression_official', 409, 'suppression' ], [ $refused->get_error_code(), status_of( $refused ), data_of( $refused, 'field' ) ], 'suppression stays on while a group is official' );
check_same( [ true, 1 ], [ IARF_Group_Contacts_Settings::suppression_enabled(), $site->get()['revision'] ], 'and nothing changed' );
check( is_array( $site->update( 1, [ 'suppression' => true ], SITE_ADMIN ) ), 'switching it on is never refused' );
$service->end( PLAIN, 1, SITE_ADMIN );
$off = $site->update( 2, [ 'suppression' => false ], SITE_ADMIN );
check_same( false, $off['suppression']['enabled'], 'with no official group, it may be switched off' );

// A changed designation owes its run now, whatever back-off the group was in.
$fake = official_world();
$db = $GLOBALS['wpdb'];
$service = new IARF_Group_Contacts_Official_Service();
$service->designate( PLAIN, 0, 'fake', [ '7' ], [], SITE_ADMIN );
$db->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'due_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'attempts' => 4 ], [ 'group_id' => PLAIN ] );
IARF_Group_Contacts_Official_Store::forget( PLAIN );
$service->designate( PLAIN, 1, 'fake', [ '7', '8' ], [], SITE_ADMIN );
$stored = IARF_Group_Contacts_Official_Store::get( PLAIN );
check_same( [ 2, 0 ], [ $stored['revision'], $stored['attempts'] ], 'a changed designation is revision 2, with its failed attempts reset' );
check( abs( strtotime( $stored['due_at'] . ' UTC' ) - time() ) <= 2, 'and the reconcile it owes is due now, not an hour on' );

// =========================================================================
// Changes that owe a reconcile start it once they are committed
// =========================================================================

/** The time the group is owed a reconcile, as stored: read past the store's cache. */
function owed_at( int $group_id ): ?string {
    IARF_Group_Contacts_Official_Store::forget( $group_id );
    return ( IARF_Group_Contacts_Official_Store::get( $group_id ) ?? [] )['due_at'] ?? null;
}

$fake = official_world();
$db = $GLOBALS['wpdb'];
$service = new IARF_Group_Contacts_Official_Service();
$sharing = new IARF_Group_Contacts_Sharing_Service( $service );
$fake->person( '3', 'Cy Unscoped', [ 'emails' => [ 'cy@example.org' ] ] );
$cron = IARF_Group_Contacts_Reconcile::CRON_HOOK;
// The group idle: nothing owed and no run queued.
$idle = static function () use ( $db, $cron ): void {
    $db->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'due_at' => null ], [ 'group_id' => PLAIN ] );
    IARF_Group_Contacts_Official_Store::forget( PLAIN );
    wp_clear_scheduled_hook( $cron );
};

wp_clear_scheduled_hook( $cron );
$service->designate( PLAIN, 0, 'fake', [ '7' ], [], SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'designating a group starts its first reconcile in 30 seconds' );

// An include, a keep-out and a removal each start the run, ahead of one queued for an hour later.
$idle();
wp_schedule_single_event( time() + 3600, $cron );
$sharing->add( PLAIN, 'contact', '3', 'include', SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'an include starts the reconcile in 30 seconds, ahead of a run set for an hour later' );
$idle();
$sharing->add( PLAIN, 'contact', '3', 'exclude', SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'a keep out starts the reconcile in 30 seconds' );
$idle();
$kept_out = IARF_Group_Contacts_Official_Store::sharing( PLAIN, 'fake' );
$sharing->remove( PLAIN, $kept_out[0]['id'], SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'removing a record starts the reconcile in 30 seconds' );
check_same( 1, count( $GLOBALS['fixture_queued'][ $cron ] ?? [] ), 'and one run is queued after the three changes' );

// A changed designation.
$idle();
$service->designate( PLAIN, 1, 'fake', [ '7', '8' ], [], SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'a changed designation starts the reconcile in 30 seconds' );

// A steward's request, approved.
$idle();
IARF_Group_Contacts_Official_Store::save_sharing( PLAIN, 'fake', 'contact', '3', IARF_Group_Contacts_Official_Store::REQUEST, 'Cy Unscoped', true, MEMBER, 'steward' );
$request = IARF_Group_Contacts_Official_Store::sharing_for( PLAIN, 'fake', 'contact', '3' );
$idle();
$sharing->decide( PLAIN, $request['id'], 'approve', SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'an approved request starts the reconcile in 30 seconds' );

// A change a person makes brings a back-off forward: the group is owed now, and its failed attempts are kept.
$db->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'due_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'attempts' => 4 ], [ 'group_id' => PLAIN ] );
IARF_Group_Contacts_Official_Store::forget( PLAIN );
wp_clear_scheduled_hook( $cron );
$sharing->add( PLAIN, 'contact', '3', 'exclude', SITE_ADMIN );
check( contacts_cron_run_in( 30 ), 'a keep out starts the reconcile of a group in back-off in 30 seconds' );
check_same( [ 4, true ], [ IARF_Group_Contacts_Official_Store::get( PLAIN )['attempts'], abs( strtotime( owed_at( PLAIN ) . ' UTC' ) - time() ) <= 2 ], 'the group is owed now, and its failed attempts are kept' );
$sharing->add( PLAIN, 'contact', '3', 'include', SITE_ADMIN );

// A change the log refuses is rolled back with the run it owed: nothing is owed and nothing is queued.
$idle();
$db->fail_sql = 'INSERT INTO ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' (';
$refused = $sharing->add( PLAIN, 'contact', '3', 'exclude', SITE_ADMIN );
check( $refused instanceof WP_Error, 'a change the log refuses fails' );
check_same( [ null, false ], [ owed_at( PLAIN ), isset( $GLOBALS['fixture_schedule'][ $cron ] ) ], 'and owes and schedules nothing, the rollback taking the run with it' );

// Inside a transaction that rolls back, nothing is scheduled; inside one that commits, the run is scheduled once it has.
$idle();
$rolled = IARF_Group_Contacts_Store::transaction( static function () use ( $sharing ) {
    $sharing->add( PLAIN, 'contact', '3', 'exclude', SITE_ADMIN );
    return IARF_Group_Contacts_Store::storage_error();
} );
check( $rolled instanceof WP_Error, 'a transaction that rolls back returns its error' );
check_same( [ null, false ], [ owed_at( PLAIN ), isset( $GLOBALS['fixture_schedule'][ $cron ] ) ], 'and the change inside it schedules nothing' );
$idle();
$committed = IARF_Group_Contacts_Store::transaction( static function () use ( $sharing ) {
    $sharing->add( PLAIN, 'contact', '3', 'exclude', SITE_ADMIN );
    return true;
} );
check_same( true, $committed, 'a transaction that commits returns its result' );
check( contacts_cron_run_in( 30 ), 'and the change inside it starts the reconcile once it has committed' );
check_same( 1, count( $GLOBALS['fixture_queued'][ $cron ] ?? [] ), 'with one run queued' );

// =========================================================================
// Who may use each route
// =========================================================================

$fake = official_world();
$db = $GLOBALS['wpdb'];
$controller = new IARF_Group_Contacts_Admin_Controller();
$controller->register_routes();
$routes = [];
foreach ( $GLOBALS['fixture_routes'] as $route ) {
    foreach ( $route['args'] as $endpoint ) $routes[ $endpoint['methods'] . ' ' . $route['route'] ] = $endpoint['permission_callback'][1];
}
$kinds = [
    'GET /admin/contacts/settings'                                         => 'read',
    'PATCH /admin/contacts/settings'                                       => 'app',
    'GET /admin/contacts/providers'                                        => 'read',
    'POST /admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/search'  => 'read',
    'GET /admin/contacts/groups/(?P<group_id>\d+)/official'                => 'read',
    'PUT /admin/contacts/groups/(?P<group_id>\d+)/official'                => 'change',
    'DELETE /admin/contacts/groups/(?P<group_id>\d+)/official'             => 'change',
    'POST /admin/contacts/groups/(?P<group_id>\d+)/sharing'                => 'change',
    'DELETE /admin/contacts/groups/(?P<group_id>\d+)/sharing/(?P<sharing_id>\d+)' => 'change',
    'POST /admin/contacts/groups/(?P<group_id>\d+)/reconcile'              => 'read',
    'POST /admin/contacts/groups/(?P<group_id>\d+)/sharing/(?P<sharing_id>\d+)/decision' => 'change',
    'POST /admin/contacts/groups/(?P<group_id>\d+)/records/(?P<contact_id>\d+)/link' => 'change',
    'POST /admin/contacts/groups/(?P<group_id>\d+)/records/(?P<contact_id>\d+)/propose' => 'change',
    'GET /admin/contacts/requests'                                         => 'read',
    'GET /admin/contacts/shared'                                           => 'read',
    'POST /admin/contacts/groups/(?P<group_id>\d+)/sharing/(?P<sharing_id>\d+)/keep' => 'change',
    'GET /admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/records/(?P<type>[a-z_]{1,40})/(?P<external_id>[A-Za-z0-9_-]{1,64})' => 'read',
    'PATCH /admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/records/(?P<type>[a-z_]{1,40})/(?P<external_id>[A-Za-z0-9_-]{1,64})' => 'change',
    'GET /admin/contacts/history'                                          => 'read',
    'POST /admin/contacts/history/(?P<history_id>\d+)/undo'                => 'change',
];
$route_keys = array_keys( $routes );
$kind_keys = array_keys( $kinds );
sort( $route_keys );
sort( $kind_keys );
check_same( $kind_keys, $route_keys, 'the controller registers the twenty admin routes' );

$actors = [
    'a visitor'                   => [ 0, IARF_Group_Contacts_Request_Origin::APP ],
    'a member'                    => [ MEMBER, IARF_Group_Contacts_Request_Origin::APP ],
    'a group admin'               => [ GROUP_ADMIN, IARF_Group_Contacts_Request_Origin::APP ],
    'a site administrator'        => [ SITE_ADMIN, IARF_Group_Contacts_Request_Origin::APP ],
    'a site administrator\'s agent' => [ SITE_ADMIN, IARF_Group_Contacts_Request_Origin::AGENT ],
    'a site administrator\'s API client' => [ SITE_ADMIN, IARF_Group_Contacts_Request_Origin::API ],
];
foreach ( [ false, true ] as $switch ) {
    update_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION, $switch ? '1' : '0' );
    foreach ( $routes as $key => $permission ) {
        [ $method ] = explode( ' ', $key, 2 );
        foreach ( $actors as $who => [ $user_id, $origin ] ) {
            wp_set_current_user( $user_id );
            IARF_Group_Contacts_Request_Origin::override( $origin );
            $result = $controller->$permission( new WP_REST_Request( $method, $key ) );
            $outcome = true === $result ? 'allowed' : ( $result instanceof WP_Error ? $result->get_error_code() . ' ' . status_of( $result ) : 'unexpected' );
            $external = IARF_Group_Contacts_Request_Origin::APP !== $origin;
            if ( 0 === $user_id ) $expected = 'contacts_admin_forbidden 401';
            elseif ( SITE_ADMIN !== $user_id ) $expected = 'contacts_admin_forbidden 403';
            elseif ( ! $external || 'read' === $kinds[ $key ] ) $expected = 'allowed';
            elseif ( 'app' === $kinds[ $key ] ) $expected = 'contacts_settings_app_only 403';
            else $expected = $switch ? 'allowed' : 'contacts_site_routes_app_only 403';
            check_same( $expected, $outcome, "{$key}: {$who}, agent switch " . ( $switch ? 'on' : 'off' ) );
        }
    }
}

// An agent's change through the routes, once the site allows it, is logged as the agent's.
wp_set_current_user( SITE_ADMIN );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::AGENT );
$designated = call_route( $controller, 'can_change_official', 'designate', 'PUT', [ 'group_id' => G ], [ 'expected_revision' => 0, 'provider' => 'fake', 'scopes' => [ '7' ], 'stewards' => [ MEMBER ] ] );
check_same( 200, status_of( $designated ), 'an agent makes a group official once the site allows it' );
check_same( 'agent', change_rows( G, 'official_set' )[0]['via'] ?? null, 'and the change is logged as the agent\'s' );
update_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION, '0' );
check_error( call_route( $controller, 'can_change_official', 'add_sharing', 'POST', [ 'group_id' => G ], [ 'type' => 'contact', 'external_id' => '3', 'mode' => 'include' ] ), 'contacts_site_routes_app_only', 'with the switch off again, the agent is refused' );
$searched = call_route( $controller, 'can_read_official', 'search_provider', 'POST', [ 'provider' => 'fake' ], [ 'text' => 'Ex' ] );
check_same( 200, status_of( $searched ), 'but may still search' );
check_same( 10, $fake->calls_of( 'search' )[0][3] ?? null, 'ten hits when no limit is sent' );
IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );

// The handlers check their arguments as the schema does.
foreach ( [ 'a revision that is a string' => [ 'expected_revision' => '0', 'provider' => 'fake', 'scopes' => [], 'stewards' => [] ], 'no revision' => [ 'provider' => 'fake', 'scopes' => [], 'stewards' => [] ] ] as $what => $body ) {
    $bad = call_route( $controller, 'can_change_official', 'designate', 'PUT', [ 'group_id' => PLAIN ], $body );
    check_same( [ 'contacts_invalid', 'expected_revision' ], [ $bad->get_error_code(), data_of( $bad, 'field' ) ], "{$what} is refused" );
}
$bad = call_route( $controller, 'can_change_official', 'designate', 'PUT', [ 'group_id' => PLAIN ], [ 'expected_revision' => 0, 'provider' => 'fake', 'scopes' => '7', 'stewards' => [] ] );
check_same( [ 'contacts_invalid', 'scopes' ], [ $bad->get_error_code(), data_of( $bad, 'field' ) ], 'scopes that are not a list' );
$bad = call_route( $controller, 'can_change_official', 'end_official', 'DELETE', [ 'group_id' => G ], [ 'expected_revision' => 0 ] );
check_same( [ 'contacts_invalid', 'expected_revision' ], [ $bad->get_error_code(), data_of( $bad, 'field' ) ], 'ending needs a revision of at least 1' );
foreach ( [ 'text' => [ 'text' => 5 ], 'limit' => [ 'text' => 'Ex', 'limit' => '5' ], 'group_id' => [ 'text' => 'Ex', 'group_id' => -1 ] ] as $param => $body ) {
    $bad = call_route( $controller, 'can_read_official', 'search_provider', 'POST', [ 'provider' => 'fake' ], $body );
    check_same( [ 'rest_invalid_param', [ $param ] ], [ $bad->get_error_code(), array_keys( (array) data_of( $bad, 'params' ) ) ], "a search {$param} of the wrong type" );
}
$included = call_route( $controller, 'can_change_official', 'add_sharing', 'POST', [ 'group_id' => G ], [ 'type' => 'contact', 'external_id' => '3', 'mode' => 'include' ] );
check_error( $included, 'contacts_provider_record_not_found', 'the sharing route reaches the service' );
$fake->person( '3', 'Cy Unscoped' );
$included = response_data( call_route( $controller, 'can_change_official', 'add_sharing', 'POST', [ 'group_id' => G ], [ 'type' => 'contact', 'external_id' => '3', 'mode' => 'include' ] ) );
$removed = response_data( call_route( $controller, 'can_change_official', 'remove_sharing', 'DELETE', [ 'group_id' => G, 'sharing_id' => $included['sharing'][0]['id'] ] ) );
check_same( [ 1, 0 ], [ count( $included['sharing'] ), count( $removed['sharing'] ) ], 'an include added and removed through the routes' );
$ended = response_data( call_route( $controller, 'can_change_official', 'end_official', 'DELETE', [ 'group_id' => G ], [ 'expected_revision' => 1 ] ) );
check_same( null, $ended['official'], 'and the official status ended through its route' );

finish( 'group_contacts_official_test' );
