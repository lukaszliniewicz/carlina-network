<?php
/**
 * The digest chunk in each member's language (TR-52a, rule 4).
 *
 * One chunk with a Polish, an English and a German member (the
 * scheduler context: no request, no current user). Each mail is in
 * its member's language — subject, headings, counts and dates —
 * with the unread message items unchanged, and the locale is
 * restored after every member and after the chunk.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

const DIGEST_RUN_TS = 1757000000;

$GLOBALS['digest_locales'] = [ 11 => 'pl_PL', 12 => 'en_US', 13 => 'de_DE_formal' ];
$GLOBALS['digest_locale'] = 'en_US';
$GLOBALS['digest_locale_stack'] = [];
$GLOBALS['digest_emails'] = [];
$GLOBALS['digest_deliveries'] = [];
$GLOBALS['digest_options'] = [ 'iarf_digest_active_run_daily' => [ 'run_timestamp' => DIGEST_RUN_TS, 'started_at' => DIGEST_RUN_TS ] ];
$GLOBALS['digest_meta'] = [];
$GLOBALS['digest_scheduled'] = [];

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class DigestTestWpdb {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $usermeta = 'wp_usermeta';
	public string $last_error = '';
	public function prepare( $sql, ...$args ) {
		$out = (string) $sql;
		foreach ( $args as $arg ) {
			$replacement = is_int( $arg ) ? (string) $arg : "'" . $arg . "'";
			$out = preg_replace( '/%[ds]/', $replacement, $out, 1 ) ?? $out;
		}
		return $out;
	}
	public function get_col( $sql ) {
		if ( str_contains( $sql, 'ORDER BY ID ASC' ) ) return [ 11, 12, 13 ];
		return [];
	}
	public function get_results( $sql ) {
		if ( str_contains( $sql, 'iarf_chat_messages' ) ) {
			$messages = [];
			for ( $i = 1; $i <= 5; $i++ ) {
				$messages[] = (object) [
					'id' => 900 + $i,
					'thread_id' => 42,
					'sender_id' => 5,
					'content' => 'People wrote this message number ' . $i . '.',
					'type' => 'text',
					'created_at' => '2026-09-05 09:30:00',
					'sender_name' => 'Member 5',
					'subject' => 'People subject',
				];
			}
			return $messages;
		}
		return [];
	}
	public function get_var( $sql ) { return null; }
	public function get_row( $sql ) { return null; }
}
$GLOBALS['wpdb'] = new DigestTestWpdb();

final class IARF_Outbound_Email {
	public function __construct( public array $args ) {}
}
final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['digest_emails'][] = [ 'args' => $email->args, 'locale' => $GLOBALS['digest_locale'] ];
		return true;
	}
}

function add_action( ...$args ) {}
function do_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function __( $text, $domain = '' ) {
	$prefixes = [ 'pl_PL' => '[pl]', 'de_DE_formal' => '[de]', 'en_US' => '' ];
	return ( $prefixes[ $GLOBALS['digest_locale'] ] ?? '' ) . $text;
}
function _n( $single, $plural, $count, $domain = '' ) { return __( 1 === (int) $count ? $single : $plural, $domain ); }
function _x( $text, $context, $domain = '' ) { unset( $context ); return $text; }
function get_current_user_id() { return (int) ( $GLOBALS['digest_current_user'] ?? 0 ); }
function wp_set_current_user( $id ) { $GLOBALS['digest_current_user'] = (int) $id; return (object) [ 'ID' => (int) $id ]; }
function get_locale() { return $GLOBALS['digest_locale']; }
function is_locale_switched() { return [] !== $GLOBALS['digest_locale_stack']; }
function switch_to_locale( $locale ) { $GLOBALS['digest_locale_stack'][] = $GLOBALS['digest_locale']; $GLOBALS['digest_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $p = array_pop( $GLOBALS['digest_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['digest_locale'] = $p; }
function get_user_meta( $id, $key, $single = false ) {
	if ( 'locale' === $key ) return $GLOBALS['digest_locales'][ (int) $id ] ?? '';
	return $GLOBALS['digest_meta'][ (int) $id ][ $key ] ?? '';
}
function add_user_meta( $id, $key, $value, $unique = false ) {
	$id = (int) $id;
	if ( $unique && array_key_exists( $key, $GLOBALS['digest_meta'][ $id ] ?? [] ) ) return false;
	$GLOBALS['digest_meta'][ $id ][ $key ] = $value;
	return true;
}
function update_user_meta( $id, $key, $value, $previous = null ) {
	$id = (int) $id;
	$current = $GLOBALS['digest_meta'][ $id ][ $key ] ?? '';
	if ( 4 === func_num_args() && $current !== $previous ) return false;
	$GLOBALS['digest_meta'][ $id ][ $key ] = $value;
	return true;
}
function get_option( $key, $default = false ) {
	if ( 'date_format' === $key ) return 'j M Y';
	if ( 'time_format' === $key ) return 'H:i';
	return $GLOBALS['digest_options'][ $key ] ?? $default;
}
function add_option( $key, $value, ...$args ) {
	if ( array_key_exists( $key, $GLOBALS['digest_options'] ) ) return false;
	$GLOBALS['digest_options'][ $key ] = $value;
	return true;
}
function update_option( $key, $value, ...$args ) { $GLOBALS['digest_options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['digest_options'][ $key ] ); return true; }
function wp_next_scheduled( ...$args ) { return false; }
function wp_schedule_single_event( ...$args ) { return true; }
function wp_clear_scheduled_hook( ...$args ) { return true; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_timezone() { return new DateTimeZone( 'Europe/Warsaw' ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function add_query_arg( $key, $value, $url = '' ) { return $url . '?' . $key . '=' . $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, is_array( $args ) ? $args : [] ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function wp_unslash( $value ) { return $value; }
function wp_kses_post( $value ) { return (string) $value; }
function get_bloginfo( $field = '' ) {
	if ( 'language' === $field ) return str_replace( '_', '-', $GLOBALS['digest_locale'] );
	return 'IARF Network';
}
function get_theme_mod( $key ) { return 0; }
function wp_get_attachment_image_src( ...$args ) { return false; }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ); }
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$date = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
	if ( $timezone instanceof DateTimeZone ) $date = $date->setTimezone( $timezone );
	$out = $date->format( (string) $format );
	$names = [
		'en_US' => [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun' ],
		'pl_PL' => [ 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru', 'pon.', 'wt.', 'śr.', 'czw.', 'pt.', 'sob.', 'niedz.' ],
		'de_DE_formal' => [ 'Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez', 'Mo.', 'Di.', 'Mi.', 'Do.', 'Fr.', 'Sa.', 'So.' ],
	];
	$en = $names['en_US'];
	$loc = $names[ $GLOBALS['digest_locale'] ] ?? $en;
	foreach ( $en as $i => $name ) {
		if ( $loc[ $i ] !== $name ) $out = str_replace( $name, $loc[ $i ], $out );
	}
	return $out;
}
function get_userdata( $id ) {
	$names = [ 11 => 'Anna Kowalska', 12 => 'Bob Smith', 13 => 'Clara Schmidt' ];
	return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test', 'display_name' => $names[ (int) $id ] ?? 'Member', 'user_login' => 'member' . (int) $id ];
}
function iarf_user_is_approved( $id ) { return true; }
function iarf_member_shows_message_text( $id ): bool { return true; }
function iarf_notification_get_preferences( $id, $migrate = true ) {
	unset( $migrate, $id );
	return [
		'network_digest_frequency' => 'never',
		'messages' => [ 'email_frequency' => 'daily' ],
		'email_frequency' => 'none',
		'groups' => [],
		'courses' => [],
	];
}
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$key = "$source:$id:$user:$channel";
	if ( isset( $GLOBALS['digest_deliveries'][ $key ] ) ) return true;
	$result = $callback();
	if ( false !== $result ) $GLOBALS['digest_deliveries'][ $key ] = true;
	return false !== $result;
}
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['digest_scheduled'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) { $GLOBALS['digest_scheduled'][] = [ $hook, $args, $attempt ]; return true; }

function digest_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail digest language test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

iarf_process_digest_chunk_logic( 0, 'daily', DIGEST_RUN_TS, 0 );

digest_assert( 3 === count( $GLOBALS['digest_emails'] ), 'the chunk mailed all three members, got ' . count( $GLOBALS['digest_emails'] ) );
[ $pl, $en, $de ] = $GLOBALS['digest_emails'];
digest_assert( 'pl_PL' === $pl['locale'] && 'en_US' === $en['locale'] && 'de_DE_formal' === $de['locale'], 'each digest was built inside its member locale' );
digest_assert( str_contains( $pl['args']['subject'], '[pl]Your' ) && str_contains( $pl['args']['subject'], 'summary' ), 'Polish digest subject is Polish, got ' . json_encode( $pl['args']['subject'] ) );
digest_assert( ! str_contains( $en['args']['subject'], '[pl]' ) && str_contains( $en['args']['subject'], 'Your' ), 'English digest subject unchanged' );
digest_assert( str_contains( $de['args']['subject'], '[de]Your' ), 'German digest subject is formal German, got ' . json_encode( $de['args']['subject'] ) );
digest_assert( str_contains( $pl['args']['html'], '[pl]Unread Messages' ), 'Polish section heading is Polish' );
digest_assert( str_contains( $en['args']['html'], 'Unread Messages' ) && ! str_contains( $en['args']['html'], '[pl]Unread' ), 'English section heading unchanged' );
digest_assert( str_contains( $pl['args']['html'], 'People wrote this message number 3.' ) && str_contains( $en['args']['html'], 'People wrote this message number 3.' ) && str_contains( $de['args']['html'], 'People wrote this message number 3.' ), 'message items are unchanged in every language' );
digest_assert( str_contains( $pl['args']['html'], 'wrz' ) && ! str_contains( $pl['args']['html'], 'Sep 5, 2026' ), 'Polish digest dates are written in Polish' );
digest_assert( str_contains( $en['args']['html'], 'Sep 5, 2026' ) || str_contains( $en['args']['html'], '5 Sep 2026' ), 'English digest dates stay English' );
digest_assert( str_contains( $pl['args']['html'], '[pl]And' ) && str_contains( $pl['args']['html'], '2' ), 'Polish continuation count is written in Polish' );
digest_assert( str_contains( $pl['args']['html'], '<html lang=' ) && str_contains( $pl['args']['html'], "lang='pl-PL'" ), 'Polish digest carries lang pl-PL' );
digest_assert( str_contains( $de['args']['html'], "lang='de-DE'" ), 'German digest carries lang de-DE' );
digest_assert( 'en_US' === $GLOBALS['digest_locale'] && [] === $GLOBALS['digest_locale_stack'], 'the locale is restored after the chunk' );

echo "Mail digest language test passed.\n";
