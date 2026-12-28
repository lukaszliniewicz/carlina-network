<?php
/**
 * The rules of reporting content: who may report what, how a refusal reads, which reports a handler sees, how a decision closes a
 * case, what happens when two handlers or a handler and the author act at once, how report text is kept, and how many queries a
 * list takes. The routes, the mail and the privacy rules have their own files beside this one.
 *
 * Run with: php tests/reports_test.php
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
require_once __DIR__ . '/fixtures/reports-test-world.php';

$GLOBALS['checks'] = 0;
$GLOBALS['failures'] = 0;

function rt_check(bool $ok, string $label): void
{
    $GLOBALS['checks']++;
    if (!$ok) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** The answer of a refused call as a comparable array: code, message and HTTP status. */
function rt_refusal($answer): array
{
    if (!$answer instanceof WP_Error) {
        return ['not a refusal'];
    }
    return [$answer->get_error_code(), $answer->get_error_message(), $answer->get_error_data()['status'] ?? null];
}

/** The lock name IARF_Report_Locks::run() takes for a thing, derived the same way, so a test can hold the lock by hand. */
function rt_lock_name(string $kind, int $id): string
{
    return 'iarf_report_' . substr(hash('sha256', DB_NAME . '|' . rw_db()->prefix . '|' . IARF_Report_Locks::thing($kind, $id)), 0, 40);
}

/** The standard scenario: a group with a moderator, a post and replies, a private conversation, and the members around them. */
function rt_base(): void
{
    rw_reset();
    rw_user(10, 'Ann Author');
    rw_user(11, 'Ben Replier');
    rw_user(12, 'Cy Other');
    rw_user(20, 'Dee Reporter');
    rw_user(21, 'Eve Member');
    rw_user(40, 'Fay Staff');
    rw_user(50, 'Gus Unapproved');
    rw_unapprove(50);
    rw_user(60, 'Hal Moderator');
    rw_user(90, 'Ivy Admin', true);
    rw_group(5, 'Gardeners');
    rw_group(6, 'Walkers');
    rw_join(5, 10);
    rw_join(5, 11);
    rw_join(5, 12);
    rw_join(5, 20);
    rw_join(5, 40, 'mod');
    rw_join(5, 90);
    rw_join(6, 60, 'admin');
    rw_post(100, 10, 5, '<p>Tom &amp; Jerry</p><p>Next line</p>');
    rw_post(101, 10, 5, '<p>Hidden from Dee</p>');
    rw_post(102, 10, 5, '<p>Spam</p>', true);
    rw_post(103, 90, 5, '<p>The administrator writes</p>');
    rw_post(104, 40, 5, '<p>Staff writes</p>');
    rw_post(105, 60, 6, '<p>A walk</p>');
    rw_post(106, 10, null, '<p>A public post</p>');
    rw_reply(201, 11, 100, 100, '<p>Reply one</p>');
    rw_reply(202, 12, 100, 201, '<p>Reply two</p>');
    rw_thread(7);
    rw_participant(7, 20);
    rw_participant(7, 21);
    rw_message(700, 7, 21, '<p>Private words</p>');
    $GLOBALS['rw']['cannot_view'][20] = [101];
    IARF_Report_Lifecycle::register_hooks();
    IARF_Report_Mail::register_hooks();
}

/* ---------------------------------------------------------------- Rule 1: one refusal for every thing */

rt_base();
$refused = [
    'missing'   => IARF_Report_Service::file(20, 'activity', 999, 'abuse', ''),
    'hidden'    => IARF_Report_Service::file(20, 'activity', 101, 'abuse', ''),
    'own'       => IARF_Report_Service::file(10, 'activity', 100, 'abuse', ''),
    'spam'      => IARF_Report_Service::file(20, 'activity', 102, 'abuse', ''),
];
$expected = ['report_target_unavailable', 'This cannot be reported.', 404];
foreach ($refused as $case => $answer) {
    rt_check(rt_refusal($answer) === $expected, "rule 1: {$case} gets the one refusal, got " . json_encode(rt_refusal($answer)));
}
rt_check(rt_refusal(IARF_Report_Service::file(20, 'message', 701, 'abuse', '')) === $expected, 'rule 1: a message that does not exist gets the same refusal');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'member', 999, 'abuse', '')) === $expected, 'rule 1: a member who does not exist gets the same refusal');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'member', 50, 'abuse', '')) === $expected, 'rule 1: an unapproved member gets the same refusal');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'member', 20, 'abuse', '')) === $expected, 'rule 1: reporting oneself gets the same refusal');
rt_check(rw_reports() === [], 'rule 1: no refusal stores a report');

