<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Labels, contacts settings and the change log: who may do what, what a rule
 * hides, and what the log is allowed to say.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-labels-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-settings-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-changes-service.php';

const G = 21;    // labels and the change log
const H = 22;    // the settings after a first save
const H3 = 24;   // a group that never saved its settings
const W = 23;    // agent reads of the settings

const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const NAMED = 4;
const INHERITED = 5;
const BANNED = 6;
const REMOVED = 7;
const STRANGER = 8;
const MANAGER = 9;

/** A group with people in every position the policy cares about. */
function base_group( int $group_id ): void {
    contacts_group( $group_id );
    contacts_member( $group_id, ADMIN, 'admin' );
    contacts_member( $group_id, MOD, 'mod' );
    contacts_member( $group_id, MEMBER );
    contacts_member( $group_id, NAMED );
    contacts_member( $group_id, INHERITED );
    contacts_grant( $group_id, INHERITED, 'parent' );
    // A parent-group sync left a confirmed row beside the ban.
    contacts_member( $group_id, BANNED, 'banned' );
    contacts_member( $group_id, BANNED );
    contacts_member( $group_id, MANAGER );
    contacts_configure( $group_id, [], [
        'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'manage' => [ 'users' => [ MANAGER ] ],
    ] );
    groups_update_groupmeta( $group_id, 'invite_status', 'admins' );
}

/** A quiet group for one warning at a time. */
function warning_group( int $group_id ): void {
    base_group( $group_id );
    contacts_configure( $group_id, [], [
        'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'edit'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
        'manage' => [ 'users' => [] ],
    ] );
}

/** @return string[] */
function codes( array $warnings ): array {
    return array_map( static fn( $warning ) => (string) $warning['code'], $warnings );
}

/** @return array<string,mixed>|null */
function item( array $items, int $id ): ?array {
    foreach ( $items as $entry ) {
        if ( (int) $entry['id'] === $id ) return $entry;
    }
    return null;
}

/** @return array<string,mixed>|null */
function row( array $items, string $object_type, int $object_id, string $action = '' ): ?array {
    foreach ( $items as $entry ) {
        if ( $entry['object_type'] !== $object_type ) continue;
        if ( (int) $entry['object_id'] !== $object_id ) continue;
        if ( '' !== $action && $entry['action'] !== $action ) continue;
        return $entry;
    }
    return null;
}

/** @return string[] */
function objects( array $items ): array {
    return array_map( static fn( $entry ) => $entry['object_type'] . ':' . $entry['object_id'], $items );
}

contacts_world();
contacts_user( REMOVED, 'Removed person' );
contacts_user( STRANGER, 'Never joined' );

$labels = new IARF_Group_Contacts_Labels_Service();
$settings = new IARF_Group_Contacts_Settings_Service();
$changes = new IARF_Group_Contacts_Changes_Service();

// --- The label world of one group ------------------------------------

base_group( G );

$plain = contacts_label( G, 'Press' );
$second = contacts_label( G, 'UN contacts' );
$secret = contacts_label( G, 'Sensitive', [ 'view' => [ 'users' => [ NAMED ] ], 'edit' => [ 'users' => [ NAMED ] ], 'kept_from_external' => true ] );
$hiddenuse = contacts_label( G, 'Internal only' );
$unused = contacts_label( G, 'Not used yet' );

$r1 = contacts_record( G, 'Alice', [ 'labels' => [ $plain ] ] );
$r2 = contacts_record( G, 'Bob', [ 'labels' => [ $plain, $second ] ] );
$r3 = contacts_record( G, 'Carol', [ 'labels' => [ $plain ] ] );
$r_secret = contacts_record( G, 'Secret person', [ 'labels' => [ $secret, $plain ] ] );
$r_hidden = contacts_record( G, 'Hidden person', [ 'view' => [ 'users' => [ NAMED ] ] ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $r_hidden, 'label_id' => $hiddenuse ] );

// --- Labels: what a member and a manager are shown -------------------

$member_list = $labels->list( contacts_policy( G, MEMBER ) );
check( ! is_wp_error( $member_list ), 'a member who may view gets the label list' );
check_same( [ $unused, $plain, $second ], array_column( $member_list['items'], 'id' ), 'a member sees only labels they pass and that name records they can see' );
check_same( [], $member_list['people'], 'plain labels name nobody' );
check_same( 3, item( $member_list['items'], $plain )['count'], 'the count is of records this member can see' );
check_same( 1, item( $member_list['items'], $second )['count'], 'and of each label separately' );
check_same( 0, item( $member_list['items'], $unused )['count'], 'an unused label counts nothing' );

$manager_list = $labels->list( contacts_policy( G, ADMIN ) );
check( ! is_wp_error( $manager_list ), 'an admin gets the label list' );
check_same( [ $hiddenuse, $unused, $plain, $secret, $second ], array_column( $manager_list['items'], 'id' ), 'an admin sees every label, in name order' );
check_same( 4, item( $manager_list['items'], $plain )['count'], 'the admin counts a record the member cannot see' );
check_same( 1, item( $manager_list['items'], $hiddenuse )['count'], 'a label used only on a hidden record counts for the admin' );
check_same( [ NAMED ], array_keys( $manager_list['people'] ), 'the named audience members come with the list' );
check_same( true, $manager_list['people'][ NAMED ]['member'], 'with whether each is a current member' );

$secret_item = item( $manager_list['items'], $secret );
check_same( [ 'id', 'label', 'rank', 'view', 'edit', 'kept_from_external', 'default_person', 'default_organisation', 'restricting', 'count', 'revision' ], array_keys( $secret_item ), 'a label has the agreed shape' );
check_same( 0, $secret_item['rank'], 'an ordinary label has rank 0' );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], $secret_item['view'], 'a restricted view audience is named' );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], $secret_item['edit'], 'and a restricted edit audience' );
check_same( true, $secret_item['kept_from_external'], 'and the flag that keeps it from external services' );
check_same( true, $secret_item['restricting'], 'a label with a rule restricts' );
check_same( 1, $secret_item['revision'], 'a fresh label starts at revision 1' );
check_same( null, item( $manager_list['items'], $plain )['view'], 'a plain label carries no view rule' );

// --- Labels: creating ------------------------------------------------

$created = $labels->create( contacts_policy( G, MEMBER ), [ 'label' => '  Young   professionals ' ] );
check( ! is_wp_error( $created ), 'an editor creates a plain label' );
check_same( 'Young professionals', $created['label'], 'the name is cleaned and kept as it was written' );
check_same( 0, $created['count'], 'a new label counts nothing yet' );
check_same( null, $created['view'], 'and carries no rule' );
check_same( 1, $created['revision'], 'with revision 1' );

check_error( $labels->create( contacts_policy( G, MEMBER ), [ 'label' => 'With a rule', 'view' => [ 'users' => [ MEMBER ] ] ] ), 'contacts_forbidden', 'an editor cannot create a label with a rule: that takes a manager' );
check_error( $labels->create( contacts_policy( G, MEMBER ), [ 'label' => 'Ranked', 'rank' => 1 ] ), 'contacts_forbidden', 'nor with a level' );
$defaulted = $labels->create( contacts_policy( G, MEMBER ), [ 'label' => 'Defaulted', 'default_person' => false, 'view' => null, 'rank' => 0, 'kept_from_external' => false ] );
check( ! is_wp_error( $defaulted ), 'but rule keys sent with their default values are an editor\'s plain label' );
check( ! is_wp_error( $labels->delete( contacts_policy( G, ADMIN ), (int) ( $defaulted['id'] ?? 0 ), 1 ) ), 'which a manager deletes again' );
check_error( $labels->create( contacts_policy( G, MEMBER ), [ 'label' => 'press' ] ), 'contacts_label_exists', 'a name already used is refused, whatever its case' );
check_same( 409, $labels->create( contacts_policy( G, MEMBER ), [ 'label' => 'Press' ] )->get_error_data()['status'], 'as a conflict, not a validation error' );
check_error( $labels->create( contacts_policy( G, MEMBER ), [ 'label' => '   ' ] ), 'contacts_invalid', 'a label needs a name' );
check_error( $labels->create( contacts_policy( G, MEMBER ), [ 'label' => str_repeat( 'a', 101 ) ] ), 'contacts_invalid', 'and a name within a hundred characters' );

// --- Labels: who may change one --------------------------------------

check_error( $labels->update( contacts_policy( G, MEMBER ), $plain, 1, [ 'label' => 'Renamed' ] ), 'contacts_forbidden', 'an editor may not rename a label' );
check_error( $labels->delete( contacts_policy( G, MEMBER ), $plain, 1 ), 'contacts_forbidden', 'nor delete one' );
check_error( $labels->update( contacts_policy( G, MEMBER ), $secret, 1, [ 'label' => 'Renamed' ] ), 'contacts_not_found', 'a label out of sight answers as if it did not exist' );
check_error( $labels->delete( contacts_policy( G, MEMBER ), $secret, 1 ), 'contacts_not_found', 'for deleting too' );

$agent_admin = contacts_policy( G, ADMIN, 'agent' );
check_error( $labels->update( $agent_admin, $plain, 1, [ 'label' => 'Renamed' ] ), 'contacts_forbidden', 'an agent acting for a group admin may not change a label' );
check_error( $labels->delete( $agent_admin, $plain, 1 ), 'contacts_forbidden', 'nor delete one' );

$renamed = $labels->update( contacts_policy( G, MANAGER ), $plain, 1, [ 'label' => 'Press and media' ] );
check( ! is_wp_error( $renamed ), 'a manager renames a label' );
check_same( 'Press and media', $renamed['label'], 'the new name is stored' );
check_same( 2, $renamed['revision'], 'and the revision moves on' );

check_error( $labels->update( contacts_policy( G, MANAGER ), $plain, 2, [ 'kept_from_external' => true ] ), 'contacts_forbidden', 'keeping a label from external services takes a group admin' );
$kept_plain = $labels->update( contacts_policy( G, ADMIN ), $plain, 2, [ 'kept_from_external' => true ] );
check( ! is_wp_error( $kept_plain ), 'a group admin in the app may keep a label from external services' );
check_same( true, $kept_plain['kept_from_external'], 'the flag is set' );
$unkept_plain = $labels->update( contacts_policy( G, ADMIN ), $plain, 3, [ 'kept_from_external' => false ] );
check( ! is_wp_error( $unkept_plain ), 'and may let it back' );
check_same( false, $unkept_plain['kept_from_external'], 'the flag is cleared' );

$stale = $labels->update( contacts_policy( G, ADMIN ), $plain, 99, [ 'label' => 'Nothing' ] );
check_error( $stale, 'contacts_conflict', 'a stale revision on a label is a conflict' );
check_same( 4, $stale->get_error_data()['current_revision'], 'and names the current revision' );
check_same( 'Press and media', $wpdb->get_var( 'SELECT label FROM ' . IARF_Group_Contacts_Schema::table( 'labels' ) . " WHERE id = {$plain}" ), 'while the stale save changes nothing' );

