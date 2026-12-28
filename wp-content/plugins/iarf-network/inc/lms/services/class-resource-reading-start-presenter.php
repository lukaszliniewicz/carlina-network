<?php
/**
 * Request-only presentation of version-specific reading starts and authorized previews.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';

/** Keeps reader navigation separate from stored selections and download access. */
final class IARF_LMS_Resource_Reading_Start_Presenter {
	/** Enrich one already-authorized course material without changing stored records. */
	public static function enrich( object $material, int $course_id, string $library_base, array $media_tracks ): object {
		$stored = $material->reading_starts ?? null;
		$available = class_exists( 'IARF_LMS_Resource_Reading_Start_Service' );
		$entries = $available ? IARF_LMS_Resource_Reading_Start_Service::decode( $stored ) : array();
		$corrupt = is_wp_error( $entries ) || ( ! $available && ! self::empty_starts( $stored ) );
		if ( $corrupt ) {
			$entries = array();
		}
		if ( isset( $material->document_choices ) && is_array( $material->document_choices ) ) {
			foreach ( $material->document_choices as &$choice ) {
				$choice_was_array = is_array( $choice );
				$choice = (object) $choice;
				if ( isset( $choice->versions ) && is_array( $choice->versions ) ) {
					foreach ( $choice->versions as &$version ) {
						$was_array = is_array( $version );
						$version = (object) $version;
						$primary = (int) ( $choice->library_item_id ?? 0 ) === (int) ( $material->library_item_id ?? 0 );
						self::apply( $version, (int) ( $version->id ?? 0 ), $entries, $course_id, $library_base, $corrupt, $primary ? (array) $material : array(), $media_tracks );
						$version = $was_array ? (array) $version : $version;
					}
					unset( $version );
				}
				$choice = $choice_was_array ? (array) $choice : $choice;
			}
			unset( $choice );
		}

		$existing_url = $material->reader_url ?? '';
		if ( is_string( $existing_url ) && '' !== $existing_url ) {
			$id = self::reader_version( $existing_url, $library_base );
			$primary = (int) ( $material->selected_document_item_id ?? $material->library_item_id ?? 0 ) === (int) ( $material->library_item_id ?? 0 );
			self::apply( $material, $id, $entries, $course_id, $library_base, $corrupt || $id < 1, $primary ? (array) $material : array(), $media_tracks );
			return $material;
		}
		if ( $corrupt ) {
			self::needs_review( $material );
			return $material;
		}
		if ( ! class_exists( 'Free_Library_Version_Navigation_Service' ) ) {
			return $material;
		}
		$id = IARF_LMS_Attachment_Download_Source::version_id( (int) ( $material->id ?? 0 ), $media_tracks );
		if ( $id < 1 ) {
			return $material;
		}
		$navigation = ( new Free_Library_Version_Navigation_Service() )->read( $id, $course_id );
		if ( is_wp_error( $navigation ) || ! is_array( $navigation ) || ! in_array( $navigation['format'] ?? '', array( 'pdf', 'epub' ), true ) ) {
			return $material;
		}
		$url = self::absolute_reader_path( $navigation['reader_path'] ?? null, $library_base, $id );
		if ( null === $url ) {
			return $material;
		}
		$material->reader_url = $url;
		$material->reader_format = $navigation['format'];
		self::apply( $material, $id, $entries, $course_id, $library_base, false, (array) $material, $media_tracks );
		return $material;
	}

	/** Recognize empty legacy storage even if the optional selection service is absent. */
	private static function empty_starts( $stored ): bool {
		return null === $stored || '' === $stored || array() === $stored || ( is_string( $stored ) && '[]' === trim( $stored ) );
	}

