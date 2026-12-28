<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The group contacts permission model, person by person and rule by rule,
 * against the real tables and the real SQL filter.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';

const G = 5;
const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const NAMED = 4;
const INHERITED = 5;
const BANNED = 6;
const INVITED = 7;
const STRANGER = 8;
const SITE_ADMIN = 9;
const OVERSEER = 10;
const MANAGER = 11;
const REMOVED = 12;

function people(): void {
    contacts_group( G );
    contacts_member( G, ADMIN, 'admin' );
    contacts_member( G, MOD, 'mod' );
    contacts_member( G, MEMBER );
    contacts_member( G, NAMED );
    contacts_member( G, INHERITED );
    contacts_grant( G, INHERITED, 'parent' );
    contacts_grant( G, MEMBER, 'direct' );
    contacts_grant( G, MEMBER, 'parent' );
    // A parent-group sync left a confirmed row beside the ban.
    contacts_member( G, BANNED, 'banned' );
    contacts_member( G, BANNED );
    contacts_member( G, INVITED, 'invited' );
    contacts_member( G, MANAGER );
    contacts_user( STRANGER );
    contacts_user( REMOVED );
    contacts_user( SITE_ADMIN, 'Site admin', [ 'manage_options' ] );
    contacts_user( OVERSEER, 'Overseer', [ 'manage_options', IARF_Group_Contacts_Policy::OVERSIGHT_CAPABILITY ] );
}

/** @return int[] Ids of the records a person sees, through the SQL filter. */
function seen( IARF_Group_Contacts_Policy $policy, bool $trashed = false ): array {
    global $wpdb;
    $table = IARF_Group_Contacts_Schema::table( 'contacts' );
    return array_map( 'intval', $wpdb->get_col( "SELECT c.id FROM {$table} c WHERE " . $policy->visible_where( 'c', $trashed ) . ' ORDER BY c.id' ) );
}

/** @return int[] */
function editable( IARF_Group_Contacts_Policy $policy ): array {
    global $wpdb;
    $table = IARF_Group_Contacts_Schema::table( 'contacts' );
    return array_map( 'intval', $wpdb->get_col( "SELECT c.id FROM {$table} c WHERE " . $policy->editable_where( 'c' ) . ' ORDER BY c.id' ) );
}

/** @return int[] */
function entries_seen( IARF_Group_Contacts_Policy $policy ): array {
    global $wpdb;
    $entries = IARF_Group_Contacts_Schema::table( 'entries' );
    $contacts = IARF_Group_Contacts_Schema::table( 'contacts' );
    return array_map( 'intval', $wpdb->get_col( "SELECT e.id FROM {$entries} e INNER JOIN {$contacts} c ON c.id = e.contact_id WHERE " . $policy->entries_where( 'e', 'c' ) . ' ORDER BY e.id' ) );
}

// --- Who counts, with the defaults of a group that never saved its settings ---

contacts_world();
people();
$open = contacts_record( G, 'Open record' );

$expected = [
    //            view   edit   manage settings
    ADMIN      => [ true,  true,  true,  true ],
    MOD        => [ true,  true,  false, false ],
    MEMBER     => [ true,  false, false, false ],
    NAMED      => [ true,  false, false, false ],
    INHERITED  => [ false, false, false, false ],
    BANNED     => [ false, false, false, false ],
    INVITED    => [ false, false, false, false ],
    STRANGER   => [ false, false, false, false ],
    SITE_ADMIN => [ false, false, false, false ],
    OVERSEER   => [ true,  true,  true,  false ],
    REMOVED    => [ false, false, false, false ],
    0          => [ false, false, false, false ],
];
foreach ( $expected as $user_id => [ $view, $edit, $manage, $settings ] ) {
    $policy = contacts_policy( G, $user_id );
    check_same( $view, $policy->can_view(), "defaults: view for user {$user_id}" );
    check_same( $edit, $policy->can_edit(), "defaults: edit for user {$user_id}" );
    check_same( $manage, $policy->can_manage(), "defaults: manage for user {$user_id}" );
    check_same( $settings, $policy->can_change_settings(), "defaults: settings for user {$user_id}" );
    check_same( $view ? [ $open ] : [], seen( $policy ), "defaults: the SQL filter agrees for user {$user_id}" );
    check_same( $view, $policy->can_view_contact( $open ), "defaults: the single-record test agrees for user {$user_id}" );
    check_same( $edit, $policy->can_edit_contact( $open ), "defaults: the single-record edit test agrees for user {$user_id}" );
}
check_same( false, contacts_policy( G, OVERSEER )->can_read_settings(), 'the contacts settings stay with group admins, even for an overseer' );
check_same( true, contacts_policy( G, ADMIN )->can_loosen(), 'a group admin may loosen' );
check_same( true, contacts_policy( G, OVERSEER )->can_loosen(), 'an overseer is a manager' );
check_same( [ 'members', 'moderators' ], contacts_policy( G, ADMIN )->roles(), 'an admin fills both roles' );
check_same( [ 'members' ], contacts_policy( G, MEMBER )->roles(), 'a member fills one role' );
check_same( [], contacts_policy( G, BANNED )->roles(), 'a banned person fills no role' );

// A capability on someone who is not a site administrator grants nothing.
contacts_user( 40, 'Capability only', [ IARF_Group_Contacts_Policy::OVERSIGHT_CAPABILITY ] );
check_same( false, contacts_policy( G, 40 )->can_view(), 'the oversight capability alone is not enough' );
// A banned overseer is refused like anyone banned.
contacts_member( G, OVERSEER, 'banned' );
check_same( false, contacts_policy( G, OVERSEER )->can_view(), 'a ban refuses an overseer too' );
contacts_unmember( G, OVERSEER );

// --- The two switches ---

update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '0' );
check_same( false, contacts_policy( G, ADMIN )->can_view(), 'site switch off: nothing for an admin' );
check_same( [], seen( contacts_policy( G, ADMIN ) ), 'site switch off: the filter selects nothing' );
check_same( false, contacts_policy( G, OVERSEER )->can_view(), 'site switch off: nothing for an overseer' );
update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '1' );
groups_update_groupmeta( G, IARF_Group_Contacts_Settings::FEATURE_META, '0' );
check_same( false, contacts_policy( G, ADMIN )->can_view(), 'group switch off: nothing for an admin' );
check_same( false, contacts_policy( G, ADMIN )->can_read_settings(), 'group switch off: no contacts settings' );
check_same( '1 = 0', contacts_policy( G, ADMIN )->visible_where( 'c' ), 'group switch off: the filter is closed' );
groups_update_groupmeta( G, IARF_Group_Contacts_Settings::FEATURE_META, '1' );
check_same( true, contacts_policy( G, ADMIN )->can_view(), 'both switches on again' );

// --- Inherited members, the manage audience and named people ---

contacts_configure( G, [ 'include_inherited' => true ] );
check_same( true, contacts_policy( G, INHERITED )->can_view(), 'inherited members count once the group includes them' );
check_same( false, contacts_policy( G, BANNED )->can_view(), 'a ban still wins' );
contacts_configure( G, [ 'include_inherited' => false ], [ 'manage' => [ 'users' => [ MANAGER, INHERITED, REMOVED ] ] ] );
check_same( false, contacts_policy( G, INHERITED )->can_view(), 'inherited members excluded again' );
check_same( false, contacts_policy( G, INHERITED )->is_manager(), 'a named manager who does not count as a member manages nothing' );
check_same( false, contacts_policy( G, REMOVED )->is_manager(), 'a named manager who left manages nothing' );
$manager = contacts_policy( G, MANAGER );
check_same( true, $manager->is_manager(), 'a member in the manage audience is a manager' );
check_same( true, $manager->can_edit(), 'a manager edits' );
check_same( true, $manager->can_loosen(), 'a manager loosens' );
check_same( false, $manager->can_change_settings(), 'a manager who is not an admin cannot change settings' );
check_same( false, contacts_policy( G, MEMBER )->is_manager(), 'other members are not managers' );

