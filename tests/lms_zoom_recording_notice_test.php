<?php
/**
 * A finished Zoom recording tells the course's managers which session it belongs to, once per recording. It does not
 * write the recording's link onto the session or pass it to a mail, and an empty meeting ID matches no session.
 * The group meeting handler still runs.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/integrations/class-signed-webhook-framework.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-zoom-service.php';

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ): string {
		return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
}
if ( ! function_exists( 'iarf_get_config_secret' ) ) {
	function iarf_get_config_secret( string $name ) {
		return '';
	}
}
function iarf_meetings_handle_zoom_recording_completed( $meeting_id, $recording_url ): void {
	$GLOBALS['zoom_group_calls'][] = array( (string) $meeting_id, (string) $recording_url );
}

function zoom_notice_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'Zoom recording notice: ' . $message );
	}
}

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
lifecycle_seed( $db );
$db->update( $db->prefix . 'iarf_lms_courses', array( 'instructor_id' => 9 ), array( 'id' => 5 ) );
$syllabus = $db->prefix . 'iarf_lms_syllabus';
$db->insert( $syllabus, array( 'id' => 41, 'course_id' => 5, 'title' => 'Session one', 'zoom_meeting_id' => '8800111' ) );
$db->insert( $syllabus, array( 'id' => 42, 'course_id' => 5, 'title' => 'Unlinked session', 'zoom_meeting_id' => '' ) );

$recording_url = 'https://zoom.example.test/rec/share/private-link';
$event = new IARF_Verified_Webhook( 'zoom', 'evt-1', 'recording.completed', 'acct-1', str_repeat( 'a', 64 ), 'key-1', array(
	'meeting_id'    => '8800111',
	'recording_url' => $recording_url,
) );

$result = ( new IARF_LMS_Zoom_Service() )->apply_verified_webhook( $event );
zoom_notice_check( $result instanceof IARF_Webhook_Dispatch_Result, 'the recording was not accepted' );
$notify = $result->after_commit();
$notify();

$mails = $GLOBALS['lifecycle_mail'] ?? array();
$recipients = array_column( $mails, 'to' );
sort( $recipients );
zoom_notice_check( array( 'manager7@example.test', 'manager9@example.test' ) === $recipients, 'the course managers were not told once each (' . implode( ', ', $recipients ) . ')' );
foreach ( $mails as $mail ) {
	zoom_notice_check( str_contains( (string) $mail['subject'], 'Session one' ), 'the notice does not name the session' );
	zoom_notice_check( str_contains( (string) $mail['content'], 'Session one' ), 'the notice body does not name the session' );
	zoom_notice_check( str_ends_with( (string) $mail['link'], '/network/courses/lifecycle-course/manage/content' ), 'the notice does not link to the course editor' );
	zoom_notice_check( ! str_contains( json_encode( $mail ), $recording_url ), 'the Zoom recording link was passed on in a notice' );
}

zoom_notice_check( array( array( '8800111', $recording_url ) ) === ( $GLOBALS['zoom_group_calls'] ?? array() ), 'the group meeting handler did not receive the recording' );
foreach ( $db->statements as $statement ) {
	zoom_notice_check( ! str_contains( $statement, 'recording_url' ), 'the recording link is still written to the session: ' . $statement );
}

// Zoom retries the same recording: it is announced once.
$notify();
zoom_notice_check( 2 === count( $GLOBALS['lifecycle_mail'] ), 'the same recording was announced again' );

// A recording without a meeting ID matches no session, so it sends no notice.
$without_meeting = new IARF_Verified_Webhook( 'zoom', 'evt-2', 'recording.completed', 'acct-1', str_repeat( 'b', 64 ), 'key-1', array(
	'meeting_id'    => '',
	'recording_url' => 'https://zoom.example.test/rec/share/other',
) );
$without = ( new IARF_LMS_Zoom_Service() )->apply_verified_webhook( $without_meeting );
zoom_notice_check( $without instanceof IARF_Webhook_Dispatch_Result, 'a recording without a meeting ID was not accepted' );
$without->after_commit()();
zoom_notice_check( 2 === count( $GLOBALS['lifecycle_mail'] ), 'a recording without a meeting ID reached the sessions that have no Zoom meeting' );

echo "LMS Zoom recording notice test passed.\n";
