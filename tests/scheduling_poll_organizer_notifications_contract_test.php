<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $path ) use ( $root ): string {
    $source = file_get_contents( $root . '/' . $path );
    if ( false === $source ) {
        fwrite( STDERR, "Could not read {$path}.\n" );
        exit( 1 );
    }
    return $source;
};

$prefs = $read( 'wp-content/plugins/iarf-network/inc/notifications/preferences.php' );
$member_controller = $read( 'wp-content/plugins/iarf-network/inc/api/class-member-controller.php' );
$polls_core = $read( 'wp-content/plugins/iarf-network/inc/polls-core.php' );
$polls_service = $read( 'wp-content/plugins/iarf-network/inc/services/class-polls-service.php' );
$notification_service = $read( 'wp-content/plugins/iarf-network/inc/services/class-scheduling-poll-notification-service.php' );
$notification_core = $read( 'wp-content/plugins/iarf-network/inc/notifications/core.php' );
$loader = $read( 'wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );
$submit_start = strpos( $polls_service, 'public function submit_scheduler_response(' );
$submit_end = strpos( $polls_service, 'private function save_scheduler_response_locked(', $submit_start );
$submit_body = substr( $polls_service, $submit_start, $submit_end - $submit_start );

$checks = [
    'notification preferences migrated to v8' => str_contains( $prefs, 'IARF_NOTIFICATION_PREFERENCES_VERSION = 8' ),
    'organiser email defaults on' => preg_match( "/'scheduling_poll_organizer'\s*=>\s*\[[\s\S]*'email_enabled'\s*=>\s*true/", $prefs ) === 1,
    'organiser in-app defaults on' => preg_match( "/'scheduling_poll_organizer'\s*=>\s*\[[\s\S]*'in_app_enabled'\s*=>\s*true/", $prefs ) === 1,
    'organiser push defaults off' => preg_match( "/'scheduling_poll_organizer'\s*=>\s*\[[\s\S]*'push_enabled'\s*=>\s*false/", $prefs ) === 1,
    'organiser preferences are independently resolvable' => str_contains( $prefs, 'iarf_notification_scheduling_poll_organizer_channel_is_enabled' ),
    'organiser preferences are exposed in REST schema' => str_contains( $member_controller, "'scheduling_poll_organizer' => [" )
        && str_contains( $member_controller, 'one summary per poll per hour' ),
    'poll schema installs durable response-event table' => str_contains( $polls_core, "IARF_ACTIVITY_POLLS_DB_VERSION = '1.6.0'" )
        && str_contains( $polls_core, 'iarf_scheduling_poll_response_events' )
        && str_contains( $polls_core, 'immediate_dispatched_at datetime DEFAULT NULL' )
        && str_contains( $polls_core, 'email_due_at datetime NOT NULL' )
        && str_contains( $polls_core, 'email_batched_at datetime DEFAULT NULL' ),
    'notification event rows do not store availability selections' => ! str_contains( $notification_service, 'selected_options' ),
    'email aggregation window is one hour' => str_contains( $notification_service, 'EMAIL_WINDOW_SECONDS = HOUR_IN_SECONDS' ),
    'same organiser and poll reuse one open email window' => str_contains( $notification_service, 'email_due_at > %s' )
        && str_contains( $notification_service, 'ORDER BY event_id ASC LIMIT 1' ),
    'organiser self-actions are suppressed' => str_contains( $notification_service, '$actor_user_id === $organizer_user_id' ),
    'immediate push and in-app use the delivery ledger' => str_contains( $notification_service, "'scheduling_poll_response'" )
        && str_contains( $notification_service, "'push'" )
        && str_contains( $notification_service, "'in_app'" )
        && str_contains( $notification_service, 'iarf_notification_deliver_once' ),
    'hourly email roll-up uses its own ledger identity' => str_contains( $notification_service, "'scheduling_poll_response_digest'" )
        && str_contains( $notification_service, "'View Scheduling Poll'" ),
    'hourly email roll-up uses the dedicated scheduling poll stream' => str_contains( $notification_service, "'stream' => 'scheduling_poll'" )
        && ! str_contains( $notification_service, "'stream' => 'digest'" ),
    'closed or called polls suppress stale email roll-ups' => str_contains( $notification_service, "SELECT status FROM {\$wpdb->prefix}iarf_polls" )
        && str_contains( $notification_service, "'open' !== (string) \$poll_status" ),
    'meeting-owned response links deep-link to scheduling' => str_contains( $notification_service, "'/meetings/' . \$meeting_id . '/scheduling'" ),
    'standalone group poll links target the poll workspace' => str_contains( $notification_service, "'/polls?poll_id=' . \$poll_id" ),
    'new response writes are checked before event emission' => str_contains( $polls_service, '$written = $wpdb->insert' )
        && str_contains( $polls_service, "response_write_failed" )
        && str_contains( $submit_body, '$this->with_locked_scheduler_poll(' )
        && preg_match( '/if\s*\(\s*is_wp_error\(\s*\$saved\s*\)\s*\)\s*return\s+\$saved;[\s\S]*record_response_event/', $submit_body ) === 1,
    'updated response writes are checked before event emission' => str_contains( $polls_service, '$written = $wpdb->update' ),
    'authenticated participant names are canonical' => preg_match( '/\$participant_name\s*=\s*bp_core_get_user_displayname\(\s*(?:\(int\)\s*)?\$user_id\s*\)/', $polls_service ) === 1,
    'unchanged response resubmissions are quiet' => str_contains( $polls_service, '$existing_selected === $selected_for_compare' ),
    'response deletion is checked and snapshots participant before deleting' => str_contains( $polls_service, "response_not_found" )
        && str_contains( $polls_service, "response_delete_failed" )
        && str_contains( $polls_service, "'deleted'" ),
    'response events include current response count' => substr_count( $polls_service, 'SELECT COUNT(*) FROM {$this->responses_table()} WHERE poll_id = %d' ) >= 2,
    'in-app formatter understands scheduling response events' => str_contains( $notification_core, "'scheduling_poll_response' === \$action" )
        && str_contains( $notification_core, 'IARF_Scheduling_Poll_Notification_Service::event_text' ),
    'notification service is loaded and hooks registered' => str_contains( $loader, "class-scheduling-poll-notification-service.php" )
        && str_contains( $loader, 'IARF_Scheduling_Poll_Notification_Service::register_hooks()' ),
    'sweeper recovers immediate and due email work' => str_contains( $notification_service, 'sweep_due_email' )
        && str_contains( $notification_service, 'immediate_dispatched_at IS NULL' )
        && str_contains( $notification_service, 'email_batched_at IS NULL AND email_due_at <= %s' ),
];

$failures = array_keys( array_filter( $checks, static fn( bool $passed ): bool => ! $passed ) );
if ( $failures ) {
    fwrite( STDERR, "Scheduling poll organiser notification contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Scheduling poll organiser notification contract passed (' . count( $checks ) . " checks).\n";
