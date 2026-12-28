<?php
/** Audience counting rules, exclusions, monthly markers and clean-up. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['rec_options'] ) ? $GLOBALS['rec_options'][ $name ] : $default;
}
function apply_filters( $tag, $value ) {
	return 'iarf_audience_enabled' === $tag && array_key_exists( 'enabled', $GLOBALS ) ? $GLOBALS['enabled'] : $value;
}
function current_time( $format ) {
	$today = $GLOBALS['rec_today'];
	if ( 'Y-m-d' === $format ) return $today;
	if ( 'Y-m' === $format ) return substr( $today, 0, 7 );
	if ( 'mysql' === $format ) return $today . ' 12:00:00';
	return $today;
}
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function absint( $value ) { return abs( (int) $value ); }
function iarf_user_is_approved( $user_id ) { return ! in_array( (int) $user_id, $GLOBALS['rec_unapproved'], true ); }
function iarf_is_user_excluded( $user_id ) { return in_array( (int) $user_id, $GLOBALS['rec_excluded'], true ); }

final class IARF_LMS_Access_Policy {
	public static array $courses = array();
	public static array $overview = array();
	public static array $content = array();
	public static array $manage = array();
	public static array $staff = array();
	public static function course( $id ) { return self::$courses[ (int) $id ] ?? null; }
	public static function is_published_lifecycle( $course ) {
		return is_object( $course ) && in_array( $course->status ?? '', array( 'published', 'archived' ), true );
	}
	public static function can_view_overview( $course, $user_id ) {
		return (bool) ( self::$overview[ (int) $course->id ][ (int) $user_id ] ?? self::$overview[ (int) $course->id ]['*'] ?? false );
	}
	public static function can_view_content( $course, $user_id ) {
		return (bool) ( self::$content[ (int) $course->id ][ (int) $user_id ] ?? self::$content[ (int) $course->id ]['*'] ?? false );
	}
	public static function can_manage( $course, $user_id ) {
		return (bool) ( self::$manage[ (int) $course->id ][ (int) $user_id ] ?? false );
	}
	public static function is_course_staff( $course, $user_id ) {
		return (bool) ( self::$staff[ (int) $course->id ][ (int) $user_id ] ?? false );
	}
}
final class IARF_LMS_Share_Access {
	public static array $holds = array();
	public static function holds_link( $course_id ) { return ! empty( self::$holds[ (int) $course_id ] ); }
	public static function grant_for( $course_id, $snapshot ) {
		return IARF_LMS_Share_Grant::over( self::$holds[ (int) $course_id ] ?? array(), $snapshot );
	}
}
final class IARF_LMS_Published_Snapshot_Reader {
	public static array $snapshots = array();
	public static int $reads = 0;
	public function get( $course_id, $require_active_course = true ) {
		rec_assert( false === $require_active_course, 'archived courses are read as published ones' );
		self::$reads++;
		return self::$snapshots[ (int) $course_id ] ?? null;
	}
}

final class Audience_Recorder_Test_DB {
	public string $prefix = 'wp_';
	public string $options = 'wp_options';
	public string $last_error = '';
	public array $queries = array();
	public array $daily = array();
	public array $monthly = array();
	public array $markers = array();
	public array $option_rows = array();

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

	public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }

	public function query( $query ) {
		$query = trim( (string) $query );
		$this->queries[] = $query;
		$this->last_error = '';
		if ( preg_match( "/^INSERT IGNORE INTO wp_options \\(option_name, option_value, autoload\\) VALUES \\('([^']*)', '([^']*)', 'no'\\)$/", $query, $m ) ) {
			if ( isset( $this->option_rows[ $m[1] ] ) ) return 0;
			$this->option_rows[ $m[1] ] = array( 'value' => $m[2], 'autoload' => 'no' );
			return 1;
		}
		if ( preg_match( "/^INSERT IGNORE INTO wp_iarf_audience_markers \\(month, marker\\) VALUES \\('([^']*)', UNHEX\\('([^']*)'\\)\\)$/", $query, $m ) ) {
			$key = $m[1] . '|' . strtolower( $m[2] );
			if ( isset( $this->markers[ $key ] ) ) return 0;
			$this->markers[ $key ] = true;
			return 1;
		}
		if ( preg_match( '/^INSERT INTO wp_iarf_audience_daily .* VALUES (.*) ON DUPLICATE KEY UPDATE/', $query, $m ) ) {
			preg_match_all( "/\\((\\d+), '([^']*)', '([^']*)', (\\d+), '([^']*)', '([^']*)', 1\\)/", $m[1], $rows, PREG_SET_ORDER );
			foreach ( $rows as $row ) {
				$key = (int) $row[1] . '|' . $row[2] . '|' . $row[3] . '|' . (int) $row[4] . '|' . $row[5] . '|' . $row[6];
				$this->daily[ $key ] = (int) ( $this->daily[ $key ] ?? 0 ) + 1;
			}
			return count( $rows );
		}
		if ( preg_match( '/^INSERT INTO wp_iarf_audience_monthly .* VALUES (.*) ON DUPLICATE KEY UPDATE/', $query, $m ) ) {
			preg_match_all( "/\\((\\d+), '([^']*)', '([^']*)', (\\d+), '([^']*)', 1\\)/", $m[1], $rows, PREG_SET_ORDER );
			foreach ( $rows as $row ) {
				$key = (int) $row[1] . '|' . $row[2] . '|' . $row[3] . '|' . (int) $row[4] . '|' . $row[5];
				$this->monthly[ $key ] = (int) ( $this->monthly[ $key ] ?? 0 ) + 1;
			}
			return count( $rows );
		}
		if ( preg_match( "/^DELETE FROM wp_iarf_audience_markers WHERE month < '([^']*)'$/", $query, $m ) ) {
			$deleted = 0;
			foreach ( array_keys( $this->markers ) as $key ) {
				if ( strcmp( substr( $key, 0, 10 ), $m[1] ) < 0 ) {
					unset( $this->markers[ $key ] );
					$deleted++;
				}
			}
			return $deleted;
		}
		if ( preg_match( "/^DELETE FROM wp_options WHERE option_name LIKE '([^']*)' AND option_name < '([^']*)'$/", $query, $m ) ) {
			$prefix = rtrim( str_replace( '\\_', '_', $m[1] ), '%' );
			$deleted = 0;
			foreach ( array_keys( $this->option_rows ) as $name ) {
				if ( str_starts_with( $name, $prefix ) && strcmp( $name, $m[2] ) < 0 ) {
					unset( $this->option_rows[ $name ] );
					$deleted++;
				}
			}
			return $deleted;
		}
		if ( preg_match( "/^DELETE FROM wp_options WHERE option_name LIKE '([^']*)'$/", $query, $m ) ) {
			$prefix = rtrim( str_replace( '\\_', '_', $m[1] ), '%' );
			$deleted = 0;
			foreach ( array_keys( $this->option_rows ) as $name ) {
				if ( str_starts_with( $name, $prefix ) ) {
					unset( $this->option_rows[ $name ] );
					$deleted++;
				}
			}
			return $deleted;
		}
		if ( preg_match( '/^DELETE FROM (wp_iarf_audience_[a-z]+)$/', $query, $m ) ) {
			if ( str_ends_with( $m[1], '_daily' ) ) { $count = count( $this->daily ); $this->daily = array(); return $count; }
			if ( str_ends_with( $m[1], '_monthly' ) ) { $count = count( $this->monthly ); $this->monthly = array(); return $count; }
			$count = count( $this->markers ); $this->markers = array(); return $count;
		}
		return 0;
	}

	public function get_var( $query ) {
		$query = trim( (string) $query );
		$this->last_error = '';
		if ( preg_match( "/^SELECT option_value FROM wp_options WHERE option_name = '([^']*)' LIMIT 1$/", $query, $m ) ) {
			return $this->option_rows[ $m[1] ]['value'] ?? null;
		}
		return null;
	}

	public function daily_total( $course, $date, $object, $id, $metric, $audience ) {
		return $this->daily[ $course . '|' . $date . '|' . $object . '|' . $id . '|' . $metric . '|' . $audience ] ?? 0;
	}
	public function monthly_people( $course, $month, $object, $id, $metric ) {
		return $this->monthly[ $course . '|' . $month . '|' . $object . '|' . $id . '|' . $metric ] ?? 0;
	}
}

function rec_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}
function rec_reset(): Audience_Recorder_Test_DB {
	$GLOBALS['rec_options'] = array( 'iarf_audience_db_version' => '1' );
	unset( $GLOBALS['enabled'] );
	$GLOBALS['rec_today'] = '2026-12-23';
	$GLOBALS['rec_unapproved'] = array();
	$GLOBALS['rec_excluded'] = array();
	$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test Browser';
	unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	IARF_LMS_Access_Policy::$courses = array( 5 => (object) array( 'id' => 5, 'status' => 'published' ) );
	IARF_LMS_Access_Policy::$overview = array( 5 => array( '*' => true ) );
	IARF_LMS_Access_Policy::$content = array( 5 => array( '*' => true ) );
	IARF_LMS_Access_Policy::$manage = array();
	IARF_LMS_Access_Policy::$staff = array();
	IARF_LMS_Share_Access::$holds = array();
	$db = new Audience_Recorder_Test_DB();
	IARF_LMS_Published_Snapshot_Reader::$reads = 0;
	// Session 11 is a time slot of session 10; file 31 belongs to the whole course.
	IARF_LMS_Published_Snapshot_Reader::$snapshots = array(
		5 => array(
			'course'      => array( 'id' => 5 ),
			'syllabus'    => array( array( 'id' => 10, 'parent_id' => 0 ), array( 'id' => 12, 'parent_id' => 0 ), array( 'id' => 11, 'parent_id' => 10 ) ),
			'structure'   => array( 'pages' => array( array( 'id' => 20, 'syllabus_id' => 10 ), array( 'id' => 22, 'syllabus_id' => 12 ) ) ),
			'attachments' => array( array( 'id' => 30, 'syllabus_id' => 11 ), array( 'id' => 31, 'syllabus_id' => null ), array( 'id' => 32, 'syllabus_id' => 12 ) ),
		),
		6 => array( 'course' => array( 'id' => 6 ), 'syllabus' => array( array( 'id' => 99, 'parent_id' => 0 ) ) ),
	);
	$GLOBALS['wpdb'] = $db;
	IARF_Audience_Recorder::reset();
	return $db;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-unit-progression.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-share-grant.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/audience/class-audience-schema.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/audience/class-audience-recorder.php';

$db = rec_reset();
rec_assert( true === IARF_Audience_Recorder::enabled(), 'enabled by default with a ready schema' );
$GLOBALS['rec_options']['iarf_audience_enabled'] = '0';
rec_assert( false === IARF_Audience_Recorder::enabled(), 'the option switch turns counting off' );
$GLOBALS['rec_options']['iarf_audience_enabled'] = '1';
$GLOBALS['enabled'] = false;
rec_assert( false === IARF_Audience_Recorder::enabled(), 'the filter switch turns counting off' );
unset( $GLOBALS['enabled'] );
$GLOBALS['rec_options']['iarf_audience_db_version'] = '0';
rec_assert( false === IARF_Audience_Recorder::enabled(), 'an uninstalled schema disables counting' );

/* Visitors count opens and plays, duplicates in one request count once, no people. */
$db = rec_reset();
$events = array(
	array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ),
	array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ),
	array( 'object' => 'text', 'id' => 20, 'metric' => 'open' ),
	array( 'object' => 'resource', 'id' => 30, 'metric' => 'open' ),
	array( 'object' => 'course', 'id' => 5, 'metric' => 'open' ),
);
rec_assert( 4 === IARF_Audience_Recorder::record( 5, $events, 0 ), 'visitor unique events were not counted' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'session', 10, 'open', 'visitor' ), 'duplicate session open counted more than once in one request' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'text', 20, 'open', 'visitor' ), 'text open not counted' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'resource', 30, 'open', 'visitor' ), 'resource open not counted' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'course', 5, 'open', 'visitor' ), 'course open not counted' );
rec_assert( array() === $db->monthly && array() === $db->markers && array() === $db->option_rows, 'visitors must not have people, markers or a month key' );
$daily_inserts = array_filter( $db->queries, static fn( string $q ): bool => str_starts_with( $q, 'INSERT INTO wp_iarf_audience_daily' ) );
rec_assert( 1 === count( $daily_inserts ), 'daily events did not use one multi-row upsert per request' );
$daily_sql = (string) array_values( $daily_inserts )[0];
rec_assert( 4 === substr_count( $daily_sql, '), (' ) + 1, 'multi-row daily upsert shape changed' );
rec_assert( 4 === IARF_Audience_Recorder::record( 5, $events, 0 ), 'a second page load did not count again' );
rec_assert( 2 === $db->daily_total( 5, '2026-12-23', 'session', 10, 'open', 'visitor' ), 'second request did not increment daily totals' );
rec_assert( array() === $db->monthly, 'visitor video or opens must not create monthly rows' );

