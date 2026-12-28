<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-unit-progression.php';
require_once __DIR__ . '/class-assessment-deadlines.php';
require_once __DIR__ . '/class-assessment-scoring.php';

/** Learner assessment delivery, autosave, submission, and safe projections. */
final class IARF_LMS_Assessment_Attempt_Service {
    /**
     * The last save the page sends when the time runs out may arrive this much later.
     * Learners are never told; `expired` and the countdown keep to the deadline itself.
     */
    public const SAVE_GRACE_SECONDS = 30;

    private $attempts;
    private $assessments;
    private $learning;
    private $artifacts;
    private $deadlines;

    public function __construct( $attempts = null, $assessments = null, $learning = null, $artifacts = null ) {
        $this->attempts = $attempts ?: new IARF_LMS_Assessment_Attempt_Repository();
        $this->assessments = $assessments ?: new IARF_LMS_Assessment_Repository();
        $this->learning = $learning ?: new IARF_LMS_Learning_Repository();
        $this->artifacts = $artifacts ?: new IARF_LMS_Assessment_Artifact_Repository();
        $this->deadlines = new IARF_LMS_Assessment_Deadlines( $this->attempts );
    }

    public function course_work( $course_id, $user_id, $scope_type = '', $scope_id = 0 ) {
        $context = $this->published_context( $course_id, $user_id );
        if ( is_wp_error( $context ) ) return $context;
        $placements = $context['placements'];
        if ( $scope_type ) {
            $placements = array_values( array_filter( $placements, static function( $placement ) use ( $scope_type, $scope_id ) {
                return (string) $placement['scope_type'] === (string) $scope_type && (int) $placement['scope_id'] === (int) $scope_id;
            } ) );
        }
        $attempts = $this->attempts->list_for_learner( $course_id, $user_id );
        if ( null === $attempts ) return new WP_Error( 'assessment_read_failed', 'Course Work could not be read.', [ 'status' => 500 ] );
        $latest = [];
        $latest_counted = [];
        $used = [];
        foreach ( $attempts as $attempt ) {
            $placement_id = (int) $attempt['assessment_placement_id'];
            if ( ! isset( $latest[ $placement_id ] ) ) $latest[ $placement_id ] = $attempt;
            if ( 'voided' === (string) $attempt['status'] ) continue;
            if ( ! isset( $latest_counted[ $placement_id ] ) ) $latest_counted[ $placement_id ] = $attempt;
            $used[ $placement_id ] = ( $used[ $placement_id ] ?? 0 ) + 1;
        }
        $revisions = [];
        $scope_ids = array_values( array_unique( array_filter( wp_list_pluck( $placements, 'scope_id' ) ) ) );
        // The published rows, the ones the unit locks read: an unpublished edit does not show here.
        $wanted = array_flip( array_map( 'intval', $scope_ids ) );
        $scope_rows = [];
        foreach ( (array) ( $context['syllabus_rows'] ?? [] ) as $row ) {
            $row = (array) $row;
            $id = (int) ( $row['id'] ?? 0 );
            if ( isset( $wanted[ $id ] ) ) $scope_rows[ $id ] = [ 'id' => $id, 'parent_id' => (int) ( $row['parent_id'] ?? 0 ), 'title' => (string) ( $row['title'] ?? '' ), 'start_date' => $row['start_date'] ?? null ];
        }
        $groups = [ 'available' => [], 'upcoming' => [], 'in_progress' => [], 'awaiting_feedback' => [], 'returned' => [], 'completed' => [], 'closed' => [] ];
        foreach ( $placements as $placement ) {
            if ( ! $this->placement_visible( $placement, false ) ) continue;
            $placement_id = (int) $placement['id'];
            $terms = $this->placement_terms( $placement, $revisions );
            $attempt = $latest[ $placement_id ] ?? null;
            // A voided attempt hands the activity back while attempts remain; once none do, the last counted one stands.
            if ( $attempt && 'voided' === (string) $attempt['status'] ) {
                $attempt = $latest_counted[ $placement_id ] ?? null;
                if ( ! $attempt || ( $used[ $placement_id ] ?? 0 ) < $terms['max_attempts'] ) $attempt = null;
            }
            // The date the server will act on, also where a publication has not reached the attempt yet.
            if ( $attempt ) $attempt['server_deadline_at'] = IARF_LMS_Assessment_Deadlines::deadline_for( $attempt, $placement['due_at'] ?? null );
            $state = $this->course_work_state( $placement, $attempt );
            $groups[ $state ][] = [
                'placement_id' => (int) $placement['id'],
                'placement_uuid' => (string) $placement['placement_uuid'],
                'assessment_id' => (int) $placement['assessment_id'],
                'assessment_type' => (string) $placement['assessment_type'],
                'title' => (string) $placement['title'],
                'scope_type' => (string) $placement['scope_type'],
                'scope_id' => (int) $placement['scope_id'],
                'scope' => $scope_rows[ (int) $placement['scope_id'] ] ?? null,
                'required' => ! empty( $placement['required'] ),
                'available_at' => $this->rfc3339( $placement['available_at'] ?? '' ),
                'due_at' => $this->rfc3339( $placement['due_at'] ?? '' ),
                'time_limit_minutes' => $terms['time_limit_minutes'],
                'max_attempts' => $terms['max_attempts'],
                'attempts_used' => (int) ( $used[ (int) $placement['id'] ] ?? 0 ),
                'result_kind' => $terms['result_kind'],
                'state' => $state,
                'lock' => $this->lock_shape( $this->placement_lock( $context, $placement ) ),
                'feedback_pending' => $attempt ? $this->feedback_pending( $attempt ) : false,
                'attempt' => $attempt ? $this->attempt_summary( $attempt ) : null,
                'effective_due_at' => $this->effective_due_at( $attempt, $placement ),
                'timed' => $this->timed_attempt( $attempt ),
                'can_retry' => $this->can_retry( $latest_counted[ $placement_id ] ?? null, $placement, $terms, $used[ $placement_id ] ?? 0, $context ),
            ];
        }
        return [
            'course_id' => absint( $course_id ),
            'course' => [ 'id' => absint( $course_id ), 'slug' => (string) ( $context['course']['slug'] ?? '' ), 'title' => $context['published_title'] ],
            'profile' => $context['profile'],
            'has_course_work' => (bool) array_sum( array_map( 'count', $groups ) ),
            'groups' => $groups,
        ];
    }

