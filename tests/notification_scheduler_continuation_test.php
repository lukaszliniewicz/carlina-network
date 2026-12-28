<?php
/** A running worker must be able to defer itself without disappearing from the queue. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['actions'] = [];
$GLOBALS['next_action_id'] = 1;
$GLOBALS['test_now'] = 1000;
$GLOBALS['deadlines'] = [42 => 1060];
$GLOBALS['rows'] = [42 => true];

class BP_Activity_Activity {
    public int $id = 0;
    public string $type = 'activity_comment';
    public function __construct(int $id) { $this->id = isset($GLOBALS['rows'][$id]) ? $id : 0; }
}
function add_action(...$args) {}
function apply_filters($hook, $value) { return $hook === 'iarf_notification_now' ? $GLOBALS['test_now'] : $value; }
function bp_activity_get_meta($id, $key, $single = true) { return $GLOBALS['deadlines'][$id] ?? 0; }
function as_has_scheduled_action($hook, $args = null, $group = '') {
    // Match the installed Action Scheduler API, including the current worker.
    foreach ($GLOBALS['actions'] as $action) {
        if ($action['hook'] === $hook && $action['args'] === $args && $action['group'] === $group
            && in_array($action['status'], ['pending', 'in-progress'], true)) return true;
    }
    return false;
}
function as_get_scheduled_actions($query, $format = 'OBJECT') {
    check($format === 'ids', 'The queue check must not hydrate action objects.');
    check($query['status'] === 'pending', 'Only pending successors may suppress scheduling.');
    check(($query['per_page'] ?? 0) === 1, 'Queue lookup must be bounded.');
    $ids = [];
    foreach ($GLOBALS['actions'] as $id => $action) {
        if ($action['hook'] === $query['hook'] && $action['args'] === $query['args']
            && $action['group'] === $query['group'] && $action['status'] === $query['status']) $ids[] = $id;
    }
    return array_slice($ids, 0, $query['per_page']);
}
function as_schedule_single_action($timestamp, $hook, $args = [], $group = '', $unique = false) {
    check($unique === false, 'Hook-level uniqueness would discard continuations and distinct payloads.');
    $id = $GLOBALS['next_action_id']++;
    $GLOBALS['actions'][$id] = compact('timestamp', 'hook', 'args', 'group') + ['status' => 'pending'];
    return $id;
}
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function pending(): array {
    return array_filter($GLOBALS['actions'], fn($action) => $action['status'] === 'pending');
}
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';

// The production failure: the reply hook starts after three seconds, but the
// publication window is sixty seconds. as_has_scheduled_action sees itself.
$hook = 'iarf_async_reply_notification';
$args = [42, 0];
$running_id = as_schedule_single_action(time(), $hook, $args, 'iarf-notifications');
$GLOBALS['actions'][$running_id]['status'] = 'in-progress';
check(as_has_scheduled_action($hook, $args, 'iarf-notifications'), 'Fixture must reproduce the running-action collision.');
check(iarf_notification_defer_until_activity_quiet(42, $hook, $args) === 'deferred', 'Early worker must defer.');
check(count(pending()) === 1, 'Running reply worker must enqueue a pending successor, not silently disappear.');
$successor_id = array_key_first(pending());
check(pending()[$successor_id]['timestamp'] >= time() + 59, 'Successor must respect the remaining quiet period.');

// Duplicate publisher calls coalesce pending work, while unrelated payloads,
// groups, and hooks are independent. Completed jobs do not block new work.
iarf_notification_schedule_action($hook, $args, 60);
check(count(pending()) === 1, 'An identical pending successor must be deduplicated.');
iarf_notification_schedule_action($hook, [43, 0], 60);
iarf_notification_schedule_action($hook, $args, 60, 'another-group');
iarf_notification_schedule_action('iarf_async_mention_scan', [42], 60);
check(count(pending()) === 4, 'Different arguments, groups and hooks must not be conflated.');
$GLOBALS['actions'] = [$successor_id => $GLOBALS['actions'][$successor_id]];
$GLOBALS['actions'][$successor_id]['status'] = 'in-progress';

// Editing again while waiting must defer the same payload a second time.
$GLOBALS['test_now'] = 1060;
$GLOBALS['deadlines'][42] = 1120;
check(iarf_notification_defer_until_activity_quiet(42, $hook, $args) === 'deferred', 'A later edit extends the quiet period.');
check(count(pending()) === 1, 'A second deferral must also leave a successor.');
$GLOBALS['test_now'] = 1120;
$count = count($GLOBALS['actions']);
check(iarf_notification_defer_until_activity_quiet(42, $hook, $args) === 'ready', 'Worker becomes ready at the deadline.');
check(count($GLOBALS['actions']) === $count, 'Ready worker does not reschedule.');
unset($GLOBALS['rows'][42]);
check(iarf_notification_defer_until_activity_quiet(42, $hook, $args) === 'missing', 'Deleted activities must not be delivered or rescheduled.');
check(count($GLOBALS['actions']) === $count, 'Deleted activity leaves the queue untouched.');
foreach ($GLOBALS['actions'] as &$action) $action['status'] = 'complete';
unset($action);
iarf_notification_schedule_action($hook, $args, 60);
check(count(pending()) === 1, 'Completed jobs cannot suppress new work.');
echo "Notification scheduler continuation tests passed.\n";
