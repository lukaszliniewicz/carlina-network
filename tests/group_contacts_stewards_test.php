<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Stewards of official groups (phase 3d): schema 4, the writable provider
 * calls, who is a steward, stewards' includes, excludes and requests and a
 * site administrator's decisions, linking and proposing a group's record,
 * writing a linked record's official fields through to the source, and the
 * routes for each, the stewards' in the app only.
 *
 * The provider is the writable fake, which checks the type of every argument
 * the Network sends; the tests also hold the Network to never calling it
 * inside a transaction.
 *
 *   php tests/group_contacts_stewards_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/fixtures/group_contacts_fake_provider.php';

const G = 5;
const PLAIN = 6;
const SITE_ADMIN = 1;
const GROUP_ADMIN = 2;
const STEWARD = 3;
const MEMBER = 4;
const LEFT = 5;
const BANNED = 6;
const OUTSIDE_ADMIN = 7;
const OVERSIGHT_ADMIN = 8;

define( 'IARF_GROUP_CONTACTS_HMAC_KEY', 'fixture-dedicated-key-0123456789abcdef' );
$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-stewards-log' );
ini_set( 'error_log', $error_log );

/** @var Group_Contacts_Fake_Provider|null The fake the world registered. */
$GLOBALS['stewards_fake'] = null;

/** A site with an official group, its stewards and three records from the fake, reconciled. */
function stewards_world( bool $writable = true ): Group_Contacts_Fake_Provider {
    contacts_world();
    IARF_Group_Contacts_Providers::reset_for_tests();
    IARF_Group_Contacts_Official_Store::forget();
    $fake = $writable ? new Group_Contacts_Fake_Writable_Provider( 'fake' ) : new Group_Contacts_Fake_Provider( 'fake' );
    $GLOBALS['stewards_fake'] = $fake;
    add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) {
        if ( 1 === $version ) $registry::register( $GLOBALS['stewards_fake'] );
    }, 10, 2 );
    do_action( 'plugins_loaded' );
    $fake->scope_list = [
        '7' => [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ],
        '8' => [ 'id' => '8', 'label' => 'Peacebuilding', 'description' => '' ],
    ];
    contacts_group( G, [ 'name' => 'Peace' ] );
    contacts_group( PLAIN, [ 'name' => 'Plain' ] );
    contacts_user( SITE_ADMIN, 'Sam Site', [ 'manage_options' ] );
    contacts_user( GROUP_ADMIN, 'Gale Admin' );
    contacts_user( STEWARD, 'Stella Steward' );
    contacts_user( MEMBER, 'Mo Member' );
    contacts_user( LEFT, 'Lee Left' );
    contacts_user( BANNED, 'Ban Ned' );
    contacts_user( OUTSIDE_ADMIN, 'Otto Outside', [ 'manage_options' ] );
    contacts_user( OVERSIGHT_ADMIN, 'Ovid Oversight', [ 'manage_options', IARF_Group_Contacts_Policy::OVERSIGHT_CAPABILITY ] );
    contacts_member( G, SITE_ADMIN, 'admin' );
    contacts_member( G, GROUP_ADMIN, 'admin' );
    contacts_member( G, STEWARD );
    contacts_member( G, MEMBER );
    contacts_member( G, BANNED, 'banned' );
    contacts_member( PLAIN, STEWARD );
    // Members edit, so that only the steward's role decides what is written through.
    contacts_configure( G, [], [ 'edit' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );
    IARF_Group_Contacts_Official_Store::insert_designation( G, 'fake', [ '7', '8' ], [ '7' => 'UN Advocacy', '8' => 'Peacebuilding' ], SITE_ADMIN );
    IARF_Group_Contacts_Official_Store::replace_stewards( G, [ SITE_ADMIN, STEWARD, LEFT, BANNED ] );

    $fake->person( '1', 'Ada Example', [ 'emails' => [ 'ada@example.org' ], 'country' => 'GB' ], [ '7' ] );
    $fake->person( '2', 'Mem Ber', [ 'emails' => [ 'mem@example.org' ] ], [ '7' ] );
    $fake->records['contact:2']['admin_only'] = true;
    $fake->organisation( '9', 'Example Foundation', [ 'emails' => [ 'info@example.org' ] ], [ '7' ] );
    check_same( 'ok', IARF_Group_Contacts_Reconcile::run_group( G, 200 )['status'], 'the official group is filled' );
    $fake->calls = [];
    wp_set_current_user( STEWARD );
    IARF_Group_Contacts_Request_Origin::override( IARF_Group_Contacts_Request_Origin::APP );
    return $fake;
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

function mirror( string $key ): int {
    return (int) ( IARF_Group_Contacts_Official_Store::links( G, 'fake' )[ $key ]['contact_id'] ?? 0 );
}

function contact_row( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
    return is_array( $row ) ? $row : null;
}

/** @return list<array{0:string,1:string,2:int}> Address, label, primary, in order. */
function emails_of( int $contact_id ): array {
    global $wpdb;
    $rows = $wpdb->get_results( 'SELECT email, label, is_primary FROM ' . IARF_Group_Contacts_Schema::table( 'emails' ) . " WHERE contact_id = {$contact_id} ORDER BY id ASC", ARRAY_A );
    return array_map( static fn( $row ) => [ (string) $row['email'], (string) $row['label'], (int) $row['is_primary'] ], $rows );
}

function add_email( int $contact_id, string $email, string $label = '', int $primary = 0 ): void {
    $GLOBALS['wpdb']->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $contact_id, 'group_id' => G, 'email' => $email, 'label' => $label, 'is_primary' => $primary ] );
}

function link_raw( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . " WHERE contact_id = {$contact_id}", ARRAY_A );
    return is_array( $row ) ? $row : null;
}

function set_admin_only( int $contact_id, ?int $value ): void {
    $GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'external_links' ), [ 'admin_only' => $value ], [ 'contact_id' => $contact_id ] );
}

/** @return list<array<string,mixed>> */
function change_rows( string $action ): array {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        'SELECT object_type, object_id, changed_fields, via, user_id FROM %i WHERE group_id = %d AND action = %s ORDER BY id ASC',
        IARF_Group_Contacts_Schema::table( 'changes' ),
        G,
        $action
    ), ARRAY_A );
}

function sharing_of( string $type, string $id ): ?array {
    return IARF_Group_Contacts_Official_Store::sharing_for( G, 'fake', $type, $id );
}

function clear_due(): void {
    $GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'due_at' => null ], [ 'group_id' => G ] );
    IARF_Group_Contacts_Official_Store::forget( G );
}

function is_due(): bool {
    return null !== IARF_Group_Contacts_Official_Store::get( G )['due_at'];
}

/** @return array{role:string,user_id:int} */
function actor( string $role, int $user_id ): array {
    return [ 'role' => $role, 'user_id' => $user_id ];
}

function as_user( int $user_id, string $origin = IARF_Group_Contacts_Request_Origin::APP ): void {
    wp_set_current_user( $user_id );
    IARF_Group_Contacts_Request_Origin::override( $origin );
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

// =========================================================================
// Schema 4
// =========================================================================

$fake = stewards_world();
$db = $GLOBALS['wpdb'];
$links_table = IARF_Group_Contacts_Schema::table( 'external_links' );
$sharing_table = IARF_Group_Contacts_Schema::table( 'sharing' );
check( (int) IARF_Group_Contacts_Schema::DB_VERSION >= 4, 'the contacts schema is at version 4 or later' );
check( in_array( 'admin_only', $db->columns( $links_table ), true ) && in_array( 'admin_only', $db->columns( $sharing_table ), true ), 'links and sharing rows say whether only a site administrator may share a record' );
$admin_only_raw = static fn() => array_map( static fn( $key ) => link_raw( mirror( $key ) )['admin_only'], [ 'contact:1', 'contact:2', 'entity:9' ] );
check_same( [ '0', '1', '0' ], array_map( 'strval', $admin_only_raw() ), 'the reconcile writes admin_only to each link' );
check_same( [ false, true ], [ IARF_Group_Contacts_Official_Store::link_for_contact( mirror( 'contact:1' ) )['admin_only'], IARF_Group_Contacts_Official_Store::link_for_contact( mirror( 'contact:2' ) )['admin_only'] ], 'and a link reads it as a boolean' );

// An installation at version 3: neither column, then an ALTER that fails once.
$db->pdo->exec( "ALTER TABLE {$links_table} DROP COLUMN admin_only" );
$db->pdo->exec( "ALTER TABLE {$sharing_table} DROP COLUMN admin_only" );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '3' );
check_same( [ "{$links_table}.admin_only", "{$sharing_table}.admin_only" ], IARF_Group_Contacts_Schema::missing(), 'version 3 lacks both columns' );
$db->fail_schema = $links_table;
IARF_Group_Contacts_Schema::maybe_install();
check_same( [ '3', [ "{$links_table}.admin_only" ] ], [ get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), IARF_Group_Contacts_Schema::missing() ], 'an ALTER that failed leaves the version at 3, naming the column still missing' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( [ IARF_Group_Contacts_Schema::DB_VERSION, [] ], [ get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), IARF_Group_Contacts_Schema::missing() ], 'the next request adds it and reaches the current version' );
check_same( null, IARF_Group_Contacts_Official_Store::link_for_contact( mirror( 'contact:1' ) )['admin_only'], 'an existing link does not know admin_only yet' );

// The next reconcile fetches every link that does not know, though no revision moved.
$fake->calls = [];
IARF_Group_Contacts_Official_Store::mark_due( G );
check_same( 'ok', IARF_Group_Contacts_Reconcile::run_group( G, 200 )['status'], 'a reconcile runs' );
check_same( 3, count( $fake->calls_of( 'records' )[0][0] ?? [] ), 'and fetches the three links whose admin_only is unknown' );
check_same( [ '0', '1', '0' ], array_map( 'strval', $admin_only_raw() ), 'and fills them' );
$fake->calls = [];
IARF_Group_Contacts_Official_Store::mark_due( G );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [], $fake->calls_of( 'records' ), 'once known, an unchanged record is not fetched again' );

// =========================================================================
// Provider_Calls: the writes
// =========================================================================

$writer = new Group_Contacts_Fake_Writable_Provider( 'writer' );
$writer->scope_list = [ '7' => [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ] ];
$writer->person( '50', 'Pat Example', [ 'emails' => [ 'pat@example.org' ] ] );
$reader = new Group_Contacts_Fake_Provider( 'reader' );
$steward = actor( 'steward', STEWARD );
$admin = actor( 'site_admin', SITE_ADMIN );
$ref = [ 'type' => 'contact', 'id' => '50' ];
check_same( [ true, false ], [ IARF_Group_Contacts_Provider_Calls::writable( $writer ), IARF_Group_Contacts_Provider_Calls::writable( $reader ) ], 'a provider that implements the writes is writable, a read-only one is not' );

