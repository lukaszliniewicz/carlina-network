<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $relative ) use ( $root ): string {
    $contents = file_get_contents( $root . '/' . $relative );
    if ( false === $contents ) {
        fwrite( STDERR, "Cannot read {$relative}.\n" );
        exit( 1 );
    }
    return $contents;
};

$plugin = $read( 'wp-content/plugins/iarf-network/iarf-network.php' );
$group_avatar = $read( 'wp-content/plugins/iarf-network/inc/services/class-group-avatar-derivative-service.php' );
$delivery = $read( 'wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php' );
$inventory = json_decode(
    $read( 'wp-content/plugins/iarf-network/config/route-policy-inventory.json' ),
    true,
    512,
    JSON_THROW_ON_ERROR
);

$sidebar_policy = null;
foreach ( $inventory['routes'] ?? [] as $route ) {
    if ( '/iarf/v1/sidebar/groups' === ( $route['path'] ?? '' ) && in_array( 'GET', $route['methods'] ?? [], true ) ) {
        $sidebar_policy = $route;
        break;
    }
}

$prime_position = strpos( $plugin, "prime_group_avatars( \$group_ids, [ 'thumb' ] )" );
$loop_position = strpos( $plugin, 'foreach ( $group_ids as $gid )' );

$checks = [
    'sidebar bootstrap projects thumb group avatars' =>
        str_contains( $plugin, "get_group_avatar_url( \$gid, 'thumb' )" )
        && str_contains( $plugin, "'type' => 'thumb'" )
        && ! str_contains( $plugin, "get_group_avatar_url( \$gid, 'full' )" ),
    'sidebar bootstrap primes group media before the projection loop' =>
        false !== $prime_position && false !== $loop_position && $prime_position < $loop_position,
    'group primer batches metadata and canonical media dependencies' =>
        str_contains( $group_avatar, 'function prime_group_avatars' )
        && str_contains( $group_avatar, "bp_update_meta_cache( \$group_ids, 'group' )" )
        && str_contains( $group_avatar, 'IARF_Media_Registry::prime_objects_by_uuid( $uuids, $profiles ?: [ \'thumb\' ] )' ),
    'canonical lifecycle synchronization avoids steady-state reference writes' =>
        str_contains( $group_avatar, 'canonical_reference_needs_sync( $group_id, $object )' )
        && str_contains( $group_avatar, 'IARF_Media_Registry::get_references( (int) $object[\'id\'] )' ),
    'authenticated sidebar refresh is current-user-only and read-only' =>
        str_contains( $group_avatar, "'/sidebar/groups'" )
        && str_contains( $group_avatar, 'is_user_logged_in()' )
        && str_contains( $group_avatar, 'get_current_user_id()' )
        && str_contains( $group_avatar, "get_group_avatar_url( (int) \$group->id, 'thumb', false )" )
        && str_contains( $group_avatar, "'Cache-Control', 'no-store, private'" ),
    'authenticated sidebar refresh is admitted by the closed REST policy' =>
        is_array( $sidebar_policy )
        && 'self' === ( $sidebar_policy['permission_model'] ?? null )
        && 'self' === ( $sidebar_policy['auth_class'] ?? null )
        && 'current_actor' === ( $sidebar_policy['resource']['resolver'] ?? null )
        && 'group_collection.self' === ( $sidebar_policy['projection'] ?? null )
        && 'no-store' === ( $sidebar_policy['cache_policy'] ?? null )
        && 'safe' === ( $sidebar_policy['idempotency'] ?? null ),
    'public group-avatar responses are short-lived and revalidating after privacy changes' =>
        ! str_contains( $delivery, "( \$object['kind'] ?? '' ) === 'group_avatar'" )
        && str_contains( $delivery, "( \$object['kind'] ?? '' ) === 'user_avatar'" )
        && str_contains( $delivery, "'public, max-age=31536000, s-maxage=600, immutable'" )
        && str_contains( $delivery, "'public, max-age=60, must-revalidate'" ),
    'private cache policy remains restrictive' =>
        str_contains( $delivery, "? 'private, max-age=300'" )
        && str_contains( $delivery, "'private, no-store'" ),
];

$failures = [];
foreach ( $checks as $name => $passed ) {
    if ( ! $passed ) $failures[] = $name;
}

if ( $failures ) {
    fwrite( STDERR, "Avatar sidebar resilience contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Avatar sidebar resilience contract passed (' . count( $checks ) . " checks).\n";