// A closed directory: admins and named people only.
contacts_configure( G, [], [ 'view' => [ 'users' => [ NAMED ] ], 'edit' => [ 'users' => [ NAMED ] ] ] );
check_same( true, contacts_policy( G, NAMED )->can_edit(), 'closed directory: the named person edits' );
check_same( false, contacts_policy( G, MEMBER )->can_view(), 'closed directory: other members see nothing' );
check_same( false, contacts_policy( G, MOD )->can_view(), 'closed directory: moderators see nothing' );
check_same( true, contacts_policy( G, ADMIN )->can_view(), 'closed directory: admins always see' );
// Narrowing only: a record audience cannot admit someone the group's audience excludes.
$for_member = contacts_record( G, 'Names a member the group excludes', [ 'view' => [ 'users' => [ MEMBER ] ] ] );
check_same( false, contacts_policy( G, MEMBER )->can_view_contact( $for_member ), 'a record audience never widens the group audience' );
check_same( [], seen( contacts_policy( G, MEMBER ) ), 'and the filter agrees' );
// Editors outside the view audience cannot edit: edit needs view.
contacts_configure( G, [], [ 'view' => [ 'users' => [ NAMED ] ], 'edit' => [ 'roles' => [ 'moderators' ] ] ] );
check_same( false, contacts_policy( G, MOD )->can_edit(), 'an editor outside the view audience cannot edit' );

// --- Restricting labels, record restrictions, narrowing ---

contacts_world();
people();
contacts_configure( G, [], [ 'view' => [ 'roles' => [ 'members' ] ], 'edit' => [ 'roles' => [ 'members' ] ], 'manage' => [ 'users' => [ MANAGER ] ] ] );
$plain = contacts_label( G, 'Press' );
$sensitive = contacts_label( G, 'Sensitive', [ 'view' => [ 'users' => [ NAMED ] ], 'edit' => [ 'users' => [ NAMED ] ], 'kept_from_external' => true ] );
$mods_edit = contacts_label( G, 'Moderated', [ 'edit' => [ 'roles' => [ 'moderators' ] ] ] );
$unreviewed = contacts_label( G, 'Unreviewed', [ 'view' => [], 'default_person' => true ] );
$offline = contacts_label( G, 'Offline only', [ 'kept_from_external' => true ] );

$r_open = contacts_record( G, 'Open', [ 'labels' => [ $plain ] ] );
$r_sensitive = contacts_record( G, 'Sensitive person', [ 'labels' => [ $sensitive, $plain ] ] );
$r_moderated = contacts_record( G, 'Moderated person', [ 'labels' => [ $mods_edit ] ] );
$r_unreviewed = contacts_record( G, 'Unreviewed person', [ 'labels' => [ $unreviewed ] ] );
$r_named = contacts_record( G, 'For the named person', [ 'view' => [ 'users' => [ NAMED ] ] ] );
$r_mods = contacts_record( G, 'For moderators', [ 'view' => [ 'roles' => [ 'moderators' ] ] ] );
$r_nobody = contacts_record( G, 'Restricted to nobody', [ 'view' => [] ] );
$r_edit_named = contacts_record( G, 'Edited by the named person', [ 'edit' => [ 'users' => [ NAMED ] ] ] );
$r_both = contacts_record( G, 'Sensitive and for moderators', [ 'labels' => [ $sensitive ], 'view' => [ 'roles' => [ 'moderators' ] ] ] );
$r_offline = contacts_record( G, 'Kept offline', [ 'labels' => [ $offline ] ] );
$r_trashed = contacts_record( G, 'In the trash', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ] );
$r_other_group = contacts_record( 6, 'Another group' );

$all = [ $r_open, $r_sensitive, $r_moderated, $r_unreviewed, $r_named, $r_mods, $r_nobody, $r_edit_named, $r_both, $r_offline ];
check_same( $all, seen( contacts_policy( G, ADMIN ) ), 'an admin sees every live record of the group and nothing else' );
check_same( $all, seen( contacts_policy( G, MANAGER ) ), 'a manager sees every live record' );
check_same( $all, seen( contacts_policy( G, OVERSEER ) ), 'an overseer sees every live record' );
check_same( [ $r_open, $r_moderated, $r_edit_named, $r_offline ], seen( contacts_policy( G, MEMBER ) ), 'a member sees unrestricted records only' );
check_same( [ $r_open, $r_moderated, $r_mods, $r_edit_named, $r_offline ], seen( contacts_policy( G, MOD ) ), 'a moderator also sees the record for moderators' );
check_same( [ $r_open, $r_sensitive, $r_moderated, $r_named, $r_edit_named, $r_offline ], seen( contacts_policy( G, NAMED ) ), 'the named person passes the label and their own record, not the moderators one' );
check_same( false, contacts_policy( G, NAMED )->can_view_contact( $r_both ), 'two restrictions combine: passing the label is not enough' );
check_same( false, contacts_policy( G, MOD )->can_view_contact( $r_both ), 'two restrictions combine: passing the record audience is not enough' );
check_same( false, contacts_policy( G, MEMBER )->can_view_contact( $r_nobody ), 'a restriction with nobody in it means managers only' );
check_same( true, contacts_policy( G, MANAGER )->can_view_contact( $r_nobody ), 'and managers do see it' );
check_same( false, contacts_policy( G, ADMIN )->can_view_contact( $r_other_group ), "another group's record is never visible" );
check_same( false, contacts_policy( G, ADMIN )->can_view_contact( $r_trashed ), 'a trashed record is not among the live ones' );
check_same( [ $r_trashed ], seen( contacts_policy( G, ADMIN ), true ), 'managers see the trash' );
check_same( [], seen( contacts_policy( G, MOD ), true ), 'editors do not see the trash' );
check_same( [ $r_open, $r_named ], contacts_policy( G, NAMED )->visible_contact_ids( [ $r_open, $r_mods, $r_other_group, $r_named, $r_trashed ] ), 'a list of ids is cut down to the visible ones' );

check_same( [ $r_open, $r_offline ], editable( contacts_policy( G, MEMBER ) ), 'a member edits what no label or record keeps from them' );
check_same( [ $r_open, $r_moderated, $r_mods, $r_offline ], editable( contacts_policy( G, MOD ) ), 'a moderator passes the moderated label' );
check_same( [ $r_open, $r_sensitive, $r_named, $r_edit_named, $r_offline ], editable( contacts_policy( G, NAMED ) ), 'the named person edits their records but not the moderated one' );
check_same( $all, editable( contacts_policy( G, MANAGER ) ), 'a manager edits everything' );
check_same( false, contacts_policy( G, MEMBER )->can_edit_contact( $r_edit_named ), 'seeing a record is not editing it' );

// --- Labels a person may be shown ---

