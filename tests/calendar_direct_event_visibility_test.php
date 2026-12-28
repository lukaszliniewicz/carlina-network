<?php
/**
 * An event's own page follows the rule the lists, the ICS file and the REST API already use. A signed-in
 * account that is not approved is treated as a visitor, so it does not open members' or group events, and
 * a person who may not see an event gets the same not-found answer as for an unknown address.
 *
 * Run with: php tests/calendar_direct_event_visibility_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';

if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}
if (!defined('IARF_CAL_PLUGIN_URL')) {
    define('IARF_CAL_PLUGIN_URL', 'https://example.test/wp-content/plugins/iarf-network/inc/modules/events/calendar/');
}
if (!defined('IARF_CAL_VERSION')) {
    define('IARF_CAL_VERSION', '0.0.0-test');
}

// Viewers. Approval is what the Network decides; site administrators are approved by policy.
const DV_GUEST = 0;
const DV_PENDING = 22;
const DV_PENDING_MEMBER = 23;
const DV_PENDING_EDITOR = 24;
const DV_MEMBER = 31;
const DV_MEMBER_NOT_LISTED = 41;
const DV_CREATOR = 80;
const DV_OUTSIDER = 60;
const DV_EDITOR = 50;
const DV_ADMIN = 1;

$GLOBALS['dv'] = array(
    'actor'       => 0,
    'slug'        => '',
    'approved'    => array(31, 41, 50, 60, 77, 80),
    'site_admins' => array(1),
    'editors'     => array(1, 24, 50),
    'members'     => array(7 => array(23, 31, 41)),
    'status_code' => null,
    'set_404'     => false,
    'wp_died'     => false,
);

function get_current_user_id() { return (int) $GLOBALS['dv']['actor']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can($user_id, $capability) {
    return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && in_array((int) $user_id, $GLOBALS['dv']['editors'], true);
}
function current_user_can($capability) { return user_can(get_current_user_id(), $capability); }
function iarf_user_is_approved($user_id) {
    $user_id = (int) $user_id;
    return in_array($user_id, $GLOBALS['dv']['site_admins'], true) || in_array($user_id, $GLOBALS['dv']['approved'], true);
}
function groups_is_user_member($user_id, $group_id) {
    return in_array((int) $user_id, $GLOBALS['dv']['members'][(int) $group_id] ?? array(), true);
}
function groups_is_user_admin($user_id, $group_id) { return false; }
function groups_is_user_mod($user_id, $group_id) { return false; }
function groups_get_user_groups($user_id) {
    $groups = array();
    foreach ($GLOBALS['dv']['members'] as $group_id => $users) {
        if (in_array((int) $user_id, $users, true)) {
            $groups[] = $group_id;
        }
    }
    return array('groups' => $groups);
}
function absint($value) { return abs((int) $value); }
function esc_sql($value) { return addslashes((string) $value); }
function sanitize_title($title) { return trim(strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', (string) $title)), '-'); }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function apply_filters($hook, $value, ...$args) { return $value; }
function get_option($name, $default = false) { return $default; }
function __($text, $domain = 'default') { return $text; }
function esc_html__($text, $domain = 'default') { return $text; }
function status_header($code) { $GLOBALS['dv']['status_code'] = (int) $code; }
function nocache_headers() { return true; }
function wp_is_block_theme() { return !empty($GLOBALS['dv']['block_theme']); }
// The theme frames the sign-in page with its header and footer; the stand-ins mark where each one sits.
function get_header() { echo '<header>site</header>'; }
function get_footer() { echo '<footer>site</footer>'; }
function wp_enqueue_style($handle, $src = '', $deps = array(), $ver = false) { $GLOBALS['dv']['styles'][] = $handle; }
function wp_die($message = '', $title = '', $args = array()) {
    $GLOBALS['dv']['wp_died'] = true;
    $GLOBALS['dv']['message'] = (string) $message;
    $GLOBALS['dv']['response'] = is_array($args) ? ($args['response'] ?? null) : null;
    throw new RuntimeException('wp_die');
}
// The sign-in page of a signed-out visitor is built from these; a stand-in keeps the address as it was given.
function is_ssl() { return false; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value) { return (string) $value; }
function esc_url_raw($url) { return (string) $url; }
function esc_url($url) { return (string) $url; }
function esc_html($text) { return (string) $text; }
function wp_login_url($redirect = '') { return 'https://example.test/wp-login.php?redirect_to=' . rawurlencode((string) $redirect); }
function iarf_cal_get_requested_event_slug() { return $GLOBALS['dv']['slug']; }

class WP_Query {
    public function set_404() { $GLOBALS['dv']['set_404'] = true; }
}

/**
 * The narrowing the page's query applies to a viewer who is not an editor. The query trusts sign-in alone,
 * so a signed-in account that is not approved still passes it; the rule after the query has to refuse it.
 */
