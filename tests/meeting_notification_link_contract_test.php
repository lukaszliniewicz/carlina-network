<?php

declare(strict_types=1);

$root = dirname( __DIR__ );

function meeting_notification_link_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['meeting_notification_link_passes'] = $passes;
}

$read = static function( string $path ) use ( $root ): string {
    $source = file_get_contents( $root . '/' . $path );
    if ( ! is_string( $source ) ) {
        fwrite( STDERR, "FAIL: could not read {$path}\n" );
        exit( 1 );
    }
    return $source;
};

$meetings = $read( 'wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$notifications = $read( 'wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php' );
$notification_core = $read( 'wp-content/plugins/iarf-network/inc/notifications/core.php' );
$audience = $read( 'wp-content/plugins/iarf-network/inc/notifications/audience.php' );
$delivery = $read( 'wp-content/plugins/iarf-network/inc/notifications/delivery.php' );

meeting_notification_link_assert(
    str_contains( $notifications, '$bp_action = \'new_at_mention\', $link_override = \'\'' )
        && str_contains( $notifications, '$link_override !== \'\'' )
        && str_contains( $notifications, 'esc_url_raw( $link_override )' ),
    'generic cohort notifications accept an optional canonical link override without changing existing callers'
);

meeting_notification_link_assert(
    str_contains( $meetings, 'private function meeting_invitation_url' )
        && str_contains( $meetings, "'/network/groups/'" )
        && str_contains( $meetings, "'/meetings/'" )
        && str_contains( $meetings, "'/scheduling'" ),
    'meeting invitations build an exact meeting deep link and prefer scheduling for an open meeting poll'
);

meeting_notification_link_assert(
    str_contains( $meetings, "'meeting_invite'," )
        && str_contains( $meetings, '$this->meeting_invitation_url( $meeting )' ),
    'participant invitations pass the canonical meeting URL to the notification dispatcher'
);

meeting_notification_link_assert(
    str_contains( $notification_core, "'meeting_invite' === \$action" )
        && str_contains( $notification_core, "bp_activity_get_meta( (int) \$activity->id, 'iarf_meeting_id', true )" )
        && str_contains( $notification_core, "'/network/groups/'" )
        && str_contains( $notification_core, "'/meetings/'" )
        && str_contains( $notification_core, "'/scheduling'" ),
    'in-app meeting invitation notifications resolve to the exact meeting instead of the generic activity route'
);

meeting_notification_link_assert(
    str_contains( $notifications, "\$is_meeting_invite = \$bp_action === 'meeting_invite';" )
        && str_contains( $notifications, "\$display_title = __( 'Meeting invitation'," )
        && str_contains( $notifications, "'Open scheduling poll'" )
        && str_contains( $notifications, "'View meeting'" ),
    'meeting invitation emails use meeting-specific presentation and CTA text instead of mention copy'
);

meeting_notification_link_assert(
    str_contains( $audience, "bp_activity_get_meta( (int) \$root_activity_id, 'iarf_meeting_id', true )" )
        && str_contains( $audience, 'iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id )' ),
    'notification audience checks recognize exact meeting-only participants'
);

meeting_notification_link_assert(
    str_contains( $delivery, 'function iarf_meeting_invitation_delivery_identity' )
        && str_contains( $delivery, "'source_type'     => 'meeting_invite'" )
        && str_contains( $delivery, "'source_id'       => \$participant_record_id" )
        && str_contains( $meetings, '$new_participant_record_ids' )
        && str_contains( $meetings, 'iarf_meeting_invitation_delivery_identity( (int) $meeting->id, $participant_record_id )' ),
    'each explicit invitation uses its participant-row occurrence rather than the meeting activity ledger identity'
);

meeting_notification_link_assert(
    str_contains( $notifications, "\$delivery_preference_context = \$is_meeting_invite ? 'transactional' : 'activity';" )
        && str_contains( $notifications, "\$delivery_preference_group_id = \$is_meeting_invite ? 0 : \$group_id;" )
        && substr_count( $notifications, 'iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id' ) >= 3,
    'meeting invitations use direct-notification preferences and a distinct ledger identity across all channels'
);

meeting_notification_link_assert(
    str_contains( $notifications, "'allow_duplicate'   => \$is_meeting_invite" )
        && str_contains( $notifications, "'meeting-invite-' . (int) \$delivery_source_id" ),
    'in-app reinvitations and push messages use invitation occurrence semantics rather than activity deduplication'
);

meeting_notification_link_assert(
    str_contains( $notifications, '$target_ids = $is_meeting_invite' )
        && str_contains( $notifications, ': iarf_notification_filter_audience_candidates(' )
        && ! str_contains( $notifications, 'excluded_users' ),
    'explicit meeting invitations use the meeting participant set rather than stale activity audience or mention exclusions'
);

echo 'Meeting notification link contracts passed (' . (int) $GLOBALS['meeting_notification_link_passes'] . " assertions).\n";
