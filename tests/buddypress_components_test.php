<?php
/**
 * Behaviour test: the BuddyPress parts that the Network needs. Nothing is switched on unasked, an administrator sees one
 * notice with one button, the button runs BuddyPress's installer and can run twice, and chat likes and thread loads do
 * not reach for the messages part while it is off.
 */

declare(strict_types=1);
function iarf_network_name(): string { return 'IARF Network'; }

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['bp_parts'] = [
    'options' => [ 'bp-active-components' => [ 'activity' => 1, 'members' => 1, 'xprofile' => 1, 'settings' => 1, 'notifications' => 1 ] ],
    'installs' => [],
    'mappings' => [],
    'rewrites' => 0,
    'user_can' => true,
    'nonce_ok' => true,
    'screen' => 'dashboard',
    'actions' => [],
    'filters' => [],
    'likes' => [],
];

function bp_is_active( $component ) { return ! empty( $GLOBALS['bp_parts']['options']['bp-active-components'][ $component ] ); }
function bp_get_option( $name, $default = false ) { return $GLOBALS['bp_parts']['options'][ $name ] ?? $default; }
function bp_update_option( $name, $value ) { $GLOBALS['bp_parts']['options'][ $name ] = $value; return true; }
function bp_core_install( $components = false ) { $GLOBALS['bp_parts']['installs'][] = $components; }
function bp_core_add_page_mappings( $components, $existing = 'keep', $return_pages = false ) { $GLOBALS['bp_parts']['mappings'][] = $components; }
function bp_delete_rewrite_rules() { $GLOBALS['bp_parts']['rewrites']++; }

// BuddyPress has no messages meta table while its messages part is off, so reading or writing one fails here as it does there.
function bp_messages_get_meta( $message_id, $key = '', $single = false ) {
    if ( ! bp_is_active( 'messages' ) ) throw new RuntimeException( 'bp_messages_get_meta() called while the messages part is off' );
    return $GLOBALS['bp_parts']['likes'][ (int) $message_id ] ?? [];
}
function bp_messages_update_meta( $message_id, $key, $value ) {
    if ( ! bp_is_active( 'messages' ) ) throw new RuntimeException( 'bp_messages_update_meta() called while the messages part is off' );
    $GLOBALS['bp_parts']['likes'][ (int) $message_id ] = $value;
    return true;
}

function iarf_chat_user_can_access_thread( $user_id, $thread_id ) { return true; }

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['bp_parts']['actions'][ $tag ][] = $callback; }
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['bp_parts']['filters'][ $tag ][] = $callback; }
function current_user_can( $capability ) { return 'manage_options' === $capability && $GLOBALS['bp_parts']['user_can']; }
function check_admin_referer( $action = -1, $name = '_wpnonce' ) {
    if ( ! $GLOBALS['bp_parts']['nonce_ok'] ) throw new RuntimeException( 'wp_die: the link has expired' );
    return 1;
}
function wp_die( $message = '', $title = '', $args = [] ) { throw new RuntimeException( 'wp_die: ' . (string) $message ); }
function wp_safe_redirect( $location, $status = 302 ) { return true; }
function wp_get_referer() { return false; }
function get_current_screen() { return (object) [ 'id' => $GLOBALS['bp_parts']['screen'] ]; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function esc_url( $url ) { return (string) $url; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = '' ) { return esc_html( $text ); }
function __( $text, $domain = '' ) { return (string) $text; }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
    return '<input type="hidden" name="' . $name . '" value="nonce" />';
}

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code = '', $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}

final class BpPartsWpdb {
    public $prefix = 'wp_';
    public $results_calls = 0;
    public function prepare( $query, ...$arguments ) { return $query; }
    public function get_var( $query ) { return 5; }
    public function get_results( $query ) { $this->results_calls++; return []; }
}
$GLOBALS['wpdb'] = new BpPartsWpdb();

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/buddypress-components.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};

function bp_parts_reset( array $active ) {
    $GLOBALS['bp_parts']['options']['bp-active-components'] = $active;
    $GLOBALS['bp_parts']['installs'] = [];
    $GLOBALS['bp_parts']['mappings'] = [];
    $GLOBALS['bp_parts']['rewrites'] = 0;
    $GLOBALS['bp_parts']['user_can'] = true;
    $GLOBALS['bp_parts']['nonce_ok'] = true;
    $GLOBALS['bp_parts']['screen'] = 'dashboard';
    $GLOBALS['bp_parts']['likes'] = [];
    $GLOBALS['wpdb']->results_calls = 0;
}

function bp_parts_notice_html() {
    ob_start();
    iarf_network_buddypress_notice();
    return (string) ob_get_clean();
}

$base = [ 'activity' => 1, 'members' => 1, 'xprofile' => 1, 'settings' => 1, 'notifications' => 1 ];

// 1. The notice: one plain notice with one button, for an administrator on the dashboard or the Plugins screen only.
bp_parts_reset( $base + [ 'messages' => 1 ] );
$html = bp_parts_notice_html();
$check( str_contains( $html, 'notice-error' ) && ! str_contains( $html, 'is-dismissible' ), 'the notice is shown and cannot be dismissed while a part is off' );
$check( str_contains( $html, 'name="action" value="iarf_network_enable_buddypress_components"' ), 'the notice posts the switch-on action' );
$check( str_contains( $html, 'admin-post.php' ) && str_contains( $html, 'name="_wpnonce"' ), 'the notice posts to admin-post with a nonce' );
$check( 1 === substr_count( $html, '<button' ), 'the notice has exactly one button' );

$GLOBALS['bp_parts']['screen'] = 'plugins';
$check( '' !== bp_parts_notice_html(), 'the notice is shown on the Plugins screen' );

