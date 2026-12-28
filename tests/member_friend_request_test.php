<?php
/**
 * A friend request names an approved member who exists, never the caller, and as a whole number. The list of requests
 * holds what the caller can answer, and nobody else's.
 */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_data(): mixed { return $this->data; }
}

final class WP_REST_Request {
	public function __construct( private array $params ) {}
	public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
}

$GLOBALS['friend_test'] = [
	'current'  => 7,
	'users'    => [ 7, 8, 9 ],
	'approved' => [ 7, 8 ],
	'calls'    => [],
	'routes'   => [],
];

function __( string $text, string $domain = 'default' ): string { return $text; }
// The sign-up route lists the site's languages: an English site that names no others.
function get_option( string $name, mixed $default = false ): mixed { return $default; }
function get_locale(): string { return 'en_US'; }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { return $value; }
function get_current_user_id(): int { return $GLOBALS['friend_test']['current']; }
function get_userdata( $user_id ): object|false {
	return in_array( (int) $user_id, $GLOBALS['friend_test']['users'], true ) ? (object) [ 'ID' => (int) $user_id, 'display_name' => 'Member ' . (int) $user_id, 'user_nicename' => 'member-' . (int) $user_id ] : false;
}
function iarf_user_is_approved( $user_id ): bool {
	return in_array( (int) $user_id, $GLOBALS['friend_test']['approved'], true );
}
// Untyped on purpose: the service must already pass a whole number, as BuddyPress compares ids strictly.
function friends_add_friend( $initiator_id, $friend_id ): bool {
	$GLOBALS['friend_test']['calls'][] = [ $initiator_id, $friend_id ];
	return true;
}
function register_rest_route( string $namespace, string $route, array $args ): bool {
	$GLOBALS['friend_test']['routes'][ $route ] = $args;
	return true;
}

function friend_test_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';

$service = new IARF_Member_Service();

$unknown = $service->friend_add( new WP_REST_Request( [ 'friend_id' => 99 ] ) );
friend_test_assert( $unknown instanceof WP_Error && 'not_found' === $unknown->get_error_code(), 'An unknown member is refused as not found.' );
friend_test_assert( 404 === ( $unknown->get_error_data()['status'] ?? null ), 'An unknown member is refused with a 404.' );

$unapproved = $service->friend_add( new WP_REST_Request( [ 'friend_id' => 9 ] ) );
friend_test_assert( $unapproved instanceof WP_Error && 'not_found' === $unapproved->get_error_code(), 'An unapproved member is refused exactly as an unknown one.' );
friend_test_assert( [] === $GLOBALS['friend_test']['calls'], 'A refused request creates no friendship.' );

$self = $service->friend_add( new WP_REST_Request( [ 'friend_id' => '7' ] ) );
friend_test_assert( $self instanceof WP_Error && 'self_friend' === $self->get_error_code(), 'A member cannot befriend themselves, even as text.' );
friend_test_assert( [] === $GLOBALS['friend_test']['calls'], 'Befriending oneself creates no friendship.' );

$accepted = $service->friend_add( new WP_REST_Request( [ 'friend_id' => '8' ] ) );
friend_test_assert( is_array( $accepted ) && true === ( $accepted['success'] ?? null ), 'An approved member can be sent a request.' );
friend_test_assert( [ [ 7, 8 ] ] === $GLOBALS['friend_test']['calls'], 'The request names both members as whole numbers.' );

( new IARF_Member_Controller( $service ) )->register_routes();
$args = $GLOBALS['friend_test']['routes']['/friends/add']['args'] ?? null;
friend_test_assert( is_array( $args ) && 'integer' === ( $args['friend_id']['type'] ?? null ), 'The route declares friend_id as an integer.' );
friend_test_assert( true === ( $args['friend_id']['required'] ?? null ), 'The route requires friend_id.' );

