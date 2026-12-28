<?php
/**
 * A member @mentioned in a meeting announcement is told by that mention, and is left out of the general
 * notice of the same publication. The meeting's later notices (the schedule once a time is set, a
 * republish) are new notices, and the mention does not leave the member out of them. Runs the real mention
 * handler and the real group worker; channels, ledger and meeting identities are stand-ins.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

final class MeetingNoticeDB {
	public string $prefix = 'wp_';
	public string $usermeta = 'wp_usermeta';
	public string $users = 'wp_users';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL, type TEXT NOT NULL, item_id INTEGER NOT NULL, content TEXT NOT NULL, secondary_item_id INTEGER NOT NULL DEFAULT 0, date_recorded TEXT NOT NULL DEFAULT \'\')' );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
	}

	public function prepare( string $sql, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			if ( '%d' === $match[0] ) return (string) (int) $value;
			return "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $sql );
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function get_var( string $sql ) {
		$value = $this->pdo->query( $sql )->fetchColumn();
		return false === $value ? null : $value;
	}

	public function get_col( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN );
	}

	public function get_results( string $sql ): array {
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
	}
}

$GLOBALS['wpdb'] = new MeetingNoticeDB();

final class BP_Activity_Activity {
	public int $id = 0;
	public int $user_id = 0;
	public string $component = '';
	public string $type = '';
	public int $item_id = 0;
	public int $secondary_item_id = 0;
	public string $content = '';
	public string $date_recorded = '';
	public string $action = '';

	public function __construct( int $id = 0 ) {
		$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT * FROM wp_bp_activity WHERE id = ?' );
		$statement->execute( [ $id ] );
		$row = $statement->fetch( PDO::FETCH_ASSOC );
		if ( ! $row ) return;
		$this->id = (int) $row['id'];
		$this->user_id = (int) $row['user_id'];
		$this->component = (string) $row['component'];
		$this->type = (string) $row['type'];
		$this->item_id = (int) $row['item_id'];
		$this->secondary_item_id = (int) $row['secondary_item_id'];
		$this->content = (string) $row['content'];
		$this->date_recorded = (string) $row['date_recorded'];
	}
}

function maybe_unserialize( $value ) {
	$data = @unserialize( (string) $value );
	return ( false === $data && 'b:0;' !== $value ) ? $value : $data;
}

function bp_activity_get_meta( $activity_id, $key = '', $single = false ) {
	$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT meta_value FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ? ORDER BY id' );
	$statement->execute( [ (int) $activity_id, (string) $key ] );
	$values = array_map( 'maybe_unserialize', $statement->fetchAll( PDO::FETCH_COLUMN ) );
	if ( ! $values ) return $single ? '' : [];
	return $single ? $values[0] : $values;
}

function bp_activity_update_meta( $activity_id, $key, $value ) {
	$pdo = $GLOBALS['wpdb']->pdo;
	$pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	$stored = ( is_array( $value ) || is_object( $value ) ) ? serialize( $value ) : (string) $value;
	$pdo->prepare( 'INSERT INTO wp_bp_activity_meta (activity_id, meta_key, meta_value) VALUES (?, ?, ?)' )->execute( [ (int) $activity_id, (string) $key, $stored ] );
	return true;
}

function bp_activity_delete_meta( $activity_id, $key ) {
	$GLOBALS['wpdb']->pdo->prepare( 'DELETE FROM wp_bp_activity_meta WHERE activity_id = ? AND meta_key = ?' )->execute( [ (int) $activity_id, (string) $key ] );
	return true;
}

function bp_activity_find_mentions( $content ) {
	preg_match_all( '/data-user="(\d+)"/', (string) $content, $matches );
	return array_fill_keys( array_map( 'intval', $matches[1] ), true );
}

function bp_activity_get( $args ) { return [ 'activities' => [] ]; }
function buddypress() {
	return (object) [ 'groups' => (object) [ 'table_name_members' => 'wp_bp_groups_members' ] ];
}

function groups_get_group( $args ) { return $GLOBALS['groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return 'admin' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_mod( $user_id, $group_id ): bool { return 'mod' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_member( $user_id, $group_id ): bool { return in_array( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '', [ 'member', 'mod', 'admin' ], true ); }
function groups_get_groupmeta( $group_id, $key, $single = true ) { return ''; }
function groups_get_group_members( $args ) {
	$members = [];
	foreach ( $GLOBALS['roles'][ (int) ( $args['group_id'] ?? 0 ) ] ?? [] as $user_id => $role ) {
		$members[] = (object) [ 'id' => (int) $user_id ];
	}
	return [ 'members' => $members ];
}
function user_can( $user_id, $capability ): bool { return false; }
function bp_core_get_user_displayname( $user_id ) { return 'Member ' . (int) $user_id; }
function get_avatar_url( $user_id ) { return '/avatars/' . (int) $user_id; }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'user_email' => 'member' . (int) $user_id . '@example.test', 'user_nicename' => 'member-' . (int) $user_id ]; }
function bp_core_current_time() { return '2026-12-25 10:00:00'; }
function current_time( $type, $gmt = false ) { return '2026-12-25 10:00:00'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function get_locale() { return 'en_US'; }
function switch_to_locale( $locale ) { return true; }
function restore_previous_locale() { return true; }
function get_user_meta( ...$args ) { return ''; }
function get_option( $name, $default = false ) { return $default; }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function esc_url_raw( $url ) { return (string) $url; }
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function wp_trim_words( $text, $limit, $more = '...' ) { return trim( strip_tags( (string) $text ) ); }
function wp_kses( $content, $allowed = [] ) { return (string) $content; }
function __( $text, $domain = '' ) { return $text; }
function _x( $text, $context, $domain = '' ) { return $text; }
function add_action( ...$args ) { $GLOBALS['hooks'][ $args[0] ][] = $args[1]; return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function do_action( ...$args ) {}
function is_multisite() { return false; }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function get_avatar( ...$args ) { return ''; }
function iarf_activity_share_delivery_source_type( $activity ) { return 'activity'; }
function iarf_activity_share_course_id( $activity ) { return 0; }
function iarf_clean_notification_snippet( $html ) { return trim( strip_tags( (string) $html ) ); }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return []; }
function iarf_generate_reply_to( ...$args ) { return null; }
function iarf_enrich_email_content( $id, $html ) { return (string) $html; }
function iarf_notification_get_calendar_event_title( $content ) { return ''; }
function iarf_build_conversation_history_html( $items, $viewer_id = 0 ) { return ''; }
function absint( $value ) { return abs( (int) $value ); }
function wpautop( $text ) { return '<p>' . (string) $text . '</p>'; }
function wp_strip_all_tags( $html ) { return strip_tags( (string) $html ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, (array) $args ); }
function wp_kses_post( $value ) { return (string) $value; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_timezone_string() { return 'UTC'; }
function wp_date( $format, $timestamp = null, $timezone = null ) { return gmdate( $format, $timestamp ?? time() ); }
function iarf_get_activity_attachments( $id ) { return []; }
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_filter_audience_candidates( $activity_id, $candidate_ids, $force_notify_all = false, $replace_for_only = true ) {
	return array_values( (array) $candidate_ids );
}
function iarf_notification_activity_course_readers( $activity, array $user_ids ) { return null; }
function iarf_notification_recipient_can_view_activity( $user_id, $activity, $course_readers = null ) { return true; }
function iarf_notification_activity_is_suppressed( $activity, $occurrence_context = [] ) { return false; }
function iarf_notification_activity_uses_publication_quiet_window( $activity ) { return false; }
function iarf_notification_defer_until_activity_quiet( $activity_id, $hook, $args = [] ) { return 'ready'; }
function iarf_notification_email_is_suppressed( $activity_id, $occurrence_kind = '' ) { return false; }
function iarf_notification_get_preferences( $user_id, $persist_migration = true ) { return [ 'courses' => [], 'email_frequency' => 'immediate' ]; }
function iarf_notification_resolve_channel_preferences( $user_id, $group_id = 0, $context = 'activity' ) {
	return [ 'email_frequency' => 'immediate', 'push_enabled' => true, 'in_app_enabled' => true ];
}
function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ) {
	$GLOBALS['scheduled'][] = [ $hook, $args ];
	if ( 'iarf_async_group_notification' === $hook ) $GLOBALS['group_batches'][] = $args;
	return true;
}
function iarf_notification_batch_watchdog_start( ...$args ) { return false; }
function iarf_notification_batch_watchdog_stop( ...$args ) {}
function drain_group_batches(): void {
	while ( ! empty( $GLOBALS['group_batches'] ) ) {
		$args = array_shift( $GLOBALS['group_batches'] );
		( $GLOBALS['hooks']['iarf_async_group_notification'][0] )( ...$args );
	}
}
function iarf_notification_schedule_retry( ...$args ) { throw new RuntimeException( 'Unexpected retry from a stand-in' ); }
function iarf_send_web_push( ...$args ) { return true; }
function iarf_send_html_email( ...$args ) { return true; }
function iarf_send_notification_email( $args ) { return true; }
function bp_notifications_add_notification( $args ) { return 1; }
function iarf_notification_activity_email_subject( $activity_id, $fallback ) { return $fallback; }

/** The channels a test allows. The mention is in-app only; the general notice has every channel. */
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity', $force_notify_all = false, $digest_frequency = '' ) {
	return in_array( $channel, $GLOBALS['open_channels'], true );
}

