<?php
/**
 * Course audience trend series.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-audience-report-queries.php';

/**
 * Builds the course's daily or monthly open trend.
 */
final class IARF_Audience_Report_Trend {
	/**
	 * Trend rows for a course report.
	 *
	 * @param int    $course_id     Course id.
	 * @param string $period        Validated period.
	 * @param string|null $measured The day counting began, or null.
	 * @param string $today         Site-local today.
	 * @param string $current_month Site-local YYYY-MM.
	 * @return array
	 */
	public static function course_trend( $course_id, $period, $measured, $today, $current_month ) {
		if ( null === $measured ) {
			return array();
		}
		global $wpdb;
		$table = IARF_Audience_Schema::daily_table();
		$trend = array();
		if ( 'all' === $period ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One bounded aggregate query over the course's daily opens.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT LEFT(date, 7) AS period, audience, SUM(total) AS total FROM %i WHERE course_id = %d AND object_type = %s AND object_id = %d AND metric = %s GROUP BY period, audience',
					$table,
					$course_id,
					'course',
					$course_id,
					'open'
				),
				ARRAY_A
			);
			$by_month = array();
			foreach ( (array) $rows as $row ) {
				$this_month = (string) ( $row['period'] ?? '' );
				$audience   = (string) ( $row['audience'] ?? '' );
				if ( ! in_array( $audience, array( 'member', 'visitor' ), true ) || '' === $this_month ) {
					continue;
				}
				$by_month[ $this_month ][ $audience ] = (int) ( $row['total'] ?? 0 );
			}
			$start = substr( $measured, 0, 7 ) . '-01';
			$end   = $current_month . '-01';
			if ( $start > $end ) {
				return array();
			}
			$cursor = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
			$last   = new DateTimeImmutable( $end, new DateTimeZone( 'UTC' ) );
			while ( $cursor <= $last ) {
				$key   = $cursor->format( 'Y-m' );
				$trend[] = array(
					'date'    => $key,
					'member'  => (int) ( $by_month[ $key ]['member'] ?? 0 ),
					'visitor' => (int) ( $by_month[ $key ]['visitor'] ?? 0 ),
				);
				$cursor  = $cursor->modify( '+1 month' );
			}
			return $trend;
		}

		$start = max( $period . '-01', $measured );
		$end   = min( IARF_Audience_Report_Queries::month_end( $period ), $today );
		if ( $start > $end ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One bounded aggregate query over the course's daily opens.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT date, audience, SUM(total) AS total FROM %i WHERE course_id = %d AND object_type = %s AND object_id = %d AND metric = %s AND date >= %s AND date <= %s GROUP BY date, audience',
				$table,
				$course_id,
				'course',
				$course_id,
				'open',
				$start,
				$end
			),
			ARRAY_A
		);
		$by_day = array();
		foreach ( (array) $rows as $row ) {
			$date     = (string) ( $row['date'] ?? '' );
			$audience = (string) ( $row['audience'] ?? '' );
			if ( ! in_array( $audience, array( 'member', 'visitor' ), true ) || '' === $date ) {
				continue;
			}
			$by_day[ $date ][ $audience ] = (int) ( $row['total'] ?? 0 );
		}
		$cursor = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
		$last   = new DateTimeImmutable( $end, new DateTimeZone( 'UTC' ) );
		while ( $cursor <= $last ) {
			$day     = $cursor->format( 'Y-m-d' );
			$trend[] = array(
				'date'    => $day,
				'member'  => (int) ( $by_day[ $day ]['member'] ?? 0 ),
				'visitor' => (int) ( $by_day[ $day ]['visitor'] ?? 0 ),
			);
			$cursor  = $cursor->modify( '+1 day' );
		}
		return $trend;
	}
}
