<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
const MINUTE_IN_SECONDS = 60;
const HOUR_IN_SECONDS = 3600;
const DAY_IN_SECONDS = 86400;

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '' ) {}
    public function get_error_message(): string { return $this->message; }
}

final class IARF_Push_Device_Service {
    public static array $devices_by_user = [];

    public function transport_devices( $user_id, $only_device_id = '' ): array {
        return self::$devices_by_user[ (int) $user_id ] ?? [];
    }
}

function add_action( ...$args ): void {}
function absint( $value ): int { return abs( (int) $value ); }
function get_user_meta( $user_id, $key, $single = false ) { return ''; }
function sanitize_key( $value ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ?? '' ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_kses_post( $value ): string { return preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value ) ?? ''; }
function current_time( string $type, bool $gmt = false ): string { return '2026-08-09 12:00:00'; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function home_url( string $path = '' ): string { return 'https://example.test' . $path; }
function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }

final class Meeting_Schedule_Identity_Test_DB {
    public string $prefix = 'wp_';
    public array $rows = [];
    private array $prepared = [];

    public function prepare( string $query, ...$args ): string {
        $this->prepared = [ $query, $args ];
        return $query;
    }

    public function query( string $query ): int {
        [ $template, $args ] = $this->prepared;
        if ( false !== strpos( $template, 'INSERT IGNORE' ) ) {
            $key = implode( '|', array_slice( $args, 0, 4 ) );
            if ( isset( $this->rows[ $key ] ) ) return 0;
            $this->rows[ $key ] = [ 'status' => 'processing' ];
            return 1;
        }
        if ( false !== strpos( $template, 'attempts = attempts + 1' ) ) {
            $key = implode( '|', array_slice( $args, 2, 4 ) );
            if ( ! isset( $this->rows[ $key ] ) || 'failed' !== $this->rows[ $key ]['status'] ) return 0;
            $this->rows[ $key ]['status'] = 'processing';
            return 1;
        }
        return 0;
    }

    public function update( string $table, array $data, array $where ): int {
        $key = implode( '|', [ $where['source_type'], $where['source_id'], $where['recipient_id'], $where['channel'] ] );
        $this->rows[ $key ] = array_merge( $this->rows[ $key ] ?? [], $data );
        return 1;
    }
}

function meeting_schedule_identity_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Meeting schedule notification identity test failed: {$message}\n" );
        exit( 1 );
    }
}

$GLOBALS['wpdb'] = new Meeting_Schedule_Identity_Test_DB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/delivery.php';

$initial = [ 'source_type' => 'activity', 'source_id' => 872 ];
$scheduled = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10 14:00:00' );
$scheduled_retry = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10T14:00:00Z' );
$rescheduled = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10 15:00:00' );
$scheduled_announcement = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10 14:00:00', '<p>The meeting date is confirmed.</p>' );
$scheduled_announcement_retry = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10T14:00:00Z', '<p>The meeting date is confirmed.</p>' );
$scheduled_changed_announcement = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10 14:00:00', '<p>The meeting date has changed.</p>' );
$matching_activity_occurrence = iarf_resolve_meeting_schedule_occurrence_identity( $scheduled, 41 );
$matching_announcement_occurrence = iarf_resolve_meeting_schedule_occurrence_identity( $scheduled_announcement, 41 );
$mismatched_activity_occurrence = iarf_resolve_meeting_schedule_occurrence_identity( $scheduled, 42 );
$missing_activity_occurrence = iarf_resolve_meeting_schedule_occurrence_identity( $scheduled, 0 );
$republish = iarf_meeting_republish_delivery_identity( 41, '4206e064-75af-4485-bb7a-426e2fe03372', '<p>Meeting reminder.</p>' );
$republish_retry = iarf_meeting_republish_delivery_identity( 41, '4206e064-75af-4485-bb7a-426e2fe03372', '<p>Meeting reminder.</p>' );
$republish_later = iarf_meeting_republish_delivery_identity( 41, '6182a7f4-7d48-45ff-91e1-6dd8324cc4af' );
$matching_republish_occurrence = iarf_resolve_meeting_notification_occurrence_identity( $republish, 41 );
$mismatched_republish_occurrence = iarf_resolve_meeting_notification_occurrence_identity( $republish, 42 );
$missing_republish_occurrence = iarf_resolve_meeting_notification_occurrence_identity( $republish, 0 );

