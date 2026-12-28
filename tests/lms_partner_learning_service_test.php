<?php

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['partner_options'] = [];
$GLOBALS['partner_transients'] = [];
$GLOBALS['partner_deleted_transients'] = [];
$GLOBALS['partner_requests'] = [];
$GLOBALS['partner_routes'] = [];
$GLOBALS['partner_current_user_id'] = 91;

function get_option( string $name, $default = false ) { return $GLOBALS['partner_options'][ $name ] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool { $GLOBALS['partner_options'][ $name ] = $value; return true; }
function get_transient( string $key ) { return $GLOBALS['partner_transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl ): bool { $GLOBALS['partner_transients'][ $key ] = $value; return true; }
function delete_transient( string $key ): bool { $GLOBALS['partner_deleted_transients'][] = $key; unset( $GLOBALS['partner_transients'][ $key ] ); return true; }
function home_url( string $path = '/' ): string { return 'https://network.test' . $path; }
function rest_ensure_response( $value ) { return $value; }
function is_wp_error( $value ): bool { return false; }
function get_current_user_id(): int { return (int) $GLOBALS['partner_current_user_id']; }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && 91 === get_current_user_id(); }
function wp_set_current_user( int $user_id ) { $GLOBALS['partner_current_user_id'] = $user_id; return null; }

class Partner_Test_Request {
    public array $params = [];
    public function __construct( public string $method, public string $route ) {}
    public function set_param( string $name, $value ): void { $this->params[ $name ] = $value; }
}
final class WP_REST_Request extends Partner_Test_Request {}
final class Partner_Test_Response {
    public function __construct( private $data, private int $status = 200, private bool $error = false ) {}
    public function get_data() { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function is_error(): bool { return $this->error; }
}
function rest_do_request( Partner_Test_Request $request ) {
    $GLOBALS['partner_requests'][] = [ 'route' => $request->route, 'params' => $request->params, 'user_id' => get_current_user_id() ];
    $handler = $GLOBALS['partner_routes'][ $request->route ] ?? null;
    return is_callable( $handler ) ? $handler( $request ) : new Partner_Test_Response( null, 404, true );
}
function partner_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Partner Learning test failed: {$message}\n" ); exit( 1 ); }
}
function partner_reset( array $options = [] ): void {
    $GLOBALS['partner_options'] = array_merge( [ 'iarf_lms_partner_learning_enabled' => '0', 'iarf_lms_partner_learning_collection_id' => 0 ], $options );
    $GLOBALS['partner_transients'] = [];
    $GLOBALS['partner_deleted_transients'] = [];
    $GLOBALS['partner_requests'] = [];
    $GLOBALS['partner_routes'] = [];
    $GLOBALS['partner_current_user_id'] = 91;
    IARF_LMS_Partner_Learning_Service::reset_cache();
}
function partner_collection( int $id, string $title, array $extra = [] ): array {
    return array_merge( [ 'id' => $id, 'title' => $title, 'description' => '', 'permalink' => "https://network.test/library/collections/{$id}/", 'visibility' => 'public' ], $extra );
}
function partner_item( int $id, string $title, array $extra = [] ): array {
    return array_merge( [
        'id' => $id, 'title' => $title, 'description' => '', 'permalink' => "https://network.test/library/items/{$id}/", 'visibility' => 'public', 'access_level' => 'public',
        'type_slug' => 'course', 'is_recommendation' => true,
        'versions' => [ [ 'version_role' => 'main', 'readiness_status' => 'ready', 'source_type' => 'url', 'is_primary' => true, 'source_value' => "https://partner.test/course/{$id}" ] ],
    ], $extra );
}
function partner_ready_routes( array $providers, array $items_by_provider ): void {
    $GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static fn() => new Partner_Test_Response( partner_collection( 10, 'Partner Learning', [ 'display_mode' => 'subcollections', 'subcollections' => $providers ] ) );
    $GLOBALS['partner_routes']['/free-library/v1/items'] = static function( Partner_Test_Request $request ) use ( $items_by_provider ) {
        $provider = (int) ( $request->params['collections'] ?? 0 );
        $page = (int) ( $request->params['page'] ?? 0 );
        return new Partner_Test_Response( $items_by_provider[ $provider ][ $page ] ?? [] );
    };
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-partner-learning-service.php';

partner_reset();
$disabled = ( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( $disabled['status'] === 'disabled' && $disabled['providers'] === [] && $GLOBALS['partner_requests'] === [], 'disabled default makes no Library request' );

// Administrators must be able to validate and manage a root before publication.
partner_reset( [ 'iarf_lms_partner_learning_collection_id' => 10 ] );
partner_ready_routes( [ partner_collection( 2, 'Provider' ) ], [ 2 => [ 1 => [ partner_item( 21, 'Course' ) ] ] ] );
$service = new IARF_LMS_Partner_Learning_Service();
$settings = $service->settings_projection( true );
partner_assert( $settings['partner_learning_ready'] && ! $settings['partner_learning_enabled'] && $settings['partner_learning_item_count'] === 1, 'admin readiness works while the feature remains disabled' );
partner_assert( $settings['partner_learning_collection_url'] === 'https://network.test/library/collections/10/', 'admin gets a verified manage-content URL before enabling' );
partner_assert( $service->projection()['providers'] === [] && $service->projection()['status'] === 'disabled', 'admin inspection never publishes the disabled catalogue' );
$GLOBALS['partner_current_user_id'] = 0;
$public_settings = $service->settings_projection( true );
partner_assert( $public_settings['partner_learning_status'] === 'disabled' && $public_settings['partner_learning_collection_url'] === null && $public_settings['partner_learning_item_count'] === 0, 'public settings cannot reuse an admin-only disabled preview' );
partner_assert( get_option( 'iarf_lms_partner_learning_enabled' ) === '0', 'inspection makes no settings writes' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1' ] );
partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->projection()['status'] === 'unconfigured', 'enabled feature without a root is unconfigured' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->projection()['status'] === 'collection_missing', 'missing root remains distinguishable' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static fn() => new Partner_Test_Response( [ 'id' => 10 ], 200 );
partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->projection()['status'] === 'library_unavailable', 'incompatible root response fails closed' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static fn() => new Partner_Test_Response( partner_collection( 10, 'Partner Learning', [ 'display_mode' => 'subcollections', 'visibility' => 'private', 'subcollections' => [] ] ) );
partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->projection()['status'] === 'collection_not_public', 'private root never becomes ready' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$providers = [ partner_collection( 3, 'zeta' ), partner_collection( 2, 'Álpha' ), partner_collection( 4, 'Private', [ 'visibility' => 'private' ] ) ];
$eligible = partner_item( 31, 'beta' );
$eligible['terms'] = [ 'type' => [ [ 'slug' => 'course', 'name' => 'Course' ] ] ];
unset( $eligible['type_slug'] );
$eligible['authors_full'] = [ [ 'id' => 9, 'display_name' => 'Example Teacher' ] ];
$bad_versions = [
    partner_item( 32, 'bad protocol', [ 'versions' => [ [ 'version_role' => 'main', 'readiness_status' => 'ready', 'source_type' => 'url', 'is_primary' => true, 'source_value' => 'javascript:alert(1)' ] ] ] ),
    partner_item( 33, 'two urls', [ 'versions' => [
        [ 'version_role' => 'main', 'readiness_status' => 'ready', 'source_type' => 'url', 'is_primary' => true, 'source_value' => 'https://partner.test/one' ],
        [ 'version_role' => 'main', 'readiness_status' => 'ready', 'source_type' => 'url', 'is_primary' => true, 'source_value' => 'https://partner.test/two' ],
    ] ] ),
    partner_item( 34, 'not ready', [ 'versions' => [ [ 'version_role' => 'main', 'readiness_status' => 'processing', 'source_type' => 'url', 'is_primary' => true, 'source_value' => 'https://partner.test/no' ] ] ] ),
    partner_item( 35, 'private item', [ 'hidden' => true ] ),
    partner_item( 36, 'not recommendation', [ 'is_recommendation' => false ] ),
    partner_item( 37, 'external detail page', [ 'permalink' => 'https://partner.test/course/37' ] ),
];
partner_ready_routes( $providers, [ 2 => [ 1 => array_merge( [ $eligible ], $bad_versions ) ], 3 => [ 1 => [ partner_item( 40, 'Alpha' ), partner_item( 39, 'alpha' ) ] ] ] );
$ready = ( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( $ready['status'] === 'ready' && $ready['provider_count'] === 2 && $ready['item_count'] === 3, 'only direct public providers and valid recommendation courses are projected' );
partner_assert( array_column( $ready['providers'], 'id' ) === [ 2, 3 ], 'providers have stable normalized ordering' );
partner_assert( array_column( $ready['providers'][1]['items'], 'id' ) === [ 39, 40 ], 'items use title then numeric-ID ordering' );
partner_assert( $ready['providers'][0]['items'][0]['external_url'] === 'https://partner.test/course/31', 'only the safe primary URL is exposed' );
partner_assert( $ready['providers'][0]['items'][0]['authors'][0]['name'] === 'Example Teacher', 'current public Library author metadata is normalized' );
partner_assert( get_current_user_id() === 91, 'the original administrator principal is restored after Library reads' );
partner_assert( count( array_filter( $GLOBALS['partner_requests'], static fn( $row ) => 0 !== $row['user_id'] ) ) === 0, 'all shared-cache Library reads execute as anonymous' );
foreach ( array_slice( $GLOBALS['partner_requests'], 1 ) as $request ) {
    partner_assert( $request['route'] === '/free-library/v1/items' && $request['params']['type'] === 'course' && $request['params']['is_recommendation'] === 1 && $request['params']['per_page'] === IARF_LMS_Partner_Learning_Service::ITEMS_PER_PAGE && $request['params']['orderby'] === 'menu_order' && $request['params']['order'] === 'asc', 'provider item request is explicitly bounded and filtered' );
}
$request_count = count( $GLOBALS['partner_requests'] );
( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( count( $GLOBALS['partner_requests'] ) === $request_count, 'request-local memoization avoids duplicate Library reads' );
IARF_LMS_Partner_Learning_Service::reset_cache();
( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( count( $GLOBALS['partner_requests'] ) > $request_count, 'each new request revalidates public Library visibility' );
IARF_LMS_Partner_Learning_Service::invalidate_cache( 10 );
partner_assert( $GLOBALS['partner_deleted_transients'] === [ 'iarf_lms_partner_learning_10_v1' ], 'settings invalidation removes the Network-owned transient' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$page_one = [];
for ( $i = 1; $i <= IARF_LMS_Partner_Learning_Service::ITEMS_PER_PAGE; $i++ ) $page_one[] = partner_item( 100 + $i, 'Page one ' . $i );
partner_ready_routes( [ partner_collection( 2, 'Provider' ) ], [ 2 => [ 1 => $page_one, 2 => [ partner_item( 200, 'Page two' ) ] ] ] );
$paginated = ( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( $paginated['item_count'] === IARF_LMS_Partner_Learning_Service::ITEMS_PER_PAGE + 1, 'explicit second page is consumed within the fixed cap' );
partner_assert( count( array_filter( $GLOBALS['partner_requests'], static fn( $row ) => ( $row['params']['page'] ?? 0 ) === 2 ) ) === 1, 'pagination stops after the short second page' );

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$restricted = partner_item( 301, 'Members only', [ 'access_level' => 'members_only' ] );
$conditional = partner_item( 302, 'Public metadata only', [ 'access_level' => 'public_view_private_access' ] );
$missing_access = partner_item( 303, 'Unspecified access' );
unset( $missing_access['access_level'] );
$explicit_public = partner_item( 304, 'Unconditionally public' );
partner_ready_routes( [ partner_collection( 2, 'Provider' ) ], [ 2 => [ 1 => [ $restricted, $conditional, $missing_access, $explicit_public ] ] ] );
$access_bounded = ( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( $access_bounded['item_count'] === 1 && $access_bounded['providers'][0]['items'][0]['id'] === 304, 'only explicit unconditional public access may enter the shared projection' );
partner_assert( $GLOBALS['partner_transients'] === [], 'the projection creates no cross-request cache without a revocation contract' );

// Real REST denial and missing-route shapes must produce useful diagnoses.
foreach ( [
    [ 403, [ 'code' => 'rest_forbidden' ], 'collection_not_public' ],
    [ 404, [ 'code' => 'rest_no_route' ], 'library_unavailable' ],
    [ 404, [ 'code' => 'rest_collection_not_found' ], 'collection_missing' ],
] as [ $status, $data, $expected ] ) {
    partner_reset( [ 'iarf_lms_partner_learning_collection_id' => 10 ] );
    $GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static fn() => new Partner_Test_Response( $data, $status, true );
    partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->settings_projection( true )['partner_learning_status'] === $expected, 'real Library REST failure is classified: ' . $expected );
    partner_assert( get_current_user_id() === 91, 'the administrator principal survives a REST denial' );
}
partner_reset( [ 'iarf_lms_partner_learning_collection_id' => 10 ] );
$GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static fn() => new Partner_Test_Response( partner_collection( 10, 'Root', [ 'display_mode' => 'items', 'subcollections' => [] ] ) );
partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->settings_projection( true )['partner_learning_status'] === 'collection_invalid', 'a wrong display mode has an actionable diagnosis' );

// A warm pre-upgrade transient must not outlive revocation of any catalogue layer.
foreach ( [ 'root', 'provider', 'item' ] as $revoked ) {
    partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
    partner_ready_routes( [ partner_collection( 2, 'Provider' ) ], [ 2 => [ 1 => [ partner_item( 21, 'Course' ) ] ] ] );
    $before = ( new IARF_LMS_Partner_Learning_Service() )->projection();
    partner_assert( $before['item_count'] === 1, 'revocation fixture starts visible' );
    $GLOBALS['partner_transients']['iarf_lms_partner_learning_10_v1'] = $before;
    if ( $revoked === 'root' ) {
        $GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static fn() => new Partner_Test_Response( [ 'code' => 'rest_forbidden' ], 403, true );
    } else {
        partner_ready_routes(
            [ partner_collection( 2, 'Provider', $revoked === 'provider' ? [ 'visibility' => 'private' ] : [] ) ],
            [ 2 => [ 1 => [ partner_item( 21, 'Course', $revoked === 'item' ? [ 'access_level' => 'members_only' ] : [] ) ] ] ]
        );
    }
    IARF_LMS_Partner_Learning_Service::reset_cache();
    $after = ( new IARF_LMS_Partner_Learning_Service() )->projection();
    partner_assert( $after['item_count'] === 0 && $after['providers'] === [], 'revoked ' . $revoked . ' cannot survive a warm transient' );
}

partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$GLOBALS['partner_routes']['/free-library/v1/collections/10'] = static function() { throw new RuntimeException( 'Library unavailable' ); };
partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->projection()['status'] === 'library_unavailable' && get_current_user_id() === 91, 'throwing Library reads fail closed and restore the principal' );

// Current Library public URLs and the Library buttons agree on primary selection.
partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$main = [ 'version_role' => 'main', 'readiness_status' => 'ready', 'source_type' => 'url', 'is_primary' => true, 'url' => 'https://partner.test/authorized', 'source_value' => 'https://partner.test/raw' ];
partner_ready_routes( [ partner_collection( 2, 'Provider' ) ], [ 2 => [ 1 => [
    partner_item( 51, 'Authorized URL', [ 'versions' => [ array_merge( $main, [ 'version_role' => 'subtitle' ] ), $main ] ] ),
    partner_item( 52, 'Redacted URL', [ 'versions' => [ array_merge( $main, [ 'url' => '' ] ) ] ] ),
    partner_item( 53, 'Ambiguous primary types', [ 'versions' => [ $main, array_merge( $main, [ 'source_type' => 'google_drive' ] ) ] ] ),
] ] ] );
$selection = ( new IARF_LMS_Partner_Learning_Service() )->projection();
partner_assert( $selection['item_count'] === 1 && $selection['providers'][0]['items'][0]['external_url'] === 'https://partner.test/authorized', 'only one authorized unambiguous primary destination is projected' );

foreach ( [ 'https://partner.test/path\\unexpected', "https://partner.test/line\nbreak", 'https://user:pass@partner.test/course' ] as $unsafe_url ) {
    partner_reset( [ 'iarf_lms_partner_learning_enabled' => '1', 'iarf_lms_partner_learning_collection_id' => 10 ] );
    partner_ready_routes( [ partner_collection( 2, 'Provider' ) ], [ 2 => [ 1 => [
        partner_item( 61, 'Unsafe URL', [ 'versions' => [ array_merge( $main, [ 'url' => $unsafe_url ] ) ] ] ),
    ] ] ] );
    partner_assert( ( new IARF_LMS_Partner_Learning_Service() )->projection()['item_count'] === 0, 'PHP and the Library handoff both reject browser-ambiguous URLs' );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';
partner_reset( [ 'iarf_lms_partner_learning_enabled' => '0', 'iarf_lms_partner_learning_collection_id' => 10 ] );
$controller = ( new ReflectionClass( IARF_LMS_API_Controller::class ) )->newInstanceWithoutConstructor();
$endpoint_projection = $controller->get_partner_learning();
partner_assert( $endpoint_projection['status'] === 'disabled' && $endpoint_projection['providers'] === [], 'public controller delegates to the normalized service projection' );
$saved = $controller->apply_settings_payload( [ 'partner_learning_enabled' => true, 'partner_learning_collection_id' => 22 ] );
partner_assert( ! empty( $saved['success'] ) && get_option( 'iarf_lms_partner_learning_enabled' ) === '1' && get_option( 'iarf_lms_partner_learning_collection_id' ) === 22, 'partner settings persist independently of localization migration state' );
partner_assert( in_array( 'iarf_lms_partner_learning_10_v1', $GLOBALS['partner_deleted_transients'], true ) && in_array( 'iarf_lms_partner_learning_22_v1', $GLOBALS['partner_deleted_transients'], true ), 'settings persistence invalidates old and current Partner Learning caches' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-admin-command-registry.php';
$validated = IARF_Admin_Command_Registry::validate_lms_settings( [ 'partner_learning_enabled' => true, 'partner_learning_collection_id' => null ] );
partner_assert( $validated === [ 'partner_learning_enabled' => true, 'partner_learning_collection_id' => null ], 'admin settings allow-list accepts only persisted Partner Learning fields' );

$before_lazy_settings = count( $GLOBALS['partner_requests'] );
$lightweight_settings = ( new IARF_LMS_Partner_Learning_Service() )->settings_projection();
partner_assert( count( $GLOBALS['partner_requests'] ) === $before_lazy_settings, 'normal settings reads never traverse partner collections or items' );
partner_assert( $lightweight_settings['partner_learning_status'] === 'not_loaded' && $lightweight_settings['partner_learning_item_count'] === 0, 'uninspected availability never pretends its zero count is a verified empty catalogue' );
// Large cards may use the public cover rendition, never an unvalidated image URL.
foreach (['https://network.test/art/cover.webp', 'javascript:alert(1)', 'https://name:password@network.test/cover.jpg'] as $cover) {
    partner_reset(['iarf_lms_partner_learning_enabled'=>'1', 'iarf_lms_partner_learning_collection_id'=>10]);
    partner_ready_routes([partner_collection(2, 'Provider')], [2=>[1=>[partner_item(21, 'Course', ['thumbnail_url'=>'https://network.test/art/thumb.webp', 'cover_url'=>$cover])]]]);
    $image_item = (new IARF_LMS_Partner_Learning_Service())->projection()['providers'][0]['items'][0];
    partner_assert($image_item['thumbnail_url'] === 'https://network.test/art/thumb.webp', 'thumbnail fallback survives cover projection');
    partner_assert(($image_item['cover_url'] ?? null) === ($cover === 'https://network.test/art/cover.webp' ? $cover : null), 'only safe public cover URLs reach partner cards');
}

echo "LMS Partner Learning service test passed.\n";
