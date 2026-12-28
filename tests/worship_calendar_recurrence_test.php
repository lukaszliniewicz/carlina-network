<?php
/**
 * Behavioural contract for the bounded worship recurrence planner.
 *
 * These checks cover the closed rule shape, civil-time phase, daylight-saving
 * gaps and folds, exclusions, bounds and the legacy weekly adaptation. They
 * run without WordPress, a database or a network.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

if (!class_exists('WP_Error')) {
    class WP_Error {
        public $code;
        public $message;
        public $data;

        public function __construct($code = '', $message = '', $data = array()) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code() {
            return $this->code;
        }

        public function get_error_message() {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error($thing) {
        return $thing instanceof WP_Error;
    }
}

if (!function_exists('__')) {
    function __($text, $domain = 'default') {
        return $text;
    }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-recurrence.php';

/**
 * Fail fast with the actual value for context.
 */
function recurrence_assert($condition, string $message, $actual = null): void
{
    if ($condition) {
        return;
    }
    $suffix = null === $actual ? '' : ' Actual: ' . json_encode($actual);
    fwrite(STDERR, 'FAIL: ' . $message . $suffix . "\n");
    exit(1);
}

/**
 * Assert a stable 400 error.
 */
function recurrence_expect_error($result, string $code, string $message): void
{
    recurrence_assert(is_wp_error($result), $message . ' (expected an error)', is_object($result) ? get_class($result) : $result);
    recurrence_assert($code === $result->get_error_code(), $message . ' (wrong error code)', $result->get_error_code());
    recurrence_assert(400 === (int) ($result->get_error_data()['status'] ?? 0), $message . ' (missing 400 status)');
}

function recurrence_starts($plan): array
{
    return array_column($plan['occurrences'], 'start_local');
}

function recurrence_utc_starts($plan): array
{
    return array_column($plan['occurrences'], 'start_utc');
}

function recurrence_utc_ends($plan): array
{
    return array_column($plan['occurrences'], 'end_utc');
}

function recurrence_last_start($plan): string
{
    $starts = recurrence_starts($plan);
    return (string) end($starts);
}

$berlin = new DateTimeZone('Europe/Berlin');
$utc = new DateTimeZone('UTC');

// 1. A weekly wall-clock series keeps 10:00 local across the spring change and
//    changes UTC, which is the whole point of civil recurrence.
$weekly = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'count' => 3),
    '2026-03-22 10:00:00',
    '2026-03-22 11:30:00',
    $berlin
);
recurrence_assert(!is_wp_error($weekly), 'weekly spring plan failed', is_wp_error($weekly) ? $weekly->get_error_message() : null);
recurrence_assert(
    array('2026-03-22 10:00:00', '2026-03-29 10:00:00', '2026-04-05 10:00:00') === recurrence_starts($weekly),
    'weekly spring local starts were wrong',
    recurrence_starts($weekly)
);
recurrence_assert(
    array('2026-03-22 09:00:00', '2026-03-29 08:00:00', '2026-04-05 08:00:00') === recurrence_utc_starts($weekly),
    'weekly spring UTC starts did not follow the offset change',
    recurrence_utc_starts($weekly)
);
recurrence_assert(
    array('2026-03-22 10:30:00', '2026-03-29 09:30:00', '2026-04-05 09:30:00') === recurrence_utc_ends($weekly),
    'weekly spring UTC ends did not follow the offset change',
    recurrence_utc_ends($weekly)
);
recurrence_assert(3 === $weekly['count'], 'weekly count was wrong', $weekly['count']);
recurrence_assert('2026-03-29 11:30:00' === $weekly['occurrences'][1]['end_local'], 'weekly local end drifted', $weekly['occurrences'][1]['end_local']);

