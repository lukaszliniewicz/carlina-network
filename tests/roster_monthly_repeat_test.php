<?php
/**
 * A monthly duty roster repeats on the same day of the month, as calendar
 * events do: it asks the events controller's month-index helper for its
 * dates (covered by worship_calendar_generic_monthly_test.php), so 31 January
 * is followed by 31 March, never by 3 March from modify('+1 month').
 */

$root   = dirname(__DIR__);
$rest   = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api';
$roster = (string) file_get_contents($rest . '/class-iarf-cal-rest-roster-controller.php');
$events = (string) file_get_contents($rest . '/class-iarf-cal-rest-events-controller.php');

$checks = 0;
function roster_monthly_assert(bool $condition, string $message): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "Roster monthly repeat failed: {$message}\n");
        exit(1);
    }
}

roster_monthly_assert(false === strpos($roster, "->modify('+1 month')"), 'the roster no longer adds a month with modify()');
roster_monthly_assert(
    1 === preg_match('/\$monthly_dates = \(\'monthly\' === \$recurrence_type\)\s*\?\s*IARF_Cal_REST_Events_Controller::generic_monthly_recurrence_starts\(\$date_local, \$recurrence_occurrences\)/', $roster),
    'a monthly roster takes its dates from the events helper, from its first local date'
);
roster_monthly_assert(
    1 === preg_match('/if \(null !== \$monthly_dates\) \{\s*if \(!isset\(\$monthly_dates\[\$i\]\)\) break;\s*\$current_date = clone \$monthly_dates\[\$i\];/', $roster),
    'each monthly item uses its own precomputed date'
);
roster_monthly_assert(
    false !== strpos($events, 'public static function generic_monthly_recurrence_starts($first_start_dt, $limit, $end_recur_date = null)'),
    'the helper is public and static, so the roster can share it'
);
foreach (array('weekly' => '+1 week', 'biweekly' => '+2 weeks', 'triweekly' => '+3 weeks', 'fourweekly' => '+4 weeks') as $type => $step) {
    roster_monthly_assert(false !== strpos($roster, "case '{$type}': \$current_date->modify('{$step}'); break;"), "{$type} rosters still step by {$step}");
}

echo "Roster monthly repeat tests passed ({$checks} checks).\n";