// Labels come back in name order.
check_same( [ $mods_edit, $offline, $plain, $sensitive, $unreviewed ], contacts_policy( G, ADMIN )->visible_label_ids(), 'an admin sees every label' );
check_same( [ $mods_edit, $offline, $plain ], contacts_policy( G, MEMBER )->visible_label_ids(), 'a member is not shown labels they do not pass' );
$hidden_use = contacts_label( G, 'Used only out of sight' );
$unused = contacts_label( G, 'Not used yet' );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'label_map' ), [ 'contact_id' => $r_nobody, 'label_id' => $hidden_use ] );
$member = contacts_policy( G, MEMBER );
check( ! in_array( $hidden_use, $member->visible_label_ids(), true ), 'a plain label used only on hidden records is not shown' );
check( in_array( $unused, $member->visible_label_ids(), true ), 'an unused plain label is shown, so it can be applied' );
check( in_array( $hidden_use, contacts_policy( G, MANAGER )->visible_label_ids(), true ), 'a manager sees it' );
check_same( [ $unreviewed ], $member->default_label_ids( 'person' ), 'default labels apply whoever creates the record' );
check_same( [], $member->default_label_ids( 'organisation' ), 'and only to the kind they name' );

// --- History entries ---

$e_open = contacts_entry( G, $r_open, 'Met at the conference', [ 'created_by' => MEMBER ] );
$e_named = contacts_entry( G, $r_open, 'For the named person', [ 'view' => [ 'users' => [ NAMED ] ], 'created_by' => NAMED ] );
$e_nobody = contacts_entry( G, $r_open, 'Managers only', [ 'view' => [] ] );
$e_hidden_record = contacts_entry( G, $r_nobody, 'On a record members cannot see' );
$e_deleted = contacts_entry( G, $r_open, 'Deleted', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
$e_moderated = contacts_entry( G, $r_moderated, 'On a record a member cannot edit', [ 'created_by' => MEMBER ] );
check_same( [ $e_open, $e_moderated ], entries_seen( contacts_policy( G, MEMBER ) ), 'a member sees unrestricted entries of visible records' );
check_same( [ $e_open, $e_named, $e_moderated ], entries_seen( contacts_policy( G, NAMED ) ), 'the named person also sees their entry' );
check_same( [ $e_open, $e_named, $e_nobody, $e_hidden_record, $e_moderated ], entries_seen( contacts_policy( G, MANAGER ) ), 'a manager sees every live entry' );
check_same( false, contacts_policy( G, MEMBER )->can_view_entry( $e_hidden_record ), 'an entry is never visible without its record' );
check_same( false, contacts_policy( G, ADMIN )->can_view_entry( $e_deleted ), 'a deleted entry is gone' );
check_same( true, contacts_policy( G, MEMBER )->can_edit_entry( $e_open, $r_open, MEMBER ), 'an author edits their own entry' );
check_same( false, contacts_policy( G, NAMED )->can_edit_entry( $e_open, $r_open, MEMBER ), "entry editing by authors: not someone else's entry" );
check_same( true, contacts_policy( G, MANAGER )->can_edit_entry( $e_open, $r_open, MEMBER ), 'a manager edits any entry' );
check_same( false, contacts_policy( G, MEMBER )->can_edit_entry( $e_moderated, $r_moderated, MEMBER ), 'an author who may not edit the record may not edit the entry' );
check_same( false, contacts_policy( G, MEMBER )->can_edit_entry( $e_named, $r_open, MEMBER ), 'an entry the person cannot see cannot be edited' );
contacts_configure( G, [ 'entry_editing' => 'editors' ] );
check_same( true, contacts_policy( G, NAMED )->can_edit_entry( $e_open, $r_open, MEMBER ), 'entry editing by editors: anyone who may edit the record' );

// --- The rule for changes: restrictions tighten without a manager, loosen only with one ---

$member = contacts_policy( G, MEMBER );
$named = contacts_policy( G, NAMED );
$manager = contacts_policy( G, MANAGER );
check_same( [ 'add' => [ $unused ], 'remove' => [ $plain ] ], $member->check_label_change( [ $plain ], [ $unused ] ), 'plain labels come and go with any editor' );
check_error( $member->check_label_change( [], [ $sensitive ] ), 'contacts_label_unknown', 'a label the person cannot see behaves like an unknown one' );
check_error( $member->check_label_change( [], [ 99999 ] ), 'contacts_label_unknown', 'and so does one that does not exist' );
check_same( [ 'add' => [ $sensitive ], 'remove' => [] ], $named->check_label_change( [ $plain ], [ $plain, $sensitive ] ), 'an editor may apply a restricting label they pass' );
check_error( $named->check_label_change( [ $sensitive, $plain ], [ $plain ] ), 'contacts_restriction_forbidden', 'leaving out a restricting label is refused, not ignored' );
check_same( [ 'add' => [], 'remove' => [ $sensitive ] ], $manager->check_label_change( [ $sensitive, $plain ], [ $plain ] ), 'a manager removes a restricting label' );
check_error( $member->check_label_change( [], [ $mods_edit ] ), 'contacts_restriction_excludes_you', 'an editor may not apply a label that would stop them editing' );
check_same( [ 'add' => [ $offline ], 'remove' => [] ], $member->check_label_change( [], [ $offline ] ), 'keeping a record from external services is tightening' );
check_error( $member->check_label_change( [ $offline ], [] ), 'contacts_restriction_forbidden', 'and undoing it is loosening' );
// A label out of the caller's sight stays on the record whatever they send.
check_same( [ 'add' => [], 'remove' => [ $plain ] ], $member->check_label_change( [ $plain, $hidden_use ], [] ), 'a hidden label is neither named nor dropped' );

$open_state = [ 'restricted' => false ];
$named_state = [ 'restricted' => true, 'users' => [ NAMED ] ];
check_same( 'none', $member->check_restriction_change( $open_state, $open_state ), 'no restriction before or after is no change' );
check_same( 'restrict', $member->check_restriction_change( $open_state, [ 'restricted' => true, 'users' => [ MEMBER ] ] ), 'an editor may add a restriction that includes them' );
check_same( 'restrict', $member->check_restriction_change( $open_state, [ 'restricted' => true, 'roles' => [ 'members' ] ] ), 'through a role as well' );
check_error( $member->check_restriction_change( $open_state, $named_state ), 'contacts_restriction_excludes_you', 'but not one that leaves them out' );
check_error( $member->check_restriction_change( $open_state, [ 'restricted' => true ] ), 'contacts_restriction_excludes_you', 'nor one with nobody in it' );
check_same( 'restrict', $manager->check_restriction_change( $open_state, [ 'restricted' => true ] ), 'a manager may restrict to managers only' );
check_same( 'none', $named->check_restriction_change( $named_state, [ 'restricted' => true, 'users' => [ NAMED ], 'roles' => [] ] ), 'sending the same audience back changes nothing' );
check_error( $named->check_restriction_change( $named_state, $open_state ), 'contacts_restriction_forbidden', 'lifting a restriction takes a manager' );
check_error( $named->check_restriction_change( $named_state, [ 'restricted' => true, 'users' => [ NAMED, MEMBER ] ] ), 'contacts_restriction_forbidden', 'so does widening it' );
check_error( $named->check_restriction_change( $named_state, [ 'restricted' => true, 'users' => [] ] ), 'contacts_restriction_forbidden', 'and any other change to it' );
check_same( 'loosen', $manager->check_restriction_change( $named_state, $open_state ), 'a manager lifts it' );

contacts_configure( G, [ 'restrict_by' => 'managers' ] );
$member = contacts_policy( G, MEMBER );
check_same( false, $member->can_add_restrictions(), 'restrictions by managers only: an editor may not add one' );
check_error( $member->check_restriction_change( $open_state, [ 'restricted' => true, 'users' => [ MEMBER ] ] ), 'contacts_restriction_forbidden', 'so a record restriction is refused' );
check_error( $member->check_label_change( [], [ $offline ] ), 'contacts_restriction_forbidden', 'and a restricting label too' );
check_same( [ 'add' => [ $unused ], 'remove' => [] ], $member->check_label_change( [], [ $unused ] ), 'plain labels stay open to editors' );
check_same( true, contacts_policy( G, MANAGER )->can_add_restrictions(), 'managers still may' );
contacts_configure( G, [ 'restrict_by' => 'editors' ] );

check_same( [ 'roles' => [ 'moderators' ], 'users' => [ NAMED ] ], $manager->validate_audience( [ 'roles' => [ 'moderators' ], 'users' => [ NAMED, NAMED ] ] ), 'an audience of a role and a current member is accepted' );
check_error( $manager->validate_audience( [ 'users' => [ STRANGER ] ] ), 'contacts_audience_invalid', 'an audience cannot name a non-member' );
check_error( $manager->validate_audience( [ 'users' => [ BANNED ] ] ), 'contacts_audience_invalid', 'nor a banned person' );
check_error( $manager->validate_audience( [ 'users' => [ INHERITED ] ] ), 'contacts_audience_invalid', 'nor an inherited member the group does not include' );
check_error( $manager->validate_audience( [ 'roles' => [ 'everyone' ] ] ), 'contacts_audience_invalid', 'nor an unknown role' );
check_error( $manager->validate_audience( [ 'users' => [ 0 ] ] ), 'contacts_audience_invalid', 'nor nobody in particular' );

// --- Agents and API clients ---

foreach ( [ 'agent', 'api' ] as $via ) {
    contacts_configure( G, [ 'api_access' => 'read_write' ] );
    $external_admin = contacts_policy( G, ADMIN, $via );
    $external_member = contacts_policy( G, MEMBER, $via );
    $external_named = contacts_policy( G, NAMED, $via );
    check_same( true, $external_member->can_view(), "{$via}: reads follow the member's rights" );
    check_same( true, $external_member->can_edit(), "{$via}: writes follow the member's rights" );
    check_same( [ $r_open, $r_moderated, $r_edit_named ], seen( $external_member ), "{$via}: records kept from external services are out" );
    check( ! in_array( $r_sensitive, seen( $external_named ), true ), "{$via}: even for someone who passes the label in the app" );
    check( ! in_array( $r_sensitive, seen( $external_admin ), true ) && ! in_array( $r_offline, seen( $external_admin ), true ), "{$via}: even for an admin" );
    check( ! in_array( $sensitive, $external_admin->visible_label_ids(), true ) && ! in_array( $offline, $external_admin->visible_label_ids(), true ), "{$via}: labels kept from external services are not listed" );
    check_same( false, $external_admin->can_loosen(), "{$via}: never loosens, even for an admin" );
    check_same( false, $external_admin->can_change_settings(), "{$via}: never changes settings" );
    check_same( true, $external_admin->can_read_settings(), "{$via}: an admin may read the settings" );
    check_error( $external_admin->check_restriction_change( $named_state, $open_state ), 'contacts_restriction_forbidden', "{$via}: lifting a restriction is refused" );
    check_error( $external_admin->check_label_change( [ $unreviewed ], [] ), 'contacts_restriction_forbidden', "{$via}: removing a restricting label is refused" );
    check_error( $external_admin->check_label_change( [], [ $offline ] ), 'contacts_label_unknown', "{$via}: a label kept from external services cannot be named" );
    check_same( 'restrict', $external_member->check_restriction_change( $open_state, [ 'restricted' => true, 'users' => [ MEMBER ] ] ), "{$via}: tightening is allowed" );
    check_same( [ $r_trashed ], seen( $external_admin, true ), "{$via}: a manager may read the trash" );

    contacts_configure( G, [ 'api_access' => 'read' ] );
    check_same( true, contacts_policy( G, ADMIN, $via )->can_view(), "{$via}, read only: reads" );
    check_same( false, contacts_policy( G, ADMIN, $via )->can_edit(), "{$via}, read only: no writes" );
    check_same( false, contacts_policy( G, ADMIN, $via )->can_add_restrictions(), "{$via}, read only: no restrictions either" );
    check_same( [], editable( contacts_policy( G, ADMIN, $via ) ), "{$via}, read only: the edit filter is closed" );
    check_same( false, contacts_policy( G, MEMBER, $via )->can_edit_entry( $e_open, $r_open, MEMBER ), "{$via}, read only: not even an author's own entry" );
    check_same( true, contacts_policy( G, ADMIN, 'app' )->can_edit(), "{$via}, read only: the app is unaffected" );

    contacts_configure( G, [ 'api_access' => 'off' ] );
    check_same( false, contacts_policy( G, ADMIN, $via )->can_view(), "{$via}, off: nothing" );
    check_same( false, contacts_policy( G, ADMIN, $via )->can_manage(), "{$via}, off: no trash or change log" );
    check_same( false, contacts_policy( G, ADMIN, $via )->can_read_settings(), "{$via}, off: no settings" );
    check_same( [], seen( contacts_policy( G, ADMIN, $via ) ), "{$via}, off: the filter is closed" );
    check_same( true, contacts_policy( G, ADMIN, 'app' )->can_view(), "{$via}, off: the app is unaffected" );
}
contacts_configure( G, [ 'api_access' => 'read_write' ] );

// The origin is detected when it is not given.
IARF_Group_Contacts_Request_Origin::override( null );
check_same( 'app', contacts_policy( G, ADMIN )->via(), 'a signed-in browser is the app' ) ;
check_same( 'app', IARF_Group_Contacts_Policy::for_user( G, ADMIN )->via(), 'detected, not assumed' );
$GLOBALS['fixture_app_password'] = 'a1b2c3';
check_same( 'api', IARF_Group_Contacts_Policy::for_user( G, ADMIN )->via(), 'an application password is an API client' );
check_same( false, IARF_Group_Contacts_Policy::for_user( G, ADMIN )->can_loosen(), 'which cannot loosen' );
$GLOBALS['fixture_app_password'] = null;
$unknown = new IARF_Group_Contacts_Policy( G, ADMIN, 'carrier-pigeon', true, IARF_Group_Contacts_Settings::get( G ), IARF_Group_Contacts_Settings::group_audiences( G ), IARF_Group_Contacts_Store::membership_facts( G, ADMIN ) );
check_same( true, $unknown->is_external(), 'an unrecognised origin gets the narrower rights' );

// --- Who can see this ---

$summary = contacts_policy( G, NAMED )->who_can_see( $r_sensitive );
check_same( [ 'members' ], $summary['group']['roles'], 'the summary names the group audience' );
check_same( [ [ 'id' => $sensitive, 'label' => 'Sensitive', 'roles' => [], 'users' => [ NAMED ] ] ], $summary['labels'], 'and each restricting label with its audience' );
check_same( null, $summary['record'], 'and no record audience when there is none' );
check_same( true, $summary['kept_from_external'], 'and that the record is kept from external services' );
check_same( [ MANAGER ], $summary['managers']['users'], 'and the managers' );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], contacts_policy( G, NAMED )->who_can_see( $r_named )['record'], 'and the record audience when there is one' );

