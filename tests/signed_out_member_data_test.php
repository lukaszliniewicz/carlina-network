<?php

declare(strict_types=1);

// Runs the two real classes that keep member posts and uploads away from signed-out visitors, over stand-ins for WordPress.
define( 'ABSPATH', __DIR__ );

$state = [ 'user' => 0, 'ajax' => false, 'served' => '', 'component' => '', 'bp_user' => false, 'bp_group' => false, 'action' => '', 'attachment' => 0, 'status' => 200, 'removed' => [], 'hooks' => [] ];
const APPROVED = [ 2, 3, 8 ];
const ADMIN = 8;
const OWNER = 2;
const PRIVATE_UPLOAD = 33;
const PUBLIC_PICTURE = 34;

function add_filter( string $hook, $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['state']['hooks'][ $hook ] = [ $callback, $priority ]; }
function add_action( string $hook, $callback, int $priority = 10, int $args = 1 ): void { add_filter( $hook, $callback, $priority, $args ); }
function remove_action( string $hook, $callback ): void { $GLOBALS['state']['removed'][] = $callback; }
function wp_doing_ajax(): bool { return $GLOBALS['state']['ajax']; }
function iarf_rest_served_route(): string { return $GLOBALS['state']['served']; }
function iarf_rest_is_client_request( $request ): bool { return $request->get_route() === $GLOBALS['state']['served']; }
function iarf_user_is_approved( int $user_id ): bool { return in_array( $user_id, APPROVED, true ); }
function get_current_user_id(): int { return $GLOBALS['state']['user']; }
function home_url( string $path ): string { return 'https://example.test' . $path; }
function bp_is_user(): bool { return $GLOBALS['state']['bp_user']; }
function bp_is_group(): bool { return $GLOBALS['state']['bp_group']; }
function bp_current_action(): string { return $GLOBALS['state']['action']; }
function bp_current_component(): string { return $GLOBALS['state']['component']; }
function bp_get_displayed_user_username(): string { return 'ada'; }
function bp_get_current_group_slug(): string { return 'readers'; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function is_attachment(): bool { return $GLOBALS['state']['attachment'] > 0; }
function get_queried_object_id(): int { return $GLOBALS['state']['attachment']; }
function status_header( int $status ): void { $GLOBALS['state']['status'] = $status; }
function nocache_headers(): void {}

final class WP_Error {
    public function __construct( public string $code, public string $message, public array $data ) {}
}
final class Member_Data_Request {
    public function __construct( private string $method, private string $route ) {}
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
}
final class IARF_Media_Derivative_Service {
    public static function is_chat_attachment( int $id ): bool { return false; }
    public static function is_restricted_attachment( int $id ): bool { return PRIVATE_UPLOAD === $id && OWNER !== $GLOBALS['state']['user']; }
}
final class IARF_Media_Access_Policy {
    public static function is_media_administrator( $user_id = null ): bool { return ADMIN === ( $user_id ?? $GLOBALS['state']['user'] ); }
}
$wp_query = new class() {
    public bool $missing = false;
    public function set_404(): void { $this->missing = true; }
};

function check( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Signed-out member data failed: {$message}\n" ); exit( 1 ); }
    $GLOBALS['checks'] = ( $GLOBALS['checks'] ?? 0 ) + 1;
}
function with( array $changes, callable $run ) {
    $before = $GLOBALS['state'];
    $GLOBALS['state'] = array_merge( $before, $changes );
    try { return $run(); } finally { $GLOBALS['state'] = $before; }
}
function read_media( int $user, string $path, string $method = 'GET', ?string $served = null ): string {
    $route = '/wp/v2/media' . $path;
    $result = with( [ 'user' => $user, 'served' => $served ?? $route ], static fn() => IARF_Member_Upload_Visibility::restrict_rest_reads( null, null, new Member_Data_Request( $method, $route ) ) );
    return $result instanceof WP_Error ? (string) $result->data['status'] : 'open';
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/';
require $plugin . 'inc/services/class-buddypress-front-door.php';
require $plugin . 'inc/services/class-member-upload-visibility.php';
IARF_BuddyPress_Front_Door::register_hooks();
IARF_Member_Upload_Visibility::register_hooks();

// Feeds of posts are off for everyone, and BuddyPress's pages lead to the app.
check( '__return_false' === $state['hooks']['bp_activity_enable_feeds'][0], 'BuddyPress feeds are off' );
$url = static fn( array $changes ): string => with( $changes, [ 'IARF_BuddyPress_Front_Door', 'app_url' ] );
check( 'https://example.test/network/activity/' === $url( [ 'component' => 'activity', 'action' => 'feed' ] ), 'the feed address leads to the app' );
check( 'https://example.test/network/members/' === $url( [ 'component' => 'members' ] ), 'the member directory leads to the app' );
check( 'https://example.test/network/groups/' === $url( [ 'component' => 'groups' ] ), 'the group directory leads to the app' );
check( 'https://example.test/network/members/ada/' === $url( [ 'component' => 'activity', 'bp_user' => true ] ), 'a member page leads to the app' );
check( 'https://example.test/network/groups/readers/tasks/' === $url( [ 'component' => 'groups', 'bp_group' => true, 'action' => 'tasks' ] ), 'a known group page keeps its place' );
foreach ( [ 'roster', 'events', 'meetings' ] as $tab ) check( "https://example.test/network/groups/readers/{$tab}/" === $url( [ 'component' => 'groups', 'bp_group' => true, 'action' => $tab ] ), "the old {$tab} page of a group leads to its tab in the app" );
check( 'https://example.test/network/groups/readers/' === $url( [ 'component' => 'groups', 'bp_group' => true, 'action' => 'activity' ] ), 'any other group page leads to the group' );
foreach ( [ '', 'register', 'activate' ] as $component ) check( '' === $url( [ 'component' => $component ] ), "no redirect for '{$component}'" );

// BuddyPress's AJAX lists and embeds need an approved account.
$view = static fn( int $user, array $changes, string $cap = 'bp_view' ): bool => [ 'exist' ] === with( $changes, static fn() => IARF_BuddyPress_Front_Door::restrict_background_views( [ 'exist' ], $cap, $user ) );
check( ! $view( 0, [ 'ajax' => true ] ), 'a visitor gets no AJAX list' );
check( ! $view( 5, [ 'ajax' => true ] ), 'a pending account gets no AJAX list' );
check( $view( OWNER, [ 'ajax' => true ] ), 'an approved member keeps AJAX lists' );
check( ! $view( 0, [ 'served' => '/oembed/1.0/embed' ] ), 'a visitor gets no post embed' );
check( $view( 0, [ 'served' => '/iarf/v1/learning' ] ) && $view( 0, [] ), 'internal reads are untouched' );
check( $view( 0, [ 'ajax' => true ], 'bp_moderate' ), 'other capabilities are untouched' );

// WordPress's media routes.
check( '401' === read_media( 0, '' ) && '401' === read_media( 0, '', 'HEAD' ), 'a visitor cannot list the media library' );
check( 'open' === read_media( 3, '' ), 'a signed-in account keeps its list' );
check( '404' === read_media( 0, '/33' ) && '404' === read_media( 3, '/33' ), 'a private upload is unknown to others' );
check( 'open' === read_media( OWNER, '/33' ) && 'open' === read_media( ADMIN, '/33' ), 'the uploader and staff read it' );
check( 'open' === read_media( 0, '/34' ), 'a public picture stays readable' );
check( 'open' === read_media( 0, '/33', 'GET', '/wp/v2/posts' ), 'an internal read is untouched' );
check( 'open' === read_media( 3, '/33', 'POST' ), 'changes keep WordPress\'s own check' );
check( 5 < $state['hooks']['rest_pre_dispatch'][1] && 10 > $state['hooks']['rest_pre_dispatch'][1], 'the check runs before the response is built' );

// Embeds and attachment pages.
check( 0 === IARF_Member_Upload_Visibility::restrict_embed( PRIVATE_UPLOAD ) && PUBLIC_PICTURE === IARF_Member_Upload_Visibility::restrict_embed( PUBLIC_PICTURE ), 'only a private upload loses its embed' );
$state['attachment'] = PUBLIC_PICTURE;
IARF_Member_Upload_Visibility::restrict_page();
check( ! $wp_query->missing, 'the page of a public picture stays' );
$state['attachment'] = PRIVATE_UPLOAD;
IARF_Member_Upload_Visibility::restrict_page();
check( $wp_query->missing && 404 === $state['status'] && [ 'redirect_canonical' ] === $state['removed'], 'the page of a private upload is not found, and nothing redirects to its name' );

echo "Signed-out member data passed ({$GLOBALS['checks']} checks).\n";
