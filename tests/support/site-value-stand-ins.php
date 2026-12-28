<?php
/**
 * WordPress stand-ins for the site-value tests: a hook registry with WordPress's order rules and the
 * calls the Network makes on these paths. Tests set options, page paths and the query through
 * $GLOBALS['stand_in'].
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/example/wordpress/' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

final class WP_Post {
	public int $ID;
	public string $post_name;
	public string $post_title;
	public function __construct( int $id = 0, string $name = '', string $title = '' ) {
		$this->ID         = $id;
		$this->post_name  = $name;
		$this->post_title = $title;
	}
}

$GLOBALS['stand_in'] = array(
	'home'           => 'https://example.org',
	'bloginfo'       => array(
		'name'        => 'Example Network',
		'description' => 'Example tagline',
		'url'         => 'https://example.org',
	),
	'options'        => array(),
	'pages'          => array(),
	'query'          => array(),
	'logged_in'      => false,
	'hooks'          => array(),
	'did'            => array(),
	'mail'           => array(),
);

function stand_in_run_hooks( string $tag, array $args, bool $filter ) {
	$value = $args[0] ?? null;
	$hooks = $GLOBALS['stand_in']['hooks'][ $tag ] ?? array();
	ksort( $hooks );
	foreach ( $hooks as $list ) {
		foreach ( $list as $entry ) {
			[ $callback, $accepted ] = $entry;
			$call_args = $filter ? array_merge( array( $value ), array_slice( $args, 1 ) ) : $args;
			$call_args = array_slice( $call_args, 0, max( 1, $accepted ) );
			$result    = $callback( ...$call_args );
			if ( $filter ) {
				$value = $result;
			}
		}
	}
	return $filter ? $value : null;
}

function add_filter( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	$GLOBALS['stand_in']['hooks'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
	return true;
}

function add_action( string $tag, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function has_filter( string $tag, $callback = false ) {
	return ! empty( $GLOBALS['stand_in']['hooks'][ $tag ] );
}

function apply_filters( string $tag, $value, ...$args ) {
	return stand_in_run_hooks( $tag, array_merge( array( $value ), $args ), true );
}

function do_action( string $tag, ...$args ): void {
	$GLOBALS['stand_in']['did'][ $tag ] = ( $GLOBALS['stand_in']['did'][ $tag ] ?? 0 ) + 1;
	stand_in_run_hooks( $tag, $args, false );
}

function did_action( string $tag ): int {
	return (int) ( $GLOBALS['stand_in']['did'][ $tag ] ?? 0 );
}

function get_option( string $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['stand_in']['options'] ) ? $GLOBALS['stand_in']['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
	$GLOBALS['stand_in']['options'][ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	unset( $GLOBALS['stand_in']['options'][ $name ] );
	return true;
}

function get_bloginfo( string $show = '', string $filter = 'raw' ): string {
	return (string) ( $GLOBALS['stand_in']['bloginfo'][ $show ] ?? '' );
}

function home_url( string $path = '', ?string $scheme = null ): string {
	$base = rtrim( (string) $GLOBALS['stand_in']['home'], '/' );
	if ( '' === $path ) {
		return $base;
	}
	if ( ! in_array( $path[0], array( '/', '?', '#' ), true ) ) {
		$path = '/' . $path;
	}
	return $base . $path;
}

function site_url( string $path = '', ?string $scheme = null ): string {
	return home_url( $path, $scheme );
}

function admin_url( string $path = '', string $scheme = 'admin' ): string {
	return home_url( '/wp-admin/' . ltrim( $path, '/' ) );
}

function wp_login_url( string $redirect = '', bool $force_reauth = false ): string {
	$url = home_url( '/wp-login.php' );
	return '' === $redirect ? $url : $url . '?redirect_to=' . rawurlencode( $redirect );
}

function wp_registration_url(): string {
	return home_url( '/wp-login.php?action=register' );
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

function _x( string $text, string $context, string $domain = 'default' ): string {
	return $text;
}

function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	return 1 === $number ? $single : $plural;
}

function _e( string $text, string $domain = 'default' ): void {
	echo $text;
}

function esc_html__( string $text, string $domain = 'default' ): string {
	return esc_html( $text );
}

function esc_attr__( string $text, string $domain = 'default' ): string {
	return esc_attr( $text );
}

function esc_html_e( string $text, string $domain = 'default' ): void {
	echo esc_html( $text );
}

function esc_attr_e( string $text, string $domain = 'default' ): void {
	echo esc_attr( $text );
}

function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_attr( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $url, $protocols = null ): string {
	return (string) $url;
}

function esc_url_raw( $url, $protocols = null ): string {
	return (string) $url;
}

function esc_js( $text ): string {
	return addslashes( (string) $text );
}

function wp_kses_post( $data ): string {
	return (string) $data;
}

function wp_specialchars_decode( $text, $quote_style = ENT_QUOTES ): string {
	return htmlspecialchars_decode( (string) $text, $quote_style );
}

function wp_strip_all_tags( $text, bool $remove_breaks = false ): string {
	$text = preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $text );
	$text = trim( strip_tags( (string) $text ) );
	if ( $remove_breaks ) {
		$text = (string) preg_replace( '/[\r\n\t ]+/', ' ', $text );
	}
	return $text;
}

function sanitize_text_field( $text ): string {
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) );
}

function sanitize_hex_color( $color ): ?string {
	return 1 === preg_match( '/^#[0-9a-fA-F]{6}$/', (string) $color ) ? (string) $color : null;
}

function wp_unslash( $value ) {
	return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( (string) $value );
}

function strip_shortcodes( string $content ): string {
	return (string) preg_replace( '~\[/?[a-zA-Z0-9_-]+[^\]]*\]~', '', $content );
}

function wp_html_excerpt( string $text, int $length, string $more = '' ): string {
	if ( mb_strlen( $text ) <= $length ) {
		return $text;
	}
	return mb_substr( $text, 0, $length ) . $more;
}

function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

function trailingslashit( string $value ): string {
	return rtrim( $value, '/\\' ) . '/';
}

function untrailingslashit( string $value ): string {
	return rtrim( $value, '/\\' );
}

function add_query_arg( $key, $value = null, $url = '' ): string {
	if ( is_array( $key ) ) {
		$url   = (string) $value;
		$pairs = $key;
	} else {
		$pairs = array( (string) $key => $value );
	}
	foreach ( $pairs as $name => $item ) {
		$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurlencode( (string) $name ) . '=' . rawurlencode( (string) $item );
	}
	return $url;
}

function wp_json_encode( $value, int $flags = 0, int $depth = 512 ) {
	return json_encode( $value, $flags, $depth );
}

function absint( $value ): int {
	return abs( (int) $value );
}

function is_email( $email ) {
	return false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) ? (string) $email : false;
}

function is_admin(): bool {
	return false;
}

function wp_doing_ajax(): bool {
	return false;
}

function is_404(): bool {
	return false;
}

function is_singular( $post_types = '' ): bool {
	return false;
}

function is_user_logged_in(): bool {
	return (bool) $GLOBALS['stand_in']['logged_in'];
}

function get_current_user_id(): int {
	return $GLOBALS['stand_in']['logged_in'] ? 1 : 0;
}

function get_query_var( string $var, $default = '' ) {
	return $GLOBALS['stand_in']['query'][ $var ] ?? $default;
}

function shortcode_atts( array $pairs, $atts, string $shortcode = '' ): array {
	$atts = (array) $atts;
	$out  = array();
	foreach ( $pairs as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

function get_page_by_path( string $page_path, $output = OBJECT, $post_type = 'page' ) {
	$path = trim( $page_path, '/' );
	if ( ! isset( $GLOBALS['stand_in']['pages'][ $path ] ) ) {
		return null;
	}
	return new WP_Post( (int) $GLOBALS['stand_in']['pages'][ $path ], $path, $path );
}

function get_site_icon_url( int $size = 512, string $default = '' ): string {
	return home_url( '/site-icon-' . $size . '.png' );
}

/** Thrown by the redirect stand-in, so a test sees the redirect without the request ending. */
final class StandInRedirect extends RuntimeException {
	public function __construct( public string $location, public int $status, public string $reason ) {
		parent::__construct( 'redirect' );
	}
}

