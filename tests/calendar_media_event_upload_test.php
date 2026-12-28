<?php

declare(strict_types=1);

// An event picture uploaded from an event form is stored in protected storage only. Its public file
// appears when an event that uses it is public, and goes again when the event is restricted.
$scratch = getenv('IARF_MEDIA_RETENTION_TEST_SCRATCH') ?: sys_get_temp_dir() . '/iarf-calendar-media-retention';
$run_dir = rtrim($scratch, '/') . '/upload-' . getmypid() . '-' . time();
$uploads_dir = $run_dir . '/uploads';
$wordpress_dir = $run_dir . '/wordpress';
$protected_dir = $run_dir . '/protected';
foreach (array($run_dir, $uploads_dir, $wordpress_dir, $protected_dir) as $directory) {
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
        fwrite(STDERR, "Could not create the upload-test scratch directory.\n");
        exit(1);
    }
}
mkdir($wordpress_dir . '/wp-admin/includes', 0750, true);
file_put_contents($wordpress_dir . '/wp-admin/includes/image.php', "<?php\nfunction wp_generate_attachment_metadata(\$attachment_id, \$file) {\n    return array('file' => basename(\$file), 'sizes' => array());\n}\n");

define('ABSPATH', $wordpress_dir . '/');
define('ARRAY_A', 'ARRAY_A');
define('IARF_CAL_PROTECTED_MEDIA_DIR', $protected_dir);

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct($code = '', $message = '', $data = array()) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_data() {
        return $this->data;
    }
}

class WP_REST_Response {
    public $data;
    public $status;

    public function __construct($data = null, $status = 200) {
        $this->data = $data;
        $this->status = $status;
    }
}

abstract class WP_REST_Request {
    abstract public function get_file_params();
}

final class IARF_Media_Storage_Manager {
    public static string $work_dir = '';

    public static function prepare_work_dir(string $name): string {
        self::$work_dir = $GLOBALS['run_dir'] . '/' . $name;
        if (!is_dir(self::$work_dir)) {
            mkdir(self::$work_dir, 0700, true);
        }
        return self::$work_dir;
    }
}

class UploadTestRequest extends WP_REST_Request {
    private $files;

    public function __construct($files) {
        $this->files = $files;
    }

    public function get_file_params() {
        return $this->files;
    }
}

class UploadTestWpdb {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $postmeta = 'wp_postmeta';
    public $last_error = '';
    public $last_template = '';
    public $last_args = array();

    public function esc_like($value) {
        return addcslashes((string) $value, '_%\\');
    }

    public function prepare($query, $args) {
        $args = is_array($args) ? array_values($args) : array_slice(func_get_args(), 1);
        $this->last_template = (string) $query;
        $this->last_args = $args;
        $index = 0;
        return preg_replace_callback('/%[sdi]/', function ($matches) use (&$index, $args) {
            $value = $args[$index] ?? null;
            $index++;
            if ('%i' === $matches[0]) {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            return '%d' === $matches[0] ? (string) (int) $value : "'" . str_replace("'", "''", (string) $value) . "'";
        }, (string) $query);
    }

    // Every table exists, nothing refers to a picture, and an event is its own family.
    public function get_var($query) {
        $this->last_error = '';
        if (0 === strpos($this->last_template, 'SHOW TABLES LIKE')) {
            return str_replace('\\', '', (string) $this->last_args[0]);
        }
        if (0 === strpos($this->last_template, 'SHOW COLUMNS')) {
            return null;
        }
        if (0 === strpos($this->last_template, 'SELECT COALESCE(NULLIF(parent_id')) {
            return (string) (int) $this->last_args[0];
        }
        return '0';
    }

    public function get_results($query, $output = null) {
        $this->last_error = '';
        return array();
    }
}

class IARF_Media_Registry {
    public static function get_object_by_attachment_id($attachment_id) {
        return null;
    }

