<?php
if ( ! function_exists( 'iarf_network_short_name' ) ) { function iarf_network_short_name(): string { return 'IARF'; } }
/**
 * The contacts REST controller: the registered surface, the outer gate, and
 * each route's hand-off to a service. Everything runs against the real tables,
 * the real policy and the real services.
 */
require_once __DIR__ . '/fixtures/group_contacts_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';
$contacts_inc = __DIR__ . '/../wp-content/plugins/iarf-network/inc/contacts';
foreach ( [ 'records-service', 'entries-service', 'labels-service', 'settings-service', 'changes-service' ] as $contacts_file ) {
    require_once $contacts_inc . '/class-group-contacts-' . $contacts_file . '.php';
}
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-group-contacts-controller.php';

const G = 5;
const H = 6;
const OFF_GROUP = 7;
const ADMIN = 1;
const MOD = 2;
const MEMBER = 3;
const NAMED = 4;
const MANAGER = 5;
const STRANGER = 8;
const SITEADMIN = 9;
const INVITED = 10;
const BANNED = 11;

// --- Helpers -------------------------------------------------------------

/** Every registered handler, one row per method. @return array<int,array<string,string>> */
function all_routes(): array {
    $routes = [];
    foreach ( $GLOBALS['fixture_routes'] as $registered ) {
        $handlers = isset( $registered['args']['callback'] ) ? [ $registered['args'] ] : $registered['args'];
        foreach ( $handlers as $handler ) {
            $routes[] = [
                'route' => (string) $registered['route'],
                'method' => (string) $handler['methods'],
                'callback' => (string) $handler['callback'][1],
                'permission' => (string) $handler['permission_callback'][1],
            ];
        }
    }
    return $routes;
}

/** A concrete path for a registered template. */
function concrete_path( string $route, int $group_id, array $ids = [] ): string {
    $ids += [ 'contact_id' => 100, 'entry_id' => 200, 'link_id' => 300, 'label_id' => 400, 'sharing_id' => 500 ];
    $path = str_replace( '(?P<id>\d+)', (string) $group_id, $route );
    foreach ( $ids as $name => $value ) {
        $path = str_replace( '(?P<' . $name . '>\d+)', (string) $value, $path );
    }
    return $path;
}

/** The registered handler and its path captures for one concrete request. */
function find_route( string $method, string $path ): ?array {
    foreach ( $GLOBALS['fixture_routes'] as $registered ) {
        $handlers = isset( $registered['args']['callback'] ) ? [ $registered['args'] ] : $registered['args'];
        foreach ( $handlers as $handler ) {
            if ( strtoupper( (string) $handler['methods'] ) !== strtoupper( $method ) ) continue;
            if ( preg_match( '#^' . $registered['route'] . '$#', $path, $matches ) ) {
                return [ $registered, $handler, $matches ];
            }
        }
    }
    return null;
}

/**
 * Run one request the way REST does: permission callback first, then the
 * callback only when it returned true. A fresh controller per request keeps
 * the per-request policy cache honest.
 */
function dispatch( string $method, string $path, array $body = [], array $query = [] ) {
    $found = find_route( $method, $path );
    if ( null === $found ) throw new RuntimeException( "No route for {$method} {$path}" );
    [ $registered, $handler, $matches ] = $found;

    $request = new WP_REST_Request( $method, $registered['route'] );
    $segments = [];
    foreach ( $matches as $name => $value ) {
        if ( is_string( $name ) ) $segments[ $name ] = (int) $value;
    }
    $request->set_url_params( $segments );
    foreach ( $query as $name => $value ) $request->set_param( $name, $value );
    if ( $body ) $request->set_json( $body );

    $controller = new IARF_Group_Contacts_Controller();
    $permission = $controller->{$handler['permission_callback'][1]}( $request );
    if ( true !== $permission ) return $permission;
    return $controller->{$handler['callback'][1]}( $request );
}

function as_user( int $user_id, string $origin = 'app' ): void {
    wp_set_current_user( $user_id );
    IARF_Group_Contacts_Request_Origin::override( $origin );
}

function result_status( $result ): int {
    return $result instanceof WP_REST_Response ? $result->get_status() : 0;
}

function result_data( $result ) {
    return $result instanceof WP_REST_Response ? $result->get_data() : null;
}

/** A row count for every contacts table and the idempotency ledger. */
function table_counts(): array {
    $counts = [];
    foreach ( IARF_Group_Contacts_Schema::tables() as $name => $table ) {
        $counts[ $name ] = $GLOBALS['wpdb']->count( $table );
    }
    $counts['idempotency'] = $GLOBALS['wpdb']->count( IARF_Request_Idempotency_Store::table() );
    return $counts;
}

function change_count( string $action ): int {
    return $GLOBALS['wpdb']->count( IARF_Group_Contacts_Schema::table( 'changes' ), "action = '" . $action . "'" );
}

/** Row counts that must not move when a request saves nothing; the log is checked separately. */
function stored_counts(): array {
    $counts = table_counts();
    unset( $counts['changes'] );
    return $counts;
}

function record_row( int $contact_id ): array {
    return (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'contacts' ) . ' WHERE id = ' . $contact_id, ARRAY_A );
}

function entry_rows( int $contact_id ): array {
    return (array) $GLOBALS['wpdb']->get_results( 'SELECT * FROM ' . IARF_Group_Contacts_Schema::table( 'entries' ) . ' WHERE contact_id = ' . $contact_id, ARRAY_A );
}

/** A request body that would do real damage if a denied route ever ran. */
function probe_body( string $callback ): array {
    switch ( $callback ) {
        case 'create_contact':
            return [ 'display_name' => 'Probe person', 'idempotency_key' => 'probe-create-contact-0001' ];
        case 'search_contacts':
            return [ 'search' => 'Probe' ];
        case 'find_matches':
            return [ 'name' => 'Probe' ];
        case 'update_settings':
            return [ 'expected_revision' => 1, 'guidance' => 'Probe' ];
        case 'update_contact':
            return [ 'expected_revision' => 1, 'display_name' => 'Probe person' ];
        case 'create_entry':
            return [ 'summary' => 'Probe', 'idempotency_key' => 'probe-create-entry-00001' ];
        case 'create_link':
            return [ 'target_type' => 'url', 'target_ref' => 'https://example.invalid/probe' ];
        case 'update_entry':
            return [ 'expected_revision' => 1, 'summary' => 'Probe' ];
        case 'create_label':
            return [ 'label' => 'Probe label' ];
        case 'update_label':
            return [ 'expected_revision' => 1, 'label' => 'Probe label' ];
        case 'acknowledge_statement':
            return [ 'version' => 1 ];
        default:
            return [];
    }
}

function probe_query( string $callback ): array {
    return in_array( $callback, [ 'delete_contact', 'delete_entry', 'delete_label' ], true )
        ? [ 'expected_revision' => 1 ]
        : [];
}

// --- The world -----------------------------------------------------------

