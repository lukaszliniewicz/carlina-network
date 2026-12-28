<?php
/**
 * Saving the provider journal with the value it already holds keeps the worker's lease, and a worker that has lost the lease still cannot save it.
 */
declare(strict_types=1);

require_once __DIR__ . '/fixtures/lms-publication-lifecycle-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$db = new Publication_Lifecycle_Database();
$GLOBALS['wpdb'] = $db;
wp_set_current_user( 7 );
lifecycle_seed( $db );
$service = new IARF_LMS_Publication_Service();
$jobs    = $db->prefix . 'iarf_lms_sync_jobs';

$request = $service->request_publication( 5, 2, 7 );
lifecycle_check( ! is_wp_error( $request ), 'request refused: ' . ( is_wp_error( $request ) ? $request->get_error_code() : '' ) );
$job_id = (int) $db->get_var( $db->prepare( 'SELECT id FROM %i WHERE revision_id = %d AND job_type = %s', $jobs, (int) $request['revision_id'], 'promote' ) );

// A worker holds the job and has written 'planned' for a calendar event.
$planned  = array( 'integration_operations' => array( 'calendar:create:31' => array( 'status' => 'planned' ) ) );
$executing = array( 'integration_operations' => array( 'calendar:create:31' => array( 'status' => 'executing' ) ) );
$db->update( $jobs, array( 'job_status' => 'running', 'lease_token' => 'lease-a', 'before_state' => json_encode( $planned ) ), array( 'id' => $job_id ) );

// MySQL reports no changed row for a value that is already stored.
$GLOBALS['lifecycle_changed_rows'] = true;
$integration = new IARF_LMS_Course_Publication_Integration_Service( static fn() => null );
$persist     = new ReflectionMethod( $integration, 'persist_publication_integration_journal' );

// A run that stopped after 'planned' writes the same entry again. It still holds the lease, so the save succeeds.
$again = $persist->invoke( $integration, $job_id, $planned, 'lease-a' );
lifecycle_check( true === $again, 'an identical journal entry was read as a lost lease' );

// A changed entry is saved.
$saved = $persist->invoke( $integration, $job_id, $executing, 'lease-a' );
lifecycle_check( true === $saved, 'a changed journal entry was not saved' );
$stored = json_decode( (string) $db->get_var( $db->prepare( 'SELECT before_state FROM %i WHERE id = %d', $jobs, $job_id ) ), true );
lifecycle_check( 'executing' === ( $stored['integration_operations']['calendar:create:31']['status'] ?? '' ), 'the changed journal entry was not stored' );

// A worker that does not hold the lease cannot save the journal, even with the same entry.
$lost = $persist->invoke( $integration, $job_id, $executing, 'lease-b' );
lifecycle_check( is_wp_error( $lost ) && 'publication_job_lease_lost' === $lost->get_error_code(), 'a worker without the lease could save the journal' );

echo "LMS publication journal rewrite test passed.\n";
