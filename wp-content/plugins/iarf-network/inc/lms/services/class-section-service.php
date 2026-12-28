<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-structure-schema.php';
require_once __DIR__ . '/class-course-structure-gate.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-course-revision-store.php';
require_once __DIR__ . '/class-page-translation-service.php';
require_once __DIR__ . '/class-unit-progression.php';

/**
 * Course sections (P7): headings over units, the "no live meeting" mark, and
 * heading translations.
 *
 * The order of a course is its top-level units' `sort_order` and nothing else;
 * a section owns no order. A unit records which section it belongs to in
 * `iarf_lms_unit_settings`; a unit that records nothing (or whose row names a
 * section that no longer exists) takes the section of the unit before it, so
 * units before the first heading belong to none. A section is *split* when its
 * resolved units are not one contiguous run; that is reported, never refused.
 *
 * Writes are revision-guarded draft writes in their own transactions, fire
 * `iarf_lms_course_revision_advanced` only after a known commit, have no
 * calendar, Zoom, mail or notification side effects, and never cancel an
 * active publication unless the request says `supersede_candidate`.
 *
 * A course without rows in these tables reads exactly as before: the read
 * helpers return an empty array and callers keep today's structure block.
 */
final class IARF_LMS_Section_Service {
	const TITLE_MAX       = 200;
	const DESCRIPTION_MAX = 1000;
	const MAX_SECTIONS    = 200;
	const STATUSES        = array( 'draft', 'ready' );

	/* ------------------------------------------------------------------ */
	/* Reads                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * The structure block for a course read, beside the texts.
	 *
	 * @param object     $course             Course row (or the published snapshot's course).
	 * @param array|null $published_snapshot The snapshot the reader is served, or null for working readers.
	 * @param bool       $working            Whether the reader reads working content.
	 * @param bool       $can_manage         Whether empty sections are listed.
	 * @param string     $language           Reader's requested content language.
	 * @return array Empty when sections are off or not migrated.
	 */
	public function structure_for_read( $course, $published_snapshot, $working, $can_manage, $language = '' ) {
		$course_id = (int) ( $course->id ?? 0 );
		if ( $course_id < 1 || ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::sections_ready() ) {
			return array();
		}
		if ( is_array( $published_snapshot ) ) {
			return $this->published_block( $published_snapshot, $language );
		}
		if ( ! $working ) {
			return array( 'sections' => array(), 'no_meeting' => array(), 'available_at' => array() );
		}
		return $this->working_block( $course, $can_manage );
	}

