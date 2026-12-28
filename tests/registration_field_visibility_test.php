<?php

declare(strict_types=1);

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

$GLOBALS['fv_actions'] = [];
$GLOBALS['fv_filters'] = [];
$GLOBALS['fv_friends_active'] = true;
$GLOBALS['fv_field_settings'] = [];
$GLOBALS['profile_foundation_filters'] = [];
$GLOBALS['profile_foundation_action_handlers'] = [];

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['fv_actions'][ $hook ][] = $callback;
    return true;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['fv_filters'][ $hook ][] = [ $callback, $accepted_args ];
    return true;
}
function remove_filter( $hook, $callback, $priority = 10 ) {
    $GLOBALS['fv_filters'][ $hook ] = array_values( array_filter(
        $GLOBALS['fv_filters'][ $hook ] ?? [],
        static fn( array $entry ): bool => $entry[0] !== $callback
    ) );
    return true;
}
function do_action( $hook, ...$args ): void {
    foreach ( $GLOBALS['fv_actions'][ $hook ] ?? [] as $callback ) {
        $callback( ...$args );
    }
    $foundation = $GLOBALS['profile_foundation_action_handlers'][ $hook ] ?? null;
    if ( is_callable( $foundation ) ) $foundation( ...$args );
}
function apply_filters( $hook, $value, ...$args ) {
    foreach ( $GLOBALS['fv_filters'][ $hook ] ?? [] as [ $callback, $accepted_args ] ) {
        $value = call_user_func_array( $callback, array_slice( array_merge( [ $value ], $args ), 0, max( 1, (int) $accepted_args ) ) );
    }
    $foundation = $GLOBALS['profile_foundation_filters'][ $hook ] ?? null;
    if ( is_callable( $foundation ) ) $value = $foundation( $value, ...$args );
    return $value;
}
function bp_is_active( $component ) {
    return 'friends' === $component && ! empty( $GLOBALS['fv_friends_active'] );
}
function friends_get_friend_user_ids( $user_id ) {
    return [];
}
function bp_xprofile_fullname_field_id() {
    return 1;
}
function update_meta_cache( $meta_type, $object_ids ) {
    return [];
}
function iarf_rate_limit_identity( ...$args ) {
    return false;
}

final class FieldVisibilityWpdb {
    public string $last_error = '';
    public bool $fail = false;
    public function get_results( $query ) {
        if ( $this->fail ) {
            $this->last_error = 'Synthetic field list failure';
            return [];
        }
        $this->last_error = '';
        $rows = [];
        foreach ( $GLOBALS['fv_field_settings'] as $field_id => $meta ) {
            foreach ( $meta as $key => $value ) {
                $rows[] = (object) [ 'id' => (string) $field_id, 'type' => 6 === (int) $field_id ? 'wp-biography' : 'textbox', 'meta_key' => $key, 'meta_value' => $value ];
            }
        }
        return $rows;
    }
}

define( 'IARF_PROFILE_FOUNDATION_FIXTURE_ONLY', true );
require __DIR__ . '/profile_foundation_contract_test.php';

final class WP_REST_Request {
    public function __construct(
        private string $body = '',
        private array $headers = [],
        private string $method = 'GET',
        private string $route = '/'
    ) {}
    public function get_body(): string { return $this->body; }
    public function get_header( string $name ) {
        foreach ( $this->headers as $key => $value ) {
            if ( 0 === strcasecmp( (string) $key, $name ) ) return $value;
        }
        return null;
    }
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_param( string $name ) { return null; }
    public function get_query_params(): array { return []; }
}

final class WP_REST_Response {
    private array $headers = [];
    public function __construct( private $data = null, private int $status = 200 ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ): void { $this->data = $data; }
    public function get_status(): int { return $this->status; }
    public function set_status( int $status ): void { $this->status = $status; }
    public function header( string $name, string $value ): void { $this->headers[ $name ] = $value; }
    public function get_headers(): array { return $this->headers; }
}

