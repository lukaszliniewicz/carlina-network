<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/profiles/class-profile-cover.php';

/** Lets members choose, place, replace and remove the cover of their own profile page. */
final class IARF_Profile_Cover_Controller {
	public function register_routes(): void {
		register_rest_route( 'iarf/v1', '/members/(?P<id>\d+)/cover', [
			'methods'             => 'PUT',
			'callback'            => [ $this, 'choose' ],
			'permission_callback' => [ $this, 'is_owner' ],
			'args'                => [
				'art'      => [ 'type' => 'string', 'pattern' => IARF_Profile_Cover::ART ],
				'position' => [
					'type'       => 'object',
					'properties' => [
						'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
						'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
					],
				],
			],
			'iarf_mcp'            => [
				'summary'      => 'Choose one of the drawn covers for your own profile page, by its name, or move your own cover picture.',
				'side_effects' => 'Choosing a drawing deletes your cover picture. A position changes only how the picture is placed.',
				'privacy'      => 'Signed-in, approved members can change only their own cover. Every approved member who can open the profile sees it.',
			],
		] );
		register_rest_route( 'iarf/v1', '/members/(?P<id>\d+)/cover/picture', [
			'methods'             => 'POST',
			'callback'            => [ $this, 'upload_picture' ],
			'permission_callback' => [ $this, 'is_owner' ],
			'args'                => [
				'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
				'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ],
			],
		] );
		register_rest_route( 'iarf/v1', '/members/(?P<id>\d+)/cover', [
			'methods'             => 'DELETE',
			'callback'            => [ $this, 'reset_cover' ],
			'permission_callback' => [ $this, 'can_reset' ],
		] );
	}

	public function is_owner( WP_REST_Request $request ): bool {
		$user_id = get_current_user_id();
		return $user_id > 0 && $user_id === (int) $request['id'] && iarf_user_is_approved( $user_id );
	}

	public function can_reset( WP_REST_Request $request ): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! iarf_user_is_approved( $user_id ) ) {
			return false;
		}
		return $user_id === (int) $request['id'] || iarf_user_is_site_administrator( $user_id );
	}

	public function choose( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id  = (int) $request['id'];
		$art      = $request['art'] ?? null;
		$position = $request['position'] ?? null;
		if ( null !== $art && null === $position ) {
			if ( ! IARF_Profile_Cover::choose( $user_id, (string) $art ) ) {
				return new WP_Error( 'profile_cover_not_saved', __( 'Your cover could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
			}
		} elseif ( is_array( $position ) && null === $art && array_key_exists( 'x', $position ) && array_key_exists( 'y', $position ) ) {
			$saved = IARF_Profile_Cover::set_position( $user_id, $position['x'], $position['y'] );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		} else {
			return new WP_Error( 'profile_cover_invalid', __( 'Choose a drawing or a position for your cover picture.', 'iarf-network' ), [ 'status' => 400 ] );
		}
		return rest_ensure_response( [ 'cover' => IARF_Profile_Cover::read( $user_id, $user_id ) ] );
	}

	public function upload_picture( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = (int) $request['id'];
		$files   = $request->get_file_params();
		if ( [] === $files && self::body_exceeds_post_limit( $request ) ) {
			return IARF_Profile_Cover_Picture_Service::too_large();
		}
		$file    = is_array( $files['file'] ?? null ) ? $files['file'] : [];
		$stored  = IARF_Profile_Cover_Picture_Service::upload( $user_id, $file, $request['x'] ?? null, $request['y'] ?? null );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		$cover = IARF_Profile_Cover::read( $user_id, $user_id );
		if ( null === $cover ) {
			return new WP_Error( 'profile_cover_not_saved', __( 'Your cover could not be saved.', 'iarf-network' ), [ 'status' => 500 ] );
		}
		return rest_ensure_response( [ 'cover' => $cover ] );
	}

	/** PHP drops every field and file of a request over post_max_size, so only the length of the body is left to read. */
	private static function body_exceeds_post_limit( WP_REST_Request $request ): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) );
		return $limit > 0 && (int) $request->get_header( 'content-length' ) > $limit;
	}

	public function reset_cover( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = (int) $request['id'];
		$reset   = IARF_Profile_Cover::reset( $user_id );
		if ( is_wp_error( $reset ) ) {
			return $reset;
		}
		return rest_ensure_response( [ 'cover' => null ] );
	}
}