$first_click = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10 14:00:00', '<p>The meeting date is confirmed.</p>', 'schedule-click-0001' );
$first_click_retry = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10T14:00:00Z', '<p>The meeting date is confirmed.</p>', 'schedule-click-0001' );
$second_click = iarf_meeting_schedule_delivery_identity( 41, '2026-09-10 14:00:00', '<p>The meeting date is confirmed.</p>', 'schedule-click-0002' );
$first_click_resolved = iarf_resolve_meeting_schedule_occurrence_identity( $first_click, 41 );

meeting_schedule_identity_assert(
    $first_click['canonical'] === $first_click_retry['canonical'] && $first_click['source_id'] === $first_click_retry['source_id'],
    'a retry of one deliberate schedule send reuses its occurrence key and converges on one delivery'
);
meeting_schedule_identity_assert(
    $first_click['canonical'] !== $second_click['canonical'] && $first_click['source_id'] !== $second_click['source_id'],
    'a second deliberate schedule send for the same start and text is a distinct occurrence'
);
meeting_schedule_identity_assert(
    is_array( $first_click_resolved ) && $first_click_resolved['canonical'] === $first_click['canonical'] && 'schedule-click-0001' === ( $first_click_resolved['occurrence_key'] ?? '' ),
    'a queued keyed schedule occurrence resolves to the identity it was queued with'
);

meeting_schedule_identity_assert(
    'meeting_schedule' === $scheduled['source_type']
    && $scheduled['source_id'] === $scheduled_retry['source_id']
    && $scheduled['canonical'] === $scheduled_retry['canonical']
    && 'meeting_schedule|41|2026-09-10T14:00:00Z' === $scheduled['canonical'],
    'legacy two-argument schedule identity must remain stable and unchanged'
);
meeting_schedule_identity_assert(
    $initial['source_type'] !== $scheduled['source_type'] || $initial['source_id'] !== $scheduled['source_id'],
    'the scheduled occurrence must not share the original activity delivery identity'
);
meeting_schedule_identity_assert(
    $scheduled['source_id'] !== $rescheduled['source_id'],
    'a genuinely different selected start instant must produce a new occurrence identity'
);
meeting_schedule_identity_assert(
    is_array( $matching_activity_occurrence )
    && $scheduled['source_type'] === $matching_activity_occurrence['source_type']
    && $scheduled['source_id'] === $matching_activity_occurrence['source_id'],
    'a matching activity meeting must accept its queued schedule occurrence'
);
meeting_schedule_identity_assert(
    2 === $scheduled_announcement['occurrence_version']
    && $scheduled_announcement['source_id'] === $scheduled_announcement_retry['source_id']
    && $scheduled_announcement['source_id'] !== $scheduled_changed_announcement['source_id']
    && '<p>The meeting date is confirmed.</p>' === $scheduled_announcement['announcement_snapshot']
    && false === strpos( $scheduled_announcement['canonical'], 'confirmed' )
    && is_array( $matching_announcement_occurrence )
    && $scheduled_announcement['announcement_snapshot'] === $matching_announcement_occurrence['announcement_snapshot'],
    'versioned schedule identities must snapshot announcement text without exposing it in the canonical ledger key'
);
meeting_schedule_identity_assert(
    null === $mismatched_activity_occurrence && null === $missing_activity_occurrence,
    'a missing or mismatched activity meeting must reject the queued schedule occurrence'
);
meeting_schedule_identity_assert(
    is_array( $republish )
    && 'meeting_republish' === $republish['source_type']
    && $republish['source_id'] === $republish_retry['source_id']
    && $republish['source_id'] !== $republish_later['source_id'],
    'a deliberate republish must have a stable per-click identity that differs for a later click'
);
meeting_schedule_identity_assert(
    $republish['source_type'] !== $initial['source_type']
    && $republish['source_type'] !== $scheduled['source_type']
    && is_array( $matching_republish_occurrence )
    && '<p>Meeting reminder.</p>' === $matching_republish_occurrence['announcement_snapshot']
    && null === $mismatched_republish_occurrence
    && null === $missing_republish_occurrence
    && null === iarf_meeting_republish_delivery_identity( 41, 'not valid!' ),
    'republish identity must be distinct, meeting-bound, and reject missing, mismatched, or malformed context'
);

