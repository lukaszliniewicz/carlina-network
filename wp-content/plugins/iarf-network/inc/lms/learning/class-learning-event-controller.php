<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__ ) . '/trait-iarf-lms-route-params.php';

/** REST boundary for append-only learner evidence. */
final class IARF_LMS_Learning_Event_Controller {
    use IARF_LMS_Route_Params;

    private $service;

    public function __construct() {
        $this->service = new IARF_LMS_Learning_Event_Service();
    }

    public function ingest_batch( $request ) {
        $course_id = $this->lms_route_id( $request, 'id' );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $params = (array) $request->get_json_params();
        $result = $this->service->ingest(
            $course_id,
            get_current_user_id(),
            (array) ( $params['events'] ?? [] )
        );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }
}
