<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Machine-readable ownership and delivery policy for notification events.
 *
 * This catalogue is deliberately descriptive.  It contains no recipient,
 * rendered-content, token, or provider-secret data and is not consulted by
 * the delivery path.  Domain callers can adopt it incrementally while the
 * admin surface uses it to explain where a notification is managed.
 */
final class IARF_Notification_Catalogue {
    const VERSION = '1.0.0';
    const SCHEMA_VERSION = 1;

    private static $descriptors = null;

    public static function version() {
        return self::VERSION;
    }

    public static function schema_version() {
        return self::SCHEMA_VERSION;
    }

    /**
     * Return a defensive copy of every descriptor keyed by stable event key.
     */
    public static function all() {
        return self::copy( self::descriptors() );
    }

    /**
     * Return a defensive copy of one descriptor, or null when unknown.
     */
    public static function get( $event ) {
        $event = trim( (string) $event );
        $descriptors = self::descriptors();
        return isset( $descriptors[ $event ] ) ? self::copy( $descriptors[ $event ] ) : null;
    }

    public static function has( $event ) {
        return null !== self::get( $event );
    }

    /**
     * Validate one descriptor, or the complete built-in catalogue when no
     * argument is supplied.  An empty array means valid.
     */
    public static function validate( $descriptor = null ) {
        if ( null === $descriptor ) {
            $errors = [];
            $seen = [];
            foreach ( self::descriptors() as $key => $item ) {
                $item_errors = self::validate_descriptor( $item );
                if ( (string) $key !== (string) ( $item['event'] ?? '' ) ) {
                    $item_errors['registry_key'] = 'Registry key must equal descriptor event.';
                }
                $event = (string) ( $item['event'] ?? '' );
                if ( isset( $seen[ $event ] ) ) {
                    $item_errors['duplicate_event'] = 'Event keys must be unique.';
                }
                $seen[ $event ] = true;
                if ( ! empty( $item_errors ) ) $errors[ (string) $key ] = $item_errors;
            }
            return $errors;
        }

        if ( ! is_array( $descriptor ) ) return [ 'descriptor' => 'Descriptor must be an array.' ];
        if ( self::is_collection( $descriptor ) ) return self::validate_collection( $descriptor );
        return self::validate_descriptor( $descriptor );
    }

    /**
     * Return only policy, ownership, and safe telemetry metadata for admin
     * diagnostics.  No recipient, body, token, or provider data is exposed.
     */
    public static function admin_projection() {
        $projection = [];
        foreach ( self::descriptors() as $event => $descriptor ) {
            $projection[ $event ] = [
                'event' => $descriptor['event'],
                'producer' => $descriptor['producer'],
                'audience' => $descriptor['audience'],
                'channels' => self::copy( $descriptor['channels'] ),
                'stream' => $descriptor['stream'] ?? null,
                'external' => $descriptor['external'] ?? false,
                'in_app_only' => $descriptor['in_app_only'] ?? false,
                'none' => $descriptor['none'] ?? false,
                'preference_source' => $descriptor['preference_source'],
                'mandatory' => $descriptor['mandatory'],
                'management_url' => $descriptor['management_url'],
                'unsubscribe_behavior' => $descriptor['unsubscribe_behavior'],
                'owner' => $descriptor['owner'],
                'telemetry' => $descriptor['telemetry'],
                'retry' => $descriptor['retry'],
            ];
        }
        return $projection;
    }

    public static function admin_safe_projection() {
        return self::admin_projection();
    }

    public static function admin_safe() {
        return self::admin_projection();
    }

