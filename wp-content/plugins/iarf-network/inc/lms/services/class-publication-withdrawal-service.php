<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the established LMS service filename convention.
/**
 * Atomic withdrawal of the working course and its retained Library projection.
 *
 * @package IARFNetwork
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-course-lifecycle-transaction.php';
require_once __DIR__ . '/class-course-publication-integration-service.php';

/** Own one database-only withdrawal; effects belong to the public publisher. */
final class IARF_LMS_Publication_Withdrawal_Service {
	/**
	 * WordPress database connection.
	 *
	 * @var object
	 */
	private $database;

	/**
	 * Bind the caller connection without doing any work.
	 *
	 * @param object $database WordPress database connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Retain the immutable published revision while withdrawing the live course.
	 *
	 * @param int $course_id Current course.
	 * @param int $expected_revision Current working revision.
	 * @param int $actor_user_id Explicit current principal.
	 * @return array{success:true,status:string,publication_state:string,content_revision:int,published_revision:int}|WP_Error Finite result.
	 * @throws RuntimeException Internal guard failures are caught by this boundary.
	 */
	public function withdraw( int $course_id, int $expected_revision, int $actor_user_id ) {
		if ( $course_id < 1 || $expected_revision < 1 || PHP_INT_MAX === $expected_revision || $actor_user_id < 1 ) {
			return $this->error( 'course_withdrawal_invalid', 400 );
		}
		if ( get_current_user_id() !== $actor_user_id ) {
			return $this->error( 'course_withdrawal_actor_mismatch', 403 );
		}
		$transaction = new IARF_LMS_Course_Lifecycle_Transaction( $this->database );
		try {
			$started = $transaction->start( 'withdraw_publication' );
		} catch ( Throwable $error ) {
			return $this->unknown();
		}
		if ( is_wp_error( $started ) ) {
			return $started;
		}
		$control          = new IARF_Database_Transaction_Control( $this->database );
		$commit_attempted = false;
		$failure          = $this->error( 'course_withdrawal_failed', 500 );
		try {
			$course = $this->course( $course_id );
			if ( is_wp_error( $course ) ) {
				$failure = $course;
				throw new RuntimeException();
			}
			if ( $expected_revision !== $this->positive_id( $course->content_revision ) ) {
				$failure = $this->error( 'course_revision_conflict', 409 );
				throw new RuntimeException();
			}
			$published = $this->positive_id( $course->published_revision_id );
			if ( 'published' !== $course->status || $published < 1 ) {
				$failure = $this->error( 'course_not_published', 409 );
				throw new RuntimeException();
			}
			$this->active( $control );
			$candidates = $this->read(
				'SELECT id FROM %i WHERE course_id = %d AND revision_state = %s ORDER BY id DESC LIMIT 1 FOR UPDATE',
				array( $this->database->prefix . 'iarf_lms_course_revisions', $course_id, 'candidate' )
			);
			if ( count( $candidates ) > 1 || ( $candidates && $this->positive_id( $candidates[0]->id ?? null ) < 1 ) ) {
				throw new RuntimeException();
			}
			if ( $candidates ) {
				$failure = $this->error( 'publication_candidate_active', 409 );
				throw new RuntimeException();
			}
			$this->active( $control );
			if ( ! IARF_LMS_Access_Policy::can_manage( $course, $actor_user_id ) || get_current_user_id() !== $actor_user_id ) {
				$failure = $this->error( 'rest_forbidden', 403 );
				throw new RuntimeException();
			}
			$root = $this->nonnegative_id( $course->library_item_id );
			if ( 'linked' !== $course->library_sync_mode && $root > 0 ) {
				$projection_class = $this->projection_class();
				if ( ! class_exists( $projection_class ) || ! method_exists( $projection_class, 'withdraw_projection' ) ) {
					$failure = $this->error( 'library_withdrawal_unavailable', 503 );
					throw new RuntimeException();
				}
				$this->active( $control );
				$hidden = ( new $projection_class() )->withdraw_projection( $course_id, $published, $root );
				if ( is_wp_error( $hidden ) ) {
					$failure = $hidden;
					throw new RuntimeException();
				}
				if ( ! is_array( $hidden ) || $root !== $this->positive_id( $hidden['root_item_id'] ?? null ) || $this->positive_id( $hidden['content_revision'] ?? null ) < 1 ) {
					throw new RuntimeException();
				}
			}
			$this->active( $control );
			$this->write(
				"UPDATE %i SET status = 'draft', publication_state = 'draft', sync_state = 'idle', content_revision = content_revision + 1, updated_at = UTC_TIMESTAMP() WHERE id = %d AND status = 'published' AND content_revision = %d AND published_revision_id = %d",
				array( $this->database->prefix . 'iarf_lms_courses', $course_id, $expected_revision, $published ),
				true
			);
			$this->active( $control );
			$this->write(
				"UPDATE %i SET workflow_status = 'approved', published_at = NULL, updated_at = UTC_TIMESTAMP() WHERE course_id = %d AND workflow_status = 'published'",
				array( $this->database->prefix . 'iarf_lms_localizations', $course_id )
			);
			$this->active( $control );
			$this->write(
				"UPDATE %i SET workflow_status = 'approved', updated_at = UTC_TIMESTAMP() WHERE course_id = %d AND workflow_status = 'published'",
				array( $this->database->prefix . 'iarf_lms_course_languages', $course_id )
			);
			$this->active( $control );
			if ( false === IARF_LMS_Course_Publication_Integration_Service::hide_course_sessions( $this->database, $course_id ) ) {
				throw new RuntimeException();
			}
			$this->active( $control );
			$current = $this->course( $course_id );
			if ( is_wp_error( $current ) || 'draft' !== $current->status || 'draft' !== ( $current->publication_state ?? null ) || 'idle' !== ( $current->sync_state ?? null ) || $expected_revision + 1 !== $this->positive_id( $current->content_revision ) || $published !== $this->positive_id( $current->published_revision_id ) || $root !== $this->nonnegative_id( $current->library_item_id ) || $course->library_sync_mode !== $current->library_sync_mode ) {
				throw new RuntimeException();
			}
			foreach ( array( 'iarf_lms_localizations', 'iarf_lms_course_languages' ) as $suffix ) {
				$this->active( $control );
				$remaining = $this->read( 'SELECT id FROM %i WHERE course_id = %d AND workflow_status = %s LIMIT 1 FOR UPDATE', array( $this->database->prefix . $suffix, $course_id, 'published' ) );
				if ( $remaining ) {
					throw new RuntimeException();
				}
			}
			$this->active( $control );
			$commit_attempted = true;
			if ( ! $transaction->commit() ) {
				return $this->unknown();
			}
			return array(
				'success'            => true,
				'status'             => 'draft',
				'publication_state'  => 'draft',
				'content_revision'   => $expected_revision + 1,
				'published_revision' => $published,
			);
		} catch ( Throwable $error ) {
			// A lost COMMIT acknowledgement is not permission to compensate.
			if ( $commit_attempted ) {
				return $this->unknown();
			}
			if ( true !== $control->transaction_state() || ! $transaction->rollback() ) {
				return $this->unknown();
			}
			return $failure;
		}
	}

