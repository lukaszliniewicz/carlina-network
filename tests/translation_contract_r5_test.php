<?php
/** The vendored translation contract at revision 6, against Site Platform's revision 4 and 5 fixtures. */
declare(strict_types=1);

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';

$failures = 0;
function r5t_check( bool $condition, string $message ): void {
    global $failures;
    if ( ! $condition ) {
        $failures++;
        fwrite( STDERR, "FAIL: {$message}\n" );
    }
}
function r5t_throws( callable $call, string $message ): void {
    try {
        $call();
    } catch ( InvalidArgumentException ) {
        r5t_check( true, $message );
        return;
    }
    r5t_check( false, $message );
}

r5t_check( defined( 'IARF_Translation_Contract_V1::REVISION' ) && IARF_Translation_Contract_V1::REVISION >= 6, 'the vendored contract is revision 6 or later' );
r5t_check(
    'cc380f99a9dc1e3c9f0c1685f775ebceb4fc9cf27c9172196ea2ce02974e1f2f' === hash_file( 'sha256', dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php' ),
    'the vendored contract matches the revision 6 pin'
);
r5t_check( in_array( 'probe_right', IARF_Translation_Contract_V1::REASONS, true ), 'probe_right is a reason' );
r5t_check( 'skipped' === ( IARF_Translation_Contract_V1::REASON_ENDINGS['probe_right'] ?? null ), 'probe_right ends a unit as skipped, and is never counted' );

// Revision 6: a tag ends at a > outside a quoted attribute value, so a change to a later attribute is seen.
r5t_check( null === IARF_Translation_Contract_V1::markup_problem( '<a title="a > b" href="x">Hi</a>', '<a title="a > b" href="x">Hej</a>' ), 'a text change beside a quoted > is not a markup problem' );
r5t_check( 'skeleton' === IARF_Translation_Contract_V1::markup_problem( '<a title="a > b" href="x">Hi</a>', '<a title="a > b" href="evil">Hi</a>' ), 'an attribute changed after a quoted > is a skeleton change' );

// Every earlier revision's pinned output still holds in the vendored copy.
r5t_check( '7a597979468d1fd98379acbf2ef3431931eb2a10288bc608c0a3c8ccacfc874f' === IARF_Translation_Contract_V1::manifest()['protocol_hash'], 'the legacy activity manifest hash stays pinned' );

/** Run one fixture file exactly as Site Platform's own tests do. */
function r5t_fixtures( string $file, int $minimum ): int {
    $fixtures = json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
    r5t_check( is_array( $fixtures ) && count( $fixtures ) >= $minimum, basename( $file ) . ' holds at least ' . $minimum . ' cases' );
    $count = 0;
    foreach ( (array) $fixtures as $index => $case ) {
        $count++;
        $name   = is_string( $case['name'] ?? null ) ? $case['name'] : '';
        $fn     = $case['fn'] ?? null;
        $args   = $case['args'] ?? null;
        $expect = $case['expect'] ?? null;
        $label  = basename( $file ) . ' case ' . $index . ' (' . $name . ')';
        r5t_check( '' !== $name, 'case ' . $index . ' has a name' );
        if ( ! is_string( $fn ) || ! is_array( $args ) || ! method_exists( IARF_Translation_Contract_V1::class, $fn ) ) {
            r5t_check( false, $label . ' names a public method' );
            continue;
        }
        try {
            $actual = IARF_Translation_Contract_V1::{$fn}( ...$args );
        } catch ( InvalidArgumentException ) {
            r5t_check( is_array( $expect ) && true === ( $expect['throws'] ?? false ), $label . ' threw but should not have' );
            continue;
        }
        if ( is_array( $expect ) && true === ( $expect['throws'] ?? false ) ) {
            r5t_check( false, $label . ' should have thrown' );
            continue;
        }
        if ( 'reply_problems' === $fn && is_array( $expect ) && array_key_exists( 'problems', $expect ) ) {
            r5t_check( is_array( $actual ) && count( $actual ) === $expect['problems'], $label . ' should report ' . $expect['problems'] . ' problems; got ' . json_encode( $actual ) );
            continue;
        }
        if ( is_array( $expect ) && array_keys( $expect ) === [ 'sha256' ] ) {
            r5t_check( is_array( $actual ) && hash( 'sha256', IARF_Translation_Contract_V1::canonical_json( $actual ) ) === $expect['sha256'], $label . ' differs from its pinned hash' );
            continue;
        }
        r5t_check( $actual === $expect, $label . ' differs from its pinned value: ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) );
    }
    return $count;
}

$cases = r5t_fixtures( __DIR__ . '/fixtures/translation-v1/r4-cases.json', 300 );
$cases += r5t_fixtures( __DIR__ . '/fixtures/translation-v1/r5-cases.json', 20 );
r5t_check( '3f24cc652f20ebbfcaaf4997b9b00bcf969ee74cf9383539bf1aaf94ef81d49d' === hash_file( 'sha256', __DIR__ . '/fixtures/translation-v1/r5-cases.json' ), 'the revision 5 fixture file matches its pin' );

// The same run and units always give the same probes, whatever the map order.
$units = [];
for ( $i = 0; $i < 12; $i++ ) {
    $units[ 'site:9:block:' . $i ] = [ 'format' => 'html', 'english' => 'A long enough English passage ' . $i, 'current' => 'A long enough translated passage ' . $i ];
}
$first = IARF_Translation_Contract_V1::check_probes( 'run-key-determinism', $units );
r5t_check( $first === IARF_Translation_Contract_V1::check_probes( 'run-key-determinism', array_reverse( $units, true ) ), 'the same run and units always give the same probes' );
r5t_check( 1 === count( $first ) && isset( $first[0]['english_of'], $first[0]['current_of'] ) && $first[0]['english_of'] !== $first[0]['current_of'], 'a probe names a target and a different donor' );

$sizes = [ 9 => 0, 10 => 1, 49 => 1, 50 => 1, 51 => 1, 74 => 1, 75 => 2, 124 => 2, 125 => 3, 200 => 4 ];
foreach ( $sizes as $n => $want ) {
    $set = [];
    for ( $i = 0; $i < $n; $i++ ) {
        $set[ 'site:3:block:' . $i ] = [ 'format' => 'text', 'english' => 'English line number ' . $i . ' padded here', 'current' => 'Translated line number ' . $i . ' padded here' ];
    }
    r5t_check( count( IARF_Translation_Contract_V1::check_probes( 'run-key-count', $set ) ) === $want, $n . ' units get ' . $want . ' probes' );
}

$ten_units = [];
for ( $i = 0; $i < 10; $i++ ) {
    $ten_units[ 'site:1:block:' . $i ] = [ 'format' => 'html', 'english' => str_pad( 'English passage number ' . $i . ' ', 30, 'x' ), 'current' => str_pad( 'Translated passage number ' . $i . ' ', 30, 'y' ) ];
}
r5t_check( '12eda2f88af8254d2016586227ba2c547ad3ec850cf2821286dbd4757dbec8e9' === hash( 'sha256', IARF_Translation_Contract_V1::canonical_json( IARF_Translation_Contract_V1::check_probes( 'run-key-10', $ten_units ) ) ), 'the ten-unit probe list matches its pin' );

// An invalid UTF-8 text is a control problem, which JSON fixtures cannot carry.
r5t_check( 'control' === IARF_Translation_Contract_V1::unit_problem( 'plain', "\xff" ), 'invalid UTF-8 is a control problem' );

// unit_bytes() predicts the packet size, escaping included.
$pair  = [ 'source_language' => 'en', 'target_language' => 'pl' ];
$site  = IARF_Translation_Contract_V1::manifest_lean( 'site_content_translation', '^site:[1-9][0-9]*:[a-z0-9:._-]+$', [ 'text' ], [], [ 'formats' => [ 'text' => 'html' ], 'max_units' => 8 ] + $pair );
$quote = str_repeat( '"', 10900 );
$two   = [
    IARF_Translation_Contract_V1::lean_unit( $site, 'site:1:block:0', [ 'text' => $quote ] ),
    IARF_Translation_Contract_V1::lean_unit( $site, 'site:1:block:1', [ 'text' => $quote ] ),
];
$three = [ $two[0], $two[1], IARF_Translation_Contract_V1::lean_unit( $site, 'site:1:block:2', [ 'text' => $quote ] ) ];
$sum   = 0;
foreach ( $two as $unit ) $sum += IARF_Translation_Contract_V1::unit_bytes( $unit );
r5t_check( $sum + count( $two ) + 111 === strlen( IARF_Translation_Contract_V1::canonical_json( IARF_Translation_Contract_V1::lean_packet( $site, $two ) ) ), 'unit_bytes() predicts the packet size exactly' );
r5t_throws( fn() => IARF_Translation_Contract_V1::lean_packet( $site, $three ), 'three quote-heavy units are refused' );

// The pins the README records for revision 4.
$check_manifest = IARF_Translation_Contract_V1::manifest_check(
    'site_page_check',
    '^site:[1-9][0-9]*:[a-z0-9:._-]{1,191}$',
    [ 'text' ],
    [],
    [
        'formats' => [ 'text' => 'html' ],
        'max_units' => 32,
        'source_language' => 'en',
        'target_language' => 'pl',
        'glossary' => [
            [ 'source' => 'Council', 'target' => 'Rada', 'note' => 'IARF governing body' ],
            [ 'source' => 'religious freedom', 'target' => 'wolność religijna' ],
        ],
    ]
);
r5t_check( '8e1de6d7bb4e312e6f2fa164e9640510ad763b577589fb11b2d5dafa4382ad4a' === $check_manifest['protocol_hash'], 'the check manifest hash changed: ' . $check_manifest['protocol_hash'] );

if ( $failures > 0 ) {
    exit( 1 );
}
echo 'Translation contract v1 revision 5 tests passed (' . $cases . " cases).\n";