contacts_world();
contacts_group( G );
contacts_group( H );
contacts_group( OFF_GROUP, [ 'enabled' => false ] );
contacts_member( G, ADMIN, 'admin' );
contacts_member( G, MOD, 'mod' );
contacts_member( G, MEMBER );
contacts_member( G, NAMED );
contacts_member( G, MANAGER );
contacts_member( G, INVITED, 'invited' );
contacts_member( G, BANNED, 'banned' );
contacts_member( OFF_GROUP, MEMBER );
contacts_member( H, MOD, 'mod' );
contacts_user( STRANGER, 'Stranger' );
contacts_user( SITEADMIN, 'Site admin', [ 'manage_options' ] );
contacts_configure( G, [ 'guidance' => 'Say who you are first.' ], [
    'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );

( new IARF_Group_Contacts_Controller() )->register_routes();

// --- 1. The registered surface -------------------------------------------

$expected_routes = [
    [ 'GET', '/groups/(?P<id>\d+)/contacts', 'list_contacts', 'can_view' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts', 'create_contact', 'can_edit' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/search', 'search_contacts', 'can_view' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/matches', 'find_matches', 'can_edit' ],
    [ 'GET', '/groups/(?P<id>\d+)/contacts/settings', 'get_settings', 'can_administer' ],
    [ 'PATCH', '/groups/(?P<id>\d+)/contacts/settings', 'update_settings', 'can_administer' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/acknowledgement', 'acknowledge_statement', 'can_acknowledge' ],
    [ 'GET', '/groups/(?P<id>\d+)/contacts/access', 'get_access', 'can_administer' ],
    [ 'GET', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)', 'get_contact', 'can_view' ],
    [ 'PATCH', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)', 'update_contact', 'can_edit' ],
    [ 'DELETE', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)', 'delete_contact', 'can_edit' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)/restore', 'restore_contact', 'can_manage' ],
    [ 'GET', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)/entries', 'list_entries', 'can_view' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)/entries', 'create_entry', 'can_edit' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)/links', 'create_link', 'can_edit' ],
    [ 'PATCH', '/groups/(?P<id>\d+)/contact-entries/(?P<entry_id>\d+)', 'update_entry', 'can_edit' ],
    [ 'DELETE', '/groups/(?P<id>\d+)/contact-entries/(?P<entry_id>\d+)', 'delete_entry', 'can_edit' ],
    [ 'POST', '/groups/(?P<id>\d+)/contact-entries/(?P<entry_id>\d+)/restore', 'restore_entry', 'can_edit' ],
    [ 'DELETE', '/groups/(?P<id>\d+)/contact-links/(?P<link_id>\d+)', 'delete_link', 'can_edit' ],
    [ 'GET', '/groups/(?P<id>\d+)/contact-labels', 'list_labels', 'can_view' ],
    [ 'POST', '/groups/(?P<id>\d+)/contact-labels', 'create_label', 'can_edit' ],
    [ 'PATCH', '/groups/(?P<id>\d+)/contact-labels/(?P<label_id>\d+)', 'update_label', 'can_manage' ],
    [ 'DELETE', '/groups/(?P<id>\d+)/contact-labels/(?P<label_id>\d+)', 'delete_label', 'can_manage' ],
    [ 'GET', '/groups/(?P<id>\d+)/contact-changes', 'list_changes', 'can_manage' ],
    [ 'GET', '/groups/(?P<id>\d+)/contacts/official', 'get_official_for_steward', 'can_steward' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/official/search', 'search_official', 'can_steward' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/official/sharing', 'add_official_sharing', 'can_steward' ],
    [ 'DELETE', '/groups/(?P<id>\d+)/contacts/official/sharing/(?P<sharing_id>\d+)', 'remove_official_sharing', 'can_steward' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)/official/link', 'link_official', 'can_steward' ],
    [ 'POST', '/groups/(?P<id>\d+)/contacts/(?P<contact_id>\d+)/official/propose', 'propose_official', 'can_steward' ],
];

$actual_routes = [];
foreach ( all_routes() as $route ) {
    check( 1 === count( explode( ',', $route['method'] ) ), "{$route['method']} {$route['route']} is registered with a single method" );
    $actual_routes[] = [ $route['method'], $route['route'], $route['callback'], $route['permission'] ];
}
check_same( 30, count( $actual_routes ), 'the controller registers exactly 30 routes' );
sort( $expected_routes );
sort( $actual_routes );
check_same( $expected_routes, $actual_routes, 'every route, method, callback and permission callback matches the table' );

// --- 2. The outer gate ---------------------------------------------------

$denied = [
    'signed out' => [ 0, G, 'app' ],
    'a non-member' => [ STRANGER, G, 'app' ],
    'an invited person' => [ INVITED, G, 'app' ],
    'a banned person' => [ BANNED, G, 'app' ],
    'a site administrator who is not a member' => [ SITEADMIN, G, 'app' ],
    'a member of a group with the feature off' => [ MEMBER, OFF_GROUP, 'app' ],
];

foreach ( $denied as $label => $actor ) {
    as_user( $actor[0], $actor[2] );
    $before = table_counts();
    foreach ( all_routes() as $route ) {
        $path = concrete_path( $route['route'], $actor[1] );
        $result = dispatch( $route['method'], $path, probe_body( $route['callback'] ), probe_query( $route['callback'] ) );
        check_error( $result, 'contacts_not_found', "{$label} gets not found from {$route['method']} {$route['route']}" );
    }
    check_same( $before, table_counts(), "{$label} writes nothing through any route" );
}

// The site switch is the other half of the gate.
update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '0' );
as_user( ADMIN );
$before = table_counts();
foreach ( all_routes() as $route ) {
    $result = dispatch( $route['method'], concrete_path( $route['route'], G ), probe_body( $route['callback'] ), probe_query( $route['callback'] ) );
    check_error( $result, 'contacts_not_found', "the site switch being off hides {$route['method']} {$route['route']}" );
}
check_same( $before, table_counts(), 'the site switch being off writes nothing' );
update_option( IARF_Group_Contacts_Settings::SITE_OPTION, '1' );

// So does a schema not yet at this version (review, 5 December): nothing is
// read through columns that may be missing.
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, '1' );
$before = table_counts();
foreach ( all_routes() as $route ) {
    $result = dispatch( $route['method'], concrete_path( $route['route'], G ), probe_body( $route['callback'] ), probe_query( $route['callback'] ) );
    check_error( $result, 'contacts_not_found', "review: an incomplete schema hides {$route['method']} {$route['route']}" );
}
check_same( $before, table_counts(), 'review: an incomplete schema writes nothing' );
update_option( IARF_Group_Contacts_Schema::VERSION_OPTION, IARF_Group_Contacts_Schema::DB_VERSION );

// --- 3. Who may do what --------------------------------------------------

as_user( MOD );
$created = dispatch( 'POST', '/groups/' . G . '/contacts', [
    'display_name' => 'Ada Lovelace',
    'emails' => [ [ 'email' => 'ada@example.org', 'is_primary' => true ] ],
    'idempotency_key' => 'role-create-ada-000001',
] );
check_same( 201, result_status( $created ), 'a moderator can add a record' );
$ada = (int) ( result_data( $created )['id'] ?? 0 );
check( $ada > 0, 'the created record has an id' );
check_same( true, result_data( $created )['visible'], 'the moderator can see the record they added' );

as_user( MEMBER );
$reads = [
    '/groups/' . G . '/contacts',
    '/groups/' . G . '/contacts/' . $ada,
    '/groups/' . G . '/contacts/' . $ada . '/entries',
    '/groups/' . G . '/contact-labels',
];
foreach ( $reads as $path ) {
    $result = dispatch( 'GET', $path );
    check_same( 200, result_status( $result ), "a member who may view reads {$path}" );
}
$writes = [
    [ 'POST', '/groups/' . G . '/contacts', [ 'display_name' => 'Nope', 'idempotency_key' => 'member-create-nope-001' ] ],
    [ 'POST', '/groups/' . G . '/contacts/matches', [ 'name' => 'Ada' ] ],
    [ 'PATCH', '/groups/' . G . '/contacts/' . $ada, [ 'expected_revision' => 1, 'display_name' => 'Nope' ] ],
    [ 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', [ 'summary' => 'Nope', 'idempotency_key' => 'member-entry-nope-0001' ] ],
    [ 'POST', '/groups/' . G . '/contacts/' . $ada . '/links', [ 'target_type' => 'url', 'target_ref' => 'https://example.invalid/x' ] ],
    [ 'PATCH', '/groups/' . G . '/contact-entries/200', [ 'expected_revision' => 1, 'summary' => 'Nope' ] ],
    [ 'DELETE', '/groups/' . G . '/contact-entries/200', [], [ 'expected_revision' => 1 ] ],
    [ 'DELETE', '/groups/' . G . '/contact-links/300', [], [] ],
    [ 'POST', '/groups/' . G . '/contact-labels', [ 'label' => 'Nope' ] ],
    [ 'POST', '/groups/' . G . '/contacts/' . $ada . '/restore', [], [] ],
];
foreach ( $writes as $write ) {
    $result = dispatch( $write[0], $write[1], $write[2] ?? [], $write[3] ?? [] );
    check_error( $result, 'contacts_forbidden', "a member who may not edit is refused {$write[0]} {$write[1]}" );
}
$result = dispatch( 'DELETE', '/groups/' . G . '/contacts/' . $ada, [], [ 'expected_revision' => 1 ] );
check_error( $result, 'contacts_forbidden', 'a member who may not edit cannot delete a record' );
$result = dispatch( 'GET', '/groups/' . G . '/contacts/settings' );
check_error( $result, 'contacts_forbidden', 'a member does not reach the settings' );
$result = dispatch( 'GET', '/groups/' . G . '/contact-changes' );
check_error( $result, 'contacts_forbidden', 'a member does not reach the change log' );

as_user( MOD );
$entry = dispatch( 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', [
    'summary' => 'Met at the Geneva forum.',
    'kind' => 'meeting',
    'idempotency_key' => 'role-create-entry-0001',
] );
check_same( 201, result_status( $entry ), 'a moderator can add a history entry' );
$entry_id = (int) ( result_data( $entry )['id'] ?? 0 );
$entry_revision = (int) ( result_data( $entry )['revision'] ?? 0 );
$updated = dispatch( 'PATCH', '/groups/' . G . '/contact-entries/' . $entry_id, [
    'expected_revision' => $entry_revision,
    'summary' => 'Met at the Geneva forum, 3 March.',
] );
check_same( 200, result_status( $updated ), 'a moderator can correct their own entry' );
check_same( 'Met at the Geneva forum, 3 March.', result_data( $updated )['summary'], 'the correction is saved' );

