<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Lifecycle and privacy: named access ends with a membership, a deleted
 * account leaves no trace as lead or author, a deleted group takes its
 * directory, the trash empties, and WordPress's export and erase tools cover
 * the people in the directory without exposing anyone else.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-lifecycle.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-privacy.php';

const G = 5;
const H = 6;
const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const NAMED = 4;
const LEAVER = 5;
const BANNED = 6;
const REMOVED = 7;
const OTHER = 112;
const ACCOUNT = 12;

/** Stands in for the records service another packet writes; records the call it receives. */
final class IARF_Group_Contacts_Records_Service {
    /** @var int[] */
    public static array $purge_calls = [];

    public function purge_trash( int $days ): int {
        self::$purge_calls[] = $days;
        return 0;
    }
}

/** Audience rows of one group naming one person, optionally of one object type. */
function named_rows( int $group_id, int $user_id, string $object_type = '' ): int {
    global $wpdb;
    $where = 'group_id = ' . (int) $group_id . " AND principal_type = 'user' AND principal = '" . (int) $user_id . "'";
    if ( '' !== $object_type ) $where .= " AND object_type = '" . $object_type . "'";
    return $wpdb->count( IARF_Group_Contacts_Schema::table( 'audiences' ), $where );
}

/** Audience rows in every group naming one person. */
function named_rows_anywhere( int $user_id ): int {
    global $wpdb;
    return $wpdb->count( IARF_Group_Contacts_Schema::table( 'audiences' ), "principal_type = 'user' AND principal = '" . (int) $user_id . "'" );
}

/** @return array<string,mixed>|null */
function contact_row( int $contact_id ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare(
        'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = %d',
        $contact_id
    ), ARRAY_A );
    return is_array( $row ) ? $row : null;
}

/** @return array<string,mixed>|null The latest change row of this group with this action. */
function change_row( int $group_id, string $action ): ?array {
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare(
        'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' WHERE group_id = %d AND action = %s ORDER BY id DESC LIMIT 1',
        $group_id,
        $action
    ), ARRAY_A );
    return is_array( $row ) ? $row : null;
}

/** @return array<int,array<string,mixed>> Export items of one of the two export groups. */
function export_items( array $export, string $group_id ): array {
    return array_values( array_filter( $export['data'], static function ( $item ) use ( $group_id ) {
        return $group_id === $item['group_id'];
    } ) );
}

/** @return array<string,mixed>|null */
function export_item( array $export, string $item_id ): ?array {
    foreach ( $export['data'] as $item ) {
        if ( $item_id === $item['item_id'] ) return $item;
    }
    return null;
}

/** @return array<string,string[]> Name to every value exported under it. */
function item_values( array $item ): array {
    $values = [];
    foreach ( $item['data'] as $datum ) $values[ $datum['name'] ][] = $datum['value'];
    return $values;
}

function item_value( array $item, string $name ): string {
    return item_values( $item )[ $name ][0] ?? '';
}

// --- 1. Leaving, removal and bans end named access ------------------------

contacts_world();
contacts_group( G, [ 'name' => 'Alpha group' ] );
contacts_group( H, [ 'name' => 'Beta group' ] );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MOD, 'mod' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_member( G, LEAVER );
contacts_member( G, BANNED, 'banned' );
contacts_member( G, REMOVED );
contacts_member( H, ADMIN, 'admin' );
contacts_member( H, LEAVER );
contacts_user( OTHER, 'Other Person' );

contacts_configure( G, [], [
    'view'   => [ 'roles' => [ 'members' ] ],
    'edit'   => [ 'roles' => [ 'moderators' ] ],
    'manage' => [ 'users' => [ LEAVER, ADMIN ] ],
] );
contacts_configure( H, [], [ 'view' => [ 'roles' => [ 'members' ] ] ] );

$label = contacts_label( G, 'Kept for two', [ 'view' => [ 'users' => [ LEAVER, NAMED ] ] ] );
$record = contacts_record( G, 'Leaver record', [ 'labels' => [ $label ], 'view' => [ 'users' => [ LEAVER, NAMED ] ] ] );
$entry = contacts_entry( G, $record, 'A conversation', [ 'view' => [ 'users' => [ LEAVER, NAMED ] ] ] );
$only_leaver = contacts_record( G, 'Only the leaver', [ 'view' => [ 'users' => [ LEAVER ] ] ] );
$entry_only = contacts_entry( G, $record, 'Only the leaver entry', [ 'view' => [ 'users' => [ LEAVER ] ] ] );
$ban_record = contacts_record( G, 'Ban record', [ 'view' => [ 'users' => [ BANNED ] ] ] );
$removed_record = contacts_record( G, 'Removed record', [ 'view' => [ 'users' => [ REMOVED ] ] ] );
$label_h = contacts_label( H, 'Kept here too', [ 'view' => [ 'users' => [ LEAVER ] ] ] );
$record_h = contacts_record( H, 'Beta record', [ 'labels' => [ $label_h ] ] );

check_same( 6, named_rows( G, LEAVER ), 'the leaver is named on group, label, record and entry audiences' );
check_same( 3, named_rows( G, NAMED ), 'and someone else is named beside them' );
check_same( 1, named_rows( H, LEAVER ), "the other group names the leaver too" );
check_same( true, contacts_policy( G, LEAVER )->can_view_contact( $record ), 'the leaver is a manager while a member' );
check_same( true, contacts_policy( G, LEAVER )->can_edit_contact( $record ), 'and may edit through the manage audience' );

$record_before = contact_row( $record );
$entry_before = $wpdb->get_row( $wpdb->prepare(
    'SELECT revision, updated_at FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = %d',
    $entry
), ARRAY_A );

// BuddyPress fires its removal hooks after the membership row is gone.
contacts_unmember( G, LEAVER );
IARF_Group_Contacts_Lifecycle::on_member_removed( (object) [ 'user_id' => LEAVER, 'group_id' => G ] );

