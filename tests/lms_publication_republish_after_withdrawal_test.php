<?php
/**
 * A course returned to draft is reviewed and published again, and its announcement card comes back.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();

$first = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $first ), 'first publication refused: ' . ( is_wp_error( $first ) ? $first->get_error_code() : '' ) );
$first_revision = (int) $first['revision_id'];
lifecycle_run_jobs( $service, $db, $first_revision );
lifecycle_expect_published( $db, $first_revision, 'first publication' );

$withdrawn = $service->withdraw_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $withdrawn ), 'withdrawal refused: ' . ( is_wp_error( $withdrawn ) ? $withdrawn->get_error_code() : '' ) );

$changed = lifecycle_edit_draft( $db, 'Session one, revised' );
$preview = $service->preview_publication( 5, $changed );
lifecycle_check( ! is_wp_error( $preview ), 'review after withdrawal refused: ' . ( is_wp_error( $preview ) ? $preview->get_error_code() : '' ) );

$again = $service->request_publication( 5, $changed, 7, null, null, $preview['review_token'] );
lifecycle_check( ! is_wp_error( $again ), 'publish after withdrawal refused: ' . ( is_wp_error( $again ) ? $again->get_error_code() : '' ) );
$second_revision = (int) $again['revision_id'];
lifecycle_run_jobs( $service, $db, $second_revision );
lifecycle_expect_published( $db, $second_revision, 'publish after withdrawal' );
lifecycle_check( array( 'announce', 'refresh', 'announce' ) === lifecycle_activity(), 'publishing after a withdrawal did not create the announcement card' );

echo "LMS publication republish after withdrawal test passed.\n";
