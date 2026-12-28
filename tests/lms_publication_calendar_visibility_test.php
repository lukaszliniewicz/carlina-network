<?php
/**
 * Returning a course to draft hides its future sessions from the calendar and stops their reminders;
 * publishing it again shows the same events, by id, and their reminders work again.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-notification-policy.php';

/** The calendar status of one event row. */
function calendar_event_status( Publication_Lifecycle_Database $db, int $id ): string {
	return (string) $db->get_var( $db->prepare( 'SELECT status FROM %i WHERE id = %d', $db->prefix . 'iarf_cal_events', $id ) );
}

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();

// Event rows as the publisher writes them: a series with two sessions, one of them past, a session an
// editor set aside, and events of another course and of no course.
$calendar_rows = array(
	array( 101, 'series', 'approved', '2026-03-01 18:00:00', 'iarf_lms', 5, 31, 0 ),
	array( 102, 'session', 'approved', '2026-03-08 18:00:00', 'iarf_lms', 5, 41, 101 ),
	array( 103, 'session', 'approved', '2025-12-15 18:00:00', 'iarf_lms', 5, 42, 101 ),
	array( 104, 'session', 'pending', '2026-03-15 18:00:00', 'iarf_lms', 5, 43, 101 ),
	array( 105, 'session', 'approved', '2026-03-20 18:00:00', 'manual', 0, 0, 0 ),
	array( 106, 'session', 'approved', '2026-03-22 18:00:00', 'iarf_lms', 6, 51, 0 ),
	array( 107, 'parent', 'approved', '2025-12-01 18:00:00', 'iarf_lms', 5, 60, 0 ),
	array( 108, 'session', 'approved', '2025-12-01 18:00:00', 'iarf_lms', 5, 61, 107 ),
	array( 109, 'session', 'approved', '2026-04-01 18:00:00', 'iarf_lms', 5, 62, 107 ),
	array( 110, 'parent', 'approved', '2025-11-01 18:00:00', 'iarf_lms', 5, 70, 0 ),
	array( 111, 'session', 'approved', '2025-11-08 18:00:00', 'iarf_lms', 5, 71, 110 ),
);
foreach ( $calendar_rows as $row ) {
	$db->query( $db->prepare(
		'INSERT INTO %i (id, event_type, status, start_date, source_type, source_id, source_sub_id, parent_id) VALUES (%d, %s, %s, %s, %s, %d, %d, %d)',
		$db->prefix . 'iarf_cal_events',
		...$row
	) );
}

// The reminder policy is chosen with the first release, so it must be read from it once the course is in draft.
$first = $service->request_publication( 5, 2, 7, null, array( 'reminders' => 'suppress' ) );
lifecycle_check( ! is_wp_error( $first ), 'first publication refused: ' . ( is_wp_error( $first ) ? $first->get_error_code() : '' ) );
$first_revision = (int) $first['revision_id'];
lifecycle_run_jobs( $service, $db, $first_revision );
lifecycle_expect_published( $db, $first_revision, 'first publication' );
lifecycle_check( 'approved' === calendar_event_status( $db, 102 ), 'a future session of a published course is not approved' );

// Published translations, which the withdrawal sets back. The stand-in answers UTC_TIMESTAMP() with a fixed moment.
$db->query( $db->prepare( 'INSERT INTO %i (id, course_id, entity_type, entity_id, language_code, workflow_status, source_hash, provenance) VALUES (1, 5, %s, 5, %s, %s, %s, %s)', $db->prefix . 'iarf_lms_localizations', 'course', 'pl', 'published', '', '' ) );
$db->query( $db->prepare( 'INSERT INTO %i (id, course_id, language_code, delivery_level, workflow_status) VALUES (1, 5, %s, %s, %s)', $db->prefix . 'iarf_lms_course_languages', 'pl', 'text', 'published' ) );
$stamp_of = static fn( string $table, int $id ): string => (string) $db->get_var( $db->prepare( 'SELECT updated_at FROM %i WHERE id = %d', $db->prefix . $table, $id ) );