	/**
	 * Resolve an independently installed API, whose method and result are untrusted.
	 *
	 * @return string External provider class name, not a current-source type promise.
	 */
	private function projection_class(): string {
		return 'Free_Library_LMS_Projection_Service';
	}

	/**
	 * Read and validate one locked current course.
	 *
	 * @param int $course_id Exact current course.
	 * @return stdClass|WP_Error Checked native row.
	 * @throws RuntimeException When native evidence cannot be proved.
	 */
	private function course( int $course_id ) {
		$rows = $this->read( 'SELECT * FROM %i WHERE id = %d LIMIT 2 FOR UPDATE', array( $this->database->prefix . 'iarf_lms_courses', $course_id ) );
		if ( ! $rows ) {
			return $this->error( 'course_not_found', 404 );
		}
		if ( 1 !== count( $rows ) ) {
			throw new RuntimeException();
		}
		$row = $rows[0];
		if ( $course_id !== $this->positive_id( $row->id ?? null ) || $this->positive_id( $row->content_revision ?? null ) < 1 || $this->nonnegative_id( $row->published_revision_id ?? null ) < 0 || $this->nonnegative_id( $row->library_item_id ?? null ) < 0 || ! in_array( $row->status ?? null, array( 'draft', 'published', 'archived' ), true ) || ! in_array( $row->library_sync_mode ?? null, array( 'owned', 'linked' ), true ) ) {
			throw new RuntimeException();
		}
		return $row;
	}

