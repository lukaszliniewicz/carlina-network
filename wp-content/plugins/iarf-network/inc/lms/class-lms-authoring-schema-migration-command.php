<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Bounded, schema-only migration for catalogue, draft-preview, session-cover, and resource reading-starts.
 *
 *   wp iarf-lms authoring-schema preflight
 *   wp iarf-lms authoring-schema apply --yes
 *   wp iarf-lms authoring-schema verify
 *
 * Why a separate operation: the existing full controlled migration
 * (`wp iarf-lms migration apply --yes`) also reconciles media ownership,
 * provider references, and publications. PROD has known media ownership
 * issues, so that reconciliation MUST stay blocked, and a prior DEV attempt
 * of the full wrapper left Library verify failed (Drive disconnected) with
 * LMS apply never running. This command therefore owns exactly the additive
 * catalogue-image/preview 1.1.617, session-cover, and resource reading-starts
 * schema, with no media reconciliation, provider reads, publication
 * backfills, or seeding. It never calls the broad upgrade or fresh-install
 * entry points.
 *
 * Scope is exactly:
 * - five additive columns on `iarf_lms_courses`: catalogue_image_url,
 *   catalogue_image_attachment_id, catalogue_image_thumbnail_path,
 *   catalogue_image_position_x, catalogue_image_position_y;
 * - seven additive session-cover columns: courses.cover_mode/header_layout/header_image_fit and
 *   syllabus.image_attachment_id/image_position_x/image_position_y/image_fit;
 * - one table `iarf_lms_course_preview_grants` matching the installer
 *   contract (columns plus PRIMARY/UNIQUE/KEY definitions);
 * - one nullable `reading_starts` longtext column on
 *   `iarf_lms_attachments`;
 * - one-time catalogue crop backfill (cover crop -> catalogue crop) that
 *   runs once per scope marker and preserves explicit catalogue crops on
 *   retry via a conditional WHERE plus marker stamping.
 *
 * Base is pinned to the exact existing DB 1.14.0 with document_options
 * physically ready, cover crops plus subtitle schema 1.13.8, state and
 * learning gates clear, and Library physical schema plus pending clear.
 * Older, newer, or unknown baselines fail closed to the full controlled
 * migration. Reads (preflight/verify/audit) perform no DDL and never clear
 * flags. Apply requires the explicit --yes flag, flags the gate before DDL
 * only via this command, fails closed on DDL/backfill failure, and clears
 * the shared global LMS pending flag only after all prerequisites and the
 * new scope verify with no unrelated migration pending. Library, state,
 * and learning flags plus provider/media/publication rows are never
 * touched here. There is no manual readiness flipping: a set global gate
 * alongside an already-complete scope is refused unless this command's own
 * resume marker proves it owns the gate.
 */
final class IARF_LMS_Authoring_Schema_Migration_Command {
    const BASE_VERSION = '1.14.0';
    const CATALOGUE_SCHEMA_VERSION = '1.14.0';
    const PREVIEW_SCHEMA_VERSION = '1.14.0';
    const CATALOGUE_SCHEMA_OPTION = 'iarf_lms_catalogue_image_schema_version';
    const PREVIEW_SCHEMA_OPTION = 'iarf_lms_preview_access_schema_version';
    const SESSION_COVER_SCHEMA_OPTION = 'iarf_lms_session_cover_schema_version';
    const SESSION_COVER_SCHEMA_VERSION = '1.14.3';
	const RESOURCE_READING_STARTS_SCHEMA_OPTION  = 'iarf_lms_resource_reading_starts_schema_version';
	const RESOURCE_READING_STARTS_SCHEMA_VERSION = '1.14.4';
    const GLOBAL_PENDING_OPTION = 'iarf_lms_localization_migration_pending';
    const OWN_PENDING_OPTION = 'iarf_lms_authoring_schema_migration_pending';
    const LIBRARY_PENDING_OPTION = 'free_library_localization_migration_pending';
    const STATE_PENDING_OPTION = 'iarf_lms_state_migration_pending';
    const LEARNING_PENDING_OPTION = 'iarf_lms_learning_migration_pending';
    const SUBTITLE_SCHEMA_OPTION = 'iarf_lms_subtitle_drafts_schema_version';
    const SUBTITLE_SCHEMA_VERSION = '1.13.8';

    const CATALOGUE_COLUMNS = [
        'catalogue_image_url',
        'catalogue_image_attachment_id',
        'catalogue_image_thumbnail_path',
        'catalogue_image_position_x',
        'catalogue_image_position_y',
    ];

    const PREVIEW_COLUMNS = [
        'id',
        'course_id',
        'user_id',
        'granted_by',
        'created_at',
        'expires_at',
        'revoked_at',
    ];

