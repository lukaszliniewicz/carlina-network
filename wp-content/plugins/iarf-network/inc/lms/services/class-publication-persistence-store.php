<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../../class-database-transaction-control.php';

/** Persists publication rows; callers own transactions and transport scheduling. */
final class IARF_LMS_Publication_Persistence_Store {
	/**
	 * Bound caller connection.
	 *
	 * @var object
	 */
	private $database;

	/**
	 * Bind persistence to the original caller connection.
	 *
	 * @param object|null $database Explicit connection, or the current WordPress connection.
	 */
	public function __construct( $database = null ) {
		global $wpdb;
		$this->database = null === $database ? $wpdb : $database;
	}

	/**
	 * Create and verify an immutable candidate inside the owned transaction.
	 *
	 * @param int    $course_id Course identity.
	 * @param int    $content_revision Current working revision.
	 * @param string $payload Exact encoded snapshot.
	 * @param int    $actor_user_id Explicit author principal.
	 * @return int|WP_Error Verified revision identity or finite failure.
	 */
	public function insert_candidate_revision( $course_id, $content_revision, $payload, $actor_user_id ) {
		return $this->insert_verified(
			'iarf_lms_course_revisions',
			array(
				'course_id'        => $course_id,
				'content_revision' => $content_revision,
				'revision_state'   => 'candidate',
				'payload'          => $payload,
				'checksum'         => hash( 'sha256', $payload ),
				'author_user_id'   => (int) $actor_user_id,
			),
			'publication_request'
		);
	}

	/**
	 * Verify each required ordered outbox row before admitting the next one.
	 *
	 * @param int      $course_id Course identity.
	 * @param object   $course Locked complete course.
	 * @param int      $revision_id Verified candidate identity.
	 * @param string[] $job_types Required ordered job types.
	 * @param string   $zoom_policy Selected Zoom preflight policy.
	 * @return int[]|WP_Error Verified outbox identities or finite failure.
	 */
	public function insert_required_jobs( $course_id, $course, $revision_id, array $job_types, $zoom_policy ) {
		$job_ids = array();
		foreach ( $job_types as $order => $job_type ) {
			$payload = wp_json_encode(
				array(
					'content_revision' => (int) $course->content_revision,
					'zoom_policy'      => $zoom_policy,
				)
			);
			$before  = wp_json_encode(
				array(
					'status'                => $course->status,
					'published_revision_id' => (int) $course->published_revision_id,
					'publication_state'     => $course->publication_state,
					'sync_state'            => $course->sync_state,
				)
			);
			if ( ! is_string( $payload ) || ! is_string( $before ) ) {
				return $this->failure( 'publication_request' );
			}
			$job_id = $this->insert_verified(
				'iarf_lms_sync_jobs',
				array(
					'course_id'       => $course_id,
					'revision_id'     => $revision_id,
					'job_type'        => $job_type,
					'job_order'       => (int) $order,
					'job_status'      => 'queued',
					'idempotency_key' => hash( 'sha256', implode( '|', array( $course_id, $revision_id, $course->content_revision, $job_type ) ) ),
					'payload'         => $payload,
					'before_state'    => $before,
					'next_attempt_at' => current_time( 'mysql', true ),
				),
				'publication_request'
			);
			if ( is_wp_error( $job_id ) ) {
				return $job_id;
			}
			$job_ids[] = $job_id;
		}
		return $job_ids;
	}

