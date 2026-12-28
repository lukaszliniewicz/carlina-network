<?php
/** BuddyPress write admission through the real adapter, coordinator and fence. */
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

$GLOBALS['adapter_filters'] = [];
$GLOBALS['adapter_actions'] = [];
$GLOBALS['adapter_cache'] = [];
$GLOBALS['adapter_events'] = [];
$GLOBALS['adapter_reply_allowed'] = true;
$GLOBALS['adapter_participate_allowed'] = true;
$GLOBALS['adapter_favorites'] = [];
$GLOBALS['adapter_course_allowed'] = true;
$GLOBALS['adapter_tags_saved'] = [];
$GLOBALS['adapter_rest_fields'] = [];
$GLOBALS['adapter_legacy_action'] = 'favorite';
$GLOBALS['adapter_legacy_id'] = 10;
$GLOBALS['adapter_meta_mode'] = '';
function add_filter(string $name, $callback, int $priority, int $accepted): void {
    $GLOBALS['adapter_filters'][$name] = [$callback, $priority, $accepted];
}
function add_action(string $name, $callback, int $priority = 10, int $accepted = 1): void {
    $GLOBALS['adapter_actions'][$name] = [$callback, $priority, $accepted];
}
function wp_unslash(mixed $value): mixed { return is_string($value) ? stripslashes($value) : $value; }
function absint($value): int { return abs((int) $value); }
function wp_verify_nonce($nonce, string $action): bool { return in_array($action, ['bp_nouveau_activity', 'mark_favorite'], true) && $nonce === 'valid'; }
function wp_send_json_error($data = null, $status = null): void { throw new RuntimeException('json_error:' . json_encode($data) . ':' . (string) $status); }
function bp_activity_get_user_favorites($user_id): array {
    $GLOBALS['adapter_events'][] = ['FAVORITES', (int) $user_id];
    return $GLOBALS['adapter_favorites'];
}
function bp_is_current_action(string $action): bool { return $GLOBALS['adapter_legacy_action'] === $action; }
function bp_is_activity_component(): bool { return true; }
function bp_action_variable(int $index = 0) { return $index === 0 ? $GLOBALS['adapter_legacy_id'] : null; }
function bp_core_add_message(string $message, string $type = 'success'): void { $GLOBALS['adapter_events'][] = ['BP_MESSAGE', $message, $type]; }
function bp_core_redirect(string $url): void { throw new RuntimeException('redirect:' . $url); }
function wp_get_referer(): string { return 'https://example.test/network/activity/'; }
function home_url(string $path = ''): string { return 'https://example.test' . $path; }
function register_rest_route($namespace, $route, $args = []): bool { unset($namespace, $route, $args); return true; }
function register_rest_field(string $object_type, string $field, array $args): bool {
    $GLOBALS['adapter_rest_fields'][$field] = $args;
    return true;
}
final class IARF_Activity_Service {
    public function user_can_post_to_course_discussions($tags, $user_id = null): bool {
        $GLOBALS['adapter_events'][] = ['COURSE_TAGS', is_array($tags) ? implode(',', $tags) : (string) $tags, (int) $user_id];
        return $GLOBALS['adapter_course_allowed'];
    }
    public function save_activity_tags_meta(int $activity_id, $tags, bool $delete_when_empty = false): bool {
        unset($delete_when_empty);
        $GLOBALS['adapter_events'][] = ['TAGS_SAVE', $activity_id, $tags];
        $GLOBALS['adapter_tags_saved'][$activity_id] = $tags;
        return true;
    }
}
function wp_cache_delete($id, string $group): bool {
    $GLOBALS['adapter_events'][] = ['CACHE', (int) $id, $group];
    if ($group === 'bp_activity') unset($GLOBALS['adapter_cache'][(int) $id]);
    return true;
}
function buddypress(): object {
    return (object) ['activity' => (object) ['table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta']];
}
function sanitize_text_field($value): string { return trim(strip_tags((string) $value)); }
function get_current_user_id(): int { return 42; }
function iarf_user_can_reply_to_activity($activity, $user_id): bool {
    $GLOBALS['adapter_events'][] = ['REPLY_AUTH', (int) $activity->id, (int) $user_id];
    return $GLOBALS['adapter_reply_allowed'];
}
function iarf_user_can_participate_in_activity($activity, $user_id = null): bool {
    $GLOBALS['adapter_events'][] = ['PARTICIPATE', (int) $activity, (int) $user_id];
    return $GLOBALS['adapter_participate_allowed'];
}
function bp_activity_user_can_delete($activity): bool {
    $GLOBALS['adapter_events'][] = ['DELETE_AUTH', (int) $activity->id, (int) $activity->user_id];
    return (int) $activity->user_id === get_current_user_id();
}
function bp_activity_update_meta(int $id, string $key, $value): bool {
    $GLOBALS['adapter_events'][] = ['META_WRITE', $id, $key, $value];
    $GLOBALS['adapter_state']->events[] = ['META_WRITE', $id, $key, $value];
    if ($GLOBALS['adapter_meta_mode'] === 'fail') {
        $GLOBALS['wpdb']->last_error = 'fixture metadata write failure';
        return false;
    }
    if ($GLOBALS['adapter_meta_mode'] === 'conflict') {
        $GLOBALS['adapter_state']->meta[$id][$key] = [$value, 'conflicting row'];
    } else {
        $GLOBALS['adapter_state']->meta[$id][$key] = $value;
    }
    if ($GLOBALS['adapter_meta_mode'] === 'read_fail') $GLOBALS['wpdb']->fail_next_read = true;
    return true;
}
function bp_activity_delete_meta(int $id, string $key): bool {
    $GLOBALS['adapter_events'][] = ['META_DELETE', $id, $key];
    $GLOBALS['adapter_state']->events[] = ['META_DELETE', $id, $key];
    unset($GLOBALS['adapter_state']->meta[$id][$key]);
    return true;
}

