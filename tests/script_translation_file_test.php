<?php
/**
 * Network script catalogues are served as versioned files, not inline.
 *
 * Core printed each script's whole catalogue into the page (370 KB for the app
 * on a German Network page). inc/localisation.php links to the compiled file
 * instead and tells core there is nothing left to inline for that handle.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

if ( ! class_exists( '_WP_Dependency' ) ) {
    class _WP_Dependency {
        public array $deps = [];
        public string $src = '';
        public string $ver = '';
        public bool $footer = false;
    }
}

$GLOBALS['stl_locale']     = 'xx_TEST';
$GLOBALS['stl_registered'] = [];
$GLOBALS['stl_filters']    = [];

function iarf_locale_selected_v1(): string {
    return (string) $GLOBALS['stl_locale'];
}
function wp_script_is( string $handle, string $list = 'enqueued' ): bool {
    return isset( $GLOBALS['stl_registered'][ $handle ] );
}
function wp_scripts(): object {
    return new class() {
        public function query( string $handle, string $list ) {
            return $GLOBALS['stl_registered'][ $handle ] ?? false;
        }
    };
}
function wp_register_script( string $handle, string $src, array $deps = [], string $ver = '', bool $footer = false ): bool {
    $dependency         = new _WP_Dependency();
    $dependency->deps   = $deps;
    $dependency->src    = $src;
    $dependency->ver    = $ver;
    $dependency->footer = $footer;
    $GLOBALS['stl_registered'][ $handle ] = $dependency;
    return true;
}
function wp_set_script_translations( string $handle, string $domain, string $path ): bool {
    return true;
}
function plugins_url( string $path, string $plugin ): string {
    return 'https://example.test/wp-content/plugins/' . basename( dirname( $plugin ) ) . '/' . $path;
}
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
    $GLOBALS['stl_filters'][ $hook ][] = $callback;
    return true;
}
function add_action( ...$args ): bool {
    return true;
}

$root = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network';
require_once $root . '/inc/localisation.php';

function stl_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, 'FAIL: ' . $message . "\n" );
        exit( 1 );
    }
}

// The test locale's name keeps a stray file out of a package (check-artifact skips "test").
$file = $root . '/languages/iarf-network-xx_TEST-iarf-react.js';
register_shutdown_function( static function () use ( $file ): void {
    if ( is_file( $file ) ) unlink( $file );
} );

// Without a catalogue file (English, or a locale without one) core's delivery stands.
wp_register_script( 'iarf-react', 'https://example.test/app.js' );
iarf_network_register_locale_scripts_v1( [ 'iarf-react' ] );
stl_assert( ! isset( $GLOBALS['stl_registered']['iarf-react-i18n'] ), 'A locale without a file must not register one.' );
stl_assert( [] === iarf_network_script_translation_files_v1(), 'A locale without a file must not be marked as served.' );
stl_assert( empty( $GLOBALS['stl_filters']['pre_load_script_translations'] ), 'A locale without a file must keep core inline delivery.' );

// With a file the handle depends on it, at an address versioned by its content.
file_put_contents( $file, 'wp.i18n.setLocaleData({});' );
iarf_network_register_locale_scripts_v1( [ 'iarf-react' ] );
$registered = $GLOBALS['stl_registered']['iarf-react-i18n'] ?? null;
stl_assert( $registered instanceof _WP_Dependency, 'A locale with a file must register the file script.' );
stl_assert( [ 'wp-i18n' ] === $registered->deps, 'The file must wait for wp-i18n.' );
stl_assert( 'https://example.test/wp-content/plugins/iarf-network/languages/iarf-network-xx_TEST-iarf-react.js' === $registered->src, 'The file address must point into the plugin languages folder.' );
stl_assert( substr( md5_file( $file ), 0, 12 ) === $registered->ver, 'The file version must be its content hash.' );
stl_assert( true === $registered->footer, 'The file loads with its script (WordPress moves it up for a head script).' );
stl_assert( in_array( 'iarf-react-i18n', $GLOBALS['stl_registered']['iarf-react']->deps, true ), 'The script must depend on its catalogue file.' );
stl_assert( [ 'iarf-react' => true ] === iarf_network_script_translation_files_v1(), 'The handle must be recorded as served.' );

// Registering again (the calendar and the app call it separately) adds nothing twice.
iarf_network_register_locale_scripts_v1( [ 'iarf-react' ] );
stl_assert( 1 === count( array_keys( $GLOBALS['stl_registered']['iarf-react']->deps, 'iarf-react-i18n', true ) ), 'The dependency must not be added twice.' );

// A handle that is not registered is left alone.
iarf_network_register_locale_scripts_v1( [ 'iarf-network-search' ] );
stl_assert( ! isset( $GLOBALS['stl_registered']['iarf-network-search-i18n'] ), 'An unregistered handle gets no file.' );

// Core is told there is nothing to inline only for a served handle of this domain.
stl_assert( false === iarf_network_skip_inline_translations_v1( null, 'x.json', 'iarf-react', 'iarf-network' ), 'Core must not inline the served handle.' );
stl_assert( null === iarf_network_skip_inline_translations_v1( null, 'x.json', 'iarf-cal-script', 'iarf-network' ), 'Other handles must be left to core.' );
stl_assert( 'kept' === iarf_network_skip_inline_translations_v1( 'kept', 'x.json', 'iarf-react', 'free-library' ), 'Other domains must be left to core.' );

echo "Network script catalogue file regression passed.\n";
