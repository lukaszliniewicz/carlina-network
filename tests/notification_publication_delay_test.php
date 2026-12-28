<?php

/** Focused publication quiet-window and fresh-source worker contract checks. */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['rows'] = [];
$GLOBALS['meta'] = [];
$GLOBALS['hooks'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['test_now'] = 1000;

#[AllowDynamicProperties]
class BP_Activity_Activity {
    public int $id = 0;

    public function __construct(int $id) {
        foreach ($GLOBALS['rows'][$id] ?? [] as $key => $value) {
            $this->{$key} = $value;
        }
    }
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['hooks'][$hook][] = $callback;
}
function apply_filters($hook, $value) {
    return 'iarf_notification_now' === $hook ? (int) $GLOBALS['test_now'] : $value;
}
function bp_activity_get_meta($id, $key, $single = true) {
    return $GLOBALS['meta'][(int) $id][$key] ?? '';
}
function bp_activity_update_meta($id, $key, $value) {
    $GLOBALS['meta'][(int) $id][$key] = $value;
    return true;
}
function bp_activity_delete_meta($id, $key) {
    unset($GLOBALS['meta'][(int) $id][$key]);
    return true;
}
function sanitize_key($value) { return strtolower((string) $value); }
function wp_next_scheduled($hook, $args = []) { return false; }
function wp_schedule_single_event($timestamp, $hook, $args = []) {
    $GLOBALS['scheduled'][] = ['timestamp' => (int) $timestamp, 'hook' => $hook, 'args' => $args];
    return true;
}
function as_has_scheduled_action($hook, $args = [], $group = '') { return false; }
function as_schedule_single_action($timestamp, $hook, $args = [], $group = '', $unique = false) {
    $GLOBALS['scheduled'][] = ['timestamp' => (int) $timestamp, 'hook' => $hook, 'args' => $args, 'group' => $group];
    return true;
}
function as_schedule_recurring_action(...$args) { return true; }
function user_can($user_id, $capability) { return false; }
function bp_activity_find_mentions($content) { return $GLOBALS['current_mentions'] ?? []; }
function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

$inc = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/';
require $inc . 'delivery.php';
require $inc . 'handlers-mentions.php';

$GLOBALS['rows'][42] = [
    'id' => 42,
    'user_id' => 7,
    'type' => 'activity_update',
    'component' => 'activity',
    'item_id' => 0,
    'content' => 'Initial body',
];

// Generic BuddyPress creation initializes one deadline when the same object is
// observed by before_save and after_save.
$before_save = $GLOBALS['hooks']['bp_activity_before_save'][0];
$after_save = $GLOBALS['hooks']['bp_activity_after_save'][0];
$new_activity = new BP_Activity_Activity(0);
$before_save($new_activity);
$new_activity->id = 42;
$after_save($new_activity);
$first_deadline = bp_activity_get_meta(42, IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META, true);
check($first_deadline === 1060, 'Generic creation must set a 60 second publication deadline.');
$GLOBALS['test_now'] = 1010;
$existing_activity = new BP_Activity_Activity(42);
$before_save($existing_activity);
$after_save($existing_activity);
check(bp_activity_get_meta(42, IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META, true) === $first_deadline, 'Automatic later saves must not extend the deadline.');

// A legacy root with no marker is not treated as a new object merely because
// it reaches after_save; a new reply gets its own deadline and leaves the root
// deadline untouched.
$GLOBALS['rows'][43] = array_merge($GLOBALS['rows'][42], [ 'id' => 43 ]);
$legacy_root = new BP_Activity_Activity(43);
$before_save($legacy_root);
$after_save($legacy_root);
check(!isset($GLOBALS['meta'][43][IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META]), 'Legacy existing activities must not gain a marker.');
$GLOBALS['meta'][43][IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META] = 1120;
$GLOBALS['rows'][44] = array_merge($GLOBALS['rows'][42], [ 'id' => 44, 'type' => 'activity_comment', 'item_id' => 43 ]);
$reply = new BP_Activity_Activity(0);
$before_save($reply);
$reply->id = 44;
$after_save($reply);
check(bp_activity_get_meta(44, IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META, true) === 1070, 'Replies must receive their own final publication deadline.');
$root_before_bump = bp_activity_get_meta(43, IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META, true);
$before_save($legacy_root);
$after_save($legacy_root);
check(bp_activity_get_meta(43, IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META, true) === $root_before_bump, 'Root timestamp saves must not extend the existing marker.');

// The actual mention scan worker defers before processed state or transport
// work, using the remaining time and the current activity id as its payload.
$GLOBALS['meta'][42][IARF_NOTIFICATION_PUBLICATION_NOT_BEFORE_META] = 900;
$GLOBALS['rows'][42]['content'] = 'Persisted edit before final refresh';
iarf_notification_mark_activity_publication_quiet(42);
$GLOBALS['scheduled'] = [];
$state = iarf_notification_defer_until_activity_quiet(42, 'iarf_async_mention_scan', [42]);
check($state === 'deferred', 'A worker between update persistence and final refresh must observe the early deadline.');

$GLOBALS['scheduled'] = [];
$state = iarf_notification_defer_until_activity_quiet(42, 'iarf_async_mention_scan', [42]);
check($state === 'deferred', 'A worker before the deadline must defer.');
check(count($GLOBALS['scheduled']) === 1 && $GLOBALS['scheduled'][0]['timestamp'] >= time() + 49, 'Deferred work must use the remaining quiet-window delay.');
check(!isset($GLOBALS['meta'][42]['iarf_processed_mentions']), 'Early work must not write processed mention state.');

$scan = $GLOBALS['hooks']['iarf_async_mention_scan'][0];
$scan(42);
check(!isset($GLOBALS['meta'][42]['iarf_processed_mentions']), 'The actual early mention scan must remain side-effect free.');

// A batch queued from an older content snapshot cannot notify a removed
// mention after the activity has been edited.
$GLOBALS['rows'][42]['content'] = 'Edited body without the old mention';
$GLOBALS['current_mentions'] = [];
$batch_targets = iarf_mention_batch_targets_current(new BP_Activity_Activity(42), [9], 'new_at_mention');
check($batch_targets === [], 'Edited content must remove stale standard mention recipients.');

unset($GLOBALS['rows'][42]);
$scheduled_before_missing = count($GLOBALS['scheduled']);
check(
    iarf_notification_defer_until_activity_quiet(42, 'iarf_async_mention_scan', [42]) === 'missing',
    'A deleted source must stop the queued worker without scheduling or transport.'
);
check(count($GLOBALS['scheduled']) === $scheduled_before_missing, 'A deleted source must not enqueue a replacement job.');

echo "Publication notification delay tests passed.\n";
