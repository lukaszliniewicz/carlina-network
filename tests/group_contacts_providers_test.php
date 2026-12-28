<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Official groups and their provider (contract version 1): the registry, the
 * call wrapper that checks every answer, schema version 3, change events,
 * the reconcile that keeps an official group's mirrors in step, erasures,
 * the two filters a provider reads, and the purges.
 *
 * The provider is a fake that answers exactly the contract's shapes and
 * records every call, so these tests also hold the Network to the calls the
 * real provider's adapter expects: string ids, at most 100 refs, the
 * system actor, and never inside a transaction.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/fixtures/group_contacts_fake_provider.php';

$contacts_inc = __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts';
foreach ( [ 'provider-calls', 'official-store', 'mirror-writer', 'reconcile', 'provider-events', 'provider-reads', 'records-service', 'lifecycle' ] as $contacts_file ) {
    require_once "{$contacts_inc}/class-group-contacts-{$contacts_file}.php";
}

const G = 5;
const H = 6;
const K = 8;
const ADMIN = 1;
const MEMBER = 3;
const MODERATOR = 9;
const OUTSIDER = 10;
const CRON = IARF_Group_Contacts_Reconcile::CRON_HOOK;

$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-providers-log' );
ini_set( 'error_log', $error_log );

/** Log lines written since the last call. @return string[] */
function logged(): array {
    global $error_log;
    $lines = array_values( array_filter( explode( "\n", (string) file_get_contents( $error_log ) ) ) );
    file_put_contents( $error_log, '' );
    return $lines;
}

/** A fresh site with the fake provider registered through the action, as a provider plugin would. */
function provider_world( ?Group_Contacts_Fake_Provider $fake = null ): Group_Contacts_Fake_Provider {
    contacts_world();
    IARF_Group_Contacts_Providers::reset_for_tests();
    IARF_Group_Contacts_Provider_Events::reset_for_tests();
    IARF_Group_Contacts_Official_Store::forget();
    $fake = $fake ?? new Group_Contacts_Fake_Provider( 'fake' );
    add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) use ( $fake ) {
        $GLOBALS['registered_with'][] = [ $registry, $version ];
        if ( 1 !== $version ) return;
        $registry::register( $fake );
    }, 10, 2 );
    IARF_Group_Contacts_Provider_Events::register_hooks();
    IARF_Group_Contacts_Provider_Reads::register_hooks();
    do_action( 'plugins_loaded' );
    $fake->scope_list = [
        '7' => [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ],
        '8' => [ 'id' => '8', 'label' => 'Peacebuilding', 'description' => 'Peace work' ],
    ];
    return $fake;
}

/** Make a group official for a provider, with these scopes, owed nothing yet. */
function make_official( int $group_id, array $scopes, string $provider = 'fake' ): void {
    global $wpdb;
    $now = IARF_Group_Contacts_Store::now();
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'official' ), [
        'group_id'     => $group_id,
        'provider'     => $provider,
        'scopes'       => json_encode( $scopes ),
        'scope_labels' => '{}',
        'revision'     => 1,
        'official_by'  => ADMIN,
        'official_at'  => $now,
        'updated_by'   => ADMIN,
        'updated_at'   => $now,
    ] );
    IARF_Group_Contacts_Official_Store::forget( $group_id );
}

function share( int $group_id, string $mode, string $type, string $id, string $provider = 'fake' ): void {
    global $wpdb;
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'sharing' ), [
        'group_id' => $group_id, 'provider' => $provider, 'external_type' => $type, 'external_id' => $id,
        'mode' => $mode, 'created_by' => ADMIN, 'created_at' => IARF_Group_Contacts_Store::now(),
    ] );
}

function unshare( int $group_id, string $type, string $id ): void {
    global $wpdb;
    $wpdb->delete( IARF_Group_Contacts_Schema::table( 'sharing' ), [ 'group_id' => $group_id, 'external_type' => $type, 'external_id' => $id ] );
}

function link_of( int $group_id, string $key ): ?array {
    return IARF_Group_Contacts_Official_Store::links( $group_id, 'fake' )[ $key ] ?? null;
}

function mirror_of( int $group_id, string $key ): int {
    return (int) ( link_of( $group_id, $key )['contact_id'] ?? 0 );
}

function contact( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
    return is_array( $row ) ? $row : null;
}

/** @return list<array{0:string,1:string,2:int}> Address, label, primary. */
function emails_of( int $contact_id ): array {
    global $wpdb;
    $rows = $wpdb->get_results( 'SELECT email, label, is_primary FROM ' . IARF_Group_Contacts_Schema::table( 'emails' ) . ' WHERE contact_id = ' . $contact_id . ' ORDER BY is_primary DESC, id ASC', ARRAY_A );
    return array_map( static fn( $row ) => [ $row['email'], $row['label'], (int) $row['is_primary'] ], $rows );
}

/** @return int[] */
function labels_of( int $contact_id ): array {
    global $wpdb;
    $ids = array_map( 'intval', $wpdb->get_col( 'SELECT label_id FROM ' . IARF_Group_Contacts_Schema::table( 'label_map' ) . ' WHERE contact_id = ' . $contact_id ) );
    sort( $ids );
    return $ids;
}

/** @return list<array<string,mixed>> Provider-owned affiliations of a person. */
function provider_affiliations( int $person_id ): array {
    global $wpdb;
    return $wpdb->get_results( 'SELECT organisation_id, role_title, is_current, source FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . ' WHERE person_id = ' . $person_id . " AND source = 'provider'", ARRAY_A );
}

/** @return list<array<string,mixed>> Change rows of a group with this action. */
function changes( int $group_id, string $action ): array {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' WHERE group_id = %d AND action = %s ORDER BY id ASC', $group_id, $action ), ARRAY_A );
}

function official( int $group_id ): array {
    return (array) IARF_Group_Contacts_Official_Store::get( $group_id );
}

function set_due( int $group_id, ?string $due_at ): void {
    global $wpdb;
    $wpdb->update( IARF_Group_Contacts_Schema::table( 'official' ), [ 'due_at' => $due_at ], [ 'group_id' => $group_id ] );
}

function provider_calls( Group_Contacts_Fake_Provider $fake ): array {
    return array_values( array_map( static fn( $call ) => $call['method'], $fake->calls ) );
}

function seconds_from_now( ?string $stored ): int {
    return null === $stored ? PHP_INT_MIN : strtotime( $stored . ' UTC' ) - time();
}

/** Every id in a list of refs is a string, as the contract requires on both sides. */
function refs_are_strings( array $refs ): bool {
    foreach ( $refs as $ref ) {
        if ( ! is_string( $ref['type'] ?? null ) || ! is_string( $ref['id'] ?? null ) ) return false;
    }
    return true;
}

// =========================================================================
// The registry
// =========================================================================

contacts_world();
IARF_Group_Contacts_Providers::reset_for_tests();
$GLOBALS['registered_with'] = [];
$early = new Group_Contacts_Fake_Provider( 'fake' );
add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) use ( $early ) {
    $GLOBALS['registered_with'][] = [ $registry, $version ];
    if ( 1 === $version ) $registry::register( $early );
}, 10, 2 );
check_same( [], IARF_Group_Contacts_Providers::all(), 'before plugins_loaded the registry is empty' );
check_same( null, IARF_Group_Contacts_Providers::get( 'fake' ), 'and finds nothing' );
check_same( [], $GLOBALS['registered_with'], 'and does not fire the registration action' );
do_action( 'plugins_loaded' );
check_same( [ 'fake' => $early ], IARF_Group_Contacts_Providers::all(), 'after plugins_loaded the registry fills itself through the action' );
check_same( [ [ 'IARF_Group_Contacts_Providers', 1 ] ], $GLOBALS['registered_with'], 'the action passes the registry class and the contract version' );
check_same( $early, IARF_Group_Contacts_Providers::get( 'fake' ), 'a provider is found by its key' );
IARF_Group_Contacts_Providers::all();
check_same( 1, count( $GLOBALS['registered_with'] ), 'the registry is filled once per request' );

check_same( false, IARF_Group_Contacts_Providers::register( new Group_Contacts_Fake_Provider( 'fake' ) ), 'a key already taken is refused' );
check_same( false, IARF_Group_Contacts_Providers::register( new Group_Contacts_Fake_Provider( 'Bad-Key' ) ), 'a key outside [a-z0-9_] is refused' );
check_same( false, IARF_Group_Contacts_Providers::register( new Group_Contacts_Fake_Provider( str_repeat( 'k', 41 ) ) ), 'a key longer than 40 characters is refused' );
check_same( false, IARF_Group_Contacts_Providers::register( new Group_Contacts_Fake_Provider( '' ) ), 'an empty key is refused' );
check_same( true, IARF_Group_Contacts_Providers::register( new Group_Contacts_Fake_Provider( 'second_crm' ) ), 'a second provider with its own key registers' );
$throwing = new Group_Contacts_Fake_Provider( 'throws' );
$throwing->key_fault = new RuntimeException( 'broken' );
logged();
check_same( false, IARF_Group_Contacts_Providers::register( $throwing ), 'a provider that throws for its key is not registered' );
IARF_Group_Contacts_Providers::register( $throwing );
check_same( 1, count( logged() ), 'and is logged once' );

// A provider that throws while registering is skipped; the others stay.
contacts_world();
IARF_Group_Contacts_Providers::reset_for_tests();
$first = new Group_Contacts_Fake_Provider( 'first' );
add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static fn( $registry ) => $registry::register( $first ), 10, 2 );
add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function () { throw new LogicException( 'adapter failed' ); }, 20, 2 );
do_action( 'plugins_loaded' );
logged();
check_same( [ 'first' ], array_keys( IARF_Group_Contacts_Providers::all() ), 'a provider that throws while registering is skipped and the registry keeps the others' );
check_same( 1, count( logged() ), 'the failure is logged' );
check_same( [ 'first' ], array_keys( IARF_Group_Contacts_Providers::all() ), 'and the action is not fired again' );

// A provider written for another contract version registers nothing.
contacts_world();
IARF_Group_Contacts_Providers::reset_for_tests();
add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) {
    if ( 2 === $version ) $registry::register( new Group_Contacts_Fake_Provider( 'future' ) );
}, 10, 2 );
do_action( 'plugins_loaded' );
check_same( [], IARF_Group_Contacts_Providers::all(), 'a provider for another contract version registers nothing' );

// =========================================================================
// The call wrapper
// =========================================================================

$fake = provider_world();
$fake->person( '42', 'Ada Example', [ 'emails' => [ 'ada@example.org' ], 'organisation' => [ 'type' => 'entity', 'id' => '9', 'role_title' => 'Programme officer' ] ], [ '7' ] );
$fake->organisation( '9', 'Example Foundation', [], [ '7' ] );
$fake->person( '43', 'Brought Person', [] );
$fake->brings['entity:9'] = [ 'contact:43' ];