	/**
	 * Capture native count, row envelope and diagnostic before a state probe.
	 *
	 * @param string                $sql Fixed prepared query.
	 * @param array<int,int|string> $arguments Prepared values and internal identifiers.
	 * @return stdClass[] Native rows.
	 * @throws RuntimeException When native evidence cannot be proved.
	 */
	private function read( string $sql, array $arguments ): array {
		$result = $this->execute( $sql, $arguments );
		$rows   = $this->database->last_result ?? null;
		if ( ! is_int( $result ) || $result < 0 || ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > 2 || count( $rows ) !== $result ) {
			throw new RuntimeException();
		}
		foreach ( $rows as $row ) {
			if ( ! $row instanceof stdClass || stdClass::class !== get_class( $row ) ) {
				throw new RuntimeException();
			}
		}
		return $rows;
	}

	/**
	 * Require a valid native affected-row result.
	 *
	 * @param string                $sql Fixed write query.
	 * @param array<int,int|string> $arguments Prepared values and internal identifiers.
	 * @param bool                  $exact_one Whether the CAS requires exactly one affected row.
	 * @return void
	 * @throws RuntimeException When native evidence cannot be proved.
	 */
	private function write( string $sql, array $arguments, bool $exact_one = false ): void {
		$result = $this->execute( $sql, $arguments );
		if ( ! is_int( $result ) || $result < 0 || ( $exact_one && 1 !== $result ) ) {
			throw new RuntimeException();
		}
	}

	/**
	 * Prepare and execute one statement with a clean native diagnostic.
	 *
	 * @phpstan-impure
	 * @param string                $sql Fixed query with placeholders.
	 * @param array<int,int|string> $arguments Prepared values and internal identifiers.
	 * @return mixed Native result.
	 * @throws RuntimeException When native evidence cannot be proved.
	 */
	private function execute( string $sql, array $arguments ) {
		$this->database->last_error = '';
		$prepared                   = $this->database->prepare( $sql, $arguments );
		if ( ! is_string( $prepared ) || '' !== ( $this->database->last_error ?? null ) ) {
			throw new RuntimeException();
		}
		$this->database->last_error = '';
		$result                     = $this->database->query( $prepared );
		if ( '' !== ( $this->database->last_error ?? null ) ) {
			throw new RuntimeException();
		}
		return $result;
	}

	/**
	 * Reprove the current owned active scope.
	 *
	 * @param IARF_Database_Transaction_Control $control Existing scope observer.
	 * @return void
	 * @throws RuntimeException When native evidence cannot be proved.
	 */
	private function active( IARF_Database_Transaction_Control $control ): void {
		if ( true !== $control->transaction_state() ) {
			throw new RuntimeException();
		}
	}

	/**
	 * Validate the canonical native identifier.
	 *
	 * @param mixed $value Native identifier.
	 * @return int Positive canonical value or zero.
	 */
	private function positive_id( $value ): int {
		$value = $this->nonnegative_id( $value );
		return $value > 0 ? $value : 0;
	}

	/**
	 * Validate the canonical native identifier.
	 *
	 * @param mixed $value Native identifier.
	 * @return int Canonical value or negative sentinel.
	 */
	private function nonnegative_id( $value ): int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : -1;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A(?:0|[1-9][0-9]*)\z/', $value ) || (string) (int) $value !== $value ) {
			return -1;
		}
		return (int) $value;
	}

	/**
	 * Build a finite public failure.
	 *
	 * @param string $code Finite failure code.
	 * @param int    $status REST status.
	 * @return WP_Error
	 */
	private function error( string $code, int $status ): WP_Error {
		return new WP_Error( $code, 'The course could not be withdrawn safely.', array( 'status' => $status ) );
	}

	/**
	 * Unknown durability requires current-state inspection.
	 *
	 * @return WP_Error
	 */
	private function unknown(): WP_Error {
		return new WP_Error(
			'course_withdrawal_failed',
			'The course withdrawal outcome could not be verified.',
			array(
				'status'  => 500,
				'outcome' => 'unknown',
			)
		);
	}
}
