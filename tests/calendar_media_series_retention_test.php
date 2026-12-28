<?php

declare(strict_types=1);

// A repeating event keeps its occurrences on one picture. These checks run the real removal audit against
// real rows in an SQLite database: the public file goes only when no other occurrence that is public still
// uses it, and it comes back as soon as one occurrence is public again.

$scratch = getenv('IARF_MEDIA_RETENTION_TEST_SCRATCH') ?: sys_get_temp_dir() . '/iarf-calendar-media-series';
$run_dir = rtrim($scratch, '/') . '/series-' . getmypid() . '-' . time();
$uploads_dir = $run_dir . '/uploads';
$wordpress_dir = $run_dir . '/wordpress';
$protected_dir = $run_dir . '/protected';
foreach (array($scratch, $run_dir, $uploads_dir, $wordpress_dir, $protected_dir) as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        fwrite(STDERR, "Could not create the series retention test scratch directory.\n");
        exit(1);
    }
}
// The class loads WordPress's image admin file during a restore; this stand-in replaces it.
mkdir($wordpress_dir . '/wp-admin/includes', 0750, true);
file_put_contents($wordpress_dir . '/wp-admin/includes/image.php', "<?php\nfunction wp_generate_attachment_metadata(\$attachment_id, \$file) {\n    return array('file' => basename(\$file), 'sizes' => array());\n}\n");

define('ABSPATH', $wordpress_dir . '/');
define('ARRAY_A', 'ARRAY_A');
define('IARF_CAL_PROTECTED_MEDIA_DIR', $protected_dir);

$GLOBALS['series_uploads_dir'] = $uploads_dir;
$GLOBALS['series_files'] = array();
$GLOBALS['series_meta'] = array();
$GLOBALS['series_options'] = array();
$GLOBALS['series_post_status'] = array();
$GLOBALS['series_checks'] = 0;

class WP_Error {
    public $code;
    public $message;

    public function __construct($code, $message) {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_message() {
        return $this->message;
    }
}

// The database is real (SQLite); these stand-ins only replace the WordPress functions the picture code calls.
function is_wp_error($value) {
    return $value instanceof WP_Error;
}

function wp_get_upload_dir() {
    return array('basedir' => $GLOBALS['series_uploads_dir'], 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => false);
}

function wp_normalize_path($path) {
    return str_replace('\\', '/', (string) $path);
}

function trailingslashit($path) {
    return rtrim((string) $path, '/') . '/';
}

function wp_mkdir_p($path) {
    return is_dir($path) || mkdir($path, 0750, true) || is_dir($path);
}

function __($text, $domain = 'default') {
    return $text;
}

function get_post_status($post_id) {
    return $GLOBALS['series_post_status'][(int) $post_id] ?? 'inherit';
}

function wp_update_post($post) {
    $GLOBALS['series_post_status'][(int) $post['ID']] = (string) $post['post_status'];
    return (int) $post['ID'];
}

function get_attached_file($attachment_id) {
    return $GLOBALS['series_files'][(int) $attachment_id] ?? '';
}

function get_post_meta($post_id, $key, $single = false) {
    return $GLOBALS['series_meta'][(int) $post_id][$key] ?? ($single ? '' : array());
}

function update_post_meta($post_id, $key, $value) {
    $GLOBALS['series_meta'][(int) $post_id][$key] = $value;
    return true;
}

function delete_post_meta($post_id, $key) {
    unset($GLOBALS['series_meta'][(int) $post_id][$key]);
    return true;
}

function wp_update_attachment_metadata($attachment_id, $metadata) {
    $GLOBALS['series_meta'][(int) $attachment_id]['_wp_attachment_metadata'] = $metadata;
    return true;
}

function get_post_mime_type($attachment_id) {
    return 'image/jpeg';
}

function wp_basename($path) {
    return basename((string) $path);
}

function sanitize_key($key) {
    return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key));
}

function get_option($key, $default = false) {
    return $GLOBALS['series_options'][$key] ?? $default;
}

function update_option($key, $value, $autoload = null) {
    $GLOBALS['series_options'][$key] = $value;
    return true;
}

function wp_next_scheduled($hook) {
    return false;
}

function wp_schedule_single_event($timestamp, $hook) {
    return true;
}

function apply_filters($tag, $value) {
    return $value;
}

// The rule from the calendar helpers: approved, not a group event, not restricted to listed users.
function iarf_cal_event_image_is_public($event) {
    return isset($event->status)
        && 'approved' === (string) $event->status
        && empty($event->working_group_id)
        && empty($event->allowed_users);
}

