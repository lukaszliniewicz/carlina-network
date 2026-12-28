<?php
/**
 * Current read authority for prepared source-subtitle revisions.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owns only current prepared-revision authority and its retained row locks. */
final class IARF_LMS_Source_Subtitle_Revision_Authority {
	/**
	 * Prove current prepared source, revision and saved principal authority.
	 *
	 * Locking reads do not start or complete a transaction. A caller-owned unit
	 * retains these locks through its Library write; metadata/primary flags
	 * never grant mutation authority.
	 *
	 * @param mixed $prepared_revision_id Exact Network journal identity.
	 * @param mixed $revision_key Cross-plugin idempotency identity.
	 * @param mixed $actor_user_id Explicit WordPress principal.
	 * @return array<string,mixed> Finite authority without provider/storage identities.
	 */
	public static function authorize( $prepared_revision_id, $revision_key, $actor_user_id ) {
		$id     = absint( $prepared_revision_id );
		$result = static function ( string $decision, string $reason, ?array $identity = null ) use ( $id ): array {
			return array(
				'decision'             => $decision,
				'reason'               => $reason,
				'prepared_revision_id' => $id,
				'identity'             => $identity,
				'contract_version'     => 1,
			);
		};
		try {
			$actor = absint( $actor_user_id );
			if ( $id < 1 || $actor < 1 || get_current_user_id() !== $actor || ! is_string( $revision_key )
				|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9:_-]{15,190}$/D', $revision_key ) ) {
				return $result( 'deny', 'invalid_request' );
			}
			$database = $GLOBALS['wpdb'] ?? null;
			if ( ! is_object( $database ) || ! is_object( $database->dbh ?? null ) ) {
				return $result( 'unavailable', 'source_revision_lookup_failed' );
			}
			$driver   = $database->dbh;
			$prefix   = $database->prefix;
			$current  = static fn(): bool => ( $GLOBALS['wpdb'] ?? null ) === $database && $database->dbh === $driver
				&& $database->prefix === $prefix && get_current_user_id() === $actor;
			$read     = static function ( string $sql ) use ( $database, $current ): array {
				if ( ! $current() ) {
					throw new RuntimeException( 'source_revision_context_changed' );
				}
				$previous = $database->suppress_errors( true );
				try {
					if ( ! $current() ) {
						throw new RuntimeException( 'source_revision_context_changed' );
					}
					$database->last_error = '';
                    // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only prepared bounded current reads enter this private operation; captured diagnostics precede any callback.
					$rows  = $database->get_results( $sql, ARRAY_A );
					$error = $database->last_error;
					if ( ! $current() || '' !== $error || ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > 16 ) {
						throw new RuntimeException( 'source_revision_lookup_failed' );
					}
					foreach ( $rows as $row ) {
						if ( ! is_array( $row ) || array_is_list( $row ) ) {
							throw new RuntimeException( 'source_revision_lookup_failed' );
						}
						foreach ( $row as $name => $value ) {
							if ( ! is_string( $name ) || ( ! is_string( $value ) && null !== $value ) ) {
								throw new RuntimeException( 'source_revision_lookup_failed' );
							}
						}
					}
					return $rows;
				} finally {
					$database->suppress_errors( $previous );
					if ( ! $current() ) {
						throw new RuntimeException( 'source_revision_context_changed' );
					}
				}
			};
			$integer  = static function ( mixed $value ): ?int {
				if ( ! is_string( $value ) || 1 !== preg_match( '/^(0|[1-9][0-9]*)$/D', $value ) ) {
					return null;
				}
				$native = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
				return is_int( $native ) ? $native : null;
			};
			$suffixes = array( 'iarf_lms_source_subtitle_revisions', 'iarf_lms_course_staff', 'iarf_lms_courses', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_course_languages', 'iarf_lms_translation_grants', 'iarf_lms_translation_invites', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_content_languages' );
			$tables   = array_map( static fn( string $suffix ): string => $prefix . $suffix, $suffixes );
			sort( $tables, SORT_STRING );
			$placeholders = implode( ',', array_fill( 0, count( $tables ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The only interpolation is generated placeholders; every selected table name is bound.
			$engines = $read( $database->prepare( "SELECT TABLE_NAME AS table_name,ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($placeholders) ORDER BY BINARY TABLE_NAME LIMIT 12", $tables ) );
			if ( array_column( $engines, 'table_name' ) !== $tables || array_filter( $engines, static fn( array $row ): bool => 'InnoDB' !== ( $row['engine'] ?? null ) ) ) {
				return $result( 'unavailable', 'schema_unready' );
			}
			$audits = $read( $database->prepare( 'SELECT * FROM %i WHERE id=%d LIMIT 2 FOR UPDATE', $prefix . 'iarf_lms_source_subtitle_revisions', $id ) );
			if ( empty( $audits ) ) {
				return $result( 'deny', 'revision_not_found' );
			}
			if ( 1 !== count( $audits ) ) {
				return $result( 'unavailable', 'source_revision_lookup_failed' );
			}
			$audit = $audits[0];
			if ( $integer( $audit['id'] ?? null ) !== $id ) {
				return $result( 'unavailable', 'source_revision_lookup_failed' );
			}
			if ( $integer( $audit['actor_user_id'] ?? null ) !== $actor ) {
				return $result( 'deny', 'actor_mismatch' );
			}
			if ( ! is_string( $audit['library_revision_key'] ?? null ) || ! hash_equals( $audit['library_revision_key'], $revision_key ) ) {
				return $result( 'deny', 'context_changed' );
			}
			if ( 'prepared' !== ( $audit['state'] ?? null ) ) {
				return $result( 'deny', 'revision_not_prepared' );
			}
			$identity = array();
			foreach ( array( 'course_id', 'track_id', 'media_source_id', 'library_item_id', 'predecessor_version_id', 'expected_content_revision' ) as $field ) {
				$value = $integer( $audit[ $field ] ?? null );
				if ( null === $value || ( 'library_item_id' !== $field && $value < 1 ) ) {
					return $result( 'unavailable', 'source_revision_lookup_failed' );
				}
				$identity[ $field ] = $value;
			}
			foreach ( array( 'source_language_code', 'target_language_code', 'timeline_group', 'expected_source_hash' ) as $field ) {
				$value = $audit[ $field ] ?? null;
				if ( ! is_string( $value ) || '' === $value ) {
					return $result( 'unavailable', 'source_revision_lookup_failed' );
				}
				$identity[ $field ] = $value;
			}
			if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $identity['expected_source_hash'] )
				|| sanitize_key( $identity['timeline_group'] ) !== $identity['timeline_group'] || strlen( $identity['timeline_group'] ) > 64 ) {
				return $result( 'unavailable', 'source_revision_lookup_failed' );
			}
			foreach ( array( 'source_language_code', 'target_language_code' ) as $field ) {
				if ( IARF_LMS_Localization_Service::normalize_language( $identity[ $field ] ) !== $identity[ $field ] ) {
					return $result( 'unavailable', 'source_revision_lookup_failed' );
				}
			}
			$courses = $read( $database->prepare( 'SELECT * FROM %i WHERE id=%d LIMIT 2 FOR UPDATE', $prefix . 'iarf_lms_courses', $identity['course_id'] ) );
			if ( 1 !== count( $courses ) || $integer( $courses[0]['id'] ?? null ) !== $identity['course_id']
				|| $integer( $courses[0]['content_revision'] ?? null ) !== $identity['expected_content_revision']
				|| ( $courses[0]['source_language'] ?? null ) !== $identity['source_language_code'] ) {
				return $result( 'deny', 'context_changed' );
			}
			$sources = $read(
				$database->prepare(
					'SELECT t.id AS track_id,t.course_id,t.entity_type,t.entity_id,t.role,t.language_code,t.timeline_group,t.readiness_status AS track_status,s.id AS source_id,s.library_version_id,s.is_default,s.readiness_status AS source_status,s.source_hash FROM %i t INNER JOIN %i s ON s.track_id=t.id WHERE t.id=%d AND s.id=%d LIMIT 2 FOR UPDATE',
					$prefix . 'iarf_lms_media_tracks',
					$prefix . 'iarf_lms_media_sources',
					$identity['track_id'],
					$identity['media_source_id']
				)
			);
			if ( 1 !== count( $sources ) ) {
				return $result( 'deny', 'context_changed' );
			}
			$source = $sources[0];
			if ( $integer( $source['track_id'] ?? null ) !== $identity['track_id'] || $integer( $source['source_id'] ?? null ) !== $identity['media_source_id']
				|| $integer( $source['course_id'] ?? null ) !== $identity['course_id']
				|| $integer( $source['library_version_id'] ?? null ) !== $identity['predecessor_version_id']
				|| $integer( $source['is_default'] ?? null ) !== 1 || ( $source['role'] ?? null ) !== 'subtitle'
				|| ( $source['track_status'] ?? null ) !== 'ready' || ( $source['source_status'] ?? null ) !== 'processing'
				|| ( $source['source_hash'] ?? null ) !== $identity['expected_source_hash']
				|| ( $source['language_code'] ?? null ) !== $identity['source_language_code']
				|| ( $source['timeline_group'] ?? null ) !== $identity['timeline_group'] ) {
				return $result( 'deny', 'context_changed' );
			}
			$entity_type = $source['entity_type'] ?? null;
			$entity_id   = $integer( $source['entity_id'] ?? null );
			if ( ! in_array( $entity_type, array( 'course', 'syllabus', 'attachment' ), true ) || null === $entity_id || $entity_id < 1 ) {
				return $result( 'deny', 'context_changed' );
			}
			if ( 'course' === $entity_type ) {
				if ( $entity_id !== $identity['course_id'] ) {
					return $result( 'deny', 'context_changed' );
				}
			} else {
				$table    = $prefix . ( 'syllabus' === $entity_type ? 'iarf_lms_syllabus' : 'iarf_lms_attachments' );
				$entities = $read( $database->prepare( 'SELECT id,course_id FROM %i WHERE id=%d AND course_id=%d LIMIT 2 FOR UPDATE', $table, $entity_id, $identity['course_id'] ) );
				if ( 1 !== count( $entities ) || $integer( $entities[0]['id'] ?? null ) !== $entity_id || $integer( $entities[0]['course_id'] ?? null ) !== $identity['course_id'] ) {
					return $result( 'deny', 'context_changed' );
				}
			}
			$grant_id  = $integer( $audit['grant_id'] ?? null );
			$invite_id = $integer( $audit['invite_id'] ?? null );
			if ( null === $grant_id || null === $invite_id ) {
				return $result( 'unavailable', 'source_revision_lookup_failed' );
			}
			if ( 0 === $grant_id ) {
				$database->last_error = '';
				$manager              = IARF_LMS_Access_Policy::can_manage( (object) $courses[0], $actor, true );
				$error                = get_object_vars( $database )['last_error'] ?? null;
				if ( ! $current() || '' !== $error ) {
					return $result( 'unavailable', 'authorization_failed' );
				}
				if ( true !== $manager || 0 !== $invite_id ) {
					return $result( 'deny', 'policy_denied' );
				}
			}
			if ( $grant_id > 0 || $identity['target_language_code'] !== $identity['source_language_code'] ) {
				$languages = $read(
					$database->prepare(
						'SELECT cl.course_id,cl.language_code FROM %i cl INNER JOIN %i registry ON registry.language_code=cl.language_code AND registry.enabled=1 WHERE cl.course_id=%d AND cl.language_code=%s LIMIT 2 FOR UPDATE',
						$prefix . 'iarf_lms_course_languages',
						$prefix . 'iarf_content_languages',
						$identity['course_id'],
						$identity['target_language_code']
					)
				);
				if ( 1 !== count( $languages ) || 'und' === $identity['target_language_code']
					|| $integer( $languages[0]['course_id'] ?? null ) !== $identity['course_id'] || ( $languages[0]['language_code'] ?? null ) !== $identity['target_language_code'] ) {
					return $result( 'deny', 'policy_denied' );
				}
			}
			if ( $grant_id > 0 ) {
				if ( $invite_id < 1 ) {
					return $result( 'deny', 'policy_denied' );
				}
				// Claimed invitations end at access_until once that column
				// exists; before the translation-access step there is no end date to honour.
				$access_columns = $read( $database->prepare( "SELECT COLUMN_NAME AS column_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='access_until'", $prefix . 'iarf_lms_translation_invites' ) );
				$has_access_until = [] !== $access_columns;
				$invite_columns = 'id,course_id,language_code,status,claimed_by_user_id,revoked_at' . ( $has_access_until ? ',access_until' : '' );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $invite_columns is one of two fixed literals chosen above.
				$invites = $read( $database->prepare( "SELECT {$invite_columns} FROM %i WHERE id=%d LIMIT 2 FOR UPDATE", $prefix . 'iarf_lms_translation_invites', $invite_id ) );
				$grants  = $read( $database->prepare( 'SELECT id,invite_id,course_id,language_code,user_id,capabilities_json,revoked_at FROM %i WHERE id=%d LIMIT 2 FOR UPDATE', $prefix . 'iarf_lms_translation_grants', $grant_id ) );
				if ( 1 !== count( $invites ) || 1 !== count( $grants ) ) {
					return $result( 'deny', 'policy_denied' );
				}
				$invite = $invites[0];
				$grant  = $grants[0];
				if ( $integer( $invite['id'] ?? null ) !== $invite_id || $integer( $grant['id'] ?? null ) !== $grant_id
					|| $integer( $invite['course_id'] ?? null ) !== $identity['course_id'] || $integer( $grant['course_id'] ?? null ) !== $identity['course_id']
					|| $integer( $grant['invite_id'] ?? null ) !== $invite_id || $integer( $grant['user_id'] ?? null ) !== $actor
					|| $integer( $invite['claimed_by_user_id'] ?? null ) !== $actor || ( $invite['status'] ?? null ) !== 'claimed'
					|| ( $invite['language_code'] ?? null ) !== $identity['target_language_code'] || ( $grant['language_code'] ?? null ) !== $identity['target_language_code']
					|| ! array_key_exists( 'revoked_at', $invite ) || null !== $invite['revoked_at'] || ! array_key_exists( 'revoked_at', $grant ) || null !== $grant['revoked_at']
					|| ( $has_access_until && array_key_exists( 'access_until', $invite ) && null !== $invite['access_until'] && (string) $invite['access_until'] <= gmdate( 'Y-m-d H:i:s' ) )
					|| ! in_array( IARF_LMS_Translation_Invitation_Service::CAPABILITY_SOURCE_SUBTITLES, IARF_LMS_Translation_Invitation_Service::normalize_capabilities( json_decode( $grant['capabilities_json'] ?? '', true ) ), true ) ) {
					return $result( 'deny', 'policy_denied' );
				}
			}
			if ( ! $current() ) {
				return $result( 'unavailable', 'authorization_failed' );
			}
			$identity['entity_type'] = $entity_type;
			$identity['entity_id']   = $entity_id;
			return $result( 'allow', 'prepared_source_authorized', $identity );
		} catch ( Throwable $error ) {
			return $result( 'unavailable', 'source_revision_lookup_failed' );
		}
	}
}
