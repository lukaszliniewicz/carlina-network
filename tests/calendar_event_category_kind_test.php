<?php
/**
 * An event's category decides which fields are required by its kind, not by its name: a deadline is the category of
 * kind deadline, and a course is the category of kind course. The real events controller validates over a stand-in
 * for the categories table.
 */
declare(strict_types=1);

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
		$datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
		if ( false === $datetime ) {
			return gmdate( $format, 0 );
		}
		$datetime->setTimezone( new DateTimeZone( 'UTC' ) );
		return $datetime->format( $format );
	}
}

$root = dirname( __DIR__ );
$calendar_includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once __DIR__ . '/fixtures/calendar-multisession-database.php';

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $default;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		return false;
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		return true;
	}
}
require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

/** The categories the calendar keeps, as the database reads them: their names and kinds. */
final class Category_Kind_Categories_Stand_In {
	public string $prefix = 'wp_';

	/** @var array<int,object> */
	public array $categories = [];

	public function get_results( $query, $output = null ) {
		if ( false === strpos( $query, 'wp_iarf_cal_categories' ) ) {
			throw new RuntimeException( 'Unexpected query: ' . $query );
		}
		return $this->categories;
	}
}

$categories = new Category_Kind_Categories_Stand_In();
$categories->categories = [
	(object) [ 'id' => 5, 'category_name' => 'Dated tasks', 'category_order' => 0, 'kind' => 'deadline' ],
	(object) [ 'id' => 6, 'category_name' => 'Deadline', 'category_order' => 1, 'kind' => '' ],
	(object) [ 'id' => 7, 'category_name' => 'Lectures', 'category_order' => 2, 'kind' => 'course' ],
	(object) [ 'id' => 8, 'category_name' => 'Course Sessions', 'category_order' => 3, 'kind' => '' ],
];
$GLOBALS['wpdb'] = $categories;

$controller = ( new ReflectionClass( 'IARF_Cal_REST_Events_Controller' ) )->newInstanceWithoutConstructor();
$validate = new ReflectionMethod( 'IARF_Cal_REST_Events_Controller', 'validate_item_params' );
$validate->setAccessible( true );

/** The fields a case is missing, keyed as the controller reports them; true when the case is valid. */
function category_kind_check( ReflectionMethod $validate, IARF_Cal_REST_Events_Controller $controller, array $params ) {
	$result = $validate->invoke( $controller, $params );
	if ( true === $result ) {
		return true;
	}
	return array_keys( $result->get_error_data()['details'] );
}

function category_kind_assert( bool $condition, string $name ): void {
	global $assertions;
	$assertions++;
	if ( ! $condition ) {
		throw new RuntimeException( $name );
	}
}

$assertions = 0;

$dated = [ 'title' => 'Example task', 'category_id' => 5 ];
category_kind_assert( true === category_kind_check( $validate, $controller, $dated ), 'a category of kind deadline needs only a title, whatever its name' );

$named_deadline = [ 'title' => 'Example task', 'category_id' => 6, 'description' => 'Example text', 'event_timezone' => 'UTC', 'organiser_type' => 'chapter', 'location_type' => 'online', 'online_link' => 'https://example.org/meeting', 'start_date' => '2030-01-01 10:00:00' ];
category_kind_assert( true === category_kind_check( $validate, $controller, $named_deadline ), 'a category named Deadline without the deadline kind is an ordinary event, and a complete one is valid' );

$without_start = [ 'title' => 'Example task', 'category_id' => 6 ];
$missing = category_kind_check( $validate, $controller, $without_start );
category_kind_assert( is_array( $missing ) && in_array( 'description', $missing, true ), 'a category named Deadline without the kind still requires the description' );

$course = [ 'title' => 'Example course', 'category_id' => 7, 'description' => 'Example text', 'event_timezone' => 'UTC', 'organiser_type' => 'chapter', 'location_type' => 'online', 'online_link' => 'https://example.org/meeting', 'start_date' => '2030-01-01 10:00:00' ];
$missing = category_kind_check( $validate, $controller, $course );
category_kind_assert( $missing === [ 'course_link' ], 'a category of kind course requires a course link, whatever its name' );

$named_course = $course;
$named_course['category_id'] = 8;
category_kind_assert( true === category_kind_check( $validate, $controller, $named_course ), 'a category whose name contains course, without the kind, needs no course link' );

$with_link = $course;
$with_link['course_link'] = 'https://example.org/course';
category_kind_assert( true === category_kind_check( $validate, $controller, $with_link ), 'a course category with its course link is valid' );

$result = $validate->invoke( $controller, $course );
category_kind_assert( is_wp_error( $result ) && 'rest_invalid_params' === $result->get_error_code(), 'a refused event is reported with the rest_invalid_params code' );
category_kind_assert( 'Course link is required for events in a "Course" category.' === $result->get_error_data()['details']['course_link'], 'the course link message keeps its wording' );

echo "Calendar event category kind test passed ({$assertions} assertions).\n";
