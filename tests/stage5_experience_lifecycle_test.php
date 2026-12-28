<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;
    public function __construct( $code, $message, $data = [] ) {
        $this->code = (string) $code;
        $this->message = (string) $message;
        $this->data = (array) $data;
    }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

$GLOBALS['stage5_user_meta'] = [];
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function get_user_meta( $user_id, $key, $single = false ) { return $GLOBALS['stage5_user_meta'][$user_id][$key] ?? ''; }
function update_user_meta( $user_id, $key, $value ) { $GLOBALS['stage5_user_meta'][$user_id][$key] = $value; return true; }
function delete_user_meta( $user_id, $key ) { unset( $GLOBALS['stage5_user_meta'][$user_id][$key] ); return true; }
function esc_url_raw( $url, $protocols = null ) {
    $url = filter_var( (string) $url, FILTER_SANITIZE_URL );
    if ( $protocols && ! in_array( strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) ), $protocols, true ) ) return '';
    return $url;
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function current_time( $format, $gmt = false ) { return gmdate( $format === 'mysql' ? 'Y-m-d H:i:s' : $format ); }
function get_users( $args = [] ) { return []; }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function home_url( $path = '/' ) { return 'https://example.test' . '/' . ltrim( (string) $path, '/' ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function esc_url( $value ) { return esc_url_raw( $value, [ 'http', 'https' ] ); }

// No other account holds the device; push_device_one_browser_test.php covers a device that changes hands.
$GLOBALS['wpdb'] = new class {
    public string $usermeta = 'wp_usermeta';
    public function prepare( $query, ...$args ) { return $query; }
    public function esc_like( $value ) { return addcslashes( (string) $value, '_%\\' ); }
    public function get_col( $query ) { return []; }
};

function assert_true( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$root = dirname( __DIR__ );
require $root . '/wp-content/plugins/iarf-network/inc/services/class-push-device-service.php';
require $root . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$push = new IARF_Push_Device_Service();
$valid = [
    'endpoint' => 'https://push.example.test/device-one',
    'keys' => [
        'p256dh' => str_repeat( 'A', 88 ),
        'auth' => str_repeat( 'B', 24 ),
    ],
    'contentEncoding' => 'aes128gcm',
    'device_name' => 'Contract browser',
];

assert_true(
    is_wp_error( $push->subscribe( 7, array_merge( $valid, [ 'endpoint' => 'http://push.example.test/device' ] ) ) ),
    'Push endpoints must require HTTPS.'
);
assert_true(
    is_wp_error( $push->subscribe( 7, array_merge( $valid, [ 'keys' => [ 'p256dh' => 'short', 'auth' => 'short' ] ] ) ) ),
    'Malformed push encryption keys must be rejected.'
);

$saved = $push->subscribe( 7, $valid );
assert_true( ! is_wp_error( $saved ) && ! empty( $saved['success'] ), 'A valid push device must be accepted.' );
assert_true( ! isset( $saved['device']['endpoint'], $saved['device']['keys'] ), 'Push API projections must redact endpoint and keys.' );
$push->subscribe( 7, $valid );
assert_true( count( $push->list_devices( 7 ) ) === 1, 'Push subscriptions must deduplicate by endpoint.' );
$device_id = $push->list_devices( 7 )[0]['id'];
assert_true( ! is_wp_error( $push->revoke( 7, $device_id ) ), 'A registered push device must be revocable.' );
assert_true( $push->list_devices( 7 ) === [], 'Revocation must remove the server-side subscription.' );

$group_service = new IARF_Group_Service();
$sandbox_method = new ReflectionMethod( IARF_Group_Service::class, 'sandbox_document' );
$sandbox_method->setAccessible( true );
$sandbox = $sandbox_method->invoke(
    $group_service,
    '<script>alert(1)</script><form action="https://evil.test"><button>Send</button></form><a href="https://evil.test">Leave</a><p onclick="alert(2)">Safe text</p>'
);
assert_true( stripos( $sandbox, '<script' ) !== false, 'Trusted code pages must retain scripts inside the isolated frame.' );
assert_true( stripos( $sandbox, '<form' ) !== false, 'Trusted code pages may retain form presentation inside the isolated frame.' );
assert_true( stripos( $sandbox, 'href=' ) !== false, 'Trusted code pages must retain navigation targets.' );
assert_true( stripos( $sandbox, 'onclick=' ) !== false, 'Trusted code pages must retain authored event handlers.' );
$decoded_sandbox = html_entity_decode( $sandbox, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
assert_true( str_contains( $decoded_sandbox, "script-src 'unsafe-inline' https:" ), 'Sandbox CSP must permit trusted isolated scripts.' );
assert_true( str_contains( $decoded_sandbox, 'connect-src https:' ), 'Sandbox CSP must limit connections to HTTPS.' );
assert_true( str_contains( $decoded_sandbox, "form-action 'none'" ), 'Sandbox CSP must block form submission.' );
assert_true(
    str_contains( $decoded_sandbox, "attributeFilter: ['href']" )
        && str_contains( $decoded_sandbox, "link.getAttribute('target') !== nextTarget" ),
    'Sandbox link normalization must be idempotent and must not create a MutationObserver feedback loop.'
);
assert_true(
    str_contains( $decoded_sandbox, '--wp--preset--color--primary:#246fbd' )
        && str_contains( $decoded_sandbox, '--wp--preset--color--foreground:#343a40' ),
    'The opaque-origin sandbox must provide stable fallbacks for Network theme tokens.'
);

$privacy_source = '';
foreach ( glob( $root . '/wp-content/plugins/iarf-network/inc/privacy/*.php' ) as $privacy_file ) {
    $privacy_source .= file_get_contents( $privacy_file );
}
// The tables that name a member are listed in the personal data register.
$privacy_source .= file_get_contents( $root . '/wp-content/plugins/iarf-network/config/personal-data-register.php' );
assert_true( str_contains( $privacy_source, 'wp_privacy_personal_data_exporters' ), 'Network privacy exporters must be registered.' );
assert_true( str_contains( $privacy_source, 'wp_privacy_personal_data_erasers' ), 'Network privacy erasers must be registered.' );
assert_true( str_contains( $privacy_source, 'wp_create_user_request' ), 'Self-service privacy must use the WordPress request workflow.' );
assert_true( str_contains( $privacy_source, 'items_retained' ), 'Erasure must report retained shared records.' );
assert_true(
    str_contains( $privacy_source, 'erasure cannot reactivate a restricted account' ),
    'Privacy erasure must retain the account security state.'
);
assert_true(
    str_contains( $privacy_source, 'iarf_notification_deliveries' )
        && str_contains( $privacy_source, 'iarf_email_reply_capabilities' ),
    'Privacy coverage must include delivery and reply-authorization records.'
);

$plugin_source = file_get_contents( $root . '/wp-content/plugins/iarf-network/iarf-network.php' );
assert_true( str_contains( $plugin_source, 'id\'              => \'iarf-network-app-root\'' ), 'The full application must own a named mount.' );
assert_true( ! preg_match( '/return \'<div id="iarf-app"/', $plugin_source ), 'The server must not emit the legacy duplicate app ID.' );

$legacy_page_source = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/group-custom-pages.php' );
assert_true(
    str_contains( $legacy_page_source, 'Never execute custom-page markup' )
        && str_contains( $legacy_page_source, 'wp_safe_redirect' ),
    'Legacy BuddyPress routes must delegate custom-page rendering to the sandbox-aware Network route.'
);

fwrite( STDOUT, "Stage 5 experience and lifecycle contracts passed.\n" );
