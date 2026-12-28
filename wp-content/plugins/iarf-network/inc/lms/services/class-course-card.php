<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The part of a published course that the catalogue list takes from its
 * immutable snapshot for a reader who is not managing the course: the course
 * fields a card shows, the sessions, and the published language and relationship
 * records.
 *
 * A published revision changes only when a failed release is rolled back (forget()),
 * so the card of a revision is kept in the object cache under the revision id and the
 * format number. Publishing creates a
 * new revision id; taking a course back removes it from the published list. Who
 * may see the course, its contributors, its slug and its group are never held
 * here: the list reads those from the live row on every request.
 */
final class IARF_LMS_Course_Card {
	/** Bump when the card's shape or the rules that build it change. */
	const FORMAT = 2;

	const CACHE_GROUP = 'iarf_lms_course_cards';

	/** Course fields the list copies from a published snapshot. */
	const COURSE_FIELDS = array(
		'title',
		'description',
		'type',
		'access_mode',
		'units_open',
		'requires_enrollment',
		'public_preview',
		'recording_plan',
		'cover_mode',
		'header_layout',
		'header_image_fit',
		'image_url',
		'image_attachment_id',
		'image_thumbnail_path',
		'image_position_x',
		'image_position_y',
		'catalogue_image_url',
		'catalogue_image_attachment_id',
		'catalogue_image_thumbnail_path',
		'catalogue_image_position_x',
		'catalogue_image_position_y',
		'timezone',
		'source_language',
	);

	/**
	 * The keys of a course in the card answer of GET /courses (fields=card): the
	 * ones the catalogue and its callers read. Everything else in the default answer
	 * (time contract, publication state, library and reminder settings) is left out.
	 */
	const RESPONSE_FIELDS = array(
		'id',
		'slug',
		'permalink',
		'bare_url',
		'title',
		'description',
		'type',
		'status',
		'created_at',
		'access_mode',
		'is_completed',
		'catalogue_group',
		'catalogue_group_override',
		'contributors',
		'instructor',
		'instructor_name_override',
		'organisers',
		'capabilities',
		'feature_flags',
		'hero_image',
		'cover_mode',
		'image_url',
		'image_alt',
		'image_height',
		'image_width',
		'image_original_url',
		'image_position',
		'image_sizes',
		'image_srcset',
		'catalogue_image_url',
		'catalogue_image_alt',
		'catalogue_image_attachment_id',
		'catalogue_image_height',
		'catalogue_image_original_url',
		'catalogue_image_position',
		'catalogue_image_sizes',
		'catalogue_image_srcset',
		'catalogue_image_thumbnail_path',
		'catalogue_image_uses_cover',
		'catalogue_image_width',
		'first_session_date',
		'first_session_time',
		'last_session_date',
		'last_session_time',
		'next_session_date',
		'next_session_time',
		'next_session_id',
		'next_session_title',
		'next_session_duration_minutes',
		'upcoming_sessions',
		'upcoming_occurrences',
		'syllabus',
		'structure',
		'source_language',
		'resolved_language',
		'available_languages',
		'timezone',
	);

	/** Capabilities the catalogue reads (its cards, the join and calendar actions, the leave button). */
	const RESPONSE_CAPABILITIES = array( 'can_view_content', 'can_manage_course', 'can_leave' );

	/** Feature flags the catalogue reads. */
	const RESPONSE_FEATURE_FLAGS = array( 'localized_public_reads' );

	/** A course as the card answer gives it: the fields above, and of the nested records only what is read. */
	public static function response( object $course ): object {
		$fields = array_intersect_key( (array) $course, array_flip( self::RESPONSE_FIELDS ) );
		if ( is_array( $fields['capabilities'] ?? null ) ) {
			$fields['capabilities'] = array_intersect_key( $fields['capabilities'], array_flip( self::RESPONSE_CAPABILITIES ) );
		}
		if ( is_array( $fields['feature_flags'] ?? null ) ) {
			$fields['feature_flags'] = array_intersect_key( $fields['feature_flags'], array_flip( self::RESPONSE_FEATURE_FLAGS ) );
		}
		return (object) $fields;
	}