// --- Labels: rules, and the lead who must keep seeing ------------------

$ruled = $labels->update( contacts_policy( G, ADMIN ), $plain, 4, [ 'view' => [ 'users' => [ NAMED ] ] ] );
check( ! is_wp_error( $ruled ), 'a manager gives a label a view rule' );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], $ruled['view'], 'the audience is stored' );
check_same( true, $ruled['restricting'], 'which makes the label restricting' );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], IARF_Group_Contacts_Store::audience( 'label', $plain, 'view' ), 'in the audience table' );
$lifted = $labels->update( contacts_policy( G, ADMIN ), $plain, 5, [ 'view' => null ] );
check( ! is_wp_error( $lifted ), 'and lifts it again' );
check_same( null, $lifted['view'], 'the shape says there is no rule' );
check_same( [], IARF_Group_Contacts_Store::audience( 'label', $plain, 'view' )['users'], 'and the audience rows are gone' );

$lead_label = contacts_label( G, 'Lead label' );
$led = contacts_record( G, 'Led person', [ 'labels' => [ $lead_label ], 'lead_user_id' => MEMBER ] );
$lead_refusal = $labels->update( contacts_policy( G, ADMIN ), $lead_label, 1, [ 'view' => [] ] );
check_error( $lead_refusal, 'contacts_lead_cannot_see', 'a rule that would hide a record from its lead is refused' );
check_same( [ $led ], $lead_refusal->get_error_data()['contact_ids'], 'the refusal names the records, which the manager can see' );
check_same( false, (bool) IARF_Group_Contacts_Store::labels( G )[ $lead_label ]['view_restricted'], 'and the label keeps its old rule: no restriction' );
check_same( 1, (int) $wpdb->get_var( 'SELECT revision FROM ' . IARF_Group_Contacts_Schema::table( 'labels' ) . " WHERE id = {$lead_label}" ), 'with its revision untouched' );
$lead_kept = $labels->update( contacts_policy( G, ADMIN ), $lead_label, 1, [ 'view' => [ 'users' => [ MEMBER ] ] ] );
check( ! is_wp_error( $lead_kept ), 'a rule that keeps the lead in sight is accepted' );
$lead_open = $labels->update( contacts_policy( G, ADMIN ), $lead_label, 2, [ 'view' => null ] );
check( ! is_wp_error( $lead_open ), 'and lifted afterwards' );
check_same( true, contacts_policy( G, MEMBER )->can_view_contact( $led ), 'the lead still sees the record' );

// --- Labels: deleting -------------------------------------------------

$doomed = contacts_label( G, 'Temporary' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $r1, 'label_id' => $doomed ] );
check_error( $labels->delete( contacts_policy( G, ADMIN ), $doomed, 99 ), 'contacts_conflict', 'a stale delete is a conflict' );
check_same( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . IARF_Group_Contacts_Schema::table( 'label_map' ) . " WHERE label_id = {$doomed}" ), 'and removes nothing' );
$deleted = $labels->delete( contacts_policy( G, ADMIN ), $doomed, 1 );
check_same( [ 'id' => $doomed, 'deleted' => true ], $deleted, 'a manager deletes a label' );
check_same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . IARF_Group_Contacts_Schema::table( 'labels' ) . " WHERE id = {$doomed}" ), 'the label is gone' );
check_same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . IARF_Group_Contacts_Schema::table( 'label_map' ) . " WHERE label_id = {$doomed}" ), 'and so is its place on records' );
check_error( $labels->delete( contacts_policy( G, ADMIN ), $doomed, 1 ), 'contacts_not_found', 'deleting it again answers as if it never existed' );

// --- Settings: reading and writing -----------------------------------

base_group( H );

check_error( $settings->get( contacts_policy( H, MEMBER ) ), 'contacts_forbidden', 'a member may not read the contacts settings' );
check_error( $settings->get( contacts_policy( H, MOD ) ), 'contacts_forbidden', 'nor a moderator' );
check_error( $settings->get( contacts_policy( H, MANAGER ) ), 'contacts_forbidden', 'nor a manager who is not a group admin' );
check_error( $settings->get( contacts_policy( H, STRANGER ) ), 'contacts_forbidden', 'nor a stranger' );

$got = $settings->get( contacts_policy( H, ADMIN ) );
check( ! is_wp_error( $got ), 'a group admin reads the contacts settings' );
check_same( 1, $got['revision'], 'with the stored revision' );
check_same( true, $got['configured'], 'and that they have been saved' );
check_same( 'editors', $got['restrict_by'], 'the scalar settings come back' );
check_same( 'authors', $got['entry_editing'], 'all of them' );
check_same( 'read_write', $got['api_access'], 'without interpretation' );
check_same( 'neutral', $got['calendar'], 'and in their stored form' );
check_same( [ 'roles' => [ 'members' ], 'users' => [] ], $got['audiences']['view'], 'the group audiences come with them' );
check_same( [ 'roles' => [ 'members' ], 'users' => [] ], $got['audiences']['edit'], 'each of the three' );
check_same( [ 'roles' => [], 'users' => [ MANAGER ] ], $got['audiences']['manage'], 'including the managers' );

$members = [];
foreach ( $got['members'] as $one ) $members[ $one['id'] ] = $one;
check_same( 6, count( $members ), 'the picker lists confirmed members, admins included' );
check( ! isset( $members[ BANNED ] ), 'a banned person is not offered, even with a confirmed row beside the ban' );
check_same( 'admin', $members[ ADMIN ]['role'], 'an admin is shown as an admin' );
check_same( 'mod', $members[ MOD ]['role'], 'a moderator as a moderator' );
check_same( 'member', $members[ MEMBER ]['role'], 'a member as a member' );
check_same( true, $members[ INHERITED ]['inherited'], 'an inherited-only member is marked as such' );
check_same( false, $members[ MEMBER ]['inherited'], 'and a direct member is not' );
$names = array_column( $got['members'], 'name' );
$sorted = $names;
sort( $sorted, SORT_STRING | SORT_FLAG_CASE );
check_same( $sorted, $names, 'members are offered by name' );
check_same( [ MANAGER ], array_keys( $got['people'] ), 'the named audience members come with the settings' );
check_same( true, $got['suppression']['enabled'], 'suppression is on by default' );
check_same( true, $got['suppression']['available'], 'and a key exists' );
check_same( [], codes( $got['warnings'] ), 'a quiet private group has nothing to warn about' );

$first = $settings->update( contacts_policy( H, ADMIN ), 1, [
    'restrict_by'   => 'managers',
    'entry_editing' => 'editors',
    'api_access'    => 'read',
    'calendar'      => 'off',
    'guidance'      => 'Ask before recording anyone.',
    'audiences'     => [
        'view'   => [ 'roles' => [ 'members' ], 'users' => [ NAMED ] ],
        'edit'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
        'manage' => [ 'users' => [ MANAGER ] ],
    ],
] );
check( ! is_wp_error( $first ), 'a group admin saves the settings' );
check_same( 2, $first['revision'], 'the revision moves on' );
check_same( 'managers', $first['restrict_by'], 'the new values are stored' );
check_same( 'editors', $first['entry_editing'], 'all of them' );
check_same( 'read', $first['api_access'], 'including the agent setting' );
check_same( 'off', $first['calendar'], 'and the calendar setting' );
check_same( 'Ask before recording anyone.', $first['guidance'], 'the guidance is kept as it was written' );
check_same( [ 'roles' => [ 'members' ], 'users' => [ NAMED ] ], $first['audiences']['view'], 'and the audiences are stored' );
check_same( [ 'roles' => [ 'moderators' ], 'users' => [] ], $first['audiences']['edit'], 'each of them' );
check_same( true, contacts_policy( H, MEMBER )->can_view(), 'after a save the new audiences take effect for a fresh policy' );
check_same( true, contacts_policy( H, NAMED )->can_view(), 'including a named person' );
check_same( false, contacts_policy( H, STRANGER )->can_view(), 'and excluding a stranger' );

check_error( $settings->update( contacts_policy( H, ADMIN ), 2, [ 'audiences' => [ 'view' => [ 'roles' => [ 'everyone' ] ] ] ] ), 'contacts_audience_invalid', 'an audience may not name an unknown role' );
check_error( $settings->update( contacts_policy( H, ADMIN ), 2, [ 'audiences' => [ 'view' => [ 'users' => [ STRANGER ] ] ] ] ), 'contacts_audience_invalid', 'nor a non-member' );
check_error( $settings->update( contacts_policy( H, ADMIN ), 2, [ 'audiences' => [ 'view' => [ 'users' => [ BANNED ] ] ] ] ), 'contacts_audience_invalid', 'nor a banned person' );
check_error( $settings->update( contacts_policy( H, ADMIN ), 2, [ 'audiences' => [ 'view' => [ 'users' => [ INHERITED ] ] ] ] ), 'contacts_audience_invalid', 'nor an inherited-only member the group does not include' );

$stale_settings = $settings->update( contacts_policy( H, ADMIN ), 1, [ 'guidance' => 'Stale words' ] );
check_error( $stale_settings, 'contacts_conflict', 'a stale revision on the settings is a conflict' );
check_same( 2, $stale_settings->get_error_data()['current_revision'], 'and names the current revision' );
$second_first = $settings->update( contacts_policy( H, ADMIN ), 0, [ 'guidance' => 'First save again' ] );
check_error( $second_first, 'contacts_conflict', 'a second first save is a conflict' );
check_same( 2, $second_first->get_error_data()['current_revision'], 'with the revision that exists' );
check_same( 'Ask before recording anyone.', $settings->get( contacts_policy( H, ADMIN ) )['guidance'], 'and nothing was overwritten' );

$with_inherited = $settings->update( contacts_policy( H, ADMIN ), 2, [
    'include_inherited' => true,
    'audiences'         => [ 'view' => [ 'users' => [ INHERITED ] ] ],
] );
check( ! is_wp_error( $with_inherited ), 'switching inherited members on in the same save admits them' );
check_same( true, $with_inherited['include_inherited'], 'the setting is on' );
check_same( 3, $with_inherited['revision'], 'with a new revision' );
check_same( true, contacts_policy( H, INHERITED )->can_view(), 'and the inherited member can view straight away' );

$without_inherited = $settings->update( contacts_policy( H, ADMIN ), 3, [ 'include_inherited' => false ] );
check( ! is_wp_error( $without_inherited ), 'and off again' );
check_same( 4, $without_inherited['revision'], 'with another revision' );
check_same( [ INHERITED ], IARF_Group_Contacts_Store::audience( 'group', H, 'view' )['users'], 'a named person who no longer counts stays named' );
check_same( false, contacts_policy( H, INHERITED )->can_view(), 'but no longer passes' );

