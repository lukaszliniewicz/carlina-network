<?php
/**
 * Standalone contract test for the managed worship-series reconciliation planner.
 *
 * The planner is pure: these checks run without WordPress, a database, a
 * network or a clock. Every fixture is built from the real recurrence planner
 * so the cases exercise the same civil-time and UTC mapping as production.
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

if (!function_exists('wp_json_encode')) {
    function wp_json_encode($value, $flags = 0, $depth = 512) {
        return json_encode($value, $flags, $depth);
    }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-recurrence.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-series-reconciliation.php';

/**
 * Fail fast with the actual value for context.
 */
function wcsr_assert($condition, string $message, $actual = null): void
{
    if ($condition) {
        return;
    }
    $suffix = null === $actual ? '' : ' Actual: ' . json_encode($actual);
    fwrite(STDERR, 'FAIL: ' . $message . $suffix . "\n");
    exit(1);
}

/**
 * Assert a stable WP_Error code and status.
 */
function wcsr_expect_error($result, string $code, string $message): void
{
    wcsr_assert(is_wp_error($result), $message . ' (expected an error)', is_object($result) ? get_class($result) : $result);
    wcsr_assert($code === $result->get_error_code(), $message . ' (wrong error code)', $result->get_error_code());
    wcsr_assert(isset($result->get_error_data()['status']), $message . ' (missing HTTP status hint)');
}

/**
 * Return the planned action for one local date, or null.
 */
function wcsr_action(array $plan, string $date): ?array
{
    foreach ($plan['actions'] as $action) {
        if ($action['local_date'] === $date) {
            return $action;
        }
    }
    return null;
}

/**
 * Build a header, native snapshot and original plan from the real planner.
 *
 * @param array<string,mixed> $rule
 * @param array<int,int>      $event_ids
 * @param array<int,string>   $cancelled_dates
 * @return array{0:array<string,mixed>,1:array<int,array<string,mixed>>,2:array<string,mixed>}
 */
function wcsr_fixture(
    string $recurrence_id,
    array $rule,
    string $first_start,
    string $first_end,
    string $zone_name,
    array $event_ids,
    array $cancelled_dates = array()
): array {
    $zone = new DateTimeZone($zone_name);
    $plan = IARF_Cal_Worship_Recurrence::plan($rule, $first_start, $first_end, $zone);
    if (is_wp_error($plan)) {
        fwrite(STDERR, 'Fixture plan failed: ' . $plan->get_error_message() . "\n");
        exit(1);
    }
    wcsr_assert(count($plan['occurrences']) === count($event_ids), 'fixture event ID count does not match the plan');

    $slots = array();
    $native = array();
    foreach ($plan['occurrences'] as $index => $occurrence) {
        $date = substr($occurrence['start_local'], 0, 10);
        $cancelled = in_array($date, $cancelled_dates, true);
        $slots[] = array(
            'local_date' => $date,
            'event_id'   => $event_ids[$index],
            'cancelled'  => $cancelled,
        );
        $native[$event_ids[$index]] = array(
            'start_utc'      => $occurrence['start_utc'],
            'end_utc'        => $occurrence['end_utc'],
            'zone'           => $zone_name,
            'status'         => $cancelled ? 'trash' : 'approved',
            'recurrence_id'  => $recurrence_id,
            'event_type'     => 'single',
            'parent_id'      => 0,
        );
    }

    $header = array(
        'recurrence_id' => $recurrence_id,
        'revision'      => 1,
        'schedule'      => array(
            'rule'              => $plan['rule'],
            'first_start_local' => $plan['occurrences'][0]['start_local'],
            'first_end_local'   => $plan['occurrences'][0]['end_local'],
            'zone'              => $zone_name,
        ),
        'slots'         => $slots,
        'created_at'    => '2026-01-01 00:00:00',
        'updated_at'    => '2026-01-01 00:00:00',
    );

    return array($header, $native, $plan);
}

$berlin = 'Europe/Berlin';