// The order of work: a bad reason answers 400 for every target, so the answer does not depend on whether the target exists.
$bad = ['report_invalid', 'The report is not complete. Check the reason and the note, then try again.', 400];
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 999, 'nonsense', '')) === $bad, 'rule 1: a bad reason is refused before the target is read (missing)');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 101, 'nonsense', '')) === $bad, 'rule 1: a bad reason is refused before the target is read (hidden)');

// The rate limit answers the same whatever the target: it is checked before the target is looked up.
rt_base();
for ($n = 0; $n < IARF_Report_Service::HOURLY_LIMIT; $n++) {
    rw_post(300 + $n, 12, 5, '<p>Stored by Dee</p>');
    IARF_Report_Service::file(20, 'activity', 300 + $n, 'spam', '');
}
rt_check(count(rw_reports()) === IARF_Report_Service::HOURLY_LIMIT, 'limit: ten reports stored');
$limited = ['report_rate_limited', 'You have reported a lot of things in the last hour. Please try again later.', 429];
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 999, 'spam', '')) === $limited, 'limit: a missing target at the limit gets 429');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 100, 'spam', '')) === $limited, 'limit: a visible target at the limit gets the same 429');

// Refused reports are not counted: a reporter who was refused ten times may still report.
rt_base();
for ($n = 0; $n < 12; $n++) {
    IARF_Report_Service::file(20, 'activity', 999 + $n, 'spam', '');
}
rt_check(true === IARF_Report_Service::file(20, 'activity', 100, 'spam', ''), 'limit: refusals do not count towards the hourly limit');

/* ---------------------------------------------------------------- Rule 2: a reply is checked up its whole chain */

rt_base();
rt_check(true === IARF_Report_Service::file(20, 'activity', 202, 'abuse', ''), 'chain: a reply whose chain is visible is reportable');
$row = rw_row('wp_iarf_reports', ['object_id' => 202, 'kind' => 'activity']);
rt_check(null !== $row && 'reply' === rw_row('wp_iarf_reports', ['object_id' => 202])['thing'], 'chain: the stored report says it is a reply');

rt_base();
rw_reply(310, 11, 100, 100, '<p>Clean</p>');
rw_reply(311, 12, 100, 310, '<p>Spam in the middle</p>', true);
rw_reply(312, 20, 100, 311, '<p>Under the spam</p>');
rt_check(rt_refusal(IARF_Report_Service::file(21, 'activity', 312, 'abuse', '')) === $expected, 'chain: a reply under a spam reply is refused even though the reply itself is clean');

rt_base();
$GLOBALS['rw']['hidden_owners'] = [11];
rt_check(rt_refusal(IARF_Report_Service::file(21, 'activity', 202, 'abuse', '')) === $expected, 'chain: a reply under a reply by a hidden owner is refused');

rt_base();
$GLOBALS['rw']['cannot_view'][21] = [100];
rt_check(rt_refusal(IARF_Report_Service::file(21, 'activity', 201, 'abuse', '')) === $expected, 'chain: a reply under a post the viewer cannot see is refused');

/* ---------------------------------------------------------------- Rule 3: group staff handle only what they staff now */

rt_base();
rt_check(IARF_Report_Handlers::may_handle(40, 'activity', [10], 5), 'staff: a moderator handles a member\'s post in their group');
rt_check(!IARF_Report_Handlers::may_handle(40, 'activity', [40], 5), 'staff: a moderator never handles their own words');
rt_check(!IARF_Report_Handlers::may_handle(40, 'activity', [90], 5), 'staff: a moderator never handles a site administrator\'s words');
rt_check(!IARF_Report_Handlers::may_handle(60, 'activity', [10], 5), 'staff: a moderator of another group does not handle this group');
rt_check(!IARF_Report_Handlers::may_handle(40, 'message', [10], 0), 'staff: a group moderator does not handle a private message');
rt_check(!IARF_Report_Handlers::may_handle(40, 'member', [20], 0), 'staff: a group moderator does not handle a member\'s profile');
rw_db()->update('wp_bp_groups_members', ['is_mod' => 0], ['group_id' => 5, 'user_id' => 40]);
rt_check(!IARF_Report_Handlers::may_handle(40, 'activity', [10], 5), 'staff: a demoted moderator handles nothing in that group now');