check_error( $settings->update( contacts_policy( H, ADMIN ), 4, [ 'api_access' => 'everything' ] ), 'contacts_invalid', 'an unknown agent setting is refused' );
check_error( $settings->update( contacts_policy( H, ADMIN ), 4, [ 'restrict_by' => 'everyone' ] ), 'contacts_invalid', 'and an unknown restriction setting' );
check_error( $settings->update( contacts_policy( H, ADMIN ), 4, [ 'guidance' => str_repeat( 'x', 4001 ) ] ), 'contacts_invalid', 'and guidance over the limit' );
check_error( $settings->update( contacts_policy( H, ADMIN ), 4, [ 'audiences' => 'members' ] ), 'contacts_invalid', 'and an audience that is not a list' );

// A group that never saved: the first save writes the audiences it was not given.
contacts_group( H3 );
contacts_member( H3, ADMIN, 'admin' );
contacts_member( H3, MEMBER );
contacts_member( H3, MOD, 'mod' );
$H3_before = $settings->get( contacts_policy( H3, ADMIN ) );
check_same( 0, $H3_before['revision'], 'a group that never saved has revision 0' );
check_same( false, $H3_before['configured'], 'and says it is not configured' );
check_same( [ 'view' => [ 'roles' => [ 'members' ], 'users' => [] ], 'edit' => [ 'roles' => [ 'moderators' ], 'users' => [] ], 'manage' => [ 'roles' => [], 'users' => [] ] ], $H3_before['audiences'], 'the defaults stand in until then' );
$H3_saved = $settings->update( contacts_policy( H3, ADMIN ), 0, [ 'guidance' => 'First words' ] );
check( ! is_wp_error( $H3_saved ), 'the first save creates the settings' );
check_same( 1, $H3_saved['revision'], 'at revision 1' );
check_same( true, $H3_saved['configured'], 'and configured' );
check_same( [ 'roles' => [ 'moderators' ], 'users' => [] ], $H3_saved['audiences']['edit'], 'writing the default edit audience it was not given' );
check_same( [ 'roles' => [], 'users' => [] ], $H3_saved['audiences']['manage'], 'and the default manage audience' );
check_same( 'First words', $H3_saved['guidance'], 'with what it was given' );
check_error( $settings->update( contacts_policy( H3, ADMIN ), 0, [ 'guidance' => 'Second try' ] ), 'contacts_conflict', 'a second first save is a conflict' );

// --- Settings and agents ---------------------------------------------

base_group( W );
check( ! is_wp_error( $settings->get( contacts_policy( W, ADMIN, 'agent' ) ) ), 'an agent may read the settings when API access allows it' );
$refused = $settings->update( contacts_policy( W, ADMIN, 'agent' ), 1, [ 'guidance' => 'An agent wrote this' ] );
check_error( $refused, 'contacts_setting_app_only', 'but never writes the guidance, which stays with the app' );
check_same( [ 'guidance' ], is_wp_error( $refused ) ? $refused->get_error_data()['fields'] : null, 'and the answer names the field' );
check_error( $settings->update( contacts_policy( W, ADMIN, 'agent' ), 1, [ 'restrict_by' => 'managers' ] ), 'contacts_forbidden', 'nor any other setting without full agent rights' );
contacts_configure( W, [ 'api_access' => 'read' ] );
check( ! is_wp_error( $settings->get( contacts_policy( W, ADMIN, 'agent' ) ) ), 'read-only API access still reads the settings' );
contacts_configure( W, [ 'api_access' => 'off' ] );
check_error( $settings->get( contacts_policy( W, ADMIN, 'agent' ) ), 'contacts_forbidden', 'API access off hides even the settings' );
check( ! is_wp_error( $settings->get( contacts_policy( W, ADMIN ) ) ), 'while the app is unaffected' );

// --- Warnings ---------------------------------------------------------

warning_group( 101 );
check( ! in_array( 'public_group', codes( $settings->warnings( 101 ) ), true ), 'a private group is not warned about being public' );
contacts_group( 101, [ 'status' => 'public' ] );
check( in_array( 'public_group', codes( $settings->warnings( 101 ) ), true ), 'a public group is' );
contacts_group( 101, [ 'status' => 'private' ] );
check( ! in_array( 'public_group', codes( $settings->warnings( 101 ) ), true ), 'and stops being warned when it is private again' );

warning_group( 102 );
check( ! in_array( 'member_invites', codes( $settings->warnings( 102 ) ), true ), 'invites limited to admins raise no warning' );
groups_update_groupmeta( 102, 'invite_status', 'members' );
check( in_array( 'member_invites', codes( $settings->warnings( 102 ) ), true ), 'member invites do' );
groups_delete_groupmeta( 102, 'invite_status' );
check( in_array( 'member_invites', codes( $settings->warnings( 102 ) ), true ), "and BuddyPress's empty default means members may invite" );

warning_group( 103 );
check( ! in_array( 'inherited_included', codes( $settings->warnings( 103 ) ), true ), 'a group without inherited members is not warned' );
contacts_configure( 103, [ 'include_inherited' => true ] );
check( in_array( 'inherited_included', codes( $settings->warnings( 103 ) ), true ), 'including them is flagged' );

warning_group( 104 );
check( ! in_array( 'wide_manage_audience', codes( $settings->warnings( 104 ) ), true ), 'a narrow manage audience is not flagged' );
contacts_configure( 104, [], [ 'manage' => [ 'roles' => [ 'members' ] ] ] );
check( in_array( 'wide_manage_audience', codes( $settings->warnings( 104 ) ), true ), 'managing by all members is flagged' );
contacts_configure( 104, [], [ 'manage' => [ 'roles' => [ 'moderators' ] ] ] );
check( in_array( 'wide_manage_audience', codes( $settings->warnings( 104 ) ), true ), 'and managing by all moderators' );
contacts_configure( 104, [], [ 'manage' => [ 'users' => [ MANAGER ] ] ] );
check( ! in_array( 'wide_manage_audience', codes( $settings->warnings( 104 ) ), true ), 'a few named managers are not' );

warning_group( 105 );
check( ! in_array( 'former_members_named', codes( $settings->warnings( 105 ) ), true ), 'no named person, no warning' );
contacts_configure( 105, [], [ 'view' => [ 'roles' => [ 'members' ], 'users' => [ REMOVED ] ] ] );
check( in_array( 'former_members_named', codes( $settings->warnings( 105 ) ), true ), 'a named person who left is flagged' );
contacts_member( 105, REMOVED );
check( ! in_array( 'former_members_named', codes( $settings->warnings( 105 ) ), true ), 'and stops being flagged once they rejoin' );
contacts_unmember( 105, REMOVED );
check( in_array( 'former_members_named', codes( $settings->warnings( 105 ) ), true ), 'and is flagged again when they leave' );

warning_group( 106 );
check( ! in_array( 'editors_outside_view', codes( $settings->warnings( 106 ) ), true ), 'an edit audience inside the view audience is fine' );
contacts_configure( 106, [], [ 'view' => [ 'users' => [ NAMED ] ], 'edit' => [ 'roles' => [ 'moderators' ] ] ] );
check( in_array( 'editors_outside_view', codes( $settings->warnings( 106 ) ), true ), 'moderators who may edit but cannot see are flagged' );
contacts_configure( 106, [], [ 'view' => [ 'roles' => [ 'moderators' ] ], 'edit' => [ 'roles' => [ 'members' ] ] ] );
check( in_array( 'editors_outside_view', codes( $settings->warnings( 106 ) ), true ), 'and plain members who may edit but cannot see' );
contacts_configure( 106, [], [ 'view' => [ 'roles' => [ 'members' ] ], 'edit' => [ 'roles' => [ 'moderators' ] ] ] );
check( ! in_array( 'editors_outside_view', codes( $settings->warnings( 106 ) ), true ), 'a moderator passes a members audience, so that combination is fine' );

warning_group( 107 );
check( ! in_array( 'label_without_editors', codes( $settings->warnings( 107 ) ), true ), 'with no labels there is nothing to flag' );
$locked_label = contacts_label( 107, 'Named editing only', [ 'edit' => [ 'users' => [ NAMED ] ] ] );
check( in_array( 'label_without_editors', codes( $settings->warnings( 107 ) ), true ), 'a label only a non-editor passes is flagged' );
contacts_configure( 107, [], [ 'edit' => [ 'roles' => [ 'moderators' ], 'users' => [ NAMED ] ] ] );
check( ! in_array( 'label_without_editors', codes( $settings->warnings( 107 ) ), true ), 'once that person may edit, the label is fine' );

warning_group( 108 );
check( ! in_array( 'agents_read_write', codes( $settings->warnings( 108 ) ), true ), 'with no kept label, agent writes are not flagged' );
$offline = contacts_label( 108, 'Offline only', [ 'kept_from_external' => true ] );
check( in_array( 'agents_read_write', codes( $settings->warnings( 108 ) ), true ), 'a kept label beside open agent writes is flagged' );
contacts_configure( 108, [ 'api_access' => 'read' ] );
check( ! in_array( 'agents_read_write', codes( $settings->warnings( 108 ) ), true ), 'read-only agents are not' );
foreach ( $settings->warnings( 108 ) as $warning ) {
    check( is_string( $warning['code'] ) && '' !== $warning['message'], 'every warning carries a translated message' );
}

warning_group( 109 );
check( ! in_array( 'suppression_unavailable', codes( $settings->warnings( 109 ) ), true ), 'suppression with a key raises no warning' );
update_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION, '0' );
check( ! in_array( 'suppression_unavailable', codes( $settings->warnings( 109 ) ), true ), 'and neither does suppression switched off' );
update_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION, '1' );

// --- The change log ---------------------------------------------------

base_group( 25 );
$log_group = 25;
$kept = contacts_label( $log_group, 'Kept offline', [ 'kept_from_external' => true ] );
$r_kept = contacts_record( $log_group, 'Kept record', [ 'labels' => [ $kept ] ] );
$r_open = contacts_record( $log_group, 'Open for the log' );
$e_kept = contacts_entry( $log_group, $r_kept, 'An entry kept offline' );
IARF_Group_Contacts_Store::log_change( $log_group, 'contact', $r_kept, 'update', [ 'notes' ], ADMIN, 'app' );
IARF_Group_Contacts_Store::log_change( $log_group, 'contact', $r_open, 'update', [ 'notes' ], ADMIN, 'agent' );
IARF_Group_Contacts_Store::log_change( $log_group, 'entry', $e_kept, 'update', [ 'summary' ], ADMIN, 'app' );
IARF_Group_Contacts_Store::log_change( $log_group, 'label', $kept, 'create', [ 'label' ], ADMIN, 'app' );

