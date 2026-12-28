<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['email_admin_options'] = [ 'admin_email' => 'admin@example.test' ];
$GLOBALS['email_admin_routes'] = [];
$GLOBALS['email_admin_mail'] = null;
$GLOBALS['email_admin_user'] = (object) [ 'ID' => 7, 'user_email' => 'admin@example.test' ];
$GLOBALS['email_admin_rate_error'] = null;
$GLOBALS['email_admin_audits'] = [];
$GLOBALS['email_admin_hooks'] = [];
$GLOBALS['email_admin_filters'] = [];
require_once __DIR__ . '/email_settings_store_fixture.php';
$GLOBALS['wpdb'] = new EmailSettingsStoreFixtureWpdb();

function get_bloginfo( $show = '' ) { return 'Example Network'; }
function get_option( $key, $default = false ) {
    if ( 'iarf_email_settings_v1' === $key && isset( $GLOBALS['wpdb'] ) ) {
        $row = $GLOBALS['wpdb']->option_row( $key );
        return null === $row ? $default : maybe_unserialize( $row['option_value'] );
    }
    return $GLOBALS['email_admin_options'][ $key ] ?? $default;
}
function update_option( $key, $value, $autoload = false ) {
    $GLOBALS['email_admin_options'][ $key ] = $value;
    if ( 'iarf_email_settings_v1' === $key && isset( $GLOBALS['wpdb'] ) ) $GLOBALS['wpdb']->seed_option( $key, maybe_serialize( $value ), false === $autoload ? 'off' : 'on' );
    return true;
}
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ); }
function get_user_meta( $user_id, $key = '', $single = false ) { return $single ? '' : []; }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function apply_filters( $tag, $value, ...$arguments ) {
    $callbacks = $GLOBALS['email_admin_filters'][ $tag ] ?? [];
    ksort( $callbacks, SORT_NUMERIC );
    foreach ( $callbacks as $filters ) {
        foreach ( $filters as $filter ) {
            $args = array_slice( array_merge( [ $value ], $arguments ), 0, (int) $filter['accepted_args'] );
            $value = call_user_func_array( $filter['callback'], $args );
        }
    }
    return $value;
}
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['email_admin_filters'][ $tag ][ (int) $priority ][] = [ 'callback' => $callback, 'accepted_args' => (int) $accepted_args ];
}
function remove_filter( $tag, $callback, $priority = 10 ) {
    foreach ( $GLOBALS['email_admin_filters'][ $tag ][ (int) $priority ] ?? [] as $index => $filter ) {
        if ( $filter['callback'] === $callback ) unset( $GLOBALS['email_admin_filters'][ $tag ][ (int) $priority ][ $index ] );
    }
}
function sanitize_option( $option, $value ) { return apply_filters( 'sanitize_option_' . $option, $value, $option ); }
function maybe_serialize( $value ) {
    if ( is_array( $value ) || is_object( $value ) ) return serialize( $value );
    if ( is_string( $value ) && preg_match( '/^(?:a|O|C|s|E):/', $value ) ) {
        $decoded = @unserialize( $value, [ 'allowed_classes' => false ] );
        if ( false !== $decoded || 'b:0;' === $value ) return serialize( $value );
    }
    return $value;
}
function maybe_unserialize( $value ) {
    if ( ! is_string( $value ) || ! preg_match( '/^(?:a|O|C|s|E|b|i|d):/', $value ) ) return $value;
    $decoded = @unserialize( $value, [ 'allowed_classes' => false ] );
    return false !== $decoded || 'b:0;' === $value ? $decoded : $value;
}
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function wp_get_current_user() { return $GLOBALS['email_admin_user']; }
function get_current_user_id() { return (int) $GLOBALS['email_admin_user']->ID; }
function current_user_can( $capability ) { return 'manage_options' === $capability; }
function iarf_rate_limit_current_user( $bucket, $limit, $window ) { return $GLOBALS['email_admin_rate_error']; }
function iarf_security_audit_event( $event, $context = [] ) { $GLOBALS['email_admin_audits'][] = [ 'event' => $event, 'context' => $context ]; }
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
    $GLOBALS['email_admin_hooks'][ $tag ][ (int) $priority ][] = $callback;
}
function remove_action( $tag, $callback, $priority = 10 ) {
    foreach ( $GLOBALS['email_admin_hooks'][ $tag ][ (int) $priority ] ?? [] as $index => $registered ) {
        if ( $registered === $callback ) unset( $GLOBALS['email_admin_hooks'][ $tag ][ (int) $priority ][ $index ] );
    }
}
function do_email_admin_action( $tag, ...$args ) {
    $hooks = $GLOBALS['email_admin_hooks'][ $tag ] ?? [];
    ksort( $hooks, SORT_NUMERIC );
    foreach ( $hooks as $callbacks ) foreach ( $callbacks as $callback ) call_user_func_array( $callback, $args );
}
function do_action( $tag, ...$args ) { do_email_admin_action( $tag, ...$args ); }
// Cache ordering is checked with native WordPress in the acceptance harness.
function wp_cache_delete( $key, $group = '' ) { return true; }
function register_rest_route( $namespace, $route, $args ) { $GLOBALS['email_admin_routes'][] = [ $namespace, $route, $args ]; }
function wp_mail( $to, $subject, $body, $headers = [], $attachments = [] ) {
    $mailer = new class {
        public $AltBody = '';
        public $From = '';
        public $FromName = '';
        protected $ReplyTo = [];
        public $CustomHeader = [];
        public function getCustomHeaders() { return $this->CustomHeader; }
        public function getReplyToAddresses() { return $this->ReplyTo; }
        public function setReplyTo( $addresses ) { $this->ReplyTo = $addresses; }
    };
    $identity = IARF_Email_Identity_Resolver::resolve( 'account' );
    if ( $identity instanceof IARF_Email_Identity ) {
        $mailer->From = $identity->from_address();
        $mailer->FromName = $identity->from_name();
        if ( '' !== $identity->fixed_reply_to() ) $mailer->setReplyTo( [ $identity->fixed_reply_to() => $identity->from_name() ] );
    }
    do_email_admin_action( 'phpmailer_init', $mailer );
    $GLOBALS['email_admin_mail'] = compact( 'to', 'subject', 'body', 'headers', 'attachments', 'mailer' );
    return true;
}

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code, $message, $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
}
class WP_REST_Response {
    private $data;
    private $status;
    public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = (int) $status; }
    public function header() {}
    public function get_data() { return $this->data; }
    public function get_status() { return $this->status; }
}
class EmailAdminRequest {
    private $json;
    private $params;
    private $method;
    public function __construct( $json = [], $params = [], $method = 'POST' ) { $this->json = $json; $this->params = $params; $this->method = $method; }
    public function get_json_params() { return $this->json; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function get_method() { return $this->method; }
}

foreach ( [
    'class-email-stream-registry.php', 'class-email-identity.php', 'class-email-identity-resolver.php',
    'class-email-brand.php', 'class-email-settings-store.php', 'class-email-settings-service.php', 'class-outbound-email.php',
    'class-email-transport-result.php', 'interface-email-transport.php', 'class-wp-mail-transport.php',
    'class-email-schema.php', 'class-email-suppression-repository.php', 'class-email-unsubscribe-token-store.php',
    'class-email-subscription-service.php', 'class-email-reply-address.php', 'class-email-event-recorder.php', 'class-email-delivery-service.php',
    'class-email-admin-controller.php',
] as $file ) require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/' . $file;
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-notification-catalogue.php';

function email_admin_assert( bool $condition, string $message ): void {
    if ( ! $condition ) { fwrite( STDERR, "Email admin config test failed: {$message}\n" ); exit( 1 ); }
}

function email_admin_status( $response ): int {
    if ( $response instanceof WP_REST_Response ) return $response->get_status();
    if ( $response instanceof WP_Error ) return (int) ( $response->data['status'] ?? 0 );
    return 200;
}

function email_admin_route_endpoint( string $route, string $method ): ?array {
    foreach ( $GLOBALS['email_admin_routes'] as $registration ) {
        if ( $registration[1] !== $route ) continue;
        $definition = $registration[2];
        $endpoints = isset( $definition['methods'] ) ? [ $definition ] : $definition;
        foreach ( $endpoints as $endpoint ) {
            $methods = is_array( $endpoint['methods'] ?? null ) ? $endpoint['methods'] : [ $endpoint['methods'] ?? '' ];
            if ( in_array( $method, $methods, true ) ) return $endpoint;
        }
    }
    return null;
}

$identity = IARF_Email_Identity_Resolver::resolve( 'activity' );
email_admin_assert( $identity instanceof IARF_Email_Identity, 'generic site identity resolves' );
email_admin_assert( false === stripos( $identity->from_address(), 'iarf' ), 'generic default identity contains no IARF literal' );
email_admin_assert( false === stripos( $identity->from_address(), 'example.org' ), 'generic default identity contains no IARF domain' );
email_admin_assert( $identity->from_address() === 'wordpress@example.test', 'generic address derives from the site host' );

define( 'IARF_EMAIL_DEFAULT_FROM_ADDRESS', 'locked@example.test' );
define( 'IARF_EMAIL_DEFAULT_REPLY_TO', 'reply@example.test' );
define( 'IARF_EMAIL_IDENTITY_OVERRIDES', [ 'account' => [ 'from_name' => 'Host Identity', 'from_address' => 'account@example.test', 'fixed_reply_to' => 'account-reply@example.test' ] ] );
define( 'IARF_EMAIL_ALLOWED_FROM_DOMAINS', [ 'example.test' ] );
$defaults = IARF_Email_Settings_Service::default_settings();
email_admin_assert( count( $defaults['identities'] ) === 4, 'defaults expose the four configured identities' );
email_admin_assert( array_keys( $defaults['streams'] ) === array_keys( IARF_Email_Stream_Registry::all() ), 'defaults explicitly map every email stream' );
email_admin_assert( IARF_Email_Stream_Registry::mandatory_keys() === [ 'account', 'security', 'operational_roster' ], 'registry exposes the three mandatory streams' );
email_admin_assert( IARF_Email_Stream_Registry::is_mandatory( 'account' ) && ! IARF_Email_Stream_Registry::is_mandatory( 'digest' ), 'registry distinguishes mandatory and optional streams' );
email_admin_assert( $defaults['identities']['account']['from_address'] === 'account@example.test', 'specific identity From override takes precedence over the generic default' );
email_admin_assert( $defaults['identities']['account']['fixed_reply_to'] === 'account-reply@example.test', 'specific identity Reply-To override takes precedence over the generic default' );
email_admin_assert( IARF_Email_Settings_Service::locks()['identities.account.from_address'] === 'protected_identity', 'specific identity lock metadata wins over the generic default lock' );
email_admin_assert( $defaults['identities']['newsletter']['from_address'] === 'locked@example.test', 'generic default fills identities without a specific override' );
email_admin_assert( $defaults['streams']['newsletter']['enabled'] === false, 'newsletter is disabled until consent/campaign integration is configured' );
email_admin_assert( IARF_Email_Settings_Service::validate( array_merge( $defaults, [ 'unknown' => true ] ) )['unknown'] === 'Unknown email setting.', 'unknown top-level settings are rejected' );
$attempted_disable = $defaults;
$mandatory_streams = IARF_Email_Stream_Registry::mandatory_keys();
foreach ( $mandatory_streams as $mandatory_stream ) $attempted_disable['streams'][ $mandatory_stream ]['enabled'] = false;
$mandatory_errors = IARF_Email_Settings_Service::validate( $attempted_disable );
foreach ( $mandatory_streams as $mandatory_stream ) email_admin_assert( $mandatory_errors[ 'streams.' . $mandatory_stream . '.enabled' ] === 'This stream is mandatory and cannot be disabled.', 'mandatory stream disablement is rejected with a clear field error for ' . $mandatory_stream );
$before_mandatory_save = get_option( IARF_Email_Settings_Service::OPTION, [] );
email_admin_assert( empty( IARF_Email_Settings_Service::save( $attempted_disable )['ok'] ), 'mandatory stream disablement cannot be persisted' );
email_admin_assert( get_option( IARF_Email_Settings_Service::OPTION, [] ) === $before_mandatory_save, 'rejected mandatory disablement does not partially write settings' );
$stale_mandatory = $defaults;
$stale_mandatory['streams']['account']['enabled'] = false;
$stale_mandatory['streams']['security']['enabled'] = false;
$stale_mandatory['streams']['operational_roster']['enabled'] = false;
update_option( IARF_Email_Settings_Service::OPTION, $stale_mandatory, false );
$effective_stale = IARF_Email_Settings_Service::effective_settings();
foreach ( $mandatory_streams as $mandatory_stream ) email_admin_assert( $effective_stale['streams'][ $mandatory_stream ]['enabled'] === true, 'stale mandatory disablement is normalized on effective settings read for ' . $mandatory_stream );
update_option( IARF_Email_Settings_Service::OPTION, $defaults, false );
$bad = $defaults;
$bad['brand']['logo_url'] = "https://example.test/logo\n<img>";
email_admin_assert( isset( IARF_Email_Settings_Service::validate( $bad )['brand.logo_url'] ), 'line breaks and unsafe URLs are rejected' );
$bad = $defaults;
$bad['identities']['account']['from_name'] = "Bad\r\nBcc: attacker@example.test";
email_admin_assert( isset( IARF_Email_Settings_Service::validate( $bad )['identities.account.from_name'] ), 'identity header injection is rejected' );
$bad = $defaults;
$bad['identities']['account']['from_address'] = 'alerts@attacker.test';
email_admin_assert( isset( IARF_Email_Settings_Service::validate( $bad )['identities.account.from_address'] ), 'identity domains must respect the protected allowlist' );
$stored = $defaults;
$stored['identities']['account']['from_address'] = 'attacker@example.test';
update_option( IARF_Email_Settings_Service::OPTION, $stored, false );
email_admin_assert( IARF_Email_Settings_Service::effective_settings()['identities']['account']['from_address'] === 'account@example.test', 'protected identity values override stored values' );
email_admin_assert( empty( IARF_Email_Settings_Service::save( $stored )['ok'] ), 'locked value changes are rejected without partial writes' );

$saved = IARF_Email_Settings_Service::save( $defaults );
email_admin_assert( ! empty( $saved['ok'] ), 'valid complete settings save atomically' );
$public = IARF_Email_Settings_Service::public_settings();
email_admin_assert( isset( $public['brand'], $public['identities'], $public['streams'], $public['locks'] ), 'public settings include lock metadata and no secret section' );

$routes_before = count( $GLOBALS['email_admin_routes'] );
IARF_Email_Admin_Controller::register_routes();
email_admin_assert( count( $GLOBALS['email_admin_routes'] ) === $routes_before + 6, 'admin settings, status, suppression, and test routes are registered' );
foreach ( $GLOBALS['email_admin_routes'] as $route ) {
    email_admin_assert( strpos( $route[1], '/admin/email/' ) === 0, 'email routes stay under the admin email namespace' );
    email_admin_assert( is_callable( $route[2]['permission_callback'] ?? null ), 'email routes have an explicit admin permission callback' );
}
$post_settings = email_admin_route_endpoint( '/admin/email/settings', 'POST' );
$patch_settings = email_admin_route_endpoint( '/admin/email/settings', 'PATCH' );
$get_settings = email_admin_route_endpoint( '/admin/email/settings', 'GET' );
$get_status = email_admin_route_endpoint( '/admin/email/status', 'GET' );
$get_suppressions = email_admin_route_endpoint( '/admin/email/suppressions', 'GET' );
$post_test = email_admin_route_endpoint( '/admin/email/test', 'POST' );
foreach ( [ $get_settings, $post_settings, $patch_settings, $get_status, $get_suppressions, $post_test ] as $endpoint ) {
    email_admin_assert( is_array( $endpoint['iarf_mcp'] ?? null ), 'all six email endpoints expose discoverable MCP metadata' );
    email_admin_assert( ! array_diff( array_keys( $endpoint['iarf_mcp'] ), [ 'summary', 'semantics', 'patch_supported', 'replacement_fields', 'side_effects', 'idempotency', 'concurrency', 'live_change', 'targeting', 'strict_fields', 'response_contract' ] ), 'email MCP metadata uses only fields preserved by the MCP server' );
}
email_admin_assert( array_keys( $post_settings['args'] ?? [] ) === [ 'expected_revision', 'schema_version', 'brand', 'identities', 'streams' ], 'POST settings discovery exposes the four replacement fields and one root concurrency control' );
email_admin_assert( $post_settings['args']['expected_revision']['pattern'] === '^[a-f0-9]{64}$' && empty( $post_settings['args']['expected_revision']['required'] ), 'expected_revision is optional and has the required token shape' );
email_admin_assert( ! isset( $post_settings['args']['locks'] ), 'settings schema does not expose diagnostic locks as writable' );
foreach ( [ 'schema_version', 'brand', 'identities', 'streams' ] as $field ) email_admin_assert( true === ( $post_settings['args'][ $field ]['required'] ?? false ), 'POST requires top-level setting field ' . $field );
email_admin_assert( $post_settings['args']['schema_version']['type'] === 'integer' && $post_settings['args']['schema_version']['enum'] === [ 1 ], 'schema version is an integer enum' );
email_admin_assert( isset( $post_settings['args']['brand']['properties']['organisation_name'], $post_settings['args']['brand']['properties']['support_email'] ), 'brand schema describes known fields and types' );
email_admin_assert( isset( $post_settings['args']['identities']['properties']['account']['properties']['from_address'], $post_settings['args']['identities']['properties']['newsletter'] ), 'identity schema describes all four known identities' );
email_admin_assert( count( $post_settings['args']['streams']['properties'] ?? [] ) === count( IARF_Email_Stream_Registry::keys() ), 'stream schema describes every registered stream' );
email_admin_assert( true === ( $post_settings['args']['brand']['properties']['organisation_name']['required'] ?? false ), 'complete POST requires nested brand fields' );
email_admin_assert( true === ( $post_settings['args']['identities']['properties']['account']['properties']['from_address']['required'] ?? false ), 'complete POST requires nested identity fields' );
email_admin_assert( true === ( $post_settings['args']['streams']['properties']['activity']['properties']['enabled']['required'] ?? false ), 'complete POST requires nested stream fields' );
email_admin_assert( ( $post_settings['args']['identities']['properties']['account']['properties']['fixed_reply_to']['anyOf'][0]['maxLength'] ?? null ) === 0, 'fixed Reply-To schema permits an explicit empty-string clear' );
email_admin_assert( ( $post_settings['args']['brand']['properties']['support_email']['anyOf'][0]['maxLength'] ?? null ) === 0, 'support email schema permits an explicit empty-string clear' );
email_admin_assert( ( $post_settings['args']['streams']['properties']['activity']['properties']['identity']['enum'] ?? [] ) === [ 'account', 'notifications', 'updates', 'newsletter' ], 'stream identity schema exposes the identity enum' );
email_admin_assert( ( $post_settings['args']['streams']['properties']['activity']['properties']['transport']['enum'] ?? [] ) === [ 'wp_mail' ], 'stream transport schema exposes only wp_mail' );
foreach ( [ 'schema_version', 'brand', 'identities', 'streams' ] as $field ) email_admin_assert( empty( $patch_settings['args'][ $field ]['required'] ), 'PATCH permits partial top-level field ' . $field );
email_admin_assert( empty( $patch_settings['args']['brand']['properties']['organisation_name']['required'] ), 'PATCH permits partial nested brand fields' );
email_admin_assert( empty( $patch_settings['args']['identities']['properties']['account']['properties']['from_address']['required'] ), 'PATCH permits partial nested identity fields' );
email_admin_assert( empty( $patch_settings['args']['streams']['properties']['activity']['properties']['enabled']['required'] ), 'PATCH permits partial nested stream fields' );
email_admin_assert( ( $post_settings['iarf_mcp']['semantics'] ?? '' ) === 'replace' && ( $post_settings['iarf_mcp']['idempotency'] ?? '' ) !== '', 'POST settings documents complete replacement and state idempotency' );
email_admin_assert( ( $post_settings['iarf_mcp']['replacement_fields'] ?? [] ) === [ 'schema_version', 'brand', 'identities', 'streams' ], 'POST settings documents every replaced top-level field' );
email_admin_assert( ( $patch_settings['iarf_mcp']['semantics'] ?? '' ) === 'merge' && ( $patch_settings['iarf_mcp']['patch_supported'] ?? false ) === true, 'PATCH settings documents merge-patch semantics' );
email_admin_assert( strpos( $patch_settings['iarf_mcp']['live_change'] ?? '', 'future sends' ) !== false && strpos( $patch_settings['iarf_mcp']['concurrency'] ?? '', 'read' ) !== false, 'settings writes document immediate future-send effect and read-back concurrency' );
email_admin_assert( stripos( $post_test['iarf_mcp']['idempotency'] ?? '', 'non-idempotent' ) !== false, 'test send is explicitly non-idempotent' );
email_admin_assert( strpos( $post_test['iarf_mcp']['targeting'] ?? '', 'authenticated administrator' ) !== false && strpos( $post_test['iarf_mcp']['targeting'] ?? '', 'cannot supply' ) !== false, 'test send targeting forbids caller-supplied recipients' );
email_admin_assert( strpos( $post_test['iarf_mcp']['concurrency'] ?? '', '3' ) !== false && strpos( $post_test['iarf_mcp']['concurrency'] ?? '', 'hour' ) !== false, 'test send rate limit is discoverable' );
email_admin_assert( strpos( $post_test['iarf_mcp']['live_change'] ?? '', 'not inbox delivery' ) !== false, 'test send distinguishes transport acceptance from inbox delivery' );
email_admin_assert( ( $post_test['args']['stream']['enum'] ?? [] ) === IARF_Email_Stream_Registry::keys(), 'test-send schema exposes only registered stream keys' );
email_admin_assert( strpos( $get_suppressions['iarf_mcp']['response_contract'] ?? '', 'recipient hashes' ) !== false && strpos( $get_suppressions['iarf_mcp']['response_contract'] ?? '', 'provider IDs' ) !== false, 'suppression metadata remains aggregate-only and content-free' );

$incomplete_post = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [ 'brand' => [ 'organisation_name' => 'Incomplete' ] ], [], 'POST' ) );
email_admin_assert( $incomplete_post instanceof WP_Error, 'POST rejects a non-complete settings object through service validation' );

