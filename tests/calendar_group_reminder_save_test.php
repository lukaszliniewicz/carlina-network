<?php
/**
 * A save writes the group reminder rule only as a group admin sets it. A member's copy of the request is dropped, and
 * a group change clears the previous group's rule unless an admin of the new group sets one in the same save.
 *
 * Run with: php tests/calendar_group_reminder_save_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

$GLOBALS['save_test'] = array('user' => 0);

function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function get_current_user_id() { return (int) $GLOBALS['save_test']['user']; }
/** User 5 administers group 10, user 6 administers group 11, and user 7 is an ordinary member of both. */
function groups_is_user_admin($user_id, $group_id) {
    return (5 === (int) $user_id && 10 === (int) $group_id) || (6 === (int) $user_id && 11 === (int) $group_id);
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function save_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar group reminder save test failed: {$message}\n");
        exit(1);
    }
}

function stored_event(int $group_id): object {
    return (object) array('id' => 9, 'working_group_id' => $group_id);
}

// A member's copy of the request is dropped, so the admin's stored rule is not replaced.
$GLOBALS['save_test']['user'] = 7;
$result = IARF_Cal_Database::group_reminder_columns_for_save(
    array('working_group_id' => 10, 'group_reminder_choice' => 'all'),
    stored_event(10),
    true,
    'all'
);
save_assert(!array_key_exists('group_reminder_choice', $result) && !array_key_exists('group_reminder_by_admin', $result), 'A member must not write a group reminder rule.');

// A member cannot set a rule on a new event either.
$result = IARF_Cal_Database::group_reminder_columns_for_save(
    array('working_group_id' => 10, 'group_reminder_choice' => 'all'),
    null,
    true,
    'all'
);
save_assert(!array_key_exists('group_reminder_choice', $result), 'A member must not set a rule on a new event.');

// An admin sets the rule, and it is recorded with the admin's ID.
$GLOBALS['save_test']['user'] = 5;
$result = IARF_Cal_Database::group_reminder_columns_for_save(
    array('working_group_id' => 10, 'group_reminder_choice' => '1440'),
    stored_event(10),
    true,
    '1440'
);
save_assert('1440' === ($result['group_reminder_choice'] ?? null) && 1 === ($result['group_reminder_by_admin'] ?? null), 'An admin must set the rule.');

// An admin clears the rule with an empty choice.
$result = IARF_Cal_Database::group_reminder_columns_for_save(
    array('working_group_id' => 10, 'group_reminder_choice' => ''),
    stored_event(10),
    true,
    ''
);
save_assert(array_key_exists('group_reminder_choice', $result) && null === $result['group_reminder_choice'] && 0 === $result['group_reminder_by_admin'], 'An admin must be able to clear the rule.');

// A save that does not touch the rule leaves it alone.
$result = IARF_Cal_Database::group_reminder_columns_for_save(array('title' => 'Renamed'), stored_event(10), false, null);
save_assert(!array_key_exists('group_reminder_choice', $result) && !array_key_exists('group_reminder_by_admin', $result), 'A save without the rule must not change it.');

// Moving the event to another group clears the old group's rule, even when no choice is sent.
$result = IARF_Cal_Database::group_reminder_columns_for_save(array('working_group_id' => 11), stored_event(10), false, null);
save_assert(array_key_exists('group_reminder_choice', $result) && null === $result['group_reminder_choice'], 'A group change must clear the previous group rule.');
save_assert(array_key_exists('group_reminder_by_admin', $result) && 0 === $result['group_reminder_by_admin'], 'A group change must clear the mark of the previous rule.');

// The old group's admin cannot carry the rule into the new group.
$result = IARF_Cal_Database::group_reminder_columns_for_save(
    array('working_group_id' => 11, 'group_reminder_choice' => 'all'),
    stored_event(10),
    true,
    'all'
);
save_assert(null === $result['group_reminder_choice'] && 0 === $result['group_reminder_by_admin'], 'An admin of the old group must not set a rule for the new one.');

// An admin of the new group may set the rule in the same save as the move.
$GLOBALS['save_test']['user'] = 6;
$result = IARF_Cal_Database::group_reminder_columns_for_save(
    array('working_group_id' => 11, 'group_reminder_choice' => 'all'),
    stored_event(10),
    true,
    'all'
);
save_assert('all' === ($result['group_reminder_choice'] ?? null) && 1 === ($result['group_reminder_by_admin'] ?? null), 'An admin of the new group must set the rule.');

echo "Calendar group reminder save test passed.\n";
