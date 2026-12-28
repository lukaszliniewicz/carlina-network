<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$installer = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php' );
$migration = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/class-lms-learning-migration-command.php' );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-invitation-service.php' );
$workspace = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php' );
$controller = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php' );
$routes = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/api/routes.php' );
$projection = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-projection-service.php' );
$course = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php' );
$deletion = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-deletion-service.php' );
$access = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php' );

function assert_translation_invite_contract( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Translation invitation/grant contract failed: {$message}\n" );
        exit( 1 );
    }
}

foreach ( [ 'iarf_lms_translation_invites', 'iarf_lms_translation_grants' ] as $table ) {
    assert_translation_invite_contract( strpos( $installer, $table ) !== false, "missing additive {$table} table" );
    assert_translation_invite_contract( strpos( $migration, "'{$table}'" ) !== false, "controlled migration does not inventory {$table}" );
}
assert_translation_invite_contract( strpos( $installer, 'ENGINE=InnoDB' ) !== false, 'invitation/grant tables do not require transactional storage' );
assert_translation_invite_contract( strpos( $installer, 'UNIQUE KEY token_hash (token_hash)' ) !== false, 'token hashes are not unique' );
assert_translation_invite_contract( strpos( $installer, 'UNIQUE KEY invite_grant (invite_id)' ) !== false, 'one invitation can create more than one grant' );
assert_translation_invite_contract( strpos( $installer, 'UNIQUE KEY creator_idempotency (created_by_user_id, idempotency_key_hash)' ) !== false, 'idempotent manager create is not unique per actor' );
assert_translation_invite_contract( strpos( $installer, 'token_hash char(64)' ) !== false && strpos( $installer, 'request_hash char(64)' ) !== false, 'hash-only token/request receipt columns are absent' );
assert_translation_invite_contract( strpos( $installer, 'token varchar' ) === false && strpos( $installer, 'token text' ) === false, 'a raw invitation token is persisted in schema' );
preg_match( "/private const DB_VERSION = '([^']+)'/", $installer, $schema_version );
assert_translation_invite_contract( ! empty( $schema_version[1] ) && version_compare( $schema_version[1], '1.13.7', '>=' ), 'schema version predates invitation DDL' );

assert_translation_invite_contract( strpos( $service, "hash_hmac( 'sha256'" ) !== false && strpos( $service, "wp_salt( 'iarf_lms_translation_invitation' )" ) !== false, 'same-key invitation token replay is not application-secret derived' );
assert_translation_invite_contract( strpos( $service, "'iarf-lms-translation-invite-v1'" ) !== false && strpos( $service, "'course_id' => (int) \$course_id" ) !== false, 'token derivation is not bound to canonical course scope' );
assert_translation_invite_contract( strpos( $service, 'idempotency_key_hash' ) !== false && strpos( $service, 'request_hash' ) !== false && strpos( $service, 'replay_or_conflict' ) !== false, 'create retry does not distinguish same payload replay from changed payload conflict' );
assert_translation_invite_contract( strpos( $service, 'translation_invite_idempotency_conflict' ) !== false && strpos( $service, "'idempotent' => true" ) !== false, 'idempotent invitation retries do not have explicit conflict/replay states' );
assert_translation_invite_contract( strpos( $service, '/^[A-Za-z0-9_.:-]{16,128}$/' ) !== false, 'create does not validate a stable idempotency key' );
assert_translation_invite_contract( strpos( $service, "hash( 'sha256', \$token )" ) !== false && strpos( $service, 'random_bytes( 32 )' ) === false, 'raw token storage or non-deterministic retry semantics remain' );
assert_translation_invite_contract( strpos( $service, 'START TRANSACTION' ) !== false && strpos( $service, 'FOR UPDATE' ) !== false, 'claim/revoke lifecycle is not transaction fenced' );
$revoke_start = strpos( $service, 'public function revoke(' );
$course_lock = strpos( $service, 'SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE', $revoke_start );
$revoke_auth = strpos( $service, 'IARF_LMS_Access_Policy::can_manage_course_id', $course_lock );
$invite_lock = strpos( $service, 'SELECT id,status FROM {$wpdb->prefix}iarf_lms_translation_invites WHERE id = %d AND course_id = %d FOR UPDATE', $revoke_start );
assert_translation_invite_contract( false !== $revoke_start && false !== $course_lock && $course_lock > $revoke_start && false !== $revoke_auth && $revoke_auth > $course_lock && false !== $invite_lock && $invite_lock > $revoke_auth, 'revoke must lock the course and reauthorize before locking the invitation' );
assert_translation_invite_contract( strpos( $service, "'pending' === \$invite['status']" ) !== false && strpos( $service, "'claimed' === \$invite['status']" ) !== false && strpos( $service, "'revoked'" ) !== false && strpos( $service, "'expired'" ) !== false, 'pending/claimed/expired/revoked lifecycle is incomplete' );
assert_translation_invite_contract( strpos( $service, "'translation_invite_claimed'" ) !== false && strpos( $service, 'grant_is_active' ) !== false, 'single-user claim and same-user retry are not enforced' );
assert_translation_invite_contract( strpos( $service, 'translation_invite_scope_removed' ) !== false && substr_count( $service, 'INNER JOIN {$wpdb->prefix}iarf_lms_course_languages' ) >= 3, 'removed target languages do not immediately disable invite-derived translation grants' );
assert_translation_invite_contract( strpos( $service, 'claimed_by_user_id' ) !== false && strpos( $service, 'revoked_at' ) !== false && strpos( $service, 'revoked_by_user_id' ) !== false, 'claim/revocation audit actors or timestamps are absent' );
assert_translation_invite_contract( strpos( $service, 'i.expires_at > UTC_TIMESTAMP()' ) === false && strpos( $service, 'access_until IS NULL OR' ) !== false && strpos( $service, 'access_until > UTC_TIMESTAMP()' ) !== false, 'a claimed grant must end at its access end date, never at the pending-link expiry' );
assert_translation_invite_contract( strpos( $projection, 'i.expires_at>UTC_TIMESTAMP()' ) === false && strpos( $access, 'capabilities_for_user' ) !== false, 'translation access no longer resolves invitation grants through the one access service' );
assert_translation_invite_contract( strpos( $service, "'translation_invite_recipient_required'" ) !== false && strpos( $service, "'translation_invite_access_ended'" ) !== false && strpos( $service, 'recipient_user_id' ) !== false, 'invitations are not bound to a recipient with an access end date' );
assert_translation_invite_contract( strpos( $service, 'source_subtitles_availability' ) !== false && strpos( $service, 'IARF_LMS_Source_Subtitle_Revision_Service::availability' ) !== false, 'source subtitle capability is not gated by the installed scoped Library service' );
assert_translation_invite_contract( strpos( $service, 'g.revoked_at IS NULL' ) !== false && strpos( $service, 'i.revoked_at IS NULL' ) !== false && strpos( $workspace, 'authorization_for_actor' ) !== false, 'revoked source grants must be denied before subtitle drafts can be edited' );
assert_translation_invite_contract( strpos( $service, 'IARF_LMS_Access_Policy::can_manage_course_id' ) !== false && strpos( $service, 'is_target_language' ) !== false, 'create does not recheck manager authority and exact course/language scope' );
assert_translation_invite_contract( strpos( $course, 'IARF_LMS_Translation_Invitation_Service' ) === false, 'invite grants incorrectly authorize broad Course Service binary downloads' );

