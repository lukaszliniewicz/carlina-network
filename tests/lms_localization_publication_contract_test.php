<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$installer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );
$migration = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-migration-command.php' );
$localization = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php' );
$media_writer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-media-variant-writer.php' );
$media_source_writer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-iarf-lms-media-source-writer.php' );
$localization_workflow = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-workflow.php' );
$course_revision_store = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-revision-store.php' );
$publication = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$published_snapshot_reader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-published-snapshot-reader.php' );
$course = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$course_drafts = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-draft-write-service.php' );
$course_deletion = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-deletion-service.php' );
$course_integrations = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php' );
$course_projection = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$translation_access = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$download_controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-download-controller.php' );
$upload_controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-course-media-upload-controller.php' );
$routes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$mcp = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php' );

function assert_lms_arch( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS localization/publication contract failed: {$message}\n" );
        exit( 1 );
    }
}

foreach ( [
    'iarf_content_languages', 'iarf_lms_course_languages', 'iarf_lms_localizations',
    'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_course_revisions',
    'iarf_lms_sync_jobs', 'iarf_lms_metrics',
] as $table ) assert_lms_arch( strpos( $installer, $table ) !== false, "missing additive table {$table}" );
preg_match( "/private const DB_VERSION = '([^']+)'/", $installer, $schema_version );
assert_lms_arch( ! empty( $schema_version[1] ) && version_compare( $schema_version[1], '1.13.7', '>=' ), 'schema version predates the required LMS schema' );
assert_lms_arch( strpos( $installer, "dub_mode varchar(24) DEFAULT '' NOT NULL" ) !== false, 'dub realization mode is not durable on logical media tracks' );
assert_lms_arch( strpos( $installer, 'announce_on_publish tinyint(1) DEFAULT 1 NOT NULL' ) !== false, 'recording announcement preference is not durable or does not preserve existing behavior' );
assert_lms_arch( strpos( $routes, "'announce_on_publish' => [" ) !== false && strpos( $upload_controller, "\$context['announce_on_publish']") !== false && strpos( $media_writer, "\$data['announce_on_publish']") !== false, 'recording announcement preference is not carried from API input into the durable media track' );
assert_lms_arch( strpos( $installer, 'lease_token char(64) DEFAULT NULL' ) !== false, 'sync jobs have no additive worker-fence column' );
assert_lms_arch( strpos( $publication, 'heartbeat_job_lease' ) !== false && strpos( $publication, "lease_token = %s" ) !== false, 'publication worker writes are not lease-fenced' );
assert_lms_arch( strpos( $publication, "Worker lease expired; safely fenced and requeued." ) !== false && strpos( $publication, 'lease_token = NULL' ) !== false, 'expired worker leases are not safely fenced before requeue' );
assert_lms_arch( strpos( $installer, 'Existing installations are deliberately not changed on a web' ) !== false, 'request-time migration guard is absent' );
assert_lms_arch( strpos( $installer, "VARCHAR(35)" ) !== false || strpos( $installer, 'varchar(35)' ) !== false, 'BCP 47 storage is truncated' );

