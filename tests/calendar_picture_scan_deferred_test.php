<?php
/**
 * A restricted event's picture is checked by a background job, not by the save. A save queues one job per event, and only
 * when what the check depends on has changed. Until the job runs, an uploaded picture is held private. The job acts on the
 * check's answer as the save did, tries a failed check once more after ten minutes, and keeps a current protected copy as
 * it is, so the signed links of that copy keep working.
 *
 * The audit's decisions are not re-tested here: its tables are absent from the stand-in database, so it answers 'defer'.
 *
 * Run with: php tests/calendar_picture_scan_deferred_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
$work = sys_get_temp_dir() . '/calendar-picture-scan-' . getmypid();
$site = $work . '/site';
mkdir($site . '/uploads', 0777, true);
register_shutdown_function(static function () use ($work): void {
    if (is_dir($work)) {
        scan_tree_remove($work);
    }
});

define('ABSPATH', $site . '/');
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
define('IARF_CAL_PROTECTED_MEDIA_DIR', $work . '/protected');

$GLOBALS['scan'] = array(
    'options' => array(), 'transients' => array(), 'meta' => array(), 'attachments' => array(),
    'events' => array(), 'jobs' => array(), 'queries' => 0,
);

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '') {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function add_action(...$args) { unset($args); return true; }
function add_filter(...$args) { unset($args); return true; }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); return null; }
function __($text, $domain = '') { unset($domain); return $text; }
function get_option($name, $default = false) { return $GLOBALS['scan']['options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null) { unset($autoload); $GLOBALS['scan']['options'][$name] = $value; return true; }
function get_transient($name) { return $GLOBALS['scan']['transients'][$name] ?? false; }
function set_transient($name, $value, $ttl = 0) { unset($ttl); $GLOBALS['scan']['transients'][$name] = $value; return true; }
function delete_transient($name) { unset($GLOBALS['scan']['transients'][$name]); return true; }
function get_post_meta($id, $key = '', $single = false) {
    $value = $GLOBALS['scan']['meta'][(int) $id][$key] ?? '';
    return $single ? $value : array($value);
}
function update_post_meta($id, $key, $value) { $GLOBALS['scan']['meta'][(int) $id][$key] = $value; return true; }
function delete_post_meta($id, $key, $value = '') { unset($GLOBALS['scan']['meta'][(int) $id][$key]); return true; }
function get_post_mime_type($id) { unset($id); return 'image/jpeg'; }
function get_post_status($id) { return $GLOBALS['scan']['attachments'][(int) $id]['status'] ?? false; }
function wp_update_post($data) {
    $GLOBALS['scan']['attachments'][(int) $data['ID']]['status'] = $data['post_status'];
    return (int) $data['ID'];
}
function get_attached_file($id) { return $GLOBALS['scan']['attachments'][(int) $id]['file'] ?? false; }
function wp_basename($path) { return basename((string) $path); }
function wp_normalize_path($path) { return str_replace('\\', '/', (string) $path); }
function trailingslashit($value) { return rtrim((string) $value, '/\\') . '/'; }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_get_upload_dir() {
    return array('basedir' => ABSPATH . 'uploads', 'path' => ABSPATH . 'uploads', 'subdir' => '', 'error' => false);
}
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function absint($value) { return abs((int) $value); }
function wp_salt($scheme = 'auth') { unset($scheme); return 'test-salt'; }
function get_current_user_id() { return 0; }
function current_user_can($capability) { unset($capability); return false; }
function user_can(...$args) { unset($args); return false; }
function wp_next_scheduled($hook, $args = array()) { unset($hook, $args); return false; }
function wp_schedule_single_event(...$args) { unset($args); return true; }
function iarf_cal_bump_public_cache_version() {}
function iarf_cal_event_image_is_public($event) {
    return 'approved' === (string) $event->status && empty($event->working_group_id) && empty($event->allowed_users);
}
/** One pending job per hook and arguments, as iarf_notification_schedule_action keeps it. */
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    foreach ($GLOBALS['scan']['jobs'] as $job) {
        if ($job['hook'] === $hook && $job['args'] === $args) {
            return true;
        }
    }
    $GLOBALS['scan']['jobs'][] = array('hook' => $hook, 'args' => $args, 'delay' => (int) $delay, 'group' => $group);
    return true;
}

/** Stand-in for $wpdb: events are read from the store, and the audit's tables are absent. */
final class Scan_Test_DB {
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';

    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback('/%[sdf]/', static function ($match) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            return '%d' === $match[0] ? (string) (int) $value : "'" . $value . "'";
        }, (string) $query);
    }

    public function get_row($sql) {
        $GLOBALS['scan']['queries']++;
        if (preg_match('/FROM wp_iarf_cal_events WHERE id = (\d+)/', (string) $sql, $match)) {
            $event = $GLOBALS['scan']['events'][(int) $match[1]] ?? null;
            return $event ? clone $event : null;
        }
        return null;
    }

    public function get_results($sql) { unset($sql); $GLOBALS['scan']['queries']++; return array(); }
    public function get_col($sql) { unset($sql); $GLOBALS['scan']['queries']++; return array(); }
    public function get_var($sql) { unset($sql); $GLOBALS['scan']['queries']++; return null; }
    public function query($sql) { unset($sql); $GLOBALS['scan']['queries']++; return 0; }
}
$GLOBALS['wpdb'] = new Scan_Test_DB();

