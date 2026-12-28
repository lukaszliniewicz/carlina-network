<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-structure-schema.php';
require_once __DIR__ . '/class-course-structure-gate.php';
require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-course-revision-store.php';
require_once __DIR__ . '/class-language-registry.php';
require_once __DIR__ . '/class-page-normalizer.php';
require_once __DIR__ . '/class-page-figures.php';
require_once __DIR__ . '/class-localization-workflow.php';

/**
 * Translations of course texts: working rows in `iarf_lms_page_translations`,
 * published with the course into `iarf_lms_page_versions` under their own
 * language.
 *
 * Three states: `draft`, `in_review` and `ready`. Only an approver may mark
 * a translation `ready`; a submitter sends it for review (`in_review`) and
 * may withdraw that request back to `draft`. A save by someone without
 * approve rights sends a `ready` translation back to `in_review` in the
 * same transaction (the response carries a `translation_sent_for_review`
 * check); an approver's save keeps the status. A row is stale when the
 * source hash it was translated from no longer matches the source text; a
 * stale ready translation is still published.
 *
 * Writes are revision-guarded draft writes in their own `mutate_page_translation`
 * transaction and never cancel an active publication unless the request says
 * `supersede_candidate`. They fire `iarf_lms_course_revision_advanced` only
 * after a known commit.
 */
final class IARF_LMS_Page_Translation_Service {
	const TITLE_MAX = 200;
	const STATUSES  = array( 'draft', 'in_review', 'ready' );

