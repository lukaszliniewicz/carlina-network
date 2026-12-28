<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Debounced asynchronous participant and course/day rollup maintenance. */
final class IARF_LMS_Learning_Rollup_Service {
    private const PARTICIPANT_HOOK = 'iarf_lms_recompute_participant_rollup';
    private const DAILY_HOOK = 'iarf_lms_recompute_course_daily_rollup';
    private const GROUP = 'iarf-lms-learning';
    private const MAX_RETRIES = 3;

    public static function register_hooks() {
        add_action( self::PARTICIPANT_HOOK, [ __CLASS__, 'process_participant' ], 10, 4 );
        add_action( self::DAILY_HOOK, [ __CLASS__, 'process_daily' ], 10, 3 );
    }

    public static function enqueue( $course_id, $enrollment_id, $user_id, array $dates ) {
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return;
        $dates = array_values( array_unique( array_filter( array_map( static function( $date ) {
            return preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? (string) $date : '';
        }, $dates ) ) ) );
        if ( ! $dates ) $dates = [ gmdate( 'Y-m-d' ) ];

        $course_id = absint( $course_id );
        self::schedule( self::PARTICIPANT_HOOK, [ $course_id, absint( $enrollment_id ), absint( $user_id ), 0 ], 5 );
        foreach ( array_slice( $dates, 0, 7 ) as $date ) {
            // This action is unique per course/day, so a busy cohort does not
            // repeatedly aggregate the same daily table for every learner.
            self::schedule( self::DAILY_HOOK, [ $course_id, $date, 0 ], 10 );
        }
    }

    public static function process_participant( $course_id, $enrollment_id, $user_id, $attempt = 0 ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $enrollment_id = absint( $enrollment_id );
        $user_id = absint( $user_id );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return;
        $enrollment = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_enrollment WHERE id=%d AND course_id=%d AND user_id=%d AND status IN ('active','completed')",
            $enrollment_id,
            $course_id,
            $user_id
        ), ARRAY_A );
        if ( ! $enrollment ) return;

        try {
            $repository = new IARF_LMS_Learning_Repository();
            $result = $repository->recompute_evidence_rollup( $enrollment );
            if ( is_wp_error( $result ) ) throw new RuntimeException( $result->get_error_message() );
            if ( IARF_LMS_Learning_Feature_Gate::enabled( 'completion_engine', $course_id ) ) {
                $result = ( new IARF_LMS_Completion_Rule_Service() )->evaluate_learner( $course_id, $user_id, true );
                if ( is_wp_error( $result ) ) throw new RuntimeException( $result->get_error_message() );
            }
        } catch ( Throwable $error ) {
            $attempt = absint( $attempt );
            error_log( sprintf( 'iarf-network: LMS learning rollup failed for enrollment %d (attempt %d): %s', $enrollment_id, $attempt + 1, $error->getMessage() ) );
            if ( $attempt < self::MAX_RETRIES ) {
                self::schedule( self::PARTICIPANT_HOOK, [ $course_id, $enrollment_id, $user_id, $attempt + 1 ], min( 900, 30 * ( 2 ** $attempt ) ) );
            }
        }
    }

    public static function process_daily( $course_id, $date, $attempt = 0 ) {
        $course_id = absint( $course_id );
        $date = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? (string) $date : gmdate( 'Y-m-d' );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) return;
        try {
            $result = ( new IARF_LMS_Learning_Repository() )->recompute_daily_rollup( $course_id, $date );
            if ( is_wp_error( $result ) ) throw new RuntimeException( $result->get_error_message() );
        } catch ( Throwable $error ) {
            $attempt = absint( $attempt );
            error_log( sprintf( 'iarf-network: LMS daily rollup failed for course %d on %s (attempt %d): %s', $course_id, $date, $attempt + 1, $error->getMessage() ) );
            if ( $attempt < self::MAX_RETRIES ) {
                self::schedule( self::DAILY_HOOK, [ $course_id, $date, $attempt + 1 ], min( 900, 30 * ( 2 ** $attempt ) ) );
            }
        }
    }

    /**
     * One waiting job per learner, or per course and day. Action Scheduler's own unique flag looks at
     * the hook alone, so it would drop the second learner's job while the first one's waits or runs.
     */
    private static function schedule( $hook, array $args, $delay ) {
        iarf_notification_schedule_action( $hook, $args, max( 1, (int) $delay ), self::GROUP );
    }
}
