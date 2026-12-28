<?php
declare( strict_types = 1 );

/*
 * Ordinary requests read the version flags from the autoloaded option set, load no upgrade file
 * for a current version, and ask Action Scheduler about each recurring job once a day.
 * The counts cover four requests: three on one day and one on the next, for a site with a
 * persistent object cache and for a site without one.
 */

$upgrade_root = sys_get_temp_dir() . '/iarf-upgrade-' . bin2hex( random_bytes( 6 ) );
mkdir( $upgrade_root . '/wp-admin/includes', 0777, true );
file_put_contents( $upgrade_root . '/wp-admin/includes/upgrade.php', "<?php\n\$GLOBALS['upgrade_loads'] = (\$GLOBALS['upgrade_loads'] ?? 0) + 1;\nif ( ! function_exists( 'dbDelta' ) ) { function dbDelta( \$sql ) { return []; } }\n" );
define( 'ABSPATH', $upgrade_root . '/' );
define( 'DAY_IN_SECONDS', 86400 );
register_shutdown_function( static function () use ( $upgrade_root ): void {
    unlink( $upgrade_root . '/wp-admin/includes/upgrade.php' );
    rmdir( $upgrade_root . '/wp-admin/includes' );
    rmdir( $upgrade_root . '/wp-admin' );
    rmdir( $upgrade_root );
} );

$GLOBALS['stub'] = [
    'options'        => [],
    'autoload'       => [],
    'persistent'     => false,
    'sql_reads'      => 0,
    'hooks'          => [],
    'scheduled'      => [],
    'has_calls'      => 0,
    'schedule_calls' => 0,
];

// A read costs a query unless a persistent object cache answers it or the option is autoloaded.
function get_option( string $name, $default = false ) {
    $state = &$GLOBALS['stub'];
    if ( ! $state['persistent'] && empty( $state['autoload'][ $name ] ) ) {
        ++$state['sql_reads'];
    }
    return array_key_exists( $name, $state['options'] ) ? $state['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['stub']['options'][ $name ] = $value;
    if ( null !== $autoload ) {
        $GLOBALS['stub']['autoload'][ $name ] = (bool) $autoload;
    }
    return true;
}

function delete_option( string $name ): bool {
    unset( $GLOBALS['stub']['options'][ $name ], $GLOBALS['stub']['autoload'][ $name ] );
    return true;
}

function wp_set_option_autoload( string $name, bool $autoload ): bool {
    if ( ! array_key_exists( $name, $GLOBALS['stub']['options'] ) ) {
        return false;
    }
    $GLOBALS['stub']['autoload'][ $name ] = $autoload;
    return true;
}

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    if ( 'init' === $hook ) {
        $GLOBALS['stub']['hooks'][] = [ $priority, count( $GLOBALS['stub']['hooks'] ), $callback ];
    }
    return true;
}

function as_has_scheduled_action( string $hook, array $args = [], string $group = '' ): bool {
    ++$GLOBALS['stub']['has_calls'];
    return isset( $GLOBALS['stub']['scheduled'][ $group . '|' . $hook ] );
}

function as_schedule_recurring_action( int $timestamp, int $interval, string $hook, array $args = [], string $group = '', bool $unique = false ): int {
    ++$GLOBALS['stub']['schedule_calls'];
    $GLOBALS['stub']['scheduled'][ $group . '|' . $hook ] = true;
    return 1;
}

function iarf_network_equivalents_helper_ready(): bool {
    return true;
}

$inc = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $inc . 'class-schema-version.php';
require $inc . 'class-recurring-job-check.php';
require $inc . 'media-core.php';
require $inc . 'rewrites.php';
require $inc . 'notifications/delivery.php';
require $inc . 'integrations/class-webhook-event-store.php';
require $inc . 'integrations/class-email-reply-capability-store.php';
require $inc . 'lms/services/class-publication-service.php';
IARF_LMS_Publication_Service::register_hooks();
// Registered by iarf-network.php, which this test does not load.
add_action( 'init', 'iarf_network_maybe_flush_rewrite_rules', 20 );

// The versions are stored as they were before the upgrade, then the schema update switches the flags to autoload.
$flags = [
    'iarf_network_rewrite_rules_version'     => IARF_NETWORK_REWRITE_RULES_VERSION,
    'iarf_network_media_db_version'          => IARF_NETWORK_MEDIA_DB_VERSION,
    'iarf_notification_delivery_db_version'  => IARF_NOTIFICATION_DELIVERY_DB_VERSION,
    'iarf_webhook_event_db_version'          => IARF_WEBHOOK_EVENT_DB_VERSION,
    'iarf_email_reply_capability_db_version' => IARF_EMAIL_REPLY_CAPABILITY_DB_VERSION,
];
foreach ( $flags as $name => $value ) {
    update_option( $name, $value, false );
}
IARF_Schema_Version::autoload_options();

// Runs every init callback in priority order, as one request does.
function run_request(): void {
    $hooks = $GLOBALS['stub']['hooks'];
    usort( $hooks, static fn( array $a, array $b ): int => [ $a[0], $a[1] ] <=> [ $b[0], $b[1] ] );
    foreach ( $hooks as $hook ) {
        call_user_func( $hook[2] );
    }
}

function start_mode( bool $persistent ): void {
    $GLOBALS['stub']['persistent']     = $persistent;
    $GLOBALS['stub']['sql_reads']      = 0;
    $GLOBALS['stub']['has_calls']      = 0;
    $GLOBALS['stub']['schedule_calls'] = 0;
    $GLOBALS['stub']['scheduled']      = [];
    update_option( IARF_Recurring_Job_Check::OPTION, [], true );
    // Each mode starts as a fresh install, without the publication sweeper's stored interval.
    unset( $GLOBALS['stub']['options']['iarf_lms_sweeper_interval'] );
}

function age_checks_by_two_days(): void {
    $checked = $GLOBALS['stub']['options'][ IARF_Recurring_Job_Check::OPTION ] ?? [];
    foreach ( $checked as $job => $when ) {
        $checked[ $job ] = $when - 2 * DAY_IN_SECONDS;
    }
    update_option( IARF_Recurring_Job_Check::OPTION, $checked, true );
}

$measured = [];
foreach ( [ 'persistent cache' => true, 'no persistent cache' => false ] as $label => $persistent ) {
    start_mode( $persistent );
    run_request();
    run_request();
    run_request();
    age_checks_by_two_days();
    run_request();
    $measured[ $label ] = [
        'queries' => $GLOBALS['stub']['sql_reads'],
        'asked'   => $GLOBALS['stub']['has_calls'],
        'created' => $GLOBALS['stub']['schedule_calls'],
    ];
}

$failures = [];
$expect = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};
$expect( 0 === (int) ( $GLOBALS['upgrade_loads'] ?? 0 ), 'an ordinary request loaded upgrade.php although every stored version is current' );
foreach ( $measured as $label => $m ) {
    $expect( 0 === $m['queries'], "{$label}: version flags cost {$m['queries']} queries over four requests" );
    // Four jobs are asked on the second day. On the first day the publication sweeper is rescheduled when its
    // interval is first stored, so only three are asked there: 3 + 4 = 7.
    $expect( 7 === $m['asked'], "{$label}: Action Scheduler was asked {$m['asked']} times over four requests; expected 3 on the first day and 4 on the second" );
    $expect( 4 === $m['created'], "{$label}: schedules were created {$m['created']} times; expected four" );
}
if ( [] !== $failures ) {
    fwrite( STDERR, "Recurring job and version flag fast path failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Recurring job and version flag fast path passed.\n";
