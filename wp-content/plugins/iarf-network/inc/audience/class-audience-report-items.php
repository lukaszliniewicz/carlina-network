<?php
/**
 * Course report item projection.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds session, text and resource items from the published snapshot and
 * the period's bounded aggregate rows.
 */
final class IARF_Audience_Report_Items {
	/**
	 * Build the ordered course report items.
	 *
	 * @param array|null $snapshot Decoded published snapshot, or null.
	 * @param array      $daily    Daily totals by object, id, metric and audience.
	 * @param array      $monthly  Monthly people by object, id and metric.
	 * @param bool       $is_all   Whether the period is all time.
	 * @return array
	 */
	public static function build( $snapshot, array $daily, array $monthly, $is_all ) {
		$snapshot   = is_array( $snapshot ) ? $snapshot : array();
		$recordings = self::recording_sessions( $snapshot );
		$items      = array();
		$published  = array();
		$position   = 0;
		foreach ( self::in_course_order( (array) ( $snapshot['syllabus'] ?? array() ) ) as $row ) {
			$id = (int) self::value( $row, 'id', 0 );
			if ( $id < 1 || isset( $published[ $id ] ) ) {
				continue;
			}
			$published[ $id ] = true;
			$position++;
			$parent_id        = (int) self::value( $row, 'parent_id', 0 );
			$items[]          = self::session_item(
				$id,
				(string) self::value( $row, 'title', '' ),
				$position,
				$parent_id > 0 ? $parent_id : null,
				false,
				isset( $recordings[ $id ] ),
				$daily,
				$monthly,
				$is_all
			);
		}

		$removed_sessions = array_unique(
			array_merge(
				array_map( 'intval', array_keys( (array) ( $daily['session'] ?? array() ) ) ),
				array_map( 'intval', array_keys( (array) ( $daily['video'] ?? array() ) ) )
			)
		);
		sort( $removed_sessions, SORT_NUMERIC );
		foreach ( $removed_sessions as $id ) {
			if ( $id < 1 || isset( $published[ $id ] ) || ! self::session_has_counts( $daily, $id ) ) {
				continue;
			}
			$items[] = self::session_item( $id, '', null, null, true, false, $daily, $monthly, $is_all );
		}

		$page_titles = self::map_from_snapshot( $snapshot['structure']['pages'] ?? array() );
		$file_titles = self::map_from_snapshot( self::named_files( (array) ( $snapshot['attachments'] ?? array() ) ) );
		$opened_text = self::opened_ids( $daily, 'text' );
		$opened_file = self::opened_ids( $daily, 'resource' );
		self::append_material_items( $items, 'text', $page_titles, $opened_text, $daily, $monthly, $is_all );
		self::append_material_items( $items, 'resource', $file_titles, $opened_file, $daily, $monthly, $is_all );
		return $items;
	}

	/**
	 * How many plays got how far. A play begun on the last evening of a month ends in the next
	 * one, so each step is held to the one before it.
	 *
	 * @param callable $count Total of one metric.
	 * @return array{25:int,50:int,75:int,finished:int}
	 */
	public static function reached( $count ) {
		$most    = (int) $count( 'start' );
		$reached = array();
		foreach ( array(
			'25'       => 'reached_25',
			'50'       => 'reached_50',
			'75'       => 'reached_75',
			'finished' => 'finished',
		) as $step => $metric ) {
			$most             = min( $most, (int) $count( $metric ) );
			$reached[ $step ] = $most;
		}
		return $reached;
	}

	/**
	 * Each published file as id and title. A file without a name of its own on the course
	 * takes the title of its Library item, as the course page does.
	 *
	 * @param array $attachments Snapshot attachments.
	 * @return array
	 */
	private static function named_files( array $attachments ) {
		$objects  = array_map( static fn( $file ) => (object) $file, $attachments );
		$library  = class_exists( 'IARF_LMS_Course_Projection_Service', false ) ? IARF_LMS_Course_Projection_Service::library_titles( $objects ) : array();
		$named    = array();
		foreach ( $attachments as $file ) {
			$title = (string) self::value( $file, 'custom_title', '' );
			if ( '' === $title ) {
				$title = (string) ( $library[ (int) self::value( $file, 'library_item_id', 0 ) ] ?? '' );
			}
			$named[] = array(
				'id'    => self::value( $file, 'id', 0 ),
				'title' => $title,
			);
		}
		return $named;
	}

