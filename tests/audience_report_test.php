<?php
/** Audience report shape, periods, trends, administrator list and caching. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function current_time( $format ) {
	if ( 'Y-m-d' === $format ) return $GLOBALS['report_today'];
	if ( 'Y-m' === $format ) return substr( $GLOBALS['report_today'], 0, 7 );
	return $GLOBALS['report_today'];
}
function wp_cache_get( $key, $group = '' ) { return $GLOBALS['report_cache'][ $group ][ $key ] ?? false; }
function wp_cache_set( $key, $value, $group = '', $ttl = 0 ) {
	$GLOBALS['report_cache'][ $group ][ $key ] = $value;
	$GLOBALS['report_cache_ttl'][ $group ][ $key ] = $ttl;
	return true;
}
function wp_cache_flush_group( $group ) { unset( $GLOBALS['report_cache'][ $group ] ); return true; }

/** The course projection's Library lookup: Library item 700 has a title, item 701 has none. */
final class IARF_LMS_Course_Projection_Service {
	public static function library_titles( array $attachments ): array {
		$found = array();
		foreach ( $attachments as $attachment ) {
			$id = (int) ( $attachment->library_item_id ?? 0 );
			if ( 700 === $id && '' === (string) ( $attachment->custom_title ?? '' ) ) $found[ $id ] = 'Library file title';
		}
		return $found;
	}
}

final class IARF_LMS_Published_Snapshot_Reader {
	public static array $snapshots = array();
	public function get( $course_id, $require_active_course = true ) {
		unset( $require_active_course );
		return self::$snapshots[ (int) $course_id ] ?? null;
	}
}