$patch_payload = [ 'brand' => [ 'organisation_name' => 'Patched Network' ] ];
$patch_result = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( $patch_payload, [], 'PATCH' ) );
email_admin_assert( $patch_result instanceof WP_REST_Response && ( $patch_result->get_data()['saved'] ?? false ), 'PATCH updates merge with the complete settings tree' );
email_admin_assert( IARF_Email_Brand::organisation_name() === 'Patched Network', 'PATCH persists a whitelisted brand field' );
email_admin_assert( ! empty( $GLOBALS['email_admin_audits'] ), 'settings updates emit a sanitized audit action' );
email_admin_assert( false !== strpos( json_encode( $GLOBALS['email_admin_audits'] ), 'brand.organisation_name' ), 'settings audit identifies changed paths without values' );
email_admin_assert( IARF_Email_Settings_Service::public_settings()['identities']['account'] === $public['identities']['account'], 'omitted PATCH fields retain their captured values' );

$optional_settings = $defaults;
$optional_settings['streams']['newsletter']['enabled'] = false;
email_admin_assert( ! isset( IARF_Email_Settings_Service::validate( $optional_settings )['streams.newsletter.enabled'] ), 'explicit false remains valid for an optional stream' );
$optional_settings['streams']['newsletter']['enabled'] = null;
email_admin_assert( isset( IARF_Email_Settings_Service::validate( $optional_settings )['streams.newsletter.enabled'] ), 'explicit null is invalid for optional enabled values' );
$optional_settings = $defaults;
$optional_settings['streams']['newsletter']['transport'] = null;
email_admin_assert( isset( IARF_Email_Settings_Service::validate( $optional_settings )['streams.newsletter.transport'] ), 'explicit null is invalid for optional transport values' );

