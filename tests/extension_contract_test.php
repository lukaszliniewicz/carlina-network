<?php

/**
 * The Network's extension contract: its version and API number, the names other plugins call, and the page that lists them.
 *
 *   php tests/extension_contract_test.php
 *
 * A failure names the hook the page does not know, or the name that no longer exists. After an intended change
 * run `php ops/build-extending-doc.php` and commit docs/EXTENDING.md with it.
 */

declare(strict_types=1);

$root = dirname( __DIR__ );
if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', $root . '/' );
$plugin = $root . '/wp-content/plugins/iarf-network';
require_once $root . '/ops/extending-doc-render.php';
$seams = require $root . '/ops/extension-seams.php';

$failures = [];
$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

// 1. The version and the API number match the plugin header and are declared in the main file.
$main = (string) file_get_contents( $plugin . '/iarf-network.php' );
preg_match( "/^\s*\*\s*Version:\s*(\S+)/m", $main, $header );
preg_match( "/define\(\s*'IARF_NETWORK_VERSION',\s*'([^']+)'\s*\);/", $main, $version );
preg_match( "/define\(\s*'IARF_NETWORK_API',\s*(\d+)\s*\);/", $main, $api );
$check( isset( $version[1] ), 'IARF_NETWORK_VERSION is not declared in the main file' );
$check( isset( $version[1], $header[1] ) && $version[1] === $header[1], 'IARF_NETWORK_VERSION does not match the plugin header version' );
$check( isset( $api[1] ) && (int) $api[1] >= 1, 'IARF_NETWORK_API is not declared as a number from 1' );

// 2. The committed page is the rendering of the code.
$rendered = extending_doc_render( $plugin, $plugin . '/iarf-network.php' );
$committed = is_file( $root . '/docs/EXTENDING.md' ) ? (string) file_get_contents( $root . '/docs/EXTENDING.md' ) : '';
$check( $rendered === $committed, 'docs/EXTENDING.md differs from the code; run php ops/build-extending-doc.php' );

// 2b. The page names files, not lines, so an edit above a line in some file does not change it.
$check( preg_match( '/\.(?:php|js|mjs|ts|tsx):\d+/', $rendered ) === 0, 'docs/EXTENDING.md names a line number; it names files only' );

// 3. Every literal iarf_ filter and action in the code is on the page.
$hooks = extending_doc_hooks( $plugin );
foreach ( [ 'filter', 'action' ] as $kind ) {
    foreach ( array_keys( $hooks[ $kind ] ) as $name ) {
        $check( str_contains( $committed, "`{$name}`" ), "the {$kind} {$name} is not on docs/EXTENDING.md" );
    }
}

// 4. Every name in the seam list exists.
$declared_classes = [];
$declared_functions = [];
foreach ( extending_doc_files( $plugin ) as $file ) {
    $tokens = token_get_all( (string) file_get_contents( $file ) );
    foreach ( $tokens as $i => $token ) {
        if ( ! is_array( $token ) || ! in_array( $token[0], [ T_CLASS, T_INTERFACE, T_TRAIT, T_FUNCTION ], true ) ) continue;
        $next = extending_doc_next( $tokens, $i + 1 );
        if ( $next === null || ! is_array( $tokens[ $next ] ) || $tokens[ $next ][0] !== T_STRING ) continue;
        if ( $token[0] === T_FUNCTION ) {
            $declared_functions[ $tokens[ $next ][1] ] = true;
        } else {
            $declared_classes[ $tokens[ $next ][1] ] = true;
        }
    }
}
require_once $plugin . '/inc/contacts/class-group-contacts-provider.php';
foreach ( $seams as $seam ) {
    $name = $seam['name'];
    switch ( $seam['kind'] ) {
        case 'class':
            $check( isset( $declared_classes[ $name ] ), "the class {$name} is not declared in the Network" );
            break;
        case 'function':
            $check( isset( $declared_functions[ $name ] ), "the function {$name} is not declared in the Network" );
            break;
        case 'action':
            if ( isset( $seam['constant'] ) ) {
                [ $class, $constant ] = explode( '::', $seam['constant'], 2 );
                $check( defined( $class . '::' . $constant ) && constant( $class . '::' . $constant ) === $name, "{$seam['constant']} does not hold {$name}" );
            } else {
                $check( isset( $hooks['action'][ $name ] ) || isset( $hooks['filter'][ $name ] ), "the action {$name} is not called in the Network" );
            }
            break;
        default:
            $check( false, "unknown kind for {$name}" );
    }
}

if ( $failures !== [] ) {
    foreach ( $failures as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}
fwrite( STDOUT, "Extension contract: {$checks} checks passed (" . count( $seams ) . " names, " . count( $hooks['filter'] ) . " filters, " . count( $hooks['action'] ) . " actions).\n" );
