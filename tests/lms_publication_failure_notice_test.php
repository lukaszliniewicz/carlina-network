<?php
/**
 * A publication that fails for good tells the person who asked for it, once, with the reason and a link to the course
 * editor. Nobody else is told.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';

function bp_core_current_time(): string { return '2026-01-01 00:00:00'; }
function bp_notifications_add_notification( array $item ): int {
	$GLOBALS['lifecycle_bell'][] = $item;
	return count( $GLOBALS['lifecycle_bell'] );
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-notices.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
lifecycle_seed( $db );
$courses   = $db->prefix . 'iarf_lms_courses';
$revisions = $db->prefix . 'iarf_lms_course_revisions';

// Manager 7 asked for the publication; instructor 9 also manages the course, so a notice to them would show up here.
$db->update( $courses, array( 'instructor_id' => 9 ), array( 'id' => 5 ) );
$failed_revision = array(
	'id' => 21, 'course_id' => 5, 'content_revision' => 3, 'revision_state' => 'failed',
	'payload' => '{}', 'checksum' => 'checksum-21', 'author_user_id' => 7,
);
$db->insert( $revisions, $failed_revision );

$listeners = $GLOBALS['lifecycle_hooks']['iarf_lms_publication_failed'] ?? array();
lifecycle_check( array( 'IARF_LMS_Publication_Notices', 'failed_publication' ) === ( $listeners[0] ?? null ), 'a background publication failure has no notice listener' );

$reason = 'The job has used all its attempts and its last run ended without a result.';
IARF_LMS_Publication_Notices::failed_publication( 5, 21, 'publication_attempts_exhausted', $reason );
$mail = $GLOBALS['lifecycle_mail'] ?? array();
lifecycle_check( 1 === count( $mail ), 'the person who asked for the publication was not told once' );
lifecycle_check( 'manager7@example.test' === $mail[0]['to'], 'the failure notice went to someone other than the person who asked for the publication' );
lifecycle_check( str_contains( (string) $mail[0]['subject'], 'Lifecycle course' ), 'the failure notice does not name the course' );
lifecycle_check( str_contains( (string) $mail[0]['content'], $reason ), 'the failure notice does not give the reason' );
lifecycle_check( str_ends_with( (string) $mail[0]['link'], '/network/courses/lifecycle-course/manage/content' ), 'the failure notice does not link to the course editor' );

// The same failure is announced once, however often it is reported.
IARF_LMS_Publication_Notices::failed_publication( 5, 21, 'publication_attempts_exhausted', $reason );
lifecycle_check( 1 === count( $GLOBALS['lifecycle_mail'] ), 'the same failure was announced twice' );

// A person who can no longer manage the course gets no link to an editor they cannot open.
$db->insert( $revisions, array_replace( $failed_revision, array( 'id' => 22, 'checksum' => 'checksum-22', 'author_user_id' => 8 ) ) );
IARF_LMS_Publication_Notices::failed_publication( 5, 22, 'publication_attempts_exhausted', $reason );
lifecycle_check( 1 === count( $GLOBALS['lifecycle_mail'] ), 'a person who no longer manages the course was sent the failure notice' );

// The same person finds it once among their notifications, whatever happens to the e-mail.
$bell = $GLOBALS['lifecycle_bell'] ?? array();
lifecycle_check( 1 === count( $bell ), 'the failure is not listed exactly once among the notifications: ' . count( $bell ) );
lifecycle_check( array( 7, 5, 21, 'lms', 'publication_failed' ) === array( $bell[0]['user_id'], $bell[0]['item_id'], $bell[0]['secondary_item_id'], $bell[0]['component_name'], $bell[0]['component_action'] ), 'the notification does not name the person, the course and the publication' );

echo "LMS publication failure notice test passed.\n";
