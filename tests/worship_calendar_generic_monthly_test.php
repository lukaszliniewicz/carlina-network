<?php
/**
 * Generic (non-worship) monthly recurrence must not drift.
 *
 * A monthly event on the 31st repeats on the 31st of months that have one,
 * skipping the others, instead of overflowing into the next month the way
 * modify('+1 month') does from 31 January. Local wall-clock time is kept in
 * the event time zone across daylight-saving changes.
 *
 * The real controller class is loaded from a temporary copy with its
 * require_once lines stripped (the same pattern as the revision operations
 * test), and the private monthly planner is exercised through reflection.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

$plugin_root = dirname(__DIR__) . '/wp-content/plugins/iarf-network';
$calendar    = $plugin_root . '/inc/modules/events/calendar/includes';
$abspath     = rtrim(sys_get_temp_dir(), '/') . '/iarf-generic-monthly-' . bin2hex(random_bytes(6));
mkdir($abspath, 0777, true);

define('ABSPATH', $abspath . '/');

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public $code;
        public $message;
        public $data;

        public function __construct($code = '', $message = '', $data = array())
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data()
        {
            return $this->data;
        }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}
if (!function_exists('__')) {
    function __($text, $domain = null)
    {
        return $text;
    }
}
if (!function_exists('add_action')) {
    function add_action($hook, $callback = null, $priority = 10, $accepted = 1)
    {
        return true;
    }
}
if (!function_exists('add_filter')) {
    function add_filter($hook, $callback = null, $priority = 10, $accepted = 1)
    {
        return true;
    }
}
if (!class_exists('WP_REST_Controller')) {
    class WP_REST_Controller
    {
        protected $namespace;
        protected $rest_base;
        public $schema;
    }
}

require_once $calendar . '/rest-api/trait-iarf-cal-worship-series-revision.php';

if (!class_exists('IARF_Request_Idempotency_Store')) {
    class IARF_Request_Idempotency_Store
    {
    }
}
if (!class_exists('IARF_Request_Idempotency_Claim')) {
    class IARF_Request_Idempotency_Claim
    {
    }
}

$controller_source = (string) file_get_contents($calendar . '/rest-api/class-iarf-cal-rest-events-controller.php');
$controller_source = preg_replace('/^require_once .*$/m', '', $controller_source);
$controller_copy = $abspath . '/class-iarf-cal-rest-events-controller-harness.php';
file_put_contents($controller_copy, $controller_source);
require_once $controller_copy;

function generic_monthly_assert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Generic monthly recurrence failed: {$message}\n");
        exit(1);
    }
}

/**
 * Monthly starts for one first local start, as local wall-clock strings.
 *
 * @param string      $first_local First local start.
 * @param int         $limit       Maximum starts.
 * @param string|null $end_local   Inclusive local end date, or null.
 * @param string      $zone_name   Event time zone.
 * @return array<int,string>
 */
function generic_monthly_starts(string $first_local, int $limit, ?string $end_local, string $zone_name = 'Europe/Berlin'): array
{
    $controller = new IARF_Cal_REST_Events_Controller();
    $method = new ReflectionMethod($controller, 'generic_monthly_recurrence_starts');
    $method->setAccessible(true);
    $tz = new DateTimeZone($zone_name);
    $first = new DateTime($first_local, $tz);
    $end = null === $end_local ? null : (new DateTime($end_local, $tz))->setTime(23, 59, 59);
    $starts = $method->invoke($controller, $first, $limit, $end);
    generic_monthly_assert(is_array($starts), 'helper must return an array');
    return array_map(static function (DateTime $start) {
        return $start->format('Y-m-d H:i:s');
    }, $starts);
}

$jan31 = generic_monthly_starts('2026-01-31 10:30:00', 5, null);
generic_monthly_assert(
    array(
        '2026-01-31 10:30:00',
        '2026-03-31 10:30:00',
        '2026-05-31 10:30:00',
        '2026-07-31 10:30:00',
        '2026-08-31 10:30:00',
    ) === $jan31,
    '31 January monthly must give the 31st of long months only, got ' . implode(', ', $jan31)
);

$jan15 = generic_monthly_starts('2026-01-15 09:00:00', 14, null);
$expected15 = array();
for ($month = 1; $month <= 12; ++$month) {
    $expected15[] = sprintf('2026-%02d-15 09:00:00', $month);
}
$expected15[] = '2027-01-15 09:00:00';
$expected15[] = '2027-02-15 09:00:00';
generic_monthly_assert($expected15 === $jan15, '15 January monthly must give the 15th of every month, got ' . implode(', ', $jan15));

// Daylight saving: Europe/Berlin moves clocks forward on 29 March 2026 and
// back on 25 October 2026. The local wall clock stays at 10:30 while the UTC
// instant shifts by an hour.
$dst_tz = new DateTimeZone('Europe/Berlin');
$dst_utc = new DateTimeZone('UTC');
$controller = new IARF_Cal_REST_Events_Controller();
$method = new ReflectionMethod($controller, 'generic_monthly_recurrence_starts');
$method->setAccessible(true);
$dst_starts = $method->invoke($controller, new DateTime('2026-02-15 10:30:00', $dst_tz), 10, null);
$local_times = array_map(static function (DateTime $start) {
    return $start->format('Y-m-d H:i:s');
}, $dst_starts);
generic_monthly_assert(
    '2026-03-15 10:30:00' === $local_times[1] && '2026-04-15 10:30:00' === $local_times[2],
    'monthly local times must not shift across the spring clock change'
);
$winter_utc = (clone $dst_starts[0])->setTimezone($dst_utc)->format('H:i');
$summer_utc = (clone $dst_starts[2])->setTimezone($dst_utc)->format('H:i');
generic_monthly_assert('09:30' === $winter_utc && '08:30' === $summer_utc, 'UTC instant must shift across DST while local time stays put');

// An inclusive end date bounds the plan, and skipped months produce nothing.
$bounded = generic_monthly_starts('2026-01-31 10:30:00', 100, '2026-06-30');
generic_monthly_assert(
    array('2026-01-31 10:30:00', '2026-03-31 10:30:00', '2026-05-31 10:30:00') === $bounded,
    'on-date monthly plan must stop at the end date, got ' . implode(', ', $bounded)
);

// A 29th anchor skips a non-leap February instead of landing in March.
$leap = generic_monthly_starts('2029-01-29 12:00:00', 3, null);
generic_monthly_assert(
    array('2029-01-29 12:00:00', '2029-03-29 12:00:00', '2029-04-29 12:00:00') === $leap,
    'only February 2029 is skipped for a 29th anchor, got ' . implode(', ', $leap)
);

// The drifting step itself must be gone from the generic loop.
generic_monthly_assert(
    false === strpos($controller_source, "\$current_start_dt->modify('+1 month')"),
    'the generic monthly loop must not step the current start by one month'
);

echo "Generic monthly recurrence: all assertions passed\n";
