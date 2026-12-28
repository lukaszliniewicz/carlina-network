<?php

declare(strict_types=1);

// Public files of Calendar event pictures: what may be removed when an event becomes restricted,
// what must stay, and how the public file comes back when the event is public again.
$scratch = getenv('IARF_MEDIA_RETENTION_TEST_SCRATCH') ?: sys_get_temp_dir() . '/iarf-calendar-media-retention';
$run_dir = rtrim($scratch, '/') . '/run-' . getmypid() . '-' . time();
$uploads_dir = $run_dir . '/uploads';
$wordpress_dir = $run_dir . '/wordpress';
$protected_dir = $run_dir . '/protected';
foreach (array($scratch, $run_dir, $uploads_dir, $wordpress_dir, $protected_dir) as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        fwrite(STDERR, "Could not create the designated retention-test scratch directory.\n");
        exit(1);
    }
}
// The class loads WordPress's image admin file during a restore; this stand-in replaces it.
mkdir($wordpress_dir . '/wp-admin/includes', 0750, true);
file_put_contents($wordpress_dir . '/wp-admin/includes/image.php', "<?php\nfunction wp_generate_attachment_metadata(\$attachment_id, \$file) {\n    return array('file' => basename(\$file), 'sizes' => array());\n}\n");

define('ABSPATH', $wordpress_dir . '/');
define('ARRAY_A', 'ARRAY_A');
define('IARF_CAL_PROTECTED_MEDIA_DIR', $protected_dir);

class WP_Error {
    private $code;
    private $message;

    public function __construct($code, $message) {
        $this->code = $code;
        $this->message = $message;
    }

    public function get_error_message() {
        return $this->message;
    }
}

class FakeRetentionWpdb {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $last_error = '';
    public $tables = array(
        'wp_iarf_cal_events', 'wp_posts', 'wp_postmeta',
        'wp_iarf_media_objects', 'wp_iarf_media_references',
        'wp_iarf_lms_courses', 'wp_iarf_lms_syllabus', 'wp_iarf_lms_course_revisions',
    );
    public $unused_uploads = 0;
    public $calendar_rows = array();
    public $unknown_events_exist = true;
    public $restricted_event_rows = array();
    public $featured_reference = false;
    public $featured_post_ids = array();
    public $post_content = '';
    public $lms_course_reference = false;
    public $lms_session_reference = false;
    public $working_course_image_url = '';
    public $working_course_catalogue_image_url = '';
    public $working_syllabus_image_url = '';
    public $syllabus_has_image_url = false;
    public $published_rows = array();
    public $error_needle = '';
    public $last_template = '';
    public $last_args = array();
    public $query_history = array();

    public function esc_like($value) {
        return addcslashes((string) $value, '_%\\');
    }

