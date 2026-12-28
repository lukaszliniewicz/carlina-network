<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for private course staff relationships. */
final class IARF_LMS_Course_Staff_Controller {
    use IARF_LMS_Route_Params;

    private $service;

    public function __construct() {
        $this->service = new IARF_LMS_Course_Staff_Service();
    }

    public function can_view( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'course_staff', $course_id ) ) {
            return new WP_Error( 'course_staff_disabled', 'Course-scoped staff management is not enabled for this item.', [ 'status' => 503 ] );
        }
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_manage_course_staff( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'course_staff_forbidden', 'You cannot view private staff settings for this course.', [ 'status' => 403 ] );
    }

    public function list_staff( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->list_for_course( $course_id, (bool) $request->get_param( 'include_inactive' ) );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function save_staff( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $params = (array) $request->get_json_params();
        // The /staff/{user_id} route addresses the member in the URL; the
        // collection POST carries user_id as a genuine body field.
        $route_user_id = $this->lms_route_id_optional( $request, 'user_id' );
        if ( is_wp_error( $route_user_id ) ) return $route_user_id;
        $user_id = null !== $route_user_id ? $route_user_id : absint( $params['user_id'] ?? 0 );
        $result = $this->service->save( $course_id, $user_id, $params, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function deactivate_staff( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $user_id = $this->lms_route_id( $request, 'user_id' );
        if ( is_wp_error( $user_id ) ) return $user_id;
        $params = (array) $request->get_json_params();
        $result = $this->service->deactivate(
            $course_id,
            $user_id,
            get_current_user_id(),
            (string) ( $params['reason'] ?? '' )
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( [ 'success' => true ] );
    }

    public function search_candidates( $request ) {
        return rest_ensure_response( [
            'users' => $this->service->search_candidates( $request->get_param( 'search' ), $request->get_param( 'per_page' ) ?: 20 ),
        ] );
    }

    /**
     * Candidate search for grant UIs. Course managers may search users to
     * grant read-only draft preview even when the course-staff feature flag
     * is off for an item; the preview grant itself confers no staff role.
     * Staff list and write permissions (can_view) remain flag-gated.
     */
    public function can_search_candidates( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( IARF_LMS_Access_Policy::can_manage_preview_access( $course, get_current_user_id() ) ) return true;
        return $this->can_view( $request );
    }
}
