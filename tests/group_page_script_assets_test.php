<?php

/**
 * A group's custom page runs its scripts in the order the app loads them: a script's dependencies first, then
 * its localised data and inline scripts before the file, and its after-scripts last, as WordPress prints them.
 * The order is read from IARF_Group_Service::page_script_assets(), with a WP_Scripts stand-in.
 *
 *   php tests/group_page_script_assets_test.php
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

function __( $text, $domain = 'default' ) {
    return $text;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

/** The part of WP_Scripts that page_script_assets() reads. */
final class Script_Registry_Stand_In {
    /** @var array<string, object> */
    public array $registered = [];

    public function get_data( string $handle, string $key ) {
        return $this->registered[ $handle ]->extra[ $key ] ?? false;
    }
}

/** WordPress registers an alias handle with src false. */
function script( $src, array $deps = [], array $extra = [] ): object {
    return (object) [ 'src' => $src, 'deps' => $deps, 'extra' => $extra ];
}

/** Each asset as [id, kind], in the order the app will load it. */
function kinds( array $assets ): array {
    return array_map(
        static fn( array $asset ): array => [ $asset['id'], isset( $asset['src'] ) ? 'src' : 'inline' ],
        $assets
    );
}

$failures = 0;
$checks   = 0;

function expect_same( string $label, $expected, $actual, int &$failures, int &$checks ): void {
    ++$checks;
    if ( $expected === $actual ) return;
    ++$failures;
    fwrite( STDERR, "FAIL: {$label}\n  expected: " . json_encode( $expected ) . "\n  actual:   " . json_encode( $actual ) . "\n" );
}

// A shortcode script that reads its settings at start-up and needs jQuery, which the page did not enqueue.
$registry = new Script_Registry_Stand_In();
$registry->registered = [
    'jquery'      => script( false, [ 'jquery-core' ] ),
    'jquery-core' => script( '/wp-includes/js/jquery/jquery.min.js' ),
    'feed-widget' => script(
        '/wp-content/plugins/feed/widget.js',
        [ 'jquery' ],
        [
            'data'   => 'var feedSettings = {"tag":"news"};',
            'before' => [ 'window.feedBefore = true;' ],
            'after'  => [ 'window.feedAfter = true;' ],
        ]
    ),
];
$assets = IARF_Group_Service::page_script_assets( $registry, [ 'feed-widget' ] );

expect_same(
    'the dependency, then the data, the inline script before, the file and the after-script',
    [
        [ 'jquery-core', 'src' ],
        [ 'feed-widget-inline', 'inline' ],
        [ 'feed-widget-inline-before', 'inline' ],
        [ 'feed-widget', 'src' ],
        [ 'feed-widget-inline-after', 'inline' ],
    ],
    kinds( $assets ),
    $failures,
    $checks
);
expect_same( 'the data is the localised object, unchanged', 'var feedSettings = {"tag":"news"};', $assets[1]['inline'], $failures, $checks );
expect_same( 'the file is the script’s own source', '/wp-content/plugins/feed/widget.js', $assets[3]['src'], $failures, $checks );
expect_same( 'the alias handle jquery has no file of its own, so it is not sent', false, in_array( 'jquery', array_column( $assets, 'id' ), true ), $failures, $checks );

// Two scripts that share a dependency send it once.
$registry->registered = [
    'shared' => script( '/shared.js' ),
    'a'      => script( '/a.js', [ 'shared' ] ),
    'b'      => script( '/b.js', [ 'shared' ] ),
];
expect_same(
    'a shared dependency is sent once, before the scripts that need it',
    [ [ 'shared', 'src' ], [ 'a', 'src' ], [ 'b', 'src' ] ],
    kinds( IARF_Group_Service::page_script_assets( $registry, [ 'a', 'b' ] ) ),
    $failures,
    $checks
);

// A handle the registry does not know is skipped, and a dependency cycle ends.
$registry->registered = [
    'x' => script( '/x.js', [ 'y' ] ),
    'y' => script( '/y.js', [ 'x' ] ),
];
expect_same(
    'a cycle of dependencies sends each script once',
    [ [ 'y', 'src' ], [ 'x', 'src' ] ],
    kinds( IARF_Group_Service::page_script_assets( $registry, [ 'x', 'ghost' ] ) ),
    $failures,
    $checks
);
expect_same( 'no scripts enqueued, no assets', [], IARF_Group_Service::page_script_assets( $registry, [] ), $failures, $checks );

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed.\n" );
    exit( 1 );
}

echo "group page scripts: {$checks} checks passed\n";
