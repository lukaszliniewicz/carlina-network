<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-notification-catalogue.php';

function notification_catalogue_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Notification catalogue test failed: {$message}\n" );
        exit( 1 );
    }
}

notification_catalogue_assert( '1.0.0' === IARF_Notification_Catalogue::version(), 'catalogue version is not stable' );
notification_catalogue_assert( 1 === IARF_Notification_Catalogue::schema_version(), 'catalogue schema version is not v1' );
notification_catalogue_assert( [] === IARF_Notification_Catalogue::validate(), 'built-in catalogue must validate' );

$catalogue = IARF_Notification_Catalogue::all();
$events = array_keys( $catalogue );
notification_catalogue_assert( count( $events ) >= 25, 'baseline catalogue is missing cross-domain coverage' );
notification_catalogue_assert( count( $events ) === count( array_unique( $events ) ), 'catalogue event keys must be unique' );

foreach ( [
    'account.registration_received.v1',
    'account.approved_welcome.v1',
    'conversation.chat_message.v1',
    'activity.group_activity.v1',
    'activity.calendar_group_event_publication.v1',
    'calendar.category_publication.v1',
    'calendar.organizer_publication.v1',
    'reminder.calendar_event.v1',
    'reminder.personal_calendar.v1',
    'reminder.lms_timed_session.v1',
    'scheduling_poll.organizer_summary.v1',
    'digest.composite.v1',
    'operational_roster.submission.v1',
    'operational_roster.contact.v1',
    'operational_roster.guest_confirmation.v1',
    'operational_roster.reminder.v1',
    'lms.course_update.v1',
    'lms.course_discussion.v1',
    'lms.coursework_due.v1',
    'lms.coursework_result.v1',
    'lms.coursework_to_grade.v1',
    'lms.completion.v1',
    'lms.certificate.v1',
    'tasks.pandatask.v1',
    'security.reserved.v1',
    'newsletter.editorial.v1',
] as $event ) {
    notification_catalogue_assert( IARF_Notification_Catalogue::has( $event ), "missing stable event {$event}" );
    notification_catalogue_assert( $event === IARF_Notification_Catalogue::get( $event )['event'], "event key mismatch for {$event}" );
}

$stream_counts = [];
foreach ( $catalogue as $event => $descriptor ) {
    notification_catalogue_assert( $event === $descriptor['event'], "registry key mismatch for {$event}" );
    foreach ( [ 'producer', 'audience', 'preference_source', 'management_url', 'unsubscribe_behavior', 'owner', 'telemetry', 'retry' ] as $field ) {
        notification_catalogue_assert( is_string( $descriptor[ $field ] ) && '' !== trim( $descriptor[ $field ] ), "{$event} is missing {$field}" );
    }
    notification_catalogue_assert( is_array( $descriptor['channels'] ), "{$event} channels are not a list" );
    notification_catalogue_assert( is_bool( $descriptor['mandatory'] ), "{$event} mandatory policy is not boolean" );

    $classification_count = 0;
    foreach ( [ 'stream', 'external', 'in_app_only', 'none' ] as $classification ) {
        if ( ( 'stream' === $classification && isset( $descriptor['stream'] ) ) || ( 'stream' !== $classification && ! empty( $descriptor[ $classification ] ) ) ) {
            $classification_count++;
        }
    }
    notification_catalogue_assert( 1 === $classification_count, "{$event} has contradictory delivery classification" );

    if ( isset( $descriptor['stream'] ) ) {
        notification_catalogue_assert( IARF_Email_Stream_Registry::has( $descriptor['stream'] ), "{$event} uses an unknown stream" );
        notification_catalogue_assert( IARF_Email_Stream_Registry::is_mandatory( $descriptor['stream'] ) === $descriptor['mandatory'], "{$event} mandatory flag disagrees with stream registry" );
        $stream_counts[ $descriptor['stream'] ] = ( $stream_counts[ $descriptor['stream'] ] ?? 0 ) + 1;
    }
}
notification_catalogue_assert( ( $stream_counts['activity'] ?? 0 ) >= 4, 'activity events must share the activity stream' );
notification_catalogue_assert( ( $stream_counts['digest'] ?? 0 ) >= 6, 'digest composite and section events must share the digest stream' );
notification_catalogue_assert( ( $stream_counts['reminder'] ?? 0 ) >= 3, 'calendar, personal, and LMS reminders must share the reminder stream' );