check_same( 0, named_rows( G, LEAVER ), 'leaving deletes every audience row naming the person in that group' );
check_same( 0, named_rows( G, LEAVER, 'group' ), 'the group audience row is gone' );
check_same( 0, named_rows( G, LEAVER, 'label' ), 'so is the label one' );
check_same( 0, named_rows( G, LEAVER, 'contact' ), 'and the record ones' );
check_same( 0, named_rows( G, LEAVER, 'entry' ), 'and the entry ones' );
check_same( 1, named_rows( H, LEAVER ), 'and nothing in another group' );
check_same( [ 'roles' => [ 'members' ], 'users' => [] ], IARF_Group_Contacts_Store::audience( 'group', G, 'view' ), 'role rows are left alone' );
check_same( 3, named_rows( G, NAMED ), "and nothing naming anyone else" );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], IARF_Group_Contacts_Store::audience( 'contact', $record, 'view' ), 'the record keeps the remaining named person' );
check_same( IARF_Group_Contacts_Store::empty_audience(), IARF_Group_Contacts_Store::audience( 'contact', $only_leaver, 'view' ), 'a restriction whose only person left is empty' );
check_same( '1', (string) contact_row( $only_leaver )['view_restricted'], 'and stays a restriction, so it does not open' );
check_same( IARF_Group_Contacts_Store::empty_audience(), IARF_Group_Contacts_Store::audience( 'entry', $entry_only, 'view' ), 'an entry restriction is left empty as well' );
check_same( $record_before['revision'], contact_row( $record )['revision'], 'clearing access changes no revision' );
check_same( $record_before['updated_at'], contact_row( $record )['updated_at'], 'and no updated_at' );
$entry_after = $wpdb->get_row( $wpdb->prepare(
    'SELECT revision, updated_at FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = %d',
    $entry
), ARRAY_A );
check_same( $entry_before, $entry_after, 'and leaves the entry untouched' );
$cleared = change_row( G, 'access_cleared' );
check( is_array( $cleared ), 'clearing is logged' );
check_same( 'settings', $cleared['object_type'], 'against the settings' );
check_same( null, $cleared['object_id'], 'with no object id' );
check_same( 'audiences', $cleared['changed_fields'], 'naming the audiences only' );
check_same( (string) LEAVER, (string) $cleared['user_id'], 'for the person who left' );
check_same( 'system', $cleared['via'], 'as the system' );
check_same( null, change_row( H, 'access_cleared' ), 'and nothing is logged in the other group' );

// Rejoining does not restore access, because the rows are gone.
contacts_member( G, LEAVER );
check_same( false, contacts_policy( G, LEAVER )->can_view_contact( $record ), 'a rejoining person does not regain a record that named them' );
check_same( false, contacts_policy( G, LEAVER )->can_view_contact( $only_leaver ), 'nor one that named only them' );
check_same( true, contacts_policy( G, ADMIN )->can_view_contact( $only_leaver ), 'a manager still sees the restricted record' );
check_same( false, contacts_policy( G, MEMBER )->can_view_contact( $only_leaver ), 'a member does not' );
check_same( true, contacts_policy( G, ADMIN )->can_view_entry( $entry_only ), 'a manager still sees the restricted entry' );
check_same( false, contacts_policy( G, MEMBER )->can_view_entry( $entry_only ), 'a member does not' );

// A ban clears named access too.
IARF_Group_Contacts_Lifecycle::on_member_saved( (object) [ 'user_id' => BANNED, 'group_id' => G, 'is_banned' => 1 ] );
check_same( 0, named_rows( G, BANNED ), 'a ban deletes the named rows' );
check_same( '1', (string) contact_row( $ban_record )['view_restricted'], 'and keeps the record restricted' );
$ban_log = change_row( G, 'access_cleared' );
check_same( (string) BANNED, (string) $ban_log['user_id'], 'the ban is logged against the banned person' );

// A membership row deletion clears named access as well.
contacts_unmember( G, REMOVED );
IARF_Group_Contacts_Lifecycle::on_member_deleted( REMOVED, G );
check_same( 0, named_rows( G, REMOVED ), 'deleting a membership row clears named access' );
$removed_log = change_row( G, 'access_cleared' );
check_same( (string) REMOVED, (string) $removed_log['user_id'], 'and logs it against the person' );
check( null !== contact_row( $removed_record ), 'and leaves the record itself' );

// The clear reports what it removed, and only that.
$other_record = contacts_record( H, 'Other person record', [ 'view' => [ 'users' => [ OTHER, NAMED ] ], 'edit' => [ 'users' => [ OTHER ] ] ] );
check_same( 2, IARF_Group_Contacts_Lifecycle::clear_named_access( H, OTHER, 'left' ), 'the clear returns the number of rows deleted' );
check_same( 1, named_rows( H, NAMED ), 'and leaves rows naming others' );
check_same( 0, named_rows( H, OTHER ), "including another person's view row it just removed" );
check( null !== contact_row( $other_record ), 'the record stays' );

// --- 2. Losing a membership the hierarchy gave ends named access too -------

// The group hierarchy removes a row only when the person's last grant to the
// group has ended (for example when they leave the parent group, or an admin
// removes them through the Network), inside its own sync guard. That is a
// person leaving, and it clears named access like any other.
contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, LEAVER );
contacts_label( G, 'Sync label', [ 'view' => [ 'users' => [ LEAVER ] ] ] );
contacts_record( G, 'Sync record', [ 'view' => [ 'users' => [ LEAVER ] ] ] );

// A removal hook for someone who still holds a confirmed membership clears nothing.
IARF_Group_Contacts_Lifecycle::on_member_removed( (object) [ 'user_id' => LEAVER, 'group_id' => G ] );
IARF_Group_Contacts_Lifecycle::on_member_deleted( LEAVER, G );
check_same( 2, named_rows( G, LEAVER ), 'a removal event for someone still in the group clears nothing' );
check_same( null, change_row( G, 'access_cleared' ), 'and logs nothing' );

contacts_unmember( G, LEAVER );
IARF_Group_Contacts_Lifecycle::on_member_removed( (object) [ 'user_id' => LEAVER, 'group_id' => G ] );
check_same( 0, named_rows( G, LEAVER ), 'once the row is gone, whoever removed it, named access ends' );
check( is_array( change_row( G, 'access_cleared' ) ), 'and the clearing is logged' );

// --- 3. An ordinary save clears nothing -----------------------------------

contacts_world();
contacts_group( G );
contacts_member( G, MEMBER );
contacts_record( G, 'Saved record', [ 'view' => [ 'users' => [ MEMBER ] ] ] );
IARF_Group_Contacts_Lifecycle::on_member_saved( (object) [ 'user_id' => MEMBER, 'group_id' => G, 'is_banned' => 0 ] );
check_same( 1, named_rows( G, MEMBER ), 'a save of a member who is not banned clears nothing' );
check_same( null, change_row( G, 'access_cleared' ), 'and logs nothing' );

// --- 4. A deleted account -------------------------------------------------

contacts_world();
contacts_group( G, [ 'name' => 'Alpha group' ] );
contacts_group( H, [ 'name' => 'Beta group' ] );
contacts_member( G, ACCOUNT );
contacts_member( G, OTHER );
contacts_user( OTHER, 'Other Person' );
contacts_user( NAMED, 'Named Person' );
$now = IARF_Group_Contacts_Store::now();

