<?php
/**
 * Validates immutable resource candidates and binds promoted Library identities.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-syllabus-contract.php';
require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';
require_once __DIR__ . '/class-iarf-lms-library-resource-admission.php';

/** Publication-only validation; no provider or working-draft writes. */
final class IARF_LMS_Resource_Publication_Service {
	/**
	 * Validate stored selections and fresh Library references before projection.
	 *
	 * @param int   $course_id    Candidate course identifier.
	 * @param array $attachments Immutable candidate resources.
	 * @param array $media_tracks Immutable candidate media tracks.
	 * @return array|WP_Error Canonical attachments or the first validation failure.
	 */
	public static function validate_snapshot( int $course_id, array $attachments, array $media_tracks ) {
		foreach ( $attachments as &$attachment ) {
			if ( isset( $attachment['course_id'] ) && (int) $attachment['course_id'] !== $course_id ) {
				return self::error( 'resource_publication_course_mismatch', 'The material does not belong to this course.', 409 );
			}
			$mode = IARF_LMS_Syllabus_Contract::resolve_library_sync_mode( array(), $attachment );
			if ( is_wp_error( $mode ) ) {
				return $mode;
			}
			$stored = $attachment['reading_starts'] ?? null;
			if ( ! class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
				if ( ! in_array( $stored, array( null, '', array(), '[]' ), true ) ) {
					return self::error( 'resource_reading_starts_unavailable', 'The reading-start service is unavailable.', 503 );
				}
			} else {
				$entries = IARF_LMS_Resource_Reading_Start_Service::decode( $stored );
				if ( is_wp_error( $entries ) ) {
					return $entries;
				}
				$encoded = IARF_LMS_Resource_Reading_Start_Service::encode( $entries );
				if ( is_wp_error( $encoded ) ) {
					return $encoded;
				}
				if ( array_key_exists( 'reading_starts', $attachment ) ) {
					$attachment['reading_starts'] = $encoded;
				}
			}
		}
		unset( $attachment );
		foreach ( $attachments as $attachment ) {
			$references = IARF_LMS_Document_Resource_Resolver::decode_stored_options( $attachment['document_options'] ?? null );
			if ( 'linked' === $attachment['library_sync_mode'] ) {
				$item_id = (int) ( $attachment['library_item_id'] ?? 0 );
				if ( $item_id < 1 ) {
					return self::error( 'resource_publication_link_missing', 'The linked material has no Library item.', 409 );
				}
				$attachment_id     = (int) ( $attachment['id'] ?? 0 );
				$source_version_id = IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $media_tracks );
				$references[]      = array(
					'library_item_id' => $item_id,
					'version_ids'     => $source_version_id > 0 ? array( $source_version_id ) : array(),
				);
			}
			foreach ( $references as $reference ) {
				$item_id     = (int) ( $reference['library_item_id'] ?? 0 );
				$version_ids = $reference['version_ids'] ?? array();
				if ( ! is_array( $version_ids ) ) {
					return self::error( 'library_resource_admission_invalid', 'The stored Library version pins are invalid.', 409 );
				}
				$result = IARF_LMS_Library_Resource_Admission::describe( $item_id, $version_ids );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
		}
		return $attachments;
	}

