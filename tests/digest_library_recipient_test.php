<?php
/**
 * The digest's Library section follows the recipient's access, not the job's.
 *
 * A digest chunk can run inside an administrator's request (Action Scheduler
 * starts its runner from admin requests), and the normal cron run has no user
 * at all. Either way a member's digest must list the Library items that member
 * may see: another member's private item never appears, a members-only item
 * appears for every approved member, and the job's own user is restored
 * afterwards, including when the digest throws.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

const DIGEST_RUN_TS = 1757000000;
const DIGEST_ITEM_DATE = DIGEST_RUN_TS - 3600;

$GLOBALS['test_current_user'] = 0;
$GLOBALS['digest_locale'] = 'en_US';
$GLOBALS['digest_locale_stack'] = [];
$GLOBALS['digest_emails'] = [];
$GLOBALS['digest_deliveries'] = [];
$GLOBALS['digest_options'] = [ 'iarf_digest_active_run_daily' => [ 'run_timestamp' => DIGEST_RUN_TS, 'started_at' => DIGEST_RUN_TS ] ];
$GLOBALS['digest_meta'] = [];
$GLOBALS['digest_scheduled'] = [];
$GLOBALS['library_viewers'] = [];
$GLOBALS['library_throws'] = false;
$GLOBALS['library_items'] = [
	[
		'title' => 'Public item',
		'visibility' => 'public',
		'access' => 'default',
		'author_id' => 5,
	],
	[
		'title' => 'Members item',
		'visibility' => 'public',
		'access' => 'members',
		'author_id' => 5,
	],
	[
		'title' => 'Member 5 private notes',
		'visibility' => 'private',
		'access' => 'default',
		'author_id' => 5,
	],
];

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class DigestRecipientWpdb {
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
	public function get_col( $sql ) { return []; }
	public function get_results( $sql ) { return []; }
	public function get_var( $sql ) { return null; }
	public function get_row( $sql ) { return null; }
}
$GLOBALS['wpdb'] = new DigestRecipientWpdb();

final class WP_REST_Request {
	private array $params = [];
	public function __construct( private string $method = '', private string $route = '' ) {}
	public function set_param( $key, $value ): void { $this->params[ $key ] = $value; }
	public function get_param( $key ) { return $this->params[ $key ] ?? null; }
}
final class Library_Digest_Response {
	public function __construct( private array $data ) {}
	public function get_data(): array { return $this->data; }
}
// Stands in for the Library's digest controller. Its visibility rules follow the
// policy this test is about: an administrator sees everything, an approved member
// sees members-only items, and a private item is seen by its author only.
final class Free_Library_REST_Digest_Controller {
	public function get_digest_items( $request ) {
		$viewer = (int) get_current_user_id();
		$GLOBALS['library_viewers'][] = $viewer;
		if ( $GLOBALS['library_throws'] ) throw new RuntimeException( 'Library read failed.' );
		if ( (int) $request->get_param( 'page' ) > 1 ) return new Library_Digest_Response( [] );

		$visible = [];
		foreach ( $GLOBALS['library_items'] as $item ) {
			if ( 1 !== $viewer ) {
				if ( 'private' === $item['visibility'] && $viewer !== $item['author_id'] ) continue;
				if ( 'members' === $item['access'] && $viewer <= 0 ) continue;
			}
			$visible[] = [
				'title' => $item['title'],
				'permalink' => 'https://example.test/library/' . sanitize_key( $item['title'] ),
				'type' => 'Book',
				'author_text' => '',
				'description' => $item['title'] . ' description.',
				'thumbnail_url' => '',
				'is_recommendation' => false,
				'date_created' => gmdate( 'Y-m-d H:i:s', DIGEST_ITEM_DATE ),
			];
		}
		return new Library_Digest_Response( $visible );
	}
}

final class IARF_Outbound_Email {
	public function __construct( public array $args ) {}
}
final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['digest_emails'][] = [ 'args' => $email->args ];
		return true;
	}
}

function get_current_user_id() { return (int) $GLOBALS['test_current_user']; }
function wp_set_current_user( $id ) { $GLOBALS['test_current_user'] = (int) $id; return (object) [ 'ID' => (int) $id ]; }
function add_action( ...$args ) {}
function do_action( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function _n( $single, $plural, $count, $domain = '' ) { return 1 === (int) $count ? $single : $plural; }
function _x( $text, $context, $domain = '' ) { unset( $context ); return $text; }
function get_locale() { return $GLOBALS['digest_locale']; }
function switch_to_locale( $locale ) { $GLOBALS['digest_locale_stack'][] = $GLOBALS['digest_locale']; $GLOBALS['digest_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $p = array_pop( $GLOBALS['digest_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['digest_locale'] = $p; }
function get_user_meta( $id, $key, $single = false ) { return $GLOBALS['digest_meta'][ (int) $id ][ $key ] ?? ''; }
function update_user_meta( $id, $key, $value, $previous = null ) {
	$id = (int) $id;
	$current = $GLOBALS['digest_meta'][ $id ][ $key ] ?? '';
	if ( 4 === func_num_args() && $current !== $previous ) return false;
	$GLOBALS['digest_meta'][ $id ][ $key ] = $value;
	return true;
}
function add_user_meta( $id, $key, $value, $unique = false ) { $GLOBALS['digest_meta'][ (int) $id ][ $key ] = $value; return true; }
function get_userdata( $id ) {
	return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test', 'display_name' => 'Member ' . (int) $id, 'user_login' => 'member' . (int) $id, 'user_registered' => '2020-01-01 00:00:00' ];
}
function is_email( $value ) { return false !== filter_var( (string) $value, FILTER_VALIDATE_EMAIL ); }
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
function wp_timezone_string() { return 'Europe/Warsaw'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_permalink( $id = 0 ) { return 'https://example.test/library/' . (int) $id; }
function add_query_arg( $key, $value, $url = '' ) { return $url . '?' . $key . '=' . $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, is_array( $args ) ? $args : [] ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function wp_unslash( $value ) { return $value; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_trim_words( $text, $limit, $more = '...' ) {
	$words = preg_split( '/\s+/', trim( strip_tags( (string) $text ) ), -1, PREG_SPLIT_NO_EMPTY );
	return implode( ' ', array_slice( $words, 0, (int) $limit ) ) . ( count( $words ) > $limit ? $more : '' );
}
function get_bloginfo( $field = '' ) { return 'IARF Network'; }
function absint( $value ) { return abs( (int) $value ); }
function get_posts( $args = [] ) { return []; }
function get_theme_mod( $key ) { return 0; }
function wp_get_attachment_image_src( ...$args ) { return false; }
function get_avatar_url( $id ) { return '/avatars/' . (int) $id; }
function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
function bp_activity_get( $args ) { return [ 'activities' => [], 'total' => 0 ]; }
function iarf_user_is_approved( $id ) { return (int) $id > 0; }
function iarf_notification_get_preferences( $id, $migrate = true ) {
	unset( $migrate, $id );
	return [
		'network_digest_frequency' => 'daily',
		'messages' => [ 'email_frequency' => 'none' ],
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
		fwrite( STDERR, "Digest Library recipient test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

// 1. An administrator runs the job, as Action Scheduler can do from wp-admin.
wp_set_current_user( 1 );
$payload = iarf_build_digest_payload( 7, 'daily', DIGEST_RUN_TS );
digest_assert( ! is_wp_error( $payload ), 'the payload for an approved member builds: ' . ( is_wp_error( $payload ) ? $payload->get_error_code() . ' ' . $payload->get_error_message() : '' ) );
$library = $payload['sections']['New Library Items'] ?? '';
digest_assert( str_contains( $library, 'Public item' ), 'a public Library item is in the digest' );
digest_assert( str_contains( $library, 'Members item' ), 'a members-only item is in the digest of an approved member' );
digest_assert( ! str_contains( $library, 'Member 5 private notes' ), 'another member\'s private item is not in the digest' );
digest_assert( [ 7 ] === array_values( array_unique( $GLOBALS['library_viewers'] ) ), 'the Library read is made as the recipient, got ' . json_encode( $GLOBALS['library_viewers'] ) );
digest_assert( 1 === get_current_user_id(), 'the administrator is the current user again after the payload' );

// 2. The normal cron run has no user; members-only items must still reach members.
$GLOBALS['library_viewers'] = [];
wp_set_current_user( 0 );
$payload = iarf_build_digest_payload( 7, 'daily', DIGEST_RUN_TS );
$library = $payload['sections']['New Library Items'] ?? '';
digest_assert( str_contains( $library, 'Members item' ), 'a members-only item reaches the member from a cron run' );
digest_assert( ! str_contains( $library, 'Member 5 private notes' ), 'the private item stays out of a cron run digest' );
digest_assert( 0 === get_current_user_id(), 'the cron user is restored after the payload' );

// 3. The job's user is restored even when the digest throws.
wp_set_current_user( 1 );
$GLOBALS['library_throws'] = true;
$thrown = false;
try {
	iarf_build_digest_payload( 7, 'daily', DIGEST_RUN_TS );
} catch ( RuntimeException $error ) {
	$thrown = 'Library read failed.' === $error->getMessage();
}
$GLOBALS['library_throws'] = false;
digest_assert( $thrown, 'the failure from the Library read reaches the caller' );
digest_assert( 1 === get_current_user_id(), 'the administrator is restored after the digest throws' );

// 4. The mail that is sent carries the same recipient-scoped Library section.
wp_set_current_user( 1 );
$sent = iarf_compile_and_send_digest( 7, 'daily', DIGEST_RUN_TS );
digest_assert( true === $sent, 'the digest for an approved member is sent' );
digest_assert( 1 === count( $GLOBALS['digest_emails'] ), 'one digest mail was dispatched, got ' . count( $GLOBALS['digest_emails'] ) );
$mail = $GLOBALS['digest_emails'][0]['args'];
digest_assert( 'member7@example.test' === $mail['to'], 'the digest goes to the recipient' );
digest_assert( str_contains( $mail['html'], 'Members item' ) && str_contains( $mail['html'], 'Public item' ), 'the mailed digest lists the Library items the recipient may see' );
digest_assert( ! str_contains( $mail['html'], 'Member 5 private notes' ), 'the mailed digest does not carry another member\'s private item' );
digest_assert( 1 === get_current_user_id(), 'the administrator is the current user again after the send' );

echo "Digest Library recipient test passed.\n";
