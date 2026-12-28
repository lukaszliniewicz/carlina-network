<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/services/class-added-participants.php';
require_once __DIR__ . '/class-assessment-deadlines.php';

/** Private grading queue, draft grading, return, reopen, and void workflows. */
final class IARF_LMS_Assessment_Grading_Service {
    private $attempts;
    private $learning;
    private $artifacts;
    private $deadlines;

    public function __construct( $attempts = null, $learning = null, $artifacts = null ) {
        $this->attempts = $attempts ?: new IARF_LMS_Assessment_Attempt_Repository();
        $this->learning = $learning ?: new IARF_LMS_Learning_Repository();
        $this->artifacts = $artifacts ?: new IARF_LMS_Assessment_Artifact_Repository();
        $this->deadlines = new IARF_LMS_Assessment_Deadlines( $this->attempts );
    }

    public function queue( $course_id, array $params, $actor_user_id ) {
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $limit = max( 1, min( 100, absint( $params['per_page'] ?? 30 ) ) );
        $cursor = absint( $params['cursor'] ?? 0 );
        $rows = $this->attempts->grading_queue( $course_id, $params, $limit + 1, $cursor );
        $has_more = count( $rows ) > $limit;
        if ( $has_more ) array_pop( $rows );
        $can_view_identity = IARF_LMS_Access_Policy::can_view_participant_identity( $course, $actor_user_id );
        $addresses = new IARF_LMS_Added_Participants( (int) $course_id, (int) $actor_user_id );
        foreach ( $rows as &$row ) {
            $row['user_email'] = $addresses->address( (int) $row['user_id'], (string) $row['user_email'] );
            if ( ! $can_view_identity ) {
                $row['display_name'] = 'Participant ' . substr( hash_hmac( 'sha256', (string) $row['user_id'], wp_salt( 'auth' ) ), 0, 8 );
                unset( $row['user_email'], $row['user_id'] );
            }
            unset( $row['attempt_snapshot'], $row['idempotency_key'] );
        }
        unset( $row );
        return [
            'items' => $rows,
            'next_cursor' => $has_more && $rows ? (string) end( $rows )['id'] : null,
        ];
    }

    public function attempt( $course_id, $attempt_id, $actor_user_id ) {
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $attempt = $this->attempts->get( $course_id, $attempt_id );
        if ( ! $attempt ) return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
        $attempt = $this->deadlines->refresh( $attempt, true );
        if ( IARF_LMS_Assessment_Attempt_Service::attempt_expired( $attempt, IARF_LMS_Assessment_Attempt_Service::SAVE_GRACE_SECONDS ) ) {
            $this->closer()->close_expired( $course_id, $attempt_id );
            $attempt = $this->attempts->get( $course_id, $attempt_id );
        }
        $attempt['responses'] = array_map( [ $this, 'teacher_response' ], $this->attempts->responses( $attempt_id ) );
        $attempt['rubric_scores'] = $this->attempts->rubric_scores( $attempt_id );
        $attempt['deadline_at'] = $this->rfc3339( $attempt['server_deadline_at'] ?? '' );
        $attempt['server_now'] = gmdate( 'Y-m-d\TH:i:s\Z' );
        $attempt['expired'] = IARF_LMS_Assessment_Attempt_Service::attempt_expired( $attempt );
        $attempt['artifacts'] = array_map( function( $artifact ) use ( $actor_user_id ) {
            $object = class_exists( 'IARF_Media_Registry' ) ? IARF_Media_Registry::get_object( (int) $artifact['media_object_id'] ) : null;
            return [
                'id' => (int) $artifact['id'],
                'item_uuid' => (string) $artifact['item_uuid'],
                'filename' => (string) $artifact['original_filename'],
                'mime' => (string) $artifact['detected_mime'],
                'bytes' => (int) $artifact['byte_size'],
                'scan_status' => (string) $artifact['scan_status'],
                'uploaded_at' => $this->rfc3339( $artifact['uploaded_at'] ?? '' ),
                'download_url' => $object && class_exists( 'IARF_Media_Delivery_Service' )
                    ? IARF_Media_Delivery_Service::download_url_for( $object, absint( $actor_user_id ) )
                    : '',
            ];
        }, $this->artifacts->list_for_attempt( $attempt_id ) );
        $show_identity = IARF_LMS_Access_Policy::can_view_participant_identity( $course, $actor_user_id );
        $attempt['participant'] = $this->participant_projection( (int) $attempt['user_id'], $show_identity, new IARF_LMS_Added_Participants( (int) $course_id, (int) $actor_user_id ) );
        if ( ! $show_identity ) unset( $attempt['user_id'], $attempt['enrollment_id'] );
        unset( $attempt['idempotency_key'] );
        return $attempt;
    }