    public static function get_references($object_id) {
        return array();
    }
}

$GLOBALS['wpdb'] = new UploadTestWpdb();
$GLOBALS['upload_test'] = array(
    'logged_in' => true,
    'can_upload' => true,
    'approved' => true,
    'user' => 9,
    'next_id' => 700,
    'attachments' => array(),
    'deleted' => array(),
    'uploads_dir' => $uploads_dir,
    'meta' => array(),
    'files' => array(),
    'checks' => 0,
);

function wp_delete_file($path) {
    @unlink($path);
}

function is_wp_error($value) {
    return $value instanceof WP_Error;
}

function is_user_logged_in() {
    return $GLOBALS['upload_test']['logged_in'];
}

function current_user_can($capability) {
    return 'upload_files' === $capability && $GLOBALS['upload_test']['can_upload'];
}

function get_current_user_id() {
    return $GLOBALS['upload_test']['user'];
}

function iarf_user_is_approved($user_id) {
    return $GLOBALS['upload_test']['approved'];
}

function iarf_user_can_manage_own_app_media($user_id = 0) {
    return $GLOBALS['upload_test']['app_media'];
}

function absint($value) {
    return abs((int) $value);
}

function add_action(...$args) {
    return true;
}

function add_filter(...$args) {
    return true;
}

function apply_filters($hook, $value, ...$args) {
    return $value;
}

function wp_max_upload_size() {
    return 1048576;
}

function wp_get_upload_dir() {
    $basedir = $GLOBALS['upload_test']['uploads_dir'];
    return array(
        'basedir' => $basedir,
        'baseurl' => 'https://example.test/wp-content/uploads',
        'subdir'  => '/2026/12',
        'path'    => $basedir . '/2026/12',
        'error'   => false,
    );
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

function sanitize_file_name($name) {
    return trim(preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $name), '-.');
}

function sanitize_text_field($text) {
    return trim((string) $text);
}

function wp_unique_filename($directory, $name) {
    $candidate = $name;
    $stem = pathinfo($name, PATHINFO_FILENAME);
    $extension = pathinfo($name, PATHINFO_EXTENSION);
    $counter = 1;
    while (file_exists(rtrim($directory, '/') . '/' . $candidate)) {
        $candidate = $stem . '-' . $counter++ . '.' . $extension;
    }
    return $candidate;
}

function wp_insert_attachment($attachment, $file, $parent = 0, $wp_error = false) {
    $id = $GLOBALS['upload_test']['next_id']++;
    $relative = substr((string) $file, strlen($GLOBALS['upload_test']['uploads_dir']) + 1);
    $GLOBALS['upload_test']['attachments'][$id] = $attachment;
    $GLOBALS['upload_test']['meta'][$id]['_wp_attached_file'] = $relative;
    return $id;
}

function __($text, $domain = 'default') {
    return $text;
}

// The attachment's status, as WordPress keeps it: the stand-in records what the code writes.
function get_post_status($attachment_id) {
    return $GLOBALS['upload_test']['attachments'][(int) $attachment_id]['post_status'] ?? '';
}

function wp_update_post($post) {
    $GLOBALS['upload_test']['attachments'][(int) $post['ID']]['post_status'] = (string) $post['post_status'];
    return (int) $post['ID'];
}

function wp_delete_attachment($attachment_id, $force = false) {
    $GLOBALS['upload_test']['deleted'][] = (int) $attachment_id;
    unset($GLOBALS['upload_test']['attachments'][(int) $attachment_id]);
    return true;
}

function get_attached_file($attachment_id) {
    $relative = $GLOBALS['upload_test']['meta'][(int) $attachment_id]['_wp_attached_file'] ?? '';
    return '' === $relative ? false : $GLOBALS['upload_test']['uploads_dir'] . '/' . $relative;
}

function get_post_meta($attachment_id, $key, $single = false) {
    return $GLOBALS['upload_test']['meta'][(int) $attachment_id][$key] ?? '';
}

function update_post_meta($attachment_id, $key, $value) {
    $GLOBALS['upload_test']['meta'][(int) $attachment_id][$key] = $value;
    return true;
}

function delete_post_meta($attachment_id, $key) {
    unset($GLOBALS['upload_test']['meta'][(int) $attachment_id][$key]);
    return true;
}

function wp_update_attachment_metadata($attachment_id, $metadata) {
    $GLOBALS['upload_test']['meta'][(int) $attachment_id]['_wp_attachment_metadata'] = $metadata;
    return true;
}

function get_post_mime_type($attachment_id) {
    return (string) ($GLOBALS['upload_test']['attachments'][(int) $attachment_id]['post_mime_type'] ?? '');
}

function wp_basename($path) {
    return basename((string) $path);
}

function sanitize_key($key) {
    return strtolower(preg_replace('/[^a-z0-9_\-]/', '', (string) $key));
}

function get_option($key, $default = false) {
    return $GLOBALS['upload_test']['options'][$key] ?? $default;
}

function update_option($key, $value, $autoload = null) {
    $GLOBALS['upload_test']['options'][$key] = $value;
    return true;
}

function wp_next_scheduled($hook) {
    return false;
}

function wp_schedule_single_event($timestamp, $hook) {
    return true;
}

// The real rule from calendar helpers: approved, not a group event, not restricted to listed users.
function iarf_cal_event_image_is_public($event) {
    return isset($event->status)
        && 'approved' === (string) $event->status
        && empty($event->working_group_id)
        && empty($event->allowed_users);
}

function upload_check($condition, $message) {
    $GLOBALS['upload_test']['checks']++;
    if (!$condition) {
        fwrite(STDERR, "Calendar event upload test failed: {$message}\n");
        exit(1);
    }
}

function upload_files_below($directory) {
    $found = array();
    foreach (scandir($directory) ?: array() as $name) {
        if ('.' === $name || '..' === $name) {
            continue;
        }
        $path = $directory . '/' . $name;
        if (is_dir($path)) {
            $found = array_merge($found, upload_files_below($path));
        } else {
            $found[] = $path;
        }
    }
    return $found;
}

function upload_remove_tree($directory) {
    if (!is_dir($directory)) {
        return;
    }
    foreach (scandir($directory) ?: array() as $name) {
        if ('.' === $name || '..' === $name) {
            continue;
        }
        $path = $directory . '/' . $name;
        if (is_dir($path) && !is_link($path)) {
            upload_remove_tree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($directory);
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-media-picture-copy.php';

// The copy step is written once, and only it compares the copy's size with the original.
$class_source = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-protected-media.php');
upload_check(1 === substr_count($class_source, 'copy($source, $target)'), 'the picture copy step is written in one place');
upload_check(1 === substr_count($class_source, 'filesize($target) === filesize($source)'), 'only that copy step compares sizes with the original');

function upload_event($id, $status, $image_id, $working_group_id = 0, $allowed_users = '') {
    return (object) array(
        'id' => $id,
        'status' => $status,
        'image_id' => $image_id,
        'working_group_id' => $working_group_id,
        'allowed_users' => $allowed_users,
        'parent_id' => 0,
    );
}

$upload_test_member = $GLOBALS['upload_test']['user'];
// Who may upload: an approved member, under the app's own rule for media or with WordPress's upload right.
$GLOBALS['upload_test']['logged_in'] = false;
$GLOBALS['upload_test']['user'] = 0;
upload_check(false === IARF_Cal_Protected_Media::can_upload_event_picture(), 'a signed-out visitor may not upload an event picture');
$GLOBALS['upload_test']['logged_in'] = true;
$GLOBALS['upload_test']['user'] = $upload_test_member;
$GLOBALS['upload_test']['can_upload'] = false;
$GLOBALS['upload_test']['app_media'] = false;
upload_check(false === IARF_Cal_Protected_Media::can_upload_event_picture(), 'a user with neither right may not upload an event picture');
$GLOBALS['upload_test']['app_media'] = true;
upload_check(true === IARF_Cal_Protected_Media::can_upload_event_picture(), 'an approved member without the WordPress upload right may upload an event picture, as with other media in the app');
$GLOBALS['upload_test']['approved'] = false;
upload_check(false === IARF_Cal_Protected_Media::can_upload_event_picture(), 'an unapproved member may not upload an event picture');
$GLOBALS['upload_test']['can_upload'] = true;
upload_check(false === IARF_Cal_Protected_Media::can_upload_event_picture(), 'nor with the WordPress upload right');
$GLOBALS['upload_test']['approved'] = true;
$GLOBALS['upload_test']['app_media'] = false;
upload_check(true === IARF_Cal_Protected_Media::can_upload_event_picture(), 'an approved member with the WordPress upload right may upload an event picture');

// A file that did not arrive as an HTTP upload is refused before anything is stored.
$not_uploaded = $run_dir . '/not-uploaded.png';
file_put_contents($not_uploaded, 'not an upload');
$refused = IARF_Cal_Protected_Media::upload_event_picture(new UploadTestRequest(array('picture' => array(
    'tmp_name' => $not_uploaded,
    'error'    => UPLOAD_ERR_OK,
    'size'     => 10,
    'name'     => 'not-uploaded.png',
))));
upload_check(is_wp_error($refused) && 'iarf_cal_picture_missing' === $refused->get_error_code(), 'a file that was not uploaded over HTTP is refused');
upload_check(array() === $GLOBALS['upload_test']['attachments'], 'a refused upload creates no attachment');

// A valid PNG: protected copy, a private attachment, the origin mark, and no public file.
$png = $run_dir . '/source.png';
$image = imagecreatetruecolor(6, 4);
imagepng($image, $png);
$png_bytes = file_get_contents($png);
$stored = IARF_Cal_Protected_Media::store_event_picture($png, 'Retreat Photo.PNG', 9);
upload_check(is_array($stored) && 700 === $stored['attachment_id'] && 'image/png' === $stored['mime_type'] && 6 === $stored['width'] && 4 === $stored['height'], 'a valid picture is stored and reported');
upload_check(is_file($protected_dir . '/700/original.png') && $png_bytes === file_get_contents($protected_dir . '/700/original.png'), 'the protected copy has the uploaded bytes');
upload_check('private' === ($GLOBALS['upload_test']['attachments'][700]['post_status'] ?? ''), 'the attachment is private until an event uses it publicly');
upload_check('1' === get_post_meta(700, '_iarf_cal_event_upload'), 'the upload is marked as made for an event');
upload_check(array() === upload_files_below($uploads_dir), 'no file is written to the public uploads folder');
upload_check(true === ($GLOBALS['upload_test']['meta'][700]['_iarf_cal_protected_media']['public_removed'] ?? false), 'the registry records that no public file exists');
upload_check('Retreat-Photo.png' === ($GLOBALS['upload_test']['meta'][700]['_iarf_cal_protected_media']['original_name'] ?? ''), 'the file name is sanitised and its extension follows the real type');

// Not a picture: refused, and nothing is stored.
$fake = $run_dir . '/fake.png';
file_put_contents($fake, 'plain text, not an image');
$not_a_picture = IARF_Cal_Protected_Media::store_event_picture($fake, 'fake.png', 9);
upload_check(is_wp_error($not_a_picture) && 'iarf_cal_picture_type' === $not_a_picture->get_error_code(), 'a file that is not a picture is refused');
upload_check(!isset($GLOBALS['upload_test']['attachments'][701]), 'a refused file creates no attachment');

// A protected copy that cannot be written: the attachment is removed again and no public file exists.
mkdir($protected_dir . '/701/original.png', 0750, true);
set_error_handler(static function () {
    return true;
});
$copy_failed = IARF_Cal_Protected_Media::store_event_picture($png, 'blocked.png', 9);
restore_error_handler();
upload_check(is_wp_error($copy_failed) && 'iarf_cal_media_copy_failed' === $copy_failed->get_error_code(), 'a failed protected copy is reported');
upload_check(in_array(701, $GLOBALS['upload_test']['deleted'], true) && !isset($GLOBALS['upload_test']['attachments'][701]), 'a failed protected copy leaves no attachment behind');
upload_check(array() === upload_files_below($uploads_dir), 'a failed protected copy leaves no public file');

// A phone photo, 40 by 20 as stored and held upright by orientation 6, with a GPS position block: what is kept is
// upright, has no position, and the working copy is gone.
$photo = $run_dir . '/phone.jpg';
$image = imagecreatetruecolor(40, 20);
ob_start();
imagejpeg($image, null, 90);
$jpeg = (string) ob_get_clean();
$tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 2) . pack('vvVv', 0x0112, 3, 1, 6) . "\0\0" . pack('vvVV', 0x8825, 4, 1, 38) . pack('V', 0)
    . pack('v', 1) . pack('vvV', 0x0001, 2, 2) . "N\0\0\0" . pack('V', 0);
$jfif_end = 4 + unpack('n', substr($jpeg, 4, 2))[1];
file_put_contents($photo, substr($jpeg, 0, $jfif_end) . "\xFF\xE1" . pack('n', 8 + strlen($tiff)) . "Exif\0\0" . $tiff . substr($jpeg, $jfif_end));
$from_phone = IARF_Cal_Protected_Media::store_event_picture($photo, 'phone.jpg', 9);
$phone_id = is_array($from_phone) ? (int) $from_phone['attachment_id'] : 0;
$kept = (string) @file_get_contents($protected_dir . '/' . $phone_id . '/original.jpg');
upload_check(is_array($from_phone) && 20 === $from_phone['width'] && 40 === $from_phone['height'], 'a photo held upright is stored upright, with its real size');
upload_check('' !== $kept && !str_contains($kept, "Exif\0\0"), 'the stored photo carries no position');
upload_check(array() === glob(IARF_Media_Storage_Manager::$work_dir . '/*'), 'the working copy is removed');

// The whole cycle: a picture uploaded for a public event is public; restricted, it goes; public again, it comes back.
$public = upload_event(60, 'approved', 700);
upload_check(true === IARF_Cal_Protected_Media::sync_event($public), 'a public event gets its picture');
$public_path = get_attached_file(700);
upload_check(is_file($public_path) && $png_bytes === file_get_contents($public_path), 'the public event shows the uploaded picture');
upload_check('inherit' === get_post_status(700), 'a picture with a public file is an inherit attachment, as any uploaded picture is');

$restricted = upload_event(60, 'approved', 700, 0, 'member-list');
IARF_Cal_Protected_Media::sync_event($restricted);
upload_check(!is_file($public_path), 'a picture uploaded for a restricted event leaves no public file');
upload_check('private' === get_post_status(700), 'a picture without a public file is private, so anonymous listings do not show it');
upload_check(is_file($protected_dir . '/700/original.png') && $png_bytes === file_get_contents($protected_dir . '/700/original.png'), 'the restricted event keeps its picture in protected storage');

upload_check(true === IARF_Cal_Protected_Media::sync_event($public), 'the event is public again');
upload_check(is_file($public_path) && $png_bytes === file_get_contents($public_path), 'the picture is shown publicly again');
upload_check('inherit' === get_post_status(700), 'the attachment is inherit again once its public file is back');

echo 'Calendar event upload test passed (' . (int) $GLOBALS['upload_test']['checks'] . " checks).\n";
upload_remove_tree($run_dir);