$scopes = IARF_Group_Contacts_Provider_Calls::scopes( $fake );
check_same( [ [ 'id' => '8', 'label' => 'Peacebuilding', 'description' => 'Peace work' ], [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ] ], $scopes, 'scopes come back in the contract shape' );
$index = IARF_Group_Contacts_Provider_Calls::index( $fake, [ '7', '99' ], [ [ 'type' => 'contact', 'id' => '44' ] ] );
check_same( [ 'items', 'unknown_scopes', 'missing' ], array_keys( $index ), 'an index answer keeps its three lists' );
check_same( [ '99' ], $index['unknown_scopes'], 'an unknown scope is reported' );
check_same( [ [ 'type' => 'contact', 'id' => '44' ] ], $index['missing'], 'a missing ref is reported' );
check_same( [ 'type' => 'contact', 'id' => '43', 'revision' => 1, 'scopes' => [ '7' ], 'via' => [ 'type' => 'entity', 'id' => '9' ] ], $index['items'][1] ?? null, 'a record an organisation brings carries via' );
$records = IARF_Group_Contacts_Provider_Calls::records( $fake, [ [ 'type' => 'contact', 'id' => '42' ], [ 'type' => 'contact', 'id' => '44' ] ], [ 'role' => 'system', 'user_id' => 0 ] );
check_same( [ 'contact:42' ], array_keys( $records['items'] ), 'records are keyed type:id' );
check_same( 'Ada Example', $records['items']['contact:42']['fields']['display_name'] ?? null, 'with their fields' );
check_same( [ [ 'type' => 'contact', 'id' => '44' ] ], $records['missing'], 'and the missing refs' );
check_same( [ 'name' => 'Fake records', 'badge' => 'Fake record' ], IARF_Group_Contacts_Provider_Calls::labels( $fake ), 'the provider names itself' );

$asked = [ [ 'type' => 'contact', 'id' => '42' ] ];
$system = [ 'role' => 'system', 'user_id' => 0 ];
$malformed = [
    'a missing key'             => static function ( $answer ) { unset( $answer['missing'] ); return $answer; },
    'an int id'                 => static function ( $answer ) { $answer['items'][0]['id'] = 42; return $answer; },
    'a fourth email'            => static function ( $answer ) { $answer['items'][0]['fields']['emails'] = [ 'a@example.org', 'b@example.org', 'c@example.org', 'd@example.org' ]; return $answer; },
    'an unknown kind'           => static function ( $answer ) { $answer['items'][0]['kind'] = 'company'; return $answer; },
    'an item for a ref not asked' => static function ( $answer ) { $answer['items'][0]['id'] = '43'; return $answer; },
    'a field missing'           => static function ( $answer ) { unset( $answer['items'][0]['fields']['country'] ); return $answer; },
    'a negative revision'       => static function ( $answer ) { $answer['items'][0]['revision'] = -1; return $answer; },
    'a revision as a string'    => static function ( $answer ) { $answer['items'][0]['revision'] = '5'; return $answer; },
    'admin_only not a boolean'  => static function ( $answer ) { $answer['items'][0]['admin_only'] = 0; return $answer; },
    'a name of 256 characters'  => static function ( $answer ) { $answer['items'][0]['fields']['display_name'] = str_repeat( 'n', 256 ); return $answer; },
    'an empty name'             => static function ( $answer ) { $answer['items'][0]['fields']['display_name'] = ' '; return $answer; },
    'an invalid address'        => static function ( $answer ) { $answer['items'][0]['fields']['emails'] = [ 'not an address' ]; return $answer; },
    'a website not http'        => static function ( $answer ) { $answer['items'][0]['fields']['website'] = 'javascript:alert(1)'; return $answer; },
    'a bad verified month'      => static function ( $answer ) { $answer['items'][0]['fields']['verified_month'] = '2026-13'; return $answer; },
    'a parent on a person'      => static function ( $answer ) { $answer['items'][0]['fields']['parent'] = [ 'type' => 'entity', 'id' => '9' ]; return $answer; },
    'an organisation id as int' => static function ( $answer ) { $answer['items'][0]['fields']['organisation']['id'] = 9; return $answer; },
    'eleven phones'             => static function ( $answer ) { $answer['items'][0]['fields']['phones'] = array_fill( 0, 11, [ 'number' => '+44 1', 'label' => '' ] ); return $answer; },
    'not an object'             => static fn( $answer ) => [ 'items' => 'none', 'missing' => [] ],
];
logged();
$all_lines = [];
foreach ( $malformed as $what => $fault ) {
    $fake->faults['records'] = $fault;
    check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, $asked, $system ), 'provider_unavailable', "records() with {$what} is refused" );
    $lines = logged();
    // The same fault is logged once a request; a new one gets its line.
    check( count( $lines ) <= 1, "with at most one log line ({$what})" );
    $all_lines = array_merge( $all_lines, $lines );
}
check( str_contains( $all_lines[0] ?? '', 'provider fake records() was refused: the answer has no missing list' ), 'a log line names the provider, the method and the first fault' );
check( str_contains( implode( "\n", $all_lines ), 'items[0].fields.emails is not a list of at most 3' ), 'a fourth email is named as such' );
check( ! str_contains( implode( "\n", $all_lines ), '@example.org' ), 'and no line carries a value from the record' );
$fake->faults['records'] = new RuntimeException( 'database gone' );
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, $asked, $system ), 'provider_unavailable', 'a thrown exception is provider_unavailable' );
$fake->faults['records'] = new WP_Error( 'locked', 'Could not lock.' );
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, $asked, $system ), 'provider_unavailable', 'any WP_Error is provider_unavailable' );
unset( $fake->faults['records'] );
logged();

$index_faults = [
    'a missing list'           => static function ( $answer ) { unset( $answer['unknown_scopes'] ); return $answer; },
    'an int id'                => static function ( $answer ) { $answer['items'][0]['id'] = 42; return $answer; },
    'a scope not asked'        => static function ( $answer ) { $answer['items'][0]['scopes'] = [ '8' ]; return $answer; },
    'a record held for nothing' => static function ( $answer ) { $answer['items'][] = [ 'type' => 'contact', 'id' => '77', 'revision' => 1, 'scopes' => [], 'via' => null ]; return $answer; },
    'a repeated record'        => static function ( $answer ) { $answer['items'][] = $answer['items'][0]; return $answer; },
    'no via key'               => static function ( $answer ) { unset( $answer['items'][0]['via'] ); return $answer; },
    'a missing ref not asked'  => static function ( $answer ) { $answer['missing'][] = [ 'type' => 'contact', 'id' => '1' ]; return $answer; },
];
foreach ( $index_faults as $what => $fault ) {
    $fake->faults['index'] = $fault;
    check_error( IARF_Group_Contacts_Provider_Calls::index( $fake, [ '7' ], [] ), 'provider_unavailable', "index() with {$what} is refused" );
}
$fake->faults['index'] = new RuntimeException( 'gone' );
check_error( IARF_Group_Contacts_Provider_Calls::index( $fake, [ '7' ], [] ), 'provider_unavailable', 'index() that throws is refused' );
unset( $fake->faults['index'] );
$fake->faults['scopes'] = static fn( $answer ) => [ [ 'id' => 7, 'label' => 'x', 'description' => '' ] ];
check_error( IARF_Group_Contacts_Provider_Calls::scopes( $fake ), 'provider_unavailable', 'scopes() with an int id is refused' );
unset( $fake->faults['scopes'] );
$fake->faults['labels'] = static fn( $answer ) => [ 'name' => '' ];
check_same( [ 'name' => 'Official records', 'badge' => 'Official record' ], IARF_Group_Contacts_Provider_Calls::labels( $fake ), 'labels() never fails: the Network names a provider that does not' );
unset( $fake->faults['labels'] );
logged();

// The Network's own arguments are checked before anything is sent.
$fake->calls = [];
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, [ [ 'type' => 'contact', 'id' => 42 ] ], $system ), 'provider_invalid_request', 'an int id is never sent' );
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, [], $system ), 'provider_invalid_request', 'nor an empty records() call' );
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, $asked, [ 'role' => 'system', 'user_id' => 3 ] ), 'provider_invalid_request', 'nor a system actor with a user' );
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, $asked, [ 'role' => 'member', 'user_id' => 3 ] ), 'provider_invalid_request', 'nor an actor role outside the contract' );
check_error( IARF_Group_Contacts_Provider_Calls::index( $fake, [ 7 ], [] ), 'provider_invalid_request', 'nor an int scope id' );
check_error( IARF_Group_Contacts_Provider_Calls::index( $fake, [], [ [ 'type' => 'Contact', 'id' => '1' ] ] ), 'provider_invalid_request', 'nor a type outside the pattern' );
check_same( [], $fake->calls, 'the provider received none of those calls' );
logged();

// Chunks of 100.
for ( $n = 1000; $n < 1250; $n++ ) $fake->person( (string) $n, 'Person ' . $n );
$many = [];
for ( $n = 1000; $n < 1250; $n++ ) $many[] = [ 'type' => 'contact', 'id' => (string) $n ];
$fake->calls = [];
$chunked = IARF_Group_Contacts_Provider_Calls::records( $fake, $many, $system );
check_same( [ 100, 100, 50 ], array_map( static fn( $args ) => count( $args[0] ), $fake->calls_of( 'records' ) ), 'records() asks 100 at a time' );
check_same( 250, count( $chunked['items'] ), 'and answers for all of them' );
$bad_third = 0;
$fake->faults['records'] = static function ( $answer ) use ( &$bad_third ) {
    if ( 3 === ++$bad_third ) $answer['items'][0]['kind'] = 'company';
    return $answer;
};
check_error( IARF_Group_Contacts_Provider_Calls::records( $fake, $many, $system ), 'provider_unavailable', 'one malformed chunk refuses the whole answer' );
unset( $fake->faults['records'] );
logged();

// The harness notices a call made inside a transaction, so the checks below that none was mean something.
$fake->in_transaction = [];
IARF_Group_Contacts_Store::transaction( static fn() => IARF_Group_Contacts_Provider_Calls::scopes( $fake ) );
check_same( [ 'scopes' ], $fake->in_transaction, 'the fake provider notices a call inside a transaction' );
$fake->in_transaction = [];

// =========================================================================
// Schema version 3
// =========================================================================

$db = contacts_world();
check_same( IARF_Group_Contacts_Schema::DB_VERSION, get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'a fresh install is at the current version' );
check_same( true, IARF_Group_Contacts_Schema::is_current(), 'and current' );
check_same( [], IARF_Group_Contacts_Schema::missing(), 'with nothing missing' );
foreach ( [ 'external_links', 'sharing', 'official', 'erasures' ] as $name ) {
    check( IARF_Group_Contacts_Schema::has_table( $name ), "the {$name} table exists" );
}
check( in_array( 'source', $db->columns( IARF_Group_Contacts_Schema::table( 'affiliations' ) ), true ), 'affiliations have a source' );
check( in_array( 'owned', $db->columns( IARF_Group_Contacts_Schema::table( 'external_links' ) ), true ), 'links say which fields the provider owns' );
$display_type = $db->get_row( $db->prepare( 'SHOW COLUMNS FROM %i LIKE %s', IARF_Group_Contacts_Schema::table( 'contacts' ), 'display_name' ), ARRAY_A );
check_same( 'varchar(255)', $display_type['Type'] ?? null, 'a name holds 255 characters' );