    public function start( $course_id, $placement_id, array $params, $user_id ) {
        global $wpdb;
        $context = $this->published_context( $course_id, $user_id );
        if ( is_wp_error( $context ) ) return $context;
        $placement = $this->find_placement( $context['placements'], $placement_id );
        if ( ! $placement ) return new WP_Error( 'assessment_placement_not_found', 'This activity is not part of the published item.', [ 'status' => 404 ] );
        if ( ! $this->placement_visible( $placement, true ) ) return new WP_Error( 'assessment_not_available', 'This activity is not currently available.', [ 'status' => 409 ] );
        $placement_lock = $this->placement_lock( $context, $placement );
        if ( null !== $placement_lock ) return IARF_LMS_Unit_Progression::locked_error( $placement_lock, 409 );
        $enrollment = $this->learning->enrollment( $course_id, $user_id );
        if ( ! $enrollment || ! in_array( $enrollment['status'], [ 'active', 'completed' ], true ) ) return new WP_Error( 'enrollment_required', 'Active enrolment is required for this activity.', [ 'status' => 403 ] );
        $revision = $this->assessments->revision( (int) $placement['assessment_revision_id'] );
        if ( ! $revision || empty( $revision['checksum_valid'] ) || (int) $revision['assessment_id'] !== (int) $placement['assessment_id'] || ! hash_equals( (string) $revision['checksum'], (string) $placement['assessment_revision_checksum'] ) ) {
            return new WP_Error( 'assessment_revision_invalid', 'The published assessment revision cannot be verified.', [ 'status' => 409 ] );
        }
        $active = $this->attempts->active_for_placement( $placement_id, $user_id );
        if ( $active ) $active = $this->deadlines->refresh( $active );
        if ( $active && self::attempt_expired( $active, self::SAVE_GRACE_SECONDS ) ) {
            $this->close_expired( $course_id, (int) $active['id'] );
            $active = $this->attempts->active_for_placement( $placement_id, $user_id );
        }
        if ( $active ) return $this->get( $course_id, (int) $active['id'], $user_id );
        $client_key = sanitize_text_field( (string) ( $params['idempotency_key'] ?? '' ) );
        if ( strlen( $client_key ) < 8 || strlen( $client_key ) > 191 ) return new WP_Error( 'idempotency_key_required', 'Provide an idempotency key between 8 and 191 characters.', [ 'status' => 400 ] );
        $idempotency_key = hash( 'sha256', implode( '|', [ $course_id, $placement_id, $user_id, $client_key ] ) );
        $existing = $this->attempts->find_by_idempotency_key( $idempotency_key );
        if ( $existing ) {
            if ( (int) $existing['course_id'] !== (int) $course_id || (int) $existing['user_id'] !== (int) $user_id ) return new WP_Error( 'idempotency_key_conflict', 'The idempotency key belongs to a different request.', [ 'status' => 409 ] );
            return $this->get( $course_id, (int) $existing['id'], $user_id );
        }

        $policy = IARF_LMS_Assessment_Scoring::merged_policy( (array) ( $revision['assessment']['settings']['attempt_policy'] ?? [] ), (array) ( $placement['attempt_policy_override'] ?? [] ) );
        $attempt_count = $this->attempts->attempt_count( $placement_id, $user_id );
        if ( $attempt_count >= (int) $policy['max_attempts'] ) return new WP_Error( 'attempt_limit_reached', 'No attempts remain for this activity.', [ 'status' => 409 ] );
        $started_at = current_time( 'mysql', true );
        $deadline = $this->deadline( $started_at, $placement['due_at'] ?? '', (int) $policy['time_limit_minutes'] );
        $seed = hash_hmac( 'sha256', implode( '|', [ $course_id, $placement_id, $user_id, $this->attempts->next_attempt_number( $placement_id, $user_id ) ] ), wp_salt( 'auth' ) );
        $attempt_snapshot = $this->build_attempt_snapshot( $revision['assessment'], $placement, $policy, $seed );

        $wpdb->query( 'START TRANSACTION' );
        try {
            $locked_enrollment = $this->learning->enrollment( $course_id, $user_id, true );
            if ( ! $locked_enrollment || ! in_array( $locked_enrollment['status'], [ 'active', 'completed' ], true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'enrollment_required', 'Active enrolment is required for this activity.', [ 'status' => 403 ] );
            }
            $existing = $this->attempts->find_by_idempotency_key( $idempotency_key );
            if ( $existing ) {
                $wpdb->query( 'ROLLBACK' );
                return $this->get( $course_id, (int) $existing['id'], $user_id );
            }
            if ( $this->attempts->attempt_count( $placement_id, $user_id ) >= (int) $policy['max_attempts'] ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'attempt_limit_reached', 'No attempts remain for this activity.', [ 'status' => 409 ] );
            }
            $attempt_number = $this->attempts->next_attempt_number( $placement_id, $user_id );
            $attempt_id = $this->attempts->create( [
                'assessment_id' => (int) $placement['assessment_id'],
                'assessment_revision_id' => (int) $placement['assessment_revision_id'],
                'assessment_placement_id' => (int) $placement['id'],
                'course_id' => (int) $course_id,
                'course_revision_id' => (int) $context['course_revision_id'],
                'placement_config_revision' => (int) $placement['config_revision'],
                'placement_checksum' => (string) $placement['checksum'],
                'enrollment_id' => (int) $locked_enrollment['id'],
                'user_id' => (int) $user_id,
                'attempt_number' => $attempt_number,
                'attempt_revision' => 1,
                'status' => 'in_progress',
                'started_at' => $started_at,
                'server_deadline_at' => $deadline ?: null,
                'points_possible' => (float) $attempt_snapshot['points_possible'],
                'attempt_snapshot' => wp_json_encode( $attempt_snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
                'idempotency_key' => $idempotency_key,
            ] );
            if ( ! $attempt_id ) throw new RuntimeException( 'Could not start the assessment attempt.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment attempt.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_attempt_start_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( 'assessment_attempt_started', $course_id, 'assessment_attempt', $attempt_id, [ 'placement_id' => (int) $placement_id ], '', [], [], $user_id );
        return $this->get( $course_id, $attempt_id, $user_id );
    }

    /**
     * The learner's own attempt. Staff read other people's attempts only
     * through /management/grading/attempts/{id}, which applies the
     * assessments switch and hides a participant's identity from staff
     * without that permission; here another person's attempt is not found.
     */
    public function get( $course_id, $attempt_id, $user_id ) {
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) return $refusal;
        $attempt = $this->attempts->get( $course_id, $attempt_id );
        if ( ! $attempt || (int) $attempt['user_id'] !== (int) $user_id ) {
            return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
        }
        // Opening the attempt reads the published date, so the learner sees the deadline the course has now.
        $attempt = $this->deadlines->refresh( $attempt, true );
        if ( self::attempt_expired( $attempt, self::SAVE_GRACE_SECONDS ) ) {
            $this->close_expired( $course_id, $attempt_id );
            $attempt = $this->attempts->get( $course_id, $attempt_id );
        }
        return $this->learner_view( $attempt, $user_id );
    }

    /** The learner's view of an attempt as stored now, with its answers, files and rubric scores. */
    private function learner_view( array $attempt, $user_id ) {
        $attempt_id = (int) $attempt['id'];
        return $this->learner_attempt_projection( $attempt, $this->attempts->responses( $attempt_id ), $this->artifacts->list_for_attempt( $attempt_id ), $this->attempts->rubric_scores( $attempt_id ), $user_id );
    }

    public function save_response( $course_id, $attempt_id, $item_uuid, array $params, $user_id ) {
        global $wpdb;
        // Asked here as well as in get(), which gives the answer below: a refused save must not have been written.
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) return $refusal;
        $attempt = $this->attempts->get( $course_id, $attempt_id );
        if ( ! $attempt ) return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
        if ( (int) $attempt['user_id'] !== (int) $user_id ) return new WP_Error( 'assessment_attempt_forbidden', 'You cannot edit this attempt.', [ 'status' => 403 ] );
        if ( ! in_array( $attempt['status'], [ 'in_progress', 'reopened' ], true ) ) return new WP_Error( 'assessment_attempt_locked', 'This attempt is no longer editable.', [ 'status' => 409 ] );
        // A save near or past the deadline reads the published date first, so a deadline the course has moved keeps the learner going.
        $attempt = $this->deadlines->refresh( $attempt );
        if ( self::attempt_expired( $attempt, self::SAVE_GRACE_SECONDS ) ) {
            $this->close_expired( $course_id, $attempt_id );
            return new WP_Error( 'assessment_deadline_passed', 'The attempt time limit has ended. Submit the saved work.', [ 'status' => 409 ] );
        }
        $item = $this->snapshot_item( $attempt, $item_uuid );
        if ( ! $item ) return new WP_Error( 'assessment_item_not_found', 'This item is not part of the delivered attempt.', [ 'status' => 404 ] );
        $response = $this->normalize_response( $attempt, $item, $params['response'] ?? null );
        if ( is_wp_error( $response ) ) return $response;
        $expected_revision = absint( $params['expected_attempt_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'attempt_revision_required', 'expected_attempt_revision is required.', [ 'status' => 400 ] );
        $encoded = wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
        $hash = hash( 'sha256', (string) $encoded );

        $wpdb->query( 'START TRANSACTION' );
        try {
            $locked = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $locked || (int) $locked['attempt_revision'] !== $expected_revision ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'attempt_revision_conflict', 'This attempt changed in another tab. Reload before continuing.', [ 'status' => 409, 'current_revision' => (int) ( $locked['attempt_revision'] ?? 0 ) ] );
            }
            if ( ! in_array( $locked['status'], [ 'in_progress', 'reopened' ], true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_attempt_locked', 'This attempt is no longer editable.', [ 'status' => 409 ] );
            }
            if ( ! $this->attempts->save_response( $attempt_id, $item_uuid, $encoded, $hash ) || ! $this->attempts->advance_revision( $attempt_id, $expected_revision ) ) throw new RuntimeException( 'Could not save the response.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the response.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_response_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        return $this->learner_view( $this->attempts->get( $course_id, $attempt_id ), $user_id );
    }

    public function submit( $course_id, $attempt_id, array $params, $user_id ) {
        // As for a save: a refused submission must not have closed the attempt.
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) return $refusal;
        $expected_revision = absint( $params['expected_attempt_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'attempt_revision_required', 'expected_attempt_revision is required.', [ 'status' => 400 ] );
        $at_deadline = filter_var( $params['at_deadline'] ?? false, FILTER_VALIDATE_BOOLEAN );
        $settled = $this->settle( $course_id, $attempt_id, $expected_revision, $user_id, $at_deadline );
        if ( is_wp_error( $settled ) ) return $settled;
        return $this->get( $course_id, $attempt_id, $user_id );
    }

    /**
     * Closes an open attempt whose time has run out, with the answers it holds.
     * Reads of the attempt, a learner starting again and the hourly job come here.
     * Nothing happens while the time has not run out.
     */
    public function close_expired( $course_id, $attempt_id ) {
        $attempt = $this->attempts->get( $course_id, $attempt_id );
        if ( ! $attempt || ! self::attempt_expired( $attempt, self::SAVE_GRACE_SECONDS ) ) return false;
        return true === $this->settle( $course_id, $attempt_id, null, (int) $attempt['user_id'] );
    }

    /** Closes every open attempt whose time has run out and returns how many it closed. */
    public function close_due_attempts( $limit = 100 ) {
        $closed = 0;
        foreach ( $this->attempts->expired_open( gmdate( 'Y-m-d H:i:s', time() - self::SAVE_GRACE_SECONDS ), $limit ) as $attempt ) {
            if ( $this->close_expired( (int) $attempt['course_id'], (int) $attempt['id'] ) ) ++$closed;
        }
        return $closed;
    }

    /** WP-Cron callback for the hourly time-out job. */
    public static function run_time_out_job() {
        ( new self() )->close_due_attempts( 200 );
    }

    /**
     * Hands an open attempt on to grading. A learner's submission, with its
     * revision, must answer every required question unless the time has run out.
     * A time-out (revision null) closes the attempt with what it holds: each
     * required question left empty is recorded and scored zero.
     *
     * With $at_deadline the learner's page hands in by itself because its time is
     * up. When the deadline has moved since the page last heard of it, nothing is
     * handed in and the learner goes on.
     *
     * Returns true when the attempt was closed, false when a time-out found
     * nothing to close, or a WP_Error.
     */
    private function settle( $course_id, $attempt_id, $expected_revision, $actor_user_id, $at_deadline = false ) {
        global $wpdb;
        $timed_out = null === $expected_revision;
        $wpdb->query( 'START TRANSACTION' );
        try {
            $attempt = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $attempt ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
            }
            if ( ! $timed_out && (int) $attempt['user_id'] !== (int) $actor_user_id ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_attempt_forbidden', 'You cannot submit this attempt.', [ 'status' => 403 ] );
            }
            // The locked read asks for the published date before it decides, so nothing closes on a date that has moved.
            $attempt = $this->deadlines->refresh( $attempt );
            $expired = self::attempt_expired( $attempt );
            if ( $timed_out && ! $expired ) {
                // Nothing closes here; the commit keeps a deadline that the refresh has moved.
                if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not record the attempt deadline.' );
                return false;
            }
            $revision = $timed_out ? (int) $attempt['attempt_revision'] : $expected_revision;
            if ( (int) $attempt['attempt_revision'] !== $revision || ! in_array( $attempt['status'], [ 'in_progress', 'reopened' ], true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'attempt_revision_conflict', 'This attempt changed or was already submitted.', [ 'status' => 409, 'current_revision' => (int) $attempt['attempt_revision'] ] );
            }
            // The page's clock may run a little ahead, so an end within the grace time counts as reached.
            if ( $at_deadline && ! self::attempt_expired( $attempt, -self::SAVE_GRACE_SECONDS ) ) {
                if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not record the attempt deadline.' );
                return new WP_Error( 'assessment_deadline_moved', 'The deadline has been moved, so nothing was submitted.', [ 'status' => 409 ] );
            }

            $items = (array) ( $attempt['attempt_snapshot']['assessment']['items'] ?? [] );
            $types = [];
            foreach ( $items as $item ) $types[ (string) $item['item_uuid'] ] = (string) $item['item_type'];
            $responses_by_item = $this->responses_by_item( $attempt_id );
            $missing = [];
            foreach ( $items as $item ) {
                if ( empty( $item['settings']['required'] ) ) continue;
                $uuid = (string) $item['item_uuid'];
                if ( ! isset( $responses_by_item[ $uuid ] ) || self::response_is_empty( $responses_by_item[ $uuid ]['response'] ) ) $missing[] = $uuid;
            }
            if ( $missing && ! $expired ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'answers_missing', 'Complete all required items before submitting.', [ 'status' => 400, 'params' => [ 'items' => $missing ] ] );
            }
            // A required question left empty when the time ran out is recorded now, so the grader sees it.
            // A written one scores zero here; a choice is scored below like any other.
            $zeroed = [];
            foreach ( $missing as $uuid ) {
                $response_id = $this->attempts->ensure_response( $attempt_id, $uuid, IARF_LMS_Assessment_Scoring::empty_response( $types[ $uuid ] ) );
                if ( ! $response_id ) throw new RuntimeException( 'Could not record an unanswered question.' );
                if ( in_array( $types[ $uuid ], [ 'single_choice', 'multiple_response', 'true_false' ], true ) ) continue;
                if ( ! $this->attempts->update_response_grade( $response_id, [ 'auto_points' => 0, 'manual_points' => 0, 'grading_status' => 'graded' ] ) ) throw new RuntimeException( 'Could not record an unanswered question.' );
                $zeroed[] = $uuid;
            }
            if ( $missing ) $responses_by_item = $this->responses_by_item( $attempt_id );

            $points_earned = 0.0;
            $manual_grading = false;
            foreach ( $items as $item ) {
                $uuid = (string) $item['item_uuid'];
                $response = $responses_by_item[ $uuid ] ?? null;
                if ( in_array( $item['item_type'], [ 'single_choice', 'multiple_response', 'true_false' ], true ) ) {
                    $points = IARF_LMS_Assessment_Scoring::score_item( $item, $response['response'] ?? null )['points'];
                    $points_earned += $points;
                    if ( $response ) $this->attempts->update_response_grade( (int) $response['id'], [ 'auto_points' => $points, 'manual_points' => 0, 'grading_status' => 'auto_graded' ] );
                } else {
                    $manual_grading = true;
                    if ( $response && ! in_array( $uuid, $zeroed, true ) ) $this->attempts->update_response_grade( (int) $response['id'], [ 'grading_status' => 'ungraded' ] );
                }
            }
            $possible = (float) $attempt['points_possible'];
            $passing_percent = (float) ( $attempt['attempt_snapshot']['policy']['passing_percent'] ?? 70 );
            $passed = $manual_grading ? null : IARF_LMS_Assessment_Scoring::passed( $points_earned, $possible, $passing_percent );
            $status = $manual_grading ? 'needs_grading' : 'auto_graded';
            $now = current_time( 'mysql', true );
            if ( ! $this->attempts->update_attempt( $attempt_id, [
                'status' => $status,
                'submitted_at' => $now,
                'graded_at' => $manual_grading ? null : $now,
                'points_earned' => $points_earned,
                'points_possible' => $possible,
                'passed' => null === $passed ? null : ( $passed ? '1' : '0' ),
            ], $revision ) ) throw new RuntimeException( 'Could not submit the attempt.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment submission.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_submit_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        $this->recompute_learning_state( $course_id, (int) $attempt['user_id'] );
        IARF_LMS_Learning_Audit_Service::record( $timed_out ? 'assessment_attempt_timed_out' : 'assessment_attempt_submitted', $course_id, 'assessment_attempt', $attempt_id, [ 'status' => $status ], '', [], [], (int) $attempt['user_id'] );
        return true;
    }

    private function responses_by_item( $attempt_id ) {
        $by_item = [];
        foreach ( $this->attempts->responses( $attempt_id ) as $response ) $by_item[ (string) $response['item_uuid'] ] = $response;
        return $by_item;
    }

    public function published_context( $course_id, $user_id = 0 ) {
        global $wpdb;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT id,status,published_revision_id,slug,title FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d",
            absint( $course_id )
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) return new WP_Error( 'assessment_read_failed', 'Course Work could not be read.', [ 'status' => 500 ] );
        if ( ! $course || 'published' !== $course['status'] || empty( $course['published_revision_id'] ) ) return new WP_Error( 'course_not_published', 'This item is not currently published.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learner_course_work', $course_id ) ) return new WP_Error( 'course_work_disabled', 'Course Work is not enabled for this item.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessments', $course_id )
            || ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessment_placements', $course_id ) ) {
            return new WP_Error( 'course_work_dependencies_disabled', 'Course Work delivery is not enabled for this item.', [ 'status' => 404 ] );
        }
        if ( $user_id && ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) return new WP_Error( 'course_work_forbidden', 'An approved Network account is required.', [ 'status' => 403 ] );
        // Asked before the enrolment and the published work are read, and before start() writes anything.
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) return $refusal;
        if ( $user_id ) {
            $enrollment = $this->learning->enrollment( $course_id, $user_id );
            if ( ! $enrollment || ! in_array( (string) $enrollment['status'], [ 'active', 'completed' ], true ) ) return new WP_Error( 'enrollment_required', 'Active enrolment is required for Course Work.', [ 'status' => 403 ] );
        }
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $learning = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations'] ?? [] ) : [];
        $profile = (array) ( $learning['profile'] ?? [] );
        if ( ! $profile || ( empty( $profile['quizzes_enabled'] ) && empty( $profile['assignments_enabled'] ) ) ) return new WP_Error( 'course_work_unavailable', 'This item has no published learner activities.', [ 'status' => 404 ] );
        $assignments_enabled = ! empty( $profile['assignments_enabled'] ) && IARF_LMS_Learning_Feature_Gate::enabled( 'assignments', $course_id );
        $quizzes_enabled = ! empty( $profile['quizzes_enabled'] );
        $placements = array_values( array_filter( (array) ( $learning['placements'] ?? [] ), static function( $placement ) use ( $assignments_enabled, $quizzes_enabled ) {
            return 'assignment' === (string) ( $placement['assessment_type'] ?? '' ) ? $assignments_enabled : $quizzes_enabled;
        } ) );
        if ( ! $placements ) return new WP_Error( 'course_work_unavailable', 'This item has no published learner activities.', [ 'status' => 404 ] );
        // Unit locks for this viewer, from the same published snapshot the
        // placements came from. Course-wide placements never lock.
        $unit_locks = [];
        $syllabus_rows = is_array( $snapshot ) ? (array) ( $snapshot['syllabus'] ?? [] ) : [];
        if ( $user_id && is_array( $snapshot ) && is_array( $snapshot['course'] ?? null ) ) {
            $ticked = isset( $enrollment ) && is_array( $enrollment )
                ? IARF_LMS_Unit_Progression::ticked_ids_from_progress( $enrollment['progress'] ?? array() )
                : null;
            $assess = IARF_LMS_Unit_Progression::assess_for_course( (object) $snapshot['course'], $user_id, $snapshot, null, $ticked );
            $unit_locks = $assess['locks'];
        }
        return [
            'course' => $course,
            // The title learners read: the course row may hold one that is still a draft. The slug has no draft.
            'published_title' => (string) ( $snapshot['course']['title'] ?? $course['title'] ?? '' ),
            'course_revision_id' => (int) $course['published_revision_id'],
            'profile' => $profile,
            'placements' => $placements,
            'user_id' => absint( $user_id ),
            'unit_locks' => $unit_locks,
            'syllabus_rows' => $syllabus_rows,
        ];
    }