final class Audience_Report_Test_DB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $daily = array();
	public array $monthly = array();
	public array $courses = array();
	public int $result_calls = 0;
	public int $var_calls = 0;
	public int $col_calls = 0;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
		$index = 0;
		return (string) preg_replace_callback(
			'/%([ids])/',
			static function ( $match ) use ( $args, &$index ) {
				$value = $args[ $index++ ] ?? '';
				if ( '%i' === $match[0] ) return (string) $value;
				if ( '%d' === $match[0] ) return (string) (int) $value;
				return "'" . str_replace( "'", "''", (string) $value ) . "'";
			},
			(string) $query
		);
	}

	private function daily_filtered( string $query ): array {
		$rows = $this->daily;
		if ( preg_match( '/course_id = (\d+)/', $query, $m ) ) {
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => (int) $r['course_id'] === (int) $m[1] ) );
		}
		if ( preg_match( "/date >= '([^']*)'/", $query, $m ) ) {
			$start = $m[1];
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => strcmp( $r['date'], $start ) >= 0 ) );
		}
		if ( preg_match( "/date <= '([^']*)'/", $query, $m ) ) {
			$end = $m[1];
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => strcmp( $r['date'], $end ) <= 0 ) );
		}
		if ( preg_match( "/object_type = '([^']*)'/", $query, $m ) ) {
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => $r['object_type'] === $m[1] ) );
		}
		if ( preg_match( "/object_id = (\d+)/", $query, $m ) ) {
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => (int) $r['object_id'] === (int) $m[1] ) );
		}
		if ( preg_match( "/metric = '([^']*)'/", $query, $m ) ) {
			$rows = array_values( array_filter( $rows, static fn( array $r ): bool => $r['metric'] === $m[1] ) );
		}
		return $rows;
	}

	public function get_results( $query, $output = null ) {
		unset( $output );
		$query = trim( (string) $query );
		$this->result_calls++;
		$this->last_error = '';
		if ( str_contains( $query, 'FROM wp_iarf_lms_courses' ) ) {
			preg_match( '/status = \'([^\']*)\'/', $query, $sm );
			$status = $sm[1] ?? 'published';
			$ids = array();
			if ( preg_match( '/id IN \(([^)]*)\)/', $query, $im ) ) {
				$ids = array_map( 'intval', explode( ',', $im[1] ) );
			}
			$rows = array();
			foreach ( $this->courses as $course ) {
				if ( $course['status'] === $status || in_array( (int) $course['id'], $ids, true ) ) {
					$rows[] = $course;
				}
			}
			return $rows;
		}
		if ( str_contains( $query, 'SUM(total)' ) && str_contains( $query, 'LEFT(date, 7) AS period' ) ) {
			$rows = $this->daily_filtered( $query );
			$grouped = array();
			foreach ( $rows as $row ) {
				$key = substr( $row['date'], 0, 7 ) . '|' . $row['audience'];
				$grouped[ $key ]['period'] = substr( $row['date'], 0, 7 );
				$grouped[ $key ]['audience'] = $row['audience'];
				$grouped[ $key ]['total'] = ( $grouped[ $key ]['total'] ?? 0 ) + (int) $row['total'];
			}
			return array_values( $grouped );
		}
		if ( str_contains( $query, 'SUM(total)' ) && str_contains( $query, 'GROUP BY date, audience' ) ) {
			$rows = $this->daily_filtered( $query );
			$grouped = array();
			foreach ( $rows as $row ) {
				$key = $row['date'] . '|' . $row['audience'];
				$grouped[ $key ]['date'] = $row['date'];
				$grouped[ $key ]['audience'] = $row['audience'];
				$grouped[ $key ]['total'] = ( $grouped[ $key ]['total'] ?? 0 ) + (int) $row['total'];
			}
			return array_values( $grouped );
		}
		if ( str_contains( $query, 'SUM(total)' ) ) {
			$with_course = str_contains( $query, 'SELECT course_id, object_type' );
			$rows = $this->daily_filtered( $query );
			$grouped = array();
			foreach ( $rows as $row ) {
				$key = ( $with_course ? $row['course_id'] : '' ) . '|' . $row['object_type'] . '|' . $row['object_id'] . '|' . $row['metric'] . '|' . $row['audience'];
				if ( $with_course ) $grouped[ $key ]['course_id'] = (int) $row['course_id'];
				$grouped[ $key ]['object_type'] = $row['object_type'];
				$grouped[ $key ]['object_id'] = (int) $row['object_id'];
				$grouped[ $key ]['metric'] = $row['metric'];
				$grouped[ $key ]['audience'] = $row['audience'];
				$grouped[ $key ]['total'] = ( $grouped[ $key ]['total'] ?? 0 ) + (int) $row['total'];
			}
			return array_values( $grouped );
		}
		if ( str_contains( $query, 'FROM wp_iarf_audience_monthly' ) ) {
			$with_course = str_contains( $query, 'SELECT course_id, object_type' );
			preg_match( "/month = '([^']*)'/", $query, $mm );
			$month = $mm[1] ?? '';
			preg_match( '/course_id = (\d+)/', $query, $cm );
			$course = isset( $cm[1] ) ? (int) $cm[1] : 0;
			$rows = array();
			foreach ( $this->monthly as $row ) {
				if ( $row['month'] !== $month ) continue;
				if ( ! $with_course && (int) $row['course_id'] !== $course ) continue;
				$rows[] = $row;
			}
			return $rows;
		}
		return array();
	}

	public function get_var( $query ) {
		$this->var_calls++;
		$query = trim( (string) $query );
		if ( str_contains( $query, 'MIN(date)' ) ) {
			$rows = $this->daily_filtered( $query );
			if ( ! $rows ) return null;
			$dates = array_map( static fn( array $r ): string => $r['date'], $rows );
			sort( $dates );
			return $dates[0];
		}
		return null;
	}

	public function get_col( $query ) {
		$this->col_calls++;
		$query = trim( (string) $query );
		$rows = $this->daily_filtered( $query );
		$months = array_values( array_unique( array_map( static fn( array $r ): string => substr( $r['date'], 0, 7 ), $rows ) ) );
		rsort( $months, SORT_STRING );
		return $months;
	}
}

