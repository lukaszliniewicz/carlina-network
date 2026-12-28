<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/services/class-added-participants.php';

require_once dirname( __DIR__ ) . '/register/class-session-register-store.php';

require_once dirname( __DIR__ ) . '/assessments/class-assessment-attempt-repository.php';

/** Read-optimized private projections for the management workspace. */
final class IARF_LMS_Learning_Query_Service {
    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new IARF_LMS_Learning_Repository();
    }

    public function summary( $course_id, $viewer_id, $days = 30 ) {
        global $wpdb;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return new WP_Error( 'learning_rollups_disabled', 'Learning analytics are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_view_learning_analytics( $course, $viewer_id ) ) {
            return new WP_Error( 'learning_analytics_forbidden', 'You cannot view learning analytics for this item.', [ 'status' => 403 ] );
        }
        $days = max( 7, min( 365, absint( $days ) ?: 30 ) );
        $since = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
        $manager_user_id = (int) ( $course->manager_user_id ?? 0 );
        $learner_exclusion = $this->repository->learner_exclusion_sql( absint( $course_id ), 'e.user_id', $manager_user_id );
        $aggregates = $wpdb->get_row( $wpdb->prepare(
            "SELECT COUNT(*) enrolled,
                    SUM(CASE WHEN r.last_activity_at >= %s THEN 1 ELSE 0 END) active_learners,
                    AVG(COALESCE(r.progress_percent,0)) average_progress,
                    SUM(CASE WHEN r.completion_status='completed' THEN 1 ELSE 0 END) completed,
                    SUM(CASE WHEN r.certificate_status IN ('ready','issued') THEN 1 ELSE 0 END) credential_ready,
                    SUM(COALESCE(r.video_active_seconds,0)) video_active_seconds,
                    SUM(COALESCE(r.video_unique_seconds,0)) video_unique_seconds,
                    MAX(r.updated_at) data_fresh_at
             FROM {$wpdb->prefix}iarf_lms_enrollment e
             LEFT JOIN {$wpdb->prefix}iarf_lms_participant_rollups r ON r.enrollment_id=e.id
             WHERE e.course_id=%d AND e.status IN ('active','completed') AND {$learner_exclusion}",
            $since,
            absint( $course_id )
        ), ARRAY_A ) ?: [];
        // The count the grading list shows as waiting, staff's own attempts included.
        $waiting = $this->repository->table_exists( 'iarf_lms_assessment_attempts' )
            ? ( new IARF_LMS_Assessment_Attempt_Repository() )->waiting_for_grading( [ absint( $course_id ) ] )
            : [];
        if ( null === $waiting ) return new WP_Error( 'learning_summary_unavailable', 'Learning analytics could not be read.', [ 'status' => 500 ] );
        $grading = (int) ( $waiting[ absint( $course_id ) ]['waiting'] ?? 0 );
        $historical_assessments = $this->repository->table_exists( 'iarf_lms_assessment_attempts' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_assessment_attempts WHERE course_id=%d",
            absint( $course_id )
        ) ) : 0;
        $historical_awards = $this->repository->table_exists( 'iarf_lms_certificate_awards' ) ? (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE course_id=%d",
            absint( $course_id )
        ) ) : 0;
        $trends = $this->repository->table_exists( 'iarf_lms_course_daily_rollups' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_course_daily_rollups
             WHERE course_id=%d AND rollup_date >= %s ORDER BY rollup_date ASC",
            absint( $course_id ),
            gmdate( 'Y-m-d', strtotime( $since . ' UTC' ) )
        ), ARRAY_A ) : [];
        $profile = ( new IARF_LMS_Learning_Profile_Service() )->get_management_profile( $course_id );
        if ( is_wp_error( $profile ) ) $profile = [ 'progress_mode' => 'off', 'quizzes_enabled' => false, 'assignments_enabled' => false, 'credential_mode' => 'none' ];
        unset( $profile['presets'] );

        return [
            'course' => [
                'id' => (int) $course->id,
                'slug' => (string) ( $course->slug ?? '' ),
                'title' => (string) ( $course->title ?? '' ),
                'type' => (string) ( $course->type ?? 'self-paced' ),
                'status' => (string) ( $course->status ?? 'draft' ),
                'content_revision' => (int) ( $course->content_revision ?? 1 ),
                'publication_state' => (string) ( $course->publication_state ?? 'draft' ),
            ],
            'profile' => $profile,
            'period_days' => $days,
            'metrics' => [
                'enrolled' => (int) ( $aggregates['enrolled'] ?? 0 ),
                'active_learners' => (int) ( $aggregates['active_learners'] ?? 0 ),
                'average_progress' => round( (float) ( $aggregates['average_progress'] ?? 0 ), 1 ),
                'awaiting_grading' => $grading,
                'completed' => (int) ( $aggregates['completed'] ?? 0 ),
                'credential_ready' => (int) ( $aggregates['credential_ready'] ?? 0 ),
                'video_active_seconds' => (int) ( $aggregates['video_active_seconds'] ?? 0 ),
                'video_unique_seconds' => (int) ( $aggregates['video_unique_seconds'] ?? 0 ),
            ],
            'modules' => [
                'progress' => 'off' !== ( $profile['progress_mode'] ?? 'off' ),
                'assessments' => ! empty( $profile['quizzes_enabled'] ) || $historical_assessments > 0,
                'assignments' => ! empty( $profile['assignments_enabled'] ) || $grading > 0,
                'grading' => $grading > 0,
                'completion' => 'pass_fail' === ( $profile['progress_mode'] ?? '' ),
                'certificates' => 'none' !== ( $profile['credential_mode'] ?? 'none' ) || $historical_awards > 0,
            ],
            'trends' => array_map( [ $this, 'normalize_daily' ], (array) $trends ),
            'data_fresh_at' => $aggregates['data_fresh_at'] ?? null,
            'capabilities' => IARF_LMS_Access_Policy::capabilities( $course, $viewer_id ),
        ];
    }

    public function participants( $course_id, $viewer_id, array $params ) {
        global $wpdb;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return new WP_Error( 'learning_rollups_disabled', 'Learning analytics are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_view_learning_analytics( $course, $viewer_id ) ) {
            return new WP_Error( 'learning_analytics_forbidden', 'You cannot view participants for this item.', [ 'status' => 403 ] );
        }
        $include_identity = IARF_LMS_Access_Policy::can_view_participant_identity( $course, $viewer_id );
        $where = [
            'e.course_id = %d',
            $this->repository->learner_exclusion_sql( absint( $course_id ), 'e.user_id', (int) ( $course->manager_user_id ?? 0 ) ),
        ];
        $args = [ absint( $course_id ) ];
        $status = sanitize_key( (string) ( $params['enrollment_status'] ?? '' ) );
        if ( in_array( $status, [ 'active', 'pending', 'completed', 'dropped', 'withdrawn', 'withdrawn_completed' ], true ) ) {
            $where[] = 'e.status = %s';
            $args[] = $status;
        } else {
            $where[] = "e.status IN ('active','completed')";
        }
        $query = trim( sanitize_text_field( (string) ( $params['query'] ?? '' ) ) );
        $addresses = new IARF_LMS_Added_Participants( (int) $course_id, (int) $viewer_id );
        if ( $query && $include_identity ) {
            $like = '%' . $wpdb->esc_like( $query ) . '%';
            $where[] = '(u.display_name LIKE %s OR (u.user_email LIKE %s AND ' . $addresses->shown_sql( 'e.user_id' ) . ') OR u.user_nicename LIKE %s)';
            array_push( $args, $like, $like, $like );
        }
        $progress_band = sanitize_key( (string) ( $params['progress_band'] ?? '' ) );
        if ( 'not_started' === $progress_band ) $where[] = 'COALESCE(r.progress_percent,0) = 0';
        elseif ( 'in_progress' === $progress_band ) $where[] = 'COALESCE(r.progress_percent,0) > 0 AND COALESCE(r.progress_percent,0) < 100';
        elseif ( 'complete' === $progress_band ) $where[] = 'COALESCE(r.progress_percent,0) >= 100';
        $inactivity = sanitize_key( (string) ( $params['inactivity_band'] ?? '' ) );
        if ( 'never' === $inactivity ) $where[] = 'r.last_activity_at IS NULL';
        elseif ( '7_days' === $inactivity ) { $where[] = 'r.last_activity_at < %s'; $args[] = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ); }
        elseif ( '14_days' === $inactivity ) { $where[] = 'r.last_activity_at < %s'; $args[] = gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS ); }
        elseif ( '30_days' === $inactivity ) { $where[] = 'r.last_activity_at < %s'; $args[] = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ); }
        $certificate = sanitize_key( (string) ( $params['certificate_state'] ?? '' ) );
        if ( in_array( $certificate, [ 'none', 'pending', 'ready', 'issued', 'revoked' ], true ) ) {
            $where[] = 'COALESCE(r.certificate_status,\'none\') = %s';
            $args[] = $certificate;
        }

        $sort_key = sanitize_key( (string) ( $params['sort'] ?? 'last_activity' ) );
        $sorts = [
            'last_activity' => "COALESCE(r.last_activity_at,'1000-01-01 00:00:00')",
            'progress' => 'COALESCE(r.progress_percent,0)',
            'name' => 'u.display_name',
            'enrolled' => 'e.date_enrolled',
        ];
        if ( ! isset( $sorts[ $sort_key ] ) || ( in_array( $sort_key, [ 'name', 'enrolled' ], true ) && ! $include_identity ) ) $sort_key = 'last_activity';
        $sort_expression = $sorts[ $sort_key ];
        $direction = strtolower( (string) ( $params['direction'] ?? 'desc' ) ) === 'asc' ? 'ASC' : 'DESC';
        $cursor_binding = hash( 'sha256', wp_json_encode( [
            (int) $course_id, (int) $viewer_id, $include_identity, $sort_key, $direction,
            $status, $query, $progress_band, $inactivity, $certificate,
        ] ) );
        $cursor_codec = new IARF_LMS_Learning_Participant_Cursor();
        $cursor = $cursor_codec->decode( $params['cursor'] ?? '', $cursor_binding );
        if ( is_wp_error( $cursor ) ) return $cursor;
        if ( $cursor && isset( $cursor['value'], $cursor['id'] ) ) {
            $operator = 'ASC' === $direction ? '>' : '<';
            $where[] = "({$sort_expression} {$operator} %s OR ({$sort_expression} = %s AND e.id {$operator} %d))";
            array_push( $args, (string) $cursor['value'], (string) $cursor['value'], (int) $cursor['id'] );
        }
        $per_page = max( 1, min( 100, absint( $params['per_page'] ?? 30 ) ?: 30 ) );
        $args[] = $per_page + 1;
        $users = isset( $wpdb->users ) ? $wpdb->users : $wpdb->prefix . 'users';
        $sql = "SELECT e.id enrollment_id,e.user_id,e.status enrollment_status,e.date_enrolled,
                       u.display_name,u.user_email,u.user_nicename,
                       r.required_items,r.completed_required_items,r.progress_percent,r.active_learning_seconds,
                       r.video_active_seconds,r.video_unique_seconds,
                       r.assessments_required,r.assessments_passed,r.assessment_points_earned,r.assessment_points_possible,
                       r.assignments_due,r.assignments_submitted,r.assignments_graded,r.live_minutes_attended,
                       r.completion_status,r.certificate_status,r.last_activity_at,r.updated_at,
                       {$sort_expression} sort_value
                FROM {$wpdb->prefix}iarf_lms_enrollment e
                INNER JOIN {$users} u ON u.ID=e.user_id
                LEFT JOIN {$wpdb->prefix}iarf_lms_participant_rollups r ON r.enrollment_id=e.id
                WHERE " . implode( ' AND ', $where ) . "
                ORDER BY {$sort_expression} {$direction},e.id {$direction} LIMIT %d";
        $rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
        $has_more = count( $rows ) > $per_page;
        if ( $has_more ) array_pop( $rows );
        $items = array_map( function( $row ) use ( $include_identity, $course_id, $addresses ) {
            $row['user_email'] = $addresses->address( (int) $row['user_id'], (string) $row['user_email'] );
            return $this->present_participant( $row, $include_identity, $course_id );
        }, $rows );
        $last = $rows ? end( $rows ) : null;
        $next_cursor = $has_more && $last ? $cursor_codec->encode( [ 'value' => (string) $last['sort_value'], 'id' => (int) $last['enrollment_id'] ], $cursor_binding ) : null;
        if ( is_wp_error( $next_cursor ) ) return $next_cursor;
        return [
            'items' => $items,
            'next_cursor' => $next_cursor,
            'has_more' => $has_more,
            'identity_visible' => $include_identity,
            'sort' => $sort_key,
            'direction' => strtolower( $direction ),
        ];
    }

    public function participant_detail( $course_id, $participant_user_id, $viewer_id ) {
        global $wpdb;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return new WP_Error( 'learning_rollups_disabled', 'Learning analytics are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_view_learning_analytics( $course, $viewer_id )
            || ! IARF_LMS_Access_Policy::can_view_participant_identity( $course, $viewer_id ) ) {
            return new WP_Error( 'participant_identity_forbidden', 'You cannot open identified participant analytics.', [ 'status' => 403 ] );
        }
        $record = $this->repository->learning_record( $course_id, $participant_user_id );
        if ( ! $record ) return new WP_Error( 'participant_not_found', 'Participant record not found.', [ 'status' => 404 ] );
        $user = get_userdata( absint( $participant_user_id ) );
        $attempts = $this->repository->table_exists( 'iarf_lms_assessment_attempts' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT a.id,a.assessment_id,a.assessment_placement_id,a.attempt_number,a.status,a.started_at,a.submitted_at,a.graded_at,a.returned_at,
                    a.points_earned,a.points_possible,a.passed,a.attempt_snapshot,q.title,q.assessment_type
             FROM {$wpdb->prefix}iarf_lms_assessment_attempts a
             INNER JOIN {$wpdb->prefix}iarf_lms_assessments q ON q.id=a.assessment_id
             WHERE a.course_id=%d AND a.user_id=%d ORDER BY a.updated_at DESC,a.id DESC LIMIT 100",
            absint( $course_id ),
            absint( $participant_user_id )
        ), ARRAY_A ) : [];
        $awards = $this->repository->table_exists( 'iarf_lms_certificate_awards' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT id,award_uuid,public_code,credential_mode,status,issued_at,expires_at,revoked_at,revocation_reason
             FROM {$wpdb->prefix}iarf_lms_certificate_awards WHERE course_id=%d AND user_id=%d ORDER BY issued_at DESC,id DESC",
            absint( $course_id ),
            absint( $participant_user_id )
        ), ARRAY_A ) : [];
        $events = $this->repository->table_exists( 'iarf_lms_learning_events' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT id,event_type,syllabus_id,logical_media_key,assessment_placement_id,attempt_id,occurred_at,wall_active_ms,media_delta_ms
             FROM {$wpdb->prefix}iarf_lms_learning_events
             WHERE course_id=%d AND user_id=%d AND voided_at IS NULL ORDER BY occurred_at DESC,id DESC LIMIT 100",
            absint( $course_id ),
            absint( $participant_user_id )
        ), ARRAY_A ) : [];
        return [
            'participant' => [
                'user_id' => absint( $participant_user_id ),
                'display_name' => $user ? (string) $user->display_name : '',
                'email' => $user ? ( new IARF_LMS_Added_Participants( (int) $course_id, (int) $viewer_id ) )->address( (int) $user->ID, (string) $user->user_email ) : '',
                'slug' => $user ? (string) $user->user_nicename : '',
                'avatar_url' => function_exists( 'get_avatar_url' ) ? get_avatar_url( absint( $participant_user_id ) ) : '',
                'enrollment_status' => (string) $record['enrollment']['status'],
                'date_enrolled' => $record['enrollment']['date_enrolled'] ?? null,
            ],
            'summary' => $record['summary'],
            'items' => $record['items'],
            'media' => $record['media'],
            'attempts' => array_map( [ $this, 'normalize_attempt_summary' ], (array) $attempts ),
            'awards' => array_map( [ $this, 'normalize_award_summary' ], (array) $awards ),
            'activity' => array_map( [ $this, 'normalize_event_summary' ], (array) $events ),
            'approval' => $this->latest_approval( $course_id, $participant_user_id ),
            'register' => $this->register_summary( $course_id, $participant_user_id ),
        ];
    }

    /** How many attendance registers name the participant, and how many of them say present. */
    private function register_summary( $course_id, $participant_user_id ) {
        $totals = IARF_LMS_Session_Register_Store::mark_totals( absint( $course_id ), absint( $participant_user_id ) );
        return [ 'sessions' => $totals['sessions'], 'present' => $totals['present'] ];
    }

    /** The latest manager approval decision for one participant in one course, or null when none was recorded. */
    private function latest_approval( $course_id, $participant_user_id ) {
        global $wpdb;
        if ( ! $this->repository->table_exists( 'iarf_lms_learning_audit_events' ) ) return null;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT a.event_type,a.actor_user_id,a.created_at
             FROM {$wpdb->prefix}iarf_lms_learning_audit_events a
             INNER JOIN {$wpdb->prefix}iarf_lms_enrollment e ON e.id=a.target_id
             WHERE a.course_id=%d AND a.target_type='enrollment' AND e.course_id=%d AND e.user_id=%d
               AND a.event_type IN ('completion_approval_granted','completion_approval_revoked')
             ORDER BY a.id DESC LIMIT 1",
            absint( $course_id ),
            absint( $course_id ),
            absint( $participant_user_id )
        ), ARRAY_A );
        return $this->approval_summary( is_array( $row ) ? $row : null );
    }

    /** Shape one approval event for the participant drawer. */
    private function approval_summary( $row ) {
        if ( ! is_array( $row ) ) return null;
        $actor = $row['actor_user_id'] ? get_userdata( absint( $row['actor_user_id'] ) ) : false;
        return [
            'granted' => 'completion_approval_granted' === $row['event_type'],
            'changed_at' => (string) $row['created_at'],
            'changed_by' => $actor ? (string) $actor->display_name : '',
        ];
    }

    public function activity( $course_id, $viewer_id, $days = 30 ) {
        global $wpdb;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return new WP_Error( 'learning_rollups_disabled', 'Learning analytics are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course || ! IARF_LMS_Access_Policy::can_view_learning_analytics( $course, $viewer_id ) ) {
            return new WP_Error( 'learning_analytics_forbidden', 'You cannot view learning activity for this item.', [ 'status' => $course ? 403 : 404 ] );
        }
        // No further back than the events are kept: an emptied month would read as a quiet one.
        $days = max( 1, min( iarf_learning_event_retention_days() ?: 365, 365, absint( $days ) ?: 30 ) );
        $since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
        $rows = $this->repository->table_exists( 'iarf_lms_learning_events' ) ? $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(occurred_at) activity_date,event_type,COUNT(*) event_count,COUNT(DISTINCT user_id) learner_count,
                    FLOOR(SUM(wall_active_ms)/1000) active_seconds
             FROM {$wpdb->prefix}iarf_lms_learning_events
             WHERE course_id=%d AND occurred_at >= %s AND voided_at IS NULL
             GROUP BY DATE(occurred_at),event_type ORDER BY activity_date ASC,event_type ASC",
            absint( $course_id ),
            $since
        ), ARRAY_A ) : [];
        return [ 'period_days' => $days, 'items' => array_map( static function( $row ) {
            $row['event_count'] = (int) $row['event_count'];
            $row['learner_count'] = (int) $row['learner_count'];
            $row['active_seconds'] = (int) $row['active_seconds'];
            return $row;
        }, (array) $rows ) ];
    }

    private function present_participant( array $row, $include_identity, $course_id ) {
        $user_id = (int) $row['user_id'];
        $participant_key = $include_identity ? '' : substr( hash_hmac( 'sha256', $course_id . '|' . $user_id, wp_salt( 'auth' ) ), 0, 16 );
        $identity = $include_identity ? [
            'user_id' => $user_id,
            'enrollment_id' => (int) $row['enrollment_id'],
            'date_enrolled' => $row['date_enrolled'],
            'display_name' => (string) $row['display_name'],
            'email' => (string) $row['user_email'],
            'slug' => (string) $row['user_nicename'],
            'avatar_url' => function_exists( 'get_avatar_url' ) ? get_avatar_url( $user_id ) : '',
        ] : [
            'participant_key' => $participant_key,
            'display_name' => 'Participant ' . strtoupper( substr( $participant_key, 0, 4 ) ),
        ];
        return array_merge( $identity, [
            'enrollment_status' => (string) $row['enrollment_status'],
            'required_items' => (int) ( $row['required_items'] ?? 0 ),
            'completed_required_items' => (int) ( $row['completed_required_items'] ?? 0 ),
            'progress_percent' => (float) ( $row['progress_percent'] ?? 0 ),
            'active_learning_seconds' => (int) ( $row['active_learning_seconds'] ?? 0 ),
            'video_active_seconds' => (int) ( $row['video_active_seconds'] ?? 0 ),
            'video_unique_seconds' => (int) ( $row['video_unique_seconds'] ?? 0 ),
            'assessments_required' => (int) ( $row['assessments_required'] ?? 0 ),
            'assessments_passed' => (int) ( $row['assessments_passed'] ?? 0 ),
            'assessment_points_earned' => (float) ( $row['assessment_points_earned'] ?? 0 ),
            'assessment_points_possible' => (float) ( $row['assessment_points_possible'] ?? 0 ),
            'assignments_due' => (int) ( $row['assignments_due'] ?? 0 ),
            'assignments_submitted' => (int) ( $row['assignments_submitted'] ?? 0 ),
            'assignments_graded' => (int) ( $row['assignments_graded'] ?? 0 ),
            'live_minutes_attended' => (int) ( $row['live_minutes_attended'] ?? 0 ),
            'completion_status' => (string) ( $row['completion_status'] ?? 'not_started' ),
            'certificate_status' => (string) ( $row['certificate_status'] ?? 'none' ),
            'last_activity_at' => $row['last_activity_at'] ?: null,
            'data_fresh_at' => $row['updated_at'] ?: null,
        ] );
    }

    private function normalize_daily( $row ) {
        $row = (array) $row;
        foreach ( [ 'enrolled_total', 'active_learners', 'active_seconds', 'items_completed', 'attempts_submitted', 'assignments_submitted', 'completions', 'certificates_issued' ] as $field ) {
            $row[ $field ] = (int) ( $row[ $field ] ?? 0 );
        }
        unset( $row['course_id'] );
        return $row;
    }

    private function normalize_attempt_summary( $row ) {
        $row = (array) $row;
        foreach ( [ 'id', 'assessment_id', 'assessment_placement_id', 'attempt_number' ] as $field ) $row[ $field ] = (int) $row[ $field ];
        $snapshot = json_decode( (string) ( $row['attempt_snapshot'] ?? '' ), true );
        $row['evaluation_mode'] = in_array( (string) ( $snapshot['assessment']['evaluation_mode'] ?? 'graded' ), [ 'graded', 'pass_fail' ], true )
            ? (string) ( $snapshot['assessment']['evaluation_mode'] ?? 'graded' )
            : 'graded';
        foreach ( [ 'points_earned', 'points_possible' ] as $field ) $row[ $field ] = 'graded' === $row['evaluation_mode'] ? (float) $row[ $field ] : null;
        $row['passed'] = null === $row['passed'] ? null : (bool) $row['passed'];
        unset( $row['attempt_snapshot'] );
        return $row;
    }

    private function normalize_award_summary( $row ) {
        $row = (array) $row;
        $row['id'] = (int) $row['id'];
        return $row;
    }

    private function normalize_event_summary( $row ) {
        $row = (array) $row;
        foreach ( [ 'id', 'syllabus_id', 'assessment_placement_id', 'attempt_id', 'wall_active_ms', 'media_delta_ms' ] as $field ) $row[ $field ] = (int) $row[ $field ];
        return $row;
    }

}