function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
    $data = $error->get_error_data();
    return new WP_REST_Response(
        [ 'code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $data ],
        is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 500
    );
}

final class FieldVisibilitySnapshotDatabase {
    public string $options = 'wp_options';
    public string $last_error = '';
    public array $rows = [];
    private bool $suppressed = false;

    public function prepare( string $query, ...$args ): string {
        return (string) json_encode( [ $query, $args ] );
    }
    public function get_row( string $prepared ) {
        [ $query, $args ] = $this->unpack( $prepared );
        $this->last_error = '';
        if ( ! str_starts_with( $query, 'SELECT option_value' ) ) {
            $this->last_error = 'unexpected query';
            return false;
        }
        $name = $args[1] ?? null;
        return is_string( $name ) && array_key_exists( $name, $this->rows )
            ? (object) [ 'option_value' => $this->rows[ $name ] ]
            : null;
    }
    public function get_results( string $prepared ) {
        [ $query, $args ] = $this->unpack( $prepared );
        $this->last_error = '';
        if ( ! str_starts_with( $query, 'SELECT option_name, option_value' ) ) {
            $this->last_error = 'unexpected query';
            return false;
        }
        $rows = [];
        foreach ( array_slice( $args, 1 ) as $name ) {
            if ( is_string( $name ) && array_key_exists( $name, $this->rows ) ) {
                $rows[] = (object) [ 'option_name' => $name, 'option_value' => $this->rows[ $name ] ];
            }
        }
        return $rows;
    }
    public function query( string $prepared ) {
        [ $query, $args ] = $this->unpack( $prepared );
        $this->last_error = '';
        if ( ! str_starts_with( $query, 'INSERT INTO' ) ) {
            $this->last_error = 'unexpected query';
            return false;
        }
        $name = $args[1] ?? null;
        $value = $args[2] ?? null;
        if ( ! is_string( $name ) || ! is_string( $value ) || array_key_exists( $name, $this->rows ) ) {
            $this->last_error = 'insert failed';
            return false;
        }
        $this->rows[ $name ] = $value;
        return 1;
    }
    public function suppress_errors( $suppress = null ): bool {
        $previous = $this->suppressed;
        if ( null !== $suppress ) $this->suppressed = (bool) $suppress;
        return $previous;
    }
    private function unpack( string $prepared ): array {
        $data = json_decode( $prepared, true );
        if ( ! is_array( $data ) || ! is_string( $data[0] ?? null ) || ! is_array( $data[1] ?? null ) ) {
            throw new RuntimeException( 'Invalid synthetic query.' );
        }
        return [ $data[0], $data[1] ];
    }
}

$GLOBALS['fv_wpdb'] = new FieldVisibilityWpdb();
$GLOBALS['wpdb'] = $GLOBALS['fv_wpdb'];

$root = dirname( __DIR__ );
foreach ( [
    'class-policy-action.php',
    'class-access-context.php',
    'class-resource-reference.php',
    'class-policy-decision.php',
    'class-policy-kernel.php',
    'class-route-policy-inventory.php',
    'class-cache-classification-matrix.php',
    'class-service-authentication-context.php',
    'class-policy-repository.php',
    'class-projection-registry.php',
    'class-rest-policy-enforcer.php',
] as $security_file ) {
    require_once $root . '/wp-content/plugins/iarf-network/inc/security/' . $security_file;
}
require_once $root . '/wp-content/plugins/iarf-network/inc/api/class-registration-controller.php';

$GLOBALS['fv_assertions'] = 0;
function fv_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        throw new RuntimeException( 'Registration field visibility test failed: ' . $message );
    }
    $GLOBALS['fv_assertions']++;
}