assert_lms_arch( strpos( $migration, 'preflight' ) !== false && strpos( $migration, 'apply' ) !== false && strpos( $migration, 'verify' ) !== false, 'controlled migration phases are incomplete' );
assert_lms_arch( strpos( $migration, "empty( \$assoc_args['yes'] )" ) !== false, 'migration apply lacks explicit confirmation' );
assert_lms_arch( strpos( $migration, "'youtube'" ) !== false && strpos( $migration, "'attachment'" ) !== false, 'YouTube/attachment backfill is incomplete' );
assert_lms_arch( strpos( $migration, 'No remote Drive or YouTube asset was deleted' ) !== false, 'non-destructive migration guarantee is absent' );
assert_lms_arch( strpos( $migration, 'Any retained language is stale compatibility metadata.' ) !== false && strpos( $migration, "if ( null !== \$row['subtitle_language'] )" ) !== false, 'detached subtitles retain a phantom language or NULL is incorrectly treated as a legacy language' );
assert_lms_arch( substr_count( $migration, "IS NOT NULL AND (TRIM({\$column})='' OR LOWER(TRIM({\$column})) IN ('0','undefined','null'))" ) >= 3, 'empty compatibility provider fields are not canonicalized to SQL NULL' );
assert_lms_arch( strpos( $migration, '--check-gdrive is required whenever retained Google Drive IDs exist.' ) !== false, 'Drive-backed apply is not provider-gated' );
assert_lms_arch( strpos( $migration, "\$wpdb->query( 'START TRANSACTION' )" ) !== false && strpos( $migration, "\$wpdb->query( 'ROLLBACK' )" ) !== false, 'reconciliation is not transaction-safe' );
assert_lms_arch( strpos( $migration, 'lms_media_source_container' ) !== false && strpos( $migration, "'visibility' => 'private'" ) !== false, 'direct media is not assigned to a private LMS-owned Library item' );
assert_lms_arch( strpos( $migration, 'canonicalize_subtitle_version' ) !== false && strpos( $migration, "'version_role' => 'subtitle'" ) !== false, 'subtitle migration does not guarantee canonical VTT identity' );
assert_lms_arch( strpos( $migration, "ms.library_version_id<=0" ) !== false && strpos( $migration, "v.readiness_status<>'ready'" ) !== false, 'ready LMS sources are not verified against ready Library versions' );
assert_lms_arch( strpos( $migration, "'provider_managed' => 0" ) !== false && strpos( $migration, "'readiness_status' => 'quarantined'" ) !== false, 'unmanaged/orphaned provider records are not safely quarantined' );
assert_lms_arch( strpos( $migration, "WP_CLI::error( 'Verification failed:" ) !== false, 'verify does not block rollout on unresolved migration defects' );

