<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Mirrors in the group's directory: what a record shared from official
 * records shows, that nobody in the group may change what its source owns or
 * move it to the trash, that its affiliations keep the source's own rows,
 * that a mirror which left hides its source's details, and that a manager
 * restores it as the group's own without them.
 *
 * Reads the Network's own links only: the provider is asked for its labels
 * and, for a linked mirror, the link to open it; never index() or records().
 *
 *   php tests/group_contacts_mirrors_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/fixtures/group_contacts_fake_provider.php';

const G = 5;
const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const SITE_ADMIN = 4;

$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-mirrors-log' );
ini_set( 'error_log', $error_log );

function service(): IARF_Group_Contacts_Records_Service {
    return new IARF_Group_Contacts_Records_Service();
}

function contact_row( int $contact_id ): array {
    global $wpdb;
    return (array) $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
}

/** @return string[] */
function addresses( int $contact_id ): array {
    global $wpdb;
    return $wpdb->get_col( 'SELECT email FROM ' . IARF_Group_Contacts_Schema::table( 'emails' ) . ' WHERE contact_id = ' . $contact_id . ' ORDER BY id ASC' );
}

/** @return list<array{0:int,1:int,2:string}> Person, organisation, source. */
function affiliation_rows( int $contact_id ): array {
    global $wpdb;
    $rows = $wpdb->get_results( 'SELECT person_id, organisation_id, source FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . " WHERE person_id = {$contact_id} OR organisation_id = {$contact_id} ORDER BY id ASC", ARRAY_A );
    return array_map( static fn( $row ) => [ (int) $row['person_id'], (int) $row['organisation_id'], (string) $row['source'] ], $rows );
}

function link_status( int $contact_id ): ?string {
    $link = IARF_Group_Contacts_Official_Store::link_for_contact( $contact_id );
    return null !== $link ? (string) $link['status'] : null;
}

/** @return array<string,mixed> The latest restore in the log. */
function last_restore(): array {
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT object_id, changed_fields FROM %i WHERE action = %s ORDER BY id DESC LIMIT 1', IARF_Group_Contacts_Schema::table( 'changes' ), 'restore' ), ARRAY_A );
    return is_array( $row ) ? $row : [];
}

/** @return array<int,mixed> Each listed record's official status, by id in order. */
function official_by_id( array $page ): array {
    $out = [];
    foreach ( $page['items'] as $item ) $out[ (int) $item['id'] ] = $item['official'];
    ksort( $out );
    return $out;
}

function by_id( array $map ): array {
    ksort( $map );
    return $map;
}

function external_link_reads( Group_Contacts_Fixture_DB $db, int $from ): int {
    $table = IARF_Group_Contacts_Schema::table( 'external_links' );
    return count( array_filter( array_slice( $db->statements, $from ), static fn( $sql ) => str_contains( $sql, $table ) && 1 === preg_match( '/^\s*SELECT/i', $sql ) ) );
}

// --- The world ------------------------------------------------------------

$db = contacts_world();
IARF_Group_Contacts_Providers::reset_for_tests();
IARF_Group_Contacts_Official_Store::forget();
$fake = new Group_Contacts_Fake_Provider( 'fake' );
add_action( IARF_Group_Contacts_Providers::REGISTER_ACTION, static function ( $registry, $version ) use ( $fake ) {
    if ( 1 === $version ) $registry::register( $fake );
}, 10, 2 );
do_action( 'plugins_loaded' );
$fake->scope_list = [ '7' => [ 'id' => '7', 'label' => 'UN Advocacy', 'description' => '' ] ];
$fake->faults['record_url'] = static fn( $answer ) => 'https://records.example/open';

contacts_group( G );
contacts_user( ADMIN, 'Gale Admin' );
contacts_user( SITE_ADMIN, 'Sam Site', [ 'manage_options' ] );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MOD, 'mod' );
contacts_member( G, MEMBER );
contacts_member( G, SITE_ADMIN, 'admin' );
IARF_Group_Contacts_Official_Store::insert_designation( G, 'fake', [ '7' ], [ '7' => 'UN Advocacy' ], SITE_ADMIN );

