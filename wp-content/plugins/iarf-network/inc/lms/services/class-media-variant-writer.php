<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-localization-workflow.php';
require_once __DIR__ . '/class-course-revision-store.php';
require_once __DIR__ . '/class-media-track-reader.php';
require_once __DIR__ . '/class-media-source-url-policy.php';
require_once __DIR__ . '/../../class-database-transaction-control.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-iarf-lms-media-adoption-admission.php';
require_once __DIR__ . '/class-iarf-lms-media-source-writer.php';

/** Writes canonical media variants while preserving course revision fences. */
final class IARF_LMS_Media_Variant_Writer {
	const MEDIA_ROLES     = array( 'main', 'dub', 'subtitle', 'transcript' );
	const MEDIA_PROVIDERS = IARF_LMS_Media_Source_Writer::MEDIA_PROVIDERS;

    private $localization_workflow;
    private $revision_store;
    private $media_track_reader;
    private $localization_service;

    public function __construct(
        IARF_LMS_Localization_Workflow $localization_workflow,
        IARF_LMS_Course_Revision_Store $revision_store,
		IARF_LMS_Media_Track_Reader $media_track_reader,
		?IARF_LMS_Localization_Service $localization_service = null
    ) {
        $this->localization_workflow = $localization_workflow;
        $this->revision_store = $revision_store;
        $this->media_track_reader = $media_track_reader;
        $this->localization_service = $localization_service;
    }