    public function prepare($query, $args) {
        $args = is_array($args) ? array_values($args) : array_slice(func_get_args(), 1);
        $this->last_template = (string) $query;
        $this->last_args = $args;
        $this->query_history[] = $this->last_template;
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
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, (string) $query);
    }

    public function get_var($query) {
        $this->last_error = '';
        if ('' !== $this->error_needle && false !== strpos($this->last_template, $this->error_needle)) {
            $this->last_error = 'simulated query failure';
            return null;
        }
        if (false !== strpos((string) $query, '_iarf_cal_event_upload') && false !== strpos((string) $query, 'NOT EXISTS')) {
            return (string) $this->unused_uploads;
        }
        if (0 === strpos($this->last_template, 'SHOW TABLES LIKE')) {
            $table = str_replace('\\', '', (string) ($this->last_args[0] ?? ''));
            return in_array($table, $this->tables, true) ? $table : null;
        }
        if (0 === strpos($this->last_template, 'SHOW COLUMNS FROM wp_iarf_lms_syllabus')) {
            return $this->syllabus_has_image_url ? 'image_url' : null;
        }
        if (0 === strpos($this->last_template, 'SELECT COALESCE(NULLIF(parent_id')) {
            foreach ($this->calendar_rows as $row) {
                if ((int) $row['id'] === (int) $this->last_args[0]) {
                    return (string) ($row['parent_id'] ?: $row['id']);
                }
            }
            // Events the fixture does not list stand alone; a missing row only exists when a test says so.
            return $this->unknown_events_exist ? (string) (int) $this->last_args[0] : null;
        }
        if (false !== strpos($this->last_template, 'SELECT EXISTS') && false !== strpos($this->last_template, 'iarf_lms_courses')) {
            if (false !== strpos($this->last_template, 'image_url LIKE')) {
                return $this->url_reference(array($this->working_course_image_url, $this->working_course_catalogue_image_url), $this->last_args) ? '1' : '0';
            }
            return $this->lms_course_reference ? '1' : '0';
        }
        if (false !== strpos($this->last_template, 'SELECT EXISTS') && false !== strpos($this->last_template, 'iarf_lms_syllabus')) {
            if (false !== strpos($this->last_template, 'image_url LIKE')) {
                return $this->url_reference(array($this->working_syllabus_image_url), $this->last_args) ? '1' : '0';
            }
            return $this->lms_session_reference ? '1' : '0';
        }
        return '0';
    }

    public function get_results($query, $output = null) {
        $this->last_error = '';
        if ('' !== $this->error_needle && false !== strpos($this->last_template, $this->error_needle)) {
            $this->last_error = 'simulated query failure';
            return null;
        }
        if (false !== strpos($this->last_template, 'iarf_lms_course_revisions')) {
            return $this->published_rows;
        }
        if (false !== strpos((string) $query, 'FROM `wp_iarf_cal_events`')) {
            return $this->restricted_event_rows;
        }
        if (false !== strpos($this->last_template, 'SELECT * FROM wp_iarf_cal_events WHERE image_id')) {
            // Bound values: the image, the last id read and the page size. The audit itself leaves out the event's own family.
            $image_id = (int) $this->last_args[0];
            $after = (int) $this->last_args[1];
            $rows = array();
            foreach ($this->calendar_rows as $row) {
                if ((int) $row['image_id'] === $image_id
                    && (int) $row['id'] > $after
                ) {
                    $rows[(int) $row['id']] = $row;
                }
            }
            ksort($rows);
            return array_slice(array_values($rows), 0, (int) $this->last_args[2]);
        }
        if (false !== strpos($this->last_template, "meta_key = '_thumbnail_id'")) {
            // Bound values: the attachment, the last id read and the page size. The audit skips its own shadow post.
            $after = (int) $this->last_args[1];
            $ids = array_map('intval', $this->featured_post_ids);
            if ($this->featured_reference) {
                $ids[] = 999999;
            }
            $ids = array_values(array_unique(array_filter($ids, static function ($id) use ($after) {
                return $id > $after;
            })));
            sort($ids);
            return array_map(static function ($id) {
                return array('ID' => $id);
            }, array_slice($ids, 0, (int) $this->last_args[2]));
        }
        if (false !== strpos($this->last_template, 'post_content REGEXP')) {
            // The clauses take every bound value but the last id read and the page size.
            return $this->body_reference(array_slice($this->last_args, 0, -2)) ? array(array('ID' => 9000)) : array();
        }
        return array();
    }

    private function body_reference($args) {
        if ('' === $this->post_content) {
            return false;
        }
        // Two marks, each as a plain word and a pattern that must both match, then one plain path for each file.
        foreach (array_chunk(array_slice($args, 0, 4), 2) as list($word, $pattern)) {
            if ($this->matches_like($this->post_content, $word) && 1 === preg_match('~' . $pattern . '~', $this->post_content)) {
                return true;
            }
        }
        foreach (array_slice($args, 4) as $pattern) {
            if (is_string($pattern) && $this->matches_like($this->post_content, $pattern)) {
                return true;
            }
        }
        return false;
    }

    private function url_reference($urls, $patterns) {
        foreach ($urls as $url) {
            if (!is_string($url) || '' === $url) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (is_string($pattern) && $this->matches_like($url, $pattern)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function matches_like($text, $pattern) {
        $regex = '';
        $escaped = false;
        foreach (str_split((string) $pattern) as $character) {
            if ($escaped) {
                $regex .= preg_quote($character, '~');
                $escaped = false;
            } elseif ('\\' === $character) {
                $escaped = true;
            } elseif ('%' === $character) {
                $regex .= '.*';
            } elseif ('_' === $character) {
                $regex .= '.';
            } else {
                $regex .= preg_quote($character, '~');
            }
        }
        return 1 === @preg_match('~' . $regex . '~s', (string) $text);
    }
}

$wpdb = new FakeRetentionWpdb();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['retention_uploads_dir'] = $uploads_dir;
$GLOBALS['retention_files'] = array();
$GLOBALS['retention_metadata'] = array();
$GLOBALS['retention_post_meta'] = array();
$GLOBALS['retention_check_count'] = 0;

function is_wp_error($value) {
    return $value instanceof WP_Error;
}

function wp_get_upload_dir() {
    return array('basedir' => $GLOBALS['retention_uploads_dir'], 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => false);
}

function wp_normalize_path($path) {
    return str_replace('\\', '/', (string) $path);
}

function trailingslashit($path) {
    return rtrim((string) $path, '/\\') . '/';
}

function wp_mkdir_p($path) {
    return is_dir($path) || mkdir($path, 0750, true);
}

function __($text, $domain = 'default') {
    return $text;
}

// Attachments start as WordPress makes them; the code under test changes this through wp_update_post().
function get_post_status($attachment_id) {
    return $GLOBALS['retention_post_status'][(int) $attachment_id] ?? 'inherit';
}

function wp_update_post($post) {
    $GLOBALS['retention_post_status'][(int) $post['ID']] = (string) $post['post_status'];
    return (int) $post['ID'];
}

function get_attached_file($attachment_id) {
    return $GLOBALS['retention_files'][(int) $attachment_id] ?? false;
}

function get_post_meta($attachment_id, $key, $single = false) {
    return $GLOBALS['retention_post_meta'][(int) $attachment_id][$key] ?? '';
}

function update_post_meta($attachment_id, $key, $value) {
    $GLOBALS['retention_post_meta'][(int) $attachment_id][$key] = $value;
    return true;
}

function delete_post_meta($attachment_id, $key) {
    unset($GLOBALS['retention_post_meta'][(int) $attachment_id][$key]);
    return true;
}

function wp_update_attachment_metadata($attachment_id, $metadata) {
    $GLOBALS['retention_metadata'][(int) $attachment_id] = $metadata;
    $GLOBALS['retention_post_meta'][(int) $attachment_id]['_wp_attachment_metadata'] = $metadata;
    return true;
}

function get_post_mime_type($attachment_id) {
    return 'image/jpeg';
}

function wp_basename($path) {
    return basename((string) $path);
}

function sanitize_key($key) {
    return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $key));
}