$autumn = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'count' => 3),
    '2026-10-18 10:00:00',
    '2026-10-18 11:00:00',
    $berlin
);
recurrence_assert(!is_wp_error($autumn), 'weekly autumn plan failed');
recurrence_assert(
    array('2026-10-18 08:00:00', '2026-10-25 09:00:00', '2026-11-01 09:00:00') === recurrence_utc_starts($autumn),
    'weekly autumn UTC starts were wrong',
    recurrence_utc_starts($autumn)
);

// 2. A gap or a fold in the event zone is refused by local time, for the start
//    and for the end, instead of being guessed.
$gap_start = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 1),
    '2026-03-29 02:30:00',
    '2026-03-29 03:30:00',
    $berlin
);
recurrence_expect_error($gap_start, 'iarf_cal_worship_recurrence_local_time_gap', 'spring gap start must fail');
recurrence_assert(false !== strpos($gap_start->get_error_message(), '2026-03-29 02:30:00'), 'gap message must name the local time');

$gap_end = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 1),
    '2026-03-29 01:30:00',
    '2026-03-29 02:15:00',
    $berlin
);
recurrence_expect_error($gap_end, 'iarf_cal_worship_recurrence_local_time_gap', 'spring gap end must fail');

$fold_start = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 1),
    '2026-10-25 02:30:00',
    '2026-10-25 03:30:00',
    $berlin
);
recurrence_expect_error($fold_start, 'iarf_cal_worship_recurrence_local_time_ambiguous', 'autumn fold start must fail');

$fold_end = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 1),
    '2026-10-25 01:00:00',
    '2026-10-25 02:30:00',
    $berlin
);
recurrence_expect_error($fold_end, 'iarf_cal_worship_recurrence_local_time_ambiguous', 'autumn fold end must fail');

// Exceptions are removed before wall-time mapping, so an excluded gap date
// never fails the plan.
$excluded_gap = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 2, 'exclude_dates' => array('2026-03-29')),
    '2026-03-28 02:30:00',
    '2026-03-28 03:30:00',
    $berlin
);
recurrence_assert(!is_wp_error($excluded_gap), 'an excluded gap date must be skipped before mapping');
recurrence_assert(
    array('2026-03-28 02:30:00', '2026-03-30 02:30:00') === recurrence_starts($excluded_gap),
    'excluded gap date was not skipped',
    recurrence_starts($excluded_gap)
);

$fixed = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'count' => 2),
    '2026-03-22 10:00:00',
    '2026-03-22 11:00:00',
    $utc
);
recurrence_assert(!is_wp_error($fixed), 'a fixed UTC zone must plan normally');
recurrence_assert(
    array('2026-03-22 10:00:00', '2026-03-29 10:00:00') === recurrence_utc_starts($fixed),
    'fixed UTC times shifted',
    recurrence_utc_starts($fixed)
);

// 3. Intervals are measured on the civil grid: days, weeks, months and years.
$daily = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'interval' => 2, 'count' => 3),
    '2026-05-01 09:00:00',
    '2026-05-01 10:00:00',
    $berlin
);
recurrence_assert(
    array('2026-05-01 09:00:00', '2026-05-03 09:00:00', '2026-05-05 09:00:00') === recurrence_starts($daily),
    'every-second-day phase was wrong',
    recurrence_starts($daily)
);

$monthly = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'interval' => 2, 'count' => 3),
    '2026-01-31 12:00:00',
    '2026-01-31 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-31 12:00:00', '2026-03-31 12:00:00', '2026-05-31 12:00:00') === recurrence_starts($monthly),
    'every-second-month phase was wrong',
    recurrence_starts($monthly)
);

// Yearly keeps the anchor month/day. 29 February is skipped in common years,
// never rolled over into March.
$leap = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'YEARLY', 'interval' => 2, 'count' => 2),
    '2024-02-29 08:00:00',
    '2024-02-29 09:00:00',
    $berlin
);
recurrence_assert(
    array('2024-02-29 08:00:00', '2028-02-29 08:00:00') === recurrence_starts($leap),
    'yearly leap-day grid was wrong',
    recurrence_starts($leap)
);

