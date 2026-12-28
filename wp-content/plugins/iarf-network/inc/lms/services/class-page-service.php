<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-structure-schema.php';
require_once __DIR__ . '/class-course-structure-gate.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-course-revision-store.php';
require_once __DIR__ . '/class-page-normalizer.php';
require_once __DIR__ . '/class-page-figures.php';
require_once __DIR__ . '/class-section-service.php';
require_once __DIR__ . '/class-unit-progression.php';

/**
 * Course texts ("pages"): working copies in `iarf_lms_pages`, published bodies
 * in `iarf_lms_page_versions` named by the published snapshot's `structure.pages`.
 *
 * Writes are revision-guarded draft writes in their own `mutate_page`
 * transaction. They fire `iarf_lms_course_revision_advanced` only after a known
 * commit, have no calendar, Zoom, mail or notification side effects, and never
 * cancel an active publication unless the request says `supersede_candidate`.
 * A text whose unit is gone is kept as "detached" and never swept.
 */
final class IARF_LMS_Page_Service {
	const TITLE_MAX = 200;

	/* ------------------------------------------------------------------ */
	/* Writes                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Create a text at the end of one unit.
	 *
	 * @param int   $course_id   Course ID.
	 * @param int   $syllabus_id Top-level syllabus row.
	 * @param array $params      title, body?, expected_revision, dry_run?, supersede_candidate?
	 * @param int   $actor_id    Acting user.
	 * @return array|WP_Error Page with write fields.
	 */
	public function create_page( $course_id, $syllabus_id, array $params, $actor_id ) {
		$course_id   = absint( $course_id );
		$syllabus_id = absint( $syllabus_id );
		$ready       = $this->writable( $course_id );
		if ( is_wp_error( $ready ) ) return $ready;
		$course = $ready;

		$title = $this->validate_title( $params['title'] ?? null, true );
		if ( is_wp_error( $title ) ) return $title;
		$unit = $this->assert_unit( $course_id, $syllabus_id );
		if ( is_wp_error( $unit ) ) return $unit;
		$body = array_key_exists( 'body', $params ) && null !== $params['body'] ? $params['body'] : '';
		if ( ! is_string( $body ) ) return $this->invalid_body();
		$normalised = IARF_LMS_Page_Normalizer::normalise( $body, $this->check_context( $course, $syllabus_id ) );
		if ( is_wp_error( $normalised ) ) return $normalised;
		$known = IARF_LMS_Page_Figures::assert_known( $course_id, $normalised['body'] );
		if ( is_wp_error( $known ) ) return $known;

		$revision = $this->assert_revision( $course_id, $params, false );
		if ( is_wp_error( $revision ) ) return $revision;

		if ( ! empty( $params['dry_run'] ) ) {
			$sort = $this->next_sort_order( $course_id, $syllabus_id, false );
			if ( is_wp_error( $sort ) ) return $sort;
			$row = $this->virtual_row( 0, $course_id, $syllabus_id, $title, $sort, $normalised, $actor_id );
			return $this->write_response( $row, $course, (int) $revision, $normalised, true );
		}

		$inserted = 0;
		$result   = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $syllabus_id, $title, $normalised, $actor_id, &$inserted ) {
				global $wpdb;
				$unit = $this->assert_unit( $course_id, $syllabus_id, true );
				if ( is_wp_error( $unit ) ) return $unit;
				$sort = $this->next_sort_order( $course_id, $syllabus_id, true );
				if ( is_wp_error( $sort ) ) return $sort;
				$now              = gmdate( 'Y-m-d H:i:s' );
				$wpdb->last_error = '';
				$ok               = $wpdb->insert(
					$this->table( 'iarf_lms_pages' ),
					array(
						'course_id'   => $course_id,
						'syllabus_id' => $syllabus_id,
						'title'       => $title,
						'sort_order'  => $sort,
						'body'        => $normalised['body'],
						'body_hash'   => $normalised['body_hash'],
						'word_count'  => $normalised['word_count'],
						'outline'     => $this->encode_outline( $normalised['outline'] ),
						'updated_by'  => absint( $actor_id ),
						'created_at'  => $now,
						'updated_at'  => $now,
					),
					array( '%d', '%d', '%s', '%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s' )
				);
				if ( 1 !== $ok || ! empty( $wpdb->last_error ) || (int) $wpdb->insert_id < 1 ) {
					return $this->write_failed();
				}
				$inserted = (int) $wpdb->insert_id;
				$completion = $this->recalculate_completion( $course_id );
				if ( is_wp_error( $completion ) ) return $completion;
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		$row = $this->page_row( $course_id, $inserted );
		if ( ! $row ) return $this->write_failed();
		return $this->write_response( $row, $course, $result, $normalised, false );
	}

