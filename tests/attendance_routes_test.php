<?php
/**
 * The three routes of the replies, run through the real controller over the scenario of the rules test: the registration,
 * the one answer for every refusal that must not show what exists, what a member and an organiser see, how waiting is
 * counted, a moved or closed gathering, taking an answer back, a failed database read, and an event published from a meeting.
 *
 * Run with: php tests/attendance_routes_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/attendance-replies-harness.php';

$GLOBALS['att_routes'] = [];

function register_rest_route($namespace, $route, $args, $override = false): bool {
    $GLOBALS['att_routes'][] = ['namespace' => $namespace, 'route' => $route, 'endpoints' => $args];
    return true;
}

function att_controller(): IARF_Attendance_Controller {
    return new IARF_Attendance_Controller();
}

function att_get(string $kind, int $id) {
    return att_controller()->get_gathering(new Attendance_Test_Request(['kind' => $kind, 'id' => $id]));
}

function att_put(string $kind, int $id, string $answer, string $start_at) {
    return att_controller()->put_answer(new Attendance_Test_Request(['kind' => $kind, 'id' => $id, 'answer' => $answer, 'start_at' => $start_at]));
}

function att_delete(string $kind, int $id) {
    return att_controller()->delete_answer(new Attendance_Test_Request(['kind' => $kind, 'id' => $id]));
}

function att_status($result): int {
    return is_wp_error($result) ? (int) $result->get_error_data()['status'] : 200;
}

function att_code($result): string {
    return is_wp_error($result) ? $result->get_error_code() : '';
}

function att_test_registration(): void {
    att_scenario();
    att_controller()->register_routes();
    $routes = array_values(array_filter($GLOBALS['att_routes'], static fn(array $r): bool => '/attendance/(?P<kind>meeting|private_meeting|event)/(?P<id>\d+)' === $r['route']));
    att_check(1 === count($routes) && 'iarf/v1' === $routes[0]['namespace'], 'the replies are one route of the Network namespace');
    $endpoints = $routes[0]['endpoints'] ?? [];
    $methods = array_map(static fn(array $e): string => (string) $e['methods'], $endpoints);
    att_check($methods === ['GET', 'PUT', 'DELETE'], 'the route has three endpoints: read, answer and take back');
    foreach ($endpoints as $endpoint) {
        att_check(is_array($endpoint['permission_callback'] ?? null) && '' !== (string) ($endpoint['iarf_mcp']['summary'] ?? ''), 'each endpoint has a permission callback and an MCP summary');
    }
    $put = $endpoints[1]['args'] ?? [];
    att_check(($put['answer']['enum'] ?? null) === ['yes', 'maybe', 'no'] && true === ($put['answer']['required'] ?? false), 'the answer is one of yes, maybe and no, and required');
    att_check(true === ($put['start_at']['required'] ?? false) && is_array($put['start_at']['validate_callback'] ?? null), 'the start the member saw is required and validated');

    att_check(IARF_Attendance_Controller::is_start('2027-01-15T12:30:00Z') && IARF_Attendance_Controller::is_start('2027-01-15T13:30:00+01:00'), 'a start with Z or an offset is accepted');
    att_check(!IARF_Attendance_Controller::is_start('2027-01-15') && !IARF_Attendance_Controller::is_start('tomorrow') && !IARF_Attendance_Controller::is_start('2027-01-15 12:30:00'), 'a start without a zone or a date is refused');
    att_as(0);
    att_check(!att_controller()->can_use(), 'a signed-out visitor is refused before any check runs (WordPress answers 401)');
    att_as(11);
    att_check(att_controller()->can_use(), 'a signed-in member may use the routes');
    att_as(99);
    att_check(!att_controller()->can_use(), 'a signed-in account that is not approved may not use the routes');
}

/** Every refusal that must not show what exists gives one answer, the same code, status and sentence. */
function att_test_one_refusal_for_hidden_and_missing(): void {
    att_scenario();
    $cases = [
        [11, 'meeting', 999], [16, 'meeting', 101], [11, 'meeting', 103], [11, 'event', 302], [11, 'event', 303],
        [11, 'event', 304], [11, 'event', 305], [11, 'event', 310], [11, 'event', 311], [11, 'private_meeting', 202],
        [16, 'event', 306], [16, 'event', 308], [16, 'meeting', 106], [11, 'event', 999],
    ];
    $start = gmdate('c', ATT_FUTURE);
    $messages = [];
    foreach ($cases as [$user, $kind, $id]) {
        att_as($user);
        foreach ([att_get($kind, $id), att_put($kind, $id, 'yes', $start), att_delete($kind, $id)] as $result) {
            att_check(att_code($result) === 'attendance_not_found' && 404 === att_status($result), "{$kind} {$id} for {$user} is the same not-found answer");
            $messages[] = is_wp_error($result) ? $result->get_error_message() . json_encode($result->get_error_data()) : '';
        }
    }
    att_check(count(array_unique($messages)) === 1, 'every hidden or missing gathering answers with the same sentence and data');
    att_as(11);
    $missing_meeting = att_get('meeting', 999);
    att_check(is_wp_error($missing_meeting) && $missing_meeting->get_error_message() === 'Not found.', 'the sentence says nothing that could tell an unknown from a hidden gathering');
}

