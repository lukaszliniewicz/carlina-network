<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-iarf-lms-media-adoption-admission.php';
require_once __DIR__ . '/class-iarf-lms-media-source-writer.php';
require_once __DIR__ . '/class-iarf-lms-library-resource-admission.php';
require_once __DIR__ . '/class-iarf-lms-library-private-resource-admission.php';

/** Binds one exact admitted Library version to an attachment's main source. */
final class IARF_LMS_Resource_Library_Binding {
	/**
	 * Lock the exact Library version and its current owning item.
	 *
	 * @param int $version_id Selected canonical version.
	 * @return array|WP_Error Locked canonical facts or an admission failure.
	 */
	public static function lock( int $version_id ) {
		global $wpdb;
		if ( $version_id < 1 ) {
			return self::error( 'resource_library_version_required', 'A positive Library version is required.', 400 );
		}
		$held = ( new IARF_LMS_Media_Adoption_Admission( $wpdb ) )->lock_versions(
			array( array( 'library_version_id' => $version_id ) )
		);
		if ( is_wp_error( $held ) ) {
			return $held;
		}
		if ( ! isset( $held[ $version_id ] ) ) {
			return self::error( 'resource_library_version_unavailable', 'The selected Library version could not be locked.', 503 );
		}
		return $held;
	}

