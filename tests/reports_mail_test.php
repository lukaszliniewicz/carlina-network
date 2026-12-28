<?php
/**
 * The mail about reports: who gets the handlers' notice and how often, what the author is told when a thing is removed, what
 * those mails must not say, how their text is escaped, and that each one is sent once, through the delivery ledger.
 *
 * Run with: php tests/reports_mail_test.php
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
require_once __DIR__ . '/fixtures/reports-test-world.php';

$GLOBALS['checks'] = 0;
$GLOBALS['failures'] = 0;

function rm_check(bool $ok, string $label): void
{
    $GLOBALS['checks']++;
    if (!$ok) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

const RM_HANDLER_HOOK = 'iarf_send_report_handler_email';

/** Members, a group with a moderator and an administrator as its staff, and the things the mails are about. */
function rm_scenario(): void
{
    rw_reset();
    update_option('date_format', 'j F Y');
    update_option('time_format', 'H:i');
    rw_user(10, 'Ann Author');
    rw_user(11, 'Ben Moderator');
    rw_user(12, 'Cy Admin Staff');
    rw_user(20, 'Dee Reporter');
    rw_user(21, 'Eve Other');
    rw_user(90, 'Ivy Site Admin', true);
    rw_group(5, 'Gardeners');
    rw_group(6, 'Quiet Group');
    rw_join(5, 10);
    rw_join(5, 11, 'mod');
    rw_join(5, 12, 'admin');
    rw_join(5, 20);
    rw_join(5, 21);
    rw_post(100, 10, 5, '<p>' . str_repeat('x', 250) . '</p>');
    rw_post(101, 11, 5, '<p>Written by the moderator</p>');
    rw_post(102, 10, 5, '<p>Plain post by Ann</p>');
    rw_post(300, 10, 6, '<p>A post in a group with no staff</p>');
    rw_reply(201, 21, 102, 102, '<p>Eve answers</p>');
    IARF_Report_Lifecycle::register_hooks();
    IARF_Report_Mail::register_hooks();
}

/** The handler notices queued and not yet run, as [case, recipient] pairs. */
function rm_queued(): array
{
    $found = [];
    foreach ($GLOBALS['rw']['scheduled'] as $event) {
        if (RM_HANDLER_HOOK === $event['hook']) {
            $found[] = $event['args'];
        }
    }
    return $found;
}

function rm_recipients(): array
{
    return array_map(static fn(array $args): int => (int) $args[1], rm_queued());
}

/* ---------------------------------------------------------------- Who gets the handlers' notice */

rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rm_check(
    [11, 12] === rm_recipients(),
    'handlers: the staff of the group get the notice, each once (got ' . json_encode(rm_recipients()) . ')'
);

IARF_Report_Service::file(21, 'activity', 100, 'spam', '');
rm_check(2 === count(rm_queued()), 'handlers: a second report on the same case queues no further notice');

rm_scenario();
IARF_Report_Service::file(20, 'activity', 101, 'abuse', '');
rm_check([12] === rm_recipients(), 'handlers: the author of a post is never sent the notice about it, even when they staff the group');

rm_scenario();
IARF_Report_Service::file(11, 'activity', 100, 'abuse', '');
rm_check([12] === rm_recipients(), 'handlers: the reporter is never sent the notice, even when they staff the group');

rm_scenario();
IARF_Report_Service::file(20, 'activity', 102, 'danger', '');
rm_check([11, 12, 0] === rm_recipients(), 'handlers: a danger report also goes to the site notice address (0)');

rm_scenario();
IARF_Report_Service::file(20, 'activity', 300, 'spam', '');
rm_check([0] === rm_recipients(), 'handlers: with no staff the notice goes to the site notice address');