    private function build_attempt_snapshot( array $assessment, array $placement, array $policy, $seed ) {
        $items = array_values( (array) ( $assessment['items'] ?? [] ) );
        if ( ! empty( $policy['shuffle_items'] ) ) $items = $this->deterministic_order( $items, $seed, 'item_uuid' );
        foreach ( $items as &$item ) {
            $item['options'] = array_values( (array) ( $item['options'] ?? [] ) );
            if ( ! empty( $policy['shuffle_options'] ) && $item['options'] ) $item['options'] = $this->deterministic_order( $item['options'], $seed . '|' . $item['item_uuid'], 'option_uuid' );
        }
        unset( $item );
        $points = array_sum( array_map( static function( $item ) { return (float) ( $item['points'] ?? 0 ); }, $items ) );
        $evaluation_mode = (string) ( $assessment['settings']['evaluation_mode'] ?? 'graded' );
        if ( ! in_array( $evaluation_mode, [ 'graded', 'pass_fail' ], true ) ) $evaluation_mode = 'graded';
        return [
            'schema' => 2,
            'assessment' => [
                'id' => (int) $assessment['id'],
                'assessment_type' => (string) $assessment['assessment_type'],
                'evaluation_mode' => $evaluation_mode,
                'title' => (string) $assessment['title'],
                'instructions' => (string) $assessment['instructions'],
                'items' => $items,
            ],
            'placement' => $placement,
            'policy' => $policy,
            'rubric' => (array) ( $assessment['settings']['rubric'] ?? [] ),
            'points_possible' => (float) $points,
            'order_seed_checksum' => hash( 'sha256', $seed ),
        ];
    }

