<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * GET /iarf-lms/v1/me/course-work: the signed-in person's own open Course Work across their courses.
 *
 * It is not a course route. It answers for the person asking, in every course they are enrolled in, so it is kept
 * apart from the course-scoped Learning Operations handlers.
 */
final class IARF_LMS_My_Course_Work_Controller {
    public function index( $request ) {
        unset( $request );
        $staff_repository_available = class_exists( 'IARF_LMS_Course_Staff_Repository' );
        if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::begin_read_scope();
        $grant_repository_available = class_exists( 'IARF_LMS_Course_Preview_Grant_Repository' );
        if ( $grant_repository_available ) IARF_LMS_Course_Preview_Grant_Repository::begin_read_scope();
        try {
            $result = ( new IARF_LMS_My_Course_Work_Service() )->for_user( get_current_user_id() );
        } finally {
            if ( $grant_repository_available ) IARF_LMS_Course_Preview_Grant_Repository::end_read_scope();
            if ( $staff_repository_available ) IARF_LMS_Course_Staff_Repository::end_read_scope();
        }
        if ( is_wp_error( $result ) ) return $result;
        $response = rest_ensure_response( $result );
        if ( $response instanceof WP_REST_Response ) $response->header( 'Cache-Control', 'no-store, private' );
        return $response;
    }
}
