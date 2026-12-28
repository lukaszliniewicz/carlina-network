<?php
/**
 * A digest run reaches every member, including when a chunk stops part way. A full chunk queues the next one
 * before it works on its members. A chunk the time budget stops hands the rest on from the last member it
 * finished, and a chunk the run no longer expects does nothing. Runs the real chunk logic and the real digest
 * payload over a SQLite user table; the scheduler, the options and the mail are stand-ins.
 */
declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'WEEK_IN_SECONDS', 604800 );

final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

final class DigestRunDB {
	public string $prefix = 'wp_';
	public string $users = 'wp_users';
	public string $last_error = '';
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->exec( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, user_email TEXT NOT NULL)' );
	}

	public function prepare( string $sql, ...$args ): string {
		$index = 0;
		return (string) preg_replace_callback( '/%[ds]/', function ( array $match ) use ( $args, &$index ) {
			$value = $args[ $index++ ] ?? null;
			return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
		}, $sql );
	}

	public function get_col( string $sql ): array {
		return array_map( 'intval', $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN ) );
	}

	public function get_results( ...$args ): array {
		return [];
	}

	public function get_var( ...$args ) {
		return null;
	}

	public function get_row( ...$args ) {
		return null;
	}
}

$GLOBALS['wpdb'] = new DigestRunDB();
$GLOBALS['options'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['scheduled'] = [];
$GLOBALS['visited'] = [];
$GLOBALS['job_visits'] = [];
$GLOBALS['successor_queued_at_first_visit'] = null;

function add_action( ...$args ): bool {
	return true;
}

function add_filter( ...$args ): bool {
	return true;
}

function apply_filters( $hook, $value, ...$args ) {
	return array_key_exists( $hook, $GLOBALS['filters'] ) ? $GLOBALS['filters'][ $hook ] : $value;
}

function get_option( $key, $default = false ) {
	return $GLOBALS['options'][ $key ] ?? $default;
}

function add_option( $key, $value, $deprecated = '', $autoload = null ): bool {
	if ( array_key_exists( $key, $GLOBALS['options'] ) ) return false;
	$GLOBALS['options'][ $key ] = $value;
	return true;
}

/**
 * Stops the chunk that is working when its progress record for the named member is written: the record is kept,
 * and nothing after it in that chunk runs, as when a process is cut short.
 */
function update_option( $key, $value, $autoload = null ): bool {
	$GLOBALS['options'][ $key ] = $value;
	if ( is_array( $value ) && str_starts_with( (string) $key, 'iarf_digest_progress_' ) && ( $value['user_id'] ?? null ) === ( $GLOBALS['stop_after_member'] ?? null ) ) {
		$GLOBALS['stop_after_member'] = null;
		throw new RuntimeException( 'The chunk stopped after the member whose progress was just recorded.' );
	}
	return true;
}

function delete_option( $key ): bool {
	unset( $GLOBALS['options'][ $key ] );
	return true;
}

function sanitize_key( $value ): string {
	return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}

function sanitize_text_field( $value ): string {
	return trim( strip_tags( (string) $value ) );
}

function get_current_user_id(): int {
	return 0;
}

function wp_set_current_user( $id ) {
	return (object) [ 'ID' => (int) $id ];
}

/** Each member the run works on passes through here first, in the real payload builder. */
function get_userdata( $user_id ) {
	$user_id = (int) $user_id;
	$GLOBALS['visited'][] = $user_id;
	if ( null === $GLOBALS['successor_queued_at_first_visit'] ) {
		$GLOBALS['successor_queued_at_first_visit'] = false;
		foreach ( $GLOBALS['scheduled'] as [ $hook, $args ] ) {
			if ( 'iarf_process_digest_chunk' === $hook && 50 === (int) ( $args[0] ?? -1 ) ) {
				$GLOBALS['successor_queued_at_first_visit'] = true;
			}
		}
	}
	return (object) [ 'ID' => $user_id, 'user_email' => "member{$user_id}@example.test" ];
}

function iarf_user_is_approved( $user_id ): bool {
	return true;
}

/** No section is due for any member, so the run reaches each one without mail. */
function iarf_notification_get_preferences( $user_id, $migrate = true ) {
	return [
		'network_digest_frequency' => 'never',
		'messages' => [ 'email_frequency' => 'never' ],
		'email_frequency' => 'none',
		'groups' => [],
		'courses' => [],
	];
}

function iarf_notification_schedule_action( $hook, $args, $delay = 0, $group = 'iarf-notifications' ) {
	$GLOBALS['scheduled'][] = [ $hook, $args, $delay ];
	return true;
}

function iarf_notification_schedule_retry( $hook, $args, $attempt = 0 ) {
	$GLOBALS['scheduled'][] = [ $hook, $args, $attempt ];
	return true;
}

function get_locale(): string {
	return 'en_US';
}

function is_locale_switched(): bool {
	return false;
}

function switch_to_locale( $locale ): bool {
	return true;
}

function restore_previous_locale(): bool {
	return true;
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	return '';
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/notifications/digests.php';

$checks = 0;
function check( bool $condition, string $message ): void {
	global $checks;
	$checks++;
	if ( ! $condition ) {
		fwrite( STDERR, "Digest run chunks test failed: {$message}\n" );
		exit( 1 );
	}
}

/** Runs queued chunk jobs in order, as the scheduler does, and records how many members each one reached. */
function digest_run_drain(): void {
	while ( $GLOBALS['scheduled'] ) {
		[ $hook, $args ] = array_shift( $GLOBALS['scheduled'] );
		$before = count( $GLOBALS['visited'] );
		if ( 'iarf_process_digest_chunk' === $hook || 'iarf_async_digest_chunk_retry' === $hook ) {
			iarf_process_digest_chunk_logic( ...$args );
		}
		$GLOBALS['job_visits'][] = count( $GLOBALS['visited'] ) - $before;
	}
}

function digest_run_reset(): void {
	$GLOBALS['options'] = [];
	$GLOBALS['scheduled'] = [];
	$GLOBALS['visited'] = [];
	$GLOBALS['job_visits'] = [];
}

$pdo = $GLOBALS['wpdb']->pdo;
$insert = $pdo->prepare( 'INSERT INTO wp_users (ID, user_email) VALUES (?, ?)' );
foreach ( range( 1, 120 ) as $user_id ) {
	$insert->execute( [ $user_id, "member{$user_id}@example.test" ] );
}
$run_option = iarf_digest_run_option_name( 'daily' );

// 1. A full chunk queues the next one before it works on its first member, and the whole run reaches everyone.
$GLOBALS['filters']['iarf_digest_chunk_time_budget'] = 1000;
iarf_trigger_digest_batch( 'daily' );
digest_run_drain();
check( true === $GLOBALS['successor_queued_at_first_visit'], 'The next chunk was not queued before the first member of a full chunk was worked' );
check( range( 1, 120 ) === $GLOBALS['visited'], 'A run without a time budget did not reach every member once, in order' );
check( ! isset( $GLOBALS['options'][ $run_option ] ), 'The run was not released after its last member' );

// 2. With no time budget each chunk finishes one member and hands the rest on. Nobody is missed or repeated,
// and the chunks queued ahead of each handover do nothing.
digest_run_reset();
$GLOBALS['filters']['iarf_digest_chunk_time_budget'] = 0;
iarf_trigger_digest_batch( 'daily' );
digest_run_drain();
check( range( 1, 120 ) === $GLOBALS['visited'], 'A chunk stopped by its time budget did not hand the run on from the last member it finished' );
check( in_array( 0, $GLOBALS['job_visits'], true ), 'The chunk queued ahead of a handover did not stand down' );
check( ! isset( $GLOBALS['options'][ $run_option ] ), 'The run was not released after a run with handovers' );

// 3. A chunk that died after its third member left the run's cursor at its end. The chunk queued ahead of it
// resumes after the third member, so the fourth onwards is reached.
digest_run_reset();
$GLOBALS['filters']['iarf_digest_chunk_time_budget'] = 1000;
iarf_trigger_digest_batch( 'daily' );
$run_timestamp = (int) $GLOBALS['options'][ $run_option ]['run_timestamp'];
$GLOBALS['scheduled'] = [];
foreach ( [ 1, 2, 3 ] as $finished_member ) {
	iarf_digest_record_progress( 'daily', $run_timestamp, $finished_member );
}
iarf_digest_set_next_cursor( 'daily', $run_timestamp, 60 );
iarf_process_digest_chunk_logic( 50, 'daily', $run_timestamp, 0 );
check( [] === $GLOBALS['visited'], 'A chunk the run no longer expects still worked on members' );
iarf_digest_set_next_cursor( 'daily', $run_timestamp, 50 );
iarf_notification_schedule_action( 'iarf_process_digest_chunk', [ 50, 'daily', $run_timestamp, 0 ] );
digest_run_drain();
check( array_slice( $GLOBALS['visited'], 0, 50 ) === range( 4, 53 ), 'The chunk queued ahead of a dead chunk did not resume after its last finished member' );
check( range( 4, 120 ) === $GLOBALS['visited'], 'A run resumed after a dead chunk did not reach every member after its last finished one, once' );
check( ! isset( $GLOBALS['options'][ $run_option ] ), 'The run resumed after a dead chunk was not released' );

// 4. The last chunk of a short run stops after its fourth member. The chunk queued ahead of it resumes after
// that member, serves the rest and releases the run.
digest_run_reset();
$pdo->exec( 'DELETE FROM wp_users WHERE ID > 10' );
$GLOBALS['filters']['iarf_digest_chunk_time_budget'] = 1000;
iarf_trigger_digest_batch( 'daily' );
$first_chunk_args = array_shift( $GLOBALS['scheduled'] )[1];
$GLOBALS['stop_after_member'] = 4;
try {
	iarf_process_digest_chunk_logic( ...$first_chunk_args );
} catch ( RuntimeException $stopped ) {
	check( 'The chunk stopped after the member whose progress was just recorded.' === $stopped->getMessage(), 'The first chunk stopped for a reason other than the stop under test' );
}
check( [ 1, 2, 3, 4 ] === $GLOBALS['visited'], 'The first chunk did not work its first four members before it stopped' );
digest_run_drain();
check( range( 1, 10 ) === $GLOBALS['visited'], 'A run whose first chunk stopped after member 4 did not reach members 5 to 10' );
check( ! isset( $GLOBALS['options'][ $run_option ] ), 'A run whose first chunk stopped after member 4 was not released' );

// 5. The same ten members with nothing stopped: each is reached once, in order, the run is released, and the chunk
// queued ahead of the last chunk finds the run released and does nothing.
digest_run_reset();
iarf_trigger_digest_batch( 'daily' );
digest_run_drain();
check( range( 1, 10 ) === $GLOBALS['visited'], 'A run of ten members did not reach each member once, in order' );
check( in_array( 0, $GLOBALS['job_visits'], true ), 'The chunk queued ahead of the last chunk did not stand down once the run was released' );
check( ! isset( $GLOBALS['options'][ $run_option ] ), 'A run of ten members was not released' );

echo "Digest run chunks test passed ({$checks} assertions).\n";