$store = new IARF_Email_Settings_Store();
$snapshot = $store->read();
$snapshot_public = IARF_Email_Settings_Service::public_settings( $snapshot );
email_admin_assert( preg_match( '/\A[a-f0-9]{64}\z/', $snapshot_public['revision'] ?? '' ) === 1, 'public snapshot revision is a 64-character lowercase hexadecimal token' );
email_admin_assert( IARF_Email_Settings_Service::public_settings( $snapshot )['revision'] === $snapshot_public['revision'], 'public snapshot revision is deterministic for identical input' );
$revision_filter = static function( $settings ) {
    $settings['brand']['postal_address'] = 'Host filter address';
    return $settings;
};
add_filter( 'iarf_email_settings_override', $revision_filter, 10, 1 );
$filtered_revision = IARF_Email_Settings_Service::public_settings( $snapshot )['revision'];
remove_filter( 'iarf_email_settings_override', $revision_filter, 10 );
email_admin_assert( $filtered_revision !== $snapshot_public['revision'], 'revision changes when effective host configuration changes' );

$stale_revision = $snapshot_public['revision'];
$winner = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [
    'expected_revision' => $stale_revision,
    'brand' => [ 'postal_address' => 'Compare-and-set winner' ],
], [], 'PATCH' ) );
email_admin_assert( email_admin_status( $winner ) === 200, 'matching revision allows the first conditional write' );
$writes_before_stale = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) { return in_array( $query['kind'], [ 'update', 'insert' ], true ); } ) );
$stale_post = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( array_merge( [ 'expected_revision' => $stale_revision ], $defaults ), [], 'POST' ) );
$stale_patch = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [ 'expected_revision' => $stale_revision, 'brand' => [ 'postal_address' => 'Stale patch' ] ], [], 'PATCH' ) );
$writes_after_stale = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) { return in_array( $query['kind'], [ 'update', 'insert' ], true ); } ) );
email_admin_assert( email_admin_status( $stale_post ) === 409 && email_admin_status( $stale_patch ) === 409, 'old revisions reject both POST and PATCH with conflict status' );
email_admin_assert( $writes_after_stale === $writes_before_stale, 'stale POST and PATCH perform no SQL write' );