    public function preflight( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $this->print_report( $report );
        if ( ! $report['baseline_ok'] ) {
            WP_CLI::error( 'Baseline ' . $report['db_version'] . ' does not equal required ' . self::BASE_VERSION . '. Run the full controlled migration first: wp iarf-lms migration apply --yes. No data was changed.' );
        }
        if ( ! empty( $report['installer_blockers'] ) ) {
            WP_CLI::warning( 'Installer scope mismatch: ' . implode( '; ', $report['installer_blockers'] ) . '. Narrow apply will refuse until the full controlled migration covers this scope.' );
        }
        if ( ! empty( $report['prerequisite_blockers'] ) ) {
            WP_CLI::warning( 'Prerequisites incomplete: ' . implode( '; ', $report['prerequisite_blockers'] ) . '. Narrow apply will refuse until they are resolved.' );
        }
        if ( ! empty( $report['library_blockers'] ) ) {
            WP_CLI::warning( 'Library not ready: ' . implode( '; ', $report['library_blockers'] ) . '. Narrow apply will refuse until the Library migration verifies.' );
        }
		WP_CLI::success( 'Authoring-schema preflight complete for catalogue, preview, session-cover, and resource reading-starts. No data was changed.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
        if ( empty( $assoc_args['yes'] ) ) {
            WP_CLI::error( 'Refusing to mutate LMS schema without the explicit --yes flag.' );
        }
        $before = $this->audit();
        if ( ! $before['baseline_ok'] ) {
            WP_CLI::error( 'Baseline ' . $before['db_version'] . ' does not equal required ' . self::BASE_VERSION . '. Run the full controlled migration first: wp iarf-lms migration apply --yes. No data was changed.' );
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
		if ( empty( $before['resource_reading_starts']['query_ok'] ) ) {
			WP_CLI::error( 'Resource reading-start column metadata is not trustworthy: ' . implode( '; ', $before['resource_reading_starts']['blockers'] ) . '. No data was changed.' );
		}
		if ( ! in_array( $before['resource_reading_starts_marker'], array( '0.0.0', self::RESOURCE_READING_STARTS_SCHEMA_VERSION ), true ) ) {
			WP_CLI::error( 'Unsupported resource reading-starts schema marker ' . $before['resource_reading_starts_marker'] . '. Resolve the marker before applying this migration. No data was changed.' );
		}
        // Own-resume guard: a set global gate with an already-complete scope
        // must belong to an unrelated migration unless this command's own
        // marker proves it started the work. Never claim an unrelated gate.
        if ( ! empty( $before['scope_complete'] ) && '1' === (string) $before['global_pending'] && '1' !== (string) $before['own_pending'] ) {
            WP_CLI::error( 'Global LMS migration gate is set but this authoring scope is already complete. Refusing to clear a possibly unrelated pending flag. Resolve the owning migration first. No data was changed.' );
        }

        // Flag the gate before DDL only via this command. Any later failure
        // leaves it set so runtime writes keep failing closed until a repeat
        // apply converges.
        update_option( self::GLOBAL_PENDING_OPTION, '1', false );
        update_option( self::OWN_PENDING_OPTION, '1', false );

        $ddl = $this->apply_schema_ddl( $before );
        if ( is_wp_error( $ddl ) ) {
            WP_CLI::error( $ddl->get_error_message() . ' The pending gate was left set.' );
        }

		$resource_reading_starts = $this->resource_reading_starts_report();
		if ( empty( $resource_reading_starts['query_ok'] ) || empty( $resource_reading_starts['ready'] ) ) {
			WP_CLI::error( 'Resource reading-start column shape is unexpected after DDL: ' . implode( '; ', $resource_reading_starts['blockers'] ) . '. The pending gate was left set.' );
		}
		update_option( self::RESOURCE_READING_STARTS_SCHEMA_OPTION, self::RESOURCE_READING_STARTS_SCHEMA_VERSION, true );

        $backfill = $this->maybe_backfill_catalogue_positions();
        if ( is_wp_error( $backfill ) ) {
            WP_CLI::error( $backfill->get_error_message() . ' The pending gate was left set.' );
        }

        // Stamp each scope marker immediately after its own step succeeds so
        // an interrupted later step can never rerun the backfill and clobber
        // explicit catalogue crops on retry.
        update_option( self::CATALOGUE_SCHEMA_OPTION, self::CATALOGUE_SCHEMA_VERSION, true );
        update_option( self::PREVIEW_SCHEMA_OPTION, self::PREVIEW_SCHEMA_VERSION, true );
        $session_cover = $this->session_cover_columns_report();
        if ( ! $session_cover['ready'] ) {
            WP_CLI::error( 'Session cover columns have unexpected shapes after DDL. The pending gate was left set.' );
        }
        update_option( self::SESSION_COVER_SCHEMA_OPTION, self::SESSION_COVER_SCHEMA_VERSION, true );

        $after = $this->audit();
        $scope_blockers = array_merge(
            $after['installer_blockers'],
            $after['prerequisite_blockers'],
            $after['library_blockers'],
            $after['scope_blockers']
        );
        if ( ! empty( $scope_blockers ) ) {
            update_option( self::GLOBAL_PENDING_OPTION, '1', false );
            update_option( self::OWN_PENDING_OPTION, '1', false );
            $this->print_report( [ 'before' => $before, 'after' => $after, 'scope_blockers' => array_values( $scope_blockers ) ] );
            WP_CLI::error( 'Authoring-schema verification failed after DDL. The pending gate was left set.' );
        }

        // Clear the shared global gate only when no unrelated or Library
        // migration remains pending. State/learning/Library flags are owned
        // elsewhere and are never written here beyond being read.
        if ( $this->unrelated_migrations_clear() ) {
            update_option( self::GLOBAL_PENDING_OPTION, '0', false );
            update_option( self::OWN_PENDING_OPTION, '0', false );
        } else {
            update_option( self::GLOBAL_PENDING_OPTION, '1', false );
            update_option( self::OWN_PENDING_OPTION, '1', false );
        }

        $final = $this->audit();
        $this->print_report( [ 'before' => $before, 'after' => $final ] );
        if ( empty( $final['verified'] ) ) {
            WP_CLI::error( 'Authoring-schema migration remains pending: ' . implode( '; ', $final['blockers'] ) );
        }
		WP_CLI::success( 'Authoring schema applied and verified, including the resource reading-starts column. No provider, media, or publication state was changed.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args, $assoc_args );
        $report = $this->audit();
        $report['verified'] = empty( $report['blockers'] );
        $this->print_report( $report );
        if ( ! $report['verified'] ) {
            WP_CLI::error( 'Authoring-schema verification failed: ' . implode( '; ', $report['blockers'] ) );
        }
		WP_CLI::success( 'Authoring schema verified: catalogue columns, preview grants table and keys, session-cover columns, resource reading-starts column, scope markers, and a clear migration gate are exact.' );
    }

    /**
     * Read-only audit. Uses SHOW TABLES / SHOW COLUMNS / SHOW INDEX and
     * options only. Never performs DDL and never touches providers,
     * media rows, or publications.
     */
    public function audit() {
        global $wpdb;
        $db_version = (string) get_option( 'iarf_lms_db_version', '1.0.0' );
        $baseline_ok = ( $db_version === self::BASE_VERSION );

        $prerequisite_blockers = $this->prerequisite_blockers();
        $installer_blockers = $this->installer_blockers();
        $library_blockers = $this->library_blockers();

        $catalogue = $this->catalogue_columns_report();
        $preview = $this->preview_table_report();
        $session_cover = $this->session_cover_columns_report();
		$resource_reading_starts              = $this->resource_reading_starts_report();
        $catalogue_marker = (string) get_option( self::CATALOGUE_SCHEMA_OPTION, '0.0.0' );
        $preview_marker = (string) get_option( self::PREVIEW_SCHEMA_OPTION, '0.0.0' );
        $session_cover_marker = (string) get_option( self::SESSION_COVER_SCHEMA_OPTION, '0.0.0' );
		$resource_reading_starts_marker_value = get_option( self::RESOURCE_READING_STARTS_SCHEMA_OPTION, '0.0.0' );
		$resource_reading_starts_marker       = is_scalar( $resource_reading_starts_marker_value ) ? (string) $resource_reading_starts_marker_value : 'invalid';

        $scope_blockers = [];
        foreach ( $catalogue['bad'] as $column => $reason ) {
            $scope_blockers[] = 'catalogue column ' . $column . ' ' . $reason;
        }
        foreach ( $preview['blockers'] as $blocker ) {
            $scope_blockers[] = $blocker;
        }
        foreach ( $session_cover['bad'] as $column => $reason ) {
            $scope_blockers[] = 'session cover column ' . $column . ' ' . $reason;
        }
		foreach ( $resource_reading_starts['blockers'] as $blocker ) {
			$scope_blockers[] = $blocker;
		}
        if ( $catalogue_marker !== self::CATALOGUE_SCHEMA_VERSION ) {
            $scope_blockers[] = 'catalogue scope marker ' . $catalogue_marker . ' has not advanced to ' . self::CATALOGUE_SCHEMA_VERSION;
        }
        if ( $preview_marker !== self::PREVIEW_SCHEMA_VERSION ) {
            $scope_blockers[] = 'preview scope marker ' . $preview_marker . ' has not advanced to ' . self::PREVIEW_SCHEMA_VERSION;
        }
        if ( $session_cover_marker !== self::SESSION_COVER_SCHEMA_VERSION ) {
            $scope_blockers[] = 'session cover scope marker ' . $session_cover_marker . ' has not advanced to ' . self::SESSION_COVER_SCHEMA_VERSION;
        }
		if ( self::RESOURCE_READING_STARTS_SCHEMA_VERSION !== $resource_reading_starts_marker ) {
			$scope_blockers[] = 'resource reading-starts scope marker ' . $resource_reading_starts_marker . ' has not advanced to ' . self::RESOURCE_READING_STARTS_SCHEMA_VERSION;
		}
        $scope_complete = empty( $scope_blockers );

        $global_pending = (string) get_option( self::GLOBAL_PENDING_OPTION, '1' );
        $own_pending = (string) get_option( self::OWN_PENDING_OPTION, '0' );

        $blockers = [];
        if ( ! $baseline_ok ) {
            $blockers[] = 'baseline ' . $db_version . ' does not equal required ' . self::BASE_VERSION . ' (use the full controlled migration)';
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
        if ( $baseline_ok && empty( $installer_blockers ) && empty( $prerequisite_blockers ) && empty( $library_blockers ) ) {
            foreach ( $scope_blockers as $blocker ) {
                $blockers[] = $blocker;
            }
        }
        if ( '1' === $global_pending ) {
            $blockers[] = 'authoring-schema migration still pending (run wp iarf-lms authoring-schema apply --yes)';
        }

        return [
            'db_version' => $db_version,
            'baseline_ok' => $baseline_ok,
            'installer_version' => $this->installer_version(),
            'catalogue_columns' => $catalogue['columns'],
            'catalogue_ready' => $catalogue['ready'],
            'preview_table' => $preview['table'],
            'preview_exists' => $preview['exists'],
            'preview_ready' => $preview['ready'],
            'preview_keys' => $preview['keys'],
            'catalogue_marker' => $catalogue_marker,
            'preview_marker' => $preview_marker,
            'session_cover_columns' => $session_cover['columns'],
            'session_cover_ready' => $session_cover['ready'],
            'session_cover_marker' => $session_cover_marker,
			'resource_reading_starts'        => $resource_reading_starts,
			'resource_reading_starts_marker' => $resource_reading_starts_marker,
            'scope_complete' => $scope_complete,
            'scope_blockers' => array_values( $scope_blockers ),
            'global_pending' => $global_pending,
            'own_pending' => $own_pending,
            'installer_blockers' => $installer_blockers,
            'prerequisite_blockers' => $prerequisite_blockers,
            'library_blockers' => $library_blockers,
            'blockers' => array_values( $blockers ),
            'verified' => empty( $blockers ),
        ];
    }

    /**
     * Pinned physical prerequisites only: courses table plus cover crops,
     * attachments table plus exact document_options shape, subtitle-draft
     * table plus its 1.13.8 marker, and clear state/learning gates. No
     * provider, Drive, media, or publication state is inspected here.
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
        $course_columns = $this->table_column_names( $courses_table );
        foreach ( [ 'image_position_x', 'image_position_y' ] as $required ) {
            if ( ! in_array( $required, $course_columns, true ) ) {
                $blockers[] = 'cover position column ' . $required . ' missing (use the full controlled migration)';
            }
        }
        $attachments_table = (string) $wpdb->prefix . 'iarf_lms_attachments';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $attachments_table ) ) !== $attachments_table ) {
            $blockers[] = 'iarf_lms_attachments table missing (use the full controlled migration)';
        } else {
            $doc = $this->column_info( $attachments_table, 'document_options' );
            if ( ! $this->document_options_shape_ok( $doc ) ) {
                $blockers[] = 'document_options column missing or unexpected (use the full controlled migration)';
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

    /** Pinned base. Never derived from the installer: any other DB marker is refused, not claimed. */
    private function installer_version() {
        if ( class_exists( 'IARF_LMS_DB_Installer' ) && method_exists( 'IARF_LMS_DB_Installer', 'db_version' ) ) {
            $version = (string) IARF_LMS_DB_Installer::db_version();
            if ( '' !== $version ) {
                return $version;
            }
        }
        return self::BASE_VERSION;
    }

    private function installer_blockers() {
        $installer = $this->installer_version();
        if ( $installer !== self::BASE_VERSION ) {
            return [ 'installer scope ' . $installer . ' does not match this narrow migration base ' . self::BASE_VERSION . ' (use the full controlled migration)' ];
        }
        return [];
    }

    /**
     * Library readiness is a fail-closed option read plus physical table
     * presence only: while the Library controlled migration is pending, or
     * its items/versions tables are absent, this scope must not clear its
     * own gate. No Library reconciliation happens here.
     */
    private function library_blockers() {
        global $wpdb;
        $pending = (string) get_option( self::LIBRARY_PENDING_OPTION, 'yes' );
        if ( in_array( $pending, [ '1', 'yes' ], true ) ) {
            return [ 'Library controlled migration is pending (verify the Library migration before LMS apply)' ];
        }
        if ( is_object( $wpdb ) && isset( $wpdb->prefix ) && method_exists( $wpdb, 'prepare' ) && method_exists( $wpdb, 'get_var' ) ) {
            foreach ( [ 'free_library_items', 'free_library_item_versions' ] as $suffix ) {
                $table = (string) $wpdb->prefix . $suffix;
                if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
                    return [ 'Library table ' . $suffix . ' missing (verify the Library migration before LMS apply)' ];
                }
            }
            return [];
        }
        return [ 'database_unavailable' ];
    }

	/**
	 * Read the complete attachments column list and validate only reading_starts.
	 *
	 * @return array{table:string,exists:bool,ready:bool,query_ok:bool,column:array<string,mixed>|null,blockers:list<string>}
	 */
	private function resource_reading_starts_report() {
		global $wpdb;

		$table  = ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . 'iarf_lms_attachments';
		$report = array(
			'table'    => $table,
			'exists'   => false,
			'ready'    => false,
			'query_ok' => false,
			'column'   => null,
			'blockers' => array(),
		);

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'get_results' ) || ! property_exists( $wpdb, 'last_error' ) ) {
			$report['blockers'][] = 'resource reading-starts metadata query unavailable';
			return $report;
		}

		$rows             = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		$query_error      = (string) $wpdb->last_error;
		if ( '' !== $query_error ) {
			$report['blockers'][] = 'resource reading-starts metadata query failed';
			return $report;
		}
		if ( ! is_array( $rows ) ) {
			$report['blockers'][] = 'resource reading-starts metadata query returned a non-array result';
			return $report;
		}
		if ( empty( $rows ) ) {
			$report['blockers'][] = 'resource reading-starts metadata query returned no columns';
			return $report;
		}

		$malformed_fields = false;
		$matches          = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! array_key_exists( 'Field', $row ) || ! is_string( $row['Field'] ) || '' === $row['Field'] ) {
				$malformed_fields = true;
				continue;
			}
			if ( 'reading_starts' === $row['Field'] ) {
				$matches[] = $row;
			}
		}

