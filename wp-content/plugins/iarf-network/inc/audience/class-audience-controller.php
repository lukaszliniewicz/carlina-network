<?php
/**
 * REST boundary for course audience statistics.
 *
 * @package IARF_Network
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public counting and the two private report reads.
 */
final class IARF_Audience_Controller {
	/**
	 * Register the three audience routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			'iarf-lms/v1',
			'/courses/(?P<id>\d+)/audience',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'record' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'events' => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => 20,
						'items'    => array( 'type' => 'object' ),
					),
				),
			)
		);
		register_rest_route(
			'iarf-lms/v1',
			'/courses/(?P<id>\d+)/management/audience',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'course_report' ),
				'permission_callback' => array( $this, 'can_view_analytics' ),
				'args'                => array(
					'period' => array( 'type' => 'string' ),
				),
			)
		);
		register_rest_route(
			'iarf/v1',
			'/admin/stats/courses',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'admin_courses' ),
				'permission_callback' => array( $this, 'can_view_admin' ),
				'args'                => array(
					'period' => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Management course report permission: the learning-analytics rule,
	 * without requiring the learning rollups feature.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function can_view_analytics( $request ) {
		if ( ! IARF_Audience_Recorder::enabled() ) {
			return new WP_Error( 'audience_disabled', 'Audience statistics are switched off.', array( 'status' => 404 ) );
		}
		$course_id = $this->course_id( $request );
		if ( is_wp_error( $course_id ) ) {
			return $course_id;
		}
		$course = IARF_LMS_Access_Policy::course( $course_id );
		if ( ! $course ) {
			return new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
		}
		return IARF_LMS_Access_Policy::can_view_learning_analytics( $course, get_current_user_id() )
			? true
			: new WP_Error( 'learning_analytics_forbidden', 'You cannot view learning analytics for this item.', array( 'status' => 403 ) );
	}

	/**
	 * Administrator list permission.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_view_admin( $request ) {
		unset( $request );
		if ( ! IARF_Audience_Recorder::enabled() ) {
			return new WP_Error( 'audience_disabled', 'Audience statistics are switched off.', array( 'status' => 404 ) );
		}
		return current_user_can( 'manage_options' );
	}

	/**
	 * Record a batch of audience events.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function record( $request ) {
		if ( ! IARF_Audience_Recorder::enabled() ) {
			return $this->respond( array( 'counted' => 0 ) );
		}
		$user_id = (int) get_current_user_id();
		$course_id = $this->course_id( $request );
		if ( is_wp_error( $course_id ) ) {
			return $course_id;
		}
		$events = $this->request_events( $request );
		if ( is_wp_error( $events ) ) {
			return $events;
		}
		return $this->respond( array( 'counted' => (int) IARF_Audience_Recorder::record( $course_id, $events, $user_id ) ) );
	}

	/**
	 * Report one course.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function course_report( $request ) {
		if ( ! IARF_Audience_Recorder::enabled() ) {
			return new WP_Error( 'audience_disabled', 'Audience statistics are switched off.', array( 'status' => 404 ) );
		}
		$course_id = $this->course_id( $request );
		if ( is_wp_error( $course_id ) ) {
			return $course_id;
		}
		$course = IARF_LMS_Access_Policy::course( $course_id );
		if ( ! $course ) {
			return new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
		}
		$report = ( new IARF_Audience_Report() )->course_report( $course_id, $request->get_param( 'period' ) );
		return is_wp_error( $report ) ? $report : $this->respond( $report );
	}

	/**
	 * Administrator course list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function admin_courses( $request ) {
		if ( ! IARF_Audience_Recorder::enabled() ) {
			return new WP_Error( 'audience_disabled', 'Audience statistics are switched off.', array( 'status' => 404 ) );
		}
		$report = ( new IARF_Audience_Report() )->admin_courses( $request->get_param( 'period' ) );
		return is_wp_error( $report ) ? $report : $this->respond( $report );
	}

	/**
	 * Validate the counting body's structure.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	private function request_events( $request ) {
		$params = (array) $request->get_json_params();
		if ( ! array_key_exists( 'events', $params ) ) {
			return $this->invalid_events();
		}
		$events = $params['events'];
		if ( ! is_array( $events ) || ! array_is_list( $events ) || count( $events ) < 1 || count( $events ) > 20 ) {
			return $this->invalid_events();
		}
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || array_is_list( $event ) ) {
				return $this->invalid_events();
			}
			$object = $event['object'] ?? null;
			$id     = $event['id'] ?? null;
			$metric = $event['metric'] ?? null;
			if ( ! is_string( $object ) || '' === $object || ! is_string( $metric ) || '' === $metric || ! is_int( $id ) || $id < 1 ) {
				return $this->invalid_events();
			}
		}
		return $events;
	}

	/**
	 * Error for a wrong counting body shape.
	 *
	 * @return WP_Error
	 */
	private function invalid_events() {
		return new WP_Error( 'audience_invalid_events', 'The events body is invalid.', array( 'status' => 400 ) );
	}

	/**
	 * The course id from the URL segment only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return int|WP_Error
	 */
	private function course_id( $request ) {
		$params = (array) $request->get_url_params();
		$value  = $params['id'] ?? $request->get_param( 'id' );
		if ( is_int( $value ) && $value > 0 ) {
			return $value;
		}
		if ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 ) {
			return (int) $value;
		}
		return new WP_Error( 'lms_route_segment_invalid', 'The requested item was not found in this address.', array( 'status' => 400, 'field' => 'id' ) );
	}

	/**
	 * A private no-store REST response.
	 *
	 * @param mixed $data   Response data.
	 * @param int   $status HTTP status.
	 * @return WP_REST_Response
	 */
	private function respond( $data, $status = 200 ) {
		$response = rest_ensure_response( $data );
		if ( $response instanceof WP_REST_Response ) {
			if ( 200 !== $status ) {
				$response->set_status( $status );
			}
			$response->header( 'Cache-Control', 'no-store, private' );
		}
		return $response;
	}
}