$r1 = contacts_record( G, 'Lead by the account', [
    'lead_user_id' => ACCOUNT,
    'known_by'     => wp_json_encode( [ ACCOUNT, OTHER ] ),
    'created_by'   => ACCOUNT,
    'updated_by'   => ACCOUNT,
] );
$r2 = contacts_record( G, 'Lead by the other', [
    'lead_user_id' => OTHER,
    'known_by'     => wp_json_encode( [ OTHER ] ),
    'created_by'   => OTHER,
    'updated_by'   => OTHER,
] );
$e1 = contacts_entry( G, $r1, 'Together', [
    'participants' => wp_json_encode( [ ACCOUNT, OTHER ] ),
    'created_by'   => ACCOUNT,
    'updated_by'   => ACCOUNT,
] );
$e2 = contacts_entry( G, $r1, 'Only the other', [ 'participants' => wp_json_encode( [ OTHER ] ) ] );
$r3 = contacts_record( H, 'Trashed by the account', [
    'deleted_at' => $now,
    'deleted_by' => ACCOUNT,
    'created_by' => ACCOUNT,
] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [
    'group_id'        => G,
    'person_id'       => $r1,
    'organisation_id' => $r2,
    'created_by'      => ACCOUNT,
    'created_at'      => $now,
    'updated_by'      => ACCOUNT,
    'updated_at'      => $now,
] );
$label = contacts_label( G, 'Press' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'created_by' => ACCOUNT, 'updated_by' => ACCOUNT ], [ 'id' => $label ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id'    => G,
    'owner_type'  => 'contact',
    'owner_id'    => $r1,
    'target_type' => 'url',
    'target_ref'  => 'https://example.org',
    'created_by'  => ACCOUNT,
    'created_at'  => $now,
] );
contacts_configure( G );
contacts_configure( H );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'settings' ), [ 'updated_by' => ACCOUNT ], [ 'group_id' => G ] );
IARF_Group_Contacts_Store::replace_audience( G, 'contact', $r1, 'view', [ 'users' => [ ACCOUNT, NAMED ] ] );
IARF_Group_Contacts_Store::replace_audience( G, 'label', $label, 'view', [ 'users' => [ ACCOUNT ] ] );
IARF_Group_Contacts_Store::replace_audience( H, 'contact', $r3, 'view', [ 'users' => [ ACCOUNT, OTHER ] ] );
IARF_Group_Contacts_Store::replace_audience( H, 'group', H, 'manage', [ 'users' => [ ACCOUNT ] ] );
IARF_Group_Contacts_Store::log_change( G, 'contact', $r1, 'update', [ 'display_name' ], ACCOUNT, 'app' );
IARF_Group_Contacts_Store::log_change( H, 'entry', 9999, 'update', [ 'summary' ], ACCOUNT, 'app' );

$r1_before = contact_row( $r1 );
$r2_before = contact_row( $r2 );
$e1_before = $wpdb->get_row( $wpdb->prepare(
    'SELECT revision, updated_at FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = %d',
    $e1
), ARRAY_A );

IARF_Group_Contacts_Lifecycle::on_user_deleted( ACCOUNT );

check_same( null, contact_row( $r1 )['lead_user_id'], 'the deleted account stops being a lead' );
check_same( (string) OTHER, (string) contact_row( $r2 )['lead_user_id'], "and another person's lead stays" );
check_same( [ OTHER ], array_map( 'intval', IARF_Group_Contacts_Store::decode_list( contact_row( $r1 )['known_by'] ) ), 'the id leaves the known-by list and 112 stays' );
check_same( [ OTHER ], array_map( 'intval', IARF_Group_Contacts_Store::decode_list( contact_row( $r2 )['known_by'] ) ), 'a list without the id is untouched' );
check_same( [ OTHER ], array_map( 'intval', IARF_Group_Contacts_Store::decode_list( $wpdb->get_var( $wpdb->prepare(
    'SELECT participants FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = %d',
    $e1
) ) ) ), 'the id leaves the participants list' );
check_same( [ OTHER ], array_map( 'intval', IARF_Group_Contacts_Store::decode_list( $wpdb->get_var( $wpdb->prepare(
    'SELECT participants FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = %d',
    $e2
) ) ) ), 'and 112 survives a like match on 12' );
check_same( 0, named_rows_anywhere( ACCOUNT ), 'the id leaves every audience in every group' );
check_same( 1, named_rows( H, OTHER ), 'other named people stay' );
check_same( (string) 0, (string) contact_row( $r1 )['created_by'], 'authorship is zeroed' );
check_same( (string) 0, (string) contact_row( $r1 )['updated_by'], 'on both author columns' );
check_same( (string) OTHER, (string) contact_row( $r2 )['created_by'], "and nobody else's" );
check_same( '0', (string) contact_row( $r3 )['deleted_by'], 'a deleter id is zeroed' );
check_same( (string) 0, (string) $wpdb->get_var( 'SELECT created_by FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) ), 'affiliations lose the author' );
check_same( (string) 0, (string) $wpdb->get_var( $wpdb->prepare(
    'SELECT updated_by FROM ' . IARF_Group_Contacts_Schema::table( 'labels' ) . ' WHERE id = %d',
    $label
) ), 'labels lose the editor' );
check_same( (string) 0, (string) $wpdb->get_var( 'SELECT created_by FROM ' . IARF_Group_Contacts_Schema::table( 'links' ) ), 'links lose their author' );
check_same( (string) 0, (string) $wpdb->get_var( $wpdb->prepare(
    'SELECT updated_by FROM ' . IARF_Group_Contacts_Schema::table( 'settings' ) . ' WHERE group_id = %d',
    G
) ), 'the settings lose their editor' );
check_same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' WHERE user_id = ' . ACCOUNT ), 'the change log loses the actor id' );
check_same( $r1_before['revision'], contact_row( $r1 )['revision'], 'an account deletion changes no revision' );
check_same( $r1_before['updated_at'], contact_row( $r1 )['updated_at'], 'and no updated_at' );
check_same( $r2_before, contact_row( $r2 ), 'a record only another person touched is unchanged' );
$e1_after = $wpdb->get_row( $wpdb->prepare(
    'SELECT revision, updated_at FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = %d',
    $e1
), ARRAY_A );
check_same( $e1_before, $e1_after, 'an entry changes no revision or updated_at either' );
$g_log = change_row( G, 'member_cleared' );
check_same( 'settings', $g_log['object_type'], 'one row per affected group, against the settings' );
check_same( 'lead,known_by,participants,audiences,authors', $g_log['changed_fields'], 'naming what was cleared' );
check_same( (string) 0, (string) $g_log['user_id'], 'with no actor' );
check_same( 'system', $g_log['via'], 'as the system' );
check_same( 'audiences,authors', change_row( H, 'member_cleared' )['changed_fields'], 'each group names only what changed there' );

// --- 5. A deleted group ---------------------------------------------------

IARF_Group_Contacts_Lifecycle::on_group_deleted( G );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'contacts' ), 'group_id = ' . G ), 'deleting a group empties its records' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'entries' ), 'group_id = ' . G ), 'and its history' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'labels' ), 'group_id = ' . G ), 'and its labels' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'audiences' ), 'group_id = ' . G ), 'and its audiences' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'settings' ), 'group_id = ' . G ), 'and its settings' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'changes' ), 'group_id = ' . G ), 'and its change log' );
check_same( 1, $wpdb->count( IARF_Group_Contacts_Schema::table( 'contacts' ), 'group_id = ' . H ), "another group's directory stays" );