function dv_sql_allows(object $event): bool {
    $viewer = get_current_user_id();
    $logged_in = is_user_logged_in();
    if (current_user_can('edit_posts')) {
        return true;
    }
    $listed = '' === (string) $event->allowed_users
        || ($logged_in && (
            in_array($viewer, array_map('absint', explode(',', (string) $event->allowed_users)), true)
            || (int) $event->created_by === $viewer
        ));
    if (!$listed) {
        return false;
    }
    $group = (int) $event->working_group_id;
    if (0 === $group) {
        return true;
    }
    return $logged_in && in_array($group, groups_get_user_groups($viewer)['groups'], true);
}

/** Answers the lookups by slug the way the SQL reads them: the slug and the status list come from the query. */
class Direct_Event_Wpdb {
    public $prefix = 'wp_';
    /** @var object[] */
    public $events = array();

    public function prepare($query, ...$args) {
        $values = array();
        foreach ($args as $arg) {
            foreach ((array) $arg as $value) {
                $values[] = $value;
            }
        }
        $index = 0;
        return preg_replace_callback('/%([sd])/', static function ($match) use (&$index, $values) {
            $value = $values[$index++] ?? '';
            return 'd' === $match[1] ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
        }, (string) $query);
    }

    public function get_row($query) {
        $query = (string) $query;
        if (!preg_match("/(?:e\\.)?slug = '([^']*)'/", $query, $slug)
            || !preg_match('/(?:e\\.)?status IN \(([^)]*)\)/', $query, $statuses)) {
            return null;
        }
        $allowed = array_map(static fn($status) => trim($status, " '"), explode(',', $statuses[1]));
        foreach ($this->events as $event) {
            if ($event->slug !== $slug[1] || !in_array($event->status, $allowed, true)) {
                continue;
            }
            // Only the page's query narrows by audience; the ICS lookup leaves that to the rule.
            if (str_contains($query, 'allowed_users') && !dv_sql_allows($event)) {
                continue;
            }
            return clone $event;
        }
        return null;
    }

    public function get_results($query) { return array(); }
}
$GLOBALS['wpdb'] = new Direct_Event_Wpdb();

require_once $calendar . '/includes/class-iarf-cal-database.php';

function dv_check(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function dv_event(int $id, string $slug, string $status, array $extra = array()): object {
    return (object) array_merge(array(
        'id' => $id,
        'slug' => $slug,
        'title' => 'Event ' . $id,
        'status' => $status,
        'event_type' => 'single',
        'parent_id' => 0,
        'created_by' => 0,
        'allowed_users' => '',
        'working_group_id' => 0,
        'category_id' => 0,
    ), $extra);
}

$GLOBALS['wpdb']->events = array(
    dv_event(1, 'open-talk', 'approved'),
    dv_event(2, 'group-meeting', 'approved', array('working_group_id' => 7)),
    dv_event(3, 'named-users', 'approved', array('allowed_users' => '31,77', 'created_by' => 80)),
    dv_event(4, 'draft-talk', 'pending', array('created_by' => 80)),
    dv_event(5, 'group-draft', 'pending', array('working_group_id' => 7, 'created_by' => 31)),
);

/** Loads one function from the real source, so the test runs the shipped body rather than a copy. */
function dv_load_function(string $source, string $name, bool $exit_throws = false): void {
    $tokens = token_get_all($source);
    $offset = 0;
    foreach ($tokens as $index => $token) {
        $text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && T_FUNCTION === $token[0]) {
            $next = $index + 1;
            while (isset($tokens[$next]) && is_array($tokens[$next]) && T_WHITESPACE === $tokens[$next][0]) {
                ++$next;
            }
            if (isset($tokens[$next]) && is_array($tokens[$next]) && $name === $tokens[$next][1]) {
                $depth = 0;
                $started = false;
                $end = $offset;
                for ($i = $index; isset($tokens[$i]); ++$i) {
                    $end += strlen(is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i]);
                    if ('{' === $tokens[$i]) {
                        ++$depth;
                        $started = true;
                    }
                    if ('}' === $tokens[$i] && $started && 0 === --$depth) {
                        $code = substr($source, $offset, $end - $offset);
                        if ($exit_throws) {
                            // The page ends with exit; the test turns it into an exception so the output can be read.
                            $code = '';
                            for ($j = $index; $j <= $i; ++$j) {
                                $part = $tokens[$j];
                                $code .= is_array($part) ? (T_EXIT === $part[0] ? "throw new RuntimeException('exit')" : $part[1]) : $part;
                            }
                        }
                        eval($code);
                        return;
                    }
                }
            }
        }
        $offset += strlen($text);
    }
    throw new RuntimeException("Function $name was not found.");
}

