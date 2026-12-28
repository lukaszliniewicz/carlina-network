<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-language-registry.php';

/** Read-only validation and delivery summary for a bounded session upload plan. */
final class IARF_LMS_Session_Delivery_Preflight {
	const MAX_FILES = 50;
	const MAX_DOCUMENT_BYTES = 104857600;
	const MAX_SUBTITLE_BYTES = 2097152;

	/** Inspect declarations and current source/localization/media evidence without mutating it. */
	public static function inspect( array $context, array $manifest ) {
		$validated_context = self::validate_context( $context );
		if ( is_wp_error( $validated_context ) ) return $validated_context;
		$validated_manifest = self::validate_manifest( $manifest );
		if ( is_wp_error( $validated_manifest ) ) return $validated_manifest;

		$course = $validated_context['course'];
		if ( $validated_manifest['expected_revision'] !== $course['content_revision'] ) {
			return self::error( 'course_revision_conflict', 409, [ 'current_revision' => $course['content_revision'] ] );
		}

		$requested_syllabus_id = $validated_manifest['syllabus_id'];
		if ( ! isset( $validated_context['syllabus_by_id'][ $requested_syllabus_id ] ) ) {
			return self::error( 'session_delivery_syllabus_not_found', 404 );
		}
		$requested_row = $validated_context['syllabus_by_id'][ $requested_syllabus_id ];
		$parent_id = self::positive_integer( $requested_row['parent_id'] ?? 0 );
		$media_owner_id = $parent_id > 0 ? $parent_id : $requested_syllabus_id;
		if ( ! isset( $validated_context['syllabus_by_id'][ $media_owner_id ] ) ) {
			return self::error( 'session_delivery_context_invalid', 500 );
		}
		$media_owner_has_occurrences = false;
		foreach ( $validated_context['syllabus_by_id'] as $syllabus_row ) {
			if ( self::positive_integer( $syllabus_row['parent_id'] ?? 0 ) === $media_owner_id ) {
				$media_owner_has_occurrences = true;
				break;
			}
		}

		$files = self::normalize_files( $validated_manifest['files'], $requested_syllabus_id, $media_owner_id );
		if ( is_wp_error( $files ) ) return $files;

		$blockers = [];
		$warnings = [];
		$declared_languages = $validated_context['languages_by_code'];
		$requested_languages = [ $validated_context['source_language'] => true ];
		$next_actions = [];
		$has_media_declaration = false;

		foreach ( $files as &$file ) {
			$file['upload_valid'] = true;
			$language = $file['language'];
			$requested_languages[ $language ] = true;
			$file['declared_language'] = isset( $declared_languages[ $language ] ) || $language === $validated_context['source_language'];
			if ( ! $file['declared_language'] && $language !== $validated_context['source_language'] ) {
				$blockers[] = self::blocker( 'target_language_not_declared', 'upload', [ 'file_key' => $file['key'], 'language' => $language ] );
				$next_actions[] = 'declare_language';
				$file['upload_valid'] = false;
			}

			$name_is_safe = self::safe_file_name( $file['file_name'] );
			if ( ! $name_is_safe ) {
				$file['suggested_file_name'] = self::suggested_file_name( $file, $file['index'] );
				$blockers[] = self::blocker( 'unsafe_file_name', 'upload', [ 'file_key' => $file['key'], 'suggested_file_name' => $file['suggested_file_name'] ] );
				$file['upload_valid'] = false;
			} else {
				$file['safe_file_name'] = $file['file_name'];
			}

			$file['constraints'] = self::file_constraints( $file );
			$type_is_valid = self::valid_type_for_role( $file['role'], $file['file_type'] );
			if ( ! $type_is_valid ) {
				$blockers[] = self::blocker( 'unsupported_file_type', 'upload', [ 'file_key' => $file['key'], 'role' => $file['role'] ] );
				$file['upload_valid'] = false;
			} elseif ( isset( $file['constraints']['max_file_size_bytes'] ) && $file['file_size'] > $file['constraints']['max_file_size_bytes'] ) {
				$blockers[] = self::blocker( 'file_size_limit_exceeded', 'upload', [ 'file_key' => $file['key'], 'max_file_size_bytes' => $file['constraints']['max_file_size_bytes'] ] );
				$file['upload_valid'] = false;
			}

			if ( in_array( $file['role'], [ 'main', 'dub' ], true ) ) {
				$has_media_declaration = true;
				$warnings[] = self::warning( 'provider_validation_required', [ 'file_key' => $file['key'] ] );
				$next_actions[] = 'start_drive_upload';
			} elseif ( 'subtitle' === $file['role'] ) {
				$has_media_declaration = true;
				$next_actions[] = 'start_drive_upload';
			} else {
				$next_actions[] = 'prepare_upload';
			}
		}
		unset( $file );

		self::check_caption_timing( $files, $blockers, $warnings );
		if ( $has_media_declaration || $files ) {
			$warnings[] = self::warning( 'declared_file_metadata_does_not_prove_bytes_or_provenance' );
		}

		$media = self::ready_media_coverage( $validated_context['media_tracks'], $media_owner_id, $validated_context['source_language'] );
		$planned = self::planned_media_coverage( $files, $media['youtube_main_refs'], $warnings );
		$requested_combinations = self::requested_media_combinations( $files, $media, $validated_context['source_language'] );
		$language_rows = self::language_responses(
			$validated_context,
			$requested_languages,
			$media,
			$planned,
			$requested_combinations['by_language']
		);

		$metadata_destinations = self::metadata_destinations( $files, $validated_context['source_language'] );
		foreach ( $metadata_destinations as $language => $entities ) {
			if ( ! isset( $declared_languages[ $language ] ) ) continue;
			foreach ( $entities as $entity_id => $roles ) {
				$metadata = self::metadata_status( $validated_context, $language, (int) $entity_id );
				if ( ! $metadata['ready'] ) {
					$blockers[] = self::blocker( 'translation_metadata_incomplete', 'publish', [
						'language' => $language,
						'entity_type' => 'syllabus',
						'entity_id' => (int) $entity_id,
						'missing_fields' => $metadata['missing_fields'],
						'reasons' => $metadata['reasons'],
						'roles' => array_values( $roles ),
					] );
					$next_actions[] = 'translate_metadata';
				}
			}
		}

		$publish_blockers = self::selected_session_publish_blockers(
			$validated_context,
			$media_owner_id,
			$declared_languages,
			$media,
			$requested_combinations
		);
		$blockers = array_merge( $blockers, $publish_blockers );
		if ( self::has_stage_blocker( $blockers, 'publish' ) || ! $blockers ) $next_actions[] = 'read_publication_preview';

		$files_response = array_map( static function ( array $file ) use ( $requested_syllabus_id, $media_owner_id ) {
			$projected = [
				'key' => $file['key'],
				'role' => $file['role'],
				'language' => $file['language'],
				'file_size' => $file['file_size'],
				'constraints' => $file['constraints'],
			];
			if ( isset( $file['safe_file_name'] ) ) $projected['file_name'] = $file['safe_file_name'];
			if ( isset( $file['suggested_file_name'] ) ) $projected['suggested_file_name'] = $file['suggested_file_name'];
			if ( self::valid_type_for_role( $file['role'], $file['file_type'] ) ) $projected['file_type'] = $file['file_type'];
			foreach ( [ 'sha256', 'duration_ms', 'cue_end_ms', 'dub_mode' ] as $field ) {
				if ( array_key_exists( $field, $file ) ) $projected[ $field ] = $file[ $field ];
			}
			if ( 'document' === $file['role'] ) {
				$projected['placement_syllabus_id'] = $requested_syllabus_id;
			} else {
				$projected['media_owner_id'] = $media_owner_id;
				$projected['timeline_group'] = $file['timeline_group'];
			}
			return $projected;
		}, $files );

		return [
			'course_id' => $course['id'],
			'content_revision' => $course['content_revision'],
			'requested_syllabus_id' => $requested_syllabus_id,
			'media_owner_id' => $media_owner_id,
			'media_inherited_by_occurrences' => $media_owner_has_occurrences,
			'requested_occurrence_uses_parent_media' => $parent_id > 0,
			'course_access_mode' => $course['access_mode'],
			'scope' => 'session_delivery',
			'publication_scope' => 'whole_course',
			'readiness_basis' => 'current_ready_tracks',
			'asset_receipts_required' => true,
			'source_main_coverage' => $media['source_main_coverage'],
			'ready_to_upload' => ! self::has_stage_blocker( $blockers, 'upload' ),
			'ready_to_publish' => ! $blockers,
			'blockers' => self::unique_rows( $blockers ),
			'warnings' => self::unique_rows( $warnings ),
			'languages' => $language_rows,
			'files' => $files_response,
			'next_actions' => array_values( array_unique( $next_actions ) ),
		];
	}

