<?php
/** Bounded behavioral/fault matrix for candidate-only cancellation. */
declare(strict_types=1);
define( 'IARF_LIFECYCLE_FIXTURE_LIBRARY_ONLY', true );
require_once __DIR__ . '/lms_course_lifecycle_transaction_test.php';
function get_current_user_id() { return $GLOBALS['cancel_actor'] ?? 7; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function as_unschedule_all_actions( $hook, $args, $group ) {
    cancel_check( ! $GLOBALS['wpdb']->transaction_open, 'Unscheduling occurred before commit.' );
    $GLOBALS['wpdb']->unscheduled[] = $args['job_id'];
}
function wp_clear_scheduled_hook( $hook, $args ) {}
class IARF_LMS_Localization_Service {
    public function assert_expected_revision( $id, $expected, $lock = false ) {
        return 2 === $expected ? true : new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] );
    }
}
class IARF_LMS_Access_Policy {
    public static function can_manage( $course, $actor ) { return $GLOBALS['wpdb']->fault !== 'permission'; }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
function cancel_check( $ok, $message ) { if ( ! $ok ) throw new RuntimeException( $message ); }
class Candidate_Cancel_DB extends IARF_Course_Lifecycle_Transaction_Test_DB {
    public $num_rows = 0;
    public $fault = '';
    public $writes = 0;
    public $unscheduled = [];
    public $course = [ 'id' => 5, 'content_revision' => 2, 'published_revision_id' => 11, 'status' => 'published', 'publication_state' => 'candidate', 'sync_state' => 'failed', 'manager_user_id' => 7, 'instructor_id' => 7, 'show_in_library' => 0, 'library_item_id' => 0 ];
    public $revision = [ 'id' => 12, 'course_id' => 5, 'content_revision' => 2, 'revision_state' => 'failed', 'payload' => '{}', 'checksum' => '', 'failure_code' => '', 'failure_message' => '', 'author_user_id' => 7, 'created_at' => '', 'published_at' => null ];
    public $jobs = [];
    public $history = [ 'id' => 11, 'revision_state' => 'published', 'payload' => 'immutable prior publication' ];
    private $preimage;
    public function __construct( array $options = [] ) {
        parent::__construct( $options );
        foreach ( [ 'succeeded', 'queued', 'failed', 'dead_letter' ] as $i => $status ) {
            $this->jobs[] = [ 'id' => 20 + $i, 'course_id' => 5, 'revision_id' => 12, 'job_type' => $i ? 'promote' : 'media_validate', 'job_status' => $status, 'job_order' => $i, 'attempts' => 1, 'next_attempt_at' => '2026-10-25 12:00:00', 'lease_token' => 'old', 'locked_at' => '2026-10-25 11:00:00', 'before_state' => '{}', 'last_error' => '', 'completed_at' => $i ? null : '2026-10-25 11:01:00' ];
        }
    }
    public function state() { return [ $this->course, $this->revision, $this->jobs, $this->history ]; }
    public function query( string $sql ) {
        if ( 'START TRANSACTION' === $sql ) $this->preimage = $this->state();
        $result = parent::query( $sql );
        if ( 'ROLLBACK AND NO CHAIN NO RELEASE' === $sql && ! $this->transaction_open && $this->preimage ) [ $this->course, $this->revision, $this->jobs, $this->history ] = $this->preimage;
        return $result;
    }
    public function get_var( string $sql ) {
        if ( 'SELECT @@session.autocommit' === $sql ) return parent::get_var( $sql );
        $this->consume( $sql ); return null;
    }
    public function get_row( string $sql, $format = null ) {
        if ( 'SHOW ERRORS LIMIT 1' === $sql ) return parent::get_row( $sql, $format );
        $this->consume( $sql );
        $this->last_error = '';
        $row = null;
        if ( str_contains( $sql, 'iarf_lms_courses' ) ) $row = $this->course;
        elseif ( str_contains( $sql, 'iarf_lms_course_revisions' ) && preg_match( '/id = (\d+) AND course_id = (\d+)/', $sql, $match ) && 12 === (int) $match[1] && 5 === (int) $match[2] && 5 === $this->revision['course_id'] ) $row = $this->revision;
        $this->num_rows = $row ? 1 : 0;
        return $format === ARRAY_A || ! $row ? $row : (object) $row;
    }
    public function get_results( string $sql, $format = null ) {
        if ( str_contains( $sql, 'information_schema.TABLES' ) ) return parent::get_results( $sql, $format );
        $this->consume( $sql );
        cancel_check( str_contains( $sql, 'iarf_lms_sync_jobs' ) && str_contains( $sql, 'WHERE revision_id = 12' ), 'Job query escaped the exact candidate revision.' );
        if ( str_contains( $sql, 'FOR UPDATE' ) ) cancel_check( $this->transaction_open, 'Jobs were not locked.' );
        $this->num_rows = count( $this->jobs );
        $this->last_error = 'job_read' === $this->fault ? 'private diagnostic' : '';
        return $this->jobs;
    }
    public function update( $table, $data, $where ) {
        cancel_check( $this->transaction_open, 'Write outside transaction.' );
        ++$this->writes;
        $this->last_error = '';
        if ( ( 'revision_write' === $this->fault && str_ends_with( $table, 'course_revisions' ) ) || ( 'job_write' === $this->fault && str_ends_with( $table, 'sync_jobs' ) ) || ( 'course_write' === $this->fault && str_ends_with( $table, 'courses' ) ) ) return false;
        if ( str_ends_with( $table, 'courses' ) ) $this->course = array_merge( $this->course, $data );
        elseif ( str_ends_with( $table, 'course_revisions' ) ) $this->revision = array_merge( $this->revision, $data );
        else foreach ( $this->jobs as &$job ) if ( $job['id'] === $where['id'] ) $job = array_merge( $job, $data );
        if ( 'readback' === $this->fault && str_ends_with( $table, 'course_revisions' ) ) $this->revision['failure_code'] = 'wrong';
        return 1;
    }
}
function cancellation_fixture( $fault = '', $options = [] ) {
    $GLOBALS['cancel_actor'] = 7;
    $db = new Candidate_Cancel_DB( $options ); $db->fault = $fault; $GLOBALS['wpdb'] = $db; return $db;
}
$service = new IARF_LMS_Publication_Service();
$db = cancellation_fixture(); $before = $db->state();
$result = $service->cancel_publication_request( 5, 12, 2, 7 );
cancel_check( ! is_wp_error( $result ), 'Cancellation failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
cancel_check( 'superseded' === $result['revision_state'] && 'publication_cancelled' === $result['failure_code'], 'Cancellation state missing.' );
cancel_check( $db->history === $before[3] && $db->jobs[0] === $before[2][0] && 11 === $db->course['published_revision_id'], 'Published history or completed jobs changed.' );
// Cancellation advances the content revision, because one content revision holds only one request.
cancel_check( 'published' === $db->course['publication_state'] && 'dirty' === $db->course['sync_state'] && 3 === $db->course['content_revision'], 'Course pointer or content revision not advanced.' );
cancel_check( 3 === $result['course_content_revision'], 'Cancellation did not report the advanced content revision.' );
cancel_check( [21,22,23] === $db->unscheduled, 'Wrong jobs unscheduled.' );
foreach ( array_slice( $db->jobs, 1 ) as $job ) cancel_check( 'cancelled' === $job['job_status'] && null === $job['next_attempt_at'] && null === $job['lease_token'] && null === $job['locked_at'], 'Runnable job not cleared.' );
$writes = $db->writes;
$result = $service->cancel_publication_request( 5, 12, 2, 7 );
cancel_check( ! is_wp_error( $result ) && $writes === $db->writes, 'Exact cancellation replay wrote again.' );
$db = cancellation_fixture();
$db->revision['revision_state'] = 'candidate'; $db->course['published_revision_id'] = 0;
$db->jobs[0]['before_state'] = '{"integration_operations":[]}';
$result = $service->cancel_publication_request(5,12,2,7);
cancel_check( ! is_wp_error($result) && 'draft' === $db->course['publication_state'] && 'dirty' === $db->course['sync_state'], 'Unpublished idle candidate did not return to draft.' );
foreach ( [ 'permission' => 'rest_forbidden', 'revision_write' => 'publication_cancellation_failed', 'job_write' => 'publication_cancellation_failed', 'course_write' => 'publication_cancellation_failed', 'readback' => 'publication_cancellation_failed', 'job_read' => 'publication_cancellation_failed', 'running' => 'publication_cancellation_running', 'external' => 'publication_cancellation_requires_compensation', 'published' => 'publication_cancellation_published', 'notcandidate' => 'publication_cancellation_not_candidate', 'wrongcourse' => 'publication_not_found' ] as $fault => $code ) {
    $db = cancellation_fixture( $fault );
    if ( 'running' === $fault ) $db->jobs[2]['job_status'] = 'running';
    if ( 'external' === $fault ) $db->jobs[0]['before_state'] = '{"integration_operations":{"calendar":{"status":"completed"}}}';
    if ( 'published' === $fault ) $db->course['published_revision_id'] = 12;
    if ( 'notcandidate' === $fault ) $db->revision['revision_state'] = 'superseded';
    if ( 'wrongcourse' === $fault ) $db->revision['course_id'] = 6;
    $before = $db->state(); $result = $service->cancel_publication_request( 5, 12, 2, 7 );
    cancel_check( is_wp_error( $result ) && $code === $result->get_error_code(), "$fault returned wrong error: " . ( is_wp_error( $result ) ? $result->get_error_code() : 'success' ) );
    cancel_check( $before === $db->state() && [] === $db->unscheduled && ! $db->transaction_open, "$fault failed rollback or unscheduled work." );
}
foreach ( [ [5,13,2,7,'publication_not_found'], [5,12,3,7,'course_revision_conflict'], [5,12,2,8,'publication_actor_mismatch'] ] as [$course,$revision,$expected,$actor,$code] ) {
    $db = cancellation_fixture(); $result = $service->cancel_publication_request( $course, $revision, $expected, $actor );
    cancel_check( is_wp_error( $result ) && $code === $result->get_error_code() && 0 === $db->writes, 'Guard accepted invalid identity/revision/actor.' );
}
foreach ( ['executing','compensating'] as $status ) {
    $db = cancellation_fixture(); $db->jobs[1]['before_state'] = json_encode( ['integration_operations' => [ ['status' => $status] ] ] );
    $result = $service->cancel_publication_request( 5,12,2,7 );
    cancel_check( is_wp_error( $result ) && 'publication_cancellation_requires_compensation' === $result->get_error_code() && 0 === $db->writes, 'Active journal accepted.' );
}
$db = cancellation_fixture( '', ['transaction_open' => true] ); $result = $service->cancel_publication_request(5,12,2,7);
cancel_check( is_wp_error($result) && 'course_transaction_active' === $result->get_error_code() && 0 === $db->writes, 'Ambient transaction accepted.' );
$db = cancellation_fixture( 'job_write', ['rollback_result' => false] ); $result = $service->cancel_publication_request(5,12,2,7);
cancel_check( is_wp_error($result) && 'publication_cancellation_rollback_failed' === $result->get_error_code() && [] === $db->unscheduled, 'Rollback failure hidden.' );
$db = cancellation_fixture( '', ['commit_result' => false] ); $result = $service->cancel_publication_request(5,12,2,7);
cancel_check( is_wp_error($result) && 'publication_cancellation_failed' === $result->get_error_code() && ! empty($result->get_error_data()['reconciliation_required']) && [] === $db->unscheduled, 'Unacknowledged commit hidden.' );
echo "LMS publication candidate cancellation test passed.\n";
