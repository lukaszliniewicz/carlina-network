<?php
/**
 * The ribbon announces the next event of the audience it is shown to. It does not move a highlighted event months away
 * to the front, it applies the audience preset and the category, organiser and group filters, and the day and month
 * it prints are the day of the event in its own zone, so an all-day event on 5 March is not announced as 4 March.
 */

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['ribbon_assertions'] = 0;

function ribbon_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['ribbon_assertions']++;
}

// Stand-ins for the WordPress functions and the calendar helpers the ribbon calls.
$GLOBALS['ribbon_calls'] = array();
$GLOBALS['ribbon_rows'] = array();
$GLOBALS['ribbon_worship'] = null;

function __($text, $domain = '') { return $text; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function absint($value) { return abs((int) $value); }
function wp_date($format, $timestamp = null, $timezone = null) {
    $date = new DateTime('@' . (int) $timestamp);
    $date->setTimezone($timezone ?? new DateTimeZone('UTC'));
    return $date->format($format);
}
function is_wp_error($value) { return $value instanceof WP_Error; }

class WP_Error {
    public function __construct(private string $code = '') {}
}

class IARF_Cal_Helpers {
    public static function prepare_event_for_display($event) { return $event; }
    public static function get_event_url($event) { return 'https://example.test/event/' . $event->id; }
}

class IARF_Cal_Worship_Query {
    const PRESET_WORSHIP = 'worship';
    const PRESET_GENERAL = 'general';

    public static function general_exclusion() { return array(5); }

    public static function collection_args($request) { return $GLOBALS['ribbon_worship']; }
}

class IARF_Cal_Database {
    public static function get_events_with_categories($args = array()) {
        $GLOBALS['ribbon_calls'][] = $args;
        return $GLOBALS['ribbon_rows'];
    }
}

require_once $includes . '/class-iarf-cal-display.php';

function ribbon_event(int $id, string $title, ?string $start, array $extra = array()): object {
    return (object) array_merge(array(
        'id' => $id,
        'title' => $title,
        'start_date' => $start,
        'end_date' => null,
        'all_day' => 0,
        'event_timezone' => 'UTC',
        'event_type' => 'parent',
        'sessions' => array(),
        'highlighted' => 0,
    ), $extra);
}

function ribbon_atts(array $overrides = array()): array {
    return $overrides + array(
        'mode' => 'ribbon',
        'preset' => '',
        'category' => '',
        'organiser' => '',
        'working_group' => '',
        'organiser_type' => '',
        'before_text' => '',
    );
}

/** Renders the ribbon for the given rows and returns the markup and the query it sent. */
function ribbon_render(array $atts, array $rows): array {
    $GLOBALS['ribbon_calls'] = array();
    $GLOBALS['ribbon_rows'] = $rows;
    $display = new IARF_Cal_Display();
    $method = new ReflectionMethod($display, 'render_ribbon_view');
    $method->setAccessible(true);
    $html = (string) $method->invoke($display, $atts);
    return array($html, $GLOBALS['ribbon_calls']);
}

/** The day and the month the ribbon prints. */
function ribbon_day_month(string $html): array {
    preg_match('/<span class="day">([^<]*)<\/span>\s*<span class="month">([^<]*)<\/span>/', $html, $parts);
    return array($parts[1] ?? '', $parts[2] ?? '');
}

// What is asked of the database: the next dated event of this audience, highlighted events not moved to the front.
[$html, $calls] = ribbon_render(ribbon_atts(), array(ribbon_event(1, 'Next meeting', '2027-03-10 18:00:00')));
ribbon_assert(1 === count($calls), 'the ribbon asks the database once');
ribbon_assert(false === $calls[0]['prioritize_highlighted'], 'the ribbon does not move a highlighted event to the front');
ribbon_assert(true === $calls[0]['requires_start_date'], 'the ribbon asks only for events with a date');
ribbon_assert('approved' === $calls[0]['status'] && true === $calls[0]['upcoming'] && 10 === $calls[0]['limit'], 'the ribbon asks for upcoming approved events, as before');

// The general preset keeps the worship category out of a homepage ribbon.
[, $calls] = ribbon_render(ribbon_atts(array('preset' => 'general')), array(ribbon_event(1, 'Next meeting', '2027-03-10 18:00:00')));
ribbon_assert(array(5) === $calls[0]['categories_exclude'], 'a general-preset ribbon excludes the categories the general preset excludes');

// The category, organiser and group attributes narrow the ribbon as they narrow the list.
[, $calls] = ribbon_render(ribbon_atts(array('category' => '3', 'organiser' => 'Choir', 'working_group' => '7')), array(ribbon_event(1, 'Next meeting', '2027-03-10 18:00:00')));
ribbon_assert(array(3) === $calls[0]['categories'], 'the category attribute narrows the ribbon');
ribbon_assert(array('Choir') === $calls[0]['organisers'], 'the organiser attribute narrows the ribbon');
ribbon_assert(7 === $calls[0]['working_group'], 'the group attribute narrows the ribbon');

// The worship preset takes its categories and its audience from the worship calendar.
$GLOBALS['ribbon_worship'] = array(
    'categories' => array(9),
    'categories_exclude' => array(),
    'worship_link_sql' => '1 = 1',
    'public_only' => true,
    'requires_start_date' => true,
    'single_events_only' => true,
);
[, $calls] = ribbon_render(ribbon_atts(array('preset' => 'worship')), array(ribbon_event(1, 'Service', '2027-03-10 18:00:00')));
ribbon_assert(array(9) === $calls[0]['categories'] && true === $calls[0]['public_only'], 'a worship-preset ribbon takes the worship calendar\'s categories and audience');

// A worship ribbon that cannot be built shows nothing, and asks the database for nothing.
$GLOBALS['ribbon_worship'] = new WP_Error('iarf_cal_worship_not_configured');
[$html, $calls] = ribbon_render(ribbon_atts(array('preset' => 'worship')), array(ribbon_event(1, 'Service', '2027-03-10 18:00:00')));
ribbon_assert('' === $html && array() === $calls, 'a worship ribbon with no worship calendar shows nothing');

// Dates are the day in the event's zone. An all-day event on 5 March in Prague is stored as local midnight, 4 March 23:00 UTC.
[$html] = ribbon_render(ribbon_atts(), array(ribbon_event(2, 'Prague all day', '2027-03-04 23:00:00', array('all_day' => 1, 'event_timezone' => 'Europe/Prague'))));
ribbon_assert(array('05', 'Mar') === ribbon_day_month($html), 'an all-day event is announced on its own day, 5 March in Prague');

// A timed event at 00:30 on 5 March in Warsaw is 23:30 on 4 March in UTC.
[$html] = ribbon_render(ribbon_atts(), array(ribbon_event(3, 'Warsaw evening', '2027-03-04 23:30:00', array('event_timezone' => 'Europe/Warsaw'))));
ribbon_assert(array('05', 'Mar') === ribbon_day_month($html), 'a timed event is announced on its day in its own zone');

// The same instant in UTC keeps the UTC day.
[$html] = ribbon_render(ribbon_atts(), array(ribbon_event(4, 'UTC event', '2027-03-04 23:30:00', array('event_timezone' => 'UTC'))));
ribbon_assert(array('04', 'Mar') === ribbon_day_month($html), 'an event in UTC keeps its UTC day');

// Several sessions: the first and last day are the days in the event's zone.
$sessions = array(
    (object) array('start_date' => '2027-03-04 23:30:00', 'event_type' => 'session', 'parent_id' => 5),
    (object) array('start_date' => '2027-03-11 23:30:00', 'event_type' => 'session', 'parent_id' => 5),
);
[$html] = ribbon_render(ribbon_atts(), array(ribbon_event(5, 'Course', '2027-03-04 23:30:00', array('event_timezone' => 'Europe/Warsaw', 'sessions' => $sessions))));
ribbon_assert(array('05 and 12', 'Mar') === ribbon_day_month($html), 'the first and last session days are the days in the event\'s zone');

echo 'Calendar ribbon next event test passed (' . (int) $GLOBALS['ribbon_assertions'] . " assertions).\n";