// The list: what waits for the caller's answer, and only that.
function rest_ensure_response( mixed $data ): mixed { return $data; }
function wp_unslash( mixed $value ): mixed { return $value; }
function iarf_unapproved_user_ids(): array|false { return $GLOBALS['friend_test']['unapproved']; }
function iarf_get_extended_member_data( int $user_id, int $viewer_id ): array {
	$GLOBALS['friend_test']['card_reads'][] = [ $user_id, $viewer_id ];
	return [ 'chapter' => 'Chapter of ' . $user_id ];
}
function bp_core_fetch_avatar( array $args ): string { return 'https://example.test/' . $args['item_id'] . '-' . $args['type'] . '.png'; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-member-card-lines.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-bp-rest-date-offsets.php';

/** Answers as BuddyPress does: the friendships of one person, narrowed by the filters. */
final class BP_Friends_Friendship {
	public static int $initiator = 0;
	public int $initiator_user_id;
	public function __construct( int $id ) { $this->initiator_user_id = self::$initiator; }
	public static function get_friendships( int $user_id, array $filters ): array {
		return array_filter( $GLOBALS['friend_test']['friendships'], static function ( object $row ) use ( $user_id, $filters ): bool {
			if ( ! in_array( $user_id, [ $row->initiator_user_id, $row->friend_user_id ], true ) ) return false;
			foreach ( $filters as $name => $value ) if ( $row->$name !== $value ) return false;
			return true;
		} );
	}
}
$row = static fn( int $id, int $from, int $to, bool $confirmed ): object => (object) [
	'id' => $id, 'initiator_user_id' => $from, 'friend_user_id' => $to, 'is_confirmed' => $confirmed, 'date_created' => '2026-07-04 14:53:19',
];
$GLOBALS['friend_test']['friendships'] = [
	$row( 1, 8, 7, false ),
	$row( 2, 7, 8, false ),  // The caller's own request to somebody else.
	$row( 3, 8, 7, true ),   // Friends already.
	$row( 4, 9, 7, false ),  // From an account that is not approved.
	$row( 5, 55, 7, false ), // From an account that is gone.
	$row( 6, 8, 9, false ),  // Between two other people.
];
$GLOBALS['friend_test']['unapproved'] = [ 9 ];
friend_test_assert(
	[ [
		'id' => 1, 'user_id' => 8, 'name' => 'Member 8', 'slug' => 'member-8', 'avatar' => 'https://example.test/8-full.png',
		'card' => [ [ 'label' => 'Chapter of 8', 'icon' => 'users' ] ], 'date' => '2026-07-04T14:53:19+00:00',
	] ] === $service->get_my_friend_requests(),
	'The list holds the one request the caller can answer, and says who sent it and when.'
);
friend_test_assert( [ [ 8, 7 ] ] === $GLOBALS['friend_test']['card_reads'], "The sender's card is read as the caller may see it." );

$GLOBALS['friend_test']['unapproved'] = false;
$unread = $service->get_my_friend_requests();
friend_test_assert( $unread instanceof WP_Error && 503 === ( $unread->get_error_data()['status'] ?? null ), 'When it is not known who is approved, the list says so.' );

$GLOBALS['friend_test']['current'] = 0;
friend_test_assert( [] === $service->get_my_friend_requests(), 'A visitor has no requests.' );
friend_test_assert( isset( $GLOBALS['friend_test']['routes']['/members/me/friend-requests'] ), 'The list has its route.' );

// The answers. A request may be withdrawn or accepted elsewhere while its row is still on the screen.
/** What BuddyPress did, for one friendship in a given state: none, 'asked' (by 8), 'sent' (by 7) or 'friends'. */
$GLOBALS['friend_test']['current'] = 7;
$GLOBALS['friend_test']['state']   = '';
function friends_get_friendship_id( $user_id, $friend_id ): int|false { return '' === $GLOBALS['friend_test']['state'] ? false : 5; }
function friends_check_friendship( $user_id, $friend_id ): bool { return 'friends' === $GLOBALS['friend_test']['state']; }
function friends_accept_friendship( $id ): bool { $GLOBALS['friend_test']['did'][] = 'accept'; return 'asked' === $GLOBALS['friend_test']['state']; }
function friends_remove_friend( $user_id, $friend_id ): bool { $GLOBALS['friend_test']['did'][] = 'remove'; return true; }
function friends_withdraw_friendship( $user_id, $friend_id ): bool { $GLOBALS['friend_test']['did'][] = 'withdraw'; return true; }
function friends_reject_friendship( $id ): bool { $GLOBALS['friend_test']['did'][] = 'reject'; return true; }
$answer = static function ( string $state, string $method, array $more = [] ) use ( $service ): string {
	$GLOBALS['friend_test']['state'] = $state;
	$GLOBALS['friend_test']['did']   = [];
	BP_Friends_Friendship::$initiator = 'sent' === $state ? 7 : 8;
	$result = $service->$method( new WP_REST_Request( [ 'friend_id' => 8 ] + $more ) );
	return ( $result instanceof WP_Error ? $result->get_error_code() . ' ' . $result->get_error_data()['status'] : 'done' ) . ': ' . implode( ',', $GLOBALS['friend_test']['did'] );
};
$only = [ 'request_only' => true ];
foreach ( [
	[ 'done: accept', $answer( 'asked', 'friend_accept' ), 'A waiting request is accepted.' ],
	[ 'done: ', $answer( 'friends', 'friend_accept' ), 'A request accepted a moment ago counts as accepted.' ],
	[ 'not_found 404: ', $answer( '', 'friend_accept' ), 'A request that was withdrawn cannot be accepted.' ],
	[ 'done: reject', $answer( 'asked', 'friend_remove', $only ), 'A waiting request is declined.' ],
	[ 'done: withdraw', $answer( 'sent', 'friend_remove', $only ), "The caller's own request is taken back." ],
	[ 'already_friends 409: ', $answer( 'friends', 'friend_remove', $only ), 'Declining does not end a friendship.' ],
	[ 'done: ', $answer( '', 'friend_remove', $only ), 'A request that is gone needs no declining.' ],
	[ 'done: remove', $answer( 'friends', 'friend_remove' ), 'A friendship is ended when that is what was asked.' ],
	[ 'failed 500: ', $answer( '', 'friend_remove' ), 'There is no friendship to end.' ],
] as [ $expected, $got, $message ] ) friend_test_assert( $expected === $got, "$message Got: $got" );

echo "Member friend request tests passed.\n";
