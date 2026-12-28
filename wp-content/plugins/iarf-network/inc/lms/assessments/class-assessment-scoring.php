<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * How a learner's answers are checked and scored. Real attempts and the
 * teacher's preview both use it, so the same answers give the same points,
 * the same total and the same pass.
 */
final class IARF_LMS_Assessment_Scoring {
    private const CHOICE_TYPES = [ 'single_choice', 'multiple_response', 'true_false' ];

    /** The attempt policy of an assessment, with a placement's override applied to the four limits it may change. */
    public static function merged_policy( array $base, array $override ) {
        $policy = array_merge( [
            'max_attempts' => 1,
            'scoring_strategy' => 'highest',
            'passing_percent' => 70,
            'time_limit_minutes' => 0,
            'shuffle_items' => false,
            'shuffle_options' => false,
            'feedback_mode' => 'after_grading',
        ], $base, array_intersect_key( $override, array_flip( [ 'max_attempts', 'scoring_strategy', 'passing_percent', 'time_limit_minutes' ] ) ) );
        $policy['max_attempts'] = max( 1, min( 100, (int) $policy['max_attempts'] ) );
        $policy['passing_percent'] = max( 0, min( 100, (float) $policy['passing_percent'] ) );
        $policy['time_limit_minutes'] = max( 0, min( 1440, (int) $policy['time_limit_minutes'] ) );
        return $policy;
    }

    /** What an unanswered question of this type is stored as: the shape the page sends, without content. */
    public static function empty_response( $item_type ) {
        if ( 'multiple_response' === $item_type ) return [ 'selected_option_uuids' => [] ];
        if ( in_array( $item_type, [ 'single_choice', 'true_false' ], true ) ) return [ 'selected_option_uuid' => '' ];
        return 'file_submission' === $item_type ? [ 'artifact_ids' => [] ] : [ 'text' => '' ];
    }

    /** Whether a response holds no answer: nothing typed, nothing chosen, no file attached. */
    public static function response_is_empty( $response ) {
        if ( ! is_array( $response ) ) return '' === trim( (string) $response );
        foreach ( $response as $value ) {
            if ( is_array( $value ) && $value ) return false;
            if ( ! is_array( $value ) && '' !== trim( (string) $value ) ) return false;
        }
        return true;
    }