// --- 6. The daily job -----------------------------------------------------

contacts_world();
IARF_Group_Contacts_Lifecycle::maybe_schedule();
$scheduled = $GLOBALS['fixture_schedule'][ IARF_Group_Contacts_Lifecycle::DAILY_HOOK ] ?? null;
check( is_int( $scheduled ), 'the daily job is scheduled' );
check_same( 1, count( $GLOBALS['fixture_schedule'] ), 'once' );
check( abs( $scheduled - ( time() + 3600 ) ) <= 5, 'an hour from now' );
IARF_Group_Contacts_Lifecycle::maybe_schedule();
check_same( $scheduled, $GLOBALS['fixture_schedule'][ IARF_Group_Contacts_Lifecycle::DAILY_HOOK ], 'a second call leaves the schedule alone' );
IARF_Group_Contacts_Lifecycle::run_daily();
check_same( [ 30 ], IARF_Group_Contacts_Records_Service::$purge_calls, 'the daily job purges the trash after 30 days' );

// --- 7. Export ------------------------------------------------------------

contacts_world();
contacts_group( G, [ 'name' => 'Alpha group' ] );
contacts_group( H, [ 'name' => 'Beta group' ] );
contacts_member( G, ADMIN, 'admin' );
contacts_user( NAMED, 'Lead Person' );
contacts_user( MEMBER, 'Participant Person' );
contacts_user( OTHER, 'Known Person' );

$emails_table = IARF_Group_Contacts_Schema::table( 'emails' );
$record = contacts_record( G, 'Jane Example', [
    'stage'            => 'in_conversation',
    'location'         => 'Bristol',
    'country'          => 'United Kingdom',
    'website'          => 'https://jane.example.org',
    'phones'           => wp_json_encode( [ [ 'number' => '+44 117 000 0000', 'label' => 'work' ] ] ),
    'web_profiles'     => wp_json_encode( [ [ 'url' => 'https://social.example.org/jane', 'label' => 'Mastodon' ] ] ),
    'languages'        => wp_json_encode( [ 'en', 'pl' ] ),
    'contact_guidance' => 'Prefers Signal.',
    'notes'            => 'Met at the conference: <b>Jane</b> & "Mo".',
    'next_step'        => 'Send the invitation.',
    'next_step_due'    => '2026-12-20',
    'verified_month'   => '2026-05',
    'sources'          => 'Conference list, May 2026.',
    'lead_user_id'     => NAMED,
    'known_by'         => wp_json_encode( [ NAMED, MEMBER ] ),
] );
$wpdb->insert( $emails_table, [ 'contact_id' => $record, 'group_id' => G, 'email' => 'jane@example.org', 'label' => 'work', 'is_primary' => 1 ] );
$wpdb->insert( $emails_table, [ 'contact_id' => $record, 'group_id' => G, 'email' => 'jane.work@example.org', 'is_primary' => 0 ] );
$elsewhere = contacts_record( H, 'Jane Elsewhere' );
$wpdb->insert( $emails_table, [ 'contact_id' => $elsewhere, 'group_id' => H, 'email' => 'jane@example.org', 'is_primary' => 1 ] );
$organisation = contacts_record( G, 'Example Org', [ 'kind' => 'organisation' ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [
    'group_id'        => G,
    'person_id'       => $record,
    'organisation_id' => $organisation,
    'role_title'      => 'Trustee',
    'created_at'      => IARF_Group_Contacts_Store::now(),
    'updated_at'      => IARF_Group_Contacts_Store::now(),
] );
$label = contacts_label( G, 'Press' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $record, 'label_id' => $label ] );
$live_entry = contacts_entry( G, $record, 'Met at the fair', [
    'occurred_on'  => '2026-05-02',
    'kind'         => 'meeting',
    'participants' => wp_json_encode( [ MEMBER ] ),
] );
$deleted_entry = contacts_entry( G, $record, 'Deleted note', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
$restricted_entry = contacts_entry( G, $record, 'Restricted note', [ 'view' => [ 'users' => [ NAMED ] ] ] );
contacts_record( G, 'Secret Other Record', [ 'known_by' => wp_json_encode( [ MEMBER ] ) ] );
$org_only = contacts_record( H, 'Org Secret', [ 'kind' => 'organisation' ] );
$wpdb->insert( $emails_table, [ 'contact_id' => $org_only, 'group_id' => H, 'email' => 'orgonly@example.org', 'is_primary' => 1 ] );

$export = IARF_Group_Contacts_Privacy::export( 'Jane@Example.org' );
check_same( true, $export['done'], 'the only page is done' );
check_same( 2, count( export_items( $export, 'network-group-contacts' ) ), 'both person records with the address are exported' );
$item = export_item( $export, 'group-contact-' . $record );
check( is_array( $item ), 'the record item is named after it' );
check_same( 'network-group-contacts', $item['group_id'], 'in the contacts group' );
check_same( 'Group contacts', $item['group_label'], 'with a plain label' );
check_same( 'Alpha group', item_value( $item, 'Group' ), "the group's name is included" );
check_same( 'Jane Example', item_value( $item, 'Name' ), 'and the name' );
check_same( 'In conversation', item_value( $item, 'Stage' ), 'the stage as its translated label' );
check_same( 'Bristol', item_value( $item, 'Location' ), 'the location' );
check_same( 'United Kingdom', item_value( $item, 'Country' ), 'the country' );
check_same( 'https://jane.example.org', item_value( $item, 'Website' ), 'the website' );
check( str_contains( item_value( $item, 'Email addresses' ), 'jane@example.org (work)' ) && str_contains( item_value( $item, 'Email addresses' ), 'jane.work@example.org' ), 'both addresses, with their labels' );
check_same( '+44 117 000 0000 (work)', item_value( $item, 'Phone numbers' ), 'the phone numbers' );
// The field names of the export follow the reader's language: the translator here marks every translated text.
$GLOBALS['contacts_translate'] = static fn( string $text ): string => 'fr:' . $text;
$translated_item = export_item( IARF_Group_Contacts_Privacy::export( 'Jane@Example.org' ), 'group-contact-' . $record );
$GLOBALS['contacts_translate'] = null;
$field_names = array_keys( item_values( $translated_item ) );
check( in_array( 'fr:Email addresses', $field_names, true ) && in_array( 'fr:Name', $field_names, true ) && ! in_array( 'Email addresses', $field_names, true ), 'the export names its fields in the reader\'s language' );

check_same( 'https://social.example.org/jane (Mastodon)', item_value( $item, 'Web profiles' ), 'the web profiles' );
check_same( 'en, pl', item_value( $item, 'Languages' ), 'the languages' );
check_same( 'Prefers Signal.', item_value( $item, 'Contact guidance' ), 'the contact guidance' );
check_same( 'Met at the conference: &lt;b&gt;Jane&lt;/b&gt; &amp; &quot;Mo&quot;.', item_value( $item, 'Notes' ), 'the notes, escaped for the export page' );
check_same( 'Send the invitation.', item_value( $item, 'Next step' ), 'the next step' );
check_same( '2026-12-20', item_value( $item, 'Next step due' ), 'and its due date' );
check_same( 'Conference list, May 2026.', item_value( $item, 'Sources' ), 'the sources' );
check_same( '2026-05', item_value( $item, 'Last verified' ), 'the month last verified' );
check_same( 'Press', item_value( $item, 'Labels' ), 'the label names' );
check_same( 'Trustee at Example Org', item_value( $item, 'Role at organisation' ), "the role with the organisation's name" );
check_same( 'Beta group', item_value( export_item( $export, 'group-contact-' . $elsewhere ), 'Group' ), 'a record in another group carries that group' );
$history = export_items( $export, 'network-group-contact-history' );
check_same( 3, count( $history ), 'all the history held, restricted and deleted entries included' );
check_same( 'Group contacts history', $history[0]['group_label'], 'history has its own plain label' );
check( is_array( export_item( $export, 'group-contact-entry-' . $live_entry ) ), 'a live entry is exported' );
check( is_array( export_item( $export, 'group-contact-entry-' . $restricted_entry ) ), 'a restricted entry is exported' );
check( is_array( export_item( $export, 'group-contact-entry-' . $deleted_entry ) ), 'a deleted entry is too: it is held until the daily job purges it' );
check( '' !== (string) item_value( export_item( $export, 'group-contact-entry-' . $deleted_entry ), 'Deleted' ), 'marked with when it was deleted' );
check_same( '', item_value( export_item( $export, 'group-contact-entry-' . $live_entry ), 'Deleted' ), 'a live entry carries no deletion date' );
check_same( 'Met at the fair', item_value( export_item( $export, 'group-contact-entry-' . $live_entry ), 'Summary' ), 'with its summary' );
check_same( '2026-05-02', item_value( export_item( $export, 'group-contact-entry-' . $live_entry ), 'Date' ), 'and its date' );

$exported_text = (string) wp_json_encode( $export );
foreach ( [ 'Lead Person', 'Participant Person', 'Known Person', 'Secret Other Record', 'Org Secret' ] as $absent ) {
    check( ! str_contains( $exported_text, $absent ), "the export says nothing about {$absent}" );
}
$exported_names = array_map( static function ( $datum ) {
    return $datum['name'];
}, $item['data'] );
foreach ( [ 'Lead', 'Known by', 'Participants', 'Authors', 'Audience', 'Change log' ] as $absent_name ) {
    check( ! in_array( $absent_name, $exported_names, true ), "the export has no {$absent_name} field" );
}
check_same( [], IARF_Group_Contacts_Privacy::export( 'orgonly@example.org' )['data'], 'an address only an organisation uses exports nothing' );

// Levels: each record and entry states its level, or General.
check_same( 'General', item_value( $item, 'Level' ), 'a record without a level is exported as General' );
check_same( 'General', item_value( export_item( $export, 'group-contact-entry-' . $live_entry ), 'Level' ), 'and so is an entry of it' );
$level_one = contacts_label( G, 'Confidential', [ 'rank' => 1 ] );
$level_two = contacts_label( G, 'Secret', [ 'rank' => 2 ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $record, 'label_id' => $level_one ] );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'entries' ), [ 'label_id' => $level_two ], [ 'id' => $restricted_entry ] );
$levelled = IARF_Group_Contacts_Privacy::export( 'jane@example.org' );
$levelled_item = export_item( $levelled, 'group-contact-' . $record );
check_same( 'Confidential', item_value( $levelled_item, 'Level' ), 'a record states its level by name' );
check_same( [ 'Stage', 'Level' ], array_values( array_intersect( array_column( $levelled_item['data'], 'name' ), [ 'Stage', 'Level' ] ) ), 'after its stage' );
check_same( 'Secret', item_value( export_item( $levelled, 'group-contact-entry-' . $restricted_entry ), 'Level' ), 'an entry states its own level' );
check_same( 'Confidential', item_value( export_item( $levelled, 'group-contact-entry-' . $live_entry ), 'Level' ), "and an entry without one states its record's" );