// The list: staff see the reason and the note of a group's report, and never who made it. Administrators see the reporter.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', 'Rude to Ben.');
$staff_list = IARF_Report_Cases::page(40, true, 1);
rt_check(1 === $staff_list['total'] && null === $staff_list['items'][0]['reports'][0]['reporter'], 'staff: the list shows the case without the reporter');
rt_check('Rude to Ben.' === $staff_list['items'][0]['reports'][0]['note'], 'staff: the list shows the note');
$admin_list = IARF_Report_Cases::page(90, true, 1);
rt_check(is_array($admin_list['items'][0]['reports'][0]['reporter']) && 20 === $admin_list['items'][0]['reports'][0]['reporter']['id'], 'admin: the list names the reporter');
rt_check(0 === IARF_Report_Cases::page(10, true, 1)['total'], 'author: a case about one\'s own post is not on one\'s own list');
rt_check(10 === IARF_Report_Cases::page(40, true, 1)['items'][0]['author']['id'], 'staff: the author shown is the member, not the staff');
// Group staff never handle an administrator's words, though the case is in their group. The control keeps the member's open case on the list.
rt_check(true === IARF_Report_Service::file(20, 'activity', 103, 'abuse', 'About the administrator.'), 'staff: a report about an administrator\'s post is stored');
$staff_objects = array_column(IARF_Report_Cases::page(40, true, 1)['items'], 'object_id');
rt_check(!in_array(103, $staff_objects, true), 'staff: an administrator\'s words are not on a moderator\'s list');
rt_check(in_array(100, $staff_objects, true), 'staff: a member\'s open case in the group is on the moderator\'s list');

// Report about a staff member's own post, filed by a member: staff cannot see it at all, the administrator can.
rt_base();
IARF_Report_Service::file(20, 'activity', 104, 'abuse', '');
rt_check(0 === IARF_Report_Cases::page(40, true, 1)['total'], 'staff: a case about their own words is not on their list');
rt_check(1 === IARF_Report_Cases::page(90, true, 1)['total'], 'admin: a case about a staff member\'s words is on the administrator\'s list');

// Groups: a moderator sees a case only while the post is still in the group.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rw_db()->update('wp_bp_activity', ['component' => 'activity', 'item_id' => 0], ['id' => 100]);
rt_check(0 === IARF_Report_Cases::page(40, true, 1)['total'], 'staff: a post moved out of the group is no longer on the list');

// Closed cases stay with the group: what was removed, what was dismissed and what went by itself.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 40, 'remove', false, '');
$closed = IARF_Report_Cases::page(40, false, 1);
rt_check(1 === $closed['total'] && 'removed' === $closed['items'][0]['state'] && 5 === ($closed['items'][0]['group']['id'] ?? 0) && '' === $closed['items'][0]['link'], 'closed: the group\'s staff find what they removed, with its group and no link');
rt_check(0 === IARF_Report_Cases::page(60, false, 1)['total'], 'closed: the staff of another group do not');
rt_check(5 === (IARF_Report_Cases::page(90, false, 1)['items'][0]['group']['id'] ?? 0), 'closed: the administrator sees which group it was in');
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rw_db()->delete('wp_bp_activity', ['id' => 100]);
rt_check(0 === IARF_Report_Cases::page(40, true, 1)['total'], 'closed: an open case about something that has gone is not offered to the staff, who could not decide it');
IARF_Report_Lifecycle::daily();
rt_check('gone' === (IARF_Report_Cases::page(40, false, 1)['items'][0]['state'] ?? ''), 'closed: once the daily check has closed it, they find it among the closed ones');

/* ---------------------------------------------------------------- Rule 4: administrators do not enter private conversations */