check_error( $changes->list( contacts_policy( $log_group, MEMBER ), [] ), 'contacts_forbidden', 'a member may not read the change log' );
check_error( $changes->list( contacts_policy( $log_group, MOD ), [] ), 'contacts_forbidden', 'nor a moderator who is not a manager' );

$app_log = $changes->list( contacts_policy( $log_group, MANAGER ), [] );
check( ! is_wp_error( $app_log ), 'a manager reads the change log' );
check( $app_log['total'] >= 3, 'with every row of the group' );
check( 50 === $app_log['per_page'], 'fifty rows to a page by default' );
check( in_array( 'contact:' . $r_kept, objects( $app_log['items'] ), true ), 'including a record kept from external services' );
check( in_array( 'entry:' . $e_kept, objects( $app_log['items'] ), true ), 'its entry' );
check_same( 'Kept record', row( $app_log['items'], 'contact', $r_kept )['object_name'], 'a row names the record as it is now' );
check_same( 'Kept record', row( $app_log['items'], 'entry', $e_kept )['object_name'], 'an entry is named after its record' );
$ids = array_column( $app_log['items'], 'id' );
$descending = $ids;
rsort( $descending );
check_same( $descending, $ids, 'rows come newest first' );
check( isset( $app_log['people'][ ADMIN ] ), 'the people who acted come with the log' );

$agent_log = $changes->list( contacts_policy( $log_group, MANAGER, 'agent' ), [] );
check( ! is_wp_error( $agent_log ), 'an agent acting for a manager reads the log' );
check( ! in_array( 'contact:' . $r_kept, objects( $agent_log['items'] ), true ), 'but is not told about a record kept from external services' );
check( ! in_array( 'entry:' . $e_kept, objects( $agent_log['items'] ), true ), 'nor about its entries' );
check( ! in_array( 'label:' . $kept, objects( $agent_log['items'] ), true ), 'nor about a label kept from external services' );
check( in_array( 'contact:' . $r_open, objects( $agent_log['items'] ), true ), 'while ordinary changes remain' );
check( $agent_log['total'] < $app_log['total'], 'and the total follows what it may see' );

$only_labels = $changes->list( contacts_policy( $log_group, ADMIN ), [ 'object_type' => 'label' ] );
check( ! is_wp_error( $only_labels ), 'the log filters by object type' );
foreach ( $only_labels['items'] as $entry ) {
    check_same( 'label', $entry['object_type'], 'every row of a label filter is about a label' );
}
$only_one = $changes->list( contacts_policy( $log_group, ADMIN ), [ 'object_type' => 'contact', 'object_id' => $r_open ] );
check_same( [ $r_open ], array_map( static fn( $entry ) => $entry['object_id'], $only_one['items'] ), 'and by one object' );

$page_one = $changes->list( contacts_policy( $log_group, ADMIN ), [ 'per_page' => 1, 'page' => 1 ] );
check_same( 1, count( $page_one['items'] ), 'a page holds what was asked for' );
check_same( true, $page_one['has_more'], 'and says there is more' );
$page_two = $changes->list( contacts_policy( $log_group, ADMIN ), [ 'per_page' => 1, 'page' => 2 ] );
check( $page_one['items'][0]['id'] !== $page_two['items'][0]['id'], 'the next page holds the next row' );
check_same( 100, $changes->list( contacts_policy( $log_group, ADMIN ), [ 'per_page' => 1000 ] )['per_page'], 'a page never holds more than a hundred rows' );
check_same( false, $changes->list( contacts_policy( $log_group, ADMIN ), [ 'per_page' => 100, 'page' => 1 ] )['has_more'], 'and the last page says so' );

// Logged field names only, never a value or a name.
$label_rows = $changes->list( contacts_policy( $log_group, ADMIN ), [ 'object_type' => 'label' ] );
$logged_fields = [];
foreach ( $label_rows['items'] as $entry ) {
    foreach ( $entry['changed_fields'] as $field ) {
        $logged_fields[] = $field;
        check( 1 === preg_match( '/^[a-z0-9_\-]+$/', $field ), "a logged field is a key, not text: {$field}" );
        check( ! str_contains( $field, 'Kept offline' ), 'no label name reaches the log' );
    }
}
check( in_array( 'label', $logged_fields, true ), 'a label change logs that field' );

$quick = $labels->create( contacts_policy( $log_group, ADMIN ), [ 'label' => 'Gone at once' ] );
check( ! is_wp_error( $quick ), 'a label is created for the log test' );
$labels->delete( contacts_policy( $log_group, ADMIN ), $quick['id'], 1 );
$log_after = $changes->list( contacts_policy( $log_group, ADMIN ), [ 'object_type' => 'label', 'object_id' => $quick['id'] ] );
$delete_row = row( $log_after['items'], 'label', $quick['id'], 'delete' );
check( null !== $delete_row, 'the deletion is logged' );
check_same( null, $delete_row['object_name'], 'and a deleted label has no current name' );

$settings_log = $changes->list( contacts_policy( H, ADMIN ), [ 'object_type' => 'settings' ] );
check( ! is_wp_error( $settings_log ), 'a group admin reads the settings history' );
check( $settings_log['total'] >= 3, 'one row for each successful save' );
foreach ( $settings_log['items'] as $entry ) {
    check_same( null, $entry['object_id'], 'settings rows name no object' );
    check_same( null, $entry['object_name'], 'and so have no name' );
    foreach ( $entry['changed_fields'] as $field ) {
        check( 1 === preg_match( '/^[a-z0-9_\-]+$/', $field ), "a settings field is a key, not text: {$field}" );
    }
    check( ! in_array( 'Ask before recording anyone.', $entry['changed_fields'], true ), 'no guidance text reaches the log' );
}


// --- A lead who has left blocks no label rule -------------------------------

contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_configure( G, [], [ 'view' => [ 'roles' => [ 'members' ] ], 'edit' => [ 'roles' => [ 'members' ] ] ] );
$labels = new IARF_Group_Contacts_Labels_Service();
$departed_label = contacts_label( G, 'Led by people who come and go' );
contacts_record( G, 'Led by someone who left', [ 'lead_user_id' => NAMED, 'labels' => [ $departed_label ] ] );
contacts_unmember( G, NAMED );
$tightened = $labels->update( contacts_policy( G, ADMIN ), $departed_label, 1, [ 'view' => [ 'roles' => [], 'users' => [] ] ] );
check( ! is_wp_error( $tightened ), 'a lead who has left does not block a label rule' );
contacts_record( G, 'Led by a current member', [ 'lead_user_id' => MEMBER, 'labels' => [ $departed_label ] ] );
check_error(
    $labels->update( contacts_policy( G, ADMIN ), $departed_label, (int) $tightened['revision'], [ 'view' => [ 'roles' => [], 'users' => [ ADMIN ] ] ] ),
    'contacts_lead_cannot_see',
    'a lead who is still a member still blocks a rule that would hide the record from them'
);

// --- Labels: names held out of sight ---------------------------------

// Refusing a name that only a hidden label holds would confirm that label
// exists and what it is called, so such a name is free to the caller.
const L = 31;
base_group( L );
$witness = contacts_label( L, 'Witness protection', [ 'view' => [ 'users' => [ ADMIN ] ] ] );
contacts_label( L, 'Sanctions screening', [ 'kept_from_external' => true ] );
$twin = $labels->create( contacts_policy( L, MEMBER ), [ 'label' => 'witness PROTECTION' ] );
check( ! is_wp_error( $twin ), 'a name held only by a label out of sight is free to the caller' );
check( ! is_wp_error( $twin ) && $twin['id'] !== $witness, 'and makes a label of its own' );
check_error( $labels->create( contacts_policy( L, MEMBER ), [ 'label' => 'Witness Protection' ] ), 'contacts_label_exists', 'a name the caller can see is still refused' );
check( ! is_wp_error( $labels->create( contacts_policy( L, MEMBER, 'agent' ), [ 'label' => 'Sanctions screening' ] ) ), 'an agent may take the name of a label kept from it' );
$press_l = contacts_label( L, 'Press' );
check_error( $labels->update( contacts_policy( L, MANAGER ), $press_l, 1, [ 'label' => 'Witness protection' ] ), 'contacts_label_exists', 'a manager sees every label, so a name in use is refused to them' );

// Deleting a label kept from agents opens its records to them, as clearing the flag would.
$kept_l = contacts_label( L, 'Kept away', [ 'kept_from_external' => true ] );
check_error( $labels->delete( contacts_policy( L, MANAGER ), $kept_l, 1 ), 'contacts_forbidden', 'a manager who is not a group admin may not delete a label kept from agents' );
check( ! is_wp_error( $labels->delete( contacts_policy( L, ADMIN ), $kept_l, 1 ) ), 'a group admin in the app may' );

// --- Who learns from the group settings that contacts are on ---------

const L2 = 32;
base_group( L2 );
contacts_configure( L2, [], [
    'view'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
    'manage' => [ 'users' => [] ],
] );
contacts_user( 40, 'Site admin', [ 'manage_options' ] );
check_same( true, IARF_Group_Contacts_Policy::may_know_of_feature( L2, ADMIN ), 'a group admin, who switches contacts on and off, may know of them' );
check_same( true, IARF_Group_Contacts_Policy::may_know_of_feature( L2, MOD ), 'so may the directory audience' );
check_same( false, IARF_Group_Contacts_Policy::may_know_of_feature( L2, MEMBER ), 'a member outside that audience reads the group settings without the switch' );
check_same( false, IARF_Group_Contacts_Policy::may_know_of_feature( L2, STRANGER ), 'as does someone outside the group' );
check_same( false, IARF_Group_Contacts_Policy::may_know_of_feature( L2, 0 ), 'and a visitor' );
check_same( true, IARF_Group_Contacts_Policy::may_know_of_feature( L2, 40 ), 'site administrators, who may change any group, see it' );

// --- Levels: ranked labels ---------------------------------------------

