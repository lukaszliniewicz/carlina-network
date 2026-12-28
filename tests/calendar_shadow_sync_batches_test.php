<?php
/**
 * "Run Synchronization" goes through the Calendar events in batches with a cursor and reports its progress, so that it can
 * be continued. A shadow post that already matches its event is not written again, and a session, or an event in a status
 * the synchronization has never covered, is not touched.
 *
 * Run with: php tests/calendar_shadow_sync_batches_test.php
 */
declare(strict_types=1);
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
        $datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
        if ( false === $datetime ) return gmdate( $format, 0 );
        $datetime->setTimezone( new DateTimeZone( 'Europe/Warsaw' ) );
        return $datetime->format( $format );
    }
}

$root = dirname(__DIR__);
define('ABSPATH', $root . '/');
define('DAY_IN_SECONDS', 86400);
define('MINUTE_IN_SECONDS', 60);

$GLOBALS['sync_batch'] = ['posts' => [], 'writes' => [], 'thumbnails' => []];

class WP_Error {
    public function __construct($code = '', $message = '', $data = null) { unset($code, $message, $data); }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function add_action(...$args) { unset($args); return true; }
function add_filter(...$args) { unset($args); return true; }
function get_option($name, $default = false) { unset($name); return $default; }
function wp_trim_words($text, $num_words = 55, $more = null) { unset($num_words, $more); return (string) $text; }
function get_post($post_id) { return $GLOBALS['sync_batch']['posts'][(int) $post_id] ?? null; }
function wp_update_post($post_data, $wp_error = false) {
    unset($wp_error);
    $id = (int) $post_data['ID'];
    $GLOBALS['sync_batch']['writes'][] = 'update ' . $id;
    $GLOBALS['sync_batch']['posts'][$id] = (object) array_merge((array) ($GLOBALS['sync_batch']['posts'][$id] ?? []), $post_data, ['ID' => $id]);
    return $id;
}
function wp_insert_post($post_data, $wp_error = false) {
    unset($wp_error);
    $id = $GLOBALS['sync_batch']['next_insert'] ?? 500;
    $GLOBALS['sync_batch']['next_insert'] = $id + 1;
    $GLOBALS['sync_batch']['writes'][] = 'insert ' . $id;
    $GLOBALS['sync_batch']['posts'][$id] = (object) array_merge($post_data, ['ID' => $id]);
    return $id;
}
function get_post_thumbnail_id($post_id) { return $GLOBALS['sync_batch']['thumbnails'][(int) $post_id] ?? 0; }
function set_post_thumbnail($post_id, $image_id) { $GLOBALS['sync_batch']['thumbnails'][(int) $post_id] = (int) $image_id; return true; }
function delete_post_thumbnail($post_id) { unset($GLOBALS['sync_batch']['thumbnails'][(int) $post_id]); return true; }
// The rule of the calendar helpers: approved, not a group event, and not restricted to listed users.
function iarf_cal_event_image_is_public($event) {
    return 'approved' === (string) ($event->status ?? '') && empty($event->working_group_id) && empty($event->allowed_users);
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, updated_at TEXT NOT NULL DEFAULT '', title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, created_at TEXT, slug TEXT, wp_post_id INTEGER NOT NULL DEFAULT 0, image_id INTEGER NOT NULL DEFAULT 0, online_link TEXT, all_day INTEGER NOT NULL DEFAULT 0);
SQL);
$GLOBALS['wpdb'] = $db;

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function sync_batch_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar shadow sync batch test failed: {$message}\n");
        exit(1);
    }
}

$created = '2026-03-01 09:00:00';
$events = [
    ['id' => 1, 'title' => 'Open lecture', 'slug' => 'open-lecture', 'status' => 'approved', 'wp_post_id' => 101],
    ['id' => 2, 'title' => 'Board day', 'slug' => 'board-day', 'status' => 'approved', 'wp_post_id' => 102],
    ['id' => 3, 'title' => 'Board day, session one', 'slug' => 'board-day-session', 'status' => 'approved', 'event_type' => 'session', 'parent_id' => 2, 'wp_post_id' => 0],
    ['id' => 4, 'title' => 'Draft of a talk', 'slug' => 'talk', 'status' => 'pending', 'wp_post_id' => 0],
    ['id' => 5, 'title' => 'Old notice', 'slug' => 'old-notice', 'status' => 'trash', 'wp_post_id' => 105],
    ['id' => 6, 'title' => 'Not started yet', 'slug' => 'not-started', 'status' => 'draft', 'wp_post_id' => 106],
    ['id' => 7, 'title' => 'Picture day', 'slug' => 'picture-day', 'status' => 'approved', 'wp_post_id' => 107, 'image_id' => 77],
];
foreach ($events as $event) {
    $db->insert('wp_iarf_cal_events', $event + [
        'description' => '', 'start_date' => '2027-01-12 18:00:00', 'event_timezone' => 'UTC', 'event_type' => 'single',
        'parent_id' => 0, 'category_id' => 3, 'working_group_id' => null, 'allowed_users' => null, 'created_by' => 1,
        'created_at' => $created, 'online_link' => '', 'all_day' => 0, 'image_id' => 0,
    ]);
}

