<?php
/**
 * In-process Events application boundary for Calendar operations.
 *
 * Existing LMS and Meetings workflows historically dispatched private writes
 * through WordPress' public REST router. This service keeps one validation and
 * persistence implementation while avoiding routing, serialization, and the
 * risk of an internal call depending on an externally registered route.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Events_Service {
    public static function find_event_by_source( $source_type, $source_id, $source_sub_id, $event_id = 0 ) {
        if ( ! class_exists( 'IARF_Events_Repository' ) ) {
            return new WP_Error( 'calendar_unavailable', 'The calendar source lookup is unavailable.', [ 'status' => 503, 'retryable' => true ] );
        }
        return IARF_Events_Repository::find_event_by_source( $source_type, $source_id, $source_sub_id, $event_id );
    }

    private static function controller() {
        if ( ! class_exists( 'IARF_Cal_REST_Events_Controller' ) ) {
            return new WP_Error(
                'calendar_unavailable',
                'The Network Events module is unavailable.',
                array( 'status' => 503 )
            );
        }

        if (
            ! empty( $GLOBALS['iarf_cal_events_controller'] )
            && $GLOBALS['iarf_cal_events_controller'] instanceof IARF_Cal_REST_Events_Controller
        ) {
            return $GLOBALS['iarf_cal_events_controller'];
        }

        $GLOBALS['iarf_cal_events_controller'] = new IARF_Cal_REST_Events_Controller();
        return $GLOBALS['iarf_cal_events_controller'];
    }

    /**
     * Dispatch a Calendar event request directly to its application controller.
     *
     * @return WP_REST_Response Response shape retained for compatibility with
     * legacy callers that inspect is_error(), get_status(), and get_data().
     */
    public static function dispatch_request( WP_REST_Request $request ) {
        $controller = self::controller();
        if ( is_wp_error( $controller ) ) {
            return rest_convert_error_to_response( $controller );
        }

        $route = (string) $request->get_route();
        $method = strtoupper( (string) $request->get_method() );
        $event_id = 0;
        if ( preg_match( '#^/iarf-cal/v1/events/(\d+)$#', $route, $match ) ) {
            $event_id = (int) $match[1];
            $request->set_param( 'id', $event_id );
        } elseif ( '/iarf-cal/v1/events' !== $route ) {
            return rest_convert_error_to_response( new WP_Error(
                'calendar_route_unsupported',
                'The requested internal Calendar operation is not supported.',
                array( 'status' => 400 )
            ) );
        }

        if ( 'GET' === $method ) {
            $result = $event_id > 0
                ? $controller->get_item( $request )
                : $controller->get_items( $request );
        } elseif ( 'DELETE' === $method && $event_id > 0 ) {
            $result = $controller->delete_item( $request );
        } elseif ( in_array( $method, array( 'PUT', 'PATCH', 'POST' ), true ) && $event_id > 0 ) {
            $result = $controller->update_item( $request );
        } elseif ( 'POST' === $method && 0 === $event_id ) {
            $result = $controller->create_item( $request );
        } else {
            $result = new WP_Error(
                'calendar_method_unsupported',
                'The requested internal Calendar method is not supported.',
                array( 'status' => 405 )
            );
        }

        if ( is_wp_error( $result ) ) {
            return rest_convert_error_to_response( $result );
        }
        return rest_ensure_response( $result );
    }
}
