<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** REST boundary for read-only draft-preview grants. */
final class IARF_LMS_Course_Preview_Controller {
    private $service;

    public function __construct() {
        $this->service = new IARF_LMS_Course_Preview_Service();
    }

    public function can_manage_preview_access( $request ) {
        $course_id = absint( $request->get_param( 'id' ) );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $user_id = get_current_user_id();
        if ( ! $user_id ) return new WP_Error( 'preview_login_required', 'Sign in before managing draft preview access.', [ 'status' => 401 ] );
        return $this->service->can_grant( $course, $user_id )
            ? true
            : new WP_Error( 'preview_access_forbidden', 'Only a course manager may manage draft preview access.', [ 'status' => 403 ] );
    }

    public function list_grants( $request ) {
        $result = $this->service->list_grants(
            absint( $request->get_param( 'id' ) ),
            get_current_user_id()
        );
        return $this->response( $result );
    }

    public function create_grant( $request ) {
        $params = (array) $request->get_json_params();
        $target = absint( $request->get_param( 'user_id' ) ?: ( $params['user_id'] ?? 0 ) );
        $duration = absint( $params['duration_days'] ?? IARF_LMS_Course_Preview_Service::DEFAULT_DURATION_DAYS );
        if ( $duration < 1 ) $duration = IARF_LMS_Course_Preview_Service::DEFAULT_DURATION_DAYS;
        $result = $this->service->grant_access(
            absint( $request->get_param( 'id' ) ),
            $target,
            get_current_user_id(),
            $duration
        );
        return $this->response( $result );
    }

    public function delete_grant( $request ) {
        $result = $this->service->revoke_access(
            absint( $request->get_param( 'id' ) ),
            absint( $request->get_param( 'user_id' ) ),
            get_current_user_id()
        );
        return $this->response( $result );
    }

    private function response( $result ) {
        if ( is_wp_error( $result ) ) return $result;
        $response = rest_ensure_response( $result );
        if ( $response instanceof WP_REST_Response ) {
            $response->header( 'Cache-Control', 'no-store, private' );
        }
        return $response;
    }
}