// Statements accepted by the site account with this address.
check_same( [], export_items( $levelled, 'network-group-contact-statements' ), 'an address without a site account exports no acceptance' );
contacts_user( 30, 'Jane Account', [], 'jane@example.org' );
IARF_Group_Contacts_Store::accept_statement( G, 'contacts', 30, 2 );
IARF_Group_Contacts_Store::accept_statement( H, 'contacts', 30, 1 );
IARF_Group_Contacts_Store::accept_statement( G, 'contacts', ADMIN, 2 );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'acknowledgements' ), [ 'accepted_at' => '2026-12-01 09:30:00' ], [ 'group_id' => G, 'user_id' => 30 ] );
$with_account = IARF_Group_Contacts_Privacy::export( 'JANE@example.org' );
$statements = export_items( $with_account, 'network-group-contact-statements' );
check_same( 2, count( $statements ), 'an address of a site account exports one item per statement it accepted' );
check_same( 'Contacts statement accepted', $statements[0]['group_label'] ?? null, 'under a plain label' );
check_same( 'group-statement-' . G . '-contacts', $statements[0]['item_id'] ?? null, 'each named after its group and feature' );
check_same( [ 'Group' => [ 'Alpha group' ], 'Version' => [ '2' ], 'Accepted' => [ '2026-12-01T09:30:00Z' ] ], item_values( $statements[0] ), 'with the group, the version and the date in UTC' );
check_same( 'Beta group', item_value( $statements[1], 'Group' ), 'in every group' );
check_same( 2, count( export_items( $with_account, 'network-group-contacts' ) ), 'beside the records, which are unchanged' );
check( ! str_contains( (string) wp_json_encode( $with_account ), 'Jane Account' ), "the account's own name is not added" );
check_same( [], IARF_Group_Contacts_Privacy::export( 'jane@example.org', 2 )['data'], 'the acceptances come with the first page only' );
contacts_user( 31, 'Accepted only', [], 'accepted-only@example.org' );
IARF_Group_Contacts_Store::accept_statement( H, 'contacts', 31, 1 );
$accepted_only = IARF_Group_Contacts_Privacy::export( 'accepted-only@example.org' );
check_same( [ 1, true ], [ count( $accepted_only['data'] ), $accepted_only['done'] ], 'an account on no record exports its acceptance alone' );