// --- Membership facts and the audience store ---

check_same( [ ADMIN, MOD, MEMBER, NAMED, MANAGER ], IARF_Group_Contacts_Store::current_member_ids( G, false ), 'current members: confirmed, never banned, direct' );
check_same( [ ADMIN, MOD, MEMBER, NAMED, INHERITED, MANAGER ], IARF_Group_Contacts_Store::current_member_ids( G, true ), 'with inherited members when the group includes them' );
check_same( [ INHERITED ], IARF_Group_Contacts_Store::inherited_only_ids( G, [ MEMBER, INHERITED, NAMED ] ), 'a parent grant beside a direct one is not inherited-only' );
IARF_Group_Contacts_Store::replace_audience( G, 'contact', $r_open, 'view', [ 'roles' => [ 'moderators', 'bogus' ], 'users' => [ NAMED, NAMED, -3 ] ] );
check_same( [ 'roles' => [ 'moderators' ], 'users' => [ NAMED ] ], IARF_Group_Contacts_Store::audience( 'contact', $r_open, 'view' ), 'an audience is stored once per principal, known roles only' );
IARF_Group_Contacts_Store::delete_audiences( 'contact', [ $r_open ] );
check_same( IARF_Group_Contacts_Store::empty_audience(), IARF_Group_Contacts_Store::audience( 'contact', $r_open, 'view' ), 'and removed with its object' );

