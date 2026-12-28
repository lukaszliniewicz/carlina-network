<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * Every contacts route is classified by its own generator rule, admitted by
 * the kernel's group-feature branch, and recorded in the reviewed inventory
 * exactly as the generator writes it. A route added later without its rule
 * fails here before it can fall back to inferred, admin-only actions.
 *
 *   php tests/group_contacts_route_inventory_test.php            check
 *   php tests/group_contacts_route_inventory_test.php --export   print the registered routes as a
 *                                                                runtime export for ops/build-route-policy-inventory.php
 *
 * The routes are captured from the controller's own registration under the
 * contacts fixture, not from a running site.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../ops/route-inventory-schema.php';

$root = dirname( __DIR__ );
$inc = $root . '/wp-content/plugins/iarf-network/inc';
foreach ( [ 'records-service', 'entries-service', 'labels-service', 'settings-service', 'changes-service' ] as $file ) {
    require_once "{$inc}/contacts/class-group-contacts-{$file}.php";
}
require_once "{$inc}/api/class-group-contacts-controller.php";
require_once "{$inc}/contacts/class-group-contacts-site-service.php";
require_once "{$inc}/api/class-group-contacts-admin-controller.php";

function contacts_route_callable( $callback ): string {
    return is_array( $callback ) && 2 === count( $callback )
        ? ( is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0] ) . '::' . $callback[1]
        : ( is_string( $callback ) ? $callback : gettype( $callback ) );
}

contacts_world();
( new IARF_Group_Contacts_Controller() )->register_routes();
$group_route_count = count( $GLOBALS['fixture_routes'] );
( new IARF_Group_Contacts_Admin_Controller() )->register_routes();
$admin_registrations = array_slice( $GLOBALS['fixture_routes'], $group_route_count );
$GLOBALS['fixture_routes'] = array_slice( $GLOBALS['fixture_routes'], 0, $group_route_count );

// The same shape ops/export-route-inventory.php writes on a running site.
function contacts_route_export( array $registrations ): array {
$export = [];
foreach ( $registrations as $registered ) {
    $handlers = isset( $registered['args']['callback'] ) ? [ $registered['args'] ] : $registered['args'];
    foreach ( $handlers as $handler ) {
        if ( ! is_array( $handler ) || ! isset( $handler['callback'] ) ) continue;
        $methods = array_values( array_filter( array_map( 'trim', explode( ',', strtoupper( (string) $handler['methods'] ) ) ) ) );
        sort( $methods, SORT_STRING );
        $args = [];
        foreach ( (array) ( $handler['args'] ?? [] ) as $name => $schema ) {
            $args[ (string) $name ] = iarf_inventory_compact_argument_schema( $schema );
        }
        ksort( $args, SORT_STRING );
        $export[] = [
            'namespace'           => $registered['namespace'],
            'path'                => '/' . $registered['namespace'] . $registered['route'],
            'methods'             => $methods,
            'callback'            => contacts_route_callable( $handler['callback'] ),
            'permission_callback' => contacts_route_callable( $handler['permission_callback'] ?? null ),
            'args'                => $args,
        ];
    }
}
return $export;
}

function contacts_route_document( array $export ): string {
    return json_encode( [ 'schema_version' => 1, 'route_count' => count( $export ), 'routes' => $export ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
}

/** @return array{0:int,1:array<int,array<string,mixed>>,2:string} Exit status, generated entries, first output lines. */
function contacts_route_generate( string $root, array $export ): array {
    $file = tempnam( sys_get_temp_dir(), 'contacts-routes-' );
    file_put_contents( $file, contacts_route_document( $export ) );
    $output = [];
    $status = 1;
    exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $file ) . ' 2>&1', $output, $status );
    unlink( $file );
    $generated = json_decode( implode( "\n", $output ), true );
    return [ $status, is_array( $generated ) ? (array) ( $generated['routes'] ?? [] ) : [], implode( ' ', array_slice( $output, 0, 3 ) ) ];
}

$export = contacts_route_export( $GLOBALS['fixture_routes'] );
$admin_export = contacts_route_export( $admin_registrations );
$document = contacts_route_document( array_merge( $export, $admin_export ) );

if ( in_array( '--export', $argv, true ) ) {
    echo $document;
    exit( 0 );
}

check_same( 30, count( $export ), 'the controller registers the 30 contacts routes' );
foreach ( $export as $route ) {
    check( 1 === count( $route['methods'] ), "{$route['path']} is registered with one method" );
    check( 0 === strpos( $route['callback'], 'IARF_Group_Contacts_Controller::' ), "{$route['path']} is served by the contacts controller" );
    check( (bool) preg_match( '/^IARF_Group_Contacts_Controller::can_(view|edit|manage|administer|acknowledge|steward)$/', $route['permission_callback'] ), "{$route['path']} has one of the six contacts permission callbacks" );
}