$translation_source_route = substr( $routes, (int) strpos( $routes, '/translation-source/' ), (int) strpos( $routes, '/courses/(?P<id>\\d+)/translation-invitations' ) - (int) strpos( $routes, '/translation-source/' ) );
$media_track_route = substr( $routes, (int) strpos( $routes, '/courses/(?P<id>\\d+)/media-tracks' ), 700 );
assert_translation_invite_contract( strpos( $translation_source_route, "'permission_callback' => [\$controller, 'check_edit_permission']" ) !== false, 'grant holders can edit canonical translation source text' );
assert_translation_invite_contract( strpos( $media_track_route, "'methods' => 'POST', 'callback' => [\$controller, 'save_media_track'], 'permission_callback' => [\$controller, 'check_edit_permission']" ) !== false, 'grant holders can write broad LMS media tracks' );

assert_translation_invite_contract( strpos( $routes, '/courses/(?P<id>\\d+)/translation-invitations' ) !== false && strpos( $routes, '/translation-invitations/claim' ) !== false, 'manager and claim routes are missing' );
assert_translation_invite_contract( strpos( $routes, "'permission_callback' => [\$controller, 'check_edit_permission']" ) !== false && strpos( $routes, 'function() { return is_user_logged_in(); }' ) !== false, 'route manager/login policy is incomplete' );
assert_translation_invite_contract( strpos( $controller, "\$request->get_header( 'Idempotency-Key' )" ) !== false, 'manager create does not consume the idempotency key header' );
assert_translation_invite_contract( strpos( $controller, 'claim_translation_invitation' ) !== false && strpos( $controller, 'is_user_logged_in()' ) !== false, 'claim does not recheck authenticated actor' );
assert_translation_invite_contract( strpos( $access, 'CAPABILITY_TARGET_TRANSLATION' ) !== false && strpos( $access, 'capabilities_for_user' ) !== false, 'grant-backed target-draft authorization is not exact-scope checked through the access service' );
assert_translation_invite_contract( strpos( $projection, 'translation_grant_capabilities' ) !== false && strpos( $service, 'granted_languages_for_user' ) !== false, 'claimed translator workspace projection lacks grant capability flags' );
assert_translation_invite_contract( strpos( $controller, "'recipient_user_id'" ) !== false && strpos( $routes, "'recipient_user_id' => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ]" ) !== false, 'new invitations do not require a named recipient at the route' );
assert_translation_invite_contract( strpos( $deletion, "'iarf_lms_translation_grants'" ) !== false && strpos( $deletion, "'iarf_lms_translation_invites'" ) !== false, 'course deletion can leave invite/grant authorization records behind' );

echo "Translation invitation/grant contract passed.\n";