    /**
     * Validate the complete identity carried by a binary/provider upload before
     * the Library is allowed to create or claim a canonical version for it.
     * Upload endpoints use this read-only preflight; save_media_track() repeats
     * the revision/entity checks while committing the typed LMS reference.
     */
    public function assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline_group, $expected_revision, $dub_mode = '' ) {
        $course_id = (int) $course_id;
        $entity_type = sanitize_key( $entity_type );
        $entity_id = (int) $entity_id;
        $role = sanitize_key( $role );
        $dub_mode = 'dub' === $role ? sanitize_key( $dub_mode ) : '';
        // The Library authoring adapter's v1 ownership preflight predates
        // dub realization modes. It may omit dub_mode entirely. This boundary
        // only authorizes the upload identity; save_media_track() still requires
        // the caller's explicit alternate_audio or separate_video mode before
        // any durable LMS track can commit.
        if ( 'dub' === $role && '' === $dub_mode ) $dub_mode = 'separate_video';
        $language = IARF_LMS_Language_Registry::normalize_language( $language );
        $timeline_group = sanitize_key( $timeline_group );

        if ( $course_id < 1 || $entity_id < 1 || (int) $expected_revision < 1 || ! $timeline_group ) {
            return new WP_Error( 'media_upload_context_required', 'Uploads require a positive course/entity identity, exact timeline, and expected_revision.', [ 'status' => 400 ] );
        }
        $entity = $this->localization_workflow->validate_entity( $course_id, $entity_type, $entity_id );
        if ( is_wp_error( $entity ) ) return $entity;
        if ( ! in_array( $role, self::MEDIA_ROLES, true ) ) return new WP_Error( 'invalid_media_role', 'Invalid media track role.', [ 'status' => 400 ] );
        if ( 'dub' === $role && ! in_array( $dub_mode, [ 'alternate_audio', 'separate_video' ], true ) ) {
            return new WP_Error( 'invalid_dub_mode', 'Dub uploads must use alternate_audio or separate_video.', [ 'status' => 400 ] );
        }
        if ( ! $language || ! $this->is_course_media_language( $course_id, $language ) ) {
            return new WP_Error( 'course_media_language_required', 'Media must use the course source language or an enabled target language.', [ 'status' => 409, 'language' => $language ] );
        }
        $revision = $this->revision_store->assert_expected_revision( $course_id, $expected_revision );
        if ( is_wp_error( $revision ) ) return $revision;

        return [
            'course_id' => $course_id,
            'entity_type' => $entity_type,
            'entity_id' => $entity_id,
            'role' => $role,
            'dub_mode' => $dub_mode,
            'language_code' => $language,
            'timeline_group' => $timeline_group,
            'expected_revision' => (int) $expected_revision,
        ];
    }

    /**
     * The source list of a guarded subtitle replacement: every existing
     * source kept but unselected, the incoming ready version selected.
     *
     * @param array<int,array<string,mixed>> $existing_sources
     * @return array<int,array<string,mixed>>
     */
    public static function subtitle_replacement_sources( array $existing_sources, $library_version_id ) {
        $merged = array();
        foreach ( $existing_sources as $source ) {
            if ( (int) ( $source['library_version_id'] ?? 0 ) === (int) $library_version_id ) continue;
            $source['is_default'] = 0;
            $merged[] = $source;
        }
        $merged[] = [
            'library_version_id' => (int) $library_version_id,
            'readiness_status' => 'ready',
            'is_default' => 1,
        ];
        return $merged;
    }

    /**
     * Land one already-created Library subtitle version on its logical
     * track: a guarded replacement, or the track's first upload. This is
     * the server-side call the Pandrator subtitle import makes from a job,
     * with the admission actor named by actor_user_id: the writer's
     * adoption admission requires the current user to be that actor and to
     * manage the course, so the current user is set for the call and
     * restored after, as the publication service does for its jobs.
     *
     * Params: entity_type, entity_id, language, timeline_group,
     * library_version_id, expected_revision, expected_subtitle_hash
     * (the selected subtitle hash recorded at the last import, or the
     * track's current selected hash on a first import over an existing
     * track; empty only on a first upload), actor_user_id, track_id (optional
     * hint), label (optional; the existing track's label wins).
     *
     * @return array|WP_Error
     */
    public function replace_subtitle_from_library_version( $course_id, $params ) {
        $course_id = (int) $course_id;
        $context = $this->assert_media_upload_context(
            $course_id,
            $params['entity_type'] ?? '',
            $params['entity_id'] ?? 0,
            'subtitle',
            $params['language'] ?? '',
            $params['timeline_group'] ?? '',
            $params['expected_revision'] ?? 0
        );
        if ( is_wp_error( $context ) ) return $context;
        $library_version_id = (int) ( $params['library_version_id'] ?? 0 );
        if ( $library_version_id < 1 ) {
            return new WP_Error( 'library_version_required', 'A canonical Library version is required.', [ 'status' => 400 ] );
        }
        $tracks = $this->media_track_reader->get_media_tracks( $course_id, true );
        if ( is_wp_error( $tracks ) ) return $tracks;
        $track = null;
        foreach ( (array) $tracks as $candidate ) {
            if ( ! is_array( $candidate ) ) continue;
            $same_identity = (string) ( $candidate['entity_type'] ?? '' ) === (string) $context['entity_type']
                && (int) ( $candidate['entity_id'] ?? 0 ) === (int) $context['entity_id']
                && 'subtitle' === (string) ( $candidate['role'] ?? '' )
                && (string) ( $candidate['language_code'] ?? '' ) === (string) $context['language_code']
                && (string) ( $candidate['timeline_group'] ?? '' ) === (string) $context['timeline_group'];
            if ( ! empty( $params['track_id'] ) ) {
                if ( (int) ( $candidate['id'] ?? 0 ) === (int) $params['track_id'] ) {
                    if ( ! $same_identity ) return new WP_Error( 'media_track_identity_mismatch', 'track_id belongs to a different entity, role, language, or timeline.', [ 'status' => 409 ] );
                    $track = $candidate;
                    break;
                }
                continue;
            }
            if ( $same_identity ) { $track = $candidate; break; }
        }
        if ( ! empty( $params['track_id'] ) && null === $track ) {
            return new WP_Error( 'media_track_not_found', 'The requested media track does not belong to this course.', [ 'status' => 404 ] );
        }
        $sources = self::subtitle_replacement_sources( $track ? (array) ( $track['sources'] ?? [] ) : [], $library_version_id );
        $actor_user_id = (int) ( $params['actor_user_id'] ?? 0 );
        $previous_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $switched = $actor_user_id > 0 && $actor_user_id !== $previous_user_id && function_exists( 'wp_set_current_user' );
        if ( $switched ) wp_set_current_user( $actor_user_id );
        try {
            return $this->save_media_track( $course_id, $track ? (int) $track['id'] : 0, [
                'entity_type' => $context['entity_type'],
                'entity_id' => (int) $context['entity_id'],
                'role' => 'subtitle',
                'language' => $context['language_code'],
                'timeline_group' => $context['timeline_group'],
                'label' => (string) ( $track['label'] ?? ( $params['label'] ?? '' ) ),
                'readiness_status' => 'ready',
                'is_default' => $track ? ! empty( $track['is_default'] ) : true,
                'sort_order' => (int) ( $track['sort_order'] ?? 0 ),
                'announce_on_publish' => array_key_exists( 'announce_on_publish', $params )
                    ? ! empty( $params['announce_on_publish'] )
                    : ( $track ? ! empty( $track['announce_on_publish'] ) : true ),
                'sources' => $sources,
                'expected_revision' => (int) $context['expected_revision'],
                'expected_selected_subtitle_hash' => strtolower( trim( (string) ( $params['expected_subtitle_hash'] ?? '' ) ) ),
            ] );
        } finally {
            if ( $switched ) wp_set_current_user( $previous_user_id );
        }
    }

    /** A write that leaves every stored value as it is must not move updated_at. */
    private function stored_values_differ( array $data, array $row ): bool {
        foreach ( $data as $column => $value ) {
            if ( (string) ( $row[ $column ] ?? '' ) !== (string) ( $value ?? '' ) ) return true;
        }
        return false;
    }

    public function save_media_track( $course_id, $track_id, $params ) {
        global $wpdb;
		$idle = $this->require_idle_media_connection();
		if ( is_wp_error( $idle ) ) {
			return $idle;
		}
		$track_id              = (int) $track_id;
		$existing_track_update = 0 !== $track_id;
		$normalized            = null;
		if ( ! $existing_track_update ) {
			$normalized = $this->normalize_media_track_data( $course_id, $params );
			if ( is_wp_error( $normalized ) ) {
				return $normalized;
			}
		}
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( 'save_media_track' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$commit_attempted = false;
		try {
			// Preserve Library's item-before-version order before locking the course.
			$admission     = new IARF_LMS_Media_Adoption_Admission( $wpdb );
			$held_versions = $admission->lock_versions( $params['sources'] ?? array() );
			if ( is_wp_error( $held_versions ) ) {
				return $this->abort_media_transaction( $transaction, $held_versions );
			}
	        $check = $this->revision_store->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, true );
	        if ( is_wp_error( $check ) ) {
	            return $this->abort_media_transaction( $transaction, $check );
	        }
			if ( $existing_track_update ) {
				try {
					// Lock and read the complete preimage before merging sparse update fields.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the current track row inside the owned save transaction.
					$locked_track = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT * FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE id = %d AND course_id = %d FOR UPDATE",
							$track_id,
							(int) $course_id
						),
						ARRAY_A
					);
				} catch ( Throwable $error ) {
					return $this->abort_media_transaction(
						$transaction,
						new WP_Error( 'media_track_read_failed', 'Could not read media track.', array( 'status' => 503 ) )
					);
				}
				if ( ! empty( $wpdb->last_error ) ) {
					return $this->abort_media_transaction(
						$transaction,
						new WP_Error( 'media_track_read_failed', 'Could not read media track.', array( 'status' => 503 ) )
					);
				}
				if ( null === $locked_track ) {
					return $this->abort_media_transaction(
						$transaction,
						new WP_Error( 'media_track_not_found', 'Media track not found.', array( 'status' => 404 ) )
					);
				}
				$locked_id   = is_array( $locked_track ) ? ( $locked_track['id'] ?? null ) : null;
				$locked_role = is_array( $locked_track ) ? ( $locked_track['role'] ?? null ) : null;
				$id_matches  = ( is_int( $locked_id ) && $locked_id > 0 && $track_id === $locked_id )
					|| (
						is_string( $locked_id )
						&& (string) $track_id === $locked_id
						&& 1 === preg_match( '/^[1-9][0-9]*$/D', $locked_id )
					);
				if ( ! $id_matches || ! is_string( $locked_role ) || '' === $locked_role ) {
					return $this->abort_media_transaction(
						$transaction,
						new WP_Error( 'media_track_read_failed', 'Could not read media track.', array( 'status' => 503 ) )
					);
				}
				if ( ! in_array( $locked_role, self::MEDIA_ROLES, true ) ) {
					return $this->abort_media_transaction(
						$transaction,
						new WP_Error( 'invalid_media_role', 'Invalid media track role.', array( 'status' => 400 ) )
					);
				}
				foreach ( array( 'entity_type', 'entity_id', 'dub_mode', 'language_code', 'timeline_group', 'label', 'readiness_status', 'is_default', 'sort_order', 'source_hash', 'announce_on_publish' ) as $field ) {
					if ( ! array_key_exists( $field, $locked_track ) ) {
						return $this->abort_media_transaction(
							$transaction,
							new WP_Error( 'media_track_read_failed', 'Could not read media track.', array( 'status' => 503 ) )
						);
					}
				}
				$normalized = $this->normalize_media_track_data( $course_id, $params, $locked_track );
				if ( is_wp_error( $normalized ) ) {
					return $this->abort_media_transaction( $transaction, $normalized );
				}
			}
			$entity_type = $normalized['entity_type'];
			$entity_id   = $normalized['entity_id'];
			$role        = $normalized['role'];
			$dub_mode    = $normalized['dub_mode'];
			$language    = $normalized['language'];
			$timeline    = $normalized['timeline'];
			$readiness   = $normalized['readiness'];
			$data        = $normalized['data'];
			// A target subtitle is always a derivative of the current canonical
			// source cue sequence. Never accept that binding from the client:
			// derive it under the course revision lock below.
			$is_target_subtitle = 'subtitle' === $role && $this->localization_workflow->is_course_target_language( $course_id, $language );
			$authority = $admission->authorize( (int) $course_id, $held_versions, get_current_user_id() );
			if ( is_wp_error( $authority ) ) {
				return $this->abort_media_transaction( $transaction, $authority );
			}
	        $expected_selected_subtitle_hash = strtolower( trim( (string) ( $params['expected_selected_subtitle_hash'] ?? '' ) ) );
	        if ( '' !== $expected_selected_subtitle_hash ) {
	            if ( 'subtitle' !== $role || ! $track_id || ! preg_match( '/^[a-f0-9]{64}$/', $expected_selected_subtitle_hash ) ) {
	                return $this->abort_media_transaction( $transaction, new WP_Error( 'subtitle_replacement_guard_required', 'An exact existing subtitle source is required.', [ 'status' => 400 ] ) );
	            }
	            $locked_selected_hash = $this->selected_canonical_subtitle_hash_for_save( $course_id, $track_id, $entity_type, $entity_id, $timeline, $language );
	            if ( is_wp_error( $locked_selected_hash ) ) { return $this->abort_media_transaction( $transaction, $locked_selected_hash ); }
	            if ( '' === $locked_selected_hash || ! hash_equals( $locked_selected_hash, $expected_selected_subtitle_hash ) ) {
	                return $this->abort_media_transaction( $transaction, new WP_Error( 'subtitle_source_hash_conflict', 'The selected canonical subtitle changed before commit.', [ 'status' => 409, 'source_hash' => $locked_selected_hash ] ) );
	            }
	        }
	        $course_source_language = IARF_LMS_Language_Registry::normalize_language( $wpdb->get_var( $wpdb->prepare(
	            "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d", (int) $course_id
	        ) ) );
	        if ( ! empty( $wpdb->last_error ) ) {
	            return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_course_read_failed', 'The course source language could not be read.', [ 'status' => 503 ] ) );
	        }
	        $is_source_subtitle = 'subtitle' === $role && $language === $course_source_language;
	        $previous_subtitle_hash = '';
	        if ( $is_source_subtitle && $track_id ) {
	            $previous_subtitle_hash = $this->selected_canonical_subtitle_hash_for_save( $course_id, $track_id, $entity_type, $entity_id, $timeline, $language );
	            if ( is_wp_error( $previous_subtitle_hash ) ) { return $this->abort_media_transaction( $transaction, $previous_subtitle_hash ); }
	        }
	        if ( $is_target_subtitle ) {
	            $canonical_source_hash = $this->canonical_source_subtitle_hash( $course_id, $entity_type, $entity_id, $timeline );
	            if ( is_wp_error( $canonical_source_hash ) ) {
	                return $this->abort_media_transaction( $transaction, $canonical_source_hash );
	            }
	            $data['source_hash'] = $canonical_source_hash;
	        }
	        if ( 'dub' === $role && 'alternate_audio' === $dub_mode && 'ready' === $readiness ) {
	            $source_language = IARF_LMS_Language_Registry::normalize_language( $wpdb->get_var( $wpdb->prepare(
	                "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
	                (int) $course_id
	            ) ) ) ?: 'und';
	            $source_recording = (int) $wpdb->get_var( $wpdb->prepare(
	                "SELECT COUNT(*)
	                 FROM {$wpdb->prefix}iarf_lms_media_tracks t
	                 INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s
	                    ON s.track_id = t.id AND s.readiness_status = 'ready'
	                 WHERE t.course_id = %d AND t.entity_type = %s AND t.entity_id = %d
	                   AND t.role = 'main' AND t.language_code = %s AND t.timeline_group = %s
	                   AND t.readiness_status = 'ready'",
	                (int) $course_id, $entity_type, $entity_id, $source_language, $timeline
	            ) );
	            if ( $source_recording < 1 ) {
	                return $this->abort_media_transaction( $transaction, new WP_Error( 'alternate_audio_source_recording_required', 'Alternative audio must share the timeline of a ready source-language recording.', [ 'status' => 409, 'timeline_group' => $timeline ] ) );
	            }
	        }
	        // The locked course revision serializes this logical-key check with
	        // every other media write. Provider alternatives belong in
	        // iarf_lms_media_sources; a second logical track would make language,
	        // timeline and compatibility projections ambiguous.
	        if ( $track_id ) {
	            $duplicate_track_id = (int) $wpdb->get_var( $wpdb->prepare(
	                "SELECT id FROM {$wpdb->prefix}iarf_lms_media_tracks
	                 WHERE course_id = %d AND entity_type = %s AND entity_id = %d
	                   AND role = %s AND language_code = %s AND timeline_group = %s AND id <> %d
	                 LIMIT 1",
	                (int) $course_id, $entity_type, $entity_id, $role, $language, $timeline, (int) $track_id
	            ) );
	        } else {
	            $duplicate_track_id = (int) $wpdb->get_var( $wpdb->prepare(
	                "SELECT id FROM {$wpdb->prefix}iarf_lms_media_tracks
	                 WHERE course_id = %d AND entity_type = %s AND entity_id = %d
	                   AND role = %s AND language_code = %s AND timeline_group = %s
	                 LIMIT 1",
	                (int) $course_id, $entity_type, $entity_id, $role, $language, $timeline
	            ) );
	        }
	        if ( $duplicate_track_id > 0 ) {
				return $this->abort_media_transaction(
					$transaction,
					new WP_Error(
						'logical_media_track_exists',
						'One logical media track already owns this entity, role, language, and timeline. Add provider alternatives to that track.',
						[
							'status'            => 409,
							'existing_track_id' => $duplicate_track_id,
						]
					)
				);
	        }
	        if ( ! $this->is_course_media_language( $course_id, $language ) ) {
	            return $this->abort_media_transaction( $transaction, new WP_Error( 'course_media_language_required', 'Media must use the course source language or an enabled target language.', [ 'status' => 409, 'language' => $language ] ) );
	        }
	        if ( $existing_track_update ) {
	            if ( $this->stored_values_differ( $data, (array) $locked_track ) ) $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
	            $ok = $wpdb->update( $wpdb->prefix . 'iarf_lms_media_tracks', $data, [ 'id' => $track_id, 'course_id' => $course_id ] );
	        } else {
	            $data += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
	            $ok = $wpdb->insert( $wpdb->prefix . 'iarf_lms_media_tracks', $data );
	            $track_id = (int) $wpdb->insert_id;
	        }
	        if ( false === $ok ) { return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_save_failed', 'Could not save media track.', [ 'status' => 500 ] ) ); }
	        if ( array_key_exists( 'sources', $params ) ) {
				$sources = $this->replace_media_sources( $track_id, $params['sources'], $role, $language, $timeline, $entity_type, $dub_mode, $held_versions );
	            if ( is_wp_error( $sources ) ) { return $this->abort_media_transaction( $transaction, $sources ); }
	        }
	        if ( 'attachment' === $entity_type && ( 'main' === $role || array_key_exists( 'sources', $params ) ) ) {
	            // A replaced file is the source of the translations made from it, so they are checked again in this transaction.
	            $staleness = ( $this->localization_service ?? new IARF_LMS_Localization_Service() )->mark_stale_translations( $course_id );
	            if ( is_wp_error( $staleness ) ) { return $this->abort_media_transaction( $transaction, $staleness ); }
	        }
	        if ( $is_source_subtitle && 'ready' === $readiness && '' !== $previous_subtitle_hash ) {
	            $current_subtitle_hash = $this->selected_canonical_subtitle_hash_for_save( $course_id, $track_id, $entity_type, $entity_id, $timeline, $language );
	            if ( is_wp_error( $current_subtitle_hash ) ) { return $this->abort_media_transaction( $transaction, $current_subtitle_hash ); }
	            if ( '' !== $current_subtitle_hash && ! hash_equals( $previous_subtitle_hash, $current_subtitle_hash ) ) {
	                // Only the predecessor-bound target for this exact entity and
	                // timeline becomes stale. A staged processing upload keeps the
	                // old ready default and never enters this branch.
	                $stale_tracks = $wpdb->query( $wpdb->prepare(
	                    "UPDATE {$wpdb->prefix}iarf_lms_media_tracks SET updated_at = CASE WHEN readiness_status='draft' THEN updated_at ELSE UTC_TIMESTAMP() END, readiness_status='draft'
	                     WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND role='subtitle'
	                       AND timeline_group=%s AND language_code<>%s
	                       AND (source_hash=%s OR source_hash='' OR CHAR_LENGTH(source_hash)<>64)",
	                    (int) $course_id, $entity_type, $entity_id, $timeline, $language, $previous_subtitle_hash
	                ) );
	                $stale_localizations = $wpdb->query( $wpdb->prepare(
	                    "UPDATE {$wpdb->prefix}iarf_lms_localizations SET updated_at = UTC_TIMESTAMP(), is_stale=1,workflow_status='draft'
	                     WHERE course_id=%d AND entity_type=%s AND entity_id=%d AND language_code<>%s
	                       AND source_hash=%s AND is_stale=0",
	                    (int) $course_id, $entity_type, $entity_id, $language, $previous_subtitle_hash
	                ) );
	                if ( false === $stale_tracks || false === $stale_localizations ) {
	                    return $this->abort_media_transaction( $transaction, new WP_Error( 'source_subtitle_stale_update_failed', 'Bound target subtitles could not be invalidated safely.', [ 'status' => 500 ] ) );
	                }
	            }
	        }
	        if ( 'ready' === $readiness ) {
	            $ready_sources = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_media_sources WHERE track_id = %d AND readiness_status = 'ready'", $track_id ) );
	            if ( ! $ready_sources ) {
	                return $this->abort_media_transaction( $transaction, new WP_Error( 'ready_media_source_required', 'A ready track must have at least one ready source.', [ 'status' => 409 ] ) );
	            }
	        }
	        $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
	        if ( is_wp_error( $revision ) ) { return $this->abort_media_transaction( $transaction, $revision ); }
	        $tracks = $this->media_track_reader->get_media_tracks( $course_id, true );
	        if ( is_wp_error( $tracks ) || ! empty( $wpdb->last_error ) ) {
	            return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_read_failed', 'Saved media track could not be read.', [ 'status' => 503 ] ) );
	        }
	        $saved_track = null;
	        foreach ( (array) $tracks as $track ) {
	            if ( (int) $track['id'] === (int) $track_id ) { $saved_track = $track; break; }
	        }
	        if ( ! $saved_track ) {
	            return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_save_failed', 'Saved media track could not be read.', [ 'status' => 500 ] ) );
	        }
			$commit_attempted = true;
			$committed        = $this->commit_media_transaction( $transaction, 'update' );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		} catch ( Throwable $error ) {
			if ( $commit_attempted ) {
				return $this->media_commit_error( 'update' );
			}
			return $this->abort_media_transaction(
				$transaction,
				new WP_Error( 'media_track_save_failed', 'Could not save media track.', array( 'status' => 500 ) )
			);
		}
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return [ 'media_track' => $saved_track, 'content_revision' => $revision ];
    }

	/**
	 * Normalize media track fields, merging only supported metadata from a locked row.
	 *
	 * @param int|numeric-string $course_id Owning course ID.
	 * @param array              $params Request fields.
	 * @param array|null         $existing_track Locked existing row, when updating.
	 * @return array|WP_Error Normalized track data or a finite validation error.
	 */
	private function normalize_media_track_data( $course_id, $params, $existing_track = null ) {
		$is_existing = is_array( $existing_track );
		$value = static function ( $field, $default ) use ( $params, $is_existing, $existing_track ) {
			if ( $is_existing ) {
				return array_key_exists( $field, $params ) ? $params[ $field ] : $existing_track[ $field ];
			}
			return $params[ $field ] ?? $default;
		};
		$entity_type = sanitize_key( $value( 'entity_type', 'syllabus' ) );
		$entity_id   = (int) $value( 'entity_id', 0 );
		$valid = $this->localization_workflow->validate_entity( $course_id, $entity_type, $entity_id );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$role = sanitize_key( $value( 'role', '' ) );
		if ( ! in_array( $role, self::MEDIA_ROLES, true ) ) {
			return new WP_Error( 'invalid_media_role', 'Invalid media track role.', [ 'status' => 400 ] );
		}
		$dub_mode_value = $value( 'dub_mode', '' );
		$dub_mode = 'dub' === $role ? sanitize_key( $dub_mode_value ) : '';
		if ( 'dub' === $role && ! in_array( $dub_mode, [ 'alternate_audio', 'separate_video' ], true ) ) {
			return new WP_Error( 'invalid_dub_mode', 'Dub tracks must use alternate_audio or separate_video.', [ 'status' => 400 ] );
		}

		if ( ! $is_existing ) {
			$language_value = $params['language'] ?? $params['language_code'] ?? 'und';
		} elseif ( array_key_exists( 'language', $params ) ) {
			$language_value = $params['language'];
		} elseif ( array_key_exists( 'language_code', $params ) ) {
			$language_value = $params['language_code'];
		} else {
			$language_value = $existing_track['language_code'];
		}
		$language = IARF_LMS_Language_Registry::normalize_language( $language_value );
		if ( ! $language ) {
			return new WP_Error( 'invalid_content_language', 'Invalid media language.', [ 'status' => 400 ] );
		}
		$timeline_value = $value( 'timeline_group', '' );
		$timeline = sanitize_key( $timeline_value );
		if ( ! $timeline ) {
			$timeline = 'original';
		}
		$readiness_value = $value( 'readiness_status', 'draft' );
		$readiness = sanitize_key( $readiness_value );
		if ( ! in_array( $readiness, [ 'draft', 'processing', 'ready', 'failed' ], true ) ) {
			return new WP_Error( 'invalid_media_status', 'Invalid media readiness state.', [ 'status' => 400 ] );
		}

		$source_hash_value = $value( 'source_hash', '' );
		$source_hash = preg_match( '/^[a-f0-9]{64}$/', (string) $source_hash_value ) ? strtolower( (string) $source_hash_value ) : '';
		$label_value       = $value( 'label', '' );
		$is_default_value = $value( 'is_default', false );
		$sort_order_value = $value( 'sort_order', 0 );
		$data = [
			'course_id'       => (int) $course_id,
			'entity_type'     => $entity_type,
			'entity_id'       => $entity_id,
			'role'            => $role,
			'dub_mode'        => $dub_mode,
			'language_code'   => $language,
			'timeline_group'  => $timeline,
			'label'           => sanitize_text_field( $label_value ),
			'readiness_status'=> $readiness,
			'is_default'      => ! empty( $is_default_value ) ? 1 : 0,
			'sort_order'      => (int) $sort_order_value,
			'source_hash'     => $source_hash,
		];
		if ( array_key_exists( 'announce_on_publish', $params ) ) {
			$data['announce_on_publish'] = ! empty( $params['announce_on_publish'] ) ? 1 : 0;
		} elseif ( $is_existing ) {
			$data['announce_on_publish'] = ! empty( $existing_track['announce_on_publish'] ) ? 1 : 0;
		}

		return [
			'entity_type' => $entity_type,
			'entity_id'   => $entity_id,
			'role'        => $role,
			'dub_mode'    => $dub_mode,
			'language'    => $language,
			'timeline'    => $timeline,
			'readiness'   => $readiness,
			'data'        => $data,
		];
	}

	/**
	 * Preserve a business refusal only after proving the owned rollback.
	 *
	 * @param IARF_LMS_Course_Lifecycle_Transaction $transaction Owned transaction.
	 * @param WP_Error                              $error Original finite error.
	 * @return WP_Error Original refusal or unknown rollback outcome.
	 */
	private function abort_media_transaction( IARF_LMS_Course_Lifecycle_Transaction $transaction, WP_Error $error ): WP_Error {
		global $wpdb;

		if ( true === ( new IARF_Database_Transaction_Control( $wpdb ) )->transaction_state() && true === $transaction->rollback() ) {
			return $error;
		}
		return new WP_Error(
			'media_track_rollback_failed',
			'Could not verify the media track rollback.',
			array(
				'status'                  => 503,
				'retryable'               => false,
				'outcome'                 => 'unknown',
				'reconciliation_required' => true,
				'original_error'          => $error->get_error_code(),
			)
		);
	}

	/**
	 * Require active ownership before the sole irreversible control attempt.
	 *
	 * @param IARF_LMS_Course_Lifecycle_Transaction $transaction Owned transaction.
	 * @param string                                $operation Finite update or deletion label.
	 * @return true|WP_Error Acknowledged commit or unknown outcome.
	 */
	private function commit_media_transaction( IARF_LMS_Course_Lifecycle_Transaction $transaction, string $operation ): true|WP_Error {
		global $wpdb;

		if ( true !== ( new IARF_Database_Transaction_Control( $wpdb ) )->transaction_state() || true !== $transaction->commit() ) {
			return $this->media_commit_error( $operation );
		}
		return true;
	}

	/**
	 * Return the finite refusal for every uncertain commit outcome.
	 *
	 * @param string $operation Finite update or deletion label.
	 * @return WP_Error Unknown commit outcome requiring reconciliation.
	 */
	private function media_commit_error( string $operation ): WP_Error {
		$message = 'deletion' === $operation ? 'Could not commit the media track deletion.' : 'Could not commit the media track update.';
		return new WP_Error(
			'media_track_commit_failed',
			$message,
			array(
				'status'                  => 503,
				'retryable'               => false,
				'outcome'                 => 'unknown',
				'reconciliation_required' => true,
			)
		);
	}

	/**
	 * Refuse caller-owned or unknown SQL before media preparation or controls.
	 *
	 * @return true|WP_Error Idle proof or finite refusal without caller writes.
	 */
	private function require_idle_media_connection(): true|WP_Error {
		global $wpdb;

		$state = ( new IARF_Database_Transaction_Control( $wpdb ) )->transaction_state();
		if ( true === $state ) {
			return new WP_Error(
				'media_track_transaction_active',
				'Media track operations require an idle database connection.',
				array(
					'status'    => 409,
					'retryable' => false,
				)
			);
		}
		if ( false !== $state ) {
			return new WP_Error(
				'media_track_transaction_state_unknown',
				'Could not verify the media track transaction state.',
				array(
					'status'    => 503,
					'retryable' => false,
				)
			);
		}
		return true;
	}

    /** Authoritative hash of the selected ready source; track.source_hash is a derivative binding. */
    private function selected_canonical_subtitle_hash_for_save( $course_id, $track_id, $entity_type, $entity_id, $timeline, $language ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT s.source_hash AS projected_hash,v.source_hash AS canonical_hash
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id AND s.is_default=1 AND s.readiness_status='ready'
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.id=%d AND t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d
               AND t.role='subtitle' AND t.language_code=%s AND t.timeline_group=%s
               AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s
               AND v.readiness_status='ready' AND v.source_type='local_file'
             LIMIT 1 FOR UPDATE",
            (int) $track_id, (int) $course_id, $entity_type, (int) $entity_id, $language, $timeline, $language, $timeline
        ), ARRAY_A );
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'source_subtitle_lookup_failed', 'The selected source subtitle could not be checked.', [ 'status' => 500 ] );
        if ( ! $row ) return '';
        $hash = strtolower( (string) $row['canonical_hash'] );
        if ( ! preg_match( '/^[a-f0-9]{64}$/', $hash ) || ! hash_equals( $hash, strtolower( (string) $row['projected_hash'] ) ) ) {
            return new WP_Error( 'source_subtitle_hash_conflict', 'The selected canonical subtitle hash is inconsistent.', [ 'status' => 409 ] );
        }
        return $hash;
    }

    public function delete_media_track( $course_id, $track_id, $expected_revision ) {
        global $wpdb;
		$idle = $this->require_idle_media_connection();
		if ( is_wp_error( $idle ) ) {
			return $idle;
		}
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( 'delete_media_track' );
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$commit_attempted = false;
		try {
	        $check = $this->revision_store->assert_expected_revision( $course_id, $expected_revision, true );
	        if ( is_wp_error( $check ) ) {
	            return $this->abort_media_transaction( $transaction, $check );
	        }
	        $track = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_media_tracks WHERE id = %d AND course_id = %d", $track_id, $course_id ) );
	        if ( ! $track ) {
	            return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_not_found', 'Media track not found.', [ 'status' => 404 ] ) );
	        }
	        if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_media_sources', [ 'track_id' => $track_id ] ) ) {
	            return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_delete_failed', 'Could not delete media track sources.', [ 'status' => 500 ] ) );
	        }
	        $ok = $wpdb->delete( $wpdb->prefix . 'iarf_lms_media_tracks', [ 'id' => $track_id, 'course_id' => $course_id ] );
	        if ( false === $ok ) { return $this->abort_media_transaction( $transaction, new WP_Error( 'media_track_delete_failed', 'Could not delete media track.', [ 'status' => 500 ] ) ); }
	        $revision = $this->revision_store->advance_course_revision( $course_id, 'dirty' );
	        if ( is_wp_error( $revision ) ) { return $this->abort_media_transaction( $transaction, $revision ); }
			$commit_attempted = true;
			$committed        = $this->commit_media_transaction( $transaction, 'deletion' );
			if ( is_wp_error( $committed ) ) {
				return $committed;
			}
		} catch ( Throwable $error ) {
			if ( $commit_attempted ) {
				return $this->media_commit_error( 'deletion' );
			}
			return $this->abort_media_transaction(
				$transaction,
				new WP_Error( 'media_track_delete_failed', 'Could not delete media track.', array( 'status' => 500 ) )
			);
		}
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return [ 'success' => true, 'content_revision' => $revision ];
    }

    private function is_course_media_language( $course_id, $language ) {
        global $wpdb;
        if ( ! $language || 'und' === $language ) return false;
        $source = IARF_LMS_Language_Registry::normalize_language( $wpdb->get_var( $wpdb->prepare(
            "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
            (int) $course_id
        ) ) );
        return $language === $source || $this->localization_workflow->is_course_target_language( $course_id, $language );
    }

    /**
     * Return the source cue hash for the one ready, canonical source subtitle
     * matching an entity/timeline. Callers hold the course revision lock, so
     * this both establishes and serializes a target subtitle's provenance.
     */
    private function canonical_source_subtitle_hash( $course_id, $entity_type, $entity_id, $timeline_group ) {
        global $wpdb;
        $source_language = IARF_LMS_Language_Registry::normalize_language( $wpdb->get_var( $wpdb->prepare(
            "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id=%d",
            (int) $course_id
        ) ) );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'media_track_course_read_failed', 'The course source language could not be read.', array( 'status' => 503 ) );
		}
        if ( ! $source_language || 'und' === $source_language ) {
            return new WP_Error( 'canonical_source_subtitle_required', 'A target subtitle needs a configured canonical source subtitle first.', [ 'status' => 409 ] );
        }
        $timeline_group = sanitize_key( $timeline_group ) ?: 'original';
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT s.id AS source_id,s.track_id,s.library_version_id,s.source_hash AS projected_source_hash,v.source_hash AS canonical_source_hash
             FROM {$wpdb->prefix}iarf_lms_media_tracks t
             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s ON s.track_id=t.id
             INNER JOIN {$wpdb->prefix}free_library_item_versions v ON v.id=s.library_version_id
             WHERE t.course_id=%d AND t.entity_type=%s AND t.entity_id=%d
               AND t.role='subtitle' AND t.language_code=%s AND t.timeline_group=%s
               AND t.readiness_status='ready' AND s.is_default=1 AND s.readiness_status='ready'
               AND v.version_role='subtitle' AND v.language_code=%s AND v.timeline_group=%s
               AND v.readiness_status='ready' AND v.source_type='local_file'
               AND v.provider_managed=1 AND v.playback_compatible=1
             LIMIT 1 FOR UPDATE",
            (int) $course_id,
            sanitize_key( $entity_type ),
            (int) $entity_id,
            $source_language,
            $timeline_group,
            $source_language,
            $timeline_group
        ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'canonical_source_subtitle_read_failed', 'The canonical source subtitle could not be read.', array( 'status' => 503 ) );
		}
        $hash = strtolower( (string) ( $row['canonical_source_hash'] ?? '' ) );
        if ( ! $row || ! preg_match( '/^[a-f0-9]{64}$/', $hash ) ) {
            return new WP_Error( 'canonical_source_subtitle_required', 'A target subtitle needs a ready canonical source subtitle for the same content and timeline.', [ 'status' => 409 ] );
        }
        if ( ! hash_equals( $hash, strtolower( (string) ( $row['projected_source_hash'] ?? '' ) ) ) ) {
            $projected = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_media_sources SET updated_at = CASE WHEN source_hash = %s THEN updated_at ELSE UTC_TIMESTAMP() END, source_hash = %s WHERE id = %d AND track_id = %d AND library_version_id = %d AND readiness_status = 'ready'", $hash, $hash, (int) $row['source_id'], (int) $row['track_id'], (int) $row['library_version_id'] ) );
            if ( 1 !== (int) $projected ) {
                return new WP_Error( 'canonical_source_subtitle_fence_conflict', 'The canonical source subtitle changed. Reload before saving a target subtitle.', [ 'status' => 409 ] );
            }
        }
        return $hash;
    }

	/**
	 * Replace pins using the already admitted current canonical version facts.
	 *
	 * @param int    $track_id Owned track identity.
	 * @param mixed  $sources Existing source payload.
	 * @param string $track_role Canonical role.
	 * @param string $track_language Canonical language.
	 * @param string $track_timeline Canonical timeline.
	 * @param string $entity_type Existing course entity type.
	 * @param string $dub_mode Existing realization mode.
	 * @param array  $held_versions Locked and authorized canonical facts.
	 * @phpstan-param array<int,array{version:array<string,mixed>,item:array<string,mixed>|null}> $held_versions
	 * @return true|WP_Error Replacement result.
	 */
	private function replace_media_sources( $track_id, $sources, $track_role, $track_language, $track_timeline, $entity_type = '', $dub_mode = '', $held_versions = array() ) {
		return IARF_LMS_Media_Source_Writer::replace( $track_id, $sources, $track_role, $track_language, $track_timeline, $entity_type, $dub_mode, $held_versions );
	}

}
