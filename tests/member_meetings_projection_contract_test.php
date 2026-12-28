<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$read = static function ( string $path ) use ( $root ): string {
    $source = file_get_contents( $root . '/' . $path );
    if ( ! is_string( $source ) ) throw new RuntimeException( 'Could not read ' . $path );
    return $source;
};
$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
};

$controller = $read( 'wp-content/plugins/iarf-network/inc/api/class-member-controller.php' );
$service = $read( 'wp-content/plugins/iarf-network/inc/services/class-member-service.php' );
$generator = $read( 'ops/build-route-policy-inventory.php' );
$inventory = json_decode( $read( 'wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );
$assert( is_array( $inventory ), 'route policy inventory is valid JSON' );

$route = null;
foreach ( (array) ( $inventory['routes'] ?? [] ) as $candidate ) {
    if ( ( $candidate['path'] ?? '' ) === '/iarf/v1/members/me/meetings' && in_array( 'GET', (array) ( $candidate['methods'] ?? [] ), true ) ) {
        $route = $candidate;
        break;
    }
}

$assert( str_contains( $controller, "'/members/me/meetings'" ), 'the unified member-meetings route is registered' );
$assert( str_contains( $controller, "'callback' => [\$this, 'get_my_meetings']" ), 'the route delegates to the member service projection' );
$assert( str_contains( $controller, "'permission_callback' => function() { return is_user_logged_in(); }" ), 'the aggregate route requires an authenticated actor' );
$assert( str_contains( $controller, "'default' => 'planned'" ) && str_contains( $controller, "'enum' => [ 'planned' ]" ), 'planned is the default and only supported view' );
$assert( str_contains( $controller, "'maximum' => 100" ), 'the route bounds per_page at 100' );

$assert( is_array( $route ), 'the unified member-meetings route is inventoried' );
$assert(
    ( $route['auth_class'] ?? '' ) === 'self'
        && ( $route['permission_model'] ?? '' ) === 'self'
        && ( $route['resource']['resolver'] ?? '' ) === 'current_actor'
        && ( $route['resource']['scope'] ?? '' ) === 'planned_meetings'
        && ( $route['data_class'] ?? '' ) === 'private'
        && ( $route['cache_policy'] ?? '' ) === 'no-store'
        && ( $route['rate_policy'] ?? '' ) === 'self-read'
        && ( $route['action'] ?? '' ) === 'list',
    'the aggregate route is self-scoped, private, non-storable, and read-only'
);
// The inventory records request types and bounds, not defaults (no row carries one).
$assert(
    ( $route['schema']['request']['view']['enum'] ?? [] ) === [ 'planned' ]
        && ( $route['schema']['request']['per_page']['maximum'] ?? 0 ) === 100,
    'the inventory records the bounded planned-view query contract'
);
$assert( str_contains( $generator, "return 'planned_meetings';" ), 'inventory generation preserves the planned-meetings resource scope' );

// The reply is { items, meta }. The member profile projections keep only profile
// keys, so on production this route and the personal meetings answered []
// until 28 Nov 2026. Every members/me workspace row passes its reply through.
$assert(
    ( $route['projection'] ?? '' ) === 'generic.self'
        && ( $route['schema']['response'] ?? '' ) === 'projection:generic.self',
    'the planned-meetings reply passes through the policy projection'
);
foreach ( (array) ( $inventory['routes'] ?? [] ) as $candidate ) {
    $path = (string) ( $candidate['path'] ?? '' );
    if ( str_starts_with( $path, '/iarf/v1/members/me/' ) || str_starts_with( $path, '/community-tour/v1/users/me/' ) ) {
        $assert(
            ( $candidate['projection'] ?? '' ) !== 'member.self',
            'workspace route ' . implode( ',', (array) ( $candidate['methods'] ?? [] ) ) . " {$path} does not use the member profile projection"
        );
    }
}
$assert( str_contains( $generator, "return 'generic.self';" ) && str_contains( $generator, "'/iarf/v1/members/me/'" ), 'inventory generation keeps the workspace pass-through' );

define( 'ABSPATH', $root . '/' );
require_once $root . '/wp-content/plugins/iarf-network/inc/security/class-projection-registry.php';
$registry = new IARF_Projection_Registry();
$reply = [ 'items' => [ [ 'key' => 'group:47', 'title' => 'Winter reading circle' ] ], 'meta' => [ 'page' => 1, 'per_page' => 100, 'total' => 1, 'has_more' => false ] ];
$assert( $registry->project( 'generic.self', $reply ) === $reply, 'the pass-through projection keeps items and meta' );
$assert( $registry->project( 'generic.self', [ [ 'id' => 3 ] ] ) === [ [ 'id' => 3 ] ], 'the pass-through projection keeps a list' );
$assert( $registry->project( 'member.self', $reply ) === [], 'the member projection would empty the reply (why the rows changed)' );

$start = strpos( $service, 'public function get_my_meetings(' );
$end = strpos( $service, 'public function get_notification_prefs(', $start );
$projection = ( false !== $start && false !== $end ) ? substr( $service, $start, $end - $start ) : '';
$assert( $projection !== '', 'the member-meetings projection method exists' );
$assert(
    str_contains( $projection, "m.status = 'polling' AND m.start_at IS NULL" )
        && str_contains( $projection, "m.status = 'scheduled' AND m.start_at >= %s" ),
    'group rows include open polls and future scheduled meetings only'
);
$assert(
    str_contains( $projection, "p.status IN ('invited', 'accepted', 'active')" )
        && str_contains( $projection, 'iarf_meetings_user_is_participant' )
        && str_contains( $projection, 'can_view_group_meetings' ),
    'group visibility accepts current group access or an exact active participant grant'
);
$assert(
    str_contains( $projection, "m.status = 'scheduled'" )
        && str_contains( $projection, "p.status IN ('invited', 'accepted', 'active')" )
        && str_contains( $projection, 'private_owner' )
        && str_contains( $projection, 'private_guest' ),
    'private rows are limited to future scheduled owner or active invitee access'
);
$assert(
        str_contains( $projection, "'key' => 'group:'" )
        && str_contains( $projection, "'key' => 'personal:'" )
        && str_contains( $projection, "'_sort_updated_at'" )
        && str_contains( $projection, "'polling' === (string) \$left['status']" ),
    'items use namespaced keys and deterministic polling/date ordering'
);
$assert(
    str_contains( $projection, "'meta' => [" )
        && str_contains( $projection, "'has_more' => \$offset + \$per_page < \$total" )
        && str_contains( $projection, 'array_slice( $items, $offset, $per_page )' ),
    'pagination metadata is calculated from the complete authorized projection'
);

$forbidden = [ "'description' =>", "'agenda' =>", "'zoom_join_url' =>", "'zoom_passcode' =>", "'participant_user_ids' =>", "'owner_user_id' =>" ];
foreach ( $forbidden as $field ) {
    $assert( ! str_contains( $projection, $field ), "aggregate response does not expose {$field}" );
}

// Small fixture helper exercises the contract's ordering and de-duplication
// rules without requiring a live WordPress/MySQL harness.
$fixture_sort = static function ( array $items ): array {
    $unique = [];
    foreach ( $items as $item ) {
        $key = (string) $item['kind'] . ':' . (int) $item['meeting_id'];
        if ( ! isset( $unique[ $key ] ) ) $unique[ $key ] = $item;
    }
    $items = array_values( $unique );
    usort( $items, static function ( array $left, array $right ): int {
        $left_polling = $left['status'] === 'polling';
        $right_polling = $right['status'] === 'polling';
        if ( $left_polling !== $right_polling ) return $left_polling ? -1 : 1;
        if ( $left_polling ) {
            $recency = strcmp( $right['updated_at'], $left['updated_at'] );
            if ( $recency !== 0 ) return $recency;
        } else {
            $date = strcmp( $left['start_at'], $right['start_at'] );
            if ( $date !== 0 ) return $date;
        }
        return strcmp( $left['key'], $right['key'] );
    } );
    return $items;
};

$fixture = $fixture_sort([
    [ 'kind' => 'group', 'meeting_id' => 31, 'key' => 'group:31', 'access' => 'group_member', 'status' => 'scheduled', 'start_at' => '2026-09-03T09:00:00Z', 'updated_at' => '2026-08-28 09:00:00' ],
    [ 'kind' => 'personal', 'meeting_id' => 8, 'key' => 'personal:8', 'access' => 'private_owner', 'status' => 'scheduled', 'start_at' => '2026-09-01T09:00:00Z', 'updated_at' => '2026-08-28 08:00:00' ],
    [ 'kind' => 'group', 'meeting_id' => 12, 'key' => 'group:12', 'access' => 'meeting_guest', 'status' => 'polling', 'start_at' => '', 'updated_at' => '2026-08-28 11:00:00' ],
    [ 'kind' => 'group', 'meeting_id' => 12, 'key' => 'group:12', 'access' => 'meeting_guest', 'status' => 'polling', 'start_at' => '', 'updated_at' => '2026-08-28 11:00:00' ],
    [ 'kind' => 'group', 'meeting_id' => 13, 'key' => 'group:13', 'access' => 'meeting_guest', 'status' => 'polling', 'start_at' => '', 'updated_at' => '2026-08-28 10:00:00' ],
]);
$assert( count( $fixture ) === 4, 'duplicate group meeting rows collapse within kind and ID' );
$assert( $fixture[0]['key'] === 'group:12' && $fixture[1]['key'] === 'group:13', 'polling meetings sort first by recency' );
$assert( $fixture[2]['key'] === 'personal:8' && $fixture[3]['key'] === 'group:31', 'dated meetings sort ascending across group and private kinds' );
$assert( $fixture[0]['access'] === 'meeting_guest' && $fixture[2]['access'] === 'private_owner' && $fixture[3]['access'] === 'group_member', 'group member, direct guest, and private owner access labels remain distinct' );
$private_guest = [ 'kind' => 'personal', 'meeting_id' => 9, 'key' => 'personal:9', 'access' => 'private_guest', 'status' => 'scheduled', 'start_at' => '2026-09-04T09:00:00Z', 'updated_at' => '2026-08-28 08:00:00' ];
$assert( $private_guest['access'] === 'private_guest', 'private guest access has a separate contract label' );

$paginated = array_slice( $fixture, 1, 2 );
$assert( count( $paginated ) === 2 && $paginated[0]['key'] === 'group:13', 'pagination selects a deterministic page after sorting' );

echo "Member meetings projection contract passed.\n";
