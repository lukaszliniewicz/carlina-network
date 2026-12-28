<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * A contacts write that fails part way: everything it wrote is rolled back,
 * the caller gets the storage error, and the log names where the failure was
 * raised, never its text, which may hold a record's words.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-store.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-schema.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-records-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-privacy.php';

const G = 31;
const ADMIN = 1;
const MEMBER = 2;

function service(): IARF_Group_Contacts_Records_Service {
    static $service = null;
    return $service ??= new IARF_Group_Contacts_Records_Service();
}

$db = contacts_world();
contacts_group( G );

$log_file = tempnam( sys_get_temp_dir(), 'contacts-log-' );
ini_set( 'error_log', $log_file );

// A programming error inside a write: the change row written first must not survive it.
$changes = IARF_Group_Contacts_Schema::table( 'changes' );
$changes_before = $db->count( $changes );
$raised_at = 0;
$result = IARF_Group_Contacts_Store::transaction( function () use ( &$raised_at ) {
    IARF_Group_Contacts_Store::log_change( G, 'contact', 1, 'create', [ 'name' ], 1, 'app' );
    $raised_at = __LINE__ + 1;
    throw new RuntimeException( 'Ann Example at 12 Oak Road' );
} );
check_error( $result, 'contacts_storage_unavailable', 'a failed write answers the storage error' );
check_same( $changes_before, $db->count( $changes ), 'a failed write leaves no change row behind' );

$logged = (string) file_get_contents( $log_file );
check( str_contains( $logged, 'RuntimeException' ), 'the log names the class that failed' );
check( str_contains( $logged, __FILE__ . ':' . $raised_at ), 'the log names the file and line where it was raised' );
check( ! str_contains( $logged, 'Ann Example' ) && ! str_contains( $logged, 'Oak Road' ), 'the log never holds the failure text' );
unlink( $log_file );

// The daily purge of old history removes an entry's links and audience first. When its
// last delete fails, those rows must come back with the entry they belong to.
$db = contacts_world();
contacts_group( G );
$contact = contacts_record( G, 'Ann Example' );
$entry = contacts_entry( G, $contact, 'Called about the room', [
    'deleted_at' => '2000-01-01 00:00:00',
    'view'       => [ 'roles' => [ 'members' ], 'users' => [] ],
] );
$links = IARF_Group_Contacts_Schema::table( 'links' );
$audiences = IARF_Group_Contacts_Schema::table( 'audiences' );
$entries = IARF_Group_Contacts_Schema::table( 'entries' );
$db->insert( $links, [
    'group_id'    => G,
    'owner_type'  => 'entry',
    'owner_id'    => $entry,
    'target_type' => 'url',
    'target_ref'  => 'https://example.org/room',
    'label'       => 'Room',
    'created_by'  => 1,
    'created_at'  => IARF_Group_Contacts_Store::now(),
] );
$link_rows = "owner_type = 'entry' AND owner_id = {$entry}";
$audience_rows = "object_type = 'entry' AND object_id = {$entry}";
check_same( 1, $db->count( $links, $link_rows ), 'the trashed entry starts with its link' );
check_same( 1, $db->count( $audiences, $audience_rows ), 'the trashed entry starts with its audience' );

$db->fail_sql = "DELETE FROM {$entries} WHERE id IN";
$service = new IARF_Group_Contacts_Records_Service();
$service->purge_trash( 0 );
check_same( 1, $db->count( $entries, "id = {$entry}" ), 'a failed purge keeps the entry it could not delete' );
check_same( 1, $db->count( $links, $link_rows ), 'a failed purge keeps the link of the entry it kept' );
check_same( 1, $db->count( $audiences, $audience_rows ), 'a failed purge keeps the audience of the entry it kept' );

$service->purge_trash( 0 );
check_same( 0, $db->count( $entries, "id = {$entry}" ), 'a later purge removes the trashed entry' );
check_same( 0, $db->count( $links, $link_rows ), 'a later purge removes its link' );
check_same( 0, $db->count( $audiences, $audience_rows ), 'a later purge removes its audience' );

// An edit that cannot write its labels or addresses must not keep the rest of the edit.
$db = contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
$sensitive = contacts_label( G, 'Sensitive', [ 'view' => [ 'users' => [ MEMBER ] ], 'edit' => [ 'users' => [ MEMBER ] ] ] );
$admin = contacts_policy( G, ADMIN );
$contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
$label_map = IARF_Group_Contacts_Schema::table( 'label_map' );
$emails = IARF_Group_Contacts_Schema::table( 'emails' );
$name_of = static function ( int $id ) use ( $db, $contacts ): string {
    return (string) $db->get_var( "SELECT display_name FROM {$contacts} WHERE id = {$id}" );
};