/* Video start for a visitor creates no watched people row. */
$db = rec_reset();
rec_assert( 1 === IARF_Audience_Recorder::record( 5, array( array( 'object' => 'video', 'id' => 10, 'metric' => 'start' ) ), 0 ), 'visitor video start was not counted' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'video', 10, 'start', 'visitor' ), 'visitor video start daily total missing' );
rec_assert( array() === $db->monthly && array() === $db->markers && array() === $db->option_rows, 'visitor video start created people data' );

/* Unknown metrics, watched, wrong pairs, foreign objects and another course are refused. */
$db = rec_reset();
$refused = array(
	array( 'object' => 'course', 'id' => 5, 'metric' => 'watched' ),
	array( 'object' => 'session', 'id' => 10, 'metric' => 'watched' ),
	array( 'object' => 'session', 'id' => 10, 'metric' => 'unknown' ),
	array( 'object' => 'video', 'id' => 10, 'metric' => 'open' ),
	array( 'object' => 'session', 'id' => 99, 'metric' => 'open' ),
	array( 'object' => 'text', 'id' => 21, 'metric' => 'open' ),
	array( 'object' => 'resource', 'id' => 39, 'metric' => 'open' ),
	array( 'object' => 'video', 'id' => 99, 'metric' => 'start' ),
	array( 'object' => 'course', 'id' => 6, 'metric' => 'open' ),
	array( 'object' => 'page', 'id' => 20, 'metric' => 'open' ),
);
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $refused, 0 ), 'refused events were counted' );
rec_assert( array() === $db->daily && array() === $db->monthly && array() === $db->markers, 'refused events wrote rows' );
rec_assert( 1 === IARF_LMS_Published_Snapshot_Reader::$reads, 'the published course was not read once for the whole request' );