$updated = IARF_Group_Contacts_Provider_Calls::update( $writer, $ref, [ 'display_name' => '  Pat New ', 'emails' => [ 'PAT@example.org' ] ], 1, $steward );
check_same( [ 'Pat New', [ 'pat@example.org' ], 2 ], [ $updated['fields']['display_name'] ?? null, $updated['fields']['emails'] ?? null, $updated['revision'] ?? null ], 'update() answers the record as records() would, with its new revision' );
check_same( [ [ $ref, [ 'display_name' => 'Pat New', 'emails' => [ 'pat@example.org' ] ], 1, $steward ] ], $writer->calls_of( 'update' ), 'trimmed, lower-cased, with the revision and the actor' );
foreach ( [
    'a key outside section 2' => [ $ref, [ 'organisation' => null ], 2, $steward ],
    'no field'                => [ $ref, [], 2, $steward ],
    'the system as actor'     => [ $ref, [ 'country' => 'GB' ], 2, actor( 'system', 0 ) ],
    'an id that is an int'    => [ [ 'type' => 'contact', 'id' => 50 ], [ 'country' => 'GB' ], 2, $steward ],
    'phones as strings'       => [ $ref, [ 'phones' => [ '+44 1' ] ], 2, $steward ],
] as $what => [ $call_ref, $fields, $revision, $call_actor ] ) {
    check_error( IARF_Group_Contacts_Provider_Calls::update( $writer, $call_ref, $fields, $revision, $call_actor ), 'provider_invalid_request', "{$what} is never sent" );
}
check_error( IARF_Group_Contacts_Provider_Calls::update( $reader, $ref, [ 'country' => 'GB' ], 1, $steward ), 'provider_invalid_request', 'nor a write to a read-only provider' );
check_same( 1, count( $writer->calls_of( 'update' ) ), 'none of them reached the provider' );

$refusals = [
    'provider_conflict'       => [ [ 'status' => 409, 'current_revision' => 4 ], [ 'status' => 409, 'current_revision' => 4 ] ],
    'provider_forbidden'      => [ [ 'status' => 403 ], [ 'status' => 403 ] ],
    'provider_not_found'      => [ [ 'status' => 404 ], [ 'status' => 404 ] ],
    'provider_invalid_fields' => [ [ 'status' => 400, 'fields' => [ 'emails', 'organisation', 'emails' ] ], [ 'status' => 400, 'fields' => [ 'emails' ] ] ],
];
foreach ( $refusals as $code => [ $sent, $expected ] ) {
    $writer->refuse['update'] = [ 'code' => $code, 'data' => $sent, 'message' => 'That address cannot be kept.' ];
    $refused = IARF_Group_Contacts_Provider_Calls::update( $writer, $ref, [ 'country' => 'GB' ], 2, $steward );
    check_same( [ $code, $expected, 'That address cannot be kept.' ], [ $refused->get_error_code(), $refused->get_error_data(), $refused->get_error_message() ], "update() passes {$code} through with its data checked" );
}
foreach ( [
    'a conflict without an int revision'     => [ 'provider_conflict', [ 'current_revision' => '4' ] ],
    'invalid fields naming no writable field' => [ 'provider_invalid_fields', [ 'fields' => [ 'organisation' ] ] ],
    'a duplicate, which update never answers' => [ 'provider_duplicate', [ 'matches' => [] ] ],
    'an unknown scope'                        => [ 'provider_unknown_scope', [] ],
    'a code outside the contract'             => [ 'rm_database_gone', [] ],
] as $what => [ $code, $data ] ) {
    $writer->refuse['update'] = [ 'code' => $code, 'data' => $data, 'message' => 'No.' ];
    check_error( IARF_Group_Contacts_Provider_Calls::update( $writer, $ref, [ 'country' => 'GB' ], 2, $steward ), 'provider_unavailable', "{$what} is provider_unavailable" );
}
unset( $writer->refuse['update'] );
$revision_of_50 = static fn() => (int) $writer->records['contact:50']['revision'];
$writer->faults['update'] = new RuntimeException( 'Broken' );
check_error( IARF_Group_Contacts_Provider_Calls::update( $writer, $ref, [ 'country' => 'GB' ], $revision_of_50(), $steward ), 'provider_unavailable', 'a thrown error is provider_unavailable' );
$writer->faults['update'] = static fn( $answer ) => [ 'type' => 'contact', 'id' => '50' ];
check_error( IARF_Group_Contacts_Provider_Calls::update( $writer, $ref, [ 'country' => 'GB' ], $revision_of_50(), $steward ), 'provider_unavailable', 'so is an answer of the wrong shape' );
$writer->faults['update'] = static fn( $answer ) => [ 'id' => '51' ] + $answer;
check_error( IARF_Group_Contacts_Provider_Calls::update( $writer, $ref, [ 'country' => 'GB' ], $revision_of_50(), $steward ), 'provider_unavailable', 'and another record than the one written' );
unset( $writer->faults['update'] );

$created = IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'Nia New', 'emails' => [ 'nia@example.org' ], 'languages' => [ 'en' ] ], '7', $steward, false );
check_same( [ 'contact', '900', 'person', 'Nia New', false ], [ $created['type'] ?? null, $created['id'] ?? null, $created['kind'] ?? null, $created['fields']['display_name'] ?? null, $created['admin_only'] ?? null ], 'create() answers the new record as records() would' );
check_same( [ 'person', [ 'display_name' => 'Nia New', 'emails' => [ 'nia@example.org' ], 'languages' => [ 'en' ] ], '7', $steward, false ], $writer->calls_of( 'create' )[0] ?? null, 'with the kind, the fields, the scope, the actor and confirm_new as a boolean' );
foreach ( [
    'no display_name'     => [ 'person', [ 'emails' => [] ], '7', $steward ],
    'a kind of its own'   => [ 'robot', [ 'display_name' => 'R' ], '7', $steward ],
    'a scope id of spaces' => [ 'person', [ 'display_name' => 'R' ], 'bad id', $steward ],
    'the system as actor' => [ 'person', [ 'display_name' => 'R' ], '7', actor( 'system', 0 ) ],
    'a steward of user 0' => [ 'person', [ 'display_name' => 'R' ], '7', actor( 'steward', 0 ) ],
] as $what => [ $kind, $fields, $scope_id, $call_actor ] ) {
    check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, $kind, $fields, $scope_id, $call_actor, false ), 'provider_invalid_request', "a create with {$what} is never sent" );
}
check_error( IARF_Group_Contacts_Provider_Calls::create( $reader, 'person', [ 'display_name' => 'R' ], '7', $steward, false ), 'provider_invalid_request', 'nor one to a read-only provider' );
check_same( 1, count( $writer->calls_of( 'create' ) ), 'none of them reached the provider' );

$hit = [ 'type' => 'contact', 'id' => '50', 'kind' => 'person', 'display_name' => 'Pat New', 'organisation_name' => '', 'country' => '', 'admin_only' => false, 'emails' => [ 'pat@example.org' ] ];
$writer->duplicates = [ $hit ];
$duplicate = IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'Pat New' ], '7', $admin, false );
check_same( [ 'provider_duplicate', [ 'status' => 409, 'matches' => [ $hit ] ] ], [ $duplicate->get_error_code(), $duplicate->get_error_data() ], 'a duplicate passes through with its matches, as search() gives them' );
$duplicate = IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'Pat New' ], '7', $steward, false );
check_same( [], $duplicate->get_error_data()['matches'][0]['emails'] ?? null, 'a steward never receives a match\'s addresses' );
$writer->duplicates = array_fill( 0, 6, $hit );
check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'Pat New' ], '7', $admin, false ), 'provider_unavailable', 'more than five matches break the contract' );
$writer->duplicates = [ [ 'admin_only' => 'no' ] + $hit ];
check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'Pat New' ], '7', $admin, false ), 'provider_unavailable', 'so does a match of the wrong shape' );
$writer->duplicates = [ [ 'kind' => 'organisation' ] + $hit ];
check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'Pat New' ], '7', $admin, false ), 'provider_unavailable', 'and a match of the other kind' );
$writer->duplicates = [];
check_same( [ 'provider_unknown_scope', [ 'status' => 400 ] ], [ IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'R' ], '99', $admin, false )->get_error_code(), IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'R' ], '99', $admin, false )->get_error_data() ], 'an unknown scope passes through' );
foreach ( [ 'provider_forbidden' => [ 'status' => 403 ], 'provider_invalid_fields' => [ 'status' => 400, 'fields' => [ 'country' ] ] ] as $code => $data ) {
    $writer->refuse['create'] = [ 'code' => $code, 'data' => $data, 'message' => '' ];
    $refused = IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'R' ], '7', $admin, false );
    check_same( [ $code, $data ], [ $refused->get_error_code(), $refused->get_error_data() ], "create() passes {$code} through" );
    check_same( 'The official records could not keep this change.', $refused->get_error_message(), 'with the Network\'s words when the provider gave none' );
}
$writer->refuse['create'] = [ 'code' => 'provider_conflict', 'data' => [ 'current_revision' => 1 ], 'message' => '' ];
check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'R' ], '7', $admin, false ), 'provider_unavailable', 'a conflict, which create never answers, is provider_unavailable' );
unset( $writer->refuse['create'] );
$writer->faults['create'] = static fn( $answer ) => [ 'kind' => 'organisation', 'type' => 'entity' ] + $answer;
check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'R' ], '7', $admin, false ), 'provider_unavailable', 'a new record of another kind than asked' );
$writer->faults['create'] = new RuntimeException( 'Broken' );
check_error( IARF_Group_Contacts_Provider_Calls::create( $writer, 'person', [ 'display_name' => 'R' ], '7', $admin, false ), 'provider_unavailable', 'a create that throws' );
unset( $writer->faults['create'] );
clean( $writer, 'the calls' );

// A steward's search never carries addresses, whatever the provider sends.
$writer->hits = [ $hit, [ 'admin_only' => true, 'id' => '52', 'emails' => [ 'm@example.org' ] ] + $hit ];
$found = IARF_Group_Contacts_Provider_Calls::search( $writer, 'Pat', '', $steward, 10 );
check_same( [ [], [], [ false, true ] ], [ $found[0]['emails'], $found[1]['emails'], array_column( $found, 'admin_only' ) ], 'a steward\'s hits have no addresses, admin_only ones flagged' );
check_same( [ 'pat@example.org' ], IARF_Group_Contacts_Provider_Calls::search( $writer, 'Pat', '', $admin, 10 )[0]['emails'], 'a site administrator\'s keep them' );

// =========================================================================
// Who is a steward
// =========================================================================

