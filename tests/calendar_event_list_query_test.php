<?php
/**
 * The query behind the wp-admin event lists. The count of a list uses the same conditions as its rows, the pages are
 * stable (the id breaks ties), the Organiser and Status columns sort by their own column, and what is coming comes
 * first, nearest first, then what has begun, most recent first. The database itself is not run here; the ordering
 * was also checked against MariaDB outside the suite.
 */

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['query_assertions'] = 0;

function query_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['query_assertions']++;
}

// Stand-ins for the WordPress functions the query calls. The visitor is signed out, so the query takes the guest path.
function add_action(...$args) {}
function add_filter(...$args) {}
function apply_filters($hook, $value, ...$args) { return $value; }
function get_option($name, $default = false) { return $default; }
function is_user_logged_in() { return false; }
function get_current_user_id() { return 0; }
function current_user_can(...$args) { return false; }
function absint($value) { return abs((int) $value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function esc_sql($value) { return addslashes((string) $value); }
function wp_parse_args($args, $defaults = array()) { return array_merge($defaults, (array) $args); }

// The database answers the count with a fixed number and records every statement the query sends.
class Event_List_Query_Test_DB {
    public $prefix = 'wp_';
    public $queries = array();
    public $count = 7;

    public function esc_like($text) {
        return addcslashes((string) $text, '_%\\');
    }

    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) {
            $args = $args[0];
        }
        $index = 0;
        return preg_replace_callback('/%([dsf])/', function ($matches) use (&$index, $args) {
            $value = $args[$index++] ?? null;
            if ('d' === $matches[1]) {
                return (string) (int) $value;
            }
            if ('f' === $matches[1]) {
                return (string) (float) $value;
            }
            return "'" . addslashes((string) $value) . "'";
        }, $query);
    }

    public function get_results($sql) {
        $this->queries[] = $sql;
        return array();
    }

    public function get_var($sql) {
        $this->queries[] = $sql;
        return $this->count;
    }
}

$GLOBALS['wpdb'] = new Event_List_Query_Test_DB();
require_once $includes . '/class-iarf-cal-database.php';

/** Runs the query and returns its result and the statements it sent. */
function query_run(array $args): array {
    $GLOBALS['wpdb']->queries = array();
    $result = IARF_Cal_Database::get_events_with_categories($args);
    return array($result, $GLOBALS['wpdb']->queries);
}

/** The conditions of a statement, from WHERE up to its ORDER BY, LIMIT or the end. */
function query_conditions(string $sql): string {
    $after_where = explode('WHERE ', $sql, 2)[1];
    return trim(preg_split('/ (ORDER BY|LIMIT) /', $after_where)[0]);
}

$all_statuses = array('approved', 'private');

// The count is a count of the same rows, and it is a number.
[$count, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'count_only' => true, 'search' => 'choir'));
query_assert(7 === $count, 'the count is the number the database counts');
query_assert(1 === count($sent) && str_starts_with($sent[0], 'SELECT COUNT(DISTINCT e.id) FROM wp_iarf_cal_events e'), 'the count sends one count of the events');
query_assert(!str_contains($sent[0], 'LIMIT') && !str_contains($sent[0], 'ORDER BY'), 'the count has no page and no order');

// A page of rows is limited by the page, and it has the same conditions as the count.
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50, 'offset' => 100, 'orderby' => 'upcoming_first', 'order' => 'ASC', 'prioritize_highlighted' => false, 'search' => 'choir'));
query_assert(str_ends_with($sent[0], 'LIMIT 50 OFFSET 100'), 'a page asks for its 50 rows after the rows before it');
[, $count_sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'count_only' => true, 'search' => 'choir'));
query_assert(query_conditions($sent[0]) === query_conditions($count_sent[0]), 'the count and the rows of a list have the same conditions');

// The Organiser and Status columns sort by their own column, with the id to break ties.
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50, 'orderby' => 'organiser_detail', 'order' => 'ASC', 'prioritize_highlighted' => false));
query_assert(str_contains($sent[0], 'ORDER BY e.organiser_detail ASC, e.id ASC'), 'the Organiser column sorts the events by the organiser');
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50, 'orderby' => 'status', 'order' => 'DESC', 'prioritize_highlighted' => false));
query_assert(str_contains($sent[0], 'ORDER BY e.status DESC, e.id DESC'), 'the Status column sorts the events by their status');

// What is coming comes first, nearest first; then what has begun, most recent first; undated rows last.
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50, 'orderby' => 'upcoming_first', 'prioritize_highlighted' => false));
query_assert(str_contains($sent[0], 'ORDER BY (e.start_date IS NULL) ASC, (e.start_date < UTC_TIMESTAMP()) ASC, CASE WHEN e.start_date < UTC_TIMESTAMP() THEN e.start_date END DESC, CASE WHEN e.start_date >= UTC_TIMESTAMP() THEN e.start_date END ASC, e.id DESC'), 'the upcoming-first order puts what is coming first, nearest first, then what has begun, most recent first');

// Highlighted events go first only where the caller asks for it, as the public calendar does by default.
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50));
query_assert(str_contains($sent[0], 'ORDER BY e.highlighted DESC, '), 'by default the public order still puts highlighted events first');
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50, 'prioritize_highlighted' => false));
query_assert(!str_contains($sent[0], 'e.highlighted DESC'), 'the admin order does not move highlighted events');

// An unknown sort column falls back to the start date, as before.
[, $sent] = query_run(array('status' => $all_statuses, 'upcoming' => null, 'limit' => 50, 'orderby' => 'no_such_column', 'order' => 'ASC', 'prioritize_highlighted' => false));
query_assert(str_contains($sent[0], 'ORDER BY (e.start_date IS NULL) ASC, e.start_date ASC, e.id ASC'), 'an unknown sort column falls back to the start date');

echo 'Calendar event list query test passed (' . (int) $GLOBALS['query_assertions'] . " assertions).\n";