function get_option($key, $default = false) {
    return $GLOBALS['retention_options'][$key] ?? $default;
}

function update_option($key, $value, $autoload = null) {
    $GLOBALS['retention_options'][$key] = $value;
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

// The real rule from calendar helpers: approved, not a group event, not restricted to listed users.
function iarf_cal_event_image_is_public($event) {
    return isset($event->status)
        && 'approved' === (string) $event->status
        && empty($event->working_group_id)
        && empty($event->allowed_users);
}

function retention_check($condition, $message) {
    $GLOBALS['retention_check_count']++;
    if (!$condition) {
        fwrite(STDERR, "Calendar retention guard failed: {$message}\n");
        exit(1);
    }
}

function retention_seed_attachment($attachment_id, $relative, $path = null, $sizes = array(), $original_image = null) {
    $GLOBALS['retention_post_meta'][$attachment_id]['_wp_attached_file'] = $relative;
    $GLOBALS['retention_files'][$attachment_id] = $path ?: $GLOBALS['retention_uploads_dir'] . '/' . $relative;
    $metadata = array('file' => $relative, 'sizes' => $sizes);
    if (null !== $original_image) {
        $metadata['original_image'] = $original_image;
    }
    $GLOBALS['retention_metadata'][$attachment_id] = $metadata;
    $GLOBALS['retention_post_meta'][$attachment_id]['_wp_attachment_metadata'] = $metadata;
}

// Set when the event form uploaded the picture, as the upload endpoint does.
function retention_mark_event_upload($attachment_id) {
    $GLOBALS['retention_post_meta'][(int) $attachment_id]['_iarf_cal_event_upload'] = '1';
}

function retention_reset_audit() {
    global $wpdb;
    $wpdb->calendar_rows = array();
    $wpdb->unknown_events_exist = true;
    $wpdb->featured_reference = false;
    $wpdb->featured_post_ids = array();
    $wpdb->post_content = '';
    $wpdb->lms_course_reference = false;
    $wpdb->lms_session_reference = false;
    $wpdb->working_course_image_url = '';
    $wpdb->working_course_catalogue_image_url = '';
    $wpdb->working_syllabus_image_url = '';
    $wpdb->syllabus_has_image_url = false;
    $wpdb->published_rows = array();
    $wpdb->error_needle = '';
    $wpdb->query_history = array();
    if (class_exists('IARF_Media_Registry', false)) {
        IARF_Media_Registry::$objects = array();
        IARF_Media_Registry::$references = array();
        IARF_Media_Registry::$lookup_error = false;
    }
}

function retention_event($id, $status, $image_id, $shadow_post_id = 0) {
    return (object) array(
        'id' => $id,
        'status' => $status,
        'image_id' => $image_id,
        'working_group_id' => 0,
        'allowed_users' => '',
        'wp_post_id' => $shadow_post_id,
    );
}

function retention_protect($attachment_id, $event_id, $shadow_post_id = 0) {
    $method = new ReflectionMethod('IARF_Cal_Protected_Media', 'protect_attachment');
    $method->setAccessible(true);
    return $method->invoke(null, $attachment_id, $event_id, $shadow_post_id);
}

function retention_protect_url_reference($attachment_id, $stem, $configure_reference, $reason, $label) {
    global $wpdb;
    retention_reset_audit();
    $relative = '2026/10/' . $stem . '.jpg';
    $directory = $GLOBALS['retention_uploads_dir'] . '/2026/10';
    wp_mkdir_p($directory);
    $original = $directory . '/' . $stem . '.jpg';
    $variant = $directory . '/' . $stem . '-150x150.jpg';
    file_put_contents($original, 'native source');
    file_put_contents($variant, 'native recorded variant');
    retention_seed_attachment($attachment_id, $relative, $original, array('thumbnail' => array('file' => basename($variant))));
    retention_mark_event_upload($attachment_id);
    $configure_reference(
        'https://foreign.example.test/wp-content/uploads/' . $relative,
        'https://foreign.example.test/wp-content/uploads/2026/10/' . basename($variant)
    );

    $result = retention_protect($attachment_id, 100 + $attachment_id);
    retention_check(
        is_array($result)
            && true === ($result['protected'] ?? false)
            && false === ($result['public_removed'] ?? null)
            && 'retain' === ($result['public_removal_status'] ?? '')
            && in_array($reason, (array) ($result['public_removal_reasons'] ?? array()), true),
        $label . ' keeps the public file'
    );
    retention_check(file_exists($original) && file_exists($variant), $label . ' leaves the native original and recorded variant intact');
}

function retention_remove_tree($directory) {
    if (!is_dir($directory)) {
        return;
    }
    foreach (scandir($directory) ?: array() as $name) {
        if ('.' === $name || '..' === $name) {
            continue;
        }
        $path = $directory . '/' . $name;
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
        } else {
            retention_remove_tree($path);
        }
    }
    @rmdir($directory);
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php';

retention_seed_attachment(12, '2026/10/retention.jpg');
$standalone = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('defer' === $standalone['decision'] && false === $standalone['complete'] && in_array('network_registry_unavailable', $standalone['reasons'], true), 'standalone Calendar without Network defers removal');

if (!class_exists('IARF_Media_Registry', false)) {
    class IARF_Media_Registry {
        public static $objects = array();
        public static $references = array();
        public static $lookup_error = false;

        public static function get_object_by_attachment_id($attachment_id) {
            if (self::$lookup_error) {
                $GLOBALS['wpdb']->last_error = 'simulated registry lookup failure';
                return null;
            }
            return self::$objects[(int) $attachment_id] ?? null;
        }

        public static function get_references($object_id) {
            return self::$references[(int) $object_id] ?? array();
        }
    }
}

IARF_Media_Registry::$objects = array();
IARF_Media_Registry::$references = array();

// Audit references: any one of them keeps the public file, whoever uploaded it.
retention_reset_audit();
$GLOBALS['wpdb']->post_content = '<img class="wp-image-12" />';
$body_id = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $body_id['decision'] && in_array('wordpress_body_reference', $body_id['reasons'], true), 'native WordPress wp-image ID marker retains the upload');

