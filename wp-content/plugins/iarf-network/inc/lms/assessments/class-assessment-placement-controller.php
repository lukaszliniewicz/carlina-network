<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for assessment placement configuration. */
final class IARF_LMS_Assessment_Placement_Controller {
    use IARF_LMS_Route_Params;

    private $service;
    public function __construct() { $this->service = new IARF_LMS_Assessment_Placement_Service(); }

    public function can_view( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessment_placements', $course_id ) ) return new WP_Error( 'assessment_placements_disabled', 'Assessment placements are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::is_course_staff( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'assessment_placement_forbidden', 'You cannot view private assessment placements.', [ 'status' => 403 ] );
    }

    public function can_manage( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assessment_placements', $course_id ) ) return new WP_Error( 'assessment_placements_disabled', 'Assessment placements are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_manage_assessments( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'assessment_placement_forbidden', 'You cannot manage assessment placements.', [ 'status' => 403 ] );
    }

    public function list_placements( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return rest_ensure_response( $this->service->list_management( $course_id, rest_sanitize_boolean( $request->get_param( 'include_retired' ) ) ) );
    }

    public function create_placement( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->create( $course_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function update_placement( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $placement_id = $this->lms_route_id( $request, 'placement_id' );
        if ( is_wp_error( $placement_id ) ) return $placement_id;
        $result = $this->service->update( $course_id, $placement_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function delete_placement( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $placement_id = $this->lms_route_id( $request, 'placement_id' );
        if ( is_wp_error( $placement_id ) ) return $placement_id;
        $result = $this->service->retire_or_delete(
            $course_id,
            $placement_id,
            absint( $request->get_param( 'expected_revision' ) ),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
