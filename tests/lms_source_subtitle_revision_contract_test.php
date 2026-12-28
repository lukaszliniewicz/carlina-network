<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$installer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );
$migration = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-learning-migration-command.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-loader.php' );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-source-subtitle-revision-service.php' );
$invites = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-invitation-service.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$routes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$projection = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$publication = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php' );
$media_writer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-media-variant-writer.php' );
$course = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a fixed local PHP source file in this standalone CLI contract.
$course_deletion = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-deletion-service.php' );

function assert_source_subtitle_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Source subtitle revision contract failed: {$message}\n" );
        exit( 1 );
    }
}

preg_match( "/private const DB_VERSION = '([^']+)'/", $installer, $schema_version );
assert_source_subtitle_contract( ! empty( $schema_version[1] ) && version_compare( $schema_version[1], '1.13.7', '>=' ), 'additive source subtitle schema is not release-versioned' );
assert_source_subtitle_contract( strpos( $installer, 'iarf_lms_source_subtitle_revisions' ) !== false && strpos( $migration, "'iarf_lms_source_subtitle_revisions'" ) !== false, 'durable source subtitle hand-off table is absent from controlled migration inventory' );
assert_source_subtitle_contract( strpos( $installer, 'UNIQUE KEY actor_idempotency (actor_user_id, idempotency_key_hash)' ) !== false && strpos( $installer, 'ENGINE=InnoDB' ) !== false, 'source subtitle replay journal is not transactional and idempotent' );
assert_source_subtitle_contract( strpos( $installer, 'source_hash char(64)' ) !== false && strpos( $installer, 'KEY source_fence' ) !== false, 'exact Network source hash/version fence is missing' );
assert_source_subtitle_contract( strpos( $loader, 'class-source-subtitle-revision-service.php' ) !== false, 'source subtitle revision service is not loaded' );

assert_source_subtitle_contract( strpos( $service, "MIN_LIBRARY_VERSION = '1.7.17'" ) !== false && strpos( $service, 'free_library_lms_subtitle_revisions' ) !== false, 'Library code/schema readiness is not fail-closed' );
assert_source_subtitle_contract( strpos( $invites, 'source_subtitles_availability' ) !== false && strpos( $invites, 'active_grant_for_capability' ) !== false, 'invitation capability is not gated or grant-auditable' );
assert_source_subtitle_contract( strpos( $service, 'CAPABILITY_SOURCE_SUBTITLES' ) !== false && strpos( $service, 'active_grant_for_capability' ) !== false, 'write authorization is not exact grant/capability scoped' );
assert_source_subtitle_contract( strpos( $service, 'source_subtitle_grant_required' ) !== false && strpos( $service, 'revoked_at IS NULL' ) === false, 'source subtitle authorization does not delegate active grant lifecycle checks' );
assert_source_subtitle_contract(
	false !== strpos( $service, 'class-course-lifecycle-transaction.php' )
	&& false !== strpos( $service, "\$transaction->start( 'prepare_source_subtitle' )" )
	&& false !== strpos( $service, "\$transaction->start( 'finalize_source_subtitle' )" )
	&& false !== strpos( $service, "\$transaction->start( 'recover_source_subtitle' )" )
	&& false === strpos( $service, "\$wpdb->query( 'START TRANSACTION' )" ),
	'source subtitle operations do not delegate entry to the checked transaction owner'
);
assert_source_subtitle_contract( strpos( $service, "readiness_status = 'processing'" ) !== false && strpos( $service, "readiness_status = 'ready'" ) !== false && strpos( $service, "'state' => 'prepared'" ) !== false, 'cross-plugin prepared/reconciliation fence is absent' );
assert_source_subtitle_contract( strpos( $service, 'replace_lms_source_subtitle_revision' ) !== false && strpos( $service, 'library_revision_key' ) !== false && strpos( $service, 'source_subtitle_idempotency_conflict' ) !== false, 'Library retry hand-off is not deterministic and conflict-safe' );
assert_source_subtitle_contract( strpos( $service, 'library_receipt_for_revision_key' ) !== false && strpos( $service, 'free_library_lms_subtitle_revisions' ) !== false && strpos( $service, 'source_subtitle_reconciliation_pending' ) !== false, 'ambiguous Library outcomes are not receipt-reconciled and fail-closed for same-key resume' );
assert_source_subtitle_contract( strpos( $service, 'is_definitive_library_error' ) !== false && strpos( $service, 'recover_definitive_library_failure' ) !== false && strpos( $service, "\$failure_code, 'failed'" ) !== false, 'definitive Library rejection does not atomically restore the source and close the journal' );
assert_source_subtitle_contract( strpos( $service, 'recover_pre_library_abort' ) !== false && strpos( $service, "'authorization_' . \$authorization->get_error_code()" ) !== false && strpos( $service, "'grant_changed', 'cancelled'" ) !== false && 1 === preg_match( "/'state'\\s*=>\\s*\\\$terminal_state/", $service ), 'post-prepare authorization or grant changes can strand a processing source instead of cancelling it with the exact CAS' );
assert_source_subtitle_contract( strpos( $service, "library_version_id=%d AND source_hash=%s AND readiness_status='processing'" ) !== false && strpos( $service, "SET updated_at = UTC_TIMESTAMP(), readiness_status='ready', source_hash=%s" ) !== false, 'definitive failure recovery is missing the exact source CAS fence' );
assert_source_subtitle_contract( strpos( $service, 'backfill_unbound_target_subtitles_stale' ) !== false && strpos( $service, "AND (source_hash='' OR CHAR_LENGTH(source_hash)<>64)" ) !== false, 'legacy unbound target subtitles are not fenced stale before source revisions' );
assert_source_subtitle_contract( strpos( $service, 'mark_bound_target_subtitles_stale' ) !== false && strpos( $service, "SET updated_at = UTC_TIMESTAMP(), is_stale=1" ) !== false, 'old source cue bindings do not stale target drafts/localizations' );
assert_source_subtitle_contract(
	false !== strpos( $service, '$this->assert_source_subtitle_entity( $audit )' )
	&& false === strpos( $service, 'project_legacy_source_subtitle' )
	&& false === strpos( $service, 'subtitle_version_id' )
	&& false !== strpos( $service, 'SELECT id,course_id,entity_type,entity_id FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE id=%d AND course_id=%d FOR UPDATE' )
	&& false !== strpos( $service, 'SELECT id,course_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE id=%d AND course_id=%d FOR UPDATE' ),
	'source subtitle finalization does not retain locked entity reproof while retiring flat subtitle fields'
);
assert_source_subtitle_contract( strpos( $service, "'provider' =>" ) === false && strpos( $service, "'provider_ref' =>" ) === false && strpos( $service, "'source_url' =>" ) === false, 'source subtitle response leaks provider/storage fields' );

