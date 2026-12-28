<?php
/**
 * Regression: a meeting first published silently can be explicitly notified
 * later without making ordinary edits, replies or unrelated activities noisy.
 * This test uses the production occurrence resolver, not a mocked identity.
 */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

function absint( $value ): int { return abs( (int) $value ); }
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function add_action( ...$args ): void { /* No WordPress hooks in this isolated test. */ }
function bp_activity_get_meta( $id, $key, $single = true ) {
    return $GLOBALS['meeting_silent_meta'][ (int) $id ][ (string) $key ] ?? '';
}

final class BP_Activity_Activity {
    public int $id;
    public string $type;
    public function __construct( int $id ) {
        $this->id = $id;
        $this->type = 'new_group_meeting';
    }
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/delivery.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/audience.php';

function assert_notification_state( bool $expected, bool $actual, string $case ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, "FAIL: {$case}\n" );
        exit( 1 );
    }
}

$activity = (object) [ 'id' => 5158, 'type' => 'new_group_meeting' ];
$GLOBALS['meeting_silent_meta'][5158] = [
    '_iarf_notification_mode_requested' => 'none',
    '_iarf_suppress_email' => 1,
    'iarf_meeting_id' => 42,
];
$republish = [
    'occurrence_kind' => 'meeting_republish',
    'meeting_id' => 42,
    'occurrence_key' => 'trustee-republish-occurrence-0001',
];

assert_notification_state( true, iarf_notification_activity_is_suppressed( $activity ), 'original silent publication' );
assert_notification_state( true, iarf_notification_activity_is_suppressed( $activity, [] ), 'silent no-email republish' );
assert_notification_state( false, iarf_notification_activity_is_suppressed( $activity, $republish ), 'explicitly requested republish' );
assert_notification_state( true, iarf_notification_activity_is_suppressed( $activity, array_merge( $republish, [ 'meeting_id' => 43 ] ) ), 'mismatched meeting' );
assert_notification_state( true, iarf_notification_activity_is_suppressed( $activity, array_merge( $republish, [ 'occurrence_key' => 'invalid!' ] ) ), 'invalid occurrence' );
assert_notification_state( true, iarf_notification_activity_is_suppressed( (object) [ 'id' => 5158, 'type' => 'activity_update' ], $republish ), 'non-meeting activity cannot bypass silence' );

$schedule = [ 'occurrence_kind' => 'meeting_schedule', 'meeting_id' => 42, 'start_at' => '2026-11-15T15:00:00Z' ];
assert_notification_state( false, iarf_notification_activity_is_suppressed( $activity, $schedule ), 'explicit scheduled meeting update' );
assert_notification_state( true, iarf_notification_activity_is_suppressed( $activity, [ 'occurrence_kind' => 'meeting_schedule', 'meeting_id' => 42 ] ), 'invalid scheduled meeting update' );

assert_notification_state( true, iarf_notification_email_is_suppressed( 5158 ), 'ordinary notification honours email suppression' );
assert_notification_state( false, iarf_notification_email_is_suppressed( 5158, 'meeting_republish' ), 'queued republish not cancelled by later silent edit' );
assert_notification_state( false, iarf_notification_email_is_suppressed( 5158, 'meeting_schedule' ), 'queued schedule notification not cancelled by later silent edit' );

$GLOBALS['meeting_silent_meta'][5158]['_iarf_notification_mode_requested'] = '';
assert_notification_state( false, iarf_notification_activity_is_suppressed( $activity ), 'normally published meeting remains notifyable' );
fwrite( STDOUT, "PASS: explicit meeting notifications bypass original silence only for valid occurrence and preserve email intent.\n" );
