<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for private completion configuration and preview. */
final class IARF_LMS_Completion_Rule_Controller {
    use IARF_LMS_Route_Params;

    private $service;
    public function __construct() { $this->service = new IARF_LMS_Completion_Rule_Service(); }

    public function can_view( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'completion_engine', $course_id ) ) return new WP_Error( 'completion_engine_disabled', 'Completion rules are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::is_course_staff( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'completion_rules_forbidden', 'You cannot view private completion rules.', [ 'status' => 403 ] );
    }

    public function can_manage( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'completion_engine', $course_id ) ) return new WP_Error( 'completion_engine_disabled', 'Completion rules are not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_manage_completion_rules( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'completion_rules_forbidden', 'You cannot manage completion rules.', [ 'status' => 403 ] );
    }

    public function get_rules( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return rest_ensure_response( $this->service->get_management( $course_id ) );
    }
    public function save_rules( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->save( $course_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
    public function preview_rules( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->preview( $course_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
    public function update_participant_evidence( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $user_id = $this->lms_route_id( $request, 'user_id' );
        if ( is_wp_error( $user_id ) ) return $user_id;
        $result = $this->service->update_participant_evidence(
            $course_id,
            $user_id,
            (array) $request->get_json_params(),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
