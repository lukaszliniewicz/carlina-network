<?php
/**
 * The notifications that a person reads are worded in that person's language, and the wording
 * keeps names and titles as data.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['bell_language'] = [ 'reader' => 7, 'mail_switch' => false, 'calls' => [], 'locale' => 'en_US' ];

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function remove_action( ...$args ) {}
function __( $text, $domain = '' ) { return '[' . $GLOBALS['bell_language']['locale'] . ']' . $text; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function bp_core_get_user_displayname( $user_id ) { return 'Ana Smith'; }
function get_current_user_id() { return $GLOBALS['bell_language']['reader']; }
function groups_get_group( $args ) { return (object) [ 'id' => 3, 'name' => 'Circle & Co' ]; }
function bp_get_group_url( $group ) { return 'https://example.test/groups/circle/'; }
function bp_loggedin_user_domain() { return 'https://example.test/members/me/'; }

final class IARF_Mail_Locale {
	public static function in_mail_switch(): bool { return $GLOBALS['bell_language']['mail_switch']; }

	public static function in_locale( int $user_id, callable $callback ) {
		$GLOBALS['bell_language']['calls'][] = $user_id;
		$previous = $GLOBALS['bell_language']['locale'];
		$GLOBALS['bell_language']['locale'] = 'nl_NL';
		try {
			return $callback();
		} finally {
			$GLOBALS['bell_language']['locale'] = $previous;
		}
	}
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/core.php';

function bell_language_assert( bool $condition, string $message ): void {
	if ( ! $condition ) throw new RuntimeException( $message );
}

// The reader's language is used, with the names in their places.
$GLOBALS['bell_language']['calls'] = [];
$request = iarf_format_notification_for_reader( 'groups', 'new_membership_request', 3, 8, 0 );
bell_language_assert( is_array( $request ) && '[nl_NL]Ana Smith requested to join the group "Circle & Co"' === $request['text'], 'The reader sees the sentence in the reader\'s language, with the member and group in order: ' . json_encode( $request ) );
bell_language_assert( 'https://example.test/groups/circle/admin/membership-requests/' === $request['link'], 'The request links to the group\'s membership requests.' );
bell_language_assert( [ 7 ] === $GLOBALS['bell_language']['calls'], 'The reader\'s own locale is the one switched to.' );

$invite = iarf_format_notification_for_reader( 'groups', 'group_invite', 3, 8, 0 );
bell_language_assert( '[nl_NL]Ana Smith invited you to join "Circle & Co"' === $invite['text'], 'An invitation is worded in the reader\'s language.' );

// The formatter itself keeps the locale its caller set.
$GLOBALS['bell_language']['calls'] = [];
$plain = iarf_format_notification_manual( 'groups', 'group_invite', 3, 8, 0 );
bell_language_assert( '[en_US]Ana Smith invited you to join "Circle & Co"' === $plain['text'], 'The plain formatter does not switch the locale.' );
bell_language_assert( [] === $GLOBALS['bell_language']['calls'], 'The plain formatter switches nothing.' );

// Nobody signed in, or a mail is already being written: the locale stays as it is.
$GLOBALS['bell_language']['reader'] = 0;
$anonymous = iarf_format_notification_for_reader( 'groups', 'group_invite', 3, 8, 0 );
bell_language_assert( '[en_US]Ana Smith invited you to join "Circle & Co"' === $anonymous['text'] && [] === $GLOBALS['bell_language']['calls'], 'Without a reader the sentence keeps the current locale.' );

$GLOBALS['bell_language']['reader'] = 7;
$GLOBALS['bell_language']['mail_switch'] = true;
$mail = iarf_format_notification_for_reader( 'groups', 'group_invite', 3, 8, 0 );
bell_language_assert( '[en_US]Ana Smith invited you to join "Circle & Co"' === $mail['text'] && [] === $GLOBALS['bell_language']['calls'], 'A mail already in its recipient\'s language is not switched again.' );

echo "Notification bell language tests passed.\n";
