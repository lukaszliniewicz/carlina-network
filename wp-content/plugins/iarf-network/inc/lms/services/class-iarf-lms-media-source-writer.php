<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-media-source-url-policy.php';
require_once __DIR__ . '/class-lms-connections.php';

/** Owns the canonical write of media-source rows for one logical track. */
final class IARF_LMS_Media_Source_Writer {
	const MEDIA_PROVIDERS = array( 'library', 'youtube', 'google_drive', 'local', 'url' );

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
	public static function replace( $track_id, $sources, $track_role, $track_language, $track_timeline, $entity_type = '', $dub_mode = '', $held_versions = array() ) {
        global $wpdb;
        $track_timeline = sanitize_key( $track_timeline ) ?: 'original';
        $clean = [];
        foreach ( (array) $sources as $source ) {
            $source = (array) $source;
            $library_version_id = max( 0, (int) ( $source['library_version_id'] ?? 0 ) );
            $provider = sanitize_key( $source['provider'] ?? '' );
            if ( $provider && ! in_array( $provider, self::MEDIA_PROVIDERS, true ) ) return new WP_Error( 'invalid_media_provider', 'Invalid media provider.', [ 'status' => 400 ] );
            if ( ! $provider && ! $library_version_id ) return new WP_Error( 'invalid_media_provider', 'A media provider or canonical Library version is required.', [ 'status' => 400 ] );
            $readiness = sanitize_key( $source['readiness_status'] ?? 'draft' );
            if ( ! in_array( $readiness, [ 'draft', 'processing', 'ready', 'failed' ], true ) ) return new WP_Error( 'invalid_media_status', 'Invalid source readiness state.', [ 'status' => 400 ] );
            $provider_ref = sanitize_text_field( $source['provider_ref'] ?? '' );
            if ( ! $provider_ref && ! $library_version_id && empty( $source['source_url'] ) ) return new WP_Error( 'media_source_reference_required', 'A provider reference or Library version is required.', [ 'status' => 400 ] );
            $version = null;
            if ( $library_version_id ) {
				// Admission already holds current ownership, authority and version locks.
				$version = $held_versions[ $library_version_id ]['version'] ?? null;
                if ( ! $version ) return new WP_Error( 'library_version_not_found', 'The referenced Library version does not exist.', [ 'status' => 404, 'library_version_id' => $library_version_id ] );
                $version_role = sanitize_key( $version['version_role'] ?: 'main' );
				$translated_document_main = 'attachment' === $entity_type
                    && 'main' === $track_role
                    && 'translated_document' === $version_role
					&& self::is_nonvideo_document_version( $version );
                if ( $version_role !== $track_role && ! $translated_document_main ) return new WP_Error( 'media_role_mismatch', 'The Library version role does not match the logical LMS track.', [ 'status' => 409, 'library_version_id' => $library_version_id, 'version_role' => $version_role, 'track_role' => $track_role ] );
                $version_language = IARF_LMS_Language_Registry::normalize_language( $version['language_code'] ?? 'und' );
                if ( $version_language && 'und' !== $version_language && $version_language !== $track_language ) return new WP_Error( 'media_language_mismatch', 'The Library version language does not match the logical LMS track.', [ 'status' => 409, 'library_version_id' => $library_version_id, 'version_language' => $version_language, 'track_language' => $track_language ] );
                $version_timeline = sanitize_key( $version['timeline_group'] ?? 'original' ) ?: 'original';
                if ( $version_timeline !== $track_timeline ) return new WP_Error( 'media_timeline_mismatch', 'The Library version timeline does not match the logical LMS track. A recut must use a same-timeline version and its own subtitles.', [ 'status' => 409, 'library_version_id' => $library_version_id, 'version_timeline' => $version_timeline, 'track_timeline' => $track_timeline ] );
                if ( 'ready' === $readiness && ( $version['readiness_status'] ?? 'ready' ) !== 'ready' ) return new WP_Error( 'library_version_not_ready', 'A source cannot be marked ready while its Library version is not ready.', [ 'status' => 409, 'library_version_id' => $library_version_id ] );
                $source_type = sanitize_key( $version['source_type'] ?? '' );
                $derived_provider = in_array( $source_type, [ 'local_file', 'media_library_id' ], true ) ? 'library' : $source_type;
                if ( ! in_array( $derived_provider, self::MEDIA_PROVIDERS, true ) ) return new WP_Error( 'library_version_provider_unsupported', 'The Library version source type is not supported by the LMS player.', [ 'status' => 409, 'library_version_id' => $library_version_id, 'source_type' => $source_type ] );
                if ( $provider && $provider !== $derived_provider && !( 'local' === $provider && 'library' === $derived_provider ) ) return new WP_Error( 'media_provider_mismatch', 'The requested provider does not match the referenced Library version.', [ 'status' => 409, 'library_version_id' => $library_version_id, 'provider' => $provider, 'version_provider' => $derived_provider ] );
                $derived_ref = trim( (string) ( $version['source_value'] ?? '' ) );
                $source_pending = 'ready' !== $readiness && in_array( (string) ( $version['readiness_status'] ?? '' ), [ 'pending', 'draft', 'processing' ], true );
                if ( ( '' === $derived_ref || in_array( strtolower( $derived_ref ), [ '0', 'null', 'undefined' ], true ) ) && ! $source_pending ) return new WP_Error( 'library_version_source_missing', 'The referenced Library version has no usable provider source.', [ 'status' => 409, 'library_version_id' => $library_version_id ] );
                if ( $provider_ref && ! hash_equals( $derived_ref, $provider_ref ) ) return new WP_Error( 'media_provider_reference_mismatch', 'The requested provider reference does not match the referenced Library version.', [ 'status' => 409, 'library_version_id' => $library_version_id ] );
                $provider = $derived_provider;
                $provider_ref = $derived_ref;
                if ( 'url' === $provider && IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $derived_ref ) ) {
                    return new WP_Error( 'derived_media_delivery_url', 'Use the canonical Library file, not a generated download URL.', [ 'status' => 409 ] );
                }
                // Hydrated player URLs may return from a form. Store only the
                // canonical URL for link sources; file sources need no URL.
                $source['source_url'] = 'url' === $provider ? $derived_ref : '';
                $requires_standalone_playback = 'main' === $track_role
                    || ( 'dub' === $track_role && 'separate_video' === $dub_mode );
                if ( 'ready' === $readiness && 'attachment' !== $entity_type && $requires_standalone_playback && 'youtube' !== $provider && empty( $version['playback_compatible'] ) ) {
                    return new WP_Error( 'library_version_not_playable', 'A ready standalone video track must reference a browser-playable Library version.', [ 'status' => 409, 'library_version_id' => $library_version_id ] );
                }
            }
            // A YouTube address is its own canonical reference when the Library is not connected.
            $network_youtube = 'youtube' === $provider && ! IARF_LMS_Connections::library();
            if ( 'ready' === $readiness && ! $library_version_id && ! $network_youtube ) return new WP_Error( 'ready_media_library_version_required', 'Every ready source must reference its canonical Library version.', [ 'status' => 409, 'provider' => $provider ] );
            if ( 'youtube' === $provider && 'ready' === $readiness && ! preg_match( '/^[A-Za-z0-9_-]{11}$/', $provider_ref ) ) {
                return new WP_Error( 'invalid_youtube_video_id', 'YouTube sources require an 11-character video ID or a referenced Library version.', [ 'status' => 400 ] );
            }
            if ( in_array( $provider, [ 'library', 'local' ], true ) && ! $library_version_id ) return new WP_Error( 'library_version_required', 'Library and local sources must reference a Library version.', [ 'status' => 400 ] );
            $source_url = esc_url_raw( $source['source_url'] ?? '' );
            if ( IARF_LMS_Media_Source_URL_Policy::is_delivery_url( $source_url ) ) {
                return new WP_Error( 'derived_media_delivery_url', 'Generated download URLs cannot be stored as media sources.', [ 'status' => 409 ] );
            }
            $clean[] = [
                'track_id' => $track_id, 'provider' => $provider, 'provider_ref' => $provider_ref,
                'library_version_id' => $library_version_id, 'source_url' => $source_url,
                'readiness_status' => $readiness, 'provider_managed' => $version && ! empty( $version['provider_managed'] ) ? 1 : 0,
                // Network stores this only as a fence projection. Its value is
                // always taken from the canonical Library version, never a
                // caller-supplied media payload.
                'source_hash' => $version && preg_match( '/^[a-f0-9]{64}$/', (string) ( $version['source_hash'] ?? '' ) ) ? strtolower( (string) $version['source_hash'] ) : '',
                'is_default' => ! empty( $source['is_default'] ) ? 1 : 0,
            ];
        }
        if ( false === $wpdb->delete( $wpdb->prefix . 'iarf_lms_media_sources', [ 'track_id' => $track_id ] ) ) {
            return new WP_Error( 'media_source_save_failed', 'Could not replace media sources.', [ 'status' => 500 ] );
        }
        foreach ( $clean as $row ) {
            $row += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
            if ( false === $wpdb->insert( $wpdb->prefix . 'iarf_lms_media_sources', $row ) ) {
                return new WP_Error( 'media_source_save_failed', 'Could not save media source.', [ 'status' => 500 ] );
            }
        }
        return true;
    }
	/** Whether a translated document can be stored as an attachment's main source. */
	public static function is_nonvideo_document_version( array $version ): bool {
		$file_type = strtolower( trim( (string) ( $version['file_type'] ?? '' ) ) );
		$source_type = sanitize_key( $version['source_type'] ?? '' );
		return 'youtube' !== $source_type && in_array( $file_type, array(
			'document',
			'pdf',
			'epub',
			'application/pdf',
			'application/epub+zip',
			'application/x-epub+zip',
		), true );
	}
}
