<?php
/** The update prompt's words and the embed sign-in prompt are translated, and the sign-in returns to the page. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
$GLOBALS['translation_calls'] = array();
function __( $text, $domain = '' ) {
    $GLOBALS['translation_calls'][] = array( $text, $domain );
    return 'tr:' . $text;
}
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function wp_kses_post( $value ) { return $value; }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function get_permalink( $post = null ) { return 'https://iarf.test/members/'; }
function home_url( $path = '/' ) { return 'https://iarf.test' . $path; }
function wp_login_url( $redirect = '' ) { return 'https://iarf.test/wp-login.php?redirect_to=' . rawurlencode( $redirect ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/helpers.php';

function embed_strings_check( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$prompt = iarf_network_embed_login_prompt();
embed_strings_check( str_starts_with( $prompt, '<p>tr:Please <a href="' ), 'the embed sign-in sentence is translated' );
embed_strings_check(
    str_contains( $prompt, 'href="https://iarf.test/wp-login.php?redirect_to=' . rawurlencode( 'https://iarf.test/members/' ) . '"' ),
    'the embed sign-in returns to the page that holds the embed'
);

$strings = iarf_network_pwa_prompt_strings();
embed_strings_check(
    array( 'title', 'message', 'reload', 'later', 'heading', 'dismiss' ) === array_keys( $strings ),
    'the update prompt passes every word it shows'
);
embed_strings_check( 'tr:Update available' === $strings['title'] && 'tr:Reload' === $strings['reload'], 'the update prompt words are translated' );

foreach ( $GLOBALS['translation_calls'] as $call ) {
    embed_strings_check( 'iarf-network' === $call[1], 'every word is translated in the iarf-network text domain' );
}

echo "PWA and embed string tests passed.\n";
