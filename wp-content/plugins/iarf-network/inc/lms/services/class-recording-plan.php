<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Normalize and project the recording-plan policy stored with LMS content. */
final class IARF_LMS_Recording_Plan {
	public const COURSE_UNSPECIFIED = 'unspecified';
	public const COURSE_PLANNED = 'planned';
	public const COURSE_NOT_PLANNED = 'not_planned';
	public const COURSE_VALUES = [ self::COURSE_UNSPECIFIED, self::COURSE_PLANNED, self::COURSE_NOT_PLANNED ];

	public const ITEM_INHERIT = 'inherit';
	public const ITEM_PLANNED = 'planned';
	public const ITEM_NOT_PLANNED = 'not_planned';
	public const ITEM_VALUES = [ self::ITEM_INHERIT, self::ITEM_PLANNED, self::ITEM_NOT_PLANNED ];

	/** Return the valid authoring default, falling back to unspecified. */
	public static function site_default() {
		$value = function_exists( 'get_option' ) ? get_option( 'iarf_lms_recording_plan_default', self::COURSE_UNSPECIFIED ) : self::COURSE_UNSPECIFIED;
		return is_string( $value ) && in_array( $value, self::COURSE_VALUES, true ) ? $value : self::COURSE_UNSPECIFIED;
	}

	/** Read the explicit compatibility map used by immutable legacy publications. */
	public static function legacy_course_plan( $course_id ) {
		$course_id = (int) $course_id;
		if ( $course_id < 1 || ! function_exists( 'get_option' ) ) return self::COURSE_UNSPECIFIED;
		$legacy = get_option( 'iarf_lms_recording_plan_legacy_defaults', [] );
		if ( ! is_array( $legacy ) || ! array_key_exists( $course_id, $legacy ) ) return self::COURSE_UNSPECIFIED;
		$value = $legacy[ $course_id ];
		return is_string( $value ) && in_array( $value, self::COURSE_VALUES, true ) ? $value : self::COURSE_UNSPECIFIED;
	}

	/** Use a row's stored value when present; otherwise use the explicit legacy map. */
	public static function course_plan( $course ) {
		if ( is_array( $course ) ) {
			if ( array_key_exists( 'recording_plan', $course ) ) {
				$value = $course['recording_plan'];
				return is_string( $value ) && in_array( $value, self::COURSE_VALUES, true ) ? $value : self::COURSE_UNSPECIFIED;
			}
			$course_id = $course['id'] ?? 0;
		} elseif ( is_object( $course ) ) {
			if ( property_exists( $course, 'recording_plan' ) ) {
				$value = $course->recording_plan;
				return is_string( $value ) && in_array( $value, self::COURSE_VALUES, true ) ? $value : self::COURSE_UNSPECIFIED;
			}
			$course_id = $course->id ?? 0;
		} else {
			return self::COURSE_UNSPECIFIED;
		}
		return self::legacy_course_plan( $course_id );
	}

	/** Normalize an item policy read; writes validate explicit values separately. */
	public static function item_plan( $value ) {
		return is_string( $value ) && in_array( $value, self::ITEM_VALUES, true ) ? $value : self::ITEM_INHERIT;
	}

	/** Add normalized policy and effective inheritance values to a course response. */
	public static function annotate( $course ) {
		if ( is_array( $course ) ) $course = (object) $course;
		if ( ! is_object( $course ) ) return $course;

		$course_plan = self::course_plan( $course );
		$course->recording_plan = $course_plan;
		$syllabus = [];
		foreach ( (array) ( $course->syllabus ?? [] ) as $item ) {
			$syllabus[] = self::annotate_item( $item, $course_plan, 'course', 'session' );
		}
		if ( property_exists( $course, 'syllabus' ) ) $course->syllabus = $syllabus;
		return $course;
	}

	private static function annotate_item( $item, $inherited_plan, $inherited_source, $source_for_explicit ) {
		if ( is_array( $item ) ) $item = (object) $item;
		if ( ! is_object( $item ) ) return $item;

		$plan = self::item_plan( property_exists( $item, 'recording_plan' ) ? $item->recording_plan : null );
		if ( self::ITEM_INHERIT === $plan ) {
			$effective_plan = $inherited_plan;
			$source = $inherited_source;
		} else {
			$effective_plan = $plan;
			$source = $source_for_explicit;
		}
		$item->recording_plan = $plan;
		$item->effective_recording_plan = $effective_plan;
		$item->recording_plan_source = $source;

		$occurrences = [];
		foreach ( (array) ( $item->occurrences ?? [] ) as $occurrence ) {
			$occurrences[] = self::annotate_item( $occurrence, $effective_plan, $source, 'occurrence' );
		}
		if ( property_exists( $item, 'occurrences' ) ) $item->occurrences = $occurrences;
		return $item;
	}
}