	/**
	 * Working structure: sections with units in unit order, then empty ones.
	 *
	 * @param object $course     Course row.
	 * @param bool   $can_manage Include empty_sections.
	 * @return array{sections?:array,no_meeting?:array,empty_sections?:array}
	 */
	public function working_block( $course, $can_manage ) {
		$course_id = (int) $course->id;
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::sections_ready() ) {
			return array();
		}
		$state = $this->course_state( $course_id );
		if ( is_wp_error( $state ) ) return array();
		$resolved = self::resolve( $state );
		$sections = array();
		foreach ( $resolved['filled'] as $section_id => $unit_ids ) {
			$row      = $state['sections'][ $section_id ];
			$sections[] = array(
				'id'          => (int) $section_id,
				'title'       => (string) $row['title'],
				'description' => (string) $row['description'],
				'unit_ids'    => $unit_ids,
				'split'       => self::is_split( $unit_ids, $state['positions'] ),
			);
		}
		$block = array(
			'sections'     => $sections,
			'no_meeting'   => $resolved['no_meeting'],
			'available_at' => $this->available_list( $state ),
		);
		if ( $can_manage ) {
			$empty = array();
			foreach ( $resolved['empty'] as $section_id ) {
				$empty[] = array(
					'id'          => (int) $section_id,
					'title'       => (string) $state['sections'][ $section_id ]['title'],
					'description' => (string) $state['sections'][ $section_id ]['description'],
				);
			}
			$block['empty_sections'] = $empty;
		}
		return $block;
	}

	/**
	 * Published structure from the snapshot, localised for the reader.
	 *
	 * @param array  $snapshot Published snapshot.
	 * @param string $language Reader's requested content language.
	 * @return array{sections:array,no_meeting:array}
	 */
	public function published_block( array $snapshot, $language = '' ) {
		$source   = IARF_LMS_Localization_Service::normalize_language( $snapshot['course']['source_language'] ?? 'und' ) ?: 'und';
		$sections = array();
		foreach ( (array) ( $snapshot['structure']['sections'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry['id'] ?? 0 ) < 1 ) continue;
			$title       = (string) ( $entry['title'] ?? '' );
			$description = (string) ( $entry['description'] ?? '' );
			$translation = self::published_translation( $entry, $language, $source );
			if ( null !== $translation ) {
				// A title-only translation never blanks the source description, and
				// an empty title never blanks the source title.
				$translated_title       = (string) ( $translation['title'] ?? '' );
				$translated_description = (string) ( $translation['description'] ?? '' );
				if ( '' !== $translated_title ) $title = $translated_title;
				if ( '' !== $translated_description ) $description = $translated_description;
			}
			$sections[] = array(
				'id'          => (int) $entry['id'],
				'title'       => $title,
				'description' => $description,
				'unit_ids'    => array_values( array_map( 'intval', (array) ( $entry['unit_ids'] ?? array() ) ) ),
			);
		}
		$available = array();
		foreach ( (array) ( $snapshot['structure']['available_at'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry['syllabus_id'] ?? 0 ) < 1 ) continue;
			$opens = IARF_LMS_Unit_Progression::parse_timestamp( $entry['at'] ?? null );
			if ( null === $opens ) continue;
			$available[] = array(
				'syllabus_id' => (int) $entry['syllabus_id'],
				'at'          => IARF_LMS_Unit_Progression::format_rfc3339( $opens ),
			);
		}
		return array(
			'sections'     => $sections,
			'no_meeting'   => array_values( array_map( 'intval', (array) ( $snapshot['structure']['no_meeting'] ?? array() ) ) ),
			'available_at' => $available,
		);
	}

	/**
	 * The ready heading translation a published reader is served, if any.
	 *
	 * The language chain is the page translations' one: primary subtag matching,
	 * never another script, and never a variant standing in for the source.
	 *
	 * @param array  $entry           Snapshot section entry.
	 * @param string $language        Requested language.
	 * @param string $source_language Course source language.
	 * @return array|null
	 */
	public static function published_translation( array $entry, $language, $source_language = '' ) {
		if ( ! class_exists( 'IARF_LMS_Page_Translation_Service' ) ) return null;
		return IARF_LMS_Page_Translation_Service::published_entry( $entry, $language, $source_language );
	}

	/**
	 * Managers' working structure read.
	 *
	 * @param int $course_id Course ID.
	 * @return array|WP_Error { course_id, content_revision, structure }
	 */
	public function read_structure( $course_id ) {
		$course_id = absint( $course_id );
		$course    = $this->readable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$block = $this->working_block( $course, true );
		// The token is taken from a second read of the same state; a concurrent
		// structure change between the two can only make a later fenced save
		// refuse, never overwrite.
		$token = $this->structure_revision_for_course( $course_id );
		return array(
			'course_id'          => $course_id,
			'content_revision'   => (int) $course->content_revision,
			'structure'          => $block,
			'structure_revision' => is_string( $token ) ? $token : null,
		);
	}

	/**
	 * The structure conflict token of one course: a hash of the ordered units,
	 * the section rows and every unit's stored settings (membership, the
	 * no-meeting mark and the release date). Heading translations are not
	 * part of it: they never change what a structure save would overwrite.
	 * Null when sections are off or not migrated for this course.
	 *
	 * @param int $course_id Course ID.
	 * @return string|null|WP_Error
	 */
	public function structure_revision_for_course( $course_id ) {
		$course_id = absint( $course_id );
		if ( $course_id < 1 || ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::sections_ready() ) {
			return null;
		}
		$state = $this->course_state( $course_id );
		if ( is_wp_error( $state ) ) return $state;
		return $this->state_revision( $state );
	}

	/**
	 * Refuse a stale structure token, when the caller sent one. An absent
	 * token keeps the pre-token behaviour (the content revision fence only),
	 * so older callers keep working.
	 *
	 * @param int   $course_id Course ID.
	 * @param mixed $expected  Token the caller read its outline from, as sent; checked here.
	 * @return true|WP_Error
	 */
	public function assert_expected_structure_revision( $course_id, $expected ) {
		if ( null === $expected || '' === $expected ) return true;
		if ( ! is_string( $expected ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $expected ) ) {
			return new WP_Error( 'invalid_structure_revision', 'expected_structure_revision must be the 64-character token returned by a structure read.', array( 'status' => 400, 'path' => '/expected_structure_revision' ) );
		}
		$current = $this->structure_revision_for_course( $course_id );
		if ( is_wp_error( $current ) ) return $current;
		if ( null === $current ) return true;
		return $this->structure_conflict( $expected, $current );
	}

	/**
	 * The same check against a state already read (under the write lock).
	 *
	 * @param mixed $expected Token the caller read its outline from, as sent; checked here.
	 * @param array $state    Course state.
	 * @return true|WP_Error
	 */
	private function assert_structure_revision_against_state( $expected, array $state ) {
		if ( null === $expected || '' === $expected ) return true;
		if ( ! is_string( $expected ) || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $expected ) ) {
			return new WP_Error( 'invalid_structure_revision', 'expected_structure_revision must be the 64-character token returned by a structure read.', array( 'status' => 400, 'path' => '/expected_structure_revision' ) );
		}
		return $this->structure_conflict( $expected, $this->state_revision( $state ) );
	}

	/**
	 * @param string $expected Expected token.
	 * @param string $current  Current token.
	 * @return true|WP_Error
	 */
	private function structure_conflict( $expected, $current ) {
		if ( hash_equals( $current, $expected ) ) return true;
		return new WP_Error( 'structure_revision_conflict', 'The sections changed after they were read.', array(
			'status'                    => 409,
			'path'                      => '/expected_structure_revision',
			'expected_structure_revision' => $expected,
			'current_structure_revision'  => $current,
		) );
	}

	/**
	 * The token of one course state: ordered units, section rows and stored
	 * per-unit settings, in a fixed order.
	 *
	 * @param array $state Course state.
	 * @return string
	 */
	private function state_revision( array $state ) {
		$sections = array();
		foreach ( $state['sections'] as $section_id => $row ) {
			$sections[] = array(
				'id'          => (int) $section_id,
				'title'       => (string) $row['title'],
				'description' => (string) $row['description'],
			);
		}
		$settings = array();
		foreach ( $state['settings'] as $unit_id => $row ) {
			$settings[] = array(
				'syllabus_id'  => (int) $unit_id,
				'section_id'   => null === $row['section_id'] ? null : (int) $row['section_id'],
				'no_meeting'   => ! empty( $row['no_meeting'] ),
				'available_at' => $row['available_at'] ?? null,
			);
		}
		$projection = array(
			'structure' => 1,
			'units'     => array_values( array_map( 'intval', $state['units'] ) ),
			'sections'  => $sections,
			'settings'  => $settings,
		);
		$encoded = wp_json_encode( $projection );
		return hash( 'sha256', false === $encoded ? serialize( $projection ) : $encoded );
	}

	/**
	 * Every section of the course beside one language's heading translations.
	 *
	 * @param int        $course_id         Course ID.
	 * @param string     $language          Target language.
	 * @param array|null $allowed_languages Languages the caller may use; null for an editor.
	 * @return array|WP_Error
	 */
	public function list_translations( $course_id, $language, $allowed_languages = null, $actor_id = 0 ) {
		$course_id = absint( $course_id );
		$course    = $this->readable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$language = $this->listed_language( $language, $allowed_languages );
		if ( is_wp_error( $language ) ) return $language;

		$state = $this->course_state( $course_id );
		if ( is_wp_error( $state ) ) return $state;
		$rows = $this->translation_rows( $course_id, $language );
		if ( is_wp_error( $rows ) ) return $rows;

		// The same order the structure read uses: sections by their first unit,
		// then the empty ones by id. Translators read the outline, not the table.
		$resolved = self::resolve( $state );
		$ordered  = array_keys( $resolved['filled'] );
		foreach ( $resolved['empty'] as $section_id ) $ordered[] = $section_id;

		// Headings belong to the course: a session-scoped holder sees the
		// source headings (context) but not their working translations.
		$headings_readable = (int) $actor_id < 1 || ! class_exists( 'IARF_LMS_Translation_Access' )
			|| IARF_LMS_Translation_Access::can_read_entity( (int) $actor_id, $course_id, (string) $language, 'course', $course_id );
		$sections = array();
		foreach ( $ordered as $section_id ) {
			$row         = $state['sections'][ (int) $section_id ];
			$translation = $headings_readable ? ( $rows[ (int) $section_id ] ?? null ) : null;
			$sections[]  = array(
				'id'          => (int) $section_id,
				'source'      => array(
					'title'       => (string) $row['title'],
					'description' => (string) $row['description'],
				),
				'title'       => null === $translation ? null : (string) $translation['title'],
				'description' => null === $translation ? null : (string) $translation['description'],
				'status'      => null === $translation ? null : (string) $translation['status'],
				'updated_at'  => null === $translation ? null : $this->rfc3339( (string) $translation['updated_at'] ),
			);
		}
		return array(
			'course_id'        => $course_id,
			'content_revision' => (int) $course->content_revision,
			'language'         => $language,
			'sections'         => $sections,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Writes                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Save the whole section list, membership and the "no live meeting" set.
	 *
	 * @param int   $course_id Course ID.
	 * @param array $params    sections, no_meeting?, expected_revision, dry_run?, supersede_candidate?
	 * @param int   $actor_id  Acting user.
	 * @return array|WP_Error { structure, content_revision, checks, dry_run }
	 */
	public function save_structure( $course_id, array $params, $actor_id ) {
		$course_id = absint( $course_id );
		$course    = $this->writable( $course_id );
		if ( is_wp_error( $course ) ) return $course;

		$request = $this->validate_structure_request( $course_id, $params );
		if ( is_wp_error( $request ) ) return $request;
		$revision = $this->assert_revision( $course_id, $params, false );
		if ( is_wp_error( $revision ) ) return $revision;

		$state = $this->course_state( $course_id );
		if ( is_wp_error( $state ) ) return $state;
		$token_check = $this->assert_structure_revision_against_state( $params['expected_structure_revision'] ?? null, $state );
		if ( is_wp_error( $token_check ) ) return $token_check;
		$plan = $this->plan( $state, $request );

		if ( ! empty( $params['dry_run'] ) ) {
			// A dry run reports the current token, not the virtual state's:
			// the token names what is stored, and nothing was written.
			return $this->write_response( $this->virtual_state( $state, $request ), (int) $revision, true, $this->state_revision( $state ) );
		}
		if ( ! $plan['changes'] ) {
			return $this->write_response( $state, (int) $revision, false );
		}

		$result = $this->in_transaction(
			'mutate_structure',
			$course_id,
			$params,
			function () use ( $course_id, $params, $actor_id ) {
				$state = $this->course_state( $course_id, true );
				if ( is_wp_error( $state ) ) return $state;
				// The syllabus may have moved under us; the request is re-validated
				// against the locked rows before anything is written.
				$request = $this->validate_structure_request( $course_id, $params, $state );
				if ( is_wp_error( $request ) ) return $request;
				// And the token is re-checked against the locked state, so a
				// sections change that landed after the outer check still
				// refuses instead of being overwritten.
				$token_check = $this->assert_structure_revision_against_state( $params['expected_structure_revision'] ?? null, $state );
				if ( is_wp_error( $token_check ) ) return $token_check;
				$applied = $this->apply_structure( $course_id, $state, $request, $actor_id );
				if ( is_wp_error( $applied ) ) return $applied;
				$completion = $this->recalculate_completion( $course_id, null );
				if ( is_wp_error( $completion ) ) return $completion;
				return $applied;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		$after = $this->course_state( $course_id );
		if ( is_wp_error( $after ) ) return $after;
		return $this->write_response( $after, (int) $result, false );
	}

	/**
	 * Save or delete the heading translations of the listed sections.
	 *
	 * @param int    $course_id         Course ID.
	 * @param string $language          Target language.
	 * @param array  $params            sections, expected_revision, dry_run?, supersede_candidate?
	 * @param int    $actor_id          Acting user.
	 * @param array|null $allowed_languages Languages the caller may use; null for an editor.
	 * @return array|WP_Error
	 */
	public function save_translations( $course_id, $language, array $params, $actor_id, $allowed_languages = null ) {
		$course_id = absint( $course_id );
		$course    = $this->writable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		// A section heading belongs to the course (a section can hold many
		// sessions), so only a course-wide save right covers it. Editors
		// arrive with $allowed_languages === null and are not re-asked.
		if ( null !== $allowed_languages && class_exists( 'IARF_LMS_Translation_Access' ) && (int) $actor_id > 0 ) {
			$language_tag = $this->listed_language( $language, $allowed_languages );
			if ( ! is_wp_error( $language_tag ) && ! IARF_LMS_Translation_Access::can_save_entity( (int) $actor_id, $course_id, (string) $language_tag, 'course', $course_id, $course ) ) {
				return new WP_Error( 'translation_access_denied', 'You may not save section heading translations for this course.', array( 'status' => 403 ) );
			}
		}
		$language = $this->writable_language( $course, $language, $allowed_languages );
		if ( is_wp_error( $language ) ) return $language;

		$existing = $this->translation_rows( $course_id, $language );
		if ( is_wp_error( $existing ) ) return $existing;
		$entries = $this->validate_translation_request( $course_id, $params, null, $existing );
		if ( is_wp_error( $entries ) ) return $entries;
		if ( $this->needs_target( $entries, $existing ) ) {
			$check = ( new IARF_LMS_Page_Translation_Service() )->validate_target_language( $course, $language, true, 'structure_translation_source_language' );
			if ( is_wp_error( $check ) ) return $check;
		}
		$revision = $this->assert_revision( $course_id, $params, false );
		if ( is_wp_error( $revision ) ) return $revision;
		$plan = $this->plan_translations( $existing, $entries );

		if ( ! empty( $params['dry_run'] ) ) {
			return $this->translation_response( $course, $language, (int) $revision, true );
		}
		if ( ! $plan['changes'] ) {
			return $this->translation_response( $course, $language, (int) $revision, false );
		}

		$result = $this->in_transaction(
			'mutate_section_translation',
			$course_id,
			$params,
			function () use ( $course_id, $language, $params, $actor_id ) {
				$state = $this->course_state( $course_id, true );
				if ( is_wp_error( $state ) ) return $state;
				// Sections may have moved under us; re-validate against the locked rows.
				$existing = $this->translation_rows( $course_id, $language, true );
				if ( is_wp_error( $existing ) ) return $existing;
				$entries = $this->validate_translation_request( $course_id, $params, $state, $existing );
				if ( is_wp_error( $entries ) ) return $entries;
				$applied = $this->apply_translations( $course_id, $language, $existing, $entries, $actor_id );
				if ( is_wp_error( $applied ) ) return $applied;
				$completion = $this->recalculate_completion( $course_id, $language );
				if ( is_wp_error( $completion ) ) return $completion;
				return $applied;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		return $this->translation_response( $course, $language, (int) $result, false );
	}

	/* ------------------------------------------------------------------ */
	/* Publication                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * The section keys of the publication snapshot, absent when empty.
	 *
	 * @param object $database  Current publication database connection.
	 * @param int    $course_id Course ID.
	 * @param array  $syllabus  Snapshot syllabus rows.
	 * @return array|WP_Error Empty when sections are off or not migrated.
	 */
	public function snapshot_block( $database, $course_id, array $syllabus ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::sections_ready( $database ) ) {
			return array();
		}
		$failure = new WP_Error( 'publication_structure_read_failed', 'Course sections could not be read for publication.', array( 'status' => 503 ) );
		$units   = array();
		foreach ( $syllabus as $row ) {
			if ( 0 === (int) ( $row['parent_id'] ?? 0 ) ) $units[] = (int) $row['id'];
		}
		try {
			$sections = $database->get_results(
				$database->prepare( "SELECT id, title, description FROM {$database->prefix}iarf_lms_sections WHERE course_id = %d ORDER BY id ASC", (int) $course_id ),
				ARRAY_A
			);
			if ( ! is_array( $sections ) || '' !== (string) $database->last_error ) return $failure;
			$date_columns = IARF_LMS_Course_Structure_Schema::available_at_ready( $database ) ? ', available_at' : '';
			$settings = $database->get_results(
				$database->prepare( "SELECT syllabus_id, section_id, no_meeting{$date_columns} FROM {$database->prefix}iarf_lms_unit_settings WHERE course_id = %d ORDER BY syllabus_id ASC", (int) $course_id ),
				ARRAY_A
			);
			if ( ! is_array( $settings ) || '' !== (string) $database->last_error ) return $failure;
			$translations = $database->get_results(
				$database->prepare(
					"SELECT t.section_id, t.language_code, t.title, t.description FROM {$database->prefix}iarf_lms_section_translations t INNER JOIN {$database->prefix}iarf_lms_sections c ON c.id = t.section_id WHERE c.course_id = %d AND t.status = %s ORDER BY t.section_id ASC, t.language_code ASC",
					(int) $course_id,
					'ready'
				),
				ARRAY_A
			);
			if ( ! is_array( $translations ) || '' !== (string) $database->last_error ) return $failure;
		} catch ( Throwable $error ) {
			return $failure;
		}

		$state = $this->state_from_rows( $units, $sections, $settings );
		$resolved = self::resolve( $state );
		$available = $this->available_list( $state );
		if ( ! $resolved['filled'] && ! $resolved['no_meeting'] && ! $available ) return array();

		$by_section = array();
		foreach ( $translations as $row ) {
			$section_id = (int) ( $row['section_id'] ?? 0 );
			if ( $section_id < 1 || ! isset( $state['sections'][ $section_id ] ) ) continue;
			$code = IARF_LMS_Localization_Service::normalize_language( $row['language_code'] ?? '' );
			if ( ! $code || 'und' === $code ) return $failure;
			$by_section[ $section_id ][] = array(
				'language'    => $code,
				'title'       => (string) ( $row['title'] ?? '' ),
				'description' => (string) ( $row['description'] ?? '' ),
			);
		}

		$entries = array();
		foreach ( $resolved['filled'] as $section_id => $unit_ids ) {
			$row     = $state['sections'][ $section_id ];
			$entry   = array(
				'id'           => (int) $section_id,
				'title'        => (string) $row['title'],
				'description'  => (string) $row['description'],
				'unit_ids'     => $unit_ids,
				'translations' => array(),
			);
			if ( isset( $by_section[ (int) $section_id ] ) ) {
				$list = $by_section[ (int) $section_id ];
				usort( $list, static function ( $left, $right ) {
					return (string) $left['language'] <=> (string) $right['language'];
				} );
				$entry['translations'] = $list;
			}
			$entries[] = $entry;
		}
		$block = array();
		if ( $entries ) $block['sections'] = $entries;
		if ( $resolved['no_meeting'] ) $block['no_meeting'] = $resolved['no_meeting'];
		if ( $available ) $block['available_at'] = $available;
		return $block;
	}

	/* ------------------------------------------------------------------ */
	/* Membership                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * The resolved section of every unit after a save, by rule 1 of the plan.
	 *
	 * A unit named in a section sets the current section; every other unit
	 * inherits it, so units before the first heading resolve to none. A stored
	 * intent is always this resolved membership, never just the named units.
	 *
	 * @param int[]                 $units Unit IDs in outline order.
	 * @param array<int,int|null>   $named Unit ID => section ID (0 for a section not created yet).
	 * @return array<int,int|null>
	 */
	private static function resolve_owner( array $units, array $named ) {
		$resolved = array();
		$current  = null;
		foreach ( $units as $unit_id ) {
			if ( array_key_exists( $unit_id, $named ) ) $current = $named[ $unit_id ];
			$resolved[ $unit_id ] = $current;
		}
		return $resolved;
	}

	/**
	 * Resolve membership, a section's split state and the no-meeting set.
	 *
	 * @param array $state Course state from course_state() or state_from_rows().
	 * @return array{filled:array<int,int[]>,empty:int[],no_meeting:int[]}
	 */
	private static function resolve( array $state ) {
		$section_of = array();
		$current    = null;
		$no_meeting = array();
		foreach ( $state['units'] as $unit_id ) {
			$row = $state['settings'][ $unit_id ] ?? null;
			if ( null !== $row && null !== $row['section_id'] && isset( $state['sections'][ (int) $row['section_id'] ] ) ) {
				$current = (int) $row['section_id'];
			}
			$section_of[ $unit_id ] = $current;
			if ( null !== $row && ! empty( $row['no_meeting'] ) ) $no_meeting[] = $unit_id;
		}
		$grouped = array();
		$empty   = array();
		foreach ( array_keys( $state['sections'] ) as $section_id ) {
			$grouped[ (int) $section_id ] = array();
		}
		foreach ( $state['units'] as $unit_id ) {
			$section_id = $section_of[ $unit_id ];
			if ( null !== $section_id ) $grouped[ $section_id ][] = $unit_id;
		}
		$filled = array();
		foreach ( $grouped as $section_id => $unit_ids ) {
			if ( $unit_ids ) $filled[ (int) $section_id ] = $unit_ids;
			else $empty[] = (int) $section_id;
		}
		// Sections in the order of their first unit; empty ones by id.
		$first = array();
		foreach ( $filled as $section_id => $unit_ids ) {
			$first[ (int) $section_id ] = (int) ( $state['positions'][ $unit_ids[0] ] ?? PHP_INT_MAX );
		}
		uksort(
			$filled,
			static function ( $left, $right ) use ( $first ) {
				return $first[ (int) $left ] <=> $first[ (int) $right ];
			}
		);
		sort( $empty, SORT_NUMERIC );
		return array(
			'filled'     => $filled,
			'empty'      => $empty,
			'no_meeting' => $no_meeting,
		);
	}

	/**
	 * Whether a section's resolved units are one contiguous run of the outline.
	 *
	 * @param int[]          $unit_ids  Section units in unit order.
	 * @param array<int,int> $positions Unit ID => position.
	 * @return bool
	 */
	private static function is_split( array $unit_ids, array $positions ) {
		if ( count( $unit_ids ) < 2 ) return false;
		$indexes = array();
		foreach ( $unit_ids as $unit_id ) {
			if ( ! isset( $positions[ $unit_id ] ) ) return true;
			$indexes[] = (int) $positions[ $unit_id ];
		}
		sort( $indexes, SORT_NUMERIC );
		$first = $indexes[0];
		foreach ( $indexes as $offset => $index ) {
			if ( $index !== $first + $offset ) return true;
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Validation                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Normalise and validate one structure save against the current outline.
	 *
	 * @param int        $course_id Course ID.
	 * @param array      $params    Request.
	 * @param array|null $state     Already-read course state.
	 * @return array|WP_Error
	 */
	private function validate_structure_request( $course_id, array $params, $state = null ) {
		// Release dates need the version 4 column; without it any given list
		// is refused before anything else is validated, exactly as a course
		// write of a non-default units_open is.
		if ( array_key_exists( 'available_at', $params ) && ! IARF_LMS_Course_Structure_Schema::available_at_ready() ) {
			return IARF_LMS_Unit_Progression::schema_unavailable_error();
		}
		if ( null === $state ) {
			$state = $this->course_state( $course_id );
			if ( is_wp_error( $state ) ) return $state;
		}
		$submitted = $params['sections'] ?? null;
		if ( ! is_array( $submitted ) || ! array_is_list( $submitted ) ) {
			return new WP_Error( 'structure_sections_required', 'sections must be the complete list of the course sections; send [] to remove them all.', array( 'status' => 422 ) );
		}
		if ( count( $submitted ) > self::MAX_SECTIONS ) {
			return new WP_Error( 'structure_too_many_sections', 'A course may have at most ' . self::MAX_SECTIONS . ' sections.', array( 'status' => 422, 'max_sections' => self::MAX_SECTIONS ) );
		}

		$sections  = array();
		$known_ids = array();
		$seen      = array();
		foreach ( $submitted as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				return new WP_Error( 'structure_sections_required', 'Each section must be an object.', array( 'status' => 422, 'index' => $index ) );
			}
			$id    = array_key_exists( 'id', $entry ) && null !== $entry['id'] ? absint( $entry['id'] ) : 0;
			if ( $id > 0 ) {
				if ( ! isset( $state['sections'][ $id ] ) ) {
					return new WP_Error( 'structure_section_unknown', 'That section does not belong to this course.', array( 'status' => 422, 'id' => $id, 'index' => $index ) );
				}
				if ( isset( $known_ids[ $id ] ) ) {
					return new WP_Error( 'structure_section_unknown', 'That section is listed twice.', array( 'status' => 422, 'id' => $id, 'index' => $index ) );
				}
				$known_ids[ $id ] = true;
			}
			$title = $this->plain_text( $entry['title'] ?? null );
			if ( '' === $title ) {
				return new WP_Error( 'structure_title_required', 'A section needs a plain title.', array( 'status' => 422, 'index' => $index, 'max_length' => self::TITLE_MAX ) );
			}
			$title_length = $this->length( $title );
			if ( $title_length > self::TITLE_MAX ) {
				return new WP_Error( 'structure_field_too_long', 'The section title is longer than ' . self::TITLE_MAX . ' characters.', array( 'status' => 422, 'field' => 'title', 'index' => $index, 'max_length' => self::TITLE_MAX ) );
			}
			$description = $this->plain_text( $entry['description'] ?? null );
			if ( $this->length( $description ) > self::DESCRIPTION_MAX ) {
				return new WP_Error( 'structure_field_too_long', 'The section description is longer than ' . self::DESCRIPTION_MAX . ' characters.', array( 'status' => 422, 'field' => 'description', 'index' => $index, 'max_length' => self::DESCRIPTION_MAX ) );
			}
			$unit_ids = $entry['unit_ids'] ?? array();
			if ( ! is_array( $unit_ids ) || ! array_is_list( $unit_ids ) ) {
				return new WP_Error( 'structure_unit_unknown', 'unit_ids must be a list of unit IDs.', array( 'status' => 422, 'index' => $index ) );
			}
			$units = array();
			foreach ( $unit_ids as $unit_id ) {
				$unit_id = is_int( $unit_id ) || ( is_string( $unit_id ) && ctype_digit( $unit_id ) ) ? (int) $unit_id : 0;
				if ( ! isset( $state['positions'][ $unit_id ] ) ) {
					return new WP_Error( 'structure_unit_unknown', 'That unit is not a top-level unit of this course.', array( 'status' => 422, 'unit_id' => $unit_id, 'index' => $index ) );
				}
				if ( isset( $seen[ $unit_id ] ) ) {
					return new WP_Error( 'structure_unit_repeated', 'A unit belongs to one section, once.', array( 'status' => 422, 'unit_id' => $unit_id, 'index' => $index ) );
				}
				$seen[ $unit_id ] = true;
				$units[]          = $unit_id;
			}
			$sections[] = array(
				'id'          => $id,
				'title'       => $title,
				'description' => $description,
				'unit_ids'    => $units,
			);
		}

		$available_at = null;
		if ( array_key_exists( 'available_at', $params ) ) {
			$submitted = $params['available_at'];
			if ( ! is_array( $submitted ) || ! array_is_list( $submitted ) ) {
				return new WP_Error( 'structure_available_at_invalid', 'available_at must be a list of {syllabus_id, at} entries.', array( 'status' => 422, 'field' => 'available_at' ) );
			}
			$available_at = array();
			foreach ( $submitted as $index => $entry ) {
				if ( ! is_array( $entry ) ) {
					return new WP_Error( 'structure_available_at_invalid', 'Each available_at entry must be an object.', array( 'status' => 422, 'field' => 'available_at', 'index' => $index ) );
				}
				$unit_id = isset( $entry['syllabus_id'] ) && ( is_int( $entry['syllabus_id'] ) || ( is_string( $entry['syllabus_id'] ) && ctype_digit( $entry['syllabus_id'] ) ) ) ? (int) $entry['syllabus_id'] : 0;
				if ( ! isset( $state['positions'][ $unit_id ] ) ) {
					return new WP_Error( 'structure_unit_unknown', 'That unit is not a top-level unit of this course.', array( 'status' => 422, 'unit_id' => $unit_id, 'field' => 'available_at', 'index' => $index ) );
				}
				if ( array_key_exists( $unit_id, $available_at ) ) {
					return new WP_Error( 'structure_available_at_repeated', 'A unit has one release date; list it once.', array( 'status' => 422, 'unit_id' => $unit_id, 'field' => 'available_at', 'index' => $index ) );
				}
				$at = array_key_exists( 'at', $entry ) ? $entry['at'] : null;
				if ( null === $at ) {
					$available_at[ $unit_id ] = null;
					continue;
				}
				$opens = is_string( $at ) ? IARF_LMS_Unit_Progression::parse_timestamp( $at ) : null;
				if ( null === $opens ) {
					return new WP_Error( 'structure_available_at_invalid', 'at must be an ISO-8601 UTC instant or null.', array( 'status' => 422, 'unit_id' => $unit_id, 'field' => 'available_at', 'index' => $index ) );
				}
				$available_at[ $unit_id ] = gmdate( 'Y-m-d H:i:s', $opens );
			}
		}

		$no_meeting = null;
		if ( array_key_exists( 'no_meeting', $params ) ) {
			$submitted = $params['no_meeting'];
			if ( ! is_array( $submitted ) || ! array_is_list( $submitted ) ) {
				return new WP_Error( 'structure_unit_unknown', 'no_meeting must be a list of unit IDs.', array( 'status' => 422 ) );
			}
			$no_meeting = array();
			foreach ( $submitted as $unit_id ) {
				$unit_id = is_int( $unit_id ) || ( is_string( $unit_id ) && ctype_digit( $unit_id ) ) ? (int) $unit_id : 0;
				if ( ! isset( $state['positions'][ $unit_id ] ) ) {
					return new WP_Error( 'structure_unit_unknown', 'That unit is not a top-level unit of this course.', array( 'status' => 422, 'unit_id' => $unit_id, 'field' => 'no_meeting' ) );
				}
				if ( ! in_array( $unit_id, $no_meeting, true ) ) $no_meeting[] = $unit_id;
			}
		}

		return array(
			'sections'     => $sections,
			'no_meeting'   => $no_meeting,
			'available_at' => $available_at,
		);
	}

	/**
	 * Validate one heading-translation save.
	 *
	 * @param int        $course_id Course ID.
	 * @param array      $params    Request.
	 * @param array|null $state     Already-read course state.
	 * @param array      $existing  Existing rows of this language, section ID => row.
	 * @return array|WP_Error
	 */
	private function validate_translation_request( $course_id, array $params, $state = null, array $existing = array() ) {
		if ( null === $state ) {
			$state = $this->course_state( $course_id );
			if ( is_wp_error( $state ) ) return $state;
		}
		$submitted = $params['sections'] ?? null;
		if ( ! is_array( $submitted ) || ! array_is_list( $submitted ) ) {
			return new WP_Error( 'structure_sections_required', 'sections must be the list of sections to translate.', array( 'status' => 422 ) );
		}
		if ( count( $submitted ) > self::MAX_SECTIONS ) {
			return new WP_Error( 'structure_too_many_sections', 'A course may have at most ' . self::MAX_SECTIONS . ' sections.', array( 'status' => 422, 'max_sections' => self::MAX_SECTIONS ) );
		}
		$entries = array();
		$seen    = array();
		foreach ( $submitted as $index => $entry ) {
			if ( ! is_array( $entry ) ) {
				return new WP_Error( 'structure_sections_required', 'Each entry must be an object.', array( 'status' => 422, 'index' => $index ) );
			}
			$id = absint( $entry['id'] ?? 0 );
			if ( $id < 1 || ! isset( $state['sections'][ $id ] ) ) {
				return new WP_Error( 'structure_section_unknown', 'That section does not belong to this course.', array( 'status' => 422, 'id' => $id, 'index' => $index ) );
			}
			if ( isset( $seen[ $id ] ) ) {
				return new WP_Error( 'structure_section_unknown', 'That section is listed twice.', array( 'status' => 422, 'id' => $id, 'index' => $index ) );
			}
			$seen[ $id ] = true;

			$keep   = ! array_key_exists( 'title', $entry );
			$delete = ! $keep && null === $entry['title'];
			if ( $keep && ! isset( $existing[ $id ] ) ) {
				return new WP_Error( 'structure_title_required', 'A new heading translation needs a plain title.', array( 'status' => 422, 'id' => $id, 'index' => $index, 'max_length' => self::TITLE_MAX ) );
			}
			$title  = null;
			if ( ! $delete && ! $keep ) {
				$title = $this->plain_text( $entry['title'] );
				if ( '' === $title ) {
					return new WP_Error( 'structure_title_required', 'A heading translation needs a plain title, or null to delete it.', array( 'status' => 422, 'id' => $id, 'index' => $index, 'max_length' => self::TITLE_MAX ) );
				}
				if ( $this->length( $title ) > self::TITLE_MAX ) {
					return new WP_Error( 'structure_field_too_long', 'The translated title is longer than ' . self::TITLE_MAX . ' characters.', array( 'status' => 422, 'field' => 'title', 'id' => $id, 'max_length' => self::TITLE_MAX ) );
				}
			}
			$description = null;
			if ( array_key_exists( 'description', $entry ) ) {
				$description = $this->plain_text( $entry['description'] );
				if ( $this->length( $description ) > self::DESCRIPTION_MAX ) {
					return new WP_Error( 'structure_field_too_long', 'The translated description is longer than ' . self::DESCRIPTION_MAX . ' characters.', array( 'status' => 422, 'field' => 'description', 'id' => $id, 'max_length' => self::DESCRIPTION_MAX ) );
				}
			}
			$status = null;
			if ( array_key_exists( 'status', $entry ) ) {
				$status = is_string( $entry['status'] ) ? strtolower( trim( $entry['status'] ) ) : '';
				if ( ! in_array( $status, self::STATUSES, true ) ) {
					return new WP_Error( 'structure_translation_status_invalid', 'status must be draft or ready.', array( 'status' => 400, 'id' => $id, 'allowed' => self::STATUSES ) );
				}
			}
			$entries[] = array(
				'id'          => $id,
				'delete'      => $delete,
				'keep_title'  => $keep,
				'title'       => $title,
				'description' => $description,
				'status'      => $status,
			);
		}
		return $entries;
	}

	/* ------------------------------------------------------------------ */
	/* Plans and writes                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Compare the request with the stored rows.
	 *
	 * @param array $state   Current state.
	 * @param array $request Validated request.
	 * @return array{changes:bool}
	 */
	private function plan( array $state, array $request ) {
		$changes = false;
		$kept    = array();
		foreach ( $request['sections'] as $section ) {
			if ( $section['id'] > 0 ) {
				$kept[ $section['id'] ] = true;
				$row                   = $state['sections'][ $section['id'] ];
				if ( (string) $row['title'] !== $section['title'] || (string) $row['description'] !== $section['description'] ) $changes = true;
			} else {
				$changes = true;
			}
		}
		if ( count( $kept ) !== count( $state['sections'] ) ) $changes = true;
		$desired = $this->desired_rows( $state, $request );
		foreach ( $state['units'] as $unit_id ) {
			$want = $desired[ $unit_id ];
			$have = $state['settings'][ $unit_id ] ?? null;
			$have_section = null === $have ? null : $have['section_id'];
			$have_mark    = null !== $have && ! empty( $have['no_meeting'] );
			$have_date    = null === $have ? null : ( $have['available_at'] ?? null );
			if ( $want['section_id'] !== $have_section || $want['no_meeting'] !== $have_mark || $want['available_at'] !== $have_date ) $changes = true;
		}
		foreach ( array_keys( $state['settings'] ) as $unit_id ) {
			if ( ! isset( $state['positions'][ $unit_id ] ) ) $changes = true;
		}
		return array( 'changes' => $changes );
	}

	/**
	 * The no-meeting set after the save: an absent list keeps today's marks.
	 *
	 * @param array $state   Current state.
	 * @param array $request Validated request.
	 * @return array<int,bool>
	 */
	private function desired_marks( array $state, array $request ) {
		$marks = array();
		if ( null === $request['no_meeting'] ) {
			foreach ( $state['settings'] as $unit_id => $row ) {
				if ( ! empty( $row['no_meeting'] ) ) $marks[ (int) $unit_id ] = true;
			}
			return $marks;
		}
		foreach ( $request['no_meeting'] as $unit_id ) $marks[ $unit_id ] = true;
		return $marks;
	}

	/**
	 * The stored intent of every top-level unit after the save.
	 *
	 * The intent is the resolved membership, so every unit that ends up in a
	 * section records it explicitly; only units before the first heading store
	 * nothing.
	 *
	 * @param array $state   Current state.
	 * @param array $request Validated request.
	 * @return array<int,array{section_id:int|null,no_meeting:bool,available_at:string|null}>
	 */
	private function desired_rows( array $state, array $request ) {
		$named = array();
		foreach ( $request['sections'] as $section ) {
			foreach ( $section['unit_ids'] as $unit_id ) $named[ $unit_id ] = (int) $section['id'];
		}
		$resolved = self::resolve_owner( $state['units'], $named );
		$marks    = $this->desired_marks( $state, $request );
		$dates    = $this->desired_dates( $state, $request );

		$rows = array();
		foreach ( $state['units'] as $unit_id ) {
			$rows[ $unit_id ] = array(
				'section_id'   => null === $resolved[ $unit_id ] ? null : (int) $resolved[ $unit_id ],
				'no_meeting'   => isset( $marks[ $unit_id ] ),
				'available_at' => $dates[ $unit_id ] ?? null,
			);
		}
		return $rows;
	}

	/**
	 * The release date after the save, per unit: an absent list keeps the
	 * stored dates, a given list is the whole truth (unlisted means none).
	 *
	 * @param array $state   Current state.
	 * @param array $request Validated request.
	 * @return array<int,string|null> Unit ID => stored UTC datetime or null.
	 */
	private function desired_dates( array $state, array $request ) {
		$dates = array();
		foreach ( $state['units'] as $unit_id ) {
			$dates[ $unit_id ] = $state['settings'][ $unit_id ]['available_at'] ?? null;
		}
		if ( null === $request['available_at'] ) return $dates;
		foreach ( $dates as $unit_id => $unused ) $dates[ $unit_id ] = null;
		foreach ( $request['available_at'] as $unit_id => $at ) $dates[ (int) $unit_id ] = $at;
		return $dates;
	}

	/**
	 * Units carrying a release date, in unit order, as RFC 3339 instants.
	 *
	 * @param array $state Course state (units, settings).
	 * @return array<int,array{syllabus_id:int,at:string}>
	 */
	private function available_list( array $state ) {
		$list = array();
		foreach ( $state['units'] as $unit_id ) {
			$at = $this->rfc3339( (string) ( $state['settings'][ $unit_id ]['available_at'] ?? '' ) );
			if ( null !== $at ) $list[] = array( 'syllabus_id' => (int) $unit_id, 'at' => $at );
		}
		return $list;
	}

	/**
	 * The working block a dry run reports, with placeholder IDs for new sections.
	 *
	 * @param array $state   Current state.
	 * @param array $request Validated request.
	 * @return array
	 */
	private function virtual_state( array $state, array $request ) {
		$sections = array();
		$ids      = array();
		foreach ( $request['sections'] as $index => $section ) {
			// A section that does not exist yet has no ID; a negative placeholder
			// keeps several new sections distinct inside the response.
			$id              = $section['id'] > 0 ? $section['id'] : -1 * ( $index + 1 );
			$ids[ $index ]   = $id;
			$sections[ $id ] = array(
				'id'          => $id,
				'title'       => $section['title'],
				'description' => $section['description'],
			);
		}
		$named = array();
		foreach ( $request['sections'] as $index => $section ) {
			foreach ( $section['unit_ids'] as $unit_id ) $named[ $unit_id ] = $ids[ $index ];
		}
		$resolved = self::resolve_owner( $state['units'], $named );
		$marks    = $this->desired_marks( $state, $request );
		$dates    = $this->desired_dates( $state, $request );
		$settings = array();
		foreach ( $state['units'] as $unit_id ) {
			if ( null === $resolved[ $unit_id ] && ! isset( $marks[ $unit_id ] ) && null === ( $dates[ $unit_id ] ?? null ) ) continue;
			$settings[ $unit_id ] = array(
				'section_id'   => $resolved[ $unit_id ],
				'no_meeting'   => isset( $marks[ $unit_id ] ) ? 1 : 0,
				'available_at' => $dates[ $unit_id ] ?? null,
			);
		}
		return array(
			'units'     => $state['units'],
			'positions' => $state['positions'],
			'sections'  => $sections,
			'settings'  => $settings,
		);
	}

	/**
	 * Apply one validated structure save inside the transaction.
	 *
	 * @param int   $course_id Course ID.
	 * @param array $state     Locked state.
	 * @param array $request   Validated request.
	 * @param int   $actor_id  Acting user.
	 * @return true|WP_Error
	 */
	private function apply_structure( $course_id, array $state, array $request, $actor_id ) {
		global $wpdb;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$kept = array();
		$ids  = array();
		foreach ( $request['sections'] as $index => $section ) {
			if ( $section['id'] > 0 ) {
				$kept[ $section['id'] ] = true;
				$ids[ $index ]          = $section['id'];
				$current                = $state['sections'][ $section['id'] ];
				if ( (string) $current['title'] === $section['title'] && (string) $current['description'] === $section['description'] ) continue;
				$wpdb->last_error = '';
				$ok               = $wpdb->update(
					$this->table( 'iarf_lms_sections' ),
					array( 'title' => $section['title'], 'description' => $section['description'], 'updated_at' => $now ),
					array( 'id' => $section['id'], 'course_id' => $course_id ),
					array( '%s', '%s', '%s' ),
					array( '%d', '%d' )
				);
				if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				continue;
			}
			$wpdb->last_error = '';
			$ok               = $wpdb->insert(
				$this->table( 'iarf_lms_sections' ),
				array(
					'course_id'   => $course_id,
					'title'       => $section['title'],
					'description' => $section['description'],
					'created_at'  => $now,
					'updated_at'  => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== $ok || ! empty( $wpdb->last_error ) || (int) $wpdb->insert_id < 1 ) return $this->write_failed();
			$ids[ $index ] = (int) $wpdb->insert_id;
		}
		unset( $actor_id );

		// A section left out is deleted with its heading translations; its units
		// then take the section of the unit before them.
		$removed = array();
		foreach ( array_keys( $state['sections'] ) as $section_id ) {
			if ( ! isset( $kept[ (int) $section_id ] ) ) $removed[] = (int) $section_id;
		}
		foreach ( $removed as $section_id ) {
			$wpdb->last_error = '';
			// A section's heading translations never outlive it.
			$deleted = $wpdb->delete( $this->table( 'iarf_lms_section_translations' ), array( 'section_id' => $section_id ), array( '%d' ) );
			if ( false === $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
			$wpdb->last_error = '';
			$deleted          = $wpdb->delete( $this->table( 'iarf_lms_sections' ), array( 'id' => $section_id, 'course_id' => $course_id ), array( '%d', '%d' ) );
			if ( 1 !== $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
		}

		$owner = array();
		foreach ( $request['sections'] as $index => $section ) {
			foreach ( $section['unit_ids'] as $unit_id ) $owner[ $unit_id ] = $ids[ $index ];
		}
		$resolved   = self::resolve_owner( $state['units'], $owner );
		$marks      = $this->desired_marks( $state, $request );
		$dates      = $this->desired_dates( $state, $request );
		$has_dates  = IARF_LMS_Course_Structure_Schema::available_at_ready();

		foreach ( $state['units'] as $unit_id ) {
			$section_id   = $resolved[ $unit_id ];
			$no_meeting   = isset( $marks[ $unit_id ] ) ? 1 : 0;
			$available_at = $dates[ $unit_id ] ?? null;
			$have         = $state['settings'][ $unit_id ] ?? null;
			if ( null === $have ) {
				if ( null === $section_id && 0 === $no_meeting && null === $available_at ) continue;
				$data = array(
					'syllabus_id' => $unit_id,
					'course_id'   => $course_id,
					'section_id'  => $section_id,
					'no_meeting'  => $no_meeting,
				);
				$formats = array( '%d', '%d', '%d', '%d' );
				if ( $has_dates ) {
					$data['available_at'] = $available_at;
					$formats[]            = '%s';
				}
				$wpdb->last_error = '';
				$ok               = $wpdb->insert( $this->table( 'iarf_lms_unit_settings' ), $data, $formats );
				if ( 1 !== $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				continue;
			}
			if ( null === $section_id && 0 === $no_meeting && null === $available_at ) {
				// A row that records nothing is deleted, not kept as a no-op.
				$wpdb->last_error = '';
				$deleted          = $wpdb->delete( $this->table( 'iarf_lms_unit_settings' ), array( 'syllabus_id' => $unit_id, 'course_id' => $course_id ), array( '%d', '%d' ) );
				if ( false === $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				continue;
			}
			if ( $have['section_id'] === $section_id && (bool) $have['no_meeting'] === (bool) $no_meeting && ( $have['available_at'] ?? null ) === $available_at ) continue;
			$data = array( 'section_id' => $section_id, 'no_meeting' => $no_meeting );
			$formats = array( '%d', '%d' );
			if ( $has_dates ) {
				$data['available_at'] = $available_at;
				$formats[]            = '%s';
			}
			$wpdb->last_error = '';
			$ok               = $wpdb->update(
				$this->table( 'iarf_lms_unit_settings' ),
				$data,
				array( 'syllabus_id' => $unit_id, 'course_id' => $course_id ),
				$formats,
				array( '%d', '%d' )
			);
			if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
		}

		// Settings rows of units that are gone, in this course. They were read
		// under the transaction, so the locked state is the complete list.
		foreach ( array_keys( $state['settings'] ) as $unit_id ) {
			if ( isset( $state['positions'][ (int) $unit_id ] ) ) continue;
			$wpdb->last_error = '';
			$deleted          = $wpdb->delete( $this->table( 'iarf_lms_unit_settings' ), array( 'syllabus_id' => (int) $unit_id, 'course_id' => $course_id ), array( '%d', '%d' ) );
			if ( false === $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
		}
		return true;
	}

	/**
	 * @param array<int,array<string,mixed>> $existing Existing rows, section ID => row.
	 * @param array                          $entries  Validated entries.
	 * @return array{changes:bool,rows:array}
	 */
	private function plan_translations( array $existing, array $entries ) {
		$rows    = $existing;
		$changes = false;
		foreach ( $entries as $entry ) {
			$id = $entry['id'];
			if ( $entry['delete'] ) {
				if ( isset( $rows[ $id ] ) ) {
					unset( $rows[ $id ] );
					$changes = true;
				}
				continue;
			}
			$current = $rows[ $id ] ?? null;
			$title   = $entry['keep_title'] ? ( null === $current ? '' : (string) $current['title'] ) : (string) $entry['title'];
			$description = null === $entry['description']
				? ( null === $current ? '' : (string) $current['description'] )
				: $entry['description'];
			$status = null === $entry['status']
				? ( null === $current ? 'draft' : (string) $current['status'] )
				: $entry['status'];
			if ( null === $current ) {
				$rows[ $id ] = array(
					'title'       => $title,
					'description' => $description,
					'status'      => $status,
					'updated_at'  => '',
				);
				$changes = true;
				continue;
			}
			if ( (string) $current['title'] === $title && (string) $current['description'] === $description && (string) $current['status'] === $status ) continue;
			$rows[ $id ]['title']       = $title;
			$rows[ $id ]['description'] = $description;
			$rows[ $id ]['status']      = $status;
			$changes                    = true;
		}
		return array( 'changes' => $changes, 'rows' => $rows );
	}

	/**
	 * Apply one validated translation save inside the transaction.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $language  Target language.
	 * @param array  $existing  Existing rows, section ID => row.
	 * @param array  $entries   Validated entries.
	 * @param int    $actor_id  Acting user.
	 * @return true|WP_Error
	 */
	private function apply_translations( $course_id, $language, array $existing, array $entries, $actor_id ) {
		global $wpdb;
		foreach ( $entries as $entry ) {
			$id = $entry['id'];
			if ( $entry['delete'] ) {
				if ( ! isset( $existing[ $id ] ) ) continue;
				$wpdb->last_error = '';
				$deleted          = $wpdb->delete( $this->table( 'iarf_lms_section_translations' ), array( 'section_id' => $id, 'language_code' => $language ), array( '%d', '%s' ) );
				if ( false === $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				continue;
			}
			$current     = $existing[ $id ] ?? null;
			$title       = $entry['keep_title'] ? ( null === $current ? '' : (string) $current['title'] ) : (string) $entry['title'];
			$description = null === $entry['description'] ? ( null === $current ? '' : (string) $current['description'] ) : $entry['description'];
			$status      = null === $entry['status'] ? ( null === $current ? 'draft' : (string) $current['status'] ) : $entry['status'];
			$now         = gmdate( 'Y-m-d H:i:s' );
			if ( null === $current ) {
				$wpdb->last_error = '';
				$ok               = $wpdb->insert(
					$this->table( 'iarf_lms_section_translations' ),
					array(
						'section_id'    => $id,
						'language_code' => $language,
						'title'         => $title,
						'description'   => $description,
						'status'        => $status,
						'updated_by'    => absint( $actor_id ),
						'updated_at'    => $now,
					),
					array( '%d', '%s', '%s', '%s', '%s', '%d', '%s' )
				);
				if ( 1 !== $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				continue;
			}
			$wpdb->last_error = '';
			$ok               = $wpdb->update(
				$this->table( 'iarf_lms_section_translations' ),
				array(
					'title'       => $title,
					'description' => $description,
					'status'      => $status,
					'updated_by'  => absint( $actor_id ),
					'updated_at'  => $now,
				),
				array( 'section_id' => $id, 'language_code' => $language ),
				array( '%s', '%s', '%s', '%d', '%s' ),
				array( '%d', '%s' )
			);
			if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
		}
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Response shaping                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array       $state    State to present.
	 * @param int         $revision Content revision.
	 * @param bool        $dry_run  Whether nothing was written.
	 * @param string|null $token    Structure token to report; the state's own by default.
	 * @return array
	 */
	private function write_response( array $state, $revision, $dry_run, $token = null ) {
		$resolved = self::resolve( $state );
		$sections = array();
		foreach ( $resolved['filled'] as $section_id => $unit_ids ) {
			$row        = $state['sections'][ $section_id ];
			$sections[] = array(
				// A section that has not been created yet has no ID in a dry run.
				'id'          => $section_id > 0 ? (int) $section_id : 0,
				'title'       => (string) $row['title'],
				'description' => (string) $row['description'],
				'unit_ids'    => $unit_ids,
				'split'       => self::is_split( $unit_ids, $state['positions'] ),
			);
		}
		$empty = array();
		foreach ( $resolved['empty'] as $section_id ) {
			$empty[] = array(
				'id'          => $section_id > 0 ? (int) $section_id : 0,
				'title'       => (string) $state['sections'][ $section_id ]['title'],
				'description' => (string) $state['sections'][ $section_id ]['description'],
			);
		}
		$checks = array();
		foreach ( $resolved['filled'] as $section_id => $unit_ids ) {
			if ( ! self::is_split( $unit_ids, $state['positions'] ) ) continue;
			$checks[] = array( 'code' => 'section_split', 'section_id' => $section_id > 0 ? (int) $section_id : 0 );
		}
		return array(
			'structure'        => array(
				'sections'       => $sections,
				'no_meeting'     => $resolved['no_meeting'],
				'empty_sections' => $empty,
				'available_at'   => $this->available_list( $state ),
			),
			'content_revision'   => (int) $revision,
			'checks'             => $checks,
			'dry_run'            => (bool) $dry_run,
			'structure_revision' => null !== $token ? $token : $this->state_revision( $state ),
		);
	}

	/**
	 * @param object $course   Course record.
	 * @param string $language Target language.
	 * @param int    $revision Content revision.
	 * @param bool   $dry_run  Whether nothing was written.
	 * @return array|WP_Error
	 */
	private function translation_response( $course, $language, $revision, $dry_run ) {
		$listed = $this->list_translations( (int) $course->id, $language, null );
		if ( is_wp_error( $listed ) ) return $listed;
		$listed['content_revision'] = (int) $revision;
		$listed['dry_run']          = (bool) $dry_run;
		return $listed;
	}

	/* ------------------------------------------------------------------ */
	/* State reads                                                         */
	/* ------------------------------------------------------------------ */

	/**
	 * Top-level units, sections and settings of one course.
	 *
	 * @param int  $course_id Course ID.
	 * @param bool $lock      Read under the caller's transaction lock.
	 * @return array{units:int[],positions:array<int,int>,sections:array<int,array>,settings:array<int,array>}|WP_Error
	 */
	private function course_state( $course_id, $lock = false ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql              = 'SELECT id FROM %i WHERE course_id = %d AND parent_id = 0 ORDER BY sort_order ASC, id ASC' . ( $lock ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $this->table( 'iarf_lms_syllabus' ), absint( $course_id ) ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return $this->read_failed();
		$units = array();
		foreach ( $rows as $row ) $units[] = (int) ( is_object( $row ) ? $row->id : $row['id'] );

		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current section rows.
		$section_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title, description FROM %i WHERE course_id = %d ORDER BY id ASC', $this->table( 'iarf_lms_sections' ), absint( $course_id ) ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $section_rows ) ) return $this->read_failed();

		$wpdb->last_error = '';
		$date_columns     = IARF_LMS_Course_Structure_Schema::available_at_ready() ? ', available_at' : '';
		$sql              = 'SELECT syllabus_id, section_id, no_meeting' . $date_columns . ' FROM %i WHERE course_id = %d ORDER BY syllabus_id ASC' . ( $lock ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$setting_rows = $wpdb->get_results( $wpdb->prepare( $sql, $this->table( 'iarf_lms_unit_settings' ), absint( $course_id ) ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $setting_rows ) ) return $this->read_failed();

		return $this->state_from_rows( $units, $section_rows, $setting_rows );
	}

	/**
	 * @param int[] $units        Top-level unit IDs in order.
	 * @param array $section_rows Section rows (object or array).
	 * @param array $setting_rows Settings rows (object or array).
	 * @return array{units:int[],positions:array<int,int>,sections:array<int,array>,settings:array<int,array>}
	 */
	private function state_from_rows( array $units, array $section_rows, array $setting_rows ) {
		$units     = array_values( array_map( 'intval', $units ) );
		$positions = array();
		foreach ( $units as $index => $unit_id ) $positions[ $unit_id ] = $index;
		$sections = array();
		foreach ( $section_rows as $row ) {
			$row = (array) $row;
			$sections[ (int) $row['id'] ] = array(
				'id'          => (int) $row['id'],
				'title'       => (string) ( $row['title'] ?? '' ),
				'description' => (string) ( $row['description'] ?? '' ),
			);
		}
		ksort( $sections, SORT_NUMERIC );
		$settings = array();
		foreach ( $setting_rows as $row ) {
			$row = (array) $row;
			$settings[ (int) $row['syllabus_id'] ] = array(
				'section_id'   => null === ( $row['section_id'] ?? null ) || '' === $row['section_id'] ? null : (int) $row['section_id'],
				'no_meeting'   => ! empty( $row['no_meeting'] ),
				'available_at' => isset( $row['available_at'] ) && '' !== (string) $row['available_at'] && '0000-00-00 00:00:00' !== (string) $row['available_at'] ? (string) $row['available_at'] : null,
			);
		}
		return array(
			'units'     => $units,
			'positions' => $positions,
			'sections'  => $sections,
			'settings'  => $settings,
		);
	}

	/**
	 * @param int    $course_id Course ID.
	 * @param string $language  Normalised target language.
	 * @param bool   $lock      FOR UPDATE.
	 * @return array<int,array>|WP_Error section ID => row.
	 */
	private function translation_rows( $course_id, $language, $lock = false ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql              = 'SELECT t.section_id, t.title, t.description, t.status, t.updated_at FROM %i t INNER JOIN %i c ON c.id = t.section_id WHERE c.course_id = %d AND t.language_code = %s ORDER BY t.section_id ASC' . ( $lock ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $this->table( 'iarf_lms_section_translations' ), $this->table( 'iarf_lms_sections' ), absint( $course_id ), (string) $language ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return $this->read_failed();
		$result = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			$result[ (int) $row['section_id'] ] = array(
				'title'       => (string) $row['title'],
				'description' => (string) $row['description'],
				'status'      => (string) $row['status'],
				'updated_at'  => (string) ( $row['updated_at'] ?? '' ),
			);
		}
		return $result;
	}

	/* ------------------------------------------------------------------ */
	/* Guards                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Gate, schema and course existence for a section write.
	 *
	 * @param int $course_id Course ID.
	 * @return object|WP_Error Course revision record.
	 */
	private function writable( $course_id ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) {
			return new WP_Error( 'course_structure_disabled', 'Course structure is not switched on for this course.', array( 'status' => 403 ) );
		}
		if ( ! IARF_LMS_Course_Structure_Schema::sections_ready() ) {
			return $this->unavailable();
		}
		return $this->course_record( $course_id );
	}

	/**
	 * Gate, section tables and course existence for a section read.
	 *
	 * @param int $course_id Course ID.
	 * @return object|WP_Error Course revision record.
	 */
	private function readable( $course_id ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) {
			return new WP_Error( 'course_structure_disabled', 'Course structure is not switched on for this course.', array( 'status' => 403 ) );
		}
		if ( ! IARF_LMS_Course_Structure_Schema::sections_ready() ) return $this->unavailable();
		return $this->course_record( $course_id );
	}

	/**
	 * @param int $course_id Course ID.
	 * @return object|WP_Error
	 */
	private function course_record( $course_id ) {
		$course = ( new IARF_LMS_Course_Revision_Store() )->get_record( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
		return $course;
	}

	/**
	 * @param int   $course_id Course ID.
	 * @param array $params    Request.
	 * @param bool  $lock      Lock the course row.
	 * @return int|WP_Error Current content revision.
	 */
	private function assert_revision( $course_id, array $params, $lock ) {
		$store = new IARF_LMS_Course_Revision_Store();
		$check = $store->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, $lock );
		if ( is_wp_error( $check ) ) return $check;
		return (int) $params['expected_revision'];
	}

	/**
	 * A language a heading read may name: a readable tag the caller may see.
	 *
	 * Listing follows the page translations' read rule and does not require the
	 * course to declare the language any more, so a language dropped from the
	 * course can still be inspected, demoted and deleted.
	 *
	 * @param string     $language          Raw tag.
	 * @param array|null $allowed_languages Languages the caller may use; null for an editor.
	 * @return string|WP_Error
	 */
	private function listed_language( $language, $allowed_languages ) {
		$normalised = IARF_LMS_Localization_Service::normalize_language( $language );
		if ( '' === (string) $normalised || 'und' === $normalised ) {
			return new WP_Error( 'invalid_content_language', 'Use an enabled BCP 47 target language.', array( 'status' => 400 ) );
		}
		return $this->assigned_language( (string) $normalised, $allowed_languages );
	}

	/**
	 * A language a heading write may name: readable, and never the source.
	 *
	 * The course must still declare it for a content edit, which the caller
	 * checks once it knows what the request changes.
	 *
	 * @param object     $course            Course record.
	 * @param string     $language          Raw tag.
	 * @param array|null $allowed_languages Languages the caller may use; null for an editor.
	 * @return string|WP_Error
	 */
	private function writable_language( $course, $language, $allowed_languages ) {
		$shared = new IARF_LMS_Page_Translation_Service();
		$valid  = $shared->validate_target_language( $course, $language, false, 'structure_translation_source_language' );
		if ( is_wp_error( $valid ) ) return $valid;
		return $this->assigned_language( $valid, $allowed_languages );
	}

	/**
	 * @param string     $language          Normalised tag.
	 * @param array|null $allowed_languages Languages the caller may use; null for an editor.
	 * @return string|WP_Error
	 */
	private function assigned_language( $language, $allowed_languages ) {
		if ( null === $allowed_languages ) return $language;
		$allowed = array();
		foreach ( (array) $allowed_languages as $candidate ) {
			$code = IARF_LMS_Localization_Service::normalize_language( $candidate );
			if ( '' !== (string) $code && 'und' !== $code ) $allowed[] = (string) $code;
		}
		if ( ! in_array( $language, $allowed, true ) ) {
			return new WP_Error( 'forbidden', 'You are not assigned to translate this course into that language.', array( 'status' => 403, 'language' => $language ) );
		}
		return $language;
	}

	/**
	 * Whether a heading save needs the course to still declare its language.
	 *
	 * Deleting a translation and changing only its status work on a language that
	 * was dropped from the course (as the page translations' delete and status
	 * routes do); creating one or changing its text needs the declaration.
	 *
	 * @param array $entries  Validated entries.
	 * @param array $existing Existing rows, section ID => row.
	 * @return bool
	 */
	private function needs_target( array $entries, array $existing ) {
		foreach ( $entries as $entry ) {
			if ( $entry['delete'] ) continue;
			$current = $existing[ $entry['id'] ] ?? null;
			if ( null === $current ) return true;
			if ( ! $entry['keep_title'] && $entry['title'] !== (string) $current['title'] ) return true;
			if ( null !== $entry['description'] && $entry['description'] !== (string) $current['description'] ) return true;
		}
		return false;
	}

	/**
	 * Keep the stored completion figure (which now counts section
	 * headings) current after a structure or heading-translation write,
	 * inside the same transaction.
	 *
	 * @param int         $course_id Course ID.
	 * @param string|null $language  Target language, or null for all targets.
	 * @return bool|WP_Error
	 */
	private function recalculate_completion( $course_id, $language = null ) {
		return IARF_LMS_Localization_Workflow::recalculate_completion_for_course( (int) $course_id, $language );
	}

	/**
	 * Run one write in its own transaction and advance the revision.
	 *
	 * @param string   $operation mutate_structure or mutate_section_translation.
	 * @param int      $course_id Course ID.
	 * @param array    $params    Request (expected_revision, supersede_candidate).
	 * @param callable $write     Returns true or WP_Error; runs under the course lock.
	 * @return int|WP_Error New content revision.
	 */
	private function in_transaction( $operation, $course_id, array $params, callable $write ) {
		global $wpdb;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( $operation );
		if ( is_wp_error( $started ) ) return $started;
		try {
			$check = $this->assert_revision( $course_id, $params, true );
			if ( is_wp_error( $check ) ) return $this->rollback_error( $transaction, $check );
			if ( empty( $params['supersede_candidate'] ) ) {
				$candidate = $this->active_candidate( $course_id );
				if ( is_wp_error( $candidate ) ) return $this->rollback_error( $transaction, $candidate );
				if ( null !== $candidate ) {
					return $this->rollback_error(
						$transaction,
						new WP_Error(
							'publication_candidate_active',
							'A publication of this course is in progress. Saving now cancels it; send supersede_candidate: true to save anyway.',
							array(
								'status'      => 409,
								'since'       => $candidate['since'],
								'revision_id' => $candidate['id'],
							)
						)
					);
				}
			}
			$written = $write();
			if ( is_wp_error( $written ) ) return $this->rollback_error( $transaction, $written );
			$revision = ( new IARF_LMS_Course_Revision_Store() )->advance_course_revision( $course_id, 'dirty' );
			if ( is_wp_error( $revision ) ) return $this->rollback_error( $transaction, $revision );
		} catch ( Throwable $error ) {
			return $this->rollback_error( $transaction, $this->write_failed() );
		}
		if ( ! $transaction->commit() ) {
			return $this->rollback_error( $transaction, $this->commit_failed() );
		}
		do_action( 'iarf_lms_course_revision_advanced', (int) $course_id, (int) $revision );
		return (int) $revision;
	}

	/**
	 * @param IARF_LMS_Course_Lifecycle_Transaction $transaction Transaction.
	 * @param WP_Error                              $error       Original error.
	 * @return WP_Error
	 */
	private function rollback_error( IARF_LMS_Course_Lifecycle_Transaction $transaction, WP_Error $error ) {
		try {
			$rolled_back = $transaction->rollback();
		} catch ( Throwable $rollback_error ) {
			$rolled_back = false;
		}
		if ( $rolled_back ) return $error;
		$data = $error->get_error_data();
		if ( ! is_array( $data ) ) $data = array( 'original_data' => $data );
		$data['rollback_failed']         = true;
		$data['retryable']               = false;
		$data['reconciliation_required'] = true;
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	/**
	 * The course's active publication candidate (the withdrawal service's test).
	 *
	 * @param int $course_id Course ID.
	 * @return array{id:int,since:string|null}|null|WP_Error
	 */
	private function active_candidate( $course_id ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read under the course lock.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, created_at FROM %i WHERE course_id = %d AND revision_state = %s ORDER BY id DESC LIMIT 1', $this->table( 'iarf_lms_course_revisions' ), $course_id, 'candidate' ) );
		if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
		if ( ! $row ) return null;
		return array(
			'id'    => (int) $row->id,
			'since' => $this->rfc3339( (string) $row->created_at ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Small helpers                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Plain text: tags stripped and the ends trimmed, inner spacing untouched.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	private function plain_text( $value ) {
		if ( null === $value || ! is_string( $value ) ) return '';
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : strip_tags( $value );
		return trim( (string) $text );
	}

	/**
	 * @param string $value Text.
	 * @return int
	 */
	private function length( $value ) {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}

	/**
	 * @param string $datetime MySQL UTC datetime.
	 * @return string|null
	 */
	private function rfc3339( $datetime ) {
		if ( '' === $datetime || '0000-00-00 00:00:00' === $datetime ) return null;
		try {
			return ( new DateTimeImmutable( $datetime, new DateTimeZone( 'UTC' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		} catch ( Exception $error ) {
			return null;
		}
	}

	/**
	 * @param string $suffix Table suffix.
	 * @return string
	 */
	private function table( $suffix ) {
		global $wpdb;
		return $wpdb->prefix . $suffix;
	}

	/** @return WP_Error */
	private function unavailable() {
		return new WP_Error( 'course_structure_schema_unavailable', 'Course sections are unavailable until the course-structure migration has been applied at schema version 3.', array( 'status' => 503 ) );
	}

	/** @return WP_Error */
	private function read_failed() {
		return new WP_Error( 'structure_read_failed', 'Course sections could not be read.', array( 'status' => 503 ) );
	}

	/** @return WP_Error */
	private function write_failed() {
		return new WP_Error( 'structure_write_failed', 'Could not save the course sections.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) );
	}

	/** @return WP_Error */
	private function commit_failed() {
		return new WP_Error( 'structure_commit_failed', 'Could not commit the course sections.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) );
	}
}
