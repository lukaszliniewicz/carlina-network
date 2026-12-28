<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for branded learner Course Work and attempts. */
final class IARF_LMS_Assessment_Attempt_Controller {
    use IARF_LMS_Route_Params;

    private $service;
    public function __construct() { $this->service = new IARF_LMS_Assessment_Attempt_Service(); }

    public function course_work( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        // The staff relationships of this course are read once for the whole answer, as the list does.
        $staff_repository_available = class_exists( 'IARF_LMS_Course_Staff_Repository' );
        if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::begin_read_scope();
        $grant_repository_available = class_exists( 'IARF_LMS_Course_Preview_Grant_Repository' );
        if ( $grant_repository_available ) IARF_LMS_Course_Preview_Grant_Repository::begin_read_scope();
        try {
            $result = $this->service->course_work( $course_id, get_current_user_id() );
        } finally {
            if ( $grant_repository_available ) IARF_LMS_Course_Preview_Grant_Repository::end_read_scope();
            if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::end_read_scope();
        }
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function syllabus_activities( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $syllabus_id = $this->lms_route_id( $request, 'syllabus_id' );
        if ( is_wp_error( $syllabus_id ) ) return $syllabus_id;
        $result = $this->service->course_work( $course_id, get_current_user_id(), 'syllabus_item', $syllabus_id );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function occurrence_activities( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $occurrence_id = $this->lms_route_id( $request, 'occurrence_id' );
        if ( is_wp_error( $occurrence_id ) ) return $occurrence_id;
        $result = $this->service->course_work( $course_id, get_current_user_id(), 'occurrence', $occurrence_id );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function start_attempt( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $placement_id = $this->lms_route_id( $request, 'placement_id' );
        if ( is_wp_error( $placement_id ) ) return $placement_id;
        $result = $this->service->start( $course_id, $placement_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function get_attempt( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $result = $this->service->get( $course_id, $attempt_id, get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function save_response( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $item_uuid = $this->lms_route_segment( $request, 'item_uuid' );
        if ( is_wp_error( $item_uuid ) ) return $item_uuid;
        $result = $this->service->save_response(
            $course_id,
            $attempt_id,
            sanitize_text_field( $item_uuid ),
            (array) $request->get_json_params(),
            get_current_user_id()
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function submit_attempt( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $attempt_id = $this->lms_route_id( $request, 'attempt_id' );
        if ( is_wp_error( $attempt_id ) ) return $attempt_id;
        $result = $this->service->submit( $course_id, $attempt_id, (array) $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
