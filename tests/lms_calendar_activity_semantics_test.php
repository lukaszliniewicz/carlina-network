<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

require_once __DIR__ . '/fixtures/activity_mutation_database.php';

function wp_json_encode($value, $flags = 0): string {
    return (string) json_encode($value, (int) $flags);
}

function lms_calendar_activity_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "LMS calendar/activity semantics test failed: {$message}\n");
        exit(1);
    }
}

$root = getenv('IARF_RESOURCE_ACTIVITY_TEST_ROOT');
if (!is_string($root) || '' === $root) $root = dirname(__DIR__);
$root = realpath($root) ?: $root;
$course_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php');
$integration_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php');
$publication_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php');
$contributor_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/lms/services/class-contributor-service.php');
$activity_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/activity-core.php');
$controller_source = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php');

$resync_start = strpos($integration_source, 'public function resync_calendar_snapshots');
$resync_end = strpos($integration_source, 'private function finalize_calendar_payload', $resync_start);
lms_calendar_activity_assert(false !== $resync_start && false !== $resync_end, 'Calendar resync owner or method boundary is missing');
$resync_source = substr($integration_source, $resync_start, $resync_end - $resync_start);
lms_calendar_activity_assert(substr_count($resync_source, 'persist_calendar_payload_hash') === 0, 'partial contributor resync can overwrite the full Calendar payload hash');
lms_calendar_activity_assert(strpos($course_source, 'public function sync_publication_activity') !== false, 'course sync-only activity path is missing');
lms_calendar_activity_assert(strpos($course_source, 'if ( ! $allow_creation && ! $existing_activity_id ) return 0;') !== false, 'sync-only course activity can create a missing card');
lms_calendar_activity_assert(strpos($course_source, 'if ( $allow_creation )') !== false, 'course activity creation is not explicitly gated');
lms_calendar_activity_assert(strpos($contributor_source, 'sync_publication_activity') !== false, 'contributor reconciliation does not use sync-only activity');
lms_calendar_activity_assert(strpos($publication_source, '$previous_snapshot') !== false && strpos($publication_source, 'sync_publication_activity') !== false, 'promotion does not branch course activity on its loaded predecessor');
lms_calendar_activity_assert(strpos($publication_source, 'emit_recording_activity') !== false && strpos($publication_source, 'after the promotion transaction') !== false, 'recording activity is not post-commit');
lms_calendar_activity_assert(strpos($publication_source, "'type' => 'course_recording_added'") !== false && strpos($publication_source, "'secondary_item_id' => (int) \$revision_id") !== false, 'recording activity is not revision-idempotent');
lms_calendar_activity_assert(strpos($publication_source, "'hide_sitewide' => true") !== false && strpos($publication_source, "'iarf_activity_tags' => [ 'course-' . (int) \$course_id ]") !== false, 'recording activity scope is not hidden and course-tagged');
lms_calendar_activity_assert(strpos($publication_source, "'serialize_creation' => true") !== false && strpos($publication_source, "'ensure_activity_delivery' => true") !== false, 'recording activity is not serialized or does not replay an interrupted delivery');
lms_calendar_activity_assert(strpos($publication_source, 'author_id,source_type') !== false, 'recording activity does not load immutable Library uploader provenance');
lms_calendar_activity_assert(strpos($publication_source, "'announce_on_publish'") !== false, 'recording activity has no per-recording announcement gate');
lms_calendar_activity_assert(strpos($publication_source, '! is_array( $previous_snapshot )') !== false, 'initial publication can emit a duplicate recording activity alongside the course publication');
lms_calendar_activity_assert(strpos($activity_source, 'course_recording_added') !== false, 'recording activity type is not registered');

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private mixed $data = null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

