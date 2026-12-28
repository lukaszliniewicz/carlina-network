<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Typed feature profile and publication-readiness rules. */
final class IARF_LMS_Learning_Profile_Service {
    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new IARF_LMS_Learning_Profile_Repository();
    }

    public static function register_hooks() {
        add_action( 'iarf_lms_course_created', [ __CLASS__, 'seed_created_course' ], 20, 1 );
    }

    public static function seed_created_course( $course_id ) {
        ( new self() )->ensure_default( absint( $course_id ), get_current_user_id() );
    }

    public static function presets() {
        return [
            'content_only' => [
                'label' => 'Content only',
                'description' => 'No participant progress, assessment, grading, or credential UI.',
                'progress_mode' => 'off',
                'quizzes_enabled' => false,
                'assignments_enabled' => false,
                'credential_mode' => 'none',
            ],
            'guided_learning' => [
                'label' => 'Guided learning',
                'description' => 'Show progress without declaring a pass or failure.',
                'progress_mode' => 'informational',
                'quizzes_enabled' => false,
                'assignments_enabled' => false,
                'credential_mode' => 'none',
            ],
            'completion_course' => [
                'label' => 'Completion course',
                'description' => 'Evaluate published requirements; assessments remain optional.',
                'progress_mode' => 'pass_fail',
                'quizzes_enabled' => false,
                'assignments_enabled' => false,
                'credential_mode' => 'completion',
            ],
            'assessed_course' => [
                'label' => 'Assessed course',
                'description' => 'Enable quizzes/tests and optional assignments with achievement eligibility.',
                'progress_mode' => 'pass_fail',
                'quizzes_enabled' => true,
                'assignments_enabled' => true,
                'credential_mode' => 'achievement',
            ],
            'attendance_webinar' => [
                'label' => 'Attendance webinar',
                'description' => 'Use trusted attendance as a passing gate without adding assignments.',
                'progress_mode' => 'pass_fail',
                'quizzes_enabled' => false,
                'assignments_enabled' => false,
                'credential_mode' => 'attendance',
            ],
        ];
    }

    public function ensure_default( $course_id, $user_id = 0 ) {
        if ( ! IARF_LMS_Access_Policy::course( $course_id ) ) {
            return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        }
        return $this->repository->ensure_default( $course_id, $user_id );
    }

    public function get_management_profile( $course_id ) {
        $profile = $this->repository->get( $course_id );
        if ( ! $profile ) $profile = $this->ensure_default( $course_id, 0 );
        if ( is_wp_error( $profile ) ) return $profile;
        return $this->present( $profile, $course_id );
    }

    public function update( $course_id, array $params, $actor_user_id ) {
        global $wpdb;
        $course_id = absint( $course_id );
        $actor_user_id = absint( $actor_user_id );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Access_Policy::can_manage_completion_rules( $course, $actor_user_id ) ) {
            return new WP_Error( 'learning_profile_forbidden', 'You cannot manage the learning design for this item.', [ 'status' => 403 ] );
        }

        $existing = $this->repository->get( $course_id );
        if ( ! $existing ) $existing = $this->repository->ensure_default( $course_id, $actor_user_id );
        if ( is_wp_error( $existing ) ) return $existing;
        $expected_config_revision = absint( $params['expected_config_revision'] ?? 0 );
        if ( ! $expected_config_revision ) {
            return new WP_Error( 'learning_profile_revision_required', 'expected_config_revision is required.', [ 'status' => 400 ] );
        }

        $candidate = array_merge( $existing, $this->sanitize_update( $params ) );
        $shape_issues = $this->validate_shape( $candidate );
        if ( $shape_issues ) {
            return new WP_Error( 'invalid_learning_profile', 'The learning profile contains invalid or incompatible settings.', [ 'status' => 400, 'issues' => $shape_issues ] );
        }

        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'learning_profile_unavailable', 'Learning profile updates are temporarily unavailable.', [ 'status' => 503 ] );
        }
        try {
            $locked = $this->repository->get( $course_id, true );
            if ( ! $locked || (int) $locked['config_revision'] !== $expected_config_revision ) {
                $wpdb->query( 'ROLLBACK' );
                return new WP_Error( 'learning_profile_revision_conflict', 'The learning profile changed in another editor. Reload and try again.', [ 'status' => 409, 'current' => $locked ] );
            }

            if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
                $localization = new IARF_LMS_Localization_Service();
                $revision_check = $localization->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, true );
                if ( is_wp_error( $revision_check ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $revision_check;
                }
            } else {
                $current_revision = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
                    $course_id
                ) );
                if ( $current_revision !== absint( $params['expected_revision'] ?? 0 ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return new WP_Error( 'revision_conflict', 'The item changed in another editor. Reload and try again.', [ 'status' => 409, 'content_revision' => $current_revision ] );
                }
            }

            $saved = $this->repository->update_locked( $course_id, array_merge( $candidate, [ 'updated_by' => $actor_user_id ] ), $expected_config_revision );
            if ( is_wp_error( $saved ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $saved;
            }
            if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
                $content_revision = ( new IARF_LMS_Localization_Service() )->touch_course( $course_id, 'dirty' );
                if ( is_wp_error( $content_revision ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    return $content_revision;
                }
            } else {
                if ( false === $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}iarf_lms_courses SET content_revision = content_revision + 1, publication_state = 'draft', updated_at = UTC_TIMESTAMP() WHERE id = %d",
                    $course_id
                ) ) ) {
                    throw new RuntimeException( 'Could not advance the item revision.' );
                }
                $content_revision = (int) $wpdb->get_var( $wpdb->prepare( "SELECT content_revision FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) );
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the learning profile update.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'learning_profile_save_failed', $error->getMessage(), [ 'status' => 500 ] );
        }

        IARF_LMS_Learning_Audit_Service::record(
            'learning_profile_changed',
            $course_id,
            'learning_profile',
            $course_id,
            [ 'config_revision' => (int) $saved['config_revision'] ],
            (string) ( $params['reason'] ?? '' ),
            $existing,
            $saved,
            $actor_user_id
        );
        $result = $this->present( $saved, $course_id );
        $result['content_revision'] = (int) $content_revision;
        return $result;
    }

    public function validate_for_publication( $course_id, $profile = null ) {
        $profile = $profile ?: $this->repository->get( $course_id );
        if ( ! $profile ) {
            return [ [ 'path' => '/learning_profile', 'code' => 'learning_profile_missing', 'message' => 'The item has no learning profile.' ] ];
        }
        $issues = $this->validate_shape( $profile );
        $readiness = $this->readiness( $profile, $course_id );
        return array_merge( $issues, $readiness['errors'] );
    }

    public function snapshot( $course_id, $read_only = false, &$would_create = false ) {
        global $wpdb;
        if ( $read_only && ! $this->repository->is_available() ) {
            return new WP_Error( 'learning_profile_schema_unavailable', 'Learning profile storage is not available.', [ 'status' => 503 ] );
        }
        $profile = $this->repository->get( $course_id );
        if ( $read_only && ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'learning_profile_read_failed', 'Learning profile storage could not be read.', [ 'status' => 503 ] );
        }
        if ( ! $profile && $read_only ) {
            $would_create = true;
            // Mirror ensure_default() in memory for a pure publication preview.
            $profile = [
                'progress_mode' => 'off', 'quizzes_enabled' => 0,
                'assignments_enabled' => 0, 'credential_mode' => 'none',
                'certificate_template_id' => 0, 'config_revision' => 1,
            ];
        } elseif ( ! $profile ) {
            $profile = $this->repository->ensure_default( $course_id, 0 );
        }
        if ( is_wp_error( $profile ) ) return $profile;
        return [
            'progress_mode' => $profile['progress_mode'],
            'quizzes_enabled' => (bool) $profile['quizzes_enabled'],
            'assignments_enabled' => (bool) $profile['assignments_enabled'],
            'credential_mode' => $profile['credential_mode'],
            'certificate_template_id' => (int) $profile['certificate_template_id'],
            'config_revision' => (int) $profile['config_revision'],
        ];
    }

    public function backfill() {
        global $wpdb;
        if ( ! $this->repository->is_available() ) return new WP_Error( 'learning_profile_schema_unavailable', 'Learning profile storage is not available.' );
        $course_ids = (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}iarf_lms_courses ORDER BY id ASC" );
        $created = 0;
        foreach ( $course_ids as $course_id ) {
            $before = $this->repository->get( (int) $course_id );
            $result = $this->repository->ensure_default( (int) $course_id, 0 );
            if ( is_wp_error( $result ) ) return $result;
            if ( ! $before ) $created++;
        }
        return [ 'courses' => count( $course_ids ), 'profiles_created' => $created ];
    }

    private function present( array $profile, $course_id ) {
        $profile['presets'] = self::presets();
        $profile['readiness'] = $this->readiness( $profile, $course_id );
        return $profile;
    }

    private function sanitize_update( array $params ) {
        $result = [];
        foreach ( [ 'progress_mode', 'credential_mode' ] as $field ) {
            if ( array_key_exists( $field, $params ) ) $result[ $field ] = sanitize_key( (string) $params[ $field ] );
        }
        foreach ( [ 'quizzes_enabled', 'assignments_enabled' ] as $field ) {
            if ( array_key_exists( $field, $params ) ) $result[ $field ] = ! empty( $params[ $field ] );
        }
        if ( array_key_exists( 'certificate_template_id', $params ) ) $result['certificate_template_id'] = absint( $params['certificate_template_id'] );
        return $result;
    }

    private function validate_shape( array $profile ) {
        $issues = [];
        if ( ! in_array( $profile['progress_mode'] ?? '', [ 'off', 'informational', 'pass_fail' ], true ) ) {
            $issues[] = [ 'path' => '/progress_mode', 'code' => 'invalid_progress_mode', 'message' => 'Choose off, informational, or pass/fail progress.' ];
        }
        if ( ! in_array( $profile['credential_mode'] ?? '', [ 'none', 'attendance', 'completion', 'achievement' ], true ) ) {
            $issues[] = [ 'path' => '/credential_mode', 'code' => 'invalid_credential_mode', 'message' => 'Choose no credential, attendance, completion, or achievement.' ];
        }
        if ( 'none' !== ( $profile['credential_mode'] ?? 'none' ) && 'pass_fail' !== ( $profile['progress_mode'] ?? '' ) ) {
            $issues[] = [ 'path' => '/progress_mode', 'code' => 'credential_requires_pass_fail', 'message' => 'Credentials require pass/fail completion.' ];
        }
        if ( 'achievement' === ( $profile['credential_mode'] ?? '' ) && empty( $profile['quizzes_enabled'] ) && empty( $profile['assignments_enabled'] ) ) {
            $issues[] = [ 'path' => '/credential_mode', 'code' => 'achievement_requires_assessment', 'message' => 'Achievement credentials require quizzes/tests or assignments.' ];
        }
        return $issues;
    }

    private function readiness( array $profile, $course_id ) {
        global $wpdb;
        $errors = [];
        $warnings = [];
        $credential_mode = (string) ( $profile['credential_mode'] ?? 'none' );
        if ( 'none' !== $credential_mode && empty( $profile['certificate_template_id'] ) ) {
            $errors[] = [ 'path' => '/certificate_template_id', 'code' => 'certificate_template_required', 'message' => 'Choose a certificate template before publication: in Certificates, publish one and select "Use for this course".' ];
        } elseif ( 'none' !== $credential_mode ) {
            $template_table = $wpdb->prefix . 'iarf_lms_certificate_templates';
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $template_table ) ) !== $template_table ) {
                $errors[] = [ 'path' => '/certificate_template_id', 'code' => 'certificate_schema_unavailable', 'message' => 'Certificate storage is not available until the controlled LMS migration is complete.' ];
            } else {
                $published_template = (int) $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$template_table} WHERE id=%d AND status='published'",
                    absint( $profile['certificate_template_id'] )
                ) );
                if ( ! $published_template ) $errors[] = [ 'path' => '/certificate_template_id', 'code' => 'published_certificate_template_required', 'message' => 'The selected certificate template must be published.' ];
            }
        }

        $rules_table = $wpdb->prefix . 'iarf_lms_completion_rule_sets';
        $rules = '';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rules_table ) ) === $rules_table ) {
            $rules = (string) $wpdb->get_var( $wpdb->prepare(
                "SELECT rules FROM {$rules_table} WHERE course_id = %d AND state IN ('draft','published') ORDER BY state = 'draft' DESC, revision_number DESC LIMIT 1",
                absint( $course_id )
            ) );
        }
        if ( 'pass_fail' === ( $profile['progress_mode'] ?? '' ) && '' === $rules ) {
            $errors[] = [ 'path' => '/completion_rules', 'code' => 'completion_rules_required', 'message' => 'Define at least one passing requirement before publication.' ];
        }
        if ( 'attendance' === $credential_mode && false === strpos( $rules, 'attendance_minutes' ) ) {
            $errors[] = [ 'path' => '/completion_rules', 'code' => 'attendance_gate_required', 'message' => 'Attendance credentials require a trusted attendance-minutes rule.' ];
        }
        if ( 'achievement' === $credential_mode && false === strpos( $rules, 'assessment_placement_passed' ) && false === strpos( $rules, 'assignment_placement_graded' ) ) {
            $errors[] = [ 'path' => '/completion_rules', 'code' => 'achievement_gate_required', 'message' => 'Achievement credentials require a passing assessment or graded assignment rule.' ];
        }
        if ( ! empty( $profile['assignments_enabled'] ) ) {
            $assessment_table = $wpdb->prefix . 'iarf_lms_assessments';
            $item_table = $wpdb->prefix . 'iarf_lms_assessment_items';
            $placement_table = $wpdb->prefix . 'iarf_lms_assessment_placements';
            $tables_ready = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $assessment_table ) ) === $assessment_table
                && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $item_table ) ) === $item_table
                && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $placement_table ) ) === $placement_table;
            $file_items = $tables_ready ? (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(DISTINCT i.id) FROM {$item_table} i INNER JOIN {$assessment_table} a ON a.id=i.assessment_id INNER JOIN {$placement_table} p ON p.assessment_id=a.id AND p.course_id=a.course_id AND p.status<>'retired' WHERE a.course_id=%d AND a.status<>'retired' AND i.item_type='file_submission'",
                absint( $course_id )
            ) ) : 0;
            if ( $file_items && ! has_filter( 'iarf_lms_assessment_artifact_scan' ) ) {
                $errors[] = [ 'path' => '/assignments', 'code' => 'assignment_scanner_required', 'message' => 'File-submission assignments require a configured malware scanner before publication.' ];
            }
        }
        if ( 'off' === ( $profile['progress_mode'] ?? '' ) && ( ! empty( $profile['quizzes_enabled'] ) || ! empty( $profile['assignments_enabled'] ) ) ) {
            $warnings[] = [ 'path' => '/progress_mode', 'code' => 'assessment_without_progress', 'message' => 'Activities can be delivered, but they will not contribute to an overall completion result.' ];
        }
        return [
            'valid_for_publication' => empty( $errors ),
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }
}
