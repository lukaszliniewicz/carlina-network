<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['media_file_cookie_user'] = 22;
$GLOBALS['media_file_object'] = [ 'id' => 71, 'uuid' => 'a3b2c1d0-1234-4abc-9def-0123456789ab', 'owner_user_id' => 9, 'state' => 'ready', 'source_generation' => 1, 'policy_generation' => 4, 'storage_driver' => 'local', 'storage_key' => 'objects/original', 'mime_type' => 'application/pdf' ];
$GLOBALS['media_file_references'] = [ [ 'visibility' => 'group_private', 'group_id' => 8 ] ];
// 22 and 31 belong to private group 8, 23 does not; 31 is a pending account.
$GLOBALS['media_file_approved'] = [ 1, 22, 23 ];

class WP_Error {
    public function __construct( public string $code, public string $message, public array $data ) {}
}
class WP_REST_Request implements ArrayAccess {
    /** @param array<string, string> $headers Keyed as WordPress canonicalises them (sec_fetch_site). */
    public function __construct( private array $params, private string $method = 'GET', private array $headers = [] ) {}
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function get_method() { return $this->method; }
    public function get_header( $key ) { return $this->headers[ strtolower( str_replace( '-', '_', (string) $key ) ) ] ?? null; }
    public function offsetExists( mixed $offset ): bool { return isset( $this->params[ $offset ] ); }
    public function offsetGet( mixed $offset ): mixed { return $this->params[ $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void { $this->params[ $offset ] = $value; }
    public function offsetUnset( mixed $offset ): void { unset( $this->params[ $offset ] ); }
}
class WP_REST_Response {
    public function __construct( public mixed $data, public int $status, public array $headers ) {}
}
class IARF_Media_Registry {
    public static function get_object_by_attachment_id( $id ) { return $GLOBALS['media_file_object']; }
    public static function get_object_by_uuid( $uuid ) { return $GLOBALS['media_file_object']; }
    public static function get_references( $id ) { return $GLOBALS['media_file_references']; }
}
// Thrown where each route starts to read the bytes it has decided to send.
final class Media_File_Delivered extends RuntimeException {}
class IARF_Media_Storage_Manager {
    public static function driver( $driver ) { throw new Media_File_Delivered( 'asset' ); }
}
function get_current_user_id() { return 0; }
function wp_validate_auth_cookie( $cookie, $scheme ) { return $GLOBALS['media_file_cookie_user']; }
function get_post_type( $id ) { return 'attachment'; }
function get_post_meta( $id, $key, $single ) {
    if ( IARF_Media_Derivative_Service::META_STATUS === $key ) throw new Media_File_Delivered( 'derivative' );
    return '_iarf_app_media' === $key ? '1' : '';
}
function get_post_field( $field, $id ) { return 9; }
function iarf_get_attachment_activity_refs( $id ) { return $GLOBALS['media_file_legacy_refs'] ?? []; }
function iarf_network_activity_media_context( $id ) { return [ 'visibility' => 'group_private', 'group_id' => 8, 'owner_user_id' => 9 ]; }
function get_post_mime_type( $id ) { return 'application/pdf'; }
function get_attached_file( $id ) { throw new RuntimeException( 'Canonical objects must not consult the deleted staging file.' ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( (string) $value ); }
function absint( $value ) { return abs( (int) $value ); }
function rest_url( $path ) { return 'https://example.test/wp-json/' . $path; }
function esc_url_raw( $url ) { return (string) $url; }
function wp_salt( $scheme ) { return 'test-session-secret'; }
function apply_filters( $hook, $value ) { return $value; }
function add_query_arg( $args, $value, $url = null ) {
    if ( ! is_array( $args ) ) { $args = [ $args => $value ]; $value = $url; }
    return $value . ( str_contains( $value, '?' ) ? '&' : '?' ) . http_build_query( $args );
}
function user_can( $user_id, $capability ) { return 1 === $user_id; }
function iarf_user_has_full_group_access( $user_id, $group_id ) { return in_array( $user_id, [ 22, 31 ], true ) && 8 === $group_id; }
function iarf_user_is_approved( $user_id ) { return in_array( (int) $user_id, $GLOBALS['media_file_approved'], true ); }
function groups_get_group( $args ) { return (object) [ 'id' => $args['group_id'], 'status' => 'private' ]; }
function groups_get_groupmeta( $group_id, $key, $single ) {
    if ( IARF_Group_Avatar_Derivative_Service::GROUPMETA_STAGED_SOURCE === $key ) throw new Media_File_Delivered( 'group_avatar' );
    return IARF_Group_Avatar_Derivative_Service::GROUPMETA_POLICY_GENERATION === $key ? 3 : '';
}
function groups_update_groupmeta( $group_id, $key, $value ) { return true; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_mime_type( $value ) { return (string) $value; }

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-media-url-signer.php';
require_once $services . 'class-media-access-policy.php';
require_once $services . 'class-media-delivery-service.php';
require_once $services . 'class-media-derivative-service.php';
require_once $services . 'class-group-avatar-derivative-service.php';

function assert_file_route( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

assert_file_route( IARF_Media_Derivative_Service::get_file_url( 42 ) === 'https://example.test/wp-json/iarf/v1/media/42/file', 'Document projections must expose a durable URL without a viewer token.' );
$response = IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42 ] ) );
assert_file_route( $response instanceof WP_REST_Response && 302 === $response->status, 'A group member browser must resolve a canonical file without the old staging path.' );
assert_file_route( str_contains( $response->headers['Location'], '/assets/a3b2c1d0-1234-4abc-9def-0123456789ab/original?' ) && str_contains( $response->headers['Location'], 'viewer=22' ), 'The redirect must issue fresh access for the current member.' );
assert_file_route( 'private, no-store' === $response->headers['Cache-Control'], 'A private redirect must never be cached.' );
$response = IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42, 'download' => '1' ], 'HEAD' ) );
assert_file_route( $response instanceof WP_REST_Response && str_contains( $response->headers['Location'], 'download=1' ), 'HEAD and explicit download mode must remain supported.' );
$GLOBALS['media_file_cookie_user'] = 23;
$legacy_policy = new ReflectionMethod( IARF_Media_Derivative_Service::class, 'viewer_can_access_attachment' );
assert_file_route( false === $legacy_policy->invoke( null, 42, 23 ), 'Legacy derivative aliases must also enforce the current registry policy.' );
assert_file_route( true === $legacy_policy->invoke( null, 42, 22 ), 'Legacy derivative aliases must retain current group-member access.' );
$saved_object = $GLOBALS['media_file_object'];
$GLOBALS['media_file_object'] = null;
$GLOBALS['media_file_legacy_refs'] = [ 123 ];
assert_file_route( false === $legacy_policy->invoke( null, 42, 23 ), 'Unregistered attachments must resolve their private activity references.' );
assert_file_route( true === $legacy_policy->invoke( null, 42, 22 ), 'Unregistered private activity attachments must remain available to group members.' );
$GLOBALS['media_file_object'] = $saved_object;
$GLOBALS['media_file_legacy_refs'] = [];
$response = IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42 ] ) );
assert_file_route( $response instanceof WP_Error && 403 === $response->data['status'], 'A signed-in non-member must not receive a redirect.' );
$GLOBALS['media_file_cookie_user'] = 0;
$response = IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42 ] ) );
assert_file_route( $response instanceof WP_Error && 403 === $response->data['status'], 'Anonymous callers must not receive private download access.' );

