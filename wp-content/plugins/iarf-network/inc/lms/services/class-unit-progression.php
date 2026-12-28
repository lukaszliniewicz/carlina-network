<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-course-structure-schema.php';

/**
 * Self-paced unit progression (P10): the one place that decides whether a
 * unit is locked for a learner.
 *
 * A course setting `units_open` says how units open on a self-paced course:
 * `all` at once, `in_order` when every earlier unit is complete, or `dated`
 * when each unit carries its own release date in `available_at`. On any other
 * course type the setting is kept but inert, so the effective mode is `all`.
 * A unit is complete when the unit itself or any of its time slots is ticked.
 *
 * The pure core is evaluate(): ordered units, ticked ids and the clock in,
 * a lock per unit and the course progression summary out. The database
 * helpers below only gather those inputs, from the working tables or from a
 * published snapshot, so every enforcement point decides locks the same way.
 * Anyone the course read already lets past its content checks bypasses the
 * locks: managers, course staff, assigned translators and draft preview
 * grantees.
 */
final class IARF_LMS_Unit_Progression {
	const MODES    = array( 'all', 'in_order', 'dated' );
	const COMMAND  = 'wp iarf-lms course-structure apply --yes';

	/** Fields a locked unit loses, exactly as a non-viewer loses them (see strip_item_content()). */
	const STRIP_FIELDS = array(
		'zoom_join_url', 'zoom_passcode', 'manual_zoom_url', 'manual_zoom_passcode',
		'recording_url', 'zoom_meeting_id', 'description', 'attachments',
		'youtube_id', 'file_version_id', 'subtitle_version_id', 'gdrive_file_id',
		'subtitle_gdrive_id', 'original_filename', 'is_encrypted', 'library_item_id',
		'media_url', 'subtitle_url', 'subtitle_filename', 'subtitle_language',
	);

	/**
	 * The stored setting, normalised: anything unrecognised reads as `all`.
	 *
	 * @param mixed $value Stored or submitted value.
	 * @return string One of all, in_order, dated.
	 */
	public static function normalize_units_open( $value ) {
		return is_string( $value ) && in_array( $value, self::MODES, true ) ? $value : 'all';
	}

	/**
	 * The mode that actually locks: `all` unless the course is self-paced.
	 *
	 * @param mixed $course_type Course type.
	 * @param mixed $units_open  Stored setting.
	 * @return string
	 */
	public static function effective_mode( $course_type, $units_open ) {
		if ( 'self-paced' !== (string) $course_type ) return 'all';
		return self::normalize_units_open( $units_open );
	}

	/**
	 * The 503 a non-default progression write answers before the migration.
	 *
	 * @return WP_Error
	 */
	public static function schema_unavailable_error() {
		return new WP_Error(
			'lms_progression_schema_unavailable',
			'Self-paced progression is unavailable until the course-structure migration has been applied. Run ' . self::COMMAND . '.',
			array( 'status' => 503, 'command' => self::COMMAND )
		);
	}

	/**
	 * Decide every lock for one viewer. Pure: no database access.
	 *
	 * @param string     $course_type Course type.
	 * @param string     $units_open  Stored setting.
	 * @param array      $units       Ordered top-level units, each
	 *                                {id:int, slot_ids:int[], available_at?:string|null}.
	 * @param array      $ticked_ids  Syllabus row ids the viewer ticked complete.
	 * @param bool       $bypass      Whether the viewer bypasses locks entirely.
	 * @param int|null   $now         Unix timestamp; the current time when null.
	 * @return array{locks:array<int,array|null>,progression:array{units_open:string,next_unit_id:int|null,completed_units:int,total_units:int}}
	 */
	public static function evaluate( $course_type, $units_open, array $units, array $ticked_ids, $bypass = false, $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$mode    = self::effective_mode( $course_type, $units_open );
		$ticked  = array();
		foreach ( $ticked_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) $ticked[ $id ] = true;
		}

		$complete = array();
		foreach ( $units as $unit ) {
			$unit_id  = (int) ( $unit['id'] ?? 0 );
			$done     = isset( $ticked[ $unit_id ] );
			if ( ! $done ) {
				foreach ( (array) ( $unit['slot_ids'] ?? array() ) as $slot_id ) {
					if ( isset( $ticked[ (int) $slot_id ] ) ) { $done = true; break; }
				}
			}
			$complete[ $unit_id ] = $done;
		}

