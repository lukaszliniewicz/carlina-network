<?php
/**
 * The structured data of a physical event gives its place as a postal address: the street and place details go into
 * the street address, with the country. No place is given when nothing is known about it. Online links are unchanged.
 */

$root = dirname(__DIR__);
$plugin = $root . '/wp-content/plugins/iarf-network';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['location_assertions'] = 0;

function location_check(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $GLOBALS['location_assertions']++;
}

// Stand-ins for the WordPress functions and calendar helpers the schema builder calls.
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function home_url($path = '') { return 'https://example.test' . $path; }
function trailingslashit($value) { return rtrim((string) $value, '/') . '/'; }
function iarf_network_short_name() { return 'IARF'; }
function wp_get_attachment_image_src(...$args) { unset($args); return false; }
function wp_get_attachment_url(...$args) { unset($args); return false; }
function get_post_thumbnail_id(...$args) { unset($args); return 0; }
function get_option($name, $default = false) { unset($name); return $default; }
function wp_strip_all_tags($value, $remove_breaks = false) { unset($remove_breaks); return strip_tags((string) $value); }
function strip_shortcodes($content) { return preg_replace('/\[[^\]]*\]/', '', (string) $content); }
function wp_html_excerpt($text, $length, $more = '') { unset($more); return mb_substr((string) $text, 0, $length); }
function __($text, $domain = 'default') { unset($domain); return $text; }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_url_raw($url) { return (string) $url; }
function absint($value) { return abs((int) $value); }

class IARF_Cal_Helpers {
    public static function get_event_url($event) { return 'https://example.test/event/' . $event->id; }
}

class IARF_Cal_Database {
    public static function get_event_organisers($event) { unset($event); return array('Choir'); }
}

function iarf_network_name(): string { return 'Example Network'; }
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once $plugin . '/inc/plain-text.php';
require_once $plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-seo.php';

/** A stored event row for the schema builder. */
function location_event(array $fields): object {
    return (object) array_merge(array(
        'id' => 7,
        'title' => 'Study day',
        'description' => 'A day of talks.',
        'start_date' => '2027-05-01 07:00:00',
        'end_date' => '2027-05-01 15:00:00',
        'all_day' => 0,
        'event_timezone' => 'Europe/Warsaw',
        'status' => 'approved',
        'event_type' => 'parent',
        'location_type' => 'physical',
        'location_detail' => '',
        'country' => '',
        'online_link' => '',
        'image_id' => 0,
    ), $fields);
}

/** The places and virtual locations of a schema node, as a list. */
function location_nodes(array $schema): array {
    $location = $schema['location'] ?? array();
    return isset($location['@type']) ? array($location) : array_values((array) $location);
}

// A physical event keeps its street and its country in one postal address, and the street is not its name.
$places = location_nodes(iarf_cal_build_event_schema(location_event(array('location_detail' => 'Rue Example 4, Warsaw', 'country' => 'PL'))));
location_check(1 === count($places) && 'Place' === $places[0]['@type'], 'a physical event has one place');
location_check(array('@type' => 'PostalAddress', 'streetAddress' => 'Rue Example 4, Warsaw', 'addressCountry' => 'PL') === $places[0]['address'], 'the address keeps the street and the country: ' . json_encode($places[0]['address'] ?? null));
location_check(!array_key_exists('name', $places[0]), 'the street is not put into the name of the place');

// Only a country is known: the place still says so.
$places = location_nodes(iarf_cal_build_event_schema(location_event(array('country' => 'PL'))));
location_check(array('@type' => 'PostalAddress', 'addressCountry' => 'PL') === ($places[0]['address'] ?? null), 'a place with only a country keeps the country');

// Nothing is known about the place: no place is given.
$schema = iarf_cal_build_event_schema(location_event(array()));
location_check(!array_key_exists('location', $schema), 'a physical event with no place known gives no location');

// An online event keeps its virtual location, and a hybrid event has both kinds of location.
$places = location_nodes(iarf_cal_build_event_schema(location_event(array('location_type' => 'online', 'online_link' => 'https://example.test/meet'))));
location_check(array('@type' => 'VirtualLocation', 'url' => 'https://example.test/meet') === $places[0], 'an online event keeps its virtual location');
$places = location_nodes(iarf_cal_build_event_schema(location_event(array('location_type' => 'hybrid', 'location_detail' => 'Hall 2', 'country' => 'PL', 'online_link' => 'https://example.test/meet'))));
location_check(2 === count($places) && 'VirtualLocation' === $places[0]['@type'] && 'Place' === $places[1]['@type'], 'a hybrid event has its virtual location and its place');
location_check(array('@type' => 'PostalAddress', 'streetAddress' => 'Hall 2', 'addressCountry' => 'PL') === $places[1]['address'], 'the place of a hybrid event has the same address shape');

echo 'Calendar event schema location test passed (' . (int) $GLOBALS['location_assertions'] . " assertions).\n";