/* What readers no longer see, or do not see yet, is not in the published course and is not counted. */
$db = rec_reset();
IARF_LMS_Published_Snapshot_Reader::$snapshots[5] = null;
rec_assert( 1 === IARF_Audience_Recorder::record( 5, array( array( 'object' => 'course', 'id' => 5, 'metric' => 'open' ), array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ), 0 ), 'without a published version only the course itself is counted' );

/* Every kind of object in one request. */
$db = rec_reset();
$many = array(
	array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ),
	array( 'object' => 'video', 'id' => 11, 'metric' => 'start' ),
	array( 'object' => 'session', 'id' => 12, 'metric' => 'open' ),
	array( 'object' => 'text', 'id' => 20, 'metric' => 'open' ),
	array( 'object' => 'resource', 'id' => 30, 'metric' => 'open' ),
	array( 'object' => 'resource', 'id' => 31, 'metric' => 'open' ),
	array( 'object' => 'course', 'id' => 5, 'metric' => 'open' ),
);
rec_assert( 7 === IARF_Audience_Recorder::record( 5, $many, 0 ), 'valid mixed events were not all counted' );
$db = rec_reset();
IARF_Audience_Recorder::record( 5, array( array( 'object' => 'course', 'id' => 5, 'metric' => 'open' ) ), 0 );
rec_assert( 0 === IARF_LMS_Published_Snapshot_Reader::$reads, 'opening the course alone does not read all of it' );