function fv_form(): array {
    return [
        'schema_version' => 1,
        'form_key' => 'main',
        'title' => 'Register',
        'description' => '',
        'sections' => [ [ 'id' => 'main', 'title' => 'Registration', 'description' => '', 'items' => [
            [ 'id' => 'account-username', 'kind' => 'account', 'account_key' => 'username' ],
            [ 'id' => 'account-email', 'kind' => 'account', 'account_key' => 'email' ],
            [ 'id' => 'account-password', 'kind' => 'account', 'account_key' => 'password' ],
            [ 'id' => 'account-confirm', 'kind' => 'account', 'account_key' => 'confirm_password' ],
            [ 'id' => 'item-name', 'kind' => 'profile', 'field_key' => 'profile.name', 'required' => false ],
            [ 'id' => 'item-bio', 'kind' => 'profile', 'field_key' => 'profile.bio', 'required' => false ],
            [ 'id' => 'item-count', 'kind' => 'profile', 'field_key' => 'profile.count', 'required' => false ],
            [ 'id' => 'item-notes', 'kind' => 'profile', 'field_key' => 'profile.country', 'required' => false ],
            [ 'id' => 'item-url', 'kind' => 'profile', 'field_key' => 'profile.url', 'required' => false ],
            [ 'id' => 'item-date', 'kind' => 'profile', 'field_key' => 'profile.date', 'required' => false ],
            [ 'id' => 'item-hint', 'kind' => 'control', 'control_key' => 'hint', 'required' => false ],
            [ 'id' => 'consent-newsletter', 'kind' => 'consent', 'consent_key' => 'newsletter' ],
        ] ] ],
    ];
}

function fv_service_fixture(): array {
    profile_foundation_setup_native();
    $configuration_database = new ProfileFoundationDatabase();
    $native_database = new ProfileFoundationDatabase();
    $snapshot_database = new FieldVisibilitySnapshotDatabase();
    $GLOBALS['profile_foundation_native_database'] = $native_database;
    $adapter = new IARF_BuddyPress_Field_Adapter( $native_database );
    $configuration_store = new IARF_Profile_Configuration_Store( $configuration_database );
    $bindings = [
        'profile.name' => [ 'provider' => 'buddypress', 'field_id' => 1, 'semantic_role' => 'display_name' ],
        'profile.bio' => [ 'provider' => 'buddypress', 'field_id' => 6, 'semantic_role' => 'bio' ],
        'profile.count' => [ 'provider' => 'buddypress', 'field_id' => 5, 'semantic_role' => null ],
        'profile.country' => [ 'provider' => 'buddypress', 'field_id' => 3, 'semantic_role' => null ],
        'profile.url' => [ 'provider' => 'buddypress', 'field_id' => 12, 'semantic_role' => null ],
        'profile.date' => [ 'provider' => 'buddypress', 'field_id' => 2, 'semantic_role' => null ],
    ];
    $policies = [];
    foreach ( array_keys( $bindings ) as $field_key ) {
        $policies[ $field_key ] = profile_foundation_policy( [ 'edit_contexts' => [ 'registration' ] ] );
    }
    $initial = $configuration_store->read();
    $written = $configuration_store->write( $initial, profile_foundation_config( $bindings, $policies ) );
    fv_assert( ! empty( $written['ok'] ), 'service configuration persists' );
    $catalogue = new IARF_Profile_Field_Catalogue( $configuration_store, $adapter );
    $compiler = new IARF_Registration_Form_Compiler();
    $snapshot_store = new IARF_Registration_Snapshot_Store( $snapshot_database );
    $registry = [
        'choice_sources' => [],
        'controls' => [ 'hint' => [ 'kind' => 'text', 'label' => 'Hint', 'help' => '', 'choices' => [] ] ],
        'consents' => [ 'newsletter' => [ 'label' => 'Newsletter', 'help' => '' ] ],
    ];
    $service = new IARF_Registration_Form_Service( $configuration_store, $catalogue, $compiler, $snapshot_store, $registry );
    $state = $service->read_admin_state();
    fv_assert( is_array( $state ) && ! is_wp_error( $state ), 'admin state loads' );
    $saved = $service->save_draft( fv_form(), $state['configuration_revision'], $state['native_signature'] );
    $saved_error = is_wp_error( $saved ) ? $saved->get_error_code() . ' ' . $saved->get_error_message() . ' ' . json_encode( $saved->get_error_data() ) : 'no error';
    fv_assert( is_array( $saved ) && ! empty( $saved['success'] ), 'form draft saves: ' . $saved_error . ' ' . json_encode( $saved ) );
    $published = $service->publish( $saved['state']['configuration_revision'], $saved['state']['native_signature'], 9 );
    fv_assert( is_array( $published ) && ! empty( $published['success'] ), 'form publishes' );
    return [
        'service' => $service,
        'catalogue' => $catalogue,
        'snapshot_database' => $snapshot_database,
        'active_revision' => $published['state']['active_revision'],
        'state' => $published['state'],
    ];
}