$result = IARF_Group_Contacts_Store::transaction( static function () use ( $r_open ) {
    global $wpdb;
    $wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'display_name' => 'Changed' ], [ 'id' => $r_open ] );
    return new WP_Error( 'contacts_test', 'Refused.' );
} );
check_error( $result, 'contacts_test', 'a refused operation returns its error' );
check_same( 'Open', $wpdb->get_var( 'SELECT display_name FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $r_open ), 'and leaves nothing behind' );
IARF_Group_Contacts_Store::log_change( G, 'contact', $r_open, 'update', [ 'display_name', 'Notes!', 'display_name' ], MEMBER, 'agent' );
check_same( 'display_name,notes', $wpdb->get_var( 'SELECT changed_fields FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) ), 'the change log keeps field names only' );

// --- Suppression, purge and small helpers ---

check_same( true, IARF_Group_Contacts_Suppression::available(), 'suppression is on with a key' );
check_same( false, IARF_Group_Contacts_Suppression::is_suppressed( G, 'gone@example.org' ), 'an address is not suppressed until someone asks' );
check_same( true, IARF_Group_Contacts_Suppression::suppress( G, ' Gone@Example.org ', IARF_Group_Contacts_Suppression::OBJECTED ), 'a group suppresses an address' );
check_same( true, IARF_Group_Contacts_Suppression::suppress( G, 'gone@example.org', IARF_Group_Contacts_Suppression::OBJECTED ), 'twice is not an error' );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( G, 'GONE@example.org' ), 'whatever its case' );
check_same( false, IARF_Group_Contacts_Suppression::is_suppressed( 6, 'gone@example.org' ), 'in that group only' );
IARF_Group_Contacts_Suppression::suppress( IARF_Group_Contacts_Suppression::SITE_WIDE, 'erased@example.org', IARF_Group_Contacts_Suppression::ERASED );
check_same( true, IARF_Group_Contacts_Suppression::is_suppressed( 6, 'erased@example.org' ), 'a site-wide suppression covers every group' );
$stored = $wpdb->get_col( 'SELECT email_hmac FROM ' . IARF_Group_Contacts_Schema::table( 'suppressions' ) );
check( 2 === count( $stored ) && ! array_filter( $stored, static fn( $hash ) => 64 !== strlen( $hash ) || str_contains( $hash, '@' ) ), 'only keyed hashes are stored' );
check( ! in_array( hash( 'sha256', 'gone@example.org' ), $stored, true ), 'and not plain hashes, which guessing would reverse' );
update_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION, '0' );
check_same( false, IARF_Group_Contacts_Suppression::is_suppressed( G, 'gone@example.org' ), 'switched off, nothing is refused' );
update_option( IARF_Group_Contacts_Settings::SUPPRESSION_OPTION, '1' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'emails' ), [ 'contact_id' => $r_open, 'group_id' => G, 'email' => 'open@example.org' ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'affiliations' ), [ 'group_id' => G, 'person_id' => $r_named, 'organisation_id' => $r_open, 'created_at' => IARF_Group_Contacts_Store::now(), 'updated_at' => IARF_Group_Contacts_Store::now() ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [ 'group_id' => G, 'owner_type' => 'entry', 'owner_id' => $e_named, 'target_type' => 'url', 'target_ref' => 'https://example.org', 'created_at' => IARF_Group_Contacts_Store::now() ] );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'parent_id' => $r_open ], [ 'id' => $r_mods ] );
check_same( true, IARF_Group_Contacts_Store::purge_contacts( [ $r_open ] ), 'a record is purged' );
foreach ( [ 'contacts' => "id = {$r_open}", 'emails' => "contact_id = {$r_open}", 'entries' => "contact_id = {$r_open}", 'label_map' => "contact_id = {$r_open}", 'affiliations' => "organisation_id = {$r_open}", 'links' => "owner_type = 'entry' AND owner_id = {$e_named}", 'audiences' => "object_type = 'entry' AND object_id = {$e_named}" ] as $table => $where ) {
    check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( $table ), $where ), "the purge leaves nothing in {$table}" );
}
check_same( null, $wpdb->get_var( 'SELECT parent_id FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . " WHERE id = {$r_mods}" ), 'a child organisation loses its purged parent' );
check( $wpdb->count( IARF_Group_Contacts_Schema::table( 'contacts' ), 'group_id = ' . G ) > 0, 'other records stay' );
check_same( true, IARF_Group_Contacts_Store::purge_group( G ), 'a group is purged' );
foreach ( [ 'contacts', 'labels', 'audiences', 'changes', 'suppressions', 'settings', 'entries', 'label_map' ] as $table ) {
    $where = in_array( $table, [ 'label_map' ], true ) ? '1 = 1' : 'group_id = ' . G;
    check_same( 0, $wpdb->count( IARF_Group_Contacts_Schema::table( $table ), $where ), "purging the group empties {$table}" );
}
check_same( 1, $wpdb->count( IARF_Group_Contacts_Schema::table( 'contacts' ), 'group_id = 6' ), "another group's records stay" );
check_same( 1, $wpdb->count( IARF_Group_Contacts_Schema::table( 'suppressions' ), 'group_id = 0' ), 'and so does the site-wide suppression list' );
check_same( false, IARF_Group_Contacts_Settings::get( G )['configured'], 'the purged group is back to defaults' );

check_same( '%50!% o!_o !!%', IARF_Group_Contacts_Store::like( '50% o_o !' ), 'search terms are escaped for LIKE' );
check_same( '2026-12-02T10:00:00Z', IARF_Group_Contacts_Store::iso( '2026-12-02 10:00:00' ), 'stored times leave as ISO 8601' );
check_same( null, IARF_Group_Contacts_Store::iso( null ), 'and nothing stays nothing' );
$people = IARF_Group_Contacts_Store::people( G, [ MEMBER, STRANGER, 999 ] );
check_same( [ MEMBER, STRANGER ], array_keys( $people ), 'names are resolved for accounts that exist' );
check( true === $people[ MEMBER ]['member'] && false === $people[ STRANGER ]['member'], 'with whether each is a current member' );

// A stale save of the settings changes nothing.
contacts_group( 7 );
check_same( 1, IARF_Group_Contacts_Settings::store( 7, [ 'api_access' => 'off' ] + IARF_Group_Contacts_Settings::defaults(), 0, ADMIN ), 'the first save creates revision 1' );
check_same( 0, IARF_Group_Contacts_Settings::store( 7, [ 'api_access' => 'read_write' ] + IARF_Group_Contacts_Settings::defaults(), 0, ADMIN ), 'a second first save is refused' );
check_same( 2, IARF_Group_Contacts_Settings::store( 7, [ 'api_access' => 'read' ] + IARF_Group_Contacts_Settings::defaults(), 1, ADMIN ), 'a save with the current revision succeeds' );
check_same( 0, IARF_Group_Contacts_Settings::store( 7, [ 'api_access' => 'read_write' ] + IARF_Group_Contacts_Settings::defaults(), 1, ADMIN ), 'a save with a stale revision is refused' );
check_same( 'read', IARF_Group_Contacts_Settings::get( 7 )['api_access'], 'and the stored value is the last accepted one' );
check_same( '', (string) groups_get_groupmeta( 7, 'iarf_group_contacts_settings' ), 'the settings are not group meta' );

// --- Levels: the cumulative rule ---

const L = 20;
const CLEARED = 13;
contacts_group( L );
contacts_member( L, ADMIN, 'admin' );
contacts_member( L, MOD, 'mod' );
contacts_member( L, MEMBER );
contacts_member( L, NAMED );
contacts_member( L, MANAGER );
contacts_user( CLEARED, 'Cleared' );
contacts_member( L, CLEARED );
contacts_configure( L, [], [
    'view' => [ 'roles' => [ 'members' ], 'users' => [] ],
    'edit' => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );
// Level 1 is seen by three people and edited by one; level 2 names a
// moderator who fails level 1; level 3 has no audience of its own.
$l1 = contacts_label( L, 'Confidential', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER, NAMED, CLEARED ] ], 'edit' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
$l2 = contacts_label( L, 'Secret', [ 'rank' => 2, 'view' => [ 'roles' => [], 'users' => [ NAMED, MOD, CLEARED ] ] ] );
$l3 = contacts_label( L, 'Top', [ 'rank' => 3 ] );
$plain_kept = contacts_label( L, 'Offline', [ 'kept_from_external' => true ] );
$lr0 = contacts_record( L, 'General person' );
$lr1 = contacts_record( L, 'Level one person', [ 'labels' => [ $l1 ] ] );
$lr2 = contacts_record( L, 'Level two person', [ 'labels' => [ $l2 ] ] );
$lr3 = contacts_record( L, 'Level three person', [ 'labels' => [ $l3 ] ] );

check_same( [ $l1 => 1, $l2 => 2, $l3 => 3 ], contacts_policy( L, MEMBER )->ranked_labels(), 'the levels come lowest first' );
$member_l = contacts_policy( L, MEMBER );
check_same( [ $l2, $l3 ], $member_l->hidden_label_ids(), 'failing level 2 hides level 3, which has no audience of its own' );
check_same( [ $lr0, $lr1 ], seen( $member_l ), 'so the member sees General and level 1 only' );
check_same( [ $l1 ], $member_l->edit_blocked_label_ids(), 'and edits no level' );
check_same( [ 1, 0 ], [ $member_l->level_reach( 'view' ), $member_l->level_reach( 'edit' ) ], 'reaching level 1 to view and none to edit' );
check_same( false, $member_l->passes_label_id( $l3 ), 'a single-label test never stands in for the cumulative one' );
check_same( true, $member_l->passes_label( [ 'id' => 999, 'view_restricted' => false ] ), 'a label outside the group is judged on its own rules' );

$mod_l = contacts_policy( L, MOD );
check_same( [ $l1, $l2, $l3 ], $mod_l->hidden_label_ids(), 'a moderator named for level 2 who fails level 1 sees no level' );
check_same( [ $lr0 ], seen( $mod_l ), 'only General records' );
check_same( 0, $mod_l->level_reach( 'view' ), 'reach 0 is General only' );

$cleared = contacts_policy( L, CLEARED );
check_same( [], $cleared->hidden_label_ids(), 'someone named for levels 1 and 2 sees all three' );
check_same( [ $l1, $l2, $l3 ], $cleared->edit_blocked_label_ids(), 'failing level 1 for editing blocks editing every level above it' );
check_same( [ 3, 0 ], [ $cleared->level_reach( 'view' ), $cleared->level_reach( 'edit' ) ], 'reaching level 3 to view and none to edit' );
check_same( [ $lr0 ], editable( $cleared ), 'the edit filter follows' );

$named_l = contacts_policy( L, NAMED );
check_same( [ [], [] ], [ $named_l->hidden_label_ids(), $named_l->edit_blocked_label_ids() ], 'someone who passes both audiences passes every level' );
check_same( [ 3, 3 ], [ $named_l->level_reach( 'view' ), $named_l->level_reach( 'edit' ) ], 'to view and to edit' );
foreach ( [ ADMIN, MANAGER ] as $manager_id ) {
    check_same( 3, contacts_policy( L, $manager_id )->level_reach( 'edit' ), "manager {$manager_id} passes every level" );
}

// One level per record, labels the caller cannot see included.
check_error( $named_l->check_label_change( [ $l1 ], [ $l1, $l2 ] ), 'contacts_one_level', 'a record carries one level at most' );
check_error( $member_l->check_label_change( [ $l2 ], [ $l1 ] ), 'contacts_one_level', 'a level the caller cannot see counts too' );
check_same( [ 'add' => [ $l2 ], 'remove' => [ $l1 ] ], $named_l->check_label_change( [ $l1 ], [ $l2 ] ), 'moving up a level is tightening' );
check_error( $named_l->check_label_change( [ $l2 ], [ $l1 ] ), 'contacts_restriction_forbidden', 'moving down a level is loosening' );
check_error( $named_l->check_label_change( [ $l1 ], [] ), 'contacts_restriction_forbidden', 'and so is removing a level' );
check_same( [ 'add' => [], 'remove' => [ $l1 ] ], contacts_policy( L, MANAGER )->check_label_change( [ $l1 ], [] ), 'which a manager may do in the app' );
check_error( $cleared->check_label_change( [], [ $l2 ] ), 'contacts_restriction_excludes_you', 'nobody applies a level they cannot edit' );

// Kept from external services: the flag on a level keeps every level above it.
check_same( [ $plain_kept ], IARF_Group_Contacts_Policy::kept_label_ids( IARF_Group_Contacts_Store::labels( L ) ), 'a plain kept label keeps only itself' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 1 ], [ 'id' => $l3 ] );
$labels_l = IARF_Group_Contacts_Store::labels( L );
$kept_l = IARF_Group_Contacts_Policy::kept_label_ids( $labels_l );
sort( $kept_l );
check_same( [ $l3, $plain_kept ], $kept_l, 'with only the highest level kept, only it is kept' );
$agent_named = contacts_policy( L, NAMED, 'agent' );
check_same( [ $l3, $plain_kept ], $agent_named->hidden_label_ids(), 'an agent loses the kept level' );
check_same( [ $lr0, $lr1, $lr2 ], seen( $agent_named ), 'and keeps the lower ones' );
check_same( 2, $agent_named->level_reach( 'view' ), 'reaching level 2' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 1 ], [ 'id' => $l1 ] );
$labels_l = IARF_Group_Contacts_Store::labels( L );
$kept_l = IARF_Group_Contacts_Policy::kept_label_ids( $labels_l );
sort( $kept_l );
check_same( [ $l1, $l2, $l3, $plain_kept ], $kept_l, 'with level 1 kept, every level above it is kept too' );
$agent_named = contacts_policy( L, NAMED, 'agent' );
check_same( [ $lr0 ], seen( $agent_named ), 'so an agent sees General records only' );
check_same( 0, $agent_named->level_reach( 'view' ), 'and reaches no level' );
check_same( [ $lr0, $lr1, $lr2, $lr3 ], seen( contacts_policy( L, NAMED ) ), 'while the app is unaffected' );
check_same( true, contacts_policy( L, NAMED )->who_can_see( $lr2 )['kept_from_external'], 'who can see names a record kept through a lower level' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 0 ], [ 'id' => $l1 ] );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 0 ], [ 'id' => $l3 ] );

