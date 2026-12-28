<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}

final class WP_REST_Response {
    public function __construct( private $data ) {}
    public function get_data() { return $this->data; }
    public function set_data( $data ) { $this->data = $data; }
}

final class AdminMemberRequest {
    public function __construct( private array $params = [] ) {}
    public function get_param( $name ) { return $this->params[ $name ] ?? null; }
}

final class AdminMemberField {
    public object $data;
    public function __construct(
        public int $id,
        public string $name,
        public string $description,
        public string $type,
        public bool $is_required,
        $value
    ) {
        $this->data = (object) [ 'value' => serialize( $value ) ];
    }
    public function get_children(): array {
        if ( function_exists( 'admin_member_read_hook_fixture' ) ) admin_member_read_hook_fixture( 'options' );
        return [ (object) [ 'name' => 'Choice A' ], (object) [ 'name' => 'Choice B' ] ];
    }
}

$GLOBALS['admin_member_current_user'] = 0;
$GLOBALS['admin_member_manage_options'] = false;
$GLOBALS['admin_member_user_query_args'] = [];
$GLOBALS['admin_member_group_calls'] = [];
$GLOBALS['admin_member_canonical_calls'] = [];
$GLOBALS['admin_member_render_calls'] = [];
$GLOBALS['admin_member_effects'] = [];
$GLOBALS['admin_member_status'] = [
    1 => 'approved',
    2 => 'pending',
    3 => 'approved',
    4 => 'pending',
];
$GLOBALS['admin_member_users'] = [
    1 => (object) [
        'ID' => 1, 'display_name' => 'Alpha Member', 'user_login' => 'alpha', 'user_email' => 'alpha@example.test',
        'user_nicename' => 'alpha-member', 'user_registered' => '2026-01-01 10:00:00', 'user_pass' => 'hash-1',
        'session_tokens' => 'private-session-1', 'secret_field' => 'private-1',
    ],
    2 => (object) [
        'ID' => 2, 'display_name' => 'Beta Member', 'user_login' => 'beta-login', 'user_email' => 'beta@example.test',
        'user_nicename' => 'beta-member', 'user_registered' => '2026-02-01 10:00:00', 'user_pass' => 'hash-2',
        'session_tokens' => 'private-session-2', 'secret_field' => 'private-2',
    ],
    3 => (object) [
        'ID' => 3, 'display_name' => 'Gamma Member', 'user_login' => 'gamma-login', 'user_email' => 'gamma@example.test',
        'user_nicename' => 'gamma-member', 'user_registered' => '2026-03-01 10:00:00', 'user_pass' => 'hash-3',
        'session_tokens' => 'private-session-3', 'secret_field' => 'private-3',
    ],
    4 => (object) [
        'ID' => 4, 'display_name' => 'Delta Member', 'user_login' => 'delta-login', 'user_email' => 'delta@example.test',
        'user_nicename' => 'delta-member', 'user_registered' => '2026-03-01 10:00:00', 'user_pass' => 'hash-4',
        'session_tokens' => 'private-session-4', 'secret_field' => 'private-4',
    ],
    5 => (object) [
        'ID' => 5, 'display_name' => 'Epsilon Member', 'user_login' => 'epsilon-login', 'user_email' => 'epsilon@example.test',
        'user_nicename' => 'epsilon-member', 'user_registered' => '2026-03-01 10:00:00', 'user_pass' => 'hash-5',
        'session_tokens' => 'private-session-5', 'secret_field' => 'private-5',
    ],
];
$GLOBALS['admin_member_rendered'] = [
    101 => '+48 123 456',
    102 => 'contact@example.test',
    103 => 'iOS, Android',
    104 => 'they/them',
    105 => 'Application biography',
    106 => '',
    201 => '',
];
$GLOBALS['admin_member_groups'] = [
    (object) [
        'id' => 1,
        'name' => 'Registration',
        'fields' => [
            new AdminMemberField( 101, 'Phone', '', 'textbox', false, '+48 123 456' ),
            new AdminMemberField( 102, 'Email', '', 'textbox', false, 'contact@example.test' ),
            new AdminMemberField( 103, 'Apps', '', 'multiselectbox', false, [ 'iOS', 'Android' ] ),
            new AdminMemberField( 104, 'Pronouns', '', 'textbox', false, 'they/them' ),
            new AdminMemberField( 105, 'Biography', '', 'textarea', false, 'Application biography' ),
            new AdminMemberField( 106, 'Empty field', '', 'textbox', false, '' ),
        ],
    ],
    (object) [
        'id' => 2,
        'name' => 'Additional',
        'fields' => [
            new AdminMemberField( 201, 'Additional empty field', '', 'textarea', false, '' ),
        ],
    ],
];
// The owner-scoped group result omits this configured definition. Its fixture
// data is a sentinel so the admin completion path must fetch the selected owner.
$GLOBALS['admin_member_configuration_groups'] = [];
foreach ( $GLOBALS['admin_member_groups'] as $owner_group ) {
    $configuration_group = clone $owner_group;
    $configuration_group->fields = array_values( $owner_group->fields );
    if ( 1 === (int) $configuration_group->id ) {
        array_splice( $configuration_group->fields, 2, 0, [
            new AdminMemberField( 107, 'Configured registration field', '', 'textbox', false, 'CONFIGURATION_ONLY_SENTINEL' ),
        ] );
    }
    $GLOBALS['admin_member_configuration_groups'][] = $configuration_group;
}

