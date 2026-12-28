<?php
declare( strict_types = 1 );

/*
 * The publication sweeper runs every ten minutes. The every-minute action it replaces is removed once, and
 * the stored interval keeps a later day from replacing the action again.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }

$GLOBALS['sweep'] = [ 'options' => [], 'scheduled' => [], 'unscheduled' => 0, 'has' => false ];

function get_option( $name, $default = false ) {
    return $GLOBALS['sweep']['options'][ $name ] ?? $default;
}
function update_option( $name, $value, $autoload = null ): bool {
    $GLOBALS['sweep']['options'][ $name ] = $value;
    return true;
}
function as_has_scheduled_action( $hook, $args = null, $group = '' ): bool {
    return $GLOBALS['sweep']['has'];
}
function as_schedule_recurring_action( $timestamp, $interval, $hook, $args = [], $group = '', $unique = false ) {
    $GLOBALS['sweep']['scheduled'][] = (int) $interval;
    $GLOBALS['sweep']['has'] = true;
    return 11;
}
function as_unschedule_all_actions( $hook, $args = [], $group = '' ) {
    ++$GLOBALS['sweep']['unscheduled'];
    $GLOBALS['sweep']['has'] = false;
}
function wp_next_scheduled( $hook ) {
    return false;
}
function wp_schedule_event( ...$args ) {
    return true;
}
function add_action( ...$args ): bool {
    return true;
}
function add_filter( ...$args ): bool {
    return true;
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $inc . 'class-recurring-job-check.php';
require $inc . 'lms/services/class-publication-service.php';

$failures = [];
$expect   = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

// A new day: the once-a-day question is asked again.
$next_day = static function (): void {
    $GLOBALS['sweep']['options']['iarf_recurring_jobs_checked'] = [];
};

// A site that already has the every-minute action.
$GLOBALS['sweep'] = [ 'options' => [], 'scheduled' => [], 'unscheduled' => 0, 'has' => true ];
IARF_LMS_Publication_Service::ensure_sweeper();
$expect( [ 600 ] === $GLOBALS['sweep']['scheduled'], 'the sweeper was not moved to ten minutes: scheduled ' . json_encode( $GLOBALS['sweep']['scheduled'] ) );
$expect( 1 === $GLOBALS['sweep']['unscheduled'], 'the every-minute action was not removed once: ' . $GLOBALS['sweep']['unscheduled'] . ' removals' );
$expect( 600 === (int) ( $GLOBALS['sweep']['options']['iarf_lms_sweeper_interval'] ?? 0 ), 'the one-time replacement was not recorded' );

IARF_LMS_Publication_Service::ensure_sweeper();
$next_day();
IARF_LMS_Publication_Service::ensure_sweeper();
$expect( [ 600 ] === $GLOBALS['sweep']['scheduled'] && 1 === $GLOBALS['sweep']['unscheduled'], 'a later day scheduled or removed the sweeper again' );

// A new site with nothing scheduled.
$GLOBALS['sweep'] = [ 'options' => [], 'scheduled' => [], 'unscheduled' => 0, 'has' => false ];
IARF_LMS_Publication_Service::ensure_sweeper();
$expect( [ 600 ] === $GLOBALS['sweep']['scheduled'], 'a new site did not schedule the sweeper every ten minutes: ' . json_encode( $GLOBALS['sweep']['scheduled'] ) );

if ( [] !== $failures ) {
    fwrite( STDERR, "Publication sweeper interval failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Publication sweeper interval passed.\n";
