<?php
/**
 * Bounded audience aggregate queries.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads bounded aggregate rows for audience reports.
 */
final class IARF_Audience_Report_Queries {
	/**
	 * Daily totals for one course for the period.
	 *
	 * @param int    $course_id Course id.
	 * @param string $period    Validated period.
	 * @return array
	 */
	public static function daily_course( $course_id, $period ) {
		global $wpdb;
		$table  = IARF_Audience_Schema::daily_table();
		$params = array( $table, $course_id );
		$sql    = 'SELECT object_type, object_id, metric, audience, SUM(total) AS total FROM %i WHERE course_id = %d';
		if ( 'all' !== $period ) {
			$sql     .= ' AND date >= %s AND date <= %s';
			$params[] = $period . '-01';
			$params[] = self::month_end( $period );
		}
		$sql .= ' GROUP BY object_type, object_id, metric, audience';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded aggregate query for the whole report.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		$map  = array();
		foreach ( (array) $rows as $row ) {
			$object   = (string) ( $row['object_type'] ?? '' );
			$id       = (int) ( $row['object_id'] ?? 0 );
			$metric   = (string) ( $row['metric'] ?? '' );
			$audience = (string) ( $row['audience'] ?? '' );
			$total    = (int) ( $row['total'] ?? 0 );
			if ( '' === $object || $id < 1 || '' === $metric || ! in_array( $audience, array( 'member', 'visitor' ), true ) ) {
				continue;
			}
			$map[ $object ][ $id ][ $metric ][ $audience ] = (int) ( $map[ $object ][ $id ][ $metric ][ $audience ] ?? 0 ) + $total;
		}
		return $map;
	}

	/**
	 * Daily totals for all courses for the period.
	 *
	 * @param string $period Validated period.
	 * @return array
	 */
	public static function daily_courses( $period ) {
		global $wpdb;
		$table  = IARF_Audience_Schema::daily_table();
		$params = array( $table );
		$sql    = 'SELECT course_id, object_type, object_id, metric, audience, SUM(total) AS total FROM %i';
		if ( 'all' !== $period ) {
			$sql     .= ' WHERE date >= %s AND date <= %s';
			$params[] = $period . '-01';
			$params[] = self::month_end( $period );
		}
		$sql .= ' GROUP BY course_id, object_type, object_id, metric, audience';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded aggregate query for the whole administrator list.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		$map  = array();
		foreach ( (array) $rows as $row ) {
			$course_id = (int) ( $row['course_id'] ?? 0 );
			$object    = (string) ( $row['object_type'] ?? '' );
			$id        = (int) ( $row['object_id'] ?? 0 );
			$metric    = (string) ( $row['metric'] ?? '' );
			$audience  = (string) ( $row['audience'] ?? '' );
			$total     = (int) ( $row['total'] ?? 0 );
			if ( $course_id < 1 || '' === $object || $id < 1 || '' === $metric || ! in_array( $audience, array( 'member', 'visitor' ), true ) ) {
				continue;
			}
			$map[ $course_id ][ $object ][ $id ][ $metric ][ $audience ] = (int) ( $map[ $course_id ][ $object ][ $id ][ $metric ][ $audience ] ?? 0 ) + $total;
		}
		return $map;
	}

