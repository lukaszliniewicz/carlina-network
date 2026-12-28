<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/register/class-session-register-store.php';

/** Versioned completion policy authoring and server-authoritative evaluation. */
final class IARF_LMS_Completion_Rule_Service {
    private const TYPES = [
        'syllabus_item_completed',
        'media_coverage',
        'attendance_minutes',
        'assessment_placement_passed',
        'assignment_placement_graded',
        'overall_points',
        'manager_approval',
    ];
    private $repository;
    private $learning;

    public function __construct( $repository = null, $learning = null ) {
        $this->repository = $repository ?: new IARF_LMS_Completion_Rule_Repository();
        $this->learning = $learning ?: new IARF_LMS_Learning_Repository();
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_course_revision_published', [ __CLASS__, 'promote_published_rules' ], 25, 2 );
        add_action( 'iarf_lms_learning_evidence_changed', [ __CLASS__, 'evaluate_changed_learner' ], 10, 3 );
        add_action( 'iarf_lms_recalculate_course_completion', [ __CLASS__, 'recalculate_course_batch' ], 10, 2 );
    }

    public static function evaluate_changed_learner( $course_id, $user_id, $evidence_precomputed = false ) {
        ( new self() )->evaluate_learner( absint( $course_id ), absint( $user_id ), (bool) $evidence_precomputed );
    }