$current_snapshot = $store->read();
$current_revision = IARF_Email_Settings_Service::public_settings( $current_snapshot )['revision'];
$false_patch = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [ 'streams' => [ 'newsletter' => [ 'enabled' => false ] ] ], [], 'PATCH' ) );
$token_only = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [ 'expected_revision' => $current_revision ], [], 'PATCH' ) );
$malformed_token = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( array_merge( [ 'expected_revision' => str_repeat( 'A', 64 ) ], $defaults ), [], 'POST' ) );
$null_token = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( array_merge( [ 'expected_revision' => null ], $defaults ), [], 'POST' ) );
$readonly_revision = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( array_merge( [ 'revision' => $current_revision ], $defaults ), [], 'POST' ) );
$readonly_locks = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( array_merge( [ 'locks' => [] ], $defaults ), [], 'POST' ) );
$unknown_field = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( array_merge( [ 'unexpected' => true ], $defaults ), [], 'POST' ) );
$null_enabled = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [ 'streams' => [ 'newsletter' => [ 'enabled' => null ] ] ], [], 'PATCH' ) );
$null_transport = IARF_Email_Admin_Controller::update_settings( new EmailAdminRequest( [ 'streams' => [ 'newsletter' => [ 'transport' => null ] ] ], [], 'PATCH' ) );
foreach ( [ $token_only, $malformed_token, $null_token, $readonly_revision, $readonly_locks, $unknown_field, $null_enabled, $null_transport ] as $invalid_request ) {
    email_admin_assert( email_admin_status( $invalid_request ) === 400, 'token-only, malformed/control-field, unknown-field and explicit-null requests are rejected with 400' );
}
email_admin_assert( email_admin_status( $false_patch ) === 200 && IARF_Email_Settings_Service::public_settings()['streams']['newsletter']['enabled'] === false, 'optional stream PATCH accepts an explicit false value' );