// A level is seen only by someone who also passes every level below it, so the
// summary names those too: a record at the top level with no rule of its own is
// still limited by the two levels under it.
$confidential = [ 'id' => $l1, 'label' => 'Confidential', 'roles' => [], 'users' => [ MEMBER, NAMED, CLEARED ] ];
$secret = [ 'id' => $l2, 'label' => 'Secret', 'roles' => [], 'users' => [ MOD, NAMED, CLEARED ] ];
check_same( [ $confidential, $secret ], contacts_policy( L, NAMED )->who_can_see( $lr3 )['labels'], 'who can see names both levels under a level with no rule of its own' );
check_same( [ $confidential, $secret ], contacts_policy( L, NAMED )->who_can_see( $lr2 )['labels'], 'a level names itself and the level under it' );
check_same( [ $confidential ], contacts_policy( L, NAMED )->who_can_see( $lr1 )['labels'], 'the lowest level names only itself' );
check_same( [], contacts_policy( L, NAMED )->who_can_see( $lr0 )['labels'], 'and a record with no level names none' );

// --- Everything a member may do, for an hour, a day or until changed ---

// Where nothing is kept from agents; a protected group follows below.
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 0 ], [ 'id' => $plain_kept ] );
foreach ( [ [ null, 'full', 'until changed' ], [ gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'full', 'before its end' ], [ gmdate( 'Y-m-d H:i:s', time() - 60 ), 'read_write', 'after its end' ] ] as [ $until, $effective, $when ] ) {
    contacts_configure( L, [ 'api_access' => 'full', 'api_full_until' => $until ] );
    $settings_l = IARF_Group_Contacts_Settings::get( L );
    check_same( $effective, IARF_Group_Contacts_Settings::effective_api_access( $settings_l ), "full reads as {$effective} {$when}" );
    $agent_admin = contacts_policy( L, ADMIN, 'agent' );
    $full = 'full' === $effective;
    check_same( $effective, $agent_admin->api_access_effective(), "the policy agrees {$when}" );
    check_same( $full, $agent_admin->has_full_agent_rights(), "full agent rights {$when}" );
    check_same( true, $agent_admin->writes_allowed(), "writes either way {$when}" );
    check_same( $full, $agent_admin->can_loosen(), "loosening only with full rights {$when}" );
    check_same( $full, $agent_admin->can_change_settings(), "settings only with full rights {$when}" );
    check_same( $full, contacts_policy( L, MANAGER, 'api' )->can_loosen(), "an API client of a manager loosens only with full rights {$when}" );
    check_same( false, contacts_policy( L, MEMBER, 'agent' )->can_loosen(), "an editor's agent never loosens {$when}" );
    check_same( false, contacts_policy( L, ADMIN )->has_full_agent_rights(), "the app never has agent rights {$when}" );
}
// In a protected group no agent or connected app loosens anything, whatever
// its setting (second review, 5 December), and a refusal says why.
contacts_configure( L, [ 'api_access' => 'full', 'api_full_until' => null ] );
check_same( [ true, false ], [ contacts_policy( L, ADMIN, 'agent' )->can_loosen(), contacts_policy( L, ADMIN, 'agent' )->is_protected() ], 'review 2: with nothing kept, an agent with everything loosens' );
check_same( [], contacts_policy( L, ADMIN, 'agent' )->loosen_refusal(), 'review 2: and has no refusal to explain' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 1 ], [ 'id' => $plain_kept ] );
foreach ( [ 'full', 'read_write', 'read' ] as $setting ) {
    contacts_configure( L, [ 'api_access' => $setting, 'api_full_until' => null ] );
    foreach ( [ 'agent', 'api' ] as $via ) {
        $protected_manager = contacts_policy( L, MANAGER, $via );
        check_same( [ true, true, false ], [ $protected_manager->is_protected(), $protected_manager->can_manage(), $protected_manager->can_loosen() ], "review 2: a manager's {$via} never loosens in a protected group ({$setting})" );
        check_same( [ 'reason' => 'protected_group' ], $protected_manager->loosen_refusal(), "review 2: and the refusal names the protection ({$setting}, {$via})" );
    }
    check_same( [], contacts_policy( L, MEMBER, 'agent' )->loosen_refusal(), "review 2: an editor's agent is refused for not managing, not for the protection ({$setting})" );
    check_same( [ true, [] ], [ contacts_policy( L, MANAGER )->can_loosen(), contacts_policy( L, MANAGER )->loosen_refusal() ], "review 2: the app loosens as before ({$setting})" );
}
check_same( true, IARF_Group_Contacts_Policy::protects( IARF_Group_Contacts_Store::labels( L ) ), 'review 2: a label set with a kept label protects its group' );
check_same( false, IARF_Group_Contacts_Policy::protects( [ [ 'kept_from_external' => false ], [ 'kept_from_external' => 0 ] ] ), 'review 2: one without does not' );
contacts_configure( L, [ 'api_access' => 'read', 'api_full_until' => null ] );
check_same( null, IARF_Group_Contacts_Settings::get( L )['api_full_until'], 'any other agent setting has no end' );
contacts_configure( L, [ 'api_access' => 'read_write' ] );

