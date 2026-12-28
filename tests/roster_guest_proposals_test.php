<?php
/**
 * A share link proposes sessions inside the roster's guest window, names no manager and no member in a role,
 * reads the roster only through the list, and sees neither contacts nor the settings of the roster. A proposal
 * is kept by its own id, and an id in a create request never overwrites an item. Members keep their settings and
 * can take and leave a slot by name.
 */
declare(strict_types=1);

require __DIR__ . '/fixtures/roster_server_support.php';

/** A stored item row with every column the roster reads. */
function guest_test_item( int $id, array $overrides = [] ): array {
    return array_merge( [
        'id' => $id, 'roster_id' => 76, 'course_id' => 0, 'parent_id' => 0, 'item_type' => 'single', 'name' => 'Item ' . $id,
        'timezone' => 'Europe/Warsaw', 'date' => '2027-03-10 16:00:00', 'end_date' => null, 'created_by' => 9, 'manager_id' => 9,
        'participants' => '{"Host":{"id":9,"name":"Member Nine","email":"member9@example.test"}}', 'notes' => 'Bring a laptop',
        'status' => 'Planned', 'zoom_link' => null, 'edit_token' => null, 'recurrence_id' => null, 'updated_at' => '2027-01-01 00:00:00',
    ], $overrides );
}

$db = new Roster_Test_WPDB();
$GLOBALS['wpdb'] = $db;
$db->tables['rosters'] = [
    75 => [ 'id' => 75, 'group_id' => 31, 'name' => 'Public duty', 'item_name_singular' => 'Shift', 'item_name_plural' => 'Shifts', 'name_field_label' => 'Title', 'role_fields' => '["Host","Guest"]', 'share_token' => 'token-public', 'guest_role_map' => 'Guest', 'one_per_weekend' => 0, 'enable_courses' => 1, 'guest_start_date' => null, 'guest_end_date' => null, 'contact_email' => 'duty@example.test', 'notify_on_submission' => 1, 'reminder_hours_before' => 24, 'period_type' => 'weekly', 'container_type' => 'duty_roster' ],
    76 => [ 'id' => 76, 'group_id' => 30, 'name' => 'Private duty', 'item_name_singular' => 'Shift', 'item_name_plural' => 'Shifts', 'name_field_label' => 'Title', 'role_fields' => '["Host","Guest"]', 'share_token' => 'token-private', 'guest_role_map' => 'Guest', 'one_per_weekend' => 0, 'enable_courses' => 1, 'guest_start_date' => '2027-03-01', 'guest_end_date' => '2027-03-31', 'contact_email' => 'private@example.test', 'notify_on_submission' => 1, 'reminder_hours_before' => 24, 'period_type' => 'weekly', 'container_type' => 'duty_roster' ],
];
$db->tables['items'] = [
    301 => guest_test_item( 301, [ 'roster_id' => 76, 'name' => 'Proposal', 'edit_token' => 'item-token-private' ] ),
    302 => guest_test_item( 302, [ 'roster_id' => 75, 'name' => 'Public shift', 'participants' => '{}' ] ),
];

roster_test_load_classes();
$controller = new IARF_Cal_REST_Roster_Controller();
$guest = 0;
$member = 7;
$manager = 9;

/** Runs one request as the given user (0 for an anonymous guest). */
function guest_test_as( int $user ): void {
    $GLOBALS['roster_test_user_id'] = $user;
}

function guest_test_status( $result ): int {
    return is_wp_error( $result ) ? (int) ( $result->get_error_data()['status'] ?? 0 ) : 0;
}

$rows_before = $db->tables['items'];

/* 1. A guest proposes to a private roster with its share link ---------------------- */
guest_test_as( $guest );
$proposal = [ 'roster_id' => 76, 'name' => 'Guest proposal', 'timezone' => 'Europe/Warsaw', 'date' => '2027-03-12T18:00',
    'participants' => [ 'Guest' => [ 'id' => 0, 'name' => 'Guest Person', 'email' => 'guest@example.test' ] ] ];
