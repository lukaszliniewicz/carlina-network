<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-learning-assessment-rollup.php';
require_once dirname( __DIR__ ) . '/register/class-session-register-store.php';

/** Retention period in days for raw learning events; 0 keeps everything. */
function iarf_learning_event_retention_days() {
    $days = 90;
    if ( function_exists( 'apply_filters' ) ) {
        /**
         * Filters how many days raw learning events are kept before they are deleted. Return 0 to keep them all;
         * other numbers below 30 count as 30, and the default is 90.
         */
        $days = apply_filters( 'iarf_learning_event_retention_days', $days );
    }
    if ( is_string( $days ) && preg_match( '/^(?:0|[1-9][0-9]*)$/D', $days ) ) {
        $days = (int) $days;
    }
    if ( ! is_int( $days ) ) return 90;
    if ( 0 === $days ) return 0;
    return max( 30, $days );
}

/** UTC cutoff timestamp for learning event retention, or null when retention is disabled. */
function iarf_learning_event_retention_cutoff( $days = null ) {
    if ( null === $days ) $days = iarf_learning_event_retention_days();
    $days = (int) $days;
    if ( $days <= 0 ) return null;
    $now = function_exists( 'current_time' ) ? (string) current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
    $parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $now, new DateTimeZone( 'UTC' ) );
    if ( ! $parsed ) return $now;
    return $parsed->modify( '-' . $days . ' days' )->format( 'Y-m-d H:i:s' );
}

/** Prepared read/write model operations for learner progress and rollups. */
final class IARF_LMS_Learning_Repository {
    /**
     * True when a recomputed rollup write changes at least one stored value.
     * The rollup's updated_at follows real changes, as the database stamp did.
     */
    public static function rollup_values_differ( array $changes, array $current ) {
        foreach ( $changes as $field => $value ) {
            if ( ! array_key_exists( $field, $current ) || (string) $current[ $field ] !== (string) $value ) return true;
        }
        return false;
    }
    private $known_tables = [];

    /** @var array<int,array{version:string,rows:array}> Published syllabus rows by course, with the version they were read from. */
    private $published_rows = [];

    /**
     * Shared condition excluding a course's manager and active staff from learner figures.
     * The caller supplies a table-qualified user column so the NOT EXISTS subquery is correlated.
     */
    public static function learner_exclusion_sql( $course_id, $user_column = 'e.user_id', $manager_user_id = 0 ) {
        global $wpdb;
        $user_column = (string) $user_column;
        if ( ! preg_match( '/^[A-Za-z0-9_]+\.[A-Za-z0-9_]+$/D', $user_column ) ) $user_column = 'e.user_id';
        $conditions = [];
        if ( (int) $manager_user_id > 0 ) {
            $conditions[] = $wpdb->prepare( "{$user_column} <> %d", (int) $manager_user_id );
        }
        $conditions[] = $wpdb->prepare(
            "NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_course_staff cs WHERE cs.course_id = %d AND cs.user_id = {$user_column} AND cs.status = 'active')",
            (int) $course_id
        );
        return implode( ' AND ', $conditions );
    }