function att_test_views(): void {
    att_scenario();
    $start = ATT_FUTURE;
    $iso = gmdate('c', $start);
    att_as(11);
    att_check(att_put('meeting', 101, 'yes', $iso)['answer'] === 'yes', 'a member answers yes for the start shown');
    att_as(12);
    att_put('meeting', 101, 'maybe', $iso);
    att_as(13);
    att_put('meeting', 101, 'no', $iso);

    att_as(11);
    $member = att_get('meeting', 101);
    att_check($member['can_answer'] && 'yes' === $member['answer'] && null === $member['earlier_answer'], 'the member sees their own answer and may change it');
    att_check($member['counts'] === ['yes' => 1, 'maybe' => 1, 'no' => 1], 'everybody who may see the meeting sees the counts');
    att_check(null === $member['people'] && null === $member['waiting'], 'a member who is no organiser gets no names and no waiting number');
    att_check($member['start_at'] === $iso && true === $member['open'], 'the body gives the start as an offset time, and that it is open');

    $cache_before = $GLOBALS['att']['cache_calls'];
    att_as(12);
    $organiser = att_get('meeting', 101);
    att_check($GLOBALS['att']['cache_calls'] === $cache_before + 1, 'the users of the list are primed once, not once for each person');
    att_check(is_array($organiser['people']) && 3 === count($organiser['people']), 'an administrator of the group gets the names of those who answered');
    att_check(
        array_map(static fn(array $p): string => $p['answer'], $organiser['people']) === ['yes', 'maybe', 'no']
        && 'Member 11' === $organiser['people'][0]['name'] && 'https://example.test/avatar/11/48' === $organiser['people'][0]['avatar'],
        'names and pictures come in answer order, from the user records'
    );
    att_check(0 === $organiser['waiting'], 'everybody asked has answered, so nobody is waiting');

    att_as(15);
    $looks_in = att_get('meeting', 101);
    att_check(is_array($looks_in['people']), 'a site administrator who manages the group sees the names as before');

    att_as(16);
    $outsider = att_get('event', 301);
    att_check(is_array($outsider) && null === $outsider['people'] && null === $outsider['waiting'], 'a visitor who may see an open public event gets counts, and no names');
    att_as(900);
    $author = att_get('event', 301);
    att_check(is_array($author['people']) && null === $author['waiting'], 'the author of an event sees who answered, and nobody is counted as waiting');
}

