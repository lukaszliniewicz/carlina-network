<?php
/** The list of recommended books: what is stored, who sees it, and what is refused. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
}
final class WP_REST_Response {
	public function __construct( public mixed $data ) {}
}
final class WP_REST_Request implements ArrayAccess {
	public function __construct( private array $params ) {}
	public function offsetExists( mixed $key ): bool { return isset( $this->params[ $key ] ); }
	public function offsetGet( mixed $key ): mixed { return $this->params[ $key ] ?? null; }
	public function offsetSet( mixed $key, mixed $value ): void {}
	public function offsetUnset( mixed $key ): void {}
}

$meta     = [];
$writable = true;
$friends  = true;
$viewer   = 7;
$routes   = [];

function __( string $text, string $domain ): string { return $text; }
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( mixed $data ): WP_REST_Response { return new WP_REST_Response( $data ); }
function register_rest_route( string $namespace, string $path, array $route ): void { $GLOBALS['routes'][ $path ] = $route; }
function get_current_user_id(): int { return $GLOBALS['viewer']; }
function iarf_user_is_approved( int $user_id ): bool { return 9 !== $user_id; }
function bp_is_active( string $component ): bool { return $GLOBALS['friends']; }
function apply_filters( string $hook, mixed $value ): mixed { return $value; }
function sanitize_text_field( string $text ): string { return trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ); }
function wp_slash( array $value ): array {
	return array_map( static fn( mixed $part ): mixed => is_array( $part ) ? wp_slash( $part ) : ( is_string( $part ) ? addslashes( $part ) : $part ), $value );
}
function test_unslash( mixed $value ): mixed {
	return is_array( $value ) ? array_map( 'test_unslash', $value ) : ( is_string( $value ) ? stripslashes( $value ) : $value );
}
function get_user_meta( int $user_id, string $key, bool $single ): mixed { return $GLOBALS['meta'][ $user_id ][ $key ] ?? ''; }
function update_user_meta( int $user_id, string $key, mixed $value ): bool {
	if ( $GLOBALS['writable'] ) {
		$GLOBALS['meta'][ $user_id ][ $key ] = test_unslash( $value );
	}
	return $GLOBALS['writable'];
}

$plugin = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc';
require $plugin . '/profiles/class-profile-books.php';
require $plugin . '/api/class-profile-books-controller.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$controller = new IARF_Profile_Books_Controller();
$controller->register_routes();
$route   = $routes['/members/(?P<id>\d+)/recommended-books'];
$request = static fn( array $items, string $level = 'loggedin', int $id = 7 ): WP_REST_Request => new WP_REST_Request( [ 'id' => (string) $id, 'items' => $items, 'visibility' => $level ] );

$assert( null === IARF_Profile_Books::read( 7, 'owner' ), 'Without the Library there is no such section.' );
$refused = ( $route['callback'] )( $request( [] ) );
$assert( $refused instanceof WP_Error && 404 === $refused->data['status'] && [] === $meta, 'Nor is a list stored.' );

// Declared here and not earlier: until this line the site has no Library.
eval( 'final class Free_Library {}' );

$assert( [ 'items' => [] ] === IARF_Profile_Books::read( 7, 'member' ), 'Nobody has books before adding one.' );
$own = [ 'title' => ' Letters <b>from</b> the \\ hill ', 'author' => 'Ada "A" Nowak', 'url' => 'example.org/letters?utm_source=x', 'why' => str_repeat( 'é', 200 ), 'price' => '9' ];
$answer = ( $route['callback'] )( $request( [ [ 'library_id' => 4, 'title' => 'Ignored', 'why' => 'Yes.' ], $own ], 'friends' ) );
$assert( $answer instanceof WP_REST_Response, 'A list can be saved.' );
$assert(
	[
		[ 'library_id' => 4, 'why' => 'Yes.' ],
		[ 'title' => 'Letters from the \\ hill', 'author' => 'Ada "A" Nowak', 'url' => 'https://example.org/letters', 'why' => str_repeat( 'é', 160 ) ],
	] === $answer->data['recommended_books']['items'],
	'Only known parts are kept, clean and of a sensible length: ' . json_encode( $answer->data )
);
$assert( [ 'level' => 'friends', 'can_change' => true, 'choices' => [ 'loggedin', 'friends', 'adminsonly' ] ] === $answer->data['recommended_books']['visibility'], 'The owner can change who sees it.' );

foreach ( [ 'friend' => true, 'member' => false, 'visitor' => false ] as $relationship => $sees ) {
	$list = IARF_Profile_Books::read( 7, $relationship );
	$assert( $sees === ( null !== $list ), "Shared with friends, for a $relationship." );
	$assert( ! isset( $list['visibility'] ), 'The level itself is only for the owner and administrators.' );
}
$assert( false === IARF_Profile_Books::read( 7, 'administrator' )['visibility']['can_change'], 'Administrators see the level and leave it.' );
$friends = false;
$assert( null === IARF_Profile_Books::read( 7, 'member' ) && null === IARF_Profile_Books::read( 7, 'friend' ), 'Without friendships "my friends" opens nothing.' );
$assert( 'adminsonly' === IARF_Profile_Books::read( 7, 'owner' )['visibility']['level'], 'And the owner is told so.' );
$assert( ( $route['callback'] )( $request( [], 'friends' ) ) instanceof WP_Error, 'Nor can it be chosen.' );
$friends = true;

$before = $meta;
foreach ( [
	'too many'          => array_fill( 0, 7, [ 'library_id' => 1 ] ),
	'no title'          => [ [ 'author' => 'Somebody' ] ],
	'not a book'        => [ 'Tide' ],
	'not a number'      => [ [ 'library_id' => '4 OR 1' ] ],
	'a script address'  => [ [ 'title' => 'A', 'url' => 'javascript:alert(1)' ] ],
	'an inside address' => [ [ 'title' => 'A', 'url' => 'http://localhost/' ] ],
] as $what => $items ) {
	$refused = ( $route['callback'] )( $request( $items ) );
	$assert( $refused instanceof WP_Error && 400 === $refused->data['status'], "Refused: $what." );
}
$assert( $before === $meta, 'A refused list changes nothing.' );

$assert( ( $route['permission_callback'] )( $request( [] ) ), 'Members keep their own list.' );
$assert( ! ( $route['permission_callback'] )( $request( [], 'loggedin', 8 ) ), 'And nobody else’s.' );
foreach ( [ 0, 9 ] as $viewer ) {
	$assert( ! ( $route['permission_callback'] )( $request( [], 'loggedin', $viewer ) ), 'Visitors and accounts awaiting approval keep none.' );
}

$written_by_hand = $meta;
$meta[7]['iarf_profile_books'] = [ 'level' => 'loggedin', 'items' => [ [ 'title' => 'Tide', 'author' => '', 'url' => 'javascript:alert(1)', 'why' => '' ] ] ];
$assert( '' === IARF_Profile_Books::read( 7, 'owner' )['items'][0]['url'], 'An address that never went through this route is checked all the same.' );
$meta = $written_by_hand;

$writable = false;
$refused  = ( $route['callback'] )( $request( [] ) );
$assert( $refused instanceof WP_Error && 500 === $refused->data['status'], 'A list that was not stored is not reported as saved.' );

echo "Profile books checks passed.\n";