function fv_without_visibility( array $schema ): array {
    unset( $schema['field_visibility'] );
    return $schema;
}

function fv_levels( array $schema ): array {
    return (array) $schema['field_visibility'];
}

$GLOBALS['fv_field_settings'] = [
    1 => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'allowed' ],
    2 => [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ],
    3 => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'allowed' ],
    5 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
    6 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    12 => [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'allowed' ],
];
$GLOBALS['fv_friends_active'] = true;
IARF_Profile_Visibility::register_hooks();

$fixture = fv_service_fixture();
$service = $fixture['service'];
$catalogue_snapshot = $fixture['catalogue']->snapshot();
fv_assert( is_array( $catalogue_snapshot ), 'catalogue snapshot reads' );

// Each level, defaults with and without a choice, public-role wording, exclusions.
$public = $service->read_public_schema();
fv_assert( is_array( $public ) && ! is_wp_error( $public ), 'public schema loads' );
$expected_visibility = [
    'item-bio' => [ 'level' => 'public', 'can_change' => true ],
    'item-count' => [ 'level' => 'loggedin', 'can_change' => false ],
    'item-notes' => [ 'level' => 'loggedin', 'can_change' => true ],
    'item-url' => [ 'level' => 'friends', 'can_change' => true ],
    'item-date' => [ 'level' => 'adminsonly', 'can_change' => false ],
];
fv_assert( $expected_visibility === fv_levels( $public ), 'field visibility covers each level, default choices and public role wording' );
foreach ( [ 'account-username', 'account-email', 'account-password', 'account-confirm', 'item-name', 'item-hint', 'consent-newsletter' ] as $excluded ) {
    fv_assert( ! array_key_exists( $excluded, fv_levels( $public ) ), $excluded . ' is excluded from field visibility' );
}
fv_assert( str_contains( json_encode( $public ), '"field_visibility":{' ), 'non-empty field visibility serialises as a JSON object' );

// Empty map stays an object in JSON.
$empty_schema = [ 'sections' => [ [ 'items' => [
    [ 'id' => 'account-email', 'kind' => 'account', 'key' => 'email' ],
    [ 'id' => 'item-name', 'kind' => 'profile', 'key' => 'profile.name' ],
    [ 'id' => 'item-hint', 'kind' => 'control', 'key' => 'hint' ],
    [ 'id' => 'consent-newsletter', 'kind' => 'consent', 'key' => 'newsletter' ],
] ] ] ];
$empty_attached = IARF_Registration_Field_Visibility::attach( $empty_schema, $catalogue_snapshot['fields'], [] );
fv_assert( is_object( $empty_attached['field_visibility'] ) && str_contains( json_encode( $empty_attached ), '"field_visibility":{}' ), 'an empty visibility map is a JSON object' );

