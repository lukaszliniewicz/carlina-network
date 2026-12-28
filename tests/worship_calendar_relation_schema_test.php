<?php
/**
 * Focused schema-failure contract for the worship relation migration.
 *
 * The migration must never mark its version after a failed dbDelta/verification,
 * because doing so would permanently suppress repair and silently serve an
 * incomplete relation store. This test exercises the verifier and the throttled
 * retry path with a fake wpdb, then leaves the real database untouched.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$plugin_root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$temporary_root = rtrim(sys_get_temp_dir(), '/') . '/iarf-worship-schema-' . bin2hex(random_bytes(6));
mkdir($temporary_root . '/wp-admin/includes', 0777, true);
file_put_contents($temporary_root . '/wp-admin/includes/upgrade.php', "<?php\nfunction dbDelta(\$sql) { return array(); }\n");

define('ABSPATH', $temporary_root . '/');
define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
define('IARF_CAL_NETWORK_MODULE', true);

if (!class_exists('WP_Error')) {
    class WP_Error {
        public $code;
        public $message;
        public $data;
        public function __construct($code = '', $message = '', $data = array()) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }
        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) { return $thing instanceof WP_Error; }
}
if (!function_exists('__')) {
    function __($text, $domain = null) { return $text; }
}
if (!function_exists('apply_filters')) {
    function apply_filters($hook, $value, ...$args) {
        // The install runs only when something supplies the catalogue, so the test supplies one when it needs it.
        return 'iarf_cal_worship_source' === $hook && isset($GLOBALS['schema_test_worship_source']) ? $GLOBALS['schema_test_worship_source'] : $value;
    }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) { return null; }
}
if (!function_exists('add_action')) {
    function add_action($hook, $callback, $priority = 10, $accepted = 1) {
        $GLOBALS['worship_schema_hooks'][] = array($hook, $callback, $priority, $accepted);
    }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $GLOBALS['worship_schema_options'][$key] ?? $default; }
}
if (!function_exists('update_option')) {
    function update_option($key, $value, $autoload = null) {
        $GLOBALS['worship_schema_options'][$key] = $value;
        return true;
    }
}
if (!function_exists('get_transient')) {
    function get_transient($key) { return $GLOBALS['worship_schema_transients'][$key] ?? false; }
}
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $ttl = 0) {
        $GLOBALS['worship_schema_transients'][$key] = $value;
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($key) {
        unset($GLOBALS['worship_schema_transients'][$key]);
        return true;
    }
}
if (!function_exists('get_current_blog_id')) {
    function get_current_blog_id() { return 1; }
}

final class Worship_Schema_Fake_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $complete = false;

    public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
    public function esc_like($value) { return $value; }
    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback('/%[idsf]/', static function ($matches) use (&$index, $args) {
            $value = $args[$index] ?? '';
            ++$index;
            if ('i' === strtolower($matches[0][1])) {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            if ('d' === strtolower($matches[0][1])) {
                return (string) (int) $value;
            }
            return "'" . str_replace("'", "\'", (string) $value) . "'";
        }, $query);
    }
    public function get_var($query) {
        if (false !== strpos($query, 'SHOW TABLES')) {
            return 'wp_iarf_cal_worship_links';
        }
        return null;
    }
    public function get_results($query, $output = null) {
        if (false !== strpos($query, 'SHOW COLUMNS')) {
            $columns = array('id', 'event_id', 'entity_id', 'offering_id', 'language_codes', 'created_at', 'updated_at');
            if (!$this->complete) {
                $columns = array('id', 'event_id');
            }
            return array_map(static function ($field) {
                return array('Field' => $field);
            }, $columns);
        }
        if (false !== strpos($query, 'SHOW INDEX')) {
            if (!$this->complete) {
                return array(array('Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'id'));
            }
            return array(
                array('Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'id'),
                array('Key_name' => 'event_entity_offering', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'event_id'),
                array('Key_name' => 'event_entity_offering', 'Non_unique' => 0, 'Seq_in_index' => 2, 'Column_name' => 'entity_id'),
                array('Key_name' => 'event_entity_offering', 'Non_unique' => 0, 'Seq_in_index' => 3, 'Column_name' => 'offering_id'),
                array('Key_name' => 'entity_offering', 'Non_unique' => 1, 'Seq_in_index' => 1, 'Column_name' => 'entity_id'),
                array('Key_name' => 'entity_offering', 'Non_unique' => 1, 'Seq_in_index' => 2, 'Column_name' => 'offering_id'),
                array('Key_name' => 'entity_offering', 'Non_unique' => 1, 'Seq_in_index' => 3, 'Column_name' => 'event_id'),
            );
        }
        return array();
    }
    public function query($query) { return true; }
}

function worship_schema_assert($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "Worship schema contract failed: {$message}\n");
        exit(1);
    }
}

require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once $plugin_root . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-relation.php';
require_once __DIR__ . '/fixtures/worship_source_stand_in.php';

$GLOBALS['schema_test_worship_source'] = new Worship_Source_Stand_In();

$GLOBALS['worship_schema_options'] = array();
$GLOBALS['worship_schema_transients'] = array();
$GLOBALS['wpdb'] = new Worship_Schema_Fake_Wpdb();
$GLOBALS['wpdb']->complete = false;

worship_schema_assert(IARF_Cal_Worship_Relation::schema_specification_is_complete(
    array_map(static fn($field) => array('Field' => $field), array('id', 'event_id', 'entity_id', 'offering_id', 'language_codes')),
    array(
        array('Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'id'),
        array('Key_name' => 'event_entity_offering', 'Non_unique' => 0, 'Seq_in_index' => 1, 'Column_name' => 'event_id'),
        array('Key_name' => 'event_entity_offering', 'Non_unique' => 0, 'Seq_in_index' => 2, 'Column_name' => 'entity_id'),
        array('Key_name' => 'event_entity_offering', 'Non_unique' => 0, 'Seq_in_index' => 3, 'Column_name' => 'offering_id'),
        array('Key_name' => 'entity_offering', 'Non_unique' => 1, 'Seq_in_index' => 1, 'Column_name' => 'entity_id'),
        array('Key_name' => 'entity_offering', 'Non_unique' => 1, 'Seq_in_index' => 2, 'Column_name' => 'offering_id'),
        array('Key_name' => 'entity_offering', 'Non_unique' => 1, 'Seq_in_index' => 3, 'Column_name' => 'event_id'),
    )
), 'complete specification must pass');

worship_schema_assert(!IARF_Cal_Worship_Relation::schema_specification_is_complete(
    array_map(static fn($field) => array('Field' => $field), array('id', 'event_id')),
    array()
), 'an incomplete table must not pass verification');

IARF_Cal_Worship_Relation::maybe_install();
worship_schema_assert(false === get_option(IARF_Cal_Worship_Relation::SCHEMA_OPTION, false), 'a failed install must not mark the schema version');
worship_schema_assert(false !== get_transient(IARF_Cal_Worship_Relation::RETRY_TRANSIENT), 'a failed install must set the retry backoff');
worship_schema_assert(false === IARF_Cal_Worship_Relation::is_available(), 'an incomplete schema must fail closed');

$GLOBALS['wpdb']->complete = true;
$GLOBALS['worship_schema_transients'] = array();
worship_schema_assert(true === IARF_Cal_Worship_Relation::install_schema(), 'a complete schema must install');
worship_schema_assert(IARF_Cal_Worship_Relation::SCHEMA_VERSION === get_option(IARF_Cal_Worship_Relation::SCHEMA_OPTION, false), 'a verified install must mark the schema version');
worship_schema_assert(true === IARF_Cal_Worship_Relation::is_available(), 'a verified schema must be available');

$hooks = array_column($GLOBALS['worship_schema_hooks'] ?? array(), 1);
worship_schema_assert(in_array(array('IARF_Cal_Worship_Relation', 'maybe_install'), $hooks, true), 'the Network-guarded migration hook must be registered once');

echo "Worship relation schema failure contract passed.\n";
