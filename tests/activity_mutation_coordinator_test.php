<?php
/** Focused admission checks against the real coordinator and thread fence. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
$GLOBALS['mutation_cache_events'] = [];
function wp_cache_delete($id, string $group): bool {
    $GLOBALS['mutation_cache_events'][] = [(int) $id, $group];
    return true;
}

require_once __DIR__ . '/fixtures/activity_mutation_database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/activity/class-activity-mutation-coordinator.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($label);
};
$error = static function ($value, string $code, int $status, bool $retryable = false) use ($assert): void {
    $data = is_wp_error($value) ? $value->get_error_data() : [];
    $assert(is_wp_error($value) && $value->get_error_code() === $code && ($data['status'] ?? null) === $status && ($data['retryable'] ?? null) === $retryable, 'Unexpected finite diagnostic ' . $code);
};
$lock = static fn(string $label): string => 'iarf-act-' . substr(hash('sha256', 'wp_bp_activity|' . $label), 0, 48);
$topic_label = static fn(int $group, string $title): string => 'topic|' . ($group ? 'groups|' . $group : 'activity|0') . '|' . $title;
$state = new ActivityMutationDatabaseState();
$state->rows = [
    10 => ['id' => 10, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0, 'hide_sitewide' => 1],
    11 => ['id' => 11, 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 10, 'secondary_item_id' => 10],
    12 => ['id' => 12, 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 10, 'secondary_item_id' => 11],
    20 => ['id' => 20, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0],
    21 => ['id' => 21, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0],
    30 => ['id' => 30, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 4, 'secondary_item_id' => 0],
    31 => ['id' => 31, 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 30, 'secondary_item_id' => 30],
];
$state->meta = [10 => ['iarf_topic_title' => 'Alpha'], 20 => ['iarf_topic_title' => 'Alpha'], 21 => ['iarf_topic_title' => 'Beta'], 30 => ['iarf_topic_title' => 'Alpha']];
$a = new ActivityMutationDatabase($state, 101);
$b = new ActivityMutationDatabase($state, 202);
$coordinator_a = new IARF_Activity_Mutation_Coordinator($a, 'wp_bp_activity', 'wp_bp_activity_meta');
$coordinator_b = new IARF_Activity_Mutation_Coordinator($b, 'wp_bp_activity', 'wp_bp_activity_meta');
$called = 0;
$root_reply = $coordinator_a->run_for_reply(10, 10, static function () use (&$called): string { $called++; return 'root reply'; });
$nested_reply = $coordinator_a->run_for_reply(10, 11, static function () use (&$called): string { $called++; return 'nested reply'; });
$assert($root_reply === 'root reply' && $nested_reply === 'nested reply' && $called === 2 && $state->locks === [], 'Valid root and nested replies were not admitted and released');

foreach ([[10, 31], [10, 999], [11, 11]] as [$root, $parent]) {
    $before = $called;
    $result = $coordinator_a->run_for_reply($root, $parent, static function () use (&$called): void { $called++; });
    $error($result, 'activity_thread_changed', 409);
    $assert($called === $before && $state->locks === [], 'Invalid reply entered callback or leaked lock');
}
$state->rows[11]['item_id'] = 30;
$moved = $coordinator_a->run_for_reply(10, 11, static function () use (&$called): void { $called++; });
$error($moved, 'activity_thread_changed', 409);
$assert($called === 2, 'Moved parent entered callback');
$state->rows[11]['item_id'] = 10;

$GLOBALS['mutation_cache_events'] = [];
$cache_at_callback = null;
$reply = $coordinator_a->run_for_reply(10, 11, static function () use (&$cache_at_callback): string {
    $cache_at_callback = $GLOBALS['mutation_cache_events'];
    return 'cached';
});
$assert($reply === 'cached' && $cache_at_callback === [[10, 'bp_activity'], [10, 'activity_meta'], [11, 'bp_activity'], [11, 'activity_meta']], 'Root and parent cache entries were not cleared before callback');

$state->events = [];
$existing = $coordinator_a->run_for_activity(12, static function () use ($coordinator_b, $assert, $error): string {
    $topic_called = false;
    $busy = $coordinator_b->run_for_topic(3, 'Alpha', static function () use (&$topic_called): void { $topic_called = true; });
    $error($busy, 'activity_thread_busy', 409, true);
    $assert(!$topic_called, 'Equivalent topic writer entered callback');
    $root_called = false;
    $busy = $coordinator_b->run_for_activity(10, static function () use (&$root_called): void { $root_called = true; }, null, false);
    $error($busy, 'activity_thread_busy', 409, true);
    $assert(!$root_called, 'Source root writer entered callback');
    return 'existing';
}, 'Beta');
$root_reads = array_values(array_filter($state->events, static fn(array $event): bool => $event[0] === 'ROOTS'));
$assert($existing === 'existing' && $state->locks === [], 'Existing activity did not release topic and root scopes');
$assert(count($root_reads) === 2 && $root_reads[0][4] === ['Alpha', 'Beta'] && $root_reads[0][6] === [10, 20, 21] && $root_reads[1][5] === true, 'Canonical root discovery did not cover current and replacement topics');
$gets = array_values(array_filter($state->events, static fn(array $event): bool => $event[0] === 'GET' && $event[1] === 101));
$assert(in_array($lock('10'), array_column($gets, 2), true) && in_array($lock('20'), array_column($gets, 2), true) && in_array($lock('21'), array_column($gets, 2), true), 'Affected canonical roots were not locked');

$rejected = 0;
$state->before_read = static function (string $sql, ActivityMutationDatabaseState $shared) use (&$rejected): void {
    if (str_contains($sql, 'WHERE id=12 FOR UPDATE')) {
        $shared->before_read = null;
        $shared->rows[12]['secondary_item_id'] = 10;
    }
};
$changed_tuple = $coordinator_a->run_for_activity(12, static function () use (&$rejected): void { $rejected++; });
$error($changed_tuple, 'activity_thread_changed', 409);
$assert($rejected === 0 && $state->locks === [], 'Changed source tuple entered callback');
$state->rows[12]['secondary_item_id'] = 11;

$state->before_read = static function (string $sql, ActivityMutationDatabaseState $shared): void {
    if (str_contains($sql, 'ORDER BY id FOR UPDATE') && str_contains($sql, 'activity_id=10')) {
        $shared->before_read = null;
        $shared->meta[10]['iarf_topic_title'] = 'Changed';
    }
};
$changed_topic = $coordinator_a->run_for_activity(12, static function () use (&$rejected): void { $rejected++; });
$error($changed_topic, 'activity_thread_changed', 409);
$assert($rejected === 0 && $state->locks === [], 'Changed topic entered callback');
$state->meta[10]['iarf_topic_title'] = 'Alpha';

$state->before_read = static function (string $sql, ActivityMutationDatabaseState $shared): void {
    if (str_starts_with($sql, 'SELECT DISTINCT') && str_ends_with($sql, 'FOR UPDATE')) {
        $shared->before_read = null;
        $shared->rows[22] = ['id' => 22, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0];
        $shared->meta[22]['iarf_topic_title'] = 'Alpha';
    }
};
$added_root = $coordinator_a->run_for_activity(12, static function () use (&$rejected): void { $rejected++; });
$error($added_root, 'activity_thread_changed', 409);
$assert($rejected === 0 && $state->locks === [], 'Root added during admission entered callback');
unset($state->rows[22], $state->meta[22]);

$missing = $coordinator_a->run_for_activity(999, static function () use (&$rejected): void { $rejected++; });
$error($missing, 'activity_not_found', 404);
$a->fail_next_read = true;
$failure = $coordinator_a->run_for_activity(12, static function () use (&$rejected): void { $rejected++; });
$error($failure, 'activity_thread_unavailable', 503);
$assert($rejected === 0 && $state->locks === [], 'Missing/read diagnostic entered callback or leaked locks');

$empty_called = false;
$empty = $coordinator_a->run_for_topic(3, 'Empty', static function () use (&$empty_called, $coordinator_b, $error): string {
    $empty_called = true;
    $busy = $coordinator_b->run_for_topic(3, 'Empty', static fn(): string => 'incorrect');
    $error($busy, 'activity_thread_busy', 409, true);
    return 'empty';
});
$assert($empty === 'empty' && $empty_called && $state->locks === [], 'Empty topic did not retain its title lock');
$state->meta[10]['iarf_topic_title'] = '';
$missing_topic_called = false;
$missing_topic = $coordinator_a->run_for_activity(10, static function () use (&$missing_topic_called, $state, $lock): string {
    $missing_topic_called = true;
    if (($state->locks[$lock('10')] ?? null) !== 101) throw new RuntimeException('Root lock missing');
    return 'untitled';
});
$assert($missing_topic === 'untitled' && $missing_topic_called && $state->locks === [], 'Missing title did not admit under root lock');
$state->meta[10]['iarf_topic_title'] = 'Alpha';

$thrown = $coordinator_a->run_for_reply(10, 10, static function (): void { throw new RuntimeException('callback effect uncertain'); });
$error($thrown, 'activity_mutation_uncertain', 503);
$assert(($thrown->get_error_data()['reconciliation_required'] ?? null) === true && $state->locks === [], 'Callback exception lacked reconciliation diagnostic');

$held = $coordinator_a->hold_for_activity(12);
$assert($held === true && ($state->locks[$lock('10')] ?? null) === 101, 'Activity hold did not retain canonical root');
$busy = $coordinator_b->run_for_reply(10, 10, static fn(): string => 'incorrect');
$error($busy, 'activity_thread_busy', 409, true);
$state->locks['unrelated-ambient-lock'] = 101;
IARF_Activity_Thread_Fence::release_request();
$assert($state->locks === ['unrelated-ambient-lock' => 101], 'Request cleanup released an unrelated lock');
unset($state->locks['unrelated-ambient-lock']);

$held = $coordinator_a->hold_for_activity(12, true, 'Beta');
$assert($held === true && ($state->locks[$lock($topic_label(3, 'Alpha'))] ?? null) === 101 && ($state->locks[$lock($topic_label(3, 'Beta'))] ?? null) === 101, 'Whole-topic hold did not retain both title scopes');
$busy = $coordinator_b->run_for_topic(3, 'Beta', static fn(): string => 'incorrect');
$error($busy, 'activity_thread_busy', 409, true);
IARF_Activity_Thread_Fence::release_request();
$assert($state->locks === [], 'Whole-topic request cleanup leaked scopes');

$transactions = array_filter($state->events, static fn(array $event): bool => in_array($event[0], ['START', 'COMMIT', 'ROLLBACK'], true));
$assert($transactions === [], 'Coordinator or fence controlled a transaction');
echo json_encode(['status' => 'passed', 'checks' => $checks, 'scope' => 'real Coordinator/Fence with strict two-connection SQL fake'], JSON_THROW_ON_ERROR) . "\n";