$malformed = $defaults;
$malformed['identities']['account']['from_name'] = "Bad\r\nBcc: attacker@example.test";
update_option( IARF_Email_Settings_Service::OPTION, $malformed, false );
$fallback = IARF_Email_Identity_Resolver::resolve( 'account' );
email_admin_assert( $fallback instanceof IARF_Email_Identity && ! empty( IARF_Email_Identity_Resolver::errors() ), 'resolver returns safe fallback while retaining validation errors' );
update_option( IARF_Email_Settings_Service::OPTION, $defaults, false );

define( 'IARF_EMAIL_SETTINGS_OVERRIDE', [
    'brand' => [ 'credential' => 'must-not-leak' ],
    'identities' => [ 'account' => [ 'credential' => 'must-not-leak' ] ],
    'streams' => [ 'account' => [ 'credential' => 'must-not-leak', 'enabled' => false ] ],
] );
$whitelisted = IARF_Email_Settings_Service::public_settings();
email_admin_assert( ! isset( $whitelisted['brand']['credential'], $whitelisted['identities']['account']['credential'], $whitelisted['streams']['account']['credential'] ), 'public settings omit malformed protected override keys' );
email_admin_assert( $whitelisted['streams']['account']['enabled'] === true, 'protected mandatory disablement cannot disable the effective stream' );
email_admin_assert( $whitelisted['locks']['streams.account.enabled'] === 'protected_settings', 'protected override lock metadata remains exposed for mandatory stream settings' );