// 1. Historical dates are kept, retained IDs survive, uncorrected future times
//    move explicitly, and new dates are added.
list($header, $native) = wcsr_fixture(
    'rec-reconcile-one',
    array('freq' => 'WEEKLY', 'count' => 6),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(101, 102, 103, 104, 105, 106)
);
$result = IARF_Cal_Worship_Series_Reconciliation::plan(array(
    'header'         => $header,
    'native'         => $native,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 6),
        'first_start_local' => '2026-06-21 11:00:00',
        'first_end_local'   => '2026-06-21 12:30:00',
        'zone'              => $berlin,
    ),
    'effective_from' => '2026-06-21',
    'now_utc'        => '2026-06-20 12:00:00',
));
wcsr_assert(!is_wp_error($result), 'basic reconciliation failed', is_wp_error($result) ? $result->get_error_message() : null);
wcsr_assert('sha256:' === substr($result['fingerprint'], 0, 7), 'fingerprint lacks its prefix', $result['fingerprint']);
wcsr_assert(8 === $result['counts']['total'], 'basic action count was wrong', $result['counts']);
wcsr_assert(2 === $result['counts']['keep'], 'historical dates were not kept', $result['counts']);
wcsr_assert(4 === $result['counts']['update_time'], 'uncorrected future times were not updated', $result['counts']);
wcsr_assert(2 === $result['counts']['add'], 'new dates were not added', $result['counts']);
wcsr_assert(8 === $result['counts']['resulting_slots'], 'resulting slot count was wrong', $result['counts']);

$june7 = wcsr_action($result, '2026-06-07');
$june21 = wcsr_action($result, '2026-06-21');
$july19 = wcsr_action($result, '2026-07-19');
wcsr_assert('keep' === $june7['action'] && 101 === $june7['event_id'], 'historical June 7 was not kept with its ID', $june7);
wcsr_assert('update_time' === $june21['action'] && 103 === $june21['event_id'], 'June 21 was not updated in place', $june21);
wcsr_assert('2026-06-21 08:00:00' === $june21['before_start_utc'], 'June 21 before start was wrong', $june21);
wcsr_assert('2026-06-21 09:00:00' === $june21['after_start_utc'], 'June 21 after start was wrong', $june21);
wcsr_assert('2026-06-21 09:30:00' === $june21['before_end_utc'], 'June 21 before end was wrong', $june21);
wcsr_assert('2026-06-21 10:30:00' === $june21['after_end_utc'], 'June 21 after end was wrong', $june21);
wcsr_assert('add' === $july19['action'] && !isset($july19['event_id']), 'new July 19 date was not an add', $july19);
wcsr_assert('2026-07-19 09:00:00' === $july19['after_start_utc'], 'new July 19 UTC start was wrong', $july19);

// Actions are ordered by local date, deterministically.
$dates = array_column($result['actions'], 'local_date');
$sorted = $dates;
sort($sorted, SORT_STRING);
wcsr_assert($dates === $sorted, 'actions were not ordered by local date', $dates);

// 2. A corrected per-occurrence time is retained and marked, not shifted.
$corrected = $native;
$corrected[104]['start_utc'] = '2026-06-28 10:00:00';
$corrected[104]['end_utc'] = '2026-06-28 11:30:00';
$result = IARF_Cal_Worship_Series_Reconciliation::plan(array(
    'header'         => $header,
    'native'         => $corrected,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 6),
        'first_start_local' => '2026-06-21 11:00:00',
        'first_end_local'   => '2026-06-21 12:30:00',
    ),
    'effective_from' => '2026-06-21',
    'now_utc'        => '2026-06-20 12:00:00',
));
wcsr_assert(!is_wp_error($result), 'corrected-time reconciliation failed', is_wp_error($result) ? $result->get_error_message() : null);
$june28 = wcsr_action($result, '2026-06-28');
wcsr_assert('preserve_exception' === $june28['action'], 'corrected June 28 was not preserved', $june28);
wcsr_assert('corrected_times' === $june28['reason'], 'corrected June 28 reason was wrong', $june28);
wcsr_assert('2026-06-28 10:00:00' === $june28['before_start_utc'], 'corrected June 28 start was not retained', $june28);
wcsr_assert(1 === $result['counts']['preserve_exception'], 'preserve_exception count was wrong', $result['counts']);