require_once $calendar . '/includes/class-iarf-cal-database.php';
require_once $calendar . '/includes/class-iarf-cal-protected-media.php';

function scan_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar picture scan test failed: {$message}\n");
        exit(1);
    }
}

function scan_event_row(array $fields): object {
    return (object) ($fields + array(
        'id' => 5, 'title' => 'Open lecture', 'event_type' => 'single', 'parent_id' => 0, 'status' => 'approved',
        'working_group_id' => null, 'allowed_users' => null, 'image_id' => 0, 'wp_post_id' => 0,
        'start_date' => '2030-01-01 10:00:00', 'created_by' => 1,
    ));
}

function scan_store(object $event): void {
    $GLOBALS['scan']['events'][(int) $event->id] = $event;
}

function scan_jobs_for(int $event_id): int {
    return count(array_filter($GLOBALS['scan']['jobs'], static fn(array $job) => $job['hook'] === IARF_Cal_Protected_Media::SCAN_HOOK && $job['args'] === array($event_id)));
}

function scan_run_pending(int $event_id): bool {
    $GLOBALS['scan']['jobs'] = array_values(array_filter($GLOBALS['scan']['jobs'], static fn(array $job) => $job['args'] !== array($event_id)));
    return IARF_Cal_Protected_Media::scan_event($event_id);
}

function scan_registry(int $attachment_id): array {
    $value = get_post_meta($attachment_id, IARF_Cal_Protected_Media::META_KEY, true);
    return is_array($value) ? $value : array();
}