rm_scenario();
$GLOBALS['rw']['users'][12]->user_email = 'notices@example.test';
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
rm_check([11, 12] === rm_recipients(), 'handlers: a staff member who has the notice address gets the notice as staff when the address gets none');
rm_scenario();
$GLOBALS['rw']['users'][12]->user_email = 'notices@example.test';
IARF_Report_Service::file(20, 'activity', 100, 'danger', '');
rm_check([11, 0] === rm_recipients(), 'handlers: and is not sent it twice when the address does get it');

// The notice address may be the own address of the person reported, or of the reporter: the other administrators are told instead.
rm_scenario();
rw_user(91, 'Jo Second Admin', true);
rw_user(92, 'Kim Suspended Admin', true);
rw_unapprove(92);
rw_post(103, 90, 5, '<p>By the owner</p>');
$GLOBALS['rw']['users'][90]->user_email = 'notices@example.test';
IARF_Report_Service::file(20, 'member', 90, 'danger', '');
rm_check([91] === rm_recipients(), 'owner: a report about the owner of the notice address goes to the other approved administrators (got ' . json_encode(rm_recipients()) . ')');
$GLOBALS['rw']['scheduled'] = [];
IARF_Report_Service::file(20, 'activity', 103, 'abuse', '');
rm_check([91] === rm_recipients(), 'owner: so does a report about their post in a group whose staff may not handle it');
rm_run(RM_HANDLER_HOOK);
rm_check(['member91@example.test'] === array_column($GLOBALS['rw']['mails'], 'to'), 'owner: the mail reaches the other administrator and nobody else');
$GLOBALS['rw']['scheduled'] = [];
IARF_Report_Service::file(90, 'activity', 100, 'danger', '');
rm_check([11, 12, 91] === rm_recipients(), 'owner: the reporter does not hear of their own report at the notice address');
rm_check(false === IARF_Report_Mail::send_handler((int) rw_reports()[0]['id'], 0), 'owner: a notice queued for the address is not sent to the author');

// An administrator's post in a group with staff: they may not handle it, so the notice goes to those who may.
rm_scenario();
rw_post(103, 90, 5, '<p>By an administrator</p>');
IARF_Report_Service::file(20, 'activity', 103, 'abuse', '');
rm_check([0] === rm_recipients(), 'handlers: staff who may not handle a case are not counted as told');
rm_run(RM_HANDLER_HOOK);
rm_check(['notices@example.test'] === array_column($GLOBALS['rw']['mails'], 'to'), 'handlers: that notice is sent');

rm_scenario();
IARF_Report_Service::file(20, 'message', 999, 'abuse', '');
rm_check(0 === count(rm_queued()), 'handlers: a refused report queues nothing');

/* ---------------------------------------------------------------- What the handlers are told */

rm_scenario();
rw_group(7, '<em>Gardeners</em> & friends');
rw_post(400, 10, 7, '<p>Grouped post</p>');
rw_join(7, 11, 'mod');
IARF_Report_Service::file(20, 'activity', 400, 'abuse', 'Rude to Ben.');
rm_run(RM_HANDLER_HOOK);
$notice = $GLOBALS['rw']['mails'][0] ?? [];
rm_check('member11@example.test' === ($notice['to'] ?? ''), 'notice: it is sent to the staff member');
rm_check('account' === ($notice['stream'] ?? ''), 'notice: it goes through the account stream');
rm_check('https://network.example.test/network/reports' === ($notice['link'] ?? ''), 'notice: it links to the reports page');
rm_check(str_contains((string) ($notice['content'] ?? ''), 'Harassment or abuse'), 'notice: it names the reason');
rm_check(str_contains((string) ($notice['content'] ?? ''), '&lt;em&gt;Gardeners&lt;/em&gt; &amp; friends'), 'notice: the group name is escaped, so markup in it is shown as text');
rm_check(!str_contains((string) ($notice['content'] ?? ''), 'Rude to Ben.'), 'notice: the note is not in it');
rm_check(!str_contains((string) ($notice['content'] ?? ''), 'Grouped post'), 'notice: the words reported are not in it');
rm_check(!str_contains((string) ($notice['content'] ?? ''), 'Dee Reporter'), 'notice: the reporter is not named');
rm_check(!str_contains((string) ($notice['content'] ?? ''), 'Ann Author'), 'notice: the author is not named');

