<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Application service for course staff presets, invariants, and migration. */
final class IARF_LMS_Course_Staff_Service {
    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new IARF_LMS_Course_Staff_Repository();
    }

    public static function roles() {
        return [ 'course_manager', 'instructor', 'teaching_assistant', 'grader', 'analyst' ];
    }

    public static function presets() {
        return [
            'course_manager' => [
                'can_edit_course_content' => true,
                'can_manage_course_staff' => true,
                'can_manage_assessments' => true,
                'can_view_learning_analytics' => true,
                'can_view_participant_identity' => true,
                'can_grade_assessments' => true,
                'can_manage_completion_rules' => true,
                'can_manage_certificates' => true,
                'can_export_learning_data' => true,
            ],
            'instructor' => [
                'can_edit_course_content' => true,
                'can_manage_course_staff' => false,
                'can_manage_assessments' => true,
                'can_view_learning_analytics' => true,
                'can_view_participant_identity' => true,
                'can_grade_assessments' => true,
                'can_manage_completion_rules' => false,
                'can_manage_certificates' => false,
                'can_export_learning_data' => false,
            ],
            'teaching_assistant' => [
                'can_edit_course_content' => false,
                'can_manage_course_staff' => false,
                'can_manage_assessments' => false,
                'can_view_learning_analytics' => true,
                'can_view_participant_identity' => true,
                'can_grade_assessments' => true,
                'can_manage_completion_rules' => false,
                'can_manage_certificates' => false,
                'can_export_learning_data' => false,
            ],
            'grader' => [
                'can_edit_course_content' => false,
                'can_manage_course_staff' => false,
                'can_manage_assessments' => false,
                'can_view_learning_analytics' => false,
                'can_view_participant_identity' => true,
                'can_grade_assessments' => true,
                'can_manage_completion_rules' => false,
                'can_manage_certificates' => false,
                'can_export_learning_data' => false,
            ],
            'analyst' => [
                'can_edit_course_content' => false,
                'can_manage_course_staff' => false,
                'can_manage_assessments' => false,
                'can_view_learning_analytics' => true,
                'can_view_participant_identity' => false,
                'can_grade_assessments' => false,
                'can_manage_completion_rules' => false,
                'can_manage_certificates' => false,
                'can_export_learning_data' => true,
            ],
        ];
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_course_created', [ __CLASS__, 'seed_created_course' ], 10, 1 );
    }

    public static function seed_created_course( $course_id ) {
        ( new self() )->seed_course( absint( $course_id ) );
    }

    public function list_for_course( $course_id, $include_inactive = false ) {
        $course = $this->course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return [
            'staff' => array_map( [ $this, 'present_staff' ], $this->repository->list_for_course( $course_id, $include_inactive ) ),
            'roles' => self::roles(),
            'presets' => self::presets(),
        ];
    }

    public function save( $course_id, $user_id, array $params, $actor_user_id ) {
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        $actor_user_id = absint( $actor_user_id );
        $course = $this->course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_course_staff( $course, $actor_user_id ) ) {
            return new WP_Error( 'course_staff_forbidden', 'You cannot manage staff for this course.', [ 'status' => 403 ] );
        }
        if ( ! $user_id || ! $this->user_exists( $user_id ) ) {
            return new WP_Error( 'course_staff_user_not_found', 'Choose an existing Network user.', [ 'status' => 404 ] );
        }

        $existing = $this->repository->get( $course_id, $user_id, false );
        $role = sanitize_key( (string) ( $params['role'] ?? ( $existing['role'] ?? 'instructor' ) ) );
        if ( ! in_array( $role, self::roles(), true ) ) {
            return new WP_Error( 'invalid_course_staff_role', 'Unknown course staff role.', [ 'status' => 400 ] );
        }
        $status = sanitize_key( (string) ( $params['status'] ?? ( $existing['status'] ?? 'active' ) ) );
        if ( ! in_array( $status, [ 'active', 'inactive' ], true ) ) {
            return new WP_Error( 'invalid_course_staff_status', 'Course staff status must be active or inactive.', [ 'status' => 400 ] );
        }

        $record = [];
        if ( ! $existing || $role !== ( $existing['role'] ?? '' ) || ! empty( $params['reset_to_preset'] ) ) {
            $record = self::presets()[ $role ];
        }
        $record['role'] = $role;
        $record['status'] = $status;
        $record['created_by'] = $actor_user_id;
        if ( array_key_exists( 'receive_notifications', $params ) ) {
            $record['receive_notifications'] = ! empty( $params['receive_notifications'] );
        } elseif ( ! $existing ) {
            $record['receive_notifications'] = true;
        }
        foreach ( IARF_LMS_Course_Staff_Repository::capability_columns() as $capability ) {
            if ( array_key_exists( $capability, $params ) ) $record[ $capability ] = ! empty( $params[ $capability ] );
        }

        $will_manage_staff = 'active' === $status && ! empty( $record['can_manage_course_staff'] ?? $existing['can_manage_course_staff'] ?? false );
        if ( $existing && ! $will_manage_staff && ! empty( $existing['can_manage_course_staff'] ) && $this->repository->active_manager_count( $course_id, $user_id ) < 1 ) {
            return new WP_Error( 'last_course_manager', 'Assign another course manager before removing the final manager.', [ 'status' => 409 ] );
        }

        $saved = $this->repository->save( $course_id, $user_id, $record );
        if ( is_wp_error( $saved ) ) return $saved;
        $this->sync_manager_projection( $course_id );
        IARF_LMS_Learning_Audit_Service::record(
            'course_staff_changed',
            $course_id,
            'course_staff',
            (int) ( $saved['id'] ?? 0 ),
            [ 'role' => $role, 'status' => $status, 'capabilities' => $this->capability_projection( $saved ) ],
            (string) ( $params['reason'] ?? '' ),
            $existing,
            $saved,
            $actor_user_id
        );
        return $this->present_staff( $saved );
    }

    public function deactivate( $course_id, $user_id, $actor_user_id, $reason = '' ) {
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        $course = $this->course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_course_staff( $course, $actor_user_id ) ) {
            return new WP_Error( 'course_staff_forbidden', 'You cannot manage staff for this course.', [ 'status' => 403 ] );
        }
        $existing = $this->repository->get( $course_id, $user_id, false );
        if ( ! $existing ) return new WP_Error( 'course_staff_not_found', 'Course staff relationship not found.', [ 'status' => 404 ] );
        if ( ! empty( $existing['can_manage_course_staff'] ) && $this->repository->active_manager_count( $course_id, $user_id ) < 1 ) {
            return new WP_Error( 'last_course_manager', 'Assign another course manager before removing the final manager.', [ 'status' => 409 ] );
        }
        if ( ! $this->repository->deactivate( $course_id, $user_id ) ) {
            return new WP_Error( 'course_staff_save_failed', 'Could not deactivate the course staff relationship.', [ 'status' => 500 ] );
        }
        $after = $this->repository->get( $course_id, $user_id, false );
        $this->sync_manager_projection( $course_id );
        IARF_LMS_Learning_Audit_Service::record( 'course_staff_deactivated', $course_id, 'course_staff', (int) $existing['id'], [ 'role' => $existing['role'], 'status' => 'inactive' ], $reason, $existing, $after, $actor_user_id );
        return true;
    }

    public function seed_course( $course_id ) {
        $course = $this->course( $course_id );
        if ( ! $course || ! $this->repository->is_available() ) return false;
        $manager_id = absint( $course->manager_user_id ?? 0 );
        if ( ! $manager_id ) $manager_id = absint( $course->instructor_id ?? 0 );
        if ( ! $manager_id || ! $this->user_exists( $manager_id ) ) return false;
        if ( $this->repository->get( $course_id, $manager_id, false ) ) return true;
        $saved = $this->repository->save( $course_id, $manager_id, array_merge(
            self::presets()['course_manager'],
            [ 'role' => 'course_manager', 'status' => 'active', 'receive_notifications' => true, 'created_by' => $manager_id ]
        ) );
        return ! is_wp_error( $saved );
    }

    public function backfill() {
        global $wpdb;
        if ( ! $this->repository->is_available() ) return new WP_Error( 'course_staff_schema_unavailable', 'Course staff storage is not available.' );
        $course_ids = (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}iarf_lms_courses ORDER BY id ASC" );
        $seeded = 0;
        foreach ( $course_ids as $course_id ) {
            if ( $this->seed_course( (int) $course_id ) ) $seeded++;
        }
        return [ 'courses' => count( $course_ids ), 'manager_rows_seeded' => $seeded ];
    }

    /**
     * Accounts a course manager may add to the team: approved ones only. A name
     * or slug matches by part; an e-mail address matches only when typed in
     * full. The address itself is never returned, so people with the same name
     * are told apart by slug and picture.
     */
    public function search_candidates( $search, $limit = 20 ) {
        global $wpdb;
        $search = trim( sanitize_text_field( (string) $search ) );
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $search, 'UTF-8' ) : strlen( $search );
        if ( $length < 3 ) return [];
        $limit = max( 1, min( 50, absint( $limit ) ) );
        // Suspended and pending accounts are not candidates. When the approval
        // lookup fails, nobody is offered.
        $unapproved = iarf_unapproved_user_ids();
        if ( false === $unapproved ) return [];
        $users = isset( $wpdb->users ) ? $wpdb->users : $wpdb->prefix . 'users';
        $like = '%' . $wpdb->esc_like( $search ) . '%';
        $args = [ $like, $like, $search ];
        $exclude = '';
        if ( $unapproved ) {
            $exclude = ' AND ID NOT IN (' . implode( ',', array_fill( 0, count( $unapproved ), '%d' ) ) . ')';
            $args = array_merge( $args, $unapproved );
        }
        $args[] = $limit;
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID,display_name,user_nicename FROM {$users}
             WHERE (display_name LIKE %s OR user_nicename LIKE %s OR user_email = %s){$exclude}
             ORDER BY display_name ASC,ID ASC LIMIT %d",
            $args
        ), ARRAY_A );
        return array_map( static function( $row ) {
            return [
                'id' => (int) $row['ID'],
                'display_name' => (string) $row['display_name'],
                'slug' => (string) $row['user_nicename'],
                'avatar_url' => function_exists( 'get_avatar_url' ) ? get_avatar_url( (int) $row['ID'] ) : '',
            ];
        }, (array) $rows );
    }

    private function sync_manager_projection( $course_id ) {
        global $wpdb;
        $rows = $this->repository->list_for_course( $course_id, false );
        $manager_id = 0;
        foreach ( $rows as $row ) {
            if ( ! empty( $row['can_manage_course_staff'] ) ) {
                $manager_id = (int) $row['user_id'];
                break;
            }
        }
        if ( $manager_id ) {
            $wpdb->update( $wpdb->prefix . 'iarf_lms_courses', [ 'manager_user_id' => $manager_id, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => absint( $course_id ) ] );
        }
    }

    private function present_staff( $row ) {
        $row = (array) $row;
        $row['avatar_url'] = function_exists( 'get_avatar_url' ) ? get_avatar_url( (int) ( $row['user_id'] ?? 0 ) ) : '';
        $row['capabilities'] = $this->capability_projection( $row );
        return $row;
    }

    private function capability_projection( array $row ) {
        $capabilities = [];
        foreach ( IARF_LMS_Course_Staff_Repository::capability_columns() as $capability ) {
            $capabilities[ $capability ] = ! empty( $row[ $capability ] );
        }
        return $capabilities;
    }

    private function course( $course_id ) {
        return IARF_LMS_Access_Policy::course( absint( $course_id ) );
    }

    private function user_exists( $user_id ) {
        if ( function_exists( 'get_userdata' ) ) return (bool) get_userdata( absint( $user_id ) );
        global $wpdb;
        if ( ! isset( $wpdb ) || ! isset( $wpdb->users ) ) return true;
        return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d", absint( $user_id ) ) );
    }
}
