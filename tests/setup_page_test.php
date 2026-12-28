<?php
/** Settings > (the Network): who sees the offer, what the form keeps, and that nobody else can change it. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/' );

$options = array();
$actor   = true;
$screen  = 'dashboard';
$checks  = 0;

final class Setup_Page_Stop extends RuntimeException {}

function add_action( ...$ignored ): void {}
function add_filter( ...$ignored ): void {}
function iarf_network_name(): string { return "O'Neill <Circle>"; }
function add_options_page( string $title, string $menu, ...$rest ): bool { $GLOBALS['menu'] = $menu; return false; }
function plugin_basename( string $file ): string { return 'iarf-network/' . basename( $file ); }
function __( string $text, string $domain = '' ): string { return $text; }
function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ): string { return esc_html( $text ); }
function esc_url( $text ): string { return esc_html( $text ); }
function esc_html__( string $text, string $domain = '' ): string { return esc_html( $text ); }
function admin_url( string $path = '' ): string { return 'https://site.test/wp-admin/' . $path; }
function wp_nonce_url( string $address, string $action ): string { return $address . '&_wpnonce=' . $action; }
function add_query_arg( string $key, string $value, string $address ): string { return "{$address}&{$key}={$value}"; }
function get_current_screen(): object { return (object) array( 'id' => $GLOBALS['screen'] ); }
function current_user_can( string $capability ): bool { return 'manage_options' === $capability && $GLOBALS['actor']; }
function get_option( string $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function update_option( string $name, $value ): bool { $GLOBALS['options'][ $name ] = $value; return true; }
function delete_option( string $name ): bool { unset( $GLOBALS['options'][ $name ] ); return true; }
function sanitize_text_field( string $text ): string { return trim( strip_tags( $text ) ); }
function wp_unslash( $value ) { return is_string( $value ) ? stripslashes( $value ) : $value; }
function wp_get_referer() { return false; }
function check_admin_referer( string $action ): void { if ( ( $_POST['_wpnonce'] ?? $_GET['_wpnonce'] ?? '' ) !== $action ) throw new Setup_Page_Stop( 'nonce' ); }
function wp_die( ...$arguments ): never { throw new Setup_Page_Stop( 'refused' ); }
function wp_safe_redirect( string $address ): void { throw new Setup_Page_Stop( 'to ' . $address ); }

final class IARF_First_Setup { public static function address(): string { return admin_url( 'admin.php?page=iarf-network-first-setup' ); } }
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/admin/class-setup-page.php';

$expect = static function ( bool $passed, string $what ) use ( &$checks ): void {
	++$checks;
	if ( ! $passed ) {
		fwrite( STDERR, "Setup page test failed: {$what}\n" );
		exit( 1 );
	}
};
$answer = static function ( callable $call ): string {
	try {
		$call();
	} catch ( Setup_Page_Stop $stop ) {
		return $stop->getMessage();
	}
	return 'nothing';
};
$offer = static function (): string {
	ob_start();
	IARF_Setup_Page::offer();
	return (string) ob_get_clean();
};

// The offer is for an administrator of a new site, on two screens, until it is put away.
$expect( '' === $offer(), 'a site that was not new shows no offer' );
$options[ IARF_Setup_Page::OFFERED ] = '1';
$expect( str_contains( $offer(), 'admin.php?page=iarf-network-first-setup' ) && str_contains( IARF_Setup_Page::add_link( array() )[0], 'first-setup' ), 'a new site is offered the first set-up' );
$screen = 'edit-post';
$expect( '' === $offer(), 'the offer stays off other screens' );
$screen = 'plugins';
$actor  = false;
$expect( '' === $offer(), 'only administrators see the offer' );
$_GET = array( '_wpnonce' => 'iarf_network_setup_later' );
$expect( 'refused' === $answer( array( IARF_Setup_Page::class, 'put_away' ) ) && isset( $options[ IARF_Setup_Page::OFFERED ] ), 'only administrators put it away' );
$actor = true;
$_GET  = array();
$expect( 'nonce' === $answer( array( IARF_Setup_Page::class, 'put_away' ) ), 'a link from elsewhere does not put it away' );
$_GET = array( '_wpnonce' => 'iarf_network_setup_later' );
$expect( str_starts_with( $answer( array( IARF_Setup_Page::class, 'put_away' ) ), 'to ' ) && '' === $offer(), '"Not now" ends the offer' );

// The form.
$options['iarf_network_identity'] = array( 'name' => 'Old', 'icon_192' => '/icon.png' );
$_POST = array( 'name' => ' O\\\'Neill <b>Circle</b> ', 'short_name' => '', 'theme_color' => '#0A7C86', 'icon_192' => '/other.png' );
$expect( 'nonce' === $answer( array( IARF_Setup_Page::class, 'save_identity' ) ) && 'Old' === $options['iarf_network_identity']['name'], 'a form from elsewhere changes nothing' );
$_POST['_wpnonce'] = 'iarf_network_setup_identity';
$actor             = false;
$expect( 'refused' === $answer( array( IARF_Setup_Page::class, 'save_identity' ) ) && 'Old' === $options['iarf_network_identity']['name'], 'a member changes nothing' );
$actor = true;
$expect( str_contains( $answer( array( IARF_Setup_Page::class, 'save_identity' ) ), 'saved=1' ), 'the form leads back to the page' );
$expect( array( 'name' => "O'Neill Circle", 'icon_192' => '/icon.png', 'theme_color' => '#0a7c86' ) === $options['iarf_network_identity'], 'the name and colour are kept in plain text, and the pictures stay' );

$same = array( 'name' => '', 'short_name' => '', 'theme_color' => '#1F2937' );
IARF_Setup_Page::add_page();
$expect( 'O&#039;Neill &lt;Circle&gt;' === $menu, 'WordPress prints the name of a menu as it is, so it goes there escaped' );
$expect( array() === IARF_Setup_Page::identity_with( array( 'name' => 'Old', 'theme_color' => '#0a7c86' ), $same ), 'empty names and the neutral colour store nothing' );
$expect( ! isset( IARF_Setup_Page::identity_with( array(), array( 'theme_color' => 'red;}' ) )['theme_color'] ), 'only a colour is a colour' );
$expect( 80 === mb_strlen( IARF_Setup_Page::identity_with( array(), array( 'name' => str_repeat( 'ő', 200 ) ) )['name'] ), 'a long name is cut' );

echo "Setup page test passed: {$checks} checks.\n";