// An installation at version 2: the four tables absent, the name at 190, no source.
$definitions = ( new ReflectionMethod( 'IARF_Group_Contacts_Schema', 'definitions' ) )->invoke( null );
foreach ( [ 'external_links', 'sharing', 'official', 'erasures' ] as $name ) {
    $db->pdo->exec( 'DROP TABLE ' . IARF_Group_Contacts_Schema::table( $name ) );
}
$db->schema( 'CREATE TABLE ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . " (\n" . str_replace( 'display_name varchar(255)', 'display_name varchar(190)', $definitions['contacts'] ) . "\n) ;" );
$db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . ' DROP COLUMN source' );
contacts_group( G );
$v2_org = contacts_record( G, 'Kept Org', [ 'kind' => 'organisation', 'notes' => 'own notes' ] );
$v2_person = contacts_record( G, 'Kept Person' );
$db->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $v2_person, 'organisation_id' => $v2_org, 'role_title' => 'Chair', 'is_current' => 1, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '2' );
$contacts_table = IARF_Group_Contacts_Schema::table( 'contacts' );
check_same( false, IARF_Group_Contacts_Schema::is_current(), 'version 2 is not current' );
check_same( [
    IARF_Group_Contacts_Schema::table( 'external_links' ),
    IARF_Group_Contacts_Schema::table( 'sharing' ),
    IARF_Group_Contacts_Schema::table( 'official' ),
    IARF_Group_Contacts_Schema::table( 'erasures' ),
    IARF_Group_Contacts_Schema::table( 'affiliations' ) . '.source',
    $contacts_table . '.display_name (varchar(255))',
], IARF_Group_Contacts_Schema::missing(), 'missing() names each table, the column and the narrow name' );
$db->fail_schema = IARF_Group_Contacts_Schema::table( 'external_links' );
logged();
IARF_Group_Contacts_Schema::maybe_install();
check_same( '2', get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'an upgrade that could not create a table stays at version 2' );
check_same( false, IARF_Group_Contacts_Schema::is_current(), 'and is not current' );
check_same( [ IARF_Group_Contacts_Schema::table( 'external_links' ) ], IARF_Group_Contacts_Schema::missing(), 'naming only what is still missing' );
check_same( false, IARF_Group_Contacts_Settings::available( G ), 'contacts stay closed meanwhile' );
check_same( 1, count( logged() ), 'and the operator is told once' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( IARF_Group_Contacts_Schema::DB_VERSION, get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'the next request completes the upgrade to the current version' );
check_same( [], IARF_Group_Contacts_Schema::missing(), 'with nothing missing' );
check_same( 'varchar(255)', strtolower( (string) ( $db->get_row( $db->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $contacts_table, 'display_name' ), ARRAY_A )['Type'] ?? '' ) ), 'the name is widened to 255' );
check_same( [ 'Kept Org', 'own notes' ], [ contact( $v2_org )['display_name'] ?? null, contact( $v2_org )['notes'] ?? null ], 'records keep their values through the upgrade' );
check_same( [ [ 'organisation_id' => (string) $v2_org, 'role_title' => 'Chair', 'is_current' => '1', 'source' => '' ] ], $db->get_results( 'SELECT organisation_id, role_title, is_current, source FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ), ARRAY_A ), "an existing affiliation is the group's own" );
// A links table from an earlier build of this version, without `owned`.
$db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . ' DROP COLUMN owned' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '2' );
check_same( [ IARF_Group_Contacts_Schema::table( 'external_links' ) . '.owned' ], IARF_Group_Contacts_Schema::missing(), 'a links table without `owned` is not current' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( IARF_Group_Contacts_Schema::DB_VERSION, get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'and the column is added' );
logged();

// Names of 255 characters through the records service; sort names stay at 190.
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
$long_name = str_repeat( 'N', 255 );
$created = ( new IARF_Group_Contacts_Records_Service() )->create( contacts_policy( G, ADMIN ), [ 'display_name' => $long_name ] );
check_same( [ $long_name, 190 ], [ $created['record']['display_name'] ?? null, strlen( (string) ( $created['record']['sort_name'] ?? '' ) ) ], 'a name of 255 characters is accepted, its sort name cut to 190' );
check_error( ( new IARF_Group_Contacts_Records_Service() )->create( contacts_policy( G, ADMIN ), [ 'display_name' => $long_name . 'N' ] ), 'contacts_invalid', 'a name of 256 characters is refused' );
$with_org = ( new IARF_Group_Contacts_Records_Service() )->create( contacts_policy( G, ADMIN ), [ 'display_name' => 'Joiner', 'new_organisation' => [ 'display_name' => $long_name ] ] );
check_same( 190, strlen( (string) ( contact( (int) ( $with_org['organisation_id'] ?? 0 ) )['sort_name'] ?? '' ) ), 'a new organisation of 255 characters gets a sort name of 190' );

// =========================================================================
// Events
// =========================================================================

// A provider like the real adapter hooks its own event forwarder only from its
// registration callback. A request that only edits the provider's records never asks the
// registry, so the Network fills it at init; otherwise the event fires with nobody listening.
$adapter = provider_world();
contacts_group( G );
make_official( G, [ '7' ] );
IARF_Group_Contacts_Providers::reset_for_tests();
IARF_Group_Contacts_Provider_Events::reset_for_tests();
$GLOBALS['adapter_forwards'] = 0;
add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) {
    if ( 1 !== $version ) return;
    add_action( 'fake_record_changed', static function ( $type, $id, $kind ) {
        $GLOBALS['adapter_forwards']++;
        do_action( 'iarf_group_contacts_provider_changed', 'fake', $type, (string) $id, $kind );
    }, 10, 3 );
}, 20, 2 );
check_same( null, official( G )['due_at'], 'an official group starts with nothing owed' );
do_action( 'fake_record_changed', 'contact', 42, 'changed' );
check_same( [ 0, null ], [ $GLOBALS['adapter_forwards'], official( G )['due_at'] ], 'before the registry is filled the provider has no forwarder: the event reaches nobody' );
IARF_Group_Contacts_Providers::register_hooks();
do_action( 'init' );
do_action( 'fake_record_changed', 'contact', 42, 'changed' );
check_same( 1, $GLOBALS['adapter_forwards'], 'from init the registry is filled and the provider has hooked its forwarder' );
check( null !== official( G )['due_at'], 'so a change made in a request that never asked the registry marks the group due' );

$fake = provider_world();
$db = $GLOBALS['wpdb'];
foreach ( [ G, H, K ] as $group_id ) contacts_group( $group_id );
make_official( G, [ '7' ] );
make_official( H, [ '8' ] );
make_official( K, [ '7' ], 'other_crm' );
$fake->calls = [];
$official_table = IARF_Group_Contacts_Schema::table( 'official' );
$marks = static fn() => count( array_filter( $db->statements, static fn( $sql ) => str_starts_with( $sql, 'UPDATE "' . $official_table . '" SET due_at' ) ) );

do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'changed' );
check( null !== official( G )['due_at'] && null !== official( H )['due_at'], "a string-id event marks the provider's groups due" );
check_same( null, official( K )['due_at'], "but not another provider's" );
check_same( 1, $marks(), 'with one update' );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'entity', '9', 'deleted' );
check_same( 2, $marks(), 'each change asks for the mark, and a group already due is left alone' );
check_same( [], provider_calls( $fake ), 'the listener never calls the provider' );

// A run that claims the groups in the middle of a request leaves a later change in that request owed again.
IARF_Group_Contacts_Official_Store::claim( G );
check_same( null, official( G )['due_at'], 'a run that claims the group clears its mark' );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'changed' );
check( null !== official( G )['due_at'], 'a change after that claim, in the same request, marks the group due again' );

IARF_Group_Contacts_Provider_Events::reset_for_tests();
set_due( G, null );
set_due( H, null );
foreach ( [
    'an int id'                => [ 'fake', 'contact', 42, 'changed' ],
    'an unregistered provider' => [ 'nobody', 'contact', '42', 'changed' ],
    'an unknown kind'          => [ 'fake', 'contact', '42', 'updated' ],
    'a type outside the pattern' => [ 'fake', 'Contact', '42', 'changed' ],
    'an id outside the pattern'  => [ 'fake', 'contact', '4 2', 'changed' ],
    'missing arguments'        => [ 'fake', 'contact' ],
] as $what => $args ) {
    do_action( 'iarf_group_contacts_provider_changed', ...$args );
    check_same( [ null, null ], [ official( G )['due_at'], official( H )['due_at'] ], "an event with {$what} does nothing" );
}
check_same( [ true, false ], [ IARF_Group_Contacts_Official_Store::mark_due( G ), IARF_Group_Contacts_Official_Store::mark_due( 77 ) ], 'mark_due() owes an official group a run, and answers false for another' );
$due_once = official( G )['due_at'];
$db->update( $official_table, [ 'due_at' => '2026-01-01 00:00:00' ], [ 'group_id' => G ] );
IARF_Group_Contacts_Official_Store::mark_due( G );
check_same( '2026-01-01 00:00:00', official( G )['due_at'], 'and keeps a run owed from earlier' );
check( null !== $due_once, 'mark_due() writes the time' );
set_due( G, null );
$before_end = count( $db->statements );
IARF_Group_Contacts_Provider_Events::run_after_response();
check_same( $before_end, count( $db->statements ), 'with no work owed the end of the request does nothing' );

update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '2' );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'changed' );
check_same( null, official( G )['due_at'], 'an event while the schema is not current does nothing' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, IARF_Group_Contacts_Schema::DB_VERSION );

do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'erased' );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'erased' );
check_same( 1, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ), "provider = 'fake' AND external_type = 'contact' AND external_id = '42'" ), 'an erased record is queued once' );
check( null !== official( G )['due_at'], 'and the groups are marked due' );
logged();
set_due( G, null );
$db->fail_sql = 'INSERT IGNORE INTO "' . IARF_Group_Contacts_Schema::table( 'erasures' ) . '"';
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '43', 'erased' );
$queue_log = array_map( static fn( $line ) => (string) preg_replace( '/^\[[^\]]*\]\s*/', '', $line ), logged() );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ), "external_id = '43'" ), 'an erasure the database refuses leaves no row' );
check_same( [ 'iarf-network: group contacts: an erasure from provider fake (type contact) could not be queued.' ], $queue_log, 'and is logged once, with the provider and type and never the id' );
check( null !== official( G )['due_at'], 'the groups are still marked due' );

// The end of the request with a transaction left open: nothing runs, cron is scheduled.
$fake->calls = [];
$db->in_transaction = 1;
IARF_Group_Contacts_Provider_Events::run_after_response();
check_same( [], provider_calls( $fake ), 'with a transaction open at the end of the request, nothing calls the provider' );
check_same( 1, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ) ), 'nor processes an erasure' );
check( isset( $GLOBALS['fixture_schedule'][ CRON ] ) && abs( $GLOBALS['fixture_schedule'][ CRON ] - ( time() + 30 ) ) <= 2, 'and the cron job is scheduled in 30 seconds' );
// A server that cannot say whether a transaction is open is treated as one that is.
unset( $GLOBALS['fixture_schedule'][ CRON ] );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'changed' );
$db->in_transaction = false;
IARF_Group_Contacts_Provider_Events::run_after_response();
check_same( [], provider_calls( $fake ), 'when @@in_transaction fails, nothing calls the provider either' );
check( isset( $GLOBALS['fixture_schedule'][ CRON ] ), 'and cron takes the work' );
$db->in_transaction = null;

// The end of the request when it is safe: a few erasures and one group.
unset( $GLOBALS['fixture_schedule'][ CRON ] );
set_due( G, gmdate( 'Y-m-d H:i:s', time() - 60 ) );
set_due( H, IARF_Group_Contacts_Store::now() );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '42', 'changed' );
IARF_Group_Contacts_Provider_Events::run_after_response();
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ) ), 'safe at the end of the request, the erasure is processed' );
check_same( [ 'scopes', 'index' ], provider_calls( $fake ), 'and one group is reconciled' );
check_same( [ 'ok', '' ], [ official( G )['status'], official( H )['status'] ], 'the one owed longest' );
check( isset( $GLOBALS['fixture_schedule'][ CRON ] ), 'and cron is scheduled for the group still owed' );
check_same( [], $fake->in_transaction, 'the provider was never called inside a transaction' );

