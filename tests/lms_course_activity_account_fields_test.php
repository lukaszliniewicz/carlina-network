<?php

declare(strict_types=1);

// Runs the real course discussion reader over one post with a reply, as BuddyPress loads them.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
}
class WP_REST_Controller {}
final class IARF_LMS_Access_Policy {
    public static function can_read_discussion( $course, $user_id ): bool { return true; }
}
final class Course_Activity_Request implements ArrayAccess {
    public function get_param( string $key ) { return null; }
    public function offsetExists( mixed $key ): bool { return 'id' === $key; }
    public function offsetGet( mixed $key ): mixed { return 'id' === $key ? 5 : null; }
    public function offsetSet( mixed $key, mixed $value ): void {}
    public function offsetUnset( mixed $key ): void {}
}

function course_activity_row( int $id, int $user_id, string $content, array $children = [] ): object {
    return (object) [
        'id' => $id, 'user_id' => $user_id, 'component' => 'activity', 'type' => 'activity_update', 'item_id' => 0,
        'action' => 'posted', 'content' => $content, 'date_recorded' => '2026-12-01 10:00:00', 'children' => $children,
        'user_email' => "member-{$user_id}@example.test", 'user_login' => "login-{$user_id}", 'display_name' => "Member {$user_id}",
    ];
}
function get_current_user_id(): int { return 9; }
function iarf_user_can_view_activity( $activity, $user_id ): bool { return true; }
function iarf_activity_liker_identities_visible( $activity, $user_id ): bool { return true; }
function iarf_get_activity_attachments( $id ): array { return []; }
function get_userdata( $id ): object { return (object) [ 'display_name' => "Member {$id}", 'user_nicename' => "member-{$id}", 'user_email' => "member-{$id}@example.test", 'user_login' => "login-{$id}" ]; }
function get_avatar_url( $id, $args = [] ): string { return "/avatar/{$id}"; }
function bp_core_fetch_avatar( array $args ): string { return '/avatar/' . $args['item_id']; }
function bp_activity_get_meta( $id, $key, $single = true ) { return ''; }
function bp_activity_get_user_favorites( $user_id ): array { return []; }
function bp_activity_get( array $args ): array {
    return [ 'activities' => [ course_activity_row( 21, 3, 'A question', [ course_activity_row( 22, 4, 'An answer' ) ] ) ], 'total' => 1 ];
}
final class WP_REST_Response {
    public array $headers = [];
    public function __construct( private array $data ) {}
    public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
    public function get_data(): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

$class = new ReflectionClass( 'IARF_LMS_API_Controller' );
$controller = $class->newInstanceWithoutConstructor();
$class->getProperty( 'course_service' )->setValue( $controller, new class() {
    public function get_course_record( int $id ): object { return (object) [ 'id' => $id ]; }
} );
$json = (string) json_encode( $controller->get_course_activity( new Course_Activity_Request() )->get_data() );

foreach ( [ 'A question', 'An answer', 'Member 3', 'Member 4' ] as $kept ) {
    if ( ! str_contains( $json, $kept ) ) { fwrite( STDERR, "Course discussion lost '{$kept}': {$json}\n" ); exit( 1 ); }
}
if ( preg_match( '/user_email|user_login|@example\.test|login-\d/', $json, $match ) ) {
    fwrite( STDERR, "Course discussion gives away an account field: {$match[0]}\n" );
    exit( 1 );
}
echo "Course discussion account fields passed.\n";