assert_source_subtitle_contract( strpos( $routes, '/source-subtitle-revision' ) !== false && strpos( $routes, 'check_source_subtitle_revision_permission' ) !== false, 'narrow multipart revision route is missing an exact permission callback' );
assert_source_subtitle_contract( strpos( $controller, 'source_subtitle_request_shape_error' ) !== false && strpos( $controller, "'subtitle_file'" ) !== false, 'controller does not reject generic-media request shapes' );
assert_source_subtitle_contract( strpos( $controller, 'replace_source_subtitle_revision' ) !== false && strpos( $controller, "get_header( 'Idempotency-Key' )" ) !== false, 'revision handler does not pass a stable retry key to the fence' );
assert_source_subtitle_contract( strpos( $projection, 'source_subtitle_revisions' ) !== false && strpos( $projection, 'source_subtitle_invites_available' ) !== false, 'workspace projection lacks redacted source subtitle fences/capability' );
assert_source_subtitle_contract( strpos( $media_writer, 'canonical_source_subtitle_hash' ) !== false && strpos( $media_writer, "'subtitle' === \$role && \$this->localization_workflow->is_course_target_language" ) !== false && strpos( $media_writer, "\$data['source_hash'] = \$canonical_source_hash" ) !== false, 'target subtitle save does not derive and persist the canonical cue hash server-side' );
assert_source_subtitle_contract( strpos( $media_writer, 'v.is_primary=1' ) === false && strpos( $service, "empty( \$row['is_primary'] )" ) === false, 'LMS-owned staged source subtitles are incorrectly required to be Library-item primary versions' );
assert_source_subtitle_contract( strpos( $publication, 'validate_source_subtitle_bindings' ) !== false && strpos( $publication, 'stale_target_subtitle_candidate' ) !== false && strpos( $publication, 'unbound_target_subtitle_candidate' ) !== false, 'publication accepts target subtitle candidates with missing or superseded cue bindings' );
assert_source_subtitle_contract(
	false !== strpos( $course, 'class-course-deletion-service.php' )
	&& false !== strpos( $course, 'return ( new IARF_LMS_Course_Deletion_Service() )->delete( $id );' ),
	'course deletion does not load and delegate to its checked owner'
);
assert_source_subtitle_contract(
	false !== strpos( $course_deletion, "'iarf_lms_source_subtitle_revisions'" )
	&& false !== strpos( $course_deletion, '$this->delete_row( $wpdb->prefix . $suffix' )
	&& false !== strpos( $course_deletion, '$this->required_delete_result( $result );' ),
	'course deletion can leave source subtitle revision journal records behind'
);

echo "Source subtitle revision contract passed.\n";