// 3. Cancelled slots stay cancelled even when the replacement wants the date;
//    removed future active dates become cancellation markers, not deletions.
list($header, $native) = wcsr_fixture(
    'rec-reconcile-cancel',
    array('freq' => 'WEEKLY', 'count' => 8),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(201, 202, 203, 204, 205, 206, 207, 208),
    array('2026-07-05', '2026-07-12')
);
$result = IARF_Cal_Worship_Series_Reconciliation::plan(array(
    'header'         => $header,
    'native'         => $native,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 4),
        'first_start_local' => '2026-06-21 11:00:00',
        'first_end_local'   => '2026-06-21 12:30:00',
    ),
    'effective_from' => '2026-06-21',
    'now_utc'        => '2026-06-20 12:00:00',
));
wcsr_assert(!is_wp_error($result), 'cancellation reconciliation failed', is_wp_error($result) ? $result->get_error_message() : null);
$july5 = wcsr_action($result, '2026-07-05');
$july12 = wcsr_action($result, '2026-07-12');
$july19 = wcsr_action($result, '2026-07-19');
$july26 = wcsr_action($result, '2026-07-26');
wcsr_assert('keep_cancelled' === $july5['action'] && 205 === $july5['event_id'], 'wanted cancelled July 5 was restored or dropped', $july5);
wcsr_assert('keep_cancelled' === $july12['action'] && 206 === $july12['event_id'], 'removed cancelled July 12 was not kept cancelled', $july12);
wcsr_assert('cancel' === $july19['action'] && 207 === $july19['event_id'], 'removed active July 19 was not cancelled', $july19);
wcsr_assert('cancel' === $july26['action'] && 208 === $july26['event_id'], 'removed active July 26 was not cancelled', $july26);
wcsr_assert(2 === $result['counts']['keep_cancelled'], 'keep_cancelled count was wrong', $result['counts']);
wcsr_assert(2 === $result['counts']['cancel'], 'cancel count was wrong', $result['counts']);
wcsr_assert(0 === $result['counts']['add'], 'cancelled dates must never become adds', $result['counts']);

// 4. A slot whose local date is on the cutoff but whose start already happened
//    is frozen: it keeps its current times.
list($header, $native) = wcsr_fixture(
    'rec-reconcile-started',
    array('freq' => 'WEEKLY', 'count' => 6),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(301, 302, 303, 304, 305, 306)
);
$result = IARF_Cal_Worship_Series_Reconciliation::plan(array(
    'header'         => $header,
    'native'         => $native,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 6),
        'first_start_local' => '2026-06-21 11:00:00',
        'first_end_local'   => '2026-06-21 12:30:00',
    ),
    'effective_from' => '2026-06-21',
    'now_utc'        => '2026-06-21 09:00:00',
));
wcsr_assert(!is_wp_error($result), 'started-slot reconciliation failed', is_wp_error($result) ? $result->get_error_message() : null);
$june21 = wcsr_action($result, '2026-06-21');
wcsr_assert('keep' === $june21['action'], 'a started slot was moved', $june21);
wcsr_assert(3 === $result['counts']['keep'], 'started/historical keep count was wrong', $result['counts']);
wcsr_assert(3 === $result['counts']['update_time'], 'later updates were wrong', $result['counts']);

// 5. Cutoff and future-start rules.
$base_input = array(
    'header'         => $header,
    'native'         => $native,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 6),
        'first_start_local' => '2026-06-14 11:00:00',
        'first_end_local'   => '2026-06-14 12:30:00',
    ),
    'effective_from' => '2026-06-21',
    'now_utc'        => '2026-06-20 12:00:00',
);
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($base_input),
    'iarf_cal_worship_series_reconciliation_cutoff_invalid',
    'replacement before the cutoff was accepted'
);

list($header, $native) = wcsr_fixture(
    'rec-reconcile-past-add',
    array('freq' => 'WEEKLY', 'interval' => 2, 'count' => 3),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(401, 402, 403)
);
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array(
        'header'         => $header,
        'native'         => $native,
        'replacement'    => array(
            'rule'              => array('freq' => 'WEEKLY', 'count' => 4),
            'first_start_local' => '2026-06-07 10:00:00',
            'first_end_local'   => '2026-06-07 11:30:00',
        ),
        'effective_from' => '2026-06-07',
        'now_utc'        => '2026-06-23 00:00:00',
    )),
    'iarf_cal_worship_series_reconciliation_add_not_future',
    'a new date in the past was accepted'
);

// An update that would move a future occurrence into the past is refused too.
list($header, $native) = wcsr_fixture(
    'rec-reconcile-past-update',
    array('freq' => 'WEEKLY', 'count' => 3),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(411, 412, 413)
);
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array(
        'header'         => $header,
        'native'         => $native,
        'replacement'    => array(
            'rule'              => array('freq' => 'WEEKLY', 'count' => 3),
            'first_start_local' => '2026-06-07 08:00:00',
            'first_end_local'   => '2026-06-07 09:30:00',
        ),
        'effective_from' => '2026-06-07',
        'now_utc'        => '2026-06-07 07:00:00',
    )),
    'iarf_cal_worship_series_reconciliation_update_not_future',
    'an update into the past was accepted'
);

