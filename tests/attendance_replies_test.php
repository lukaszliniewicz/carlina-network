<?php
/**
 * Who may see a gathering, who is asked to answer it, who organises it and whether it is open; what counts as a "no" for
 * a reminder; and the store behind the answers. The real classes run over one scenario of meetings, private meetings and
 * calendar events.
 *
 * Run with: php tests/attendance_replies_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/attendance-replies-harness.php';

function att_resolve(string $kind, int $id, int $user): ?array {
    return IARF_Attendance_Replies::resolve($kind, $id, $user);
}

function att_test_gathering_of_event(): void {
    $event = static fn(array $row): object => (object) array_merge(
        ['id' => 1, 'source_type' => '', 'source_id' => 0, 'event_type' => 'single', 'parent_id' => 0, 'recurrence_id' => null, 'ask_attendance' => 1],
        $row
    );
    att_check(IARF_Attendance_Replies::gathering_of_event($event([])) === ['kind' => 'event', 'id' => 1], 'a single event that asks takes replies of its own');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['ask_attendance' => 0])) === null, 'an event that does not ask takes none');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['event_type' => 'session', 'parent_id' => 7])) === null, 'a session of a parent takes none');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['event_type' => 'parent'])) === null, 'a parent event takes none');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['recurrence_id' => 'series-1'])) === null, 'a date of a repeating series takes none');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['source_type' => 'iarf_lms'])) === null, 'a course event takes none');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['source_type' => 'iarf_meeting', 'source_id' => 5, 'ask_attendance' => 0])) === ['kind' => 'meeting', 'id' => 5], 'an event of a meeting stands for the meeting, whatever its own column says');
    att_check(IARF_Attendance_Replies::gathering_of_event($event(['source_type' => 'iarf_meeting', 'source_id' => 0])) === null, 'a meeting event without a meeting id takes none');
}

function att_test_declined(): void {
    $p = att_people();
    $start = time() + 7 * 86400;
    $utc = att_utc($start);
    $earlier = att_utc($start - 3600);
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['member'], 'no', $utc);
    att_check(IARF_Attendance_Replies::declined('meeting', 101, $p['member'], $utc), 'a "no" for the present start is declined');
    att_check(!IARF_Attendance_Replies::declined('meeting', 101, $p['admin'], $utc), 'nobody else is declined by it');
    att_check(!IARF_Attendance_Replies::declined('meeting', 101, $p['member'], $earlier), 'a "no" for another start is not declined for this one');
    att_check(!IARF_Attendance_Replies::declined('meeting', 101, $p['member'], '2027-01-15'), 'a start that is not a UTC time is never declined');
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['member'], 'yes', $utc);
    att_check(!IARF_Attendance_Replies::declined('meeting', 101, $p['member'], $utc), 'a later "yes" takes the "no" back');
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['member'], 'no', $earlier);
    att_check(!IARF_Attendance_Replies::declined('meeting', 101, $p['member'], $utc), 'a "no" given for an earlier start counts nowhere now');
    att_check(IARF_Attendance_Replies::declined('meeting', 101, $p['member'], $earlier), 'a "no" is still declined for the start it was given for');

    // The database failing is "not declined": a reminder too many, never one missing.
    $GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_attendance_replies RENAME TO wp_iarf_attendance_replies_moved');
    att_check(!IARF_Attendance_Replies::declined('meeting', 101, $p['member'], $earlier), 'a failed read is not declined');
    $GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_attendance_replies_moved RENAME TO wp_iarf_attendance_replies');
}

function att_test_declined_event(): void {
    $p = att_people();
    $start = time() + 7 * 86400;
    att_store_answer('meeting', 101, $p['member'], 'no', $start);
    $linked = (object) ['id' => 306, 'source_type' => 'iarf_meeting', 'source_id' => 101, 'ask_attendance' => 0, 'event_type' => 'single',
        'parent_id' => 0, 'recurrence_id' => null, 'start_date' => att_utc($start)];
    att_check(IARF_Attendance_Replies::declined_event($linked, $p['member']), 'an event of a meeting is declined by the meeting\'s "no"');
    $own = (object) ['id' => 301, 'source_type' => '', 'source_id' => 0, 'ask_attendance' => 1, 'event_type' => 'single',
        'parent_id' => 0, 'recurrence_id' => null, 'start_date' => att_utc($start)];
    att_check(!IARF_Attendance_Replies::declined_event($own, $p['member']), 'an event with no answer of its own is not declined');
    $not_asked = (object) ['id' => 302, 'source_type' => '', 'source_id' => 0, 'ask_attendance' => 0, 'event_type' => 'single',
        'parent_id' => 0, 'recurrence_id' => null, 'start_date' => att_utc($start)];
    att_check(!IARF_Attendance_Replies::declined_event($not_asked, $p['member']), 'an event that takes no replies is never declined');
}

function att_test_who_may_see_and_answer(): void {
    $p = att_people();

    $member = att_resolve('meeting', 101, $p['member']);
    att_check(null !== $member && $member['open'] && $member['may_answer'] && !$member['organiser'], 'a group member may answer an open meeting and is no organiser');
    $admin = att_resolve('meeting', 101, $p['admin']);
    att_check(null !== $admin && $admin['organiser'] && $admin['may_answer'], 'a group administrator is an organiser and may answer');
    $mod = att_resolve('meeting', 101, $p['mod']);
    att_check(null !== $mod && $mod['organiser'] && $mod['may_answer'], 'a group moderator is an organiser and may answer');
    att_check(att_resolve('meeting', 101, $p['banned']) === null, 'a banned member does not see the meeting, so gets no answer at all');
    att_check(att_resolve('meeting', 101, $p['outsider']) === null, 'an outsider gets the same null as an unknown meeting');
    att_check(att_resolve('meeting', 999, $p['member']) === null, 'an unknown meeting is null');

    $site_admin = att_resolve('meeting', 101, $p['site_admin']);
    att_check(null !== $site_admin, 'a site administrator sees the group meeting');
    att_check(null !== $site_admin && !$site_admin['may_answer'], 'a site administrator who only looks in is not asked');
    att_check(null !== $site_admin && $site_admin['organiser'], 'a site administrator may manage the meeting, so organises it');

    att_check(att_resolve('meeting', 101, $p['invitee']) === null, 'an invitee to another meeting of the group does not see this one');
    att_check(null !== att_resolve('meeting', 102, $p['invitee']) && att_resolve('meeting', 102, $p['invitee'])['may_answer'], 'an invited person may answer a meeting whose audience is selected');
    att_check(att_resolve('meeting', 103, $p['member']) === null, 'a meeting with an open date poll takes no replies');
    $cancelled = att_resolve('meeting', 104, $p['member']);
    att_check(null !== $cancelled && !$cancelled['open'] && !IARF_Attendance_Replies::can_answer('meeting', 104, $p['member']), 'a cancelled meeting is shown, but closed');
    $past = att_resolve('meeting', 105, $p['member']);
    att_check(null !== $past && !$past['open'], 'a meeting that has started is closed');
    $meetings_off = att_resolve('meeting', 106, $p['invitee']);
    att_check(null !== $meetings_off && $meetings_off['may_answer'], 'an invitee sees a meeting of a group whose meetings are off');
    att_check(att_resolve('meeting', 106, $p['member']) === null, 'a member of such a group who is not invited does not see that meeting');

    $owner = att_resolve('private_meeting', 201, $p['owner']);
    att_check(null !== $owner && $owner['organiser'] && !$owner['may_answer'], 'the owner of a private meeting organises it and is not asked');
    $invited = att_resolve('private_meeting', 201, $p['private_invitee']);
    att_check(null !== $invited && $invited['may_answer'] && !$invited['organiser'], 'an invited person may answer a private meeting');
    att_check(att_resolve('private_meeting', 201, $p['private_revoked']) === null, 'a person whose invitation was revoked does not see the private meeting');
    att_check(att_resolve('private_meeting', 201, $p['outsider']) === null, 'an outsider gets no answer for a private meeting');
    att_check(att_resolve('private_meeting', 202, $p['owner']) === null, 'a private meeting still being created takes no replies');
    $past_private = att_resolve('private_meeting', 203, $p['owner']);
    att_check(null !== $past_private && !$past_private['open'], 'a private meeting that has started is closed');

    $own_event = att_resolve('event', 301, $p['outsider']);
    att_check(null !== $own_event && $own_event['may_answer'] && !$own_event['organiser'], 'an approved member may answer a public event');
    $unapproved = att_resolve('event', 301, $p['stranger']);
    att_check(null !== $unapproved && !$unapproved['may_answer'], 'a signed-in account that is not approved may see a public event but not answer it');
    $author = att_resolve('event', 309, $p['author']);
    att_check(null !== $author && $author['organiser'], 'the author of an event organises its replies');
    att_check(att_resolve('event', 302, $p['member']) === null, 'an event that does not ask takes no replies');
    att_check(att_resolve('event', 303, $p['member']) === null, 'a session takes no replies of its own');
    att_check(att_resolve('event', 304, $p['member']) === null, 'a date of a series takes no replies');
    att_check(att_resolve('event', 305, $p['member']) === null, 'a course event takes no replies');
    att_check(att_resolve('event', 310, $p['member']) === null, 'an event that is not approved takes no replies');
    att_check(att_resolve('event', 311, $p['member']) === null, 'an event without a date takes no replies');

    $group_event_member = att_resolve('event', 308, $p['member']);
    att_check(null !== $group_event_member && $group_event_member['may_answer'], 'a member of the group may answer its event');
    att_check(att_resolve('event', 308, $p['outsider']) === null, 'an outsider cannot see a group event, so gets no answer');
    $group_event_mod = att_resolve('event', 308, $p['mod']);
    att_check(null !== $group_event_mod && $group_event_mod['organiser'], 'a moderator of the group organises its events');
    $site_admin_event = att_resolve('event', 308, $p['site_admin']);
    att_check(null !== $site_admin_event && !$site_admin_event['may_answer'] && $site_admin_event['organiser'], 'a site administrator organises a group event without being asked to answer it');

    $listed = att_resolve('event', 309, $p['private_invitee']);
    att_check(null !== $listed && $listed['may_answer'], 'a person on the list of an event may answer it');
    att_check(att_resolve('event', 309, $p['outsider']) === null, 'a person off the list does not see the event');
    $editor_off_list = att_resolve('event', 309, $p['site_admin']);
    att_check(null !== $editor_off_list && !$editor_off_list['may_answer'] && $editor_off_list['organiser'], 'an administrator who is off the list may look in and organise, but not answer');

    $published = att_resolve('event', 306, $p['member']);
    att_check(null !== $published && 'meeting' === $published['kind'] && 101 === $published['id'], 'an event published from a meeting has the meeting\'s replies');
    att_check(att_resolve('event', 306, $p['outsider']) === null, 'somebody who may see an event published from a group meeting but not the meeting gets no replies');
    att_check(null !== att_resolve('event', 307, $p['invitee']), 'an invitee to a meeting of a closed group sees the event published from it');
}

function att_test_can_answer(): void {
    $p = att_people();
    att_check(IARF_Attendance_Replies::can_answer('meeting', 101, $p['member']), 'a member can answer an open meeting');
    att_check(!IARF_Attendance_Replies::can_answer('meeting', 101, $p['site_admin']), 'a site administrator cannot answer a group meeting he only looks in');
    att_check(!IARF_Attendance_Replies::can_answer('meeting', 105, $p['member']), 'nobody answers a meeting that has started');
    att_check(!IARF_Attendance_Replies::can_answer('private_meeting', 201, $p['owner']), 'the owner of a private meeting cannot answer it');
    att_check(IARF_Attendance_Replies::can_answer('event', 301, $p['outsider']), 'an approved member can answer an open event');
    att_check(!IARF_Attendance_Replies::can_answer('event', 301, $p['stranger']), 'an unapproved account cannot answer');
    att_check(!IARF_Attendance_Replies::can_answer('event', 999, $p['member']), 'an unknown event cannot be answered');
    att_check(!IARF_Attendance_Replies::can_answer('unknown', 101, $p['member']), 'an unknown kind cannot be answered');
}

function att_test_asked_people(): void {
    $p = att_people();
    $group_audience = IARF_Attendance_Replies::asked_user_ids(att_resolve('meeting', 101, $p['member']));
    sort($group_audience);
    att_check($group_audience === [$p['member'], $p['admin'], $p['mod']], 'with the group audience the confirmed, unbanned members are asked, and a banned one is not');
    $selected = IARF_Attendance_Replies::asked_user_ids(att_resolve('meeting', 102, $p['invitee']));
    att_check($selected === [$p['invitee']], 'with the selected audience only the invited people are asked');
    $private = IARF_Attendance_Replies::asked_user_ids(att_resolve('private_meeting', 201, $p['owner']));
    sort($private);
    att_check($private === [$p['private_invitee'], $p['private_accepted']], 'a private meeting asks its invited people, and neither its owner nor a revoked person');
    att_check(IARF_Attendance_Replies::asked_user_ids(att_resolve('event', 301, $p['member'])) === null, 'nobody can say who was asked to an event');
}

function att_test_store(): void {
    $p = att_people();
    $start = time() + 7 * 86400;
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['member'], 'yes', att_utc($start));
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['member'], 'maybe', att_utc($start));
    $rows = att_rows('meeting', 101);
    att_check(count($rows) === 1 && 'maybe' === $rows[0]->answer, 'a second answer replaces the first: one row for each person and gathering');

    $own = IARF_Attendance_Reply_Store::own('meeting', 101, $p['member']);
    att_check(null !== $own && 'maybe' === $own->answer && att_utc($start) === $own->start_at, 'the answer is read back with the start it was given for');
    att_check(null === IARF_Attendance_Reply_Store::own('meeting', 101, $p['admin']), 'a person without an answer has none');

    IARF_Attendance_Reply_Store::save('meeting', 101, $p['admin'], 'no', att_utc($start - 3600));
    $current = IARF_Attendance_Reply_Store::answers_for_start('meeting', 101, att_utc($start));
    att_check(count($current) === 1 && (int) $current[0]->user_id === $p['member'], 'only the answers given for the present start are read for it');

    $GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_attendance_replies RENAME TO wp_iarf_attendance_replies_moved');
    $failed = false;
    try {
        IARF_Attendance_Reply_Store::answers_for_start('meeting', 101, att_utc($start));
    } catch (RuntimeException $error) {
        $failed = true;
    }
    att_check($failed, 'a failed read throws, so no caller takes it for an empty list');
    $GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_attendance_replies_moved RENAME TO wp_iarf_attendance_replies');
}

foreach (
    [
        'att_test_gathering_of_event',
        'att_test_declined',
        'att_test_declined_event',
        'att_test_who_may_see_and_answer',
        'att_test_can_answer',
        'att_test_asked_people',
        'att_test_store',
        'att_test_clean_up',
        'att_test_hook_wiring',
        'att_test_register',
    ] as $test
) {
    att_scenario();
    $test();
}

function att_test_clean_up(): void {
    $p = att_people();
    $start = att_utc(ATT_FUTURE);
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['member'], 'yes', $start);
    IARF_Attendance_Reply_Store::save('meeting', 101, $p['admin'], 'maybe', $start);
    IARF_Attendance_Reply_Store::save('meeting', 102, $p['invitee'], 'yes', $start);
    IARF_Attendance_Reply_Store::save('meeting', 102, $p['member'], 'no', $start);
    IARF_Attendance_Reply_Store::save('meeting', 106, $p['member'], 'yes', $start);
    IARF_Attendance_Reply_Store::save('private_meeting', 201, $p['private_invitee'], 'yes', $start);
    IARF_Attendance_Reply_Store::save('private_meeting', 201, $p['private_accepted'], 'no', $start);
    IARF_Attendance_Reply_Store::save('event', 301, $p['member'], 'yes', $start);
    IARF_Attendance_Reply_Store::save('event', 308, $p['member'], 'yes', $start);
    IARF_Attendance_Reply_Store::save('event', 308, $p['admin'], 'maybe', $start);
    $count = static fn(): int => (int) $GLOBALS['wpdb']->get_var('SELECT COUNT(*) FROM wp_iarf_attendance_replies');
    $total = $count();

    IARF_Attendance_Reply_Cleanup::group_meeting_changed(0, 'deleted');
    IARF_Attendance_Reply_Cleanup::personal_meeting_changed(0, 'deleted');
    IARF_Attendance_Reply_Cleanup::calendar_event_changed(0, 'deleted');
    IARF_Attendance_Reply_Cleanup::group_access_ended(0, $p['member']);
    IARF_Attendance_Reply_Cleanup::group_access_ended(ATT_GROUP, 0);
    IARF_Attendance_Reply_Cleanup::personal_participants_removed(0, [$p['private_invitee']]);
    IARF_Attendance_Reply_Cleanup::group_participants_removed(0, ATT_GROUP, [$p['member']]);
    att_check($count() === $total, 'a missing or zero id removes nothing');

    IARF_Attendance_Reply_Cleanup::group_meeting_changed(101, 'updated');
    IARF_Attendance_Reply_Cleanup::calendar_event_changed(301, 'trashed');
    IARF_Attendance_Reply_Cleanup::personal_meeting_changed(201, 'updated');
    att_check($count() === $total, 'an update, and a trashed event, keep their replies');

    $GLOBALS['wpdb']->sqlite()->exec_schema('DELETE FROM wp_iarf_personal_meeting_participants WHERE meeting_id = 201 AND user_id = ' . $p['private_accepted']);
    IARF_Attendance_Reply_Cleanup::personal_participants_removed(201, [$p['private_accepted']]);
    $private = att_rows('private_meeting', 201);
    att_check(1 === count($private) && (int) $private[0]->user_id === $p['private_invitee'], 'a person taken off a private meeting loses the answer, and the others keep theirs');

    $GLOBALS['wpdb']->sqlite()->exec_schema('DELETE FROM wp_iarf_group_meeting_participants WHERE meeting_id = 102 AND user_id = ' . $p['invitee']);
    IARF_Attendance_Reply_Cleanup::group_participants_removed(102, ATT_GROUP, [$p['invitee'], $p['member']]);
    $meeting = att_rows('meeting', 102);
    att_check(1 === count($meeting) && (int) $meeting[0]->user_id === $p['member'], 'a person taken off a group meeting loses the answer once they cannot see it; a member who may still see it keeps theirs');

    IARF_Attendance_Reply_Cleanup::personal_meeting_changed(201, 'deleted');
    att_check(0 === count(att_rows('private_meeting', 201)), 'a deleted private meeting takes its replies');
    IARF_Attendance_Reply_Cleanup::group_meeting_changed(101, 'deleted');
    att_check(0 === count(att_rows('meeting', 101)) && 1 === count(att_rows('meeting', 102)), 'a deleted group meeting takes its replies and no other meeting\'s');
    IARF_Attendance_Reply_Cleanup::calendar_event_changed(301, 'deleted');
    att_check(0 === count(att_rows('event', 301)) && 2 === count(att_rows('event', 308)), 'an event deleted for good takes its own replies');

    IARF_Attendance_Reply_Cleanup::group_access_ended(ATT_GROUP, $p['member']);
    att_check(null === IARF_Attendance_Reply_Store::own('meeting', 102, $p['member']) && null === IARF_Attendance_Reply_Store::own('event', 308, $p['member']), 'when access to a group ends, the person\'s answers to its meetings and events go');
    att_check(null !== IARF_Attendance_Reply_Store::own('event', 308, $p['admin']) && null !== IARF_Attendance_Reply_Store::own('meeting', 106, $p['member']), 'other people\'s answers and another group\'s answers stay');
}

/** Each event the clean-up answers is registered with its handler, the number of arguments it takes and the default priority. */
function att_test_hook_wiring(): void {
    $GLOBALS['att_hooks'] = [];
    IARF_Attendance_Reply_Cleanup::register_hooks();
    $expected = [
        'iarf_group_meeting_changed' => [ 'group_meeting_changed', 2 ],
        'iarf_personal_meeting_changed' => [ 'personal_meeting_changed', 2 ],
        'iarf_calendar_event_changed' => [ 'calendar_event_changed', 2 ],
        'iarf_group_meeting_participants_removed' => [ 'group_participants_removed', 3 ],
        'iarf_personal_meeting_participants_removed' => [ 'personal_participants_removed', 2 ],
        'iarf_group_member_access_ended' => [ 'group_access_ended', 2 ],
    ];
    foreach ( $expected as $hook => [ $method, $arguments ] ) {
        $registered = array_values( array_filter( $GLOBALS['att_hooks'], static fn( array $call ): bool => $call[0] === $hook ) );
        att_check(
            1 === count( $registered ) && [ 'IARF_Attendance_Reply_Cleanup', $method ] === $registered[0][1] && 10 === $registered[0][2] && $arguments === $registered[0][3],
            "{$hook} is answered by {$method}, with {$arguments} arguments"
        );
    }
}

