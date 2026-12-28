<?php
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error {
    private $code; private $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
// Course structure (texts) is off in this test: the gate reads an option that is absent.
if ( ! function_exists( 'get_option' ) ) { function get_option( $name, $default = false ) { return $default; } }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function absint( $value ) { return abs( (int) $value ); }
function get_current_user_id() { return 3; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_list_pluck( $rows, $field ) { return array_column( (array) $rows, $field ); }
class wpdb {}
class Preview_Readonly_DB extends wpdb {
    public $prefix = 'wp_'; public $last_error = ''; public $writes = 0;
    public $profile_table = true; public $profile_read_error = false; public $revision_read_error = false;
    public $assessment_mode = false; public $working_read = false; public $working_read_error = false;
    public $late_revision = 8; public $late_pointer = 0; public $late_status = 'draft';
    public $revision_on_final_read = null;
    public $frozen_payload = null; public $frozen_id = 41;
    /** The stored assessment revision (fault 6 cases) and what the quiz row says now. */
    public $stored_revision = null; public $assessment_overrides = []; public $inserted = [];
    public function prepare( $sql, ...$args ) { return $sql . ' ' . implode( ' ', array_map( 'strval', $args ) ); }
    public function get_var( $sql ) {
        $this->last_error = '';
        if ( false !== strpos( $sql, 'SELECT COUNT(*)' ) ) return 0;
        if ( false !== strpos( $sql, '(SELECT COUNT(*)' ) ) return 0;
        if ( false !== strpos( $sql, 'SHOW TABLES LIKE' ) ) {
            if ( false !== strpos( $sql, 'iarf_lms_learning_profiles' ) ) return $this->profile_table ? 'wp_iarf_lms_learning_profiles' : null;
            if ( $this->assessment_mode && preg_match( '/wp_iarf_lms_assessment[a-z_]*/', $sql, $match ) ) return $match[0];
            return null;
        }
        return null;
    }
    public function get_row( $sql, $mode = null ) {
        $this->last_error = '';
        if ( false !== strpos( $sql, 'iarf_lms_learning_profiles' ) ) {
            if ( $this->profile_read_error ) $this->last_error = 'profile read failure';
            return $this->assessment_mode ? [ 'course_id' => 5, 'progress_mode' => 'off', 'quizzes_enabled' => 1, 'assignments_enabled' => 0, 'credential_mode' => 'none', 'certificate_template_id' => 0, 'config_revision' => 2 ] : null;
        }
        if ( false !== strpos( $sql, 'iarf_lms_assessment_revisions' ) ) {
            if ( $this->revision_read_error ) $this->last_error = 'revision read failure';
            return $this->stored_revision;
        }
        if ( false !== strpos( $sql, 'FROM wp_iarf_lms_assessments WHERE' ) ) return array_merge( [ 'id' => 20, 'course_id' => 5, 'assessment_type' => 'quiz', 'title' => 'Test', 'settings' => '{}', 'status' => 'draft', 'draft_revision' => 3, 'published_revision_id' => 0, 'sort_order' => 0, 'created_by' => 3, 'updated_at' => '2026-12-09 16:20:00' ], $this->assessment_overrides );
        if ( false !== strpos( $sql, 'iarf_lms_course_revisions WHERE course_id' ) ) return null === $this->frozen_payload ? null : [ 'id' => $this->frozen_id, 'payload' => $this->frozen_payload ];
        if ( false !== strpos( $sql, 'iarf_lms_courses' ) ) return [ 'id' => 5, 'content_revision' => $this->working_read ? ( $this->revision_on_final_read ?? $this->late_revision ) : 8, 'published_revision_id' => $this->working_read ? $this->late_pointer : 0, 'status' => $this->working_read ? $this->late_status : 'draft', 'source_language' => 'en', 'title' => 'Course' ];
        return null;
    }
    public function get_results( $sql, $mode = null ) {
        $this->last_error = '';
        if ( false !== strpos( $sql, 'SELECT id,entity_type,entity_id,language_code,workflow_status,is_stale' ) ) {
            $this->working_read = true;
            if ( $this->working_read_error ) $this->last_error = 'working localization read failure';
            return [];
        }
        if ( $this->assessment_mode && false !== strpos( $sql, 'FROM wp_iarf_lms_assessment_placements p' ) ) return [
            [ 'id' => 30, 'course_id' => 5, 'assessment_id' => 20, 'assessment_status' => 'draft', 'status' => 'draft', 'placement_uuid' => '123e4567-e89b-42d3-a456-426614174000', 'scope_type' => 'course', 'scope_id' => 0, 'required' => 1, 'sort_order' => 0, 'availability_mode' => 'inherited', 'available_at' => '', 'due_at' => '', 'attempt_policy_override' => '{}', 'completion_contribution' => 'none', 'config_revision' => 1 ],
        ];
        if ( $this->assessment_mode && false !== strpos( $sql, 'FROM wp_iarf_lms_assessment_items WHERE' ) ) return [
            [ 'id' => 40, 'assessment_id' => 20, 'item_uuid' => '123e4567-e89b-42d3-a456-426614174001', 'item_type' => 'short_answer', 'prompt' => 'Explain', 'points' => 1, 'sort_order' => 0, 'settings' => '{}' ],
        ];
        return [];
    }
    public function get_col( $sql ) { $this->last_error = ''; return []; }
    public function query( $sql ) { ++$this->writes; return 1; }
    public function insert( $table, $data ) {
        ++$this->writes;
        $this->inserted[] = [ $table, $data ];
        if ( 'wp_iarf_lms_assessment_revisions' === $table ) {
            $this->insert_id = 77;
            $this->stored_revision = $data + [ 'id' => 77, 'created_at' => '2026-12-10 01:00:00' ];
        }
        return 1;
    }
    public $insert_id = 0;
    public function update( $table, $data, $where ) { ++$this->writes; return 1; }
    public function delete( $table, $where ) { ++$this->writes; return 1; }
}
$GLOBALS['wpdb'] = new Preview_Readonly_DB();
class IARF_LMS_Localization_Service {
    public function assert_expected_revision( $course_id, $revision, $lock = false ) { return ( $GLOBALS['wpdb']->working_read ? $GLOBALS['wpdb']->late_revision : 8 ) === (int) $revision ? true : new WP_Error( 'course_revision_conflict', '', [ 'status' => 409 ] ); }
    public static function normalize_language( $value ) { return strtolower( (string) $value ); }
    public function get_course_languages( $course_id, $working = false, ?array $prefetched_media_tracks = null ) { return []; }
    public function get_source_entities( $course_id ) { return []; }
    public function get_localizations( $course_id, $filters = [], $working = false ) { return []; }
    public function get_media_tracks( $course_id, $working = false ) { return []; }
    public function add_learning_content_coverage( $course_id, $languages, $working, $localizations = null, $syllabus = null, $tracks = null ) { return $languages; }
}
class IARF_LMS_Contributor_Service {
    public function get_for_course( $course_id ) { return []; }
    public function get_for_syllabus_ids( $course_id, $ids ) { return []; }
}
class IARF_LMS_Learning_Feature_Gate {
    public static function enabled( $feature, $course_id ) { return 'learning_profiles' === $feature || ( $GLOBALS['wpdb']->assessment_mode && 'assessment_placements' === $feature ); }
}
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-profile-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-profile-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';
function check_preview_readonly( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); } }