    /** Delete expired raw learning events in bounded batches; safe to interrupt and repeat. */
    public static function prune_expired_events( $batch_size = 2000, $max_batches = 100 ) {
        global $wpdb;
        $days = iarf_learning_event_retention_days();
        if ( 0 === $days ) return 0;
        $cutoff = iarf_learning_event_retention_cutoff( $days );
        if ( null === $cutoff ) return 0;
        $table = $wpdb->prefix . 'iarf_lms_learning_events';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return 0;
        $batch_size = max( 1, (int) $batch_size );
        $max_batches = max( 1, (int) $max_batches );
        $deleted_total = 0;
        for ( $batch = 0; $batch < $max_batches; $batch++ ) {
            // Dates have no index of their own: reading for them locks nothing, deleting by them would lock every row.
            $ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE occurred_at < %s ORDER BY id LIMIT %d",
                $cutoff,
                $batch_size
            ) ) );
            if ( ! $ids ) return $deleted_total;
            $places = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$places})", ...$ids ) );
            if ( false === $deleted ) return false;
            $deleted_total += (int) $deleted;
            if ( count( $ids ) < $batch_size ) return $deleted_total;
        }
        return $deleted_total;
    }

    public function table_exists( $suffix ) {
        global $wpdb;
        if ( ! empty( $this->known_tables[ $suffix ] ) ) return true;
        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) return false;
        $table = $wpdb->prefix . $suffix;
        $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        if ( $exists ) $this->known_tables[ $suffix ] = true;
        return $exists;
    }

    public function event_by_uuid( $event_uuid ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learning_events' ) ) return null;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id,event_uuid,session_uuid,sequence_no FROM {$wpdb->prefix}iarf_lms_learning_events WHERE event_uuid = %s LIMIT 1",
            (string) $event_uuid
        ), ARRAY_A );
    }

    public function event_by_session_sequence( $session_uuid, $sequence_no ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learning_events' ) ) return null;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT id,event_uuid,session_uuid,sequence_no FROM {$wpdb->prefix}iarf_lms_learning_events WHERE session_uuid = %s AND sequence_no = %d LIMIT 1",
            (string) $session_uuid,
            (int) $sequence_no
        ), ARRAY_A );
    }

    /** When the enrolment's newest learning event was received, in UTC, or null before its first. */
    public function last_received_at( $enrollment_id ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learning_events' ) ) return null;
        $received = $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(received_at) FROM {$wpdb->prefix}iarf_lms_learning_events WHERE enrollment_id = %d",
            (int) $enrollment_id
        ) );
        return is_string( $received ) && '' !== $received ? $received : null;
    }

    public function insert_event( array $event ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learning_events' ) ) {
            return new WP_Error( 'learning_events_schema_unavailable', 'Learning event storage is not available.', [ 'status' => 503 ] );
        }
        $event += array( 'received_at' => gmdate( 'Y-m-d H:i:s' ) );
        if ( false === $wpdb->insert( $wpdb->prefix . 'iarf_lms_learning_events', $event ) ) {
            $duplicate = $this->event_by_uuid( $event['event_uuid'] ?? '' );
            if ( $duplicate ) return [ 'duplicate' => true, 'id' => (int) $duplicate['id'] ];
            return new WP_Error( 'learning_event_save_failed', 'Could not save the learning event.', [ 'status' => 500 ] );
        }
        return [ 'duplicate' => false, 'id' => (int) $wpdb->insert_id ];
    }

    public function media_progress( $enrollment_id, $logical_media_key, $for_update = false ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learner_media_progress' ) ) return null;
        $sql = $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_learner_media_progress WHERE enrollment_id = %d AND logical_media_key = %s",
            absint( $enrollment_id ),
            (string) $logical_media_key
        );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        return $wpdb->get_row( $sql, ARRAY_A );
    }

    public function save_media_progress( array $identity, array $metrics ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learner_media_progress' ) ) return true;
        $existing = $this->media_progress( $identity['enrollment_id'], $identity['logical_media_key'], true );
        $record = array_merge( $metrics, [
            'enrollment_id' => absint( $identity['enrollment_id'] ),
            'course_id' => absint( $identity['course_id'] ),
            'user_id' => absint( $identity['user_id'] ),
            'syllabus_id' => absint( $identity['syllabus_id'] ?? 0 ),
            'logical_media_key' => (string) $identity['logical_media_key'],
        ] );
        $record['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        if ( $existing ) {
            foreach ( [ 'enrollment_id', 'course_id', 'user_id', 'syllabus_id', 'logical_media_key' ] as $field ) unset( $record[ $field ] );
            $saved = $wpdb->update( $wpdb->prefix . 'iarf_lms_learner_media_progress', $record, [ 'id' => (int) $existing['id'] ] );
        } else {
            $saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_learner_media_progress', $record );
        }
        return false === $saved
            ? new WP_Error( 'media_progress_save_failed', 'Could not update media learning evidence.', [ 'status' => 500 ] )
            : true;
    }

    public function recompute_evidence_rollup( array $enrollment ) {
        global $wpdb;
        // Evidence totals first, progress percent after: the rules
        // satisfaction behind the percent reads rollup evidence (the
        // assessment points), so running progress first stored the
        // percent one recompute behind.
        $ensured = $this->ensure_rollup( $enrollment );
        if ( is_wp_error( $ensured ) ) return $ensured;
        if ( ! $this->table_exists( 'iarf_lms_participant_rollups' ) ) return true;
        // A withdrawn course has nothing to count against: its learners keep the record they had.
        if ( ! $this->has_published_version( (int) $enrollment['course_id'] ) ) return true;
        $current_rollup = $wpdb->get_row( $wpdb->prepare(
            "SELECT *
             FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id = %d",
            (int) $enrollment['id']
        ), ARRAY_A );
        $current_rollup = is_array( $current_rollup ) ? $current_rollup : [];
        $media = $this->table_exists( 'iarf_lms_learner_media_progress' ) ? $wpdb->get_row( $wpdb->prepare(
            "SELECT COALESCE(SUM(active_seconds),0) active_seconds,
                    COALESCE(SUM(unique_covered_seconds),0) unique_seconds,
                    MAX(last_played_at) last_played_at
             FROM {$wpdb->prefix}iarf_lms_learner_media_progress WHERE enrollment_id = %d",
            (int) $enrollment['id']
        ), ARRAY_A ) : [];
        $media = is_array( $media ) ? $media : [];
        $last_event = $this->table_exists( 'iarf_lms_learning_events' ) ? $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(occurred_at) FROM {$wpdb->prefix}iarf_lms_learning_events WHERE enrollment_id = %d AND voided_at IS NULL",
            (int) $enrollment['id']
        ) ) : null;
        $assessment_metrics = ( new IARF_LMS_Learning_Assessment_Rollup( $this ) )->assessment_rollup_metrics( $enrollment );
        $last_activity = max( array_filter( [
            (string) ( $media['last_played_at'] ?? '' ),
            (string) $last_event,
            (string) $assessment_metrics['last_activity_at'],
            (string) ( $current_rollup['last_activity_at'] ?? '' ),
        ] ) ?: [ '' ] );
        // The events behind these two are deleted after a while, so they never go down.
        $active_learning_seconds = max( (int) ( $current_rollup['active_learning_seconds'] ?? 0 ), (int) ( $media['active_seconds'] ?? 0 ) );
        $risk_code = '';
        if ( ! $last_activity ) $risk_code = 'not_started';
        elseif ( strtotime( $last_activity . ' UTC' ) < time() - ( 14 * DAY_IN_SECONDS ) ) $risk_code = 'inactive_14_days';
        $evidence_values = [
            'active_learning_seconds' => $active_learning_seconds,
            'video_active_seconds' => (int) ( $media['active_seconds'] ?? 0 ),
            'video_unique_seconds' => (int) ( $media['unique_seconds'] ?? 0 ),
            'assessments_required' => (int) $assessment_metrics['assessments_required'],
            'assessments_passed' => (int) $assessment_metrics['assessments_passed'],
            'assessment_points_earned' => $assessment_metrics['points_earned'],
            'assessment_points_possible' => $assessment_metrics['points_possible'],
            'assignments_due' => (int) $assessment_metrics['assignments_due'],
            'assignments_submitted' => (int) $assessment_metrics['assignments_submitted'],
            'assignments_graded' => (int) $assessment_metrics['assignments_graded'],
            'last_activity_at' => $last_activity ?: null,
            'risk_code' => $risk_code,
        ];
        // Someone with a mark in an attendance register takes the minutes of their present marks; anyone without keeps the stored number.
        // An equal total is left out, so that a register saved at this moment is not written back to what it was.
        $register_totals = IARF_LMS_Session_Register_Store::mark_totals( (int) $enrollment['course_id'], (int) $enrollment['user_id'] );
        if ( $register_totals['marks'] > 0 && $register_totals['minutes'] !== (int) ( $current_rollup['live_minutes_attended'] ?? 0 ) ) {
            $evidence_values['live_minutes_attended'] = $register_totals['minutes'];
        }
        if ( self::rollup_values_differ( $evidence_values, $current_rollup ) ) $evidence_values['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $updated = $wpdb->update( $wpdb->prefix . 'iarf_lms_participant_rollups', $evidence_values, [ 'enrollment_id' => (int) $enrollment['id'] ] );
        if ( false === $updated ) {
            return new WP_Error( 'participant_rollup_save_failed', 'Could not update learning evidence totals.', [ 'status' => 500 ] );
        }
        return $this->recompute_progress_rollup( $enrollment );
    }

    public function recompute_daily_rollup( $course_id, $date ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_course_daily_rollups' ) ) return true;
        $course_id = absint( $course_id );
        $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? (string) $date : gmdate( 'Y-m-d' );
        $retention_days = iarf_learning_event_retention_days();
        if ( $retention_days > 0 ) {
            $retention_cutoff = iarf_learning_event_retention_cutoff( $retention_days );
            if ( null !== $retention_cutoff && $date . ' 00:00:00' < $retention_cutoff ) return true;
        }
        $manager_user_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT manager_user_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d",
            $course_id
        ) );
        $start = $date . ' 00:00:00';
        $end = gmdate( 'Y-m-d H:i:s', strtotime( $start . ' UTC +1 day' ) );
        $enrolled_exclusion = self::learner_exclusion_sql( $course_id, 'e.user_id', $manager_user_id );
        $event_exclusion = self::learner_exclusion_sql( $course_id, 'e.user_id', $manager_user_id );
        $enrolled = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_enrollment e
             WHERE e.course_id=%d AND e.status IN ('active','completed') AND {$enrolled_exclusion}",
            $course_id
        ) );
        $active_learners = $this->table_exists( 'iarf_lms_learning_events' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT e.user_id) FROM {$wpdb->prefix}iarf_lms_learning_events e
             WHERE e.course_id=%d AND e.occurred_at >= %s AND e.occurred_at < %s AND e.voided_at IS NULL AND {$event_exclusion}",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $active_ms = $this->table_exists( 'iarf_lms_learning_events' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COALESCE(SUM(e.wall_active_ms),0) FROM {$wpdb->prefix}iarf_lms_learning_events e
             WHERE e.course_id=%d AND e.occurred_at >= %s AND e.occurred_at < %s AND e.voided_at IS NULL AND {$event_exclusion}",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $items_completed = $this->table_exists( 'iarf_lms_learner_item_progress' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_learner_item_progress
             WHERE course_id=%d AND completed_at >= %s AND completed_at < %s AND status IN ('completed','waived')",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $attempts_submitted = $this->table_exists( 'iarf_lms_assessment_attempts' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE course_id=%d AND submitted_at >= %s AND submitted_at < %s",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $assignments_submitted = $this->table_exists( 'iarf_lms_assessment_attempts' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts a
             INNER JOIN {$wpdb->prefix}iarf_lms_assessments q ON q.id=a.assessment_id
             WHERE a.course_id=%d AND q.assessment_type='assignment' AND a.submitted_at >= %s AND a.submitted_at < %s",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $completions = $this->table_exists( 'iarf_lms_participant_rollups' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_participant_rollups
             WHERE course_id=%d AND completion_decided_at >= %s AND completion_decided_at < %s AND completion_status='completed'",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $certificates = $this->table_exists( 'iarf_lms_certificate_awards' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_certificate_awards
             WHERE course_id=%d AND issued_at >= %s AND issued_at < %s AND status='issued'",
            $course_id,
            $start,
            $end
        ) ) : 0;
        $sql = $wpdb->prepare(
            "INSERT INTO {$wpdb->prefix}iarf_lms_course_daily_rollups
                (course_id,rollup_date,enrolled_total,active_learners,active_seconds,items_completed,attempts_submitted,assignments_submitted,completions,certificates_issued,updated_at)
             VALUES (%d,%s,%d,%d,%d,%d,%d,%d,%d,%d,UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                updated_at=IF(enrolled_total<=>VALUES(enrolled_total) AND active_learners<=>VALUES(active_learners) AND active_seconds<=>VALUES(active_seconds) AND items_completed<=>VALUES(items_completed) AND attempts_submitted<=>VALUES(attempts_submitted) AND assignments_submitted<=>VALUES(assignments_submitted) AND completions<=>VALUES(completions) AND certificates_issued<=>VALUES(certificates_issued),updated_at,UTC_TIMESTAMP()),
                enrolled_total=VALUES(enrolled_total),active_learners=VALUES(active_learners),active_seconds=VALUES(active_seconds),
                items_completed=VALUES(items_completed),attempts_submitted=VALUES(attempts_submitted),assignments_submitted=VALUES(assignments_submitted),
                completions=VALUES(completions),certificates_issued=VALUES(certificates_issued)",
            $course_id,
            $date,
            $enrolled,
            $active_learners,
            (int) floor( $active_ms / 1000 ),
            $items_completed,
            $attempts_submitted,
            $assignments_submitted,
            $completions,
            $certificates
        );
        return false === $wpdb->query( $sql )
            ? new WP_Error( 'daily_rollup_save_failed', 'Could not update the daily learning aggregate.', [ 'status' => 500 ] )
            : true;
    }

    public function enrollment( $course_id, $user_id, $for_update = false ) {
        global $wpdb;
        $sql = $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id = %d AND user_id = %d",
            absint( $course_id ),
            absint( $user_id )
        );
        if ( $for_update ) $sql .= ' FOR UPDATE';
        return $wpdb->get_row( $sql, ARRAY_A );
    }

    public function upsert_item_progress( array $enrollment, $syllabus_id, $completed, $source = 'manual', $occurred_at = null ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learner_item_progress' ) ) return true;
        $now = $occurred_at ?: current_time( 'mysql', true );
        $status = $completed ? 'completed' : 'not_started';
        $percent = $completed ? '100.0000' : '0.0000';
        $completed_at = $completed ? $now : null;
        $table = $wpdb->prefix . 'iarf_lms_learner_item_progress';
        $sql = $wpdb->prepare(
            "INSERT INTO {$table}
                (enrollment_id,course_id,user_id,syllabus_id,status,progress_percent,completion_source,started_at,completed_at,last_activity_at,evidence_version,updated_at)
             VALUES (%d,%d,%d,%d,%s,%s,%s,NULLIF(%s,''),NULLIF(%s,''),%s,1,UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                status=VALUES(status),
                progress_percent=VALUES(progress_percent),
                completion_source=VALUES(completion_source),
                started_at=CASE WHEN VALUES(status)='completed' THEN COALESCE(started_at,VALUES(started_at)) ELSE started_at END,
                completed_at=VALUES(completed_at),
                last_activity_at=VALUES(last_activity_at),
                evidence_version=evidence_version+1,updated_at=UTC_TIMESTAMP()",
            (int) $enrollment['id'],
            (int) $enrollment['course_id'],
            (int) $enrollment['user_id'],
            absint( $syllabus_id ),
            $status,
            $percent,
            sanitize_key( (string) $source ),
            $completed ? $now : '',
            $completed_at ?: '',
            $now
        );
        if ( false === $wpdb->query( $sql ) ) {
            return new WP_Error( 'normalized_progress_save_failed', 'Could not save normalized learner progress.', [ 'status' => 500 ] );
        }
        return true;
    }

    public function ensure_rollup( array $enrollment ) {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_participant_rollups' ) ) return true;
        $table = $wpdb->prefix . 'iarf_lms_participant_rollups';
        $sql = $wpdb->prepare(
            "INSERT INTO {$table} (enrollment_id,course_id,user_id,completion_status,calculation_version,updated_at)
             VALUES (%d,%d,%d,'not_started',1,UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE course_id=VALUES(course_id),user_id=VALUES(user_id)",
            (int) $enrollment['id'],
            (int) $enrollment['course_id'],
            (int) $enrollment['user_id']
        );
        return false === $wpdb->query( $sql )
            ? new WP_Error( 'participant_rollup_save_failed', 'Could not initialize the participant learning record.', [ 'status' => 500 ] )
            : true;
    }

    public function recompute_progress_rollup( array $enrollment ) {
        global $wpdb;
        $ensured = $this->ensure_rollup( $enrollment );
        if ( is_wp_error( $ensured ) ) return $ensured;
        if ( ! $this->table_exists( 'iarf_lms_participant_rollups' ) ) return true;

        $course_id = (int) $enrollment['course_id'];
        if ( ! $this->has_published_version( $course_id ) ) return true;
        $enrollment_id = (int) $enrollment['id'];
        $current_rollup = (array) $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id=%d",
            $enrollment_id
        ), ARRAY_A );
        list( $required, $completed ) = $this->session_progress_counts( $course_id, $enrollment_id );
        $rules_controlled = $this->completion_engine_controls_status( $course_id );
        $percent = $required > 0 ? number_format( ( $completed / $required ) * 100, 4, '.', '' ) : '0.0000';
        if ( $rules_controlled ) {
            // Pass/fail completion is decided by the published rules, not by
            // sessions: the overall percent follows the rules (100 once the
            // engine has completed the learner, otherwise the share of rule
            // conditions currently satisfied), while the session counts above
            // stay recorded as their own figures.
            $percent = 'completed' === (string) ( $current_rollup['completion_status'] ?? '' )
                ? '100.0000'
                : $this->rules_progress_percent( $course_id, (int) ( $enrollment['user_id'] ?? 0 ) );
        }
        $status = 0 === $completed ? 'not_started' : ( $required > 0 && $completed >= $required ? 'completed' : 'in_progress' );
        $item_last_activity = $this->table_exists( 'iarf_lms_learner_item_progress' ) ? $wpdb->get_var( $wpdb->prepare(
            "SELECT MAX(last_activity_at) FROM {$wpdb->prefix}iarf_lms_learner_item_progress WHERE enrollment_id = %d",
            $enrollment_id
        ) ) : null;
        // Keep the stored activity when it is newer: the evidence totals
        // recompute (which runs before this one) folds media, event and
        // assessment activity into the same column, and overwriting it
        // with the item-progress maximum alone would lose that.
        $last_activity = max( array_filter( [ (string) $item_last_activity, (string) ( $current_rollup['last_activity_at'] ?? '' ) ] ) ?: [ '' ] ) ?: null;
        $changes = [
            'required_items' => $required,
            'completed_required_items' => $completed,
            'progress_percent' => $percent,
            'last_activity_at' => $last_activity,
        ];
        // Pass/fail completion is decided by the published rule engine. Do not
        // overwrite that authoritative state with the simpler syllabus counter
        // every time media or assessment evidence is recomputed.
        if ( ! $rules_controlled ) {
            $changes['completion_status'] = $status;
            $changes['calculation_version'] = 1;
            $changes['completion_decided_at'] = 'completed' === $status
                ? ( 'completed' === ( $current_rollup['completion_status'] ?? '' ) && ! empty( $current_rollup['completion_decided_at'] ) ? $current_rollup['completion_decided_at'] : current_time( 'mysql', true ) )
                : null;
        }
        if ( self::rollup_values_differ( $changes, $current_rollup ) ) $changes['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $updated = $wpdb->update( $wpdb->prefix . 'iarf_lms_participant_rollups', $changes, [ 'enrollment_id' => $enrollment_id ] );
        return false === $updated
            ? new WP_Error( 'participant_rollup_save_failed', 'Could not update the participant learning record.', [ 'status' => 500 ] )
            : true;
    }

    /**
     * Required and completed sessions for one enrollment.
     *
     * Learners count sessions, not syllabus rows: the time slots of a repeated
     * session are child rows of it, and a learner attends one of them. A
     * session is complete when the learner completed (or was excused from) the
     * session or any of its time slots. A child row whose session is missing
     * is hidden from learners and left out, as is evidence for deleted rows.
     */
    private function session_progress_counts( $course_id, $enrollment_id ) {
        global $wpdb;
        // Counted from the published version: a session added in draft neither counts nor changes completion.
        $rows = array_values( $this->published_syllabus_by_id( $course_id ) );
        $sessions = [];
        foreach ( $rows as $row ) {
            if ( 0 === $row['parent_id'] ) $sessions[ $row['id'] ] = true;
        }
        $session_of_row = [];
        foreach ( $rows as $row ) {
            $session = $row['parent_id'] ?: $row['id'];
            if ( isset( $sessions[ $session ] ) ) $session_of_row[ $row['id'] ] = $session;
        }
        $completed_rows = $this->table_exists( 'iarf_lms_learner_item_progress' ) ? (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT syllabus_id FROM {$wpdb->prefix}iarf_lms_learner_item_progress
             WHERE enrollment_id = %d AND status IN ('completed','waived')",
            (int) $enrollment_id
        ) ) : [];
        $completed_sessions = [];
        foreach ( $completed_rows as $syllabus_id ) {
            if ( isset( $session_of_row[ (int) $syllabus_id ] ) ) $completed_sessions[ $session_of_row[ (int) $syllabus_id ] ] = true;
        }
        return [ count( $sessions ), count( $completed_sessions ) ];
    }

    /** The published version's syllabus rows by id. Progress and the learner's record follow this, never the draft. */
    private function published_syllabus_by_id( $course_id ) {
        return $this->published_version( $course_id )['rows'];
    }

    /** False for a course that is a draft or was withdrawn, and when its version cannot be read. */
    private function has_published_version( $course_id ) {
        return $this->published_version( $course_id )['published'];
    }

    /**
     * Whether a session or time slot belongs to the course, in the working copy
     * or in the published version. A learner sees the published version, which
     * keeps a session until the draft that deleted it is published.
     */
    public function course_has_item( $course_id, $syllabus_id ) {
        global $wpdb;
        $working = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id = %d AND course_id = %d",
            (int) $syllabus_id,
            (int) $course_id
        ) );
        return $working > 0 || isset( $this->published_syllabus_by_id( $course_id )[ (int) $syllabus_id ] );
    }

    /** A recording of the published version by its track id, or null. */
    public function published_media_track( $course_id, $track_id ) {
        return $this->published_version( $course_id )['tracks'][ (int) $track_id ] ?? null;
    }

    /** @return array{version:string,published:bool,rows:array<int,array>,tracks:array<int,array>} */
    private function published_version( $course_id ) {
        global $wpdb;
        // A whole published course is decoded here, so a run over many participants reads each version once.
        $version = (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT CONCAT( published_revision_id, ':', status ) FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            (int) $course_id
        ) );
        if ( '' !== $version && $version === ( $this->published_rows[ (int) $course_id ]['version'] ?? null ) ) {
            return $this->published_rows[ (int) $course_id ];
        }
        // Archived courses stay published content for the learner who is on them.
        $snapshots = ( new IARF_LMS_Publication_Service() )->get_published_snapshots( [ (int) $course_id ], true );
        $snapshot = $snapshots[ (int) $course_id ] ?? null;
        $by_id = [];
        foreach ( is_array( $snapshot ) ? (array) ( $snapshot['syllabus'] ?? [] ) : [] as $row ) {
            $by_id[ (int) $row['id'] ] = [
                'id' => (int) $row['id'],
                'parent_id' => (int) ( $row['parent_id'] ?? 0 ),
                'title' => (string) ( $row['title'] ?? '' ),
                'sort_order' => (int) ( $row['sort_order'] ?? 0 ),
            ];
        }
        $tracks = [];
        foreach ( is_array( $snapshot ) ? (array) ( $snapshot['media_tracks'] ?? [] ) : [] as $track ) {
            $tracks[ (int) ( $track['id'] ?? 0 ) ] = [
                'id' => (int) ( $track['id'] ?? 0 ),
                'entity_type' => (string) ( $track['entity_type'] ?? '' ),
                'entity_id' => (int) ( $track['entity_id'] ?? 0 ),
                'timeline_group' => (string) ( $track['timeline_group'] ?? '' ),
            ];
        }
        return $this->published_rows[ (int) $course_id ] = [ 'version' => $version, 'published' => is_array( $snapshot ), 'rows' => $by_id, 'tracks' => $tracks ];
    }

    /**
     * Every published session and time slot, with the learner's progress on it
     * (not started where there is none), in the published order. A time slot
     * whose session is not published is hidden, as it is from learners.
     */
    private function published_record_items( $enrollment_id, array $progress, array $published ) {
        $by_syllabus = [];
        foreach ( $progress as $row ) {
            $id = (int) ( $row['syllabus_id'] ?? 0 );
            if ( isset( $published[ $id ] ) ) $by_syllabus[ $id ] = $row;
        }
        $items = [];
        foreach ( $published as $id => $syllabus ) {
            if ( $syllabus['parent_id'] && ! isset( $published[ $syllabus['parent_id'] ] ) ) continue;
            $row = $by_syllabus[ $id ] ?? [ 'enrollment_id' => (int) $enrollment_id, 'syllabus_id' => $id, 'status' => 'not_started', 'progress_percent' => 0 ];
            $items[] = array_merge( $row, [ 'title' => $syllabus['title'], 'parent_id' => $syllabus['parent_id'], 'sort_order' => $syllabus['sort_order'] ] );
        }
        usort( $items, static fn( $a, $b ) => [ $a['parent_id'], $a['sort_order'], $a['syllabus_id'] ] <=> [ $b['parent_id'], $b['sort_order'], $b['syllabus_id'] ] );
        return $items;
    }

    /** Recordings of published sessions, each with the title of its session; recordings of draft sessions are left out. */
    private function published_record_media( array $media, array $published ) {
        $out = [];
        foreach ( $media as $row ) {
            $id = (int) ( $row['syllabus_id'] ?? 0 );
            if ( $id && ! isset( $published[ $id ] ) ) continue;
            $session = $id && $published[ $id ]['parent_id'] ? $published[ $id ]['parent_id'] : $id;
            $row['session_title'] = $session && isset( $published[ $session ] ) ? $published[ $session ]['title'] : '';
            $out[] = $row;
        }
        return $out;
    }

    public function learning_record( $course_id, $user_id ) {
        global $wpdb;
        $enrollment = $this->enrollment( $course_id, $user_id );
        if ( ! $enrollment || ! in_array( (string) $enrollment['status'], [ 'active', 'completed' ], true ) ) return null;
        $rollup = $this->table_exists( 'iarf_lms_participant_rollups' )
            ? $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_lms_participant_rollups WHERE enrollment_id = %d",
                (int) $enrollment['id']
            ), ARRAY_A )
            : null;
        $progress = $this->table_exists( 'iarf_lms_learner_item_progress' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_learner_item_progress WHERE enrollment_id = %d",
            (int) $enrollment['id']
        ), ARRAY_A ) : [];
        $published = $this->published_syllabus_by_id( $course_id );
        $items = $this->published_record_items( (int) $enrollment['id'], (array) $progress, $published );
        $media = $this->table_exists( 'iarf_lms_learner_media_progress' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT syllabus_id,logical_media_key,active_seconds,media_elapsed_seconds,unique_covered_seconds,duration_seconds,coverage_percent,last_position_seconds,first_played_at,last_played_at
             FROM {$wpdb->prefix}iarf_lms_learner_media_progress WHERE enrollment_id = %d ORDER BY last_played_at DESC,id DESC",
            (int) $enrollment['id']
        ), ARRAY_A ) : [];
        $summary = $this->progress_summary_basis( $this->normalize_rollup( $rollup ?: [] ), $course_id, $user_id );
        return [
            'enrollment' => $enrollment,
            'summary' => $summary,
            'items' => array_map( [ $this, 'normalize_item' ], $items ),
            'media' => array_map( [ $this, 'normalize_media' ], $this->published_record_media( (array) $media, $published ) ),
        ];
    }

    public function backfill_legacy_progress() {
        global $wpdb;
        if ( ! $this->table_exists( 'iarf_lms_learner_item_progress' ) || ! $this->table_exists( 'iarf_lms_participant_rollups' ) ) {
            return new WP_Error( 'learning_progress_schema_unavailable', 'Normalized progress storage is not available.' );
        }
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}iarf_lms_enrollment ORDER BY id ASC", ARRAY_A );
        $report = [ 'enrollments' => count( (array) $rows ), 'items_backfilled' => 0, 'invalid_json' => 0, 'orphan_item_ids' => 0 ];
        foreach ( (array) $rows as $enrollment ) {
            $decoded = json_decode( (string) ( $enrollment['progress'] ?? '' ), true );
            if ( ! empty( $enrollment['progress'] ) && ! is_array( $decoded ) ) $report['invalid_json']++;
            $ids = is_array( $decoded ) ? array_values( array_unique( array_filter( array_map( 'absint', $decoded ) ) ) ) : [];
            foreach ( $ids as $syllabus_id ) {
                if ( ! $this->course_has_item( (int) $enrollment['course_id'], $syllabus_id ) ) {
                    $report['orphan_item_ids']++;
                    continue;
                }
                $already_completed = (string) $wpdb->get_var( $wpdb->prepare(
                    "SELECT status FROM {$wpdb->prefix}iarf_lms_learner_item_progress WHERE enrollment_id = %d AND syllabus_id = %d",
                    (int) $enrollment['id'],
                    $syllabus_id
                ) );
                if ( in_array( $already_completed, [ 'completed', 'waived' ], true ) ) continue;
                $result = $this->upsert_item_progress( $enrollment, $syllabus_id, true, 'manual', $enrollment['date_enrolled'] ?: null );
                if ( is_wp_error( $result ) ) return $result;
                $report['items_backfilled']++;
            }
            $result = $this->recompute_progress_rollup( $enrollment );
            if ( is_wp_error( $result ) ) return $result;
        }
        return $report;
    }

    private function normalize_rollup( array $row ) {
        $integers = [
            'enrollment_id', 'course_id', 'user_id', 'required_items', 'completed_required_items',
            'active_learning_seconds', 'video_active_seconds', 'video_unique_seconds',
            'video_required_seconds', 'assessments_required', 'assessments_passed',
            'assignments_due', 'assignments_submitted', 'assignments_graded',
            'live_minutes_attended', 'calculation_version',
        ];
        foreach ( $integers as $field ) if ( array_key_exists( $field, $row ) ) $row[ $field ] = (int) $row[ $field ];
        foreach ( [ 'progress_percent', 'assessment_points_earned', 'assessment_points_possible' ] as $field ) {
            if ( array_key_exists( $field, $row ) ) $row[ $field ] = (float) $row[ $field ];
        }
        return $row;
    }

    private function normalize_item( $row ) {
        $row = (array) $row;
        foreach ( [ 'id', 'enrollment_id', 'course_id', 'user_id', 'syllabus_id', 'parent_id', 'sort_order', 'evidence_version' ] as $field ) {
            if ( array_key_exists( $field, $row ) ) $row[ $field ] = (int) $row[ $field ];
        }
        $row['progress_percent'] = (float) ( $row['progress_percent'] ?? 0 );
        return $row;
    }

    private function normalize_media( $row ) {
        $row = (array) $row;
        foreach ( [ 'syllabus_id', 'active_seconds', 'media_elapsed_seconds', 'unique_covered_seconds', 'duration_seconds', 'last_position_seconds' ] as $field ) {
            $row[ $field ] = (int) ( $row[ $field ] ?? 0 );
        }
        $row['coverage_percent'] = (float) ( $row['coverage_percent'] ?? 0 );
        return $row;
    }

    private function completion_engine_controls_status( $course_id ) {
        $learning = $this->published_learning_operations( $course_id );
        return 'pass_fail' === (string) ( $learning['profile']['progress_mode'] ?? '' )
            && ! empty( $learning['completion_rule_set']['rules'] );
    }

    private function published_learning_operations( $course_id ) {
        if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) return [];
        // Archived courses included, as for the syllabus above: the rules still decide who completed one.
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshots( [ absint( $course_id ) ], true )[ absint( $course_id ) ] ?? null;
        return is_array( $snapshot ) ? (array) ( $snapshot['learning_operations'] ?? [] ) : [];
    }

    /**
     * Per-rule satisfaction from the completion rule service, when available.
     *
     * The rule service reads already-recomputed evidence for this, so asking
     * it from inside a recompute cannot recurse. Returns null when the
     * service is unavailable or holds no usable evaluation.
     */
    private function rules_satisfaction( $course_id, $user_id ) {
        if ( ! class_exists( 'IARF_LMS_Completion_Rule_Service' ) || ! method_exists( 'IARF_LMS_Completion_Rule_Service', 'satisfaction' ) ) return null;
        $satisfaction = ( new IARF_LMS_Completion_Rule_Service() )->satisfaction( $course_id, $user_id );
        return is_array( $satisfaction ) ? $satisfaction : null;
    }

    private function rules_progress_percent( $course_id, $user_id ) {
        $satisfaction = $this->rules_satisfaction( $course_id, $user_id );
        if ( ! $satisfaction || (int) $satisfaction['rules_total'] <= 0 ) return '0.0000';
        // A passed evaluation is 100% now, not when the stored status
        // catches up: the rule engine sets completion_status after this
        // recompute, so keying 100% off the stored status stored the
        // pre-completion share until the next recompute.
        if ( ! empty( $satisfaction['passed'] ) ) return '100.0000';
        return number_format( ( (int) $satisfaction['rules_met'] / (int) $satisfaction['rules_total'] ) * 100, 4, '.', '' );
    }

    private function count_rule_conditions( array $group ) {
        $total = 0;
        foreach ( (array) ( $group['rules'] ?? [] ) as $rule ) {
            if ( ! is_array( $rule ) ) continue;
            $total += isset( $rule['operator'] ) ? $this->count_rule_conditions( $rule ) : 1;
        }
        return $total;
    }

    /**
     * State what the progress percent is a percent of.
     *
     * Rule-controlled courses report their rule basis (and how many rules are
     * met) instead of implying the session counter is the whole course; the
     * session counts stay on the summary as their own fields either way.
     */
    private function progress_summary_basis( array $summary, $course_id, $user_id ) {
        if ( ! $this->completion_engine_controls_status( $course_id ) ) {
            $summary['progress_basis'] = 'sessions';
            return $summary;
        }
        $summary['progress_basis'] = 'rules';
        $completed = 'completed' === (string) ( $summary['completion_status'] ?? '' );
        $total = $this->count_rule_conditions( (array) ( $this->published_learning_operations( $course_id )['completion_rule_set']['rules'] ?? [] ) );
        $satisfaction = $this->rules_satisfaction( $course_id, $user_id );
        if ( is_array( $satisfaction ) ) {
            $total = (int) $satisfaction['rules_total'];
            $met = (int) $satisfaction['rules_met'];
        } else {
            // No per-rule evaluation available: a completed learner has met
            // every rule; until then the percent stays at 0 rather than
            // falling back to the unrelated session share.
            $met = $completed ? $total : 0;
        }
        $summary['rules_met'] = $met;
        $summary['rules_total'] = $total;
        $summary['progress_percent'] = $completed
            ? 100.0
            : ( is_array( $satisfaction ) && $total > 0 ? round( ( $met / $total ) * 100, 4 ) : 0.0 );
        return $summary;
    }
}
