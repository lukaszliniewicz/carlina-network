<?php
/** Review-scope token and admission behavior using the real request owner. */
declare(strict_types=1);
define( 'IARF_PUBLICATION_GUARD_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_publication_transaction_guard_test.php';
$db = transaction_guard_new_db( 'review_token', [ 'start_result' => 0 ] );
$service = new IARF_LMS_Publication_Service();
$preview = $service->preview_publication( 5, 2 );
transaction_guard_assert( ! is_wp_error( $preview ), 'Token preview failed: ' . ( is_wp_error($preview) ? $preview->get_error_code() : '' ), $db );
$token = $preview['review_token'];
$repeat = $service->preview_publication( 5, 2, true );
transaction_guard_assert( $token === $repeat['review_token'], 'Token depended on include_values.', $db );
$result = $service->request_publication( 5,2,7,'required',null,str_repeat('0',64) );
transaction_guard_expect_error( $result, 'publication_preview_conflict',409,null,'stale review token',$db );
transaction_guard_assert( [] === $db->inserts && [] === $db->updates && 0 === IARF_Course_Service::$validation_calls, 'Stale token wrote or preflighted.', $db );
$result = $service->request_publication( 5,2,7,'required',[ 'announcements' => 'suppress' ],$token );
transaction_guard_expect_error( $result, 'publication_preview_conflict',409,null,'changed notification policy',$db );
transaction_guard_assert( [] === $db->inserts && 0 === IARF_Course_Service::$validation_calls, 'Changed policy wrote or preflighted.', $db );
$db = transaction_guard_new_db( 'review_content_race', [ 'start_result' => 0 ] );
$token = $service->preview_publication(5,2)['review_token'];
IARF_Course_Service::$preflight_callback = static function() { $GLOBALS['wpdb']->course_overrides['title'] = 'Changed without revision fence'; };
$result = $service->request_publication(5,2,7,'required',null,$token);
transaction_guard_expect_error( $result,'publication_preview_conflict',409,null,'content changed after preflight',$db );
transaction_guard_assert( [] === $db->inserts && [] === $db->updates, 'Racing content mismatch inserted candidate/jobs.', $db );
$db = transaction_guard_new_db( 'review_pointer_race', [ 'start_result' => 0 ] );
$token = $service->preview_publication(5,2)['review_token'];
IARF_Course_Service::$preflight_callback = static function() { $GLOBALS['wpdb']->course_overrides['published_revision_id'] = 77; };
$result = $service->request_publication(5,2,7,'required',null,$token);
transaction_guard_expect_error( $result,'publication_preview_conflict',409,null,'published pointer drift',$db );
transaction_guard_assert( [] === $db->inserts && [] === $db->updates, 'Pointer drift inserted candidate/jobs.', $db );
$db = transaction_guard_new_db( 'review_valid', [ 'start_result' => 0 ] );
$token = $service->preview_publication(5,2)['review_token'];
$result = $service->request_publication(5,2,7,'required',null,$token);
transaction_guard_assert( ! is_wp_error( $result ), 'Matching token rejected: ' . ( is_wp_error($result) ? $result->get_error_code() : '' ), $db );
$payload = json_decode($db->inserts[0]['data']['payload'],true);
transaction_guard_assert( $token === $payload['publication_options']['reviewed_scope_checksum'] && 'primary' === $payload['publication_options']['caption_delivery_policy'], 'Review checksum or caption policy not frozen.', $db );
$db->mode = 'review_replay';
$revision_id = (int) $result['revision_id'];
$db->revision_rows[$revision_id]['revision_state'] = 'published';
$db->course_overrides['published_revision_id'] = $revision_id;
$insert_count = count($db->inserts); $update_count = count($db->updates); $schedule_count = count($GLOBALS['publication_transaction_scheduled']); $preflight_count = IARF_Course_Service::$validation_calls;
$receipt = $service->request_publication(5,2,7,'required',null,$token);
transaction_guard_assert( ! is_wp_error($receipt) && $revision_id === $receipt['revision_id'] && 'published' === $receipt['revision_state'], 'Original frozen token could not recover promoted request receipt.', $db );
transaction_guard_assert( $insert_count === count($db->inserts) && $update_count === count($db->updates) && $schedule_count === count($GLOBALS['publication_transaction_scheduled']) && $preflight_count === IARF_Course_Service::$validation_calls, 'Receipt replay mutated or scheduled work.', $db );
$wrong_policy = $service->request_publication(5,2,7,'required',['announcements'=>'suppress'],$token);
transaction_guard_expect_error($wrong_policy,'publication_notification_policy_conflict',409,null,'receipt replay policy conflict',$db);
$wrong_zoom = $service->request_publication(5,2,7,'defer',null,$token);
transaction_guard_expect_error($wrong_zoom,'publication_zoom_policy_conflict',409,null,'receipt replay zoom conflict',$db);
$wrong_token = $service->request_publication(5,2,7,'required',null,str_repeat('0',64));
transaction_guard_expect_error($wrong_token,'publication_preview_conflict',409,null,'receipt replay unrelated token',$db);
$db->revision_rows[$revision_id]['revision_state'] = 'superseded';
$db->revision_rows[$revision_id]['failure_code'] = 'publication_cancelled';
$cancelled_receipt = $service->request_publication(5,2,7,'required',null,$token);
transaction_guard_assert( is_wp_error($cancelled_receipt), 'Frozen token reopened a cancelled request.', $db );
// Produce the candidate through the real request/builder, then model a failed
// legacy request whose immutable content predates an artificial same-revision edit.
function review_failed_deferred_fixture(): array {
    $db = transaction_guard_new_db( 'review_failed_create', [ 'start_result' => 0, 'apply_retry_updates' => true ] );
    $db->course_overrides['title'] = 'Frozen immutable content';
    $service = new IARF_LMS_Publication_Service();
    $created = $service->request_publication( 5, 2, 7, 'defer', [ 'announcements' => 'suppress' ] );
    transaction_guard_assert( ! is_wp_error( $created ), 'Failed-retry fixture could not produce real candidate.', $db );
    $revision_id = $created['revision_id'];
    $snapshot = json_decode( $db->revision_rows[$revision_id]['payload'], true );
    unset( $snapshot['publication_options']['review_token'], $snapshot['publication_options']['reviewed_scope_checksum'], $snapshot['publication_options']['caption_delivery_policy'] );
    $payload = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    $db->revision_rows[$revision_id]['payload'] = $payload;
    $db->revision_rows[$revision_id]['checksum'] = hash( 'sha256', $payload );
    $db->revision_rows[$revision_id]['revision_state'] = 'failed';
    $db->revision_rows[$revision_id]['failure_code'] = 'fixture_failure';
    foreach ( $db->job_rows[$revision_id] as $index => &$job ) {
        $job['job_status'] = 0 === $index ? 'succeeded' : ( 1 === $index ? 'failed' : 'cancelled' );
        $job['next_attempt_at'] = null;
        $job['completed_at'] = 0 === $index ? '2026-10-25 12:00:00' : null;
    }
    unset( $job );
    $db->course_overrides['title'] = 'Fresh working content';
    $db->mode = 'review_replay';
    IARF_Course_Service::$validation_calls = 0;
    return [ $db, $service, $revision_id, $payload ];
}
[ $db, $service, $revision_id, $frozen_payload ] = review_failed_deferred_fixture();
$preview = $service->preview_publication( 5, 2, true );
transaction_guard_assert( ! is_wp_error( $preview ) && 'defer' === $preview['publication_effects']['zoom_policy'], 'Omitted failed-request preview did not adopt frozen Zoom policy.', $db );
transaction_guard_assert( 'immutable_request' === $preview['reviewed_scope']['candidate_source'] && [] === $preview['preview_allocation'], 'Immutable preview claimed working content or stale allocation metadata.', $db );
transaction_guard_assert( 'all' === $preview['publication_effects']['caption_delivery_policy'] && 'suppress' === $preview['notification_policy']['announcements'], 'Frozen legacy caption/notification policy changed.', $db );
$title_change = array_values( array_filter( $preview['draft_changes']['text'], static function ( $row ) { return 'course.title' === $row['path']; } ) )[0] ?? null;
transaction_guard_assert( 'Frozen immutable content' === ( $title_change['after']['value'] ?? null ), 'Immutable preview described fresh same-revision content.', $db );
$writes = count( $db->updates ); $inserts = count( $db->inserts ); $schedules = count( $GLOBALS['publication_transaction_scheduled'] );
$conflicting_preview = $service->preview_publication( 5, 2, false, null, 'required' );
transaction_guard_expect_error( $conflicting_preview, 'publication_zoom_policy_conflict', 409, null, 'failed preview Zoom conflict', $db );
transaction_guard_assert( 'This content revision already has a different immutable Zoom policy.' === $conflicting_preview->get_error_message() && $revision_id === $conflicting_preview->get_error_data()['revision_id'], 'Zoom conflict lost its exact contract.', $db );
$conflicting_request = $service->request_publication( 5, 2, 7, 'required', null, $preview['review_token'] );
transaction_guard_expect_error( $conflicting_request, 'publication_zoom_policy_conflict', 409, null, 'failed retry Zoom conflict', $db );
transaction_guard_assert( $writes === count( $db->updates ) && $inserts === count( $db->inserts ) && $schedules === count( $GLOBALS['publication_transaction_scheduled'] ), 'Explicit Zoom conflict wrote or scheduled jobs.', $db );
$completed = $db->job_rows[$revision_id][0];
$retry = $service->request_publication( 5, 2, 7, null, null, $preview['review_token'] );
transaction_guard_assert( ! is_wp_error( $retry ) && 'resumed' === $retry['recovery_action'] && 'defer' === $retry['zoom_policy'], 'Reviewed omitted-policy retry did not resume frozen deferred request.', $db );
transaction_guard_assert( $frozen_payload === $db->revision_rows[$revision_id]['payload'] && $completed === $db->job_rows[$revision_id][0] && $inserts === count( $db->inserts ) && 0 === IARF_Course_Service::$validation_calls, 'Reviewed retry changed immutable content/completed work or allocated/preflighted.', $db );
[ $db, $service, $revision_id, $frozen_payload ] = review_failed_deferred_fixture();
$completed = $db->job_rows[$revision_id][0];
$legacy_retry = $service->request_publication( 5, 2, 7, 'required' );
transaction_guard_assert( ! is_wp_error( $legacy_retry ) && 'resumed' === $legacy_retry['recovery_action'] && 'defer' === $legacy_retry['zoom_policy'] && $completed === $db->job_rows[$revision_id][0] && $frozen_payload === $db->revision_rows[$revision_id]['payload'], 'Tokenless legacy retry semantics changed.', $db );
[ $db, $service, $revision_id ] = review_failed_deferred_fixture();
$db->revision_rows[$revision_id]['payload'] = '{broken';
$writes = count( $db->updates ); $schedules = count( $GLOBALS['publication_transaction_scheduled'] );
$invalid_retry = $service->request_publication( 5, 2, 7, null, null, str_repeat( 'a', 64 ) );
transaction_guard_expect_error( $invalid_retry, 'publication_preview_read_failed', 503, null, 'invalid immutable reviewed retry', $db );
transaction_guard_assert( $writes === count( $db->updates ) && $schedules === count( $GLOBALS['publication_transaction_scheduled'] ), 'Invalid immutable reviewed retry changed jobs.', $db );
$db = transaction_guard_new_db( 'review_new_defaults', [ 'start_result' => 0 ] );
$service = new IARF_LMS_Publication_Service();
$new_preview = $service->preview_publication( 5, 2 );
transaction_guard_assert( 'required' === $new_preview['publication_effects']['zoom_policy'] && 'working_draft' === $new_preview['reviewed_scope']['candidate_source'], 'New-request preview lost required Zoom default.', $db );
$new_request = $service->request_publication( 5, 2, 7 );
transaction_guard_assert( ! is_wp_error( $new_request ) && 'required' === $new_request['zoom_policy'], 'New request lost required Zoom default.', $db );
// The authority label changes after allocation, but unchanged approved content
// and effects retain the original token through failure and receipt recovery.
$db = transaction_guard_new_db( 'review_deferred_roundtrip', [ 'start_result' => 0, 'apply_retry_updates' => true ] );
$service = new IARF_LMS_Publication_Service();
$original_preview = $service->preview_publication( 5, 2, false, null, 'defer' );
$original_token = $original_preview['review_token'];
$created = $service->request_publication( 5, 2, 7, 'defer', null, $original_token );
transaction_guard_assert( ! is_wp_error( $created ), 'Deferred reviewed roundtrip could not allocate actual candidate.', $db );
$revision_id = $created['revision_id'];
$frozen_payload = $db->revision_rows[$revision_id]['payload'];
$db->revision_rows[$revision_id]['revision_state'] = 'failed';
$db->revision_rows[$revision_id]['failure_code'] = 'fixture_failure';
foreach ( $db->job_rows[$revision_id] as $index => &$job ) {
    $job['job_status'] = 0 === $index ? 'succeeded' : ( 1 === $index ? 'failed' : 'cancelled' );
    $job['next_attempt_at'] = null;
}
unset( $job );
$db->mode = 'review_replay';
$retry_preview = $service->preview_publication( 5, 2 );
transaction_guard_assert( ! is_wp_error( $retry_preview ) && 'defer' === $retry_preview['publication_effects']['zoom_policy'] && 'immutable_request' === $retry_preview['reviewed_scope']['candidate_source'], 'Deferred retry preview lost frozen provider policy/authority.', $db );
transaction_guard_assert( $original_token === $retry_preview['review_token'], 'Read-authority metadata changed an otherwise identical reviewed token.', $db );
transaction_guard_assert( 'immutable request content without publication_options' === $retry_preview['checksum_scope'] && 'build_snapshot output before publication preflight and publication_options' === $original_preview['checksum_scope'] && true === $retry_preview['checksum_informational'], 'Informational checksum scope misidentified its content authority.', $db );
$completed = $db->job_rows[$revision_id][0];
$resumed = $service->request_publication( 5, 2, 7, null, null, $original_token );
transaction_guard_assert( ! is_wp_error( $resumed ) && 'resumed' === $resumed['recovery_action'] && 'defer' === $resumed['zoom_policy'] && $frozen_payload === $db->revision_rows[$revision_id]['payload'] && $completed === $db->job_rows[$revision_id][0], 'Original reviewed token did not resume unchanged deferred request.', $db );
// Model completed worker promotion, including its idle connection. The shared
// admission fixture does not close its transaction flag for legacy COMMIT.
$db->transaction_open = false;
$db->revision_rows[$revision_id]['revision_state'] = 'published';
$db->course_overrides['published_revision_id'] = $revision_id;
$db->course_overrides['publication_state'] = 'published';
$db->course_overrides['sync_state'] = 'idle';
$writes = count( $db->updates ); $inserts = count( $db->inserts ); $schedules = count( $GLOBALS['publication_transaction_scheduled'] ); $preflights = IARF_Course_Service::$validation_calls;
$published_receipt = $service->request_publication( 5, 2, 7, null, null, $original_token );
transaction_guard_assert( ! is_wp_error( $published_receipt ) && 'published' === $published_receipt['revision_state'] && $revision_id === $published_receipt['revision_id'] && 'defer' === $published_receipt['zoom_policy'], 'Original deferred token did not recover published receipt.', $db );
transaction_guard_assert( $writes === count( $db->updates ) && $inserts === count( $db->inserts ) && $schedules === count( $GLOBALS['publication_transaction_scheduled'] ) && $preflights === IARF_Course_Service::$validation_calls, 'Published receipt recovery wrote, scheduled or preflighted.', $db );
$normalize = new ReflectionMethod($service,'normalize_review_snapshot');
$base = [ 'learning_operations' => [ 'assessments' => [ [ 'assessment_id'=>2,'assessment_revision_id'=>0,'revision_number'=>3,'checksum'=>'content' ] ], 'placements' => [ [ 'id'=>9,'assessment_revision_id'=>0 ] ] ] ];
$allocated = $base; $allocated['learning_operations']['assessments'][0]['assessment_revision_id']=90; $allocated['learning_operations']['placements'][0]['assessment_revision_id']=90;
transaction_guard_assert( $normalize->invoke($service,$base) === $normalize->invoke($service,$allocated), 'Allocation bookkeeping changed reviewed scope.', $db );
$allocated['learning_operations']['assessments'][0]['checksum']='changed';
transaction_guard_assert( $normalize->invoke($service,$base) !== $normalize->invoke($service,$allocated), 'Assessment content hash excluded from scope.', $db );
// Use the actual producer: its placement checksum includes the allocated id.
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php';
$assessment_service = new IARF_LMS_Assessment_Service( new stdClass() );
$placement_snapshot = new ReflectionMethod( $assessment_service, 'placement_snapshot' );
$placement = [
    'id' => 9, 'placement_uuid' => '123e4567-e89b-42d3-a456-426614174000',
    'assessment_id' => 2, 'scope_type' => 'course', 'scope_id' => 0,
    'required' => true, 'sort_order' => 0, 'availability_mode' => 'inherited',
    'available_at' => null, 'due_at' => null, 'attempt_policy_override' => [],
    'completion_contribution' => 'none', 'config_revision' => 1,
];
$assessment_revision = [ 'assessment_revision_id' => 0, 'checksum' => 'canonical-content', 'assessment_type' => 'quiz', 'title' => 'Quiz' ];
$unallocated_placement = $placement_snapshot->invoke( $assessment_service, $placement, $assessment_revision );
$assessment_revision['assessment_revision_id'] = 90;
$allocated_placement = $placement_snapshot->invoke( $assessment_service, $placement, $assessment_revision );
transaction_guard_assert( $unallocated_placement['checksum'] !== $allocated_placement['checksum'], 'Actual placement producer did not exercise allocation-dependent checksum.', $db );
$unallocated_scope = $base;
$unallocated_scope['learning_operations']['placements'] = [ $unallocated_placement ];
$allocated_scope = $unallocated_scope;
$allocated_scope['learning_operations']['assessments'][0]['assessment_revision_id'] = 90;
$allocated_scope['learning_operations']['placements'] = [ $allocated_placement ];
$review_digest = static function ( array $scope ) use ( $normalize, $service ) {
    return hash( 'sha256', wp_json_encode( $normalize->invoke( $service, $scope ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
};
transaction_guard_assert( $review_digest( $unallocated_scope ) === $review_digest( $allocated_scope ), 'Real placement allocation changed reviewed token content.', $db );
$original_scope = $allocated_scope;
$placement['due_at'] = '2026-11-01 12:00:00';
$allocated_scope['learning_operations']['placements'] = [ $placement_snapshot->invoke( $assessment_service, $placement, $assessment_revision ) ];
transaction_guard_assert( $review_digest( $unallocated_scope ) !== $review_digest( $allocated_scope ), 'Actual placement deadline mutation vanished from reviewed token content.', $db );
$allocated_scope = $original_scope;
$allocated_scope['learning_operations']['assessments'][0]['checksum'] = 'new-canonical-content';
transaction_guard_assert( $review_digest( $unallocated_scope ) !== $review_digest( $allocated_scope ), 'Canonical assessment content checksum vanished from reviewed token content.', $db );
$allocated_scope = $original_scope;
$assessment_revision['checksum'] = 'new-canonical-content';
$placement['due_at'] = null;
$allocated_scope['learning_operations']['placements'] = [ $placement_snapshot->invoke( $assessment_service, $placement, $assessment_revision ) ];
transaction_guard_assert( $review_digest( $unallocated_scope ) !== $review_digest( $allocated_scope ), 'Actual placement assessment-content checksum mutation vanished from reviewed token content.', $db );
$normalized_scope = $normalize->invoke( $service, $original_scope );
$reviewed_placement = $normalized_scope['learning_operations']['placements']['id:9'];
transaction_guard_assert( 'canonical-content' === $reviewed_placement['assessment_revision_checksum'] && 2 === $reviewed_placement['assessment_id'] && 3 === $normalized_scope['learning_operations']['assessments'][0]['revision_number'], 'Placement/assessment content identities were stripped.', $db );
transaction_guard_assert( $original_scope['learning_operations']['placements'][0] === $allocated_placement, 'Review normalization altered the execution placement snapshot.', $db );
echo "LMS publication review token test passed.\n";
