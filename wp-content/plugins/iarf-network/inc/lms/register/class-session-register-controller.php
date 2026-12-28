<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for the attendance registers of a course's sessions. */
final class IARF_LMS_Session_Register_Controller {
    use IARF_LMS_Route_Params;

    private $service;

    public function __construct( $service = null ) {
        $this->service = $service ?: new IARF_LMS_Session_Register_Service();
    }

    public function can_take( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) {
            return new WP_Error( 'learning_rollups_disabled', 'Learning analytics are not enabled for this item.', [ 'status' => 503 ] );
        }
        return IARF_LMS_Access_Policy::can_take_register( $course, get_current_user_id() )
            ? true
            : new WP_Error( 'register_forbidden', __( 'You cannot take attendance in this course.', 'iarf-network' ), [ 'status' => 403 ] );
    }

    public function list_registers( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        return $this->respond( fn() => $this->service->list_registers( $course_id, get_current_user_id() ) );
    }

    public function get_register( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $session_id = $this->lms_route_id( $request, 'session_id' );
        if ( is_wp_error( $session_id ) ) return $session_id;
        return $this->respond( fn() => $this->service->get_register( $course_id, $session_id, get_current_user_id() ) );
    }

    public function save_register( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $session_id = $this->lms_route_id( $request, 'session_id' );
        if ( is_wp_error( $session_id ) ) return $session_id;
        return $this->respond( fn() => $this->service->save_register(
            $course_id,
            $session_id,
            (array) $request->get_json_params(),
            get_current_user_id()
        ) );
    }

    public function delete_register( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $session_id = $this->lms_route_id( $request, 'session_id' );
        if ( is_wp_error( $session_id ) ) return $session_id;
        return $this->respond( fn() => $this->service->delete_register(
            $course_id,
            $session_id,
            [ 'revision' => $request->get_param( 'revision' ) ],
            get_current_user_id()
        ) );
    }

    /**
     * Runs one request. A register the database could not read answers 500, never an empty list. Answers are private:
     * the browser may keep none of them.
     *
     * @param callable(): (array|WP_Error) $work
     */
    private function respond( callable $work ) {
        try {
            $result = $work();
        } catch ( RuntimeException $error ) {
            return new WP_Error( 'register_unavailable', __( 'The registers could not be read. Please try again.', 'iarf-network' ), [ 'status' => 500 ] );
        }
        if ( is_wp_error( $result ) ) return $result;
        $response = rest_ensure_response( $result );
        if ( is_object( $response ) && method_exists( $response, 'header' ) ) {
            $response->header( 'Cache-Control', 'no-store, private' );
        }
        return $response;
    }
}