// Run the reviewed generator over exactly these routes.
$export_file = tempnam( sys_get_temp_dir(), 'contacts-routes-' );
file_put_contents( $export_file, contacts_route_document( $export ) );
$output = [];
$status = 1;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $export_file ) . ' 2>&1', $output, $status );
unlink( $export_file );
check_same( 0, $status, 'the generator accepts every contacts route: ' . implode( ' ', array_slice( $output, 0, 3 ) ) );
$generated = json_decode( implode( "\n", $output ), true );
$generated_routes = is_array( $generated ) ? (array) ( $generated['routes'] ?? [] ) : [];
check_same( count( $export ), count( $generated_routes ), 'the generator classifies each of them' );

$inventory = json_decode( (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );
check_same( count( $inventory['routes'] ), $inventory['route_count'], 'the inventory counts its routes' );
$reviewed = [];
foreach ( $inventory['routes'] as $entry ) {
    if ( 'group-contacts-feature' === ( $entry['classification_rule'] ?? '' ) || false !== strpos( (string) $entry['callback'], 'IARF_Group_Contacts_Controller::' ) ) {
        $reviewed[ $entry['id'] ] = $entry;
    }
}
check_same( count( $generated_routes ), count( $reviewed ), 'the inventory holds the contacts routes and no stale one' );

foreach ( $generated_routes as $entry ) {
    $label = implode( ',', $entry['methods'] ) . ' ' . $entry['path'];
    check_same( 'group-contacts-feature', $entry['classification_rule'], "{$label} is classified by the contacts rule" );
    check_same( [ 'type' => 'group', 'resolver' => 'group:id', 'scope' => 'group_feature' ], $entry['resource'], "{$label} resolves the group as a group feature" );
    check_same( 'resource', $entry['permission_model'], "{$label} is gated by its own permission callback" );
    check_same( 'no-store', $entry['cache_policy'], "{$label} is never cached" );
    check_same( false, $entry['public_mutation'], "{$label} is no public mutation" );
    check( in_array( $entry['action'], [ 'list', 'view', 'create', 'edit', 'delete', 'manage' ], true ), "{$label} has an explicit action" );
    check( isset( $reviewed[ $entry['id'] ] ) && $reviewed[ $entry['id'] ] == $entry, "{$label} is in the reviewed inventory as generated (regenerate with --export and ops/build-route-policy-inventory.php)" );
}

// A contacts route that is not in the reviewed table stops the generator.
$stray = $export[0];
$stray['callback'] = 'IARF_Group_Contacts_Controller::export_everything';
$stray_file = tempnam( sys_get_temp_dir(), 'contacts-routes-' );
file_put_contents( $stray_file, json_encode( [ 'routes' => [ $stray ] ] ) );
$stray_output = [];
$stray_status = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $stray_file ) . ' 2>&1', $stray_output, $stray_status );
unlink( $stray_file );
check( 0 !== $stray_status && false !== strpos( implode( ' ', $stray_output ), 'Unreviewed group contacts route' ), 'an unreviewed contacts route stops the generator' );