$email_events = [];
$event_recorder = new IARF_Email_Event_Recorder( static function() { return 1700000000; }, $email_events );
IARF_Email_Event_Recorder::set_instance_for_tests( $event_recorder );
$event_recorder->record( [
    'stream' => 'activity', 'identity_key' => 'notifications', 'outcome' => 'submitted',
    'failure_code' => '', 'failure_category' => 'none', 'retryable' => false,
    'provider_message_id' => '', 'source_identity' => 'test-source', 'transport_key' => 'wp_mail',
    'timestamp' => 1700000000,
] );
$event_recorder->record( [
    'stream' => 'provider', 'identity_key' => 'updates', 'outcome' => 'failed',
    'failure_code' => 'provider-event-42', 'failure_category' => 'provider', 'retryable' => true,
    'provider_message_id' => 'provider-event-42', 'source_identity' => 'provider-webhook', 'transport_key' => 'gmail',
    'timestamp' => 1700000000,
] );

$status = IARF_Email_Admin_Controller::get_status();
email_admin_assert( $status instanceof WP_REST_Response && isset( $status->get_data()['healthy'], $status->get_data()['critical_errors'] ), 'status endpoint exposes diagnostics without secrets' );
email_admin_assert( isset( $status->get_data()['notification_catalogue'] ), 'status exposes notification catalogue diagnostics' );
$catalogue_status = $status->get_data()['notification_catalogue'];
email_admin_assert( true === ( $catalogue_status['available'] ?? false ) && 'ready' === ( $catalogue_status['state'] ?? '' ), 'notification catalogue diagnostics report readiness' );
email_admin_assert( '1.0.0' === ( $catalogue_status['version'] ?? '' ) && 1 === ( $catalogue_status['schema_version'] ?? 0 ), 'notification catalogue diagnostics report stable version metadata' );
email_admin_assert( true === ( $catalogue_status['validation']['ready'] ?? false ) && true === ( $catalogue_status['validation']['valid'] ?? false ), 'notification catalogue diagnostics report validation readiness' );
email_admin_assert( ( $catalogue_status['counts']['events'] ?? 0 ) >= 25 && ( $catalogue_status['counts']['by_stream']['digest'] ?? 0 ) >= 1, 'notification catalogue diagnostics report bounded aggregate counts' );
email_admin_assert( isset( $catalogue_status['projection']['digest.composite.v1']['owner'] ), 'notification catalogue diagnostics expose the safe ownership projection' );
email_admin_assert( ! str_contains( json_encode( $catalogue_status ), 'admin@example.test' ) && ! str_contains( json_encode( $catalogue_status ), 'provider-event-42' ), 'notification catalogue diagnostics contain no recipient or provider data' );
email_admin_assert( isset( $status->get_data()['delivery_observability'] ), 'status exposes delivery observability as an explicit envelope' );
$delivery = $status->get_data()['delivery_observability'];
email_admin_assert( true === ( $delivery['available'] ?? false ) && true === ( $delivery['content_free'] ?? false ), 'delivery observability is available and explicitly content-free' );
email_admin_assert( ( $delivery['window_seconds'] ?? 0 ) === DAY_IN_SECONDS, 'delivery observability is bounded to a 24-hour window' );
email_admin_assert( ( $delivery['counts']['activity']['submitted'] ?? 0 ) >= 1 && ( $delivery['counts']['provider']['failed'] ?? 0 ) >= 1, 'delivery/provider aggregates include only bounded stream outcomes' );
email_admin_assert( ( $delivery['recent_failures']['provider'] ?? 0 ) >= 1, 'recent failures are reduced to safe failure categories' );
email_admin_assert( ! str_contains( json_encode( $delivery ), 'provider-event-42' ), 'delivery aggregates do not expose provider event IDs' );
email_admin_assert( ! str_contains( json_encode( $delivery ), 'test-source' ) && ! str_contains( json_encode( $delivery ), 'provider-webhook' ), 'delivery aggregates do not expose source identities' );
$suppression_status = IARF_Email_Admin_Controller::get_suppressions();
email_admin_assert( $suppression_status instanceof WP_REST_Response && isset( $suppression_status->get_data()['readiness']['reason'] ), 'suppression endpoint exposes aggregate readiness state' );