		if ( $malformed_fields ) {
			$report['blockers'][] = 'resource reading-starts metadata contains malformed Field values';
		}
		if ( count( $matches ) > 1 ) {
			$report['exists']     = true;
			$report['column']     = reset( $matches );
			$report['blockers'][] = 'resource reading-starts metadata contains duplicate column rows';
		}
		if ( $malformed_fields || count( $matches ) > 1 ) {
			return $report;
		}

		$report['query_ok'] = true;
		if ( ! $matches ) {
			$report['blockers'][] = 'resource reading_starts column is missing';
			return $report;
		}

		$column           = reset( $matches );
		$report['exists'] = true;
		$report['column'] = $column;
		$type_ok          = array_key_exists( 'Type', $column ) && is_string( $column['Type'] ) && 'longtext' === strtolower( $column['Type'] );
		$null_ok          = array_key_exists( 'Null', $column ) && is_string( $column['Null'] ) && 'YES' === strtoupper( $column['Null'] );
		$default_ok       = array_key_exists( 'Default', $column ) && null === $column['Default'];
		if ( ! $type_ok || ! $null_ok || ! $default_ok ) {
			$report['blockers'][] = 'resource reading_starts column has unexpected type, nullability, or default';
			return $report;
		}

		$report['ready'] = true;
		return $report;
	}

	/**
	 * Add the one resource reading-starts column when its absence is proven.
	 *
	 * @return true|WP_Error True if the column is present and ready, otherwise a migration error.
	 */
	private function ensure_resource_reading_starts_column() {
		global $wpdb;

		$current = $this->resource_reading_starts_report();
		if ( empty( $current['query_ok'] ) ) {
			return new WP_Error( 'authoring_schema_reading_starts_metadata_unavailable', 'Resource reading-start column metadata is not trustworthy: ' . implode( '; ', $current['blockers'] ) . '.' );
		}
		if ( ! empty( $current['exists'] ) ) {
			if ( empty( $current['ready'] ) ) {
				return new WP_Error( 'authoring_schema_reading_starts_shape_unexpected', 'The existing resource reading_starts column has an unexpected shape and will not be changed.' );
			}
			return true;
		}

		$table            = $current['table'];
		$result           = $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN reading_starts longtext DEFAULT NULL" );
		$query_error      = (string) $wpdb->last_error;
		if ( false === $result || '' !== $query_error ) {
			return new WP_Error( 'authoring_schema_reading_starts_ddl_failed', 'Could not add the resource reading_starts column.' );
		}

		$after = $this->resource_reading_starts_report();
		if ( empty( $after['query_ok'] ) || empty( $after['ready'] ) ) {
			return new WP_Error( 'authoring_schema_reading_starts_verification_failed', 'The resource reading_starts column did not verify after DDL: ' . implode( '; ', $after['blockers'] ) . '.' );
		}
		return true;
	}

    private function table_exists( $table ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
            return false;
        }
        $found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        return $found === $table;
    }

    private function table_column_names( $table ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
            return [];
        }
        $columns = $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 );
        return is_array( $columns ) ? array_map( 'strval', $columns ) : [];
    }

    private function column_info( $table, $column ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return null;
        }
        $rows = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}` LIKE '{$column}'", ARRAY_A );
        if ( ! is_array( $rows ) || ! $rows ) {
            return null;
        }
        $row = (array) reset( $rows );
        return [
            'field' => (string) ( $row['Field'] ?? $row['field'] ?? '' ),
            'type' => (string) ( $row['Type'] ?? $row['type'] ?? '' ),
            'null' => strtoupper( (string) ( $row['Null'] ?? $row['null'] ?? '' ) ),
            'default' => array_key_exists( 'Default', $row ) ? $row['Default'] : ( array_key_exists( 'default', $row ) ? $row['default'] : null ),
            'extra' => (string) ( $row['Extra'] ?? $row['extra'] ?? '' ),
        ];
    }

    private function document_options_shape_ok( $column ) {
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

    private function catalogue_columns_report() {
        global $wpdb;
        $courses_table = ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . 'iarf_lms_courses';
        $columns = [];
        $bad = [];
        foreach ( self::CATALOGUE_COLUMNS as $name ) {
            $info = $this->column_info( $courses_table, $name );
            $columns[$name] = $info;
            $reason = $this->catalogue_column_issue( $name, $info );
            if ( null !== $reason ) {
                $bad[$name] = $reason;
            }
        }
        return [ 'columns' => $columns, 'bad' => $bad, 'ready' => empty( $bad ) ];
    }

    private function session_cover_columns_report() {
        global $wpdb;
        $definitions = [
            'iarf_lms_courses' => [
                'cover_mode' => 'varchar(20):NO:fixed',
                'header_layout' => 'varchar(20):NO:immersive',
                'header_image_fit' => 'varchar(20):NO:contain',
            ],
            'iarf_lms_syllabus' => [
                'image_attachment_id' => 'bigint(20):NO:0',
                'image_position_x' => 'decimal(5,2):NO:50',
                'image_position_y' => 'decimal(5,2):NO:50',
                'image_fit' => 'varchar(20):YES:NULL',
            ],
        ];
        $columns = [];
        $bad = [];
        foreach ( $definitions as $suffix => $fields ) {
            $table = (string) $wpdb->prefix . $suffix;
            foreach ( $fields as $name => $shape ) {
                $info = $this->column_info( $table, $name );
                $key = $suffix . '.' . $name;
                $columns[$key] = $info;
                if ( ! is_array( $info ) ) {
                    $bad[$key] = 'missing';
                    continue;
                }
                [ $type, $nullable, $default ] = explode( ':', $shape );
                $actual_type = strtolower( (string) $info['type'] );
                $type_ok = 'image_attachment_id' === $name
                    ? (bool) preg_match( '/^bigint(?:\(20\))?$/', $actual_type )
                    : $actual_type === $type;
                $actual_default = $info['default'];
                $default_ok = 'image_fit' === $name
                    ? null === $actual_default
                    : ( null !== $actual_default && ( in_array( $name, [ 'cover_mode', 'header_layout', 'header_image_fit' ], true ) ? (string) $actual_default === $default
                        : ( is_numeric( $actual_default ) && round( (float) $actual_default, 2 ) === (float) $default ) ) );
                if ( ! $type_ok || strtoupper( (string) $info['null'] ) !== $nullable || ! $default_ok ) {
                    $bad[$key] = 'has unexpected type, nullability, or default';
                }
            }
        }
        return [ 'columns' => $columns, 'bad' => $bad, 'ready' => ! $bad ];
    }

    /**
     * Exact installer contract per column: text (nullable) for URL/thumbnail,
     * bigint default 0 for the attachment id, decimal(5,2) NOT NULL default
     * 50.00 for each crop axis.
     */
    private function catalogue_column_issue( $name, $info ) {
        if ( ! is_array( $info ) ) {
            return 'missing after the controlled LMS schema upgrade';
        }
        if ( $name !== (string) ( $info['field'] ?? '' ) ) {
            return 'missing after the controlled LMS schema upgrade';
        }
        $type = strtolower( (string) ( $info['type'] ?? '' ) );
        $null = strtoupper( (string) ( $info['null'] ?? '' ) );
        $default = $info['default'] ?? null;
        if ( in_array( $name, [ 'catalogue_image_url', 'catalogue_image_thumbnail_path' ], true ) ) {
            if ( 'text' !== $type ) {
                return 'expected text, found ' . $type;
            }
            if ( 'YES' !== $null ) {
                return 'expected nullable, found Null=' . $null;
            }
            if ( null !== $default && '' !== (string) $default ) {
                return 'expected NULL default';
            }
            return null;
        }
        if ( 'catalogue_image_attachment_id' === $name ) {
            if ( false === strpos( $type, 'bigint' ) ) {
                return 'expected bigint, found ' . $type;
            }
            if ( 'YES' !== $null ) {
                return 'expected nullable, found Null=' . $null;
            }
            if ( '0' !== (string) $default ) {
                return 'expected DEFAULT 0';
            }
            return null;
        }
        // Crop axes.
        $normalized = str_replace( ' ', '', $type );
        if ( 'decimal(5,2)' !== $normalized ) {
            return 'expected decimal(5,2), found ' . $type;
        }
        if ( 'NO' !== $null ) {
            return 'expected NOT NULL, found Null=' . $null;
        }
        if ( 50.00 !== round( (float) $default, 2 ) ) {
            return 'expected DEFAULT 50.00';
        }
        return null;
    }

    private function preview_table_report() {
        global $wpdb;
        $table = ( is_object( $wpdb ) && isset( $wpdb->prefix ) ? (string) $wpdb->prefix : '' ) . 'iarf_lms_course_preview_grants';
        if ( ! $this->table_exists( $table ) ) {
            return [ 'table' => $table, 'exists' => false, 'ready' => false, 'keys' => [], 'blockers' => [ 'preview grants table iarf_lms_course_preview_grants missing after the controlled LMS schema upgrade' ] ];
        }
        $blockers = [];
        $names = $this->table_column_names( $table );
        foreach ( self::PREVIEW_COLUMNS as $required ) {
            if ( ! in_array( $required, $names, true ) ) {
                $blockers[] = 'preview grants column ' . $required . ' missing after the controlled LMS schema upgrade';
            }
        }
        $shape_blockers = $this->preview_column_shape_blockers( $table );
        foreach ( $shape_blockers as $blocker ) {
            $blockers[] = $blocker;
        }
        $keys = $this->preview_keys();
        $key_blockers = $this->preview_key_blockers( $keys );
        foreach ( $key_blockers as $blocker ) {
            $blockers[] = $blocker;
        }
        return [ 'table' => $table, 'exists' => true, 'ready' => empty( $blockers ), 'keys' => $keys, 'blockers' => array_values( $blockers ) ];
    }

    private function preview_column_shape_blockers( $table ) {
        $blockers = [];
        foreach ( self::PREVIEW_COLUMNS as $name ) {
            $info = $this->column_info( $table, $name );
            if ( ! is_array( $info ) ) {
                continue; // Missing-name blocker already recorded.
            }
            $type = strtolower( (string) ( $info['type'] ?? '' ) );
            $null = strtoupper( (string) ( $info['null'] ?? '' ) );
            $default = $info['default'] ?? null;
            $extra = strtolower( (string) ( $info['extra'] ?? '' ) );
            if ( in_array( $name, [ 'id', 'course_id', 'user_id', 'granted_by' ], true ) ) {
                if ( false === strpos( $type, 'bigint' ) ) {
                    $blockers[] = 'preview grants column ' . $name . ' expected bigint, found ' . $type;
                }
                if ( 'NO' !== $null ) {
                    $blockers[] = 'preview grants column ' . $name . ' expected NOT NULL';
                }
            } elseif ( in_array( $name, [ 'created_at', 'expires_at' ], true ) ) {
                if ( false === strpos( $type, 'datetime' ) ) {
                    $blockers[] = 'preview grants column ' . $name . ' expected datetime, found ' . $type;
                }
                if ( 'NO' !== $null ) {
                    $blockers[] = 'preview grants column ' . $name . ' expected NOT NULL';
                }
            } elseif ( 'revoked_at' === $name ) {
                if ( false === strpos( $type, 'datetime' ) ) {
                    $blockers[] = 'preview grants column revoked_at expected datetime, found ' . $type;
                }
                if ( 'YES' !== $null ) {
                    $blockers[] = 'preview grants column revoked_at expected nullable';
                }
                if ( null !== $default ) {
                    $blockers[] = 'preview grants column revoked_at expected NULL default';
                }
            }
            if ( 'id' === $name && false === strpos( $extra, 'auto_increment' ) ) {
                $blockers[] = 'preview grants column id expected AUTO_INCREMENT';
            }
        }
        return $blockers;
    }

    private function preview_keys() {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! isset( $wpdb->prefix ) ) {
            return [];
        }
        $table = (string) $wpdb->prefix . 'iarf_lms_course_preview_grants';
        $rows = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
        if ( ! is_array( $rows ) ) {
            return [];
        }
        $keys = [];
        foreach ( $rows as $row ) {
            $row = (array) $row;
            $name = (string) ( $row['Key_name'] ?? $row['key_name'] ?? '' );
            if ( '' === $name ) {
                continue;
            }
            $keys[$name][] = [
                'column' => (string) ( $row['Column_name'] ?? $row['column_name'] ?? '' ),
                'seq' => (int) ( $row['Seq_in_index'] ?? $row['seq_in_index'] ?? 0 ),
                'non_unique' => (int) ( $row['Non_unique'] ?? $row['non_unique'] ?? 1 ),
            ];
        }
        foreach ( $keys as $name => $cols ) {
            usort( $cols, static function ( $a, $b ) { return $a['seq'] <=> $b['seq']; } );
            $keys[$name] = $cols;
        }
        return $keys;
    }

    private function preview_key_blockers( $keys ) {
        $blockers = [];
        $ordered = static function ( $entries ) {
            return array_map( 'strval', array_column( $entries, 'column' ) );
        };
        if ( ! isset( $keys['PRIMARY'] ) || [ 'id' ] !== $ordered( $keys['PRIMARY'] ) ) {
            $blockers[] = 'preview grants PRIMARY KEY (id) missing after the controlled LMS schema upgrade';
        }
        if ( ! isset( $keys['course_user'] ) || [ 'course_id', 'user_id' ] !== $ordered( $keys['course_user'] ) ) {
            $blockers[] = 'preview grants UNIQUE KEY course_user (course_id, user_id) missing after the controlled LMS schema upgrade';
        } elseif ( 0 !== (int) $keys['course_user'][0]['non_unique'] ) {
            $blockers[] = 'preview grants KEY course_user must be UNIQUE';
        }
        if ( ! isset( $keys['user_expiry'] ) || [ 'user_id', 'expires_at' ] !== $ordered( $keys['user_expiry'] ) ) {
            $blockers[] = 'preview grants KEY user_expiry (user_id, expires_at) missing after the controlled LMS schema upgrade';
        }
        if ( ! isset( $keys['course_expiry'] ) || [ 'course_id', 'expires_at' ] !== $ordered( $keys['course_expiry'] ) ) {
            $blockers[] = 'preview grants KEY course_expiry (course_id, expires_at) missing after the controlled LMS schema upgrade';
        }
        return $blockers;
    }

    /**
     * The only DDL owned by this scope: missing catalogue/session-cover columns
     * plus the preview grants table. Existing columns with a wrong shape are never
     * silently repaired here; the post-DDL shape check fails closed instead.
     * No other table, index, seed, backfill, or publication operation runs.
     */
    private function apply_schema_ddl( $before ) {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'query' ) ) {
            return new WP_Error( 'authoring_schema_database_unavailable', 'The database handle is unavailable.' );
        }
		$reading_starts_result = $this->ensure_resource_reading_starts_column();
		if ( is_wp_error( $reading_starts_result ) ) {
			return $reading_starts_result;
		}
        $courses_table = (string) $wpdb->prefix . 'iarf_lms_courses';
        if ( ! $this->table_exists( $courses_table ) ) {
            return new WP_Error( 'authoring_schema_table_missing', 'The courses table is missing. Use the full controlled migration.' );
        }
        $definitions = [
            'catalogue_image_url' => 'text NULL',
            'catalogue_image_attachment_id' => 'bigint(20) DEFAULT 0',
            'catalogue_image_thumbnail_path' => 'text NULL',
            'catalogue_image_position_x' => 'decimal(5,2) DEFAULT 50.00 NOT NULL',
            'catalogue_image_position_y' => 'decimal(5,2) DEFAULT 50.00 NOT NULL',
        ];
        $before_names = $this->table_column_names( $courses_table );
        foreach ( $definitions as $column => $definition ) {
            if ( in_array( $column, $before_names, true ) ) {
                continue; // Wrong-shape columns fail closed at verify, never repaired here.
            }
            // Re-read before each ADD so a retry never duplicates a column.
            $current = $this->table_column_names( $courses_table );
            if ( in_array( $column, $current, true ) ) {
                continue;
            }
            $result = $wpdb->query( "ALTER TABLE `{$courses_table}` ADD COLUMN `{$column}` {$definition}" );
            if ( false === $result && ! empty( $wpdb->last_error ) ) {
                return new WP_Error( 'authoring_schema_ddl_failed', 'Could not add the ' . $column . ' column.' );
            }
            if ( false === $result ) {
                $confirm = $this->column_info( $courses_table, $column );
                if ( ! is_array( $confirm ) ) {
                    return new WP_Error( 'authoring_schema_ddl_failed', 'Could not add the ' . $column . ' column.' );
                }
            }
        }
        foreach ( [
            'iarf_lms_courses' => [
                'cover_mode' => "varchar(20) DEFAULT 'fixed' NOT NULL",
                'header_layout' => "varchar(20) DEFAULT 'immersive' NOT NULL",
                'header_image_fit' => "varchar(20) DEFAULT 'contain' NOT NULL",
            ],
            'iarf_lms_syllabus' => [
                'image_attachment_id' => 'bigint(20) DEFAULT 0 NOT NULL',
                'image_position_x' => 'decimal(5,2) DEFAULT 50.00 NOT NULL',
                'image_position_y' => 'decimal(5,2) DEFAULT 50.00 NOT NULL',
                'image_fit' => 'varchar(20) DEFAULT NULL',
            ],
        ] as $suffix => $fields ) {
            $table = (string) $wpdb->prefix . $suffix;
            if ( ! $this->table_exists( $table ) ) return new WP_Error( 'authoring_schema_table_missing', 'The ' . $suffix . ' table is missing.' );
            foreach ( $fields as $column => $definition ) {
                if ( $this->column_info( $table, $column ) ) continue;
                if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}" )
                    && ! $this->column_info( $table, $column ) ) {
                    return new WP_Error( 'authoring_schema_ddl_failed', 'Could not add ' . $column . '.' );
                }
            }
        }
        if ( ! $this->session_cover_columns_report()['ready'] ) {
            return new WP_Error( 'authoring_schema_ddl_failed', 'Session cover column shapes are unexpected after DDL.' );
        }

        $columns_ok = true;
        foreach ( self::CATALOGUE_COLUMNS as $column ) {
            if ( null !== $this->catalogue_column_issue( $column, $this->column_info( $courses_table, $column ) ) ) {
                $columns_ok = false;
                break;
            }
        }
        if ( ! $columns_ok ) {
            return new WP_Error( 'authoring_schema_ddl_failed', 'The catalogue image column shapes are unexpected after DDL. No scope marker was advanced.' );
        }

        $table_result = $this->ensure_preview_grants_table();
        if ( is_wp_error( $table_result ) ) {
            return $table_result;
        }
        $preview = $this->preview_table_report();
        if ( empty( $preview['ready'] ) ) {
            return new WP_Error( 'authoring_schema_ddl_failed', 'The preview grants table shape is unexpected after DDL: ' . implode( '; ', $preview['blockers'] ) );
        }
        return true;
    }

    private function ensure_preview_grants_table() {
        global $wpdb;
        $table = (string) $wpdb->prefix . 'iarf_lms_course_preview_grants';
        if ( $this->table_exists( $table ) ) {
            return true;
        }
        $charset = method_exists( $wpdb, 'get_charset_collate' ) ? (string) $wpdb->get_charset_collate() : '';
        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            course_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            granted_by bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            expires_at datetime NOT NULL,
            revoked_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY course_user (course_id, user_id),
            KEY user_expiry (user_id, expires_at),
            KEY course_expiry (course_id, expires_at)
        ) ENGINE=InnoDB {$charset}";
        $result = $wpdb->query( $sql );
        if ( false === $result && ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'authoring_schema_ddl_failed', 'Could not create the preview grants table.' );
        }
        if ( ! $this->table_exists( $table ) ) {
            return new WP_Error( 'authoring_schema_ddl_failed', 'Could not create the preview grants table.' );
        }
        return true;
    }

    /**
     * One-time catalogue crop backfill. Runs only while the catalogue scope
     * marker is below target and copies the legacy cover crop only onto rows
     * still at the 50.00 default, so explicit catalogue crops set before a
     * retry survive. The marker stamps only on query success.
     */
    private function maybe_backfill_catalogue_positions() {
        global $wpdb;
        $marker = (string) get_option( self::CATALOGUE_SCHEMA_OPTION, '0.0.0' );
        if ( $marker === self::CATALOGUE_SCHEMA_VERSION ) {
            return true;
        }
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'query' ) ) {
            return new WP_Error( 'authoring_schema_database_unavailable', 'The database handle is unavailable.' );
        }
        $table = (string) $wpdb->prefix . 'iarf_lms_courses';
        $result = $wpdb->query(
            "UPDATE `{$table}`
              SET `updated_at` = CASE WHEN `catalogue_image_position_x` = `image_position_x` AND `catalogue_image_position_y` = `image_position_y` THEN `updated_at` ELSE UTC_TIMESTAMP() END,
                  `catalogue_image_position_x` = `image_position_x`,
                  `catalogue_image_position_y` = `image_position_y`
              WHERE `catalogue_image_position_x` = 50.00
                AND `catalogue_image_position_y` = 50.00"
        );
        if ( false === $result && ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'catalogue_image_backfill_failed', 'Could not initialize catalogue image positions.' );
        }
        if ( false === $result ) {
            return new WP_Error( 'catalogue_image_backfill_failed', 'Could not initialize catalogue image positions.' );
        }
        return true;
    }

    private function print_report( $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
    }
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
    WP_CLI::add_command( 'iarf-lms authoring-schema', 'IARF_LMS_Authoring_Schema_Migration_Command' );
}
