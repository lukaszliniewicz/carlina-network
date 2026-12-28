<?php
/**
 * A private calendar event can change between a timed and an all-day shape. An update that sets one shape
 * takes the stored times of the other shape away, so a change in either direction is not refused as a mix.
 * A single payload that sets both shapes is still refused, and a title-only update keeps the stored times.
 *
 * Run with: php tests/personal_calendar_time_shape_switch_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code, $message = '', $data = array()) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function add_action() {}
function add_filter() {}
function do_action(...$args) {}
function absint($value) { return abs((int) $value); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_textarea_field($value) { return trim(strip_tags((string) $value)); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function current_time($type, $gmt = false) { return gmdate('Y-m-d H:i:s'); }
function get_option($key, $default = false) { return $default; }
function update_option($key, $value) { return true; }

$plugin = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
require_once $plugin . '/inc/helpers.php';
require_once $plugin . '/inc/services/class-personal-calendar-event-service.php';

$checks = 0;
$check = static function ($condition, $message) use (&$checks) {
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAILED: {$message}\n");
        exit(1);
    }
};

$service = new IARF_Personal_Calendar_Event_Service();
$normalize = new ReflectionMethod(IARF_Personal_Calendar_Event_Service::class, 'normalize_payload');
$stored = new ReflectionMethod(IARF_Personal_Calendar_Event_Service::class, 'row_payload');

$timed_base = $stored->invoke(null, array(
    'title' => 'Sprint review', 'description' => '', 'location' => '', 'all_day' => 0,
    'starts_at' => '2027-01-10 09:00:00', 'ends_at' => '2027-01-10 10:00:00',
    'start_date' => null, 'end_date' => null, 'timezone' => 'Europe/Warsaw',
    'idempotency_key' => 'stored-key-0000001',
));
$all_day_base = $stored->invoke(null, array(
    'title' => 'Conference', 'description' => '', 'location' => '', 'all_day' => 1,
    'starts_at' => null, 'ends_at' => null,
    'start_date' => '2027-01-10', 'end_date' => '2027-01-12', 'timezone' => 'Europe/Warsaw',
    'idempotency_key' => 'stored-key-0000002',
));

$timed_times = array('starts_at' => '2027-01-10T09:00:00Z', 'ends_at' => '2027-01-10T10:00:00Z');
$all_day_dates = array('start_date' => '2027-01-10', 'end_date' => '2027-01-12');

// Timed to all-day, with the flag sent and with it left out.
$result = $normalize->invoke($service, array('expected_revision' => 1, 'all_day' => true) + $all_day_dates, true, $timed_base, false);
$check(!is_wp_error($result), 'a timed event can become all-day: ' . (is_wp_error($result) ? $result->get_error_code() : 'ok'));
$check(true === $result['all_day'] && null === $result['starts_at'] && null === $result['ends_at'], 'the timed times are dropped');
$check('2027-01-10' === $result['start_date'] && '2027-01-12' === $result['end_date'], 'the all-day dates are kept');

$result = $normalize->invoke($service, array('expected_revision' => 1) + $all_day_dates, true, $timed_base, false);
$check(!is_wp_error($result) && true === $result['all_day'], 'the all-day shape implies all_day when the flag is left out');

// All-day to timed, with the flag sent and with it left out.
$result = $normalize->invoke($service, array('expected_revision' => 1, 'all_day' => false) + $timed_times, true, $all_day_base, false);
$check(!is_wp_error($result), 'an all-day event can become timed: ' . (is_wp_error($result) ? $result->get_error_code() : 'ok'));
$check(false === $result['all_day'] && null === $result['start_date'] && null === $result['end_date'], 'the all-day dates are dropped');
$check('2027-01-10 09:00:00' === $result['starts_at'] && '2027-01-10 10:00:00' === $result['ends_at'], 'the timed times are kept');

$result = $normalize->invoke($service, array('expected_revision' => 1) + $timed_times, true, $all_day_base, false);
$check(!is_wp_error($result) && false === $result['all_day'], 'the timed shape implies not all-day when the flag is left out');

// A title-only update keeps the stored times of the shape it does not set.
$result = $normalize->invoke($service, array('expected_revision' => 1, 'title' => 'Sprint review, moved'), true, $timed_base, false);
$check(!is_wp_error($result) && '2027-01-10 09:00:00' === $result['starts_at'], 'a title-only update keeps the stored times');

// A payload that sets both shapes is still a mix, on an update and on a create.
$result = $normalize->invoke($service, array('expected_revision' => 1) + $timed_times + $all_day_dates, true, $timed_base, false);
$check(is_wp_error($result) && 'calendar_event_time_shape_mixed' === $result->get_error_code(), 'an update that sets both shapes is refused as mixed');

$result = $normalize->invoke($service, array('title' => 'Created both ways', 'timezone' => 'Europe/Warsaw', 'idempotency_key' => 'create-key-0000003') + $timed_times + $all_day_dates, false, null, true);
$check(is_wp_error($result) && 'calendar_event_time_shape_mixed' === $result->get_error_code(), 'a create that sets both shapes is refused as mixed');

echo 'personal calendar time shape switch: ' . $checks . " checks passed\n";