$withdrawn = $service->withdraw_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $withdrawn ), 'withdrawal refused: ' . ( is_wp_error( $withdrawn ) ? $withdrawn->get_error_code() : '' ) );
foreach ( array( 'iarf_lms_courses' => 5, 'iarf_lms_localizations' => 1, 'iarf_lms_course_languages' => 1, 'iarf_cal_events' => 102 ) as $table => $id ) {
	lifecycle_check( LIFECYCLE_NOW === $stamp_of( $table, $id ), "the withdrawal did not stamp {$table} in UTC" );
}
lifecycle_check( '' === $stamp_of( 'iarf_cal_events', 103 ), 'the withdrawal stamped a session it did not change' );
$db->query( $db->prepare( 'DELETE FROM %i WHERE course_id = 5', $db->prefix . 'iarf_lms_localizations' ) );
$db->query( $db->prepare( 'DELETE FROM %i WHERE course_id = 5', $db->prefix . 'iarf_lms_course_languages' ) );
$db->query( $db->prepare( 'UPDATE %i SET updated_at = NULL WHERE id = 102', $db->prefix . 'iarf_cal_events' ) );
lifecycle_check( 'lms_hidden' === calendar_event_status( $db, 101 ) && 'lms_hidden' === calendar_event_status( $db, 102 ), 'the future sessions of a withdrawn course are still on the calendar' );
lifecycle_check( 'approved' === calendar_event_status( $db, 103 ), 'a session that had already started was hidden by the withdrawal' );
lifecycle_check( 'pending' === calendar_event_status( $db, 104 ), 'the withdrawal changed a session an editor had set aside' );
lifecycle_check( 'lms_hidden' === calendar_event_status( $db, 107 ) && 'lms_hidden' === calendar_event_status( $db, 109 ), 'a series that has begun still lists its coming sessions' );
lifecycle_check( 'approved' === calendar_event_status( $db, 108 ) && 'approved' === calendar_event_status( $db, 110 ) && 'approved' === calendar_event_status( $db, 111 ), 'the withdrawal hid sessions or a series that are over' );
lifecycle_check( 'approved' === calendar_event_status( $db, 105 ) && 'approved' === calendar_event_status( $db, 106 ), 'the withdrawal changed an event that is not one of this course\'s sessions' );

$hidden_session = (object) array( 'source_type' => 'iarf_lms', 'source_id' => 5, 'parent_id' => 101 );
lifecycle_check( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_event( $hidden_session )['reminders'], 'the reminder policy of a course in draft was not read from its last release' );

$changed = lifecycle_edit_draft( $db, 'Session one, revised' );
$preview = $service->preview_publication( 5, $changed );
lifecycle_check( ! is_wp_error( $preview ), 'review after withdrawal refused: ' . ( is_wp_error( $preview ) ? $preview->get_error_code() : '' ) );
$again = $service->request_publication( 5, $changed, 7, null, null, $preview['review_token'] );
lifecycle_check( ! is_wp_error( $again ), 'publication after withdrawal refused: ' . ( is_wp_error( $again ) ? $again->get_error_code() : '' ) );
$second_revision = (int) $again['revision_id'];
lifecycle_run_jobs( $service, $db, $second_revision );
lifecycle_expect_published( $db, $second_revision, 'publication after withdrawal' );

lifecycle_check( LIFECYCLE_NOW === $stamp_of( 'iarf_cal_events', 102 ), 'publishing again did not stamp the session it showed in UTC' );
lifecycle_check( 'approved' === calendar_event_status( $db, 101 ) && 'approved' === calendar_event_status( $db, 102 ) && 'approved' === calendar_event_status( $db, 107 ) && 'approved' === calendar_event_status( $db, 109 ), 'publishing again did not show the same sessions again' );
lifecycle_check( 'approved' === calendar_event_status( $db, 103 ) && 'pending' === calendar_event_status( $db, 104 ) && 'approved' === calendar_event_status( $db, 105 ) && 'approved' === calendar_event_status( $db, 106 ), 'publishing again changed an event it should have left alone' );
lifecycle_check( 'inherit' === IARF_LMS_Publication_Notification_Policy::for_event( $hidden_session )['reminders'], 'reminders do not follow the policy of the release that is live' );

echo "LMS publication calendar visibility test passed.\n";
