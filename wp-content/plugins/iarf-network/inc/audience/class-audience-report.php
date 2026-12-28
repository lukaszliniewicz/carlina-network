<?php
/**
 * Read-only audience statistics reports.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-audience-published-course.php';
require_once __DIR__ . '/class-audience-report-queries.php';
require_once __DIR__ . '/class-audience-report-trend.php';
require_once __DIR__ . '/class-audience-report-items.php';

/**
 * Bounded aggregate queries for one course and for the administrator list.
 */
final class IARF_Audience_Report {
	const CACHE_GROUP = 'iarf_audience';
	const CACHE_TTL   = 60;

	/**
	 * Validate a period: all, or a YYYY-MM month not in the future.
	 *
	 * @param mixed $period Raw period.
	 * @return string|WP_Error
	 */
	public static function validate_period( $period ) {
		$current_month = substr( (string) current_time( 'Y-m-d' ), 0, 7 );
		if ( null === $period ) {
			$period = $current_month;
		}
		if ( ! is_string( $period ) ) {
			return self::invalid_period();
		}
		if ( 'all' === $period ) {
			return 'all';
		}
		if ( ! preg_match( '/^([0-9]{4})-(0[1-9]|1[0-2])$/D', $period, $matches ) ) {
			return self::invalid_period();
		}
		if ( ! checkdate( (int) $matches[2], 1, (int) $matches[1] ) ) {
			return self::invalid_period();
		}
		if ( $period > $current_month ) {
			return new WP_Error( 'audience_period_future', 'A future period has no audience statistics.', array( 'status' => 400 ) );
		}
		return $period;
	}

	/**
	 * One course report.
	 *
	 * @param int        $course_id Course id.
	 * @param mixed|null $period    YYYY-MM, all, or null for the current month.
	 * @return array|WP_Error
	 */
	public function course_report( $course_id, $period = null ) {
		$course_id = (int) $course_id;
		if ( $course_id < 1 ) {
			return new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
		}
		$period = self::validate_period( $period );
		if ( is_wp_error( $period ) ) {
			return $period;
		}
		$cache_key = 'course:' . $course_id . ':' . $period;
		return $this->cached(
			$cache_key,
			function () use ( $course_id, $period ) {
				return $this->build_course_report( $course_id, $period );
			}
		);
	}

	/**
	 * Administrator course list for one period.
	 *
	 * @param mixed|null $period YYYY-MM, all, or null for the current month.
	 * @return array|WP_Error
	 */
	public function admin_courses( $period = null ) {
		$period = self::validate_period( $period );
		if ( is_wp_error( $period ) ) {
			return $period;
		}
		$cache_key = 'courses:' . $period;
		return $this->cached(
			$cache_key,
			function () use ( $period ) {
				return $this->build_admin_courses( $period );
			}
		);
	}

	/**
	 * Build one course report.
	 *
	 * @param int    $course_id Course id.
	 * @param string $period    Validated period.
	 * @return array
	 */
	private function build_course_report( $course_id, $period ) {
		$today         = substr( (string) current_time( 'Y-m-d' ), 0, 10 );
		$current_month = substr( $today, 0, 7 );
		$is_all        = 'all' === $period;
		$measured      = IARF_Audience_Report_Queries::measured_since();
		$daily         = IARF_Audience_Report_Queries::daily_course( $course_id, $period );
		$monthly       = $is_all ? array() : IARF_Audience_Report_Queries::monthly_course( $course_id, $period . '-01' );

		$video = array(
			'plays'   => array(
				'member'  => $this->sum_metric( $daily, 'video', 'start', 'member' ),
				'visitor' => $this->sum_metric( $daily, 'video', 'start', 'visitor' ),
			),
			'reached' => IARF_Audience_Report_Items::reached( fn( $metric ) => $this->sum_metric( $daily, 'video', $metric ) ),
			'people'  => null,
		);

		$items = IARF_Audience_Report_Items::build(
			IARF_Audience_Published_Course::snapshot( $course_id ),
			$daily,
			$monthly,
			$is_all
		);

		return array(
			'period'         => $period,
			'periods'        => IARF_Audience_Report_Queries::periods( $course_id, $current_month ),
			'measured_since' => $measured,
			'course'         => array(
				'opens'          => array(
					'member'  => $this->sum_metric( $daily, 'course', 'open', 'member', $course_id ),
					'visitor' => $this->sum_metric( $daily, 'course', 'open', 'visitor', $course_id ),
				),
				'people'         => $is_all ? null : (int) ( $monthly['course'][ $course_id ]['open'] ?? 0 ),
				'people_watched' => $is_all ? null : (int) ( $monthly['course'][ $course_id ]['watched'] ?? 0 ),
				'video'          => $video,
			),
			'trend'          => IARF_Audience_Report_Trend::course_trend( $course_id, $period, $measured, $today, $current_month ),
			'items'          => $items,
		);
	}

