<?php
/**
 * Version-bound assigned reading starts. Stored records never contain delivery URLs.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Validates assignments and asks Library to authorize every delivered target. */
final class IARF_LMS_Resource_Reading_Start_Service {
	/** Validate the deliberately small write contract. */
	public static function normalize_input( $entries ) {
		return self::validate_entries( $entries, false );
	}

	/** Decode persisted canonical records without repairing corrupt data. */
	public static function decode( $stored ) {
		if ( null === $stored || '' === $stored ) {
			return array();
		}
		if ( is_string( $stored ) ) {
			if ( '[' !== substr( ltrim( $stored ), 0, 1 ) ) {
				return self::error( 'invalid_reading_starts', 'Stored reading starts must be a JSON list.' );
			}
			$stored = json_decode( $stored, true );
			if ( JSON_ERROR_NONE !== json_last_error() ) {
				return self::error( 'invalid_reading_starts', 'Stored reading starts are not valid JSON.' );
			}
		}
		return self::validate_entries( $stored, true );
	}

	/** Project validated stored selections onto the minimal write contract. */
	public static function writable_input( $stored ) {
		$entries = self::decode( $stored );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}
		$fields = array_flip( array( 'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint' ) );
		return array_map( static function ( array $entry ) use ( $fields ): array {
			return array_intersect_key( $entry, $fields );
		}, $entries );
	}

	/** Encode validated records, retaining null for an unassigned resource. */
	public static function encode( array $entries ) {
		$entries = self::validate_entries( $entries, true );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}
		if ( ! $entries ) {
			return null;
		}
		$json = wp_json_encode( $entries );
		return is_string( $json ) ? $json : self::error( 'invalid_reading_starts', 'Reading starts could not be encoded.' );
	}

	/** Resolve untrusted identifiers to exact, authorized Library selections. */
	public static function resolve_for_write( $entries, array $attachment, int $course_id ) {
		$entries = self::normalize_input( $entries );
		if ( is_wp_error( $entries ) || ! $entries ) {
			return $entries;
		}
		$navigation = self::navigation();
		if ( is_wp_error( $navigation ) ) {
			return $navigation;
		}
		$resolved = array();
		foreach ( $entries as $entry ) {
			$membership = self::membership( $entry['version_id'], $attachment, $course_id );
			if ( is_wp_error( $membership ) ) {
				return $membership;
			}
			$selection = $navigation->resolve_selection( $entry['version_id'], $entry['toc_entry_id'], $entry['toc_revision'], $entry['source_fingerprint'], $course_id );
			$selection = self::canonical_selection( $selection, $entry['version_id'] );
			if ( is_wp_error( $selection ) ) {
				return $selection;
			}
			foreach ( $entry as $key => $value ) {
				if ( $selection[ $key ] !== $value ) {
					return self::error( 'reading_start_selection_mismatch', 'The Library selection changed during validation.', 409 );
				}
			}
			if ( isset( $membership['file_type'] ) && $membership['file_type'] !== $selection['target']['type'] ) {
				return self::error( 'reading_start_format_mismatch', 'The selected document format changed.', 409 );
			}
			$resolved[] = $selection;
		}
		return $resolved;
	}

	/** Revalidate an original private selection, then rebind only through Library navigation. */
	public static function rebind_for_copy( $entries, int $source_id, int $staged_id, int $course_id ) {
		$entries = self::normalize_input( $entries );
		if ( is_wp_error( $entries ) || ! $entries ) return $entries;
		if ( 1 !== count( $entries ) || $entries[0]['version_id'] !== $source_id ) return self::error( 'private_copy_reading_start_mismatch', 'A private copy reading start must select only its exact source version.' );
		$navigation = self::navigation();
		if ( is_wp_error( $navigation ) ) return $navigation;
		if ( ! is_callable( array( $navigation, 'resolve_selection' ) ) || ! is_callable( array( $navigation, 'rebind_selection' ) ) ) return self::error( 'library_navigation_unavailable', 'The Library navigation service is incompatible.', 503 );
		$entry = $entries[0];
		$selection = self::canonical_selection( $navigation->resolve_selection( $source_id, $entry['toc_entry_id'], $entry['toc_revision'], $entry['source_fingerprint'], $course_id ), $source_id );
		if ( is_wp_error( $selection ) ) return $selection;
		foreach ( $entry as $key => $value ) {
			if ( $selection[ $key ] !== $value ) return self::error( 'reading_start_selection_mismatch', 'The Library selection changed during validation.', 409 );
		}
		$rebound = self::canonical_selection( $navigation->rebind_selection( $selection, $staged_id, $course_id ), $staged_id );
		return is_wp_error( $rebound ) ? $rebound : self::writable_input( array( $rebound ) );
	}

	/** Rebind owned source selections to the exact delivery version at publication. */
	public static function finalize_for_publication( $entries, array $attachment, array $media_tracks, int $course_id ) {
		$entries = self::decode( $entries );
		if ( is_wp_error( $entries ) || ! $entries ) {
			return $entries;
		}
		$navigation = self::navigation();
		if ( is_wp_error( $navigation ) ) {
			return $navigation;
		}
		$finalized = array();
		foreach ( $entries as $entry ) {
			$membership = self::membership( $entry['version_id'], $attachment, $course_id );
			if ( is_wp_error( $membership ) ) {
				return $membership;
			}
			if ( isset( $membership['file_type'] ) && $membership['file_type'] !== $entry['target']['type'] ) {
				return self::error( 'reading_start_format_mismatch', 'The selected document format changed.', 409 );
			}
			if ( 'owned_source' === $membership['kind'] || 'owned_projection' === $membership['kind'] ) {
				if ( ! self::snapshot_has_source( $media_tracks, $attachment, $course_id, $membership['source_version_id'] ) ) {
					return self::error( 'reading_start_source_not_published', 'The selected source is absent from the publication media tracks.', 409 );
				}
				$delivery = self::projection( (int) ( $attachment['library_item_id'] ?? 0 ), $membership['source_version_id'], $course_id );
				if ( is_wp_error( $delivery ) ) {
					return $delivery;
				}
				if ( $entry['version_id'] !== $delivery ) {
					$selection = $navigation->rebind_selection( $entry, $delivery, $course_id );
					$entry = self::canonical_selection( $selection, $delivery );
					if ( is_wp_error( $entry ) ) {
						return $entry;
					}
				}
			}
			$approved = $navigation->approved_selection_path( $entry, $course_id );
			if ( is_wp_error( $approved ) ) {
				return $approved;
			}
			if ( ! self::valid_approval( $approved ) ) {
				return self::error( 'reading_start_unavailable', 'The selected reading start is unavailable.', 409 );
			}
			$finalized[] = $entry;
		}
		return self::validate_entries( $finalized, true );
	}

	/** Hydrate only the requested version; failed assignments never open at page one. */
	public static function hydrate_for_version( $entries, int $version_id, int $course_id = 0, array $attachment = array(), array $media_tracks = array() ) {
		$entries = self::decode( $entries );
		if ( is_wp_error( $entries ) ) {
			return $entries;
		}
		foreach ( $entries as $entry ) {
			if ( $version_id !== $entry['version_id'] ) {
				continue;
			}
			$navigation = self::navigation();
			$approved = is_wp_error( $navigation ) ? $navigation : $navigation->approved_selection_path( $entry, $course_id );
			if ( is_wp_error( $approved ) || ! self::valid_approval( $approved ) ) {
				return array( 'reader_path' => null, 'label' => $entry['label'], 'review_required' => true, 'status' => 'needs_review' );
			}
			return array( 'reader_path' => $approved['reader_path'], 'label' => $approved['label'], 'review_required' => (bool) $approved['review_required'], 'status' => 'assigned' );
		}
		// Working resources retain their staged source pin after publication.
		// Resolve only this material's exact ready source through Library's
		// authorized projection; another edition never inherits its assignment.
		if ( $course_id > 0 && (int) ( $attachment['id'] ?? 0 ) > 0
			&& (int) ( $attachment['library_item_id'] ?? 0 ) > 0
			&& (int) ( $attachment['course_id'] ?? $course_id ) === $course_id
			&& 'owned' === ( $attachment['library_sync_mode'] ?? 'owned' ) ) {
			foreach ( $entries as $entry ) {
				if ( ! self::snapshot_has_source( $media_tracks, $attachment, $course_id, $entry['version_id'] ) ) {
					continue;
				}
				$delivery = self::projection( (int) $attachment['library_item_id'], $entry['version_id'], $course_id );
				if ( is_wp_error( $delivery ) ) {
					return array( 'reader_path' => null, 'label' => $entry['label'], 'review_required' => true, 'status' => 'needs_review' );
				}
				if ( $version_id !== $delivery ) {
					continue;
				}
				$navigation = self::navigation();
				$selection = is_wp_error( $navigation ) || ! is_callable( array( $navigation, 'rebind_selection' ) )
					? self::error( 'library_navigation_unavailable', 'The Library navigation service is unavailable.', 503 )
					: self::canonical_selection( $navigation->rebind_selection( $entry, $delivery, $course_id ), $delivery );
				if ( is_wp_error( $selection ) ) {
					return array( 'reader_path' => null, 'label' => $entry['label'], 'review_required' => true, 'status' => 'needs_review' );
				}
				return self::hydrate_for_version( array( $selection ), $version_id, $course_id );
			}
		}
		return array( 'reader_path' => null, 'label' => '', 'review_required' => false, 'status' => 'whole_document' );
	}

	/** Validate either the input schema or the persisted schema, with no coercion. */
	private static function validate_entries( $entries, bool $canonical ) {
		if ( ! is_array( $entries ) || array_values( $entries ) !== $entries || count( $entries ) > 20 ) {
			return self::error( 'invalid_reading_starts', 'Reading starts must be a list of at most 20 selections.' );
		}
		$fields = array( 'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint' );
		if ( $canonical ) {
			$fields = array_merge( $fields, array( 'label', 'target', 'source_kind' ) );
		}
		$seen = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || count( $entry ) !== count( $fields ) || array_diff( $fields, array_keys( $entry ) ) ) {
				return self::error( 'invalid_reading_start', 'Each reading start must contain exactly the supported fields.' );
			}
			if ( ! is_int( $entry['version_id'] ) || $entry['version_id'] < 1 || isset( $seen[ $entry['version_id'] ] ) ) {
				return self::error( 'invalid_reading_start_version', 'Each reading start requires a unique positive integer version_id.' );
			}
			foreach ( array( 'toc_entry_id' => '/\Atoc_[a-f0-9]{24}\z/', 'toc_revision' => '/\A[a-f0-9]{64}\z/', 'source_fingerprint' => '/\A[a-f0-9]{64}\z/' ) as $key => $pattern ) {
				if ( ! is_string( $entry[ $key ] ) || 1 !== preg_match( $pattern, $entry[ $key ] ) ) {
					return self::error( 'invalid_reading_start', 'A reading start identifier or fingerprint is invalid.' );
				}
			}
			if ( $canonical && ( ! is_string( $entry['label'] ) || ! in_array( $entry['source_kind'], array( 'manual', 'pdf_agent', 'pdf_outline', 'epub3_nav', 'epub2_ncx' ), true ) || ! self::valid_target( $entry['target'] ) ) ) {
				return self::error( 'invalid_reading_start_target', 'The stored reading target is invalid.' );
			}
			$seen[ $entry['version_id'] ] = true;
		}
		return $entries;
	}

	/** Check persisted target syntax without accessing a document. */
	private static function valid_target( $target ): bool {
		if ( ! is_array( $target ) ) {
			return false;
		}
		if ( 'pdf' === ( $target['type'] ?? null ) ) {
			$valid = ! array_diff( array_keys( $target ), array( 'type', 'page', 'page_label' ) ) && isset( $target['page'] ) && is_int( $target['page'] ) && $target['page'] > 0 && ( ! array_key_exists( 'page_label', $target ) || is_string( $target['page_label'] ) );
			return $valid && self::library_target_unchanged( $target );
		}
		if ( 'epub' !== ( $target['type'] ?? null ) || count( $target ) !== 2 || ! isset( $target['href'] ) || ! is_string( $target['href'] ) || '' === $target['href'] ) {
			return false;
		}
		$href = $target['href'];
		if ( strlen( $href ) > 2048 || preg_match( '/[\x00-\x1f\x7f\\\\]/', $href ) || '/' === $href[0] || preg_match( '/\A[a-z][a-z0-9+.-]*:/i', $href ) ) {
			return false;
		}
		return self::library_target_unchanged( $target );
	}

	/** Library owns canonical package paths and page-label normalization. */
	private static function library_target_unchanged( array $target ): bool {
		if ( class_exists( 'Free_Library_Version_TOC_Service' ) ) {
			$canonical = ( new Free_Library_Version_TOC_Service() )->canonicalize_entries( array( array( 'id' => 'toc_' . str_repeat( '0', 24 ), 'label' => 'Reading start', 'target' => $target ) ) );
			return is_array( $canonical ) && isset( $canonical[0]['target'] ) && $target === $canonical[0]['target'];
		}
		// Library remains the authority for package-relative paths, queries, and fragments.
		// This fallback is syntax-only; every use still requires fresh Library approval.
		return true;
	}

	/** Strip request-scoped paths from a trusted navigation DTO, then validate it. */
	private static function canonical_selection( $selection, int $version_id ) {
		if ( is_wp_error( $selection ) ) {
			return $selection;
		}
		if ( ! is_array( $selection ) || ( $selection['version_id'] ?? null ) !== $version_id ) {
			return self::error( 'reading_start_selection_mismatch', 'The Library returned a different document version.', 409 );
		}
		$canonical = array_intersect_key( $selection, array_flip( array( 'version_id', 'toc_entry_id', 'toc_revision', 'source_fingerprint', 'label', 'target', 'source_kind' ) ) );
		$validated = self::validate_entries( array( $canonical ), true );
		return is_wp_error( $validated ) ? $validated : $validated[0];
	}

	/** Obtain Library navigation only when there is a selection to authorize. */
	private static function navigation() {
		if ( ! class_exists( 'Free_Library_Version_Navigation_Service' ) ) {
			return self::error( 'library_navigation_unavailable', 'The Library navigation service is unavailable.', 503 );
		}
		return new Free_Library_Version_Navigation_Service();
	}

	/** An approval must carry an authorized path and explicit freshness metadata. */
	private static function valid_approval( $approved ): bool {
		return is_array( $approved ) && isset( $approved['reader_path'], $approved['label'], $approved['review_required'] ) && is_string( $approved['reader_path'] ) && '' !== $approved['reader_path'] && is_string( $approved['label'] ) && is_bool( $approved['review_required'] );
	}

	/** Prove membership in this resource before asking Library to resolve a target. */
	private static function membership( int $version_id, array $attachment, int $course_id ) {
		if ( $course_id < 1 || ( isset( $attachment['course_id'] ) && (int) $attachment['course_id'] !== $course_id ) ) {
			return self::error( 'reading_start_course_mismatch', 'The material does not belong to this course.', 403 );
		}
		$options = $attachment['document_options'] ?? array();
		if ( is_string( $options ) && '' !== $options ) {
			$options = json_decode( $options, true );
		}
		if ( null === $options || '' === $options ) {
			$options = array();
		}
		if ( ! is_array( $options ) || array_values( $options ) !== $options ) {
			return self::error( 'invalid_document_options', 'Stored document alternatives are invalid.', 409 );
		}
		$requests = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || (int) ( $option['library_item_id'] ?? 0 ) < 1 || ! is_array( $option['version_ids'] ?? null ) ) {
				return self::error( 'invalid_document_options', 'Stored document alternatives are invalid.', 409 );
			}
			$requests[] = array( 'item_id' => (int) $option['library_item_id'], 'pins' => $option['version_ids'], 'kind' => 'alternative' );
		}
		$item_id = (int) ( $attachment['library_item_id'] ?? 0 );
		$owned = 'linked' !== ( $attachment['library_sync_mode'] ?? 'owned' );
		if ( ! $owned && $item_id > 0 ) {
			$requests[] = array( 'item_id' => $item_id, 'pins' => array(), 'kind' => 'linked' );
		}
		foreach ( $requests as $request ) {
			if ( $request['pins'] && ! in_array( $version_id, $request['pins'], true ) ) {
				continue;
			}
			if ( ! class_exists( 'Free_Library_Document_Resource_Service' ) ) {
				return self::error( 'library_document_service_unavailable', 'The Library document service is unavailable.', 503 );
			}
			$descriptor = Free_Library_Document_Resource_Service::describe( $request['item_id'], get_current_user_id(), $request['pins'], 'view' );
			if ( is_wp_error( $descriptor ) ) {
				continue;
			}
			if ( ! is_array( $descriptor ) || (int) ( $descriptor['item_id'] ?? 0 ) !== $request['item_id'] ) {
				return self::error( 'library_descriptor_mismatch', 'The Library descriptor did not match the requested item.', 502 );
			}
			foreach ( (array) ( $descriptor['versions'] ?? array() ) as $version ) {
				$version = (array) $version;
				if ( $version_id === (int) ( $version['id'] ?? 0 ) && in_array( $version['file_type'] ?? '', array( 'pdf', 'epub' ), true ) ) {
					return array( 'kind' => $request['kind'], 'file_type' => $version['file_type'] );
				}
			}
		}
		if ( $owned ) {
			$sources = self::owned_sources( $attachment, $course_id );
			if ( is_wp_error( $sources ) ) {
				return $sources;
			}
			if ( in_array( $version_id, $sources, true ) ) {
				return array( 'kind' => 'owned_source', 'source_version_id' => $version_id );
			}
			foreach ( $sources as $source ) {
				$projection = self::projection( $item_id, $source, $course_id );
				if ( is_wp_error( $projection ) ) {
					$data = $projection->get_error_data();
					if ( is_array( $data ) && (int) ( $data['status'] ?? 0 ) >= 500 ) {
						return $projection;
					}
					continue;
				}
				if ( $projection === $version_id ) {
					return array( 'kind' => 'owned_projection', 'source_version_id' => $source );
				}
			}
		}
		return self::error( 'reading_start_version_not_member', 'The selected version is not a ready document of this material.', 403 );
	}

	/** Query only sources of this exact course attachment; SQL errors fail closed. */
	private static function owned_sources( array $attachment, int $course_id ) {
		global $wpdb;
		if ( (int) ( $attachment['id'] ?? 0 ) < 1 || ! is_object( $wpdb ) ) {
			return self::error( 'reading_start_version_not_member', 'The material has no canonical media source.', 403 );
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT s.library_version_id FROM {$wpdb->prefix}iarf_lms_media_sources s
				INNER JOIN {$wpdb->prefix}iarf_lms_media_tracks t ON t.id = s.track_id
				INNER JOIN {$wpdb->prefix}iarf_lms_attachments a ON a.id = t.entity_id AND a.course_id = t.course_id
				INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id = s.library_version_id
				WHERE t.course_id = %d AND t.entity_type = 'attachment' AND t.entity_id = %d
				AND t.role = 'main' AND t.readiness_status = 'ready' AND s.readiness_status = 'ready'
				AND v.readiness_status = 'ready' AND v.version_role IN ('main','translated_document')",
				$course_id,
				(int) $attachment['id']
			),
			ARRAY_A
		);
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'reading_start_database_error', 'Reading-start membership could not be checked.', 503 );
		}
		return array_values( array_unique( array_map( 'intval', array_column( $rows, 'library_version_id' ) ) ) );
	}

	/** Library owns the exact ready projection lookup and its course authority. */
	private static function projection( int $item_id, int $source_id, int $course_id ) {
		if ( $item_id < 1 || $source_id < 1 ) {
			return self::error( 'reading_start_projection_missing', 'The reading start has no exact published document projection.', 409 );
		}
		if ( ! class_exists( 'Free_Library_Document_Resource_Service' ) || ! is_callable( array( 'Free_Library_Document_Resource_Service', 'resolve_projected_version' ) ) ) {
			return self::error( 'library_projection_service_unavailable', 'The Library projection service is unavailable.', 503 );
		}
		$version_id = Free_Library_Document_Resource_Service::resolve_projected_version( $item_id, $source_id, $course_id );
		if ( is_wp_error( $version_id ) ) {
			return $version_id;
		}
		return is_int( $version_id ) && $version_id > 0 ? $version_id : self::error( 'reading_start_projection_invalid', 'The Library returned an invalid document projection.', 502 );
	}

	/** The publication snapshot must retain the same scoped main source. */
	private static function snapshot_has_source( array $tracks, array $attachment, int $course_id, int $version_id ): bool {
		foreach ( $tracks as $track ) {
			$track = (array) $track;
			if ( (int) ( $track['course_id'] ?? 0 ) !== $course_id || 'attachment' !== ( $track['entity_type'] ?? '' ) || (int) ( $track['entity_id'] ?? 0 ) !== (int) ( $attachment['id'] ?? 0 ) || 'main' !== ( $track['role'] ?? '' ) || 'ready' !== ( $track['readiness_status'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $track['sources'] ?? array() ) as $source ) {
				$source = (array) $source;
				if ( $version_id === (int) ( $source['library_version_id'] ?? 0 ) && 'ready' === ( $source['readiness_status'] ?? '' ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Create a stable boundary error without including document or SQL details. */
	private static function error( string $code, string $message, int $status = 400 ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
