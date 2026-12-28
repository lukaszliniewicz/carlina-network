<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['rewrite_activation_rules'] = [];
$GLOBALS['rewrite_activation_flushes'] = [];
$GLOBALS['rewrite_activation_events'] = [];
$GLOBALS['rewrite_activation_installs'] = [];

function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }
function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool { return true; }
function add_rewrite_rule( string $pattern, string $target, string $position ): void {
    $GLOBALS['rewrite_activation_rules'][] = [ $pattern, $target, $position ];
    $GLOBALS['rewrite_activation_events'][] = 'rule';
}

function flush_rewrite_rules( bool $hard = true ): void {
    $GLOBALS['rewrite_activation_flushes'][] = [
        'hard' => $hard,
        'rules' => $GLOBALS['rewrite_activation_rules'],
    ];
    $GLOBALS['rewrite_activation_events'][] = 'flush';
}

function rewrite_activation_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Rewrite activation test failed: {$message}\n" );
        exit( 1 );
    }
}

function rewrite_activation_reset(): void {
    $GLOBALS['rewrite_activation_rules'] = [];
    $GLOBALS['rewrite_activation_flushes'] = [];
    $GLOBALS['rewrite_activation_events'] = [];
}

// Real activation autoloads this class through IARF_Plugin_Loader.
class IARF_Schema_Installers {
    public const OPTION = 'iarf_network_schema_version';
    public static function run( string $trigger ): array {
        $GLOBALS['rewrite_activation_installs'][] = $trigger;
        return [];
    }
}

class IARF_Setup_Page {
    public const OFFERED = 'iarf_network_setup_offered';
}
function get_option( string $name, $default = false ) { return $GLOBALS['rewrite_activation_options'][ $name ] ?? $default; }
function add_option( string $name, $value ): bool { $GLOBALS['rewrite_activation_options'][ $name ] ??= $value; return true; }

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

// Activation clears the recurring job map through update_option(); this test does not read it.
function update_option( string $name, $value, $autoload = null ): bool {
    return true;
}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-recurring-job-check.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/rewrites.php';

$expected = [
    [ '^network(?:/(.*))?$', 'index.php?iarf_network_app=1', 'top' ],
    [ '^register(?:/(.*))?$', 'index.php?iarf_network_app=1', 'top' ],
    [ '^service-worker\\.js$', 'index.php?iarf_pwa_sw=1', 'top' ],
    [ '^manifest\\.webmanifest$', 'index.php?iarf_pwa_manifest=1', 'top' ],
];

rewrite_activation_assert( ! class_exists( 'IARF_Events_Module' ), 'absent-Events case is not isolated' );
iarf_network_register_rewrite_rules();
rewrite_activation_assert( $GLOBALS['rewrite_activation_rules'] === $expected, 'normal init rule mapping changed' );
rewrite_activation_assert( $GLOBALS['rewrite_activation_flushes'] === [], 'normal init flushed rewrite rules' );

// WordPress calls activation after init. Clear the in-memory rules to prove
// activation itself restores the complete rule set before persistence.
rewrite_activation_reset();
iarf_network_activate();
rewrite_activation_assert( '1' === get_option( IARF_Setup_Page::OFFERED ), 'a new site is not offered the setup page' );
$GLOBALS['rewrite_activation_options'] = [ IARF_Schema_Installers::OPTION => '1.0.0' ];
rewrite_activation_assert( [ 'activate' ] === $GLOBALS['rewrite_activation_installs'], 'activation does not run the table installers once' );
rewrite_activation_assert( $GLOBALS['rewrite_activation_rules'] === $expected, 'activation did not register all core rules without Events' );
rewrite_activation_assert(
    $GLOBALS['rewrite_activation_flushes'] === [ [ 'hard' => false, 'rules' => $expected ] ],
    'activation did not perform one soft flush after core rule registration without Events'
);
rewrite_activation_assert(
    $GLOBALS['rewrite_activation_events'] === [ 'rule', 'rule', 'rule', 'rule', 'flush' ],
    'flush order changed without Events'
);

// A loaded but disabled Calendar returns from activate without flushing.
if ( ! class_exists( 'IARF_Events_Module' ) ) {
    class IARF_Events_Module {
        public static function activate(): void {
            $GLOBALS['rewrite_activation_events'][] = 'events_activate_disabled';
        }
    }
}

rewrite_activation_reset();
iarf_network_activate();
rewrite_activation_assert( $GLOBALS['rewrite_activation_rules'] === $expected, 'disabled Events changed core rule mapping' );
rewrite_activation_assert(
    $GLOBALS['rewrite_activation_flushes'] === [ [ 'hard' => false, 'rules' => $expected ] ],
    'activation did not perform the final soft flush with disabled Events'
);
rewrite_activation_assert(
    $GLOBALS['rewrite_activation_events'] === [ 'rule', 'rule', 'rule', 'rule', 'events_activate_disabled', 'flush' ],
    'final flush did not follow the disabled Events activation'
);

rewrite_activation_assert( false === get_option( IARF_Setup_Page::OFFERED ), 'a site that has the tables is offered the setup page again' );

echo "Rewrite activation test passed.\n";
