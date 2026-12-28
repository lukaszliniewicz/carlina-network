<?php
/** CLI generator must retain the exact reviewed LOC-01 route identities. */
declare(strict_types=1);

$root = dirname( __DIR__ );
$inventory_path = $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json';
$before_hash = hash_file( 'sha256', $inventory_path );
$inventory = json_decode( (string) file_get_contents( $inventory_path ), true, 512, JSON_THROW_ON_ERROR );
$reviewed = array_values( array_filter( $inventory['routes'], static fn( array $entry ): bool => str_starts_with( $entry['path'], '/iarf/v1/translations/' ) ) );
$assertions = 0;
$assert = static function( bool $condition, string $message ) use ( &$assertions ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
    $assertions++;
};
$assert( count( $reviewed ) === 10, 'The reviewed LOC-01 inventory must contain ten method/path variants.' );
$runtime = array_map( static fn( array $entry ): array => [
    'namespace' => $entry['namespace'], 'methods' => $entry['methods'], 'path' => $entry['path'],
    'callback' => $entry['callback'], 'permission_callback' => $entry['permission_callback'],
    'args' => $entry['schema']['request'],
], $reviewed );
$scratch = sys_get_temp_dir() . '/translation-route-generator-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $scratch, 0700 ) ) throw new RuntimeException( 'Could not create isolated generator fixture.' );
$run = static function( array $routes ) use ( $scratch, $root ): array {
    $path = $scratch . '/runtime-' . bin2hex( random_bytes( 6 ) ) . '.json';
    if ( false === file_put_contents( $path, json_encode( [ 'routes' => $routes ], JSON_THROW_ON_ERROR ) ) ) throw new RuntimeException( 'Could not write fixture.' );
    try {
        $output = []; $status = 1;
        exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/ops/build-route-policy-inventory.php' ) . ' ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );
        return [ $status, implode( "\n", $output ) ];
    } finally { unlink( $path ); }
};
try {
    [ $status, $output ] = $run( $runtime );
    $assert( 0 === $status, 'Exact reviewed runtime export must generate successfully: ' . $output );
    $generated = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
    $assert( $generated['route_count'] === 10 && count( $generated['routes'] ) === 10, 'A narrow export generates only its ten routes.' );
    $by_id = array_column( $generated['routes'], null, 'id' );
    foreach ( $reviewed as $entry ) {
        $assert( isset( $by_id[ $entry['id'] ] ), 'Generated identity must match reviewed entry.' );
        $assert( $by_id[ $entry['id'] ] === $entry, 'Full generated policy/schema must exactly match reviewed entry ' . $entry['id'] );
    }
    $near_misses = [
        'callback' => array_replace( $runtime[0], [ 'callback' => 'Other_Translation_Controller::handle' ] ),
        'permission' => array_replace( $runtime[0], [ 'permission_callback' => '__return_true' ] ),
        'method' => array_replace( $runtime[0], [ 'methods' => [ 'DELETE' ] ] ),
        'grouped methods' => array_replace( $runtime[0], [ 'methods' => [ 'GET', 'POST' ] ] ),
        'unreviewed path' => array_replace( $runtime[0], [ 'path' => '/iarf/v1/translations/arbitrary' ] ),
        'regex drift' => array_replace( $runtime[2], [ 'path' => '/iarf/v1/translations/activity/(?P<id>[\\d]+)' ] ),
        'namespace drift' => array_replace( $runtime[0], [ 'namespace' => 'free-library/v1', 'path' => '/free-library/v1/translations/settings' ] ),
        'controller outside family' => array_replace( $runtime[0], [ 'path' => '/iarf/v1/unreviewed-translation-command' ] ),
    ];
    foreach ( $near_misses as $name => $route ) {
        [ $status, $output ] = $run( array_merge( $runtime, [ $route ] ) );
        $assert( 0 !== $status, 'Spoofed ' . $name . ' must be denied.' );
        $assert( str_contains( $output, 'Unreviewed activity translation route registration' ), 'Spoofed ' . $name . ' must fail at exact translation identity review.' );
    }
    $assert( hash_file( 'sha256', $inventory_path ) === $before_hash, 'Narrow generation must never overwrite the full reviewed inventory.' );
} finally { rmdir( $scratch ); }
printf( "PASS translation route generator (%d assertions; scratch exports, inventory unchanged).\n", $assertions );