// Every route that identifies a member from the session cookie: another site's
// script, image or frame gets exactly the visitor's answer, the site's own page
// and a link opened from elsewhere get the member's, and an unapproved account
// is a visitor however it is identified.
function media_route_outcome( callable $serve ): string {
    try {
        $response = $serve();
    } catch ( Media_File_Delivered $delivered ) {
        return 'delivered';
    }
    if ( $response instanceof WP_REST_Response ) {
        parse_str( (string) parse_url( (string) ( $response->headers['Location'] ?? '' ), PHP_URL_QUERY ), $target );
        return isset( $target['signature'] ) ? 'delivered' : 'redirect:' . $response->status;
    }
    return $response instanceof WP_Error ? "refused:{$response->code}:{$response->data['status']}" : 'unexpected';
}

$uuid = $GLOBALS['media_file_object']['uuid'];
$route_signature = new ReflectionMethod( IARF_Media_Derivative_Service::class, 'route_signature' );
$route_signed = static function( string $resource, int $viewer ) use ( $route_signature ): array {
    $expires = time() + 300;
    return [ 'viewer' => $viewer, 'expires' => $expires, 'signature' => $route_signature->invoke( null, 42, $resource, $viewer, $expires ) ];
};
$asset_signed = static function( string $url, string $type, $id, string $variant, int $viewer, int $policy ): array {
    parse_str( (string) parse_url( IARF_Media_URL_Signer::build_url( $url, $type, $id, $variant, $viewer, $policy, 1 ), PHP_URL_QUERY ), $params );
    return $params;
};
$routes = [
    'media delivery' => [
        static fn( array $params, array $headers ) => IARF_Media_Delivery_Service::serve( new WP_REST_Request( [ 'uuid' => $uuid, 'profile' => 'original' ] + $params, 'GET', $headers ) ),
        static fn( int $viewer ) => $asset_signed( 'https://example.test/wp-json/iarf/v1/assets/' . $uuid . '/original', 'asset', $uuid, 'original', $viewer, 4 ),
    ],
    'group avatar' => [
        static fn( array $params, array $headers ) => IARF_Group_Avatar_Derivative_Service::serve_group_avatar_route( new WP_REST_Request( [ 'id' => 8, 'profile' => 'thumb' ] + $params, 'GET', $headers ) ),
        static fn( int $viewer ) => $asset_signed( 'https://example.test/wp-json/iarf/v1/groups/8/avatar/thumb', 'group_avatar', 8, 'thumb', $viewer, 3 ),
    ],
    'derivative route' => [
        static fn( array $params, array $headers ) => IARF_Media_Derivative_Service::serve_derivative_route( new WP_REST_Request( [ 'id' => 42, 'profile' => 'thumb' ] + $params, 'GET', $headers ) ),
        static fn( int $viewer ) => $route_signed( 'thumb', $viewer ),
    ],
    'file route' => [
        static fn( array $params, array $headers ) => IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42 ] + $params, 'GET', $headers ) ),
        static fn( int $viewer ) => $route_signed( 'file', $viewer ),
    ],
];
$own_page = [ 'sec_fetch_site' => 'same-origin', 'sec_fetch_mode' => 'no-cors', 'sec_fetch_dest' => 'image' ];
$elsewhere = [
    'a script on another site'   => [ 'sec_fetch_site' => 'cross-site', 'sec_fetch_mode' => 'cors', 'sec_fetch_dest' => 'empty' ],
    'an image on another site'   => [ 'sec_fetch_site' => 'cross-site', 'sec_fetch_mode' => 'no-cors', 'sec_fetch_dest' => 'image' ],
    'a frame on another site'    => [ 'sec_fetch_site' => 'cross-site', 'sec_fetch_mode' => 'navigate', 'sec_fetch_dest' => 'iframe' ],
    'an image on a sibling site' => [ 'sec_fetch_site' => 'same-site', 'sec_fetch_mode' => 'no-cors', 'sec_fetch_dest' => 'image' ],
];
$link_from_elsewhere = [ 'sec_fetch_site' => 'cross-site', 'sec_fetch_mode' => 'navigate', 'sec_fetch_dest' => 'document' ];
foreach ( $routes as $label => [ $serve, $signed ] ) {
    $GLOBALS['media_file_cookie_user'] = 0;
    $visitor = media_route_outcome( static fn() => $serve( [], [] ) );
    assert_file_route( str_starts_with( $visitor, 'refused:' ), "The {$label} must refuse members-only media to a visitor ({$visitor})." );

    $GLOBALS['media_file_cookie_user'] = 22;
    foreach ( $elsewhere as $kind => $headers ) {
        $outcome = media_route_outcome( static fn() => $serve( [], $headers ) );
        assert_file_route( $visitor === $outcome, "The {$label} must give {$kind} the visitor's answer, not the member's ({$outcome})." );
    }
    $outcome = media_route_outcome( static fn() => $serve( [], $own_page ) );
    assert_file_route( 'delivered' === $outcome, "The {$label} must deliver members-only media to the member on the site's own page ({$outcome})." );
    $outcome = media_route_outcome( static fn() => $serve( [], $link_from_elsewhere ) );
    assert_file_route( 'delivered' === $outcome, "The {$label} must deliver members-only media to a member following a link from elsewhere ({$outcome})." );
    $outcome = media_route_outcome( static fn() => $serve( [], [] ) );
    assert_file_route( 'delivered' === $outcome, "The {$label} must take a browser without fetch metadata at its word ({$outcome})." );

    $GLOBALS['media_file_cookie_user'] = 31;
    $outcome = media_route_outcome( static fn() => $serve( [], $own_page ) );
    assert_file_route( $visitor === $outcome, "The {$label} must refuse a pending group member's browser session ({$outcome})." );

    $GLOBALS['media_file_cookie_user'] = 0;
    $outcome = media_route_outcome( static fn() => $serve( $signed( 31 ), [] ) );
    assert_file_route( $visitor === $outcome, "The {$label} must refuse a pending group member's validly signed address ({$outcome})." );
    $outcome = media_route_outcome( static fn() => $serve( $signed( 22 ), $elsewhere['an image on another site'] ) );
    assert_file_route( 'delivered' === $outcome, "The {$label} must still deliver a member's signed address embedded elsewhere ({$outcome})." );
}
$GLOBALS['media_file_cookie_user'] = 0;
$GLOBALS['media_file_references'] = [ [ 'visibility' => 'public' ] ];
$response = IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42 ] ) );
assert_file_route( $response instanceof WP_REST_Response && ! str_contains( $response->headers['Location'], 'signature=' ), 'Public files must remain available without a session.' );
$GLOBALS['media_file_object']['state'] = 'orphaned';
$response = IARF_Media_Derivative_Service::serve_file_route( new WP_REST_Request( [ 'id' => 42 ] ) );
assert_file_route( $response instanceof WP_Error && 404 === $response->data['status'], 'Orphaned canonical records must not fall back to stale files.' );

echo "Media file route test passed (member, non-member, anonymous, public, HEAD, canonical storage, fetch metadata and approval on the four session routes).\n";
