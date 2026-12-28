<?php
/**
 * Mentions and meeting invites in each recipient's language (TR-52a).
 *
 * One mention event to a Polish and an English member: each gets
 * their own language's subject, push title and mail words, with the
 * mentioner's post unchanged, and the words written once per
 * language. A meeting invite sent through the cohort path follows
 * the same rule, and a queued cohort batch retry freezes the facts
 * (recipients, action, detail), not rendered English, so the retry
 * writes the same message in the same language.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['ml_rows'] = [];
$GLOBALS['ml_meta'] = [];
$GLOBALS['ml_locales'] = [];
$GLOBALS['ml_locale'] = 'en_US';
$GLOBALS['ml_locale_stack'] = [];
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_pushes'] = [];
$GLOBALS['ml_in_app'] = [];
$GLOBALS['ml_deliveries'] = [];
$GLOBALS['ml_actions'] = [];
$GLOBALS['__counts'] = [];

final class BP_Activity_Activity {
	public int $id = 0;
	public function __construct( int $id ) {
		foreach ( $GLOBALS['ml_rows'][ $id ] ?? [] as $key => $value ) $this->{$key} = $value;
	}
}
final class IARF_Meeting_Notification_Policy {
	/** @param list<int> $ids @return list<int> */
	public static function filter_for_activity( int $activity_id, array $ids ): array {
		unset( $activity_id );
		return $ids;
	}
}