	/**
	 * Each session followed by its time slots. The snapshot lists every session first.
	 *
	 * @param array $rows Snapshot syllabus rows.
	 * @return array
	 */
	private static function in_course_order( array $rows ) {
		$slots = array();
		$ids   = array();
		foreach ( $rows as $row ) {
			$ids[ (int) self::value( $row, 'id', 0 ) ] = true;
		}
		foreach ( $rows as $row ) {
			$parent_id = (int) self::value( $row, 'parent_id', 0 );
			// A slot whose session is missing stands on its own.
			$slots[ isset( $ids[ $parent_id ] ) ? $parent_id : 0 ][] = $row;
		}
		$ordered = array();
		foreach ( $slots[0] ?? array() as $row ) {
			array_push( $ordered, $row, ...( $slots[ (int) self::value( $row, 'id', 0 ) ] ?? array() ) );
		}
		return $ordered;
	}

	/**
	 * One session item, published or removed.
	 *
	 * @param int         $id           Syllabus id.
	 * @param string      $title        Published title.
	 * @param int|null    $position     Course order position.
	 * @param int|null    $parent_id    Parent session id.
	 * @param bool        $removed      Whether it is gone from the published snapshot.
	 * @param bool        $has_recording Whether the snapshot has a main recording.
	 * @param array       $daily        Daily totals.
	 * @param array       $monthly      Monthly people.
	 * @param bool        $is_all       Whether all-time.
	 * @return array
	 */
	private static function session_item( $id, $title, $position, $parent_id, $removed, $has_recording, array $daily, array $monthly, $is_all ) {
		$video = null;
		if ( $has_recording || self::video_has_counts( $daily, $id ) ) {
			$video = array(
				'plays'   => array(
					'member'  => self::daily_value( $daily, 'video', $id, 'start', 'member' ),
					'visitor' => self::daily_value( $daily, 'video', $id, 'start', 'visitor' ),
				),
				'reached' => self::reached(
					static function ( $metric ) use ( $daily, $id ) {
						return self::daily_both( $daily, 'video', $id, $metric );
					}
				),
				'people'  => $is_all ? null : array(
					'started'  => self::monthly_value( $monthly, 'video', $id, 'start' ),
					'finished' => min( self::monthly_value( $monthly, 'video', $id, 'start' ), self::monthly_value( $monthly, 'video', $id, 'finished' ) ),
				),
			);
		}
		return array(
			'object'    => 'session',
			'id'        => (int) $id,
			'title'     => (string) $title,
			'position'  => $position,
			'parent_id' => $parent_id,
			'removed'   => (bool) $removed,
			'opens'     => self::opens( $daily, 'session', $id ),
			'people'    => $is_all ? null : self::monthly_value( $monthly, 'session', $id, 'open' ),
			'video'     => $video,
		);
	}

