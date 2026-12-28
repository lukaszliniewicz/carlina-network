<?php
/**
 * The text of LMS-published calendar events in other languages.
 *
 * The Calendar decides whether an event has an equivalent in one place,
 * `iarf_cal_event_equivalents()`. For an event the LMS publishes it asks this
 * file, which stays on the Network side of the module boundary: the embedded
 * Calendar never reads LMS records itself.
 *
 * An LMS event (one parent session of a published course) has an equivalent
 * in language L exactly when:
 *
 * - its course has an equivalent in L (`iarf_network_course_equivalents()`, the
 *   same rule that serves the prefixed course page, so a course that is not
 *   served in L never lends its events an L page);
 * - the event still carries the text of the course's published snapshot, so a
 *   translation is never paired with text it was not made for;
 * - the snapshot holds a published, current L localisation of that session,
 *   complete for the fields the session has (title, description);
 * - L is not the course's source language.
 *
 * The title is composed exactly as the publication integration composes the
 * English event title, from the localised course title (or the course title
 * when the course itself has no L title) and the localised session title. The
 * description is the localised session description. No event translation rows
 * or runs are involved.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The course record behind an LMS event, memoised per request.
 *
 * @param int $course_id Course identifier.
 * @return object|null
 */
function iarf_network_lms_event_course( int $course_id ): ?object {
	if ( $course_id < 1 || ! class_exists( 'IARF_Course_Service' ) ) {
		return null;
	}
	if ( ! isset( $GLOBALS['iarf_network_lms_event_courses'] ) || ! is_array( $GLOBALS['iarf_network_lms_event_courses'] ) ) {
		$GLOBALS['iarf_network_lms_event_courses'] = array();
	}
	if ( ! array_key_exists( $course_id, $GLOBALS['iarf_network_lms_event_courses'] ) ) {
		try {
			$course = ( new IARF_Course_Service() )->get_course_record( $course_id );
		} catch ( Throwable $error ) {
			$course = null;
		}
		$GLOBALS['iarf_network_lms_event_courses'][ $course_id ] = is_object( $course ) ? $course : null;
	}
	return $GLOBALS['iarf_network_lms_event_courses'][ $course_id ];
}

/**
 * A course's published snapshot and when it was published, memoised per request.
 *
 * @param object $course Course record.
 * @return array{payload:array<string,mixed>,published_at:string}|null
 */
function iarf_network_lms_event_snapshot( $course ): ?array {
	$course_id = (int) ( $course->id ?? 0 );
	$revision  = (int) ( $course->published_revision_id ?? 0 );
	if ( $course_id < 1 || $revision < 1 || ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) {
		return null;
	}
	if ( ! isset( $GLOBALS['iarf_network_lms_event_snapshots'] ) || ! is_array( $GLOBALS['iarf_network_lms_event_snapshots'] ) ) {
		$GLOBALS['iarf_network_lms_event_snapshots'] = array();
	}
	if ( array_key_exists( $course_id, $GLOBALS['iarf_network_lms_event_snapshots'] ) ) {
		return $GLOBALS['iarf_network_lms_event_snapshots'][ $course_id ];
	}
	$GLOBALS['iarf_network_lms_event_snapshots'][ $course_id ] = null;
	try {
		// The course rule has already checked the overview, archived included.
		$payload = ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id, false );
	} catch ( Throwable $error ) {
		return null;
	}
	if ( ! is_array( $payload ) ) {
		return null;
	}
	global $wpdb;
	$published_at = '';
	if ( isset( $wpdb ) && is_object( $wpdb ) ) {
		$value        = $wpdb->get_var( $wpdb->prepare( 'SELECT published_at FROM %i WHERE id = %d', $wpdb->prefix . 'iarf_lms_course_revisions', $revision ) );
		$published_at = is_string( $value ) ? $value : '';
	}
	$GLOBALS['iarf_network_lms_event_snapshots'][ $course_id ] = array(
		'payload'      => $payload,
		'published_at' => $published_at,
	);
	return $GLOBALS['iarf_network_lms_event_snapshots'][ $course_id ];
}

/**
 * Plain text for comparing an event title with a composed one.
 *
 * @param mixed $value Title.
 * @return string
 */