function is_wp_error($value): bool { return $value instanceof WP_Error; }
function sanitize_key($value): string { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $value) ?? ''); }
function sanitize_text_field($value): string { return trim((string) $value); }
function wp_kses_post($value): string { return (string) $value; }
function get_current_user_id(): int { return 9; }
function __($value, $domain = null): string { return (string) $value; }
function _n($single, $plural, $number, $domain = null): string { return (int) $number === 1 ? (string) $single : (string) $plural; }
function esc_url($value): string { return (string) $value; }
function esc_html($value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function bp_core_get_userlink($user_id): string { return '<a href="/member/' . (int) $user_id . '">Recorder ' . (int) $user_id . '</a>'; }
function wp_slash($value) { return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addcslashes($value, "\\\"'\0") : $value); }
function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value); }
function wp_cache_delete($key, $group = ''): bool { return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1): bool { return true; }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1): bool {
    $GLOBALS['lms_action_sequence'] = ($GLOBALS['lms_action_sequence'] ?? 0) + 1;
    $GLOBALS['lms_action_registry'][$hook][] = ['callback' => $callback, 'priority' => (int) $priority, 'accepted_args' => (int) $accepted_args, 'sequence' => $GLOBALS['lms_action_sequence']];
    return true;
}
function has_filter($hook, $callback = false) { return false; }
function remove_filter($hook, $callback, $priority = 10): bool { return true; }

final class LMSActivitySemanticsDB {
    public string $prefix = 'wp_';
    public string $dbname = 'test';
    public string $last_error = '';
    public array $activities = [];
    public array $rows = [];
    public array $meta = [];
    public array $sql_events = [];
    public ActivityMutationDatabaseState $state;
    private ActivityMutationDatabase $strict;

    public function __construct() {
        $this->state = new ActivityMutationDatabaseState();
        $this->state->bind($this->rows, $this->meta);
        $this->strict = new ActivityMutationDatabase($this->state, 1);
    }

    private function sync_to_state(): void {
        foreach ($this->activities as $id => $row) if (is_object($row)) $this->rows[(int) $id] = get_object_vars($row);
    }
    private function sync_from_state(): void {
        foreach ($this->rows as $id => $row) if (is_array($row)) $this->activities[(int) $id] = (object) $row;
    }
    private function decode_sql_string(string $value): string { return str_replace("''", "'", $value); }
    private function raw_meta_read(string $query, array $match): array {
        $hook = $this->state->before_read;
        if ($hook !== null) $hook($query, $this->state, $this->strict);
        if ($this->strict->fail_next_read) {
            $this->strict->fail_next_read = false;
            $this->last_error = 'fixture read failure';
            throw new RuntimeException('Fixture metadata read failure');
        }
        $id = (int) $match[1];
        $key = $this->decode_sql_string($match[2]);
        $values = $this->meta[$id][$key] ?? [];
        if (!is_array($values)) $values = [$values];
        $this->sql_events[] = ['kind' => 'raw_meta_read', 'activity_id' => $id, 'key' => $key, 'locked' => !empty($match[3]), 'row_count' => count($values)];
        return array_map(static fn($value): array => ['meta_value' => $value], $values);
    }

    public function prepare($query, ...$args): string {
        $this->last_error = '';
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $prepared = $this->strict->prepare((string) $query, ...$args);
        $this->last_error = $this->strict->last_error;
        return $prepared;
    }
    public function get_var($query) {
        $sql = trim((string) $query);
        $this->last_error = '';
        $this->sync_from_state();
        if (preg_match("/^SELECT GET_LOCK\\('((?:[^']|'')*)',\\s*5\\)$/", $sql, $lock)) {
            $this->sql_events[] = ['kind' => 'legacy_get_lock_timeout', 'timeout' => 5];
            $sql = "SELECT GET_LOCK('" . $lock[1] . "',0)";
        }
        if (str_starts_with($sql, 'SELECT GET_LOCK(') || str_starts_with($sql, 'SELECT RELEASE_LOCK(')) {
            $result = $this->strict->get_var($sql);
            $this->last_error = $this->strict->last_error;
            return $result;
        }
        if (preg_match("/SELECT\\s+id\\s+FROM\\s+`?wp_bp_activity`?.*?type\\s*=\\s*'((?:''|[^'])*)'.*?secondary_item_id\\s*=\\s*(\\d+)/is", $sql, $match)) {
            $this->sync_to_state();
            $type = $this->decode_sql_string($match[1]);
            $resourceId = (int) $match[2];
            $ids = [];
            foreach ($this->rows as $id => $row) {
                if ($type === (string) ($row['type'] ?? '') && $resourceId === (int) ($row['secondary_item_id'] ?? 0) && 0 === (int) ($row['is_spam'] ?? 0)) $ids[] = (int) $id;
            }
            if ($ids) { sort($ids, SORT_NUMERIC); return (string) $ids[0]; }
            return null;
        }
        throw new RuntimeException('Unexpected scalar SQL: ' . $sql);
    }
    public function get_row($query, $output = null) {
        $sql = trim((string) $query);
        $this->last_error = '';
        if (str_starts_with($sql, 'SELECT IS_USED_LOCK(')) return $this->strict->get_row($sql, $output);
        throw new RuntimeException('Unexpected row SQL: ' . $sql);
    }
    public function get_results($query, $output = null): array {
        $sql = trim((string) $query);
        $this->last_error = '';
        $this->sync_to_state();
        if (str_contains($sql, 'free_library_item_versions')) return array_values($GLOBALS['lms_version_rows'] ?? []);
        if (preg_match("/^SELECT meta_value FROM `wp_bp_activity_meta` WHERE activity_id=(\\d+) AND meta_key='((?:[^']|'')*)' ORDER BY id( FOR UPDATE)?$/", $sql, $match)) return $this->raw_meta_read($sql, $match);
        $rows = $this->strict->get_results($sql, $output);
        $this->last_error = $this->strict->last_error;
        $this->sync_from_state();
        return $rows;
    }
}

