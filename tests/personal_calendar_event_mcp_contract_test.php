<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$controller = (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/api/class-personal-calendar-controller.php' );
$mcp = (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php' );
$generator = (string) file_get_contents( $root . '/ops/build-route-policy-inventory.php' );
$inventory = json_decode(
    (string) file_get_contents( $root . '/wp-content/plugins/iarf-network/config/route-policy-inventory.json' ),
    true,
    512,
    JSON_THROW_ON_ERROR
);

function personal_calendar_event_mcp_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Personal calendar event MCP contract test failed: {$message}\n" );
        exit( 1 );
    }
}

personal_calendar_event_mcp_assert(
    str_contains( $mcp, "calendar/personal-events/preview/?$#" ),
    'iarf_preview does not allow the dedicated personal-event preview route'
);
personal_calendar_event_mcp_assert(
    str_contains( $mcp, "'privacy'," ),
    'route discovery does not expose privacy guidance'
);
personal_calendar_event_mcp_assert(
    str_contains( $mcp, '\\"name\\":\\"iarf_write\\"' )
        && str_contains( $mcp, 'calendar/personal-events')
        && str_contains( $mcp, '550e8400-e29b-41d4-a716-446655440000'),
    'calendar guidance lacks the complete one-call idempotent personal-event example'
);
personal_calendar_event_mcp_assert(
    str_contains( $mcp, 'replayed=true')
        && str_contains( $mcp, 'expected_revision')
        && str_contains( $mcp, 'must be followed by a fresh read'),
    'calendar guidance lacks replay and compare-and-swap follow-up rules'
);
personal_calendar_event_mcp_assert(
    str_contains( $mcp, 'no `visibility` or `calendar_audience` field')
        && ! str_contains( $mcp, 'Set `visibility` and `calendar_audience` deliberately.' ),
    'calendar guidance still presents nonexistent generic visibility fields as required'
);

foreach ( [ 'personal_calendar_event', 'actor_private', 'required-caller-key', 'personal_event:id' ] as $needle ) {
    personal_calendar_event_mcp_assert( str_contains( $generator, $needle ), "route-policy generator omits {$needle}" );
}
personal_calendar_event_mcp_assert(
    str_contains( $controller, "'user_id', 'owner_id', 'owner_user_id'" )
        && str_contains( $controller, "'expected_revision'" )
        && str_contains( $controller, "'idempotency_key'" ),
    'controller transport guards are incomplete'
);

$personal_routes = array_values( array_filter(
    (array) ( $inventory['routes'] ?? [] ),
    static fn( array $route ): bool => str_contains( (string) ( $route['path'] ?? '' ), '/members/me/calendar/personal-events' )
) );
personal_calendar_event_mcp_assert( count( $personal_routes ) === 6, 'route-policy inventory does not contain exactly six personal-event handlers' );
foreach ( $personal_routes as $route ) {
    personal_calendar_event_mcp_assert(
        ( $route['auth_class'] ?? '' ) === 'self'
            && ( $route['permission_model'] ?? '' ) === 'self'
            && ( $route['resource']['type'] ?? '' ) === 'personal_calendar_event'
            && ( $route['resource']['resolver'] ?? '' ) === 'current_actor'
            && ( $route['resource']['scope'] ?? '' ) === 'actor_private'
            && ( $route['data_class'] ?? '' ) === 'private'
            && ( $route['cache_policy'] ?? '' ) === 'no-store'
            && empty( $route['public_mutation'] ),
        'personal-event route policy is not actor-private and non-cacheable'
    );
}

echo "Personal calendar event MCP contract test passed.\n";
