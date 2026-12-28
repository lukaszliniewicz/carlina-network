<?php

declare( strict_types = 1 );

// Switching the plugin off clears this plugin's recurring jobs and its rewrite rules, and keeps its data. Its single and
// async jobs stay, and so do the jobs of other plugins and of hooks whose callbacks lie in vendor/ (Action Scheduler's
// queue runner). Switching it on again asks every recurring job once more.

$root   = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';
define( 'ABSPATH', $plugin . '/' );
define( 'DAY_IN_SECONDS', 86400 );
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

$GLOBALS['deactivation_test'] = array(
	'cron'     => array(), // timestamp => hook => key => array( 'schedule', 'args', 'interval' ), as _get_cron_array() keeps it.
	'actions'  => array(), // action ID => array( 'hook', 'status', 'recurring' ), as the Action Scheduler store keeps it.
	'flushes'  => 0,
	'options'  => array(),
	'failures' => array(),
);

function deactivation_test_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		$GLOBALS['deactivation_test']['failures'][] = $message;
	}
}

function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
function trailingslashit( string $value ): string { return rtrim( $value, '/\\' ) . '/'; }
function flush_rewrite_rules( bool $hard = true ): void { $GLOBALS['deactivation_test']['flushes']++; }
function get_option( string $name, $default = false ) { return $GLOBALS['deactivation_test']['options'][ $name ] ?? $default; }
function update_option( string $name, $value, $autoload = null ): bool {
	$GLOBALS['deactivation_test']['options'][ $name ] = $value;
	return true;
}

// WP-Cron, as WordPress keeps it.
function deactivation_test_key( array $args ): string { return md5( serialize( $args ) ); }
function _get_cron_array(): array { return $GLOBALS['deactivation_test']['cron'] + array( 'version' => 2 ); }
function wp_unschedule_event( int $timestamp, string $hook, array $args = array(), bool $wp_error = false ): bool {
	unset( $GLOBALS['deactivation_test']['cron'][ $timestamp ][ $hook ][ deactivation_test_key( $args ) ] );
	return true;
}
// The present code calls this one. It removes every event of the hook, single events included.
function wp_unschedule_hook( string $hook, bool $wp_error = false ): int {
	$removed = 0;
	foreach ( $GLOBALS['deactivation_test']['cron'] as $timestamp => $hooks ) {
		$removed += count( $hooks[ $hook ] ?? array() );
		unset( $GLOBALS['deactivation_test']['cron'][ $timestamp ][ $hook ] );
	}
	return $removed;
}
function deactivation_test_add_cron( int $timestamp, string $hook, $schedule, array $args = array() ): void {
	$GLOBALS['deactivation_test']['cron'][ $timestamp ][ $hook ][ deactivation_test_key( $args ) ] = array(
		'schedule' => $schedule,
		'args'     => $args,
		'interval' => false === $schedule ? 0 : 3600,
	);
}
function deactivation_test_has_cron( int $timestamp, string $hook, array $args = array() ): bool {
	return isset( $GLOBALS['deactivation_test']['cron'][ $timestamp ][ $hook ][ deactivation_test_key( $args ) ] );
}

// Action Scheduler, reduced to the calls the deactivation makes.
final class Deactivation_Test_Schedule {
	public function __construct( private bool $recurring ) {}
	public function is_recurring(): bool { return $this->recurring; }
}
final class Deactivation_Test_Action {
	public function __construct( private Deactivation_Test_Schedule $schedule ) {}
	public function get_schedule(): Deactivation_Test_Schedule { return $this->schedule; }
}
final class Deactivation_Test_Store {
	public function fetch_action( int $action_id ): Deactivation_Test_Action {
		$row = $GLOBALS['deactivation_test']['actions'][ $action_id ] ?? array( 'recurring' => false );
		return new Deactivation_Test_Action( new Deactivation_Test_Schedule( (bool) $row['recurring'] ) );
	}
	public function cancel_action( int $action_id ): void {
		$GLOBALS['deactivation_test']['actions'][ $action_id ]['status'] = 'canceled';
	}
}
final class ActionScheduler {
	public static function store(): Deactivation_Test_Store { return new Deactivation_Test_Store(); }
}
function deactivation_test_pending_ids( ?string $hook ): array {
	$ids = array();
	foreach ( $GLOBALS['deactivation_test']['actions'] as $id => $row ) {
		if ( 'pending' === $row['status'] && ( null === $hook || $hook === $row['hook'] ) ) {
			$ids[] = $id;
		}
	}
	sort( $ids );
	return $ids;
}
// The list function, for the arguments the deactivation sends. It answers IDs, in pages.
function as_get_scheduled_actions( array $args = array(), $return_format = 'OBJECT' ): array {
	deactivation_test_check( 'ids' === $return_format && 'action_id' === ( $args['orderby'] ?? '' ) && 'ASC' === ( $args['order'] ?? '' ), 'the pages of actions are read as IDs in ID order' );
	$per_page = (int) ( $args['per_page'] ?? 5 );
	return array_slice( deactivation_test_pending_ids( $args['hook'] ?? null ), (int) ( $args['offset'] ?? 0 ), $per_page > 0 ? $per_page : null );
}
// The present code calls this one. It cancels every pending action of the hook, single actions included.
function as_unschedule_all_actions( string $hook, array $args = array(), string $group = '' ): void {
	foreach ( deactivation_test_pending_ids( $hook ) as $id ) {
		$GLOBALS['deactivation_test']['actions'][ $id ]['status'] = 'canceled';
	}
}
function deactivation_test_store_action( int $id, string $hook, bool $recurring ): void {
	$GLOBALS['deactivation_test']['actions'][ $id ] = array( 'hook' => $hook, 'status' => 'pending', 'recurring' => $recurring );
}

