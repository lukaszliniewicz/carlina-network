<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The change log's vocabulary: every action and field the server writes is named
 * in IARF_Group_Contacts_Store::CHANGE_ACTIONS and CHANGE_FIELDS, the record field
 * lists the server keeps itself are inside those, and the change log screen is
 * tested against the same list, from tests/fixtures/change-log-vocabulary.json.
 *
 *   php tests/group_contacts_change_vocabulary_test.php
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require_once "{$inc}/contacts/class-group-contacts-records-service.php";
require_once "{$inc}/contacts/class-group-contacts-mirror-writer.php";
require_once "{$inc}/contacts/class-group-contacts-provider-calls.php";

$actions = IARF_Group_Contacts_Store::CHANGE_ACTIONS;
$fields  = IARF_Group_Contacts_Store::CHANGE_FIELDS;

check_same( [ 'contact', 'entry', 'label', 'settings' ], array_keys( $actions ), 'the change log names four kinds of object' );
foreach ( $actions as $kind => $names ) {
    check_same( array_values( array_unique( $names ) ), $names, "$kind actions are listed once each" );
}
check_same( array_values( array_unique( $fields ) ), $fields, 'each change-log field is listed once' );

// A field the server's own lists write is named too, so a new one cannot go unnamed.
$own = array_merge(
    IARF_Group_Contacts_Records_Service::FIELDS,
    IARF_Group_Contacts_Mirror_Writer::OWNED,
    IARF_Group_Contacts_Provider_Calls::WRITE_KEYS
);
foreach ( $own as $field ) {
    check( in_array( $field, $fields, true ), "the change log names the record field $field" );
}

// The change log screen is tested against this list, from a fixture kept beside this test.
$fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/change-log-vocabulary.json' ), true );
check_same( [ 'actions' => $actions, 'fields' => $fields ], $fixture, 'the fixture is the server list' );

finish( 'group_contacts_change_vocabulary_test' );
