<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Assessment-derived participant rollup metrics. */
final class IARF_LMS_Learning_Assessment_Rollup {
    private $repository;

    public function __construct( $repository ) {
        $this->repository = $repository;
    }

    /** Compute one policy-selected result per published placement. */
    public function assessment_rollup_metrics( array $enrollment ) {
        global $wpdb;
        $empty = [
            'assessments_required' => 0,
            'assessments_passed' => 0,
            'points_earned' => '0.0000',
            'points_possible' => '0.0000',
            'assignments_due' => 0,
            'assignments_submitted' => 0,
            'assignments_graded' => 0,
            'last_activity_at' => '',
        ];
        if ( ! $this->repository->table_exists( 'iarf_lms_assessment_attempts' ) || ! class_exists( 'IARF_LMS_Publication_Service' ) ) return $empty;
        $snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $enrollment['course_id'] );
        $placements = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations']['placements'] ?? [] ) : [];
        if ( ! $placements ) return $empty;
        $attempt_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE enrollment_id=%d AND status<>'voided'
             ORDER BY assessment_placement_id ASC,attempt_number ASC,id ASC",
            (int) $enrollment['id']
        ), ARRAY_A );
        $by_placement = [];
        foreach ( (array) $attempt_rows as $attempt ) $by_placement[ (int) $attempt['assessment_placement_id'] ][] = $attempt;
        $metrics = $empty;
        foreach ( $placements as $placement ) {
            $placement_id = (int) ( $placement['id'] ?? 0 );
            $type = (string) ( $placement['assessment_type'] ?? 'quiz' );
            $is_assignment = 'assignment' === $type;
            if ( $is_assignment ) $metrics['assignments_due']++;
            elseif ( ! empty( $placement['required'] ) ) $metrics['assessments_required']++;
            $attempts = $by_placement[ $placement_id ] ?? [];
            if ( ! $attempts ) continue;
            $submitted = array_values( array_filter( $attempts, static function( $attempt ) {
                return in_array( $attempt['status'], [ 'submitted', 'auto_graded', 'needs_grading', 'graded', 'returned' ], true );
            } ) );
            if ( $is_assignment && $submitted ) $metrics['assignments_submitted']++;
            $graded = array_values( array_filter( $attempts, static function( $attempt ) {
                return in_array( $attempt['status'], [ 'auto_graded', 'graded', 'returned' ], true );
            } ) );
            if ( $is_assignment && $graded ) $metrics['assignments_graded']++;
            if ( ! $graded ) continue;
            // A placement override is optional. The immutable attempt stores
            // the effective merged policy, so use it when the placement does
            // not override the assessment-level scoring strategy.
            $strategy = (string) ( $placement['attempt_policy_override']['scoring_strategy'] ?? '' );
            if ( ! in_array( $strategy, [ 'highest', 'latest' ], true ) ) {
                $latest_attempt = end( $attempts );
                $attempt_snapshot = json_decode( (string) ( $latest_attempt['attempt_snapshot'] ?? '' ), true );
                $strategy = (string) ( $attempt_snapshot['policy']['scoring_strategy'] ?? 'highest' );
            }
            if ( ! in_array( $strategy, [ 'highest', 'latest' ], true ) ) $strategy = 'highest';
            $selected = end( $graded );
            if ( 'highest' === $strategy ) {
                usort( $graded, static function( $left, $right ) {
                    $left_snapshot = json_decode( (string) ( $left['attempt_snapshot'] ?? '' ), true );
                    $right_snapshot = json_decode( (string) ( $right['attempt_snapshot'] ?? '' ), true );
                    $left_pass_fail = 'pass_fail' === (string) ( $left_snapshot['assessment']['evaluation_mode'] ?? 'graded' );
                    $right_pass_fail = 'pass_fail' === (string) ( $right_snapshot['assessment']['evaluation_mode'] ?? 'graded' );
                    $left_ratio = $left_pass_fail
                        ? ( ! empty( $left['passed'] ) ? 1 : 0 )
                        : ( (float) $left['points_possible'] > 0 ? (float) $left['points_earned'] / (float) $left['points_possible'] : 0 );
                    $right_ratio = $right_pass_fail
                        ? ( ! empty( $right['passed'] ) ? 1 : 0 )
                        : ( (float) $right['points_possible'] > 0 ? (float) $right['points_earned'] / (float) $right['points_possible'] : 0 );
                    return $left_ratio === $right_ratio ? (int) $left['attempt_number'] <=> (int) $right['attempt_number'] : $left_ratio <=> $right_ratio;
                } );
                $selected = end( $graded );
            }
            if ( ! $is_assignment && ! empty( $placement['required'] ) && ! empty( $selected['passed'] ) ) $metrics['assessments_passed']++;
            $selected_snapshot = json_decode( (string) ( $selected['attempt_snapshot'] ?? '' ), true );
            if ( 'pass_fail' !== (string) ( $selected_snapshot['assessment']['evaluation_mode'] ?? 'graded' ) ) {
                $metrics['points_earned'] = number_format( (float) $metrics['points_earned'] + (float) $selected['points_earned'], 4, '.', '' );
                $metrics['points_possible'] = number_format( (float) $metrics['points_possible'] + (float) $selected['points_possible'], 4, '.', '' );
            }
        }
        if ( $attempt_rows ) $metrics['last_activity_at'] = (string) max( array_filter( wp_list_pluck( $attempt_rows, 'updated_at' ) ) ?: [ '' ] );
        return $metrics;
    }
}