function report_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['report_today'] = '2026-12-31';
$GLOBALS['report_cache'] = array();
$GLOBALS['report_cache_ttl'] = array();
$db = new Audience_Report_Test_DB();
$db->courses = array(
	array( 'id' => 5, 'slug' => 'course-five', 'title' => 'Statistics Course', 'status' => 'published' ),
	array( 'id' => 6, 'slug' => 'course-six', 'title' => 'Empty Course', 'status' => 'published' ),
);
$d = static function ( string $date, string $object, int $id, string $metric, string $audience, int $total ) use ( $db ): void {
	$db->daily[] = array( 'course_id' => 5, 'date' => $date, 'object_type' => $object, 'object_id' => $id, 'metric' => $metric, 'audience' => $audience, 'total' => $total );
};
$d( '2026-12-24', 'course', 5, 'open', 'member', 12 );
$d( '2026-12-24', 'course', 5, 'open', 'visitor', 2 );
$d( '2026-12-31', 'course', 5, 'open', 'member', 28 );
$d( '2026-12-31', 'course', 5, 'open', 'visitor', 7 );
$d( '2026-12-24', 'session', 10, 'open', 'member', 8 );
$d( '2026-12-24', 'session', 10, 'open', 'visitor', 1 );
$d( '2026-12-31', 'session', 10, 'open', 'member', 6 );
$d( '2026-12-24', 'video', 10, 'start', 'member', 5 );
$d( '2026-12-24', 'video', 10, 'start', 'visitor', 1 );
$d( '2026-12-31', 'video', 10, 'start', 'member', 3 );
$d( '2026-12-24', 'video', 10, 'reached_25', 'member', 5 );
$d( '2026-12-31', 'video', 10, 'reached_25', 'member', 2 );
$d( '2026-12-24', 'video', 10, 'reached_50', 'member', 4 );
$d( '2026-12-31', 'video', 10, 'reached_50', 'member', 2 );
$d( '2026-12-24', 'video', 10, 'reached_75', 'member', 3 );
$d( '2026-12-31', 'video', 10, 'reached_75', 'member', 2 );
$d( '2026-12-24', 'video', 10, 'finished', 'member', 2 );
$d( '2026-12-31', 'video', 10, 'finished', 'member', 2 );
$d( '2026-12-24', 'text', 20, 'open', 'member', 3 );
$d( '2026-12-24', 'text', 20, 'open', 'visitor', 1 );
$d( '2026-12-24', 'resource', 30, 'open', 'member', 2 );
$d( '2026-12-24', 'session', 99, 'open', 'member', 1 );
$d( '2026-12-24', 'text', 88, 'open', 'member', 1 );
$m = static function ( string $object, int $id, string $metric, int $people ) use ( $db ): void {
	$db->monthly[] = array( 'course_id' => 5, 'month' => '2026-12-01', 'object_type' => $object, 'object_id' => $id, 'metric' => $metric, 'people' => $people );
};
$m( 'course', 5, 'open', 21 );
$m( 'course', 5, 'watched', 12 );
$m( 'session', 10, 'open', 9 );
$m( 'video', 10, 'start', 7 );
$m( 'video', 10, 'finished', 4 );
$m( 'text', 20, 'open', 2 );
$m( 'resource', 30, 'open', 1 );
$m( 'session', 99, 'open', 1 );
$m( 'text', 88, 'open', 1 );

IARF_LMS_Published_Snapshot_Reader::$snapshots[5] = array(
	'syllabus'     => array(
		array( 'id' => 10, 'parent_id' => 0, 'title' => 'Opening' ),
		array( 'id' => 11, 'parent_id' => 0, 'title' => 'Quiet Session' ),
	),
	'attachments'  => array( array( 'id' => 30, 'custom_title' => 'File One', 'library_item_id' => null, 'syllabus_id' => 10 ), array( 'id' => 33, 'custom_title' => '', 'library_item_id' => 700, 'syllabus_id' => 10 ) ),
	'structure'    => array( 'pages' => array( array( 'id' => 20, 'title' => 'Text One', 'syllabus_id' => 10 ) ) ),
	'media_tracks' => array( array( 'entity_type' => 'syllabus', 'entity_id' => 10, 'role' => 'main', 'readiness_status' => 'ready' ) ),
);
$GLOBALS['wpdb'] = $db;

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/audience/class-audience-schema.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/audience/class-audience-report.php';

$report = new IARF_Audience_Report();

