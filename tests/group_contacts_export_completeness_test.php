<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The personal data export lists what the erasure removes with a record: the
 * note on each affiliation, and the label and target of every link kept on the
 * record and on its history entries.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-privacy.php';

const G = 5;

$db = contacts_world();
contacts_group( G );
$jane = contacts_record( G, 'Jane Example' );
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $jane, 'group_id' => G, 'email' => 'jane@example.org', 'is_primary' => 1 ] );

$trust = contacts_record( G, 'Acme Trust' );
$db->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'kind' => 'organisation' ], [ 'id' => $trust ] );
$now = IARF_Group_Contacts_Store::now();
$db->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [
    'group_id'        => G,
    'person_id'       => $jane,
    'organisation_id' => $trust,
    'role_title'      => 'Trustee',
    'is_current'      => 1,
    'note'            => 'Joined the finance committee in spring',
    'created_at'      => $now,
    'updated_at'      => $now,
] );

$db->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id'    => G,
    'owner_type'  => 'contact',
    'owner_id'    => $jane,
    'target_type' => 'url',
    'target_ref'  => 'https://example.org/jane-profile',
    'label'       => 'Profile page',
    'created_at'  => $now,
] );
$call = contacts_entry( G, $jane, 'Called about the spring event' );
$db->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id'    => G,
    'owner_type'  => 'entry',
    'owner_id'    => $call,
    'target_type' => 'url',
    'target_ref'  => 'https://example.org/event-notes',
    'label'       => 'Event notes',
    'created_at'  => $now,
] );

$export = IARF_Group_Contacts_Privacy::export( 'jane@example.org' );
$record = array_values( array_filter( $export['data'], static fn( $item ) => 'group-contact-' . $jane === $item['item_id'] ) );
$entry = array_values( array_filter( $export['data'], static fn( $item ) => 'group-contact-entry-' . $call === $item['item_id'] ) );

/** The values of one field of one item, as the export shows them. */
function field_values( array $item, string $name ): array {
    return array_values( array_map( static fn( $field ) => $field['value'], array_filter( $item['data'], static fn( $field ) => $field['name'] === $name ) ) );
}

check_same( 1, count( $record ), 'the person record is exported' );
check_same( [ 'Trustee at Acme Trust' ], field_values( $record[0] ?? [ 'data' => [] ], 'Role at organisation' ), 'the affiliation is exported with its role' );
check_same( [ 'Joined the finance committee in spring' ], field_values( $record[0] ?? [ 'data' => [] ], 'Affiliation note' ), 'and with its note' );
check_same( [ 'Profile page' ], field_values( $record[0] ?? [ 'data' => [] ], 'Link label' ), 'the record\'s link is exported with its label' );
check_same( [ 'https://example.org/jane-profile' ], field_values( $record[0] ?? [ 'data' => [] ], 'Link target' ), 'and with its target' );
check_same( 1, count( $entry ), 'the history entry is exported' );
check_same( [ 'Event notes' ], field_values( $entry[0] ?? [ 'data' => [] ], 'Link label' ), 'the entry\'s link is exported with its label' );
check_same( [ 'https://example.org/event-notes' ], field_values( $entry[0] ?? [ 'data' => [] ], 'Link target' ), 'and with its target' );

finish( 'group_contacts_export_completeness_test' );