// --- The statement ---

contacts_configure( L, [ 'statement' => 'Write only what you would say to their face.', 'statement_required' => true, 'statement_version' => 1 ] );
$blocked = contacts_policy( L, MEMBER );
check_same( [ true, true, false, false ], [ $blocked->needs_statement(), $blocked->blocked_by_statement(), $blocked->can_view(), $blocked->can_edit() ], 'a member who has not accepted is blocked by the statement alone' );
check_same( true, $blocked->would_view(), 'they would view otherwise' );
check_same( true, $blocked->can_acknowledge(), 'and may accept it' );
check_same( [], seen( $blocked ), 'the filter is closed meanwhile' );
check_same( true, IARF_Group_Contacts_Policy::may_know_of_feature( L, MEMBER ), 'they may know the group uses contacts' );
$admin_blocked = contacts_policy( L, ADMIN );
check_same( [ false, true, true, false, false ], [ $admin_blocked->can_view(), $admin_blocked->can_read_settings(), $admin_blocked->can_change_settings(), $admin_blocked->can_manage(), $admin_blocked->can_loosen() ], 'a group admin who has not accepted keeps the settings, not the directory' );
check_same( [ false, false, false ], [ contacts_policy( L, STRANGER )->needs_statement(), contacts_policy( L, STRANGER )->blocked_by_statement(), contacts_policy( L, STRANGER )->can_acknowledge() ], 'a non-member is never asked' );
$overseer_l = contacts_policy( L, OVERSEER );
check_same( [ false, true, false ], [ $overseer_l->needs_statement(), $overseer_l->can_view(), $overseer_l->can_acknowledge() ], 'nor a site administrator who oversees without being a member' );
contacts_configure( L, [], [ 'view' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
check_same( [ true, false, false ], [ contacts_policy( L, MEMBER )->needs_statement(), contacts_policy( L, MEMBER )->blocked_by_statement(), contacts_policy( L, MEMBER )->can_acknowledge() ], 'a member outside the audience is not blocked by the statement, nor asked to accept it' );
contacts_configure( L, [], [ 'view' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );

check( ! is_wp_error( IARF_Group_Contacts_Store::accept_statement( L, 'contacts', MEMBER, 1 ) ), 'the member accepts version 1' );
$accepted_l = contacts_policy( L, MEMBER );
check_same( [ false, true, true ], [ $accepted_l->needs_statement(), $accepted_l->can_view(), $accepted_l->can_acknowledge() ], 'and opens contacts, and may accept again later' );
$bulk = IARF_Group_Contacts_Policy::for_members( L, [ MEMBER, NAMED, ADMIN ] );
check_same( [ false, true, true ], [ $bulk[ MEMBER ]->needs_statement(), $bulk[ NAMED ]->needs_statement(), $bulk[ ADMIN ]->needs_statement() ], 'policies built in bulk read the same acceptances' );
contacts_configure( L, [ 'statement_version' => 2 ] );
check_same( true, contacts_policy( L, MEMBER )->needs_statement(), 'a new version asks again' );
contacts_configure( L, [ 'statement_required' => false ] );
check_same( [ false, true ], [ contacts_policy( L, MEMBER )->needs_statement(), contacts_policy( L, MEMBER )->can_view() ], 'a statement no longer required asks nobody' );
check_same( 1, IARF_Group_Contacts_Store::forget_acknowledgements( L, MEMBER ), 'an acceptance can be forgotten' );
check_same( [], IARF_Group_Contacts_Store::acknowledgements( L, 'contacts', [ MEMBER ] ), 'and is gone' );

// --- Upgrading an installation from version 1 ---

$upgrade_db = contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
$v1_label = contacts_label( G, 'Press' );
$v1_record = contacts_record( G, 'Kept through the upgrade', [ 'labels' => [ $v1_label ] ] );
$v1_entry = contacts_entry( G, $v1_record, 'Met at the conference.' );
contacts_configure( G, [ 'guidance' => 'Be brief.' ] );
foreach ( [ 'labels' => [ 'rank' ], 'entries' => [ 'label_id' ], 'settings' => [ 'api_full_until', 'statement', 'statement_required', 'statement_version' ] ] as $name => $columns ) {
    foreach ( $columns as $column ) $upgrade_db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( $name ) . ' DROP COLUMN ' . $column );
}
$upgrade_db->pdo->exec( 'DROP TABLE ' . IARF_Group_Contacts_Schema::table( 'acknowledgements' ) );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
check_same( false, IARF_Group_Contacts_Schema::ready(), 'a version 1 installation lacks the acknowledgements table' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( IARF_Group_Contacts_Schema::DB_VERSION, get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'the upgrade reaches the current version' );
check_same( true, IARF_Group_Contacts_Schema::ready(), 'with every table' );
foreach ( [ 'labels' => [ 'rank' ], 'entries' => [ 'label_id' ], 'settings' => [ 'api_full_until', 'statement', 'statement_required', 'statement_version' ] ] as $name => $columns ) {
    foreach ( $columns as $column ) check( in_array( $column, $upgrade_db->columns( IARF_Group_Contacts_Schema::table( $name ) ), true ), "and {$name}.{$column}" );
}
IARF_Group_Contacts_Settings::forget();
check_same( 'Be brief.', IARF_Group_Contacts_Settings::get( G )['guidance'], 'the settings survive' );
check_same( [ 0, false, 0 ], [ (int) IARF_Group_Contacts_Settings::get( G )['statement_version'], IARF_Group_Contacts_Settings::get( G )['statement_required'], (int) IARF_Group_Contacts_Store::labels( G )[ $v1_label ]['rank'] ], 'with the new columns at their defaults' );
check_same( [ $v1_record ], seen( contacts_policy( G, ADMIN ) ), 'records survive' );
check_same( null, $upgrade_db->get_var( 'SELECT label_id FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = ' . $v1_entry ), 'and an entry follows its record' );
// An upgrade whose ALTER failed stays at version 1 and is tried again.
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
$upgrade_db->pdo->exec( 'ALTER TABLE ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' DROP COLUMN label_id' );
$upgrade_db->fail_schema = IARF_Group_Contacts_Schema::table( 'entries' );
$error_log = (string) tempnam( sys_get_temp_dir(), 'contacts-log' );
$previous_log = ini_set( 'error_log', $error_log );
IARF_Group_Contacts_Schema::maybe_install();
check_same( '1', get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'a missing column keeps the installation at version 1' );
// Contacts stay closed until the schema is complete (review, 5 December).
IARF_Group_Contacts_Settings::forget();
check_same( false, IARF_Group_Contacts_Settings::available( G ), 'review: and contacts stay closed in a group that has them on' );
check_same( [ false, false ], [ contacts_policy( G, ADMIN )->can_view(), contacts_policy( G, ADMIN )->can_read_settings() ], 'review: so not even its admin opens them' );
$closed_from = count( $upgrade_db->statements );
IARF_Group_Contacts_Settings::forget();
check_same( [ false, 0 ], [ IARF_Group_Contacts_Settings::get( G )['configured'], IARF_Group_Contacts_Settings::get( G )['revision'] ], 'review: the settings read as defaults' );
check_same( [], array_slice( $upgrade_db->statements, $closed_from ), 'review: without a query against the old tables' );
$upgrade_db->fail_schema = IARF_Group_Contacts_Schema::table( 'entries' );
IARF_Group_Contacts_Schema::maybe_install();
$logged = array_values( array_filter( explode( "\n", (string) file_get_contents( $error_log ) ), static fn( $line ) => str_contains( $line, 'group contacts' ) ) );
ini_set( 'error_log', false === $previous_log ? '' : $previous_log );
unlink( $error_log );
check_same( 1, count( $logged ), 'review: an incomplete schema is logged once in a request, however often it is tried' );
check( str_contains( $logged[0] ?? '', IARF_Group_Contacts_Schema::table( 'entries' ) . '.label_id' ), 'review: naming what is missing' );
IARF_Group_Contacts_Schema::maybe_install();
check_same( IARF_Group_Contacts_Schema::DB_VERSION, get_option( IARF_Group_Contacts_Schema::VERSION_OPTION ), 'and the next request completes the upgrade' );
check( in_array( 'label_id', $upgrade_db->columns( IARF_Group_Contacts_Schema::table( 'entries' ) ), true ), 'with the column added' );
check_same( true, IARF_Group_Contacts_Settings::available( G ), 'review: and contacts open again' );

finish( 'group_contacts_policy_test' );
