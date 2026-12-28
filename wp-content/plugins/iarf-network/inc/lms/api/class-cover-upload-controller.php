<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Route-facing staged image transfer; route registration is owned by the caller. */
final class IARF_LMS_Cover_Upload_Controller {
    private $service;
    private $check_edit_permission;

    public function __construct( callable $check_edit_permission, $service = null, $course_service = null ) {
        $this->check_edit_permission = $check_edit_permission;
        $this->service = $service ?: new IARF_LMS_Cover_Upload_Service( $course_service, null, $check_edit_permission );
    }

    public static function start_schema() {
        $position = [ 'type' => 'object', 'required' => [ 'x', 'y' ], 'additionalProperties' => false,
            'properties' => [ 'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ], 'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ] ] ];
        return [ 'type' => 'object', 'additionalProperties' => false,
            'required' => [ 'assignment_target', 'file_name', 'file_type', 'file_size', 'idempotency_key' ],
            'properties' => [
                'assignment_target' => [ 'type' => 'string', 'enum' => [ 'course_cover', 'catalogue_image', 'session_cover', 'none' ],
                    'description' => 'image_fit and header_layout are valid only when assignment_target is session_cover; occurrences inherit the parent session fit and layout.' ],
                'syllabus_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'file_name' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 255,
                    'pattern' => '^(?!\\s*$)[^\\\\/\\x00-\\x1f]+$(?![\\s\\S])',
                    'description' => 'A nonblank basename of at most 255 UTF-8 bytes, without path separators or control characters.' ],
                'file_type' => [ 'type' => 'string', 'enum' => [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ] ],
                'file_size' => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => IARF_LMS_Cover_Upload_Service::max_bytes() ],
                'checksum_sha256' => [ 'type' => 'string', 'pattern' => '^[a-fA-F0-9]{64}$' ],
                'image_position' => $position,
                'image_fit' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'contain', 'cover', null ],
                    'description' => 'Optional parent-session image fit. Null inherits course.header_image_fit; omission preserves an existing override.' ],
                'header_layout' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'immersive', 'split', null ],
                    'description' => 'Optional parent-session header layout. Null inherits course.header_layout; omission preserves an existing override.' ],
                'idempotency_key' => [ 'type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'pattern' => '^[A-Za-z0-9._:-]{1,128}$(?![\\s\\S])' ],
            ],
            'oneOf' => [
                [ 'properties' => [ 'assignment_target' => [ 'enum' => [ 'course_cover', 'catalogue_image' ] ] ],
                    'required' => [ 'expected_revision' ], 'not' => [ 'anyOf' => [ [ 'required' => [ 'syllabus_id' ] ], [ 'required' => [ 'image_fit' ] ], [ 'required' => [ 'header_layout' ] ] ] ] ],
                [ 'properties' => [ 'assignment_target' => [ 'enum' => [ 'session_cover' ] ] ], 'required' => [ 'expected_revision', 'syllabus_id' ] ],
                [ 'properties' => [ 'assignment_target' => [ 'enum' => [ 'none' ] ] ],
                    'not' => [ 'anyOf' => [ [ 'required' => [ 'expected_revision' ] ], [ 'required' => [ 'syllabus_id' ] ], [ 'required' => [ 'image_position' ] ], [ 'required' => [ 'image_fit' ] ], [ 'required' => [ 'header_layout' ] ] ] ] ],
            ] ];
    }

    public static function complete_schema() {
        return [ 'type' => 'object', 'required' => [ 'upload_id' ], 'additionalProperties' => false,
            'properties' => [ 'upload_id' => [ 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ] ] ];
    }

    private function authorized_course_id( $request ) {
        $course_id = (int) ( $request['id'] ?? 0 );
        if ( $course_id < 1 ) return new WP_Error( 'invalid_course_id', 'A positive course ID is required.', [ 'status' => 400 ] );
        if ( ! call_user_func( $this->check_edit_permission, $course_id, get_current_user_id() ) ) return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
        return $course_id;
    }

    public function start( $request ) {
        $course_id = $this->authorized_course_id( $request );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $result = $this->service->start( $course_id, $request->get_json_params(), get_current_user_id() );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function receive( $request ) {
        // The single-use bearer token is the sole authority for the byte PUT.
        $course_id = (int) ( $request['id'] ?? 0 );
        $upload_id = (string) ( $request['upload_id'] ?? '' );
        $token = (string) ( $request->get_header( 'x-iarf-upload-token' ) ?? '' );
        $bytes = $request->get_body();
        $content_type = (string) ( $request->get_header( 'content-type' ) ?? '' );
        $result = $this->service->receive( $course_id, $upload_id, $token, $bytes, $content_type );
        return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
    }

    public function complete( $request ) {
        $course_id = $this->authorized_course_id( $request );
        if ( is_wp_error( $course_id ) ) return $course_id;
        $params = $request->get_json_params();
        if ( ! is_array( $params ) || array_keys( $params ) !== [ 'upload_id' ] || ! is_string( $params['upload_id'] ) ) {
            return new WP_Error( 'invalid_upload_completion', 'Completion requires only upload_id.', [ 'status' => 400 ] );
        }
        $result = $this->service->complete( $course_id, $params['upload_id'], get_current_user_id() );
        if ( is_wp_error( $result ) ) return $result;
        if ( is_array( $result ) && class_exists( 'IARF_LMS_Draft_Status' ) ) $result['draft_status'] = IARF_LMS_Draft_Status::for_course( $course_id );
        return rest_ensure_response( $result );
    }
}