$delivery_calls = 0;
$deliver = static function() use ( &$delivery_calls ): bool {
    $delivery_calls++;
    return true;
};

meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $initial['source_type'], $initial['source_id'], 99, 'email', $deliver ),
    'the original activity notification did not deliver'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $matching_activity_occurrence['source_type'], $matching_activity_occurrence['source_id'], 99, 'email', $deliver ),
    'the scheduled occurrence was suppressed by the original activity notification'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $scheduled_retry['source_type'], $scheduled_retry['source_id'], 99, 'email', $deliver )
    && 2 === $delivery_calls,
    'a retry of the same scheduled occurrence did not converge on the existing delivery'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $rescheduled['source_type'], $rescheduled['source_id'], 99, 'email', $deliver )
    && 3 === $delivery_calls,
    'a genuinely rescheduled occurrence did not deliver separately'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $matching_announcement_occurrence['source_type'], $matching_announcement_occurrence['source_id'], 99, 'email', $deliver )
    && 4 === $delivery_calls,
    'the announcement-aware schedule occurrence was suppressed by a legacy schedule delivery'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $scheduled_announcement_retry['source_type'], $scheduled_announcement_retry['source_id'], 99, 'email', $deliver )
    && 4 === $delivery_calls,
    'a retry of the same announcement-aware schedule occurrence did not converge'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $scheduled_changed_announcement['source_type'], $scheduled_changed_announcement['source_id'], 99, 'email', $deliver )
    && 5 === $delivery_calls,
    'an intentional message change at the same start did not deliver separately'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $matching_republish_occurrence['source_type'], $matching_republish_occurrence['source_id'], 99, 'email', $deliver )
    && 6 === $delivery_calls,
    'the deliberate republish occurrence was suppressed by an initial activity or schedule delivery'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $republish_retry['source_type'], $republish_retry['source_id'], 99, 'email', $deliver )
    && 6 === $delivery_calls,
    'a retry of one republish click did not converge on its existing delivery'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( $republish_later['source_type'], $republish_later['source_id'], 99, 'email', $deliver )
    && 7 === $delivery_calls,
    'a later deliberate republish click did not deliver separately'
);

$push_calls = 0;
$push_deliver = static function() use ( &$push_calls ): bool {
    $push_calls++;
    return true;
};

meeting_schedule_identity_assert(
    iarf_notification_deliver_once( 'push_probe', 501, 123, 'push', $push_deliver )
    && 0 === $push_calls,
    'a push recipient without an active device must be terminally skipped without calling the transport'
);
$skipped_push = $GLOBALS['wpdb']->rows['push_probe|501|123|push'] ?? [];
meeting_schedule_identity_assert(
    'skipped' === ( $skipped_push['status'] ?? '' )
    && 'no_push_device' === ( $skipped_push['last_error'] ?? '' )
    && null === ( $skipped_push['sent_at'] ?? null ),
    'a no-device push must be recorded as skipped/no_push_device rather than sent'
);
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( 'push_probe', 501, 123, 'push', $push_deliver )
    && 0 === $push_calls,
    'a skipped push occurrence must remain terminal and must not retry later'
);