const LV = 33;
base_group( LV );
$manager_lv = contacts_policy( LV, MANAGER );
$level_one = $labels->create( $manager_lv, [ 'label' => 'Confidential', 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ] ] );
check( ! is_wp_error( $level_one ), 'a manager creates a level with its audience in one request' );
check_same( [ 1, [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ], true ], [ $level_one['rank'] ?? null, $level_one['view'] ?? null, $level_one['restricting'] ?? null ], 'and the answer is the created label' );
check_error( $labels->create( $manager_lv, [ 'label' => 'Also one', 'rank' => 1 ] ), 'contacts_rank_taken', 'a rank is used once in a group' );
check_same( 400, $labels->create( $manager_lv, [ 'label' => 'Also one', 'rank' => 1 ] )->get_error_data()['status'], 'as a validation error' );
foreach ( [ 5, -1, 'x', '12', 1.5 ] as $bad_rank ) {
    $refused = $labels->create( $manager_lv, [ 'label' => 'Out of range', 'rank' => $bad_rank ] );
    check_error( $refused, 'rest_invalid_param', 'rank ' . json_encode( $bad_rank ) . ' is outside 0 to 4' );
    check( is_wp_error( $refused ) && isset( $refused->get_error_data()['params']['rank'] ), 'and names the parameter as WordPress would' );
}
$level_two = $labels->create( $manager_lv, [ 'label' => 'Secret', 'rank' => '2', 'default_person' => true, 'view' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
check_same( 2, $level_two['rank'] ?? null, 'a rank may come as a digit' );
check_error( $labels->create( $manager_lv, [ 'label' => 'Top', 'rank' => 3, 'default_person' => true ] ), 'contacts_one_default_level', 'one level at most is the default for people' );
$level_three = $labels->create( $manager_lv, [ 'label' => 'Top', 'rank' => 3, 'default_organisation' => true ] );
check( ! is_wp_error( $level_three ), 'another may be the default for organisations' );
$plain_lv = $labels->create( contacts_policy( LV, MEMBER ), [ 'label' => 'Plain' ] );
check_error( $labels->update( $manager_lv, (int) $plain_lv['id'], 1, [ 'rank' => 2 ] ), 'contacts_rank_taken', 'a label cannot take a rank in use' );
$ranked_plain = $labels->update( $manager_lv, (int) $plain_lv['id'], 1, [ 'rank' => 4 ] );
check_same( 4, $ranked_plain['rank'] ?? null, 'a manager gives a label a free rank' );
check_error( $labels->update( contacts_policy( LV, NAMED ), (int) $plain_lv['id'], 2, [ 'rank' => 0 ] ), 'contacts_forbidden', 'an editor who sees it may not change it' );
check_error( $labels->update( contacts_policy( LV, MEMBER ), (int) $plain_lv['id'], 2, [ 'rank' => 0 ] ), 'contacts_not_found', 'and an editor who fails a lower level does not see it at all' );
check_same( [ 'id', 'label', 'rank' ], array_slice( array_keys( item( $labels->list( $manager_lv )['items'], (int) $level_one['id'] ) ), 0, 3 ), 'the list carries the rank after the name' );

// Kept from external services: setting it takes a group admin, clearing it the app.
check_error( $labels->create( $manager_lv, [ 'label' => 'Kept by a manager', 'kept_from_external' => true ] ), 'contacts_forbidden', 'a manager who is not a group admin cannot create a kept label' );
$kept_lv = $labels->create( contacts_policy( LV, ADMIN ), [ 'label' => 'Kept by an admin', 'kept_from_external' => true ] );
check_same( true, $kept_lv['kept_from_external'] ?? null, 'a group admin can' );
contacts_configure( LV, [ 'api_access' => 'full', 'api_full_until' => null ] );
$full_agent = contacts_policy( LV, ADMIN, 'agent' );
$agent_rule = $labels->create( $full_agent, [ 'label' => 'Set by an agent', 'view' => [ 'roles' => [ 'moderators' ], 'users' => [] ] ] );
check_error( $agent_rule, 'contacts_forbidden', 'review 2: where a label is kept, even an agent with full rights creates no label with rules' );
check_same( 'protected_group', $agent_rule instanceof WP_Error ? ( $agent_rule->get_error_data()['reason'] ?? null ) : null, 'review 2: and is told why' );
// A kept label is out of an agent's sight, so the not-found answer comes
// before the app-only rule for clearing the flag could.
check_error( $labels->update( $full_agent, (int) $kept_lv['id'], 1, [ 'kept_from_external' => false ] ), 'contacts_not_found', 'an agent with full rights cannot clear the kept flag: it cannot find the label' );
check_error( $labels->update( contacts_policy( LV, MANAGER ), (int) $kept_lv['id'], 1, [ 'kept_from_external' => false ] ), 'contacts_forbidden', 'nor can a manager who is not a group admin' );
check_error( $labels->delete( $full_agent, (int) $kept_lv['id'], 1 ), 'contacts_not_found', 'an agent cannot even find a kept label to delete it' );
check_error( $labels->update( contacts_policy( LV, MANAGER, 'agent' ), (int) $kept_lv['id'], 1, [ 'label' => 'Renamed' ] ), 'contacts_not_found', 'nor rename it' );
$released = $labels->update( contacts_policy( LV, ADMIN ), (int) $kept_lv['id'], 1, [ 'kept_from_external' => false ] );
check_same( false, $released['kept_from_external'] ?? null, 'a group admin clears it in the app' );
$agent_rule = $labels->create( contacts_policy( LV, ADMIN, 'agent' ), [ 'label' => 'Set by an agent', 'view' => [ 'roles' => [ 'moderators' ], 'users' => [] ] ] );
check( ! is_wp_error( $agent_rule ), 'with nothing kept, an agent with full rights creates a label with rules' );
contacts_configure( LV, [ 'api_access' => 'read_write' ] );
check_error( $labels->create( contacts_policy( LV, ADMIN, 'agent' ), [ 'label' => 'Not without full rights', 'rank' => 0, 'view' => [ 'roles' => [], 'users' => [ ADMIN ] ] ] ), 'contacts_forbidden', 'without full rights an agent creates plain labels only' );
check( ! is_wp_error( $labels->create( contacts_policy( LV, ADMIN, 'agent' ), [ 'label' => 'Plain from an agent', 'rank' => 0 ] ) ), 'which it may' );

// A label out of sight answers 404 to PATCH and DELETE, for every caller, before any other check.
check_error( $labels->update( contacts_policy( LV, MEMBER ), (int) $level_two['id'], 1, [ 'rank' => 4 ] ), 'contacts_not_found', 'an editor who cannot see a level gets not found from PATCH' );
check_error( $labels->delete( contacts_policy( LV, MEMBER ), (int) $level_two['id'], 1 ), 'contacts_not_found', 'and from DELETE' );
check_error( $labels->update( contacts_policy( LV, MOD ), (int) $level_two['id'], 999, [ 'rank' => 9 ] ), 'contacts_not_found', 'a moderator outside both audiences too, whatever else is wrong with the request' );
check_error( $labels->update( contacts_policy( LV, MEMBER ), (int) $level_three['id'], 1, [ 'label' => 'Top' ] ), 'contacts_not_found', 'a level above one the member fails is out of sight too' );

// --- Settings: agents, the statement and the app-only fields --------------

const ST = 34;
base_group( ST );
$admin_st = contacts_policy( ST, ADMIN );
$read_st = static fn() => $settings->get( contacts_policy( ST, ADMIN ) );
$revision_st = (int) $read_st()['revision'];
$no_period = $settings->update( $admin_st, $revision_st, [ 'api_access' => 'full' ] );
check_error( $no_period, 'rest_invalid_param', 'everything takes a period' );
check( is_wp_error( $no_period ) && isset( $no_period->get_error_data()['params']['api_full_for'] ), 'named as the api_full_for parameter' );
check_error( $settings->update( $admin_st, $revision_st, [ 'api_access' => 'full', 'api_full_for' => 'week' ] ), 'rest_invalid_param', 'of an hour, a day or until changed' );
$hour = $settings->update( $admin_st, $revision_st, [ 'api_access' => 'full', 'api_full_for' => 'hour' ] );
check_same( [ 'full', 'full' ], [ $hour['api_access'] ?? null, $hour['api_access_effective'] ?? null ], 'a group admin gives agents everything for an hour' );
$until = strtotime( (string) ( $hour['api_full_until'] ?? '' ) );
check( abs( $until - ( time() + 3600 ) ) < 5, 'ending an hour from now' );
check( (bool) preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ( $hour['api_full_until'] ?? '' ) ), 'in ISO 8601 UTC' );
check( in_array( 'agents_full', codes( $hour['warnings'] ), true ), 'and the settings warn about it' );
$day = $settings->update( $admin_st, (int) $hour['revision'], [ 'api_access' => 'full', 'api_full_for' => 'day' ] );
check( abs( strtotime( (string) $day['api_full_until'] ) - ( time() + 86400 ) ) < 5, 'or for a day' );
$sent_back = $settings->update( $admin_st, (int) $day['revision'], [ 'api_access' => 'full' ] );
check_same( $day['api_full_until'], $sent_back['api_full_until'] ?? null, 'full sent back while in force keeps its period' );
$always = $settings->update( $admin_st, (int) $sent_back['revision'], [ 'api_access' => 'full', 'api_full_for' => 'always' ] );
check_same( null, $always['api_full_until'], 'or until changed' );
$wpdb->query( 'UPDATE ' . IARF_Group_Contacts_Schema::table( 'settings' ) . " SET api_full_until = '2000-01-01 00:00:00' WHERE group_id = " . ST );
IARF_Group_Contacts_Settings::forget( ST );
$expired = $read_st();
check_same( [ 'full', 'read_write' ], [ $expired['api_access'], $expired['api_access_effective'] ], 'once the period has passed, full reads as read and write' );
check( ! in_array( 'agents_full', codes( $expired['warnings'] ), true ), 'and no longer warns' );
$read_only = $settings->update( $admin_st, (int) $expired['revision'], [ 'api_access' => 'read', 'api_full_for' => 'day' ] );
check_same( [ 'read', null ], [ $read_only['api_access'], $read_only['api_full_until'] ], 'any other agent setting clears the period, and ignores api_full_for' );

// The statement and its versions.
check_error( $settings->update( $admin_st, (int) $read_only['revision'], [ 'statement' => str_repeat( 'x', 4001 ) ] ), 'contacts_invalid', 'a statement over 4000 characters is refused' );
$written = $settings->update( $admin_st, (int) $read_only['revision'], [ 'statement' => 'Record only what helps the work.' ] );
check_same( [ 'Record only what helps the work.', false, 0 ], [ $written['statement'], $written['statement_required'], $written['statement_version'] ], 'a statement can be written before it is required' );
$required = $settings->update( $admin_st, (int) $written['revision'], [ 'statement_required' => true ] );
check_same( [ true, 1 ], [ $required['statement_required'], $required['statement_version'] ], 'requiring it makes version 1' );
check_same( 1, IARF_Group_Contacts_Store::acknowledgements( ST, 'contacts', [ ADMIN ] )[ ADMIN ]['version'] ?? null, 'and records the saver\'s own acceptance' );
check_same( [ false, true ], [ contacts_policy( ST, ADMIN )->needs_statement(), contacts_policy( ST, MEMBER )->needs_statement() ], 'so the saver is not asked, and everyone else is' );
check_error( $changes->list( contacts_policy( ST, MANAGER ), [ 'object_type' => 'settings' ] ), 'contacts_forbidden', 'a manager who has not accepted the statement does not read the log' );
$settings_rows = $changes->list( contacts_policy( ST, ADMIN ), [ 'object_type' => 'settings' ] );
check( in_array( 'statement_version', $settings_rows['items'][0]['changed_fields'] ?? [], true ), 'the log names the new version as a changed field' );
$same = $settings->update( $admin_st, (int) $required['revision'], [ 'statement' => 'Record only what helps the work, and nothing else.' ] );
check_same( 1, $same['statement_version'], 'editing the text alone does not ask again' );
$again = $settings->update( $admin_st, (int) $same['revision'], [ 'statement_ask_again' => true ] );
check_same( 2, $again['statement_version'], 'asking again moves the version on' );
check_same( 2, IARF_Group_Contacts_Store::acknowledgements( ST, 'contacts', [ ADMIN ] )[ ADMIN ]['version'] ?? null, 'and the saver accepts the new version' );
$not_required = $settings->update( $admin_st, (int) $again['revision'], [ 'statement_required' => false, 'statement_ask_again' => true ] );
check_same( [ false, 2 ], [ $not_required['statement_required'], $not_required['statement_version'] ], 'asking again while the statement is not required changes no version' );
$back_on = $settings->update( $admin_st, (int) $not_required['revision'], [ 'statement_required' => true ] );
check_same( 2, $back_on['statement_version'], 'requiring it again keeps the version members accepted' );

// App-only fields, from an external origin with full rights: changed refuses the whole save, unchanged passes.
contacts_configure( ST, [ 'api_access' => 'full', 'api_full_until' => null ] );
$agent_st = contacts_policy( ST, ADMIN, 'agent' );
$current_st = $read_st();
$whole = array_intersect_key( $current_st, array_flip( [ 'restrict_by', 'entry_editing', 'include_inherited', 'api_access', 'calendar', 'guidance', 'statement', 'statement_required', 'audiences' ] ) );
$whole['audiences'] = array_map( static fn( $audience ) => [ 'roles' => $audience['roles'], 'users' => $audience['users'] ], $current_st['audiences'] );
$echoed = $settings->update( $agent_st, (int) $current_st['revision'], $whole + [ 'api_full_for' => 'always', 'statement_ask_again' => false ] );
check( ! is_wp_error( $echoed ), 'an agent may send the settings back whole' );
check_same( [ 'Record only what helps the work, and nothing else.', 2, null ], [ $echoed['statement'] ?? null, $echoed['statement_version'] ?? null, is_array( $echoed ) && array_key_exists( 'api_full_until', $echoed ) ? $echoed['api_full_until'] : 'missing' ], 'which changes no app-only value' );
$current_st = $read_st();
$app_only_changes = [
    'api_access' => [ 'api_access' => 'read' ],
    'api_full_for' => [ 'api_access' => 'full', 'api_full_for' => 'hour' ],
    'guidance' => [ 'guidance' => 'Written by an agent' ],
    'statement' => [ 'statement' => 'Written by an agent' ],
    'statement_required' => [ 'statement_required' => false ],
    'statement_ask_again' => [ 'statement_ask_again' => true ],
];
foreach ( $app_only_changes as $field => $body ) {
    $refused = $settings->update( $agent_st, (int) $current_st['revision'], $body + [ 'restrict_by' => 'managers' ] );
    check_error( $refused, 'contacts_setting_app_only', "an agent with full rights may not change {$field}" );
    check_same( [ $field ], is_wp_error( $refused ) ? $refused->get_error_data()['fields'] : null, "the answer names {$field}" );
    check_same( 403, is_wp_error( $refused ) ? $refused->get_error_data()['status'] : null, 'with status 403' );
}
check_same( [ (int) $current_st['revision'], 'editors' ], [ (int) $read_st()['revision'], $read_st()['restrict_by'] ], 'and none of those saves changed anything, the allowed field included' );
$several = $settings->update( $agent_st, (int) $current_st['revision'], [ 'guidance' => 'x', 'statement' => 'y' ] );
check_same( [ 'guidance', 'statement' ], is_wp_error( $several ) ? $several->get_error_data()['fields'] : null, 'several app-only fields are named together' );
$other = $settings->update( $agent_st, (int) $current_st['revision'], [ 'restrict_by' => 'managers', 'audiences' => [ 'manage' => [ 'roles' => [], 'users' => [ MANAGER, NAMED ] ] ] ] );
check_same( 'managers', $other['restrict_by'] ?? null, 'with full rights it changes the other settings' );
check_same( [ NAMED, MANAGER ], $other['audiences']['manage']['users'] ?? null, 'the managers included, in a group with nothing kept' );
contacts_label( ST, 'Kept here', [ 'kept_from_external' => true ] );
$agent_st = contacts_policy( ST, ADMIN, 'agent' );
$protected = $settings->update( $agent_st, (int) $other['revision'], [ 'audiences' => [ 'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ] ], 'include_inherited' => true ] );
check_error( $protected, 'contacts_setting_app_only', 'in a protected group the managers and inherited members stay with the app' );
check_same( [ 'audiences.manage', 'include_inherited' ], is_wp_error( $protected ) ? $protected->get_error_data()['fields'] : null, 'both named' );
check( ! is_wp_error( $settings->update( $agent_st, (int) $other['revision'], [ 'audiences' => [ 'manage' => [ 'roles' => [], 'users' => [ NAMED, MANAGER ] ] ], 'include_inherited' => false ] ) ), 'unchanged, they pass' );
check( ! is_wp_error( $settings->update( $admin_st, (int) $read_st()['revision'], [ 'include_inherited' => true ] ) ), 'and the app changes them' );

// --- Warnings: levels that do not nest ------------------------------------

warning_group( 35 );
contacts_configure( 35, [], [ 'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ] ] );
$nest_one = contacts_label( 35, 'Confidential', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
$nest_two = contacts_label( 35, 'Secret', [ 'rank' => 2, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED, MANAGER, REMOVED ] ] ] );
contacts_label( 35, 'Top', [ 'rank' => 3 ] );
$nesting = null;
foreach ( $settings->warnings( 35 ) as $warning ) {
    if ( 'levels_not_nested' === $warning['code'] ) $nesting = $warning;
}
check( null !== $nesting, 'a member named for a level who fails a lower one is warned about' );
check_same( [ [ 'id' => NAMED, 'name' => 'Person ' . NAMED ] ], $nesting['data']['people'] ?? null, 'the data names the people, not managers or former members' );
check_same( [ [ 'id' => $nest_one, 'name' => 'Confidential', 'rank' => 1 ], [ 'id' => $nest_two, 'name' => 'Secret', 'rank' => 2 ] ], $nesting['data']['labels'] ?? null, 'and the levels, lowest first' );
check_same( [ 'code', 'message', 'data' ], array_keys( (array) $nesting ), 'in the shape of every warning, with its data' );
IARF_Group_Contacts_Store::replace_audience( 35, 'label', $nest_two, 'view', [ 'roles' => [], 'users' => [ MEMBER, MANAGER, REMOVED ] ] );
check( ! in_array( 'levels_not_nested', codes( $settings->warnings( 35 ) ), true ), 'nested levels raise no warning' );

// --- The change log: by route, and agent activity --------------------------

const CL = 36;
base_group( CL );
foreach ( [ 'app', 'agent', 'api', 'system', 'agent' ] as $i => $via ) {
    IARF_Group_Contacts_Store::log_change( CL, 'settings', null, 'update', [ 'guidance' ], ADMIN, $via );
}
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'changes' ), [ 'group_id' => CL, 'object_type' => 'settings', 'action' => 'update', 'changed_fields' => '["guidance"]', 'via' => 'agent', 'user_id' => ADMIN, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ) ] );
$by_via = static fn( string $via ) => array_column( $changes->list( contacts_policy( CL, ADMIN ), [ 'via' => $via ] )['items'], 'via' );
check_same( [ 'agent', 'agent', 'agent' ], $by_via( 'agent' ), 'the log filters by route' );
check_same( [ 'app' ], $by_via( 'app' ), 'the app' );
check_same( [ 'system' ], $by_via( 'system' ), 'the system' );
$external = $by_via( 'external' );
sort( $external );
check_same( [ 'agent', 'agent', 'agent', 'api' ], $external, 'external means agents and API clients together' );
check_same( 6, count( $changes->list( contacts_policy( CL, ADMIN ), [ 'via' => 'pigeon' ] )['items'] ), 'an unknown route filters nothing' );
check_same( 3, $changes->agent_changes_7d( contacts_policy( CL, MANAGER ) ), 'agent activity counts the last seven days of agents and API clients' );
check_same( 0, $changes->agent_changes_7d( contacts_policy( CL, MEMBER ) ), 'for managers only' );

// --- After the review of 5 December ----------------------------------------

$labels = new IARF_Group_Contacts_Labels_Service();
$settings = new IARF_Group_Contacts_Settings_Service();
$changes = new IARF_Group_Contacts_Changes_Service();

/**
 * A group that gives agents everything, with three levels: Restricted (read
 * by MEMBER), Internal (MEMBER and NAMED) and, kept from agents, Witnesses
 * (MEMBER and MOD). MANAGER manages without being an admin.
 *
 * @return array{0:int,1:int,2:int} The levels, lowest first.
 */
function protected_levels( int $group_id ): array {
    contacts_group( $group_id );
    contacts_member( $group_id, ADMIN, 'admin' );
    contacts_member( $group_id, MOD, 'mod' );
    contacts_member( $group_id, MEMBER );
    contacts_member( $group_id, NAMED );
    contacts_member( $group_id, MANAGER );
    contacts_configure( $group_id, [ 'api_access' => 'full', 'api_full_until' => null ], [
        'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
        'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
    ] );
    return [
        contacts_label( $group_id, 'Restricted', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] ),
        contacts_label( $group_id, 'Internal', [ 'rank' => 2, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ] ] ),
        contacts_label( $group_id, 'Witnesses', [ 'rank' => 3, 'kept_from_external' => true, 'view' => [ 'roles' => [], 'users' => [ MEMBER, MOD ] ] ] ),
    ];
}

