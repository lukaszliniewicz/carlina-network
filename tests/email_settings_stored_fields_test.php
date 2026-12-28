<?php
/**
 * Behaviour test: a save of the email settings stores the fields that it changed, not the whole effective
 * configuration. Before, the first save froze the administrator address, the preference page and any value from a
 * host filter into the option, so a later change of domain did not reach the mail.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['stored_fields_options'] = [ 'admin_email' => 'admin@example.test', 'blogname' => 'Example Network', 'home' => 'https://example.test' ];
require_once __DIR__ . '/email_settings_store_fixture.php';
$GLOBALS['wpdb'] = new EmailSettingsStoreFixtureWpdb();
$GLOBALS['stored_fields_filters'] = [];

function get_bloginfo( $show = '' ) { return (string) $GLOBALS['stored_fields_options']['blogname']; }
function get_option( $key, $default = false ) {
    if ( 'iarf_email_settings_v1' === $key ) {
        $row = $GLOBALS['wpdb']->option_row( $key );
        return null === $row ? $default : maybe_unserialize( $row['option_value'] );
    }
    return $GLOBALS['stored_fields_options'][ $key ] ?? $default;
}
function home_url( $path = '' ) { return rtrim( (string) $GLOBALS['stored_fields_options']['home'], '/' ) . (string) $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) ); }
function is_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false; }
function apply_filters( $tag, $value, ...$arguments ) {
    foreach ( $GLOBALS['stored_fields_filters'][ $tag ] ?? [] as $callback ) $value = $callback( $value, ...$arguments );
    return $value;
}
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['stored_fields_filters'][ $tag ][] = $callback; }
function remove_filter( $tag, $callback, $priority = 10 ) {
    $GLOBALS['stored_fields_filters'][ $tag ] = array_values( array_filter( $GLOBALS['stored_fields_filters'][ $tag ] ?? [], static function ( $registered ) use ( $callback ) { return $registered !== $callback; } ) );
}
function sanitize_option( $option, $value ) { return $value; }
function maybe_serialize( $value ) { return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value; }
function maybe_unserialize( $value ) {
    return is_string( $value ) && preg_match( '/\A(?:a|O|C|s|E|b|i|d):/', $value ) ? unserialize( $value, [ 'allowed_classes' => false ] ) : $value;
}
function do_action( $tag, ...$arguments ) {}
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {}
function wp_cache_delete( $key, $group = '' ) { return true; }

foreach ( [ 'class-email-stream-registry.php', 'class-email-identity.php', 'class-email-identity-resolver.php', 'class-email-brand.php', 'class-email-settings-store.php', 'class-email-settings-service.php' ] as $file ) {
    require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/' . $file;
}

$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};

// The option row as it is stored, or null when nothing is stored.
function stored_fields_tree() {
    $row = $GLOBALS['wpdb']->option_row( 'iarf_email_settings_v1' );
    return null === $row ? null : maybe_unserialize( $row['option_value'] );
}

// Saves the settings an administrator would send: the complete effective tree with one change applied.
function stored_fields_save( array $changes ) {
    $payload = IARF_Email_Settings_Service::public_settings();
    unset( $payload['locks'], $payload['revision'] );
    return IARF_Email_Settings_Service::save( array_replace_recursive( $payload, $changes ) );
}

function stored_fields_reset( array $host ) {
    $GLOBALS['wpdb'] = new EmailSettingsStoreFixtureWpdb();
    $GLOBALS['stored_fields_options'] = $host;
    $GLOBALS['stored_fields_filters'] = [];
}

// 1. A new installation stores what the administrator changed, and nothing the site computes for itself.
stored_fields_reset( [ 'admin_email' => 'admin@example.test', 'blogname' => 'Example Network', 'home' => 'https://example.test' ] );
$saved = stored_fields_save( [ 'brand' => [ 'organisation_name' => 'Patched Network' ] ] );
$check( ! empty( $saved['ok'] ), 'a save on a new installation succeeds' );
$check(
    [ 'schema_version' => 1, 'brand' => [ 'organisation_name' => 'Patched Network' ] ] === stored_fields_tree(),
    'a new installation stores only the field the administrator changed'
);

// The host moves. Values the site computes follow it; the stored field stays.
$GLOBALS['stored_fields_options']['admin_email'] = 'office@new.example.test';
$GLOBALS['stored_fields_options']['home'] = 'https://new.example.test';
$effective = IARF_Email_Settings_Service::effective_settings();
$check( 'office@new.example.test' === $effective['brand']['support_email'], 'the administrator address follows the host after the domain changes' );
$check( 'https://new.example.test/network/members/me/settings/notifications' === $effective['brand']['preference_center_url'], 'the preference page follows the host after the domain changes' );
$check( 'wordpress@new.example.test' === $effective['identities']['account']['from_address'], 'the generic From address follows the host after the domain changes' );
$check( 'Patched Network' === $effective['brand']['organisation_name'], 'the stored field keeps its value after the domain changes' );

// 2. An existing installation holds the complete tree that earlier code wrote. Its stored values stay as they are.
stored_fields_reset( [ 'admin_email' => 'admin@example.test', 'blogname' => 'Example Network', 'home' => 'https://example.test' ] );
$frozen = IARF_Email_Settings_Service::default_settings();
$GLOBALS['wpdb']->seed_option( 'iarf_email_settings_v1', maybe_serialize( $frozen ), 'off' );
$GLOBALS['stored_fields_options']['admin_email'] = 'office@new.example.test';
$GLOBALS['stored_fields_options']['home'] = 'https://new.example.test';
$check( 'admin@example.test' === IARF_Email_Settings_Service::effective_settings()['brand']['support_email'], 'a stored address keeps its value after the domain changes' );
$saved = stored_fields_save( [ 'brand' => [ 'organisation_name' => 'Changed Network' ] ] );
$tree = stored_fields_tree();
$check( ! empty( $saved['ok'] ), 'a save on an existing installation succeeds' );
$check( 'Changed Network' === ( $tree['brand']['organisation_name'] ?? null ), 'the changed field is stored on an existing installation' );
$check( 'admin@example.test' === ( $tree['brand']['support_email'] ?? null ), 'a stored address is kept by a later save' );
$check( $frozen['identities'] === ( $tree['identities'] ?? null ) && $frozen['streams'] === ( $tree['streams'] ?? null ), 'stored identities and streams are kept by a save that does not change them' );

// 3. A value that a host filter supplies is not frozen into the option.
stored_fields_reset( [ 'admin_email' => 'admin@example.test', 'blogname' => 'Example Network', 'home' => 'https://example.test' ] );
$host_address = static function ( $settings ) {
    $settings['brand']['postal_address'] = 'Host office, 1 Example Street';
    return $settings;
};
add_filter( 'iarf_email_settings_override', $host_address );
$saved = stored_fields_save( [ 'brand' => [ 'organisation_name' => 'Filtered Network' ] ] );
$check( ! empty( $saved['ok'] ), 'a save while a host filter is active succeeds' );
$check( ! isset( stored_fields_tree()['brand']['postal_address'] ), 'a value supplied by a host filter is not stored' );
remove_filter( 'iarf_email_settings_override', $host_address );
$check( '' === IARF_Email_Settings_Service::effective_settings()['brand']['postal_address'], 'once the host stops supplying the address, the field is empty again' );

// 4. Changes that come back to the computed value leave nothing behind.
stored_fields_reset( [ 'admin_email' => 'admin@example.test', 'blogname' => 'Example Network', 'home' => 'https://example.test' ] );
stored_fields_save( [ 'brand' => [ 'support_email' => 'desk@example.test' ], 'streams' => [ 'newsletter' => [ 'enabled' => true ] ] ] );
$tree = stored_fields_tree();
$check( 'desk@example.test' === ( $tree['brand']['support_email'] ?? null ), 'a changed address is stored' );
$check( true === ( $tree['streams']['newsletter']['enabled'] ?? null ), 'a stream switched on is stored' );
stored_fields_save( [ 'brand' => [ 'support_email' => 'admin@example.test' ], 'streams' => [ 'newsletter' => [ 'enabled' => false ] ] ] );
$check( [ 'schema_version' => 1 ] === stored_fields_tree(), 'changes set back to the computed values leave no stored field behind' );

if ( $failures ) {
    fwrite( STDERR, "Email settings stored fields test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Email settings stored fields test passed.\n";
