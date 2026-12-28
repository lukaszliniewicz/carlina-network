<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Controlled, non-destructive Learning Operations migration.
 *
 *   wp iarf-lms learning-migration preflight
 *   wp iarf-lms learning-migration apply --yes
 *   wp iarf-lms learning-migration verify
 */
final class IARF_LMS_Learning_Migration_Command {
    private const PENDING_OPTION = 'iarf_lms_learning_migration_pending';
    private const LEGACY_ASSESSMENT_OPT_OUT_OPTION = 'iarf_lms_legacy_assessment_opt_out';

    public static function required_tables() {
        return [
            'iarf_lms_course_staff',
            'iarf_lms_learning_profiles',
            'iarf_lms_learning_events',
            'iarf_lms_learner_item_progress',
            'iarf_lms_learner_media_progress',
            'iarf_lms_participant_rollups',
            'iarf_lms_course_daily_rollups',
            'iarf_lms_assessments',
            'iarf_lms_assessment_items',
            'iarf_lms_assessment_item_options',
            'iarf_lms_assessment_revisions',
            'iarf_lms_assessment_placements',
            'iarf_lms_assessment_attempts',
            'iarf_lms_assessment_responses',
            'iarf_lms_assessment_artifacts',
            'iarf_lms_assessment_rubric_scores',
            'iarf_lms_completion_rule_sets',
            'iarf_lms_certificate_templates',
            'iarf_lms_certificate_awards',
            'iarf_lms_learning_audit_events',
            'iarf_lms_translation_invites',
            'iarf_lms_translation_grants',
            'iarf_lms_source_subtitle_revisions',
        ];
    }

    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['schema_ready'] ) WP_CLI::warning( 'The additive LMS 1.13 Learning Operations schema will be created during apply.' );
        if ( $report['invalid_progress_json'] ) WP_CLI::warning( 'Invalid legacy progress JSON will be reported and treated as empty; no source row will be deleted.' );
        WP_CLI::success( 'Learning migration preflight complete. No data was changed.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Refusing to mutate learning data without the explicit --yes flag.' );
        update_option( self::PENDING_OPTION, '1', false );

        $upgrade = IARF_LMS_DB_Installer::complete_controlled_upgrade();
        if ( is_wp_error( $upgrade ) ) WP_CLI::error( $upgrade->get_error_message() );
        $schema = $this->audit();
        if ( ! $schema['schema_ready'] ) WP_CLI::error( 'Learning Operations schema remains incomplete after additive DDL.' );

        $staff = ( new IARF_LMS_Course_Staff_Service() )->backfill();
        if ( is_wp_error( $staff ) ) WP_CLI::error( $staff->get_error_message() );
        $profiles = ( new IARF_LMS_Learning_Profile_Service() )->backfill();
        if ( is_wp_error( $profiles ) ) WP_CLI::error( $profiles->get_error_message() );
        $legacy_opt_out = $this->apply_legacy_assessment_opt_out();
        if ( is_wp_error( $legacy_opt_out ) ) WP_CLI::error( $legacy_opt_out->get_error_message() );
        $progress = ( new IARF_LMS_Learning_Progress_Service() )->backfill();
        if ( is_wp_error( $progress ) ) WP_CLI::error( $progress->get_error_message() );

        // Clear the in-progress marker only for the verification pass. Any
        // blocker immediately restores it so runtime feature gates fail closed.
        update_option( self::PENDING_OPTION, '0', false );
        $after = $this->audit();
        $blockers = $this->blockers( $after );
        if ( $blockers ) {
            update_option( self::PENDING_OPTION, '1', false );
            $this->print_report( [ 'migration' => [ 'staff' => $staff, 'profiles' => $profiles, 'legacy_assessment_opt_out' => $legacy_opt_out, 'progress' => $progress ], 'after' => $after, 'blockers' => $blockers ] );
            WP_CLI::error( 'Learning migration remains pending: ' . implode( '; ', $blockers ) );
        }
        $this->print_report( [ 'migration' => [ 'staff' => $staff, 'profiles' => $profiles, 'legacy_assessment_opt_out' => $legacy_opt_out, 'progress' => $progress ], 'after' => $this->audit() ] );
        WP_CLI::success( 'Learning Operations migration applied. All new participant modules remain disabled until explicitly configured and published.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $blockers = $this->blockers( $report );
        $report['verified'] = empty( $blockers );
        $report['blockers'] = $blockers;
        $this->print_report( $report );
        if ( $blockers ) WP_CLI::error( 'Learning migration verification failed: ' . implode( '; ', $blockers ) );
        WP_CLI::success( 'Learning Operations schema, legacy assessment opt-out, default profiles, staff separation, and normalized progress parity verified.' );
    }

    private function audit() {
        global $wpdb;
        $tables = [];
        foreach ( self::required_tables() as $suffix ) {
            $table = $wpdb->prefix . $suffix;
            $tables[ $suffix ] = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
        }
        $artifact_contract = [
            'response_id_column' => false,
            'item_uuid_column' => false,
            'active_content_hash_lookup' => false,
        ];
        if ( $tables['iarf_lms_assessment_artifacts'] ) {
            $artifact_table = $wpdb->prefix . 'iarf_lms_assessment_artifacts';
            $columns = array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM {$artifact_table}" ) );
            $artifact_contract['response_id_column'] = in_array( 'response_id', $columns, true );
            $artifact_contract['item_uuid_column'] = in_array( 'item_uuid', $columns, true );
            $content_index = array_values( array_filter( (array) $wpdb->get_results( "SHOW INDEX FROM {$artifact_table}" ), static function( $index ) {
                return isset( $index->Key_name ) && 'content_hash' === (string) $index->Key_name;
            } ) );
            usort( $content_index, static function( $left, $right ) { return (int) $left->Seq_in_index <=> (int) $right->Seq_in_index; } );
            $artifact_contract['active_content_hash_lookup'] = $content_index
                && ! array_filter( $content_index, static function( $index ) { return (int) $index->Non_unique === 0; } )
                && [ 'attempt_id', 'sha256' ] === array_map( static function( $index ) { return (string) $index->Column_name; }, $content_index );
        }
        $schema_ready = ! in_array( false, $tables, true ) && ! in_array( false, $artifact_contract, true );
        $courses = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_courses" );
        $profiles = $tables['iarf_lms_learning_profiles'] ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_learning_profiles" ) : 0;
        $assessment_enabled_profiles = $tables['iarf_lms_learning_profiles'] ? (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_learning_profiles WHERE quizzes_enabled=1 OR assignments_enabled=1"
        ) : 0;
        $legacy_opt_out = get_option( self::LEGACY_ASSESSMENT_OPT_OUT_OPTION, [] );
        $legacy_opt_out = is_array( $legacy_opt_out ) ? $legacy_opt_out : [];
        $missing_profiles = $tables['iarf_lms_learning_profiles'] ? (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_courses c
             LEFT JOIN {$wpdb->prefix}iarf_lms_learning_profiles p ON p.course_id=c.id
             WHERE p.course_id IS NULL"
        ) : $courses;
        $missing_manager_staff = $tables['iarf_lms_course_staff'] ? (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_courses c
             LEFT JOIN {$wpdb->prefix}iarf_lms_course_staff cs
               ON cs.course_id=c.id AND cs.user_id=COALESCE(NULLIF(c.manager_user_id,0),c.instructor_id)
             WHERE COALESCE(NULLIF(c.manager_user_id,0),c.instructor_id)>0 AND cs.id IS NULL"
        ) : 0;
        $legacy_progress = $this->legacy_progress_audit();
        $invalid_progress_json = $legacy_progress['invalid_json'];
        $legacy_completed = $legacy_progress['valid_owned_items'];
        $normalized_completed = 0;
        if ( $tables['iarf_lms_learner_item_progress'] ) {
            $normalized_completed = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_learner_item_progress WHERE status IN ('completed','waived')"
            );
        }
        return [
            'db_version' => get_option( 'iarf_lms_db_version', '1.0.0' ),
            'migration_pending' => '1' === (string) get_option( self::PENDING_OPTION, '0' ),
            'schema_ready' => $schema_ready,
            'tables' => $tables,
            'artifact_contract' => $artifact_contract,
            'courses' => $courses,
            'profiles' => $profiles,
            'missing_profiles' => $missing_profiles,
            'assessment_enabled_profiles' => $assessment_enabled_profiles,
            'legacy_assessment_opt_out' => $legacy_opt_out,
            'legacy_assessment_opt_out_complete' => ! empty( $legacy_opt_out['completed'] ) && 0 === (int) ( $legacy_opt_out['enabled_after'] ?? -1 ),
            'missing_manager_staff' => $missing_manager_staff,
            'invalid_progress_json' => $invalid_progress_json,
            'orphan_legacy_progress_items' => $legacy_progress['orphan_items'],
            'legacy_completed_items' => $legacy_completed,
            'normalized_completed_items' => $normalized_completed,
        ];
    }

    private function blockers( array $report ) {
        $issues = [];
        if ( version_compare( (string) ( $report['db_version'] ?? '1.0.0' ), '1.13.5', '<' ) ) $issues[] = 'the LMS database version is below 1.13.5';
        if ( ! empty( $report['migration_pending'] ) ) $issues[] = 'the Learning Operations migration is still marked pending';
        if ( empty( $report['schema_ready'] ) ) $issues[] = 'required tables are missing';
        if ( ! empty( $report['missing_profiles'] ) ) $issues[] = 'one or more items lack a no-surprise learning profile';
        if ( empty( $report['legacy_assessment_opt_out_complete'] ) ) $issues[] = 'the one-time legacy quiz and assignment opt-out is not verified';
        if ( ! empty( $report['missing_manager_staff'] ) ) $issues[] = 'one or more compatibility managers lack a staff row';
        if ( (int) $report['normalized_completed_items'] < (int) $report['legacy_completed_items'] ) {
            $issues[] = 'normalized completed-item count is below the valid legacy projection';
        }
        return $issues;
    }

    /**
     * Disable quizzes and assignments for the complete pre-migration cohort
     * exactly once. The durable result record makes the migration auditable
     * without resetting courses that instructors intentionally enable later.
     */
    private function apply_legacy_assessment_opt_out() {
        global $wpdb;
        $existing = get_option( self::LEGACY_ASSESSMENT_OPT_OUT_OPTION, [] );
        if ( is_array( $existing ) && ! empty( $existing['completed'] ) && 0 === (int) ( $existing['enabled_after'] ?? -1 ) ) {
            $existing['already_complete'] = true;
            return $existing;
        }

        $profiles_table = $wpdb->prefix . 'iarf_lms_learning_profiles';
        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $profiles_table ) ) !== $profiles_table ) {
            return new WP_Error( 'learning_profile_schema_unavailable', 'Learning profiles must exist before applying the legacy assessment opt-out.' );
        }

        $courses = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$courses_table}" );
        $enabled_before = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$profiles_table} p INNER JOIN {$courses_table} c ON c.id=p.course_id
             WHERE p.quizzes_enabled=1 OR p.assignments_enabled=1"
        );
        $updated = $wpdb->query(
            "UPDATE {$profiles_table} p INNER JOIN {$courses_table} c ON c.id=p.course_id
             SET p.updated_at=IF(p.quizzes_enabled=1 OR p.assignments_enabled=1 OR p.updated_by<>0,UTC_TIMESTAMP(),p.updated_at),
                 p.config_revision=p.config_revision + IF(p.quizzes_enabled=1 OR p.assignments_enabled=1,1,0),
                 p.quizzes_enabled=0,p.assignments_enabled=0,p.updated_by=0"
        );
        if ( false === $updated ) return new WP_Error( 'legacy_assessment_opt_out_failed', 'Could not disable assessment modules for the legacy course cohort.' );

        $enabled_after = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$profiles_table} p INNER JOIN {$courses_table} c ON c.id=p.course_id
             WHERE p.quizzes_enabled=1 OR p.assignments_enabled=1"
        );
        if ( $enabled_after ) return new WP_Error( 'legacy_assessment_opt_out_incomplete', 'One or more legacy courses still have quizzes or assignments enabled.' );

        $record = [
            'completed' => true,
            'completed_at' => gmdate( 'c' ),
            'courses' => $courses,
            'enabled_before' => $enabled_before,
            'profiles_changed' => (int) $updated,
            'enabled_after' => $enabled_after,
        ];
        update_option( self::LEGACY_ASSESSMENT_OPT_OUT_OPTION, $record, false );
        return $record;
    }

    /**
     * Audit legacy JSON in PHP for MySQL/MariaDB portability and count only
     * unique syllabus IDs that still belong to the enrollment's course.
     */
    private function legacy_progress_audit() {
        global $wpdb;
        $owned = [];
        foreach ( (array) $wpdb->get_results(
            "SELECT id,course_id FROM {$wpdb->prefix}iarf_lms_syllabus",
            ARRAY_A
        ) as $item ) {
            $owned[ (int) $item['course_id'] ][ (int) $item['id'] ] = true;
        }

        $report = [ 'invalid_json' => 0, 'orphan_items' => 0, 'valid_owned_items' => 0 ];
        $rows = $wpdb->get_results(
            "SELECT course_id,progress FROM {$wpdb->prefix}iarf_lms_enrollment",
            ARRAY_A
        );
        foreach ( (array) $rows as $row ) {
            $raw = (string) ( $row['progress'] ?? '' );
            if ( '' === trim( $raw ) ) continue;
            $decoded = json_decode( $raw, true );
            if ( ! is_array( $decoded ) ) {
                $report['invalid_json']++;
                continue;
            }
            $ids = array_values( array_unique( array_filter( array_map( 'absint', $decoded ) ) ) );
            foreach ( $ids as $syllabus_id ) {
                if ( empty( $owned[ (int) $row['course_id'] ][ $syllabus_id ] ) ) {
                    $report['orphan_items']++;
                    continue;
                }
                $report['valid_owned_items']++;
            }
        }
        return $report;
    }

    private function print_report( array $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}