// 6. Malformed or inconsistent state fails closed.
list($header, $native) = wcsr_fixture(
    'rec-reconcile-bad',
    array('freq' => 'WEEKLY', 'count' => 3),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(501, 502, 503)
);
$good_replacement = array(
    'rule'              => array('freq' => 'WEEKLY', 'count' => 3),
    'first_start_local' => '2026-06-07 10:00:00',
    'first_end_local'   => '2026-06-07 11:30:00',
);
$good_input = array(
    'header'         => $header,
    'native'         => $native,
    'replacement'    => $good_replacement,
    'effective_from' => '2026-06-07',
    'now_utc'        => '2026-06-01 00:00:00',
);

$missing = $native;
unset($missing[502]);
$input = $good_input;
$input['native'] = $missing;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_native_missing',
    'a missing native row was accepted'
);

$extra = $native;
$extra[999] = $native[501];
$input = $good_input;
$input['native'] = $extra;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_native_extra',
    'an extra native row was accepted'
);

$mismatch = $native;
$mismatch[501]['status'] = 'trash';
$input = $good_input;
$input['native'] = $mismatch;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_native_status_mismatch',
    'a native status mismatch was accepted'
);

$unexpected_status = $native;
$unexpected_status[501]['status'] = 'pending';
$input = $good_input;
$input['native'] = $unexpected_status;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_native_status_invalid',
    'a non-approved active managed status was accepted'
);

$wrong_zone = $native;
$wrong_zone[501]['zone'] = 'UTC';
$input = $good_input;
$input['native'] = $wrong_zone;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_native_zone_mismatch',
    'a native zone mismatch was accepted'
);

$wrong_date = $native;
$wrong_date[501]['start_utc'] = '2026-06-08 08:00:00';
$wrong_date[501]['end_utc'] = '2026-06-08 09:30:00';
$input = $good_input;
$input['native'] = $wrong_date;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_native_date_mismatch',
    'a native local date mismatch was accepted'
);

$duplicate = $header;
$duplicate['slots'][1]['local_date'] = $duplicate['slots'][0]['local_date'];
$input = $good_input;
$input['header'] = $duplicate;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_slots_invalid',
    'a duplicate slot date was accepted'
);

$unordered = $header;
$first_slot = $unordered['slots'][0];
$unordered['slots'][0] = $unordered['slots'][1];
$unordered['slots'][1] = $first_slot;
$input = $good_input;
$input['header'] = $unordered;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_slots_invalid',
    'an unordered slot list was accepted'
);

$input = $good_input;
$input['replacement']['rule'] = array('freq' => 'HOURLY');
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_replacement_plan_invalid',
    'a malformed replacement plan was accepted'
);

$input = $good_input;
$input['replacement']['zone'] = 'UTC';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_zone_mismatch',
    'a replacement zone mismatch was accepted'
);

$broken_header = $header;
$broken_header['schedule']['rule'] = array('freq' => 'HOURLY');
$input = $good_input;
$input['header'] = $broken_header;
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_baseline_unavailable',
    'an unplannable original baseline was accepted'
);

$input = $good_input;
$input['now_utc'] = '2026-06-01T00:00:00';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_now_invalid',
    'a non-canonical now value was accepted'
);

// 7. The fingerprint covers the header revision, relevant native fields and
//    replacement plan, but not titles or the wall clock.
list($header, $native) = wcsr_fixture(
    'rec-reconcile-print',
    array('freq' => 'WEEKLY', 'count' => 4),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(601, 602, 603, 604)
);
$fingerprint_input = array(
    'header'         => $header,
    'native'         => $native,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 4),
        'first_start_local' => '2026-06-14 11:00:00',
        'first_end_local'   => '2026-06-14 12:30:00',
    ),
    'effective_from' => '2026-06-14',
    'now_utc'        => '2026-06-08 00:00:00',
);
$base = IARF_Cal_Worship_Series_Reconciliation::plan($fingerprint_input);
wcsr_assert(!is_wp_error($base), 'fingerprint base failed', is_wp_error($base) ? $base->get_error_message() : null);

$titled = $native;
$titled[601]['title'] = 'SECRET TITLE';
$titled[601]['description'] = 'SECRET DESCRIPTION';
$titled[601]['registration_link'] = 'https://secret.example/';
$with_title = $fingerprint_input;
$with_title['native'] = $titled;
$title_result = IARF_Cal_Worship_Series_Reconciliation::plan($with_title);
wcsr_assert(!is_wp_error($title_result), 'title-bearing snapshot failed', is_wp_error($title_result) ? $title_result->get_error_message() : null);
wcsr_assert($base['fingerprint'] === $title_result['fingerprint'], 'extra title or credential fields changed the fingerprint');
wcsr_assert(false === strpos(json_encode($title_result), 'SECRET'), 'the plan leaked an ignored title or credential field');