function att_test_waiting(): void {
    att_scenario();
    $start = ATT_FUTURE;
    $iso = gmdate('c', $start);
    att_group_meeting_invite(101, ATT_GROUP, 11);
    att_group_meeting_invite(101, ATT_GROUP, 17);
    att_as(11);
    att_put('meeting', 101, 'yes', $iso);
    att_store_answer('meeting', 101, 17, 'no', $start);
    att_store_answer('meeting', 101, 99, 'yes', $start);
    att_as(12);
    $one = att_get('meeting', 101);
    att_check(2 === $one['waiting'], 'a person asked twice is counted once: asked are 11, 12, 13 and 17, and two have answered');
    att_check(2 === $one['counts']['yes'] && 1 === $one['counts']['no'], 'counts take every answer for this start, also from a person who was not asked');

    att_store_answer('meeting', 101, 12, 'maybe', $start);
    att_store_answer('meeting', 101, 13, 'maybe', $start);
    att_as(12);
    att_check(0 === att_get('meeting', 101)['waiting'], 'when everybody asked has answered, nobody is waiting, and the number does not go below zero');
}

function att_test_earlier_start_counts_nowhere(): void {
    att_scenario();
    $start = ATT_FUTURE;
    att_store_answer('meeting', 101, 11, 'yes', $start - 3600);
    att_as(11);
    $member = att_get('meeting', 101);
    att_check(null === $member['answer'] && 'yes' === $member['earlier_answer'], 'an answer for an earlier start is shown to its author as earlier');
    att_check($member['counts'] === ['yes' => 0, 'maybe' => 0, 'no' => 0], 'an answer for an earlier start is counted nowhere');
    att_as(12);
    $organiser = att_get('meeting', 101);
    att_check([] === $organiser['people'] && 3 === $organiser['waiting'], 'an earlier answer does not show as an answer, and its author is still waiting');
}

function att_test_moved_gathering(): void {
    att_scenario();
    $start = ATT_FUTURE;
    $moved = $start + 3600;
    att_as(11);
    att_put('meeting', 101, 'yes', gmdate('c', $start));
    $GLOBALS['wpdb']->sqlite()->exec_schema("UPDATE wp_iarf_group_meetings SET start_at = '" . att_utc($moved) . "' WHERE id = 101");

    $after = att_get('meeting', 101);
    att_check(null === $after['answer'] && 'yes' === $after['earlier_answer'], 'after a move the answer is shown as one for the earlier time');
    att_check($after['counts'] === ['yes' => 0, 'maybe' => 0, 'no' => 0], 'after a move the old answer counts nowhere');
    att_check($after['start_at'] === gmdate('c', $moved), 'the body gives the new start');

    $refused = att_put('meeting', 101, 'yes', gmdate('c', $start));
    att_check(att_code($refused) === 'attendance_moved' && 409 === att_status($refused), 'an answer for the old start is refused as moved');
    att_check(is_wp_error($refused) && $refused->get_error_data()['start_at'] === gmdate('c', $moved), 'the refusal gives the start that counts now');

    $answered = att_put('meeting', 101, 'maybe', gmdate('c', $moved));
    att_check(is_array($answered) && 'maybe' === $answered['answer'] && null === $answered['earlier_answer'], 'an answer for the new start counts');

    att_as(11);
    $same_moment = att_put('meeting', 101, 'no', att_utc_offset($moved, '+01:00'));
    att_check(is_array($same_moment) && 'no' === $same_moment['answer'], 'the start is compared as a moment, so the same time with another offset is accepted');
}

