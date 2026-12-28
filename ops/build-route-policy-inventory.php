<?php
/**
 * Convert a runtime REST export into the reviewed policy-inventory schema.
 *
 * Usage:
 *   php ops/build-route-policy-inventory.php runtime-routes.json [companion-rows.php [site-rows.php]]
 *
 * The inventory goes to stdout, and the rows of other plugins go to companion-rows.php. site-rows.php is the file of rows
 * the site supplies now; it is only read. A route in a namespace the site adds keeps the owner and the classification
 * that its row there has, because this file knows nothing about the site's own plugins.
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
    fwrite( STDERR, "This tool is CLI-only.\n" );
    exit( 1 );
}

$source_path = $argv[1] ?? '';
$companion_path = $argv[2] ?? '';
$site_rows_path = $argv[3] ?? '';
if ( $source_path === '' || ! is_file( $source_path ) || ( $site_rows_path !== '' && ! is_file( $site_rows_path ) ) ) {
    fwrite( STDERR, "Usage: php ops/build-route-policy-inventory.php <runtime-routes.json> [companion-rows.php [site-rows.php]]\n" );
    exit( 1 );
}

$source = json_decode( (string) file_get_contents( $source_path ), true );
if ( ! is_array( $source ) || ! is_array( $source['routes'] ?? null ) ) {
    fwrite( STDERR, "The runtime route export is invalid.\n" );
    exit( 1 );
}

require_once __DIR__ . '/profile-route-policy-contracts.php';
require_once __DIR__ . '/reviewed-route-policy-contracts.php';
require_once __DIR__ . '/route-policy-runtime-render.php';
// The plugin's classes and a site's rows file exit unless WordPress has defined ABSPATH; this command is not WordPress.
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-route-policy-inventory.php';

// The reviewed inventory owns the version. A separate hard-coded generator
// version can silently downgrade it when the runtime surface is refreshed.
$reviewed_inventory = json_decode( (string) file_get_contents(
    dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
), true );
$policy_version = (string) ( $reviewed_inventory['policy_version'] ?? '' );
// The reviewed inventory also names the environment its reviewed descriptions were last taken from.
$source_environment = (string) ( $reviewed_inventory['source_environment'] ?? '' );
if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}\.\d+$/', $policy_version ) ) {
    fwrite( STDERR, "The reviewed inventory policy version is invalid.\n" );
    exit( 1 );
}

$managed_namespaces = [
    'community-tour/v1',
    'free-library/v1',
    'iarf-cal/v1',
    'iarf-calendar/v1',
    'iarf-docs/v1',
    'iarf-lms/v1',
    'iarf-mcp/v1',
    'iarf-polls/v1',
    'iarf/v1',
    'pandatask/v1',
    'postlib25/v1',
];

// The namespaces the site adds, with the owner of each, and the reviewed fields of each registration the site has a row for.
$site_rows = $site_rows_path === '' ? [] : require (string) realpath( $site_rows_path );
if ( ! is_array( $site_rows ) || ! array_is_list( $site_rows ) || array_filter( $site_rows, 'is_array' ) !== $site_rows ) {
    fwrite( STDERR, "The site's rows must be a PHP file that returns a list of rows.\n" );
    exit( 1 );
}
$site_namespaces = IARF_Route_Policy_Inventory::clean_namespaces(
    array_merge( (array) ( $source['site_namespaces'] ?? [] ), array_column( $site_rows, 'namespace' ) )
);
$site_owners = [];
$site_contracts = [];
foreach ( $site_rows as $row ) {
    if ( in_array( $row['namespace'] ?? '', $managed_namespaces, true ) ) continue;
    $site_owners[ (string) ( $row['namespace'] ?? '' ) ] ??= (string) ( $row['owner'] ?? '' );
    $site_contracts[ iarf_inventory_registration( $row ) ] = array_diff_key( $row, [ 'id' => true, 'schema' => true ] );
}

/**
 * A route's registration as one text: two routes have the same one only when nothing that decides access differs.
 */
function iarf_inventory_registration( array $route ): string {
    return implode( '|', [
        (string) ( $route['namespace'] ?? '' ),
        implode( ',', (array) ( $route['methods'] ?? [] ) ),
        (string) ( $route['path'] ?? '' ),
        (string) ( $route['callback'] ?? '' ),
        (string) ( $route['permission_callback'] ?? '' ),
    ] );
}

/**
 * Return true when a grouped handler includes a mutating HTTP method.
 */
function iarf_inventory_is_mutation( array $methods ): bool {
    return (bool) array_intersect( $methods, [ 'POST', 'PUT', 'PATCH', 'DELETE' ] );
}

/**
 * Match only the two current Library quick-filter registration tuples.
 *
 * @param array<string,mixed> $route Normalized source registration.
 * @return bool Whether the exact fixed callback/permission pair is registered.
 */
function iarf_inventory_library_quick_filters_route( array $route ): bool {
	if ( 'free-library/v1' !== ( $route['namespace'] ?? null ) || '/free-library/v1/quick-filters' !== ( $route['path'] ?? null ) ) {
		return false;
	}
	return match ( $route['methods'] ?? null ) {
		array( 'GET' ) => 'Free_Library_REST_Quick_Filters_Controller::get_quick_filters' === ( $route['callback'] ?? null ) && '__return_true' === ( $route['permission_callback'] ?? null ),
		array( 'POST' ) => 'Free_Library_REST_Quick_Filters_Controller::update_quick_filters' === ( $route['callback'] ?? null ) && 'Free_Library_REST_Quick_Filters_Controller::permissions_check' === ( $route['permission_callback'] ?? null ),
		default => false,
	};
}

/**
 * The sitewide discussion themes and the feed image style are read by every
 * approved member's feed and post box. The route keeps its historical /admin/
 * path; only its POST is administrative.
 */
function iarf_inventory_member_feed_settings_route( array $route ): bool {
    return ( $route['path'] ?? '' ) === '/iarf/v1/admin/settings/global'
        && ( $route['callback'] ?? '' ) === 'IARF_System_Controller::get_global_settings'
        && ! iarf_inventory_is_mutation( (array) ( $route['methods'] ?? [] ) );
}

/** Match only the group-scoped private meeting-draft registrations. */
function iarf_inventory_meeting_draft_route( array $route ): bool {
    $callback = strtolower( (string) ( $route['callback'] ?? '' ) );
    $permission = strtolower( (string) ( $route['permission_callback'] ?? '' ) );
    $callbacks = [
        'iarf_meeting_drafts_controller::page_drafts',
        'iarf_meeting_drafts_controller::create_draft',
        'iarf_meeting_drafts_controller::get_draft',
        'iarf_meeting_drafts_controller::update_draft',
        'iarf_meeting_drafts_controller::delete_draft',
        'iarf_meeting_drafts_controller::preview_publication',
        'iarf_meeting_drafts_controller::publish_draft',
        'iarf_meeting_drafts_controller::get_publication',
        'iarf_meeting_drafts_controller::retry_publication',
        'iarf_meeting_drafts_controller::resolve_publication',
        'iarf_meeting_drafts_controller::create_document',
    ];

    return ( $route['namespace'] ?? null ) === 'iarf/v1'
        && in_array( $callback, $callbacks, true )
        && $permission === 'iarf_meeting_drafts_controller::can_manage'
        && (bool) preg_match(
            '#^/iarf/v1/groups/\(\?p<id>[^)]+\)/meeting-drafts(?:/\(\?p<draft_id>[^)]+\)(?:/(?:documents|publication-preview|publish|publication(?:/retry|/resolve)?))?)?$#',
            strtolower( (string) ( $route['path'] ?? '' ) )
        );
}

/**
 * Every registered group-contacts route, as the complete tuple it is registered with.
 *
 * Contacts carry record-level permissions that the route's own permission callback and
 * the service behind it decide, so no part of the classification may be inferred from a
 * callback name or a path verb: a route that is not listed here stops the generator.
 *
 * @return array<int,array{0:string,1:string,2:string,3:string,4:string,5:string}> methods, path suffix, callback, permission, action, idempotency
 */
function iarf_inventory_group_contacts_routes(): array {
    $contact = '/contacts/(?P<contact_id>\\d+)';
    return [
        [ 'GET', '/contacts', 'list_contacts', 'can_view', 'list', 'safe' ],
        [ 'POST', '/contacts', 'create_contact', 'can_edit', 'create', 'required-caller-key' ],
        [ 'POST', '/contacts/search', 'search_contacts', 'can_view', 'list', 'safe-read-post' ],
        [ 'POST', '/contacts/matches', 'find_matches', 'can_edit', 'list', 'safe-read-post' ],
        [ 'GET', '/contacts/settings', 'get_settings', 'can_administer', 'manage', 'safe' ],
        [ 'PATCH', '/contacts/settings', 'update_settings', 'can_administer', 'manage', 'required-concurrency-token' ],
        [ 'POST', '/contacts/acknowledgement', 'acknowledge_statement', 'can_acknowledge', 'edit', 'idempotent-state-write' ],
        [ 'GET', '/contacts/access', 'get_access', 'can_administer', 'manage', 'safe' ],
        [ 'GET', $contact, 'get_contact', 'can_view', 'view', 'safe' ],
        [ 'PATCH', $contact, 'update_contact', 'can_edit', 'edit', 'required-concurrency-token' ],
        [ 'DELETE', $contact, 'delete_contact', 'can_edit', 'delete', 'required-concurrency-token' ],
        [ 'POST', $contact . '/restore', 'restore_contact', 'can_manage', 'manage', 'idempotent-state-write' ],
        [ 'GET', $contact . '/entries', 'list_entries', 'can_view', 'list', 'safe' ],
        [ 'POST', $contact . '/entries', 'create_entry', 'can_edit', 'create', 'required-caller-key' ],
        [ 'POST', $contact . '/links', 'create_link', 'can_edit', 'create', 'not-declared' ],
        [ 'PATCH', '/contact-entries/(?P<entry_id>\\d+)', 'update_entry', 'can_edit', 'edit', 'required-concurrency-token' ],
        [ 'DELETE', '/contact-entries/(?P<entry_id>\\d+)', 'delete_entry', 'can_edit', 'delete', 'required-concurrency-token' ],
        [ 'POST', '/contact-entries/(?P<entry_id>\\d+)/restore', 'restore_entry', 'can_edit', 'edit', 'required-concurrency-token' ],
        [ 'DELETE', '/contact-links/(?P<link_id>\\d+)', 'delete_link', 'can_edit', 'delete', 'idempotent-delete' ],
        [ 'GET', '/contact-labels', 'list_labels', 'can_view', 'list', 'safe' ],
        [ 'POST', '/contact-labels', 'create_label', 'can_edit', 'create', 'not-declared' ],
        [ 'PATCH', '/contact-labels/(?P<label_id>\\d+)', 'update_label', 'can_manage', 'manage', 'required-concurrency-token' ],
        [ 'DELETE', '/contact-labels/(?P<label_id>\\d+)', 'delete_label', 'can_manage', 'manage', 'required-concurrency-token' ],
        [ 'GET', '/contact-changes', 'list_changes', 'can_manage', 'manage', 'safe' ],
        // Stewards' routes (phase 3d), app only: classified as their Admin > Contacts neighbours.
        [ 'GET', '/contacts/official', 'get_official_for_steward', 'can_steward', 'view', 'safe' ],
        [ 'POST', '/contacts/official/search', 'search_official', 'can_steward', 'list', 'safe-read-post' ],
        [ 'POST', '/contacts/official/sharing', 'add_official_sharing', 'can_steward', 'manage', 'not-declared' ],
        [ 'DELETE', '/contacts/official/sharing/(?P<sharing_id>\\d+)', 'remove_official_sharing', 'can_steward', 'manage', 'idempotent-delete' ],
        [ 'POST', $contact . '/official/link', 'link_official', 'can_steward', 'manage', 'not-declared' ],
        [ 'POST', $contact . '/official/propose', 'propose_official', 'can_steward', 'manage', 'not-declared' ],
    ];
}

/** True for anything that looks like a group-contacts registration, listed or not. */
function iarf_inventory_is_group_contacts_route( array $route ): bool {
    return str_starts_with( (string) ( $route['callback'] ?? '' ), 'IARF_Group_Contacts_Controller::' )
        || str_starts_with( (string) ( $route['permission_callback'] ?? '' ), 'IARF_Group_Contacts_Controller::' )
        || (bool) preg_match(
            '#^/iarf/v1/groups/\(\?P<id>[^)]+\)/contact(?:s|-entries|-links|-labels|-changes)(?:/|$)#',
            (string) ( $route['path'] ?? '' )
        );
}

/**
 * Group contacts: a group feature whose own permission callback is the record-level gate.
 *
 * The `group_feature` scope sends the kernel to the branch that requires current group
 * membership for every action and never stores a response.
 */
function iarf_inventory_group_contacts_contract( array $route ): ?array {
    if ( ( $route['namespace'] ?? null ) !== 'iarf/v1' ) {
        return null;
    }
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    foreach ( iarf_inventory_group_contacts_routes() as [ $method, $suffix, $callback, $permission, $action, $idempotency ] ) {
        if (
            $methods !== [ $method ]
            || ( $route['path'] ?? null ) !== '/iarf/v1/groups/(?P<id>\\d+)' . $suffix
            || ( $route['callback'] ?? null ) !== 'IARF_Group_Contacts_Controller::' . $callback
            || ( $route['permission_callback'] ?? null ) !== 'IARF_Group_Contacts_Controller::' . $permission
        ) {
            continue;
        }
        return [
            'permission_model'    => 'resource',
            'auth_class'          => 'relationship',
            'resource'            => [ 'type' => 'group', 'resolver' => 'group:id', 'scope' => 'group_feature' ],
            'action'              => $action,
            'data_class'          => 'relationship',
            'projection'          => 'group.relationship',
            'cache_policy'        => 'no-store',
            'rate_policy'         => $method === 'GET' ? 'relationship-read' : 'relationship-write',
            'idempotency'         => $idempotency,
            'classification_rule' => 'group-contacts-feature',
            'public_mutation'     => false,
            'required_capability' => null,
            'service_scope'       => null,
        ];
    }
    return null;
}

/**
 * The site administrator's side of group contacts (Admin > Contacts), as exact tuples.
 *
 * `/admin/contacts` would otherwise be inferred as a CRM resource from its path, and a
 * revision-guarded write as undeclared. Every route requires manage_options in its own
 * permission callback, which also decides what agents and API clients may do: the site's
 * switches change in the app only, official groups' designation, includes and excludes
 * only where the site allows agents, while reads, the provider search and "run now" stay
 * open to an administrator's agent. A route that is not listed here stops the generator.
 *
 * @return array<int,array{0:string,1:string,2:string,3:string,4:string,5:string}> method, path suffix, callback, permission, action, idempotency
 */
function iarf_inventory_group_contacts_admin_routes(): array {
    $group = '/admin/contacts/groups/(?P<group_id>\\d+)';
    $record = '/admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/records/(?P<type>[a-z_]{1,40})/(?P<external_id>[A-Za-z0-9_-]{1,64})';
    return [
        [ 'GET', '/admin/contacts/settings', 'get_settings', 'can_administer', 'list', 'safe' ],
        [ 'PATCH', '/admin/contacts/settings', 'update_settings', 'can_administer', 'manage', 'required-concurrency-token' ],
        [ 'GET', '/admin/contacts/providers', 'list_providers', 'can_read_official', 'list', 'safe' ],
        [ 'POST', '/admin/contacts/providers/(?P<provider>[a-z0-9_]{1,40})/search', 'search_provider', 'can_read_official', 'list', 'safe-read-post' ],
        [ 'GET', $group . '/official', 'get_official', 'can_read_official', 'view', 'safe' ],
        [ 'PUT', $group . '/official', 'designate', 'can_change_official', 'manage', 'required-concurrency-token' ],
        [ 'DELETE', $group . '/official', 'end_official', 'can_change_official', 'manage', 'required-concurrency-token' ],
        [ 'POST', $group . '/sharing', 'add_sharing', 'can_change_official', 'manage', 'not-declared' ],
        [ 'DELETE', $group . '/sharing/(?P<sharing_id>\\d+)', 'remove_sharing', 'can_change_official', 'manage', 'idempotent-delete' ],
        [ 'POST', $group . '/sharing/(?P<sharing_id>\\d+)/decision', 'decide_request', 'can_change_official', 'manage', 'not-declared' ],
        [ 'POST', $group . '/records/(?P<contact_id>\\d+)/link', 'link_record', 'can_change_official', 'manage', 'not-declared' ],
        [ 'POST', $group . '/records/(?P<contact_id>\\d+)/propose', 'propose_record', 'can_change_official', 'manage', 'not-declared' ],
        [ 'GET', '/admin/contacts/requests', 'list_requests', 'can_read_official', 'view', 'safe' ],
        [ 'POST', $group . '/reconcile', 'run_reconcile', 'can_read_official', 'manage', 'not-declared' ],
        [ 'GET', '/admin/contacts/shared', 'list_shared', 'can_read_official', 'view', 'safe' ],
        [ 'POST', $group . '/sharing/(?P<sharing_id>\\d+)/keep', 'keep_shared', 'can_change_official', 'manage', 'not-declared' ],
        [ 'GET', $record, 'get_source_record', 'can_read_official', 'view', 'safe' ],
        [ 'PATCH', $record, 'update_source_record', 'can_change_official', 'manage', 'required-concurrency-token' ],
        [ 'GET', '/admin/contacts/history', 'list_history', 'can_read_official', 'view', 'safe' ],
        [ 'POST', '/admin/contacts/history/(?P<history_id>\\d+)/undo', 'undo_history', 'can_change_official', 'manage', 'not-declared' ],
    ];
}

