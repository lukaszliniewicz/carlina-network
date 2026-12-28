<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-iarf-lms-attachment-download-source.php';

/**
 * Authoritative Network resolver for course document resources.
 *
 * One stable course/session/occurrence attachment keeps its original primary
 * Library item pointer plus curated `document_options` alternative
 * translation/edition Library items with exact version pins and per-language
 * preferences. This resolver feeds both the reader projection and the
 * download endpoint from the same chosen descriptor.
 *
 * Every independently selectable document translation is a separate Library
 * item; formats of one edition are file versions. Bibliographic relations
 * alone never add a course alternative and never grant access.
 *
 * Selection order: explicit approved item, then requested language /
 * preference. Languages come from Library descriptors, never the course
 * target registry. Only exact pinned versions are ever served; new Library
 * siblings never auto-enter; withdrawal/access revocation overrides
 * snapshots. When the Library descriptor service is absent, new alternatives
 * fail closed while the existing primary keeps its legacy safe behavior.
 */
final class IARF_LMS_Document_Resource_Resolver {
    const MAX_OPTIONS = 20;
    const SUITABILITY_LEVELS = [ 'complete', 'assignment_subset', 'supplementary', 'unknown' ];
    const LIBRARY_SERVICE = 'Free_Library_Document_Resource_Service';

    /**
     * The Library descriptor service is an optional cross-plugin dependency.
     * Both methods are invoked statically; the backend confirms this.
     */
    public static function library_available() {
        if ( ! class_exists( self::LIBRARY_SERVICE ) ) return false;
        return is_callable( [ self::LIBRARY_SERVICE, 'describe' ] )
            && is_callable( [ self::LIBRARY_SERVICE, 'describe_many' ] );
    }

    /** Decode stored JSON (or pass through arrays) into a plain list. */
    public static function decode_stored_options( $stored ) {
        if ( is_array( $stored ) ) return array_values( $stored );
        if ( ! is_string( $stored ) || '' === trim( $stored ) ) return [];
        $decoded = json_decode( $stored, true );
        return is_array( $decoded ) ? array_values( $decoded ) : [];
    }