		$locks = array();
		if ( $bypass || 'all' === $mode ) {
			foreach ( $units as $unit ) $locks[ (int) $unit['id'] ] = null;
		} elseif ( 'dated' === $mode ) {
			foreach ( $units as $unit ) {
				$unit_id = (int) $unit['id'];
				$opens   = self::parse_timestamp( $unit['available_at'] ?? null );
				$locks[ $unit_id ] = null !== $opens && $opens > $now
					? array( 'reason' => 'date', 'opens_at' => self::format_rfc3339( $opens ) )
					: null;
			}
		} else {
			// in_order: open when complete, or when every earlier unit is
			// complete. The first unfinished unit stays open, and a finished
			// unit never locks again because an earlier one was unticked.
			$first_unfinished = null;
			foreach ( $units as $unit ) {
				$unit_id = (int) $unit['id'];
				if ( $complete[ $unit_id ] || null === $first_unfinished ) {
					$locks[ $unit_id ] = null;
				} else {
					$locks[ $unit_id ] = array( 'reason' => 'order', 'after_unit_id' => $first_unfinished );
				}
				if ( ! $complete[ $unit_id ] && null === $first_unfinished ) $first_unfinished = $unit_id;
			}
		}

		$completed_units = 0;
		$next_unit_id    = null;
		foreach ( $units as $unit ) {
			$unit_id = (int) $unit['id'];
			if ( $complete[ $unit_id ] ) ++$completed_units;
			if ( null === $next_unit_id && ! $complete[ $unit_id ] && null === $locks[ $unit_id ] ) $next_unit_id = $unit_id;
		}