$changed_native = $native;
$changed_native[602]['start_utc'] = '2026-06-14 10:00:00';
$changed_native[602]['end_utc'] = '2026-06-14 11:30:00';
$input = $fingerprint_input;
$input['native'] = $changed_native;
$changed = IARF_Cal_Worship_Series_Reconciliation::plan($input);
wcsr_assert(!is_wp_error($changed), 'changed native snapshot failed', is_wp_error($changed) ? $changed->get_error_message() : null);
wcsr_assert($base['fingerprint'] !== $changed['fingerprint'], 'a relevant native time change did not change the fingerprint');

$input['expected_fingerprint'] = $base['fingerprint'];
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($input),
    'iarf_cal_worship_series_reconciliation_stale_fingerprint',
    'a stale fingerprint was accepted'
);

$input = $fingerprint_input;
$input['expected_fingerprint'] = $base['fingerprint'];
$confirmed = IARF_Cal_Worship_Series_Reconciliation::plan($input);
wcsr_assert(!is_wp_error($confirmed) && $base['fingerprint'] === $confirmed['fingerprint'], 'a matching fingerprint was rejected');

$revision_change = $header;
++$revision_change['revision'];
$input = $fingerprint_input;
$input['header'] = $revision_change;
$revision_result = IARF_Cal_Worship_Series_Reconciliation::plan($input);
wcsr_assert(!is_wp_error($revision_result), 'revision change failed', is_wp_error($revision_result) ? $revision_result->get_error_message() : null);
wcsr_assert($base['fingerprint'] !== $revision_result['fingerprint'], 'a header revision change did not change the fingerprint');

$replacement_change = $fingerprint_input;
$replacement_change['replacement']['first_start_local'] = '2026-06-14 12:00:00';
$replacement_change['replacement']['first_end_local'] = '2026-06-14 13:30:00';
$replacement_result = IARF_Cal_Worship_Series_Reconciliation::plan($replacement_change);
wcsr_assert(!is_wp_error($replacement_result), 'replacement change failed', is_wp_error($replacement_result) ? $replacement_result->get_error_message() : null);
wcsr_assert($base['fingerprint'] !== $replacement_result['fingerprint'], 'a replacement plan change did not change the fingerprint');

$cutoff_change = $fingerprint_input;
$cutoff_change['effective_from'] = '2026-06-13';
$cutoff_result = IARF_Cal_Worship_Series_Reconciliation::plan($cutoff_change);
wcsr_assert(!is_wp_error($cutoff_result), 'cutoff change failed', is_wp_error($cutoff_result) ? $cutoff_result->get_error_message() : null);
wcsr_assert($base['fingerprint'] !== $cutoff_result['fingerprint'], 'an effective date change did not change the fingerprint');

$clock_change = $fingerprint_input;
$clock_change['now_utc'] = '2026-06-08 06:00:00';
$clock_result = IARF_Cal_Worship_Series_Reconciliation::plan($clock_change);
wcsr_assert(!is_wp_error($clock_result), 'clock-only change failed', is_wp_error($clock_result) ? $clock_result->get_error_message() : null);
wcsr_assert($base['fingerprint'] === $clock_result['fingerprint'], 'the wall clock alone changed the fingerprint');
wcsr_assert($base['actions'] === $clock_result['actions'], 'the wall clock alone changed the actions');

// Advancing right up to, but not across, the first future start is still the
// same eligible plan: the fingerprint and actions must not drift with time.
$clock_change['now_utc'] = '2026-06-14 07:59:59';
$late_clock_result = IARF_Cal_Worship_Series_Reconciliation::plan($clock_change);
wcsr_assert(!is_wp_error($late_clock_result), 'late clock-only change failed', is_wp_error($late_clock_result) ? $late_clock_result->get_error_message() : null);
wcsr_assert($base['fingerprint'] === $late_clock_result['fingerprint'], 'the wall clock changed the fingerprint before eligibility changed');
wcsr_assert($base['actions'] === $late_clock_result['actions'], 'the wall clock changed actions before eligibility changed');

