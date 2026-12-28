<?php
/**
 * The reply links of a group meeting mail, built by the real mail module and the real reminder.
 *
 * A person who may answer gets three links under the button, in the reader's language, in the HTML and in the text
 * part. A person who may not answer gets nothing at all: the HTML and the text part are the same as a mail without the
 * row. The invitation and the mail about a new meeting get their row from their own handlers, which the mention and
 * activity tests cover with the same rule.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

function attendance_mail_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Attendance mail test failed: {$message}\n" );
		exit( 1 );
	}
}

// WordPress and the Network, as far as the mail code and the reminder reach them.
class WP_Error {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function do_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function get_locale() { return 'en_US'; }
function get_available_languages() { return [ 'en_US', 'pl_PL' ]; }
function switch_to_locale( $locale ) { return true; }
function restore_previous_locale() { return true; }
function get_user_meta( $user_id, $key, $single = false ) { return 'locale' === $key ? ( $GLOBALS['user_locale'][ (int) $user_id ] ?? '' ) : ''; }
/** The Polish words carry a marker, so a test can tell which language a line was written in. */
function __( $text, $domain = '' ) {
	return ( 'pl_PL' === IARF_Mail_Locale::active_locale() ? '[pl]' : '' ) . $text;
}
function _x( $text, $context = '', $domain = '' ) { return __( $text, $domain ); }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return (string) $value; }
function wp_kses_post( $value ) { return (string) $value; }
function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, (array) $args ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function add_query_arg( $key, $value, $url ) {
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
}
function get_option( $key, $default = false ) { return [ 'date_format' => 'j M Y', 'time_format' => 'H:i' ][ $key ] ?? $default; }
function get_bloginfo( string $field = '' ): string { return 'language' === $field ? 'en' : 'IARF'; }
function get_theme_mod( string $key ) { return 0; }
function get_userdata( $id ) {
	return (object) [ 'ID' => (int) $id, 'display_name' => 'Member ' . (int) $id, 'user_email' => 'member' . (int) $id . '@example.test', 'user_nicename' => 'member-' . (int) $id ];
}
function is_email( $email ) { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function groups_get_group( $args ) { return (object) [ 'id' => 10, 'slug' => 'council', 'name' => 'Council' ]; }
function current_time( $type, $gmt = false ) { return '2027-01-01 12:00:00'; }
function get_site_icon_url( $size ) { return 'https://example.test/icon.png'; }
function iarf_send_web_push( $id, $payload ) { return true; }
function bp_notifications_add_notification( $payload ) { return 1; }
function wp_date( $format, $time = null, $timezone = null ) {
	return ( new DateTimeImmutable( '@' . ( $time ?? time() ) ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( $format );
}
function iarf_canonical_iana_timezone( $zone ) { return in_array( $zone, [ 'UTC', 'Europe/Warsaw', 'America/New_York' ], true ) ? $zone : ''; }
function iarf_member_message_timezone( int $user_id ): array { return [ 'zone' => 'UTC', 'source' => 'utc' ]; }

final class IARF_Email_Delivery_Service {
	/** @var list<object> */
	public static array $sent = [];

	public static function dispatch( $email ): bool {
		self::$sent[] = $email;
		return true;
	}
}
final class IARF_Meeting_Artifact_Read_Store {
	public function rows( $meeting_id, $group_id ) { return []; }
}
final class IARF_Meetings_Service {
	public function get_artifact_payload( $artifact ) { return []; }
}

$GLOBALS['user_locale'] = [];

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/calendar-time.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/meeting-reminders.php';

$meeting_url = 'https://example.test/network/groups/council/meetings/7';

// Without the replies service no mail carries the row, whoever is asked.
attendance_mail_assert( '' === iarf_email_meeting_reply_row( 7, 4, $meeting_url ), 'without the replies service the row is empty' );

require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
IARF_Attendance_Replies::$may_answer = [];

// The row: the question, then three links to the meeting's page with the answer, in one table row.
$row = iarf_build_html_email_reply_row( $meeting_url );
attendance_mail_assert( str_contains( $row, 'Are you coming?' ), 'the row asks the question' );
foreach ( [ 'yes' => 'Coming', 'maybe' => 'Maybe', 'no' => 'Can&#039;t come' ] as $answer => $label ) {
	attendance_mail_assert( str_contains( $row, "href='{$meeting_url}?reply={$answer}'" ), "the {$answer} link carries reply={$answer} on the meeting's address" );
	attendance_mail_assert( str_contains( $row, ">{$label}</a>" ), "the {$answer} link reads {$label}" );
}
attendance_mail_assert( 1 === substr_count( $row, '<table' ) && 1 === substr_count( $row, '<tr' ) && 3 === substr_count( $row, '<td' ), 'the answers are the three cells of one table row' );
attendance_mail_assert( ! str_contains( $row, 'flex' ) && str_contains( $row, "border: 1px solid #E5E7EB" ) && str_contains( $row, 'padding: 10px 14px' ), 'the answers look like quiet buttons with inline styles, without flex' );

// Who gets the row: only a person who may answer a meeting that has a date.
IARF_Attendance_Replies::$may_answer = [ 'meeting:7:4' => true ];
attendance_mail_assert( str_contains( iarf_email_meeting_reply_row( 7, 4, $meeting_url ), 'reply=yes' ), 'a person who may answer gets the row' );
attendance_mail_assert( '' === iarf_email_meeting_reply_row( 7, 5, $meeting_url ), 'a person who may not answer gets no row' );
attendance_mail_assert( '' === iarf_email_meeting_reply_row( 0, 4, $meeting_url ), 'no meeting, no row' );
attendance_mail_assert( '' === iarf_email_meeting_reply_row( 7, 4, '' ), 'no address, no row' );

// The words are written in the mail's locale: inside the switch the Polish reader gets Polish, outside it English.
$GLOBALS['user_locale'] = [ 4 => 'pl_PL', 5 => 'en_US' ];
$polish_row = IARF_Mail_Locale::in_locale( 4, static fn(): string => iarf_email_meeting_reply_row( 7, 4, $meeting_url ) );
attendance_mail_assert( str_contains( $polish_row, '[pl]Are you coming?' ) && str_contains( $polish_row, '>[pl]Coming</a>' ) && str_contains( $polish_row, '>[pl]Maybe</a>' ) && str_contains( $polish_row, '>[pl]Can&#039;t come</a>' ), 'the row for a Polish reader is in Polish' );
attendance_mail_assert( ! str_contains( iarf_build_html_email_reply_row( $meeting_url ), '[pl]' ), 'outside the switch the words are English' );

// A mail with the row: after the button, in both placements, and the text part carries the question and the addresses.
function attendance_mail_send( array $overrides ): IARF_Outbound_Email {
	IARF_Email_Delivery_Service::$sent = [];
	iarf_send_notification_email( array_merge( [
		'stream' => 'activity', 'to' => 'member4@example.test', 'subject' => 'Meeting', 'display_title' => 'Meeting',
		'author_name' => '', 'content' => '<p>Body text</p>', 'link' => 'https://example.test/network/groups/council/meetings/7',
		'button_text' => 'View meeting', 'target_user' => get_userdata( 4 ), 'show_author_header' => false, 'cta_placement' => 'bottom',
	], $overrides ) );
	return IARF_Email_Delivery_Service::$sent[0];
}

$bottom = attendance_mail_send( [ 'reply_html' => $row ] )->html();
$cta_at = strpos( $bottom, "class='iarf-email-cta-row'" );
$reply_at = strpos( $bottom, "class='iarf-email-reply'" );
attendance_mail_assert( false !== $cta_at && false !== $reply_at && $cta_at < $reply_at, 'the row sits under the button (bottom placement)' );
attendance_mail_assert( strpos( $bottom, 'Body text' ) < $cta_at, 'the row comes after the body' );
$title_placed = attendance_mail_send( [ 'reply_html' => $row, 'cta_placement' => 'after_title' ] )->html();
attendance_mail_assert( strpos( $title_placed, "class='iarf-email-cta-row'" ) < strpos( $title_placed, "class='iarf-email-reply'" ), 'the row sits under the button (after the title)' );

$plain = attendance_mail_send( [ 'reply_html' => $row ] )->plain_text();
attendance_mail_assert( str_contains( $plain, 'Are you coming?' ), 'the text part asks the question' );
attendance_mail_assert( str_contains( $plain, "Coming ({$meeting_url}?reply=yes)" ) && str_contains( $plain, "Maybe ({$meeting_url}?reply=maybe)" ) && str_contains( $plain, "Can't come ({$meeting_url}?reply=no)" ), 'the text part gives the three addresses' );

// No trace: a mail without the row, or with an empty one, is the same mail in both parts.
$without_html = attendance_mail_send( [] )->html();
$without_plain = attendance_mail_send( [] )->plain_text();
attendance_mail_assert( $without_html === attendance_mail_send( [ 'reply_html' => '' ] )->html(), 'an empty row leaves the HTML exactly as it was' );
attendance_mail_assert( ! str_contains( $without_html, 'reply=' ) && ! str_contains( $without_html, 'Are you coming?' ), 'no trace of the links in the HTML of a mail without the row' );
attendance_mail_assert( ! str_contains( $without_plain, 'reply=' ) && ! str_contains( $without_plain, 'Are you coming?' ), 'no trace of the links in the text part of a mail without the row' );

// The group meeting reminder: the row under "View meeting", for someone who may answer, in their language.
$meeting = (object) [
	'id' => 7, 'group_id' => 10, 'title' => 'Council', 'description' => '', 'start_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ),
	'timezone' => 'Europe/Warsaw', 'zoom_join_url' => '', 'zoom_passcode' => '',
];
$occurrence = (object) [ 'id' => 90 ];
$reminder_url = iarf_meeting_reminder_url( $meeting );
attendance_mail_assert( '' !== $reminder_url, 'the reminder has an address' );

IARF_Email_Delivery_Service::$sent = [];
attendance_mail_assert( iarf_send_meeting_reminder_channel( 'email', 4, $meeting, $occurrence ), 'the reminder goes out to someone who may answer' );
$reminder = IARF_Email_Delivery_Service::$sent[0];
$reminder_html = $reminder->html();
$reminder_plain = $reminder->plain_text();
$view_at = strpos( $reminder_html, "class='iarf-email-cta-row'" );
$reminder_reply_at = strpos( $reminder_html, "class='iarf-email-reply'" );
attendance_mail_assert( false !== $view_at && false !== $reminder_reply_at && $view_at < $reminder_reply_at, 'the reminder puts the row under "View meeting"' );
attendance_mail_assert( $reminder_reply_at < strpos( $reminder_html, 'You received this reminder' ), 'the reminder keeps its notice after the row' );
attendance_mail_assert( str_contains( $reminder_html, '[pl]Are you coming?' ) && str_contains( $reminder_html, '>[pl]Coming</a>' ), 'the reminder row is in the Polish reader\'s language' );
attendance_mail_assert( str_contains( $reminder_plain, "[pl]Are you coming?\n[pl]Coming ({$reminder_url}?reply=yes) [pl]Maybe ({$reminder_url}?reply=maybe) [pl]Can't come ({$reminder_url}?reply=no)" ), 'the reminder text part gives the question and the three addresses, in Polish' );
attendance_mail_assert( 1 === preg_match( "/^\S.*,\n\S.*Council/", $reminder_plain ), 'the greeting has a line of its own in the text part' );
attendance_mail_assert( 1 === preg_match( '/View meeting \(' . preg_quote( $reminder_url, '/' ) . '\)/', $reminder_plain ), 'the address of the meeting stands beside its button' );
attendance_mail_assert( 1 === preg_match( "/\n\n\S*You received this reminder[^\n]*$/", $reminder_plain ), 'the notice closes the text part' );

IARF_Email_Delivery_Service::$sent = [];
attendance_mail_assert( iarf_send_meeting_reminder_channel( 'email', 5, $meeting, $occurrence ), 'the reminder goes out to someone who may not answer' );
$silent = IARF_Email_Delivery_Service::$sent[0];
attendance_mail_assert( ! str_contains( $silent->html(), 'reply=' ) && ! str_contains( $silent->html(), 'Are you coming?' ), 'a reminder to someone who may not answer has no trace of the links in the HTML' );
attendance_mail_assert( ! str_contains( $silent->plain_text(), 'reply=' ) && ! str_contains( $silent->plain_text(), 'Are you coming?' ), 'a reminder to someone who may not answer has no trace of the links in the text part' );
attendance_mail_assert( str_contains( $silent->plain_text(), $reminder_url ) && str_contains( $silent->plain_text(), 'You received this reminder' ), 'the reminder without the row keeps its address and notice' );

echo "Attendance mail test passed.\n";