$external = IARF_Notification_Catalogue::get( 'tasks.pandatask.v1' );
notification_catalogue_assert( true === $external['external'] && [ 'external' ] === $external['channels'], 'Pandatask must be explicitly external' );
notification_catalogue_assert( false === strpos( $external['telemetry'], 'provider_events' ), 'external entries must not claim Network provider-event telemetry' );

$calendar_publication = IARF_Notification_Catalogue::get( 'calendar.category_publication.v1' );
notification_catalogue_assert( 'confirmation_only_get_token_post' === $calendar_publication['unsubscribe_behavior'], 'Calendar GET must only confirm and POST must carry the token mutation' );
notification_catalogue_assert( false === strpos( $calendar_publication['unsubscribe_behavior'], 'legacy' ), 'Calendar catalogue must not claim legacy GET mutation compatibility' );
$group_calendar = IARF_Notification_Catalogue::get( 'activity.calendar_group_event_publication.v1' );
notification_catalogue_assert( [ 'email' ] === $group_calendar['channels'], 'group Calendar publication currently implements email only' );
notification_catalogue_assert( 'group_activity_email_gating' === $group_calendar['preference_source'], 'group Calendar publication must describe group/activity email gating' );

$roster_reminder = IARF_Notification_Catalogue::get( 'operational_roster.reminder.v1' );
notification_catalogue_assert( 'iarf_process_roster_reminders' === $roster_reminder['producer'], 'roster reminder producer must be the current cron processor' );
notification_catalogue_assert( true === $roster_reminder['mandatory'], 'operational roster must be mandatory after the policy decision' );
notification_catalogue_assert( 'mandatory_operational_roster_stream_policy' === $roster_reminder['preference_source'], 'roster must not retain the pending-policy preference source' );

foreach ( [
    'translation_work.taken.v1' => 'piece_holder',
    'translation_work.due_three_days.v1' => 'piece_holder',
    'translation_work.due_today.v1' => 'piece_holder',
    'translation_work.ended.v1' => 'piece_holder',
    'translation_work.handed_in.v1' => 'language_editors_or_site_administrators',
    'translation_work.accepted.v1' => 'piece_holder',
    'translation_work.returned.v1' => 'piece_holder',
] as $event => $audience ) {
    $work = IARF_Notification_Catalogue::get( $event );
    notification_catalogue_assert( null !== $work, "missing translation work event {$event}" );
    notification_catalogue_assert( $audience === $work['audience'], "{$event} audience must be {$audience}" );
    notification_catalogue_assert( [ 'email', 'in_app' ] === $work['channels'], "{$event} must list email and in-app channels" );
    notification_catalogue_assert( 'operational_roster' === $work['stream'], "{$event} must use the operational_roster stream" );
    notification_catalogue_assert( true === $work['mandatory'], "{$event} must be mandatory on the roster stream" );
    notification_catalogue_assert( 'mandatory_operational_roster_stream_policy' === $work['preference_source'], "{$event} must use the roster preference source" );
    notification_catalogue_assert( 'not_available' === $work['management_url'], "{$event} must have no management url" );
    notification_catalogue_assert( 'transactional_no_unsubscribe' === $work['unsubscribe_behavior'], "{$event} must have no unsubscribe" );
    notification_catalogue_assert( 'Translation review work' === $work['owner'], "{$event} owner must be Translation review work" );
    notification_catalogue_assert( 'notification_delivery_ledger_and_provider_events' === $work['telemetry'], "{$event} telemetry must be the delivery ledger" );
    notification_catalogue_assert( 'queued_delivery_with_five_transport_attempt_dead_letter' === $work['retry'], "{$event} retry must be queued delivery" );
    notification_catalogue_assert( str_starts_with( $work['producer'], 'IARF_Translation_Work_Notifications::' ), "{$event} producer must name its method" );
}