function iarf_inventory_is_group_contacts_admin_route( array $route ): bool {
    return str_starts_with( (string) ( $route['callback'] ?? '' ), 'IARF_Group_Contacts_Admin_Controller::' )
        || str_starts_with( (string) ( $route['permission_callback'] ?? '' ), 'IARF_Group_Contacts_Admin_Controller::' )
        || (bool) preg_match( '#^/iarf/v1/admin/contacts(?:/|$)#', (string) ( $route['path'] ?? '' ) );
}

function iarf_inventory_group_contacts_admin_contract( array $route ): ?array {
    if ( ( $route['namespace'] ?? null ) !== 'iarf/v1' ) {
        return null;
    }
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    foreach ( iarf_inventory_group_contacts_admin_routes() as [ $method, $suffix, $callback, $permission, $action, $idempotency ] ) {
        if ( $methods !== [ $method ]
            || ( $route['path'] ?? null ) !== '/iarf/v1' . $suffix
            || ( $route['callback'] ?? null ) !== 'IARF_Group_Contacts_Admin_Controller::' . $callback
            || ( $route['permission_callback'] ?? null ) !== 'IARF_Group_Contacts_Admin_Controller::' . $permission ) {
            continue;
        }
        return [
            'permission_model'    => 'capability',
            'auth_class'          => 'role_capability',
            'resource'            => [ 'type' => 'settings_collection', 'resolver' => 'collection', 'scope' => '' ],
            'action'              => $action,
            'data_class'          => 'administrator',
            'projection'          => 'settings_collection.administrator',
            'cache_policy'        => 'no-store',
            'rate_policy'         => str_starts_with( $idempotency, 'safe' ) ? 'administrator-read' : 'administrator-write',
            'idempotency'         => $idempotency,
            'classification_rule' => 'group-contacts-admin',
            'public_mutation'     => false,
            'required_capability' => 'manage_options',
            'service_scope'       => null,
        ];
    }
    return null;
}

/** Match only Network's three registered MCP transport handlers. */
function iarf_inventory_network_mcp_handler_account_route( array $route ): bool {
    $callbacks = [
        'GET' => 'IARF_MCP_Server::handle_unsupported_transport_method',
        'POST' => 'IARF_MCP_Server::handle_post',
        'DELETE' => 'IARF_MCP_Server::handle_unsupported_transport_method',
    ];
    $methods = $route['methods'] ?? [];
    return ( $route['namespace'] ?? null ) === 'iarf-mcp/v1'
        && ( $route['path'] ?? null ) === '/iarf-mcp/v1/mcp'
        && ( $route['permission_callback'] ?? null ) === 'IARF_MCP_Server::check_permission'
        && is_array( $methods ) && count( $methods ) === 1
        && isset( $callbacks[ reset( $methods ) ] )
        && ( $route['callback'] ?? null ) === $callbacks[ reset( $methods ) ];
}

/** Match only Library's three registered MCP transport handlers. */
function iarf_inventory_library_mcp_handler_account_route( array $route ): bool {
    if (
        ( $route['namespace'] ?? null ) !== 'free-library/v1'
        || ( $route['path'] ?? null ) !== '/free-library/v1/mcp'
        || ( $route['permission_callback'] ?? null ) !== 'Free_Library_MCP_Server::check_permissions'
    ) {
        return false;
    }

    $method_callback = [
        'GET'    => 'Free_Library_MCP_Server::handle_unsupported_transport',
        'POST'   => 'Free_Library_MCP_Server::handle_post',
        'DELETE' => 'Free_Library_MCP_Server::handle_unsupported_transport',
    ];
    $methods = (array) ( $route['methods'] ?? [] );
    if ( count( $methods ) !== 1 ) {
        return false;
    }

    $method = (string) reset( $methods );
    return isset( $method_callback[ $method ] )
        && ( $route['callback'] ?? null ) === $method_callback[ $method ];
}

/** Native Library authorizes this signed byte transport without a WP session. */
function iarf_inventory_library_delegated_upload_contract( array $route ): ?array {
    if (
        ( $route['namespace'] ?? null ) !== 'free-library/v1'
        || ( $route['path'] ?? null ) !== '/free-library/v1/uploads/delegated/(?P<upload_id>[a-f0-9]{64})'
        || ( $route['methods'] ?? null ) !== [ 'PUT' ]
        || ( $route['callback'] ?? null ) !== 'Free_Library_REST_Delegated_Uploads_Controller::transfer'
        || ( $route['permission_callback'] ?? null ) !== 'Free_Library_REST_Delegated_Uploads_Controller::check_permissions'
    ) {
        return null;
    }

    return [
        'auth_class'          => 'relationship',
        'permission_model'    => 'resource',
        'resource'            => [ 'type' => 'generic', 'resolver' => 'route_params:upload_id', 'scope' => 'library_delegated_upload' ],
        'action'              => 'edit',
        'data_class'          => 'secret',
        'projection'          => 'library_delegated_upload_transport',
        'cache_policy'        => 'no-store',
        'rate_policy'         => 'bounded-upload',
        'idempotency'         => 'provider-content-range',
        'classification_rule' => 'library-delegated-upload-handler',
        'public_mutation'     => false,
        'required_capability' => null,
        'service_scope'       => null,
    ];
}

/**
 * Reviewed classification for member writes the generic rules read as an edit
 * or deletion of a whole collection.
 *
 * The policy kernel lets a member who is not an administrator only view, list,
 * create on or join a collection that names no group, so these routes answered
 * 404 to everyone but administrators:
 *
 * - The reader saves a place with PUT and no row id; the Library writes the
 *   signed-in member's own row (`get_current_user_id()`), an upsert like
 *   creating an annotation.
 * - Preview cleanup passes each path through the Library's ownership check:
 *   a member's own temporary files, or any for a Library editor, as the
 *   Library intends. A current-actor resource like the Library bookmarks.
 * - A translator claims an invitation with the token from the link; the
 *   service records the caller as the translator, which is joining.
 * - Topic deletion belongs to the admins of the group the request names and,
 *   for the sitewide scope (no group), to site administrators. The route
 *   policy resolves the group the way the handler and the permission callback
 *   do (`IARF_Topic_Delete_Request`: JSON, form and query values must agree,
 *   a non-whole number is refused) and otherwise leaves the sitewide
 *   collection, where the kernel refuses everyone but administrators. Before
 *   1.1.801 the callback read `get_param()` and the handler the JSON body
 *   alone, so opening the route would have let a group admin delete a
 *   sitewide topic with `?group_id=<own group>`.
 *
 * Match the exact namespace/method/path/handler/permission tuple, with methods
 * sorted as the main loop normalises them.
 *
 * @param array<string,mixed> $route Normalised route registration.
 * @return array<string,mixed>|null Reviewed policy overrides, or no match.
 */
function iarf_inventory_member_collection_write_contract( array $route ): ?array {
	static $contracts = array(
		'free-library/v1|PATCH,POST,PUT|/free-library/v1/reader/progress|Free_Library_REST_Reading_Controller::update_progress|Free_Library_REST_Reading_Controller::check_logged_in' => array(
			'action' => 'create',
		),
		'free-library/v1|DELETE|/free-library/v1/uploads/previews|Free_Library_REST_Uploads_Controller::cleanup_previews|Free_Library_REST_Uploads_Controller::check_logged_in' => array(
			'permission_model'    => 'self',
			'auth_class'          => 'self',
			'resource'            => array(
				'type'     => 'generic',
				'resolver' => 'current_actor',
				'scope'    => '',
			),
			'data_class'          => 'private',
			'projection'          => 'generic.self',
			'rate_policy'         => 'self-write',
			'classification_rule' => 'current-actor-resource',
		),
		'iarf-lms/v1|POST|/iarf-lms/v1/translation-invitations/claim|IARF_LMS_API_Controller::claim_translation_invitation|Closure' => array(
			'action' => 'join',
		),
		'iarf/v1|DELETE|/iarf/v1/topics|IARF_Activity_Service::delete_whole_topic|IARF_Activity_Service::can_delete_topic_permissions' => array(
			'resource'            => array(
				'type'     => 'activity_collection',
				'resolver' => 'request_topic:group_id',
				'scope'    => '',
			),
			'classification_rule' => 'topic-deletion-group-admin',
		),
	);

	$methods = $route['methods'] ?? null;
	if (
		! is_array( $methods )
		|| ! is_string( $route['namespace'] ?? null )
		|| ! is_string( $route['path'] ?? null )
		|| ! is_string( $route['callback'] ?? null )
		|| ! is_string( $route['permission_callback'] ?? null )
	) {
		return null;
	}

	return $contracts[ implode(
		'|',
		array(
			$route['namespace'],
			implode( ',', $methods ),
			$route['path'],
			$route['callback'],
			$route['permission_callback'],
		)
	) ] ?? null;
}

/**
 * Reviewed participant writes on a course-participant route.
 *
 * Saving an attempt response and removing an uploaded assignment artifact are
 * the enrolled learner's own writes on a `course_participant` route. The
 * generic classification maps PUT to `edit` and DELETE to `delete`, and the
 * policy kernel allows only instructors those actions before it reaches the
 * participant branch, so every learner save or removal answered as not found.
 * Classing exactly these two reviewed tuples as `create` leaves the resource
 * and its `course_participant` scope untouched: the kernel then admits an
 * enrolled participant (or instructor) and still refuses everyone else. The
 * attempt and artifact services keep their own ownership checks.
 *
 * Match the exact namespace/method/path/handler/permission tuple, with methods
 * sorted as the main loop normalises them.
 *
 * @param array<string,mixed> $route Normalised route registration.
 * @return array<string,mixed>|null Reviewed policy overrides, or no match.
 */
function iarf_inventory_course_participant_write_contract( array $route ): ?array {
	static $contracts = array(
		'iarf-lms/v1|PUT|/iarf-lms/v1/courses/(?P<id>\\d+)/attempts/(?P<attempt_id>\\d+)/responses/(?P<item_uuid>[A-Fa-f0-9-]{36})|IARF_LMS_Assessment_Attempt_Controller::save_response|Closure' => array(
			'action' => 'create',
		),
		'iarf-lms/v1|DELETE|/iarf-lms/v1/courses/(?P<id>\\d+)/attempts/(?P<attempt_id>\\d+)/artifacts/(?P<artifact_id>\\d+)|IARF_LMS_Assessment_Artifact_Controller::remove|Closure' => array(
			'action' => 'create',
		),
	);

	$methods = $route['methods'] ?? null;
	if (
		! is_array( $methods )
		|| ! is_string( $route['namespace'] ?? null )
		|| ! is_string( $route['path'] ?? null )
		|| ! is_string( $route['callback'] ?? null )
		|| ! is_string( $route['permission_callback'] ?? null )
	) {
		return null;
	}

	return $contracts[ implode(
		'|',
		array(
			$route['namespace'],
			implode( ',', $methods ),
			$route['path'],
			$route['callback'],
			$route['permission_callback'],
		)
	) ] ?? null;
}

/**
 * Match the exact current-account Library preference and bookmark registrations.
 *
 * @param array<string,mixed> $route Exported route registration.
 * @return array<string,mixed>|null Exact account contract, or no match.
 */
function iarf_inventory_library_account_route_contract( array $route ): ?array {
	if (
		( $route['namespace'] ?? null ) !== 'free-library/v1'
		|| ( $route['permission_callback'] ?? null ) !== 'Free_Library_REST_Users_Controller::check_logged_in'
	) {
		return null;
	}

	$methods = $route['methods'] ?? null;
	if (
		! is_array( $methods )
		|| count( $methods ) !== 1
		|| ! is_string( $methods[0] ?? null )
		|| ! is_string( $route['path'] ?? null )
		|| ! is_string( $route['callback'] ?? null )
	) {
		return null;
	}

	static $contracts = array(
		'PUT|/free-library/v1/users/me/bookmarks/(?P<item_id>[\\d]+)|Free_Library_REST_Users_Controller::set_bookmark' => array(
			'action'      => 'edit',
			'projection'  => 'library_bookmark.self',
			'rate_policy' => 'self-write',
			'idempotency' => 'idempotent-state-write',
		),
	);

	$method   = strtoupper( $methods[0] );
	$contract = $contracts[ $method . '|' . $route['path'] . '|' . $route['callback'] ] ?? null;
	if ( null === $contract ) {
		return null;
	}

	return array_replace(
		array(
			'permission_model'    => 'self',
			'auth_class'          => 'self',
			'resource'            => array(
				'type'     => 'member',
				'resolver' => 'current_actor',
				'scope'    => '',
			),
			'data_class'          => 'private',
			'cache_policy'        => 'no-store',
			'classification_rule' => 'current-actor-resource',
			'public_mutation'     => false,
			'required_capability' => null,
			'service_scope'       => null,
		),
		$contract
	);
}
/**
 * Return the reviewed note-audience classification for one exact registration.
 *
 * Network checks that callers are approved accounts but does not resolve note audience. The
 * Pandatask handlers make the authoritative audience decision for notes,
 * sources, references, revisions, replay, and protected assets. Keep the
 * existing `collection` and `route_params:*` resolvers: neither resolves note
 * audience, and this matcher must not pretend that they do. Every identity
 * component is required so a route drift cannot inherit this classification.
 */
