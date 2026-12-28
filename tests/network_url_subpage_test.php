<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$url_filters = [];

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	global $url_filters;
	$url_filters[ $hook ][ $priority ][] = [ $callback, $accepted_args ];
}
function apply_filters( string $hook, $value, ...$args ) {
	global $url_filters;
	if ( empty( $url_filters[ $hook ] ) ) return $value;
	ksort( $url_filters[ $hook ] );
	foreach ( $url_filters[ $hook ] as $callbacks ) {
		foreach ( $callbacks as [ $callback, $accepted_args ] ) {
			$value = $callback( $value, ...array_slice( $args, 0, max( 0, $accepted_args - 1 ) ) );
		}
	}
	return $value;
}
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function bp_members_get_user_slug( $user_id ) { return 'ada'; }
function groups_get_group( $args ) { return (object) [ 'id' => (int) $args['group_id'], 'slug' => 'peace' ]; }

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-url-filters.php';
IARF_Network_Url_Filters::register();

function url_subpage_assert( string $expected, $actual, string $case ): void {
	if ( $expected !== $actual ) {
		fwrite( STDERR, "Network URL subpage test failed ({$case}): expected {$expected}, got {$actual}\n" );
		exit( 1 );
	}
}

$member = static function ( $chunks = [] ) {
	return apply_filters( 'bp_members_get_user_url', 'https://example.test/members/ada/', 42, 'ada', $chunks );
};
$group = static function ( $chunks = [] ) {
	return apply_filters( 'bp_get_group_url', 'https://example.test/groups/peace/', 7, 'peace', $chunks );
};

$member_cases = [
	'profile root' => [ [], 'https://example.test/network/members/ada/' ],
	'group invitations' => [ [ 'single_item_component' => 'groups', 'single_item_action' => 'invites' ], 'https://example.test/network/members/ada/groups/' ],
	'groups tab' => [ [ 'single_item_component' => 'groups' ], 'https://example.test/network/members/ada/groups/' ],
	'friend requests' => [ [ 'single_item_component' => 'friends', 'single_item_action' => 'requests' ], 'https://example.test/network/members/ada/friends/' ],
	'notification settings' => [ [ 'single_item_component' => 'settings', 'single_item_action' => 'notifications' ], 'https://example.test/network/members/ada/settings/notifications/' ],
	'notifications tab' => [ [ 'single_item_component' => 'notifications' ], 'https://example.test/network/members/ada/notifications/' ],
	'unmapped profile edit' => [ [ 'single_item_component' => 'profile', 'single_item_action' => 'edit' ], 'https://example.test/network/members/ada/' ],
	'unmapped group action' => [ [ 'single_item_component' => 'groups', 'single_item_action' => 'leave-group' ], 'https://example.test/network/members/ada/' ],
];
foreach ( $member_cases as $case => [ $chunks, $expected ] ) {
	url_subpage_assert( $expected, $member( $chunks ), $case );
}

$group_cases = [
	'group root' => [ [], 'https://example.test/network/groups/peace/' ],
	'manage membership requests' => [ [ 'single_item_action' => 'admin', 'single_item_action_variables' => [ 'membership-requests' ] ], 'https://example.test/network/groups/peace/manage/' ],
	'membership requests path chunks' => [ [ 'single_item_action_variables' => [ 'membership-requests' ] ], 'https://example.test/network/groups/peace/manage/' ],
	'unmapped leave group' => [ [ 'single_item_action' => 'leave-group' ], 'https://example.test/network/groups/peace/' ],
	'injected path chunk' => [ [ 'single_item_action' => 'admin', 'single_item_action_variables' => [ '../../membership-requests' ] ], 'https://example.test/network/groups/peace/' ],
];
foreach ( $group_cases as $case => [ $chunks, $expected ] ) {
	url_subpage_assert( $expected, $group( $chunks ), $case );
}

url_subpage_assert( 'https://example.test/network/groups/peace/', apply_filters( 'bp_get_group_url', 'https://example.test/groups/peace/', 7 ), 'numeric group without slug argument' );

echo "network profile and group sub-page links resolved\n";