	private static function validate_context( array $context ) {
		foreach ( [ 'course', 'syllabus', 'languages', 'source_entities', 'localizations', 'media_tracks' ] as $key ) {
			if ( ! array_key_exists( $key, $context ) || ! is_array( $context[ $key ] ) ) return self::error( 'session_delivery_context_invalid', 500 );
		}
		$course = $context['course'];
		$course_id = self::positive_integer( $course['id'] ?? 0 );
		$revision = self::positive_integer( $course['content_revision'] ?? 0 );
		$source_language_value = $course['source_language'] ?? null;
		$source_language = is_string( $source_language_value ) ? IARF_LMS_Language_Registry::normalize_language( $source_language_value ) : '';
		if ( $course_id < 1 || $revision < 1 || ! $source_language || 'und' === $source_language || ! is_string( $course['access_mode'] ?? null ) ) {
			return self::error( 'session_delivery_context_invalid', 500 );
		}

		$syllabus_by_id = [];
		foreach ( $context['syllabus'] as $row ) {
			if ( ! is_array( $row ) ) return self::error( 'session_delivery_context_invalid', 500 );
			$id = self::positive_integer( $row['id'] ?? 0 );
			if ( $id < 1 || isset( $syllabus_by_id[ $id ] ) ) return self::error( 'session_delivery_context_invalid', 500 );
			if ( ! array_key_exists( 'parent_id', $row ) || ! array_key_exists( 'title', $row ) || ! array_key_exists( 'description', $row ) ) return self::error( 'session_delivery_context_invalid', 500 );
			if ( self::nonnegative_integer( $row['parent_id'] ) < 0 ) return self::error( 'session_delivery_context_invalid', 500 );
			if ( ! is_string( $row['title'] ) || ! is_string( $row['description'] ) ) return self::error( 'session_delivery_context_invalid', 500 );
			$syllabus_by_id[ $id ] = $row;
		}
		foreach ( $syllabus_by_id as $row ) {
			$parent_id = self::nonnegative_integer( $row['parent_id'] );
			if ( $parent_id > 0 && ! isset( $syllabus_by_id[ $parent_id ] ) ) return self::error( 'session_delivery_context_invalid', 500 );
		}

		$languages_by_code = [];
		foreach ( $context['languages'] as $row ) {
			if ( ! is_array( $row ) ) return self::error( 'session_delivery_context_invalid', 500 );
			$language_value = $row['language'] ?? $row['language_code'] ?? null;
			$language = is_string( $language_value ) ? IARF_LMS_Language_Registry::normalize_language( $language_value ) : '';
			if ( ! $language || 'und' === $language ) return self::error( 'session_delivery_context_invalid', 500 );
			$languages_by_code[ $language ] = $row;
		}
		if ( ! isset( $languages_by_code[ $source_language ] ) ) {
			$languages_by_code[ $source_language ] = [ 'language' => $source_language, 'source' => true, 'delivery_level' => 'text', 'completion_percent' => 100 ];
		}

		foreach ( [ 'source_entities', 'localizations', 'media_tracks' ] as $rows_key ) {
			foreach ( $context[ $rows_key ] as $row ) if ( ! is_array( $row ) ) return self::error( 'session_delivery_context_invalid', 500 );
		}

		return [
			'course' => [
				'id' => $course_id,
				'content_revision' => $revision,
				'source_language' => $source_language,
				'access_mode' => $course['access_mode'],
				'published_revision_id' => self::positive_integer( $course['published_revision_id'] ?? 0 ),
			],
			'source_language' => $source_language,
			'syllabus_by_id' => $syllabus_by_id,
			'languages_by_code' => $languages_by_code,
			'source_entities' => $context['source_entities'],
			'localizations' => $context['localizations'],
			'media_tracks' => $context['media_tracks'],
		];
	}