// A restricting label that cannot be added: the rename goes with it.
$plain = (int) service()->create( $admin, [ 'display_name' => 'Ann Example' ] )['id'];
$db->fail_sql = 'INSERT IGNORE INTO';
$saved = service()->update( $admin, $plain, 1, [ 'display_name' => 'Ann Renamed', 'labels' => [ $sensitive ] ] );
check_error( $saved, 'contacts_storage_unavailable', 'a label that cannot be added fails the edit' );
check_same( 'Ann Example', $name_of( $plain ), 'a failed label add keeps the name as it was' );
check_same( 0, $db->count( $label_map, "contact_id = {$plain} AND label_id = {$sensitive}" ), 'a failed label add leaves no label behind' );

// A restricting label that cannot be removed stays on the record.
$held = (int) service()->create( $admin, [ 'display_name' => 'Ben Example', 'labels' => [ $sensitive ] ] )['id'];
check_same( 1, $db->count( $label_map, "contact_id = {$held} AND label_id = {$sensitive}" ), 'the label is on the record before the failed removal' );
$db->fail_sql = "DELETE FROM {$label_map} WHERE contact_id = {$held}";
$saved = service()->update( $admin, $held, 1, [ 'labels' => [] ] );
check_error( $saved, 'contacts_storage_unavailable', 'a label that cannot be removed fails the edit' );
check_same( 1, $db->count( $label_map, "contact_id = {$held} AND label_id = {$sensitive}" ), 'a failed removal keeps the label' );

// Addresses that cannot be replaced: the old address stays and the rename goes with it.
$mailed = (int) service()->create( $admin, [ 'display_name' => 'Cy Example', 'emails' => [ [ 'email' => 'cy@example.org' ] ] ] )['id'];
$db->fail_sql = "DELETE FROM {$emails}";
$saved = service()->update( $admin, $mailed, 1, [ 'display_name' => 'Cy Renamed', 'emails' => [ [ 'email' => 'new@example.org' ] ] ] );
check_error( $saved, 'contacts_storage_unavailable', 'addresses that cannot be replaced fail the edit' );
check_same( 'Cy Example', $name_of( $mailed ), 'a failed address replacement keeps the name as it was' );
check_same( 1, $db->count( $emails, "contact_id = {$mailed} AND email = 'cy@example.org'" ), 'a failed address replacement keeps the old address' );
check_same( 0, $db->count( $emails, "contact_id = {$mailed} AND email = 'new@example.org'" ), 'a failed address replacement adds no new address' );

// An erasure whose record read fails has not finished: it keeps what it found and asks for another try.
$db = contacts_world();
contacts_group( G );
$person = contacts_record( G, 'Ann Example' );
$emails = IARF_Group_Contacts_Schema::table( 'emails' );
$db->insert( $emails, [ 'contact_id' => $person, 'group_id' => G, 'email' => 'ann@example.org', 'label' => '', 'is_primary' => 1 ] );
$db->fail_sql = 'SELECT DISTINCT c.id';
$erased = IARF_Group_Contacts_Privacy::erase( 'ann@example.org' );
check( true === $erased['items_retained'], 'a failed read of the records reports that something is kept' );
check( [] !== $erased['messages'], 'a failed read of the records asks for another try' );
check_same( 1, $db->count( $emails, "contact_id = {$person}" ), 'a failed read of the records erases nothing' );

// The same for the read of an organisation's addresses.
$db = contacts_world();
contacts_group( G );
$office = contacts_record( G, 'Office Example', [ 'kind' => 'organisation' ] );
$emails = IARF_Group_Contacts_Schema::table( 'emails' );
$db->insert( $emails, [ 'contact_id' => $office, 'group_id' => G, 'email' => 'ann@example.org', 'label' => '', 'is_primary' => 1 ] );
$db->fail_sql = 'SELECT id, is_primary FROM';
$erased = IARF_Group_Contacts_Privacy::erase( 'ann@example.org' );
check( true === $erased['items_retained'], 'a failed read of an organisation\'s addresses reports that something is kept' );
check( [] !== $erased['messages'], 'a failed read of an organisation\'s addresses asks for another try' );
check_same( 1, $db->count( $emails, "contact_id = {$office}" ), 'a failed read of an organisation\'s addresses erases nothing' );

finish( 'group contacts write failures' );