// The batch an event leaves waits for the response: it is collected, and runs once the response has gone.
IARF_After_Response::$queue = [];
IARF_After_Response::$available = true;
set_due( G, gmdate( 'Y-m-d H:i:s', time() - 60 ) );
set_due( H, IARF_Group_Contacts_Store::now() );
$fake->calls = [];
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '51', 'erased' );
check_same( 1, count( IARF_After_Response::$queue ), 'an event collects its batch for the run after the response' );
check_same( [], provider_calls( $fake ), 'and reconciles nothing in the request' );
check_same( 1, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ), "external_id = '51'" ), 'the erasure waits for that run' );
iarf_after_response_flush();
check_same( [], IARF_After_Response::$queue, 'the run after the response empties the batch' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ), "external_id = '51'" ), 'which processes the erasure' );
check_same( [ 'scopes', 'index' ], provider_calls( $fake ), 'and reconciles the group owed longest' );
IARF_After_Response::$available = false;
unset( $GLOBALS['fixture_schedule'][ CRON ] );
$fake->calls = [];
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '52', 'erased' );
check_same( [], IARF_After_Response::$queue, 'where the response cannot be finished, nothing is collected' );
check( isset( $GLOBALS['fixture_schedule'][ CRON ] ), 'and cron is scheduled at once' );
check_same( [], provider_calls( $fake ), 'with no provider call in the request' );
check_same( 1, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ), "external_id = '52'" ), 'and the erasure waits for cron' );
IARF_After_Response::$available = null;
IARF_After_Response::$queue = [];

// Cron: erasures, then due groups, then again while anything is owed.
$fake->calls = [];
unset( $GLOBALS['fixture_schedule'][ CRON ] );
IARF_Group_Contacts_Reconcile::cron();
check_same( 'ok', official( H )['status'], 'cron reconciles the groups that are due' );
check_same( false, isset( $GLOBALS['fixture_schedule'][ CRON ] ), 'and does not reschedule itself when nothing is owed' );
set_due( H, IARF_Group_Contacts_Store::now() );
$fake->faults['index'] = new WP_Error( 'down', 'Down.' );
IARF_Group_Contacts_Reconcile::cron();
check( isset( $GLOBALS['fixture_schedule'][ CRON ] ) && $GLOBALS['fixture_schedule'][ CRON ] >= time() + 59, 'after a provider error it comes back when the group is owed again' );
unset( $fake->faults['index'] );
logged();

// A run set for later does not hold back a group owed now.
foreach ( [ G, H, K ] as $group_id ) set_due( $group_id, null );
wp_clear_scheduled_hook( CRON );
wp_schedule_single_event( time() + 3600, CRON );
set_due( H, IARF_Group_Contacts_Store::now() );
IARF_Group_Contacts_Reconcile::schedule( 30 );
check( abs( $GLOBALS['fixture_schedule'][ CRON ] - ( time() + 30 ) ) <= 2, 'a run set for an hour later is moved up to 30 seconds when a group is owed now' );
check_same( 1, count( $GLOBALS['fixture_queued'][ CRON ] ?? [] ), 'and it replaces that run: one run is queued' );

// Repeated changes queue no more runs, and an earlier run is not put back.
IARF_Group_Contacts_Reconcile::schedule( 30 );
IARF_Group_Contacts_Reconcile::schedule( 300 );
check( abs( $GLOBALS['fixture_schedule'][ CRON ] - ( time() + 30 ) ) <= 2, 'a later call with a longer delay leaves the earlier run alone' );
check_same( 1, count( $GLOBALS['fixture_queued'][ CRON ] ?? [] ), 'and repeated calls still leave one run' );

// A group backed off to a later time sets the run for that time, not for the delay.
wp_clear_scheduled_hook( CRON );
wp_schedule_single_event( time() + 7200, CRON );
set_due( H, gmdate( 'Y-m-d H:i:s', time() + 1800 ) );
IARF_Group_Contacts_Reconcile::schedule( 30 );
check( abs( $GLOBALS['fixture_schedule'][ CRON ] - ( time() + 1800 ) ) <= 2, 'a run set for two hours later moves to when the owed group is due, in half an hour' );
check_same( 1, count( $GLOBALS['fixture_queued'][ CRON ] ?? [] ), 'still one run is queued' );
foreach ( [ G, H, K ] as $group_id ) set_due( $group_id, null );
wp_clear_scheduled_hook( CRON );
logged();

// =========================================================================
// The reconcile
// =========================================================================

$fake = provider_world();
$db = $GLOBALS['wpdb'];
contacts_group( G );
contacts_group( H );
contacts_member( G, ADMIN, 'admin' );
$plain_default = contacts_label( G, 'Partner', [ 'default_person' => true ] );
$restricted = contacts_label( G, 'Restricted', [ 'rank' => 1, 'view' => [ 'roles' => [ 'members' ] ], 'default_person' => true ] );
$confidential = contacts_label( G, 'Confidential', [ 'rank' => 2, 'view' => [ 'roles' => [ 'moderators' ] ], 'default_person' => true ] );
$org_default = contacts_label( G, 'Organisation', [ 'default_organisation' => true ] );
make_official( G, [ '7' ] );

$ada = $fake->person( '1', 'Ada Example', [
    'emails'         => [ 'ada@example.org', 'ada.home@example.org' ],
    'phones'         => [ [ 'number' => '+44 20 7946 0000', 'label' => '' ] ],
    'website'        => 'https://ada.example.org',
    'web_profiles'   => [ [ 'url' => 'https://social.example/ada', 'label' => 'mastodon' ], [ 'url' => 'javascript:alert(1)', 'label' => 'bad' ] ],
    'country'        => 'GB',
    'languages'      => [ 'en', 'pt-BR' ],
    'verified_month' => '2026-11',
    'organisation'   => [ 'type' => 'entity', 'id' => '9', 'role_title' => 'Programme officer' ],
], [ '7' ] );
$foundation = $fake->organisation( '9', 'Example Foundation', [ 'emails' => [ 'info@example.org' ] ], [ '7' ] );
$bob = $fake->person( '2', 'Bob Brought', [ 'organisation' => [ 'type' => 'entity', 'id' => '9', 'role_title' => '' ] ] );
$fake->brings[ $foundation ] = [ $bob ];
$cy = $fake->person( '3', 'Cy Unscoped', [ 'emails' => [ 'cy@example.org' ] ] );
$parent = $fake->organisation( '10', 'Parent Org' );

// First fill.
$fake->calls = [];
$first_fill = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 'ok', $first_fill['status'], 'the first fill ends ok' );
check_same( false, $first_fill['remaining'], 'with nothing owed' );
check_same( [ 'held' => 3, 'linked' => 3, 'added' => 3, 'matched' => 0, 'refreshed' => 0, 'returned' => 0, 'departed' => 0 ], $first_fill['counts'], 'adding the two records in scope and the person the organisation brings' );
check_same( [ 'scopes', 'index', 'records' ], provider_calls( $fake ), 'with one scopes(), one index() and one records() call' );
[ $index_scopes, $index_refs ] = $fake->calls_of( 'index' )[0];
check_same( [ [ '7' ], [] ], [ $index_scopes, $index_refs ], 'index() is asked for the group scopes and its includes' );
[ $record_refs, $actor ] = $fake->calls_of( 'records' )[0];
check( refs_are_strings( $record_refs ) && count( $record_refs ) <= 100, 'records() is asked with string ids, at most 100' );
check_same( [ 'role' => 'system', 'user_id' => 0 ], $actor, 'as the system actor' );
$ada_id = mirror_of( G, $ada );
$foundation_id = mirror_of( G, $foundation );
$bob_id = mirror_of( G, $bob );
check( $ada_id > 0 && $foundation_id > 0 && $bob_id > 0, 'each record has a mirror' );
$ada_row = contact( $ada_id );
check_same( [ 'person', 'Ada Example', 'Ada Example', 'identified', '0', '0', '1', 'GB', 'https://ada.example.org', '2026-11' ], [ $ada_row['kind'], $ada_row['display_name'], $ada_row['sort_name'], $ada_row['stage'], $ada_row['created_by'], $ada_row['updated_by'], $ada_row['revision'], $ada_row['country'], $ada_row['website'], $ada_row['verified_month'] ], 'a mirror carries the provider fields, no author and revision 1' );
check_same( [ [ 'ada@example.org', '', 1 ], [ 'ada.home@example.org', '', 0 ] ], emails_of( $ada_id ), 'its addresses in order, the first primary' );
check_same( [ [ 'number' => '+44 20 7946 0000', 'label' => '' ] ], json_decode( $ada_row['phones'], true ), 'its phones as the records service stores them' );
check_same( [ [ 'url' => 'https://social.example/ada', 'label' => 'mastodon' ] ], json_decode( $ada_row['web_profiles'], true ), 'its web profiles, without one that is not an http address' );
check_same( [ 'en', 'pt-BR' ], json_decode( $ada_row['languages'], true ), 'its languages' );
check_same( [ '0', '0' ], [ $ada_row['view_restricted'], $ada_row['edit_restricted'] ], 'and no restriction of its own' );
$expected_person_labels = [ $plain_default, $confidential ];
sort( $expected_person_labels );
check_same( $expected_person_labels, labels_of( $ada_id ), "the group's default labels for people, keeping only the highest level" );
check_same( [ $org_default ], labels_of( $foundation_id ), 'and its default label for organisations' );
$ada_link = link_of( G, $ada );
check_same( [ 'linked', 1, [ '7' ], '', '', 'entity', '9', 'Programme officer', 0 ], [ $ada_link['status'], $ada_link['external_revision'], $ada_link['scopes'], $ada_link['via_type'], $ada_link['via_id'], $ada_link['rel_type'], $ada_link['rel_id'], $ada_link['rel_role'], $ada_link['linked_by'] ], 'the link holds the revision, scopes and the provider organisation' );
check_same( [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month', 'languages', 'affiliations' ], $ada_link['owned'], "a person's owned fields, languages included when the provider holds them" );
check_same( [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month', 'parent_id' ], link_of( G, $foundation )['owned'], "an organisation's owned fields: its parent, not its languages" );
check_same( [ 'entity', '9', [ '7' ] ], [ link_of( G, $bob )['via_type'], link_of( G, $bob )['via_id'], link_of( G, $bob )['scopes'] ], 'a person an organisation brings is linked via it' );
check_same( $ada_link['owned'], IARF_Group_Contacts_Official_Store::link_for_contact( $ada_id )['owned'] ?? null, 'link_for_contact() decodes owned' );
check_same( [ $ada_id, $bob_id ], array_keys( IARF_Group_Contacts_Official_Store::links_for_contacts( [ $ada_id, $bob_id, 999 ] ) ), 'links_for_contacts() keys the links by record' );
check_same( [ [ 'organisation_id' => (string) $foundation_id, 'role_title' => 'Programme officer', 'is_current' => '1', 'source' => 'provider' ] ], provider_affiliations( $ada_id ), 'a person gets a provider-owned affiliation to the organisation mirror' );
check_same( 1, count( provider_affiliations( $bob_id ) ), 'and so does the person it brings' );
$creates = changes( G, 'create' );
check_same( 3, count( $creates ), 'each new mirror is logged as created' );
check_same( [ 'system', '0' ], [ $creates[0]['via'], $creates[0]['user_id'] ], 'by the system, with no user' );
check( ! str_contains( implode( ',', array_column( $db->get_results( 'SELECT changed_fields FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ), ARRAY_A ), 'changed_fields' ) ), '@' ), 'the log holds field names, never an address' );
$after_fill = official( G );
check_same( [ 'ok', null, 0, [ '7' => 'UN Advocacy' ] ], [ $after_fill['status'], $after_fill['due_at'], $after_fill['attempts'], $after_fill['scope_labels'] ], 'the group is ok, owed nothing, with its scope labels stored' );
check( null !== $after_fill['reconciled_at'], 'and the time of the run' );
check_same( 1, $after_fill['revision'], "the run leaves the designation's revision alone" );
check_same( [], $db->locks, 'the named lock is released' );

// Keep: same revisions, no fetch, no change.
$fake->calls = [];
$kept = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'scopes', 'index' ], provider_calls( $fake ), 'with nothing changed, no record is fetched' );
check_same( [ 'ok', 0, 0 ], [ $kept['status'], $kept['counts']['added'], $kept['counts']['refreshed'] ], 'and nothing is written' );
check_same( '1', contact( $ada_id )['revision'], 'no record moves its revision' );

// Refresh: the provider wins on its fields only; the group keeps its own.
$db->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'notes' => 'Met at the UN', 'stage' => 'contacted', 'location' => 'Geneva' ], [ 'id' => $ada_id ] );
$db->update( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'label' => 'work' ], [ 'contact_id' => $ada_id, 'email' => 'ada@example.org' ] );
$own_org = contacts_record( G, 'Own Club', [ 'kind' => 'organisation' ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $ada_id, 'organisation_id' => $own_org, 'role_title' => 'Member', 'is_current' => 1, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
$db->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'sort_name' => 'Foundation, Example' ], [ 'id' => $foundation_id ] );
$fake->change( $ada, [ 'display_name' => 'Ada B. Example', 'emails' => [ 'ada.work@example.org', 'ada@example.org' ] ] );
$fake->change( $foundation, [ 'display_name' => 'Example Foundation International' ] );
$fake->calls = [];
$refreshed = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ [ 'type' => 'contact', 'id' => '1' ], [ 'type' => 'entity', 'id' => '9' ] ], $fake->calls_of( 'records' )[0][0] ?? null, 'only the records whose revision moved are fetched' );
check_same( 2, $refreshed['counts']['refreshed'], 'and refreshed' );
$ada_row = contact( $ada_id );
check_same( [ 'Ada B. Example', 'Ada B. Example', '2' ], [ $ada_row['display_name'], $ada_row['sort_name'], $ada_row['revision'] ], 'the name changes, the sort name follows it, and the revision moves once' );
check_same( [ 'Met at the UN', 'contacted', 'Geneva' ], [ $ada_row['notes'], $ada_row['stage'], $ada_row['location'] ], "the group's own fields stay" );
check_same( [ [ 'ada.work@example.org', '', 1 ], [ 'ada@example.org', 'work', 0 ] ], emails_of( $ada_id ), "the addresses follow the provider's order and keep the group's labels" );
check_same( 1, $db->count( IARF_Group_Contacts_Schema::table( 'affiliations' ), 'person_id = ' . $ada_id . " AND source = '' AND organisation_id = " . $own_org ), "the group's own affiliation stays" );
check_same( [ 'Example Foundation International', 'Foundation, Example' ], [ contact( $foundation_id )['display_name'], contact( $foundation_id )['sort_name'] ], 'a sort name of its own does not follow the name' );
check_same( 2, link_of( G, $ada )['external_revision'], 'the link learns the new revision' );
$updates = changes( G, 'update' );
check_same( 'display_name,sort_name,emails', $updates[0]['changed_fields'] ?? null, 'the update is logged with the field names that changed' );

// Match by email: an existing record is linked, never duplicated.
$dee_local = contacts_record( G, 'Dee Provider', [ 'notes' => 'Our notes' ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $dee_local, 'group_id' => G, 'email' => 'dee@example.org', 'label' => 'personal', 'is_primary' => 1 ] );
$dee_org = contacts_record( G, 'Dee Org', [ 'kind' => 'organisation' ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $dee_org, 'group_id' => G, 'email' => 'dee@example.org', 'label' => '', 'is_primary' => 1 ] );
$dee = $fake->person( '4', 'Dee Provider', [ 'emails' => [ 'dee@example.org' ] ], [ '7' ] );
$eve_one = contacts_record( G, 'Eve One' );
$eve_two = contacts_record( G, 'Eve Two' );
foreach ( [ $eve_one, $eve_two ] as $eve ) $db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $eve, 'group_id' => G, 'email' => 'eve@example.org', 'label' => '', 'is_primary' => 1 ] );
$eve = $fake->person( '5', 'Eve Provider', [ 'emails' => [ 'eve@example.org' ] ], [ '7' ] );
$matched = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 1, 1 ], [ $matched['counts']['matched'], $matched['counts']['added'] ], 'one record matched by email, one added' );
check_same( $dee_local, mirror_of( G, $dee ), 'the one person sharing the address is linked' );
check_same( [ 'Dee Provider', 'Our notes' ], [ contact( $dee_local )['display_name'], contact( $dee_local )['notes'] ], 'with the provider fields and the group notes' );
check_same( [ [ 'dee@example.org', 'personal', 1 ] ], emails_of( $dee_local ), 'and the label of its address' );
check_same( 'Dee Org', contact( $dee_org )['display_name'], 'an organisation with the same address is not a match for a person' );
check_same( 1, count( changes( G, 'linked_by_match' ) ), 'the match is logged' );
$eve_id = mirror_of( G, $eve );
check( ! in_array( $eve_id, [ $eve_one, $eve_two ], true ), 'two records sharing the address are never guessed between' );
check_same( [ (string) $eve_id ], array_column( changes( G, 'match_ambiguous' ), 'object_id' ), 'the new record is logged as an ambiguous match' );