	private static function validate_manifest( array $manifest ) {
		$allowed = [ 'expected_revision', 'syllabus_id', 'files' ];
		foreach ( array_keys( $manifest ) as $key ) if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) return self::error( 'session_delivery_unknown_field', 400 );
		foreach ( $allowed as $key ) if ( ! array_key_exists( $key, $manifest ) ) return self::error( 'session_delivery_field_required', 400, [ 'field' => $key ] );
		if ( ! is_int( $manifest['expected_revision'] ) || $manifest['expected_revision'] < 1 ) return self::error( 'session_delivery_invalid_revision', 400 );
		if ( ! is_int( $manifest['syllabus_id'] ) || $manifest['syllabus_id'] < 1 ) return self::error( 'session_delivery_invalid_syllabus_id', 400 );
		if ( ! is_array( $manifest['files'] ) || ! array_is_list( $manifest['files'] ) || count( $manifest['files'] ) < 1 || count( $manifest['files'] ) > self::MAX_FILES ) return self::error( 'session_delivery_invalid_files', 400 );

		$files = [];
		$keys = [];
		$allowed_file_fields = [ 'key', 'file_name', 'file_type', 'file_size', 'role', 'language', 'timeline_group', 'sha256', 'duration_ms', 'cue_end_ms', 'dub_mode' ];
		$required_file_fields = [ 'key', 'file_name', 'file_type', 'file_size', 'role', 'language' ];
		foreach ( $manifest['files'] as $index => $file ) {
			if ( ! is_array( $file ) || array_is_list( $file ) ) return self::error( 'session_delivery_invalid_file', 400, [ 'index' => $index ] );
			foreach ( array_keys( $file ) as $key ) if ( ! is_string( $key ) || ! in_array( $key, $allowed_file_fields, true ) ) return self::error( 'session_delivery_unknown_file_field', 400, [ 'index' => $index ] );
			foreach ( $required_file_fields as $key ) if ( ! array_key_exists( $key, $file ) ) return self::error( 'session_delivery_file_field_required', 400, [ 'index' => $index, 'field' => $key ] );
			if ( ! is_string( $file['key'] ) || ! preg_match( '/\A[A-Za-z0-9_.:-]{1,128}\z/', $file['key'] ) || isset( $keys[ $file['key'] ] ) ) return self::error( 'session_delivery_invalid_file_key', 400, [ 'index' => $index ] );
			$keys[ $file['key'] ] = true;
			if ( ! is_string( $file['file_name'] ) || '' === $file['file_name'] || strlen( $file['file_name'] ) > 255 || 1 !== preg_match( '//u', $file['file_name'] ) ) return self::error( 'session_delivery_invalid_file_name', 400, [ 'index' => $index ] );
			if ( ! is_string( $file['file_type'] ) || '' === $file['file_type'] || strlen( $file['file_type'] ) > 127 ) return self::error( 'session_delivery_invalid_file_type', 400, [ 'index' => $index ] );
			if ( ! is_int( $file['file_size'] ) || $file['file_size'] < 1 ) return self::error( 'session_delivery_invalid_file_size', 400, [ 'index' => $index ] );
			if ( ! is_string( $file['role'] ) || ! in_array( $file['role'], [ 'main', 'dub', 'subtitle', 'document' ], true ) ) return self::error( 'session_delivery_invalid_role', 400, [ 'index' => $index ] );
			if ( ! is_string( $file['language'] ) || '' === trim( $file['language'] ) ) return self::error( 'session_delivery_invalid_language', 400, [ 'index' => $index ] );
			$language = IARF_LMS_Language_Registry::normalize_language( $file['language'] );
			if ( ! $language || 'und' === $language ) return self::error( 'session_delivery_invalid_language', 400, [ 'index' => $index ] );
			$timeline = 'original';
			if ( array_key_exists( 'timeline_group', $file ) ) {
				if ( ! is_string( $file['timeline_group'] ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $file['timeline_group'] ) ) return self::error( 'session_delivery_invalid_timeline', 400, [ 'index' => $index ] );
				$timeline = strtolower( $file['timeline_group'] );
			}
			if ( array_key_exists( 'sha256', $file ) && ( ! is_string( $file['sha256'] ) || ! preg_match( '/\A[a-fA-F0-9]{64}\z/', $file['sha256'] ) ) ) return self::error( 'session_delivery_invalid_sha256', 400, [ 'index' => $index ] );
			if ( array_key_exists( 'duration_ms', $file ) && ( ! is_int( $file['duration_ms'] ) || $file['duration_ms'] < 1 ) ) return self::error( 'session_delivery_invalid_duration', 400, [ 'index' => $index ] );
			if ( array_key_exists( 'cue_end_ms', $file ) && ( ! is_int( $file['cue_end_ms'] ) || $file['cue_end_ms'] < 0 || 'subtitle' !== $file['role'] ) ) return self::error( 'session_delivery_invalid_cue_end', 400, [ 'index' => $index ] );
			if ( array_key_exists( 'dub_mode', $file ) && ( ! is_string( $file['dub_mode'] ) || ! in_array( $file['dub_mode'], [ 'alternate_audio', 'separate_video' ], true ) || 'dub' !== $file['role'] ) ) return self::error( 'session_delivery_invalid_dub_mode', 400, [ 'index' => $index ] );

			$files[] = [
				'index' => $index,
				'key' => $file['key'],
				'file_name' => $file['file_name'],
				'file_type' => $file['file_type'],
				'file_size' => $file['file_size'],
				'role' => $file['role'],
				'language' => $language,
				'timeline_group' => $timeline,
			] + array_intersect_key( $file, array_flip( [ 'sha256', 'duration_ms', 'cue_end_ms', 'dub_mode' ] ) );
		}