// 4. Legacy weekly adaptation: weekly, biweekly and triweekly with an inclusive
//    end date map to interval 1, 2 and 3 without any other change.
$legacy = array('weekly' => 1, 'biweekly' => 2, 'triweekly' => 3);
$legacy_expected = array(
    'weekly' => array('2026-03-22 10:00:00', '2026-03-29 10:00:00', '2026-04-05 10:00:00', '2026-04-12 10:00:00', '2026-04-19 10:00:00'),
    'biweekly' => array('2026-03-22 10:00:00', '2026-04-05 10:00:00', '2026-04-19 10:00:00'),
    'triweekly' => array('2026-03-22 10:00:00', '2026-04-12 10:00:00'),
);
foreach ($legacy as $legacy_type => $legacy_interval) {
    $legacy_plan = IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'WEEKLY', 'interval' => $legacy_interval, 'until' => '2026-04-19'),
        '2026-03-22 10:00:00',
        '2026-03-22 11:00:00',
        $berlin
    );
    recurrence_assert(!is_wp_error($legacy_plan), 'legacy ' . $legacy_type . ' plan failed');
    recurrence_assert($legacy_expected[$legacy_type] === recurrence_starts($legacy_plan), 'legacy ' . $legacy_type . ' dates were wrong', recurrence_starts($legacy_plan));
}

// 5. Several weekdays share the anchor week phase; days before the anchor in
//    week zero are not invented.
$multi = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'byweekday' => array(3, 1), 'count' => 4),
    '2026-01-07 18:00:00',
    '2026-01-07 19:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-07 18:00:00', '2026-01-12 18:00:00', '2026-01-14 18:00:00', '2026-01-19 18:00:00') === recurrence_starts($multi),
    'multi-weekday phase was wrong',
    recurrence_starts($multi)
);
recurrence_assert(array(1, 3) === $multi['rule']['byweekday'], 'byweekday was not sorted canonically', $multi['rule']['byweekday']);

$multi_interval = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'interval' => 2, 'byweekday' => array(1, 3), 'count' => 4),
    '2026-01-07 18:00:00',
    '2026-01-07 19:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-07 18:00:00', '2026-01-19 18:00:00', '2026-01-21 18:00:00', '2026-02-02 18:00:00') === recurrence_starts($multi_interval),
    'multi-weekday interval phase was wrong',
    recurrence_starts($multi_interval)
);

// 6. Monthly weekday ordinals: first, third, last, several, and a fifth that
//    only exists in some months.
$first_friday = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 5, 'ordinal' => 1)), 'count' => 3),
    '2026-01-02 12:00:00',
    '2026-01-02 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-02 12:00:00', '2026-02-06 12:00:00', '2026-03-06 12:00:00') === recurrence_starts($first_friday),
    'first Friday dates were wrong',
    recurrence_starts($first_friday)
);

$third_friday = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 5, 'ordinal' => 3)), 'count' => 2),
    '2026-01-16 12:00:00',
    '2026-01-16 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-16 12:00:00', '2026-02-20 12:00:00') === recurrence_starts($third_friday),
    'third Friday dates were wrong',
    recurrence_starts($third_friday)
);

$last_friday = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 5, 'ordinal' => -1)), 'count' => 2),
    '2026-01-30 12:00:00',
    '2026-01-30 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-30 12:00:00', '2026-02-27 12:00:00') === recurrence_starts($last_friday),
    'last Friday dates were wrong',
    recurrence_starts($last_friday)
);