// The first link keeps what the group had: its other addresses and phones, and the values the source leaves empty.
$fay = contacts_record( G, 'Fay Example', [ 'website' => 'https://fay.example.org', 'country' => 'PL', 'phones' => json_encode( [ [ 'number' => '+48 22 555', 'label' => 'home' ] ] ) ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $fay, 'group_id' => G, 'email' => 'fay@example.org', 'label' => '', 'is_primary' => 1 ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $fay, 'group_id' => G, 'email' => 'fay.work@example.org', 'label' => 'work', 'is_primary' => 0 ] );
$fay_source = $fake->person( '81', 'Fay Example', [ 'emails' => [ 'fay@example.org' ] ], [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( $fay, mirror_of( G, $fay_source ), 'a record with the same name and address is the first link' );
check_same( [ [ 'fay@example.org', '', 1 ], [ 'fay.work@example.org', 'work', 0 ] ], emails_of( $fay ), 'which keeps its other addresses, their labels and the primary one' );
check( str_contains( (string) contact( $fay )['phones'], '+48 22 555' ), 'and keeps its phones' );
check_same( [ 'https://fay.example.org', 'PL' ], [ contact( $fay )['website'], contact( $fay )['country'] ], 'and the values the source leaves empty' );

// A later change by the source replaces what the source gave and leaves the group's own details beside it.
$stored = (string) $db->get_row( 'SELECT source_items FROM ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . ' WHERE contact_id = ' . (int) $fay, ARRAY_A )['source_items'];
check( '' !== $stored && ! str_contains( $stored, '@' ), 'the link remembers what the source gave, without a second copy of an address' );
$fake->change( $fay_source, [ 'emails' => [ 'fay.new@example.org', 'fay@example.org' ], 'country' => 'DE', 'phones' => [ [ 'number' => '+49 30 111', 'label' => 'office' ] ] ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ [ 'fay.new@example.org', '', 1 ], [ 'fay@example.org', '', 0 ], [ 'fay.work@example.org', 'work', 0 ] ], emails_of( $fay ), 'its new address comes in, and the address only the group had stays' );
check_same( [ '+48 22 555', '+49 30 111' ], array_column( json_decode( (string) contact( $fay )['phones'], true ), 'number' ), 'as do both phones, the group\'s own first as before' );
check_same( [ 'https://fay.example.org', 'DE' ], [ contact( $fay )['website'], contact( $fay )['country'] ], "the source's country replaces the group's, whose website stays" );
$fake->change( $fay_source, [ 'emails' => [ 'fay@example.org' ], 'country' => '', 'phones' => [] ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ [ 'fay@example.org', '', 1 ], [ 'fay.work@example.org', 'work', 0 ] ], emails_of( $fay ), 'an address the source takes away goes' );
check_same( [ [ '+48 22 555' ], '' ], [ array_column( json_decode( (string) contact( $fay )['phones'], true ), 'number' ), contact( $fay )['country'] ], "and so do the source's phone and country, never the group's phone" );
$settled_fay = contact( $fay )['revision'];
$fake->change( $fay_source, [] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( $settled_fay, contact( $fay )['revision'], 'a change elsewhere in the source leaves the record as it is' );

// A record sharing an address with a record of another name is not joined: it is listed as an ambiguous match.
$grace = contacts_record( G, 'Grace Local' );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $grace, 'group_id' => G, 'email' => 'shared@example.org', 'label' => '', 'is_primary' => 1 ] );
$grace_source = $fake->person( '82', 'Grace Provider', [ 'emails' => [ 'shared@example.org' ] ], [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check( mirror_of( G, $grace_source ) > 0 && mirror_of( G, $grace_source ) !== $grace, 'a record sharing an address but not its name is not joined' );
check_same( 'Grace Local', contact( $grace )['display_name'], 'and the group record keeps its name' );
check_same( [ (string) mirror_of( G, $grace_source ) ], array_column( array_filter( changes( G, 'match_ambiguous' ), static fn( $row ) => (string) $row['object_id'] === (string) mirror_of( G, $grace_source ) ), 'object_id' ), 'the new record is logged as an ambiguous match' );

// Depart: out of scope, to the trash, no fetch.
$fake->in_scopes[ $dee ] = [];
$fake->calls = [];
$departed = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'scopes', 'index' ], provider_calls( $fake ), 'a departure fetches nothing' );
check_same( 1, $departed['counts']['departed'], 'one record departs' );
$dee_row = contact( $dee_local );
check( null !== $dee_row['deleted_at'] && null === $dee_row['deleted_by'], 'to the trash, deleted by no one' );
check_same( 'departed', link_of( G, $dee )['status'], 'its link is departed' );
check_same( [ [ 'dee@example.org', 'personal', 1 ] ], emails_of( $dee_local ), 'its addresses stay, for an erasure to find' );
check_same( [ (string) $dee_local ], array_column( changes( G, 'left_scope' ), 'object_id' ), 'logged as left_scope' );

// Return: back in scope, out of the trash.
$fake->in_scopes[ $dee ] = [ '7' ];
$returned = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 1, $returned['counts']['returned'], 'a departed record that comes back returns' );
check( null === contact( $dee_local )['deleted_at'] && null === contact( $dee_local )['deleted_by'], 'out of the trash' );
check_same( 'linked', link_of( G, $dee )['status'], 'linked again' );
check_same( [ (string) $dee_local ], array_column( changes( G, 'restore' ), 'object_id' ), 'logged as restore' );

// Relink: a record kept as the group's own comes back into scope.
$db->update( IARF_Group_Contacts_Schema::table( 'external_links' ), [ 'status' => 'remembered' ], [ 'contact_id' => $dee_local ] );
$relinked = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 1, 'linked' ], [ $relinked['counts']['returned'], link_of( G, $dee )['status'] ], 'a remembered record in scope is relinked' );
check_same( [ (string) $dee_local ], array_column( changes( G, 'relink' ), 'object_id' ), 'logged as relink' );

// A record kept as the group's own, trashed by the group, and shared again comes out of the trash with its link.
$db->update( IARF_Group_Contacts_Schema::table( 'external_links' ), [ 'status' => 'remembered' ], [ 'contact_id' => $dee_local ] );
$db->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'deleted_at' => '2026-01-01 00:00:00', 'deleted_by' => ADMIN ], [ 'id' => $dee_local ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ null, null, 'linked' ], [ contact( $dee_local )['deleted_at'], contact( $dee_local )['deleted_by'], link_of( G, $dee )['status'] ], 'a remembered record shared again leaves the trash with its link' );

