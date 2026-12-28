<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-assessment-scoring.php';

/** Assessment authoring, validation, immutable revision, and publication use cases. */
final class IARF_LMS_Assessment_Service {
    private const ASSESSMENT_TYPES = [ 'quiz', 'test', 'assignment' ];
    private const ITEM_TYPES = [ 'single_choice', 'multiple_response', 'true_false', 'short_answer', 'long_answer', 'file_submission' ];
    private const EVALUATION_MODES = [ 'graded', 'pass_fail' ];
    private const TIME_OUT_HOOK = 'iarf_lms_assessment_time_out';
    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new IARF_LMS_Assessment_Repository();
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_course_revision_published', [ __CLASS__, 'promote_published_assessments' ], 20, 2 );
        add_action( self::TIME_OUT_HOOK, [ 'IARF_LMS_Assessment_Attempt_Service', 'run_time_out_job' ] );
        add_action( 'init', [ __CLASS__, 'ensure_time_out_schedule' ] );
    }

    /** One hourly run closes attempts whose time has run out, even when nobody opens them. */
    public static function ensure_time_out_schedule() {
        if ( ! wp_next_scheduled( self::TIME_OUT_HOOK ) ) wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::TIME_OUT_HOOK );
    }

    public static function assessment_types() { return self::ASSESSMENT_TYPES; }
    public static function item_types() { return self::ITEM_TYPES; }

    public function list_management( $course_id, $include_retired = false ) {
        if ( ! $this->repository->is_available() ) return new WP_Error( 'assessment_schema_unavailable', 'Assessment storage is not available.', [ 'status' => 503 ] );
        return [
            'assessments' => $this->repository->list_assessments( $course_id, $include_retired ),
            'item_types' => self::ITEM_TYPES,
            'assessment_types' => self::ASSESSMENT_TYPES,
            'evaluation_modes' => self::EVALUATION_MODES,
            // Files from learners are refused while the site has no scanner for them.
            'accepts_files' => (bool) has_filter( 'iarf_lms_assessment_artifact_scan' ),
        ];
    }

    public function get_management( $course_id, $assessment_id ) {
        $assessment = $this->repository->get_assessment( $course_id, $assessment_id );
        if ( ! $assessment ) return new WP_Error( 'assessment_not_found', 'Assessment not found.', [ 'status' => 404 ] );
        $assessment['validation'] = $this->validate_assessment( $assessment );
        $assessment['learner_preview'] = $this->learner_projection( $assessment, true );
        return $assessment;
    }

    public function create( $course_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $actor_user_id = absint( $actor_user_id );
        $course = $this->course_for_management( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $candidate = $this->normalize_assessment( $params, null );
        if ( is_wp_error( $candidate ) ) return $candidate;
        $issues = $this->validate_assessment( $candidate );
        if ( $issues ) return $this->validation_error( $issues );
        $module = $this->assert_profile_module_enabled( $course_id, $candidate['assessment_type'] );
        if ( is_wp_error( $module ) ) return $module;
        $expected_revision = absint( $params['expected_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'revision_required', 'expected_revision is required.', [ 'status' => 400 ] );

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return new WP_Error( 'assessment_save_unavailable', 'Assessment authoring is temporarily unavailable.', [ 'status' => 503 ] );
        try {
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            $assessment_id = $this->repository->insert_assessment( $course_id, $candidate, $actor_user_id );
            if ( ! $assessment_id || ! $this->repository->replace_items( $assessment_id, $candidate['items'] ) ) throw new RuntimeException( 'Could not create the assessment.' );
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        $created = $this->repository->get_assessment( $course_id, $assessment_id );
        IARF_LMS_Learning_Audit_Service::record( 'assessment_created', $course_id, 'assessment', $assessment_id, [], '', [], $created, $actor_user_id );
        $created['content_revision'] = (int) $content_revision;
        $created['validation'] = [];
        return $created;
    }

    public function update( $course_id, $assessment_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $assessment_id = absint( $assessment_id );
        $actor_user_id = absint( $actor_user_id );
        $course = $this->course_for_management( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $existing = $this->repository->get_assessment( $course_id, $assessment_id );
        if ( ! $existing ) return new WP_Error( 'assessment_not_found', 'Assessment not found.', [ 'status' => 404 ] );
        if ( 'retired' === $existing['status'] ) return new WP_Error( 'assessment_retired', 'Retired assessments cannot be edited.', [ 'status' => 409 ] );
        $expected_draft_revision = absint( $params['expected_draft_revision'] ?? 0 );
        $expected_revision = absint( $params['expected_revision'] ?? 0 );
        if ( ! $expected_draft_revision || ! $expected_revision ) return new WP_Error( 'revision_required', 'expected_revision and expected_draft_revision are required.', [ 'status' => 400 ] );
        $candidate = $this->normalize_assessment( $params, $existing );
        if ( is_wp_error( $candidate ) ) return $candidate;
        $issues = $this->validate_assessment( $candidate );
        if ( $issues ) return $this->validation_error( $issues );
        $module = $this->assert_profile_module_enabled( $course_id, $candidate['assessment_type'] );
        if ( is_wp_error( $module ) ) return $module;

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) return new WP_Error( 'assessment_save_unavailable', 'Assessment authoring is temporarily unavailable.', [ 'status' => 503 ] );
        try {
            $locked = $this->repository->get_assessment( $course_id, $assessment_id, true );
            if ( ! $locked || (int) $locked['draft_revision'] !== $expected_draft_revision ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_revision_conflict', 'This assessment changed in another editor. Reload and try again.', [ 'status' => 409, 'current' => $locked ] );
            }
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            if ( ! $this->repository->update_assessment( $assessment_id, $candidate, $expected_draft_revision ) ) throw new RuntimeException( 'Could not advance the assessment draft revision.' );
            if ( ! $this->repository->replace_items( $assessment_id, $candidate['items'] ) ) throw new RuntimeException( 'Could not replace the assessment items.' );
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        $saved = $this->repository->get_assessment( $course_id, $assessment_id );
        IARF_LMS_Learning_Audit_Service::record( 'assessment_changed', $course_id, 'assessment', $assessment_id, [ 'draft_revision' => (int) $saved['draft_revision'] ], (string) ( $params['reason'] ?? '' ), $existing, $saved, $actor_user_id );
        $saved['content_revision'] = (int) $content_revision;
        $saved['validation'] = [];
        return $saved;
    }

    public function validate_draft( $course_id, $assessment_id ) {
        $assessment = $this->repository->get_assessment( $course_id, $assessment_id );
        if ( ! $assessment ) return new WP_Error( 'assessment_not_found', 'Assessment not found.', [ 'status' => 404 ] );
        return [ 'valid' => empty( $this->validate_assessment( $assessment ) ), 'issues' => $this->validate_assessment( $assessment ) ];
    }

    /**
     * The saved draft as a learner gets it, with the limits of one placement. With `responses` it also checks them and
     * says what each answer scores, by the code a real attempt uses. Nothing is written.
     */
    public function preview( $course_id, $assessment_id, $placement_id = 0, $responses = null ) {
        $assessment = $this->repository->get_assessment( $course_id, $assessment_id );
        if ( ! $assessment ) return new WP_Error( 'assessment_not_found', 'Assessment not found.', [ 'status' => 404 ] );
        $issues = $this->validate_assessment( $assessment );
        $rows = $this->live_placements( $course_id, $assessment_id );
        $placement = null;
        if ( $placement_id ) {
            foreach ( $rows as $row ) {
                if ( (int) $row['id'] === (int) $placement_id ) $placement = $row;
            }
            if ( ! $placement ) return new WP_Error( 'assessment_placement_not_found', 'This placement is not an active placement of this assessment.', [ 'status' => 404 ] );
        } elseif ( 1 === count( $rows ) ) {
            $placement = $rows[0];
        }
        $policy = IARF_LMS_Assessment_Scoring::merged_policy( (array) ( $assessment['settings']['attempt_policy'] ?? [] ), (array) ( $placement['attempt_policy_override'] ?? [] ) );
        $result = null;
        if ( null !== $responses ) {
            $result = $this->check_responses( $assessment, $responses, $policy['passing_percent'] );
            if ( is_wp_error( $result ) ) return $result;
        }
        return [
            'assessment' => $this->learner_projection( $assessment, true ),
            'issues' => $issues,
            'policy' => $policy,
            'placement' => $placement ? $this->placement_shape( $placement ) : null,
            'placements' => array_map( [ $this, 'placement_shape' ], $rows ),
            'result' => $result,
        ];
    }

    /** The live placements of this assessment in this course, each with the title of its unit where it has one. */
    private function live_placements( $course_id, $assessment_id ) {
        global $wpdb;
        $rows = array_values( array_filter( (array) $this->repository->list_placements( $course_id, false ), static function( $placement ) use ( $assessment_id ) {
            return (int) $placement['assessment_id'] === (int) $assessment_id;
        } ) );
        $scope_ids = array_values( array_unique( array_filter( array_map( 'intval', array_column( $rows, 'scope_id' ) ) ) ) );
        $titles = [];
        if ( $scope_ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $scope_ids ), '%d' ) );
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT id,title FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id=%d AND id IN ({$placeholders})",
                absint( $course_id ),
                ...$scope_ids
            ), ARRAY_A ) as $row ) {
                $titles[ (int) $row['id'] ] = (string) $row['title'];
            }
        }
        foreach ( $rows as &$placement ) {
            $title = $titles[ (int) $placement['scope_id'] ] ?? null;
            $placement['scope'] = null === $title ? null : [ 'title' => $title ];
        }
        unset( $placement );
        return $rows;
    }

    private function placement_shape( array $placement ) {
        return [
            'id' => (int) $placement['id'],
            'scope_type' => (string) $placement['scope_type'],
            'scope' => $placement['scope'],
            'available_at' => self::rfc3339( $placement['available_at'] ?? '' ),
            'due_at' => self::rfc3339( $placement['due_at'] ?? '' ),
        ];
    }

    /**
     * Checks each answer as a save would, then scores them all. An empty answer is unanswered and is not checked
     * any further. Nothing is stored.
     */
    private function check_responses( array $assessment, $responses, $passing_percent ) {
        $items = array_values( (array) ( $assessment['items'] ?? [] ) );
        $by_uuid = [];
        foreach ( $items as $item ) $by_uuid[ (string) $item['item_uuid'] ] = $item;
        $checked = [];
        foreach ( (array) $responses as $uuid => $value ) {
            $uuid = (string) $uuid;
            if ( ! isset( $by_uuid[ $uuid ] ) ) return new WP_Error( 'assessment_item_not_found', 'This item is not part of this assessment.', [ 'status' => 400 ] );
            if ( IARF_LMS_Assessment_Scoring::response_is_empty( $value ) ) {
                $checked[ $uuid ] = null;
                continue;
            }
            $response = IARF_LMS_Assessment_Scoring::normalize_response( $by_uuid[ $uuid ], $value );
            if ( is_wp_error( $response ) ) return $response;
            $checked[ $uuid ] = $response;
        }
        return IARF_LMS_Assessment_Scoring::summarise( $items, $checked, $passing_percent );
    }

    /** A stored UTC date as it is sent, RFC 3339 with a Z; null for none. */
    public static function rfc3339( $value ) {
        if ( ! $value ) return null;
        $timestamp = strtotime( (string) $value . ( preg_match( '/(?:Z|[+-]\d\d:\d\d)$/', (string) $value ) ? '' : ' UTC' ) );
        return $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) : null;
    }

    public function retire_or_delete( $course_id, $assessment_id, $expected_revision, $actor_user_id ) {
        global $wpdb;
        $course = $this->course_for_management( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $existing = $this->repository->get_assessment( $course_id, $assessment_id );
        if ( ! $existing ) return new WP_Error( 'assessment_not_found', 'Assessment not found.', [ 'status' => 404 ] );
        $dependencies = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_placements WHERE assessment_id=%d)
                  + (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_revisions WHERE assessment_id=%d)
                  + (SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts WHERE assessment_id=%d)",
            $assessment_id, $assessment_id, $assessment_id
        ) );
        $wpdb->query( 'START TRANSACTION' );
        try {
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            if ( $dependencies ) {
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_assessments', [ 'status' => 'retired', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $assessment_id, 'course_id' => $course_id ] ) ) throw new RuntimeException( 'Could not retire the assessment.' );
                $wpdb->update( $wpdb->prefix . 'iarf_lms_assessment_placements', [ 'status' => 'retired', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'assessment_id' => $assessment_id, 'course_id' => $course_id ] );
            } else {
                $item_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}iarf_lms_assessment_items WHERE assessment_id=%d", $assessment_id ) );
                if ( $item_ids ) {
                    $ids = implode( ',', array_map( 'absint', $item_ids ) );
                    $wpdb->query( "DELETE FROM {$wpdb->prefix}iarf_lms_assessment_item_options WHERE item_id IN ({$ids})" );
                }
                $wpdb->delete( $wpdb->prefix . 'iarf_lms_assessment_items', [ 'assessment_id' => $assessment_id ] );
                if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_assessments', [ 'id' => $assessment_id, 'course_id' => $course_id ] ) ) throw new RuntimeException( 'Could not delete the assessment.' );
            }
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment removal.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_remove_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( $dependencies ? 'assessment_retired' : 'assessment_deleted', $course_id, 'assessment', $assessment_id, [], '', $existing, [], $actor_user_id );
        return [ 'success' => true, 'retired' => (bool) $dependencies, 'content_revision' => (int) $content_revision ];
    }

    /** Freeze each assessment used by a non-retired placement. */
    public function publication_snapshot( $course_id, $actor_user_id = 0, $read_only = false, &$pending_revisions = [] ) {
        $placements = array_values( array_filter( $this->repository->list_placements( $course_id ), static function( $placement ) {
            return 'retired' !== ( $placement['status'] ?? 'draft' ) && 'retired' !== ( $placement['assessment_status'] ?? '' );
        } ) );
        if ( ! $placements ) return [ 'assessments' => [], 'placements' => [] ];
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessment_placements', $course_id ) ) {
            return new WP_Error( 'assessment_placements_disabled', 'Assessment placements must be enabled for this item before publication.', [ 'status' => 409 ] );
        }
        $assessment_snapshots = [];
        $placement_snapshots = [];
        foreach ( $placements as $placement ) {
            $assessment_id = (int) $placement['assessment_id'];
            if ( ! isset( $assessment_snapshots[ $assessment_id ] ) ) {
                $assessment = $this->repository->get_assessment( $course_id, $assessment_id );
                if ( ! $assessment ) return new WP_Error( 'assessment_not_found', 'A placement references a missing assessment.', [ 'status' => 409 ] );
                $issues = $this->validate_assessment( $assessment );
                if ( $issues ) return $this->validation_error( $issues, 'assessment_publication_invalid' );
                $module = $this->assert_profile_module_enabled( $course_id, $assessment['assessment_type'] );
                if ( is_wp_error( $module ) ) return $module;
                $revision = $read_only
                    ? $this->repository->preview_revision( $assessment )
                    : $this->repository->create_revision( $assessment, $actor_user_id );
                if ( is_wp_error( $revision ) ) return $revision;
                if ( $read_only && ! empty( $revision['would_create'] ) ) {
                    $pending_revisions[] = [
                        'assessment_id' => $assessment_id,
                        'revision_number' => (int) $revision['revision_number'],
                        'checksum' => (string) $revision['checksum'],
                        'assessment_revision_id' => null,
                    ];
                }
                $assessment_snapshots[ $assessment_id ] = [
                    'assessment_id' => $assessment_id,
                    'assessment_revision_id' => (int) $revision['id'],
                    'revision_number' => (int) $revision['revision_number'],
                    'checksum' => (string) $revision['checksum'],
                    'assessment_type' => (string) $assessment['assessment_type'],
                    'title' => (string) $assessment['title'],
                ];
            }
            $placement_check = $this->validate_placement( $course_id, $placement );
            if ( is_wp_error( $placement_check ) ) return $placement_check;
            $snapshot = $this->placement_snapshot( $placement, $assessment_snapshots[ $assessment_id ] );
            $placement_snapshots[] = $snapshot;
        }
        return [ 'assessments' => array_values( $assessment_snapshots ), 'placements' => $placement_snapshots ];
    }

    public static function promote_published_assessments( $course_id, $course_revision_id ) {
        global $wpdb;
        $payload = $wpdb->get_var( $wpdb->prepare(
            "SELECT payload FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id=%d AND course_id=%d AND revision_state='published'",
            absint( $course_revision_id ), absint( $course_id )
        ) );
        $snapshot = json_decode( (string) $payload, true );
        $learning = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations'] ?? [] ) : [];
        $assessments = (array) ( $learning['assessments'] ?? [] );
        $placements = (array) ( $learning['placements'] ?? [] );
        if ( ! $assessments && ! $placements ) return;

        $wpdb->query( 'START TRANSACTION' );
        try {
            foreach ( $assessments as $assessment ) {
                $assessment_id = absint( $assessment['assessment_id'] ?? 0 );
                $revision_id = absint( $assessment['assessment_revision_id'] ?? 0 );
                if ( ! $assessment_id || ! $revision_id ) continue;
                $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}iarf_lms_assessment_revisions SET revision_state='retired'
                     WHERE assessment_id=%d AND revision_state='published' AND id<>%d",
                    $assessment_id, $revision_id
                ) );
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_assessment_revisions', [ 'revision_state' => 'published', 'published_at' => current_time( 'mysql', true ) ], [ 'id' => $revision_id, 'assessment_id' => $assessment_id ] ) ) throw new RuntimeException( 'Could not promote an assessment revision.' );
                if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_assessments', [ 'status' => 'published', 'published_revision_id' => $revision_id, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $assessment_id, 'course_id' => absint( $course_id ) ] ) ) throw new RuntimeException( 'Could not publish an assessment.' );
            }
            foreach ( $placements as $placement ) {
                $placement_id = absint( $placement['id'] ?? 0 );
                if ( $placement_id ) $wpdb->update( $wpdb->prefix . 'iarf_lms_assessment_placements', [ 'status' => 'active', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $placement_id, 'course_id' => absint( $course_id ) ] );
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit assessment publication state.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'iarf-network: LMS assessment promotion failed: ' . $error->getMessage() );
        }
    }

    public function validate_assessment( array $assessment ) {
        $issues = [];
        $evaluation_mode = (string) ( $assessment['settings']['evaluation_mode'] ?? 'graded' );
        if ( ! in_array( $evaluation_mode, self::EVALUATION_MODES, true ) ) $issues[] = $this->issue( '/settings/evaluation_mode', 'invalid_evaluation_mode', 'Choose graded points or a simple pass/fail result.' );
        if ( ! in_array( $assessment['assessment_type'] ?? '', self::ASSESSMENT_TYPES, true ) ) $issues[] = $this->issue( '/assessment_type', 'invalid_assessment_type', 'Choose quiz, test, or assignment.' );
        if ( '' === trim( wp_strip_all_tags( (string) ( $assessment['title'] ?? '' ) ) ) ) $issues[] = $this->issue( '/title', 'title_required', 'Add an assessment title.' );
        $items = (array) ( $assessment['items'] ?? [] );
        if ( ! $items ) $issues[] = $this->issue( '/items', 'assessment_items_required', 'Add at least one question or submission item.' );
        if ( count( $items ) > 200 ) $issues[] = $this->issue( '/items', 'too_many_assessment_items', 'An assessment may contain at most 200 items.' );
        $total = 0.0;
        $item_uuids = [];
        $option_uuids = [];
        $manual_items = [];
        foreach ( $items as $index => $item ) {
            $path = "/items/{$index}";
            $type = (string) ( $item['item_type'] ?? '' );
            $item_uuid = strtolower( (string) ( $item['item_uuid'] ?? '' ) );
            if ( ! $this->valid_uuid( $item_uuid ) ) {
                $issues[] = $this->issue( "{$path}/item_uuid", 'invalid_item_uuid', 'The item identifier is invalid.' );
            } elseif ( isset( $item_uuids[ $item_uuid ] ) ) {
                $issues[] = $this->issue( "{$path}/item_uuid", 'duplicate_item_uuid', 'Each assessment item must have a unique identifier.' );
            } else {
                $item_uuids[ $item_uuid ] = $index;
            }
            if ( ! in_array( $type, self::ITEM_TYPES, true ) ) $issues[] = $this->issue( "{$path}/item_type", 'invalid_item_type', 'Choose a supported item type.' );
            if ( '' === trim( wp_strip_all_tags( (string) ( $item['prompt'] ?? '' ) ) ) ) $issues[] = $this->issue( "{$path}/prompt", 'prompt_required', 'Add a prompt.' );
            $points = (float) ( $item['points'] ?? 0 );
            if ( $points <= 0 || $points > 10000 ) $issues[] = $this->issue( "{$path}/points", 'invalid_points', 'Points must be greater than zero and no more than 10,000.' );
            $total += max( 0, $points );
            if ( in_array( $type, [ 'short_answer', 'long_answer', 'file_submission' ], true ) && $this->valid_uuid( $item_uuid ) ) {
                $manual_items[ $item_uuid ] = [ 'index' => $index, 'points' => $points ];
            }
            $options = (array) ( $item['options'] ?? [] );
            if ( in_array( $type, [ 'single_choice', 'multiple_response', 'true_false' ], true ) ) {
                if ( count( $options ) < 2 || count( $options ) > 100 ) $issues[] = $this->issue( "{$path}/options", 'invalid_option_count', 'Choice items require between 2 and 100 options.' );
                $correct = count( array_filter( $options, static function( $option ) { return ! empty( $option['is_correct'] ); } ) );
                if ( 'multiple_response' === $type && $correct < 1 ) $issues[] = $this->issue( "{$path}/options", 'correct_option_required', 'Select at least one correct response.' );
                if ( in_array( $type, [ 'single_choice', 'true_false' ], true ) && 1 !== $correct ) $issues[] = $this->issue( "{$path}/options", 'single_correct_option_required', 'Select exactly one correct response.' );
                if ( 'true_false' === $type && 2 !== count( $options ) ) $issues[] = $this->issue( "{$path}/options", 'true_false_requires_two_options', 'True/false requires exactly two options.' );
                foreach ( $options as $option_index => $option ) {
                    $option_uuid = strtolower( (string) ( $option['option_uuid'] ?? '' ) );
                    if ( ! $this->valid_uuid( $option_uuid ) ) {
                        $issues[] = $this->issue( "{$path}/options/{$option_index}/option_uuid", 'invalid_option_uuid', 'The answer-option identifier is invalid.' );
                    } elseif ( isset( $option_uuids[ $option_uuid ] ) ) {
                        $issues[] = $this->issue( "{$path}/options/{$option_index}/option_uuid", 'duplicate_option_uuid', 'Each answer option must have a unique identifier.' );
                    } else {
                        $option_uuids[ $option_uuid ] = true;
                    }
                    if ( '' === trim( wp_strip_all_tags( (string) ( $option['option_text'] ?? '' ) ) ) ) $issues[] = $this->issue( "{$path}/options/{$option_index}/option_text", 'option_text_required', 'Add option text.' );
                }
            } elseif ( $options ) {
                $issues[] = $this->issue( "{$path}/options", 'options_not_supported', 'This item type does not use choice options.' );
            }
        }
        if ( $total > 100000 ) $issues[] = $this->issue( '/items', 'assessment_points_too_high', 'Total assessment points may not exceed 100,000.' );
        $rubric = (array) ( $assessment['settings']['rubric'] ?? [] );
        if ( 'pass_fail' === $evaluation_mode && $rubric ) $issues[] = $this->issue( '/settings/rubric', 'pass_fail_rubric_not_supported', 'Simple pass/fail assessments use an overall decision and cannot use a points rubric.' );
        if ( count( $rubric ) > 50 ) $issues[] = $this->issue( '/settings/rubric', 'too_many_rubric_criteria', 'A rubric may contain at most 50 criteria.' );
        $criterion_uuids = [];
        $level_uuids = [];
        $rubric_points = [];
        foreach ( $rubric as $criterion_index => $criterion ) {
            $path = "/settings/rubric/{$criterion_index}";
            $criterion_uuid = strtolower( (string) ( $criterion['criterion_uuid'] ?? '' ) );
            $item_uuid = strtolower( (string) ( $criterion['item_uuid'] ?? '' ) );
            if ( ! $this->valid_uuid( $criterion_uuid ) ) {
                $issues[] = $this->issue( "{$path}/criterion_uuid", 'invalid_rubric_criterion_uuid', 'The rubric criterion identifier is invalid.' );
            } elseif ( isset( $criterion_uuids[ $criterion_uuid ] ) ) {
                $issues[] = $this->issue( "{$path}/criterion_uuid", 'duplicate_rubric_criterion_uuid', 'Each rubric criterion must have a unique identifier.' );
            } else {
                $criterion_uuids[ $criterion_uuid ] = true;
            }
            if ( ! isset( $manual_items[ $item_uuid ] ) ) $issues[] = $this->issue( "{$path}/item_uuid", 'rubric_manual_item_required', 'Attach each rubric criterion to a written-response or file-submission item.' );
            if ( '' === trim( wp_strip_all_tags( (string) ( $criterion['label'] ?? '' ) ) ) ) $issues[] = $this->issue( "{$path}/label", 'rubric_label_required', 'Add a rubric criterion label.' );
            $criterion_points = (float) ( $criterion['points'] ?? 0 );
            $item_points = (float) ( $manual_items[ $item_uuid ]['points'] ?? 0 );
            if ( $criterion_points <= 0 || ( $item_points > 0 && $criterion_points > $item_points ) ) $issues[] = $this->issue( "{$path}/points", 'invalid_rubric_points', 'Criterion points must be greater than zero and no more than the target item points.' );
            if ( isset( $manual_items[ $item_uuid ] ) ) $rubric_points[ $item_uuid ] = (float) ( $rubric_points[ $item_uuid ] ?? 0 ) + max( 0, $criterion_points );
            $levels = (array) ( $criterion['levels'] ?? [] );
            if ( count( $levels ) < 2 || count( $levels ) > 20 ) $issues[] = $this->issue( "{$path}/levels", 'invalid_rubric_level_count', 'Each rubric criterion requires between 2 and 20 performance levels.' );
            $has_zero = false;
            $has_maximum = false;
            foreach ( $levels as $level_index => $level ) {
                $level_path = "{$path}/levels/{$level_index}";
                $level_uuid = strtolower( (string) ( $level['level_uuid'] ?? '' ) );
                if ( ! $this->valid_uuid( $level_uuid ) ) {
                    $issues[] = $this->issue( "{$level_path}/level_uuid", 'invalid_rubric_level_uuid', 'The rubric-level identifier is invalid.' );
                } elseif ( isset( $level_uuids[ $level_uuid ] ) ) {
                    $issues[] = $this->issue( "{$level_path}/level_uuid", 'duplicate_rubric_level_uuid', 'Each rubric level must have a unique identifier.' );
                } else {
                    $level_uuids[ $level_uuid ] = true;
                }
                if ( '' === trim( wp_strip_all_tags( (string) ( $level['label'] ?? '' ) ) ) ) $issues[] = $this->issue( "{$level_path}/label", 'rubric_level_label_required', 'Add a label for every rubric level.' );
                $level_points = (float) ( $level['points'] ?? 0 );
                if ( $level_points < 0 || $level_points > $criterion_points ) $issues[] = $this->issue( "{$level_path}/points", 'invalid_rubric_level_points', 'Level points must be within the criterion range.' );
                if ( abs( $level_points ) < 0.00005 ) $has_zero = true;
                if ( abs( $level_points - $criterion_points ) < 0.00005 ) $has_maximum = true;
            }
            if ( $levels && ( ! $has_zero || ! $has_maximum ) ) $issues[] = $this->issue( "{$path}/levels", 'rubric_range_incomplete', 'Rubric levels must include both zero and the criterion maximum.' );
        }
        foreach ( $rubric_points as $item_uuid => $points ) {
            if ( abs( $points - (float) $manual_items[ $item_uuid ]['points'] ) >= 0.00005 ) {
                $issues[] = $this->issue( '/settings/rubric/items/' . $manual_items[ $item_uuid ]['index'], 'rubric_item_points_mismatch', 'Rubric criteria for each item must add up exactly to that item’s points.' );
            }
        }
        $policy = (array) ( $assessment['settings']['attempt_policy'] ?? [] );
        $max_attempts = (int) ( $policy['max_attempts'] ?? 1 );
        if ( $max_attempts < 1 || $max_attempts > 100 ) $issues[] = $this->issue( '/settings/attempt_policy/max_attempts', 'invalid_max_attempts', 'Maximum attempts must be between 1 and 100.' );
        $passing = (float) ( $policy['passing_percent'] ?? 70 );
        if ( $passing < 0 || $passing > 100 ) $issues[] = $this->issue( '/settings/attempt_policy/passing_percent', 'invalid_passing_percent', 'Passing percentage must be between 0 and 100.' );
        $time_limit = (int) ( $policy['time_limit_minutes'] ?? 0 );
        if ( $time_limit < 0 || $time_limit > 1440 ) $issues[] = $this->issue( '/settings/attempt_policy/time_limit_minutes', 'invalid_time_limit', 'Time limit must be between 0 and 1,440 minutes.' );
        return $issues;
    }

    private function normalize_assessment( array $params, $existing ) {
        $base = is_array( $existing ) ? $existing : [];
        $type = sanitize_key( (string) ( $params['assessment_type'] ?? $base['assessment_type'] ?? 'quiz' ) );
        $raw_settings = array_key_exists( 'settings', $params ) ? (array) $params['settings'] : (array) ( $base['settings'] ?? [] );
        $settings = $this->normalize_settings( $raw_settings );
        $raw_items = array_key_exists( 'items', $params ) ? $params['items'] : ( $base['items'] ?? [] );
        if ( ! is_array( $raw_items ) ) return new WP_Error( 'invalid_assessment_items', 'items must be an array.', [ 'status' => 400 ] );
        $items = [];
        foreach ( array_values( $raw_items ) as $index => $item ) {
            if ( ! is_array( $item ) ) return new WP_Error( 'invalid_assessment_item', "Item {$index} must be an object.", [ 'status' => 400 ] );
            $item_uuid = $this->valid_uuid( $item['item_uuid'] ?? '' ) ? strtolower( (string) $item['item_uuid'] ) : wp_generate_uuid4();
            $options = [];
            foreach ( array_values( (array) ( $item['options'] ?? [] ) ) as $option_index => $option ) {
                if ( ! is_array( $option ) ) continue;
                $options[] = [
                    'option_uuid' => $this->valid_uuid( $option['option_uuid'] ?? '' ) ? strtolower( (string) $option['option_uuid'] ) : wp_generate_uuid4(),
                    'option_text' => wp_kses_post( (string) ( $option['option_text'] ?? '' ) ),
                    'sort_order' => $option_index,
                    'is_correct' => ! empty( $option['is_correct'] ),
                    'score_value' => number_format( (float) ( $option['score_value'] ?? ( ! empty( $option['is_correct'] ) ? 1 : 0 ) ), 4, '.', '' ),
                    'feedback' => wp_kses_post( (string) ( $option['feedback'] ?? '' ) ),
                ];
            }
            $items[] = [
                'item_uuid' => $item_uuid,
                'item_type' => sanitize_key( (string) ( $item['item_type'] ?? 'single_choice' ) ),
                'prompt' => wp_kses_post( (string) ( $item['prompt'] ?? '' ) ),
                'guidance' => wp_kses_post( (string) ( $item['guidance'] ?? '' ) ),
                // Pass/fail questions are intentionally equally weighted. Points
                // remain an internal scoring primitive for automatically scored
                // items, but are never an author- or learner-facing grade.
                'points' => number_format( 'pass_fail' === $settings['evaluation_mode'] ? 1 : (float) ( $item['points'] ?? 1 ), 4, '.', '' ),
                'sort_order' => $index,
                'settings' => $this->normalize_item_settings( (array) ( $item['settings'] ?? [] ) ),
                'options' => $options,
            ];
        }
        return [
            'id' => (int) ( $base['id'] ?? 0 ),
            'course_id' => (int) ( $base['course_id'] ?? 0 ),
            'assessment_type' => $type,
            'title' => sanitize_text_field( (string) ( $params['title'] ?? $base['title'] ?? '' ) ),
            'instructions' => wp_kses_post( (string) ( $params['instructions'] ?? $base['instructions'] ?? '' ) ),
            'settings' => $settings,
            'status' => (string) ( $base['status'] ?? 'draft' ),
            'draft_revision' => (int) ( $base['draft_revision'] ?? 1 ),
            'published_revision_id' => (int) ( $base['published_revision_id'] ?? 0 ),
            'sort_order' => (int) ( $params['sort_order'] ?? $base['sort_order'] ?? 0 ),
            'items' => $items,
        ];
    }

    private function normalize_settings( array $settings ) {
        $policy = (array) ( $settings['attempt_policy'] ?? [] );
        return [
            'evaluation_mode' => in_array( $settings['evaluation_mode'] ?? '', self::EVALUATION_MODES, true ) ? $settings['evaluation_mode'] : 'graded',
            'attempt_policy' => [
                'max_attempts' => (int) ( $policy['max_attempts'] ?? 1 ),
                'scoring_strategy' => in_array( $policy['scoring_strategy'] ?? '', [ 'highest', 'latest' ], true ) ? $policy['scoring_strategy'] : 'highest',
                'passing_percent' => (float) ( $policy['passing_percent'] ?? 70 ),
                'time_limit_minutes' => (int) ( $policy['time_limit_minutes'] ?? 0 ),
                'shuffle_items' => ! empty( $policy['shuffle_items'] ),
                'shuffle_options' => ! empty( $policy['shuffle_options'] ),
                'feedback_mode' => in_array( $policy['feedback_mode'] ?? '', [ 'never', 'after_submission', 'after_grading' ], true ) ? $policy['feedback_mode'] : 'after_grading',
            ],
            'rubric' => $this->normalize_rubric( (array) ( $settings['rubric'] ?? [] ) ),
        ];
    }

    private function normalize_item_settings( array $settings ) {
        return [
            'required' => ! array_key_exists( 'required', $settings ) || ! empty( $settings['required'] ),
            'case_sensitive' => ! empty( $settings['case_sensitive'] ),
            'accepted_file_types' => array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) ( $settings['accepted_file_types'] ?? [] ) ) ) ), 0, 20 ) ),
            'max_file_size_mb' => max( 1, min( 100, (int) ( $settings['max_file_size_mb'] ?? 20 ) ) ),
            'max_files' => max( 1, min( 20, (int) ( $settings['max_files'] ?? 5 ) ) ),
        ];
    }

    private function normalize_rubric( array $rubric ) {
        $result = [];
        foreach ( array_values( $rubric ) as $criterion ) {
            if ( ! is_array( $criterion ) ) continue;
            $levels = [];
            foreach ( array_values( (array) ( $criterion['levels'] ?? [] ) ) as $level ) {
                if ( ! is_array( $level ) ) continue;
                $levels[] = [
                    'level_uuid' => $this->valid_uuid( $level['level_uuid'] ?? '' ) ? strtolower( (string) $level['level_uuid'] ) : wp_generate_uuid4(),
                    'label' => sanitize_text_field( (string) ( $level['label'] ?? '' ) ),
                    'description' => wp_kses_post( (string) ( $level['description'] ?? '' ) ),
                    'points' => (float) ( $level['points'] ?? 0 ),
                ];
            }
            $result[] = [
                'criterion_uuid' => $this->valid_uuid( $criterion['criterion_uuid'] ?? '' ) ? strtolower( (string) $criterion['criterion_uuid'] ) : wp_generate_uuid4(),
                'item_uuid' => $this->valid_uuid( $criterion['item_uuid'] ?? '' ) ? strtolower( (string) $criterion['item_uuid'] ) : '',
                'label' => sanitize_text_field( (string) ( $criterion['label'] ?? '' ) ),
                'description' => wp_kses_post( (string) ( $criterion['description'] ?? '' ) ),
                'points' => (float) ( $criterion['points'] ?? 0 ),
                'levels' => $levels,
            ];
        }
        return $result;
    }

    private function learner_projection( array $assessment, $preview = false ) {
        $evaluation_mode = (string) ( $assessment['settings']['evaluation_mode'] ?? 'graded' );
        $show_points = 'graded' === $evaluation_mode;
        $items = [];
        foreach ( (array) $assessment['items'] as $item ) {
            $options = [];
            foreach ( (array) $item['options'] as $option ) {
                $options[] = [
                    'option_uuid' => (string) $option['option_uuid'],
                    'option_text' => (string) $option['option_text'],
                ];
            }
            $items[] = [
                'item_uuid' => (string) $item['item_uuid'],
                'item_type' => (string) $item['item_type'],
                'prompt' => (string) $item['prompt'],
                'guidance' => (string) $item['guidance'],
                'points' => $show_points ? (float) $item['points'] : null,
                'settings' => [
                    'required' => ! empty( $item['settings']['required'] ),
                    'accepted_file_types' => (array) ( $item['settings']['accepted_file_types'] ?? [] ),
                    'max_file_size_mb' => (int) ( $item['settings']['max_file_size_mb'] ?? 20 ),
                    'max_files' => (int) ( $item['settings']['max_files'] ?? 5 ),
                ],
                'options' => $options,
            ];
        }
        return [
            'id' => (int) ( $assessment['id'] ?? 0 ),
            'assessment_type' => (string) $assessment['assessment_type'],
            'evaluation_mode' => $evaluation_mode,
            'title' => (string) $assessment['title'],
            'instructions' => (string) $assessment['instructions'],
            'items' => $items,
            'rubric' => $show_points ? (array) ( $assessment['settings']['rubric'] ?? [] ) : [],
            'points_possible' => $show_points ? array_sum( wp_list_pluck( $items, 'points' ) ) : null,
            'preview' => (bool) $preview,
        ];
    }

    private function course_for_management( $course_id, $actor_user_id ) {
        $course = IARF_LMS_Access_Policy::course( absint( $course_id ) );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_assessments( $course, absint( $actor_user_id ) ) ) return new WP_Error( 'assessment_forbidden', 'You cannot manage assessments for this item.', [ 'status' => 403 ] );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessments', $course_id ) ) return new WP_Error( 'assessments_disabled', 'Assessments are not enabled for this item.', [ 'status' => 503 ] );
        return $course;
    }

    private function assert_profile_module_enabled( $course_id, $assessment_type ) {
        $profile = ( new IARF_LMS_Learning_Profile_Repository() )->get( $course_id );
        if ( ! $profile ) return new WP_Error( 'learning_profile_missing', 'Configure the item learning profile first.', [ 'status' => 409 ] );
        if ( 'assignment' === $assessment_type ) {
            if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assignments', $course_id ) || empty( $profile['assignments_enabled'] ) ) return new WP_Error( 'assignments_disabled', 'Enable assignments in the item learning profile first.', [ 'status' => 409 ] );
        } elseif ( empty( $profile['quizzes_enabled'] ) ) {
            return new WP_Error( 'quizzes_disabled', 'Enable quizzes/tests in the item learning profile first.', [ 'status' => 409 ] );
        }
        return true;
    }

    public function validate_placement( $course_id, array $placement ) {
        global $wpdb;
        $scope_type = (string) ( $placement['scope_type'] ?? 'course' );
        $availability_mode = (string) ( $placement['availability_mode'] ?? 'inherited' );
        if ( ! in_array( $availability_mode, [ 'inherited', 'absolute' ], true ) ) return new WP_Error( 'invalid_availability_mode', 'Relative placement schedules are not available in this release.', [ 'status' => 400 ] );
        $scope_id = absint( $placement['scope_id'] ?? 0 );
        if ( ! in_array( $scope_type, [ 'course', 'syllabus_item', 'session_series', 'occurrence' ], true ) ) return new WP_Error( 'invalid_placement_scope', 'Choose a supported placement scope.', [ 'status' => 400 ] );
        if ( 'course' === $scope_type ) {
            if ( $scope_id ) return new WP_Error( 'invalid_placement_scope', 'Course-level placements do not use a scope ID.', [ 'status' => 400 ] );
        } else {
            $item = $wpdb->get_row( $wpdb->prepare(
                "SELECT id,parent_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id=%d AND course_id=%d",
                $scope_id, absint( $course_id )
            ), ARRAY_A );
            if ( ! $item ) return new WP_Error( 'placement_scope_not_found', 'The selected session or occurrence does not belong to this item.', [ 'status' => 400 ] );
            if ( 'occurrence' === $scope_type && empty( $item['parent_id'] ) ) return new WP_Error( 'invalid_occurrence_scope', 'Occurrence placements must reference a child occurrence.', [ 'status' => 400 ] );
            if ( in_array( $scope_type, [ 'syllabus_item', 'session_series' ], true ) && ! empty( $item['parent_id'] ) ) return new WP_Error( 'invalid_session_scope', 'Session placements must reference a top-level plan item.', [ 'status' => 400 ] );
        }
        $available = $this->parse_utc( $placement['available_at'] ?? '' );
        $due = $this->parse_utc( $placement['due_at'] ?? '' );
        if ( is_wp_error( $available ) || is_wp_error( $due ) ) return new WP_Error( 'invalid_placement_schedule', 'Availability and due dates must be valid UTC timestamps.', [ 'status' => 400 ] );
        if ( $available && $due && strtotime( $due . ' UTC' ) <= strtotime( $available . ' UTC' ) ) return new WP_Error( 'invalid_placement_schedule', 'The due date must be later than the availability date.', [ 'status' => 400 ] );
        return true;
    }

    private function placement_snapshot( array $placement, array $assessment_revision ) {
        $snapshot = [
            'id' => (int) $placement['id'],
            'placement_uuid' => (string) $placement['placement_uuid'],
            'assessment_id' => (int) $placement['assessment_id'],
            'assessment_revision_id' => (int) $assessment_revision['assessment_revision_id'],
            'assessment_revision_checksum' => (string) $assessment_revision['checksum'],
            'assessment_type' => (string) $assessment_revision['assessment_type'],
            'title' => (string) $assessment_revision['title'],
            'scope_type' => (string) $placement['scope_type'],
            'scope_id' => (int) $placement['scope_id'],
            'required' => ! empty( $placement['required'] ),
            'sort_order' => (int) $placement['sort_order'],
            'availability_mode' => (string) $placement['availability_mode'],
            'available_at' => $placement['available_at'] ?: null,
            'due_at' => $placement['due_at'] ?: null,
            'attempt_policy_override' => (array) $placement['attempt_policy_override'],
            'completion_contribution' => (string) $placement['completion_contribution'],
            'config_revision' => (int) $placement['config_revision'],
        ];
        $snapshot['checksum'] = hash( 'sha256', wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
        return $snapshot;
    }

    private function assert_course_revision( $course_id, $expected_revision, $lock ) {
        global $wpdb;
        if ( class_exists( 'IARF_LMS_Localization_Service' ) ) return ( new IARF_LMS_Localization_Service() )->assert_expected_revision( $course_id, $expected_revision, $lock );
        $suffix = $lock ? ' FOR UPDATE' : '';
        $current = (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d{$suffix}", $course_id ) );
        return $current === (int) $expected_revision ? true : new WP_Error( 'revision_conflict', 'The item changed in another editor. Reload and try again.', [ 'status' => 409, 'content_revision' => $current ] );
    }

    private function touch_course( $course_id ) {
        global $wpdb;
        if ( class_exists( 'IARF_LMS_Localization_Service' ) ) return ( new IARF_LMS_Localization_Service() )->touch_course( $course_id, 'dirty' );
        if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_courses SET content_revision=content_revision+1,publication_state='draft',updated_at=UTC_TIMESTAMP() WHERE id=%d", $course_id ) ) ) return new WP_Error( 'revision_update_failed', 'Could not advance the item revision.', [ 'status' => 500 ] );
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", $course_id ) );
    }

    private function parse_utc( $value ) {
        if ( null === $value || '' === trim( (string) $value ) ) return '';
        try {
            $date = new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Throwable $error ) {
            return new WP_Error( 'invalid_datetime', 'Invalid date/time.', [ 'status' => 400 ] );
        }
    }

    private function issue( $path, $code, $message ) { return [ 'path' => $path, 'code' => $code, 'message' => $message ]; }
    private function validation_error( array $issues, $code = 'invalid_assessment' ) { return new WP_Error( $code, 'The assessment is not ready.', [ 'status' => 400, 'issues' => $issues ] ); }
    private function valid_uuid( $value ) { return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $value ); }
}
