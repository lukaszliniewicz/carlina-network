<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for typed learning profiles and the learner's own record. */
final class IARF_LMS_Learning_Profile_Controller {
    use IARF_LMS_Route_Params;

    private $profile_service;
    private $progress_service;

    public function __construct() {
        $this->profile_service = new IARF_LMS_Learning_Profile_Service();
        $this->progress_service = new IARF_LMS_Learning_Progress_Service();
    }

    public function can_view_management_profile( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_profiles', $course_id ) ) {
            return new WP_Error( 'learning_profiles_disabled', 'Learning profiles are not enabled for this item.', [ 'status' => 503 ] );
        }
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::is_course_staff( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'learning_profile_forbidden', 'You cannot view this item’s private learning design.', [ 'status' => 403 ] );
    }

    public function can_update_management_profile( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_profiles', $course_id ) ) {
            return new WP_Error( 'learning_profiles_disabled', 'Learning profiles are not enabled for this item.', [ 'status' => 503 ] );
        }
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_manage_completion_rules( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'learning_profile_forbidden', 'You cannot change this item’s learning design.', [ 'status' => 403 ] );
    }

    public function get_profile( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->profile_service->get_management_profile( $course_id );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function update_profile( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->profile_service->update(
            $course_id,
            (array) $request->get_json_params(),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_own_record( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->progress_service->own_record( $course_id, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