rt_base();
rt_check(rt_refusal(IARF_Report_Service::file(90, 'message', 700, 'abuse', '')) === $expected, 'private: an administrator who is not in the conversation cannot report its message');
rt_check(true === IARF_Report_Service::file(20, 'message', 700, 'abuse', ''), 'private: a participant can report a message in the conversation');
$case = IARF_Report_Cases::page(90, true, 1)['items'][0];
rt_check('Private words' === trim(strip_tags($case['words'])), 'private: the case shows the one message');
rt_check(1 === IARF_Report_Cases::page(90, true, 1)['total'], 'private: the administrator sees one case, and nothing about the other messages');
rt_check(IARF_Report_Handlers::may_handle(90, 'message', [21], 0), 'private: an administrator handles the reported copy of that one message');

/* ---------------------------------------------------------------- Rule 5: two handlers, or a handler and the author, give one outcome */

rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$first = IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'dismiss', false, '');
rt_check(true === ($first['success'] ?? false), 'decide: a dismissal succeeds');
rt_check(rt_refusal(IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'dismiss', false, '')) === ['report_closed', 'This report has already been decided.', 409], 'decide: a second dismissal of a closed case is refused as closed');
rt_check('dismissed' === rw_reports()[0]['state'], 'decide: the dismissal closes the case as dismissed');

// Two remove decisions in a row: the first removes and mails the author once; the second is refused and mails nothing.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'danger', '');
$report_id = (int) rw_reports()[0]['id'];
$removed = IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'This breaks the rules of the group.');
rt_check(true === $removed['success'] && true === $removed['email_sent'], 'remove: the removal succeeds and the author mail is reported sent');
rt_check(null === rw_row('wp_bp_activity', ['id' => 100]) && 'removed' === rw_reports()[0]['state'], 'remove: the post is gone and its case is closed as removed');
$second = IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'Again.');
rt_check(rt_refusal($second) === ['report_closed', 'This report has already been decided.', 409], 'remove: a second decision on a closed case is refused as closed');
rt_check(1 === count($GLOBALS['rw']['mails']), 'remove: exactly one mail is sent for one removal');

// The author deletes the post before a handler decides: the case closes as gone, and no false "removed" is recorded.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$report_id = (int) rw_reports()[0]['id'];
bp_activity_delete(['id' => 100]);
rt_check('gone' === rw_reports()[0]['state'], 'author deletes: the open case closes as gone at once');
rt_check(rt_refusal(IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'Too late.')) === ['report_closed', 'This report has already been decided.', 409], 'author deletes: a handler cannot decide a gone case');
rt_check(0 === count($GLOBALS['rw']['mails']), 'author deletes: no mail is sent for a removal that did not happen');

// A handler decides while the lock is held by another handler: the answer is 503, nothing changes, nothing is mailed.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$report_id = (int) rw_reports()[0]['id'];
rw_db()->session = 2;
rw_db()->get_lock(rt_lock_name('activity', 100));
rw_db()->session = 1;
$busy = IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'Removing now.');
rt_check(rt_refusal($busy) === ['report_unavailable', 'Reports are busy right now. Please try again in a moment.', 503], 'lock: a held lock answers 503');
rt_check('open' === rw_reports()[0]['state'] && null !== rw_row('wp_bp_activity', ['id' => 100]), 'lock: nothing changed while the lock was held');
rt_check(0 === count($GLOBALS['rw']['mails']), 'lock: no mail while the lock was held');
rw_db()->session = 2;
rw_db()->release_lock(rt_lock_name('activity', 100));
rw_db()->session = 1;
rt_check(true === (IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'Removing now.')['success'] ?? false), 'lock: the same decision succeeds once the lock is free');

// A waiting handler gets the lock after the holder finishes, reads the case closed, and answers 409 without a second mail.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$report_id = (int) rw_reports()[0]['id'];
rw_db()->session = 2;
rw_db()->get_lock(rt_lock_name('activity', 100));
rw_db()->session = 1;
rw_db()->on_contention = static function (string $name, int $owner): void {
    // The holder finishes its removal while this handler waits, then lets go.
    rw_db()->session = 2;
    IARF_Report_Service::decide(
        (int) rw_reports()[0]['id'],
        (int) rw_reports()[0]['id'],
        90,
        'dismiss',
        false,
        ''
    );
    rw_db()->release_lock($name);
    rw_db()->session = 1;
};
$late = IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'A second handler.');
rw_db()->on_contention = null;
rt_check(rt_refusal($late) === ['report_closed', 'This report has already been decided.', 409], 'waiting: the second handler answers 409 once the first has decided');
rt_check(0 === count($GLOBALS['rw']['mails']), 'waiting: the second handler sends no mail');

