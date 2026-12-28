<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Contextual course/session/occurrence placement use cases. */
final class IARF_LMS_Assessment_Placement_Service {
    private $repository;
    private $assessment_service;

    public function __construct( $repository = null, $assessment_service = null ) {
        $this->repository = $repository ?: new IARF_LMS_Assessment_Repository();
        $this->assessment_service = $assessment_service ?: new IARF_LMS_Assessment_Service( $this->repository );
    }

    public function list_management( $course_id, $include_retired = false ) {
        global $wpdb;
        $placements = $this->repository->list_placements( $course_id, $include_retired );
        $scope_ids = array_values( array_unique( array_filter( array_map( static function( $placement ) {
            return (int) ( $placement['scope_id'] ?? 0 );
        }, $placements ) ) ) );
        $scopes = [];
        if ( $scope_ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $scope_ids ), '%d' ) );
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id,parent_id,title,start_date FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id=%d AND id IN ({$placeholders})",
                absint( $course_id ),
                ...$scope_ids
            ), ARRAY_A );
            foreach ( (array) $rows as $row ) $scopes[ (int) $row['id'] ] = $row;
        }
        foreach ( $placements as &$placement ) {
            $placement = $this->answer( $placement );
            $placement['scope'] = $scopes[ (int) $placement['scope_id'] ] ?? null;
        }
        unset( $placement );
        return [ 'placements' => $placements ];
    }

    public function create( $course_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->course_for_management( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $placement = $this->normalize( $params, null );
        if ( is_wp_error( $placement ) ) return $placement;
        $assessment = $this->repository->get_assessment( $course_id, $placement['assessment_id'] );
        if ( ! $assessment || 'retired' === $assessment['status'] ) return new WP_Error( 'assessment_not_found', 'Choose an active assessment that belongs to this item.', [ 'status' => 400 ] );
        $valid = $this->assessment_service->validate_placement( $course_id, $placement );
        if ( is_wp_error( $valid ) ) return $valid;
        $expected_revision = absint( $params['expected_revision'] ?? 0 );
        if ( ! $expected_revision ) return new WP_Error( 'revision_required', 'expected_revision is required.', [ 'status' => 400 ] );

        $wpdb->query( 'START TRANSACTION' );
        try {
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            $placement_id = $this->repository->insert_placement( $course_id, $placement, $actor_user_id );
            if ( ! $placement_id ) throw new RuntimeException( 'Could not create the assessment placement.' );
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment placement.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_placement_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        $created = $this->repository->get_placement( $course_id, $placement_id );
        IARF_LMS_Learning_Audit_Service::record( 'assessment_placement_created', $course_id, 'assessment_placement', $placement_id, [], '', [], $created, $actor_user_id );
        return [ 'content_revision' => (int) $content_revision ] + $this->answer( $created );
    }

    public function update( $course_id, $placement_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course = $this->course_for_management( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $existing = $this->repository->get_placement( $course_id, $placement_id );
        if ( ! $existing ) return new WP_Error( 'assessment_placement_not_found', 'Assessment placement not found.', [ 'status' => 404 ] );
        if ( 'retired' === $existing['status'] ) return new WP_Error( 'assessment_placement_retired', 'Retired placements cannot be edited.', [ 'status' => 409 ] );
        $expected_config_revision = absint( $params['expected_config_revision'] ?? 0 );
        $expected_revision = absint( $params['expected_revision'] ?? 0 );
        if ( ! $expected_config_revision || ! $expected_revision ) return new WP_Error( 'revision_required', 'expected_revision and expected_config_revision are required.', [ 'status' => 400 ] );
        $placement = $this->normalize( $params, $existing );
        if ( is_wp_error( $placement ) ) return $placement;
        $assessment = $this->repository->get_assessment( $course_id, $placement['assessment_id'] );
        if ( ! $assessment || 'retired' === $assessment['status'] ) return new WP_Error( 'assessment_not_found', 'Choose an active assessment that belongs to this item.', [ 'status' => 400 ] );
        $valid = $this->assessment_service->validate_placement( $course_id, $placement );
        if ( is_wp_error( $valid ) ) return $valid;

        $wpdb->query( 'START TRANSACTION' );
        try {
            $locked = $this->repository->get_placement( $course_id, $placement_id, true );
            if ( ! $locked || (int) $locked['config_revision'] !== $expected_config_revision ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'assessment_placement_revision_conflict', 'This placement changed in another editor. Reload and try again.', [ 'status' => 409, 'current' => $locked ? $this->answer( $locked ) : null ] );
            }
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            if ( ! $this->repository->update_placement( $placement_id, $placement, $expected_config_revision ) ) throw new RuntimeException( 'Could not advance the placement revision.' );
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the assessment placement.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_placement_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        $saved = $this->repository->get_placement( $course_id, $placement_id );
        IARF_LMS_Learning_Audit_Service::record( 'assessment_placement_changed', $course_id, 'assessment_placement', $placement_id, [ 'config_revision' => (int) $saved['config_revision'] ], (string) ( $params['reason'] ?? '' ), $existing, $saved, $actor_user_id );
        return [ 'content_revision' => (int) $content_revision ] + $this->answer( $saved );
    }

    public function retire_or_delete( $course_id, $placement_id, $expected_revision, $actor_user_id ) {
        global $wpdb;
        $course = $this->course_for_management( $course_id, $actor_user_id );
        if ( is_wp_error( $course ) ) return $course;
        $existing = $this->repository->get_placement( $course_id, $placement_id );
        if ( ! $existing ) return new WP_Error( 'assessment_placement_not_found', 'Assessment placement not found.', [ 'status' => 404 ] );
        $retire = 'active' === (string) $existing['status'] || $this->repository->placement_attempt_count( $placement_id ) > 0;
        $wpdb->query( 'START TRANSACTION' );
        try {
            $check = $this->assert_course_revision( $course_id, $expected_revision, true );
            if ( is_wp_error( $check ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $check;
            }
            $removed = $retire
                ? $this->repository->retire_placement( $course_id, $placement_id )
                : $this->repository->delete_placement( $course_id, $placement_id );
            if ( ! $removed ) throw new RuntimeException( 'Could not remove the assessment placement.' );
            $content_revision = $this->touch_course( $course_id );
            if ( is_wp_error( $content_revision ) ) throw new RuntimeException( $content_revision->get_error_message() );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the placement removal.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assessment_placement_remove_failed', $error->getMessage(), [ 'status' => 500 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( $retire ? 'assessment_placement_retired' : 'assessment_placement_deleted', $course_id, 'assessment_placement', $placement_id, [], '', $existing, [], $actor_user_id );
        return [ 'success' => true, 'retired' => $retire, 'content_revision' => (int) $content_revision ];
    }

    /** A placement as it is sent: its dates name their time zone, which the stored ones (UTC) do not. */
    private function answer( array $placement ): array {
        foreach ( [ 'available_at', 'due_at' ] as $field ) $placement[ $field ] = IARF_LMS_Assessment_Service::rfc3339( $placement[ $field ] ?? '' );
        return $placement;
    }

    private function normalize( array $params, $existing ) {
        $base = is_array( $existing ) ? $existing : [];
        // A date that is sent replaces the stored one, and null or '' clears it; a date that is not sent is kept.
        $available = $this->parse_utc( array_key_exists( 'available_at', $params ) ? $params['available_at'] : ( $base['available_at'] ?? '' ) );
        if ( is_wp_error( $available ) ) return $available;
        $due = $this->parse_utc( array_key_exists( 'due_at', $params ) ? $params['due_at'] : ( $base['due_at'] ?? '' ) );
        if ( is_wp_error( $due ) ) return $due;
        // With no mode sent, a date change decides it: absolute while either date is set, inherited otherwise.
        if ( isset( $params['availability_mode'] ) ) {
            $availability_mode = sanitize_key( (string) $params['availability_mode'] );
        } elseif ( array_key_exists( 'available_at', $params ) || array_key_exists( 'due_at', $params ) ) {
            $availability_mode = ( $available || $due ) ? 'absolute' : 'inherited';
        } else {
            $availability_mode = sanitize_key( (string) ( $base['availability_mode'] ?? 'inherited' ) );
        }
        if ( ! in_array( $availability_mode, [ 'inherited', 'absolute' ], true ) ) return new WP_Error( 'invalid_availability_mode', 'Choose inherited or absolute availability. Relative offsets are reserved for a later migration.', [ 'status' => 400 ] );
        $policy = array_key_exists( 'attempt_policy_override', $params ) ? (array) $params['attempt_policy_override'] : (array) ( $base['attempt_policy_override'] ?? [] );
        $override = [];
        if ( array_key_exists( 'max_attempts', $policy ) ) $override['max_attempts'] = max( 1, min( 100, (int) $policy['max_attempts'] ) );
        if ( array_key_exists( 'passing_percent', $policy ) ) $override['passing_percent'] = max( 0, min( 100, (float) $policy['passing_percent'] ) );
        if ( array_key_exists( 'time_limit_minutes', $policy ) ) $override['time_limit_minutes'] = max( 0, min( 1440, (int) $policy['time_limit_minutes'] ) );
        if ( ! empty( $policy['scoring_strategy'] ) && in_array( $policy['scoring_strategy'], [ 'highest', 'latest' ], true ) ) $override['scoring_strategy'] = $policy['scoring_strategy'];
        $completion_contribution = sanitize_key( (string) ( $params['completion_contribution'] ?? $base['completion_contribution'] ?? 'none' ) );
        if ( ! in_array( $completion_contribution, [ 'none', 'attempted', 'passed', 'graded' ], true ) ) $completion_contribution = 'none';
        return [
            'assessment_id' => absint( $params['assessment_id'] ?? $base['assessment_id'] ?? 0 ),
            'scope_type' => sanitize_key( (string) ( $params['scope_type'] ?? $base['scope_type'] ?? 'course' ) ),
            'scope_id' => absint( $params['scope_id'] ?? $base['scope_id'] ?? 0 ),
            'required' => array_key_exists( 'required', $params ) ? ! empty( $params['required'] ) : ! empty( $base['required'] ),
            'sort_order' => (int) ( $params['sort_order'] ?? $base['sort_order'] ?? 0 ),
            'availability_mode' => $availability_mode,
            'available_at' => $available,
            'due_at' => $due,
            'attempt_policy_override' => $override,
            'completion_contribution' => $completion_contribution,
        ];
    }

    private function course_for_management( $course_id, $actor_user_id ) {
        $course = IARF_LMS_Access_Policy::course( absint( $course_id ) );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_assessments( $course, absint( $actor_user_id ) ) ) return new WP_Error( 'assessment_placement_forbidden', 'You cannot manage assessment placements for this item.', [ 'status' => 403 ] );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessment_placements', $course_id ) ) return new WP_Error( 'assessment_placements_disabled', 'Assessment placements are not enabled for this item.', [ 'status' => 503 ] );
        return $course;
    }

    private function parse_utc( $value ) {
        if ( null === $value || '' === trim( (string) $value ) ) return '';
        try {
            $date = new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Throwable $error ) {
            return new WP_Error( 'invalid_datetime', 'Availability and due dates must be valid date/time values.', [ 'status' => 400 ] );
        }
    }

    private function assert_course_revision( $course_id, $expected_revision, $lock ) {
        global $wpdb;
        if ( class_exists( 'IARF_LMS_Localization_Service' ) ) return ( new IARF_LMS_Localization_Service() )->assert_expected_revision( $course_id, $expected_revision, $lock );
        $suffix = $lock ? ' FOR UPDATE' : '';
        $current = (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d{$suffix}", $course_id ) );
        return $current === (int) $expected_revision ? true : new WP_Error( 'revision_conflict', 'The item changed in another editor. Reload and try again.', [ 'status' => 409, 'content_revision' => $current ] );
    }

    private function touch_course( $course_id ) {
        global $wpdb;
        if ( class_exists( 'IARF_LMS_Localization_Service' ) ) return ( new IARF_LMS_Localization_Service() )->touch_course( $course_id, 'dirty' );
        if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_courses SET content_revision=content_revision+1,publication_state='draft',updated_at=UTC_TIMESTAMP() WHERE id=%d", $course_id ) ) ) return new WP_Error( 'revision_update_failed', 'Could not advance the item revision.', [ 'status' => 500 ] );
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", $course_id ) );
    }
}