$label = dispatch( 'POST', '/groups/' . G . '/contact-labels', [ 'label' => 'Press' ] );
check_same( 201, result_status( $label ), 'a moderator can create a plain label' );
$label_id = (int) ( result_data( $label )['id'] ?? 0 );

$result = dispatch( 'GET', '/groups/' . G . '/contacts/settings' );
check_error( $result, 'contacts_forbidden', 'a moderator does not reach the settings' );
$result = dispatch( 'GET', '/groups/' . G . '/contact-changes' );
check_error( $result, 'contacts_forbidden', 'a moderator does not reach the change log' );

as_user( MANAGER );
$result = dispatch( 'GET', '/groups/' . G . '/contact-changes' );
check_same( 200, result_status( $result ), 'a manager reaches the change log' );
$result = dispatch( 'GET', '/groups/' . G . '/contacts/settings' );
check_error( $result, 'contacts_forbidden', 'a manager who is not a group admin does not reach the settings' );

as_user( ADMIN );
$result = dispatch( 'GET', '/groups/' . G . '/contacts/settings' );
check_same( 200, result_status( $result ), 'a group admin reaches the settings' );
$result = dispatch( 'PATCH', '/groups/' . G . '/contact-labels/' . $label_id, [
    'expected_revision' => 1,
    'default_person' => true,
] );
check_same( 200, result_status( $result ), 'a group admin may give a label a rule' );

$trashed = dispatch( 'POST', '/groups/' . G . '/contacts', [
    'display_name' => 'Temporary person',
    'idempotency_key' => 'role-create-temporary-01',
] );
$temporary = (int) ( result_data( $trashed )['id'] ?? 0 );
as_user( MOD );
$deleted = dispatch( 'DELETE', '/groups/' . G . '/contacts/' . $temporary, [], [ 'expected_revision' => 1 ] );
check_same( 200, result_status( $deleted ), 'an editor can move a record to the trash' );
as_user( ADMIN );
$restored = dispatch( 'POST', '/groups/' . G . '/contacts/' . $temporary . '/restore' );
check_same( 200, result_status( $restored ), 'a group admin can restore from the trash' );
check_same( [], result_data( $restored )['links'] ?? null, 'a restored record comes back in the shape of a read, links included' );

as_user( ADMIN, 'agent' );
$result = dispatch( 'POST', '/groups/' . G . '/contacts/' . $temporary . '/restore' );
check_error( $result, 'contacts_forbidden', 'an agent acting for an admin cannot restore a record' );
$result = dispatch( 'PATCH', '/groups/' . G . '/contact-labels/' . $label_id, [ 'expected_revision' => 1, 'label' => 'Press desk' ] );
check_error( $result, 'contacts_forbidden', 'an agent acting for an admin cannot change a label rule' );
$result = dispatch( 'DELETE', '/groups/' . G . '/contact-labels/' . $label_id, [], [ 'expected_revision' => 1 ] );
check_error( $result, 'contacts_forbidden', 'an agent acting for an admin cannot delete a label' );
$result = dispatch( 'GET', '/groups/' . G . '/contact-changes' );
check_same( 200, result_status( $result ), 'an agent acting for an admin may read the change log' );

// Links, matches and the other successful writes the routes carry.
as_user( MOD );
$link = dispatch( 'POST', '/groups/' . G . '/contacts/' . $ada . '/links', [
    'target_type' => 'url',
    'target_ref' => 'https://example.org/ada',
    'label' => 'Home page',
] );
check_same( 201, result_status( $link ), 'an editor can attach a web address' );
$link_id = (int) ( result_data( $link )['id'] ?? 0 );
check_same( 'https://example.org/ada', result_data( $link )['url'], 'the new link is returned resolved' );

$opened = dispatch( 'GET', '/groups/' . G . '/contacts/' . $ada );
check_same( 1, count( result_data( $opened )['links'] ), 'a record comes back with its own links' );
check_same( $link_id, (int) result_data( $opened )['links'][0]['id'], 'the record carries the link that was added' );

$revision = (int) result_data( $opened )['revision'];
$changed = dispatch( 'PATCH', '/groups/' . G . '/contacts/' . $ada, [ 'expected_revision' => $revision, 'location' => 'London' ] );
check_same( 200, result_status( $changed ), 'an editor can change a record' );
check_same( 'London', result_data( $changed )['location'], 'the change is saved' );
check_same( 1, count( result_data( $changed )['links'] ), 'a changed record comes back with its links too' );

$matches = dispatch( 'POST', '/groups/' . G . '/contacts/matches', [ 'name' => 'Ada Lovelace' ] );
check_same( 200, result_status( $matches ), 'the duplicate check answers' );
check_same( $ada, (int) result_data( $matches )['matches'][0]['id'], 'the duplicate check finds the visible record' );
check_same( false, result_data( $matches )['unavailable'], 'a usable address is not reported as unavailable' );

$removed = dispatch( 'DELETE', '/groups/' . G . '/contact-links/' . $link_id );
check_same( 200, result_status( $removed ), 'an editor can remove a link' );
check_same( true, result_data( $removed )['deleted'], 'the link is reported deleted' );

$doomed_entry = dispatch( 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', [
    'summary' => 'To be removed.',
    'idempotency_key' => 'role-create-doomed-entry-1',
] );
$doomed_entry_id = (int) ( result_data( $doomed_entry )['id'] ?? 0 );
$doomed_revision = (int) ( result_data( $doomed_entry )['revision'] ?? 0 );
$entry_deleted = dispatch( 'DELETE', '/groups/' . G . '/contact-entries/' . $doomed_entry_id, [], [ 'expected_revision' => $doomed_revision ] );
check_same( 200, result_status( $entry_deleted ), 'an editor can delete an entry' );

as_user( ADMIN );
$throwaway = dispatch( 'POST', '/groups/' . G . '/contact-labels', [ 'label' => 'Throwaway' ] );
$throwaway_id = (int) ( result_data( $throwaway )['id'] ?? 0 );
$label_deleted = dispatch( 'DELETE', '/groups/' . G . '/contact-labels/' . $throwaway_id, [], [ 'expected_revision' => 1 ] );
check_same( 200, result_status( $label_deleted ), 'a group admin can delete a label' );

// --- 4. Free text never travels in a URL ---------------------------------

as_user( MOD );
dispatch( 'POST', '/groups/' . G . '/contacts', [ 'display_name' => 'Zebra Quill', 'idempotency_key' => 'search-create-zebra-0001' ] );
dispatch( 'POST', '/groups/' . G . '/contacts', [ 'display_name' => 'Quiet Badger', 'idempotency_key' => 'search-create-badger-001' ] );

as_user( MEMBER );
$all = dispatch( 'GET', '/groups/' . G . '/contacts' );
$with_search = dispatch( 'GET', '/groups/' . G . '/contacts', [], [ 'search' => 'Zebra' ] );
check_same( result_data( $all )['total'], result_data( $with_search )['total'], 'the list route ignores a search query parameter' );
$found = dispatch( 'POST', '/groups/' . G . '/contacts/search', [ 'search' => 'Zebra' ] );
check_same( 200, result_status( $found ), 'the search route answers' );
check_same( 1, result_data( $found )['total'], 'the search route uses the free text from the body' );
check_same( 'Zebra Quill', result_data( $found )['items'][0]['display_name'], 'the search finds the right record' );

// --- 5. Idempotent creates -----------------------------------------------

as_user( MOD );
$before = table_counts();
$no_key = dispatch( 'POST', '/groups/' . G . '/contacts', [ 'display_name' => 'No key person' ] );
check_error( $no_key, 'contacts_idempotency_required', 'a create without an idempotency key is refused' );
check_same( $before, table_counts(), 'a create without a key writes nothing' );

