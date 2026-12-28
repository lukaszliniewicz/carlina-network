<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_current_user_id() { return (int) ( $GLOBALS['test_current_user'] ?? 0 ); }
function current_user_can( $capability ) {
    return 'manage_options' === $capability && in_array( (int) get_current_user_id(), [ 1 ], true );
}
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }

class IARF_LMS_Access_Policy {
    public static function can_manage( $course, $user_id ) { return 9 === (int) $user_id; }
    public static function can_manage_course_id( $course_id, $user_id ) { unset( $course_id ); return 9 === (int) $user_id; }
}

final class Pandrator_Admin_Only_Courses {
    public function get_course_record( $course_id ) { return (object) [ 'id' => (int) $course_id ]; }
}

final class Pandrator_Admin_Only_Request implements ArrayAccess {
    private $params;
    public function __construct( array $params ) { $this->params = $params; }
    public function offsetExists( $offset ): bool { return isset( $this->params[ $offset ] ); }
    public function offsetGet( $offset ): mixed { return $this->params[ $offset ] ?? null; }
    public function offsetSet( $offset, $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ): void { unset( $this->params[ $offset ] ); }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function get_json_params(): array { return $this->params; }
    public function get_params(): array { return $this->params; }
}

function pandrator_admin_only_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Pandrator admin-only test failed: {$message}\n" ); exit( 1 ); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-mcp-lms-tools.php';

$reflection = new ReflectionClass( IARF_LMS_API_Controller::class );
$controller = $reflection->newInstanceWithoutConstructor();
$property = $reflection->getProperty( 'course_service' );
$property->setAccessible( true );
$property->setValue( $controller, new Pandrator_Admin_Only_Courses() );

$request = new Pandrator_Admin_Only_Request( [ 'id' => 12 ] );

// A course manager who is not an administrator is refused at the route.
$GLOBALS['test_current_user'] = 9;
$result = $controller->check_pandrator_binding_permission( $request );
pandrator_admin_only_assert( is_wp_error( $result ) && 'forbidden' === $result->get_error_code(), 'a non-administrator course manager must get 403 on Pandrator binding routes' );

// An administrator passes.
$GLOBALS['test_current_user'] = 1;
pandrator_admin_only_assert( true === $controller->check_pandrator_binding_permission( $request ), 'an administrator must pass the Pandrator binding permission' );

// MCP bind/unbind resolve to those same admin-only routes.
foreach ( [
    'bind_pandrator' => '/iarf-lms/v1/courses/12/pandrator-binding',
    'unbind_pandrator' => '/iarf-lms/v1/courses/12/pandrator-binding/unbind',
] as $action => $path ) {
    $operation = IARF_MCP_LMS_Tools::resolve( 'iarf_lms_media', [
        'action' => $action,
        'course_id' => 12,
        'entity_type' => 'syllabus',
        'entity_id' => 5,
        'body' => [ 'timeline_group' => 'original', 'expected_revision' => 1 ],
    ] );
    pandrator_admin_only_assert( is_array( $operation ) && 'POST' === $operation['method'] && $path === $operation['arguments']['path'], "MCP {$action} must resolve to the admin-only route {$path}" );
}

echo "Pandrator binding admin-only test passed.\n";
