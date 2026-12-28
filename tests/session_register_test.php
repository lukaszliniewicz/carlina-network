<?php
/**
 * Attendance registers of course sessions, on the real SQL over SQLite: the list and the detail, every refusal, the three
 * states of a mark, minutes, totals, the open window, the people a register lists, the completion job and the learning
 * record. The routes and the role matrix are in tests/session_register_routes_test.php.
 *
 * Run from the repository root: php tests/session_register_test.php
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/session-register-harness.php';

$db = static fn(): Session_Register_Test_Wpdb => $GLOBALS['wpdb'];

// Listing and detail. The instructor (3) reads; the plan has five sessions and seven people on the list.
sr_scenario();
$list = sr_service()->list_registers(100, 3);
sr_check(!is_wp_error($list), 'the instructor may list the registers');
sr_check(true === $list['published'] && 7 === $list['people'] && 0 === $list['typed_minutes'], 'the list counts the published course, its seven people and no typed minutes');
sr_check(false === $list['counts_for_completion'], 'an informational course does not count attendance');
$by_id = array();
foreach ($list['sessions'] as $row) {
    $by_id[$row['session_id']] = $row;
}
sr_check(array(1200, 1001, 1002, 1101, 1102) === array_column($list['sessions'], 'session_id'), 'sessions come in start order, the parent container left out');
sr_check('Introduction' === $by_id[1001]['title'] && 'Case study' === $by_id[1002]['title'], 'a single session keeps its own title');
sr_check('Weekly clinic' === $by_id[1101]['title'] && 'Weekly clinic' === $by_id[1102]['title'], 'a repeated session takes the series title, as the reminders do');
sr_check(90 === $by_id[1001]['minutes'] && 60 === $by_id[1002]['minutes'], 'planned minutes come from the plan, and a missing length is 60');
sr_check(1440 === $by_id[1102]['minutes'] && 45 === $by_id[1101]['minutes'], 'planned minutes are capped at 1440');
sr_check('2030-01-10T18:00:00Z' === $by_id[1001]['start'] && '2030-01-10T17:00:00Z' === $by_id[1001]['opens_at'], 'start and opening time are ISO UTC, the register opening an hour before');
sr_check(true === $by_id[1200]['open'] && false === $by_id[1001]['open'], 'a past session is open, a session in an hour or more is not');
sr_check(false === $by_id[1001]['taken'] && 0 === $by_id[1001]['marked'] && null === $by_id[1001]['updated_at'], 'a session with no register is not taken and has no update time');

$detail = sr_service()->get_register(100, 1001, 3);
sr_check(!is_wp_error($detail), 'the instructor may read one session');
sr_check(0 === $detail['revision'] && null === $detail['taken_by'] && null === $detail['updated_by'], 'a session never saved has revision 0 and no takers');
sr_check(true === $detail['complete'], 'a register of under 1000 people is complete');
sr_check(array(11, 12, 13, 14, 15, 16, 19) === array_column($detail['people'], 'user_id'), 'the list holds the learners enrolled now, not the manager or active staff');
sr_check(array('Alice Learner', 'Bob Learner', 'Carla Learner', 'Dan Learner', 'Eve Learner', 'Farid Learner', 'Ines Late') === array_column($detail['people'], 'name'), 'the people are in display-name order');
foreach (array(11 => 'Zoe', 12 => 'anna', 13 => 'Ágnes', 14 => 'Łucja', 15 => 'Marta', 16 => 'bea', 19 => 'Carl') as $id => $name) {
    $db()->update('wp_users', array('display_name' => $name), array('ID' => $id));
}
sr_check(array('Ágnes', 'anna', 'bea', 'Carl', 'Łucja', 'Marta', 'Zoe') === array_column(sr_service()->get_register(100, 1001, 3)['people'], 'name'), 'neither a small letter nor an accent moves a name to the end');
$joined = array_column($detail['people'], 'joined_later', 'user_id');
sr_check(true === $joined[19] && false === $joined[11], 'a learner who enrolled after the session started is marked joined later');
sr_check(array_values(array_unique(array_column($detail['people'], 'left'))) === array(false), 'every learner on the list is current');

// Who may take a register, at the service: the controller checks it too, so the service must refuse on its own.
foreach (array(array(1, true), array(2, true), array(3, true), array(4, true), array(5, true), array(6, false), array(11, false), array(99, false)) as $case) {
    [$actor, $allowed] = $case;
    $result = sr_service()->list_registers(100, $actor);
    sr_check($allowed === !is_wp_error($result), "actor {$actor} may " . ($allowed ? '' : 'not ') . 'take a register');
    if (!$allowed) {
        sr_check('register_forbidden' === sr_error_code($result) && 403 === sr_error_status($result), "actor {$actor} is refused with 403 register_forbidden");
    }
}

// Errors, each code once. A refused save stores nothing.
sr_scenario();
$r = sr_service()->list_registers(999, 3);
sr_check('course_not_found' === sr_error_code($r) && 404 === sr_error_status($r), 'an unknown course is 404 course_not_found');

$GLOBALS['sr']['options']['iarf_lms_learning_rollups_enabled'] = '0';
$r = sr_service()->list_registers(100, 3);
sr_check('learning_rollups_disabled' === sr_error_code($r) && 503 === sr_error_status($r), 'learning analytics switched off is 503 learning_rollups_disabled');
$GLOBALS['sr']['options']['iarf_lms_learning_rollups_enabled'] = '1';

$r = sr_service()->get_register(100, 9999, 3);
sr_check('session_not_found' === sr_error_code($r) && 404 === sr_error_status($r), 'a session the plan does not hold and no register has is 404 session_not_found');
$r = sr_service()->delete_register(100, 9999, array('revision' => 0), 3);
sr_check('session_not_found' === sr_error_code($r) && 404 === sr_error_status($r), 'deleting the register of a session that has none is 404 session_not_found');

sr_set_now('2030-01-10 17:00:00');
$before = sr_fingerprint();
$r = sr_service()->save_register(100, 1001, array('marks' => array(sr_mark_input(11, true))), 3);
sr_check('rest_invalid_param' === sr_error_code($r) && 400 === sr_error_status($r), 'a save with no revision is refused with 400');
$r = sr_service()->save_register(100, 1001, array('revision' => -1, 'marks' => array(sr_mark_input(11, true))), 3);
sr_check('rest_invalid_param' === sr_error_code($r), 'a negative revision is refused');
$r = sr_service()->save_register(100, 1001, array('revision' => 'soon', 'marks' => array(sr_mark_input(11, true))), 3);
sr_check('rest_invalid_param' === sr_error_code($r), 'a revision that is not a whole number is refused');
sr_check($before === sr_fingerprint(), 'refused saves for a revision store nothing');

$bad_marks = array(
    'no marks'           => array(),
    'too many marks'     => array_fill(0, 1001, sr_mark_input(11, true)),
    'a mark not an object' => array('11'),
    'no user id'         => array(array('present' => true, 'minutes' => null)),
    'no present'         => array(array('user_id' => 11, 'minutes' => null)),
    'present as text'    => array(array('user_id' => 11, 'present' => 'yes', 'minutes' => null)),
    'minutes as text'    => array(array('user_id' => 11, 'present' => true, 'minutes' => 'long')),
    'zero minutes'       => array(array('user_id' => 11, 'present' => true, 'minutes' => 0)),
    'minutes over a day' => array(array('user_id' => 11, 'present' => true, 'minutes' => 1441)),
);
foreach ($bad_marks as $label => $marks) {
    $before = sr_fingerprint();
    $r = sr_service()->save_register(100, 1001, array('revision' => 0, 'marks' => $marks), 3);
    sr_check('rest_invalid_param' === sr_error_code($r) && 400 === sr_error_status($r), "a mark list with {$label} is refused with 400");
    sr_check($before === sr_fingerprint(), "a mark list with {$label} stores nothing");
}

$before = sr_fingerprint();
$r = sr_save(1001, 0, array(sr_mark_input(11, true), sr_mark_input(11, false)));
sr_check('register_duplicate_person' === sr_error_code($r) && 400 === sr_error_status($r), 'a person named twice is refused with 400');
sr_check($before === sr_fingerprint(), 'a duplicate person stores nothing');

$r = sr_save(1001, 4, array(sr_mark_input(11, true)));
sr_check('register_changed' === sr_error_code($r) && 409 === sr_error_status($r), 'a revision that is not the current one is 409 register_changed');
sr_check($before === sr_fingerprint(), 'a stale revision stores nothing');

foreach (array(
    'the manager' => 2,
    'an active assistant' => 4,
    'an outsider' => 99,
    'a learner who left' => 18,
) as $who => $user_id) {
    $before = sr_fingerprint();
    $r = sr_save(1001, 0, array(sr_mark_input($user_id, true)));
    sr_check('register_unknown_person' === sr_error_code($r) && 400 === sr_error_status($r), "{$who} is not on the list and is refused with 400");
    sr_check($before === sr_fingerprint(), "naming {$who} stores nothing");
}

sr_set_now('2030-01-10 16:59:59');
$before = sr_fingerprint();
$r = sr_save(1001, 0, array(sr_mark_input(11, true)));
sr_check('register_not_open' === sr_error_code($r) && 409 === sr_error_status($r), 'one second before the opening time the register is 409 register_not_open');
sr_check($before === sr_fingerprint(), 'a register not yet open stores nothing');
sr_set_now('2030-01-10 17:00:00');
sr_check(!is_wp_error(sr_save(1001, 0, array(sr_mark_input(11, true)))), 'at the opening time the register accepts marks');

// A save with a missing table fails after its writes began. Nothing is stored.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$db()->query('DROP TABLE wp_iarf_lms_participant_rollups');
$r = sr_save(1001, 0, array(sr_mark_input(11, true)));
sr_check('session_register_save_failed' === sr_error_code($r) && 500 === sr_error_status($r), 'a save the database cannot finish is 500 and says so');
sr_check(null === sr_register(1001) && 0 === (int) $db()->get_var('SELECT COUNT(*) FROM wp_iarf_lms_register_marks'), 'a save that failed stores no register and no marks');
sr_check(0 === (int) $db()->get_var('SELECT COUNT(*) FROM wp_iarf_lms_learning_audit_events'), 'a save that failed records no audit line');

// Three states, minutes and totals.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$saved = sr_save(1001, 0, array(
    sr_mark_input(11, true),        // present, planned minutes
    sr_mark_input(12, true, 45),    // present, typed minutes
    sr_mark_input(13, false),       // absent
    sr_mark_input(15, true),        // present, a learner who completed
    sr_mark_input(16, false, 500),  // absent: the minutes are ignored
    sr_mark_input(19, true),        // present, joined later
));
sr_check(!is_wp_error($saved), 'the instructor saves a register from the planned state');
$first_revision = $saved['revision'];
sr_check(strtotime('2030-01-10 17:00:00 UTC') === $first_revision && 'Instructor Person' === $saved['taken_by'] && 'Instructor Person' === $saved['updated_by'], 'the first save takes the time as its revision, taken and last changed by the instructor');
sr_check(4 === $saved['session']['present'] && 6 === $saved['session']['marked'], 'the session counts four present of six marked');
$states = array_column($saved['people'], 'present', 'user_id');
sr_check(true === $states[11] && true === $states[12] && false === $states[13] && null === $states[14] && true === $states[15] && false === $states[16] && true === $states[19], 'present, absent and no mark are three different states');
$minutes = array_column($saved['people'], 'minutes', 'user_id');
sr_check(90 === $minutes[11] && 45 === $minutes[12] && 0 === $minutes[13] && 90 === $minutes[15] && 0 === $minutes[16] && 90 === $minutes[19], 'planned minutes fill a present person with no number; absent people count nothing');
sr_check(array('present' => false, 'minutes' => 0) === sr_mark(1001, 16), 'the minutes of an absent person are stored as 0');
sr_check(90 === (int) sr_register(1001)['planned_minutes'] && 'Introduction' === sr_register(1001)['title'], 'the register keeps the planned length and the title it had');

$totals = IARF_LMS_Session_Register_Store::mark_totals(100, 11);
sr_check(array('marks' => 1, 'sessions' => 1, 'present' => 1, 'minutes' => 90) === $totals, 'the total of one learner is the minutes of her present marks');
sr_check(90 === sr_rollup_minutes(11) && 45 === sr_rollup_minutes(12) && 0 === sr_rollup_minutes(16), 'the participant rollups carry those totals');
sr_check(null === sr_rollup_minutes(14), 'a learner the save did not touch has no rollup written');

// Correction: a changed mark is rewritten.
$corrected = sr_save(1001, $first_revision, array(sr_mark_input(12, true, 60), sr_mark_input(13, true)));
sr_check(!is_wp_error($corrected) && $first_revision + 1 === $corrected['revision'], 'a correction saves as the next revision');
sr_check(60 === sr_mark(1001, 12)['minutes'] && 90 === sr_mark(1001, 13)['minutes'], 'a corrected mark takes the new minutes, and a present person with no number takes the plan');
sr_check(5 === $corrected['session']['present'] && 6 === $corrected['session']['marked'], 'the counts follow the correction');
sr_check(60 === sr_rollup_minutes(12) && 90 === sr_rollup_minutes(13), 'the corrected totals reach the rollups');

// Removing one mark takes it away and brings that person's total back to zero.
$removed = sr_save(1001, $first_revision + 1, array(sr_mark_input(12, null)));
sr_check(!is_wp_error($removed) && $first_revision + 2 === $removed['revision'] && 4 === $removed['session']['present'] && 5 === $removed['session']['marked'], 'removing one mark leaves the others and moves the revision on');
sr_check(null === sr_mark(1001, 12) && 0 === sr_rollup_minutes(12), 'a removed mark leaves no mark and a total of zero');
sr_check(array('marks' => 0, 'sessions' => 0, 'present' => 0, 'minutes' => 0) === IARF_LMS_Session_Register_Store::mark_totals(100, 12), 'the removed learner has no marks left in the course');

// Two saves made from the same revision: the second is refused and stores nothing.
$first = sr_save(1001, $first_revision + 2, array(sr_mark_input(16, true, 20)));
sr_check(!is_wp_error($first) && $first_revision + 3 === $first['revision'], 'the first of two saves from one revision is stored');
$between = sr_fingerprint();
$second = sr_save(1001, $first_revision + 2, array(sr_mark_input(12, true, 30)));
sr_check('register_changed' === sr_error_code($second) && 409 === sr_error_status($second), 'the second save from that revision is refused as changed');
sr_check($between === sr_fingerprint(), 'the refused second save leaves the first one alone');

// Deleting a register with the wrong revision does nothing; with the right one it removes every mark and its totals.
$wrong = sr_service()->delete_register(100, 1001, array('revision' => $first_revision + 1), 3);
sr_check('register_changed' === sr_error_code($wrong) && 409 === sr_error_status($wrong) && null !== sr_register(1001), 'deleting with a stale revision is 409 and removes nothing');
$gone = sr_service()->delete_register(100, 1001, array('revision' => $first_revision + 3), 3);
sr_check(!is_wp_error($gone) && 0 === $gone['revision'] && false === $gone['session']['taken'] && 0 === $gone['session']['marked'], 'deleting answers the session as a register never saved');
sr_check(null === sr_register(1001) && 0 === (int) $db()->get_var('SELECT COUNT(*) FROM wp_iarf_lms_register_marks'), 'the register and its marks are gone');
sr_check(0 === sr_rollup_minutes(11) && 0 === sr_rollup_minutes(15) && 0 === sr_rollup_minutes(19), 'the totals of everyone it named are worked out again');
sr_check(1 === (int) $db()->get_var("SELECT COUNT(*) FROM wp_iarf_lms_learning_audit_events WHERE event_type = 'session_register_deleted'"), 'the deletion leaves one audit line');
sr_check(array('1001') === array_map('strval', $db()->get_col("SELECT DISTINCT target_id FROM wp_iarf_lms_learning_audit_events WHERE target_type = 'session_register'")), 'the audit names the session, which outlives its register');

// Withdrawal and re-enrolment: a mark stays with the person, and the total does not double or drop.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
// Learner 17 is withdrawn in the scenario, so she is made active to be marked, then withdrawn with her mark.
$db()->query("UPDATE wp_iarf_lms_enrollment SET status = 'active' WHERE user_id = 17");
$setup = sr_save(1001, 0, array(sr_mark_input(11, true), sr_mark_input(17, true, 60)));
sr_check(!is_wp_error($setup), 'the register is saved with two learners who have marks');
$db()->query("UPDATE wp_iarf_lms_enrollment SET status = 'withdrawn' WHERE user_id IN (11, 17)");
sr_check(90 === IARF_LMS_Session_Register_Store::mark_totals(100, 11)['minutes'] && 90 === sr_rollup_minutes(11), 'a learner who withdrew keeps her present minutes');
$left = array_column(sr_service()->get_register(100, 1001, 3)['people'], 'left', 'user_id');
sr_check(true === $left[11] && true === $left[17], 'withdrawn learners who have marks stay on the list, marked as having left');
$db()->query("UPDATE wp_iarf_lms_enrollment SET status = 'active' WHERE user_id = 11");
sr_check(90 === IARF_LMS_Session_Register_Store::mark_totals(100, 11)['minutes'] && 90 === sr_rollup_minutes(11), 're-enrolling her leaves the total where it was');
$left = array_column(sr_service()->get_register(100, 1001, 3)['people'], 'left', 'user_id');
sr_check(false === $left[11], 're-enrolled, she is no longer marked as having left');

// A learner who left with no mark is not on the list at all.
$db()->query("UPDATE wp_iarf_lms_enrollment SET status = 'withdrawn' WHERE user_id = 12");
sr_check(!in_array(12, array_column(sr_service()->get_register(100, 1001, 3)['people'], 'user_id'), true), 'a learner who left with no mark is not on the list');

// A typed number stands while a learner has no marks, and is refused once a register holds one.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
$completion = new IARF_LMS_Completion_Rule_Service();
$typed_result = $completion->update_participant_evidence(100, 14, array('attendance_minutes' => 120, 'reason' => 'Typed from the sheet'), 1);
sr_check(!is_wp_error($typed_result), 'a typed number is kept for a learner with no marks');
sr_check(120 === sr_rollup_minutes(14), 'the typed number is stored on the rollup');
sr_check(1 === (int) sr_service()->list_registers(100, 3)['typed_minutes'], 'the list counts the one learner with a typed number');
sr_save(1001, 0, array(sr_mark_input(15, true)));
sr_check(120 === sr_rollup_minutes(14), 'a save that does not name the learner leaves her typed number alone');

$before = sr_fingerprint();
$refused = $completion->update_participant_evidence(100, 15, array('attendance_minutes' => 120, 'reason' => 'Changing the register figure'), 1);
sr_check('attendance_from_register' === sr_error_code($refused) && 409 === sr_error_status($refused), 'a typed number that differs from a learner\'s register total is 409 attendance_from_register');
sr_check($before === sr_fingerprint(), 'the refused number stores nothing, not even the approval it came with');
$same = $completion->update_participant_evidence(100, 15, array('attendance_minutes' => 90, 'reason' => 'Matches the register'), 1);
sr_check(!is_wp_error($same) && 90 === sr_rollup_minutes(15), 'the register total itself is accepted');

// The typed number comes back when a register taken by mistake is deleted, whatever was saved in between.
sr_scenario();
sr_set_now('2030-01-10 18:00:00');
$completion->update_participant_evidence(100, 14, array('attendance_minutes' => 600, 'reason' => 'Typed from the sheet'), 1);
sr_check(1 === sr_service()->get_register(100, 1001, 3)['typed_minutes'], 'a register says how many people a save would take over from a typed number');
$first = sr_save(1001, 0, array(sr_mark_input(14, false)));
sr_check(0 === sr_rollup_minutes(14) && 0 === $first['typed_minutes'], 'a first mark takes the place of the typed number');
sr_save(1001, sr_revision(1001), array(sr_mark_input(14, true)));
sr_save(1200, 0, array(sr_mark_input(14, true)));
sr_service()->delete_register(100, 1001, array('revision' => sr_revision(1001)), 3);
sr_check((int) sr_register(1200)['planned_minutes'] === sr_rollup_minutes(14), 'while one register still names her, the registers count');
sr_service()->delete_register(100, 1200, array('revision' => sr_revision(1200)), 3);
sr_check(600 === sr_rollup_minutes(14), 'with her last mark gone the typed number is back');
sr_save(1001, 0, array(sr_mark_input(14, true)));
sr_save(1001, sr_revision(1001), array(sr_mark_input(14, null)));
sr_check(600 === sr_rollup_minutes(14), 'and so it is when a single mark is taken away');

// A register deleted and taken again is not the one somebody still has open.
sr_scenario();
sr_set_now('2030-01-10 18:00:00');
$open = sr_save(1001, 0, array(sr_mark_input(11, true)))['revision'];
sr_service()->delete_register(100, 1001, array('revision' => $open), 3);
sr_set_now('2030-01-10 18:05:00');
sr_save(1001, 0, array(sr_mark_input(12, true)));
$before = sr_fingerprint();
sr_check('register_changed' === sr_error_code(sr_save(1001, $open, array(sr_mark_input(11, true)))) && $before === sr_fingerprint(), 'a save made from the deleted register is refused');

// A session split into dates, or deleted and added again, has a new id: its register goes with it.
sr_scenario();
sr_set_now('2030-01-10 18:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
$db()->query("UPDATE wp_iarf_lms_registers SET session_id = 900 WHERE session_id = 1001");
$rows = array_column(sr_service()->list_registers(100, 3)['sessions'], null, 'session_id');
sr_check(!isset($rows[900]) && true === $rows[1001]['taken'] && true === $rows[1001]['in_plan'] && 1 === $rows[1001]['present'], 'the list shows the register once, under the session that is in the plan');
$found = sr_service()->get_register(100, 1001, 3);
sr_check(sr_revision(900) === $found['revision'], 'the session opens with that register');
sr_check('register_changed' === sr_error_code(sr_save(1001, 0, array(sr_mark_input(11, true)))), 'and it cannot be taken a second time');
sr_check(!is_wp_error(sr_save(1001, $found['revision'], array(sr_mark_input(12, true)))) && null === sr_register(900) && null !== sr_register(1001), 'a save gives the register the new id');
sr_check(90 === sr_rollup_minutes(11), 'the minutes count once');
$db()->query("UPDATE wp_iarf_lms_registers SET session_id = 900 WHERE session_id = 1001");
sr_check(false === sr_service()->delete_register(100, 1001, array('revision' => sr_revision(900)), 3)['session']['taken'] && null === sr_register(900), 'a deletion finds it too');
// The dates 1101 and 1102 belong to session 1100, whose register was taken under a title it no longer has.
$series = $db()->get_var("SELECT payload FROM wp_iarf_lms_course_revisions WHERE course_id = 100");
$parent = (int) array_column(json_decode($series, true)['syllabus'], 'parent_id', 'id')[1101];
$start = gmdate('Y-m-d H:i:s', strtotime(array_column(sr_service()->list_registers(100, 3)['sessions'], 'start', 'session_id')[1101]));
sr_save(1001, 0, array(sr_mark_input(11, true)));
$db()->update('wp_iarf_lms_registers', array('session_id' => $parent, 'title' => 'Its first title', 'session_start' => $start), array('session_id' => 1001));
$rows = array_column(sr_service()->list_registers(100, 3)['sessions'], null, 'session_id');
sr_check(!isset($rows[$parent]) && true === $rows[1101]['taken'] && false === $rows[1102]['taken'], 'a session split into dates keeps its register on the date it was taken for, whatever its title was');
$db()->query('DELETE FROM wp_iarf_lms_register_marks');
$db()->query('DELETE FROM wp_iarf_lms_registers');
foreach (array('title' => 'Another evening', 'session_start' => '2030-01-10 19:00:00') as $column => $value) {
    sr_save(1001, 0, array(sr_mark_input(11, true)));
    $db()->update('wp_iarf_lms_registers', array('session_id' => 900, $column => $value), array('session_id' => 1001));
    sr_check(false === sr_service()->get_register(100, 1001, 3)['session']['taken'], "a register with another {$column} stays its own");
    $db()->query('DELETE FROM wp_iarf_lms_register_marks');
    $db()->query('DELETE FROM wp_iarf_lms_registers');
}

// A session the plan no longer holds keeps what its register stored.
sr_scenario();
sr_insert('wp_iarf_lms_registers', array(
    'course_id' => 100, 'session_id' => 7777, 'title' => 'Retired session', 'session_start' => '2030-02-07 18:00:00',
    'planned_minutes' => 75, 'revision' => 1, 'taken_by' => 3, 'updated_by' => 3,
    'created_at' => '2030-01-01 00:00:00', 'updated_at' => '2030-01-01 00:00:00',
));
$retired_id = (int) $db()->get_var('SELECT id FROM wp_iarf_lms_registers WHERE session_id = 7777');
sr_insert('wp_iarf_lms_register_marks', array(
    'register_id' => $retired_id, 'course_id' => 100, 'user_id' => 11, 'present' => 1, 'minutes' => 75, 'updated_at' => '2030-01-01 00:00:00',
));
sr_set_now('2030-01-10 16:30:00');
$retired = null;
foreach (sr_service()->list_registers(100, 3)['sessions'] as $row) {
    if (7777 === $row['session_id']) $retired = $row;
}
sr_check(null !== $retired && false === $retired['in_plan'] && 'Retired session' === $retired['title'], 'a session the plan no longer holds stays in the list under its stored title');
sr_check('2030-02-07T18:00:00Z' === $retired['start'] && 75 === $retired['minutes'] && 1 === $retired['present'], 'the stored start, minutes and present count are kept');
$retired_detail = sr_service()->get_register(100, 7777, 3);
sr_check(!is_wp_error($retired_detail) && true === in_array(11, array_column($retired_detail['people'], 'user_id'), true), 'a retired session opens with the learners it names');
$not_yet = sr_save(7777, 1, array(sr_mark_input(12, true)));
sr_check('register_not_open' === sr_error_code($not_yet), 'a retired session opens from one hour before its stored start');
sr_set_now('2030-02-07 17:30:00');
$kept = sr_save(7777, 1, array(sr_mark_input(12, true)));
sr_check(!is_wp_error($kept) && 2 === $kept['revision'] && 'Retired session' === sr_register(7777)['title'], 'a save to a retired session keeps its stored title and start');
sr_check(array('session' => null) === sr_service()->delete_register(100, 7777, array('revision' => 2), 3), 'deleting a retired session answers with a null session');

// The learning record shows a learner's own marks by start, and nothing for someone with none.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true), sr_mark_input(12, false)));
sr_check(array(array(
    'session_id' => 1001, 'title' => 'Introduction', 'start' => '2030-01-10T18:00:00Z', 'present' => true, 'minutes' => 90,
)) === sr_service()->learner_attendance(100, 11), 'the learning record of a present learner lists her session by start');
sr_check(array() === sr_service()->learner_attendance(100, 14), 'a learner with no marks has an empty learning record');
sr_check(false === IARF_LMS_Session_Register_Store::attendance_of_user(100, 12)[0]['present'], 'an absent mark is listed as absent');

// The completion job starts only when the course is pass/fail and its rules ask for attendance.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
sr_check(array() === $GLOBALS['sr']['scheduled'], 'an informational course does not start the completion job');

sr_scenario(array('profile' => array('progress_mode' => 'pass_fail'), 'completion_rule_set' => array('id' => 0, 'rules' => array('version' => 1, 'operator' => 'all', 'rules' => array()))));
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
sr_check(array() === $GLOBALS['sr']['scheduled'], 'a pass/fail course without an attendance rule does not start the completion job');

$attendance_rule = array('id' => 0, 'rules' => array('version' => 1, 'operator' => 'all', 'rules' => array(
    array('type' => 'attendance_minutes', 'minutes' => 60),
)));
sr_scenario(array('profile' => array('progress_mode' => 'pass_fail'), 'completion_rule_set' => $attendance_rule));
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
sr_save(1001, sr_revision(1001), array(sr_mark_input(12, true)));
sr_check(array(array('iarf_lms_recalculate_course_completion', array(100, 0))) === $GLOBALS['sr']['scheduled'], 'a pass/fail course with an attendance rule starts the job once, however many saves follow');

// The job completes a learner with enough minutes, and takes that back, share and all, when a correction leaves too few.
sr_scenario(array('profile' => array('progress_mode' => 'pass_fail'), 'completion_rule_set' => array('id' => 0, 'rules' => array('version' => 1, 'operator' => 'all', 'rules' => array(
    array('type' => 'attendance_minutes', 'minimum_minutes' => 60),
)))));
$GLOBALS['sr']['options']['iarf_lms_completion_engine_enabled'] = '1';
sr_set_now('2030-01-10 17:00:00');
foreach (array(array(true, 'completed', 100.0), array(false, 'not_started', 0.0)) as $step) {
    sr_save(1001, sr_revision(1001), array(sr_mark_input(11, $step[0])));
    IARF_LMS_Completion_Rule_Service::recalculate_course_batch(100);
    $row = $db()->get_row('SELECT completion_status, progress_percent FROM wp_iarf_lms_participant_rollups WHERE enrollment_id = ' . sr_enrollment_id(11), ARRAY_A);
    sr_check($step[1] === $row['completion_status'] && $step[2] === (float) $row['progress_percent'], "after the job she is {$step[1]} at {$step[2]} per cent");
}

// Completion is worked out for published courses alone, so a register of another one neither asks for it nor says so.
foreach (array('draft', 'archived') as $status) {
    sr_scenario(array('profile' => array('progress_mode' => 'pass_fail'), 'completion_rule_set' => $attendance_rule));
    sr_set_now('2030-01-10 17:00:00');
    $db()->update('wp_iarf_lms_courses', array('status' => $status), array('id' => 100));
    $saved = sr_save(1001, 0, array(sr_mark_input(11, true)));
    sr_check(false === $saved['counts_for_completion'] && array() === $GLOBALS['sr']['scheduled'] && 90 === sr_rollup_minutes(11), "a register of a course that is {$status} counts the minutes and leaves completion alone");
}

sr_scenario(array('profile' => array('progress_mode' => 'informational'), 'completion_rule_set' => $attendance_rule));
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
sr_check(array() === $GLOBALS['sr']['scheduled'], 'an informational course with an attendance rule does not start the job');

// The learner's total in the recomputation takes the register's figure over the stored one.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
$db()->update('wp_iarf_lms_participant_rollups', array('live_minutes_attended' => 5), array('enrollment_id' => sr_enrollment_id(11)));
$enrollment = array('id' => sr_enrollment_id(11), 'course_id' => 100, 'user_id' => 11);
(new IARF_LMS_Learning_Repository())->recompute_evidence_rollup($enrollment);
sr_check(90 === sr_rollup_minutes(11), 'a recomputation sets a learner with marks to the minutes of her present marks');
$db()->columns = [];
(new IARF_LMS_Learning_Repository())->recompute_evidence_rollup($enrollment);
$written = $db()->columns['wp_iarf_lms_participant_rollups'] ?? array();
sr_check(in_array('risk_code', $written, true) && !in_array('live_minutes_attended', $written, true), 'a recomputation that finds the total right does not write it, so it cannot undo a save made meanwhile');

// A save that names marks with the values they already have writes no mark, and writes none it does not name.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true), sr_mark_input(12, false), sr_mark_input(13, true, 30)));
$db()->updated = [];
$revision = sr_revision(1001);
$again = sr_save(1001, $revision, array(sr_mark_input(11, true), sr_mark_input(12, false)));
sr_check(!is_wp_error($again) && $revision + 1 === $again['revision'], 'a save that changes no mark still takes the next revision');
sr_check(!isset($db()->updated['wp_iarf_lms_register_marks']), 'a save writes no mark whose values it does not change, and none it does not name');

// Personal data: a learner's marks leave with her, the other learners' marks and the register stay.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true), sr_mark_input(12, false)));
$export = IARF_Personal_Data_Register::export_group('learning', 'user11@example.test', 1);
$mark_items = array_values(array_filter($export['data'] ?? array(), static fn(array $item): bool => 0 === strpos((string) ($item['item_id'] ?? ''), 'learning-register-mark-')));
$fields = array();
foreach ($mark_items[0]['data'] ?? array() as $field) $fields[$field['name']] = $field['value'];
sr_check(true === ($export['done'] ?? false), 'a learner export finishes on its first page');
sr_check(1 === count($mark_items) && 'Introduction' === ($fields['Title'] ?? '') && '1' === ($fields['Present'] ?? '') && '90' === ($fields['Minutes'] ?? ''), "a learner's export gives her own marks with the session title and minutes, and not the other learner's");

$erased = IARF_Personal_Data_Register::erase_member(11, 'user11@example.test', 'learning');
$left = array_map(static fn(array $row): int => (int) $row['user_id'], $db()->get_results('SELECT user_id FROM wp_iarf_lms_register_marks ORDER BY id', ARRAY_A));
sr_check(false === $erased['failed'] && true === $erased['done'], 'erasing a learner in the learning group finishes without a failure');
sr_check(array(12) === $left && null !== sr_register(1001), "erasing a learner removes her marks, keeps the other learner's and keeps the register");

sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)), 3);
$erased = IARF_Personal_Data_Register::erase_member(3, 'user3@example.test', 'learning');
$register = sr_register(1001);
sr_check(false === $erased['failed'] && null !== $register && 0 === (int) $register['taken_by'] && 0 === (int) $register['updated_by'], 'erasing the staff member who took the register clears her name from it and keeps the register');
sr_check(1 === count($db()->get_results('SELECT id FROM wp_iarf_lms_register_marks', ARRAY_A)), "erasing the staff member keeps the learners' marks");

// A site without the register tables still exports and erases a learner.
sr_scenario();
sr_set_now('2030-01-10 17:00:00');
sr_save(1001, 0, array(sr_mark_input(11, true)));
$db()->query('DROP TABLE wp_iarf_lms_register_marks');
$db()->query('DROP TABLE wp_iarf_lms_registers');
$export = IARF_Personal_Data_Register::export_group('learning', 'user11@example.test', 1);
$erased = IARF_Personal_Data_Register::erase_member(11, 'user11@example.test', 'learning');
$register_items = array_filter($export['data'] ?? array(), static fn(array $item): bool => 0 === strpos((string) ($item['item_id'] ?? ''), 'learning-register-mark-'));
sr_check(false === $erased['failed'] && true === ($export['done'] ?? false) && array() === $register_items, 'a site without the register tables still exports and erases a learner, with no register item');

sr_finish('session register');
