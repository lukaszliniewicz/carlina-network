<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LMS-owned, read-only authority boundary for mutable Library media.
 *
 * This is deliberately separate from IARF_LMS_Library_Gateway: published
 * projection access and mutable authoring have different authority and
 * lifecycle rules.  The Library owns bytes and version rows; this class never
 * writes, exposes course records, provider references, URLs, or SQL errors.
 */
final class IARF_LMS_Library_Authoring_Gateway {
	public const CONTRACT_VERSION = 1;

	/** @var array<string,mixed>|null */
	private static $readiness_cache = null;

	private const OPERATIONS = array(
		'lms_item_create',
		'lms_item_group_hardening_bypass',
		'lms_staged_media_claim',
		'lms_localization_publish',
	);

	public static function contract_version() {
		return self::CONTRACT_VERSION;
	}

	/** Read-only, request-cached LMS authoring readiness. */
	public static function readiness() {
		if ( null !== self::$readiness_cache ) {
			return self::$readiness_cache;
		}

		$installed = '';
		$required  = '';
		try {
			$dependency = self::dependency_status();
			if ( ! $dependency['ready'] ) {
				return self::$readiness_cache = self::readiness_result( false, 'incompatible', $dependency['reason'], $installed, $required );
			}

			$required = (string) IARF_LMS_DB_Installer::db_version();
			if ( '' === $required || ! function_exists( 'get_option' ) ) {
				return self::$readiness_cache = self::readiness_result( false, 'degraded', 'runtime_unavailable', $installed, $required );
			}
			$installed = (string) get_option( 'iarf_lms_db_version', '0' );
			if ( ! version_compare( $installed, $required, '>=' ) ) {
				return self::$readiness_cache = self::readiness_result( false, 'schema_unready', 'db_version_behind', $installed, $required );
			}

			foreach ( array( 'iarf_lms_localization_migration_pending', 'iarf_lms_state_migration_pending', 'iarf_lms_learning_migration_pending' ) as $option ) {
				if ( self::option_is_pending( get_option( $option, '1' ) ) ) {
					return self::$readiness_cache = self::readiness_result( false, 'migration_pending', 'migration_pending', $installed, $required );
				}
			}

			$schema = self::schema_ready();
			if ( null === $schema ) {
				return self::$readiness_cache = self::readiness_result( false, 'degraded', 'database_unavailable', $installed, $required );
			}
			if ( ! $schema ) {
				return self::$readiness_cache = self::readiness_result( false, 'schema_unready', 'schema_missing', $installed, $required );
			}
			return self::$readiness_cache = self::readiness_result( true, 'ready', 'ready', $installed, $required );
		} catch ( Throwable $error ) {
			return self::$readiness_cache = self::readiness_result( false, 'degraded', 'readiness_failed', $installed, $required );
		}
	}

	/**
	 * Reprove one prepared source-subtitle operation; other v1 operations are unchanged.
	 *
	 * @param mixed $prepared_revision_id Exact Network journal identity.
	 * @param mixed $revision_key Cross-plugin idempotency identity.
	 * @param mixed $user_id Explicit positive WordPress principal.
	 * @return array<string,mixed> Finite operation authority, never provider/storage identities.
	 */
	public static function authorize_source_subtitle_revision( $prepared_revision_id, $revision_key, $user_id = null ) {
		$id     = self::media_positive_id( $prepared_revision_id );
		$result = static function ( string $decision, string $reason ) use ( $id ): array {
			return array(
				'decision'             => $decision,
				'reason'               => $reason,
				'prepared_revision_id' => $id,
				'identity'             => null,
				'contract_version'     => 1,
			);
		};
		try {
			$actor = self::media_user_id( $user_id );
			if ( $id < 1 || $actor < 1 || get_current_user_id() !== $actor || ! is_string( $revision_key )
				|| 1 !== preg_match( '/^[A-Za-z0-9][A-Za-z0-9:_-]{15,190}$/D', $revision_key ) ) {
				return $result( 'deny', 'invalid_request' );
			}
			$ready = self::readiness();
			if ( get_current_user_id() !== $actor ) {
				return $result( 'unavailable', 'authorization_failed' );
			}
			if ( empty( $ready['ready'] ) ) {
				$status = $ready['status'] ?? 'degraded';
				return $result( 'unavailable', in_array( $status, array( 'incompatible', 'schema_unready', 'migration_pending', 'degraded' ), true ) ? $status : 'degraded' );
			}
			if ( ! class_exists( 'IARF_LMS_Source_Subtitle_Revision_Service', false ) ) {
				return $result( 'unavailable', 'source_revision_unavailable' );
			}
			$response = ( new IARF_LMS_Source_Subtitle_Revision_Service() )->authorize_prepared_revision( $id, $revision_key, $actor );
			return get_current_user_id() === $actor ? $response : $result( 'unavailable', 'authorization_failed' );
		} catch ( Throwable $error ) {
			return $result( 'unavailable', 'source_revision_lookup_failed' );
		}
	}