	/**
	 * Append opened texts or files (published ones in snapshot order, then removed).
	 *
	 * @param array  $items      Item list by reference.
	 * @param string $object     text or resource.
	 * @param array  $titles     Published snapshot id => title.
	 * @param array  $opened     Opened ids.
	 * @param array  $daily      Daily totals.
	 * @param array  $monthly    Monthly people.
	 * @param bool   $is_all     Whether all-time.
	 * @return void
	 */
	private static function append_material_items( array &$items, $object, array $titles, array $opened, array $daily, array $monthly, $is_all ) {
		$seen = array();
		foreach ( $titles as $id => $title ) {
			if ( ! isset( $opened[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$items[]     = self::material_item( $object, $id, $title, false, $daily, $monthly, $is_all );
		}
		$removed = array_values( array_diff( array_keys( $opened ), array_keys( $seen ) ) );
		sort( $removed, SORT_NUMERIC );
		foreach ( $removed as $id ) {
			$items[] = self::material_item( $object, (int) $id, '', true, $daily, $monthly, $is_all );
		}
	}

	/**
	 * One text or resource item.
	 *
	 * @param string $object  text or resource.
	 * @param int    $id      Object id.
	 * @param string $title   Published title.
	 * @param bool   $removed Whether it is gone from the snapshot.
	 * @param array  $daily   Daily totals.
	 * @param array  $monthly Monthly people.
	 * @param bool   $is_all  Whether all-time.
	 * @return array
	 */
	private static function material_item( $object, $id, $title, $removed, array $daily, array $monthly, $is_all ) {
		return array(
			'object'    => $object,
			'id'        => (int) $id,
			'title'     => (string) $title,
			'position'  => null,
			'parent_id' => null,
			'removed'   => (bool) $removed,
			'opens'     => self::opens( $daily, $object, $id ),
			'people'    => $is_all ? null : self::monthly_value( $monthly, $object, $id, 'open' ),
			'video'     => null,
		);
	}

	/**
	 * Syllabus ids with a main recording track in the snapshot.
	 *
	 * @param array $snapshot Published snapshot.
	 * @return array<int,bool>
	 */
	private static function recording_sessions( array $snapshot ) {
		$recordings = array();
		foreach ( (array) ( $snapshot['media_tracks'] ?? array() ) as $track ) {
			if ( 'syllabus' !== self::value( $track, 'entity_type', '' ) || 'main' !== self::value( $track, 'role', '' ) ) {
				continue;
			}
			$status = self::value( $track, 'readiness_status', null );
			if ( null !== $status && 'ready' !== $status ) {
				continue;
			}
			$id = (int) self::value( $track, 'entity_id', 0 );
			if ( $id > 0 ) {
				$recordings[ $id ] = true;
			}
		}
		return $recordings;
	}

	/**
	 * Published id => title map preserving snapshot order.
	 *
	 * @param mixed $rows Snapshot rows.
	 * @return array<int,string>
	 */
	private static function map_from_snapshot( $rows ) {
		$map = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) self::value( $row, 'id', 0 );
			if ( $id > 0 && ! isset( $map[ $id ] ) ) {
				$map[ $id ] = (string) self::value( $row, 'title', '' );
			}
		}
		return $map;
	}

	/**
	 * Ids of one material type with at least one open count.
	 *
	 * @param array  $daily  Daily totals.
	 * @param string $object text or resource.
	 * @return array<int,bool>
	 */
	private static function opened_ids( array $daily, $object ) {
		$opened = array();
		foreach ( (array) ( $daily[ $object ] ?? array() ) as $id => $metrics ) {
			$total = 0;
			foreach ( (array) ( $metrics['open'] ?? array() ) as $count ) {
				$total += (int) $count;
			}
			if ( $total > 0 ) {
				$opened[ (int) $id ] = true;
			}
		}
		return $opened;
	}

	/**
	 * Whether a session has any counted session or video event.
	 *
	 * @param array $daily Daily totals.
	 * @param int   $id    Syllabus id.
	 * @return bool
	 */
	private static function session_has_counts( array $daily, $id ) {
		foreach ( array( 'open' ) as $metric ) {
			if ( self::daily_both( $daily, 'session', $id, $metric ) > 0 ) {
				return true;
			}
		}
		return self::video_has_counts( $daily, $id );
	}

	/**
	 * Whether a session has any counted video event.
	 *
	 * @param array $daily Daily totals.
	 * @param int   $id    Syllabus id.
	 * @return bool
	 */
	private static function video_has_counts( array $daily, $id ) {
		foreach ( array( 'start', 'reached_25', 'reached_50', 'reached_75', 'finished' ) as $metric ) {
			if ( self::daily_both( $daily, 'video', $id, $metric ) > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Opens split by audience.
	 *
	 * @param array  $daily  Daily totals.
	 * @param string $object Object type.
	 * @param int    $id     Object id.
	 * @return array{member:int,visitor:int}
	 */
	private static function opens( array $daily, $object, $id ) {
		return array(
			'member'  => self::daily_value( $daily, $object, $id, 'open', 'member' ),
			'visitor' => self::daily_value( $daily, $object, $id, 'open', 'visitor' ),
		);
	}

	/**
	 * One daily total for one audience.
	 *
	 * @param array  $daily    Daily totals.
	 * @param string $object   Object type.
	 * @param int    $id       Object id.
	 * @param string $metric   Metric.
	 * @param string $audience member or visitor.
	 * @return int
	 */
	private static function daily_value( array $daily, $object, $id, $metric, $audience ) {
		return (int) ( $daily[ $object ][ (int) $id ][ $metric ][ $audience ] ?? 0 );
	}

	/**
	 * One daily total summed across both audiences.
	 *
	 * @param array  $daily  Daily totals.
	 * @param string $object Object type.
	 * @param int    $id     Object id.
	 * @param string $metric Metric.
	 * @return int
	 */
	private static function daily_both( array $daily, $object, $id, $metric ) {
		return self::daily_value( $daily, $object, $id, $metric, 'member' )
			+ self::daily_value( $daily, $object, $id, $metric, 'visitor' );
	}

	/**
	 * One monthly people count.
	 *
	 * @param array  $monthly Monthly people.
	 * @param string $object  Object type.
	 * @param int    $id      Object id.
	 * @param string $metric  Metric.
	 * @return int
	 */
	private static function monthly_value( array $monthly, $object, $id, $metric ) {
		return (int) ( $monthly[ $object ][ (int) $id ][ $metric ] ?? 0 );
	}

	/**
	 * Read a field from an array or object snapshot row.
	 *
	 * @param mixed  $row     Row.
	 * @param string $key     Field.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	private static function value( $row, $key, $default ) {
		if ( is_array( $row ) ) {
			return array_key_exists( $key, $row ) ? $row[ $key ] : $default;
		}
		if ( is_object( $row ) && isset( $row->{$key} ) ) {
			return $row->{$key};
		}
		return $default;
	}
}