dv_load_function((string) file_get_contents($calendar . '/iarf-cal.php'), 'iarf_cal_handle_event_display');
dv_load_function((string) file_get_contents($calendar . '/iarf-cal.php'), 'iarf_cal_event_guest_not_found', true);

/** Whether the viewer may open the event, as the database lookup decides it. */
function dv_lookup_visible(string $lookup, string $slug, int $viewer): bool {
    $GLOBALS['dv']['actor'] = $viewer;
    $event = 'by_slug' === $lookup
        ? IARF_Cal_Database::get_event_by_slug($slug)
        : IARF_Cal_Database::get_event_by_slug_with_category($slug);
    return is_object($event);
}

/** What the event page answers to the viewer. */
function dv_page(string $slug, int $viewer): array {
    $GLOBALS['dv']['actor'] = $viewer;
    $GLOBALS['dv']['slug'] = $slug;
    $GLOBALS['dv']['status_code'] = null;
    $GLOBALS['dv']['set_404'] = false;
    $GLOBALS['dv']['wp_died'] = false;
    $GLOBALS['dv']['message'] = '';
    $GLOBALS['dv']['response'] = null;
    $_SERVER['HTTP_HOST'] = 'iarf.example.test';
    $_SERVER['REQUEST_URI'] = '/events/' . $slug . '/';
    $GLOBALS['iarf_cal_current_event'] = null;
    $GLOBALS['wp_query'] = new WP_Query();
    $GLOBALS['dv']['styles'] = array();
    $exited = false;
    ob_start();
    try {
        iarf_cal_handle_event_display();
    } catch (RuntimeException $refused) {
        // wp_die() and the end of the sign-in page both stop the request; the flags below record which one.
        $exited = 'exit' === $refused->getMessage();
    }
    $output = (string) ob_get_clean();
    return array(
        'shown' => is_object($GLOBALS['iarf_cal_current_event']),
        'status' => $GLOBALS['dv']['status_code'],
        'set_404' => $GLOBALS['dv']['set_404'],
        'wp_died' => $GLOBALS['dv']['wp_died'],
        'message' => $GLOBALS['dv']['message'],
        'response' => $GLOBALS['dv']['response'],
        'exited' => $exited,
        'output' => $output,
        'styles' => $GLOBALS['dv']['styles'],
    );
}

