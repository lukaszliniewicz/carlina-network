<?php
/**
 * Exercise the Network module-tag filter with WordPress's real HTML processor.
 *
 * WordPress core is found at WP_CORE_PATH, then the 7.1.3 cache, then
 * /var/www/html, then /usr/src/wordpress (the same list as
 * tests/lms_page_wp_core.php); the test fails when no core is present.
 */

function wp_has_noncharacters( $value ) {
    return false;
}

function wp_kses_uri_attributes() {
    return array( 'href', 'src' );
}

$core = '';
foreach ( array( (string) getenv( 'WP_CORE_PATH' ), (string) getenv( 'HOME' ) . '/.cache/iarf-wp-core/7.1.3', '/var/www/html', '/usr/src/wordpress' ) as $candidate ) {
    $candidate = rtrim( $candidate, '/' );
    if ( str_ends_with( $candidate, '/wp-includes' ) ) {
        $candidate = substr( $candidate, 0, -strlen( '/wp-includes' ) );
    }
    if ( '' !== $candidate && is_file( $candidate . '/wp-includes/html-api/class-wp-html-tag-processor.php' ) ) {
        $core = $candidate;
        break;
    }
}
if ( '' === $core ) {
    fwrite( STDERR, "FAIL Network module script tag: no WordPress core found (set WP_CORE_PATH).\n" );
    exit( 1 );
}
require_once $core . '/wp-includes/html-api/class-wp-html-attribute-token.php';
require_once $core . '/wp-includes/html-api/class-wp-html-decoder.php';
require_once $core . '/wp-includes/html-api/class-wp-html-text-replacement.php';
require_once $core . '/wp-includes/html-api/class-wp-html-tag-processor.php';

$registered_filter = null;
function add_filter( $name, $callback, $priority, $accepted_args ) {
    global $registered_filter;
    if ( 'script_loader_tag' === $name ) {
        $registered_filter = array( $callback, $priority, $accepted_args );
    }
}

function check_same( $expected, $actual, $label ) {
    if ( $expected !== $actual ) {
        fwrite( STDERR, $label . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

$source = file_get_contents( __DIR__ . '/../wp-content/plugins/iarf-network/iarf-network.php' );
$start = strpos( $source, '// Add type="module" to Network Vite entry scripts.' );
if ( false === $start ) {
    fwrite( STDERR, "Module filter marker missing\n" );
    exit( 1 );
}
$end = strpos( $source, "\n/**", $start );
if ( false === $end ) {
    fwrite( STDERR, "Module filter boundary missing\n" );
    exit( 1 );
}
eval( substr( $source, $start, $end - $start ) );
if ( ! is_array( $registered_filter ) ) {
    fwrite( STDERR, "Module filter was not registered\n" );
    exit( 1 );
}
check_same( 10, $registered_filter[1], 'Filter priority' );
check_same( 3, $registered_filter[2], 'Accepted arguments' );
$filter = $registered_filter[0];

foreach ( array( 'iarf-react', 'iarf-network-shell', 'iarf-network-search' ) as $handle ) {
    $inline_before = '<script id="' . $handle . '-js-translations">window.translations = true;</script>';
    $inline_matching_id = '<script id="' . $handle . '-js">window.inline = true;</script>';
    $external = '<script nonce="abc" crossorigin="anonymous" id="' . $handle . '-js" src="/network.js" data-keep="yes" type="text/javascript"></script>';
    $inline_after = '<script id="after">window.after = true;</script>';
    $input = $inline_before . $inline_matching_id . $external . $inline_after;
    $expected = $inline_before . $inline_matching_id . str_replace( 'type="text/javascript"', 'type="module"', $external ) . $inline_after;
    check_same( $expected, $filter( $input, $handle, '/network.js' ), $handle . ' preserves inline markup and attributes' );
    check_same( $input, $filter( $input, 'unowned-script', '/network.js' ), 'Unowned handle is untouched' );
    check_same( $inline_before . $inline_matching_id . $inline_after, $filter( $inline_before . $inline_matching_id . $inline_after, $handle, '/network.js' ), 'Missing external target is untouched' );
}

// A module's catalogue file runs before it without blocking the parser.
foreach ( array( 'iarf-react', 'iarf-network-shell', 'iarf-network-search' ) as $module ) {
    $handle = $module . '-i18n';
    $external = '<script id="' . $handle . '-js" src="/languages/de.js"></script>';
    check_same( '<script defer id="' . $handle . '-js" src="/languages/de.js"></script>', $filter( $external, $handle, '/languages/de.js' ), $handle . ' is deferred' );
}
$calendar = '<script id="iarf-cal-script-i18n-js" src="/languages/de.js"></script>';
check_same( $calendar, $filter( $calendar, 'iarf-cal-script-i18n', '/languages/de.js' ), 'A classic script\'s catalogue file keeps blocking' );

echo "Network module script tag filter passed\n";
