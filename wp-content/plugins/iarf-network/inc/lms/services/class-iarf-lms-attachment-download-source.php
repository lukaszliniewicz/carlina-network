<?php
/**
 * Selects a routable source for a course attachment without performing I/O.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shared source selection for attachment delivery and response annotation. */
final class IARF_LMS_Attachment_Download_Source {
	/**
	 * Resolve the ready canonical Library version for one attachment media track.
	 *
	 * @param int   $attachment_id The attachment identifier to resolve.
	 * @param array $tracks        The course media tracks to inspect.
	 * @return int The selected ready Library version ID, or zero when none qualifies.
	 */
	public static function version_id( int $attachment_id, array $tracks ): int {
		$best_version_id = 0;
		$best_score      = -1;
		foreach ( $tracks as $track ) {
			$track = (array) $track;
			if ( 'attachment' !== (string) ( $track['entity_type'] ?? '' ) ) {
				continue;
			}
			if ( (int) ( $track['entity_id'] ?? 0 ) !== $attachment_id ) {
				continue;
			}
			// Only the main track owns the original source pointer. Legacy
			// translated_document tracks are curated through document_options
			// and must never win the default download.
			if ( 'main' !== sanitize_key( $track['role'] ?? '' ) ) {
				continue;
			}
			if ( 'ready' !== (string) ( $track['readiness_status'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $track['sources'] ?? array() ) as $source ) {
				$source     = (array) $source;
				$version_id = (int) ( $source['library_version_id'] ?? 0 );
				if ( $version_id < 1 || 'ready' !== (string) ( $source['readiness_status'] ?? '' ) ) {
					continue;
				}
				$score = ( ! empty( $track['is_default'] ) ? 100 : 0 )
					+ ( ! empty( $source['is_default'] ) ? 10 : 0 );
				if ( $score > $best_score ) {
					$best_score      = $score;
					$best_version_id = $version_id;
				}
			}
		}
		return $best_version_id;
	}

	/**
	 * Resolve the same delivery target used by the attachment endpoint.
	 *
	 * @param int $typed_version_id The selected typed Library version ID.
	 * @return array|null The routable target, or null when no source is available.
	 */
	public static function target( int $typed_version_id ): ?array {
		if ( $typed_version_id > 0 ) {
			return array( 'route' => '/free-library/v1/downloads/version/' . $typed_version_id );
		}
		return null;
	}

	/**
	 * Identify the attachment's own request-scoped download URL.
	 *
	 * @param mixed $url           The URL to classify.
	 * @param mixed $course_id     The course identifier.
	 * @param mixed $attachment_id The attachment identifier.
	 * @return bool Whether the URL is this attachment's derived download URL.
	 */
	public static function is_derived_url( $url, $course_id, $attachment_id ): bool {
		if ( ! $url || (int) $course_id < 1 || (int) $attachment_id < 1 ) {
			return false;
		}
		$base = rest_url( 'iarf-lms/v1/courses/' . (int) $course_id . '/attachments/' . (int) $attachment_id . '/download' );
		return $url === $base || 0 === strpos( (string) $url, $base . '?' );
	}
}
