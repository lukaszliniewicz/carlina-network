<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Erasing a person blanks the name that a provider gave each sharing row
 * naming the person's record. The rows keep their decisions, and the export
 * lists those decisions, with the names, before the erasure.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-privacy.php';

const SHARED_GROUP = 5;
const KEPT_OUT_GROUP = 6;

$db = contacts_world();
contacts_group( SHARED_GROUP );
contacts_group( KEPT_OUT_GROUP );

$erin = contacts_record( SHARED_GROUP, 'Erin Example' );
$now = IARF_Group_Contacts_Store::now();
$db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $erin, 'group_id' => SHARED_GROUP, 'email' => 'erin@example.org', 'is_primary' => 1 ] );
$db->insert( IARF_Group_Contacts_Schema::table( 'external_links' ), [
    'contact_id'    => $erin,
    'group_id'      => SHARED_GROUP,
    'provider'      => 'fake',
    'external_type' => 'contact',
    'external_id'   => '77',
    'status'        => 'linked',
    'linked_at'     => $now,
] );

$sharing = IARF_Group_Contacts_Schema::table( 'sharing' );
$rows = [
    [ SHARED_GROUP, 'include', 'Erin Example', '77' ],
    [ KEPT_OUT_GROUP, 'exclude', 'Erin Example', '77' ],
    [ SHARED_GROUP, 'include', 'Other Person', '78' ],
];
foreach ( $rows as [ $group_id, $mode, $name, $external_id ] ) {
    $db->insert( $sharing, [
        'group_id'      => $group_id,
        'provider'      => 'fake',
        'external_type' => 'contact',
        'external_id'   => $external_id,
        'mode'          => $mode,
        'display_name'  => $name,
        'created_at'    => $now,
    ] );
}

/** The name and the decision of each sharing row, by external id and group. */
function sharing_state( string $external_id ): array {
    global $wpdb;
    return $wpdb->get_results( $wpdb->prepare(
        'SELECT group_id, mode, display_name FROM ' . IARF_Group_Contacts_Schema::table( 'sharing' ) . ' WHERE external_id = %s ORDER BY id ASC',
        $external_id
    ), ARRAY_A );
}

$export = IARF_Group_Contacts_Privacy::export( 'erin@example.org' );
$exported = json_encode( $export['data'] );
check( str_contains( (string) $exported, 'Erin Example' ), 'the export names the person in the sharing decisions' );
check( str_contains( (string) $exported, 'Shared with the group' ) && str_contains( (string) $exported, 'Kept out of the group' ), 'the export says what each decision was' );
check( ! str_contains( (string) $exported, 'Other Person' ), 'the export leaves out decisions about other people\'s records' );

$erasure = IARF_Group_Contacts_Privacy::erase( 'erin@example.org', 1 );
check_same( true, $erasure['done'], 'the erasure finishes on the first page' );

$after = sharing_state( '77' );
check_same( [ SHARED_GROUP, KEPT_OUT_GROUP ], array_map( static fn( $row ) => (int) $row['group_id'], $after ), 'the rows that name the person are kept, so the decisions stay' );
check_same( [ 'include', 'exclude' ], array_column( $after, 'mode' ), 'with their decisions' );
check_same( [ '', '' ], array_column( $after, 'display_name' ), 'and without the name the provider gave them' );
check_same( [ 'Other Person' ], array_column( sharing_state( '78' ), 'display_name' ), 'a row about another person keeps its name' );
check_same( [], IARF_Group_Contacts_Privacy::export( 'erin@example.org' )['data'], 'nothing is exported once the person is erased' );

finish( 'group_contacts_erasure_sharing_test' );
