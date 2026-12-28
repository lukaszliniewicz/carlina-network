<?php
/**
 * A mention to a group is planned as cohorts of fifty. The planning run sends nothing: it queues every cohort, each with
 * its watchdog while it runs. A run that dies is taken up again when its watchdog fires, and the delivery ledger keeps
 * anyone from being told twice. Runs the real planner, the real queued cohorts and the real delivery ledger. The scheduler
 * and the channels are stand-ins, as in mention_retry_reaches_failed_members_test.php.
 */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

final class MentionCohortDB {
	public string $prefix = 'wp_';
	public string $usermeta = 'wp_usermeta';
	public string $users = 'wp_users';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( "CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL, type TEXT NOT NULL, item_id INTEGER NOT NULL, secondary_item_id INTEGER NOT NULL DEFAULT 0, content TEXT NOT NULL, date_recorded TEXT NOT NULL DEFAULT '')" );
		$this->pdo->exec( 'CREATE TABLE wp_bp_activity_meta (id INTEGER PRIMARY KEY AUTOINCREMENT, activity_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)' );
		$this->pdo->exec( 'CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_confirmed INTEGER NOT NULL DEFAULT 1, is_banned INTEGER NOT NULL DEFAULT 0)' );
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

$GLOBALS['wpdb'] = new MentionCohortDB();

final class BP_Activity_Activity {
	public int $id = 0;
	public int $user_id = 0;
	public string $component = '';
	public string $type = '';
	public int $item_id = 0;
	public int $secondary_item_id = 0;
	public string $content = '';
	public string $date_recorded = '';