function iarf_network_lms_event_title_key( $value ): string {
	$text = html_entity_decode( wp_strip_all_tags( (string) $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	return trim( (string) ( preg_replace( '/\s+/u', ' ', $text ) ?? $text ) );
}

/**
 * Whether a localised field has text.
 *
 * @param mixed $value Field value.
 * @return bool
 */
function iarf_network_lms_event_text_present( $value ): bool {
	return '' !== trim( wp_strip_all_tags( (string) $value ) );
}

/**
 * Published, current localisations of one snapshot in one language.
 *
 * @param array<int,mixed> $localizations Snapshot localisations.
 * @param string           $language      Primary language subtag.
 * @return array<string,array<string,mixed>> entity_type:entity_id => row.
 */
function iarf_network_lms_event_localizations( array $localizations, string $language ): array {
	$map = array();
	foreach ( $localizations as $row ) {
		$row = (array) $row;
		$tag = iarf_network_primary_language( iarf_network_normalize_language( $row['language'] ?? $row['language_code'] ?? '' ) );
		if ( $tag !== $language ) {
			continue;
		}
		if ( 'published' !== (string) ( $row['status'] ?? $row['workflow_status'] ?? '' ) || ! empty( $row['is_stale'] ) ) {
			continue;
		}
		$map[ (string) ( $row['entity_type'] ?? '' ) . ':' . (int) ( $row['entity_id'] ?? 0 ) ] = $row;
	}
	return $map;
}

/**
 * Localised texts of LMS events: event id => language => text.
 *
 * Rows the Calendar passes are its LMS event candidates (approved, public,
 * `single` or `parent`, `source_type` `iarf_lms`). Anything that cannot be
 * read has no equivalent.
 *
 * @param array<int,array<string,mixed>> $rows      Event rows.
 * @param list<string>                   $languages Launch languages.
 * @return array<int,array<string,array{title:string,html:string,published_at:string}>>
 */
function iarf_network_lms_event_equivalent_texts( array $rows, array $languages ): array {
	if ( array() === $rows || array() === $languages
		|| ! class_exists( 'IARF_LMS_Course_Publication_Integration_Service' )
		|| ! function_exists( 'iarf_network_course_equivalents' ) ) {
		return array();
	}
	$texts = array();
	foreach ( $rows as $row ) {
		$row        = (array) $row;
		$event_id   = (int) ( $row['id'] ?? 0 );
		$course_id  = (int) ( $row['source_id'] ?? 0 );
		$session_id = (int) ( $row['source_sub_id'] ?? 0 );
		if ( $event_id < 1 || $course_id < 1 || $session_id < 1 || 'iarf_lms' !== (string) ( $row['source_type'] ?? '' ) ) {
			continue;
		}
		$course = iarf_network_lms_event_course( $course_id );
		if ( null === $course ) {
			continue;
		}
		$served = array_values( array_intersect( $languages, array_keys( iarf_network_course_equivalents( $course ) ) ) );
		if ( array() === $served ) {
			continue;
		}
		$published = iarf_network_lms_event_snapshot( $course );
		if ( null === $published ) {
			continue;
		}
		$payload = $published['payload'];
		$indexed = array();
		$session = null;
		foreach ( (array) ( $payload['syllabus'] ?? array() ) as $entry ) {
			$entry = (object) $entry;
			$indexed[ (int) ( $entry->id ?? 0 ) ] = array( 'row' => $entry );
			if ( (int) ( $entry->id ?? 0 ) === $session_id && 0 === (int) ( $entry->parent_id ?? 0 ) ) {
				$session = $entry;
			}
		}
		if ( null === $session ) {
			continue;
		}
		$source_course = (object) array_merge( (array) ( $payload['course'] ?? array() ), array( 'id' => $course_id ) );
		$english       = IARF_LMS_Course_Publication_Integration_Service::calendar_event_title( $source_course, $session, $indexed );
		if ( iarf_network_lms_event_title_key( $english ) !== iarf_network_lms_event_title_key( $row['title'] ?? '' ) ) {
			continue;
		}

		// The course rule never serves a course in its own language; the event
		// keeps that guarantee even if an answer said otherwise.
		$source_language         = iarf_network_primary_language( iarf_network_normalize_language( $source_course->source_language ?? '' ) );
		$session_has_title       = iarf_network_lms_event_text_present( $session->title ?? '' );
		$session_has_description = iarf_network_lms_event_text_present( $session->description ?? '' );
		foreach ( $served as $language ) {
			if ( (string) $language === $source_language ) {
				continue;
			}
			$map          = iarf_network_lms_event_localizations( (array) ( $payload['localizations'] ?? array() ), (string) $language );
			$localization = $map[ 'syllabus:' . $session_id ] ?? null;
			if ( null === $localization
				|| ( ! $session_has_title && ! $session_has_description )
				|| ( $session_has_title && ! iarf_network_lms_event_text_present( $localization['title'] ?? '' ) )
				|| ( $session_has_description && ! iarf_network_lms_event_text_present( $localization['description'] ?? '' ) ) ) {
				continue;
			}
			$localized_course = clone $source_course;
			$course_text      = $map[ 'course:' . $course_id ] ?? null;
			if ( null !== $course_text && iarf_network_lms_event_text_present( $course_text['title'] ?? '' ) ) {
				$localized_course->title = sanitize_text_field( (string) $course_text['title'] );
			}
			$localized_session        = clone $session;
			$localized_session->title = $session_has_title ? sanitize_text_field( (string) $localization['title'] ) : '';
			$texts[ $event_id ][ (string) $language ] = array(
				'title'        => IARF_LMS_Course_Publication_Integration_Service::calendar_event_title( $localized_course, $localized_session, $indexed ),
				'html'         => $session_has_description ? wp_kses_post( (string) $localization['description'] ) : '',
				'published_at' => (string) $published['published_at'],
			);
		}
	}
	return $texts;
}