    private function learner_attempt_projection( array $attempt, array $responses, array $artifacts, array $rubric_scores, $viewer_id ) {
        $snapshot = $attempt['attempt_snapshot'];
        $assessment = (array) ( $snapshot['assessment'] ?? [] );
        $evaluation_mode = $this->evaluation_mode( $attempt );
        $graded_mode = 'graded' === $evaluation_mode;
        $items = [];
        foreach ( (array) ( $assessment['items'] ?? [] ) as $item ) {
            $options = [];
            foreach ( (array) ( $item['options'] ?? [] ) as $option ) $options[] = [ 'option_uuid' => (string) $option['option_uuid'], 'option_text' => (string) $option['option_text'] ];
            $items[] = [
                'item_uuid' => (string) $item['item_uuid'],
                'item_type' => (string) $item['item_type'],
                'prompt' => (string) $item['prompt'],
                'guidance' => (string) ( $item['guidance'] ?? '' ),
                'points' => $graded_mode ? (float) $item['points'] : null,
                'settings' => [
                    'required' => ! empty( $item['settings']['required'] ),
                    'accepted_file_types' => (array) ( $item['settings']['accepted_file_types'] ?? [] ),
                    'max_file_size_mb' => (int) ( $item['settings']['max_file_size_mb'] ?? 20 ),
                    'max_files' => (int) ( $item['settings']['max_files'] ?? 5 ),
                ],
                'options' => $options,
            ];
        }
        $safe_responses = [];
        $feedback_mode = (string) ( $snapshot['policy']['feedback_mode'] ?? 'after_grading' );
        $result_released = $this->result_released( $attempt['status'] );
        $show_points = $graded_mode && $result_released && 'never' !== $feedback_mode;
        $show_result = $result_released;
        $show_feedback = 'returned' === $attempt['status'] && 'never' !== $feedback_mode;
        foreach ( $responses as $response ) {
            $safe_responses[] = [
                'item_uuid' => (string) $response['item_uuid'],
                'response' => $response['response'],
                'state' => self::response_is_empty( $response['response'] ) ? 'missing' : 'answered',
                'saved_at' => $this->rfc3339( $response['last_saved_at'] ?? '' ),
                'feedback' => $show_feedback ? (string) $response['grader_feedback'] : '',
                'points' => $show_points ? (float) $response['auto_points'] + (float) $response['manual_points'] : null,
            ];
        }
        return [
            'id' => (int) $attempt['id'],
            'course_id' => (int) $attempt['course_id'],
            'placement_id' => (int) $attempt['assessment_placement_id'],
            'attempt_number' => (int) $attempt['attempt_number'],
            'attempt_revision' => (int) $attempt['attempt_revision'],
            'status' => (string) $attempt['status'],
            'started_at' => $this->rfc3339( $attempt['started_at'] ),
            'server_deadline_at' => $this->rfc3339( $attempt['server_deadline_at'] ?? '' ),
            'deadline_at' => $this->rfc3339( $attempt['server_deadline_at'] ?? '' ),
            'server_now' => $this->server_now(),
            'expired' => self::attempt_expired( $attempt ),
            'learner_note' => $this->learner_note( $attempt ),
            'submitted_at' => $this->rfc3339( $attempt['submitted_at'] ?? '' ),
            'graded_at' => $this->rfc3339( $attempt['graded_at'] ?? '' ),
            'returned_at' => $this->rfc3339( $attempt['returned_at'] ?? '' ),
            'evaluation_mode' => $evaluation_mode,
            'points_earned' => $show_points ? (float) $attempt['points_earned'] : null,
            'points_possible' => $graded_mode ? (float) $attempt['points_possible'] : null,
            'passed' => $show_result ? $attempt['passed'] : null,
            'feedback_pending' => $this->feedback_pending( $attempt ),
            'assessment' => [
                'assessment_type' => (string) $assessment['assessment_type'],
                'evaluation_mode' => $evaluation_mode,
                'title' => (string) $assessment['title'],
                'instructions' => (string) $assessment['instructions'],
                'items' => $items,
                'rubric' => $graded_mode ? (array) ( $snapshot['rubric'] ?? [] ) : [],
            ],
            // The pass mark, and which attempt counts, are for the course team.
            'policy' => array_diff_key( (array) ( $snapshot['policy'] ?? [] ), [ 'passing_percent' => 0, 'scoring_strategy' => 0 ] ),
            'responses' => $safe_responses,
            'rubric_scores' => $show_points ? array_map( static function( $score ) use ( $show_feedback ) {
                return [
                    'item_uuid' => (string) $score['item_uuid'],
                    'criterion_uuid' => (string) $score['criterion_uuid'],
                    'level_uuid' => (string) $score['level_uuid'],
                    'points' => (float) $score['points'],
                    'feedback' => $show_feedback ? (string) $score['feedback'] : '',
                ];
            }, $rubric_scores ) : [],
            'artifacts' => array_map( function( $artifact ) use ( $viewer_id ) { return $this->artifact_projection( $artifact, $viewer_id ); }, $artifacts ),
        ];
    }

