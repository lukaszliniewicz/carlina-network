<?php
/**
 * The list of events the Add Event window offers as a template holds only the events the person may load as one: the
 * edit-context rule decides it, with a member, an editor and an administrator checked against the same rule. The list
 * puts the person's own events first, lists a recurring series once, orders newest first, keeps to fifty lines and reads
 * no more than a bounded number of candidate rows.
 *
 * Run with: php tests/calendar_event_template_list_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';

if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['tpl'] = array(
    'approved'    => array(1, 7, 8, 50),
    'moderators'  => array(1, 50),
    'group_admin' => array(7 => array(5)),
    'group_members' => array(7 => array(5)),
);

function date_i18n( string $format, int $time ): string { return gmdate( $format, $time ); }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { unset($hook, $callback, $priority, $accepted_args); return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { unset($hook, $callback, $priority, $accepted_args); return true; }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function get_option($name, $default = false) { unset($name); return $default; }
function __($text, $domain = '') { unset($domain); return $text; }
function absint($value) { return abs((int) $value); }
function esc_sql($value) { return addslashes((string) $value); }
function iarf_user_is_approved($user_id) { return in_array((int) $user_id, $GLOBALS['tpl']['approved'], true); }
function user_can($user_id, $capability) {
    unset($capability);
    return in_array((int) $user_id, $GLOBALS['tpl']['moderators'], true);
}
function groups_is_user_admin($user_id, $group_id) {
    return in_array((int) $group_id, $GLOBALS['tpl']['group_admin'][(int) $user_id] ?? array(), true);
}
function groups_is_user_mod($user_id, $group_id) { unset($user_id, $group_id); return false; }
function groups_is_user_member($user_id, $group_id) {
    return in_array((int) $group_id, $GLOBALS['tpl']['group_members'][(int) $user_id] ?? array(), true);
}

$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wpdb']->prefix = 'wp_';

require_once $calendar . '/includes/class-iarf-cal-database.php';
require_once $calendar . '/includes/class-iarf-cal-event-templates.php';

function tpl_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar event template list test failed: {$message}\n");
        exit(1);
    }
}

function tpl_event(array $fields): object {
    return (object) ($fields + array(
        'id' => 0, 'title' => '', 'start_date' => '2027-01-01 10:00:00', 'status' => 'approved', 'created_by' => 1,
        'working_group_id' => null, 'allowed_users' => null, 'recurrence_id' => null,
    ));
}

// Approved events, and one that is in the trash. Member 7 leads group 5, so may open its events; 8 and 50 are other people.
$GLOBALS['tpl']['events'] = array(
    tpl_event(array('id' => 101, 'title' => 'Own spring', 'created_by' => 7, 'start_date' => '2027-03-01 10:00:00')),
    tpl_event(array('id' => 102, 'title' => 'Own weekly one', 'created_by' => 7, 'start_date' => '2027-02-01 18:00:00', 'recurrence_id' => 'rec-1')),
    tpl_event(array('id' => 103, 'title' => 'Own weekly two', 'created_by' => 7, 'start_date' => '2027-02-08 18:00:00', 'recurrence_id' => 'rec-1')),
    tpl_event(array('id' => 104, 'title' => 'Group study', 'created_by' => 8, 'working_group_id' => 5, 'start_date' => '2027-04-01 19:00:00')),
    tpl_event(array('id' => 105, 'title' => 'Other open lecture', 'created_by' => 8, 'start_date' => '2027-05-01 10:00:00')),
    tpl_event(array('id' => 106, 'title' => 'Restricted to others', 'created_by' => 8, 'allowed_users' => '8,9', 'start_date' => '2027-06-01 10:00:00')),
    tpl_event(array('id' => 107, 'title' => 'Trashed', 'created_by' => 1, 'status' => 'trash', 'start_date' => '2027-07-01 10:00:00')),
    tpl_event(array('id' => 108, 'title' => 'Editor own', 'created_by' => 50, 'start_date' => '2027-01-15 10:00:00')),
    tpl_event(array('id' => 109, 'title' => 'Administrator own', 'created_by' => 1, 'start_date' => '2027-01-20 10:00:00')),
    tpl_event(array('id' => 110, 'title' => 'Undated plan', 'created_by' => 8, 'start_date' => null)),
);

/**
 * Stand-in for the candidate read. It filters and orders the rows as the query does: approved, the title text, the person's
 * own events first, then newest first with undated events last.
 */
function tpl_fetch(string $search, int $user_id, int $offset, int $limit): array {
    $GLOBALS['tpl']['reads'] = ($GLOBALS['tpl']['reads'] ?? 0) + 1;
    $rows = array_values(array_filter($GLOBALS['tpl']['events'], static fn(object $row) => 'approved' === $row->status
        && ('' === $search || false !== stripos($row->title, $search))));
    usort($rows, static function (object $a, object $b) use ($user_id): int {
        $own = (int) ((int) $b->created_by === $user_id) - (int) ((int) $a->created_by === $user_id);
        if (0 !== $own) {
            return $own;
        }
        return strcmp((string) ($b->start_date ?? ''), (string) ($a->start_date ?? ''));
    });
    return array_slice($rows, $offset, $limit);
}

