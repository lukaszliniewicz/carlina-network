<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $relative ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $relative );
    if ( false === $contents ) {
        fwrite( STDERR, "Cannot read {$relative}.\n" );
        exit( 1 );
    }
    return $contents;
};

$plugin = $read( 'wp-content/plugins/iarf-network/iarf-network.php' );
$activity = $read( 'wp-content/plugins/iarf-network/inc/services/class-activity-service.php' );
foreach ( [
    'trait-activity-topic-endpoints.php',
    'trait-activity-write-operations.php',
    'trait-activity-poll-edit.php',
    'trait-activity-moderation-subscriptions.php',
    'trait-activity-content-tools.php',
] as $activity_trait ) {
    $activity .= "\n" . $read( 'wp-content/plugins/iarf-network/inc/services/activity/traits/' . $activity_trait );
}
$avatar = $read( 'wp-content/plugins/iarf-network/inc/services/class-user-avatar-media-service.php' );
$registry = $read( 'wp-content/plugins/iarf-network/inc/services/class-media-registry.php' );
$events = $read( 'wp-content/plugins/iarf-network/inc/modules/events/class-events-repository.php' );
$course = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$course_drafts = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
$course_projection = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$meetings = $read( 'wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$buddypress = $read( 'wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-buddypress.php' );
$front_door = $read( 'wp-content/plugins/iarf-network/inc/services/class-buddypress-front-door.php' );
$notifications = $read( 'wp-content/plugins/iarf-network/inc/notifications/core.php' );

$checks = [
    'plugin declares its WordPress and PHP compatibility floor' =>
        str_contains( $plugin, 'Requires at least: 6.9' )
        && str_contains( $plugin, 'Requires PHP: 8.3' ),
    'plugin declares BuddyPress as a required dependency' =>
        str_contains( $plugin, 'Requires Plugins: buddypress' ),
    'media registry has request-local object, reference, and variant caches' =>
        str_contains( $registry, 'private static $objects_by_id' )
        && str_contains( $registry, 'private static $references_by_object' )
        && str_contains( $registry, 'private static $variants_by_object' ),
    'media registry primes UUID objects and delivery dependencies in batches' =>
        str_contains( $registry, 'function prime_objects_by_uuid' )
        && str_contains( $registry, 'self::prime_references( $object_ids )' )
        && str_contains( $registry, 'self::prime_variants( $object_ids, $profiles )' ),
    'media registry invalidates read caches after writes' =>
        str_contains( $registry, 'function invalidate_object_cache' )
        && str_contains( $registry, 'unset( self::$references_by_object[ $object_id ] )' )
        && str_contains( $registry, 'unset( self::$variants_by_object[ $object_id ][ $profile ] )' ),
    'avatar service primes user metadata and canonical media in one projection' =>
        str_contains( $avatar, 'function prime_user_avatars' )
        && str_contains( $avatar, "update_meta_cache( 'user', \$user_ids )" )
        && str_contains( $avatar, 'IARF_Media_Registry::prime_objects_by_uuid' ),
    'activity topic projections prime author and latest-reply avatars' =>
        substr_count( $activity, 'prime_user_avatars(' ) >= 6
        && str_contains( $activity, "wp_list_pluck( \$latest_rows, 'user_id' )" ),
    'activity thread projection primes the whole comment tree once' =>
        str_contains( $activity, 'function activity_tree_user_ids' )
        && str_contains( $activity, 'format_activity_tree_for_response( $child, false )' ),
    'Events repository caches table discovery and batches start-date reads' =>
        str_contains( $events, 'private static $table_exists_cache' )
        && str_contains( $events, 'function event_start_dates' )
        && str_contains( $events, 'WHERE id IN (' ),
    'course projection uses one Calendar start-date batch' =>
        str_contains( $course_projection, 'IARF_Events_Repository::event_start_dates( $calendar_event_ids )' )
        && ! str_contains( $course_projection, 'IARF_Events_Repository::event_start_date( $item->calendar_event_id )' ),
    'course projection batches Free Library version hydration' =>
        str_contains( $course_projection, 'function library_versions_for_ids( array $ids )' )
        && str_contains( $course_projection, "WHERE id IN (%s)\", implode( ',', array_fill( 0, count( \$version_ids ), '%d' ) )" )
        && str_contains( $course_projection, '$library_versions[ $media_version_id ]->original_filename' )
        && str_contains( $course_projection, '$library_versions[ $subtitle_version_id ]->original_filename' )
        && ! str_contains( $course_projection, 'free_library_item_versions WHERE id = %d' ),
    'Calendar projection value lists are sized to the ID list and bound or sanitised' =>
        str_contains( $course_projection, "array_fill( 0, count( \$course_ids ), '%d' )" )
        && str_contains( $course_projection, 'WHERE course_id IN (%s)' )
        && ! str_contains( $course_projection, "implode( ',', \$course_ids )" )
        && str_contains( $meetings, "array_map( 'absint', \$group_ids )" )
        && str_contains( $meetings, "'m.group_id IN (' . implode( ',', \$group_ids ) . ')'" )
        && strpos( $meetings, "array_map( 'absint', \$group_ids )" ) < strpos( $meetings, "'m.group_id IN (' . implode( ',', \$group_ids ) . ')'" ),
    'draft syllabus writes leave provider mutations to the publication saga' =>
        ! str_contains( $course, '$perform_external_sync' )
        && ! str_contains( $course, '$zoom_client' )
        && ! str_contains( $course_drafts, '$perform_external_sync' )
        && ! str_contains( $course_drafts, '$zoom_client' )
        && str_contains( $course_drafts, 'only after an explicit candidate publication request' ),
    'poll option validation safely normalizes non-string request values' =>
        substr_count( $activity, 'return trim( (string) $option );' ) >= 2
        && substr_count( $activity, "return '' !== \$option;" ) >= 2,
    'the group roster is a screen of the app, and its old addresses lead there' =>
        str_contains( $front_door, "'meetings', 'roster'" )
        && ! str_contains( $buddypress, 'IARF_Cal_BP_Roster_Extension' ),
    'Calendar activity delegates notifications to the shared asynchronous pipeline' =>
        str_contains( $buddypress, "do_action( 'iarf_new_activity', (int) \$activity_id )" )
        && ! str_contains( $buddypress, 'function iarf_cal_send_group_event_bp_notifications' ),
    'shared in-app notification formatting preserves Calendar event semantics' =>
        str_contains( $notifications, "\$activity->type === 'iarf_cal_new_event'" )
        && str_contains( $notifications, "posted a new event in" )
        && str_contains( $notifications, "\$link = \$activity->primary_link" ),
];

$failures = [];
foreach ( $checks as $name => $passed ) {
    if ( ! $passed ) $failures[] = $name;
}

if ( $failures ) {
    fwrite( STDERR, "Backend review contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Backend review contract passed (' . count( $checks ) . " checks).\n";