/* Course open needs overview; other objects need content or a share link. */
$db = rec_reset();
IARF_LMS_Access_Policy::$content[5] = array( '*' => false );
IARF_LMS_Access_Policy::$overview[5] = array( '*' => true );
rec_assert( 1 === IARF_Audience_Recorder::record( 5, array( array( 'object' => 'course', 'id' => 5, 'metric' => 'open' ), array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ), 0 ), 'course open was not allowed by overview alone' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'course', 5, 'open', 'visitor' ) && 0 === $db->daily_total( 5, '2026-12-23', 'session', 10, 'open', 'visitor' ), 'content without permission was counted' );
// A link to one session opens that session, its time slots, its texts and its files, and nothing else.
$link = static fn( int $unit ): object => (object) array( 'id' => 1, 'course_id' => 5, 'syllabus_id' => $unit, 'include_live' => 0, 'expires_at' => '2027-01-01 00:00:00' );
$db = rec_reset();
IARF_LMS_Access_Policy::$content[5] = array( '*' => false );
IARF_LMS_Share_Access::$holds[5] = array( $link( 10 ) );
$everything = array();
foreach ( array( 'session' => array( 10, 11, 12 ), 'text' => array( 20, 22 ), 'resource' => array( 30, 31, 32 ) ) as $object => $ids ) {
	foreach ( $ids as $id ) $everything[] = array( 'object' => $object, 'id' => $id, 'metric' => 'open' );
}
IARF_Audience_Recorder::record( 5, $everything, 0 );
$counted = array_map( static fn( string $key ): string => implode( ' ', array_slice( explode( '|', $key ), 2, 2 ) ), array_keys( $db->daily ) );
sort( $counted );
rec_assert( array( 'resource 30', 'session 10', 'session 11', 'text 20' ) === $counted, 'a link to one session counted something else: ' . implode( ', ', $counted ) );
IARF_LMS_Share_Access::$holds[5] = array( $link( 0 ) );
rec_assert( 8 === IARF_Audience_Recorder::record( 5, $everything, 0 ), 'a link to the whole course does not open all of it' );
IARF_LMS_Share_Access::$holds[5] = array();
IARF_LMS_Access_Policy::$overview[5] = array( '*' => false );
rec_assert( 0 === IARF_Audience_Recorder::record( 5, array( array( 'object' => 'course', 'id' => 5, 'metric' => 'open' ), array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ), 0 ), 'events without overview or content were counted' );