    /** The attempt service, on this service's repositories, closes attempts whose time has run out. */
    private function closer() {
        return new IARF_LMS_Assessment_Attempt_Service( $this->attempts, null, $this->learning, $this->artifacts );
    }

    public function save_draft( $course_id, $attempt_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $expected_revision = absint( $params['expected_attempt_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'attempt_revision_required', 'expected_attempt_revision is required.', [ 'status' => 400 ] );
        $grades = (array) ( $params['responses'] ?? [] );
        if ( count( $grades ) > 200 ) return new WP_Error( 'too_many_grades', 'A grading update may contain at most 200 response grades.', [ 'status' => 400 ] );
        $rubric_payload_supplied = array_key_exists( 'rubric_scores', $params );
        $rubric_scores = (array) ( $params['rubric_scores'] ?? [] );

        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) throw new RuntimeException( 'Could not start the grading transaction.' );
            $attempt = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $attempt ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
            }
            if ( (int) $attempt['attempt_revision'] !== $expected_revision || ! in_array( $attempt['status'], [ 'submitted', 'needs_grading', 'graded' ], true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'attempt_revision_conflict', 'The attempt changed or is not in a gradable state.', [ 'status' => 409, 'current_revision' => (int) $attempt['attempt_revision'], 'status_value' => $attempt['status'] ] );
            }
            $pass_fail = 'pass_fail' === $this->evaluation_mode( $attempt );
            if ( $pass_fail && $rubric_scores ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'pass_fail_rubric_not_supported', 'Simple pass/fail review does not accept rubric scores.', [ 'status' => 400 ] );
            }
            $items = $this->items_by_uuid( $attempt );
            $responses = $this->attempts->responses( $attempt_id );
            $responses_by_uuid = [];
            foreach ( $responses as $response ) $responses_by_uuid[ (string) $response['item_uuid'] ] = $response;
            foreach ( $grades as $index => $grade ) {
                if ( ! is_array( $grade ) ) continue;
                $uuid = (string) ( $grade['item_uuid'] ?? '' );
                if ( ! isset( $items[ $uuid ], $responses_by_uuid[ $uuid ] ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'grade_item_not_found', "Grade {$index} does not identify a delivered response.", [ 'status' => 400 ] );
                }
                $feedback = (string) ( $grade['feedback'] ?? '' );
                if ( 1 !== preg_match( '//u', $feedback ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'assessment_feedback_encoding', 'The feedback must be plain UTF-8 text.', [ 'status' => 400, 'item_uuid' => $uuid ] );
                }
                $manual_item = $this->is_manual_item( $items[ $uuid ] );
                // A grade without points keeps the answer's mark. A cleared mark on a written or file
                // answer returns it to ungraded. Feedback is written only when the grade carries it.
                $raw_points = $grade['manual_points'] ?? null;
                if ( null === $raw_points || '' === $raw_points ) {
                    $changes = [];
                    if ( array_key_exists( 'feedback', $grade ) ) $changes['grader_feedback'] = $feedback;
                    if ( $manual_item && array_key_exists( 'manual_points', $grade ) ) {
                        $changes += [ 'manual_points' => 0.0, 'grading_status' => 'ungraded', 'graded_by' => absint( $actor_user_id ) ];
                    }
                    if ( $changes && ! $this->attempts->update_response_grade( (int) $responses_by_uuid[ $uuid ]['id'], $changes ) ) throw new RuntimeException( 'Could not save a response grade.' );
                    continue;
                }
                if ( ! is_numeric( $raw_points ) || ! is_finite( (float) $raw_points ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'invalid_grade_points', 'Manual points must be a finite number.', [ 'status' => 400, 'item_uuid' => $uuid ] );
                }
                $points = (float) $raw_points;
                if ( $pass_fail && abs( $points ) >= 0.00005 ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'pass_fail_points_not_supported', 'Simple pass/fail review does not accept manual points.', [ 'status' => 400, 'item_uuid' => $uuid ] );
                }
                if ( ! $pass_fail && ( $points < 0 || $points > (float) $items[ $uuid ]['points'] || ( ! $manual_item && abs( $points ) >= 0.00005 ) ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'invalid_grade_points', $manual_item ? 'Manual points must be within the item point range.' : 'Automatically scored items cannot receive additive manual points.', [ 'status' => 400, 'item_uuid' => $uuid ] );
                }
                if ( ! $this->attempts->update_response_grade( (int) $responses_by_uuid[ $uuid ]['id'], [
                    'manual_points' => $points,
                    'grading_status' => $manual_item ? 'draft' : (string) $responses_by_uuid[ $uuid ]['grading_status'],
                    'grader_feedback' => $feedback,
                    'graded_by' => absint( $actor_user_id ),
                ] ) ) throw new RuntimeException( 'Could not save a response grade.' );
            }
            if ( $rubric_payload_supplied && ! $pass_fail ) {
                $rubric = $this->replace_rubric_scores( $attempt, $responses_by_uuid, $rubric_scores, $actor_user_id );
                if ( is_wp_error( $rubric ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $rubric;
                }
            }
            if ( ! $pass_fail ) {
                $rubric_totals = $this->rubric_totals( $this->attempts->rubric_scores( $attempt_id ) );
                foreach ( $this->rubric_by_item( $attempt ) as $uuid => $_criteria ) {
                    $points = (float) ( $rubric_totals[ $uuid ] ?? 0 );
                    if ( ! isset( $items[ $uuid ] ) || $points > (float) $items[ $uuid ]['points'] + 0.00005 ) throw new RuntimeException( 'The saved rubric total is invalid.' );
                    if ( ! isset( $responses_by_uuid[ $uuid ] ) ) {
                        if ( $points > 0 ) throw new RuntimeException( 'Rubric points cannot target a missing response.' );
                        continue;
                    }
                    // Only criteria mark an item. An item without any stays ungraded, and one whose
                    // last criterion was removed in this save goes back to ungraded.
                    $current = $this->attempts->response_for_item( $attempt_id, $uuid ) ?? $responses_by_uuid[ $uuid ];
                    if ( isset( $rubric_totals[ $uuid ] ) ) {
                        if ( ! $this->attempts->update_response_grade( (int) $current['id'], [
                            'manual_points' => $points,
                            'grading_status' => 'draft',
                            'graded_by' => absint( $actor_user_id ),
                        ] ) ) throw new RuntimeException( 'Could not apply rubric points to the response.' );
                    } elseif ( $rubric_payload_supplied && 'draft' === (string) $current['grading_status'] ) {
                        if ( ! $this->attempts->update_response_grade( (int) $current['id'], [
                            'manual_points' => 0.0,
                            'grading_status' => 'ungraded',
                            'graded_by' => absint( $actor_user_id ),
                        ] ) ) throw new RuntimeException( 'Could not apply rubric points to the response.' );
                    }
                }
            }
            $responses = $this->attempts->responses( $attempt_id );
            $earned = array_sum( array_map( static function( $response ) { return (float) $response['auto_points'] + (float) $response['manual_points']; }, $responses ) );
            $possible = (float) $attempt['points_possible'];
            if ( $earned > $possible + 0.00005 ) throw new RuntimeException( 'The aggregate draft grade exceeds the delivered points possible.' );
            if ( ! $this->attempts->update_attempt( $attempt_id, [
                'status' => 'needs_grading',
                'graded_at' => null,
                'returned_at' => null,
                'grader_user_id' => absint( $actor_user_id ),
                'points_earned' => $earned,
                'passed' => null,
            ], $expected_revision ) ) throw new RuntimeException( 'Could not save the aggregate grade.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the grade.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_grade_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( 'assessment_grade_draft_saved', $course_id, 'assessment_attempt', $attempt_id, [ 'attempt_revision' => $expected_revision + 1 ], (string) ( $params['reason'] ?? '' ), [], [], $actor_user_id );
        $this->recompute_learning_state( $course_id, (int) $attempt['user_id'] );
        return $this->attempt( $course_id, $attempt_id, $actor_user_id );
    }

    public function finalize( $course_id, $attempt_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $expected_revision = absint( $params['expected_attempt_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'attempt_revision_required', 'expected_attempt_revision is required.', [ 'status' => 400 ] );

        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) throw new RuntimeException( 'Could not start the grading transaction.' );
            $attempt = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $attempt ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
            }
            if ( (int) $attempt['attempt_revision'] !== $expected_revision || ! in_array( $attempt['status'], [ 'submitted', 'needs_grading', 'graded' ], true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'attempt_revision_conflict', 'The attempt changed or is not ready to finalize.', [ 'status' => 409, 'current_revision' => (int) $attempt['attempt_revision'], 'status_value' => $attempt['status'] ] );
            }
            $pass_fail = 'pass_fail' === $this->evaluation_mode( $attempt );
            $items = $this->items_by_uuid( $attempt );
            $responses = $this->attempts->responses( $attempt_id );
            $responses_by_uuid = [];
            foreach ( $responses as $response ) $responses_by_uuid[ (string) $response['item_uuid'] ] = $response;
            $rubric_by_item = $this->rubric_by_item( $attempt );
            $rubric_scores = [];
            foreach ( $this->attempts->rubric_scores( $attempt_id ) as $score ) $rubric_scores[ (string) $score['criterion_uuid'] ] = $score;
            $has_manual_items = (bool) array_filter( $items, [ $this, 'is_manual_item' ] );
            $manual_pass_decision = null;
            if ( $pass_fail && $has_manual_items ) {
                $manual_pass_decision = $this->pass_decision( $params );
                if ( is_wp_error( $manual_pass_decision ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $manual_pass_decision;
                }
            }

            $unmarked = [];
            foreach ( $items as $uuid => $item ) {
                if ( ! $this->is_manual_item( $item ) ) continue;
                $response = $responses_by_uuid[ $uuid ] ?? null;
                if ( ! $response ) {
                    if ( ! empty( $item['settings']['required'] ) ) $unmarked[] = $uuid;
                    continue;
                }
                if ( IARF_LMS_Assessment_Attempt_Service::response_is_empty( $response['response'] ) ) {
                    // An empty answer has nothing to mark: it scores zero in either mode.
                    if ( ! $this->attempts->update_response_grade( (int) $response['id'], [
                        'manual_points' => 0,
                        'grading_status' => 'graded',
                        'graded_by' => absint( $actor_user_id ),
                    ] ) ) throw new RuntimeException( 'Could not finalize an empty response.' );
                    continue;
                }
                if ( $pass_fail ) {
                    if ( ! $this->attempts->update_response_grade( (int) $response['id'], [
                        'manual_points' => 0,
                        'grading_status' => 'graded',
                        'graded_by' => absint( $actor_user_id ),
                    ] ) ) throw new RuntimeException( 'Could not finalize a pass/fail response review.' );
                    continue;
                }
                $manual_points = (float) $response['manual_points'];
                if ( ! empty( $rubric_by_item[ $uuid ] ) ) {
                    $manual_points = 0.0;
                    foreach ( $rubric_by_item[ $uuid ] as $criterion ) {
                        $criterion_uuid = (string) $criterion['criterion_uuid'];
                        if ( ! isset( $rubric_scores[ $criterion_uuid ] ) ) {
                            $unmarked[] = $uuid;
                            continue 2;
                        }
                        $manual_points += (float) $rubric_scores[ $criterion_uuid ]['points'];
                    }
                } elseif ( ! in_array( (string) $response['grading_status'], [ 'draft', 'graded' ], true ) ) {
                    $unmarked[] = $uuid;
                    continue;
                }
                if ( $manual_points < 0 || $manual_points > (float) $item['points'] + 0.00005 ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'invalid_grade_points', 'Final points are outside the delivered item range.', [ 'status' => 409, 'item_uuid' => $uuid ] );
                }
                if ( ! $this->attempts->update_response_grade( (int) $response['id'], [
                    'manual_points' => $manual_points,
                    'grading_status' => 'graded',
                    'graded_by' => absint( $actor_user_id ),
                ] ) ) throw new RuntimeException( 'Could not finalize a response grade.' );
            }

            if ( $unmarked ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'grades_missing', 'Enter points for every submitted written or file response before finalizing.', [ 'status' => 400, 'params' => [ 'items' => $unmarked ] ] );
            }

            $responses = $this->attempts->responses( $attempt_id );
            $earned = array_sum( array_map( static function( $response ) { return (float) $response['auto_points'] + (float) $response['manual_points']; }, $responses ) );
            $possible = (float) $attempt['points_possible'];
            if ( $earned > $possible + 0.00005 ) throw new RuntimeException( 'The final grade exceeds the delivered points possible.' );
            $passing = (float) ( $attempt['attempt_snapshot']['policy']['passing_percent'] ?? 70 );
            $passed = $pass_fail && $has_manual_items
                ? (bool) $manual_pass_decision
                : IARF_LMS_Assessment_Scoring::passed( (float) $earned, $possible, $passing );
            if ( ! $this->attempts->update_attempt( $attempt_id, [
                'status' => 'graded',
                'graded_at' => current_time( 'mysql', true ),
                'returned_at' => null,
                'grader_user_id' => absint( $actor_user_id ),
                'points_earned' => $earned,
                'passed' => $passed ? '1' : '0',
            ], $expected_revision ) ) throw new RuntimeException( 'Could not finalize the aggregate grade.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the final grade.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_grade_finalize_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( 'assessment_grade_finalized', $course_id, 'assessment_attempt', $attempt_id, [
            'attempt_revision' => $expected_revision + 1,
            'evaluation_mode' => $pass_fail ? 'pass_fail' : 'graded',
            'passed' => (bool) $passed,
        ], (string) ( $params['reason'] ?? '' ), [], [], $actor_user_id );
        $this->recompute_learning_state( $course_id, (int) $attempt['user_id'] );
        /** A learner's result was finalised, returned or reopened; the change is stored. */
        do_action( 'iarf_lms_assessment_result_changed', (int) $course_id, (int) $attempt_id );
        return $this->attempt( $course_id, $attempt_id, $actor_user_id );
    }

    public function return_attempt( $course_id, $attempt_id, array $params, $actor_user_id ) {
        return $this->transition( $course_id, $attempt_id, $params, $actor_user_id, [ 'graded', 'auto_graded' ], 'returned', 'assessment_grade_returned' );
    }

    public function reopen( $course_id, $attempt_id, array $params, $actor_user_id ) {
        return $this->transition( $course_id, $attempt_id, $params, $actor_user_id, [ 'submitted', 'needs_grading', 'returned', 'graded', 'auto_graded' ], 'reopened', 'assessment_attempt_reopened' );
    }

    public function void( $course_id, $attempt_id, array $params, $actor_user_id ) {
        $reason = sanitize_text_field( (string) ( $params['reason'] ?? '' ) );
        if ( strlen( $reason ) < 3 ) return new WP_Error( 'void_reason_required', 'Give a reason for voiding this attempt.', [ 'status' => 400 ] );
        return $this->transition( $course_id, $attempt_id, $params, $actor_user_id, [ 'in_progress', 'submitted', 'auto_graded', 'needs_grading', 'graded', 'returned', 'reopened' ], 'voided', 'assessment_attempt_voided' );
    }

    private function transition( $course_id, $attempt_id, array $params, $actor_user_id, array $from, $to, $event_type ) {
        global $wpdb;
        $course = $this->authorized_course( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $expected_revision = absint( $params['expected_attempt_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'attempt_revision_required', 'expected_attempt_revision is required.', [ 'status' => 400 ] );
        $deadline = null;
        if ( 'reopened' === $to ) {
            $deadline = $this->reopened_deadline( $params );
            if ( is_wp_error( $deadline ) ) return $deadline;
        }
        $learner_note = null;
        if ( 'returned' === $to || 'reopened' === $to ) {
            $learner_note = $this->learner_note_value( $params );
            if ( is_wp_error( $learner_note ) ) return $learner_note;
        }
        try {
            if ( false === $wpdb->query( 'START TRANSACTION' ) ) throw new RuntimeException( 'Could not start the grading transaction.' );
            $attempt = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $attempt ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
            }
            if ( (int) $attempt['attempt_revision'] !== $expected_revision || ! in_array( $attempt['status'], $from, true ) ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'attempt_revision_conflict', 'The attempt changed or cannot make this transition.', [ 'status' => 409, 'current_revision' => (int) $attempt['attempt_revision'], 'status_value' => $attempt['status'] ] );
            }
            $changes = [ 'status' => $to ];
            if ( 'returned' === $to ) $changes['returned_at'] = current_time( 'mysql', true );
            if ( 'returned' === $to || 'reopened' === $to ) {
                // The column is added after an update, by `wp iarf-lms learner-note-schema apply --yes`.
                if ( array_key_exists( 'learner_note', $attempt ) ) {
                    $changes['learner_note'] = $learner_note;
                } elseif ( null !== $learner_note ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'learner_note_unavailable', __( 'A note for the participant cannot be stored until the update of the courses is finished. Try again in a few minutes, or send it without a note.', 'iarf-network' ), [ 'status' => 503 ] );
                }
            }
            if ( 'reopened' === $to ) {
                $changes['returned_at'] = null;
                $changes['graded_at'] = null;
                $changes['passed'] = null;
                $changes['server_deadline_at'] = $deadline;
            }
            if ( ! $this->attempts->update_attempt( $attempt_id, $changes, $expected_revision ) ) throw new RuntimeException( 'Could not transition the attempt.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the attempt transition.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_attempt_transition_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( $event_type, $course_id, 'assessment_attempt', $attempt_id, [ 'from' => $attempt['status'], 'to' => $to ], (string) ( $params['reason'] ?? '' ), $attempt, [], $actor_user_id );
        $this->recompute_learning_state( $course_id, (int) $attempt['user_id'] );
        if ( 'voided' !== $to ) do_action( 'iarf_lms_assessment_result_changed', (int) $course_id, (int) $attempt_id );
        return $this->attempt( $course_id, $attempt_id, $actor_user_id );
    }

    /**
     * The note the learner sees with a return or a reopening: null when none is
     * given, otherwise the text as typed after a UTF-8 and length check.
     */
    private function learner_note_value( array $params ) {
        $text = is_string( $params['learner_note'] ?? null ) ? $params['learner_note'] : '';
        if ( '' === trim( $text ) ) return null;
        if ( 1 !== preg_match( '//u', $text ) ) return new WP_Error( 'assessment_feedback_encoding', 'The feedback must be plain UTF-8 text.', [ 'status' => 400 ] );
        if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text ) ) > 4000 ) return new WP_Error( 'assessment_note_too_long', 'The note is too long.', [ 'status' => 400 ] );
        return $text;
    }

    /** The deadline a reopened attempt gets: the one the grader sets, or none. */
    private function reopened_deadline( array $params ) {
        $value = $params['deadline_at'] ?? null;
        if ( null === $value || '' === $value ) return null;
        $timestamp = is_string( $value ) ? strtotime( $value ) : false;
        if ( ! $timestamp || $timestamp <= time() ) return new WP_Error( 'deadline_at_invalid', 'The new deadline must be a later date and time.', [ 'status' => 400 ] );
        return gmdate( 'Y-m-d H:i:s', $timestamp );
    }

    private function replace_rubric_scores( array $attempt, array $responses_by_uuid, array $scores, $actor_user_id ) {
        global $wpdb;
        if ( count( $scores ) > 500 ) return new WP_Error( 'too_many_rubric_scores', 'A grading update may contain at most 500 rubric scores.', [ 'status' => 400 ] );
        $rubric = [];
        foreach ( (array) ( $attempt['attempt_snapshot']['rubric'] ?? [] ) as $criterion ) {
            $rubric[ (string) $criterion['criterion_uuid'] ] = $criterion;
        }
        $normalized = [];
        foreach ( $scores as $index => $score ) {
            if ( ! is_array( $score ) ) continue;
            $criterion_uuid = (string) ( $score['criterion_uuid'] ?? '' );
            $item_uuid = (string) ( $score['item_uuid'] ?? '' );
            if ( ! isset( $rubric[ $criterion_uuid ] ) ) return new WP_Error( 'rubric_criterion_not_found', 'A rubric score references an unknown criterion.', [ 'status' => 400 ] );
            if ( isset( $normalized[ $criterion_uuid ] ) ) return new WP_Error( 'duplicate_rubric_score', 'A rubric criterion may be scored only once.', [ 'status' => 400, 'criterion_uuid' => $criterion_uuid ] );
            $target_item_uuid = (string) ( $rubric[ $criterion_uuid ]['item_uuid'] ?? '' );
            if ( ! $target_item_uuid || ! hash_equals( $target_item_uuid, $item_uuid ) || ! isset( $responses_by_uuid[ $item_uuid ] ) ) return new WP_Error( 'rubric_item_mismatch', 'A rubric score must target its delivered response.', [ 'status' => 400, 'criterion_uuid' => $criterion_uuid ] );
            $levels = [];
            foreach ( (array) ( $rubric[ $criterion_uuid ]['levels'] ?? [] ) as $level ) $levels[ (string) ( $level['level_uuid'] ?? '' ) ] = $level;
            $level_uuid = (string) ( $score['level_uuid'] ?? '' );
            if ( $levels && ! isset( $levels[ $level_uuid ] ) ) return new WP_Error( 'rubric_level_not_found', 'Select one of the delivered rubric levels.', [ 'status' => 400, 'criterion_uuid' => $criterion_uuid ] );
            $raw_points = $levels ? $levels[ $level_uuid ]['points'] : ( $score['points'] ?? 0 );
            if ( ! is_numeric( $raw_points ) ) return new WP_Error( 'invalid_rubric_points', 'Rubric points must be a finite number.', [ 'status' => 400 ] );
            $points = (float) $raw_points;
            if ( ! is_finite( $points ) || $points < 0 || $points > (float) ( $rubric[ $criterion_uuid ]['points'] ?? 0 ) ) return new WP_Error( 'invalid_rubric_points', 'Rubric points are outside the criterion range.', [ 'status' => 400 ] );
            $feedback = (string) ( $score['feedback'] ?? '' );
            if ( 1 !== preg_match( '//u', $feedback ) ) return new WP_Error( 'assessment_feedback_encoding', 'The feedback must be plain UTF-8 text.', [ 'status' => 400, 'criterion_uuid' => $criterion_uuid ] );
            $normalized[ $criterion_uuid ] = [
                'item_uuid' => $item_uuid,
                'level_uuid' => $level_uuid,
                'points' => $points,
                'feedback' => $feedback,
            ];
        }
        if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_assessment_rubric_scores', [ 'attempt_id' => (int) $attempt['id'] ], [ '%d' ] ) ) {
            return new WP_Error( 'rubric_score_save_failed', 'Could not replace the rubric draft.', [ 'status' => 500 ] );
        }
        foreach ( $normalized as $criterion_uuid => $score ) {
            if ( false === $wpdb->query( $wpdb->prepare(
                "INSERT INTO {$wpdb->prefix}iarf_lms_assessment_rubric_scores
                    (attempt_id,item_uuid,criterion_uuid,level_uuid,points,feedback,grader_user_id,graded_at)
                 VALUES (%d,%s,%s,%s,%f,%s,%d,UTC_TIMESTAMP())",
                (int) $attempt['id'], $score['item_uuid'], $criterion_uuid, $score['level_uuid'], $score['points'], $score['feedback'], absint( $actor_user_id )
            ) ) ) return new WP_Error( 'rubric_score_save_failed', 'Could not save a rubric score.', [ 'status' => 500 ] );
        }
        return true;
    }

    private function items_by_uuid( array $attempt ) {
        $items = [];
        foreach ( (array) ( $attempt['attempt_snapshot']['assessment']['items'] ?? [] ) as $item ) $items[ (string) $item['item_uuid'] ] = $item;
        return $items;
    }

    private function rubric_by_item( array $attempt ) {
        $rubric = [];
        foreach ( (array) ( $attempt['attempt_snapshot']['rubric'] ?? [] ) as $criterion ) {
            $item_uuid = (string) ( $criterion['item_uuid'] ?? '' );
            if ( $item_uuid ) $rubric[ $item_uuid ][] = $criterion;
        }
        return $rubric;
    }

    private function rubric_totals( array $scores ) {
        $totals = [];
        foreach ( $scores as $score ) {
            $item_uuid = (string) $score['item_uuid'];
            $totals[ $item_uuid ] = (float) ( $totals[ $item_uuid ] ?? 0 ) + (float) $score['points'];
        }
        return $totals;
    }

    private function is_manual_item( array $item ) {
        return in_array( (string) ( $item['item_type'] ?? '' ), [ 'short_answer', 'long_answer', 'file_submission' ], true );
    }

    private function evaluation_mode( array $attempt ) {
        $mode = (string) ( $attempt['attempt_snapshot']['assessment']['evaluation_mode'] ?? 'graded' );
        return in_array( $mode, [ 'graded', 'pass_fail' ], true ) ? $mode : 'graded';
    }

    private function pass_decision( array $params ) {
        if ( ! array_key_exists( 'pass_decision', $params ) ) {
            return new WP_Error( 'pass_decision_required', 'Choose Pass or Not passed before finalizing this review.', [ 'status' => 400 ] );
        }
        $value = $params['pass_decision'];
        if ( is_bool( $value ) ) return $value;
        if ( in_array( $value, [ 0, '0' ], true ) ) return false;
        if ( in_array( $value, [ 1, '1' ], true ) ) return true;
        return new WP_Error( 'invalid_pass_decision', 'The pass/fail decision must be a boolean.', [ 'status' => 400 ] );
    }

    private function recompute_learning_state( $course_id, $user_id ) {
        $enrollment = $this->learning->enrollment( $course_id, $user_id );
        if ( $enrollment ) $this->learning->recompute_evidence_rollup( $enrollment );
        $this->learning->recompute_daily_rollup( $course_id, gmdate( 'Y-m-d' ) );
        do_action( 'iarf_lms_learning_evidence_changed', (int) $course_id, (int) $user_id, true );
    }

    private function authorized_course( $course_id, $actor_user_id ) {
        $course = IARF_LMS_Access_Policy::course( absint( $course_id ) );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_grade_assessments( $course, absint( $actor_user_id ) ) ) return new WP_Error( 'grading_forbidden', 'You cannot grade work for this item.', [ 'status' => 403 ] );
        return $course;
    }

    private function participant_projection( $user_id, $show_identity, IARF_LMS_Added_Participants $addresses ) {
        if ( ! $show_identity ) return [ 'id' => null, 'display_name' => 'Participant ' . substr( hash_hmac( 'sha256', (string) $user_id, wp_salt( 'auth' ) ), 0, 8 ) ];
        $user = get_userdata( $user_id );
        return $user ? [ 'id' => (int) $user->ID, 'display_name' => (string) $user->display_name, 'email' => $addresses->address( (int) $user->ID, (string) $user->user_email ), 'avatar_url' => get_avatar_url( $user->ID ) ] : [ 'id' => (int) $user_id, 'display_name' => 'Deleted participant' ];
    }

    /** A response as the grader sees it: its points and graded flag count only once somebody has marked it. */
    private function teacher_response( array $response ) {
        $graded = in_array( (string) $response['grading_status'], [ 'auto_graded', 'draft', 'graded' ], true );
        $response['graded'] = $graded;
        $response['points'] = $graded ? (float) $response['auto_points'] + (float) $response['manual_points'] : null;
        return $response;
    }

    private function rfc3339( $value ) {
        if ( ! $value ) return null;
        $timestamp = strtotime( (string) $value . ( preg_match( '/(?:Z|[+-]\d\d:\d\d)$/', (string) $value ) ? '' : ' UTC' ) );
        return $timestamp ? gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) : null;
    }
}