/** @return array<string,mixed>|null The data of the nesting warning, if there is one. */
function nesting_data( array $warnings ): ?array {
    foreach ( $warnings as $warning ) {
        if ( 'levels_not_nested' === $warning['code'] ) return $warning['data'];
    }
    return null;
}

function label_revision( int $group_id, int $label_id ): int {
    return (int) IARF_Group_Contacts_Store::labels( $group_id )[ $label_id ]['revision'];
}

/** @param mixed $result */
function app_only_fields( $result ): ?array {
    return $result instanceof WP_Error && 'contacts_setting_app_only' === $result->get_error_code() ? ( $result->get_error_data()['fields'] ?? null ) : null;
}

contacts_world();
const PG = 50;
const OG = 51;
[ $low, $middle, $kept_level ] = protected_levels( PG );
$witness = contacts_record( PG, 'Secret witness', [ 'labels' => [ $kept_level ] ] );

// Warning data names no kept level, and no one named only through one (poc1, part 1).
$app_nesting = nesting_data( $settings->get( contacts_policy( PG, ADMIN ) )['warnings'] );
check_same( [ MOD, NAMED ], array_column( $app_nesting['people'] ?? [], 'id' ), 'review: in the app the nesting warning names everyone a lower level leaves out' );
check_same( [ $low, $middle, $kept_level ], array_column( $app_nesting['labels'] ?? [], 'id' ), 'review: and every level involved' );
$agent_nesting = nesting_data( $settings->get( contacts_policy( PG, ADMIN, 'agent' ) )['warnings'] );
check_same( [ [ 'id' => NAMED, 'name' => 'Person ' . NAMED ] ], $agent_nesting['people'] ?? null, 'review: an agent is not told of someone named only for a kept level' );
check_same( [ $low, $middle ], array_column( $agent_nesting['labels'] ?? [], 'id' ), 'review: nor of the kept level' );