/* Draft, missing course, crawler, disabled and signed-in exclusions count nothing. */
$db = rec_reset();
$one = array( array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) );
IARF_LMS_Access_Policy::$courses[5]->status = 'draft';
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 0 ), 'draft course was counted' );
IARF_LMS_Access_Policy::$courses[5]->status = 'published';
rec_assert( 0 === IARF_Audience_Recorder::record( 99, $one, 0 ), 'missing course was counted' );
$_SERVER['HTTP_USER_AGENT'] = 'Googlebot/2.1 (+http://www.google.com/bot.html)';
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 0 ), 'crawler request was counted' );
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Test Browser';
$GLOBALS['rec_options']['iarf_audience_enabled'] = '0';
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 7 ), 'disabled counting recorded an event' );
$GLOBALS['rec_options']['iarf_audience_enabled'] = '1';
$GLOBALS['rec_unapproved'] = array( 7 );
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 7 ), 'unapproved signed-in account was counted' );
$GLOBALS['rec_unapproved'] = array();
$GLOBALS['rec_excluded'] = array( 7 );
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 7 ), 'statistics-excluded account was counted' );
$GLOBALS['rec_excluded'] = array();
IARF_LMS_Access_Policy::$manage[5] = array( 7 => true );
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 7 ), 'course manager was counted' );
IARF_LMS_Access_Policy::$manage[5] = array();
IARF_LMS_Access_Policy::$staff[5] = array( 7 => true );
rec_assert( 0 === IARF_Audience_Recorder::record( 5, $one, 7 ), 'course staff was counted' );
IARF_LMS_Access_Policy::$staff[5] = array();
rec_assert( array() === $db->daily && array() === $db->markers, 'excluded events wrote data' );