final class BP_XProfile_ProfileData {
    public static function get_value_byid( $field_id, $user_id ) {
        $field_id = (int) $field_id;
        $user_id = (int) $user_id;
        $GLOBALS['admin_member_canonical_calls'][] = [ $field_id, $user_id ];
        if ( 107 !== $field_id ) return false;
        return 3 === $user_id ? 'linked-raw-user-3' : false;
    }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = 'iarf-network' ): string { return (string) $text; }
// The sign-up route lists the site's languages: an English site that names no others.
function get_option( $name, $default = false ) { return $default; }
function get_locale(): string { return 'en_US'; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function current_user_can( $capability ): bool {
    return 'manage_options' === $capability && ! empty( $GLOBALS['admin_member_manage_options'] );
}
function get_current_user_id(): int { return (int) $GLOBALS['admin_member_current_user']; }
function get_userdata( $user_id ) { return $GLOBALS['admin_member_users'][(int) $user_id] ?? false; }
function get_user_by( $field, $value ) {
    foreach ( $GLOBALS['admin_member_users'] as $user ) {
        if ( 'slug' === $field && $user->user_nicename === $value ) return $user;
    }
    return false;
}
function get_user_meta( $user_id, $key, $single = false ) {
    if ( 'iarf_address_state' === $key ) return $GLOBALS['admin_member_address'][(int) $user_id] ?? '';
    return 'iarf_approval_status' === $key ? ( $GLOBALS['admin_member_status'][(int) $user_id] ?? '' ) : '';
}
function iarf_user_approval_status( $user_id ) {
    $status = get_user_meta( $user_id, 'iarf_approval_status', true );
    return '' === $status ? 'approved' : $status;
}
function bp_is_active( $component ): bool { return false; }
function iarf_user_is_site_administrator( $user_id ): bool { return (int) $user_id === 99; }
function iarf_user_is_approved( $user_id ): bool {
    return iarf_user_is_site_administrator( $user_id ) || iarf_user_approval_status( $user_id ) === 'approved';
}
function iarf_account_email_status( $kind, $user_id, $recipient_id ): string {
    return 'account_approved' === $kind && (int) $user_id === 4 && (int) $recipient_id === 4 ? 'failed' : '';
}
function iarf_get_extended_member_data( $user_id, $viewer_id = null ): array {
    return [ 'bio' => 'extended-' . (int) $user_id, 'viewer' => $viewer_id ];
}
function get_avatar_url( $user_id, $args = [] ): string { return 'https://example.test/avatar/' . (int) $user_id; }
function rest_ensure_response( $value ) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value ); }
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_email( $value ): string { return filter_var( (string) $value, FILTER_VALIDATE_EMAIL ) ?: ''; }
function maybe_unserialize( $value ) {
    if ( ! is_string( $value ) ) return $value;
    $unserialized = @unserialize( $value );
    return false === $unserialized && 'b:0;' !== $value ? $value : $unserialized;
}
function bp_get_profile_field_data( $args ): string {
    if ( function_exists( 'admin_member_read_hook_fixture' ) ) admin_member_read_hook_fixture( 'render' );
    $field_id = (int) $args['field'];
    $user_id = (int) $args['user_id'];
    $GLOBALS['admin_member_render_calls'][] = [ $field_id, $user_id ];
    if ( 107 === $field_id ) return 3 === $user_id ? 'linked-rendered-user-3' : '';
    return $GLOBALS['admin_member_rendered'][ $field_id ] ?? '';
}
function bp_xprofile_get_groups( $args ): array {
    if ( function_exists( 'admin_member_read_hook_fixture' ) ) {
        admin_member_read_hook_fixture( empty( $args['fetch_field_data'] ) ? 'configured_groups' : 'owner_groups' );
    }
    $GLOBALS['admin_member_group_calls'][] = $args;
    if ( 0 === (int) ( $args['user_id'] ?? -1 ) && false === ( $args['fetch_field_data'] ?? true ) ) {
        return $GLOBALS['admin_member_configuration_groups'];
    }
    return $GLOBALS['admin_member_groups'];
}
function bp_xprofile_get_hidden_fields_for_user( $user_id, $viewer_id ): array { return []; }
function xprofile_get_field_data( $field_id, $user_id ) {
    return 102 === (int) $field_id ? 'contact@example.test' : false;
}
function iarf_get_xprofile_field_id( $names ): int {
    return in_array( 'Email', (array) $names, true ) ? 102 : 0;
}
function iarf_get_entity_url_by_name( $name ): string { return 'https://example.test/entity/' . rawurlencode( (string) $name ); }
function bp_get_user_has_avatar( $user_id ): bool { return true; }
function register_rest_route( $namespace, $route, $definition ) {
    $GLOBALS['admin_member_routes'][] = [ $namespace, $route, $definition ];
    return true;
}
function update_user_meta( ...$args ) { $GLOBALS['admin_member_effects'][] = 'update_user_meta'; }
function wp_update_user( ...$args ) { $GLOBALS['admin_member_effects'][] = 'wp_update_user'; }
function wp_delete_user( ...$args ) { $GLOBALS['admin_member_effects'][] = 'wp_delete_user'; }
function wp_mail( ...$args ) { $GLOBALS['admin_member_effects'][] = 'wp_mail'; }
function iarf_send_approval_welcome_email( ...$args ) { $GLOBALS['admin_member_effects'][] = 'approval_email'; }
function iarf_send_pending_email( ...$args ) { $GLOBALS['admin_member_effects'][] = 'pending_email'; }