// No rank oracle for agents in a protected group (poc1, part 2).
$agent = contacts_policy( PG, ADMIN, 'agent' );
check_same( [ 'rank' ], app_only_fields( $labels->create( $agent, [ 'label' => 'Probe', 'rank' => 3 ] ) ), 'review: an agent placing a level on a kept rank is told it is the app\'s' );
check_same( [ 'rank' ], app_only_fields( $labels->create( contacts_policy( PG, ADMIN, 'agent' ), [ 'label' => 'Probe', 'rank' => 4 ] ) ), 'review: and so on a free rank, which reveals nothing' );
check_error( $labels->create( contacts_policy( PG, ADMIN ), [ 'label' => 'Probe', 'rank' => 3 ] ), 'contacts_rank_taken', 'review: the app is told the rank is taken' );
$note = $labels->create( contacts_policy( PG, ADMIN, 'agent' ), [ 'label' => 'Agent note' ] );
check( ! is_wp_error( $note ), 'review: an agent still adds an ordinary label' );
$note_id = is_array( $note ) ? (int) $note['id'] : 0;
// Since the second review no agent changes label rules in a protected group:
// the refusal keeps its code and says why.
$protected_refusals = [
    'create one with an audience'           => static fn() => $labels->create( contacts_policy( PG, ADMIN, 'agent' ), [ 'label' => 'Agent circle', 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] ),
    'make an ordinary label a level'        => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $note_id, 1, [ 'rank' => 4 ] ),
    'give an ordinary label an audience'    => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $note_id, 1, [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] ),
    'rename a level or set a default flag'  => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $low, label_revision( PG, $low ), [ 'label' => 'Restricted (case X)', 'default_person' => true ] ),
    'widen a level below a kept one'        => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $low, label_revision( PG, $low ), [ 'view' => [ 'roles' => [], 'users' => [ MEMBER, MOD ] ] ] ),
    'clear a level\'s audience or move it'  => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $middle, label_revision( PG, $middle ), [ 'view' => null, 'rank' => 4 ] ),
    'change who edits a level'              => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $low, label_revision( PG, $low ), [ 'edit' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] ),
    'send a level\'s audience back as it is' => static fn() => $labels->update( contacts_policy( PG, ADMIN, 'agent' ), $low, label_revision( PG, $low ), [ 'view' => [ 'users' => [ MEMBER ], 'roles' => [] ] ] ),
    'delete a level'                        => static fn() => $labels->delete( contacts_policy( PG, ADMIN, 'agent' ), $middle, label_revision( PG, $middle ) ),
    'delete an ordinary label'              => static fn() => $labels->delete( contacts_policy( PG, ADMIN, 'agent' ), $note_id, label_revision( PG, $note_id ) ),
];
foreach ( $protected_refusals as $what => $attempt ) {
    $refused = $attempt();
    check_error( $refused, 'contacts_forbidden', "review: an agent with everything may not {$what} in a protected group" );
    check_same( 'protected_group', $refused instanceof WP_Error ? ( $refused->get_error_data()['reason'] ?? null ) : null, "review: and is told the protection is why ({$what})" );
}
IARF_Group_Contacts_Settings::forget();
check_same( false, contacts_policy( PG, MOD )->can_view_contact( $witness ), 'review: MOD, outside the lowest level, still cannot see the witness' );
check( ! is_wp_error( $labels->update( contacts_policy( PG, ADMIN ), $low, label_revision( PG, $low ), [ 'view' => [ 'roles' => [], 'users' => [ MEMBER, MOD ] ] ] ) ), 'review: the app may widen it' );

// Where nothing is kept, there is nothing to reveal: agents with everything keep their rights.
contacts_group( OG );
contacts_member( OG, ADMIN, 'admin' );
contacts_member( OG, MEMBER );
contacts_configure( OG, [ 'api_access' => 'full', 'api_full_until' => null ] );
$open_level = contacts_label( OG, 'Restricted', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
check( ! is_wp_error( $labels->update( contacts_policy( OG, ADMIN, 'agent' ), $open_level, 1, [ 'view' => null ] ) ), 'review: an agent with everything widens a level where nothing is kept' );
check_error( $labels->create( contacts_policy( OG, ADMIN, 'agent' ), [ 'label' => 'Another', 'rank' => 1 ] ), 'contacts_rank_taken', 'review: and is told when a rank is taken' );

// Who reads and edits the directory is the app's in a protected group (poc2, part 4).
contacts_world();
const SG = 52;
contacts_group( SG );
contacts_member( SG, ADMIN, 'admin' );
contacts_member( SG, MOD, 'mod' );
contacts_member( SG, MEMBER );
contacts_configure( SG, [ 'api_access' => 'full', 'api_full_until' => null ], [
    'view'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'moderators' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [] ],
] );
$sg_kept = contacts_label( SG, 'Confidential', [ 'rank' => 1, 'kept_from_external' => true ] );
$sg_record = contacts_record( SG, 'Kept person', [ 'labels' => [ $sg_kept ] ] );
$sg_revision = (int) IARF_Group_Contacts_Settings::get( SG )['revision'];
check_same( [ 'audiences.view' ], app_only_fields( $settings->update( contacts_policy( SG, ADMIN, 'agent' ), $sg_revision, [ 'audiences' => [ 'view' => [ 'roles' => [ 'members' ], 'users' => [] ] ] ] ) ), 'review: an agent may not widen who reads a protected directory' );
check_same( [ 'audiences.edit' ], app_only_fields( $settings->update( contacts_policy( SG, ADMIN, 'agent' ), $sg_revision, [ 'audiences' => [ 'edit' => [ 'roles' => [ 'members' ], 'users' => [] ] ] ] ) ), 'review: nor who edits it' );
IARF_Group_Contacts_Settings::forget();
check_same( false, contacts_policy( SG, MEMBER )->can_view_contact( $sg_record ), 'review: so a member still cannot see the kept record' );
$sg_same = $settings->update( contacts_policy( SG, ADMIN, 'agent' ), $sg_revision, [ 'calendar' => 'off', 'audiences' => [ 'view' => [ 'roles' => [ 'moderators' ], 'users' => [] ], 'edit' => [ 'roles' => [ 'moderators' ], 'users' => [] ] ] ] );
check( ! is_wp_error( $sg_same ), 'review: audiences sent back as they are pass with another change' );

