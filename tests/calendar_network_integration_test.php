<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $path ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $path );
    if ( false === $contents ) {
        fwrite( STDERR, "Cannot read {$path}.\n" );
        exit( 1 );
    }
    return $contents;
};

$module = $read( 'wp-content/plugins/iarf-network/inc/modules/events/class-events-module.php' );
$repository = $read( 'wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php' );
$events_service = $read( 'wp-content/plugins/iarf-network/inc/modules/events/class-events-service.php' );
$calendar = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php' );
$database = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php' );
$events_controller = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-events-controller.php' );
$admin = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-admin.php' );
$personal = $read( 'wp-content/plugins/iarf-network/inc/services/class-personal-calendar-service.php' );
$personal_controller = $read( 'wp-content/plugins/iarf-network/inc/api/class-personal-calendar-controller.php' );
$meetings = $read( 'wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$meeting_calendar = $read( 'wp-content/plugins/iarf-network/inc/services/class-meeting-calendar-service.php' );
$lms = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php' );
$mcp = $read( 'wp-content/plugins/iarf-network/inc/class-mcp-server.php' );
$seo = $read( 'wp-content/plugins/iarf-network/inc/seo-handler.php' );
$privacy = '';
foreach ( glob( $root . '/wp-content/plugins/iarf-network/inc/privacy/*.php' ) as $privacy_file ) {
    $privacy .= $read( substr( $privacy_file, strlen( $root ) + 1 ) );
}
$access_policy = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php' );
$group_events_api = $read( 'frontend/src/api/events.ts' );
$group_events_ui = $read( 'frontend/src/features/groups/pages/GroupEvents.tsx' );
$group_roster_ui = $read( 'frontend/src/features/groups/pages/GroupRoster.tsx' );

$plugin_root = $root . '/wp-content/plugins/iarf-network';
$calendar_root = $plugin_root . '/inc/modules/events/calendar';
$embedded_calendar_php = '';
$calendar_iterator = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator( $calendar_root, FilesystemIterator::SKIP_DOTS ),
        static function ( SplFileInfo $current ): bool {
            return ! $current->isDir() || ! in_array( $current->getFilename(), [ 'node_modules', 'vendor' ], true );
        }
    )
);
foreach ( $calendar_iterator as $file ) {
    if ( ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) continue;
    // Protected media owns an audit of LMS references; tests/calendar_media_retention_guard_test.php
    // asserts that audit directly, so it is the only Calendar file exempt from this scan.
    if ( str_contains( str_replace( '\\', '/', $file->getPathname() ), '/includes/class-iarf-cal-protected-media.php' ) ) continue;
    $embedded_calendar_php .= "\n" . file_get_contents( $file->getPathname() );
}

$calendar_table_couplings = [];
$calendar_table_pattern = '/iarf_cal_(?:events|notifications|tags|event_tags|categories|organisers|organiser_types|widgets|subscriptions|reminder_subscriptions|rosters|roster_items)/';
$plugin_iterator = new RecursiveIteratorIterator(
    new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator( $plugin_root . '/inc', FilesystemIterator::SKIP_DOTS ),
        static function ( SplFileInfo $current ): bool {
            return ! $current->isDir() || ! in_array( $current->getFilename(), [ 'node_modules', 'vendor' ], true );
        }
    )
);
foreach ( $plugin_iterator as $file ) {
    if ( ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) continue;
    $normalized = str_replace( '\\', '/', $file->getPathname() );
    if ( str_contains( $normalized, '/inc/modules/events/' ) ) continue;
    $contents = file_get_contents( $file->getPathname() );
    if ( preg_match( $calendar_table_pattern, (string) $contents ) ) {
        $calendar_table_couplings[] = substr( $normalized, strlen( str_replace( '\\', '/', $root ) ) + 1 );
    }
}
sort( $calendar_table_couplings );
// The two LMS services declare LMS-to-Calendar couplings (commits 89e47ab3, 36951573) and are
// covered by tests/lms_calendar_image_reconciliation_test.php and
// tests/lms_calendar_publication_preservation_test.php.
// uninstall-tables.php names every table of the plugin for deletion and reads none.
$allowed_operational_backup_couplings = [
    'wp-content/plugins/iarf-network/inc/lms/services/class-calendar-image-reconciliation-service.php',
    'wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php',
    'wp-content/plugins/iarf-network/inc/uninstall-tables.php',
];

