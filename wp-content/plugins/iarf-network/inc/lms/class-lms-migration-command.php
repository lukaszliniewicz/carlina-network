<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/services/class-media-source-url-policy.php';

/**
 * Controlled localization/media reconciliation.
 *
 *   wp iarf-lms migration preflight [--check-gdrive]
 *   wp iarf-lms migration apply --yes [--check-gdrive]
 *   wp iarf-lms migration verify [--check-gdrive]
 *
 * The command never deletes a Library item/version or a remote Drive/YouTube
 * asset. Broken ownership and provider references are retained as quarantined
 * evidence, while compatibility columns are cleared or rebuilt only from a
 * verified ready Library version.
 */
class IARF_LMS_Migration_Command {
    private const PENDING_OPTION = 'iarf_lms_localization_migration_pending';
    private const QUARANTINE_OPTION = 'iarf_lms_localization_migration_quarantine';
    private const DRIVE_AUDIT_OPTION = 'iarf_lms_localization_migration_drive_audit';
    private const SOURCE_ITEM_PREFIX = 'iarf-lms-source-course-';

    public function preflight( $args, $assoc_args ) {
        unset( $args );
        $report = $this->audit( ! empty( $assoc_args['check-gdrive'] ) );
        $this->print_report( $report );
        if ( empty( $report['schema']['ready'] ) ) WP_CLI::warning( 'Additive LMS 1.11 schema is not installed yet; deploy code before apply.' );
        if ( empty( $report['library']['schema_ready'] ) ) WP_CLI::warning( 'The additive Library localization/media schema must be migrated before LMS apply.' );
        if ( ! empty( $report['gdrive']['required'] ) && empty( $report['gdrive']['checked'] ) ) {
            WP_CLI::warning( 'Retained Google Drive IDs exist. Apply and verify require --check-gdrive.' );
        }
        WP_CLI::success( 'Preflight complete. No data was changed.' );
    }

    public function apply( $args, $assoc_args ) {
        unset( $args );
		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::error( 'Refusing to mutate data without the explicit --yes flag.' );
			return;
		}

		$installed_version = get_option( 'iarf_lms_db_version', false );
		if ( ! is_string( $installed_version ) || strlen( $installed_version ) > 32 || 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\z/D', $installed_version ) ) {
			WP_CLI::error( 'Cannot establish the LMS database version. Refusing full media reconciliation without a supported historical baseline. No data was changed.' );
			return;
		}
		if ( version_compare( $installed_version, '1.14.0', '>=' ) ) {
			WP_CLI::error( 'Full LMS media reconciliation is retired for schema 1.14.0 and newer. Use the scoped schema, ownership-marker or canonical-media maintenance commands. No data was changed.' );
			return;
		}

        $check_gdrive = ! empty( $assoc_args['check-gdrive'] );
        $before = $this->audit( $check_gdrive );
        if ( empty( $before['library']['schema_ready'] ) ) {
            WP_CLI::error( 'Library 1.7 localization/media tables and columns must be migrated before LMS apply.' );
        }
        if ( ! empty( $before['library']['migration_pending'] ) ) {
            WP_CLI::error( 'The Library controlled localization/media migration must verify successfully before LMS apply.' );
        }
        if ( ! empty( $before['audit_errors'] ) ) {
            WP_CLI::error( 'LMS preflight audit failed; repair the reported audit errors before apply. No data was changed.' );
        }
        if ( ! empty( $before['published_media_issues'] ) ) {
            WP_CLI::error( 'Published media references require scoped repair before LMS apply; no automatic publication will be performed.' );
        }
        $this->assert_drive_audit_for_apply( $before );

        // Mark the gate before DDL. If any later phase fails, feature flags
        // remain blocked and a repeat apply safely converges on the same rows.
        update_option( self::PENDING_OPTION, '1', false );
        $upgrade = IARF_LMS_DB_Installer::complete_controlled_upgrade();
        if ( is_wp_error( $upgrade ) ) WP_CLI::error( $upgrade->get_error_message() );

        $installed = $this->audit( false, $before['gdrive'] );
        if ( empty( $installed['schema']['ready'] ) ) WP_CLI::error( 'The additive LMS schema is incomplete after the controlled upgrade.' );

        $result = $this->apply_reconciliation( $before['gdrive'] );
        if ( is_wp_error( $result ) ) WP_CLI::error( $result->get_error_message() );

        $after = $this->audit( false, $before['gdrive'] );
        $blockers = $this->blocking_issues( $after, false );
        if ( $blockers ) {
            $this->print_report( [ 'before' => $before, 'applied' => $result, 'after' => $after, 'blockers' => $blockers ] );
            WP_CLI::error( 'Reconciliation remains pending: ' . implode( '; ', $blockers ) );
        }