    /** The artifacts are read here, because only the attempt's own files may be attached to an answer. */
    private function normalize_response( array $attempt, array $item, $value ) {
        $owned = 'file_submission' === $item['item_type'] ? $this->artifacts->active_ids_for_item( (int) $attempt['id'], (string) $item['item_uuid'] ) : [];
        return IARF_LMS_Assessment_Scoring::normalize_response( $item, $value, $owned );
    }

    private function recompute_learning_state( $course_id, $user_id ) {
        $enrollment = $this->learning->enrollment( $course_id, $user_id );
        if ( $enrollment ) $this->learning->recompute_evidence_rollup( $enrollment );
        $this->learning->recompute_daily_rollup( $course_id, gmdate( 'Y-m-d' ) );
        /** Fires when a learner's progress or results in a course change, so that completion can be checked again. */
        do_action( 'iarf_lms_learning_evidence_changed', (int) $course_id, (int) $user_id, true );
    }

    private function artifact_projection( array $artifact, $viewer_id ) {
        $object = class_exists( 'IARF_Media_Registry' ) ? IARF_Media_Registry::get_object( (int) $artifact['media_object_id'] ) : null;
        $download_url = $object && class_exists( 'IARF_Media_Delivery_Service' ) ? IARF_Media_Delivery_Service::download_url_for( $object, absint( $viewer_id ) ) : '';
        return [
            'id' => (int) $artifact['id'],
            'item_uuid' => (string) $artifact['item_uuid'],
            'filename' => (string) $artifact['original_filename'],
            'mime' => (string) $artifact['detected_mime'],
            'bytes' => (int) $artifact['byte_size'],
            'scan_status' => (string) $artifact['scan_status'],
            'uploaded_at' => $this->rfc3339( $artifact['uploaded_at'] ?? '' ),
            'download_url' => $download_url,
        ];
    }

