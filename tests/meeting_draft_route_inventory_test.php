<?php
/** Native meeting-draft schemas and reviewed route-policy agreement. */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) exit( 1 );

define( 'ABSPATH', __DIR__ . '/' );
$root = dirname( __DIR__ );
$GLOBALS['meeting_draft_inventory_registrations'] = [];

class WP_Error {
    public function __construct( $code = '', $message = '', $data = null ) {}
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {}
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['meeting_draft_inventory_registrations'][] = [ $namespace, $route, $definition ];
}

class IARF_Meeting_Draft_Service {}
class IARF_Meeting_Draft_Publication_Service {}
class IARF_Meetings_Service {}

require_once $root . '/ops/route-inventory-schema.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-meeting-draft-contract.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/api/class-meeting-drafts-controller.php';
require_once $root . '/wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php';

( new IARF_Meeting_Drafts_Controller( new IARF_Meeting_Draft_Service(), new IARF_Meeting_Draft_Publication_Service() ) )->register_routes();
( new IARF_Meetings_Controller( new IARF_Meetings_Service() ) )->register_routes();

function meeting_draft_inventory_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['meeting_draft_inventory_assertions'] = ( $GLOBALS['meeting_draft_inventory_assertions'] ?? 0 ) + 1;
}

function meeting_draft_inventory_callback_name( $callback ): string {
    if ( is_array( $callback ) && count( $callback ) === 2 ) {
        $owner = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
        return $owner . '::' . (string) $callback[1];
    }
    return is_string( $callback ) ? $callback : 'closure';
}

function meeting_draft_inventory_schema( array $schema ): array {
    $allowed = [
        'type', 'enum', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern', 'format',
        'nullable', 'minItems', 'maxItems', 'items', 'properties', 'oneOf', 'additionalProperties',
    ];
    $result = [];
    foreach ( $allowed as $key ) {
        if ( ! array_key_exists( $key, $schema ) ) continue;
        if ( 'items' === $key && is_array( $schema[ $key ] ) ) {
            $result[ $key ] = meeting_draft_inventory_schema( $schema[ $key ] );
        } elseif ( 'properties' === $key && is_array( $schema[ $key ] ) ) {
            $result[ $key ] = [];
            foreach ( $schema[ $key ] as $name => $property ) {
                $result[ $key ][ $name ] = meeting_draft_inventory_schema( $property );
            }
            ksort( $result[ $key ] );
        } elseif ( 'oneOf' === $key && is_array( $schema[ $key ] ) ) {
            $result[ $key ] = array_map( 'meeting_draft_inventory_schema', $schema[ $key ] );
        } else {
            $result[ $key ] = $schema[ $key ];
        }
    }
    ksort( $result );
    return $result;
}

function meeting_draft_inventory_args( $args ): array {
    if ( ! is_array( $args ) ) return [];
    // The runtime exporter's own compactor fixes the key order the reviewed inventory carries.
    $result = [];
    foreach ( $args as $name => $property ) {
        $result[ (string) $name ] = iarf_inventory_compact_argument_schema( $property );
    }
    ksort( $result, SORT_STRING );
    return $result;
}

function meeting_draft_inventory_routes(): array {
    $routes = [];
    foreach ( $GLOBALS['meeting_draft_inventory_registrations'] as [ $namespace, $path, $definitions ] ) {
        foreach ( array_is_list( $definitions ) ? $definitions : [ $definitions ] as $definition ) {
            $callback = meeting_draft_inventory_callback_name( $definition['callback'] ?? null );
            $is_draft = str_starts_with( $callback, 'IARF_Meeting_Drafts_Controller::' );
            $is_audience_route = in_array( $callback, [
                'IARF_Meetings_Controller::create_meeting',
                'IARF_Meetings_Controller::update_meeting',
                'IARF_Meetings_Controller::replace_participants',
            ], true );
            if ( ! $is_draft && ! $is_audience_route ) continue;

            $route_path = '/' . $namespace . $path;
            $routes[] = [
                'namespace' => $namespace,
                'path' => $route_path,
                'methods' => array_values( array_map( 'strtoupper', (array) ( $definition['methods'] ?? [] ) ) ),
                'callback' => $callback,
                'permission_callback' => meeting_draft_inventory_callback_name( $definition['permission_callback'] ?? null ),
                'args' => meeting_draft_inventory_args( $definition['args'] ?? [] ),
            ];
        }
    }
    return $routes;
}