retention_reset_audit();
$GLOBALS['wpdb']->post_content = '<div id="attachment_12">';
$body_attachment_marker = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $body_attachment_marker['decision'] && in_array('wordpress_body_reference', $body_attachment_marker['reasons'], true), 'native WordPress attachment_ID marker retains the upload');

retention_reset_audit();
$GLOBALS['wpdb']->post_content = '<img class="wp-image-123" />';
$body_id_prefix = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check(!in_array('wordpress_body_reference', $body_id_prefix['reasons'], true) && 'retain' === $body_id_prefix['decision'], 'ID 12 does not match the wp-image-123 marker');

retention_reset_audit();
$GLOBALS['wpdb']->post_content = '<img src="https://cdn.example.test/wp-content/uploads/2026/10/retention.jpg" />';
$body_url = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $body_url['decision'] && in_array('wordpress_body_reference', $body_url['reasons'], true), 'native WordPress body URL matching the recorded relative filename retains the upload');

retention_reset_audit();
$GLOBALS['wpdb']->featured_reference = true;
$featured = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $featured['decision'] && in_array('wordpress_featured_reference', $featured['reasons'], true), 'native WordPress featured image retains the upload');

retention_reset_audit();
$GLOBALS['wpdb']->calendar_rows = array(array('id' => 46, 'parent_id' => 0, 'image_id' => 12, 'status' => 'approved', 'working_group_id' => 0, 'allowed_users' => '', 'wp_post_id' => 0));
$calendar_reference = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $calendar_reference['decision'] && in_array('other_calendar_event_reference', $calendar_reference['reasons'], true), 'another public Calendar event keeps the upload');

retention_reset_audit();
$GLOBALS['wpdb']->calendar_rows = array(array('id' => 46, 'parent_id' => 0, 'image_id' => 12, 'status' => 'pending', 'working_group_id' => 0, 'allowed_users' => '', 'wp_post_id' => 0));
$restricted_reference = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check(!in_array('other_calendar_event_reference', $restricted_reference['reasons'], true) && true === $restricted_reference['complete'], 'a Calendar event that is not public does not keep the upload');

retention_reset_audit();
$GLOBALS['wpdb']->published_rows = array(array(
    'course_id' => '7',
    'status' => 'published',
    'published_revision_id' => '51',
    'revision_id' => '51',
    'revision_state' => 'published',
    'payload' => json_encode(array('course' => array('image_attachment_id' => 12), 'syllabus' => array()), JSON_THROW_ON_ERROR),
));
$published_lms = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $published_lms['decision'] && in_array('lms_published_snapshot_image_reference', $published_lms['reasons'], true) && 1001 === $GLOBALS['wpdb']->last_args[0], 'current published LMS snapshot image retains the upload and scans with a 1001-row bound');

retention_reset_audit();
$GLOBALS['wpdb']->lms_course_reference = true;
$working_lms = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $working_lms['decision'] && in_array('lms_working_course_image_reference', $working_lms['reasons'], true), 'current working LMS cover or catalogue image retains the upload');

retention_protect_url_reference(31, 'working-image-url', function ($original_url) {
    $GLOBALS['wpdb']->working_course_image_url = $original_url;
}, 'lms_working_course_image_url_reference', 'working course image_url path match');

retention_protect_url_reference(32, 'working-catalogue-url', function ($original_url, $variant_url) {
    $GLOBALS['wpdb']->working_course_catalogue_image_url = $variant_url;
}, 'lms_working_course_image_url_reference', 'working course catalogue_image_url variant path match');

retention_protect_url_reference(33, 'published-image-url', function ($original_url) {
    $GLOBALS['wpdb']->published_rows = array(array(
        'course_id' => '7',
        'status' => 'published',
        'published_revision_id' => '51',
        'revision_id' => '51',
        'revision_state' => 'published',
        'payload' => json_encode(array('course' => array('image_url' => $original_url), 'syllabus' => array()), JSON_THROW_ON_ERROR),
    ));
}, 'lms_published_snapshot_image_reference', 'published course image_url path match');

