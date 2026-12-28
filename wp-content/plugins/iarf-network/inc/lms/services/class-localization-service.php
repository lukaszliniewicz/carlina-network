<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-media-source-url-policy.php';
require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-translation-source-reader.php';
require_once __DIR__ . '/class-course-revision-store.php';
require_once __DIR__ . '/class-course-language-target-writer.php';
require_once __DIR__ . '/class-localization-workflow.php';
require_once __DIR__ . '/class-media-track-reader.php';
require_once __DIR__ . '/class-media-variant-writer.php';

/**
 * Canonical language, localization and media-variant contract for LMS data.
 *
 * The Library plugin shares the language table and owns the referenced bytes;
 * this service deliberately stores only stable Library version/provider IDs.
 */
class IARF_LMS_Localization_Service {
    const ENTITY_TYPES = IARF_LMS_Localization_Contract::ENTITY_TYPES;
    const DELIVERY_LEVELS = IARF_LMS_Course_Language_Target_Writer::DELIVERY_LEVELS;
    const WORKFLOW_STATES = IARF_LMS_Localization_Contract::WORKFLOW_STATES;
    const MEDIA_ROLES = IARF_LMS_Media_Variant_Writer::MEDIA_ROLES;
    const MEDIA_PROVIDERS = IARF_LMS_Media_Variant_Writer::MEDIA_PROVIDERS;

    private $language_registry = null;
    private $translation_source_reader = null;

    public function __clone() {
        if ( null !== $this->language_registry ) $this->language_registry = clone $this->language_registry;
    }

    private function get_language_registry() {
        if ( null === $this->language_registry ) $this->language_registry = new IARF_LMS_Language_Registry();
        return $this->language_registry;
    }

    private function get_translation_source_reader() {
        if ( null === $this->translation_source_reader ) $this->translation_source_reader = new IARF_LMS_Translation_Source_Reader();
        return $this->translation_source_reader;
    }

    private function get_localization_workflow() {
        return new IARF_LMS_Localization_Workflow(
            $this->get_language_registry(),
            $this->get_translation_source_reader(),
            new IARF_LMS_Course_Revision_Store()
        );
    }

	/**
	 * Construct the canonical media writer for this workflow.
	 *
	 * @return IARF_LMS_Media_Variant_Writer Media writer.
	 */
	private function get_media_variant_writer() {
		return new IARF_LMS_Media_Variant_Writer(
			$this->get_localization_workflow(),
			new IARF_LMS_Course_Revision_Store(),
			new IARF_LMS_Media_Track_Reader(),
			$this
		);
	}

    public static function normalize_language( $value ) {
        return IARF_LMS_Language_Registry::normalize_language( $value );
    }

    public static function language_fallback_chain( $value ) {
        return IARF_LMS_Language_Registry::language_fallback_chain( $value );
    }

    public function get_default_language() {
        return $this->get_language_registry()->get_default_language();
    }

    public function resolve_language_selection( $requested_language, $source_language, array $available_languages, $use_site_default = true, $site_default_fallback = false ) {
        return $this->get_language_registry()->resolve_language_selection( $requested_language, $source_language, $available_languages, $use_site_default, $site_default_fallback );
    }

    public function get_languages( $enabled_only = true ) {
        return $this->get_language_registry()->get_languages( $enabled_only );
    }

    public function language_exists( $language, $enabled_only = true ) {
        return $this->get_language_registry()->language_exists( $language, $enabled_only );
    }

    public function save_registry_language( $language, $params, $creating = false ) {
        return $this->get_language_registry()->save_registry_language( $language, $params, $creating );
    }

