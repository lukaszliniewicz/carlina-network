<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * History entries and links of group contacts, against the real tables, the
 * real policy and the real SQL.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-entries-service.php';

const G = 5;
const H = 6;
const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const NAMED = 4;
const MANAGER = 5;
const STRANGER = 8;

// --- The Meetings side, stood in for: a meeting is a row, and its title is
// --- visible only to the people named for it. No meeting is ever stored by
// --- the contacts code, here or in production.

$GLOBALS['fixture_meetings'] = [];

function contacts_meeting( int $meeting_id, int $group_id, string $title, array $viewers ): void {
    $GLOBALS['fixture_meetings'][ $meeting_id ] = [ 'group_id' => $group_id, 'title' => $title, 'viewers' => $viewers ];
}

final class IARF_Meeting_Read_Store {
    public function find_for_group( $group_id, $meeting_id ) {
        $meeting = $GLOBALS['fixture_meetings'][ (int) $meeting_id ] ?? null;
        if ( ! is_array( $meeting ) || (int) $meeting['group_id'] !== (int) $group_id ) {
            return new WP_Error( 'meeting_not_found', 'No such meeting.', [ 'status' => 404 ] );
        }
        return (object) [ 'id' => (int) $meeting_id, 'group_id' => (int) $group_id, 'title' => $meeting['title'] ];
    }
}

final class IARF_Meetings_Service {
    public function can_view_meeting( $group_id, $meeting_id, $user_id = null ) {
        $meeting = $GLOBALS['fixture_meetings'][ (int) $meeting_id ] ?? null;
        if ( ! is_array( $meeting ) || (int) $meeting['group_id'] !== (int) $group_id ) return false;
        return in_array( (int) $user_id, array_map( 'intval', $meeting['viewers'] ), true );
    }
}

// --- Helpers -------------------------------------------------------------

function entry_row( int $entry_id ): array {
    global $wpdb;
    return (array) $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE id = ' . $entry_id, ARRAY_A );
}

function entry_revision( int $entry_id ): int {
    return (int) entry_row( $entry_id )['revision'];
}

function record_row( int $contact_id ): array {
    global $wpdb;
    return (array) $wpdb->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
}

const OLD_TIME = '2020-01-01 00:00:00';

/** Push a record's last-updated time into the past, so a change to it shows. */
function age_record( int $contact_id ): void {
    global $wpdb;
    $wpdb->update( IARF_Group_Contacts_Schema::table( 'contacts' ), [ 'updated_at' => OLD_TIME ], [ 'id' => $contact_id ] );
}

/** @return int[] */
function page_ids( array $page ): array {
    return array_map( static fn( $item ) => (int) $item['id'], $page['items'] );
}

/** @return string[] */
function page_summaries( array $page ): array {
    return array_map( static fn( $item ) => (string) $item['summary'], $page['items'] );
}

function link_by_label( array $links, string $label ): ?array {
    foreach ( $links as $link ) {
        if ( $label === $link['label'] ) return $link;
    }
    return null;
}

/** @return array<string,mixed>|null The listed entry with this id. */
function entry_from_page( array $page, int $entry_id ): ?array {
    foreach ( $page['items'] as $item ) {
        if ( $entry_id === (int) $item['id'] ) return $item;
    }
    return null;
}

// --- The world -----------------------------------------------------------

