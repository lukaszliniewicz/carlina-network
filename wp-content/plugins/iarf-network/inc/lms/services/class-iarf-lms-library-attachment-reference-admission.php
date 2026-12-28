<?php
/**
 * Transaction-local admission of prepared syllabus Library references.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Current identity and option membership proof; no delivery or policy grant. */
final class IARF_LMS_Library_Attachment_Reference_Admission {
	/**
	 * Retain shared current reference locks through the caller's transaction.
	 *
	 * @param array<string,mixed> $attachment Actual prepared attachment data.
	 * @param array<int,mixed>    $options Existing normalized option list.
	 * @return true|WP_Error
	 */
	public static function admit( array $attachment, array $options ): true|WP_Error {
		global $wpdb;

		if ( ! array_key_exists( 'library_item_id', $attachment ) || ! array_is_list( $options ) ) {
			return self::unavailable();
		}
		$primary_id = self::unsigned_integer( $attachment['library_item_id'] );
		if ( null === $primary_id ) {
			return self::unavailable();
		}
		$item_ids       = array();
		$version_ids    = array();
		$version_owners = array();
		if ( $primary_id > 0 ) {
			$item_ids[ $primary_id ] = $primary_id;
		}
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! array_key_exists( 'library_item_id', $option ) || ! array_key_exists( 'version_ids', $option )
				|| ! is_array( $option['version_ids'] ) || ! array_is_list( $option['version_ids'] ) ) {
				return self::unavailable();
			}
			$item_id = self::unsigned_integer( $option['library_item_id'] );
			if ( null === $item_id || $item_id < 1 ) {
				return self::unavailable();
			}
			$item_ids[ $item_id ] = $item_id;
			foreach ( $option['version_ids'] as $candidate ) {
				$version_id = self::unsigned_integer( $candidate );
				if ( null === $version_id || $version_id < 1 ) {
					return self::unavailable();
				}
				$version_ids[ $version_id ]                = $version_id;
				$version_owners[ $version_id ][ $item_id ] = true;
			}
		}
		if ( empty( $item_ids ) && empty( $version_ids ) ) {
			return true;
		}
		ksort( $item_ids, SORT_NUMERIC );
		ksort( $version_ids, SORT_NUMERIC );
		try {
			if ( ! is_callable( array( 'Free_Library_Transaction_State', 'is_active' ) ) || true !== call_user_func( array( 'Free_Library_Transaction_State', 'is_active' ), $wpdb ) ) {
				return self::unavailable();
			}
		} catch ( Throwable $error ) {
			return self::unavailable();
		}
		$items_table    = $wpdb->prefix . 'free_library_items';
		$versions_table = $wpdb->prefix . 'free_library_item_versions';
		foreach ( array(
			$items_table    => $item_ids,
			$versions_table => $version_ids,
		) as $table => $ids ) {
			if ( empty( $ids ) ) {
				continue;
			}
			try {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consumed canonical table engine readiness must be current and uncached.
				$engine      = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
				$query_error = self::read_query_error( $wpdb );
			} catch ( Throwable $error ) {
				return self::unavailable();
			}
			if ( ! is_string( $query_error ) || '' !== $query_error || 'InnoDB' !== $engine ) {
				return self::unavailable();
			}
		}
		foreach ( $item_ids as $item_id ) {
			try {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sorted shared current identity locks remain owned by the caller until completion.
				$row         = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM %i WHERE id=%d LOCK IN SHARE MODE', $items_table, $item_id ), ARRAY_A );
				$query_error = self::read_query_error( $wpdb );
			} catch ( Throwable $error ) {
				return self::unavailable();
			}
			if ( ! is_string( $query_error ) || '' !== $query_error ) {
				return self::unavailable();
			}
			if ( null === $row ) {
				return self::changed();
			}
			if ( ! is_array( $row ) || ! array_key_exists( 'id', $row ) || self::unsigned_integer( $row['id'] ) !== $item_id ) {
				return self::unavailable();
			}
		}
		foreach ( $version_ids as $version_id ) {
			try {
				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Shared current version locks protect existence and explicit option membership through caller completion.
				$row         = $wpdb->get_row( $wpdb->prepare( 'SELECT id,item_id FROM %i WHERE id=%d LOCK IN SHARE MODE', $versions_table, $version_id ), ARRAY_A );
				$query_error = self::read_query_error( $wpdb );
			} catch ( Throwable $error ) {
				return self::unavailable();
			}
			if ( ! is_string( $query_error ) || '' !== $query_error ) {
				return self::unavailable();
			}
			if ( null === $row ) {
				return self::changed();
			}
			if ( ! is_array( $row ) || ! array_key_exists( 'id', $row ) || ! array_key_exists( 'item_id', $row ) || self::unsigned_integer( $row['id'] ) !== $version_id ) {
				return self::unavailable();
			}
			$owner_id = self::unsigned_integer( $row['item_id'] );
			if ( null === $owner_id || $owner_id < 1 ) {
				return self::unavailable();
			}
			foreach ( $version_owners[ $version_id ] ?? array() as $expected_id => $required ) {
				if ( $owner_id !== $expected_id ) {
					return self::changed();
				}
			}
		}
		return true;
	}

	/**
	 * Read the mutable driver diagnostic without trusting a declared scalar type.
	 *
	 * @param wpdb $database Current caller connection or finite fixture.
	 * @return mixed
	 */
	private static function read_query_error( $database ): mixed {
		return $database->last_error;
	}

	/**
	 * Accept only nonnegative integers or complete decimal strings without overflow.
	 *
	 * @param mixed $value Candidate canonical scalar.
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

	/**
	 * Produce a finite changed-reference failure without reference details.
	 *
	 * @return WP_Error
	 */
	private static function changed(): WP_Error {
		return new WP_Error( 'syllabus_library_reference_changed', 'Course material Library references changed.', array( 'status' => 409 ) );
	}

	/**
	 * Produce a finite unavailable-proof failure without reference details.
	 *
	 * @return WP_Error
	 */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'syllabus_library_reference_unavailable', 'Course material Library references are unavailable.', array( 'status' => 503 ) );
	}
}