// A notice whose case closes before it runs is not sent.
rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'dismiss', false, '');
rm_run(RM_HANDLER_HOOK);
rm_check(0 === count($GLOBALS['rw']['mails']), 'notice: a case dismissed before its notice runs sends nothing');

// Danger is heard of even when the case closes first, by those who look after the site and nobody else.
foreach (['gone', 'dismissed'] as $end) {
    rm_scenario();
    IARF_Report_Service::file(20, 'activity', 100, 'danger', '');
    $case = (int) rw_reports()[0]['id'];
    'gone' === $end ? bp_activity_delete(['id' => 100]) : IARF_Report_Service::decide($case, $case, 11, 'dismiss', false, '');
    rm_check($end === rw_reports()[0]['state'], "danger: the case is closed ({$end})");
    rm_run(RM_HANDLER_HOOK);
    $mails = $GLOBALS['rw']['mails'];
    rm_check(['notices@example.test'] === array_column($mails, 'to'), "danger: only the notice address is still told ({$end})");
    rm_check('A report you should read' === ($mails[0]['subject'] ?? '') && str_contains((string) ($mails[0]['content'] ?? ''), 'This report is closed already') && !str_contains((string) ($mails[0]['content'] ?? ''), 'decide on the page'), "danger: the mail says that the case is closed ({$end})");
    rm_check(str_contains((string) ($mails[0]['content'] ?? ''), 'Gardeners'), "danger: it still names the group ({$end})");
}

// A notice the mail server refuses is sent again, five times at most, a little later each time.
rm_scenario();
IARF_Report_Service::file(20, 'activity', 300, 'danger', '');
$GLOBALS['rw']['mail_result'] = false;
$delays = [];
for ($attempt = 1; $attempt <= 5; $attempt++) {
    $before = time();
    rm_run(RM_HANDLER_HOOK);
    $next = array_values(array_filter($GLOBALS['rw']['scheduled'], static fn(array $event): bool => RM_HANDLER_HOOK === $event['hook']));
    $delays[] = [] === $next ? null : (int) round(($next[0]['time'] - $before) / 60);
}
rm_check([5, 10, 20, 40, null] === $delays, 'retry: after 5, 10, 20 and 40 minutes, then no more (got ' . json_encode($delays) . ')');
rm_scenario();
IARF_Report_Service::file(20, 'activity', 300, 'danger', '');
$GLOBALS['rw']['mail_result'] = false;
rm_run(RM_HANDLER_HOOK);
$GLOBALS['rw']['mail_result'] = true;
$GLOBALS['rw']['mails'] = [];
rm_run(RM_HANDLER_HOOK);
rm_check(1 === count($GLOBALS['rw']['mails']) && [] === rm_queued(), 'retry: a second try that succeeds is the last');

// The author and the reporter are refused at send time too, whatever was queued.
rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$case = (int) rw_reports()[0]['id'];
rm_check(false === IARF_Report_Mail::send_handler($case, 10), 'notice: a notice queued for the author is not sent');
rm_check(false === IARF_Report_Mail::send_handler($case, 20), 'notice: a notice queued for the reporter is not sent');
rm_check(0 === count($GLOBALS['rw']['mails']), 'notice: nothing is sent to either of them');

/* ---------------------------------------------------------------- What the author is told */

rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', 'Dee says Ann is rude.');
$answer = IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'remove', true, "Please keep to the group rules & <b>Thank you</b>.");
rm_check(['success' => true, 'email_sent' => true] === $answer, 'author: the removal reports that the mail went');
$mail = $GLOBALS['rw']['mails'][0] ?? [];
$body = (string) ($mail['content'] ?? '');
rm_check('member10@example.test' === ($mail['to'] ?? ''), 'author: it goes to the author');
rm_check('Your post was removed' === ($mail['subject'] ?? ''), 'author: the subject says the post was removed');
rm_check(10 === (int) ($mail['target_user']->ID ?? 0), 'author: it is written for the author, in their language');
rm_check('account' === ($mail['stream'] ?? ''), 'author: it goes through the account stream');
rm_check(str_contains($body, 'Dear Ann Author,'), 'author: it greets the author by name');
rm_check(str_contains($body, 'Dec 20, 2026'), 'author: it says when the post was written');
rm_check(str_contains($body, str_repeat('x', 200) . "\u{2026}") && !str_contains($body, str_repeat('x', 201)), 'author: it shows the first 200 characters and an ellipsis');
rm_check(str_contains($body, 'Please keep to the group rules &amp; &lt;b&gt;Thank you&lt;/b&gt;.') && !str_contains($body, '<b>'), 'author: the moderator\'s message is shown as it was typed, and none of it is markup');
rm_check(!str_contains($body, 'Dee'), 'author: the reporter is not named');
rm_check(!str_contains($body, 'Dee says Ann is rude.'), 'author: the note of the report is not sent');
rm_check(!str_contains($body, 'Ivy'), 'author: the moderator is not named');
rm_check(!str_contains(strtolower($body . ' ' . ($mail['subject'] ?? '')), 'report'), 'author: nothing in it says a report was made');

rm_scenario();
IARF_Report_Service::file(20, 'activity', 201, 'spam', '');
IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'remove', true, 'Off topic here.');
rm_check('Your reply was removed' === ($GLOBALS['rw']['mails'][0]['subject'] ?? ''), 'author: a removed reply says reply');
rm_check(str_contains((string) $GLOBALS['rw']['mails'][0]['content'], 'A moderator has removed the reply you wrote on '), 'author: the body says reply');

rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'remove', false, '');
rm_check(0 === count($GLOBALS['rw']['mails']), 'author: a removal without notice sends no mail');

// A failed send is reported as one, and the ledger records it as failed.
rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$GLOBALS['rw']['mail_result'] = false;
$failed = IARF_Report_Service::decide((int) rw_reports()[0]['id'], (int) rw_reports()[0]['id'], 90, 'remove', true, 'Removed for the group.');
$GLOBALS['rw']['mail_result'] = true;
rm_check(true === $failed['success'] && false === $failed['email_sent'], 'author: a failed send answers email_sent false');
rm_check('failed' === (string) rw_db()->get_var("SELECT status FROM wp_iarf_notification_deliveries WHERE source_type = 'content_removed'"), 'author: the ledger keeps the failed send');

// Once a mail is in the ledger it is not sent again.
rm_scenario();
IARF_Report_Service::file(20, 'activity', 100, 'abuse', '');
$case = (int) rw_reports()[0]['id'];
IARF_Report_Service::decide($case, $case, 90, 'remove', true, 'Removed for the group.');
$sent_once = count($GLOBALS['rw']['mails']);
rm_check(1 === $sent_once, 'ledger: the removal sends one mail');
$again = IARF_Report_Mail::send_removed([
    'case_id' => $case,
    'author_id' => 10,
    'thing' => 'post',
    'created_at' => '2026-12-20 09:00:00',
    'words' => 'x',
    'message' => 'Again.',
]);
rm_check(true === $again && $sent_once === count($GLOBALS['rw']['mails']), 'ledger: a second send for the same case answers sent and sends nothing');

fwrite(STDOUT, "reports_mail_test: {$GLOBALS['checks']} checks, {$GLOBALS['failures']} failed\n");
exit($GLOBALS['failures'] > 0 ? 1 : 0);

/** Runs the queued notices for a hook, as the scheduler would. */
function rm_run(string $hook): void
{
    rw_run_scheduled($hook);
}
