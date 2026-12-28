<?php
/**
 * The mail frame in the recipient's language (TR-52a, rule 5).
 *
 * The shell's defaults (header label, footer link and note, the reply
 * tip) are written inside the recipient's switch, <html lang> follows
 * the switched locale (with de_DE_formal's tag as de-DE), and the
 * plain-text part, derived from the HTML envelope, follows the HTML.
 * People's words in the content slot pass through untouched.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['frame_meta'] = [ 7 => 'pl_PL', 11 => 'de_DE_formal', 8 => 'en_US' ];
$GLOBALS['frame_available'] = [ 'pl_PL', 'de_DE', 'de_DE_formal', 'nl_NL', 'hu_HU', 'ja', 'hi_IN' ];
$GLOBALS['frame_locale'] = 'en_US';
$GLOBALS['frame_stack'] = [];
$GLOBALS['frame_sent'] = [];

function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function do_action( ...$args ) {}
function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, is_array( $args ) ? $args : [] ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function get_bloginfo( $field = '' ) {
	if ( 'name' === $field ) return 'IARF Network';
	if ( 'language' === $field ) return 'de-DE-formal' === $GLOBALS['frame_locale'] ? 'de-DE-formal' : str_replace( '_', '-', $GLOBALS['frame_locale'] );
	return '';
}
function get_option( $key, $default = false ) { return 'admin_email' === $key ? 'hq@example.test' : $default; }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ); }
function get_theme_mod( $key ) { return 0; }
function wp_get_attachment_image_src( ...$args ) { return false; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$date = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
	if ( $timezone instanceof DateTimeZone ) $date = $date->setTimezone( $timezone );
	return $date->format( (string) $format );
}
function get_user_meta( $user_id, $key, $single = false ) {
	return 'locale' === $key ? ( $GLOBALS['frame_meta'][ (int) $user_id ] ?? '' ) : '';
}
function get_available_languages() { return $GLOBALS['frame_available']; }
function get_locale() { return $GLOBALS['frame_locale']; }
function is_locale_switched() { return [] !== $GLOBALS['frame_stack']; }
function switch_to_locale( $locale ) {
	if ( ! empty( $GLOBALS['frame_refuse_en'] ) && 'en_US' === $locale ) return false;
	$GLOBALS['frame_stack'][] = $GLOBALS['frame_locale'];
	$GLOBALS['frame_locale'] = (string) $locale;
	return true;
}
function restore_previous_locale() {
	$previous = array_pop( $GLOBALS['frame_stack'] );
	if ( is_string( $previous ) ) $GLOBALS['frame_locale'] = $previous;
}
function __( $text, $domain = '' ) {
	$prefixes = [ 'pl_PL' => '[pl]', 'de_DE_formal' => '[de]', 'en_US' => '' ];
	$effective = class_exists( 'IARF_Mail_Locale', false ) ? ( IARF_Mail_Locale::active_locale() ?? $GLOBALS['frame_locale'] ) : $GLOBALS['frame_locale'];
	return ( $prefixes[ $effective ] ?? '' ) . $text;
}
function bp_get_user_meta( ...$args ) { return ''; }
function bp_activity_get_meta( ...$args ) { return ''; }
function bp_activity_get( ...$args ) { return [ 'activities' => [] ]; }
function get_avatar_url( ...$args ) { return ''; }
function wp_kses_post( $value ) { return (string) $value; }
function wpautop( $value ) { return '<p>' . $value . '</p>'; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }

final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['frame_sent'][] = [ 'email' => $email, 'locale' => $GLOBALS['frame_locale'] ];
		return true;
	}
}

function frame_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail frame test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/appearance-v1/locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

$send_one = static function( int $user_id, string $body ) {
	return IARF_Mail_Locale::in_locale( $user_id, static function() use ( $body ) {
		return iarf_send_notification_email( [
			'to' => 'member@example.test',
			'subject' => 'A subject people wrote',
			'content' => '<p>' . $body . '</p>',
			'link' => 'https://example.test/network/activity/1/',
			'button_text' => 'View Post',
			'reply_to' => 'reply@example.test',
		] );
	} );
};

// Polish member and English member receive the same people's words,
// each inside their own frame.
$send_one( 7, 'People wrote this in Polish. Zażółć gęślą jaźń.' );
$send_one( 8, 'People wrote this in Polish. Zażółć gęślą jaźń.' );
frame_assert( 2 === count( $GLOBALS['frame_sent'] ), 'both members were written' );
[ $polish, $english ] = $GLOBALS['frame_sent'];
frame_assert( 'pl_PL' === $polish['locale'] && 'en_US' === $english['locale'], 'each envelope was built inside its recipient locale' );
frame_assert( str_contains( $polish['email']->html(), '<html lang=\'pl-PL\'>' ), 'the Polish mail carries lang pl-PL' );
frame_assert( str_contains( $english['email']->html(), "<html lang='en-US'>" ), 'the English mail carries lang en-US' );
frame_assert( str_contains( $polish['email']->html(), '[pl]Network Update' ), 'the Polish mail header label is written in Polish' );
frame_assert( str_contains( $polish['email']->html(), '[pl]Manage Email Preferences' ), 'the Polish mail footer link is written in Polish' );
frame_assert( str_contains( $polish['email']->html(), '[pl]You received this email based on your notification settings.' ), 'the Polish mail footer note is written in Polish' );
frame_assert( str_contains( $polish['email']->html(), '[pl]Tip:' ) && str_contains( $polish['email']->html(), '[pl]You can reply directly' ), 'the Polish mail reply tip is written in Polish' );
frame_assert( ! str_contains( $polish['email']->html(), ">Network Update<" ) && ! str_contains( $english['email']->html(), '[pl]' ), 'the frames do not bleed into each other' );
frame_assert( str_contains( $polish['email']->html(), 'People wrote this in Polish.' ) && str_contains( $english['email']->html(), 'People wrote this in Polish.' ), "people's words are the same in both mails" );
frame_assert( 'en_US' === $GLOBALS['frame_locale'] && [] === $GLOBALS['frame_stack'], 'the locale is restored after both sends' );

// Plain text is derived from the HTML envelope, so it follows the
// HTML's language.
frame_assert( str_contains( $polish['email']->plain_text(), '[pl]Network Update' ), 'the Polish plain text carries the Polish frame' );
frame_assert( str_contains( $polish['email']->plain_text(), 'People wrote this in Polish.' ), 'the Polish plain text keeps people words' );
frame_assert( substr_count( $polish['email']->plain_text(), 'Manage Email Preferences' ) === substr_count( $polish['email']->plain_text(), '[pl]Manage Email Preferences' ), 'the Polish plain text has no untranslated English footer link' );
frame_assert( str_contains( $english['email']->plain_text(), 'Manage Email Preferences' ), 'the English plain text carries the English footer' );

// de_DE_formal: the catalogue is the formal German one, and its
// document tag is de-DE.
$GLOBALS['frame_sent'] = [];
$send_one( 11, 'People wrote this too.' );
frame_assert( 1 === count( $GLOBALS['frame_sent'] ), 'the formal German member was written' );
$german = $GLOBALS['frame_sent'][0];
frame_assert( 'de_DE_formal' === $german['locale'], 'the formal German mail is built under de_DE_formal' );
frame_assert( str_contains( $german['email']->html(), "<html lang='de-DE'>" ), 'the formal German mail carries lang de-DE, not de-DE-formal' );
frame_assert( str_contains( $german['email']->html(), '[de]Network Update' ), 'the formal German mail header is written in formal German' );

// The reply tip and the template read on their own, inside a switch.
$tip = IARF_Mail_Locale::in_locale( 7, static fn() => iarf_build_html_email_reply_tip() );
frame_assert( str_contains( $tip, '[pl]Tip:' ), 'the reply tip follows the switched locale on its own' );

// No mail switch active: frame defaults stay English even in a
// Polish signed-in request (TR-52b mail must not change).
$GLOBALS['frame_locale'] = 'pl_PL';
$bare_template = iarf_get_email_template( [ 'title' => 'T', 'content' => '<p>Body</p>' ] );
frame_assert( str_contains( $bare_template, 'Network Update' ) && ! str_contains( $bare_template, '[pl]Network Update' ), 'with no switch active the frame header default stays English in a Polish request' );
frame_assert( str_contains( $bare_template, 'Manage Notification Settings' ) && ! str_contains( $bare_template, '[pl]Manage Notification Settings' ), 'with no switch active the frame footer default stays English' );
$GLOBALS['frame_locale'] = 'en_US';

// A refused en_US switch (WordPress considers the request already
// English) still gives the English recipient an English frame,
// because the mail stack, not the WordPress switch, is in charge.
$GLOBALS['frame_locale'] = 'pl_PL';
$GLOBALS['frame_refuse_en'] = true;
$GLOBALS['frame_sent'] = [];
$send_one( 8, 'People wrote this in Polish. Zażółć gęślą jaźń.' );
frame_assert( 1 === count( $GLOBALS['frame_sent'] ), 'the English recipient was written despite the refused switch' );
$refused = $GLOBALS['frame_sent'][0];
frame_assert( 'en_US' === $refused['locale'] || 'en_US' === IARF_Mail_Locale::locale_for_user( 8 ), 'the English recipient resolves to English' );
frame_assert( str_contains( $refused['email']->html(), "lang='en-US'" ), 'the refused-switch mail carries lang en-US from the mail stack' );
frame_assert( ! str_contains( $refused['email']->html(), '[pl]Network Update' ) && str_contains( $refused['email']->html(), 'Network Update' ), 'the refused-switch mail frame is English, not the Polish request language' );
frame_assert( 'pl_PL' === $GLOBALS['frame_locale'] && [] === $GLOBALS['frame_stack'] && null === IARF_Mail_Locale::active_locale(), 'the request locale and stack are restored after a refused switch' );
$GLOBALS['frame_refuse_en'] = false;
$GLOBALS['frame_locale'] = 'en_US';

echo "Mail frame test passed.\n";
