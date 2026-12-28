<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-session-header-layout-schema.php';
require_once __DIR__ . '/class-lms-staged-upload.php';

/** Private, single-use byte staging for course images. No client path reaches this service. */
final class IARF_LMS_Cover_Upload_Service {
    const MAX_BYTES = 20971520;
    const TICKET_SECONDS = 1800;
    const RECEIPT_SECONDS = 86400;
    const CLEANUP_HOOK = 'iarf_lms_cover_upload_cleanup';
    private $course_service;
    private $importer;
    private $check_edit_permission;
    private $stage_dir;
    private $staging;

    public function __construct( $course_service = null, $importer = null, $check_edit_permission = null, $stage_dir = null ) {
        $this->course_service = $course_service ?: new IARF_Course_Service();
        $this->importer = $importer ?: new IARF_LMS_Course_Image_Import_Service();
        $this->check_edit_permission = $check_edit_permission;
        $this->stage_dir = $stage_dir ?: IARF_LMS_Staged_Upload::default_stage_dir( 'cover' );
        $this->staging = new IARF_LMS_Staged_Upload( 'cover', $this->stage_dir );
    }

    private function error( $code, $status, $message, $data = [] ) {
        return new WP_Error( $code, $message, array_merge( [ 'status' => $status ], $data ) );
    }

    /** A null write is the column default and stays a no-op while the column is missing. */
    private function header_layout_schema_error( $params ) {
        if ( ! is_array( $params ) || ! array_key_exists( 'header_layout', $params ) || null === $params['header_layout'] ) return null;
        if ( IARF_LMS_Session_Header_Layout_Schema::column_ready() ) return null;
        return $this->error( 'session_header_layout_schema_unavailable', 503, 'Session header layouts are unavailable until the syllabus column exists. Run `wp iarf-lms session-layout-schema apply --yes` first.', [ 'field' => 'header_layout' ] );
    }

    private function authorize( $course_id, $actor ) {
        if ( (int) $course_id < 1 || (int) $actor < 1 ) return $this->error( 'forbidden', 403, 'Access denied.' );
        if ( ! is_callable( $this->check_edit_permission ) || ! call_user_func( $this->check_edit_permission, (int) $course_id, (int) $actor ) ) {
            return $this->error( 'forbidden', 403, 'Access denied.' );
        }
        return true;
    }

    public static function max_bytes() {
        $import_limit = class_exists( 'IARF_Image_Import_Service' ) ? IARF_Image_Import_Service::DEFAULT_MAX_BYTES : 8388608;
        /**
         * Filters the largest image, in bytes, that image imports and course cover and figure uploads accept. The
         * default is 8 MiB, and cover and figure uploads never go above 20 MiB.
         */
        if ( function_exists( 'apply_filters' ) ) $import_limit = max( 1024, min( 33554432, (int) apply_filters( 'iarf_image_import_max_bytes', $import_limit ) ) );
        return min( self::MAX_BYTES, $import_limit );
    }


    private function ticket( $id, $state, $token ) {
        return [ 'upload_id' => $id, 'expires_at' => gmdate( 'c', (int) $state['expires_at'] ),
            'upload_url' => rest_url( 'iarf-lms/v1/courses/' . (int) $state['course_id'] . '/covers/uploads/' . $id . '/bytes' ),
            'upload_headers' => [ 'X-IARF-Upload-Token' => $token ],
            'upload_method' => 'PUT', 'transfer' => 'raw bytes', 'expected_revision' => $state['params']['expected_revision'] ?? null ];
    }

