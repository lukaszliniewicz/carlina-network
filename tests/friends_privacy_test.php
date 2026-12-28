<?php
/** Whose friend somebody is stays with that person: BuddyPress's three collections answer only for the reader. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
	public function get_error_code(): string { return $this->code; }
}

/** A request with a route and its parameters. */
final class Friends_Privacy_Request {
	public function __construct( private string $route, private array $params, public bool $from_client = true ) {}
	public function get_route(): string { return $this->route; }
	public function get_param( string $name ): mixed { return $this->params[ $name ] ?? null; }
}

$GLOBALS['friends_privacy'] = [ 'viewer' => 7, 'filters' => [] ];

function __( string $text, string $domain = 'default' ): string { return $text; }
function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): bool {
	$GLOBALS['friends_privacy']['filters'][ $hook ][] = $callback;
	return true;
}
function get_current_user_id(): int { return $GLOBALS['friends_privacy']['viewer']; }
function iarf_user_is_site_administrator( int $user_id ): bool { return 99 === $user_id; }
function current_user_can( string $capability ): bool { return false; }
function iarf_rest_is_client_request( Friends_Privacy_Request $request ): bool { return $request->from_client; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-query-privacy-service.php';
IARF_Member_Query_Privacy_Service::instance();

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) throw new RuntimeException( $message );
};
/** The answer of BuddyPress's own permission check after the filters of that collection. */
$answer = static function ( string $collection, Friends_Privacy_Request $request, mixed $allowed = true ): mixed {
	foreach ( $GLOBALS['friends_privacy']['filters'][ "bp_rest_{$collection}_get_items_permissions_check" ] ?? [] as $callback ) $allowed = $callback( $allowed, $request );
	return $allowed;
};
$refused = static fn( mixed $result ): bool => $result instanceof WP_Error && 'friends_private' === $result->get_error_code() && 403 === $result->data['status'];

$asks = [
	'friends'  => static fn( array $more ) => new Friends_Privacy_Request( '/buddypress/v1/friends', $more ),
	'members'  => static fn( array $more ) => new Friends_Privacy_Request( '/buddypress/v1/members', $more ),
	'activity' => static fn( array $more ) => new Friends_Privacy_Request( '/buddypress/v1/activity', $more + [ 'scope' => 'friends' ] ),
];
foreach ( $asks as $collection => $ask ) {
	$check( $refused( $answer( $collection, $ask( [ 'user_id' => 8 ] ) ) ), "$collection: another member's friends are refused." );
	$check( $refused( $answer( $collection, $ask( [ 'user_id' => '8' ] ) ) ), "$collection: a number written as text is refused as well." );
	$check( true === $answer( $collection, $ask( [ 'user_id' => 7 ] ) ), "$collection: the reader sees their own." );
	$check( true === $answer( $collection, $ask( [] ) ), "$collection: without a user_id nothing changes." );

	$GLOBALS['friends_privacy']['viewer'] = 99;
	$check( true === $answer( $collection, $ask( [ 'user_id' => 8 ] ) ), "$collection: a site administrator may read them." );
	$GLOBALS['friends_privacy']['viewer'] = 7;

	$earlier = new WP_Error( 'earlier', 'Refused before.' );
	$check( $earlier === $answer( $collection, $ask( [ 'user_id' => 8 ] ), $earlier ), "$collection: an earlier refusal stands." );

	$own              = $ask( [ 'user_id' => 8 ] );
	$own->from_client = false;
	$check( true === $answer( $collection, $own ), "$collection: the plugin's own reads are not affected." );
}
foreach ( [ null, 'just-me', 'groups' ] as $scope ) {
	$check( true === $answer( 'activity', new Friends_Privacy_Request( '/buddypress/v1/activity', [ 'user_id' => 8, 'scope' => $scope ] ) ), "A member's posts stay readable." );
}

// The lists of BuddyPress's own templates, which it also answers in the background.
function current_filter(): string { return $GLOBALS['friends_privacy']['hook']; }
function wp_parse_list( mixed $list ): array { return is_array( $list ) ? $list : preg_split( '/[\s,]+/', (string) $list, -1, PREG_SPLIT_NO_EMPTY ); }
function add_action( string $hook, callable $callback, int $priority = 10, int $accepted = 1 ): bool { return add_filter( $hook, $callback, $priority, $accepted ); }
function remove_action( string $hook, string $callback, int $priority = 10 ): bool { $GLOBALS['friends_privacy']['removed'][] = [ $hook, $callback, $priority ]; return true; }
$listed = static function ( string $list, array $args ): array {
	$GLOBALS['friends_privacy']['hook'] = "bp_after_has_{$list}_parse_args";
	foreach ( $GLOBALS['friends_privacy']['filters'][ $GLOBALS['friends_privacy']['hook'] ] as $callback ) $args = $callback( $args );
	return $args;
};
$plain = [ 'user_id' => 8, 'include' => false ];
$check( [ 0 ] === $listed( 'members', $plain )['include'], "Nobody is listed as another member's friend." );
$check( [ 'user_id' => 7, 'include' => false ] === $listed( 'members', [ 'user_id' => 7, 'include' => false ] ), "The reader's own friends are listed." );
$check( [ 'user_id' => 0, 'include' => false ] === $listed( 'members', [ 'user_id' => 0, 'include' => false ] ), 'The list of all members stays as it is.' );
$check( 'just-me' === $listed( 'activities', [ 'user_id' => 8, 'scope' => 'groups,friends' ] )['scope'], "What another member's friends posted is not listed." );
$check( 'groups' === $listed( 'activities', [ 'user_id' => 8, 'scope' => 'groups' ] )['scope'], 'Other lists of posts stay as they are.' );
$GLOBALS['friends_privacy']['viewer'] = 99;
$check( $plain === $listed( 'members', $plain ), 'A site administrator may read them.' );

$GLOBALS['friends_privacy']['filters']['bp_init'][0]();
$check( [ [ 'friends_friendship_accepted', 'bp_friends_friendship_accepted_activity', 10 ] ] === $GLOBALS['friends_privacy']['removed'], 'A new friendship is not posted for everybody.' );

echo "Friends privacy tests passed ($checks checks).\n";
