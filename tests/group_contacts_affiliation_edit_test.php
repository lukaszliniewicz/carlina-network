<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * An affiliation belongs to two records. A member changes one only when they may also edit the record at its other
 * end; a refusal names that record only to someone who may see it; and a change to the other record is recorded
 * there, with a new revision.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-records-service.php';

const G = 5;
const MEMBER = 3;
const NAMED = 4;

function service(): IARF_Group_Contacts_Records_Service {
    return new IARF_Group_Contacts_Records_Service();
}

/** @return array<int,array<string,mixed>> */
function affiliations_of( int $person ): array {
    global $wpdb;
    return (array) $wpdb->get_results( 'SELECT id, organisation_id, role_title FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . ' WHERE person_id = ' . $person . ' ORDER BY id', ARRAY_A );
}

/** @return string[] The roles of a person's affiliations, sorted. */
function roles_of( int $person ): array {
    $roles = array_column( affiliations_of( $person ), 'role_title' );
    sort( $roles );
    return $roles;
}

function count_rows( string $table, string $where ): int {
    global $wpdb;
    return $wpdb->count( IARF_Group_Contacts_Schema::table( $table ), $where );
}

function revision_of( int $contact_id ): int {
    global $wpdb;
    return (int) $wpdb->get_var( 'SELECT revision FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id );
}

/** @return string[] The changed fields of each history entry the record has. */
function history_fields( int $contact_id ): array {
    global $wpdb;
    return array_map( static function ( $row ) {
        return (string) $row['changed_fields'];
    }, (array) $wpdb->get_results( 'SELECT changed_fields FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . " WHERE object_type = 'contact' AND object_id = " . $contact_id . ' ORDER BY id', ARRAY_A ) );
}

function link_affiliation( int $person, int $organisation, string $role ): int {
    global $wpdb;
    $now = IARF_Group_Contacts_Store::now();
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [
        'group_id'        => G,
        'person_id'       => $person,
        'organisation_id' => $organisation,
        'role_title'      => $role,
        'is_current'      => 1,
        'note'            => '',
        'created_by'      => MEMBER,
        'created_at'      => $now,
        'updated_by'      => MEMBER,
        'updated_at'      => $now,
    ] );
    return (int) $wpdb->insert_id;
}

contacts_world();
contacts_group( G );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_configure( G, [], [
    'view' => [ 'roles' => [ 'members' ] ],
    'edit' => [ 'roles' => [ 'members' ] ],
] );

// The label lets only NAMED edit what carries it; a member still sees the record.
$editors     = contacts_label( G, 'Editors only', [ 'edit' => [ 'users' => [ NAMED ] ] ] );
$person      = contacts_record( G, 'Open person' );
$second      = contacts_record( G, 'Second person' );
$open_org    = contacts_record( G, 'Acme Ltd', [ 'kind' => 'organisation' ] );
$locked_org  = contacts_record( G, 'Locked Trust', [ 'kind' => 'organisation', 'labels' => [ $editors ] ] );
$member      = contacts_policy( G, MEMBER );
$named       = contacts_policy( G, NAMED );

// 1. A member cannot add an affiliation to a record they may not edit. Nothing is written, not even for the person.
$revision = (int) service()->get( $member, $person )['revision'];
$refused  = service()->update( $member, $person, $revision, [ 'affiliations' => [ [ 'organisation_id' => $locked_org, 'role_title' => 'Trustee' ] ] ] );
check_error( $refused, 'contacts_other_end_locked', 'a member cannot add an affiliation to a record they may not edit' );
check( $refused instanceof WP_Error && str_contains( $refused->get_error_message(), 'Locked Trust' ), 'the refusal names the record, which this member may see' );
check_same( [], affiliations_of( $person ), 'and the person gets no affiliation' );
check_same( $revision, revision_of( $person ), 'and no new revision' );

// 2. An affiliation to a record the member may edit is written, and the other record takes a revision and a history entry.
$open_before = revision_of( $open_org );
$saved = service()->update( $member, $person, (int) service()->get( $member, $person )['revision'], [ 'affiliations' => [ [ 'organisation_id' => $open_org, 'role_title' => 'Treasurer' ] ] ] );
check( ! is_wp_error( $saved ), 'a member adds an affiliation to a record they may edit: ' . ( is_wp_error( $saved ) ? $saved->get_error_message() : '' ) );
check_same( [ 'Treasurer' ], array_column( affiliations_of( $person ), 'role_title' ), 'the affiliation is written for the person' );
check_same( $open_before + 1, revision_of( $open_org ), 'the organisation gets a new revision' );
check( in_array( 'affiliations', history_fields( $open_org ), true ), 'and a history entry that names its affiliations' );

// 3. A person who may edit the locked record may change its affiliation, which is then recorded against it.
$locked_before = revision_of( $locked_org );
$by_named = service()->update( $named, $person, (int) service()->get( $named, $person )['revision'], [
    'affiliations' => [ [ 'organisation_id' => $locked_org, 'role_title' => 'Trustee' ] ],
] );
check( ! is_wp_error( $by_named ), 'an editor of the locked record can add the affiliation: ' . ( is_wp_error( $by_named ) ? $by_named->get_error_message() : '' ) );
check_same( $locked_before + 1, revision_of( $locked_org ), 'the locked record then takes the revision' );
check( in_array( 'affiliations', history_fields( $locked_org ), true ), 'and the history entry' );

// 4. An affiliation that already exists to a locked record stays as it is when the list is sent back unchanged.
$existing = link_affiliation( $second, $locked_org, 'Trustee' );
$kept = service()->update( $member, $second, (int) service()->get( $member, $second )['revision'], [
    'affiliations' => [
        [ 'id' => $existing, 'organisation_id' => $locked_org, 'role_title' => 'Trustee', 'is_current' => true, 'note' => '' ],
        [ 'organisation_id' => $open_org, 'role_title' => 'Advisor' ],
    ],
] );
check( ! is_wp_error( $kept ), 'a list that keeps a locked affiliation unchanged is saved: ' . ( is_wp_error( $kept ) ? $kept->get_error_message() : '' ) );
check_same( [ 'Advisor', 'Trustee' ], roles_of( $second ), 'and both are on the person' );

// 5. Changing the role of that locked affiliation is refused, and so is removing it.
$changed_role = service()->update( $member, $second, (int) service()->get( $member, $second )['revision'], [
    'affiliations' => [ [ 'id' => $existing, 'organisation_id' => $locked_org, 'role_title' => 'Chair', 'is_current' => true, 'note' => '' ] ],
] );
check_error( $changed_role, 'contacts_other_end_locked', 'a member cannot change the role of an affiliation to a record they may not edit' );
$removed = service()->update( $member, $second, (int) service()->get( $member, $second )['revision'], [ 'affiliations' => [] ] );
check_error( $removed, 'contacts_other_end_locked', 'a member cannot remove an affiliation to a record they may not edit' );
check_same( [ 'Advisor', 'Trustee' ], roles_of( $second ), 'and the affiliations stay as they were' );

// 6. A new record cannot be created with an affiliation to a locked record, and the record is not written either.
$created = service()->create( $member, [
    'display_name' => 'New trustee',
    'kind'         => 'person',
    'affiliations' => [ [ 'organisation_id' => $locked_org, 'role_title' => 'Trustee' ] ],
] );
check_error( $created, 'contacts_other_end_locked', 'a member cannot create a person with an affiliation to a record they may not edit' );
check_same( 0, count_rows( 'contacts', 'group_id = ' . G . " AND display_name = 'New trustee'" ), 'and the person is not written' );

$created_open = service()->create( $member, [
    'display_name' => 'New treasurer',
    'kind'         => 'person',
    'affiliations' => [ [ 'organisation_id' => $open_org, 'role_title' => 'Treasurer' ] ],
] );
check( ! is_wp_error( $created_open ), 'a member creates a person with an affiliation to a record they may edit' );
check( ! is_wp_error( $created_open ) && revision_of( $open_org ) > $open_before + 1, 'and the organisation takes another revision' );

finish( 'group_contacts_affiliation_edit_test' );
