<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-document-resource-resolver.php';
require_once __DIR__ . '/class-published-snapshot-reader.php';
require_once __DIR__ . '/class-resource-publication-service.php';
require_once __DIR__ . '/class-calendar-image-intent.php';
require_once __DIR__ . '/class-course-structure-schema.php';
require_once __DIR__ . '/class-course-structure-gate.php';
require_once __DIR__ . '/class-section-service.php';

/** Builds the immutable schema-2 LMS publication payload from current working state. */
final class IARF_LMS_Publication_Snapshot_Builder {
    public function build( $course_id, $read_only = false, array &$preview_metadata = [] ) {
        $preview_metadata = [ 'would_create_learning_profile' => false, 'pending_assessment_revisions' => [] ];
        global $wpdb;
        $course = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id ), ARRAY_A );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $course['status'] = 'published';
        $course['publication_state'] = 'published';
        $course['sync_state'] = 'idle';
        // Snapshots taken before the progression columns existed carry no
        // mode; new ones always carry a normalised one.
        $course['units_open'] = isset( $course['units_open'] ) && in_array( $course['units_open'], array( 'all', 'in_order', 'dated' ), true )
            ? $course['units_open']
            : 'all';
        // The course row arrives whole from SELECT *, so the per-course
        // hour-before switch travels into the snapshot with it. Sites whose
        // column does not exist yet publish 0, the default.
        $course['hour_before_reminder'] = ! empty( $course['hour_before_reminder'] ) ? 1 : 0;
        $localization = new IARF_LMS_Localization_Service();
        $working_languages = $localization->get_course_languages( $course_id, true );
        if ( is_wp_error( $working_languages ) ) return $working_languages;
        // Candidate completeness is derived again from the current graph. The
        // cached percentage is useful editor feedback, but retained rows for a
        // deleted entity (or an unmarked source-hash mismatch) must not make a
        // newly added entity appear translated.
        $source_entities = $localization->get_source_entities( $course_id );
        if ( is_wp_error( $source_entities ) ) return $source_entities;
        $required_source_hashes = [];
        foreach ( (array) $source_entities as $entity ) {
            $required_source_hashes[(string) $entity['entity_type'] . ':' . (int) $entity['entity_id']] = (string) $entity['source_hash'];
        }
        $current_localizations = $localization->get_localizations( $course_id, [], true );
        if ( is_wp_error( $current_localizations ) ) return $current_localizations;
		$entity_is_current = static function ( $localized ) use ( $required_source_hashes ) {
			$workflow_status = (string) ( $localized['status'] ?? $localized['workflow_status'] ?? '' );
			if ( ! empty( $localized['is_stale'] ) || ! in_array( $workflow_status, array( 'approved', 'published' ), true ) ) {
				return false;
			}
			$key         = (string) ( $localized['entity_type'] ?? '' ) . ':' . (int) ( $localized['entity_id'] ?? 0 );
			$stored_hash = $localized['source_hash'] ?? null;
			return isset( $required_source_hashes[ $key ] )
				&& is_string( $stored_hash ) && '' !== $stored_hash
				&& hash_equals( $required_source_hashes[ $key ], $stored_hash );
		};
		// Coverage and the new snapshot consume the same current review fences.
		$current_localizations = array_values( array_filter( (array) $current_localizations, $entity_is_current ) );
		try {
			$working_syllabus = $this->publication_structure_rows(
				$wpdb,
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id, sort_order, id",
					$course_id
				)
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'publication_structure_read_failed', 'Course publication content could not be read.', array( 'status' => 503 ) );
		}
		if ( is_wp_error( $working_syllabus ) ) {
			return $working_syllabus;
		}
		foreach ( $working_syllabus as &$syllabus ) {
			unset( $syllabus['youtube_id'], $syllabus['gdrive_file_id'], $syllabus['subtitle_gdrive_id'], $syllabus['file_version_id'], $syllabus['subtitle_version_id'], $syllabus['recording_url'], $syllabus['subtitle_language'], $syllabus['original_filename'], $syllabus['is_encrypted'] );
			// Snapshots taken before the session layout column existed carry
			// no layout; new ones always carry a normalised one (null =
			// inherit the course). Parent sessions only: occurrences never
			// store their own and follow their parent on read.
			$layout = $syllabus['header_layout'] ?? null;
			$syllabus['header_layout'] = (int) ( $syllabus['parent_id'] ?? 0 ) > 0
				? null
				: ( is_string( $layout ) && in_array( $layout, array( 'immersive', 'split' ), true ) ? $layout : null );
		}
		unset( $syllabus );
		$calendar_image_intents = IARF_LMS_Calendar_Image_Intent::snapshot( $course, $working_syllabus );
        $working_tracks = $localization->get_media_tracks( $course_id, false );
        if ( is_wp_error( $working_tracks ) ) return $working_tracks;
        if ( ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'publication_media_read_failed', 'Media tracks could not be read for publication.', [ 'status' => 503 ] );
        }
        // Publication eligibility is intentionally unit-scoped. A target is
        // publishable when at least one complete session/occurrence is ready
        // for its declared delivery level; completion_percent remains progress
        // information rather than an all-or-nothing publication requirement.
        $working_languages = $localization->add_learning_content_coverage(
            $course_id,
            (array) $working_languages,
            true,
            $current_localizations,
            $working_syllabus,
            $working_tracks
        );

        $languages = [];
        $publishable_languages = [];
        foreach ( (array) $working_languages as $working ) {
            $code = IARF_LMS_Localization_Service::normalize_language( $working['language'] ?? $working['language_code'] ?? '' );
            if ( ! $code ) continue;
            if ( ! empty( $working['source'] ) ) {
                $working['status'] = 'published';
                $languages[] = $working;
                continue;
            }
            $publishable = ! empty( $working['has_translated_session'] );
            if ( $publishable ) {
                $working['status'] = 'published';
                $working['workflow_status'] = 'published';
                $working['carried_forward'] = false;
                $languages[] = $working;
                $publishable_languages[$code] = true;
                continue;
            }
        }

		$localizations = array_values(
			array_filter(
				$current_localizations,
				static function ( $localized ) use ( $publishable_languages ) {
					$code = IARF_LMS_Localization_Service::normalize_language( $localized['language'] ?? $localized['language_code'] ?? '' );
					return isset( $publishable_languages[ $code ] );
				}
			)
		);
        foreach ( $localizations as &$localized ) {
            $localized['status'] = 'published';
            $localized['workflow_status'] = 'published';
            $localized['is_stale'] = false;
            $localized['carried_forward'] = false;
        }
        unset( $localized );
        $media_tracks = [];
        $source_language = IARF_LMS_Localization_Service::normalize_language( $course['source_language'] ?? 'und' ) ?: 'und';
        foreach ( (array) $working_tracks as $track ) {
            $code = IARF_LMS_Localization_Service::normalize_language( $track['language_code'] ?? $track['language'] ?? 'und' ) ?: 'und';
            if ( $code === $source_language || 'und' === $code || isset( $publishable_languages[$code] ) ) {
                $track['carried_forward'] = false;
                $media_tracks[] = $track;
            }
        }
        $contributor_service = new IARF_LMS_Contributor_Service();
        $syllabus_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id, sort_order, id",
            $course_id
        ) );
        $learning_operations = null;
        if ( class_exists( 'IARF_LMS_Learning_Feature_Gate' ) ) {
            $dependent_learning_feature = false;
            foreach ( [ 'assessments', 'assessment_placements', 'learner_course_work', 'assignments', 'completion_engine', 'certificates' ] as $feature ) {
                if ( IARF_LMS_Learning_Feature_Gate::enabled( $feature, $course_id ) ) $dependent_learning_feature = true;
            }
            $profiles_enabled = IARF_LMS_Learning_Feature_Gate::enabled( 'learning_profiles', $course_id );
            if ( $dependent_learning_feature && ! $profiles_enabled ) {
                return new WP_Error( 'learning_profile_rollout_required', 'Enable Learning Profiles for this item before publishing dependent learning modules.', [ 'status' => 409 ] );
            }
            if ( $profiles_enabled ) {
                $profile_service = new IARF_LMS_Learning_Profile_Service();
                $would_create_learning_profile = false;
                $profile = $profile_service->snapshot( $course_id, $read_only, $would_create_learning_profile );
                if ( is_wp_error( $profile ) ) return $profile;
                if ( $read_only ) $preview_metadata['would_create_learning_profile'] = $would_create_learning_profile;
                $profile_issues = $profile_service->validate_for_publication( $course_id, $profile );
                if ( $profile_issues ) {
                    return new WP_Error( 'learning_profile_publication_invalid', 'The item learning design is not ready to publish.', [ 'status' => 409, 'issues' => $profile_issues ] );
                }
                $assessment_snapshot = [ 'assessments' => [], 'placements' => [] ];
                if ( class_exists( 'IARF_LMS_Assessment_Service' ) ) {
                    $pending_assessment_revisions = [];
                    $assessment_snapshot = ( new IARF_LMS_Assessment_Service() )->publication_snapshot( $course_id, get_current_user_id(), $read_only, $pending_assessment_revisions );
                    if ( is_wp_error( $assessment_snapshot ) ) return $assessment_snapshot;
                    if ( $read_only ) $preview_metadata['pending_assessment_revisions'] = $pending_assessment_revisions;
                }
                $completion_rule_set = null;
                if ( class_exists( 'IARF_LMS_Completion_Rule_Service' ) ) {
                    $completion_rule_set = ( new IARF_LMS_Completion_Rule_Service() )->publication_snapshot( $course_id );
                    if ( is_wp_error( $completion_rule_set ) ) return $completion_rule_set;
                }
                $certificate_template = null;
                if ( class_exists( 'IARF_LMS_Certificate_Service' ) ) {
                    $certificate_template = ( new IARF_LMS_Certificate_Service() )->publication_snapshot( $course_id, $profile );
                    if ( is_wp_error( $certificate_template ) ) return $certificate_template;
                }
                $learning_operations = array_merge( [
                    'schema' => 1,
                    'profile' => $profile,
                    'completion_rule_set' => $completion_rule_set,
                    'certificate_template' => $certificate_template,
                ], $assessment_snapshot );
            }
        }
		try {
			$attachments = $this->publication_structure_rows(
				$wpdb,
				$wpdb->prepare(
					"SELECT * FROM {$wpdb->prefix}iarf_lms_attachments WHERE course_id = %d ORDER BY syllabus_id, sort_order, id",
					$course_id
				)
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'publication_structure_read_failed', 'Course publication content could not be read.', array( 'status' => 503 ) );
		}
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}
        foreach ( $attachments as &$attachment ) {
			unset( $attachment['file_version_id'], $attachment['gdrive_file_id'], $attachment['original_filename'], $attachment['is_encrypted'] );
            $attachment_id = (int) ( $attachment['id'] ?? 0 );
            $url = (string) ( $attachment['url'] ?? '' );
            if ( $this->is_derived_attachment_download_url( $url, $course_id, $attachment_id ) ) {
                // Delivery credentials are actor/request scoped and must never
                // become part of an immutable publication revision.
                $attachment['url'] = '';
            }
        }
        unset( $attachment );
        $document_validation = [ 'warnings' => [] ];
        $attachments = $this->validate_snapshot_document_options( $course_id, $attachments, $document_validation );
        if ( is_wp_error( $attachments ) ) return $attachments;
        $attachments = IARF_LMS_Resource_Publication_Service::validate_snapshot( (int) $course_id, $attachments, $media_tracks );
        if ( is_wp_error( $attachments ) ) return $attachments;

        $structure = $this->structure_snapshot( $wpdb, (int) $course_id, $working_syllabus, $source_language, (bool) $read_only );
        if ( is_wp_error( $structure ) ) return $structure;

        // Sections are additive keys inside the same optional structure block, and
        // only when at least one section has units or a unit is marked. A course
        // without them keeps a byte-identical snapshot.
        if ( null !== $structure ) {
            $sections = ( new IARF_LMS_Section_Service() )->snapshot_block( $wpdb, (int) $course_id, $working_syllabus );
            if ( is_wp_error( $sections ) ) return $sections;
            if ( $sections ) $structure = array_merge( $structure, $sections );
        }

        $snapshot = [
            'schema' => 2,
            'course' => $course,
            'syllabus' => $working_syllabus,
            'attachments' => $attachments,
            'course_relationships' => $contributor_service->get_for_course( $course_id ),
            'syllabus_relationships' => $contributor_service->get_for_syllabus_ids( $course_id, $syllabus_ids ),
            'languages' => $languages,
            'localizations' => $localizations,
            'media_tracks' => $media_tracks,
            'learning_operations' => $learning_operations,
            'calendar_image_intents' => $calendar_image_intents,
            'document_validation' => $document_validation,
            'translation_workflow' => [
                'working_languages' => array_values( array_map( static function( $row ) {
                    return [
                        'language' => (string) ( $row['language'] ?? $row['language_code'] ?? '' ),
                        'status' => (string) ( $row['status'] ?? $row['workflow_status'] ?? 'draft' ),
                        'completion_percent' => (int) ( $row['completion_percent'] ?? 0 ),
                        'delivery_level' => (string) ( $row['delivery_level'] ?? 'text' ),
                    ];
                }, (array) $working_languages ) ),
                'carried_forward_languages' => [],
            ],
        ];
        // Present only while texts are switched on and migrated; otherwise the
        // payload is exactly what it was before texts existed.
        if ( null !== $structure ) $snapshot['structure'] = $structure;
        return $snapshot;
    }

	/**
	 * Native texts of the course, in unit order then text order, without bodies.
	 *
	 * Texts attached to something that is not a top-level syllabus row are detached
	 * and left out. When the snapshot is built for a request or backfill (not a
	 * preview) the missing immutable version rows are written here, content
	 * addressed, so that a candidate never refers to a body that cannot be served.
	 *
	 * @param wpdb   $database        Current publication database connection.
	 * @param int    $course_id       Course ID.
	 * @param array  $syllabus        Snapshot syllabus rows.
	 * @param string $source_language Normalised course source language.
	 * @param bool   $read_only       True for a preview: nothing is written.
	 * @return array|WP_Error|null Null when texts are off or not migrated.
	 */
	private function structure_snapshot( $database, $course_id, array $syllabus, $source_language, $read_only ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::pages_ready( $database ) ) {
			return null;
		}
		$failure = new WP_Error( 'publication_structure_read_failed', 'Course texts could not be read for publication.', array( 'status' => 503 ) );
		$units   = array();
		foreach ( $syllabus as $row ) {
			if ( 0 === (int) ( $row['parent_id'] ?? 0 ) ) $units[ (int) $row['id'] ] = count( $units );
		}
		// Bodies are read only when version rows may be written.
		$columns = $read_only
			? 'id, syllabus_id, title, sort_order, body_hash, word_count'
			: 'id, syllabus_id, title, sort_order, body, body_hash, word_count, outline';
		try {
			$rows = $this->publication_structure_rows(
				$database,
				$database->prepare(
					"SELECT {$columns} FROM {$database->prefix}iarf_lms_pages WHERE course_id = %d ORDER BY syllabus_id, sort_order, id",
					$course_id
				)
			);
		} catch ( Throwable $error ) {
			return $failure;
		}
		if ( is_wp_error( $rows ) ) return $failure;

		$pages = array();
		foreach ( $rows as $row ) {
			$unit = (int) ( $row['syllabus_id'] ?? 0 );
			if ( ! isset( $units[ $unit ] ) ) continue;
			$pages[] = array( 'unit' => $units[ $unit ], 'row' => $row );
		}
		usort(
			$pages,
			static function ( $a, $b ) {
				return array( $a['unit'], (int) $a['row']['sort_order'], (int) $a['row']['id'] )
					<=> array( $b['unit'], (int) $b['row']['sort_order'], (int) $b['row']['id'] );
			}
		);

		$entries = array();
		$included = array();
		foreach ( $pages as $page ) {
			$row       = $page['row'];
			$body_hash = (string) ( $row['body_hash'] ?? '' );
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $body_hash ) ) return $failure;
			if ( ! $read_only ) {
				if ( ! is_string( $row['body'] ?? null ) || ! hash_equals( $body_hash, hash( 'sha256', $row['body'] ) ) ) return $failure;
				$written = $this->retain_page_version( $database, $course_id, (int) $row['id'], $source_language, $row );
				if ( is_wp_error( $written ) ) return $written;
			}
			$included[ (int) $row['id'] ] = true;
			$entries[] = array(
				'id'           => (int) $row['id'],
				'syllabus_id'  => (int) $row['syllabus_id'],
				'title'        => (string) $row['title'],
				'sort_order'   => (int) $row['sort_order'],
				'body_hash'    => $body_hash,
				'word_count'   => (int) $row['word_count'],
				'translations' => array(),
			);
		}

		$translations = $this->structure_translations( $database, $course_id, $included, $read_only );
		if ( is_wp_error( $translations ) ) return $translations;
		foreach ( $entries as $index => $entry ) {
			if ( isset( $translations[ $entry['id'] ] ) ) $entries[ $index ]['translations'] = $translations[ $entry['id'] ];
		}
		return array( 'pages' => $entries );
	}

	/**
	 * Ready translations of the included texts, in language order.
	 *
	 * Version rows are written content-addressed when the build may write, the
	 * way the source versions are; a stale ready translation is published too.
	 * Drafts never leave the working tables. Missing translation table (a
	 * version-1 site) publishes no translations, as before.
	 *
	 * @param object            $database  Current publication database connection.
	 * @param int               $course_id Course ID.
	 * @param array<int,bool>   $included  Page IDs in this snapshot.
	 * @param bool              $read_only True for a preview: nothing is written.
	 * @return array<int,array<int,array<string,mixed>>>|WP_Error page_id => entries.
	 */
	private function structure_translations( $database, $course_id, array $included, $read_only ) {
		$failure = new WP_Error( 'publication_structure_read_failed', 'Course text translations could not be read for publication.', array( 'status' => 503 ) );
		if ( ! $included || ! IARF_LMS_Course_Structure_Schema::translations_ready( $database ) ) {
			return array();
		}
		$columns = $read_only
			? 'page_id, language_code, title, body_hash, word_count'
			: 'page_id, language_code, title, body, body_hash, word_count, outline';
		try {
			$rows = $this->publication_structure_rows(
				$database,
				$database->prepare(
					"SELECT {$columns} FROM {$database->prefix}iarf_lms_page_translations WHERE course_id = %d AND status = 'ready' ORDER BY page_id ASC, language_code ASC",
					$course_id
				)
			);
		} catch ( Throwable $error ) {
			return $failure;
		}
		if ( is_wp_error( $rows ) ) return $failure;

		$translations = array();
		foreach ( $rows as $row ) {
			$page_id  = (int) ( $row['page_id'] ?? 0 );
			if ( ! isset( $included[ $page_id ] ) ) continue;
			$language = IARF_LMS_Localization_Service::normalize_language( $row['language_code'] ?? '' );
			$hash     = (string) ( $row['body_hash'] ?? '' );
			if ( ! $language || 'und' === $language || ! preg_match( '/^[a-f0-9]{64}$/D', $hash ) ) return $failure;
			if ( ! $read_only ) {
				if ( ! is_string( $row['body'] ?? null ) || ! hash_equals( $hash, hash( 'sha256', $row['body'] ) ) ) return $failure;
				$written = $this->retain_page_version(
					$database,
					$course_id,
					$page_id,
					$language,
					array(
						'body_hash'  => $hash,
						'title'      => (string) ( $row['title'] ?? '' ),
						'body'       => (string) $row['body'],
						'word_count' => (int) ( $row['word_count'] ?? 0 ),
						'outline'    => (string) ( $row['outline'] ?? '[]' ),
					)
				);
				if ( is_wp_error( $written ) ) return $written;
			}
			$translations[ $page_id ][] = array(
				'language'   => $language,
				'title'      => (string) ( $row['title'] ?? '' ),
				'body_hash'  => $hash,
				'word_count' => (int) ( $row['word_count'] ?? 0 ),
			);
		}
		foreach ( $translations as $page_id => $list ) {
			usort( $list, static fn( $left, $right ) => (string) $left['language'] <=> (string) $right['language'] );
			$translations[ $page_id ] = $list;
		}
		return $translations;
	}

	/**
	 * Insert the immutable version row of one text or translation unless it already exists.
	 *
	 * @param object $database     Current publication database connection.
	 * @param int    $course_id    Course ID.
	 * @param int    $page_id      Text ID.
	 * @param string $language     Version language.
	 * @param array  $row          Body fields: body_hash, title, body, word_count, outline.
	 * @return true|WP_Error
	 * @phpstan-impure
	 */
	private function retain_page_version( $database, $course_id, $page_id, $language, array $row ) {
		$failure = new WP_Error( 'publication_structure_read_failed', 'Course texts could not be read for publication.', array( 'status' => 503 ) );
		try {
			$statement = $database->prepare(
				"INSERT INTO {$database->prefix}iarf_lms_page_versions (course_id, page_id, language_code, body_hash, title, body, word_count, outline, created_at) VALUES (%d, %d, %s, %s, %s, %s, %d, %s, %s) ON DUPLICATE KEY UPDATE id = id",
				$course_id,
				$page_id,
				$language,
				(string) $row['body_hash'],
				(string) $row['title'],
				(string) $row['body'],
				(int) $row['word_count'],
				(string) ( $row['outline'] ?? '[]' ),
				gmdate( 'Y-m-d H:i:s' )
			);
			if ( ! is_string( $statement ) ) return $failure;
			$database->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Content-addressed immutable version, written once.
			$result = $database->query( $statement );
		} catch ( Throwable $error ) {
			return $failure;
		}
		return false === $result || '' !== $database->last_error ? $failure : true;
	}

	/**
	 * Observe one current structural read before any later query can erase its diagnostic.
	 *
	 * @param wpdb  $database Current publication database connection.
	 * @param mixed $statement Prepared current content query or failed preparation.
	 * @return array|WP_Error Current rows or the finite structural read failure.
	 * @phpstan-impure
	 */
	private function publication_structure_rows( $database, $statement ) {
		try {
			if ( ! is_string( $statement ) || '' === $statement ) {
				return new WP_Error( 'publication_structure_read_failed', 'Course publication content could not be read.', array( 'status' => 503 ) );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- New publication content consumes current rows once.
			$rows = $database->get_results( $statement, ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $database->last_error ) {
				return new WP_Error( 'publication_structure_read_failed', 'Course publication content could not be read.', array( 'status' => 503 ) );
			}
			return $rows;
		} catch ( Throwable $error ) {
			return new WP_Error( 'publication_structure_read_failed', 'Course publication content could not be read.', array( 'status' => 503 ) );
		}
	}

    /** Derived LMS delivery URLs are request-scoped, never publication data. */
    private function is_derived_attachment_download_url( $url, $course_id, $attachment_id ) {
        if ( ! $url || (int) $course_id < 1 || (int) $attachment_id < 1 ) return false;
        $base = rest_url( "iarf-lms/v1/courses/" . (int) $course_id . "/attachments/" . (int) $attachment_id . "/download" );
        return $url === $base || 0 === strpos( (string) $url, $base . '?' );
    }

    /**
     * Validate curated document alternatives for the candidate. Any invalid,
     * revoked, or foreign pin blocks the candidate with an actionable error
     * (the previous published snapshot stays intact); alternatives are never
     * silently dropped and the course is never published altered. Document
     * coverage never feeds label completion.
     */
    private function validate_snapshot_document_options( $course_id, array $attachments, array &$document_validation ) {
        $warnings = [];
        $last_published = ( new IARF_LMS_Published_Snapshot_Reader() )->get( (int) $course_id, false );
        $last_options_by_attachment = [];
        if ( is_array( $last_published ) ) {
            foreach ( (array) ( $last_published['attachments'] ?? [] ) as $row ) {
                $row = (array) $row;
                $id = (int) ( $row['id'] ?? 0 );
                if ( $id > 0 ) $last_options_by_attachment[$id] = $row['document_options'] ?? [];
            }
        }
        foreach ( $attachments as &$attachment ) {
            $result = IARF_LMS_Document_Resource_Resolver::validate_options_for_publication(
                $attachment,
                $last_options_by_attachment[(int) ( $attachment['id'] ?? 0 )] ?? [],
                [ 'course_id' => (int) $course_id ]
            );
            if ( is_wp_error( $result ) ) return $result;
            $attachment['document_options'] = IARF_LMS_Document_Resource_Resolver::encode_stored_options( $result['options'] );
            foreach ( $result['warnings'] as $warning ) $warnings[] = $warning;
        }
        unset( $attachment );
        $document_validation = [ 'warnings' => $warnings ];
        return $attachments;
    }

}