contacts_world();
contacts_group( G, [ 'name' => 'Many group' ] );
for ( $i = 1; $i <= 11; $i++ ) {
    $many = contacts_record( G, 'Person ' . $i );
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $many, 'group_id' => G, 'email' => 'many@example.org', 'is_primary' => 1 ] );
}
$page_one = IARF_Group_Contacts_Privacy::export( 'many@example.org', 1 );
check_same( 10, count( $page_one['data'] ), 'ten records a page' );
check_same( false, $page_one['done'], 'not done on the first page' );
$page_two = IARF_Group_Contacts_Privacy::export( 'many@example.org', 2 );
check_same( 1, count( $page_two['data'] ), 'the rest on the second page' );
check_same( true, $page_two['done'], 'done on the last page' );

// --- 8. Erase -------------------------------------------------------------

contacts_world();
contacts_group( G, [ 'name' => 'Alpha group' ] );
contacts_group( H, [ 'name' => 'Beta group' ] );
contacts_member( G, ACCOUNT );
contacts_user( ACCOUNT, 'Account Holder', [], 'erase@example.org' );
contacts_user( NAMED, 'Named Person' );
$now = IARF_Group_Contacts_Store::now();

$one = contacts_record( G, 'Person One', [ 'lead_user_id' => ACCOUNT, 'created_by' => ACCOUNT ] );
$two = contacts_record( H, 'Person Two' );
$organisation = contacts_record( G, 'Example Org', [ 'kind' => 'organisation' ] );
$led_by_member = contacts_record( G, 'Led by the member', [ 'lead_user_id' => ACCOUNT, 'created_by' => ACCOUNT ] );
$someone_else = contacts_record( G, 'Someone Else' );
$emails_table = IARF_Group_Contacts_Schema::table( 'emails' );
$wpdb->insert( $emails_table, [ 'contact_id' => $one, 'group_id' => G, 'email' => 'erase@example.org', 'is_primary' => 1 ] );
$wpdb->insert( $emails_table, [ 'contact_id' => $one, 'group_id' => G, 'email' => 'other@example.org', 'is_primary' => 0 ] );
$wpdb->insert( $emails_table, [ 'contact_id' => $two, 'group_id' => H, 'email' => 'erase@example.org', 'is_primary' => 1 ] );
$wpdb->insert( $emails_table, [ 'contact_id' => $organisation, 'group_id' => G, 'email' => 'erase@example.org', 'is_primary' => 1 ] );
$wpdb->insert( $emails_table, [ 'contact_id' => $organisation, 'group_id' => G, 'email' => 'keep@example.org', 'is_primary' => 0 ] );
$entry_one = contacts_entry( G, $one, 'History one' );
$entry_two = contacts_entry( H, $two, 'History two' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [
    'group_id'        => G,
    'person_id'       => $one,
    'organisation_id' => $organisation,
    'created_by'      => ACCOUNT,
    'created_at'      => $now,
    'updated_at'      => $now,
] );
$label = contacts_label( G, 'Press' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $one, 'label_id' => $label ] );
IARF_Group_Contacts_Store::replace_audience( G, 'contact', $led_by_member, 'view', [ 'users' => [ ACCOUNT, NAMED ] ] );
IARF_Group_Contacts_Store::replace_audience( G, 'contact', $someone_else, 'view', [ 'users' => [ ACCOUNT ] ] );
IARF_Group_Contacts_Store::replace_audience( G, 'label', $label, 'view', [ 'users' => [ ACCOUNT ] ] );
IARF_Group_Contacts_Store::log_change( G, 'contact', $one, 'update', [ 'display_name' ], ADMIN, 'app' );
IARF_Group_Contacts_Store::log_change( G, 'entry', $entry_one, 'update', [ 'summary' ], ADMIN, 'app' );
IARF_Group_Contacts_Store::log_change( H, 'contact', $two, 'update', [ 'display_name' ], ADMIN, 'app' );
IARF_Group_Contacts_Store::log_change( G, 'contact', $someone_else, 'update', [ 'display_name' ], ADMIN, 'app' );

$acknowledgements_table = IARF_Group_Contacts_Schema::table( 'acknowledgements' );
IARF_Group_Contacts_Store::accept_statement( G, 'contacts', ACCOUNT, 1 );
IARF_Group_Contacts_Store::accept_statement( H, 'contacts', ACCOUNT, 2 );
IARF_Group_Contacts_Store::accept_statement( G, 'library', ACCOUNT, 3 );
IARF_Group_Contacts_Store::accept_statement( G, 'contacts', NAMED, 1 );

$erasure = IARF_Group_Contacts_Privacy::erase( 'Erase@Example.org', 1 );
check_same( 0, $wpdb->count( $acknowledgements_table, 'user_id = ' . ACCOUNT ), "the account's acceptances are gone, every feature and group" );
check_same( 1, $wpdb->count( $acknowledgements_table, 'user_id = ' . NAMED ), "and nobody else's" );
check( str_contains( (string) ( change_row( H, 'member_cleared' )['changed_fields'] ?? '' ), 'statement_accepted' ), 'the clearing is logged in each group' );
check_same( true, $erasure['items_removed'], 'an erasure removes items' );
check_same( false, $erasure['items_retained'], 'and retains none' );
check_same( [], $erasure['messages'], 'with nothing to report' );
check_same( true, $erasure['done'], 'and nothing left to page' );
check_same( null, contact_row( $one ), 'the person record is gone in its group' );
check_same( null, contact_row( $two ), 'and in the other group' );
check_same( 0, $wpdb->count( $emails_table, 'contact_id = ' . $one ), 'its addresses are gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'entries' ), 'contact_id = ' . $one ), 'its history is gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'affiliations' ), 'person_id = ' . $one ), 'its affiliations are gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'label_map' ), 'contact_id = ' . $one ), 'its labels are gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'audiences' ), "object_type = 'contact' AND object_id = " . $one ), 'its audiences are gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'changes' ), "object_type = 'contact' AND object_id = " . $one ), 'the change log about it is gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'changes' ), "object_type = 'entry' AND object_id = " . $entry_one ), 'and about its entries' );
check_same( 1, $wpdb->count( IARF_Group_Contacts_Schema::table( 'changes' ), "group_id = " . G . " AND action = 'erase'" ), 'one erasure row per affected group' );
$erase_log = change_row( G, 'erase' );
check_same( 'contact', $erase_log['object_type'], 'against contacts' );
check_same( null, $erase_log['object_id'], 'with no object id' );
check_same( '', $erase_log['changed_fields'], 'and no field names' );
check_same( '0', (string) $erase_log['user_id'], 'with no actor' );
check_same( 'system', $erase_log['via'], 'as the system' );
check_same( 1, $wpdb->count( IARF_Group_Contacts_Schema::table( 'changes' ), "group_id = " . H . " AND action = 'erase'" ), 'including the other group' );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( G, 'erase@example.org' ), 'the requested address is suppressed site-wide' );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( H, 'other@example.org' ), 'and so is every other address of the record' );
check_same( false, IARF_Group_Contacts_Suppression::is_suppressed( G, 'keep@example.org' ), "an organisation's other address is not" );