function iarf_inventory_note_audience_contract( array $route ): ?array {
    static $contracts = [
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::list_notes', 'projection' => 'note_collection.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::capture', 'projection' => 'note.relationship', 'idempotency' => 'required-caller-key' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes/groups', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::list_groups', 'projection' => 'note_collection.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::get_note', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'PATCH' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::update_note', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'DELETE' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::purge', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token-and-confirmation' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/actions', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::create_action', 'projection' => 'note.relationship', 'idempotency' => 'required-caller-key-and-concurrency-token' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/export', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::export_snapshot', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'PATCH' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/assets/(?P<asset_id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteAssetRouteHandler::update_metadata', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/references', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::link', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'DELETE' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/references/(?P<target_type>project|task|note)/(?P<target_id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::unlink', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/publish', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::publish', 'projection' => 'note.relationship', 'idempotency' => 'required-caller-key' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/revisions', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::history', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/revisions/(?P<version>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::revision', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/revisions/(?P<version>\\d+)/restore', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::restore_revision', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/source', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::move_to_source', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/trash', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::trash', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/restore', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteRouteHandler::restore', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/assets', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteAssetRouteHandler::add', 'projection' => 'note.relationship', 'idempotency' => 'required-caller-key-and-concurrency-token' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/assets/(?P<asset_id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteAssetRouteHandler::get', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'DELETE' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/assets/(?P<asset_id>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteAssetRouteHandler::remove', 'projection' => 'note.relationship', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'GET', 'HEAD' ], 'path' => '/pandatask/v1/notes/(?P<id>\\d+)/assets/(?P<asset_id>\\d+)/content', 'callback' => 'Pandatask\\Http\\Rest\\V1\\NoteAssetRouteHandler::content', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/capture-capabilities', 'callback' => 'Pandatask\\Http\\Rest\\V1\\CaptureRouteHandler::capabilities', 'projection' => 'note_collection.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/captures', 'callback' => 'Pandatask\\Http\\Rest\\V1\\CaptureRouteHandler::submit', 'projection' => 'note.relationship', 'idempotency' => 'required-caller-key-and-body-digest' ],
        [ 'methods' => [ 'GET' ], 'path' => '/pandatask/v1/captures/(?P<capture_id>[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})', 'callback' => 'Pandatask\\Http\\Rest\\V1\\CaptureRouteHandler::get', 'projection' => 'note.relationship', 'idempotency' => 'safe' ],
        [ 'methods' => [ 'PUT' ], 'path' => '/pandatask/v1/captures/(?P<capture_id>[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})/assets/(?P<asset_id>[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})/chunks/(?P<index>\\d+)', 'callback' => 'Pandatask\\Http\\Rest\\V1\\CaptureRouteHandler::chunk', 'projection' => 'note.relationship', 'idempotency' => 'required-capture-asset-index-and-byte-digest' ],
        [ 'methods' => [ 'POST' ], 'path' => '/pandatask/v1/captures/(?P<capture_id>[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})/commit', 'callback' => 'Pandatask\\Http\\Rest\\V1\\CaptureRouteHandler::commit', 'projection' => 'note.relationship', 'idempotency' => 'required-caller-key' ],
    ];

    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );

    foreach ( $contracts as $contract ) {
        if (
            ( $route['namespace'] ?? null ) === 'pandatask/v1'
            && $methods === $contract['methods']
            && ( $route['path'] ?? null ) === $contract['path']
            && ( $route['callback'] ?? null ) === $contract['callback']
            && ( $route['permission_callback'] ?? null ) === 'Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_user_logged_in_permission'
        ) {
            return $contract;
        }
    }

    return null;
}

/** Match only the logged-in self-service course-leave registration. */
function iarf_inventory_course_self_leave_contract( array $route ): ?array {
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );
    if (
        ( $route['namespace'] ?? null ) !== 'iarf-lms/v1'
        || $methods !== [ 'POST' ]
        || ( $route['path'] ?? null ) !== '/iarf-lms/v1/courses/(?P<id>\\d+)/leave'
        || ( $route['callback'] ?? null ) !== 'IARF_LMS_API_Controller::leave_user'
        || ( $route['permission_callback'] ?? null ) !== 'Closure'
    ) {
        return null;
    }

    return [
        'auth_class'          => 'self',
        'permission_model'    => 'self',
        'resource'            => [ 'type' => 'generic', 'resolver' => 'current_actor', 'scope' => 'course_self_enrollment' ],
        'action'              => 'edit',
        'data_class'          => 'private',
        'projection'          => 'generic.self',
        'cache_policy'        => 'no-store',
        'rate_policy'         => 'self-write',
        'idempotency'         => 'not-declared',
        'classification_rule' => 'lms-self-course-leave',
        'public_mutation'     => false,
        'required_capability' => null,
        'service_scope'       => null,
    ];
}

/**
 * Links that open a course without signing in. Making and ending them is for
 * whoever may share that course, which the permission callback decides. Opening
 * one is public and counts as a read: the token is 96 random bits, and a class
 * behind one address opens its link together.
 */
function iarf_inventory_course_share_link_contract( array $route ): ?array {
    static $contracts = [
        [ 'GET', '/iarf-lms/v1/courses/(?P<id>\\d+)/share-links', 'list_links', 'list', 'safe' ],
        [ 'POST', '/iarf-lms/v1/courses/(?P<id>\\d+)/share-links', 'create_link', 'create', 'not-declared' ],
        [ 'DELETE', '/iarf-lms/v1/courses/(?P<id>\\d+)/share-links/(?P<link_id>\\d+)', 'end_link', 'delete', 'idempotent' ],
        [ 'POST', '/iarf-lms/v1/share-links/open', 'open_link', 'create', 'idempotent-token' ],
    ];
    if ( ( $route['namespace'] ?? null ) !== 'iarf-lms/v1' ) return null;
    foreach ( $contracts as [ $method, $path, $callback, $action, $idempotency ] ) {
        $public = 'open_link' === $callback;
        if (
            array_values( (array) ( $route['methods'] ?? [] ) ) !== [ $method ]
            || ( $route['path'] ?? null ) !== $path
            || ( $route['callback'] ?? null ) !== 'IARF_LMS_Share_Link_Controller::' . $callback
            || ( $route['permission_callback'] ?? null ) !== ( $public ? '__return_true' : 'IARF_LMS_Share_Link_Controller::can_share' )
        ) continue;
        return [
            'auth_class'          => $public ? 'public' : 'relationship',
            'permission_model'    => $public ? 'public' : 'resource',
            'resource'            => $public
                ? [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ]
                : [ 'type' => 'course', 'resolver' => 'course:id', 'scope' => 'course_management' ],
            'action'              => $action,
            'data_class'          => $public ? 'private' : 'relationship',
            'projection'          => $public ? 'generic_collection.public' : 'course.relationship',
            'cache_policy'        => 'no-store',
            'rate_policy'         => $public ? 'public-read' : ( 'GET' === $method ? 'relationship-read' : 'relationship-write' ),
            'idempotency'         => $idempotency,
            'classification_rule' => 'lms-course-share-link',
            'public_mutation'     => $public,
            'required_capability' => null,
            'service_scope'       => null,
        ];
    }
    return null;
}

/** Exact PostLibrary thumbnail-position routes gated by the native capability check. */
function iarf_inventory_postlibrary_thumbnail_contract( array $route ): ?array {
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );

    if (
        ( $route['namespace'] ?? null ) !== 'postlib25/v1'
        || ( $route['path'] ?? null ) !== '/postlib25/v1/posts/(?P<id>\\d+)/thumbnail-position'
        || ! in_array( $methods, [ [ 'GET' ], [ 'POST' ] ], true )
        || strtolower( (string) ( $route['permission_callback'] ?? '' ) ) !== 'postlib25_thumbnail_position::can_access_post'
    ) {
        return null;
    }

    $callback = strtolower( (string) ( $route['callback'] ?? '' ) );
    $method_contracts = [
        'GET' => [ 'callback' => 'postlib25_thumbnail_position::get_position_response', 'action' => 'view', 'rate_policy' => 'administrator-read', 'idempotency' => 'safe' ],
        'POST' => [ 'callback' => 'postlib25_thumbnail_position::save_position', 'action' => 'edit', 'rate_policy' => 'administrator-write', 'idempotency' => 'idempotent-state-write' ],
    ];
    $method = $methods[0];
    $contract = $method_contracts[ $method ];
    if ( $callback !== $contract['callback'] ) {
        return null;
    }

    return [
        'permission_model'    => 'capability',
        'auth_class'          => 'role_capability',
        'resource'            => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
        'action'              => $contract['action'],
        'data_class'          => 'administrator',
        'projection'          => 'generic_collection.administrator',
        'cache_policy'        => 'no-store',
        'rate_policy'         => $contract['rate_policy'],
        'idempotency'         => $contract['idempotency'],
        'classification_rule' => 'postlibrary-thumbnail-administrator',
        'public_mutation'     => false,
        'required_capability' => 'manage_options',
        'service_scope'       => null,
    ];
}

/** Exact PostLibrary card-override routes gated by the native capability check. */
function iarf_inventory_postlibrary_card_contract( array $route ): ?array {
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );

    if (
        ( $route['namespace'] ?? null ) !== 'postlib25/v1'
        || ( $route['path'] ?? null ) !== '/postlib25/v1/posts/(?P<id>\\d+)/card-overrides'
        || ! in_array( $methods, [ [ 'GET' ], [ 'PATCH' ] ], true )
        || strtolower( (string) ( $route['permission_callback'] ?? '' ) ) !== 'postlib25_card_overrides_controller::can_manage_post'
    ) {
        return null;
    }

    $method_contracts = [
        'GET' => [ 'callback' => 'postlib25_card_overrides_controller::get_overrides', 'action' => 'view', 'rate_policy' => 'administrator-read', 'idempotency' => 'safe' ],
        'PATCH' => [ 'callback' => 'postlib25_card_overrides_controller::patch_overrides', 'action' => 'edit', 'rate_policy' => 'administrator-write', 'idempotency' => 'idempotent-state-write' ],
    ];
    $method = $methods[0];
    $contract = $method_contracts[ $method ];
    if ( strtolower( (string) ( $route['callback'] ?? '' ) ) !== $contract['callback'] ) {
        return null;
    }

    return [
        'permission_model'    => 'capability',
        'auth_class'          => 'role_capability',
        'resource'            => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
        'action'              => $contract['action'],
        'data_class'          => 'administrator',
        'projection'          => 'generic_collection.administrator',
        'cache_policy'        => 'no-store',
        'rate_policy'         => $contract['rate_policy'],
        'idempotency'         => $contract['idempotency'],
        'classification_rule' => 'postlibrary-card-administrator',
        'public_mutation'     => false,
        'required_capability' => 'manage_options',
        'service_scope'       => null,
    ];
}

/**
 * Managed worship revision preview and guarded application.
 * Match the complete registered tuples, not generic Calendar POSTs.
 */
function iarf_inventory_worship_series_revision_contract( array $route ): ?array {
    if (
        ( $route['namespace'] ?? null ) !== 'iarf-cal/v1'
        || array( 'POST' ) !== ( $route['methods'] ?? array() )
        || ( $route['permission_callback'] ?? null ) !== 'IARF_Cal_REST_Events_Controller::managed_series_revision_permissions_check'
    ) {
        return null;
    }
    $base = '/iarf-cal/v1/worship-series/(?P<recurrence_id>rec-[a-z0-9]{1,32})';
    $preview = ( $route['path'] ?? null ) === $base . '/revision-preview'
        && ( $route['callback'] ?? null ) === 'IARF_Cal_REST_Events_Controller::preview_managed_series_revision';
    $apply = ( $route['path'] ?? null ) === $base . '/revise'
        && ( $route['callback'] ?? null ) === 'IARF_Cal_REST_Events_Controller::apply_managed_series_revision';
    if ( ! $preview && ! $apply ) {
        return null;
    }
    return array(
        'permission_model'    => 'capability',
        'auth_class'          => 'role_capability',
        'resource'            => array( 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ),
        'action'              => $preview ? 'view' : 'edit',
        'data_class'          => 'administrator',
        'projection'          => 'generic_collection.administrator',
        'cache_policy'        => 'no-store',
        'rate_policy'         => $preview ? 'administrator-read' : 'administrator-write',
        'idempotency'         => $preview ? 'safe-read-post' : 'revision-guarded',
        'classification_rule' => 'worship-series-revision-capability',
        'public_mutation'     => false,
        'required_capability' => 'edit_posts',
        'service_scope'       => null,
    );
}

/**
 * The staff schedule preview is a bounded read, not an event mutation.
 * Match the complete registered tuple rather than every Calendar POST.
 */
function iarf_inventory_worship_series_preview_contract( array $route ): ?array {
    if (
        ( $route['namespace'] ?? null ) !== 'iarf-cal/v1'
        || ( $route['path'] ?? null ) !== '/iarf-cal/v1/worship-series-preview'
        || array( 'POST' ) !== ( $route['methods'] ?? array() )
        || ( $route['callback'] ?? null ) !== 'IARF_Cal_REST_Worship_Series_Preview_Controller::preview_item'
        || ( $route['permission_callback'] ?? null ) !== 'IARF_Cal_REST_Worship_Series_Preview_Controller::permissions_check'
    ) {
        return null;
    }
    return array(
        'permission_model'    => 'capability',
        'auth_class'          => 'role_capability',
        'resource'            => array( 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ),
        'action'              => 'view',
        'data_class'          => 'administrator',
        'projection'          => 'generic_collection.administrator',
        'cache_policy'        => 'no-store',
        'rate_policy'         => 'administrator-read',
        'idempotency'         => 'safe-read-post',
        'classification_rule' => 'worship-series-preview-capability',
        'public_mutation'     => false,
        'required_capability' => 'edit_posts',
        'service_scope'       => null,
    );
}

/** Closed LOC-01 registrations; a new method/path/controller tuple needs review. */
function iarf_inventory_activity_translation_contract( array $route ): ?array {
    if ( ( $route['namespace'] ?? null ) !== 'iarf/v1'
        || ( $route['callback'] ?? null ) !== 'IARF_Translation_Controller::handle'
        || ( $route['permission_callback'] ?? null ) !== 'IARF_Translation_Controller::authorize_admin' ) return null;

    static $contracts = [
        [ 'GET', '/iarf/v1/translations/settings', 'safe' ],
        [ 'POST', '/iarf/v1/translations/settings', 'not-declared' ],
        [ 'GET', '/iarf/v1/translations/activity/(?P<id>\d+)', 'safe' ],
        [ 'POST', '/iarf/v1/translations/activity/(?P<id>\d+)/draft', 'caller-stable-key' ],
        [ 'POST', '/iarf/v1/translations/activity/(?P<id>\d+)/transition', 'caller-stable-key' ],
        [ 'POST', '/iarf/v1/translations/runs', 'caller-stable-key' ],
        [ 'GET', '/iarf/v1/translations/runs', 'safe' ],
        [ 'GET', '/iarf/v1/translations/runs/overview', 'safe' ],
        [ 'GET', '/iarf/v1/translations/runs/(?P<run_id>[a-f0-9-]{36})', 'safe' ],
        [ 'POST', '/iarf/v1/translations/runs/(?P<run_id>[a-f0-9-]{36})/(?P<action>claim|get_batch|renew|release|submit|cancel)', 'caller-stable-key' ],
    ];
    foreach ( $contracts as [ $method, $path, $idempotency ] ) {
        if ( ( $route['methods'] ?? null ) !== [ $method ] || ( $route['path'] ?? null ) !== $path ) continue;
        return [
            'permission_model' => 'capability',
            'auth_class' => 'role_capability',
            'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
            'action' => 'GET' === $method ? 'list' : 'create',
            'data_class' => 'administrator',
            'projection' => 'generic_collection.administrator',
            'cache_policy' => 'no-store',
            'rate_policy' => 'GET' === $method ? 'administrator-read' : 'administrator-write',
            'idempotency' => $idempotency,
            'classification_rule' => 'administrator-capability',
            'public_mutation' => false,
            'required_capability' => 'manage_options',
            'service_scope' => null,
        ];
    }
    return null;
}

/** Closed event translation review registrations; a new tuple needs review. */
function iarf_inventory_event_translation_contract( array $route ): ?array {
    if ( ( $route['namespace'] ?? null ) !== 'iarf-cal/v1'
        || ( $route['callback'] ?? null ) !== 'IARF_Event_Translation_Controller::handle'
        || ( $route['permission_callback'] ?? null ) !== 'IARF_Event_Translation_Controller::authorize_admin' ) return null;

    static $contracts = [
        [ 'GET', '/iarf-cal/v1/events/translations/settings', 'safe' ],
        [ 'POST', '/iarf-cal/v1/events/translations/settings', 'not-declared' ],
        [ 'GET', '/iarf-cal/v1/events/(?P<id>\\d+)/translations', 'safe' ],
        [ 'GET', '/iarf-cal/v1/events/(?P<id>\\d+)/translations/(?P<lang>[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)', 'safe' ],
        [ 'POST', '/iarf-cal/v1/events/(?P<id>\\d+)/translations/(?P<lang>[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)/draft', 'caller-stable-key' ],
        [ 'POST', '/iarf-cal/v1/events/(?P<id>\\d+)/translations/(?P<lang>[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*)/transition', 'caller-stable-key' ],
    ];
    foreach ( $contracts as [ $method, $path, $idempotency ] ) {
        if ( ( $route['methods'] ?? null ) !== [ $method ] || ( $route['path'] ?? null ) !== $path ) continue;
        return [
            'permission_model' => 'capability',
            'auth_class' => 'role_capability',
            'resource' => [ 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ],
            'action' => 'GET' === $method ? 'list' : 'create',
            'data_class' => 'administrator',
            'projection' => 'generic_collection.administrator',
            'cache_policy' => 'no-store',
            'rate_policy' => 'GET' === $method ? 'administrator-read' : 'administrator-write',
            'idempotency' => $idempotency,
            'classification_rule' => 'event-translation-administrator',
            'public_mutation' => false,
            'required_capability' => 'manage_options',
            'service_scope' => null,
        ];
    }
    return null;
}