foreach ( [ 'lms.completion.v1', 'lms.certificate.v1' ] as $event ) {
    $none = IARF_Notification_Catalogue::get( $event );
    notification_catalogue_assert( true === $none['none'] && [] === $none['channels'], "{$event} must be explicit no-delivery coverage" );
    notification_catalogue_assert( false === strpos( $none['telemetry'], 'provider_events' ), "{$event} must not claim provider-event telemetry" );
}

foreach ( [ 'lms.assignment.v1', 'lms.assessment.v1', 'lms.grading.v1' ] as $event ) {
    notification_catalogue_assert( ! IARF_Notification_Catalogue::has( $event ), "{$event} placeholder must be replaced" );
}
foreach ( [
    'lms.coursework_due.v1' => 'IARF_LMS_Course_Work_Notification_Service::send_due',
    'lms.coursework_result.v1' => 'IARF_LMS_Course_Work_Notification_Service::send_result',
    'lms.coursework_to_grade.v1' => 'IARF_LMS_Course_Work_Notification_Service::send_to_grade',
] as $event => $producer ) {
    $coursework = IARF_Notification_Catalogue::get( $event );
    notification_catalogue_assert( null !== $coursework && $producer === $coursework['producer'], "{$event} must name its sender method" );
    notification_catalogue_assert( [ 'email', 'push', 'in_app' ] === $coursework['channels'], "{$event} must list email, push and in-app" );
    notification_catalogue_assert( 'coursework' === $coursework['stream'], "{$event} must use the coursework stream" );
    notification_catalogue_assert( 'coursework_category_and_global_channel_switches' === $coursework['preference_source'], "{$event} must use the coursework preference source" );
    notification_catalogue_assert( false === $coursework['mandatory'] && '/network/members/me/settings/notifications' === $coursework['management_url'], "{$event} must remain optional and manageable" );
    notification_catalogue_assert( 'stream_scope_post_only' === $coursework['unsubscribe_behavior'], "{$event} must unsubscribe by stream post" );
    notification_catalogue_assert( 'LMS and Network notifications' === $coursework['owner'], "{$event} must have the LMS notification owner" );
    notification_catalogue_assert( 'notification_delivery_ledger_and_provider_events' === $coursework['telemetry'], "{$event} must use the delivery ledger" );
}

$reserved = IARF_Notification_Catalogue::get( 'security.reserved.v1' );
notification_catalogue_assert( 'security' === $reserved['stream'] && 'reserved:no_current_producer' === $reserved['producer'], 'security must remain an explicit reserved entry' );
notification_catalogue_assert( false === strpos( $reserved['telemetry'], 'provider_events' ), 'reserved entries must not claim provider-event telemetry' );
$newsletter = IARF_Notification_Catalogue::get( 'newsletter.editorial.v1' );
notification_catalogue_assert( 'newsletter' === $newsletter['stream'] && 'not_configured' === $newsletter['producer'], 'newsletter must remain disabled until configured' );

$copy = IARF_Notification_Catalogue::get( 'digest.composite.v1' );
$copy['channels'][] = 'external';
$copy['telemetry'] = 'changed';
notification_catalogue_assert( [ 'email' ] === IARF_Notification_Catalogue::get( 'digest.composite.v1' )['channels'], 'get() must return a defensive copy' );
notification_catalogue_assert( 'notification_delivery_ledger_and_provider_events' === IARF_Notification_Catalogue::get( 'digest.composite.v1' )['telemetry'], 'descriptor scalar values must be immutable to callers' );
$all_copy = IARF_Notification_Catalogue::all();
$all_copy['digest.composite.v1']['channels'][] = 'push';
notification_catalogue_assert( [ 'email' ] === IARF_Notification_Catalogue::get( 'digest.composite.v1' )['channels'], 'all() must return defensive nested copies' );