$several_ordinals = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 5, 'ordinal' => 3), array('weekday' => 5, 'ordinal' => 1)), 'count' => 5),
    '2026-01-02 12:00:00',
    '2026-01-02 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-02 12:00:00', '2026-01-16 12:00:00', '2026-02-06 12:00:00', '2026-02-20 12:00:00', '2026-03-06 12:00:00') === recurrence_starts($several_ordinals),
    'several ordinal dates were wrong',
    recurrence_starts($several_ordinals)
);
recurrence_assert(
    array(array('weekday' => 5, 'ordinal' => 1), array('weekday' => 5, 'ordinal' => 3)) === $several_ordinals['rule']['byordinal'],
    'byordinal was not sorted canonically',
    $several_ordinals['rule']['byordinal']
);

$fifth_friday = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 5, 'ordinal' => 5)), 'count' => 2),
    '2026-01-30 12:00:00',
    '2026-01-30 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-30 12:00:00', '2026-05-29 12:00:00') === recurrence_starts($fifth_friday),
    'fifth-Friday months without one were not skipped',
    recurrence_starts($fifth_friday)
);

// 7. Monthly days are skipped, never rolled over; February 29 is real only in a
//    leap year.
$thirty_first = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'bymonthday' => array(31), 'count' => 4),
    '2026-01-31 12:00:00',
    '2026-01-31 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-31 12:00:00', '2026-03-31 12:00:00', '2026-05-31 12:00:00', '2026-07-31 12:00:00') === recurrence_starts($thirty_first),
    'months without day 31 were not skipped',
    recurrence_starts($thirty_first)
);

$february_29 = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'bymonthday' => array(29), 'count' => 3),
    '2024-01-29 12:00:00',
    '2024-01-29 13:00:00',
    $berlin
);
recurrence_assert(
    array('2024-01-29 12:00:00', '2024-02-29 12:00:00', '2024-03-29 12:00:00') === recurrence_starts($february_29),
    'monthly February 29 was wrong',
    recurrence_starts($february_29)
);

// 8. Seasonal month restriction filters the civil grid for any frequency.
$seasonal = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'bymonthday' => array(31), 'season_months' => array(7, 1), 'count' => 3),
    '2026-01-31 12:00:00',
    '2026-01-31 13:00:00',
    $berlin
);
recurrence_assert(
    array('2026-01-31 12:00:00', '2026-07-31 12:00:00', '2027-01-31 12:00:00') === recurrence_starts($seasonal),
    'seasonal month restriction was wrong',
    recurrence_starts($seasonal)
);
recurrence_assert(array(1, 7) === $seasonal['rule']['season_months'], 'season_months was not sorted canonically', $seasonal['rule']['season_months']);

$seasonal_weekly = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'season_months' => array(6), 'count' => 2),
    '2026-06-03 09:00:00',
    '2026-06-03 10:00:00',
    $berlin
);
recurrence_assert(
    array('2026-06-03 09:00:00', '2026-06-10 09:00:00') === recurrence_starts($seasonal_weekly),
    'weekly seasonal restriction was wrong',
    recurrence_starts($seasonal_weekly)
);

// The anchor must be generated rather than shifted into the next allowed week,
// month or season.
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'WEEKLY', 'byweekday' => array(1, 5), 'count' => 1),
        '2026-01-07 18:00:00',
        '2026-01-07 19:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_anchor_not_generated',
    'a weekday rule that omits the anchor must fail'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 5, 'ordinal' => 1)), 'count' => 1),
        '2026-01-07 18:00:00',
        '2026-01-07 19:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_anchor_not_generated',
    'an ordinal rule that omits the anchor must fail'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'season_months' => array(1), 'count' => 1),
        '2026-06-03 09:00:00',
        '2026-06-03 10:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_anchor_not_generated',
    'a season that omits the anchor month must fail'
);

