<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Bounded editor-facing cover reads and writes. Route registration lives elsewhere. */
final class IARF_LMS_Course_Cover_Controller {
    private $course_service;
    private $check_edit_permission;

    public function __construct( $course_service, callable $check_edit_permission ) {
        $this->course_service = $course_service;
        $this->check_edit_permission = $check_edit_permission;
    }

    public static function schema_document( $operation = 'get' ) {
        $update = IARF_LMS_Cover_Mutation_Service::schema_document();
        $import = [ 'type' => 'object', 'required' => [ 'assignment_target' ], 'additionalProperties' => false,
            'properties' => [
                'assignment_target' => [ 'type' => 'string', 'enum' => [ 'course_cover', 'catalogue_image', 'session_cover', 'none' ],
                    'description' => 'session_cover targets a parent session. Every occurrence inherits that session image, position, fit, and layout; use covers GET cover_syllabus_id to identify the writable owner.' ],
                'syllabus_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'attachment_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                'gdrive_file_id' => [ 'type' => 'string' ], 'source_url' => [ 'type' => 'string' ],
                'content_base64' => [ 'type' => 'string' ], 'filename' => [ 'type' => 'string' ],
                'mime_type' => [ 'type' => 'string' ], 'checksum_sha256' => [ 'type' => 'string' ],
                'idempotency_key' => [ 'type' => 'string' ], 'image_position' => $update['properties']['image_position'],
                'image_fit' => $update['properties']['image_fit'],
                'header_layout' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'immersive', 'split', null ],
                    'description' => 'Optional only for an explicit session_cover target. Null inherits course.header_layout; omission preserves an existing override. Occurrences always inherit their parent session layout.' ],
                'title' => [ 'type' => 'string' ], 'alt_text' => [ 'type' => 'string' ],
                'caption' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ],
                'decorative' => [ 'type' => 'boolean' ], 'creator' => [ 'type' => 'string' ],
                'source_label' => [ 'type' => 'string' ], 'source_url_attribution' => [ 'type' => 'string' ],
                'licence' => [ 'type' => 'string' ], 'rights_note' => [ 'type' => 'string' ],
            ] ];
        if ( 'update' === $operation ) return $update;
        if ( 'import' === $operation ) return $import;
        if ( 'get' === $operation ) return [ 'type' => 'object', 'additionalProperties' => false, 'properties' => [ 'id' => [ 'type' => 'integer', 'minimum' => 1 ] ] ];
        return new WP_Error( 'invalid_cover_operation', 'Unknown cover schema operation.', [ 'status' => 400 ] );
    }

    private function authorized_course_id( $request ) {
        $id = (int) ( $request['id'] ?? 0 );
        if ( $id < 1 ) return new WP_Error( 'invalid_course_id', 'A positive course ID is required.', [ 'status' => 400 ] );
        if ( ! call_user_func( $this->check_edit_permission, $id ) ) return new WP_Error( 'forbidden', 'Access denied.', [ 'status' => 403 ] );
        return $id;
    }

    public function get_cover( $request ) {
        $id = $this->authorized_course_id( $request );
        if ( is_wp_error( $id ) ) return $id;
        $course = $this->course_service->get_course_record( $id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        $snapshot = $this->course_service->get_syllabus_write_snapshot( $id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $sessions = [];
        $rows = array_map( static function( $row ) { return (array) $row; }, (array) $snapshot['items'] );
        $rows_by_id = [];
        foreach ( $rows as $row ) $rows_by_id[(int) ( $row['id'] ?? 0 )] = $row;
        foreach ( $rows as $row ) {
            $parent_id = (int) ( $row['parent_id'] ?? 0 );
            $parent = $parent_id > 0 ? ( $rows_by_id[$parent_id] ?? null ) : null;
            $sessions[] = self::session_identity( $row, $parent, $course->header_image_fit ?? 'contain', $course->header_layout ?? 'immersive' );
        }
        $hero = IARF_LMS_Cover_Mutation_Service::effective_hero( $course, $snapshot );
        return rest_ensure_response( [
            'course_id' => $id, 'content_revision' => (int) ( $course->content_revision ?? 0 ),
            'course_cover' => [ 'attachment_id' => (int) ( $course->image_attachment_id ?? 0 ), 'image_url' => (string) ( $course->image_url ?? '' ),
                'image_thumbnail_path' => (string) ( $course->image_thumbnail_path ?? '' ), 'image_position' => self::position( $course, 'image_position_' ),
                'cover_mode' => (string) ( $course->cover_mode ?? 'fixed' ), 'header_layout' => (string) ( $course->header_layout ?? 'immersive' ),
                'header_image_fit' => (string) ( $course->header_image_fit ?? 'contain' ) === 'cover' ? 'cover' : 'contain' ],
            'catalogue_image' => [ 'attachment_id' => (int) ( $course->catalogue_image_attachment_id ?? 0 ), 'image_url' => (string) ( $course->catalogue_image_url ?? '' ),
                'image_thumbnail_path' => (string) ( $course->catalogue_image_thumbnail_path ?? '' ), 'image_position' => self::position( $course, 'catalogue_image_position_' ),
                'effective_attachment_id' => (int) ( ( $course->catalogue_image_attachment_id ?? 0 ) ?: ( ( empty( $course->catalogue_image_url ) && empty( $course->catalogue_image_thumbnail_path ) ) ? $hero['attachment_id'] : 0 ) ) ],
            'session_covers' => $sessions, 'effective_hero' => $hero,
        ] );
    }

    private static function session_identity( $row, $parent = null, $course_fit = 'contain', $course_layout = 'immersive' ) {
        $row = (array) $row;
        $parent_id = (int) ( $row['parent_id'] ?? 0 );
        $inherited = $parent_id > 0;
        $owner = $inherited ? ( is_array( $parent ) ? $parent : [] ) : $row;
        $image_fit = IARF_LMS_Syllabus_Contract::normalize_image_fit( $owner['image_fit'] ?? null );
        $header_layout = IARF_LMS_Syllabus_Contract::normalize_header_layout( $owner['header_layout'] ?? null );
        $result = [
            'syllabus_id' => (int) ( $row['id'] ?? 0 ),
            'parent_id' => $parent_id,
            'attachment_id' => $inherited && ! $parent ? 0 : (int) ( $owner['image_attachment_id'] ?? 0 ),
            'image_position' => $inherited && ! $parent ? [ 'x' => 50.0, 'y' => 50.0 ] : self::position( $owner, 'image_position_' ),
            'image_fit' => $image_fit,
            'effective_image_fit' => $image_fit ?? ( (string) $course_fit === 'cover' ? 'cover' : 'contain' ),
            'header_layout' => $header_layout,
            'effective_header_layout' => $header_layout ?? ( (string) $course_layout === 'split' ? 'split' : 'immersive' ),
            'cover_syllabus_id' => $inherited ? $parent_id : (int) ( $row['id'] ?? 0 ),
            'inherited' => $inherited,
        ];
        return $result;
    }

    private static function position( $row, $prefix ) {
        $row = (array) $row;
        if ( 'image_position_' === $prefix && is_array( $row['image_position'] ?? null ) ) {
            return [ 'x' => (float) ( $row['image_position']['x'] ?? 50 ), 'y' => (float) ( $row['image_position']['y'] ?? 50 ) ];
        }
        return [ 'x' => (float) ( $row[$prefix . 'x'] ?? 50 ), 'y' => (float) ( $row[$prefix . 'y'] ?? 50 ) ];
    }

    public function schema( $request ) {
        $id = $this->authorized_course_id( $request );
        if ( is_wp_error( $id ) ) return $id;
        $operation = $request['operation'] ?? 'get';
        $schema = self::schema_document( $operation );
        return is_wp_error( $schema ) ? $schema : rest_ensure_response( $schema );
    }

    public function update( $request ) {
        $id = $this->authorized_course_id( $request );
        if ( is_wp_error( $id ) ) return $id;
        $result = ( new IARF_LMS_Cover_Mutation_Service( $this->course_service ) )->update( $id, $request->get_json_params(), get_current_user_id() );
        if ( is_wp_error( $result ) ) return $result;
        if ( is_array( $result ) && class_exists( 'IARF_LMS_Draft_Status' ) ) $result['draft_status'] = IARF_LMS_Draft_Status::for_course( $id );
        return rest_ensure_response( $result );
    }

    public function import_image( $request ) {
        $id = $this->authorized_course_id( $request );
        if ( is_wp_error( $id ) ) return $id;
        $params = $request->get_json_params();
        if ( ! is_array( $params ) || ! array_key_exists( 'assignment_target', $params ) ) return new WP_Error( 'assignment_target_required', 'assignment_target is required.', [ 'status' => 400 ] );
        $allowed = array_keys( self::schema_document( 'import' )['properties'] );
        foreach ( array_keys( $params ) as $key ) {
            if ( ! in_array( $key, $allowed, true ) ) return new WP_Error( 'unknown_cover_import_field', 'Unknown cover import field.', [ 'status' => 400, 'path' => '/' . $key ] );
        }
        $result = ( new IARF_LMS_Course_Image_Import_Service() )->import( $id, $params, get_current_user_id() );
        if ( is_wp_error( $result ) ) return $result;
        $receipt = [ 'success' => true, 'target' => $result['assignment_target'], 'course_id' => $id,
            'attachment_id' => (int) $result['attachment']['id'], 'created' => (bool) $result['created'],
            'idempotency_replay' => (bool) $result['idempotency_replay'],
            'content_revision' => (int) $result['course']['content_revision'],
            'save_state' => isset( $result['assignment'] ) ? 'saved' : 'imported', 'publication_unchanged' => true,
            'source_checksum_sha256' => $result['source_checksum_sha256'],
            'source_checksum_available' => $result['source_checksum_available'],
            'processed_checksum_sha256' => $result['processed_checksum_sha256'] ];
        if ( isset( $result['assignment'] ) ) $receipt = array_replace( $receipt, $result['assignment'] );
        return rest_ensure_response( $receipt );
    }
}