final class WP_User_Query {
    private array $results = [];
    private int $total = 0;
    public function __construct( array $args ) {
        $GLOBALS['admin_member_user_query_args'][] = $args;
        $users = array_values( $GLOBALS['admin_member_users'] );
        if ( isset( $args['meta_key'] ) ) {
            $users = array_values( array_filter( $users, static function( $user ) use ( $args ) {
                return get_user_meta( $user->ID, $args['meta_key'], true ) === $args['meta_value'];
            } ) );
        }
        if ( ! empty( $args['search'] ) ) {
            $needle = trim( $args['search'], '*' );
            $columns = $args['search_columns'] ?? [ 'user_login', 'user_email', 'user_url', 'user_nicename' ];
            $users = array_values( array_filter( $users, static function( $user ) use ( $needle, $columns ) {
                foreach ( $columns as $column ) {
                    if ( isset( $user->{$column} ) && false !== stripos( (string) $user->{$column}, $needle ) ) return true;
                }
                return false;
            } ) );
        }
        usort( $users, static function( $left, $right ) {
            $registered_order = strcmp( $right->user_registered, $left->user_registered );
            return 0 !== $registered_order ? $registered_order : ( $right->ID <=> $left->ID );
        } );
        $this->total = count( $users );
        $offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
        $number = (int) ( $args['number'] ?? -1 );
        $this->results = $number < 0 ? array_slice( $users, $offset ) : array_slice( $users, $offset, $number );
    }
    public function get_results(): array { return $this->results; }
    public function get_total(): int { return $this->total; }
}

if ( ! function_exists( 'sanitize_key' ) ) { function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); } }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';
require __DIR__ . '/fixtures/member_projection_manager_stub.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';