function wp_safe_redirect( string $location, int $status = 302, string $reason = '' ): bool {
	throw new StandInRedirect( $location, $status, $reason );
}

function wp_redirect( string $location, int $status = 302, string $reason = '' ): bool {
	return wp_safe_redirect( $location, $status, $reason );
}

function get_userdata( int $user_id ) {
	return false;
}

function mysql2date( string $format, string $date, bool $translate = true ): string {
	return '2026-01-01';
}

function get_date_from_gmt( string $date, string $format = 'Y-m-d H:i:s' ): string {
	return $date;
}

function wp_get_attachment_url( int $attachment_id ) {
	return $attachment_id > 0 ? home_url( '/uploads/attachment-' . $attachment_id . '.jpg' ) : false;
}

function wp_get_attachment_image_src( int $attachment_id, $size = 'thumbnail', bool $icon = false ) {
	return $attachment_id > 0 ? array( home_url( '/uploads/attachment-' . $attachment_id . '-thumb.jpg' ), 150, 150, true ) : false;
}

function sanitize_file_name( string $name ): string {
	return (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name );
}

function plugin_dir_path( string $file ): string {
	return dirname( $file ) . '/';
}

function plugin_dir_url( string $file ): string {
	return home_url( '/wp-content/plugins/iarf-network/' );
}

function plugins_url( string $path = '', string $plugin = '' ): string {
	return home_url( '/wp-content/plugins/iarf-network/' . ltrim( $path, '/' ) );
}

function __return_false(): bool {
	return false;
}

function __return_true(): bool {
	return true;
}

function __return_empty_string(): string {
	return '';
}

function __return_empty_array(): array {
	return array();
}