$titles = static fn(array $items): array => array_map(static fn(array $item) => $item['title'], $items);

// A member sees their own events, and the events of the group they lead; one line per series, newest first, own first.
$member = IARF_Cal_Event_Templates::list_for_user(7, '', 'tpl_fetch');
tpl_assert(array('Own spring', 'Own weekly two', 'Group study') === $titles($member), 'a member gets own events first, then the group they lead, one line per series: ' . implode(' | ', $titles($member)));
tpl_assert(array(101, 103, 104) === array_column($member, 'id'), 'a member gets the ids of the events they may load');
tpl_assert('Mar 2027' === $member[0]['when'], 'a listed event carries its month and year');

// An editor may open every approved event that is not in the trash: their own first, then the others newest first. The
// second 'weekly' occurrence is listed, the first is not, because the series is listed once.
$editor = IARF_Cal_Event_Templates::list_for_user(50, '', 'tpl_fetch');
tpl_assert(array('Editor own', 'Restricted to others', 'Other open lecture', 'Group study', 'Own spring', 'Own weekly two', 'Administrator own', 'Undated plan') === $titles($editor),
    'an editor gets every approved event that is not trashed, own first: ' . implode(' | ', $titles($editor)));
tpl_assert(!in_array('Trashed', $titles($editor), true), 'a trashed event is never offered');
tpl_assert(in_array(106, array_column($editor, 'id'), true), 'an editor may load an event restricted to others');
tpl_assert('TBA' === $editor[count($editor) - 1]['when'], 'an event without a date is labelled TBA');

// An administrator gets the same rule, with their own events first.
$administrator = IARF_Cal_Event_Templates::list_for_user(1, '', 'tpl_fetch');
tpl_assert(array('Administrator own', 'Restricted to others', 'Other open lecture', 'Group study', 'Own spring', 'Own weekly two', 'Editor own', 'Undated plan') === $titles($administrator),
    'an administrator gets every approved event that is not trashed, own first: ' . implode(' | ', $titles($administrator)));
tpl_assert(!in_array('Trashed', $titles($administrator), true), 'an administrator is not offered a trashed event');

// A person who is not an approved member is offered nothing, and the candidate rows are not read.
$GLOBALS['tpl']['reads'] = 0;
tpl_assert(array() === IARF_Cal_Event_Templates::list_for_user(99, '', 'tpl_fetch'), 'a visitor is offered no event');
tpl_assert(0 === $GLOBALS['tpl']['reads'], 'a visitor causes no candidate read');

// Search keeps to the title words the person typed, and the rule still holds for the matches.
$found = IARF_Cal_Event_Templates::list_for_user(7, 'weekly', 'tpl_fetch');
tpl_assert(array('Own weekly two') === $titles($found), 'a search lists only the matching events the member may load');
$found = IARF_Cal_Event_Templates::list_for_user(7, 'restricted', 'tpl_fetch');
tpl_assert(array() === $found, 'a search does not offer an event the member may not load, even when its title matches');
$found = IARF_Cal_Event_Templates::list_for_user(50, 'restricted', 'tpl_fetch');
tpl_assert(array('Restricted to others') === $titles($found), 'a search finds an event the editor may load');

// The list holds fifty lines at most.
$GLOBALS['tpl']['events'] = array();
for ($i = 1; $i <= 120; $i++) {
    $GLOBALS['tpl']['events'][] = tpl_event(array('id' => 2000 + $i, 'title' => "Event {$i}", 'created_by' => 50, 'start_date' => sprintf('2027-%02d-01 10:00:00', 1 + ($i % 12))));
}
$GLOBALS['tpl']['reads'] = 0;
$capped = IARF_Cal_Event_Templates::list_for_user(50, '', 'tpl_fetch');
tpl_assert(50 === count($capped), 'the list holds fifty lines at most');
tpl_assert($GLOBALS['tpl']['reads'] <= 2, 'the list stops reading once it has fifty lines');

// Candidates the person may not open are read only up to a bounded number of rows.
$GLOBALS['tpl']['events'] = array();
for ($i = 1; $i <= 2500; $i++) {
    $GLOBALS['tpl']['events'][] = tpl_event(array('id' => 5000 + $i, 'title' => "Closed {$i}", 'created_by' => 8, 'allowed_users' => '9', 'start_date' => '2027-01-01 10:00:00'));
}
$GLOBALS['tpl']['reads'] = 0;
tpl_assert(array() === IARF_Cal_Event_Templates::list_for_user(7, '', 'tpl_fetch'), 'a member is offered none of the events they may not open');
tpl_assert(10 === $GLOBALS['tpl']['reads'], 'the scan of candidate rows stops after 2000 rows, in chunks of 200');

echo "Calendar event template list test passed.\n";
