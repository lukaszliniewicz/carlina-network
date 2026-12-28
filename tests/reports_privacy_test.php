<?php
/**
 * The personal data of reports: what a reporter can export and what an author can not, what each erasure clears and what it
 * keeps, the member-profile handler, and that the exporter and eraser are registered with WordPress under the reports group.
 *
 * Run with: php tests/reports_privacy_test.php
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
require_once __DIR__ . '/fixtures/reports-test-world.php';
require_once RW_PLUGIN . 'inc/privacy/class-personal-data-lifecycle.php';

$GLOBALS['checks'] = 0;
$GLOBALS['failures'] = 0;

function rp_check(bool $ok, string $label): void
{
    $GLOBALS['checks']++;
    if (!$ok) {
        $GLOBALS['failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

function rp_email(int $user): string
{
    return 'member' . $user . '@example.test';
}

/** The whole of an export as text, so a test can look for what must or must not be in it. */
function rp_export(int $user): string
{
    return json_encode(IARF_Personal_Data_Register::export_group('reports', rp_email($user), 1), JSON_UNESCAPED_UNICODE);
}

function rp_row(int $id): array
{
    return rw_row('wp_iarf_reports', ['id' => $id]) ?? [];
}

/** A community with a reported post, a reported member, a dismissed report and a reply, and the people who made them. */
function rp_scenario(): void
{
    rw_reset();
    rw_user(10, 'Ann Author');
    rw_user(11, 'Ben Moderator');
    rw_user(20, 'Dee Reporter');
    rw_user(21, 'Eve Member');
    rw_user(90, 'Ivy Admin', true);
    rw_group(5, 'Gardeners');
    rw_join(5, 10);
    rw_join(5, 11, 'mod');
    rw_join(5, 20);
    rw_join(5, 90);
    rw_join(5, 21);
    rw_post(100, 10, 5, '<p>Tom &amp; Jerry</p>');
    rw_post(101, 10, 5, '<p>Another post</p>');
    rw_reply(201, 21, 100, 100, '<p>Eve replies</p>');
    IARF_Report_Lifecycle::register_hooks();
    IARF_Report_Mail::register_hooks();
    $GLOBALS['rw']['cannot_view'] = [];
    rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 100, 'author_id' => 10, 'reporter_id' => 20, 'reason' => 'abuse', 'note' => 'Ann is rude to Ben.', 'words' => 'Tom & Jerry', 'context' => '', 'state' => 'open', 'closed_by' => 0, 'created_at' => '2026-12-24 08:00:00']);
    rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 100, 'author_id' => 10, 'reporter_id' => 21, 'reason' => 'spam', 'note' => 'Eve notes something.', 'words' => 'Tom & Jerry', 'context' => '', 'state' => 'open', 'closed_by' => 0, 'created_at' => '2026-12-24 09:00:00']);
    rw_db()->insert('wp_iarf_reports', ['kind' => 'member', 'thing' => '', 'object_id' => 21, 'author_id' => 21, 'reporter_id' => 20, 'reason' => 'privacy', 'note' => 'Shares an address.', 'words' => '', 'context' => '', 'state' => 'open', 'closed_by' => 0, 'created_at' => '2026-12-24 10:00:00']);
    rw_db()->insert('wp_iarf_reports', ['kind' => 'activity', 'thing' => 'post', 'object_id' => 101, 'author_id' => 10, 'reporter_id' => 20, 'reason' => 'danger', 'note' => 'Written by Dee.', 'words' => 'Another post', 'context' => '', 'state' => 'dismissed', 'closed_by' => 90, 'closed_at' => '2026-12-25 12:00:00', 'created_at' => '2026-12-24 11:00:00']);
}

/* ---------------------------------------------------------------- What a reporter can export */

rp_scenario();
$dee = rp_export(20);
rp_check(str_contains($dee, 'Ann is rude to Ben.') && str_contains($dee, 'Shares an address.') && str_contains($dee, 'Written by Dee.'), 'export: a reporter is given the notes of the reports they made');
rp_check(str_contains($dee, 'privacy') && str_contains($dee, 'dismissed'), 'export: a reporter is given the reason and the state of their reports');
rp_check(!str_contains($dee, 'Eve notes something.'), 'export: a reporter is not given another reporter\'s note');
rp_check(!str_contains($dee, 'Tom & Jerry') && !str_contains($dee, 'Tom &amp; Jerry'), 'export: a reporter is not given the words that were reported');
rp_check(!str_contains($dee, 'Ivy Admin') && !str_contains($dee, 'Ben Moderator'), 'export: a reporter is not given the names of the people who handled their reports');

// The author of a reported thing is told nothing from the reports: who reported, and what they wrote, stays with the handlers.
$ann = rp_export(10);
rp_check(!str_contains($ann, 'Ann is rude') && !str_contains($ann, 'Eve notes') && !str_contains($ann, 'Dee'), 'export: the author of a reported post is given none of the reports about it');
rp_check(!str_contains($ann, 'Tom & Jerry'), 'export: the author is not given the reported words from a report either');

