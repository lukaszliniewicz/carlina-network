<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct( private string $code = '', private string $message = '', private $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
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

final class PVA_Request implements ArrayAccess {
    public function __construct(
        private string $method,
        private string $route,
        private array $params = [],
        private array $url_params = [],
        private array $headers = []
    ) {}
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
    public function get_param( $name ) { return $this->params[ (string) $name ] ?? null; }
    public function get_url_params(): array { return $this->url_params; }
    public function get_json_params(): array { return $this->params; }
    public function get_header( $name ): string {
        foreach ( $this->headers as $header_name => $value ) {
            if ( strcasecmp( (string) $header_name, (string) $name ) === 0 ) return (string) $value;
        }
        return '';
    }
    public function offsetExists( mixed $offset ): bool { return array_key_exists( (string) $offset, $this->params ); }
    public function offsetGet( mixed $offset ): mixed { return $this->params[ (string) $offset ] ?? null; }
    public function offsetSet( mixed $offset, mixed $value ): void { throw new LogicException( 'Unexpected request mutation.' ); }
    public function offsetUnset( mixed $offset ): void { throw new LogicException( 'Unexpected request mutation.' ); }
}

$GLOBALS['pva_filters'] = [];
$GLOBALS['pva_actions'] = [];
$GLOBALS['pva_wp_filter'] = [];
$GLOBALS['pva_filter_sequence'] = 0;

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $priority = (int) $priority;
    $GLOBALS['pva_filters'][ $hook ][ $priority ][] = [ 'function' => $callback, 'accepted_args' => (int) $accepted_args ];
    $GLOBALS['pva_filter_sequence']++;
    $GLOBALS['pva_wp_filter'][ $hook ] ??= (object) [ 'callbacks' => [] ];
    $GLOBALS['pva_wp_filter'][ $hook ]->callbacks[ $priority ][ 'pva' . $GLOBALS['pva_filter_sequence'] ] = [
        'function' => $callback,
        'accepted_args' => (int) $accepted_args,
    ];
    $GLOBALS['wp_filter'] = $GLOBALS['pva_wp_filter'];
    return true;
}
function remove_filter( $hook, $callback, $priority = 10 ) {
    $priority = (int) $priority;
    $removed = false;
    foreach ( $GLOBALS['pva_filters'][ $hook ][ $priority ] ?? [] as $index => $entry ) {
        if ( $entry['function'] === $callback ) {
            unset( $GLOBALS['pva_filters'][ $hook ][ $priority ][ $index ] );
            $removed = true;
        }
    }
    if ( empty( $GLOBALS['pva_filters'][ $hook ][ $priority ] ) ) unset( $GLOBALS['pva_filters'][ $hook ][ $priority ] );
    if ( empty( $GLOBALS['pva_filters'][ $hook ] ) ) unset( $GLOBALS['pva_filters'][ $hook ] );
    foreach ( $GLOBALS['pva_wp_filter'][ $hook ]->callbacks[ $priority ] ?? [] as $id => $entry ) {
        if ( $entry['function'] === $callback ) {
            unset( $GLOBALS['pva_wp_filter'][ $hook ]->callbacks[ $priority ][ $id ] );
            $removed = true;
        }
    }
    return $removed;
}
function has_filter( $hook, $callback = false ) {
    if ( empty( $GLOBALS['pva_filters'][ $hook ] ) ) return false;
    if ( false === $callback ) return true;
    foreach ( $GLOBALS['pva_filters'][ $hook ] as $entries ) {
        foreach ( $entries as $entry ) {
            if ( $entry['function'] === $callback ) return true;
        }
    }
    return false;
}
function apply_filters( $hook, $value, ...$args ) {
    $priorities = array_keys( $GLOBALS['pva_filters'][ $hook ] ?? [] );
    sort( $priorities, SORT_NUMERIC );
    foreach ( $priorities as $priority ) {
        foreach ( $GLOBALS['pva_filters'][ $hook ][ $priority ] ?? [] as $entry ) {
            $accepted = max( 1, (int) $entry['accepted_args'] );
            $value = call_user_func_array(
                $entry['function'],
                array_slice( array_merge( [ $value ], $args ), 0, $accepted )
            );
        }
    }
    return $value;
}
// The sign-up route lists the site's languages: an English site that names no others.
function get_option( $name, $default = false ) { return $default; }
function get_locale(): string { return 'en_US'; }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['pva_actions'][ $hook ][] = [ 'function' => $callback, 'accepted_args' => (int) $accepted_args ];
    return true;
}
function do_action( $hook, ...$args ) {
    foreach ( $GLOBALS['pva_actions'][ $hook ] ?? [] as $entry ) {
        $accepted = max( 0, (int) $entry['accepted_args'] );
        call_user_func_array( $entry['function'], array_slice( $args, 0, $accepted ) );
    }
}
function register_rest_route( $namespace, $route, $args ) {
    $methods = is_array( $args['methods'] ?? null ) ? implode( ',', $args['methods'] ) : (string) ( $args['methods'] ?? '' );
    $GLOBALS['pva_routes'][ $namespace . $route . '|' . $methods ] = $args;
    return true;
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'iarf-network' ): string { return (string) $text; }
function rest_ensure_response( $value ) {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}
function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function sanitize_email( $value ): string { return filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ? (string) $value : ''; }
function maybe_unserialize( $value ) { return $value; }
function wp_json_encode( $value ) { return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); }
function iarf_rate_limit_identity( ...$args ) { return false; }