$GLOBALS['bp_parts']['screen'] = 'edit-post';
$check( '' === bp_parts_notice_html(), 'the notice is not shown on other screens' );

$GLOBALS['bp_parts']['screen'] = 'dashboard';
$GLOBALS['bp_parts']['user_can'] = false;
$check( '' === bp_parts_notice_html(), 'the notice is not shown to a member' );

bp_parts_reset( $base + [ 'groups' => 1, 'messages' => 1 ] );
$check( '' === bp_parts_notice_html(), 'the notice goes once both parts are on' );

// 2. The switch-on: BuddyPress's installer runs once, keeps what was on, and a second run changes nothing.
bp_parts_reset( $base );
$check( [ 'groups', 'messages' ] === iarf_network_missing_buddypress_components(), 'both parts are reported missing on a fresh BuddyPress' );
$switched = iarf_network_switch_on_buddypress_components();
$check( [ 'groups', 'messages' ] === $switched, 'the switch-on reports the parts it turned on' );
$check( 1 === count( $GLOBALS['bp_parts']['installs'] ), 'the switch-on installs the parts once' );
$stored = bp_get_option( 'bp-active-components' );
$check( 1 === ( $stored['groups'] ?? null ) && 1 === ( $stored['messages'] ?? null ), 'the switch-on saves groups and messages as active' );
$check( 1 === ( $stored['activity'] ?? null ) && 1 === ( $stored['notifications'] ?? null ), 'the switch-on keeps the parts that were already on' );
$check( 1 === count( $GLOBALS['bp_parts']['mappings'] ) && 1 === $GLOBALS['bp_parts']['rewrites'], 'the switch-on creates the pages and refreshes the rewrite rules once' );
$again = iarf_network_switch_on_buddypress_components();
$check( [] === $again && 1 === count( $GLOBALS['bp_parts']['installs'] ), 'running the switch-on again with nothing missing changes nothing' );

// 3. The button is refused to a member, and to a request whose nonce has expired.
bp_parts_reset( $base );
$GLOBALS['bp_parts']['user_can'] = false;
$refused = false;
try { iarf_network_enable_buddypress_components_action(); } catch ( RuntimeException $e ) { $refused = true; }
$check( $refused && [] === $GLOBALS['bp_parts']['installs'], 'the button does nothing for a member' );

bp_parts_reset( $base );
$GLOBALS['bp_parts']['nonce_ok'] = false;
$refused = false;
try { iarf_network_enable_buddypress_components_action(); } catch ( RuntimeException $e ) { $refused = true; }
$check( $refused && [] === $GLOBALS['bp_parts']['installs'], 'the button does nothing when its nonce does not check' );

// 4. Chat likes with the messages part off are refused with an error, not a fatal error.
bp_parts_reset( $base + [ 'groups' => 1 ] );
$service = new IARF_Messaging_Service();
$result = null;
$thrown = null;
try {
    $result = $service->toggle_message_like( 10, 7 );
} catch ( Throwable $e ) {
    $thrown = $e->getMessage();
}
$check( null === $thrown, 'a chat like with the messages part off does not reach for the missing part (' . (string) $thrown . ')' );
$check( $result instanceof WP_Error && 'messages_unavailable' === $result->get_error_code(), 'a chat like with the messages part off is refused with its own error code' );
$check( ( $result instanceof WP_Error ? ( $result->get_error_data()['status'] ?? null ) : null ) === 503, 'the refusal is a 503' );

// With the part on, a like is stored as before.
bp_parts_reset( $base + [ 'messages' => 1 ] );
$liked = $service->toggle_message_like( 10, 7 );
$check( is_array( $liked ) && [ 7 ] === ( $liked['likes'] ?? null ), 'a chat like with the messages part on is stored as before' );

// 5. Thread loads read no likes from the messages meta table while the part is off.
bp_parts_reset( $base + [ 'groups' => 1 ] );
$map = ( new ReflectionMethod( IARF_Messaging_Service::class, 'get_message_likes_map' ) );
$map->setAccessible( true );
$likes_off = $map->invoke( $service, [ 10, 11 ] );
$check( [ 10 => [], 11 => [] ] === $likes_off && 0 === $GLOBALS['wpdb']->results_calls, 'a thread load does not query the messages meta table while the part is off' );

bp_parts_reset( $base + [ 'messages' => 1 ] );
$map->invoke( $service, [ 10, 11 ] );
$check( 1 === $GLOBALS['wpdb']->results_calls, 'a thread load queries the messages meta table while the part is on' );

// 6. Site Health: a critical result with a link while a part is off, a good one once both are on.
$tests = [ 'direct' => [] ];
foreach ( $GLOBALS['bp_parts']['filters']['site_status_tests'] ?? [] as $filter ) {
    $tests = $filter( $tests );
}
$check( isset( $tests['direct']['iarf_network_buddypress_components']['test'] ), 'Site Health registers a direct test for the BuddyPress parts' );
bp_parts_reset( $base + [ 'messages' => 1 ] );
$off = iarf_network_buddypress_site_health();
$check( 'critical' === $off['status'] && str_contains( $off['actions'], 'page=bp-components' ), 'Site Health is critical, with a link to the components, while a part is off' );
bp_parts_reset( $base + [ 'groups' => 1, 'messages' => 1 ] );
$on = iarf_network_buddypress_site_health();
$check( 'good' === $on['status'] && '' === $on['actions'], 'Site Health is good, with no action, once both parts are on' );

if ( $failures ) {
    fwrite( STDERR, "BuddyPress components test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "BuddyPress components test passed.\n";
