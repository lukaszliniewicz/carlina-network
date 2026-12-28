<?php
/** A pending group invitation names the member who sent it and when, read from the invitation itself. */

declare( strict_types = 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = [] ) {}
}

final class WP_REST_Request {
	public function __construct( private array $params = [] ) {}
	public function get_param( string $key ): mixed { return $this->params[ $key ] ?? null; }
}

final class WP_REST_Response {
	public function __construct( public mixed $data ) {}
	public function get_data(): mixed { return $this->data; }
}

// Shaped as BuddyPress returns them: a group has no inviter or date, an invitation row has both.
$GLOBALS['invite_test'] = [
	'names'   => [ 12 => 'Ana Smith' ],
	'groups'  => [ 3 => (object) [ 'id' => 3, 'name' => 'Friends\\\'s Chapter', 'slug' => 'chapter-friends' ] ],
	'invites' => [
		(object) [ 'user_id' => 7, 'item_id' => 3, 'inviter_id' => 12, 'date_modified' => '2026-12-20 10:00:00', 'invite_sent' => 1 ],
		(object) [ 'user_id' => 7, 'item_id' => 3, 'inviter_id' => 9, 'date_modified' => '2026-12-01 08:00:00', 'invite_sent' => 1 ],
	],
];

function __( string $text, string $domain = 'default' ): string { return $text; }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES ); }
function get_current_user_id(): int { return 7; }
function bp_core_get_user_displayname( $user_id ) {
	return $GLOBALS['invite_test']['names'][ (int) $user_id ] ?? false;
}
function bp_core_fetch_avatar( array $args ): string { return 'https://example.test/avatar.png'; }
function rest_ensure_response( $data ): WP_REST_Response { return new WP_REST_Response( $data ); }
function groups_get_invites_for_user( int $user_id, int $limit ): array {
	return [ 'groups' => array_values( $GLOBALS['invite_test']['groups'] ), 'total' => count( $GLOBALS['invite_test']['groups'] ) ];
}
function groups_get_invites( array $args ): array {
	return array_values( array_filter( $GLOBALS['invite_test']['invites'], static function ( $invite ) use ( $args ): bool {
		return $invite->user_id === ( $args['user_id'] ?? null )
			&& ( 'sent' !== ( $args['invite_sent'] ?? '' ) || 1 === $invite->invite_sent );
	} ) );
}

function invite_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/api/class-bp-rest-date-offsets.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';

$response = ( new IARF_Member_Service() )->get_my_group_invites( new WP_REST_Request() );
$items = $response->get_data();

invite_assert( 1 === count( $items ), 'One group with pending invitations is listed once.' );
invite_assert( "Friends's Chapter" === $items[0]['group_name'], 'The invitation names the group as it reads: ' . $items[0]['group_name'] );
invite_assert( 'Ana Smith' === $items[0]['inviter_name'], 'The invitation names the member who sent the latest invitation: ' . $items[0]['inviter_name'] );
invite_assert( '2026-12-20T10:00:00+00:00' === $items[0]['date_modified'], 'The invitation carries the date it was sent: ' . var_export( $items[0]['date_modified'], true ) );

echo "Member group invitation tests passed.\n";