assert_lms_arch( strpos( $localization_workflow, 'publication_request_required' ) !== false, 'localization can bypass course publication' );
assert_lms_arch( strpos( $localization, 'source_hash' ) !== false && strpos( $localization, 'expected_revision' ) !== false, 'staleness/revision contract is incomplete' );
assert_lms_arch( strpos( $localization, "\$can_view_content = \$include_working || ! empty( \$course->capabilities['can_view_content'] )" ) !== false, 'localized content does not inherit the canonical LMS content-access decision' );
assert_lms_arch( preg_match( '/\$media_tracks\s*=\s*\$can_view_content/', $localization ) === 1, 'overview-only viewers can receive localized media sources' );
assert_lms_arch( strpos( $localization, 'if ( $can_view_content || $share ) {' ) !== false && strpos( $localization, 'if ( $share && ! $share->opens_row( $session->id ) ) continue;' ) !== false, 'nested translated descriptions are not protected by content access' );
assert_lms_arch( strpos( $media_source_writer, 'media_timeline_mismatch' ) !== false && strpos( $media_source_writer, 'version_timeline' ) !== false, 'Library media versions can cross logical timelines' );
// Material identity/hash sensitivity is exercised by lms_translation_source_reader_test.php.
assert_lms_arch( strpos( $localization, "role = 'translated_document'" ) !== false && strpos( $localization, "readiness_status = 'draft', is_default = 0" ) !== false, 'relinked source materials do not stale translated-document tracks' );
assert_lms_arch( strpos( $localization, 'translated_session_count' ) !== false && strpos( $localization, 'learner_ready_session_count' ) !== false && strpos( $localization, 'source_recording_count' ) !== false && strpos( $localization, 'translated_recording_count' ) !== false, 'learner language advertisement does not expose auditable learning/media coverage counts' );
assert_lms_arch( strpos( $localization, "\$accepted_statuses = \$include_working ? [ 'approved', 'published' ] : [ 'published' ]" ) !== false, 'learner language advertisement trusts unreviewed or unpublished translation units' );
assert_lms_arch( strpos( $localization, "'text' === \$delivery_level" ) !== false && strpos( $localization, 'alternate_audio_coverage' ) !== false && strpos( $localization, 'separate_dub_coverage' ) !== false, 'learner media coverage is not scoped by declared delivery level and dub mode' );
assert_lms_arch( substr_count( $localization, 'foreach ( (array) ( $course->course_materials ?? [] ) as $attachment )' ) === 1, 'localized course materials are not projected through canonical attachment identities' );
assert_lms_arch( strpos( $localization_workflow, 'translation_source_reader->load_units( $course_id )' ) !== false && strpos( $localization_workflow, "\$rows[\$row['entity_type'] . ':' . (int) \$row['entity_id']]" ) !== false, 'completion can count stale or removed localization identities instead of the current source graph' );
// Assignee validation, omitted/zero assignments, disabled-target retention and delivery review resets are exercised by lms_course_language_transaction_test.php.
assert_lms_arch( strpos( $course_drafts, 'An existing disabled source may be retained.' ) !== false, 'disabling an in-use registry language breaks subsequent source-course saves' );
assert_lms_arch( strpos( $localization, "\$localization['status'] ?? \$localization['workflow_status'] ?? 'published'" ) !== false, 'published snapshot localizations do not preserve workflow status on public reads' );
assert_lms_arch( strpos( $localization, 'normalize_legacy_media_response' ) === false && strpos( $localization, 'normalize_legacy_media_entity' ) === false, 'localization enrichment still owns flat media normalization' );
// Returned registry/localization row types are exercised by lms_localization_row_format_test.php.
assert_lms_arch( strpos( $localization, 'localization_staleness_update_failed' ) !== false && strpos( $localization, 'translated_document_staleness_update_failed' ) !== false, 'source edits can commit after a failed staleness write' );
assert_lms_arch( strpos( $localization_workflow, 'localization_completion_update_failed' ) !== false && substr_count( $localization_workflow, 'is_wp_error( $completion )' ) >= 3, 'localization writes can commit after completion recomputation fails' );
assert_lms_arch( strpos( $localization, 'get_translation_workspace' ) !== false && strpos( $localization, 'load_translation_source_units' ) !== false, 'joined translation workspace or bulk source hydration is missing' );
assert_lms_arch( strpos( $localization, 'save_translation_drafts' ) !== false && strpos( $localization, 'transition_translation_batch' ) !== false, 'atomic multi-unit translation workflows are missing' );
// Owned entity locks, revision fences, source staleness, revision storage and
// postcommit notification are executed
// by lms_course_writer_transaction_test.php against the actual writer services.
assert_lms_arch( substr_count( $localization_workflow, "count( \$units ) > 100" ) >= 1, 'translation batches are not bounded' );
assert_lms_arch( strpos( $localization_workflow, 'duplicate_translation_unit' ) !== false, 'translation batches can contain ambiguous duplicate identities' );
assert_lms_arch( strpos( $localization_workflow, "Bulk transitions support draft, in_review, or approved. Publication requires a course publication request." ) !== false, 'bulk review can bypass the course publication gate' );
assert_lms_arch( strpos( $publication, 'RETRY_DELAYS = [ 30, 120, 600, 1800, 7200 ]' ) !== false, 'documented retry policy changed' );
assert_lms_arch( strpos( $published_snapshot_reader, "revision_state = 'published'" ) !== false, 'public snapshot is not revision-gated' );
assert_lms_arch( substr_count( $publication, 'compensate_revision_integrations' ) >= 4 && strpos( $publication, "[ 'executing', 'completed', 'compensating' ]" ) !== false, 'promotion failures are not explicitly journal-compensated' );
assert_lms_arch( strpos( $publication, 'promote_projection' ) !== false && strpos( $publication, "\$wpdb->query( 'ROLLBACK' )" ) !== false, 'LMS and Library promotion do not share a rollback boundary' );
assert_lms_arch( strpos( $publication, 'caption_publish' ) !== false, 'caption publication is not a required revision job' );
assert_lms_arch( strpos( $publication, "sanitize_key( \$version['timeline_group']" ) !== false, 'publication does not revalidate Library media timelines' );
assert_lms_arch( strpos( $publication, 'translation_no_learner_ready_session' ) !== false, 'publication does not enforce unit-scoped learner-ready translation coverage' );
assert_lms_arch( strpos( $localization, '$source_recordings[$entity_id][$timeline]' ) !== false && strpos( $localization, '$subtitle_coverage[$language][$entity_id][$timeline]' ) !== false, 'subtitle completeness collapses distinct session recording timelines' );
assert_lms_arch( strpos( $localization, 'alternate_audio_coverage' ) !== false && strpos( $localization, 'separate_dub_coverage' ) !== false, 'dub completeness ignores alternate-audio versus separate-video semantics' );
assert_lms_arch( strpos( $localization, 't.dub_mode' ) !== false && strpos( $localization, 's.provider_ref' ) !== false && preg_match( "/'dub_mode'\\s*=>\\s*\\(string\\)/", $localization ) === 1, 'compact course-language coverage drops dub realization/provider identity' );
assert_lms_arch( strpos( $publication, 'foreach ( (array) ( $snapshot[\'syllabus\'] ?? [] ) as &$row )' ) === false && strpos( $publication, 'foreach ( (array) ( $snapshot[\'attachments\'] ?? [] ) as &$row )' ) === false, 'published provider metadata is written into a temporary snapshot copy' );
// Candidate selection, raw workflow aliases, partial completion, old-snapshot
// exclusion and workflow payload are executed by the schema-2 builder golden.
assert_lms_arch( strpos( $publication, 'translation_not_approved' ) !== false, 'an unapproved target language can pass the publication gate' );
assert_lms_arch( strpos( $publication, 'A newer draft superseded this candidate.' ) !== false, 'stale jobs are not rejected' );
assert_lms_arch( strpos( $publication, 'Course was deleted before this job could run.' ) !== false, 'orphaned publication deliveries are not terminalized' );