check( null !== contact_row( $organisation ), 'the organisation record stays' );
check_same( 'Example Org', contact_row( $organisation )['display_name'], 'with its name' );
check_same( [ 'keep@example.org' ], array_map( 'strval', $wpdb->get_col( $wpdb->prepare(
    'SELECT email FROM ' . $emails_table . ' WHERE contact_id = %d',
    $organisation
) ) ), 'and only the shared address is removed from it' );
check_same( '1', (string) $wpdb->get_var( $wpdb->prepare(
    'SELECT is_primary FROM ' . $emails_table . ' WHERE contact_id = %d ORDER BY id ASC LIMIT 1',
    $organisation
) ), 'the lowest remaining address becomes primary' );
check_same( null, contact_row( $led_by_member )['lead_user_id'], 'a member account with the address stops being a lead' );
check_same( 0, named_rows_anywhere( ACCOUNT ), 'and leaves every audience' );
check_same( (string) ACCOUNT, (string) contact_row( $led_by_member )['created_by'], 'but keeps authorship for an erasure request' );
check( null !== contact_row( $someone_else ), "another person's record is untouched" );

$again = IARF_Group_Contacts_Privacy::erase( 'erase@example.org', 1 );
check_same( false, $again['items_removed'], 'a second run finds nothing' );
check_same( true, $again['done'], 'and reports done' );
check_same( 1, $wpdb->count( IARF_Group_Contacts_Schema::table( 'changes' ), "group_id = " . G . " AND action = 'erase'" ), 'without logging again' );

$ghost = IARF_Group_Contacts_Privacy::erase( 'ghost@example.org', 1 );
check_same( false, $ghost['items_removed'], 'an address on no record removes nothing' );
check_same( true, $ghost['done'], 'and is still done' );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( G, 'ghost@example.org' ), 'but is suppressed, so the person is not recorded later' );
check_same( 1, $wpdb->count( $acknowledgements_table ), 'an address without an account touches no acceptance' );

contacts_user( 31, 'Accepted only', [], 'accepted-only@example.org' );
IARF_Group_Contacts_Store::accept_statement( H, 'contacts', 31, 1 );
$accepted_only = IARF_Group_Contacts_Privacy::erase( 'accepted-only@example.org', 1 );
check_same( [ true, false, true ], [ $accepted_only['items_removed'], $accepted_only['items_retained'], $accepted_only['done'] ], 'an account on no record still has its acceptance removed, and counted' );
check_same( 0, $wpdb->count( $acknowledgements_table, 'user_id = 31' ), 'leaving no row' );
check_same( 1, $wpdb->count( $acknowledgements_table ), "nor touching anyone else's" );

// --- 9. With suppression switched off -------------------------------------

contacts_world();
contacts_group( G );
$off_record = contacts_record( G, 'Off record' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $off_record, 'group_id' => G, 'email' => 'off@example.org', 'is_primary' => 1 ] );
update_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION, '0' );
$off = IARF_Group_Contacts_Privacy::erase( 'off@example.org', 1 );
check_same( true, $off['items_removed'], 'the eraser still erases with suppression off' );
check_same( null, contact_row( $off_record ), 'the record is gone' );
check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( 'suppressions' ) ), 'and no hash is stored' );
check_same( false, IARF_Group_Contacts_Suppression::is_suppressed( G, 'off@example.org' ), 'so nothing is refused afterwards' );

// --- 10. Acceptances of the statement end with the membership --------------

contacts_world();
contacts_group( G );
contacts_group( H );
foreach ( [ [ G, ADMIN, 'admin' ], [ G, LEAVER, 'member' ], [ H, LEAVER, 'member' ], [ G, BANNED, 'member' ], [ G, REMOVED, 'member' ], [ G, ACCOUNT, 'member' ], [ H, ACCOUNT, 'member' ] ] as [ $group_id, $user_id, $role ] ) {
    contacts_member( $group_id, $user_id, $role );
    IARF_Group_Contacts_Store::accept_statement( $group_id, 'contacts', $user_id, 1 );
}
contacts_configure( G, [ 'statement' => 'Read me.', 'statement_required' => true, 'statement_version' => 1 ] );
$held = static fn( int $group_id, int $user_id ): int => count( IARF_Group_Contacts_Store::acknowledgements( $group_id, 'contacts', [ $user_id ] ) );

contacts_unmember( G, LEAVER );
IARF_Group_Contacts_Lifecycle::on_member_removed( (object) [ 'user_id' => LEAVER, 'group_id' => G ] );
check_same( 0, $held( G, LEAVER ), 'leaving deletes the acceptance of the statement' );
check_same( 1, $held( H, LEAVER ), 'in that group only' );
$cleared_acceptance = change_row( G, 'access_cleared' );
check_same( [ 'statement_accepted', (string) LEAVER, 'system' ], [ $cleared_acceptance['changed_fields'] ?? null, (string) ( $cleared_acceptance['user_id'] ?? '' ), $cleared_acceptance['via'] ?? null ], 'and is logged as such, by the system' );
contacts_member( G, LEAVER );
check_same( true, contacts_policy( G, LEAVER )->needs_statement(), 'someone who rejoins is asked again' );

IARF_Group_Contacts_Lifecycle::on_member_saved( (object) [ 'user_id' => BANNED, 'group_id' => G, 'is_banned' => 1 ] );
check_same( 0, $held( G, BANNED ), 'a ban deletes it' );
contacts_unmember( G, REMOVED );
IARF_Group_Contacts_Lifecycle::on_member_deleted( REMOVED, G );
check_same( 0, $held( G, REMOVED ), 'so does deleting the membership row' );
check_same( 0, IARF_Group_Contacts_Lifecycle::clear_named_access( G, REMOVED, 'left' ), 'and a second clear finds nothing' );

IARF_Group_Contacts_Lifecycle::on_user_deleted( ACCOUNT );
check_same( [ 0, 0 ], [ $held( G, ACCOUNT ), $held( H, ACCOUNT ) ], 'a deleted account loses its acceptances in every group' );
check( str_contains( (string) ( change_row( H, 'member_cleared' )['changed_fields'] ?? '' ), 'statement_accepted' ), 'logged in each group' );
check_same( 1, $held( G, ADMIN ), "and nobody else's acceptance is touched" );
check( IARF_Group_Contacts_Store::purge_group( G ), 'a deleted group purges its directory' );
check_same( [ 0, 1 ], [ $held( G, ADMIN ), $held( H, LEAVER ) ], "with its acceptances, and no other group's" );

// --- On an incomplete schema (second review, 5 December) -------------------

/**
 * A site whose upgrade to version 2 failed: the acceptances table was never
 * created (the fixture's fail_schema switch), so the version stays at 1. One
 * person record carries the address of LEAVER's account.
 *
 * @return array{0:Group_Contacts_Fixture_DB,1:int} The database and the record.
 */
