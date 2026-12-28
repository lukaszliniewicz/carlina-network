<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $relative ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $relative );
    if ( false === $contents ) {
        fwrite( STDERR, "Learning Operations contract failed: cannot read {$relative}\n" );
        exit( 1 );
    }
    return $contents;
};
$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Learning Operations contract failed: {$message}\n" );
        exit( 1 );
    }
};

$installer = $read( 'wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );
$flags = $read( 'wp-content/plugins/iarf-network/inc/lms/learning/class-learning-feature-gate.php' );
$migration = $read( 'wp-content/plugins/iarf-network/inc/lms/class-lms-learning-migration-command.php' );
$routes = $read( 'wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$policy = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php' );
$staff = $read( 'wp-content/plugins/iarf-network/inc/lms/staff/class-course-staff-service.php' );
$events = $read( 'wp-content/plugins/iarf-network/inc/lms/learning/class-learning-event-service.php' );
$rollups = $read( 'wp-content/plugins/iarf-network/inc/lms/learning/class-learning-rollup-service.php' );
$learning = $read( 'wp-content/plugins/iarf-network/inc/lms/learning/class-learning-repository.php' );
$assessment_rollup = $read( 'wp-content/plugins/iarf-network/inc/lms/learning/class-learning-assessment-rollup.php' );
$lms_loader = $read( 'wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
$assessments = $read( 'wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php' );
$attempts = $read( 'wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php' );
$grading = $read( 'wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-grading-service.php' );
$artifacts = $read( 'wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-artifact-service.php' );
$completion = $read( 'wp-content/plugins/iarf-network/inc/lms/completion/class-completion-rule-service.php' );
$certificates = $read( 'wp-content/plugins/iarf-network/inc/lms/certificates/class-certificate-service.php' );
$publication = $read( 'wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$route_inventory = json_decode(
    $read( 'wp-content/plugins/iarf-network/config/route-policy-inventory.json' ),
    true,
    512,
    JSON_THROW_ON_ERROR
);

$required_tables = [
    'iarf_lms_course_staff', 'iarf_lms_learning_profiles', 'iarf_lms_learning_events',
    'iarf_lms_learner_item_progress', 'iarf_lms_learner_media_progress', 'iarf_lms_participant_rollups',
    'iarf_lms_course_daily_rollups', 'iarf_lms_assessments', 'iarf_lms_assessment_items',
    'iarf_lms_assessment_item_options', 'iarf_lms_assessment_revisions', 'iarf_lms_assessment_placements',
    'iarf_lms_assessment_attempts', 'iarf_lms_assessment_responses', 'iarf_lms_assessment_artifacts',
    'iarf_lms_assessment_rubric_scores', 'iarf_lms_completion_rule_sets', 'iarf_lms_certificate_templates',
    'iarf_lms_certificate_awards', 'iarf_lms_learning_audit_events',
];
foreach ( $required_tables as $table ) $assert( false !== strpos( $installer, $table ), "missing additive table {$table}" );
preg_match( "/private const DB_VERSION = '([^']+)'/", $installer, $schema_version );
$assert( ! empty( $schema_version[1] ) && version_compare( $schema_version[1], '1.13.7', '>=' ), 'schema version predates learning operations DDL' );
$assert( false !== strpos( $installer, 'KEY content_hash (attempt_id, sha256)' ), 'artifact content lookup is missing' );
$assert( false === strpos( $installer, 'UNIQUE KEY content_hash (attempt_id, sha256)' ), 'soft-deleted artifacts still prevent a legitimate re-upload' );
$assert( false !== strpos( $installer, 'ensure_assessment_artifact_content_index' ), 'controlled upgrade does not repair the artifact lookup index' );
$assert( false !== strpos( $installer, "update_option( 'iarf_lms_legacy_assessment_opt_out'" ) && false !== strpos( $installer, "'fresh_install' => true" ), 'fresh installs do not record the empty legacy assessment cohort' );

foreach ( [ 'course_staff', 'learning_profiles', 'learning_events', 'learning_rollups', 'management_workspace', 'assessments', 'assessment_placements', 'learner_course_work', 'assignments', 'completion_engine', 'certificates' ] as $feature ) {
    $assert( false !== strpos( $flags, "'{$feature}'" ), "missing feature gate {$feature}" );
}
$assert( false !== strpos( $flags, "get_option( \"iarf_lms_{\$feature}_enabled\", '0' )" ), 'new modules are not globally dark by default' );
$assert( false !== strpos( $flags, "'1.13.2', '>='" ) && false !== strpos( $flags, 'iarf_lms_learning_migration_pending' ), 'feature gates do not fail closed around migration state' );
$assert( false !== strpos( $migration, 'preflight' ) && false !== strpos( $migration, 'apply' ) && false !== strpos( $migration, 'verify' ), 'controlled migration phases are incomplete' );
$assert( false !== strpos( $migration, "empty( \$assoc_args['yes'] )" ), 'migration apply lacks explicit confirmation' );
$assert( false !== strpos( $migration, 'the Learning Operations migration is still marked pending' ), 'migration verification can pass while the runtime gate remains pending' );
$assert( false !== strpos( $migration, 'iarf_lms_legacy_assessment_opt_out' ) && false !== strpos( $migration, 'apply_legacy_assessment_opt_out' ), 'migration does not record the one-time legacy assessment opt-out' );
$assert( false !== strpos( $migration, 'p.quizzes_enabled=0,p.assignments_enabled=0' ) && false !== strpos( $migration, "'enabled_after' => \$enabled_after" ), 'legacy courses are not explicitly migrated with quizzes and assignments disabled' );
$assert( false !== strpos( $migration, 'the one-time legacy quiz and assignment opt-out is not verified' ), 'migration verification can pass without proving the legacy opt-out' );
$assert( false !== strpos( $migration, 'recompute_evidence_rollup' ) && false !== strpos( $migration, 'evaluate_learner' ) && false !== strpos( $migration, 'recompute_daily_rollup' ), 'rollup rebuild does not restore all derived read models' );

foreach ( [ 'can_manage_course_staff', 'can_manage_assessments', 'can_view_learning_analytics', 'can_view_participant_identity', 'can_grade_assessments', 'can_manage_completion_rules', 'can_manage_certificates' ] as $capability ) {
    $assert( false !== strpos( $policy, "function {$capability}" ), "missing server capability {$capability}" );
    $assert( false !== strpos( $staff, "'{$capability}'" ), "staff presets omit {$capability}" );
}
$assert( false !== strpos( $staff, 'last_course_manager' ) && false !== strpos( $staff, 'active_manager_count' ), 'the final course manager can be removed accidentally' );
$assert( false !== strpos( $routes, "'/courses/(?P<id>\\d+)/management/participants'" ), 'private participant analytics route is missing' );
$query_service = $read( 'wp-content/plugins/iarf-network/inc/lms/learning/class-learning-query-service.php' );
$assert( false !== strpos( $query_service, '! IARF_LMS_Access_Policy::can_view_learning_analytics' ) && false !== strpos( $query_service, '|| ! IARF_LMS_Access_Policy::can_view_participant_identity' ), 'identified participant detail does not require both analytics and identity authority' );
$assert( false !== strpos( $routes, "'/courses/(?P<id>\\d+)/course-work'" ) && false !== strpos( $routes, 'is_user_logged_in()' ), 'learner Course Work is not account-bound' );
$assert( false !== strpos( $routes, "'/certificates/verify/(?P<public_code>[a-f0-9]{32})'" ) && false !== strpos( $routes, "'permission_callback' => '__return_true'" ), 'public certificate verification route is missing' );

$learning_controller_prefixes = [
    'IARF_LMS_Course_Staff_Controller::',
    'IARF_LMS_Learning_Profile_Controller::',
    'IARF_LMS_Learning_Event_Controller::',
    'IARF_LMS_Learning_Query_Controller::',
    'IARF_LMS_Assessment_Controller::',
    'IARF_LMS_Assessment_Placement_Controller::',
    'IARF_LMS_Assessment_Attempt_Controller::',
    'IARF_LMS_Assessment_Artifact_Controller::',
    'IARF_LMS_Assessment_Grading_Controller::',
    'IARF_LMS_Completion_Rule_Controller::',
    'IARF_LMS_Certificate_Controller::',
];
$learning_policy_entries = array_values( array_filter(
    (array) ( $route_inventory['routes'] ?? [] ),
    static function ( array $entry ) use ( $learning_controller_prefixes ): bool {
        $callback = (string) ( $entry['callback'] ?? '' );
        foreach ( $learning_controller_prefixes as $prefix ) {
            if ( str_starts_with( $callback, $prefix ) ) return true;
        }
        return false;
    }
) );
$assert( count( $learning_policy_entries ) === 54, 'the fail-closed REST policy inventory does not cover all 54 Learning Operations handlers' );
foreach ( $learning_policy_entries as $entry ) {
    $path = (string) ( $entry['path'] ?? '' );
    if ( str_starts_with( $path, '/iarf-lms/v1/certificates/verify/' ) ) {
        $assert(
            ( $entry['auth_class'] ?? '' ) === 'public'
                && ( $entry['data_class'] ?? '' ) === 'public'
                && ( $entry['projection'] ?? '' ) === 'generic.public',
            'public certificate verification is not explicitly public-data classified'
        );
        continue;
    }
    $expected_scope = str_contains( $path, '/management/' ) ? 'course_management' : 'course_participant';
    $assert(
        ( $entry['auth_class'] ?? '' ) === 'relationship'
            && ( $entry['resource']['type'] ?? '' ) === 'course'
            && ( $entry['resource']['resolver'] ?? '' ) === 'course:id'
            && ( $entry['resource']['scope'] ?? '' ) === $expected_scope
            && ( $entry['cache_policy'] ?? '' ) === 'no-store',
        "Learning Operations route {$path} is not course-scoped, fail-closed, and non-storable"
    );
}

$assert( false !== strpos( $events, 'private const MAX_BATCH = 20' ) && false !== strpos( $events, 'private const MAX_BODY_BYTES = 65536' ), 'learning event ingestion is not bounded' );
$assert( false !== strpos( $events, 'MAX_HEARTBEAT_MS' ) && false !== strpos( $events, '$plausible_media_ms' ), 'client playback time is not server-clamped' );
$assert( false !== strpos( $events, 'enrollment( $course_id, $user_id, true )' ) && false !== strpos( $events, "START TRANSACTION" ), 'learning event ownership is not evaluated under an enrollment lock' );
$assert( false !== strpos( $events, 'learning_event_attempt_mismatch' ) && false !== strpos( $events, "user_id = %d" ), 'attempt telemetry is not learner-bound' );
$assert( false !== strpos( $events, 'coverage_bits' ) && false !== strpos( $events, 'BUCKET_SECONDS' ), 'unique timeline coverage cannot be rebuilt' );
$assert( false !== strpos( $events, 'IARF_LMS_Learning_Rollup_Service::enqueue' ) && false === strpos( $events, 'recompute_daily_rollup' ), 'telemetry requests synchronously aggregate dashboard rollups' );
$assert( false !== strpos( $rollups, 'iarf_notification_schedule_action' ) && false !== strpos( $rollups, 'PARTICIPANT_HOOK' ) && false !== strpos( $rollups, 'DAILY_HOOK' ), 'rollups are not debounced into separate participant and course/day jobs' );

$assert( false !== strpos( $assessments, "private const EVALUATION_MODES = [ 'graded', 'pass_fail' ]" ), 'assessments do not model graded and simple pass/fail evaluation explicitly' );
$assert( false !== strpos( $assessments, "'pass_fail' === \$settings['evaluation_mode'] ? 1" ) && false !== strpos( $assessments, 'pass_fail_rubric_not_supported' ), 'pass/fail authoring still exposes hidden weighting or rubrics' );
$assert( false !== strpos( $attempts, "unset( \$option['is_correct']" ) || false !== strpos( $attempts, "'option_uuid' => (string) \$option['option_uuid']" ), 'learner projection contract is missing' );
$assert( false !== strpos( $attempts, "'never' !== \$feedback_mode" ) && false !== strpos( $attempts, "'points_earned' => \$show_points ?" ), 'feedback visibility does not honor the published policy' );
$assert( false !== strpos( $attempts, 'expected_revision' ) && false !== strpos( $attempts, 'attempt_revision_conflict' ), 'attempt writes are not optimistic-concurrency guarded' );
$assert( false !== strpos( $attempts, "Active enrolment is required for Course Work" ) && false !== strpos( $attempts, "is_network_member( \$user_id )" ), 'Course Work discovery is not restricted to approved enrolled participants' );
$assert( false !== strpos( $routes, "/management/grading/attempts/(?P<attempt_id>\\d+)/finalize" ), 'explicit grade finalization route is missing' );
$assert( false !== strpos( $grading, "'status' => 'needs_grading'" ) && false !== strpos( $grading, "'grading_status' => 'draft'" ), 'saving a grading draft still finalizes participant results' );
$assert( false !== strpos( $grading, 'public function finalize' ) && false !== strpos( $grading, "'assessment_grade_finalized'" ), 'grade finalization is not an audited revision-checked transaction' );
$assert( false !== strpos( $grading, 'pass_decision_required' ) && false !== strpos( $grading, 'pass_fail_points_not_supported' ), 'manual pass/fail review can silently become point grading or finalize without a decision' );
$assert( false !== strpos( $grading, "'evaluation_mode' => \$pass_fail ? 'pass_fail' : 'graded'" ), 'the finalized pass/fail decision is not captured in the audit event' );
// Delivered-level authority and numeric rubric validation are exercised by
// lms_assessment_evaluation_mode_test.php rather than a cast-expression recipe.
$assert( false !== strpos( $attempts, 'function result_released' ) && false !== strpos( $attempts, "[ 'auto_graded', 'graded', 'returned' ]" ), 'finalising a grade does not release the result to the participant' );
$assert( false !== strpos( $attempts, "'returned' === \$attempt['status'] && 'never' !== \$feedback_mode" ), 'written feedback is exposed before explicit return' );
$assert( false !== strpos( $artifacts, "'visibility' => 'user_private'" ) && false !== strpos( $artifacts, 'is_uploaded_file' ) && false !== strpos( $artifacts, 'hash_file' ), 'assignment artifacts are not private and content-validated' );
$assert( false !== strpos( $artifacts, "has_filter( 'iarf_lms_assessment_artifact_scan' )" ) && false !== strpos( $artifacts, "'clean' !== \$status" ), 'assignment uploads do not fail closed around malware scanning' );
$assert( substr_count( $artifacts, 'find_by_hash' ) >= 2 && substr_count( $artifacts, 'list_for_item' ) >= 2, 'concurrent artifact uploads can bypass duplicate or file-count checks' );
$assert( false !== strpos( $assessment_rollup, "\$attempt_snapshot['policy']['scoring_strategy']" ), 'rollups ignore the effective immutable attempt scoring policy' );
$assert( false !== strpos( $assessment_rollup, "\$left_snapshot['assessment']['evaluation_mode']" ) && false !== strpos( $assessment_rollup, "'pass_fail' !== (string) ( \$selected_snapshot['assessment']['evaluation_mode']" ), 'rollups compare or aggregate hidden pass/fail points' );
$assert( str_contains( $lms_loader, 'learning/class-learning-assessment-rollup.php' ) && strpos( $lms_loader, 'learning/class-learning-assessment-rollup.php' ) < strpos( $lms_loader, 'learning/class-learning-repository.php' ), 'assessment rollup helper is loaded with its siblings before the repository' );

$assert( false !== strpos( $learning, 'completion_engine_controls_status' ), 'simple progress can overwrite an authoritative completion decision' );
$assert( false !== strpos( $completion, "'any' === \$operator ? in_array( true, \$decisions, true ) : ! in_array( false, \$decisions, true )" ), 'completion rules do not support explicit all/any groups' );
$assert( false !== strpos( $completion, "'completed' === \$status && 'completed' !== \$current" ), 'completion achievement side effects can repeat on every evidence update' );
$assert( false !== strpos( $completion, 'policy_selected_attempt' ) && false !== strpos( $completion, "'latest' === \$strategy" ), 'placement completion ignores the effective highest/latest scoring policy' );
$assert( false !== strpos( $completion, "\$left['attempt_snapshot']['assessment']['evaluation_mode']" ) && false !== strpos( $completion, "? ( ! empty( \$attempt['passed'] ) ? 100.0 : 0.0 )" ), 'completion rules do not evaluate pass/fail attempts by their authoritative result' );
$assert( false !== strpos( $completion, 'iarf_lms_recalculate_course_completion' ) && false !== strpos( $completion, 'LIMIT 100' ), 'publication does not trigger bounded completion recalculation' );
$assert( false !== strpos( $certificates, "\$snapshot['course']['title'] ?? \$course_row['title']" ), 'certificate title is not frozen from the published revision' );
$assert( false !== strpos( $certificates, '$idempotency' ) && false !== strpos( $certificates, 'award_by_idempotency' ), 'certificate issuance is not idempotent' );
$assert( false !== strpos( $certificates, "'recipient_name_snapshot'" ) && false !== strpos( $certificates, "'evidence_snapshot'" ), 'certificate awards do not preserve immutable evidence' );

fwrite( STDOUT, "Learning Operations backend contract passed.\n" );