/** A meeting's schedule and republish occurrences, with the identity the real resolver gives them. */
function iarf_resolve_meeting_notification_occurrence_identity( $occurrence_context, $activity_meeting_id ) {
	if ( ! is_array( $occurrence_context ) || 41 !== (int) $activity_meeting_id ) return null;
	$kind = (string) ( $occurrence_context['occurrence_kind'] ?? '' );
	if ( ! in_array( $kind, [ 'meeting_schedule', 'meeting_republish' ], true ) ) return null;
	return [
		'source_type' => $kind,
		'source_id' => 'meeting_schedule' === $kind ? 555 : 556,
		'canonical' => $kind . '|41',
		'occurrence_kind' => $kind,
		'meeting_id' => 41,
	];
}

/** The ledger, as the notice path sees it: a sent row is final, a failed row may be claimed again. */
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) {
	$key = "{$source_type}:{$source_id}:{$recipient_id}:{$channel}";
	if ( 'sent' === ( $GLOBALS['ledger'][ $key ] ?? null ) ) return true;
	$result = $callback();
	$GLOBALS['ledger'][ $key ] = false === $result ? 'failed' : 'sent';
	if ( false !== $result ) $GLOBALS['delivered'][] = [ (string) $source_type, (int) $source_id, (int) $recipient_id, (string) $channel ];
	return false !== $result;
}