$GLOBALS['pva_current_user'] = 0;
$GLOBALS['pva_users'] = [
    5 => (object) [ 'ID' => 5, 'display_name' => 'Owner Member', 'user_nicename' => 'owner-member', 'user_email' => 'owner-private@example.test' ],
    6 => (object) [ 'ID' => 6, 'display_name' => 'Friend Member', 'user_nicename' => 'friend-member', 'user_email' => 'friend-private@example.test' ],
    7 => (object) [ 'ID' => 7, 'display_name' => 'Other Member', 'user_nicename' => 'other-member', 'user_email' => 'other-private@example.test' ],
    8 => (object) [ 'ID' => 8, 'display_name' => 'Pending Member', 'user_nicename' => 'pending-member', 'user_email' => 'pending-private@example.test' ],
    99 => (object) [ 'ID' => 99, 'display_name' => 'Administrator', 'user_nicename' => 'admin-member', 'user_email' => 'admin-private@example.test' ],
];
$GLOBALS['pva_admins'] = [ 99 => true ];
$GLOBALS['pva_approved'] = [ 5 => true, 6 => true, 7 => true, 8 => false, 99 => true ];
$GLOBALS['pva_friends_active'] = true;
$GLOBALS['pva_friend_ids'] = [ 5 => [ 6 ], 6 => [ 5 ], 7 => [], 99 => [] ];
$GLOBALS['pva_fields_fail'] = false;
$GLOBALS['pva_levels'] = [];
$GLOBALS['pva_levels_unreadable'] = [];
$GLOBALS['pva_group_calls'] = [];
$GLOBALS['pva_hidden_calls'] = [];

function get_current_user_id(): int { return (int) $GLOBALS['pva_current_user']; }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function iarf_user_is_site_administrator( $user_id ): bool { return ! empty( $GLOBALS['pva_admins'][ (int) $user_id ] ); }
function iarf_user_is_approved( $user_id ): bool { return ! empty( $GLOBALS['pva_approved'][ (int) $user_id ] ); }
function iarf_user_approval_status( $user_id ): string { return iarf_user_is_approved( $user_id ) ? 'approved' : 'pending'; }
function iarf_rest_require_approved_user() {
    if ( get_current_user_id() <= 0 ) return new WP_Error( 'rest_not_logged_in', 'Authentication is required.', [ 'status' => 401 ] );
    return iarf_user_is_approved( get_current_user_id() ) ? true : new WP_Error( 'pending_approval', 'Pending.', [ 'status' => 403 ] );
}
function user_can( $user_id, $capability ): bool {
    return in_array( $capability, [ 'manage_options', 'bp_moderate' ], true ) && ! empty( $GLOBALS['pva_admins'][ (int) $user_id ] );
}
function get_user_by( $field, $value ) {
    if ( 'slug' !== $field ) return false;
    foreach ( $GLOBALS['pva_users'] as $user ) {
        if ( $user->user_nicename === $value ) return $user;
    }
    return false;
}
function get_userdata( $user_id ) { return $GLOBALS['pva_users'][ (int) $user_id ] ?? false; }

function bp_is_active( $component ) {
    return 'friends' === $component ? ! empty( $GLOBALS['pva_friends_active'] ) : true;
}
function friends_get_friend_user_ids( $user_id ) { return $GLOBALS['pva_friend_ids'][ (int) $user_id ] ?? []; }
function friends_check_friendship_status( $user_id, $possible_friend_id ) {
    return in_array( (int) $possible_friend_id, friends_get_friend_user_ids( (int) $user_id ), true ) ? 'is_friend' : 'not_friends';
}
function friends_check_friendship( $user_id, $possible_friend_id ) {
    return 'is_friend' === friends_check_friendship_status( $user_id, $possible_friend_id );
}
function friends_get_friendship_id( $user_id, $possible_friend_id ) {
    return friends_check_friendship( $user_id, $possible_friend_id ) ? 301 : null;
}
function friends_get_friendship_request_user_ids( $user_id ) { return []; }

function bp_xprofile_fullname_field_id() { return 1; }
function buddypress() {
    return (object) [ 'profile' => (object) [
        'table_name_fields' => 'wp_bp_xprofile_fields',
        'table_name_meta' => 'wp_bp_xprofile_meta',
    ] ];
}
function update_meta_cache( $meta_type, $object_ids ) { return []; }
function get_user_meta( $user_id, $key = '', $single = false ) {
    $user_id = (int) $user_id;
    if ( '' === $key ) return empty( $GLOBALS['pva_levels_unreadable'][ $user_id ] ) ? [ 'nickname' => [ 'Member' ] ] : [];
    if ( 'bp_xprofile_visibility_levels' !== $key ) return '';
    if ( ! empty( $GLOBALS['pva_levels_unreadable'][ $user_id ] ) ) return '';
    return $GLOBALS['pva_levels'][ $user_id ] ?? [];
}
function xprofile_get_field_visibility_level( $field_id, $user_id = 0 ): string { return 'public'; }
function xprofile_get_field_data( $field_id, $user_id = 0 ) {
    return $GLOBALS['pva_values'][ (int) $field_id ] ?? '';
}
function bp_get_profile_field_data( $args ): string {
    return (string) ( $GLOBALS['pva_values'][ (int) ( $args['field'] ?? 0 ) ] ?? '' );
}
function bp_get_user_has_avatar( $user_id ): bool { return true; }
function get_avatar_url( $user_id, $args = [] ): string { return 'https://example.test/avatar/' . (int) $user_id . '.jpg'; }
function bp_get_member_type( $user_id, $single = true ) {
    return 5 === (int) $user_id ? [ 'council', 'hidden', 'missing' ] : [];
}
function bp_get_member_type_object( $slug ) {
    if ( 'council' === $slug ) return (object) [ 'show_label' => true, 'labels' => [ 'singular_name' => 'Council Member' ] ];
    if ( 'hidden' === $slug ) return (object) [ 'show_label' => false, 'labels' => [ 'singular_name' => 'Hidden Type' ] ];
    return false;
}
function iarf_get_entity_url_by_name( $name ): string { return 'https://example.test/entity/' . rawurlencode( (string) $name ); }
function iarf_get_xprofile_field_id( $names ): int {
    foreach ( (array) $names as $name ) {
        if ( 'Contact Email' === $name ) return 11;
    }
    return 0;
}