// Expected visibility per viewer. The lookup by slug, the ICS file and the event page must all agree with it.
$cases = array(
    // Public approved event: everyone may open it.
    array('open-talk', DV_GUEST, true),
    array('open-talk', DV_PENDING, true),
    array('open-talk', DV_PENDING_MEMBER, true),
    array('open-talk', DV_PENDING_EDITOR, true),
    array('open-talk', DV_MEMBER, true),
    array('open-talk', DV_EDITOR, true),
    array('open-talk', DV_ADMIN, true),
    array('open-talk', DV_OUTSIDER, true),

    // Group event: members and the people who manage the Network may open it.
    array('group-meeting', DV_GUEST, false),
    array('group-meeting', DV_PENDING, false),
    array('group-meeting', DV_PENDING_MEMBER, false),
    array('group-meeting', DV_PENDING_EDITOR, false),
    array('group-meeting', DV_MEMBER, true),
    array('group-meeting', DV_MEMBER_NOT_LISTED, true),
    array('group-meeting', DV_EDITOR, true),
    array('group-meeting', DV_ADMIN, true),
    array('group-meeting', DV_OUTSIDER, false),

    // Named users: the list and the author may open it, and nobody else.
    array('named-users', DV_GUEST, false),
    array('named-users', DV_PENDING, false),
    array('named-users', DV_PENDING_MEMBER, false),
    array('named-users', DV_MEMBER, true),
    array('named-users', DV_MEMBER_NOT_LISTED, false),
    array('named-users', DV_CREATOR, true),
    array('named-users', DV_EDITOR, true),
    array('named-users', DV_OUTSIDER, false),

    // Pending event: only approved editors and administrators see it.
    array('draft-talk', DV_GUEST, false),
    array('draft-talk', DV_PENDING_EDITOR, false),
    array('draft-talk', DV_CREATOR, false),
    array('draft-talk', DV_EDITOR, true),
    array('draft-talk', DV_ADMIN, true),

    // Pending group event: the same, whatever group the account is in.
    array('group-draft', DV_PENDING_MEMBER, false),
    array('group-draft', DV_PENDING_EDITOR, false),
    array('group-draft', DV_MEMBER, false),
    array('group-draft', DV_EDITOR, true),
);

foreach ($cases as [$slug, $viewer, $expected]) {
    $label = "$slug as viewer $viewer";

    $page = dv_page($slug, $viewer);
    if ($expected) {
        dv_check(!$page['wp_died'] && $page['shown'] && null === $page['status'] && !$page['set_404'], "$label: the page should open");
    } elseif (DV_GUEST === $viewer) {
        $unknown = dv_page('no-such-event', DV_GUEST);
        dv_check($page['exited'] && !$page['wp_died'] && 404 === $page['status'] && !$page['shown'], "$label: a signed-out visitor should get the sign-in page with a 404");
        // The sign-in link returns to the address the visitor typed; the rest of the page is the same for both.
        $without_link = static fn(string $html): string => (string) preg_replace('#<a class="iarf-cal-action-btn" href="[^"]*">[^<]*</a>#', '', $html);
        dv_check($without_link($page['output']) === $without_link($unknown['output']), "$label: the sign-in page should be byte-identical to the one for an unknown address, apart from its return link");
        dv_check(str_contains($page['output'], '<h1>Page not found</h1>'), "$label: the sign-in page should have its heading");
        dv_check(str_contains($page['output'], '<header>site</header>') && str_contains($page['output'], '<footer>site</footer>'), "$label: the sign-in page should sit in the theme's header and footer");
        dv_check(str_contains($page['output'], 'We could not find this event.') && str_contains($page['output'], 'If this event belongs to a group, sign in to see it.'), "$label: the sign-in page should say that a group event needs a sign-in");
        dv_check(str_contains($page['output'], 'wp-login.php?redirect_to=') && str_contains($page['output'], rawurlencode("http://iarf.example.test/events/$slug/")), "$label: the sign-in should return to the address the visitor typed");
        dv_check(in_array('iarf-cal-style', $page['styles'], true), "$label: the sign-in page should load the calendar's styles");
        $GLOBALS['dv']['block_theme'] = true;
        $block = dv_page($slug, DV_GUEST);
        $GLOBALS['dv']['block_theme'] = false;
        dv_check($block['wp_died'] && !$block['exited'] && 404 === $block['response'] && str_contains($block['message'], 'sign in to see it'), "$label: a block theme should keep the plain wp_die page");
    } else {
        dv_check(!$page['shown'] && !$page['wp_died'] && 404 === $page['status'] && $page['set_404'], "$label: the page should answer as for an unknown address");
    }

    dv_check(dv_lookup_visible('with_category', $slug, $viewer) === $expected, "$label: the page lookup disagrees with the rule");
    dv_check(dv_lookup_visible('by_slug', $slug, $viewer) === $expected, "$label: the ICS lookup disagrees with the rule");
}

echo "calendar direct event visibility: ok\n";