// A removal that does not happen leaves every report open and says so.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
IARF_Report_Service::file(21, 'activity', 100, 'spam', 'Advertising.');
$GLOBALS['rw']['refuse_delete'] = true;
$failed = IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[1]['id'], 90, 'remove', true, 'Remove it.');
$GLOBALS['rw']['refuse_delete'] = false;
rt_check(rt_refusal($failed) === ['report_remove_failed', 'The content could not be removed. Nothing was changed; please try again.', 500], 'failed removal: the answer is 500 and says nothing changed');
rt_check(2 === count(array_filter(rw_reports(), static fn(array $r): bool => 'open' === $r['state'])), 'failed removal: both reports stay open');
rt_check(0 === count($GLOBALS['rw']['mails']), 'failed removal: no mail');

// The removal's own hook does not close the reports as gone: the removal closes them as removed.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'remove', false, '');
rt_check('removed' === rw_reports()[0]['state'], 'removal: the hook of our own deletion leaves the case to the removal (removed, not gone)');

// A message removed by its author closes the open report as gone.
rt_base();
IARF_Report_Service::file(20, 'message', 700, 'privacy', '');
rw_db()->delete('wp_iarf_chat_messages', ['id' => 700]);
do_action('iarf_chat_message_deleted', 700, 7);
rt_check('gone' === rw_reports()[0]['state'], 'message deletion: the open report of a deleted message closes as gone');

/* ---------------------------------------------------------------- Danger is never swallowed by an earlier report */

rt_base();
$alerts = static fn(): int => count($GLOBALS['rw']['scheduled']);
IARF_Report_Service::file(20, 'activity', 106, 'spam', '');
$after_spam = $alerts();
rt_check($after_spam > 0, 'danger: the first report of a case alerts the handlers');
IARF_Report_Service::file(21, 'activity', 106, 'abuse', '');
rt_check($after_spam === $alerts(), 'danger: a later ordinary report joins the case without another mail');
IARF_Report_Service::file(20, 'activity', 106, 'danger', 'He says he will hurt himself.');
rt_check(3 === count(rw_reports()) && $alerts() > $after_spam, 'danger: somebody who reported spam before can still report danger, and it alerts the handlers again');
$after_danger = $alerts();
IARF_Report_Service::file(20, 'activity', 106, 'danger', 'Again.');
IARF_Report_Service::file(21, 'activity', 106, 'danger', '');
rt_check(4 === count(rw_reports()) && $after_danger === $alerts(), 'danger: a case that is already known as dangerous sends no further mail, and nobody reports danger twice');
rt_check(1 === IARF_Report_Cases::page(90, true, 1)['total'], 'danger: all of it is one case');

/* ---------------------------------------------------------------- Rule 6: report text is plain text, kept as written */

rt_base();
$note = IARF_Report_Service::file(20, 'activity', 106, 'other', "<b>Bold</b> & \"quotes\" \\ back\\slash 100%25 sure %41 \u{1F600} ok");
rt_check(true === $note, 'text: a note with markup, slashes, percent escapes and an emoji is stored');
rt_check("<b>Bold</b> & \"quotes\" \\ back\\slash 100%25 sure %41 \u{1F600} ok" === rw_reports()[0]['note'], 'text: the note is kept exactly as it was typed');
rt_check('I <3 this, not that' === IARF_Report_Text::note(" I <3 this, not that\x00 "), 'text: a smaller-than sign does not cost the rest of the note');
rt_check("Tom & Jerry\nNext line" === IARF_Report_Text::copy_of_html('<p>Tom &amp; Jerry</p><p>Next line</p>'), 'text: the copy of the words is plain text with the line between blocks');
rt_check(201 === mb_strlen(IARF_Report_Text::excerpt(str_repeat('a', 250)), 'UTF-8'), 'text: the excerpt is 200 characters and an ellipsis');

rt_base();
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 106, 'other', 'ab')) === $bad, 'text: "other" needs a note of three characters');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 106, 'abuse', str_repeat('x', 1001))) === $bad, 'text: a note longer than 1000 characters is refused');
rt_check(true === IARF_Report_Service::file(20, 'activity', 106, 'abuse', str_repeat('x', 1000)), 'text: a note of exactly 1000 characters is kept');