/* Members: markers, one person per object/metric/month, watched marker and month keys. */
$db = rec_reset();
IARF_LMS_Access_Policy::$courses[7] = (object) array( 'id' => 7, 'status' => 'published' );
$member = array(
	array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ),
	array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ),
);
rec_assert( 1 === IARF_Audience_Recorder::record( 5, $member, 7 ), 'member duplicate events not deduplicated' );
rec_assert( 1 === $db->daily_total( 5, '2026-12-23', 'session', 10, 'open', 'member' ), 'member daily total wrong' );
rec_assert( 1 === $db->monthly_people( 5, '2026-12-01', 'session', 10, 'open' ), 'member monthly people wrong' );
rec_assert( 1 === count( $db->markers ), 'member request did not insert one marker' );
$dec_key = $db->option_rows['iarf_audience_key_2026_12']['value'] ?? '';
rec_assert( 'no' === ( $db->option_rows['iarf_audience_key_2026_12']['autoload'] ?? '' ), 'month key was autoloaded' );
rec_assert( 1 === preg_match( '/^[a-f0-9]{64}$/D', $dec_key ), 'month key is not 32 random bytes as hex' );
$expected_marker = '2026-12-01|' . bin2hex( substr( hash_hmac( 'sha256', 'session|10|open|7', $dec_key, true ), 0, 16 ) );
rec_assert( isset( $db->markers[ $expected_marker ] ), 'marker does not match the monthly HMAC contract' );
$option_inserts = array_filter( $db->queries, static fn( string $q ): bool => str_starts_with( $q, 'INSERT IGNORE INTO wp_options' ) );
rec_assert( 1 === count( $option_inserts ), 'month key was not created with INSERT IGNORE' );
rec_assert( 1 === IARF_Audience_Recorder::record( 5, $member, 7 ), 'repeat member event was not counted in daily totals' );
rec_assert( 2 === $db->daily_total( 5, '2026-12-23', 'session', 10, 'open', 'member' ), 'repeat member daily total did not rise' );
rec_assert( 1 === count( $db->markers ) && 1 === $db->monthly_people( 5, '2026-12-01', 'session', 10, 'open' ), 'repeat member event counted the person twice' );

/* video start adds the course watched marker and people row, but not a daily watched row. */
$monthly_before = count( array_filter( $db->queries, static fn( string $q ): bool => str_starts_with( $q, 'INSERT INTO wp_iarf_audience_monthly' ) ) );
rec_assert( 1 === IARF_Audience_Recorder::record( 5, array( array( 'object' => 'video', 'id' => 10, 'metric' => 'start' ) ), 7 ), 'member video start not counted' );
rec_assert( 1 === $db->monthly_people( 5, '2026-12-01', 'video', 10, 'start' ), 'member video start people missing' );
rec_assert( 1 === $db->monthly_people( 5, '2026-12-01', 'course', 5, 'watched' ), 'derived course watched people missing' );
rec_assert( 0 === $db->daily_total( 5, '2026-12-23', 'course', 5, 'watched', 'member' ), 'watched should not be a daily row' );
rec_assert( 3 === count( $db->markers ), 'video start did not add the course watched marker' );
$monthly_after = count( array_filter( $db->queries, static fn( string $q ): bool => str_starts_with( $q, 'INSERT INTO wp_iarf_audience_monthly' ) ) );
rec_assert( $monthly_before + 1 === $monthly_after, 'video start did not use one monthly upsert for new markers' );