retention_reset_audit();
$GLOBALS['wpdb']->syllabus_has_image_url = true;
$GLOBALS['wpdb']->working_syllabus_image_url = 'https://foreign.example.test/wp-content/uploads/2026/10/retention.jpg';
$syllabus_url = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $syllabus_url['decision'] && in_array('lms_working_session_image_url_reference', $syllabus_url['reasons'], true), 'working syllabus image_url is checked when the actual column exists');

retention_reset_audit();
$GLOBALS['wpdb']->syllabus_has_image_url = true;
$GLOBALS['wpdb']->error_needle = 'FROM wp_iarf_lms_syllabus WHERE (image_url LIKE';
$syllabus_url_query_error = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('defer' === $syllabus_url_query_error['decision'] && false === $syllabus_url_query_error['complete'] && in_array('lms_syllabus_image_url_check_failed', $syllabus_url_query_error['reasons'], true), 'working syllabus URL query errors defer');

retention_reset_audit();
$GLOBALS['wpdb']->error_needle = 'catalogue_image_url LIKE';
$working_url_query_error = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('defer' === $working_url_query_error['decision'] && false === $working_url_query_error['complete'] && in_array('lms_course_image_url_check_failed', $working_url_query_error['reasons'], true), 'working course URL query errors defer');

retention_reset_audit();
$GLOBALS['wpdb']->error_needle = 'SHOW COLUMNS FROM wp_iarf_lms_syllabus';
$syllabus_schema_error = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('defer' === $syllabus_schema_error['decision'] && false === $syllabus_schema_error['complete'] && in_array('lms_syllabus_image_url_schema_check_failed', $syllabus_schema_error['reasons'], true), 'an unreadable syllabus URL schema defers');

retention_reset_audit();
$GLOBALS['wpdb']->published_rows = array(array(
    'course_id' => '7',
    'status' => 'published',
    'published_revision_id' => '51',
    'revision_id' => '51',
    'revision_state' => 'published',
    'payload' => json_encode(array('course' => array('image_url' => 'javascript:broken'), 'syllabus' => array()), JSON_THROW_ON_ERROR),
));
$malformed_published_url = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('defer' === $malformed_published_url['decision'] && false === $malformed_published_url['complete'] && in_array('lms_published_snapshot_malformed', $malformed_published_url['reasons'], true), 'malformed published LMS URL metadata defers');

retention_reset_audit();
$raw_metadata_relative = '2026/10/raw-malformed.jpg';
$raw_metadata_path = $uploads_dir . '/' . $raw_metadata_relative;
wp_mkdir_p(dirname($raw_metadata_path));
file_put_contents($raw_metadata_path, 'native source');
retention_seed_attachment(25, $raw_metadata_relative, $raw_metadata_path);
$GLOBALS['retention_post_meta'][25]['_wp_attachment_metadata'] = array(
    'file' => $raw_metadata_relative,
    'sizes' => 'malformed raw metadata',
);
retention_mark_event_upload(25);
$raw_metadata_audit = IARF_Cal_Protected_Media::public_removal_audit(25, 125);
$raw_metadata_result = retention_protect(25, 125);
retention_check('defer' === $raw_metadata_audit['decision'] && false === $raw_metadata_audit['complete'] && 'defer' === $raw_metadata_result['public_removal_status'] && false === $raw_metadata_result['public_removed'] && file_exists($raw_metadata_path), 'malformed raw attachment metadata defers and preserves the source');

retention_reset_audit();
IARF_Media_Registry::$objects = array(12 => array('id' => 88, 'legacy_attachment_id' => 12));
IARF_Media_Registry::$references = array(88 => array(array('visibility' => 'user_private', 'reference_type' => 'other_app')));
$network = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $network['decision'] && in_array('network_registered_reference', $network['reasons'], true), 'any Network registered reference retains the upload, including private references');

// Origin: only a picture uploaded through an event form can leave the public files.
retention_reset_audit();
IARF_Media_Registry::$objects = array();
IARF_Media_Registry::$references = array();
$library = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $library['decision'] && true === $library['complete'] && in_array('not_uploaded_for_event', $library['reasons'], true), 'a picture chosen from the media library is never removed from public files');

retention_reset_audit();
$GLOBALS['retention_post_meta'][12]['_iarf_cal_event_upload'] = '0';
$unmarked = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $unmarked['decision'] && in_array('not_uploaded_for_event', $unmarked['reasons'], true), 'an origin mark other than 1 is not an event upload');

retention_reset_audit();
retention_mark_event_upload(12);
$exclusive = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('allow' === $exclusive['decision'] && true === $exclusive['complete'] && array() === $exclusive['reasons'], 'an event upload used by no other content may leave the public files');
unset($GLOBALS['retention_post_meta'][12]['_iarf_cal_event_upload']);