// A form item whose field no longer exists is left out without breaking the others.
$missing_schema = [ 'sections' => [ [ 'items' => [
    [ 'id' => 'item-bio', 'kind' => 'profile', 'key' => 'profile.bio' ],
    [ 'id' => 'item-gone', 'kind' => 'profile', 'key' => 'profile.gone' ],
] ] ] ];
$missing_map = (array) IARF_Registration_Field_Visibility::for_form( $missing_schema, $catalogue_snapshot['fields'], [] );
fv_assert( [ 'item-bio' => [ 'level' => 'public', 'can_change' => true ] ] === $missing_map, 'a stale field item is omitted from visibility' );
unset( $GLOBALS['fv_field_settings'][12] );
do_action( 'xprofile_fields_saved_field', (object) [ 'id' => 12 ] );
$without_field = $service->read_public_schema();
fv_assert( is_array( $without_field ) && ! array_key_exists( 'item-url', fv_levels( $without_field ) ) && array_key_exists( 'item-bio', fv_levels( $without_field ) ), 'a field missing from settings is omitted while the form still loads' );
$GLOBALS['fv_field_settings'][12] = [ 'default_visibility' => 'friends', 'allow_custom_visibility' => 'allowed' ];
do_action( 'xprofile_fields_saved_field', (object) [ 'id' => 12 ] );

// Friendships switched off turn the friends level into admin-only immediately.
$GLOBALS['fv_friends_active'] = false;
$friends_off = $service->read_public_schema();
fv_assert( [ 'level' => 'adminsonly', 'can_change' => true ] === fv_levels( $friends_off )['item-url'], 'friends off turns a friends level admin-only' );
fv_assert( [ 'level' => 'public', 'can_change' => true ] === fv_levels( $friends_off )['item-bio'], 'friends off leaves other levels unchanged' );
$GLOBALS['fv_friends_active'] = true;
$friends_on = $service->read_public_schema();
fv_assert( [ 'level' => 'friends', 'can_change' => true ] === fv_levels( $friends_on )['item-url'], 'friends on shows the friends level again' );

// The level change is live, and the frozen form and its revision do not move.
$before_change = $service->read_public_schema();
$frozen_before = fv_without_visibility( $before_change );
$GLOBALS['fv_field_settings'][3] = [ 'default_visibility' => 'adminsonly', 'allow_custom_visibility' => 'disabled' ];
do_action( 'xprofile_fields_saved_field', (object) [ 'id' => 3 ] );
$after_change = $service->read_public_schema();
fv_assert( ! is_wp_error( $after_change ) && $before_change['revision'] === $after_change['revision'], 'a visibility setting change leaves the form revision unchanged' );
fv_assert( [ 'level' => 'adminsonly', 'can_change' => false ] === fv_levels( $after_change )['item-notes'], 'a visibility setting change is visible at once' );
fv_assert( $frozen_before === fv_without_visibility( $after_change ), 'the frozen form content is unchanged by visibility settings' );
$snapshot_name = 'iarf_registration_snapshot_' . $fixture['active_revision'];
fv_assert( isset( $fixture['snapshot_database']->rows[ $snapshot_name ] ) && ! str_contains( $fixture['snapshot_database']->rows[ $snapshot_name ], 'field_visibility' ), 'the immutable snapshot does not freeze visibility levels' );

// The administrator preview carries the same key.
$admin = $service->read_admin_state();
$preview = $service->preview_draft( fv_form(), $admin['configuration_revision'], $admin['native_signature'] );
fv_assert( is_array( $preview ) && true === $preview['ok'] && fv_levels( $after_change ) === fv_levels( $preview ), 'the draft preview carries live field visibility' );

// Unreadable settings leave the key out, and the form still loads.
$GLOBALS['fv_wpdb']->fail = true;
do_action( 'xprofile_fields_saved_field', (object) [ 'id' => 3 ] );
$unreadable = $service->read_public_schema();
fv_assert( is_array( $unreadable ) && ! array_key_exists( 'field_visibility', $unreadable ) && $after_change['revision'] === $unreadable['revision'], 'unreadable settings omit field visibility and keep the form' );
$GLOBALS['fv_wpdb']->fail = false;
do_action( 'xprofile_fields_saved_field', (object) [ 'id' => 3 ] );
$restored = $service->read_public_schema();
fv_assert( array_key_exists( 'item-notes', fv_levels( $restored ) ), 'field visibility returns when settings are readable again' );

