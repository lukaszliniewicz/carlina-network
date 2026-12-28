<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Lets members keep the list of books on their own profile page. */
final class IARF_Profile_Books_Controller {
	public function register_routes(): void {
		register_rest_route( 'iarf/v1', '/members/(?P<id>\d+)/recommended-books', [
			'methods'             => 'PUT',
			'callback'            => [ $this, 'save' ],
			'permission_callback' => [ $this, 'is_owner' ],
			'args'                => [
				'items'      => [
					'type'     => 'array',
					'items'    => [ 'type' => 'object' ],
					'maxItems' => IARF_Profile_Books::MOST,
					'required' => true,
				],
				'visibility' => [ 'type' => 'string', 'enum' => [ 'loggedin', 'friends', 'adminsonly' ], 'required' => true ],
			],
			'iarf_mcp'            => [
				'summary'      => 'Replace the books recommended on your own profile page: up to six, in order. Each is {library_id, why} for a Library book, or {title, author, url, why}.',
				'side_effects' => 'Replaces the whole list and its visibility level. Creates nothing in the Library.',
				'privacy'      => 'Signed-in, approved members can change only their own list. Visibility says who sees it; for a Library book the Library also decides whether each reader may see the book.',
			],
		] );
	}

	public function is_owner( WP_REST_Request $request ): bool {
		$user_id = get_current_user_id();
		return $user_id > 0 && $user_id === (int) $request['id'] && iarf_user_is_approved( $user_id );
	}

	public function save( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! IARF_Profile_Books::available() ) {
			return new WP_Error( 'profile_books_unavailable', __( 'Book lists need the Library, which this site does not have.', 'iarf-network' ), [ 'status' => 404 ] );
		}
		$user_id = (int) $request['id'];
		$saved   = IARF_Profile_Books::save( $user_id, $request['items'], $request['visibility'] );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		return rest_ensure_response( [ 'recommended_books' => IARF_Profile_Books::read( $user_id, IARF_Profile_Visibility::OWNER ) ] );
	}
}
