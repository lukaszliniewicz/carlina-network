<?php
/**
 * Where an email reply goes, said where the member looks.
 *
 * A reply to a group post's email is posted in the group, and a member may
 * take it for a private one. An activity email with a reply address
 * therefore opens with a notice, in the recipient's language, naming the
 * group and its member count and offering a private message to the author
 * instead, and its Reply-To carries the group as its name, which mail
 * programs show in the To field of the reply. Mail without an audience
 * (chat) has neither.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'IARF_EMAIL_REPLY_CURRENT_DOMAIN', 'example.org' );

$GLOBALS['audience_meta'] = [ 7 => 'pl_PL', 8 => 'en_US' ];
$GLOBALS['audience_locale'] = 'en_US';
$GLOBALS['audience_stack'] = [];
$GLOBALS['audience_sent'] = [];
$GLOBALS['audience_drop_link_tags'] = false;

function add_filter( ...$args ) {}
function add_action( ...$args ) {}
function do_action( ...$args ) {}
function apply_filters( $hook, $value, ...$args ) { return $value; }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, is_array( $args ) ? $args : [] ); }
function wp_strip_all_tags( $value, $remove_breaks = false ) { return strip_tags( (string) $value ); }
function strip_shortcodes( $value ) { return (string) $value; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) { return trim( (string) $value ); }
function home_url( $path = '' ) { return 'https://example.test' . (string) $path; }
function get_bloginfo( $field = '' ) { return 'name' === $field ? 'IARF Network' : ( 'language' === $field ? 'en-US' : '' ); }
function get_option( $key, $default = false ) { return 'admin_email' === $key ? 'hq@example.test' : $default; }
// As WordPress's is_email(): no 64-character limit on the local part, which
// reply+<64 hex> exceeds and PHP's FILTER_VALIDATE_EMAIL would refuse.
function is_email( $value ) {
	$value = (string) $value;
	return 1 === preg_match( '/\A[a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~.-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/i', $value ) ? $value : false;
}
function get_theme_mod( $key ) { return 0; }
function wp_get_attachment_image_src( ...$args ) { return false; }
function wp_date( $format, $timestamp = null, $timezone = null ) { return gmdate( (string) $format ); }
function get_user_meta( $user_id, $key, $single = false ) {
	return 'locale' === $key ? ( $GLOBALS['audience_meta'][ (int) $user_id ] ?? '' ) : '';
}
function get_available_languages() { return [ 'pl_PL', 'de_DE_formal' ]; }
function get_locale() { return $GLOBALS['audience_locale']; }
function is_locale_switched() { return [] !== $GLOBALS['audience_stack']; }
function switch_to_locale( $locale ) {
	$GLOBALS['audience_stack'][] = $GLOBALS['audience_locale'];
	$GLOBALS['audience_locale'] = (string) $locale;
	return true;
}
function restore_previous_locale() {
	$previous = array_pop( $GLOBALS['audience_stack'] );
	if ( is_string( $previous ) ) $GLOBALS['audience_locale'] = $previous;
}
function audience_prefix(): string {
	$effective = IARF_Mail_Locale::active_locale() ?? $GLOBALS['audience_locale'];
	return 'pl_PL' === $effective ? '[pl]' : '';
}
function __( $text, $domain = '' ) {
	$prefix = audience_prefix();
	if ( '' !== $prefix && $GLOBALS['audience_drop_link_tags'] ) $text = str_replace( [ '<link>', '</link>' ], '', (string) $text );
	return $prefix . $text;
}
function _n( $single, $plural, $number, $domain = '' ) {
	return audience_prefix() . ( 1 === (int) $number ? $single : $plural );
}
function wp_kses_post( $value ) { return (string) $value; }
function wpautop( $value ) { return '<p>' . $value . '</p>'; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }

// The group behind an activity, as the notification audience reads it.
$GLOBALS['audience_scope'] = [ 501 => 3, 502 => 0, 503 => 4 ];
$GLOBALS['audience_groups'] = [
	3 => (object) [ 'id' => 3, 'name' => 'Garden Committee', 'total_member_count' => 12 ],
	// As BuddyPress stores a name after kses.
	4 => (object) [ 'id' => 4, 'name' => 'Art &amp; Peace', 'total_member_count' => 5 ],
];
function iarf_notification_activity_scope( $activity ) {
	$id = is_object( $activity ) ? (int) $activity->id : (int) $activity;
	return [ 'root_id' => $id, 'group_id' => $GLOBALS['audience_scope'][ $id ] ?? 0, 'topic_title' => '' ];
}
function groups_get_group( $args ) { return $GLOBALS['audience_groups'][ (int) $args['group_id'] ] ?? null; }

final class IARF_Email_Delivery_Service {
	public static function dispatch( $email ): bool {
		$GLOBALS['audience_sent'][] = $email;
		return true;
	}
}

function audience_assert( bool $condition, string $message ): void {
	static $passes = 0;
	if ( ! $condition ) {
		fwrite( STDERR, "Reply audience test failed: {$message}\n" );
		exit( 1 );
	}
	$GLOBALS['audience_passes'] = ++$passes;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/appearance-v1/locale.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-reply-address.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

$token = str_repeat( 'c3', 32 );
$address = "reply+{$token}@example.org";

$send = static function( int $user_id, $audience, array $extra = [] ) use ( $address ) {
	$GLOBALS['audience_sent'] = [];
	IARF_Mail_Locale::in_locale( $user_id, static function() use ( $audience, $extra, $address ) {
		return iarf_send_notification_email( array_merge( [
			'to' => 'member@example.test',
			'subject' => 'New post',
			'author_name' => 'Maria Lopes',
			'content' => '<p>The draft programme is in the shared folder.</p>',
			'link' => 'https://example.test/network/activity/501/',
			'button_text' => 'View Post',
			'reply_to' => $address,
			'reply_audience' => $audience,
		], $extra ) );
	} );
	audience_assert( 1 === count( $GLOBALS['audience_sent'] ), 'one email was written' );
	return $GLOBALS['audience_sent'][0];
};
// What the delivery kernel accepts for a named Reply-To (IARF_Email_Delivery_Service::valid_reply_to).
$kernel_accepts = static function( string $value ): bool {
	return strlen( $value ) <= 420
		&& 1 === preg_match( '/\A([^<>]{1,160})<\s*([^<>\s]+)\s*>\z/', $value, $matches )
		&& IARF_Email_Identity::is_valid_address( trim( $matches[2] ) );
};

// The audience is read from the activity the reply address is for.
$group_audience = iarf_email_reply_audience( (object) [ 'id' => 501 ], 42, 'Maria Lopes' );
audience_assert(
	$group_audience === [ 'group_name' => 'Garden Committee', 'member_count' => 12, 'author_id' => 42, 'author_name' => 'Maria Lopes' ],
	'a group post resolves to its group name and member count'
);
$feed_audience = iarf_email_reply_audience( 502, 42, 'Maria Lopes' );
audience_assert( '' === $feed_audience['group_name'] && 0 === $feed_audience['member_count'], 'a post outside a group has no group' );

// A Polish member: the notice opens the email, in Polish, above the author's words.
$polish = $send( 7, $group_audience );
$html = $polish->html();
$notice_at = strpos( $html, 'iarf-email-reply-notice' );
audience_assert( false !== $notice_at, 'the group email carries the reply notice' );
audience_assert( $notice_at < strpos( $html, 'Maria Lopes</span>' ) && $notice_at < strpos( $html, 'The draft programme' ), 'the notice comes before the author line and the post' );
audience_assert(
	str_contains( $html, '[pl]If you reply to this email, your reply is posted in “<strong>Garden Committee</strong>”, where all 12 members can read it.' ),
	'the notice names the group and how many members read a reply, in the member\'s language'
);
audience_assert(
	str_contains( $html, "[pl]To write only to Maria Lopes, <a href='https://example.test/network/messages?new_to=42'" ),
	'the notice offers a private message to the author, opening a new message to them'
);
audience_assert( ! str_contains( $html, 'iarf-email-reply-tip' ) && ! str_contains( $html, 'You can reply directly' ), 'the bottom tip gives way to the notice' );
audience_assert( str_contains( $polish->plain_text(), '[pl]If you reply to this email' ), 'the plain-text part carries the notice too' );

// Its Reply-To names the group, which the member sees when they press Reply.
$reply_to = $polish->reply_to();
audience_assert( "[pl]Garden Committee (all 12 members) <{$address}>" === $reply_to, 'the Reply-To carries the group and member count as its name' );
audience_assert( $kernel_accepts( $reply_to ), 'the delivery kernel accepts the named Reply-To' );
$parsed = IARF_Email_Reply_Address::parse( $reply_to );
audience_assert( is_array( $parsed ) && $token === $parsed['token'] && $address === $parsed['address'], 'the inbound parser reads the token from the named address' );

// An English member gets the same in English.
$english = $send( 8, $group_audience );
audience_assert( str_contains( $english->html(), 'If you reply to this email, your reply is posted in “<strong>Garden Committee</strong>”' ) && ! str_contains( $english->html(), '[pl]' ), 'an English member reads the notice in English' );
audience_assert( "Garden Committee (all 12 members) <{$address}>" === $english->reply_to(), 'the English Reply-To name' );

// A group of one uses the singular.
$one = $send( 8, iarf_email_reply_audience_for_group( 'Solo', 1, 42, 'Maria Lopes' ) );
audience_assert( str_contains( $one->html(), 'where 1 member can read it.' ) && "Solo (1 member) <{$address}>" === $one->reply_to(), 'a group of one is written in the singular' );

// Meeting emails hide the tip; the notice still tells the member where a reply goes.
$meeting = $send( 8, $group_audience, [ 'show_reply_tip' => false, 'show_author_header' => false ] );
audience_assert( str_contains( $meeting->html(), 'iarf-email-reply-notice' ), 'an email that hides the tip still carries the notice' );

// A post outside any group: the general notice, Reply-To as it was.
$feed = $send( 7, $feed_audience );
audience_assert( str_contains( $feed->html(), '[pl]If you reply to this email, your reply is posted on the Network, where other members can read it.' ), 'a post outside a group gets the general notice' );
audience_assert( $address === $feed->reply_to(), 'outside a group the Reply-To keeps the sender name the kernel gives it' );

// No author to write to: no private-message sentence.
$nobody = $send( 8, iarf_email_reply_audience_for_group( 'Garden Committee', 12, 0, '' ) );
audience_assert( ! str_contains( $nobody->html(), 'To write only to' ), 'without an author there is no private-message offer' );

// A translation that lost its link tags keeps its words, without stray tags.
$GLOBALS['audience_drop_link_tags'] = true;
$untagged = $send( 7, $group_audience );
$GLOBALS['audience_drop_link_tags'] = false;
audience_assert( str_contains( $untagged->html(), '[pl]To write only to Maria Lopes, send a private message.' ) && ! str_contains( $untagged->html(), 'link&gt;' ), 'a translation without link tags is written as plain words' );

// Group names are people's words: escaped in the notice, made safe for the header.
$awkward = iarf_email_reply_audience_for_group( 'Finance, Audit; "Core" <Team>', 7, 42, 'Maria <b>Lopes</b>' );
$risky = $send( 8, $awkward );
audience_assert( str_contains( $risky->html(), '<strong>Finance, Audit; &quot;Core&quot; &lt;Team&gt;</strong>' ) && str_contains( $risky->html(), 'Maria &lt;b&gt;Lopes&lt;/b&gt;' ), 'names in the notice are escaped' );
$risky_reply_to = $risky->reply_to();
$risky_name = substr( $risky_reply_to, 0, (int) strrpos( $risky_reply_to, '<' ) );
audience_assert( 'Finance Audit Core Team (all 7 members) ' === $risky_name, 'commas, semicolons, quotes and angle brackets leave the Reply-To name (wp_mail splits Reply-To on commas)' );
audience_assert( $kernel_accepts( $risky_reply_to ) && is_array( IARF_Email_Reply_Address::parse( $risky_reply_to ) ), 'the cleaned Reply-To is accepted on the way out and on the way back' );

// A stored, entity-encoded group name reads as people wrote it in both places.
$encoded = $send( 8, iarf_email_reply_audience( 503, 42, 'Maria Lopes' ) );
audience_assert( str_contains( $encoded->html(), '<strong>Art &amp; Peace</strong>' ) && ! str_contains( $encoded->html(), '&amp;amp;' ), 'an encoded group name is escaped once in the notice' );
audience_assert( "Art & Peace (all 5 members) <{$address}>" === $encoded->reply_to(), 'an encoded group name is plain text in the Reply-To name' );

// A very long name is shortened on a character boundary within the kernel's limit.
$long = $send( 8, iarf_email_reply_audience_for_group( str_repeat( 'Zgromadzenie Ogólne Śląska ', 12 ), 120, 42, 'Maria Lopes' ) );
$long_reply_to = $long->reply_to();
$long_name = substr( $long_reply_to, 0, (int) strrpos( $long_reply_to, '<' ) );
audience_assert( strlen( $long_name ) <= 160 && mb_check_encoding( $long_name, 'UTF-8' ), 'a long group name stays within 160 bytes and valid UTF-8' );
audience_assert( str_contains( $long_name, '… (all 120 members)' ) && $kernel_accepts( $long_reply_to ), 'the shortened name keeps the member count and is accepted' );

// Mail without an audience (chat messages) is unchanged: the tip, a bare Reply-To.
$chat = $send( 7, null );
audience_assert( str_contains( $chat->html(), 'iarf-email-reply-tip' ) && ! str_contains( $chat->html(), 'iarf-email-reply-notice' ), 'mail without an audience keeps the tip and has no notice' );
audience_assert( $address === $chat->reply_to(), 'mail without an audience keeps a bare Reply-To' );

// Without a reply address there is nothing to warn about.
$no_reply = $send( 8, $group_audience, [ 'reply_to' => null ] );
audience_assert( ! str_contains( $no_reply->html(), 'iarf-email-reply-notice' ) && '' === $no_reply->reply_to(), 'an email without a reply address carries no notice' );
audience_assert( 'en_US' === $GLOBALS['audience_locale'] && [] === $GLOBALS['audience_stack'], 'the locale is restored' );

echo 'Reply audience tests passed (' . (int) $GLOBALS['audience_passes'] . " assertions).\n";