	/**
	 * Save a text: title, body and/or unit.
	 *
	 * @param int   $course_id Course ID.
	 * @param int   $page_id   Page ID.
	 * @param array $params    title?, body?, syllabus_id?, expected_revision, expected_body_hash?, dry_run?, supersede_candidate?
	 * @param int   $actor_id  Acting user.
	 * @return array|WP_Error
	 */
	public function save_page( $course_id, $page_id, array $params, $actor_id ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$ready     = $this->writable( $course_id );
		if ( is_wp_error( $ready ) ) return $ready;
		$course = $ready;

		$current = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $current ) ) return $current;
		if ( ! $current ) return $this->not_found();

		$title = array_key_exists( 'title', $params ) && null !== $params['title'] ? $this->validate_title( $params['title'], true ) : null;
		if ( is_wp_error( $title ) ) return $title;
		$target_unit = array_key_exists( 'syllabus_id', $params ) && null !== $params['syllabus_id'] ? absint( $params['syllabus_id'] ) : null;
		if ( null !== $target_unit && $target_unit !== (int) $current->syllabus_id ) {
			$unit = $this->assert_unit( $course_id, $target_unit );
			if ( is_wp_error( $unit ) ) return $unit;
		} else {
			$target_unit = null;
		}
		$sends_body = array_key_exists( 'body', $params ) && null !== $params['body'];
		$normalised = null;
		if ( $sends_body ) {
			if ( ! is_string( $params['body'] ) ) return $this->invalid_body();
			$normalised = IARF_LMS_Page_Normalizer::normalise( $params['body'], $this->check_context( $course, null !== $target_unit ? $target_unit : (int) $current->syllabus_id ) );
			if ( is_wp_error( $normalised ) ) return $normalised;
			$known = IARF_LMS_Page_Figures::assert_known( $course_id, $normalised['body'] );
			if ( is_wp_error( $known ) ) return $known;
		}

		$revision = $this->assert_revision( $course_id, $params, false );
		if ( is_wp_error( $revision ) ) return $revision;
		if ( $sends_body ) {
			$hash_check = $this->assert_body_hash( $current, $params );
			if ( is_wp_error( $hash_check ) ) return $hash_check;
		}

		$changes = array();
		if ( null !== $title && $title !== (string) $current->title ) $changes['title'] = $title;
		if ( null !== $normalised && $normalised['body_hash'] !== (string) $current->body_hash ) {
			$changes['body']       = $normalised['body'];
			$changes['body_hash']  = $normalised['body_hash'];
			$changes['word_count'] = $normalised['word_count'];
			$changes['outline']    = $this->encode_outline( $normalised['outline'] );
		}
		if ( null !== $target_unit ) $changes['syllabus_id'] = $target_unit;

		if ( ! empty( $params['dry_run'] ) || ! $changes ) {
			$row = clone $current;
			foreach ( $changes as $field => $value ) $row->{$field} = $value;
			if ( null !== $target_unit ) {
				$sort = $this->next_sort_order( $course_id, $target_unit, false );
				if ( is_wp_error( $sort ) ) return $sort;
				$row->sort_order = $sort;
			}
			return $this->write_response( $row, $course, (int) $revision, $normalised, ! empty( $params['dry_run'] ) );
		}

		$result = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $page_id, $params, $sends_body, $target_unit, $changes, $actor_id ) {
				global $wpdb;
				$locked = $this->page_row( $course_id, $page_id, true );
				if ( is_wp_error( $locked ) ) return $locked;
				if ( ! $locked ) return $this->not_found();
				if ( $sends_body ) {
					$hash_check = $this->assert_body_hash( $locked, $params );
					if ( is_wp_error( $hash_check ) ) return $hash_check;
				}
				if ( null !== $target_unit ) {
					$unit = $this->assert_unit( $course_id, $target_unit, true );
					if ( is_wp_error( $unit ) ) return $unit;
					$sort = $this->next_sort_order( $course_id, $target_unit, true );
					if ( is_wp_error( $sort ) ) return $sort;
					$changes['sort_order'] = $sort;
				}
				$changes['updated_by'] = absint( $actor_id );
				$changes['updated_at'] = gmdate( 'Y-m-d H:i:s' );
				$wpdb->last_error      = '';
				$ok                    = $wpdb->update( $this->table( 'iarf_lms_pages' ), $changes, array( 'id' => $page_id, 'course_id' => $course_id ) );
				if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				$completion = $this->recalculate_completion( $course_id );
				if ( is_wp_error( $completion ) ) return $completion;
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		$row = $this->page_row( $course_id, $page_id );
		if ( ! $row || is_wp_error( $row ) ) return $this->write_failed();
		return $this->write_response( $row, $course, $result, $normalised, false );
	}

	/**
	 * Delete one working text. Published versions stay; the snapshot keeps serving it.
	 *
	 * @param int   $course_id Course ID.
	 * @param int   $page_id   Page ID.
	 * @param array $params    expected_revision, dry_run?, supersede_candidate?
	 * @param int   $actor_id  Acting user.
	 * @return array|WP_Error { deleted, id, content_revision } or, on dry_run, { deleted: false, dry_run: true, id, content_revision }
	 */
	public function delete_page( $course_id, $page_id, array $params, $actor_id ) {
		unset( $actor_id );
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$ready     = $this->writable( $course_id );
		if ( is_wp_error( $ready ) ) return $ready;
		$current = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $current ) ) return $current;
		if ( ! $current ) return $this->not_found();
		$revision = $this->assert_revision( $course_id, $params, false );
		if ( is_wp_error( $revision ) ) return $revision;

		if ( ! empty( $params['dry_run'] ) ) {
			return array(
				'deleted'          => false,
				'dry_run'          => true,
				'id'               => $page_id,
				'content_revision' => (int) $revision,
			);
		}

		$result = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $page_id ) {
				global $wpdb;
				$locked = $this->page_row( $course_id, $page_id, true );
				if ( is_wp_error( $locked ) ) return $locked;
				if ( ! $locked ) return $this->not_found();
				// A translation belongs to its text and never outlives it. On a
				// version-1 site the table is absent and stays untouched.
				if ( IARF_LMS_Course_Structure_Schema::translations_ready() ) {
					$wpdb->last_error = '';
					$translations_deleted = $wpdb->delete( $this->table( 'iarf_lms_page_translations' ), array( 'page_id' => $page_id ), array( '%d' ) );
					if ( false === $translations_deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				}
				$wpdb->last_error = '';
				$deleted          = $wpdb->delete( $this->table( 'iarf_lms_pages' ), array( 'id' => $page_id, 'course_id' => $course_id ), array( '%d', '%d' ) );
				if ( 1 !== $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				$completion = $this->recalculate_completion( $course_id );
				if ( is_wp_error( $completion ) ) return $completion;
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		return array(
			'deleted'          => true,
			'id'               => $page_id,
			'content_revision' => $result,
		);
	}

	/**
	 * Set the order of every text of one unit.
	 *
	 * @param int   $course_id   Course ID.
	 * @param int   $syllabus_id Unit.
	 * @param array $params      page_ids, expected_revision, dry_run?, supersede_candidate?
	 * @param int   $actor_id    Acting user.
	 * @return array|WP_Error { syllabus_id, pages, content_revision }
	 */
	public function reorder_pages( $course_id, $syllabus_id, array $params, $actor_id ) {
		unset( $actor_id );
		$course_id   = absint( $course_id );
		$syllabus_id = absint( $syllabus_id );
		$ready       = $this->writable( $course_id );
		if ( is_wp_error( $ready ) ) return $ready;
		$course = $ready;
		$unit   = $this->assert_unit( $course_id, $syllabus_id );
		if ( is_wp_error( $unit ) ) return $unit;
		$order = $this->validate_order( $course_id, $syllabus_id, $params['page_ids'] ?? null, false );
		if ( is_wp_error( $order ) ) return $order;
		$revision = $this->assert_revision( $course_id, $params, false );
		if ( is_wp_error( $revision ) ) return $revision;

		$unchanged = true;
		foreach ( $order as $index => $row ) {
			if ( (int) $row->sort_order !== $index ) {
				$unchanged = false;
				break;
			}
		}
		if ( ! empty( $params['dry_run'] ) || $unchanged ) {
			return array(
				'syllabus_id'      => $syllabus_id,
				'pages'            => $this->unit_entries( $order, $course ),
				'content_revision' => (int) $revision,
				'dry_run'          => ! empty( $params['dry_run'] ),
			);
		}

		$result = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $syllabus_id, $params ) {
				global $wpdb;
				$unit = $this->assert_unit( $course_id, $syllabus_id, true );
				if ( is_wp_error( $unit ) ) return $unit;
				$order = $this->validate_order( $course_id, $syllabus_id, $params['page_ids'] ?? null, true );
				if ( is_wp_error( $order ) ) return $order;
				foreach ( $order as $index => $row ) {
					if ( (int) $row->sort_order === $index ) continue;
					$wpdb->last_error = '';
					$ok               = $wpdb->update( $this->table( 'iarf_lms_pages' ), array( 'sort_order' => $index ), array( 'id' => (int) $row->id, 'course_id' => $course_id ), array( '%d' ), array( '%d', '%d' ) );
					if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				}
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		$rows = $this->unit_rows( $course_id, $syllabus_id, false );
		if ( is_wp_error( $rows ) ) return $rows;
		return array(
			'syllabus_id'      => $syllabus_id,
			'pages'            => $this->unit_entries( $rows, $course ),
			'content_revision' => $result,
			'dry_run'          => false,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Reads                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Managers' working list: { course_id, content_revision, structure }.
	 *
	 * @param int $course_id   Course ID.
	 * @param int $syllabus_id Optional unit filter.
	 * @return array|WP_Error
	 */
	public function list_pages( $course_id, $syllabus_id = 0 ) {
		$course_id = absint( $course_id );
		$course    = $this->course_record( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$structure = $this->working_structure( $course, true );
		if ( is_wp_error( $structure ) ) return $structure;
		$syllabus_id = absint( $syllabus_id );
		if ( $syllabus_id > 0 ) {
			$structure['pages'] = array_values(
				array_filter(
					$structure['pages'],
					static function ( $entry ) use ( $syllabus_id ) {
						return $entry['syllabus_id'] === $syllabus_id;
					}
				)
			);
		}
		return array(
			'course_id'        => $course_id,
			'content_revision' => (int) $course->content_revision,
			'structure'        => $structure,
		);
	}

	/**
	 * The schema read for editors and agents.
	 *
	 * @return array|WP_Error
	 */
	public function schema_document() {
		$vocabulary = IARF_LMS_Page_Normalizer::raw_vocabulary();
		if ( is_wp_error( $vocabulary ) ) return $vocabulary;
		return array(
			'vocabulary'           => $vocabulary,
			'limits'               => (array) ( $vocabulary['limits'] ?? array() ),
			'checks'               => array_values( (array) ( $vocabulary['checks'] ?? array() ) ),
			'reading_minutes_rule' => array(
				'words_per_minute'      => 220,
				'characters_per_minute' => 500,
				'character_languages'   => array( 'ja', 'zh', 'ko' ),
				'minimum'               => 1,
				'empty'                 => 0,
				'rule'                  => 'max(1, ceil(word_count / 220)), or max(1, ceil(characters / 500)) for ja, zh and ko; 0 for an empty text.',
			),
		);
	}

	/**
	 * Read one text, published or working by the course read's rule.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param int    $user_id   Reader.
	 * @param string $language  Requested language (P2 serves the source language).
	 * @param string $view      '' or working_draft.
	 * @return array|WP_Error
	 */
	public function get_page( $course_id, $page_id, $user_id, $language = '', $view = '' ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$user_id   = absint( $user_id );
		$course    = class_exists( 'IARF_LMS_Access_Policy' ) ? IARF_LMS_Access_Policy::course( $course_id ) : null;
		if ( ! $course || ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) return $this->not_found();

		$source = ( new IARF_LMS_Course_Projection_Service() )->resolve_read_source( $course, $user_id, $view );
		if ( is_wp_error( $source ) ) return $source;
		if ( null === $source ) return $this->not_found();

		if ( null !== $source['published_snapshot'] ) {
			return $this->published_page( $source['published_snapshot'], $course, $page_id, $user_id, $language );
		}
		$can_manage = IARF_LMS_Access_Policy::can_manage( $course, $user_id );
		if ( ! $can_manage && empty( $source['can_translate'] ) && empty( $source['preview']['use_draft'] ) ) {
			// A draft, withdrawn or snapshot-less course serves nothing to learners.
			return $this->not_found();
		}
		if ( ! IARF_LMS_Course_Structure_Schema::pages_ready() ) return $this->not_found();
		$row = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $row ) ) return $row;
		if ( ! $row ) return $this->not_found();
		if ( ! $can_manage && $this->is_detached( $course_id, (int) $row->syllabus_id ) ) return $this->not_found();
		// An editor reads any working translation; a translator only the languages
		// they are assigned to (the route boundary is per language as well).
		$allowed_languages = $can_manage ? null : (array) ( $source['target_translation_languages'] ?? array() );
		// A translator reads the working text of the sessions they hold, and nothing
		// of another session; that text is served as published, or not at all.
		if ( ! $can_manage && empty( $source['preview']['use_draft'] )
			&& ! $this->may_read_working_text( $course, $user_id, $row, $this->requested_language( $language ), $allowed_languages, (array) ( $source['translation_languages'] ?? array() ) ) ) {
			return $this->published_text_for_reader( $course, $page_id, $user_id, $language );
		}
		$presented         = $this->present_working( $row, $course, $language, $allowed_languages, $user_id );
		// Working readers (managers, translators, draft previews) bypass unit
		// locks, so the lock is always null on this path.
		if ( is_array( $presented ) ) $presented['lock'] = null;
		return $presented;
	}

	/**
	 * Whether a working reader may read this page's working text.
	 *
	 * A translation the reader may write is checked in its own language. Any other
	 * text, the source or a fallback, is checked in every language the reader holds,
	 * so a translator reads the source of their own sessions and no other session.
	 * Without the translation access class, nobody reads the working text.
	 *
	 * @param object $course            Course row.
	 * @param int    $user_id           Reader.
	 * @param object $row               Page row.
	 * @param string $requested         Requested language, normalised ('' when none).
	 * @param array  $allowed_languages Languages the reader may translate.
	 * @param array  $read_languages    Languages the reader holds.
	 * @return bool
	 */
	private function may_read_working_text( $course, $user_id, $row, $requested, array $allowed_languages, array $read_languages ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) ) return false;
		$syllabus_id = (int) ( $row->syllabus_id ?? 0 );
		$entity_type = $syllabus_id > 0 ? 'syllabus' : 'course';
		$entity_id   = $syllabus_id > 0 ? $syllabus_id : (int) $course->id;
		$languages   = '' !== $requested && in_array( $requested, $allowed_languages, true ) ? array( $requested ) : $read_languages;
		foreach ( $languages as $language ) {
			if ( IARF_LMS_Translation_Access::can_read_entity( (int) $user_id, (int) $course->id, (string) $language, $entity_type, $entity_id, $course ) ) return true;
		}
		return false;
	}

	/**
	 * The text a working reader is served when the working text is not theirs to read:
	 * the published version of the page, or nothing when the course has none.
	 *
	 * @param object $course   Course row.
	 * @param int    $page_id  Page.
	 * @param int    $user_id  Reader.
	 * @param string $language Requested language.
	 * @return array|WP_Error
	 */
	private function published_text_for_reader( $course, $page_id, $user_id, $language ) {
		$snapshot = null;
		if ( class_exists( 'IARF_LMS_Publication_Service' ) ) {
			try {
				$snapshot = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( (int) $course->id );
			} catch ( Throwable $error ) {
				$snapshot = null;
			}
		}
		if ( ! is_array( $snapshot ) ) return $this->not_found();
		return $this->published_page( $snapshot, $course, $page_id, $user_id, $language );
	}

	/**
	 * The structure block for a course read, beside the items.
	 *
	 * Texts are read exactly as before. Sections are added only when the course's
	 * structure switch is on and the section tables exist, so a site without the
	 * migration keeps today's shape.
	 *
	 * @param object     $course             Course row (or the published snapshot's course).
	 * @param array|null $published_snapshot The snapshot the reader is served, or null for working readers.
	 * @param bool       $working            Whether the reader reads working content.
	 * @param bool       $can_manage         Whether detached texts and empty sections are listed.
	 * @param string     $language           Reader's requested content language.
	 * @return array{pages:array,detached_pages?:array,sections?:array,no_meeting?:array,empty_sections?:array}
	 */
	public function structure_for_read( $course, $published_snapshot, $working, $can_manage, $language = '' ) {
		$course_id = (int) ( $course->id ?? 0 );
		if ( $course_id < 1 || ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::pages_ready() ) {
			$structure = array( 'pages' => array() );
			// Sections are an independent set: present tables still read even
			// while the text tables are missing.
			return $this->with_sections( $structure, $course, $published_snapshot, $working, $can_manage, $language );
		}
		if ( is_array( $published_snapshot ) ) {
			$structure = array( 'pages' => $this->snapshot_entries( $published_snapshot, $language ) );
			return $this->with_sections( $structure, $course, $published_snapshot, $working, $can_manage, $language );
		}
		if ( ! $working ) {
			$structure = array( 'pages' => array() );
			return $this->with_sections( $structure, $course, $published_snapshot, $working, $can_manage, $language );
		}
		$structure = $this->working_structure( $course, $can_manage );
		return is_wp_error( $structure ) ? array( 'pages' => array() ) : $structure;
	}

	/**
	 * Merge the section keys into a structure block when they apply.
	 *
	 * @param array      $structure          Block built so far.
	 * @param object     $course             Course row.
	 * @param array|null $published_snapshot Snapshot or null.
	 * @param bool       $working            Whether the reader reads working content.
	 * @param bool       $can_manage         Whether empty sections are listed.
	 * @param string     $language           Reader's language.
	 * @return array
	 */
	private function with_sections( array $structure, $course, $published_snapshot, $working, $can_manage, $language ) {
		if ( ! class_exists( 'IARF_LMS_Section_Service' ) ) return $structure;
		$sections = ( new IARF_LMS_Section_Service() )->structure_for_read( $course, $published_snapshot, $working, $can_manage, $language );
		return $sections ? array_merge( $structure, $sections ) : $structure;
	}

	/**
	 * Working structure: texts of top-level units in unit order, then detached (managers),
	 * then the working sections and the "no live meeting" set.
	 *
	 * @param object $course     Course row.
	 * @param bool   $can_manage Include detached_pages and empty_sections.
	 * @return array|WP_Error
	 */
	public function working_structure( $course, $can_manage ) {
		$course_id = (int) $course->id;
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) || ! IARF_LMS_Course_Structure_Schema::pages_ready() ) {
			$empty = array( 'pages' => array() );
			return $this->with_sections( $empty, $course, null, true, $can_manage, '' );
		}
		global $wpdb;
		$units = $this->unit_positions( $course_id );
		if ( is_wp_error( $units ) ) return $units;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current working rows.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, syllabus_id, title, sort_order, word_count FROM %i WHERE course_id = %d ORDER BY sort_order ASC, id ASC', $this->table( 'iarf_lms_pages' ), $course_id ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return $this->read_failed();
		$language = $this->source_language( $course );
		$attached = array();
		$detached = array();
		foreach ( $rows as $row ) {
			$unit = (int) $row->syllabus_id;
			if ( isset( $units[ $unit ] ) ) {
				$attached[] = array( $units[ $unit ], (int) $row->sort_order, (int) $row->id, $row );
			} else {
				$detached[] = array(
					'id'    => (int) $row->id,
					'title' => (string) $row->title,
				);
			}
		}
		usort(
			$attached,
			static function ( $left, $right ) {
				return array( $left[0], $left[1], $left[2] ) <=> array( $right[0], $right[1], $right[2] );
			}
		);
		$pages = array();
		foreach ( $attached as $item ) {
			$pages[] = $this->entry( $item[3], $language );
		}
		$structure = array( 'pages' => $pages );
		if ( $can_manage ) {
			usort(
				$detached,
				static function ( $left, $right ) {
					return $left['id'] <=> $right['id'];
				}
			);
			$structure['detached_pages'] = $detached;
		}
		return $this->with_sections( $structure, $course, null, true, $can_manage, '' );
	}

	/* ------------------------------------------------------------------ */
	/* Internals                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Gate, schema and course existence for a write.
	 *
	 * @param int $course_id Course ID.
	 * @return object|WP_Error Course revision record.
	 */
	private function writable( $course_id ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) {
			return new WP_Error( 'course_structure_disabled', 'Course texts are not switched on for this course.', array( 'status' => 403 ) );
		}
		if ( ! IARF_LMS_Course_Structure_Schema::pages_ready() ) {
			return new WP_Error( 'course_structure_schema_unavailable', 'Course texts are unavailable until the course-structure migration has been applied.', array( 'status' => 503 ) );
		}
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
	 * Body writes name the hash they replace; null means "no body yet".
	 *
	 * @param object $row    Current page row.
	 * @param array  $params Request.
	 * @return true|WP_Error
	 */
	private function assert_body_hash( $row, array $params ) {
		if ( ! array_key_exists( 'expected_body_hash', $params ) ) {
			return new WP_Error( 'expected_body_hash_required', 'expected_body_hash is required when body is sent (null when the text has no body yet).', array( 'status' => 428, 'body_hash' => (string) $row->body_hash ) );
		}
		$expected = $params['expected_body_hash'];
		$current  = (string) $row->body_hash;
		$matches  = null === $expected
			? '' === (string) $row->body
			: is_string( $expected ) && hash_equals( $current, $expected );
		if ( ! $matches ) {
			return new WP_Error( 'page_changed', 'The text changed after it was read.', array( 'status' => 409, 'body_hash' => $current ) );
		}
		return true;
	}

	/**
	 * Keep the stored completion figure (which now counts texts) current
	 * after a page is created, edited or deleted, inside the transaction.
	 *
	 * @param int $course_id Course ID.
	 * @return bool|WP_Error
	 */
	private function recalculate_completion( $course_id ) {
		return IARF_LMS_Localization_Workflow::recalculate_completion_for_course( (int) $course_id );
	}

	/**
	 * Run one write in a mutate_page transaction and advance the revision.
	 *
	 * @param int      $course_id Course ID.
	 * @param array    $params    Request (expected_revision, supersede_candidate).
	 * @param callable $write     Returns true or WP_Error; runs under the course lock.
	 * @return int|WP_Error New content revision.
	 */
	private function in_transaction( $course_id, array $params, callable $write ) {
		global $wpdb;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( 'mutate_page' );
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
			return $this->rollback_error( $transaction, new WP_Error( 'page_write_failed', 'Could not save the course text.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) ) );
		}
		if ( ! $transaction->commit() ) {
			return $this->rollback_error( $transaction, new WP_Error( 'page_commit_failed', 'Could not commit the course text.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) ) );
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
	 * @return array{id:int,since:string}|null|WP_Error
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

	/**
	 * A page must belong to a top-level row of the same course.
	 *
	 * @param int  $course_id   Course ID.
	 * @param int  $syllabus_id Syllabus row.
	 * @param bool $lock        Share-lock the row.
	 * @return true|WP_Error
	 */
	private function assert_unit( $course_id, $syllabus_id, $lock = false ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql              = 'SELECT id, course_id, parent_id FROM %i WHERE id = %d AND course_id = %d' . ( $lock ? ' LOCK IN SHARE MODE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $this->table( 'iarf_lms_syllabus' ), absint( $syllabus_id ), absint( $course_id ) ) );
		if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
		if ( ! $row || $syllabus_id < 1 ) {
			return new WP_Error( 'syllabus_item_not_found', 'Syllabus item not found in this course.', array( 'status' => 404, 'syllabus_id' => absint( $syllabus_id ) ) );
		}
		if ( (int) $row->parent_id > 0 ) {
			return new WP_Error( 'page_requires_unit', 'Texts belong to a unit, not to a time slot.', array( 'status' => 422, 'syllabus_id' => absint( $syllabus_id ), 'parent_id' => (int) $row->parent_id ) );
		}
		return true;
	}

	/**
	 * @param mixed $value    Submitted title.
	 * @param bool  $required Whether a title is required.
	 * @return string|WP_Error
	 */
	private function validate_title( $value, $required ) {
		if ( null === $value && ! $required ) return '';
		$title = is_string( $value ) ? trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : strip_tags( $value ) ) ) : '';
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title );
		if ( $length < 1 || $length > self::TITLE_MAX ) {
			return new WP_Error( 'page_title_required', 'A text needs a plain title of 1 to 200 characters.', array( 'status' => 422, 'max_length' => self::TITLE_MAX ) );
		}
		return $title;
	}

	/** @return WP_Error */
	private function invalid_body() {
		return new WP_Error( 'page_markup_refused', 'The text body must be an HTML string.', array( 'status' => 422, 'place' => array( 'path' => 'body', 'tag' => '#document', 'reason' => 'body_not_a_string' ) ) );
	}

	/**
	 * The order list must be exactly the unit's pages.
	 *
	 * @param int   $course_id   Course ID.
	 * @param int   $syllabus_id Unit.
	 * @param mixed $page_ids    Submitted list.
	 * @param bool  $lock        Lock the rows.
	 * @return array<int,object>|WP_Error Rows in the new order.
	 */
	private function validate_order( $course_id, $syllabus_id, $page_ids, $lock ) {
		$rows = $this->unit_rows( $course_id, $syllabus_id, $lock );
		if ( is_wp_error( $rows ) ) return $rows;
		$by_id = array();
		foreach ( $rows as $row ) $by_id[ (int) $row->id ] = $row;
		$ids = is_array( $page_ids ) && array_is_list( $page_ids ) ? $page_ids : null;
		$ordered = array();
		if ( null !== $ids ) {
			foreach ( $ids as $id ) {
				$id = is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? (int) $id : 0;
				if ( ! isset( $by_id[ $id ] ) || isset( $ordered[ $id ] ) ) {
					$ids = null;
					break;
				}
				$ordered[ $id ] = $by_id[ $id ];
			}
		}
		if ( null === $ids || count( $ordered ) !== count( $by_id ) ) {
			return new WP_Error( 'page_order_mismatch', 'page_ids must list every text of the unit exactly once.', array( 'status' => 422, 'page_ids' => array_keys( $by_id ) ) );
		}
		return array_values( $ordered );
	}

	/**
	 * @param int  $course_id   Course ID.
	 * @param int  $syllabus_id Unit.
	 * @param bool $lock        FOR UPDATE.
	 * @return array<int,object>|WP_Error
	 */
	private function unit_rows( $course_id, $syllabus_id, $lock ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql              = 'SELECT id, syllabus_id, title, sort_order, word_count FROM %i WHERE course_id = %d AND syllabus_id = %d ORDER BY sort_order ASC, id ASC' . ( $lock ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $this->table( 'iarf_lms_pages' ), $course_id, $syllabus_id ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return $this->read_failed();
		return $rows;
	}

	/**
	 * @param int  $course_id   Course ID.
	 * @param int  $syllabus_id Unit.
	 * @param bool $lock        Read under the transaction.
	 * @return int|WP_Error
	 */
	private function next_sort_order( $course_id, $syllabus_id, $lock ) {
		$rows = $this->unit_rows( $course_id, $syllabus_id, $lock );
		if ( is_wp_error( $rows ) ) return $rows;
		$max = -1;
		foreach ( $rows as $row ) $max = max( $max, (int) $row->sort_order );
		return $max + 1;
	}

	/**
	 * @param int  $course_id Course ID.
	 * @param int  $page_id   Page ID.
	 * @param bool $lock      FOR UPDATE.
	 * @return object|null|WP_Error
	 */
	private function page_row( $course_id, $page_id, $lock = false ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql              = 'SELECT * FROM %i WHERE id = %d AND course_id = %d' . ( $lock ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $this->table( 'iarf_lms_pages' ), absint( $page_id ), absint( $course_id ) ) );
		if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
		return $row ? $row : null;
	}

	/**
	 * Top-level units of a course with their position.
	 *
	 * @param int $course_id Course ID.
	 * @return array<int,int>|WP_Error syllabus_id => position.
	 */
	private function unit_positions( $course_id ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current unit order.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE course_id = %d AND parent_id = 0 ORDER BY sort_order ASC, id ASC', $this->table( 'iarf_lms_syllabus' ), $course_id ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return $this->read_failed();
		$positions = array();
		foreach ( array_values( $rows ) as $index => $row ) $positions[ (int) $row->id ] = $index;
		return $positions;
	}

	/**
	 * @param int $course_id   Course ID.
	 * @param int $syllabus_id Unit.
	 * @return bool
	 */
	private function is_detached( $course_id, $syllabus_id ) {
		$units = $this->unit_positions( $course_id );
		return is_wp_error( $units ) || ! isset( $units[ $syllabus_id ] );
	}

	/**
	 * Facts for the normaliser's checks: the unit's and course's materials, and recordings.
	 *
	 * @param object $course      Course record.
	 * @param int    $syllabus_id Unit.
	 * @return array
	 */
	private function check_context( $course, $syllabus_id ) {
		global $wpdb;
		$course_id = (int) $course->id;
		$context   = array( 'source_language' => $this->source_language( $course ) );
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory check facts.
		$attachments = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE course_id = %d AND syllabus_id IN (0, %d)', $this->table( 'iarf_lms_attachments' ), $course_id, $syllabus_id ) );
		if ( empty( $wpdb->last_error ) && is_array( $attachments ) ) {
			$context['attachment_ids'] = array_map( 'intval', $attachments );
		}
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory check facts.
		$recordings = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE course_id = %d AND entity_type = 'syllabus' AND role = 'main' AND entity_id IN (SELECT id FROM %i WHERE course_id = %d AND (id = %d OR parent_id = %d))", $this->table( 'iarf_lms_media_tracks' ), $course_id, $this->table( 'iarf_lms_syllabus' ), $course_id, $syllabus_id, $syllabus_id ) );
		if ( empty( $wpdb->last_error ) && null !== $recordings ) {
			$context['has_recording'] = (int) $recordings > 0;
		}
		return $context;
	}

	/**
	 * Published read from the snapshot and the version table.
	 *
	 * @param array  $snapshot Published snapshot.
	 * @param object $course   Working course row.
	 * @param int    $page_id  Page ID.
	 * @param int    $user_id  Reader.
	 * @param string $language Requested language.
	 * @return array|WP_Error
	 */
	private function published_page( array $snapshot, $course, $page_id, $user_id, $language ) {
		$entry = null;
		foreach ( (array) ( $snapshot['structure']['pages'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && (int) ( $candidate['id'] ?? 0 ) === $page_id ) {
				$entry = $candidate;
				break;
			}
		}
		if ( null === $entry || ! IARF_LMS_Course_Structure_Schema::pages_ready() ) return $this->not_found();

		$published                        = (object) $snapshot['course'];
		$published->status                = 'published';
		$published->published_revision_id = (int) ( $course->published_revision_id ?? 0 );
		if ( ! IARF_LMS_Access_Policy::can_view_overview( $published, $user_id ) ) return $this->not_found();
		// A locked unit reads as the teaser for learners, whatever their
		// content access; bypass viewers (manage, staff, translators,
		// previews) never lock.
		$progression_assess = IARF_LMS_Unit_Progression::assess_for_course( $published, $user_id, $snapshot );
		$lock               = $progression_assess['locks'][ (int) ( $entry['syllabus_id'] ?? 0 ) ] ?? null;
		$can_view_content   = ( IARF_LMS_Access_Policy::can_view_content( $published, $user_id )
			|| IARF_LMS_Unit_Progression::viewer_bypasses( $published, $user_id ) );
		// Someone on a share link reads the texts of what was shared with them.
		$share = $can_view_content ? null : IARF_LMS_Share_Access::grant_for( (int) $course->id, $snapshot );
		if ( $share && $share->opens_row( $entry['syllabus_id'] ?? 0 ) ) {
			$can_view_content = true;
			if ( $share->lifts_lock( $entry['syllabus_id'], $lock ) ) {
				$lock = null;
			}
		} else {
			$share = null;
		}
		$can_view_content = $can_view_content && null === $lock;
		$source_language  = IARF_LMS_Localization_Service::normalize_language( $snapshot['course']['source_language'] ?? 'und' ) ?: 'und';

		// A published translation in the requested language wins, following the
		// registry's fallback chain exactly; otherwise the source is served.
		$translation = class_exists( 'IARF_LMS_Page_Translation_Service' )
			? IARF_LMS_Page_Translation_Service::published_entry( $entry, $language, $source_language )
			: null;
		$read_language = $source_language;
		$body_hash     = (string) ( $entry['body_hash'] ?? '' );
		$title         = (string) ( $entry['title'] ?? '' );
		$word_count    = (int) ( $entry['word_count'] ?? 0 );
		$fallback      = $this->is_fallback( $language, $source_language );
		if ( null !== $translation ) {
			$candidate_language = (string) ( $translation['language'] ?? '' );
			if ( '' !== $candidate_language ) {
				$read_language = $candidate_language;
				$body_hash     = (string) ( $translation['body_hash'] ?? '' );
				$title         = (string) ( $translation['title'] ?? '' );
				$word_count    = (int) ( $translation['word_count'] ?? 0 );
				$fallback      = false;
			}
		}

		$version = null;
		if ( $can_view_content ) {
			global $wpdb;
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Immutable content-addressed version.
			$version = $wpdb->get_row( $wpdb->prepare( 'SELECT body, outline, created_at FROM %i WHERE course_id = %d AND page_id = %d AND language_code = %s AND body_hash = %s LIMIT 1', $this->table( 'iarf_lms_page_versions' ), (int) $course->id, $page_id, $read_language, $body_hash ) );
			if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
			if ( ! $version ) {
				return new WP_Error( 'page_version_unavailable', 'The published text is temporarily unavailable.', array( 'status' => 503 ) );
			}
		}
		return array(
			'id'                     => $page_id,
			'syllabus_id'            => (int) ( $entry['syllabus_id'] ?? 0 ),
			'title'                  => $title,
			'language'               => $read_language,
			'source_language'        => $source_language,
			'fallback'               => $fallback,
			'body'                   => $version ? IARF_LMS_Page_Figures::render( (string) $version->body, (int) $course->id, (int) $user_id, null !== $share ) : null,
			// A reader who may see the course but not its content gets a teaser: no body, no hash, no outline.
			'body_hash'              => $version ? $body_hash : null,
			'word_count'             => $word_count,
			'reading_minutes'        => IARF_LMS_Page_Normalizer::reading_minutes( $word_count, $read_language ),
			'outline'                => $version ? $this->decode_outline( $version->outline ) : array(),
			'state'                  => 'published',
			'differs_from_published' => false,
			'lock'                   => $lock,
			'updated_at'             => $version ? $this->rfc3339( (string) $version->created_at ) : null,
		);
	}

	/**
	 * Working read (managers, translators, authorised previews).
	 *
	 * With a target language and the right to translate, an existing translation
	 * row is presented whatever its status; otherwise the source is presented and
	 * `fallback` says so.
	 *
	 * @param object     $row               Page row.
	 * @param object     $course            Course row.
	 * @param string     $language          Requested language.
	 * @param array|null $allowed_languages Languages this reader may translate into; null for an editor.
	 * @param int|null   $user_id           Viewer, for the figure addresses; null means the current user.
	 * @return array|WP_Error
	 */
	private function present_working( $row, $course, $language, $allowed_languages = array(), $user_id = null ) {
		$source_language = $this->source_language( $course );
		$requested       = $this->requested_language( $language );
		$may_translate   = null === $allowed_languages || in_array( $requested, $allowed_languages, true );
		if ( $may_translate && '' !== $requested && explode( '-', $requested, 2 )[0] !== explode( '-', $source_language, 2 )[0]
			&& IARF_LMS_Course_Structure_Schema::translations_ready() ) {
			$translation = $this->translation_row( (int) $course->id, (int) $row->id, $requested );
			if ( is_wp_error( $translation ) ) return $translation;
			if ( $translation ) return $this->present_translation_working( $translation, $row, $course, $source_language, $user_id );
		}
		return array(
			'id'                     => (int) $row->id,
			'syllabus_id'            => (int) $row->syllabus_id,
			'title'                  => (string) $row->title,
			'language'               => $source_language,
			'source_language'        => $source_language,
			'fallback'               => $this->is_fallback( $language, $source_language ),
			'body'                   => IARF_LMS_Page_Figures::render( (string) $row->body, (int) $course->id, null === $user_id ? get_current_user_id() : (int) $user_id ),
			'body_hash'              => (string) $row->body_hash,
			'word_count'             => (int) $row->word_count,
			'reading_minutes'        => IARF_LMS_Page_Normalizer::reading_minutes( (int) $row->word_count, $source_language ),
			'outline'                => $this->decode_outline( $row->outline ?? '[]' ),
			'state'                  => 'draft',
			'differs_from_published' => $this->differs_from_published( $course, $row ),
			'updated_at'             => $this->rfc3339( (string) ( $row->updated_at ?? '' ) ),
		);
	}

	/**
	 * @param object $translation Translation row.
	 * @param object $row         Source page row.
	 * @param object $course      Course row.
	 * @param string $source      Source language.
	 * @param int|null $user_id   Viewer, for the figure addresses.
	 * @return array
	 */
	private function present_translation_working( $translation, $row, $course, $source, $user_id = null ) {
		$language   = IARF_LMS_Localization_Service::normalize_language( $translation->language_code ) ?: (string) $translation->language_code;
		$word_count = (int) $translation->word_count;
		return array(
			'id'                     => (int) $row->id,
			'syllabus_id'            => (int) $row->syllabus_id,
			'title'                  => (string) $translation->title,
			'language'               => (string) $language,
			'source_language'        => $source,
			'fallback'               => false,
			'body'                   => IARF_LMS_Page_Figures::render( (string) $translation->body, (int) $course->id, null === $user_id ? get_current_user_id() : (int) $user_id ),
			'body_hash'              => (string) $translation->body_hash,
			'word_count'             => $word_count,
			'reading_minutes'        => IARF_LMS_Page_Normalizer::reading_minutes( $word_count, (string) $language ),
			'outline'                => $this->decode_outline( $translation->outline ?? '[]' ),
			'state'                  => 'draft',
			'differs_from_published' => $this->translation_differs_from_published( $course, (int) $row->id, (string) $language, $translation ),
			'updated_at'             => $this->rfc3339( (string) ( $translation->updated_at ?? '' ) ),
		);
	}

	/**
	 * @param object     $row        Page row (possibly virtual).
	 * @param object     $course     Course record.
	 * @param int        $revision   Content revision to report.
	 * @param array|null $normalised Normaliser result when a body was sent.
	 * @param bool       $dry_run    Whether nothing was written.
	 * @return array
	 */
	private function write_response( $row, $course, $revision, $normalised, $dry_run ) {
		$page = $this->present_working( $row, $course, '' );
		if ( is_wp_error( $page ) ) return $page;
		$page['content_revision'] = (int) $revision;
		$page['removed']          = $normalised ? $normalised['removed'] : array();
		$page['checks']           = $normalised ? $normalised['checks'] : array();
		$page['dry_run']          = (bool) $dry_run;
		return $page;
	}

	/**
	 * @param int    $id          Page ID (0 when not created).
	 * @param int    $course_id   Course.
	 * @param int    $syllabus_id Unit.
	 * @param string $title       Title.
	 * @param int    $sort        Sort order.
	 * @param array  $normalised  Normaliser result.
	 * @param int    $actor_id    Actor.
	 * @return object
	 */
	private function virtual_row( $id, $course_id, $syllabus_id, $title, $sort, array $normalised, $actor_id ) {
		$now = gmdate( 'Y-m-d H:i:s' );
		return (object) array(
			'id'          => $id,
			'course_id'   => $course_id,
			'syllabus_id' => $syllabus_id,
			'title'       => $title,
			'sort_order'  => $sort,
			'body'        => $normalised['body'],
			'body_hash'   => $normalised['body_hash'],
			'word_count'  => $normalised['word_count'],
			'outline'     => $this->encode_outline( $normalised['outline'] ),
			'updated_by'  => absint( $actor_id ),
			'created_at'  => $now,
			'updated_at'  => $now,
		);
	}

	/**
	 * Whether title or body differ from the published snapshot entry; null without a snapshot.
	 *
	 * @param object $course Course row.
	 * @param object $row    Page row.
	 * @return bool|null
	 */
	private function differs_from_published( $course, $row ) {
		$snapshot = $this->published_snapshot( $course );
		if ( null === $snapshot ) return null;
		foreach ( (array) ( $snapshot['structure']['pages'] ?? array() ) as $entry ) {
			if ( is_array( $entry ) && (int) ( $entry['id'] ?? 0 ) === (int) $row->id ) {
				return (string) ( $entry['title'] ?? '' ) !== (string) $row->title || (string) ( $entry['body_hash'] ?? '' ) !== (string) $row->body_hash;
			}
		}
		return true;
	}

	/**
	 * The course's current published snapshot, if it is published.
	 *
	 * @param object $course Course row.
	 * @return array|null
	 */
	private function published_snapshot( $course ) {
		$course_id = (int) $course->id;
		$snapshot  = null;
		$record   = isset( $course->status ) ? $course : ( class_exists( 'IARF_LMS_Access_Policy' ) ? IARF_LMS_Access_Policy::course( $course_id ) : null );
		if ( $record && class_exists( 'IARF_LMS_Publication_Service' ) && IARF_LMS_Access_Policy::is_published_lifecycle( $record ) && ! empty( $record->published_revision_id ) ) {
			try {
				$read     = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
				$snapshot = is_array( $read ) ? $read : null;
			} catch ( Throwable $error ) {
				$snapshot = null;
			}
		}
		return $snapshot;
	}

	/**
	 * Whether a working translation differs from the published translation entry; null without a snapshot.
	 *
	 * @param object $course      Course row.
	 * @param int    $page_id     Page ID.
	 * @param string $language    Translation language.
	 * @param object $translation Working translation row.
	 * @return bool|null
	 */
	private function translation_differs_from_published( $course, $page_id, $language, $translation ) {
		$snapshot = $this->published_snapshot( $course );
		if ( null === $snapshot ) return null;
		foreach ( (array) ( $snapshot['structure']['pages'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry['id'] ?? 0 ) !== (int) $page_id ) continue;
			$published = class_exists( 'IARF_LMS_Page_Translation_Service' )
				? IARF_LMS_Page_Translation_Service::published_entry( $entry, $language, $this->source_language( $course ) )
				: null;
			if ( null === $published ) return true;
			return (string) ( $published['title'] ?? '' ) !== (string) $translation->title
				|| (string) ( $published['body_hash'] ?? '' ) !== (string) $translation->body_hash;
		}
		return true;
	}

	/**
	 * One working translation row of a text.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param string $language  Normalised target language.
	 * @return object|null|WP_Error
	 */
	private function translation_row( $course_id, $page_id, $language ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current working row.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE course_id = %d AND page_id = %d AND language_code = %s', $this->table( 'iarf_lms_page_translations' ), absint( $course_id ), absint( $page_id ), (string) $language ) );
		if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
		return $row ? $row : null;
	}

	/**
	 * A normalised requested language, or '' for "no language asked for".
	 *
	 * @param string $language Raw tag.
	 * @return string
	 */
	private function requested_language( $language ) {
		$requested = class_exists( 'IARF_LMS_Localization_Service' )
			? IARF_LMS_Localization_Service::normalize_language( $language )
			: strtolower( trim( (string) $language ) );
		if ( '' === (string) $requested || 'und' === $requested ) return '';
		return (string) $requested;
	}

	/**
	 * Structure entries from a published snapshot, in the reader's language when
	 * a translation is published.
	 *
	 * @param array  $snapshot Published snapshot.
	 * @param string $language Reader's requested content language.
	 * @return array
	 */
	private function snapshot_entries( array $snapshot, $language = '' ) {
		$source   = IARF_LMS_Localization_Service::normalize_language( $snapshot['course']['source_language'] ?? 'und' ) ?: 'und';
		$pages    = array();
		foreach ( (array) ( $snapshot['structure']['pages'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) || (int) ( $entry['id'] ?? 0 ) < 1 ) continue;
			$pages[] = $this->entry( (object) $entry, $source );
		}
		$requested = $this->requested_language( $language );
		if ( '' !== $requested && class_exists( 'IARF_LMS_Page_Translation_Service' ) ) {
			$pages = IARF_LMS_Page_Translation_Service::localise_published_structure( array( 'pages' => $pages ), $requested, (array) ( $snapshot['structure']['pages'] ?? array() ), $source )['pages'];
		}
		return $pages;
	}

	/**
	 * @param array<int,object> $rows   Unit rows in order.
	 * @param object            $course Course record.
	 * @return array
	 */
	private function unit_entries( array $rows, $course ) {
		$language = $this->source_language( $course );
		$entries  = array();
		foreach ( array_values( $rows ) as $index => $row ) {
			$row             = clone $row;
			$row->sort_order = $index;
			$entries[]       = $this->entry( $row, $language );
		}
		return $entries;
	}

	/**
	 * One structure entry.
	 *
	 * @param object $row      Row or snapshot entry.
	 * @param string $language Source language.
	 * @return array{id:int,syllabus_id:int,title:string,sort_order:int,reading_minutes:int,word_count:int}
	 */
	private function entry( $row, $language ) {
		return array(
			'id'              => (int) $row->id,
			'syllabus_id'     => (int) $row->syllabus_id,
			'title'           => (string) $row->title,
			'sort_order'      => (int) $row->sort_order,
			'reading_minutes' => IARF_LMS_Page_Normalizer::reading_minutes( (int) $row->word_count, $language ),
			'word_count'      => (int) $row->word_count,
		);
	}

	/**
	 * @param object $course Course row or record.
	 * @return string
	 */
	private function source_language( $course ) {
		$language = (string) ( $course->source_language ?? 'und' );
		return class_exists( 'IARF_LMS_Localization_Service' ) ? ( IARF_LMS_Localization_Service::normalize_language( $language ) ?: 'und' ) : ( '' !== $language ? $language : 'und' );
	}

	/**
	 * @param string $requested Requested language.
	 * @param string $source    Source language.
	 * @return bool
	 */
	private function is_fallback( $requested, $source ) {
		$requested = trim( (string) $requested );
		if ( '' === $requested ) return false;
		$normalised = class_exists( 'IARF_LMS_Localization_Service' ) ? IARF_LMS_Localization_Service::normalize_language( $requested ) : strtolower( $requested );
		// An unreadable tag is "no language asked for", as on the course read.
		if ( '' === (string) $normalised ) return false;
		// A region, script or variant difference is not a fallback (en-US asks for
		// en): primary subtags compared, as IARF_LMS_Language_Registry does.
		return explode( '-', (string) $normalised, 2 )[0] !== explode( '-', (string) $source, 2 )[0];
	}

	/**
	 * @param array $outline Outline list.
	 * @return string
	 */
	private function encode_outline( array $outline ) {
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $outline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : json_encode( $outline, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $json ) ? $json : '[]';
	}

	/**
	 * @param mixed $json Stored outline.
	 * @return array
	 */
	private function decode_outline( $json ) {
		$outline = json_decode( (string) $json, true );
		return is_array( $outline ) && array_is_list( $outline ) ? $outline : array();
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
	private function not_found() {
		return new WP_Error( 'page_not_found', 'Text not found.', array( 'status' => 404 ) );
	}

	/** @return WP_Error */
	private function read_failed() {
		return new WP_Error( 'page_read_failed', 'Course texts could not be read.', array( 'status' => 503 ) );
	}

	/** @return WP_Error */
	private function write_failed() {
		return new WP_Error( 'page_write_failed', 'Could not save the course text.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) );
	}
}
