<?php
/**
 * Meeting links of calendar events: a visitor gets the join link only for an event that
 * does not need a sign-in, an approved member always gets it, and the link is absent from
 * the prepared event, the schema, the .ics file and the Google Calendar link.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';
$includes = $calendar . '/includes';

if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['mlp_actor'] = 0;
$GLOBALS['mlp_approved'] = array(31 => true);

function get_current_user_id() { return (int) $GLOBALS['mlp_actor']; }
function is_user_logged_in() { return (int) $GLOBALS['mlp_actor'] > 0; }
function current_user_can($capability) { return false; }
function user_can($user_id, $capability) { return false; }
function iarf_user_is_approved($user_id) { return !empty($GLOBALS['mlp_approved'][(int) $user_id]); }
function groups_is_user_member($user_id, $group_id) { return false; }
function groups_is_user_admin($user_id, $group_id) { return false; }
function groups_is_user_mod($user_id, $group_id) { return false; }
function absint($value) { return abs((int) $value); }
function get_option($name, $default = false) {
    if ('iarf_cal_default_image_id' === $name) return 0;
    if ('iarf_cal_event_url_base' === $name) return 'event';
    return $default;
}
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function do_action($hook, ...$args) { return null; }
function apply_filters($hook, $value, ...$args) { return $value; }
function home_url($path = '') { return 'https://calendar.test' . $path; }
function trailingslashit($value) { return rtrim((string) $value, '/') . '/'; }
function esc_url($url) { return (string) $url; }
function esc_url_raw($url) { return preg_match('#^https?://#', (string) $url) ? (string) $url : ''; }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_sql($value) { return addslashes((string) $value); }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function sanitize_title($value) { return strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string) $value)); }
function sanitize_key($value) { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $value)); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function wp_strip_all_tags($text) { return trim(strip_tags((string) $text)); }
function wp_kses_post($text) { return (string) $text; }
function wpautop($text) { return '<p>' . (string) $text . '</p>'; }
function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }
function add_query_arg($key, $value, $url) { return $url . '?' . $key . '=' . rawurlencode((string) $value); }
function get_permalink($id = 0) { return 'https://calendar.test/page/'; }
function iarf_network_short_name() { return 'IARF'; }
function strip_shortcodes($text) { return preg_replace('/\[[^\]]*\]/', '', (string) $text); }
function wp_html_excerpt($text, $length, $more = '') { return mb_substr((string) $text, 0, $length); }
function wp_get_attachment_image_src($id, $size = 'thumbnail') { return false; }
function wp_get_attachment_url($id) { return ''; }
function get_user_by($field, $value) { return false; }
function __($text, $domain = 'default') { return $text; }
function _n($single, $plural, $number, $domain = 'default') { return 1 === (int) $number ? $single : $plural; }

final class IARF_Cal_Protected_Media {
    public static function apply_to_event($event) { return $event; }
}

function iarf_network_name(): string { return 'Example Network'; }
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/avatar-privacy.php';
require_once $includes . '/class-iarf-cal-meeting-links.php';
require_once $includes . '/class-iarf-cal-database.php';
require_once $includes . '/traits/trait-iarf-cal-media-export-helpers.php';
require_once $includes . '/traits/trait-iarf-cal-display-projection.php';
require_once $includes . '/class-iarf-cal-seo.php';

/**
 * The helper facade composes the same traits as production, so prepare and the URLs run their real code.
 */
final class IARF_Cal_Helpers {
    use IARF_Cal_Media_Export_Helpers_Trait;
    use IARF_Cal_Display_Projection_Trait;

    private static $lms_enrollment_cache = array();

    private static function is_all_day_event($event) { return !empty($event->all_day); }
    private static function get_all_day_export_range($event) { return array(null, null); }
}