contacts_world();
contacts_group( G );
contacts_group( H );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MOD, 'mod' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_member( G, MANAGER );
contacts_user( STRANGER, 'Stranger' );
// Members edit, so an author is an ordinary member; one named manager and
// the group's admins sit above them.
contacts_configure( G, [], [
    'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );
$GLOBALS['fixture_meetings'] = [];

$service = new IARF_Group_Contacts_Entries_Service();

$record = contacts_record( G, 'Ada Lovelace' );
$hidden_record = contacts_record( G, 'Hidden person', [ 'view' => [] ] );
$read_only_record = contacts_record( G, 'Read only', [ 'edit' => [] ] );
$other_group_record = contacts_record( H, 'Elsewhere' );

$e_new = contacts_entry( G, $record, 'Newest', [ 'occurred_on' => '2026-03-10', 'kind' => 'meeting', 'participants' => wp_json_encode( [ ADMIN ] ), 'created_by' => MEMBER ] );
$e_old = contacts_entry( G, $record, 'Older', [ 'occurred_on' => '2026-01-02', 'created_by' => NAMED ] );
$e_restricted = contacts_entry( G, $record, 'Only for the named person', [ 'occurred_on' => '2026-02-01', 'created_by' => MEMBER, 'view' => [ 'users' => [ NAMED ] ] ] );
$e_deleted = contacts_entry( G, $record, 'Deleted entry', [ 'occurred_on' => '2026-03-11', 'deleted_at' => IARF_Group_Contacts_Store::now() ] );

$member = contacts_policy( G, MEMBER );
$named = contacts_policy( G, NAMED );
$manager = contacts_policy( G, MANAGER );
$admin = contacts_policy( G, ADMIN );

// --- Rule 1: a list never shows or counts an entry the caller cannot see --

$page = $service->list( $member, $record, [] );
check( ! is_wp_error( $page ), 'a member lists a visible record' );
check_same( [ $e_new, $e_old ], page_ids( $page ), 'newest first, with restricted, deleted and trashed entries left out' );
check_same( 2, $page['total'], 'the total counts only what the member sees' );
check_same( 1, $page['page'], 'the first page by default' );
check_same( 50, $page['per_page'], 'fifty per page by default' );
check_same( false, $page['has_more'], 'and no more pages' );
check_same( [ 'Newest', 'Older' ], page_summaries( $page ), 'the summaries are the visible ones' );
$json = json_encode( $page );
foreach ( [ 'Only for the named person', 'Deleted entry' ] as $secret ) {
    check( ! str_contains( $json, $secret ), "a member's list never carries \"{$secret}\"" );
}

$named_page = $service->list( $named, $record, [] );
check_same( [ $e_new, $e_restricted, $e_old ], page_ids( $named_page ), 'the named person also sees their own restricted entry' );
check_same( 3, $named_page['total'], 'and the total follows' );

$admin_page = $service->list( $admin, $record, [] );
check_same( [ $e_new, $e_restricted, $e_old ], page_ids( $admin_page ), 'an admin sees every live entry of the record' );

// Entries of a hidden record, and of another group, are absent entirely.
$hidden_entry = contacts_entry( G, $hidden_record, 'On a record members cannot see', [ 'occurred_on' => '2025-12-01' ] );
$other_entry = contacts_entry( H, $other_group_record, 'Another group entirely', [ 'occurred_on' => '2026-03-12' ] );
$e_hidden_record = $hidden_entry;
$e_other_group = $other_entry;
check( ! str_contains( json_encode( $service->list( $member, $record, [] ) ), 'On a record members cannot see' ), 'an entry of a hidden record never reaches the record it is not about' );
check( ! in_array( $e_other_group, page_ids( $service->list( $admin, $record, [ 'per_page' => 100 ] ) ), true ), "another group's entry never appears in this group's list" );
check_same( [ $e_hidden_record ], page_ids( $service->list( $admin, $hidden_record, [] ) ), 'while a manager sees it on its own record' );
check_error( $service->list( $member, $hidden_record, [] ), 'contacts_not_found', 'an entry list of a hidden record is a 404' );
check_error( $service->list( $member, $other_group_record, [] ), 'contacts_not_found', "another group's record is a 404" );

$first = $service->list( $member, $record, [ 'per_page' => 1 ] );
check_same( [ $e_new ], page_ids( $first ), 'one per page' );
check_same( true, $first['has_more'], 'with more to come' );
check_same( 2, $first['total'], 'and the whole count' );
$second = $service->list( $member, $record, [ 'page' => 2, 'per_page' => 1 ] );
check_same( [ $e_old ], page_ids( $second ), 'the second page is the next entry' );
check_same( false, $second['has_more'], 'and the last' );
check_same( 1, $service->list( $member, $record, [ 'per_page' => 0 ] )['per_page'], 'a page size under one is raised' );
check_same( 100, $service->list( $member, $record, [ 'per_page' => 500 ] )['per_page'], 'a page size over a hundred is cut' );
check_same( [], page_ids( $service->list( $member, $record, [ 'page' => 90 ] ) ), 'a page past the end is empty' );

// People: authors, participants and named audience members.
$people = $service->list( $member, $record, [] )['people'];
$people_ids = array_keys( $people );
sort( $people_ids );
check_same( [ ADMIN, MEMBER, NAMED ], $people_ids, 'the list names authors and participants' );
check( true === $people[ MEMBER ]['member'] && true === $people[ NAMED ]['member'], 'with whether each is a current member' );
// An audience member who wrote nothing: the moderator is named only by one entry's audience.
contacts_entry( G, $record, 'Shared with the moderator', [ 'occurred_on' => '2025-10-01', 'created_by' => MEMBER, 'view' => [ 'users' => [ NAMED, MOD ] ] ] );
$named_people = $service->list( $named, $record, [] )['people'];
check( isset( $named_people[ NAMED ], $named_people[ MOD ] ), 'and a named audience member of an entry the caller sees' );

// The shape of an entry.
$newest = entry_from_page( $service->list( $member, $record, [] ), $e_new );
check_same( '2026-03-10', $newest['occurred_on'], 'the date leaves as year, month, day' );
check_same( 'meeting', $newest['kind'], 'and the kind' );
check_same( [ ADMIN ], $newest['participants'], 'participants are ids' );
check_same( null, $newest['restricted'], 'an unrestricted entry says so' );
check_same( [ 'roles' => [], 'users' => [ NAMED ] ], entry_from_page( $service->list( $named, $record, [] ), $e_restricted )['restricted'], 'a restricted one carries its audience' );
check_same( true, $newest['can']['edit'], 'its author may edit it' );
check_same( false, entry_from_page( $service->list( $named, $record, [] ), $e_new )['can']['edit'], "but not someone who did not write it (authors only)" );
check_same( true, entry_from_page( $service->list( $named, $record, [] ), $e_old )['can']['edit'], 'while its own author may' );
check( is_string( $newest['created_at'] ) && str_ends_with( $newest['created_at'], 'Z' ), 'times leave as ISO 8601' );

// --- Rule 2: hidden answers 404, even with a stale revision; visible says 409

$managers_only_entry = contacts_entry( G, $record, 'Managers only', [ 'occurred_on' => '2025-11-01', 'view' => [] ] );
check_error( $service->update( $member, $managers_only_entry, 99, [ 'summary' => 'Trying' ] ), 'contacts_not_found', 'updating a hidden entry is a 404, whatever revision is sent' );
check_error( $service->delete( $member, $managers_only_entry, 99 ), 'contacts_not_found', 'so is deleting it' );
check_same( 'Managers only', entry_row( $managers_only_entry )['summary'], 'and nothing was written' );
check_same( null, entry_row( $managers_only_entry )['deleted_at'], 'nor deleted' );
check_error( $service->update( $member, $e_deleted, 1, [ 'summary' => 'Back' ] ), 'contacts_not_found', 'a deleted entry is a 404 too' );
check_error( $service->update( $member, 999999, 1, [ 'summary' => 'Nowhere' ] ), 'contacts_not_found', 'so is one that never existed' );
check_error( $service->update( $member, $managers_only_entry, 1, [ 'kind' => 'gossip' ] ), 'contacts_not_found', 'a hidden entry says 404 even when a field is wrong' );
check_error( $service->update( $member, $e_hidden_record, entry_revision( $e_hidden_record ), [ 'summary' => 'Mine' ] ), 'contacts_not_found', 'and one on a record the caller cannot see' );

$conflict = $service->update( $member, $e_new, 42, [ 'summary' => 'Stale' ] );
check_error( $conflict, 'contacts_conflict', 'a visible entry with a stale revision is a conflict' );
check_same( entry_revision( $e_new ), $conflict->get_error_data()['current_revision'], 'and the answer says which revision to use' );
check_error( $service->update( $member, $e_new, 1, [ 'kind' => 'gossip' ] ), 'contacts_invalid', 'a visible entry with a wrong field is a 400' );
check_same( 1, entry_revision( $e_new ), 'and nothing was written' );
$conflict_delete = $service->delete( $member, $e_new, 42 );
check_error( $conflict_delete, 'contacts_conflict', 'deleting with a stale revision is one as well' );
check_same( entry_revision( $e_new ), $conflict_delete->get_error_data()['current_revision'], 'with the same revision' );

// --- Rule 3: who edits an entry ------------------------------------------

$updated = $service->update( $member, $e_new, 1, [ 'summary' => 'Corrected by its author' ] );
check( ! is_wp_error( $updated ), 'an author corrects their own entry' );
check_same( 'Corrected by its author', $updated['summary'], 'and gets the changed entry back' );
check_same( 2, $updated['revision'], 'with its new revision' );

check_error( $service->update( $named, $e_new, 2, [ 'summary' => 'Not mine' ] ), 'contacts_forbidden', "entry editing by authors: not someone else's entry" );
check_same( 'Corrected by its author', entry_row( $e_new )['summary'], 'and nothing changed' );
check( ! is_wp_error( $service->update( $manager, $e_new, 2, [ 'summary' => 'Tidied by a manager' ] ) ), 'a manager edits any entry' );

contacts_configure( G, [ 'entry_editing' => 'editors' ] );
check( ! is_wp_error( $service->update( contacts_policy( G, NAMED ), $e_new, 3, [ 'summary' => 'Editable by any editor' ] ) ), 'entry editing by editors: any editor of the record may' );
contacts_configure( G, [ 'entry_editing' => 'authors' ] );
check_error( $service->update( contacts_policy( G, NAMED ), $e_new, 4, [ 'summary' => 'Back to authors' ] ), 'contacts_forbidden', 'and back to authors only' );

$read_only_entry = contacts_entry( G, $read_only_record, 'On a record this member may not edit', [ 'occurred_on' => '2026-01-03', 'created_by' => MEMBER ] );
check_error( $service->update( $member, $read_only_entry, 1, [ 'summary' => 'Mine again' ] ), 'contacts_forbidden', 'an author who may not edit the record may not edit its entry' );

// Reading is untouched by the entry setting and by read-only agent access.
contacts_configure( G, [ 'api_access' => 'off' ] );
check_error( $service->list( contacts_policy( G, MEMBER, 'agent' ), $record, [] ), 'contacts_not_found', 'an agent with contacts switched off sees nothing at all' );
contacts_configure( G, [ 'api_access' => 'read' ] );
check_error( $service->create( contacts_policy( G, MEMBER, 'agent' ), $record, [ 'summary' => 'Read-only agent' ] ), 'contacts_forbidden', 'a read-only agent may not add an entry' );
check( ! is_wp_error( $service->list( contacts_policy( G, MEMBER, 'agent' ), $record, [] ) ), 'but may still read it' );
contacts_configure( G, [ 'api_access' => 'read_write' ] );

// --- Rule 4: the record's last-updated time, never its revision ----------

$record_revision = (int) record_row( $record )['revision'];
age_record( $record );
$plain_entry = $service->create( $member, $record, [ 'summary' => 'A plain new entry' ] );
check( ! is_wp_error( $plain_entry ), 'a member adds an entry' );
check( OLD_TIME !== record_row( $record )['updated_at'], "an unrestricted new entry moves the record's last-updated time" );
check_same( MEMBER, (int) record_row( $record )['updated_by'], 'and says who touched it' );
check_same( $record_revision, (int) record_row( $record )['revision'], 'and never its revision' );
check_same( 1, $plain_entry['revision'], 'the entry starts at revision one' );
check_same( 'note', $plain_entry['kind'], 'with the default kind' );
check_same( IARF_Group_Contacts_Store::today(), $plain_entry['occurred_on'], 'and today when no date is given' );
check_same( 0, (int) entry_row( $plain_entry['id'] )['view_restricted'], 'and is stored as unrestricted' );

age_record( $record );
$restricted_entry = $service->create( $member, $record, [ 'summary' => 'A restricted new entry', 'occurred_on' => '2026-04-02', 'restricted' => [ 'roles' => [ 'members' ] ] ] );
check( ! is_wp_error( $restricted_entry ), 'and one with an audience that includes them' );
check_same( OLD_TIME, record_row( $record )['updated_at'], 'a restricted new entry leaves the record untouched' );
check_same( [ 'roles' => [ 'members' ], 'users' => [] ], $restricted_entry['restricted'], 'which carries its audience' );

age_record( $record );
check( ! is_wp_error( $service->update( $member, $plain_entry['id'], 1, [ 'summary' => 'Changed plainly' ] ) ), 'an unrestricted entry is corrected' );
check( OLD_TIME !== record_row( $record )['updated_at'], 'which moves the record' );

age_record( $record );
check( ! is_wp_error( $service->update( $member, $plain_entry['id'], 2, [ 'restricted' => [ 'roles' => [ 'members' ] ] ] ) ), 'and then restricted' );
check_same( OLD_TIME, record_row( $record )['updated_at'], 'restricting an entry does not move the record' );

age_record( $record );
$lifted = $service->update( $manager, $plain_entry['id'], 3, [ 'restricted' => null ] );
check( ! is_wp_error( $lifted ), 'a manager lifts the restriction' );
check_same( null, $lifted['restricted'], 'the entry follows its record again' );
check_same( OLD_TIME, record_row( $record )['updated_at'], 'lifting a restriction does not touch the record' );

age_record( $record );
check( ! is_wp_error( $service->delete( $member, $plain_entry['id'], 4 ) ), 'an unrestricted entry is deleted' );
check( OLD_TIME !== record_row( $record )['updated_at'], 'which moves the record' );

age_record( $record );
$deleted_restricted = $service->delete( $manager, $restricted_entry['id'], 1 );
check_same( [ 'id' => $restricted_entry['id'], 'deleted' => true, 'revision' => 2 ], $deleted_restricted, 'a manager deletes a restricted entry, and the reply gives the revision to restore it with' );
check_same( OLD_TIME, record_row( $record )['updated_at'], 'deleting a restricted entry leaves the record alone' );
check( null !== entry_row( $restricted_entry['id'] )['deleted_at'], 'the delete is a soft one' );
check_same( MANAGER, (int) entry_row( $restricted_entry['id'] )['deleted_by'], 'with who deleted it' );

// --- Restoring a deleted entry while the daily job has not purged it ------

$restore_id = $restricted_entry['id'];
$restored = $service->restore( $manager, $restore_id, 2 );
check( ! is_wp_error( $restored ) && $restore_id === $restored['id'], 'a manager restores the deleted entry' );
check_same( null, entry_row( $restore_id )['deleted_at'], 'which is kept again' );
check_same( null, entry_row( $restore_id )['deleted_by'], 'with no one recorded as having deleted it' );
check_same( 3, (int) entry_row( $restore_id )['revision'], 'one revision later' );
check_same( OLD_TIME, record_row( $record )['updated_at'], 'restoring a restricted entry leaves the record alone' );
$already_kept = $service->restore( $manager, $restore_id, 3 );
check_error( $already_kept, 'contacts_conflict', 'an entry that is kept cannot be restored' );
check_same( 3, $already_kept->get_error_data()['current_revision'], 'and the answer gives its revision' );

$deleted_again = $service->delete( $manager, $restore_id, 3 );
check_same( [ 'id' => $restore_id, 'deleted' => true, 'revision' => 4 ], $deleted_again, 'it can be deleted again' );
$stale_restore = $service->restore( $manager, $restore_id, 3 );
check_error( $stale_restore, 'contacts_conflict', 'a restore with a stale revision is a conflict' );
check_same( 4, $stale_restore->get_error_data()['current_revision'], 'which says the current revision' );
check_error( $service->restore( contacts_policy( G, STRANGER ), $restore_id, 4 ), 'contacts_not_found', 'someone who cannot see the entry gets the answer for a missing one' );
check_same( 4, (int) entry_row( $restore_id )['revision'], 'and the stranger changed nothing' );
check( ! is_wp_error( $service->restore( $manager, $restore_id, 4 ) ), 'the revision the delete gave restores it' );
check_same( 5, (int) entry_row( $restore_id )['revision'], 'at the next revision' );

// --- Rule 5: who may restrict an entry -----------------------------------

$own = $service->create( $member, $record, [ 'summary' => 'Mine to restrict', 'occurred_on' => '2026-05-01' ] );
check_error( $service->update( $member, $own['id'], 1, [ 'restricted' => [ 'users' => [ NAMED ] ] ] ), 'contacts_restriction_excludes_you', 'a non-manager cannot restrict an entry away from themselves' );
check_error( $service->update( $member, $own['id'], 1, [ 'restricted' => [] ] ), 'contacts_restriction_excludes_you', 'nor to nobody but managers' );
check_error( $service->update( $member, $own['id'], 1, [ 'restricted' => [ 'users' => [ STRANGER ] ] ] ), 'contacts_audience_invalid', 'an audience naming a non-member is refused' );

$tightened = $service->update( $member, $own['id'], 1, [ 'restricted' => [ 'roles' => [ 'members' ] ] ] );
check( ! is_wp_error( $tightened ), 'a non-manager may restrict an entry that still includes them' );
check_same( 2, $tightened['revision'], 'one revision later' );
check_error( $service->update( $member, $own['id'], 2, [ 'restricted' => null ] ), 'contacts_restriction_forbidden', 'but cannot lift it' );
check_error( $service->update( $member, $own['id'], 2, [ 'restricted' => [ 'roles' => [ 'members' ], 'users' => [ NAMED ] ] ] ), 'contacts_restriction_forbidden', 'nor widen it' );
check( ! is_wp_error( $service->update( $manager, $own['id'], 2, [ 'restricted' => null ] ) ), 'a manager can' );
$closed = $service->update( $manager, $own['id'], 3, [ 'restricted' => [] ] );
check_same( [ 'roles' => [], 'users' => [] ], $closed['restricted'], 'a manager may close an entry to managers only' );
check( ! in_array( $own['id'], page_ids( $service->list( $member, $record, [ 'per_page' => 100 ] ) ), true ), 'which takes it out of everyone else\'s sight' );
check( null !== entry_from_page( $service->list( $manager, $record, [ 'per_page' => 100 ] ), $own['id'] ), 'and leaves it to the managers' );

// Agents tighten, never loosen.
$agent_entry = $service->create( contacts_policy( G, MEMBER, 'agent' ), $record, [ 'summary' => 'Written by an agent', 'occurred_on' => '2026-05-02' ] );
check( ! is_wp_error( $agent_entry ), 'an agent may add an entry' );
check( ! is_wp_error( $service->update( contacts_policy( G, MEMBER, 'agent' ), $agent_entry['id'], 1, [ 'restricted' => [ 'roles' => [ 'members' ] ] ] ) ), 'and tighten it' );
check_error( $service->update( contacts_policy( G, MEMBER, 'agent' ), $agent_entry['id'], 2, [ 'restricted' => null ] ), 'contacts_restriction_forbidden', 'but never loosen it again' );

// --- Rule 6 and the rest of the input ------------------------------------

$required = $service->create( $member, $record, [ 'summary' => '   ' ] );
check_error( $required, 'contacts_invalid', 'a summary is required' );
check_same( 'summary', $required->get_error_data()['field'], 'and the answer names the field' );
check_error( $service->create( $member, $record, [ 'summary' => 'A note', 'kind' => 'gossip' ] ), 'contacts_invalid', 'the kind must be one of the listed ones' );
check_error( $service->create( $member, $record, [ 'summary' => 'A note', 'occurred_on' => '2026-13-01' ] ), 'contacts_invalid', 'the date must be a date' );
check_error( $service->create( $member, $record, [ 'summary' => 'A note', 'occurred_on' => gmdate( 'Y-m-d', strtotime( IARF_Group_Contacts_Store::today() . ' +5 days' ) ) ] ), 'contacts_invalid', 'and not in the future' );
check( ! is_wp_error( $service->create( $member, $record, [ 'summary' => 'A note dated tomorrow', 'occurred_on' => gmdate( 'Y-m-d', strtotime( IARF_Group_Contacts_Store::today() . ' +1 day' ) ) ] ) ), 'one day ahead is allowed for time zones' );
check_error( $service->create( $member, $record, [ 'summary' => 'A note', 'participants' => [ 999999 ] ] ), 'contacts_reference_unknown', 'a participant who does not exist is refused' );
check_error( $service->create( $member, $record, [ 'summary' => 'A note', 'participants' => range( 1, 21 ) ] ), 'contacts_invalid', 'and so is more than twenty of them' );
$with_people = $service->create( $member, $record, [ 'summary' => 'A note with people', 'participants' => [ ADMIN, NAMED ] ] );
check_same( [ ADMIN, NAMED ], $with_people['participants'], 'participants are kept once each and read as ids' );

// --- Rule 7: meeting links ----------------------------------------------

contacts_meeting( 101, G, 'Spring assembly', [ MEMBER, MANAGER ] );
contacts_meeting( 202, H, 'Elsewhere meeting', [ MEMBER ] );
contacts_meeting( 303, G, 'Secret board meeting', [ MANAGER ] );

$meeting_link = $service->create_link( $member, $record, [ 'target_type' => 'meeting', 'target_ref' => '101', 'label' => 'Where we met' ] );
check( ! is_wp_error( $meeting_link ), 'a member links a meeting of the group they may view' );
check_same( 'contact', $meeting_link['owner_type'], 'the link belongs to the record' );
check_same( 'meeting', $meeting_link['target_type'], 'and is a meeting link' );
check_same( 'Spring assembly', $meeting_link['title'], 'its title is resolved for the caller' );
check_same( true, $meeting_link['available'], 'and it is available' );
check_same( 'https://example.invalid/network/groups/group-5/meetings/101', $meeting_link['url'], 'and opens at the meeting\'s page in the app' );

check_error( $service->create_link( $member, $record, [ 'target_type' => 'meeting', 'target_ref' => '202' ] ), 'contacts_reference_unknown', "another group's meeting is refused" );
check_error( $service->create_link( $member, $record, [ 'target_type' => 'meeting', 'target_ref' => '303' ] ), 'contacts_reference_unknown', 'so is one the caller may not view' );
check_error( $service->create_link( $member, $record, [ 'target_type' => 'meeting', 'target_ref' => '999' ] ), 'contacts_reference_unknown', 'and one that does not exist' );
check_error( $service->create_link( $member, $record, [ 'target_type' => 'meeting', 'target_ref' => '0' ] ), 'contacts_reference_unknown', 'nor a meeting id of nothing' );

$manager_secret = $service->create_link( $manager, $record, [ 'target_type' => 'meeting', 'target_ref' => '303', 'label' => 'Board' ] );
check( ! is_wp_error( $manager_secret ), 'a manager links a meeting only they may view' );
$member_links = $service->links_for_contact( $member, $record );
$secret_seen = link_by_label( $member_links, 'Board' );
check( null !== $secret_seen, 'the member is shown that the link exists' );
check_same( false, $secret_seen['available'], 'but not that it is available' );
check_same( null, $secret_seen['title'], 'and not its title' );
check_same( null, $secret_seen['url'], 'and not an address' );
check( ! str_contains( json_encode( $member_links ), 'Secret board meeting' ), 'the meeting title never leaves the server for them' );
check_same( 'Secret board meeting', link_by_label( $service->links_for_contact( $manager, $record ), 'Board' )['title'], 'while a manager reads the title' );

// --- Rule 8: other link kinds and addresses -------------------------------

check_error( $service->create_link( $member, $record, [ 'target_type' => 'task', 'target_ref' => '42' ] ), 'contacts_link_type_unavailable', 'a task link is not available yet' );
check_error( $service->create_link( $member, $record, [ 'target_type' => 'javascript:alert(1)', 'target_ref' => 'x' ] ), 'contacts_link_type_unavailable', 'nor is an unknown kind' );
foreach ( [ 'javascript:alert(1)', 'ftp://example.org/file', 'not an address', 'https://example.org/' . str_repeat( 'a', 1000 ) ] as $bad_url ) {
    check_error( $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => $bad_url ] ), 'contacts_invalid', 'a web address of "' . substr( $bad_url, 0, 40 ) . '" is refused' );
}
$url_link = $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/page', 'label' => 'Their site' ] );
check( ! is_wp_error( $url_link ), 'a web address is accepted' );
check_same( 'https://example.org/page', $url_link['url'], 'and kept as given' );
check_same( null, $url_link['title'], 'a web address has no title' );
check_same( true, $url_link['available'], 'and is always available' );
check_error( $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org', 'label' => str_repeat( 'L', 200 ) ] ), 'contacts_invalid', 'a label is one line of at most 190 characters' );
check_same(
    [ 'Where we met', 'Board', 'Their site' ],
    array_map( static fn( $link ) => $link['label'], $service->links_for_contact( $member, $record ) ),
    "a record's links come oldest first"
);

// --- Entry links ---------------------------------------------------------

check_error( $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/minutes', 'entry_id' => $e_old ] ), 'contacts_forbidden', 'an entry the caller may not edit takes no link' );

$entry_link = $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/minutes', 'label' => 'Minutes', 'entry_id' => $e_new ] );
check( ! is_wp_error( $entry_link ), 'the author links their own entry' );
check_same( 'entry', $entry_link['owner_type'], 'the link belongs to the entry' );
check_same( $e_new, $entry_link['owner_id'], 'the entry named' );
$with_link = entry_from_page( $service->list( $member, $record, [ 'per_page' => 100 ] ), $e_new );
check_same( [ 'Minutes' ], array_map( static fn( $link ) => $link['label'], $with_link['links'] ), 'entry links come inside the entry' );
$record_links = $service->links_for_contact( $member, $record );
check( [] === array_values( array_filter( $record_links, static fn( $link ) => 'entry' === $link['owner_type'] ) ), 'the record link list holds record links only' );

check_error( $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org', 'entry_id' => $e_hidden_record ] ), 'contacts_not_found', "a link cannot name another record's entry" );
check_error( $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org', 'entry_id' => $managers_only_entry ] ), 'contacts_not_found', 'nor an entry the caller cannot see' );
check_error( $service->create_link( $member, $hidden_record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org' ] ), 'contacts_not_found', 'nor is a link added to a hidden record' );
check_error( $service->create_link( $member, $hidden_record, [ 'target_type' => 'task', 'target_ref' => '1' ] ), 'contacts_not_found', 'a hidden record answers 404 before it remarks on the link kind' );
check_error( $service->create_link( $member, $hidden_record, [ 'target_type' => 'url', 'target_ref' => 'javascript:1' ] ), 'contacts_not_found', 'and before it judges the address' );
check_error( $service->create_link( $member, $read_only_record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org' ] ), 'contacts_forbidden', 'a record the caller may see but not edit refuses a link' );
check_error( $service->create_link( $member, $other_group_record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org' ] ), 'contacts_not_found', "another group's record is a 404" );

// A restricted entry's links move nobody: the record's time stays put.
age_record( $record );
$on_restricted = $service->create_link( $manager, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/legal', 'entry_id' => $own['id'] ] );
check( ! is_wp_error( $on_restricted ), 'a manager links a restricted entry' );
check_same( OLD_TIME, record_row( $record )['updated_at'], "which does not move the record's time" );

// At most fifty links per owner.
$limit_record = contacts_record( G, 'Many links' );
for ( $n = 1; $n <= 50; $n++ ) {
    $wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
        'group_id'    => G,
        'owner_type'  => 'contact',
        'owner_id'    => $limit_record,
        'target_type' => 'url',
        'target_ref'  => 'https://example.org/' . $n,
        'created_at'  => IARF_Group_Contacts_Store::now(),
    ] );
}
check_error( $service->create_link( $member, $limit_record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/one-too-many' ] ), 'contacts_invalid', 'a fifty-first link is refused' );

// --- Deleting links ------------------------------------------------------

$doomed = $service->create_link( $member, $record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/old', 'label' => 'Old page' ] );
check_same( [ 'id' => $doomed['id'], 'deleted' => true ], $service->delete_link( $member, $doomed['id'] ), 'the owner removes a link' );
check( null === link_by_label( $service->links_for_contact( $member, $record ), 'Old page' ), 'and it is gone' );
check_error( $service->delete_link( $member, $doomed['id'] ), 'contacts_not_found', 'twice is a 404' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id' => G, 'owner_type' => 'contact', 'owner_id' => $read_only_record,
    'target_type' => 'url', 'target_ref' => 'https://example.org/read', 'created_at' => IARF_Group_Contacts_Store::now(),
] );
$read_only_link = (int) $wpdb->insert_id;
check_error( $service->delete_link( $member, $read_only_link ), 'contacts_forbidden', 'a link on a record the caller may not edit is refused' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id' => G, 'owner_type' => 'contact', 'owner_id' => $hidden_record,
    'target_type' => 'url', 'target_ref' => 'https://example.org/hidden', 'created_at' => IARF_Group_Contacts_Store::now(),
] );
check_error( $service->delete_link( $member, (int) $wpdb->insert_id ), 'contacts_not_found', 'a link on a hidden record is a 404' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id' => G, 'owner_type' => 'entry', 'owner_id' => $managers_only_entry,
    'target_type' => 'url', 'target_ref' => 'https://example.org/managers', 'created_at' => IARF_Group_Contacts_Store::now(),
] );
check_error( $service->delete_link( $member, (int) $wpdb->insert_id ), 'contacts_not_found', 'a link on a hidden entry is a 404' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id' => G, 'owner_type' => 'entry', 'owner_id' => $e_old,
    'target_type' => 'url', 'target_ref' => 'https://example.org/not-mine', 'created_at' => IARF_Group_Contacts_Store::now(),
] );
$not_mine_link = (int) $wpdb->insert_id;
check_error( $service->delete_link( $member, $not_mine_link ), 'contacts_forbidden', "a link on another author's entry is refused" );

check_same( [ 'id' => $entry_link['id'], 'deleted' => true ], $service->delete_link( $member, $entry_link['id'] ), 'the author removes a link from their entry' );
check_same( [], entry_from_page( $service->list( $member, $record, [ 'per_page' => 100 ] ), $e_new )['links'], 'and the entry has none left' );

$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id' => H, 'owner_type' => 'contact', 'owner_id' => $other_group_record,
    'target_type' => 'url', 'target_ref' => 'https://example.org/elsewhere', 'created_at' => IARF_Group_Contacts_Store::now(),
] );
check_error( $service->delete_link( $member, (int) $wpdb->insert_id ), 'contacts_not_found', "another group's link is a 404" );

check_same( [], $service->links_for_contact( $member, $hidden_record ), 'a hidden record has no links to show' );
check( null !== link_by_label( $service->links_for_contact( $member, $record ), 'Their site' ), 'the record shows its own links' );
check( null === link_by_label( $service->links_for_contact( $member, $record ), 'Minutes' ), 'and not the links of its entries' );

// --- Rule 9: the first entry of a quick-add record -----------------------

$created_blindly = contacts_record( G, 'New person kept from its creator', [ 'view' => [] ] );
check_same( false, contacts_policy( G, MEMBER )->can_view_contact( $created_blindly ), 'the creator cannot see the new record' );
$first_entry = $service->add_first_entry( G, $created_blindly, [
    'occurred_on' => '2026-06-01',
    'kind'        => 'event',
    'summary'     => 'Met at the Geneva forum',
], MEMBER, 'app' );
check( is_int( $first_entry ) && $first_entry > 0, 'the first entry is saved all the same' );
check_same( 1, entry_revision( $first_entry ), 'at revision one' );
check_same( MEMBER, (int) entry_row( $first_entry )['created_by'], 'with its author' );
check_same( 'Met at the Geneva forum', entry_row( $first_entry )['summary'], 'and its words' );
check_same( 0, (int) entry_row( $first_entry )['view_restricted'], 'unrestricted' );
check_same( [], IARF_Group_Contacts_Store::decode_list( entry_row( $first_entry )['participants'] ), 'and with no participants' );
check_error( $service->add_first_entry( G, $other_group_record, [ 'summary' => 'Elsewhere' ], MEMBER, 'app' ), 'contacts_not_found', 'a record of another group is refused' );
check_error( $service->add_first_entry( G, 999999, [ 'summary' => 'Nowhere' ], MEMBER, 'app' ), 'contacts_not_found', 'and so is one that does not exist' );
check_error( $service->add_first_entry( G, $created_blindly, [ 'summary' => '' ], MEMBER, 'app' ), 'contacts_invalid', 'the entry is still validated' );

$deleted_record = contacts_record( G, 'Gone', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
check_error( $service->add_first_entry( G, $deleted_record, [ 'summary' => 'Too late' ], MEMBER, 'app' ), 'contacts_not_found', 'a record in the trash takes no first entry' );

// --- Rule 10: the change log keeps field names only ----------------------

$changes = $wpdb->get_results( 'SELECT group_id, object_type, object_id, action, changed_fields, via, user_id FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' ORDER BY id ASC', ARRAY_A );
check( count( $changes ) > 0, 'the writes were logged' );
$allowed_fields = [ 'occurred_on', 'kind', 'summary', 'participants', 'view', 'links', 'deleted_at' ];
$names_only = true;
$values_leaked = false;
$actions = [];
foreach ( $changes as $change ) {
    $actions[] = (string) $change['action'];
    $fields = '' === (string) $change['changed_fields'] ? [] : explode( ',', (string) $change['changed_fields'] );
    foreach ( $fields as $field ) {
        if ( ! in_array( $field, $allowed_fields, true ) ) $names_only = false;
    }
    foreach ( [ 'Geneva', 'spring assembly', 'Secret board', 'example.org', 'Ada', 'Corrected' ] as $value ) {
        if ( str_contains( (string) $change['changed_fields'], $value ) ) $values_leaked = true;
    }
    if ( ! in_array( $change['object_type'], [ 'entry', 'contact' ], true ) ) $names_only = false;
}
check( $names_only, 'every change-log row holds a known field name or an entry/contact type' );
check( ! $values_leaked, 'and never a value, a name or an address' );

$first_log = null;
$agent_log = null;
foreach ( $changes as $change ) {
    if ( 'create' === $change['action'] && 'entry' === $change['object_type'] && (int) $change['object_id'] === $first_entry ) $first_log = $change;
    if ( 'agent' === $change['via'] ) $agent_log = $change;
}
check( null !== $first_log, "the first entry's creation is logged" );
check_same( 'occurred_on,kind,summary', $first_log['changed_fields'] ?? null, 'with field names and no participants' );
check_same( G, (int) $first_log['group_id'], 'in its group' );
check( in_array( 'restrict', $actions, true ) && in_array( 'loosen', $actions, true ), 'restricting and loosening are logged as their own actions' );
check( in_array( 'link_add', $actions, true ) && in_array( 'link_remove', $actions, true ), 'and so are links' );
check( null !== $agent_log, 'an agent write records its route' );
check_same( 'agent', $agent_log['via'] ?? null, 'as agent' );


// --- Only approved accounts can be named as participants ------------------

contacts_world();
contacts_group( G );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MEMBER );
contacts_user( 70, 'Pending applicant', [], '', 'pending' );
contacts_user( 72, 'Approved, later suspended' );
contacts_configure( G, [], [ 'view' => [ 'roles' => [ 'members' ] ], 'edit' => [ 'roles' => [ 'members' ] ] ] );
$service = new IARF_Group_Contacts_Entries_Service();
$member = contacts_policy( G, MEMBER );
$participant_record = contacts_record( G, 'Participant record' );
check_error( $service->create( $member, $participant_record, [ 'summary' => 'Met', 'participants' => [ 70 ] ] ), 'contacts_reference_unknown', 'an applicant cannot be named as a participant' );
$met = $service->create( $member, $participant_record, [ 'summary' => 'Met', 'participants' => [ MEMBER, 72 ] ] );
check( ! is_wp_error( $met ), 'approved accounts can be participants' );
$GLOBALS['fixture_users'][72]['approval'] = 'suspended';
$still = $service->update( $member, (int) $met['id'], (int) $met['revision'], [ 'participants' => [ 72 ] ] );
check( ! is_wp_error( $still ), 'a participant already named stays after their account changed' );
check_error( $service->update( $member, (int) $met['id'], (int) $still['revision'], [ 'participants' => [ 72, 70 ] ] ), 'contacts_reference_unknown', 'but nobody new who is not approved' );

// --- Entry levels ----------------------------------------------------------

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-changes-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts/class-group-contacts-labels-service.php';
const EL = 40;
contacts_group( EL );
contacts_member( EL, ADMIN, 'admin' );
contacts_member( EL, MEMBER );
contacts_member( EL, NAMED );
contacts_member( EL, MANAGER );
contacts_configure( EL, [], [
    'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );
$el1 = contacts_label( EL, 'Confidential', [ 'rank' => 1, 'view' => [ 'users' => [ MEMBER, NAMED ] ] ] );
$el2 = contacts_label( EL, 'Secret', [ 'rank' => 2, 'view' => [ 'users' => [ NAMED ] ] ] );
$el_press = contacts_label( EL, 'Press' );
$el_record = contacts_record( EL, 'General record' );
$el_record_1 = contacts_record( EL, 'Level one record', [ 'labels' => [ $el1 ] ] );
$named_el = contacts_policy( EL, NAMED );
$member_el = contacts_policy( EL, MEMBER );

$record_revision = (int) record_row( $el_record )['revision'];
age_record( $el_record );
$secret_entry = $service->create( $named_el, $el_record, [ 'summary' => 'Said in confidence', 'level' => $el2 ] );
check( ! is_wp_error( $secret_entry ), 'an editor who passes level 2 gives an entry that level' );
check_same( [ 'id' => $el2, 'name' => 'Secret', 'rank' => 2 ], $secret_entry['level'] ?? null, 'the entry carries its level' );
check_same( (string) $el2, (string) entry_row( (int) $secret_entry['id'] )['label_id'], 'stored on the entry' );
check_same( OLD_TIME, record_row( $el_record )['updated_at'], "an entry above its record's level leaves the record's time alone" );
check_same( $record_revision, (int) record_row( $el_record )['revision'], 'and its revision' );
$general_entry = $service->create( $named_el, $el_record, [ 'summary' => 'Said openly' ] );
check_same( [ true, null ], [ array_key_exists( 'level', (array) $general_entry ), $general_entry['level'] ?? null ], 'an entry without a level follows its record' );
check( OLD_TIME !== record_row( $el_record )['updated_at'], 'and moves its time' );
age_record( $el_record_1 );
$same_level = $service->create( $named_el, $el_record_1, [ 'summary' => 'At the record level', 'level' => (string) $el1 ] );
check_same( $el1, $same_level['level']['id'] ?? null, 'a level may come as a numeric string' );
check( OLD_TIME !== record_row( $el_record_1 )['updated_at'], 'an entry at its record\'s level moves the record like any other' );

// Invalid levels.
foreach ( [ 'a level the caller cannot see' => $el2, 'an ordinary label' => $el_press, 'a missing label' => 999999, 'text' => 'secret', 'zero' => 0 ] as $why => $bad ) {
    check_error( $service->create( $member_el, $el_record, [ 'summary' => 'Not like this', 'level' => $bad ] ), 'contacts_invalid_level', "{$why} is not a level for this entry" );
}
$invalid = $service->create( $member_el, $el_record, [ 'summary' => 'Not like this', 'level' => $el2 ] );
check_same( 'level', is_wp_error( $invalid ) ? ( $invalid->get_error_data()['field'] ?? null ) : null, 'the refusal names the field' );

// What a member who fails level 2 sees: history, counts, links and the change log follow.
$member_history = $service->list( $member_el, $el_record, [ 'per_page' => 100 ] );
check( ! in_array( (int) $secret_entry['id'], page_ids( $member_history ), true ), 'a member who fails the level does not see the entry' );
check_same( count( $member_history['items'] ), (int) $member_history['total'], 'nor count it' );
check( in_array( (int) $secret_entry['id'], page_ids( $service->list( $named_el, $el_record, [ 'per_page' => 100 ] ) ), true ), 'someone who passes it does' );
$secret_link = $service->create_link( $named_el, $el_record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/notes', 'label' => 'Notes', 'entry_id' => (int) $secret_entry['id'] ] );
check( ! is_wp_error( $secret_link ), 'a link is added to the entry' );
check_error( $service->delete_link( $member_el, (int) $secret_link['id'] ), 'contacts_not_found', 'a link on a hidden entry does not exist for the member' );
check_error( $service->create_link( $member_el, $el_record, [ 'target_type' => 'url', 'target_ref' => 'https://example.org/x', 'entry_id' => (int) $secret_entry['id'] ] ), 'contacts_not_found', 'nor can they link to the entry' );
check_error( $service->update( $member_el, (int) $secret_entry['id'], 99, [ 'summary' => 'x' ] ), 'contacts_not_found', 'and the entry answers 404 to a change, even with a stale revision' );
contacts_configure( EL, [ 'api_access' => 'read_write' ] );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 1 ], [ 'id' => $el2 ] );
$log_rows = static function ( IARF_Group_Contacts_Policy $policy ) {
    $log = ( new IARF_Group_Contacts_Changes_Service() )->list( $policy, [ 'object_type' => 'entry', 'per_page' => 100 ] );
    return array_map( static fn( $row ) => (int) $row['object_id'], $log['items'] );
};
check( in_array( (int) $secret_entry['id'], $log_rows( contacts_policy( EL, MANAGER ) ), true ), 'a manager in the app reads the log rows of the entry' );
check( ! in_array( (int) $secret_entry['id'], $log_rows( contacts_policy( EL, MANAGER, 'agent' ) ), true ), 'an agent does not, once its level is kept from agents' );
check( in_array( (int) $general_entry['id'], $log_rows( contacts_policy( EL, MANAGER, 'agent' ) ), true ), 'while rows about other entries of the record remain' );
check( ! in_array( (int) $secret_entry['id'], page_ids( $service->list( contacts_policy( EL, MANAGER, 'agent' ), $el_record, [ 'per_page' => 100 ] ) ), true ), 'and the history follows' );
$wpdb->update( IARF_Group_Contacts_Schema::table( 'labels' ), [ 'kept_from_external' => 0 ], [ 'id' => $el2 ] );

// Changing an entry's level: raising is tightening, lowering takes a manager.
$named_el = contacts_policy( EL, NAMED );
age_record( $el_record );
$raised_entry = $service->update( $named_el, (int) $general_entry['id'], (int) $general_entry['revision'], [ 'level' => $el1 ] );
check_same( $el1, $raised_entry['level']['id'] ?? null, 'an editor raises an entry to a level' );
$raised_again = $service->update( $named_el, (int) $general_entry['id'], (int) $raised_entry['revision'], [ 'level' => $el2, 'summary' => 'Said openly, then less so' ] );
check_same( $el2, $raised_again['level']['id'] ?? null, 'and higher' );
check_same( OLD_TIME, record_row( $el_record )['updated_at'], 'an entry hidden before or after the change leaves the record alone' );
$unchanged = $service->update( $named_el, (int) $general_entry['id'], (int) $raised_again['revision'], [ 'level' => $el2, 'summary' => 'Corrected' ] );
check( ! is_wp_error( $unchanged ), 'sending the same level again is no change of level' );
check_same( OLD_TIME, record_row( $el_record )['updated_at'], 'and correcting an entry above its record still leaves the record alone' );
check_error( $service->update( $named_el, (int) $general_entry['id'], (int) $unchanged['revision'], [ 'level' => $el1 ] ), 'contacts_restriction_forbidden', 'lowering an entry takes a manager' );
check_error( $service->update( $named_el, (int) $general_entry['id'], (int) $unchanged['revision'], [ 'level' => null ] ), 'contacts_restriction_forbidden', 'and so does returning it to its record\'s level' );
$lowered_entry = $service->update( contacts_policy( EL, MANAGER ), (int) $general_entry['id'], (int) $unchanged['revision'], [ 'level' => null ] );
check_same( [ true, null ], [ array_key_exists( 'level', (array) $lowered_entry ), $lowered_entry['level'] ?? null ], 'a manager returns it to the record\'s level' );
check_error( $service->update( contacts_policy( EL, MANAGER, 'agent' ), (int) $secret_entry['id'], (int) $secret_entry['revision'], [ 'level' => $el1 ] ), 'contacts_restriction_forbidden', 'an agent of a manager cannot lower one without full rights' );
$loosen_rows = array_filter( (array) $wpdb->get_results( 'SELECT action, changed_fields FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . ' WHERE group_id = ' . EL . " AND object_type = 'entry' AND object_id = " . (int) $general_entry['id'], ARRAY_A ), static fn( $row ) => in_array( $row['action'], [ 'restrict', 'loosen' ], true ) );
check_same( [ 'restrict', 'restrict', 'loosen' ], array_values( array_column( $loosen_rows, 'action' ) ), 'each change of level is logged as tightening or loosening' );
check_same( [ 'level' ], array_values( array_unique( array_column( $loosen_rows, 'changed_fields' ) ) ), 'naming the level field only' );

// A label that stops being a level releases the entries that carried it.
$released = ( new IARF_Group_Contacts_Labels_Service() )->update( contacts_policy( EL, ADMIN ), $el1, 1, [ 'rank' => 0 ] );
check( ! is_wp_error( $released ), 'a group admin makes level 1 an ordinary label' );
check_same( null, entry_row( (int) $same_level['id'] )['label_id'], 'and its entries follow their records again' );

// --- Second review: no agent loosens an entry in a protected group ---------

contacts_world();
const PE = 81;
contacts_group( PE );
contacts_member( PE, ADMIN, 'admin' );
contacts_member( PE, MEMBER );
contacts_member( PE, NAMED );
contacts_configure( PE, [ 'api_access' => 'full', 'api_full_until' => null ], [
    'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [] ],
] );
$pe_level = contacts_label( PE, 'Restricted', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
contacts_label( PE, 'Confidential', [ 'rank' => 2, 'kept_from_external' => true ] );
$pe_record = contacts_record( PE, 'Ordinary contact' );
$pe_restricted = contacts_entry( PE, $pe_record, 'Met in private', [ 'view' => [ 'roles' => [], 'users' => [ MEMBER ] ] ] );
$pe_levelled = contacts_entry( PE, $pe_record, 'Raised a concern', [ 'label_id' => $pe_level ] );
$pe_service = new IARF_Group_Contacts_Entries_Service();
foreach ( [
    'lift an entry\'s audience' => static fn() => $pe_service->update( contacts_policy( PE, ADMIN, 'agent' ), $pe_restricted, 1, [ 'restricted' => null ] ),
    'widen an entry\'s audience' => static fn() => $pe_service->update( contacts_policy( PE, ADMIN, 'api' ), $pe_restricted, 1, [ 'restricted' => [ 'roles' => [ 'members' ], 'users' => [] ] ] ),
    'lower an entry\'s level' => static fn() => $pe_service->update( contacts_policy( PE, ADMIN, 'agent' ), $pe_levelled, 1, [ 'level' => null ] ),
] as $what => $attempt ) {
    $refused = $attempt();
    check_error( $refused, 'contacts_restriction_forbidden', "review 2: an agent with everything may not {$what} in a protected group" );
    check_same( 'protected_group', $refused instanceof WP_Error ? ( $refused->get_error_data()['reason'] ?? null ) : null, "review 2: and is told the protection is why ({$what})" );
}
check_same( false, contacts_policy( PE, NAMED )->can_view_entry( $pe_restricted ), 'review 2: so NAMED still cannot read the private entry' );
check_same( false, contacts_policy( PE, NAMED )->can_view_entry( $pe_levelled ), 'review 2: nor the one at a level' );
$pe_member_refused = $pe_service->update( contacts_policy( PE, MEMBER, 'agent' ), $pe_levelled, 1, [ 'level' => null ] );
check( $pe_member_refused instanceof WP_Error && ! isset( $pe_member_refused->get_error_data()['reason'] ), 'review 2: an editor\'s agent is refused as before, with no protection reason' );
check( ! is_wp_error( $pe_service->update( contacts_policy( PE, ADMIN ), $pe_levelled, 1, [ 'level' => null ] ) ), 'review 2: the app may lower it' );

$typed_contact = contacts_record( G, 'Typed entries contact' );
$typed_entry = $service->create( $member, $typed_contact, [ 'summary' => "Spoke to <Lee> & Co. about 5 < 6, can't\r\nSee /a%20b/café" ] );
check( ! is_wp_error( $typed_entry ), 'an entry with text as typed is added' );
check_same( "Spoke to <Lee> & Co. about 5 < 6, can't\nSee /a%20b/café", is_array( $typed_entry ) ? $typed_entry['summary'] : null, 'its summary is stored as typed' );

// A record in the trash keeps its history and links for the managers who may open it.
contacts_world();
const TR = 61;
contacts_group( TR );
contacts_member( TR, MANAGER );
contacts_member( TR, MEMBER );
contacts_configure( TR, [], [
    'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'users' => [ MANAGER ] ],
] );
$trashed_record = contacts_record( TR, 'Trashed record', [ 'deleted_at' => IARF_Group_Contacts_Store::now() ] );
$trashed_entry = contacts_entry( TR, $trashed_record, 'Called before it was trashed', [ 'occurred_on' => '2026-03-01' ] );
$wpdb->insert( IARF_Group_Contacts_Schema::table( 'links' ), [
    'group_id'    => TR,
    'owner_type'  => 'contact',
    'owner_id'    => $trashed_record,
    'target_type' => 'url',
    'target_ref'  => 'https://example.org/file',
    'label'       => 'File',
    'created_by'  => ADMIN,
    'created_at'  => IARF_Group_Contacts_Store::now(),
] );
$trash_manager = contacts_policy( TR, MANAGER );
$trash_history = $service->list( $trash_manager, $trashed_record, [ 'per_page' => 100 ] );
check( ! is_wp_error( $trash_history ), 'a manager may read the history of a record in the trash' );
check_same( [ $trashed_entry ], is_wp_error( $trash_history ) ? [] : page_ids( $trash_history ), 'the history is the entry written before it was trashed' );
check_same( 1, count( $service->links_for_contact( $trash_manager, $trashed_record ) ), 'and its links' );
check_error( $service->list( contacts_policy( TR, MEMBER ), $trashed_record, [] ), 'contacts_not_found', 'a member does not read the history of a record in the trash' );
check_same( [], $service->links_for_contact( contacts_policy( TR, MEMBER ), $trashed_record ), 'and sees none of its links' );

finish( 'group_contacts_entries_test' );