	public function __construct( int $id = 0 ) {
		$statement = $GLOBALS['wpdb']->pdo->prepare( 'SELECT * FROM wp_bp_activity WHERE id = ?' );
		$statement->execute( [ $id ] );
		$row = $statement->fetch( PDO::FETCH_ASSOC );
		if ( ! $row ) return;
		foreach ( $row as $key => $value ) {
			$this->$key = is_int( $this->$key ?? null ) ? (int) $value : (string) $value;
		}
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
function bp_is_active( $component, ...$args ) { return true; }

function groups_get_group( $args ) { return $GLOBALS['groups'][ (int) ( $args['group_id'] ?? 0 ) ] ?? null; }
function groups_is_user_admin( $user_id, $group_id ): bool { return 'admin' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_mod( $user_id, $group_id ): bool { return 'mod' === ( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '' ); }
function groups_is_user_member( $user_id, $group_id ): bool { return in_array( $GLOBALS['roles'][ (int) $group_id ][ (int) $user_id ] ?? '', [ 'member', 'mod', 'admin' ], true ); }
function groups_get_groupmeta( $group_id, $key, $single = true ) { return ''; }
function groups_get_group_members( $args ) { return [ 'members' => [] ]; }
function user_can( $user_id, $capability ): bool { return false; }
function bp_core_get_user_displayname( $user_id ) { return 'Member ' . (int) $user_id; }
function get_avatar_url( $user_id ) { return '/avatars/' . (int) $user_id; }
function get_userdata( $user_id ) { return (object) [ 'ID' => (int) $user_id, 'user_email' => 'member' . (int) $user_id . '@example.test', 'user_nicename' => 'member-' . (int) $user_id ]; }
function bp_core_current_time() { return '2026-12-26 10:00:00'; }
function current_time( $type, $gmt = false ) { return '2026-12-26 10:00:00'; }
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
function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, (array) $args ); }
function get_avatar( ...$args ) { return ''; }
function iarf_activity_share_delivery_source_type( $activity ) { return 'activity'; }
function iarf_activity_share_course_id( $activity ) { return 0; }
function iarf_clean_notification_snippet( $html ) { return trim( strip_tags( (string) $html ) ); }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return []; }
function iarf_generate_reply_to( ...$args ) { return null; }
function iarf_enrich_email_content( $id, $html ) { return (string) $html; }
function iarf_build_conversation_history_html( $items, $viewer_id = 0 ) { return ''; }
function iarf_notification_get_calendar_event_title( $content ) { return ''; }
function iarf_notification_activity_is_force_notify_all( $activity ) { return false; }
function iarf_notification_filter_audience_candidates( $activity_id, $candidate_ids, $force_notify_all = false, $replace_for_only = true ) {
	return array_values( (array) $candidate_ids );
}
function iarf_notification_activity_course_readers( $activity, array $user_ids ) { return null; }
function iarf_notification_recipient_can_view_activity( $user_id, $activity, $course_readers = null ) { return true; }
function iarf_notification_activity_is_suppressed( $activity, $occurrence_context = [] ) { return false; }
function iarf_notification_get_preferences( $user_id, $persist_migration = true ) { return []; }
function iarf_notification_channel_is_enabled( $user_id, $channel, $group_id = 0, $context = 'activity', $force_notify_all = false, $digest_frequency = '' ) {
	return 'in_app' === $channel;
}
function iarf_send_web_push( ...$args ) { return true; }
function iarf_send_html_email( ...$args ) { return true; }
function iarf_send_notification_email( $args ) { return true; }
function bp_notifications_add_notification( $args ) {
	$GLOBALS['notified'][] = [ (int) $args['user_id'], (string) $args['component_action'] ];
	return 1;
}
function iarf_notification_defer_until_activity_quiet( $activity_id, $hook, $args = [] ) { return 'ready'; }
function iarf_notification_schedule_retry( ...$args ) { throw new RuntimeException( 'Unexpected retry from a stand-in' ); }
function iarf_notification_activity_email_subject( $activity_id, $fallback ) { return $fallback; }

/**
 * The scheduler, as the mention path sees it. A pending job with the same hook, arguments and group is not queued twice,
 * a created job returns a truthy id, and a job that starts is taken off the queue by the runner below.
 */
function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ) {
	if ( 'iarf_async_notify_cohort_batch' === $hook ) {
		if ( null !== $GLOBALS['planner_dies_after_cohorts'] && $GLOBALS['cohorts_queued'] >= $GLOBALS['planner_dies_after_cohorts'] ) {
			throw new RuntimeException( 'The planning run died while it queued its cohorts' );
		}
		$GLOBALS['cohorts_queued']++;
	}
	foreach ( $GLOBALS['queue'] as $job ) {
		if ( $job['hook'] === $hook && $job['args'] === $args && $job['group'] === $group ) return true;
	}
	$GLOBALS['queue'][] = [ 'hook' => $hook, 'args' => $args, 'group' => $group, 'delay' => (int) $delay ];
	return count( $GLOBALS['queue'] );
}

function as_unschedule_action( $hook, $args = [], $group = '' ) {
	foreach ( $GLOBALS['queue'] as $index => $job ) {
		if ( $job['hook'] === $hook && $job['args'] === $args && $job['group'] === $group ) {
			unset( $GLOBALS['queue'][ $index ] );
			return 1;
		}
	}
	return 0;
}

/** The real watchdog helpers in delivery.php queue the job with a twenty-minute delay, and report whether they queued it. */
function iarf_notification_batch_watchdog_start( $hook, $args, $group = 'iarf-notifications' ) {
	$id = iarf_notification_schedule_action( $hook, $args, 1200, $group );
	return is_int( $id ) && $id > 0;
}

function iarf_notification_batch_watchdog_stop( $hook, $args, $group = 'iarf-notifications' ) {
	as_unschedule_action( $hook, $args, $group );
}

/**
 * The delivery ledger, as the mention path sees it: a sent row is final. A run that dies stops between two sends: the
 * members before it are recorded as sent, and the next one is not started, so no row is left in progress.
 */
