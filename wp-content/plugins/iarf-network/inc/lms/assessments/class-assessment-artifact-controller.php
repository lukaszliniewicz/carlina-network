<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for protected assignment artifacts. */
final class IARF_LMS_Assessment_Artifact_Controller {
    use IARF_LMS_Route_Params;

    private $service;
    public function __construct() { $this->service = new IARF_LMS_Assessment_Artifact_Service(); }

    public function upload( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        // item_uuid is a genuine body field on this route, not a URL segment.
        $files = (array) $request->get_file_params();
        $result = $this->service->upload(
            $course_id,
            $attempt_id,
            sanitize_text_field( (string) $request->get_param( 'item_uuid' ) ),
            absint( $request->get_param( 'expected_attempt_revision' ) ),
            (array) ( $files['file'] ?? [] ),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function remove( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $artifact_id = $this->lms_route_id( $request, 'artifact_id' );
        if ( is_wp_error( $artifact_id ) ) return $artifact_id;
        $result = $this->service->remove(
            $course_id,
            $attempt_id,
            $artifact_id,
            absint( $request->get_param( 'expected_attempt_revision' ) ),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
