<?php
/**
 * The public events page has one heading, and prints its first twenty public events in the page, so that the list can
 * be read before the script runs and by crawlers. The list is the same for every visitor, because the page is cached:
 * it asks for public events only. Clear Filters sits in the active-filters line, so it shows only while a filter is set.
 *
 * @package IARF_Network
 */

$root = dirname(__DIR__);
$plugin = $root . '/wp-content/plugins/iarf-network';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['listing_failures'] = array();
$GLOBALS['listing_passes'] = 0;
$GLOBALS['listing_calls'] = array();
$GLOBALS['listing_rows'] = array();

function listing_check(bool $condition, string $message): void {
    if ($condition) {
        $GLOBALS['listing_passes']++;
        return;
    }
    $GLOBALS['listing_failures'][] = $message;
}

// Stand-ins for the WordPress functions the events page calls.
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function __($text, $domain = 'default') { unset($domain); return $text; }
function _x($text, $context, $domain = 'default') { unset($context, $domain); return $text; }
function _n($single, $plural, $number, $domain = 'default') { unset($domain); return (int) $number === 1 ? $single : $plural; }
function esc_html__($text, $domain = 'default') { unset($domain); return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr__($text, $domain = 'default') { unset($domain); return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html_e($text, $domain = 'default') { unset($domain); echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr_e($text, $domain = 'default') { unset($domain); echo htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return htmlspecialchars((string) $url, ENT_QUOTES); }
function wp_json_encode($value, $flags = 0, $depth = 512) { unset($flags, $depth); return json_encode($value); }
function get_option($name, $default = false) {
    $options = array(
        'date_format' => 'F j, Y',
        'time_format' => 'g:i a',
        'iarf_cal_design_time_options' => array('dropdown', 'local', 'utc'),
    );
    return $options[$name] ?? $default;
}
function get_query_var($name, $default = '') { unset($name); return $default; }
function is_singular(...$args) { unset($args); return false; }
function is_front_page() { return false; }
function is_page(...$args) { unset($args); return false; }
function is_user_logged_in() { return false; }
function current_user_can(...$args) { unset($args); return false; }
function get_current_user_id() { return 0; }
function wp_get_current_user() { return (object) array('ID' => 0, 'roles' => array(), 'display_name' => ''); }
function wp_kses_post($content) { return (string) $content; }
function iarf_network_name() { return 'IARF Network'; }
function iarf_network_short_name() { return 'IARF'; }
function iarf_network_return_url(): string { return 'https://example.org/network/calendar/'; }
function iarf_network_register_url(): string { return 'https://example.org/register'; }
function wp_login_url( string $redirect = '' ): string { return 'https://example.org/wp-login.php?redirect_to=' . rawurlencode( $redirect ); }
function iarf_cal_event_language_choices() { return array('default' => 'en', 'languages' => array()); }
function shortcode_atts($pairs, $atts) { return array_merge($pairs, array_intersect_key((array) $atts, $pairs)); }
function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function home_url($path = '') { return 'https://example.test' . $path; }
function wp_date($format, $timestamp = null, $timezone = null) {
    $date = new DateTime('@' . (int) ($timestamp ?? time()));
    $date->setTimezone($timezone ?? new DateTimeZone('UTC'));
    return $date->format((string) $format);
}

class IARF_Cal_Helpers {
    public static function get_event_url($event) { return 'https://example.test/event/' . $event->slug; }
}

class IARF_Cal_Worship_Query {
    const PRESET_WORSHIP = 'worship';
    const PRESET_GENERAL = 'general';
    public static function general_exclusion() { return array(9); }
}

// The stand-in applies the audience flags as the database does, and records what the page asked for.
class IARF_Cal_Database {
    public static function get_events_with_categories($args = array()) {
        $GLOBALS['listing_calls'][] = $args;
        $rows = array_values(array_filter($GLOBALS['listing_rows'], static function ($event) use ($args) {
            if (!empty($args['public_only'])) {
                if ('' !== (string) $event->allowed_users || 0 !== (int) $event->working_group_id) {
                    return false;
                }
            }
            return $event->status === $args['status'];
        }));
        return array_slice($rows, 0, (int) $args['limit'] > 0 ? (int) $args['limit'] : null);
    }

    public static function current_user_can_moderate_events() { return false; }
    public static function current_user_has_member_access() { return false; }
    public static function get_categories() { return array(); }
    public static function get_organisers($args = array()) { unset($args); return array(); }
    public static function get_organiser_types() { return array(); }
}

require_once $plugin . '/inc/site-values.php';
require_once $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-worship-catalogue.php';
require_once $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-display.php';

function listing_event(int $id, string $title, array $extra = array()): object {
    return (object) array_merge(array(
        'id' => $id,
        'slug' => 'event-' . $id,
        'title' => $title,
        'description' => '',
        'organiser_detail' => 'Choir',
        'start_date' => sprintf('2027-02-%02d 18:00:00', $id),
        'end_date' => null,
        'all_day' => 0,
        'event_timezone' => 'UTC',
        'status' => 'approved',
        'event_type' => 'parent',
        'allowed_users' => '',
        'working_group_id' => 0,
        'category_name' => 'Worship',
        'category_id' => 3,
        'highlighted' => 0,
    ), $extra);
}

// Twenty-two public events, a members-only one, a working-group one and a private one.
for ($n = 1; $n <= 22; $n++) {
    $extra = array();
    if (2 === $n) {
        $extra = array('event_timezone' => 'Europe/Warsaw');
    }
    if (3 === $n) {
        $extra = array('all_day' => 1, 'start_date' => '2027-02-03 00:00:00');
    }
    $GLOBALS['listing_rows'][] = listing_event($n, sprintf('Public %02d', $n), $extra);
}
$GLOBALS['listing_rows'][] = listing_event(90, 'Members only', array('start_date' => '2027-01-15 18:00:00', 'allowed_users' => '5'));
$GLOBALS['listing_rows'][] = listing_event(91, 'Group meeting', array('start_date' => '2027-01-16 18:00:00', 'working_group_id' => 4));
$GLOBALS['listing_rows'][] = listing_event(92, 'Private one', array('start_date' => '2027-01-17 18:00:00', 'status' => 'private'));

function listing_render(array $overrides): string {
    $GLOBALS['listing_calls'] = array();
    $atts = array(
        'view' => 'cards', 'mode' => 'normal', 'number' => -1, 'category' => '', 'organiser' => '', 'working_group' => '',
        'hide_menu' => null, 'organiser_type' => '', 'before_text' => '', 'show_past_events' => false,
        'past_events_per_page' => 6, 'preset' => 'general', 'embedded' => false,
    );
    return (string) (new IARF_Cal_Display())->render(array_merge($atts, $overrides));
}

/** The titles printed as list items, in the order they are printed. */
function listing_titles(string $html): array {
    preg_match_all('/<h3 class="iarf-cal-list-title iarf-cal-list-title-link"><a href="[^"]*">([^<]*)<\/a><\/h3>/', $html, $matches);
    return $matches[1];
}

$html = listing_render(array());

// One heading for the page.
listing_check(1 === preg_match_all('/<h1[\s>]/', $html), 'the events page has exactly one h1');
listing_check(str_contains($html, '>Events</h1>'), 'the page heading says Events');

// The first twenty public events are printed in the order the database gives them, and no others.
$titles = listing_titles($html);
listing_check(20 === count($titles), 'the page prints twenty events, not ' . count($titles));
listing_check(isset($titles[0]) && 'Public 01' === $titles[0] && isset($titles[19]) && 'Public 20' === $titles[19], 'the printed events are the first twenty, in order');
listing_check(!str_contains($html, 'Members only') && !str_contains($html, 'Group meeting') && !str_contains($html, 'Private one'), 'members-only, working-group and private events are not printed');

// Each printed event gives its date and time in its own zone, named; an all-day event gives no time.
listing_check(str_contains($html, '6:00 pm (UTC)'), 'a UTC event prints its time in UTC, named');
listing_check(str_contains($html, '7:00 pm (Europe/Warsaw)'), 'a Warsaw event prints its own time, named');
listing_check(str_contains($html, '<span class="month">Feb</span><span class="day">2</span>'), 'each event prints its date block');
listing_check(str_contains($html, '<span class="organiser">Choir</span>'), 'each event names its organiser');
listing_check(str_contains($html, '<noscript><div class="iarf-cal-list">') && str_contains($html, '</div></noscript>'), 'the list is inside noscript, so with script the screen does not change');

// The query asks for public, approved, upcoming events only, nearest first, twenty at most, as the script's first load does.
$general = $GLOBALS['listing_calls'][0] ?? array();
listing_check(true === ($general['public_only'] ?? null), 'the listing asks for public events only, so the cached page is the same for everyone');
listing_check(true === ($general['upcoming'] ?? null) && 'approved' === ($general['status'] ?? null), 'the listing asks for upcoming, approved events');
listing_check(20 === ($general['limit'] ?? null) && 'start_date' === ($general['orderby'] ?? null) && 'ASC' === ($general['order'] ?? null), 'the listing asks for the first twenty, nearest first');
listing_check(array(9) === ($general['categories_exclude'] ?? null), 'the general preset leaves out the excluded categories');

// Clear Filters is inside the active-filters line, which the script shows only when a filter is set.
$active = strpos($html, 'id="iarf-cal-active-filters"');
$clear = strpos($html, 'id="iarf-cal-clear-filters"');
$loading = strpos($html, 'class="iarf-cal-loading');
listing_check(false !== $clear && false !== $active && $clear > $active && false !== $loading && $clear < $loading, 'Clear Filters is printed inside the active-filters line');
listing_check(!str_contains($html, 'iarf-cal-clear-filters-btn'), 'Clear Filters is not drawn in the red style');
listing_check(1 === substr_count($html, 'id="iarf-cal-clear-filters"'), 'Clear Filters is printed once');

// An embedded calendar has no heading of its own and prints no list.
$embedded = listing_render(array('embedded' => true));
listing_check(0 === preg_match_all('/<h1[\s>]/', $embedded), 'an embedded calendar prints no heading');
listing_check(!str_contains($embedded, 'class="iarf-cal-list"'), 'an embedded calendar prints no list');

// A page filtered by a shortcode attribute is filtered by the script; the printed list would be the unfiltered one, so none is printed.
$filtered = listing_render(array('category' => '3'));
listing_check(!str_contains($filtered, 'class="iarf-cal-list"'), 'a page filtered by a shortcode attribute prints no list');
listing_check(1 === preg_match_all('/<h1[\s>]/', $filtered), 'a page filtered by a shortcode attribute keeps its heading');

if ($GLOBALS['listing_failures']) {
    foreach ($GLOBALS['listing_failures'] as $failure) {
        fwrite(STDERR, "FAIL: {$failure}\n");
    }
    exit(1);
}

echo 'Calendar events listing test passed (' . (int) $GLOBALS['listing_passes'] . " assertions).\n";