final class PVA_Wpdb {
    public string $last_error = '';
    public function get_results( $query = '' ) {
        if ( ! empty( $GLOBALS['pva_fields_fail'] ) ) {
            $this->last_error = 'Synthetic field list failure';
            return [];
        }
        $this->last_error = '';
        $rows = [];
        foreach ( $GLOBALS['pva_field_settings'] as $field_id => $meta ) {
            foreach ( $meta as $key => $value ) {
                $rows[] = (object) [ 'id' => (string) $field_id, 'type' => 'textbox', 'meta_key' => $key, 'meta_value' => $value ];
            }
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new PVA_Wpdb();

function pva_field_settings(): array {
    return [
        1  => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
        10 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'disabled' ],
        11 => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'disabled' ],
        12 => [ 'default_visibility' => 'loggedin', 'allow_custom_visibility' => 'allowed' ],
        13 => [ 'default_visibility' => 'public', 'allow_custom_visibility' => 'allowed' ],
    ];
}
$GLOBALS['pva_values'] = [
    1 => 'Owner Member',
    10 => 'Public value',
    11 => 'contact@example.test',
    12 => 'Friends value',
    13 => 'Admin value',
];

final class PVA_Field {
    public object $data;
    public function __construct(
        public int $id,
        public string $name,
        public string $description,
        public string $type,
        public bool $is_required,
        mixed $raw_value
    ) {
        $this->data = (object) [ 'value' => $raw_value ];
    }
    public function get_children(): array { return [ (object) [ 'name' => 'Raw option' ] ]; }
}
$GLOBALS['pva_groups'] = [
    (object) [
        'id' => 8,
        'name' => 'Profile',
        'fields' => [
            new PVA_Field( 1, 'Display name', '', 'textbox', true, 'Owner Member' ),
            new PVA_Field( 10, 'Biography', '', 'textarea', false, 'Public value' ),
            new PVA_Field( 11, 'Contact Email', '', 'textbox', false, 'contact@example.test' ),
            new PVA_Field( 12, 'Chapter', '', 'textbox', false, 'Friends value' ),
            new PVA_Field( 13, 'Organisation', '', 'textbox', false, 'Admin value' ),
        ],
    ],
];

function bp_xprofile_get_hidden_fields_for_user( $displayed_user_id = 0, $current_user_id = 0 ) {
    if ( ! $displayed_user_id ) $displayed_user_id = (int) ( $GLOBALS['pva_displayed_user_id'] ?? 0 );
    if ( ! $displayed_user_id ) return [];
    if ( ! $current_user_id ) $current_user_id = get_current_user_id();
    $displayed_user_id = (int) $displayed_user_id;
    $current_user_id = (int) $current_user_id;
    $GLOBALS['pva_hidden_calls'][] = [ $displayed_user_id, $current_user_id ];

    if ( $current_user_id <= 0 ) {
        $hidden_levels = [ 'friends', 'loggedin', 'adminsonly' ];
    } elseif ( $displayed_user_id === $current_user_id || iarf_user_is_site_administrator( $current_user_id ) ) {
        $hidden_levels = [];
    } elseif ( bp_is_active( 'friends' ) && friends_check_friendship( $displayed_user_id, $current_user_id ) ) {
        $hidden_levels = [ 'adminsonly' ];
    } else {
        $hidden_levels = [ 'friends', 'adminsonly' ];
    }

    $base = [];
    if ( [] !== $hidden_levels ) {
        foreach ( $GLOBALS['pva_field_settings'] as $field_id => $settings ) {
            if ( (int) $field_id === (int) bp_xprofile_fullname_field_id() ) continue;
            $default = strtolower( (string) ( $settings['default_visibility'] ?? 'public' ) );
            $allow = (string) ( $settings['allow_custom_visibility'] ?? 'allowed' );
            $stored = $GLOBALS['pva_levels'][ $displayed_user_id ][ $field_id ] ?? null;
            $level = 'disabled' === $allow ? $default : ( is_string( $stored ) ? strtolower( $stored ) : $default );
            if ( 'friends' === $level && ! bp_is_active( 'friends' ) ) $level = 'adminsonly';
            if ( in_array( $level, $hidden_levels, true ) ) $base[] = (int) $field_id;
        }
    }
    $hidden = apply_filters( 'bp_xprofile_get_hidden_fields_for_user', $base, $displayed_user_id, $current_user_id );
    return is_array( $hidden ) ? array_values( array_map( 'intval', $hidden ) ) : $hidden;
}
function bp_xprofile_get_groups( $args = [] ) {
    $GLOBALS['pva_group_calls'][] = $args;
    $exclude = array_map( 'intval', (array) ( $args['exclude_fields'] ?? [] ) );
    $hidden = [];
    if ( ! empty( $args['fetch_fields'] ) ) {
        $hidden = array_map( 'intval', (array) bp_xprofile_get_hidden_fields_for_user( (int) ( $args['user_id'] ?? 0 ) ) );
    }
    $groups = [];
    foreach ( $GLOBALS['pva_groups'] as $group ) {
        $copy = clone $group;
        if ( ! empty( $args['fetch_fields'] ) ) {
            $fields = [];
            foreach ( $group->fields as $field ) {
                $field_id = (int) $field->id;
                if ( in_array( $field_id, $exclude, true ) || in_array( $field_id, $hidden, true ) ) continue;
                $fields[] = clone $field;
            }
            $copy->fields = $fields;
        } else {
            unset( $copy->fields );
        }
        $groups[] = $copy;
    }
    return $groups;
}

final class PVA_Projection_Stub {
    public array $roles = [];
    public bool $semantics_managed = true;
    public $directory_context = null;
    public function project_visible_groups( array $groups, int $owner_id, string $context ) {
        foreach ( $groups as &$group ) {
            foreach ( $group['fields'] as &$field ) {
                $id = (int) $field['id'];
                $field['field_key'] = 'test.field.' . $id;
                $field['semantic_role'] = $this->roles[ $id ] ?? null;
                $field['value_kind'] = null;
                if ( 'public' !== $context ) {
                    $field['editable'] = true;
                    $field['options'] = [ [ 'id' => 0, 'name' => 'Option' ] ];
                    $field['archived'] = false;
                    $field['applicable'] = true;
                    $field['validation'] = [];
                    $field['retired_choices'] = [];
                }
            }
            unset( $field );
        }
        unset( $group );
        return [
            'groups' => $groups,
            'catalogue_revision' => 'pva-revision',
            'native_signature' => 'pva-signature',
            'semantics_managed' => $this->semantics_managed,
        ];
    }
}
final class PVA_Directory_Settings {
    public function __construct( private PVA_Projection_Stub $projection ) {}
    public function current() {
        return $this->projection->directory_context
            ?? new WP_Error( 'directory_settings_unavailable', 'Directory settings are unavailable.', [ 'status' => 503 ] );
    }
}
final class IARF_Profile_Manager_Module {
    public function __construct( private PVA_Projection_Stub $projection ) {}
    public function projections(): PVA_Projection_Stub { return $this->projection; }
    public function directory_settings(): PVA_Directory_Settings { return new PVA_Directory_Settings( $this->projection ); }
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once $plugin . '/inc/services/class-member-service.php';
require_once $plugin . '/inc/api/class-member-controller.php';
require_once $plugin . '/inc/security/class-policy-action.php';
require_once $plugin . '/inc/security/class-access-context.php';
require_once $plugin . '/inc/security/class-resource-reference.php';
require_once $plugin . '/inc/security/class-policy-decision.php';
require_once $plugin . '/inc/security/class-policy-kernel.php';
require_once $plugin . '/inc/security/class-route-policy-inventory.php';
require_once $plugin . '/inc/security/class-service-authentication-context.php';
require_once $plugin . '/inc/security/class-policy-repository.php';
require_once $plugin . '/inc/security/class-projection-registry.php';
require_once $plugin . '/inc/security/class-rest-policy-enforcer.php';

IARF_Profile_Visibility::register_hooks();

function pva_assert( bool $condition, string $message ): void {
    static $count = 0;
    $count++;
    $GLOBALS['pva_assertions'] = $count;
    if ( ! $condition ) throw new RuntimeException( $message );
}
function pva_reset_fixture(): void {
    $GLOBALS['pva_current_user'] = 0;
    $GLOBALS['pva_friends_active'] = true;
    $GLOBALS['pva_levels'] = [
        5 => [ 10 => 'adminsonly', 12 => 'friends', 13 => 'adminsonly' ],
        6 => [],
        7 => [],
        99 => [ 10 => 'adminsonly', 12 => 'friends', 13 => 'adminsonly' ],
    ];
    $GLOBALS['pva_levels_unreadable'] = [];
    $GLOBALS['pva_fields_fail'] = false;
    $GLOBALS['pva_field_settings'] = pva_field_settings();
    $GLOBALS['pva_group_calls'] = [];
    $GLOBALS['pva_hidden_calls'] = [];
    do_action( 'xprofile_fields_saved_field' );
}
function pva_service(): array {
    $projection = new PVA_Projection_Stub();
    $projection->roles = [
        1 => 'display_name',
        10 => 'bio',
        11 => 'profile_email',
        12 => 'chapter',
        13 => 'organisation',
    ];
    $service = new IARF_Member_Service( new IARF_Profile_Manager_Module( $projection ) );
    return [ $service, $projection ];
}
function pva_inventory(): IARF_Route_Policy_Inventory {
    global $plugin;
    return IARF_Route_Policy_Inventory::from_file( $plugin . '/config/route-policy-inventory.json' );
}
function pva_repository(): IARF_Policy_Repository {
    return new IARF_Policy_Repository( [
        'current_user_id' => static fn(): int => (int) $GLOBALS['pva_current_user'],
        'account_state' => static fn( int $id ): string => iarf_user_is_approved( $id ) ? 'approved' : 'pending',
        'capabilities' => static fn( int $id, array $entry = [] ): array => ! empty( $GLOBALS['pva_admins'][ $id ] ) ? [ 'manage_options' ] : [],
        'member_by_slug' => static function ( string $slug ): ?array {
            $user = get_user_by( 'slug', $slug );
            if ( ! $user ) return null;
            return [
                'id' => (int) $user->ID,
                'state' => iarf_user_is_approved( $user->ID ) ? 'approved' : 'pending',
            ];
        },
    ] );
}
function pva_enforcer(): IARF_REST_Policy_Enforcer {
    return new IARF_REST_Policy_Enforcer(
        pva_inventory(),
        pva_repository(),
        new IARF_Policy_Kernel(),
        new IARF_Projection_Registry()
    );
}
function pva_request( string $slug, ?string $view_as, int $viewer_id, array $extra = [] ): PVA_Request {
    $GLOBALS['pva_current_user'] = $viewer_id;
    $params = [ 'slug' => $slug ];
    if ( null !== $view_as ) $params['view_as'] = $view_as;
    $params = array_merge( $params, $extra );
    return new PVA_Request(
        'GET',
        '/iarf/v1/members/' . $slug,
        $params,
        [ 'slug' => $slug ]
    );
}
/** @return array|WP_Error */
function pva_call( $service, string $slug, ?string $view_as, int $viewer_id, bool $project = true, array $extra = [] ) {
    $request = pva_request( $slug, $view_as, $viewer_id, $extra );
    if ( $project ) {
        $enforcer = pva_enforcer();
        $authorized = $enforcer->authorize( null, $request, $request->get_route(), [] );
        if ( is_wp_error( $authorized ) ) return $authorized;
    }
    $response = $service->get_full_profile( $request );
    if ( is_wp_error( $response ) ) return $response;
    if ( $project ) {
        $response = $enforcer->after_callbacks( $response, [], $request );
        $response = $enforcer->post_dispatch( $response, null, $request );
    }
    return $response instanceof WP_REST_Response ? $response->get_data() : $response;
}
function pva_error_status( $result ): int {
    $data = $result instanceof WP_Error ? $result->get_error_data() : [];
    return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}
function pva_field_ids( array $profile ): array {
    $ids = [];
    foreach ( $profile['xprofile_groups'] ?? [] as $group ) {
        foreach ( $group['fields'] ?? [] as $field ) $ids[] = (int) $field['id'];
    }
    return $ids;
}
function pva_assert_no_private_profile_keys( array $profile ): void {
    pva_assert( ! array_key_exists( 'account_email', $profile ), 'account email must not leak' );
    pva_assert( ! array_key_exists( 'email', $profile ), 'email alias must not leak' );
    pva_assert( ! array_key_exists( 'profile_catalogue', $profile ), 'profile catalogue tokens must not leak' );
    pva_assert( ! array_key_exists( 'profile_completion_required', $profile ), 'completion editor flag must not leak' );
    foreach ( $profile['xprofile_groups'] ?? [] as $group ) {
        foreach ( $group['fields'] ?? [] as $field ) {
            foreach ( [ 'raw_value', 'options', 'visibility', 'visibility_level', 'can_edit', 'editable' ] as $key ) {
                pva_assert( ! array_key_exists( $key, $field ), "field {$field['id']} must not carry {$key}" );
            }
        }
    }
}

function pva_directory_context(): array {
    $composition = IARF_Directory_Configuration::empty();
    $composition['value_rules'] = [
        [ 'field_key' => 'profile.public', 'excluded_values' => [ 'Other' ], 'labels' => [], 'badges' => [ [ 'value' => 'Public value', 'id' => 'public', 'label' => 'Public', 'icon' => 'user' ] ] ],
        [ 'field_key' => 'profile.chapter', 'excluded_values' => [ 'Other' ], 'labels' => [], 'badges' => [ [ 'value' => 'Friends value', 'id' => 'friend', 'label' => 'Friend', 'icon' => 'users' ] ] ],
        [ 'field_key' => 'profile.organisation', 'excluded_values' => [ 'Admin value' ], 'labels' => [], 'badges' => [ [ 'value' => 'Admin value', 'id' => 'admin', 'label' => 'Admin', 'icon' => 'heart' ] ] ],
    ];
    return [
        'composition' => $composition,
        'catalogue' => [ 'fields' => [
            'profile.public' => [ 'field_key' => 'profile.public', 'source' => [ 'provider' => 'buddypress', 'field_id' => 10 ] ],
            'profile.chapter' => [ 'field_key' => 'profile.chapter', 'source' => [ 'provider' => 'buddypress', 'field_id' => 12 ] ],
            'profile.organisation' => [ 'field_key' => 'profile.organisation', 'source' => [ 'provider' => 'buddypress', 'field_id' => 13 ] ],
        ] ],
        'member_types' => [],
    ];
}
function pva_field_by_id( array $profile, int $id ): array {
    foreach ( $profile['xprofile_groups'] ?? [] as $group ) {
        foreach ( $group['fields'] ?? [] as $field ) if ( (int) $field['id'] === $id ) return $field;
    }
    return [];
}

try {
    pva_reset_fixture();
    [ $service, $projection ] = pva_service();
    $inventory = pva_inventory();

    // Route argument and inventory record.
    $controller = new IARF_Member_Controller( $service );
    $controller->register_routes();
    $route = $GLOBALS['pva_routes']['iarf/v1/members/(?P<slug>[\\w.-]+)|GET'] ?? null;
    pva_assert( is_array( $route ), 'member profile route is registered' );
    $view_as_arg = $route['args']['view_as'] ?? null;
    pva_assert(
        is_array( $view_as_arg )
            && 'string' === ( $view_as_arg['type'] ?? null )
            && [ 'member', 'friend' ] === ( $view_as_arg['enum'] ?? null )
            && false === ( $view_as_arg['required'] ?? null ),
        'view_as is an optional member/friend route argument'
    );
    $permission = $route['permission_callback'];
    pva_assert( true === $permission( pva_request( 'owner-member', 'member', 5 ) ), 'the route permission admits the owner preview' );
    $entry = null;
    foreach ( $inventory->entries() as $candidate ) {
        if ( '/iarf/v1/members/(?P<slug>[\\w.-]+)' === $candidate['path'] && [ 'GET' ] === $candidate['methods'] ) {
            $entry = $candidate;
            break;
        }
    }
    pva_assert( is_array( $entry ) && 'member.viewer' === $entry['projection'], 'route map keeps the viewer projection' );
    pva_assert(
        $entry['schema']['request']['view_as'] === [ 'required' => false, 'type' => 'string', 'enum' => [ 'member', 'friend' ] ],
        'route map carries the view_as argument'
    );

    // Main case, after the real projection filter.
    $real_member = pva_call( $service, 'owner-member', null, 7 );
    $real_friend = pva_call( $service, 'owner-member', null, 6 );
    $view_member = pva_call( $service, 'owner-member', 'member', 5 );
    $view_friend = pva_call( $service, 'owner-member', 'friend', 5 );
    pva_assert( is_array( $real_member ) && is_array( $real_friend ), 'real viewers receive profiles' );
    pva_assert( $view_member === $real_member, 'view_as=member equals a real other member key by key' );
    pva_assert( $view_friend === $real_friend, 'view_as=friend equals a real friend key by key' );
    pva_assert( [ 1, 10, 11 ] === pva_field_ids( $view_member ), 'member view sees only public and loggedin fields' );
    pva_assert( [ 1, 10, 11, 12 ] === pva_field_ids( $view_friend ), 'friend view also sees the friends field' );
    pva_assert( 'contact@example.test' === ( $view_member['profile_email'] ?? null ), 'member view keeps the visible contact email' );
    pva_assert( null === $view_member['entity_links']['chapter'], 'member view has no friends chapter link' );
    pva_assert( 'https://example.test/entity/Friends%20value' === ( $view_friend['entity_links']['chapter'] ?? null ), 'friend view has the friends chapter link' );
    pva_assert( null === $view_friend['entity_links']['organisation'], 'friend view has no admin-only organisation link' );
    pva_assert( 'not_friends' === ( $view_member['friendship_status'] ?? null ), 'member view reports a non-friend status' );
    pva_assert( 'is_friend' === ( $view_friend['friendship_status'] ?? null ), 'friend view reports a friend status' );
    pva_assert( ! array_key_exists( 'friendship_id', $view_member ) && ! array_key_exists( 'friendship_id', $real_member ), 'friendship id is not part of the viewer projection' );
    pva_assert_no_private_profile_keys( $view_member );
    pva_assert_no_private_profile_keys( $view_friend );

    // No parameter leaves the owner response unchanged.
    $owner_first = pva_call( $service, 'owner-member', null, 5 );
    $owner_second = pva_call( $service, 'owner-member', null, 5 );
    pva_assert( is_array( $owner_first ) && $owner_first === $owner_second, 'owner response without view_as is stable' );
    pva_assert( [ 1, 10, 11, 12, 13 ] === pva_field_ids( $owner_first ), 'owner without view_as keeps every field' );
    pva_assert( 'owner-private@example.test' === ( $owner_first['account_email'] ?? null ), 'owner without view_as keeps the account email' );
    pva_assert( 'owner-private@example.test' === ( $owner_first['email'] ?? null ), 'owner without view_as keeps the email alias' );
    pva_assert( is_array( $owner_first['profile_catalogue'] ?? null ), 'owner without view_as keeps catalogue tokens' );
    $owner_field_ids = [];
    foreach ( $owner_first['xprofile_groups'] as $group ) {
        foreach ( $group['fields'] as $field ) $owner_field_ids[ $field['id'] ] = $field;
    }
    pva_assert( array_key_exists( 'raw_value', $owner_field_ids[10] ) && array_key_exists( 'options', $owner_field_ids[10] ), 'owner without view_as keeps raw values and options' );
    pva_assert( array_key_exists( 'visibility', $owner_field_ids[10] ) && true === ( $owner_field_ids[10]['editable'] ?? null ), 'owner without view_as keeps visibility metadata and editing' );
    pva_assert( ! array_key_exists( 'view_as', $owner_first ), 'view_as is not echoed in the profile response' );

    // Another member and an administrator may not use it on somebody else.
    $other_ask = pva_call( $service, 'owner-member', 'member', 7, false );
    pva_assert( is_wp_error( $other_ask ) && 'profile_view_as_owner_only' === $other_ask->get_error_code() && 403 === pva_error_status( $other_ask ), 'another member is refused with 403 profile_view_as_owner_only' );
    $admin_other = pva_call( $service, 'owner-member', 'friend', 99, false );
    pva_assert( is_wp_error( $admin_other ) && 'profile_view_as_owner_only' === $admin_other->get_error_code() && 403 === pva_error_status( $admin_other ), 'an administrator is refused on somebody else' );
    $admin_own = pva_call( $service, 'admin-member', 'member', 99 );
    pva_assert( is_array( $admin_own ) && [ 1, 10, 11 ] === pva_field_ids( $admin_own ), 'an administrator may preview their own profile as another member' );
    pva_assert_no_private_profile_keys( $admin_own );
    $admin_own_real = pva_call( $service, 'admin-member', null, 5 );
    pva_assert( $admin_own === $admin_own_real, 'administrator own preview matches a real member viewer' );
    $admin_own_normal = pva_call( $service, 'admin-member', null, 99 );
    pva_assert( 'admin-private@example.test' === ( $admin_own_normal['account_email'] ?? null ), 'administrator without view_as remains private' );

    // Visitor and wrong value.
    $visitor = pva_call( $service, 'owner-member', 'member', 0, false );
    pva_assert( is_wp_error( $visitor ) && 'profile_view_as_owner_only' === $visitor->get_error_code() && 403 === pva_error_status( $visitor ), 'a visitor is refused with 403 profile_view_as_owner_only' );
    $wrong = pva_call( $service, 'owner-member', 'owner', 5, false );
    pva_assert( pva_call( $service, 'owner-member', 'member', 5, false ) === $wrong, 'a value the route would have refused must get the strictest view' );
    pva_assert( ! in_array( 'owner', $view_as_arg['enum'], true ), 'the route enum rejects a wrong view_as value' );

    // Friendships off.
    $GLOBALS['pva_friends_active'] = false;
    $friends_off = pva_call( $service, 'owner-member', 'friend', 5, false );
    pva_assert( is_wp_error( $friends_off ) && 'profile_view_as_unavailable' === $friends_off->get_error_code() && 400 === pva_error_status( $friends_off ), 'view_as=friend is a 400 profile_view_as_unavailable when friendships are off' );
    $friends_off_member = pva_call( $service, 'owner-member', 'member', 5 );
    $friends_off_real = pva_call( $service, 'owner-member', null, 7 );
    pva_assert( is_array( $friends_off_member ) && $friends_off_member === $friends_off_real, 'view_as=member still matches another member with friendships off' );
    $GLOBALS['pva_friends_active'] = true;

    // Unreadable levels and unreadable field settings fail closed.
    $GLOBALS['pva_levels_unreadable'][5] = true;
    $unreadable_member = pva_call( $service, 'owner-member', 'member', 5 );
    $unreadable_real = pva_call( $service, 'owner-member', null, 7 );
    pva_assert( is_array( $unreadable_member ) && $unreadable_member === $unreadable_real, 'unreadable levels match a member who sees only the name field' );
    pva_assert( [ 1 ] === pva_field_ids( $unreadable_member ), 'unreadable levels leave only the name field' );
    pva_assert( ! array_key_exists( 'profile_email', $unreadable_member ), 'unreadable levels hide the contact email' );
    pva_assert_no_private_profile_keys( $unreadable_member );
    $GLOBALS['pva_levels_unreadable'] = [];

    $GLOBALS['pva_fields_fail'] = true;
    do_action( 'xprofile_fields_saved_field' );
    $unreadable_settings = pva_call( $service, 'owner-member', 'member', 5 );
    pva_assert( is_wp_error( $unreadable_settings ) && 'profile_view_as_unavailable' === $unreadable_settings->get_error_code() && 503 === pva_error_status( $unreadable_settings ), 'a view that cannot be prepared must say so' );
    $GLOBALS['pva_fields_fail'] = false;
    do_action( 'xprofile_fields_saved_field' );

    // A field hidden by another plugin stays hidden.
    $foreign_filter = static function ( $hidden, $displayed = 0, $current = 0 ) {
        $hidden = is_array( $hidden ) ? $hidden : [];
        if ( 5 === (int) $displayed ) {
            $hidden[] = 10;
            $hidden[] = 11;
        }
        return $hidden;
    };
    add_filter( 'bp_xprofile_get_hidden_fields_for_user', $foreign_filter, 10, 3 );
    pva_assert( IARF_Profile_Visibility::has_other_filter(), 'the foreign hidden-field filter is detected' );
    $foreign_member = pva_call( $service, 'owner-member', 'member', 5 );
    $foreign_real = pva_call( $service, 'owner-member', null, 7 );
    $foreign_friend = pva_call( $service, 'owner-member', 'friend', 5 );
    $foreign_real_friend = pva_call( $service, 'owner-member', null, 6 );
    pva_assert( $foreign_member === $foreign_real && $foreign_friend === $foreign_real_friend, 'foreign hidden fields match real viewers' );
    pva_assert( ! in_array( 10, pva_field_ids( $foreign_member ), true ), 'a public field hidden by another plugin stays hidden from view_as=member' );
    pva_assert( ! in_array( 11, pva_field_ids( $foreign_member ), true ), 'a loggedin field hidden by another plugin stays hidden from view_as=member' );
    pva_assert( ! in_array( 10, pva_field_ids( $foreign_friend ), true ), 'a public field hidden by another plugin stays hidden from view_as=friend' );
    pva_assert( ! in_array( 11, pva_field_ids( $foreign_friend ), true ), 'a loggedin field hidden by another plugin stays hidden from view_as=friend' );
    $projection->semantics_managed = false;
    $foreign_legacy = pva_call( $service, 'owner-member', 'member', 5 );
    $foreign_legacy_real = pva_call( $service, 'owner-member', null, 7 );
    pva_assert( $foreign_legacy === $foreign_legacy_real, 'legacy projection matches a real member with foreign hidden fields' );
    pva_assert( ! array_key_exists( 'profile_email', $foreign_legacy ), 'a foreign hidden email field also stays out of the legacy email lookup' );
    $projection->semantics_managed = true;
    remove_filter( 'bp_xprofile_get_hidden_fields_for_user', $foreign_filter, 10 );
    pva_assert( ! IARF_Profile_Visibility::has_other_filter(), 'removing the foreign filter restores the rule' );
    $after_foreign = pva_call( $service, 'owner-member', 'member', 5 );
    pva_assert( [ 1, 10, 11 ] === pva_field_ids( $after_foreign ), 'removing the foreign filter restores the public field' );

    // Second filter: view_as uses the somebody-else projection, not self.
    $crafted = [
        'id' => 5,
        'name' => 'Owner Member',
        'slug' => 'owner-member',
        'profile_catalogue_available' => true,
        'profile_semantics_managed' => true,
        'profile_catalogue' => [ 'catalogue_revision' => 'rev-5', 'native_signature' => 'sig-5' ],
        'account_email' => 'owner-private@example.test',
        'email' => 'owner-private@example.test',
        'profile_email' => 'contact@example.test',
        'friendship_status' => 'not_friends',
        'profile_completion_required' => true,
        'xprofile_groups' => [
            [
                'id' => 8,
                'name' => 'Profile',
                'fields' => [
                    [
                        'id' => 10,
                        'name' => 'Biography',
                        'value' => 'Public value',
                        'raw_value' => 'Public value',
                        'options' => [ [ 'id' => 0, 'name' => 'Option' ] ],
                        'visibility' => [ 'level' => 'public', 'can_change' => true, 'choices' => [ 'public', 'loggedin', 'friends', 'adminsonly' ] ],
                        'can_edit' => true,
                    ],
                ],
            ],
        ],
    ];
    $enforcer = pva_enforcer();
    $repository = pva_repository();
    $owner_request = pva_request( 'owner-member', null, 5 );
    [ , $owner_resource ] = $repository->resolve( $owner_request, $entry );
    pva_assert( 'member.self' === $owner_resource->attribute( 'projection' ), 'owner without view_as resolves to member.self' );
    pva_assert( null === $enforcer->authorize( null, $owner_request, $owner_request->get_route(), [] ), 'owner read is allowed' );
    $owner_projected = $enforcer->after_callbacks( new WP_REST_Response( $crafted ), [], $owner_request );
    $owner_projected = $enforcer->post_dispatch( $owner_projected, null, $owner_request );
    $owner_projected_data = $owner_projected->get_data();
    pva_assert( 'owner-private@example.test' === ( $owner_projected_data['account_email'] ?? null ), 'self projection keeps account email' );
    pva_assert( 'Public value' === ( $owner_projected_data['xprofile_groups'][0]['fields'][0]['raw_value'] ?? null ), 'self projection keeps raw values' );
    pva_assert( is_array( $owner_projected_data['profile_catalogue'] ?? null ), 'self projection keeps catalogue tokens' );
    pva_assert( is_array( $owner_projected_data['xprofile_groups'][0]['fields'][0]['visibility'] ?? null ), 'self projection keeps visibility metadata' );

    $view_request = pva_request( 'owner-member', 'member', 5 );
    [ , $view_resource ] = $repository->resolve( $view_request, $entry );
    pva_assert( 'member.viewer' === $view_resource->attribute( 'projection' ), 'view_as keeps the route map viewer projection instead of member.self' );
    pva_assert( true === $view_resource->bool_attribute( 'view_as' ), 'view_as resource carries the pretended viewer fact' );
    pva_assert( null === $enforcer->authorize( null, $view_request, $view_request->get_route(), [] ), 'owner view_as read is allowed' );
    $view_projected = $enforcer->after_callbacks( new WP_REST_Response( $crafted ), [], $view_request );
    $view_projected = $enforcer->post_dispatch( $view_projected, null, $view_request );
    $view_projected_data = $view_projected->get_data();
    pva_assert( ! array_key_exists( 'account_email', $view_projected_data ) && ! array_key_exists( 'email', $view_projected_data ), 'view_as projection drops account email even if the service emitted it' );
    pva_assert( ! array_key_exists( 'profile_catalogue', $view_projected_data ) && ! array_key_exists( 'profile_completion_required', $view_projected_data ), 'view_as projection drops catalogue and editor flags' );
    $view_projected_field = $view_projected_data['xprofile_groups'][0]['fields'][0] ?? [];
    pva_assert( ! array_key_exists( 'raw_value', $view_projected_field ) && ! array_key_exists( 'options', $view_projected_field ) && ! array_key_exists( 'visibility', $view_projected_field ), 'view_as projection drops raw values, options and visibility' );
    pva_assert( 'contact@example.test' === ( $view_projected_data['profile_email'] ?? null ), 'view_as projection keeps the visibility-filtered profile email' );
    pva_assert( 'not_friends' === ( $view_projected_data['friendship_status'] ?? null ), 'view_as projection keeps the viewer friendship state' );
    $other_request = pva_request( 'owner-member', null, 7 );
    [ , $other_resource ] = $repository->resolve( $other_request, $entry );
    pva_assert( 'member.viewer' === $other_resource->attribute( 'projection' ), 'another member resolves to member.viewer' );
    pva_assert( null === $enforcer->authorize( null, $other_request, $other_request->get_route(), [] ), 'other member read is allowed' );
    $other_projected = $enforcer->after_callbacks( new WP_REST_Response( $crafted ), [], $other_request );
    pva_assert( $view_projected_data === $other_projected->get_data(), 'view_as projection matches another member projection for the same payload' );

    // No caching or response state bleed between views.
    $view_response = pva_call( $service, 'owner-member', 'member', 5 );
    $owner_request = pva_request( 'owner-member', null, 5 );
    $enforcer = pva_enforcer();
    $enforcer->authorize( null, $owner_request, $owner_request->get_route(), [] );
    $owner_response = $enforcer->after_callbacks( new WP_REST_Response( $owner_first ), [], $owner_request );
    $owner_response = $enforcer->post_dispatch( $owner_response, null, $owner_request );
    pva_assert( 'owner-private@example.test' === ( $owner_response->get_data()['account_email'] ?? null ), 'owner response after view_as is not contaminated' );
    pva_assert( $view_response === $real_member, 'view_as response after owner reads is not contaminated' );
    $view_request = pva_request( 'owner-member', 'member', 5 );
    $enforcer = pva_enforcer();
    $enforcer->authorize( null, $view_request, $view_request->get_route(), [] );
    $view_response = $enforcer->after_callbacks( new WP_REST_Response( $view_member ), [], $view_request );
    $view_response = $enforcer->post_dispatch( $view_response, null, $view_request );
    $headers = $view_response->get_headers();
    pva_assert( 'no-store, private' === ( $headers['Cache-Control'] ?? null ), 'view_as response is never cached' );
    pva_assert( ! isset( $headers['ETag'] ), 'view_as response has no validator a cache could share' );
    pva_assert( 'Authorization, Cookie' === ( $headers['Vary'] ?? null ), 'view_as response varies by viewer credentials' );

    // Member badges and status flags follow the same visibility as the profile fields.
    $projection->directory_context = pva_directory_context();
    $owner_badges = pva_call( $service, 'owner-member', null, 5 );
    $member_badges = pva_call( $service, 'owner-member', null, 7 );
    $friend_badges = pva_call( $service, 'owner-member', null, 6 );
    $view_member_badges = pva_call( $service, 'owner-member', 'member', 5 );
    $view_friend_badges = pva_call( $service, 'owner-member', 'friend', 5 );
    pva_assert( [ 'public', 'friend', 'admin' ] === array_column( $owner_badges['member_badges'] ?? [], 'id' ), 'the owner sees badges from their own visible values in rule order' );
    pva_assert( [ 'public' ] === array_column( $member_badges['member_badges'] ?? [], 'id' ), 'a member gets no badge from a hidden value' );
    pva_assert( [ 'public', 'friend' ] === array_column( $friend_badges['member_badges'] ?? [], 'id' ), 'a friend gets only badges from friend-visible values' );
    pva_assert( [ 'public' ] === array_column( $view_member_badges['member_badges'] ?? [], 'id' ), 'view_as=member gets no badge from a hidden value' );
    pva_assert( [ 'public', 'friend' ] === array_column( $view_friend_badges['member_badges'] ?? [], 'id' ), 'view_as=friend gets only friend-visible badges' );
    pva_assert( $view_member_badges === $member_badges && $view_friend_badges === $friend_badges, 'view_as matches a real viewer including badges and status flags' );
    pva_assert( [ 'Council Member' ] === ( $owner_badges['member_types_display'] ?? null ), 'member types use directory-card labels and omit hidden and unknown types' );
    pva_assert( true === ( pva_field_by_id( $owner_badges, 13 )['value_is_status'] ?? null ), 'a visible all-excluded field is marked as status' );
    pva_assert( ! array_key_exists( 'value_is_status', pva_field_by_id( $owner_badges, 10 ) ), 'a field whose value is not excluded is not marked as status' );
    pva_assert( ! array_key_exists( 'value_is_status', pva_field_by_id( $owner_badges, 12 ) ), 'a field with another value is not marked as status' );
    pva_assert( ! array_key_exists( 'value_is_status', pva_field_by_id( $member_badges, 12 ) ) && ! array_key_exists( 'value_is_status', pva_field_by_id( $member_badges, 13 ) ), 'hidden fields carry no status flag' );
    $projection->directory_context = null;

    echo 'Profile view_as test passed (' . (int) $GLOBALS['pva_assertions'] . " assertions).\n";
} catch ( Throwable $error ) {
    fwrite( STDERR, 'Profile view_as test failed: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
