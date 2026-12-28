<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Additive recording-plan scope, independent of the pinned 1.14.0 base.
 *
 * wp iarf-lms recording-plan preflight
 * wp iarf-lms recording-plan apply --yes
 * wp iarf-lms recording-plan apply --yes --initialize-existing --site-default=planned
 * wp iarf-lms recording-plan verify
 *
 * DDL is nontransactional; interrupted adds are safe to retry. The optional
 * baseline adoption, legacy snapshot defaults and receipt commit together.
 * No content revision, snapshot, publication, notification or migration gate
 * is updated. Existing explicit course/item recording choices are retained.
 */
final class IARF_LMS_Recording_Plan_Command {
    const BASE_VERSION = '1.14.0';
    const SCHEMA_VERSION = '1.14.5';
    const SCHEMA_OPTION = 'iarf_lms_recording_plan_schema_version';
    const DEFAULT_OPTION = 'iarf_lms_recording_plan_default';
    const LEGACY_OPTION = 'iarf_lms_recording_plan_legacy_defaults';
    const INITIALIZATION_OPTION = 'iarf_lms_recording_plan_initialization';
    private const OWN_OPTIONS = [ self::LEGACY_OPTION, self::DEFAULT_OPTION, self::INITIALIZATION_OPTION, self::SCHEMA_OPTION ];

    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if ( $report['blockers'] ) WP_CLI::error( implode( '; ', $report['blockers'] ) );
        WP_CLI::success( 'Recording-plan preflight complete. No data was changed.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['verified'] ) WP_CLI::error( 'Recording-plan verification failed. Check physical columns, marker and blockers in the report.' );
        WP_CLI::success( 'Recording-plan schema verified. No data was changed.' );
    }