IARF_Push_Device_Service::$devices_by_user[124] = [ [ 'id' => 'device-1' ] ];
meeting_schedule_identity_assert(
    iarf_notification_deliver_once( 'push_probe', 502, 124, 'push', $push_deliver )
    && 1 === $push_calls,
    'a recipient with an active push device must still invoke the transport'
);
$sent_push = $GLOBALS['wpdb']->rows['push_probe|502|124|push'] ?? [];
meeting_schedule_identity_assert(
    'sent' === ( $sent_push['status'] ?? '' )
    && null === ( $sent_push['last_error'] ?? null )
    && '2026-08-09 12:00:00' === ( $sent_push['sent_at'] ?? '' ),
    'a successful device-backed push must still be recorded as sent'
);

$handlers = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php' );
$meetings = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$meetings .= file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-activity-publication-service.php' );
$controller = file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php' );
meeting_schedule_identity_assert(
    false !== strpos( $handlers, '$args[] = $occurrence_context;' )
    && false !== strpos( $handlers, '$retry_args[] = $queued_context;' )
    && false !== strpos( $handlers, 'iarf_defer_activity_notification_for_media( \'iarf_async_group_notification\', $activity_id, $attempt, $queued_context, $recipient_batch )' )
    && false !== strpos( $handlers, "\$meeting['start_at'] = \$scheduled_meeting_start_at;" )
    && false !== strpos( $handlers, '$meeting_announcement_snapshot' )
    && false !== strpos( $handlers, 'iarf_resolve_meeting_notification_occurrence_identity( $occurrence_context, $activity_meeting_id )' ),
    'meeting occurrence context must survive queueing, media deferral, retry, and activity binding'
);
meeting_schedule_identity_assert(
    false !== strpos( $handlers, 'iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $recipient_id, \'push\'' )
    && false !== strpos( $handlers, 'iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $recipient_id, \'email\'' )
    && false !== strpos( $handlers, 'iarf_notification_deliver_once( $delivery_source_type, $delivery_source_id, $recipient_id, \'in_app\'' ),
    'the scheduled occurrence identity must be applied consistently to push, email, and in-app delivery'
);
meeting_schedule_identity_assert(
    false !== strpos( $handlers, 'IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION' )
    && false !== strpos( $handlers, 'IARF_ACTIVITY_NOTIFICATION_OCCURRENCE_CONTEXT_VERSION = 3' )
    && false !== strpos( $meetings, 'iarf_activity_notification_occurrence_context_version() < 3' )
    && false !== strpos( $meetings, "'iarf_async_group_notification'" ),
    'meeting scheduling must require the v3 handler-owned occurrence-context capability before using the existing group worker'
);
meeting_schedule_identity_assert(
    false !== strpos( $controller, "'notification_occurrence_key'" )
    && false !== strpos( $controller, "'pattern' => '^[A-Za-z0-9][A-Za-z0-9_-]*$'" )
    && false !== strpos( $meetings, 'wp_generate_uuid4()' )
    && false !== strpos( $meetings, 'client-side network retry into the original request' )
    && false !== strpos( $meetings, '$this->dispatch_meeting_activity_notification( $activity_id, $republish_occurrence_context );' )
    && false !== strpos( $meetings, "bp_activity_update_meta( \$activity_id, '_iarf_suppress_email', 1 );" ),
    'republish email must validate or generate an occurrence key, while no-email republish stays suppressed'
);
meeting_schedule_identity_assert(
    false !== strpos( $meetings, 'iarf_activity_notification_occurrence_context_version() < 3' )
    && false !== strpos( $meetings, '(string) ( $meeting->announcement ?? \'\' )' )
    && false !== strpos( $meetings, '$occurrence_context' ),
    'a missing activity must be created and queued with a v3 schedule occurrence context'
);

echo "Meeting schedule notification identity test passed.\n";
