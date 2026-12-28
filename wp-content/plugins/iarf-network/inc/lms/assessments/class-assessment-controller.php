<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for private assessment authoring. */
final class IARF_LMS_Assessment_Controller {
    use IARF_LMS_Route_Params;

    private $service;

    public function __construct() { $this->service = new IARF_LMS_Assessment_Service(); }

    public function can_view( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessments', $course_id ) ) return new WP_Error( 'assessments_disabled', 'Assessments are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::is_course_staff( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'assessment_forbidden', 'You cannot view this item’s private assessments.', [ 'status' => 403 ] );
    }

    public function can_manage( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessments', $course_id ) ) return new WP_Error( 'assessments_disabled', 'Assessments are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_manage_assessments( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'assessment_forbidden', 'You cannot manage assessments for this item.', [ 'status' => 403 ] );
    }

    public function list_assessments( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->list_management( $course_id, rest_sanitize_boolean( $request->get_param( 'include_retired' ) ) );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_assessment( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $assessment_id = $this->lms_route_id( $request, 'assessment_id' );
        if ( is_wp_error( $assessment_id ) ) return $assessment_id;
        $result = $this->service->get_management( $course_id, $assessment_id );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function create_assessment( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->create( $course_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function update_assessment( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $assessment_id = $this->lms_route_id( $request, 'assessment_id' );
        if ( is_wp_error( $assessment_id ) ) return $assessment_id;
        $result = $this->service->update( $course_id, $assessment_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function validate_assessment( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $assessment_id = $this->lms_route_id( $request, 'assessment_id' );
        if ( is_wp_error( $assessment_id ) ) return $assessment_id;
        $result = $this->service->validate_draft( $course_id, $assessment_id );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function preview_assessment( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $assessment_id = $this->lms_route_id( $request, 'assessment_id' );
        if ( is_wp_error( $assessment_id ) ) return $assessment_id;
        // The presence of responses asks for a check, even of an empty object, so a null is refused rather than read as no check.
        $checks = $request->has_param( 'responses' );
        $responses = $checks ? $request->get_param( 'responses' ) : null;
        if ( $checks && ! is_array( $responses ) ) return new WP_Error( 'invalid_assessment_response', 'The responses must be an object keyed by item.', [ 'status' => 400 ] );
        $result = $this->service->preview( $course_id, $assessment_id, absint( $request->get_param( 'placement_id' ) ), $responses );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function delete_assessment( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $assessment_id = $this->lms_route_id( $request, 'assessment_id' );
        if ( is_wp_error( $assessment_id ) ) return $assessment_id;
        $result = $this->service->retire_or_delete(
            $course_id,
            $assessment_id,
            absint( $request->get_param( 'expected_revision' ) ),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