    /**
     * Apply only this additive scope; optionally adopt the site baseline.
     *
     * ## OPTIONS
     *
     * [--yes]
     * : Required explicit mutation authorization.
     *
     * [--initialize-existing]
     * : Initialize existing courses once, retaining explicit choices.
     *
     * [--site-default=<plan>]
     * : Must be planned and paired with --initialize-existing.
     */
    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) WP_CLI::error( 'Explicit --yes is required.' );
        $initialize = ! empty( $assoc_args['initialize-existing'] );
        $has_default = array_key_exists( 'site-default', $assoc_args );
        if ( $initialize !== $has_default || ( $has_default && 'planned' !== $assoc_args['site-default'] ) ) {
            WP_CLI::error( 'Use --initialize-existing and --site-default=planned together.' );
        }
        global $wpdb;
        $prefix = (string) $wpdb->prefix;
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $prefix ) ) WP_CLI::error( 'Invalid LMS table prefix.' );
        // Same nonblocking advisory-lock pattern as the resource upload store.
        $lock = 'iarf_lms_recording_plan_' . substr( hash( 'sha256', $prefix ), 0, 32 );
        $wpdb->last_error = '';
        $locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
        if ( '1' !== (string) $locked || $wpdb->last_error ) WP_CLI::error( 'Recording-plan migration lock is unavailable; retry later.' );
        $failure = null;
        try {
            $before = $this->audit();
            if ( $before['blockers'] ) throw new RuntimeException( implode( '; ', $before['blockers'] ) );
            if ( $initialize ) $this->assert_transactional_tables();
            foreach ( [ 'courses' => 'unspecified', 'syllabus' => 'inherit' ] as $suffix => $default ) {
                if ( ! $before['columns'][$suffix]['present'] ) {
                    $table = $prefix . 'iarf_lms_' . $suffix;
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix/default.
                    $this->query( "ALTER TABLE `{$table}` ADD COLUMN `recording_plan` varchar(20) NOT NULL DEFAULT '{$default}'" );
                }
            }
            $after = $this->audit();
            if ( $after['blockers'] || ! $after['columns']['courses']['ready'] || ! $after['columns']['syllabus']['ready'] ) {
                throw new RuntimeException( 'Physical recording-plan verification failed after additive DDL. ' . implode( '; ', $after['blockers'] ) );
            }
            if ( $initialize && null === $after['initialization'] ) {
                $this->initialize_existing();
            } else {
                $this->stamp_schema();
            }
            // Also heal a crash after COMMIT but before cache invalidation on
            // a prior run: a committed receipt never skips this eviction.
            $this->invalidate_options_cache();
        } catch ( Throwable $error ) {
            $failure = $error->getMessage();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
        if ( null !== $failure ) WP_CLI::error( $failure . ' Additive columns may remain; correct the cause and retry.' );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['verified'] ) WP_CLI::error( 'Recording-plan scope did not verify after apply.' );
        WP_CLI::success( 'Recording-plan scope applied and verified.' );
    }

    /** Strictly read-only; missing columns are actionable, conflicting ones block. */
    public function audit() {
        global $wpdb;
        $report = [
            'db_version' => (string) get_option( 'iarf_lms_db_version', '' ),
            'schema_marker' => null, 'site_default' => 'unspecified',
            'initialization' => null, 'legacy_defaults' => null,
            'columns' => [], 'blockers' => [], 'verified' => false,
        ];
        if ( self::BASE_VERSION !== $report['db_version'] ) $report['blockers'][] = 'Required LMS baseline is exactly ' . self::BASE_VERSION;
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $wpdb->prefix ) ) {
            $report['blockers'][] = 'Invalid LMS table prefix';
            return $report;
        }
        try {
            $options = $this->read_scope_options();
            $report['schema_marker'] = $options[self::SCHEMA_OPTION] ?? null;
            $report['site_default'] = $options[self::DEFAULT_OPTION] ?? 'unspecified';
            $report['initialization'] = $options[self::INITIALIZATION_OPTION] ?? null;
            $report['legacy_defaults'] = $options[self::LEGACY_OPTION] ?? null;
        } catch ( Throwable $error ) {
            $report['blockers'][] = $error->getMessage();
        }
        if ( ! in_array( $report['schema_marker'], [ null, '0.0.0', self::SCHEMA_VERSION ], true ) ) $report['blockers'][] = 'Unsupported recording-plan schema marker';
        foreach ( [ 'courses' => 'unspecified', 'syllabus' => 'inherit' ] as $suffix => $default ) {
            $table = $wpdb->prefix . 'iarf_lms_' . $suffix;
            $wpdb->last_error = '';
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
            $info = [ 'table' => $table, 'present' => false, 'ready' => false, 'physical' => null ];
            if ( $wpdb->last_error || $exists !== $table ) {
                $report['blockers'][] = 'Missing or unreadable table ' . $table;
                $report['columns'][$suffix] = $info;
                continue;
            }
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
            $rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
            if ( $wpdb->last_error || ! is_array( $rows ) || ! $rows ) {
                $report['blockers'][] = 'Unreadable column metadata for ' . $table;
            } else {
                foreach ( $rows as $row ) {
                    $row = (array) $row;
                    if ( 'recording_plan' !== ( $row['Field'] ?? null ) ) continue;
                    $info['present'] = true;
                    $info['physical'] = $row;
                    $info['ready'] = 'varchar(20)' === strtolower( (string) ( $row['Type'] ?? '' ) )
                        && 'NO' === ( $row['Null'] ?? null ) && $default === ( $row['Default'] ?? null )
                        && '' === ( $row['Extra'] ?? '' );
                    if ( ! $info['ready'] ) $report['blockers'][] = 'Conflicting recording_plan shape in ' . $table;
                }
                if ( $info['present'] ) {
                    $allowed = 'courses' === $suffix ? "'unspecified','planned','not_planned'" : "'inherit','planned','not_planned'";
                    $wpdb->last_error = '';
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed allowed values; binary comparison rejects case/space variants.
                    $invalid = $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}` WHERE recording_plan IS NULL OR BINARY recording_plan NOT IN ({$allowed})" );
                    if ( $wpdb->last_error || null === $invalid || 0 !== (int) $invalid ) $report['blockers'][] = 'Invalid or unreadable recording_plan values in ' . $table;
                }
            }
            $report['columns'][$suffix] = $info;
        }
        if ( null !== $report['initialization'] ) {
            $receipt = $report['initialization'];
            $map = $report['legacy_defaults'];
            if ( ! is_array( $receipt ) || self::SCHEMA_VERSION !== ( $receipt['version'] ?? null )
                || ! isset( $receipt['course_ids'], $receipt['course_count'] ) || ! is_array( $receipt['course_ids'] )
                || ! is_array( $map ) || count( $map ) !== (int) $receipt['course_count']
                || count( $receipt['course_ids'] ) !== count( $map )
                || count( array_unique( array_map( 'strval', $receipt['course_ids'] ) ) ) !== count( $map ) ) {
                $report['blockers'][] = 'Invalid one-time initialization receipt or legacy defaults';
            } else {
                foreach ( $receipt['course_ids'] as $id ) {
                    if ( ! ctype_digit( (string) $id ) || (int) $id < 1 || ! isset( $map[$id] ) || ! in_array( $map[$id], [ 'planned', 'not_planned' ], true ) ) {
                        $report['blockers'][] = 'Invalid initialized course ID or legacy plan';
                        break;
                    }
                }
            }
        } elseif ( null !== $report['legacy_defaults'] ) {
            $report['blockers'][] = 'Legacy defaults exist without an initialization receipt';
        }
        $report['verified'] = ! $report['blockers'] && self::SCHEMA_VERSION === $report['schema_marker']
            && ! empty( $report['columns']['courses']['ready'] ) && ! empty( $report['columns']['syllabus']['ready'] );
        return $report;
    }

    /** Initialization must never silently fall back to nontransactional tables. */
    private function assert_transactional_tables() {
        global $wpdb;
        foreach ( [ $wpdb->prefix . 'iarf_lms_courses', $wpdb->prefix . 'options' ] as $table ) {
            $wpdb->last_error = '';
            $rows = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
            if ( $wpdb->last_error || ! is_array( $rows ) || 1 !== count( $rows ) || 'innodb' !== strtolower( (string) ( $rows[0]['Engine'] ?? '' ) ) ) {
                throw new RuntimeException( 'Initialization requires verified InnoDB courses and options tables.' );
            }
        }
    }

    private function initialize_existing() {
        global $wpdb;
        $this->query( 'START TRANSACTION' );
        try {
            // Re-read under the advisory mutex; never replay a completed adoption.
            $options = $this->read_scope_options();
            if ( isset( $options[self::INITIALIZATION_OPTION] ) ) throw new RuntimeException( 'Initialization receipt changed; retry.' );
            $table = $wpdb->prefix . 'iarf_lms_courses';
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
            $rows = $wpdb->get_results( "SELECT id, recording_plan FROM `{$table}` ORDER BY id FOR UPDATE", ARRAY_A );
            if ( $wpdb->last_error || ! is_array( $rows ) ) throw new RuntimeException( 'Could not capture existing course plans.' );
            $map = []; $updated = 0; $preserved = 0;
            foreach ( $rows as $row ) {
                $id = (string) $row['id'];
                $plan = $row['recording_plan'];
                if ( ! ctype_digit( $id ) || (int) $id < 1 || ! in_array( $plan, [ 'unspecified', 'planned', 'not_planned' ], true ) || isset( $map[$id] ) ) {
                    throw new RuntimeException( 'Unexpected course plan or ID while initializing.' );
                }
                $map[$id] = 'unspecified' === $plan ? 'planned' : $plan;
                if ( 'unspecified' === $plan ) {
                    // Suppress the existing ON UPDATE timestamp: baseline adoption
                    // must not impersonate a content edit or advance revisions.
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
                    $changed = $this->query( $wpdb->prepare( "UPDATE `{$table}` SET recording_plan = 'planned', updated_at = updated_at WHERE id = %d AND BINARY recording_plan = 'unspecified'", (int) $id ) );
                    if ( 1 !== (int) $changed ) throw new RuntimeException( 'Course baseline update did not affect exactly one captured row.' );
                    ++$updated;
                } else {
                    ++$preserved;
                }
            }
            $syllabus = $wpdb->prefix . 'iarf_lms_syllabus';
            $wpdb->last_error = '';
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed suffix.
            $item_count = $wpdb->get_var( "SELECT COUNT(*) FROM `{$syllabus}`" );
            if ( $wpdb->last_error || null === $item_count ) throw new RuntimeException( 'Could not count existing syllabus rows.' );
            $source_before = $options[self::DEFAULT_OPTION] ?? null;
            $this->set_option( self::LEGACY_OPTION, $map );
            $this->set_option( self::DEFAULT_OPTION, 'planned' );
            $this->set_option( self::INITIALIZATION_OPTION, [
                'version' => self::SCHEMA_VERSION, 'initialized_at' => gmdate( 'c' ),
                'course_ids' => array_keys( $map ), 'course_count' => count( $map ),
                'courses_updated' => $updated, 'courses_explicit_preserved' => $preserved,
                'syllabus_count' => (int) $item_count,
                'source_settings_before' => [ self::DEFAULT_OPTION => $source_before ],
                'source_settings_after' => [ self::DEFAULT_OPTION => 'planned' ],
            ] );
            $this->set_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
            $this->query( 'COMMIT' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            // Direct option writes never publish uncommitted values to cache.
            throw $error;
        }
    }

    /** Read database truth, including under the advisory lock, never WP cache. */
    private function read_scope_options() {
        global $wpdb;
        $table = $this->options_table();
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed options table suffix; fixed option names are prepared.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM `{$table}` WHERE option_name IN (%s, %s, %s, %s)", ...self::OWN_OPTIONS ), ARRAY_A );
        if ( $wpdb->last_error || ! is_array( $rows ) ) throw new RuntimeException( 'Could not read committed recording-plan options.' );
        $options = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || ! isset( $row['option_name'], $row['option_value'] )
                || ! in_array( $row['option_name'], self::OWN_OPTIONS, true ) || isset( $options[$row['option_name']] ) ) {
                throw new RuntimeException( 'Unexpected recording-plan option metadata.' );
            }
            $options[$row['option_name']] = maybe_unserialize( $row['option_value'] );
        }
        return $options;
    }

    /** Caller owns a transaction; never publish pre-COMMIT values to WP cache. */
    private function set_option( $name, $value ) {
        global $wpdb;
        if ( ! in_array( $name, self::OWN_OPTIONS, true ) ) throw new RuntimeException( 'Unsupported recording-plan option.' );
        $table = $this->options_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Validated prefix and fixed options suffix; allowed option name and serialized value are prepared.
        $this->query( $wpdb->prepare( "INSERT INTO `{$table}` (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'", $name, maybe_serialize( $value ) ) );
    }

    private function stamp_schema() {
        global $wpdb;
        $this->query( 'START TRANSACTION' );
        try {
            $this->set_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
            $this->query( 'COMMIT' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            throw $error;
        }
    }

    private function options_table() {
        global $wpdb;
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', (string) $wpdb->prefix ) ) throw new RuntimeException( 'Invalid LMS table prefix.' );
        return $wpdb->prefix . 'options';
    }

    private function invalidate_options_cache() {
        if ( function_exists( 'wp_cache_delete' ) ) {
            foreach ( array_merge( self::OWN_OPTIONS, [ 'alloptions', 'notoptions' ] ) as $key ) wp_cache_delete( $key, 'options' );
        }
    }

    private function query( $sql ) {
        global $wpdb;
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Callers provide fixed SQL or prepared values and validated table names.
        $result = $wpdb->query( $sql );
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI-only plain text database diagnostic.
        if ( false === $result || $wpdb->last_error ) throw new RuntimeException( 'Recording-plan database operation failed: ' . $wpdb->last_error );
        return $result;
    }

    private function print_report( $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-lms recording-plan', 'IARF_LMS_Recording_Plan_Command' );
}