$ada = $fake->person( '1', 'Ada Example', [
    'emails'         => [ 'ada@example.org' ],
    'phones'         => [ [ 'number' => '+44 20 7946 0000', 'label' => '' ] ],
    'website'        => 'https://ada.example.org',
    'web_profiles'   => [ [ 'url' => 'https://social.example/ada', 'label' => 'mastodon' ] ],
    'country'        => 'GB',
    'languages'      => [ 'en' ],
    'verified_month' => '2026-11',
    'organisation'   => [ 'type' => 'entity', 'id' => '9', 'role_title' => 'Programme officer' ],
], [ '7' ] );
$foundation = $fake->organisation( '9', 'Example Foundation', [ 'emails' => [ 'info@example.org' ], 'parent' => [ 'type' => 'entity', 'id' => '10' ] ], [ '7' ] );
$umbrella = $fake->organisation( '10', 'Umbrella Network', [], [ '7' ] );
check_same( 'ok', IARF_Group_Contacts_Reconcile::run_group( G, 200 )['status'], 'the official group is filled' );
$links = IARF_Group_Contacts_Official_Store::links( G, 'fake' );
$ada_id = (int) $links[ $ada ]['contact_id'];
$foundation_id = (int) $links[ $foundation ]['contact_id'];
$umbrella_id = (int) $links[ $umbrella ]['contact_id'];
check_same( (string) $umbrella_id, contact_row( $foundation_id )['parent_id'], 'the foundation sits under its provider parent' );
// The group's own record shares the person's address and language.
$own_id = contacts_record( G, 'Gus Own', [ 'languages' => '["en"]' ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $own_id, 'group_id' => G, 'email' => 'ada@example.org', 'label' => '', 'is_primary' => 1 ] );
$own_org = contacts_record( G, 'Own Org', [ 'kind' => 'organisation' ] );
$ada_owned = $links[ $ada ]['owned'];
check_same( [ 'display_name', 'emails', 'phones', 'website', 'web_profiles', 'country', 'verified_month', 'languages', 'affiliations' ], $ada_owned, 'the person mirror owns its fields, languages and affiliations' );
check_same( [ [ $ada_id, $foundation_id, 'provider' ] ], affiliation_rows( $ada_id ), 'with one provider-owned affiliation' );

// =========================================================================
// Reading
// =========================================================================

$from = count( $db->statements );
$fake->calls = [];
$page = service()->list( contacts_policy( G, MEMBER ), [] );
check_same( by_id( [ $ada_id => 'linked', $foundation_id => 'linked', $umbrella_id => 'linked', $own_id => null, $own_org => null ] ), official_by_id( $page ), 'the list marks each mirror linked and the group\'s own records null' );
check_same( 1, external_link_reads( $db, $from ), 'with one read of the links for the page' );
check_same( [], $fake->calls, 'and no call to the provider' );

$fake->calls = [];
$record = service()->get( contacts_policy( G, MEMBER ), $ada_id );
check_same( [
    'badge'      => 'Fake record',
    'status'     => 'linked',
    'scopes'     => [ 'UN Advocacy' ],
    'owned'      => $ada_owned,
    'url'        => 'https://records.example/open',
    'admin_only' => false,
    'writable'   => [],
    'can_remove' => false,
], $record['official'], 'a member reads the mirror\'s source, scopes, owned fields and link to open it, and may neither write nor remove it' );
check_same( [ 'labels', 'record_url' ], array_values( array_unique( array_column( $fake->calls, 'method' ) ) ), 'asking the provider for its labels and the link only, never index() or records()' );
check_same( [ [ [ 'type' => 'contact', 'id' => '1' ], MEMBER ] ], $fake->calls_of( 'record_url' ), 'the link for this member' );
check_same( [ 'ada@example.org' ], array_column( $record['emails'], 'email' ), 'a linked mirror shows its details' );
check_same( [ 'provider' ], array_column( $record['affiliations'], 'source' ), 'its affiliation says it comes from the source' );
check_same( null, service()->get( contacts_policy( G, MEMBER ), $own_id )['official'], 'the group\'s own record has no official block' );

// =========================================================================
// Changing a linked mirror
// =========================================================================