$GLOBALS['email_admin_user']->user_email = "invalid\r\nBcc: attacker@example.test";
$missing = IARF_Email_Admin_Controller::send_test( new EmailAdminRequest( [], [ 'stream' => 'account' ] ) );
email_admin_assert( ! $missing instanceof WP_REST_Response || ! ( $missing->get_data()['success'] ?? false ), 'test send cannot proceed without a valid current admin account email' );

$GLOBALS['email_admin_user']->user_email = 'admin@example.test';
$result = IARF_Email_Admin_Controller::send_test( new EmailAdminRequest( [], [ 'stream' => 'account' ] ) );
email_admin_assert( $result instanceof WP_REST_Response && ( $result->get_data()['success'] ?? false ) === true, 'test send uses the current admin account only' );
email_admin_assert( $GLOBALS['email_admin_mail']['to'] === 'admin@example.test', 'test send recipient cannot be caller supplied' );
$result_data = $result->get_data();
email_admin_assert( true === ( $result_data['outcome']['wp_mail_accepted'] ?? false ), 'test outcome reports wp_mail acceptance independently' );
email_admin_assert( 'pass' === ( $result_data['outcome']['identity_conformance']['status'] ?? '' ), 'test captures the final PHPMailer identity when no late override exists' );
email_admin_assert( ( $result_data['outcome']['identity_conformance']['redacted'] ?? false ) === true, 'identity diagnostics are explicitly redacted' );