/** Exact LMS cover and text-figure route facts that cannot be inferred from their HTTP shape. */
function iarf_inventory_course_cover_route_contract( array $route ): ?array {
    static $contracts = [
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers', 'callback' => 'IARF_LMS_API_Controller::get_course_covers', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'PATCH' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers', 'callback' => 'IARF_LMS_API_Controller::update_course_covers', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/schema', 'callback' => 'IARF_LMS_API_Controller::get_course_cover_schema', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/import', 'callback' => 'IARF_LMS_API_Controller::import_course_cover', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management', 'idempotency' => 'caller-or-server-derived-source-key-and-concurrency-token-when-attaching' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads', 'callback' => 'IARF_LMS_API_Controller::start_course_cover_upload', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management', 'idempotency' => 'required-caller-key-and-concurrency-token-when-assigning' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads/complete', 'callback' => 'IARF_LMS_API_Controller::complete_course_cover_upload', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management', 'idempotency' => 'required-upload-id-with-frozen-concurrency-token' ],
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/publication/schema', 'callback' => 'IARF_LMS_API_Controller::get_publication_schema', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/syllabus/items', 'callback' => 'IARF_LMS_API_Controller::create_syllabus_item', 'permission_callback' => 'IARF_LMS_API_Controller::check_edit_permission', 'kind' => 'course_management', 'idempotency' => 'required-concurrency-token' ],
        [ 'methods' => [ 'PUT' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/covers/uploads/(?P<upload_id>[a-f0-9]{64})/bytes', 'callback' => 'IARF_LMS_API_Controller::receive_course_cover_upload', 'permission_callback' => '__return_true', 'kind' => 'upload_receiver', 'idempotency' => 'required-upload-ticket-and-byte-checksum' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/figures/uploads', 'callback' => 'IARF_LMS_Figure_Upload_Controller::start', 'permission_callback' => 'IARF_LMS_Figure_Upload_Controller::check_permission', 'kind' => 'course_management', 'idempotency' => 'required-caller-key-and-concurrency-token-when-placing' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/figures/uploads/complete', 'callback' => 'IARF_LMS_Figure_Upload_Controller::complete', 'permission_callback' => 'IARF_LMS_Figure_Upload_Controller::check_permission', 'kind' => 'course_management', 'idempotency' => 'required-upload-id-with-frozen-concurrency-token' ],
        [ 'methods' => [ 'PUT' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/figures/uploads/(?P<upload_id>[a-f0-9]{64})/bytes', 'callback' => 'IARF_LMS_Figure_Upload_Controller::receive', 'permission_callback' => '__return_true', 'kind' => 'upload_receiver', 'idempotency' => 'required-upload-ticket-and-byte-checksum' ],
    ];

    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );

    foreach ( $contracts as $contract ) {
        if (
            ( $route['namespace'] ?? null ) === 'iarf-lms/v1'
            && $methods === $contract['methods']
            && ( $route['path'] ?? null ) === $contract['path']
            && ( $route['callback'] ?? null ) === $contract['callback']
            && ( $route['permission_callback'] ?? null ) === $contract['permission_callback']
        ) {
            return $contract;
        }
    }

    return null;
}

/**
 * Exact LMS course translation routes whose own permission callback is the
 * granular translation-access check.
 *
 * Their callbacks admit a course manager, or a non-manager through
 * IARF_LMS_Translation_Access (assigned translator, declared reviewer,
 * claimed bound invitation or a shared grant that may read or work in the
 * language) or, for source subtitles, an exact source_subtitles grant; a
 * signed-in member with none of those standings is refused by the callback.
 * The generic course branch would instead refuse an unenrolled translator
 * on an enrollment course, so these tuples defer to the callback through
 * the course_management scope. The languages, localizations and
 * media-tracks reads are deliberately not listed: their callbacks also
 * admit published-overview or content viewers, they are pending visitor
 * reads dispatched as a guest with no translator standing, and their
 * handlers return published-snapshot data only to non-editors. A tuple
 * that differs in any part does not inherit this classification.
 */
function iarf_inventory_course_translation_route_contract( array $route ): ?array {
    static $contracts = [
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_API_Controller::get_translation_workspace', 'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'PATCH' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/drafts', 'callback' => 'IARF_LMS_API_Controller::save_translation_drafts', 'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/translation-workspace/(?P<language>[A-Za-z0-9-]+)/transition', 'callback' => 'IARF_LMS_API_Controller::transition_translation_batch', 'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_API_Controller::get_subtitle_workspace', 'permission_callback' => 'IARF_LMS_API_Controller::check_subtitle_workspace_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'PUT' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_API_Controller::save_subtitle_workspace', 'permission_callback' => 'IARF_LMS_API_Controller::check_subtitle_workspace_write_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/subtitle-workspace/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/apply', 'callback' => 'IARF_LMS_API_Controller::apply_subtitle_workspace', 'permission_callback' => 'IARF_LMS_API_Controller::check_subtitle_workspace_write_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'PATCH', 'POST', 'PUT' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_API_Controller::save_localization', 'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/localizations/(?P<entity_type>course|syllabus|attachment)/(?P<entity_id>\\d+)/(?P<language>[A-Za-z0-9-]+)/transition', 'callback' => 'IARF_LMS_API_Controller::transition_localization', 'permission_callback' => 'IARF_LMS_API_Controller::check_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/source-subtitle-revision', 'callback' => 'IARF_LMS_API_Controller::replace_source_subtitle_revision', 'permission_callback' => 'IARF_LMS_API_Controller::check_source_subtitle_revision_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations', 'callback' => 'IARF_LMS_Page_Translation_Controller::list_translations', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_Page_Translation_Controller::get_translation', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'PUT' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_Page_Translation_Controller::save_translation', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'POST' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)/status', 'callback' => 'IARF_LMS_Page_Translation_Controller::set_status', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'DELETE' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/pages/(?P<page_id>\\d+)/translations/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_Page_Translation_Controller::delete_translation', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'GET' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/structure/translations', 'callback' => 'IARF_LMS_Structure_Controller::list_translations', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management' ],
        [ 'methods' => [ 'PUT' ], 'path' => '/iarf-lms/v1/courses/(?P<id>\\d+)/structure/translations/(?P<language>[A-Za-z0-9-]+)', 'callback' => 'IARF_LMS_Structure_Controller::save_translations', 'permission_callback' => 'IARF_LMS_API_Controller::check_page_translation_permission', 'kind' => 'course_management', 'idempotency' => 'required-concurrency-token' ],
    ];

    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );

    foreach ( $contracts as $contract ) {
        if (
            ( $route['namespace'] ?? null ) === 'iarf-lms/v1'
            && $methods === $contract['methods']
            && ( $route['path'] ?? null ) === $contract['path']
            && ( $route['callback'] ?? null ) === $contract['callback']
            && ( $route['permission_callback'] ?? null ) === $contract['permission_callback']
        ) {
            return $contract;
        }
    }

    return null;
}

/** Library owns item authorization and the revision/idempotency transaction. */
function iarf_inventory_is_epub_attachment( array $route ): bool {
    return ( $route['path'] ?? '' ) === '/free-library/v1/items/(?P<id>[\\d]+)/files/attach-epub'
        && ( $route['methods'] ?? [] ) === [ 'POST' ]
        && ( $route['callback'] ?? '' ) === 'Free_Library_REST_Item_Files_Controller::attach_epub'
        && ( $route['permission_callback'] ?? '' ) === 'Free_Library_REST_Item_Files_Controller::edit_permissions_check';
}

/** Exact recoverable file identities; Library retains item authorization. */
function iarf_inventory_file_lifecycle_kind( array $route ): string {
    if ( ( $route['namespace'] ?? '' ) !== 'free-library/v1'
        || ( $route['permission_callback'] ?? '' ) !== 'Free_Library_REST_Item_Files_Controller::edit_permissions_check' ) return '';
    $prefix = '/free-library/v1/items/(?P<id>[\\d]+)/files/';
    if ( ( $route['methods'] ?? [] ) === [ 'GET' ]
        && ( $route['path'] ?? '' ) === $prefix . 'trash'
        && ( $route['callback'] ?? '' ) === 'Free_Library_REST_Item_Files_Controller::list_trash' ) return 'read';
    if ( ( $route['methods'] ?? [] ) !== [ 'POST' ] ) return '';
    foreach ( [ 'trash' => 'trash_file', 'restore' => 'restore_file', 'purge' => 'purge_file',
        'replace-epub' => 'replace_epub', 'rollback-epub' => 'rollback_epub',
        'withdraw' => 'withdraw_file', 'reinstate' => 'reinstate_file' ] as $suffix => $callback ) {
        if ( ( $route['path'] ?? '' ) === $prefix . $suffix
            && ( $route['callback'] ?? '' ) === 'Free_Library_REST_Item_Files_Controller::' . $callback ) return 'write';
    }
    return '';
}

/**
 * Preserve the reviewed method contract for routes whose registered WordPress
 * method constant is broader than the public transport surface.
 */
function iarf_inventory_canonical_methods( array $route, array $methods ): array {
    $path     = strtolower( (string) ( $route['path'] ?? '' ) );
    $callback = strtolower( (string) ( $route['callback'] ?? '' ) );

    if (
        $path !== '/pandatask/v1/tasks/(?p<id>\\d+)/checklist'
        && $path !== '/pandatask/v1/tasks/(?p<id>\\d+)/private-note'
    ) {
        return $methods;
    }

    if (
        $callback === 'pandatask\\http\\rest\\v1\\taskroutehandler::get_task_checklist'
        || $callback === 'pandatask\\http\\rest\\v1\\taskprivatenoterouteregistrar::get_note'
    ) {
        return array_values( array_intersect( $methods, [ 'GET' ] ) );
    }

    if (
        $callback === 'pandatask\\http\\rest\\v1\\taskroutehandler::update_task_checklist'
        || $callback === 'pandatask\\http\\rest\\v1\\taskprivatenoterouteregistrar::update_note'
    ) {
        return array_values( array_intersect( $methods, [ 'POST', 'PATCH' ] ) );
    }

    return $methods;
}

/**
 * Assign the repository/domain that owns the callback.
 */
function iarf_inventory_owner( array $route ): string {
    $namespace = (string) $route['namespace'];
    $callback = (string) $route['callback'];
    $permission = (string) $route['permission_callback'];

    if ( isset( $route['site_owner'] ) ) return $route['site_owner'];

    $owners = [
        'community-tour/v1' => 'community_tours',
        'free-library/v1'   => 'free_library_typescript',
        'iarf-cal/v1'       => 'iarf_network',
        'iarf-calendar/v1'  => 'iarf_network',
        'iarf-docs/v1'      => 'iarf_documentation',
        'iarf-lms/v1'       => 'iarf_network',
        'iarf-mcp/v1'       => 'iarf_network',
        'iarf-polls/v1'     => 'iarf_network',
        'pandatask/v1'      => 'Pandatask',
        'postlib25/v1'      => 'postlibrary_root',
    ];
    if ( isset( $owners[ $namespace ] ) ) return $owners[ $namespace ];

    if (
        str_contains( $callback, 'IARF\\Http\\' )
        || str_contains( $permission, 'IARF\\Http\\' )
    ) {
        return 'iarf_accounts';
    }
    if (
        str_contains( $callback, 'IARF_Volunteer_REST' )
        || str_contains( $callback, 'IARF_Membership_REST_Controller' )
    ) {
        return 'IARF2025';
    }
    return 'iarf_network';
}

/**
 * Determine authentication class and the explicit rule that selected it.
 */
/**
 * Explicit contracts for Pandatask 1.8 purpose classifications.
 *
 * Match the exact method/path/handler/permission tuple. Site-wide taxonomy
 * mutations require manage_options; entry classification remains constrained
 * by the owning work-entry resource, including reconciled residual time.
 *
 * @param array<string,mixed> $route Registered REST route.
 * @return array<string,mixed>|null Reviewed policy overrides or no match.
 */
function iarf_inventory_pandatask_work_area_contract( array $route ): ?array {
    if ( 'pandatask/v1' !== ( $route['namespace'] ?? null ) ) {
        return null;
    }

    $methods = (array) ( $route['methods'] ?? array() );
    sort( $methods, SORT_STRING );
    $identity = implode( ',', $methods ) . '|' . (string) ( $route['path'] ?? '' )
        . '|' . (string) ( $route['callback'] ?? '' )
        . '|' . (string) ( $route['permission_callback'] ?? '' );
    $handler = 'Pandatask\\Http\\Rest\\V1\\WorkRouteHandler::';
    $registrar = 'Pandatask\\Http\\Rest\\V1\\WorkRouteRegistrar::';
    $logged_in = 'Pandatask\\Http\\Rest\\V1\\PermissionChecker::check_user_logged_in_permission';

    if ( $identity === 'GET|/pandatask/v1/work/areas|' . $handler . 'work_areas|' . $logged_in ) {
        return array(
            'auth_class'          => 'relationship',
            'permission_model'    => 'resource',
            'resource'            => array( 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' ),
            'action'              => 'list',
            'data_class'          => 'relationship',
            'projection'          => 'generic_collection.relationship',
            'cache_policy'        => 'private',
            'rate_policy'         => 'relationship-read',
            'idempotency'         => 'safe',
            'classification_rule' => 'resource-relationship',
            'public_mutation'     => false,
            'required_capability' => null,
        );
    }

    if (
        $identity === 'POST|/pandatask/v1/work/areas|' . $handler . 'create_work_area|' . $registrar . 'check_manage_work_areas_permission'
        || $identity === 'PATCH,POST|/pandatask/v1/work/areas/(?P<id>\\d+)|' . $handler . 'update_work_area|' . $registrar . 'check_manage_work_areas_permission'
    ) {
        $is_create = $methods === array( 'POST' );
        return array(
            'auth_class'          => 'role_capability',
            'permission_model'    => 'capability',
            'resource'            => $is_create
                ? array( 'type' => 'generic_collection', 'resolver' => 'collection', 'scope' => '' )
                : array( 'type' => 'generic', 'resolver' => 'route_params:id', 'scope' => '' ),
            'action'              => $is_create ? 'create' : 'edit',
            'data_class'          => 'administrator',
            'projection'          => $is_create ? 'generic_collection.administrator' : 'generic.administrator',
            'cache_policy'        => 'no-store',
            'rate_policy'         => 'administrator-write',
            'idempotency'         => $is_create ? 'not-declared' : 'idempotent-state-write',
            'classification_rule' => 'administrator-capability',
            'public_mutation'     => false,
            'required_capability' => 'manage_options',
        );
    }

    if (
        $identity === 'PATCH,POST|/pandatask/v1/work-entries/(?P<id>\\d+)/work-area|'
            . $handler . 'classify_entry|' . $registrar . 'check_entry_manage_permission'
    ) {
        return array(
            'auth_class'          => 'relationship',
            'permission_model'    => 'resource',
            'resource'            => array( 'type' => 'work_entry', 'resolver' => 'work_entry:id', 'scope' => 'entry_owner_or_administrator' ),
            'action'              => 'edit',
            'data_class'          => 'private',
            'projection'          => 'work_entry.relationship',
            'cache_policy'        => 'no-store',
            'rate_policy'         => 'relationship-write',
            'idempotency'         => 'idempotent-state-write',
            'classification_rule' => 'work-entry-owner-or-administrator',
            'public_mutation'     => false,
            'required_capability' => null,
        );
    }

    return null;
}

/** The routes a reviewer of sign-ups calls: the account must hold the reviewer capability, and an administrator passes the kernel anyway. */
function iarf_inventory_sign_up_review_route( array $route ): bool {
    return strtolower( (string) $route['permission_callback'] ) === 'iarf_sign_up_review_controller::can_review';
}

/** Filing a moderation report is an operation of any approved member, whatever they report. */
function iarf_inventory_report_file_route( array $route ): bool {
    return strtolower( (string) $route['permission_callback'] ) === 'iarf_report_controller::can_report';
}

/** The report queue and its decisions answer the accounts IARF_Report_Handlers names, each time they ask. */
function iarf_inventory_report_handler_route( array $route ): bool {
    return strtolower( (string) $route['permission_callback'] ) === 'iarf_report_controller::can_handle';
}

function iarf_inventory_auth( array $route ): array {
    $path = strtolower( (string) $route['path'] );
    $callback = strtolower( (string) $route['callback'] );
    $permission = strtolower( (string) $route['permission_callback'] );

    if ( iarf_inventory_sign_up_review_route( $route ) ) {
        return [ 'role_capability', 'sign-up-reviewer-capability' ];
    }

    if ( iarf_inventory_report_handler_route( $route ) ) {
        return [ 'role_capability', 'report-handler-capability' ];
    }

    if ( iarf_inventory_meeting_draft_route( $route ) ) {
        return [ 'relationship', 'meeting-draft-group-manager' ];
    }

    if ( iarf_inventory_note_audience_contract( $route ) !== null ) {
        return [ 'relationship', 'pandatask-handler-note-audience' ];
    }

    if ( iarf_inventory_course_self_leave_contract( $route ) !== null ) {
        return [ 'self', 'lms-self-course-leave' ];
    }

    if ( iarf_inventory_library_mcp_handler_account_route( $route ) ) {
        return [ 'approved_member', 'library-mcp-handler-account' ];
    }
    if ( iarf_inventory_network_mcp_handler_account_route( $route ) ) {
        return [ 'approved_member', 'network-mcp-handler-account' ];
    }

    if ( str_contains( $callback, 'wp_rest_server::get_namespace_index' ) ) {
        return [ 'public', 'namespace-index' ];
    }

    if ( iarf_inventory_member_feed_settings_route( $route ) ) {
        return [ 'approved_member', 'approved-ecosystem-default' ];
    }

    // These narrow author identity routes already authenticate the explicit
    // actor/course through their versioned gateway in the route permission.
    if (
        ( $callback === 'free_library_rest_authors_controller::ensure_network_user_author'
            && $permission === 'free_library_rest_authors_controller::check_network_author_identity_permission' )
        || ( $callback === 'iarf_lms_api_controller::ensure_network_user_author'
            && $permission === 'iarf_lms_api_controller::can_use_author_tools' )
    ) {
        return [ 'relationship', 'author-identity-resource-relationship' ];
    }

    // Library's highlight permission callback already proves editor/admin authority.
    // Classify only the two registered commands with the matching editor capability.
    if (
        $permission === 'free_library_rest_highlights_controller::highlights_permissions_check'
        && (array) ($route['methods'] ?? []) === ['POST']
        && (
            ($path === '/free-library/v1/highlights/settings' && $callback === 'free_library_rest_highlights_controller::update_settings')
            || ($path === '/free-library/v1/items/(?p<id>[\\d]+)/highlight' && $callback === 'free_library_rest_highlights_controller::set_item_highlight')
        )
    ) {
        return [ 'role_capability', 'highlight-editor-capability' ];
    }

	if ( iarf_inventory_library_quick_filters_route( $route ) && array( 'POST' ) === $route['methods'] ) {
		return array( 'role_capability', 'catalogue-editor-capability' );
	}

	// These two Library catalogue commands already share an approved-editor
	// permission callback. Keep the Network capability projection scoped to
	// their exact registrations so nearby routes retain their own policy.
	$catalogue_write_routes = array(
		array(
			'/free-library/v1/items/reorder',
			'Free_Library_REST_Items_Controller::reorder_items',
		),
		array(
			'/free-library/v1/items/settings/quick-filters',
			'Free_Library_REST_Items_Controller::retired_quick_filter_write',
		),
	);
	if (
		'free-library/v1' === ( $route['namespace'] ?? null )
		&& array( 'POST' ) === ( $route['methods'] ?? array() )
		&& 'Free_Library_REST_Items_Controller::catalogue_write_permissions_check' === ( $route['permission_callback'] ?? null )
		&& in_array(
			array( $route['path'] ?? null, $route['callback'] ?? null ),
			$catalogue_write_routes,
			true
		)
	) {
		return array( 'role_capability', 'catalogue-editor-capability' );
	}

    // PandaTask private notes are task relationships with route-specific
    // permission callbacks. Keep their visibility on the relationship
    // resource boundary even if callback naming changes independently.
    if ( $path === '/pandatask/v1/tasks/(?p<id>\\d+)/private-note' ) {
        return [ 'relationship', 'private-note-resource-relationship' ];
    }

    /*
     * These PostLibrary item callbacks deliberately delegate visibility to
     * WordPress' object-level permission checks. Published objects are public;
     * drafts and private objects fail in the registered permission callback
     * before the central policy gate runs.
     */
    if (
        str_starts_with( $path, '/postlib25/v1/' )
        && in_array(
            $callback,
            [
                'postlib25_rest_controller::get_post',
                'postlib25_rest_controller::get_resource',
            ],
            true
        )
    ) {
        return [ 'public', 'wordpress-public-object-permission' ];
    }

    $service_paths = [
        '/inbound-reply',
        '/email/provider-events',
        '/socket/authorize-thread',
        '/socket/presence',
        '/webhooks/zoom',
        '/sync',
    ];
    foreach ( $service_paths as $needle ) {
        if ( str_ends_with( $path, $needle ) ) return [ 'service', 'authenticated-service-endpoint' ];
    }

    if ( $permission === 'pandatask\\http\\rest\\v1\\workrouteregistrar::check_entry_manage_permission' ) {
        return [ 'relationship', 'work-entry-owner-or-administrator' ];
    }

    // Task status routes are registered by a separate registrar from the
    // board/category handlers. Match only the exact callback, permission,
    // path, and method combinations so an unrelated similarly named route
    // cannot inherit the status resource boundary.
    if (
        (
            $path === '/pandatask/v1/boards/(?p<board_name>[\\w-]+)/statuses'
            && $callback === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::get_statuses'
            && $permission === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::check_read_permission'
            && (array) ( $route['methods'] ?? [] ) === [ 'GET' ]
        )
        || (
            $path === '/pandatask/v1/boards/(?p<board_name>[\\w-]+)/statuses'
            && $callback === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::create_status'
            && $permission === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::check_manage_permission'
            && (array) ( $route['methods'] ?? [] ) === [ 'POST' ]
        )
        || (
            $path === '/pandatask/v1/boards/(?p<board_name>[\\w-]+)/statuses/(?p<key>[a-z0-9][a-z0-9-]{0,19})'
            && $callback === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::update_status'
            && $permission === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::check_manage_permission'
            && (array) ( $route['methods'] ?? [] ) === [ 'POST' ]
        )
    ) {
        return [ 'relationship', 'task-status-resource-relationship' ];
    }

    if (
        in_array(
            $callback,
            [
                'iarf_polls_controller::get_scheduler_poll',
                'iarf_polls_controller::submit_scheduler_response',
                'iarf_lms_api_controller::get_enrollments',
                'iarf_lms_api_controller::get_course_activity',
                'free_library_rest_comments_controller::get_comments',
                'free_library_rest_comments_controller::create_comment',
            ],
            true
        )
    ) {
        return [ 'relationship', 'reviewed-central-resource-policy' ];
    }

    if ( $permission === '__return_true' ) {
        return [ 'public', 'explicit-public-permission' ];
    }

    if (
        $permission === 'iarf_image_import_controller::can_import_editorial'
        || preg_match( '#^/iarf/v1/editorial/image-import(?:/|$)#', $path )
    ) {
        return [ 'role_capability', 'editorial-media-capability' ];
    }

    if (
        $permission === 'iarf_image_import_controller::can_import_protected'
        || preg_match( '#^/iarf/v1/media/image-import(?:/|$)#', $path )
    ) {
        return [ 'approved_member', 'approved-protected-media-import' ];
    }

    if (
        preg_match( '#/privacy(?:/|$)#', $path )
        || preg_match( '#/push/(?:subscribe|devices)(?:/|$)#', $path )
    ) {
        return [ 'self', 'current-actor-lifecycle' ];
    }

    if (
        preg_match( '#/(?:messages/(?:all|unread-count|thread-with)|groups/parent-options)(?:/|$)#', $path )
        || str_contains( $permission, 'is_me_or_admin' )
        || in_array(
            $callback,
            [
                'community_tour_profile_controller::get_profile',
                'community_tour_profile_controller::generate_token',
                'iarf_group_avatar_derivative_service::get_current_user_group_avatar_projection',
            ],
            true
        )
    ) {
        return [ 'self', 'current-actor-query' ];
    }

    if (
        str_contains( $permission, 'pandatask\\http\\rest\\v1\\permissionchecker::check_board_write_permission' )
        // Pandatask 1.9.6 names the board write check on project creation for what it guards (canWriteBoard).
        || str_contains( $permission, 'pandatask\\http\\rest\\v1\\permissionchecker::check_project_create_permission' )
    ) {
        return [ 'relationship', 'opaque-resource-capability' ];
    }

    $role_callbacks = [
        'community_tour_tour_controller::get_settings',
        'community_tour_tour_controller::update_settings',
        'community_tour_tour_controller::get_wp_pages',
        'community_tour_tour_controller::get_tours',
        'community_tour_tour_controller::create_tour',
        'community_tour_tour_controller::search_bp_groups',
        'community_tour_tour_controller::delete_tour',
        'community_tour_tour_controller::generate_single_leg',
        'community_tour_tour_controller::export_tour',
        'community_tour_tour_controller::import_tour',
        'community_tour_upload_controller::register_openverse',
        'iarf_lms_api_controller::get_importable_courses',
        'iarf_lms_api_controller::update_content_language',
        'iarf_lms_api_controller::update_settings',
    ];
    if (
        str_contains( $path, '/admin/' )
        || str_contains( $path, '/wp-admin' )
        || preg_match( '#/(?:admin|reset|migrations?)(?:/|$)#', $path )
        || str_contains( $permission, 'adminpermission' )
        || str_contains( $permission, 'admin_permission' )
        || str_contains( $permission, 'checkadmin' )
        || str_contains( $permission, 'check_admin' )
        || str_contains( $permission, 'manage_options' )
        || str_contains( $permission, 'checkaipermissions' )
        || str_contains( $permission, 'mcp_server::check_permission' )
        || str_contains( $permission, 'authmiddleware::checkpermissions' )
        || str_contains( $permission, 'authmiddleware::checksettingswritepermissions' )
        || $permission === 'free_library_rest_setup_controller::permissions_check'
        || $permission === 'free_library_rest_settings_controller::permissions_check'
        || $permission === 'free_library_rest_catalogue_export_controller::permissions_check'
        || $permission === 'free_library_rest_doctor_controller::editor_permissions_check'
        || $permission === 'free_library_rest_issues_controller::editor_permissions_check'
        || str_contains( $permission, 'iarf_membership_rest_controller::permissions_check' )
        || str_contains( $permission, 'postlib25_digest_controller::' )
        || in_array( $callback, $role_callbacks, true )
        // A route of the site's own plugins that has no row yet: its answer is administrators' data, and the plugin's
        // own permission check decides who gets it.
        || isset( $route['site_owner'] )
        || preg_match(
            '/(?:check_editor_admin_caps|can_manage_widgets|can_manage_taxonomy_terms|can_manage_resource_categories|can_create_resources|can_edit_posts|can_delete_post|can_edit_resource|can_delete_resource|manage_languages_permissions_check)$/',
            $permission
        )
        || preg_match(
            '/iarf_cal_rest_(?:settings|taxonomies|widgets)_controller::permissions?_check$/',
            $permission
        )
    ) {
        return [ 'role_capability', 'administrator-capability' ];
    }

    if (
        iarf_inventory_is_mutation( (array) ( $route['methods'] ?? [] ) )
        && preg_match( '#/(?:courses|languages|library/(?:upload|upload-video|authors)|import/(?:candidates|execute))$#', $path )
    ) {
        return [ 'role_capability', 'domain-manager-capability' ];
    }

    if (
        preg_match( '#/(?:me|my)(?:/|$)#', $path )
        || str_contains( $path, '/bookmarks' )
        || str_contains( $path, '/push/subscribe' )
        || preg_match( '#/(?:preferences|notifications)(?:/|$)#', $path )
    ) {
        return [ 'self', 'current-actor-resource' ];
    }

    if (
        preg_match( '#/(?:activity|media)/upload$#', $path )
        || preg_match( '#/groups/parent-options$#', $path )
        // The person's own past events and those they may open to edit; the calendar decides each line.
        || preg_match( '#^/iarf-cal/v1/events/templates$#', $path )
        // Any approved member may report a post, a message or another member.
        || iarf_inventory_report_file_route( $route )
    ) {
        return [ 'approved_member', 'approved-member-operation' ];
    }

    $resource_callbacks = [
        'community_tour_tour_controller::generate_access_token',
        'community_tour_story_controller::create_tour_story',
        'community_tour_story_controller::create_stop_story',
        'community_tour_story_controller::create_batch_stories',
        'community_tour_story_controller::list_batch_drafts',
        'community_tour_story_controller::create_batch_draft',
        'community_tour_story_controller::get_batch_draft',
        'community_tour_story_controller::update_batch_draft',
        'community_tour_story_controller::delete_batch_draft',
        'community_tour_story_controller::update_story',
        'community_tour_story_controller::delete_story',
        'community_tour_story_controller::move_story_media',
        'community_tour_story_controller::rotate_story_media',
        'community_tour_upload_controller::handle_chunked_upload',
        'community_tour_upload_controller::get_media',
        'community_tour_upload_controller::sideload_media',
        'community_tour_upload_controller::bulk_sideload_media',
        'community_tour_upload_controller::toggle_protect_media',
        'community_tour_pwa_controller::toggle_like',
        'free_library_rest_items_controller::create_item',
        'iarf_lms_api_controller::search_library_authors',
    ];
    if (
        preg_match( '#/(?:groups?|threads?|messages?|activity|courses?|meetings?|polls?|rosters?|events?)(?:/|$)#', $path )
        || in_array( $callback, $resource_callbacks, true )
        || str_contains( $permission, 'iarf_docs_get_document_permission_callback' )
        || str_contains( $permission, 'community_tour_docs_controller::can_manage_' )
        || str_contains( $permission, 'community_tour_tour_controller::check_tour_edit_permission' )
        || str_contains( $permission, 'community_tour_stop_controller::check_' )
        || str_contains( $permission, 'free_library_rest_' )
            && preg_match(
                '/(?:(?:write|read|share|manage|publish)_[a-z_]*permissions?_check|check_download_permissions|check_comment_permissions|check_item_[a-z_]*permission)$/',
                $permission
            )
        || str_contains( $permission, 'pandatask\\http\\rest\\v1\\permissionchecker::check_' )
        || str_contains( $permission, 'taxonomy_exists_and_public' )
        || str_contains( $permission, 'group_' )
        || str_contains( $permission, 'participant' )
        || str_contains( $permission, 'check_edit_permission' )
        || str_contains( $permission, 'check_read_permission' )
        || str_contains( $permission, 'can_view' )
        || str_contains( $permission, 'can_edit' )
        || str_contains( $permission, 'can_delete' )
    ) {
        return [ 'relationship', 'resource-relationship' ];
    }

    return [ 'approved_member', 'approved-ecosystem-default' ];
}

/**
 * True only for the meeting read and delivery endpoints to which an explicit
 * meeting participant may be granted access. Mutations stay group-scoped:
 * a meeting invitation never becomes a general meeting-management grant.
 */
function iarf_inventory_is_meeting_delivery_route( array $route ): bool {
    return in_array(
        strtolower( (string) ( $route['callback'] ?? '' ) ),
        [
            'iarf_meetings_controller::get_meeting',
            'iarf_meetings_controller::download_artifact',
            'iarf_meetings_controller::preview_artifact',
            'iarf_meetings_controller::download_ics',
        ],
        true
    );
}

/**
 * Infer a canonical resource family from a versioned route path.
 */
function iarf_inventory_resource_type( string $path, array $route = [] ): string {
	if ( iarf_inventory_library_quick_filters_route( $route ) ) {
		return 'settings';
	}
    if ( iarf_inventory_meeting_draft_route( $route ) ) return 'group';

    if ( iarf_inventory_note_audience_contract( $route ) !== null ) {
        // Keep the base type singular; the existing resolver promotes the
        // collection route to note_collection after returning `collection`.
        return 'note';
    }

    if ( iarf_inventory_library_mcp_handler_account_route( $route ) || iarf_inventory_network_mcp_handler_account_route( $route ) ) return 'mcp_transport';

    $path = strtolower( $path );
    if ( iarf_inventory_course_self_leave_contract( $route ) !== null ) return 'generic';
    if ( $path === '/iarf/v1/sidebar/groups' ) {
        return 'group_collection';
    }
    if ( $path === '/iarf/v1/me' ) {
        return 'member';
    }
    // Publishing an item's activity uses a Library item ID, not an activity ID.
    if ( preg_match( '#^/free-library/v1/items/\(\?p<id>[^)]+\)/activity$#', $path ) ) {
        return 'generic';
    }
    if ( preg_match( '#^/pandatask/v1/boards/\\(\\?p<board_name>[^)]+\\)/activity$#', $path ) ) {
        return 'task';
    }
    if ( preg_match( '#^/pandatask/v1/work-entries/\\(\\?p<id>[^)]+\\)$#', $path ) ) {
        return 'work_entry';
    }
    // Every nested LMS course route is governed by the canonical course.
    // Without this early match, suffixes such as /management/activity can be
    // misclassified as an unrelated BuddyPress activity resource.
    if ( preg_match( '#^/iarf-lms/v1/courses/\(\?p<id>[^)]+\)(?:/|$)#', $path ) ) {
        return 'course';
    }
    // Meeting delivery is an exact resource relationship. It must never be
    // reduced to the containing group's membership relationship.
    if (
        iarf_inventory_is_meeting_delivery_route( $route )
        && preg_match( '#^/iarf/v1/groups/\(\?p<id>[^)]+\)/meetings/\(\?p<meeting_id>[^)]+\)(?:/|$)#', $path )
    ) {
        return 'meeting';
    }
    if ( preg_match( '#/courses?/\(\?p<id>[^)]+\)/(?:activity|enrollments)(?:/|$)#', $path ) ) {
        return 'course';
    }
    $families = [
        'protected_media'      => '#^/iarf/v1/media/image-import(?:/|$)#',
        'wordpress_attachment' => '#^/iarf/v1/editorial/image-import(?:/|$)#',
        'service_request'     => '#/(?:socket|inbound-reply|webhooks?|email/provider-events)(?:/|$)#',
        'privacy_request'     => '#/privacy(?:/|$)#',
        'push_device'         => '#/push/(?:subscribe|devices)(?:/|$)#',
        'personal_calendar_event' => '#/members/me/calendar/personal-events(?:/|$)#',
        'personal_calendar'   => '#/(?:members/me/calendar|calendar/feed)(?:/|$)#',
        'thread'              => '#/(?:threads?|messages?)(?:/|$)#',
        'group_page'          => '#/(?:group-pages|groups/[^/]+/pages)(?:/|$)#',
        'group'               => '#/groups?(?:/|$)#',
        'activity'            => '#/(?:activity|topics?|tags)(?:/|$)#',
        'member'              => '#/(?:members?|users?|friends?)(?:/|$)#',
        'course'              => '#/courses?(?:/|$)#',
        'meeting'             => '#/meetings?(?:/|$)#',
        'poll'                => '#/polls?(?:/|$)#',
        'roster'              => '#/rosters?(?:/|$)#',
        'calendar_event'      => '#/events?(?:/|$)#',
        'document'            => '#/(?:docs?|documents?)(?:/|$)#',
        'library_resource'    => '#/(?:books?|authors?|collections?|library)(?:/|$)#',
        'accounting_resource' => '#/(?:accounts?|transactions?|statements?|ledgers?|reports?|reconciliations?)(?:/|$)#',
        'crm_resource'        => '#/(?:contacts?|campaigns?|correspondence|relationships?)(?:/|$)#',
        'membership_application' => '#/membership-applications(?:/|$)#',
        'volunteer_listing'   => '#/volunteer/listings(?:/|$)#',
        'news_digest'         => '#/postlib25/v1/digest(?:/|$)#',
        'task'                => '#/(?:tasks?|projects?)(?:/|$)#',
        'settings'            => '#/(?:settings?|config|schema)(?:/|$)#',
    ];
    foreach ( $families as $type => $pattern ) {
        if ( preg_match( $pattern, $path ) ) return $type;
    }
    return 'generic';
}

/**
 * Describe the strength of the route's registered permission callback. The
 * central policy runs after this callback, but never treats an account-only
 * callback as resource authorization.
 */
function iarf_inventory_permission_model( array $route, string $auth_class ): string {
    if ( iarf_inventory_note_audience_contract( $route ) !== null ) return 'resource';
    if ( $auth_class === 'public' ) return 'public';
    if ( $auth_class === 'service' ) return 'service';
    if ( $auth_class === 'role_capability' ) return 'capability';
    if ( $auth_class === 'self' ) return 'self';

    $permission = strtolower( trim( (string) ( $route['permission_callback'] ?? '' ) ) );
    $callback = strtolower( trim( (string) ( $route['callback'] ?? '' ) ) );
    if ( $permission === '__return_true' ) return 'public';
    if (
        in_array(
            $callback,
            [
                'community_tour_tour_controller::generate_access_token',
                'community_tour_story_controller::create_tour_story',
                'community_tour_story_controller::create_stop_story',
                'community_tour_story_controller::create_batch_stories',
                'community_tour_story_controller::list_batch_drafts',
                'community_tour_story_controller::create_batch_draft',
                'community_tour_story_controller::get_batch_draft',
                'community_tour_story_controller::update_batch_draft',
                'community_tour_story_controller::delete_batch_draft',
                'community_tour_story_controller::update_story',
                'community_tour_story_controller::delete_story',
                'community_tour_story_controller::move_story_media',
                'community_tour_story_controller::rotate_story_media',
                'community_tour_upload_controller::handle_chunked_upload',
                'community_tour_upload_controller::get_media',
                'community_tour_upload_controller::sideload_media',
                'community_tour_upload_controller::bulk_sideload_media',
                'community_tour_upload_controller::toggle_protect_media',
                'community_tour_pwa_controller::toggle_like',
                'free_library_rest_items_controller::create_item',
                'iarf_lms_api_controller::search_library_authors',
            ],
            true
        )
    ) {
        return 'resource';
    }
    if (
        in_array(
            $callback,
            [
                'iarf_activity_service::update_activity_content',
                'iarf_activity_service::move_flatten_activity',
                'iarf_activity_service::set_activity_notify_all',
                'iarf_activity_service::set_activity_theme',
                'free_library_rest_comments_controller::create_comment',
                'free_library_rest_comments_controller::get_comments',
            ],
            true
        )
    ) {
        return 'resource';
    }
    if (
        $permission === 'is_user_logged_in'
        || $permission === 'iarf_rest_require_approved_user'
        || $permission === 'closure'
    ) {
        return 'account_only';
    }

    return $auth_class === 'relationship' ? 'resource' : 'approved_account';
}

/**
 * Describe how the canonical resource is resolved, without performing I/O.
 *
 * Resolver names are deliberately semantic. An `id` in a message route is a
 * message ID, not a thread ID, and an invite ID is not a group ID.
 */
function iarf_inventory_resolver( string $path, string $auth_class, string $resource_type ): string {
    $lower = strtolower( $path );
    if ( $auth_class === 'self' ) return 'current_actor';
    if ( $auth_class === 'service' ) return 'authenticated_service';

    if ( preg_match( '#^/free-library/v1/items/\(\?p<id>[^)]+\)/activity$#', $lower ) ) {
        return 'route_params:id';
    }

    if ( preg_match( '#^/iarf-lms/v1/courses/\(\?p<id>[^)]+\)(?:/|$)#', $lower ) ) {
        return 'course:id';
    }

    if ( preg_match( '#/courses?/\(\?p<id>[^)]+\)/(?:activity|enrollments)(?:/|$)#', $lower ) ) {
        return 'course:id';
    }

    if ( preg_match( '#^/pandatask/v1/boards/\\(\\?p<board_name>[^)]+\\)/activity$#', $lower ) ) return 'route_params:board_name';
    if ( preg_match( '#^/pandatask/v1/work-entries/\\(\\?p<id>[^)]+\\)$#', $lower ) ) return 'work_entry:id';

    if ( preg_match( '#/messages/thread-with/#', $lower ) ) return 'thread_participants:ids';
    if ( preg_match( '#/messages/thread/\(\?p<id>#', $lower ) ) return 'thread:id';
    if ( preg_match( '#/messages/\(\?p<id>#', $lower ) ) return 'message_to_thread:id';
    if ( preg_match( '#/messages$#', $lower ) ) return 'request_thread:id,recipients';
    if ( preg_match( '#/messages/(?:all|unread-count)$#', $lower ) ) return 'current_actor_threads';

    if ( preg_match( '#/group-pages/\(\?p<id>#', $lower ) ) return 'group_page_to_group:id';
    if ( preg_match( '#/groups/invites/\(\?p<id>#', $lower ) ) return 'group:id';
    if ( preg_match( '#/groups/\(\?p<id>[^)]+\)/topics/shared-thread$#', $lower ) ) {
        return 'group_topic:id,topic,topic_title,root_id';
    }
    if (
        $resource_type === 'meeting'
        && preg_match( '#^/iarf/v1/groups/\(\?p<id>[^)]+\)/meetings/\(\?p<meeting_id>[^)]+\)(?:/|$)#', $lower )
    ) {
        return 'meeting:meeting_id';
    }

    if ( preg_match( '#/activity/\(\?p<id>#', $lower ) ) return 'activity:id';
    if ( preg_match( '#/activity/(?:pin|subscribe)$#', $lower ) ) return 'request_activity:activity_id,id';
    if ( preg_match( '#/activity$#', $lower ) ) return 'request_activity:primary_item_id,item_id';

    if ( preg_match( '#/groups?/\(\?p<(?:id|group_id)>#', $lower, $match ) ) {
        return 'group:' . ( str_contains( $match[0], 'group_id' ) ? 'group_id' : 'id' );
    }

    if ( preg_match( '#/courses?/by-slug/\(\?p<slug>#', $lower ) ) return 'course_slug:slug';
    if ( preg_match( '#/courses?/\(\?p<id>#', $lower ) ) return 'course:id';
    if ( preg_match( '#/courses?$#', $lower ) ) return 'course_collection';

    if ( preg_match( '#/members/me/calendar/personal-events/\(\?p<id>#', $lower ) ) return 'personal_event:id';
    if ( preg_match( '#/events?/\(\?p<id>#', $lower ) ) return 'calendar_event:id';
    if ( preg_match( '#/events?$#', $lower ) ) return 'request_event:working_group_id,group_id';

    if ( preg_match( '#/rosters/items/\(\?p<id>#', $lower ) ) return 'roster_item_to_group:id';
    if ( preg_match( '#/rosters?/\(\?p<(?:id|roster_id)>#', $lower, $match ) ) {
        return 'roster_to_group:' . ( str_contains( $match[0], 'roster_id' ) ? 'roster_id' : 'id' );
    }
    if ( preg_match( '#/rosters/items$#', $lower ) ) return 'request_roster_to_group:roster_id';

    if ( preg_match( '#/polls?/\(\?p<id>#', $lower ) ) return 'poll:id';
    if ( preg_match( '#/polls?$#', $lower ) ) return 'request_poll:bp_group_id,group_id';

    if ( preg_match( '#/members?/\(\?p<slug>#', $lower ) ) return 'member_slug:slug';
    if ( preg_match( '#/(?:members?|users?)/\(\?p<id>#', $lower ) ) return 'member:id';

    if ( preg_match( '#/posts?/\(\?p<id>#', $lower ) ) return 'post:id';
    if ( preg_match( '#/posts?$#', $lower ) ) return 'post_collection';

    if ( preg_match_all( '/\\(\\?P<([a-zA-Z0-9_]+)>/', $path, $matches ) ) {
        return 'route_params:' . implode( ',', array_values( array_unique( $matches[1] ) ) );
    }

    return str_ends_with( $resource_type, '_collection' ) ? $resource_type : 'collection';
}

/**
 * Map HTTP semantics to the closed policy-action vocabulary.
 */
function iarf_inventory_action( array $route, string $resource_type ): string {
	if ( iarf_inventory_library_quick_filters_route( $route ) ) {
		return array( 'POST' ) === $route['methods'] ? 'manage' : 'list';
	}
    if ( iarf_inventory_meeting_draft_route( $route ) ) return 'manage';
    if ( ( iarf_inventory_course_cover_route_contract( $route )['kind'] ?? '' ) === 'upload_receiver' ) return 'create';
    $file_kind = iarf_inventory_file_lifecycle_kind( $route );
    if ( $file_kind !== '' ) return $file_kind === 'read' ? 'view' : 'edit';
    if ( iarf_inventory_is_epub_attachment( $route ) ) return 'edit';
    $methods = (array) $route['methods'];
    $path = strtolower( (string) $route['path'] );
    $callback = strtolower( (string) ( $route['callback'] ?? '' ) );
    if (
        (
            $path === '/pandatask/v1/boards/(?p<board_name>[\\w-]+)/statuses/(?p<key>[a-z0-9][a-z0-9-]{0,19})'
            && $callback === 'pandatask\\http\\rest\\v1\\taskstatusrouteregistrar::update_status'
        )
        || (
            $path === '/pandatask/v1/categories/(?p<id>\\d+)'
            && $callback === 'pandatask\\http\\rest\\v1\\categoryroutehandler::rename_category'
        )
    ) {
        return 'edit';
    }
    if ( in_array( 'DELETE', $methods, true ) ) return 'delete';
    if (
        array_intersect( $methods, [ 'POST', 'PUT', 'PATCH' ] )
        && preg_match( '#/(?:settings|config)(?:/|$)#', $path )
    ) {
        return 'manage';
    }
    if ( array_intersect( $methods, [ 'PUT', 'PATCH' ] ) ) return 'edit';
    if ( preg_match( '#/(?:filter-posts|search)(?:/|$)#', $path ) ) return 'list';
    if ( array_intersect( $methods, [ 'GET', 'HEAD' ] ) ) {
        return preg_match( '#/(?:\\(\\?P<[^>]+>[^)]+\\)|me|settings|config)$#i', $path ) ? 'view' : 'list';
    }
    if ( preg_match( '#/(?:like|reaction|react)(?:/|$)#', $path ) ) return 'react';
    if ( preg_match( '#/(?:join|enroll|accept|volunteer)(?:/|$)#', $path ) ) return 'join';
    if (
        in_array(
            $callback,
            [
                'iarf_activity_service::move_flatten_activity',
                'iarf_activity_service::set_activity_notify_all',
                'iarf_activity_service::set_activity_theme',
                'iarf_polls_controller::call_scheduler_poll_date',
                'iarf_lms_api_controller::update_enrollment',
                'iarf_member_service::admin_suspend_user',
                'iarf_member_service::admin_restore_user',
                'iarf_group_controller::reject_invite',
            ],
            true
        )
    ) {
        return $callback === 'iarf_group_controller::reject_invite' ? 'join' : 'manage';
    }
    if (
        in_array(
            $callback,
            [
                'iarf_activity_service::update_activity_content',
                'iarf_messaging_controller::update_message_content',
                'iarf_group_controller::update_page',
                'iarf_group_controller::restore_page',
                'iarf_group_controller::restore_page_revision',
            ],
            true
        )
    ) {
        return 'edit';
    }
    if ( preg_match( '#/(?:settings|config|reorder|approve|reject|finish|complete|close-year|retry|sync|reset|reschedule)(?:/|$)#', $path ) ) {
        return 'manage';
    }
    if ( preg_match( '#/(?:subject|move|rename|share|publish|transition|claim|leave)(?:/|$)#', $path ) ) {
        return 'edit';
    }
    return $resource_type === 'settings' ? 'manage' : 'create';
}

/**
 * Identify deliberate anonymous writes that remain protected by route-specific
 * validation, schema, rate limiting, or opaque capability tokens.
 */
function iarf_inventory_public_mutation( array $route, string $auth_class ): bool {
    if ( $auth_class !== 'public' || ! iarf_inventory_is_mutation( (array) $route['methods'] ) ) return false;
    if ( ( iarf_inventory_course_cover_route_contract( $route )['kind'] ?? '' ) === 'upload_receiver' ) return true;
    $path = strtolower( (string) $route['path'] );
    return (bool) preg_match(
        '#/(?:register|responses?|subscriptions?|reminders?|notifications?|contact|validate|track|feedback|session-end|filter-posts|unsubscribe)(?:/|$)#',
        $path
    );
}

function iarf_inventory_data_class( string $auth_class, string $path, bool $mutation, array $route = [] ): string {
    if ( iarf_inventory_meeting_draft_route( $route ) ) return 'relationship';
    if ( iarf_inventory_note_audience_contract( $route ) !== null ) return 'private';
    if ( preg_match( '#/(?:secret|credentials?|zoom-settings|vapid|oauth)#i', $path ) ) return 'secret';
    if ( $path === '/iarf/v1/email/unsubscribe' ) return 'private';
    if ( $path === '/pandatask/v1/tasks/(?P<id>\\d+)/private-note' ) return 'private';
    if ( preg_match( '#^/pandatask/v1/work-entries/\\(\\?P<id>[^)]+\\)$#i', $path ) ) return 'private';
    if ( $mutation && $auth_class === 'public' ) return 'private';
    // The token-authenticated iCalendar response can contain private group,
    // meeting, and course details even though its bearer URL is anonymously
    // retrievable by design.
    if ( str_starts_with( $path, '/iarf/v1/calendar/feed/' ) ) return 'private';
    // Global search is an anonymous-capable entrypoint, but its approved-viewer
    // projection may include messages and relationship-scoped resources. Route
    // data classes describe the most sensitive successful response, not merely
    // the least privileged actor that can call the route.
    if ( $path === '/iarf/v1/search' ) return 'private';
    // Member profile reads are public-capable, but their successful response is
    // viewer-sensitive and may contain self/admin account email plus a
    // visibility-scoped XProfile contact email.
    if ( preg_match( '#^/iarf/v1/members/\\(\\?P<slug>#', $path ) ) return 'private';
    // A reviewer reads an applicant's e-mail address and profile answers, so these routes are private, not administrator data.
    if ( iarf_inventory_sign_up_review_route( $route ) ) return 'private';
    // A report names the reporter and the reported member or content, and the queue is only for its handlers.
    if ( iarf_inventory_report_file_route( $route ) || iarf_inventory_report_handler_route( $route ) ) return 'private';
    return [
        'public'          => 'public',
        'approved_member' => 'member',
        'self'            => 'private',
        'relationship'    => 'relationship',
        'role_capability' => 'administrator',
        'service'         => 'private',
    ][ $auth_class ] ?? 'private';
}

function iarf_inventory_cache_policy(
    string $auth_class,
    string $path,
    array $methods,
    string $data_class,
    array $route = []
): string {
	if ( iarf_inventory_library_quick_filters_route( $route ) ) {
		return 'no-store';
	}
    if ( iarf_inventory_library_mcp_handler_account_route( $route ) || iarf_inventory_network_mcp_handler_account_route( $route ) ) return 'no-store';
    if ( iarf_inventory_meeting_draft_route( $route ) ) return 'no-store';
    if ( iarf_inventory_note_audience_contract( $route ) !== null ) return 'no-store';
    if ( iarf_inventory_is_mutation( $methods ) ) return 'no-store';
    // Checklist reads include the viewer-relative can_edit_checklist flag.
    if ( $path === '/pandatask/v1/tasks/(?P<id>\\d+)/checklist' ) return 'no-store';
    // Recurrence reads follow the checklist's no-store cache boundary.
    if ( $path === '/pandatask/v1/tasks/(?P<id>\\d+)/recurrence' ) return 'no-store';
    if ( $path === '/pandatask/v1/tasks/(?P<id>\\d+)/private-note' ) return 'no-store';
    if ( $path === '/iarf/v1/email/unsubscribe' ) return 'no-store';
    // Partner content has revocable Library visibility; settings contains
    // administrator-only pre-activation diagnostics. Neither is share-cacheable.
    if ( in_array( $path, [ '/iarf-lms/v1/settings', '/iarf-lms/v1/partner-learning' ], true ) ) return 'no-store';
    if ( $path === '/pandatask/v1/projects/(?P<id>\\d+)/flow-layout' ) return 'no-store';
    if ( in_array( $data_class, [ 'private', 'administrator', 'secret' ], true ) ) return 'no-store';
    if (
        preg_match( '#/(?:bookmarks|shared-profile|activity-polls|activity/pinned)(?:/|$)#i', $path )
        || preg_match( '#/iarf-polls/v1/(?:polls/|public/)#i', $path )
        || preg_match( '#^/(?:community-tour|free-library)/v1/.+#i', $path )
        || preg_match( '#^/iarf-lms/v1/courses(?:/|$)#i', $path )
        || preg_match( '#^/iarf-cal/v1/(?:events|groups)(?:/|$)#i', $path )
        || preg_match( '#/(?:assets?|media|reader)(?:/|$)#i', $path )
    ) {
        return 'no-store';
    }
    if ( preg_match( '#/(?:search)(?:/|$)#i', $path ) ) return 'no-store';
    if ( $auth_class !== 'public' ) return 'private';
    // Public member profiles include viewer-relative relationship controls.
    // Keep them out of shared caches even though the anonymous projection is
    // itself public.
    if ( preg_match( '#/members?/\(\?P<slug>#i', $path ) ) return 'private';
    if ( preg_match( '#/(?:token|download|protected(?:-media|-attachments)?|subscriptions?|notifications?)(?:/|$)#i', $path ) ) {
        return 'no-store';
    }
    return 'shared';
}

/**
 * A subgroup's parent link is approved, rejected or removed through routes named by the
 * subgroup. The parent group's administrator may decide these three requests, so the kernel
 * also reads the parent group (resolver group_parent). The service decides who may do what.
 */
function iarf_inventory_group_parent_request_contract( array $route ): ?array {
    if ( ( $route['namespace'] ?? null ) !== 'iarf/v1' ) {
        return null;
    }
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    $tuples = [
        [ [ 'POST' ], '/iarf/v1/groups/(?P<id>\\d+)/parents/(?P<parent_id>\\d+)/approve', 'IARF_Group_Controller::approve_parent' ],
        [ [ 'POST' ], '/iarf/v1/groups/(?P<id>\\d+)/parents/(?P<parent_id>\\d+)/reject', 'IARF_Group_Controller::remove_parent' ],
        [ [ 'DELETE' ], '/iarf/v1/groups/(?P<id>\\d+)/parents/(?P<parent_id>\\d+)', 'IARF_Group_Controller::remove_parent' ],
    ];
    foreach ( $tuples as [ $expected_methods, $path, $callback ] ) {
        if (
            $methods !== $expected_methods
            || ( $route['path'] ?? null ) !== $path
            || ( $route['callback'] ?? null ) !== $callback
            || ( $route['permission_callback'] ?? null ) !== 'is_user_logged_in'
        ) {
            continue;
        }
        return [
            'resource'            => [ 'type' => 'group', 'resolver' => 'group_parent:id,parent_id', 'scope' => 'parent_request' ],
            'classification_rule' => 'group-parent-request',
        ];
    }
    return null;
}

/**
 * Route-specific facts that cannot be inferred from HTTP grammar alone.
 */
function iarf_inventory_resource_scope( array $route ): string {
    if ( iarf_inventory_course_self_leave_contract( $route ) !== null ) return 'course_self_enrollment';
    if ( iarf_inventory_note_audience_contract( $route ) !== null ) return 'pandatask_note_audience';
    if ( ( iarf_inventory_course_cover_route_contract( $route )['kind'] ?? '' ) === 'course_management' ) return 'course_management';
    if ( ( iarf_inventory_course_translation_route_contract( $route )['kind'] ?? '' ) === 'course_management' ) return 'course_management';
    $callback = strtolower( (string) ( $route['callback'] ?? '' ) );
    $path = strtolower( (string) ( $route['path'] ?? '' ) );
    if ( preg_match( '#/privacy(?:/|$)#', $path ) ) {
        return 'account_lifecycle';
    }
    if ( preg_match( '#/members/me/calendar/personal-events(?:/|$)#', $path ) ) {
        return 'actor_private';
    }
    if ( $path === '/iarf/v1/members/me/meetings' ) {
        return 'planned_meetings';
    }
    if ( preg_match( '#^/pandatask/v1/work-entries/\\(\\?p<id>[^)]+\\)$#', $path ) ) {
        return 'entry_owner_or_administrator';
    }
    if ( iarf_inventory_is_meeting_delivery_route( $route ) ) {
        return 'meeting_exact';
    }
    if ( preg_match( '#^/iarf-lms/v1/courses/\(\?p<id>[^)]+\)/management(?:/|$)#', $path ) ) {
        return 'course_management';
    }
    if (
        preg_match(
            '#^/iarf-lms/v1/courses/\(\?p<id>[^)]+\)/(?:course-work|learning-record|learning-events|my-certificates|assessment-placements|attempts)(?:/|$)#',
            $path
        )
        || preg_match(
            '#^/iarf-lms/v1/courses/\(\?p<id>[^)]+\)/(?:syllabus/[^/]+|occurrences/[^/]+)/activities(?:/|$)#',
            $path
        )
    ) {
        return 'course_participant';
    }
    if ( $callback === 'iarf_lms_api_controller::get_course' ) {
        return 'course_overview';
    }
    if (
        in_array(
            $callback,
            [
                'iarf_lms_api_controller::download_attachment',
                'iarf_lms_api_controller::download_syllabus_file',
            ],
            true
        )
    ) {
        return 'course_content';
    }
    return in_array(
        $callback,
        [
            'iarf_lms_api_controller::get_enrollments',
            'iarf_lms_api_controller::get_course_activity',
            'iarf_lms_api_controller::update_progress',
        ],
        true
    ) ? 'course_participant' : '';
}

function iarf_inventory_projection_override( array $route, string $projection ): string {
    $note_contract = iarf_inventory_note_audience_contract( $route );
    if ( $note_contract !== null ) return $note_contract['projection'];

    if (
        $projection === 'member.self'
        && ( $route['namespace'] ?? null ) === 'pandatask/v1'
        && str_starts_with( (string) ( $route['path'] ?? '' ), '/pandatask/v1/users/me/' )
    ) {
        return 'pandatask.self';
    }

    $callback = strtolower( (string) ( $route['callback'] ?? '' ) );
    $permission = strtolower( (string) ( $route['permission_callback'] ?? '' ) );
    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    sort( $methods, SORT_STRING );
    if (
        ( $route['namespace'] ?? null ) === 'iarf/v1'
        && ( $route['path'] ?? null ) === '/iarf/v1/members/(?P<id>\\d+)/account'
        && $permission === 'iarf_member_controller::is_me_or_admin'
        && (
            ( $methods === [ 'GET' ] && $callback === 'iarf_member_controller::get_member_account' )
            || ( $methods === [ 'POST' ] && $callback === 'iarf_member_controller::update_member_account' )
        )
    ) {
        return 'account_credentials.self';
    }
    if (
        ( $route['namespace'] ?? null ) === 'iarf/v1'
        && ( $route['path'] ?? null ) === '/iarf/v1/members/(?P<id>\\d+)/profile'
        && $methods === [ 'POST' ]
        && $callback === 'iarf_member_controller::update_member_profile'
        && $permission === 'iarf_member_controller::is_me_or_admin'
    ) {
        return 'profile_save.self';
    }
    if (
        ( $route['namespace'] ?? null ) === 'iarf/v1'
        && ( $route['path'] ?? null ) === '/iarf/v1/members/me/notifications'
        && $permission === 'closure'
        && (
            ( $methods === [ 'GET' ] && $callback === 'iarf_member_controller::get_notification_prefs' )
            || ( $methods === [ 'POST' ] && $callback === 'iarf_member_controller::update_notification_prefs' )
        )
    ) {
        return 'notification_preferences.self';
    }
    // The device time-zone write answers { timezone, changed }; the member
    // projections would reduce that to an empty object.
    if (
        ( $route['namespace'] ?? null ) === 'iarf/v1'
        && ( $route['path'] ?? null ) === '/iarf/v1/members/me/device-timezone'
        && $methods === [ 'POST' ]
        && $callback === 'iarf_member_controller::update_device_timezone'
        && $permission === 'iarf_member_controller::can_update_device_timezone'
    ) {
        return 'generic.self';
    }
    if (
        ( $route['namespace'] ?? null ) === 'free-library/v1'
        && ( $route['path'] ?? null ) === '/free-library/v1/users/me/settings'
        && $permission === 'free_library_rest_users_controller::check_logged_in'
        && (
            ( $methods === [ 'GET' ] && $callback === 'free_library_rest_users_controller::get_settings' )
            || ( $methods === [ 'POST' ] && $callback === 'free_library_rest_users_controller::update_settings' )
        )
    ) {
        return 'library_profile.self';
    }

    $library_settings_routes = [
        'GET|/free-library/v1/settings|free_library_rest_settings_controller::get_settings',
        'POST|/free-library/v1/settings|free_library_rest_settings_controller::update_settings',
        'POST|/free-library/v1/settings/google|free_library_rest_settings_controller::google_action',
        'POST|/free-library/v1/settings/encryption-key|free_library_rest_settings_controller::encryption_key_action',
    ];
    $settings_route_key = implode( ',', $methods ) . '|' . strtolower( (string) ( $route['path'] ?? '' ) ) . '|' . $callback;
    if (
        $permission === 'free_library_rest_settings_controller::permissions_check'
        && in_array( $settings_route_key, $library_settings_routes, true )
    ) {
        return 'library_settings.administrator';
    }
    if ( $callback === 'iarf_search_rest::perform_search' ) {
        return 'search.viewer';
    }
    if ( $callback === 'free_library_rest_users_controller::get_user_bookmarks' ) {
        return 'library_bookmarks.public';
    }
    if ( $callback === 'iarf_member_controller::get_full_profile' ) {
        return 'member.viewer';
    }
    // Last, so the exact rules above (notification preferences, device time zone) win.
    // Workspace routes under members/me (meetings, invitations, group order) and the
    // community tour's users/me answer their own shapes, not a member profile: the
    // member projections keep only profile keys and returned [] for every list
    // (the profile Meetings tab, personal and shared meetings). The handlers are
    // scoped to the current actor, so the reply passes through as device-timezone's does.
    if (
        $projection === 'member.self'
        && (
            str_starts_with( (string) ( $route['path'] ?? '' ), '/iarf/v1/members/me/' )
            || str_starts_with( (string) ( $route['path'] ?? '' ), '/community-tour/v1/users/me/' )
        )
    ) {
        return 'generic.self';
    }
    return $projection;
}

function iarf_inventory_rate_policy( string $auth_class, array $methods, string $path ): string {
    if ( $auth_class === 'service' ) return 'service-authenticated';
    if ( $path === '/iarf-cal/v1/subscriptions/reconciliation' ) return 'administrator-read';
    if (
        str_contains( strtolower( $path ), 'download' )
        || str_starts_with( strtolower( $path ), '/iarf/v1/calendar/feed/' )
    ) return 'bounded-download';
    if ( $path === '/postlib25/v1/filter-posts' ) return 'public-read';
    $kind = iarf_inventory_is_mutation( $methods ) ? 'write' : 'read';
    return [
        'public'          => 'public-' . $kind,
        'approved_member' => 'member-' . $kind,
        'self'            => 'self-' . $kind,
        'relationship'    => 'relationship-' . $kind,
        'role_capability' => 'administrator-' . $kind,
    ][ $auth_class ] ?? 'deny';
}

function iarf_inventory_idempotency( array $methods, string $path, string $auth_class, array $route = [] ): string {
    if (
        $methods === [ 'POST' ]
        && $path === '/iarf/v1/register'
        && ( $route['callback'] ?? null ) === 'IARF_Member_Controller::register_user'
        && ( $route['permission_callback'] ?? null ) === '__return_true'
    ) return 'caller-stable-key';
    if ( iarf_inventory_meeting_draft_route( $route ) ) {
        $callback = strtolower( (string) ( $route['callback'] ?? '' ) );
        if ( in_array( $callback, [ 'iarf_meeting_drafts_controller::publish_draft', 'iarf_meeting_drafts_controller::create_document' ], true ) ) {
            return 'required-caller-key-and-concurrency-token';
        }
        if ( in_array( $callback, [
            'iarf_meeting_drafts_controller::update_draft',
            'iarf_meeting_drafts_controller::delete_draft',
            'iarf_meeting_drafts_controller::preview_publication',
        ], true ) ) {
            return 'required-concurrency-token';
        }
        // Retry accepts caller idempotency and expected-revision values only
        // optionally, so do not claim either is a route precondition.
        if ( $callback === 'iarf_meeting_drafts_controller::retry_publication' ) return 'not-declared';
        if ( $callback === 'iarf_meeting_drafts_controller::resolve_publication' ) return 'not-declared';
    }
    $note_contract = iarf_inventory_note_audience_contract( $route );
    if ( $note_contract !== null ) return $note_contract['idempotency'];
    $course_cover_contract = iarf_inventory_course_cover_route_contract( $route );
    if ( isset( $course_cover_contract['idempotency'] ) ) return $course_cover_contract['idempotency'];
    $translation_contract = iarf_inventory_course_translation_route_contract( $route );
    if ( isset( $translation_contract['idempotency'] ) ) return $translation_contract['idempotency'];
    if ( ! iarf_inventory_is_mutation( $methods ) ) return 'safe';
    if ( iarf_inventory_is_epub_attachment( $route ) || iarf_inventory_file_lifecycle_kind( $route ) === 'write' ) return 'required-caller-key-and-concurrency-token';
    if ( $path === '/pandatask/v1/boards/(?P<board_name>[\\w-]+)/statuses/(?P<key>[a-z0-9][a-z0-9-]{0,19})' ) {
        return 'required-concurrency-token';
    }
    if ( $path === '/pandatask/v1/boards/(?P<board_name>[\\w-]+)/categories/defaults' ) {
        return 'idempotent-upsert';
    }
    if ( $path === '/pandatask/v1/tasks/(?P<id>\\d+)/private-note' ) return 'required-concurrency-token';
    // This administrator-only lookup intentionally uses POST so the recipient
    // address is carried in a private JSON body rather than logs/history URLs.
    // It has no side effects and is safe to repeat.
    if ( $path === '/iarf-cal/v1/subscriptions/reconciliation' ) return 'safe-read-post';
    // Reapplying the same complete settings tree or merge patch converges on
    // the same state. A transport test is intentionally different: it sends a
    // real message and is bounded by the administrator rate limit, not by a
    // fictitious idempotency key that neither controller nor frontend accepts.
    if ( preg_match( '#^/iarf/v1/admin/email/settings/?$#i', $path ) ) return 'idempotent-state-write';
    if ( preg_match( '#^/iarf/v1/admin/email/test/?$#i', $path ) ) return 'non-idempotent-rate-limited';
    if ( $auth_class === 'service' ) return 'required-provider-or-source-id';
    if ( $path === '/iarf/v1/admin/zoom/meetings' ) return 'required-caller-key';
    if ( $path === '/iarf/v1/members/me/personal-meetings' && in_array( 'POST', $methods, true ) ) {
        return 'caller-key-required-for-zoom';
    }
    if ( $path === '/iarf/v1/email/unsubscribe' ) return 'idempotent-token';
    if ( $path === '/iarf/v1/members/me/calendar/export' ) return 'safe-export';
    if ( $path === '/iarf/v1/members/me/calendar/feed' ) {
        return in_array( 'DELETE', $methods, true ) ? 'idempotent-delete' : 'idempotent-upsert';
    }
    if ( $path === '/iarf/v1/members/me/calendar/preferences' ) {
        return 'required-concurrency-token';
    }
    if ( $path === '/iarf/v1/members/me/calendar/reminders' ) {
        return 'idempotent-upsert';
    }
    if ( $path === '/iarf/v1/members/me/calendar/personal-events' ) {
        return in_array( 'POST', $methods, true ) ? 'required-caller-key' : 'safe-read-post';
    }
    if ( preg_match( '#^/iarf/v1/members/me/calendar/personal-events/\(\?P<id>[^)]+\)$#i', $path ) ) {
        return 'required-concurrency-token';
    }
    if ( preg_match( '#^/iarf/v1/members/me/calendar/reminders/\(\?P<reminder_id>[^)]+\)$#', $path ) ) {
        return 'idempotent-delete';
    }
    if (
        preg_match( '#/(?:browser-)?preview/?$#i', $path )
        || preg_match( '#/decision-preview/?$#i', $path )
    ) {
        return 'safe-preview';
    }
    if (
        in_array( 'POST', $methods, true )
        && (
            preg_match( '#^/iarf/v1/(?:media|editorial)/image-import/?$#i', $path )
            || preg_match( '#^/postlib25/v1/digest/items/?$#i', $path )
        )
    ) {
        return 'required-caller-key';
    }
    if ( in_array( 'POST', $methods, true ) && preg_match( '#^/iarf/v1/volunteer/listings/?$#i', $path ) ) {
        return 'required-caller-key-on-create-or-concurrency-token-on-update';
    }
    if ( preg_match( '#^/iarf-lms/v1/courses/[^/]+/image-import/?$#i', $path ) ) {
        return 'caller-or-server-derived-source-key-and-concurrency-token-when-attaching';
    }
    if (
        preg_match( '#^/iarf/v1/membership-applications/[^/]+/?$#i', $path )
        || preg_match( '#^/iarf/v1/volunteer/listings/[^/]+/?$#i', $path )
        || preg_match( '#^/iarf/v1/volunteer/config/?$#i', $path )
        || preg_match( '#^/postlib25/v1/digest/items/[^/]+/?$#i', $path )
        || preg_match( '#^/postlib25/v1/digest/sources/[^/]+/logo/?$#i', $path )
    ) {
        return 'required-concurrency-token';
    }
    if ( preg_match( '#^/postlib25/v1/digest/items/[^/]+/publication/?$#i', $path ) ) {
        return 'required-concurrency-token-optional-caller-key';
    }
    if ( preg_match( '#^/iarf/v1/activity/\\(\\?P<id>[^)]+\\)/notify-all$#', $path ) ) return 'idempotent-set';
    if ( preg_match( '#/(?:retry|sync|complete|claim|reconcile)(?:/|$)#i', $path ) ) return 'required';
    return 'not-declared';
}

function iarf_inventory_projection( string $resource_type, string $auth_class ): string {
    $suffix = [
        'public'          => 'public',
        'approved_member' => 'member',
        'self'            => 'self',
        'relationship'    => 'relationship',
        'role_capability' => 'administrator',
        'service'         => 'service',
    ][ $auth_class ] ?? 'private';
    return $resource_type . '.' . $suffix;
}

$entries = [];
$seen_identities = [];
foreach ( $source['routes'] as $route ) {
    $namespace = is_array( $route ) ? (string) ( $route['namespace'] ?? '' ) : '';
    if ( ! in_array( $namespace, $managed_namespaces, true ) ) {
        if ( ! IARF_Route_Policy_Inventory::covers_namespace( $site_namespaces, $namespace ) ) {
            continue;
        }
        // The first rows of a new namespace are owned by its name, until the site writes another owner.
        $route['site_owner'] = $site_owners[ $namespace ] ?? explode( '/', $namespace )[0];
    }

    $methods = array_values( array_unique( array_map( 'strtoupper', (array) ( $route['methods'] ?? [] ) ) ) );
    $methods = iarf_inventory_canonical_methods( $route, $methods );
    sort( $methods, SORT_STRING );
    if ( $methods === [] ) continue;
    $route['methods'] = $methods;

    $translation_contract = iarf_inventory_activity_translation_contract( $route ) ?? iarf_inventory_event_translation_contract( $route );
    $translation_path = (string) ( $route['path'] ?? '' );
    if ( $translation_contract === null && (
        ( ( $route['namespace'] ?? '' ) === 'iarf/v1'
            && ( $translation_path === '/iarf/v1/translations' || str_starts_with( $translation_path, '/iarf/v1/translations/' ) ) )
        || str_starts_with( (string) ( $route['callback'] ?? '' ), 'IARF_Translation_Controller::' )
        || str_starts_with( (string) ( $route['permission_callback'] ?? '' ), 'IARF_Translation_Controller::' )
        || str_starts_with( (string) ( $route['callback'] ?? '' ), 'IARF_Event_Translation_Controller::' )
        || str_starts_with( (string) ( $route['permission_callback'] ?? '' ), 'IARF_Event_Translation_Controller::' )
    ) ) {
        fwrite( STDERR, "Unreviewed activity translation route registration; exact identity review is required.\n" );
        exit( 1 );
    }

    $group_contacts_contract = iarf_inventory_group_contacts_contract( $route );
    if ( $group_contacts_contract === null && iarf_inventory_is_group_contacts_route( $route ) ) {
        fwrite( STDERR, "Unreviewed group contacts route registration; add its exact tuple to iarf_inventory_group_contacts_routes().\n" );
        exit( 1 );
    }
    $group_contacts_admin_contract = iarf_inventory_group_contacts_admin_contract( $route );
    if ( $group_contacts_admin_contract === null && iarf_inventory_is_group_contacts_admin_route( $route ) ) {
        fwrite( STDERR, "Unreviewed group contacts admin route registration; add its exact tuple to iarf_inventory_group_contacts_admin_routes().\n" );
        exit( 1 );
    }

    [ $auth_class, $classification_rule ] = iarf_inventory_auth( $route );
    $path = (string) $route['path'];
    $resource_type = iarf_inventory_resource_type( $path, $route );
    $resolver = iarf_inventory_resolver( $path, $auth_class, $resource_type );
    if (
        in_array( $resolver, [ 'collection', 'course_collection', 'post_collection' ], true )
        && ! str_ends_with( $resource_type, '_collection' )
        && ! iarf_inventory_library_mcp_handler_account_route( $route )
        && ! iarf_inventory_network_mcp_handler_account_route( $route )
    ) {
        $resource_type .= '_collection';
    }
    $mutation = iarf_inventory_is_mutation( $methods );
    $public_mutation = iarf_inventory_public_mutation( $route, $auth_class );
    $data_class = iarf_inventory_data_class( $auth_class, $path, $mutation, $route );
    $permission_model = iarf_inventory_permission_model( $route, $auth_class );
    $action = iarf_inventory_action( $route, $resource_type );
    $projection = iarf_inventory_projection_override(
        $route,
        iarf_inventory_projection( $resource_type, $auth_class )
    );
    $resource_scope = iarf_inventory_resource_scope( $route );

    $required_capability = null;
    if ( $auth_class === 'role_capability' ) {
        $permission = strtolower( (string) $route['permission_callback'] );
        $callback = strtolower( (string) $route['callback'] );
        $known_administrator_callbacks = [
            'community_tour_tour_controller::get_settings',
            'community_tour_tour_controller::update_settings',
            'community_tour_tour_controller::get_wp_pages',
            'community_tour_tour_controller::create_tour',
            'community_tour_tour_controller::search_bp_groups',
            'community_tour_tour_controller::delete_tour',
            'community_tour_tour_controller::export_tour',
            'community_tour_tour_controller::import_tour',
            'community_tour_upload_controller::register_openverse',
            'iarf_lms_api_controller::update_content_language',
            'iarf_lms_api_controller::update_settings',
        ];
        $known_editor_callbacks = [
            'community_tour_tour_controller::get_tours',
            'community_tour_tour_controller::generate_single_leg',
        ];
        $known_editor_permissions = [
            'postlib25_digest_controller::can_edit_digest',
            'postlib25_digest_controller::can_create_item',
            'postlib25_digest_controller::can_read_item',
            'postlib25_digest_controller::can_edit_item',
            'postlib25_digest_controller::can_delete_item',
            'postlib25_digest_controller::can_manage_source_logo',
        ];
        $known_publisher_permissions = [
            'postlib25_digest_controller::can_publish_item',
        ];
		if (
			'catalogue-editor-capability' === $classification_rule
			&& in_array( $permission, array( 'free_library_rest_items_controller::catalogue_write_permissions_check', 'free_library_rest_quick_filters_controller::permissions_check' ), true )
		) {
			$required_capability = 'edit_others_posts';
		} elseif ( 'free_library_rest_highlights_controller::highlights_permissions_check' === $permission ) {
			$required_capability = 'edit_others_posts';
        } elseif ( iarf_inventory_sign_up_review_route( $route ) ) {
            $required_capability = 'iarf_review_sign_ups';
        } elseif ( iarf_inventory_report_handler_route( $route ) ) {
            $required_capability = 'iarf_handle_reports';
        } elseif ( in_array( $callback, $known_administrator_callbacks, true ) ) {
            $required_capability = 'manage_options';
        } elseif ( in_array( $permission, $known_publisher_permissions, true ) ) {
            $required_capability = 'publish_posts';
        } elseif (
            in_array( $callback, $known_editor_callbacks, true )
            || in_array( $permission, $known_editor_permissions, true )
        ) {
            $required_capability = 'edit_posts';
        } elseif (
            $permission === 'iarf_image_import_controller::can_import_editorial'
            || preg_match( '#^/iarf/v1/editorial/image-import(?:/|$)#i', $path )
        ) {
            $required_capability = 'upload_files';
        } else {
            $required_capability = (
                str_contains( strtolower( $path ), '/admin/' )
                || str_contains( $permission, 'manage_options' )
                || str_contains( $permission, 'checkadmin' )
                || str_contains( $permission, 'check_admin' )
                || $permission === 'free_library_rest_setup_controller::permissions_check'
                || $permission === 'free_library_rest_settings_controller::permissions_check'
                || $permission === 'free_library_rest_catalogue_export_controller::permissions_check'
                || str_contains( $permission, 'iarf_membership_rest_controller::permissions_check' )
                || str_contains( $permission, 'mcp_server::check_permission' )
                    ? 'manage_options'
                    : 'route_permission'
            );
        }
    }

    $service_scope = null;
    if ( $auth_class === 'service' ) {
        if ( str_contains( $path, '/v1/socket/' ) ) $service_scope = 'socket_authorize';
        elseif ( str_contains( $path, 'inbound-reply' ) ) $service_scope = 'inbound_email';
        elseif ( str_contains( $path, 'email/provider-events' ) ) $service_scope = 'email_provider_events';
        elseif ( str_contains( $path, 'zoom' ) ) $service_scope = 'zoom_webhook';
        else $service_scope = 'document_sync';
    }

    $identity_material = implode( '|', [
        (string) $route['namespace'],
        implode( ',', $methods ),
        $path,
        (string) $route['callback'],
    ] );
    if ( isset( $seen_identities[ $identity_material ] ) ) {
        fwrite( STDERR, "Duplicate route identity in export; refresh the runtime inventory before generating policy.\n" );
        exit( 1 );
    }
    $seen_identities[ $identity_material ] = true;
    $entry = [
        'id'                  => substr( hash( 'sha256', $identity_material ), 0, 20 ),
        'owner'               => iarf_inventory_owner( $route ),
        'namespace'           => (string) $route['namespace'],
        'methods'             => $methods,
        'path'                => $path,
        'callback'            => (string) $route['callback'],
        'permission_callback' => (string) $route['permission_callback'],
        'permission_model'    => $permission_model,
        'auth_class'          => $auth_class,
        'resource'            => [
            'type'     => $resource_type,
            'resolver' => $resolver,
            'scope'    => $resource_scope,
        ],
        'action'              => $action,
        'data_class'          => $data_class,
        'projection'          => $projection,
        'cache_policy'        => iarf_inventory_file_lifecycle_kind( $route ) === 'read' ? 'no-store' : iarf_inventory_cache_policy( $auth_class, $path, $methods, $data_class, $route ),
        'rate_policy'         => iarf_inventory_rate_policy( $auth_class, $methods, $path ),
        'idempotency'         => iarf_inventory_idempotency( $methods, $path, $auth_class, $route ),
        'schema'              => [
            'source'   => 'registered_args',
            'request'  => (array) ( $route['args'] ?? ( $route['schema']['request'] ?? [] ) ),
            'response' => 'projection:' . $projection,
        ],
        'classification_rule' => $classification_rule,
        'public_mutation'      => $public_mutation,
        'required_capability'  => $required_capability,
        'service_scope'        => $service_scope,
    ];

    $semantic_override = $site_contracts[ iarf_inventory_registration( $route ) ]
        ?? $translation_contract
        ?? $group_contacts_contract
        ?? $group_contacts_admin_contract
        ?? iarf_profile_route_policy_contract( $route )
		?? iarf_inventory_library_account_route_contract( $route )
		?? iarf_inventory_member_collection_write_contract( $route )
		?? iarf_inventory_course_participant_write_contract( $route )
        ?? iarf_inventory_library_delegated_upload_contract( $route )
        ?? iarf_inventory_course_self_leave_contract( $route )
        ?? iarf_inventory_course_share_link_contract( $route )
        ?? iarf_inventory_postlibrary_thumbnail_contract( $route )
        ?? iarf_inventory_postlibrary_card_contract( $route )
        ?? iarf_inventory_worship_series_preview_contract( $route )
        ?? iarf_inventory_worship_series_revision_contract( $route )
        ?? iarf_inventory_pandatask_work_area_contract( $route )
        ?? iarf_inventory_group_parent_request_contract( $route )
        ?? iarf_reviewed_route_policy_contract( $route );
    if ( $semantic_override !== null ) {
        $entry = array_replace( $entry, $semantic_override );
        // Keep registered request arguments intact; only the response projection follows the
        // exact reviewed semantic contract selected above.
        $entry['schema']['response'] = 'projection:' . $entry['projection'];
    }
    $entries[] = $entry;
}

usort(
    $entries,
    static fn( array $left, array $right ): int =>
        [ $left['namespace'], $left['path'], implode( ',', $left['methods'] ), $left['callback'] ]
        <=>
        [ $right['namespace'], $right['path'], implode( ',', $right['methods'] ), $right['callback'] ]
);

// The inventory file holds the Network's own rows. Rows of other owners are written, when a second path is
// given, as the rows the site supplies through the iarf_route_policy_entries filter.
$network_entries = [];
$companion_entries = [];
foreach ( $entries as $entry ) {
    if ( $entry['owner'] === 'iarf_network' ) {
        $network_entries[] = $entry;
    } else {
        $companion_entries[] = $entry;
    }
}
if ( $companion_path !== '' ) {
    if ( file_put_contents( $companion_path, route_policy_companion_render( $companion_entries ) ) === false ) {
        fwrite( STDERR, "The companion rows could not be written to {$companion_path}.\n" );
        exit( 1 );
    }
}

$output = [
    'schema_version'     => 1,
    'policy_version'     => $policy_version,
    'source_environment' => $source_environment !== '' ? $source_environment : 'example.org',
    'managed_namespaces' => $managed_namespaces,
    'route_count'        => count( $network_entries ),
    'routes'             => $network_entries,
];

echo json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