$created = $controller->create_item( new Roster_Test_Request( [], $proposal, [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( ! is_wp_error( $created ), 'a guest proposal inside the window must be accepted: ' . ( is_wp_error( $created ) ? $created->get_error_message() : '' ) );
$new_rows = array_values( array_diff_key( $db->tables['items'], $rows_before ) );
roster_test_assert( 1 === count( $new_rows ), 'a guest proposal must create exactly one item' );
$new = $new_rows[0];
roster_test_assert( 76 === (int) $new['roster_id'] && 0 === (int) $new['created_by'] && 0 === (int) $new['manager_id'], 'a guest proposal must belong to the roster, with no creator and no manager' );
roster_test_assert( '2027-03-12 17:00:00' === $new['date'], 'a guest proposal must store its local time as UTC' );
roster_test_assert( null !== $new['edit_token'] && '' !== $new['edit_token'], 'a guest proposal must get its own edit token' );
roster_test_assert( 'guest@example.test' === ( json_decode( (string) $new['participants'], true )['Guest']['email'] ?? '' ), 'a guest proposal must keep the address the guest typed' );
$rows_before = $db->tables['items'];

/* 1b. The database hands numbers out as text: the answer gives ids as numbers, so "0" is no course -- */
$as_text = guest_test_item( 303, [ 'roster_id' => '75', 'id' => '303', 'course_id' => '0', 'parent_id' => '0', 'manager_id' => '9', 'participants' => '{}' ] );
$given = $controller->prepare_item_for_response( (object) $as_text, new Roster_Test_Request( [], [] ) )->get_data();
roster_test_assert( 303 === $given['id'] && 75 === $given['roster_id'] && 0 === $given['course_id'] && 0 === $given['parent_id'], 'an item must give its ids as numbers' );

/* 2. A proposal outside the guest window is refused by name, and nothing is written -- */
$outside = $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'date' => '2027-04-02T18:00' ] ), [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $outside ) && str_contains( $outside->get_error_message(), 'date' ), 'a proposal outside the guest window must answer 400 naming the date' );
roster_test_assert( $rows_before === $db->tables['items'], 'a refused proposal must write nothing' );

$session_outside = $controller->create_item( new Roster_Test_Request( [], [
    'roster_id' => 76, 'name' => 'Sessions', 'timezone' => 'Europe/Warsaw', 'has_sessions' => true,
    'sessions' => [ [ 'date' => '2027-03-12T18:00' ], [ 'date' => '2027-04-01T18:00' ] ],
], [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $session_outside ) && str_contains( $session_outside->get_error_message(), 'sessions[1].date' ), 'a session outside the guest window must answer 400 naming that session' );
roster_test_assert( $rows_before === $db->tables['items'], 'a refused session proposal must write nothing' );

/* 3. A proposal names no manager and no member in a role ------------------------ */
$named_manager = $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'manager_id' => 9 ] ), [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $named_manager ), 'a guest must not name a manager' );
$named_member = $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'participants' => [ 'Host' => [ 'id' => 7, 'name' => 'Member Seven' ] ] ] ), [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $named_member ) && str_contains( $named_member->get_error_message(), 'member' ), 'a guest must not put a member in a role' );
$to_public = static function ( int $id ) use ( $controller, $proposal ) {
    return $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'roster_id' => 75, 'participants' => [ 'Host' => [ 'id' => $id, 'name' => 'Someone' ] ] ] ), [ 'X-IARF-Roster-Token' => 'token-public' ] ) );
};
$of_member = $to_public( 7 );
$of_outsider = $to_public( 9999 );
roster_test_assert( 400 === guest_test_status( $of_member ) && 400 === guest_test_status( $of_outsider ) && $of_member->get_error_message() === $of_outsider->get_error_message(), 'a share link must not learn who is a member from the refusal' );
roster_test_assert( $rows_before === $db->tables['items'], 'refused proposals must write nothing' );