$key = 'idem-create-person-00001';
$body = [ 'display_name' => 'Idem Person', 'idempotency_key' => $key ];
$first = dispatch( 'POST', '/groups/' . G . '/contacts', $body );
check_same( 201, result_status( $first ), 'a create with a key succeeds' );
$idem_id = (int) ( result_data( $first )['id'] ?? 0 );
$after_first = table_counts();

$replay = dispatch( 'POST', '/groups/' . G . '/contacts', $body );
check_same( 200, result_status( $replay ), 'a retry answers 200' );
check_same( $idem_id, (int) ( result_data( $replay )['id'] ?? 0 ), 'a retry returns the same record' );
check_same( true, result_data( $replay )['replayed'], 'a retry says it was replayed' );
check_same( $after_first, table_counts(), 'a retry creates nothing' );

IARF_Group_Contacts_Suppression::suppress( G, 'blocked@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
$retry_key = 'idem-create-retry-000001';
$retry_body = [
    'display_name' => 'Retry Person',
    'emails' => [ [ 'email' => 'blocked@example.org' ] ],
    'idempotency_key' => $retry_key,
];
$refused = dispatch( 'POST', '/groups/' . G . '/contacts', $retry_body );
check_error( $refused, 'contacts_address_unavailable', 'a suppressed address is refused' );
$GLOBALS['wpdb']->delete( IARF_Group_Contacts_Schema::table( 'suppressions' ), [ 'group_id' => G ] );
$retried = dispatch( 'POST', '/groups/' . G . '/contacts', $retry_body );
check_same( 201, result_status( $retried ), 'a failed create can be retried with the same key' );
check_same( 'Retry Person', result_data( $retried )['record']['display_name'], 'the retry saves the record' );
check_same( [], result_data( $retried )['record']['links'] ?? null, 'a created record comes back in the shape of a read, links included' );

// --- 6. Quick add ---------------------------------------------------------

$before = table_counts();
$quick = dispatch( 'POST', '/groups/' . G . '/contacts', [
    'display_name' => 'Grace Hopper',
    'new_organisation' => [ 'display_name' => 'US Navy' ],
    'first_entry' => [ 'occurred_on' => '2026-11-20', 'kind' => 'meeting', 'summary' => 'Met at the conference.' ],
    'idempotency_key' => 'quick-add-grace-000001',
] );
check_same( 201, result_status( $quick ), 'a quick add succeeds' );
$grace = (int) ( result_data( $quick )['id'] ?? 0 );
$after = table_counts();
check_same( $before['contacts'] + 2, $after['contacts'], 'the quick add saves the person and the new organisation' );
check_same( $before['affiliations'] + 1, $after['affiliations'], 'the quick add affiliates the person to the organisation' );
check_same( $before['entries'] + 1, $after['entries'], 'the quick add saves the first entry' );
check_same( 1, count( entry_rows( $grace ) ), 'the first entry belongs to the new person' );
check( isset( result_data( $quick )['organisation_id'] ), 'the response names the new organisation the caller can see' );
$affiliation = (array) $GLOBALS['wpdb']->get_row(
    'SELECT person_id, organisation_id FROM ' . IARF_Group_Contacts_Schema::table( 'affiliations' ) . ' WHERE person_id = ' . $grace,
    ARRAY_A
);
check_same( $grace, (int) ( $affiliation['person_id'] ?? 0 ), 'the affiliation names the new person' );
check_same( (int) result_data( $quick )['organisation_id'], (int) ( $affiliation['organisation_id'] ?? 0 ), 'the affiliation names the new organisation' );

$before = table_counts();
$bad = dispatch( 'POST', '/groups/' . G . '/contacts', [
    'display_name' => 'No entry person',
    'first_entry' => [ 'summary' => '' ],
    'idempotency_key' => 'quick-add-bad-0000001',
] );
check_error( $bad, 'contacts_invalid', 'an empty first entry is refused' );
check_same( $before, table_counts(), 'a refused first entry rolls the whole record back' );

// --- 7. A refused address leaves one log row ------------------------------

IARF_Group_Contacts_Suppression::suppress( G, 'refused@example.org', IARF_Group_Contacts_Suppression::OBJECTED );
$before = stored_counts();
$before_refusals = change_count( 'address_refused' );
$refused = dispatch( 'POST', '/groups/' . G . '/contacts', [
    'display_name' => 'Refused Person',
    'emails' => [ [ 'email' => 'refused@example.org' ] ],
    'idempotency_key' => 'address-refused-create-01',
] );
check_error( $refused, 'contacts_address_unavailable', 'the refused address is refused' );
check_same( $before, stored_counts(), 'a refused address saves no record' );
check_same( $before_refusals + 1, change_count( 'address_refused' ), 'a refused address leaves exactly one change-log row' );
$refusal_rows = (array) $GLOBALS['wpdb']->get_results(
    'SELECT object_type, object_id, changed_fields FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . " WHERE action = 'address_refused'",
    ARRAY_A
);
foreach ( $refusal_rows as $row ) {
    check_same( 'contact', $row['object_type'], 'an address refusal names the contact object type' );
    check_same( '', (string) $row['changed_fields'], 'an address refusal carries no field names or values' );
}

// --- 8. "Delete and never record again" ----------------------------------

as_user( MOD );
$forget = dispatch( 'POST', '/groups/' . G . '/contacts', [
    'display_name' => 'Forget Me',
    'emails' => [ [ 'email' => 'forget.me@example.org' ] ],
    'idempotency_key' => 'purge-create-forget-0001',
] );
$forget_id = (int) ( result_data( $forget )['id'] ?? 0 );
as_user( ADMIN );
$suppressions_before = $GLOBALS['wpdb']->count( IARF_Group_Contacts_Schema::table( 'suppressions' ) );
$purged = dispatch( 'DELETE', '/groups/' . G . '/contacts/' . $forget_id, [
    'expected_revision' => 1,
    'never_record_again' => true,
] );
check_same( 200, result_status( $purged ), 'a manager can forget a record for good' );
check_same( true, result_data( $purged )['purged'], 'the answer says the record was purged' );
check_same( [], record_row( $forget_id ), 'the record is gone, not merely trashed' );
check_same( $suppressions_before + 1, $GLOBALS['wpdb']->count( IARF_Group_Contacts_Schema::table( 'suppressions' ) ), 'its address is kept out of the group from now on' );

// --- 9. A restricting default label ---------------------------------------

contacts_label( H, 'Unreviewed', [ 'view' => [], 'default_person' => true ] );
as_user( MOD );
$before = table_counts();
$held = dispatch( 'POST', '/groups/' . H . '/contacts', [
    'display_name' => 'Held Person',
    'first_entry' => [ 'summary' => 'Waiting for a manager to look.' ],
    'idempotency_key' => 'default-label-create-0001',
] );
check_same( 201, result_status( $held ), 'a quick add into a restricted group still succeeds' );
$held_data = result_data( $held );
check_same( false, $held_data['visible'], 'the creator cannot see a record a default label hides' );
check_same( null, $held_data['record'], 'no record is returned when the creator cannot see it' );
check( is_string( $held_data['notice'] ) && '' !== $held_data['notice'], 'a notice explains why the new record is not shown' );
check_same( $before['entries'] + 1, table_counts()['entries'], 'the first entry is saved even though the record is hidden' );
check_same( 1, count( entry_rows( (int) $held_data['id'] ) ), 'the entry belongs to the hidden record' );

// --- 10. A revision is required to change or delete -----------------------

as_user( MOD );
$refusals = [
    [ 'PATCH', '/groups/' . G . '/contacts/' . $ada, [ 'display_name' => 'No revision' ] ],
    [ 'DELETE', '/groups/' . G . '/contacts/' . $ada, [], [] ],
    [ 'PATCH', '/groups/' . G . '/contact-entries/' . $entry_id, [ 'summary' => 'No revision' ] ],
    [ 'DELETE', '/groups/' . G . '/contact-entries/' . $entry_id, [], [] ],
];
foreach ( $refusals as $refusal ) {
    $result = dispatch( $refusal[0], $refusal[1], $refusal[2] ?? [], $refusal[3] ?? [] );
    check_error( $result, 'contacts_invalid', "{$refusal[0]} {$refusal[1]} without a revision is refused" );
    check_same( 'expected_revision', $result->get_error_data()['field'], 'the refusal names expected_revision' );
}
as_user( ADMIN );
$result = dispatch( 'PATCH', '/groups/' . G . '/contact-labels/' . $label_id, [ 'label' => 'Press desk' ] );
check_error( $result, 'contacts_invalid', 'a label change without a revision is refused' );
$result = dispatch( 'DELETE', '/groups/' . G . '/contact-labels/' . $label_id, [], [] );
check_error( $result, 'contacts_invalid', 'a label delete without a revision is refused' );
$result = dispatch( 'PATCH', '/groups/' . G . '/contacts/settings', [ 'guidance' => 'No revision' ] );
check_error( $result, 'contacts_invalid', 'a settings change without a revision is refused' );

// --- 11. What a list carries beside its rows ------------------------------

as_user( MEMBER );
$list = dispatch( 'GET', '/groups/' . G . '/contacts' );
check_same( 200, result_status( $list ), 'the list answers' );
$data = result_data( $list );
foreach ( [ 'rights', 'guidance', 'stages', 'entry_kinds', 'options' ] as $key ) {
    check( array_key_exists( $key, $data ), "the list carries {$key}" );
}
check_same( true, $data['rights']['view'], 'the rights say this member may view' );
check_same( false, $data['rights']['edit'], 'the rights say this member may not edit' );
check_same( 'Say who you are first.', $data['guidance'], 'the list carries the group\'s guidance' );
check_same( 6, count( $data['stages'] ), 'the list carries every stage' );
check_same( [ 'id' => 'identified', 'label' => 'Identified' ], $data['stages'][0], 'the stages keep their order and shape' );
check_same( IARF_Group_Contacts_Settings::ENTRY_KINDS, $data['entry_kinds'], 'the list carries the entry kinds' );
check_same(
    [ 'restrict_by', 'entry_editing', 'include_inherited', 'suppression' ],
    array_keys( $data['options'] ),
    'the options carry exactly the four values the app needs'
);
check_same( 'editors', $data['options']['restrict_by'], 'the options carry who may add restrictions' );
check_same( 'authors', $data['options']['entry_editing'], 'the options carry who may edit entries' );
check_same( false, $data['options']['include_inherited'], 'the options carry the inherited switch' );
check_same( IARF_Group_Contacts_Suppression::available(), $data['options']['suppression'], 'the options carry whether suppression is available' );
check( is_bool( $data['options']['suppression'] ), 'suppression is a boolean' );

$search = dispatch( 'POST', '/groups/' . G . '/contacts/search', [ 'search' => 'Zebra' ] );
$search_data = result_data( $search );
foreach ( [ 'rights', 'guidance', 'stages', 'entry_kinds', 'options' ] as $key ) {
    check( array_key_exists( $key, $search_data ), "the search response carries {$key}" );
}

as_user( ADMIN );
$settings = dispatch( 'GET', '/groups/' . G . '/contacts/settings' );
check_same( 200, result_status( $settings ), 'a group admin reads the settings' );
$settings_revision = (int) result_data( $settings )['revision'];
$saved = dispatch( 'PATCH', '/groups/' . G . '/contacts/settings', [
    'expected_revision' => $settings_revision,
    'guidance' => 'Knock first.',
] );
check_same( 200, result_status( $saved ), 'a group admin saves the settings' );
check_same( 'Knock first.', result_data( $saved )['guidance'], 'the saved guidance comes back' );

// --- 12. Agents and other API clients ------------------------------------

contacts_configure( G, [ 'api_access' => 'off' ] );
as_user( ADMIN, 'agent' );
$before = table_counts();
foreach ( all_routes() as $route ) {
    $result = dispatch( $route['method'], concrete_path( $route['route'], G ), probe_body( $route['callback'] ), probe_query( $route['callback'] ) );
    check_error( $result, 'contacts_not_found', "an agent in a group closed to agents gets not found from {$route['method']} {$route['route']}" );
}
check_same( $before, table_counts(), 'a closed group writes nothing for an agent' );

contacts_configure( G, [ 'api_access' => 'read' ] );
as_user( ADMIN, 'agent' );
$agent_reads = [
    '/groups/' . G . '/contacts',
    '/groups/' . G . '/contacts/' . $ada,
    '/groups/' . G . '/contacts/' . $ada . '/entries',
    '/groups/' . G . '/contact-labels',
    '/groups/' . G . '/contact-changes',
    '/groups/' . G . '/contacts/settings',
];
foreach ( $agent_reads as $path ) {
    $result = dispatch( 'GET', $path );
    check_same( 200, result_status( $result ), "an agent with read access reads {$path}" );
}
$agent_writes = [
    [ 'POST', '/groups/' . G . '/contacts', [ 'display_name' => 'Agent person', 'idempotency_key' => 'agent-create-nope-0001' ] ],
    [ 'PATCH', '/groups/' . G . '/contacts/' . $ada, [ 'expected_revision' => 1, 'display_name' => 'Agent' ] ],
    [ 'DELETE', '/groups/' . G . '/contacts/' . $ada, [], [ 'expected_revision' => 1 ] ],
    [ 'POST', '/groups/' . G . '/contacts/' . $ada . '/restore', [], [] ],
    [ 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', [ 'summary' => 'Agent', 'idempotency_key' => 'agent-entry-nope-00001' ] ],
    [ 'POST', '/groups/' . G . '/contacts/' . $ada . '/links', [ 'target_type' => 'url', 'target_ref' => 'https://example.invalid/x' ] ],
    [ 'PATCH', '/groups/' . G . '/contact-entries/' . $entry_id, [ 'expected_revision' => 1, 'summary' => 'Agent' ] ],
    [ 'DELETE', '/groups/' . G . '/contact-entries/' . $entry_id, [], [ 'expected_revision' => 1 ] ],
    [ 'DELETE', '/groups/' . G . '/contact-links/300', [], [] ],
    [ 'POST', '/groups/' . G . '/contact-labels', [ 'label' => 'Agent label' ] ],
    [ 'PATCH', '/groups/' . G . '/contact-labels/' . $label_id, [ 'expected_revision' => 1, 'label' => 'Agent label' ] ],
    [ 'DELETE', '/groups/' . G . '/contact-labels/' . $label_id, [], [ 'expected_revision' => 1 ] ],
    [ 'PATCH', '/groups/' . G . '/contacts/settings', [ 'expected_revision' => 1, 'restrict_by' => 'managers' ] ],
];
foreach ( $agent_writes as $write ) {
    $result = dispatch( $write[0], $write[1], $write[2] ?? [], $write[3] ?? [] );
    check_error( $result, 'contacts_forbidden', "an agent with read access is refused {$write[0]} {$write[1]}" );
}
check_error(
    dispatch( 'PATCH', '/groups/' . G . '/contacts/settings', [ 'expected_revision' => 1, 'guidance' => 'Agent' ] ),
    'contacts_setting_app_only',
    'an agent with read access hears that the guidance stays with the app'
);
contacts_configure( G, [ 'api_access' => 'read_write' ] );

// --- 13. An entry create is idempotent too --------------------------------

as_user( MOD );
$entry_key = 'idem-create-entry-000001';
$entry_body = [ 'summary' => 'One conversation only.', 'idempotency_key' => $entry_key ];
$first = dispatch( 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', $entry_body );
check_same( 201, result_status( $first ), 'an entry create with a key succeeds' );
$first_id = (int) ( result_data( $first )['id'] ?? 0 );
$before = table_counts();
$replay = dispatch( 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', $entry_body );
check_same( 200, result_status( $replay ), 'an entry retry answers 200' );
check_same( $first_id, (int) ( result_data( $replay )['id'] ?? 0 ), 'an entry retry returns the same entry' );
check_same( true, result_data( $replay )['replayed'], 'an entry retry says it was replayed' );
check_same( $before, table_counts(), 'an entry retry creates nothing' );

$no_key = dispatch( 'POST', '/groups/' . G . '/contacts/' . $ada . '/entries', [ 'summary' => 'No key' ] );
check_error( $no_key, 'contacts_idempotency_required', 'an entry create without a key is refused' );

// --- 14. A group's first settings save, and what the schemas admit --------

// A group that has never saved its settings is at revision 0, and that first
// save has to go through.
const FRESH = 12;
contacts_group( FRESH );
contacts_member( FRESH, ADMIN, 'admin' );
as_user( ADMIN );
$fresh = dispatch( 'GET', '/groups/' . FRESH . '/contacts/settings' );
check_same( 0, (int) result_data( $fresh )['revision'], 'a group that never saved its settings is at revision 0' );
$first_save = dispatch( 'PATCH', '/groups/' . FRESH . '/contacts/settings', [ 'expected_revision' => 0, 'guidance' => 'Knock first.' ] );
check_same( 200, result_status( $first_save ), 'the first settings save goes through at revision 0' );
check_same( 1, (int) result_data( $first_save )['revision'], 'the first settings save makes revision 1' );
$stale = dispatch( 'PATCH', '/groups/' . FRESH . '/contacts/settings', [ 'expected_revision' => 0, 'guidance' => 'Second first save.' ] );
check_error( $stale, 'contacts_conflict', 'a second first save is a conflict' );
$negative = dispatch( 'PATCH', '/groups/' . FRESH . '/contacts/settings', [ 'expected_revision' => -1, 'guidance' => 'Nonsense.' ] );
check_error( $negative, 'contacts_invalid', 'a negative settings revision is refused' );
as_user( MOD );
$zero = dispatch( 'PATCH', '/groups/' . G . '/contacts/' . $ada, [ 'expected_revision' => 0, 'notes' => 'Zero.' ] );
check_error( $zero, 'contacts_invalid', 'a record has no revision 0' );

// WordPress checks each value against its declared type before the callback
// runs (this fixture does not), so a value a service accepts must be admitted
// by the schema: null clears these, and a meeting id may arrive as a number.
function registered_args( string $callback ): array {
    foreach ( $GLOBALS['fixture_routes'] as $registered ) {
        $handlers = isset( $registered['args']['callback'] ) ? [ $registered['args'] ] : $registered['args'];
        foreach ( $handlers as $handler ) {
            if ( $callback === $handler['callback'][1] ) return (array) $handler['args'];
        }
    }
    throw new RuntimeException( "No handler {$callback}" );
}
function admits( array $schema, string $type ): bool {
    return in_array( $type, (array) ( $schema['type'] ?? [] ), true );
}
foreach ( [ 'create_contact', 'update_contact' ] as $callback ) {
    $args = registered_args( $callback );
    foreach ( [ 'parent_id', 'lead_user_id', 'next_step_due' ] as $field ) {
        check_same( true, admits( $args[ $field ], 'null' ), "{$callback} lets {$field} be cleared with null" );
    }
    foreach ( [ 'view', 'edit' ] as $rule ) {
        check_same( true, admits( $args['restrictions']['properties'][ $rule ], 'null' ), "{$callback} lets the {$rule} restriction be lifted with null" );
    }
}
foreach ( [ 'create_entry', 'update_entry' ] as $callback ) {
    check_same( true, admits( registered_args( $callback )['restricted'], 'null' ), "{$callback} lets an entry follow its record again" );
}
foreach ( [ 'view', 'edit' ] as $rule ) {
    check_same( true, admits( registered_args( 'update_label' )[ $rule ], 'null' ), "a label's {$rule} rule can be lifted with null" );
}
check_same( 0, registered_args( 'update_settings' )['expected_revision']['minimum'], 'the settings schema admits revision 0' );
check_same( 1, registered_args( 'update_contact' )['expected_revision']['minimum'], 'a record schema does not admit revision 0' );
check_same( true, admits( registered_args( 'create_link' )['target_ref'], 'integer' ), 'a meeting id may be sent as a number' );
$required_at_route = [];
foreach ( $GLOBALS['fixture_routes'] as $registered ) {
    $handlers = isset( $registered['args']['callback'] ) ? [ $registered['args'] ] : $registered['args'];
    foreach ( $handlers as $handler ) {
        foreach ( (array) $handler['args'] as $name => $schema ) {
            if ( ! empty( $schema['required'] ) ) $required_at_route[] = $handler['callback'][1] . ':' . $name;
        }
    }
}
check_same( [], $required_at_route, 'nothing is required at the route: the services say what is missing' );


// --- 15. Each permission callback refuses on its own ----------------------

// The services check again, so an end-to-end refusal cannot show which layer
// refused. These ask the callbacks directly.
function permission( string $callback, string $method, int $group_id ) {
    $request = new WP_REST_Request( $method, '/groups/(?P<id>\d+)/contacts' );
    $request->set_url_params( [ 'id' => $group_id ] );
    return ( new IARF_Group_Contacts_Controller() )->{$callback}( $request );
}
as_user( MEMBER );
foreach ( [ 'GET', 'POST' ] as $method ) {
    check_error( permission( 'can_manage', $method, G ), 'contacts_forbidden', "can_manage refuses an ordinary member by itself ({$method})" );
}
foreach ( [ 'GET', 'PATCH' ] as $method ) {
    check_error( permission( 'can_administer', $method, G ), 'contacts_forbidden', "can_administer refuses an ordinary member by itself ({$method})" );
}
as_user( MANAGER );
check_same( true, permission( 'can_manage', 'GET', G ), 'a manager passes can_manage' );
check_error( permission( 'can_administer', 'GET', G ), 'contacts_forbidden', 'but not can_administer' );
as_user( ADMIN );
check_same( true, permission( 'can_administer', 'PATCH', G ), 'a group admin passes can_administer' );
as_user( ADMIN, 'agent' );
check_same( true, permission( 'can_administer', 'PATCH', G ), 'an agent acting for a group admin reaches the settings service, which names the fields that stay with the app' );
check_error( dispatch( 'PATCH', '/groups/' . G . '/contacts/settings', [ 'expected_revision' => 1, 'restrict_by' => 'managers' ] ), 'contacts_forbidden', 'and refuses every other change without full agent rights' );
check_error( permission( 'can_manage', 'POST', G ), 'contacts_forbidden', 'nor may it restore or loosen' );

// One controller can serve several requests (a REST batch): each permission
// check builds the caller's policy afresh.
$shared = new IARF_Group_Contacts_Controller();
$shared_request = new WP_REST_Request( 'GET', '/groups/(?P<id>\d+)/contacts' );
$shared_request->set_url_params( [ 'id' => G ] );
as_user( NAMED );
check_same( true, $shared->can_view( $shared_request ), 'a member passes can_view' );
contacts_unmember( G, NAMED );
check_error( $shared->can_view( $shared_request ), 'contacts_not_found', 'and the same controller refuses them once they have left' );
contacts_member( G, NAMED );

// --- 16. The statement gate ------------------------------------------------

const SG = 15;
contacts_group( SG );
contacts_member( SG, ADMIN, 'admin' );
contacts_member( SG, MEMBER );
contacts_member( SG, NAMED );
contacts_member( SG, MANAGER );
$statement_text = 'Write only what you would be happy for them to read.';
contacts_configure( SG, [ 'statement' => $statement_text, 'statement_required' => true, 'statement_version' => 1 ], [
    'view'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'edit'   => [ 'roles' => [ 'members' ], 'users' => [] ],
    'manage' => [ 'roles' => [], 'users' => [ MANAGER ] ],
] );
$sg1 = contacts_label( SG, 'Confidential', [ 'rank' => 1, 'view' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
$sg2 = contacts_label( SG, 'Secret', [ 'rank' => 2, 'view' => [ 'roles' => [], 'users' => [ NAMED ] ], 'edit' => [ 'roles' => [], 'users' => [] ], 'kept_from_external' => true ] );
$sg3 = contacts_label( SG, 'Top', [ 'rank' => 3 ] );
$sg_record = contacts_record( SG, 'Behind the statement' );

as_user( MEMBER );
$gate = dispatch( 'GET', '/groups/' . SG . '/contacts' );
check_error( $gate, 'contacts_acknowledgement_required', 'a member who has not accepted the statement is asked to' );
check_same( [ 'status' => 403, 'statement' => $statement_text, 'version' => 1 ], $gate instanceof WP_Error ? $gate->get_error_data() : null, 'with the statement and its version in the answer' );
$before = table_counts();
$outside_gate = [ 'get_settings', 'update_settings', 'get_access', 'acknowledge_statement' ];
foreach ( all_routes() as $route ) {
    if ( in_array( $route['callback'], $outside_gate, true ) ) continue;
    $result = dispatch( $route['method'], concrete_path( $route['route'], SG, [ 'contact_id' => $sg_record, 'label_id' => $sg3 ] ), probe_body( $route['callback'] ), probe_query( $route['callback'] ) );
    check_error( $result, 'contacts_acknowledgement_required', "the statement stands before {$route['method']} {$route['route']}" );
}
foreach ( [ [ 'GET', '/contacts/settings' ], [ 'PATCH', '/contacts/settings' ], [ 'GET', '/contacts/access' ] ] as [ $method, $suffix ] ) {
    check_error( dispatch( $method, '/groups/' . SG . $suffix, 'PATCH' === $method ? probe_body( 'update_settings' ) : [] ), 'contacts_forbidden', "a member who is not a group admin is refused {$method} {$suffix}" );
}
check_same( $before, table_counts(), 'the gate writes nothing' );
as_user( STRANGER );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts' ), 'contacts_not_found', 'a non-member still gets not found' );
as_user( MEMBER );
contacts_configure( SG, [], [ 'view' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts' ), 'contacts_not_found', 'and so does a member the statement would not let in anyway' );
check_error( dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 1 ] ), 'contacts_not_found', 'who cannot accept it either' );
contacts_configure( SG, [], [ 'view' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );

// A group admin who has not accepted keeps the settings and the access table.
as_user( ADMIN );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts' ), 'contacts_acknowledgement_required', 'a group admin is asked too' );
$sg_settings = dispatch( 'GET', '/groups/' . SG . '/contacts/settings' );
check_same( 200, result_status( $sg_settings ), 'but reads the settings' );
check_same( [ $statement_text, true, 1 ], [ result_data( $sg_settings )['statement'] ?? null, result_data( $sg_settings )['statement_required'] ?? null, result_data( $sg_settings )['statement_version'] ?? null ], 'with the statement' );
check_same( 200, result_status( dispatch( 'GET', '/groups/' . SG . '/contacts/access' ) ), 'and the access table' );
$corrected = dispatch( 'PATCH', '/groups/' . SG . '/contacts/settings', [ 'expected_revision' => (int) result_data( $sg_settings )['revision'], 'statement' => $statement_text . ' Thank you.' ] );
check_same( 200, result_status( $corrected ), 'and corrects the statement' );
check_same( 1, result_data( $corrected )['statement_version'] ?? null, 'a correction alone asks nobody again' );
$statement_text .= ' Thank you.';

// Accepting.
as_user( MEMBER );
$stale = dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 2 ] );
check_error( $stale, 'contacts_statement_changed', 'a version other than the current one is a conflict' );
check_same( [ 409, $statement_text, 1 ], $stale instanceof WP_Error ? [ $stale->get_error_data()['status'], $stale->get_error_data()['statement'], $stale->get_error_data()['version'] ] : null, 'with the current statement and version' );
check_error( dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 'one' ] ), 'contacts_invalid', 'a version must be a number' );
check_error( dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [] ), 'contacts_invalid', 'and must be sent' );
as_user( NAMED, 'agent' );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts' ), 'contacts_acknowledgement_required', 'an agent meets the same gate' );
check_error( dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 1 ] ), 'contacts_acknowledgement_app_only', 'but cannot accept the statement for its member' );
as_user( NAMED, 'api' );
check_error( dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 1 ] ), 'contacts_acknowledgement_app_only', 'nor can an API client' );
check_same( [], IARF_Group_Contacts_Store::acknowledgements( SG, 'contacts', [ NAMED ] ), 'nothing was accepted from outside the app' );
as_user( MEMBER );
$accepted_count = change_count( 'edit' );
$accepted = dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 1 ] );
check_same( 200, result_status( $accepted ), 'the member accepts the version they read' );
check_same( [ 'accepted_version', 'accepted_at' ], array_keys( (array) result_data( $accepted ) ), 'the answer has the agreed shape' );
check_same( 1, result_data( $accepted )['accepted_version'] ?? null, 'naming the version' );
check( (bool) preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ( result_data( $accepted )['accepted_at'] ?? '' ) ), 'and when, in UTC' );
check_same( $accepted_count + 1, change_count( 'edit' ), 'the acceptance is logged' );
$accepted_row = $GLOBALS['wpdb']->get_row( 'SELECT object_type, object_id, changed_fields, via FROM ' . IARF_Group_Contacts_Schema::table( 'changes' ) . " WHERE action = 'edit' ORDER BY id DESC LIMIT 1", ARRAY_A );
check_same( [ 'settings', null, 'statement_accepted', 'app' ], [ $accepted_row['object_type'], $accepted_row['object_id'], $accepted_row['changed_fields'], $accepted_row['via'] ], 'as a settings row naming statement_accepted' );
check_same( 200, result_status( dispatch( 'GET', '/groups/' . SG . '/contacts' ) ), 'and opens contacts' );
$again = dispatch( 'POST', '/groups/' . SG . '/contacts/acknowledgement', [ 'version' => 1 ] );
check_same( [ 200, result_data( $accepted )['accepted_at'] ], [ result_status( $again ), result_data( $again )['accepted_at'] ?? null ], 'accepting again keeps the first date' );
check_same( $accepted_count + 1, change_count( 'edit' ), 'and logs nothing more' );