function att_utc_offset(int $ts, string $offset): string {
    $zone = new DateTimeZone($offset);
    return (new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format('c');
}

function att_test_refusals_by_state(): void {
    att_scenario();
    $start = ATT_FUTURE;
    $iso = gmdate('c', $start);
    att_as(15);
    $not_asked = att_put('meeting', 101, 'yes', $iso);
    att_check(att_code($not_asked) === 'attendance_not_asked' && 403 === att_status($not_asked), 'a site administrator who only looks in may not answer');
    att_check(null === IARF_Attendance_Reply_Store::own('meeting', 101, 15), 'a refused answer is not stored');

    att_as(21);
    $owner = att_put('private_meeting', 201, 'yes', $iso);
    att_check(att_code($owner) === 'attendance_not_asked' && 403 === att_status($owner), 'the owner of a private meeting is the host and may not answer it');
    att_check(is_array(att_get('private_meeting', 201)['people']), 'the owner still reads the replies, with the names of those who answered');

    att_as(22);
    $invited = att_put('private_meeting', 201, 'maybe', $iso);
    att_check(is_array($invited) && 'maybe' === $invited['answer'] && true === $invited['can_answer'], 'an invited person answers a private meeting');

    att_as(11);
    $closed = att_put('meeting', 104, 'yes', gmdate('c', $start));
    att_check(att_code($closed) === 'attendance_closed' && 409 === att_status($closed), 'a cancelled meeting takes no answer');
    $closed_read = att_get('meeting', 104);
    att_check(is_array($closed_read) && false === $closed_read['open'] && false === $closed_read['can_answer'], 'a cancelled meeting is still read, as closed');
    $started = att_put('meeting', 105, 'yes', gmdate('c', ATT_PAST));
    att_check(att_code($started) === 'attendance_closed' && 409 === att_status($started), 'a meeting that has started takes no answer');
    att_check(att_code(att_delete('meeting', 105)) === 'attendance_closed', 'an answer to a meeting that has started is not taken back either');
}

function att_test_take_back(): void {
    att_scenario();
    $start = ATT_FUTURE;
    $iso = gmdate('c', $start);
    att_as(11);
    att_put('meeting', 101, 'yes', $iso);
    $taken = att_delete('meeting', 101);
    att_check(is_array($taken) && null === $taken['answer'] && $taken['counts']['yes'] === 0, 'taking an answer back leaves no answer');
    att_check(null === IARF_Attendance_Reply_Store::own('meeting', 101, 11), 'the row is gone');
    $nothing = att_delete('meeting', 101);
    att_check(is_array($nothing), 'taking back what is not there is fine');

    att_store_answer('meeting', 101, 11, 'maybe', $start - 3600);
    att_delete('meeting', 101);
    att_check(null === IARF_Attendance_Reply_Store::own('meeting', 101, 11), 'taking back also removes an answer for an earlier start');
}

function att_test_database_failure(): void {
    att_scenario();
    $start = gmdate('c', ATT_FUTURE);
    att_as(11);
    $GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_attendance_replies RENAME TO wp_iarf_attendance_replies_moved');
    $read = att_get('meeting', 101);
    att_check(att_status($read) === 503 && 'attendance_unavailable' === att_code($read), 'a failed read is a server error, never an empty answer');
    att_check(!is_array($read), 'a failed read gives no body at all');
    att_check(att_status(att_put('meeting', 101, 'yes', $start)) === 503, 'a failed write is a server error');
    att_check(att_status(att_delete('meeting', 101)) === 503, 'a failed take-back is a server error');
    $GLOBALS['wpdb']->query('ALTER TABLE wp_iarf_attendance_replies_moved RENAME TO wp_iarf_attendance_replies');
    att_check(is_array(att_get('meeting', 101)), 'the replies read again once the table is back');
}

function att_test_event_published_from_meeting(): void {
    att_scenario();
    $start = ATT_FUTURE;
    att_as(11);
    $read = att_get('event', 306);
    att_check(is_array($read) && 'event' === $read['kind'] && 306 === $read['id'], 'an event of a meeting answers with the event it was asked for');
    att_check(true === $read['can_answer'], 'an event of a meeting is answered like its meeting');
    $put = att_put('event', 306, 'no', gmdate('c', $start));
    att_check(is_array($put) && 'no' === $put['answer'] && 1 === $put['counts']['no'], 'an answer to the event is the meeting\'s answer, counted for the meeting');
    att_check(count(att_rows('meeting', 101)) === 1 && 0 === count(att_rows('event', 306)), 'the answer is stored against the meeting, and not against the event');
    att_as(16);
    att_check(att_code(att_get('event', 306)) === 'attendance_not_found', 'somebody who may see the event but not the meeting gets no replies');
}

function att_test_own_event(): void {
    att_scenario();
    $start = gmdate('c', ATT_FUTURE);
    att_as(16);
    $put = att_put('event', 301, 'maybe', $start);
    att_check(is_array($put) && 'maybe' === $put['answer'], 'an approved member answers an event that is open to them');
    att_check(1 === count(att_rows('event', 301)) && 0 === count(att_rows('meeting', 101)), 'the answer belongs to the event, not to a meeting');
    att_as(900);
    $author = att_get('event', 301);
    att_check(is_array($author['people']) && 'Member 16' === $author['people'][0]['name'], 'the author of an event sees who answered, by name');
    att_as(11);
    $member = att_get('event', 301);
    att_check(null === $member['people'] && null === $member['waiting'], 'another member sees the counts of an event but not its names');
}

/** A person an event no longer asks is counted nowhere, and their name reaches nobody, whatever they answered before. */
function att_test_people_no_longer_asked(): void {
    $iso = gmdate('c', ATT_FUTURE);
    $sqlite = static fn() => $GLOBALS['wpdb']->sqlite();
    $empty = ['yes' => 0, 'maybe' => 0, 'no' => 0];

    att_scenario();
    array_push($GLOBALS['att']['approved'], 31, 32);
    att_join(30, 31, ['is_mod' => 1]);
    att_join(30, 32);
    att_as(11);
    att_check('yes' === att_put('event', 308, 'yes', $iso)['answer'], 'a member answers an event of their group');
    $sqlite()->exec_schema('UPDATE wp_iarf_cal_events SET working_group_id = 30 WHERE id = 308');
    att_as(31);
    $after = att_get('event', 308);
    att_check([] === $after['people'] && $empty === $after['counts'], 'an event that moved to another group shows its organisers nobody of the first group');
    att_check(null === $after['waiting'], 'and no number of people waiting is given for an event');
    att_as(32);
    att_check($empty === att_get('event', 308)['counts'], 'nor does a member of the other group see them in the numbers');
    att_put('event', 308, 'maybe', $iso);
    att_as(31);
    att_check([32] === array_column(att_get('event', 308)['people'], 'user_id'), 'the people of the present group are shown');

    att_scenario();
    att_as(22);
    att_put('event', 309, 'yes', $iso);
    att_as(900);
    att_put('event', 309, 'no', $iso);
    att_check(2 === count(att_get('event', 309)['people']), 'the author of an event for chosen people sees who of them answered, and may answer too');
    $sqlite()->exec_schema("UPDATE wp_iarf_cal_events SET allowed_users = '23' WHERE id = 309");
    $narrowed = att_get('event', 309);
    att_check([900] === array_column($narrowed['people'], 'user_id') && 0 === $narrowed['counts']['yes'], 'a person taken off the list is no longer shown or counted');

    att_scenario();
    att_as(16);
    att_put('event', 301, 'yes', $iso);
    $GLOBALS['att']['approved'] = array_diff($GLOBALS['att']['approved'], [16]);
    att_as(900);
    att_check([] === att_get('event', 301)['people'], 'nor is an account that is no longer approved');
}

att_test_registration();
att_test_one_refusal_for_hidden_and_missing();
att_test_views();
att_test_waiting();
att_test_earlier_start_counts_nowhere();
att_test_moved_gathering();
att_test_refusals_by_state();
att_test_take_back();
att_test_database_failure();
att_test_event_published_from_meeting();
att_test_own_event();
att_test_people_no_longer_asked();

att_finish('Attendance routes');