// Exclude departs; include adds; the sharing row learns the name.
share( G, 'exclude', 'contact', '2' );
$excluded = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 1, 'departed' ], [ $excluded['counts']['departed'], link_of( G, $bob )['status'] ], 'an excluded record departs' );
check( null !== contact( $bob_id )['deleted_at'], 'to the trash' );
check_same( [], provider_affiliations( $bob_id ), 'without its provider-owned affiliation' );
check_same( [], array_values( array_filter( changes( G, 'update' ), static fn( $row ) => 'affiliations' === $row['changed_fields'] ) ), 'the first fill logged no relationship change beside each creation' );
share( G, 'include', 'contact', '3' );
$fake->calls = [];
$included = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ [ 'type' => 'contact', 'id' => '3' ] ], $fake->calls_of( 'index' )[0][1] ?? null, 'index() is asked for the include as a ref with a string id' );
check_same( 1, $included['counts']['added'], 'an included record is added' );
check_same( [ [], '', '' ], [ link_of( G, $cy )['scopes'], link_of( G, $cy )['via_type'], link_of( G, $cy )['via_id'] ], 'held by no scope and brought by nobody' );
check_same( 'Cy Unscoped', IARF_Group_Contacts_Official_Store::sharing( G, 'fake' )[1]['display_name'] ?? null, 'the include shows the record name' );

// Kind change: the old mirror leaves and a new one of the right kind comes in.
$shifty = $fake->organisation( '11', 'Legacy Individual', [], [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$old_shifty = mirror_of( G, $shifty );
check_same( 'organisation', contact( $old_shifty )['kind'], 'a record held as an organisation' );
$fake->change( $shifty, [ 'languages' => [ 'en' ] ], 'person' );
$changed_kind = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$new_shifty = mirror_of( G, $shifty );
check( $new_shifty > 0 && $new_shifty !== $old_shifty, 'that becomes a person gets a new mirror' );
check_same( [ 'person', 1, 1 ], [ contact( $new_shifty )['kind'], $changed_kind['counts']['departed'], $changed_kind['counts']['added'] ], 'of the right kind, the old one departing' );
check( null !== contact( $old_shifty )['deleted_at'], 'the old mirror is in the trash' );
$left_rows = changes( G, 'left_scope' );
check_same( [ (string) $old_shifty, 'kind' ], [ end( $left_rows )['object_id'] ?? null, end( $left_rows )['changed_fields'] ?? null ], 'logged as leaving because of its kind' );
$links_table = IARF_Group_Contacts_Schema::table( 'external_links' );
$old_link = IARF_Group_Contacts_Official_Store::link_for_contact( $old_shifty );
check_same(
    [ 'departed', 'entity', '11', [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month', 'parent_id' ] ],
    [ $old_link['status'] ?? null, $old_link['external_type'] ?? null, $old_link['external_id'] ?? null, $old_link['owned'] ?? null ],
    'the old mirror keeps its link, departed, with the fields the provider owned'
);
check_same( [ 'linked', $new_shifty ], [ link_of( G, $shifty )['status'] ?? null, (int) ( link_of( G, $shifty )['contact_id'] ?? 0 ) ], 'links() answers the linked mirror for the record' );
check_same( 2, $db->count( $links_table, "group_id = " . G . " AND external_type = 'entity' AND external_id = '11'" ), 'the group has two links to the record, one linked' );
check_same( [ G ], array_column( apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'entity', '11' )['groups'] ?? [], 'group_id' ), 'holders lists the group once' );
$settled = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'ok', 0, 0, 0 ], [ $settled['status'], $settled['counts']['added'], $settled['counts']['departed'], $settled['counts']['returned'] ], 'the next run leaves both as they are' );
check_same( [ 'departed', 'linked' ], [ IARF_Group_Contacts_Official_Store::link_for_contact( $old_shifty )['status'] ?? null, IARF_Group_Contacts_Official_Store::link_for_contact( $new_shifty )['status'] ?? null ], 'one departed, one linked' );
unset( $fake->records[ $shifty ], $fake->in_scopes[ $shifty ] );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'entity', '11', 'erased' );
IARF_Group_Contacts_Provider_Events::reset_for_tests();
check_same( 1, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'an erasure of that record is processed' );
check_same( [ null, null ], [ contact( $old_shifty ), contact( $new_shifty ) ], 'and purges both mirrors, the departed one too' );
check_same( 0, $db->count( $links_table, "external_type = 'entity' AND external_id = '11'" ), 'with both links' );
check_same( [ (string) $old_shifty, (string) $new_shifty ], array_column( changes( G, 'erased_by_provider' ), 'object_id' ), 'each logged as erased by the provider' );

// A departed or remembered mirror whose record changes kind stays as it is.
$kept = $fake->organisation( '12', 'Kept Kind', [], [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$kept_old = mirror_of( G, $kept );
$db->update( $links_table, [ 'status' => 'remembered' ], [ 'contact_id' => $kept_old ] );
$fake->change( $kept, [], 'person' );
$kept_run = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'remembered', null, 0 ], [ IARF_Group_Contacts_Official_Store::link_for_contact( $kept_old )['status'] ?? null, contact( $kept_old )['deleted_at'], $kept_run['counts']['departed'] ], 'a remembered mirror stays the group\'s own, its link untouched' );
$kept_new = mirror_of( G, $kept );
check( $kept_new > 0 && $kept_new !== $kept_old && 'person' === contact( $kept_new )['kind'] && 'linked' === link_of( G, $kept )['status'], 'and the record comes in as a new, linked person' );

// A save that fails makes the group back off, so the record is not fetched every minute.
$unsaved = $fake->person( '14', 'Unsaved Person', [], [ '7' ] );
$db->fail_sql = 'INSERT INTO ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' (';
$unsaved_run = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'incomplete', true, 0 ], [ $unsaved_run['status'], $unsaved_run['remaining'], mirror_of( G, $unsaved ) ], 'a record that cannot be saved leaves the run incomplete' );
check_same( [ 'storage_unavailable', 1 ], [ official( G )['detail']['error'], official( G )['attempts'] ], 'counted as a failure of storage' );
check( abs( seconds_from_now( official( G )['due_at'] ) - 60 ) <= 2, 'and owed again in a minute, not at once' );
$db->fail_sql = 'INSERT INTO ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' (';
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 2, official( G )['attempts'], 'a second failure counts again' );
check( abs( seconds_from_now( official( G )['due_at'] ) - 120 ) <= 2, 'and waits twice as long' );
$saved_run = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'ok', 1, 0, null ], [ $saved_run['status'], $saved_run['counts']['added'], official( G )['attempts'], official( G )['due_at'] ], 'once it saves, the run is ok and the failures are forgotten' );

// A record is linked to one mirror per group at most: a second linked row is never written.
$twin = $fake->organisation( '13', 'Twin Org', [], [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$twin_first = mirror_of( G, $twin );
$twin_stray = contacts_record( G, 'Twin Copy', [ 'kind' => 'organisation' ] );
$db->insert( $links_table, [ 'contact_id' => $twin_stray, 'group_id' => G, 'provider' => 'fake', 'external_type' => 'entity', 'external_id' => '13', 'status' => 'linked', 'linked_at' => IARF_Group_Contacts_Store::now() ] );
check_same( $twin_first, mirror_of( G, $twin ), 'of two linked rows, links() answers the first' );
$fake->change( $twin, [], 'person' );
$twin_run = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'incomplete', 'storage_unavailable', 0 ], [ $twin_run['status'], official( G )['detail']['error'], $twin_run['counts']['added'] ], 'a new mirror is refused while the record is linked to another' );
check_same( [ null, 'linked' ], [ contact( $twin_first )['deleted_at'], link_of( G, $twin )['status'] ], 'and the departure before it is undone with it' );
$db->delete( $links_table, [ 'contact_id' => $twin_stray ] );
$twin_fixed = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'ok', 1, 1 ], [ $twin_fixed['status'], $twin_fixed['counts']['added'], $twin_fixed['counts']['departed'] ], 'without the stray row the change goes through' );

// Suppressed addresses are never mirrored, and counted.
IARF_Group_Contacts_Suppression::suppress( G, 'sup@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
$sup = $fake->person( '6', 'Suppressed Person', [ 'emails' => [ 'other@example.org', 'sup@example.org' ] ], [ '7' ] );
$suppressed = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 0, mirror_of( G, $sup ), 'a record with a suppressed address is not mirrored' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'emails' ), "email = 'other@example.org'" ), 'nor any of its addresses' );
check_same( [ 'count' => 1, 'refs' => [ [ 'type' => 'contact', 'id' => '6' ] ] ], official( G )['detail']['suppressed'], 'it is counted, with its ref' );
check_same( 'ok', $suppressed['status'], 'and the run is still ok' );
IARF_Group_Contacts_Suppression::suppress( G, 'cy@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
$cy_id = mirror_of( G, $cy );
$fake->change( $cy, [ 'country' => 'FR' ] );
$suppressed_mirror = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'departed', 1 ], [ link_of( G, $cy )['status'], $suppressed_mirror['counts']['departed'] ], 'a mirror whose address is now suppressed departs' );
check_same( '', contact( $cy_id )['country'], 'without taking the new values' );
check_same( [ (string) $cy_id ], array_column( changes( G, 'left_scope_suppressed' ), 'object_id' ), 'logged as left_scope_suppressed' );

// An organisation keeps its record when one of its addresses is suppressed: that address is left out, the rest is mirrored.
$office = $fake->organisation( '14', 'Office Org', [ 'emails' => [ 'office@example.org', 'sup@example.org' ] ], [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$office_id = mirror_of( G, $office );
check( $office_id > 0, 'an organisation with a suppressed address is still mirrored' );
check_same( [ 'office@example.org' ], array_column( emails_of( $office_id ), 0 ), 'with its other addresses and without the suppressed one' );
check_same( [ 'linked', null ], [ link_of( G, $office )['status'] ?? null, contact( $office_id )['deleted_at'] ?? null ], 'its link stays and it is not in the trash' );
unshare( G, 'contact', '3' );

// unknown_scopes and empty_answer depart nothing.
$db->update( $official_table, [ 'scopes' => json_encode( [ '7', '99' ] ) ], [ 'group_id' => G ] );
$fake->in_scopes[ $dee ] = [];
$unknown = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'unknown_scopes', 0 ], [ $unknown['status'], $unknown['counts']['departed'] ], 'an unknown scope departs nothing' );
check_same( 'linked', link_of( G, $dee )['status'], 'the record that left the scope stays linked' );
check_same( [ '99' ], official( G )['detail']['unknown_scopes'], 'the unknown scope is listed' );
check( seconds_from_now( official( G )['due_at'] ) >= 58, 'and the group is owed another run, later' );
check_same( [ '7' => 'UN Advocacy' ], official( G )['scope_labels'], 'a scope the provider no longer knows has no label to learn' );
$db->update( $official_table, [ 'scopes' => json_encode( [ '7' ] ), 'attempts' => 0 ], [ 'group_id' => G ] );
$fake->in_scopes[ $dee ] = [ '7' ];
$fake->faults['index'] = static fn( $answer ) => [ 'items' => [], 'unknown_scopes' => [], 'missing' => [] ];
$empty = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'empty_answer', 0 ], [ $empty['status'], $empty['counts']['departed'] ], 'an empty answer while mirrors are linked departs nothing' );
check_same( 'linked', link_of( G, $ada )['status'], 'every mirror stays linked' );
unset( $fake->faults['index'] );

