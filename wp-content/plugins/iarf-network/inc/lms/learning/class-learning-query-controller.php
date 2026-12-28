<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for private, rollup-backed management projections. */
final class IARF_LMS_Learning_Query_Controller {
    use IARF_LMS_Route_Params;

    private $service;

    public function __construct() {
        $this->service = new IARF_LMS_Learning_Query_Service();
    }

    public function can_view_analytics( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_view_learning_analytics( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'learning_analytics_forbidden', 'You cannot view learning analytics for this item.', [ 'status' => 403 ] );
    }

    public function can_view_participant_identity( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_view_learning_analytics( $course, get_current_user_id() )
            && IARF_LMS_Access_Policy::can_view_participant_identity( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'participant_identity_forbidden', 'You cannot open identified participant analytics.', [ 'status' => 403 ] );
    }

    public function summary( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->summary( $course_id, get_current_user_id(), $request->get_param( 'days' ) );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function participants( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->participants( $course_id, get_current_user_id(), $request->get_params() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function participant_detail( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $user_id = $this->lms_route_id( $request, 'user_id' );
        if ( is_wp_error( $user_id ) ) return $user_id;
        $result = $this->service->participant_detail(
            $course_id,
            $user_id,
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function activity( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->activity( $course_id, get_current_user_id(), $request->get_param( 'days' ) );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