function admin_member_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Admin member read test failed: {$message}\n" );
        exit( 1 );
    }
}
function admin_member_data( $response ): array {
    return $response instanceof WP_REST_Response ? $response->get_data() : (array) $response;
}
function admin_member_assert_no_secrets( $value ): void {
    $secret_keys = [ 'user_pass', 'password', 'session_tokens', 'token', 'secret_field' ];
    if ( is_array( $value ) ) {
        foreach ( $value as $key => $nested ) {
            admin_member_assert( ! in_array( (string) $key, $secret_keys, true ), 'secret key leaked: ' . $key );
            admin_member_assert_no_secrets( $nested );
        }
    } elseif ( is_object( $value ) ) {
        admin_member_assert( ! $value instanceof WP_User_Query, 'query object escaped into response' );
        admin_member_assert_no_secrets( get_object_vars( $value ) );
    }
}

$admin_member_projection = new MemberProjectionServiceStub();
$admin_member_projection->decorate_fields = true;
$service = new IARF_Member_Service( new IARF_Profile_Manager_Module( $admin_member_projection ) );

$anonymous_list = $service->admin_get_users( new AdminMemberRequest() );
admin_member_assert( is_wp_error( $anonymous_list ) && $anonymous_list->get_error_data()['status'] === 403, 'anonymous service call was not rejected with 403' );
$GLOBALS['admin_member_current_user'] = 8;
$member_detail = $service->admin_get_user( new AdminMemberRequest( [ 'id' => 1 ] ) );
admin_member_assert( is_wp_error( $member_detail ) && $member_detail->get_error_data()['status'] === 403, 'ordinary member detail call was not rejected with 403' );
admin_member_assert( count( $GLOBALS['admin_member_user_query_args'] ) === 0, 'unauthorized calls reached the user query' );
admin_member_assert(
    $GLOBALS['admin_member_group_calls'] === []
        && $GLOBALS['admin_member_canonical_calls'] === []
        && $GLOBALS['admin_member_render_calls'] === [],
    'unauthorized calls reached XProfile queries'
);

$GLOBALS['admin_member_current_user'] = 99;
$GLOBALS['admin_member_manage_options'] = true;

$page_one = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'page' => 1, 'per_page' => 2 ] ) ) );
$page_two = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'page' => 2, 'per_page' => 2 ] ) ) );
$page_three = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'page' => 3, 'per_page' => 2 ] ) ) );
admin_member_assert( array_column( $page_one['users'], 'id' ) === [ 5, 4 ], 'default registration ordering or ID tie-breaker is unstable on page one' );
admin_member_assert( array_column( $page_two['users'], 'id' ) === [ 3, 2 ], 'page two did not continue the stable order' );
admin_member_assert( array_column( $page_three['users'], 'id' ) === [ 1 ], 'page three did not return the final user' );
admin_member_assert( $page_one['total'] === 5 && $page_one['page'] === 1 && $page_one['per_page'] === 2 && $page_one['total_pages'] === 3, 'page metadata or total count is incorrect' );
admin_member_assert( $page_two['total'] === 5 && $page_three['total'] === 5, 'total count changed across pages' );
$first_query_args = $GLOBALS['admin_member_user_query_args'][0];
admin_member_assert(
    $first_query_args['orderby'] === [ 'user_registered' => 'DESC', 'ID' => 'DESC' ]
        && $first_query_args['offset'] === 0
        && $first_query_args['number'] === 2
        && $first_query_args['count_total'] === true,
    'WP_User_Query did not receive stable order and pagination arguments'
);

$summary_allowlist = [ 'id', 'name', 'email', 'registered', 'slug', 'login', 'avatar', 'approval_status', 'address_state', 'approval_email_status', 'registration_incomplete', 'extended' ];
foreach ( $page_one['users'] as $user_summary ) {
    admin_member_assert( array_keys( $user_summary ) === $summary_allowlist, 'summary returned fields outside its allowlist' );
    admin_member_assert( $user_summary['approval_email_status'] === ( 4 === $user_summary['id'] ? 'failed' : '' ), 'summary did not project approval email ledger status' );
    admin_member_assert( $user_summary['registration_incomplete'] === false, 'ordinary accounts were marked as incomplete registrations' );
    admin_member_assert( $user_summary['extended']['viewer'] === 99, 'summary did not use the admin viewer context for extended data' );
    admin_member_assert_no_secrets( $user_summary );
}