$revision = static fn( int $id ) => (int) contact_row( $id )['revision'];
foreach ( [ 'an editor' => MOD, 'a group admin' => ADMIN, 'a site administrator in the group' => SITE_ADMIN ] as $who => $user_id ) {
    $refused = service()->update( contacts_policy( G, $user_id ), $ada_id, $revision( $ada_id ), [ 'display_name' => 'Ada Changed', 'stage' => 'contacted', 'website' => 'https://other.example' ] );
    check_same( [ 'contacts_field_official', 403, [ 'display_name', 'website' ] ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'ok', $refused instanceof WP_Error ? $refused->get_error_data()['status'] : 0, $refused instanceof WP_Error ? $refused->get_error_data()['fields'] : [] ], "{$who} cannot change what the source owns" );
}
check_same( [ 'Ada Example', 'identified', 1 ], [ contact_row( $ada_id )['display_name'], contact_row( $ada_id )['stage'], $revision( $ada_id ) ], 'and nothing in the request was written' );
foreach ( [ 'kind' => [ 'kind' => 'organisation' ], 'emails' => [ 'emails' => [] ], 'languages' => [ 'languages' => [ 'fr' ] ], 'country' => [ 'country' => 'FR' ] ] as $field => $change ) {
    $refused = service()->update( contacts_policy( G, MOD ), $ada_id, $revision( $ada_id ), $change );
    check_same( [ $field ], $refused instanceof WP_Error ? $refused->get_error_data()['fields'] : null, "{$field} is refused" );
}
$refused = service()->update( contacts_policy( G, MOD ), $foundation_id, $revision( $foundation_id ), [ 'parent_id' => $own_org ] );
check_same( [ 'parent_id' ], $refused instanceof WP_Error ? $refused->get_error_data()['fields'] : null, 'an organisation mirror\'s parent is its source\'s' );

$changed = service()->update( contacts_policy( G, MOD ), $ada_id, $revision( $ada_id ), [ 'stage' => 'contacted', 'location' => 'Geneva' ] );
check( is_array( $changed ) && 'contacted' === contact_row( $ada_id )['stage'], 'what the source does not own is the group\'s to change' );