// A series saves each of its dates, so no save searches the site for an answer that is already known.
$body_searches = static function (): int {
    return count(array_filter($GLOBALS['wpdb']->query_history, static function ($query) {
        return false !== strpos($query, 'post_content');
    }));
};
retention_reset_audit();
$known_directory = $GLOBALS['retention_uploads_dir'] . '/2026/10';
wp_mkdir_p($known_directory);
file_put_contents($known_directory . '/library-pick.jpg', 'native source');
retention_seed_attachment(233, '2026/10/library-pick.jpg', $known_directory . '/library-pick.jpg');
$GLOBALS['wpdb']->query_history = array();
$library_save = retention_protect(233, 133);
retention_check(0 === $body_searches() && 'retain' === $library_save['public_removal_status'] && false === $library_save['public_removed'] && file_exists($known_directory . '/library-pick.jpg'), 'a picture from the media library is kept without a search');
file_put_contents($known_directory . '/form-upload.jpg', 'native source');
retention_seed_attachment(234, '2026/10/form-upload.jpg', $known_directory . '/form-upload.jpg');
retention_mark_event_upload(234);
$first_date = retention_protect(234, 134);
retention_check(1 === $body_searches() && 'allow' === $first_date['public_removal_status'] && true === $first_date['public_removed'], 'the first date of a series searches once and removes the public file');
$second_date = retention_protect(234, 135);
retention_check(1 === $body_searches() && $second_date === $first_date, 'the next date gives the same answer without a search');

// Series rows copy the picture: a parent's own sessions are the same event, another event is not.
retention_reset_audit();
retention_seed_attachment(30, '2026/10/series.jpg');
retention_mark_event_upload(30);
$GLOBALS['wpdb']->calendar_rows = array(
    array('id' => 46, 'parent_id' => 0, 'image_id' => 30),
    array('id' => 47, 'parent_id' => 46, 'image_id' => 30),
    array('id' => 48, 'parent_id' => 46, 'image_id' => 30),
);
$series = IARF_Cal_Protected_Media::public_removal_audit(30, 46);
retention_check('allow' === $series['decision'] && true === $series['complete'], "a parent event's own sessions do not count as another event");
$session = IARF_Cal_Protected_Media::public_removal_audit(30, 47);
retention_check('allow' === $session['decision'], "a session's parent and sibling rows do not count as another event");
$GLOBALS['wpdb']->calendar_rows[1]['wp_post_id'] = 900;
$GLOBALS['wpdb']->featured_post_ids = array(900);
$sessions_post = IARF_Cal_Protected_Media::public_removal_audit(30, 46);
retention_check('allow' === $sessions_post['decision'], "the shadow post of the event's own session does not count as another use");
$GLOBALS['wpdb']->featured_post_ids = array(900, 901);
$other_post = IARF_Cal_Protected_Media::public_removal_audit(30, 46);
retention_check('retain' === $other_post['decision'] && in_array('wordpress_featured_reference', $other_post['reasons'], true), 'an ordinary post with the same picture keeps the public file');

retention_reset_audit();
retention_seed_attachment(31, '2026/10/independent.jpg');
retention_mark_event_upload(31);
$GLOBALS['wpdb']->calendar_rows = array(
    array('id' => 46, 'parent_id' => 0, 'image_id' => 31),
    array('id' => 50, 'parent_id' => 0, 'image_id' => 31, 'status' => 'approved', 'working_group_id' => 0, 'allowed_users' => ''),
);
$second_event = IARF_Cal_Protected_Media::public_removal_audit(31, 46);
retention_check('retain' === $second_event['decision'] && in_array('other_calendar_event_reference', $second_event['reasons'], true), 'an independent event with the same picture keeps the public file');
$GLOBALS['wpdb']->calendar_rows[1]['status'] = 'pending';
$restricted_second = IARF_Cal_Protected_Media::public_removal_audit(31, 46);
retention_check('allow' === $restricted_second['decision'] && !in_array('other_calendar_event_reference', $restricted_second['reasons'], true), 'an independent event that is not public does not keep the public file');

retention_reset_audit();
retention_seed_attachment(32, '2026/10/missing-event.jpg');
retention_mark_event_upload(32);
$GLOBALS['wpdb']->unknown_events_exist = false;
$missing_event = IARF_Cal_Protected_Media::public_removal_audit(32, 999);
retention_check('defer' === $missing_event['decision'] && false === $missing_event['complete'] && in_array('calendar_event_lookup_failed', $missing_event['reasons'], true), 'a missing event row defers removal');

// Shadow posts: the event's own post may show its picture; another post keeps it public.
retention_reset_audit();
retention_mark_event_upload(12);
$GLOBALS['wpdb']->featured_post_ids = array(900);
$own_shadow = IARF_Cal_Protected_Media::public_removal_audit(12, 45, 900);
retention_check('allow' === $own_shadow['decision'], "the event's own shadow post as featured image does not count as another use");

retention_reset_audit();
retention_mark_event_upload(12);
$GLOBALS['wpdb']->featured_post_ids = array(900, 901);
$other_post = IARF_Cal_Protected_Media::public_removal_audit(12, 45, 900);
retention_check('retain' === $other_post['decision'] && in_array('wordpress_featured_reference', $other_post['reasons'], true), 'a featured image on any other post keeps the upload public');

