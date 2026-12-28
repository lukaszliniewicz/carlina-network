<?php
/**
 * What of a published course a person can open.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the published version, never the draft its authors are working on: readers see that
 * one, so only what it holds is counted, and whatever it still holds goes on counting.
 */
final class IARF_Audience_Published_Course {
	/**
	 * The published snapshot of a course, archived ones included.
	 *
	 * @param int $course_id Course id.
	 * @return array|null
	 */
	public static function snapshot( $course_id ) {
		if ( ! class_exists( 'IARF_LMS_Published_Snapshot_Reader' ) ) {
			return null;
		}
		try {
			$snapshot = ( new IARF_LMS_Published_Snapshot_Reader() )->get( (int) $course_id, false );
		} catch ( Throwable $error ) {
			return null;
		}
		return is_array( $snapshot ) ? $snapshot : null;
	}

	/**
	 * The sessions, texts and files this person can open: all of them with access to the
	 * course, and otherwise what a share link they hold leads to.
	 *
	 * @param object $course  Course row.
	 * @param int    $user_id User id, or 0 for a visitor.
	 * @return array{session:array<int,true>,text:array<int,true>,resource:array<int,true>}
	 */
	public static function open_to( $course, $user_id ) {
		$open      = array(
			'session'  => array(),
			'text'     => array(),
			'resource' => array(),
		);
		$course_id = (int) $course->id;
		$whole     = IARF_LMS_Access_Policy::can_view_content( $course, $user_id );
		if ( ! $whole && ! ( class_exists( 'IARF_LMS_Share_Access' ) && IARF_LMS_Share_Access::holds_link( $course_id ) ) ) {
			return $open;
		}
		$snapshot = self::snapshot( $course_id );
		$grant    = $whole ? null : IARF_LMS_Share_Access::grant_for( $course_id, $snapshot );
		if ( ! $snapshot || ( ! $whole && ! $grant ) ) {
			return $open;
		}
		foreach ( (array) ( $snapshot['syllabus'] ?? array() ) as $row ) {
			$id = (int) ( ( (array) $row )['id'] ?? 0 );
			if ( $whole || $grant->opens_row( $id ) ) {
				$open['session'][ $id ] = true;
			}
		}
		foreach ( (array) ( $snapshot['structure']['pages'] ?? array() ) as $page ) {
			$page = (array) $page;
			if ( $whole || $grant->opens_whole() || $grant->opens_row( $page['syllabus_id'] ?? 0 ) ) {
				$open['text'][ (int) ( $page['id'] ?? 0 ) ] = true;
			}
		}
		foreach ( (array) ( $snapshot['attachments'] ?? array() ) as $attachment ) {
			$id = (int) ( ( (array) $attachment )['id'] ?? 0 );
			if ( $whole || $grant->opens_attachment( $id ) ) {
				$open['resource'][ $id ] = true;
			}
		}
		return $open;
	}
}