$withdrawal_start = strpos( $publication, 'public function withdraw_publication' );
$withdrawal_end = strpos( $publication, 'private function rest_status_url', $withdrawal_start );
$withdrawal_contract = false !== $withdrawal_start && false !== $withdrawal_end
    ? substr( $publication, $withdrawal_start, $withdrawal_end - $withdrawal_start )
    : '';
assert_lms_arch( '' !== $withdrawal_contract, 'published courses have no explicit withdrawal lifecycle' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local source for the standalone contract fixture.
$withdrawal_owner = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-withdrawal-service.php' );
assert_lms_arch( strpos( $withdrawal_contract, 'IARF_LMS_Publication_Withdrawal_Service' ) !== false && strpos( $withdrawal_contract, '->withdraw( $course_id, $expected_revision, $actor_user_id )' ) !== false, 'withdrawal does not delegate to the database-only owner' );
assert_lms_arch( strpos( $withdrawal_owner, "SET status = 'draft', publication_state = 'draft', sync_state = 'idle', content_revision = content_revision + 1" ) !== false, 'publication withdrawal does not atomically create a new draft revision' );
assert_lms_arch( strpos( $withdrawal_owner, '->withdraw_projection( $course_id, $published, $root )' ) !== false && strpos( $withdrawal_owner, "'linked' !== \$course->library_sync_mode" ) !== false, 'withdrawal lost the owned-only Library boundary' );
assert_lms_arch( strpos( $withdrawal_owner, '$transaction->rollback()' ) !== false && strpos( $withdrawal_contract, 'restore_course_projection' ) === false && strpos( $withdrawal_owner, 'rest_do_request' ) === false, 'withdrawal reintroduced separate REST compensation' );
assert_lms_arch( strpos( $withdrawal_owner, "SET workflow_status = 'approved', published_at = NULL" ) !== false, 'withdrawal leaves working translations incorrectly marked as published' );
assert_lms_arch( strpos( $withdrawal_owner, 'published_revision_id = NULL' ) === false && strpos( $withdrawal_owner, "'published_revision' => \$published" ) !== false, 'withdrawal discards the immutable last-public revision pointer' );
assert_lms_arch( strpos( $withdrawal_contract, 'resync_publication_activity' ) !== false && strpos( $withdrawal_contract, 'iarf_lms_course_unpublished' ) !== false, 'publication withdrawal does not update its public activity lifecycle' );
$published_snapshot_loader_start = strpos( $publication, 'private function load_published_snapshot' );
$published_snapshot_loader_end = false !== $published_snapshot_loader_start ? strpos( $publication, "\n    }", $published_snapshot_loader_start ) : false;
$published_snapshot_loader = false !== $published_snapshot_loader_end
    ? substr( $publication, $published_snapshot_loader_start, $published_snapshot_loader_end - $published_snapshot_loader_start )
    : '';
assert_lms_arch(
    strpos( $publication, 'public function get_published_snapshot( $course_id )' ) !== false
    && strpos( $publication, 'return $this->load_published_snapshot( $course_id, true );' ) !== false
    && strpos( $publication, 'public function get_last_published_snapshot( $course_id )' ) !== false
    && strpos( $publication, 'return $this->load_published_snapshot( $course_id, false );' ) !== false
    && strpos( $published_snapshot_loader, 'IARF_LMS_Published_Snapshot_Reader' ) !== false
    && strpos( $published_snapshot_loader, '->get( $course_id, $require_active_course )' ) !== false
    && strpos( $published_snapshot_reader, "AND c.status = 'published' AND r.revision_state = 'published'" ) !== false,
    'active and retained published snapshots do not delegate through the reader with their distinct status gates'
);
assert_lms_arch( substr_count( $publication, 'get_last_published_snapshot' ) >= 2 && strpos( $course_integrations, 'get_last_published_snapshot' ) !== false, 'withdrawal visibility protection discarded the retained last-public comparison/compensation baseline' );
assert_lms_arch( strpos( $course_revision_store, "status = 'published' AND published_revision_id > 0 THEN 'published' ELSE 'draft'" ) !== false, 'later draft edits can incorrectly resurrect withdrawn publication state' );
assert_lms_arch( strpos( $course_projection, "! \$preview_state['use_draft'] && ! IARF_LMS_Access_Policy::can_manage( \$course, \$user_id ) && ! \$can_read_working && IARF_LMS_Access_Policy::is_published_lifecycle( \$course ) && ! empty( \$course->published_revision_id )" ) !== false, 'a withdrawn course can still project its retained last-public snapshot by direct URL (the only exception is an explicitly authorized working_draft preview read)' );
$download_gate_start = strpos( $course, 'private function download_requires_published_snapshot' );
$download_gate_end   = false !== $download_gate_start ? strpos( $course, "\n\t}", $download_gate_start ) : false;
$download_gate       = false !== $download_gate_end
	? substr( $course, $download_gate_start, $download_gate_end - $download_gate_start )
	: '';
assert_lms_arch(
	2 === substr_count( $course, '$this->download_requires_published_snapshot( $course, $can_manage, $can_translate, $preview' )
	&& false !== strpos( $download_gate, '! $can_manage' )
	&& false !== strpos( $download_gate, '! $can_translate' )
	&& false !== strpos( $download_gate, '! $use_draft' )
	&& false !== strpos( $download_gate, 'IARF_LMS_Access_Policy::is_published_lifecycle( $course )' )
	&& false !== strpos( $download_gate, '! empty( $course->published_revision_id )' ),
	'child downloads do not share the active-publication gate and authorized working-read exceptions'
);

assert_lms_arch(
    strpos( $course, 'perform_external_sync' ) === false
    && strpos( $course_drafts, 'perform_external_sync' ) === false
    && strpos( $course_drafts, 'only after an explicit candidate publication request' ) !== false
    && strpos( $course, 'function reconcile_publication_integrations' ) !== false,
    'draft writes do not have a clean publication-saga boundary'
);
assert_lms_arch( substr_count( $course_drafts, 'is_wp_error( $staleness )' ) >= 2, 'course or syllabus source edits do not roll back failed translation invalidation' );
assert_lms_arch( strpos( $course_deletion, 'course_unpublication_required' ) !== false, 'published course deletion can bypass the revision lifecycle' );
assert_lms_arch( strpos( $course_deletion, 'course_publication_active' ) !== false && strpos( $course_deletion, 'course_compensation_required' ) !== false, 'course deletion is not gated on publication/compensation state' );
assert_lms_arch( strpos( $course_deletion, 'course_external_cleanup_required' ) !== false, 'course deletion can orphan owned provider projections' );
assert_lms_arch( strpos( $course_deletion, "'iarf_lms_media_sources'" ) !== false && strpos( $course_deletion, "'iarf_lms_course_revisions'" ) !== false, 'course deletion does not clean localization/publication dependencies' );
assert_lms_arch( strpos( $course_deletion, 'as_unschedule_all_actions' ) !== false, 'deleted-course publication deliveries are not unscheduled' );
assert_lms_arch( strpos( $course_projection, 'project_translator_source_workspace' ) !== false && strpos( $course_projection, 'future provider fields are fail-closed' ) !== false && strpos( $controller, 'format_translator_media_track' ) !== false && strpos( $controller, 'redact_translator_provider_fields' ) !== false, 'assigned translator course reads do not use the bounded read-only media projection' );
assert_lms_arch( strpos( $course_projection, "'download_url'" ) !== false && strpos( $course, 'working_read_languages' ) !== false, 'working readers cannot open course-authorized source materials' );
assert_lms_arch( strpos( $routes, "'methods' => 'GET, HEAD'" ) !== false && strpos( $download_controller, "new WP_REST_Request( \$method, \$path )" ) !== false, 'protected LMS proxies do not preserve browser GET/HEAD delivery semantics' );
assert_lms_arch( strpos( $course_projection, "\$scope === 'translations'" ) !== false && strpos( $course_projection, 'catalogue_access' ) !== false && strpos( $translation_access, "translator_user_id = %d" ) !== false && strpos( $controller, "\$translation_scope" ) !== false, 'assigned translators have no scoped course-discovery entry point' );
assert_lms_arch( strpos( $course_projection, 'project_translator_course_card' ) !== false && strpos( $course_projection, 'newly added provider, enrollment, or projection fields remain private' ) !== false && strpos( $course_projection, 'Run after contributor hydration' ) !== false, 'translation discovery leaks operational course or contributor columns' );
assert_lms_arch( strpos( $controller, 'assert_expected_revision' ) !== false, 'optimistic concurrency is not enforced' );
assert_lms_arch( strpos( $controller, "'learner_ready_session_count' => max( 0" ) !== false, 'public language coverage omits the learner-ready session count' );
assert_lms_arch( strpos( $routes, '/publication-requests' ) !== false && strpos( $routes, '/sync-metrics' ) !== false, 'publication/status metrics API is incomplete' );
assert_lms_arch( strpos( $routes, "'include_disabled'" ) !== false && strpos( $controller, "current_user_can( 'manage_options' )" ) !== false && strpos( $controller, 'get_languages( ! $include_disabled )' ) !== false, 'disabled registry languages are exposed by the public language endpoint' );
assert_lms_arch( strpos( $routes, '/translation-assignees' ) !== false && strpos( $controller, 'get_translation_assignees' ) !== false, 'translation assignment UI has no manager-authorized user source' );
assert_lms_arch( strpos( $routes, '/translation-workspace/' ) !== false && strpos( $routes, '/drafts' ) !== false && strpos( $controller, 'get_translation_workspace' ) !== false, 'translation workspace routes are incomplete' );
assert_lms_arch( strpos( $routes, "'maxItems' => 100" ) !== false && strpos( $routes, "'methods' => 'PATCH'" ) !== false, 'bounded atomic translation draft contract is missing' );
assert_lms_arch( strpos( $routes, '/translation-source/' ) !== false && strpos( $routes, "'callback' => [\$controller, 'update_translation_source']" ) !== false && strpos( $controller, 'Only course managers may edit canonical source text.' ) !== false, 'canonical source editing is not exposed through a manager-only REST contract' );
assert_lms_arch( strpos( $routes, '/publication/withdraw' ) !== false && strpos( $routes, "'callback' => [\$controller, 'withdraw_publication']" ) !== false && strpos( $routes, "'expected_revision' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ]" ) !== false, 'published-to-draft withdrawal route is missing its revision guard' );
assert_lms_arch( strpos( $controller, "'approved' === \$status" ) !== false && strpos( $controller, 'can_approve_entity' ) !== false, 'assigned translators can bulk-approve without manager permission' );
assert_lms_arch( strpos( $controller, "assigned_translation_languages'] = \$assigned_languages" ) !== false && strpos( $controller, "\$include_working = \$can_edit || ! empty( \$assigned_languages )" ) !== false, 'assigned translators cannot discover their working language targets' );
assert_lms_arch( strpos( $mcp, 'iarf://lms/translation-guidance' ) !== false && strpos( $mcp, 'iarf_translate_course' ) !== false, 'MCP translation guidance is missing' );

echo "LMS localization/publication contract test passed.\n";