// The same input rows and rule can imply a different action once an
// occurrence starts. A previously confirmed preview must then go stale.
$clock_change['now_utc'] = '2026-06-14 08:00:00';
$started_clock_result = IARF_Cal_Worship_Series_Reconciliation::plan($clock_change);
wcsr_assert(!is_wp_error($started_clock_result), 'started clock-only change failed');
wcsr_assert($base['actions'] !== $started_clock_result['actions'], 'a started occurrence was not frozen');
wcsr_assert($base['fingerprint'] !== $started_clock_result['fingerprint'], 'an eligibility boundary did not invalidate the fingerprint');
$clock_change['expected_fingerprint'] = $base['fingerprint'];
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($clock_change),
    'iarf_cal_worship_series_reconciliation_stale_fingerprint',
    'a confirmed preview was accepted after an occurrence started'
);


// 8. Stored revisions: per-slot expected times decide the baseline, so an
//    already-revised slot can change again while an exception stays one.
function wcsr_paired_slot(string $date, int $event_id, string $start_utc, string $end_utc): array
{
    return array(
        'local_date'        => $date,
        'event_id'          => $event_id,
        'cancelled'         => false,
        'planned_start_utc' => $start_utc,
        'planned_end_utc'   => $end_utc,
    );
}

list($header, $native) = wcsr_fixture(
    'rec-reconcile-revised',
    array('freq' => 'WEEKLY', 'count' => 4),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(901, 902, 903, 904)
);
$revised_header = $header;
$revised_header['slots'][2] = wcsr_paired_slot('2026-06-21', 903, '2026-06-21 09:00:00', '2026-06-21 10:30:00');
$revised_header['slots'][3] = wcsr_paired_slot('2026-06-28', 904, '2026-06-28 09:00:00', '2026-06-28 10:30:00');
$revised_header['latest_revision'] = array(
    'effective_from'    => '2026-06-21',
    'rule'              => array('freq' => 'WEEKLY', 'interval' => 1, 'count' => 2),
    'first_start_local' => '2026-06-21 11:00:00',
    'first_end_local'   => '2026-06-21 12:30:00',
    'zone'              => $berlin,
);
$revised_native = $native;
$revised_native[903]['start_utc'] = '2026-06-21 09:00:00';
$revised_native[903]['end_utc'] = '2026-06-21 10:30:00';
$revised_native[904]['start_utc'] = '2026-06-28 09:00:00';
$revised_native[904]['end_utc'] = '2026-06-28 10:30:00';

$revised_input = array(
    'header'         => $revised_header,
    'native'         => $revised_native,
    'replacement'    => array(
        'rule'              => array('freq' => 'WEEKLY', 'count' => 2),
        'first_start_local' => '2026-06-28 12:00:00',
        'first_end_local'   => '2026-06-28 13:30:00',
        'zone'              => $berlin,
    ),
    'effective_from' => '2026-06-28',
    'now_utc'        => '2026-06-21 12:00:00',
);
$revised_result = IARF_Cal_Worship_Series_Reconciliation::plan($revised_input);
wcsr_assert(!is_wp_error($revised_result), 'revised-series reconciliation failed', is_wp_error($revised_result) ? $revised_result->get_error_message() : null);

$june21_revised = wcsr_action($revised_result, '2026-06-21');
$june28_revised = wcsr_action($revised_result, '2026-06-28');
$july5_revised = wcsr_action($revised_result, '2026-07-05');
wcsr_assert('keep' === $june21_revised['action'], 'a slot before the cutoff was moved', $june21_revised);
wcsr_assert('update_time' === $june28_revised['action'], 'an already-revised slot could not change again', $june28_revised);
wcsr_assert('2026-06-28 09:00:00' === $june28_revised['before_start_utc'], 'the revised slot before start was wrong', $june28_revised);
wcsr_assert('2026-06-28 10:00:00' === $june28_revised['after_start_utc'], 'the revised slot after start was wrong', $june28_revised);
wcsr_assert('add' === $july5_revised['action'], 'a new date was not added', $july5_revised);

// Explicit planned baselines for the executor: only changed and new dates.
$planned = $revised_result['planned_baselines'];
wcsr_assert(array('2026-06-28', '2026-07-05') === array_column($planned, 'local_date'), 'planned baselines covered the wrong dates', $planned);
wcsr_assert(904 === $planned[0]['event_id'], 'a revised baseline lost its event ID', $planned[0]);
wcsr_assert('2026-06-28 10:00:00' === $planned[0]['planned_start_utc'], 'a revised baseline start was wrong', $planned[0]);
wcsr_assert(null === $planned[1]['event_id'], 'a new baseline must not carry an event ID', $planned[1]);
wcsr_assert('2026-07-05 10:00:00' === $planned[1]['planned_start_utc'] && '2026-07-05 11:30:00' === $planned[1]['planned_end_utc'], 'a new baseline time was wrong', $planned[1]);