	/**
	 * Monthly people for one course and month.
	 *
	 * @param int    $course_id Course id.
	 * @param string $month     First day, Y-m-d.
	 * @return array
	 */
	public static function monthly_course( $course_id, $month ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded list for the whole report.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT object_type, object_id, metric, people FROM %i WHERE course_id = %d AND month = %s', IARF_Audience_Schema::monthly_table(), $course_id, $month ),
			ARRAY_A
		);
		$map = array();
		foreach ( (array) $rows as $row ) {
			$object = (string) ( $row['object_type'] ?? '' );
			$id     = (int) ( $row['object_id'] ?? 0 );
			$metric = (string) ( $row['metric'] ?? '' );
			if ( '' === $object || $id < 1 || '' === $metric ) {
				continue;
			}
			$map[ $object ][ $id ][ $metric ] = (int) ( $map[ $object ][ $id ][ $metric ] ?? 0 ) + (int) ( $row['people'] ?? 0 );
		}
		return $map;
	}

	/**
	 * Monthly people for all courses and one month.
	 *
	 * @param string $month First day, Y-m-d.
	 * @return array
	 */
	public static function monthly_courses( $month ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded list for the whole administrator list.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT course_id, object_type, object_id, metric, people FROM %i WHERE month = %s', IARF_Audience_Schema::monthly_table(), $month ),
			ARRAY_A
		);
		$map = array();
		foreach ( (array) $rows as $row ) {
			$course_id = (int) ( $row['course_id'] ?? 0 );
			$object    = (string) ( $row['object_type'] ?? '' );
			$id        = (int) ( $row['object_id'] ?? 0 );
			$metric    = (string) ( $row['metric'] ?? '' );
			if ( $course_id < 1 || '' === $object || $id < 1 || '' === $metric ) {
				continue;
			}
			$map[ $course_id ][ $object ][ $id ][ $metric ] = (int) ( $map[ $course_id ][ $object ][ $id ][ $metric ] ?? 0 ) + (int) ( $row['people'] ?? 0 );
		}
		return $map;
	}

	/**
	 * The day counting began on this site: the first day with any count, whichever
	 * course it was for. From then on a course without counts really had none.
	 *
	 * @return string|null Null while nothing has been counted.
	 */
	public static function measured_since() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read from the end of the date_course key.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(date) FROM %i', IARF_Audience_Schema::daily_table() ) );
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Months with data, newest first, always including the current month.
	 *
	 * @param int    $course_id     Course id, or 0 for all courses.
	 * @param string $current_month Site-local YYYY-MM.
	 * @return string[]
	 */
	public static function periods( $course_id, $current_month ) {
		global $wpdb;
		$table = IARF_Audience_Schema::daily_table();
		if ( $course_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded distinct-month query.
			$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT LEFT(date, 7) FROM %i WHERE course_id = %d ORDER BY 1 DESC', $table, $course_id ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded distinct-month query.
			$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT LEFT(date, 7) FROM %i ORDER BY 1 DESC', $table ) );
		}
		$months = array();
		foreach ( (array) $rows as $month ) {
			$month = (string) $month;
			if ( preg_match( '/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $month ) ) {
				$months[ $month ] = $month;
			}
		}
		$months[ $current_month ] = $current_month;
		$months                   = array_values( $months );
		rsort( $months, SORT_STRING );
		return $months;
	}

	/**
	 * Last day of a YYYY-MM month.
	 *
	 * @param string $period YYYY-MM.
	 * @return string
	 */
	public static function month_end( $period ) {
		$first = new DateTimeImmutable( $period . '-01', new DateTimeZone( 'UTC' ) );
		return $first->modify( '+1 month' )->modify( '-1 day' )->format( 'Y-m-d' );
	}

	/**
	 * Published courses and any other course with data in the period.
	 *
	 * @param int[] $ids Course ids with data.
	 * @return array<int,array<string,mixed>>
	 */
	public static function courses( array $ids ) {
		global $wpdb;
		$ids    = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$params = array( (string) ( $wpdb->prefix ?? '' ) . 'iarf_lms_courses', 'published' );
		$sql    = 'SELECT id, slug, title, status FROM %i WHERE status = %s';
		if ( $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$sql         .= " OR id IN ({$placeholders})";
			$params       = array_merge( $params, $ids );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d placeholder per course id, all bound by prepare().
		$rows    = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		$courses = array();
		foreach ( (array) $rows as $row ) {
			$courses[] = array(
				'id'     => (int) ( $row['id'] ?? 0 ),
				'slug'   => (string) ( $row['slug'] ?? '' ),
				'title'  => (string) ( $row['title'] ?? '' ),
				'status' => (string) ( $row['status'] ?? '' ),
			);
		}
		return $courses;
	}
}