// 9. Exclusions are removed before counting, and the anchor cannot be excluded.
$excluded = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'count' => 3, 'exclude_dates' => array('2026-06-17', '2026-06-10')),
    '2026-06-03 10:00:00',
    '2026-06-03 11:00:00',
    $berlin
);
recurrence_assert(
    array('2026-06-03 10:00:00', '2026-06-24 10:00:00', '2026-07-01 10:00:00') === recurrence_starts($excluded),
    'excluded dates were not skipped before counting',
    recurrence_starts($excluded)
);
recurrence_assert(
    array('2026-06-10', '2026-06-17') === $excluded['rule']['exclude_dates'],
    'exclude_dates was not sorted canonically',
    $excluded['rule']['exclude_dates']
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'WEEKLY', 'count' => 2, 'exclude_dates' => array('2026-06-03')),
        '2026-06-03 10:00:00',
        '2026-06-03 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_anchor_excluded',
    'excluding the anchor must fail'
);

// 10. End conditions: until is inclusive, count counts included dates, and
//     impossible or oversized requests fail clearly rather than truncating.
$until = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'until' => '2026-06-17'),
    '2026-06-03 10:00:00',
    '2026-06-03 11:00:00',
    $berlin
);
recurrence_assert(3 === $until['count'], 'inclusive until count was wrong', $until['count']);
recurrence_assert('2026-06-17 10:00:00' === recurrence_last_start($until), 'inclusive until date was dropped');

recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'until' => '2026-06-01'),
        '2026-01-01 10:00:00',
        '2026-01-01 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_until_too_many',
    'until producing more than 100 dates must fail'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'until' => '2026-05-31'),
        '2026-06-03 10:00:00',
        '2026-06-03 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_until_before_anchor',
    'until before the anchor must fail'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'YEARLY', 'until' => '2034-03-01'),
        '2024-02-29 10:00:00',
        '2024-02-29 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_until_beyond_horizon',
    'until beyond ten civil years must fail'
);
$exact_horizon = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'YEARLY', 'until' => '2034-02-28'),
    '2024-02-29 10:00:00',
    '2024-02-29 11:00:00',
    $berlin
);
recurrence_assert(!is_wp_error($exact_horizon), 'the clamped ten-year horizon must be allowed');
recurrence_assert(3 === $exact_horizon['count'], 'the clamped horizon count was wrong', $exact_horizon['count']);

foreach (array(0, 101, '5', 1.0) as $bad_count) {
    recurrence_expect_error(
        IARF_Cal_Worship_Recurrence::plan(
            array('freq' => 'DAILY', 'count' => $bad_count),
            '2026-01-01 10:00:00',
            '2026-01-01 11:00:00',
            $berlin
        ),
        'iarf_cal_worship_recurrence_count_invalid',
        'invalid count was accepted: ' . json_encode($bad_count)
    );
}
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY'),
        '2026-01-01 10:00:00',
        '2026-01-01 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_end_condition_invalid',
    'a rule without an end condition must fail'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'count' => 2, 'until' => '2026-02-01'),
        '2026-01-01 10:00:00',
        '2026-01-01 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_end_condition_invalid',
    'a rule with both end conditions must fail'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'interval' => 366, 'count' => 100),
        '2026-01-01 10:00:00',
        '2026-01-01 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_count_unreachable',
    'an unreachable count must fail instead of truncating'
);
$full = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 100),
    '2026-01-01 10:00:00',
    '2026-01-01 11:00:00',
    $berlin
);
recurrence_assert(100 === $full['count'], 'the 100-date maximum must be allowed', $full['count']);
recurrence_assert('2026-04-10 10:00:00' === recurrence_last_start($full), 'the 100th date was wrong', recurrence_last_start($full));

// 11. Strict local input: offsets, relative text and invalid dates are refused;
//     the T separator and omitted seconds are accepted and normalised.
$formatted = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 1),
    '2026-01-01T10:00',
    '2026-01-01T10:30:00',
    $utc
);
recurrence_assert(!is_wp_error($formatted), 'the T form must be accepted');
recurrence_assert('2026-01-01 10:00:00' === $formatted['occurrences'][0]['start_local'], 'omitted seconds were not normalised', $formatted['occurrences'][0]['start_local']);
recurrence_assert('2026-01-01 10:30:00' === $formatted['occurrences'][0]['end_local'], 'end seconds were not normalised', $formatted['occurrences'][0]['end_local']);