    /** Re-evaluate existing learners in bounded batches after publication. */
    public static function recalculate_course_batch( $course_id, $after_enrollment_id = 0 ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $after_enrollment_id = absint( $after_enrollment_id );
        if ( ! $course_id ) return;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_enrollment
             WHERE course_id=%d AND status IN ('active','completed') AND id>%d
             ORDER BY id ASC LIMIT 100",
            $course_id,
            $after_enrollment_id
        ), ARRAY_A );
        $service = new self();
        $learning = new IARF_LMS_Learning_Repository();
        foreach ( $rows as $row ) {
            $learning->recompute_evidence_rollup( $row );
            $service->evaluate_learner( $course_id, (int) $row['user_id'], true );
        }
        if ( 100 === count( $rows ) ) {
            $last = end( $rows );
            $next = (int) ( $last['id'] ?? 0 );
            wp_schedule_single_event( time() + 5, 'iarf_lms_recalculate_course_completion', [ $course_id, $next ] );
        }
    }

    public function get_management( $course_id ) {
        $rules = $this->repository->latest( $course_id, 'draft' );
        if ( ! $rules ) $rules = $this->repository->latest( $course_id, 'published' );
        return [
            'rule_set' => $rules,
            'condition_types' => self::TYPES,
            'starter' => [ 'version' => 1, 'operator' => 'all', 'rules' => [] ],
            'validation' => $rules ? $this->validate( $course_id, $rules['rules'] ) : [],
        ];
    }

    public function save( $course_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'completion_engine', $course_id ) ) return new WP_Error( 'completion_engine_disabled', 'Completion rules are not enabled for this item.', [ 'status' => 503 ] );
        $rules = $this->normalize_group( (array) ( $params['rules'] ?? [] ), 0 );
        if ( is_wp_error( $rules ) ) return $rules;
        $issues = $this->validate( $course_id, $rules );
        if ( $issues ) return new WP_Error( 'invalid_completion_rules', 'The completion rules are not valid.', [ 'status' => 400, 'issues' => $issues ] );
        $expected_rule_revision = absint( $params['expected_rule_revision'] ?? 0 );
        $expected_revision = absint( $params['expected_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'revision_required', 'expected_revision is required.', [ 'status' => 400 ] );

        $wpdb->query( 'START TRANSACTION' );
        try {
            $latest = $this->repository->latest( $course_id, '', true );
            $current_revision = (int) ( $latest['revision_number'] ?? 0 );
            if ( $current_revision !== $expected_rule_revision ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'completion_rule_revision_conflict', 'The completion rules changed in another editor. Reload and try again.', [ 'status' => 409, 'current' => $latest ] );
            }
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            $saved = $this->repository->create_draft( $course_id, $current_revision + 1, $rules, $actor_user_id );
            if ( is_wp_error( $saved ) ) throw new RuntimeException( $saved->get_error_message() );
            if ( ! $this->repository->retire_drafts_except( $course_id, (int) $saved['id'] ) ) throw new RuntimeException( 'Could not retire the previous rule draft.' );
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit completion rules.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'completion_rules_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( 'completion_rules_changed', $course_id, 'completion_rule_set', (int) $saved['id'], [ 'revision_number' => (int) $saved['revision_number'] ], (string) ( $params['reason'] ?? '' ), $latest ?: [], $saved, $actor_user_id );
        $saved['content_revision'] = (int) $content_revision;
        return $saved;
    }

    public function preview( $course_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $rules = ! empty( $params['rules'] ) ? $this->normalize_group( (array) $params['rules'], 0 ) : ( $this->repository->latest( $course_id, 'draft' )['rules'] ?? [] );
        if ( is_wp_error( $rules ) ) return $rules;
        $issues = $this->validate( $course_id, $rules );
        if ( $issues ) return [ 'valid' => false, 'issues' => $issues ];
        $user_id = absint( $params['user_id'] ?? 0 );
        if ( ! $user_id ) return [ 'valid' => true, 'issues' => [], 'evaluation' => null ];
        // The draft's rules name draft rows, so the preview maps time slots through the working plan.
        $slots = $this->session_of_slots( (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT id,parent_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id=%d AND parent_id<>0",
            absint( $course_id )
        ), ARRAY_A ) );
        $evidence = $this->evidence( $course_id, $user_id, false, $slots );
        if ( is_wp_error( $evidence ) ) return $evidence;
        return [ 'valid' => true, 'issues' => [], 'evaluation' => $this->evaluate_group( $rules, $evidence ) ];
    }

    /** Record trusted manual attendance and/or manager approval evidence. */
    public function update_participant_evidence( $course_id, $user_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $enrollment = $this->learning->enrollment( $course_id, $user_id );
        if ( ! $enrollment ) return new WP_Error( 'enrollment_not_found', 'Participant enrolment not found.', [ 'status' => 404 ] );
        // Checked before anything is written: once a person has a mark, their minutes come from the registers alone.
        if ( array_key_exists( 'attendance_minutes', $params ) ) {
            $register_totals = IARF_LMS_Session_Register_Store::mark_totals( $course_id, $user_id );
            if ( $register_totals['marks'] > 0 && (int) $params['attendance_minutes'] !== $register_totals['minutes'] ) {
                return new WP_Error( 'attendance_from_register', __( "This person's attendance comes from the registers of the sessions. Change it there.", 'iarf-network' ), [ 'status' => 409 ] );
            }
        }
        $ensured = $this->learning->ensure_rollup( $enrollment );
        if ( is_wp_error( $ensured ) ) return $ensured;
        $reason = sanitize_text_field( (string) ( $params['reason'] ?? '' ) );
        if ( strlen( $reason ) < 3 ) return new WP_Error( 'evidence_reason_required', 'Give a short reason for changing trusted evidence.', [ 'status' => 400 ] );
        $before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id=%d", (int) $enrollment['id'] ), ARRAY_A );
        $changes = [];
        if ( array_key_exists( 'attendance_minutes', $params ) ) $changes['live_minutes_attended'] = max( 0, min( 100000, (int) $params['attendance_minutes'] ) );
        if ( $changes && IARF_LMS_Learning_Repository::rollup_values_differ( $changes, (array) $before ) ) $changes['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        if ( $changes && false === $wpdb->update( $wpdb->prefix . 'iarf_lms_participant_rollups', $changes, [ 'enrollment_id' => (int) $enrollment['id'] ] ) ) return new WP_Error( 'participant_evidence_save_failed', 'Could not update participant evidence.', [ 'status' => 500 ] );
        if ( array_key_exists( 'manager_approved', $params ) ) {
            IARF_LMS_Learning_Audit_Service::record(
                ! empty( $params['manager_approved'] ) ? 'completion_approval_granted' : 'completion_approval_revoked',
                $course_id,
                'enrollment',
                (int) $enrollment['id'],
                [ 'participant_user_id' => (int) $user_id ],
                $reason,
                [],
                [],
                $actor_user_id
            );
        }
        $after = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id=%d", (int) $enrollment['id'] ), ARRAY_A );
        IARF_LMS_Learning_Audit_Service::record( 'participant_trusted_evidence_changed', $course_id, 'enrollment', (int) $enrollment['id'], [ 'fields' => array_keys( $params ) ], $reason, $before ?: [], $after ?: [], $actor_user_id );
        $result = $this->evaluate_learner( $course_id, $user_id );
        return is_wp_error( $result ) ? $result : [ 'success' => true, 'completion' => $result ];
    }

    public function publication_snapshot( $course_id ) {
        $profile = ( new IARF_LMS_Learning_Profile_Repository() )->get( $course_id );
        if ( ! $profile || 'pass_fail' !== ( $profile['progress_mode'] ?? '' ) ) return null;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'completion_engine', $course_id ) ) return new WP_Error( 'completion_engine_disabled', 'Enable the completion engine before publishing pass/fail learning.', [ 'status' => 409 ] );
        $row = $this->repository->latest( $course_id, 'draft' );
        if ( ! $row ) $row = $this->repository->latest( $course_id, 'published' );
        if ( ! $row || empty( $row['checksum_valid'] ) ) return new WP_Error( 'completion_rules_required', 'Define valid completion rules before publication.', [ 'status' => 409 ] );
        $issues = $this->validate( $course_id, $row['rules'] );
        if ( $issues ) return new WP_Error( 'invalid_completion_rules', 'The completion rules are not ready to publish.', [ 'status' => 409, 'issues' => $issues ] );
        return [
            'id' => (int) $row['id'],
            'revision_number' => (int) $row['revision_number'],
            'checksum' => (string) $row['checksum'],
            'rules' => $row['rules'],
        ];
    }

    public function evaluate_learner( $course_id, $user_id, $evidence_precomputed = false ) {
        global $wpdb;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'completion_engine', $course_id ) ) return false;
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
        $rules = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations']['completion_rule_set']['rules'] ?? [] ) : [];
        $profile = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations']['profile'] ?? [] ) : [];
        if ( ! $rules || 'pass_fail' !== ( $profile['progress_mode'] ?? '' ) ) return false;
        $evidence = $this->evidence( $course_id, $user_id, $evidence_precomputed, $this->published_session_of( $snapshot ) );
        if ( is_wp_error( $evidence ) ) return $evidence;
        $evaluation = $this->evaluate_group( $rules, $evidence );
        $enrollment = $evidence['enrollment'];
        $current = (string) ( $evidence['rollup']['completion_status'] ?? 'not_started' );
        $has_activity = ! empty( $evidence['rollup']['last_activity_at'] )
            || ! empty( $evidence['rollup']['completed_required_items'] )
            || ! empty( $evidence['rollup']['live_minutes_attended'] )
            || ! empty( $evidence['rollup']['active_learning_seconds'] )
            || ! empty( $evidence['rollup']['video_unique_seconds'] )
            || ! empty( $evidence['items'] )
            || ! empty( $evidence['media'] )
            || ! empty( $evidence['attempts'] );
        $status = ! empty( $evaluation['passed'] ) ? 'completed' : ( $has_activity ? 'in_progress' : 'not_started' );
        // The recompute before this keeps 100% for a learner still stored as completed, so the share is set with the outcome.
        $counts = [ 'met' => 0, 'total' => 0 ];
        $this->count_evaluation_conditions( $evaluation, $counts );
        $share = 'completed' === $status ? 100 : ( $counts['total'] > 0 ? ( $counts['met'] / $counts['total'] ) * 100 : 0 );
        $changes = [ 'completion_status' => $status, 'progress_percent' => number_format( $share, 4, '.', '' ), 'calculation_version' => 2 ];
        if ( 'completed' === $status && 'completed' !== $current ) $changes['completion_decided_at'] = current_time( 'mysql', true );
        if ( 'completed' !== $status ) $changes['completion_decided_at'] = null;
        if ( IARF_LMS_Learning_Repository::rollup_values_differ( $changes, (array) ( $evidence['rollup'] ?? [] ) ) ) $changes['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_participant_rollups', $changes, [ 'enrollment_id' => (int) $enrollment['id'] ] ) ) return new WP_Error( 'completion_state_save_failed', 'Could not update completion state.', [ 'status' => 500 ] );
        if ( $status !== $current ) {
            IARF_LMS_Learning_Audit_Service::record( 'completion_state_changed', $course_id, 'enrollment', (int) $enrollment['id'], [ 'from' => $current, 'to' => $status, 'rule_set_id' => (int) ( $snapshot['learning_operations']['completion_rule_set']['id'] ?? 0 ) ], '', [], $evaluation, 0 );
        }
        if ( 'completed' === $status && 'completed' !== $current ) {
            /** Fires when a learner newly meets a course's completion rules. */
            do_action( 'iarf_lms_completion_achieved', (int) $course_id, (int) $user_id, (int) $enrollment['id'], $evaluation );
        }
        return [ 'status' => $status, 'evaluation' => $evaluation ];
    }

    /**
     * How many published leaf conditions one learner currently satisfies.
     *
     * Evidence is read with the recompute already done by the caller
     * (`$precomputed`), so this never re-enters the rollup recompute that may
     * be asking for the figures. Returns null when the completion engine does
     * not control this course, so callers can fall back to session progress.
     *
     * @return array{rules_met:int,rules_total:int,passed:bool}|WP_Error|null
     */
    public function satisfaction( $course_id, $user_id ) {
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshots( [ absint( $course_id ) ], true )[ absint( $course_id ) ] ?? null;
        $rules = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations']['completion_rule_set']['rules'] ?? [] ) : [];
        $profile = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations']['profile'] ?? [] ) : [];
        if ( ! $rules || 'pass_fail' !== ( $profile['progress_mode'] ?? '' ) ) return null;
        $evidence = $this->evidence( $course_id, $user_id, true, $this->published_session_of( $snapshot ) );
        if ( is_wp_error( $evidence ) ) return $evidence;
        $evaluation = $this->evaluate_group( $rules, $evidence );
        $counts = [ 'met' => 0, 'total' => 0 ];
        $this->count_evaluation_conditions( $evaluation, $counts );
        return [
            'rules_met' => $counts['met'],
            'rules_total' => $counts['total'],
            'passed' => ! empty( $evaluation['passed'] ),
        ];
    }

    private function count_evaluation_conditions( array $node, array &$counts ) {
        if ( 'condition' === ( $node['kind'] ?? '' ) ) {
            $counts['total']++;
            if ( ! empty( $node['passed'] ) ) $counts['met']++;
            return;
        }
        foreach ( (array) ( $node['children'] ?? [] ) as $child ) {
            if ( is_array( $child ) ) $this->count_evaluation_conditions( $child, $counts );
        }
    }

    public function validate( $course_id, array $rules ) {
        global $wpdb;
        $issues = [];
        $nodes = 0;
        $walk = function( $node, $path, $depth ) use ( &$walk, &$issues, &$nodes, $course_id, $wpdb ) {
            $nodes++;
            if ( $nodes > 100 ) { $issues[] = $this->issue( $path, 'too_many_completion_rules', 'Use at most 100 completion-rule nodes.' ); return; }
            if ( $depth > 5 ) { $issues[] = $this->issue( $path, 'completion_rules_too_deep', 'Completion-rule groups may be nested at most five levels.' ); return; }
            if ( isset( $node['operator'] ) ) {
                if ( ! in_array( $node['operator'], [ 'all', 'any' ], true ) ) $issues[] = $this->issue( $path . '/operator', 'invalid_rule_operator', 'Choose all or any.' );
                if ( empty( $node['rules'] ) || ! is_array( $node['rules'] ) ) $issues[] = $this->issue( $path . '/rules', 'completion_group_empty', 'Add at least one requirement.' );
                foreach ( (array) ( $node['rules'] ?? [] ) as $index => $child ) $walk( (array) $child, $path . '/rules/' . $index, $depth + 1 );
                return;
            }
            $type = (string) ( $node['type'] ?? '' );
            if ( ! in_array( $type, self::TYPES, true ) ) { $issues[] = $this->issue( $path . '/type', 'invalid_completion_condition', 'Choose a supported completion condition.' ); return; }
            if ( 'syllabus_item_completed' === $type ) {
                $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id=%d AND course_id=%d", absint( $node['syllabus_id'] ?? 0 ), $course_id ) );
                if ( ! $exists ) $issues[] = $this->issue( $path . '/syllabus_id', 'syllabus_item_not_found', 'Choose a plan item from this course.' );
            }
            if ( in_array( $type, [ 'assessment_placement_passed', 'assignment_placement_graded' ], true ) ) {
                $placement = $wpdb->get_row( $wpdb->prepare( "SELECT p.id,a.assessment_type FROM {$wpdb->prefix}iarf_lms_assessment_placements p INNER JOIN {$wpdb->prefix}iarf_lms_assessments a ON a.id=p.assessment_id WHERE p.id=%d AND p.course_id=%d AND p.status<>'retired'", absint( $node['placement_id'] ?? 0 ), $course_id ), ARRAY_A );
                if ( ! $placement ) $issues[] = $this->issue( $path . '/placement_id', 'assessment_placement_not_found', 'Choose an active placement from this course.' );
                elseif ( 'assignment_placement_graded' === $type && 'assignment' !== $placement['assessment_type'] ) $issues[] = $this->issue( $path . '/placement_id', 'assignment_placement_required', 'Choose an assignment placement.' );
            }
            if ( 'media_coverage' === $type && ( empty( $node['logical_media_key'] ) || (float) ( $node['minimum_percent'] ?? 0 ) <= 0 || (float) $node['minimum_percent'] > 100 ) ) $issues[] = $this->issue( $path, 'invalid_media_coverage_rule', 'Choose a media item and coverage threshold from 1 to 100 percent.' );
            if ( 'attendance_minutes' === $type && ( (int) ( $node['minimum_minutes'] ?? 0 ) < 1 || (int) $node['minimum_minutes'] > 100000 ) ) $issues[] = $this->issue( $path . '/minimum_minutes', 'invalid_attendance_minutes', 'Attendance minutes must be between 1 and 100,000.' );
            if ( in_array( $type, [ 'assignment_placement_graded', 'overall_points' ], true ) && ( (float) ( $node['minimum_percent'] ?? 0 ) < 0 || (float) ( $node['minimum_percent'] ?? 0 ) > 100 ) ) $issues[] = $this->issue( $path . '/minimum_percent', 'invalid_minimum_percent', 'The threshold must be between 0 and 100 percent.' );
        };
        $walk( $rules, '', 0 );
        return $issues;
    }

    public static function promote_published_rules( $course_id, $course_revision_id ) {
        global $wpdb;
        $payload = $wpdb->get_var( $wpdb->prepare( "SELECT payload FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE id=%d AND course_id=%d AND revision_state='published'", absint( $course_revision_id ), absint( $course_id ) ) );
        $snapshot = json_decode( (string) $payload, true );
        $rule_set_id = absint( $snapshot['learning_operations']['completion_rule_set']['id'] ?? 0 );
        self::schedule_course_recalculation( $course_id );
        if ( ! $rule_set_id ) return;
        $wpdb->query( 'START TRANSACTION' );
        try {
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_completion_rule_sets SET state='retired' WHERE course_id=%d AND state='published' AND id<>%d", absint( $course_id ), $rule_set_id ) );
            if ( false === $wpdb->update( $wpdb->prefix . 'iarf_lms_completion_rule_sets', [ 'state' => 'published', 'published_at' => current_time( 'mysql', true ) ], [ 'id' => $rule_set_id, 'course_id' => absint( $course_id ) ] ) ) throw new RuntimeException( 'Could not publish completion rules.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit completion rule publication.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'iarf-network: LMS completion-rule promotion failed: ' . $error->getMessage() );
        }
    }

    /** Asks for a course's learners to be evaluated again in the background. One request is queued at a time. */
    public static function schedule_course_recalculation( $course_id ) {
        if ( ! wp_next_scheduled( 'iarf_lms_recalculate_course_completion', [ absint( $course_id ), 0 ] ) ) {
            wp_schedule_single_event( time() + 5, 'iarf_lms_recalculate_course_completion', [ absint( $course_id ), 0 ] );
        }
    }

    private function evidence( $course_id, $user_id, $precomputed = false, array $session_of = [] ) {
        global $wpdb;
        $enrollment = $this->learning->enrollment( $course_id, $user_id );
        if ( ! $enrollment ) return new WP_Error( 'enrollment_not_found', 'Participant enrolment not found.', [ 'status' => 404 ] );
        if ( ! $precomputed ) {
            $recomputed = $this->learning->recompute_evidence_rollup( $enrollment );
            if ( is_wp_error( $recomputed ) ) return $recomputed;
        }
        $rollup = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id=%d", (int) $enrollment['id'] ), ARRAY_A );
        $items = $wpdb->get_results( $wpdb->prepare( "SELECT syllabus_id,status FROM {$wpdb->prefix}iarf_lms_learner_item_progress WHERE enrollment_id=%d", (int) $enrollment['id'] ), ARRAY_A );
        $media = $wpdb->get_results( $wpdb->prepare( "SELECT logical_media_key,coverage_percent FROM {$wpdb->prefix}iarf_lms_learner_media_progress WHERE enrollment_id=%d", (int) $enrollment['id'] ), ARRAY_A );
        $attempts = $wpdb->get_results( $wpdb->prepare(
            "SELECT id,assessment_placement_id,attempt_number,status,points_earned,points_possible,passed,attempt_snapshot
             FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE enrollment_id=%d AND status<>'voided'
             ORDER BY assessment_placement_id ASC,attempt_number ASC,id ASC",
            (int) $enrollment['id']
        ), ARRAY_A );
        foreach ( (array) $attempts as &$attempt ) {
            $snapshot = json_decode( (string) ( $attempt['attempt_snapshot'] ?? '' ), true );
            $attempt['attempt_snapshot'] = is_array( $snapshot ) ? $snapshot : [];
        }
        unset( $attempt );
        return [ 'enrollment' => $enrollment, 'rollup' => $rollup ?: [], 'items' => $items, 'media' => $media, 'attempts' => $attempts, 'session_of' => $session_of ];
    }

    /** Time slot id to the id of its session. A session is met by a tick on the session or on any of its slots. */
    private function session_of_slots( array $rows ) {
        $map = [];
        foreach ( $rows as $row ) {
            $parent = (int) ( $row['parent_id'] ?? 0 );
            if ( $parent ) $map[ (int) $row['id'] ] = $parent;
        }
        return $map;
    }

    private function published_session_of( $snapshot ) {
        return $this->session_of_slots( is_array( $snapshot ) ? (array) ( $snapshot['syllabus'] ?? [] ) : [] );
    }

    private function evaluate_group( array $group, array $evidence ) {
        $results = [];
        foreach ( (array) ( $group['rules'] ?? [] ) as $rule ) $results[] = isset( $rule['operator'] ) ? $this->evaluate_group( $rule, $evidence ) : $this->evaluate_condition( $rule, $evidence );
        $operator = (string) ( $group['operator'] ?? 'all' );
        $decisions = array_map( static function( $row ) { return ! empty( $row['passed'] ); }, $results );
        $passed = 'any' === $operator ? in_array( true, $decisions, true ) : ! in_array( false, $decisions, true );
        return [ 'kind' => 'group', 'operator' => $operator, 'passed' => $passed && (bool) $results, 'children' => $results ];
    }

    private function evaluate_condition( array $rule, array $evidence ) {
        $type = (string) ( $rule['type'] ?? '' );
        $actual = null;
        $required = null;
        $passed = false;
        if ( 'syllabus_item_completed' === $type ) {
            $required = (int) $rule['syllabus_id'];
            $session_of = (array) ( $evidence['session_of'] ?? [] );
            foreach ( $evidence['items'] as $item ) {
                $row = (int) $item['syllabus_id'];
                $meets = $row === $required || ( isset( $session_of[ $row ] ) && $session_of[ $row ] === $required );
                if ( $meets && in_array( $item['status'], [ 'completed', 'waived' ], true ) ) $passed = true;
            }
            $actual = $passed ? 'completed' : 'not_completed';
        } elseif ( 'media_coverage' === $type ) {
            $required = (float) $rule['minimum_percent'];
            $actual = 0.0;
            foreach ( $evidence['media'] as $media ) if ( (string) $media['logical_media_key'] === (string) $rule['logical_media_key'] ) $actual = max( $actual, (float) $media['coverage_percent'] );
            $passed = $actual >= $required;
        } elseif ( 'attendance_minutes' === $type ) {
            $actual = (int) ( $evidence['rollup']['live_minutes_attended'] ?? 0 );
            $required = (int) $rule['minimum_minutes'];
            $passed = $actual >= $required;
        } elseif ( in_array( $type, [ 'assessment_placement_passed', 'assignment_placement_graded' ], true ) ) {
            $placement_id = (int) $rule['placement_id'];
            $required = 'assessment_placement_passed' === $type ? true : (float) ( $rule['minimum_percent'] ?? 0 );
            $actual = 'assessment_placement_passed' === $type ? false : 0.0;
            $attempt = $this->policy_selected_attempt( (array) $evidence['attempts'], $placement_id );
            if ( $attempt ) {
                if ( 'assessment_placement_passed' === $type ) $actual = ! empty( $attempt['passed'] );
                else {
                    $pass_fail = 'pass_fail' === (string) ( $attempt['attempt_snapshot']['assessment']['evaluation_mode'] ?? 'graded' );
                    $actual = $pass_fail
                        ? ( ! empty( $attempt['passed'] ) ? 100.0 : 0.0 )
                        : ( (float) $attempt['points_possible'] > 0 ? (float) $attempt['points_earned'] / (float) $attempt['points_possible'] * 100 : 0 );
                }
            }
            $passed = 'assessment_placement_passed' === $type ? (bool) $actual : $actual >= $required;
        } elseif ( 'overall_points' === $type ) {
            $possible = (float) ( $evidence['rollup']['assessment_points_possible'] ?? 0 );
            $actual = $possible > 0 ? (float) $evidence['rollup']['assessment_points_earned'] / $possible * 100 : 0;
            $required = (float) $rule['minimum_percent'];
            $passed = $actual >= $required;
        } elseif ( 'manager_approval' === $type ) {
            global $wpdb;
            $latest = (string) $wpdb->get_var( $wpdb->prepare( "SELECT event_type FROM {$wpdb->prefix}iarf_lms_learning_audit_events WHERE course_id=%d AND target_type='enrollment' AND target_id=%d AND event_type IN ('completion_approval_granted','completion_approval_revoked') ORDER BY id DESC LIMIT 1", (int) $evidence['enrollment']['course_id'], (int) $evidence['enrollment']['id'] ) );
            $actual = 'completion_approval_granted' === $latest;
            $required = true;
            $passed = $actual;
        }
        return [ 'kind' => 'condition', 'type' => $type, 'passed' => (bool) $passed, 'actual' => $actual, 'required' => $required ];
    }

    /** Select the result that the attempt's immutable effective policy defines. */
    private function policy_selected_attempt( array $attempts, $placement_id ) {
        $eligible = array_values( array_filter( $attempts, static function( $attempt ) use ( $placement_id ) {
            return (int) ( $attempt['assessment_placement_id'] ?? 0 ) === (int) $placement_id
                && in_array( (string) ( $attempt['status'] ?? '' ), [ 'auto_graded', 'graded', 'returned' ], true );
        } ) );
        if ( ! $eligible ) return null;
        usort( $eligible, static function( $left, $right ) {
            $number = (int) ( $left['attempt_number'] ?? 0 ) <=> (int) ( $right['attempt_number'] ?? 0 );
            return 0 !== $number ? $number : (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 );
        } );
        $latest = end( $eligible );
        $strategy = (string) ( $latest['attempt_snapshot']['policy']['scoring_strategy'] ?? 'highest' );
        if ( 'latest' === $strategy ) return $latest;
        usort( $eligible, static function( $left, $right ) {
            $left_pass_fail = 'pass_fail' === (string) ( $left['attempt_snapshot']['assessment']['evaluation_mode'] ?? 'graded' );
            $right_pass_fail = 'pass_fail' === (string) ( $right['attempt_snapshot']['assessment']['evaluation_mode'] ?? 'graded' );
            $left_ratio = $left_pass_fail
                ? ( ! empty( $left['passed'] ) ? 1 : 0 )
                : ( (float) ( $left['points_possible'] ?? 0 ) > 0 ? (float) $left['points_earned'] / (float) $left['points_possible'] : 0 );
            $right_ratio = $right_pass_fail
                ? ( ! empty( $right['passed'] ) ? 1 : 0 )
                : ( (float) ( $right['points_possible'] ?? 0 ) > 0 ? (float) $right['points_earned'] / (float) $right['points_possible'] : 0 );
            if ( $left_ratio !== $right_ratio ) return $left_ratio <=> $right_ratio;
            $number = (int) ( $left['attempt_number'] ?? 0 ) <=> (int) ( $right['attempt_number'] ?? 0 );
            return 0 !== $number ? $number : (int) ( $left['id'] ?? 0 ) <=> (int) ( $right['id'] ?? 0 );
        } );
        return end( $eligible );
    }

    private function normalize_group( array $group, $depth ) {
        if ( $depth > 5 ) return new WP_Error( 'completion_rules_too_deep', 'Completion rule groups may be nested at most five levels.', [ 'status' => 400 ] );
        $operator = in_array( $group['operator'] ?? '', [ 'all', 'any' ], true ) ? $group['operator'] : 'all';
        $rules = [];
        foreach ( array_slice( array_values( (array) ( $group['rules'] ?? [] ) ), 0, 100 ) as $rule ) {
            if ( ! is_array( $rule ) ) continue;
            if ( isset( $rule['operator'] ) || isset( $rule['rules'] ) ) {
                $child = $this->normalize_group( $rule, $depth + 1 );
                if ( is_wp_error( $child ) ) return $child;
                $rules[] = $child;
                continue;
            }
            $type = sanitize_key( (string) ( $rule['type'] ?? '' ) );
            $normalized = [ 'type' => $type ];
            if ( isset( $rule['syllabus_id'] ) ) $normalized['syllabus_id'] = absint( $rule['syllabus_id'] );
            if ( isset( $rule['placement_id'] ) ) $normalized['placement_id'] = absint( $rule['placement_id'] );
            if ( isset( $rule['logical_media_key'] ) ) $normalized['logical_media_key'] = sanitize_text_field( (string) $rule['logical_media_key'] );
            if ( isset( $rule['minimum_percent'] ) ) $normalized['minimum_percent'] = (float) $rule['minimum_percent'];
            if ( isset( $rule['minimum_minutes'] ) ) $normalized['minimum_minutes'] = absint( $rule['minimum_minutes'] );
            $rules[] = $normalized;
        }
        return [ 'version' => 1, 'operator' => $operator, 'rules' => $rules ];
    }

    private function authorized_course( $course_id, $actor_user_id ) {
        $course = IARF_LMS_Access_Policy::course( absint( $course_id ) );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_completion_rules( $course, absint( $actor_user_id ) ) ) return new WP_Error( 'completion_rules_forbidden', 'You cannot manage completion rules for this item.', [ 'status' => 403 ] );
        return $course;
    }

    private function assert_course_revision( $course_id, $expected_revision, $lock ) { return ( new IARF_LMS_Localization_Service() )->assert_expected_revision( $course_id, $expected_revision, $lock ); }
    private function touch_course( $course_id ) { return ( new IARF_LMS_Localization_Service() )->touch_course( $course_id, 'dirty' ); }
    private function issue( $path, $code, $message ) { return [ 'path' => $path ?: '/', 'code' => $code, 'message' => $message ]; }
}