require_once __DIR__ . '/fixtures/mail-reader-clock.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-activity.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Meeting mention schedule notice test failed: {$message}\n" );
		exit( 1 );
	}
}

function told( int $user_id, string $source_type ): bool {
	foreach ( $GLOBALS['delivered'] as [ $source, $id, $recipient, $channel ] ) {
		if ( $source === $source_type && $recipient === $user_id ) return true;
	}
	return false;
}

function deliveries_to( int $user_id ): int {
	return count( array_filter( $GLOBALS['delivered'], static fn( $row ) => $row[2] === $user_id ) );
}

$GLOBALS['groups'] = [ 7 => (object) [ 'id' => 7, 'name' => 'Board', 'slug' => 'board', 'status' => 'public' ] ];
$GLOBALS['roles'] = [ 7 => [ 5 => 'member', 42 => 'member', 43 => 'member' ] ];
$GLOBALS['ledger'] = [];
$GLOBALS['fail_once'] = [];
$GLOBALS['delivered'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['open_channels'] = [ 'in_app' ];

$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, item_id, content) VALUES (?, ?, ?, ?, ?, ?)' )
	->execute( [ 77, 5, 'groups', 'new_group_meeting', 7, '<p>Meeting on Thursday, <a data-user="42">Member</a> please attend</p>' ] );
bp_activity_update_meta( 77, 'iarf_meeting_id', 41 );

// 1. The announcement mentions member 42. The mention reaches them in-app.
iarf_handle_mentions( 77 );
check( told( 42, 'activity' ), 'The announcement mention did not reach the member it names' );

// 2. The publication's general notice goes to every other member, and leaves out the member the mention reached.
$GLOBALS['open_channels'] = [ 'in_app', 'push', 'email' ];
$told_before = deliveries_to( 42 );
$publish = $GLOBALS['hooks']['iarf_async_group_notification'][0];
$publish( 77, 0, [ 'meeting_id' => 41, 'occurrence_kind' => 'meeting_publish', 'notification_subject' => 'Meeting' ] );
drain_group_batches();
check( deliveries_to( 42 ) === $told_before, 'The general notice of the announcement told the member the mention already reached' );
check( told( 43, 'activity' ), 'The general notice of the announcement did not reach the other member' );

// 3. The meeting time is set later: the schedule is a new notice, and the member is told of it.
$schedule = [ 'meeting_id' => 41, 'occurrence_kind' => 'meeting_schedule', 'start_at' => '2026-09-10 14:00:00' ];
$publish_group = $GLOBALS['hooks']['iarf_async_group_notification'][0];
$publish_group( 77, 0, $schedule );
drain_group_batches();
check( told( 42, 'meeting_schedule' ), 'The member @mentioned in the announcement was not told when the meeting time was set' );

// 4. A republish is a new notice too.
$publish_group( 77, 0, [ 'meeting_id' => 41, 'occurrence_kind' => 'meeting_republish', 'occurrence_key' => '4206e064-75af-4485-bb7a-426e2fe03372' ] );
drain_group_batches();
check( told( 42, 'meeting_republish' ), 'The member @mentioned in the announcement was not told when the meeting was sent again' );

echo "Meeting mention schedule notice test passed ({$checks} assertions).\n";
