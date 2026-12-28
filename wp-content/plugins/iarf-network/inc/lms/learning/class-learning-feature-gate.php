<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Independent global/canary rollout gates for Learning Operations modules. */
final class IARF_LMS_Learning_Feature_Gate {
    private const FEATURES = [
        'course_staff',
        'learning_profiles',
        'learning_events',
        'learning_rollups',
        'management_workspace',
        'assessments',
        'assessment_placements',
        'learner_course_work',
        'assignments',
        'completion_engine',
        'certificates',
    ];

    public static function features() {
        return self::FEATURES;
    }

    public static function migration_ready() {
        return version_compare( (string) get_option( 'iarf_lms_db_version', '1.0.0' ), '1.13.2', '>=' )
            && '1' !== (string) get_option( 'iarf_lms_learning_migration_pending', '0' );
    }

    public static function enabled( $feature, $course_id = 0 ) {
        $feature = sanitize_key( (string) $feature );
        if ( ! in_array( $feature, self::FEATURES, true ) || ! self::migration_ready() ) return false;
        if ( '1' === (string) get_option( "iarf_lms_{$feature}_enabled", '0' ) ) return true;
        $course_ids = array_values( array_unique( array_filter( array_map(
            'absint',
            (array) get_option( "iarf_lms_{$feature}_canary_course_ids", [] )
        ) ) ) );
        return $course_id > 0 && in_array( absint( $course_id ), $course_ids, true );
    }

    public static function settings_projection() {
        $result = [ 'learning_migration_ready' => self::migration_ready() ];
        foreach ( self::FEATURES as $feature ) {
            $result[ $feature . '_enabled' ] = self::enabled( $feature, 0 );
            $result[ $feature . '_canary_course_ids' ] = array_values( array_unique( array_filter( array_map(
                'absint',
                (array) get_option( "iarf_lms_{$feature}_canary_course_ids", [] )
            ) ) ) );
        }
        return $result;
    }
}
