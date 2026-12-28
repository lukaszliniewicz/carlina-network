<?php
/**
 * The subscribe modal asks a signed-out visitor for no e-mail address: a visitor cannot subscribe, so the field
 * could only be typed into and copied into a link. A member sees the address of the account the notices go to.
 *
 * Run with: php tests/calendar_subscribe_modal_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['subscribe_modal_test'] = array('logged_in' => false, 'failures' => array(), 'passes' => 0);

function subscribe_modal_check(bool $condition, string $message): void {
    if ($condition) {
        $GLOBALS['subscribe_modal_test']['passes']++;
        return;
    }
    $GLOBALS['subscribe_modal_test']['failures'][] = $message;
}

function __($text, $domain = '') { unset($domain); return $text; }
function _e($text, $domain = '') { unset($domain); echo $text; }
function esc_html_e($text, $domain = '') { unset($domain); echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html__($text, $domain = '') { unset($domain); return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr_e($text, $domain = '') { unset($domain); echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_url_raw($url) { return (string) $url; }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function is_user_logged_in() { return $GLOBALS['subscribe_modal_test']['logged_in']; }
function wp_get_current_user() { return (object) array('ID' => 7, 'user_email' => 'member@example.test', 'display_name' => 'Member'); }

final class IARF_Cal_Database {
    public static function get_categories() {
        return array((object) array('id' => 3, 'category_name' => 'Lectures'));
    }

    public static function get_organisers($args = array()) {
        unset($args);
        return array((object) array('organiser_name' => 'Secretariat'));
    }
}

require_once $includes . '/class-iarf-cal-display.php';

/** The modal as a visitor or a member would be shown it. */
function subscribe_modal_html(bool $logged_in): string {
    $GLOBALS['subscribe_modal_test']['logged_in'] = $logged_in;
    $display = (new ReflectionClass('IARF_Cal_Display'))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod($display, 'render_subscribe_modal');
    $method->setAccessible(true);
    ob_start();
    $method->invoke($display);
    return (string) ob_get_clean();
}

$visitor = subscribe_modal_html(false);
subscribe_modal_check(str_contains($visitor, 'id="iarf-cal-subscribe-modal"'), 'the subscribe modal is printed for a visitor');
subscribe_modal_check(str_contains($visitor, 'name="subscribe_categories[]"'), 'a visitor still sees the categories to choose from');
subscribe_modal_check(!str_contains($visitor, 'iarf-cal-subscribe-email'), 'a visitor is not asked for an e-mail address');
subscribe_modal_check(!preg_match('/<input[^>]*name="email"/', $visitor), 'no input in the modal collects an e-mail address for a visitor');

$member = subscribe_modal_html(true);
subscribe_modal_check(str_contains($member, 'value="member@example.test" disabled'), 'a member sees the address of the account, read-only');
subscribe_modal_check(!str_contains($member, 'iarf-cal-subscribe-email'), 'a member is not asked for an address in the modal either');
subscribe_modal_check(!preg_match('/<input[^>]*name="email"/', $member), 'no input in the modal collects an e-mail address for a member');

if ($GLOBALS['subscribe_modal_test']['failures']) {
    foreach ($GLOBALS['subscribe_modal_test']['failures'] as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}
echo "Calendar subscribe modal test passed ({$GLOBALS['subscribe_modal_test']['passes']} checks).\n";