        update_option( self::DRIVE_AUDIT_OPTION, $this->drive_audit_receipt( $after['gdrive'] ), false );
        update_option( self::PENDING_OPTION, '0', false );
        $after = $this->audit( false, $after['gdrive'] );
        $this->print_report( [ 'before' => $before, 'applied' => $result, 'after' => $after ] );
        WP_CLI::success( 'Controlled LMS localization/media reconciliation applied. No remote Drive or YouTube asset was deleted.' );
    }

    public function verify( $args, $assoc_args ) {
        unset( $args );
        $report = $this->audit( ! empty( $assoc_args['check-gdrive'] ) );
        $blockers = $this->blocking_issues( $report, true );
        $report['verified'] = empty( $blockers );
        $report['blockers'] = $blockers;
        $this->print_report( $report );
        if ( $blockers ) WP_CLI::error( 'Verification failed: ' . implode( '; ', $blockers ) );
        WP_CLI::success( 'Verification passed: every ready LMS source has a ready owned Library version and all migration gates are clear.' );
    }

    private function audit( $check_gdrive, $drive_override = null ) {
        global $wpdb;
        $audit_errors = [];
        $capture_db_error = static function ( $context ) use ( $wpdb, &$audit_errors ) {
            if ( empty( $wpdb->last_error ) ) return;
            $audit_errors[] = [ 'context' => (string) $context, 'message' => (string) $wpdb->last_error ];
            $wpdb->last_error = '';
        };
        $required_tables = [
            'iarf_content_languages', 'iarf_lms_course_languages', 'iarf_lms_localizations',
            'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_course_revisions',
            'iarf_lms_sync_jobs', 'iarf_lms_metrics', 'iarf_lms_subtitle_drafts',
            'iarf_lms_course_preview_grants',
        ];
        $tables = [];
        foreach ( $required_tables as $suffix ) $tables[$suffix] = $this->table_exists( $wpdb->prefix . $suffix );
        $sync_job_columns = $tables['iarf_lms_sync_jobs'] ? $this->table_columns( $wpdb->prefix . 'iarf_lms_sync_jobs' ) : [];
        $missing_sync_job_columns = array_values( array_diff( [ 'id', 'job_status', 'locked_at', 'lease_token' ], $sync_job_columns ) );
        $track_columns = $tables['iarf_lms_media_tracks'] ? $this->table_columns( $wpdb->prefix . 'iarf_lms_media_tracks' ) : [];
        $missing_track_columns = array_values( array_diff( [ 'id', 'role', 'dub_mode', 'language_code', 'timeline_group', 'readiness_status' ], $track_columns ) );
        $course_columns = $this->table_columns( $wpdb->prefix . 'iarf_lms_courses' );
        $missing_cover_columns = array_values( array_diff( [ 'image_position_x', 'image_position_y' ], $course_columns ) );
        $missing_catalogue_columns = array_values( array_diff(
            [ 'catalogue_image_url', 'catalogue_image_attachment_id', 'catalogue_image_thumbnail_path', 'catalogue_image_position_x', 'catalogue_image_position_y' ],
            $course_columns
        ) );
        $schema_ready = ! in_array( false, $tables, true ) && ! $missing_sync_job_columns && ! $missing_track_columns && ! $missing_cover_columns && ! $missing_catalogue_columns;

        $items = $wpdb->prefix . 'free_library_items';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $library_tables = [ 'items' => $this->table_exists( $items ), 'versions' => $this->table_exists( $versions ) ];
        $required_item_columns = [ 'id', 'parent_id', 'language_code', 'content_revision', 'title', 'slug', 'author_id', 'status', 'is_unlisted', 'post_to_activity', 'access_level', 'lms_mode', 'extra_data', 'visibility', 'date_created', 'date_modified' ];
        $required_version_columns = [ 'id', 'item_id', 'author_id', 'file_type', 'source_type', 'source_value', 'is_encrypted', 'original_filename', 'language_code', 'variant_label', 'version_role', 'is_primary', 'timeline_group', 'source_version_id', 'source_metadata', 'readiness_status', 'playback_compatible', 'provider_managed', 'source_hash', 'date_created' ];
        $item_columns = $library_tables['items'] ? $this->table_columns( $items ) : [];
        $version_columns = $library_tables['versions'] ? $this->table_columns( $versions ) : [];
        $missing_item_columns = array_values( array_diff( $required_item_columns, $item_columns ) );
        $missing_version_columns = array_values( array_diff( $required_version_columns, $version_columns ) );
        $library_schema_ready = ! in_array( false, $library_tables, true ) && ! $missing_item_columns && ! $missing_version_columns;
        $published_media_issues = [];

        $orphans = [
            'syllabus_media' => 0,
            'syllabus_subtitle' => 0,
            'attachment_media' => 0,
            'ready_lms_sources' => 0,
            'ready_tracks_without_sources' => 0,
        ];
        $stale_links = [ 'courses' => 0, 'syllabus' => 0, 'attachments' => 0 ];
        $library_counts = [
            'orphan_versions' => 0,
            'active_orphan_versions' => 0,
            'orphan_source_lineage' => 0,
            'orphan_items' => 0,
            'noncanonical_ready_subtitles' => 0,
            'unsafe_lms_source_items' => 0,
        ];

        if ( $library_schema_ready ) {
            $syllabus = $wpdb->prefix . 'iarf_lms_syllabus';
            $attachments = $wpdb->prefix . 'iarf_lms_attachments';
            $courses = $wpdb->prefix . 'iarf_lms_courses';
            $orphans['syllabus_media'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$syllabus} s LEFT JOIN {$versions} v ON v.id=s.file_version_id WHERE s.file_version_id>0 AND v.id IS NULL" );
            $orphans['syllabus_subtitle'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$syllabus} s LEFT JOIN {$versions} v ON v.id=s.subtitle_version_id WHERE s.subtitle_version_id>0 AND v.id IS NULL" );
            $orphans['attachment_media'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$attachments} a LEFT JOIN {$versions} v ON v.id=a.file_version_id WHERE a.file_version_id>0 AND v.id IS NULL" );
            $stale_links['courses'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$courses} c LEFT JOIN {$items} i ON i.id=c.library_item_id WHERE c.library_item_id>0 AND i.id IS NULL" );
            $stale_links['syllabus'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$syllabus} s LEFT JOIN {$items} i ON i.id=s.library_item_id WHERE s.library_item_id>0 AND i.id IS NULL" );
            $stale_links['attachments'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$attachments} a LEFT JOIN {$items} i ON i.id=a.library_item_id WHERE a.library_item_id>0 AND i.id IS NULL" );
            $library_counts['orphan_versions'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$versions} v LEFT JOIN {$items} i ON i.id=v.item_id WHERE v.item_id<=0 OR i.id IS NULL" );
            $library_counts['active_orphan_versions'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$versions} v LEFT JOIN {$items} i ON i.id=v.item_id WHERE (v.item_id<=0 OR i.id IS NULL) AND v.readiness_status<>'quarantined'" );
            $library_counts['orphan_source_lineage'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$versions} v LEFT JOIN {$versions} source ON source.id=v.source_version_id WHERE v.source_version_id>0 AND source.id IS NULL AND v.readiness_status<>'quarantined'" );
            $library_counts['orphan_items'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$items} child LEFT JOIN {$items} parent ON parent.id=child.parent_id WHERE child.parent_id>0 AND parent.id IS NULL" );
            $library_counts['noncanonical_ready_subtitles'] = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$versions} WHERE version_role='subtitle' AND readiness_status='ready'
                 AND (source_type<>'local_file' OR LOWER(COALESCE(file_type,''))<>'text/vtt'
                      OR LOWER(COALESCE(original_filename,'')) NOT LIKE '%.vtt'
                      OR COALESCE(source_hash,'')='' OR playback_compatible<>1)"
            );
            $library_counts['unsafe_lms_source_items'] = (int) $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$items} WHERE slug LIKE %s AND (lms_mode<>1 OR status<>'draft' OR is_unlisted<>1 OR visibility<>'private')",
                $wpdb->esc_like( self::SOURCE_ITEM_PREFIX ) . '%'
            ) );
        }

        if ( $schema_ready && $library_schema_ready ) {
            $tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
            $sources = $wpdb->prefix . 'iarf_lms_media_sources';
            $orphans['ready_lms_sources'] = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM {$sources} ms
                 INNER JOIN {$tracks} mt ON mt.id=ms.track_id
                 LEFT JOIN {$versions} v ON v.id=ms.library_version_id
                 LEFT JOIN {$items} i ON i.id=v.item_id
                 WHERE ms.readiness_status='ready' AND (
                    ms.library_version_id<=0 OR v.id IS NULL OR i.id IS NULL OR v.readiness_status<>'ready'
                    OR v.version_role<>mt.role OR COALESCE(v.language_code,'und')<>mt.language_code
                    OR LOWER(TRIM(COALESCE(v.source_value,''))) IN ('','0','null','undefined')
                    OR (v.source_type='youtube' AND v.source_value NOT REGEXP '^[A-Za-z0-9_-]{11}$')
                    OR (mt.role='subtitle' AND (v.source_type<>'local_file' OR LOWER(COALESCE(v.file_type,''))<>'text/vtt' OR LOWER(COALESCE(v.original_filename,'')) NOT LIKE '%.vtt' OR COALESCE(v.source_hash,'')='' OR v.playback_compatible<>1))
                 )"
            );
            $orphans['ready_tracks_without_sources'] = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM (
                    SELECT mt.id FROM {$tracks} mt LEFT JOIN {$sources} ms ON ms.track_id=mt.id AND ms.readiness_status='ready'
                    WHERE mt.readiness_status='ready' GROUP BY mt.id HAVING COUNT(ms.id)=0
                 ) empty_ready_tracks"
            );
        }

        if ( $schema_ready && $library_schema_ready ) {
            $published_media_issues = $this->audit_published_media_references( $audit_errors );
        }

        $phantom = 0;
        $legacy_languages = 0;
        $unknown_subtitle_languages = [ 'count' => 0, 'syllabus' => [], 'tracks' => [], 'versions' => [] ];
        $syllabus_table = $wpdb->prefix . 'iarf_lms_syllabus';
        $syllabus_columns = $this->table_exists( $syllabus_table ) ? $this->table_columns( $syllabus_table ) : [];
        if ( $syllabus_columns ) {
            $phantom_columns = array_values( array_intersect( [ 'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'recording_url' ], $syllabus_columns ) );
            if ( $phantom_columns ) {
                $conditions = array_map( static function ( $column ) { return "({$column} IS NOT NULL AND (TRIM({$column})='' OR LOWER(TRIM({$column})) IN ('0','undefined','null')))"; }, $phantom_columns );
                $phantom += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$syllabus_table} WHERE " . implode( ' OR ', $conditions ) );
            }
            if ( ! array_diff( [ 'subtitle_language', 'subtitle_version_id', 'subtitle_gdrive_id' ], $syllabus_columns ) ) {
                foreach ( (array) $wpdb->get_results( "SELECT subtitle_language,subtitle_version_id,subtitle_gdrive_id FROM {$syllabus_table}", ARRAY_A ) as $subtitle_row ) {
                    $raw_language = trim( (string) ( $subtitle_row['subtitle_language'] ?? '' ) );
                    $has_subtitle = (int) ( $subtitle_row['subtitle_version_id'] ?? 0 ) > 0
                        || $this->valid_provider_value( $subtitle_row['subtitle_gdrive_id'] ?? '' );
                    if ( ! $has_subtitle ) {
                        // A detached/missing optional subtitle has no language.
                        // Any retained language is stale compatibility metadata.
                        if ( '' !== $raw_language ) $phantom++;
                        continue;
                    }
                    if ( $this->normalize_language( $raw_language, 'und' ) !== $raw_language ) $legacy_languages++;
                }
            }
            if ( ! array_diff( [ 'id', 'course_id', 'subtitle_language', 'subtitle_version_id', 'subtitle_gdrive_id' ], $syllabus_columns ) ) $unknown_subtitle_languages['syllabus'] = (array) $wpdb->get_results(
                "SELECT id,course_id,subtitle_version_id,subtitle_gdrive_id FROM {$syllabus_table}
                 WHERE LOWER(TRIM(COALESCE(subtitle_language,''))) IN ('','und')
                   AND (subtitle_version_id>0 OR COALESCE(subtitle_gdrive_id,'')<>'')",
                ARRAY_A
            );
            $capture_db_error( 'LMS syllabus preflight' );
        }
        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        $course_columns = $this->table_exists( $courses_table ) ? $this->table_columns( $courses_table ) : [];
        if ( in_array( 'source_language', $course_columns, true ) ) {
            foreach ( (array) $wpdb->get_col( "SELECT source_language FROM {$courses_table}" ) as $language ) {
                if ( $this->normalize_language( $language, 'en' ) !== (string) $language ) $legacy_languages++;
            }
            $capture_db_error( 'LMS course-language preflight' );
        }
        if ( $this->table_exists( $wpdb->prefix . 'iarf_lms_attachments' ) ) {
            $phantom += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_attachments WHERE LOWER(TRIM(COALESCE(gdrive_file_id,''))) IN ('0','undefined','null') OR LOWER(TRIM(COALESCE(url,''))) IN ('0','undefined','null')" );
        }
        if ( $this->table_exists( $wpdb->prefix . 'iarf_lms_media_tracks' ) ) {
            $unknown_subtitle_languages['tracks'] = (array) $wpdb->get_results(
                "SELECT id,course_id,entity_type,entity_id,readiness_status FROM {$wpdb->prefix}iarf_lms_media_tracks
                 WHERE role='subtitle' AND language_code='und'",
                ARRAY_A
            );
        }
        if ( $this->table_exists( $versions ) && ! array_diff( [ 'id', 'item_id', 'version_role', 'language_code' ], $version_columns ) ) {
            $ready_select = in_array( 'readiness_status', $version_columns, true ) ? 'readiness_status' : "'legacy' AS readiness_status";
            $source_type_select = in_array( 'source_type', $version_columns, true ) ? 'source_type' : "'' AS source_type";
            $source_value_select = in_array( 'source_value', $version_columns, true ) ? 'source_value' : "'' AS source_value";
            $unknown_subtitle_languages['versions'] = (array) $wpdb->get_results(
                "SELECT id,item_id,{$ready_select},{$source_type_select},{$source_value_select} FROM {$versions}
                 WHERE version_role='subtitle' AND COALESCE(language_code,'und')='und'",
                ARRAY_A
            );
            $capture_db_error( 'Library subtitle-language preflight from LMS' );
        }
        $unknown_subtitle_languages['count'] = count( $unknown_subtitle_languages['syllabus'] )
            + count( $unknown_subtitle_languages['tracks'] )
            + count( $unknown_subtitle_languages['versions'] );

        $missing_baselines = $schema_ready ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_courses WHERE status='published' AND published_revision_id=0" ) : 0;
        if ( is_array( $drive_override ) ) $gdrive = $this->filter_drive_audit( $drive_override, $this->collect_drive_ids() );
        else $gdrive = $check_gdrive ? $this->audit_gdrive() : $this->unchecked_drive_audit();

        return [
            'schema' => [
                'ready' => $schema_ready,
                'tables' => $tables,
                'missing_sync_job_columns' => $missing_sync_job_columns,
                'missing_track_columns' => $missing_track_columns,
                'missing_cover_columns' => $missing_cover_columns,
                'missing_catalogue_columns' => $missing_catalogue_columns,
                'db_version' => get_option( 'iarf_lms_db_version', '' ),
            ],
            'pending' => get_option( self::PENDING_OPTION, '1' ) === '1',
            'library' => [
                'schema_ready' => $library_schema_ready,
                'tables' => $library_tables,
                'missing_item_columns' => $missing_item_columns,
                'missing_version_columns' => $missing_version_columns,
                'migration_pending' => in_array( (string) get_option( 'free_library_localization_migration_pending', 'yes' ), [ '1', 'yes' ], true ),
                'counts' => $library_counts,
            ],
            'orphans' => $orphans,
            'stale_library_item_links' => $stale_links,
            'phantom_media_values' => $phantom,
            'legacy_language_values' => $legacy_languages,
            'unknown_subtitle_languages' => $unknown_subtitle_languages,
            'audit_errors' => $audit_errors,
            'published_media_issues' => $published_media_issues,
            'published_courses_without_revision' => $missing_baselines,
            'gdrive' => $gdrive,
            'quarantine' => get_option( self::QUARANTINE_OPTION, [] ),
        ];
    }

    /** Audit ready media retained by the currently published immutable snapshot. */
    private function audit_published_media_references( array &$audit_errors ) {
        global $wpdb;
        $courses = $wpdb->prefix . 'iarf_lms_courses';
        $revisions = $wpdb->prefix . 'iarf_lms_course_revisions';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $items = $wpdb->prefix . 'free_library_items';
        $rows = $wpdb->get_results(
            "SELECT c.id AS course_id,c.published_revision_id AS revision_id,r.payload
             FROM {$courses} c INNER JOIN {$revisions} r ON r.id=c.published_revision_id
             WHERE c.status='published' AND c.published_revision_id>0 AND r.revision_state='published'",
            ARRAY_A
        );
        if ( false === $rows || ! empty( $wpdb->last_error ) ) {
            $audit_errors[] = [
                'context' => 'LMS published media audit',
                'message' => (string) ( $wpdb->last_error ?: 'Could not read current published LMS revisions.' ),
            ];
            $wpdb->last_error = '';
            return [];
        }

        $references = [];
        foreach ( (array) $rows as $row ) {
            $course_id = (int) ( $row['course_id'] ?? 0 );
            $revision_id = (int) ( $row['revision_id'] ?? 0 );
            $snapshot = json_decode( (string) ( $row['payload'] ?? '' ), true );
            if ( ! is_array( $snapshot ) || ! array_key_exists( 'media_tracks', $snapshot ) || ! is_array( $snapshot['media_tracks'] ) ) {
                $audit_errors[] = [
                    'context' => 'LMS published media audit',
                    'message' => "Published LMS revision {$revision_id} has a malformed snapshot.",
                ];
                continue;
            }
            foreach ( (array) ( $snapshot['media_tracks'] ?? [] ) as $track ) {
                if ( ! is_array( $track ) ) {
                    $audit_errors[] = [
                        'context' => 'LMS published media audit',
                        'message' => "Published LMS revision {$revision_id} has a malformed media track.",
                    ];
                    continue;
                }
                if ( 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) continue;
                if ( ! array_key_exists( 'sources', $track ) || ! is_array( $track['sources'] ) || ! $track['sources'] ) {
                    $audit_errors[] = [
                        'context' => 'LMS published media audit',
                        'message' => "Published LMS revision {$revision_id} has a malformed media source list.",
                    ];
                    continue;
                }
                $ready_source_count = 0;
                $source_shape_error = false;
                foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                    if ( ! is_array( $source ) ) {
                        $source_shape_error = true;
                        $audit_errors[] = [
                            'context' => 'LMS published media audit',
                            'message' => "Published LMS revision {$revision_id} has a malformed media source.",
                        ];
                        continue;
                    }
                    if ( 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) continue;
                    $ready_source_count++;
                    $version_id = (int) ( $source['library_version_id'] ?? 0 );
                    if ( $version_id < 1 ) {
                        $references[] = [
                            'course_id' => $course_id,
                            'revision_id' => $revision_id,
                            'version_id' => 0,
                            'reason' => 'missing_library_version',
                            'source' => $source,
                        ];
                        continue;
                    }
                    $references[] = [
                        'course_id' => $course_id,
                        'revision_id' => $revision_id,
                        'version_id' => $version_id,
                        'reason' => '',
                        'source' => $source,
                    ];
                }
                if ( ! $ready_source_count && ! $source_shape_error ) {
                    $references[] = [
                        'course_id' => $course_id,
                        'revision_id' => $revision_id,
                        'version_id' => 0,
                        'reason' => 'ready_track_without_ready_source',
                        'source' => [],
                    ];
                }
            }
        }
        if ( ! $references ) return [];

        $version_ids = array_values( array_unique( array_filter( array_map( static function ( $reference ) {
            return (int) ( $reference['version_id'] ?? 0 );
        }, $references ) ) ) );
        $version_map = [];
        if ( $version_ids ) {
            $rows = $wpdb->get_results(
                "SELECT v.id,v.item_id,v.readiness_status,v.source_type,v.source_value,i.id AS owner_id
                 FROM {$versions} v LEFT JOIN {$items} i ON i.id=v.item_id
                 WHERE v.id IN (" . implode( ',', $version_ids ) . ')',
                ARRAY_A
            );
            if ( false === $rows || ! empty( $wpdb->last_error ) ) {
                $audit_errors[] = [
                    'context' => 'LMS published media audit',
                    'message' => (string) ( $wpdb->last_error ?: 'Could not read published Library media versions.' ),
                ];
                $wpdb->last_error = '';
                return [];
            }
            foreach ( (array) $rows as $row ) $version_map[(int) ( $row['id'] ?? 0 )] = $row;
        }

        $issues = [];
        foreach ( $references as $reference ) {
            $reason = (string) ( $reference['reason'] ?? '' );
            $version_id = (int) ( $reference['version_id'] ?? 0 );
            $version = $version_id > 0 ? ( $version_map[$version_id] ?? null ) : null;
            if ( ! $reason && ! $version ) $reason = 'missing_library_version';
            elseif ( ! $reason && 'ready' !== (string) ( $version['readiness_status'] ?? '' ) ) $reason = 'library_version_not_ready';
            elseif ( ! $reason && (int) ( $version['owner_id'] ?? 0 ) < 1 ) $reason = 'missing_library_owner';
            elseif ( ! $reason ) $reason = $this->published_source_issue_reason( (array) ( $reference['source'] ?? [] ), (array) $version );
            if ( ! $reason ) continue;
            $issues[] = [
                'course_id' => (int) ( $reference['course_id'] ?? 0 ),
                'revision_id' => (int) ( $reference['revision_id'] ?? 0 ),
                'version_id' => $version_id,
                'reason' => $reason,
            ];
        }
        return $issues;
    }

    private function published_source_issue_reason( array $source, array $version ) {
        $source_type = strtolower( trim( (string) ( $version['source_type'] ?? '' ) ) );
        $source_value = trim( (string) ( $version['source_value'] ?? '' ) );
        if ( '' === $source_type || ! $this->valid_provider_value( $source_value ) ) return 'missing_provider_source';

        $provider_by_type = [
            'youtube' => 'youtube',
            'google_drive' => 'google_drive',
            'url' => 'url',
            'local_file' => 'library',
            'media_library_id' => 'library',
        ];
        if ( ! isset( $provider_by_type[$source_type] ) ) return 'provider_source_mismatch';
        if ( 'youtube' === $source_type && ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $source_value ) ) return 'provider_source_mismatch';
        if ( 'url' === $source_type && ! filter_var( $source_value, FILTER_VALIDATE_URL ) ) return 'provider_source_mismatch';

        $provider = strtolower( trim( (string) ( $source['provider'] ?? '' ) ) );
        $expected_provider = $provider_by_type[$source_type];
        if ( '' === $provider ) return 'missing_provider_source';
        if ( $provider !== $expected_provider ) return 'provider_source_mismatch';

        // Library-owned local files and media-library objects intentionally
        // carry no external provider field in the immutable snapshot. The
        // positive Library version ID is their source identity.
        if ( 'library' === $expected_provider ) return null;

        $field = 'url' === $source_type ? 'source_url' : 'provider_ref';
        $snapshot_value = (string) ( $source[$field] ?? '' );
        if ( ! $this->valid_provider_value( $snapshot_value ) ) return 'missing_provider_source';
        return trim( $snapshot_value ) === $source_value ? null : 'provider_source_mismatch';
    }

    private function unchecked_drive_audit() {
        $ids = $this->collect_drive_ids();
        return [
            'checked' => false,
            'required' => ! empty( $ids ),
            'ids' => count( $ids ),
            'valid' => [],
            'invalid' => [],
            'errors' => [],
            'metadata' => [],
            'hint' => $ids ? 'Pass --check-gdrive; retained Drive IDs may not be migrated or verified without a successful provider read.' : '',
        ];
    }

    private function collect_drive_ids() {
        global $wpdb;
        $ids = [];
        $syllabus = $wpdb->prefix . 'iarf_lms_syllabus';
        $attachments = $wpdb->prefix . 'iarf_lms_attachments';
        $sources = $wpdb->prefix . 'iarf_lms_media_sources';
        $tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        if ( $this->table_exists( $syllabus ) ) {
            $ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT gdrive_file_id FROM {$syllabus} WHERE COALESCE(gdrive_file_id,'')<>''" ) );
            $ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT subtitle_gdrive_id FROM {$syllabus} WHERE COALESCE(subtitle_gdrive_id,'')<>''" ) );
        }
        if ( $this->table_exists( $attachments ) ) $ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT gdrive_file_id FROM {$attachments} WHERE COALESCE(gdrive_file_id,'')<>''" ) );
        if ( $this->table_exists( $sources ) && $this->table_exists( $tracks ) ) {
            $ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT ms.provider_ref FROM {$sources} ms INNER JOIN {$tracks} mt ON mt.id=ms.track_id WHERE ms.provider='google_drive' AND ms.readiness_status<>'quarantined' AND COALESCE(ms.provider_ref,'')<>''" ) );
        }
        if ( $this->table_exists( $versions ) ) {
            $references = [];
            if ( $this->table_exists( $syllabus ) ) {
                $references = array_merge( $references, (array) $wpdb->get_col( "SELECT file_version_id FROM {$syllabus} WHERE file_version_id>0" ), (array) $wpdb->get_col( "SELECT subtitle_version_id FROM {$syllabus} WHERE subtitle_version_id>0" ) );
            }
            if ( $this->table_exists( $attachments ) ) $references = array_merge( $references, (array) $wpdb->get_col( "SELECT file_version_id FROM {$attachments} WHERE file_version_id>0" ) );
            if ( $this->table_exists( $sources ) ) $references = array_merge( $references, (array) $wpdb->get_col( "SELECT library_version_id FROM {$sources} WHERE library_version_id>0 AND readiness_status<>'quarantined'" ) );
            $references = array_values( array_unique( array_filter( array_map( 'intval', $references ) ) ) );
            if ( $references ) {
                $id_sql = implode( ',', $references );
                $ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT source_value FROM {$versions} WHERE id IN ({$id_sql}) AND source_type='google_drive' AND COALESCE(source_value,'')<>''" ) );
            }

            $published_references = $this->collect_published_media_version_ids();
            if ( $published_references ) {
                $published_sql = implode( ',', $published_references );
                $ids = array_merge( $ids, (array) $wpdb->get_col( "SELECT source_value FROM {$versions} WHERE id IN ({$published_sql}) AND readiness_status='ready' AND source_type='google_drive' AND COALESCE(source_value,'')<>''" ) );
            }
        }
        $ids = array_map( 'trim', array_map( 'strval', $ids ) );
        $ids = array_filter( $ids, [ $this, 'valid_provider_value' ] );
        sort( $ids, SORT_STRING );
        return array_values( array_unique( $ids ) );
    }

    private function collect_published_media_version_ids() {
        global $wpdb;
        $courses = $wpdb->prefix . 'iarf_lms_courses';
        $revisions = $wpdb->prefix . 'iarf_lms_course_revisions';
        if ( ! $this->table_exists( $courses ) || ! $this->table_exists( $revisions ) ) return [];
        $rows = $wpdb->get_results(
            "SELECT c.published_revision_id AS revision_id,r.payload
             FROM {$courses} c INNER JOIN {$revisions} r ON r.id=c.published_revision_id
             WHERE c.status='published' AND c.published_revision_id>0 AND r.revision_state='published'",
            ARRAY_A
        );
        if ( false === $rows || ! empty( $wpdb->last_error ) ) {
            $wpdb->last_error = '';
            return [];
        }
        $ids = [];
        foreach ( (array) $rows as $row ) {
            $snapshot = json_decode( (string) ( $row['payload'] ?? '' ), true );
            if ( ! is_array( $snapshot ) ) continue;
            foreach ( (array) ( $snapshot['media_tracks'] ?? [] ) as $track ) {
                if ( ! is_array( $track ) || 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) continue;
                foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                    if ( ! is_array( $source ) || 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) continue;
                    $version_id = (int) ( $source['library_version_id'] ?? 0 );
                    if ( $version_id > 0 ) $ids[] = $version_id;
                }
            }
        }
        return array_values( array_unique( array_filter( $ids ) ) );
    }

    private function audit_gdrive() {
        $ids = $this->collect_drive_ids();
        $report = [ 'checked' => false, 'required' => ! empty( $ids ), 'ids' => count( $ids ), 'valid' => [], 'invalid' => [], 'errors' => [], 'metadata' => [] ];
        if ( ! $ids ) { $report['checked'] = true; return $report; }
        if ( ! class_exists( 'IARF_GDrive_Service' ) ) { $report['errors'][] = 'Google Drive service is unavailable.'; return $report; }
        $service = new IARF_GDrive_Service();
        if ( ! $service->is_active() ) { $report['errors'][] = 'Google Drive is not authorized.'; return $report; }
        foreach ( $ids as $id ) {
            try {
                $metadata = $service->get_file_metadata( $id );
            } catch ( Throwable $error ) {
                $report['errors'][$id] = $error->getMessage();
                continue;
            }
            if ( is_wp_error( $metadata ) ) {
                $message = $metadata->get_error_message();
                if ( $this->is_missing_drive_error( $message ) ) $report['invalid'][$id] = $message;
                else $report['errors'][$id] = $message;
                continue;
            }
            $report['valid'][] = $id;
            $report['metadata'][$id] = [
                'name' => is_object( $metadata ) && method_exists( $metadata, 'getName' ) ? (string) $metadata->getName() : '',
                'mime_type' => is_object( $metadata ) && method_exists( $metadata, 'getMimeType' ) ? (string) $metadata->getMimeType() : '',
            ];
        }
        $report['checked'] = empty( $report['errors'] );
        return $report;
    }

    private function filter_drive_audit( array $audit, array $current_ids ) {
        $current = array_fill_keys( $current_ids, true );
        $audit['valid'] = array_values( array_filter( (array) ( $audit['valid'] ?? [] ), static function( $id ) use ( $current ) { return isset( $current[$id] ); } ) );
        $audit['invalid'] = array_intersect_key( (array) ( $audit['invalid'] ?? [] ), $current );
        $audit['metadata'] = array_intersect_key( (array) ( $audit['metadata'] ?? [] ), $current );
        $audit['ids'] = count( $current_ids );
        $audit['required'] = ! empty( $current_ids );
        if ( ! $current_ids ) { $audit['checked'] = true; $audit['errors'] = []; }
        return $audit;
    }

    private function assert_drive_audit_for_apply( array $report ) {
        $drive = (array) ( $report['gdrive'] ?? [] );
        if ( ! empty( $drive['required'] ) && empty( $drive['checked'] ) ) {
            $message = empty( $drive['errors'] )
                ? '--check-gdrive is required whenever retained Google Drive IDs exist.'
                : 'Google Drive verification did not complete: ' . implode( '; ', array_values( (array) $drive['errors'] ) );
            WP_CLI::error( $message );
        }
        if ( ! empty( $drive['errors'] ) ) WP_CLI::error( 'Google Drive verification failed: ' . implode( '; ', array_values( (array) $drive['errors'] ) ) );
    }

	private function apply_reconciliation( array $drive_audit ) {
		global $wpdb;
		$quarantine          = (array) get_option( self::QUARANTINE_OPTION, array() );
		$result              = array(
			'languages_normalized'        => 0,
			'phantom_values_cleared'      => 0,
			'stale_links_detached'        => 0,
			'tracks_backfilled'           => 0,
			'sources_backfilled'          => 0,
			'library_versions_created'    => 0,
			'orphan_versions_quarantined' => 0,
			'orphan_lineage_quarantined'  => 0,
			'orphan_items_detached'       => 0,
		);
		$transaction_started = false;
		try {
			$wpdb->last_error = '';
			if ( false === $wpdb->query( 'START TRANSACTION' ) || ! empty( $wpdb->last_error ) ) {
				throw new RuntimeException( 'Could not start LMS reconciliation. Migration remains pending.' );
			}
			$transaction_started = true;
			IARF_LMS_DB_Installer::seed_content_languages();
			$result['languages_normalized']   = $this->normalize_legacy_languages();
			$result['phantom_values_cleared'] = $this->clear_phantom_values();
			$result['stale_links_detached']   = $this->detach_stale_library_links( $quarantine );

			$this->reconcile_existing_ready_sources( $drive_audit, $quarantine, $result );
			$this->reconcile_syllabus_media( $drive_audit, $quarantine, $result );
			$this->reconcile_attachment_media( $drive_audit, $quarantine, $result );
			$this->quarantine_unknown_subtitle_languages( $quarantine );
			$this->quarantine_invalid_ready_sources( $quarantine );
			$this->repair_orphan_library_records( $quarantine, $result );
			$this->quarantine_empty_ready_tracks();

			$quarantine = $this->deduplicate_quarantine( $quarantine );
			update_option( self::QUARANTINE_OPTION, $quarantine, false );

			$inside   = $this->audit( false, $drive_audit );
			$blockers = $this->blocking_issues( $inside, false, true );
			if ( $blockers ) {
				throw new RuntimeException( 'Transactional reconciliation invariant failed: ' . implode( '; ', $blockers ) );
			}
			$wpdb->last_error = '';
			if ( false === $wpdb->query( 'COMMIT' ) || ! empty( $wpdb->last_error ) ) {
				throw new RuntimeException( 'Could not confirm the LMS reconciliation commit. Migration remains pending.' );
			}
			$transaction_started   = false;
			$result['quarantined'] = count( $quarantine );
			return $result;
		} catch ( Throwable $error ) {
			if ( $transaction_started ) {
				try {
					$wpdb->last_error = '';
					if ( false === $wpdb->query( 'ROLLBACK' ) || ! empty( $wpdb->last_error ) ) {
						return new WP_Error( 'lms_reconciliation_failed', 'Could not confirm the LMS reconciliation rollback. Migration remains pending.' );
					}
				} catch ( Throwable $rollback_error ) {
					return new WP_Error( 'lms_reconciliation_failed', 'Could not confirm the LMS reconciliation rollback. Migration remains pending.' );
				}
			}
			return new WP_Error( 'lms_reconciliation_failed', $error->getMessage() );
		}
	}

    private function normalize_legacy_languages() {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_syllabus';
        $courses = $wpdb->prefix . 'iarf_lms_courses';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $count = 0;
        foreach ( (array) $wpdb->get_results( "SELECT id,source_language FROM {$courses}", ARRAY_A ) as $course ) {
            $language = $this->normalize_language( $course['source_language'], 'en' );
            if ( $language === (string) $course['source_language'] ) continue;
            $this->must_update( $courses, [ 'source_language' => $language, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $course['id'] ] );
            $count++;
        }
        foreach ( (array) $wpdb->get_results(
            "SELECT s.id,s.subtitle_language,s.subtitle_version_id,s.subtitle_gdrive_id,c.source_language,v.language_code AS version_language
             FROM {$table} s LEFT JOIN {$courses} c ON c.id=s.course_id LEFT JOIN {$versions} v ON v.id=s.subtitle_version_id",
            ARRAY_A
        ) as $row ) {
            $raw = trim( (string) $row['subtitle_language'] );
            $has_subtitle = (int) ( $row['subtitle_version_id'] ?? 0 ) > 0
                || $this->valid_provider_value( $row['subtitle_gdrive_id'] ?? '' );
            if ( ! $has_subtitle ) {
                if ( null !== $row['subtitle_language'] ) {
                    $this->must_update( $table, [ 'subtitle_language' => null ], [ 'id' => (int) $row['id'] ] );
                    $count++;
                }
                continue;
            }
            if ( '' === $raw ) {
                $version_language = $this->normalize_language( $row['version_language'] ?? '', 'und' );
                // A subtitle is not necessarily in the course source language.
                // Infer only from its explicitly linked Library version; an
                // ambiguous blank remains `und` for the verification report.
                $language = 'und' !== $version_language ? $version_language : 'und';
            } else {
                $language = $this->normalize_language( $raw, 'und' );
            }
            if ( $language === (string) $row['subtitle_language'] ) continue;
            $this->must_update( $table, [ 'subtitle_language' => $language ], [ 'id' => (int) $row['id'] ] );
            $count++;
        }
        return $count;
    }

    private function clear_phantom_values() {
        global $wpdb;
        $count = 0;
        foreach ( [ 'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'recording_url' ] as $column ) {
            $changed = $wpdb->query( "UPDATE {$wpdb->prefix}iarf_lms_syllabus SET {$column}=NULL WHERE {$column} IS NOT NULL AND (TRIM({$column})='' OR LOWER(TRIM({$column})) IN ('0','undefined','null'))" );
            if ( false === $changed ) throw new RuntimeException( $wpdb->last_error ?: "Could not clear phantom {$column}." );
            $count += (int) $changed;
        }
        foreach ( [ 'gdrive_file_id', 'url' ] as $column ) {
            $changed = $wpdb->query( "UPDATE {$wpdb->prefix}iarf_lms_attachments SET {$column}=NULL WHERE {$column} IS NOT NULL AND (TRIM({$column})='' OR LOWER(TRIM({$column})) IN ('0','undefined','null'))" );
            if ( false === $changed ) throw new RuntimeException( $wpdb->last_error ?: "Could not clear phantom attachment {$column}." );
            $count += (int) $changed;
        }
        return $count;
    }

    private function detach_stale_library_links( array &$quarantine ) {
        global $wpdb;
        $items = $wpdb->prefix . 'free_library_items';
        $count = 0;
        foreach ( [ 'courses' => 'iarf_lms_courses', 'syllabus' => 'iarf_lms_syllabus', 'attachment' => 'iarf_lms_attachments' ] as $entity => $suffix ) {
            $table = $wpdb->prefix . $suffix;
            $rows = $wpdb->get_results( "SELECT local.id,local.library_item_id,local.library_sync_mode FROM {$table} local LEFT JOIN {$items} item ON item.id=local.library_item_id WHERE local.library_item_id>0 AND item.id IS NULL", ARRAY_A );
            foreach ( (array) $rows as $row ) {
                $this->record_quarantine( $quarantine, [ 'entity' => $entity, 'id' => (int) $row['id'], 'field' => 'library_item_id', 'value' => (int) $row['library_item_id'], 'reason' => 'missing_library_item', 'ownership' => $row['library_sync_mode'] ?: 'owned' ] );
                $this->must_update( $table, [ 'library_item_id' => 0 ] + ( 'courses' === $entity ? [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] : [] ), [ 'id' => (int) $row['id'] ] );
                $count++;
            }
        }
        return $count;
    }

    private function reconcile_existing_ready_sources( array $drive_audit, array &$quarantine, array &$result ) {
        global $wpdb;
        $tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
        $sources = $wpdb->prefix . 'iarf_lms_media_sources';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $items = $wpdb->prefix . 'free_library_items';
        $rows = $wpdb->get_results(
            "SELECT ms.*,mt.course_id,mt.entity_type,mt.entity_id,mt.role,mt.language_code,mt.timeline_group,
                    v.id AS version_exists,v.item_id AS version_item_id,v.file_type,v.source_type,v.source_value,
                    v.is_encrypted,v.original_filename,v.language_code AS version_language,v.version_role,
                    v.timeline_group AS version_timeline,v.source_version_id,v.source_metadata,v.readiness_status AS version_readiness,
                    v.playback_compatible,v.provider_managed AS version_provider_managed,i.id AS owner_exists
             FROM {$sources} ms INNER JOIN {$tracks} mt ON mt.id=ms.track_id
             LEFT JOIN {$versions} v ON v.id=ms.library_version_id LEFT JOIN {$items} i ON i.id=v.item_id
             WHERE ms.readiness_status='ready' ORDER BY mt.course_id,mt.id,ms.id",
            ARRAY_A
        );
        foreach ( (array) $rows as $row ) {
            if ( 'subtitle' === ( $row['role'] ?? '' ) && 'und' === $this->normalize_language( $row['language_code'] ?? '', 'und' ) ) {
                $this->quarantine_lms_source( (int) $row['id'], (int) $row['track_id'] );
                $this->record_quarantine( $quarantine, [
                    'entity' => 'media_source', 'id' => (int) $row['id'], 'field' => 'language_code',
                    'value' => 'und', 'reason' => 'subtitle_language_requires_review',
                ] );
                continue;
            }
            $version = ! empty( $row['version_exists'] ) ? [
                'id' => (int) $row['version_exists'], 'item_id' => (int) $row['version_item_id'], 'file_type' => $row['file_type'],
                'source_type' => $row['source_type'], 'source_value' => $row['source_value'], 'is_encrypted' => $row['is_encrypted'],
                'original_filename' => $row['original_filename'], 'language_code' => $row['version_language'], 'version_role' => $row['version_role'],
                'timeline_group' => $row['version_timeline'], 'source_version_id' => $row['source_version_id'], 'source_metadata' => $row['source_metadata'],
                'readiness_status' => $row['version_readiness'], 'playback_compatible' => $row['playback_compatible'], 'provider_managed' => $row['version_provider_managed'],
            ] : null;
            $exact = $version && ! empty( $row['owner_exists'] ) && 'ready' === $version['readiness_status']
                && (string) $version['version_role'] === (string) $row['role']
                && $this->normalize_language( $version['language_code'], 'und' ) === (string) $row['language_code']
                && $this->version_provider_is_verified( $version, $drive_audit )
                && ( 'subtitle' !== $row['role'] || $this->is_canonical_subtitle( $version ) );
            if ( $exact ) {
                $this->normalize_lms_source_from_version( (int) $row['id'], $version );
                continue;
            }
            $descriptor = [ 'provider' => $row['provider'], 'provider_ref' => $row['provider_ref'], 'source_url' => $row['source_url'] ];
            $materialized = $this->ensure_library_version( (int) $row['course_id'], $row['entity_type'], (int) $row['entity_id'], $row['role'], $row['language_code'], $row['timeline_group'], $descriptor, $version, $drive_audit, $result );
            if ( is_wp_error( $materialized ) ) {
                $this->quarantine_lms_source( (int) $row['id'], (int) $row['track_id'] );
                $this->record_quarantine( $quarantine, [ 'entity' => 'media_source', 'id' => (int) $row['id'], 'field' => 'library_version_id', 'value' => (int) $row['library_version_id'], 'reason' => $materialized->get_error_code(), 'message' => $materialized->get_error_message() ] );
                continue;
            }
            $this->must_update( $sources, array_merge( $this->lms_source_fields_from_version( $materialized ), [ 'readiness_status' => 'ready', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] ), [ 'id' => (int) $row['id'] ] );
            $this->must_update( $tracks, [ 'readiness_status' => 'ready', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $row['track_id'] ] );
        }
    }

    private function reconcile_syllabus_media( array $drive_audit, array &$quarantine, array &$result ) {
        global $wpdb;
        $courses = $wpdb->get_results( "SELECT id,source_language FROM {$wpdb->prefix}iarf_lms_courses", OBJECT_K );
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus ORDER BY course_id,parent_id,sort_order,id", ARRAY_A );
        foreach ( (array) $rows as $row ) {
            $course_id = (int) $row['course_id'];
            $language = $this->normalize_language( $courses[$course_id]->source_language ?? 'en', 'en' );
            $timeline = 'course-' . $course_id . '-syllabus-' . (int) $row['id'];
            $main_candidates = [];
            if ( $this->valid_provider_value( $row['youtube_id'] ?? '' ) ) $main_candidates[] = [ 'provider' => 'youtube', 'provider_ref' => trim( (string) $row['youtube_id'] ), 'priority' => 10, 'field' => 'youtube_id' ];
            if ( ! empty( $row['file_version_id'] ) ) $main_candidates[] = [ 'provider' => 'library', 'library_version_id' => (int) $row['file_version_id'], 'priority' => 20, 'field' => 'file_version_id' ];
            if ( $this->valid_provider_value( $row['gdrive_file_id'] ?? '' ) ) $main_candidates[] = [ 'provider' => 'google_drive', 'provider_ref' => trim( (string) $row['gdrive_file_id'] ), 'original_filename' => $row['original_filename'] ?? '', 'is_encrypted' => $row['is_encrypted'] ?? 0, 'priority' => 30, 'field' => 'gdrive_file_id' ];
            if ( $this->valid_provider_value( $row['recording_url'] ?? '' ) ) $main_candidates[] = [ 'provider' => 'url', 'source_url' => trim( (string) $row['recording_url'] ), 'priority' => 40, 'field' => 'recording_url' ];

            $main = $this->ensure_legacy_track( $row, 'syllabus', 'main', $language, $timeline, $main_candidates, $drive_audit, $quarantine, $result );
            if ( $main ) $this->project_syllabus_main_compatibility( (int) $row['id'], $main );
            elseif ( $main_candidates ) $this->must_update( $wpdb->prefix . 'iarf_lms_syllabus', [ 'file_version_id' => 0, 'youtube_id' => null, 'gdrive_file_id' => null, 'recording_url' => null ], [ 'id' => (int) $row['id'] ] );

            $subtitle_language = $this->normalize_language( $row['subtitle_language'] ?? 'und', 'und' );
            $subtitle_candidates = [];
            if ( ! empty( $row['subtitle_version_id'] ) ) $subtitle_candidates[] = [ 'provider' => 'library', 'library_version_id' => (int) $row['subtitle_version_id'], 'priority' => 10, 'field' => 'subtitle_version_id' ];
            if ( $this->valid_provider_value( $row['subtitle_gdrive_id'] ?? '' ) ) $subtitle_candidates[] = [ 'provider' => 'google_drive', 'provider_ref' => trim( (string) $row['subtitle_gdrive_id'] ), 'original_filename' => $subtitle_language . '.vtt', 'priority' => 20, 'field' => 'subtitle_gdrive_id' ];
            if ( 'und' === $subtitle_language && $subtitle_candidates ) {
                $this->record_quarantine( $quarantine, [
                    'entity' => 'syllabus', 'id' => (int) $row['id'], 'field' => 'subtitle_language',
                    'value' => 'und', 'reason' => 'subtitle_language_requires_review',
                    'subtitle_version_id' => (int) ( $row['subtitle_version_id'] ?? 0 ),
                    'subtitle_gdrive_id' => (string) ( $row['subtitle_gdrive_id'] ?? '' ),
                ] );
                continue;
            }
            $subtitle = $this->ensure_legacy_track( $row, 'syllabus', 'subtitle', $subtitle_language, $timeline, $subtitle_candidates, $drive_audit, $quarantine, $result );
            if ( $subtitle ) {
                $this->must_update( $wpdb->prefix . 'iarf_lms_syllabus', [ 'subtitle_version_id' => (int) $subtitle['id'], 'subtitle_gdrive_id' => null, 'subtitle_language' => $subtitle_language ], [ 'id' => (int) $row['id'] ] );
            } elseif ( $subtitle_candidates ) {
                $this->must_update( $wpdb->prefix . 'iarf_lms_syllabus', [ 'subtitle_version_id' => 0, 'subtitle_gdrive_id' => null ], [ 'id' => (int) $row['id'] ] );
            }
        }
    }

    private function reconcile_attachment_media( array $drive_audit, array &$quarantine, array &$result ) {
        global $wpdb;
        $courses = $wpdb->get_results( "SELECT id,source_language FROM {$wpdb->prefix}iarf_lms_courses", OBJECT_K );
        $rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}iarf_lms_attachments ORDER BY course_id,syllabus_id,sort_order,id", ARRAY_A );
        foreach ( (array) $rows as $row ) {
            $course_id = (int) $row['course_id'];
            $source_language = $this->normalize_language( $courses[$course_id]->source_language ?? 'en', 'en' );
            $existing = ! empty( $row['file_version_id'] ) ? $this->get_library_version( (int) $row['file_version_id'] ) : null;
            $language = $this->normalize_language( $existing['language_code'] ?? $source_language, $source_language );
            $role = $language === $source_language ? 'main' : 'translated_document';
            $timeline = 'course-' . $course_id . '-attachment-' . (int) $row['id'];
            $candidates = [];
            if ( ! empty( $row['file_version_id'] ) ) $candidates[] = [ 'provider' => 'library', 'library_version_id' => (int) $row['file_version_id'], 'priority' => 10, 'field' => 'file_version_id' ];
            if ( $this->valid_provider_value( $row['gdrive_file_id'] ?? '' ) ) $candidates[] = [ 'provider' => 'google_drive', 'provider_ref' => trim( (string) $row['gdrive_file_id'] ), 'original_filename' => $row['original_filename'] ?? '', 'is_encrypted' => $row['is_encrypted'] ?? 0, 'priority' => 20, 'field' => 'gdrive_file_id' ];
            if ( $this->valid_provider_value( $row['url'] ?? '' ) ) $candidates[] = [ 'provider' => 'url', 'source_url' => trim( (string) $row['url'] ), 'original_filename' => $row['original_filename'] ?? '', 'priority' => 30, 'field' => 'url' ];
            $default = $this->ensure_legacy_track( $row, 'attachment', $role, $language, $timeline, $candidates, $drive_audit, $quarantine, $result );
            if ( $default ) $this->project_attachment_compatibility( (int) $row['id'], $default );
            elseif ( $candidates ) $this->must_update( $wpdb->prefix . 'iarf_lms_attachments', [ 'file_version_id' => 0, 'gdrive_file_id' => null, 'url' => null ], [ 'id' => (int) $row['id'] ] );
        }
    }

    private function ensure_legacy_track( array $entity, $entity_type, $role, $language, $timeline, array $candidates, array $drive_audit, array &$quarantine, array &$result ) {
        global $wpdb;
        if ( ! $candidates ) return null;
        $track_id = $this->ensure_track( (int) $entity['course_id'], $entity_type, (int) $entity['id'], $role, $language, $timeline, (int) ( $entity['sort_order'] ?? 0 ), $result );
        $ready = [];
        foreach ( $candidates as $candidate ) {
            $existing = ! empty( $candidate['library_version_id'] ) ? $this->get_library_version( (int) $candidate['library_version_id'] ) : null;
            $version = $this->ensure_library_version( (int) $entity['course_id'], $entity_type, (int) $entity['id'], $role, $language, $timeline, $candidate, $existing, $drive_audit, $result );
            if ( is_wp_error( $version ) ) {
                $this->record_quarantine( $quarantine, [ 'entity' => $entity_type, 'id' => (int) $entity['id'], 'field' => $candidate['field'] ?? 'media', 'value' => $candidate['library_version_id'] ?? $candidate['provider_ref'] ?? $candidate['source_url'] ?? '', 'reason' => $version->get_error_code(), 'message' => $version->get_error_message() ] );
                $this->clear_invalid_legacy_candidate( $entity_type, (int) $entity['id'], $candidate );
                continue;
            }
            $source_id = $this->upsert_lms_source( $track_id, $version, $result );
            $ready[] = [ 'source_id' => $source_id, 'version' => $version, 'priority' => (int) ( $candidate['priority'] ?? 100 ) ];
        }
        if ( ! $ready ) { $this->must_update( $wpdb->prefix . 'iarf_lms_media_tracks', [ 'readiness_status' => 'quarantined', 'is_default' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $track_id ] ); return null; }
        usort( $ready, static function( $a, $b ) { return [ $a['priority'], (int) $a['version']['id'] ] <=> [ $b['priority'], (int) $b['version']['id'] ]; } );
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_media_sources SET updated_at = CASE WHEN is_default = 0 THEN updated_at ELSE UTC_TIMESTAMP() END, is_default = 0 WHERE track_id = %d", (int) $track_id ) );
        $this->must_update( $wpdb->prefix . 'iarf_lms_media_sources', [ 'is_default' => 1, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $ready[0]['source_id'] ] );
        $this->must_update( $wpdb->prefix . 'iarf_lms_media_tracks', [ 'readiness_status' => 'ready', 'is_default' => 1, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $track_id ] );
        return $ready[0]['version'];
    }

    private function ensure_track( $course_id, $entity_type, $entity_id, $role, $language, $timeline, $sort_order, array &$result ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_media_tracks';
        $id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND role=%s AND language_code=%s AND timeline_group=%s ORDER BY id LIMIT 1",
            $course_id, $entity_type, $entity_id, $role, $language, $timeline
        ) );
        if ( $id ) return $id;
        $this->must_insert( $table, [
            'course_id' => $course_id, 'entity_type' => $entity_type, 'entity_id' => $entity_id,
            'role' => $role, 'language_code' => $language, 'timeline_group' => $timeline,
            'label' => '', 'readiness_status' => 'draft', 'is_default' => 0, 'sort_order' => $sort_order,
            'source_hash' => hash( 'sha256', implode( ':', [ $course_id, $entity_type, $entity_id, $role, $language, $timeline ] ) ),
            'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        ] );
        $result['tracks_backfilled']++;
        return (int) $wpdb->insert_id;
    }

    private function ensure_library_version( $course_id, $entity_type, $entity_id, $role, $language, $timeline, array $descriptor, $existing, array $drive_audit, array &$result ) {
        global $wpdb;
        if ( ! $existing && ! empty( $descriptor['library_version_id'] ) ) return new WP_Error( 'missing_library_version', 'The referenced Library version does not exist.' );
        if ( $existing && ! $this->version_kind_matches_role( $existing, $role ) ) return new WP_Error( 'library_version_role_mismatch', 'The referenced Library version is not valid for this logical track role.' );

        $source_type = $existing['source_type'] ?? '';
        $source_value = $existing['source_value'] ?? '';
        if ( ! $source_type ) {
            if ( 'youtube' === ( $descriptor['provider'] ?? '' ) ) { $source_type = 'youtube'; $source_value = $descriptor['provider_ref'] ?? ''; }
            elseif ( 'google_drive' === ( $descriptor['provider'] ?? '' ) ) { $source_type = 'google_drive'; $source_value = $descriptor['provider_ref'] ?? ''; }
            elseif ( 'url' === ( $descriptor['provider'] ?? '' ) ) { $source_type = 'url'; $source_value = $descriptor['source_url'] ?? ''; }
        }
        $source_type = sanitize_key( $source_type );
        $source_value = trim( (string) $source_value );
        if ( ! $this->valid_provider_value( $source_value ) ) return new WP_Error( 'invalid_media_reference', 'The source reference is empty or a legacy phantom value.' );
        if ( 'youtube' === $source_type && ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $source_value ) ) return new WP_Error( 'invalid_youtube_video_id', 'YouTube sources require an 11-character video ID.' );
        if ( 'google_drive' === $source_type ) {
            if ( empty( $drive_audit['checked'] ) ) return new WP_Error( 'gdrive_check_required', 'Google Drive sources cannot become ready without --check-gdrive.' );
            if ( isset( $drive_audit['invalid'][$source_value] ) ) return new WP_Error( 'gdrive_source_missing', 'The Google Drive source no longer exists.' );
            if ( ! in_array( $source_value, (array) ( $drive_audit['valid'] ?? [] ), true ) ) return new WP_Error( 'gdrive_source_unverified', 'The Google Drive source was not verified by the provider API.' );
        }
        if ( 'url' === $source_type && IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $source_value ) ) return new WP_Error( 'derived_media_delivery_url', 'A generated LMS/Library download URL cannot be used as a media source.' );
        if ( 'url' === $source_type && ! filter_var( $source_value, FILTER_VALIDATE_URL ) ) return new WP_Error( 'invalid_source_url', 'The direct media URL is invalid.' );
        if ( ! in_array( $source_type, [ 'youtube', 'google_drive', 'url', 'local_file', 'media_library_id' ], true ) ) return new WP_Error( 'unsupported_media_source', 'The Library source type cannot be migrated safely.' );
        if ( in_array( $source_type, [ 'local_file', 'media_library_id' ], true ) && ( ! $existing || 'ready' !== ( $existing['readiness_status'] ?? '' ) ) ) return new WP_Error( 'local_source_not_ready', 'An unverified local source cannot be promoted by migration.' );

        $source_item_id = $this->ensure_source_item( $course_id, $language );
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $existing_in_container = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$versions} WHERE item_id=%d AND source_type=%s AND source_value=%s AND version_role=%s AND language_code=%s AND timeline_group=%s AND readiness_status='ready' ORDER BY id LIMIT 1",
            $source_item_id, $source_type, $source_value, $role, $language, $timeline
        ), ARRAY_A );
        if ( $existing_in_container && ( 'subtitle' !== $role || $this->is_canonical_subtitle( $existing_in_container ) ) ) return $existing_in_container;

        $drive_meta = (array) ( $drive_audit['metadata'][$source_value] ?? [] );
        $filename = (string) ( $descriptor['original_filename'] ?? $existing['original_filename'] ?? $drive_meta['name'] ?? '' );
        $mime = (string) ( $drive_meta['mime_type'] ?? '' );
        if ( 'attachment' !== $entity_type && in_array( $role, [ 'main', 'dub' ], true ) && 'google_drive' === $source_type && ! $this->looks_like_video( $filename, $mime, $existing['file_type'] ?? '' ) ) {
            return new WP_Error( 'drive_source_not_video', 'The retained Drive source is not a video recording.' );
        }

        $lineage_id = $existing ? (int) ( $existing['source_version_id'] ?: $existing['id'] ) : 0;
        if ( 'subtitle' === $role ) {
            if ( $existing && $this->is_canonical_subtitle( $existing ) ) {
                $data = $this->reference_version_data( $existing, $source_item_id, $role, $language, $timeline, $course_id, $entity_type, $entity_id );
            } else {
                if ( ! class_exists( 'Free_Library_Media_Service' ) ) return new WP_Error( 'subtitle_canonicalizer_unavailable', 'The Library subtitle canonicalizer is unavailable.' );
                $input = (object) [
                    'source_type' => $source_type, 'source_value' => $source_value,
                    'original_filename' => $filename ?: $language . '.vtt',
                ];
                $canonical = ( new Free_Library_Media_Service() )->canonicalize_subtitle_version( $input, $source_item_id, $language, $timeline );
                if ( is_wp_error( $canonical ) ) return $canonical;
                $data = array_merge( [
                    'item_id' => $source_item_id, 'author_id' => 0, 'language_code' => $language,
                    'variant_label' => '', 'version_role' => 'subtitle', 'is_primary' => 0,
                    'timeline_group' => $timeline, 'source_version_id' => $lineage_id ?: null,
                    'date_created' => current_time( 'mysql' ),
                ], $canonical );
                $data['source_metadata'] = $this->merge_source_metadata( $data['source_metadata'] ?? '', $course_id, $entity_type, $entity_id, $source_type, $source_value );
            }
        } else {
            $file_type = $this->infer_file_type( $role, $filename, $mime, $existing['file_type'] ?? '', $entity_type );
            $playback = 'youtube' === $source_type ? 1 : (int) ( $existing['playback_compatible'] ?? 0 );
            if ( 'attachment' !== $entity_type && in_array( $role, [ 'main', 'dub' ], true ) && 'google_drive' === $source_type && class_exists( 'Free_Library_Media_Service' ) ) {
                $candidate = (object) [ 'source_type' => $source_type, 'source_value' => $source_value, 'original_filename' => $filename, 'file_type' => $file_type, 'is_encrypted' => (int) ( $descriptor['is_encrypted'] ?? $existing['is_encrypted'] ?? 0 ) ];
                $validation = ( new Free_Library_Media_Service() )->validate_version_playback( $candidate );
                $playback = true === $validation ? 1 : 0;
            }
            $data = [
                'item_id' => $source_item_id, 'author_id' => 0, 'file_type' => $file_type,
                'source_type' => $source_type, 'source_value' => $source_value,
                'is_encrypted' => (int) ( $descriptor['is_encrypted'] ?? $existing['is_encrypted'] ?? 0 ),
                'original_filename' => $filename, 'language_code' => $language, 'variant_label' => '',
                'version_role' => $role, 'is_primary' => 0, 'timeline_group' => $timeline,
                'source_version_id' => $lineage_id ?: null,
                'source_metadata' => $this->merge_source_metadata( $existing['source_metadata'] ?? '', $course_id, $entity_type, $entity_id, $source_type, $source_value ),
                'readiness_status' => 'ready', 'playback_compatible' => $playback,
                // Migration did not create the remote/provider object. Only a
                // canonical local VTT produced above is IARF-managed.
                'provider_managed' => 0,
                'source_hash' => (string) ( $existing['source_hash'] ?? '' ) ?: hash( 'sha256', $source_type . ':' . $source_value ),
                'date_created' => current_time( 'mysql' ),
            ];
        }
        $this->must_insert( $versions, $data );
        $result['library_versions_created']++;
        return $this->get_library_version( (int) $wpdb->insert_id );
    }

    private function reference_version_data( array $version, $item_id, $role, $language, $timeline, $course_id, $entity_type, $entity_id ) {
        return [
            'item_id' => $item_id, 'author_id' => 0, 'file_type' => $version['file_type'],
            'source_type' => $version['source_type'], 'source_value' => $version['source_value'],
            'is_encrypted' => (int) ( $version['is_encrypted'] ?? 0 ), 'original_filename' => $version['original_filename'] ?? '',
            'language_code' => $language, 'variant_label' => $version['variant_label'] ?? '', 'version_role' => $role,
            'is_primary' => 0, 'timeline_group' => $timeline,
            'source_version_id' => (int) ( $version['source_version_id'] ?: $version['id'] ),
            'source_metadata' => $this->merge_source_metadata( $version['source_metadata'] ?? '', $course_id, $entity_type, $entity_id, $version['source_type'], $version['source_value'] ),
            'readiness_status' => 'ready', 'playback_compatible' => (int) ( $version['playback_compatible'] ?? 0 ),
            'provider_managed' => 0, 'source_hash' => $version['source_hash'] ?: hash( 'sha256', $version['source_type'] . ':' . $version['source_value'] ),
            'date_created' => current_time( 'mysql' ),
        ];
    }

    private function ensure_source_item( $course_id, $language ) {
        global $wpdb;
        $items = $wpdb->prefix . 'free_library_items';
        $slug = self::SOURCE_ITEM_PREFIX . (int) $course_id;
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT id,lms_mode,extra_data,status,is_unlisted,visibility FROM {$items} WHERE slug=%s", $slug ), ARRAY_A );
        if ( $existing ) {
            $marker = json_decode( (string) ( $existing['extra_data'] ?? '' ), true );
            if ( empty( $existing['lms_mode'] ) || ! is_array( $marker ) || empty( $marker['lms_media_source_container'] ) || (int) ( $marker['lms_course_id'] ?? 0 ) !== (int) $course_id ) {
                throw new RuntimeException( "Library slug {$slug} is already owned by another item." );
            }
            if ( 'draft' !== $existing['status'] || empty( $existing['is_unlisted'] ) || 'private' !== $existing['visibility'] ) {
                $this->must_update( $items, [ 'status' => 'draft', 'is_unlisted' => 1, 'visibility' => 'private' ], [ 'id' => (int) $existing['id'] ] );
            }
            return (int) $existing['id'];
        }
        $now = current_time( 'mysql' );
        $this->must_insert( $items, [
            'parent_id' => 0, 'language_code' => $language, 'content_revision' => 1,
            'title' => '[LMS media source] Course ' . (int) $course_id, 'slug' => $slug,
            'description' => 'Private LMS-owned media source container. Not a catalogue item.',
            'author_id' => 0, 'status' => 'draft', 'is_unlisted' => 1, 'post_to_activity' => 0,
            'lms_mode' => 1, 'visibility' => 'private', 'access_level' => 'default',
            'extra_data' => wp_json_encode( [ 'lms_media_source_container' => true, 'lms_course_id' => (int) $course_id, 'lms_sync_mode' => 'owned', 'managed_by' => 'iarf_lms_migration' ] ),
            'date_created' => $now, 'date_modified' => $now,
        ] );
        return (int) $wpdb->insert_id;
    }

    private function upsert_lms_source( $track_id, array $version, array &$result ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_media_sources';
        $fields = $this->lms_source_fields_from_version( $version );
        $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE track_id=%d AND (library_version_id=%d OR (provider=%s AND provider_ref=%s AND source_url=%s)) ORDER BY id LIMIT 1", $track_id, $version['id'], $fields['provider'], $fields['provider_ref'], $fields['source_url'] ) );
        if ( $id ) {
            $this->must_update( $table, array_merge( $fields, [ 'readiness_status' => 'ready', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] ), [ 'id' => $id ] );
            return $id;
        }
        $this->must_insert( $table, array_merge( $fields, [ 'track_id' => $track_id, 'readiness_status' => 'ready', 'is_default' => 0, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] ) );
        $result['sources_backfilled']++;
        return (int) $wpdb->insert_id;
    }

    private function lms_source_fields_from_version( array $version ) {
        $type = (string) $version['source_type'];
        $provider = in_array( $type, [ 'youtube', 'google_drive', 'url' ], true ) ? $type : 'library';
        return [
            'provider' => $provider,
            'provider_ref' => in_array( $type, [ 'youtube', 'google_drive' ], true ) ? sanitize_text_field( $version['source_value'] ) : '',
            'library_version_id' => (int) $version['id'],
            'source_url' => 'url' === $type ? esc_url_raw( $version['source_value'] ) : '',
            'provider_managed' => ! empty( $version['provider_managed'] ) ? 1 : 0,
        ];
    }

    private function normalize_lms_source_from_version( $source_id, array $version ) {
        global $wpdb;
        $this->must_update( $wpdb->prefix . 'iarf_lms_media_sources', array_merge( $this->lms_source_fields_from_version( $version ), [ 'readiness_status' => 'ready', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ] ), [ 'id' => $source_id ] );
    }

    private function project_syllabus_main_compatibility( $syllabus_id, array $version ) {
        global $wpdb;
        $type = (string) $version['source_type'];
        $this->must_update( $wpdb->prefix . 'iarf_lms_syllabus', [
            'file_version_id' => (int) $version['id'],
            'youtube_id' => 'youtube' === $type ? $version['source_value'] : null,
            'gdrive_file_id' => 'google_drive' === $type ? $version['source_value'] : null,
            'recording_url' => 'url' === $type ? $version['source_value'] : null,
        ], [ 'id' => $syllabus_id ] );
    }

    private function project_attachment_compatibility( $attachment_id, array $version ) {
        global $wpdb;
        $type = (string) $version['source_type'];
        $this->must_update( $wpdb->prefix . 'iarf_lms_attachments', [
            'file_version_id' => (int) $version['id'],
            'gdrive_file_id' => 'google_drive' === $type ? $version['source_value'] : null,
            'url' => 'url' === $type ? $version['source_value'] : null,
        ], [ 'id' => $attachment_id ] );
    }

    private function clear_invalid_legacy_candidate( $entity_type, $entity_id, array $candidate ) {
        global $wpdb;
        $field = $candidate['field'] ?? '';
        if ( ! in_array( $field, [ 'file_version_id', 'subtitle_version_id', 'youtube_id', 'gdrive_file_id', 'subtitle_gdrive_id', 'recording_url', 'url' ], true ) ) return;
        $table = $wpdb->prefix . ( 'attachment' === $entity_type ? 'iarf_lms_attachments' : 'iarf_lms_syllabus' );
        $this->must_update( $table, [ $field => in_array( $field, [ 'file_version_id', 'subtitle_version_id' ], true ) ? 0 : null ], [ 'id' => $entity_id ] );
    }

    private function quarantine_unknown_subtitle_languages( array &$quarantine ) {
        global $wpdb;
        $tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
        $sources = $wpdb->prefix . 'iarf_lms_media_sources';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        if ( $this->table_exists( $tracks ) ) {
            foreach ( (array) $wpdb->get_results( "SELECT id,course_id,entity_type,entity_id FROM {$tracks} WHERE role='subtitle' AND language_code='und'", ARRAY_A ) as $track ) {
                $this->must_update( $tracks, [ 'readiness_status' => 'quarantined', 'is_default' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => (int) $track['id'] ] );
                if ( $this->table_exists( $sources ) ) $wpdb->update( $sources, [ 'readiness_status' => 'quarantined', 'is_default' => 0, 'provider_managed' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'track_id' => (int) $track['id'] ] );
                $this->record_quarantine( $quarantine, [
                    'entity' => 'media_track', 'id' => (int) $track['id'], 'field' => 'language_code',
                    'value' => 'und', 'reason' => 'subtitle_language_requires_review',
                    'course_id' => (int) $track['course_id'], 'entity_type' => $track['entity_type'], 'entity_id' => (int) $track['entity_id'],
                ] );
            }
        }
        $version_columns = $this->table_exists( $versions ) ? $this->table_columns( $versions ) : [];
        if ( ! array_diff( [ 'id', 'version_role', 'language_code', 'readiness_status' ], $version_columns ) ) {
            foreach ( (array) $wpdb->get_results( "SELECT id,item_id FROM {$versions} WHERE version_role='subtitle' AND language_code='und'", ARRAY_A ) as $version ) {
                $updates = [ 'readiness_status' => 'quarantined' ];
                if ( in_array( 'is_primary', $version_columns, true ) ) $updates['is_primary'] = 0;
                if ( in_array( 'provider_managed', $version_columns, true ) ) $updates['provider_managed'] = 0;
                $this->must_update( $versions, $updates, [ 'id' => (int) $version['id'] ] );
                $this->record_quarantine( $quarantine, [
                    'entity' => 'library_version', 'id' => (int) $version['id'], 'field' => 'language_code',
                    'value' => 'und', 'reason' => 'subtitle_language_requires_review', 'item_id' => (int) $version['item_id'],
                ] );
            }
        }
    }

    private function quarantine_invalid_ready_sources( array &$quarantine ) {
        global $wpdb;
        $sources = $wpdb->prefix . 'iarf_lms_media_sources';
        $tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $items = $wpdb->prefix . 'free_library_items';
        $rows = $wpdb->get_results(
            "SELECT ms.id,ms.track_id,ms.library_version_id FROM {$sources} ms INNER JOIN {$tracks} mt ON mt.id=ms.track_id
             LEFT JOIN {$versions} v ON v.id=ms.library_version_id LEFT JOIN {$items} i ON i.id=v.item_id
             WHERE ms.readiness_status='ready' AND (
                ms.library_version_id<=0 OR v.id IS NULL OR i.id IS NULL OR v.readiness_status<>'ready'
                OR v.version_role<>mt.role OR COALESCE(v.language_code,'und')<>mt.language_code
                OR LOWER(TRIM(COALESCE(v.source_value,''))) IN ('','0','null','undefined')
                OR (v.source_type='youtube' AND v.source_value NOT REGEXP '^[A-Za-z0-9_-]{11}$')
                OR (mt.role='subtitle' AND (v.source_type<>'local_file' OR LOWER(COALESCE(v.file_type,''))<>'text/vtt' OR LOWER(COALESCE(v.original_filename,'')) NOT LIKE '%.vtt' OR COALESCE(v.source_hash,'')='' OR v.playback_compatible<>1))
             )",
            ARRAY_A
        );
        foreach ( (array) $rows as $row ) {
            $this->quarantine_lms_source( (int) $row['id'], (int) $row['track_id'] );
            $this->record_quarantine( $quarantine, [ 'entity' => 'media_source', 'id' => (int) $row['id'], 'field' => 'library_version_id', 'value' => (int) $row['library_version_id'], 'reason' => 'ready_source_contract_violation' ] );
        }
    }

    private function quarantine_lms_source( $source_id, $track_id ) {
        global $wpdb;
        $this->must_update( $wpdb->prefix . 'iarf_lms_media_sources', [ 'readiness_status' => 'quarantined', 'is_default' => 0, 'provider_managed' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $source_id ] );
        $remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_media_sources WHERE track_id=%d AND readiness_status='ready'", $track_id ) );
        if ( ! $remaining ) $this->must_update( $wpdb->prefix . 'iarf_lms_media_tracks', [ 'readiness_status' => 'quarantined', 'is_default' => 0, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'id' => $track_id ] );
    }

    private function repair_orphan_library_records( array &$quarantine, array &$result ) {
        global $wpdb;
        $items = $wpdb->prefix . 'free_library_items';
        $versions = $wpdb->prefix . 'free_library_item_versions';
        $orphan_versions = $wpdb->get_results( "SELECT v.id,v.item_id,v.source_type,v.source_value FROM {$versions} v LEFT JOIN {$items} i ON i.id=v.item_id WHERE (v.item_id<=0 OR i.id IS NULL) AND v.readiness_status<>'quarantined'", ARRAY_A );
        foreach ( (array) $orphan_versions as $row ) {
            $this->assert_library_records_not_retained( [ (int) $row['id'] ], [ (int) $row['item_id'] ] );
            $this->must_update( $versions, [ 'readiness_status' => 'quarantined', 'provider_managed' => 0, 'is_primary' => 0 ], [ 'id' => (int) $row['id'] ] );
            $this->record_quarantine( $quarantine, [ 'entity' => 'library_version', 'id' => (int) $row['id'], 'field' => 'item_id', 'value' => (int) $row['item_id'], 'reason' => 'orphan_library_version', 'provider' => $row['source_type'], 'provider_ref' => $row['source_value'] ] );
            $result['orphan_versions_quarantined']++;
        }
        $orphan_lineage = $wpdb->get_results( "SELECT v.id,v.item_id,v.source_version_id FROM {$versions} v LEFT JOIN {$versions} source ON source.id=v.source_version_id WHERE v.source_version_id>0 AND source.id IS NULL AND v.readiness_status<>'quarantined'", ARRAY_A );
        foreach ( (array) $orphan_lineage as $row ) {
            $this->assert_library_records_not_retained( [ (int) $row['id'], (int) $row['source_version_id'] ], [ (int) $row['item_id'] ] );
            $this->must_update( $versions, [ 'readiness_status' => 'quarantined', 'provider_managed' => 0, 'is_primary' => 0 ], [ 'id' => (int) $row['id'] ] );
            $this->record_quarantine( $quarantine, [ 'entity' => 'library_version', 'id' => (int) $row['id'], 'field' => 'source_version_id', 'value' => (int) $row['source_version_id'], 'reason' => 'orphan_source_lineage' ] );
            $result['orphan_lineage_quarantined']++;
        }
        $orphan_items = $wpdb->get_results( "SELECT child.id,child.parent_id FROM {$items} child LEFT JOIN {$items} parent ON parent.id=child.parent_id WHERE child.parent_id>0 AND parent.id IS NULL", ARRAY_A );
        foreach ( (array) $orphan_items as $row ) {
            $affected_versions = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$versions} WHERE item_id=%d", (int) $row['id'] ) );
            if ( false === $affected_versions || ! empty( $wpdb->last_error ) ) throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
            $this->assert_library_records_not_retained( array_map( 'intval', (array) $affected_versions ), [ (int) $row['id'] ] );
            $this->must_update( $items, [ 'parent_id' => 0, 'status' => 'draft', 'is_unlisted' => 1, 'visibility' => 'private' ], [ 'id' => (int) $row['id'] ] );
            $this->record_quarantine( $quarantine, [ 'entity' => 'library_item', 'id' => (int) $row['id'], 'field' => 'parent_id', 'value' => (int) $row['parent_id'], 'reason' => 'orphan_library_item_detached' ] );
            $result['orphan_items_detached']++;
        }
    }

    private function quarantine_empty_ready_tracks() {
        global $wpdb;
        $tracks = $wpdb->prefix . 'iarf_lms_media_tracks';
        $sources = $wpdb->prefix . 'iarf_lms_media_sources';
        $changed = $wpdb->query( "UPDATE {$tracks} mt LEFT JOIN {$sources} ms ON ms.track_id=mt.id AND ms.readiness_status='ready' SET mt.readiness_status='quarantined',mt.is_default=0,mt.updated_at=UTC_TIMESTAMP() WHERE mt.readiness_status='ready' AND ms.id IS NULL" );
        if ( false === $changed ) throw new RuntimeException( $wpdb->last_error ?: 'Could not quarantine empty ready tracks.' );
    }

	/**
	 * Refuse orphan cleanup when immutable published history retains a record.
	 *
	 * @param array $version_ids Candidate Library version IDs.
	 * @param array $item_ids Candidate Library item IDs.
	 * @throws RuntimeException On retained references or unavailable inspection.
	 */
	private function assert_library_records_not_retained( array $version_ids, array $item_ids ) {
		$version_ids = array_values( array_unique( array_filter( array_map( 'intval', $version_ids ) ) ) );
		$item_ids    = array_values( array_unique( array_filter( array_map( 'intval', $item_ids ) ) ) );
		if ( ! $version_ids && ! $item_ids ) {
			return;
		}

		if ( class_exists( 'IARF_LMS_Library_Authoring_Gateway' ) && method_exists( 'IARF_LMS_Library_Authoring_Gateway', 'inspect_library_reference_deletion' ) ) {
			try {
				$decision = IARF_LMS_Library_Authoring_Gateway::inspect_library_reference_deletion( $version_ids, $item_ids );
			} catch ( Throwable $error ) {
				throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup: ' . $error->getMessage(), 0, $error );
			}
			if ( ! is_array( $decision ) || ! isset( $decision['decision'] ) ) {
				throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
			}
			$state = (string) $decision['decision'];
			if ( 'unavailable' === $state ) {
				// The migration deliberately sets its pending gate before
				// reconciliation. The authoring gateway refuses all reads
				// while that gate is active, so use the immutable
				// snapshot scan below for this one expected state.
				if ( 'migration_pending' !== (string) ( $decision['reason'] ?? '' ) ) {
					throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
				}
			}
			if ( 'blocked' === $state ) {
				if ( ! array_key_exists( 'published_revision_ids', $decision ) ) {
					throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
				}
				if ( ! empty( $decision['published_revision_ids'] ) ) {
					throw new RuntimeException( 'Cannot quarantine or detach a Library record retained by a published LMS revision.' );
				}
				return;
			}
			if ( 'allow' === $state ) {
				return;
			}
			if ( 'unavailable' !== $state ) {
				throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
			}
		}

		global $wpdb;
		$retained    = 'Cannot quarantine or detach a Library record retained by a published LMS revision.';
		$suppression = $wpdb->suppress_errors( true );
		try {
			$revisions        = $wpdb->prefix . 'iarf_lms_course_revisions';
			$wpdb->last_error = '';
			if ( ! $this->table_exists( $revisions ) || '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
			}
			// Current shared reads must not use an older caller snapshot.
			// Locks remain owned by that caller until its transaction ends.
			$wpdb->last_error = '';
			$rows             = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,course_id,revision_state,published_at,payload FROM %i WHERE revision_state='published' OR published_at IS NOT NULL ORDER BY id ASC LOCK IN SHARE MODE",
					$revisions
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
			}
			$retained_versions = array();
			$retained_items    = array();
			// Curated option identities must not be guessed from malformed values.
			$positive_id      = static function ( $value ) {
				if ( is_int( $value ) ) {
					return $value > 0 ? $value : 0;
				}
				if ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
					return 0;
				}
				$maximum = (string) PHP_INT_MAX;
				if ( strlen( $value ) > strlen( $maximum ) || ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 ) ) {
					return 0;
				}
				return (int) $value;
			};
			$collect_versions = static function ( $pins ) use ( $positive_id, &$retained_versions ) {
				if ( ! is_array( $pins ) || ! array_is_list( $pins ) ) {
					throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
				}
				foreach ( $pins as $pin ) {
					$id = $positive_id( $pin );
					if ( $id < 1 ) {
						throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
					}
					$retained_versions[] = $id;
				}
			};
			$collect_options  = static function ( $stored ) use ( $positive_id, $collect_versions, &$retained_items ) {
				if ( null === $stored || ( is_string( $stored ) && in_array( trim( $stored ), array( '', 'null' ), true ) ) ) {
					return;
				}
				$options = is_string( $stored ) ? json_decode( $stored, true ) : $stored;
				if ( ! is_array( $options ) || ! array_is_list( $options ) ) {
					throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
				}
				foreach ( $options as $entry ) {
					if ( ! is_array( $entry ) || $positive_id( $entry['library_item_id'] ?? null ) < 1 ) {
						throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
					}
					$retained_items[] = $positive_id( $entry['library_item_id'] );
					$collect_versions( array_key_exists( 'version_ids', $entry ) ? $entry['version_ids'] : array() );
				}
			};
			$collect          = static function ( $value ) use ( &$collect, &$retained_versions, &$retained_items, $positive_id, $collect_versions, $collect_options ) {
				if ( is_object( $value ) ) {
					$value = (array) $value;
				}
				if ( ! is_array( $value ) ) {
					return;
				}
				foreach ( $value as $key => $child ) {
					if ( in_array( $key, array( 'library_version_id', 'file_version_id', 'subtitle_version_id' ), true ) ) {
						$id = (int) $child;
						if ( $id > 0 ) {
							$retained_versions[] = $id;
						}
					} elseif ( 'library_item_id' === $key ) {
						$id = (int) $child;
						if ( $id > 0 ) {
							$retained_items[] = $id;
						}
					} elseif ( 'document_options' === $key ) {
						$collect_options( $child );
					} elseif ( 'version_ids' === $key && $positive_id( $value['library_item_id'] ?? null ) > 0 ) {
						$collect_versions( $child );
					}
					if ( is_array( $child ) || is_object( $child ) ) {
						$collect( $child );
					}
				}
			};
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['payload'] ) || ! is_string( $row['payload'] ) ) {
					throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
				}
				$payload = json_decode( $row['payload'], true );
				if ( ! is_array( $payload ) ) {
					throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
				}
				$collect( $payload );
			}
			if ( array_intersect( $version_ids, array_values( array_unique( $retained_versions ) ) ) || array_intersect( $item_ids, array_values( array_unique( $retained_items ) ) ) ) {
				throw new RuntimeException( 'Cannot quarantine or detach a Library record retained by a published LMS revision.' );
			}
		} catch ( Throwable $error ) {
			if ( $error instanceof RuntimeException && $retained === $error->getMessage() ) {
				throw $error;
			}
			throw new RuntimeException( 'Could not verify retained LMS publication references before orphan cleanup.' );
		} finally {
			$wpdb->suppress_errors( $suppression );
			$wpdb->last_error = '';
		}
	}

    private function blocking_issues( array $report, $include_pending, $inside_transaction = false ) {
        $issues = [];
        if ( empty( $report['schema']['ready'] ) ) $issues[] = 'LMS schema is incomplete';
        if ( empty( $report['library']['schema_ready'] ) ) $issues[] = 'Library schema is incomplete';
        if ( ! empty( $report['library']['migration_pending'] ) ) $issues[] = 'Library controlled migration is pending';
        if ( $include_pending && ! empty( $report['pending'] ) ) $issues[] = 'LMS controlled migration is pending';
        foreach ( (array) $report['orphans'] as $name => $count ) if ( (int) $count > 0 ) $issues[] = "{$name}={$count}";
        foreach ( (array) $report['stale_library_item_links'] as $name => $count ) if ( (int) $count > 0 ) $issues[] = "stale_{$name}_library_links={$count}";
        foreach ( [ 'active_orphan_versions', 'orphan_source_lineage', 'orphan_items', 'noncanonical_ready_subtitles', 'unsafe_lms_source_items' ] as $name ) {
            $count = (int) ( $report['library']['counts'][$name] ?? 0 );
            if ( $count ) $issues[] = "{$name}={$count}";
        }
        if ( (int) $report['phantom_media_values'] ) $issues[] = 'phantom_media_values=' . (int) $report['phantom_media_values'];
        if ( (int) $report['legacy_language_values'] ) $issues[] = 'legacy_language_values=' . (int) $report['legacy_language_values'];
        if ( ! $inside_transaction && (int) ( $report['unknown_subtitle_languages']['count'] ?? 0 ) ) {
            $issues[] = 'unknown_subtitle_languages=' . (int) $report['unknown_subtitle_languages']['count'] . ' (assign a language before publication)';
        }
        foreach ( (array) ( $report['audit_errors'] ?? [] ) as $error ) $issues[] = 'audit_error[' . ( $error['context'] ?? 'query' ) . ']=' . ( $error['message'] ?? 'unknown SQL error' );
        if ( ! $inside_transaction && (int) $report['published_courses_without_revision'] ) $issues[] = 'published_courses_without_revision=' . (int) $report['published_courses_without_revision'];
        if ( ! empty( $report['published_media_issues'] ) ) $issues[] = 'published_media_issues=' . count( (array) $report['published_media_issues'] ) . ' (scoped repair required)';
        $drive = (array) $report['gdrive'];
        if ( ! empty( $drive['required'] ) && empty( $drive['checked'] ) ) $issues[] = 'Google Drive provider check is required';
        if ( ! empty( $drive['errors'] ) ) $issues[] = 'Google Drive provider check has errors';
        if ( ! empty( $drive['invalid'] ) ) $issues[] = 'invalid Google Drive IDs=' . count( $drive['invalid'] );
        return $issues;
    }

    private function get_library_version( $version_id ) {
        global $wpdb;
        if ( $version_id <= 0 ) return null;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}free_library_item_versions WHERE id=%d", $version_id ), ARRAY_A );
    }

    private function version_kind_matches_role( array $version, $role ) {
        $version_role = sanitize_key( $version['version_role'] ?? 'main' );
        $file_type = strtolower( (string) ( $version['file_type'] ?? '' ) );
        $filename = strtolower( (string) ( $version['original_filename'] ?? '' ) );
        if ( 'subtitle' === $role ) return 'subtitle' === $version_role || false !== strpos( $file_type, 'subtitle' ) || 'text/vtt' === $file_type || preg_match( '/\.(vtt|srt)$/', $filename );
        if ( in_array( $role, [ 'main', 'dub' ], true ) ) return ! in_array( $version_role, [ 'subtitle', 'transcript', 'translated_document' ], true ) && false === strpos( $file_type, 'subtitle' );
        if ( 'translated_document' === $role ) return ! in_array( $version_role, [ 'subtitle', 'transcript', 'dub' ], true ) && ! $this->looks_like_video( $filename, '', $file_type );
        return true;
    }

    private function is_canonical_subtitle( array $version ) {
        return 'subtitle' === ( $version['version_role'] ?? '' )
            && 'ready' === ( $version['readiness_status'] ?? '' )
            && 'local_file' === ( $version['source_type'] ?? '' )
            && 'text/vtt' === strtolower( (string) ( $version['file_type'] ?? '' ) )
            && (bool) preg_match( '/\.vtt$/i', (string) ( $version['original_filename'] ?? '' ) )
            && ! empty( $version['source_hash'] )
            && ! empty( $version['playback_compatible'] );
    }

    private function version_provider_is_verified( array $version, array $drive_audit ) {
        $type = (string) ( $version['source_type'] ?? '' );
        $value = trim( (string) ( $version['source_value'] ?? '' ) );
        if ( ! $this->valid_provider_value( $value ) ) return false;
        if ( 'youtube' === $type ) return (bool) preg_match( '/^[A-Za-z0-9_-]{11}$/', $value );
        if ( 'google_drive' === $type ) return ! empty( $drive_audit['checked'] )
            && empty( $drive_audit['errors'] )
            && in_array( $value, (array) ( $drive_audit['valid'] ?? [] ), true );
        if ( 'url' === $type ) return ! IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $value ) && (bool) filter_var( $value, FILTER_VALIDATE_URL );
        return in_array( $type, [ 'local_file', 'media_library_id' ], true );
    }

    private function looks_like_video( $filename, $mime, $file_type ) {
        return 0 === strpos( strtolower( (string) $mime ), 'video/' )
            || 0 === strpos( strtolower( (string) $file_type ), 'video' )
            || (bool) preg_match( '/\.(mp4|m4v|mov|webm)$/i', (string) $filename );
    }

    private function infer_file_type( $role, $filename, $mime, $existing_type, $entity_type = 'syllabus' ) {
        if ( $mime ) return sanitize_text_field( $mime );
        if ( $existing_type ) return sanitize_text_field( $existing_type );
        if ( 'attachment' !== $entity_type && in_array( $role, [ 'main', 'dub' ], true ) ) return 'video';
        $extension = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
        return $extension ?: 'document';
    }

    private function merge_source_metadata( $raw, $course_id, $entity_type, $entity_id, $source_type, $source_value ) {
        $metadata = is_string( $raw ) ? json_decode( $raw, true ) : (array) $raw;
        if ( ! is_array( $metadata ) ) $metadata = [];
        $metadata['lms_migration'] = [
            'course_id' => (int) $course_id, 'entity_type' => $entity_type, 'entity_id' => (int) $entity_id,
            'original_source_type' => $source_type, 'original_source_value' => $source_value,
        ];
        return wp_json_encode( $metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    }

    private function normalize_language( $value, $fallback = 'und' ) {
        if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
            $normalized = IARF_LMS_Localization_Service::normalize_language( $value );
            if ( $normalized ) return $normalized;
        }
        $raw = trim( (string) $value );
        $legacy = [ 'en' => 'en', 'english' => 'en', 'du' => 'nl', 'dutch' => 'nl', 'ge' => 'de', 'german' => 'de', 'hu' => 'hu', 'hungarian' => 'hu' ];
        if ( isset( $legacy[strtolower( $raw )] ) ) return $legacy[strtolower( $raw )];
        if ( ! preg_match( '/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/', $raw ) ) return $fallback;
        $parts = explode( '-', $raw );
        $parts[0] = strtolower( $parts[0] );
        foreach ( $parts as $index => $part ) {
            if ( 0 === $index ) continue;
            $parts[$index] = 4 === strlen( $part ) ? ucfirst( strtolower( $part ) ) : ( ( 2 === strlen( $part ) || 3 === strlen( $part ) && ctype_digit( $part ) ) ? strtoupper( $part ) : strtolower( $part ) );
        }
        return implode( '-', $parts );
    }

    private function valid_provider_value( $value ) {
        $value = strtolower( trim( (string) $value ) );
        return '' !== $value && ! in_array( $value, [ '0', 'null', 'undefined' ], true );
    }

    private function is_missing_drive_error( $message ) {
        return (bool) preg_match( '/(?:\b404\b|not\s+found|file\s+not\s+found)/i', (string) $message );
    }

    private function record_quarantine( array &$rows, array $entry ) {
        $entry['recorded_at'] = $entry['recorded_at'] ?? current_time( 'mysql', true );
        $rows[] = $entry;
    }

    private function deduplicate_quarantine( array $rows ) {
        $unique = [];
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) continue;
            $identity = [ $row['entity'] ?? '', $row['id'] ?? 0, $row['field'] ?? '', $row['value'] ?? '', $row['reason'] ?? '' ];
            $key = hash( 'sha256', wp_json_encode( $identity ) );
            if ( ! isset( $unique[$key] ) ) $unique[$key] = $row;
        }
        return array_values( $unique );
    }

    private function drive_audit_receipt( array $audit ) {
        $valid = array_values( (array) ( $audit['valid'] ?? [] ) );
        sort( $valid, SORT_STRING );
        return [ 'checked_at' => current_time( 'mysql', true ), 'ids' => count( $valid ), 'sha256' => hash( 'sha256', wp_json_encode( $valid ) ), 'checked' => ! empty( $audit['checked'] ) ];
    }

    private function table_exists( $table ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    }

    private function table_columns( $table ) {
        global $wpdb;
        return array_map( 'strval', (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`", 0 ) );
    }

    private function must_insert( $table, array $data ) {
        global $wpdb;
        if ( false === $wpdb->insert( $table, $data ) ) throw new RuntimeException( $wpdb->last_error ?: "Could not insert into {$table}." );
    }

    private function must_update( $table, array $data, array $where ) {
        global $wpdb;
        if ( false === $wpdb->update( $table, $data, $where ) ) throw new RuntimeException( $wpdb->last_error ?: "Could not update {$table}." );
    }

    private function print_report( $report ) {
        WP_CLI::line( wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
    }
}

WP_CLI::add_command( 'iarf-lms migration', 'IARF_LMS_Migration_Command' );