	/**
	 * Read course languages with optional already-selected media coverage.
	 *
	 * @param int        $course_id Course identifier.
	 * @param bool       $include_working Include draft language rows.
	 * @param array|null $prefetched_media_tracks Checked media input; null retains discovery.
	 * @return array|WP_Error Course language coverage or unavailable result.
	 */
	public function get_course_languages( $course_id, $include_working = false, ?array $prefetched_media_tracks = null ) {
        global $wpdb;
        $course = $this->get_course_revision_record( $course_id );
        if ( is_wp_error( $course ) ) return $course;
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT language_code AS language, delivery_level, workflow_status AS status, completion_percent, translator_user_id, reviewer_user_id
             FROM {$wpdb->prefix}iarf_lms_course_languages
             WHERE course_id = %d" . ( $include_working ? '' : " AND workflow_status = 'published'" ) . "
             ORDER BY id ASC",
            $course_id
        ), ARRAY_A );
        $source = self::normalize_language( $course->source_language ?: 'en' ) ?: 'en';
        $result = [ [
            'language' => $source,
            'delivery_level' => 'text',
            'status' => 'published',
            'completion_percent' => 100,
            'source' => true,
        ] ];
        foreach ( (array) $rows as $row ) {
            if ( $row['language'] === $source ) continue;
            $row['completion_percent'] = (int) $row['completion_percent'];
            $row['translator_user_id'] = (int) $row['translator_user_id'];
            $row['reviewer_user_id'] = (int) $row['reviewer_user_id'];
            $row['source'] = false;
            $result[] = $row;
        }
		if ( null === $prefetched_media_tracks ) {
			// Compact coverage rows retain only the provider identity needed to
			// distinguish separate-video dubs from same-YouTube alternate audio.
			// Do not discard dub_mode/provider_ref here: learner availability is
			// derived from this projection on catalogue/course-language reads.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Null-prefetch discovery reads current coverage without a persistent authority cache.
			$track_source_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT t.id, t.entity_type, t.entity_id, t.role, t.dub_mode, t.language_code, t.timeline_group,
	                    'ready' AS readiness_status, s.provider, s.provider_ref, s.is_default
	             FROM {$wpdb->prefix}iarf_lms_media_tracks t
	             INNER JOIN {$wpdb->prefix}iarf_lms_media_sources s
	                ON s.track_id = t.id AND s.readiness_status = 'ready'
	             WHERE t.course_id = %d AND t.readiness_status = 'ready'
	             ORDER BY t.id ASC, s.is_default DESC, s.id ASC",
					(int) $course_id
				),
				ARRAY_A
			);
			$track_map         = array();
			foreach ( (array) $track_source_rows as $row ) {
				$track_id = (int) ( $row['id'] ?? 0 );
				if ( $track_id < 1 ) {
					continue;
				}
				if ( ! isset( $track_map[ $track_id ] ) ) {
					$track_map[ $track_id ] = array(
						'id'               => $track_id,
						'entity_type'      => (string) ( $row['entity_type'] ?? '' ),
						'entity_id'        => (int) ( $row['entity_id'] ?? 0 ),
						'role'             => (string) ( $row['role'] ?? '' ),
						'dub_mode'         => (string) ( $row['dub_mode'] ?? '' ),
						'language_code'    => (string) ( $row['language_code'] ?? 'und' ),
						'timeline_group'   => (string) ( $row['timeline_group'] ?? 'original' ),
						'readiness_status' => 'ready',
						'sources'          => array(),
					);
				}
				$track_map[ $track_id ]['sources'][] = array(
					'provider'         => (string) ( $row['provider'] ?? '' ),
					'provider_ref'     => (string) ( $row['provider_ref'] ?? '' ),
					'readiness_status' => 'ready',
					'is_default'       => ! empty( $row['is_default'] ),
				);
			}
			$tracks = array_values( $track_map );
		} else {
			$tracks = array();
			foreach ( $prefetched_media_tracks as $track ) {
				if ( ! is_array( $track ) || 'ready' !== ( $track['readiness_status'] ?? null ) ) {
					continue;
				}
				$track['sources'] = array_values(
					array_filter(
						(array) ( $track['sources'] ?? array() ),
						static function ( $source ) {
							return is_array( $source ) && 'ready' === ( $source['readiness_status'] ?? null );
						}
					)
				);
				$tracks[]         = $track;
			}
		}
        $coverage = [];
        foreach ( (array) $tracks as $track ) {
            if ( ! $this->media_track_is_usable( $track ) ) continue;
            $language = self::normalize_language( $track['language_code'] ?? $track['language'] ?? '' );
            $role = sanitize_key( $track['role'] ?? '' );
            if ( $language && $role ) $coverage[$language][$role] = true;
        }
        foreach ( $result as &$language_row ) {
            $code = $language_row['language'];
            $roles = $coverage[$code] ?? [];
            $language_row['text'] = ! empty( $language_row['source'] ) || (int) $language_row['completion_percent'] === 100;
            $language_row['subtitles'] = ! empty( $roles['subtitle'] );
            $language_row['audio'] = ! empty( $roles['dub'] ) || ( ! empty( $language_row['source'] ) && ! empty( $roles['main'] ) );
        }
        unset( $language_row );
        return $this->add_learning_content_coverage( $course_id, $result, $include_working, null, null, $tracks );
    }

    /** Complete replacement of enabled targets; localization rows are retained. */
    public function replace_course_languages( $course_id, $languages, $expected_revision ) {
        $revision = ( new IARF_LMS_Course_Language_Target_Writer( $this->get_language_registry(), new IARF_LMS_Course_Revision_Store() ) )->replace_course_languages( $course_id, $languages, $expected_revision );
        if ( is_wp_error( $revision ) ) return $revision;
        return [ 'languages' => $this->get_course_languages( $course_id, true ), 'content_revision' => $revision ];
    }

    public function get_localizations( $course_id, $filters = [], $include_working = false ) {
        return $this->get_localization_workflow()->get_localizations( $course_id, $filters, $include_working );
    }

	/**
	 * Source-hash bootstrap for a target that has no localization row yet.
	 * This is returned only from editor/assigned-translator reads; public
	 * presentation responses intentionally never expose concurrency hashes.
	 *
	 * @param int $course_id Course ID.
	 */
	public function get_source_entities( $course_id ) {
		$source = $this->load_translation_source_units( $course_id );
		if ( is_wp_error( $source ) ) {
			if ( 'course_not_found' === $source->get_error_code() ) {
				return new WP_Error( 'localization_entity_not_found', 'Localization entity not found.', array( 'status' => 404 ) );
			}
			return $source;
		}
		$entities = array();
		foreach ( $source['units'] as $unit ) {
			$entities[] = array(
				'entity_type' => $unit['entity_type'],
				'entity_id'   => (int) $unit['entity_id'],
				'source_hash' => $unit['source_hash'],
			);
		}
		return $entities;
	}

    /**
     * Return a bounded, joined source/target workspace for one assigned target.
     * Source hashes are computed in bulk so a course with many units does not
     * trigger one source query (and one Library-version query) per row.
     */
    public function get_translation_workspace( $course_id, $language, $args = [], $actor_id = 0 ) {
        $language = self::normalize_language( $language );
        if ( ! $language || 'und' === $language || ! $this->is_course_target_language( $course_id, $language ) ) {
            return new WP_Error( 'course_target_language_required', 'That language is not an enabled target for this course.', [ 'status' => 409, 'language' => $language ] );
        }
        $source = $this->load_translation_source_units( $course_id );
        if ( is_wp_error( $source ) ) return $source;
        if ( $language === $source['source_language'] ) {
            return new WP_Error( 'source_language_cannot_be_target', 'The canonical source language cannot be opened as a translation target.', [ 'status' => 400 ] );
        }

        $localizations = $this->get_localizations( $course_id, [ 'language' => $language ], true );
        // A session-scoped holder's workspace lists only their session's
        // units (working text and review notes included); source text for
        // the course stays readable on the course read itself.
        $readable_keys = null;
        if ( (int) $actor_id > 0 && class_exists( 'IARF_LMS_Translation_Access' ) ) {
            $readable = IARF_LMS_Translation_Access::access( (int) $actor_id, (int) $course_id, $language )['read_entities'] ?? null;
            if ( is_array( $readable ) ) $readable_keys = array_fill_keys( $readable, true );
        }
        $target_map = [];
        foreach ( $localizations as $row ) {
            $target_map[$row['entity_type'] . ':' . (int) $row['entity_id']] = $row;
        }

        $entity_filter = sanitize_key( $args['entity_type'] ?? '' );
        $entity_id_filter = (int) ( $args['entity_id'] ?? 0 );
        $status_filter = sanitize_key( $args['status'] ?? '' );
        $search = trim( sanitize_text_field( $args['search'] ?? '' ) );
        $search = function_exists( 'mb_strtolower' ) ? mb_strtolower( $search ) : strtolower( $search );
        $status_counts = [ 'missing' => 0, 'draft' => 0, 'in_review' => 0, 'approved' => 0, 'published' => 0, 'stale' => 0 ];
        $workspace = [];

        foreach ( $source['units'] as $unit ) {
            $key = $unit['entity_type'] . ':' . $unit['entity_id'];
            if ( null !== $readable_keys && ! isset( $readable_keys[ $key ] ) ) continue;
            $row = $target_map[$key] ?? null;
            $status = $row ? sanitize_key( $row['status'] ?? $row['workflow_status'] ?? 'draft' ) : 'missing';
            if ( ! isset( $status_counts[$status] ) ) $status = 'draft';
            $is_stale = $row && ( ! empty( $row['is_stale'] ) || ! hash_equals( (string) $unit['source_hash'], (string) ( $row['source_hash'] ?? '' ) ) );
            $status_counts[$status]++;
            if ( $is_stale ) $status_counts['stale']++;

            $item = [
                'entity_type' => $unit['entity_type'],
                'entity_id' => (int) $unit['entity_id'],
                'path' => $unit['entity_type'] === 'course'
                    ? 'course'
                    : $unit['entity_type'] . '/' . (int) $unit['entity_id'],
                'context' => [
                    'parent_id' => (int) $unit['parent_id'],
                    'sort_order' => (int) $unit['sort_order'],
                ],
                'source' => [
                    'language' => $source['source_language'],
                    'title' => (string) $unit['title'],
                    'description' => (string) $unit['description'],
                ],
                'source_hash' => $unit['source_hash'],
                'target' => [
                    'exists' => (bool) $row,
                    'language' => $language,
                    'title' => $row ? (string) $row['title'] : '',
                    'description' => $row ? (string) $row['description'] : '',
                    'status' => $status,
                    'is_stale' => (bool) $is_stale,
                    'revision' => $row ? (int) $row['revision'] : 0,
                    'provenance' => $row ? (string) $row['provenance'] : null,
                    'translator_user_id' => $row ? (int) $row['translator_user_id'] : 0,
                    'reviewer_user_id' => $row ? (int) $row['reviewer_user_id'] : 0,
                    'translator_name' => null,
                    'reviewer_name' => null,
                    'reviewed_via' => $row ? ( $row['reviewed_via'] ?? null ) : null,
                    'updated_at' => $row ? ( $row['updated_at'] ?? null ) : null,
                    'reviewed_at' => $row ? ( $row['reviewed_at'] ?? null ) : null,
                    'published_at' => $row ? ( $row['published_at'] ?? null ) : null,
                    'review_notes' => $row ? (string) ( $row['review_notes'] ?? '' ) : '',
                ],
            ];

            if ( $entity_filter && $entity_filter !== $item['entity_type'] ) continue;
            if ( $entity_id_filter && $entity_id_filter !== (int) $unit['entity_id'] ) continue;
            if ( $status_filter ) {
                if ( 'stale' === $status_filter ? ! $is_stale : $status_filter !== $status ) continue;
            }
            if ( '' !== $search ) {
                $haystack = implode( ' ', [
                    $item['path'],
                    wp_strip_all_tags( $item['source']['title'] ),
                    wp_strip_all_tags( $item['source']['description'] ),
                    wp_strip_all_tags( $item['target']['title'] ),
                    wp_strip_all_tags( $item['target']['description'] ),
                ] );
                $haystack = function_exists( 'mb_strtolower' ) ? mb_strtolower( $haystack ) : strtolower( $haystack );
                if ( false === strpos( $haystack, $search ) ) continue;
            }
            $workspace[] = $item;
        }

        $page = max( 1, (int) ( $args['page'] ?? 1 ) );
        $per_page = min( 100, max( 1, (int) ( $args['per_page'] ?? 25 ) ) );
        $total = count( $workspace );
        $offset = ( $page - 1 ) * $per_page;
        return [
            'course_id' => (int) $course_id,
            'source_language' => $source['source_language'],
            'target_language' => $language,
            'content_revision' => (int) $source['content_revision'],
            'units' => $this->add_workspace_actor_names( array_slice( $workspace, $offset, $per_page ) ),
            'status_counts' => $status_counts,
            'total' => $total,
            'page' => $page,
            'per_page' => $per_page,
            'total_pages' => (int) ceil( $total / $per_page ),
        ];
    }

    /**
     * Display names for a set of user ids, in one batched users query.
     *
     * @param int[] $ids User ids.
     * @return array<int,string> User id => display name.
     */
    public static function actor_display_names( $ids ) {
        global $wpdb;
        $ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
        $names = [];
        if ( ! $ids || ! isset( $wpdb->users ) || ! method_exists( $wpdb, 'get_results' ) ) return $names;
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One batched name lookup for the returned rows.
        $found = $wpdb->get_results( $wpdb->prepare(
            "SELECT ID, display_name FROM {$wpdb->users} WHERE ID IN ({$placeholders})",
            ...$ids
        ), ARRAY_A );
        foreach ( (array) $found as $user ) {
            $user = (array) $user;
            if ( isset( $user['ID'] ) ) $names[ (int) $user['ID'] ] = (string) ( $user['display_name'] ?? '' );
        }
        return $names;
    }

    /**
     * Resolve translator and approver display names for one page of units
     * in a single users query, never one per unit.
     */
    private function add_workspace_actor_names( $units ) {
        $ids = [];
        foreach ( $units as $unit ) {
            foreach ( [ 'translator_user_id', 'reviewer_user_id' ] as $field ) {
                $id = (int) ( $unit['target'][ $field ] ?? 0 );
                if ( $id > 0 ) $ids[ $id ] = true;
            }
        }
        $names = self::actor_display_names( array_keys( $ids ) );
        foreach ( $units as &$unit ) {
            $unit['target']['translator_name'] = $names[ (int) ( $unit['target']['translator_user_id'] ?? 0 ) ] ?? null;
            $unit['target']['reviewer_name'] = $names[ (int) ( $unit['target']['reviewer_user_id'] ?? 0 ) ] ?? null;
        }
        unset( $unit );
        return $units;
    }

    public function save_translation_drafts( $course_id, $language, $units, $expected_revision, $source_language = '', $provenance = 'manual' ) {
        return $this->get_localization_workflow()->save_translation_drafts( $course_id, $language, $units, $expected_revision, $source_language, $provenance );
    }

    public function transition_translation_batch( $course_id, $language, $units, $status, $expected_revision, $source_language = '', $notes = null ) {
        return $this->get_localization_workflow()->transition_translation_batch( $course_id, $language, $units, $status, $expected_revision, $source_language, $notes );
    }

    public function save_localization( $course_id, $entity_type, $entity_id, $language, $params ) {
        return $this->get_localization_workflow()->save_localization( $course_id, $entity_type, $entity_id, $language, $params );
    }



    public function transition_localization( $course_id, $entity_type, $entity_id, $language, $status, $expected_revision, $notes = null, $expected_source_hash = null ) {
        return $this->get_localization_workflow()->transition_localization( $course_id, $entity_type, $entity_id, $language, $status, $expected_revision, $notes, $expected_source_hash );
    }

    public function get_media_tracks( $course_id, $include_working = false ) {
        return ( new IARF_LMS_Media_Track_Reader() )->get_media_tracks( $course_id, $include_working );
    }

    /**
     * Validate the complete identity carried by a binary/provider upload before
     * the Library is allowed to create or claim a canonical version for it.
     * Upload endpoints use this read-only preflight; save_media_track() repeats
     * the revision/entity checks while committing the typed LMS reference.
     */
    public function assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline_group, $expected_revision, $dub_mode = '' ) {
        return $this->get_media_variant_writer()->assert_media_upload_context( $course_id, $entity_type, $entity_id, $role, $language, $timeline_group, $expected_revision, $dub_mode );
    }

    public function save_media_track( $course_id, $track_id, $params ) {
        return $this->get_media_variant_writer()->save_media_track( $course_id, $track_id, $params );
    }

    /** Server-side guarded subtitle replacement from a Library version (TR-63a3 import). */
    public function replace_subtitle_from_library_version( $course_id, $params ) {
        return $this->get_media_variant_writer()->replace_subtitle_from_library_version( $course_id, $params );
    }

    public function delete_media_track( $course_id, $track_id, $expected_revision ) {
        return $this->get_media_variant_writer()->delete_media_track( $course_id, $track_id, $expected_revision );
    }

    public function enrich_course_response( $course, $requested_language = '', $include_working = false, $site_default_fallback = false ) {
        if ( ! $course ) return $course;
        $course_id = (int) $course->id;
        $source = self::normalize_language( $course->source_language ?? 'en' ) ?: 'en';
        $can_view_content = $include_working || ! empty( $course->capabilities['can_view_content'] );
        // Someone on a share link: the tracks are already only theirs, and only
        // their sessions' text is put into the language they read.
        $share = ! $can_view_content && isset( $course->_iarf_share_grant ) ? $course->_iarf_share_grant : null;
        unset( $course->_iarf_share_grant );
		$snapshot_tracks  = isset( $course->_iarf_published_media_tracks )
			? ( is_array( $course->_iarf_published_media_tracks ) ? $course->_iarf_published_media_tracks : array() )
			: null;
		$working_tracks   = $include_working && property_exists( $course, '_iarf_working_media_tracks' )
			? ( is_array( $course->_iarf_working_media_tracks ) ? $course->_iarf_working_media_tracks : array() )
			: null;
		$media_tracks     = $can_view_content || $share
			? ( null !== $snapshot_tracks ? $snapshot_tracks : ( $include_working ? ( null !== $working_tracks ? $working_tracks : $this->get_media_tracks( $course_id, true ) ) : array() ) )
			: array();
		if ( is_wp_error( $media_tracks ) || ! is_array( $media_tracks ) ) {
			$media_tracks = array();
		}
		// Captured before $snapshot_tracks is aliased below: the tracks above
		// are the working ones only when no published snapshot supplied them.
		$using_working_tracks = $can_view_content && null === $snapshot_tracks && $include_working;

		$public_canaries                                       = get_option( 'iarf_lms_localized_public_canary_course_ids', array() );
        if ( ! is_array( $public_canaries ) ) $public_canaries = explode( ',', (string) $public_canaries );
        $public_canaries = array_map( 'intval', $public_canaries );
        $public_localization_enabled = get_option( 'iarf_lms_localized_public_reads_enabled', '0' ) === '1' || in_array( $course_id, $public_canaries, true );
        if ( ! $include_working && ! $public_localization_enabled ) {
            $source_subtitles_ready = false;
            foreach ( $media_tracks as $track ) {
                $track = (array) $track;
                if ( 'syllabus' !== ( $track['entity_type'] ?? '' ) || 'subtitle' !== sanitize_key( $track['role'] ?? '' ) || ! $this->media_track_is_usable( $track ) ) continue;
                $track_language = self::normalize_language( $track['language_code'] ?? $track['language'] ?? '' );
                if ( $source === $track_language ) {
                    $source_subtitles_ready = true;
                    break;
                }
            }
            $course->source_language = $source;
            $course->requested_language = $source;
            $course->resolved_language = $source;
            $course->fallback_used = false;
            $course->available_languages = [ [
                'language' => $source,
                'delivery_level' => 'text',
                'available_delivery_level' => $source_subtitles_ready ? 'subtitled' : 'text',
                'status' => 'published',
                'completion_percent' => 100,
                'text_completion_percent' => 100,
                'subtitles' => $source_subtitles_ready,
                'source' => true,
                'has_translated_session' => true,
                'translated_session_count' => 0,
                'source_recording_count' => 0,
                'translated_recording_count' => 0,
            ] ];
			$course->media_tracks        = $media_tracks;
            $course->localizations = [];
            $course->content_revision = (int) ( $course->content_revision ?? 1 );
            $course->published_revision = (int) ( $course->published_revision_id ?? 0 );
			unset( $course->_iarf_published_languages, $course->_iarf_published_localizations, $course->_iarf_published_media_tracks, $course->_iarf_published_syllabus, $course->_iarf_working_media_tracks, $course->_iarf_occurrence_localizations );
            return $course;
        }
		$snapshot_languages     = isset( $course->_iarf_published_languages ) ? (array) $course->_iarf_published_languages : null;
        $snapshot_localizations = isset( $course->_iarf_published_localizations ) ? (array) $course->_iarf_published_localizations : null;
		$snapshot_syllabus      = isset( $course->_iarf_published_syllabus ) ? (array) $course->_iarf_published_syllabus : null;
		if ( ! $include_working ) {
			$snapshot_languages     = isset( $course->_iarf_published_languages ) && is_array( $course->_iarf_published_languages ) ? $course->_iarf_published_languages : null;
			$snapshot_localizations = isset( $course->_iarf_published_localizations ) && is_array( $course->_iarf_published_localizations ) ? $course->_iarf_published_localizations : array();
			$snapshot_syllabus      = isset( $course->_iarf_published_syllabus ) && is_array( $course->_iarf_published_syllabus ) ? $course->_iarf_published_syllabus : array();
		}
		$snapshot_tracks                            = null !== $snapshot_tracks ? $snapshot_tracks : $media_tracks;
        $available = null !== $snapshot_languages
            ? $this->add_learning_content_coverage( $course_id, $snapshot_languages, $include_working, $snapshot_localizations, $snapshot_syllabus, $snapshot_tracks )
			: ( $include_working ? $this->get_course_languages( $course_id, true, $media_tracks ) : array() );
        if ( is_wp_error( $available ) ) $available = [];
        if ( ! $include_working ) {
            // A translated overview by itself is not a useful learner-facing
            // course variant. Publish a target in language selectors only once
            // at least one session or occurrence has translated content.
            $available = array_values( array_filter( $available, static function( $row ) {
                return ! empty( $row['source'] ) || ! empty( $row['has_translated_session'] );
            } ) );
        }
        $selection = $this->resolve_language_selection(
            $requested_language,
            $source,
            $available,
            ! $include_working,
            ! $include_working && $site_default_fallback
        );
        $requested = $selection['requested_language'];
        $resolved = $selection['resolved_language'];
        $course->source_language = $selection['source_language'];
        $course->requested_language = $requested;
        $course->resolved_language = $resolved;
        $course->fallback_used = $selection['fallback_used'];
        $course->available_languages = $available;
		// A session-scoped holder reads only their session's working
		// translations and tracks (published snapshot content is untouched).
		// Filter only when the reader's per-language answer actually lists
		// readable entities (a session grant reader). An empty map, a missing
		// language or a slim answer without the list carries no restriction:
		// draft-preview grantees, staff list reads and managers reading a
		// language that is no longer a target behave exactly as before.
		$working_readable = static function ( $language, $entity_type, $entity_id ) use ( $course ): bool {
			$access_map = is_array( $course->capabilities['translation_access'] ?? null ) ? $course->capabilities['translation_access'] : null;
			if ( null === $access_map ) return true;
			$language = self::normalize_language( (string) $language );
			foreach ( $access_map as $code => $slim ) {
				if ( strtolower( (string) $code ) !== strtolower( $language ) ) continue;
				if ( ! is_array( $slim ) || ! array_key_exists( 'read_entities', $slim ) ) return true;
				$readable = $slim['read_entities'];
				return 'all' === $readable || ( is_array( $readable ) && in_array( sanitize_key( (string) $entity_type ) . ':' . (int) $entity_id, $readable, true ) );
			}
			return true;
		};
		if ( $using_working_tracks ) {
			$media_tracks = array_values( array_filter( (array) $media_tracks, static function ( $track ) use ( $working_readable ) {
				$track = (array) $track;
				return $working_readable( $track['language_code'] ?? $track['language'] ?? '', $track['entity_type'] ?? '', (int) ( $track['entity_id'] ?? 0 ) );
			} ) );
		}
		$course->media_tracks        = $media_tracks;
        $course->localizations = $include_working ? ( null !== $snapshot_localizations ? $snapshot_localizations : array_values( array_filter( $this->get_localizations( $course_id, [], true ), static function ( $row ) use ( $working_readable ) {
			$row = (array) $row;
			return $working_readable( $row['language_code'] ?? $row['language'] ?? '', $row['entity_type'] ?? '', (int) ( $row['entity_id'] ?? 0 ) );
		} ) ) ) : [];
        $course->content_revision = (int) ( $course->content_revision ?? 1 );
        $course->published_revision = (int) ( $course->published_revision_id ?? 0 );
        $course->publication_state = $course->publication_state ?? 'draft';
        $course->sync_state = $course->sync_state ?? 'idle';

        if ( $resolved !== $source ) {
            $rows = null !== $snapshot_localizations
                ? array_values( array_filter( $snapshot_localizations, function( $row ) use ( $resolved ) { return ( $row['language'] ?? $row['language_code'] ?? '' ) === $resolved && ( $row['status'] ?? $row['workflow_status'] ?? '' ) === 'published'; } ) )
                : ( $include_working
                    ? array_values( array_filter( $this->get_localizations( $course_id, [ 'language' => $resolved ], true ), static function ( $row ) use ( $working_readable ) {
                        $row = (array) $row;
                        return $working_readable( $row['language_code'] ?? $row['language'] ?? '', $row['entity_type'] ?? '', (int) ( $row['entity_id'] ?? 0 ) );
                    } ) )
                    : $this->get_localizations( $course_id, [ 'language' => $resolved ], false ) );
            $map = [];
            foreach ( $rows as $row ) $map[$row['entity_type'] . ':' . $row['entity_id']] = $row;
            $this->apply_localization( $course, $map['course:' . $course_id] ?? null );
            foreach ( (array) ( $course->upcoming_sessions ?? [] ) as $index => $upcoming_session ) {
                $session_id = (int) ( $upcoming_session['session_id'] ?? 0 );
                $localization = $session_id > 0 ? ( $map['syllabus:' . $session_id] ?? null ) : null;
                if ( $localization && ! empty( $localization['title'] ) ) {
                    $course->upcoming_sessions[$index]['title'] = sanitize_text_field( (string) $localization['title'] );
                }
            }
            $this->localize_upcoming_occurrences( $course, $resolved );
            // Course metadata belongs to the public overview. Session,
            // occurrence, material, and player data remain behind the same LMS
            // content-access decision that redacted their canonical source
            // values in IARF_Course_Service.
            if ( $can_view_content || $share ) {
                foreach ( (array) ( $course->course_materials ?? [] ) as $attachment ) $this->apply_localization( $attachment, $map['attachment:' . (int) $attachment->id] ?? null, $resolved, $source );
                foreach ( (array) ( $course->syllabus ?? [] ) as $session ) {
                    if ( $share && ! $share->opens_row( $session->id ) ) continue;
                    // A locked unit and its time slots show their translated title and
                    // nothing else: the projection has withheld their text and material,
                    // and a translation of either would hand it back.
                    $title_only = ! empty( $session->lock );
                    $this->apply_localization( $session, $map['syllabus:' . (int) $session->id] ?? null, $resolved, $source, $title_only );
                    if ( ! $title_only ) {
                        foreach ( (array) ( $session->attachments ?? [] ) as $attachment ) $this->apply_localization( $attachment, $map['attachment:' . (int) $attachment->id] ?? null, $resolved, $source );
                    }
                    foreach ( (array) ( $session->occurrences ?? [] ) as $occurrence ) {
                        $this->apply_localization( $occurrence, $map['syllabus:' . (int) $occurrence->id] ?? null, $resolved, $source, $title_only );
                        if ( $title_only ) continue;
                        foreach ( (array) ( $occurrence->attachments ?? [] ) as $attachment ) $this->apply_localization( $attachment, $map['attachment:' . (int) $attachment->id] ?? null, $resolved, $source );
                    }
                }
            }
        }
		unset( $course->_iarf_published_languages, $course->_iarf_published_localizations, $course->_iarf_published_media_tracks, $course->_iarf_published_syllabus, $course->_iarf_working_media_tracks, $course->_iarf_occurrence_localizations );
        return $course;
    }

    /**
     * Title the catalogue calendar's time slots in the resolved language.
     *
     * The slots come from the published snapshot for every reader, so their
     * titles do too: the snapshot's own published localizations, never a
     * manager's working translations. A slot takes its own translation
     * (`syllabus:{occurrence}`); a slot that has no title of its own takes its
     * session's. The session title takes the session's translation.
     */
    private function localize_upcoming_occurrences( $course, $resolved ) {
        if ( empty( $course->upcoming_occurrences ) || ! is_array( $course->upcoming_occurrences ) ) return;
        $titles = [];
        foreach ( (array) ( $course->_iarf_occurrence_localizations ?? [] ) as $row ) {
            $row = (array) $row;
            if ( 'syllabus' !== ( $row['entity_type'] ?? '' ) ) continue;
            if ( ( $row['language'] ?? $row['language_code'] ?? '' ) !== $resolved ) continue;
            if ( 'published' !== ( $row['status'] ?? $row['workflow_status'] ?? '' ) ) continue;
            $title = sanitize_text_field( (string) ( $row['title'] ?? '' ) );
            if ( '' !== $title ) $titles[(int) ( $row['entity_id'] ?? 0 )] = $title;
        }
        if ( ! $titles ) return;
        foreach ( $course->upcoming_occurrences as $index => $occurrence ) {
            $session_id = (int) ( $occurrence['session_id'] ?? 0 );
            $occurrence_id = (int) ( $occurrence['occurrence_id'] ?? 0 );
            $inherits_title = (string) ( $occurrence['title'] ?? '' ) === (string) ( $occurrence['session_title'] ?? '' );
            if ( isset( $titles[ $session_id ] ) ) {
                $course->upcoming_occurrences[$index]['session_title'] = $titles[ $session_id ];
            }
            if ( $occurrence_id > 0 && isset( $titles[ $occurrence_id ] ) ) {
                $course->upcoming_occurrences[$index]['title'] = $titles[ $occurrence_id ];
            } elseif ( ( 0 === $occurrence_id || $inherits_title ) && isset( $titles[ $session_id ] ) ) {
                $course->upcoming_occurrences[$index]['title'] = $titles[ $session_id ];
            }
        }
    }

    public function add_learning_content_coverage( $course_id, array $languages, $include_working, $snapshot_localizations = null, $snapshot_syllabus = null, $snapshot_tracks = null ) {
        global $wpdb;
        $source_language = '';
        foreach ( $languages as $language_row ) {
            $language_row = (array) $language_row;
            if ( empty( $language_row['source'] ) ) continue;
            $source_language = self::normalize_language( $language_row['language'] ?? $language_row['language_code'] ?? '' );
            if ( $source_language ) break;
        }
        if ( ! $source_language ) {
            $source_language = self::normalize_language( $wpdb->get_var( $wpdb->prepare(
                "SELECT source_language FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d",
                (int) $course_id
            ) ) ) ?: 'en';
        }

        if ( null === $snapshot_syllabus && null === $snapshot_localizations ) {
            // One joined query supplies every source unit and localization;
            // source rows are de-duplicated below when multiple targets exist.
            $joined_rows = (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT s.id, s.parent_id, s.title AS source_title, s.description AS source_description,
                        l.entity_type, l.entity_id, l.language_code, l.title, l.description,
                        l.workflow_status AS status, l.is_stale
                 FROM {$wpdb->prefix}iarf_lms_syllabus s
                 LEFT JOIN {$wpdb->prefix}iarf_lms_localizations l
                    ON l.course_id = s.course_id AND l.entity_type = 'syllabus' AND l.entity_id = s.id
                 WHERE s.course_id = %d
                 ORDER BY s.parent_id, s.sort_order, s.id, l.id",
                (int) $course_id
            ), ARRAY_A );
            $syllabus_rows = [];
            $localizations = [];
            foreach ( $joined_rows as $joined_row ) {
                $joined_row = (array) $joined_row;
                $entity_id = (int) ( $joined_row['id'] ?? 0 );
                if ( $entity_id > 0 ) {
                    $syllabus_rows[$entity_id] = [
                        'id' => $entity_id,
                        'parent_id' => (int) ( $joined_row['parent_id'] ?? 0 ),
                        'title' => $joined_row['source_title'] ?? '',
                        'description' => $joined_row['source_description'] ?? '',
                    ];
                }
                if ( ! empty( $joined_row['entity_id'] ) ) $localizations[] = $joined_row;
            }
            $syllabus_rows = array_values( $syllabus_rows );
        } else {
            $syllabus_rows = (array) $snapshot_syllabus;
            $localizations = (array) $snapshot_localizations;
        }

        $source_units = [];
        foreach ( $syllabus_rows as $syllabus_row ) {
            $syllabus_row = (array) $syllabus_row;
            $entity_id = (int) ( $syllabus_row['id'] ?? 0 );
            if ( $entity_id < 1 ) continue;
            $source_units[$entity_id] = [
                'title' => $this->localized_text_is_present( $syllabus_row['title'] ?? '' ),
                'description' => $this->localized_text_is_present( $syllabus_row['description'] ?? '' ),
            ];
        }

        // Learners count sessions, not rows: the time slots of a repeated
        // session are child rows and belong to their parent session. A child
        // whose parent is missing is not shown to learners, so it is left out
        // of the counts (but still counts towards has_translated_session).
        $session_of_unit = [];
        $listed_sessions = [];
        foreach ( $syllabus_rows as $syllabus_row ) {
            $syllabus_row = (array) $syllabus_row;
            $entity_id = (int) ( $syllabus_row['id'] ?? 0 );
            if ( ! isset( $source_units[$entity_id] ) ) continue;
            $parent_id = (int) ( $syllabus_row['parent_id'] ?? 0 );
            $session_of_unit[$entity_id] = $parent_id > 0 ? $parent_id : $entity_id;
            if ( $parent_id < 1 ) $listed_sessions[$entity_id] = true;
        }
        $source_session_count = count( $listed_sessions );

        $covered_units = [];
        $accepted_statuses = $include_working ? [ 'approved', 'published' ] : [ 'published' ];
        foreach ( $localizations as $localization ) {
            $localization = (array) $localization;
            if ( ( $localization['entity_type'] ?? 'syllabus' ) !== 'syllabus' || ! empty( $localization['is_stale'] ) ) continue;
            $entity_id = (int) ( $localization['entity_id'] ?? 0 );
            if ( ! isset( $source_units[$entity_id] ) ) continue;
            $status = sanitize_key( $localization['status'] ?? $localization['workflow_status'] ?? '' );
            if ( ! in_array( $status, $accepted_statuses, true ) ) continue;
            $source_fields = $source_units[$entity_id];
            if ( ! $source_fields['title'] && ! $source_fields['description'] ) continue;
            if ( $source_fields['title'] && ! $this->localized_text_is_present( $localization['title'] ?? '' ) ) continue;
            if ( $source_fields['description'] && ! $this->localized_text_is_present( $localization['description'] ?? '' ) ) continue;
            $language = self::normalize_language( $localization['language'] ?? $localization['language_code'] ?? '' );
            if ( $language ) $covered_units[$language][$entity_id] = true;
        }

        $tracks = null !== $snapshot_tracks ? (array) $snapshot_tracks : $this->get_media_tracks( $course_id, $include_working );
        if ( is_wp_error( $tracks ) ) $tracks = [];
        $source_recordings = [];
        $source_youtube_refs = [];
        $subtitle_coverage = [];
        $alternate_audio_coverage = [];
        $separate_dub_coverage = [];
        foreach ( (array) $tracks as $track ) {
            $track = (array) $track;
            if ( ! $this->media_track_is_usable( $track ) ) continue;
            $role = sanitize_key( $track['role'] ?? '' );
            $language = self::normalize_language( $track['language_code'] ?? $track['language'] ?? '' ) ?: 'und';
            $entity_type = sanitize_key( $track['entity_type'] ?? '' );
            $entity_id = (int) ( $track['entity_id'] ?? 0 );
            $timeline = sanitize_key( $track['timeline_group'] ?? '' ) ?: 'original';
            if ( 'syllabus' !== $entity_type || $entity_id < 1 ) continue;

            if ( 'main' === $role && in_array( $language, [ $source_language, 'und' ], true ) ) {
                $source_recordings[$entity_id][$timeline] = true;
                foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                    $source = (array) $source;
                    $provider = sanitize_key( $source['provider'] ?? $source['source_type'] ?? '' );
                    $provider_ref = trim( (string) ( $source['provider_ref'] ?? $source['youtube_id'] ?? $source['source_value'] ?? '' ) );
                    if ( 'ready' === ( $source['readiness_status'] ?? '' ) && 'youtube' === $provider && preg_match( '/^[A-Za-z0-9_-]{11}$/', $provider_ref ) ) {
                        $source_youtube_refs[$entity_id][$timeline][$provider_ref] = true;
                    }
                }
                continue;
            }
            if ( 'subtitle' === $role && 'und' !== $language ) {
                $subtitle_coverage[$language][$entity_id][$timeline] = true;
                continue;
            }
            if ( 'dub' !== $role || in_array( $language, [ $source_language, 'und' ], true ) ) continue;

            $dub_mode = sanitize_key( $track['dub_mode'] ?? '' );
            if ( 'alternate_audio' === $dub_mode ) {
                // The LMS cannot select arbitrary external audio against a
                // YouTube picture track. Until the provider API exposes that,
                // only a ready YouTube realization counts as learner delivery;
                // Drive/Library audio masters remain valid archival sources.
                $youtube_realization = false;
                foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
                    $source = (array) $source;
                    $provider = sanitize_key( $source['provider'] ?? $source['source_type'] ?? '' );
                    $provider_ref = trim( (string) ( $source['provider_ref'] ?? $source['youtube_id'] ?? $source['source_value'] ?? '' ) );
                    if ( 'ready' === ( $source['readiness_status'] ?? '' )
                        && 'youtube' === $provider
                        && preg_match( '/^[A-Za-z0-9_-]{11}$/', $provider_ref )
                        && ! empty( $source_youtube_refs[$entity_id][$timeline][$provider_ref] ) ) {
                        $youtube_realization = true;
                        break;
                    }
                }
                if ( $youtube_realization ) $alternate_audio_coverage[$language][$entity_id][$timeline] = true;
            } elseif ( 'separate_video' === $dub_mode ) {
                $separate_dub_coverage[$language][$entity_id] = true;
            }
        }

        $source_recording_count = 0;
        foreach ( $source_recordings as $timelines ) $source_recording_count += count( $timelines );

        foreach ( $languages as &$language_row ) {
            $language_row = (array) $language_row;
            $language = self::normalize_language( $language_row['language'] ?? $language_row['language_code'] ?? '' );
            $is_source = ! empty( $language_row['source'] );
            $delivery_level = sanitize_key( $language_row['delivery_level'] ?? 'text' );
            if ( ! in_array( $delivery_level, self::DELIVERY_LEVELS, true ) ) $delivery_level = 'text';

            $translated_units = array_keys( $covered_units[$language] ?? [] );
            $translated_session_ids = [];
            $ready_session_ids = [];
            $translated_recording_count = 0;
            $available_delivery_level = 'text';
            $available_delivery_rank = 0;
            foreach ( $translated_units as $entity_id ) {
                $entity_id = (int) $entity_id;
                // A session is ready in this language when any of its rows is.
                $session_id = $session_of_unit[$entity_id] ?? $entity_id;
                $translated_session_ids[$session_id] = true;
                $timelines = array_keys( $source_recordings[$entity_id] ?? [] );
                if ( ! $timelines ) {
                    if ( 'text' === $delivery_level ) $ready_session_ids[$session_id] = true;
                    continue;
                }

                // Text-only localization is not a useful translated variant of
                // a session that learners encounter as recorded media. Every
                // source recording must have at least subtitles or a dub before
                // that session makes the target language learner-visible.
                $all_media_localized = true;
                $all_dubbed = true;
                foreach ( $timelines as $timeline ) {
                    $subtitle_ready = ! empty( $subtitle_coverage[$language][$entity_id][$timeline] );
                    $dub_ready = ! empty( $alternate_audio_coverage[$language][$entity_id][$timeline] )
                        || ! empty( $separate_dub_coverage[$language][$entity_id] );
                    if ( $subtitle_ready || $dub_ready ) $translated_recording_count++;
                    else $all_media_localized = false;
                    if ( ! $dub_ready ) $all_dubbed = false;
                }

                $session_level = $all_dubbed ? 'dubbed' : ( $all_media_localized ? 'subtitled' : '' );
                $session_ready = 'dubbed' === $delivery_level ? $all_dubbed : $all_media_localized;
                if ( ! $session_ready ) continue;

                $ready_session_ids[$session_id] = true;
                $session_rank = 'dubbed' === $session_level ? 2 : 1;
                if ( $session_rank > $available_delivery_rank ) {
                    $available_delivery_rank = $session_rank;
                    $available_delivery_level = $session_level;
                }
            }

            $language_row['translated_session_count'] = $is_source ? $source_session_count : count( array_intersect_key( $translated_session_ids, $listed_sessions ) );
            $language_row['learner_ready_session_count'] = $is_source ? $source_session_count : count( array_intersect_key( $ready_session_ids, $listed_sessions ) );
            $language_row['source_recording_count'] = $source_recording_count;
            $language_row['translated_recording_count'] = $is_source ? $source_recording_count : $translated_recording_count;
            $language_row['has_translated_session'] = $is_source || ! empty( $ready_session_ids );
            $source_subtitles_ready = ! empty( $subtitle_coverage[$language] );
            $language_row['available_delivery_level'] = $is_source
                ? ( $source_subtitles_ready ? 'subtitled' : 'text' )
                : $available_delivery_level;
            $language_row['text'] = $is_source || count( $translated_units ) > 0;
            $language_row['text_completion_percent'] = $is_source ? 100 : (int) ( $language_row['completion_percent'] ?? 0 );
            $language_row['subtitles'] = $is_source ? $source_subtitles_ready : $available_delivery_rank >= 1;
            $language_row['audio'] = $is_source
                ? ! empty( $source_recordings )
                : $available_delivery_rank >= 2;
        }
        unset( $language_row );
        return $languages;
    }

    private function localized_text_is_present( $value ) {
        return IARF_LMS_Localization_Contract::localized_text_is_present( $value );
    }

    private function media_track_is_usable( $track ) {
        $track = (array) $track;
        if ( 'ready' !== ( $track['readiness_status'] ?? '' ) ) return false;
        foreach ( (array) ( $track['sources'] ?? [] ) as $source ) {
            $source = (array) $source;
            if ( 'ready' === ( $source['readiness_status'] ?? '' ) ) return true;
        }
        return false;
    }

    public function assert_expected_revision( $course_id, $expected_revision, $lock_for_update = false ) {
        return ( new IARF_LMS_Course_Revision_Store() )->assert_expected_revision( $course_id, $expected_revision, $lock_for_update );
    }

    public function touch_course( $course_id, $sync_state = 'dirty' ) {
        $revision = $this->advance_course_revision( $course_id, $sync_state );
        if ( is_wp_error( $revision ) ) return $revision;
        do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, $revision );
        return $revision;
    }

    /**
     * Advance storage only; transactional callers notify after a known commit.
     *
     * @internal Shared by course and localization write coordinators.
     * @return int|WP_Error
     */
    public function advance_course_revision( $course_id, $sync_state ) {
        return ( new IARF_LMS_Course_Revision_Store() )->advance_course_revision( $course_id, $sync_state );
    }

	/**
	 * Update localization staleness from one checked bulk source snapshot.
	 *
	 * @param int $course_id Course ID.
	 * @return int|WP_Error
	 */
	public function mark_stale_translations( $course_id ) {
		global $wpdb;
		$rows = $this->read_staleness_candidates(
			"SELECT id, course_id, entity_type, entity_id, language_code, source_hash
             FROM {$wpdb->prefix}iarf_lms_localizations WHERE course_id = %d",
			array( (int) $course_id ),
			array( 'id', 'course_id', 'entity_type', 'entity_id', 'language_code', 'source_hash' ),
			$course_id
		);
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$document_tracks = $this->read_staleness_candidates(
			"SELECT id, course_id, entity_type, entity_id, source_hash
             FROM {$wpdb->prefix}iarf_lms_media_tracks
             WHERE course_id = %d AND entity_type = 'attachment' AND role = 'translated_document'",
			array( (int) $course_id ),
			array( 'id', 'course_id', 'entity_type', 'entity_id', 'source_hash' ),
			$course_id
		);
		if ( is_wp_error( $document_tracks ) ) {
			return $document_tracks;
		}
		if ( ! $rows && ! $document_tracks ) {
			return 0;
		}

		$identities = array();
		foreach ( $rows as $row ) {
			$identities[] = array(
				'entity_type' => (string) $row['entity_type'],
				'entity_id'   => (int) $row['entity_id'],
			);
		}
		foreach ( $document_tracks as $track ) {
			$identities[] = array(
				'entity_type' => 'attachment',
				'entity_id'   => (int) $track['entity_id'],
			);
		}
		$source = $this->load_translation_source_units( $course_id, $identities );
		if ( is_wp_error( $source ) ) {
			return $source;
		}
		$source_hashes = array();
		foreach ( $source['units'] as $unit ) {
			$source_hashes[ $unit['entity_type'] . ':' . (int) $unit['entity_id'] ] = $unit['source_hash'];
		}

		$stale              = 0;
		$affected_languages = array();
		foreach ( $rows as $row ) {
			$hash     = $source_hashes[ (string) $row['entity_type'] . ':' . (int) $row['entity_id'] ] ?? null;
			$is_stale = ! is_string( $hash ) || ! hash_equals( (string) $row['source_hash'], $hash );
			$updated  = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_localizations SET updated_at = CASE WHEN is_stale = %d THEN updated_at ELSE UTC_TIMESTAMP() END, is_stale = %d WHERE id = %d", $is_stale ? 1 : 0, $is_stale ? 1 : 0, (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required bounded staleness projection update.
			if ( false === $updated ) {
				return new WP_Error( 'localization_staleness_update_failed', 'Could not update localization staleness.', array( 'status' => 500 ) );
			}
			if ( $is_stale ) {
				++$stale;
			}
			$affected_languages[ (string) $row['language_code'] ] = true;
		}
		// A translated document is a language-specific derivative of a source
		// material. Relinking or replacing that material invalidates the
		// derivative even when its title/description did not change.
		foreach ( (array) $document_tracks as $track ) {
			$hash    = $source_hashes[ 'attachment:' . (int) $track['entity_id'] ] ?? null;
			$matches = is_string( $hash ) && preg_match( '/^[a-f0-9]{64}$/', (string) $track['source_hash'] ) && hash_equals( (string) $track['source_hash'], $hash );
			if ( $matches ) {
				continue;
			}
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required bounded derivative demotion update.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}iarf_lms_media_tracks SET updated_at = CASE WHEN readiness_status = 'draft' AND is_default = 0 THEN updated_at ELSE UTC_TIMESTAMP() END, readiness_status = 'draft', is_default = 0 WHERE id = %d AND course_id = %d", (int) $track['id'], (int) $course_id ) );
			if ( false === $updated ) {
				return new WP_Error( 'translated_document_staleness_update_failed', 'Could not invalidate a stale translated document.', array( 'status' => 500 ) );
			}
		}
		// A source edit must immediately invalidate candidate completeness. The
		// already-published immutable revision remains available to readers,
		// while the working target cannot pass the next publication gate until
		// it has been reviewed against the new source hash.
		foreach ( array_keys( $affected_languages ) as $language ) {
			$completion = $this->recalculate_completion( $course_id, $language );
			if ( is_wp_error( $completion ) ) {
				return $completion;
			}
		}
		return $stale;
	}

	/**
	 * Read and validate one candidate set before any staleness writes.
	 *
	 * @param string $sql SQL template.
	 * @param array  $bindings Query bindings.
	 * @param array  $keys Required selected keys.
	 * @param int    $course_id Owning course ID.
	 * @return array|WP_Error
	 */
	private function read_staleness_candidates( $sql, $bindings, $keys, $course_id ) {
		global $wpdb;
		try {
			$query            = $wpdb->prepare( $sql, $bindings ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Internal candidate query uses the explicit bindings passed to this helper.
			$wpdb->last_error = '';
			$rows             = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fresh checked candidate reads must remain uncached.
		} catch ( Throwable $error ) {
			return new WP_Error( 'translation_source_read_failed', 'Could not read the translation source.', array( 'status' => 503 ) );
		}
		if ( $this->has_translation_read_error() || ! is_array( $rows ) || ! array_is_list( $rows ) ) {
			return new WP_Error( 'translation_source_read_failed', 'Could not read the translation source.', array( 'status' => 503 ) );
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return new WP_Error( 'translation_source_read_failed', 'Could not read the translation source.', array( 'status' => 503 ) );
			}
			foreach ( $keys as $key ) {
				if ( ! array_key_exists( $key, $row ) || ( null !== $row[ $key ] && ! is_scalar( $row[ $key ] ) ) ) {
					return new WP_Error( 'translation_source_read_failed', 'Could not read the translation source.', array( 'status' => 503 ) );
				}
			}
			if ( ! $this->positive_source_id( $row['id'] ) || ! $this->positive_source_id( $row['entity_id'] ) || ! $this->matches_source_id( $row['course_id'], (int) $course_id ) ) {
				return new WP_Error( 'translation_source_read_failed', 'Could not read the translation source.', array( 'status' => 503 ) );
			}
		}
		return $rows;
	}

	/**
	 * Check a positive integer or decimal-string database identifier.
	 *
	 * @param mixed $value Database identifier.
	 * @return bool
	 */
	private function positive_source_id( $value ) {
		return ( is_int( $value ) || is_string( $value ) ) && $this->matches_source_id( $value, (int) $value );
	}

	/**
	 * Check that a database identifier matches its expected positive value.
	 *
	 * @param mixed $value Read identifier.
	 * @param int   $expected Expected identifier.
	 * @return bool
	 */
	private function matches_source_id( $value, $expected ) {
		if ( is_int( $value ) ) {
			return $value > 0 && $value === (int) $expected;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) {
			return false;
		}
		$normalized      = ltrim( $value, '0' );
		$expected_string = (string) (int) $expected;
		return '' !== $normalized && $expected_string === $normalized;
	}

	/**
	 * Check the database adapter's current error state after a required read.
	 *
	 * @return bool
	 */
	private function has_translation_read_error() {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

    private function normalize_translation_batch_units( $units, $require_text ) {
        return $this->get_localization_workflow()->normalize_translation_batch_units( $units, $require_text );
    }

    private function load_translation_source_units( $course_id, $identities = null ) {
        return $this->get_translation_source_reader()->load_units( $course_id, $identities );
    }

    public function source_hash( $course_id, $entity_type, $entity_id ) {
        return $this->get_translation_source_reader()->source_hash( $course_id, $entity_type, $entity_id );
    }

    private function get_course_revision_record( $course_id ) {
        return ( new IARF_LMS_Course_Revision_Store() )->get_record( $course_id );
    }


    private function is_course_target_language( $course_id, $language ) {
        return $this->get_localization_workflow()->is_course_target_language( $course_id, $language );
    }


    private function recalculate_completion( $course_id, $language ) {
        return $this->get_localization_workflow()->recalculate_completion( $course_id, $language );
    }



    /**
     * Put a translation onto one course entity and record the language it reads in.
     *
     * A title-only translation, for a locked unit or one of its time slots, changes
     * the title and leaves the description alone. The projection has withheld the
     * description, so it is neither read for completeness nor written, and no
     * source description is recorded. Such a row resolves on its title alone.
     *
     * @param object|null $entity          Course entity, changed in place.
     * @param array|null  $localization    Translation row, or null when there is none.
     * @param string      $target_language Language the reader asked for.
     * @param string      $source_language Course source language.
     * @param bool        $title_only      Whether only the title may be translated.
     */
    private function apply_localization( $entity, $localization, $target_language = '', $source_language = '', $title_only = false ) {
        if ( ! $entity ) return;
        $target = self::normalize_language( $target_language );
        $source = self::normalize_language( $source_language );
        $has_language_context = $target && $source && 'und' !== $target && 'und' !== $source;
        if ( $has_language_context ) {
            $entity->requested_language = $target;
            $entity->resolved_language = $source;
            $entity->fallback_used = $target !== $source;
            if ( ! $localization ) return;

            $entity->source_title = $entity->title ?? '';
            $complete = ! $this->localized_text_is_present( $entity->source_title ) || $this->localized_text_is_present( $localization['title'] ?? '' );
            if ( ! $title_only ) {
                $entity->source_description = $entity->description ?? '';
                $complete = $complete && ( ! $this->localized_text_is_present( $entity->source_description ) || $this->localized_text_is_present( $localization['description'] ?? '' ) );
            }
            if ( ! $complete ) return;

            $entity->resolved_language = $target;
            $entity->fallback_used = false;
        }
        if ( ! $localization ) return;
        $entity->source_title = $entity->title ?? '';
        if ( ! $title_only ) {
            $entity->source_description = $entity->description ?? '';
            if ( array_key_exists( 'description', $localization ) && $localization['description'] !== '' ) $entity->description = $localization['description'];
        }
        if ( array_key_exists( 'title', $localization ) && $localization['title'] !== '' ) $entity->title = $localization['title'];
        $entity->localization_status = $localization['status'] ?? $localization['workflow_status'] ?? 'published';
    }
}
