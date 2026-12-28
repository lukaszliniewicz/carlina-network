<?php
/**
 * Calendar and meeting code that was removed, or was already gone when the tidy began, stays gone: the old derivative
 * queue, the Calendar helpers nothing called, the embed's unread keys, and the planning code of the old roster screens.
 * The check reads the source, as the other contract tests do, so no WordPress is needed.
 */

declare(strict_types=1);

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
$read = static fn( string $relative ): string => (string) file_get_contents( $root . '/' . $relative );

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Calendar removed-code test failed: {$message}\n" );
        exit( 1 );
    }
};

$declares = static fn( string $source, string $name ): bool => (bool) preg_match( '/function\s+' . preg_quote( $name, '/' ) . '\s*\(/', $source );

$database = $read( 'inc/modules/events/calendar/includes/class-iarf-cal-database.php' );
foreach ( array( 'get_events', 'restore_event', 'unsubscribe_user', 'unsubscribe_reminder_user' ) as $name ) {
    $assert( ! $declares( $database, $name ), "the calendar database class still declares {$name}()" );
}

$meetings = $read( 'inc/services/class-meetings-service.php' );
foreach ( array( 'update_meeting_activity', 'cron_process_artifact_derivatives', 'process_artifact_derivative_queue', 'sanitize_ics_field' ) as $name ) {
    $assert( ! $declares( $meetings, $name ), "the meetings service still declares {$name}()" );
}

$media = $read( 'inc/services/class-meeting-artifact-media-service.php' );
foreach ( array( 'process_artifact_derivative_queue', 'schedule_artifact_processing_event', 'remove_artifact_from_queue', 'cron_process_artifact_derivatives' ) as $name ) {
    $assert( ! $declares( $media, $name ), "the media service still declares {$name}()" );
}
foreach ( array( 'ARTIFACT_DERIVATIVE_QUEUE_OPTION', 'ARTIFACT_DERIVATIVE_CRON_HOOK', 'process-meeting-derivatives' ) as $marker ) {
    $assert( ! str_contains( $media, $marker ), "the media service still mentions {$marker}" );
}

$embed = $read( 'inc/modules/events/calendar/includes/class-iarf-cal-worship-embed.php' );
foreach ( array( "'empty_state'", "'no_store'", 'iarf_cal_worship_directory_url' ) as $marker ) {
    $assert( ! str_contains( $embed, $marker ), "the worship embed still sends or filters {$marker}" );
}

foreach ( array( 'inc/modules/events/calendar/src/js/roster.js', 'inc/modules/events/calendar/src/js/modules/planning-admin.js', 'inc/modules/events/calendar/includes/class-iarf-cal-roster-display.php' ) as $gone ) {
    $assert( ! file_exists( $root . '/' . $gone ), "{$gone} is back" );
}

echo "Calendar removed-code test passed.\n";
