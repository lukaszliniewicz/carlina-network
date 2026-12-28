<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );

function add_action( ...$args ) {}
function add_filter( ...$args ) {}
function __( $text, $domain = '' ) { return $text; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function bp_members_get_user_url( $user_id ) {
	return 'https://example.test/network/members/member-' . (int) $user_id . '/';
}
function bp_core_get_user_displayname( $user_id ) {
	return 'Member ' . (int) $user_id;
}

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/notifications/core.php';

function friend_request_link_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Friend request notification link test failed: {$message}\n" );
		exit( 1 );
	}
}

$request = iarf_format_notification_manual( 'friends', 'friendship_request', 42, 0 );
friend_request_link_assert(
	'https://example.test/network/members/member-42/' === $request['link'],
	'the friend request must link to the sender profile where Accept lives'
);
friend_request_link_assert(
	'Member 42 wants to be friends with you' === $request['text'],
	'the friend request text must name the sender'
);

$accepted = iarf_format_notification_manual( 'friends', 'friendship_accepted', 42, 0 );
friend_request_link_assert(
	'https://example.test/network/members/member-42/' === $accepted['link'],
	'acceptance must keep the sender profile link'
);

echo "friend request notification links to the sender profile\n";