$pending = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'status' => 'pending', 'per_page' => 10 ] ) ) );
admin_member_assert( array_column( $pending['users'], 'id' ) === [ 4, 2 ], 'pending status did not include pending accounts in stable order' );
admin_member_assert( $pending['total'] === 2 && $pending['total_pages'] === 1, 'pending total metadata is incorrect' );
$pending_args = end( $GLOBALS['admin_member_user_query_args'] );
admin_member_assert( ($pending_args['meta_key'] ?? '') === 'iarf_approval_status' && ($pending_args['meta_value'] ?? '') === 'pending', 'pending status did not constrain the query by approval metadata' );

// The address filter: unconfirmed addresses from sign-ups fourteen days ago or earlier.
$GLOBALS['admin_member_address'] = [ 2 => 'unconfirmed' ];
$overdue = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'status' => 'address_overdue', 'per_page' => 10 ] ) ) );
$overdue_args = end( $GLOBALS['admin_member_user_query_args'] );
admin_member_assert( ($overdue_args['meta_key'] ?? '') === 'iarf_address_state' && ($overdue_args['meta_value'] ?? '') === 'unconfirmed', 'the overdue filter limits the query to unconfirmed addresses' );
admin_member_assert( ($overdue_args['date_query'][0]['column'] ?? '') === 'user_registered' && ($overdue_args['date_query'][0]['before'] ?? '') === '14 days ago', 'the overdue filter counts fourteen days from sign-up' );
admin_member_assert( array_column( $overdue['users'], 'id' ) === [ 2 ] && 'unconfirmed' === $overdue['users'][0]['address_state'], 'the overdue filter lists the unconfirmed member with its address state' );
$GLOBALS['admin_member_address'] = [];

$all = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'status' => 'all' ] ) ) );
admin_member_assert( $all['total'] === 5 && count( $all['users'] ) === 5, 'all status omitted pending or legacy accounts' );
admin_member_assert( $all['users'][0]['approval_status'] === 'approved', 'missing approval metadata was not projected as legacy-approved' );
$all_args = end( $GLOBALS['admin_member_user_query_args'] );
admin_member_assert( ! isset( $all_args['meta_key'] ), 'all status was incorrectly constrained to one approval state' );

$search_cases = [
    [ 'search' => '  Gamma Member  ', 'expected' => 3 ],
    [ 'search' => '  beta-login  ', 'expected' => 2 ],
    [ 'search' => '  DELTA@EXAMPLE.TEST  ', 'expected' => 4 ],
];
foreach ( $search_cases as $case ) {
    $found = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'search' => $case['search'] ] ) ) );
    admin_member_assert( array_column( $found['users'], 'id' ) === [ $case['expected'] ], 'trimmed search did not match display name, login, or account email' );
    $search_args = end( $GLOBALS['admin_member_user_query_args'] );
    admin_member_assert( $search_args['search'] === '*' . trim( $case['search'] ) . '*', 'search input was not trimmed and wildcarded' );
    admin_member_assert( $search_args['search_columns'] === [ 'display_name', 'user_login', 'user_email' ], 'search columns differ from the service contract' );
}
$long_search = str_repeat( 'x', 120 );
$service->admin_get_users( new AdminMemberRequest( [ 'search' => $long_search ] ) );
$long_search_args = end( $GLOBALS['admin_member_user_query_args'] );
admin_member_assert( strlen( trim( $long_search_args['search'], '*' ) ) === 100, 'search was not capped at 100 characters' );

$empty_page = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'page' => 20, 'per_page' => 2 ] ) ) );
admin_member_assert( $empty_page['users'] === [] && $empty_page['total'] === 5, 'empty page was not a normal paginated result' );
$bounded_page = admin_member_data( $service->admin_get_users( new AdminMemberRequest( [ 'page' => 0, 'per_page' => 150 ] ) ) );
admin_member_assert( $bounded_page['page'] === 1 && $bounded_page['per_page'] === 100, 'page/per_page bounds were not enforced by the service' );
$invalid_status = $service->admin_get_users( new AdminMemberRequest( [ 'status' => 'blocked' ] ) );
admin_member_assert( is_wp_error( $invalid_status ) && $invalid_status->get_error_data()['status'] === 400, 'invalid status was not rejected' );