$GLOBALS['wpdb'] = new LMSActivitySemanticsDB();
$GLOBALS['lms_version_rows'] = [];
foreach ([88, 89, 90] as $version_id) {
    $GLOBALS['lms_version_rows'][$version_id] = [
        'id' => $version_id,
        'author_id' => $version_id - 58,
        'source_type' => 'local_file',
        'source_value' => '/media/v' . $version_id . '.mp4',
        'version_role' => 'main',
        'language_code' => 'en',
        'timeline_group' => 'original',
        'readiness_status' => 'ready',
        'playback_compatible' => 1,
        'file_type' => 'video/mp4',
        'original_filename' => 'v' . $version_id . '.mp4',
    ];
}

require $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$publication = (new ReflectionClass('IARF_LMS_Publication_Service'))->newInstanceWithoutConstructor();
$identities = new ReflectionMethod($publication, 'recording_identity_set');
$identities->setAccessible(true);

$track = [
    'id' => 9001,
    'entity_type' => 'syllabus',
    'entity_id' => 42,
    'role' => 'main',
    'readiness_status' => 'ready',
    'language_code' => 'EN',
    'timeline_group' => 'Original',
    'sources' => [
        [
            'id' => 2,
            'readiness_status' => 'ready',
            'library_version_id' => 88,
            'provider' => 'library',
            'provider_ref' => 'v88',
            'source_url' => 'https://media.invalid/v88',
        ],
    ],
];
$same_track = $track;
$same_track['id'] = 9002;
$same_track['title'] = 'Metadata-only track edit';
$same_track['sources'] = array_reverse($same_track['sources']);
$same = $identities->invoke($publication, ['media_tracks' => [$track]]);
$same_reordered = $identities->invoke($publication, ['media_tracks' => [$same_track]]);
lms_calendar_activity_assert(array_keys($same) === array_keys($same_reordered), 'mutable track metadata or source row order changes recording identity');

$replacement = $track;
$replacement['sources'][0]['provider_ref'] = 'v89';
$replacement['sources'][0]['library_version_id'] = 89;
$replaced = $identities->invoke($publication, ['media_tracks' => [$replacement]]);
lms_calendar_activity_assert(!array_intersect_key($replaced, $same), 'replacement source was not detected as a new recording identity');

$ignored = [
    array_merge($track, ['role' => 'subtitle']),
    array_merge($track, ['entity_type' => 'attachment']),
    array_merge($track, ['readiness_status' => 'draft']),
    array_merge($track, ['sources' => [['readiness_status' => 'draft']]]),
    array_merge($track, ['sources' => [['readiness_status' => 'ready', 'library_version_id' => 0]]]),
];
lms_calendar_activity_assert($identities->invoke($publication, ['media_tracks' => $ignored]) === [], 'non-main/non-ready/non-syllabus tracks were not ignored');