final class IARF_LMS_Learning_Rollups_Command {
    public function rebuild( $args, $assoc_args ) {
        unset( $args );
        global $wpdb;
        $course_id = absint( $assoc_args['course'] ?? 0 );
        $where = $course_id ? $wpdb->prepare( ' WHERE course_id = %d', $course_id ) : '';
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}iarf_lms_enrollment{$where} ORDER BY id ASC", ARRAY_A );
        $repository = new IARF_LMS_Learning_Repository();
        $completion = new IARF_LMS_Completion_Rule_Service();
        $courses = [];
        foreach ( (array) $rows as $enrollment ) {
            $result = $repository->recompute_evidence_rollup( $enrollment );
            if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
            $result = $completion->evaluate_learner( (int) $enrollment['course_id'], (int) $enrollment['user_id'], true );
            if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
            $courses[ (int) $enrollment['course_id'] ] = true;
        }
        foreach ( array_keys( $courses ) as $rollup_course_id ) {
            $result = $repository->recompute_daily_rollup( $rollup_course_id, gmdate( 'Y-m-d' ) );
            if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );
        }
        WP_CLI::success( sprintf( 'Rebuilt %d participant rollup(s).', count( (array) $rows ) ) );
    }
}

WP_CLI::add_command( 'iarf-lms learning-migration', 'IARF_LMS_Learning_Migration_Command' );
WP_CLI::add_command( 'iarf-lms learning-rollups', 'IARF_LMS_Learning_Rollups_Command' );