    /** Encode a normalized list for storage; null keeps rows clean when empty. */
    public static function encode_stored_options( $options ) {
        $options = is_array( $options ) ? array_values( $options ) : [];
        if ( ! $options ) return null;
        $json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $options ) : json_encode( $options );
        return is_string( $json ) && '' !== $json ? $json : null;
    }

    /**
     * Normalize one curated alternative. Strict: any defect is a WP_Error so
     * working writes fail loudly instead of storing a silent near-miss.
     */
    public static function normalize_option( $entry, $primary_item_id = 0 ) {
        $entry = (array) $entry;
        $item_id = (int) ( $entry['library_item_id'] ?? 0 );
        if ( $item_id < 1 ) {
            return new WP_Error( 'invalid_document_option_item', 'Each document option requires a positive library_item_id for a separate Library item.', [ 'status' => 400 ] );
        }
        if ( (int) $primary_item_id > 0 && $item_id === (int) $primary_item_id ) {
            return new WP_Error( 'duplicate_document_option', 'A document option must reference a separate Library item, not the primary item.', [ 'status' => 400, 'library_item_id' => $item_id ] );
        }
        $version_ids = [];
        foreach ( (array) ( $entry['version_ids'] ?? [] ) as $version_id ) {
            $version_id = (int) $version_id;
            if ( $version_id < 1 ) {
                return new WP_Error( 'invalid_document_option_version', 'Document option version_ids must be positive integers.', [ 'status' => 400, 'library_item_id' => $item_id ] );
            }
            $version_ids[] = $version_id;
        }
        $version_ids = array_values( array_unique( $version_ids ) );
        sort( $version_ids, SORT_NUMERIC );
        $preferred = [];
        foreach ( (array) ( $entry['preferred_languages'] ?? [] ) as $language ) {
            $code = self::normalize_language( $language );
            if ( ! $code || 'und' === $code ) {
                return new WP_Error( 'invalid_document_option_language', 'Document option preferred_languages must be valid BCP 47 tags.', [ 'status' => 400, 'library_item_id' => $item_id ] );
            }
            $preferred[] = $code;
        }
        $preferred = array_values( array_unique( $preferred ) );
        $suitability = sanitize_key( $entry['suitability'] ?? 'unknown' );
        if ( '' === $suitability ) $suitability = 'unknown';
        if ( ! in_array( $suitability, self::SUITABILITY_LEVELS, true ) ) {
            return new WP_Error( 'invalid_document_option_suitability', 'Document option suitability must be complete, assignment_subset, supplementary, or unknown.', [ 'status' => 400, 'library_item_id' => $item_id ] );
        }
        return [
            'library_item_id' => $item_id,
            'version_ids' => $version_ids,
            'preferred_languages' => $preferred,
            'label' => sanitize_text_field( $entry['label'] ?? '' ),
            'suitability' => $suitability,
            'scope_note' => sanitize_text_field( $entry['scope_note'] ?? '' ),
        ];
    }

    /** Normalize a complete working list for persistence. */
    public static function normalize_options( $options, $primary_item_id = 0 ) {
        if ( null === $options || '' === $options ) return [];
        if ( ! is_array( $options ) ) {
            return new WP_Error( 'invalid_document_options', 'document_options must be a JSON array.', [ 'status' => 400 ] );
        }
        $options = array_values( $options );
        if ( count( $options ) > self::MAX_OPTIONS ) {
            return new WP_Error( 'document_options_limit_exceeded', 'A material supports at most 20 curated document alternatives.', [ 'status' => 400 ] );
        }
        $normalized = [];
        $seen = [];
        foreach ( $options as $index => $entry ) {
            if ( ! is_array( $entry ) ) {
                return new WP_Error( 'invalid_document_option', 'Each document option must be a JSON object.', [ 'status' => 400, 'index' => $index ] );
            }
            $clean = self::normalize_option( $entry, $primary_item_id );
            if ( is_wp_error( $clean ) ) {
                $data = $clean->get_error_data();
                if ( ! is_array( $data ) ) $data = [];
                $data['index'] = $index;
                $clean->add_data( $data );
                return $clean;
            }
            if ( isset( $seen[$clean['library_item_id']] ) ) {
                return new WP_Error( 'duplicate_document_option', 'The same Library item cannot be listed twice for one material.', [ 'status' => 400, 'library_item_id' => $clean['library_item_id'] ] );
            }
            $seen[$clean['library_item_id']] = true;
            $normalized[] = $clean;
        }
        return $normalized;
    }

    /**
     * Batch-describe candidate items through the Library service.
     *
     * @param array $item_requests Map of item_id => version_ids.
     * @return array Map of item_id => descriptor array|WP_Error.
     */
    public static function describe_items( array $item_requests, $user_id = 0, $context = 'view' ) {
        $results = [];
        if ( ! self::library_available() ) {
            foreach ( $item_requests as $item_id => $version_ids ) {
                unset( $version_ids );
                $results[(int) $item_id] = new WP_Error( 'library_document_service_unavailable', 'The Library document service is unavailable.', [ 'status' => 503 ] );
            }
            return $results;
        }
        $class = self::LIBRARY_SERVICE;
        $requests = [];
        foreach ( $item_requests as $item_id => $version_ids ) {
            $item_id = (int) $item_id;
            if ( $item_id < 1 ) continue;
            $pins = [];
            foreach ( (array) $version_ids as $version_id ) {
                $version_id = (int) $version_id;
                if ( $version_id > 0 ) $pins[] = $version_id;
            }
            $requests[] = [ 'item_id' => $item_id, 'version_ids' => array_values( array_unique( $pins ) ) ];
        }
        $described = $class::describe_many( $requests, (int) $user_id, (string) $context );
        if ( is_wp_error( $described ) ) {
            foreach ( $requests as $request ) $results[$request['item_id']] = $described;
            return $results;
        }
        foreach ( $requests as $request ) {
            $results[$request['item_id']] = self::pick_described_result( $request['item_id'], $described[$request['item_id']] ?? null );
        }
        return $results;
    }

    /**
     * Singular describe with the same result contract. Used to isolate one
     * placement's pins when a batched union fetch cannot attribute a failure.
     */
    public static function describe_item( $item_id, array $pins, $user_id = 0, $context = 'view' ) {
        $item_id = (int) $item_id;
        if ( $item_id < 1 ) {
            return new WP_Error( 'invalid_document_option_item', 'Each document option requires a positive library_item_id.', [ 'status' => 400 ] );
        }
        if ( ! self::library_available() ) {
            return new WP_Error( 'library_document_service_unavailable', 'The Library document service is unavailable.', [ 'status' => 503 ] );
        }
        $class = self::LIBRARY_SERVICE;
        $clean_pins = [];
        foreach ( $pins as $pin ) {
            $pin = (int) $pin;
            if ( $pin > 0 ) $clean_pins[] = $pin;
        }
        $result = $class::describe( $item_id, (int) $user_id, array_values( array_unique( $clean_pins ) ), (string) $context );
        return self::pick_described_result( $item_id, $result );
    }

    /**
     * Accept one described result only when it really describes the requested
     * item. A mismatched item_id echo is an unavailable record, never a
     * silent substitution.
     */
    private static function pick_described_result( $item_id, $result ) {
        $item_id = (int) $item_id;
        if ( is_wp_error( $result ) ) return $result;
        if ( ! is_array( $result ) ) {
            return new WP_Error( 'library_document_unavailable', 'The Library item could not be described.', [ 'status' => 404, 'library_item_id' => $item_id ] );
        }
        if ( isset( $result['item_id'] ) && (int) $result['item_id'] !== $item_id ) {
            return new WP_Error( 'library_descriptor_mismatch', 'The Library descriptor did not match the requested item.', [ 'status' => 502, 'library_item_id' => $item_id ] );
        }
        return $result;
    }

    /**
     * Projection lookups answered during the current resolve_many() call, keyed by
     * item and version. Null outside a batch, so nothing outlives the request.
     *
     * @var array<string,int>|null
     */
    private static $projection_memo = null;

    /**
     * Map a stored primary file pointer to its exact published projection
     * inside the primary item before any descriptor call.
     *
     * A canonical source version may belong to another owned container while
     * the primary item carries the exact published copy (matched by id or by
     * source_version_id, exactly like the reader projection). The Library
     * exact-membership check would honestly reject the raw pointer, so the
     * mapped copy is pinned instead. Ambiguous or missing mappings return 0
     * and the raw pointer is validated honestly; an arbitrary latest file is
     * never chosen.
     */
    public static function primary_projection_version( $item_id, $file_version_id ) {
        $item_id = (int) $item_id;
        $file_version_id = (int) $file_version_id;
        if ( $item_id < 1 || $file_version_id < 1 ) return 0;
        if ( null === self::$projection_memo ) return self::read_projection_version( $item_id, $file_version_id );
        $key = $item_id . ':' . $file_version_id;
        if ( ! array_key_exists( $key, self::$projection_memo ) ) {
            self::$projection_memo[ $key ] = self::read_projection_version( $item_id, $file_version_id );
        }
        return self::$projection_memo[ $key ];
    }

    /** One uncached read of the projected version; see primary_projection_version(). */
    private static function read_projection_version( int $item_id, int $file_version_id ): int {
        if ( is_callable( [ 'Free_Library_Document_Resource_Service', 'resolve_projected_version' ] ) ) {
            $version_id = Free_Library_Document_Resource_Service::resolve_projected_version( $item_id, $file_version_id, 0 );
            return is_int( $version_id ) && $version_id > 0 ? $version_id : 0;
        }
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! isset( $wpdb->prefix ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) return 0;
        $wpdb->last_error = '';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT v.id,v.item_id,v.source_version_id
             FROM {$wpdb->prefix}free_library_item_versions v
             INNER JOIN {$wpdb->prefix}free_library_items i ON i.id = v.item_id
             WHERE v.item_id = %d AND i.status = 'publish'
               AND v.readiness_status = 'ready' AND v.version_role IN ('main','translated_document')
               AND v.source_type IN ('google_drive','local_file','media_library_id')",
            $item_id
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) return 0;
        $candidates = [];
        foreach ( $rows as $row ) {
            $row = (array) $row;
            if ( (int) ( $row['id'] ?? 0 ) === $file_version_id ) {
                $candidates = [ $row ];
                break;
            }
            if ( (int) ( $row['source_version_id'] ?? 0 ) === $file_version_id ) $candidates[] = $row;
        }
        if ( 1 !== count( $candidates ) ) return 0;
        return (int) ( $candidates[0]['id'] ?? 0 );
    }

	/**
	 * Resolve the ready canonical main source for the exact attachment.
	 *
	 * @param array $attachment The attachment metadata.
	 * @param array $args       Resolver arguments, including supplied media tracks.
	 * @return int The selected canonical source pin, or zero when unavailable.
	 */
	private static function primary_version_id( array $attachment, array $args ): int {
		$attachment_id = (int) ( $attachment['id'] ?? 0 );
		$tracks        = $args['media_tracks'] ?? null;

		if ( $attachment_id < 1 || ! is_array( $tracks ) ) {
			return 0;
		}

		return IARF_LMS_Attachment_Download_Source::version_id( $attachment_id, $tracks );
	}

    /**
     * An LMS-owned external link has a first-class Library URL version, but
     * deliberately no typed file track. Only these explicit links may discover
     * the unpinned Library version; hosted documents still require exact pins.
     */
    private static function owned_external_link_url( array $attachment ): string {
        if ( (int) ( $attachment['library_item_id'] ?? 0 ) < 1
            || 'owned' !== (string) ( $attachment['library_sync_mode'] ?? '' )
            || 'link' !== (string) ( $attachment['context'] ?? '' ) ) {
            return '';
        }
        $url = trim( (string) ( $attachment['url'] ?? '' ) );
        if ( '' === $url || ! filter_var( $url, FILTER_VALIDATE_URL ) ) return '';
        $parts = parse_url( $url );
        if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] )
            || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
            || isset( $parts['user'] ) || isset( $parts['pass'] ) ) return '';
        $routes = array( (string) ( $parts['path'] ?? '' ) );
        if ( isset( $parts['query'] ) ) {
            parse_str( (string) $parts['query'], $query );
            if ( is_string( $query['rest_route'] ?? null ) ) $routes[] = $query['rest_route'];
        }
        foreach ( $routes as $route ) {
            if ( preg_match( '~/(?:wp-json/)?(?:iarf-lms/v1/courses/[^/]+/attachments/[^/]+/download|free-library/v1/downloads/)~i', $route ) ) return '';
        }
        return esc_url_raw( $url, array( 'http', 'https' ) );
    }

    /**
     * Never expose a different, stale or hosted Library version in place of
     * the exact published external URL. An unavailable/malformed descriptor
     * fails closed and does not turn the attachment URL into a download.
     */
    private static function exact_link_descriptor( $descriptor, string $url ) {
        if ( ! is_array( $descriptor ) ) return $descriptor;
        $versions = (array) ( $descriptor['versions'] ?? array() );
        if ( ! $versions ) return new WP_Error( 'external_link_version_unavailable', '', array( 'status' => 404 ) );
        $matching = array();
        foreach ( $versions as $version ) {
            $version = (array) $version;
            if ( '' === (string) ( $version['external_url'] ?? '' )
                || '' !== (string) ( $version['reader_url'] ?? '' )
                || '' !== (string) ( $version['download_url'] ?? '' ) ) continue;
            if ( esc_url_raw( (string) $version['external_url'], array( 'http', 'https' ) ) === $url ) {
                $matching[] = $version;
            }
        }
        // Other ready versions may exist, but the published LMS placement must
        // never switch to one of them. No match or duplicate matches fail closed.
        if ( 1 !== count( $matching ) ) return new WP_Error( 'external_link_version_mismatch', '', array( 'status' => 409 ) );
        $descriptor['versions'] = $matching;
        return $descriptor;
    }

    /**
     * Resolve learner-facing choices for one attachment.
     *
     * $args: course_source_language, requested_language (explicit document
     * language), course_requested_language (course/user choice fallback),
     * explicit_item_id, user_id, context ('view'), for_editors (bool),
     * media_tracks, descriptors (optional pre-fetched map).
     *
     * The actual document language is never inferred from the course: it
     * comes only from Library descriptors. The course/user choice only
     * supplies the default *requested* language.
     *
     * A batch passes the exact primary pins it already resolved for the row as
     * $primary_pins; null means resolve them here.
     */
    public static function resolve( $attachment, $args = [], ?array $primary_pins = null ) {
        $attachment = (array) $attachment;
        $args = (array) $args;
        $source_language = self::normalize_language( $args['course_source_language'] ?? 'en' ) ?: 'en';
        $raw_requested = trim( (string) ( $args['requested_language'] ?? '' ) );
        if ( '' === $raw_requested ) $raw_requested = trim( (string) ( $args['course_requested_language'] ?? '' ) );
        $requested = '' === $raw_requested ? $source_language : self::normalize_language( $raw_requested );
        if ( ! $requested || 'und' === $requested ) $requested = $source_language;
        $explicit_item_id = (int) ( $args['explicit_item_id'] ?? 0 );
        $user_id = (int) ( $args['user_id'] ?? 0 );
        $context = (string) ( $args['context'] ?? 'view' );
        $for_editors = ! empty( $args['for_editors'] );
        $primary_item_id = (int) ( $attachment['library_item_id'] ?? 0 );
		$primary_version_id = self::primary_version_id( $attachment, $args );
        $external_link_url = 0 === $primary_version_id ? self::owned_external_link_url( $attachment ) : '';

        $options = [];
        foreach ( self::decode_stored_options( $attachment['document_options'] ?? [] ) as $entry ) {
            $clean = self::normalize_option( $entry, $primary_item_id );
            if ( is_wp_error( $clean ) ) continue;
            if ( isset( $options[$clean['library_item_id']] ) ) continue;
            $options[$clean['library_item_id']] = $clean;
        }

        $library_available = self::library_available();
        // Pin the exact published projection before any descriptor call so a
        // canonical source owned elsewhere still validates at its own item.
        if ( null === $primary_pins ) {
            $primary_pins = [];
            if ( $primary_item_id > 0 && $primary_version_id > 0 ) {
                $mapped = $library_available ? self::primary_projection_version( $primary_item_id, $primary_version_id ) : 0;
                $primary_pins = [ $mapped > 0 ? $mapped : $primary_version_id ];
            }
        }
        $descriptions = isset( $args['descriptors'] ) && is_array( $args['descriptors'] ) ? $args['descriptors'] : null;
        if ( null === $descriptions ) {
            $wanted = [];
			if ( $primary_item_id > 0 && ( $primary_version_id > 0 || '' !== $external_link_url ) ) {
				$wanted[ $primary_item_id ] = $primary_pins;
			}
            foreach ( $options as $option ) $wanted[$option['library_item_id']] = $option['version_ids'];
            $descriptions = $wanted ? self::describe_items( $wanted, $user_id, $context ) : [];
        }

        $choices = [];
        $primary_choice = null;
        if ( $primary_item_id > 0 ) {
			$primary_descriptor = $primary_version_id > 0
				? ( $descriptions[ $primary_item_id ] ?? null )
                : ( '' !== $external_link_url
                    ? self::exact_link_descriptor( $descriptions[ $primary_item_id ] ?? null, $external_link_url )
                    : new WP_Error( 'pinned_version_unavailable', '', array( 'status' => 404 ) ) );
			$primary_choice     = self::build_choice( null, $primary_item_id, $primary_pins, $primary_descriptor, true, $for_editors );
			$choices[]          = $primary_choice;
        }
        foreach ( $options as $option ) {
            $choices[] = self::build_choice( $option, $option['library_item_id'], $option['version_ids'], $descriptions[$option['library_item_id']] ?? null, false, $for_editors );
        }
        if ( ! $for_editors ) {
            // Learners see only records they may read. Unauthorized items and
            // non-primary items the Library answered 404 not found for are
            // omitted (editors keep them as diagnostics); an explicit request
            // for one still fails closed rather than guessing.
            $choices = array_values( array_filter( $choices, [ __CLASS__, 'learner_may_see_choice' ] ) );
        }

        $by_item = [];
        foreach ( $choices as $choice ) $by_item[$choice['library_item_id']] = $choice;
        $approved = array_keys( $by_item );

        $selection_error = null;
        $selected_item_id = $primary_item_id;
        $reason = $primary_item_id > 0 ? 'default_primary' : 'primary_only';

        if ( $explicit_item_id > 0 ) {
            if ( ! in_array( $explicit_item_id, $approved, true ) ) {
                $selection_error = [ 'code' => 'unknown_document_item', 'message' => 'That document is not an approved choice for this material.', 'status' => 404 ];
                $reason = 'fallback_to_primary';
            } elseif ( empty( $by_item[$explicit_item_id]['available'] ) ) {
                $selection_error = [ 'code' => 'document_unavailable', 'message' => 'That document choice is currently unavailable.', 'status' => 404, 'unavailable_reason' => $by_item[$explicit_item_id]['unavailable_reason'] ?? '' ];
                $reason = 'fallback_to_primary';
            } else {
                $selected_item_id = $explicit_item_id;
                $reason = 'explicit_choice';
            }
        } elseif ( $library_available ) {
            $match = self::match_language( $requested, $choices );
            if ( $match ) {
                $selected_item_id = $match['library_item_id'];
                $reason = $match['reason'];
                if ( (int) $selected_item_id === (int) $primary_item_id && $requested === $source_language ) {
                    // The canonical source read stays labeled as the default.
                    $reason = 'default_primary';
                }
            } elseif ( $primary_item_id > 0 && $requested !== $source_language ) {
                $reason = 'fallback_to_primary';
            }
        }

        $selected = $by_item[$selected_item_id] ?? null;
        $selected_version = $selected && ! empty( $selected['available'] )
            ? self::pick_version( $selected['versions'], $requested ) : null;
        $resolved_languages = $selected_version
            ? array_values( (array) ( $selected_version['language_codes'] ?? [] ) )
            : ( $selected ? array_values( (array) ( $selected['language_codes'] ?? [] ) ) : [] );
        // Fallback is derived from the selected document's actual languages,
        // never from comparing the request with the course source language.
        $fallback_used = self::selection_is_fallback( $requested, $resolved_languages, $selected_item_id, $primary_item_id, $source_language );

        $coverage = [];
        $coverage_partial = [];
        foreach ( $choices as $choice ) {
            if ( empty( $choice['available'] ) || ! empty( $choice['catalogue_only'] ) ) continue;
            $bucket = 'complete' === ( $choice['suitability'] ?? 'unknown' ) ? 'coverage' : 'coverage_partial';
            foreach ( (array) ( $choice['language_codes'] ?? [] ) as $code ) {
                $code = self::normalize_language( $code );
                if ( $code ) ${$bucket}[$code] = true;
            }
        }
        $coverage = array_keys( $coverage );
        sort( $coverage );
        $coverage_partial = array_keys( $coverage_partial );
        sort( $coverage_partial );

        return [
            'choices' => $choices,
            'selected_document_item_id' => (int) $selected_item_id,
            'document_requested_language' => $requested,
            'document_resolved_languages' => $resolved_languages,
            'document_fallback_used' => (bool) $fallback_used,
            'document_selection_reason' => $reason,
            'document_coverage' => $coverage,
            'document_coverage_partial' => $coverage_partial,
            'selection_error' => $selection_error,
            'legacy_translated_documents' => self::legacy_inventory( $args['media_tracks'] ?? [], (int) ( $attachment['id'] ?? 0 ) ),
            'library_available' => $library_available,
        ];
    }

    /**
     * Whether a choice record may appear in a learner-facing list.
     *
     * Available records always may. Unavailable records are omitted when the
     * Library answer denies access (status 401 or 403, or an auth marker in
     * the reason) and, for non-primary choices only, when the Library
     * answered 404 with a not-found reason for the item itself: the item is
     * absent or not visible to this learner. The primary choice stays under
     * that 404 rule because it is the selection fallback anchor; filtering
     * it out would leave selected_document_item_id pointing outside the
     * learner list. Other unavailable reasons keep their entry, including
     * pinned_version_unavailable, which the resolver itself reports (with
     * status 404 for the primary) when no exact pinned version is present.
     */
    private static function learner_may_see_choice( $choice ) {
        $choice = (array) $choice;
        if ( ! empty( $choice['available'] ) ) return true;
        $reason = (string) ( $choice['unavailable_reason'] ?? '' );
        $status = (int) ( $choice['unavailable_status'] ?? 0 );
        if ( 401 === $status || 403 === $status ) return false;
        if ( 404 === $status && empty( $choice['is_primary'] ) && false !== stripos( $reason, 'not_found' ) ) return false;
        foreach ( [ 'forbidden', 'unauthorized', 'unauthorised', 'denied', 'private' ] as $marker ) {
            if ( false !== stripos( $reason, $marker ) ) return false;
        }
        return true;
    }

    /**
     * Fallback is true unless the requested language is one of the selected
     * document's actual descriptor languages. Records with unknown languages
     * only avoid the flag for the legacy default primary read.
     */
    private static function selection_is_fallback( $requested, array $selected_languages, $selected_item_id, $primary_item_id, $source_language ) {
        $requested_lc = strtolower( (string) $requested );
        foreach ( $selected_languages as $code ) {
            if ( strtolower( (string) $code ) === $requested_lc ) return false;
        }
        if ( ! $selected_languages && (int) $selected_item_id === (int) $primary_item_id && $requested === $source_language ) return false;
        return true;
    }

    /**
     * Resolve many attachments with batched Library calls.
     *
     * One union fetch per item serves every placement; when the same item is
     * pinned differently across placements, an errored union result is
     * isolated per placement pin-set so one placement's foreign pin can never
     * sink (or validate) another placement. Projection lookups are shared by
     * the rows of this call only.
     */
    public static function resolve_many( array $attachments, $args = [] ) {
        $outer_memo            = self::$projection_memo;
        self::$projection_memo = array();
        try {
            return self::resolve_rows( $attachments, $args );
        } finally {
            self::$projection_memo = $outer_memo;
        }
    }

    /** The rows of resolve_many(); the projection memo is already open. */
    private static function resolve_rows( array $attachments, $args = [] ) {
        $args = (array) $args;
        $user_id = (int) ( $args['user_id'] ?? 0 );
        $context = (string) ( $args['context'] ?? 'view' );
        $library_available = self::library_available();
        $wanted = [];
        $pin_sets_by_item = [];
        $decoded = [];
        foreach ( $attachments as $index => $attachment ) {
            $attachment = (array) $attachment;
            $primary_item_id = (int) ( $attachment['library_item_id'] ?? 0 );
			$primary_version_id = self::primary_version_id( $attachment, $args );
            $options = [];
            foreach ( self::decode_stored_options( $attachment['document_options'] ?? [] ) as $entry ) {
                $clean = self::normalize_option( $entry, $primary_item_id );
                if ( is_wp_error( $clean ) ) continue;
                if ( isset( $options[$clean['library_item_id']] ) ) continue;
                $options[$clean['library_item_id']] = $clean;
            }
            $primary_pins = [];
            if ( $primary_item_id > 0 && $primary_version_id > 0 ) {
                $mapped = $library_available ? self::primary_projection_version( $primary_item_id, $primary_version_id ) : 0;
                $primary_pins = [ $mapped > 0 ? $mapped : $primary_version_id ];
            }
            $decoded[$index] = [ 'attachment' => $attachment, 'options' => $options, 'primary_pins' => $primary_pins ];
            $register = static function( $item_id, array $pins ) use ( &$wanted, &$pin_sets_by_item ) {
                $item_id = (int) $item_id;
                if ( $item_id < 1 ) return;
                $pins = array_values( array_unique( array_filter( array_map( 'intval', $pins ) ) ) );
                sort( $pins, SORT_NUMERIC );
                $key = implode( ',', $pins );
                $pin_sets_by_item[$item_id][$key] = $pins;
                foreach ( $wanted[$item_id] ?? [] as $existing ) {
                    if ( ! in_array( $existing, $pins, true ) ) $pins[] = $existing;
                }
                sort( $pins, SORT_NUMERIC );
                $wanted[$item_id] = $pins;
            };
			if ( $primary_item_id > 0 && ( $primary_version_id > 0 || '' !== self::owned_external_link_url( $attachment ) ) ) {
				$register( $primary_item_id, $primary_pins );
			}
            foreach ( $options as $option ) $register( $option['library_item_id'], $option['version_ids'] );
        }
        $needs_isolation = [];
        foreach ( $pin_sets_by_item as $item_id => $sets ) {
            if ( count( $sets ) > 1 ) $needs_isolation[$item_id] = true;
        }
        $descriptions = $wanted ? self::describe_items( $wanted, $user_id, $context ) : [];
        // Isolate errored multi-pin items per placement pin-set.
        $isolated = [];
        foreach ( $decoded as $index => $row ) {
            $row_descriptors = $descriptions;
            if ( $needs_isolation ) {
                $placement_pins = [];
				if ( (int) ( $row['attachment']['library_item_id'] ?? 0 ) > 0 && $row['primary_pins'] ) {
                    $placement_pins[(int) $row['attachment']['library_item_id']] = $row['primary_pins'];
                }
                foreach ( $row['options'] as $option ) $placement_pins[$option['library_item_id']] = $option['version_ids'];
                foreach ( $placement_pins as $item_id => $pins ) {
                    if ( empty( $needs_isolation[$item_id] ) ) continue;
					// An unpinned curated option discovers its own formats, not
                    // the narrower union pinned by other placements.
                    $needs_discovery = ! $pins && ! empty( $wanted[$item_id] );
                    if ( ! $needs_discovery && ! is_wp_error( $descriptions[$item_id] ?? null ) ) continue;
                    $key = $item_id . ':' . implode( ',', $pins );
                    if ( ! array_key_exists( $key, $isolated ) ) {
                        $isolated[$key] = self::describe_item( $item_id, $pins, $user_id, $context );
                    }
                    $row_descriptors[$item_id] = $isolated[$key];
                }
            }
            $row_args = $args;
            $row_args['descriptors'] = $row_descriptors;
            $decoded[$index]['result'] = self::resolve( $row['attachment'], $row_args, $row['primary_pins'] );
        }
        $results = [];
        foreach ( $decoded as $index => $row ) $results[$index] = $row['result'];
        return $results;
    }

    /**
     * Pick the downloadable target for the resolved selection. Hosted choices
     * resolve to the canonical Library download route; catalogue-only or
     * external choices are honest (external_url or an explicit unavailable
     * error, never a fake Download).
     */
    public static function resolve_download( $attachment, $args = [] ) {
        $resolution = self::resolve( $attachment, $args );
        if ( ! empty( $resolution['selection_error'] ) ) {
            $error = $resolution['selection_error'];
            return new WP_Error( $error['code'], $error['message'], [ 'status' => (int) ( $error['status'] ?? 404 ) ] );
        }
        foreach ( $resolution['choices'] as $choice ) {
            if ( (int) $choice['library_item_id'] !== (int) $resolution['selected_document_item_id'] ) continue;
            if ( empty( $choice['available'] ) ) {
                return new WP_Error( 'document_unavailable', 'That document choice is currently unavailable.', [ 'status' => 404, 'unavailable_reason' => $choice['unavailable_reason'] ?? '' ] );
            }
            $requested = $resolution['document_requested_language'];
            $version = self::pick_version( $choice['versions'], $requested );
            if ( ! $version ) {
                return new WP_Error( 'download_unavailable', 'That document choice has no downloadable file. It is a catalogue record only.', [ 'status' => 404 ] );
            }
            if ( '' !== ( $version['download_url'] ?? '' ) ) {
                return [ 'route' => '/free-library/v1/downloads/version/' . (int) $version['id'] ];
            }
            if ( '' !== ( $version['external_url'] ?? '' ) ) {
                return [ 'url' => $version['external_url'] ];
            }
            return new WP_Error( 'download_unavailable', 'That document choice has no downloadable file. It is a catalogue record only.', [ 'status' => 404 ] );
        }
        return new WP_Error( 'document_unavailable', 'That document choice is currently unavailable.', [ 'status' => 404 ] );
    }

    /**
     * Validate working alternatives for a publication candidate.
     *
     * Invalid, newly revoked, or foreign pins BLOCK the candidate with an
     * actionable WP_Error; the previous published snapshot stays intact
     * because no new revision is created. Options are never silently dropped
     * and a course is never published altered. When the Library service is
     * absent, only byte-identical last-good pins pass (anything new or
     * changed blocks until it can be validated).
     *
     * @return array{options: array, warnings: array}|WP_Error
     */
    public static function validate_options_for_publication( $attachment, $last_published_options = [], $args = [] ) {
        $attachment = (array) $attachment;
        $args = (array) $args;
        $primary_item_id = (int) ( $attachment['library_item_id'] ?? 0 );
        $attachment_id = (int) ( $attachment['id'] ?? 0 );
        $working = self::normalize_options( self::decode_stored_options( $attachment['document_options'] ?? [] ), $primary_item_id );
        if ( is_wp_error( $working ) ) {
            $data = $working->get_error_data();
            if ( ! is_array( $data ) ) $data = [];
            $data['attachment_id'] = $attachment_id;
            $working->add_data( $data );
            return $working;
        }
        $last_good = self::retain_last_good_options(
            self::decode_stored_options( $attachment['document_options'] ?? [] ),
            $last_published_options,
            $primary_item_id
        );
        if ( ! self::library_available() ) {
            foreach ( $working as $option ) {
                if ( ! isset( $last_good[$option['library_item_id']] ) || $last_good[$option['library_item_id']] !== $option ) {
                    return new WP_Error( 'library_unavailable_document_validation', 'The Library service is unavailable, so new or changed document alternatives cannot be validated. Retry when it is available; the last published pins remain intact.', [ 'status' => 503, 'attachment_id' => $attachment_id, 'library_item_id' => $option['library_item_id'] ] );
                }
            }
            return [ 'options' => $working, 'warnings' => [ [ 'attachment_id' => $attachment_id, 'code' => 'document_validation_deferred', 'message' => 'Document alternatives match the last published pins; Library validation was deferred.' ] ] ];
        }
        $wanted = [];
        foreach ( $working as $option ) $wanted[$option['library_item_id']] = $option['version_ids'];
        $described = self::describe_items( $wanted, 0, 'view' );
        foreach ( $working as $option ) {
            $descriptor = $described[$option['library_item_id']] ?? null;
            $choice = self::build_choice( $option, $option['library_item_id'], $option['version_ids'], $descriptor, false, true );
            if ( empty( $choice['available'] ) ) {
                return new WP_Error( 'invalid_document_alternative', 'A curated document alternative failed publication validation. Remove it or fix its pins before publishing; the last published pins remain intact.', [ 'status' => 409, 'attachment_id' => $attachment_id, 'library_item_id' => $option['library_item_id'], 'unavailable_reason' => $choice['unavailable_reason'] ?? '' ] );
            }
            if ( ! $option['version_ids'] && empty( $choice['catalogue_only'] ) ) {
                // Working saves may discover current ready formats, but a
                // publication candidate must carry exact pins for any hosted
                // alternative. Catalogue-only/external choices stay
                // deliberate with empty pins.
                return new WP_Error( 'invalid_document_alternative', 'A curated hosted document alternative requires explicit version pins before publishing; the last published pins remain intact.', [ 'status' => 409, 'attachment_id' => $attachment_id, 'library_item_id' => $option['library_item_id'], 'unavailable_reason' => 'version_pins_required' ] );
            }
        }
        return [ 'options' => $working, 'warnings' => [] ];
    }

    /**
     * Pure last-good comparison: working options byte-identical to published
     * pins, keyed by item. Testable without the Library service.
     */
    public static function retain_last_good_options( $working_stored, $last_published_stored, $primary_item_id = 0 ) {
        $last_good = [];
        foreach ( self::decode_stored_options( $last_published_stored ) as $entry ) {
            $clean = self::normalize_option( $entry, $primary_item_id );
            if ( is_wp_error( $clean ) ) continue;
            $last_good[$clean['library_item_id']] = $clean;
        }
        $kept = [];
        foreach ( self::decode_stored_options( $working_stored ) as $entry ) {
            $clean = self::normalize_option( $entry, $primary_item_id );
            if ( is_wp_error( $clean ) ) continue;
            if ( isset( $last_good[$clean['library_item_id']] ) && $last_good[$clean['library_item_id']] === $clean ) {
                $kept[$clean['library_item_id']] = $clean;
            }
        }
        return $kept;
    }

    /** Read-only inventory of legacy translated_document tracks, never lineage. */
    public static function legacy_inventory( $media_tracks, $attachment_id ) {
        $inventory = [];
        foreach ( (array) $media_tracks as $track ) {
            $track = (array) $track;
            if ( 'attachment' !== (string) ( $track['entity_type'] ?? '' ) ) continue;
            if ( (int) ( $track['entity_id'] ?? 0 ) !== (int) $attachment_id ) continue;
            if ( 'translated_document' !== sanitize_key( $track['role'] ?? '' ) ) continue;
            $inventory[] = [
                'track_id' => (int) ( $track['id'] ?? 0 ),
                'language_code' => self::normalize_language( $track['language_code'] ?? $track['language'] ?? '' ) ?: 'und',
                'readiness_status' => sanitize_key( $track['readiness_status'] ?? '' ),
                'review_note' => 'Legacy translated-document track. Create a separate Library item for this translation and add it as a document_options entry; this track is read-only inventory and is never auto-converted.',
            ];
        }
        return $inventory;
    }

    private static function build_choice( $option, $item_id, $pins, $descriptor, $is_primary, $for_editors ) {
        $option = is_array( $option ) ? $option : [];
        $base = [
            'library_item_id' => (int) $item_id,
            'title' => '',
            'language_codes' => [],
            'edition_label' => '',
            'contributors' => [],
            'provenance' => [],
            'versions' => [],
            'metadata_only' => false,
            'catalogue_only' => false,
            'preferred_languages' => array_values( (array) ( $option['preferred_languages'] ?? [] ) ),
            'label' => (string) ( $option['label'] ?? '' ),
            'suitability' => (string) ( $option['suitability'] ?? ( $is_primary ? 'complete' : 'unknown' ) ),
            'scope_note' => (string) ( $option['scope_note'] ?? '' ),
            'is_primary' => (bool) $is_primary,
            'available' => false,
            'unavailable_reason' => '',
            'unavailable_status' => 0,
        ];
        if ( is_wp_error( $descriptor ) ) {
            $base['unavailable_reason'] = $descriptor->get_error_code() ?: 'library_document_unavailable';
            $data = $descriptor->get_error_data();
            $base['unavailable_status'] = (int) ( is_array( $data ) ? ( $data['status'] ?? 0 ) : 0 );
            return $base;
        }
        if ( ! is_array( $descriptor ) ) {
            $base['unavailable_reason'] = 'library_document_service_unavailable';
            $base['unavailable_status'] = 503;
            return $base;
        }
        $base['title'] = (string) ( $descriptor['title'] ?? '' );
        $base['edition_label'] = (string) ( $descriptor['edition_label'] ?? '' );
        $base['metadata_only'] = ! empty( $descriptor['metadata_only'] );
        $base['contributors'] = self::sanitize_descriptor_contributors( $descriptor['contributors'] ?? [] );
        $base['provenance'] = self::sanitize_descriptor_provenance( $descriptor['provenance'] ?? [] );
        $languages = [];
        foreach ( (array) ( $descriptor['language_codes'] ?? [] ) as $code ) {
            $code = self::normalize_language( $code );
            if ( $code ) $languages[] = $code;
        }
        $versions = [];
        foreach ( (array) ( $descriptor['versions'] ?? [] ) as $version ) {
            $version = (array) $version;
            $version_id = (int) ( $version['id'] ?? 0 );
            if ( $version_id < 1 ) continue;
            if ( $pins && ! in_array( $version_id, $pins, true ) ) continue;
            $version_languages = [];
            foreach ( (array) ( $version['language_codes'] ?? [] ) as $code ) {
                $code = self::normalize_language( $code );
                if ( $code ) $version_languages[] = $code;
            }
            $versions[] = [
                'id' => $version_id,
                'language_codes' => array_values( array_unique( $version_languages ) ),
                'file_type' => (string) ( $version['file_type'] ?? '' ),
                'label' => (string) ( $version['label'] ?? '' ),
                'reader_url' => (string) ( $version['reader_url'] ?? '' ),
                'download_url' => (string) ( $version['download_url'] ?? '' ),
                'external_url' => (string) ( $version['external_url'] ?? '' ),
            ];

        }
        // Public descriptors are only permitted ready main document files.
        // The Library service enforces readiness; on this side drop versions
        // with no addressable file for public reads.
        if ( ! $for_editors ) {
            $versions = array_values( array_filter( $versions, static function( $version ) {
                return '' !== ( $version['reader_url'] ?? '' ) || '' !== ( $version['download_url'] ?? '' ) || '' !== ( $version['external_url'] ?? '' );
            } ) );
        }
        // For hosted files the exact selected versions are the language
        // authority. Catalogue label languages and unpinned siblings must not
        // inflate coverage. Metadata-only records retain bibliographic labels.
        if ( $versions && self::versions_have_hosted_file( $versions ) ) {
            $languages = [];
            foreach ( $versions as $version ) {
                foreach ( $version['language_codes'] as $code ) $languages[] = $code;
            }
        }
        $base['versions'] = $versions;
        $base['language_codes'] = array_values( array_unique( $languages ) );
        if ( ! empty( $descriptor['permalink'] ) ) $base['permalink'] = (string) $descriptor['permalink'];

        if ( $pins ) {
            // Exact pins were validated by describe(); only pinned versions
            // may be served, never an arbitrary sibling file.
            $pinned = [];
            foreach ( $versions as $version ) {
                if ( in_array( $version['id'], $pins, true ) ) $pinned[] = $version;
            }
            if ( count( $pinned ) !== count( $pins ) ) {
                $base['versions'] = $pinned;
                $base['unavailable_reason'] = 'pinned_version_unavailable';
                return $base;
            }
            $base['versions'] = $pinned;
            $base['catalogue_only'] = ! self::versions_have_hosted_file( $pinned );
            $base['available'] = true;
            return $base;
        }
        if ( $base['metadata_only'] || ! $versions || ! self::versions_have_hosted_file( $versions ) ) {
            // Deliberate catalogue-only/external choice: honest, no Download,
            // and never readable-translation coverage.
            $base['available'] = true;
            $base['catalogue_only'] = true;
            return $base;
        }
        if ( $is_primary ) {
            $base['available'] = true;
            return $base;
        }
        if ( $for_editors ) {
            // Empty pins discover current ready main document formats.
            $base['available'] = true;
            $base['discovered_versions'] = true;
            return $base;
        }
        $base['unavailable_reason'] = 'version_pins_required';
        return $base;
    }

    private static function match_language( $requested, array $choices ) {
        $requested = self::normalize_language( $requested );
        if ( ! $requested || 'und' === $requested ) return null;
        $requested_lc = strtolower( $requested );
        // Readable candidates only: available, with a hosted file, never
        // catalogue-only listings. The primary competes on equal footing.
        $readable = array_values( array_filter( $choices, static function( $choice ) {
            return ! empty( $choice['available'] ) && empty( $choice['catalogue_only'] );
        } ) );
        $exact = [];
        foreach ( $readable as $choice ) {
            $languages = array_map( 'strtolower', (array) ( $choice['language_codes'] ?? [] ) );
            if ( in_array( $requested_lc, $languages, true ) ) $exact[] = $choice;
        }
        if ( $exact ) {
            // Curator preference breaks ties among actual complete language
            // matches, so a preferred second translation wins over the first
            // exact. Preference alone (without an actual language match) or
            // on a supplementary/unknown partial never wins automatically.
            foreach ( $exact as $choice ) {
                if ( 'complete' !== ( $choice['suitability'] ?? 'unknown' ) ) continue;
                $preferred = array_map( 'strtolower', (array) ( $choice['preferred_languages'] ?? [] ) );
                if ( in_array( $requested_lc, $preferred, true ) ) {
                    return [ 'library_item_id' => $choice['library_item_id'], 'reason' => 'preferred_language' ];
                }
            }
            // Complete records first, canonical primary before alternatives;
            // supplementary/unknown partials never win automatically.
            $complete = array_values( array_filter( $exact, static function( $choice ) {
                return 'complete' === ( $choice['suitability'] ?? 'unknown' );
            } ) );
            if ( $complete ) {
                usort( $complete, static function( $left, $right ) {
                    $left_primary = ! empty( $left['is_primary'] ) ? 0 : 1;
                    $right_primary = ! empty( $right['is_primary'] ) ? 0 : 1;
                    if ( $left_primary !== $right_primary ) return $left_primary <=> $right_primary;
                    return (int) ( $left['library_item_id'] ?? 0 ) <=> (int) ( $right['library_item_id'] ?? 0 );
                } );
                return [ 'library_item_id' => $complete[0]['library_item_id'], 'reason' => 'language_match' ];
            }
            // An exact supplementary/partial edition must not mask an
            // available complete edition in the requested language's chain.
        }
        // RFC 4647-style chain fallback across readable complete records
        // (preferred first, then primary, then alternatives).
        $chain = self::fallback_chain( $requested );
        $complete = array_values( array_filter( $readable, static function( $choice ) {
            return 'complete' === ( $choice['suitability'] ?? 'unknown' );
        } ) );
        $ranked = [];
        foreach ( $complete as $choice ) {
            $preferred = array_map( 'strtolower', (array) ( $choice['preferred_languages'] ?? [] ) );
            $ranked[] = [
                'choice' => $choice,
                'preferred' => in_array( $requested_lc, $preferred, true ),
                'primary' => ! empty( $choice['is_primary'] ),
            ];
        }
        usort( $ranked, static function( $left, $right ) {
            if ( $left['preferred'] !== $right['preferred'] ) return ( $right['preferred'] ? 1 : 0 ) <=> ( $left['preferred'] ? 1 : 0 );
            if ( $left['primary'] !== $right['primary'] ) return ( $right['primary'] ? 1 : 0 ) <=> ( $left['primary'] ? 1 : 0 );
            return (int) ( $left['choice']['library_item_id'] ?? 0 ) <=> (int) ( $right['choice']['library_item_id'] ?? 0 );
        } );
        foreach ( $chain as $depth => $candidate ) {
            if ( 0 === $depth ) continue;
            foreach ( $ranked as $row ) {
                $languages = array_map( 'strtolower', (array) ( $row['choice']['language_codes'] ?? [] ) );
                if ( in_array( strtolower( $candidate ), $languages, true ) ) {
                    return [
                        'library_item_id' => $row['choice']['library_item_id'],
                        'reason' => $row['preferred'] ? 'preferred_language' : 'language_match',
                    ];
                }
            }
        }
        return null;
    }

    /** Only versions carrying a hosted file count as readable content. */
    private static function versions_have_hosted_file( array $versions ) {
        foreach ( $versions as $version ) {
            $version = (array) $version;
            if ( '' !== ( $version['reader_url'] ?? '' ) || '' !== ( $version['download_url'] ?? '' ) ) return true;
        }
        return false;
    }

    /** Bounded contributor passthrough for reader UIs (canonical translator). */
    private static function sanitize_descriptor_contributors( $contributors ) {
        $clean = [];
        foreach ( (array) $contributors as $contributor ) {
            if ( count( $clean ) >= 50 ) break;
            $contributor = (array) $contributor;
            $name = sanitize_text_field( $contributor['name'] ?? '' );
            if ( '' === $name ) continue;
            $clean[] = [
                'id' => (int) ( $contributor['id'] ?? 0 ),
                'name' => $name,
                'role' => sanitize_key( $contributor['role'] ?? '' ),
            ];
        }
        return $clean;
    }

    /** Bounded public provenance passthrough for reader UIs. */
    private static function sanitize_descriptor_provenance( $provenance ) {
        if ( ! is_array( $provenance ) ) return [];
        $clean = [];
        foreach ( $provenance as $key => $value ) {
            if ( count( $clean ) >= 20 ) break;
            if ( ! is_scalar( $value ) && null !== $value ) continue;
            $key = sanitize_key( (string) $key );
            if ( '' === $key ) continue;
            $clean[$key] = is_bool( $value ) ? $value : sanitize_text_field( (string) $value );
        }
        return $clean;
    }

    private static function pick_version( array $versions, $requested_language ) {
        if ( ! $versions ) return null;
        $chain = self::fallback_chain( $requested_language );
        foreach ( $chain as $candidate ) {
            foreach ( $versions as $version ) {
                foreach ( (array) ( $version['language_codes'] ?? [] ) as $code ) {
                    if ( 0 === strcasecmp( (string) $code, (string) $candidate ) ) return $version;
                }
            }
        }
        foreach ( [ 'reader_url', 'download_url', 'external_url' ] as $action ) {
            foreach ( $versions as $version ) {
                if ( '' !== ( $version[$action] ?? '' ) ) return $version;
            }
        }
        return null;
    }

    private static function normalize_language( $value ) {
        if ( class_exists( 'IARF_LMS_Localization_Service' ) && method_exists( 'IARF_LMS_Localization_Service', 'normalize_language' ) ) {
            return IARF_LMS_Localization_Service::normalize_language( $value );
        }
        $value = strtolower( trim( str_replace( '_', '-', (string) $value ) ) );
        return preg_match( '/^[a-z]{2,8}(-[a-z0-9]{1,8})*$/', $value ) ? $value : '';
    }

    private static function fallback_chain( $value ) {
        if ( class_exists( 'IARF_LMS_Localization_Service' ) && method_exists( 'IARF_LMS_Localization_Service', 'language_fallback_chain' ) ) {
            return IARF_LMS_Localization_Service::language_fallback_chain( $value );
        }
        $value = self::normalize_language( $value );
        if ( ! $value ) return [];
        $parts = explode( '-', $value );
        $chain = [];
        while ( $parts ) {
            $chain[] = implode( '-', $parts );
            array_pop( $parts );
        }
        return $chain;
    }
}