// Questions of the site's own: one writes two fields, two offer a field's choices, one writes nothing.
$control_schema = [ 'sections' => [ [ 'items' => [
    [ 'id' => 'connection', 'kind' => 'control', 'key' => 'site.connection' ],
    [ 'id' => 'group', 'kind' => 'control', 'key' => 'site.group' ],
    [ 'id' => 'elsewhere', 'kind' => 'control', 'key' => 'site.elsewhere' ],
    [ 'id' => 'mood', 'kind' => 'control', 'key' => 'site.mood' ],
] ] ] ];
$control_map = (array) IARF_Registration_Field_Visibility::for_form( $control_schema, $catalogue_snapshot['fields'], [
    'site.connection' => [ 'profile_outputs' => [ 'profile.url', 'profile.bio' ] ],
    'site.group' => [ 'choice_source' => [ 'field_key' => 'profile.url' ] ],
    'site.elsewhere' => [ 'choice_source' => [ 'field_key' => 'profile.date' ] ],
    'site.mood' => [ 'choices' => [] ],
] );
fv_assert( [ 'level' => 'public', 'can_change' => true ] === $control_map['connection'], 'an answer written to two fields shows the wider level' );
fv_assert( [ 'level' => 'friends', 'can_change' => true ] === $control_map['group'], 'a question that offers a field\'s choices shows the level of that field' );
fv_assert( [ 'connection', 'group' ] === array_keys( $control_map ), 'nothing is said where the answer is written to another field or to none' );

// A site that has not said which field is the biography still prints one, and the form says so.
$roleless = [ 'fields' => [ 'about' => [ 'semantic_role' => null, 'source' => [ 'provider' => 'buddypress', 'field_id' => 6 ] ] ] ];
$about = [ 'sections' => [ [ 'items' => [ [ 'id' => 'about', 'kind' => 'profile', 'key' => 'about' ] ] ] ] ];
$level_of_about = static fn(): string => ( (array) IARF_Registration_Field_Visibility::for_form( $about, $roleless['fields'], [] ) )['about']['level'];
fv_assert( 'loggedin' === $level_of_about(), 'without a public page a public level means all members' );
add_filter( 'profile_field_on_public_pages', static fn( bool $printed, int $field_id ): bool => $printed || 6 === $field_id, 10, 2 );
fv_assert( 'public' === $level_of_about(), 'a field that public pages print is shown as visible to everyone' );

// The policy filter in front of the public route must not drop the new key.
$inventory = IARF_Route_Policy_Inventory::from_file( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' );
$repository = new IARF_Policy_Repository( [
    'current_user_id' => static fn(): int => 0,
    'account_state' => static fn(): string => 'anonymous',
    'capabilities' => static fn(): array => [],
] );
$enforcer = new IARF_REST_Policy_Enforcer( $inventory, $repository, new IARF_Policy_Kernel(), new IARF_Projection_Registry() );
$request = new WP_REST_Request( '', [], 'GET', '/iarf/v1/registration-schema' );
fv_assert( null === $enforcer->authorize( null, $request, $request->get_route(), [] ), 'the public route policy admits the schema read' );
$projected_response = $enforcer->after_callbacks( new WP_REST_Response( $restored ), [], $request );
$projected_response = $enforcer->post_dispatch( $projected_response, null, $request );
fv_assert( $restored === $projected_response->get_data(), 'the whole answer reaches the registration page' );
fv_assert( 'no-store, private' === ( $projected_response->get_headers()['Cache-Control'] ?? null ), 'the schema response is not cacheable' );

echo 'Registration field visibility tests passed (' . $GLOBALS['fv_assertions'] . " assertions).\n";
