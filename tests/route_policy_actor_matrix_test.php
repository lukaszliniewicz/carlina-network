<?php

/**
 * The reviewed actor matrix matches what the policy kernel lets each actor through today.
 *
 *   php tests/route_policy_actor_matrix_test.php
 *
 * A failure names each route whose admitted actors changed and the actors gained or lost. If the
 * change is intended, renew the matrix with `php ops/build-route-policy-actor-matrix.php`, review the
 * diff of tests/fixtures/route-policy-actor-matrix.txt, and commit both together.
 */

declare(strict_types=1);

require __DIR__ . '/fixtures/route_policy_actor_matrix_fixture.php';

$root = dirname( __DIR__ );
$inventory = IARF_Route_Policy_Inventory::from_file(
    $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json'
);
$golden_path = $root . '/tests/fixtures/route-policy-actor-matrix.txt';

/**
 * @return array<string,array{0:string,1:string}> "METHOD path" => [ mask, action ]
 */
$rows_by_route = static function ( string $text ): array {
    $rows = [];
    foreach ( explode( "\n", $text ) as $line ) {
        if ( $line === '' || $line[0] === '#' ) {
            continue;
        }
        [ $mask, $method, $path, $action ] = explode( ' ', $line, 4 );
        $rows[ $method . ' ' . $path ] = [ $mask, $action ];
    }
    return $rows;
};

$rendered = route_policy_actor_matrix_render( $inventory );
$committed = is_file( $golden_path ) ? (string) file_get_contents( $golden_path ) : '';
$actors = route_policy_actor_matrix_actors();

$expected_rows = 0;
foreach ( $inventory->entries() as $entry ) {
    $expected_rows += count( $entry['methods'] );
}
$rendered_rows = $rows_by_route( $rendered );
if ( count( $rendered_rows ) !== $expected_rows ) {
    fwrite( STDERR, "FAIL: the matrix has " . count( $rendered_rows ) . " route methods; the inventory has {$expected_rows}.\n" );
    exit( 1 );
}

if ( $rendered !== $committed ) {
    $committed_rows = $rows_by_route( $committed );
    $report = [];
    foreach ( $rendered_rows as $route => [ $mask, $action ] ) {
        if ( ! isset( $committed_rows[ $route ] ) ) {
            $report[] = "  added    {$route} ({$action}): {$mask}";
            continue;
        }
        [ $old_mask ] = $committed_rows[ $route ];
        if ( $old_mask === $mask ) {
            continue;
        }
        $gained = [];
        $lost = [];
        foreach ( array_keys( $actors ) as $index => $code ) {
            if ( $old_mask[ $index ] === '.' && $mask[ $index ] !== '.' ) {
                $gained[] = $code . ' ' . $actors[ $code ]['label'];
            }
            if ( $old_mask[ $index ] !== '.' && $mask[ $index ] === '.' ) {
                $lost[] = $code . ' ' . $actors[ $code ]['label'];
            }
        }
        $report[] = "  changed  {$route} ({$action})"
            . ( $gained !== [] ? '; now admitted: ' . implode( ', ', $gained ) : '' )
            . ( $lost !== [] ? '; no longer admitted: ' . implode( ', ', $lost ) : '' );
    }
    foreach ( array_keys( $committed_rows ) as $route ) {
        if ( ! isset( $rendered_rows[ $route ] ) ) {
            $report[] = "  removed  {$route}";
        }
    }

    $summary = $report === []
        ? 'Only the header changed (policy version or column legend).'
        : count( $report ) . " route method(s) differ:\n" . implode( "\n", array_slice( $report, 0, 80 ) );
    fwrite(
        STDERR,
        "FAIL: the reviewed actor matrix is out of date. {$summary}\n"
        . "If the change is intended, run: php ops/build-route-policy-actor-matrix.php, review the diff and commit it.\n"
    );
    exit( 1 );
}

fwrite( STDOUT, "Route policy actor matrix matches the kernel: {$expected_rows} route methods.\n" );