    /** The unit lock of one placement, or null when its unit is open. */
    private function placement_lock( array $context, array $placement ) {
        if ( 'course' === (string) ( $placement['scope_type'] ?? '' ) ) return null;
        $scope_id = (int) ( $placement['scope_id'] ?? 0 );
        if ( $scope_id < 1 ) return null;
        $rows = (array) ( $context['syllabus_rows'] ?? [] );
        $unit_id = IARF_LMS_Unit_Progression::unit_id_for_row( $rows, $scope_id );
        if ( $unit_id < 1 ) return null;
        return $context['unit_locks'][ $unit_id ] ?? null;
    }

    /** Limits and result kind of one placement, read from its published assessment revision. */
    private function placement_terms( array $placement, array &$revisions ) {
        $revision_id = (int) ( $placement['assessment_revision_id'] ?? 0 );
        if ( ! array_key_exists( $revision_id, $revisions ) ) $revisions[ $revision_id ] = $this->assessments->revision( $revision_id );
        $revision = $revisions[ $revision_id ];
        $policy = IARF_LMS_Assessment_Scoring::merged_policy( (array) ( $revision['assessment']['settings']['attempt_policy'] ?? [] ), (array) ( $placement['attempt_policy_override'] ?? [] ) );
        return [
            'time_limit_minutes' => $policy['time_limit_minutes'] > 0 ? (int) $policy['time_limit_minutes'] : null,
            'max_attempts' => (int) $policy['max_attempts'],
            'result_kind' => 'pass_fail' === (string) ( $revision['assessment']['settings']['evaluation_mode'] ?? '' ) ? 'pass_fail' : 'points',
        ];
    }

