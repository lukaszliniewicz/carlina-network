<?php
/**
 * REST boundary for share links.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Opening a link is public; making, listing and ending them is for whoever may share the course.
 */
final class IARF_LMS_Share_Link_Controller {
	/**
	 * Permission: the person may share something in this course, or is ending what they once shared.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_share( $request ) {
		if ( ! IARF_LMS_Share_Access::enabled() ) {
			return new WP_Error( 'share_links_off', __( 'Links that open without signing in are switched off.', 'iarf-network' ), array( 'status' => 404 ) );
		}
		if ( ! get_current_user_id() ) {
			return new WP_Error( 'share_link_login_required', __( 'Please sign in first.', 'iarf-network' ), array( 'status' => 401 ) );
		}
		$course = $this->course( $request );
		if ( ! $course ) {
			return new WP_Error( 'course_not_found', __( 'Course not found.', 'iarf-network' ), array( 'status' => 404 ) );
		}
		$rights = IARF_LMS_Share_Link_Service::rights( $course, get_current_user_id() );
		return $rights['whole'] || $rights['units']
			? true
			: new WP_Error( 'share_link_forbidden', __( 'You cannot share links here.', 'iarf-network' ), array( 'status' => 403 ) );
	}

	/**
	 * Active links.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_links( $request ) {
		return $this->answer( IARF_LMS_Share_Link_Service::list_links( $this->course( $request ), get_current_user_id() ) );
	}

	/**
	 * Make a link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_link( $request ) {
		$link = IARF_LMS_Share_Link_Service::create(
			$this->course( $request ),
			get_current_user_id(),
			array(
				'unit_id'      => $request->get_param( 'unit_id' ),
				'days'         => $request->get_param( 'days' ),
				'include_live' => rest_sanitize_boolean( $request->get_param( 'include_live' ) ),
				'note'         => $request->get_param( 'note' ),
			)
		);
		return $this->answer( $link, 201 );
	}

	/**
	 * End a link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function end_link( $request ) {
		return $this->answer( IARF_LMS_Share_Link_Service::end( $this->course( $request ), get_current_user_id(), (int) $request['link_id'] ) );
	}

	/**
	 * Open a link in this browser.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function open_link( $request ) {
		return $this->answer( IARF_LMS_Share_Access::open( $request->get_param( 'token' ) ) );
	}

	/**
	 * The course named in the address, never one named in the body.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return object|null
	 */
	private function course( $request ) {
		$params = $request->get_url_params();
		$course = IARF_LMS_Access_Policy::course( absint( $params['id'] ?? 0 ) );
		return is_object( $course ) ? $course : null;
	}

	/**
	 * A private answer.
	 *
	 * @param array|WP_Error $result Result.
	 * @param int            $status Status on success.
	 * @return WP_REST_Response|WP_Error
	 */
	private function answer( $result, $status = 200 ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$response = new WP_REST_Response( $result, $status );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}
}