$ivy = rp_export(90);
rp_check(!str_contains($ivy, 'Written by Dee.') && !str_contains($ivy, 'Ann is rude'), 'export: an administrator who closed a case is given none of its reporters\' notes');

rp_check(!str_contains(rp_export(11), 'Ann is rude'), 'export: a user with no reports of their own is given none');

/* ---------------------------------------------------------------- What each erasure clears and keeps */

rp_scenario();
$erased = IARF_Personal_Data_Register::erase_group('reports', rp_email(20), 1);
rp_check(true === $erased['done'], 'erase: the reporter\'s erasure finishes on the first page');
rp_check('' === rp_row(1)['note'] && 0 === (int) rp_row(1)['reporter_id'], 'erase: the reporter\'s note and name leave their open report');
rp_check('open' === rp_row(1)['state'] && 'abuse' === rp_row(1)['reason'], 'erase: the case itself stays open, with its reason, for the handlers');
rp_check('Eve notes something.' === rp_row(2)['note'], 'erase: another reporter\'s note is left as it was');
rp_check(0 === (int) rp_row(3)['reporter_id'] && '' === rp_row(3)['note'] && 'open' === rp_row(3)['state'], 'erase: the member report keeps its case and loses the reporter\'s note');
rp_check(true === $erased['items_retained'], 'erase: the answer says that records were kept');

rp_scenario();
IARF_Personal_Data_Register::erase_group('reports', rp_email(10), 1);
rp_check(0 === (int) rp_row(1)['author_id'] && '' === rp_row(1)['words'], 'erase: the author\'s copy of the words leaves the reports about their post');
rp_check('open' === rp_row(1)['state'] && 'open' === rp_row(2)['state'], 'erase: the open cases about the author\'s post stay open for the handlers');
rp_check(0 === (int) rp_row(4)['author_id'] && 'dismissed' === rp_row(4)['state'], 'erase: the author is cleared from the closed report too, and its decision stays');

rp_scenario();
IARF_Personal_Data_Register::erase_group('reports', rp_email(90), 1);
rp_check(0 === (int) rp_row(4)['closed_by'] && 'dismissed' === rp_row(4)['state'], 'erase: the administrator who decided a case is cleared from it, and the decision stays');

/* ---------------------------------------------------------------- The member profile handler */

rp_scenario();
$gone = IARF_Personal_Data_Register::erase_group('reports', rp_email(21), 1);
rp_check(true === $gone['done'], 'member: erasing a member finishes the reports group');
rp_check('gone' === rp_row(3)['state'] && '' === rp_row(3)['note'], 'member: a report about the erased profile closes as gone and its notes are emptied');
rp_check('' === rp_row(2)['note'] && 0 === (int) rp_row(2)['reporter_id'], 'member: the erased member\'s own report keeps its case and loses the note and the name');
rp_check('open' === rp_row(1)['state'], 'member: other open cases are untouched by another member\'s erasure');

// The handler does nothing for a page after the first, and says so.
$second_page = IARF_Personal_Data_Register::erase_group('reports', rp_email(21), 2);
rp_check(true === ($second_page['done'] ?? false) && 'gone' === rp_row(3)['state'], 'member: a later page finishes the group and does not undo the first page');

/* ---------------------------------------------------------------- Registration with WordPress */

$exporters = IARF_Personal_Data_Lifecycle::register_exporters([]);
rp_check(isset($exporters['iarf-network-reports']), 'registration: the reports group has an exporter');
$erasers = IARF_Personal_Data_Lifecycle::register_erasers([]);
rp_check(isset($erasers['iarf-network-reports']), 'registration: the reports group has an eraser');
rp_check(is_callable($exporters['iarf-network-reports']['callback']), 'registration: the exporter callback is callable');

$report_entries = array_values(array_filter(
    IARF_Personal_Data_Register::entries(),
    static fn(array $entry): bool => 'iarf_reports' === ($entry['table'] ?? '')
));
rp_check(4 === count($report_entries), 'register: four entries describe the reports table');
$members = array_map(static fn(array $entry): string => (string) ($entry['member'] ?? ''), $report_entries);
rp_check(['reporter_id', 'author_id', 'closed_by', 'object_id'] === $members, 'register: the reporter, the author, the closer and the profile are each covered');
rp_check(array_reduce($report_entries, static fn(bool $ok, array $entry): bool => $ok && 'reports' === ($entry['group'] ?? ''), true), 'register: every report entry is in the reports group');

fwrite(STDOUT, "reports_privacy_test: {$GLOBALS['checks']} checks, {$GLOBALS['failures']} failed\n");
exit($GLOBALS['failures'] > 0 ? 1 : 0);
