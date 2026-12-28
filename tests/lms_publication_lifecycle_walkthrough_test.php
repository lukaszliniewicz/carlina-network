<?php
/**
 * One course walks the whole cycle through the real publisher: publish, return to draft,
 * change, review, publish again, then cancel and publish the same draft again.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();

// 1. Publish for the first time: no earlier release, so the announcement card is created.
$first = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $first ), 'first publication refused: ' . ( is_wp_error( $first ) ? $first->get_error_code() : '' ) );
$first_revision = (int) $first['revision_id'];
lifecycle_run_jobs( $service, $db, $first_revision );
lifecycle_expect_published( $db, $first_revision, 'first publication' );
lifecycle_check( array( 'announce' ) === lifecycle_activity(), 'first publication did not create its announcement card' );

// 2. Return to draft. The published revision stays as the pointer.
$withdrawn = $service->withdraw_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $withdrawn ), 'withdrawal refused: ' . ( is_wp_error( $withdrawn ) ? $withdrawn->get_error_code() : '' ) );
$course = lifecycle_course( $db );
lifecycle_check( 'draft' === $course->status && $first_revision === (int) $course->published_revision_id, 'withdrawal did not leave a draft with its pointer' );

// 3. Change the draft, then review it.
$changed = lifecycle_edit_draft( $db, 'Session one, revised' );
$preview = $service->preview_publication( 5, $changed );
lifecycle_check( ! is_wp_error( $preview ), 'review after a change refused: ' . ( is_wp_error( $preview ) ? $preview->get_error_code() : '' ) );
lifecycle_check( ! empty( $preview['review_token'] ), 'review returned no token' );

// 4. Publish again with the reviewed token; the withdrawal removed the card, so it is created again.
$again = $service->request_publication( 5, $changed, 7, null, null, $preview['review_token'] );
lifecycle_check( ! is_wp_error( $again ), 'publish after review refused: ' . ( is_wp_error( $again ) ? $again->get_error_code() : '' ) );
$second_revision = (int) $again['revision_id'];
lifecycle_run_jobs( $service, $db, $second_revision );
lifecycle_expect_published( $db, $second_revision, 'publish again' );
lifecycle_check( array( 'announce', 'refresh', 'announce' ) === lifecycle_activity(), 'publishing again after a withdrawal did not create the announcement card' );

// 5. Cancel a request for a changed draft, then publish the same draft again.
$changed   = lifecycle_edit_draft( $db, 'Session one, revised again' );
$candidate = $service->request_publication( 5, $changed, 7 );
lifecycle_check( ! is_wp_error( $candidate ), 'request before cancellation refused: ' . ( is_wp_error( $candidate ) ? $candidate->get_error_code() : '' ) );
$cancelled = $service->cancel_publication_request( 5, (int) $candidate['revision_id'], $changed, 7 );
lifecycle_check( ! is_wp_error( $cancelled ), 'cancellation refused: ' . ( is_wp_error( $cancelled ) ? $cancelled->get_error_code() : '' ) );
$current   = (int) lifecycle_course( $db )->content_revision;
$republished = $service->request_publication( 5, $current, 7 );
lifecycle_check( ! is_wp_error( $republished ), 'publish after cancellation refused: ' . ( is_wp_error( $republished ) ? $republished->get_error_code() : '' ) );
$third_revision = (int) $republished['revision_id'];
lifecycle_run_jobs( $service, $db, $third_revision );
lifecycle_expect_published( $db, $third_revision, 'publish after cancellation' );

echo "LMS publication lifecycle walk-through passed.\n";