// A utf8mb3 site cannot hold the four-byte characters: the write fails loudly, and nothing is stored with the characters lost.
rw_reset('utf8mb3');
rw_user(10, 'Ann Author');
rw_user(20, 'Dee Reporter');
rw_post(106, 10, null, '<p>A public post</p>');
$lost = IARF_Report_Service::file(20, 'activity', 106, 'abuse', "emoji \u{1F600}");
rt_check(rt_refusal($lost) === ['report_unavailable', 'Reports are busy right now. Please try again in a moment.', 503], 'text: a utf8mb3 site refuses the four-byte note with 503');
rt_check([] === rw_reports(), 'text: nothing is stored when the note cannot be kept whole');

/* ---------------------------------------------------------------- Rule 6: a decision is about what the handler has read */

$changed = ['report_changed', 'Somebody has reported this again. Please read the new report, then decide.', 409];
foreach (['dismiss', 'remove'] as $decision) {
    rt_base();
    IARF_Report_Service::file(20, 'activity', 100, 'spam', '');
    $seen = (int) rw_reports()[0]['id'];
    IARF_Report_Service::file(21, 'activity', 100, 'danger', 'She says she will hurt herself.');
    rt_check(rt_refusal(IARF_Report_Service::decide($seen, $seen, 90, $decision, false, '')) === $changed, "read: a report that came in after the list was read stops the decision ({$decision})");
    rt_check(['open', 'open'] === array_column(rw_reports(), 'state') && null !== rw_row('wp_bp_activity', ['id' => 100]), "read: nothing is closed or removed ({$decision})");
    $reports = IARF_Report_Cases::page(90, true, 1)['items'][0]['reports'];
    rt_check(true === (IARF_Report_Service::decide($seen, max(array_column($reports, 'id')), 90, $decision, false, '')['success'] ?? false), "read: with the newest report from the list it goes through ({$decision})");
}

rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'spam', '');
$old = (int) rw_reports()[0]['id'];
IARF_Report_Service::decide($old, $old, 90, 'dismiss', false, '');
IARF_Report_Service::file(21, 'activity', 100, 'danger', '');
$newer = (int) rw_reports()[1]['id'];
rt_check(rt_refusal(IARF_Report_Service::decide($old, $newer, 90, 'dismiss', false, '')) === ['report_closed', 'This report has already been decided.', 409], 'read: a decision on a case that was closed long ago does not close the newer one');
rt_check('open' === rw_reports()[1]['state'], 'read: the newer case stays open');

/* ---------------------------------------------------------------- Rule 7: nobody handles their own words, whatever an erasure emptied */

rt_base();
IARF_Report_Service::file(20, 'activity', 103, 'abuse', 'About the administrator.');
IARF_Report_Service::file(20, 'member', 90, 'abuse', 'About the administrator too.');
rw_thread(8);
rw_participant(8, 20);
rw_participant(8, 90);
rw_message(800, 8, 90, '<p>By the administrator</p>');
IARF_Report_Service::file(20, 'message', 800, 'abuse', '');
IARF_Report_Service::file(20, 'activity', 104, 'abuse', 'About the moderator.');
IARF_Report_Service::file(20, 'activity', 100, 'abuse', 'The control.');
rw_db()->update('wp_iarf_reports', ['author_id' => 0], ['reporter_id' => 20]);
$own = array_column(rw_reports(), 'id', 'object_id');
$listed = IARF_Report_Cases::page(90, true, 1);
rt_check([104, 100] === array_column($listed['items'], 'object_id') && 2 === $listed['total'] && 2 === IARF_Report_Cases::open_count(90), 'erased: an administrator does not see the cases about their own post, message and profile, in the list or the count');
rt_check([100] === array_column(IARF_Report_Cases::page(40, true, 1)['items'], 'object_id') && 1 === IARF_Report_Cases::open_count(40), 'erased: a moderator sees neither their own post nor the administrator\'s');
foreach ([[90, 103], [90, 90], [90, 800], [40, 104], [40, 103]] as [$viewer, $object]) {
    rt_check('report_not_found' === rt_refusal(IARF_Report_Service::decide((int) $own[$object], (int) $own[$object], $viewer, 'dismiss', false, ''))[0], "erased: member {$viewer} cannot decide about {$object}");
}