	/* ------------------------------------------------------------------ */
	/* Reads                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Every translation row of one text, beside the current source.
	 *
	 * @param int        $course_id         Course ID.
	 * @param int        $page_id           Page ID.
	 * @param array|null $allowed_languages Languages the caller may see; null for an editor.
	 * @return array|WP_Error { page_id, source: {title, body_hash}, translations: [...] }
	 */
	public function list_translations( $course_id, $page_id, $allowed_languages = null, $actor_id = 0 ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$course    = $this->readable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$page = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $page ) ) return $page;
		if ( ! $page ) return $this->not_found();

		$allowed = null;
		if ( null !== $allowed_languages ) {
			$allowed = array();
			foreach ( (array) $allowed_languages as $language ) {
				$code = self::normalise_tag( $language );
				if ( '' !== $code ) $allowed[ $code ] = true;
			}
		}

		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current working rows.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE course_id = %d AND page_id = %d ORDER BY language_code ASC', $this->table( 'iarf_lms_page_translations' ), $course_id, $page_id ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) return $this->read_failed();

		$translations = array();
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) ) continue;
			if ( null !== $allowed && ! isset( $allowed[ self::normalise_tag( (string) $row->language_code ) ] ) ) continue;
			// A session-scoped holder lists only their session's texts.
			if ( (int) $actor_id > 0 && class_exists( 'IARF_LMS_Translation_Access' ) ) {
				list( $entity_type, $entity_id ) = $this->page_entity( $page, $course_id );
				if ( ! IARF_LMS_Translation_Access::can_read_entity( (int) $actor_id, $course_id, (string) $row->language_code, $entity_type, $entity_id ) ) continue;
			}
			$translations[] = $this->summary( $row, $page, (int) $actor_id );
		}
		return array(
			'page_id'      => $page_id,
			'source'       => array(
				'title'     => (string) $page->title,
				'body_hash' => (string) $page->body_hash,
			),
			'translations' => $translations,
		);
	}

	/**
	 * The status of one language's translation of each named text. The structure read asks
	 * for its texts this way, so the outline costs one request instead of one per text. A text
	 * with no translation in the language is not listed; a text of another course is skipped.
	 *
	 * @param int        $course_id         Course ID.
	 * @param string     $language          Target language.
	 * @param int[]      $page_ids          Texts to read.
	 * @param array|null $allowed_languages Languages the caller may see; null for an editor.
	 * @param int        $actor_id          Caller.
	 * @return array [ { page_id, status, stale }, ... ]
	 */
	public function list_text_statuses( $course_id, $language, array $page_ids, $allowed_languages = null, $actor_id = 0 ) {
		$language = self::normalise_tag( (string) $language );
		$statuses = array();
		// Every id asked for is read. The route limits the length of the argument, which bounds the reads.
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $page_ids ) ) ) );
		foreach ( $ids as $page_id ) {
			$listed = $this->list_translations( $course_id, $page_id, $allowed_languages, $actor_id );
			if ( is_wp_error( $listed ) ) continue;
			foreach ( $listed['translations'] as $translation ) {
				if ( self::normalise_tag( (string) $translation['language'] ) !== $language ) continue;
				$statuses[] = array(
					'page_id' => (int) $page_id,
					'status'  => $translation['status'],
					'stale'   => $translation['stale'],
				);
			}
		}
		return $statuses;
	}

	/**
	 * Languages a caller may translate texts into: null for an editor, an array
	 * otherwise. Mirrors `is_assigned_translator`: a direct course-language
	 * assignment or an invitation grant carrying the target-translation capability.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   Caller.
	 * @return array|null
	 */
	public function allowed_translation_languages( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( $user_id < 1 ) return array();
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) return null;
		$course = class_exists( 'IARF_LMS_Access_Policy' ) ? IARF_LMS_Access_Policy::course( $course_id ) : null;
		if ( $course && class_exists( 'IARF_LMS_Access_Policy' ) && IARF_LMS_Access_Policy::can_manage( $course, $user_id ) ) return null;
		if ( class_exists( 'IARF_LMS_Translation_Access' ) ) {
			return IARF_LMS_Translation_Access::save_languages( $course_id, $user_id, $course );
		}
		if ( ! class_exists( 'IARF_LMS_Course_Projection_Service' ) ) return array();
		return ( new IARF_LMS_Course_Projection_Service() )->translation_target_languages( $course_id, $user_id );
	}

	/**
	 * Languages a caller may read working texts in: null for an editor, an
	 * array otherwise. The read counterpart of `allowed_translation_languages`:
	 * a declared reviewer (or a session-scoped holder) reads their language
	 * without holding any save right in it.
	 *
	 * @param int $course_id Course ID.
	 * @param int $user_id   Caller.
	 * @return array|null
	 */
	public function readable_translation_languages( $course_id, $user_id ) {
		$course_id = absint( $course_id );
		$user_id   = absint( $user_id );
		if ( $user_id < 1 ) return array();
		if ( function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ) ) return null;
		$course = class_exists( 'IARF_LMS_Access_Policy' ) ? IARF_LMS_Access_Policy::course( $course_id ) : null;
		if ( $course && class_exists( 'IARF_LMS_Access_Policy' ) && IARF_LMS_Access_Policy::can_manage( $course, $user_id ) ) return null;
		if ( class_exists( 'IARF_LMS_Translation_Access' ) ) {
			return IARF_LMS_Translation_Access::read_languages( $course_id, $user_id, $course );
		}
		if ( ! class_exists( 'IARF_LMS_Course_Projection_Service' ) ) return array();
		return ( new IARF_LMS_Course_Projection_Service() )->working_read_languages( $course_id, $user_id );
	}

	/**
	 * A text belongs to its session (`pages.syllabus_id`, a top-level unit)
	 * or, without one, to the course. The access service decides by that
	 * entity, so a session grant saves its own session's texts only.
	 *
	 * @return array{0:string,1:int} Entity type and ID for access checks.
	 */
	private function page_entity( $page, $course_id ) {
		$syllabus_id = (int) ( $page->syllabus_id ?? 0 );
		if ( $syllabus_id > 0 ) return array( 'syllabus', $syllabus_id );
		return array( 'course', (int) $course_id );
	}

	/** A 403 when the actor may not save this text in this language, or null. */
	private function save_denied( $actor_id, $course_id, $language, $page ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) || (int) $actor_id < 1 ) return new WP_Error( 'translation_access_denied', 'You may not save this text translation.', array( 'status' => 403 ) );
		list( $entity_type, $entity_id ) = $this->page_entity( $page, $course_id );
		if ( IARF_LMS_Translation_Access::can_save_entity( (int) $actor_id, (int) $course_id, (string) $language, $entity_type, $entity_id ) ) return null;
		return new WP_Error( 'translation_access_denied', 'You may not save this text translation.', array( 'status' => 403 ) );
	}

	/** Whether the actor may send this text for review in this language. */
	private function can_submit_text( $actor_id, $course_id, $language, $page ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) || (int) $actor_id < 1 ) return false;
		list( $entity_type, $entity_id ) = $this->page_entity( $page, $course_id );
		return IARF_LMS_Translation_Access::can_submit_entity( (int) $actor_id, (int) $course_id, (string) $language, $entity_type, $entity_id );
	}

	/** Whether the actor may approve this text in this language. */
	private function can_approve_text( $actor_id, $course_id, $language, $page ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) || (int) $actor_id < 1 ) return false;
		list( $entity_type, $entity_id ) = $this->page_entity( $page, $course_id );
		return IARF_LMS_Translation_Access::can_approve_entity( (int) $actor_id, (int) $course_id, (string) $language, $entity_type, $entity_id );
	}

	/**
	 * A 403 when the actor may not move this text to $status from its current
	 * status, or null. Fails closed without an actor or the access service.
	 * Marking ready (and changing a ready text at all) needs approve rights;
	 * sending for review needs submit rights; a submitter may return to
	 * draft only by withdrawing a text that is in review (or already draft).
	 *
	 * @param int    $actor_id       Acting user.
	 * @param int    $course_id      Course ID.
	 * @param string $language       Target language.
	 * @param object $page           Source page row.
	 * @param string $status         Requested status.
	 * @param string $current_status Status the row is in now.
	 * @return WP_Error|null
	 */
	private function status_denied( $actor_id, $course_id, $language, $page, $status, $current_status ) {
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) || (int) $actor_id < 1 ) {
			return new WP_Error( 'translation_access_denied', 'You may not change this translation state.', array( 'status' => 403 ) );
		}
		$can_approve = $this->can_approve_text( $actor_id, $course_id, $language, $page );
		$can_submit  = $this->can_submit_text( $actor_id, $course_id, $language, $page );
		if ( 'ready' === $status ) {
			if ( $can_approve ) return null;
			return new WP_Error( 'page_translation_approval_required', 'Only an approver for this language can mark a translation ready. Send it for review instead.', array( 'status' => 403, 'language' => $language ) );
		}
		if ( 'in_review' === $status ) {
			if ( 'ready' === $current_status && ! $can_approve ) {
				return new WP_Error( 'page_translation_approval_required', 'Only an approver for this language can change a ready translation.', array( 'status' => 403, 'language' => $language ) );
			}
			if ( $can_submit ) return null;
			return new WP_Error( 'translation_access_denied', 'You may not send this translation for review.', array( 'status' => 403 ) );
		}
		// Back to draft.
		if ( $can_approve ) return null;
		if ( $can_submit && in_array( $current_status, array( 'in_review', 'draft' ), true ) ) return null;
		if ( 'ready' === $current_status ) {
			return new WP_Error( 'page_translation_approval_required', 'Only an approver for this language can change a ready translation.', array( 'status' => 403, 'language' => $language ) );
		}
		return new WP_Error( 'translation_access_denied', 'You may not return this translation to draft.', array( 'status' => 403 ) );
	}

	/** The check a save response carries when the save sent a ready text for review. */
	private function sent_for_review_check() {
		return array(
			'code'    => 'translation_sent_for_review',
			'message' => 'Saving a ready translation without approval rights sent it for review. Learners will not see it until an approver marks it ready.',
			'anchor'  => '',
		);
	}

	/**
	 * One translation row plus the current source text.
	 *
	 * The source comes back under `source` even when the row is missing (404
	 * `page_translation_not_found`), so a translator can start.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param string $language  Target language.
	 * @return array|WP_Error
	 */
	public function get_translation( $course_id, $page_id, $language, $actor_id = 0 ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$course    = $this->readable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$page = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $page ) ) return $page;
		if ( ! $page ) return $this->not_found();
		if ( (int) $actor_id > 0 && class_exists( 'IARF_LMS_Translation_Access' ) ) {
			list( $entity_type, $entity_id ) = $this->page_entity( $page, $course_id );
			$language_tag = $this->normalise_language( $language );
			if ( ! is_wp_error( $language_tag ) && ! IARF_LMS_Translation_Access::can_read_entity( (int) $actor_id, $course_id, (string) $language_tag, $entity_type, $entity_id ) ) {
				return $this->not_found();
			}
		}
		$language = $this->normalise_language( $language );
		if ( is_wp_error( $language ) ) return $language;

		$row    = $this->translation_row( $course_id, $page_id, $language );
		if ( is_wp_error( $row ) ) return $row;
		$source = $this->source_of( $page );
		if ( ! $row ) {
			return new WP_Error(
				'page_translation_not_found',
				'This text has no translation in that language yet.',
				array(
					'status'   => 404,
					'language' => $language,
					'source'   => $source,
				)
			);
		}
		return $this->present( $row, $page, $source, (int) $actor_id );
	}

	/* ------------------------------------------------------------------ */
	/* Writes                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Create or save one translation. A save that changes a ready translation
	 * by someone without approve rights sends it back to in_review in the
	 * same transaction; an approver's save keeps the status.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param string $language  Target language.
	 * @param array  $params    title?, body?, expected_body_hash?, source_body_hash?, expected_revision, dry_run?, supersede_candidate?
	 * @param int    $actor_id  Acting user.
	 * @return array|WP_Error
	 */
	public function save_translation( $course_id, $page_id, $language, array $params, $actor_id ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$course    = $this->writable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$language = $this->validate_language( $course, $language );
		if ( is_wp_error( $language ) ) return $language;
		$page = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $page ) ) return $page;
		if ( ! $page ) return $this->not_found();
		$denied = $this->save_denied( $actor_id, $course_id, $language, $page );
		if ( is_wp_error( $denied ) ) return $denied;
		$existing = $this->translation_row( $course_id, $page_id, $language );
		if ( is_wp_error( $existing ) ) return $existing;

		$title = array_key_exists( 'title', $params ) && null !== $params['title']
			? $this->validate_title( $params['title'] )
			: null;
		if ( is_wp_error( $title ) ) return $title;
		if ( ! $existing && null === $title ) {
			return new WP_Error( 'page_title_required', 'A text translation needs a plain title of 1 to 200 characters.', array( 'status' => 422, 'max_length' => self::TITLE_MAX ) );
		}

		$sends_body = array_key_exists( 'body', $params ) && null !== $params['body'];
		$normalised = null;
		$check      = array();
		if ( $sends_body ) {
			if ( ! is_string( $params['body'] ) ) return $this->invalid_body();
			$context                    = $this->check_context( $course, (int) $page->syllabus_id );
			$context['source_language'] = $language;
			$context['heading_ids']     = array_column( $this->decode_outline( $page->outline ?? '[]' ), 'id' );
			$normalised                 = IARF_LMS_Page_Normalizer::normalise( $params['body'], $context );
			if ( is_wp_error( $normalised ) ) return $normalised;
			$known = IARF_LMS_Page_Figures::assert_known( $course_id, $normalised['body'] );
			if ( is_wp_error( $known ) ) return $known;
			$check = $this->heading_check( $page, $normalised );
		}

		$sent_source_hash = array_key_exists( 'source_body_hash', $params ) ? $params['source_body_hash'] : null;
		$source_hash      = null;
		if ( null !== $sent_source_hash ) {
			$source_hash = $this->validate_source_hash( $sent_source_hash );
			if ( is_wp_error( $source_hash ) ) return $source_hash;
		}
		if ( null === $source_hash && ( ! $existing || $sends_body ) ) {
			return new WP_Error(
				'source_body_hash_required',
				'source_body_hash is required: the source body_hash the translation was working from.',
				array( 'status' => 428, 'source_body_hash' => (string) $page->body_hash )
			);
		}

		$revision = $this->assert_revision( $course_id, $params );
		if ( is_wp_error( $revision ) ) return $revision;
		if ( $sends_body ) {
			$hash_check = $this->assert_body_hash( $existing, $params );
			if ( is_wp_error( $hash_check ) ) return $hash_check;
		}

		$changes = array();
		if ( null !== $title && ( ! $existing || $title !== (string) $existing->title ) ) $changes['title'] = $title;
		if ( null !== $normalised && ( ! $existing || $normalised['body_hash'] !== (string) $existing->body_hash ) ) {
			$changes['body']      = $normalised['body'];
			$changes['body_hash'] = $normalised['body_hash'];
			$changes['word_count'] = $normalised['word_count'];
			$changes['outline']   = $this->encode_outline( $normalised['outline'] );
		}
		if ( null !== $source_hash && ( ! $existing || $source_hash !== (string) $existing->source_body_hash ) ) {
			$changes['source_body_hash'] = $source_hash;
		}

		if ( ! empty( $params['dry_run'] ) || ! $changes ) {
			$row = $existing ? clone $existing : $this->virtual_row( $course_id, $page_id, $language, $title, $source_hash, $page, $normalised, $actor_id );
			foreach ( $changes as $field => $value ) $row->{$field} = $value;
			$demoted_preview = $existing && ! empty( $changes ) && 'ready' === (string) $existing->status && ! $this->can_approve_text( $actor_id, $course_id, $language, $page );
			if ( $demoted_preview ) {
				$row->status = 'in_review';
				$check[]     = $this->sent_for_review_check();
			}
			return $this->write_response( $row, $page, (int) $revision, $normalised, $check, ! empty( $params['dry_run'] ), (int) $actor_id );
		}

		$created = false;
		$demoted = false;
		$result  = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $page_id, $language, $params, $sends_body, $changes, $actor_id, &$created, &$demoted ) {
				global $wpdb;
				$locked_page = $this->page_row( $course_id, $page_id, true );
				if ( is_wp_error( $locked_page ) ) return $locked_page;
				if ( ! $locked_page ) return $this->not_found();
				$locked = $this->translation_row( $course_id, $page_id, $language, true );
				if ( is_wp_error( $locked ) ) return $locked;
				if ( $sends_body ) {
					$hash_check = $this->assert_body_hash( $locked, $params );
					if ( is_wp_error( $hash_check ) ) return $hash_check;
				}
				if ( $locked && 'ready' === (string) $locked->status && ! $this->can_approve_text( $actor_id, $course_id, $language, $locked_page ) ) {
					$changes['status'] = 'in_review';
					$demoted           = true;
				}
				$now                   = gmdate( 'Y-m-d H:i:s' );
				$changes['updated_by'] = absint( $actor_id );
				$changes['updated_at'] = $now;
				$wpdb->last_error      = '';
				if ( $locked ) {
					$ok = $wpdb->update(
						$this->table( 'iarf_lms_page_translations' ),
						$changes,
						array( 'page_id' => $page_id, 'language_code' => $language ),
						null,
						array( '%d', '%s' )
					);
				} else {
					$created = true;
					$ok      = $wpdb->insert(
						$this->table( 'iarf_lms_page_translations' ),
						array_merge(
							$changes,
							array(
								'page_id'          => $page_id,
								'course_id'        => $course_id,
								'language_code'    => $language,
								'title'            => (string) ( $changes['title'] ?? '' ),
								'body'             => (string) ( $changes['body'] ?? '' ),
								'body_hash'        => (string) ( $changes['body_hash'] ?? hash( 'sha256', '' ) ),
								'word_count'       => (int) ( $changes['word_count'] ?? 0 ),
								'outline'          => (string) ( $changes['outline'] ?? '[]' ),
								'source_body_hash' => (string) ( $changes['source_body_hash'] ?? '' ),
								'status'           => 'draft',
							)
						)
					);
				}
				if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				$completion = $this->recalculate_completion( $course_id, $language );
				if ( is_wp_error( $completion ) ) return $completion;
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		$row = $this->translation_row( $course_id, $page_id, $language );
		if ( ! $row || is_wp_error( $row ) ) return $this->write_failed();
		if ( $demoted ) $check[] = $this->sent_for_review_check();
		return $this->write_response( $row, $page, $result, $normalised, $check, false, (int) $actor_id );
	}

	/**
	 * Move one translation between draft, in_review and ready. Sending for
	 * review needs submit rights, marking ready needs approve rights.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param string $language  Target language.
	 * @param string $status    draft|in_review|ready.
	 * @param array  $params    expected_revision, dry_run?, supersede_candidate?
	 * @param int    $actor_id  Acting user.
	 * @return array|WP_Error
	 */
	public function set_status( $course_id, $page_id, $language, $status, array $params, $actor_id ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$status    = is_string( $status ) ? strtolower( trim( $status ) ) : '';
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'page_translation_status_invalid', 'status must be draft, in_review or ready.', array( 'status' => 400, 'allowed' => self::STATUSES ) );
		}
		$course = $this->writable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$language = $this->validate_language( $course, $language, false );
		if ( is_wp_error( $language ) ) return $language;
		$page = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $page ) ) return $page;
		if ( ! $page ) return $this->not_found();
		if ( ! class_exists( 'IARF_LMS_Translation_Access' ) || (int) $actor_id < 1 ) {
			return new WP_Error( 'translation_access_denied', 'You may not change this translation state.', array( 'status' => 403 ) );
		}
		$existing = $this->translation_row( $course_id, $page_id, $language );
		if ( is_wp_error( $existing ) ) return $existing;
		if ( ! $existing ) return $this->translation_not_found( $language, $this->source_of( $page ) );
		$denied = $this->status_denied( $actor_id, $course_id, $language, $page, $status, (string) $existing->status );
		if ( is_wp_error( $denied ) ) return $denied;
		if ( 'ready' === $status && '' === trim( (string) $existing->body ) ) {
			return new WP_Error( 'page_translation_empty', 'A translation needs a body before it can be marked ready.', array( 'status' => 422, 'language' => $language ) );
		}

		$revision = $this->assert_revision( $course_id, $params );
		if ( is_wp_error( $revision ) ) return $revision;
		if ( ! empty( $params['dry_run'] ) || $status === (string) $existing->status ) {
			$row = clone $existing;
			$row->status = $status;
			return $this->write_response( $row, $page, (int) $revision, null, array(), ! empty( $params['dry_run'] ), (int) $actor_id );
		}

		$result = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $page_id, $language, $status, $actor_id ) {
				global $wpdb;
				$locked_page = $this->page_row( $course_id, $page_id, true );
				if ( is_wp_error( $locked_page ) ) return $locked_page;
				if ( ! $locked_page ) return $this->not_found();
				$locked = $this->translation_row( $course_id, $page_id, $language, true );
				if ( is_wp_error( $locked ) ) return $locked;
				if ( ! $locked ) return $this->translation_not_found( $language, $this->source_of( $locked_page ) );
				$denied = $this->status_denied( $actor_id, $course_id, $language, $locked_page, $status, (string) $locked->status );
				if ( is_wp_error( $denied ) ) return $denied;
				$wpdb->last_error = '';
				$ok               = $wpdb->update(
					$this->table( 'iarf_lms_page_translations' ),
					array(
						'status'     => $status,
						'updated_by' => absint( $actor_id ),
						'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'page_id' => $page_id, 'language_code' => $language ),
					array( '%s', '%d', '%s' ),
					array( '%d', '%s' )
				);
				if ( false === $ok || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				$completion = $this->recalculate_completion( $course_id, $language );
				if ( is_wp_error( $completion ) ) return $completion;
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		$row = $this->translation_row( $course_id, $page_id, $language );
		if ( ! $row || is_wp_error( $row ) ) return $this->write_failed();
		return $this->write_response( $row, $page, $result, null, array(), false, (int) $actor_id );
	}

	/**
	 * Delete one translation. Published versions stay; a published course keeps serving them.
	 *
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param string $language  Target language.
	 * @param array  $params    expected_revision, dry_run?, supersede_candidate?
	 * @param int    $actor_id  Acting user.
	 * @return array|WP_Error { deleted, page_id, language, content_revision } or, on dry_run, { deleted: false, dry_run: true, ... }
	 */
	public function delete_translation( $course_id, $page_id, $language, array $params, $actor_id ) {
		$course_id = absint( $course_id );
		$page_id   = absint( $page_id );
		$course    = $this->writable( $course_id );
		if ( is_wp_error( $course ) ) return $course;
		$language = $this->validate_language( $course, $language, false );
		if ( is_wp_error( $language ) ) return $language;
		$page = $this->page_row( $course_id, $page_id );
		if ( is_wp_error( $page ) ) return $page;
		if ( ! $page ) return $this->not_found();
		$denied = $this->save_denied( $actor_id, $course_id, $language, $page );
		if ( is_wp_error( $denied ) ) return $denied;
		$existing = $this->translation_row( $course_id, $page_id, $language );
		if ( is_wp_error( $existing ) ) return $existing;
		if ( ! $existing ) return $this->translation_not_found( $language, $this->source_of( $page ) );
		$revision = $this->assert_revision( $course_id, $params );
		if ( is_wp_error( $revision ) ) return $revision;

		if ( 'ready' === (string) $existing->status && ! $this->can_approve_text( $actor_id, $course_id, $language, $page ) ) {
			return new WP_Error( 'page_translation_approval_required', 'Only an approver for this language can change a ready translation.', array( 'status' => 403, 'language' => $language ) );
		}

		if ( ! empty( $params['dry_run'] ) ) {
			return array(
				'deleted'          => false,
				'dry_run'          => true,
				'page_id'          => $page_id,
				'language'         => $language,
				'content_revision' => (int) $revision,
			);
		}

		$result = $this->in_transaction(
			$course_id,
			$params,
			function () use ( $course_id, $page_id, $language, $actor_id ) {
				global $wpdb;
				$locked_page = $this->page_row( $course_id, $page_id, true );
				if ( is_wp_error( $locked_page ) ) return $locked_page;
				if ( ! $locked_page ) return $this->not_found();
				$locked = $this->translation_row( $course_id, $page_id, $language, true );
				if ( is_wp_error( $locked ) ) return $locked;
				if ( ! $locked ) return $this->translation_not_found( $language, $this->source_of( $locked_page ) );
				if ( 'ready' === (string) $locked->status && ! $this->can_approve_text( $actor_id, $course_id, $language, $locked_page ) ) {
					return new WP_Error( 'page_translation_approval_required', 'Only an approver for this language can change a ready translation.', array( 'status' => 403, 'language' => $language ) );
				}
				$wpdb->last_error = '';
				$deleted          = $wpdb->delete(
					$this->table( 'iarf_lms_page_translations' ),
					array( 'page_id' => $page_id, 'language_code' => $language ),
					array( '%d', '%s' )
				);
				if ( 1 !== $deleted || ! empty( $wpdb->last_error ) ) return $this->write_failed();
				$completion = $this->recalculate_completion( $course_id, $language );
				if ( is_wp_error( $completion ) ) return $completion;
				return true;
			}
		);
		if ( is_wp_error( $result ) ) return $result;
		return array(
			'deleted'          => true,
			'page_id'          => $page_id,
			'language'         => $language,
			'content_revision' => $result,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Publication and read helpers                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Whether a text translation's body is in the published snapshot for a language.
	 *
	 * @param array  $entry   Snapshot page entry.
	 * @param string $language Requested language.
	 * @return array|null The matching `{language, title, body_hash, word_count}`.
	 */
	public static function published_entry( array $entry, $language, $source_language = '' ) {
		if ( ! class_exists( 'IARF_LMS_Language_Registry' ) ) return null;
		$requested = IARF_LMS_Language_Registry::normalize_language( $language );
		if ( '' === $requested || 'und' === $requested ) return null;
		$source = '' !== trim( (string) $source_language ) ? IARF_LMS_Language_Registry::normalize_language( $source_language ) : '';
		// A reader who asks for the source language itself always gets the source,
		// never a regional variant published as a translation.
		if ( '' !== $source && $source === $requested ) return null;

		$translations = array();
		foreach ( (array) ( $entry['translations'] ?? array() ) as $row ) {
			if ( ! is_array( $row ) ) continue;
			$code = IARF_LMS_Language_Registry::normalize_language( (string) ( $row['language'] ?? '' ) );
			if ( '' === $code || 'und' === $code ) continue;
			$translations[ $code ] = $row + array( 'language' => $code );
		}

		$source_primary = ( '' !== $source && 'und' !== $source ) ? explode( '-', $source, 2 )[0] : '';
		foreach ( IARF_LMS_Language_Registry::language_fallback_chain( $requested ) as $index => $candidate ) {
			// Only an exact chain element may answer: a region or script variant is
			// never approximated by another one of the same primary subtag. The one
			// exception is the requested variant itself (en-GB on an en course); a
			// step to the source's primary serves the source, not a variant of it.
			$source_primary_candidate = '' !== $source_primary && explode( '-', $candidate, 2 )[0] === $source_primary;
			$requested_variant        = 0 === $index && $candidate === $requested && strlen( $candidate ) > strlen( $source_primary );
			if ( $source_primary_candidate && ! $requested_variant ) return null;
			if ( isset( $translations[ $candidate ] ) ) return $translations[ $candidate ];
		}
		return null;
	}

	/**
	 * Structure page entries with a published translation's title and counts.
	 *
	 * Used by the course read once it has resolved the reader's language; the
	 * structure itself is built before that resolution. The translations live in
	 * the snapshot entries, which the built structure does not carry, so the
	 * snapshot page list is passed alongside (or, for a direct call, the
	 * structure entries may carry their own `translations`).
	 *
	 * @param array      $structure       Structure block (`pages`).
	 * @param string     $language        Resolved reader language.
	 * @param array|null $published_pages Snapshot `structure.pages`, if separate.
	 * @param string     $source_language Course source language.
	 * @return array
	 */
	public static function localise_published_structure( array $structure, $language, $published_pages = null, $source_language = '' ) {
		if ( empty( $structure['pages'] ) || ! is_array( $structure['pages'] ) ) return $structure;
		$by_id = array();
		foreach ( (array) ( is_array( $published_pages ) ? $published_pages : $structure['pages'] ) as $entry ) {
			if ( is_array( $entry ) && (int) ( $entry['id'] ?? 0 ) > 0 ) $by_id[ (int) $entry['id'] ] = $entry;
		}
		foreach ( $structure['pages'] as $index => $page ) {
			if ( ! is_array( $page ) ) continue;
			$entry = $by_id[ (int) ( $page['id'] ?? 0 ) ] ?? null;
			if ( null === $entry ) continue;
			$translation = self::published_entry( $entry, $language, $source_language );
			if ( null === $translation ) continue;
			$translated_language = (string) $translation['language'];
			$title               = (string) ( $translation['title'] ?? '' );
			$word_count          = (int) ( $translation['word_count'] ?? 0 );
			if ( '' !== $title ) $structure['pages'][ $index ]['title'] = $title;
			$structure['pages'][ $index ]['word_count']      = $word_count;
			$structure['pages'][ $index ]['reading_minutes'] = IARF_LMS_Page_Normalizer::reading_minutes( $word_count, $translated_language );
		}
		return $structure;
	}

	/* ------------------------------------------------------------------ */
	/* Internals                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Gate, schema and course existence for a translation write.
	 *
	 * @param int $course_id Course ID.
	 * @return object|WP_Error Course revision record.
	 */
	private function writable( $course_id ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) {
			return new WP_Error( 'course_structure_disabled', 'Course texts are not switched on for this course.', array( 'status' => 403 ) );
		}
		if ( ! IARF_LMS_Course_Structure_Schema::translations_ready() ) {
			return $this->translations_unavailable();
		}
		if ( ! IARF_LMS_Course_Structure_Schema::pages_ready() ) {
			return new WP_Error( 'course_structure_schema_unavailable', 'Course texts are unavailable until the course-structure migration has been applied.', array( 'status' => 503 ) );
		}
		return $this->course_record( $course_id );
	}

	/**
	 * Gate, translation table and course existence for a translation read.
	 *
	 * @param int $course_id Course ID.
	 * @return object|WP_Error Course revision record.
	 */
	private function readable( $course_id ) {
		if ( ! IARF_LMS_Course_Structure_Gate::enabled( $course_id ) ) return $this->not_found();
		if ( ! IARF_LMS_Course_Structure_Schema::translations_ready() ) return $this->translations_unavailable();
		if ( ! IARF_LMS_Course_Structure_Schema::pages_ready() ) return $this->not_found();
		$course = $this->course_record( $course_id );
		if ( is_wp_error( $course ) && 'course_not_found' === $course->get_error_code() ) return $this->not_found();
		return $course;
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
	 * A normalised BCP 47 tag for reads.
	 *
	 * @param mixed $language Raw tag.
	 * @return string|WP_Error
	 */
	private function normalise_language( $language ) {
		$normalised = class_exists( 'IARF_LMS_Localization_Service' )
			? IARF_LMS_Localization_Service::normalize_language( $language )
			: strtolower( trim( (string) $language ) );
		if ( '' === (string) $normalised || 'und' === $normalised ) {
			return new WP_Error( 'invalid_content_language', 'Use an enabled BCP 47 target language.', array( 'status' => 400 ) );
		}
		return (string) $normalised;
	}

	/**
	 * The shared translation-language rules for another translation surface.
	 *
	 * Heading translations (P7) use exactly these rules: a readable BCP 47 tag,
	 * an enabled target language of the course, and never the source language.
	 *
	 * @param object $course               Course record.
	 * @param mixed  $language             Raw target tag.
	 * @param bool   $require_target       Whether the course must still declare the target.
	 * @param string $source_language_code Error code when the target is the source language.
	 * @return string|WP_Error
	 */
	public function validate_target_language( $course, $language, $require_target = true, $source_language_code = 'page_translation_source_language' ) {
		return $this->validate_language( $course, $language, $require_target, $source_language_code );
	}

	/**
	 * The registry and course-target rules the localizations use, then the source refusal.
	 *
	 * @param object $course         Course record.
	 * @param mixed  $language       Raw target tag.
	 * @param bool   $require_target Whether the course must still declare the target.
	 * @param string $source_language_code Error code when the target is the source language.
	 * @return string|WP_Error
	 */
	private function validate_language( $course, $language, $require_target = true, $source_language_code = 'page_translation_source_language' ) {
		$normalised = $this->normalise_language( $language );
		if ( is_wp_error( $normalised ) ) return $normalised;
		if ( class_exists( 'IARF_LMS_Localization_Service' ) ) {
			$localization = new IARF_LMS_Localization_Service();
			if ( method_exists( $localization, 'language_exists' ) && ! $localization->language_exists( $normalised ) ) {
				return new WP_Error( 'invalid_content_language', 'Use an enabled BCP 47 target language.', array( 'status' => 400 ) );
			}
		}
		if ( $normalised === $this->source_language( $course ) ) {
			return new WP_Error( $source_language_code, 'A text cannot be translated into the language it is written in.', array( 'status' => 400, 'language' => $normalised ) );
		}
		if ( $require_target && ! $this->is_course_target_language( (int) $course->id, $normalised ) ) {
			return new WP_Error( 'course_target_language_required', 'Add and assign this target language on the course before translating it.', array( 'status' => 409, 'language' => $normalised ) );
		}
		return $normalised;
	}

	/**
	 * @param int    $course_id Course ID.
	 * @param string $language  Normalised tag.
	 * @return bool
	 */
	private function is_course_target_language( $course_id, $language ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Course language target.
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE course_id = %d AND language_code = %s', $this->table( 'iarf_lms_course_languages' ), (int) $course_id, (string) $language ) );
		if ( '' !== (string) $wpdb->last_error ) return false;
		return (int) $count > 0;
	}

	/**
	 * @param int   $course_id Course ID.
	 * @param array $params    Request.
	 * @return int|WP_Error Current content revision.
	 */
	private function assert_revision( $course_id, array $params ) {
		$store = new IARF_LMS_Course_Revision_Store();
		$check = $store->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, false );
		if ( is_wp_error( $check ) ) return $check;
		return (int) $params['expected_revision'];
	}

	/**
	 * A body write names the hash it replaces; null means "no translation body yet".
	 *
	 * On create there is nothing to replace, so the key may be omitted; a non-null
	 * hash sent for a new row cannot match and is refused like a stale one.
	 *
	 * @param object|null $row    Current translation row.
	 * @param array       $params Request.
	 * @return true|WP_Error
	 */
	private function assert_body_hash( $row, array $params ) {
		$current = $row ? (string) $row->body_hash : null;
		// A row whose body is empty is a title-only translation: it has no body
		// yet, so null (or the empty-body hash) is the right expectation.
		$has_body = $row && '' !== (string) $row->body;
		if ( ! array_key_exists( 'expected_body_hash', $params ) ) {
			if ( ! $row ) return true;
			return new WP_Error(
				'expected_body_hash_required',
				'expected_body_hash is required when body is sent (null when this translation has no body yet).',
				array( 'status' => 428, 'body_hash' => $current )
			);
		}
		$expected = $params['expected_body_hash'];
		$matches  = $has_body
			? is_string( $expected ) && hash_equals( $current, $expected )
			: null === $expected || '' === $expected || ( is_string( $expected ) && hash_equals( (string) $current, $expected ) );
		if ( ! $matches ) {
			return new WP_Error( 'page_translation_changed', 'The translation changed after it was read.', array( 'status' => 409, 'body_hash' => $current ) );
		}
		return true;
	}

	/**
	 * @param mixed $value Submitted source hash.
	 * @return string|WP_Error
	 */
	private function validate_source_hash( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^[a-f0-9]{64}$/D', strtolower( trim( $value ) ) ) ) {
			return new WP_Error( 'source_body_hash_invalid', 'source_body_hash must be the 64-character hexadecimal source body_hash you translated from.', array( 'status' => 422 ) );
		}
		return strtolower( trim( $value ) );
	}

	/**
	 * Keep the stored completion figure (which now counts texts) current
	 * after a text-translation write, inside the same transaction.
	 *
	 * @param int    $course_id Course ID.
	 * @param string $language  Target language.
	 * @return bool|WP_Error
	 */
	private function recalculate_completion( $course_id, $language ) {
		return IARF_LMS_Localization_Workflow::recalculate_completion_for_course( (int) $course_id, $language );
	}

	/**
	 * Run one write in a mutate_page_translation transaction and advance the revision.
	 *
	 * @param int      $course_id Course ID.
	 * @param array    $params    Request (expected_revision, supersede_candidate).
	 * @param callable $write     Returns true or WP_Error; runs under the course lock.
	 * @return int|WP_Error New content revision.
	 */
	private function in_transaction( $course_id, array $params, callable $write ) {
		global $wpdb;
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $wpdb );
		$started     = $transaction->start( 'mutate_page_translation' );
		if ( is_wp_error( $started ) ) return $started;
		try {
			$check = ( new IARF_LMS_Course_Revision_Store() )->assert_expected_revision( $course_id, $params['expected_revision'] ?? null, true );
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
	 * @param int    $course_id Course ID.
	 * @param int    $page_id   Page ID.
	 * @param string $language  Normalised tag.
	 * @param bool   $lock      FOR UPDATE.
	 * @return object|null|WP_Error
	 */
	private function translation_row( $course_id, $page_id, $language, $lock = false ) {
		global $wpdb;
		$wpdb->last_error = '';
		$sql              = 'SELECT * FROM %i WHERE course_id = %d AND page_id = %d AND language_code = %s' . ( $lock ? ' FOR UPDATE' : '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL, prepared values.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $this->table( 'iarf_lms_page_translations' ), absint( $course_id ), absint( $page_id ), (string) $language ) );
		if ( ! empty( $wpdb->last_error ) ) return $this->read_failed();
		return $row ? $row : null;
	}

	/**
	 * Facts for the normaliser's checks, with the target language for word counts.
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
	 * A translation whose heading count differs from the source gets a check, not a refusal.
	 *
	 * @param object $page       Source page row.
	 * @param array  $normalised Normaliser result.
	 * @return array<int,array{code:string,message:string,anchor:string}>
	 */
	private function heading_check( $page, array $normalised ) {
		$source_count = count( $this->decode_outline( $page->outline ?? '[]' ) );
		$target_count = count( $normalised['outline'] );
		if ( $source_count === $target_count ) return array();
		return array(
			array(
				'code'    => 'translation_headings_differ',
				'message' => sprintf( 'The source text has %d headings and this translation has %d, so heading anchors may not match.', $source_count, $target_count ),
				'anchor'  => '',
			),
		);
	}

	/**
	 * @param object $row Translation row.
	 * @param object $page Source page row.
	 * @return array
	 */
	private function summary( $row, $page, $actor_id = 0 ) {
		return array(
			'language'         => (string) $row->language_code,
			'title'            => (string) $row->title,
			'status'           => (string) $row->status,
			'can_submit'       => $this->can_submit_text( $actor_id, (int) $page->course_id, (string) $row->language_code, $page ),
			'can_approve'      => $this->can_approve_text( $actor_id, (int) $page->course_id, (string) $row->language_code, $page ),
			'word_count'       => (int) $row->word_count,
			'reading_minutes'  => IARF_LMS_Page_Normalizer::reading_minutes( (int) $row->word_count, (string) $row->language_code ),
			'stale'            => (string) $row->source_body_hash !== (string) $page->body_hash,
			'source_body_hash' => (string) $row->source_body_hash,
			'updated_at'       => $this->rfc3339( (string) ( $row->updated_at ?? '' ) ),
			'updated_by'       => (int) $row->updated_by,
		);
	}

	/**
	 * @param object $row    Translation row.
	 * @param object $page   Source page row.
	 * @param array  $source Source text under `source`.
	 * @return array
	 */
	private function present( $row, $page, array $source, $actor_id = 0 ) {
		return $this->summary( $row, $page, $actor_id ) + array(
			'body'     => IARF_LMS_Page_Figures::render( (string) $row->body, (int) $page->course_id, get_current_user_id() ),
			'body_hash' => (string) $row->body_hash,
			'outline'  => $this->decode_outline( $row->outline ?? '[]' ),
			'source'   => $source,
		);
	}

	/**
	 * @param object     $row        Translation row (possibly virtual).
	 * @param object     $page       Source page row.
	 * @param int        $revision   Content revision to report.
	 * @param array|null $normalised Normaliser result when a body was sent.
	 * @param array      $check      Extra checks.
	 * @param bool       $dry_run    Whether nothing was written.
	 * @return array
	 */
	private function write_response( $row, $page, $revision, $normalised, array $check, $dry_run, $actor_id = 0 ) {
		$translation                     = $this->present( $row, $page, $this->source_of( $page ), $actor_id );
		$translation['content_revision'] = (int) $revision;
		$translation['removed']          = $normalised ? $normalised['removed'] : array();
		$translation['checks']           = array_merge( $normalised ? $normalised['checks'] : array(), $check );
		$translation['dry_run']          = (bool) $dry_run;
		return $translation;
	}

	/**
	 * @param int        $course_id Course ID.
	 * @param int        $page_id   Page ID.
	 * @param string     $language  Target language.
	 * @param string|null $title    Submitted title.
	 * @param string|null $source_hash Submitted source hash.
	 * @param object     $page      Source page row.
	 * @param array|null $normalised Normaliser result.
	 * @param int        $actor_id  Acting user.
	 * @return object
	 */
	private function virtual_row( $course_id, $page_id, $language, $title, $source_hash, $page, $normalised, $actor_id ) {
		$now = gmdate( 'Y-m-d H:i:s' );
		return (object) array(
			'page_id'          => $page_id,
			'course_id'        => $course_id,
			'language_code'    => $language,
			'title'            => (string) $title,
			'body'             => $normalised ? $normalised['body'] : '',
			'body_hash'        => $normalised ? $normalised['body_hash'] : hash( 'sha256', '' ),
			'word_count'       => $normalised ? $normalised['word_count'] : 0,
			'outline'          => $normalised ? $this->encode_outline( $normalised['outline'] ) : '[]',
			'source_body_hash' => (string) ( $source_hash ?? $page->body_hash ),
			'status'           => 'draft',
			'updated_by'       => absint( $actor_id ),
			'updated_at'       => $now,
		);
	}

	/**
	 * @param object $page Source page row.
	 * @return array{title:string,body:string,body_hash:string}
	 */
	private function source_of( $page ) {
		return array(
			'title'     => (string) $page->title,
			'body'      => IARF_LMS_Page_Figures::render( (string) $page->body, (int) $page->course_id, get_current_user_id() ),
			'body_hash' => (string) $page->body_hash,
		);
	}

	/**
	 * @param mixed $value Submitted title.
	 * @return string|WP_Error
	 */
	private function validate_title( $value ) {
		$title  = is_string( $value ) ? trim( (string) preg_replace( '/\s+/u', ' ', function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : strip_tags( $value ) ) ) : '';
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title );
		if ( $length < 1 || $length > self::TITLE_MAX ) {
			return new WP_Error( 'page_title_required', 'A text translation needs a plain title of 1 to 200 characters.', array( 'status' => 422, 'max_length' => self::TITLE_MAX ) );
		}
		return $title;
	}

	/** @return WP_Error */
	private function invalid_body() {
		return new WP_Error( 'page_markup_refused', 'The text body must be an HTML string.', array( 'status' => 422, 'place' => array( 'path' => 'body', 'tag' => '#document', 'reason' => 'body_not_a_string' ) ) );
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
	 * @param mixed $value Raw tag.
	 * @return string Empty for an unreadable tag.
	 */
	private static function normalise_tag( $value ) {
		$normalised = class_exists( 'IARF_LMS_Localization_Service' )
			? IARF_LMS_Localization_Service::normalize_language( $value )
			: strtolower( trim( (string) $value ) );
		if ( '' === (string) $normalised || 'und' === $normalised ) return '';
		return (string) $normalised;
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

	/**
	 * @param string $language Normalised tag.
	 * @param array  $source   Current source text.
	 * @return WP_Error
	 */
	private function translation_not_found( $language, array $source ) {
		return new WP_Error(
			'page_translation_not_found',
			'This text has no translation in that language yet.',
			array(
				'status'   => 404,
				'language' => $language,
				'source'   => $source,
			)
		);
	}

	/** @return WP_Error */
	private function translations_unavailable() {
		return new WP_Error(
			'page_translations_unavailable',
			'Text translations are unavailable until the course-structure migration has been applied at schema version 2.',
			array( 'status' => 503, 'retryable' => false )
		);
	}

	/** @return WP_Error */
	private function read_failed() {
		return new WP_Error( 'page_translation_read_failed', 'Text translations could not be read.', array( 'status' => 503 ) );
	}

	/** @return WP_Error */
	private function write_failed() {
		return new WP_Error( 'page_translation_write_failed', 'Could not save the text translation.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) );
	}

	/** @return WP_Error */
	private function commit_failed() {
		return new WP_Error( 'page_translation_commit_failed', 'Could not commit the text translation.', array( 'status' => 503, 'retryable' => false, 'reconciliation_required' => true ) );
	}
}
