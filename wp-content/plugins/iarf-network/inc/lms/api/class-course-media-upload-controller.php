<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/../services/class-lms-connections.php';

final class IARF_LMS_Course_Media_Upload_Controller {
    private $localization_service;
    private $subtitle_workspace_service;
    private $check_edit_permission_callback;
    private $feature_is_enabled_callback;
    private $feature_disabled_error_callback;

    public function __construct( $localization_service, $subtitle_workspace_service, callable $check_edit_permission, callable $feature_is_enabled, callable $feature_disabled_error ) {
        $this->localization_service = $localization_service;
        $this->subtitle_workspace_service = $subtitle_workspace_service;
        $this->check_edit_permission_callback = $check_edit_permission;
        $this->feature_is_enabled_callback = $feature_is_enabled;
        $this->feature_disabled_error_callback = $feature_disabled_error;
    }

    /** Bootstrap one new canonical subtitle track from bounded timed-text JSON input. */
    public function import_subtitle_text( $request ) {
        $course_id = (int) $request['id'];
        if ( ! $this->feature_enabled( 'localization_editor', $course_id ) ) return $this->feature_disabled( 'Localized media authoring' );
        if ( ! $this->subtitle_workspace_service ) return new WP_Error( 'subtitle_workspace_unavailable', 'The subtitle parser is unavailable.', [ 'status' => 503 ] );
        if ( ! $this->check_edit_perm( $course_id ) ) return new WP_Error( 'forbidden', 'Only a course manager may import the initial subtitle track.', [ 'status' => 403 ] );

        $params = (array) $request->get_json_params();
        $text = $params['subtitle_text'] ?? null;
        if ( ! is_string( $text ) || '' === trim( $text ) ) {
            return new WP_Error( 'subtitle_text_required', 'subtitle_text must contain VTT or SRT timed text.', [ 'status' => 400 ] );
        }
        $parsed = $this->subtitle_workspace_service->parse_subtitle_contents( $text );
        if ( is_wp_error( $parsed ) ) return $parsed;
        $canonical_vtt = $this->subtitle_workspace_service->render_vtt( $parsed );
        if ( is_wp_error( $canonical_vtt ) ) return $canonical_vtt;

        $upload = new WP_REST_Request( 'POST', '/iarf-lms/v1/courses/' . $course_id . '/media-uploads/file' );
        $upload->set_url_params( [ 'id' => $course_id ] );
        $upload_body = [
            'entity_type' => (string) $request['entity_type'],
            'entity_id' => (int) $request['entity_id'],
            'role' => 'subtitle',
            'language' => (string) $request['language'],
            'timeline_group' => (string) ( $params['timeline_group'] ?? $request->get_param( 'timeline_group' ) ?: 'original' ),
            'expected_revision' => (int) ( $params['expected_revision'] ?? 0 ),
            'announce_on_publish' => array_key_exists( 'announce_on_publish', $params ) ? rest_sanitize_boolean( $params['announce_on_publish'] ) : true,
        ];
        $upload->set_body_params( $upload_body );
        $context = $this->media_upload_context( $upload );
        if ( is_wp_error( $context ) ) return $context;
        $existing = $this->find_media_upload_track( $context );
        if ( is_wp_error( $existing ) ) return $existing;
        if ( $existing ) {
            return new WP_Error( 'subtitle_bootstrap_track_exists', 'A subtitle track already owns this entity, language, and timeline. Use subtitle draft/apply for wording changes; use guarded Drive replacement for changed timing or cue segmentation.', [ 'status' => 409, 'existing_track_id' => (int) $existing['id'], 'mcp_tool' => 'iarf_lms_translations', 'next_actions' => [ 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft', 'start_drive_upload', 'complete_drive_upload' ], 'replacement_guards' => [ 'subtitle_edit_mode' => 'replace_file', 'required_fields' => [ 'track_id', 'timeline_group', 'expected_revision', 'expected_subtitle_hash' ] ] ] );
        }

        // WordPress loads this file in wp-admin only.
        if ( ! function_exists( 'wp_tempnam' ) ) require_once ABSPATH . 'wp-admin/includes/file.php';
        $temporary_file = wp_tempnam( 'lms-subtitle-import.vtt' );
        if ( ! $temporary_file || false === file_put_contents( $temporary_file, $canonical_vtt ) ) {
            if ( $temporary_file ) @unlink( $temporary_file );
            return new WP_Error( 'subtitle_import_file_write_failed', 'The validated subtitle text could not be staged for canonical import.', [ 'status' => 500 ] );
        }
        $upload->set_file_params( [ 'file' => [
            'name' => 'subtitles-' . sanitize_file_name( (string) $request['language'] ) . '.vtt',
            'tmp_name' => $temporary_file,
            'type' => 'text/vtt',
            'size' => strlen( $canonical_vtt ),
            'error' => UPLOAD_ERR_OK,
        ] ] );
        try {
            $result = $this->upload_course_media_file( $upload );
        } finally {
            @unlink( $temporary_file );
        }
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    /** Upload a binary and immediately persist its canonical typed LMS source. */
    public function upload_course_media_file( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        $files = $request->get_file_params();
        if ( empty( $files['file'] ) ) return new WP_Error( 'no_file', 'A file is required.', [ 'status' => 400 ] );

        $extra = [
            'visibility' => 'private',
            'storage_provider' => 'subtitle' === $context['role'] ? 'local' : sanitize_key( (string) $request->get_param( 'storage_provider' ) ),
        ];
        $library = $this->dispatch_library_media_request( '/free-library/v1/uploads/file', $context, $extra, $files );
        if ( is_wp_error( $library ) ) return $library;
        return $this->commit_library_upload( $context, $library );
    }

    /** Create a pending Drive version and processing LMS source before the caller PUTs bytes. */
    public function start_course_media_drive_upload( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        $expected_sha256 = $this->drive_subtitle_preflight( $request, $context );
        if ( is_wp_error( $expected_sha256 ) ) return $expected_sha256;
        $document_declaration = $this->resource_document_declaration( $request, $context );
        if ( is_wp_error( $document_declaration ) ) return $document_declaration;
        $extra = [
            'file_name' => sanitize_file_name( (string) $request->get_param( 'file_name' ) ),
            'file_type' => sanitize_text_field( (string) $request->get_param( 'file_type' ) ),
            'file_size' => (int) $request->get_param( 'file_size' ),
        ];
        if ( '' !== $expected_sha256 ) $extra['expected_sha256'] = $expected_sha256;
        $extra = array_merge( $extra, $document_declaration );
        $library = $this->dispatch_library_media_request( '/free-library/v1/uploads/gdrive-url', $context, $extra );
        if ( is_wp_error( $library ) ) return $library;
        return $this->commit_library_upload( $context, $library );
    }

    /** Adopt an existing Drive object into the canonical Library/LMS lifecycle. */
    public function adopt_course_media_drive_file( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        if ( 'subtitle' === $context['role'] ) {
            return new WP_Error( 'subtitle_drive_adopt_unsupported', 'Subtitles cannot adopt an existing Drive file. Use start_drive_upload, PUT raw bytes to the returned upload URL, then complete_drive_upload. For an existing track, draft/apply changes wording; guarded Drive replacement changes timing or cue segmentation.', [ 'status' => 409, 'workflow' => 'subtitle_drive_upload', 'mcp_tool' => 'iarf_lms_media', 'first_track_action' => 'start_drive_upload', 'existing_track_actions' => [ 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft', 'start_drive_upload', 'complete_drive_upload' ] ] );
        }
        $gdrive_id = sanitize_text_field( (string) $request->get_param( 'gdrive_id' ) );
        if ( '' === $gdrive_id ) {
            return new WP_Error( 'gdrive_id_required', 'An existing Google Drive file ID is required.', [ 'status' => 400 ] );
        }
        $library = $this->dispatch_library_media_request( '/free-library/v1/uploads/gdrive-adopt', $context, [
            'gdrive_id' => $gdrive_id,
            'visibility' => 'private',
        ] );
        if ( is_wp_error( $library ) ) return $library;
        return $this->commit_library_upload( $context, $library );
    }

    /** Complete the same staged Drive identity; a replacement version is never silently accepted. */
    public function complete_course_media_drive_upload( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        $document_declaration = $this->resource_document_declaration( $request, $context );
        if ( is_wp_error( $document_declaration ) ) return $document_declaration;
        $preflight = '';
        if ( 'subtitle' === $context['role'] ) {
            $preflight = $this->drive_subtitle_preflight( $request, $context );
            if ( is_wp_error( $preflight ) ) return $preflight;
        }
        $version_id = (int) $request->get_param( 'library_version_id' );
        $extra = [
            'gdrive_id' => sanitize_text_field( (string) $request->get_param( 'gdrive_id' ) ),
            'staged_file_id' => $version_id,
            'auto_select_cover' => false,
            'visibility' => 'private',
        ];
        if ( 'subtitle' === $context['role'] ) {
            if ( '' !== $preflight ) $extra['expected_sha256'] = $preflight;
            $file_size = (int) $request->get_param( 'file_size' );
            if ( $file_size > 0 ) $extra['file_size'] = $file_size;
        }
        $extra = array_merge( $extra, $document_declaration );
        $library = $this->dispatch_library_media_request( '/free-library/v1/uploads/process-gdrive-file', $context, $extra );
        if ( is_wp_error( $library ) ) return $library;
        if ( (int) ( $library['library_version_id'] ?? 0 ) !== $version_id ) {
            return new WP_Error( 'library_version_identity_changed', 'Drive completion returned a different canonical version.', [ 'status' => 409 ] );
        }
        return $this->commit_library_upload( $context, $library );
    }

    /** Forward only server-validated document declarations to Library staging. */
    private function resource_document_declaration( $request, array $context ) {
        $operation_id = $request->get_param( 'resource_upload_id' );
        $is_document = 'attachment' === $context['entity_type'] && 'main' === $context['role'];
        if ( null !== $operation_id && ( ! $is_document || ! is_string( $operation_id ) || ! preg_match( '/^[a-f0-9]{64}$/D', $operation_id ) ) ) {
            return new WP_Error( 'resource_upload_identity_invalid', 'resource_upload_id must identify one attachment document upload.', [ 'status' => 400 ] );
        }
        if ( ! $is_document ) return [];
        $declaration = [];
        if ( null !== $operation_id ) $declaration['resource_upload_id'] = $operation_id;
        $digest = $request->get_param( 'expected_sha256' );
        if ( null !== $digest && '' !== $digest ) {
            if ( ! is_string( $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) ) return new WP_Error( 'resource_upload_digest_invalid', 'expected_sha256 must be the original document SHA-256.', [ 'status' => 400 ] );
            $declaration['expected_sha256'] = $digest;
        }
        $bytes = $request->get_param( 'file_size' );
        if ( null !== $bytes ) {
            if ( ! is_numeric( $bytes ) || (string) (int) $bytes !== (string) $bytes || (int) $bytes < 1 || (int) $bytes > 104857600 ) return new WP_Error( 'resource_upload_size_invalid', 'file_size must be a positive document size of at most 100 MB.', [ 'status' => 400 ] );
            $declaration['file_size'] = (int) $bytes;
        }
        return $declaration;
    }

    /** Stage a canonical YouTube version before exposing the provider upload URL. */
    public function start_course_media_youtube_upload( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        if ( 'dub' === $context['role'] && 'alternate_audio' === ( $context['dub_mode'] ?? '' ) ) {
            return new WP_Error( 'youtube_alternate_audio_upload_unsupported', 'The YouTube upload API creates a new video. Link an existing video with the alternate audio track, or keep the audio master in the Library/Drive.', [ 'status' => 409 ] );
        }
		$declaration = array(
			'title'          => sanitize_text_field( (string) $request->get_param( 'title' ) ),
			'description'    => wp_kses_post( (string) $request->get_param( 'description' ) ),
			'privacy_status' => sanitize_key( (string) $request->get_param( 'privacy_status' ) ) ?: 'unlisted',
			'language'       => $context['language_code'],
		);
		foreach ( array( 'file_name', 'file_size', 'file_type', 'expected_sha256' ) as $field ) {
			if ( null !== $request->get_param( $field ) ) {
				$declaration[ $field ] = $request->get_param( $field );
			}
		}
		$library = $this->dispatch_library_media_request( '/free-library/v1/uploads/youtube-url', $context, $declaration );
        if ( is_wp_error( $library ) ) return $library;
        return $this->commit_library_upload( $context, $library );
    }

    /** Link an existing YouTube video without allocating an unused resumable upload session. */
    public function link_course_media_youtube( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        if ( ! IARF_LMS_Connections::library() ) return $this->link_network_youtube( $request, $context );
        $library = $this->dispatch_library_media_request( '/free-library/v1/uploads/youtube-link', $context, [
            'provider_ref' => sanitize_text_field( (string) $request->get_param( 'provider_ref' ) ),
            'title' => sanitize_text_field( (string) $request->get_param( 'title' ) ),
        ] );
        if ( is_wp_error( $library ) ) return $library;
        return $this->commit_library_upload( $context, $library );
    }

    /**
     * Without the Library a YouTube address is the track's own ready source; it has no Library version.
     */
    private function link_network_youtube( $request, array $context ) {
        if ( ! in_array( (string) $context['role'], [ 'main', 'dub' ], true ) ) {
            return new WP_Error( 'youtube_role_unsupported', 'A YouTube address can be linked only to a main or dub recording.', [ 'status' => 400 ] );
        }
        $provider_ref = sanitize_text_field( (string) $request->get_param( 'provider_ref' ) );
        if ( ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $provider_ref ) ) {
            return new WP_Error( 'invalid_youtube_video_id', 'YouTube sources require an 11-character video ID.', [ 'status' => 400 ] );
        }
        $track = $this->find_media_upload_track( $context );
        if ( is_wp_error( $track ) ) return $track;

        // Mirrors commit_library_upload: the address becomes the selected source; replace_sources drops the rest.
        $replacement = ! empty( $context['replace_sources'] );
        $sources = [];
        if ( ! $replacement ) {
            foreach ( $track ? (array) ( $track['sources'] ?? [] ) : [] as $source ) {
                if ( 'youtube' === (string) ( $source['provider'] ?? '' ) && $provider_ref === (string) ( $source['provider_ref'] ?? '' ) ) continue;
                $source['is_default'] = 0;
                $sources[] = $source;
            }
        }
        $sources[] = [ 'provider' => 'youtube', 'provider_ref' => $provider_ref, 'readiness_status' => 'ready', 'is_default' => 1 ];

        $saved = $this->localization_service->save_media_track( (int) $context['course_id'], $track ? (int) $track['id'] : 0, [
            'entity_type' => $context['entity_type'],
            'entity_id' => (int) $context['entity_id'],
            'role' => $context['role'],
            'dub_mode' => $context['dub_mode'] ?? '',
            'language' => $context['language_code'],
            'timeline_group' => $context['timeline_group'],
            'label' => $track['label'] ?? sanitize_text_field( (string) $request->get_param( 'title' ) ),
            'readiness_status' => 'ready',
            'is_default' => $track ? ! empty( $track['is_default'] ) : true,
            'sort_order' => (int) ( $track['sort_order'] ?? 0 ),
            'announce_on_publish' => array_key_exists( 'announce_on_publish', $context )
                ? ! empty( $context['announce_on_publish'] )
                : ( $track ? ! empty( $track['announce_on_publish'] ) : true ),
            'sources' => $sources,
            'expected_revision' => (int) $context['expected_revision'],
            'expected_selected_subtitle_hash' => '',
        ] );
        if ( is_wp_error( $saved ) ) return $saved;

        return array_merge( [
            'success' => true,
            'library_version_id' => 0,
            'library_version' => [],
            'source_hash' => '',
            'media_track' => $saved['media_track'],
            'content_revision' => (int) $saved['content_revision'],
            'replacement_applied' => $replacement,
            'subtitle_replacement_receipt' => null,
        ], $replacement ? [ 'published_recording_unchanged' => true ] : [] );
    }

    /** Claim the completed provider ID and promote the exact pending source to ready. */
    public function claim_course_media_youtube_upload( $request ) {
        $context = $this->media_upload_context( $request );
        if ( is_wp_error( $context ) ) return $context;
        $version_id = (int) $request->get_param( 'library_version_id' );
        $library = $this->dispatch_library_media_request( '/free-library/v1/uploads/provider-claim', $context, [
            'provider' => 'youtube',
            'library_version_id' => $version_id,
            'provider_ref' => sanitize_text_field( (string) $request->get_param( 'provider_ref' ) ),
        ] );
        if ( is_wp_error( $library ) ) return $library;
        if ( (int) ( $library['library_version_id'] ?? 0 ) !== $version_id ) {
            return new WP_Error( 'library_version_identity_changed', 'Provider claim returned a different canonical version.', [ 'status' => 409 ] );
        }
        return $this->commit_library_upload( $context, $library );
    }

    /**
     * Gate Drive subtitle uploads: validated SRT/VTT only, 2 MiB cap, and
     * explicit predecessor guards for existing ready tracks.
     * Adopting an existing Drive file as a subtitle stays unsupported.
     *
     * @return string|WP_Error Normalized expected_sha256 ('' when absent).
     */
    private function drive_subtitle_preflight( $request, &$context ) {
        $expected_sha256 = strtolower( trim( (string) $request->get_param( 'expected_sha256' ) ) );
        if ( '' !== $expected_sha256 && ! preg_match( '/^[a-f0-9]{64}$/', $expected_sha256 ) ) {
            return new WP_Error( 'expected_sha256_invalid', 'expected_sha256 must be a lowercase SHA-256 hash.', [ 'status' => 400 ] );
        }
        if ( 'subtitle' !== $context['role'] ) return $expected_sha256;
        $is_start = '' !== (string) $request->get_param( 'file_name' );
        if ( $is_start ) {
            $file_name = sanitize_file_name( (string) $request->get_param( 'file_name' ) );
            $extension = strtolower( (string) pathinfo( $file_name, PATHINFO_EXTENSION ) );
            $file_type = strtolower( trim( (string) $request->get_param( 'file_type' ) ) );
            $allowed_mimes = [
                'srt' => [ 'application/x-subrip', 'text/plain', 'text/srt' ],
                'vtt' => [ 'text/vtt', 'text/plain' ],
            ];
            if ( ! isset( $allowed_mimes[ $extension ] ) || ! in_array( $file_type, $allowed_mimes[ $extension ], true ) ) {
                return new WP_Error( 'subtitle_drive_type_unsupported', 'Drive subtitle uploads must be an SRT or WebVTT file with a matching MIME type.', [ 'status' => 415 ] );
            }
            $file_size = (int) $request->get_param( 'file_size' );
            if ( $file_size < 1 || $file_size > 2097152 ) {
                return new WP_Error( 'subtitle_drive_size_invalid', 'Drive subtitle files must be between 1 byte and 2 MiB.', [ 'status' => 413, 'maximum_bytes' => 2097152 ] );
            }
        } else {
            $file_size = (int) $request->get_param( 'file_size' );
            if ( $file_size > 2097152 ) {
                return new WP_Error( 'subtitle_drive_size_invalid', 'Drive subtitle files must be between 1 byte and 2 MiB.', [ 'status' => 413, 'maximum_bytes' => 2097152 ] );
            }
        }
        $track = $this->find_media_upload_track( $context );
        if ( is_wp_error( $track ) ) return $track;
        $replacement = ! empty( $context['subtitle_replacement'] );
        if ( $replacement && ! $track ) return new WP_Error( 'subtitle_track_not_found', 'The selected subtitle track does not exist.', [ 'status' => 404 ] );
        if ( $track ) {
            $staged_version_id = $is_start ? 0 : (int) $request->get_param( 'library_version_id' );
            if ( ! $is_start ) {
                $staged = false;
                foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                    if ( (int) ( $source['library_version_id'] ?? 0 ) === $staged_version_id && 'processing' === (string) ( $source['readiness_status'] ?? '' ) ) $staged = true;
                }
                if ( ! $staged ) return new WP_Error( 'subtitle_staged_version_mismatch', 'The staged version does not belong to this subtitle track.', [ 'status' => 409 ] );
            }
            $selected = null;
            foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                if ( 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) continue;
                if ( $staged_version_id > 0 && (int) ( $source['library_version_id'] ?? 0 ) === $staged_version_id ) continue;
                if ( $replacement ) { if ( ! empty( $source['is_default'] ) ) $selected = $source; continue; }
                return new WP_Error( 'subtitle_bootstrap_track_exists', 'A subtitle track already owns this entity, language, and timeline. Use subtitle draft/apply for wording changes; use guarded Drive replacement for changed timing or cue segmentation.', [ 'status' => 409, 'existing_track_id' => (int) $track['id'], 'mcp_tool' => 'iarf_lms_translations', 'next_actions' => [ 'subtitle_workspace', 'save_subtitle_draft', 'apply_subtitle_draft', 'start_drive_upload', 'complete_drive_upload' ], 'replacement_guards' => [ 'subtitle_edit_mode' => 'replace_file', 'required_fields' => [ 'track_id', 'timeline_group', 'expected_revision', 'expected_subtitle_hash' ] ] ] );
            }
            if ( $replacement ) {
                if ( ! $selected ) return new WP_Error( 'subtitle_ready_source_required', 'The selected subtitle track has no ready default source.', [ 'status' => 409 ] );
                $old = $this->canonical_subtitle_version_snapshot( (int) $selected['library_version_id'], (string) ( $selected['source_hash'] ?? '' ), $context );
                if ( is_wp_error( $old ) ) return $old;
                if ( ! hash_equals( (string) $context['expected_subtitle_hash'], (string) $old['source_hash'] ) ) return new WP_Error( 'subtitle_source_hash_conflict', 'The selected canonical subtitle changed.', [ 'status' => 409, 'source_hash' => $old['source_hash'] ] );
                $context['previous_subtitle'] = $old + [ 'source_id' => (int) $selected['id'], 'library_version_id' => (int) $selected['library_version_id'] ];
            }
        }
        return $expected_sha256;
    }

    private function canonical_subtitle_version_snapshot( $version_id, $projected_hash, $context ) {
        global $wpdb;
        $version = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}free_library_item_versions WHERE id=%d", (int) $version_id ), ARRAY_A );
        if ( ! $version || 'subtitle' !== (string) $version['version_role'] || 'ready' !== (string) $version['readiness_status']
            || (string) $version['language_code'] !== (string) $context['language_code']
            || (string) $version['timeline_group'] !== (string) $context['timeline_group'] ) {
            return new WP_Error( 'subtitle_canonical_version_mismatch', 'The selected canonical subtitle version is unavailable or has a different identity.', [ 'status' => 409 ] );
        }
        if ( ! preg_match( '/^[a-f0-9]{64}$/', strtolower( $projected_hash ) ) ) return new WP_Error( 'subtitle_source_hash_conflict', 'The selected subtitle source has no valid canonical hash.', [ 'status' => 409 ] );
        return $this->subtitle_workspace_service->snapshot_version( $version, $projected_hash );
    }

    /** @param object $request REST request object. */
    private function media_upload_context( $request ) {
        if ( ! $this->localization_service ) {
            return new WP_Error( 'lms_localization_unavailable', 'Typed LMS media is unavailable.', [ 'status' => 503 ] );
        }
        $course_id = (int) ( $request->get_param( 'id' ) ?: $request->get_param( 'course_id' ) );
        if ( $course_id < 1 || ! $this->check_edit_perm( $course_id ) ) {
            return new WP_Error( 'forbidden', 'An editable course is required for media upload.', [ 'status' => 403 ] );
        }
        $context = $this->localization_service->assert_media_upload_context(
            $course_id,
            $request->get_param( 'entity_type' ),
            $request->get_param( 'entity_id' ),
            $request->get_param( 'role' ),
            $request->get_param( 'language' ) ?: $request->get_param( 'language_code' ),
            $request->get_param( 'timeline_group' ),
            $request->get_param( 'expected_revision' ),
            $request->get_param( 'dub_mode' )
        );
        if ( is_wp_error( $context ) ) return $context;
        $context['track_id'] = (int) $request->get_param( 'track_id' );
        $edit_mode = (string) ( $request->get_param( 'subtitle_edit_mode' ) ?? '' );
        if ( '' !== $edit_mode && ( 'subtitle' !== $context['role'] || 'replace_file' !== $edit_mode ) ) return new WP_Error( 'subtitle_edit_mode_invalid', 'subtitle_edit_mode must be replace_file for a subtitle upload.', [ 'status' => 400 ] );
        $context['subtitle_replacement'] = 'replace_file' === $edit_mode;
        if ( $context['subtitle_replacement'] ) {
            $route = method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
            if ( ! preg_match( '~^/iarf-lms/v1/courses/\d+/media-uploads/google-drive(?:/complete)?$~', $route ) ) {
                return new WP_Error( 'subtitle_replacement_route_unsupported', 'Subtitle file replacement requires the Drive start/complete lifecycle.', [ 'status' => 400 ] );
            }
            $expected_subtitle_hash = strtolower( trim( (string) $request->get_param( 'expected_subtitle_hash' ) ) );
            if ( $context['track_id'] < 1 || ! preg_match( '/^[a-f0-9]{64}$/', $expected_subtitle_hash ) ) return new WP_Error( 'subtitle_replacement_guard_required', 'Replacement requires track_id and expected_subtitle_hash.', [ 'status' => 400 ] );
            $context['expected_subtitle_hash'] = $expected_subtitle_hash;
        }
        $announce_on_publish = $request->get_param( 'announce_on_publish' );
        if ( null !== $announce_on_publish ) {
            $context['announce_on_publish'] = rest_sanitize_boolean( $announce_on_publish );
        }
        $replace_sources = $request->get_param( 'replace_sources' );
        $context['replace_sources'] = null !== $replace_sources
            ? rest_sanitize_boolean( $replace_sources )
            : false;
        $same_timing = $request->get_param( 'same_timing' );
        if ( null !== $same_timing ) {
            $context['same_timing'] = rest_sanitize_boolean( $same_timing );
        }
        if ( $context['replace_sources'] ) {
            if ( ! in_array( (string) $context['role'], [ 'main', 'dub' ], true ) ) {
                return new WP_Error( 'media_replace_sources_role_unsupported', 'replace_sources is available only for main or dub tracks.', [ 'status' => 400 ] );
            }
            if ( (int) $context['track_id'] < 1 ) {
                return new WP_Error( 'media_replace_sources_track_required', 'replace_sources requires an explicit existing track_id.', [ 'status' => 400 ] );
            }
            if ( ! array_key_exists( 'same_timing', $context ) || true !== $context['same_timing'] ) {
                return new WP_Error( 'media_replace_sources_timing_required', 'replace_sources requires same_timing=true.', [ 'status' => 400 ] );
            }
            $track = $this->find_media_upload_track( $context );
            if ( is_wp_error( $track ) ) return $track;
            if ( ! $track ) {
                return new WP_Error( 'media_track_not_found', 'The requested media track does not belong to this course.', [ 'status' => 404 ] );
            }
        }
        return $context;
    }

    private function dispatch_library_media_request( $path, $context, $extra = [], $files = [] ) {
        if ( ! IARF_LMS_Connections::library() ) {
            return new WP_Error( 'library_required', 'This upload needs the Library, which is not connected on this site.', [ 'status' => 409 ] );
        }
        $request = new WP_REST_Request( 'POST', $path );
        $request->set_body_params( array_merge( $extra, [
            'lms_course_id' => (int) $context['course_id'],
            'lms_entity_type' => $context['entity_type'],
            'lms_entity_id' => (int) $context['entity_id'],
            'version_role' => $context['role'],
            'language_code' => $context['language_code'],
            'timeline_group' => $context['timeline_group'],
            'expected_revision' => (int) $context['expected_revision'],
        ] ) );
        if ( $files ) $request->set_file_params( $files );
		$delegation = IARF_LMS_Library_Upload_Delegation::prepare( $path, $request->get_body_params() );
		if ( is_wp_error( $delegation ) ) {
			return $delegation;
		}
        $response = rest_do_request( $request );
        if ( $response->is_error() ) {
            return $response->as_error();
        }
        $data = (array) $response->get_data();
        if ( empty( $data['library_version_id'] ) || empty( $data['library_version'] ) ) {
            return new WP_Error( 'canonical_library_version_required', 'The Library did not return a canonical typed version.', [ 'status' => 502 ] );
        }
        return IARF_LMS_Library_Upload_Delegation::complete( $delegation, $data );
    }

    private function commit_library_upload( $context, $library ) {
        $version = (array) ( $library['library_version'] ?? [] );
        $version_id = (int) ( $library['library_version_id'] ?? 0 );
        if ( $version_id < 1
            || (string) ( $version['version_role'] ?? '' ) !== (string) $context['role']
            || (string) ( $version['language_code'] ?? '' ) !== (string) $context['language_code']
            || (string) ( $version['timeline_group'] ?? '' ) !== (string) $context['timeline_group'] ) {
            return new WP_Error( 'canonical_library_version_mismatch', 'The canonical Library version does not match the requested typed track.', [ 'status' => 409 ] );
        }

        $track = $this->find_media_upload_track( $context );
        if ( is_wp_error( $track ) ) return $track;
        $sources = $track ? (array) ( $track['sources'] ?? [] ) : [];
        $ready = 'ready' === ( $version['readiness_status'] ?? '' );
        $subtitle_replacement_applied = ! empty( $context['subtitle_replacement'] ) && $ready;
        $receipt = null;
        if ( $subtitle_replacement_applied ) {
            if ( ! $track || empty( $context['previous_subtitle'] ) ) return new WP_Error( 'subtitle_replacement_context_missing', 'The previous canonical subtitle is unavailable.', [ 'status' => 409 ] );
            // The REST projection omits storage fields required to read canonical bytes.
            $incoming = $this->canonical_subtitle_version_snapshot( $version_id, (string) ( $version['source_hash'] ?? '' ), $context );
            if ( is_wp_error( $incoming ) ) return $incoming;
            $previous = $context['previous_subtitle'];
            $changed_boundaries = 0;
            foreach ( $incoming['boundaries'] as $index => $boundary ) {
                if ( ! isset( $previous['boundaries'][$index] ) || $boundary !== $previous['boundaries'][$index] ) ++$changed_boundaries;
            }
            $changed_boundaries += max( 0, count( $previous['boundaries'] ) - count( $incoming['boundaries'] ) );
            $receipt = [
                'track_id' => (int) $track['id'],
                'previous_source_id' => (int) $previous['source_id'],
                'previous_library_version_id' => (int) $previous['library_version_id'],
                'previous_source_hash' => $previous['source_hash'],
                'current_library_version_id' => $version_id,
                'current_source_hash' => $incoming['source_hash'],
                'previous_cue_count' => $previous['cue_count'],
                'current_cue_count' => $incoming['cue_count'],
                'cue_count_delta' => $incoming['cue_count'] - $previous['cue_count'],
                'previous_timing_hash' => $previous['timing_hash'],
                'current_timing_hash' => $incoming['timing_hash'],
                'timing_changed' => ! hash_equals( $previous['timing_hash'], $incoming['timing_hash'] ),
                'cue_count_changed' => $previous['cue_count'] !== $incoming['cue_count'],
                'segmentation_changed' => $changed_boundaries > 0,
                'changed_indexed_boundaries' => $changed_boundaries,
                'previous_first_start' => $previous['first_start'],
                'current_first_start' => $incoming['first_start'],
                'previous_last_end' => $previous['last_end'],
                'current_last_end' => $incoming['last_end'],
                'publication_unchanged' => true,
            ];
        }
        $replace_sources = ! empty( $context['replace_sources'] );
        $replacement_applied = $replace_sources && $ready;
        $existing_default = false;
        $merged = [];
        if ( $replacement_applied ) {
            $merged[] = [
                'library_version_id' => $version_id,
                'readiness_status' => 'ready',
                'is_default' => 1,
            ];
        } else {
            $incoming_provider = sanitize_key( (string) ( $version['source_type'] ?? $version['provider'] ?? '' ) );
            foreach ( $sources as $source ) {
                // An upload started again takes the place of the one that never arrived. Should that one
                // finish after all, its completion comes through here and adds it again. Not so for captions:
                // their completion is refused unless the track still names them.
                $superseded = ! $ready
                    && 'subtitle' !== (string) $context['role']
                    && 'processing' === ( $source['readiness_status'] ?? '' )
                    && sanitize_key( (string) ( $source['provider'] ?? '' ) ) === $incoming_provider;
                if ( $superseded || (int) ( $source['library_version_id'] ?? 0 ) === $version_id ) {
                    $existing_default = $existing_default || ! empty( $source['is_default'] );
                    continue;
                }
                $merged[] = $source;
            }
            // A validated subtitle upload replaces the selected captions for this
            // logical track. Keep older sources, but do not leave them selected.
            $prefer_incoming = $ready && (
                'subtitle' === (string) $context['role']
                || ( 'youtube' === $incoming_provider && in_array( (string) $context['role'], [ 'main', 'dub' ], true ) )
            );
            if ( $prefer_incoming ) {
                foreach ( $merged as &$source ) $source['is_default'] = 0;
                unset( $source );
            }
            $merged[] = [
                'library_version_id' => $version_id,
                'readiness_status' => $ready ? 'ready' : 'processing',
                'is_default' => $prefer_incoming || $existing_default || empty( $merged ) ? 1 : 0,
            ];
        }
        $track_ready = false;
        foreach ( $merged as $source ) {
            if ( 'ready' === ( $source['readiness_status'] ?? '' ) ) { $track_ready = true; break; }
        }

        $saved = $this->localization_service->save_media_track( (int) $context['course_id'], $track ? (int) $track['id'] : 0, [
            'entity_type' => $context['entity_type'],
            'entity_id' => (int) $context['entity_id'],
            'role' => $context['role'],
            'dub_mode' => $context['dub_mode'] ?? '',
            'language' => $context['language_code'],
            'timeline_group' => $context['timeline_group'],
            'label' => $track['label'] ?? sanitize_text_field( (string) ( $version['original_filename'] ?? '' ) ),
            'readiness_status' => $track_ready ? 'ready' : 'processing',
            'is_default' => $track ? ! empty( $track['is_default'] ) : true,
            'sort_order' => (int) ( $track['sort_order'] ?? 0 ),
            'announce_on_publish' => array_key_exists( 'announce_on_publish', $context )
                ? ! empty( $context['announce_on_publish'] )
                : ( $track ? ! empty( $track['announce_on_publish'] ) : true ),
            'sources' => $merged,
            'expected_revision' => (int) $context['expected_revision'],
            'expected_selected_subtitle_hash' => ! empty( $context['subtitle_replacement'] ) ? (string) $context['expected_subtitle_hash'] : '',
        ] );
        if ( is_wp_error( $saved ) ) return $saved;

        $current_source_id = 0;
        if ( $subtitle_replacement_applied ) foreach ( (array) ( $saved['media_track']['sources'] ?? [] ) as $source ) {
            if ( (int) ( $source['library_version_id'] ?? 0 ) === $version_id ) $current_source_id = (int) ( $source['id'] ?? 0 );
        }

        $transport = [];
        foreach ( [ 'upload_url', 'upload_headers', 'upload_method', 'maximum_chunk_bytes', 'expires_at', 'gdrive_id', 'staged_file_id', 'previews', 'thumbnail_path', 'thumbnail_url', 'expected_sha256', 'original_sha256', 'canonical_sha256', 'cue_count', 'subtitle_archive', 'drive_archived', 'idempotent_replay' ] as $key ) {
            if ( array_key_exists( $key, $library ) ) $transport[$key] = $library[$key];
        }
        return array_merge( $transport, [
            'success' => true,
            'library_version_id' => $version_id,
            'library_version' => $version,
            'source_hash' => (string) ( $version['source_hash'] ?? '' ),
            'media_track' => $saved['media_track'],
            'content_revision' => (int) $saved['content_revision'],
            'replacement_applied' => (bool) ( $replacement_applied || $subtitle_replacement_applied ),
            'subtitle_replacement_receipt' => $receipt ? array_merge( $receipt, [ 'current_source_id' => $current_source_id, 'content_revision' => (int) $saved['content_revision'] ] ) : null,
        ], $replace_sources ? [ 'published_recording_unchanged' => true ] : [] );
    }

    private function find_media_upload_track( $context ) {
        $tracks = $this->localization_service->get_media_tracks( (int) $context['course_id'], true );
        $requested_track_id = (int) ( $context['track_id'] ?? 0 );
        foreach ( $tracks as $track ) {
            $same_identity = (string) $track['entity_type'] === (string) $context['entity_type']
                && (int) $track['entity_id'] === (int) $context['entity_id']
                && (string) $track['role'] === (string) $context['role']
                && (string) $track['language_code'] === (string) $context['language_code']
                && (string) $track['timeline_group'] === (string) $context['timeline_group'];
            if ( $requested_track_id && (int) $track['id'] === $requested_track_id ) {
                return $same_identity
                    ? $track
                    : new WP_Error( 'media_track_identity_mismatch', 'track_id belongs to a different entity, role, language, or timeline.', [ 'status' => 409 ] );
            }
            if ( ! $requested_track_id && $same_identity ) return $track;
        }
        if ( $requested_track_id ) return new WP_Error( 'media_track_not_found', 'The requested media track does not belong to this course.', [ 'status' => 404 ] );
        return null;
    }

    private function check_edit_perm( $course_id ) {
        return call_user_func( $this->check_edit_permission_callback, $course_id );
    }

    private function feature_enabled( $feature, $course_id = 0 ) {
        return call_user_func( $this->feature_is_enabled_callback, $feature, $course_id );
    }

    private function feature_disabled( $label ) {
        return call_user_func( $this->feature_disabled_error_callback, $label );
    }
}