foreach (array('2026-02-30 10:00:00', '2026-01-01T10:00:00+01:00', 'tomorrow 10:00:00', '2026-01-01', '2026-1-1 10:00:00', '2026-01-01 24:00:00') as $bad_start) {
    recurrence_expect_error(
        IARF_Cal_Worship_Recurrence::plan(
            array('freq' => 'DAILY', 'count' => 1),
            $bad_start,
            '2026-12-31 11:00:00',
            $berlin
        ),
        'iarf_cal_worship_recurrence_start_invalid',
        'invalid start was accepted: ' . $bad_start
    );
}
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'count' => 1),
        '2026-01-01 10:00:00',
        '2026-02-30 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_end_invalid',
    'invalid end was accepted'
);
foreach (array('2026-01-01 10:00:00', '2026-01-01 09:00:00') as $bad_end) {
    recurrence_expect_error(
        IARF_Cal_Worship_Recurrence::plan(
            array('freq' => 'DAILY', 'count' => 1),
            '2026-01-01 10:00:00',
            $bad_end,
            $berlin
        ),
        'iarf_cal_worship_recurrence_duration_invalid',
        'non-positive wall duration was accepted: ' . $bad_end
    );
}

// An overnight end keeps its original day offset for every occurrence.
$overnight = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'WEEKLY', 'count' => 2),
    '2026-03-22 23:00:00',
    '2026-03-23 01:00:00',
    $berlin
);
recurrence_assert(!is_wp_error($overnight), 'overnight weekly plan failed');
recurrence_assert('2026-03-30 01:00:00' === $overnight['occurrences'][1]['end_local'], 'overnight end day offset drifted', $overnight['occurrences'][1]['end_local']);
recurrence_assert(array('2026-03-22 22:00:00', '2026-03-29 21:00:00') === recurrence_utc_starts($overnight), 'overnight UTC starts were wrong', recurrence_utc_starts($overnight));
recurrence_assert(array('2026-03-23 00:00:00', '2026-03-29 23:00:00') === recurrence_utc_ends($overnight), 'overnight UTC ends were wrong', recurrence_utc_ends($overnight));

// 12. Unknown fields, conflicts, duplicates and field bounds are explicit.
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'count' => 1, 'foo' => 'bar'),
        '2026-01-01 10:00:00',
        '2026-01-01 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_rule_unknown_key',
    'an unknown field was accepted'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'count' => 1, 0 => 'x'),
        '2026-01-01 10:00:00',
        '2026-01-01 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_rule_unknown_key',
    'a numeric rule key was accepted'
);

$conflicts = array(
    array('freq' => 'MONTHLY', 'byweekday' => array(1), 'count' => 1),
    array('freq' => 'WEEKLY', 'bymonthday' => array(1), 'count' => 1),
    array('freq' => 'DAILY', 'byordinal' => array(array('weekday' => 1, 'ordinal' => 1)), 'count' => 1),
);
foreach ($conflicts as $index => $conflict) {
    recurrence_expect_error(
        IARF_Cal_Worship_Recurrence::plan($conflict, '2026-01-05 10:00:00', '2026-01-05 11:00:00', $berlin),
        'iarf_cal_worship_recurrence_field_not_allowed',
        'a frequency-specific field was accepted: ' . $index
    );
}
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'MONTHLY', 'bymonthday' => array(1), 'byordinal' => array(array('weekday' => 1, 'ordinal' => 1)), 'count' => 1),
        '2026-01-05 10:00:00',
        '2026-01-05 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_bymonthday_byordinal_conflict',
    'month days and ordinals were accepted together'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'WEEKLY', 'byweekday' => array(1, 1), 'count' => 1),
        '2026-01-05 10:00:00',
        '2026-01-05 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_duplicate_item',
    'a duplicate weekday was accepted'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'MONTHLY', 'byordinal' => array(array('weekday' => 1, 'ordinal' => 1), array('weekday' => 1, 'ordinal' => 1)), 'count' => 1),
        '2026-01-05 10:00:00',
        '2026-01-05 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_duplicate_item',
    'a duplicate ordinal was accepted'
);
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'WEEKLY', 'count' => 1, 'exclude_dates' => array('2026-02-01', '2026-02-01')),
        '2026-01-05 10:00:00',
        '2026-01-05 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_duplicate_item',
    'a duplicate excluded date was accepted'
);