$missing = $service->admin_get_user( new AdminMemberRequest( [ 'id' => 999 ] ) );
admin_member_assert( is_wp_error( $missing ) && $missing->get_error_data()['status'] === 404 && $missing->get_error_message() === 'Member not found.', 'missing account did not return the stable 404 error' );
$detail = admin_member_data( $service->admin_get_user( new AdminMemberRequest( [ 'id' => 4 ] ) ) );
admin_member_assert( $detail['approval_email_status'] === 'failed', 'detail did not project approval email ledger status' );
admin_member_assert( count( $admin_member_projection->calls ) === 1, 'admin detail must project its completed profile exactly once' );
$first_projection = $admin_member_projection->calls[0];
$first_projection_fields = [];
foreach ( $first_projection['groups'] as $group ) {
    foreach ( $group['fields'] as $field ) $first_projection_fields[(int) $field['id']] = $field;
}
admin_member_assert(
    $first_projection['owner_id'] === 4
        && $first_projection['context'] === 'admin'
        && count( $GLOBALS['admin_member_group_calls'] ) === 2
        && isset( $first_projection_fields[107] )
        && $first_projection_fields[107]['raw_value'] === ''
        && ! array_key_exists( 'field_key', $first_projection_fields[107] ),
    'admin completion must precede the single projection and pass the selected owner value into projection'
);
admin_member_assert(
    $detail['id'] === 4
        && $detail['slug'] === 'delta-member'
        && $detail['login'] === 'delta-login'
        && $detail['name'] === 'Delta Member'
        && $detail['email'] === 'delta@example.test'
        && $detail['account_email'] === 'delta@example.test'
        && $detail['registered'] === '2026-03-01 10:00:00'
        && $detail['approval_status'] === 'pending',
    'detail projection omitted account fields or failed to retain a pending account'
);
admin_member_assert( $detail['profile_email'] === 'contact@example.test', 'XProfile contact email was not retained alongside account email' );
admin_member_assert( $detail['xprofile_groups'][0]['name'] === 'Registration' && $detail['xprofile_groups'][1]['name'] === 'Additional', 'detail did not reuse all configured XProfile groups' );
$profile_fields = [];
foreach ( $detail['xprofile_groups'] as $group ) {
    foreach ( $group['fields'] as $field ) $profile_fields[(int) $field['id']] = $field;
}
admin_member_assert( array_keys( $profile_fields ) === [ 101, 102, 107, 103, 104, 105, 106, 201 ], 'detail omitted configured registration fields or inserted a missing field out of order' );
$profile_field_ids = [];
foreach ( $detail['xprofile_groups'] as $group ) {
    foreach ( $group['fields'] as $field ) $profile_field_ids[] = (int) $field['id'];
}
admin_member_assert( count( $profile_field_ids ) === count( array_unique( $profile_field_ids ) ), 'detail duplicated an existing or configured profile field' );
admin_member_assert( $profile_fields[101]['raw_value'] === '+48 123 456' && $profile_fields[101]['value'] === '+48 123 456', 'phone raw/rendered values were not retained' );
admin_member_assert( $profile_fields[102]['raw_value'] === 'contact@example.test', 'XProfile email raw value was omitted' );
admin_member_assert( $profile_fields[103]['raw_value'] === [ 'iOS', 'Android' ] && $profile_fields[103]['value'] === 'iOS, Android', 'array-valued app choices were not retained' );
admin_member_assert( $profile_fields[104]['raw_value'] === 'they/them', 'pronouns value was omitted' );
admin_member_assert( $profile_fields[105]['raw_value'] === 'Application biography' && $detail['xprofile']['bio'] === 'Application biography', 'biography was omitted from detailed projection' );
admin_member_assert( $profile_fields[106]['raw_value'] === '' && $profile_fields[106]['value'] === '', 'empty configured field value was omitted' );
admin_member_assert( $profile_fields[201]['raw_value'] === '', 'empty value in a second configured group was omitted' );
admin_member_assert( $profile_fields[107]['raw_value'] === '' && $profile_fields[107]['value'] === '', 'empty canonical value for a field omitted by the owner query was not normalized' );
admin_member_assert( $profile_fields[107]['field_key'] === 'fixture.field.107', 'completed admin field did not receive projection metadata' );
admin_member_assert( false === strpos( var_export( $detail, true ), 'CONFIGURATION_ONLY_SENTINEL' ), 'configuration fixture data leaked into the empty owner projection' );
admin_member_assert( $profile_fields[103]['options'] !== [], 'admin field options were omitted' );
admin_member_assert(
    $GLOBALS['admin_member_group_calls'][0]['user_id'] === 4
        && $GLOBALS['admin_member_group_calls'][0]['fetch_fields'] === true
        && $GLOBALS['admin_member_group_calls'][0]['fetch_field_data'] === true
        && $GLOBALS['admin_member_group_calls'][0]['hide_empty_groups'] === false
        && $GLOBALS['admin_member_group_calls'][0]['hide_empty_fields'] === false,
    'admin detail did not request owner-scoped profile data'
);
admin_member_assert(
    $GLOBALS['admin_member_group_calls'][1] === [
        'user_id' => 0,
        'fetch_fields' => true,
        'fetch_field_data' => false,
        'hide_empty_groups' => false,
        'hide_empty_fields' => false,
        'exclude_fields' => [],
    ],
    'admin completion did not request unscoped field definitions without owner data'
);
admin_member_assert( $GLOBALS['admin_member_canonical_calls'] === [ [ 107, 4 ] ], 'canonical raw-value getter did not receive the selected owner ID exactly once' );
admin_member_assert( $detail['extended']['viewer'] === 99, 'detail did not pass the administrator viewer to the existing helper' );
admin_member_assert_no_secrets( $detail );

