<?php
/**
 * Current Library ownership and content authority for canonical media adoption.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../../class-database-transaction-control.php';
require_once __DIR__ . '/class-access-policy.php';

/** Read-only admission inside the media writer's owned transaction. */
final class IARF_LMS_Media_Adoption_Admission {
	/**
	 * Exact caller-owned connection.
	 *
	 * @var wpdb
	 */
	private object $database;

	/**
	 * Bind the writer's connection without acquiring transaction ownership.
	 *
	 * @param wpdb $database Caller-owned connection.
	 */
	public function __construct( $database ) {
		$this->database = $database;
	}

	/**
	 * Lock items before versions, then reprove discovered ownership.
	 *
	 * Run before the course lock. Discovery may see a consistent-read snapshot;
	 * locking reads must see current facts. Never lock an unexpected new owner
	 * after a version: abort instead, preserving the shared item/version order.
	 * Provider-only drafts still require no Library installation.
	 *
	 * @param mixed $sources Existing media-save source payload.
	 * @return array<int,array{version:array<string,mixed>,item:array<string,mixed>|null}>|WP_Error
	 */
	public function lock_versions( $sources ): array|WP_Error {
		$ids = array();
		foreach ( (array) $sources as $source ) {
			$source = (array) $source;
			$id     = max( 0, (int) ( $source['library_version_id'] ?? 0 ) );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		if ( empty( $ids ) ) {
			return array();
		}
		ksort( $ids, SORT_NUMERIC );
		try {
			if ( true !== ( new IARF_Database_Transaction_Control( $this->database ) )->transaction_state() ) {
				return self::unavailable();
			}
			$owners = array();
			$items  = array();
			foreach ( $ids as $id ) {
				$row = $this->read( 'SELECT id,item_id FROM %i WHERE id=%d', $this->database->prefix . 'free_library_item_versions', $id );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				if ( null === $row ) {
					return new WP_Error( 'library_version_not_found', 'Referenced Library version not found.', array( 'status' => 404 ) );
				}
				$owner = self::unsigned_integer( $row['item_id'] ?? null );
				if ( self::unsigned_integer( $row['id'] ?? null ) !== $id || null === $owner ) {
					return self::unavailable();
				}
				$owners[ $id ] = $owner;
				if ( $owner > 0 ) {
					$items[ $owner ] = null;
				}
			}
			ksort( $items, SORT_NUMERIC );
			foreach ( $items as $id => $unused ) {
				$row = $this->read( 'SELECT * FROM %i WHERE id=%d LOCK IN SHARE MODE', $this->database->prefix . 'free_library_items', $id );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				if ( null === $row ) {
					return self::changed();
				}
				if ( self::unsigned_integer( $row['id'] ?? null ) !== $id || null === self::unsigned_integer( $row['author_id'] ?? null ) || ! array_key_exists( 'visibility', $row ) || ! array_key_exists( 'access_level', $row ) || ! array_key_exists( 'extra_data', $row ) || ! array_key_exists( 'lms_mode', $row ) ) {
					return self::unavailable();
				}
				$items[ $id ] = $row;
			}
			$held = array();
			foreach ( $ids as $id ) {
				$row = $this->read( 'SELECT * FROM %i WHERE id=%d LOCK IN SHARE MODE', $this->database->prefix . 'free_library_item_versions', $id );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				if ( null === $row ) {
					return self::changed();
				}
				$owner = self::unsigned_integer( $row['item_id'] ?? null );
				if ( self::unsigned_integer( $row['id'] ?? null ) !== $id || null === $owner || null === self::unsigned_integer( $row['author_id'] ?? null ) ) {
					return self::unavailable();
				}
				if ( $owners[ $id ] !== $owner ) {
					return self::changed();
				}
				$held[ $id ] = array(
					'version' => $row,
					'item'    => $owner > 0 ? $items[ $owner ] : null,
				);
			}
			return $held;
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
	}

	/**
	 * Prove current authority after the writer locks the expected course revision.
	 *
	 * Attached versions always use their real item's Library content policy.
	 * Unattached uploads use creator/editor authority or an existing same-course
	 * pin plus current course-management authority. Claims, including their old
	 * revision, are provenance and never serialized permission grants.
	 *
	 * @param int                                                                         $course_id Current course.
	 * @param array<int,array{version:array<string,mixed>,item:array<string,mixed>|null}> $held Locked canonical facts from lock_versions().
	 * @param int                                                                         $actor_user_id Explicit current principal.
	 * @return true|WP_Error
	 */
	public function authorize( int $course_id, array $held, int $actor_user_id ): true|WP_Error {
		if ( empty( $held ) ) {
			return true;
		}
		try {
			if ( true !== ( new IARF_Database_Transaction_Control( $this->database ) )->transaction_state() ) {
				return self::unavailable();
			}
			if ( $actor_user_id < 1 || get_current_user_id() !== $actor_user_id ) {
				return self::forbidden();
			}
			$course = $this->read( 'SELECT * FROM %i WHERE id=%d LOCK IN SHARE MODE', $this->database->prefix . 'iarf_lms_courses', $course_id );
			if ( is_wp_error( $course ) || null === $course || self::unsigned_integer( $course['id'] ?? null ) !== $course_id ) {
				return self::unavailable();
			}
			if ( ! IARF_LMS_Access_Policy::can_manage( (object) $course, $actor_user_id ) ) {
				return self::forbidden();
			}
			foreach ( $held as $id => $facts ) {
				if ( null !== $facts['item'] ) {
					if ( ! class_exists( 'Free_Library_Policy_Service', false ) ) {
						return self::unavailable();
					}
					$this->database->last_error = '';
					$decision                   = $this->policy_decision( $facts['item'] );
					if ( '' !== $this->driver_error() || ! is_array( $decision ) || 1 !== ( $decision['schema_version'] ?? null ) || 'content.read' !== ( $decision['operation'] ?? null ) || 'item' !== ( $decision['subject']['kind'] ?? null ) || ( $decision['subject']['id'] ?? null ) !== (int) $facts['item']['id'] || 'wp_user' !== ( $decision['principal']['kind'] ?? null ) || 'canonical_policy_service.item_access' !== ( $decision['authority'] ?? null ) || ! is_bool( $decision['allowed'] ?? null ) || get_current_user_id() !== $actor_user_id ) {
						return self::unavailable();
					}
					if ( true !== $decision['allowed'] ) {
						return self::forbidden();
					}
					continue;
				}
				if ( self::unsigned_integer( $facts['version']['author_id'] ) === $actor_user_id ) {
					continue;
				}
				if ( function_exists( 'free_library_is_editor_or_admin' ) && true === free_library_is_editor_or_admin( $actor_user_id ) ) {
					continue;
				}
				$pin = $this->read( 'SELECT s.id AS source_id,t.id AS track_id,t.course_id,s.library_version_id FROM %i s INNER JOIN %i t ON t.id=s.track_id WHERE t.course_id=%d AND s.library_version_id=%d LIMIT 1 LOCK IN SHARE MODE', $this->database->prefix . 'iarf_lms_media_sources', $this->database->prefix . 'iarf_lms_media_tracks', $course_id, $id );
				if ( is_wp_error( $pin ) ) {
					return $pin;
				}
				if ( null === $pin ) {
					return self::forbidden();
				}
				if ( self::unsigned_integer( $pin['source_id'] ?? null ) < 1 || self::unsigned_integer( $pin['track_id'] ?? null ) < 1 || self::unsigned_integer( $pin['course_id'] ?? null ) !== $course_id || self::unsigned_integer( $pin['library_version_id'] ?? null ) !== $id ) {
					return self::unavailable();
				}
			}
			return get_current_user_id() === $actor_user_id ? true : self::unavailable();
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
	}

	/**
	 * Read one native row, rejecting failed or malformed database envelopes.
	 *
	 * @param string $sql Fixed prepared SQL.
	 * @param mixed  ...$args Fixed values and identifiers.
	 * @return array<string,mixed>|null|WP_Error
	 */
	private function read( string $sql, ...$args ): array|null|WP_Error {
		$this->database->last_error = '';
		$prepared                   = $this->database->prepare( $sql, $args );
		if ( ! is_string( $prepared ) || '' !== $this->driver_error() ) {
			return self::unavailable();
		}
		$row   = $this->driver_row( $prepared );
		$count = $this->driver_count();
		return '' === $this->driver_error() && ( null === $row ? 0 === $count : is_array( $row ) && 1 === $count ) ? $row : self::unavailable();
	}

	/**
	 * Validate the optional provider's runtime envelope at its caller boundary.
	 *
	 * @phpstan-impure
	 * @param array<string,mixed> $item Locked real Library item.
	 * @return mixed Untrusted provider result.
	 */
	private function policy_decision( array $item ): mixed {
		return Free_Library_Policy_Service::decide_item_content_read( (object) $item );
	}

	/**
	 * Read the native row before trusting its declared envelope.
	 *
	 * @phpstan-impure
	 * @param string $sql Prepared SQL.
	 * @return mixed Mutable driver result.
	 */
	private function driver_row( string $sql ): mixed {
		return $this->database->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- read() prepares fixed SQL immediately before this boundary.
	}

	/**
	 * Read the native count before trusting its declared scalar.
	 *
	 * @return mixed Mutable driver count.
	 */
	private function driver_count(): mixed {
		return $this->database->num_rows;
	}

	/**
	 * Observe diagnostics after each native operation or policy read.
	 *
	 * @return mixed Mutable driver diagnostic.
	 */
	private function driver_error(): mixed {
		return $this->database->last_error;
	}

	/**
	 * Accept only exact native unsigned integer identities, without coercion.
	 *
	 * @param mixed $value Native field.
	 * @return int|null Valid identity or malformed input.
	 */
	private static function unsigned_integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/\A(?:0|[1-9][0-9]*)\z/', $value ) || (string) (int) $value !== $value ) {
			return null;
		}
		return (int) $value;
	}

	/**
	 * Current authority could not be proved.
	 *
	 * @return WP_Error Finite redacted refusal.
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'library_media_adoption_unavailable', 'Library media authority could not be verified.', array( 'status' => 503 ) );
	}

	/**
	 * Current principal cannot adopt the referenced content.
	 *
	 * @return WP_Error Finite redacted refusal.
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'library_media_adoption_forbidden', 'You cannot attach this Library media to the course.', array( 'status' => 403 ) );
	}

	/**
	 * Canonical ownership changed before its lock.
	 *
	 * @return WP_Error Finite redacted refusal.
	 */
	private static function changed(): WP_Error {
		return new WP_Error( 'library_media_adoption_conflict', 'Library media ownership changed. Reload before saving.', array( 'status' => 409 ) );
	}
}