require_once $plugin . '/inc/class-recurring-job-check.php';
require_once $plugin . '/vendor/composer/ClassLoader.php';
if ( is_readable( $plugin . '/inc/lifecycle.php' ) ) {
	require_once $plugin . '/inc/lifecycle.php';
}
if ( ! function_exists( 'iarf_network_deactivate' ) ) {
	fwrite( STDERR, "Plugin deactivation test failed: switching the plugin off has a routine that clears its jobs and rewrite rules\n" );
	exit( 1 );
}

// Who registered each callback: this plugin (inc/), another plugin (the closure below lives in tests/), or a library in vendor/.
$ours     = array( 'IARF_Recurring_Job_Check', 'forget_all' );
$foreign  = static function (): void {};
$vendor   = array( 'Composer\\Autoload\\ClassLoader', 'getRegisteredLoaders' );
$callback = static fn( $function ): array => array( 'function' => $function, 'accepted_args' => 1 );
$GLOBALS['wp_filter'] = array(
	'iarf_probe_job'             => (object) array( 'callbacks' => array( 10 => array( $callback( $ours ) ) ) ),
	'iarf_paged_job'             => (object) array( 'callbacks' => array( 10 => array( $callback( $ours ) ) ) ),
	'iarf_shared_job'            => (object) array( 'callbacks' => array( 10 => array( $callback( $ours ), $callback( $foreign ) ) ) ),
	'foreign_job'                => (object) array( 'callbacks' => array( 10 => array( $callback( $foreign ) ) ) ),
	'action_scheduler_run_queue' => (object) array( 'callbacks' => array( 10 => array( $callback( $vendor ) ) ) ),
	'wp_footer'                  => (object) array( 'callbacks' => array( 10 => array( $callback( 'wp_print_footer_scripts' ), $callback( $ours ) ) ) ),
);

$now = 1800000000;
deactivation_test_add_cron( $now + 100, 'iarf_probe_job', 'hourly' );                                   // this plugin, recurring
deactivation_test_add_cron( $now + 200, 'iarf_probe_job', false, array( 'member' => 7 ) );              // this plugin, single
deactivation_test_add_cron( $now + 300, 'iarf_shared_job', 'hourly' );                                  // a hook another plugin also listens to
deactivation_test_add_cron( $now + 400, 'foreign_job', 'daily' );                                       // another plugin, recurring
deactivation_test_add_cron( $now + 500, 'foreign_job', false, array( 'id' => 9 ) );                     // another plugin, single
deactivation_test_add_cron( $now + 600, 'action_scheduler_run_queue', 'every_minute', array( 'WP Cron' ) ); // a callback in vendor/

deactivation_test_store_action( 1, 'iarf_probe_job', true );                 // this plugin, recurring
deactivation_test_store_action( 2, 'iarf_probe_job', false );                // this plugin, single
deactivation_test_store_action( 5, 'iarf_probe_job', false );                // this plugin, async (single, due now)
deactivation_test_store_action( 3, 'foreign_job', true );                    // another plugin, recurring
deactivation_test_store_action( 4, 'action_scheduler_run_queue', true );     // a callback in vendor/
for ( $id = 100; $id < 220; $id++ ) {                                        // 120 recurring actions: two pages of 100
	deactivation_test_store_action( $id, 'iarf_paged_job', true );
}
deactivation_test_store_action( 150, 'iarf_paged_job', false );              // a single action in the middle of the pages