// Affiliations keep the source's own rows.
$provider_row = (int) $db->get_var( 'SELECT id FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . " WHERE person_id = {$ada_id} AND source = 'provider'" );
$changed = service()->update( contacts_policy( G, MOD ), $ada_id, $revision( $ada_id ), [ 'affiliations' => [ [ 'organisation_id' => $own_org, 'role_title' => 'Volunteer' ] ] ] );
check( is_array( $changed ), 'an editor adds the group\'s own affiliation to a mirror' );
check_same( [ [ $ada_id, $foundation_id, 'provider' ], [ $ada_id, $own_org, '' ] ], affiliation_rows( $ada_id ), 'beside the source\'s, which stays' );
$changed = service()->update( contacts_policy( G, MOD ), $ada_id, $revision( $ada_id ), [ 'affiliations' => [] ] );
check_same( [ [ $ada_id, $foundation_id, 'provider' ] ], affiliation_rows( $ada_id ), 'an empty list removes only the group\'s own' );
$refused = service()->update( contacts_policy( G, MOD ), $ada_id, $revision( $ada_id ), [ 'affiliations' => [ [ 'id' => $provider_row, 'organisation_id' => $foundation_id, 'role_title' => 'Director' ] ] ] );
check_same( [ 'contacts_field_official', [ 'affiliations' ] ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'ok', $refused instanceof WP_Error ? $refused->get_error_data()['fields'] : null ], 'naming the source\'s affiliation is refused' );
$changed = service()->update( contacts_policy( G, MOD ), $foundation_id, $revision( $foundation_id ), [ 'affiliations' => [] ] );
check( is_array( $changed ), 'the organisation\'s own list may be emptied' );
check_same( [ [ $ada_id, $foundation_id, 'provider' ] ], affiliation_rows( $foundation_id ), 'without touching the source\'s row' );
$refused = service()->update( contacts_policy( G, MOD ), $foundation_id, $revision( $foundation_id ), [ 'affiliations' => [ [ 'id' => $provider_row, 'person_id' => $ada_id, 'role_title' => '' ] ] ] );
check_error( $refused, 'contacts_field_official', 'and naming it from the organisation is refused too' );
check_same( 'Programme officer', $db->get_var( 'SELECT role_title FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . " WHERE id = {$provider_row}" ), 'the source\'s row is as it was' );

// =========================================================================
// The trash
// =========================================================================

foreach ( [ false, true ] as $never ) {
    $refused = service()->delete( contacts_policy( G, ADMIN ), $ada_id, $revision( $ada_id ), $never );
    check_same( [ 'contacts_official_record', 403 ], [ $refused instanceof WP_Error ? $refused->get_error_code() : 'ok', $refused instanceof WP_Error ? $refused->get_error_data()['status'] : 0 ], 'a linked mirror cannot be moved to the trash' . ( $never ? ', even to never record again' : '' ) );
}
check_same( 'This record is shared from Fake records. A site administrator can stop sharing it with this group in Admin > Contacts.', $refused->get_error_message(), 'and the answer says who can stop sharing it' );
check_same( null, contact_row( $ada_id )['deleted_at'], 'it is not in the trash' );
check( is_array( service()->delete( contacts_policy( G, ADMIN ), $own_id, $revision( $own_id ) ) ), 'the group\'s own record goes to the trash as before' );

// =========================================================================
// A mirror that left, and its restore
// =========================================================================

$fake->in_scopes[ $ada ] = [];
check_same( 'ok', IARF_Group_Contacts_Reconcile::run_group( G, 200 )['status'], 'the reconcile runs after the person left the scope' );
check_same( 'departed', link_status( $ada_id ), 'the mirror left' );
check( null !== contact_row( $ada_id )['deleted_at'], 'to the trash' );

$trash = service()->list( contacts_policy( G, ADMIN ), [ 'trash' => true ] );
$summary = array_values( array_filter( $trash['items'], static fn( $item ) => $ada_id === (int) $item['id'] ) )[0] ?? [];
check_same( [ 'departed', '' ], [ $summary['official'] ?? null, $summary['primary_email'] ?? null ], 'the trash marks it departed, without its address' );
check( array_key_exists( $own_id, official_by_id( $trash ) ) && null === official_by_id( $trash )[ $own_id ], 'and the group\'s own record null' );
$ids = static fn( array $filters ) => array_map( static fn( $item ) => (int) $item['id'], service()->list( contacts_policy( G, ADMIN ), $filters + [ 'trash' => true ] )['items'] );
check_same( [ $own_id ], $ids( [ 'search' => 'ada@example.org' ] ), 'searching the trash for the address it hides finds the group\'s own record, not the departed mirror' );
check_same( [ $own_id ], $ids( [ 'language' => 'en' ] ), 'and so does filtering by the language it hides' );
check_same( [ $ada_id ], $ids( [ 'search' => 'Ada Ex' ] ), 'it is still found by its name' );

$fake->calls = [];
$record = service()->get( contacts_policy( G, ADMIN ), $ada_id );
check_same( [ 'Ada Example', [], [], '', [], '', '', [] ], [ $record['display_name'], $record['emails'], $record['phones'], $record['website'], $record['web_profiles'], $record['country'], $record['verified_month'], $record['languages'] ], 'a departed mirror shows its name and none of its source\'s details' );
check_same( [ 'badge' => 'Fake record', 'status' => 'departed', 'scopes' => [ 'UN Advocacy' ], 'owned' => [], 'url' => '', 'admin_only' => false, 'writable' => [], 'can_remove' => false ], $record['official'], 'nothing owned and no link to open' );
check_same( [], $fake->calls_of( 'record_url' ), 'so the provider is not asked for one' );
check_same( [ 'ada@example.org' ], addresses( $ada_id ), 'the details are hidden, not yet removed' );
check_error( service()->restore( contacts_policy( G, MEMBER ), $ada_id ), 'contacts_forbidden', 'a member cannot restore it' );

// Rows left as they were when the person departed: one the source owned, one the group added.
$now = IARF_Group_Contacts_Store::now();
$db->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $ada_id, 'organisation_id' => $foundation_id, 'role_title' => 'Programme officer', 'source' => 'provider', 'created_at' => $now, 'updated_at' => $now ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $ada_id, 'organisation_id' => $own_org, 'role_title' => 'Volunteer', 'source' => '', 'created_at' => $now, 'updated_at' => $now ] );
check_same( [ [ $ada_id, $foundation_id, 'provider' ], [ $ada_id, $own_org, '' ] ], affiliation_rows( $ada_id ), 'the departed person has a provider affiliation and one of the group\'s own' );
$before = $revision( $ada_id );
$restored = service()->restore( contacts_policy( G, ADMIN ), $ada_id );
check_same( "Restored as the group's own record. Its details from Fake records were removed.", $restored['notice'] ?? null, 'a manager restores it, told what was removed' );
$row = contact_row( $ada_id );
check_same( [ null, 'Ada Example', '[]', '[]', '', '', '', '[]', $before + 1 ], [ $row['deleted_at'], $row['display_name'], $row['phones'], $row['web_profiles'], $row['website'], $row['country'], $row['verified_month'], $row['languages'], (int) $row['revision'] ], 'out of the trash with every owned field cleared, its name kept, one revision on' );
check_same( [ [], [ [ $ada_id, $own_org, '' ] ] ], [ addresses( $ada_id ), affiliation_rows( $ada_id ) ], 'its addresses and the source\'s affiliation are gone; the group\'s own stays' );
check_same( 'remembered', link_status( $ada_id ), 'its link is remembered' );
check_same( [ 'object_id' => (string) $ada_id, 'changed_fields' => 'phones,web_profiles,website,country,verified_month,languages,emails,affiliations,official_removed' ], last_restore(), 'the restore is logged with what was removed' );
check_same( [ 'remembered', [], '' ], [ $restored['official']['status'], $restored['official']['owned'], $restored['official']['url'] ], 'the record reads as remembered, nothing owned' );
check_same( 'remembered', official_by_id( service()->list( contacts_policy( G, MEMBER ), [] ) )[ $ada_id ] ?? null, 'and is listed as remembered' );
$changed = service()->update( contacts_policy( G, MOD ), $ada_id, $revision( $ada_id ), [ 'display_name' => 'Ada Kept', 'emails' => [ [ 'email' => 'ada.kept@example.org' ] ] ] );
check( is_array( $changed ) && 'Ada Kept' === contact_row( $ada_id )['display_name'], 'the group now changes it as its own' );