final class IARF_LMS_Permalink_Service {
    public static function course_url($course): string { return '/network/learn/course/test-course'; }
}

final class IARF_LMS_Contributor_Service {
    public function public_actor_user_id($course_id): int { return 17; }
}

function buddypress(): object {
    return (object) ['activity' => (object) ['table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta']];
}

function bp_activity_add($args): int|false|WP_Error {
    $GLOBALS['lms_bp_activity_add_calls'][] = $args;
    $activity_id = (int) ($GLOBALS['lms_next_activity_id'] ?? 501);
    $GLOBALS['lms_next_activity_id'] = $activity_id + 1;
    $GLOBALS['lms_existing_activity_id'] = $activity_id;
    $row = (object) array_merge([
        'id' => 0,
        'is_spam' => 0,
        'user_id' => 0,
        'item_id' => 0,
        'secondary_item_id' => 0,
        'component' => '',
        'type' => '',
        'content' => '',
        'action' => '',
        'hide_sitewide' => 0,
    ], $args);
    $row->user_id = (int) $row->user_id;
    $row->item_id = (int) $row->item_id;
    $row->secondary_item_id = (int) $row->secondary_item_id;
    $row->hide_sitewide = empty($row->hide_sitewide) ? 0 : 1;
    do_action('bp_activity_before_save', $row);
    if ('' === (string) ($row->component ?? '')) return false;
    $row->id = $activity_id;
    $GLOBALS['wpdb']->activities[$activity_id] = $row;
    $GLOBALS['wpdb']->rows[$activity_id] = get_object_vars($row);
    do_action('bp_activity_after_save', $row);
    return $activity_id;
}

function bp_activity_update_meta($activity_id, $key, $value): bool {
    $GLOBALS['wpdb']->meta[(int) $activity_id][(string) $key] = wp_unslash($value);
    return true;
}

function bp_activity_delete_meta($activity_id, $key): bool {
    unset($GLOBALS['wpdb']->meta[(int) $activity_id][(string) $key]);
    return true;
}

function bp_activity_get_meta($activity_id, $key, $single = false) {
    $value = $GLOBALS['wpdb']->meta[(int) $activity_id][(string) $key] ?? '';
    if ($single && is_array($value)) return $value[0] ?? '';
    return $value;
}

function do_action($hook, ...$args): void {
    if ('iarf_new_activity' === $hook) {
        $activity_id = (int) ($args[0] ?? 0);
        $GLOBALS['lms_activity_hooks'][] = [
            'activity_id' => $activity_id,
            'tags_at_hook' => $GLOBALS['wpdb']->meta[$activity_id]['iarf_activity_tags'] ?? null,
        ];
    }
    $callbacks = $GLOBALS['lms_action_registry'][$hook] ?? [];
    usort($callbacks, static fn(array $left, array $right): int => [$left['priority'], $left['sequence']] <=> [$right['priority'], $right['sequence']]);
    foreach ($callbacks as $entry) call_user_func_array($entry['callback'], array_slice($args, 0, $entry['accepted_args']));
}

function lms_calendar_activity_before_guard_observer($activity): void {
    $GLOBALS['lms_before_save_order'][] = ['phase' => 'before_guard', 'activity_id' => (int) ($activity->id ?? 0), 'component' => (string) ($activity->component ?? '')];
}

function lms_calendar_activity_after_guard_observer($activity): void {
    $GLOBALS['lms_before_save_order'][] = ['phase' => 'after_guard', 'activity_id' => (int) ($activity->id ?? 0), 'component' => (string) ($activity->component ?? '')];
}

function lms_calendar_activity_after_save_observer($activity): void {
    $id = (int) ($activity->id ?? 0);
    $root_lock = 'iarf-act-' . substr(hash('sha256', 'wp_bp_activity|' . $id), 0, 48);
    $GLOBALS['lms_after_save_order'][] = [
        'activity_id' => $id,
        'root_admitted_before_observer' => class_exists('IARF_Activity_Thread_Fence', false) && ($GLOBALS['wpdb']->state->locks[$root_lock] ?? null) === 1,
    ];
}

