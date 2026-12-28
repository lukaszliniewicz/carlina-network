<?php

/**
 * Every group feature the settings can show has a label and one line about it, both translatable with the
 * plugin's text domain. The copy is read from IARF_Group_Service::feature_copy(), which get_group_settings() uses.
 *
 *   php tests/group_feature_copy_test.php
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['text_domains'] = [];

function __( $text, $domain = 'default' ) {
    $GLOBALS['text_domains'][] = $domain;
    return $text;
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-service.php';

$failures = 0;
$checks   = 0;

function expect_true( string $label, bool $condition, int &$failures, int &$checks ): void {
    ++$checks;
    if ( $condition ) return;
    ++$failures;
    fwrite( STDERR, "FAIL: {$label}\n" );
}

$copy = IARF_Group_Service::feature_copy();

expect_true(
    'the features are the seven the settings can show',
    array_keys( $copy ) === [ 'calendar', 'roster', 'tasks', 'allow_member_group_mentions', 'work_logs', 'library', 'meetings', 'contacts' ],
    $failures,
    $checks
);

foreach ( $copy as $id => $entry ) {
    $label       = is_string( $entry['label'] ?? null ) ? $entry['label'] : '';
    $description = is_string( $entry['description'] ?? null ) ? $entry['description'] : '';
    expect_true( "{$id} has a label", '' !== $label, $failures, $checks );
    expect_true( "{$id} has one line about it", '' !== $description && str_ends_with( $description, '.' ), $failures, $checks );
    expect_true( "{$id}: the line says more than the label", strlen( $description ) > strlen( $label ), $failures, $checks );
}

expect_true(
    'every string is translated with the plugin text domain',
    [ 'iarf-network' ] === array_values( array_unique( $GLOBALS['text_domains'] ) ),
    $failures,
    $checks
);

if ( $failures > 0 ) {
    fwrite( STDERR, "{$failures} of {$checks} checks failed.\n" );
    exit( 1 );
}

echo "group feature copy: {$checks} checks passed\n";
