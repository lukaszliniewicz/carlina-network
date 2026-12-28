<?php
/**
 * A roster item's participants reach the display as they were stored. The display used to look for a BuddyPress
 * function that BuddyPress 12 no longer has, so that lookup never found anything; it is removed, and nothing else
 * about the participants changes.
 *
 * Run with: php tests/calendar_roster_participants_display_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

$GLOBALS['participants_test_failures'] = array();
$GLOBALS['participants_test_passes'] = 0;

function participants_check(bool $condition, string $message): void {
    if ($condition) {
        $GLOBALS['participants_test_passes']++;
        return;
    }
    $GLOBALS['participants_test_failures'][] = $message;
}

function get_user_by($field, $value) {
    unset($field);
    return (object) array('display_name' => 'Member ' . (int) $value);
}
function __($text, $domain = 'default') { unset($domain); return $text; }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function get_option($name, $default = false) { unset($name); return $default; }
function absint($value) { return abs((int) $value); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_html__($text, $domain = 'default') { unset($domain); return htmlspecialchars((string) $text, ENT_QUOTES); }
function wp_unslash($value) { return $value; }
function home_url($path = '') { return 'https://network.example.test' . $path; }

$path = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';
require_once $path;

$item = (object) array(
    'manager_id' => 7,
    'participants' => json_encode(array(
        'lead' => array('id' => 11, 'name' => 'Ann'),
        'support' => array('id' => 12),
        'guest' => array('name' => 'Guest without an account'),
    )),
);
$prepared = IARF_Cal_Helpers::prepare_roster_item_for_display($item);

participants_check('Member 7' === $prepared->manager_name, 'the manager is named from the account');
participants_check(array(
    'lead' => array('id' => 11, 'name' => 'Ann'),
    'support' => array('id' => 12),
    'guest' => array('name' => 'Guest without an account'),
) === $prepared->participants, 'the participants come through exactly as stored, with no key added');

$source = file_get_contents(dirname($path) . '/traits/trait-iarf-cal-display-projection.php');
participants_check(false === strpos((string) $source, 'bp_core_get_user_url'), 'the display no longer looks for bp_core_get_user_url, which BuddyPress 12 does not have');

if ($GLOBALS['participants_test_failures']) {
    foreach ($GLOBALS['participants_test_failures'] as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}

echo 'Calendar roster participants display test passed (' . (int) $GLOBALS['participants_test_passes'] . " assertions).\n";