#[AllowDynamicProperties]
final class BP_Activity_Activity {
    public int $id = 0;
    public function __construct(int $id) {
        $GLOBALS['adapter_events'][] = ['BP_OBJECT', $id];
        $row = $GLOBALS['adapter_cache'][$id] ?? $GLOBALS['adapter_state']->rows[$id] ?? null;
        if ($row === null) return;
        $GLOBALS['adapter_cache'][$id] = $row;
        foreach ($row as $key => $value) $this->$key = $value;
    }
}
final class AdapterRequest {
    public function __construct(private array $params) {}
    public function get_param(string $name) { return $this->params[$name] ?? null; }
}

require_once __DIR__ . '/fixtures/activity_mutation_database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/activity/class-activity-buddypress-write-adapter.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/api/class-activity-controller.php';

$checks = 0;
$assert = static function (bool $condition, string $label) use (&$checks): void {
    $checks++;
    if (!$condition) throw new RuntimeException($label);
};
$error = static function ($value, string $code, int $status, ?bool $retryable = null) use ($assert): void {
    $data = is_wp_error($value) ? $value->get_error_data() : [];
    $assert(is_wp_error($value) && $value->get_error_code() === $code && ($data['status'] ?? null) === $status && ($retryable === null || ($data['retryable'] ?? null) === $retryable), 'Unexpected finite error: ' . $code);
};
$reconcile = static function ($value) use ($assert): void {
    $data = is_wp_error($value) ? $value->get_error_data() : [];
    $assert(is_wp_error($value) && ($data['status'] ?? null) === 503 && ($data['retryable'] ?? null) === false && ($data['reconciliation_required'] ?? null) === true, 'Missing nonretryable reconciliation diagnostic');
};
$count = static function (string $kind): int {
    return count(array_filter($GLOBALS['adapter_events'], static fn(array $event): bool => $event[0] === $kind));
};
$lock = static fn(string $label): string => 'iarf-act-' . substr(hash('sha256', 'wp_bp_activity|' . $label), 0, 48);
$state = new ActivityMutationDatabaseState();
$state->rows = [
    10 => ['id' => 10, 'user_id' => 42, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0, 'hide_sitewide' => 1],
    11 => ['id' => 11, 'user_id' => 42, 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 10, 'secondary_item_id' => 10],
    20 => ['id' => 20, 'user_id' => 42, 'type' => 'activity_update', 'component' => 'groups', 'item_id' => 3, 'secondary_item_id' => 0],
    21 => ['id' => 21, 'user_id' => 42, 'type' => 'activity_comment', 'component' => 'groups', 'item_id' => 20, 'secondary_item_id' => 20],
];
$state->meta = [10 => ['iarf_topic_title' => 'Alpha'], 20 => ['iarf_topic_title' => 'Beta']];
$GLOBALS['adapter_state'] = $state;
$a = new ActivityMutationDatabase($state, 101);
$b = new ActivityMutationDatabase($state, 202);
$GLOBALS['wpdb'] = $a;
$adapter = IARF_Activity_BuddyPress_Write_Adapter::class;
$adapter::register_hooks();
$assert(array_keys($GLOBALS['adapter_filters']) === ['bp_rest_activity_create_item_permissions_check', 'bp_rest_activity_update_item_permissions_check', 'bp_rest_activity_delete_item_permissions_check', 'bp_rest_activity_update_favorite_permissions_check', 'bp_activity_delete_comment_pre'], 'Adapter did not register expected hooks');
$assert(($GLOBALS['adapter_actions']['wp_ajax_activity_mark_fav'][1] ?? null) === 0, 'Adapter did not register the AJAX favorite guard before the Nouveau handler');
$assert(($GLOBALS['adapter_actions']['bp_actions'][1] ?? null) === 9, 'Adapter did not register the legacy favorite guard before the BuddyPress handler');
$create = $GLOBALS['adapter_filters']['bp_rest_activity_create_item_permissions_check'][0];
$update = $GLOBALS['adapter_filters']['bp_rest_activity_update_item_permissions_check'][0];
$delete = $GLOBALS['adapter_filters']['bp_rest_activity_delete_item_permissions_check'][0];
$comment_delete = $GLOBALS['adapter_filters']['bp_activity_delete_comment_pre'][0];
$reply_request = new AdapterRequest(['type' => 'activity_comment', 'primary_item_id' => 10, 'secondary_item_id' => 11]);
$existing_request = new AdapterRequest(['id' => 10, 'iarf_topic_title' => 'Beta']);