// A provider error changes nothing and backs off.
$db->update( $official_table, [ 'attempts' => 0 ], [ 'group_id' => G ] );
$fake->change( $ada, [ 'display_name' => 'Ada Changed' ] );
$snapshot = $db->get_results( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' ORDER BY id', ARRAY_A );
$links_snapshot = $db->get_results( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . ' ORDER BY id', ARRAY_A );
$fake->faults['records'] = new WP_Error( 'locked', 'Could not lock.' );
$failed = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'provider_unavailable', true ], [ $failed['status'], $failed['remaining'] ], 'a provider error stops the run' );
check_same( $snapshot, $db->get_results( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' ORDER BY id', ARRAY_A ), 'and changes no record' );
check_same( $links_snapshot, $db->get_results( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'external_links' ) . ' ORDER BY id', ARRAY_A ), 'and no link' );
check_same( [ 1, 'provider_unavailable' ], [ official( G )['attempts'], official( G )['detail']['error'] ], 'the group counts the failure' );
check( abs( seconds_from_now( official( G )['due_at'] ) - 60 ) <= 2, 'and backs off a minute' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check( 2 === official( G )['attempts'] && abs( seconds_from_now( official( G )['due_at'] ) - 120 ) <= 2, 'then two minutes' );
$db->update( $official_table, [ 'attempts' => 9 ], [ 'group_id' => G ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check( abs( seconds_from_now( official( G )['due_at'] ) - 3600 ) <= 2, 'and never more than an hour' );
unset( $fake->faults['records'] );
$recovered = IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( [ 'ok', 0, null ], [ $recovered['status'], official( G )['attempts'], official( G )['due_at'] ], 'a run that succeeds clears the failures' );
logged();

// A missing provider backs off too.
make_official( H, [ '7' ], 'gone_crm' );
check_same( 'provider_missing', IARF_Group_Contacts_Reconcile::run_group( H, 200 )['status'], 'a group whose provider is not registered is flagged' );
check_same( [ 1, 'provider_missing' ], [ official( H )['attempts'], official( H )['detail']['error'] ], 'and backs off' );
check_same( 'not_official', IARF_Group_Contacts_Reconcile::run_group( 77, 200 )['status'], 'a group that is not official is left alone' );

// The named lock.
$db->foreign_locks[ $db->prefix . 'iarf_gc_reconcile_' . G ] = true;
$fake->calls = [];
check_same( 'busy', IARF_Group_Contacts_Reconcile::run_group( G, 200 )['status'], 'a group another run holds answers busy' );
check_same( [], provider_calls( $fake ), 'and nothing is asked of the provider' );
$db->foreign_locks = [];

// Budget: what is left makes the run incomplete and keeps it owed.
for ( $n = 100; $n < 125; $n++ ) $fake->person( (string) $n, 'Batch ' . $n, [], [ '7' ] );
$owed_since = gmdate( 'Y-m-d H:i:s', time() - 300 );
set_due( G, $owed_since );
$fake->calls = [];
$partial = IARF_Group_Contacts_Reconcile::run_group( G, 10 );
check_same( [ 'incomplete', true, 10 ], [ $partial['status'], $partial['remaining'], $partial['counts']['added'] ], 'a budget of 10 adds 10 and leaves the run incomplete' );
check_same( 10, count( $fake->calls_of( 'records' )[0][0] ?? [] ), 'fetching only 10' );
check_same( $owed_since, official( G )['due_at'], 'the group stays owed from when it was' );
check_same( 0, official( G )['attempts'], 'without counting a failure' );
check_same( 1, IARF_Group_Contacts_Reconcile::run_due( 5, 10 ), 'run_due() takes it up' );
check_same( 20, count( array_filter( array_keys( IARF_Group_Contacts_Official_Store::links( G, 'fake' ) ), static fn( $key ) => (int) substr( $key, 8 ) >= 100 ) ), 'and adds the next 10' );
IARF_Group_Contacts_Reconcile::run_due( 5, 200 );
check_same( [ 'ok', null ], [ official( G )['status'], official( G )['due_at'] ], 'until nothing is left' );

// Relationships: parents set and cleared, affiliations removed, no cycle.
$fake->change( $foundation, [ 'parent' => [ 'type' => 'entity', 'id' => '10' ] ] );
share( G, 'include', 'entity', '10' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
$parent_id = mirror_of( G, $parent );
check_same( (string) $parent_id, contact( $foundation_id )['parent_id'], "an organisation's parent is the mirror of its provider parent" );
check_same( [ (string) $foundation_id ], array_column( array_filter( changes( G, 'update' ), static fn( $row ) => 'parent_id' === $row['changed_fields'] ), 'object_id' ), 'logged as a parent change' );
$fake->change( $parent, [ 'parent' => [ 'type' => 'entity', 'id' => '9' ] ] );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( null, contact( $parent_id )['parent_id'], 'a parent that would make a loop is not written' );
check_same( [ (string) $parent_id ], array_column( changes( G, 'parent_cycle' ), 'object_id' ), 'and is logged' );
$fake->change( $parent, [ 'parent' => null ] );
unshare( G, 'entity', '10' );
share( G, 'exclude', 'entity', '10' );
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( null, contact( $foundation_id )['parent_id'], 'a parent that departs is cleared' );
$ada_revision = (int) contact( $ada_id )['revision'];
$fake->in_scopes[ $foundation ] = [];
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 'departed', link_of( G, $foundation )['status'], 'the organisation departs' );
check_same( [], provider_affiliations( $ada_id ), "and its people lose the provider-owned affiliation" );
check_same( $ada_revision + 1, (int) contact( $ada_id )['revision'], 'which moves their revision once' );
check_same( 1, $db->count( IARF_Group_Contacts_Schema::table( 'affiliations' ), 'person_id = ' . $ada_id . " AND source = ''" ), "the group's own affiliation stays" );
$fake->in_scopes[ $foundation ] = [ '7' ];
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 1, count( provider_affiliations( $ada_id ) ), 'when it returns, the affiliation comes back' );
check_same( [], $fake->in_transaction, 'the provider was never called inside a transaction' );
check_same( [], $db->locks, 'every lock was released' );

// A pass over the linked mirrors opens a transaction only for a relationship that differs from the provider's.
$writer = new IARF_Group_Contacts_Mirror_Writer( G, 'fake' );
$transactions = static fn() => count( array_filter( $db->statements, static fn( $sql ) => 'START TRANSACTION' === $sql ) );
$before = $transactions();
check_same( [ 'changed' => 0, 'failed' => 0 ], $writer->relationships(), 'a pass over relationships that already hold changes nothing' );
check_same( 0, $transactions() - $before, 'and opens no transaction' );
$db->update( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'role_title' => 'Changed role' ], [ 'person_id' => $ada_id, 'source' => 'provider' ] );
$before = $transactions();
check_same( [ 'changed' => 1, 'failed' => 0 ], $writer->relationships(), 'a pass that finds one changed role restores it' );
check_same( 1, $transactions() - $before, 'and opens a transaction for that one person only' );
check_same( [ [ 'organisation_id' => (string) $foundation_id, 'role_title' => 'Programme officer', 'is_current' => '1', 'source' => 'provider' ] ], provider_affiliations( $ada_id ), 'the provider role is back' );

// =========================================================================
// Erasures
// =========================================================================

contacts_group( K );
make_official( H, [ '7' ] );
$db->update( $official_table, [ 'provider' => 'fake' ], [ 'group_id' => H ] );
make_official( K, [ '7' ] );
IARF_Group_Contacts_Reconcile::run_group( H, 500 );
IARF_Group_Contacts_Reconcile::run_group( K, 500 );
$in_g = mirror_of( G, $ada );
$in_h = mirror_of( H, $ada );
$in_k = mirror_of( K, $ada );
check( $in_g > 0 && $in_h > 0 && $in_k > 0 && 3 === count( array_unique( [ $in_g, $in_h, $in_k ] ) ), 'one provider record is a mirror in each of three groups' );
$fake->in_scopes[ $ada ] = [];
IARF_Group_Contacts_Reconcile::run_group( H, 500 );
$db->update( IARF_Group_Contacts_Schema::table( 'external_links' ), [ 'status' => 'remembered' ], [ 'contact_id' => $in_k ] );
share( H, 'include', 'contact', '1' );
check_same( [ 'linked', 'departed', 'remembered' ], [ link_of( G, $ada )['status'], link_of( H, $ada )['status'], link_of( K, $ada )['status'] ], 'linked in one, departed in another, remembered in the third' );
do_action( 'iarf_group_contacts_provider_changed', 'fake', 'contact', '1', 'erased' );
$db->fail_sql = 'DELETE FROM ' . IARF_Group_Contacts_Schema::table( 'emails' );
check_same( 0, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'an erasure that fails is not counted' );
check_same( '1', $db->get_var( 'SELECT attempts FROM ' . IARF_Group_Contacts_Schema::table( 'erasures' ) ), 'it stays queued with an attempt counted' );
check_same( 3, count( array_filter( [ contact( $in_g ), contact( $in_h ), contact( $in_k ) ] ) ), 'and nothing is purged' );
check_same( 1, IARF_Group_Contacts_Reconcile::process_erasures( 10 ), 'the next pass processes it' );
check_same( [ null, null, null ], [ contact( $in_g ), contact( $in_h ), contact( $in_k ) ], 'every mirror holding or remembering the record is purged' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'emails' ), 'contact_id IN (' . $in_g . ',' . $in_h . ',' . $in_k . ')' ), 'with its addresses' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'external_links' ), "external_type = 'contact' AND external_id = '1'" ), 'and its links' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'sharing' ), "external_type = 'contact' AND external_id = '1'" ), 'and the includes naming it' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'erasures' ) ), 'and leaves the queue' );
foreach ( [ G => $in_g, H => $in_h, K => $in_k ] as $group_id => $contact_id ) {
    check_same( [ (string) $contact_id ], array_values( array_diff( array_column( changes( $group_id, 'erased_by_provider' ), 'object_id' ), [ (string) $old_shifty, (string) $new_shifty ] ) ), "the erasure is logged in group {$group_id}" );
}

// =========================================================================
// The two filters
// =========================================================================

contacts_user( OUTSIDER );
contacts_user( MODERATOR, 'Moderator', [ 'bp_moderate' ] );
contacts_member( H, MEMBER );
$GLOBALS['fixture_groups'][ H ]['status'] = 'hidden';
$GLOBALS['fixture_groups'][ K ]['status'] = 'hidden';
$GLOBALS['fixture_groups'][ G ]['name'] = 'Advocacy &amp; <b>Peace</b>';
$fake->in_scopes[ $dee ] = [ '7' ];
foreach ( [ G, H, K ] as $group_id ) IARF_Group_Contacts_Reconcile::run_group( $group_id, 500 );
share( H, 'include', 'contact', '4' );
share( K, 'exclude', 'contact', '4' );
IARF_Group_Contacts_Reconcile::run_group( K, 500 );
wp_set_current_user( MEMBER );
$holders = apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '4' );
check_same( [
    'groups' => [
        [ 'group_id' => G, 'name' => 'Advocacy & Peace', 'url' => 'https://example.invalid/network/groups/group-5/address-book', 'sharing' => 'scope' ],
        [ 'group_id' => H, 'name' => 'Group 6', 'url' => 'https://example.invalid/network/groups/group-6/address-book', 'sharing' => 'include' ],
    ],
    'hidden' => 1,
], $holders, 'holders lists the groups the user may see, with how each holds the record, and counts the hidden one' );
wp_set_current_user( MODERATOR );
$moderated = apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '4' );
check_same( [ 3, 0, 'exclude' ], [ count( $moderated['groups'] ), $moderated['hidden'], $moderated['groups'][2]['sharing'] ?? null ], 'a site moderator sees every group, an exclude included' );
wp_set_current_user( OUTSIDER );
check_same( [ 1, 2 ], [ count( apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '4' )['groups'] ), apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '4' )['hidden'] ], 'someone outside sees only the group that is not hidden' );
check_same( [ 'groups' => [], 'hidden' => 0 ], apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '404' ), 'a record nobody holds answers an empty list' );
check_same( null, apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', 4 ), 'an int id is not answered' );
check_same( null, apply_filters( 'iarf_group_contacts_holders', null, 'nobody', 'contact', '4' ), 'nor an unregistered provider' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '2' );
check_same( null, apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '4' ), 'nor anything while the schema is not current' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, IARF_Group_Contacts_Schema::DB_VERSION );
$fake->calls = [];
apply_filters( 'iarf_group_contacts_holders', null, 'fake', 'contact', '4' );
check_same( [], provider_calls( $fake ), 'holders never calls the provider' );