	/**
	 * Build the administrator course list.
	 *
	 * @param string $period Validated period.
	 * @return array
	 */
	private function build_admin_courses( $period ) {
		$today         = substr( (string) current_time( 'Y-m-d' ), 0, 10 );
		$current_month = substr( $today, 0, 7 );
		$is_all        = 'all' === $period;
		$measured      = IARF_Audience_Report_Queries::measured_since();
		$daily         = IARF_Audience_Report_Queries::daily_courses( $period );
		$monthly       = $is_all ? array() : IARF_Audience_Report_Queries::monthly_courses( $period . '-01' );

		$ids = array();
		foreach ( array_keys( $daily ) as $id ) {
			$ids[ (int) $id ] = (int) $id;
		}
		foreach ( array_keys( $monthly ) as $id ) {
			$ids[ (int) $id ] = (int) $id;
		}
		$rows = IARF_Audience_Report_Queries::courses( array_values( $ids ) );
		$courses = array();
		foreach ( (array) $rows as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id < 1 ) {
				continue;
			}
			$map = isset( $daily[ $id ] ) && is_array( $daily[ $id ] ) ? $daily[ $id ] : array();
			$courses[] = array(
				'id'             => $id,
				'slug'           => (string) ( $row['slug'] ?? '' ),
				'title'          => (string) ( $row['title'] ?? '' ),
				'status'         => (string) ( $row['status'] ?? '' ),
				'opens'          => array(
					'member'  => $this->sum_metric( $map, 'course', 'open', 'member', $id ),
					'visitor' => $this->sum_metric( $map, 'course', 'open', 'visitor', $id ),
				),
				'people'         => $is_all ? null : (int) ( $monthly[ $id ]['course'][ $id ]['open'] ?? 0 ),
				'people_watched' => $is_all ? null : (int) ( $monthly[ $id ]['course'][ $id ]['watched'] ?? 0 ),
				'plays'          => array(
					'member'  => $this->sum_metric( $map, 'video', 'start', 'member' ),
					'visitor' => $this->sum_metric( $map, 'video', 'start', 'visitor' ),
				),
				'finished'       => IARF_Audience_Report_Items::reached( fn( $metric ) => $this->sum_metric( $map, 'video', $metric ) )['finished'],
			);
		}
		usort(
			$courses,
			static function ( $left, $right ) {
				$left_total  = $left['opens']['member'] + $left['opens']['visitor'];
				$right_total = $right['opens']['member'] + $right['opens']['visitor'];
				if ( $left_total !== $right_total ) {
					return $right_total <=> $left_total;
				}
				return $left['id'] <=> $right['id'];
			}
		);
		return array(
			'period'         => $period,
			'periods'        => IARF_Audience_Report_Queries::periods( 0, $current_month ),
			'measured_since' => $measured,
			'courses'        => $courses,
		);
	}

	/**
	 * Sum one metric over one object type, optionally across audiences.
	 *
	 * @param array       $map       Course daily map.
	 * @param string      $object    Object type.
	 * @param string      $metric    Metric.
	 * @param string|null $audience  Audience or null for both.
	 * @param int         $only_id   Restrict to one object id, or 0 for all.
	 * @return int
	 */
	private function sum_metric( array $map, $object, $metric, $audience = null, $only_id = 0 ) {
		$total = 0;
		foreach ( (array) ( $map[ $object ] ?? array() ) as $id => $metrics ) {
			if ( $only_id > 0 && (int) $id !== (int) $only_id ) {
				continue;
			}
			$counts = (array) ( $metrics[ $metric ] ?? array() );
			if ( null === $audience ) {
				$total += (int) ( $counts['member'] ?? 0 ) + (int) ( $counts['visitor'] ?? 0 );
			} else {
				$total += (int) ( $counts[ $audience ] ?? 0 );
			}
		}
		return $total;
	}

	/**
	 * Cache one successful report for sixty seconds in the audience group.
	 *
	 * @param string   $key   Cache key.
	 * @param callable $build Builder.
	 * @return array|WP_Error
	 */
	private function cached( $key, $build ) {
		if ( function_exists( 'wp_cache_get' ) ) {
			$cached = wp_cache_get( $key, self::CACHE_GROUP );
			if ( false !== $cached ) {
				return $cached;
			}
		}
		$value = $build();
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( $key, $value, self::CACHE_GROUP, self::CACHE_TTL );
		}
		return $value;
	}

	/**
	 * Invalid period error.
	 *
	 * @return WP_Error
	 */
	private static function invalid_period() {
		return new WP_Error( 'audience_invalid_period', 'The period must be all or a YYYY-MM month.', array( 'status' => 400 ) );
	}
}