    private static function descriptors() {
        if ( null === self::$descriptors ) {
            self::$descriptors = [
                'account.registration_received.v1' => [
                    'event' => 'account.registration_received.v1',
                    'producer' => 'iarf_send_pending_email',
                    'audience' => 'pending_account_owner',
                    'channels' => [ 'email' ],
                    'stream' => 'account',
                    'preference_source' => 'not_applicable_transactional_account',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Accounts and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1',
                ],
                'account.approved_welcome.v1' => [
                    'event' => 'account.approved_welcome.v1',
                    'producer' => 'iarf_send_approval_welcome_email',
                    'audience' => 'approved_account_owner',
                    'channels' => [ 'email' ],
                    'stream' => 'account',
                    'preference_source' => 'not_applicable_transactional_account',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Accounts and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1',
                ],
                'conversation.chat_message.v1' => [
                    'event' => 'conversation.chat_message.v1',
                    'producer' => 'iarf_chat_trigger_notifications',
                    'audience' => 'authorized_thread_participants_except_sender',
                    'channels' => [ 'email', 'push' ],
                    'stream' => 'conversation',
                    'preference_source' => 'iarf_notification_preferences.messages',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Messaging and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'activity.post.v1' => [
                    'event' => 'activity.post.v1',
                    'producer' => 'iarf_async_theme_notification',
                    'audience' => 'authorized_activity_audience_with_mentions_and_exclusions',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'activity',
                    'preference_source' => 'iarf_notification_preferences.activity',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Activity and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'activity.mention.v1' => [
                    'event' => 'activity.mention.v1',
                    'producer' => 'iarf_process_mention_notification',
                    'audience' => 'authorized_mentioned_members_intersected_with_event_audience',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'activity',
                    'preference_source' => 'iarf_notification_preferences.activity',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Activity and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'activity.group_activity.v1' => [
                    'event' => 'activity.group_activity.v1',
                    'producer' => 'iarf_async_group_notification',
                    'audience' => 'authorized_group_members_with_group_preference_ceiling',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'activity',
                    'preference_source' => 'iarf_notification_preferences.groups_and_activity',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Groups and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'activity.meeting_publication.v1' => [
                    'event' => 'activity.meeting_publication.v1',
                    'producer' => 'IARF_Meetings_Service::publish_calendar',
                    'audience' => 'authorized_group_meeting_audience',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'activity',
                    'preference_source' => 'iarf_notification_preferences.groups_and_activity',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Meetings and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'calendar.category_publication.v1' => [
                    'event' => 'calendar.category_publication.v1',
                    'producer' => 'IARF_Cal_Helpers::send_new_event_notifications',
                    'audience' => 'authorized_subscribers_to_published_calendar_categories',
                    'channels' => [ 'email' ],
                    'stream' => 'calendar_subscription',
                    'preference_source' => 'calendar_subscription_projection',
                    'mandatory' => false,
                    'management_url' => 'managed_in_calendar',
                    'unsubscribe_behavior' => 'confirmation_only_get_token_post',
                    'owner' => 'Calendar and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'calendar_notification_status_with_delivery_ledger',
                ],
                'calendar.organizer_publication.v1' => [
                    'event' => 'calendar.organizer_publication.v1',
                    'producer' => 'IARF_Cal_Helpers::send_new_event_notifications',
                    'audience' => 'authorized_subscribers_to_organizer_published_events',
                    'channels' => [ 'email' ],
                    'stream' => 'calendar_subscription',
                    'preference_source' => 'calendar_subscription_projection',
                    'mandatory' => false,
                    'management_url' => 'managed_in_calendar',
                    'unsubscribe_behavior' => 'confirmation_only_get_token_post',
                    'owner' => 'Calendar and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'calendar_notification_status_with_delivery_ledger',
                ],
                'activity.calendar_group_event_publication.v1' => [
                    'event' => 'activity.calendar_group_event_publication.v1',
                    'producer' => 'IARF_Cal_Helpers::send_new_group_event_notification',
                    'audience' => 'authorized_group_members_for_published_group_events',
                    'channels' => [ 'email' ],
                    'stream' => 'activity',
                    'preference_source' => 'group_activity_email_gating',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Calendar, Groups, and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'reminder.calendar_event.v1' => [
                    'event' => 'reminder.calendar_event.v1',
                    'producer' => 'IARF_Cal_Helpers::send_event_reminder_notification',
                    'audience' => 'members_with_an_active_calendar_event_reminder',
                    'channels' => [ 'email' ],
                    'stream' => 'reminder',
                    'preference_source' => 'calendar_reminder_settings',
                    'mandatory' => false,
                    'management_url' => 'managed_in_calendar',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Calendar and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'calendar_notification_status_with_delivery_ledger',
                ],
                'reminder.personal_calendar.v1' => [
                    'event' => 'reminder.personal_calendar.v1',
                    'producer' => 'IARF_Personal_Calendar_Reminder_Service::deliver_scheduled_reminder',
                    'audience' => 'member_who_created_the_personal_reminder',
                    'channels' => [ 'email' ],
                    'stream' => 'reminder',
                    'preference_source' => 'personal_calendar_reminder_settings',
                    'mandatory' => false,
                    'management_url' => 'managed_in_calendar',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Personal Calendar and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'personal_reminder_revision_checked_retry',
                ],
                'reminder.lms_timed_session.v1' => [
                    'event' => 'reminder.lms_timed_session.v1',
                    'producer' => 'IARF_LMS_Notification_Service::process_reminders',
                    'audience' => 'authorized_enrolled_course_participants',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'reminder',
                    'preference_source' => 'iarf_notification_preferences.email_frequency_and_channels',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_async_course_notification_bounded_retry',
                ],
                'scheduling_poll.organizer_summary.v1' => [
                    'event' => 'scheduling_poll.organizer_summary.v1',
                    'producer' => 'IARF_Scheduling_Poll_Notification_Service',
                    'audience' => 'poll_organizer',
                    'channels' => [ 'email' ],
                    'stream' => 'scheduling_poll',
                    'preference_source' => 'scheduling_poll_organizer.email_enabled',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Scheduling Polls and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'scheduling_poll_email_batch_idempotency',
                ],
                'digest.composite.v1' => [
                    'event' => 'digest.composite.v1',
                    'producer' => 'iarf_compile_and_send_digest',
                    'audience' => 'members_with_an_enabled_digest_cadence_and_relevant_sections',
                    'channels' => [ 'email' ],
                    'stream' => 'digest',
                    'preference_source' => 'network_digest_frequency_and_section_preferences',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_digest_checkpoint',
                ],
                'digest.network_section.v1' => [
                    'event' => 'digest.network_section.v1',
                    'producer' => 'iarf_build_digest_payload',
                    'audience' => 'recipient_of_the_composite_digest',
                    'channels' => [ 'email' ],
                    'stream' => 'digest',
                    'preference_source' => 'network_digest_frequency',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'composite_stream_scope_post_only',
                    'owner' => 'Network notifications',
                    'telemetry' => 'digest_section_counts_and_delivery_ledger',
                    'retry' => 'digest_run_checkpoint_retry',
                ],
                'digest.message_section.v1' => [
                    'event' => 'digest.message_section.v1',
                    'producer' => 'iarf_build_digest_payload',
                    'audience' => 'recipient_of_the_composite_digest',
                    'channels' => [ 'email' ],
                    'stream' => 'digest',
                    'preference_source' => 'message_email_frequency',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'composite_stream_scope_post_only',
                    'owner' => 'Messaging and Network notifications',
                    'telemetry' => 'digest_section_counts_and_delivery_ledger',
                    'retry' => 'digest_run_checkpoint_retry',
                ],
                'digest.group_section.v1' => [
                    'event' => 'digest.group_section.v1',
                    'producer' => 'iarf_build_digest_payload',
                    'audience' => 'recipient_of_the_composite_digest',
                    'channels' => [ 'email' ],
                    'stream' => 'digest',
                    'preference_source' => 'group_email_frequency',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'composite_stream_scope_post_only',
                    'owner' => 'Groups and Network notifications',
                    'telemetry' => 'digest_section_counts_and_delivery_ledger',
                    'retry' => 'digest_run_checkpoint_retry',
                ],
                'digest.meeting_section.v1' => [
                    'event' => 'digest.meeting_section.v1',
                    'producer' => 'iarf_build_digest_payload',
                    'audience' => 'recipient_of_the_composite_digest',
                    'channels' => [ 'email' ],
                    'stream' => 'digest',
                    'preference_source' => 'group_email_frequency_and_meeting_visibility',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'composite_stream_scope_post_only',
                    'owner' => 'Meetings and Network notifications',
                    'telemetry' => 'digest_section_counts_and_delivery_ledger',
                    'retry' => 'digest_run_checkpoint_retry',
                ],
                'digest.course_section.v1' => [
                    'event' => 'digest.course_section.v1',
                    'producer' => 'iarf_build_digest_payload',
                    'audience' => 'recipient_of_the_composite_digest',
                    'channels' => [ 'email' ],
                    'stream' => 'digest',
                    'preference_source' => 'course_email_frequency_and_enrollment',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'composite_stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'digest_section_counts_and_delivery_ledger',
                    'retry' => 'digest_run_checkpoint_retry',
                ],
                'operational_roster.submission.v1' => [
                    'event' => 'operational_roster.submission.v1',
                    'producer' => 'IARF_Cal_Helpers::send_roster_submission_notification',
                    'audience' => 'roster_contact_configured_for_submission_notifications',
                    'channels' => [ 'email' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Calendar roster operations',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'operational_roster.contact.v1' => [
                    'event' => 'operational_roster.contact.v1',
                    'producer' => 'IARF_Cal_Helpers::send_roster_contact_message',
                    'audience' => 'roster_contact_address_configured_for_inbound_contact',
                    'channels' => [ 'email' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Calendar roster operations',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'operational_roster.guest_confirmation.v1' => [
                    'event' => 'operational_roster.guest_confirmation.v1',
                    'producer' => 'IARF_Cal_Helpers::send_roster_guest_confirmation',
                    'audience' => 'guest_with_a_roster_submission',
                    'channels' => [ 'email' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Calendar roster operations',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_notification_deliver_once_v1_with_bounded_backoff',
                ],
                'operational_roster.reminder.v1' => [
                    'event' => 'operational_roster.reminder.v1',
                    'producer' => 'iarf_process_roster_reminders',
                    'audience' => 'assigned_roster_participants_with_due_items',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Calendar roster operations',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'hourly_due_window_scan_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.taken.v1' => [
                    'event' => 'translation_work.taken.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_changed',
                    'audience' => 'piece_holder',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.due_three_days.v1' => [
                    'event' => 'translation_work.due_three_days.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_due',
                    'audience' => 'piece_holder',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.due_today.v1' => [
                    'event' => 'translation_work.due_today.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_due',
                    'audience' => 'piece_holder',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.ended.v1' => [
                    'event' => 'translation_work.ended.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_changed',
                    'audience' => 'piece_holder',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.handed_in.v1' => [
                    'event' => 'translation_work.handed_in.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_changed',
                    'audience' => 'language_editors_or_site_administrators',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.accepted.v1' => [
                    'event' => 'translation_work.accepted.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_changed',
                    'audience' => 'piece_holder',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'translation_work.returned.v1' => [
                    'event' => 'translation_work.returned.v1',
                    'producer' => 'IARF_Translation_Work_Notifications::on_changed',
                    'audience' => 'piece_holder',
                    'channels' => [ 'email', 'in_app' ],
                    'stream' => 'operational_roster',
                    'preference_source' => 'mandatory_operational_roster_stream_policy',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Translation review work',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'queued_delivery_with_five_transport_attempt_dead_letter',
                ],
                'library.named_share.v1' => [
                    'event' => 'library.named_share.v1',
                    'producer' => 'Free_Library_Share_Notification_Queue::process',
                    'audience' => 'named_recipient_with_current_exact_library_grant',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'library_share',
                    'preference_source' => 'library_sharing_category_and_global_channel_switches',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'Library grants and Network delivery',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'library_grant_outbox_with_bounded_per_channel_retry',
                ],
                'lms.course_update.v1' => [
                    'event' => 'lms.course_update.v1',
                    'producer' => 'IARF_LMS_Notification_Service::dispatch_course_update',
                    'audience' => 'authorized_enrolled_course_participants_and_contributors',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'activity',
                    'preference_source' => 'course_notification_preferences_and_global_channels',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_async_course_update_retry',
                ],
                'lms.course_discussion.v1' => [
                    'event' => 'lms.course_discussion.v1',
                    'producer' => 'IARF_LMS_Notification_Service::notify_course_post',
                    'audience' => 'authorized_course_participants_filtered_by_discussion_preference',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'activity',
                    'preference_source' => 'course_discussion_preferences_and_global_channels',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_async_course_notification_bounded_retry',
                ],
                'lms.coursework_due.v1' => [
                    'event' => 'lms.coursework_due.v1',
                    'producer' => 'IARF_LMS_Course_Work_Notification_Service::send_due',
                    'audience' => 'authorized_course_learners_and_course_staff',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'coursework',
                    'preference_source' => 'coursework_category_and_global_channel_switches',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_async_course_notification_bounded_retry',
                ],
                'lms.coursework_result.v1' => [
                    'event' => 'lms.coursework_result.v1',
                    'producer' => 'IARF_LMS_Course_Work_Notification_Service::send_result',
                    'audience' => 'authorized_course_learners_and_course_staff',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'coursework',
                    'preference_source' => 'coursework_category_and_global_channel_switches',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_async_course_notification_bounded_retry',
                ],
                'lms.coursework_to_grade.v1' => [
                    'event' => 'lms.coursework_to_grade.v1',
                    'producer' => 'IARF_LMS_Course_Work_Notification_Service::send_to_grade',
                    'audience' => 'authorized_course_learners_and_course_staff',
                    'channels' => [ 'email', 'push', 'in_app' ],
                    'stream' => 'coursework',
                    'preference_source' => 'coursework_category_and_global_channel_switches',
                    'mandatory' => false,
                    'management_url' => '/network/members/me/settings/notifications',
                    'unsubscribe_behavior' => 'stream_scope_post_only',
                    'owner' => 'LMS and Network notifications',
                    'telemetry' => 'notification_delivery_ledger_and_provider_events',
                    'retry' => 'iarf_async_course_notification_bounded_retry',
                ],
                'lms.completion.v1' => [
                    'event' => 'lms.completion.v1',
                    'producer' => 'IARF_LMS_Completion_Rule_Service',
                    'audience' => 'authorized_course_learners_and_course_staff',
                    'channels' => [],
                    'none' => true,
                    'preference_source' => 'not_configured',
                    'mandatory' => false,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'no_network_notification_configured',
                    'owner' => 'LMS product owner',
                    'telemetry' => 'none_no_network_delivery',
                    'retry' => 'not_applicable_no_network_delivery',
                ],
                'lms.certificate.v1' => [
                    'event' => 'lms.certificate.v1',
                    'producer' => 'IARF_LMS_Certificate_Service',
                    'audience' => 'authorized_course_learners_and_course_staff',
                    'channels' => [],
                    'none' => true,
                    'preference_source' => 'not_configured',
                    'mandatory' => false,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'no_network_notification_configured',
                    'owner' => 'LMS product owner',
                    'telemetry' => 'none_no_network_delivery',
                    'retry' => 'not_applicable_no_network_delivery',
                ],
                'group_contacts.contacts_request.v1' => [
                    'event' => 'group_contacts.contacts_request.v1',
                    'producer' => 'IARF_Group_Contacts_Official_Notices',
                    'audience' => 'site_administrators_except_the_steward',
                    'channels' => [ 'in_app' ],
                    'in_app_only' => true,
                    'preference_source' => 'iarf_notification_preferences.in_app_transactional',
                    'mandatory' => false,
                    'management_url' => '/network/admin/contacts/',
                    'unsubscribe_behavior' => 'in_app_preference_only',
                    'owner' => 'Group contacts and Network notifications',
                    'telemetry' => 'notification_delivery_ledger',
                    'retry' => 'iarf_notification_deliver_once_v1',
                ],
                'group_contacts.contacts_steward_shared.v1' => [
                    'event' => 'group_contacts.contacts_steward_shared.v1',
                    'producer' => 'IARF_Group_Contacts_Official_Notices',
                    'audience' => 'site_administrators_except_the_steward',
                    'channels' => [ 'in_app' ],
                    'in_app_only' => true,
                    'preference_source' => 'iarf_notification_preferences.in_app_transactional',
                    'mandatory' => false,
                    'management_url' => '/network/admin/contacts/',
                    'unsubscribe_behavior' => 'in_app_preference_only',
                    'owner' => 'Group contacts and Network notifications',
                    'telemetry' => 'notification_delivery_ledger',
                    'retry' => 'iarf_notification_deliver_once_v1',
                ],
                'group_contacts.contacts_request_decided.v1' => [
                    'event' => 'group_contacts.contacts_request_decided.v1',
                    'producer' => 'IARF_Group_Contacts_Official_Notices',
                    'audience' => 'steward_who_asked_for_the_record',
                    'channels' => [ 'in_app' ],
                    'in_app_only' => true,
                    'preference_source' => 'iarf_notification_preferences.in_app_transactional',
                    'mandatory' => false,
                    'management_url' => '/network/groups/',
                    'unsubscribe_behavior' => 'in_app_preference_only',
                    'owner' => 'Group contacts and Network notifications',
                    'telemetry' => 'notification_delivery_ledger',
                    'retry' => 'iarf_notification_deliver_once_v1',
                ],
                'tasks.pandatask.v1' => [
                    'event' => 'tasks.pandatask.v1',
                    'producer' => 'Pandatask integration boundary',
                    'audience' => 'Pandatask_workspace_members_as_defined_by_external_owner',
                    'channels' => [ 'external' ],
                    'external' => true,
                    'preference_source' => 'managed_by_pandatask',
                    'mandatory' => false,
                    'management_url' => 'external:pandatask',
                    'unsubscribe_behavior' => 'external_owner_policy',
                    'owner' => 'Pandatask',
                    'telemetry' => 'external_owner_telemetry_only',
                    'retry' => 'external_owner_retry_policy',
                ],
                'security.reserved.v1' => [
                    'event' => 'security.reserved.v1',
                    'producer' => 'reserved:no_current_producer',
                    'audience' => 'security_event_recipient_when_a_producer_is_approved',
                    'channels' => [ 'email' ],
                    'stream' => 'security',
                    'preference_source' => 'not_configured_reserved_stream',
                    'mandatory' => true,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'transactional_no_unsubscribe',
                    'owner' => 'Network security',
                    'telemetry' => 'none_until_producer_is_approved',
                    'retry' => 'not_applicable_until_producer_is_approved',
                ],
                'newsletter.editorial.v1' => [
                    'event' => 'newsletter.editorial.v1',
                    'producer' => 'not_configured',
                    'audience' => 'consented_editorial_subscribers_when_campaign_support_is_enabled',
                    'channels' => [ 'email' ],
                    'stream' => 'newsletter',
                    'preference_source' => 'not_configured_until_consent_and_campaign_support',
                    'mandatory' => false,
                    'management_url' => 'not_available',
                    'unsubscribe_behavior' => 'stream_scope_post_only_when_enabled',
                    'owner' => 'Editorial (producer not assigned)',
                    'telemetry' => 'planned_not_active_until_enabled',
                    'retry' => 'not_enabled_until_campaign_provider_is_configured',
                ],
            ];
        }

        return self::$descriptors;
    }

    private static function is_collection( $value ) {
        if ( [] === $value || array_key_exists( 'event', $value ) ) return false;
        foreach ( $value as $item ) {
            if ( ! is_array( $item ) || ! array_key_exists( 'event', $item ) ) return false;
        }
        return true;
    }

    private static function validate_collection( $descriptors ) {
        $errors = [];
        $seen = [];
        foreach ( $descriptors as $index => $descriptor ) {
            $item_errors = self::validate_descriptor( $descriptor );
            $event = (string) ( $descriptor['event'] ?? '' );
            if ( isset( $seen[ $event ] ) ) $item_errors['duplicate_event'] = 'Event keys must be unique.';
            $seen[ $event ] = true;
            if ( ! empty( $item_errors ) ) $errors[ (string) $index ] = $item_errors;
        }
        return $errors;
    }

    private static function validate_descriptor( $descriptor ) {
        $errors = [];
        $required = [
            'event', 'producer', 'audience', 'channels', 'preference_source',
            'mandatory', 'management_url', 'unsubscribe_behavior', 'owner',
            'telemetry', 'retry',
        ];
        $classification_keys = [ 'stream', 'external', 'in_app_only', 'none' ];
        $allowed = array_merge( $required, $classification_keys );

        foreach ( $required as $field ) {
            if ( ! array_key_exists( $field, $descriptor ) ) {
                $errors[ $field ] = 'Required descriptor field is missing.';
            }
        }
        foreach ( array_keys( $descriptor ) as $field ) {
            if ( ! in_array( $field, $allowed, true ) ) $errors[ 'unknown:' . $field ] = 'Descriptor field is not part of the catalogue contract.';
        }

        foreach ( [ 'event', 'producer', 'audience', 'preference_source', 'management_url', 'unsubscribe_behavior', 'owner', 'telemetry', 'retry' ] as $field ) {
            if ( ! array_key_exists( $field, $descriptor ) ) continue;
            if ( ! is_string( $descriptor[ $field ] ) || '' === trim( $descriptor[ $field ] ) || ! self::is_safe_string( $descriptor[ $field ] ) ) {
                $errors[ $field ] = 'Descriptor value must be a non-empty, static safe string.';
            }
        }

        if ( isset( $descriptor['event'] ) && is_string( $descriptor['event'] )
            && ! preg_match( '/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*\.v[1-9][0-9]*$/', $descriptor['event'] ) ) {
            $errors['event_version'] = 'Event must use a stable lowercase key ending in .vN.';
        }

        if ( array_key_exists( 'mandatory', $descriptor ) && ! is_bool( $descriptor['mandatory'] ) ) {
            $errors['mandatory'] = 'Mandatory must be boolean.';
        }

        if ( ! array_key_exists( 'channels', $descriptor ) || ! is_array( $descriptor['channels'] ) ) {
            $errors['channels'] = 'Channels must be an indexed array.';
        } else {
            $keys = array_keys( $descriptor['channels'] );
            if ( ! empty( $keys ) && $keys !== range( 0, count( $keys ) - 1 ) ) $errors['channels_shape'] = 'Channels must be an indexed list.';
            $allowed_channels = [ 'email', 'push', 'in_app', 'external' ];
            $seen_channels = [];
            foreach ( $descriptor['channels'] as $channel ) {
                if ( ! is_string( $channel ) || ! in_array( $channel, $allowed_channels, true ) ) {
                    $errors['channels_value'] = 'Channels contain an unknown or dynamic value.';
                    continue;
                }
                if ( isset( $seen_channels[ $channel ] ) ) $errors['channels_duplicate'] = 'Channels must be unique.';
                $seen_channels[ $channel ] = true;
            }
        }

        $classifications = [];
        if ( isset( $descriptor['stream'] ) && is_string( $descriptor['stream'] ) && '' !== trim( $descriptor['stream'] ) ) $classifications[] = 'stream';
        foreach ( [ 'external', 'in_app_only', 'none' ] as $classification ) {
            if ( array_key_exists( $classification, $descriptor ) ) {
                if ( true !== $descriptor[ $classification ] ) $errors[ $classification ] = 'Non-email classifications must be true when present.';
                if ( true === $descriptor[ $classification ] ) $classifications[] = $classification;
            }
        }
        if ( 1 !== count( $classifications ) ) {
            $errors['classification'] = 'Exactly one stream or non-email classification is required.';
        }

        if ( in_array( 'stream', $classifications, true ) ) {
            $stream = $descriptor['stream'];
            if ( ! class_exists( 'IARF_Email_Stream_Registry' ) || ! IARF_Email_Stream_Registry::has( $stream ) ) {
                $errors['stream'] = 'Stream must be a registered email stream.';
            } elseif ( isset( $descriptor['mandatory'] ) && is_bool( $descriptor['mandatory'] )
                && IARF_Email_Stream_Registry::is_mandatory( $stream ) !== $descriptor['mandatory'] ) {
                $errors['mandatory_stream'] = 'Mandatory must match the registered stream policy.';
            }
            if ( isset( $descriptor['channels'] ) && is_array( $descriptor['channels'] ) && in_array( 'external', $descriptor['channels'], true ) ) {
                $errors['channels_classification'] = 'Stream-backed entries cannot use the external channel.';
            }
        } elseif ( in_array( 'external', $classifications, true ) ) {
            if ( isset( $descriptor['channels'] ) && $descriptor['channels'] !== [ 'external' ] ) $errors['channels_classification'] = 'External entries must expose only the external channel.';
        } elseif ( in_array( 'in_app_only', $classifications, true ) ) {
            if ( isset( $descriptor['channels'] ) && $descriptor['channels'] !== [ 'in_app' ] ) $errors['channels_classification'] = 'In-app-only entries must expose only the in_app channel.';
        } elseif ( in_array( 'none', $classifications, true ) ) {
            if ( isset( $descriptor['channels'] ) && [] !== $descriptor['channels'] ) $errors['channels_classification'] = 'No-delivery entries must expose no channels.';
        }

        if ( isset( $descriptor['channels'] ) && is_array( $descriptor['channels'] ) && empty( $descriptor['channels'] )
            && ! in_array( 'none', $classifications, true ) ) {
            $errors['channels_empty'] = 'A configured delivery classification must expose at least one channel.';
        }

        return $errors;
    }

    private static function is_safe_string( $value ) {
        return strlen( $value ) <= 500
            && false === strpos( $value, "\0" )
            && ! preg_match( '/[\r\n]/', $value )
            && ! preg_match( '/(?:password|secret|private[_ -]?key|access[_ -]?token)\s*[:=]/i', $value );
    }

    private static function copy( $value ) {
        if ( ! is_array( $value ) ) return $value;
        $copy = [];
        foreach ( $value as $key => $item ) $copy[ $key ] = self::copy( $item );
        return $copy;
    }
}