$late_override = static function( $phpmailer ) {
    $phpmailer->From = 'late@example.test';
    $phpmailer->FromName = 'Late Override';
    $phpmailer->setReplyTo( [ 'late-reply@example.test' => 'Late Override' ] );
    $phpmailer->CustomHeader = [
        [ 'name' => 'List-ID', 'value' => '<late.example.test>' ],
        [ 'name' => 'List-Unsubscribe', 'value' => '<https://late.example.test/unsubscribe?token=secret-token>' ],
        [ 'name' => 'List-Unsubscribe-Post', 'value' => 'List-Unsubscribe=One-Click' ],
    ];
};
add_action( 'phpmailer_init', $late_override, 1000, 1 );
$late_result = IARF_Email_Admin_Controller::send_test( new EmailAdminRequest( [], [ 'stream' => 'account' ] ) );
remove_action( 'phpmailer_init', $late_override, 1000 );
email_admin_assert( $late_result instanceof WP_REST_Response && ( $late_result->get_data()['success'] ?? false ) === true, 'late header override does not change wp_mail acceptance' );
$late_data = $late_result->get_data();
email_admin_assert( true === ( $late_data['outcome']['wp_mail_accepted'] ?? false ), 'late override keeps transport acceptance separately true' );
email_admin_assert( 'mismatch' === ( $late_data['outcome']['identity_conformance']['status'] ?? '' ), 'late PHPMailer override is reported as identity non-conformance' );
email_admin_assert( in_array( 'from', $late_data['outcome']['identity_conformance']['mismatches'] ?? [], true ), 'late From override is identified without exposing its value' );
email_admin_assert( in_array( 'reply_to', $late_data['outcome']['identity_conformance']['mismatches'] ?? [], true ), 'late Reply-To override is identified without exposing its value' );
email_admin_assert( in_array( 'list_id', $late_data['outcome']['identity_conformance']['mismatches'] ?? [], true ), 'late List-ID override is identified' );
email_admin_assert( in_array( 'list_unsubscribe', $late_data['outcome']['identity_conformance']['mismatches'] ?? [], true ), 'late List-Unsubscribe override is identified' );
email_admin_assert( ! str_contains( json_encode( $late_data ), 'late@example.test' ), 'identity diagnostics do not expose overridden mailbox addresses' );
email_admin_assert( ! str_contains( json_encode( $late_data ), 'secret-token' ), 'identity diagnostics do not expose unsubscribe tokens' );
$remaining_hooks = 0;
foreach ( $GLOBALS['email_admin_hooks']['phpmailer_init'] ?? [] as $callbacks ) $remaining_hooks += count( $callbacks );
email_admin_assert( 0 === $remaining_hooks, 'transport diagnostic hooks are removed after the test send' );

$ordinary_transport = new IARF_Wp_Mail_Transport();
$ordinary_result = $ordinary_transport->send( new IARF_Outbound_Email( [
    'stream' => 'account',
    'to' => 'ordinary@example.test',
    'subject' => 'Ordinary send',
    'html' => '<p>Ordinary message.</p>',
] ) );
email_admin_assert( $ordinary_result instanceof IARF_Email_Transport_Result && empty( $ordinary_result->metadata() ), 'ordinary sends do not install or return admin identity diagnostics' );

IARF_Email_Subscription_Service::set_instance_for_tests( new class {
    public function prepare( $email ) { return [ 'status' => 'skip', 'reason' => 'suppressed', 'suppression_reason' => 'manual', 'scope' => 'global_optional' ]; }
} );
$skipped = IARF_Email_Admin_Controller::send_test( new EmailAdminRequest( [], [ 'stream' => 'newsletter' ] ) );
email_admin_assert( $skipped instanceof WP_Error && 'email_test_skipped' === $skipped->code, 'suppressed test sends are non-success responses' );
email_admin_assert( ! isset( get_option( IARF_Email_Admin_Controller::LAST_TEST_OPTION, [] )['recipient_hash'] ), 'test outcomes never persist recipient hashes' );
IARF_Email_Subscription_Service::reset_for_tests();

$GLOBALS['email_admin_rate_error'] = new WP_Error( 'rate_limited', 'Too many requests.' );
$limited = IARF_Email_Admin_Controller::send_test( new EmailAdminRequest( [], [ 'stream' => 'account' ] ) );
email_admin_assert( $limited instanceof WP_Error && 'rate_limited' === $limited->code, 'test sends are bounded by the current administrator rate limit' );
$GLOBALS['email_admin_rate_error'] = null;
update_option( IARF_Email_Admin_Controller::LAST_TEST_OPTION, [ 'status' => 'accepted', 'code' => 'accepted', 'stream' => 'account', 'at' => gmdate( 'c' ), 'recipient_hash' => str_repeat( 'a', 64 ) ], false );
$diagnostics = IARF_Email_Admin_Controller::diagnostics();
email_admin_assert( ! isset( $diagnostics['last_test']['recipient_hash'] ), 'diagnostics redact test recipient hash' );
email_admin_assert( ! isset( get_option( IARF_Email_Admin_Controller::LAST_TEST_OPTION, [] )['recipient_hash'] ), 'diagnostics migrate legacy recipient hashes out of persisted options' );
email_admin_assert( ! str_contains( json_encode( $diagnostics ), 'admin@example.test' ), 'diagnostics do not expose the test recipient' );

echo "Email admin config test passed.\n";
