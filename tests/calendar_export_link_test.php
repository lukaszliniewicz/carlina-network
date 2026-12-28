<?php
/**
 * The Calendar's .ics and Google exports: a course session's event leads to its session page,
 * other events keep their calendar page, and the .ics text survives escaping and folding.
 */
define('ABSPATH', __DIR__ . '/');
function iarf_network_short_name(): string { return 'IARF'; }
function get_option($name, $default = false) { return $default; }
function home_url($path = '') { return 'https://example.test' . $path; }
function trailingslashit($value) { return rtrim($value, '/') . '/'; }
function sanitize_title($value) { return strtolower(preg_replace('/[^a-z0-9]+/i', '-', $value)); }
function esc_url_raw($url) { return preg_match('#^https?://#', (string) $url) ? (string) $url : ''; }
function wp_strip_all_tags($text) { return strip_tags((string) $text); }
function __($text, $domain = 'default') { return $text; }

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-media-export-helpers.php';

class Calendar_Export_Fixture {
    use IARF_Cal_Media_Export_Helpers_Trait;
    private static function is_all_day_event($event) { return false; }
    private static function get_all_day_export_range($event) { return array(null, null); }
}

function check($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

/** Joins folded lines (RFC 5545 3.1) and reads one property's value. */
function ics_property($ics, $name) {
    check(!preg_match("/(?<!\r)\n/", $ics), 'every line ends in CRLF');
    foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
        check(strlen($line) <= 75, "a folded line is at most 75 octets: $line");
    }
    $unfolded = str_replace("\r\n ", '', $ics);
    foreach (explode("\r\n", $unfolded) as $line) {
        if (str_starts_with($line, $name . ':')) return substr($line, strlen($name) + 1);
    }
    return null;
}

function unescape_text($value) {
    return strtr($value, array('\\\\' => '\\', '\\n' => "\n", '\;' => ';', '\\,' => ','));
}

function event($extra = array()) {
    return (object) array_merge(array(
        'id' => 1230, 'title' => 'Main session', 'slug' => 'main-session',
        'description' => "<p>Bektashism today: community, leadership; and religious freedom.</p>\nA second line with a backslash \\ and ünïcödé text that runs long enough to need folding twice over.",
        'start_date' => '2027-02-20 16:00:00', 'end_date' => '2027-02-20 17:30:00',
        'location_type' => 'online', 'online_link' => null, 'location_detail' => '', 'country' => '',
        'source_type' => 'iarf_lms',
        'course_link' => 'https://example.test/network/courses/the-bektashi-spiritual-path/content/bektashism-today/',
    ), $extra);
}

// A course session's event: the session page is the link, first in the description and in URL.
$course = event();
$ics = Calendar_Export_Fixture::build_ics($course);
check(ics_property($ics, 'URL') === $course->course_link, 'URL is the session page');
$description = unescape_text(ics_property($ics, 'DESCRIPTION'));
check(str_starts_with($description, 'Session page: ' . $course->course_link . "\n\n"), 'the description leads with the session page');
check(str_contains($description, "community, leadership; and religious freedom.\nA second line with a backslash \\ and ünïcödé"), 'commas, semicolons, line breaks, backslashes and UTF-8 survive escaping and folding');
check(!str_contains($description, 'For more details'), 'no calendar page line for a course session');
check(ics_property($ics, 'LOCATION') === 'Online', 'an online event says Online');
check(ics_property($ics, 'DTSTART') === '20270220T160000Z' && ics_property($ics, 'DTEND') === '20270220T173000Z', 'times are UTC');
parse_str((string) parse_url(Calendar_Export_Fixture::get_google_calendar_url($course), PHP_URL_QUERY), $google);
check(str_starts_with($google['details'], 'Session page: ' . $course->course_link), 'the Google link leads with the session page');

// Any other event keeps its calendar page, now also as URL.
$plain = event(array('source_type' => null, 'course_link' => 'https://example.test/network/courses/older/'));
$ics = Calendar_Export_Fixture::build_ics($plain);
check(ics_property($ics, 'URL') === 'https://example.test/event/main-session/', 'a hand-made event links to its calendar page');
check(str_starts_with(unescape_text(ics_property($ics, 'DESCRIPTION')), 'For more details, visit: https://example.test/event/main-session/'), 'a hand-made event keeps its wording');

// A course event whose link is not an address falls back to the calendar page.
$broken = event(array('course_link' => 'javascript:alert(1)'));
check(ics_property(Calendar_Export_Fixture::build_ics($broken), 'URL') === 'https://example.test/event/main-session/', 'an unusable course link is not exported');

// A meeting link on the event itself still follows.
$joinable = event(array('source_type' => null, 'course_link' => '', 'online_link' => 'https://zoom.example/j/1'));
check(str_ends_with(unescape_text(ics_property(Calendar_Export_Fixture::build_ics($joinable), 'DESCRIPTION')), "\n\nJoin online: https://zoom.example/j/1"), 'an event with its own meeting link keeps it');

// An entity in the stored description is exported as the character it stands for.
$entities = event(array('description' => '<p>Q&amp;A with the team &amp; guests</p>'));
check(str_contains(unescape_text(ics_property(Calendar_Export_Fixture::build_ics($entities), 'DESCRIPTION')), 'Q&A with the team & guests'), 'an entity in the description is exported as its character');
check(!str_contains(Calendar_Export_Fixture::build_ics($entities), '&amp;'), 'the .ics does not show an entity in the description');

check(Calendar_Export_Fixture::build_ics(event(array('start_date' => ''))) === '', 'an undated event has no export');

echo "Calendar export links passed.\n";