/* Validated periods. */
report_assert( '2026-12' === IARF_Audience_Report::validate_period( null ), 'default period is not the current month' );
report_assert( 'all' === IARF_Audience_Report::validate_period( 'all' ), 'all is not a valid period' );
report_assert( '2025-01' === IARF_Audience_Report::validate_period( '2025-01' ), 'a past month is not valid' );
foreach ( array( '', '2026-1', '2026-13', '2026-00', '2026-12-01', '2027-01', 'ALL', ' 2026-12', '2026-12 ' ) as $bad_period ) {
	$invalid = IARF_Audience_Report::validate_period( $bad_period );
	report_assert( is_wp_error( $invalid ) && 400 === ( $invalid->get_error_data()['status'] ?? 0 ), 'invalid or future period accepted: ' . $bad_period );
}
$invalid_course = $report->course_report( 5, '2027-01' );
$invalid_admin = $report->admin_courses( '2027-01' );
report_assert( is_wp_error( $invalid_course ) && 400 === ( $invalid_course->get_error_data()['status'] ?? 0 ), 'course report accepted a future period' );
report_assert( is_wp_error( $invalid_admin ) && 400 === ( $invalid_admin->get_error_data()['status'] ?? 0 ), 'admin report accepted a future period' );
report_assert( is_wp_error( $report->course_report( 0, '2026-12' ) ), 'missing course report was not refused' );

/* Month report shape. */
$month = $report->course_report( 5, '2026-12' );
report_assert( ! is_wp_error( $month ), 'month report failed' );
report_assert( array( 'period', 'periods', 'measured_since', 'course', 'trend', 'items' ) === array_keys( $month ), 'month report top-level shape changed' );
report_assert( '2026-12' === $month['period'] && array( '2026-12' ) === $month['periods'] && '2026-12-24' === $month['measured_since'], 'month report period metadata wrong' );
report_assert( array( 'member' => 40, 'visitor' => 9 ) === $month['course']['opens'], 'course opens wrong' );
report_assert( 21 === $month['course']['people'] && 12 === $month['course']['people_watched'], 'course people wrong' );
report_assert( array( 'member' => 8, 'visitor' => 1 ) === $month['course']['video']['plays'], 'course video plays wrong' );
report_assert( 7 === $month['course']['video']['reached']['25'] && 6 === $month['course']['video']['reached']['50'] && 5 === $month['course']['video']['reached']['75'] && 4 === $month['course']['video']['reached']['finished'], 'course video reached wrong' );
report_assert( null === $month['course']['video']['people'], 'course video people should be null' );
report_assert( 8 === count( $month['trend'] ), 'month trend should have one row per measured day through today' );
report_assert( array( 'date' => '2026-12-24', 'member' => 12, 'visitor' => 2 ) === $month['trend'][0], 'first trend row wrong' );
report_assert( array( 'date' => '2026-12-25', 'member' => 0, 'visitor' => 0 ) === $month['trend'][1], 'empty trend day missing zeros' );
report_assert( array( 'date' => '2026-12-31', 'member' => 28, 'visitor' => 7 ) === $month['trend'][7], 'last trend row wrong' );
$items = $month['items'];
report_assert( 6 === count( $items ), 'month item count wrong' );
$session = $items[0];
report_assert( 'session' === $session['object'] && 10 === $session['id'] && 'Opening' === $session['title'] && 1 === $session['position'] && null === $session['parent_id'] && false === $session['removed'], 'published session item shape wrong' );
report_assert( array( 'member' => 14, 'visitor' => 1 ) === $session['opens'] && 9 === $session['people'], 'session opens or people wrong' );
report_assert( array( 'member' => 8, 'visitor' => 1 ) === $session['video']['plays'] && 7 === $session['video']['reached']['25'] && 6 === $session['video']['reached']['50'] && 5 === $session['video']['reached']['75'] && 4 === $session['video']['reached']['finished'], 'session video counts wrong' );
report_assert( array( 'started' => 7, 'finished' => 4 ) === $session['video']['people'], 'session video people wrong' );
$quiet = $items[1];
report_assert( 'session' === $quiet['object'] && 11 === $quiet['id'] && 'Quiet Session' === $quiet['title'] && 2 === $quiet['position'] && false === $quiet['removed'], 'zero-count published session missing' );
report_assert( array( 'member' => 0, 'visitor' => 0 ) === $quiet['opens'] && 0 === $quiet['people'] && null === $quiet['video'], 'zero-count session should have zeros and null video' );
$removed = $items[2];
report_assert( 'session' === $removed['object'] && 99 === $removed['id'] && true === $removed['removed'] && array( 'member' => 1, 'visitor' => 0 ) === $removed['opens'] && 1 === $removed['people'] && null === $removed['video'], 'removed session item wrong' );
$text = $items[3];
report_assert( 'text' === $text['object'] && 20 === $text['id'] && 'Text One' === $text['title'] && false === $text['removed'] && array( 'member' => 3, 'visitor' => 1 ) === $text['opens'] && 2 === $text['people'] && null === $text['video'] && null === $text['position'] && null === $text['parent_id'], 'text item wrong' );
$removed_text = $items[4];
report_assert( 'text' === $removed_text['object'] && 88 === $removed_text['id'] && true === $removed_text['removed'], 'removed text item wrong' );
$file = $items[5];
report_assert( 'resource' === $file['object'] && 30 === $file['id'] && 'File One' === $file['title'] && false === $file['removed'] && array( 'member' => 2, 'visitor' => 0 ) === $file['opens'] && 1 === $file['people'], 'resource item wrong' );

