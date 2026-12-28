<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The suppression key is derived from AUTH_KEY only when that is a real salt: not the placeholder that
 * wp-config-sample.php ships, not too short, and not a copy of another salt.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-suppression.php';

foreach ( [ 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ] as $index => $name ) {
    if ( ! defined( $name ) ) define( $name, 'fixture-other-salt-number-' . $index . '-0123456789' );
}

check( ! IARF_Group_Contacts_Suppression::usable_salt( 'put your unique phrase here' ), 'the placeholder of the sample configuration is not a salt' );
check( ! IARF_Group_Contacts_Suppression::usable_salt( 'too-short' ), 'a salt under sixteen characters is not a salt' );
check( ! IARF_Group_Contacts_Suppression::usable_salt( (string) constant( 'NONCE_KEY' ) ), 'a salt copied from another salt is not a salt' );
check( IARF_Group_Contacts_Suppression::usable_salt( (string) constant( 'AUTH_KEY' ) ), 'a distinct salt of sixteen characters or more is a salt' );
check_same( 'derived', IARF_Group_Contacts_Suppression::key_status()['source'], 'the fixture key is derived, as before' );

finish( 'group_contacts_suppression_salt_test' );