function mlp_check($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

/** An approved, online, public event with a Zoom link and a conference page. */
function mlp_event(array $extra = array()) {
    return (object) array_merge(array(
        'id' => 4100,
        'title' => 'Members-only session',
        'slug' => 'members-only-session',
        'description' => 'Discussion for members.',
        'status' => 'approved',
        'event_type' => 'parent',
        'parent_id' => 0,
        'created_by' => 80,
        'allowed_users' => '',
        'working_group_id' => 0,
        'location_type' => 'online',
        'location_detail' => '',
        'country' => '',
        'online_link' => 'https://zoom.example.test/j/123456789?pwd=secret',
        'online_link_pending' => 0,
        'override_link' => 'https://zoom.example.test/conference-page',
        'use_override_link' => 1,
        'login_not_required' => 0,
        'start_date' => '2027-02-20 16:00:00',
        'end_date' => '2027-02-20 17:30:00',
        'event_timezone' => 'UTC',
        'all_day' => 0,
        'source_type' => null,
        'source_id' => 0,
        'source_sub_id' => 0,
        'course_link' => '',
        'category_name' => '',
        'sessions' => array(),
    ), $extra);
}

function mlp_as($user_id) {
    $GLOBALS['mlp_actor'] = (int) $user_id;
}

function mlp_prepare($event) {
    // Tags are supplied for the event and its sessions so that no database read is needed.
    $tags = array((int) $event->id => array());
    foreach ((array) ($event->sessions ?? array()) as $session) {
        $tags[(int) $session->id] = array();
    }
    return IARF_Cal_Helpers::prepare_event_for_display($event, null, $tags);
}

function mlp_unfold($ics) {
    return str_replace("\r\n ", '', (string) $ics);
}

function mlp_json($value) {
    return json_encode($value);
}

// --- A visitor (signed out) on an event that needs a sign-in ------------------------------------
mlp_as(0);
$prepared = mlp_prepare(mlp_event());
mlp_check(empty($prepared->online_link), 'a visitor is given no online link');
mlp_check(empty($prepared->override_link), 'a visitor is given no conference-page link');
mlp_check(!str_contains(mlp_json($prepared), 'zoom.example.test'), 'no meeting address appears anywhere in the prepared event');
mlp_check(!empty($prepared->join_requires_sign_in), 'a visitor is told the join needs a sign-in');
mlp_check(!str_contains((string) $prepared->google_calendar_url, 'zoom.example.test'), 'the Google Calendar link for a visitor carries no meeting address');

$schema = iarf_cal_build_event_schema(mlp_prepare(mlp_event()));
// One location is stored as a single node, several as a list.
$locations = isset($schema['location']['@type']) ? array($schema['location']) : (array) ($schema['location'] ?? array());
$virtual = array_values(array_filter($locations, static function ($location) {
    return is_array($location) && 'VirtualLocation' === ($location['@type'] ?? '');
}));
mlp_check(count($virtual) === 1, 'the schema has one virtual location');
mlp_check(($virtual[0]['url'] ?? '') === IARF_Cal_Helpers::get_event_url(mlp_event()), 'the schema points a visitor to the event page, not the meeting');
mlp_check(!str_contains(mlp_json($schema), 'zoom.example.test'), 'no meeting address in the JSON-LD for a visitor');

// The .ics text is built for the requester, as generate_ics_file() does. Folded lines are joined
// first, so a long address cannot hide across a fold.
$ics = mlp_unfold(IARF_Cal_Helpers::ics_for_current_user(mlp_event()));
mlp_check(!str_contains($ics, 'zoom.example.test'), 'the .ics file carries no meeting address for a visitor');
mlp_check(!str_contains($ics, 'Join online'), 'the .ics file has no join line for a visitor');
$google_source = IARF_Cal_Meeting_Links::project(mlp_event(), false);
parse_str((string) parse_url(IARF_Cal_Helpers::get_google_calendar_url($google_source), PHP_URL_QUERY), $google);
mlp_check(!str_contains((string) ($google['details'] ?? ''), 'zoom.example.test'), 'the Google link carries no meeting address for a visitor');

// --- A sessions event: the session inherits the parent's link, and the visitor loses it too ----
$session = (object) array_merge((array) mlp_event(), array(
    'id' => 4101, 'event_type' => 'session', 'parent_id' => 4100, 'online_link' => '', 'override_link' => '', 'use_override_link' => 0,
));
$parent = mlp_event(array('sessions' => array($session)));
$prepared_parent = mlp_prepare($parent);
mlp_check(!str_contains(mlp_json($prepared_parent), 'zoom.example.test'), 'a visitor gets no session link either');

// --- An approved member keeps the link -----------------------------------------------------------
mlp_as(31);
$member = mlp_prepare(mlp_event());
mlp_check($member->online_link === 'https://zoom.example.test/j/123456789?pwd=secret', 'an approved member keeps the online link');
mlp_check($member->override_link === 'https://zoom.example.test/conference-page', 'an approved member keeps the conference-page link');
mlp_check(empty($member->join_requires_sign_in), 'an approved member is not asked to sign in');
$member_ics = mlp_unfold(IARF_Cal_Helpers::ics_for_current_user(mlp_event()));
mlp_check(str_contains($member_ics, 'zoom.example.test'), 'an approved member keeps the link in the .ics file');

// --- A signed-in account that is not approved is treated as a visitor -----------------------------
mlp_as(41);
$pending = mlp_prepare(mlp_event());
mlp_check(empty($pending->online_link), 'a signed-in account that is not approved gets no online link');

// --- An event that does not need a sign-in keeps its public link for a visitor --------------------
mlp_as(0);
$open = mlp_prepare(mlp_event(array('login_not_required' => 1)));
mlp_check($open->online_link === 'https://zoom.example.test/j/123456789?pwd=secret', 'a visitor keeps the link of an event that needs no sign-in');
mlp_check(empty($open->join_requires_sign_in), 'a visitor is not asked to sign in for an open event');

echo "calendar meeting link projection: all checks passed\n";