$db = $GLOBALS['wpdb'];
$preview = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( ! is_wp_error( $preview ) && ! empty( $preview['preview_allocation']['would_create_learning_profile'] ), 'Actual preview did not synthesize a missing default profile: ' . ( is_wp_error( $preview ) ? $preview->get_error_code() : json_encode( $preview['preview_allocation'] ?? null ) ) );
check_preview_readonly( 0 === $db->writes && null === $preview['candidate_revision_id'], 'Actual preview wrote a row or created a candidate.' );
$db->working_read = false;
$repeat = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8, true );
check_preview_readonly( preg_match( '/^[a-f0-9]{64}$/D', $preview['review_token'] ) && $preview['review_token'] === $repeat['review_token'], 'Review token changed across identical include_values previews.' );
$db->working_read = false;
$quiet = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8, false, [ 'announcements' => 'suppress' ] );
check_preview_readonly( $quiet['review_token'] !== $preview['review_token'], 'Notification policy was omitted from review token.' );
$db->working_read = false;
$defer = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8, false, null, 'defer' );
check_preview_readonly( $defer['review_token'] !== $preview['review_token'], 'Zoom policy was omitted from review token.' );
check_preview_readonly( 'primary' === $preview['publication_effects']['caption_delivery_policy'], 'New preview omitted primary caption policy.' );
$db->working_read = false;
$db->frozen_payload = json_encode( [ 'course' => [ 'id' => 5, 'content_revision' => 8, 'status' => 'published', 'source_language' => 'en', 'title' => 'Frozen course' ], 'publication_options' => [ 'notification_policy' => [ 'announcements' => 'suppress', 'reminders' => 'inherit' ] ] ] );
$frozen_preview = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( ! is_wp_error( $frozen_preview ) && [ 'announcements' => 'suppress', 'reminders' => 'inherit' ] === $frozen_preview['notification_policy'], 'Omitted preview did not retain the frozen quiet candidate policy.' );
check_preview_readonly( 'all' === $frozen_preview['publication_effects']['caption_delivery_policy'], 'Legacy frozen candidate caption policy changed.' );
check_preview_readonly( 'required' === $frozen_preview['publication_effects']['zoom_policy'], 'Legacy frozen candidate lost its required Zoom default.' );
check_preview_readonly( 'suppressed' === $frozen_preview['notification_receipt']['announcements']['status'] && 'eligible' === $frozen_preview['notification_receipt']['reminders']['status'], 'Frozen quiet preview lost independent reminder choice.' );
$db->working_read = false;
$frozen_conflict = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8, false, [ 'announcements' => 'default' ] );
check_preview_readonly( is_wp_error( $frozen_conflict ) && 'publication_notification_policy_conflict' === $frozen_conflict->get_error_code() && 409 === $frozen_conflict->get_error_data()['status'], 'Explicit conflicting preview policy did not match admission conflict.' );
$db->working_read = false;
$matching_preview = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8, false, [ 'announcements' => 'suppress' ] );
check_preview_readonly( ! is_wp_error( $matching_preview ) && $matching_preview['notification_policy'] === $frozen_preview['notification_policy'], 'Matching explicit policy did not agree with frozen retry preview.' );
$db->working_read = false;
$valid_frozen_payload = $db->frozen_payload;
foreach ( [ '{broken', 'null', '{}', '{"publication_options":{}}' ] as $malformed_payload ) {
    $db->frozen_payload = $malformed_payload;
    $malformed_preview = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
    check_preview_readonly( is_wp_error( $malformed_preview ) && 'publication_preview_read_failed' === $malformed_preview->get_error_code() && 503 === $malformed_preview->get_error_data()['status'], 'Malformed frozen content did not fail closed.' );
    $db->working_read = false;
}
$db->frozen_payload = $valid_frozen_payload;
$db->working_read = false;
$db->frozen_payload = null;
check_preview_readonly( 0 === $db->writes, 'Frozen-policy previews wrote to storage.' );
$db->working_read = false; $db->late_revision = 9;
$late_revision = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $late_revision ) && 'course_revision_conflict' === $late_revision->get_error_code(), 'Late course revision change was accepted.' );
$db->working_read = false; $db->late_revision = 8; $db->revision_on_final_read = 9;
$final_read_revision = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $final_read_revision ) && 'course_revision_conflict' === $final_read_revision->get_error_code(), 'Revision change between the revision guard and final publication read was accepted.' );
$db->revision_on_final_read = null;
$db->working_read = false; $db->late_revision = 8; $db->late_pointer = 12;
$late_pointer = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $late_pointer ) && 'publication_preview_conflict' === $late_pointer->get_error_code(), 'Late published pointer change was accepted.' );
$db->working_read = false; $db->late_pointer = 0; $db->late_status = 'published';
$late_status = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $late_status ) && 'publication_preview_conflict' === $late_status->get_error_code(), 'Late publication status change was accepted.' );
$db->working_read = false; $db->late_status = 'draft'; $db->working_read_error = true;
$working_error = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $working_error ) && 'publication_preview_read_failed' === $working_error->get_error_code(), 'Working localization read failure was silently treated as empty.' );
$db->working_read = false; $db->working_read_error = false;
$db->profile_table = false;
$missing_schema = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $missing_schema ) && 'learning_profile_schema_unavailable' === $missing_schema->get_error_code(), 'Missing learning profile table was treated as a missing row.' );
$db->profile_table = true;
$db->profile_read_error = true;
$db->working_read = false;
$read_error = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( is_wp_error( $read_error ) && 'learning_profile_read_failed' === $read_error->get_error_code(), 'Learning profile read failure was treated as a missing row.' );
$db->profile_read_error = false;
$db->working_read = false;
$db->assessment_mode = true;
$assessment_preview = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( ! is_wp_error( $assessment_preview ) && count( $assessment_preview['preview_allocation']['pending_assessment_revisions'] ?? [] ) === 1, 'Actual assessment preview did not report an unallocated revision: ' . ( is_wp_error( $assessment_preview ) ? $assessment_preview->get_error_code() : 'missing metadata' ) );
check_preview_readonly( null === $assessment_preview['preview_allocation']['pending_assessment_revisions'][0]['assessment_revision_id'] && 0 === $db->writes, 'Actual assessment preview wrote or invented a real revision ID.' );
$db->assessment_mode = false;