/* ---------------------------------------------------------------- Rule 8: a file in a private message */

rt_base();
rw_message(701, 7, 21, '');
rw_message(702, 7, 21, '<p>Another one</p>');
foreach ([701 => 41, 702 => 42] as $message => $object) {
    rw_db()->update('wp_iarf_chat_messages', ['meta' => json_encode(['attachment' => ['version' => 1, 'object_id' => $object, 'name' => "Photo {$object}.jpg"]])], ['id' => $message]);
}
IARF_Report_Service::file(20, 'message', 701, 'abuse', '');
$case = IARF_Report_Cases::page(90, true, 1)['items'][0];
rt_check('Photo 41.jpg' === $case['context'] && '' === $case['words'], 'file: a message that is only a file shows its name');
rt_check('asset:41:original:90' === $case['file'], 'file: the administrator gets the address of that file, made for them');
rt_check(IARF_Report_Handlers::may_open_reported_file(90, 701), 'file: the administrator may open it while the report is open');
rt_check(!IARF_Report_Handlers::may_open_reported_file(90, 702), 'file: another file in the same conversation stays closed');
rt_check(!IARF_Report_Handlers::may_open_reported_file(40, 701) && !IARF_Report_Handlers::may_open_reported_file(12, 701) && !IARF_Report_Handlers::may_open_reported_file(0, 701), 'file: group staff, members and visitors may not open it');
$id = (int) rw_reports()[0]['id'];
IARF_Report_Service::decide($id, $id, 90, 'dismiss', false, '');
rt_check(!IARF_Report_Handlers::may_open_reported_file(90, 701) && '' === IARF_Report_Cases::page(90, false, 1)['items'][0]['file'], 'file: once the report is closed the file is closed too');

/* ---------------------------------------------------------------- Rule 9: a list that cannot be read says so */

rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rw_db()->break_reads = true;
$answers = [IARF_Report_Cases::page(90, true, 1), IARF_Report_Cases::page(40, true, 1), IARF_Report_Cases::open_count(90), IARF_Report_Cases::open_count(40)];
rw_db()->break_reads = false;
foreach ($answers as $n => $answer) {
    rt_check('report_unavailable' === rt_refusal($answer)[0], "broken: a failed read is an error, not an empty list ({$n})");
}

// What was left as it is and deleted afterwards belongs to the group it was in when it was decided.
rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rw_db()->update('wp_bp_activity', ['item_id' => 6], ['id' => 100]);
$id = (int) rw_reports()[0]['id'];
IARF_Report_Service::decide($id, $id, 60, 'dismiss', false, '');
rw_db()->delete('wp_bp_activity', ['id' => 100]);
rt_check(1 === IARF_Report_Cases::page(60, false, 1)['total'] && 0 === IARF_Report_Cases::page(40, false, 1)['total'], 'closed: a post that changed groups stays with the group that decided');

/* ---------------------------------------------------------------- Decisions: validation and members */

rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$report_id = (int) rw_reports()[0]['id'];
$bad_decision = ['report_invalid', 'Close the report, or remove what it is about. A removal that tells the author needs a message of 3 to 1000 characters.', 400];
rt_check(rt_refusal(IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, '')) === $bad_decision, 'decide: a removal that tells the member needs a message');
rt_check(rt_refusal(IARF_Report_Service::decide($report_id, $report_id, 90, 'remove', true, 'ab')) === $bad_decision, 'decide: a two-character message is refused');
rt_check(rt_refusal(IARF_Report_Service::decide($report_id, $report_id, 90, 'hide', false, '')) === $bad_decision, 'decide: an unknown decision is refused');

rt_base();
IARF_Report_Service::file(20, 'member', 21, 'privacy', 'Keeps posting my address.');
$member_report = (int) rw_reports()[0]['id'];
rt_check(rt_refusal(IARF_Report_Service::decide($member_report, $member_report, 90, 'remove', false, '')) === ['report_cannot_remove', 'A member’s profile cannot be removed. You can close the report instead.', 409], 'member: a profile cannot be removed');
rt_check(true === (IARF_Report_Service::decide($member_report, $member_report, 90, 'dismiss', false, '')['success'] ?? false), 'member: a profile report can be dismissed');

/* ---------------------------------------------------------------- Rule 10: a list is one query for the page and a bounded number of lookups */