$bad_lists = array(
    array('byweekday' => array(0)),
    array('byweekday' => array(8)),
    array('byweekday' => array('1')),
    array('byweekday' => array()),
    array('bymonthday' => array(32)),
    array('season_months' => array(13)),
    array('season_months' => array()),
    array('byordinal' => array(array('weekday' => 8, 'ordinal' => 1))),
    array('byordinal' => array(array('weekday' => 1, 'ordinal' => 0))),
    array('byordinal' => array(array('weekday' => 1, 'ordinal' => 1, 'extra' => true))),
);
foreach ($bad_lists as $index => $extra) {
    $freq = isset($extra['byweekday']) ? 'WEEKLY' : 'MONTHLY';
    if (isset($extra['season_months'])) {
        $freq = 'DAILY';
    }
    $bad_rule = array_merge(array('freq' => $freq, 'count' => 1), $extra);
    $bad = IARF_Cal_Worship_Recurrence::plan($bad_rule, '2026-01-05 10:00:00', '2026-01-05 11:00:00', $berlin);
    recurrence_assert(is_wp_error($bad) && 400 === (int) ($bad->get_error_data()['status'] ?? 0), 'an invalid list was accepted: ' . $index);
}

$many_ordinals = array();
foreach (range(1, 7) as $weekday) {
    foreach (array(1, 2, 3, 4, 5, -1) as $ordinal) {
        $many_ordinals[] = array('weekday' => $weekday, 'ordinal' => $ordinal);
    }
}
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'MONTHLY', 'byordinal' => array_slice($many_ordinals, 0, 36), 'count' => 1),
        '2026-01-05 10:00:00',
        '2026-01-05 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_byordinal_invalid',
    'more than 35 ordinal combinations were accepted'
);

$interval_bounds = array(
    array('DAILY', 367),
    array('WEEKLY', 53),
    array('MONTHLY', 25),
    array('YEARLY', 11),
    array('DAILY', 0),
    array('DAILY', '2'),
    array('DAILY', 1.5),
);
foreach ($interval_bounds as $index => $case) {
    recurrence_expect_error(
        IARF_Cal_Worship_Recurrence::plan(
            array('freq' => $case[0], 'interval' => $case[1], 'count' => 1),
            '2026-01-05 10:00:00',
            '2026-01-05 11:00:00',
            $berlin
        ),
        'iarf_cal_worship_recurrence_interval_invalid',
        'an out-of-range interval was accepted: ' . $index
    );
}
$too_many_exclusions = array();
foreach (range(1, 101) as $day_offset) {
    $too_many_exclusions[] = gmdate('Y-m-d', gmmktime(0, 0, 0, 1, $day_offset, 2026));
}
recurrence_expect_error(
    IARF_Cal_Worship_Recurrence::plan(
        array('freq' => 'DAILY', 'count' => 1, 'exclude_dates' => $too_many_exclusions),
        '2026-01-05 10:00:00',
        '2026-01-05 11:00:00',
        $berlin
    ),
    'iarf_cal_worship_recurrence_exclude_dates_invalid',
    'more than 100 excluded dates were accepted'
);