$reads_before = count($state->events);
$objects_before = $count('BP_OBJECT');
$denied = new WP_Error('prior_denial', 'Already denied', ['status' => 403]);
$assert($create(false, $reply_request) === false && $create($denied, $reply_request) === $denied && $update(false, $existing_request) === false && $delete($denied, $existing_request) === $denied && count($state->events) === $reads_before && $count('BP_OBJECT') === $objects_before, 'Prior denial changed or performed a read');

$GLOBALS['adapter_events'] = [];
$valid = $create(true, $reply_request);
$assert($valid === true && ($state->locks[$lock('10')] ?? null) === 101 && $count('REPLY_AUTH') === 1, 'Valid reply did not hold its root after permission returned');
$busy = $b->prepare('SELECT GET_LOCK(%s,0)', $lock('10'));
$assert($b->get_var($busy) === 0, 'Second connection acquired request-held root');
IARF_Activity_Thread_Fence::release_request();
$assert($state->locks === [], 'Reply request root lease did not release');

foreach ([[10, 999], [10, 21]] as [$root_id, $parent_id]) {
    $GLOBALS['adapter_events'] = [];
    $result = $create(true, new AdapterRequest(['type' => 'activity_comment', 'primary_item_id' => $root_id, 'secondary_item_id' => $parent_id]));
    $error($result, 'activity_thread_changed', 409);
    $assert($count('BP_OBJECT') === 0 && $count('REPLY_AUTH') === 0 && $count('META_WRITE') === 0 && $state->locks === [], 'Missing/cross-root reply entered callback or wrote');
}
$bad_topic = $create(true, new AdapterRequest(['type' => 'activity_comment', 'primary_item_id' => 10, 'secondary_item_id' => 11, 'iarf_topic_title' => 'Different']));
$error($bad_topic, 'reply_topic_inherited', 409, false);
$assert($state->locks === [] && !isset($state->meta[11]['iarf_topic_title']), 'Create topic denial retained lease or mutated reply');
$state->locks[$lock('10')] = 202;
$GLOBALS['adapter_events'] = [];
$busy = $create(true, $reply_request);
$error($busy, 'activity_thread_busy', 409, true);
$assert($count('BP_OBJECT') === 0 && $count('REPLY_AUTH') === 0 && $count('META_WRITE') === 0 && ($state->locks[$lock('10')] ?? null) === 202, 'Busy root entered reply callback or changed lock');
unset($state->locks[$lock('10')]);