function upgrade_without_acceptances(): array {
    $db = contacts_world();
    contacts_group( G );
    contacts_member( G, ADMIN, 'admin' );
    contacts_user( LEAVER, 'Leaving member', [], 'leaver@example.org' );
    contacts_member( G, LEAVER );
    $record = contacts_record( G, 'Leaving member' );
    $db->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $record, 'group_id' => G, 'email' => 'leaver@example.org', 'is_primary' => 1 ] );
    IARF_Group_Contacts_Store::replace_audience( G, 'contact', $record, 'view', [ 'users' => [ ADMIN, LEAVER ] ] );
    $db->pdo->exec( 'DROP TABLE ' . IARF_Group_Contacts_Schema::table( 'acknowledgements' ) );
    update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
    $db->fail_schema = IARF_Group_Contacts_Schema::table( 'acknowledgements' );
    $log = (string) tempnam( sys_get_temp_dir(), 'contacts-log' );
    $previous = ini_set( 'error_log', $log );
    IARF_Group_Contacts_Schema::maybe_install();
    ini_set( 'error_log', false === $previous ? '' : $previous );
    unlink( $log );
    return [ $db, $record ];
}

/** @return mixed The callback's answer, or what it threw. */
function answer_or_failure( callable $callback ) {
    try {
        return $callback();
    } catch ( Throwable $failure ) {
        return $failure;
    }
}

// A member leaving still loses named access (poc5).
[ $partial_db ] = upgrade_without_acceptances();
check_same( [ false, false ], [ IARF_Group_Contacts_Schema::is_current(), IARF_Group_Contacts_Schema::has_table( 'acknowledgements' ) ], 'review 2: the failed upgrade leaves no acceptances table' );
check_same( 1, named_rows( G, LEAVER ), 'review 2: the member is named in an audience' );
contacts_unmember( G, LEAVER );
check_same( 1, answer_or_failure( static fn() => IARF_Group_Contacts_Lifecycle::clear_named_access( G, LEAVER, 'left' ) ), 'review 2: leaving clears named access without the acceptances table' );
check_same( 0, named_rows( G, LEAVER ), 'review 2: and the audience row is gone' );
check_same( 'audiences', change_row( G, 'access_cleared' )['changed_fields'] ?? null, 'review 2: and logged' );

// An account deletion clears the rest too.
[ $partial_db, $partial_record ] = upgrade_without_acceptances();
$partial_db->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'lead_user_id' => LEAVER ], [ 'id' => $partial_record ] );
check_same( 0, answer_or_failure( static fn() => IARF_Group_Contacts_Lifecycle::clear_member_references( LEAVER, true ) ), 'review 2: an account deletion completes without the acceptances table' );
check_same( [ null, 0 ], [ contact_row( $partial_record )['lead_user_id'], named_rows_anywhere( LEAVER ) ], 'review 2: and the account leads nothing and is named nowhere' );

// The exporter answers an error, so WordPress lets the administrator try again.
[ $partial_db ] = upgrade_without_acceptances();
$partial_export = answer_or_failure( static fn() => IARF_Group_Contacts_Privacy::export( 'leaver@example.org' ) );
check_error( $partial_export, 'contacts_schema_incomplete', 'review 2: an export on an incomplete schema is an error, not a partial export' );
$partial_db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' DROP COLUMN label_id' );
check_error( answer_or_failure( static fn() => IARF_Group_Contacts_Privacy::export( 'leaver@example.org', 2 ) ), 'contacts_schema_incomplete', 'review 2: on every page' );

// The eraser erases what exists and reports nothing retained: the only
// version 2 part it touches is the acceptances table, skipped only when absent.
[ $partial_db, $partial_record ] = upgrade_without_acceptances();
$partial_erasure = answer_or_failure( static fn() => IARF_Group_Contacts_Privacy::erase( 'leaver@example.org', 1 ) );
check_same( [ true, false, [], true ], is_array( $partial_erasure ) ? [ $partial_erasure['items_removed'], $partial_erasure['items_retained'], $partial_erasure['messages'], $partial_erasure['done'] ] : $partial_erasure, 'review 2: an erasure on an incomplete schema removes the record and retains nothing' );
check_same( [ null, 0 ], [ contact_row( $partial_record ), named_rows_anywhere( LEAVER ) ], 'review 2: the record is gone and the account is named nowhere' );
$partial_db = contacts_world();
contacts_group( G );
contacts_user( ACCOUNT, 'Account holder', [], 'holder@example.org' );
contacts_member( G, ACCOUNT );
IARF_Group_Contacts_Store::accept_statement( G, 'contacts', ACCOUNT, 1 );
$partial_db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' DROP COLUMN label_id' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
$partial_erasure = answer_or_failure( static fn() => IARF_Group_Contacts_Privacy::erase( 'holder@example.org', 1 ) );
check_same( [ true, false ], is_array( $partial_erasure ) ? [ $partial_erasure['items_removed'], $partial_erasure['items_retained'] ] : $partial_erasure, 'review 2: where the acceptances table exists on an incomplete schema, an acceptance is still erased' );
check_same( 0, $partial_db->count( IARF_Group_Contacts_Schema::table( 'acknowledgements' ) ), 'review 2: leaving no row' );

// --- Registration ---------------------------------------------------------

contacts_world();
IARF_Group_Contacts_Lifecycle::register_hooks();
IARF_Group_Contacts_Privacy::register_hooks();
check( isset( $GLOBALS['fixture_hooks']['groups_member_after_save'][30] ), 'the membership save hook runs after the hierarchy service' );
check( isset( $GLOBALS['fixture_hooks']['groups_member_after_remove'][30] ), 'so does the removal hook' );
check( isset( $GLOBALS['fixture_hooks']['bp_groups_member_after_delete'][30] ), 'and the deleted-row hook' );
check( isset( $GLOBALS['fixture_hooks']['deleted_user'][10] ), 'an account deletion is heard' );
check( isset( $GLOBALS['fixture_hooks']['groups_delete_group'][30] ), 'and a group deletion' );
check( isset( $GLOBALS['fixture_hooks'][ IARF_Group_Contacts_Lifecycle::DAILY_HOOK ] ), 'the daily hook is registered' );
$exporters = apply_filters( 'wp_privacy_personal_data_exporters', [] );
$erasers = apply_filters( 'wp_privacy_personal_data_erasers', [] );
check( isset( $exporters['network-group-contacts'] ), 'the exporter is registered under its own key' );
check_same( 'Group contacts', $exporters['network-group-contacts']['exporter_friendly_name'], 'with a friendly name' );
check_same( [ IARF_Group_Contacts_Privacy::class, 'export' ], $exporters['network-group-contacts']['callback'], 'and the export callback' );
check( isset( $erasers['network-group-contacts'] ), 'the eraser is registered under the same key' );
check_same( [ IARF_Group_Contacts_Privacy::class, 'erase' ], $erasers['network-group-contacts']['callback'], 'with the erase callback' );

finish( 'group_contacts_lifecycle_privacy_test' );