	/** Apply an exact version assignment; every error removes only reader navigation. */
	private static function apply( object $target, int $version_id, array $entries, int $course_id, string $base, bool $corrupt, array $attachment = array(), array $media_tracks = array() ): void {
		unset( $target->reading_start_label, $target->reading_start_status, $target->reading_start_review_required );
		if ( $corrupt ) {
			self::needs_review( $target );
			return;
		}
		if ( ! class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
			return;
		}
		$hydrated = IARF_LMS_Resource_Reading_Start_Service::hydrate_for_version( $entries, $version_id, $course_id, $attachment, $media_tracks );
		if ( is_array( $hydrated ) && 'whole_document' === ( $hydrated['status'] ?? null ) ) {
			return;
		}
		$label = is_array( $hydrated ) && is_string( $hydrated['label'] ?? null ) ? $hydrated['label'] : '';
		if ( ! is_array( $hydrated ) || 'assigned' !== ( $hydrated['status'] ?? null ) ) {
			self::needs_review( $target, $label );
			return;
		}
		$url = self::absolute_reader_path( $hydrated['reader_path'] ?? null, $base, $version_id );
		if ( null === $url || ! is_bool( $hydrated['review_required'] ?? null ) ) {
			self::needs_review( $target, $label );
			return;
		}
		$target->reader_url = $url;
		$target->reading_start_label = $label;
		$target->reading_start_status = 'assigned';
		$target->reading_start_review_required = $hydrated['review_required'];
	}

	/** Invalid or stale assignments never fall back to the beginning of a document. */
	private static function needs_review( object $target, string $label = '' ): void {
		$target->reader_url = '';
		$target->reading_start_label = $label;
		$target->reading_start_status = 'needs_review';
		$target->reading_start_review_required = true;
	}

	/** Build only an expected Library reader path using the catalogue's exact origin. */
	private static function absolute_reader_path( $path, string $base, int $version_id ): ?string {
		$parts = self::base_parts( $base );
		if ( null === $parts || ! is_string( $path ) || '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $path ) ) {
			return null;
		}
		$parsed = parse_url( $path );
		if ( ! is_array( $parsed ) || isset( $parsed['scheme'], $parsed['host'] ) || ( $parsed['path'] ?? '' ) !== $parts['reader_prefix'] . $version_id || $version_id < 1 ) {
			return null;
		}
		return $parts['origin'] . $path;
	}

	/** Parse an existing trusted reader URL without confusing stage and delivery IDs. */
	private static function reader_version( string $url, string $base ): int {
		$parts = self::base_parts( $base );
		$parsed = parse_url( $url );
		if ( null === $parts || ! is_array( $parsed ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) || 0 === strpos( $url, '//' ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return 0;
		}
		if ( isset( $parsed['scheme'] ) || isset( $parsed['host'] ) ) {
			$scheme = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
			$port = $parsed['port'] ?? ( 'https' === $scheme ? 443 : 80 );
			if ( $scheme !== $parts['scheme'] || strtolower( (string) ( $parsed['host'] ?? '' ) ) !== $parts['host'] || $port !== $parts['effective_port'] ) {
				return 0;
			}
		} elseif ( '/' !== substr( $url, 0, 1 ) ) {
			return 0;
		}
		$path = $parsed['path'] ?? '';
		if ( 0 !== strpos( $path, $parts['reader_prefix'] ) ) {
			return 0;
		}
		$id = substr( $path, strlen( $parts['reader_prefix'] ) );
		return preg_match( '/\A[1-9][0-9]*\z/', $id ) && (string) (int) $id === $id ? (int) $id : 0;
	}

	/** Extract an origin and catalogue installation path without home_url rewriting. */
	private static function base_parts( string $base ): ?array {
		$parts = parse_url( $base );
		if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || preg_match( '/[\x00-\x20\x7f\\\\]/', $base ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		$host = strtolower( $parts['host'] );
		return array(
			'scheme' => $scheme,
			'host' => $host,
			'effective_port' => $parts['port'] ?? ( 'https' === $scheme ? 443 : 80 ),
			'origin' => $scheme . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ),
			'reader_prefix' => rtrim( $parts['path'] ?? '', '/' ) . '/reader/',
		);
	}
}