class IARF_Media_Registry {
    public static function get_object_by_attachment_id($attachment_id) {
        return null;
    }

    public static function get_references($object_id) {
        return array();
    }
}

class SeriesTestWpdb {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $last_error = '';
    // When set, a query containing this text fails, as a broken database would.
    public $fail_on = '';
    private $pdo;

    public function __construct() {
        $this->pdo = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
        // MySQL's REGEXP operator; SQLite calls the function as regexp(pattern, value).
        $this->pdo->sqliteCreateFunction('regexp', static function ($pattern, $subject) {
            return 1 === @preg_match('~' . $pattern . '~i', (string) $subject) ? 1 : 0;
        }, 2);
        $schema = array(
            "CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL DEFAULT 0, recurrence_id INTEGER NOT NULL DEFAULT 0, image_id INTEGER NOT NULL DEFAULT 0, image_url TEXT NOT NULL DEFAULT '', wp_post_id INTEGER NOT NULL DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', working_group_id INTEGER NOT NULL DEFAULT 0, allowed_users TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_status TEXT NOT NULL DEFAULT 'publish', post_content TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)",
            'CREATE TABLE wp_iarf_media_objects (id INTEGER PRIMARY KEY)',
            'CREATE TABLE wp_iarf_media_references (id INTEGER PRIMARY KEY)',
            "CREATE TABLE wp_iarf_lms_courses (id INTEGER PRIMARY KEY, status TEXT NOT NULL DEFAULT 'draft', published_revision_id INTEGER NOT NULL DEFAULT 0, image_attachment_id INTEGER NOT NULL DEFAULT 0, catalogue_image_attachment_id INTEGER NOT NULL DEFAULT 0, image_url TEXT NOT NULL DEFAULT '', catalogue_image_url TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE wp_iarf_lms_syllabus (id INTEGER PRIMARY KEY, image_attachment_id INTEGER NOT NULL DEFAULT 0, image_url TEXT NOT NULL DEFAULT '')",
            "CREATE TABLE wp_iarf_lms_course_revisions (id INTEGER PRIMARY KEY, course_id INTEGER NOT NULL DEFAULT 0, revision_state TEXT NOT NULL DEFAULT '', payload TEXT NOT NULL DEFAULT '')",
        );
        foreach ($schema as $statement) {
            $this->pdo->exec($statement);
        }
    }

    public function esc_like($value) {
        return addcslashes((string) $value, '_%\\');
    }