retention_reset_audit();
retention_mark_event_upload(12);
$GLOBALS['wpdb']->featured_post_ids = array(900);
$without_shadow = IARF_Cal_Protected_Media::public_removal_audit(12, 45);
retention_check('retain' === $without_shadow['decision'] && in_array('wordpress_featured_reference', $without_shadow['reasons'], true), 'without the shadow post id, its featured image is counted');
unset($GLOBALS['retention_post_meta'][12]['_iarf_cal_event_upload']);

// Removal, restore and their failures.
retention_reset_audit();
retention_mark_event_upload(21);
$family_directory = $uploads_dir . '/2026/10';
wp_mkdir_p($family_directory);
$original_path = $family_directory . '/family.jpg';
$variant_path = $family_directory . '/family-150x150.jpg';
$neighbor_path = $family_directory . '/family-neighbor.jpg';
file_put_contents($original_path, 'original bytes');
file_put_contents($variant_path, 'recorded variant');
file_put_contents($neighbor_path, 'unrecorded neighbor');
retention_seed_attachment(21, '2026/10/family.jpg', $original_path, array('thumbnail' => array('file' => 'family-150x150.jpg')));
$removed = retention_protect(21, 46);
retention_check(is_array($removed) && true === $removed['protected'] && true === $removed['public_removed'] && 'allow' === $removed['public_removal_status'], 'an event upload used by no other content is removed from the public files and reported');
retention_check(!file_exists($original_path) && !file_exists($variant_path) && file_exists($neighbor_path), 'only the canonical file and metadata-recorded variant are deleted');
retention_check(is_file($protected_dir . '/21/original.jpg') && 'original bytes' === file_get_contents($protected_dir . '/21/original.jpg'), 'the protected copy keeps the picture after the public files are removed');

retention_reset_audit();
retention_mark_event_upload(22);
$external_path = $run_dir . '/external/external.jpg';
wp_mkdir_p(dirname($external_path));
file_put_contents($external_path, 'external source');
retention_seed_attachment(22, '2026/10/external.jpg', $external_path);
$GLOBALS['retention_metadata'][22]['sizes'] = array();
$GLOBALS['retention_post_meta'][22]['_wp_attachment_metadata']['sizes'] = array();
$GLOBALS['retention_post_meta'][22]['_iarf_platform_media_derivatives'] = array(
    'card' => array('product' => 'calendar', 'path' => $run_dir . '/external/derivative.webp'),
);
file_put_contents($run_dir . '/external/derivative.webp', 'external derivative');
$external_result = retention_protect(22, 47);
retention_check(false === $external_result['public_removed'] && file_exists($external_path) && file_exists($run_dir . '/external/derivative.webp'), 'external original and derivative paths are rejected and left in place');
retention_check(!empty($GLOBALS['retention_post_meta'][22]['_iarf_platform_media_derivatives']['card']), 'rejected external platform derivative remains recorded');

retention_reset_audit();
retention_mark_event_upload(23);
$symlink_target = $run_dir . '/external/symlink-target.jpg';
file_put_contents($symlink_target, 'symlink target');
$symlink_path = $family_directory . '/family-link.jpg';
@unlink($symlink_path);
symlink($symlink_target, $symlink_path);
retention_seed_attachment(23, '2026/10/family-link.jpg', $symlink_path);
$symlink_result = retention_protect(23, 48);
retention_check(false === $symlink_result['public_removed'] && is_link($symlink_path) && file_exists($symlink_target), 'symlink source and target are rejected and left in place');

// A failed removal, half-way: nothing is deleted, the picture stays public, and the protected copy exists.
retention_reset_audit();
retention_mark_event_upload(26);
$half_path = $family_directory . '/half.jpg';
$half_variant_directory = $family_directory . '/half-150x150.jpg';
file_put_contents($half_path, 'half bytes');
mkdir($half_variant_directory, 0750, true);
retention_seed_attachment(26, '2026/10/half.jpg', $half_path, array('thumbnail' => array('file' => 'half-150x150.jpg')));
$half_result = retention_protect(26, 49);
retention_check(false === $half_result['public_removed'] && file_exists($half_path) && is_dir($half_variant_directory), 'a refused removal deletes nothing and leaves the picture public');
retention_check(is_file($protected_dir . '/26/original.jpg') && 'half bytes' === file_get_contents($protected_dir . '/26/original.jpg'), 'the protected copy is made before any public file is touched');
retention_check(in_array('public_family_path_not_file', (array) $half_result['public_removal_reasons'], true), 'the refusal is reported with its reason');

// A picture chosen from the media library gets a protected copy and keeps its public file.
retention_reset_audit();
retention_seed_attachment(27, '2026/10/library.jpg', $family_directory . '/library.jpg');
file_put_contents($family_directory . '/library.jpg', 'library bytes');
$library_result = retention_protect(27, 50);
retention_check(true === $library_result['protected'] && false === $library_result['public_removed'] && file_exists($family_directory . '/library.jpg'), 'a library picture gets a protected copy and keeps its public file');