		return [ 'expected_revision' => $manifest['expected_revision'], 'syllabus_id' => $manifest['syllabus_id'], 'files' => $files ];
	}

	private static function normalize_files( array $files, $requested_syllabus_id, $media_owner_id ) {
		foreach ( $files as &$file ) {
			$file['placement_syllabus_id'] = 'document' === $file['role'] ? $requested_syllabus_id : $media_owner_id;
			$file['media_owner_id'] = 'document' === $file['role'] ? null : $media_owner_id;
		}
		unset( $file );
		return $files;
	}

	private static function safe_file_name( $file_name ) {
		if ( '' === $file_name || $file_name !== trim( $file_name ) || '.' === $file_name || '..' === $file_name || false !== strpos( $file_name, '..' ) ) return false;
		if ( false !== strpos( $file_name, '/' ) || false !== strpos( $file_name, '\\' ) ) return false;
		return 1 === preg_match( '/\A[^\p{Cc}\p{Cf}]+\z/u', $file_name );
	}

	private static function suggested_file_name( array $file, $index ) {
		$extensions = [
			'application/pdf' => 'pdf',
			'application/epub+zip' => 'epub',
			'text/vtt' => 'vtt',
			'application/x-subrip' => 'srt',
			'text/srt' => 'srt',
			'video/mp4' => 'mp4',
			'video/webm' => 'webm',
			'audio/mpeg' => 'mp3',
			'audio/mp4' => 'm4a',
			'audio/wav' => 'wav',
		];
		$extension = $extensions[ $file['file_type'] ] ?? 'media';
		return 'upload-' . str_pad( (string) ( $index + 1 ), 2, '0', STR_PAD_LEFT ) . '.' . $extension;
	}

	private static function file_constraints( array $file ) {
		if ( 'document' === $file['role'] ) {
			return [ 'max_file_size_bytes' => self::MAX_DOCUMENT_BYTES, 'accepted_file_types' => [ 'application/pdf', 'application/epub+zip' ] ];
		}
		if ( 'subtitle' === $file['role'] ) {
			return [ 'max_file_size_bytes' => self::MAX_SUBTITLE_BYTES, 'accepted_file_types' => [ 'text/vtt', 'application/x-subrip', 'text/srt' ] ];
		}
		return [ 'accepted_file_type_prefixes' => [ 'audio/', 'video/' ], 'provider_validation_required' => true ];
	}

	private static function valid_type_for_role( $role, $file_type ) {
		if ( 'document' === $role ) return in_array( $file_type, [ 'application/pdf', 'application/epub+zip' ], true );
		if ( 'subtitle' === $role ) return in_array( $file_type, [ 'text/vtt', 'application/x-subrip', 'text/srt' ], true );
		return in_array( $role, [ 'main', 'dub' ], true ) && (bool) preg_match( '/\A(?:audio|video)\/[A-Za-z0-9!#$&^_.+-]+\z/', $file_type );
	}

	private static function check_caption_timing( array $files, array &$blockers, array &$warnings ) {
		foreach ( $files as $caption ) {
			if ( 'subtitle' !== $caption['role'] ) continue;
			if ( ! array_key_exists( 'cue_end_ms', $caption ) ) {
				$warnings[] = self::warning( 'caption_timing_evidence_missing', [ 'file_key' => $caption['key'], 'missing' => 'cue_end_ms' ] );
				continue;
			}
			$videos = [];
			foreach ( $files as $video ) {
				if ( $caption['timeline_group'] !== $video['timeline_group'] || 0 !== strpos( $video['file_type'], 'video/' ) ) continue;
				$is_main = 'main' === $video['role'];
				$is_matching_separate_video = 'dub' === $video['role']
					&& 'separate_video' === ( $video['dub_mode'] ?? '' )
					&& $caption['language'] === $video['language'];
				if ( $is_main || $is_matching_separate_video ) $videos[] = $video;
			}
			if ( ! $videos ) {
				$warnings[] = self::warning( 'caption_timing_evidence_missing', [ 'file_key' => $caption['key'], 'missing' => 'video_duration_ms' ] );
				continue;
			}
			foreach ( $videos as $video ) {
				if ( ! array_key_exists( 'duration_ms', $video ) ) {
					$warnings[] = self::warning( 'caption_timing_evidence_missing', [
						'file_key' => $caption['key'],
						'video_file_key' => $video['key'],
						'missing' => 'duration_ms',
					] );
					continue;
				}
				if ( $caption['cue_end_ms'] > $video['duration_ms'] ) {
					$blockers[] = self::blocker( 'caption_timing_overshoot', 'publish', [
						'file_key' => $caption['key'],
						'video_file_key' => $video['key'],
						'cue_end_ms' => $caption['cue_end_ms'],
						'duration_ms' => $video['duration_ms'],
					] );
				}
			}
		}
	}

	private static function ready_media_coverage( array $tracks, $media_owner_id, $source_language ) {
		$coverage = [];
		$youtube_main_refs = [];
		$ready_rows = [];
		foreach ( $tracks as $track ) {
			if ( self::positive_integer( $track['entity_id'] ?? 0 ) !== $media_owner_id || 'syllabus' !== ( $track['entity_type'] ?? '' ) ) continue;
			$role = $track['role'] ?? '';
			if ( ! in_array( $role, [ 'main', 'dub', 'subtitle' ], true ) ) continue;
			$language_value = $track['language_code'] ?? $track['language'] ?? '';
			$language = is_string( $language_value ) ? IARF_LMS_Language_Registry::normalize_language( $language_value ) : '';
			if ( ! $language ) continue;
			if ( 'und' === $language && 'main' === $role ) $language = $source_language;
			if ( 'und' === $language ) continue;
			$timeline = self::safe_timeline_from_context( $track['timeline_group'] ?? 'original' );
			$sources = [];
			foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
				if ( is_array( $source ) && 'ready' === ( $source['readiness_status'] ?? '' ) ) $sources[] = $source;
			}
			if ( 'ready' !== ( $track['readiness_status'] ?? '' ) || ! $sources ) continue;
			$info = [ 'language' => $language, 'timeline' => $timeline, 'role' => $role, 'sources' => $sources, 'dub_mode' => $track['dub_mode'] ?? '' ];
			$ready_rows[] = $info;
			if ( 'main' === $role && $source_language === $language ) {
				foreach ( $sources as $source ) {
					$provider = strtolower( (string) ( $source['provider'] ?? $source['source_type'] ?? '' ) );
					$provider_ref = trim( (string) ( $source['provider_ref'] ?? $source['youtube_id'] ?? $source['source_value'] ?? '' ) );
					if ( 'youtube' === $provider && preg_match( '/\A[A-Za-z0-9_-]{11}\z/', $provider_ref ) ) $youtube_main_refs[ $timeline ][ $provider_ref ] = true;
				}
			}
		}
		foreach ( $ready_rows as $info ) {
			$language = $info['language'];
			$timeline = $info['timeline'];
			$role = $info['role'];
			$sources = $info['sources'];
			if ( 'dub' === $role && 'alternate_audio' === $info['dub_mode'] ) {
				$youtube_match = false;
				foreach ( $sources as $source ) {
					$provider = strtolower( (string) ( $source['provider'] ?? $source['source_type'] ?? '' ) );
					$provider_ref = trim( (string) ( $source['provider_ref'] ?? $source['youtube_id'] ?? $source['source_value'] ?? '' ) );
					if ( 'youtube' === $provider && ! empty( $youtube_main_refs[ $timeline ][ $provider_ref ] ) ) $youtube_match = true;
				}
				if ( ! $youtube_match ) continue;
			} elseif ( 'dub' === $role && 'separate_video' !== $info['dub_mode'] ) {
				continue;
			}
			$coverage[ $language ][ $timeline ][ $role ]['tracks'][] = $info;
		}

		$source_main_timelines = [];
		$source_main_track_count = 0;
		$source_main_source_count = 0;
		foreach ( $coverage[ $source_language ] ?? [] as $timeline => $roles ) {
			$tracks_for_timeline = $roles['main']['tracks'] ?? [];
			if ( ! $tracks_for_timeline ) continue;
			$source_count = 0;
			foreach ( $tracks_for_timeline as $track ) $source_count += count( $track['sources'] );
			$track_count = count( $tracks_for_timeline );
			$source_main_timelines[ $timeline ] = [
				'ready' => true,
				'ready_track_count' => $track_count,
				'ready_source_count' => $source_count,
			];
			$source_main_track_count += $track_count;
			$source_main_source_count += $source_count;
		}
		return [
			'coverage' => $coverage,
			'youtube_main_refs' => $youtube_main_refs,
			'source_main_coverage' => [
				'ready_somewhere' => $source_main_track_count > 0,
				'ready_track_count' => $source_main_track_count,
				'ready_source_count' => $source_main_source_count,
				'timelines' => $source_main_timelines,
			],
		];
	}

	private static function planned_media_coverage( array $files, array $youtube_main_refs, array &$warnings ) {
		$coverage = [];
		foreach ( $files as $file ) {
			if ( empty( $file['upload_valid'] ) || ! in_array( $file['role'], [ 'main', 'dub', 'subtitle' ], true ) ) continue;
			$qualifying = true;
			if ( 'dub' === $file['role'] ) {
				if ( 'separate_video' === ( $file['dub_mode'] ?? '' ) ) {
					$qualifying = true;
				} elseif ( 'alternate_audio' === ( $file['dub_mode'] ?? '' ) ) {
					$qualifying = ! empty( $youtube_main_refs[ $file['timeline_group'] ] );
				} else {
					$qualifying = false;
				}
				if ( ! $qualifying ) $warnings[] = self::warning( 'planned_dub_not_qualified', [ 'file_key' => $file['key'] ] );
			}
			$coverage[ $file['language'] ][ $file['timeline_group'] ][ $file['role'] ]['declared'][] = $file;
			if ( $qualifying ) $coverage[ $file['language'] ][ $file['timeline_group'] ][ $file['role'] ]['qualified'][] = $file;
		}
		return $coverage;
	}

	private static function requested_media_combinations( array $files, array $media, $source_language ) {
		$combinations = [];
		$roles = [];
		$separate_video = [];
		foreach ( $files as $file ) {
			if ( ! in_array( $file['role'], [ 'main', 'dub', 'subtitle' ], true ) ) continue;
			$language = $file['language'];
			$timeline = $file['timeline_group'];
			$combinations[ $language ][ $timeline ] = true;
			$roles[ $language ][ $timeline ][ $file['role'] ][] = $file;
			if ( 'dub' === $file['role'] && 'separate_video' === ( $file['dub_mode'] ?? '' ) ) $separate_video[ $language ][ $timeline ] = true;
		}

		$same_timeline_source_main = [];
		$source_main_anywhere_required = false;
		foreach ( $combinations as $language => $timelines ) {
			foreach ( array_keys( $timelines ) as $timeline ) {
				$timeline_roles = $roles[ $language ][ $timeline ];
				$has_separate_video = ! empty( $separate_video[ $language ][ $timeline ] );
				foreach ( $media['coverage'][ $language ][ $timeline ]['dub']['tracks'] ?? [] as $track ) {
					if ( 'separate_video' === ( $track['dub_mode'] ?? '' ) ) $has_separate_video = true;
				}
				if ( $has_separate_video ) $source_main_anywhere_required = true;
				if ( ! empty( $timeline_roles['main'] ) ) $same_timeline_source_main[ $timeline ] = true;
				if ( ! empty( $timeline_roles['dub'] ) ) {
					foreach ( $timeline_roles['dub'] as $file ) {
						if ( 'separate_video' !== ( $file['dub_mode'] ?? '' ) ) $same_timeline_source_main[ $timeline ] = true;
					}
				}
				if ( ! empty( $timeline_roles['subtitle'] ) && ! $has_separate_video ) $same_timeline_source_main[ $timeline ] = true;
			}
		}

		foreach ( array_keys( $same_timeline_source_main ) as $timeline ) $combinations[ $source_language ][ $timeline ] = true;
		return [
			'by_language' => $combinations,
			'same_timeline_source_main' => array_keys( $same_timeline_source_main ),
			'source_main_anywhere_required' => $source_main_anywhere_required,
		];
	}

	private static function language_responses( array $context, array $requested_languages, array $media, array $planned, array $requested_combinations ) {
		$responses = [];
		foreach ( array_keys( $requested_languages ) as $language ) {
			$row = $context['languages_by_code'][ $language ] ?? [];
			$is_source = $language === $context['source_language'] || ! empty( $row['source'] );
			$completion = $is_source ? 100 : max( 0, min( 100, (int) ( $row['completion_percent'] ?? 0 ) ) );
			$timeline_rows = [];
			foreach ( array_keys( $requested_combinations[ $language ] ?? [] ) as $timeline ) {
				$roles = [];
				foreach ( [ 'main', 'subtitle', 'dub' ] as $role ) {
					$ready_tracks = $media['coverage'][ $language ][ $timeline ][ $role ]['tracks'] ?? [];
					$declared_files = $planned[ $language ][ $timeline ][ $role ]['declared'] ?? [];
					$qualified_files = $planned[ $language ][ $timeline ][ $role ]['qualified'] ?? [];
					$ready_source_count = 0;
					foreach ( $ready_tracks as $track ) $ready_source_count += count( $track['sources'] );
					$roles[ $role ] = [
						'ready' => (bool) $ready_tracks,
						'ready_track_count' => count( $ready_tracks ),
						'ready_source_count' => $ready_source_count,
						'planned' => (bool) $qualified_files,
						'planned_file_count' => count( $qualified_files ),
						'declared_file_count' => count( $declared_files ),
					];
				}
				$timeline_rows[ $timeline ] = $roles;
			}
			$responses[] = [
				'language' => $language,
				'source' => $is_source,
				'declared' => isset( $context['languages_by_code'][ $language ] ),
				'requested' => true,
				'delivery_level' => (string) ( $row['delivery_level'] ?? 'text' ),
				'completion_percent' => $completion,
				'text_completion_percent' => $completion,
				'selected_session' => [ 'timelines' => $timeline_rows ],
			];
		}
		return $responses;
	}

	private static function metadata_destinations( array $files, $source_language ) {
		$destinations = [];
		foreach ( $files as $file ) {
			if ( $file['language'] === $source_language ) continue;
			$entity_id = 'document' === $file['role'] ? $file['placement_syllabus_id'] : $file['media_owner_id'];
			if ( null === $entity_id ) continue;
			$destinations[ $file['language'] ][ $entity_id ][ $file['role'] ] = true;
		}
		return $destinations;
	}

	private static function metadata_status( array $context, $language, $entity_id ) {
		$row = $context['syllabus_by_id'][ $entity_id ] ?? null;
		if ( ! is_array( $row ) ) return [ 'ready' => false, 'missing_fields' => [ 'title', 'description' ], 'reasons' => [ 'source_entity_missing' ] ];
		$required_fields = [];
		if ( self::text_is_present( $row['title'] ?? '' ) ) $required_fields[] = 'title';
		if ( self::text_is_present( $row['description'] ?? '' ) ) $required_fields[] = 'description';
		if ( ! $required_fields ) return [ 'ready' => true, 'missing_fields' => [], 'reasons' => [] ];
		$source_hash = null;
		foreach ( $context['source_entities'] as $entity ) {
			if ( 'syllabus' === ( $entity['entity_type'] ?? '' ) && self::positive_integer( $entity['entity_id'] ?? 0 ) === $entity_id ) {
				$source_hash = $entity['source_hash'] ?? null;
				break;
			}
		}
		if ( ! is_string( $source_hash ) || '' === $source_hash ) return [ 'ready' => false, 'missing_fields' => $required_fields, 'reasons' => [ 'source_hash_unavailable' ] ];

		$reasons = [];
		$missing = $required_fields;
		foreach ( $context['localizations'] as $localization ) {
			if ( 'syllabus' !== ( $localization['entity_type'] ?? '' ) || self::positive_integer( $localization['entity_id'] ?? 0 ) !== $entity_id ) continue;
			$localization_language_value = $localization['language'] ?? $localization['language_code'] ?? '';
			$localization_language = is_string( $localization_language_value ) ? IARF_LMS_Language_Registry::normalize_language( $localization_language_value ) : '';
			if ( $localization_language !== $language ) continue;
			$status = strtolower( (string) ( $localization['status'] ?? $localization['workflow_status'] ?? '' ) );
			if ( ! empty( $localization['is_stale'] ) ) { $reasons[] = 'stale'; continue; }
			if ( ! hash_equals( $source_hash, (string) ( $localization['source_hash'] ?? '' ) ) ) { $reasons[] = 'source_hash_mismatch'; continue; }
			if ( ! in_array( $status, [ 'approved', 'published' ], true ) ) { $reasons[] = 'not_approved'; continue; }
			$missing = [];
			foreach ( $required_fields as $field ) if ( ! self::text_is_present( $localization[ $field ] ?? '' ) ) $missing[] = $field;
			if ( ! $missing ) return [ 'ready' => true, 'missing_fields' => [], 'reasons' => [] ];
			$reasons[] = 'fields_incomplete';
		}
		if ( ! $reasons ) $reasons[] = 'localization_missing';
		return [ 'ready' => false, 'missing_fields' => $missing, 'reasons' => array_values( array_unique( $reasons ) ) ];
	}

	private static function selected_session_publish_blockers( array $context, $media_owner_id, array $declared_languages, array $media, array $requested_combinations ) {
		$blockers = [];
		$source_language = $context['source_language'];
		foreach ( $requested_combinations['same_timeline_source_main'] as $timeline ) {
			$main_ready = ! empty( $media['coverage'][ $source_language ][ $timeline ]['main']['tracks'] );
			if ( ! $main_ready ) $blockers[] = self::blocker( 'source_main_not_ready', 'publish', [ 'language' => $source_language, 'timeline_group' => $timeline ] );
		}
		if ( $requested_combinations['source_main_anywhere_required'] && empty( $media['source_main_coverage']['ready_somewhere'] ) ) {
			$blockers[] = self::blocker( 'source_main_not_ready', 'publish', [
				'language' => $source_language,
				'entity_type' => 'syllabus',
				'entity_id' => $media_owner_id,
				'required_role' => 'main',
				'required_scope' => 'entity',
			] );
		}
		foreach ( $requested_combinations['by_language'] as $language => $timelines ) {
			if ( $language === $source_language || ! isset( $declared_languages[ $language ] ) ) continue;
			foreach ( array_keys( $timelines ) as $timeline ) {
				$language_row = $declared_languages[ $language ];
				$delivery = $language_row['delivery_level'] ?? 'text';
				$dub_ready = ! empty( $media['coverage'][ $language ][ $timeline ]['dub']['tracks'] );
				$subtitle_ready = ! empty( $media['coverage'][ $language ][ $timeline ]['subtitle']['tracks'] );
				$media_ready = 'dubbed' === $delivery ? $dub_ready : ( $dub_ready || $subtitle_ready );
				if ( ! $media_ready ) {
					$blockers[] = self::blocker( 'target_media_not_ready', 'publish', [
						'language' => $language,
						'entity_type' => 'syllabus',
						'entity_id' => $media_owner_id,
						'timeline_group' => $timeline,
						'required_role' => 'dubbed' === $delivery ? 'dub' : 'subtitle_or_dub',
					] );
				}
			}
		}
		return $blockers;
	}

	private static function safe_timeline_from_context( $timeline ) {
		if ( ! is_string( $timeline ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $timeline ) ) return 'original';
		return strtolower( $timeline );
	}

	private static function text_is_present( $value ) {
		if ( ! is_string( $value ) ) return false;
		$plain = html_entity_decode( strip_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return '' !== trim( $plain );
	}

	private static function positive_integer( $value ) {
		if ( is_int( $value ) ) return $value > 0 ? $value : 0;
		if ( is_string( $value ) && preg_match( '/\A[1-9][0-9]*\z/', $value ) ) return (int) $value;
		return 0;
	}

	private static function nonnegative_integer( $value ) {
		if ( is_int( $value ) ) return $value >= 0 ? $value : -1;
		if ( is_string( $value ) && preg_match( '/\A(?:0|[1-9][0-9]*)\z/', $value ) ) return (int) $value;
		return -1;
	}

	private static function has_stage_blocker( array $blockers, $stage ) {
		foreach ( $blockers as $blocker ) if ( $stage === ( $blocker['stage'] ?? '' ) ) return true;
		return false;
	}

	private static function blocker( $code, $stage, array $data = [] ) {
		return [ 'code' => $code, 'stage' => $stage ] + $data;
	}

	private static function warning( $code, array $data = [] ) {
		return [ 'code' => $code ] + $data;
	}

	private static function unique_rows( array $rows ) {
		$unique = [];
		foreach ( $rows as $row ) $unique[ hash( 'sha256', serialize( $row ) ) ] = $row;
		return array_values( $unique );
	}

	private static function error( $code, $status, array $data = [] ) {
		return new WP_Error( $code, 'The session delivery request could not be inspected.', [ 'status' => $status ] + $data );
	}
}