$routes = meeting_draft_inventory_routes();
if ( in_array( '--export', $argv, true ) ) {
    echo json_encode( [ 'routes' => $routes ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
    exit;
}

$write_properties = IARF_Meeting_Drafts_Controller::write_properties();
$defaults = IARF_Meeting_Draft_Contract::defaults();
meeting_draft_inventory_assert( array_keys( $write_properties ) === [ ...array_keys( $defaults ), 'repeat' ], 'draft write schema covers every contract default field in order, and the repeat that only some drafts have' );
meeting_draft_inventory_assert( empty( $write_properties['title']['required'] ), 'draft title remains optional for incomplete saves' );
meeting_draft_inventory_assert( in_array( 'null', (array) ( $write_properties['start_at']['type'] ?? [] ), true ), 'start_at is nullable' );
meeting_draft_inventory_assert( ! isset( $write_properties['participant_user_ids']['minItems'] ), 'participant list may be empty' );
meeting_draft_inventory_assert( ! isset( $write_properties['artifacts']['minItems'] ), 'artifact list may be empty' );
meeting_draft_inventory_assert( ! isset( $write_properties['poll']['properties']['poll_options']['minItems'] ), 'poll option list may be empty while a draft is incomplete' );

foreach ( [
    'schedule_mode' => [ 'undecided', 'date', 'poll' ],
    'notification_audience' => [ 'group', 'selected' ],
] as $field => $values ) {
    meeting_draft_inventory_assert( ( $write_properties[ $field ]['enum'] ?? null ) === $values, $field . ' schema enum matches the draft contract' );
    foreach ( $values as $value ) {
        $normalized = IARF_Meeting_Draft_Contract::normalize( [ $field => $value ] );
        meeting_draft_inventory_assert( is_array( $normalized ) && $normalized[ $field ] === $value, $field . ' contract accepts schema value ' . $value );
    }
}

$draft_fields = array_keys( $write_properties );
$draft_callbacks = array_values( array_unique( array_map( static fn( $route ) => $route['callback'], array_filter(
    $routes,
    static fn( $route ) => str_starts_with( $route['callback'], 'IARF_Meeting_Drafts_Controller::' )
) ) ) );
meeting_draft_inventory_assert( count( $draft_callbacks ) === 11, 'all eleven draft endpoint callbacks are registered' );

$export_file = tempnam( sys_get_temp_dir(), 'iarf-meeting-drafts-' );
meeting_draft_inventory_assert( false !== $export_file, 'temporary route export file can be created' );
file_put_contents( $export_file, json_encode( [ 'routes' => $routes ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) );
$command = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $export_file );
$generated_json = shell_exec( $command );
unlink( $export_file );
$generated = is_string( $generated_json ) ? json_decode( $generated_json, true ) : null;
meeting_draft_inventory_assert( is_array( $generated ) && is_array( $generated['routes'] ?? null ), 'route-policy generator accepts controller registrations' );

$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$inventory = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
meeting_draft_inventory_assert( preg_match( '/^\d{4}-\d{2}-\d{2}\.\d+$/D', $inventory['policy_version'] ) === 1, 'reviewed inventory policy version is current' );
meeting_draft_inventory_assert( $inventory['route_count'] === count( $inventory['routes'] ), 'route_count matches reviewed entries' );

$identity = static fn( array $route ): string => substr( hash( 'sha256', implode( '|', [
    (string) $route['namespace'],
    implode( ',', (array) $route['methods'] ),
    (string) $route['path'],
    (string) $route['callback'],
] ) ), 0, 20 );
$registered_draft_routes = 0;
foreach ( $generated['routes'] as $generated_route ) {
    $matches = array_values( array_filter( $inventory['routes'], static fn( $entry ) => $entry['id'] === $identity( $generated_route ) ) );
    meeting_draft_inventory_assert( count( $matches ) === 1, 'generated registration has exactly one reviewed policy: ' . $generated_route['path'] );
    $entry = $matches[0];
    if ( str_starts_with( $generated_route['callback'], 'IARF_Meeting_Drafts_Controller::' ) ) {
        meeting_draft_inventory_assert( $entry === $generated_route, 'reviewed policy agrees with generator output: ' . $generated_route['path'] );
    } else {
        $changed_arguments = [ 'notification_audience' ];
        if ( 'IARF_Meetings_Controller::create_meeting' === $generated_route['callback'] ) {
            $changed_arguments[] = 'notification_subject';
        }
        foreach ( $changed_arguments as $argument ) {
            meeting_draft_inventory_assert(
                ( $entry['schema']['request'][ $argument ] ?? null ) === ( $generated_route['schema']['request'][ $argument ] ?? null ),
                'meeting request schema matches the current registration for ' . $argument . ': ' . $generated_route['path']
            );
        }
        $expected_action = 'IARF_Meetings_Controller::create_meeting' === $generated_route['callback'] ? 'create' : 'edit';
        foreach ( [
            'auth_class' => 'relationship',
            'permission_model' => 'resource',
            'resource' => [ 'type' => 'group', 'resolver' => 'group:id', 'scope' => '' ],
            'action' => $expected_action,
            'data_class' => 'relationship',
            'projection' => 'group.relationship',
            'cache_policy' => 'no-store',
            'rate_policy' => 'relationship-write',
            'classification_rule' => 'resource-relationship',
        ] as $key => $expected ) {
            meeting_draft_inventory_assert( $entry[ $key ] === $expected, 'existing meeting route policy remains unchanged: ' . $generated_route['path'] . ' ' . $key );
        }
    }
    if ( ! str_starts_with( $generated_route['callback'], 'IARF_Meeting_Drafts_Controller::' ) ) continue;
    $registered_draft_routes++;
    meeting_draft_inventory_assert( $entry['auth_class'] === 'relationship', 'draft route requires relationship authorization' );
    meeting_draft_inventory_assert( $entry['permission_model'] === 'resource', 'draft route permission resolves a resource relationship' );
    meeting_draft_inventory_assert( $entry['resource'] === [ 'type' => 'group', 'resolver' => 'group:id', 'scope' => '' ], 'draft route is resolved through its group' );
    meeting_draft_inventory_assert( $entry['action'] === 'manage', 'every draft route is classified as manage' );
    meeting_draft_inventory_assert( $entry['cache_policy'] === 'no-store', 'every draft route is classified no-store' );
    meeting_draft_inventory_assert( $entry['rate_policy'] === ( in_array( 'GET', $entry['methods'], true ) ? 'relationship-read' : 'relationship-write' ), 'draft route uses method-appropriate relationship rate policy' );
    meeting_draft_inventory_assert( $entry['classification_rule'] === 'meeting-draft-group-manager', 'draft route uses the reviewed exact classification' );
}
meeting_draft_inventory_assert( $registered_draft_routes === 11, 'all eleven draft registrations have reviewed policies' );

$route_by_callback = [];
foreach ( $routes as $route ) $route_by_callback[ $route['callback'] ][] = $route;
$draft_create = null;
$draft_patch = null;
$draft_delete = null;
$draft_preview = null;
$draft_publish = null;
$draft_retry = null;
foreach ( $generated['routes'] as $route ) {
    switch ( $route['callback'] ) {
        case 'IARF_Meeting_Drafts_Controller::create_draft': $draft_create = $route; break;
        case 'IARF_Meeting_Drafts_Controller::update_draft': $draft_patch = $route; break;
        case 'IARF_Meeting_Drafts_Controller::delete_draft': $draft_delete = $route; break;
        case 'IARF_Meeting_Drafts_Controller::preview_publication': $draft_preview = $route; break;
        case 'IARF_Meeting_Drafts_Controller::publish_draft': $draft_publish = $route; break;
        case 'IARF_Meeting_Drafts_Controller::retry_publication': $draft_retry = $route; break;
    }
}
foreach ( [ $draft_patch, $draft_delete, $draft_preview, $draft_publish ] as $route ) {
    meeting_draft_inventory_assert( ( $route['schema']['request']['expected_revision']['required'] ?? false ) === true, 'expected_revision is required on PATCH, DELETE, preview, and publish' );
}
meeting_draft_inventory_assert( ( $draft_create['schema']['request']['title']['required'] ?? true ) === false, 'create permits incomplete title' );
meeting_draft_inventory_assert( ( $draft_publish['schema']['request']['preview_hash']['required'] ?? false ) === true, 'publish requires preview_hash' );
meeting_draft_inventory_assert( ( $draft_publish['schema']['request']['idempotency_key']['required'] ?? false ) === true, 'publish requires idempotency_key' );
meeting_draft_inventory_assert( ( $draft_retry['schema']['request']['expected_revision']['required'] ?? false ) === false, 'retry expected_revision remains optional' );
meeting_draft_inventory_assert( ( $draft_retry['schema']['request']['idempotency_key']['required'] ?? false ) === false, 'retry idempotency_key remains optional' );
$list_route = array_values( array_filter( $generated['routes'], static fn( $route ) => 'IARF_Meeting_Drafts_Controller::page_drafts' === $route['callback'] ) )[0] ?? null;
meeting_draft_inventory_assert( $list_route['schema']['request']['page']['minimum'] === 1 && ! isset( $list_route['schema']['request']['page']['maximum'] ), 'draft page has a positive lower bound and no arbitrary maximum' );
meeting_draft_inventory_assert( $list_route['schema']['request']['per_page']['minimum'] === 1 && $list_route['schema']['request']['per_page']['maximum'] === 100, 'draft per_page is bounded from one through one hundred' );

$schema = static fn( string $callback ) => array_values( array_filter( $inventory['routes'], static fn( $entry ) => $entry['callback'] === $callback ) )[0]['schema']['request'] ?? null;
$create_schema = $schema( 'IARF_Meetings_Controller::create_meeting' );
$participants_schema = $schema( 'IARF_Meetings_Controller::replace_participants' );
meeting_draft_inventory_assert( ( $create_schema['notification_audience']['enum'] ?? null ) === [ 'group', 'selected' ], 'meeting create inventory exposes notification audience enum' );
meeting_draft_inventory_assert( ( $create_schema['notification_subject']['maxLength'] ?? null ) === 160, 'meeting create inventory exposes notification subject limit' );
meeting_draft_inventory_assert( ( $participants_schema['notification_audience']['enum'] ?? null ) === [ 'group', 'selected' ], 'participant replacement inventory exposes notification audience enum' );
$create_schema_without_mode = $create_schema;
unset( $create_schema_without_mode['notification_audience'] );
unset( $create_schema_without_mode['notification_subject'], $create_schema_without_mode['reminders'] );
$participants_schema_without_mode = $participants_schema;
unset( $participants_schema_without_mode['notification_audience'] );
meeting_draft_inventory_assert(
    hash( 'sha256', json_encode( $create_schema_without_mode, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) === 'f38fea238a49689e05b2026a03d6112e7f0ebbf632b2225bed9367ce52dccfca',
    'meeting create request schema retains the reviewed baseline beyond audience, subject, and reminder fields'
);
meeting_draft_inventory_assert(
    hash( 'sha256', json_encode( $participants_schema_without_mode, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) === '5f2a0846e3a2b4e7871ee5e60e8e611bf7be2a6193c2e11f1ec18203a7fb6d53',
    'participant replacement request schema changed only by the notification audience enum'
);

// The rest of the inventory is route_policy_coverage_test.php's job; pinning it
// here broke this test whenever any other route was added.

echo 'Meeting-draft native schemas and generated route policies match (' . ( $GLOBALS['meeting_draft_inventory_assertions'] ?? 0 ) . " assertions).\n";