// The normalized replacement metadata is exactly what apply_revision() stores.
wcsr_assert(
    array('effective_from', 'rule', 'first_start_local', 'first_end_local', 'zone') === array_keys($revised_result['latest_revision']),
    'the returned revision metadata shape was wrong',
    $revised_result['latest_revision']
);
wcsr_assert('2026-06-28' === $revised_result['latest_revision']['effective_from'], 'the returned cutoff was wrong');
wcsr_assert('2026-06-28 12:00:00' === $revised_result['latest_revision']['first_start_local'], 'the returned revision start was wrong');

// An individually corrected slot stays an exception even when it stores a
// planned pair, and it contributes no planned baseline.
$corrected_native = $revised_native;
$corrected_native[904]['start_utc'] = '2026-06-28 09:30:00';
$corrected_native[904]['end_utc'] = '2026-06-28 11:00:00';
$corrected_result = IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('native' => $corrected_native)));
wcsr_assert(!is_wp_error($corrected_result), 'corrected revised slot failed', is_wp_error($corrected_result) ? $corrected_result->get_error_message() : null);
$june28_corrected = wcsr_action($corrected_result, '2026-06-28');
wcsr_assert('preserve_exception' === $june28_corrected['action'], 'a corrected slot was moved', $june28_corrected);
wcsr_assert('corrected_times' === $june28_corrected['reason'], 'a corrected slot lost its reason', $june28_corrected);
wcsr_assert(array('2026-07-05') === array_column($corrected_result['planned_baselines'], 'local_date'), 'an exception must not become a planned baseline', $corrected_result['planned_baselines']);

// The fingerprint covers the stored revision, the slot pairs and the cutoff
// boundary, so a confirmed plan cannot be replayed against different metadata.
$without_latest = $revised_input;
unset($without_latest['header']['latest_revision']);
$no_latest_result = IARF_Cal_Worship_Series_Reconciliation::plan($without_latest);
wcsr_assert(!is_wp_error($no_latest_result), 'header without latest revision failed', is_wp_error($no_latest_result) ? $no_latest_result->get_error_message() : null);
wcsr_assert($revised_result['fingerprint'] !== $no_latest_result['fingerprint'], 'stored revision metadata did not change the fingerprint');

$null_latest = $without_latest;
$null_latest['header']['latest_revision'] = null;
$null_latest_result = IARF_Cal_Worship_Series_Reconciliation::plan($null_latest);
wcsr_assert(!is_wp_error($null_latest_result), 'header with a null latest revision failed', is_wp_error($null_latest_result) ? $null_latest_result->get_error_message() : null);
wcsr_assert($no_latest_result['fingerprint'] === $null_latest_result['fingerprint'], 'an explicit null latest revision was not treated as absent');

$moved_metadata = $revised_input;
$moved_metadata['header']['latest_revision']['effective_from'] = '2026-06-14';
$moved_metadata['header']['latest_revision']['first_start_local'] = '2026-06-14 11:00:00';
$moved_metadata['header']['latest_revision']['first_end_local'] = '2026-06-14 12:30:00';
$moved_result = IARF_Cal_Worship_Series_Reconciliation::plan($moved_metadata);
wcsr_assert(!is_wp_error($moved_result), 'changed revision metadata failed', is_wp_error($moved_result) ? $moved_result->get_error_message() : null);
wcsr_assert($revised_result['fingerprint'] !== $moved_result['fingerprint'], 'changed revision metadata did not change the fingerprint');

$changed_pair = $revised_input;
$changed_pair['header']['slots'][3]['planned_start_utc'] = '2026-06-28 09:30:00';
$changed_pair['header']['slots'][3]['planned_end_utc'] = '2026-06-28 11:00:00';
$changed_pair_result = IARF_Cal_Worship_Series_Reconciliation::plan($changed_pair);
wcsr_assert(!is_wp_error($changed_pair_result), 'changed planned pair failed', is_wp_error($changed_pair_result) ? $changed_pair_result->get_error_message() : null);
wcsr_assert($revised_result['fingerprint'] !== $changed_pair_result['fingerprint'], 'a changed planned pair did not change the fingerprint');

$replay = $revised_input;
$replay['expected_fingerprint'] = $revised_result['fingerprint'];
$replay_result = IARF_Cal_Worship_Series_Reconciliation::plan($replay);
wcsr_assert(!is_wp_error($replay_result) && $revised_result['fingerprint'] === $replay_result['fingerprint'], 'a matching fingerprint was rejected');