check_same( true, apply_filters( 'iarf_group_contacts_scope_in_use', false, 'fake', '7' ), 'a scope an official group uses is in use' );
check_same( false, apply_filters( 'iarf_group_contacts_scope_in_use', false, 'fake', '8' ), 'one no group uses is not' );
check_same( true, apply_filters( 'iarf_group_contacts_scope_in_use', true, 'fake', '8' ), 'an incoming true stays true' );
check_same( false, apply_filters( 'iarf_group_contacts_scope_in_use', false, 'fake', 7 ), 'an int scope id is not answered' );
check_same( false, apply_filters( 'iarf_group_contacts_scope_in_use', false, 'other_crm', '7' ), "another provider's scopes are its own" );

// =========================================================================
// The nightly pass and the purges
// =========================================================================

foreach ( [ G, H, K ] as $group_id ) set_due( $group_id, null );
unset( $GLOBALS['fixture_schedule'][ CRON ] );
IARF_Group_Contacts_Lifecycle::run_daily();
check( null !== official( G )['due_at'] && null !== official( H )['due_at'] && null !== official( K )['due_at'], 'the daily job owes every official group a full reconcile' );
check( isset( $GLOBALS['fixture_schedule'][ CRON ] ), 'and schedules the cron job to do it' );

$g_mirrors = array_map( static fn( $link ) => $link['contact_id'], IARF_Group_Contacts_Official_Store::links( G, 'fake' ) );
check( IARF_Group_Contacts_Official_Store::is_official( G ), 'before deletion the group is official' );
IARF_Group_Contacts_Lifecycle::on_group_deleted( G );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'external_links' ), 'group_id = ' . G ), 'deleting a group removes its links' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'sharing' ), 'group_id = ' . G ), 'its includes and excludes' );
check_same( 0, $db->count( IARF_Group_Contacts_Schema::table( 'official' ), 'group_id = ' . G ), 'and its designation' );
check_same( false, IARF_Group_Contacts_Official_Store::is_official( G ), 'and it is no longer official' );
check( $db->count( IARF_Group_Contacts_Schema::table( 'external_links' ), 'group_id = ' . H ) > 0, "another group's links stay" );
$h_link = array_values( IARF_Group_Contacts_Official_Store::links( H, 'fake' ) )[0];
IARF_Group_Contacts_Store::purge_contacts( [ $h_link['contact_id'] ] );
check_same( null, IARF_Group_Contacts_Official_Store::link_for_contact( $h_link['contact_id'] ), 'purging a record removes its link' );

// A record withdrawn by hand leaves even when the answer is partial or leaves nothing else held.
const M = 11;
$fake->scope_list['9'] = [ 'id' => '9', 'label' => 'Withdrawals', 'description' => '' ];
contacts_group( M );
make_official( M, [ '9' ] );
$lone = $fake->person( '71', 'Lone Person', [ 'emails' => [ 'lone@example.org' ] ], [ '9' ] );
IARF_Group_Contacts_Reconcile::run_group( M, 200 );
check_same( 'linked', link_of( M, $lone )['status'] ?? null, 'a record in the category is linked' );
share( M, 'exclude', 'contact', '71' );
IARF_Group_Contacts_Reconcile::run_group( M, 200 );
check_same( 'departed', link_of( M, $lone )['status'] ?? null, 'withdrawn by hand, a record leaves even when it was the only one held' );

$other = $fake->person( '72', 'Other Person', [ 'emails' => [ 'other@example.org' ] ], [ '9' ] );
$second = $fake->person( '73', 'Second Person', [ 'emails' => [ 'second@example.org' ] ], [ '9' ] );
IARF_Group_Contacts_Reconcile::run_group( M, 200 );
share( M, 'exclude', 'contact', '73' );
$db->update( $official_table, [ 'scopes' => json_encode( [ '9', '99' ] ) ], [ 'group_id' => M ] );
$fake->in_scopes[ $other ] = [];
$partial = IARF_Group_Contacts_Reconcile::run_group( M, 200 );
check_same( [ 'unknown_scopes', 'departed', 'linked' ], [ $partial['status'], link_of( M, $second )['status'] ?? null, link_of( M, $other )['status'] ?? null ], 'withdrawn by hand, it leaves on a partial answer, and a record the answer may still hold stays' );

// With no categories and no includes left, nothing is asked: every linked record leaves.
$guest = $fake->person( '74', 'Guest Person', [ 'emails' => [ 'guest@example.org' ] ], [] );
$db->update( $official_table, [ 'scopes' => '[]' ], [ 'group_id' => M ] );
share( M, 'include', 'contact', '74' );
IARF_Group_Contacts_Reconcile::run_group( M, 200 );
check_same( 'linked', link_of( M, $guest )['status'] ?? null, 'an included record is held by its include' );
unshare( M, 'contact', '74' );
IARF_Group_Contacts_Reconcile::run_group( M, 200 );
check_same( 'departed', link_of( M, $guest )['status'] ?? null, 'once its include is taken away and nothing else is asked, it leaves' );

// Records a run cannot save are not fetched first again and again, and a run that saves nothing backs off.
const N = 12;
$fake->scope_list['10'] = [ 'id' => '10', 'label' => 'Hidden records', 'description' => '' ];
contacts_group( N );
make_official( N, [ '10' ] );
foreach ( [ 'hidden-one@example.org', 'hidden-two@example.org' ] as $hidden_email ) IARF_Group_Contacts_Suppression::suppress( N, $hidden_email, IARF_Group_Contacts_Suppression::OBJECTED );
$fake->person( '91', 'Hidden One', [ 'emails' => [ 'hidden-one@example.org' ] ], [ '10' ] );
$fake->person( '92', 'Hidden Two', [ 'emails' => [ 'hidden-two@example.org' ] ], [ '10' ] );
$visible = $fake->person( '94', 'Visible Person', [ 'emails' => [ 'visible@example.org' ] ], [ '10' ] );
$nothing_saved = IARF_Group_Contacts_Reconcile::run_group( N, 1 );
check_same( [ 'incomplete', 0 ], [ $nothing_saved['status'], $nothing_saved['counts']['added'] ], 'a run whose only fetch is suppressed saves nothing' );
check( abs( seconds_from_now( official( N )['due_at'] ) - 60 ) <= 2, 'and is owed again in a minute, not at once' );
$next = IARF_Group_Contacts_Reconcile::run_group( N, 2 );
check_same( 1, $next['counts']['added'], 'the next run reaches the record that can be saved, the suppressed one that failed last goes last' );
check_same( [ 'linked' ], [ link_of( N, $visible )['status'] ?? null ] , 'which is linked' );

check_same( [], logged(), 'nothing unexpected was logged' );
@unlink( $error_log );
// A failed read of a group's rows or links stops the run before anything is classified. An empty answer from a failed
// read would look like nothing asked for: an includes-only group, and a group with neither categories nor includes,
// would then let every linked record leave. Each failing run backs off and changes nothing.
const P = 13;
const Q = 14;
const R = 15;
$fake->scope_list['11'] = [ 'id' => '11', 'label' => 'Read failures', 'description' => '' ];
contacts_group( P );
make_official( P, [ '11' ] );
$scoped = $fake->person( '101', 'Scoped Person', [ 'emails' => [ 'scoped@example.org' ] ], [ '11' ] );
contacts_group( Q );
make_official( Q, [] );
$included = $fake->person( '102', 'Included Person', [ 'emails' => [ 'included@example.org' ] ], [] );
share( Q, 'include', 'contact', '102' );
contacts_group( R );
make_official( R, [ '11' ] );
$neither = $fake->person( '103', 'Neither Person', [ 'emails' => [ 'neither@example.org' ] ], [ '11' ] );
foreach ( [ P, Q, R ] as $group ) IARF_Group_Contacts_Reconcile::run_group( $group, 200 );
$db->update( $official_table, [ 'scopes' => '[]' ], [ 'group_id' => R ] );
check_same( [ 'linked', 'linked', 'linked' ], [ link_of( P, $scoped )['status'] ?? null, link_of( Q, $included )['status'] ?? null, link_of( R, $neither )['status'] ?? null ], 'the records of the read failures are linked before any read fails' );

$fail_next = static function ( string $table, int $group ) use ( $db ): void {
    $db->fail_sql = '"' . IARF_Group_Contacts_Schema::table( $table ) . '" WHERE group_id = ' . $group . ' AND provider';
};

$fail_next( 'sharing', P );
$run = IARF_Group_Contacts_Reconcile::run_group( P, 200 );
check_same( [ 'incomplete', true, 'storage_unavailable', 1 ], [ $run['status'], $run['remaining'], official( P )['detail']['error'] ?? null, official( P )['attempts'] ], 'with categories, a failed read of the rows backs off as a storage failure' );
check( abs( seconds_from_now( official( P )['due_at'] ) - 60 ) <= 2, 'and the group is owed again in a minute' );
check_same( 'linked', link_of( P, $scoped )['status'] ?? null, 'with categories, the record stays linked' );

$fail_next( 'sharing', Q );
$run = IARF_Group_Contacts_Reconcile::run_group( Q, 200 );
check_same( [ 'incomplete', true ], [ $run['status'], $run['remaining'] ], 'includes only, a failed read of the rows backs off' );
check_same( 'linked', link_of( Q, $included )['status'] ?? null, 'includes only, the included record stays linked' );

$fail_next( 'external_links', Q );
$run = IARF_Group_Contacts_Reconcile::run_group( Q, 200 );
check_same( [ 'incomplete', true ], [ $run['status'], $run['remaining'] ], 'includes only, a failed read of the links backs off' );
check_same( 'linked', link_of( Q, $included )['status'] ?? null, 'includes only, the included record stays linked after a failed read of the links' );

$fail_next( 'sharing', R );
$run = IARF_Group_Contacts_Reconcile::run_group( R, 200 );
check_same( [ 'incomplete', true ], [ $run['status'], $run['remaining'] ], 'neither, a failed read of the rows backs off' );
check_same( 'linked', link_of( R, $neither )['status'] ?? null, 'neither, the record stays linked' );

IARF_Group_Contacts_Reconcile::run_group( R, 200 );
check_same( 'departed', link_of( R, $neither )['status'] ?? null, 'once the answer is complete, the record with nothing asked for leaves' );
IARF_Group_Contacts_Reconcile::run_group( Q, 200 );
check_same( 'linked', link_of( Q, $included )['status'] ?? null, 'and the included record stays once the answer is complete' );

finish( 'group_contacts_providers_test' );
