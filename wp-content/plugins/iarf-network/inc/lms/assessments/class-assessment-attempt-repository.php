<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Prepared persistence operations for attempts, responses, and grading queues. */
final class IARF_LMS_Assessment_Attempt_Repository {
    /** Statuses a grader's queue lists. In progress is listed so a grader can see work still being done. */
    public const GRADING_QUEUE_STATUSES = [ 'in_progress', 'submitted', 'needs_grading', 'auto_graded', 'graded', 'returned', 'reopened' ];

    /** Response columns update_response_grade() may write. */
    private const GRADE_COLUMNS = [ 'auto_points', 'manual_points', 'grading_status', 'grader_feedback', 'graded_by' ];

    /** Attempt columns update_attempt() may write. */
    public const UPDATABLE_COLUMNS = [ 'status', 'submitted_at', 'graded_at', 'returned_at', 'grader_user_id', 'points_earned', 'points_possible', 'passed', 'server_deadline_at', 'learner_note' ];

    public function find_by_idempotency_key( $key ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts WHERE idempotency_key=%s",
            (string) $key
        ), ARRAY_A );
        return $row ? $this->normalize_attempt( $row ) : null;
    }

    public function get( $course_id, $attempt_id, $for_update = false ) {
        global $wpdb;
        $lock = $for_update ? ' FOR UPDATE' : '';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts WHERE id=%d AND course_id=%d{$lock}",
            absint( $attempt_id ), absint( $course_id )
        ), ARRAY_A );
        return $row ? $this->normalize_attempt( $row ) : null;
    }

    public function create( array $record ) {
        global $wpdb;
        $record += array( 'started_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
        $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_assessment_attempts', $record );
        return false === $saved ? 0 : (int) $wpdb->insert_id;
    }

    public function attempt_count( $placement_id, $user_id ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE assessment_placement_id=%d AND user_id=%d AND status<>'voided'",
            absint( $placement_id ), absint( $user_id )
        ) );
    }

    /** One past the highest attempt number, voided attempts included: the unique key does not allow a number twice. */
    public function next_attempt_number( $placement_id, $user_id ) {
        global $wpdb;
        return 1 + (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(MAX(attempt_number),0) FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE assessment_placement_id=%d AND user_id=%d",
            absint( $placement_id ), absint( $user_id )
        ) );
    }

    public function active_for_placement( $placement_id, $user_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE assessment_placement_id=%d AND user_id=%d AND status IN ('in_progress','reopened')
             ORDER BY attempt_number DESC LIMIT 1",
            absint( $placement_id ), absint( $user_id )
        ), ARRAY_A );
        return $row ? $this->normalize_attempt( $row ) : null;
    }

    /** Open attempts whose time ran out before $now_utc (a UTC MySQL datetime), oldest first. */
    public function expired_open( $now_utc, $limit ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE status IN ('in_progress','reopened') AND server_deadline_at IS NOT NULL AND server_deadline_at < %s
             ORDER BY id ASC LIMIT %d",
            (string) $now_utc, max( 1, min( 500, (int) $limit ) )
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_attempt' ], (array) $rows );
    }

    /**
     * Attempts in progress of a course that have a deadline, for a publication to move.
     * Null when the read fails: wpdb then returns an empty list, which would read as none.
     */
    public function in_progress_with_deadline( $course_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE course_id=%d AND status='in_progress' AND server_deadline_at IS NOT NULL",
            absint( $course_id )
        ), ARRAY_A );
        if ( '' !== $wpdb->last_error ) return null;
        return array_map( [ $this, 'normalize_attempt' ], (array) $rows );
    }

    /**
     * Moves the deadline of an attempt in progress that still holds $from; null
     * clears it. The attempt revision stays as it is, so the learner's open page
     * does not conflict. False when the attempt has moved on in the meantime.
     */
    public function move_deadline( $attempt_id, $from, $to ) {
        global $wpdb;
        return 1 === $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessment_attempts SET server_deadline_at=NULLIF(%s,''),updated_at=%s
             WHERE id=%d AND status='in_progress' AND server_deadline_at=%s",
            (string) $to, gmdate( 'Y-m-d H:i:s' ), absint( $attempt_id ), (string) $from
        ) );
    }

    /** The learner's attempts in the course, or null when the read failed: a failed read is not a learner with none. */
    public function list_for_learner( $course_id, $user_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE course_id=%d AND user_id=%d ORDER BY assessment_placement_id ASC,attempt_number DESC,id DESC",
            absint( $course_id ), absint( $user_id )
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) return null;
        return array_map( [ $this, 'normalize_attempt' ], (array) $rows );
    }

    /**
     * The attempts waiting for a grade in each course: submitted or needing grading, of anybody, with the joins of
     * grading_queue(), so work of a deleted account counts nowhere. A course with none is absent from the answer.
     * Null when the read failed.
     *
     * @param int[] $course_ids
     * @return array<int,array{waiting:int,oldest_submitted_at:?string}>|null
     */
    public function waiting_for_grading( array $course_ids ) {
        global $wpdb;
        $course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
        if ( ! $course_ids ) return [];
        $placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT t.course_id, COUNT(*) AS waiting, MIN(t.submitted_at) AS oldest_submitted_at
             FROM {$wpdb->prefix}iarf_lms_assessment_attempts t
             INNER JOIN {$wpdb->prefix}iarf_lms_assessments a ON a.id=t.assessment_id
             INNER JOIN {$wpdb->users} u ON u.ID=t.user_id
             WHERE t.course_id IN ({$placeholders}) AND t.status IN ('submitted','needs_grading')
             GROUP BY t.course_id",
            ...$course_ids
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) return null;
        $waiting = [];
        foreach ( (array) $rows as $row ) {
            $oldest = (string) ( $row['oldest_submitted_at'] ?? '' );
            $waiting[ (int) $row['course_id'] ] = [
                'waiting' => (int) $row['waiting'],
                'oldest_submitted_at' => '' !== $oldest ? $oldest : null,
            ];
        }
        return $waiting;
    }

    public function responses( $attempt_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_responses WHERE attempt_id=%d ORDER BY id ASC",
            absint( $attempt_id )
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_response' ], (array) $rows );
    }

    public function rubric_scores( $attempt_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_rubric_scores WHERE attempt_id=%d ORDER BY id ASC",
            absint( $attempt_id )
        ), ARRAY_A );
        return array_map( static function( $row ) {
            foreach ( [ 'id', 'attempt_id', 'grader_user_id' ] as $key ) $row[ $key ] = (int) $row[ $key ];
            $row['points'] = (float) $row['points'];
            return $row;
        }, (array) $rows );
    }

    public function response_for_item( $attempt_id, $item_uuid ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_responses WHERE attempt_id=%d AND item_uuid=%s",
            absint( $attempt_id ), (string) $item_uuid
        ), ARRAY_A );
        return $row ? $this->normalize_response( $row ) : null;
    }

    /** The stored answer to a question, made empty when there is none. $empty is the shape of an empty answer to that kind of question. */
    public function ensure_response( $attempt_id, $item_uuid, array $empty = [ 'artifact_ids' => [] ] ) {
        global $wpdb;
        $empty = wp_json_encode( $empty );
        $saved = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}iarf_lms_assessment_responses
                (attempt_id,item_uuid,response,response_hash,grading_status,first_saved_at,last_saved_at)
             VALUES (%d,%s,%s,%s,'ungraded',UTC_TIMESTAMP(),UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE last_saved_at=IF(item_uuid<>VALUES(item_uuid),UTC_TIMESTAMP(),last_saved_at),item_uuid=VALUES(item_uuid)",
            absint( $attempt_id ), (string) $item_uuid, $empty, hash( 'sha256', (string) $empty )
        ) );
        if ( false === $saved ) return 0;
        $response = $this->response_for_item( $attempt_id, $item_uuid );
        return $response ? (int) $response['id'] : 0;
    }

    public function save_response( $attempt_id, $item_uuid, $encoded_response, $response_hash ) {
        global $wpdb;
        $sql = $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}iarf_lms_assessment_responses
                (attempt_id,item_uuid,response,response_hash,grading_status,first_saved_at,last_saved_at)
             VALUES (%d,%s,%s,%s,'ungraded',UTC_TIMESTAMP(),UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                last_saved_at=UTC_TIMESTAMP(), response=VALUES(response),response_hash=VALUES(response_hash),auto_points=0,manual_points=0,
                grading_status='ungraded',grader_feedback='',graded_by=0",
            absint( $attempt_id ), (string) $item_uuid, (string) $encoded_response, (string) $response_hash
        );
        return false !== $wpdb->query( $sql );
    }

    public function advance_revision( $attempt_id, $expected_revision ) {
        global $wpdb;
        return 1 === $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessment_attempts SET attempt_revision=attempt_revision+1, updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND attempt_revision=%d",
            absint( $attempt_id ), absint( $expected_revision )
        ) );
    }

    /**
     * Writes points and marks. `last_saved_at` is the time the learner last saved: a reopened attempt compares it
     * with the words kept on the learner's device. The column takes the time of any change, so it is set to itself.
     */
    public function update_response_grade( $response_id, array $grade ) {
        global $wpdb;
        $assignments = [ 'last_saved_at=last_saved_at' ];
        $values = [];
        foreach ( $grade as $column => $value ) {
            if ( ! in_array( $column, self::GRADE_COLUMNS, true ) ) continue;
            $assignments[] = null === $value ? "{$column}=NULL" : "{$column}=%s";
            if ( null !== $value ) $values[] = $value;
        }
        $values[] = absint( $response_id );
        return false !== $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessment_responses SET " . implode( ',', $assignments ) . ' WHERE id=%d',
            ...$values
        ) );
    }

    public function update_attempt( $attempt_id, array $changes, $expected_revision = null ) {
        global $wpdb;
        if ( null === $expected_revision ) return false !== $wpdb->update( $wpdb->prefix . 'iarf_lms_assessment_attempts', $changes + [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => absint( $attempt_id ) ] );
        $assignments = [];
        $values = [];
        foreach ( $changes as $column => $value ) {
            if ( ! in_array( $column, self::UPDATABLE_COLUMNS, true ) ) continue;
            if ( null === $value ) {
                $assignments[] = "{$column}=NULL";
            } elseif ( in_array( $column, [ 'grader_user_id' ], true ) ) {
                $assignments[] = "{$column}=%d";
                $values[] = (int) $value;
            } elseif ( in_array( $column, [ 'points_earned', 'points_possible' ], true ) ) {
                $assignments[] = "{$column}=%f";
                $values[] = (float) $value;
            } else {
                $assignments[] = "{$column}=%s";
                $values[] = (string) $value;
            }
        }
        $assignments[] = 'attempt_revision=attempt_revision+1';
        $assignments[] = 'updated_at=UTC_TIMESTAMP()';
        $values[] = absint( $attempt_id );
        $values[] = absint( $expected_revision );
        return 1 === $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_assessment_attempts SET " . implode( ',', $assignments ) . ' WHERE id=%d AND attempt_revision=%d',
            ...$values
        ) );
    }

    public function grading_queue( $course_id, array $filters, $limit, $cursor_id = 0 ) {
        global $wpdb;
        $statuses = self::GRADING_QUEUE_STATUSES;
        $requested = sanitize_key( (string) ( $filters['status'] ?? '' ) );
        if ( $requested && in_array( $requested, $statuses, true ) ) $statuses = [ $requested ];
        $status_placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
        $values = [ absint( $course_id ), ...$statuses ];
        $cursor = '';
        if ( $cursor_id > 0 ) {
            $cursor = ' AND t.id < %d';
            $values[] = absint( $cursor_id );
        }
        // One internal sentinel lets the service detect another public page.
        $values[] = max( 1, min( 101, (int) $limit ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT t.*,a.title,a.assessment_type,u.display_name,u.user_email
             FROM {$wpdb->prefix}iarf_lms_assessment_attempts t
             INNER JOIN {$wpdb->prefix}iarf_lms_assessments a ON a.id=t.assessment_id
             INNER JOIN {$wpdb->users} u ON u.ID=t.user_id
             WHERE t.course_id=%d AND t.status IN ({$status_placeholders}){$cursor}
             ORDER BY t.id DESC LIMIT %d",
            ...$values
        ), ARRAY_A );
        return array_map( [ $this, 'normalize_attempt' ], (array) $rows );
    }

    private function normalize_attempt( array $row ) {
        foreach ( [ 'id', 'assessment_id', 'assessment_revision_id', 'assessment_placement_id', 'course_id', 'course_revision_id', 'placement_config_revision', 'enrollment_id', 'user_id', 'attempt_number', 'attempt_revision', 'grader_user_id' ] as $key ) {
            if ( array_key_exists( $key, $row ) ) $row[ $key ] = (int) $row[ $key ];
        }
        foreach ( [ 'points_earned', 'points_possible' ] as $key ) if ( array_key_exists( $key, $row ) ) $row[ $key ] = (float) $row[ $key ];
        if ( array_key_exists( 'passed', $row ) ) $row['passed'] = null === $row['passed'] ? null : (bool) $row['passed'];
        if ( array_key_exists( 'attempt_snapshot', $row ) ) {
            $decoded = json_decode( (string) $row['attempt_snapshot'], true );
            $row['attempt_snapshot'] = is_array( $decoded ) ? $decoded : [];
        }
        return $row;
    }

    private function normalize_response( array $row ) {
        foreach ( [ 'id', 'attempt_id', 'graded_by' ] as $key ) $row[ $key ] = (int) $row[ $key ];
        foreach ( [ 'auto_points', 'manual_points' ] as $key ) $row[ $key ] = (float) $row[ $key ];
        $decoded = json_decode( (string) $row['response'], true );
        $row['response'] = null === $decoded && 'null' !== (string) $row['response'] ? (string) $row['response'] : $decoded;
        return $row;
    }
}
