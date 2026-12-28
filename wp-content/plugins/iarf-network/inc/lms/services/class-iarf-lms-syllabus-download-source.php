<?php
/**
 * Selects the default canonical Library source for a syllabus download.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Pure source selection for syllabus media and subtitle downloads. */
final class IARF_LMS_Syllabus_Download_Source {
	/**
	 * Return the first ready Library version for the requested syllabus entity.
	 *
	 * @param int    $course_id  Course identifier.
	 * @param int    $syllabus_id Syllabus item identifier.
	 * @param string $kind       Download kind; subtitle selects subtitle tracks.
	 * @param array  $tracks     Ordered media track list.
	 * @return int Selected ready Library version ID, or zero when none qualifies.
	 */
	public static function version_id( int $course_id, int $syllabus_id, string $kind, array $tracks ): int {
		if ( $course_id < 1 || $syllabus_id < 1 || ! array_is_list( $tracks ) ) {
			return 0;
		}

		foreach ( $tracks as $track ) {
			if ( ! is_array( $track ) ) {
				continue;
			}
			if ( self::positive_id( $track['course_id'] ?? null ) !== $course_id ) {
				continue;
			}
			if ( 'syllabus' !== ( $track['entity_type'] ?? null ) ) {
				continue;
			}
			if ( self::positive_id( $track['entity_id'] ?? null ) !== $syllabus_id ) {
				continue;
			}
			$role = $track['role'] ?? null;
			if ( 'subtitle' === $kind ? 'subtitle' !== $role : ! in_array( $role, array( 'main', 'dub' ), true ) ) {
				continue;
			}
			if ( 'ready' !== ( $track['readiness_status'] ?? null ) ) {
				continue;
			}

			$sources = $track['sources'] ?? null;
			if ( ! is_array( $sources ) || ! array_is_list( $sources ) ) {
				continue;
			}
			foreach ( $sources as $source ) {
				if ( ! is_array( $source ) || 'ready' !== ( $source['readiness_status'] ?? null ) ) {
					continue;
				}
				$version_id = self::positive_id( $source['library_version_id'] ?? null );
				if ( $version_id > 0 ) {
					return $version_id;
				}
			}
		}

		return 0;
	}

	/**
	 * Parse a positive serialized ID without accepting numeric-prefix values.
	 *
	 * @param mixed $value Candidate source ID.
	 * @return int Positive ID, or zero when the value is invalid.
	 */
	private static function positive_id( $value ): int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : 0;
		}
		if ( ! is_string( $value ) || '' === $value || ! ctype_digit( $value ) ) {
			return 0;
		}
		$normalized = ltrim( $value, '0' );
		if ( '' === $normalized ) {
			return 0;
		}
		$id = (int) $value;
		return $id > 0 && (string) $id === $normalized ? $id : 0;
	}
}