function lms_calendar_activity_result_summary($result): string {
    if (is_wp_error($result)) return (string) wp_json_encode(['code' => $result->get_error_code(), 'data' => $result->get_error_data()]);
    return (string) wp_json_encode(['type' => get_debug_type($result), 'value' => is_scalar($result) ? $result : null]);
}

function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications'): bool {
    $GLOBALS['lms_scheduled_actions'][] = ['hook' => (string) $hook, 'args' => $args, 'delay' => (int) $delay, 'group' => (string) $group];
    return true;
}

$GLOBALS['lms_existing_activity_id'] = 0;
$GLOBALS['lms_next_activity_id'] = 501;
$GLOBALS['lms_bp_activity_add_calls'] = [];
$GLOBALS['lms_action_registry'] = [];
$GLOBALS['lms_action_sequence'] = 0;
$GLOBALS['lms_scheduled_actions'] = [];
$GLOBALS['lms_before_save_order'] = [];
$GLOBALS['lms_after_save_order'] = [];
$GLOBALS['lms_activity_meta'] =& $GLOBALS['wpdb']->meta;
$GLOBALS['lms_activity_hooks'] = [];
require $root . '/wp-content/plugins/iarf-network/inc/helpers.php';
$GLOBALS['lms_action_registry']['bp_activity_before_save'][] = ['callback' => 'lms_calendar_activity_before_guard_observer', 'priority' => PHP_INT_MAX - 1, 'accepted_args' => 1, 'sequence' => ++$GLOBALS['lms_action_sequence']];
$resource_service = $root . '/wp-content/plugins/iarf-network/inc/services/activity/class-resource-activity-service.php';
if (is_file($resource_service)) {
    require_once $resource_service;
    if (class_exists('IARF_Activity_Thread_Fence', false)) IARF_Activity_Thread_Fence::register_hooks();
}
$GLOBALS['lms_action_registry']['bp_activity_before_save'][] = ['callback' => 'lms_calendar_activity_after_guard_observer', 'priority' => PHP_INT_MAX, 'accepted_args' => 1, 'sequence' => ++$GLOBALS['lms_action_sequence']];
$GLOBALS['lms_action_registry']['bp_activity_after_save'][] = ['callback' => 'lms_calendar_activity_after_save_observer', 'priority' => 5, 'accepted_args' => 1, 'sequence' => ++$GLOBALS['lms_action_sequence']];
$mentions_handler = $root . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';
if (is_file($mentions_handler)) require_once $mentions_handler;

$emit = new ReflectionMethod($publication, 'emit_recording_activity');
$emit->setAccessible(true);
$previous_snapshot = [
    'course' => ['id' => 7, 'title' => 'Test Course'],
    'syllabus' => [['id' => 42, 'title' => 'First Session'], ['id' => 43, 'title' => 'Second Session']],
    'media_tracks' => [$track],
];
$replacement_snapshot = $previous_snapshot;
$replacement_snapshot['media_tracks'] = [$replacement];

lms_calendar_activity_assert(0 === $emit->invoke($publication, 7, 100, null, $replacement_snapshot), 'initial publication emitted a second recording activity');
lms_calendar_activity_assert([] === $GLOBALS['lms_bp_activity_add_calls'], 'initial publication touched BuddyPress recording activity');