$fake = stewards_world();
$ada_id = mirror( 'contact:1' );
$mem_id = mirror( 'contact:2' );
$org_id = mirror( 'entity:9' );
$ada_writable = [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month', 'languages' ];
$people = [
    'a steward'                                     => [ STEWARD, 'app', 'steward', true ],
    'a site administrator who is a steward too'     => [ SITE_ADMIN, 'app', 'site_admin', true ],
    'a site administrator who is not a member'      => [ OUTSIDE_ADMIN, 'app', 'site_admin', false ],
    'a site administrator with contacts oversight'  => [ OVERSIGHT_ADMIN, 'app', 'site_admin', true ],
    'a member who is not a steward'                 => [ MEMBER, 'app', null, false ],
    'a group admin who is not a steward'            => [ GROUP_ADMIN, 'app', null, false ],
    'a steward who left the group'                  => [ LEFT, 'app', null, false ],
    'a banned steward'                              => [ BANNED, 'app', null, false ],
    'a steward\'s agent'                            => [ STEWARD, 'agent', 'steward', false ],
    'a steward\'s API client'                       => [ STEWARD, 'api', 'steward', false ],
];
foreach ( $people as $who => [ $user_id, $via, $role, $can ] ) {
    $policy = contacts_policy( G, $user_id, $via );
    check_same( [ $role, $can, $can ], [ $policy->steward_role(), $policy->can_steward(), $policy->rights()['steward'] ?? null ], "{$who}: role, can_steward and the right" );
}
check_same( [ null, false ], [ contacts_policy( PLAIN, STEWARD )->steward_role(), contacts_policy( PLAIN, STEWARD )->can_steward() ], 'nobody is a steward of a group that is not official' );
check_same( [ STEWARD ], array_values( array_filter( [ SITE_ADMIN, STEWARD, LEFT, BANNED, MEMBER ], static fn( $id ) => IARF_Group_Contacts_Official_Service::is_steward( G, $id ) && SITE_ADMIN !== $id ) ), 'is_steward() keeps only named stewards who are still direct members' );
check_same( [ LEFT, BANNED ], IARF_Group_Contacts_Official_Service::refused_stewards( G, [ STEWARD, LEFT, BANNED ] ), 'with the same test that refuses them as stewards' );

// What each may write through and remove, for admin_only false, true and unknown.
foreach ( [ 'false' => 0, 'true' => 1, 'unknown' => null ] as $label => $value ) {
    set_admin_only( $ada_id, $value );
    $link = IARF_Group_Contacts_Official_Store::link_for_contact( $ada_id );
    $expected_steward = 0 === $value ? $ada_writable : [];
    check_same( $expected_steward, contacts_policy( G, STEWARD )->official_writable_fields( $link ), "a steward writes through when admin_only is {$label}: only when false" );
    check_same( $ada_writable, contacts_policy( G, SITE_ADMIN )->official_writable_fields( $link ), "a site administrator writes through whatever admin_only is ({$label})" );
    check_same( [], contacts_policy( G, MEMBER )->official_writable_fields( $link ), "a member never writes through ({$label})" );
    check_same( [], contacts_policy( G, SITE_ADMIN, 'agent' )->official_writable_fields( $link ), "nor any agent ({$label})" );
    $as_steward = ( new IARF_Group_Contacts_Records_Service() )->get( contacts_policy( G, STEWARD ), $ada_id )['official'];
    $as_admin = ( new IARF_Group_Contacts_Records_Service() )->get( contacts_policy( G, SITE_ADMIN ), $ada_id )['official'];
    $as_member = ( new IARF_Group_Contacts_Records_Service() )->get( contacts_policy( G, MEMBER ), $ada_id )['official'];
    check_same( [ null === $value ? null : (bool) $value, $expected_steward, 0 === $value ], [ $as_steward['admin_only'], $as_steward['writable'], $as_steward['can_remove'] ], "the record's official block for a steward ({$label})" );
    check_same( [ $ada_writable, true ], [ $as_admin['writable'], $as_admin['can_remove'] ], "and for a site administrator ({$label})" );
    check_same( [ [], false ], [ $as_member['writable'], $as_member['can_remove'] ], "and for a member ({$label})" );
}
set_admin_only( $ada_id, 0 );

// With the default edit audience (moderators), a steward who is a plain member still edits and
// writes through; a plain member does not edit, and a steward who left does nothing.
contacts_configure( G, [], [ 'edit' => [ 'roles' => [ 'moderators' ], 'users' => [] ] ] );
$link = IARF_Group_Contacts_Official_Store::link_for_contact( $ada_id );
check_same( [ true, $ada_writable ], [ contacts_policy( G, STEWARD )->can_edit(), contacts_policy( G, STEWARD )->official_writable_fields( $link ) ], 'a steward who is a plain member edits and writes through whatever the edit audience' );
check_same( [ false, [] ], [ contacts_policy( G, MEMBER )->can_edit(), contacts_policy( G, MEMBER )->official_writable_fields( $link ) ], 'a plain member who is not a steward does not' );
check_same( false, contacts_policy( G, LEFT )->can_edit(), 'nor does a steward who left the group' );
check_same( false, contacts_policy( PLAIN, STEWARD )->can_edit(), 'nor a steward in a group that is not official' );
contacts_member( G, OUTSIDE_ADMIN );
check_same( [ 'site_admin', true ], [ contacts_policy( G, OUTSIDE_ADMIN )->steward_role(), contacts_policy( G, OUTSIDE_ADMIN )->can_edit() ], 'a site administrator who is a plain member edits as a steward would' );
check_same( [ false, false ], [ contacts_policy( G, STEWARD, 'agent' )->can_edit(), contacts_policy( G, STEWARD, 'api' )->can_edit() ], 'a steward\'s agents and API clients follow the edit audience' );
$own = contacts_record( G, '3d Own Record' );
$refused = ( new IARF_Group_Contacts_Official_Records_Service() )->link( G, $own, [ 'type' => 'contact', 'id' => '1' ], actor( 'steward', STEWARD ), contacts_policy( G, MEMBER ) );
check_error( $refused, 'contacts_forbidden', 'link checks the edit right again under the lock' );
$refused = ( new IARF_Group_Contacts_Official_Records_Service() )->propose( G, $own, '7', false, actor( 'steward', STEWARD ), contacts_policy( G, MEMBER ) );
check_error( $refused, 'contacts_forbidden', 'and so does propose' );
contacts_configure( G, [], [ 'edit' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );

check_same( [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month' ], contacts_policy( G, SITE_ADMIN )->official_writable_fields( IARF_Group_Contacts_Official_Store::link_for_contact( $org_id ) ), 'an organisation\'s parent is never written through, by anyone' );

// =========================================================================
// Requests and decisions
// =========================================================================

$sharing = new IARF_Group_Contacts_Sharing_Service();
$fake->person( '20', 'Ines Individual', [ 'emails' => [ 'ines@example.org' ] ] );
$fake->records['contact:20']['admin_only'] = true;
$fake->person( '21', 'Dee Declined' );
$fake->records['contact:21']['admin_only'] = true;
$fake->person( '22', 'Kay Kept' );
$fake->records['contact:22']['admin_only'] = true;
$fake->person( '30', 'Pia Public' );
$by_ref = static fn( string $id ) => [ 'type' => 'contact', 'external_id' => $id ];

foreach ( [ 'include', 'exclude' ] as $mode ) {
    $refused = $sharing->steward_add( G, $by_ref( '20' ), $mode, $steward );
    check_same( [ 'contacts_official_admin_only', 403, 'Only a site administrator can change how this record is shared with the group.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], "a steward may not {$mode} an admin_only record" );
}
check_same( [ true, [], [] ], [ (bool) $fake->calls_of( 'records' ), $fake->calls_of( 'update' ), $fake->calls_of( 'create' ) ], 'the record is read from the provider, nothing written' );
check_same( $steward, $fake->calls_of( 'records' )[0][1] ?? null, 'as the steward' );
clear_due();
check_same( true, $sharing->steward_add( G, $by_ref( '20' ), 'request', $steward ), 'a steward asks a site administrator to include it' );
$request = sharing_of( 'contact', '20' );
check_same( [ 'request', 'Ines Individual', true, STEWARD, null, null ], [ $request['mode'], $request['display_name'], $request['admin_only'], $request['created_by'], $request['approved_by'], $request['approved_at'] ], 'a request row, named, admin_only, by the steward, undecided' );
check_same( [ true, [ [ 'object_type' => 'settings', 'object_id' => null, 'changed_fields' => '', 'via' => 'app', 'user_id' => (string) STEWARD ] ] ], [ is_due(), change_rows( 'sharing_request' ) ], 'logged as the steward\'s, and the group is due' );
check_same( true, $sharing->steward_add( G, $by_ref( '20' ), 'request', $steward ), 'asking again' );
check_same( 1, count( change_rows( 'sharing_request' ) ), 'changes nothing' );
$refused = $sharing->steward_add( G, $by_ref( '30' ), 'request', $steward );
check_same( [ 'contacts_request_not_needed', 400, 'You can include this record yourself.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a record that is not admin_only needs no request' );
check_error( $sharing->steward_add( G, $by_ref( '20' ), 'request', $admin ), 'contacts_request_not_needed', 'and a site administrator includes instead of asking' );
check_error( $sharing->steward_add( G, $by_ref( '20' ), 'keep', $steward ), 'contacts_invalid', 'a mode of its own is refused' );

$fake->calls = [];
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 0, mirror( 'contact:20' ), 'the reconcile does not bring a requested record' );
check_same( [], array_values( array_filter( $fake->calls_of( 'index' )[0][1] ?? [], static fn( $ref ) => '20' === $ref['id'] ) ), 'nor asks the provider for it' );
check_same( [], IARF_Group_Contacts_Official_Store::holders( 'fake', 'contact', '20' ), 'and holders() does not count a request' );
check_same( 1, IARF_Group_Contacts_Official_Store::all()[ G ]['requests'], 'the site\'s list of official groups counts the open request' );
$open = ( new IARF_Group_Contacts_Official_Service() )->requests( 100 );
check_same( [ [ 'id' => $request['id'], 'group' => [ 'id' => G, 'name' => 'Peace' ], 'type' => 'contact', 'external_id' => '20', 'display_name' => 'Ines Individual', 'requested_by' => [ 'id' => STEWARD, 'name' => 'Stella Steward' ] ] ], array_map( static fn( $row ) => array_diff_key( $row, [ 'requested_at' => 1 ] ), $open ), 'the requests list names the group, the record and who asked' );
check( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T/', (string) ( $open[0]['requested_at'] ?? '' ) ), 'and when' );

// A site administrator approves: an include, made by the steward, decided by the administrator.
clear_due();
$view = $sharing->decide( G, $request['id'], 'approve', SITE_ADMIN );
$approved = sharing_of( 'contact', '20' );
check_same( [ 'include', STEWARD, $request['created_at'], SITE_ADMIN, true ], [ $approved['mode'], $approved['created_by'], $approved['created_at'], $approved['approved_by'], null !== $approved['approved_at'] ], 'approving makes it an include, keeping who asked and recording who decided' );
check_same( [ [ 'id' => STEWARD, 'name' => 'Stella Steward' ], [ 'id' => SITE_ADMIN, 'name' => 'Sam Site' ] ], [ $view['sharing'][0]['created_by'] ?? null, $view['sharing'][0]['decided_by'] ?? null ], 'the admin view shows both' );
check_same( [ true, 1 ], [ is_due(), count( change_rows( 'request_approved' ) ) ], 'an approval marks the group due and is logged' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check( mirror( 'contact:20' ) > 0, 'the next reconcile brings the record' );
$refused = $sharing->decide( G, $request['id'], 'decline', SITE_ADMIN );
check_same( [ 'contacts_request_not_pending', 409, 'This request has already been answered or withdrawn.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a row that is no longer a request cannot be decided' );
check_error( $sharing->decide( G, $request['id'], 'maybe', SITE_ADMIN ), 'contacts_invalid', 'a decision other than approve or decline' );

// Declined: no record, and the steward may clear it and ask again.
$sharing->steward_add( G, $by_ref( '21' ), 'request', $steward );
$declined = sharing_of( 'contact', '21' );
clear_due();
$sharing->decide( G, $declined['id'], 'decline', SITE_ADMIN );
check_same( [ 'declined', STEWARD, SITE_ADMIN, false ], [ sharing_of( 'contact', '21' )['mode'], sharing_of( 'contact', '21' )['created_by'], sharing_of( 'contact', '21' )['approved_by'], is_due() ], 'declining keeps a declined row, decided by the administrator, owing nothing' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 0, 1 ], [ mirror( 'contact:21' ), count( change_rows( 'request_declined' ) ) ], 'a declined record is not brought; the decline is logged' );
check_same( true, $sharing->steward_remove( G, $declined['id'], $steward ), 'the steward clears the declined row' );
check_same( [ null, 1 ], [ sharing_of( 'contact', '21' ), count( change_rows( 'sharing_removed' ) ) ], 'it is gone, logged as removed' );
$sharing->steward_add( G, $by_ref( '21' ), 'request', $steward );
$again = sharing_of( 'contact', '21' );
check_same( 'request', $again['mode'], 'and asks again' );
check_same( true, $sharing->steward_remove( G, $again['id'], $steward ), 'a steward withdraws a request' );
check_same( [ null, 1 ], [ sharing_of( 'contact', '21' ), count( change_rows( 'request_withdrawn' ) ) ], 'logged as withdrawn' );

// An exclude a site administrator made stands against a request.
$sharing->add( G, 'contact', '22', 'exclude', SITE_ADMIN );
$refused = $sharing->steward_add( G, $by_ref( '22' ), 'request', $steward );
check_same( [ 'contacts_sharing_excluded', 409, 'A site administrator keeps this record out of the group.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a request while an exclude stands is refused' );
// The same request, when the rows cannot be read, is a storage failure, and it does not take the exclude over.
$GLOBALS['wpdb']->fail_sql = '"' . IARF_Group_Contacts_Schema::table( 'sharing' ) . '" WHERE group_id = ' . G . ' AND provider';
$unread = $sharing->steward_add( G, $by_ref( '22' ), 'request', $steward );
check_same( [ 'contacts_storage_unavailable', 'exclude' ], [ $unread instanceof WP_Error ? $unread->get_error_code() : 'saved', sharing_of( 'contact', '22' )['mode'] ?? null ], 'a request over an exclude, when the rows cannot be read, is a storage failure and keeps the exclude' );
$kept = sharing_of( 'contact', '22' );
check_error( $sharing->steward_remove( G, $kept['id'], $steward ), 'contacts_official_admin_only', 'nor may the steward remove that exclude' );
check_same( true, $sharing->steward_remove( G, $kept['id'], $admin ), 'a site administrator removes any row' );

// A site administrator's include over a request is its approval.
$sharing->steward_add( G, $by_ref( '22' ), 'request', $steward );
$asked = sharing_of( 'contact', '22' );
$sharing->add( G, 'contact', '22', 'include', SITE_ADMIN );
$included = sharing_of( 'contact', '22' );
check_same( [ $asked['id'], 'include', STEWARD, SITE_ADMIN ], [ $included['id'], $included['mode'], $included['created_by'], $included['approved_by'] ], 'an include over a request approves it, on the same row' );
check_same( 2, count( change_rows( 'request_approved' ) ), 'logged as an approval' );
check_same( 0, IARF_Group_Contacts_Official_Store::all()[ G ]['requests'], 'no request is open now' );
check_same( [], ( new IARF_Group_Contacts_Official_Service() )->requests( 100 ), 'and the list is empty' );

// =========================================================================
// A steward's includes, excludes and removals
// =========================================================================

check_same( true, $sharing->steward_add( G, $by_ref( '30' ), 'include', $steward ), 'a steward includes a record that is not admin_only' );
$pia = sharing_of( 'contact', '30' );
check_same( [ 'include', false, STEWARD ], [ $pia['mode'], $pia['admin_only'], $pia['created_by'] ], 'an include of the steward\'s, with admin_only stored' );
check_same( 1, count( change_rows( 'sharing_include' ) ), 'logged' );
$fake->calls = [];
check_same( true, $sharing->steward_add( G, $by_ref( '30' ), 'include', $steward ), 'the same again' );
check_same( [ [], 1 ], [ $fake->calls, count( change_rows( 'sharing_include' ) ) ], 'changes nothing and asks the provider nothing' );
check_same( true, $sharing->steward_add( G, [ 'contact_id' => $ada_id ], 'exclude', $steward ), 'a steward keeps out a record the group holds, named by its mirror' );
check_same( [ 'exclude', STEWARD ], [ sharing_of( 'contact', '1' )['mode'], sharing_of( 'contact', '1' )['created_by'] ], 'an exclude of that record' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 'departed', IARF_Group_Contacts_Official_Store::link_for_contact( $ada_id )['status'], 'and the reconcile moves it out' );
check_error( $sharing->steward_add( G, [ 'contact_id' => $mem_id ], 'exclude', $steward ), 'contacts_official_admin_only', 'a steward may not keep out an admin_only record' );
$own_id = contacts_record( G, 'Gus Own' );
foreach ( [ 'the group\'s own record' => $own_id, 'a record that does not exist' => 9999, 'a departed mirror' => $ada_id, 'an id that is text' => 'one' ] as $what => $contact_id ) {
    check_error( $sharing->steward_add( G, [ 'contact_id' => $contact_id ], 'exclude', $steward ), 'contacts_not_found', "excluding {$what} by contact_id finds nothing" );
}
check_error( $sharing->steward_add( G, [ 'contact_id' => $mem_id ], 'include', $steward ), 'contacts_invalid_ref', 'only an exclude is named by contact_id' );
check_error( $sharing->steward_add( G, [ 'type' => 'contact', 'external_id' => 7 ], 'include', $steward ), 'contacts_invalid_ref', 'an id that is not a string' );
check_error( $sharing->steward_add( G, $by_ref( '404' ), 'include', $steward ), 'contacts_provider_record_not_found', 'a record the provider does not have' );
check_same( true, $sharing->steward_remove( G, sharing_of( 'contact', '1' )['id'], $steward ), 'a steward removes an exclude of a record that is not admin_only' );
check_same( true, $sharing->steward_remove( G, $pia['id'], $steward ), 'and an include' );
// The row's flag may be stale: the source is asked again whatever it says.
$GLOBALS['wpdb']->update( $sharing_table, [ 'admin_only' => 0 ], [ 'id' => sharing_of( 'contact', '22' )['id'] ] );
check_error( $sharing->steward_remove( G, sharing_of( 'contact', '22' )['id'], $steward ), 'contacts_official_admin_only', 'an exclude of a record that became admin_only is refused, whatever the row says' );
$sharing->steward_add( G, $by_ref( '30' ), 'exclude', $steward );
$GLOBALS['wpdb']->update( $sharing_table, [ 'admin_only' => null ], [ 'id' => sharing_of( 'contact', '30' )['id'] ] );
check_same( true, $sharing->steward_remove( G, sharing_of( 'contact', '30' )['id'], $steward ), 'a row whose flag is unknown is removed when the source says the record is not admin_only' );
$sharing->add( G, 'contact', '30', 'exclude', SITE_ADMIN );
$fake->faults['records'] = static fn() => new WP_Error( 'provider_unavailable', 'Down.' );
check_error( $sharing->steward_remove( G, sharing_of( 'contact', '30' )['id'], $steward ), 'contacts_provider_unavailable', 'and nothing is removed while the source cannot answer' );
unset( $fake->faults['records'] );
check_error( $sharing->steward_remove( G, 99999, $steward ), 'contacts_sharing_not_found', 'a row that does not exist' );
check_error( $sharing->steward_add( PLAIN, $by_ref( '30' ), 'include', $steward ), 'contacts_not_official', 'a group that is not official' );
clean( $fake, 'sharing' );

// The steward's search: as the steward, with each hit's group block naming
// its mirror, and no administrators-only people among them.
$fake->hits = [
    [ 'type' => 'contact', 'id' => '2', 'kind' => 'person', 'display_name' => 'Mem Ber', 'organisation_name' => '', 'country' => '', 'admin_only' => true, 'emails' => [ 'mem@example.org' ] ],
    [ 'type' => 'entity', 'id' => '9', 'kind' => 'organisation', 'display_name' => 'Example Foundation', 'organisation_name' => '', 'country' => '', 'admin_only' => true, 'emails' => [ 'info@example.org' ] ],
    [ 'type' => 'contact', 'id' => '30', 'kind' => 'person', 'display_name' => 'Pia Public', 'organisation_name' => '', 'country' => '', 'admin_only' => false, 'emails' => [] ],
];
$hit_ids = static fn( $hits ) => array_map( static fn( $hit ) => $hit['type'] . ':' . $hit['id'], $hits );
$fake->calls = [];
$found = $sharing->search( 'fake', 'Mem', '', 10, G, $steward );
check_same( [ 'entity:9', 'contact:30' ], $hit_ids( $found ), 'a steward\'s search drops an administrators-only person, and keeps an administrators-only organisation and an ordinary person' );
check_same( [ [], [ 'held' => true, 'sharing' => '', 'sharing_id' => null, 'contact_id' => $org_id ] ], [ $found[0]['emails'], $found[0]['group'] ], 'a steward\'s hit has no addresses, and names the mirror that holds it' );
check_same( [ [ 'Mem', '', $steward, 10 ] ], $fake->calls_of( 'search' ), 'searched as the steward' );
check_same( [ 'entity:9' ], $hit_ids( $sharing->search( 'fake', 'Mem', '', 2, G, $steward ) ), 'the limit applies to what the provider returned, so a steward asked for two gets one' );
$found = $sharing->search( 'fake', 'Mem', '', 10, G, $admin );
check_same( [ [ 'contact:2', 'entity:9', 'contact:30' ], [ 'mem@example.org' ] ], [ $hit_ids( $found ), $found[0]['emails'] ], 'a site administrator\'s search is unchanged: every hit, addresses kept' );
// With stewards_share on, a site administrator has trusted the stewards with those records.
$GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'stewards_share' => 1 ], [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::forget( G );
check_same( [ 'contact:2', 'entity:9', 'contact:30' ], $hit_ids( $sharing->search( 'fake', 'Mem', '', 10, G, $steward ) ), 'where stewards may share members\' and individuals\' records, the administrators-only person is returned too' );
$GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'stewards_share' => 0 ], [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::forget( G );

// =========================================================================
// Linking
// =========================================================================

$fake = stewards_world();
$records = new IARF_Group_Contacts_Official_Records_Service();
$ada_id = mirror( 'contact:1' );
$mem_id = mirror( 'contact:2' );
$lin_id = contacts_record( G, 'Lin Own', [ 'notes' => 'met in Geneva', 'stage' => 'contacted', 'country' => 'FR' ] );
add_email( $lin_id, 'lin@example.org', 'Work', 1 );
$fake->person( '40', 'Lin Official', [ 'emails' => [ 'lin@example.org', 'lin2@example.org' ], 'country' => 'CH', 'languages' => [ 'fr' ] ], [ '8' ] );
$lin_ref = [ 'type' => 'contact', 'id' => '40' ];

check_error( $records->link( PLAIN, $lin_id, $lin_ref, $steward ), 'contacts_not_official', 'a group that is not official links nothing' );
$db = $GLOBALS['wpdb'];
$db->foreign_locks[ $db->prefix . 'iarf_gc_reconcile_' . G ] = true;
check_error( $records->link( G, $lin_id, $lin_ref, $steward ), 'contacts_official_busy', 'a group whose lock is held is busy' );
$db->foreign_locks = [];
$trashed_id = contacts_record( G, 'Tess Trashed', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
foreach ( [ 'a record that does not exist' => 9999, 'a record in the trash' => $trashed_id ] as $what => $contact_id ) {
    check_error( $records->link( G, $contact_id, $lin_ref, $steward ), 'contacts_not_found', "{$what} is not found" );
}
$refused = $records->link( G, $ada_id, $lin_ref, $steward );
check_same( [ 'contacts_official_linked', 409, 'This record is already linked to a record in Fake records.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a linked record cannot be linked again' );
check_error( $records->link( G, $lin_id, [ 'type' => 'contact', 'id' => '404' ], $steward ), 'contacts_provider_record_not_found', 'a record the provider does not have' );
check_error( $records->link( G, $lin_id, [ 'type' => 'contact', 'id' => 4 ], $steward ), 'contacts_invalid_ref', 'a ref outside the contract' );
$fake->person( '41', 'Isa Individual', [ 'emails' => [ 'isa@example.org' ] ] );
$fake->records['contact:41']['admin_only'] = true;
check_error( $records->link( G, $lin_id, [ 'type' => 'contact', 'id' => '41' ], $steward ), 'contacts_official_admin_only', 'a steward may not link an admin_only record' );
$refused = $records->link( G, $lin_id, [ 'type' => 'entity', 'id' => '9' ], $steward );
check_same( [ 'contacts_official_kind', 400, 'A person can only be linked to a person, and an organisation to an organisation.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a person is not linked to an organisation' );
$refused = $records->link( G, $lin_id, [ 'type' => 'contact', 'id' => '1' ], $steward );
check_same( [ 'contacts_official_held', 409, $ada_id, 'Another record in this group is already linked to that record.' ], [ $refused->get_error_code(), status_of( $refused ), data_of( $refused, 'contact_id' ), $refused->get_error_message() ], 'a record another mirror holds, naming it' );
IARF_Group_Contacts_Suppression::suppress( G, 'lin2@example.org', 'objected' );
check_error( $records->link( G, $lin_id, $lin_ref, $steward ), 'contacts_address_unavailable', 'a record with a suppressed address' );
$db->query( 'DELETE FROM ' . IARF_Group_Contacts_Schema::table( 'suppressions' ) );
check_same( [ null, null ], [ IARF_Group_Contacts_Official_Store::link_for_contact( $lin_id ), sharing_of( 'contact', '40' ) ], 'no refusal linked or included anything' );

// A site administrator had kept it out; the link replaces that with an include.
( new IARF_Group_Contacts_Sharing_Service() )->add( G, 'contact', '40', 'exclude', SITE_ADMIN );
clear_due();
wp_clear_scheduled_hook( IARF_Group_Contacts_Reconcile::CRON_HOOK );
$before = contact_row( $lin_id );
$fake->calls = [];
check_same( $lin_id, $records->link( G, $lin_id, $lin_ref, $steward ), 'a steward links the group\'s record, answering its id' );
$after = contact_row( $lin_id );
check_same( [ 'Lin Official', 'CH', '["fr"]', 'met in Geneva', 'contacted' ], [ $after['display_name'], $after['country'], $after['languages'], $after['notes'], $after['stage'] ], 'the record has the provider\'s fields and keeps its own' );
check_same( [ [ 'lin@example.org', 'Work', 1 ], [ 'lin2@example.org', '', 0 ] ], emails_of( $lin_id ), 'the provider\'s addresses, the group\'s label kept' );
check_same( [ (int) $before['revision'] + 1, (string) STEWARD ], [ (int) $after['revision'], (string) $after['updated_by'] ], 'one revision step, by the steward' );
$link = link_raw( $lin_id );
check_same( [ 'linked', 'contact', '40', (string) STEWARD, '[]', '0' ], [ $link['status'], $link['external_type'], $link['external_id'], (string) $link['linked_by'], $link['scopes'], (string) $link['admin_only'] ], 'linked by the steward, scopes not known yet' );
$include = sharing_of( 'contact', '40' );
check_same( [ 'include', STEWARD ], [ $include['mode'], $include['created_by'] ], 'the exclude became the steward\'s include' );
check_same( [ [ 'object_type' => 'contact', 'object_id' => (string) $lin_id, 'changed_fields' => 'display_name,sort_name,languages,country,emails', 'via' => 'app', 'user_id' => (string) STEWARD ] ], change_rows( 'linked' ), 'one change-log row, with the fields that changed' );
check_same( [ true, [ 'records' ] ], [ is_due(), array_values( array_unique( array_column( $fake->calls, 'method' ) ) ) ], 'the group is due; the provider was only read' );
check( contacts_cron_run_in( 30 ), 'and the link starts the reconcile in 30 seconds' );
check_same( $steward, $fake->calls_of( 'records' )[0][1] ?? null, 'as the steward' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ (int) $after['revision'], '["8"]' ], [ (int) contact_row( $lin_id )['revision'], link_raw( $lin_id )['scopes'] ], 'the next reconcile changes nothing on the record, and fills the link\'s scopes' );

// A remembered record: linked again only to its own record.
$GLOBALS['wpdb']->update( $links_table, [ 'status' => 'remembered' ], [ 'contact_id' => $lin_id ] );
$refused = $records->link( G, $lin_id, [ 'type' => 'contact', 'id' => '30' ], $steward );
check_same( [ 'contacts_official_remembered', 409, 'This record was shared from Fake records before. It can only be linked to that record again.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a remembered record is not linked to another' );
check_same( $lin_id, $records->link( G, $lin_id, $lin_ref, $admin ), 'a site administrator links it again to its own record' );
check_same( [ 'linked', (string) SITE_ADMIN ], [ link_raw( $lin_id )['status'], (string) link_raw( $lin_id )['linked_by'] ], 'relinked, by the administrator' );
check_same( 2, count( change_rows( 'linked' ) ), 'and logged' );
$copy_id = contacts_record( G, 'Mo Copy' );
check_same( $copy_id, $records->link( G, $copy_id, [ 'type' => 'contact', 'id' => '41' ], $admin ), 'a site administrator links an admin_only record' );
check_same( '1', (string) link_raw( $copy_id )['admin_only'], 'and the link knows it is admin_only' );
clean( $fake, 'linking' );

// =========================================================================
// Proposing
// =========================================================================

$pia_id = contacts_record( G, 'Pia Proposed', [
    'notes'          => 'own notes',
    'website'        => 'https://pia.example.org',
    'phones'         => '[{"number":"+41 22 000","label":"Office"}]',
    'web_profiles'   => '[{"url":"https:\/\/social.example\/pia","label":"mastodon"}]',
    'languages'      => '["de","fr"]',
    'country'        => 'CH',
    'verified_month' => '2026-10',
] );
add_email( $pia_id, 'pia2@example.org', 'Home', 0 );
add_email( $pia_id, 'pia@example.org', 'Work', 1 );
$GLOBALS['wpdb']->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $pia_id, 'organisation_id' => mirror( 'entity:9' ), 'role_title' => 'Chair', 'is_current' => 1, 'source' => '', 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );

$refused = $records->propose( G, $pia_id, '99', false, $steward );
check_same( [ 'contacts_official_scope', 400, 'Choose one of the group\'s categories.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a scope the group does not have' );
check_error( $records->propose( G, $ada_id, '7', false, $steward ), 'contacts_official_linked', 'a linked record is not proposed' );
$GLOBALS['wpdb']->update( $links_table, [ 'status' => 'remembered' ], [ 'contact_id' => $lin_id ] );
check_error( $records->propose( G, $lin_id, '7', false, $steward ), 'contacts_official_remembered', 'nor a remembered one' );
$GLOBALS['wpdb']->update( $links_table, [ 'status' => 'linked' ], [ 'contact_id' => $lin_id ] );
$hit = [ 'type' => 'contact', 'id' => '1', 'kind' => 'person', 'display_name' => 'Ada Example', 'organisation_name' => '', 'country' => 'GB', 'admin_only' => false, 'emails' => [ 'ada@example.org' ] ];
$fake->duplicates = [ $hit ];
$fake->calls = [];
$refused = $records->propose( G, $pia_id, '7', false, $steward );
check_same( [ 'contacts_official_duplicate', 409, 'Fake records may already have this record. Link to it, or add it as new.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a likely duplicate stops the proposal' );
check_same( [ [ 'type' => 'contact', 'id' => '1', 'kind' => 'person', 'display_name' => 'Ada Example', 'organisation_name' => '', 'country' => 'GB', 'admin_only' => false, 'emails' => [], 'group' => [ 'held' => true, 'sharing' => '', 'sharing_id' => null, 'contact_id' => $ada_id ] ] ], data_of( $refused, 'matches' ), 'with the matches as the steward\'s search gives them, and what the group has of each' );
check_same( [ 'person', [
    'display_name'   => 'Pia Proposed',
    'emails'         => [ 'pia@example.org', 'pia2@example.org' ],
    'phones'         => [ [ 'number' => '+41 22 000', 'label' => 'Office' ] ],
    'website'        => 'https://pia.example.org',
    'web_profiles'   => [ [ 'url' => 'https://social.example/pia', 'label' => 'mastodon' ] ],
    'country'        => 'CH',
    'verified_month' => '2026-10',
    'languages'      => [ 'de', 'fr' ],
], '7', $steward, false ], $fake->calls_of( 'create' )[0] ?? null, 'the provider receives the record\'s own fields, primary address first, no organisation or parent' );
check_same( null, IARF_Group_Contacts_Official_Store::link_for_contact( $pia_id ), 'nothing is linked' );
clear_due();
wp_clear_scheduled_hook( IARF_Group_Contacts_Reconcile::CRON_HOOK );
check_same( $pia_id, $records->propose( G, $pia_id, '7', true, $steward ), 'confirmed as new, the proposal goes through' );
$link = link_raw( $pia_id );
check_same( [ 'linked', 'contact', '900', (string) STEWARD ], [ $link['status'], $link['external_type'], $link['external_id'], (string) $link['linked_by'] ], 'the record is linked to the new official record' );
check_same( [ null, true ], [ sharing_of( 'contact', '900' ), $fake->calls_of( 'create' )[1][4] ?? null ], 'with no include row (its scope holds it), confirm_new sent as true' );
check_same( [ 'own notes', [ [ 'pia2@example.org', 'Home', 0 ], [ 'pia@example.org', 'Work', 1 ] ] ], [ contact_row( $pia_id )['notes'], emails_of( $pia_id ) ], 'the group\'s own fields, labels and primary address stay' );
check_same( [ 1, (string) STEWARD, true ], [ count( change_rows( 'proposed' ) ), change_rows( 'proposed' )[0]['user_id'], is_due() ], 'logged as proposed by the steward; the group is due' );
check( contacts_cron_run_in( 30 ), 'and the proposal starts the reconcile in 30 seconds' );
$fake->duplicates = [];

$org_own = contacts_record( G, 'Own Org', [ 'kind' => 'organisation', 'parent_id' => mirror( 'entity:9' ) ] );
$records->propose( G, $org_own, '8', false, $admin );
check_same( [ 'organisation', [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month' ] ], [ $fake->calls_of( 'create' )[2][0] ?? null, array_keys( $fake->calls_of( 'create' )[2][1] ?? [] ) ], 'an organisation is proposed without languages or its parent' );
$many_id = contacts_record( G, 'Max Many' );
foreach ( [ 'a@example.org', 'b@example.org', 'c@example.org', 'd@example.org' ] as $index => $email ) add_email( $many_id, $email, '', 0 === $index ? 1 : 0 );
$creates = count( $fake->calls_of( 'create' ) );
$refused = $records->propose( G, $many_id, '7', false, $steward );
check_same( [ 'contacts_invalid', 'emails', 'Fake records keeps at most three email addresses for a record. Remove one first.' ], [ $refused->get_error_code(), data_of( $refused, 'field' ), $refused->get_error_message() ], 'more than three addresses are refused before the provider is asked' );
$solo_id = contacts_record( G, 'Sol Solo' );
$fake->refuse['create'] = [ 'code' => 'provider_unknown_scope', 'data' => [ 'status' => 400 ], 'message' => '' ];
check_error( $records->propose( G, $solo_id, '7', false, $steward ), 'contacts_official_scope', 'a scope the provider no longer has' );
$fake->refuse['create'] = [ 'code' => 'provider_forbidden', 'data' => [ 'status' => 403 ], 'message' => '' ];
$refused = $records->propose( G, $solo_id, '7', false, $steward );
check_same( [ 'contacts_official_forbidden', 403, 'Fake records did not allow this change.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a provider\'s refusal' );
$fake->refuse['create'] = [ 'code' => 'provider_invalid_fields', 'data' => [ 'status' => 400, 'fields' => [ 'country', 'emails' ] ], 'message' => 'Give a country we know.' ];
$refused = $records->propose( G, $solo_id, '7', false, $steward );
check_same( [ 'contacts_invalid', 'country', [ 'country', 'emails' ], 'Give a country we know.' ], [ $refused->get_error_code(), data_of( $refused, 'field' ), data_of( $refused, 'fields' ), $refused->get_error_message() ], 'invalid fields name the first, with the provider\'s words and every field' );
$fake->refuse['create'] = [ 'code' => 'rm_broken', 'data' => [], 'message' => '' ];
check_error( $records->propose( G, $solo_id, '7', false, $steward ), 'contacts_provider_unavailable', 'anything else is unavailable' );
unset( $fake->refuse['create'] );
check_same( [ $creates + 4, null ], [ count( $fake->calls_of( 'create' ) ), IARF_Group_Contacts_Official_Store::link_for_contact( $solo_id ) ], 'nothing linked by any refusal' );

// A duplicate refusal shows a steward no administrators-only person either.
$fake->duplicates = [
    [ 'type' => 'contact', 'id' => '2', 'kind' => 'person', 'display_name' => 'Mem Ber', 'organisation_name' => 'Example Foundation', 'country' => '', 'admin_only' => true, 'emails' => [ 'mem@example.org' ] ],
    $hit,
];
$match_ids = static fn( $refused ) => array_map( static fn( $match ) => $match['id'], (array) data_of( $refused, 'matches' ) );
$refused = $records->propose( G, $solo_id, '7', false, $steward );
check_same( [ 'contacts_official_duplicate', [ '1' ] ], [ $refused->get_error_code(), $match_ids( $refused ) ], 'a steward\'s duplicate refusal omits an administrators-only person and keeps an ordinary one' );
$GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'stewards_share' => 1 ], [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::forget( G );
$refused = $records->propose( G, $solo_id, '7', false, $steward );
check_same( [ '2', '1' ], $match_ids( $refused ), 'where stewards may share such records, the duplicate refusal keeps the administrators-only person too' );
$GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'stewards_share' => 0 ], [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::forget( G );
$refused = $records->propose( G, $solo_id, '7', false, $admin );
check_same( [ '2', '1' ], $match_ids( $refused ), 'a site administrator sees all the matches' );
$fake->duplicates = [];
check_same( null, IARF_Group_Contacts_Official_Store::link_for_contact( $solo_id ), 'and still nothing is linked' );
clean( $fake, 'proposing' );

$fake = stewards_world( false );
$refused = ( new IARF_Group_Contacts_Official_Records_Service() )->propose( G, contacts_record( G, 'Ro Read' ), '7', false, actor( 'site_admin', SITE_ADMIN ) );
check_same( [ 'contacts_official_read_only', 409, 'Fake records does not accept changes from groups.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a read-only provider takes no proposal' );

// =========================================================================
// Writing through
// =========================================================================

$fake = stewards_world();
$service = new IARF_Group_Contacts_Records_Service();
$ada_id = mirror( 'contact:1' );
$mem_id = mirror( 'contact:2' );
$org_id = mirror( 'entity:9' );
$GLOBALS['wpdb']->update( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'label' => 'Office' ], [ 'contact_id' => $ada_id ] );
$revision = (int) contact_row( $ada_id )['revision'];
$fake->calls = [];
$saved = $service->update( contacts_policy( G, STEWARD ), $ada_id, $revision, [ 'display_name' => 'Ada Renamed', 'notes' => 'steward notes' ] );
check_same( [ 'Ada Renamed', 'steward notes', $revision + 1 ], [ $saved['display_name'] ?? null, $saved['notes'] ?? null, $saved['revision'] ?? null ], 'a steward writes the name through and saves the group\'s notes, in one revision step' );
check_same( [ [ [ 'type' => 'contact', 'id' => '1' ], [ 'display_name' => 'Ada Renamed' ], 1, $steward ] ], $fake->calls_of( 'update' ), 'the provider receives only the owned field edited, the link\'s revision and the steward' );
check_same( [ 'Ada Renamed', 'Ada Renamed', [ [ 'ada@example.org', 'Office', 1 ] ] ], [ contact_row( $ada_id )['display_name'], contact_row( $ada_id )['sort_name'], emails_of( $ada_id ) ], 'the sort name follows the name; the address keeps its label' );
check_same( [ '2', (string) STEWARD ], [ (string) link_raw( $ada_id )['external_revision'], (string) contact_row( $ada_id )['updated_by'] ], 'the link has the provider\'s new revision' );
check_same( [ 'display_name,notes', 'display_name' ], [ change_rows( 'update' )[ count( change_rows( 'update' ) ) - 1 ]['changed_fields'] ?? null, change_rows( 'written_through' )[0]['changed_fields'] ?? null ], 'the update is logged as now, and a written_through row names what was sent' );
$after = (int) contact_row( $ada_id )['revision'];
IARF_Group_Contacts_Official_Store::mark_due( G );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( $after, (int) contact_row( $ada_id )['revision'], 'a following reconcile changes nothing' );

$saved = $service->update( contacts_policy( G, STEWARD ), $ada_id, $after, [ 'emails' => [ [ 'email' => 'ada2@example.org', 'label' => 'Home' ], [ 'email' => 'ada@example.org', 'label' => 'Office', 'is_primary' => true ] ] ] );
check_same( [ 'ada@example.org', 'ada2@example.org' ], $fake->calls_of( 'update' )[1][1]['emails'] ?? null, 'addresses go to the provider as a list, primary first' );
check_same( [ [ 'ada@example.org', 'Office', 1 ], [ 'ada2@example.org', 'Home', 0 ] ], emails_of( $ada_id ), 'and come back in its order, with the labels of the edit' );
$refused = $service->update( contacts_policy( G, STEWARD ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'emails' => [ [ 'email' => 'a@example.org' ], [ 'email' => 'b@example.org' ], [ 'email' => 'c@example.org' ], [ 'email' => 'd@example.org' ] ] ] );
check_same( [ 'contacts_invalid', 'emails', 'Fake records keeps at most three email addresses for a record. Remove one first.' ], [ $refused->get_error_code(), data_of( $refused, 'field' ), $refused->get_error_message() ], 'a linked record keeps at most three addresses' );

// The provider's record changed since the editor read it.
$current = (int) contact_row( $ada_id )['revision'];
$fake->change( 'contact:1', [ 'country' => 'IE' ] );
$calls = count( $fake->calls_of( 'update' ) );
$refused = $service->update( contacts_policy( G, STEWARD ), $ada_id, $current, [ 'display_name' => 'Ada Third', 'notes' => 'not saved' ] );
check_same( [ 'contacts_official_conflict', 409, 'This record changed in Fake records since you opened it. Its details are up to date now: check them and try again.' ], [ $refused->get_error_code(), status_of( $refused ), $refused->get_error_message() ], 'a conflict in the provider' );
check_same( [ 'IE', 'Ada Renamed', 'steward notes', $current + 1, (int) data_of( $refused, 'current_revision' ) ], [ contact_row( $ada_id )['country'], contact_row( $ada_id )['display_name'], contact_row( $ada_id )['notes'], (int) contact_row( $ada_id )['revision'], (int) contact_row( $ada_id )['revision'] ], 'refreshes the mirror from the provider, saves nothing of the edit, and answers the new revision' );
check_same( [ 'system', 0 ], [ $fake->calls_of( 'records' )[ count( $fake->calls_of( 'records' ) ) - 1 ][1]['role'] ?? null, $fake->calls_of( 'records' )[ count( $fake->calls_of( 'records' ) ) - 1 ][1]['user_id'] ?? null ], 'read as the system' );

// Refusals: nothing saved.
$current = (int) contact_row( $ada_id )['revision'];
foreach ( [
    'provider_forbidden'      => [ [ 'status' => 403 ], 'contacts_official_forbidden', null ],
    'provider_invalid_fields' => [ [ 'status' => 400, 'fields' => [ 'display_name' ] ], 'contacts_invalid', 'display_name' ],
    'provider_not_found'      => [ [ 'status' => 404 ], 'contacts_provider_record_not_found', null ],
] as $code => [ $data, $expected, $field ] ) {
    $fake->refuse['update'] = [ 'code' => $code, 'data' => $data, 'message' => 'Not like that.' ];
    $refused = $service->update( contacts_policy( G, STEWARD ), $ada_id, $current, [ 'display_name' => 'Ada Refused', 'notes' => 'not saved' ] );
    check_same( [ $expected, $field ], [ $refused->get_error_code(), data_of( $refused, 'field' ) ], "{$code} answers {$expected}" );
    check_same( [ $current, 'steward notes' ], [ (int) contact_row( $ada_id )['revision'], contact_row( $ada_id )['notes'] ], "and nothing is saved ({$code})" );
}
unset( $fake->refuse['update'] );

// Someone saves the group's own fields between the provider's write and the transaction.
$fake->faults['update'] = static function ( $answer ) use ( $ada_id ) {
    $GLOBALS['wpdb']->query( 'UPDATE ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . " SET revision = revision + 1, notes = 'saved meanwhile' WHERE id = {$ada_id}" );
    return $answer;
};
$refused = $service->update( contacts_policy( G, STEWARD ), $ada_id, $current, [ 'display_name' => 'Ada Raced', 'notes' => 'not saved' ] );
unset( $fake->faults['update'] );
check_same( [ 'contacts_conflict', 409 ], [ $refused->get_error_code(), status_of( $refused ) ], 'the usual conflict' );
check_same( [ 'Ada Raced', 'saved meanwhile', (int) contact_row( $ada_id )['revision'] ], [ contact_row( $ada_id )['display_name'], contact_row( $ada_id )['notes'], (int) data_of( $refused, 'current_revision' ) ], 'with the provider\'s change applied, the other save kept, and the new revision' );
check_same( (string) $fake->records['contact:1']['revision'], (string) link_raw( $ada_id )['external_revision'], 'the link knows the provider\'s revision' );

// A stale revision never reaches the provider.
$calls = count( $fake->calls_of( 'update' ) );
check_error( $service->update( contacts_policy( G, STEWARD ), $ada_id, 1, [ 'display_name' => 'Ada Stale' ] ), 'contacts_conflict', 'a stale revision is a conflict' );
check_same( $calls, count( $fake->calls_of( 'update' ) ), 'and the provider is not called' );

// The whole edit is tried before the source is written: a refusal of the group's own checks
// leaves the source and the record as they were.
$current = (int) contact_row( $ada_id )['revision'];
$fake_country = $fake->records['contact:1']['fields']['country'] ?? null;
$logged = count( change_rows( 'written_through' ) );
check_error( $service->update( contacts_policy( G, STEWARD ), $ada_id, $current, [ 'country' => 'NO', 'restrictions' => [ 'view' => [ 'users' => [ MEMBER ] ] ] ] ), 'contacts_restriction_excludes_you', 'a restriction that would leave the steward out is refused' );
check_same( [ $calls, $fake_country, $current ], [ count( $fake->calls_of( 'update' ) ), $fake->records['contact:1']['fields']['country'] ?? null, (int) contact_row( $ada_id )['revision'] ], 'before the source is written: nothing changes on either side' );
check_same( $logged, count( change_rows( 'written_through' ) ), 'and nothing is logged as written through' );

// Who may not write through.
$current = (int) contact_row( $ada_id )['revision'];
$refused = $service->update( contacts_policy( G, MEMBER ), $ada_id, $current, [ 'display_name' => 'Ada Member', 'notes' => 'n' ] );
check_same( [ 'contacts_field_official', [ 'display_name' ] ], [ $refused->get_error_code(), data_of( $refused, 'fields' ) ], 'a member who is not a steward gets contacts_field_official' );
$refused = $service->update( contacts_policy( G, STEWARD, 'agent' ), $ada_id, $current, [ 'country' => 'FR' ] );
check_same( [ 'contacts_field_official', [ 'country' ] ], [ $refused->get_error_code(), data_of( $refused, 'fields' ) ], 'so does a steward\'s agent' );
check_error( $service->update( contacts_policy( G, STEWARD ), $mem_id, (int) contact_row( $mem_id )['revision'], [ 'country' => 'FR' ] ), 'contacts_field_official', 'and a steward on an admin_only record' );
$refused = $service->update( contacts_policy( G, SITE_ADMIN ), $org_id, (int) contact_row( $org_id )['revision'], [ 'parent_id' => null, 'country' => 'FR' ] );
check_same( [ 'contacts_field_official', [ 'parent_id' ] ], [ $refused->get_error_code(), data_of( $refused, 'fields' ) ], 'the parent is refused to a site administrator, naming only it' );
$now = IARF_Group_Contacts_Store::now();
$affiliations_table = IARF_Group_Contacts_Schema::table( 'affiliations' );
$GLOBALS['wpdb']->insert( $affiliations_table, [ 'group_id' => G, 'person_id' => $ada_id, 'organisation_id' => $org_id, 'role_title' => 'Programme officer', 'is_current' => 1, 'source' => 'provider', 'created_at' => $now, 'updated_at' => $now ] );
$provider_row = (int) $GLOBALS['wpdb']->get_var( "SELECT id FROM {$affiliations_table} WHERE person_id = {$ada_id} AND source = 'provider'" );
$calls = count( $fake->calls_of( 'update' ) );
$refused = $service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, $current, [ 'affiliations' => [ [ 'id' => $provider_row, 'organisation_id' => $org_id, 'role_title' => 'Director' ] ] ] );
check_same( [ 'contacts_field_official', [ 'affiliations' ] ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'saved', data_of( $refused, 'fields' ) ], 'the provider\'s affiliation is refused to a site administrator too' );
$saved = $service->update( contacts_policy( G, SITE_ADMIN ), $ada_id, $current, [ 'affiliations' => [] ] );
check_same( [ true, $calls, 'Programme officer' ], [ is_array( $saved ), count( $fake->calls_of( 'update' ) ), $GLOBALS['wpdb']->get_var( "SELECT role_title FROM {$affiliations_table} WHERE id = {$provider_row}" ) ], 'the group\'s own affiliations are saved, never sent to the provider, the provider\'s row kept' );
$saved = $service->update( contacts_policy( G, SITE_ADMIN ), $mem_id, (int) contact_row( $mem_id )['revision'], [ 'country' => 'NO' ] );
check_same( [ 'NO', $admin ], [ $saved['country'] ?? null, $fake->calls_of( 'update' )[ count( $fake->calls_of( 'update' ) ) - 1 ][3] ?? null ], 'a site administrator writes an admin_only record through, as site_admin' );
clean( $fake, 'writing through' );

$fake = stewards_world( false );
$ada_id = mirror( 'contact:1' );
foreach ( [ 'a steward' => STEWARD, 'a site administrator' => SITE_ADMIN ] as $who => $user_id ) {
    check_error( ( new IARF_Group_Contacts_Records_Service() )->update( contacts_policy( G, $user_id ), $ada_id, (int) contact_row( $ada_id )['revision'], [ 'country' => 'FR' ] ), 'contacts_field_official', "a read-only provider refuses {$who}" );
}

// =========================================================================
// The routes
// =========================================================================

$fake = stewards_world();
register_controllers();
$ada_id = mirror( 'contact:1' );
$mem_id = mirror( 'contact:2' );
$hidden_id = contacts_record( G, 'Hal Hidden', [ 'view' => [ 'roles' => [], 'users' => [ GROUP_ADMIN ] ] ] );
$GLOBALS['wpdb']->insert( $links_table, [ 'contact_id' => $hidden_id, 'group_id' => G, 'provider' => 'fake', 'external_type' => 'contact', 'external_id' => '60', 'external_revision' => 1, 'status' => 'linked', 'scopes' => '[]', 'owned' => '[]', 'admin_only' => 0, 'linked_by' => 0, 'linked_at' => IARF_Group_Contacts_Store::now() ] );

$list = response_data( group_route( 'GET', '/contacts' ) );
check_same( [ 'provider_name' => 'Fake records', 'badge' => 'Fake record', 'writable' => true ], $list['official'] ?? null, 'the list tells every reader where the official records come from' );
check_same( true, $list['rights']['steward'] ?? null, 'and that the steward may act for them' );
as_user( MEMBER );
check_same( false, response_data( group_route( 'GET', '/contacts' ) )['rights']['steward'] ?? null, 'a member may not' );
as_user( STEWARD );
$plain = response_data( group_route( 'GET', '/contacts', [ 'id' => PLAIN ] ) );
check_same( [ true, null ], [ array_key_exists( 'official', $plain ), $plain['official'] ], 'a group that is not official has none' );

foreach ( [
    'a steward\'s agent'       => [ STEWARD, 'agent', 'contacts_steward_app_only', 403, G ],
    'a site administrator\'s API client' => [ SITE_ADMIN, 'api', 'contacts_steward_app_only', 403, G ],
    'a member'                 => [ MEMBER, 'app', 'contacts_steward_forbidden', 403, G ],
    'a steward who left'       => [ LEFT, 'app', 'contacts_not_found', 404, G ],
    'a group not official'     => [ STEWARD, 'app', 'contacts_not_official', 404, PLAIN ],
] as $who => [ $user_id, $via, $code, $status, $group_id ] ) {
    as_user( $user_id, $via );
    foreach ( [ [ 'GET', '/contacts/official' ], [ 'POST', '/contacts/official/search' ], [ 'POST', '/contacts/official/sharing' ], [ 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)' ], [ 'POST', '/contacts/(?P<contact_id>\d+)/official/link' ], [ 'POST', '/contacts/(?P<contact_id>\d+)/official/propose' ] ] as [ $method, $route ] ) {
        $refused = group_route( $method, $route, [ 'id' => $group_id, 'contact_id' => $ada_id, 'sharing_id' => 1 ] );
        check_same( [ $code, $status ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'allowed', status_of( $refused ) ], "{$method} {$route}: {$who}" );
    }
}
as_user( STEWARD, 'agent' );
check_same( 'Agents and connected apps can do this only where the site lets agents change official records and, for a steward\'s agent, the group gives agents full rights.', group_route( 'GET', '/contacts/official' )->get_error_message(), 'the agent is told why' );
as_user( MEMBER );
check_same( 'Only the group\'s stewards and site administrators can do this.', group_route( 'GET', '/contacts/official' )->get_error_message(), 'and so is the member' );

as_user( STEWARD );
$fake->person( '60', 'Hal Official' );
( new IARF_Group_Contacts_Sharing_Service() )->add( G, 'contact', '60', 'exclude', SITE_ADMIN );
check_same( 'exclude', sharing_of( 'contact', '60' )['mode'] ?? null, 'a site administrator keeps out the record the hidden mirror holds' );
$view = response_data( group_route( 'GET', '/contacts/official' ) );
check_same( [ 'role', 'provider_name', 'badge', 'writable', 'may_share_admin_only', 'scopes', 'reconcile', 'counts', 'sharing' ], array_keys( $view ), 'the steward view and nothing more' );
check_same( [ 'steward', 'Fake records', 'Fake record', true, [ [ 'id' => '7', 'label' => 'UN Advocacy' ], [ 'id' => '8', 'label' => 'Peacebuilding' ] ], [ 'linked' => 4 ] ], [ $view['role'], $view['provider_name'], $view['badge'], $view['writable'], $view['scopes'], $view['counts'] ], 'its role, source, scopes and count' );
check_same( [ 'ok', true ], [ $view['reconcile']['status'], $view['reconcile']['due'] ], 'and its last reconcile, due again since the exclude' );
check_same( [ null, true, [ 'id' => SITE_ADMIN, 'name' => 'Sam Site' ] ], [ $view['sharing'][0]['contact_id'], $view['sharing'][0]['linked'], $view['sharing'][0]['created_by'] ], 'a row names its mirror only for a reader who may see it' );
as_user( SITE_ADMIN );
check_same( [ 'site_admin', $hidden_id ], [ response_data( group_route( 'GET', '/contacts/official' ) )['role'], response_data( group_route( 'GET', '/contacts/official' ) )['sharing'][0]['contact_id'] ], 'a site administrator who sees it is told which' );

as_user( STEWARD );
$fake->hits = array_map( static fn( $id ) => [ 'type' => 'contact', 'id' => (string) $id, 'kind' => 'person', 'display_name' => "Hit {$id}", 'organisation_name' => '', 'country' => '', 'admin_only' => false, 'emails' => [ "hit{$id}@example.org" ] ], range( 60, 75 ) );
$found = response_data( group_route( 'POST', '/contacts/official/search', [], [ 'text' => 'Hit' ] ) );
check_same( [ 10, [], null ], [ count( $found ), $found[0]['emails'], $found[0]['group']['contact_id'] ], 'a steward searches: ten hits at most, no addresses, a mirror the steward cannot see not named' );
$fake->hits = [
    [ 'type' => 'contact', 'id' => '2', 'kind' => 'person', 'display_name' => 'Mem Ber', 'organisation_name' => '', 'country' => '', 'admin_only' => true, 'emails' => [ 'mem@example.org' ] ],
    [ 'type' => 'entity', 'id' => '9', 'kind' => 'organisation', 'display_name' => 'Example Foundation', 'organisation_name' => '', 'country' => '', 'admin_only' => true, 'emails' => [ 'info@example.org' ] ],
    [ 'type' => 'contact', 'id' => '30', 'kind' => 'person', 'display_name' => 'Pia Public', 'organisation_name' => '', 'country' => '', 'admin_only' => false, 'emails' => [] ],
];
$found = response_data( group_route( 'POST', '/contacts/official/search', [], [ 'text' => 'Mem' ] ) );
check_same( [ [ 'entity:9', 'contact:30' ], [ 'type', 'id', 'kind', 'display_name', 'organisation_name', 'country', 'admin_only', 'emails', 'group' ], [] ], [ $hit_ids( $found ), array_keys( $found[0] ), $found[0]['emails'] ], 'through the route, a steward\'s search drops the administrators-only person and answers the same shape' );
check_error( group_route( 'POST', '/contacts/official/search', [], [ 'text' => 5 ] ), 'rest_invalid_param', 'a search text that is not text' );

$added = response_data( group_route( 'POST', '/contacts/official/sharing', [], [ 'type' => 'contact', 'external_id' => '1', 'mode' => 'exclude' ] ) );
check_same( [ 'role', 'exclude' ], [ array_keys( $added )[0], sharing_of( 'contact', '1' )['mode'] ], 'a steward keeps a record out through the route, answered with the steward view' );
check_error( group_route( 'POST', '/contacts/official/sharing', [], [ 'contact_id' => $hidden_id, 'mode' => 'exclude' ] ), 'contacts_not_found', 'a mirror the steward cannot see does not exist for them' );
$removed = response_data( group_route( 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\d+)', [ 'sharing_id' => sharing_of( 'contact', '1' )['id'] ] ) );
check_same( [ 'role', null ], [ array_keys( $removed )[0], sharing_of( 'contact', '1' ) ], 'and removes it again' );

$lin_id = contacts_record( G, 'Lin Own' );
$fake->person( '40', 'Lin Official', [ 'emails' => [ 'lin@example.org' ] ] );
$linked = response_data( group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $lin_id ], [ 'type' => 'contact', 'external_id' => '40' ] ) );
check_same( [ $lin_id, 'Lin Official', 'linked', true ], [ $linked['id'] ?? null, $linked['display_name'] ?? null, $linked['official']['status'] ?? null, isset( $linked['links'] ) ], 'a steward links through the route, answered with the record as its read gives it' );
$held = group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => contacts_record( G, 'Lin Twin' ) ], [ 'type' => 'contact', 'external_id' => '60' ] );
check_same( [ 'contacts_official_held', null ], [ $held->get_error_code(), data_of( $held, 'contact_id' ) ], 'a refusal names another mirror only for a reader who may see it' );
check_error( group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/link', [ 'contact_id' => $hidden_id ], [ 'type' => 'contact', 'external_id' => '40' ] ), 'contacts_not_found', 'a record the steward cannot see is not linked' );
$own_id = contacts_record( G, 'Ola Own' );
$proposed = response_data( group_route( 'POST', '/contacts/(?P<contact_id>\d+)/official/propose', [ 'contact_id' => $own_id ], [ 'scope_id' => '7', 'confirm_new' => 'true' ] ) );
check_same( [ $own_id, 'linked', true ], [ $proposed['id'] ?? null, $proposed['official']['status'] ?? null, $fake->calls_of( 'create' )[0][4] ?? null ], 'and proposes, confirm_new read as a boolean' );

// The admin routes: a site administrator in the app; an agent only where the site allows it.
as_user( SITE_ADMIN );
$sam_id = contacts_record( G, 'Sam Own', [ 'notes' => 'group notes' ] );
$fake->person( '70', 'Sam Official' );
$answer = response_data( admin_route( 'can_change_official', 'link_record', 'POST', [ 'group_id' => G, 'contact_id' => $sam_id ], [ 'type' => 'contact', 'external_id' => '70' ] ) );
check_same( [ 'contact_id' => $sam_id, 'revision' => (int) contact_row( $sam_id )['revision'], 'official' => [ 'status' => 'linked', 'type' => 'contact', 'external_id' => '70' ] ], $answer, 'linking through the admin route answers the id, revision and link, never the record\'s fields' );
check_same( (string) SITE_ADMIN, (string) link_raw( $sam_id )['linked_by'], 'linked as the site administrator' );
$new_id = contacts_record( G, 'Nell New' );
$answer = response_data( admin_route( 'can_change_official', 'propose_record', 'POST', [ 'group_id' => G, 'contact_id' => $new_id ], [ 'scope_id' => '8', 'confirm_new' => false ] ) );
check_same( [ 'contact_id', 'revision', 'official' ], array_keys( $answer ), 'so does proposing' );
check_same( actor( 'site_admin', SITE_ADMIN ), $fake->calls_of( 'create' )[1][3] ?? null, 'as site_admin' );
$fake->person( '80', 'Una Asked' );
$fake->records['contact:80']['admin_only'] = true;
( new IARF_Group_Contacts_Sharing_Service() )->steward_add( G, [ 'type' => 'contact', 'external_id' => '80' ], 'request', $steward );
$requests = response_data( admin_route( 'can_read_official', 'list_requests', 'GET' ) );
check_same( [ 'Una Asked', [ 'id' => G, 'name' => 'Peace' ], [ 'id' => STEWARD, 'name' => 'Stella Steward' ] ], [ $requests[0]['display_name'] ?? null, $requests[0]['group'] ?? null, $requests[0]['requested_by'] ?? null ], 'the requests route lists it' );
$decided = response_data( admin_route( 'can_change_official', 'decide_request', 'POST', [ 'group_id' => G, 'sharing_id' => $requests[0]['id'] ], [ 'decision' => 'approve' ] ) );
check_same( [ 'include', true ], [ sharing_of( 'contact', '80' )['mode'], isset( $decided['official'], $decided['sharing'] ) ], 'and the decision route approves it, answered with the admin view' );
update_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION, '0' );
as_user( SITE_ADMIN, 'agent' );
foreach ( [ 'link_record' => [ 'contact_id' => $new_id ], 'propose_record' => [ 'contact_id' => $new_id ], 'decide_request' => [ 'sharing_id' => 1 ] ] as $handler => $params ) {
    check_error( admin_route( 'can_change_official', $handler, 'POST', [ 'group_id' => G ] + $params, [] ), 'contacts_site_routes_app_only', "{$handler} is refused to an agent unless the site allows it" );
}
check_same( 200, status_of( admin_route( 'can_read_official', 'list_requests', 'GET' ) ), 'an agent may read the requests' );
update_option( IARF_Group_Contacts_Settings::AGENTS_SITE_ROUTES_OPTION, '1' );
$agent_own = contacts_record( G, 'Ag Own' );
$fake->person( '90', 'Ag Official' );
$answer = response_data( admin_route( 'can_change_official', 'link_record', 'POST', [ 'group_id' => G, 'contact_id' => $agent_own ], [ 'type' => 'contact', 'external_id' => '90' ] ) );
check_same( [ 'linked', 'agent' ], [ $answer['official']['status'] ?? null, change_rows( 'linked' )[ count( change_rows( 'linked' ) ) - 1 ]['via'] ?? null ], 'with the switch on, the agent links, logged as the agent\'s' );
clean( $fake, 'the routes' );
as_user( SITE_ADMIN );

preg_match_all( '/^.*PHP (?:Warning|Notice|Deprecated|Fatal).*$/m', (string) file_get_contents( $error_log ), $raised );
check_same( [], $raised[0], 'PHP raised no warning or notice' );
@unlink( $error_log );
finish( 'group_contacts_stewards_test' );
