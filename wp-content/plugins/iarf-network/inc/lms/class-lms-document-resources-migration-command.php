<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Narrow, schema-only migration for curated document alternatives.
 *
 *   wp iarf-lms document-resources preflight
 *   wp iarf-lms document-resources apply --yes
 *   wp iarf-lms document-resources verify
 *
 * Scope is exactly one additive column on one table for the pinned
 * 1.13.9 -> 1.14.0 step: `document_options` (longtext, nullable) on
 * `iarf_lms_attachments`. Baselines older than 1.13.9 fail closed to the
 * full controlled migration (`wp iarf-lms migration apply --yes`), and a
 * newer installer scope is refused rather than claimed: the DB marker is
 * advanced only up to the pinned target, never beyond it. There are no
 * provider operations, no Drive checks, no media reconciliation, no
 * publication backfills, and no seeding. Reads (preflight/verify) perform
 * no DDL and never clear flags, so verify requires the pending gate to be
 * 0 and fails while it is set. Apply requires the explicit --yes flag, is
 * repeat-safe, checks Library migration readiness before any DDL, and only
 * clears its own pending flag after the exact column shape, marker, and
 * prerequisites verify with no unrelated or Library migration pending.
 */
final class IARF_LMS_Document_Resources_Migration_Command {
    const SOURCE_VERSION = '1.13.9';
    const TARGET_VERSION = '1.14.0';
    const PENDING_OPTION = 'iarf_lms_localization_migration_pending';
    const LIBRARY_PENDING_OPTION = 'free_library_localization_migration_pending';
    const STATE_PENDING_OPTION = 'iarf_lms_state_migration_pending';
    const LEARNING_PENDING_OPTION = 'iarf_lms_learning_migration_pending';
    const SUBTITLE_SCHEMA_OPTION = 'iarf_lms_subtitle_drafts_schema_version';
    const SUBTITLE_SCHEMA_VERSION = '1.13.8';

    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['baseline_ok'] ) {
            WP_CLI::error( 'Baseline ' . $report['db_version'] . ' is older than ' . self::SOURCE_VERSION . '. Run the full controlled migration first: wp iarf-lms migration apply --yes. No data was changed.' );
        }
        if ( ! empty( $report['prerequisite_blockers'] ) ) {
            WP_CLI::warning( 'Prerequisites incomplete: ' . implode( '; ', $report['prerequisite_blockers'] ) . '. Narrow apply will refuse until they are resolved.' );
        }
        if ( ! empty( $report['installer_blockers'] ) ) {
            WP_CLI::warning( 'Installer scope mismatch: ' . implode( '; ', $report['installer_blockers'] ) . '. Narrow apply will refuse until the full controlled migration covers this scope.' );
        }
        if ( ! empty( $report['library_blockers'] ) ) {
            WP_CLI::warning( 'Library not ready: ' . implode( '; ', $report['library_blockers'] ) . '. Narrow apply will refuse until the Library migration verifies.' );
        }
        WP_CLI::success( 'Document-resources preflight complete. No data was changed.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) {
            WP_CLI::error( 'Refusing to mutate LMS schema without the explicit --yes flag.' );
        }
        $before = $this->audit();
        if ( ! $before['baseline_ok'] ) {
            WP_CLI::error( 'Baseline ' . $before['db_version'] . ' is older than ' . self::SOURCE_VERSION . '. Run the full controlled migration first: wp iarf-lms migration apply --yes. No data was changed.' );
        }
        if ( ! empty( $before['installer_blockers'] ) ) {
            WP_CLI::error( 'Narrow migration scope mismatch: ' . implode( '; ', $before['installer_blockers'] ) . '. Run the full controlled migration first: wp iarf-lms migration apply --yes. No data was changed.' );
        }
        if ( ! empty( $before['prerequisite_blockers'] ) ) {
            WP_CLI::error( 'Narrow apply blocked by prerequisites: ' . implode( '; ', $before['prerequisite_blockers'] ) . '. No data was changed.' );
        }
        if ( ! empty( $before['library_blockers'] ) ) {
            WP_CLI::error( 'Narrow apply blocked by Library readiness: ' . implode( '; ', $before['library_blockers'] ) . '. Verify the Library migration first. No data was changed.' );
        }

        // Mark the gate before DDL. Any later failure leaves it pending so
        // runtime writes keep failing closed until a repeat apply converges.
        update_option( self::PENDING_OPTION, '1', false );

        if ( ! $before['column_ready'] ) {
            $added = $this->add_document_options_column();
            if ( is_wp_error( $added ) ) {
                WP_CLI::error( $added->get_error_message() . ' No version marker was advanced.' );
            }
        }

        $column = $this->column_info();
        if ( ! $this->column_shape_ok( $column ) ) {
            WP_CLI::error( 'The document_options column shape is unexpected after the controlled upgrade. No version marker was advanced.' );
        }

        // Advance the marker only up to this scope's pinned target, never
        // beyond it and never backwards: a newer installer scope must be
        // completed by the full controlled migration, not claimed here.
        $current = (string) get_option( 'iarf_lms_db_version', '1.0.0' );
        if ( version_compare( $current, self::TARGET_VERSION, '<' ) ) {
            update_option( 'iarf_lms_db_version', self::TARGET_VERSION );
        }

        // Scope convergence is checked field by field: the audit's
        // own-pending blocker is expected here because apply set it above,
        // so it is evaluated only after the gate is cleared below.
        $after = $this->audit();
        $scope_blockers = array_merge(
            $after['installer_blockers'],
            $after['prerequisite_blockers'],
            $after['library_blockers']
        );
        if ( empty( $after['column_ready'] ) ) {
            $scope_blockers[] = 'document_options column missing or unexpected';
        }
        if ( version_compare( (string) $after['db_version'], self::TARGET_VERSION, '<' ) ) {
            $scope_blockers[] = 'db_version ' . $after['db_version'] . ' has not advanced to ' . self::TARGET_VERSION;
        }
        if ( ! empty( $scope_blockers ) ) {
            update_option( self::PENDING_OPTION, '1', false );
            $this->print_report( [ 'before' => $before, 'after' => $after, 'scope_blockers' => array_values( $scope_blockers ) ] );
            WP_CLI::error( 'Document-resources verification failed after DDL. The pending gate was left set.' );
        }

        // Clear only this scope's pending flag, and only when no unrelated
        // or Library migration remains pending. State/learning gates are
        // owned by their own commands and are never touched here.
        if ( $this->unrelated_migrations_clear() ) {
            update_option( self::PENDING_OPTION, '0', false );
        } else {
            update_option( self::PENDING_OPTION, '1', false );
        }

        $final = $this->audit();
        $this->print_report( [ 'before' => $before, 'after' => $final ] );
        if ( empty( $final['verified'] ) ) {
            WP_CLI::error( 'Document-resources migration remains pending: ' . implode( '; ', $final['blockers'] ) );
        }
        WP_CLI::success( 'Document-resources schema applied and verified. No provider, media, or publication state was changed.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $report['verified'] = empty( $report['blockers'] );
        $this->print_report( $report );
        if ( ! $report['verified'] ) {
            WP_CLI::error( 'Document-resources verification failed: ' . implode( '; ', $report['blockers'] ) );
        }
        WP_CLI::success( 'Document-resources schema verified: document_options column shape, 1.14.0 marker, and a clear migration gate are exact.' );
    }

    /**
     * Read-only audit. Uses SHOW TABLES / SHOW COLUMNS and options only.
     * Never performs DDL and never touches providers or publications.
     */
    public function audit() {
        global $wpdb;
        $db_version = (string) get_option( 'iarf_lms_db_version', '1.0.0' );
        $baseline_ok = version_compare( $db_version, self::SOURCE_VERSION, '>=' );
        $target = $this->target_version();

        $attachments_table = ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . 'iarf_lms_attachments';
        $table_exists = $this->table_exists( $attachments_table );
        $column = $table_exists ? $this->column_info() : null;
        $column_ready = $this->column_shape_ok( $column );

        $prerequisite_blockers = $this->prerequisite_blockers();
        $installer_blockers = $this->installer_blockers();
        $library_blockers = $this->library_blockers();

        $blockers = [];
        if ( ! $baseline_ok ) {
            $blockers[] = 'baseline ' . $db_version . ' older than ' . self::SOURCE_VERSION . ' (use the full controlled migration)';
        }
        foreach ( $installer_blockers as $blocker ) {
            $blockers[] = $blocker;
        }
        foreach ( $prerequisite_blockers as $blocker ) {
            $blockers[] = $blocker;
        }
        foreach ( $library_blockers as $blocker ) {
            $blockers[] = $blocker;
        }
        if ( $baseline_ok && empty( $installer_blockers ) && empty( $prerequisite_blockers ) && empty( $library_blockers ) && ! $column_ready ) {
            $blockers[] = 'document_options column missing or unexpected';
        }
        if ( $baseline_ok && empty( $installer_blockers ) && empty( $prerequisite_blockers ) && empty( $library_blockers ) && $column_ready && version_compare( $db_version, $target, '<' ) ) {
            $blockers[] = 'db_version ' . $db_version . ' has not advanced to ' . $target;
        }
        if ( '1' === (string) get_option( self::PENDING_OPTION, '1' ) ) {
            // The gate is cleared only by a converging apply, never by a
            // read: verify must fail while it is set so a stale pending flag
            // can never read as success.
            $blockers[] = 'document-resources migration still pending (run wp iarf-lms document-resources apply --yes)';
        }

        return [
            'db_version' => $db_version,
            'target_version' => $target,
            'installer_version' => $this->installer_version(),
            'baseline_ok' => $baseline_ok,
            'attachments_table' => $attachments_table,
            'table_exists' => $table_exists,
            'column' => $column,
            'column_ready' => $column_ready,
            'pending' => (string) get_option( self::PENDING_OPTION, '1' ),
            'installer_blockers' => $installer_blockers,
            'prerequisite_blockers' => $prerequisite_blockers,
            'library_blockers' => $library_blockers,
            'blockers' => array_values( $blockers ),
            'verified' => empty( $blockers ),
        ];
    }

    /**
     * Prerequisites are the existing additive guards only: cover position
     * columns, subtitle-draft table plus its schema marker, and the state /
     * learning pending gates. No provider, Drive, media, or publication
     * state is inspected here.
     */
    private function prerequisite_blockers() {
        global $wpdb;
        $blockers = [];
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
            return [ 'database_unavailable' ];
        }
        $courses_table = (string) $wpdb->prefix . 'iarf_lms_courses';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $courses_table ) ) !== $courses_table ) {
            $blockers[] = 'iarf_lms_courses table missing (use the full controlled migration)';
            return $blockers;
        }
        $course_columns = $this->table_columns( $courses_table );
        foreach ( [ 'image_position_x', 'image_position_y' ] as $required ) {
            if ( ! in_array( $required, $course_columns, true ) ) {
                $blockers[] = 'cover position column ' . $required . ' missing (use the full controlled migration)';
            }
        }
        $subtitle_table = (string) $wpdb->prefix . 'iarf_lms_subtitle_drafts';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $subtitle_table ) ) !== $subtitle_table ) {
            $blockers[] = 'subtitle drafts table missing (use the full controlled migration)';
        }
        if ( version_compare( (string) get_option( self::SUBTITLE_SCHEMA_OPTION, '0.0.0' ), self::SUBTITLE_SCHEMA_VERSION, '<' ) ) {
            $blockers[] = 'subtitle drafts schema marker below ' . self::SUBTITLE_SCHEMA_VERSION . ' (use the full controlled migration)';
        }
        if ( '1' === (string) get_option( self::STATE_PENDING_OPTION, '1' ) ) {
            $blockers[] = 'state migration still pending';
        }
        if ( '1' === (string) get_option( self::LEARNING_PENDING_OPTION, '1' ) ) {
            $blockers[] = 'learning migration still pending';
        }
        return array_values( $blockers );
    }

    private function unrelated_migrations_clear() {
        if ( '1' === (string) get_option( self::STATE_PENDING_OPTION, '1' ) ) {
            return false;
        }
        if ( '1' === (string) get_option( self::LEARNING_PENDING_OPTION, '1' ) ) {
            return false;
        }
        if ( version_compare( (string) get_option( self::SUBTITLE_SCHEMA_OPTION, '0.0.0' ), self::SUBTITLE_SCHEMA_VERSION, '<' ) ) {
            return false;
        }
        if ( ! empty( $this->library_blockers() ) ) {
            return false;
        }
        return empty( $this->prerequisite_blockers() );
    }

    /** Pinned scope target. Never derived from the installer: a newer installer scope must be refused, not claimed. */
    private function target_version() {
        return self::TARGET_VERSION;
    }

    /** Read-only installer scope probe. Falls back to the pinned target when the installer is unavailable. */
    public function installer_version() {
        if ( class_exists( 'IARF_LMS_DB_Installer' ) && method_exists( 'IARF_LMS_DB_Installer', 'db_version' ) ) {
            $version = (string) IARF_LMS_DB_Installer::db_version();
            if ( '' !== $version ) {
                return $version;
            }
        }
        return self::TARGET_VERSION;
    }

    /**
     * Refuse a newer (or otherwise unexpected) installer scope instead of
     * claiming it. This command owns exactly the 1.13.9 -> 1.14.0 step; any
     * other installer scope belongs to the full controlled migration.
     */
    private function installer_blockers() {
        $installer = $this->installer_version();
        if ( $installer !== self::TARGET_VERSION ) {
            return [ 'installer scope ' . $installer . ' does not match this narrow migration target ' . self::TARGET_VERSION . ' (use the full controlled migration)' ];
        }
        return [];
    }

    /**
     * Library readiness is a fail-closed option read only: while the
     * Library controlled migration is pending, this scope must not clear
     * its own gate (which would reopen LMS writes against a half-migrated
     * Library). No Library reconciliation happens here.
     */
    private function library_blockers() {
        $pending = (string) get_option( self::LIBRARY_PENDING_OPTION, 'yes' );
        if ( in_array( $pending, array( '1', 'yes' ), true ) ) {
            return [ 'Library controlled migration is pending (verify the Library migration before LMS apply)' ];
        }
        return [];
    }

    private function table_exists( $table ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
            return false;
        }
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        return $found === $table;
    }

    private function table_columns( $table ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
            return [];
        }
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        return is_array( $columns ) ? array_map( 'strval', $columns ) : [];
    }

    /**
     * Exact column shape for `document_options`: longtext, nullable.
     * Returns null when the table or column is absent.
     */
    private function column_info() {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return null;
        }
        $table = (string) $wpdb->prefix . 'iarf_lms_attachments';
        $rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}` LIKE 'document_options'", ARRAY_A );
        if ( ! is_array( $rows ) || ! $rows ) {
            return null;
        }
        $row = (array) reset( $rows );
        return [
            'field' => (string) ( $row['Field'] ?? $row['field'] ?? '' ),
            'type' => (string) ( $row['Type'] ?? $row['type'] ?? '' ),
            'null' => strtoupper( (string) ( $row['Null'] ?? $row['null'] ?? '' ) ),
            'default' => array_key_exists( 'Default', $row ) ? $row['Default'] : ( array_key_exists( 'default', $row ) ? $row['default'] : null ),
        ];
    }

    private function column_shape_ok( $column ) {
        if ( ! is_array( $column ) ) {
            return false;
        }
        if ( 'document_options' !== (string) ( $column['field'] ?? '' ) ) {
            return false;
        }
        if ( false === stripos( (string) ( $column['type'] ?? '' ), 'longtext' ) ) {
            return false;
        }
        return 'YES' === strtoupper( (string) ( $column['null'] ?? '' ) );
    }

    /**
     * The single additive DDL owned by this scope. No other table, index,
     * seed, backfill, or publication operation happens here.
     */
    private function add_document_options_column() {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'query' ) ) {
            return new WP_Error( 'document_resources_database_unavailable', 'The database handle is unavailable.' );
        }
        $table = (string) $wpdb->prefix . 'iarf_lms_attachments';
        if ( ! $this->table_exists( $table ) ) {
            return new WP_Error( 'document_resources_table_missing', 'The attachments table is missing. Use the full controlled migration.' );
        }
        $result = $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `document_options` longtext NULL" );
        if ( false === $result && ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'document_resources_ddl_failed', 'Could not add the document_options column.' );
        }
        return true;
    }

    private function print_report( $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-lms document-resources', 'IARF_LMS_Document_Resources_Migration_Command' );
}