$projection = IARF_Notification_Catalogue::admin_projection();
notification_catalogue_assert( isset( $projection['digest.composite.v1']['owner'], $projection['digest.composite.v1']['management_url'] ), 'admin projection must expose policy and ownership' );
foreach ( $projection as $descriptor ) {
    notification_catalogue_assert( ! isset( $descriptor['to'], $descriptor['html'], $descriptor['content'], $descriptor['token'] ), 'admin projection must not expose recipient/content/token data' );
}
$projection['digest.composite.v1']['channels'][] = 'external';
notification_catalogue_assert( [ 'email' ] === IARF_Notification_Catalogue::admin_projection()['digest.composite.v1']['channels'], 'admin projection must also be defensive' );

$valid_in_app_only = [
    'event' => 'test.in_app_only.v1',
    'producer' => 'test_producer',
    'audience' => 'test_audience',
    'channels' => [ 'in_app' ],
    'in_app_only' => true,
    'preference_source' => 'test_preferences',
    'mandatory' => false,
    'management_url' => 'not_available',
    'unsubscribe_behavior' => 'in_app_preference_only',
    'owner' => 'Test owner',
    'telemetry' => 'test_telemetry',
    'retry' => 'test_retry',
];
notification_catalogue_assert( [] === IARF_Notification_Catalogue::validate( $valid_in_app_only ), 'valid in-app-only classification must be accepted' );
notification_catalogue_assert(
    isset( IARF_Notification_Catalogue::validate( [ $valid_in_app_only, $valid_in_app_only ] )[1]['duplicate_event'] ),
    'duplicate event keys in a supplied catalogue must be rejected'
);

$missing = $valid_in_app_only;
unset( $missing['owner'] );
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $missing )['owner'] ), 'missing required owner must be rejected' );

$bad_event = $valid_in_app_only;
$bad_event['event'] = 'test.in_app_only';
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $bad_event )['event_version'] ), 'malformed event versions must be rejected' );

$bad_stream = $valid_in_app_only;
unset( $bad_stream['in_app_only'] );
$bad_stream['stream'] = 'unknown_stream';
$bad_stream['channels'] = [ 'email' ];
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $bad_stream )['stream'] ), 'unknown streams must be rejected' );

$bad_mandatory = IARF_Notification_Catalogue::get( 'activity.post.v1' );
$bad_mandatory['mandatory'] = true;
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $bad_mandatory )['mandatory_stream'] ), 'mandatory mismatch must be rejected' );

$bad_classification = IARF_Notification_Catalogue::get( 'activity.post.v1' );
$bad_classification['none'] = true;
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $bad_classification )['classification'] ), 'contradictory classifications must be rejected' );

$bad_channels = IARF_Notification_Catalogue::get( 'activity.post.v1' );
$bad_channels['channels'] = [ 'email', 'carrier_pigeon' ];
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $bad_channels )['channels_value'] ), 'invalid channel values must be rejected' );

$bad_dynamic = $valid_in_app_only;
$bad_dynamic['producer'] = static function() {};
notification_catalogue_assert( isset( IARF_Notification_Catalogue::validate( $bad_dynamic )['producer'] ), 'dynamic descriptor values must be rejected' );

notification_catalogue_assert( null === IARF_Notification_Catalogue::get( 'missing.event.v1' ), 'unknown event must return null' );
notification_catalogue_assert( ! IARF_Notification_Catalogue::has( 'missing.event.v1' ), 'unknown event must not be reported as present' );

echo "Notification catalogue test passed.\n";
