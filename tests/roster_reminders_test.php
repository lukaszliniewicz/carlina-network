<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function add_action() {}
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context = '', $domain = '' ) { return $text; }
function wp_date( $format, $time, $timezone ) { return ( new DateTimeImmutable( '@' . $time ) )->setTimezone( $timezone )->format( $format ); }
function iarf_canonical_iana_timezone( string $zone ): string { return in_array( $zone, [ 'UTC', 'Europe/Warsaw' ], true ) ? $zone : ''; }
function iarf_member_message_timezone( int $user_id ): array { return [ 'zone' => 'UTC', 'source' => 'utc' ]; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/roster-reminders.php';

function assert_roster_reminder( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Roster reminder test failed: {$message}\n" );
        exit( 1 );
    }
}

$reminder_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/roster-reminders.php' );
$repository_source = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php' );
assert_roster_reminder(
    strpos( $reminder_source, 'IARF_Events_Repository::roster_items_due_for_reminders()' ) !== false
        && strpos( $repository_source, 'i.end_date > UTC_TIMESTAMP()' ) !== false,
    'the cron query must load active time ranges as well as future starts'
);

$now = new DateTimeImmutable( '2026-07-15 12:00:00', new DateTimeZone( 'UTC' ) );

assert_roster_reminder(
    iarf_roster_reminder_is_due( '2026-07-16 11:00:00', null, 24, $now ),
    'an upcoming item inside the reminder window must be due'
);
assert_roster_reminder(
    ! iarf_roster_reminder_is_due( '2026-07-16 13:00:00', null, 24, $now ),
    'an upcoming item outside the reminder window must not be due'
);
assert_roster_reminder(
    iarf_roster_reminder_is_due( '2026-07-13 00:00:00', '2026-07-19 23:59:59', 24, $now ),
    'an active time range must remain due for late assignments'
);
assert_roster_reminder(
    ! iarf_roster_reminder_is_due( '2026-07-07 00:00:00', '2026-07-14 23:59:59', 24, $now ),
    'an expired time range must not be due'
);
assert_roster_reminder(
    ! iarf_roster_reminder_is_due( '2026-07-15 11:00:00', null, 24, $now ),
    'a past point-in-time item must not be due'
);

$duty_period = iarf_format_roster_reminder_period(
    '2026-07-12 22:00:00',
    '2026-07-19 21:59:59',
    'Europe/Warsaw',
    'duty_roster'
);
assert_roster_reminder(
    $duty_period === 'Mon, Jul 13, 2026 to Sun, Jul 19, 2026',
    'duty roster notifications must display the complete local date range'
);

$event_period = iarf_format_roster_reminder_period(
    '2026-07-20 07:00:00',
    '2026-07-20 08:30:00',
    'Europe/Warsaw',
    'schedule'
);
assert_roster_reminder(
    $event_period === 'Mon, Jul 20, 2026 9:00 AM CEST to 10:30 AM CEST',
    'event notifications must display same-day start and end times'
);

echo "Roster reminder test passed.\n";