		return array(
			'locks'       => $locks,
			'progression' => array(
				'units_open'       => $mode,
				'next_unit_id'     => $next_unit_id,
				'completed_units'  => $completed_units,
				'total_units'      => count( $units ),
			),
		);
	}

	/**
	 * Parse a stored or submitted instant to a Unix timestamp (UTC).
	 *
	 * @param mixed $value MySQL datetime, RFC 3339 string, or null.
	 * @return int|null
	 */
	public static function parse_timestamp( $value ) {
		if ( null === $value || '' === $value || '0000-00-00 00:00:00' === $value ) return null;
		if ( ! is_string( $value ) ) return null;
		$text = trim( $value );
		if ( '' === $text ) return null;
		// An offset or trailing Z marks its own zone; anything else is UTC.
		$stampable = preg_match( '/(?:Z|[+-]\d\d:\d\d)$/', $text ) ? $text : $text . ' UTC';
		$timestamp = strtotime( $stampable );
		return false === $timestamp ? null : $timestamp;
	}

	/**
	 * @param int $timestamp Unix timestamp.
	 * @return string RFC 3339 UTC instant.
	 */
	public static function format_rfc3339( $timestamp ) {
		return gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp );
	}

	/**
	 * Ordered top-level units with their slot ids, from syllabus rows.
	 *
	 * Rows arrive in outline order (sort_order, then id). A slot belongs to
	 * its parent unit; a row whose parent is not a top-level unit of the
	 * list is left out, as the course read leaves it out.
	 *
	 * @param array              $rows           Syllabus rows (arrays or objects with id, parent_id).
	 * @param array<int,mixed>   $available_map  Unit id => release instant or null.
	 * @return array<int,array{id:int,slot_ids:int[],available_at:mixed}>
	 */
	public static function units_from_syllabus_rows( array $rows, array $available_map = array() ) {
		$units  = array();
		$index  = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( 0 !== (int) ( $row['parent_id'] ?? 0 ) ) continue;
			$id       = (int) ( $row['id'] ?? 0 );
			if ( $id < 1 || isset( $index[ $id ] ) ) continue;
			$index[ $id ] = count( $units );
			$units[]      = array(
				'id'           => $id,
				'slot_ids'     => array(),
				'available_at' => $available_map[ $id ] ?? null,
			);
		}
		foreach ( $rows as $row ) {
			$row    = (array) $row;
			$parent = (int) ( $row['parent_id'] ?? 0 );
			$id     = (int) ( $row['id'] ?? 0 );
			if ( $parent < 1 || $id < 1 || ! isset( $index[ $parent ] ) ) continue;
			$units[ $index[ $parent ] ]['slot_ids'][] = $id;
		}
		return $units;
	}

	/**
	 * The top-level unit a syllabus row belongs to (itself, or its parent).
	 *
	 * @param array $rows        Syllabus rows with id and parent_id.
	 * @param int   $syllabus_id Any syllabus row id.
	 * @return int Unit id, or 0 when the row is not in the list.
	 */
	public static function unit_id_for_row( array $rows, $syllabus_id ) {
		$syllabus_id = (int) $syllabus_id;
		$by_id       = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			$by_id[ (int) ( $row['id'] ?? 0 ) ] = (int) ( $row['parent_id'] ?? 0 );
		}
		if ( ! isset( $by_id[ $syllabus_id ] ) ) return 0;
		$parent = $by_id[ $syllabus_id ];
		if ( $parent < 1 ) return $syllabus_id;
		return isset( $by_id[ $parent ] ) && 0 === $by_id[ $parent ] ? $parent : 0;
	}

	/**
	 * Row id => unit id for every row of a syllabus list.
	 *
	 * @param array $rows Syllabus rows.
	 * @return array<int,int>
	 */
	public static function unit_map( array $rows ) {
		$map = array();
		foreach ( $rows as $row ) {
			$row = (array) $row;
			$id  = (int) ( $row['id'] ?? 0 );
			if ( $id < 1 ) continue;
			$map[ $id ] = self::unit_id_for_row( $rows, $id );
		}
		return $map;
	}

	/**
	 * Release-date map from a structure available_at list.
	 *
	 * @param mixed $list Entries of {syllabus_id, at}.
	 * @return array<int,string|null> Unit id => instant text or null.
	 */
	public static function available_map_from_list( $list ) {
		$map = array();
		foreach ( (array) $list as $entry ) {
			if ( ! is_array( $entry ) ) continue;
			$id = (int) ( $entry['syllabus_id'] ?? 0 );
			if ( $id < 1 ) continue;
			$at          = $entry['at'] ?? null;
			$map[ $id ]  = null === $at ? null : (string) $at;
		}
		return $map;
	}

	/**
	 * Ordered units of a published snapshot, with their release dates.
	 *
	 * @param array $snapshot Published snapshot.
	 * @return array
	 */
	public static function snapshot_units( array $snapshot ) {
		return self::units_from_syllabus_rows(
			(array) ( $snapshot['syllabus'] ?? array() ),
			self::available_map_from_list( $snapshot['structure']['available_at'] ?? array() )
		);
	}

	/**
	 * Ordered working units of a course, with their release dates.
	 *
	 * @param int         $course_id Course ID.
	 * @param object|null $database  Database connection; the global one when null.
	 * @return array
	 */
	public static function working_units( $course_id, $database = null ) {
		global $wpdb;
		$database = $database ?: $wpdb;
		$course_id = (int) $course_id;
		if ( $course_id < 1 || ! is_object( $database ) ) return array();
		try {
			$rows = $database->get_results( $database->prepare(
				"SELECT id,parent_id FROM {$database->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id ASC,sort_order ASC,id ASC",
				$course_id
			), ARRAY_A );
		} catch ( Throwable $error ) {
			return array();
		}
		if ( ! is_array( $rows ) ) return array();
		return self::units_from_syllabus_rows( $rows, self::available_map_working( $course_id, $database ) );
	}

	/**
	 * Release-date map from the working unit settings table.
	 *
	 * @param int         $course_id Course ID.
	 * @param object|null $database  Database connection; the global one when null.
	 * @return array<int,string|null>
	 */
	public static function available_map_working( $course_id, $database = null ) {
		if ( ! IARF_LMS_Course_Structure_Schema::available_at_ready( $database ) ) return array();
		global $wpdb;
		$database  = $database ?: $wpdb;
		$course_id = (int) $course_id;
		if ( $course_id < 1 || ! is_object( $database ) ) return array();
		try {
			$rows = $database->get_results( $database->prepare(
				"SELECT syllabus_id,available_at FROM {$database->prefix}iarf_lms_unit_settings WHERE course_id = %d AND available_at IS NOT NULL ORDER BY syllabus_id ASC",
				$course_id
			), ARRAY_A );
		} catch ( Throwable $error ) {
			return array();
		}
		$map = array();
		foreach ( (array) $rows as $row ) {
			$row = (array) $row;
			$id  = (int) ( $row['syllabus_id'] ?? 0 );
			if ( $id > 0 && null !== ( $row['available_at'] ?? null ) ) $map[ $id ] = (string) $row['available_at'];
		}
		return $map;
	}

	/**
	 * Ticked syllabus row ids from an enrollment progress value.
	 *
	 * @param mixed $progress Decoded list, JSON text, or empty.
	 * @return int[]
	 */
	public static function ticked_ids_from_progress( $progress ) {
		if ( is_string( $progress ) && '' !== $progress ) $progress = json_decode( $progress, true );
		if ( ! is_array( $progress ) ) return array();
		$ids = array();
		foreach ( $progress as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) $ids[ $id ] = $id;
		}
		return array_values( $ids );
	}

	/**
	 * Ticked syllabus row ids of one enrolment.
	 *
	 * @param int         $course_id Course ID.
	 * @param int         $user_id   Viewer.
	 * @return int[]
	 */
	public static function ticked_ids_for( $course_id, $user_id ) {
		global $wpdb;
		$course_id = (int) $course_id;
		$user_id   = (int) $user_id;
		if ( $course_id < 1 || $user_id < 1 || ! is_object( $wpdb ) ) return array();
		try {
			$progress = $wpdb->get_var( $wpdb->prepare(
				"SELECT progress FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id = %d AND user_id = %d LIMIT 1",
				$course_id,
				$user_id
			) );
		} catch ( Throwable $error ) {
			return array();
		}
		return self::ticked_ids_from_progress( null === $progress ? array() : $progress );
	}

	/**
	 * Course type and stored setting from a course row or snapshot course.
	 *
	 * @param object|array|null $course Course facts.
	 * @return array{type:string,units_open:string}
	 */
	public static function course_facts( $course ) {
		$course = (array) $course;
		return array(
			'type'       => (string) ( $course['type'] ?? '' ),
			'units_open' => self::normalize_units_open( $course['units_open'] ?? null ),
		);
	}

	/**
	 * Whether this viewer bypasses unit locks.
	 *
	 * Managers and course staff may manage the course; assigned translators
	 * read the working text; preview grantees hold an active draft preview.
	 * Enrolled learners who may view content do not bypass.
	 *
	 * @param object|array|null $course  Course row or snapshot course.
	 * @param int               $user_id Viewer.
	 * @return bool
	 */
	public static function viewer_bypasses( $course, $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id < 1 || ! class_exists( 'IARF_LMS_Access_Policy' ) ) return false;
		$course_object = is_object( $course ) ? $course : (object) (array) $course;
		try {
			if ( IARF_LMS_Access_Policy::can_manage( $course_object, $user_id ) ) return true;
			if ( IARF_LMS_Access_Policy::is_course_staff( $course_object, $user_id ) ) return true;
			if ( class_exists( 'IARF_LMS_Course_Projection_Service' ) ) {
				$languages = ( new IARF_LMS_Course_Projection_Service() )->working_read_languages( (int) ( $course_object->id ?? 0 ), $user_id );
				if ( $languages ) return true;
			}
			if ( IARF_LMS_Access_Policy::has_active_preview_grant( (int) ( $course_object->id ?? 0 ), $user_id ) ) return true;
		} catch ( Throwable $error ) {
			return false;
		}
		return false;
	}

	/**
	 * Locks and progression for one course read, gathering inputs as needed.
	 *
	 * With a published snapshot the snapshot decides (its syllabus, its
	 * release dates, its course facts); without one the working tables do.
	 * Ticked ids and units may be supplied by a caller that already read
	 * them; the bypass is computed from the access policy when not supplied.
	 *
	 * @param object|array $course           Course row or snapshot course.
	 * @param int          $user_id          Viewer.
	 * @param array|null   $published_snapshot Published snapshot, or null for working.
	 * @param array|null   $units            Ordered units; gathered when null.
	 * @param array|null   $ticked_ids       Ticked ids; gathered when null.
	 * @param bool|null    $bypass           Bypass decision; computed when null.
	 * @param int|null     $now              Clock; the current time when null.
	 * @return array{locks:array<int,array|null>,progression:array,units:array}
	 */
	public static function assess_for_course( $course, $user_id, $published_snapshot = null, $units = null, $ticked_ids = null, $bypass = null, $now = null ) {
		$course_id = (int) ( is_object( $course ) ? ( $course->id ?? 0 ) : ( $course['id'] ?? 0 ) );
		$facts     = self::course_facts( $course );
		// Every unit open (all live courses, and self-paced ones left at `all`):
		// no unit, tick or bypass reads. Every lock is null, as evaluate() says.
		if ( 'all' === self::effective_mode( $facts['type'], $facts['units_open'] ) ) {
			$units  = is_array( $units ) ? $units : array();
			$result = self::evaluate( $facts['type'], $facts['units_open'], $units, array(), true, $now );
			$result['units'] = $units;
			return $result;
		}
		if ( null === $units ) {
			$units = is_array( $published_snapshot )
				? self::snapshot_units( $published_snapshot )
				: self::working_units( $course_id );
		}
		if ( null === $ticked_ids ) $ticked_ids = self::ticked_ids_for( $course_id, (int) $user_id );
		if ( null === $bypass ) $bypass = self::viewer_bypasses( $course, (int) $user_id );
		$result = self::evaluate( $facts['type'], $facts['units_open'], $units, $ticked_ids, $bypass, $now );
		$result['units'] = $units;
		return $result;
	}

	/**
	 * The lock of the unit a syllabus row belongs to, from an assessment.
	 *
	 * @param array $assessment    Result of assess_for_course() or evaluate().
	 * @param array $syllabus_rows Syllabus rows the assessment was built from.
	 * @param int   $syllabus_id   Any syllabus row id.
	 * @return array|null Lock, or null when open or unknown.
	 */
	public static function lock_for_row( array $assessment, array $syllabus_rows, $syllabus_id ) {
		$unit_id = self::unit_id_for_row( $syllabus_rows, (int) $syllabus_id );
		if ( $unit_id < 1 ) return null;
		return $assessment['locks'][ $unit_id ] ?? null;
	}

	/**
	 * The finite locked-unit refusal, with the lock that caused it.
	 *
	 * @param array|null $lock   Lock to report.
	 * @param int        $status HTTP status (403 downloads, 409 writes).
	 * @return WP_Error
	 */
	public static function locked_error( $lock, $status ) {
		return new WP_Error(
			'lms_unit_locked',
			'This unit is not open yet.',
			array( 'status' => (int) $status, 'lock' => $lock )
		);
	}

	/**
	 * Remove locked units' media tracks, keeping course-wide tracks.
	 *
	 * Syllabus tracks follow their unit (a slot track follows its parent);
	 * attachment tracks follow the unit the attachment sits on. Tracks of an
	 * unknown entity are kept, so this filter only removes what a lock owns.
	 *
	 * @param array            $tracks             Track rows (arrays or objects).
	 * @param array<int,int>   $unit_of_row        Syllabus row id => unit id.
	 * @param array<int,array|null> $locks         Unit id => lock.
	 * @param array<int,int>   $attachment_syllabus Attachment id => syllabus row id.
	 * @return array Reindexed tracks with locked units removed.
	 */
	public static function filter_media_tracks( array $tracks, array $unit_of_row, array $locks, array $attachment_syllabus = array() ) {
		$kept = array();
		foreach ( $tracks as $track ) {
			$track       = (array) $track;
			$entity_type = (string) ( $track['entity_type'] ?? '' );
			$entity_id   = (int) ( $track['entity_id'] ?? 0 );
			$unit_id     = 0;
			if ( 'syllabus' === $entity_type ) {
				$unit_id = (int) ( $unit_of_row[ $entity_id ] ?? 0 );
			} elseif ( 'attachment' === $entity_type ) {
				$row_id  = (int) ( $attachment_syllabus[ $entity_id ] ?? 0 );
				$unit_id = $row_id > 0 ? (int) ( $unit_of_row[ $row_id ] ?? 0 ) : 0;
			}
			if ( $unit_id > 0 && null !== ( $locks[ $unit_id ] ?? null ) ) continue;
			$kept[] = $track;
		}
		return array_values( $kept );
	}

	/**
	 * Strip one syllabus item (and nothing else) as a non-viewer sees it.
	 *
	 * The description of a session listed in the public calendar stays: the
	 * calendar prints it for everyone, so its own page says it as well.
	 *
	 * @param object $item Syllabus item.
	 * @return void
	 */
	public static function strip_item_content( $item ) {
		$public_description = empty( $item->parent_id ) && ! empty( $item->publish_to_calendar )
			? ( $item->description ?? null )
			: null;
		foreach ( self::STRIP_FIELDS as $field ) unset( $item->{$field} );
		if ( null !== $public_description ) $item->description = $public_description;
	}

	/**
	 * Stamp locks on a course tree and strip locked units in place.
	 *
	 * Every top-level unit and occurrence gains a `lock` key: the lock when
	 * locked (occurrences inherit their unit lock), null when open. Locked
	 * units lose the same fields a non-viewer loses; titles, dates and
	 * durations stay.
	 *
	 * @param array             $tree  Top-level syllabus items (objects).
	 * @param array<int,array|null> $locks Unit id => lock.
	 * @return void
	 */
	public static function apply_locks_to_tree( array $tree, array $locks ) {
		foreach ( $tree as $item ) {
			$lock         = $locks[ (int) ( $item->id ?? 0 ) ] ?? null;
			$item->lock   = $lock;
			if ( null !== $lock ) self::strip_item_content( $item );
			foreach ( (array) ( $item->occurrences ?? array() ) as $occurrence ) {
				$occurrence->lock = $lock;
				if ( null !== $lock ) self::strip_item_content( $occurrence );
			}
		}
	}
}
