<?php
/** Audience REST routes, permission, disabled behaviour and shapes. */
declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private array $data = array() ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
final class WP_REST_Response {
	public array $headers = array();
	public function __construct( public $data = null, public int $status = 200 ) {}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
	public function set_status( $status ) { $this->status = (int) $status; }
	public function header( $key, $value ) { $this->headers[ (string) $key ] = (string) $value; }
}
function rest_ensure_response( $data ) { return $data instanceof WP_REST_Response ? $data : new WP_REST_Response( $data ); }
function register_rest_route( $namespace, $route, $definition ) {
	$GLOBALS['audience_routes'][ $namespace . $route ] = $definition;
	return true;
}
function get_current_user_id() { return (int) $GLOBALS['audience_user']; }
function current_user_can( $capability ) { return 'manage_options' === $capability && ! empty( $GLOBALS['audience_admin'] ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }

final class IARF_Audience_Recorder {
	public static bool $enabled = true;
	public static int $counted = 1;
	public static array $record_calls = array();
	public static function enabled() { return self::$enabled; }
	public static function record( $course_id, array $events, $user_id ) {
		self::$record_calls[] = array( 'course_id' => $course_id, 'events' => $events, 'user_id' => $user_id );
		return self::$counted;
	}
}
final class IARF_Audience_Report {
	public static $course_result = array( 'course' => true );
	public static $admin_result = array( 'courses' => true );
	public static array $calls = array();
	public function course_report( $course_id, $period = null ) {
		self::$calls[] = array( 'course', $course_id, $period );
		return self::$course_result;
	}
	public function admin_courses( $period = null ) {
		self::$calls[] = array( 'admin', $period );
		return self::$admin_result;
	}
}
final class IARF_LMS_Access_Policy {
	public static $course = null;
	public static bool $can_view = false;
	public static function course( $course_id ) { return self::$course; }
	public static function can_view_learning_analytics( $course, $user_id ) { unset( $course, $user_id ); return self::$can_view; }
}

final class Audience_Test_Request {
	public function __construct( private array $url = array(), private array $query = array(), private $json = null ) {}
	public function get_url_params() { return $this->url; }
	public function get_param( $name ) { return $this->query[ (string) $name ] ?? null; }
	public function get_json_params() { return $this->json; }
}

function audience_controller_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/audience/class-audience-controller.php';

$controller = new IARF_Audience_Controller();
$GLOBALS['audience_routes'] = array();
$controller->register_routes();

/* Routes and their registered request words. */
$count_route = $GLOBALS['audience_routes']['iarf-lms/v1/courses/(?P<id>\d+)/audience'] ?? null;
$report_route = $GLOBALS['audience_routes']['iarf-lms/v1/courses/(?P<id>\d+)/management/audience'] ?? null;
$admin_route = $GLOBALS['audience_routes']['iarf/v1/admin/stats/courses'] ?? null;
audience_controller_assert( is_array( $count_route ) && 'POST' === $count_route['methods'] && '__return_true' === $count_route['permission_callback'], 'counting route not registered as public POST' );
audience_controller_assert( array( $controller, 'record' ) === $count_route['callback'], 'counting callback wrong' );
audience_controller_assert( 1 === $count_route['args']['events']['minItems'] && 20 === $count_route['args']['events']['maxItems'] && true === $count_route['args']['events']['required'] && 'array' === $count_route['args']['events']['type'] && 'object' === $count_route['args']['events']['items']['type'], 'counting events argument schema wrong' );
audience_controller_assert( is_array( $report_route ) && 'GET' === $report_route['methods'] && array( $controller, 'can_view_analytics' ) === $report_route['permission_callback'], 'course report route permission wrong' );
audience_controller_assert( array( $controller, 'course_report' ) === $report_route['callback'] && 'string' === $report_route['args']['period']['type'], 'course report route registration wrong' );
audience_controller_assert( is_array( $admin_route ) && 'GET' === $admin_route['methods'] && array( $controller, 'can_view_admin' ) === $admin_route['permission_callback'] && array( $controller, 'admin_courses' ) === $admin_route['callback'], 'admin report route registration wrong' );

/* Disabled feature: reads are 404 audience_disabled, counting answers counted 0 without work. */
IARF_Audience_Recorder::$enabled = false;
IARF_Audience_Recorder::$record_calls = array();
$GLOBALS['audience_user'] = 7;
IARF_LMS_Access_Policy::$course = (object) array( 'id' => 5 );
$disabled_permission = $controller->can_view_analytics( new Audience_Test_Request( array( 'id' => '5' ) ) );
audience_controller_assert( is_wp_error( $disabled_permission ) && 'audience_disabled' === $disabled_permission->get_error_code() && 404 === ( $disabled_permission->get_error_data()['status'] ?? 0 ), 'disabled management permission is not 404 audience_disabled' );
$disabled_admin = $controller->can_view_admin( new Audience_Test_Request() );
audience_controller_assert( is_wp_error( $disabled_admin ) && 'audience_disabled' === $disabled_admin->get_error_code() && 404 === ( $disabled_admin->get_error_data()['status'] ?? 0 ), 'disabled admin permission is not 404 audience_disabled' );
$disabled_report = $controller->course_report( new Audience_Test_Request( array( 'id' => '5' ), array( 'period' => '2026-12' ) ) );
$disabled_admin_report = $controller->admin_courses( new Audience_Test_Request( array(), array( 'period' => '2026-12' ) ) );
audience_controller_assert( is_wp_error( $disabled_report ) && 'audience_disabled' === $disabled_report->get_error_code() && 404 === ( $disabled_report->get_error_data()['status'] ?? 0 ), 'disabled course report handler is not 404 audience_disabled' );
audience_controller_assert( is_wp_error( $disabled_admin_report ) && 'audience_disabled' === $disabled_admin_report->get_error_code() && 404 === ( $disabled_admin_report->get_error_data()['status'] ?? 0 ), 'disabled admin handler is not 404 audience_disabled' );
$disabled_count = $controller->record( new Audience_Test_Request( array( 'id' => '5' ), array(), array( 'events' => array( array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ) ) ) );
audience_controller_assert( $disabled_count instanceof WP_REST_Response && array( 'counted' => 0 ) === $disabled_count->get_data() && 'no-store, private' === ( $disabled_count->headers['Cache-Control'] ?? '' ), 'disabled counting did not answer counted 0 no-store' );
audience_controller_assert( array() === IARF_Audience_Recorder::$record_calls, 'disabled counting still recorded' );

/* Management permission mirrors learning analytics without learning_rollups. */
IARF_Audience_Recorder::$enabled = true;
$GLOBALS['audience_user'] = 7;
IARF_LMS_Access_Policy::$course = null;
$missing = $controller->can_view_analytics( new Audience_Test_Request( array( 'id' => '5' ) ) );
audience_controller_assert( is_wp_error( $missing ) && 'course_not_found' === $missing->get_error_code() && 404 === ( $missing->get_error_data()['status'] ?? 0 ), 'missing course permission is not 404' );
IARF_LMS_Access_Policy::$course = (object) array( 'id' => 5 );
IARF_LMS_Access_Policy::$can_view = false;
$forbidden = $controller->can_view_analytics( new Audience_Test_Request( array( 'id' => '5' ) ) );
audience_controller_assert( is_wp_error( $forbidden ) && 403 === ( $forbidden->get_error_data()['status'] ?? 0 ), 'management permission did not deny analytics readers' );
IARF_LMS_Access_Policy::$can_view = true;
audience_controller_assert( true === $controller->can_view_analytics( new Audience_Test_Request( array( 'id' => '5' ) ) ), 'management permission denied allowed analytics reader' );
$GLOBALS['audience_admin'] = true;
audience_controller_assert( true === $controller->can_view_admin( new Audience_Test_Request() ), 'admin permission denied administrator' );
$GLOBALS['audience_admin'] = false;
audience_controller_assert( false === $controller->can_view_admin( new Audience_Test_Request() ), 'admin permission allowed non-administrator' );

/* Counting validates shape and returns counted. */
$valid_body = array( 'events' => array( array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ) );
$GLOBALS['audience_user'] = 7;
IARF_Audience_Recorder::$record_calls = array();
IARF_Audience_Recorder::$counted = 3;
$member_response = $controller->record( new Audience_Test_Request( array( 'id' => '5' ), array(), $valid_body ) );
audience_controller_assert( $member_response instanceof WP_REST_Response && array( 'counted' => 3 ) === $member_response->get_data() && 'no-store, private' === ( $member_response->headers['Cache-Control'] ?? '' ), 'member counting response wrong' );
audience_controller_assert( array( array( 'course_id' => 5, 'events' => $valid_body['events'], 'user_id' => 7 ) ) === IARF_Audience_Recorder::$record_calls, 'recorder input wrong' );

$GLOBALS['audience_user'] = 0;
$visitor_response = $controller->record( new Audience_Test_Request( array( 'id' => '5' ), array(), $valid_body ) );
audience_controller_assert( $visitor_response instanceof WP_REST_Response && array( 'counted' => 3 ) === $visitor_response->get_data(), 'visitor counting response wrong' );


$invalid_bodies = array(
	null,
	array(),
	array( 'events' => array() ),
	array( 'events' => 'not-an-array' ),
	array( 'events' => array_fill( 0, 21, array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ) ),
	array( 'events' => array( 'first' => array( 'object' => 'session', 'id' => 10, 'metric' => 'open' ) ) ),
	array( 'events' => array( 'not-an-object' ) ),
	array( 'events' => array( array( 'object' => 'session', 'id' => 10 ) ) ),
	array( 'events' => array( array( 'object' => 'session', 'id' => '10', 'metric' => 'open' ) ) ),
	array( 'events' => array( array( 'object' => 'session', 'id' => 0, 'metric' => 'open' ) ) ),
	array( 'events' => array( array( 'object' => '', 'id' => 10, 'metric' => 'open' ) ) ),
	array( 'events' => array( array( 'object' => 'session', 'id' => 10, 'metric' => '' ) ) ),
);
IARF_Audience_Recorder::$record_calls = array();
foreach ( $invalid_bodies as $index => $body ) {
	$shape_error = $controller->record( new Audience_Test_Request( array( 'id' => '5' ), array(), $body ) );
	audience_controller_assert( is_wp_error( $shape_error ) && 'audience_invalid_events' === $shape_error->get_error_code() && 400 === ( $shape_error->get_error_data()['status'] ?? 0 ), 'wrong counting body shape accepted at index ' . $index );
}
audience_controller_assert( array() === IARF_Audience_Recorder::$record_calls, 'wrong counting body still reached recorder' );

/* Read handlers return reports no-store and propagate report errors. */
$GLOBALS['audience_user'] = 7;
IARF_LMS_Access_Policy::$course = (object) array( 'id' => 5 );
IARF_Audience_Report::$course_result = array( 'period' => '2026-12', 'items' => array() );
IARF_Audience_Report::$admin_result = array( 'period' => 'all', 'courses' => array() );
IARF_Audience_Report::$calls = array();
$course_response = $controller->course_report( new Audience_Test_Request( array( 'id' => '5' ), array( 'period' => '2026-12' ) ) );
audience_controller_assert( $course_response instanceof WP_REST_Response && array( 'period' => '2026-12', 'items' => array() ) === $course_response->get_data() && 'no-store, private' === ( $course_response->headers['Cache-Control'] ?? '' ), 'course report response wrong' );
$admin_response = $controller->admin_courses( new Audience_Test_Request( array(), array( 'period' => 'all' ) ) );
audience_controller_assert( $admin_response instanceof WP_REST_Response && array( 'period' => 'all', 'courses' => array() ) === $admin_response->get_data() && 'no-store, private' === ( $admin_response->headers['Cache-Control'] ?? '' ), 'admin report response wrong' );
audience_controller_assert( array( array( 'course', 5, '2026-12' ), array( 'admin', 'all' ) ) === IARF_Audience_Report::$calls, 'report service calls wrong' );
IARF_Audience_Report::$course_result = new WP_Error( 'audience_invalid_period', 'bad period', array( 'status' => 400 ) );
$bad_report = $controller->course_report( new Audience_Test_Request( array( 'id' => '5' ), array( 'period' => 'nope' ) ) );
audience_controller_assert( is_wp_error( $bad_report ) && 'audience_invalid_period' === $bad_report->get_error_code(), 'report error was not propagated' );
IARF_Audience_Report::$course_result = array( 'ok' => true );
IARF_LMS_Access_Policy::$course = null;
$missing_report = $controller->course_report( new Audience_Test_Request( array( 'id' => '5' ), array( 'period' => '2026-12' ) ) );
audience_controller_assert( is_wp_error( $missing_report ) && 'course_not_found' === $missing_report->get_error_code(), 'missing course report was not 404' );

echo "Audience controller test passed.\n";
