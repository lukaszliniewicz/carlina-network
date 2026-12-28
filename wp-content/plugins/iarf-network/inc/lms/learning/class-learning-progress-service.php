<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once dirname( __DIR__ ) . '/register/class-session-register-store.php';

/** Normalized progress orchestration kept compatible with enrollment.progress. */
final class IARF_LMS_Learning_Progress_Service {
    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new IARF_LMS_Learning_Repository();
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_user_enrolled', [ __CLASS__, 'initialize_enrollment' ], 20, 2 );
    }

    public static function initialize_enrollment( $course_id, $user_id ) {
        $service = new self();
        $enrollment = $service->repository->enrollment( $course_id, $user_id );
        // Counted at once, so the sessions the course publishes are required from the start.
        if ( $enrollment ) $service->repository->recompute_progress_rollup( $enrollment );
    }

    public function dual_write_manual_progress( array $enrollment, $syllabus_id, $completed ) {
        $saved = $this->repository->upsert_item_progress( $enrollment, $syllabus_id, $completed, 'manual' );
        if ( is_wp_error( $saved ) ) return $saved;
        return $this->repository->recompute_progress_rollup( $enrollment );
    }

    public function own_record( $course_id, $user_id ) {
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return new WP_Error( 'learning_record_forbidden', 'An approved Network account is required.', [ 'status' => 403 ] );
        }
        $record = $this->repository->learning_record( $course_id, $user_id );
        if ( ! $record ) return new WP_Error( 'not_enrolled', 'You are not enrolled in this item.', [ 'status' => 403 ] );

        $profile_service = new IARF_LMS_Learning_Profile_Service();
        $working = $profile_service->snapshot( $course_id );
        $profile = is_wp_error( $working ) ? [
            'progress_mode' => 'off',
            'quizzes_enabled' => false,
            'assignments_enabled' => false,
            'credential_mode' => 'none',
            'config_revision' => 0,
        ] : $working;
        if ( IARF_LMS_Access_Policy::is_published_lifecycle( $course ) && ! empty( $course->published_revision_id ) && class_exists( 'IARF_LMS_Publication_Service' ) ) {
            $published = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
            if ( ! empty( $published['learning_operations']['profile'] ) ) $profile = (array) $published['learning_operations']['profile'];
            elseif ( ! empty( $published['learning']['profile'] ) ) $profile = (array) $published['learning']['profile'];
        }

        return [
            'course_id' => absint( $course_id ),
            'user_id' => absint( $user_id ),
            'tracking_visible' => 'off' !== ( $profile['progress_mode'] ?? 'off' ),
            'profile' => $profile,
            'summary' => $record['summary'],
            'items' => $record['items'],
            'media' => $record['media'],
            'attendance' => IARF_LMS_Session_Register_Store::attendance_of_user( $course_id, $user_id ),
        ];
    }

    public function backfill() {
        return $this->repository->backfill_legacy_progress();
    }
}