// Rewrite rules: the plugin's app, PWA, and calendar event rules go; a page rule and a foreign rule stay.
$GLOBALS['wp_rewrite'] = new class {
	public array $extra_rules_top = array(
		'^network/?$'                => 'index.php?iarf_network_app=1',
		'^page-5/?$'                 => 'index.php?page_id=5',
		'^calendar/event/([^/]+)/?$' => 'index.php?post_type=iarf_event&name=$matches[1]&iarf_cal_event=$matches[1]',
	);
	public array $extra_rules     = array(
		'^service-worker\.js$' => 'index.php?iarf_pwa_sw=1',
		'^other/?$'            => 'index.php?other_var=1',
	);
};
$GLOBALS['deactivation_test']['options']['iarf_members_data'] = 'kept';

iarf_network_deactivate();

deactivation_test_check( ! deactivation_test_has_cron( $now + 100, 'iarf_probe_job' ), 'a recurring WP-Cron event of this plugin is cleared' );
deactivation_test_check( deactivation_test_has_cron( $now + 200, 'iarf_probe_job', array( 'member' => 7 ) ), 'a single WP-Cron event of this plugin stays where it is' );
deactivation_test_check( deactivation_test_has_cron( $now + 300, 'iarf_shared_job' ), 'a WP-Cron event of a hook that other code also listens to stays' );
deactivation_test_check( deactivation_test_has_cron( $now + 400, 'foreign_job' ) && deactivation_test_has_cron( $now + 500, 'foreign_job', array( 'id' => 9 ) ), 'the WP-Cron events of another plugin stay' );
deactivation_test_check( deactivation_test_has_cron( $now + 600, 'action_scheduler_run_queue', array( 'WP Cron' ) ), "Action Scheduler's WP-Cron event, whose callback lies in vendor/, stays" );
$status = static fn( int $id ): string => $GLOBALS['deactivation_test']['actions'][ $id ]['status'];
deactivation_test_check( 'canceled' === $status( 1 ), 'a recurring Action Scheduler action of this plugin is cancelled' );
deactivation_test_check( 'pending' === $status( 2 ), 'a single Action Scheduler action of this plugin stays pending' );
deactivation_test_check( 'pending' === $status( 5 ), 'an async Action Scheduler action of this plugin stays pending' );
deactivation_test_check( 'pending' === $status( 3 ), 'an Action Scheduler action of another plugin stays pending' );
deactivation_test_check( 'pending' === $status( 4 ), 'an Action Scheduler action on a hook whose callback lies in vendor/ stays pending' );
deactivation_test_check( array( 150 ) === deactivation_test_pending_ids( 'iarf_paged_job' ), 'the recurring actions of this plugin are cancelled across two pages, and its single action stays pending' );
deactivation_test_check( array( '^page-5/?$' ) === array_keys( $GLOBALS['wp_rewrite']->extra_rules_top ), 'the plugin rewrite rules at the top are removed, and a page rule stays' );
deactivation_test_check( array( '^other/?$' ) === array_keys( $GLOBALS['wp_rewrite']->extra_rules ), 'the plugin rewrite rules are removed, and a foreign rule stays' );
deactivation_test_check( 1 === $GLOBALS['deactivation_test']['flushes'], 'the remaining rules are written once' );
deactivation_test_check(
	array( 'iarf_members_data' ) === array_keys( $GLOBALS['deactivation_test']['options'] ) && 'kept' === $GLOBALS['deactivation_test']['options']['iarf_members_data'],
	'switching the plugin off keeps its stored data'
);

// Switching on again: activation forgets when each job was last asked, so every job is asked on the next request.
IARF_Recurring_Job_Check::mark( 'iarf_probe_job' );
deactivation_test_check( IARF_Recurring_Job_Check::fresh( 'iarf_probe_job' ), 'a job asked today is not asked again' );
IARF_Recurring_Job_Check::forget_all();
deactivation_test_check( ! IARF_Recurring_Job_Check::fresh( 'iarf_probe_job' ), 'switching the plugin on again asks every recurring job again' );

$failures = $GLOBALS['deactivation_test']['failures'];
foreach ( $failures as $failure ) {
	fwrite( STDERR, "Plugin deactivation test failed: {$failure}\n" );
}
if ( array() !== $failures ) {
	exit( 1 );
}
echo "Plugin deactivation test passed.\n";