	/**
	 * Bind each owned candidate to this promotion's exact receipt and delivery.
	 *
	 * @param int   $course_id         Candidate course identifier.
	 * @param array $attachments       Immutable candidate resources.
	 * @param array $media_tracks      Immutable candidate media tracks.
	 * @param array $projection_result Promoted Library identity receipt.
	 * @return array{attachments:array,media_tracks:array}|WP_Error Finalized immutable resources and delivery tracks, or a closed publication failure.
	 */
	public static function finalize_snapshot( int $course_id, array $attachments, array $media_tracks, array $projection_result ) {
		$attachments = self::validate_snapshot( $course_id, $attachments, $media_tracks );
		if ( is_wp_error( $attachments ) ) {
			return $attachments;
		}
		$mapping      = (array) ( $projection_result['entities']['attachment'] ?? array() );
		$projected    = isset( $projection_result['entities'] ) && is_array( $projection_result['entities'] );
		$final_tracks = $media_tracks;
		foreach ( $attachments as &$attachment ) {
			$source_id = 0;
			$delivery  = null;
			if ( 'owned' === $attachment['library_sync_mode'] && ! $projected && self::is_unprojected_external_link( $attachment, $media_tracks ) ) {
				// Requests now schedule the Library job for any material. A
				// candidate frozen before that (no Library job, so no projection)
				// may still carry a plain external link: publish it without a
				// Library identity; the next projected publication binds it.
				$attachment['library_item_id'] = 0;
			} elseif ( 'owned' === $attachment['library_sync_mode'] ) {
				$attachment_id = (int) ( $attachment['id'] ?? 0 );
				$item_id       = (int) ( $mapping[ $attachment_id ] ?? 0 );
				if ( $attachment_id < 1 || $item_id < 1 ) {
					return self::error( 'resource_publication_mapping_missing', 'The promoted material has no exact Library identity mapping.', 409 );
				}
				$attachment['library_item_id'] = $item_id;
				$source_id                     = IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $media_tracks );
				foreach ( $media_tracks as $track ) {
					if ( 'attachment' !== ( $track['entity_type'] ?? '' ) || $attachment_id !== (int) ( $track['entity_id'] ?? 0 ) || 'main' !== ( $track['role'] ?? '' ) || 'ready' !== ( $track['readiness_status'] ?? '' ) ) {
						continue;
					}
					if ( ( isset( $track['course_id'] ) && $course_id !== (int) $track['course_id'] ) || $source_id < 1 ) {
						return self::error( 'resource_publication_source_missing', 'The material has no ready canonical source for this course.', 409 );
					}
				}
				if ( $source_id > 0 ) {
					if ( ! class_exists( 'Free_Library_Document_Resource_Service' ) || ! is_callable( array( 'Free_Library_Document_Resource_Service', 'resolve_projected_version' ) ) ) {
						return self::error( 'library_projection_service_unavailable', 'The Library projection service is unavailable.', 503 );
					}
					$delivery = Free_Library_Document_Resource_Service::resolve_projected_version( $item_id, $source_id, $course_id );
					if ( is_wp_error( $delivery ) && 'projected_version_forbidden' === $delivery->get_error_code() ) {
						// The Library has proved exact file identity and lineage, but its
						// ordinary reader gate cannot authorize a version that is still
						// being published. The in-transaction promotion receipt is the
						// publication-only authority for that newly projected version.
						$delivery = self::promoted_delivery_from_receipt( $attachment_id, $source_id, $course_id, $media_tracks, $projection_result );
					}
					if ( is_wp_error( $delivery ) ) {
						return $delivery;
					}
					if ( ! is_int( $delivery ) || $delivery < 1 ) {
						return self::error( 'resource_publication_delivery_missing', 'The promoted material has no exact ready delivery version.', 409 );
					}
				}
			}
			if ( class_exists( 'IARF_LMS_Resource_Reading_Start_Service' ) ) {
				$entries = IARF_LMS_Resource_Reading_Start_Service::finalize_for_publication( $attachment['reading_starts'] ?? null, $attachment, $media_tracks, $course_id );
				if ( is_wp_error( $entries ) ) {
					return $entries;
				}
				$encoded = IARF_LMS_Resource_Reading_Start_Service::encode( $entries );
				if ( is_wp_error( $encoded ) ) {
					return $encoded;
				}
				if ( array_key_exists( 'reading_starts', $attachment ) ) {
					$attachment['reading_starts'] = $encoded;
				}
			}
			if ( $source_id > 0 ) {
				$matched = false;
				foreach ( $final_tracks as &$track ) {
					if ( (int) ( $track['course_id'] ?? 0 ) !== $course_id || 'attachment' !== ( $track['entity_type'] ?? '' ) || (int) ( $track['entity_id'] ?? 0 ) !== $attachment_id || 'main' !== ( $track['role'] ?? '' ) || 'ready' !== ( $track['readiness_status'] ?? '' ) || ! is_array( $track['sources'] ?? null ) ) {
						continue;
					}
					foreach ( $track['sources'] as &$source ) {
						if ( (int) ( $source['library_version_id'] ?? 0 ) === $source_id && 'ready' === ( $source['readiness_status'] ?? '' ) ) {
							$source['library_version_id'] = $delivery;
							$matched                      = true;
						}
					}
					unset( $source );
				}
				unset( $track );
				if ( ! $matched ) {
					return self::error( 'resource_publication_source_missing', 'The selected material source is absent from the immutable course tracks.', 409 );
				}
			}
		}
		unset( $attachment );
		return array(
			'attachments'  => $attachments,
			'media_tracks' => $final_tracks,
		);
	}

	/**
	 * Construct a publication boundary failure without provider details.
	 *
	 * @param string $code    Stable failure code.
	 * @param string $message Safe diagnostic.
	 * @param int    $status  HTTP status.
	 * @return WP_Error Publication failure.
	 */
	/**
	 * Resolve a newly projected source from this promotion's exact Library receipt.
	 *
	 * Called only when the normal Library resolver verified source lineage but
	 * refused reader access to the not-yet-published revision. The private
	 * promotion receipt is scoped to its just-promoted track/source identities;
	 * it must never be used by ordinary content readers.
	 */
	private static function promoted_delivery_from_receipt( int $attachment_id, int $source_id, int $course_id, array $media_tracks, array $projection_result ) {
		$version_map = $projection_result['media_track_versions'] ?? null;
		if ( ! is_array( $version_map ) || $attachment_id < 1 || $source_id < 1 || $course_id < 1 ) {
			return self::error( 'resource_publication_promotion_receipt_missing', 'The promoted material has no verified version receipt.', 409 );
		}
		$matches = [];
		foreach ( $media_tracks as $track ) {
			if ( ! is_array( $track ) || 'attachment' !== ( $track['entity_type'] ?? '' )
				|| $attachment_id !== (int) ( $track['entity_id'] ?? 0 )
				|| 'main' !== ( $track['role'] ?? '' )
				|| 'ready' !== ( $track['readiness_status'] ?? '' ) ) {
				continue;
			}
			if ( (int) ( $track['course_id'] ?? 0 ) !== $course_id || (int) ( $track['id'] ?? 0 ) < 1
				|| ! is_array( $track['sources'] ?? null ) ) {
				return self::error( 'resource_publication_promotion_receipt_invalid', 'The promoted material source receipt is invalid.', 409 );
			}
			$ready_sources = array_values( array_filter( $track['sources'], static function ( $source ) {
				return is_array( $source ) && 'ready' === ( $source['readiness_status'] ?? '' );
			} ) );
			$receipt = $version_map[ (string) (int) $track['id'] ] ?? null;
			if ( ! is_array( $receipt ) || ! array_is_list( $receipt ) || count( $receipt ) !== count( $ready_sources ) ) {
				return self::error( 'resource_publication_promotion_receipt_invalid', 'The promoted material source receipt is invalid.', 409 );
			}
			foreach ( $ready_sources as $index => $source ) {
				$version_id = $receipt[ $index ] ?? null;
				if ( ! is_int( $version_id ) || $version_id < 1 ) {
					return self::error( 'resource_publication_promotion_receipt_invalid', 'The promoted material source receipt is invalid.', 409 );
				}
				if ( $source_id === (int) ( $source['library_version_id'] ?? 0 ) ) {
					$matches[] = $version_id;
				}
			}
		}
		if ( 1 !== count( $matches ) ) {
			return self::error( 'resource_publication_promotion_receipt_ambiguous', 'The selected material has no unique promoted version.', 409 );
		}
		return $matches[0];
	}

	/**
	 * Whether an owned material is only an external link, by the same rule the
	 * Library projection uses for link versions: context `link`, an HTTP(S) URL
	 * without credentials that is not an internal download route, and no file
	 * source, document alternatives or reading starts needing a Library identity.
	 *
	 * @param array $attachment   Candidate resource.
	 * @param array $media_tracks Candidate media tracks.
	 * @return bool True for a link the projection would only mirror.
	 */
	private static function is_unprojected_external_link( array $attachment, array $media_tracks ): bool {
		$attachment_id = (int) ( $attachment['id'] ?? 0 );
		if ( $attachment_id < 1 || 'link' !== strtolower( (string) ( $attachment['context'] ?? '' ) ) ) {
			return false;
		}
		$url = trim( (string) ( $attachment['url'] ?? '' ) );
		if ( '' === $url || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$routes = array( (string) ( $parts['path'] ?? '' ) );
		if ( isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query );
			if ( is_string( $query['rest_route'] ?? null ) ) {
				$routes[] = $query['rest_route'];
			}
		}
		foreach ( $routes as $route ) {
			if ( preg_match( '~/(?:wp-json/)?(?:iarf-lms/v1/courses/[^/]+/attachments/[^/]+/download|free-library/v1/downloads/)~i', $route ) ) {
				return false;
			}
		}
		if ( ! in_array( $attachment['reading_starts'] ?? null, array( null, '', array(), '[]' ), true ) ) {
			return false;
		}
		if ( array() !== IARF_LMS_Document_Resource_Resolver::decode_stored_options( $attachment['document_options'] ?? null ) ) {
			return false;
		}
		foreach ( $media_tracks as $track ) {
			if ( is_array( $track ) && 'attachment' === ( $track['entity_type'] ?? '' ) && $attachment_id === (int) ( $track['entity_id'] ?? 0 ) ) {
				return false;
			}
		}
		return true;
	}

	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