rt_base();
for ($n = 0; $n < 3; $n++) {
    rw_post(400 + $n, 12, 5, '<p>Few ' . $n . '</p>');
    rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 400 + $n, 'author_id' => 12, 'reporter_id' => 20, 'reason' => 'spam', 'note' => '', 'words' => 'Few', 'context' => '', 'state' => 'open', 'closed_by' => 0, 'created_at' => '2026-12-26 09:00:00']);
}
$GLOBALS['wpdb']->queries = [];
IARF_Report_Cases::page(90, true, 1);
$few = count(rw_db()->queries);

rt_base();
for ($n = 0; $n < 25; $n++) {
    rw_post(500 + $n, 12, 5, '<p>Many ' . $n . '</p>');
    // Written straight into the table: the hourly limit is not what this measures.
    rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 500 + $n, 'author_id' => 12, 'reporter_id' => 20, 'reason' => 'spam', 'note' => '', 'words' => 'Many', 'context' => '', 'state' => 'open', 'closed_by' => 0, 'created_at' => '2026-12-26 09:00:00']);
}
$GLOBALS['wpdb']->queries = [];
$page = IARF_Report_Cases::page(90, true, 1);
$many = count(rw_db()->queries);
rt_check(20 === count($page['items']) && 25 === $page['total'] && 2 === $page['total_pages'], 'list: twenty cases on the first page of twenty-five');
rt_check($few === $many, "list: the number of queries does not grow with the cases ({$few} for three, {$many} for twenty-five)");
rt_check($many <= 12, "list: a page takes a bounded number of queries ({$many})");

/* ---------------------------------------------------------------- Input validation */

rt_base();
rt_check(true === IARF_Report_Service::file(20, 'activity', 100, 'abuse', 42), 'input: a note that is not text is read as empty');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'post', 100, 'abuse', '')) === $bad, 'input: a kind that is not one of the three is refused');
rt_check(rt_refusal(IARF_Report_Service::file(20, 'activity', 0, 'abuse', '')) === $bad, 'input: an id of zero is refused');

/* ---------------------------------------------------------------- The daily job */

rt_base();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rw_db()->delete('wp_bp_activity', ['id' => 100]);
IARF_Report_Lifecycle::daily();
rt_check('gone' === rw_reports()[0]['state'], 'daily: an open report of a thing that is gone is closed as gone');

rt_base();
rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 106, 'author_id' => 10, 'reporter_id' => 20, 'reason' => 'spam', 'note' => '', 'words' => 'x', 'context' => '', 'state' => 'dismissed', 'closed_by' => 90, 'closed_at' => gmdate('Y-m-d H:i:s', time() - 200 * DAY_IN_SECONDS), 'created_at' => gmdate('Y-m-d H:i:s', time() - 201 * DAY_IN_SECONDS)]);
rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 106, 'author_id' => 10, 'reporter_id' => 20, 'reason' => 'spam', 'note' => '', 'words' => 'x', 'context' => '', 'state' => 'dismissed', 'closed_by' => 90, 'closed_at' => gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS), 'created_at' => gmdate('Y-m-d H:i:s', time() - 11 * DAY_IN_SECONDS)]);
IARF_Report_Lifecycle::daily();
rt_check(1 === count(rw_reports()), 'daily: a report closed more than 180 days ago is deleted and a newer one kept');

/* ---------------------------------------------------------------- Schema and the policy constants */

rt_check(str_contains(IARF_Report_Store::ddl('wp_iarf_reports', 'DEFAULT CHARACTER SET utf8mb4'), 'DEFAULT CHARACTER SET utf8mb4'), 'schema: the table takes the charset it is given, not a fixed one');
rt_check(str_contains(IARF_Report_Store::ddl('wp_iarf_reports', ''), "thing varchar(16) NOT NULL DEFAULT ''"), 'schema: the table records whether the thing was a post or a reply');
rt_check(IARF_Report_Store::RETENTION_DAYS === 180 && IARF_Report_Service::HOURLY_LIMIT === 10, 'constants: retention is 180 days and the limit ten an hour');

fwrite(STDOUT, "reports_test: {$GLOBALS['checks']} checks, {$GLOBALS['failures']} failed\n");
exit($GLOBALS['failures'] > 0 ? 1 : 0);