    /**
     * Checks one answer as the server saves it and returns the shape that is stored, or a WP_Error.
     * The files are those the item of the attempt already holds; a preview holds none.
     */
    public static function normalize_response( array $item, $value, array $owned_artifact_ids = [] ) {
        $type = (string) $item['item_type'];
        if ( in_array( $type, [ 'single_choice', 'true_false' ], true ) ) {
            $uuid = is_array( $value ) ? (string) ( $value['selected_option_uuid'] ?? '' ) : (string) $value;
            $allowed = wp_list_pluck( (array) $item['options'], 'option_uuid' );
            if ( ! in_array( $uuid, $allowed, true ) ) return new WP_Error( 'invalid_assessment_response', 'Choose one of the delivered options.', [ 'status' => 400 ] );
            return [ 'selected_option_uuid' => $uuid ];
        }
        if ( 'multiple_response' === $type ) {
            $selected = is_array( $value ) && array_key_exists( 'selected_option_uuids', $value ) ? (array) $value['selected_option_uuids'] : (array) $value;
            $selected = array_values( array_unique( array_map( 'strval', $selected ) ) );
            $allowed = wp_list_pluck( (array) $item['options'], 'option_uuid' );
            if ( array_diff( $selected, $allowed ) ) return new WP_Error( 'invalid_assessment_response', 'One or more selected options were not delivered.', [ 'status' => 400 ] );
            return [ 'selected_option_uuids' => $selected ];
        }
        if ( in_array( $type, [ 'short_answer', 'long_answer' ], true ) ) {
            $text = is_array( $value ) ? (string) ( $value['text'] ?? '' ) : (string) $value;
            $max = 'short_answer' === $type ? 5000 : 100000;
            if ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) > $max : strlen( $text ) > $max ) return new WP_Error( 'assessment_response_too_long', 'The response is too long.', [ 'status' => 400 ] );
            if ( 1 !== preg_match( '//u', $text ) ) return new WP_Error( 'assessment_response_encoding', 'The response must be plain UTF-8 text.', [ 'status' => 400 ] );
            return [ 'text' => $text ];
        }
        if ( 'file_submission' === $type ) {
            $artifacts = is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) ( $value['artifact_ids'] ?? [] ) ) ) ) ) : [];
            $owned = $owned_artifact_ids;
            sort( $artifacts );
            sort( $owned );
            if ( $artifacts !== $owned ) return new WP_Error( 'assessment_artifact_mismatch', 'Only files uploaded to this assignment item may be attached.', [ 'status' => 409 ] );
            return [ 'artifact_ids' => $artifacts ];
        }
        return new WP_Error( 'invalid_assessment_response', 'Unsupported response type.', [ 'status' => 400 ] );
    }

    /**
     * Scores one answer. A choice is right when it names exactly the options marked correct. A written or
     * file answer is for a person to grade, so it scores nothing here.
     *
     * @param array<string,mixed> $item     The item as it is delivered.
     * @param mixed               $response The answer as normalize_response() stores it, or null when unanswered.
     * @return array{outcome: string, points: float}
     */
    public static function score_item( array $item, $response ) {
        if ( ! in_array( (string) $item['item_type'], self::CHOICE_TYPES, true ) ) return [ 'outcome' => 'person', 'points' => 0.0 ];
        if ( self::response_is_empty( $response ) ) return [ 'outcome' => 'unanswered', 'points' => 0.0 ];
        $correct = array_values( array_map( 'strval', wp_list_pluck( array_values( array_filter( (array) $item['options'], static function( $option ) { return ! empty( $option['is_correct'] ); } ) ), 'option_uuid' ) ) );
        sort( $correct );
        $chosen = (array) $response;
        if ( 'multiple_response' === $item['item_type'] ) {
            $selected = array_values( array_map( 'strval', (array) ( $chosen['selected_option_uuids'] ?? [] ) ) );
        } else {
            $selected = empty( $chosen['selected_option_uuid'] ) ? [] : [ (string) $chosen['selected_option_uuid'] ];
        }
        sort( $selected );
        $right = $selected === $correct;
        return [ 'outcome' => $right ? 'right' : 'wrong', 'points' => $right ? (float) ( $item['points'] ?? 0 ) : 0.0 ];
    }

    /**
     * Whether a total meets the pass mark. Nothing possible counts as a pass, as it always has. Both sides are
     * rounded products: as a quotient, 57 points of 100 fall just short of a pass mark of 57 percent.
     */
    public static function passed( float $points_earned, float $points_possible, float $passing_percent ) {
        return $points_possible <= 0 ? true : round( $points_earned * 100, 6 ) >= round( $passing_percent * $points_possible, 6 );
    }

    /**
     * Scores a whole assessment for the preview. `$responses` maps an item to its checked answer, or to null where
     * the learner left it empty. Only the outcome of each item is reported, never what the right answer was.
     */
    public static function summarise( array $items, array $responses, $passing_percent ) {
        $earned = 0.0;
        $possible = 0.0;
        $graded_by_person = false;
        $rows = [];
        foreach ( $items as $item ) {
            $uuid = (string) $item['item_uuid'];
            $scored = self::score_item( $item, $responses[ $uuid ] ?? null );
            $item_points = (float) ( $item['points'] ?? 0 );
            $earned += $scored['points'];
            $possible += $item_points;
            $graded_by_person = $graded_by_person || 'person' === $scored['outcome'];
            $rows[] = [ 'item_uuid' => $uuid, 'outcome' => $scored['outcome'], 'points' => $scored['points'], 'points_possible' => $item_points ];
        }
        return [
            'points_earned' => $earned,
            'points_possible' => $possible,
            'graded_by_person' => $graded_by_person,
            'passed' => $graded_by_person ? null : self::passed( $earned, $possible, (float) $passing_percent ),
            'items' => $rows,
        ];
    }
}
