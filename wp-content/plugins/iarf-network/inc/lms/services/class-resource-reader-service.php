<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-document-resource-resolver.php';
require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';
require_once __DIR__ . '/class-resource-reading-start-presenter.php';
if ( ! class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
	require_once __DIR__ . '/class-resource-reading-start-service.php';
}

/** Request-only links to the published Library reader, never storage references. */
final class IARF_LMS_Resource_Reader_Service {
	/**
	 * Add a query-free indication that the attachment has a routable source.
	 *
	 * @param object $course Course DTO to annotate.
	 * @return object The annotated course DTO.
	 */
	public static function annotate_download_sources( $course ) {
		$media_tracks = (array) ( $course->media_tracks ?? array() );
		self::map_materials(
			$course,
			static function ( $material ) use ( $media_tracks ) {
				$attachment_id                = (int) ( $material->id ?? 0 );
				$typed_version_id             = IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $media_tracks );
				$target                       = IARF_LMS_Attachment_Download_Source::target( $typed_version_id );
				$material->download_available = is_array( $target );
				return $material;
			}
		);
		return $course;
	}

    public static function enrich_course( $course ) {
        // Translator workspaces deliberately expose only the course proxy.
        $allowed = ! empty( $course->capabilities['can_view_content'] )
            && ( empty( $course->capabilities['can_translate'] ) || ! empty( $course->capabilities['can_manage_course'] ) );
        $materials = [];
        self::map_materials( $course, static function( $material ) use ( &$materials ) {
            unset( $material->reader_url, $material->reader_format, $material->reading_start_label, $material->reading_start_status, $material->reading_start_review_required );
            $materials[] = $material;
            return $material;
        } );
        if ( ! $allowed || ! $materials || ! function_exists( 'free_library_get_catalogue_url' ) ) return $course;
        $base = free_library_get_catalogue_url();
        if ( ! $base ) return $course;

		$media_tracks = (array) ( $course->media_tracks ?? array() );
		$item_ids     = array();
		foreach ( $materials as $material ) {
			$version_id = IARF_LMS_Attachment_Download_Source::version_id(
				(int) ( $material->id ?? 0 ),
				$media_tracks
			);
			if ( (int) ( $material->library_item_id ?? 0 ) > 0 && $version_id > 0 ) {
				$item_ids[] = (int) $material->library_item_id;
			}
		}
		$item_ids = array_values( array_unique( array_filter( $item_ids ) ) );
		if ( ! $item_ids ) {
			self::annotate_document_resources( $course, $allowed );
			self::present_reading_starts( $course, (string) $base, $media_tracks );
			return $course;
		}

        // One bounded query per course, not one per material. A published copy
		// must match BOTH the material's item and its exact selected version.
        // Do not link private source containers, arbitrary latest files, or
        // unpublished replacements. The reader independently enforces access.
        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per integer item ID; prepare() binds every item ID.
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT v.id,v.item_id,v.source_version_id,v.source_type,v.file_type,v.original_filename
             FROM {$wpdb->prefix}free_library_item_versions v
             INNER JOIN {$wpdb->prefix}free_library_items i ON i.id = v.item_id
             WHERE v.item_id IN ({$placeholders}) AND i.status = 'publish'
               AND v.readiness_status = 'ready' AND v.version_role IN ('main','translated_document')
               AND v.source_type IN ('google_drive','local_file','media_library_id')",
            $item_ids
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        if ( ! empty( $wpdb->last_error ) ) return $course;
        $by_item = [];
        foreach ( (array) $rows as $row ) $by_item[(int) $row->item_id][] = $row;
		self::map_materials(
			$course,
			static function ( $material ) use ( $by_item, $base, $media_tracks ) {
				$version_id = IARF_LMS_Attachment_Download_Source::version_id(
					(int) ( $material->id ?? 0 ),
					$media_tracks
				);
            if ( $version_id < 1 ) return $material;
            $candidates = [];
            foreach ( $by_item[(int) ( $material->library_item_id ?? 0 )] ?? [] as $version ) {
                if ( (int) $version->id === $version_id ) {
                    $candidates = [ $version ];
                    break;
                }
                if ( (int) $version->source_version_id === $version_id ) $candidates[] = $version;
            }
            if ( count( $candidates ) !== 1 ) return $material;
            $version = $candidates[0];
            $format = self::reader_format( $version );
            if ( $format ) {
                $material->reader_url = rtrim( $base, '/' ) . '/reader/' . (int) $version->id;
                $material->reader_format = $format;
            }
            return $material;
			}
		);
        self::annotate_document_resources( $course, $allowed );
		self::present_reading_starts( $course, (string) $base, $media_tracks );
        return $course;
    }

	/** Apply response-only navigation after document choice lookup is complete. */
	private static function present_reading_starts( $course, string $base, array $media_tracks ): void {
		$course_id = (int) ( $course->id ?? 0 );
		self::map_materials( $course, static function ( $material ) use ( $course_id, $base, $media_tracks ) {
			return IARF_LMS_Resource_Reading_Start_Presenter::enrich( $material, $course_id, $base, $media_tracks );
		} );
	}

    /**
	 * Batch Library descriptors for primary and curated-option materials.
	 * This also keeps alternatives annotated when no primary reader pin exists.
     */
    private static function annotate_document_resources( $course, $allowed ) {
        if ( ! $allowed ) return;
        $inputs = [];
        $positions = [];
        self::map_materials( $course, static function( $material ) use ( &$inputs, &$positions ) {
            $material = (object) $material;
            $has_primary = (int) ( $material->library_item_id ?? 0 ) > 0;
            $has_options = ! empty( $material->document_options );
            if ( ! $has_primary && ! $has_options ) return $material;
            $positions[] = count( $inputs );
            $inputs[] = [
                'id' => (int) ( $material->id ?? 0 ),
                'library_item_id' => (int) ( $material->library_item_id ?? 0 ),
                'library_sync_mode' => (string) ( $material->library_sync_mode ?? '' ),
                'context' => (string) ( $material->context ?? '' ),
                'url' => (string) ( $material->url ?? '' ),
                'document_options' => $material->document_options ?? [],
            ];
            return $material;
        } );
        if ( ! $inputs ) return;
        $requested_language = (string) ( $course->requested_language ?? $course->source_language ?? '' );
        $user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
        $annotations = IARF_LMS_Document_Resource_Resolver::resolve_many( $inputs, [
            'course_source_language' => (string) ( $course->source_language ?? '' ),
            'requested_language' => $requested_language,
            'course_requested_language' => $requested_language,
            'user_id' => $user_id,
            'context' => 'view',
            'for_editors' => ! empty( $course->capabilities['can_manage_course'] ),
            'media_tracks' => $course->media_tracks ?? [],
        ] );
        $cursor = 0;
        self::map_materials( $course, static function( $material ) use ( &$cursor, $positions, $annotations ) {
            $was_array = is_array( $material );
            $material = (object) $material;
            $has_primary = (int) ( $material->library_item_id ?? 0 ) > 0;
            $has_options = ! empty( $material->document_options );
            if ( ( ! $has_primary && ! $has_options ) || ! isset( $positions[$cursor] ) ) return $was_array ? (array) $material : $material;
            $annotation = $annotations[$positions[$cursor]] ?? null;
            $cursor++;
            if ( ! is_array( $annotation ) ) return $was_array ? (array) $material : $material;
            $material->document_options = IARF_LMS_Document_Resource_Resolver::decode_stored_options( $material->document_options ?? [] );
            $material->document_choices = $annotation['choices'];
            $material->selected_document_item_id = $annotation['selected_document_item_id'];
            $material->document_requested_language = $annotation['document_requested_language'];
            $material->document_resolved_languages = $annotation['document_resolved_languages'];
            $material->document_fallback_used = $annotation['document_fallback_used'];
            $material->document_selection_reason = $annotation['document_selection_reason'];
            $material->document_coverage = $annotation['document_coverage'];
            $material->document_coverage_partial = $annotation['document_coverage_partial'];
            $material->legacy_translated_documents = $annotation['legacy_translated_documents'];
            return $was_array ? (array) $material : $material;
        } );
    }

    private static function reader_format( $version ) {
        foreach ( [ strtolower( trim( (string) $version->file_type ) ), strtolower( pathinfo( (string) $version->original_filename, PATHINFO_EXTENSION ) ) ] as $candidate ) {
            if ( in_array( $candidate, [ 'pdf', 'application/pdf' ], true ) ) return 'pdf';
            if ( in_array( $candidate, [ 'epub', 'application/epub+zip', 'application/x-epub+zip' ], true ) ) return 'epub';
        }
        return '';
    }

    private static function map_materials( $course, $callback ) {
        $map = static function( $material ) use ( $callback ) {
            $was_array = is_array( $material );
            $material = $callback( (object) $material );
            return $was_array ? (array) $material : $material;
        };
        if ( isset( $course->course_materials ) ) $course->course_materials = array_map( $map, (array) $course->course_materials );
        $map_session = static function( $session ) use ( &$map_session, $map ) {
            $was_array = is_array( $session );
            $session = (object) $session;
            if ( isset( $session->attachments ) ) $session->attachments = array_map( $map, (array) $session->attachments );
            if ( isset( $session->occurrences ) ) $session->occurrences = array_map( $map_session, (array) $session->occurrences );
            return $was_array ? (array) $session : $session;
        };
        if ( isset( $course->syllabus ) ) $course->syllabus = array_map( $map_session, (array) $course->syllabus );
    }
}
