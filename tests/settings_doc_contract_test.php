<?php

/**
 * The settings page: every IARF_ constant that the plugin defines or reads is described in ops/settings-constants.php,
 * the groups agree with the code, and docs/SETTINGS.md is the rendering of both.
 *
 *   php tests/settings_doc_contract_test.php
 *
 * A failure names the constant that the page does not describe, or the entry for a constant the code no longer has.
 * After an intended change run `php ops/build-settings-doc.php` and commit docs/SETTINGS.md with it.
 */

declare( strict_types = 1 );

$root = dirname( __DIR__ );
$plugin = $root . '/wp-content/plugins/iarf-network';
require_once $root . '/ops/settings-doc-render.php';
$described = require $root . '/ops/settings-constants.php';

$failures = [];
$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$failures, &$checks ): void {
    $checks++;
    if ( ! $ok ) {
        $failures[] = $message;
    }
};

$code = settings_doc_constants( $plugin );

// 1. Every constant the code defines or reads is described.
foreach ( $code as $name => $where ) {
    $location = $where['defined'] !== [] ? $where['defined'][0] : $where['read'][0];
    $check( isset( $described[ $name ] ), "the code reads or defines {$name} ({$location}), which docs/SETTINGS.md does not describe; add it to ops/settings-constants.php" );
}

// 2. Every described constant is still in the code.
foreach ( array_keys( $described ) as $name ) {
    $check( isset( $code[ $name ] ), "ops/settings-constants.php describes {$name}, which the code no longer defines or reads" );
}

// 3. The group matches the code: a constant the plugin defines is 'network', every other one is 'site'.
foreach ( $described as $name => $entry ) {
    if ( ! isset( $code[ $name ] ) ) {
        continue;
    }
    $expected = $code[ $name ]['defined'] !== [] ? 'network' : 'site';
    $check( ( $entry['group'] ?? '' ) === $expected, "{$name} is in group " . ( $entry['group'] ?? '(none)' ) . " in ops/settings-constants.php, but the code makes it {$expected}" );
}

// 4. Every entry says what it is, and every setting the site makes says its default.
foreach ( $described as $name => $entry ) {
    $check( trim( (string) ( $entry['meaning'] ?? '' ) ) !== '', "{$name} has no meaning in ops/settings-constants.php" );
    if ( ( $entry['group'] ?? '' ) === 'site' ) {
        $check( trim( (string) ( $entry['default'] ?? '' ) ) !== '', "{$name} has no default in ops/settings-constants.php" );
    }
}

// 5. Every filter named in inc/site-values.php has a default in its comment.
$site_values = settings_doc_site_values( $plugin );
foreach ( $site_values as $row ) {
    $check( $row['default'] !== '', "{$row['function']}() names its filter {$row['filter']} without a default in its comment" );
}

// 6. The committed page is the rendering of the code and the data file.
$rendered = settings_doc_render( $plugin );
$committed = is_file( $root . '/docs/SETTINGS.md' ) ? (string) file_get_contents( $root . '/docs/SETTINGS.md' ) : '';
$check( $rendered === $committed, 'docs/SETTINGS.md differs from the code; run php ops/build-settings-doc.php' );

// 7. The page names files, not lines, so an edit above a line in some file does not change it.
$check( preg_match( '/\.(?:php|js|mjs|ts|tsx):\d+/', $rendered ) === 0, 'docs/SETTINGS.md names a line number; it names files only' );

if ( $failures !== [] ) {
    foreach ( $failures as $failure ) {
        fwrite( STDERR, "FAIL: {$failure}\n" );
    }
    exit( 1 );
}
fwrite( STDOUT, 'Settings page: ' . $checks . ' checks passed (' . count( $code ) . " constants, " . count( $site_values ) . " filter values).\n" );
