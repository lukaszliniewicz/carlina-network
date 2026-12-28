<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $path ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $path );
    if ( ! is_string( $contents ) ) {
        fwrite( STDERR, "Could not read {$path}.\n" );
        exit( 1 );
    }
    return $contents;
};

$calendar = $read( 'wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php' );
$reminders = $read( 'wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php' );
$meetings = $read( 'wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$lms = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$events = $read( 'wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php' );
$tasks = $read( 'wp-content/plugins/iarf-network/inc/services/class-personal-calendar-task-provider-registry.php' );

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Personal calendar projection contract failed: {$message}\n" );
        exit( 1 );
    }
};

$assert( str_contains( $calendar, 'IARF_Meetings_Service::calendar_rows_for_user' ), 'calendar aggregation must pass the actor into meeting projection' );
$assert( str_contains( $meetings, 'calendar_rows_for_user' ) && str_contains( $meetings, 'm.created_by' ), 'meeting projection must include creator-owned meetings' );
$assert( str_contains( $meetings, "'invited', 'accepted', 'active'" ), 'meeting projection must restrict participant rows to valid invitation statuses' );
$assert( str_contains( $lms, 'IARF_LMS_Published_Snapshot_Reader::leaf_rows( $snapshot )' ) && ! str_contains( $lms, 'FROM {$wpdb->prefix}iarf_lms_syllabus s' ), 'LMS projection must read published leaf rows (no repeated parent rows, no working rows)' );
$assert( str_contains( $events, "e.event_type = 'parent'" ) && str_contains( $events, 'occurrence.parent_id = e.id' ), 'personal event rows must omit Calendar repeated-session wrappers' );
$assert( str_contains( $calendar, "'personal_event_id'" ) && str_contains( $calendar, "'reminder_supported' => true" ), 'personal projections must expose owner actions and reminder support' );
$assert( str_contains( $calendar, "'reminder_supported' => false" ) && str_contains( $calendar, "'task_deadlines'" ), 'task projections must be visible but not reminder-enabled' );
$assert( str_contains( $calendar, 'event|meeting|course|personal' ) && str_contains( $calendar, '^task:' ), 'export validation must accept personal and task identities' );
$assert( str_contains( $calendar, "'capabilities'    => array( 'task_deadlines'" ), 'task provider availability must be explicit in calendar metadata' );
$assert( str_contains( $reminders, "iarf_personal_calendar_event_changed" ) && str_contains( $reminders, 'reconcile_item_rows' ), 'private event changes must reconcile reminders by item key' );
$assert( str_contains( $reminders, "personal):\\d+" ), 'reminders must resolve private personal item IDs' );
$assert( str_contains( $tasks, 'register_provider' ) && str_contains( $tasks, 'list_for_range' ), 'task deadlines must use an explicit optional provider contract' );
$assert( str_contains( $tasks, "array( 'open', 'in_progress' )" ), 'task providers must filter to open and in-progress work' );

// The export and reminder routes validate item IDs with the services' own patterns, so a
// personal event, a private meeting or a provider task the app offers is not refused at the
// route (both routes once accepted only event, meeting and course IDs).
$controller = $read( 'wp-content/plugins/iarf-network/inc/api/class-personal-calendar-controller.php' );
$assert(
    str_contains( $controller, "'pattern' => IARF_Personal_Calendar_Service::EXPORT_ITEM_ID_PATTERN" )
        && str_contains( $controller, "'pattern' => IARF_Personal_Calendar_Reminder_Service::ITEM_ID_PATTERN" ),
    'the export and reminder routes must validate with the services\' patterns'
);
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );
require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-personal-calendar-reminder-service.php';
// As rest_validate_json_schema_pattern() applies a schema pattern.
$rest_matches = static function ( string $pattern, string $value ): bool {
    return 1 === preg_match( '#' . str_replace( '#', '\\#', $pattern ) . '#u', $value );
};
$export = IARF_Personal_Calendar_Service::EXPORT_ITEM_ID_PATTERN;
foreach ( [ 'event:12', 'meeting:3', 'course:7', 'personal:41', 'personal-meeting:9', 'task:pandatask:board-4.task_18', 'task:group-contacts:contact-2' ] as $id ) {
    $assert( $rest_matches( $export, $id ), "export must accept {$id}" );
}
foreach ( [ 'event:', 'event:12x', 'personal-event:4', 'task:Pandatask:1', 'task:pandatask:', 'other:1', ' event:1' ] as $id ) {
    $assert( ! $rest_matches( $export, $id ), "export must refuse {$id}" );
}
$reminder = IARF_Personal_Calendar_Reminder_Service::ITEM_ID_PATTERN;
foreach ( [ 'event:12', 'meeting:3', 'course:7', 'personal:41', 'personal-meeting:9' ] as $id ) {
    $assert( $rest_matches( $reminder, $id ), "reminders must accept {$id}" );
}
foreach ( [ 'task:pandatask:1', 'task:group-contacts:contact-2', 'personal-meeting:', 'event:1:2' ] as $id ) {
    $assert( ! $rest_matches( $reminder, $id ), "reminders must refuse {$id}" );
}

echo "Personal calendar projection contract passed (" . 36 . " checks).\n";