// A lead check names only records the caller can see (poc2, part 5).
contacts_world();
const LG = 53;
contacts_group( LG );
contacts_member( LG, ADMIN, 'admin' );
contacts_member( LG, MEMBER );
contacts_member( LG, NAMED );
contacts_configure( LG, [ 'api_access' => 'full', 'api_full_until' => null ], [ 'view' => [ 'roles' => [ 'members' ], 'users' => [] ], 'edit' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );
$lg_level = contacts_label( LG, 'Restricted', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ] ] );
$lg_kept = contacts_label( LG, 'Confidential', [ 'rank' => 2, 'kept_from_external' => true, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED ] ] ] );
contacts_record( LG, 'Kept, led by NAMED', [ 'labels' => [ $lg_kept ], 'lead_user_id' => NAMED ] );
$narrow = $labels->update( contacts_policy( LG, ADMIN, 'agent' ), $lg_level, 1, [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
check_error( $narrow, 'contacts_forbidden', 'review: the reviewer\'s narrowing is refused to agents' );
check( $narrow instanceof WP_Error && ! isset( $narrow->get_error_data()['contact_ids'] ), 'review: and names no record' );
$partners = contacts_label( LG, 'Partners', [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
$offline = contacts_label( LG, 'Offline', [ 'kept_from_external' => true ] );
$shown = contacts_record( LG, 'Shown partner', [ 'labels' => [ $partners ], 'lead_user_id' => NAMED ] );
$hidden = contacts_record( LG, 'Hidden partner', [ 'labels' => [ $partners, $offline ], 'lead_user_id' => NAMED ] );
// No agent reaches the lead check in a protected group any more, so it is asked directly.
$lead_check = new ReflectionMethod( IARF_Group_Contacts_Labels_Service::class, 'lead_failure' );
$agent_lead = $lead_check->invoke( null, contacts_policy( LG, ADMIN, 'agent' ), LG, [ $partners ] );
check_error( $agent_lead, 'contacts_lead_cannot_see', 'review: the lead check finds both records whose lead lost sight of them' );
check_same( [ $shown ], $agent_lead instanceof WP_Error ? ( $agent_lead->get_error_data()['contact_ids'] ?? null ) : null, 'review: and names to an agent only the one it can see' );
$wpdb->query( 'DELETE FROM ' . IARF_Group_Contacts_Schema::table( 'audiences' ) . " WHERE object_type = 'label' AND object_id = " . $partners );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'view_restricted' => 0 ], [ 'id' => $partners ] );
$app_lead = $labels->update( contacts_policy( LG, ADMIN ), $partners, 1, [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
check_same( [ $shown, $hidden ], $app_lead instanceof WP_Error ? ( $app_lead->get_error_data()['contact_ids'] ?? null ) : null, 'review: the app is told of both' );

// Making a kept level an ordinary label releases its entries: a group admin's call (poc3).
contacts_world();
const KG = 54;
contacts_group( KG );
contacts_member( KG, ADMIN, 'admin' );
contacts_member( KG, MANAGER );
contacts_member( KG, MEMBER );
contacts_configure( KG, [ 'api_access' => 'read' ], [
    'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );
$kg_kept = contacts_label( KG, 'Confidential', [ 'rank' => 1, 'kept_from_external' => true ] );
$kg_record = contacts_record( KG, 'Ordinary contact' );
$kg_entry = contacts_entry( KG, $kg_record, 'Gave evidence on case X', [ 'label_id' => $kg_kept ] );
check_same( false, contacts_policy( KG, MEMBER, 'agent' )->can_view_entry( $kg_entry ), 'review: an agent cannot see an entry at a kept level' );
check_error( $labels->update( contacts_policy( KG, MANAGER ), $kg_kept, 1, [ 'rank' => 0 ] ), 'contacts_forbidden', 'review: a manager who is not a group admin may not make a kept level an ordinary label' );
check_same( false, contacts_policy( KG, MEMBER, 'agent' )->can_view_entry( $kg_entry ), 'review: and the entry stays kept' );
check( ! is_wp_error( $labels->update( contacts_policy( KG, ADMIN ), $kg_kept, 1, [ 'rank' => 0 ] ) ), 'review: a group admin may, in the app' );
check_same( null, $wpdb->get_var( 'SELECT label_id FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = ' . $kg_entry ), 'review: and the entry then follows its record' );

// A required statement must say something.
contacts_world();
const TG = 55;
base_group( TG );
$tg_revision = static fn(): int => (int) IARF_Group_Contacts_Settings::get( TG )['revision'];
$empty = $settings->update( contacts_policy( TG, ADMIN ), $tg_revision(), [ 'statement_required' => true ] );
check_error( $empty, 'contacts_statement_empty', 'review: requiring a statement that is empty is refused' );
check_same( 400, $empty instanceof WP_Error ? ( $empty->get_error_data()['status'] ?? null ) : null, 'review: with 400' );
check_error( $settings->update( contacts_policy( TG, ADMIN ), $tg_revision(), [ 'statement' => "  \n ", 'statement_required' => true ] ), 'contacts_statement_empty', 'review: and so is one of blanks' );
check( ! is_wp_error( $settings->update( contacts_policy( TG, ADMIN ), $tg_revision(), [ 'statement' => 'We keep this list to ourselves.', 'statement_required' => true ] ) ), 'review: a statement with words may be required' );
check_error( $settings->update( contacts_policy( TG, ADMIN ), $tg_revision(), [ 'statement' => '' ] ), 'contacts_statement_empty', 'review: and may not be emptied while required' );
check( ! is_wp_error( $settings->update( contacts_policy( TG, ADMIN ), $tg_revision(), [ 'statement' => '', 'statement_required' => false ] ) ), 'review: but may once it is no longer required' );

// Agent activity counts what the change log would show the caller; entries are named only when visible.
contacts_world();
const AG = 56;
base_group( AG );
$ag_kept = contacts_label( AG, 'Kept offline', [ 'kept_from_external' => true ] );
$ag_kept_record = contacts_record( AG, 'Kept record', [ 'labels' => [ $ag_kept ] ] );
$ag_open_record = contacts_record( AG, 'Open record' );
IARF_Group_Contacts_Store::log_change( AG, 'contact', $ag_kept_record, 'update', [ 'notes' ], ADMIN, 'agent' );
IARF_Group_Contacts_Store::log_change( AG, 'contact', $ag_open_record, 'update', [ 'notes' ], ADMIN, 'api' );
check_same( 2, $changes->agent_changes_7d( contacts_policy( AG, MANAGER ) ), 'review: in the app agent activity counts every agent change' );
check_same( 1, $changes->agent_changes_7d( contacts_policy( AG, MANAGER, 'agent' ) ), 'review: an agent is not told of changes to records kept from it' );
$ag_live = contacts_entry( AG, $ag_open_record, 'Still here' );
$ag_gone = contacts_entry( AG, $ag_open_record, 'Deleted since' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'entries' ), [ 'deleted_at' => IARF_Group_Contacts_Store::now() ], [ 'id' => $ag_gone ] );
IARF_Group_Contacts_Store::log_change( AG, 'entry', $ag_live, 'update', [ 'summary' ], ADMIN, 'app' );
IARF_Group_Contacts_Store::log_change( AG, 'entry', $ag_gone, 'delete', [ 'deleted_at' ], ADMIN, 'app' );
$ag_log = $changes->list( contacts_policy( AG, MANAGER ), [ 'object_type' => 'entry' ] );
check_same( 'Open record', row( $ag_log['items'], 'entry', $ag_live )['object_name'] ?? null, 'review: a visible entry is named after its record' );
check_same( null, ( row( $ag_log['items'], 'entry', $ag_gone, 'delete' ) ?? [ 'object_name' => 'no row' ] )['object_name'], 'review: a deleted entry has no current name, like a deleted label' );

// Levels in one group are placed one save at a time.
contacts_world();
const RG = 57;
contacts_group( RG );
contacts_member( RG, ADMIN, 'admin' );
$settings_table = IARF_Group_Contacts_Schema::table( 'settings' );
$from = count( $wpdb->statements );
$plain_label = $labels->create( contacts_policy( RG, ADMIN ), [ 'label' => 'Plain' ] );
check( ! is_wp_error( $plain_label ), 'review: an ordinary label is created' );
check_same( [], array_values( array_filter( array_slice( $wpdb->statements, $from ), static fn( $sql ) => str_contains( $sql, 'FOR UPDATE' ) ) ), 'review: without locking anything' );
$from = count( $wpdb->statements );
$first_level = $labels->create( contacts_policy( RG, ADMIN ), [ 'label' => 'Restricted', 'rank' => 1 ] );
check( ! is_wp_error( $first_level ), 'review: a level is created in a group that never saved its settings' );
$run = array_values( array_slice( $wpdb->statements, $from ) );
$start = array_search( 'START TRANSACTION', $run, true );
$lock = null;
$reread = null;
foreach ( $run as $i => $sql ) {
    if ( null === $lock && str_contains( $sql, $settings_table ) && str_contains( $sql, 'FOR UPDATE' ) ) $lock = $i;
    if ( null === $reread && false !== $start && $i > $start && str_contains( $sql, 'ORDER BY label ASC, id ASC' ) ) $reread = $i;
}
check( false !== $start && null !== $lock && null !== $reread && $start < $lock && $lock < $reread, 'review: the group\'s settings row is locked inside the transaction before the ranks are read again' );
IARF_Group_Contacts_Settings::forget();
$placeholder = IARF_Group_Contacts_Settings::get( RG );
check_same( [ false, 0 ], [ $placeholder['configured'], $placeholder['revision'] ], 'review: the row made to lock reads as settings never saved' );
check_error( $labels->create( contacts_policy( RG, ADMIN ), [ 'label' => 'Also first', 'rank' => 1 ] ), 'contacts_rank_taken', 'review: the next level on that rank is refused' );
$first_save = $settings->update( contacts_policy( RG, ADMIN ), 0, [ 'calendar' => 'off' ] );
check( ! is_wp_error( $first_save ) && 1 === ( $first_save['revision'] ?? null ), 'review: and the first save of the settings still starts at revision 1' );
check_same( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $settings_table . ' WHERE group_id = ' . RG ), 'review: in the same row' );

// The access table reads every member's name at once.
contacts_world();
const NG = 58;
base_group( NG );
$ng_admin = contacts_policy( NG, ADMIN );
$GLOBALS['fixture_user_cache'] = [];
$GLOBALS['fixture_user_reads'] = 0;
$ng_access = $settings->access( $ng_admin );
check( ! is_wp_error( $ng_access ) && count( $ng_access['members'] ) >= 5, 'review: the access table lists the members' );
check_same( 1, $GLOBALS['fixture_user_reads'], 'review: from one read of their accounts' );

// A lead who has not accepted the statement keeps seeing the records they lead.
contacts_world();
const SL = 59;
base_group( SL );
contacts_configure( SL, [ 'statement' => 'Record only what helps the work.', 'statement_required' => true, 'statement_version' => 1 ] );
IARF_Group_Contacts_Store::accept_statement( SL, IARF_Group_Contacts_Settings::STATEMENT_FEATURE, ADMIN, 1 );
$board = contacts_label( SL, 'Board notes' );
contacts_record( SL, 'Led while the lead has not accepted', [ 'labels' => [ $board ], 'lead_user_id' => MEMBER ] );
check_same( [ true, false ], [ contacts_policy( SL, MEMBER )->needs_statement(), contacts_policy( SL, MEMBER )->can_view() ], 'the lead has not accepted the statement, so may read nothing' );
check( ! is_wp_error( $labels->update( contacts_policy( SL, ADMIN ), $board, 1, [ 'view' => [ 'roles' => [ 'members' ] ] ] ) ), 'a view rule that still admits the record\'s lead is saved' );
$board_revision = (int) $wpdb->get_var( 'SELECT revision FROM ' . IARF_Group_Contacts_Schema::table( 'labels' ) . " WHERE id = {$board}" );
check_error( $labels->update( contacts_policy( SL, ADMIN ), $board, $board_revision, [ 'view' => [ 'users' => [ NAMED ] ] ] ), 'contacts_lead_cannot_see', 'a view rule that really hides the record from its lead is refused' );

// The settings log names the fields a save changed. The app sends the whole form every time.
contacts_world();
const SC = 60;
base_group( SC );
$settings = new IARF_Group_Contacts_Settings_Service();
$changes = new IARF_Group_Contacts_Changes_Service();
$sc_admin = contacts_policy( SC, ADMIN );
$form = static function ( array $current, array $switch = [] ): array {
    return $switch + [
        'restrict_by'   => $current['restrict_by'],
        'entry_editing' => $current['entry_editing'],
        'api_access'    => $current['api_access'],
        'calendar'      => $current['calendar'],
        'audiences'     => $current['audiences'],
    ];
};
$settings_log = static fn() => $changes->list( contacts_policy( SC, ADMIN ), [ 'object_type' => 'settings' ] );

$current = $settings->get( $sc_admin );
$calendar = $settings->update( $sc_admin, (int) $current['revision'], $form( $current, [ 'calendar' => 'off' ] ) );
check( ! is_wp_error( $calendar ), 'a save that changes the calendar is kept' );
check_same( [ 'calendar' ], $settings_log()['items'][0]['changed_fields'] ?? null, 'the log names only the field that changed' );

$logged_before = $settings_log()['total'];
$unchanged = $settings->update( $sc_admin, (int) $calendar['revision'], $form( $calendar ) );
check_same( (int) $calendar['revision'], (int) ( $unchanged['revision'] ?? -1 ), 'a save that changes nothing keeps the revision' );
check_same( $logged_before, $settings_log()['total'], 'and writes no log row' );

$view = $settings->update( $sc_admin, (int) $unchanged['revision'], $form( $unchanged, [ 'audiences' => array_replace( $unchanged['audiences'], [ 'view' => [ 'roles' => [ 'moderators' ], 'users' => [] ] ] ) ] ) );
check( ! is_wp_error( $view ), 'a save that changes the view audience is kept' );
check_same( [ 'view_audience' ], $settings_log()['items'][0]['changed_fields'] ?? null, 'an audience is named as its log field' );

finish( 'group_contacts_labels_settings_test' );