/* Markers of one person for two objects differ. */
IARF_Audience_Recorder::record( 5, array( array( 'object' => 'text', 'id' => 20, 'metric' => 'open' ) ), 7 );
$marker_hashes = array_map( static fn( string $key ): string => substr( $key, 11 ), array_keys( $db->markers ) );
rec_assert( count( $marker_hashes ) === count( array_unique( $marker_hashes ) ), 'markers of one person for different objects collided' );

/* Next month: same person counts again with a new key and new marker. */
$GLOBALS['rec_today'] = '2027-01-05';
rec_assert( 1 === IARF_Audience_Recorder::record( 5, $member, 7 ), 'next month event not counted' );
$jan_key = $db->option_rows['iarf_audience_key_2027_01']['value'] ?? '';
rec_assert( '' !== $jan_key && $jan_key !== $dec_key, 'next month did not get its own key' );
rec_assert( 1 === $db->monthly_people( 5, '2026-12-01', 'session', 10, 'open' ) && 1 === $db->monthly_people( 5, '2027-01-01', 'session', 10, 'open' ), 'monthly people were not counted once in each month' );
rec_assert( 2 === $db->daily_total( 5, '2026-12-23', 'session', 10, 'open', 'member' ) && 1 === $db->daily_total( 5, '2027-01-05', 'session', 10, 'open', 'member' ), 'daily totals did not use the local site date' );
$dec_markers = array_filter( array_keys( $db->markers ), static fn( string $key ): bool => str_starts_with( $key, '2026-12-01|' ) );
$jan_markers = array_filter( array_keys( $db->markers ), static fn( string $key ): bool => str_starts_with( $key, '2027-01-01|' ) );
// The first member of January ends December at once, without waiting for the daily clean-up.
rec_assert( 0 === count( $dec_markers ) && 1 === count( $jan_markers ) && ! isset( $db->option_rows['iarf_audience_key_2026_12'] ), 'a new month did not clear the key and markers of the last one' );

/* prune keeps the current month key and markers, removing earlier ones. */
$db->option_rows['iarf_audience_key_2026_11'] = array( 'value' => str_repeat( 'a', 64 ), 'autoload' => 'no' );
$db->markers['2026-11-01|' . str_repeat( 'b', 32 )] = true;
IARF_Audience_Recorder::prune();
rec_assert( ! isset( $db->option_rows['iarf_audience_key_2026_11'] ) && ! isset( $db->option_rows['iarf_audience_key_2026_12'] ), 'prune did not remove earlier month keys' );
rec_assert( isset( $db->option_rows['iarf_audience_key_2027_01'] ), 'prune removed the current month key' );
$remaining_months = array_unique( array_map( static fn( string $key ): string => substr( $key, 0, 10 ), array_keys( $db->markers ) ) );
rec_assert( array( '2027-01-01' ) === array_values( $remaining_months ), 'prune did not keep only the current month markers' );

/* purge empties all totals and removes every month key. */
rec_assert( true === IARF_Audience_Recorder::purge(), 'purge failed' );
rec_assert( array() === $db->daily && array() === $db->monthly && array() === $db->markers, 'purge left audience totals behind' );
rec_assert( ! isset( $db->option_rows['iarf_audience_key_2027_01'] ), 'purge left a month key behind' );

echo "Audience recorder test passed.\n";
