<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-page-figures.php';

/**
 * Keeps the media references of course text figures in step with the course:
 * a working reference at upload (written by the ingest), the published set at
 * publication, and removal when the course is deleted.
 *
 * Publication is the committed point: `iarf_lms_course_revision_published`
 * fires only after the promotion transaction commits, and the preview build
 * (which never writes) never reaches it. The published set is read from the
 * bodies of the versions the new snapshot names, so a figure dropped from a
 * text, or from a translation, stops being visible to learners at once.
 */
final class IARF_LMS_Page_Figure_Media_Service {
	private static $hooks_registered = false;

	public static function register_hooks() {
		if ( self::$hooks_registered ) return;
		self::$hooks_registered = true;
		add_action( 'iarf_lms_course_revision_published', array( __CLASS__, 'handle_published' ), 30, 2 );
		add_action( 'iarf_lms_page_figure_sync_retry', array( __CLASS__, 'handle_published' ), 10, 3 );
		add_action( 'iarf_lms_course_deleted', array( __CLASS__, 'handle_course_deleted' ), 10, 1 );
	}

	/**
	 * Hook adapter: a failed reconciliation never rolls a publication back.
	 *
	 * @param int $course_id   Course ID.
	 * @param int $revision_id Published revision ID.
	 */
	public static function handle_published( $course_id, $revision_id = 0, $attempt = 0 ) {
		$result = self::sync_published( (int) $course_id, (int) $revision_id );
		if ( ! is_wp_error( $result ) ) {
			return;
		}
		error_log( sprintf( '[IARF LMS] Course %d text-figure publication sync failed: %s', (int) $course_id, $result->get_error_message() ) );
		$attempt = max( 0, (int) $attempt );
		if ( $attempt < 3 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 60, 'iarf_lms_page_figure_sync_retry', array( (int) $course_id, (int) $revision_id, $attempt + 1 ), 'iarf-lms' );
		}
	}

	/**
	 * @param int $course_id Course ID.
	 */
	public static function handle_course_deleted( $course_id ) {
		$result = self::remove_course_references( (int) $course_id );
		if ( is_wp_error( $result ) ) {
			error_log( sprintf( '[IARF LMS] Course %d text-figure cleanup failed: %s', (int) $course_id, $result->get_error_message() ) );
		}
	}

	/**
	 * Set the course's `text_figure_published` references to exactly the figures
	 * the published bodies (source and translations) name.
	 *
	 * @param int        $course_id   Course ID.
	 * @param int        $revision_id Published revision ID (recorded on nothing: the role is per course).
	 * @param array|null $snapshot    Published snapshot; read from the publication service when null.
	 * @return array|WP_Error { course_id, revision_id, desired, added, removed }
	 */
	public static function sync_published( $course_id, $revision_id = 0, ?array $snapshot = null ) {
		$course_id   = (int) $course_id;
		$revision_id = (int) $revision_id;
		if ( $course_id < 1 ) {
			return new WP_Error( 'lms_course_figure_course_invalid', 'A positive course ID is required.' );
		}
		if ( ! class_exists( 'IARF_Media_Registry' ) ) {
			return array( 'course_id' => $course_id, 'revision_id' => $revision_id, 'desired' => 0, 'added' => 0, 'removed' => 0 );
		}
		if ( null === $snapshot ) {
			if ( ! class_exists( 'IARF_LMS_Publication_Service' ) ) {
				return new WP_Error( 'lms_course_figure_publication_unavailable', 'The publication service is unavailable.', array( 'status' => 503 ) );
			}
			global $wpdb;
			if ( is_object( $wpdb ) ) {
				$wpdb->last_error = '';
			}
			try {
				$read = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
			} catch ( Throwable $error ) {
				return new WP_Error( 'lms_course_figure_publication_read_failed', 'The published snapshot could not be read.', array( 'status' => 503, 'retryable' => true ) );
			}
			// The shared reader answers null for a missing revision and for a
			// failed query alike; a database error must not look like "none".
			if ( is_object( $wpdb ) && ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'lms_course_figure_publication_read_failed', 'The published snapshot could not be read.', array( 'status' => 503, 'retryable' => true ) );
			}
			// Null is a course with no published revision: its published
			// references are removed. A read failure is the last_error above, so
			// it never reaches this line.
			$snapshot = is_array( $read ) ? $read : null;
		}
		$attachments = null === $snapshot ? array() : self::published_attachments( $course_id, $snapshot );
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}

		$desired = array();
		foreach ( $attachments as $attachment_id ) {
			$object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
			if ( ! is_array( $object ) || empty( $object['id'] ) || ( $object['state'] ?? '' ) !== 'ready' ) {
				continue;
			}
			$desired[ (int) $object['id'] ] = $object;
		}

		$existing = self::references( $course_id, IARF_LMS_Page_Figures::PUBLISHED_ROLE );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		$existing_by_object = array();
		foreach ( $existing as $reference ) {
			$existing_by_object[ (int) $reference['object_id'] ] = (int) $reference['id'];
		}

		$added   = 0;
		$removed = 0;
		$errors  = array();
		foreach ( $desired as $object_id => $object ) {
			if ( isset( $existing_by_object[ $object_id ] ) ) {
				continue;
			}
			$written = IARF_Media_Registry::upsert_reference( $object_id, array(
				'reference_type'   => IARF_LMS_Page_Figures::REFERENCE_TYPE,
				'reference_id'     => $course_id,
				'reference_sub_id' => 0,
				'role'             => IARF_LMS_Page_Figures::PUBLISHED_ROLE,
				'visibility'       => IARF_LMS_Page_Figures::PUBLISHED_VISIBILITY,
				'owner_user_id'    => (int) ( $object['owner_user_id'] ?? 0 ),
			) );
			if ( is_wp_error( $written ) ) {
				$errors[] = $written->get_error_message();
			} else {
				++$added;
			}
		}
		foreach ( $existing_by_object as $object_id => $reference_id ) {
			if ( isset( $desired[ $object_id ] ) ) {
				continue;
			}
			if ( ! IARF_Media_Registry::delete_reference( $reference_id ) ) {
				$errors[] = sprintf( 'Could not remove stale figure reference %d.', $reference_id );
			} else {
				++$removed;
			}
		}

		$summary = array(
			'course_id'   => $course_id,
			'revision_id' => $revision_id,
			'desired'     => count( $desired ),
			'added'       => $added,
			'removed'     => $removed,
		);
		if ( $errors ) {
			return new WP_Error( 'lms_course_figure_sync_failed', implode( ' ', array_values( array_unique( $errors ) ) ), $summary );
		}
		return $summary;
	}

	/**
	 * Remove the course's text-figure references (working and published).
	 * Course-image references belong to the course image service and stay.
	 *
	 * @param int $course_id Course ID.
	 * @return array|WP_Error { course_id, removed }
	 */
	public static function remove_course_references( $course_id ) {
		$course_id = (int) $course_id;
		if ( $course_id < 1 ) {
			return new WP_Error( 'lms_course_figure_course_invalid', 'A positive course ID is required.' );
		}
		if ( ! class_exists( 'IARF_Media_Registry' ) ) {
			return array( 'course_id' => $course_id, 'removed' => 0 );
		}
		$removed = 0;
		foreach ( array( IARF_LMS_Page_Figures::WORKING_ROLE, IARF_LMS_Page_Figures::PUBLISHED_ROLE ) as $role ) {
			$before = self::references( $course_id, $role );
			if ( is_wp_error( $before ) ) {
				return $before;
			}
			foreach ( $before as $reference ) {
				if ( IARF_Media_Registry::delete_reference( (int) $reference['id'] ) ) {
					++$removed;
				}
			}
		}
		return array( 'course_id' => $course_id, 'removed' => $removed );
	}

	/**
	 * Attachment IDs named by the versions the published snapshot serves.
	 *
	 * @param int   $course_id Course ID.
	 * @param array $snapshot  Published snapshot.
	 * @return int[]|WP_Error
	 */
	private static function published_attachments( $course_id, array $snapshot ) {
		global $wpdb;
		$source_language = class_exists( 'IARF_LMS_Localization_Service' )
			? ( IARF_LMS_Localization_Service::normalize_language( (string) ( $snapshot['course']['source_language'] ?? '' ) ) ?: 'und' )
			: (string) ( $snapshot['course']['source_language'] ?? '' );
		$attachments     = array();
		foreach ( (array) ( $snapshot['structure']['pages'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$page_id   = (int) ( $entry['id'] ?? 0 );
			$body_hash = (string) ( $entry['body_hash'] ?? '' );
			$bodies    = array();
			if ( $page_id > 0 && '' !== $body_hash ) {
				$bodies[] = array( $source_language, $body_hash );
			}
			foreach ( (array) ( $entry['translations'] ?? array() ) as $translation ) {
				if ( is_array( $translation ) && '' !== (string) ( $translation['body_hash'] ?? '' ) ) {
					$bodies[] = array( (string) ( $translation['language'] ?? '' ), (string) $translation['body_hash'] );
				}
			}
			foreach ( $bodies as $body ) {
				list( $language, $hash ) = $body;
				if ( '' === $language || '' === $hash ) {
					continue;
				}
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Immutable published version.
				$body = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT body FROM %i WHERE course_id = %d AND page_id = %d AND language_code = %s AND body_hash = %s LIMIT 1',
						$wpdb->prefix . 'iarf_lms_page_versions',
						$course_id,
						$page_id,
						$language,
						$hash
					)
				);
				if ( ! empty( $wpdb->last_error ) ) {
					return new WP_Error( 'lms_course_figure_read_failed', 'The published text versions could not be read.', array( 'status' => 503, 'retryable' => true ) );
				}
				if ( ! is_string( $body ) ) {
					// The snapshot names a version that is not stored: never tell
					// learners the figure is gone because of a failed read.
					return new WP_Error(
						'lms_course_figure_version_missing',
						'A published text version named by the snapshot is missing.',
						array( 'status' => 503, 'retryable' => true, 'page_id' => $page_id, 'language' => $language )
					);
				}
				foreach ( IARF_LMS_Page_Figures::attachment_ids( $body ) as $attachment_id ) {
					$attachments[ (int) $attachment_id ] = true;
				}
			}
		}
		return array_keys( $attachments );
	}

	/**
	 * @param int    $course_id Course ID.
	 * @param string $role      Reference role.
	 * @return array<int,array>|WP_Error
	 */
	private static function references( $course_id, $role ) {
		global $wpdb;
		$wpdb->last_error = '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current registration.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, object_id FROM %i WHERE reference_type = %s AND reference_id = %d AND role = %s',
				$wpdb->prefix . 'iarf_media_references',
				IARF_LMS_Page_Figures::REFERENCE_TYPE,
				$course_id,
				$role
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) || ! is_array( $rows ) ) {
			return new WP_Error( 'lms_course_figure_read_failed', 'The course figure references could not be read.' );
		}
		return $rows;
	}
}