function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['ml_hooks'][ $hook ][] = [ $callback, $accepted_args ]; }
function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['ml_hooks'][ $hook ] ?? [] as [ $callback, $accepted ] ) {
		call_user_func_array( $callback, array_slice( $args, 0, $accepted ) );
	}
}
function __( $text, $domain = '' ) {
	$GLOBALS['__counts'][ $text ] = ( $GLOBALS['__counts'][ $text ] ?? 0 ) + 1;
	$prefixes = [ 'pl_PL' => '[pl]', 'en_US' => '' ];
	return ( $prefixes[ $GLOBALS['ml_locale'] ] ?? '' ) . $text;
}
function get_locale() { return $GLOBALS['ml_locale']; }
function switch_to_locale( $locale ) { $GLOBALS['ml_locale_stack'][] = $GLOBALS['ml_locale']; $GLOBALS['ml_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $p = array_pop( $GLOBALS['ml_locale_stack'] ); if ( is_string( $p ) ) $GLOBALS['ml_locale'] = $p; }
function get_user_meta( $id, $key, $single = false ) { return 'locale' === $key ? ( $GLOBALS['ml_locales'][ (int) $id ] ?? '' ) : ''; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url_raw( $value ) { return trim( (string) $value ); }
function esc_url( $value ) { return trim( (string) $value ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function get_option( $key, $default = false ) { return [ 'date_format' => 'j M Y', 'time_format' => 'H:i' ][ $key ] ?? $default; }
function wp_date( $format, $timestamp = null, $timezone = null ) {
	$months = [
		'en_US' => [ 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec' ],
		'pl_PL' => [ 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru' ],
	];
	$out = ( new DateTimeImmutable( '@' . (int) $timestamp ) )->setTimezone( $timezone ?? new DateTimeZone( 'UTC' ) )->format( preg_replace( '/^\[\w+\]/', '', $format ) );
	$map = $months[ $GLOBALS['ml_locale'] ] ?? $months['en_US'];
	$en = $months['en_US'];
	foreach ( $en as $i => $mon ) {
		if ( $map[ $i ] !== $mon ) $out = str_replace( $mon, $map[ $i ], $out );
	}
	return $out;
}
function wp_trim_words( $text, $limit, $more = '...' ) {
	$words = preg_split( '/\s+/', trim( strip_tags( (string) $text ) ), -1, PREG_SPLIT_NO_EMPTY );
	return implode( ' ', array_slice( $words, 0, (int) $limit ) ) . ( count( $words ) > $limit ? $more : '' );
}
function bp_activity_get_meta( $id, $key, $single = true ) { return $GLOBALS['ml_meta'][ (int) $id ][ $key ] ?? ''; }
function bp_activity_update_meta( $id, $key, $value ) { $GLOBALS['ml_meta'][ (int) $id ][ $key ] = $value; return true; }
function iarf_activity_owner_is_visible( ...$args ) { return true; }
function bp_activity_get( $args ) { return [ 'activities' => [ new BP_Activity_Activity( 100 ) ] ]; }
function bp_core_get_user_displayname( $id ) { return 'Member ' . (int) $id; }
function bp_core_current_time() { return '2026-09-05 10:00:00'; }
function get_avatar_url( $id ) { return '/avatars/' . $id; }
function get_userdata( $id ) { return (object) [ 'ID' => (int) $id, 'user_email' => 'member' . (int) $id . '@example.test', 'user_nicename' => 'member-' . (int) $id ]; }
function user_can( $user_id, $capability ) { return false; }
function bp_activity_find_mentions( $content ) { return $GLOBALS['ml_find_mentions'] ?? []; }
function groups_get_group( $args ) { return (object) [ 'id' => 20, 'name' => 'Test group', 'slug' => 'test-group' ]; }
function iarf_clean_notification_snippet( $html ) { return trim( strip_tags( (string) $html ) ); }
function iarf_enrich_email_content( $id, $html ) { return $html; }
function iarf_build_conversation_history_html( $items, $recipient = null ) {
	unset( $recipient );
	return '<p>History ' . implode( ', ', array_column( $items, 'date' ) ) . '</p>';
}
function iarf_generate_reply_to( ...$args ) { return 'reply@example.test'; }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return [ 'activity_id' => (int) ( is_object( $activity ) ? $activity->id : $activity ), 'author_id' => (int) $author_id, 'author_name' => (string) $author_name ]; }
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_filter_audience_candidates( $id, $users, ...$args ) { return $users; }
function iarf_notification_activity_course_readers( $activity, array $users ) { return null; }
function iarf_notification_recipient_can_view_activity( $id, $activity, $course_readers = null ) { return true; }
function iarf_notification_channel_is_enabled( ...$args ) { return true; }
function iarf_notification_defer_until_activity_quiet( ...$args ) { $GLOBALS['ml_defer_args'] = $args[2] ?? null; return 'ready'; }
function iarf_activity_share_delivery_source_type( $activity ) { return 'activity'; }
function iarf_notification_deliver_once( $source, $id, $user, $channel, $callback ) {
	$key = "$source:$id:$user:$channel";
	if ( isset( $GLOBALS['ml_deliveries'][ $key ] ) ) return true;
	$result = $callback();
	if ( false !== $result ) $GLOBALS['ml_deliveries'][ $key ] = true;
	return false !== $result;
}
function iarf_send_html_email( ...$args ) { return true; }
function iarf_send_notification_email( $args ) {
	$args['_locale_at_send'] = $GLOBALS['ml_locale'];
	$GLOBALS['ml_emails'][ $args['target_user']->ID ] = $args;
	return true;
}
/** The reply row is built by the real mail module (attendance_mail_test.php); here it stands in, and records who was asked, where and in which locale. */
function iarf_email_meeting_reply_row( int $meeting_id, int $user_id, string $meeting_url ): string {
	$GLOBALS['reply_rows'][] = [ $meeting_id, $user_id, $meeting_url, IARF_Mail_Locale::active_locale() ];
	return IARF_Attendance_Replies::can_answer( 'meeting', $meeting_id, $user_id ) ? '<p>' . __( 'Are you coming?', 'iarf-network' ) . '</p>' : '';
}
function iarf_send_web_push( $user, $args ) { $args['_locale_at_send'] = $GLOBALS['ml_locale']; $GLOBALS['ml_pushes'][ $user ] = $args; return true; }
function bp_notifications_add_notification( $args ) { $GLOBALS['ml_in_app'][] = $args; return 1; }
function iarf_notification_activity_email_subject( $activity_id, $fallback ) { return $fallback; }
function iarf_notification_schedule_action( $hook, $args, $delay = 0 ) { $GLOBALS['ml_actions'][] = [ $hook, $args, $delay ]; return true; }
function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) { $GLOBALS['ml_actions'][] = [ $hook, $args, $attempt ]; return true; }

function ml_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Mail mentions language test failed: {$message}\n" );
		exit( 1 );
	}
}

require_once __DIR__ . '/fixtures/mail-reader-clock.php';
// The watchdog helpers live in delivery.php, which this harness does not load. Stubbed as not queued, they leave each run to its own work.
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) { return false; }
function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {}
require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

$base = [ 'content' => '<p>People wrote this post.</p>', 'date_recorded' => '2026-09-05 09:00:00', 'component' => 'activity', 'type' => 'activity_update', 'item_id' => 0, 'secondary_item_id' => 0 ];
$GLOBALS['ml_rows'][100] = array_merge( $base, [ 'id' => 100, 'user_id' => 5 ] );
$activity = new BP_Activity_Activity( 100 );
$GLOBALS['ml_locales'] = [ 7 => 'pl_PL', 12 => 'pl_PL', 8 => 'en_US' ];
$GLOBALS['mail_reader_zones'] = [ 7 => 'Europe/Warsaw', 12 => 'America/New_York' ];

// One mention event, three recipients, two languages.
$GLOBALS['__counts'] = [];
$result = iarf_notify_cohort( [ 7, 12, 8 ], 5, $activity, 'New Mention', 'You were mentioned', 'new_at_mention', '', null, [ 'mention_kind' => 'standard' ] );
ml_assert( true === $result, 'the cohort reports success' );
ml_assert( isset( $GLOBALS['ml_emails'][7], $GLOBALS['ml_emails'][12], $GLOBALS['ml_emails'][8] ), 'both languages were mailed' );
ml_assert( str_contains( $GLOBALS['ml_emails'][7]['subject'], '[pl]You were mentioned' ) && str_contains( $GLOBALS['ml_emails'][7]['subject'], 'in a post' ), 'Polish subject is Polish, got ' . json_encode( $GLOBALS['ml_emails'][7]['subject'] ) );
ml_assert( $GLOBALS['ml_emails'][8]['subject'] === 'You were mentioned in a post “People wrote this post.” by Member 5', 'English subject unchanged, got ' . json_encode( $GLOBALS['ml_emails'][8]['subject'] ) );
ml_assert( 'pl_PL' === $GLOBALS['ml_emails'][7]['_locale_at_send'] && 'en_US' === $GLOBALS['ml_emails'][8]['_locale_at_send'], 'each mail is sent inside its recipient locale' );
ml_assert( $GLOBALS['ml_emails'][7]['button_text'] === '[pl]View Conversation' && $GLOBALS['ml_emails'][8]['button_text'] === 'View Conversation', 'buttons follow the recipient language' );
ml_assert( str_contains( $GLOBALS['ml_emails'][7]['content'], 'People wrote this post.' ) && str_contains( $GLOBALS['ml_emails'][8]['content'], 'People wrote this post.' ), "the mentioning post is unchanged for everyone" );
foreach ( [ 7 => 'wrz 5, 2026 11:00 AM CEST', 12 => 'wrz 5, 2026 5:00 AM EDT', 8 => 'Sep 5, 2026 9:00 AM UTC' ] as $ml_reader => $ml_time ) {
	ml_assert( str_contains( json_encode( $GLOBALS['ml_emails'][ $ml_reader ], JSON_UNESCAPED_UNICODE ), $ml_time ), "member {$ml_reader} reads the earlier posts' times on their own clock, not another reader's: {$ml_time}" );
}
ml_assert( ($GLOBALS['__counts']['You were mentioned'] ?? 0) >= 2 && ($GLOBALS['__counts']['View Conversation'] ?? 0) === 2, 'the shared words are written once per language, not per recipient, got counts ' . json_encode( $GLOBALS['__counts'] ) );
ml_assert( str_contains( $GLOBALS['ml_pushes'][7]['title'], '[pl]New Mention' ) && $GLOBALS['ml_pushes'][8]['title'] === 'New Mention', 'push titles share the mail derivation and locale' );
ml_assert( str_contains( $GLOBALS['ml_pushes'][7]['body'], '[pl]You were mentioned by Member 5' ), 'Polish push body follows the same derivation' );
ml_assert( 'en_US' === $GLOBALS['ml_locale'] && [] === $GLOBALS['ml_locale_stack'], 'the locale is restored after the cohort' );
ml_assert( 5 === ( $GLOBALS['ml_emails'][7]['reply_audience']['author_id'] ?? 0 ) && 'Member 5' === ( $GLOBALS['ml_emails'][7]['reply_audience']['author_name'] ?? '' ), 'a mention email says who reads an email reply and offers the mentioning member a private message' );

// Meeting invite through the same cohort path (the meetings service
// passes its legacy English title and message; derivation wins).
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_pushes'] = [];
$GLOBALS['ml_deliveries'] = [];
$result = iarf_notify_cohort( [ 7, 8 ], 5, $activity, 'Invited to a meeting', 'You were invited to a meeting', 'meeting_invite', 'https://example.test/meeting' );
ml_assert( true === $result && isset( $GLOBALS['ml_emails'][7], $GLOBALS['ml_emails'][8] ), 'meeting invite mailed both members' );
ml_assert( str_contains( $GLOBALS['ml_emails'][7]['subject'], '[pl]You were invited to a meeting' ) && str_contains( $GLOBALS['ml_emails'][7]['subject'], 'in a post' ), 'Polish invite subject derived in Polish, got ' . json_encode( $GLOBALS['ml_emails'][7]['subject'] ) );
ml_assert( $GLOBALS['ml_emails'][7]['display_title'] === '[pl]Meeting invitation' && $GLOBALS['ml_emails'][7]['button_text'] === '[pl]View meeting', 'Polish invite frame follows the recipient' );
ml_assert( $GLOBALS['ml_emails'][8]['display_title'] === 'Meeting invitation', 'English invite frame unchanged' );
ml_assert( 'en_US' === $GLOBALS['ml_locale'], 'the locale is restored after invites' );

// A queued cohort batch retry carries facts, not rendered English:
// replaying the batch handler with detail but no title wording in
// the recipient language still writes Polish for the Polish member.
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_deliveries'] = [];
$GLOBALS['ml_find_mentions'] = [ 7 => (object) [] ];
$GLOBALS['ml_meta'][100]['iarf_processed_mentions'] = [ 'user:7' ];
do_action( 'iarf_async_notify_cohort_batch', [ 7 ], 5, 100, 'New Mention', 'You were mentioned', 'new_at_mention', 1, [ 'mention_kind' => 'standard' ] );
$GLOBALS['ml_find_mentions'] = [];
ml_assert( isset( $GLOBALS['ml_emails'][7] ) && str_contains( $GLOBALS['ml_emails'][7]['subject'], '[pl]You were mentioned' ), 'a queued batch retry writes the same Polish message from frozen facts' );
ml_assert( isset( $GLOBALS['ml_defer_args'][7] ) && [ 'mention_kind' => 'standard' ] === $GLOBALS['ml_defer_args'][7], 'the batch quiet-window deferral carries the mention detail through' );

// A configured badge mention is worded from its badge, not hard-coded membership words.
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_pushes'] = [];
$GLOBALS['ml_deliveries'] = [];
$badge_result = iarf_notify_cohort( [ 7, 8 ], 5, $activity, 'New Mention', 'You were mentioned', 'new_at_mention', '', null, [ 'mention_kind' => 'badge', 'mention_value' => 'Patrons', 'mention_badge' => 'patron' ] );
ml_assert( true === $badge_result && isset( $GLOBALS['ml_emails'][7], $GLOBALS['ml_emails'][8] ), 'a badge mention was mailed to each language' );
ml_assert( str_contains( $GLOBALS['ml_emails'][7]['subject'], '[pl]Members with the badge Patrons were mentioned' ) && str_contains( $GLOBALS['ml_emails'][8]['subject'], 'Members with the badge Patrons were mentioned' ), 'badge mention wording follows its configured label and language, got ' . json_encode( $GLOBALS['ml_emails'][7]['subject'] ) );
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_deliveries'] = [];
$individual_result = iarf_notify_cohort( [ 8 ], 5, $activity, 'New Mention', 'You were mentioned', 'new_at_mention', '', null, [ 'mention_kind' => 'badge', 'mention_value' => 'Individual', 'mention_badge' => 'individual' ] );
ml_assert( true === $individual_result && str_contains( $GLOBALS['ml_emails'][8]['subject'], 'Individual Members were mentioned' ), 'the individual badge keeps its established wording' );

// Reply links in a meeting invitation: a dated meeting, a member who may answer it, and that member's language only.
$dated_url = 'https://example.test/network/groups/council/meetings/12';
IARF_Attendance_Replies::$may_answer = [ 'meeting:12:7' => true ];
$GLOBALS['ml_meta'][100]['iarf_meeting_id'] = 12;
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_deliveries'] = [];
$GLOBALS['reply_rows'] = [];
$result = iarf_notify_cohort( [ 7, 8 ], 5, $activity, 'Invited to a meeting', 'You were invited to a meeting', 'meeting_invite', $dated_url );
ml_assert( true === $result && isset( $GLOBALS['ml_emails'][7], $GLOBALS['ml_emails'][8] ), 'the invitation mailed both members' );
ml_assert( '<p>[pl]Are you coming?</p>' === $GLOBALS['ml_emails'][7]['reply_html'], 'the member who may answer gets the row in Polish, got ' . json_encode( $GLOBALS['ml_emails'][7]['reply_html'] ?? null ) );
ml_assert( '' === $GLOBALS['ml_emails'][8]['reply_html'], 'the member who may not answer gets no row' );
ml_assert( [ [ 12, 7, $dated_url, 'pl_PL' ], [ 12, 8, $dated_url, 'en_US' ] ] === $GLOBALS['reply_rows'], 'the row is asked for each member, with the meeting, the address and their locale, got ' . json_encode( $GLOBALS['reply_rows'] ) );

$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_deliveries'] = [];
$GLOBALS['reply_rows'] = [];
iarf_notify_cohort( [ 7 ], 5, $activity, 'Invited to a meeting', 'You were invited to a meeting', 'meeting_invite', $dated_url . '/scheduling' );
ml_assert( [] === $GLOBALS['reply_rows'] && '' === $GLOBALS['ml_emails'][7]['reply_html'], 'an invitation to a date poll asks nobody, as the poll asks the same question' );

$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_deliveries'] = [];
$GLOBALS['reply_rows'] = [];
iarf_notify_cohort( [ 7 ], 5, $activity, 'New Mention', 'You were mentioned', 'new_at_mention', $dated_url );
ml_assert( [] === $GLOBALS['reply_rows'] && '' === $GLOBALS['ml_emails'][7]['reply_html'], 'a mention carries no meeting row' );

unset( $GLOBALS['ml_meta'][100]['iarf_meeting_id'] );
$GLOBALS['ml_emails'] = [];
$GLOBALS['ml_deliveries'] = [];
$GLOBALS['reply_rows'] = [];
iarf_notify_cohort( [ 7 ], 5, $activity, 'Invited to a meeting', 'You were invited to a meeting', 'meeting_invite', $dated_url );
ml_assert( [] === $GLOBALS['reply_rows'] && '' === $GLOBALS['ml_emails'][7]['reply_html'], 'an invitation without its meeting asks nobody' );

echo "Mail mentions language test passed.\n";
