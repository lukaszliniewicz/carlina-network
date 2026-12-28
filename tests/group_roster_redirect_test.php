<?php
/**
 * The old group roster and planning addresses lead to the app: the roster on its own tab, the other group tabs
 * where they are, and any other admin page to the group home.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['roster_redirect'] = [ 'group' => true, 'action' => '', 'admin_screen' => '', 'component' => '' ];

function bp_is_user() { return false; }
function bp_is_group() { return $GLOBALS['roster_redirect']['group']; }
function bp_current_action() { return $GLOBALS['roster_redirect']['action']; }
function bp_is_group_admin_screen( $slug = '' ) { return '' !== $slug && $slug === $GLOBALS['roster_redirect']['admin_screen']; }
function bp_get_current_group_slug() { return 'choir'; }
function bp_current_component() { return $GLOBALS['roster_redirect']['component']; }
function home_url( $path = '' ) { return 'https://www.example.org' . $path; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-buddypress-front-door.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Group roster redirect test failed: {$message}\n" );
		exit( 1 );
	}
};

$cases = [
	'the roster tab'                    => [ 'roster', '', '', 'https://www.example.org/network/groups/choir/roster/' ],
	'the old planning address'          => [ 'admin', 'roster', '', 'https://www.example.org/network/groups/choir/roster/' ],
	'the meetings tab'                  => [ 'meetings', '', '', 'https://www.example.org/network/groups/choir/meetings/' ],
	'the group home'                    => [ '', '', '', 'https://www.example.org/network/groups/choir/' ],
	'another admin page keeps the home' => [ 'admin', 'manage', '', 'https://www.example.org/network/groups/choir/' ],
];
foreach ( $cases as $label => [ $action, $screen, $component, $expected ] ) {
	$GLOBALS['roster_redirect'] = [ 'group' => true, 'action' => $action, 'admin_screen' => $screen, 'component' => $component ];
	$actual = IARF_BuddyPress_Front_Door::app_url();
	$assert( $expected === $actual, "{$label} goes to {$expected}, got {$actual}" );
}

$GLOBALS['roster_redirect'] = [ 'group' => false, 'action' => '', 'admin_screen' => '', 'component' => 'activity' ];
$assert( 'https://www.example.org/network/activity/' === IARF_BuddyPress_Front_Door::app_url(), 'the activity directory goes to the app' );

$GLOBALS['roster_redirect'] = [ 'group' => false, 'action' => '', 'admin_screen' => '', 'component' => 'xprofile' ];
$assert( '' === IARF_BuddyPress_Front_Door::app_url(), 'a page with no app address is left alone' );

echo "Group roster redirect test passed.\n";