$tables = [
    'iarf_cal_events',
    'iarf_cal_notifications',
    'iarf_cal_tags',
    'iarf_cal_event_tags',
    'iarf_cal_categories',
    'iarf_cal_organisers',
    'iarf_cal_organiser_types',
    'iarf_cal_widgets',
    'iarf_cal_subscriptions',
    'iarf_cal_reminder_subscriptions',
    'iarf_cal_rosters',
    'iarf_cal_roster_items',
];

$checks = [
    'the Network runs Calendar unless a site switches it off, and no longer arbitrates with a standalone plugin' =>
        str_contains( $module, "const OWNER_NETWORK = 'network'" )
        && str_contains( $module, "const OWNER_DISABLED = 'disabled'" )
        && ! str_contains( $module, 'standalone_is_active' ),
    'Events persistence and application services remain inside the module boundary' =>
        str_contains( $module, "require_once __DIR__ . '/class-events-repository.php'" )
        && str_contains( $module, "require_once __DIR__ . '/class-events-service.php'" )
        && str_contains( $repository, 'final class IARF_Events_Repository' )
        && str_contains( $events_service, 'final class IARF_Events_Service' ),
    'runtime consumers outside Events do not query Calendar tables directly' =>
        $calendar_table_couplings === $allowed_operational_backup_couplings,
    'embedded Calendar does not query LMS or Meetings tables directly' =>
        ! str_contains( $embedded_calendar_php, 'iarf_lms_' )
        && ! str_contains( $embedded_calendar_php, 'iarf_group_meetings' ),
    'all twelve historical Calendar tables remain source-compatible' =>
        count( array_filter( $tables, static fn( string $table ): bool => str_contains( $database, $table ) ) ) === count( $tables ),
    'historical public shortcode, event URL, ICS, and cron contracts remain registered' =>
        str_contains( $calendar, "add_shortcode('iarf-calendar'" )
        && str_contains( $calendar, "'iarf_cal_event'" )
        && str_contains( $calendar, "'iarf_cal_ics_export'" )
        && str_contains( $calendar, "'iarf_cal_send_notifications_cron'" ),
    'public save actions target the actor-scoped Network route' =>
        str_contains( $calendar, "rest_url('iarf/v1/members/me/calendar/saved/')" )
        && str_contains( $calendar, "'saved_event_ids'" ),
    'personal calendar combines group meetings, LMS sessions, and saved Calendar events' =>
        str_contains( $personal, 'meeting_rows(' )
        && str_contains( $personal, 'syllabus_rows(' )
        && str_contains( $personal, 'saved_event_ids(' ),
    'personal aggregation reads sibling domains through their owning services' =>
        str_contains( $personal, 'IARF_Meetings_Service::calendar_rows_for_groups' )
        && str_contains( $personal, 'IARF_Course_Service::calendar_rows_for_courses' )
        && str_contains( $personal, 'IARF_LMS_Access_Policy::calendar_courses_for_user' )
        && ! str_contains( $personal, 'iarf_group_meetings' )
        && ! str_contains( $personal, 'iarf_lms_' ),
    'personal calendar deduplicates by linkage and stable source identity' =>
        str_contains( $personal, 'calendar_event_id_or_source_reference' )
        && str_contains( $personal, "'iarf_meeting:'" )
        && str_contains( $personal, "'iarf_lms:'" ),
    'personal calendar transport is current-actor scoped and private-cache safe' =>
        str_contains( $personal_controller, "'/members/me/calendar'" )
        && str_contains( $personal_controller, "get_current_user_id()" )
        && str_contains( $personal_controller, "'Cache-Control', 'no-store, private'" ),
    'personal calendar exports selected ICS items and exposes a revocable token feed' =>
        str_contains( $personal_controller, "'/members/me/calendar/export'" )
        && str_contains( $personal_controller, "'/members/me/calendar/feed'" )
        && str_contains( $personal_controller, "'/calendar/feed/" )
        && str_contains( $personal_controller, 'serve_ics_response' )
        && str_contains( $personal, 'calendar_to_ics' )
        && str_contains( $personal, 'REFRESH-INTERVAL;VALUE=DURATION:PT6H' )
        && str_contains( $personal, 'hash_equals' )
        && str_contains( $personal, 'google_calendar_url' ),
    'calendar feed visibility is evaluated for its owner instead of the anonymous fetcher' =>
        str_contains( $database, 'user_can_view_event' )
        && str_contains( $database, 'user_has_member_access' )
        && str_contains( $personal, 'IARF_Cal_Database::user_can_view_event( $event, $user_id )' ),
    'meeting projections carry stable source identity and use the in-process Events boundary' =>
        str_contains( $meeting_calendar, "'source_type' => 'iarf_meeting'" )
        && str_contains( $meeting_calendar, "'source_sync' => true" )
        && str_contains( $meeting_calendar, 'IARF_Events_Service::dispatch_request' )
        && str_contains( $meetings, '( new IARF_Meeting_Calendar_Service() )->sync' ),
    'LMS projections use the same in-process Events boundary' =>
        str_contains( $lms, "'source_type' => 'iarf_lms'" )
        && str_contains( $lms, 'IARF_Events_Service::dispatch_request' )
        && ! preg_match( '/rest_do_request\\([^;]*iarf-cal\\/v1/s', $lms ),
    'Calendar validates both LMS and meeting source owners' =>
        str_contains( $events_controller, 'current_user_can_manage_meeting_source' )
        && str_contains( $events_controller, "array('iarf_lms', 'iarf_meeting')" )
        && str_contains( $access_policy, 'can_manage_course_id' )
        && str_contains( $meetings, 'can_manage_calendar_source' ),
    'Network admin owns events, taxonomies, subscribers, shortcodes, and settings' =>
        str_contains( $admin, "add_menu_page(\n                esc_html( iarf_network_name() )" )
        && str_contains( $admin, "'Calendar Shortcodes'" )
        && str_contains( $admin, "'Event Subscribers'" ),
    'MCP exposes Calendar routes plus dedicated ownership guidance' =>
        str_contains( $mcp, "'/iarf-cal/v1/'" )
        && str_contains( $mcp, "'iarf://calendar/guidance'" )
        && str_contains( $mcp, 'calendar_guide_resource' ),
    'private workspace calendar is noindexed at metadata and HTTP-header layers' =>
        str_contains( $seo, "'network/calendar'" )
        && str_contains( $seo, 'iarf_site_is_private_workspace_path' )
        && str_contains( $seo, '(?:calendar|tours)' )
        && str_contains( $seo, 'X-Robots-Tag: noindex, nofollow' )
        && str_contains( $seo, "\$document['canonical'] = ''" ),
    'Calendar preferences, subscriptions, notifications, and roster participation have privacy lifecycle coverage' =>
        str_contains( $privacy, 'export_calendar' )
        && str_contains( $privacy, 'erase_calendar' )
        && str_contains( $privacy, 'iarf_network_saved_calendar_events' )
        && str_contains( $privacy, 'iarf_network_calendar_feed' )
        && str_contains( $repository, "'reminder_subscriptions'" )
        && str_contains( $repository, "'notifications'" )
        && str_contains( $repository, "'roster_items'" ),
    'roster privacy matching and saved-event bootstrap use bounded exact identities' =>
        substr_count( $repository, 'participants REGEXP %s' ) === 2
        && str_contains( $repository, 'participant_identity_pattern' )
        && str_contains( $calendar, "array_slice(\n            array_values(array_unique" )
        && str_contains( $calendar, "\n            500\n        );" ),
    'group Events uses the bounded Calendar collection contract and exposes request failures' =>
        str_contains( $group_events_api, 'per_page: 100' )
        && ! str_contains( $group_events_api, 'per_page: -1' )
        && str_contains( $group_events_ui, 'Group events could not be loaded' )
        && str_contains( $group_events_ui, 'isError' ),
    'roster-plan navigation is keyboard-native and keeps deletion as a separate labelled action' =>
        str_contains( $group_roster_ui, 'onClick={() => setActiveContainerId(c.id)}' )
        && str_contains( $group_roster_ui, 'focus-visible:ring-2' )
        && 1 === preg_match( '/aria-label=\{sprintf\(\s*(?:\/\*[^*]*\*\/\s*)?__\(\'Delete %s\', \'iarf-network\'\),\s*c\.name,?\s*\)\}/', $group_roster_ui ),
];

$failures = [];
foreach ( $checks as $name => $passed ) {
    if ( ! $passed ) $failures[] = $name;
}

if ( $failures ) {
    fwrite( STDERR, "Calendar Network integration contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Calendar Network integration contract passed (' . count( $checks ) . " checks).\n";