// 13. Canonical output: defaults resolved, arrays sorted, key order stable.
$canonical = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'weekly', 'byweekday' => array(5, 1, 3), 'count' => 2),
    '2026-01-05 10:00:00',
    '2026-01-05 11:00:00',
    $berlin
);
recurrence_assert(
    array(
        'freq' => 'WEEKLY',
        'interval' => 1,
        'byweekday' => array(1, 3, 5),
        'season_months' => range(1, 12),
        'exclude_dates' => array(),
        'count' => 2,
    ) === $canonical['rule'],
    'weekly canonical rule was wrong',
    $canonical['rule']
);

$canonical_monthly = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'MONTHLY', 'count' => 1),
    '2026-01-15 10:00:00',
    '2026-01-15 11:00:00',
    $berlin
);
recurrence_assert(
    array(
        'freq' => 'MONTHLY',
        'interval' => 1,
        'bymonthday' => array(15),
        'season_months' => range(1, 12),
        'exclude_dates' => array(),
        'count' => 1,
    ) === $canonical_monthly['rule'],
    'monthly default rule was wrong',
    $canonical_monthly['rule']
);

// 14. Return shape, determinism and isolation from storage or request layers.
$shape = IARF_Cal_Worship_Recurrence::plan(
    array('freq' => 'DAILY', 'count' => 2),
    '2026-01-01 00:00:00',
    '2026-01-01 01:00:00',
    $utc
);
recurrence_assert(array('rule', 'count', 'occurrences') === array_keys($shape), 'plan result keys were wrong', array_keys($shape));
recurrence_assert(array('start_local', 'end_local', 'start_utc', 'end_utc') === array_keys($shape['occurrences'][0]), 'occurrence keys were wrong', array_keys($shape['occurrences'][0]));
recurrence_assert(1 === preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $shape['occurrences'][0]['start_utc']), 'UTC values were not canonical', $shape['occurrences'][0]['start_utc']);

$input_rule = array(
    'freq' => 'WEEKLY',
    'byweekday' => array(5, 3),
    'season_months' => array(12, 1),
    'exclude_dates' => array('2026-12-25'),
    'count' => 3,
);
$input_copy = $input_rule;
$first_run = IARF_Cal_Worship_Recurrence::plan($input_rule, '2026-01-02 10:00:00', '2026-01-02 11:00:00', $berlin);
$second_run = IARF_Cal_Worship_Recurrence::plan($input_rule, '2026-01-02 10:00:00', '2026-01-02 11:00:00', $berlin);
recurrence_assert(!is_wp_error($first_run) && !is_wp_error($second_run), 'the isolation fixture must plan', is_wp_error($first_run) ? $first_run->get_error_code() : null);
recurrence_assert($input_rule === $input_copy, 'plan mutated its rule input');
recurrence_assert($first_run === $second_run, 'plan is not deterministic for the same input');

$reflection = new ReflectionClass('IARF_Cal_Worship_Recurrence');
$public_methods = array_map(
    static function (ReflectionMethod $method): string {
        return $method->getName();
    },
    $reflection->getMethods(ReflectionMethod::IS_PUBLIC)
);
sort($public_methods);
recurrence_assert(array('plan') === $public_methods, 'the planner exposed more than plan()', $public_methods);
recurrence_assert($reflection->getMethod('plan')->isStatic(), 'plan() must be static');
recurrence_assert(10 === $reflection->getConstant('HORIZON_YEARS'), 'the horizon must be ten civil years');

$source = file_get_contents(__DIR__ . '/../wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-recurrence.php');
$forbidden = array('wpdb', 'LMS', 'require_once', 'include_once', 'WP_Query', 'get_option', 'wp_remote', 'rest_', 'wp_insert', 'update_option');
foreach ($forbidden as $needle) {
    recurrence_assert(false === stripos($source, $needle), 'planner source contains forbidden dependency: ' . $needle);
}

echo "Worship recurrence planner contract passed.\n";
