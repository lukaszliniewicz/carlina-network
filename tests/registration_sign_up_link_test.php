<?php

declare(strict_types=1);

// The theme's sign-up link: a new site, with no published form and WordPress registration switched off, shows none;
// a site that already offers sign-up through WordPress keeps the link the theme passes in.

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['sign_up_options'] = [];
$GLOBALS['sign_up_filters'] = [];

function get_option( $key, $default = false ) {
    return array_key_exists( $key, $GLOBALS['sign_up_options'] ) ? $GLOBALS['sign_up_options'][ $key ] : $default;
}
function add_option( $key, $value, $deprecated = '', $autoload = true ): bool {
    $GLOBALS['sign_up_options'][ $key ] = $value;
    return true;
}
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['sign_up_filters'][ $hook ][] = $callback;
    return true;
}
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    return true;
}
function apply_filters( string $hook, $value, ...$args ) {
    foreach ( $GLOBALS['sign_up_filters'][ $hook ] ?? [] as $callback ) {
        $value = $callback( $value, ...$args );
    }
    return $value;
}
function is_wp_error( $value ): bool { return false; }
function __( string $text, string $domain = 'default' ): string { return $text; }

require __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require __DIR__ . '/../wp-content/plugins/iarf-network/inc/profiles/class-registration-access-policy.php';

function sign_up_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Registration sign-up link test failed: {$message}\n" );
        exit( 1 );
    }
}

IARF_Registration_Access_Policy::register_hooks();
$theme_link = 'https://example.test/theme-sign-up/';

$GLOBALS['sign_up_options'] = [];
sign_up_assert( '' === apply_filters( 'iarf_theme_registration_url', $theme_link ), 'a new site shows no sign-up link' );
sign_up_assert( false === IARF_Registration_Access_Policy::sign_up_offered(), 'a new site offers no sign-up' );

$GLOBALS['sign_up_options'] = [ 'users_can_register' => '1' ];
sign_up_assert( $theme_link === apply_filters( 'iarf_theme_registration_url', $theme_link ), 'a site that allows WordPress sign-up keeps the theme link' );
sign_up_assert( true === IARF_Registration_Access_Policy::sign_up_offered(), 'a site that allows WordPress sign-up offers it' );

echo "Registration sign-up link test passed.\n";