    public function prepare($query, $args) {
        $args = is_array($args) ? array_values($args) : array_slice(func_get_args(), 1);
        $index = 0;
        return preg_replace_callback('/%[sdi]/', function ($matches) use (&$index, $args) {
            $value = $args[$index] ?? null;
            $index++;
            if ('%d' === $matches[0]) {
                return (string) (int) $value;
            }
            if ('%i' === $matches[0]) {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            return $this->pdo->quote((string) $value);
        }, (string) $query);
    }

    public function get_var($query) {
        $rows = $this->run($query);
        if (!is_array($rows) || array() === $rows) {
            return null;
        }
        $first = array_values($rows[0]);
        return $first[0] ?? null;
    }

    public function get_results($query, $output = null) {
        return $this->run($query);
    }

    // Test setup only: statements with bound values.
    public function execute($sql, $params) {
        $this->pdo->prepare($sql)->execute($params);
    }

    private function run($query) {
        $this->last_error = '';
        // SQLite knows no BINARY; its LIKE is close enough for the names used here.
        $sql = str_replace('LIKE BINARY', 'LIKE', (string) $query);
        if ('' !== $this->fail_on && false !== strpos($sql, $this->fail_on)) {
            $this->last_error = 'simulated query failure';
            return null;
        }
        // SHOW TABLES and SHOW COLUMNS are answered from the SQLite catalogue.
        if (1 === preg_match("/^SHOW TABLES LIKE '(.*)'\$/", $sql, $matches)) {
            $name = str_replace('\\', '', $matches[1]);
            return $this->query_rows("SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->pdo->quote($name));
        }
        if (1 === preg_match("/^SHOW COLUMNS FROM (\\S+) LIKE '(.*)'\$/", $sql, $matches)) {
            return $this->query_rows('SELECT name FROM pragma_table_info(' . $this->pdo->quote($matches[1]) . ') WHERE name = ' . $this->pdo->quote($matches[2]));
        }
        return $this->query_rows($sql);
    }

    private function query_rows($sql) {
        try {
            return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            $this->last_error = $error->getMessage();
            return null;
        }
    }
}

function series_check($condition, $message) {
    $GLOBALS['series_checks']++;
    if (!$condition) {
        fwrite(STDERR, "Calendar series retention test failed: {$message}\n");
        exit(1);
    }
}

function series_database() {
    $GLOBALS['wpdb'] = new SeriesTestWpdb();
}

function series_add_event($id, $image_id, $shadow_post_id, $status = 'approved') {
    $GLOBALS['wpdb']->execute(
        'INSERT INTO wp_iarf_cal_events (id, parent_id, recurrence_id, image_id, wp_post_id, status) VALUES (?, 0, ?, ?, ?, ?)',
        array($id, 5000 + $image_id, $image_id, $shadow_post_id, $status)
    );
}

function series_set_status($id, $status) {
    $GLOBALS['wpdb']->execute('UPDATE wp_iarf_cal_events SET status = ? WHERE id = ?', array($status, $id));
}

// The row as the calendar loads it for sync_event().
function series_event($id) {
    $rows = $GLOBALS['wpdb']->get_results('SELECT * FROM wp_iarf_cal_events WHERE id = ' . (int) $id, ARRAY_A);
    return (object) $rows[0];
}

function series_sync($event_id) {
    return IARF_Cal_Protected_Media::sync_event(series_event($event_id));
}

function series_add_post($id, $content, $thumbnail_attachment = 0, $status = 'publish') {
    $GLOBALS['wpdb']->execute('INSERT INTO wp_posts (ID, post_status, post_content) VALUES (?, ?, ?)', array($id, $status, $content));
    if ($thumbnail_attachment > 0) {
        $GLOBALS['wpdb']->execute("INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, '_thumbnail_id', ?)", array($id, (string) $thumbnail_attachment));
    }
}

// The picture as the event upload leaves it: a public file and the event-upload mark, with no protected copy yet.
function series_seed_picture($attachment_id, $bytes = 'series bytes') {
    $relative = '2026/10/series-' . $attachment_id . '.jpg';
    $path = $GLOBALS['series_uploads_dir'] . '/' . $relative;
    wp_mkdir_p(dirname($path));
    file_put_contents($path, $bytes);
    $GLOBALS['series_files'][$attachment_id] = $path;
    $GLOBALS['series_meta'][$attachment_id] = array(
        '_wp_attached_file' => $relative,
        '_wp_attachment_metadata' => array('file' => $relative, 'sizes' => array()),
        '_iarf_cal_event_upload' => '1',
    );
    return $path;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php';

// Three occurrences of one repeating event. Each shadow post still shows the picture, the first one in its body.
series_database();
$path = series_seed_picture(77);
foreach (array(1 => 1101, 2 => 1102, 3 => 1103) as $occurrence => $shadow) {
    series_add_event($occurrence, 77, $shadow);
    series_add_post($shadow, $occurrence === 1 ? '<img class="wp-image-77" />' : '', 77);
}

series_set_status(1, 'pending');
$first = series_sync(1);
series_check('retain' === $first['public_removal_status'] && in_array('other_calendar_event_reference', $first['public_removal_reasons'], true) && is_file($path), 'the first occurrence restricted while two are public keeps the public file');
series_set_status(2, 'pending');
$second = series_sync(2);
series_check('retain' === $second['public_removal_status'] && is_file($path), 'the second occurrence restricted keeps the file while the third is public');
series_set_status(3, 'pending');
$third = series_sync(3);
series_check('allow' === $third['public_removal_status'] && !is_file($path) && true === $third['public_removed'], 'the last occurrence restricted removes the public file');
series_check(array() === array_intersect(array('wordpress_featured_reference', 'wordpress_body_reference'), $third['public_removal_reasons']), 'the shadow posts of the restricted occurrences do not count as uses');
series_check('private' === get_post_status(77), 'the attachment is private once its public file is gone');

// One occurrence stays public: the file stays through every save of a restricted occurrence.
series_database();
$path = series_seed_picture(78);
foreach (array(4 => 1201, 5 => 1202, 6 => 1203) as $occurrence => $shadow) {
    series_add_event($occurrence, 78, $shadow);
    series_add_post($shadow, '', 78);
}
series_set_status(4, 'pending');
$stay_first = series_sync(4);
series_check('retain' === $stay_first['public_removal_status'] && is_file($path), 'the first occurrence restricted keeps the file while two are public');
series_set_status(5, 'pending');
$stay_second = series_sync(5);
series_check('retain' === $stay_second['public_removal_status'] && is_file($path), 'the second occurrence restricted keeps the file while the last one is public');
$stay_again = series_sync(4);
series_check('retain' === $stay_again['public_removal_status'] && is_file($path) && 'inherit' === get_post_status(78), 'a repeated save of a restricted occurrence keeps the picture public while one occurrence is public');

// The way back: the file goes with the last restricted occurrence, returns with the first public one,
// and a restricted occurrence saved after that does not remove it again.
series_database();
$path = series_seed_picture(79, 'way back bytes');
foreach (array(7 => 1301, 8 => 1302, 9 => 1303) as $occurrence => $shadow) {
    series_add_event($occurrence, 79, $shadow);
    series_add_post($shadow, '', 79);
}
series_set_status(7, 'pending');
series_sync(7);
series_set_status(8, 'pending');
series_sync(8);
series_set_status(9, 'pending');
$gone = series_sync(9);
series_check('allow' === $gone['public_removal_status'] && !is_file($path), 'the file goes once no occurrence is public');
series_set_status(8, 'approved');
series_check(true === series_sync(8) && 'way back bytes' === @file_get_contents($path), 'an occurrence public again restores the picture from protected storage');
series_check('inherit' === get_post_status(79) && false === ($GLOBALS['series_meta'][79]['_iarf_cal_protected_media']['public_removed'] ?? true), 'the attachment is inherit again and the registry records the file as back');
series_set_status(7, 'pending');
$after_return = series_sync(7);
series_check('retain' === $after_return['public_removal_status'] && is_file($path), 'a restricted occurrence saved after the return does not remove the picture while another is public');
series_set_status(8, 'pending');
$removed_again = series_sync(8);
series_check('allow' === $removed_again['public_removal_status'] && !is_file($path), 'the file goes again when the last public occurrence is restricted');

// A failed read of the other occurrences keeps the file, even when nothing visible uses it.
series_database();
$path = series_seed_picture(80);
foreach (array(10 => 1401, 11 => 1402) as $occurrence => $shadow) {
    series_add_event($occurrence, 80, $shadow, 'pending');
    series_add_post($shadow, '', $occurrence === 10 ? 80 : 0);
}
$GLOBALS['wpdb']->fail_on = 'SELECT * FROM wp_iarf_cal_events WHERE image_id';
$failed = series_sync(10);
$GLOBALS['wpdb']->fail_on = '';
series_check('defer' === $failed['public_removal_status'] && in_array('calendar_reference_check_failed', $failed['public_removal_reasons'], true) && is_file($path), 'a failed read of the other occurrences keeps the public file');

// More occurrences than one page: the only public one is on the last page, and the removal waits for it.
series_database();
$path = series_seed_picture(81);
for ($occurrence = 1; $occurrence <= 450; $occurrence++) {
    series_add_event($occurrence, 81, 2000 + $occurrence, 'pending');
    series_add_post(2000 + $occurrence, '', 81);
}
series_add_event(451, 81, 2451, 'approved');
series_add_post(2451, '', 81);
series_add_event(900, 81, 2900, 'pending');
series_add_post(2900, '', 0);
$paged = series_sync(900);
series_check('retain' === $paged['public_removal_status'] && in_array('other_calendar_event_reference', $paged['public_removal_reasons'], true) && is_file($path), 'a public occurrence on the last page keeps the file');
series_set_status(451, 'pending');
$paged_gone = series_sync(900);
series_check('allow' === $paged_gone['public_removal_status'] && !is_file($path), 'when every occurrence is restricted the file goes, across all pages');

// A post outside the calendar that uses the picture as its featured image still keeps it.
series_database();
$path = series_seed_picture(82);
series_add_event(1000, 82, 3000, 'pending');
series_add_post(3000, '', 0);
series_add_post(3001, 'A news post with the picture as its featured image.', 82);
$ordinary = series_sync(1000);
series_check('retain' === $ordinary['public_removal_status'] && in_array('wordpress_featured_reference', $ordinary['public_removal_reasons'], true) && is_file($path), 'a post outside the calendar that uses the picture keeps it');

echo 'Calendar series retention test passed (' . (int) $GLOBALS['series_checks'] . " checks).\n";
