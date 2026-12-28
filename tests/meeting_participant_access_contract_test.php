<?php

declare(strict_types=1);

$root = dirname( __DIR__ );

function meeting_participant_contract_assert( bool $condition, string $message ): void {
    static $passes = 0;
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $passes++;
    $GLOBALS['meeting_participant_contract_passes'] = $passes;
}

$read = static function( string $path ) use ( $root ): string {
    $source = file_get_contents( $root . '/' . $path );
    if ( ! is_string( $source ) ) {
        fwrite( STDERR, "FAIL: could not read {$path}\n" );
        exit( 1 );
    }
    return $source;
};

$service = $read( 'wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$polls = $read( 'wp-content/plugins/iarf-network/inc/services/class-polls-service.php' );
$repository = $read( 'wp-content/plugins/iarf-network/inc/security/class-policy-repository.php' );
$kernel = $read( 'wp-content/plugins/iarf-network/inc/security/class-policy-kernel.php' );
$controller = $read( 'wp-content/plugins/iarf-network/inc/api/class-meetings-controller.php' );
$generator = $read( 'ops/build-route-policy-inventory.php' );
$inventory = json_decode( $read( 'wp-content/plugins/iarf-network/config/route-policy-inventory.json' ), true );

meeting_participant_contract_assert(
    str_contains( $service, '$meeting = $this->get_meeting_row( $group_id, $meeting_id );' )
        && str_contains( $service, 'iarf_meetings_user_is_participant( $user_id, (int) $meeting->id, (int) $meeting->group_id )' ),
    'meeting view authority resolves the exact route meeting before evaluating participant access'
);
meeting_participant_contract_assert(
    substr_count( $service, '$this->can_view_meeting( (int) $meeting->group_id, (int) $meeting->id )' ) >= 3,
    'meeting read, local download, and preview share exact meeting authority'
);
meeting_participant_contract_assert(
    str_contains( $service, 'function get_meeting_for_ics' )
        && str_contains( $controller, '$this->service->get_meeting_for_ics( $group_id, $meeting_id, $validated_token )' )
        && str_contains( $controller, 'iarf_verify_meeting_ics_token( $token, $group_id, $meeting_id )' ),
    'ICS delivery uses the exact meeting route and a separately verified bound token'
);
meeting_participant_contract_assert(
    str_contains( $controller, '$this->service->can_view_meeting( $group_id, $meeting_id )' ),
    'the controller delegates exact meeting read permission to the service'
);
meeting_participant_contract_assert(
    str_contains( $polls, '$this->is_exact_linked_meeting_participant( $poll, $user_id )' )
        && str_contains( $polls, '$meetings->get_meeting( $group_id, $meeting_id )' )
        && str_contains( $polls, '$meeting[\'scheduling_poll_id\'] ?? 0' )
        && str_contains( $polls, '$meetings->can_view_meeting( $group_id, $meeting_id, (int) $user_id )' )
        && str_contains( $polls, 'iarf_meetings_user_is_participant( (int) $user_id, $meeting_id, $group_id )' ),
    'poll service requires a bidirectional exact meeting link and participant relation rather than group membership'
);
meeting_participant_contract_assert(
    str_contains( $polls, 'is_invite_only_exact_linked_meeting_participant' )
        && str_contains( $polls, 'unset( $poll->response_count );' )
        && str_contains( $polls, '$poll->responses = $current_response ? [ $current_response ] : [];' )
        && str_contains( $polls, 'accepts_public_scheduler_poll_token' )
        && str_contains( $polls, '! $public_token_accepted && $this->is_invite_only_exact_linked_meeting_participant' ),
    'invite-only poll projection exposes only the actor response unless a validated public capability applies'
);
meeting_participant_contract_assert(
    str_contains( $repository, "str_starts_with( \$resolver, 'meeting:' )" )
        && str_contains( $repository, 'private function resolve_meeting' )
        && str_contains( $repository, "'meeting_participant'" )
        && str_contains( $repository, "'linked_meeting_valid'" )
        && str_contains( $repository, "'linked_meeting_bidirectional'" )
        && str_contains( $repository, 'm.scheduling_poll_id AS linked_meeting_poll_id' ),
    'repository exposes only explicit exact-meeting and bidirectionally validated poll-link facts'
);
meeting_participant_contract_assert(
    str_contains( $kernel, "if ( \$type === 'meeting' )" )
        && str_contains( $kernel, "'meeting_participant'" )
        && str_contains( $kernel, "'linked_meeting_bidirectional'" )
        && str_contains( $kernel, "'linked_meeting_participant'" ),
    'kernel owns the narrow participant decision for meeting reads and linked poll responses'
);
meeting_participant_contract_assert(
    str_contains( $generator, "return 'meeting:meeting_id';" )
        && str_contains( $generator, "return 'meeting_exact';" )
        && str_contains( $generator, 'iarf_inventory_is_meeting_delivery_route' ),
    'canonical inventory generator classifies only approved meeting delivery routes as exact meeting resources'
);

$routes = is_array( $inventory ) ? (array) ( $inventory['routes'] ?? [] ) : [];
$find = static function( string $method, string $path ) use ( $routes ): ?array {
    foreach ( $routes as $route ) {
        if ( in_array( $method, (array) ( $route['methods'] ?? [] ), true ) && ( $route['path'] ?? '' ) === $path ) return $route;
    }
    return null;
};
foreach ( [
    '/iarf/v1/groups/(?P<id>\\d+)/meetings/(?P<meeting_id>\\d+)',
    '/iarf/v1/groups/(?P<id>\\d+)/meetings/(?P<meeting_id>\\d+)/artifacts/(?P<artifact_id>\\d+)/download',
    '/iarf/v1/groups/(?P<id>\\d+)/meetings/(?P<meeting_id>\\d+)/artifacts/(?P<artifact_id>\\d+)/preview/(?P<profile>[a-z0-9_-]+)',
    '/iarf/v1/groups/(?P<id>\\d+)/meetings/(?P<meeting_id>\\d+)/ics',
] as $path ) {
    $route = $find( 'GET', $path );
    meeting_participant_contract_assert(
        is_array( $route )
            && ( $route['resource']['type'] ?? '' ) === 'meeting'
            && ( $route['resource']['resolver'] ?? '' ) === 'meeting:meeting_id'
            && ( $route['resource']['scope'] ?? '' ) === 'meeting_exact',
        "{$path} is centrally governed as an exact meeting read resource"
    );
}

$participants = $find( 'GET', '/iarf/v1/groups/(?P<id>\\d+)/meetings/(?P<meeting_id>\\d+)/participants' );
meeting_participant_contract_assert(
    is_array( $participants )
        && ( $participants['resource']['type'] ?? '' ) === 'group'
        && ( $participants['resource']['resolver'] ?? '' ) === 'group:id'
        && ( $participants['resource']['scope'] ?? '' ) !== 'meeting_exact'
        && str_contains( $controller, 'function can_view_participants' )
        && str_contains( $service, '! $this->can_view_group_meetings( (int) $meeting->group_id )' ),
    'participant roster remains on the existing group view authority'
);

$mutation = $find( 'DELETE', '/iarf/v1/groups/(?P<id>\\d+)/meetings/(?P<meeting_id>\\d+)' );
meeting_participant_contract_assert(
    is_array( $mutation )
        && ( $mutation['resource']['type'] ?? '' ) === 'group'
        && ( $mutation['resource']['resolver'] ?? '' ) === 'group:id'
        && ( $mutation['resource']['scope'] ?? '' ) !== 'meeting_exact',
    'meeting mutations remain governed by the existing group/manager boundary'
);

echo 'Meeting participant access contracts passed (' . (int) $GLOBALS['meeting_participant_contract_passes'] . " assertions).\n";
