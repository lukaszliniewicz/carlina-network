<?php
// phpcs:ignoreFile WordPress.Files.FileName.InvalidClassFileName -- The assigned implementation contract fixes this path.

/**
 * Safe, immutable source identities for LMS Calendar images.
 *
 * @package IARF_Network
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Freeze only safe, canonical LMS Calendar image source identities. */
final class IARF_LMS_Calendar_Image_Intent {
	/**
	 * Capture image identities for root syllabus items.
	 *
	 * @param array<string,mixed> $course   Current course row.
	 * @param array<int,mixed>    $syllabus Current syllabus rows.
	 * @return array<int,string> Identities keyed by root syllabus ID. Items
	 *                              without a safe image identity are omitted.
	 */
	public static function snapshot( array $course, array $syllabus ): array {
		$intents = array();
		foreach ( $syllabus as $row ) {
			if ( ! is_array( $row ) || 0 !== self::zero_or_positive_id( $row['parent_id'] ?? null ) ) {
				continue;
			}

			$item_id = self::positive_id( $row['id'] ?? null );
			if ( null === $item_id ) {
				continue;
			}

			$identity = self::derive_identity( $course, $row );
			if ( '' !== $identity ) {
				$intents[ $item_id ] = $identity;
			}
		}

		ksort( $intents, SORT_NUMERIC );
		return $intents;
	}

	/**
	 * Read a frozen identity, or best-effort derive it for a legacy snapshot.
	 *
	 * A legacy snapshot has no evidence of the bytes that existed when it was
	 * first published. Deriving from its old attachment IDs can only compare
	 * against the media currently associated with those IDs.
	 *
	 * @param array<string,mixed>      $course   Snapshot course row.
	 * @param array<string,mixed>      $item     Snapshot syllabus row.
	 * @param array<string,mixed>|null $snapshot Complete immutable snapshot, when available.
	 * @return string Safe source identity, or an empty string when unavailable.
	 */
	public static function for_item( array $course, array $item, ?array $snapshot = null ): string {
		if ( null !== $snapshot && array_key_exists( 'calendar_image_intents', $snapshot ) ) {
			$stored  = $snapshot['calendar_image_intents'];
			$item_id = self::positive_id( $item['id'] ?? null );
			if ( ! is_array( $stored ) || null === $item_id ) {
				return '';
			}

			$key = (string) $item_id;
			if ( ! array_key_exists( $key, $stored ) && ! array_key_exists( $item_id, $stored ) ) {
				return '';
			}

			$identity = $stored[ $key ] ?? $stored[ $item_id ] ?? null;
			return is_string( $identity ) && self::is_safe_identity( $identity ) ? $identity : '';
		}

		// Legacy snapshots cannot prove historic bytes for a reused attachment ID.
		return self::derive_identity( $course, $item );
	}

	/**
	 * Resolve the selected image intent from immutable course and item rows.
	 *
	 * @param array<string,mixed> $course Course row.
	 * @param array<string,mixed> $item   Syllabus row.
	 */
	private static function derive_identity( array $course, array $item ): string {
		$item_attachment_id = self::positive_id( $item['image_attachment_id'] ?? null );
		if ( null !== $item_attachment_id ) {
			$identity = self::attachment_identity( $item_attachment_id );
			if ( is_string( $identity ) ) {
				return $identity;
			}
			if ( false === $identity ) {
				return '';
			}
		}

		$course_attachment_id = self::positive_id( $course['image_attachment_id'] ?? null );
		if ( null !== $course_attachment_id ) {
			$identity = self::attachment_identity( $course_attachment_id );
			if ( is_string( $identity ) ) {
				return $identity;
			}
			if ( false === $identity ) {
				return '';
			}
		}

		return self::legacy_projection_identity( $course, $item );
	}

	/**
	 * Resolve an attachment as Network-owned or ordinary native media.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string|null|false Identity, an unsupported native image, or a
	 *                             fail-closed Network registry result.
	 */
	private static function attachment_identity( int $attachment_id ) {
		$registry = self::current_network_registry_row( $attachment_id );
		if ( null === $registry['rows'] ) {
			return false;
		}
		if ( count( $registry['rows'] ) > 1 ) {
			return false;
		}
		if ( 1 === count( $registry['rows'] ) ) {
			return self::network_identity_from_row( $registry['rows'][0], $attachment_id );
		}

		$network_marker = self::network_attachment_marker( $attachment_id );
		if ( null === $network_marker || true === $network_marker ) {
			return false;
		}

		return self::native_identity( $attachment_id );
	}