    /** The learner's view of a unit lock: null, or its reason with the sentence that goes with it. */
    private function lock_shape( $lock ) {
        if ( ! is_array( $lock ) ) return null;
        return [ 'reason' => (string) ( $lock['reason'] ?? '' ), 'message' => 'This unit is not open yet.' ] + $lock;
    }

    private function placement_visible( array $placement, $for_start ) {
        $now = time();
        $available = ! empty( $placement['available_at'] ) ? strtotime( $placement['available_at'] . ' UTC' ) : 0;
        $due = ! empty( $placement['due_at'] ) ? strtotime( $placement['due_at'] . ' UTC' ) : 0;
        if ( $available && $now < $available ) return ! $for_start;
        if ( $for_start && $due && $now > $due ) return false;
        return true;
    }

    /**
     * Whether the participant may now see the result (score and pass).
     *
     * Finalising a grade releases the result; written feedback still waits
     * for the attempt to be returned. Submitted work awaiting a grade stays
     * unreleased.
     */
    private function result_released( $status ) {
        return in_array( (string) $status, [ 'auto_graded', 'graded', 'returned' ], true );
    }

    private function attempt_has_manual_items( array $attempt ) {
        return (bool) array_filter( (array) ( $attempt['attempt_snapshot']['assessment']['items'] ?? [] ), static function( $item ) {
            return in_array( (string) ( $item['item_type'] ?? '' ), [ 'short_answer', 'long_answer', 'file_submission' ], true );
        } );
    }

    /** Whether written feedback is still to come; never, where the activity does not release any. */
    private function feedback_pending( array $attempt ) {
        return $this->attempt_has_manual_items( $attempt )
            && 'returned' !== (string) $attempt['status']
            && 'never' !== (string) ( $attempt['attempt_snapshot']['policy']['feedback_mode'] ?? 'after_grading' );
    }

    /** The deadline an open attempt runs to, or else the placement's due date. */
    private function effective_due_at( $attempt, array $placement ) {
        if ( $attempt && in_array( (string) $attempt['status'], [ 'in_progress', 'reopened' ], true ) ) return $this->rfc3339( $attempt['server_deadline_at'] ?? '' );
        return $this->rfc3339( $placement['due_at'] ?? '' );
    }

    /** Whether an attempt in progress runs against its time limit: its deadline is the end of that limit. */
    private function timed_attempt( $attempt ) {
        if ( ! $attempt || 'in_progress' !== (string) $attempt['status'] || empty( $attempt['started_at'] ) ) return false;
        $limit = (int) ( $attempt['attempt_snapshot']['policy']['time_limit_minutes'] ?? 0 );
        $deadline = (string) ( $attempt['server_deadline_at'] ?? '' );
        if ( $limit < 1 || '' === $deadline ) return false;
        return strtotime( $deadline . ' UTC' ) === strtotime( $attempt['started_at'] . ' UTC +' . $limit . ' minutes' );
    }