$second_owner_detail = admin_member_data( $service->admin_get_user( new AdminMemberRequest( [ 'id' => 3 ] ) ) );
admin_member_assert( count( $admin_member_projection->calls ) === 2, 'each admin detail projects once' );
$second_projection_fields = [];
foreach ( $admin_member_projection->calls[1]['groups'] as $group ) {
    foreach ( $group['fields'] as $field ) $second_projection_fields[(int) $field['id']] = $field;
}
admin_member_assert(
    $admin_member_projection->calls[1]['owner_id'] === 3
        && $second_projection_fields[107]['raw_value'] === 'linked-raw-user-3',
    'admin projection input value must remain scoped to the second selected owner'
);
$second_owner_linked_field = null;
foreach ( $second_owner_detail['xprofile_groups'] as $group ) {
    foreach ( $group['fields'] as $field ) {
        if ( 107 === (int) $field['id'] ) $second_owner_linked_field = $field;
    }
}
admin_member_assert(
    is_array( $second_owner_linked_field )
        && $second_owner_linked_field['raw_value'] === 'linked-raw-user-3'
        && $second_owner_linked_field['value'] === 'linked-rendered-user-3'
        && $second_owner_linked_field['field_key'] === 'fixture.field.107',
    'configured field used viewer/configuration data instead of the requested owner value'
);
admin_member_assert(
    $GLOBALS['admin_member_canonical_calls'] === [ [ 107, 4 ], [ 107, 3 ] ],
    'canonical raw-value getter did not receive each requested owner ID'
);
$rendered_canonical_calls = array_values( array_filter(
    $GLOBALS['admin_member_render_calls'],
    static function( $call ) { return 107 === $call[0]; }
) );
admin_member_assert(
    $rendered_canonical_calls === [ [ 107, 4 ], [ 107, 3 ] ],
    'rendered-value getter did not receive each requested owner ID exactly once'
);

$configuration_before_missing_group = $GLOBALS['admin_member_configuration_groups'];
array_unshift( $GLOBALS['admin_member_configuration_groups'], (object) [
    'id' => 3,
    'name' => 'Configured-only group',
    'fields' => [ new AdminMemberField( 301, 'Configured-only field', '', 'textbox', false, 'CONFIGURATION_ONLY_SENTINEL' ) ],
] );
$missing_group_detail = admin_member_data( $service->admin_get_user( new AdminMemberRequest( [ 'id' => 4 ] ) ) );
admin_member_assert(
    array_column( $missing_group_detail['xprofile_groups'], 'id' ) === [ 3, 1, 2 ],
    'a fully omitted configured group was not restored in configured order'
);
$restored_group_field = $missing_group_detail['xprofile_groups'][0]['fields'][0];
admin_member_assert(
    $restored_group_field['id'] === 301 && $restored_group_field['raw_value'] === '' && $restored_group_field['value'] === '',
    'a fully omitted group used configuration fixture data instead of its owner value'
);
admin_member_assert(
    json_encode( $missing_group_detail['xprofile_groups'][1] ) === json_encode( $detail['xprofile_groups'][0] )
        && json_encode( $missing_group_detail['xprofile_groups'][2] ) === json_encode( $detail['xprofile_groups'][1] ),
    'restoring an omitted group changed existing group or field projections'
);
$GLOBALS['admin_member_configuration_groups'] = $configuration_before_missing_group;

