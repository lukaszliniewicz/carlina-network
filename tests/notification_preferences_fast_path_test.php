<?php
declare( strict_types = 1 );

/*
 * A site whose notification preference migration has finished reads its stored version on each
 * ordinary request at no query cost. The version is stored by the earlier code without autoload, and
 * the schema update switches it to autoload, as it does for the other version flags.
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

$GLOBALS['prefs_stub'] = [ 'options' => [], 'autoload' => [], 'persistent' => false, 'reads' => 0 ];

// A read costs a query unless a persistent object cache answers it or the option is autoloaded.
function get_option( string $name, $default = false ) {
    $state = &$GLOBALS['prefs_stub'];
    if ( ! $state['persistent'] && empty( $state['autoload'][ $name ] ) ) {
        ++$state['reads'];
    }
    return array_key_exists( $name, $state['options'] ) ? $state['options'][ $name ] : $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
    $GLOBALS['prefs_stub']['options'][ $name ] = $value;
    if ( null !== $autoload ) {
        $GLOBALS['prefs_stub']['autoload'][ $name ] = (bool) $autoload;
    }
    return true;
}

function delete_option( string $name ): bool {
    unset( $GLOBALS['prefs_stub']['options'][ $name ], $GLOBALS['prefs_stub']['autoload'][ $name ] );
    return true;
}

function wp_set_option_autoload( string $name, bool $autoload ): bool {
    if ( ! array_key_exists( $name, $GLOBALS['prefs_stub']['options'] ) ) {
        return false;
    }
    $GLOBALS['prefs_stub']['autoload'][ $name ] = $autoload;
    return true;
}

function add_action( ...$args ): bool {
    return true;
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/';
require $root . 'class-schema-version.php';
require $root . 'notifications/preferences.php';

$failures = [];
$expect   = static function ( bool $ok, string $message ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

$measured = [];
foreach ( [ 'persistent cache' => true, 'no persistent cache' => false ] as $label => $persistent ) {
    // Stored as the earlier code stored it, then the schema update runs.
    $GLOBALS['prefs_stub'] = [
        'options'    => [ 'iarf_notification_preferences_version' => IARF_NOTIFICATION_PREFERENCES_VERSION ],
        'autoload'   => [ 'iarf_notification_preferences_version' => false ],
        'persistent' => $persistent,
        'reads'      => 0,
    ];
    IARF_Schema_Version::autoload_options();
    // The switch runs once, on the upgrade; only the ordinary requests are counted.
    $GLOBALS['prefs_stub']['reads'] = 0;
    for ( $i = 0; $i < 4; $i++ ) {
        iarf_notification_schedule_preferences_migration();
    }
    $measured[ $label ] = $GLOBALS['prefs_stub']['reads'];
    $expect( 0 === $measured[ $label ], "{$label}: reading the finished preference version cost {$measured[ $label ]} queries over four requests" );
}

if ( [] !== $failures ) {
    fwrite( STDERR, "Notification preference fast path failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Notification preference fast path passed.\n";