/* A session is followed by its time slots; the snapshot lists all sessions first. */
$ordered = IARF_Audience_Report_Items::build(
	array(
		'syllabus' => array(
			array( 'id' => 1, 'parent_id' => null, 'title' => 'First' ),
			array( 'id' => 2, 'parent_id' => 0, 'title' => 'Second' ),
			array( 'id' => 3, 'parent_id' => 1, 'title' => 'Morning' ),
			array( 'id' => 4, 'parent_id' => 1, 'title' => 'Afternoon' ),
			array( 'id' => 5, 'parent_id' => 77, 'title' => 'Without its session' ),
		),
	),
	array(),
	array(),
	false
);
report_assert( array( 1, 3, 4, 2, 5 ) === array_column( $ordered, 'id' ) && array( 1, 2, 3, 4, 5 ) === array_column( $ordered, 'position' ), 'time slots do not follow their session' );

/* A file without a name takes its Library item's title; a play that began last month never makes more ends than plays. */
$late = IARF_Audience_Report_Items::build(
	IARF_LMS_Published_Snapshot_Reader::$snapshots[5],
	array(
		'resource' => array( 33 => array( 'open' => array( 'visitor' => 1 ) ) ),
		'video'    => array( 10 => array( 'start' => array( 'member' => 2 ), 'reached_25' => array( 'member' => 1 ), 'finished' => array( 'member' => 3 ) ) ),
	),
	array( 'video' => array( 10 => array( 'start' => 1, 'finished' => 2 ) ) ),
	false
);
report_assert( 'Library file title' === ( array_values( array_filter( $late, static fn( $item ) => 'resource' === $item['object'] ) )[0]['title'] ?? null ), 'a file without a name does not take its Library item\'s title' );
report_assert( array( '25' => 1, '50' => 0, '75' => 0, 'finished' => 0 ) == $late[0]['video']['reached'], 'the steps of a play may rise' );
report_assert( array( 'started' => 1, 'finished' => 1 ) === $late[0]['video']['people'], 'more people finished than started' );

/* Report caching: sixty seconds in its own group keyed by course and period. */
report_assert( isset( $GLOBALS['report_cache']['iarf_audience']['course:5:2026-12'] ), 'month report not cached in the audience group' );
report_assert( 60 === ( $GLOBALS['report_cache_ttl']['iarf_audience']['course:5:2026-12'] ?? 0 ), 'report cache TTL is not sixty seconds' );
$result_calls = $db->result_calls;
$month_again = $report->course_report( 5, '2026-12' );
report_assert( $month_again === $month && $db->result_calls === $result_calls, 'cached report was not returned without queries' );

/* All-time report nulls people and groups trend by month. */
$all = $report->course_report( 5, 'all' );
report_assert( ! is_wp_error( $all ), 'all-time report failed' );
report_assert( 'all' === $all['period'] && array( '2026-12' ) === $all['periods'] && '2026-12-24' === $all['measured_since'], 'all-time period metadata wrong' );
report_assert( null === $all['course']['people'] && null === $all['course']['people_watched'] && null === $all['course']['video']['people'], 'all-time course people should be null' );
report_assert( array( 'date' => '2026-12', 'member' => 40, 'visitor' => 9 ) === $all['trend'][0] && 1 === count( $all['trend'] ), 'all-time trend should be one row per month' );
report_assert( array( 'member' => 40, 'visitor' => 9 ) === $all['course']['opens'] && 8 === $all['course']['video']['plays']['member'] && 4 === $all['course']['video']['reached']['finished'], 'all-time totals wrong' );
report_assert( null === $all['items'][0]['people'] && null === $all['items'][0]['video']['people'] && null === $all['items'][3]['people'], 'all-time item people should be null' );