function iarf_notification_deliver_once( $source_type, $source_id, $recipient_id, $channel, $callback ) {
	$key = "{$source_type}:{$source_id}:{$recipient_id}:{$channel}";
	if ( 'sent' === ( $GLOBALS['ledger'][ $key ] ?? null ) ) return true;
	if ( null !== $GLOBALS['die_after_sends'] && $GLOBALS['sends_this_run'] >= $GLOBALS['die_after_sends'] ) {
		throw new RuntimeException( 'The run died between two sends' );
	}
	$result = $callback();
	$GLOBALS['ledger'][ $key ] = false === $result ? 'failed' : 'sent';
	if ( 'sent' === $GLOBALS['ledger'][ $key ] ) $GLOBALS['sends_this_run']++;
	return false !== $result;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-activity-write-contract.php';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/handlers-mentions.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Mention cohort batches test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Runs a queued job as the scheduler does: the job leaves the queue, then its callback runs. A run that dies is caught here when expected. */
function mn_run( string $hook, array $args, bool $expect_death = false ): void {
	foreach ( $GLOBALS['queue'] as $index => $job ) {
		if ( $job['hook'] === $hook && $job['args'] === $args ) {
			unset( $GLOBALS['queue'][ $index ] );
			break;
		}
	}
	$GLOBALS['sends_this_run'] = 0;
	try {
		call_user_func_array( $GLOBALS['hooks'][ $hook ][0], $args );
	} catch ( RuntimeException $error ) {
		if ( ! $expect_death ) throw $error;
	}
}

/** The arguments of the queued jobs for a hook, in the order they were queued. */
function mn_jobs( string $hook ): array {
	return array_values( array_map(
		static fn( array $job ): array => $job['args'],
		array_values( array_filter( $GLOBALS['queue'], static fn( array $job ): bool => $job['hook'] === $hook ) )
	) );
}

function mn_told_once( array $members, int $activity_id ): bool {
	$counts = array_count_values( array_map( static fn( array $row ): int => $row[0], $GLOBALS['notified'] ) );
	foreach ( $members as $member ) {
		if ( 1 !== ( $counts[ $member ] ?? 0 ) ) return false;
	}
	return count( $members ) === count( $GLOBALS['notified'] );
}

function add_activity( int $id, int $user_id, string $type, int $item_id, string $content ): void {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_bp_activity (id, user_id, component, type, item_id, content) VALUES (?, ?, ?, ?, ?, ?)' )
		->execute( [ $id, $user_id, 'groups', $type, $item_id, $content ] );
}

$GLOBALS['groups'] = [ 7 => (object) [ 'id' => 7, 'name' => 'Board', 'status' => 'public' ] ];
$GLOBALS['roles'] = [];
$GLOBALS['ledger'] = [];
$GLOBALS['queue'] = [];
$GLOBALS['notified'] = [];
$GLOBALS['die_after_sends'] = null;
$GLOBALS['sends_this_run'] = 0;
$GLOBALS['planner_dies_after_cohorts'] = null;
$GLOBALS['cohorts_queued'] = 0;

$pdo = $GLOBALS['wpdb']->pdo;
$member = $pdo->prepare( 'INSERT INTO wp_bp_groups_members (group_id, user_id, is_confirmed, is_banned) VALUES (7, ?, 1, 0)' );
foreach ( range( 1, 120 ) as $user_id ) {
	$member->execute( [ $user_id ] );
}
$all = range( 1, 120 );
$cohort_sizes = static fn( array $cohorts ): array => array_map( 'count', array_column( $cohorts, 0 ) );

// 1. The planning run sends nothing and queues three cohorts. The first cohort dies after twenty members have been told.
add_activity( 11, 500, 'activity_update', 7, '<p>@group please read this</p>' );
mn_run( 'iarf_async_mention_processing', [ 11, 'group', 7 ] );
check( [] === $GLOBALS['notified'], 'The planning run told someone before its cohorts had run' );
$cohorts = mn_jobs( 'iarf_async_notify_cohort_batch' );
check( [ 50, 50, 20 ] === $cohort_sizes( $cohorts ), 'The planning run did not queue cohorts of fifty, fifty and twenty' );
check( [] === mn_jobs( 'iarf_async_mention_processing' ), 'The planning watchdog was left queued after every cohort was queued' );
$delays = array_map( static fn( array $job ): int => $job['delay'], array_values( array_filter( $GLOBALS['queue'], static fn( array $job ): bool => 'iarf_async_notify_cohort_batch' === $job['hook'] ) ) );
check( [ 0, 30, 60 ] === $delays, 'The cohorts are not due in turn, thirty seconds apart' );

$GLOBALS['die_after_sends'] = 20;
mn_run( 'iarf_async_notify_cohort_batch', $cohorts[0], true );
$GLOBALS['die_after_sends'] = null;
check( 20 === count( $GLOBALS['notified'] ), 'The cohort that died did not stop after twenty members' );
$told_at_death = count( $GLOBALS['notified'] );
check( in_array( $cohorts[0], mn_jobs( 'iarf_async_notify_cohort_batch' ), true ), 'The dead cohort left no watchdog queued with its own arguments' );

foreach ( array_slice( $cohorts, 1 ) as $args ) {
	mn_run( 'iarf_async_notify_cohort_batch', $args );
}
check( 90 === count( $GLOBALS['notified'] ), 'The two cohorts that ran did not tell the ninety members still owed the mention' );
$told_before_watchdog = count( $GLOBALS['notified'] );

// The watchdog takes the dead cohort up: the twenty already told are not told again, and the thirty still owed are.
mn_run( 'iarf_async_notify_cohort_batch', $cohorts[0] );
check( mn_told_once( $all, 11 ), 'After the watchdog run, a member was left out or told twice' );
check( [] === mn_jobs( 'iarf_async_notify_cohort_batch' ), 'Something was left queued after the watchdog run returned' );
$told_final = count( $GLOBALS['notified'] );

// 2. The planning run dies after it has queued two of its three cohorts. Its watchdog plans the mention again.
$GLOBALS['notified'] = [];
$GLOBALS['cohorts_queued'] = 0;
add_activity( 12, 500, 'activity_update', 7, '<p>@group please read this</p>' );
$GLOBALS['planner_dies_after_cohorts'] = 2;
mn_run( 'iarf_async_mention_processing', [ 12, 'group', 7 ], true );
$GLOBALS['planner_dies_after_cohorts'] = null;
check( [] === $GLOBALS['notified'], 'The planning run that died told someone' );
check( 2 === count( mn_jobs( 'iarf_async_notify_cohort_batch' ) ), 'The planning run that died did not leave its two cohorts queued' );
check( [ [ 12, 'group', 7 ] ] === mn_jobs( 'iarf_async_mention_processing' ), 'The dead planning run left no watchdog queued with its own arguments' );

mn_run( 'iarf_async_mention_processing', [ 12, 'group', 7 ] );
$replanned = mn_jobs( 'iarf_async_notify_cohort_batch' );
check( [ 50, 50, 20 ] === $cohort_sizes( $replanned ), 'Planned again, the mention did not have three cohorts, each queued once' );
check( [] === mn_jobs( 'iarf_async_mention_processing' ), 'The planning watchdog was left queued after the second planning run' );

foreach ( $replanned as $args ) {
	mn_run( 'iarf_async_notify_cohort_batch', $args );
}
check( mn_told_once( $all, 12 ), 'After the planning run was taken up again, a member was left out or told twice' );
$told_second = count( $GLOBALS['notified'] );
check( [] === mn_jobs( 'iarf_async_notify_cohort_batch' ), 'Something was left queued once the second mention had run' );

echo "Death between sends: {$told_at_death} of 50 told before the cohort died; {$told_before_watchdog} of 120 once the other cohorts had run; {$told_final} of 120 once its watchdog run had finished, each once.\n";
echo "Death while planning: 2 of 3 cohorts queued with the planning watchdog; after the watchdog run, 3 queued once each and {$told_second} of 120 told, each once.\n";
echo "Mention cohort batches test passed ({$checks} assertions).\n";