	/** @param array<int,object> $courses */
	public static function response_list( array $courses ): array {
		return array_map( array( self::class, 'response' ), $courses );
	}

	/** Build the card from a published snapshot, keeping only what the list reads from it. */
	public static function build( array $snapshot ): array {
		$course = is_array( $snapshot['course'] ?? null ) ? $snapshot['course'] : array();
		return array(
			'format'               => self::FORMAT,
			'course'               => array_intersect_key( $course, array_flip( self::COURSE_FIELDS ) ),
			'syllabus'             => array_values( (array) ( $snapshot['syllabus'] ?? array() ) ),
			'languages'            => (array) ( $snapshot['languages'] ?? array() ),
			'localizations'        => (array) ( $snapshot['localizations'] ?? array() ),
			'course_relationships' => (array) ( $snapshot['course_relationships'] ?? array() ),
		);
	}

	public static function cache_key( int $revision_id ): string {
		return 'card-' . self::FORMAT . '-' . $revision_id;
	}

	/** The card held for this revision in this format, or null when there is none to use. */
	public static function cached( int $revision_id ): ?array {
		if ( $revision_id < 1 || ! function_exists( 'wp_cache_get' ) ) return null;
		$found = false;
		$entry = wp_cache_get( self::cache_key( $revision_id ), self::CACHE_GROUP, false, $found );
		if ( ! $found || ! is_array( $entry ) ) return null;
		if ( (int) ( $entry['format'] ?? 0 ) !== self::FORMAT || (int) ( $entry['revision_id'] ?? 0 ) !== $revision_id ) return null;
		return is_array( $entry['card'] ?? null ) ? $entry['card'] : null;
	}

	public static function remember( int $revision_id, array $card ): void {
		if ( $revision_id < 1 || ! function_exists( 'wp_cache_set' ) ) return;
		wp_cache_set(
			self::cache_key( $revision_id ),
			array( 'format' => self::FORMAT, 'revision_id' => $revision_id, 'card' => $card ),
			self::CACHE_GROUP,
			DAY_IN_SECONDS
		);
	}

	/** Drop a revision's card: rolling a failed release back rewrites the published revision in place. */
	public static function forget( int $revision_id ): void {
		if ( $revision_id > 0 && function_exists( 'wp_cache_delete' ) ) wp_cache_delete( self::cache_key( $revision_id ), self::CACHE_GROUP );
	}

	/**
	 * The card of each listed course that is published with a published
	 * revision, keyed by course id. A card held for the revision is used; the
	 * others are read from their snapshots in one query and then held.
	 *
	 * Courses that are not published (drafts, archived, withdrawn) get no card,
	 * as the snapshot reader gives them no snapshot.
	 *
	 * @param array $courses Rows from the list query, with their live status and published revision.
	 * @return array<int,array>
	 */
	public static function for_courses( array $courses ): array {
		$cards   = array();
		$missing = array();
		foreach ( $courses as $course ) {
			$course_id   = (int) ( $course->id ?? 0 );
			$revision_id = (int) ( $course->published_revision_id ?? 0 );
			if ( $course_id < 1 || $revision_id < 1 || 'published' !== (string) ( $course->status ?? '' ) ) continue;
			$card = self::cached( $revision_id );
			if ( null !== $card ) {
				$cards[ $course_id ] = $card;
				continue;
			}
			$missing[ $course_id ] = $revision_id;
		}
		if ( $missing ) {
			$snapshots = ( new IARF_LMS_Publication_Service() )->get_published_snapshots( array_keys( $missing ) );
			foreach ( $missing as $course_id => $revision_id ) {
				$snapshot = $snapshots[ $course_id ] ?? null;
				if ( ! is_array( $snapshot ) || empty( $snapshot['course'] ) ) continue;
				$card = self::build( $snapshot );
				self::remember( $revision_id, $card );
				$cards[ $course_id ] = $card;
			}
		}
		return $cards;
	}
}
