<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Preserve the prescribed contributor-service family filename.
/**
 * Transaction-local canonical contributor classification and profile admission.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-lms-connections.php';

/** Shared current profile facts; grants remain contributor-service policy. */
final class IARF_LMS_Contributor_Classification_Admission {
	/**
	 * Capture only the known canonical profiles before course/item locks.
	 *
	 * @param array<int,mixed> $known_ids Validated replacement author IDs.
	 * @return array<int,array<string,int|string>>|WP_Error
	 */
	public static function capture( array $known_ids ): array|WP_Error {
		global $wpdb;
		$unavailable = static function (): WP_Error {
			return new WP_Error( 'contributors_classification_unavailable', 'Course contributor classification is unavailable.', array( 'status' => 503 ) );
		};
		try {
			$active = is_callable( array( 'Free_Library_Transaction_State', 'is_active' ) )
				? call_user_func( array( 'Free_Library_Transaction_State', 'is_active' ), $wpdb )
				: IARF_LMS_Connections::network_transaction_state( $wpdb );
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( true !== $active ) {
			return $unavailable();
		}
		$ids = array();
		foreach ( $known_ids as $candidate ) {
			$id = self::unsigned_integer( $candidate );
			if ( null === $id || $id < 1 ) {
				return $unavailable();
			}
			$ids[ $id ] = $id;
		}
		if ( empty( $ids ) ) {
			return array();
		}
		ksort( $ids, SORT_NUMERIC );
		$table = $wpdb->prefix . 'free_library_authors';
		try {
			$wpdb->last_error = '';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current canonical profile engine admission cannot use cache.
			$engine      = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
			$query_error = self::read_query_error( $wpdb );
		} catch ( Throwable $error ) {
			return $unavailable();
		}
		if ( ! is_string( $query_error ) || '' !== $query_error || 'InnoDB' !== $engine ) {
			return $unavailable();
		}
		$profiles = array();
		foreach ( $ids as $id ) {
			try {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sorted shared current locks retain canonical profile inputs until caller completion.
				$row         = $wpdb->get_row( $wpdb->prepare( 'SELECT id, author_type, entity_type, network_user_id, name, slug, bio, override_bio, photo_path, override_photo FROM %i WHERE id=%d LOCK IN SHARE MODE', $table, $id ), ARRAY_A );
				$query_error = self::read_query_error( $wpdb );
			} catch ( Throwable $error ) {
				return $unavailable();
			}
			if ( ! is_string( $query_error ) || '' !== $query_error ) {
				return $unavailable();
			}
			if ( null === $row ) {
				return new WP_Error( 'contributors_classification_changed', 'Course contributor classification changed.', array( 'status' => 409 ) );
			}
			$profile = self::required_profile( $row, $id );
			if ( null === $profile ) {
				return $unavailable();
			}
			$profiles[ $id ] = $profile;
		}
		return $profiles;
	}

	/**
	 * Parse only complete echoed canonical classification facts.
	 *
	 * @param mixed $row Current canonical profile row.
	 * @param int   $expected_id Known positive canonical identity.
	 * @return array<string,int|string>|null
	 */
	public static function profile( $row, int $expected_id ): ?array {
		if ( $expected_id < 1 || ! is_array( $row ) ) {
			return null;
		}
		foreach ( array( 'id', 'author_type', 'entity_type', 'network_user_id' ) as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return null;
			}
		}
		$id   = self::unsigned_integer( $row['id'] );
		$link = null === $row['network_user_id'] ? 0 : self::unsigned_integer( $row['network_user_id'] );
		if ( $id !== $expected_id || ! is_string( $row['author_type'] ) || ! is_string( $row['entity_type'] ) || null === $link ) {
			return null;
		}
		return array(
			'id'              => $id,
			'author_type'     => $row['author_type'],
			'entity_type'     => $row['entity_type'],
			'network_user_id' => $link,
		);
	}

	/**
	 * Parse complete canonical author inputs for required roster formatting.
	 *
	 * @param mixed $row Current canonical profile row.
	 * @param int   $expected_id Known positive canonical identity.
	 * @return array<string,int|string>|null
	 */
	public static function required_profile( $row, int $expected_id ): ?array {
		$profile = self::profile( $row, $expected_id );
		if ( null === $profile ) {
			return null;
		}
		foreach ( array( 'name', 'slug', 'bio', 'override_bio', 'photo_path', 'override_photo' ) as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return null;
			}
		}
		foreach ( array( 'name', 'slug' ) as $field ) {
			if ( ! is_string( $row[ $field ] ) ) {
				return null;
			}
			$profile[ $field ] = $row[ $field ];
		}
		foreach ( array( 'bio', 'photo_path' ) as $field ) {
			if ( null !== $row[ $field ] && ! is_string( $row[ $field ] ) ) {
				return null;
			}
			$profile[ $field ] = $row[ $field ] ?? '';
		}
		foreach ( array( 'override_bio', 'override_photo' ) as $field ) {
			$value = null === $row[ $field ] ? 0 : self::unsigned_integer( $row[ $field ] );
			if ( null === $value ) {
				return null;
			}
			$profile[ $field ] = $value;
		}
		return $profile;
	}

	/**
	 * Read the actual mutable driver diagnostic without coercion.
	 *
	 * @param wpdb $database Current WordPress connection or finite fixture.
	 * @return mixed
	 */
	private static function read_query_error( $database ): mixed {
		return $database->last_error;
	}

	/**
	 * Preserve nonnegative integer representations within this PHP runtime.
	 *
	 * @param mixed $value Candidate scalar.
	 * @return int|null
	 */
	private static function unsigned_integer( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( ! is_string( $value ) || ! preg_match( '/^\d+$/D', $value ) ) {
			return null;
		}
		$digits = ltrim( $value, '0' );
		$limit  = (string) PHP_INT_MAX;
		if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
			return null;
		}
		return (int) $value;
	}
}