// A later cutoff cannot precede the stored revision.
$early_cutoff = $revised_input;
$early_cutoff['effective_from'] = '2026-06-14';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan($early_cutoff),
    'iarf_cal_worship_series_reconciliation_cutoff_before_revision',
    'a cutoff before the stored revision was accepted'
);

// Malformed stored revision metadata and malformed planned pairs fail closed.
$bad_latest = $revised_header;
$bad_latest['latest_revision']['unexpected'] = 'value';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $bad_latest))),
    'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
    'an unsupported stored revision field was accepted'
);

$bad_zone = $revised_header;
$bad_zone['latest_revision']['zone'] = 'UTC';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $bad_zone))),
    'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
    'a stored revision zone change was accepted'
);

$bad_effective = $revised_header;
$bad_effective['latest_revision']['effective_from'] = '2026-02-30';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $bad_effective))),
    'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
    'an impossible stored cutoff was accepted'
);

$bad_rule = $revised_header;
$bad_rule['latest_revision']['rule'] = 'WEEKLY';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $bad_rule))),
    'iarf_cal_worship_series_reconciliation_latest_revision_invalid',
    'a scalar stored rule was accepted'
);

$missing_pair_end = $revised_header;
unset($missing_pair_end['slots'][3]['planned_end_utc']);
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $missing_pair_end))),
    'iarf_cal_worship_series_reconciliation_slots_invalid',
    'half a planned pair was accepted'
);

$bad_pair_date = $revised_header;
$bad_pair_date['slots'][3]['planned_start_utc'] = '2026-06-28T09:00:00';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $bad_pair_date))),
    'iarf_cal_worship_series_reconciliation_planned_time_invalid',
    'a non-canonical planned start was accepted'
);

$negative_pair = $revised_header;
$negative_pair['slots'][3]['planned_end_utc'] = '2026-06-28 08:00:00';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $negative_pair))),
    'iarf_cal_worship_series_reconciliation_planned_time_invalid',
    'a negative planned duration was accepted'
);

$wrong_day_pair = $revised_header;
$wrong_day_pair['slots'][3]['planned_start_utc'] = '2026-06-29 09:00:00';
$wrong_day_pair['slots'][3]['planned_end_utc'] = '2026-06-29 10:30:00';
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array_merge($revised_input, array('header' => $wrong_day_pair))),
    'iarf_cal_worship_series_reconciliation_planned_time_invalid',
    'a planned start on another local date was accepted'
);

// 9. Caps block instead of dropping history.
$daily_ids = range(700, 759);
list($header, $native) = wcsr_fixture(
    'rec-reconcile-cap-slot',
    array('freq' => 'DAILY', 'count' => 60),
    '2026-01-01 10:00:00',
    '2026-01-01 11:00:00',
    $berlin,
    $daily_ids
);
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array(
        'header'         => $header,
        'native'         => $native,
        'replacement'    => array(
            'rule'              => array('freq' => 'DAILY', 'count' => 60),
            'first_start_local' => '2026-03-02 10:00:00',
            'first_end_local'   => '2026-03-02 11:00:00',
        ),
        'effective_from' => '2026-03-02',
        'now_utc'        => '2025-12-01 00:00:00',
    )),
    'iarf_cal_worship_series_reconciliation_cap_slots',
    'more than 100 retained dates were accepted'
);

list($header, $native) = wcsr_fixture(
    'rec-reconcile-cap-horizon',
    array('freq' => 'YEARLY', 'count' => 2),
    '2026-06-07 10:00:00',
    '2026-06-07 11:30:00',
    $berlin,
    array(801, 802)
);
wcsr_expect_error(
    IARF_Cal_Worship_Series_Reconciliation::plan(array(
        'header'         => $header,
        'native'         => $native,
        'replacement'    => array(
            'rule'              => array('freq' => 'YEARLY', 'count' => 3),
            'first_start_local' => '2035-06-07 10:00:00',
            'first_end_local'   => '2035-06-07 11:30:00',
        ),
        'effective_from' => '2035-06-01',
        'now_utc'        => '2026-01-01 00:00:00',
    )),
    'iarf_cal_worship_series_reconciliation_cap_horizon',
    'a retained date beyond ten years was accepted'
);

// 9. Repeated planning is deterministic.
$first = IARF_Cal_Worship_Series_Reconciliation::plan($fingerprint_input);
$second = IARF_Cal_Worship_Series_Reconciliation::plan($fingerprint_input);
wcsr_assert($first === $second, 'identical input produced different plans');

echo "Managed worship-series reconciliation planner test passed.\n";