$restored_own = service()->restore( contacts_policy( G, ADMIN ), $own_id );
check( is_array( $restored_own ) && ! array_key_exists( 'notice', $restored_own ), 'the group\'s own record comes back as before, without a notice' );
check_same( [ 'object_id' => (string) $own_id, 'changed_fields' => '' ], last_restore(), 'logged with no fields' );

// An organisation that left hides its source's parent, and loses it on restore.
check_same( 'Umbrella Network', service()->get( contacts_policy( G, ADMIN ), $foundation_id )['parent']['display_name'] ?? null, 'a linked organisation shows its parent' );
$fake->in_scopes[ $foundation ] = [];
IARF_Group_Contacts_Reconcile::run_group( G, 200 );
check_same( 'departed', link_status( $foundation_id ), 'the organisation left' );
check_same( [ null, (string) $umbrella_id ], [ service()->get( contacts_policy( G, ADMIN ), $foundation_id )['parent'], contact_row( $foundation_id )['parent_id'] ], 'its single read shows no parent while the row keeps it' );
$restored = service()->restore( contacts_policy( G, ADMIN ), $foundation_id );
check_same( [ null, null ], [ contact_row( $foundation_id )['parent_id'], $restored['parent'] ], 'restoring it clears the parent its source owned' );
check( str_contains( (string) last_restore()['changed_fields'], 'parent_id' ), 'and logs it' );

// =========================================================================
// When the provider is gone
// =========================================================================

$GLOBALS['fixture_hooks'][ IARF_Group_Contacts_Providers::REGISTER_ACTION ] = [];
IARF_Group_Contacts_Providers::reset_for_tests();
$record = service()->get( contacts_policy( G, MEMBER ), $umbrella_id );
check_same( [ 'Official record', 'linked', '' ], [ $record['official']['badge'], $record['official']['status'], $record['official']['url'] ], 'a mirror whose provider is not registered shows the Network\'s badge and no link' );
$refused = service()->delete( contacts_policy( G, ADMIN ), $umbrella_id, $revision( $umbrella_id ) );
check_same( 'This record is shared from Official records. A site administrator can stop sharing it with this group in Admin > Contacts.', $refused instanceof WP_Error ? $refused->get_error_message() : '', 'and the trash refusal names the Network\'s words for it' );

finish( 'group_contacts_mirrors_test' );
