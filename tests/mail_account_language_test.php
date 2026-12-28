<?php
/**
 * Account mail in the member's language (TR-52b1).
 *
 * Registration received and the approval welcome are written inside
 * their send, under the recipient's stored account locale; the
 * office's new-registration notice stays English even when the office
 * account has another locale; a retry after a failed delivery writes
 * in the same language again.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

$GLOBALS['account_meta'] = [];
$GLOBALS['account_users'] = [];
$GLOBALS['account_available'] = [ 'pl_PL', 'de_DE', 'de_DE_formal', 'nl_NL', 'hu_HU', 'ja', 'hi_IN' ];
$GLOBALS['account_locale'] = 'en_US';
$GLOBALS['account_locale_stack'] = [];
$GLOBALS['account_sent'] = [];
$GLOBALS['account_rows'] = [];
$GLOBALS['account_scheduled'] = [];
$GLOBALS['account_transport_fail'] = false;

final class AccountMailDatabase {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public function prepare( $sql, ...$args ) {
		$out = (string) $sql;
		foreach ( $args as $arg ) {
			$out = preg_replace( '/%[isd]/', is_int( $arg ) ? (string) $arg : "'" . $arg . "'", $out, 1 ) ?? $out;
		}
		return $out;
	}
	public function get_row( $query ) {
		$this->last_error = '';
		if ( ! preg_match( "/WHERE source_type = '([^']+)' AND source_id = (\\d+) AND recipient_id = (\\d+) AND channel = '([^']+)'/s", (string) $query, $matches ) ) {
			return null;
		}
		$key = implode( ':', [ $matches[1], (int) $matches[2], (int) $matches[3], $matches[4] ] );
		return isset( $GLOBALS['account_rows'][ $key ] ) ? (object) $GLOBALS['account_rows'][ $key ] : null;
	}
}
$GLOBALS['wpdb'] = new AccountMailDatabase();

function add_filter( ...$args ) {}
function add_action( ...$args ) { $GLOBALS['account_actions'][] = $args; }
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
	if ( 'language' === $field ) return str_replace( '_', '-', $GLOBALS['account_locale'] );
	return '';
}
function get_option( $key, $default = false ) { return 'admin_email' === $key ? 'office@example.test' : $default; }
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ); }
function get_theme_mod( $key ) { return 0; }
function wp_get_attachment_image_src( ...$args ) { return false; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$date = new DateTimeImmutable( '@' . (int) ( $timestamp ?? time() ) );
	if ( $timezone instanceof DateTimeZone ) $date = $date->setTimezone( $timezone );
	return $date->format( (string) $format );
}
function get_user_meta( $user_id, $key, $single = false ) {
	return $GLOBALS['account_meta'][ (int) $user_id ][ $key ] ?? '';
}
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['account_meta'][ (int) $user_id ][ $key ] = $value;
	return true;
}
function get_userdata( $user_id ) { return $GLOBALS['account_users'][ (int) $user_id ] ?? false; }
function get_user_by( $field, $value ) {
	if ( 'email' !== $field ) return false;
	foreach ( $GLOBALS['account_users'] as $user ) {
		if ( (string) $user->user_email === (string) $value ) return $user;
	}
	return false;
}
function get_available_languages() { return $GLOBALS['account_available']; }
function get_locale() { return $GLOBALS['account_locale']; }
function is_locale_switched() { return [] !== $GLOBALS['account_locale_stack']; }
function switch_to_locale( $locale ) {
	$GLOBALS['account_locale_stack'][] = $GLOBALS['account_locale'];
	$GLOBALS['account_locale'] = (string) $locale;
	return true;
}
function restore_previous_locale() {
	$previous = array_pop( $GLOBALS['account_locale_stack'] );
	if ( is_string( $previous ) ) $GLOBALS['account_locale'] = $previous;
}
function __( $text, $domain = '' ) {
	$prefixes = [ 'pl_PL' => '[pl]', 'de_DE_formal' => '[de]', 'en_US' => '' ];
	$effective = class_exists( 'IARF_Mail_Locale', false ) ? ( IARF_Mail_Locale::active_locale() ?? $GLOBALS['account_locale'] ) : $GLOBALS['account_locale'];
	return ( $prefixes[ $effective ] ?? '' ) . $text;
}
function _n( $single, $plural, $count, $domain = '' ) { return __( 1 === (int) $count ? $single : $plural, $domain ); }
function bp_get_user_meta( ...$args ) { return ''; }
function bp_activity_get_meta( ...$args ) { return ''; }
function bp_activity_get( ...$args ) { return [ 'activities' => [] ]; }
function get_avatar_url( ...$args ) { return ''; }
function wp_kses_post( $value ) { return (string) $value; }
function wpautop( $value ) { return '<p>' . $value . '</p>'; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function iarf_network_guide_page_url() { return 'https://example.test/guide'; }
function iarf_user_approval_status( $user_id ) { return (string) get_user_meta( $user_id, 'iarf_approval_status', true ); }
function iarf_notification_delivery_table() { return 'wp_iarf_notification_delivery'; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['account_scheduled'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$key = implode( ':', [ $source, (int) $id, (int) $user, $channel ] );
	if ( isset( $GLOBALS['account_rows'][ $key ] ) && 'sent' === $GLOBALS['account_rows'][ $key ]['status'] ) return true;
	$result = $callback();
	$attempts = ( $GLOBALS['account_rows'][ $key ]['attempts'] ?? 0 ) + 1;
	$GLOBALS['account_rows'][ $key ] = [ 'status' => true === $result ? 'sent' : 'failed', 'attempts' => $attempts ];
	return true === $result;
}

final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['account_sent'][] = [
			'email' => $email,
			'locale' => $GLOBALS['account_locale'],
			'active' => IARF_Mail_Locale::active_locale(),
		];
		return ! $GLOBALS['account_transport_fail'];
	}
}

function account_mail_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail account language test failed: {$message}\n" );
		exit( 1 );
	}
}
function account_mail_restored( string $when ): void {
	account_mail_assert(
		'en_US' === $GLOBALS['account_locale'] && [] === $GLOBALS['account_locale_stack'] && null === IARF_Mail_Locale::active_locale(),
		"the locale is restored {$when}"
	);
}
function account_mail_user( int $id, string $status, string $locale ): object {
	$user = (object) [
		'ID' => $id,
		'display_name' => 'Member ' . $id,
		'user_login' => 'member-' . $id,
		'user_email' => 'member' . $id . '@example.test',
		'user_nicename' => 'member-' . $id,
	];
	$GLOBALS['account_users'][ $id ] = $user;
	$GLOBALS['account_meta'][ $id ] = [
		'locale' => $locale,
		'iarf_approval_status' => $status,
		'iarf_registration_incomplete' => '0',
	];
	return $user;
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) { return $value; }
}
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/site-values.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/appearance-v1/locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-new-member-groups.php';

// Registration received, in the language stored at sign-up.
account_mail_user( 7, 'pending', 'pl_PL' );
account_mail_assert( true === iarf_send_pending_email( 7 ), 'the Polish pending mail is sent' );
account_mail_assert( 1 === count( $GLOBALS['account_sent'] ), 'one pending mail was dispatched' );
$pending = $GLOBALS['account_sent'][0];
account_mail_assert( 'pl_PL' === $pending['active'] && 'pl_PL' === $pending['locale'], 'the pending mail is built under pl_PL' );
account_mail_assert( str_contains( $pending['email']->subject(), '[pl]Registration Received' ), 'the pending subject is written in Polish, got ' . $pending['email']->subject() );
account_mail_assert( str_contains( $pending['email']->html(), '[pl]Thank you for registering with' ), 'the pending body is written in Polish' );
account_mail_assert( str_contains( $pending['email']->html(), '[pl]Status: Pending Review' ), 'the pending status line is written in Polish' );
account_mail_assert( str_contains( $pending['email']->html(), '[pl]While you wait, the' ), 'the pending guide sentence is written in Polish' );
account_mail_assert( str_contains( $pending['email']->html(), "<html lang='pl-PL'>" ), 'the pending mail carries lang pl-PL' );
account_mail_restored( 'after the pending mail' );

// No stored language: English, exactly as before.
account_mail_user( 8, 'pending', '' );
$GLOBALS['account_sent'] = [];
account_mail_assert( true === iarf_send_pending_email( 8 ), 'the English pending mail is sent' );
$english_pending = $GLOBALS['account_sent'][0];
account_mail_assert( 'en_US' === $english_pending['active'], 'a member with no stored language gets the English switch' );
account_mail_assert( 'Registration Received' === $english_pending['email']->subject(), 'the English pending subject is unchanged' );
account_mail_assert( ! str_contains( $english_pending['email']->html(), '[pl]' ), 'no Polish bleeds into the English pending mail' );
account_mail_restored( 'after the English pending mail' );

// The office notice stays English even when the office account has a
// Polish locale: staff are reached as staff.
account_mail_user( 99, 'approved', 'pl_PL' );
$GLOBALS['account_users'][99]->user_email = 'office@example.test';
$GLOBALS['account_sent'] = [];
account_mail_assert( true === iarf_send_registration_admin_email( 7 ), 'the office notice is sent' );
$office = $GLOBALS['account_sent'][0];
account_mail_assert( 'office@example.test' === $office['email']->to(), 'the office notice goes to the office address' );
account_mail_assert( 'en_US' === $office['active'], 'the office notice is built under English, not the office locale' );
account_mail_assert( 'New Network registration awaiting approval' === $office['email']->subject(), 'the office subject stays English' );
account_mail_assert( str_contains( $office['email']->html(), 'A new Network account has been created and is awaiting approval.' ), 'the office body stays English' );
account_mail_assert( ! str_contains( $office['email']->html(), '[pl]' ), 'no Polish in the office notice' );
account_mail_restored( 'after the office notice' );

// The approval welcome follows the stored locale.
$GLOBALS['account_meta'][7]['iarf_approval_status'] = 'approved';
$GLOBALS['account_sent'] = [];
account_mail_assert( true === iarf_send_approval_welcome_email( 7 ), 'the Polish welcome is sent' );
$welcome = $GLOBALS['account_sent'][0];
account_mail_assert( 'pl_PL' === $welcome['active'], 'the welcome is built under pl_PL' );
account_mail_assert( str_contains( $welcome['email']->subject(), '[pl]Welcome to' ), 'the welcome subject is written in Polish, got ' . $welcome['email']->subject() );
account_mail_assert( str_contains( $welcome['email']->html(), '[pl]We are pleased to inform you that your account has been' ), 'the welcome body is written in Polish' );
account_mail_assert( str_contains( $welcome['email']->html(), '[pl]Enter Network' ), 'the welcome button is written in Polish' );
account_mail_restored( 'after the welcome' );

// The welcome names the groups the member was joined to at approval, each with its link, and names none when there are none.
$GLOBALS['account_group_objects'] = [
	19 => (object) [ 'id' => 19, 'name' => 'Test', 'slug' => 'test', 'status' => 'public' ],
	4  => (object) [ 'id' => 4, 'name' => 'Tom &amp; <Jerry>', 'slug' => 'tom-jerry', 'status' => 'private' ],
	5  => (object) [ 'id' => 5, 'name' => 'Third', 'slug' => 'third', 'status' => 'public' ],
];
// One account per case: the approval mail is sent once per account, and a repeat is recorded in the ledger.
$joined_paragraph = static function ( int $user_id, array $groups ): string {
	account_mail_user( $user_id, 'approved', 'en_US' );
	$GLOBALS['account_meta'][ $user_id ]['iarf_first_steps'] = [ 'groups' => $groups, 'done' => [] ];
	$GLOBALS['account_group_members'][ $user_id ] = array_fill_keys( $groups, true );
	$GLOBALS['account_sent'] = [];
	account_mail_assert( true === iarf_send_approval_welcome_email( $user_id ), 'the welcome is sent with the groups joined at approval' );
	return $GLOBALS['account_sent'][0]['email']->html();
};
account_mail_assert( ! str_contains( $joined_paragraph( 31, [] ), 'already a member of' ), 'with no group joined at approval the welcome names none' );
account_mail_assert( str_contains( $joined_paragraph( 32, [ 19 ] ), 'already a member of <a href="https://example.test/network/groups/test">Test</a>.' ),
	'one group is named in one paragraph, with its link' );
$three = $joined_paragraph( 33, [ 19, 4, 5 ] );
account_mail_assert( str_contains( $three, '<a href="https://example.test/network/groups/tom-jerry">Tom &amp; &lt;Jerry&gt;</a>' ),
	'a group name with & and < is escaped, and its link is absolute' );
account_mail_assert( str_contains( $three, '<a href="https://example.test/network/groups/test">Test</a>, <a href="https://example.test/network/groups/tom-jerry">' )
	&& str_contains( $three, 'and <a href="https://example.test/network/groups/third">Third</a>.' ),
	'three groups are named as one list, the last joined with "and"' );
unset( $GLOBALS['account_group_members'], $GLOBALS['account_group_objects'] );
account_mail_restored( 'after the groups paragraph' );

// A retry after a failed delivery writes in the same language.
account_mail_user( 9, 'pending', 'pl_PL' );
$GLOBALS['account_transport_fail'] = true;
$GLOBALS['account_sent'] = [];
account_mail_assert( false === iarf_send_pending_email( 9 ), 'a failed transport reports failure' );
account_mail_restored( 'after the failed send' );
$GLOBALS['account_transport_fail'] = false;
$GLOBALS['account_sent'] = [];
account_mail_assert( true === iarf_retry_account_email( 'account_registration', 9 ), 'the retry sends' );
account_mail_assert( 1 === count( $GLOBALS['account_sent'] ), 'the retry dispatched once' );
account_mail_assert( 'pl_PL' === $GLOBALS['account_sent'][0]['active'] && str_contains( $GLOBALS['account_sent'][0]['email']->subject(), '[pl]Registration Received' ), 'the retry writes the same Polish mail' );
account_mail_restored( 'after the retry' );

// "You were added to a group" is written in the added member's language.
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function groups_is_user_member( $user_id, $group_id ) { return isset( $GLOBALS['account_group_members'][ (int) $user_id ][ (int) $group_id ] ); }
function groups_join_group( $group_id, $user_id ) { return true; }
function groups_get_group( $args ) {
	if ( is_int( $args ) ) {
		return $GLOBALS['account_group_objects'][ $args ] ?? (object) [ 'id' => 0, 'name' => '', 'slug' => '' ];
	}
	return (object) [ 'id' => (int) ( $args['group_id'] ?? 3 ), 'name' => 'Walking Group' ];
}
function wp_specialchars_decode( $text, $flags = ENT_QUOTES ) { return htmlspecialchars_decode( (string) $text, $flags ); }

/** The list form only: %l joins the items with commas and "and", as WordPress does for English. */
function wp_sprintf( $pattern, ...$args ) {
	$items = array_values( (array) ( $args[0] ?? [] ) );
	if ( '%l' !== $pattern || [] === $items ) return '';
	return 1 === count( $items ) ? $items[0] : implode( ', ', array_slice( $items, 0, -1 ) ) . ' and ' . end( $items );
}
function bp_is_active( $component ) { return 'notifications' === $component; }
function bp_notifications_add_notification( $args ) { $GLOBALS['account_bp_notifications'][] = $args; return true; }
function bp_core_current_time() { return '2026-12-15 00:00:00'; }
function bp_get_group_url( $group ) { return 'https://example.test/groups/walking/'; }
function bp_core_get_user_displayname( $id ) { return 'Sam Inviter'; }
function iarf_notification_channel_is_enabled( ...$args ) { return true; }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$GLOBALS['account_sent'] = [];
$added = ( new IARF_Group_Service() )->add_member_direct( 3, 7, 55 );
account_mail_assert( is_array( $added ) && true === ( $added['success'] ?? null ), 'adding the member still reports success' );
account_mail_assert( 1 === count( $GLOBALS['account_sent'] ), 'the added-to-group mail was dispatched' );
$group_mail = $GLOBALS['account_sent'][0];
account_mail_assert( 'pl_PL' === $group_mail['active'], 'the added-to-group mail is built under pl_PL' );
account_mail_assert( str_contains( $group_mail['email']->subject(), '[pl]You have been added to the group "Walking Group"' ), 'the added-to-group subject is written in Polish, got ' . $group_mail['email']->subject() );
account_mail_assert( str_contains( $group_mail['email']->html(), '[pl]Hi Member 7,' ), 'the added-to-group greeting is written in Polish' );
account_mail_assert( str_contains( $group_mail['email']->html(), '[pl]<strong>Sam Inviter</strong> has added you to the group <strong>Walking Group</strong>.' ), 'the added-to-group sentence is written in Polish' );
account_mail_assert( str_contains( $group_mail['email']->html(), '[pl]View Group' ), 'the added-to-group button is written in Polish' );
account_mail_restored( 'after the added-to-group mail' );

echo "Mail account language test passed.\n";