$assessment = [ 'id' => 20, 'draft_revision' => 3, 'title' => 'Test' ];
$repository = new IARF_LMS_Assessment_Repository();
$virtual = $repository->preview_revision( $assessment );
check_preview_readonly( ! is_wp_error( $virtual ) && 0 === $virtual['id'] && ! empty( $virtual['would_create'] ) && 3 === $virtual['revision_number'], 'Missing assessment revision was not represented as virtual.' );
$db->revision_read_error = true;
$revision_error = $repository->preview_revision( $assessment );
check_preview_readonly( is_wp_error( $revision_error ) && 'assessment_revision_read_failed' === $revision_error->get_error_code(), 'Assessment revision read failure was treated as a missing row.' );
check_preview_readonly( 0 === $db->writes, 'Preview helpers wrote to storage.' );
$db->revision_read_error = false;

// Fault 6 (9 December 2026): a course whose quiz is published could not be published again.
// Publishing freezes the quiz as revision N and then marks it published; the next publication
// froze status, published_revision_id and updated_at again, so N existed "with different
// content". The frozen content is what authors wrote, and a revision frozen before the fix,
// with those fields in it, still matches the same content.
$db->assessment_mode = true;
$draft = $repository->get_assessment( 5, 20 );
$legacy_payload = wp_json_encode( $draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$db->stored_revision = [ 'id' => 41, 'assessment_id' => 20, 'revision_number' => 3, 'revision_state' => 'published', 'payload' => $legacy_payload, 'checksum' => hash( 'sha256', $legacy_payload ), 'author_user_id' => 3, 'created_at' => '2026-12-09 16:24:00' ];
$db->assessment_overrides = [ 'status' => 'published', 'published_revision_id' => 41, 'updated_at' => '2026-12-09 16:31:00' ];
$db->working_read = false;
$again = ( new IARF_LMS_Publication_Service() )->preview_publication( 5, 8 );
check_preview_readonly( ! is_wp_error( $again ), 'A published quiz blocked the next publication preview: ' . ( is_wp_error( $again ) ? $again->get_error_code() : '' ) );
check_preview_readonly( [] === ( $again['preview_allocation']['pending_assessment_revisions'] ?? null ), 'A published quiz asked for a new revision under the same number.' );
$published = $repository->get_assessment( 5, 20 );
$writes = $db->writes;
$refrozen = $repository->create_revision( $published, 3 );
check_preview_readonly( ! is_wp_error( $refrozen ) && 41 === $refrozen['id'] && $writes === $db->writes, 'Freezing a published quiz again refused or duplicated its revision.' );
check_preview_readonly( $db->stored_revision['checksum'] === $refrozen['checksum'], 'A matching legacy revision did not keep its own checksum.' );
$changed = $published;
$changed['title'] = 'Changed without a new draft revision';
foreach ( [ $repository->preview_revision( $changed ), $repository->create_revision( $changed, 3 ) ] as $conflict ) {
    check_preview_readonly( is_wp_error( $conflict ) && 'assessment_revision_conflict' === $conflict->get_error_code(), 'Different content under an existing revision number was accepted.' );
}

// A new freeze keeps what authors wrote and leaves lifecycle fields and counters out, so a
// published quiz with attempts freezes to the same revision.
$db->stored_revision = null;
$db->assessment_overrides = [];
$db->inserted = [];
$counted = $repository->get_assessment( 5, 20 ) + [ 'item_count' => 1, 'placement_count' => 2, 'attempt_count' => 0 ];
$fresh = $repository->create_revision( $counted, 3 );
check_preview_readonly( ! is_wp_error( $fresh ) && 77 === $fresh['id'] && 1 === count( $db->inserted ), 'A new assessment revision was not frozen once.' );
$frozen_content = json_decode( (string) $db->inserted[0][1]['payload'], true );
foreach ( [ 'status', 'published_revision_id', 'updated_at', 'item_count', 'placement_count', 'attempt_count' ] as $volatile ) {
    check_preview_readonly( ! array_key_exists( $volatile, $frozen_content ), "The frozen assessment kept {$volatile}." );
}
check_preview_readonly( 'Test' === $frozen_content['title'] && 'Explain' === $frozen_content['items'][0]['prompt'] && 3 === $frozen_content['draft_revision'], 'The frozen assessment lost authored content.' );
check_preview_readonly( $fresh['checksum'] === hash( 'sha256', (string) $db->inserted[0][1]['payload'] ) && ! empty( $fresh['checksum_valid'] ), 'The frozen checksum is not over the stored payload.' );
$later = array_merge( $counted, [ 'status' => 'published', 'published_revision_id' => 77, 'updated_at' => '2026-12-10 09:00:00', 'attempt_count' => 12 ] );
$same = $repository->preview_revision( $later );
check_preview_readonly( ! is_wp_error( $same ) && 77 === $same['id'] && empty( $same['would_create'] ) && $same['checksum'] === $fresh['checksum'], 'A published quiz with attempts did not match its own revision.' );
$db->stored_revision = null;
$db->assessment_mode = false;
echo "LMS publication preview read-only test passed.\n";