$GLOBALS['adapter_cache'][10] = $state->rows[10];
$state->rows[10]['user_id'] = 9;
foreach ([$update, $delete] as $permission) {
    $GLOBALS['adapter_cache'][10] = array_merge($state->rows[10], ['user_id' => 42]);
    $GLOBALS['adapter_events'] = [];
    $result = $permission(true, $existing_request);
    $error($result, 'rest_forbidden', 403);
    $auth = array_values(array_filter($GLOBALS['adapter_events'], static fn(array $event): bool => $event[0] === 'DELETE_AUTH'));
    $assert(count($auth) === 1 && $auth[0][2] === 9 && ($state->locks[$lock('topic|groups|3|Alpha')] ?? null) === 101 && ($state->locks[$lock('topic|groups|3|Beta')] ?? null) === 101, 'Fresh authorization or old/new title holds failed');
    IARF_Activity_Thread_Fence::release_request();
    $assert($state->locks === [], 'Existing permission leaked request holds');
}
$state->rows[10]['user_id'] = 42;
unset($GLOBALS['adapter_cache'][10]);

$deleted = true;
$assert($comment_delete(false, 10, 11, $deleted) === false && $deleted === true && $state->locks === [], 'Prior comment-delete veto changed by-reference state');
$state->locks[$lock('10')] = 202;
$deleted = true;
$blocked_delete = $comment_delete(true, 10, 11, $deleted);
$assert($blocked_delete === false && $deleted === false && ($state->locks[$lock('10')] ?? null) === 202, 'Busy comment delete failed bool/by-reference veto');
unset($state->locks[$lock('10')]);
$deleted = true;
$assert($comment_delete(true, 10, 11, $deleted) === true && $deleted === true && ($state->locks[$lock('10')] ?? null) === 101, 'Valid comment delete failed to retain root request lease');
IARF_Activity_Thread_Fence::release_request();
$assert($state->locks === [], 'Comment delete root lease did not release');

$stale = (object) array_merge($state->rows[10], ['item_id' => 99]);
$writes_before = $count('META_WRITE');
$stale_result = $adapter::update_topic('Changed', $stale);
$error($stale_result, 'activity_thread_changed', 409);
$assert(($stale_result->get_error_data()['reconciliation_required'] ?? null) === true && $count('META_WRITE') === $writes_before && $state->meta[10]['iarf_topic_title'] === 'Alpha', 'Stale structural object changed topic');

$bad_topic = $update(true, new AdapterRequest(['id' => 11, 'iarf_topic_title' => 'Different']));
$error($bad_topic, 'reply_topic_inherited', 409, false);
IARF_Activity_Thread_Fence::release_request();

$reply_object = (object) $state->rows[11];
$different = $adapter::update_topic('Different', $reply_object);
$error($different, 'reply_topic_inherited', 409);
$assert($adapter::update_topic('Alpha', $reply_object) === true && !isset($state->meta[11]['iarf_topic_title']), 'Reply accepted different title or rejected inherited title');

$root_object = (object) $state->rows[10];
$state->events = [];
$assert($adapter::update_topic('Beta', $root_object) === true && $state->meta[10]['iarf_topic_title'] === 'Beta', 'Root topic update was not verified against direct rows');
$write_index = array_search('META_WRITE', array_column($state->events, 0), true);
$read_after_write = false;
foreach ($state->events as $index => $event) {
    if ($index > $write_index && $event[0] === 'TOPIC' && $event[2] === 10 && $event[3] === true) $read_after_write = true;
}
$assert($write_index !== false && $read_after_write, 'Root topic setter skipped direct locked SQL readback after write');
$assert($adapter::update_topic('Beta', $root_object) === true, 'No-op topic setter failed');
$state->events = [];
$assert($adapter::update_topic('', $root_object) === true && !isset($state->meta[10]['iarf_topic_title']), 'Root topic deletion was not verified against direct rows');
$delete_index = array_search('META_DELETE', array_column($state->events, 0), true);
$read_after_delete = false;
foreach ($state->events as $index => $event) {
    if ($index > $delete_index && $event[0] === 'TOPIC' && $event[2] === 10 && $event[3] === true) $read_after_delete = true;
}
$assert($delete_index !== false && $read_after_delete, 'Root topic setter skipped direct locked SQL readback after delete');
$state->meta[10]['iarf_topic_title'] = 'Alpha';

