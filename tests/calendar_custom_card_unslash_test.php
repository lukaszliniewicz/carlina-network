<?php

// The reader's translation: the English source in these checks.
function esc_attr__( $text, $domain = 'default' ) {
	return (string) $text;
}
function esc_html__( $text, $domain = 'default' ) {
	return (string) $text;
}

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
/**
 * WordPress adds a backslash before each quote in posted values. The calendar's settings save must remove it once, so
 * a link in the custom card keeps its quotes, and a second save of the page changes nothing. The card stored by the
 * earlier save holds one more level of backslashes per save; the WP-CLI command removes one level, counts it first,
 * and changes nothing without --apply.
 */

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

$GLOBALS['card_assertions'] = 0;

function card_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['card_assertions']++;
}

// Stand-ins for the WordPress functions the settings page and the command call. wp_unslash() is WordPress's own
// definition; the rest only keep their input or print it plainly.
$GLOBALS['card_options'] = array();

function add_action(...$args) {}
function get_option($name, $default = false) {
    return array_key_exists($name, $GLOBALS['card_options']) ? $GLOBALS['card_options'][$name] : $default;
}
function update_option($name, $value) {
    $GLOBALS['card_options'][$name] = $value;
    return true;
}
function check_admin_referer(...$args) { return true; }
function wp_nonce_field(...$args) {}
function wp_unslash($value) {
    return is_array($value) ? array_map('wp_unslash', $value) : stripslashes($value);
}
function wp_kses_post($value) { return $value; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($key) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $key)); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function checked(...$args) {}
function selected(...$args) {}
function wp_get_attachment_image_src(...$args) { return false; }
function wp_editor(...$args) {}
function wp_dropdown_pages(...$args) {}
function submit_button(...$args) {}
function iarf_network_short_name() { return 'IARF'; }

class WP_CLI {
    public static $lines = array();
    public static function line($text) { self::$lines[] = (string) $text; }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once $includes . '/class-iarf-cal-admin.php';

const CARD_HTML = '<p><a href="https://example.org/join">Join us, it\'s free</a></p>';

// The form posts what WordPress has slashed: every quote and backslash gains one backslash before the request runs.
function post_settings(array $fields): void {
    $_POST = array(
        'submit' => 'Save',
        'default_page' => '0',
        'default_image_id' => '0',
        'event_url_base' => addslashes("calendar's"),
    ) + array_map('addslashes', $fields);
    ob_start();
    (new IARF_Cal_Admin())->settings_page();
    ob_end_clean();
}

// The save stores the card and the URL base as typed.
post_settings(array('custom_card_content' => CARD_HTML));
card_assert(CARD_HTML === $GLOBALS['card_options']['iarf_cal_custom_card_content'], 'the custom card is stored as typed, with its quotes');
card_assert("calendar's" === $GLOBALS['card_options']['iarf_cal_event_url_base'], 'the event URL base is stored as typed');

// The page shows the stored card in the editor, and the editor posts it back: a second save keeps it unchanged.
post_settings(array('custom_card_content' => $GLOBALS['card_options']['iarf_cal_custom_card_content']));
card_assert(CARD_HTML === $GLOBALS['card_options']['iarf_cal_custom_card_content'], 'saving the page again leaves the custom card unchanged');

// The card stored before the fix: two saves with the old code added two levels of backslashes.
$damaged = addslashes(addslashes(CARD_HTML));
$one_level = addslashes(CARD_HTML);
$GLOBALS['card_options']['iarf_cal_custom_card_content'] = $damaged;
$removed_now = substr_count($damaged, '\\') - substr_count($one_level, '\\');

require_once $includes . '/class-iarf-cal-custom-card-command.php';
$command = new IARF_Cal_Custom_Card_Command();

// Without --apply the command counts what one level removes and changes nothing.
WP_CLI::$lines = array();
$command(array(), array());
card_assert($GLOBALS['card_options']['iarf_cal_custom_card_content'] === $damaged, 'a count without --apply changes nothing');
card_assert(in_array(sprintf('The custom card has %d backslashes; one level removes %d of them, and %d would remain. Nothing was changed. Run again with --apply to store the card with that level removed.', substr_count($damaged, '\\'), $removed_now, substr_count($one_level, '\\')), WP_CLI::$lines, true), 'the report counts the backslashes one level would remove');

// With --apply one level goes, and the report says how many remain.
WP_CLI::$lines = array();
$command(array(), array('apply' => true));
card_assert($GLOBALS['card_options']['iarf_cal_custom_card_content'] === $one_level, 'one --apply run removes exactly one level of backslashes');
card_assert(in_array(sprintf('Stored. %d backslashes remain; run again with --apply to remove the next level.', substr_count($one_level, '\\')), WP_CLI::$lines, true), 'the apply report says how many backslashes remain');

// The next level, then the card is clean and the command has nothing left to do.
WP_CLI::$lines = array();
$command(array(), array('apply' => true));
card_assert($GLOBALS['card_options']['iarf_cal_custom_card_content'] === CARD_HTML, 'a second --apply run restores the card as typed');
card_assert(in_array('Stored. No backslashes remain.', WP_CLI::$lines, true), 'the report says when no backslashes remain');

WP_CLI::$lines = array();
$command(array(), array('apply' => true));
card_assert(in_array('The custom card has no backslashes to remove.', WP_CLI::$lines, true), 'a clean card is reported and not rewritten');
card_assert($GLOBALS['card_options']['iarf_cal_custom_card_content'] === CARD_HTML, 'a clean card stays as it is');

echo 'Calendar custom card unslash test passed (' . (int) $GLOBALS['card_assertions'] . " assertions).\n";