$singular_id = $emit->invoke($publication, 7, 101, $previous_snapshot, $replacement_snapshot);
lms_calendar_activity_assert(501 === $singular_id, 'recording activity did not return its stable ID: ' . lms_calendar_activity_result_summary($singular_id));
lms_calendar_activity_assert(1 === count($GLOBALS['lms_bp_activity_add_calls']), 'one recording delta did not create exactly one activity');
$singular_args = $GLOBALS['lms_bp_activity_add_calls'][0];
lms_calendar_activity_assert(31 === $singular_args['user_id'], 'recording activity is not attributed to the immutable Library uploader');
lms_calendar_activity_assert(strpos($singular_args['action'], 'Recorder 31') !== false, 'recording activity action does not name the actual uploader');
lms_calendar_activity_assert(strpos($singular_args['action'], 'added a recording to') !== false, 'singular recording action is inaccurate');
lms_calendar_activity_assert(strpos($singular_args['content'], 'First Session') !== false, 'recording activity omitted the affected session');
lms_calendar_activity_assert('course-7' === $GLOBALS['lms_activity_hooks'][0]['tags_at_hook'], 'course tag was not present before iarf_new_activity');
lms_calendar_activity_assert(true === $singular_args['hide_sitewide'], 'recording activity leaked sitewide');
if (class_exists('IARF_Resource_Activity_Service', false)) {
    $resource_lock = IARF_Activity_Thread_Fence::resource_lock_name($GLOBALS['wpdb'], 'course_recording_added', 101);
    $root_lock = 'iarf-act-' . substr(hash('sha256', 'wp_bp_activity|' . $singular_id), 0, 48);
    lms_calendar_activity_assert(($GLOBALS['wpdb']->state->locks[$resource_lock] ?? null) === 1 && ($GLOBALS['wpdb']->state->locks[$root_lock] ?? null) === 1, 'recording factory did not retain resource and root admission across delivery');
    lms_calendar_activity_assert([['phase' => 'before_guard', 'activity_id' => 0, 'component' => 'iarf_rich_media'], ['phase' => 'after_guard', 'activity_id' => 0, 'component' => 'iarf_rich_media']] === array_slice($GLOBALS['lms_before_save_order'], 0, 2) && ['activity_id' => $singular_id, 'root_admitted_before_observer' => true] === ($GLOBALS['lms_after_save_order'][0] ?? null), 'recording primary did not pass before-save at ID zero and then reach after-save with assigned ID/root admitted');
}

$GLOBALS['lms_activity_meta'][501]['_iarf_new_activity_dispatched'] = '';
$recovered_id = $emit->invoke($publication, 7, 101, $previous_snapshot, $replacement_snapshot);
lms_calendar_activity_assert(501 === $recovered_id, 'interrupted recording activity delivery lost stable identity');
lms_calendar_activity_assert(1 === count($GLOBALS['lms_bp_activity_add_calls']), 'interrupted delivery recovery created a duplicate activity');
lms_calendar_activity_assert(2 === count($GLOBALS['lms_activity_hooks']), 'interrupted delivery was not replayed');

$retry_id = $emit->invoke($publication, 7, 101, $previous_snapshot, $replacement_snapshot);
lms_calendar_activity_assert(501 === $retry_id, 'recording activity retry lost stable identity');
lms_calendar_activity_assert(1 === count($GLOBALS['lms_bp_activity_add_calls']), 'recording activity retry created a duplicate');
lms_calendar_activity_assert(2 === count($GLOBALS['lms_activity_hooks']), 'completed recording activity retry re-fired the new-activity hook');

$silent_replacement = $replacement;
$silent_replacement['announce_on_publish'] = false;
$silent_snapshot = $previous_snapshot;
$silent_snapshot['media_tracks'] = [$silent_replacement];
lms_calendar_activity_assert(0 === $emit->invoke($publication, 7, 103, $previous_snapshot, $silent_snapshot), 'silent recording update still emitted activity');
lms_calendar_activity_assert(1 === count($GLOBALS['lms_bp_activity_add_calls']), 'silent recording update created a feed post');
lms_calendar_activity_assert(2 === count($GLOBALS['lms_activity_hooks']), 'silent recording update triggered notification delivery');

$second_recording = $replacement;
$second_recording['entity_id'] = 43;
$second_recording['sources'][0]['library_version_id'] = 90;
$second_recording['sources'][0]['provider_ref'] = 'v90';
$second_recording['sources'][0]['source_url'] = 'https://media.invalid/v90';
$plural_snapshot = $previous_snapshot;
$plural_snapshot['media_tracks'] = [$replacement, $second_recording];
$GLOBALS['lms_existing_activity_id'] = 0;
$GLOBALS['lms_next_activity_id'] = 502;
$plural_id = $emit->invoke($publication, 7, 102, $previous_snapshot, $plural_snapshot);
lms_calendar_activity_assert(502 === $plural_id, 'plural recording activity did not publish');
$plural_args = $GLOBALS['lms_bp_activity_add_calls'][1];
lms_calendar_activity_assert(31 === $plural_args['user_id'], 'plural recording activity does not retain an actual uploader as its BuddyPress actor');
lms_calendar_activity_assert(strpos($plural_args['action'], 'Recorder 31') !== false && strpos($plural_args['action'], 'Recorder 32') !== false, 'plural recording action does not name all actual uploaders');
lms_calendar_activity_assert(strpos($plural_args['action'], 'added 2 recordings to') !== false, 'plural recording action is inaccurate');
lms_calendar_activity_assert(strpos($plural_args['content'], 'First Session') !== false && strpos($plural_args['content'], 'Second Session') !== false, 'plural recording activity omitted affected sessions');

