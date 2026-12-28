<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for private grading workflows. */
final class IARF_LMS_Assessment_Grading_Controller {
    use IARF_LMS_Route_Params;

    private $service;
    public function __construct() { $this->service = new IARF_LMS_Assessment_Grading_Service(); }

    public function can_grade( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessments', $course_id ) ) return new WP_Error( 'assessments_disabled', 'Assessment grading is not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_grade_assessments( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'grading_forbidden', 'You cannot grade work for this item.', [ 'status' => 403 ] );
    }

    public function queue( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->queue( $course_id, (array) $request->get_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
    public function attempt( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $result = $this->service->attempt( $course_id, $attempt_id, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
    public function save_draft( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $result = $this->service->save_draft( $course_id, $attempt_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
    public function finalize( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $result = $this->service->finalize( $course_id, $attempt_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
    public function return_attempt( $request ) { return $this->transition( $request, 'return_attempt' ); }
    public function reopen_attempt( $request ) { return $this->transition( $request, 'reopen' ); }
    public function void_attempt( $request ) { return $this->transition( $request, 'void' ); }
    private function transition( $request, $method ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $result = $this->service->{$method}( $course_id, $attempt_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