$GLOBALS['adapter_meta_mode'] = 'conflict';
$conflict = $adapter::update_topic('Beta', $root_object);
$reconcile($conflict);
$assert($state->meta[10]['iarf_topic_title'] === ['Beta', 'conflicting row'], 'Duplicate conflict fixture did not retain both rows');
$GLOBALS['adapter_meta_mode'] = '';
$state->meta[10]['iarf_topic_title'] = 'Alpha';

$GLOBALS['adapter_meta_mode'] = 'fail';
$failed_write = $adapter::update_topic('Beta', $root_object);
$reconcile($failed_write);
$assert($state->meta[10]['iarf_topic_title'] === 'Alpha', 'Failed metadata write changed source rows');
$GLOBALS['adapter_meta_mode'] = '';

$GLOBALS['adapter_meta_mode'] = 'read_fail';
$failed_read = $adapter::update_topic('Beta', $root_object);
$reconcile($failed_read);
$GLOBALS['adapter_meta_mode'] = '';
$assert($state->meta[10]['iarf_topic_title'] === 'Beta' && $state->locks === [], 'Read-after-effect failure did not retain effect or release locks');

// Favorites: adding a like is participation; removing one is not.
$favorite = $GLOBALS['adapter_filters']['bp_rest_activity_update_favorite_permissions_check'][0];
$favorite_request = new AdapterRequest(['id' => 10]);
$GLOBALS['adapter_events'] = [];
$assert($favorite(false, $favorite_request) === false && $favorite($denied, $favorite_request) === $denied && $count('FAVORITES') === 0 && $count('PARTICIPATE') === 0, 'Favorite prior denial changed or performed a read');
$GLOBALS['adapter_favorites'] = [];
$GLOBALS['adapter_participate_allowed'] = false;
$GLOBALS['adapter_events'] = [];
$result = $favorite(true, $favorite_request);
$error($result, 'discussion_read_only', 403);
$assert($count('PARTICIPATE') === 1, 'Read-only favorite add did not consult the participation rule');
$GLOBALS['adapter_favorites'] = [10];
$GLOBALS['adapter_events'] = [];
$assert($favorite(true, $favorite_request) === true && $count('PARTICIPATE') === 0, 'Removing an existing like must stay allowed without the participation check');
$GLOBALS['adapter_favorites'] = [];
$GLOBALS['adapter_participate_allowed'] = true;
$GLOBALS['adapter_events'] = [];
$assert($favorite(true, $favorite_request) === true && $count('PARTICIPATE') === 1, 'A participant must still be able to add a like');
$_POST = ['nonce' => 'valid', 'id' => '10'];
$GLOBALS['adapter_participate_allowed'] = false;
$ajax_refused = false;
try { $adapter::favorite_ajax_guard(); } catch (RuntimeException $ajax_error) { $ajax_refused = str_contains($ajax_error->getMessage(), 'discussion_read_only') && str_contains($ajax_error->getMessage(), ':403'); }
$assert($ajax_refused, 'AJAX favorite add must refuse a read-only course reader with 403 discussion_read_only');
$GLOBALS['adapter_participate_allowed'] = true;
$adapter::favorite_ajax_guard();
$_POST = ['nonce' => 'invalid', 'id' => '10'];
$GLOBALS['adapter_participate_allowed'] = false;
$adapter::favorite_ajax_guard();
$_POST = [];
$GLOBALS['adapter_participate_allowed'] = true;

// BuddyPress REST course tags: a root post carrying tags for a course the
// author may only read is refused before create or update saves anything.
$course_create_request = new AdapterRequest(['type' => 'activity_update', 'tags' => ['course-1']]);
$GLOBALS['adapter_course_allowed'] = false;
$GLOBALS['adapter_events'] = [];
$result = $create(true, $course_create_request);
$error($result, 'rest_forbidden', 403);
$course_events = array_values(array_filter($GLOBALS['adapter_events'], static fn(array $event): bool => $event[0] === 'COURSE_TAGS'));
$assert(count($course_events) === 1 && $course_events[0][1] === 'course-1' && $course_events[0][2] === 42, 'BuddyPress REST create did not check the sanitised course tags for the current user');
$GLOBALS['adapter_course_allowed'] = true;
$assert($create(true, $course_create_request) === true, 'A course participant must still be able to create a course-tagged post through BuddyPress REST');
$course_update_request = new AdapterRequest(['id' => 10, 'tags' => 'course-1']);
$GLOBALS['adapter_course_allowed'] = false;
$result = $update(true, $course_update_request);
$error($result, 'rest_forbidden', 403);
$assert($state->locks === [], 'Refused BuddyPress REST retag retained a lock');
$GLOBALS['adapter_course_allowed'] = true;
$assert($update(true, $course_update_request) === true, 'A course participant must still be able to retag through BuddyPress REST update');
IARF_Activity_Thread_Fence::release_request();
$assert($state->locks === [], 'Allowed BuddyPress REST retag leaked request holds');