$controller = new IARF_Member_Controller( $service );
$controller->register_routes();
$users_route = null;
$detail_route = null;
foreach ( $GLOBALS['admin_member_routes'] as [ $namespace, $route, $definition ] ) {
    if ( 'iarf/v1' !== $namespace ) continue;
    if ( '/admin/users' === $route && 'GET' === $definition['methods'] ) $users_route = $definition;
    if ( '/admin/users/(?P<id>\\d+)' === $route && 'GET' === $definition['methods'] ) $detail_route = $definition;
}
admin_member_assert( is_array( $users_route ) && is_array( $detail_route ), 'admin collection/detail GET routes were not registered' );
admin_member_assert( $users_route['callback'] === [ $service, 'admin_get_users' ], 'admin collection route is wired to the wrong service method' );
admin_member_assert( $detail_route['callback'] === [ $service, 'admin_get_user' ], 'admin detail route is wired to the wrong service method' );
admin_member_assert( $users_route['args']['status']['enum'] === [ 'all', 'pending', 'address_overdue', 'suspended' ], 'collection route status enum is incorrect' );
admin_member_assert( $users_route['args']['per_page']['maximum'] === 100 && $users_route['args']['search']['maxLength'] === 100, 'collection route bounds are incorrect' );
$GLOBALS['admin_member_manage_options'] = false;
admin_member_assert( ! call_user_func( $users_route['permission_callback'] ), 'collection route did not enforce manage_options' );
admin_member_assert( ! call_user_func( $detail_route['permission_callback'] ), 'detail route did not enforce manage_options' );

$inventory = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true, 512, JSON_THROW_ON_ERROR );
foreach ( [
    '/iarf/v1/admin/users' => [ $users_route, 'admin_get_users', 'member_collection', 'list' ],
    '/iarf/v1/admin/users/(?P<id>\\d+)' => [ $detail_route, 'admin_get_user', 'member', 'view' ],
] as $path => [ $definition, $callback, $resource, $action ] ) {
    $matches = array_values( array_filter( $inventory['routes'], static function( $entry ) use ( $path ) {
        return $entry['path'] === $path && $entry['methods'] === [ 'GET' ];
    } ) );
    admin_member_assert( count( $matches ) === 1, 'admin read is missing a unique central access policy: ' . $path );
    $entry = $matches[0];
    foreach ( [ 'auth_class' => 'role_capability', 'required_capability' => 'manage_options', 'data_class' => 'administrator', 'cache_policy' => 'no-store', 'rate_policy' => 'administrator-read', 'idempotency' => 'safe', 'action' => $action ] as $key => $expected ) {
        admin_member_assert( $entry[$key] === $expected, 'admin read policy is unsafe or incorrect: ' . $key );
    }
    admin_member_assert( $entry['callback'] === 'IARF_Member_Service::' . $callback && $entry['resource']['type'] === $resource, 'admin read policy does not match its native handler' );
    $schema = [];
    foreach ( $definition['args'] as $name => $args ) {
        $schema[$name] = [ 'required' => ! empty( $args['required'] ), 'type' => $args['type'] ?? null ]
            + array_intersect_key( $args, array_flip( [ 'enum', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern', 'format' ] ) );
    }
    ksort( $schema );
    admin_member_assert( $entry['schema']['request'] === $schema, 'admin read policy schema drifted from the registered route' );
}

require __DIR__ . '/fixtures/member_read_hook_scope_assertions.php';

admin_member_assert( $GLOBALS['admin_member_effects'] === [], 'a GET operation wrote account/business state or sent email' );

echo "Admin member read test passed.\n";