function scan_tree_remove(string $path): void {
    if (is_dir($path)) {
        foreach (scandir($path) ?: array() as $entry) {
            if ('.' !== $entry && '..' !== $entry) {
                scan_tree_remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    } elseif (is_file($path)) {
        unlink($path);
    }
}

$picture = $site . '/uploads/lecture.jpg';
file_put_contents($picture, str_repeat('a', 2048));
touch($picture, time() - 3600);
$GLOBALS['scan']['attachments'][7] = array('file' => $picture, 'status' => 'inherit');
$GLOBALS['scan']['meta'][7][IARF_Cal_Protected_Media::EVENT_UPLOAD_META_KEY] = '1';
$public = scan_event_row(array('id' => 5, 'image_id' => 7));
scan_store($public);

// 1. A public event keeps its picture at once, and no check is queued for it.
IARF_Cal_Protected_Media::apply_event_save($public, true);
scan_assert(0 === count($GLOBALS['scan']['jobs']), 'saving a public event queues no check');
scan_assert('inherit' === get_post_status(7), 'a public picture stays public');

// 2. Saving the event as restricted: before the job, the picture is held and the check is queued, but not yet made.
$restricted = scan_event_row(array('id' => 5, 'image_id' => 7, 'allowed_users' => '[7]'));
$method = new ReflectionMethod(IARF_Cal_Database::class, 'picture_scan_inputs_changed');
scan_assert(true === $method->invoke(null, 5, array('allowed_users' => '[7]')), 'a change of the people an event is open to is a change the check depends on');
scan_assert(IARF_Cal_Protected_Media::apply_event_save($restricted, true) === true, 'a restricted picture queues its check');
scan_store($restricted);
scan_assert(1 === scan_jobs_for(5), 'the save queues one check for the event');
scan_assert('private' === get_post_status(7), 'until the check has run, the uploaded picture is held private');
scan_assert(file_exists($picture), 'the public file goes only as the check decides, so it is still there before the check runs');
scan_assert('' === (string) (scan_registry(7)['original_key'] ?? ''), 'no protected copy is made by the save');
$blank = IARF_Cal_Protected_Media::apply_to_event((object) array(
    'id' => 5, 'image_id' => 7, 'status' => 'approved', 'working_group_id' => null, 'allowed_users' => '[7]',
    'image_url' => 'https://example.test/uploads/lecture.jpg', 'image_sizes' => array('hero' => array('url' => 'x')), 'image_width' => 2000, 'image_height' => 1000,
));
scan_assert('' === $blank->image_url && array() === $blank->image_sizes && 0 === (int) $blank->image_width, 'the picture of a restricted event is not given out before its copy exists');

// 3. Two saves in a row share one pending check; a save that changes nothing about the picture queues nothing.
IARF_Cal_Protected_Media::apply_event_save($restricted, true);
scan_assert(1 === scan_jobs_for(5), 'two saves in a row leave one pending check');
scan_assert(false === $method->invoke(null, 5, array('title' => 'Renamed lecture')), 'a title change is not a change the check depends on');
scan_assert(false === $method->invoke(null, 5, array('status' => 'approved')), 'the same status is not a change');
scan_assert(false === $method->invoke(null, 5, array('allowed_users' => '[7]')), 'the same people are not a change');
scan_assert(true === $method->invoke(null, 5, array('image_id' => 9)), 'a new picture is a change');
scan_assert(false === IARF_Cal_Protected_Media::apply_event_save($restricted, false), 'a save that changes nothing the check depends on queues nothing');

// 4. The check runs: it makes the protected copy, notes the file it was made from, and keeps its public file as it decides.
scan_assert(true === scan_run_pending(5), 'the check runs without a failure');
scan_assert(0 === scan_jobs_for(5), 'the check leaves no pending job behind');
$registry = scan_registry(7);
scan_assert(!empty($registry['original_key']), 'the check makes the protected copy');
scan_assert(7 === (int) ($registry['source_attachment_id'] ?? 0), 'the copy notes the attachment it was made from');
scan_assert(2048 === (int) ($registry['source_size'] ?? 0) && (int) filemtime($picture) === (int) ($registry['source_mtime'] ?? -1), 'the copy notes the size and modification time of the file');
scan_assert(array_key_exists(7, get_option(IARF_Cal_Protected_Media::QUEUE_OPTION, array())), 'a new copy is queued for its derivatives');
scan_assert(file_exists($picture), 'a deferred check that does not decide removal keeps the public file');
// The derivatives are built by the queue's cron, which this test does not run: record them as built.
update_post_meta(7, IARF_Cal_Protected_Media::META_KEY, array_merge($registry, array(
    'profiles' => array('hero' => array('key' => '7/hero.webp', 'width' => 1920, 'height' => 1080)),
)));
update_option(IARF_Cal_Protected_Media::QUEUE_OPTION, array());

// 5. A current copy is not made again, and its signed links keep working: no new generation, no requeue.
$generation = $registry['generation'] ?? null;
update_option(IARF_Cal_Protected_Media::QUEUE_OPTION, array());
scan_assert(true === scan_run_pending(5), 'a second check of a current copy runs');
$after = scan_registry(7);
scan_assert(($after['generation'] ?? null) === $generation, 'a current copy keeps its generation, so its signed links keep working');
scan_assert(array() === get_option(IARF_Cal_Protected_Media::QUEUE_OPTION, array()), 'a current copy is not queued for its derivatives again');

// 6. A picture whose file has changed is copied again, and its derivatives are queued again.
file_put_contents($picture, str_repeat('b', 4096));
scan_assert(true === scan_run_pending(5), 'a check of a changed picture runs');
scan_assert(4096 === (int) (scan_registry(7)['source_size'] ?? 0), 'a changed picture is copied again and noted with its new size');
scan_assert(array_key_exists(7, get_option(IARF_Cal_Protected_Media::QUEUE_OPTION, array())), 'a copy made again is queued for its derivatives');

// 7. A check that fails once is tried again after ten minutes, and the second try succeeds.
$GLOBALS['scan']['attachments'][8] = array('file' => $work . '/missing.jpg', 'status' => 'inherit');
$GLOBALS['scan']['meta'][8][IARF_Cal_Protected_Media::EVENT_UPLOAD_META_KEY] = '1';
scan_store(scan_event_row(array('id' => 6, 'image_id' => 8, 'allowed_users' => '[7]')));
IARF_Cal_Protected_Media::apply_event_save($GLOBALS['scan']['events'][6], true);
scan_assert(false === scan_run_pending(6), 'a check whose source file is missing fails');
$retry = array_values(array_filter($GLOBALS['scan']['jobs'], static fn(array $job) => $job['args'] === array(6)));
scan_assert(1 === count($retry) && 600 === $retry[0]['delay'], 'a failed check is tried again after ten minutes');
file_put_contents($work . '/missing.jpg', str_repeat('c', 1024));
scan_assert(true === scan_run_pending(6), 'the second try succeeds');
scan_assert(!empty(scan_registry(8)['original_key']), 'the second try makes the protected copy');
scan_assert(false === get_transient(IARF_Cal_Protected_Media::SCAN_FAILURES_PREFIX . '6'), 'a check that succeeds clears its failure count');

// 8. A check that keeps failing gives up after three tries, with one line in the log.
$log = $work . '/error.log';
ini_set('error_log', $log);
$GLOBALS['scan']['attachments'][9] = array('file' => $work . '/never.jpg', 'status' => 'inherit');
scan_store(scan_event_row(array('id' => 7, 'image_id' => 9, 'allowed_users' => '[7]')));
for ($attempt = 1; $attempt <= 3; $attempt++) {
    scan_assert(false === scan_run_pending(7), "try {$attempt} of a check that cannot read its file fails");
}
scan_assert(0 === scan_jobs_for(7), 'after the third failure no further try is queued');
scan_assert(str_contains((string) file_get_contents($log), 'event 7 could not be checked after 3 tries'), 'the last failure is written to the log');
ini_set('error_log', '/dev/null');

// 9. A check for an event that no longer exists finishes without work.
scan_assert(true === IARF_Cal_Protected_Media::scan_event(99), 'a check for a deleted event finishes without work');
scan_assert(0 === scan_jobs_for(99), 'no check is left behind for a deleted event');

scan_tree_remove($work);
echo "Calendar picture scan test passed.\n";