// Posts that already match their events: the title, slug, status, author, date and featured image are all as the sync writes them.
$post_for = static fn(array $event, string $title = null) => (object) [
    'ID' => (int) $event['wp_post_id'], 'post_title' => $title ?? $event['title'], 'post_name' => $event['slug'],
    'post_status' => ['approved' => 'publish', 'pending' => 'draft', 'trash' => 'trash', 'draft' => 'draft'][$event['status']],
    'post_excerpt' => '', 'post_content' => '[iarf-calendar]', 'post_author' => 1, 'post_date' => $created,
];
$GLOBALS['sync_batch']['posts'][101] = $post_for($events[0]);
$GLOBALS['sync_batch']['posts'][102] = $post_for($events[1], 'Board day (old)');
$GLOBALS['sync_batch']['posts'][105] = $post_for($events[4]);
$GLOBALS['sync_batch']['posts'][107] = $post_for($events[6]);

sync_batch_assert(method_exists('IARF_Cal_Database', 'synchronize_shadow_posts_batch'), 'The synchronization must run in batches from one method.');

$batch = static fn(int $after, int $limit) => IARF_Cal_Database::synchronize_shadow_posts_batch($after, $limit);

// First batch: event 1 already matches and is not written; event 2 has an old title and is.
$first = $batch(0, 2);
sync_batch_assert(2 === $first['checked'] && 1 === $first['updated'] && 2 === $first['last_id'] && true === $first['more'], 'The first batch must check two events, update the one that differs, and say where it stopped.');
sync_batch_assert(! in_array('update 101', $GLOBALS['sync_batch']['writes'], true) && in_array('update 102', $GLOBALS['sync_batch']['writes'], true), 'A matching shadow post must not be written again, and a differing one must be.');

// Second batch: the session (3) and the draft (6) are not part of it; event 4 has no post yet and gets one.
$second = $batch(2, 2);
sync_batch_assert(2 === $second['checked'] && 1 === $second['updated'] && 5 === $second['last_id'] && true === $second['more'], 'The second batch must skip sessions and drafts and create the missing post.');
sync_batch_assert(in_array('insert 500', $GLOBALS['sync_batch']['writes'], true) && ! in_array('update 105', $GLOBALS['sync_batch']['writes'], true), 'An event without a post must get one, and a matching trashed post must be left alone.');

// Third batch: event 7 has no featured image yet, which counts as a difference.
$third = $batch(5, 2);
sync_batch_assert(1 === $third['checked'] && 1 === $third['updated'] && 7 === $third['last_id'] && false === $third['more'], 'The last batch must end the run.');
sync_batch_assert(77 === (int) (get_post_thumbnail_id(107)), 'The featured image of a public event must be set by the batch.');
sync_batch_assert(5 === $first['total'] && 5 === $third['total'], 'Each batch must report how many events there are in all.');

// A full pass after that finds every shadow post in step with its event and writes nothing.
$writes_before = count($GLOBALS['sync_batch']['writes']);
$again = $batch(0, 10);
sync_batch_assert(5 === $again['checked'] && 0 === $again['updated'] && $writes_before === count($GLOBALS['sync_batch']['writes']), 'A second pass must skip every row that already matches.');

// The post of an event carries the event's creation time in the site's zone. A row from before the times were kept in UTC
// can be up to two hours ahead; its post is dated now, because WordPress schedules a post with a later date.
sync_batch_assert('2026-03-01 10:00:00' === $GLOBALS['sync_batch']['posts'][500]->post_date, 'A new shadow post must carry the creation time of its event in the site\'s zone.');
$db->insert('wp_iarf_cal_events', ['id' => 8, 'title' => 'Saved before the change', 'slug' => 'saved-before', 'status' => 'approved', 'wp_post_id' => 0, 'created_at' => gmdate('Y-m-d H:i:s', time() + 7200)] + [
    'description' => '', 'start_date' => '2027-01-12 18:00:00', 'event_timezone' => 'UTC', 'event_type' => 'single', 'parent_id' => 0, 'category_id' => 3,
    'working_group_id' => null, 'allowed_users' => null, 'created_by' => 1, 'online_link' => '', 'all_day' => 0, 'image_id' => 0,
]);
sync_batch_assert(1 === $batch(7, 2)['updated'], 'An event with a creation time ahead of the clock must get its post.');
$dated = date_create((string) $GLOBALS['sync_batch']['posts'][501]->post_date, new DateTimeZone('Europe/Warsaw'))->getTimestamp();
sync_batch_assert(abs($dated - time()) < 60, 'A post must not be dated after now, or WordPress schedules it: it is ' . ($dated - time()) . ' seconds ahead.');

echo "Calendar shadow sync batch test passed.\n";