// Admin > Contacts: twenty routes for site administrators, by their own exact rule.
check_same( 20, count( $admin_export ), 'the admin controller registers the site settings, the sources, the official group routes, the requests and shares, the source records and the history' );
[ $admin_status, $admin_generated, $admin_output ] = contacts_route_generate( $root, $admin_export );
check_same( 0, $admin_status, 'the generator accepts the admin contacts routes: ' . $admin_output );
$group_path = '/iarf/v1/admin/contacts/groups/(?P<group_id>\\d+)';
$record_path = '/iarf/v1/admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/records/(?P<type>[a-z_]{1,40})/(?P<external_id>[A-Za-z0-9_-]{1,64})';
// Method and path to action, idempotency and permission callback.
$expected_admin = [
    'GET /iarf/v1/admin/contacts/settings' => [ 'list', 'safe', 'can_administer' ],
    'PATCH /iarf/v1/admin/contacts/settings' => [ 'manage', 'required-concurrency-token', 'can_administer' ],
    'GET /iarf/v1/admin/contacts/providers' => [ 'list', 'safe', 'can_read_official' ],
    'POST /iarf/v1/admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/search' => [ 'list', 'safe-read-post', 'can_read_official' ],
    "GET {$group_path}/official" => [ 'view', 'safe', 'can_read_official' ],
    "PUT {$group_path}/official" => [ 'manage', 'required-concurrency-token', 'can_change_official' ],
    "DELETE {$group_path}/official" => [ 'manage', 'required-concurrency-token', 'can_change_official' ],
    "POST {$group_path}/sharing" => [ 'manage', 'not-declared', 'can_change_official' ],
    "DELETE {$group_path}/sharing/(?P<sharing_id>\\d+)" => [ 'manage', 'idempotent-delete', 'can_change_official' ],
    "POST {$group_path}/sharing/(?P<sharing_id>\\d+)/decision" => [ 'manage', 'not-declared', 'can_change_official' ],
    "POST {$group_path}/records/(?P<contact_id>\\d+)/link" => [ 'manage', 'not-declared', 'can_change_official' ],
    "POST {$group_path}/records/(?P<contact_id>\\d+)/propose" => [ 'manage', 'not-declared', 'can_change_official' ],
    'GET /iarf/v1/admin/contacts/requests' => [ 'view', 'safe', 'can_read_official' ],
    "POST {$group_path}/reconcile" => [ 'manage', 'not-declared', 'can_read_official' ],
    'GET /iarf/v1/admin/contacts/shared' => [ 'view', 'safe', 'can_read_official' ],
    "POST {$group_path}/sharing/(?P<sharing_id>\\d+)/keep" => [ 'manage', 'not-declared', 'can_change_official' ],
    "GET {$record_path}" => [ 'view', 'safe', 'can_read_official' ],
    "PATCH {$record_path}" => [ 'manage', 'required-concurrency-token', 'can_change_official' ],
    'GET /iarf/v1/admin/contacts/history' => [ 'view', 'safe', 'can_read_official' ],
    'POST /iarf/v1/admin/contacts/history/(?P<history_id>\\d+)/undo' => [ 'manage', 'not-declared', 'can_change_official' ],
];
$reviewed_admin = [];
foreach ( $inventory['routes'] as $entry ) {
    if ( 'group-contacts-admin' === ( $entry['classification_rule'] ?? '' ) || false !== strpos( (string) $entry['callback'], 'IARF_Group_Contacts_Admin_Controller::' ) ) {
        $reviewed_admin[ $entry['id'] ] = $entry;
    }
}
check_same( 20, count( $reviewed_admin ), 'the inventory holds the twenty admin contacts routes and no stale one' );
check_same( count( $expected_admin ), count( $admin_generated ), 'the generator classifies each of them' );
foreach ( $admin_generated as $entry ) {
    $method = $entry['methods'][0] ?? '';
    $label = "{$method} {$entry['path']}";
    $expected = $expected_admin[ $label ] ?? [ '', '', '' ];
    check_same( 'group-contacts-admin', $entry['classification_rule'], "{$label} is classified by the admin contacts rule" );
    check_same( 'manage_options', $entry['required_capability'], "{$label} requires manage_options" );
    check_same( 'capability', $entry['permission_model'], "{$label} is gated by capability" );
    check_same( 'settings_collection', $entry['resource']['type'] ?? '', "{$label} is a settings resource, not a CRM one" );
    check_same( 'IARF_Group_Contacts_Admin_Controller::' . $expected[2], $entry['permission_callback'], "{$label} has its reviewed permission callback" );
    check_same( [ $expected[0], $expected[1] ], [ $entry['action'], $entry['idempotency'] ], "{$label} has its reviewed action and idempotency" );
    check_same( str_starts_with( $expected[1], 'safe' ) ? 'administrator-read' : 'administrator-write', $entry['rate_policy'], "{$label} has the rate policy of a read or a write" );
    check( isset( $reviewed_admin[ $entry['id'] ] ) && $reviewed_admin[ $entry['id'] ] == $entry, "{$label} is in the reviewed inventory as generated" );
}
$stray_admin = $admin_export[0];
$stray_admin['callback'] = 'IARF_Group_Contacts_Admin_Controller::export_everything';
[ $stray_admin_status, , $stray_admin_output ] = contacts_route_generate( $root, [ $stray_admin ] );
check( 0 !== $stray_admin_status && false !== strpos( $stray_admin_output, 'Unreviewed group contacts admin route' ), 'an unreviewed admin contacts route stops the generator' );
$wrong_gate = array_values( array_filter( $admin_export, static fn( $route ) => 'IARF_Group_Contacts_Admin_Controller::designate' === $route['callback'] ) )[0];
$wrong_gate['permission_callback'] = 'IARF_Group_Contacts_Admin_Controller::can_read_official';
[ $wrong_gate_status, , $wrong_gate_output ] = contacts_route_generate( $root, [ $wrong_gate ] );
check( 0 !== $wrong_gate_status && false !== strpos( $wrong_gate_output, 'Unreviewed group contacts admin route' ), 'a listed admin route under another permission callback stops the generator' );

finish( 'group_contacts_route_inventory_test' );