    public function start( $course_id, $params, $actor ) {
        $auth = $this->authorize( $course_id, $actor );
        if ( is_wp_error( $auth ) ) return $auth;
        if ( ! is_array( $params ) ) return $this->error( 'invalid_upload', 400, 'Invalid upload request.' );
        $required = [ 'assignment_target', 'file_name', 'file_type', 'file_size', 'idempotency_key' ];
        $allowed = array_merge( $required, [ 'syllabus_id', 'expected_revision', 'checksum_sha256', 'image_position', 'image_fit', 'header_layout' ] );
        foreach ( $required as $field ) if ( ! array_key_exists( $field, $params ) ) return $this->error( 'missing_upload_field', 400, 'Missing upload field.', [ 'path' => '/' . $field ] );
        foreach ( array_keys( $params ) as $field ) if ( ! in_array( $field, $allowed, true ) ) return $this->error( 'unknown_upload_field', 400, 'Unknown upload field.', [ 'path' => '/' . $field ] );
        $target = $params['assignment_target'];
        if ( ! in_array( $target, [ 'course_cover', 'catalogue_image', 'session_cover', 'none' ], true ) ) return $this->error( 'invalid_assignment_target', 400, 'Invalid assignment target.' );
        $syllabus = $params['syllabus_id'] ?? null;
        if ( 'session_cover' === $target && ( ! is_int( $syllabus ) || $syllabus < 1 ) ) return $this->error( 'syllabus_id_required', 400, 'A positive syllabus_id is required.' );
        if ( 'session_cover' !== $target && null !== $syllabus ) return $this->error( 'unexpected_syllabus_id', 400, 'syllabus_id requires session_cover.' );
        if ( array_key_exists( 'image_fit', $params ) ) {
            if ( 'session_cover' !== $target ) return $this->error( 'image_fit_requires_session_cover', 400, 'image_fit requires assignment_target=session_cover.', [ 'path' => '/image_fit' ] );
            if ( null !== $params['image_fit'] && ( ! is_string( $params['image_fit'] ) || ! in_array( $params['image_fit'], [ 'contain', 'cover' ], true ) ) ) {
                return $this->error( 'invalid_session_image_fit', 400, 'image_fit must be contain, cover, or null.', [ 'path' => '/image_fit' ] );
            }
        }
        if ( array_key_exists( 'header_layout', $params ) ) {
            if ( 'session_cover' !== $target ) return $this->error( 'header_layout_requires_session_cover', 400, 'header_layout requires assignment_target=session_cover.', [ 'path' => '/header_layout' ] );
            if ( null !== $params['header_layout'] && ( ! is_string( $params['header_layout'] ) || ! in_array( $params['header_layout'], [ 'immersive', 'split' ], true ) ) ) {
                return $this->error( 'invalid_session_header_layout', 400, 'header_layout must be immersive, split, or null.', [ 'path' => '/header_layout' ] );
            }
        }
        $revision = $params['expected_revision'] ?? null;
        if ( 'none' !== $target && ( ! is_int( $revision ) || $revision < 1 ) ) return $this->error( 'expected_revision_required', 428, 'A positive expected_revision is required.' );
        if ( 'none' === $target && null !== $revision ) return $this->error( 'unexpected_revision', 400, 'expected_revision requires an assignment.' );
        if ( ! is_string( $params['file_name'] ) || '' === trim( $params['file_name'] ) || strlen( $params['file_name'] ) > 255 || basename( $params['file_name'] ) !== $params['file_name'] || strpbrk( $params['file_name'], "\\/" ) !== false || preg_match( '/[\x00-\x1f]/', $params['file_name'] ) ) return $this->error( 'invalid_file_name', 400, 'Invalid file name.' );
        if ( ! is_string( $params['file_type'] ) || ! in_array( strtolower( $params['file_type'] ), [ 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ], true ) ) return $this->error( 'invalid_file_type', 400, 'Unsupported image type.' );
        if ( ! is_int( $params['file_size'] ) || $params['file_size'] < 1 || $params['file_size'] > self::max_bytes() ) return $this->error( 'invalid_file_size', 413, 'Image exceeds the allowed size.', [ 'max_bytes' => self::max_bytes() ] );
        if ( ! is_string( $params['idempotency_key'] ) || ! preg_match( '/\A[A-Za-z0-9._:-]{1,128}\z/D', $params['idempotency_key'] ) ) return $this->error( 'invalid_idempotency_key', 400, 'Invalid idempotency key.' );
        if ( isset( $params['checksum_sha256'] ) && ( ! is_string( $params['checksum_sha256'] ) || ! preg_match( '/\A[a-fA-F0-9]{64}\z/D', $params['checksum_sha256'] ) ) ) return $this->error( 'invalid_checksum', 400, 'Invalid SHA-256 checksum.' );
        if ( isset( $params['image_position'] ) ) {
            $p = $params['image_position'];
            if ( 'none' === $target || ! is_array( $p ) || count( $p ) !== 2 || ! array_key_exists( 'x', $p ) || ! array_key_exists( 'y', $p ) ) return $this->error( 'invalid_image_position', 400, 'Invalid image position.' );
            foreach ( $p as $axis ) if ( ! ( is_int( $axis ) || is_float( $axis ) ) || ! is_finite( (float) $axis ) || $axis < 0 || $axis > 100 ) return $this->error( 'invalid_image_position', 400, 'Invalid image position.' );
        }
        $course = $this->course_service->get_course_record( (int) $course_id );
        if ( ! $course ) return $this->error( 'course_not_found', 404, 'Course not found.' );
        if ( 'none' !== $target ) {
            $preflight = ( new IARF_LMS_Cover_Mutation_Service( $this->course_service ) )->preflight( $course_id, $target, $syllabus, $revision );
            if ( is_wp_error( $preflight ) ) return $preflight;
        } else {
            $migration_error = IARF_LMS_Cover_Mutation_Service::migration_pending_error();
            if ( is_wp_error( $migration_error ) ) return $migration_error;
        }
        $layout_error = $this->header_layout_schema_error( $params );
        if ( is_wp_error( $layout_error ) ) return $layout_error;
        $params['file_type'] = strtolower( $params['file_type'] );
        if ( isset( $params['checksum_sha256'] ) ) $params['checksum_sha256'] = strtolower( $params['checksum_sha256'] );
        $identity = hash( 'sha256', wp_json_encode( $params ) );
        $index_key = $this->staging->index_key( array( $actor, $course_id ), $params['idempotency_key'] );
        $id = bin2hex( random_bytes( 32 ) );
        if ( ! add_option( $index_key, [ 'upload_id' => $id, 'identity' => $identity ], '', 'no' ) ) {
            $index = get_option( $index_key, null );
            if ( ! is_array( $index ) || ! $this->staging->valid_id( $index['upload_id'] ?? null ) ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Upload index needs reconciliation.' );
            if ( ! hash_equals( (string) ( $index['identity'] ?? '' ), $identity ) ) return $this->error( 'idempotency_conflict', 409, 'Idempotency key has different inputs.' );
            $id = $index['upload_id'];
            $owner = $this->staging->lock( $id );
            if ( is_wp_error( $owner ) ) return $owner;
            try {
                $state = get_option( $this->staging->state_key( $id ), null );
                if ( ! is_array( $state ) || (int) ( $state['course_id'] ?? 0 ) !== (int) $course_id || (int) ( $state['actor'] ?? 0 ) !== (int) $actor ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Upload state needs reconciliation.' );
                if ( $state['expires_at'] <= time() || 'completed' === $state['phase'] ) return $this->error( 'cover_upload_expired', 410, 'Start a new upload with a new idempotency key.' );
                $token = bin2hex( random_bytes( 32 ) );
                $state['token_hash'] = hash( 'sha256', $token );
                if ( ! $this->staging->save( $id, $state ) ) return $this->error( 'cover_upload_persistence_failed', 503, 'Upload ticket could not be saved.' );
                return $this->ticket( $id, $state, $token );
            } finally { $this->staging->unlock( $id, $owner ); }
        }
        $token = bin2hex( random_bytes( 32 ) );
        $state = [ 'course_id' => (int) $course_id, 'actor' => (int) $actor, 'params' => $params,
            'phase' => 'started', 'token_hash' => hash( 'sha256', $token ), 'expires_at' => time() + self::TICKET_SECONDS ];
        if ( ! add_option( $this->staging->state_key( $id ), $state, '', 'no' ) ) {
            $current = get_option( $index_key, null );
            if ( is_array( $current ) && ( $current['upload_id'] ?? '' ) === $id ) delete_option( $index_key );
            return $this->error( 'cover_upload_persistence_failed', 503, 'Upload state could not be saved.' );
        }
        if ( ! $this->staging->schedule( $id, $state['expires_at'] + 60 ) ) {
            delete_option( $this->staging->state_key( $id ) );
            $index = get_option( $index_key, null );
            if ( is_array( $index ) && ( $index['upload_id'] ?? '' ) === $id ) delete_option( $index_key );
            return $this->error( 'cover_upload_schedule_failed', 503, 'Upload cleanup could not be scheduled.' );
        }
        return $this->ticket( $id, $state, $token );
    }

    public function receive( $course_id, $upload_id, $token, $bytes, $content_type ) {
        if ( ! $this->staging->valid_id( $upload_id ) ) return $this->error( 'cover_upload_not_found', 404, 'Upload not found.' );
        if ( ! is_string( $token ) || ! preg_match( '/\A[a-f0-9]{64}\z/D', $token ) ) return $this->error( 'invalid_upload_token', 403, 'Invalid upload token.' );
        $owner = $this->staging->lock( $upload_id );
        if ( is_wp_error( $owner ) ) return $owner;
        try {
            $state = get_option( $this->staging->state_key( $upload_id ), null );
            if ( ! is_array( $state ) || (int) $state['course_id'] !== (int) $course_id ) return $this->error( 'cover_upload_not_found', 404, 'Upload not found.' );
            if ( ! hash_equals( (string) $state['token_hash'], hash( 'sha256', $token ) ) ) return $this->error( 'invalid_upload_token', 403, 'Invalid upload token.' );
            if ( (int) $state['expires_at'] <= time() ) return $this->error( 'cover_upload_expired', 410, 'Upload ticket expired.' );
            if ( 'received' === $state['phase'] ) {
                if ( is_string( $bytes ) && hash_equals( (string) ( $state['source_checksum_sha256'] ?? '' ), hash( 'sha256', $bytes ) ) ) {
                    $path = $this->staging->path( $upload_id );
                    if ( ! is_file( $path ) || is_link( $path ) || ! hash_equals( (string) $state['source_checksum_sha256'], (string) hash_file( 'sha256', $path ) ) ) {
                        return $this->error( 'cover_upload_reconciliation_required', 503, 'Staged image needs reconciliation.', [ 'reconciliation_required' => true, 'upload_id' => $upload_id ] );
                    }
                    return [ 'upload_id' => $upload_id, 'received' => true, 'source_checksum_sha256' => $state['source_checksum_sha256'] ];
                }
                return $this->error( 'upload_bytes_conflict', 409, 'Different upload bytes were already accepted.' );
            }
            if ( 'started' !== $state['phase'] ) return $this->error( 'upload_bytes_conflict', 409, 'Upload bytes were already accepted or completion started.' );
            $migration_error = IARF_LMS_Cover_Mutation_Service::migration_pending_error();
            if ( is_wp_error( $migration_error ) ) return $migration_error;
            if ( ! is_string( $bytes ) || '' === $bytes || strlen( $bytes ) > self::max_bytes() || strlen( $bytes ) !== (int) $state['params']['file_size'] ) return $this->error( 'invalid_upload_size', 413, 'Uploaded byte count does not match.' );
            $declared = $state['params']['file_type'];
            if ( ! is_string( $content_type ) || strtolower( trim( explode( ';', $content_type )[0] ) ) !== $declared ) return $this->error( 'upload_mime_mismatch', 415, 'Content type does not match the ticket.' );
            $detected = function_exists( 'getimagesizefromstring' ) ? @getimagesizefromstring( $bytes ) : false;
            if ( ! is_array( $detected ) || ( $detected['mime'] ?? '' ) !== $declared ) return $this->error( 'upload_mime_mismatch', 415, 'Image bytes do not match the declared type.' );
            $checksum = hash( 'sha256', $bytes );
            if ( isset( $state['params']['checksum_sha256'] ) && ! hash_equals( $state['params']['checksum_sha256'], $checksum ) ) return $this->error( 'upload_checksum_mismatch', 409, 'Image checksum does not match.' );
            $staged = $this->staging->stage( $upload_id, $bytes );
            if ( null !== $staged ) return $this->error( 'cover_upload_storage_failed', 503, 'unavailable' === $staged ? 'Private upload staging is unavailable.' : 'Uploaded bytes could not be staged.' );
            $path = $this->staging->path( $upload_id );
            $state['phase'] = 'received';
            $state['source_checksum_sha256'] = $checksum;
            if ( ! $this->staging->save( $upload_id, $state ) ) { @unlink( $path ); return $this->error( 'cover_upload_persistence_failed', 503, 'Uploaded bytes could not be recorded.' ); }
            return [ 'upload_id' => $upload_id, 'received' => true, 'source_checksum_sha256' => $checksum ];
        } finally { $this->staging->unlock( $upload_id, $owner ); }
    }

    public function complete( $course_id, $upload_id, $actor ) {
        $auth = $this->authorize( $course_id, $actor );
        if ( is_wp_error( $auth ) ) return $auth;
        if ( ! $this->staging->valid_id( $upload_id ) ) return $this->error( 'cover_upload_not_found', 404, 'Upload not found.' );
        $owner = $this->staging->lock( $upload_id );
        if ( is_wp_error( $owner ) ) return $owner;
        try {
            $state = get_option( $this->staging->state_key( $upload_id ), null );
            if ( ! is_array( $state ) || (int) $state['course_id'] !== (int) $course_id || (int) $state['actor'] !== (int) $actor ) return $this->error( 'cover_upload_not_found', 404, 'Upload not found.' );
            if ( 'failed' === $state['phase'] && isset( $state['failure'] ) ) {
                // The importer refused the image before it wrote anything, so the caller gets the same code and status again.
                $failure = (array) $state['failure'];
                return new WP_Error( (string) ( $failure['code'] ?? 'cover_upload_failed' ), (string) ( $failure['message'] ?? 'The image was refused.' ),
                    array_merge( (array) ( $failure['data'] ?? [] ), [ 'status' => (int) ( $failure['status'] ?? 0 ), 'upload_id' => $upload_id, 'retryable' => false ] ) );
            }
            if ( 'completed' === $state['phase'] && isset( $state['receipt'] ) ) return $state['receipt'];
            if ( 'completed' === $state['phase'] ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Assignment receipt needs reconciliation.', [ 'reconciliation_required' => true, 'upload_id' => $upload_id ] );
            if ( in_array( $state['phase'], [ 'importing', 'reconciliation' ], true ) ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Upload completion needs reconciliation.', array_merge(
                (array) ( $state['reconciliation'] ?? [] ),
                [ 'retryable' => false, 'reconciliation_required' => true, 'upload_id' => $upload_id, 'course_id' => (int) $course_id ]
            ) );
            if ( (int) $state['expires_at'] <= time() ) return $this->error( 'cover_upload_expired', 410, 'Upload expired.' );
            if ( 'received' !== $state['phase'] ) return $this->error( 'cover_upload_incomplete', 409, 'Upload bytes have not been accepted.' );
            $params = $state['params'];
            if ( 'none' !== $params['assignment_target'] ) {
                $preflight = ( new IARF_LMS_Cover_Mutation_Service( $this->course_service ) )->preflight( $course_id, $params['assignment_target'], $params['syllabus_id'] ?? null, $params['expected_revision'] );
                if ( is_wp_error( $preflight ) ) return $preflight;
            } else {
                $migration_error = IARF_LMS_Cover_Mutation_Service::migration_pending_error();
                if ( is_wp_error( $migration_error ) ) return $migration_error;
            }
            $layout_error = $this->header_layout_schema_error( $params );
            if ( is_wp_error( $layout_error ) ) return $layout_error;
            $path = $this->staging->path( $upload_id );
            if ( ! is_file( $path ) || is_link( $path ) || filesize( $path ) !== $params['file_size'] ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Staged image is missing or changed.', [ 'reconciliation_required' => true, 'upload_id' => $upload_id ] );
            $bytes = file_get_contents( $path );
            if ( false === $bytes || ! hash_equals( $state['source_checksum_sha256'], hash( 'sha256', $bytes ) ) ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Staged image is missing or changed.', [ 'reconciliation_required' => true, 'upload_id' => $upload_id ] );
            $state['phase'] = 'importing';
            if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'cover_upload_persistence_failed', 503, 'Completion could not be reserved.' );
            $import = [ 'content_base64' => base64_encode( $bytes ), 'filename' => $params['file_name'], 'mime_type' => $params['file_type'],
                'checksum_sha256' => $state['source_checksum_sha256'], 'assignment_target' => $params['assignment_target'], 'idempotency_key' => $upload_id ];
            foreach ( [ 'syllabus_id', 'expected_revision', 'image_position', 'image_fit', 'header_layout' ] as $field ) if ( array_key_exists( $field, $params ) ) $import[$field] = $params[$field];
            unset( $bytes );
            try { $result = $this->importer->import( $course_id, $import, $actor ); }
            catch ( Throwable $error ) { $result = $this->error( 'cover_upload_import_exception', 503, 'Image import needs reconciliation.' ); }
            if ( is_wp_error( $result ) ) {
                $error_data = $result->get_error_data();
                $status = is_array( $error_data ) ? (int) ( $error_data['status'] ?? 0 ) : 0;
                $stale = 409 === $status && 'course_revision_conflict' === $result->get_error_code();
                if ( ! $stale && $this->refused( $status, $error_data ) ) {
                    $state['phase'] = 'failed';
                    $state['failure'] = [ 'code' => $result->get_error_code(), 'status' => $status, 'message' => $result->get_error_message(),
                        'data' => array_intersect_key( $error_data, array_flip( [ 'path', 'mime_type', 'reason', 'max_bytes', 'max_dimension', 'max_pixels', 'max_frames', 'width', 'height', 'frames' ] ) ) ];
                    if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Refusal could not be saved.', [ 'retryable' => false, 'reconciliation_required' => true, 'upload_id' => $upload_id, 'source_code' => $result->get_error_code() ] );
                    return new WP_Error( $result->get_error_code(), $result->get_error_message(), array_merge( $error_data, [ 'upload_id' => $upload_id, 'retryable' => false ] ) );
                }
                $state['phase'] = $stale ? 'received' : 'reconciliation';
                $context = array_intersect_key( (array) $error_data, array_flip( [ 'assignment_committed', 'target', 'course_id', 'syllabus_id', 'attachment_id', 'content_revision', 'observed_content_revision', 'image_fit', 'effective_image_fit', 'header_layout', 'effective_header_layout', 'requested_assignment', 'observed_state' ] ) );
                $context = array_merge( $context, [ 'retryable' => false, 'reconciliation_required' => true, 'upload_id' => $upload_id, 'source_code' => $result->get_error_code() ] );
                if ( ! $stale ) $state['reconciliation'] = $context;
                if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Import outcome could not be saved.', $context );
                return $stale ? $result : $this->error( 'cover_upload_reconciliation_required', 503, 'Import outcome needs reconciliation.', $context );
            }
            if ( ! is_array( $result ) || (int) ( $result['attachment']['id'] ?? 0 ) < 1 || ! is_array( $result['course'] ?? null ) ) {
                $state['phase'] = 'reconciliation';
                $this->staging->save( $upload_id, $state );
                return $this->error( 'cover_upload_reconciliation_required', 503, 'Import result needs reconciliation.', [ 'reconciliation_required' => true, 'upload_id' => $upload_id ] );
            }
            $receipt = [ 'success' => true, 'upload_id' => $upload_id, 'course_id' => (int) $course_id,
                'target' => $params['assignment_target'], 'attachment_id' => (int) ( $result['attachment']['id'] ?? 0 ),
                'save_state' => isset( $result['assignment'] ) ? 'saved' : 'imported',
                'content_revision' => (int) ( $result['course']['content_revision'] ?? 0 ),
                'source_checksum_sha256' => $result['source_checksum_sha256'] ?? null,
                'source_checksum_available' => true,
                'processed_checksum_sha256' => $result['processed_checksum_sha256'] ?? null,
                'publication_required' => true,
                'next_step' => 'The cover is on the working draft. Publish the course for learners to see it.',
                'publication_unchanged' => true ];
            if ( is_array( $result['assignment'] ?? null ) ) $receipt = array_replace( $receipt, array_intersect_key(
                $result['assignment'], array_flip( [ 'assignment_committed', 'image_position', 'image_fit', 'effective_image_fit', 'effective_attachment_id', 'cover_mode', 'header_layout', 'effective_header_layout', 'header_image_fit', 'observed_content_revision', 'requested_assignment', 'observed_state' ] )
            ) );
            if ( isset( $params['syllabus_id'] ) ) $receipt['syllabus_id'] = $params['syllabus_id'];
            $state['receipt'] = $receipt;
            $state['phase'] = 'completed';
            $state['receipt_expires_at'] = time() + self::RECEIPT_SECONDS;
            if ( ! $this->staging->save( $upload_id, $state ) ) return $this->error( 'cover_upload_reconciliation_required', 503, 'Assignment receipt could not be saved.', [
                'retryable' => false, 'reconciliation_required' => true, 'upload_id' => $upload_id, 'attachment_id' => $receipt['attachment_id'],
                'target' => $receipt['target'], 'course_id' => (int) $course_id,
                'assignment_committed' => 'saved' === $receipt['save_state'], 'content_revision' => $receipt['content_revision'],
            ] );
            @unlink( $path );
            $this->staging->schedule( $upload_id, $state['receipt_expires_at'] + 60 );
            return $receipt;
        } finally { $this->staging->unlock( $upload_id, $owner ); }
    }

    /** An importer 4xx that says nothing was stored is the caller's answer. Anything that might have stored the image or the assignment stays a reconciliation case. */
    private function refused( $status, $error_data ) {
        return $status >= 400 && $status < 500 && is_array( $error_data )
            && empty( $error_data['reconciliation_required'] ) && empty( $error_data['assignment_committed'] )
            && ! isset( $error_data['attachment_id'] );
    }

    public function cleanup( $upload_id ) {
        return $this->staging->sweep( $upload_id, array( 'actor', 'course_id' ) );
    }
}
