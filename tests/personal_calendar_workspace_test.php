<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

function add_action() {}
function sanitize_key( $value ) {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
}
function sanitize_text_field( $value ) {
    return trim( strip_tags( (string) $value ) );
}
function absint( $value ) {
    return abs( (int) $value );
}

$root = dirname( __DIR__ );
require_once $root . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';

function calendar_workspace_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Personal calendar workspace test failed: {$message}\n" );
        exit( 1 );
    }
}

$same_a = iarf_calendar_timed_delivery_identity( 'event', 91, '2026-09-10 14:00:00', 1440 );
$same_b = iarf_calendar_timed_delivery_identity( 'event', 91, '2026-09-10T14:00:00Z', 1440 );
$moved = iarf_calendar_timed_delivery_identity( 'event', 91, '2026-09-10 15:00:00', 1440 );
$different_lead = iarf_calendar_timed_delivery_identity( 'event', 91, '2026-09-10 14:00:00', 60 );

calendar_workspace_assert(
    $same_a['source_type'] === 'calendar_reminder'
    && $same_a['source_id'] === $same_b['source_id'],
    'equivalent UTC representations must converge on one delivery identity'
);
calendar_workspace_assert(
    $same_a['source_id'] !== $moved['source_id'],
    'rescheduling an occurrence must create a new delivery identity'
);
calendar_workspace_assert(
    $same_a['source_id'] !== $different_lead['source_id'],
    'different lead times must remain distinct reminders'
);

$items = [
    [
        'id' => 'event:1',
        'start' => '2026-09-10T10:00:00Z',
        'end' => '2026-09-10T11:00:00Z',
        'allDay' => false,
    ],
    [
        'id' => 'meeting:2',
        'start' => '2026-09-10T10:30:00Z',
        'end' => '2026-09-10T11:30:00Z',
        'allDay' => false,
    ],
    [
        'id' => 'course:3',
        'start' => '2026-09-10T11:30:00Z',
        'end' => '2026-09-10T12:00:00Z',
        'allDay' => false,
    ],
    [
        'id' => 'event:4',
        'start' => '2026-09-10',
        'end' => '2026-09-11',
        'allDay' => true,
    ],
];
$service = new IARF_Personal_Calendar_Service();
$method = new ReflectionMethod( IARF_Personal_Calendar_Service::class, 'annotate_conflicts' );
$method->setAccessible( true );
$args = [ &$items ];
$conflicts = $method->invokeArgs( $service, $args );

calendar_workspace_assert(
    $conflicts['pairs'] === 1 && $conflicts['items'] === 2,
    'the sweep must count only true overlapping timed pairs'
);
calendar_workspace_assert(
    $items[0]['conflict_ids'] === [ 'meeting:2' ]
    && $items[1]['conflict_ids'] === [ 'event:1' ],
    'conflicts must be reciprocal and use stable item IDs'
);
calendar_workspace_assert(
    $items[2]['conflict_count'] === 0 && $items[3]['conflict_count'] === 0,
    'adjacent and all-day items must not produce false conflicts'
);

$read = static function( string $path ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $path );
    if ( false === $contents ) {
        fwrite( STDERR, "Cannot read {$path}.\n" );
        exit( 1 );
    }
    return $contents;
};

$preferences = $read( 'wp-content/plugins/iarf-network/inc/services/class-personal-calendar-preferences-service.php' );
$reminders = $read( 'wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php' );
$controller = $read( 'wp-content/plugins/iarf-network/inc/api/class-personal-calendar-controller.php' );
$database = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php' );
$calendar_runtime = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php' );
$lms_notifications = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-notification-service.php' );
$events_repository = $read( 'wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php' );
$privacy = '';
foreach ( glob( $root . '/wp-content/plugins/iarf-network/inc/privacy/*.php' ) as $privacy_file ) {
    $privacy .= $read( substr( $privacy_file, strlen( $root ) + 1 ) );
}

$contracts = [
    'preferences use optimistic concurrency and bounded saved views' =>
        str_contains( $preferences, 'expected_revision' )
        && str_contains( $preferences, 'calendar_preferences_conflict' )
        && str_contains( $preferences, 'const MAX_VIEWS = 12' ),
    'timezone selection is IANA validated and aligns Events subscriptions through its owner boundary' =>
        str_contains( $preferences, 'iarf_canonical_iana_timezone(' )
        && str_contains( $preferences, 'IARF_Events_Repository::sync_actor_subscription_timezone' )
        && str_contains( $events_repository, 'sync_actor_subscription_timezone' ),
    'personal reminders are unique, indexed, exact-scheduled and revision guarded' =>
        str_contains( $reminders, 'UNIQUE KEY actor_item_lead' )
        && str_contains( $reminders, 'KEY due_status' )
        && str_contains( $reminders, 'as_schedule_single_action' )
        && str_contains( $reminders, '(int) $row->revision !== (int) $revision' )
        && str_contains( $reminders, 'row_matches_upsert' )
        && str_contains( $reminders, 'self::unschedule_row( $existing )' )
        && str_contains( $reminders, 'const MAX_DELIVERY_ATTEMPTS = 5' )
        && str_contains( $reminders, 'per-row/revision idempotency' ),
    'all three timed-reminder origins use the shared canonical identity' =>
        str_contains( $reminders, 'iarf_calendar_timed_delivery_identity' )
        && str_contains( $calendar_runtime, 'iarf_calendar_timed_delivery_identity' )
        && str_contains( $lms_notifications, 'iarf_calendar_timed_delivery_identity' ),
    'Events stores lead time independently and recurring subscriptions now persist timezone' =>
        str_contains( $database, 'remind_before int(11) NOT NULL DEFAULT 0' )
        && str_contains( $database, 'event_recipient_lead' )
        && preg_match( '/iarf_cal_reminder_subscriptions[\s\S]+timezone varchar\(100\)/', $database ) === 1,
    'source lifecycle changes reconcile or cancel reminders' =>
        str_contains( $database, "do_action('iarf_calendar_event_changed'" )
        && str_contains( $reminders, "'suspended'" )
        && str_contains( $reminders, "'cancelled'" ),
    'REST and MCP metadata expose actor-scoped preferences and reminders' =>
        str_contains( $controller, "'/members/me/calendar/preferences'" )
        && str_contains( $controller, "'/members/me/calendar/reminders'" )
        && str_contains( $controller, 'canonical source + start + lead + channel' ),
    'personal reminder data participates in export and erasure' =>
        str_contains( $privacy, 'iarf_personal_calendar_reminders' )
        && str_contains( $privacy, 'iarf_network_personal_calendar_preferences' )
        && str_contains( $privacy, 'as_unschedule_all_actions' ),
];

foreach ( $contracts as $name => $passed ) {
    calendar_workspace_assert( (bool) $passed, $name );
}

echo 'Personal calendar workspace tests passed (' . ( count( $contracts ) + 6 ) . " checks).\n";