// The registered BuddyPress REST tags field applies the same refusal when
// BuddyPress runs field updates after its own save.
$controller = new IARF_Activity_Controller(new IARF_Activity_Service());
$controller->register_routes();
$tags_update = $GLOBALS['adapter_rest_fields']['tags']['update_callback'] ?? null;
$assert(is_callable($tags_update), 'BuddyPress REST tags field update callback was not registered');
$GLOBALS['adapter_course_allowed'] = false;
$result = $tags_update(['course-1'], (object) ['id' => 10]);
$error($result, 'rest_forbidden', 403);
$assert(!isset($GLOBALS['adapter_tags_saved'][10]), 'Refused REST tags field saved the course tag');
$GLOBALS['adapter_course_allowed'] = true;
$assert($tags_update(['course-1'], (object) ['id' => 10]) === true && ($GLOBALS['adapter_tags_saved'][10] ?? null) === ['course-1'], 'A course participant must still be able to save tags through the REST tags field');
unset($GLOBALS['adapter_tags_saved'][10]);

// Legacy favourite link: add-only like its AJAX sibling, refused at
// bp_actions priority 9 with BuddyPress's own message-and-redirect shape.
$_REQUEST = ['_wpnonce' => 'valid'];
$GLOBALS['adapter_legacy_action'] = 'favorite';
$GLOBALS['adapter_legacy_id'] = 10;
$GLOBALS['adapter_participate_allowed'] = false;
$GLOBALS['adapter_events'] = [];
$legacy_redirect = '';
try { $adapter::favorite_legacy_guard(); } catch (RuntimeException $legacy_error) { $legacy_redirect = $legacy_error->getMessage(); }
$legacy_messages = array_values(array_filter($GLOBALS['adapter_events'], static fn(array $event): bool => $event[0] === 'BP_MESSAGE'));
$assert(str_contains($legacy_redirect, 'redirect:https://example.test/network/activity/#activity-10') && count($legacy_messages) === 1 && $legacy_messages[0][2] === 'error', 'Legacy favorite link must refuse a read-only course reader with an error message and redirect back');
$GLOBALS['adapter_participate_allowed'] = true;
$GLOBALS['adapter_events'] = [];
$adapter::favorite_legacy_guard();
$assert($count('BP_MESSAGE') === 0, 'A course participant legacy favorite must reach the BuddyPress handler untouched');
$_REQUEST = ['_wpnonce' => 'invalid'];
$GLOBALS['adapter_participate_allowed'] = false;
$GLOBALS['adapter_events'] = [];
$adapter::favorite_legacy_guard();
$assert($count('BP_MESSAGE') === 0, 'An invalid legacy favorite nonce must be left for BuddyPress to refuse');
$_REQUEST = ['_wpnonce' => 'valid'];
$GLOBALS['adapter_legacy_action'] = 'spam';
$adapter::favorite_legacy_guard();
$assert($count('BP_MESSAGE') === 0, 'A non-favorite bp_actions request must be left untouched');
$GLOBALS['adapter_legacy_action'] = 'favorite';
$_REQUEST = [];
$GLOBALS['adapter_participate_allowed'] = true;

$transactions = array_filter($state->events, static fn(array $event): bool => in_array($event[0], ['START', 'COMMIT', 'ROLLBACK'], true));
$assert($transactions === [], 'Adapter, coordinator or fence controlled a transaction');
echo json_encode(['status' => 'passed', 'checks' => $checks, 'scope' => 'real BuddyPress adapter/Coordinator/Fence with strict two-connection fake'], JSON_THROW_ON_ERROR) . "\n";