	/**
	 * Check one exact insert and all supplied fields through a current read.
	 *
	 * @param string                         $suffix Finite revision or job table.
	 * @param array<string, int|string|null> $data Exact supplied payload fields.
	 * @param string                         $family Finite caller error family.
	 * @return int|WP_Error Verified identity or finite failure.
	 */
	private function insert_verified( string $suffix, array $data, string $family ) {
		if ( true !== ( new IARF_Database_Transaction_Control( $this->database ) )->transaction_state() ) {
			return $this->failure( $family );
		}
		// The database would fill these in its own time zone, and every reader takes them for UTC.
		$now   = gmdate( 'Y-m-d H:i:s' );
		$data += 'iarf_lms_sync_jobs' === $suffix ? array( 'created_at' => $now, 'updated_at' => $now ) : array( 'created_at' => $now );

		$this->database->last_error = '';
		$result                     = $this->database->insert( $this->database->prefix . $suffix, $data );
		$id                         = $this->native_integer( $this->database->insert_id ?? null );
		if ( 1 !== $result || '' !== $this->database->last_error || null === $id || $id < 1 ) {
			return $this->failure( $family );
		}
		$row = $this->read_owned_row(
			'SELECT * FROM %i WHERE id = %d FOR UPDATE',
			array( $this->database->prefix . $suffix, $id ),
			$family
		);
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null === $row || $id !== $this->native_integer( $row['id'] ?? null ) ) {
			return $this->failure( $family );
		}
		foreach ( $data as $field => $value ) {
			if ( ! array_key_exists( $field, $row ) || ( is_int( $value ) ? $value !== $this->native_integer( $row[ $field ] ) : $value !== $row[ $field ] ) ) {
				return $this->failure( $family );
			}
		}
		return $id;
	}

	/**
	 * Distinguish clean absence from malformed or failed current reads.
	 *
	 * @param string                 $sql Fixed current-read format.
	 * @param array<int, int|string> $arguments Exact bindings.
	 * @param string                 $family Finite caller error family.
	 * @return array<string, mixed>|WP_Error|null Current plain row, clean absence, or failure.
	 */
	private function read_owned_row( string $sql, array $arguments, string $family ) {
		if ( true !== ( new IARF_Database_Transaction_Control( $this->database ) )->transaction_state() ) {
			return $this->failure( $family );
		}
		$this->database->last_error = '';
		$prepared                   = $this->database->prepare( $sql, $arguments );
		if ( ! is_string( $prepared ) || '' === $prepared || '' !== $this->database->last_error ) {
			return $this->failure( $family );
		}
		$this->database->last_error = '';
		$row                        = $this->database->get_row( $prepared, ARRAY_A );
		if ( '' !== $this->database->last_error || ! in_array( $this->database->num_rows ?? null, array( 0, 1 ), true ) ) {
			return $this->failure( $family );
		}
		if ( null === $row && 0 === $this->database->num_rows ) {
			return null;
		}
		if ( ! is_array( $row ) || 1 !== $this->database->num_rows ) {
			return $this->failure( $family );
		}
		foreach ( $row as $key => $value ) {
			if ( ! is_string( $key ) || ( null !== $value && ! is_string( $value ) && ! is_int( $value ) ) ) {
				return $this->failure( $family );
			}
		}
		return $row;
	}

	/**
	 * Accept only canonical nonnegative native integer scalars.
	 *
	 * @param mixed $value Native column or insert identity.
	 * @return int|null Canonical integer or malformed evidence.
	 */
	private function native_integer( $value ): ?int {
		if ( is_int( $value ) && $value >= 0 ) {
			return $value;
		}
		if ( is_string( $value ) && preg_match( '/^(?:0|[1-9][0-9]*)$/D', $value ) && (string) (int) $value === $value ) {
			return (int) $value;
		}
		return null;
	}

	/**
	 * Contain failures without returning database diagnostics.
	 *
	 * @param string $family Finite caller error family.
	 * @return WP_Error Fixed finite persistence failure.
	 */
	private function failure( string $family ): WP_Error {
		$message = 'baseline_revision' === $family ? 'The baseline publication revision could not be saved.' : 'Publication request could not be saved.';
		return new WP_Error( $family . '_failed', $message, array( 'status' => 500 ) );
	}

	/** Insert or find the deferred caption outbox row; scheduling remains with the caller. */
	public function insert_deferred_caption_sync_job( $course, $revision, $delay, $job_type, $job_order ) {
		$wpdb        = $this->database;
		$course_id   = (int) $course->id;
		$revision_id = (int) $revision->id;
		$key         = hash( 'sha256', implode( '|', array( $course_id, $revision_id, (int) $revision->content_revision, $job_type ) ) );
		$table       = $wpdb->prefix . 'iarf_lms_sync_jobs';
		$existing    = $wpdb->get_row( $wpdb->prepare( "SELECT id, job_status FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE idempotency_key = %s", $key ) );
		if ( $existing ) {
			return (int) $existing->id;
		}
		$data     = $this->deferred_caption_data( $course, $revision, $delay, $job_type, $job_order );
		$data    += array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
		$inserted = $wpdb->insert( $table, $data );
		if ( false === $inserted ) {
			$raced = $wpdb->get_row( $wpdb->prepare( "SELECT id, job_status FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE idempotency_key = %s", $key ) );
			if ( $raced ) {
				return (int) $raced->id;
			}
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Verify the promotion-owned outbox without rewriting postcommit recovery.
	 *
	 * @param object $course Locked course identity.
	 * @param object $revision Locked immutable revision identity.
	 * @param int    $delay Detached transport delay.
	 * @param string $job_type Fixed deferred caption job type.
	 * @param int    $job_order Fixed deferred order.
	 * @return int|WP_Error Current exact owned row or finite refusal.
	 */
	public function insert_owned_deferred_caption_sync_job( $course, $revision, $delay, $job_type, $job_order ) {
		global $wpdb;
		$family = 'caption_sync_queue';
		if ( $wpdb !== $this->database ) {
			return $this->failure( $family );
		}
		$data = $this->deferred_caption_data( $course, $revision, $delay, $job_type, $job_order );
		if ( ! is_string( $data['payload'] ) ) {
			return $this->failure( $family );
		}
		$row = $this->read_owned_row( 'SELECT * FROM %i WHERE idempotency_key = %s FOR UPDATE', array( $this->database->prefix . 'iarf_lms_sync_jobs', $data['idempotency_key'] ), $family );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( null !== $row ) {
			$id = $this->native_integer( $row['id'] ?? null );
			if ( null === $id || $id < 1 ) {
				return $this->failure( $family );
			}
			foreach ( $data as $field => $value ) {
				if ( ! array_key_exists( $field, $row ) || ( is_int( $value ) ? $value !== $this->native_integer( $row[ $field ] ) : $value !== $row[ $field ] ) ) {
					return $this->failure( $family );
				}
			}
			if ( $wpdb !== $this->database ) {
				return $this->failure( $family );
			}
			return $id;
		}
		$id = $this->insert_verified( 'iarf_lms_sync_jobs', $data, $family );
		if ( $wpdb !== $this->database ) {
			return $this->failure( $family );
		}
		return $id;
	}

	/**
	 * Build the same finite data for owned insertion and regular recovery.
	 *
	 * @param object $course Current course.
	 * @param object $revision Immutable revision.
	 * @param int    $delay Detached delay.
	 * @param string $job_type Fixed deferred job type.
	 * @param int    $job_order Fixed deferred order.
	 * @return array<string,int|string|false|null> Exact supplied outbox data.
	 */
	private function deferred_caption_data( $course, $revision, $delay, $job_type, $job_order ): array {
		$course_id   = (int) $course->id;
		$revision_id = (int) $revision->id;
		return array(
			'course_id'       => $course_id,
			'revision_id'     => $revision_id,
			'job_type'        => $job_type,
			'job_order'       => $job_order,
			'job_status'      => 'queued',
			'idempotency_key' => hash( 'sha256', implode( '|', array( $course_id, $revision_id, (int) $revision->content_revision, $job_type ) ) ),
			'payload'         => wp_json_encode(
				array(
					'content_revision'      => (int) $revision->content_revision,
					'published_revision_id' => $revision_id,
					'deferred_captions'     => true,
					'caption_sync'          => array(
						'status'   => 'pending',
						'provider' => 'youtube',
					),
				)
			),
			'before_state'    => null,
			'last_error'      => null,
			'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + max( 0, (int) $delay ) ),
		);
	}
}
