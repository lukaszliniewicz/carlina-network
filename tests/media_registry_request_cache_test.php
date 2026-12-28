<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function absint( $value ) {
    return abs( (int) $value );
}

final class Iarf_Media_Registry_Test_Wpdb {
    public string $prefix = 'wp_';
    public int $read_queries = 0;

    /** @var array<int,array<string,mixed>> */
    public array $objects;

    /** @var array<int,array<string,mixed>> */
    public array $references;

    /** @var array<int,array<string,mixed>> */
    public array $variants;

    public function __construct() {
        $base = [
            'legacy_attachment_id' => 0,
            'owner_user_id' => 1,
            'bytes' => 100,
            'source_generation' => 1,
            'policy_generation' => 1,
            'metadata' => '{}',
            'state' => 'ready',
        ];
        $this->objects = [
            1 => [ 'id' => 1, 'uuid' => '11111111-1111-4111-8111-111111111111' ] + $base,
            2 => [ 'id' => 2, 'uuid' => '22222222-2222-4222-8222-222222222222' ] + $base,
        ];
        $this->references = [
            [ 'id' => 11, 'object_id' => 1, 'reference_id' => 10, 'reference_sub_id' => 0, 'owner_user_id' => 1, 'group_id' => 0 ],
            [ 'id' => 12, 'object_id' => 2, 'reference_id' => 20, 'reference_sub_id' => 0, 'owner_user_id' => 2, 'group_id' => 0 ],
        ];
        $this->variants = [];
        foreach ( [ 1, 2 ] as $object_id ) {
            foreach ( [ 'full', 'thumb' ] as $profile ) {
                $this->variants[] = [
                    'id' => count( $this->variants ) + 1,
                    'object_id' => $object_id,
                    'profile' => $profile,
                    'state' => 'ready',
                    'source_generation' => 1,
                ];
            }
        }
    }

    public function prepare( $query, ...$args ) {
        return [ 'query' => (string) $query, 'args' => $args ];
    }

    public function get_results( $prepared, $output = null ) {
        unset( $output );
        $this->read_queries++;
        $query = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $query, 'wp_iarf_media_objects' ) ) {
            return array_values( array_filter( $this->objects, static fn( array $row ): bool => in_array( $row['uuid'], $args, true ) ) );
        }
        if ( str_contains( $query, 'wp_iarf_media_references' ) ) {
            $ids = array_map( 'intval', $args );
            return array_values( array_filter( $this->references, static fn( array $row ): bool => in_array( (int) $row['object_id'], $ids, true ) ) );
        }
        if ( str_contains( $query, 'wp_iarf_media_variants' ) ) {
            $ids = array_values( array_filter( array_map( static fn( $value ): int => is_int( $value ) ? $value : 0, $args ) ) );
            $profiles = array_values( array_filter( $args, 'is_string' ) );
            return array_values( array_filter( $this->variants, static fn( array $row ): bool =>
                in_array( (int) $row['object_id'], $ids, true ) && in_array( $row['profile'], $profiles, true )
            ) );
        }
        return [];
    }

    public function get_row( $prepared, $output = null ) {
        unset( $output );
        $this->read_queries++;
        $query = (string) $prepared['query'];
        $args = (array) $prepared['args'];
        if ( str_contains( $query, 'wp_iarf_media_objects' ) && str_contains( $query, 'WHERE id = %d' ) ) {
            return $this->objects[ (int) ( $args[0] ?? 0 ) ] ?? null;
        }
        throw new RuntimeException( 'An unexpected one-row registry query was issued.' );
    }

    public function update( $table, $data, $where ) {
        if ( 'wp_iarf_media_objects' !== $table ) return false;
        $id = (int) ( $where['id'] ?? 0 );
        if ( ! isset( $this->objects[ $id ] ) ) return 0;
        $this->objects[ $id ] = array_merge( $this->objects[ $id ], (array) $data );
        return 1;
    }
}

$wpdb = new Iarf_Media_Registry_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Media registry request-cache test failed: {$message}\n" );
        exit( 1 );
    }
};

$uuid_one = '11111111-1111-4111-8111-111111111111';
$uuid_two = '22222222-2222-4222-8222-222222222222';
$uuid_missing = '33333333-3333-4333-8333-333333333333';

$objects = IARF_Media_Registry::prime_objects_by_uuid( [ $uuid_one, $uuid_two, $uuid_missing ], [ 'full', 'thumb' ] );
$assert( 3 === $wpdb->read_queries, 'priming should use exactly one object, one reference, and one variant query' );
$assert( 1 === (int) $objects[ $uuid_one ]['id'] && 2 === (int) $objects[ $uuid_two ]['id'], 'priming returned the wrong objects' );
$assert( null === $objects[ $uuid_missing ], 'priming did not preserve a missing UUID' );

foreach ( [ $uuid_one, $uuid_two ] as $uuid ) {
    $object = IARF_Media_Registry::get_object_by_uuid( $uuid );
    $assert( is_array( $object ), 'a primed object was not cached' );
    $assert( 1 === count( IARF_Media_Registry::get_references( $object['id'] ) ), 'primed references were not cached' );
    $assert( is_array( IARF_Media_Registry::get_variant( $object['id'], 'full' ) ), 'the full variant was not cached' );
    $assert( is_array( IARF_Media_Registry::get_variant( $object['id'], 'thumb' ) ), 'the thumb variant was not cached' );
}
$assert( null === IARF_Media_Registry::get_object_by_uuid( $uuid_missing ), 'a negative UUID lookup was not cached' );
IARF_Media_Registry::prime_objects_by_uuid( [ $uuid_one, $uuid_two, $uuid_missing ], [ 'full', 'thumb' ] );
$assert( 3 === $wpdb->read_queries, 'repeated priming issued additional SQL' );

$updated = IARF_Media_Registry::update_object( 1, [ 'state' => 'orphaned' ] );
$assert( 4 === $wpdb->read_queries, 'an object write did not force exactly one fresh read' );
$assert( 'orphaned' === $updated['state'], 'the fresh object state was not returned after a write' );
$assert( 'orphaned' === IARF_Media_Registry::get_object_by_uuid( $uuid_one )['state'], 'the UUID alias retained stale object data' );
$assert( 4 === $wpdb->read_queries, 'the refreshed object was not cached after a write' );

echo "Media registry request-cache test passed (3 batched reads, 1 write refresh, 0 repeated reads).\n";