// Asking again: the saver accepts the new version by saving it.
as_user( ADMIN );
$asked_again = dispatch( 'PATCH', '/groups/' . SG . '/contacts/settings', [ 'expected_revision' => (int) result_data( $corrected )['revision'], 'statement_ask_again' => true ] );
check_same( 2, result_data( $asked_again )['statement_version'] ?? null, 'a group admin asks everyone again' );
check_same( 200, result_status( dispatch( 'GET', '/groups/' . SG . '/contacts' ) ), 'and has accepted the new version by saving it' );
as_user( MEMBER );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts' ), 'contacts_acknowledgement_required', 'while the member is asked again' );

// --- 17. Who has access ----------------------------------------------------

as_user( ADMIN );
$access = result_data( dispatch( 'GET', '/groups/' . SG . '/contacts/access' ) );
check_same( [ 'levels', 'statement_required', 'statement_version', 'members', 'truncated' ], array_keys( (array) $access ), 'the access table has the agreed shape' );
check_same( [ [ 'id' => $sg1, 'rank' => 1, 'name' => 'Confidential' ], [ 'id' => $sg2, 'rank' => 2, 'name' => 'Secret' ], [ 'id' => $sg3, 'rank' => 3, 'name' => 'Top' ] ], $access['levels'], 'the levels, lowest first' );
check_same( [ true, 2, false ], [ $access['statement_required'], $access['statement_version'], $access['truncated'] ], 'the statement settings, and nothing cut off' );
check_same( [ ADMIN, MEMBER, NAMED, MANAGER ], array_column( $access['members'], 'user_id' ), 'every member, ordered by name' );
$by_user = array_column( $access['members'], null, 'user_id' );
check_same( [ 'user_id', 'name', 'role', 'manager', 'view_rank', 'edit_rank', 'statement_accepted_at', 'statement_current' ], array_keys( $by_user[ ADMIN ] ), 'each member row has the agreed shape' );
check_same( [ 'admin', true, 3, 3, true ], [ $by_user[ ADMIN ]['role'], $by_user[ ADMIN ]['manager'], $by_user[ ADMIN ]['view_rank'], $by_user[ ADMIN ]['edit_rank'], $by_user[ ADMIN ]['statement_current'] ], 'a group admin manages and reaches every level' );
check_same( [ 'member', false, 0, 0, false ], [ $by_user[ MEMBER ]['role'], $by_user[ MEMBER ]['manager'], $by_user[ MEMBER ]['view_rank'], $by_user[ MEMBER ]['edit_rank'], $by_user[ MEMBER ]['statement_current'] ], 'a member outside level 1 reaches General only, and accepted an older version' );
check( is_string( $by_user[ MEMBER ]['statement_accepted_at'] ), 'whose date of acceptance is shown' );
check_same( [ 3, 1, null, false ], [ $by_user[ NAMED ]['view_rank'], $by_user[ NAMED ]['edit_rank'], $by_user[ NAMED ]['statement_accepted_at'], $by_user[ NAMED ]['statement_current'] ], 'someone who sees every level but edits only the first, and has accepted nothing' );
check_same( [ true, 3 ], [ $by_user[ MANAGER ]['manager'], $by_user[ MANAGER ]['edit_rank'] ], 'a named manager' );
contacts_configure( SG, [], [ 'view' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
$narrowed = array_column( result_data( dispatch( 'GET', '/groups/' . SG . '/contacts/access' ) )['members'], null, 'user_id' );
check_same( [ null, null ], [ $narrowed[ MEMBER ]['view_rank'], $narrowed[ MEMBER ]['edit_rank'] ], 'null means cannot open contacts at all' );
contacts_configure( SG, [], [ 'view' => [ 'roles' => [ 'members' ], 'users' => [] ] ] );
as_user( MEMBER );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts/access' ), 'contacts_forbidden', 'a member who is not a group admin cannot read the access table' );

// An agent is not told about levels kept from it, nor how far anyone reaches into them.
as_user( ADMIN, 'agent' );
$agent_access = result_data( dispatch( 'GET', '/groups/' . SG . '/contacts/access' ) );
check_same( [ [ 'id' => $sg1, 'rank' => 1, 'name' => 'Confidential' ] ], $agent_access['levels'] ?? null, 'kept levels are left out for an agent' );
$agent_by_user = array_column( $agent_access['members'] ?? [], null, 'user_id' );
check_same( [ 1, 1, 1, 0 ], [ $agent_by_user[ ADMIN ]['view_rank'], $agent_by_user[ ADMIN ]['edit_rank'], $agent_by_user[ NAMED ]['view_rank'], $agent_by_user[ MEMBER ]['view_rank'] ], 'and every rank is capped below the lowest kept level' );
contacts_configure( SG, [ 'api_access' => 'off' ] );
check_error( dispatch( 'GET', '/groups/' . SG . '/contacts/access' ), 'contacts_not_found', 'with agents switched off the table is out of reach' );
contacts_configure( SG, [ 'api_access' => 'read_write' ] );

// At most 500 members, and a flag when there are more.
const BIG = 16;
contacts_group( BIG );
contacts_member( BIG, ADMIN, 'admin' );
for ( $big_user = 1000; $big_user < 1500; $big_user++ ) contacts_member( BIG, $big_user );
as_user( ADMIN );
$big_access = result_data( dispatch( 'GET', '/groups/' . BIG . '/contacts/access' ) );
check_same( [ 500, true ], [ count( $big_access['members'] ?? [] ), $big_access['truncated'] ?? null ], 'a table of 501 members stops at 500 and says so' );

// --- 18. Agent activity and the change log by route -------------------------

IARF_Group_Contacts_Store::log_change( G, 'settings', null, 'update', [ 'guidance' ], ADMIN, 'agent' );
IARF_Group_Contacts_Store::log_change( G, 'settings', null, 'update', [ 'guidance' ], ADMIN, 'api' );
as_user( MANAGER );
$manager_list = result_data( dispatch( 'GET', '/groups/' . G . '/contacts' ) );
$expected_agent_changes = $GLOBALS['wpdb']->count( IARF_Group_Contacts_Schema::table( 'changes' ), 'group_id = ' . G . " AND via IN ( 'agent', 'api' )" );
check_same( $expected_agent_changes, $manager_list['agent_changes_7d'] ?? null, 'a manager sees how many changes agents made in the last seven days' );
check( $expected_agent_changes >= 2, 'counting agents and API clients' );
check_same( $expected_agent_changes, result_data( dispatch( 'POST', '/groups/' . G . '/contacts/search', [ 'search' => 'Ada' ] ) )['agent_changes_7d'] ?? null, 'in the search response too' );
as_user( MEMBER );
check( ! array_key_exists( 'agent_changes_7d', (array) result_data( dispatch( 'GET', '/groups/' . G . '/contacts' ) ) ), 'a member who does not manage is not told' );
as_user( MANAGER );
$agent_rows = result_data( dispatch( 'GET', '/groups/' . G . '/contact-changes', [], [ 'via' => 'external' ] ) );
check( count( $agent_rows['items'] ?? [] ) >= 2, 'the change log filters by route through the controller' );
check_same( [], array_values( array_diff( array_unique( array_column( $agent_rows['items'], 'via' ) ), [ 'agent', 'api' ] ) ), 'external rows only' );

// --- 19. A label out of sight answers 404 at the gate ------------------------

$hidden_label = contacts_label( G, 'Out of the member\'s sight', [ 'view' => [ 'roles' => [], 'users' => [ NAMED ] ] ] );
contacts_record( G, 'Carries the hidden label', [ 'labels' => [ $hidden_label ] ] );
as_user( MEMBER );
$visible_label = contacts_label( G, 'In sight' );
check_error( dispatch( 'PATCH', '/groups/' . G . '/contact-labels/' . $hidden_label, [ 'expected_revision' => 1, 'label' => 'Found' ] ), 'contacts_not_found', 'a member gets not found from PATCH of a label out of sight' );
check_error( dispatch( 'DELETE', '/groups/' . G . '/contact-labels/' . $hidden_label, [], [ 'expected_revision' => 1 ] ), 'contacts_not_found', 'and from DELETE' );
check_error( dispatch( 'PATCH', '/groups/' . G . '/contact-labels/' . $visible_label, [ 'expected_revision' => 1, 'label' => 'Renamed' ] ), 'contacts_forbidden', 'while a label in sight is merely forbidden' );
check_error( permission( 'can_manage', 'PATCH', G ) instanceof WP_Error ? permission( 'can_manage', 'PATCH', G ) : null, 'contacts_forbidden', 'a request without a label id is judged as before' );

// --- 20. No agent loosens in a protected group (second review) --------------

const PROTECTED_G = 30;
contacts_group( PROTECTED_G );
contacts_member( PROTECTED_G, ADMIN, 'admin' );
contacts_configure( PROTECTED_G, [ 'api_access' => 'full', 'api_full_until' => null ] );
contacts_label( PROTECTED_G, 'Kept offline', [ 'kept_from_external' => true ] );
$protected_label = contacts_label( PROTECTED_G, 'Ordinary' );
$protected_trashed = contacts_record( PROTECTED_G, 'In the trash', [ 'deleted_at' => IARF_Group_Contacts_Store::now(), 'deleted_by' => ADMIN ] );
as_user( ADMIN, 'agent' );
check_same( true, permission( 'can_manage', 'GET', PROTECTED_G ), 'review 2: an agent with everything still reads the change log of a protected group' );
foreach ( [
    'restore' => [ 'POST', '/groups/' . PROTECTED_G . '/contacts/' . $protected_trashed . '/restore', [], [] ],
    'rename a label' => [ 'PATCH', '/groups/' . PROTECTED_G . '/contact-labels/' . $protected_label, [ 'expected_revision' => 1, 'label' => 'Renamed' ], [] ],
    'delete a label' => [ 'DELETE', '/groups/' . PROTECTED_G . '/contact-labels/' . $protected_label, [], [ 'expected_revision' => 1 ] ],
] as $what => [ $method, $path, $body, $query ] ) {
    $refused = dispatch( $method, $path, $body, $query );
    check_error( $refused, 'contacts_forbidden', "review 2: an agent with everything may not {$what} in a protected group" );
    check_same( 'protected_group', $refused instanceof WP_Error ? ( $refused->get_error_data()['reason'] ?? null ) : null, "review 2: and the route says the protection is why ({$what})" );
}
as_user( MEMBER, 'agent' );
check_error( permission( 'can_manage', 'POST', G ), 'contacts_forbidden', 'review 2: a member\'s agent is refused as before' );
check( ! isset( permission( 'can_manage', 'POST', G )->get_error_data()['reason'] ), 'review 2: with no reason to give' );

// --- 16. The path names the group and the record, whatever the body or query says ---

// WordPress lets a JSON body or a query value of the same name replace a
// segment of the path. A record sent back whole, with its own id, must not
// address another group or another record.
as_user( ADMIN );
$path_record = result_data( dispatch( 'GET', '/groups/' . G . '/contacts/' . $ada ) );
$moved = dispatch( 'PATCH', '/groups/' . G . '/contacts/' . $ada, [
    'id' => 9999,
    'contact_id' => 9999,
    'expected_revision' => (int) $path_record['revision'],
    'location' => 'Paris',
] );
check_same( 200, result_status( $moved ), 'a body naming another group and record does not stop a change on the path' );
check_same( $ada, (int) ( result_data( $moved )['id'] ?? 0 ), 'the record changed is the one the path names' );
check_same( 'Paris', result_data( $moved )['location'] ?? null, 'and the change is saved there' );

$by_query = dispatch( 'GET', '/groups/' . G . '/contacts/' . $ada, [], [ 'id' => 9999, 'contact_id' => 9999 ] );
check_same( 200, result_status( $by_query ), 'a query naming another group and record does not change what the path opens' );
check_same( $ada, (int) ( result_data( $by_query )['id'] ?? 0 ), 'and the record opened is the one the path names' );

finish( 'group_contacts_controller_test' );
