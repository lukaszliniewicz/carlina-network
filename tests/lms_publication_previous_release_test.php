<?php
/**
 * The release that an announcement or a recording check compares with is one that went live.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();

// An attempt that an edit superseded before anything went live does not count as a release.
$abandoned = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $abandoned ), 'abandoned attempt refused: ' . ( is_wp_error( $abandoned ) ? $abandoned->get_error_code() : '' ) );
$changed = lifecycle_edit_draft( $db, 'Session one, revised' );
$service->supersede_stale_candidates( 5, $changed );
lifecycle_check( 'superseded' === lifecycle_revision( $db, (int) $abandoned['revision_id'] )->revision_state, 'the edit did not supersede the attempt' );

$first = $service->request_publication( 5, $changed, 7 );
lifecycle_check( ! is_wp_error( $first ), 'first publication refused: ' . ( is_wp_error( $first ) ? $first->get_error_code() : '' ) );
lifecycle_run_jobs( $service, $db, (int) $first['revision_id'] );
lifecycle_expect_published( $db, (int) $first['revision_id'], 'first publication' );
lifecycle_check( array( 'announce' ) === lifecycle_activity(), 'an abandoned attempt before the first release replaced its announcement' );

// A later attempt that is superseded does not replace the release as the comparison point.
$first_content = $changed;
$changed       = lifecycle_edit_draft( $db, 'Session one, third' );
$later         = $service->request_publication( 5, $changed, 7 );
lifecycle_check( ! is_wp_error( $later ), 'later attempt refused: ' . ( is_wp_error( $later ) ? $later->get_error_code() : '' ) );
$changed = lifecycle_edit_draft( $db, 'Session one, fourth' );
$service->supersede_stale_candidates( 5, $changed );

$next = $service->request_publication( 5, $changed, 7 );
lifecycle_check( ! is_wp_error( $next ), 'publication after a superseded attempt refused: ' . ( is_wp_error( $next ) ? $next->get_error_code() : '' ) );
$next_revision = (int) $next['revision_id'];
$previous      = ( new ReflectionMethod( IARF_LMS_Publication_Service::class, 'get_previous_published_snapshot_for_revision' ) )
	->invoke( $service, 5, $next_revision );
lifecycle_check( is_array( $previous ) && $first_content === (int) ( $previous['course']['content_revision'] ?? 0 ), 'the comparison point is not the last release' );

echo "LMS publication previous release test passed.\n";