// Restricted, then public again: the public file comes back from the protected copy.
retention_reset_audit();
retention_mark_event_upload(28);
$return_path = $family_directory . '/return.jpg';
file_put_contents($return_path, 'return bytes');
retention_seed_attachment(28, '2026/10/return.jpg', $return_path);
retention_protect(28, 51);
retention_check(!file_exists($return_path), 'the restricted event loses its public file');
$public_event = retention_event(51, 'approved', 28, 0);
retention_check(true === IARF_Cal_Protected_Media::sync_event($public_event), 'a restricted event made public again restores its picture');
retention_check(is_file($return_path) && 'return bytes' === file_get_contents($return_path), 'the restored public file has the protected bytes');
retention_check(false === ($GLOBALS['retention_post_meta'][28]['_iarf_cal_protected_media']['public_removed'] ?? true), 'the registry records that the public file is back');

// A restore that fails half-way keeps the protected copy and the state, so the next attempt can finish.
retention_reset_audit();
retention_mark_event_upload(29);
$blocked_path = $family_directory . '/blocked.jpg';
file_put_contents($blocked_path, 'blocked bytes');
retention_seed_attachment(29, '2026/10/blocked.jpg', $blocked_path);
retention_protect(29, 52, 0);
retention_check(!file_exists($blocked_path), 'the blocked event first loses its public file');
mkdir($blocked_path, 0750, true);
set_error_handler(static function () {
    return true;
});
$failed_restore = IARF_Cal_Protected_Media::sync_event(retention_event(52, 'approved', 29, 0));
restore_error_handler();
retention_check(is_wp_error($failed_restore), 'a failed restore reports an error');
retention_check(is_file($protected_dir . '/29/original.jpg') && 'blocked bytes' === file_get_contents($protected_dir . '/29/original.jpg'), 'the protected copy survives a failed restore');
retention_check(true === ($GLOBALS['retention_post_meta'][29]['_iarf_cal_protected_media']['public_removed'] ?? false), 'the registry still marks the picture as not public');
rmdir($blocked_path);

// The migration command: a dry run counts decisions and changes nothing; --apply protects each picture of a non-public event.
if (!class_exists('WP_CLI', false)) {
    class WP_CLI {
        public static function line($text) {
            $GLOBALS['cli_lines'][] = (string) $text;
        }

        public static function warning($message) {
            $GLOBALS['cli_warnings'][] = (string) $message;
        }

        public static function add_command(...$args) {
            return true;
        }
    }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, $flags = 0) {
        return json_encode($data, $flags);
    }
}

retention_reset_audit();
$GLOBALS['cli_lines'] = array();
$GLOBALS['cli_warnings'] = array();
retention_seed_attachment(40, '2026/10/cli-marked.jpg', $family_directory . '/cli-marked.jpg');
file_put_contents($family_directory . '/cli-marked.jpg', 'marked bytes');
retention_mark_event_upload(40);
retention_seed_attachment(41, '2026/10/cli-library.jpg', $family_directory . '/cli-library.jpg');
file_put_contents($family_directory . '/cli-library.jpg', 'library bytes');
$GLOBALS['wpdb']->restricted_event_rows = array(
    (object) array('id' => 70, 'image_id' => 40, 'status' => 'pending', 'working_group_id' => 0, 'allowed_users' => '', 'wp_post_id' => 0),
    (object) array('id' => 71, 'image_id' => 41, 'status' => 'approved', 'working_group_id' => 7, 'allowed_users' => '', 'wp_post_id' => 0),
);

$GLOBALS['wpdb']->unused_uploads = 2;
IARF_Cal_Protected_Media::cli_migrate(array(), array());
$counted = json_decode($GLOBALS['cli_lines'][0], true);
retention_check(true === $counted['dry_run'] && 2 === $counted['scanned'] && 1 === $counted['allow'] && 1 === $counted['retain'], 'a dry run counts the removal decisions of restricted events');
retention_check(2 === $counted['unused'], 'the dry run counts the uploads that no event uses');
retention_check(!isset($GLOBALS['retention_post_meta'][40]['_iarf_cal_protected_media']) && is_file($family_directory . '/cli-marked.jpg'), 'a dry run changes nothing');

retention_reset_audit();
$GLOBALS['cli_lines'] = array();
IARF_Cal_Protected_Media::cli_migrate(array(), array('apply' => true));
$applied = json_decode($GLOBALS['cli_lines'][0], true);
retention_check(false === $applied['dry_run'] && 2 === $applied['protected'] && 1 === $applied['allow'] && 1 === $applied['retain'] && 1 === $applied['removed'], 'with --apply both pictures are protected and only the event upload loses its public file');
retention_check(2 === $applied['unused'] && 'private' === get_post_status(40) && 'inherit' === get_post_status(41), 'with --apply the removed picture becomes private, the kept one stays inherit, and the unused count is reported');
retention_check(is_file($protected_dir . '/40/original.jpg') && 'marked bytes' === file_get_contents($protected_dir . '/40/original.jpg') && !is_file($family_directory . '/cli-marked.jpg'), 'the marked picture is protected and its public file is gone');
retention_check(is_file($protected_dir . '/41/original.jpg') && is_file($family_directory . '/cli-library.jpg'), 'the library picture is protected and keeps its public file');
retention_check(array() === $GLOBALS['cli_warnings'], 'the migration reports no failures');

echo 'Calendar media retention guard passed (' . (int) $GLOBALS['retention_check_count'] . " checks).\n";
retention_remove_tree($run_dir);