    /**
     * Whether the learner may try again: the last counted attempt has a released result that did not pass, and
     * the attempts left, the due date and the unit allow another one.
     */
    private function can_retry( $counted, array $placement, array $terms, $used, array $context ) {
        if ( ! $counted || ! $this->result_released( (string) $counted['status'] ) ) return false;
        $passed = $counted['passed'] ?? null;
        if ( null === $passed || (bool) $passed ) return false;
        $due = ! empty( $placement['due_at'] ) ? strtotime( $placement['due_at'] . ' UTC' ) : 0;
        return (int) $used < $terms['max_attempts'] && ! ( $due && time() > $due ) && null === $this->placement_lock( $context, $placement );
    }

    private function course_work_state( array $placement, $attempt ) {
        if ( $attempt ) {
            if ( in_array( $attempt['status'], [ 'in_progress', 'reopened' ], true ) ) return 'in_progress';
            if ( 'returned' === $attempt['status'] ) return 'returned';
            if ( $this->result_released( $attempt['status'] ) ) return 'completed';
            if ( in_array( $attempt['status'], [ 'submitted', 'needs_grading' ], true ) ) return 'awaiting_feedback';
            return 'completed';
        }
        $available = ! empty( $placement['available_at'] ) ? strtotime( $placement['available_at'] . ' UTC' ) : 0;
        $due = ! empty( $placement['due_at'] ) ? strtotime( $placement['due_at'] . ' UTC' ) : 0;
        if ( $due && time() > $due ) return 'closed';
        return $available && time() < $available ? 'upcoming' : 'available';
    }

    private function attempt_summary( array $attempt ) {
        $evaluation_mode = $this->evaluation_mode( $attempt );
        $graded_mode = 'graded' === $evaluation_mode;
        $feedback_mode = (string) ( $attempt['attempt_snapshot']['policy']['feedback_mode'] ?? 'after_grading' );
        $released = $this->result_released( $attempt['status'] );
        $show_points = $graded_mode && 'never' !== $feedback_mode && $released;
        return [
            'id' => (int) $attempt['id'],
            'attempt_number' => (int) $attempt['attempt_number'],
            'status' => (string) $attempt['status'],
            'submitted_at' => $this->rfc3339( $attempt['submitted_at'] ?? '' ),
            'deadline_at' => $this->rfc3339( $attempt['server_deadline_at'] ?? '' ),
            'returned_at' => $this->rfc3339( $attempt['returned_at'] ?? '' ),
            'server_now' => $this->server_now(),
            'expired' => self::attempt_expired( $attempt ),
            'learner_note' => $this->learner_note( $attempt ),
            'evaluation_mode' => $evaluation_mode,
            'points_earned' => $show_points ? (float) $attempt['points_earned'] : null,
            'points_possible' => $graded_mode ? (float) $attempt['points_possible'] : null,
            'passed' => $released ? $attempt['passed'] : null,
            'feedback_pending' => $this->feedback_pending( $attempt ),
        ];
    }

    /** Open work whose time limit or due date has passed. Every reader asks this one question. */
    public static function attempt_expired( array $attempt, int $grace_seconds = 0 ) {
        $deadline = (string) ( $attempt['server_deadline_at'] ?? '' );
        return in_array( (string) ( $attempt['status'] ?? '' ), [ 'in_progress', 'reopened' ], true )
            && '' !== $deadline && strtotime( $deadline . ' UTC' ) + $grace_seconds < time();
    }

    private function learner_note( array $attempt ) {
        return isset( $attempt['learner_note'] ) && '' !== (string) $attempt['learner_note'] ? (string) $attempt['learner_note'] : null;
    }

    private function server_now() {
        return gmdate( 'Y-m-d\TH:i:s\Z' );
    }

    private function evaluation_mode( array $attempt ) {
        $mode = (string) ( $attempt['attempt_snapshot']['assessment']['evaluation_mode'] ?? 'graded' );
        return in_array( $mode, [ 'graded', 'pass_fail' ], true ) ? $mode : 'graded';
    }

    private function deterministic_order( array $rows, $seed, $identity_key ) {
        usort( $rows, static function( $left, $right ) use ( $seed, $identity_key ) {
            return strcmp( hash( 'sha256', $seed . '|' . (string) $left[ $identity_key ] ), hash( 'sha256', $seed . '|' . (string) $right[ $identity_key ] ) );
        } );
        return $rows;
    }

    private function deadline( $started_at, $due_at, $time_limit_minutes ) {
        $deadlines = [];
        if ( $time_limit_minutes > 0 ) $deadlines[] = strtotime( $started_at . ' UTC +' . $time_limit_minutes . ' minutes' );
        if ( $due_at ) $deadlines[] = strtotime( $due_at . ' UTC' );
        $deadlines = array_filter( $deadlines );
        return $deadlines ? gmdate( 'Y-m-d H:i:s', min( $deadlines ) ) : '';
    }

    private function find_placement( array $placements, $placement_id ) { foreach ( $placements as $placement ) if ( (int) $placement['id'] === (int) $placement_id ) return $placement; return null; }
    private function snapshot_item( array $attempt, $uuid ) { foreach ( (array) ( $attempt['attempt_snapshot']['assessment']['items'] ?? [] ) as $item ) if ( hash_equals( (string) $item['item_uuid'], (string) $uuid ) ) return $item; return null; }
    /** Kept for the grading service, which asks whether a stored answer is empty. */
    public static function response_is_empty( $response ) { return IARF_LMS_Assessment_Scoring::response_is_empty( $response ); }
    private function rfc3339( $value ) { if ( ! $value ) return null; $timestamp = strtotime( (string) $value . ( preg_match( '/(?:Z|[+-]\d\d:\d\d)$/', (string) $value ) ? '' : ' UTC' ) ); return $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) : null; }
}
