<?php
/** Render the real theme login template without WordPress or authentication. */
$theme_root = $argv[1];
$fixture_mode = in_array( $argv[2] ?? '', [ 'dark', 'light' ], true ) ? $argv[2] : null;
function home_url( $path = '' ) { return 'http://127.0.0.1:4193' . $path; }
function site_url( $path = '', $scheme = '' ) { return home_url( '/login-preview-no-submit' ); }
function is_user_logged_in() { return false; }
function get_option( $key ) { return 'users_can_register' === $key; }
function wp_registration_url() { return home_url( '/registration.html' ); }
function wp_lostpassword_url() { return '#password-reset-preview'; }
function esc_html__( $text, $domain = '' ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html_e( $text, $domain = '' ) { echo esc_html__( $text ); }
function esc_attr_e( $text, $domain = '' ) { echo esc_html__( $text ); }
function esc_attr( $text ) { return esc_html__( $text ); }
function esc_url( $text ) { return esc_html__( $text ); }
function checked( $value ) { if ( $value ) echo 'checked'; }
function iarf_theme_appearance_locale_attributes() { echo 'lang="en" dir="ltr"'; }
function do_action( $hook ) {
    if ( 'login_form' === $hook ) echo '<p class="login-turnstile-wrapper">Security widget placeholder</p>';
}
function get_header() {
    global $theme_root, $fixture_mode;
    $theme = json_decode( file_get_contents( $theme_root . '/theme.json' ), true );
    $tokens = [];
    foreach ( $theme['settings']['color']['palette'] as $value ) $tokens[] = '--wp--preset--color--' . $value['slug'] . ':' . $value['color'];
    foreach ( $theme['settings']['typography']['fontSizes'] as $value ) $tokens[] = '--wp--preset--font-size--' . $value['slug'] . ':' . $value['size'];
    foreach ( $theme['settings']['typography']['fontFamilies'] as $value ) $tokens[] = '--wp--preset--font-family--' . $value['slug'] . ':' . $value['fontFamily'];
    echo '<!doctype html><html lang="en"' . ( $fixture_mode ? ' data-iarf-mode="' . $fixture_mode . '"' : '' ) . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Theme login preview</title><style>:root{' . implode( ';', $tokens ) . '}body{margin:0}</style><link rel="stylesheet" href="/theme-base.css"><link rel="stylesheet" href="/theme-tokens.css"><link rel="stylesheet" href="/theme-controls.css"></head><body data-iarf-appearance="v1" data-iarf-product="theme"><p style="text-align:center;padding:1rem">Local preview: the actual theme template; authentication is disabled.</p>';
}
function get_footer() { echo '</body></html>'; }
require $theme_root . '/page-template-login.php';