if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller {}
}
require $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php';
$controller = (new ReflectionClass('IARF_Cal_REST_Events_Controller'))->newInstanceWithoutConstructor();
$simple_equal = new ReflectionMethod($controller, 'simple_event_schedule_equal');
$simple_equal->setAccessible(true);
$before = ['id' => 4, 'title' => 'Old', 'start_date' => '2026-09-01 10:00:00', 'end_date' => '2026-09-01 11:00:00', 'event_timezone' => 'Europe/Warsaw'];
lms_calendar_activity_assert($simple_equal->invoke($controller, $before, array_merge($before, ['title' => 'Renamed'])) === true, 'simple title-only edit changed schedule');
lms_calendar_activity_assert($simple_equal->invoke($controller, $before, array_merge($before, ['start_date' => '2026-09-01 10:01:00'])) === false, 'simple start edit did not change schedule');
lms_calendar_activity_assert($simple_equal->invoke($controller, $before, array_merge($before, ['end_date' => '2026-09-01 11:01:00'])) === false, 'simple end edit did not change schedule');
lms_calendar_activity_assert($simple_equal->invoke($controller, $before, array_merge($before, ['event_timezone' => 'UTC'])) === false, 'simple timezone edit did not change schedule');

$multi_equal = new ReflectionMethod($controller, 'multisession_schedule_equal');
$multi_equal->setAccessible(true);
$sessions = [
    ['id' => 11, 'title' => 'One', 'start_date' => '2026-09-01 10:00:00', 'end_date' => '2026-09-01 11:00:00', 'event_timezone' => 'UTC'],
    ['id' => 12, 'title' => 'Two', 'start_date' => '2026-09-02 10:00:00', 'end_date' => '2026-09-02 11:00:00', 'event_timezone' => 'UTC'],
];
lms_calendar_activity_assert($multi_equal->invoke($controller, $sessions, array_reverse($sessions)) === true, 'multi-session reorder changed schedule');
lms_calendar_activity_assert($multi_equal->invoke($controller, $sessions, [array_merge($sessions[0], ['title' => 'Renamed']), $sessions[1]]) === true, 'multi-session title-only edit changed schedule');
lms_calendar_activity_assert($multi_equal->invoke($controller, $sessions, [array_merge($sessions[0], ['start_date' => '2026-09-01 10:30:00']), $sessions[1]]) === false, 'multi-session time edit did not change schedule');
lms_calendar_activity_assert($multi_equal->invoke($controller, $sessions, [$sessions[0]]) === false, 'multi-session removal did not change schedule');
lms_calendar_activity_assert($multi_equal->invoke($controller, $sessions, array_merge($sessions, [['start_date' => '2026-09-03 10:00:00', 'end_date' => '2026-09-03 11:00:00', 'event_timezone' => 'UTC']])) === false, 'multi-session addition did not change schedule');
lms_calendar_activity_assert($multi_equal->invoke($controller, $sessions, [array_merge($sessions[0], ['event_timezone' => 'Europe/Warsaw']), $sessions[1]]) === false, 'multi-session timezone edit did not change schedule');
lms_calendar_activity_assert(strpos($controller_source, '$schedule_changed') !== false && strpos($controller_source, 'simple_event_schedule_equal') !== false && strpos($controller_source, 'multisession_schedule_equal') !== false, 'REST activity call sites are not schedule-gated');

echo "LMS calendar/activity semantics test passed.\n";