	/** Authorize an exact owned attachment before Library creates its staging copy. */
	public static function authorize_resource_copy( $course_id, $resource_id, $user_id = null ) {
		$course_id = self::media_positive_id( $course_id );
		$resource_id = self::media_positive_id( $resource_id );
		$user_id = self::media_user_id( $user_id );
		$result = static function( string $decision, string $reason ) use ( $course_id, $resource_id ): array {
			return array( 'decision' => $decision, 'reason' => $reason, 'course_id' => $course_id, 'resource_id' => $resource_id, 'contract_version' => self::CONTRACT_VERSION );
		};
		try {
			if ( $course_id < 1 || $resource_id < 1 || $user_id < 1 || ! function_exists( 'get_current_user_id' ) || get_current_user_id() !== $user_id ) return $result( 'deny', 'invalid_request' );
			$ready = self::readiness();
			if ( empty( $ready['ready'] ) ) {
				$status = $ready['status'] ?? 'degraded';
				return $result( 'unavailable', in_array( $status, array( 'incompatible', 'schema_unready', 'migration_pending', 'degraded' ), true ) ? $status : 'degraded' );
			}
			global $wpdb;
			$database = $wpdb;
			if ( ! is_object( $database ) ) return $result( 'unavailable', 'resource_lookup_failed' );
			$database->last_error = '';
			$course = IARF_LMS_Access_Policy::course( $course_id );
			if ( self::copy_database_failed( $database ) ) return $result( 'unavailable', 'resource_lookup_failed' );
			if ( ! self::copy_driver_is_current( $database ) || ! self::copy_actor_is_current( $user_id ) ) return $result( 'unavailable', 'authorization_failed' );
			if ( ! is_object( $course ) || (int) ( $course->id ?? 0 ) !== $course_id ) return $result( 'deny', 'course_not_found' );
			$managed = IARF_LMS_Access_Policy::can_manage( $course, $user_id );
			if ( self::copy_database_failed( $database ) || ! self::copy_driver_is_current( $database ) || ! self::copy_actor_is_current( $user_id ) ) return $result( 'unavailable', 'authorization_failed' );
			if ( ! $managed ) return $result( 'deny', 'manager_required' );
			$database->last_error = '';
			$row = $database->get_row( $database->prepare( 'SELECT id,course_id,library_sync_mode,library_item_id FROM %i WHERE id=%d AND course_id=%d', $database->prefix . 'iarf_lms_attachments', $resource_id, $course_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read only the exact copy target relationship.
			if ( self::copy_database_failed( $database ) ) return $result( 'unavailable', 'resource_lookup_failed' );
			if ( ! self::copy_driver_is_current( $database ) || ! self::copy_actor_is_current( $user_id ) ) return $result( 'unavailable', 'authorization_failed' );
			if ( null === $row ) return $result( 'deny', 'resource_not_found' );
			if ( ! is_object( $row ) || self::media_positive_id( $row->id ?? null ) !== $resource_id || self::media_positive_id( $row->course_id ?? null ) !== $course_id ) return $result( 'unavailable', 'resource_lookup_failed' );
			if ( 'owned' !== ( $row->library_sync_mode ?? null ) || ! in_array( $row->library_item_id ?? null, array( 0, '0' ), true ) ) return $result( 'deny', 'resource_not_owned' );
			return $result( 'allow', 'manager_allowed' );
		} catch ( Throwable $error ) {
			return $result( 'unavailable', 'authorization_failed' );
		}
	}

	/**
	 * Require generic working access and the copied version's exact surviving
	 * owned resource. The selected policy actor may be explicit while WordPress
	 * remains anonymous; the captured ambient actor is still checked for drift.
	 */
	public static function authorize_resource_copy_read( $course_id, $resource_id, $library_version_id, $user_id = null ) {
		$course_id = self::media_positive_id( $course_id );
		$resource_id = self::media_positive_id( $resource_id );
		$version_id = self::media_positive_id( $library_version_id );
		$result = static function( string $decision, string $reason ) use ( $course_id, $resource_id, $version_id ): array {
			return array( 'decision' => $decision, 'reason' => $reason, 'course_id' => $course_id, 'resource_id' => $resource_id, 'library_version_id' => $version_id, 'contract_version' => self::CONTRACT_VERSION );
		};
		try {
			$current_user_available = function_exists( 'get_current_user_id' );
			$ambient_user_id = $current_user_available ? get_current_user_id() : null;
			$user_id = self::media_user_id( null === $user_id ? $ambient_user_id : $user_id );
			if ( ! $current_user_available || ! is_int( $ambient_user_id ) || false === filter_var( $ambient_user_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) ) ) return $result( 'deny', 'invalid_request' );
			if ( $course_id < 1 || $resource_id < 1 || $version_id < 1 || $user_id < 1 || ( $ambient_user_id > 0 && $ambient_user_id !== $user_id ) ) return $result( 'deny', 'invalid_request' );
			$database = $GLOBALS['wpdb'] ?? null;
			if ( ! is_object( $database ) ) return $result( 'unavailable', 'resource_lookup_failed' );
			$database->last_error = '';
			$working = self::authorize_working_media_read( $course_id, $version_id, $user_id );
			if ( ! self::copy_driver_is_current( $database ) || ! self::copy_actor_is_current( $ambient_user_id ) ) return $result( 'unavailable', 'authorization_failed' );
			if ( self::copy_database_failed( $database ) ) return $result( 'unavailable', 'working_source_lookup_failed' );
			$reasons = array(
				'allow' => array( 'manager_allowed', 'translator_assigned' ),
				'deny' => array( 'invalid_request', 'course_not_found', 'translator_not_assigned', 'working_source_not_found', 'working_source_unready' ),
				'unavailable' => array( 'incompatible', 'schema_unready', 'migration_pending', 'degraded', 'authorization_failed', 'working_source_lookup_failed' ),
			);
			if ( ! is_array( $working ) || $course_id !== ( $working['course_id'] ?? null ) || $version_id !== ( $working['library_version_id'] ?? null ) || self::CONTRACT_VERSION !== ( $working['contract_version'] ?? null ) || ! in_array( $working['reason'] ?? null, $reasons[ $working['decision'] ?? '' ] ?? array(), true ) ) return $result( 'unavailable', 'authorization_failed' );
			if ( 'allow' !== $working['decision'] ) return $result( $working['decision'], $working['reason'] );
			$database->last_error = '';
			$row = $database->get_row( $database->prepare(
				"SELECT a.id AS resource_id,a.course_id,a.library_sync_mode,t.id AS track_id,t.course_id AS track_course_id,t.entity_type,t.entity_id,t.role,t.readiness_status AS track_status,s.id AS source_id,s.library_version_id,s.readiness_status AS source_status
				FROM %i a INNER JOIN %i t ON t.entity_id=a.id AND t.course_id=a.course_id AND t.entity_type=%s
				INNER JOIN %i s ON s.track_id=t.id
				WHERE a.course_id=%d AND a.id=%d AND s.library_version_id=%d AND t.role=%s
				ORDER BY CASE WHEN t.readiness_status='ready' AND s.readiness_status='ready' THEN 0 ELSE 1 END ASC,t.id ASC,s.id ASC LIMIT 1",
				$database->prefix . 'iarf_lms_attachments', $database->prefix . 'iarf_lms_media_tracks', 'attachment', $database->prefix . 'iarf_lms_media_sources', $course_id, $resource_id, $version_id, 'main'
			) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fresh exact copied-resource membership must include the surviving owned attachment.
			if ( self::copy_database_failed( $database ) ) return $result( 'unavailable', 'resource_lookup_failed' );
			if ( ! self::copy_driver_is_current( $database ) || ! self::copy_actor_is_current( $ambient_user_id ) ) return $result( 'unavailable', 'authorization_failed' );
			if ( null === $row ) return $result( 'deny', 'resource_not_found' );
			if ( ! is_object( $row ) || self::media_positive_id( $row->source_id ?? null ) < 1 || self::media_positive_id( $row->track_id ?? null ) < 1 ) return $result( 'unavailable', 'resource_lookup_failed' );
			if ( self::media_positive_id( $row->resource_id ?? null ) !== $resource_id || self::media_positive_id( $row->course_id ?? null ) !== $course_id || self::media_positive_id( $row->track_course_id ?? null ) !== $course_id || self::media_positive_id( $row->entity_id ?? null ) !== $resource_id || self::media_positive_id( $row->library_version_id ?? null ) !== $version_id || 'attachment' !== ( $row->entity_type ?? null ) || 'main' !== ( $row->role ?? null ) ) return $result( 'deny', 'resource_not_found' );
			if ( 'owned' !== ( $row->library_sync_mode ?? null ) ) return $result( 'deny', 'resource_not_owned' );
			if ( 'ready' !== ( $row->track_status ?? null ) || 'ready' !== ( $row->source_status ?? null ) ) return $result( 'deny', 'working_source_unready' );
			return $result( 'allow', $working['reason'] );
		} catch ( Throwable $error ) {
			return $result( 'unavailable', 'authorization_failed' );
		}
	}

	/**
	 * Read runtime driver diagnostics after the optional authority call.
	 * @phpstan-impure
	 */
	private static function copy_database_failed( $database ): bool {
		$error = $database->last_error ?? null;
		return ! is_string( $error ) || '' !== $error;
	}

	/**
	 * Read the actual principal again after current policy evaluation.
	 * @phpstan-impure
	 */
	private static function copy_actor_is_current( int $actor_id ): bool {
		return get_current_user_id() === $actor_id;
	}

	/**
	 * Ensure callbacks retained the captured driver rather than replacing global state.
	 * @phpstan-impure
	 */
	private static function copy_driver_is_current( object $database ): bool {
		return ( $GLOBALS['wpdb'] ?? null ) === $database;
	}

	/** Validate a manager-only, typed media upload before Library writes bytes. */
	public static function preflight_media_upload( $course_id, $entity_type, $entity_id, $role, $language_code, $timeline_group, $expected_revision, $user_id = null ) {
		$identity = self::media_identity( $course_id, $entity_type, $entity_id, $role, $language_code, $timeline_group, $expected_revision );
		$user_id  = self::media_user_id( $user_id );
		try {
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::media_result( 'unavailable', (string) $readiness['status'], $identity, 0, 0 );
			}

			$course = IARF_LMS_Access_Policy::course( $identity['course_id'] );
			if ( ! is_object( $course ) || (int) ( $course->id ?? 0 ) !== $identity['course_id'] ) {
				return self::media_result( 'deny', 'course_not_found', $identity, 0, 0 );
			}
			if ( ! IARF_LMS_Access_Policy::can_manage( $course, $user_id ) ) {
				return self::media_result( 'deny', 'policy_denied', $identity, 0, 0 );
			}
			$request_reason = self::media_request_reason( $identity );
			if ( null !== $request_reason ) {
				return self::media_result( 'deny', $request_reason, $identity, 0, 0 );
			}
			if ( ! $identity['valid'] ) {
				return self::media_result( 'deny', 'invalid_request', $identity, 0, 0 );
			}

			$context = ( new IARF_LMS_Localization_Service() )->assert_media_upload_context(
				$identity['course_id'],
				$identity['entity_type'],
				$identity['entity_id'],
				$identity['role'],
				$identity['language_code'],
				$identity['timeline_group'],
				$identity['expected_revision']
			);
			if ( self::is_error( $context ) || ! is_array( $context ) ) {
				[ $reason, $current_revision ] = self::media_context_error( $context, $identity );
				return self::media_result( 'deny', $reason, $identity, 0, $current_revision );
			}
			return self::media_result( 'allow', 'policy_allowed', $identity, 0, $identity['expected_revision'] );
		} catch ( Throwable $error ) {
			return self::media_result( 'unavailable', 'authorization_failed', $identity, 0, 0 );
		}
	}

	/**
	 * Revalidate an already-staged upload against current Native authority while
	 * retaining the exact identity and revision captured when its bytes began.
	 *
	 * @param mixed $course_id Course identity.
	 * @param mixed $entity_type Typed course entity.
	 * @param mixed $entity_id Exact entity identity.
	 * @param mixed $role Media role.
	 * @param mixed $language_code Language identity.
	 * @param mixed $timeline_group Timeline identity.
	 * @param mixed $expected_revision Original staged revision.
	 * @param mixed $user_id Explicit principal.
	 * @return array<string,mixed>
	 */
	public static function revalidate_media_upload( $course_id, $entity_type, $entity_id, $role, $language_code, $timeline_group, $expected_revision, $user_id = null ) {
		$identity = self::media_identity( $course_id, $entity_type, $entity_id, $role, $language_code, $timeline_group, $expected_revision );
		$user_id  = self::media_user_id( $user_id );
		try {
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::media_result( 'unavailable', (string) $readiness['status'], $identity, 0, 0 );
			}

			$course = IARF_LMS_Access_Policy::course( $identity['course_id'] );
			if ( ! is_object( $course ) || (int) ( $course->id ?? 0 ) !== $identity['course_id'] ) {
				return self::media_result( 'deny', 'course_not_found', $identity, 0, 0 );
			}
			$current_revision = self::bounded_revision( $course->content_revision ?? 0 );
			if ( $current_revision < 1 ) {
				return self::media_result( 'unavailable', 'authorization_failed', $identity, 0, 0 );
			}

			$current = self::preflight_media_upload(
				$identity['course_id'],
				$identity['entity_type'],
				$identity['entity_id'],
				$identity['role'],
				$identity['language_code'],
				$identity['timeline_group'],
				$current_revision,
				$user_id
			);
			if ( 'allow' !== ( $current['decision'] ?? null ) ) {
				// A denied or unavailable revalidation never discloses the live revision.
				return self::media_result( $current['decision'] ?? 'unavailable', $current['reason'] ?? 'authorization_failed', $identity, 0, 0 );
			}

			$request_reason = self::media_request_reason( $identity );
			if ( null !== $request_reason ) {
				return self::media_result( 'deny', $request_reason, $identity, 0, 0 );
			}
			if ( ! $identity['valid'] ) {
				return self::media_result( 'deny', 'invalid_request', $identity, 0, 0 );
			}
			if ( $identity['expected_revision'] > $current_revision ) {
				return self::media_result( 'deny', 'course_revision_conflict', $identity, 0, 0 );
			}

			return self::media_result( 'allow', 'policy_allowed', $identity, $current['source_version_id'], $current_revision );
		} catch ( Throwable $error ) {
			return self::media_result( 'unavailable', 'authorization_failed', $identity, 0, 0 );
		}
	}

