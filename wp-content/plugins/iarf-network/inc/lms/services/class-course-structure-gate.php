<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Feature switch for course structure: native texts (P2), and later sections
 * and the "no live meeting" mark.
 *
 * On for every course with `wp option update iarf_lms_course_structure_enabled 1`,
 * or for listed courses through `iarf_lms_course_structure_canary_course_ids`
 * (an array of course IDs). Off by default. Retire it once the editors ship.
 */
final class IARF_LMS_Course_Structure_Gate {
	const ENABLED_OPTION = 'iarf_lms_course_structure_enabled';
	const CANARY_OPTION = 'iarf_lms_course_structure_canary_course_ids';

	/**
	 * Whether course structure is switched on for one course.
	 *
	 * @param int $course_id Course ID; zero asks about the global switch only.
	 * @return bool
	 */
	public static function enabled( $course_id = 0 ) {
		if ( '1' === (string) get_option( self::ENABLED_OPTION, '0' ) ) {
			return true;
		}
		$course_id = absint( $course_id );
		return $course_id > 0 && in_array( $course_id, self::canary_course_ids(), true );
	}

	/**
	 * Canary course IDs, deduplicated positive integers.
	 *
	 * @return int[]
	 */
	public static function canary_course_ids() {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) get_option( self::CANARY_OPTION, array() ) ) ) ) );
	}
}