/** The register exports the member's replies and erases them through its own row, beside the other collaboration rows. */
function att_test_register(): void {
    $GLOBALS['att_emails'] = [ 'member11@example.test' => 11 ];
    IARF_Attendance_Reply_Store::save( 'meeting', 101, 11, 'yes', att_utc( ATT_FUTURE ) );
    IARF_Attendance_Reply_Store::save( 'meeting', 101, 12, 'no', att_utc( ATT_FUTURE ) );
    // The register skips a table that is not there. The meeting tables lack some of the columns the register exports, so they
    // are set aside for this test, and the replies table is the one under test.
    $set_aside = [ 'wp_iarf_group_meetings', 'wp_iarf_group_meeting_types', 'wp_iarf_group_meeting_participants', 'wp_iarf_personal_meetings', 'wp_iarf_personal_meeting_participants' ];
    foreach ( $set_aside as $table ) {
        $GLOBALS['wpdb']->query( "ALTER TABLE {$table} RENAME TO {$table}_away" );
    }
    try {
        $export = IARF_Personal_Data_Register::export_group( 'collaboration', 'member11@example.test', 1 );
        $erased = IARF_Personal_Data_Register::erase_member( 11, 'member11@example.test', 'collaboration' );
    } finally {
        foreach ( $set_aside as $table ) {
            $GLOBALS['wpdb']->query( "ALTER TABLE {$table}_away RENAME TO {$table}" );
        }
    }

    att_check(true === $export['done'] && 1 === count( $export['data'] ), 'the export holds one item: the member\'s own reply');
    $item = $export['data'][0] ?? [];
    att_check('Replies to meetings and events' === ( $item['group_label'] ?? '' ), 'the replies are exported under their own label');
    $values = array_column( $item['data'] ?? [], 'value', 'name' );
    att_check( 'meeting' === ( $values['Kind'] ?? '' ) && '101' === ( $values['Object Id'] ?? '' ) && 'yes' === ( $values['Answer'] ?? '' ), 'the exported reply has its kind, its meeting and its answer' );
    att_check(true === $erased['items_removed'] && false === $erased['failed'] && true === $erased['done'], 'erasing the member reports the replies removed and nothing failed');
    $left = att_rows( 'meeting', 101 );
    att_check(1 === count( $left ) && 12 === (int) $left[0]->user_id, 'erasing the member removes their reply and leaves the other people\'s');
}

att_finish('Attendance replies');