	/**
	 * Authorize the mutable track path only. Published immutable delivery
	 * remains the projection gateway's responsibility. The Library adapter
	 * must separately verify its own version row remains `ready` before it
	 * serves bytes: this LMS decision deliberately cannot inspect that row.
	 *
	 * Compatibility debt: current LMS translator assignments are course-wide,
	 * rather than track-language-scoped. Preserve that established boundary
	 * here until the LMS assignment model is migrated explicitly.
	 */
	public static function authorize_working_media_read( $course_id, $library_version_id, $user_id = null ) {
		$course_id  = self::positive_id( $course_id );
		$version_id = self::positive_id( $library_version_id );
		$user_id    = self::user_id( $user_id );
		try {
			if ( $course_id < 1 || $version_id < 1 || $user_id < 1 ) {
				return self::working_result( 'deny', 'invalid_request', $course_id, $version_id );
			}
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::working_result( 'unavailable', (string) $readiness['status'], $course_id, $version_id );
			}
			$course = IARF_LMS_Access_Policy::course( $course_id );
			if ( ! is_object( $course ) || (int) ( $course->id ?? 0 ) !== $course_id ) {
				return self::working_result( 'deny', 'course_not_found', $course_id, $version_id );
			}
			$manager = IARF_LMS_Access_Policy::can_manage( $course, $user_id );

			$source = self::current_working_source( $course_id, $version_id, $user_id );
			if ( 'allow' !== $source['decision'] ) {
				return self::working_result( $source['decision'], $source['reason'], $course_id, $version_id );
			}
			$row = $source['row'];
			if ( ! $manager && empty( $row->translator_assigned ) ) {
				return self::working_result( 'deny', 'translator_not_assigned', $course_id, $version_id );
			}
			return self::working_result( 'allow', $manager ? 'manager_allowed' : 'translator_assigned', $course_id, $version_id );
		} catch ( Throwable $error ) {
			return self::working_result( 'unavailable', 'authorization_failed', $course_id, $version_id );
		}
	}

	/**
	 * Optional v1 authority restricted to an explicit working-draft preview.
	 *
	 * @param mixed $course_id Course identifier.
	 * @param mixed $library_version_id Canonical version identifier.
	 * @param mixed $user_id Explicit principal.
	 * @return array<string,mixed>
	 */
	public static function authorize_working_preview_media_read( $course_id, $library_version_id, $user_id = null ) {
		$course_id  = self::media_positive_id( $course_id );
		$version_id = self::media_positive_id( $library_version_id );
		try {
			$user_id = self::media_user_id( $user_id );
			if ( $course_id < 1 || $version_id < 1 ) {
				return self::working_result( 'deny', 'invalid_request', $course_id, $version_id );
			}
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::working_result( 'unavailable', (string) $readiness['status'], $course_id, $version_id );
			}
			$course = IARF_LMS_Access_Policy::course( $course_id );
			if ( ! is_object( $course ) || (int) ( $course->id ?? 0 ) !== $course_id ) {
				return self::working_result( 'deny', 'course_not_found', $course_id, $version_id );
			}
			$source = self::current_working_source( $course_id, $version_id, $user_id );
			if ( 'allow' !== $source['decision'] ) {
				return self::working_result( $source['decision'], $source['reason'], $course_id, $version_id );
			}
			try {
				if ( ! class_exists( 'IARF_LMS_Course_Preview_Service' ) ) {
					return self::working_result( 'unavailable', 'preview_authority_unavailable', $course_id, $version_id );
				}
				$provider    = new ReflectionClass( 'IARF_LMS_Course_Preview_Service' );
				$method      = $provider->getMethod( 'resolve_for_read' );
				$constructor = $provider->getConstructor();
				if ( ! $provider->isInstantiable() || ( $constructor && $constructor->getNumberOfRequiredParameters() > 0 ) || ! $method->isPublic() || $method->isStatic() || $method->isVariadic() || 3 !== $method->getNumberOfParameters() ) {
					return self::working_result( 'unavailable', 'preview_authority_unavailable', $course_id, $version_id );
				}
				$preview = ( new IARF_LMS_Course_Preview_Service() )->resolve_for_read( $course, $user_id, 'working_draft' );
			} catch ( Throwable $error ) {
				return self::working_result( 'unavailable', 'preview_authority_unavailable', $course_id, $version_id );
			}
			if ( ! empty( $GLOBALS['wpdb']->last_error ) ) {
				return self::working_result( 'unavailable', 'preview_authority_unavailable', $course_id, $version_id );
			}
			if ( ! is_array( $preview ) || 3 !== count( $preview ) || array_diff( array( 'is_preview', 'use_draft', 'error' ), array_keys( $preview ) ) || true !== $preview['is_preview'] || ! is_bool( $preview['use_draft'] ) ) {
				return self::working_result( 'unavailable', 'preview_authority_unavailable', $course_id, $version_id );
			}
			if ( true === $preview['use_draft'] && null === $preview['error'] ) {
				return self::working_result( 'allow', 'preview_allowed', $course_id, $version_id );
			}
			if ( false === $preview['use_draft'] && self::is_error( $preview['error'] ) && in_array( $preview['error']->get_error_code(), array( 'preview_login_required', 'preview_forbidden', 'not_found' ), true ) ) {
				return self::working_result( 'deny', 'preview_forbidden', $course_id, $version_id );
			}
			return self::working_result( 'unavailable', 'preview_authority_unavailable', $course_id, $version_id );
		} catch ( Throwable $error ) {
			return self::working_result( 'unavailable', 'authorization_failed', $course_id, $version_id );
		}
	}

	/**
	 * One deterministic exact source lookup shared by working authorities.
	 *
	 * @param int $course_id Course identifier.
	 * @param int $version_id Version identifier.
	 * @param int $user_id Explicit principal.
	 * @return array<string,mixed>
	 */
	private static function current_working_source( $course_id, $version_id, $user_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact current course/version membership and both readiness states must remain fresh; this SELECT is read-only.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.course_id,t.readiness_status AS track_status,s.readiness_status AS source_status,s.library_version_id,
                        EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_course_languages assignment WHERE assignment.course_id = t.course_id AND assignment.translator_user_id = %d) AS translator_assigned
                 FROM {$wpdb->prefix}iarf_lms_media_sources s
                 INNER JOIN {$wpdb->prefix}iarf_lms_media_tracks t ON t.id = s.track_id
                 WHERE t.course_id = %d AND s.library_version_id = %d
                 ORDER BY CASE WHEN t.readiness_status = 'ready' AND s.readiness_status = 'ready' THEN 0 ELSE 1 END ASC,t.id ASC,s.id ASC LIMIT 1",
				$user_id,
				$course_id,
				$version_id
			)
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return array(
				'decision' => 'unavailable',
				'reason'   => 'working_source_lookup_failed',
			);
		}
		if ( ! is_object( $row ) || (int) ( $row->course_id ?? 0 ) !== $course_id || (int) ( $row->library_version_id ?? 0 ) !== $version_id ) {
			return array(
				'decision' => 'deny',
				'reason'   => 'working_source_not_found',
			);
		}
		if ( 'ready' !== (string) ( $row->track_status ?? '' ) || 'ready' !== (string) ( $row->source_status ?? '' ) ) {
			return array(
				'decision' => 'deny',
				'reason'   => 'working_source_unready',
			);
		}
		return array(
			'decision' => 'allow',
			'reason'   => 'working_source_ready',
			'row'      => $row,
		);
	}

	/**
	 * Read current LMS references which must block Library deletion.
	 *
	 * Shared locking reads bypass an existing consistent-read snapshot. They
	 * neither start nor end a transaction; a caller transaction retains their
	 * locks until it ends. This does not coordinate every reference writer.
	 */
	public static function inspect_library_reference_deletion( array $library_version_ids, array $library_item_ids = array() ) {
		$versions = self::id_list( $library_version_ids );
		$items    = self::id_list( $library_item_ids );
		try {
			if ( ! $versions && ! $items ) {
				return self::deletion_result( 'allow', 'no_references_requested' );
			}
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::deletion_result( 'unavailable', (string) $readiness['status'] );
			}
			global $wpdb;
			$working = array(
				'source'  => array(),
				'track'   => array(),
				'version' => array(),
				'item'    => array(),
			);
			$direct  = self::collect_live_library_references( $versions, $items );
			if ( null === $direct ) {
				return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
			}
			$working['version'] = $direct['version'];
			$working['item']    = $direct['item'];
			if ( $versions ) {
				$query = $wpdb->prepare(
					"SELECT id,track_id,library_version_id FROM {$wpdb->prefix}iarf_lms_media_sources WHERE library_version_id IN (" . implode( ',', array_fill( 0, count( $versions ), '%d' ) ) . ') LOCK IN SHARE MODE',
					...$versions
				);
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The statement above binds every ID; its only generated SQL is a finite placeholder list.
				$rows = $wpdb->get_results( $query, ARRAY_A );
				if ( false === $rows || ! empty( $wpdb->last_error ) ) {
					return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
				}
				foreach ( (array) $rows as $row ) {
					$working['source'][]  = self::positive_id( $row['id'] ?? 0 );
					$working['track'][]   = self::positive_id( $row['track_id'] ?? 0 );
					$working['version'][] = self::positive_id( $row['library_version_id'] ?? 0 );
				}
			}
			$published = array(
				'revision' => array(),
				'course'   => array(),
				'version'  => array(),
				'item'     => array(),
			);
			$rows      = $wpdb->get_results( "SELECT id,course_id,revision_state,published_at,payload FROM {$wpdb->prefix}iarf_lms_course_revisions WHERE revision_state = 'published' OR published_at IS NOT NULL ORDER BY id ASC LOCK IN SHARE MODE", ARRAY_A );
			if ( false === $rows || ! empty( $wpdb->last_error ) ) {
				return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
			}
			foreach ( (array) $rows as $row ) {
				$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
				if ( ! is_array( $payload ) ) {
					return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
				}
				$snapshot_versions = array();
				$snapshot_items    = array();
				if ( ! self::collect_snapshot_references( $payload, $snapshot_versions, $snapshot_items ) ) {
					return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
				}
				$matched_versions = array_values( array_intersect( $versions, $snapshot_versions ) );
				$matched_items    = array_values( array_intersect( $items, $snapshot_items ) );
				if ( ! $matched_versions && ! $matched_items ) {
					continue;
				}
				$published['revision'][] = self::positive_id( $row['id'] ?? 0 );
				$published['course'][]   = self::positive_id( $row['course_id'] ?? 0 );
				$published['version']    = array_merge( $published['version'], $matched_versions );
				$published['item']       = array_merge( $published['item'], $matched_items );
			}
			// Working curated alternatives live on the attachment row, not in
			// typed media tracks. Their item/version pins guard the same
			// Library assets; attachment row IDs are never reported as track
			// or source IDs.
			$option_refs = self::collect_working_document_option_references();
			if ( null === $option_refs ) {
				return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
			}
			$working['version'] = array_merge( $working['version'], array_values( array_intersect( $versions, $option_refs['versions'] ) ) );
			$working['item']    = array_merge( $working['item'], array_values( array_intersect( $items, $option_refs['items'] ) ) );
			$working            = array_map( static fn( array $identifiers ): array => self::id_list( $identifiers ), $working );
			$published          = array_map( static fn( array $identifiers ): array => self::id_list( $identifiers ), $published );
			if ( ! $working['source'] && ! $working['track'] && ! $working['version'] && ! $working['item'] && ! $published['revision'] ) {
				return self::deletion_result( 'allow', 'no_references' );
			}
			return self::deletion_result( 'blocked', 'lms_reference_exists', $working, $published );
		} catch ( Throwable $error ) {
			return self::deletion_result( 'unavailable', 'reference_lookup_failed' );
		}
	}

	/** Validate linkage for the Library's bounded claim-recovery window. */
	public static function validate_recoverable_upload_claim( array $claim ) {
		$course_id   = self::positive_id( $claim['course_id'] ?? 0 );
		$entity_id   = self::positive_id( $claim['entity_id'] ?? 0 );
		$entity_type = self::key( $claim['entity_type'] ?? '' );
		$normalized  = array(
			'course_id'   => $course_id,
			'entity_id'   => $entity_id,
			'entity_type' => $entity_type,
		);
		try {
			if ( $course_id < 1 || $entity_id < 1 || ! in_array( $entity_type, array( 'course', 'syllabus', 'attachment' ), true ) ) {
				return self::claim_result( 'invalid', 'invalid_claim', $normalized );
			}
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::claim_result( 'unavailable', (string) $readiness['status'], $normalized );
			}
			global $wpdb;
			if ( 'course' === $entity_type ) {
				$valid = $entity_id === $course_id && (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ) ) > 0;
			} else {
				$table = 'syllabus' === $entity_type ? 'iarf_lms_syllabus' : 'iarf_lms_attachments';
				$valid = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id = %d AND course_id = %d', $wpdb->prefix . $table, $entity_id, $course_id ) ) > 0;
			}
			if ( ! empty( $wpdb->last_error ) ) {
				return self::claim_result( 'unavailable', 'claim_lookup_failed', $normalized );
			}
			return self::claim_result( $valid ? 'valid' : 'invalid', $valid ? 'claim_linked' : 'claim_unlinked', $normalized );
		} catch ( Throwable $error ) {
			return self::claim_result( 'unavailable', 'claim_lookup_failed', $normalized );
		}
	}

	/**
	 * Preserve the legacy global LMS authoring escape hatch behind a finite vocabulary. A staged claim that names
	 * its Library version (and the course the Library holds it for) is answered for that version alone.
	 *
	 * That third argument is an array with version_id and course_id, as the Library names them. It is not declared:
	 * the Library accepts this method only with exactly two parameters and otherwise refuses every course upload.
	 */
	public static function authorize_library_operation( $action, $user_id = null ) {
		$context = func_num_args() > 2 ? func_get_arg( 2 ) : null;
		$action  = self::key( $action );
		$user_id = self::user_id( $user_id );
		try {
			if ( ! in_array( $action, self::OPERATIONS, true ) || $user_id < 1 ) {
				return self::operation_result( 'deny', 'invalid_operation', $action );
			}
			$readiness = self::readiness();
			if ( empty( $readiness['ready'] ) ) {
				return self::operation_result( 'unavailable', (string) $readiness['status'], $action );
			}
			if ( 'lms_staged_media_claim' === $action && is_array( $context ) && array_key_exists( 'version_id', $context ) ) {
				$allowed = self::staged_media_claim_allowed( $context['version_id'], $context['course_id'] ?? 0, $user_id );
				return self::operation_result( $allowed ? 'allow' : 'deny', $allowed ? 'staged_media_claim' : 'policy_denied', $action );
			}
			$allowed = function_exists( 'iarf_user_can_manage_lms_courses' ) && iarf_user_can_manage_lms_courses( $user_id );
			return self::operation_result( $allowed ? 'allow' : 'deny', $allowed ? 'legacy_global_lms_authoring' : 'policy_denied', $action );
		} catch ( Throwable $error ) {
			return self::operation_result( 'unavailable', 'authorization_failed', $action );
		}
	}

	/**
	 * A staged Library version may be taken into an item by its uploader, an editor or administrator of the
	 * Library, or someone who can manage the course the Library names. A version that cannot be read is refused.
	 */
	private static function staged_media_claim_allowed( $version_id, $course_id, $user_id ): bool {
		global $wpdb;
		$version_id = self::positive_id( $version_id );
		$course_id  = self::positive_id( $course_id );
		if ( $version_id < 1 || $user_id < 1 || ! is_object( $wpdb ) ) {
			return false;
		}
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT id, author_id FROM %i WHERE id = %d',
			$wpdb->prefix . 'free_library_item_versions',
			$version_id
		) );
		if ( ! is_object( $row ) || '' !== (string) $wpdb->last_error ) {
			return false;
		}
		if ( (int) ( $row->author_id ?? 0 ) === $user_id ) {
			return true;
		}
		if ( function_exists( 'free_library_is_editor_or_admin' ) && true === free_library_is_editor_or_admin( $user_id ) ) {
			return true;
		}
		if ( $course_id < 1 || ! class_exists( 'IARF_LMS_Access_Policy' ) ) {
			return false;
		}
		$course = IARF_LMS_Access_Policy::course( $course_id );
		return is_object( $course ) && (bool) IARF_LMS_Access_Policy::can_manage( $course, $user_id );
	}

	private static function dependency_status() {
		foreach ( array( array( 'IARF_LMS_DB_Installer', 'db_version', true, 0 ), array( 'IARF_LMS_Access_Policy', 'course', true, 1 ), array( 'IARF_LMS_Access_Policy', 'can_manage', true, 2 ), array( 'IARF_LMS_Localization_Service', 'assert_media_upload_context', false, 7 ) ) as $requirement ) {
			[ $class, $method, $static, $arguments ] = $requirement;
			if ( ! class_exists( $class ) || ! method_exists( $class, $method ) ) {
				return array(
					'ready'  => false,
					'reason' => 'service_unavailable',
				);
			}
			$reflection = new ReflectionMethod( $class, $method );
			if ( ! $reflection->isPublic() || $reflection->isStatic() !== $static || $reflection->getNumberOfRequiredParameters() > $arguments || ( ! $reflection->isVariadic() && $reflection->getNumberOfParameters() < $arguments ) ) {
				return array(
					'ready'  => false,
					'reason' => 'service_incompatible',
				);
			}
		}
		$class       = new ReflectionClass( 'IARF_LMS_Localization_Service' );
		$constructor = $class->getConstructor();
		if ( ! $class->isInstantiable() || ( $constructor && $constructor->getNumberOfRequiredParameters() > 0 ) ) {
			return array(
				'ready'  => false,
				'reason' => 'service_incompatible',
			);
		}
		return array(
			'ready'  => true,
			'reason' => 'ready',
		);
	}

	private static function schema_ready() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		foreach ( array( 'iarf_lms_courses', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_course_languages', 'iarf_lms_media_tracks', 'iarf_lms_media_sources', 'iarf_lms_course_revisions' ) as $suffix ) {
			$table = (string) $wpdb->prefix . $suffix;
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
			if ( ! empty( $wpdb->last_error ) ) {
				return null;
			}
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Inspect current live item associations without inventing media identities.
	 *
	 * DISTINCT bounds each result to its requested asset set, not scan cost.
	 * Current version references are owned by canonical sources and options.
	 * Shared reads prove item associations without owning the caller transaction;
	 * they do not establish coordination with every concurrent writer.
	 *
	 * @param int[] $versions Retained caller input; canonical version reads are separate.
	 * @param int[] $items Requested Library item identities.
	 * @return array|null Matched asset identities, or unavailable read evidence.
	 */
	private static function collect_live_library_references( array $versions, array $items ) {
		global $wpdb;
		$checks = array(
			array( 'iarf_lms_courses', 'library_item_id', 'item', $items ),
			array( 'iarf_lms_syllabus', 'library_item_id', 'item', $items ),
			array( 'iarf_lms_attachments', 'library_item_id', 'item', $items ),
		);
		$found  = array(
			'item'    => array(),
			'version' => array(),
		);
		foreach ( $checks as $check ) {
			list( $table, $column, $kind, $requested ) = $check;
			if ( ! $requested ) {
				continue;
			}
			$previous = $wpdb->suppress_errors( true );
			try {
				$wpdb->last_error = '';
				$rows             = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT DISTINCT %i FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $requested ), '%d' ) ) . ') ORDER BY %i ASC LOCK IN SHARE MODE',
						array_merge( array( $column, $wpdb->prefix . $table, $column ), $requested, array( $column ) )
					)
				);
				if ( ! is_array( $rows ) || array_values( $rows ) !== $rows || ! empty( $wpdb->last_error ) ) {
					return null;
				}
				$seen = array();
				foreach ( $rows as $value ) {
					$id = self::media_positive_id( $value );
					if ( $id < 1 || ! in_array( $id, $requested, true ) || isset( $seen[ $id ] ) ) {
						return null;
					}
					$seen[ $id ]      = true;
					$found[ $kind ][] = $id;
				}
			} catch ( Throwable $error ) {
				return null;
			} finally {
				$wpdb->suppress_errors( $previous );
			}
		}
		return array(
			'item'    => self::id_list( $found['item'] ),
			'version' => self::id_list( $found['version'] ),
		);
	}

	/**
	 * Collect Library references from a decoded snapshot payload.
	 *
	 * Singular version/item keys are collected as before. Curated
	 * alternative pins arrive as document_options entries (or bare
	 * version_ids lists in option-shaped arrays); they are collected only in
	 * typed context, i.e. alongside their own positive Library item
	 * identity, and strings are never guessed as IDs. Returns false when a
	 * document_options value cannot be decoded, so the caller fails closed.
	 */
	private static function collect_snapshot_references( $value, &$versions, &$items ) {
		if ( is_object( $value ) ) {
			$value = (array) $value;
		}
		if ( ! is_array( $value ) ) {
			return true;
		}
		foreach ( $value as $key => $child ) {
			if ( in_array( $key, array( 'library_version_id', 'file_version_id', 'subtitle_version_id' ), true ) ) {
				$versions[] = self::positive_id( $child );
			} elseif ( 'library_item_id' === $key ) {
				$items[] = self::positive_id( $child );
			} elseif ( 'document_options' === $key && ( is_string( $child ) || is_array( $child ) ) ) {
				if ( ! self::collect_document_option_references( $child, $versions, $items ) ) {
					return false;
				}
			} elseif ( 'version_ids' === $key && is_array( $child ) && self::is_document_option_context( $value ) ) {
				foreach ( $child as $pin ) {
					$pin = self::media_positive_id( $pin );
					if ( $pin > 0 ) {
						$versions[] = $pin;
					}
				}
			}
			if ( is_array( $child ) || is_object( $child ) ) {
				if ( ! self::collect_snapshot_references( $child, $versions, $items ) ) {
					return false;
				}
			}
		}
		$versions = self::id_list( $versions );
		$items    = self::id_list( $items );
		return true;
	}

	/**
	 * A version_ids list counts only inside a document option carrying its
	 * own positive Library item identity. Bare version lists are ignored.
	 */
	private static function is_document_option_context( $value ) {
		return is_array( $value ) && self::media_positive_id( $value['library_item_id'] ?? 0 ) > 0;
	}

	/**
	 * Collect item/version pins from one document_options value (stored JSON
	 * string or decoded list). Every entry needs its own positive Library
	 * item; anything else fails closed.
	 */
	private static function collect_document_option_references( $stored, &$versions, &$items ) {
		if ( is_array( $stored ) ) {
			$decoded = array_values( $stored );
		} else {
			$stored = (string) $stored;
			if ( '' === trim( $stored ) || 'null' === trim( $stored ) ) {
				return true;
			}
			$decoded = json_decode( $stored, true );
			if ( null === $decoded ) {
				return false;
			}
		}
		if ( ! is_array( $decoded ) ) {
			return false;
		}
		foreach ( $decoded as $entry ) {
			if ( ! is_array( $entry ) || self::media_positive_id( $entry['library_item_id'] ?? 0 ) < 1 ) {
				return false;
			}
			$items[] = self::media_positive_id( $entry['library_item_id'] );
			foreach ( (array) ( $entry['version_ids'] ?? array() ) as $pin ) {
				$pin = self::media_positive_id( $pin );
				if ( $pin > 0 ) {
					$versions[] = $pin;
				}
			}
		}
		return true;
	}

	/**
	 * Scan working attachment rows for curated alternative pins. No DDL: an
	 * old schema without the document_options column simply yields no refs.
	 * Returns null on any lookup failure so deletions fail closed.
	 */
	private static function collect_working_document_option_references() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return null;
		}
		$table = (string) $wpdb->prefix . 'iarf_lms_attachments';
		try {
			$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $columns ) || ! empty( $wpdb->last_error ) ) {
			return null;
		}
		$has_options = false;
		foreach ( (array) $columns as $column ) {
			$column = (array) $column;
			if ( 'document_options' === ( $column['Field'] ?? $column['field'] ?? '' ) ) {
				$has_options = true;
				break;
			}
		}
		if ( ! $has_options ) {
			return array( 'versions' => array(), 'items' => array() );
		}
		$versions = array();
		$items    = array();
		try {
			$offset = 0;
			for ( $page = 0; $page < 100; $page++ ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,document_options FROM %i WHERE document_options IS NOT NULL AND document_options <> '' ORDER BY id ASC LIMIT 500 OFFSET %d LOCK IN SHARE MODE", $table, $offset ), ARRAY_A );
				if ( false === $rows || ! empty( $wpdb->last_error ) ) {
					return null;
				}
				if ( ! $rows ) {
					break;
				}
				foreach ( (array) $rows as $row ) {
					$row    = (array) $row;
					$stored = $row['document_options'] ?? '';
					if ( ! is_string( $stored ) && ! is_array( $stored ) ) {
						return null;
					}
					if ( ! self::collect_document_option_references( $stored, $versions, $items ) ) {
						return null;
					}
				}
				$offset += 500;
				if ( count( $rows ) < 500 ) {
					break;
				}
			}
		} catch ( Throwable $error ) {
			return null;
		}
		if ( $page >= 100 ) {
			return null;
		}
		return array( 'versions' => self::id_list( $versions ), 'items' => self::id_list( $items ) );
	}

	private static function media_identity( $course_id, $entity_type, $entity_id, $role, $language, $timeline, $revision ) {
		$identity          = array(
			'course_id'         => self::media_positive_id( $course_id ),
			'entity_type'       => self::key( $entity_type ),
			'entity_id'         => self::media_positive_id( $entity_id ),
			'role'              => self::key( $role ),
			'language_code'     => self::language( $language ),
			'timeline_group'    => self::key( $timeline ),
			'expected_revision' => self::media_positive_id( $revision ),
		);
		$identity['valid'] = $identity['course_id'] > 0 && $identity['entity_id'] > 0 && $identity['expected_revision'] > 0 && in_array( $identity['entity_type'], array( 'course', 'syllabus', 'attachment' ), true ) && in_array( $identity['role'], array( 'main', 'dub', 'subtitle', 'transcript', 'translated_document' ), true ) && '' !== $identity['language_code'] && '' !== $identity['timeline_group'];
		return $identity;
	}
	private static function media_request_reason( array $identity ) {
		if ( $identity['course_id'] < 1 || $identity['entity_id'] < 1 || $identity['expected_revision'] < 1 || '' === $identity['timeline_group'] ) {
			return 'media_upload_context_required';
		}
		if ( ! in_array( $identity['entity_type'], array( 'course', 'syllabus', 'attachment' ), true ) ) {
			return 'invalid_localization_entity';
		}
		if ( ! in_array( $identity['role'], array( 'main', 'dub', 'subtitle', 'transcript' ), true ) ) {
			return 'invalid_media_role';
		}
		if ( '' === $identity['language_code'] ) {
			return 'course_media_language_required';
		}
		return null;
	}
	private static function media_positive_id( $value ) {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) || '0' === $value ) {
			return 0;
		}
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $value ) > strlen( $maximum ) || ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 ) ) {
			return 0;
		}
		return (int) $value;
	}
	private static function media_user_id( $value ) {
		if ( null === $value && function_exists( 'get_current_user_id' ) ) {
			$value = get_current_user_id();
		}
		return self::media_positive_id( $value );
	}
	private static function media_context_error( $context, array $identity ) {
		$allowed = array(
			'invalid_request',
			'course_not_found',
			'policy_denied',
			'context_invalid',
			'media_upload_context_required',
			'invalid_localization_entity',
			'localization_entity_not_found',
			'invalid_media_role',
			'course_media_language_required',
			'expected_revision_required',
			'course_revision_conflict',
		);
		if ( ! is_object( $context ) || ! method_exists( $context, 'get_error_code' ) ) {
			return array( 'context_invalid', 0 );
		}
		try {
			$code = $context->get_error_code();
			if ( ! is_string( $code ) || ! in_array( $code, $allowed, true ) ) {
				return array( 'context_invalid', 0 );
			}
			$current_revision = 0;
			if ( in_array( $code, array( 'expected_revision_required', 'course_revision_conflict' ), true ) && method_exists( $context, 'get_error_data' ) ) {
				$data = $context->get_error_data( $code );
				if ( is_array( $data ) ) {
					$current_revision = self::bounded_revision( $data['content_revision'] ?? 0 );
				}
			}
			if ( in_array( $code, array( 'expected_revision_required', 'course_revision_conflict' ), true ) && $current_revision < 1 ) {
				return array( 'context_invalid', 0 );
			}
			if ( 'expected_revision_required' === $code ) {
				return array( 'context_invalid', 0 );
			}
			if ( 'course_revision_conflict' === $code && $current_revision === $identity['expected_revision'] ) {
				return array( 'context_invalid', 0 );
			}
			return array( $code, $current_revision );
		} catch ( Throwable $error ) {
			return array( 'context_invalid', 0 );
		}
	}
	private static function bounded_revision( $value ) {
		if ( is_int( $value ) ) {
			$revision = $value;
		} elseif ( is_string( $value ) && preg_match( '/^\d+$/', trim( $value ) ) ) {
			$revision = (int) $value;
		} elseif ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value ) {
			$revision = (int) $value;
		} else {
			return 0;
		}
		return max( 0, min( 2147483647, $revision ) );
	}
	private static function positive_id( $value ) {
		return function_exists( 'absint' ) ? absint( $value ) : max( 0, (int) $value );
	}
	private static function user_id( $value ) {
		if ( null === $value && function_exists( 'get_current_user_id' ) ) {
			$value = get_current_user_id();
		}
		return self::positive_id( $value );
	}
	private static function key( $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		return function_exists( 'sanitize_key' ) ? sanitize_key( $value ) : strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $value ) );
	}
	private static function language( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = trim( str_replace( '_', '-', (string) $value ) );
		$legacy = array(
			'en'        => 'en',
			'english'   => 'en',
			'du'        => 'nl',
			'dutch'     => 'nl',
			'ge'        => 'de',
			'german'    => 'de',
			'hu'        => 'hu',
			'hungarian' => 'hu',
		);
		$legacy_key = strtolower( $value );
		if ( isset( $legacy[ $legacy_key ] ) ) {
			$value = $legacy[ $legacy_key ];
		}
		if ( '' === $value ) {
			return '';
		}

		$parts = explode( '-', $value );
		if ( ! preg_match( '/^[A-Za-z]{2,8}$/', $parts[0] ) ) {
			return '';
		}
		$parts[0] = strtolower( $parts[0] );
		foreach ( $parts as $index => $part ) {
			if ( 0 === $index ) {
				continue;
			}
			if ( ! preg_match( '/^[A-Za-z0-9]{1,8}$/', $part ) ) {
				return '';
			}
			if ( 4 === strlen( $part ) && ctype_alpha( $part ) ) {
				$parts[ $index ] = ucfirst( strtolower( $part ) );
			} elseif ( ( 2 === strlen( $part ) && ctype_alpha( $part ) ) || ( 3 === strlen( $part ) && ctype_digit( $part ) ) ) {
				$parts[ $index ] = strtoupper( $part );
			} else {
				$parts[ $index ] = strtolower( $part );
			}
		}

		$normalized = implode( '-', $parts );
		return strlen( $normalized ) <= 35 ? $normalized : '';
	}
	private static function id_list( $ids ) {
		$ids = array_filter( array_map( array( __CLASS__, 'positive_id' ), (array) $ids ) );
		sort( $ids, SORT_NUMERIC );
		return array_values( array_unique( $ids ) );
	}
	private static function option_is_pending( $value ) {
		return true === $value || 1 === $value || '1' === (string) $value;
	}
	private static function is_error( $value ) {
		return is_object( $value ) && ( ( function_exists( 'is_wp_error' ) && is_wp_error( $value ) ) || $value instanceof Throwable );
	}
	private static function readiness_result( $ready, $status, $reason, $installed, $required ) {
		return array(
			'ready'                => (bool) $ready,
			'status'               => (string) $status,
			'reason'               => (string) $reason,
			'installed_db_version' => (string) $installed,
			'required_db_version'  => (string) $required,
			'contract_version'     => self::CONTRACT_VERSION,
		);
	}
	private static function media_result( $decision, $reason, array $i, $source_version_id, $current_revision ) {
		unset( $i['valid'] );
		return array_merge(
			array(
				'decision'          => (string) $decision,
				'reason'            => (string) $reason,
				'source_version_id' => (int) $source_version_id,
				'current_revision'  => (int) $current_revision,
				'contract_version'  => self::CONTRACT_VERSION,
			),
			$i
		);
	}
	private static function working_result( $decision, $reason, $course_id, $version_id ) {
		return array(
			'decision'           => (string) $decision,
			'reason'             => (string) $reason,
			'course_id'          => (int) $course_id,
			'library_version_id' => (int) $version_id,
			'contract_version'   => self::CONTRACT_VERSION,
		);
	}
	private static function deletion_result( $decision, $reason, array $working = array(), array $published = array() ) {
		return array(
			'decision'                 => (string) $decision,
			'reason'                   => (string) $reason,
			'library_version_ids'      => self::id_list( array_merge( (array) ( $working['version'] ?? array() ), (array) ( $published['version'] ?? array() ) ) ),
			'library_item_ids'         => self::id_list( array_merge( (array) ( $published['item'] ?? array() ), (array) ( $working['item'] ?? array() ) ) ),
			'working_media_source_ids' => self::id_list( $working['source'] ?? array() ),
			'working_media_track_ids'  => self::id_list( $working['track'] ?? array() ),
			'published_revision_ids'   => self::id_list( $published['revision'] ?? array() ),
			'published_course_ids'     => self::id_list( $published['course'] ?? array() ),
			'contract_version'         => self::CONTRACT_VERSION,
		);
	}
	private static function claim_result( $decision, $reason, array $claim ) {
		return array_merge(
			array(
				'decision'         => (string) $decision,
				'reason'           => (string) $reason,
				'contract_version' => self::CONTRACT_VERSION,
			),
			$claim
		);
	}
	private static function operation_result( $decision, $reason, $action ) {
		return array(
			'decision'         => (string) $decision,
			'reason'           => (string) $reason,
			'action'           => (string) $action,
			'contract_version' => self::CONTRACT_VERSION,
		);
	}
}
