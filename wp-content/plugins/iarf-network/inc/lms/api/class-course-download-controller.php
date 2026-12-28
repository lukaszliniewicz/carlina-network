<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Delivers targets already resolved and authorized by the Course service.
 * Target routes come from that service, never directly from request parameters.
 */
final class IARF_LMS_Course_Download_Controller {
    /** @var IARF_Course_Service */
    private $course_service;

    public function __construct( IARF_Course_Service $course_service ) {
        $this->course_service = $course_service;
    }

    public function download_attachment( $request ) {
        $target = $this->course_service->get_attachment_download_target(
            (int) $request['id'],
            (int) $request['attachment_id'],
            get_current_user_id(),
            [
                'resource_item_id' => (int) ( $request['resource_item_id'] ?? 0 ),
                'language' => (string) ( $request['language'] ?? '' ),
                'course_requested_language' => (string) ( $request['lang'] ?? '' ),
                'view' => (string) ( $request->get_param( 'view' ) ?? '' ),
            ]
        );
        return $this->serve_download_target( $target, $request );
    }

    public function download_syllabus_file( $request ) {
        $target = $this->course_service->get_syllabus_download_target(
            (int) $request['id'],
            (int) $request['syllabus_id'],
            sanitize_key( $request['kind'] ),
            get_current_user_id(),
            (string) ( $request->get_param( 'view' ) ?? '' )
        );
        return $this->serve_download_target( $target, $request );
    }

    private function serve_download_target( $target, $source_request = null ) {
        if ( is_wp_error( $target ) ) return $target;

        if ( ! empty( $target['url'] ) ) {
            $response = new WP_REST_Response( null, 302 );
            $response->header( 'Location', esc_url_raw( $target['url'] ) );
            return $response;
        }

        if ( empty( $target['route'] ) ) {
            return new WP_Error( 'download_unavailable', 'The download service is unavailable.', [ 'status' => 503 ] );
        }

        $path = $target['route'];
        $method = $source_request && method_exists( $source_request, 'get_method' )
            ? strtoupper( (string) $source_request->get_method() )
            : 'GET';
        if ( ! in_array( $method, [ 'GET', 'HEAD' ], true ) ) $method = 'GET';
        $server = rest_get_server();
        foreach ( $server->get_routes() as $route_pattern => $handlers ) {
            $matches = [];
            if ( ! preg_match( '#^' . $route_pattern . '$#', $path, $matches ) ) continue;

            foreach ( $handlers as $handler ) {
                $allows_method = ! empty( $handler['methods'][$method] )
                    || ( isset( $handler['methods'] ) && $handler['methods'] === WP_REST_Server::READABLE );
                if ( ! $allows_method || empty( $handler['callback'] ) || ! is_callable( $handler['callback'] ) ) continue;

                $download_request = new WP_REST_Request( $method, $path );
                $url_params = [];
                foreach ( $matches as $key => $value ) {
                    if ( is_string( $key ) ) $url_params[$key] = $value;
                }
                $download_request->set_url_params( $url_params );
                if ( ! empty( $target['query'] ) && is_array( $target['query'] ) ) {
                    $download_request->set_query_params( $target['query'] );
                }

                // Someone on a share link also passes the Library's own check.
                if ( ! empty( $target['check_permission'] )
                    && ( ! is_callable( $handler['permission_callback'] ?? null ) || true !== call_user_func( $handler['permission_callback'], $download_request ) ) ) {
                    return new WP_Error( 'forbidden', __( 'This file is for members. Please sign in to open it.', 'iarf-network' ), [ 'status' => get_current_user_id() ? 403 : 401 ] );
                }

                // Parent-course authorization above is authoritative for the
                // inherited child. The library callback supplies transport only.
                return call_user_func( $handler['callback'], $download_request );
            }
        }

        return new WP_Error( 'download_unavailable', 'The library download service is unavailable.', [ 'status' => 503 ] );
    }
}