	/**
	 * Read the uncached registry owner row so duplicate attachment ownership is
	 * observable rather than silently choosing the registry's first match.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{rows:?array<int,array<string,mixed>>} At most two matching rows;
	 *                                                   null rows signal a query failure.
	 */
	private static function current_network_registry_row( int $attachment_id ): array {
		if ( ! class_exists( 'IARF_Media_Registry' ) ) {
			return array( 'rows' => array() );
		}

		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array( 'rows' => null );
		}

		$table = (string) $wpdb->prefix . 'iarf_media_objects';
		try {
			$query = $wpdb->prepare(
				'SELECT * FROM %i WHERE legacy_attachment_id = %d ORDER BY id ASC LIMIT 2',
				$table,
				$attachment_id
			);
			if ( ! is_string( $query ) || '' === $query ) {
				return array( 'rows' => null );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- This uncached current-row read detects duplicate owners and uses the prepared statement above.
			$rows = $wpdb->get_results( $query, defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A' );
		} catch ( Throwable $error ) {
			return array( 'rows' => null );
		}

		if ( ! is_array( $rows ) || ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) ) {
			return array( 'rows' => null );
		}

		$normalized = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return array( 'rows' => null );
			}
			$normalized[] = $row;
		}

		return array( 'rows' => $normalized );
	}

	/**
	 * Validate and serialize a current Network registry row.
	 *
	 * @param array<string,mixed> $row            Registry row.
	 * @param int                 $attachment_id Requested legacy attachment ID.
	 */
	private static function network_identity_from_row( array $row, int $attachment_id ): string {
		$row_attachment_id = self::positive_id( $row['legacy_attachment_id'] ?? null );
		$object_id         = self::positive_id( $row['id'] ?? null );
		$source_generation = self::positive_id( $row['source_generation'] ?? null );
		$uuid              = strtolower( (string) ( $row['uuid'] ?? '' ) );
		$checksum          = strtolower( (string) ( $row['checksum_sha256'] ?? '' ) );
		if ( $attachment_id !== $row_attachment_id || null === $object_id || null === $source_generation
			|| ! preg_match( '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/D', $uuid )
			|| ! preg_match( '/\A[a-f0-9]{64}\z/D', $checksum ) ) {
			return '';
		}

		return 'network:' . $uuid . ':' . $source_generation . ':' . $checksum;
	}

	/**
	 * Return true for Network ownership, false for native, and null when unknown.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	private static function network_attachment_marker( int $attachment_id ): ?bool {
		if ( function_exists( 'iarf_is_network_app_media_attachment' ) ) {
			try {
				if ( iarf_is_network_app_media_attachment( $attachment_id ) ) {
					return true;
				}
			} catch ( Throwable $error ) {
				return null;
			}
		}

		if ( ! function_exists( 'get_post_meta' ) ) {
			return null;
		}
		if ( get_post_meta( $attachment_id, '_iarf_app_media', true ) ) {
			return true;
		}

		$attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		return 0 === strpos( $attached_file, 'iarf-app-media/' ) || 0 === strpos( $attached_file, 'iarf-activity/' );
	}

	/** Resolve a supported native image from its canonical upload bytes. */
	private static function native_identity( int $attachment_id ): ?string {
		if ( ! function_exists( 'get_post_type' ) || 'attachment' !== get_post_type( $attachment_id )
			|| ! function_exists( 'get_post_mime_type' ) || self::has_active_protection( $attachment_id )
			|| ! function_exists( 'get_attached_file' ) || ! function_exists( 'wp_upload_dir' )
			|| ! function_exists( 'getimagesize' ) ) {
			return null;
		}

		$allowed_mimes = array( 'image/jpeg', 'image/png', 'image/webp' );
		$post_mime     = (string) get_post_mime_type( $attachment_id );
		if ( ! in_array( $post_mime, $allowed_mimes, true ) ) {
			return null;
		}

		$attached_file = get_attached_file( $attachment_id );
		if ( ! is_string( $attached_file ) || '' === $attached_file || is_link( $attached_file ) ) {
			return null;
		}
		$real_file      = realpath( $attached_file );
		$uploads        = wp_upload_dir();
		$upload_basedir = empty( $uploads['error'] )
			? $uploads['basedir']
			: '';
		if ( false === $real_file || '' === $upload_basedir || is_link( $upload_basedir ) ) {
			return null;
		}
		$real_upload_root = realpath( $upload_basedir );
		if ( false === $real_upload_root || self::normalize_path( $real_upload_root ) !== self::normalize_path( $upload_basedir )
			|| self::normalize_path( $real_file ) !== self::normalize_path( $attached_file )
			|| ! is_file( $real_file ) || ! is_readable( $real_file ) ) {
			return null;
		}

		$normalized_file = self::normalize_path( $real_file );
		$normalized_root = rtrim( self::normalize_path( $real_upload_root ), '/' ) . '/';
		if ( 0 !== strpos( $normalized_file, $normalized_root ) ) {
			return null;
		}

		$image = false;
		set_error_handler( static function ( int $severity, string $message, string $file, int $line ): bool {
			return true;
		} );
		try {
			$image = getimagesize( $real_file );
		} catch ( Throwable $error ) {
			return null;
		} finally {
			restore_error_handler();
		}
		if ( ! is_array( $image ) || $post_mime !== $image['mime'] ) {
			return null;
		}
		$checksum = hash_file( 'sha256', $real_file );
		if ( ! is_string( $checksum ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $checksum ) ) {
			return null;
		}

		return 'native:' . $attachment_id . ':' . strtolower( $checksum );
	}

	/** Check protection markers before accepting native upload bytes. */
	private static function has_active_protection( int $attachment_id ): bool {
		if ( ! function_exists( 'get_post_meta' ) ) {
			return true;
		}
		if ( get_post_meta( $attachment_id, '_iarf_protected_source_quarantined', true ) ) {
			return true;
		}
		$protection = get_post_meta( $attachment_id, '_iarf_cal_protected_media', true );
		if ( empty( $protection ) ) {
			return false;
		}

		return ! is_array( $protection ) || ! array_key_exists( 'public_removed', $protection ) || ! empty( $protection['public_removed'] );
	}

	/**
	 * Resolve only a safe identity exposed by the public snapshot-image resolver.
	 *
	 * @param array<string,mixed> $course Snapshot course row.
	 * @param array<string,mixed> $item   Snapshot syllabus row.
	 */
	private static function legacy_projection_identity( array $course, array $item ): string {
		if ( ! class_exists( 'IARF_LMS_Published_Calendar_Image_Service' ) ) {
			require_once __DIR__ . '/class-published-calendar-image-service.php';
		}
		if ( ! class_exists( 'IARF_LMS_Published_Calendar_Image_Service' ) ) {
			return '';
		}

		$legacy_course = $course;
		$legacy_item   = $item;
		unset( $legacy_course['image_attachment_id'], $legacy_item['image_attachment_id'] );
		try {
			$projection = IARF_LMS_Published_Calendar_Image_Service::resolve_snapshot_image( $legacy_course, $legacy_item );
		} catch ( Throwable $error ) {
			return '';
		}

		$identity = is_array( $projection ) ? ( $projection['image_identity'] ?? null ) : null;
		return is_string( $identity ) && self::is_safe_identity( $identity ) ? $identity : '';
	}

	/** Validate that a stored resolver identity cannot carry a URL or path. */
	private static function is_safe_identity( string $identity ): bool {
		if ( '' === $identity ) {
			return true;
		}
		if ( preg_match( '/\Anative:[1-9][0-9]*:[a-f0-9]{64}\z/D', $identity ) ) {
			return true;
		}
		// A public Library cover is identified by its bytes alone.
		if ( preg_match( '/\Alibrary-cover:[a-f0-9]{64}\z/D', $identity ) ) {
			return true;
		}

		// The public resolver's legacy projection is constrained to a stable
		// UUID and generation tuple; it never returns delivery URLs or paths.
		return (bool) preg_match( '/\Anetwork:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}:[1-9][0-9]*:(?:[1-9][0-9]*|[a-f0-9]{64})\z/D', $identity );
	}

	/** Parse a strictly positive integer without coercing malformed values. */
	private static function positive_id( mixed $value ): ?int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/\A[1-9][0-9]*\z/D', $value ) ) ) {
			return null;
		}
		$validated = filter_var( $value, FILTER_VALIDATE_INT );
		return false !== $validated && $validated > 0 ? (int) $validated : null;
	}

	/** Parse a nonnegative integer without coercing malformed values. */
	private static function zero_or_positive_id( mixed $value ): ?int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/\A(?:0|[1-9][0-9]*)\z/D', $value ) ) ) {
			return null;
		}
		$validated = filter_var( $value, FILTER_VALIDATE_INT );
		return false !== $validated && $validated >= 0 ? (int) $validated : null;
	}

	/** Normalize separators without resolving filesystem paths. */
	private static function normalize_path( string $path ): string {
		return function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $path ) : str_replace( '\\', '/', $path );
	}
}
