<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for certificate templates, awards, rendering, and verification. */
final class IARF_LMS_Certificate_Controller {
    use IARF_LMS_Route_Params;

    private $service;
    public function __construct() { $this->service = new IARF_LMS_Certificate_Service(); }

    public function can_manage( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'certificates', $course_id ) ) return new WP_Error( 'certificates_disabled', 'Certificate management is not enabled for this item.', [ 'status' => 503 ] );
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return IARF_LMS_Access_Policy::can_manage_certificates( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'certificates_forbidden', 'You cannot manage certificates for this item.', [ 'status' => 403 ] );
    }

    public function list_templates( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return $this->respond( $this->service->list_templates( $course_id, get_current_user_id() ) );
    }
    public function create_template( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return $this->respond( $this->service->create_template( $course_id, (array) $request->get_json_params(), get_current_user_id() ) );
    }
    public function revise_template( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $template_id = $this->lms_route_id( $request, 'template_id' );
        if ( is_wp_error( $template_id ) ) return $template_id;
        return $this->respond( $this->service->revise_template( $course_id, $template_id, (array) $request->get_json_params(), get_current_user_id() ) );
    }
    public function publish_template( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $template_id = $this->lms_route_id( $request, 'template_id' );
        if ( is_wp_error( $template_id ) ) return $template_id;
        return $this->respond( $this->service->publish_template( $course_id, $template_id, get_current_user_id() ) );
    }
    public function list_awards( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return $this->respond( $this->service->list_management( $course_id, (array) $request->get_params(), get_current_user_id() ) );
    }
    public function issue( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $body = (array) $request->get_json_params();
        return $this->respond( $this->service->issue( $course_id, absint( $body['user_id'] ?? 0 ), $body, get_current_user_id() ) );
    }
    public function revoke( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $award_id = $this->lms_route_id( $request, 'award_id' );
        if ( is_wp_error( $award_id ) ) return $award_id;
        return $this->respond( $this->service->revoke( $course_id, $award_id, (array) $request->get_json_params(), get_current_user_id() ) );
    }
    public function my_awards( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return $this->respond( $this->service->my_awards( $course_id, get_current_user_id() ) );
    }
    public function render_award( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $award_id = $this->lms_route_id( $request, 'award_id' );
        if ( is_wp_error( $award_id ) ) return $award_id;
        return $this->respond( $this->service->render_award( $course_id, $award_id, get_current_user_id() ) );
    }
    public function verify( $request ) {
        $public_code = $this->lms_route_segment( $request, 'public_code' );
        if ( is_wp_error( $public_code ) ) return $public_code;
        return $this->respond( $this->service->verify( sanitize_text_field( $public_code ) ) );
    }
    private function respond( $result ) { return is_wp_error( $result ) ? $result : rest_ensure_response( $result ); }
}