	/**
	 * Reauthorize the exact source after the caller locks the course revision.
	 *
	 * @param int   $course_id  Course whose editor is binding the resource.
	 * @param int   $item_id    Selected Library item.
	 * @param int   $version_id Selected canonical version.
	 * @param array $held       Facts returned by lock().
	 * @return true|WP_Error Authorization result.
	 */
	public static function authorize( int $course_id, int $item_id, int $version_id, array $held ) {
		global $wpdb;
		if ( $course_id < 1 || $item_id < 1 || $version_id < 1 ) {
			return self::error( 'resource_library_binding_invalid', 'A course, Library item, and version are required.', 400 );
		}
		if ( true !== self::transaction_active( $wpdb ) ) {
			return self::error( 'resource_library_binding_transaction_required', 'Library resource binding requires the caller transaction.', 503 );
		}
		$facts = self::held_facts( $item_id, $version_id, $held );
		if ( is_wp_error( $facts ) ) {
			return $facts;
		}

		$admission = new IARF_LMS_Media_Adoption_Admission( $wpdb );
		$authorized = $admission->authorize( $course_id, array( $version_id => $facts ), get_current_user_id() );
		if ( is_wp_error( $authorized ) ) {
			return $authorized;
		}

		$resource = IARF_LMS_Library_Resource_Admission::describe( $item_id, array( $version_id ) );
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}
		$versions = $resource['versions'] ?? null;
		$selected = false;
		if ( is_array( $versions ) ) {
			foreach ( $versions as $version ) {
				if ( is_array( $version ) && self::id_matches( $version['id'] ?? null, $version_id ) ) {
					$selected = true;
					break;
				}
			}
		}
		if ( ! $selected ) {
			return self::error( 'resource_library_version_mismatch', 'The selected version is not part of the currently admitted Library item.', 409 );
		}
		return true;
	}

	/** Recheck actual source ownership and current management under source/course locks. */
	public static function authorize_private_source( int $course_id, int $item_id, int $version_id, array $held ) {
		global $wpdb;
		if ( true !== self::transaction_active( $wpdb ) ) return self::error( 'resource_library_binding_transaction_required', 'Library resource binding requires the caller transaction.', 503 );
		$facts = self::held_facts( $item_id, $version_id, $held );
		if ( is_wp_error( $facts ) ) return $facts;
		if ( ! self::id_matches( $facts['item']['author_id'] ?? null, get_current_user_id() ) || get_current_user_id() < 1 ) return self::error( 'private_library_source_forbidden', 'Only the actual Library owner may copy this source.', 403 );
		if ( 'main' !== ( $facts['version']['version_role'] ?? null ) || ! IARF_LMS_Media_Source_Writer::is_nonvideo_document_version( $facts['version'] ) ) return self::error( 'private_library_source_invalid', 'The source must be a canonical main document.', 409 );
		$authorized = ( new IARF_LMS_Media_Adoption_Admission( $wpdb ) )->authorize( $course_id, array( $version_id => $facts ), get_current_user_id() );
		if ( is_wp_error( $authorized ) ) return $authorized;
		$descriptor = IARF_LMS_Library_Private_Resource_Admission::describe( $item_id, array( $version_id ) );
		return is_wp_error( $descriptor ) ? $descriptor : true;
	}

	/** Check the copy receipt against both locked rows and its finite provenance claim. */
	public static function validate_copy( int $course_id, int $attachment_id, int $item_id, int $source_id, int $version_id, array $source_held, array $copy_held ) {
		$source = self::held_facts( $item_id, $source_id, $source_held );
		$copy = self::held_facts( 0, $version_id, $copy_held );
		if ( is_wp_error( $source ) || is_wp_error( $copy ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy could not be confirmed.', 503 );
		$original = $source['version'];
		$version = $copy['version'];
		if ( $source_id === $version_id || 'main' !== ( $version['version_role'] ?? null ) || ! self::id_matches( $version['provider_managed'] ?? null, 0 ) || ! self::id_matches( $version['source_version_id'] ?? null, $source_id ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy has invalid source lineage.', 503 );

		foreach ( array( 'source_type', 'source_value' ) as $field ) {
			if ( ! is_string( $original[ $field ] ?? null ) || '' === $original[ $field ] ) return self::error( 'resource_library_copy_receipt_invalid', 'The original Library source identity is invalid.', 503 );
		}
		if ( ! in_array( $original['file_type'] ?? null, array( 'pdf', 'epub', 'application/pdf', 'application/epub+zip' ), true ) || ! in_array( $original['is_encrypted'] ?? null, array( 0, 1, '0', '1' ), true ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The original Library document identity is invalid.', 503 );
		$nullable = array( 'source_hash', 'original_filename', 'language_code', 'timeline_group' );
		foreach ( array( 'source_type', 'source_value', 'source_hash', 'file_type', 'is_encrypted', 'original_filename', 'language_code', 'timeline_group' ) as $field ) {
			if ( ! array_key_exists( $field, $original ) || ! array_key_exists( $field, $version ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy changed its source identity.', 503 );
			if ( in_array( $field, $nullable, true ) && null === $original[ $field ] && null === $version[ $field ] ) continue;
			if ( ! is_scalar( $original[ $field ] ) || ! is_scalar( $version[ $field ] ) || (string) $original[ $field ] !== (string) $version[ $field ] ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy changed its source identity.', 503 );
		}

		$metadata = is_string( $version['source_metadata'] ?? null ) ? json_decode( $version['source_metadata'], true ) : null;
		$claim = is_array( $metadata ) ? ( $metadata['lms_resource_copy_claim'] ?? null ) : null;
		$expected = array( 'contract_version' => 1, 'course_id' => $course_id, 'resource_id' => $attachment_id, 'source_item_id' => $item_id, 'source_version_id' => $source_id, 'actor_id' => get_current_user_id() );
		if ( ! is_array( $claim ) || 7 !== count( $claim ) || array_diff( array_keys( $expected ), array_keys( $claim ) ) || ! is_string( $claim['source_fingerprint'] ?? null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $claim['source_fingerprint'] ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy claim is invalid.', 503 );

		try {
			$service = 'Free_Library_Version_TOC_Service';
			if ( ! class_exists( $service ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The canonical Library source fingerprint is unavailable.', 503 );
			$authority = new $service();
			if ( ! is_callable( array( $authority, 'source_fingerprint' ) ) ) return self::error( 'resource_library_copy_receipt_invalid', 'The canonical Library source fingerprint is unavailable.', 503 );
			$fingerprint = call_user_func( array( $authority, 'source_fingerprint' ), $original );
		} catch ( Throwable $error ) {
			return self::error( 'resource_library_copy_receipt_invalid', 'The canonical Library source fingerprint is unavailable.', 503 );
		}
		if ( ! is_string( $fingerprint ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $fingerprint ) || $claim['source_fingerprint'] !== $fingerprint ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy has a different canonical source fingerprint.', 503 );
		foreach ( $expected as $key => $value ) {
			if ( $value !== $claim[ $key ] ) return self::error( 'resource_library_copy_receipt_invalid', 'The staged Library copy claim has a different scope.', 503 );
		}
		return true;
	}

	/** Bind a newly staged, unattached copy through the same source persistence path. */
	public static function bind_owned( int $course_id, int $attachment_id, int $version_id, array $held, ?string $source_language = null ) {
		return self::persist_binding( $course_id, $attachment_id, 0, $version_id, $held, 'owned', $source_language );
	}

	/**
	 * Write one exact ready source to the attachment's logical main track.
	 *
	 * @param int   $course_id    Owning course.
	 * @param int   $attachment_id Persisted attachment.
	 * @param int   $item_id      Selected Library item.
	 * @param int   $version_id   Selected canonical version.
	 * @param array $held         Locked and authorized canonical facts.
	 * @return true|WP_Error Binding result.
	 */
	public static function bind( int $course_id, int $attachment_id, int $item_id, int $version_id, array $held ) {
		return self::persist_binding( $course_id, $attachment_id, $item_id, $version_id, $held, 'linked' );
	}

	/** Persist one exact mode-specific attachment/source relationship. */
	private static function persist_binding( int $course_id, int $attachment_id, int $item_id, int $version_id, array $held, string $mode, ?string $source_language = null ) {
		global $wpdb;
		if ( $course_id < 1 || $attachment_id < 1 || ( 'linked' === $mode ? $item_id < 1 : 0 !== $item_id ) || $version_id < 1 ) {
			return self::error( 'resource_library_binding_invalid', 'A course, attachment, Library item, and version are required.', 400 );
		}
		if ( true !== self::transaction_active( $wpdb ) ) {
			return self::error( 'resource_library_binding_transaction_required', 'Library resource binding requires the caller transaction.', 503 );
		}
		$facts = self::held_facts( $item_id, $version_id, $held );
		if ( is_wp_error( $facts ) ) {
			return $facts;
		}
		$version = $facts['version'];
		if ( 'owned' === $mode && ( 'main' !== ( $version['version_role'] ?? null ) || ! IARF_LMS_Media_Source_Writer::is_nonvideo_document_version( $version ) ) ) return self::error( 'resource_library_copy_version_invalid', 'The staged copy is not a canonical main document.', 503 );
		$version_language = $version['language_code'] ?? 'und';
		$language = IARF_LMS_Language_Registry::normalize_language( '' === $version_language ? 'und' : $version_language );
		if ( 'und' === $language ) {
			// A file's declared language wins; an undeclared file inherits its
			// already-locked item metadata without changing either Library row.
			$item_language = 'owned' === $mode ? $source_language : ( $facts['item']['language_code'] ?? null );
			$fallback = is_string( $item_language ) ? IARF_LMS_Language_Registry::normalize_language( $item_language ) : '';
			if ( is_string( $fallback ) && '' !== $fallback ) {
				$language = $fallback;
			}
		}
		$timeline = sanitize_key( $version['timeline_group'] ?? 'original' ) ?: 'original';
		if ( ! is_string( $language ) || '' === $language || strlen( $timeline ) > 64 ) {
			return self::error( 'resource_library_version_metadata_invalid', 'The selected Library version has invalid language or timeline metadata.', 409 );
		}

		$attachment = self::read_attachment( $attachment_id, $course_id );
		if ( is_wp_error( $attachment ) ) {
			return $attachment;
		}
		if ( ! is_array( $attachment )
			|| ! self::id_matches( $attachment['id'] ?? null, $attachment_id )
			|| ! self::id_matches( $attachment['course_id'] ?? null, $course_id )
			|| ! self::id_matches( $attachment['library_item_id'] ?? null, $item_id )
			|| $mode !== ( $attachment['library_sync_mode'] ?? null ) ) {
			return self::error( 'resource_library_attachment_mismatch', 'The saved resource no longer points to the selected linked Library item.', 409 );
		}

		$tracks = self::read_main_tracks( $course_id, $attachment_id );
		if ( is_wp_error( $tracks ) ) {
			return $tracks;
		}
		if ( count( $tracks ) > 1 ) {
			return self::error( 'resource_library_track_ambiguous', 'The resource has more than one logical main track.', 409 );
		}

		$version_hash = strtolower( (string) ( $version['source_hash'] ?? '' ) );
		$track_data = array(
			'language_code' => $language,
			'timeline_group' => $timeline,
			'readiness_status' => 'ready',
			'is_default' => 1,
			'source_hash' => preg_match( '/^[a-f0-9]{64}$/', $version_hash ) ? $version_hash : '',
		);
		if ( empty( $tracks ) ) {
			$track_data = array_merge(
				array(
					'course_id' => $course_id,
					'entity_type' => 'attachment',
					'entity_id' => $attachment_id,
					'role' => 'main',
					'dub_mode' => '',
					'label' => '',
					'sort_order' => 0,
					'announce_on_publish' => 1,
				),
				$track_data
			);
			$track_data += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
			$saved = $wpdb->insert( $wpdb->prefix . 'iarf_lms_media_tracks', $track_data );
			$last_error = $wpdb->last_error ?? null;
			if ( false === $saved || ! is_string( $last_error ) || '' !== $last_error ) {
				return self::error( 'resource_library_track_save_failed', 'The resource main track could not be created.', 500 );
			}
			$track_id = (int) ( $wpdb->insert_id ?? 0 );
			if ( $track_id < 1 ) {
				return self::error( 'resource_library_track_save_failed', 'The resource main track could not be confirmed.', 500 );
			}
		} else {
			$existing = $tracks[0];
			$track_id_value = $existing['id'] ?? null;
			$track_id = is_int( $track_id_value ) ? $track_id_value : ( is_string( $track_id_value ) && preg_match( '/\A[1-9][0-9]*\z/', $track_id_value ) ? (int) $track_id_value : 0 );
			if ( $track_id < 1
				|| ! self::id_matches( $track_id_value, $track_id )
				|| ! self::id_matches( $existing['course_id'] ?? null, $course_id )
				|| 'attachment' !== ( $existing['entity_type'] ?? null )
				|| ! self::id_matches( $existing['entity_id'] ?? null, $attachment_id )
				|| 'main' !== ( $existing['role'] ?? null ) ) {
				return self::error( 'resource_library_track_read_failed', 'The resource main track could not be confirmed.', 503 );
			}
			$track_data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
			$updated = $wpdb->update(
				$wpdb->prefix . 'iarf_lms_media_tracks',
				$track_data,
				array( 'id' => $track_id, 'course_id' => $course_id )
			);
			$last_error = $wpdb->last_error ?? null;
			if ( false === $updated || ! is_string( $last_error ) || '' !== $last_error ) {
				return self::error( 'resource_library_track_save_failed', 'The resource main track could not be updated.', 500 );
			}
		}

		$replaced = IARF_LMS_Media_Source_Writer::replace(
			$track_id,
			array( array( 'library_version_id' => $version_id, 'readiness_status' => 'ready', 'is_default' => 1 ) ),
			'main',
			$language,
			$timeline,
			'attachment',
			'',
			array( $version_id => $facts )
		);
		if ( is_wp_error( $replaced ) ) {
			return $replaced;
		}

		$readback = self::read_binding_source( $track_id, $course_id, $attachment_id );
		if ( is_wp_error( $readback ) ) {
			return $readback;
		}
		if ( 1 !== count( $readback ) ) {
			return self::error( 'resource_library_binding_readback_failed', 'The saved resource main source could not be confirmed.', 503 );
		}
		$saved = $readback[0];
		if ( ! self::id_matches( $saved['id'] ?? null, $track_id )
			|| ! self::id_matches( $saved['course_id'] ?? null, $course_id )
			|| 'attachment' !== ( $saved['entity_type'] ?? null )
			|| ! self::id_matches( $saved['entity_id'] ?? null, $attachment_id )
			|| 'main' !== ( $saved['role'] ?? null )
			|| $language !== ( $saved['language_code'] ?? null )
			|| $timeline !== ( $saved['timeline_group'] ?? null )
			|| 'ready' !== ( $saved['readiness_status'] ?? null )
			|| 1 !== (int) ( $saved['is_default'] ?? 0 )
			|| ! self::id_matches( $saved['library_version_id'] ?? null, $version_id )
			|| 'ready' !== ( $saved['source_readiness_status'] ?? null )
			|| 1 !== (int) ( $saved['source_is_default'] ?? 0 ) ) {
			return self::error( 'resource_library_binding_readback_failed', 'The selected Library version was not saved as the ready main source.', 503 );
		}
		return true;
	}

	/** Resolve and validate the one locked version/item pair. */
	private static function held_facts( int $item_id, int $version_id, array $held ) {
		$facts = $held[ $version_id ] ?? null;
		if ( ! is_array( $facts ) || ! isset( $facts['version'] ) || ! is_array( $facts['version'] ) ) {
			return self::error( 'resource_library_version_not_found', 'The selected Library version was not locked.', 404 );
		}
		$version = $facts['version'];
		$item = $facts['item'] ?? null;
		$role = sanitize_key( $version['version_role'] ?? 'main' );
		if ( ! self::id_matches( $version['id'] ?? null, $version_id )
			|| ! self::id_matches( $version['item_id'] ?? null, $item_id )
			|| ( $item_id > 0 ? ( ! is_array( $item ) || ! self::id_matches( $item['id'] ?? null, $item_id ) ) : null !== $item ) ) {
			return self::error( 'resource_library_version_mismatch', 'The selected Library version does not belong to the requested item.', 409 );
		}
		if ( 'ready' !== ( $version['readiness_status'] ?? null ) ) {
			return self::error( 'resource_library_version_not_ready', 'The selected Library version is not ready.', 409 );
		}
		if ( ! in_array( $role, array( 'main', 'translated_document' ), true )
			|| ( 'translated_document' === $role && ! IARF_LMS_Media_Source_Writer::is_nonvideo_document_version( $version ) ) ) {
			return self::error( 'resource_library_version_role_invalid', 'The selected Library version is not a supported primary resource.', 409 );
		}
		return $facts;
	}

	/** Check the transaction without taking or ending ownership. */
	private static function transaction_active( $database ) {
		return ( new IARF_Database_Transaction_Control( $database ) )->transaction_state();
	}

	/** Read one row and reject driver errors or malformed results. */
	private static function read_attachment( int $attachment_id, int $course_id ) {
		global $wpdb;
		try {
			$row = $wpdb->get_row( $wpdb->prepare(
				'SELECT id,course_id,library_item_id,library_sync_mode FROM %i WHERE id=%d AND course_id=%d FOR UPDATE',
				$wpdb->prefix . 'iarf_lms_attachments',
				$attachment_id,
				$course_id
			), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed relationship query uses its exact attachment and course identifiers.
			$last_error = $wpdb->last_error ?? null;
			if ( ! is_string( $last_error ) || '' !== $last_error ) {
				return self::error( 'resource_library_attachment_read_failed', 'The saved resource relationship could not be checked.', 503 );
			}
			if ( null === $row ) {
				return null;
			}
			if ( ! is_array( $row ) ) {
				return self::error( 'resource_library_attachment_read_failed', 'The saved resource relationship could not be checked.', 503 );
			}
			return $row;
		} catch ( Throwable $error ) {
			return self::error( 'resource_library_attachment_read_failed', 'The saved resource relationship could not be checked.', 503 );
		}
	}

	/** Read and validate the exact locked logical main-track set. */
	private static function read_main_tracks( int $course_id, int $attachment_id ) {
		global $wpdb;
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT * FROM %i WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND role=%s FOR UPDATE',
				$wpdb->prefix . 'iarf_lms_media_tracks',
				$course_id,
				'attachment',
				$attachment_id,
				'main'
			), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed relationship query selects only the exact attachment main tracks.
			$last_error = $wpdb->last_error ?? null;
			if ( ! is_string( $last_error ) || '' !== $last_error || ! is_array( $rows ) ) {
				return self::error( 'resource_library_track_read_failed', 'The resource main track could not be checked.', 503 );
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return self::error( 'resource_library_track_read_failed', 'The resource main track could not be checked.', 503 );
				}
			}
			return $rows;
		} catch ( Throwable $error ) {
			return self::error( 'resource_library_track_read_failed', 'The resource main track could not be checked.', 503 );
		}
	}

	/** Read back the one ready selected source and its exact track relationship. */
	private static function read_binding_source( int $track_id, int $course_id, int $attachment_id ) {
		global $wpdb;
		try {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT t.id,t.course_id,t.entity_type,t.entity_id,t.role,t.language_code,t.timeline_group,t.readiness_status,t.is_default,s.library_version_id,s.readiness_status AS source_readiness_status,s.is_default AS source_is_default FROM %i t INNER JOIN %i s ON s.track_id=t.id WHERE t.id=%d AND t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d AND t.role=%s',
				$wpdb->prefix . 'iarf_lms_media_tracks',
				$wpdb->prefix . 'iarf_lms_media_sources',
				$track_id,
				$course_id,
				'attachment',
				$attachment_id,
				'main'
			), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed relationship query confirms one exact track/source pair.
			$last_error = $wpdb->last_error ?? null;
			if ( ! is_string( $last_error ) || '' !== $last_error || ! is_array( $rows ) ) {
				return self::error( 'resource_library_binding_readback_failed', 'The saved resource main source could not be confirmed.', 503 );
			}
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					return self::error( 'resource_library_binding_readback_failed', 'The saved resource main source could not be confirmed.', 503 );
				}
			}
			return $rows;
		} catch ( Throwable $error ) {
			return self::error( 'resource_library_binding_readback_failed', 'The saved resource main source could not be confirmed.', 503 );
		}
	}

	/** Build one finite binding failure. */
	private static function error( string $code, string $message, int $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/** Accept only a canonical positive integer from wpdb or the Library DTO. */
	private static function id_matches( $candidate, int $expected ): bool {
		return ( is_int( $candidate ) && $candidate === $expected )
			|| ( is_string( $candidate ) && (string) $expected === $candidate );
	}
}