/* Administrator list: month and all-time. */
$admin_month = $report->admin_courses( '2026-12' );
report_assert( ! is_wp_error( $admin_month ), 'admin month report failed' );
report_assert( array( 'period', 'periods', 'measured_since', 'courses' ) === array_keys( $admin_month ), 'admin report shape changed' );
report_assert( array( '2026-12' ) === $admin_month['periods'] && '2026-12-24' === $admin_month['measured_since'], 'admin period metadata wrong' );
report_assert( 2 === count( $admin_month['courses'] ), 'admin should list published courses with zeros' );
$first = $admin_month['courses'][0];
$second = $admin_month['courses'][1];
report_assert( 5 === $first['id'] && 'course-five' === $first['slug'] && 'Statistics Course' === $first['title'] && 'published' === $first['status'], 'admin first course identity wrong' );
report_assert( array( 'member' => 40, 'visitor' => 9 ) === $first['opens'] && 21 === $first['people'] && 12 === $first['people_watched'] && array( 'member' => 8, 'visitor' => 1 ) === $first['plays'] && 4 === $first['finished'], 'admin first course counts wrong' );
report_assert( 6 === $second['id'] && array( 'member' => 0, 'visitor' => 0 ) === $second['opens'] && 0 === $second['people'] && 0 === $second['people_watched'] && array( 'member' => 0, 'visitor' => 0 ) === $second['plays'] && 0 === $second['finished'], 'empty published course should list with zeros' );
report_assert( isset( $GLOBALS['report_cache']['iarf_audience']['courses:2026-12'] ), 'admin report not cached' );
$admin_all = $report->admin_courses( 'all' );
report_assert( null === $admin_all['courses'][0]['people'] && null === $admin_all['courses'][0]['people_watched'] && null === $admin_all['courses'][1]['people'], 'admin all-time people should be null' );

/* A past month before measurement has an empty trend and zero counts but keeps periods. */
$past = $report->course_report( 5, '2025-01' );
report_assert( '2025-01' === $past['period'] && array() === $past['trend'], 'past month trend should be empty before measurement' );
report_assert( array( 'member' => 0, 'visitor' => 0 ) === $past['course']['opens'] && array( '2026-12' ) === $past['periods'], 'past month counts or periods wrong' );
report_assert( 2 === count( $past['items'] ) && array( 'member' => 0, 'visitor' => 0 ) === $past['items'][0]['opens'] && array( 'member' => 0, 'visitor' => 0 ) === $past['items'][1]['opens'] && null === $past['items'][1]['video'], 'past month items should only list published sessions without counts' );

/* Default period is the current month. */
$default = $report->course_report( 5 );
report_assert( '2026-12' === $default['period'], 'default report period is not current month' );

/* Before anything is counted there is no start, and no invented days of zeros. */
$db->daily               = array();
$db->monthly             = array();
$GLOBALS['report_cache'] = array();
foreach ( array( '2026-12', 'all' ) as $period ) {
	$nothing = $report->course_report( 5, $period );
	report_assert( null === $nothing['measured_since'] && array() === $nothing['trend'], 'uncounted course claims a start: ' . $period );
}

/* A file with no name takes its Library item's title; a file whose Library item has none keeps an empty title. */
$named = IARF_Audience_Report_Items::build(
	array( 'attachments' => array( array( 'id' => 40, 'custom_title' => '', 'library_item_id' => 700 ), array( 'id' => 41, 'custom_title' => '', 'library_item_id' => 701 ) ) ),
	array( 'resource' => array( 40 => array( 'open' => array( 'visitor' => 1 ) ), 41 => array( 'open' => array( 'visitor' => 1 ) ) ) ),
	array(),
	false
);
$titles = array();
foreach ( $named as $item ) {
	if ( 'resource' === $item['object'] ) $titles[ $item['id'] ] = $item['title'];
}
report_assert( 'Library file title' === ( $titles[40] ?? null ) && '' === ( $titles[41] ?? null ), 'a file without a name takes its Library title, and one without a Library title stays empty' );

echo "Audience report test passed.\n";