/* 3b. A note goes to the organisers with the proposal, and the guest is never sent it back ----- */
$noted = $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'name' => 'Noted proposal', 'notes' => 'I can only do the afternoon.' ] ), [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( ! is_wp_error( $noted ), 'a guest may send a note with a proposal' );
$noted_rows = array_values( array_diff_key( $db->tables['items'], $rows_before ) );
roster_test_assert( 1 === count( $noted_rows ) && 'I can only do the afternoon.' === $noted_rows[0]['notes'], 'the organisers must get the note stored with the proposal' );
roster_test_assert( ! array_key_exists( 'notes', $noted->get_data() ), 'a guest must never be sent the note back' );
$rows_before = $db->tables['items'];

/* 3c. A guest never sets the status of a proposal, and may give its zoom link ----- */
$with_status = $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'name' => 'Status proposal', 'status' => 'Confirmed', 'zoom_link' => 'https://zoom.example.test/j/2' ] ), [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( ! is_wp_error( $with_status ), 'a guest may create a proposal with a zoom link' );
$status_rows = array_values( array_diff_key( $db->tables['items'], $rows_before ) );
roster_test_assert( 1 === count( $status_rows ) && ! array_key_exists( 'status', $status_rows[0] ), 'a guest\'s proposal must take the column default, whatever status the request sends' );
roster_test_assert( 'https://zoom.example.test/j/2' === $status_rows[0]['zoom_link'], 'a guest may give the zoom link of a proposal' );
$rows_before = $db->tables['items'];

/* 4. An id in a create request never overwrites an existing item ------------------ */
$with_id = $controller->create_item( new Roster_Test_Request( [], array_merge( $proposal, [ 'id' => 301, 'name' => 'Overwrite attempt' ] ), [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( ! is_wp_error( $with_id ), 'a create request that carries an id must still create' );
roster_test_assert( 'Proposal' === $db->item( 301 )['name'] && 'item-token-private' === $db->item( 301 )['edit_token'], 'the item named by the id must be unchanged' );

/* 4b. A session or a lesson named by an id in a create request does not overwrite that row ----- */
$session_with_id = $controller->create_item( new Roster_Test_Request( [], [
    'roster_id' => 76, 'name' => 'Sessions', 'timezone' => 'Europe/Warsaw', 'has_sessions' => true,
    'sessions' => [ [ 'id' => 302, 'date' => '2027-03-12T18:00' ] ],
], [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( ! is_wp_error( $session_with_id ), 'a session with an id in a create request must still be created' );
roster_test_assert( 'Public shift' === $db->item( 302 )['name'] && 75 === (int) $db->item( 302 )['roster_id'], 'the row named by a session id must be unchanged' );
$lesson_with_id = $controller->create_item( new Roster_Test_Request( [], [
    'roster_id' => 76, 'name' => 'Course', 'timezone' => 'Europe/Warsaw', 'is_course' => true,
    'items' => [ [ 'id' => 302, 'name' => 'Lesson', 'date' => '2027-03-13T18:00' ] ],
], [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( ! is_wp_error( $lesson_with_id ), 'a lesson with an id in a create request must still be created' );
roster_test_assert( 'Public shift' === $db->item( 302 )['name'] && 75 === (int) $db->item( 302 )['roster_id'], 'the row named by a lesson id must be unchanged' );

/* 5. Reads through a share link: the list yes, the roster and one item no ---------- */
guest_test_as( $guest );
roster_test_assert( true === $controller->check_read_permission( new Roster_Test_Request( [ 'roster_id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ] ) ), 'a share link must open the list of its own roster' );
roster_test_assert( ! $controller->check_read_permission( new Roster_Test_Request( [ 'roster_id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-public' ] ) ), 'another roster\'s share link must not open this list' );
$roster_settings = $controller->get_roster( new Roster_Test_Request( [ 'id' => 76 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( 403 === guest_test_status( $roster_settings ), 'a share link must not read the roster settings' );
$context = $controller->get_roster_context( new Roster_Test_Request( [ 'roster_id' => 76 ], [ 'timezone' => 'Europe/Warsaw', 'date' => '2027-03-10' ], [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( 403 === guest_test_status( $context ), 'a share link must not read the roster context' );
$item_by_roster_link = $controller->check_read_item_permission( new Roster_Test_Request( [ 'id' => 301 ], [], [ 'X-IARF-Roster-Token' => 'token-private' ] ) );
roster_test_assert( true !== $item_by_roster_link, 'a share link must not read one item of its roster' );

/* 6. A share link sees no contacts, no member email and no admin settings --------- */
$own_item = $controller->get_item( new Roster_Test_Request( [ 'id' => 301 ], [], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( ! is_wp_error( $own_item ), 'an item\'s own edit link must read that item' );
$own = $own_item->get_data();
roster_test_assert( true === ( $own['can_edit'] ?? false ), 'an item\'s own edit link must report that the item can be edited' );
roster_test_assert( ! array_key_exists( 'edit_token', $own ), 'an edit token must never be sent back' );
roster_test_assert( ! array_key_exists( 'email', (array) $own['participants']['Host'] ), 'a participant\'s email must not reach a share link' );
roster_test_assert( ! array_key_exists( 'notes', $own ), 'organisers\' notes must not reach a share link' );
$visitor_item = $controller->get_item( new Roster_Test_Request( [ 'id' => 302 ], [], [] ) );
roster_test_assert( ! is_wp_error( $visitor_item ) && ! array_key_exists( 'notes', $visitor_item->get_data() ), 'a visitor who does not belong to the group must not see organisers\' notes' );

$public_as_guest = $controller->get_roster_by_token( new Roster_Test_Request( [ 'token' => 'token-public' ] ) )->get_data();
roster_test_assert( array_key_exists( 'share_url', $public_as_guest ) && null === $public_as_guest['share_url'], 'a share link must not be given the share URL' );
guest_test_as( $manager );
$public_as_manager = $controller->get_roster_by_token( new Roster_Test_Request( [ 'token' => 'token-public' ] ) )->get_data();
guest_test_as( $guest );
roster_test_assert( 'https://example.test/network/roster/share/token-public/' === $public_as_manager['share_url'], 'whoever manages the group gets the address of the guest page itself, not one that redirects' );
foreach ( [ 'notify_on_submission', 'reminder_hours_before', 'period_type', 'contact_email', 'share_token' ] as $setting ) {
    roster_test_assert( ! array_key_exists( $setting, $public_as_guest ), "a share link must not see the roster's {$setting}" );
}
roster_test_assert( '2027-03-01' === ( $controller->get_roster_by_token( new Roster_Test_Request( [ 'token' => 'token-private' ] ) )->get_data()['guest_start_date'] ?? null ), 'the guest window must stay visible to the link that uses it' );

guest_test_as( $member );
$public_as_member = $controller->get_roster_by_token( new Roster_Test_Request( [ 'token' => 'token-public' ] ) )->get_data();
roster_test_assert( 'duty@example.test' !== ( $public_as_member['contact_email'] ?? null ) && ! array_key_exists( 'share_token', $public_as_member ), 'a member who is not a manager must not see the contact or the share token' );
roster_test_assert( 'weekly' === ( $public_as_member['period_type'] ?? null ) && 24 === ( $public_as_member['reminder_hours_before'] ?? null ), 'a member of the group keeps its settings' );
$member_item = $controller->get_item( new Roster_Test_Request( [ 'id' => 302 ], [], [] ) )->get_data();
roster_test_assert( 'Bring a laptop' === ( $member_item['notes'] ?? null ), 'a member of the group must see the item notes' );

/* 7. An edit made with the item's own link is checked and kept by id ------------ */
guest_test_as( $guest );
$rows_before = $db->tables['items'];
$renamed = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'name' => 'Changed by the guest' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( ! is_wp_error( $renamed ), 'an edit with the item\'s own link must be accepted' );
roster_test_assert( 'Changed by the guest' === $db->item( 301 )['name'] && 'Bring a laptop' === $db->item( 301 )['notes'], 'the edit must change the sent name and keep the notes' );
$notes_written = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'notes' => 'Changed by the guest' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $notes_written ), 'a guest must not write the notes of an item' );
$notes_emptied = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'name' => 'Changed by the guest', 'notes' => '' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( ! is_wp_error( $notes_emptied ) && 'Bring a laptop' === $db->item( 301 )['notes'], 'an empty notes value from a guest must leave the notes as they were' );
$status_edit = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'status' => 'Confirmed' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $status_edit ) && str_contains( $status_edit->get_error_message(), 'status' ), 'a guest must not set the status of an item' );
roster_test_assert( 'Planned' === $db->item( 301 )['status'], 'a refused status must leave the stored status as it was' );
$link_edit = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'zoom_link' => 'https://zoom.example.test/j/3' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( ! is_wp_error( $link_edit ) && 'https://zoom.example.test/j/3' === $db->item( 301 )['zoom_link'], 'a guest may change the zoom link of an item' );
$moved_out = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'date' => '2027-04-02T18:00' ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $moved_out ) && str_contains( $moved_out->get_error_message(), 'date' ), 'an edit that moves the item outside the window must answer 400 naming the date' );
$gets_member = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'participants' => [ 'Host' => [ 'id' => 7, 'name' => 'Member Seven' ] ] ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $gets_member ), 'an edit with the item\'s own link must not put a member in a role' );
$names_manager = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'manager_id' => 7 ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
roster_test_assert( 400 === guest_test_status( $names_manager ), 'an edit with the item\'s own link must not name a manager' );
roster_test_assert( 'Changed by the guest' === $db->item( 301 )['name'] && 9 === (int) $db->item( 301 )['manager_id'], 'refused edits must write nothing' );

/* 7b. A guest's change touches the guest's own line only: other roles, a member in a role and the address stay -- */
$kept_before = $db->tables['items'][301]['participants'] ?? null;
$db->tables['items'][301]['participants'] = '{"Host":{"id":9,"name":"Member Nine"},"Guest":{"name":"Vera","email":"vera@example.test"},"Reader":{"name":"Ruth"}}';
$renamed = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'participants' => [ 'Guest' => [ 'name' => 'Vera V.', 'email' => '' ], 'Host' => [ 'name' => 'Someone else' ] ] ], [ 'X-IARF-Roster-Item-Token' => 'item-token-private' ] ) );
$roles = json_decode( (string) $db->item( 301 )['participants'], true );
roster_test_assert( ! is_wp_error( $renamed ) && 'Vera V.' === $roles['Guest']['name'], 'a guest may change the own name' );
roster_test_assert( 'vera@example.test' === ( $roles['Guest']['email'] ?? '' ), 'a change without the address must keep the stored one' );
roster_test_assert( [ 'id' => 9, 'name' => 'Member Nine' ] === $roles['Host'] && 'Ruth' === ( $roles['Reader']['name'] ?? '' ), 'a guest\'s change must leave the other roles alone' );
$db->tables['items'][301]['participants'] = $kept_before;

/* 8. A manager names a member of the roster's group by id, and the name comes from the account -- */
guest_test_as( $manager );
$db->tables['items'][304] = guest_test_item( 304, [ 'roster_id' => 75, 'participants' => '{}' ] );
$filled = $controller->update_item( new Roster_Test_Request( [ 'id' => 304 ], [ 'participants' => [ 'Host' => [ 'id' => 7 ] ] ] ) );
roster_test_assert( ! is_wp_error( $filled ), 'a manager may name a member by id' );
$host = json_decode( (string) $db->item( 304 )['participants'], true )['Host'];
roster_test_assert( 7 === (int) $host['id'] && 'Member Seven' === $host['name'], 'a member named only by id must get the name from the account' );
$foreign = $controller->update_item( new Roster_Test_Request( [ 'id' => 301 ], [ 'participants' => [ 'Host' => [ 'id' => 7 ] ] ] ) );
roster_test_assert( 400 === guest_test_status( $foreign ), 'a person outside the roster\'s group must not be named on it' );

/* 9. A member volunteers for a slot by name; joining twice and leaving twice change nothing -- */
guest_test_as( $member );
$joined = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [ 'action' => 'join' ] ) );
roster_test_assert( ! is_wp_error( $joined ), 'a member must be able to join a free slot' );
$after_join = $db->item( 302 )['participants'];
roster_test_assert( 7 === (int) json_decode( $after_join, true )['Host']['id'], 'join must take the primary role for the member' );
$again = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [ 'action' => 'join' ] ) );
roster_test_assert( ! is_wp_error( $again ) && $after_join === $db->item( 302 )['participants'], 'joining twice must change nothing' );
$left = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [ 'action' => 'leave' ] ) );
roster_test_assert( ! is_wp_error( $left ) && array() === json_decode( (string) $db->item( 302 )['participants'], true ), 'leave must release the member\'s own slot' );
$left_again = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [ 'action' => 'leave' ] ) );
roster_test_assert( ! is_wp_error( $left_again ) && array() === json_decode( (string) $db->item( 302 )['participants'], true ), 'leaving twice must change nothing' );

$db->tables['items'][302]['participants'] = '{"Host":{"id":9,"name":"Member Nine"}}';
$taken = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [ 'action' => 'join' ] ) );
roster_test_assert( 409 === guest_test_status( $taken ), 'joining a slot that another person holds must answer 409' );
$toggled = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [] ) );
roster_test_assert( 409 === guest_test_status( $toggled ), 'a member without an action must not take a slot another person holds' );
$leave_other = $controller->volunteer_for_item( new Roster_Test_Request( [ 'id' => 302 ], [ 'action' => 'leave' ] ) );
roster_test_assert( ! is_wp_error( $leave_other ) && 9 === (int) json_decode( (string) $db->item( 302 )['participants'], true )['Host']['id'], 'leave must not release a slot the member does not hold' );

echo 'Roster guest proposals test passed (' . $GLOBALS['roster_test_assertions'] . " assertions).\n";
