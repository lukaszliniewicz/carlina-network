<?php
/**
 * POST iarf/v1/members/me/device-timezone: approved members store their
 * browser's canonical zone; nothing else changes. The registration and the
 * route-policy inventory entry must agree.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['device_route'] = array(
    'user_id' => 0,
    'approved' => array(),
    'meta' => array(),
    'routes' => array(),
);

class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code, $message, $data = array() ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code() {
        return $this->code;
    }

    public function get_error_data() {
        return $this->data;
    }
}

final class Device_Route_Request {
    private $params;

    public function __construct( array $params ) {
        $this->params = $params;
    }

    public function get_param( $key ) {
        return $this->params[ $key ] ?? null;
    }
}

// The controller delegates its other routes to this service.
final class IARF_Member_Service {}

function add_filter() {
    return true;
}

// The sign-up route lists the site's languages: an English site that names no others.
function get_option( $name, $default = false ) {
    return $default;
}

function get_locale() {
    return 'en_US';
}

function apply_filters( $hook, $value, ...$args ) {
    return $value;
}

function register_rest_route( $namespace, $route, $args ) {
    $GLOBALS['device_route']['routes'][ $namespace . $route . '|' . $args['methods'] ] = $args;
    return true;
}

function is_user_logged_in() {
    return $GLOBALS['device_route']['user_id'] > 0;
}

function get_current_user_id() {
    return $GLOBALS['device_route']['user_id'];
}

function iarf_user_is_approved( $user_id ) {
    return in_array( (int) $user_id, $GLOBALS['device_route']['approved'], true );
}

function get_user_meta( $user_id, $key, $single = false ) {
    return $GLOBALS['device_route']['meta'][ (int) $user_id ][ $key ] ?? '';
}

function update_user_meta( $user_id, $key, $value ) {
    $GLOBALS['device_route']['meta'][ (int) $user_id ][ $key ] = $value;
    return true;
}

function rest_ensure_response( $value ) {
    return $value;
}

function assert_device_route( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$root = dirname( __DIR__ );
$plugin_root = $root . '/wp-content/plugins/iarf-network';
require_once $plugin_root . '/inc/helpers.php';
require_once $plugin_root . '/inc/api/class-member-controller.php';
require_once $root . '/ops/route-inventory-schema.php';

$controller = new IARF_Member_Controller( new IARF_Member_Service() );
$controller->register_routes();

// --- Registration and its route-policy entry ---
$route = $GLOBALS['device_route']['routes']['iarf/v1/members/me/device-timezone|POST'] ?? null;
assert_device_route( is_array( $route ), 'the route should be registered as POST iarf/v1/members/me/device-timezone' );
assert_device_route( array( $controller, 'update_device_timezone' ) === $route['callback'], 'the route should call update_device_timezone' );
assert_device_route( array( $controller, 'can_update_device_timezone' ) === $route['permission_callback'], 'the route should check can_update_device_timezone' );

$inventory = json_decode( (string) file_get_contents( $plugin_root . '/config/route-policy-inventory.json' ), true );
$entries = array_values( array_filter( $inventory['routes'], static function ( $entry ) {
    return '/iarf/v1/members/me/device-timezone' === $entry['path'];
} ) );
assert_device_route( 1 === count( $entries ), 'the route should have exactly one route-policy entry' );
$entry = $entries[0];
$identity = 'iarf/v1|POST|/iarf/v1/members/me/device-timezone|IARF_Member_Controller::update_device_timezone';
$request_schema = array();
foreach ( $route['args'] as $name => $schema ) {
    $request_schema[ $name ] = iarf_inventory_compact_argument_schema( $schema );
}
ksort( $request_schema, SORT_STRING );
assert_device_route( substr( hash( 'sha256', $identity ), 0, 20 ) === $entry['id'], 'the entry id should hash the route identity' );
assert_device_route( 'IARF_Member_Controller::can_update_device_timezone' === $entry['permission_callback'], 'the entry should name the permission callback' );
assert_device_route( $request_schema === $entry['schema']['request'], 'the entry request schema should match the registered args' );
assert_device_route(
    'self' === $entry['auth_class']
    && array( 'type' => 'member', 'resolver' => 'current_actor', 'scope' => '' ) === $entry['resource']
    && 'private' === $entry['data_class']
    && 'no-store' === $entry['cache_policy']
    && 'self-write' === $entry['rate_policy'],
    'the entry should be a private self-scoped member write'
);
assert_device_route(
    'generic.self' === $entry['projection'] && 'projection:generic.self' === $entry['schema']['response'],
    'the entry projection should pass { timezone, changed } through'
);

// --- Permission ---
$GLOBALS['device_route']['user_id'] = 0;
$signed_out = $controller->can_update_device_timezone();
assert_device_route( $signed_out instanceof WP_Error && 401 === $signed_out->get_error_data()['status'], 'signed-out requests should be refused with 401' );

$GLOBALS['device_route']['user_id'] = 31;
$pending = $controller->can_update_device_timezone();
assert_device_route( $pending instanceof WP_Error && 'rest_account_pending' === $pending->get_error_code() && 403 === $pending->get_error_data()['status'], 'pending accounts should be refused with 403' );

$GLOBALS['device_route']['user_id'] = 30;
$GLOBALS['device_route']['approved'] = array( 30 );
assert_device_route( true === $controller->can_update_device_timezone(), 'approved members should be allowed' );

// --- Writes ---
$calendar_document = array( 'schema_version' => 1, 'revision' => 3, 'timezone' => 'Asia/Tokyo' );
$GLOBALS['device_route']['meta'][30] = array(
    'iarf_network_personal_calendar_preferences' => $calendar_document,
    'timezone_string' => 'Asia/Tokyo',
);

$first = $controller->update_device_timezone( new Device_Route_Request( array( 'timezone' => 'Asia/Calcutta' ) ) );
assert_device_route( array( 'timezone' => 'Asia/Kolkata', 'changed' => true ) === $first, 'a new zone should be stored canonically and reported as changed' );
assert_device_route( 'Asia/Kolkata' === get_user_meta( 30, 'iarf_network_device_timezone', true ), 'the canonical zone should be stored in iarf_network_device_timezone' );

$again = $controller->update_device_timezone( new Device_Route_Request( array( 'timezone' => 'Asia/Kolkata' ) ) );
assert_device_route( array( 'timezone' => 'Asia/Kolkata', 'changed' => false ) === $again, 'the same zone again should report changed: false' );

foreach ( array( 'Not/AZone', '+02:00', '', str_repeat( 'A', 65 ) ) as $invalid ) {
    $refused = $controller->update_device_timezone( new Device_Route_Request( array( 'timezone' => $invalid ) ) );
    assert_device_route(
        $refused instanceof WP_Error && 'invalid_timezone' === $refused->get_error_code() && 422 === $refused->get_error_data()['status'],
        "'{$invalid}' should be refused with 422 invalid_timezone"
    );
}
assert_device_route( 'Asia/Kolkata' === get_user_meta( 30, 'iarf_network_device_timezone', true ), 'an invalid zone should not overwrite the stored zone' );

assert_device_route(
    array(
        'iarf_network_personal_calendar_preferences' => $calendar_document,
        'timezone_string' => 'Asia/Tokyo',
        'iarf_network_device_timezone' => 'Asia/Kolkata',
    ) === $GLOBALS['device_route']['meta'][30],
    'the Calendar document and timezone_string should be untouched'
);

fwrite( STDOUT, "Member device timezone route tests passed.\n" );
