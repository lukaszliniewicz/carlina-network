<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Secure learner upload and removal workflow for assignment submissions. */
final class IARF_LMS_Assessment_Artifact_Service {
    private const MIME_BY_EXTENSION = [
        'pdf' => [ 'application/pdf' ],
        'txt' => [ 'text/plain', 'application/octet-stream' ],
        'csv' => [ 'text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel' ],
        'rtf' => [ 'text/rtf', 'application/rtf', 'application/octet-stream' ],
        'doc' => [ 'application/msword', 'application/octet-stream' ],
        'docx' => [ 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream' ],
        'odt' => [ 'application/vnd.oasis.opendocument.text', 'application/zip', 'application/octet-stream' ],
        'xls' => [ 'application/vnd.ms-excel', 'application/octet-stream' ],
        'xlsx' => [ 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream' ],
        'ppt' => [ 'application/vnd.ms-powerpoint', 'application/octet-stream' ],
        'pptx' => [ 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip', 'application/x-zip-compressed', 'application/octet-stream' ],
        'jpg' => [ 'image/jpeg' ],
        'jpeg' => [ 'image/jpeg' ],
        'png' => [ 'image/png' ],
        'webp' => [ 'image/webp' ],
        'zip' => [ 'application/zip', 'application/x-zip-compressed', 'application/octet-stream' ],
    ];

    private $attempts;
    private $artifacts;

    public function __construct( $attempts = null, $artifacts = null ) {
        $this->attempts = $attempts ?: new IARF_LMS_Assessment_Attempt_Repository();
        $this->artifacts = $artifacts ?: new IARF_LMS_Assessment_Artifact_Repository();
    }

    public function upload( $course_id, $attempt_id, $item_uuid, $expected_revision, array $file, $user_id ) {
        global $wpdb;
        $authorized = $this->editable_attempt( $course_id, $attempt_id, $item_uuid, $user_id );
        if ( is_wp_error( $authorized ) ) return $authorized;
        [ $attempt, $item ] = $authorized;
        if ( (int) $attempt['attempt_revision'] !== absint( $expected_revision ) ) {
            return new WP_Error( 'attempt_revision_conflict', 'This attempt changed in another tab. Reload before uploading.', [ 'status' => 409, 'current_revision' => (int) $attempt['attempt_revision'] ] );
        }
        $existing_files = $this->artifacts->list_for_item( $attempt_id, $item_uuid );
        $max_files = max( 1, min( 20, (int) ( $item['settings']['max_files'] ?? 5 ) ) );
        if ( count( $existing_files ) >= $max_files ) return new WP_Error( 'assignment_file_limit', 'Remove a file before uploading another.', [ 'status' => 409, 'max_files' => $max_files ] );

        $validated = $this->validate_upload( $file, (array) ( $item['settings'] ?? [] ) );
        if ( is_wp_error( $validated ) ) return $validated;
        $duplicate = $this->artifacts->find_by_hash_for_item( $attempt_id, $item_uuid, $validated['sha256'] );
        if ( $duplicate ) return $this->attempt_projection( $course_id, $attempt_id, $user_id );
        $scan = $this->scan_upload( $validated, [
            'course_id' => absint( $course_id ),
            'attempt_id' => absint( $attempt_id ),
            'item_uuid' => (string) $item_uuid,
            'user_id' => absint( $user_id ),
        ] );
        if ( is_wp_error( $scan ) ) return $scan;
        if ( ! class_exists( 'IARF_Protected_Media_Ingest_Service' ) ) return new WP_Error( 'assignment_storage_unavailable', 'Protected assignment storage is unavailable.', [ 'status' => 503 ] );

        $ingested = IARF_Protected_Media_Ingest_Service::ingest_file( $validated['tmp_name'], [
            'filename' => $validated['filename'],
            'mime_type' => $validated['mime'],
            'title' => pathinfo( $validated['filename'], PATHINFO_FILENAME ),
            'owner_user_id' => absint( $user_id ),
            'kind' => 'lms_assessment_artifact',
            'usage' => 'assessment_submission',
            'visibility' => 'user_private',
            'reference_type' => 'lms_course',
            'reference_id' => absint( $course_id ),
            'reference_sub_id' => absint( $attempt_id ),
            'role' => 'assessment_submission',
            'checksum_sha256' => $validated['sha256'],
            'metadata' => [
                'course_id' => absint( $course_id ),
                'attempt_id' => absint( $attempt_id ),
                'item_uuid' => (string) $item_uuid,
            ],
        ] );
        if ( is_wp_error( $ingested ) ) return $ingested;

        $artifact_id = 0;
        $wpdb->query( 'START TRANSACTION' );
        try {
            $locked = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $locked || (int) $locked['user_id'] !== (int) $user_id || (int) $locked['attempt_revision'] !== absint( $expected_revision ) ) throw new RuntimeException( 'This attempt changed while the file was uploading. Reload and try again.' );
            if ( ! in_array( $locked['status'], [ 'in_progress', 'reopened' ], true ) ) throw new RuntimeException( 'This attempt is no longer editable.' );
            // The attempt row lock serializes concurrent uploads. Repeat the
            // checks made before ingest so two tabs cannot exceed the limit or
            // attach duplicate active content.
            if ( $this->artifacts->find_by_hash_for_item( $attempt_id, $item_uuid, $validated['sha256'] ) ) {
                $wpdb->query( 'ROLLBACK' );
                $this->discard_ingest( $ingested );
                return $this->attempt_projection( $course_id, $attempt_id, $user_id );
            }
            if ( count( $this->artifacts->list_for_item( $attempt_id, $item_uuid ) ) >= $max_files ) {
                $wpdb->query( 'ROLLBACK' );
                $this->discard_ingest( $ingested );
                return new WP_Error( 'assignment_file_limit', 'Remove a file before uploading another.', [ 'status' => 409, 'max_files' => $max_files ] );
            }
            $response_id = $this->attempts->ensure_response( $attempt_id, $item_uuid );
            if ( ! $response_id ) throw new RuntimeException( 'Could not prepare the assignment response.' );
            $artifact_id = $this->artifacts->create( [
                'attempt_id' => absint( $attempt_id ),
                'response_id' => $response_id,
                'item_uuid' => (string) $item_uuid,
                'media_object_id' => (int) ( $ingested['object']['id'] ?? 0 ),
                'original_filename' => $validated['filename'],
                'detected_mime' => $validated['mime'],
                'byte_size' => $validated['bytes'],
                'sha256' => $validated['sha256'],
                'scan_status' => 'clean',
            ] );
            if ( ! $artifact_id ) throw new RuntimeException( 'Could not attach the uploaded file to this response.' );
            $artifact_ids = $this->artifacts->active_ids_for_item( $attempt_id, $item_uuid );
            $encoded = wp_json_encode( [ 'artifact_ids' => $artifact_ids ] );
            if ( ! $this->attempts->save_response( $attempt_id, $item_uuid, $encoded, hash( 'sha256', (string) $encoded ) ) ) throw new RuntimeException( 'Could not save the uploaded file response.' );
            if ( ! $this->attempts->advance_revision( $attempt_id, $expected_revision ) ) throw new RuntimeException( 'This attempt changed while the file was uploading. Reload and try again.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the uploaded assignment file.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            $this->discard_ingest( $ingested );
            $code = false !== stripos( $error->getMessage(), 'changed' ) ? 'attempt_revision_conflict' : 'assignment_artifact_save_failed';
            return new WP_Error( $code, $error->getMessage(), [ 'status' => 'attempt_revision_conflict' === $code ? 409 : 500 ] );
        }

        IARF_LMS_Learning_Audit_Service::record( 'assessment_artifact_uploaded', $course_id, 'assessment_artifact', $artifact_id, [ 'attempt_id' => absint( $attempt_id ), 'item_uuid' => (string) $item_uuid ], '', [], [ 'filename' => $validated['filename'], 'bytes' => $validated['bytes'], 'sha256' => $validated['sha256'] ], $user_id );
        return $this->attempt_projection( $course_id, $attempt_id, $user_id );
    }

    public function remove( $course_id, $attempt_id, $artifact_id, $expected_revision, $user_id ) {
        global $wpdb;
        $artifact = $this->artifacts->get( $artifact_id );
        if ( ! $artifact || (int) $artifact['attempt_id'] !== absint( $attempt_id ) || ! empty( $artifact['removed_at'] ) ) return new WP_Error( 'assignment_artifact_not_found', 'Assignment file not found.', [ 'status' => 404 ] );
        $authorized = $this->editable_attempt( $course_id, $attempt_id, $artifact['item_uuid'], $user_id );
        if ( is_wp_error( $authorized ) ) return $authorized;
        $attempt = $authorized[0];
        if ( (int) $attempt['attempt_revision'] !== absint( $expected_revision ) ) return new WP_Error( 'attempt_revision_conflict', 'This attempt changed in another tab. Reload before removing the file.', [ 'status' => 409, 'current_revision' => (int) $attempt['attempt_revision'] ] );

        $wpdb->query( 'START TRANSACTION' );
        try {
            $locked = $this->attempts->get( $course_id, $attempt_id, true );
            if ( ! $locked || (int) $locked['user_id'] !== (int) $user_id || (int) $locked['attempt_revision'] !== absint( $expected_revision ) ) throw new RuntimeException( 'This attempt changed in another tab. Reload before removing the file.' );
            if ( ! $this->artifacts->mark_removed( $artifact_id ) ) throw new RuntimeException( 'The assignment file was already removed.' );
            $artifact_ids = $this->artifacts->active_ids_for_item( $attempt_id, $artifact['item_uuid'] );
            $encoded = wp_json_encode( [ 'artifact_ids' => $artifact_ids ] );
            if ( ! $this->attempts->save_response( $attempt_id, $artifact['item_uuid'], $encoded, hash( 'sha256', (string) $encoded ) ) ) throw new RuntimeException( 'Could not update the assignment response.' );
            if ( ! $this->attempts->advance_revision( $attempt_id, $expected_revision ) ) throw new RuntimeException( 'This attempt changed in another tab. Reload before removing the file.' );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'Could not commit the file removal.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'assignment_artifact_remove_failed', $error->getMessage(), [ 'status' => 409 ] );
        }
        if ( class_exists( 'IARF_Media_Registry' ) ) {
            $object = IARF_Media_Registry::get_object( (int) $artifact['media_object_id'] );
            if ( $object ) IARF_Media_Registry::update_object( (int) $artifact['media_object_id'], [ 'state' => 'deleted', 'policy_generation' => (int) $object['policy_generation'] + 1 ] );
        }
        IARF_LMS_Learning_Audit_Service::record( 'assessment_artifact_removed', $course_id, 'assessment_artifact', $artifact_id, [ 'attempt_id' => absint( $attempt_id ) ], '', $artifact, [], $user_id );
        return $this->attempt_projection( $course_id, $attempt_id, $user_id );
    }

    private function editable_attempt( $course_id, $attempt_id, $item_uuid, $user_id ) {
        // Asked here as well as in the attempt service's get(), which gives the answer: a refused upload or removal must not have been written.
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) return $refusal;
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'assignments', $course_id ) ) return new WP_Error( 'assignments_disabled', 'Assignment uploads are not enabled for this item.', [ 'status' => 404 ] );
        $attempt = $this->attempts->get( $course_id, $attempt_id );
        if ( ! $attempt ) return new WP_Error( 'assessment_attempt_not_found', 'Assessment attempt not found.', [ 'status' => 404 ] );
        if ( (int) $attempt['user_id'] !== (int) $user_id ) return new WP_Error( 'assessment_attempt_forbidden', 'You cannot change this attempt.', [ 'status' => 403 ] );
        if ( ! in_array( $attempt['status'], [ 'in_progress', 'reopened' ], true ) ) return new WP_Error( 'assessment_attempt_locked', 'This attempt is no longer editable.', [ 'status' => 409 ] );
        if ( IARF_LMS_Assessment_Attempt_Service::attempt_expired( $attempt, IARF_LMS_Assessment_Attempt_Service::SAVE_GRACE_SECONDS ) ) return new WP_Error( 'assessment_deadline_passed', 'The attempt time limit has ended.', [ 'status' => 409 ] );
        foreach ( (array) ( $attempt['attempt_snapshot']['assessment']['items'] ?? [] ) as $item ) {
            if ( hash_equals( (string) ( $item['item_uuid'] ?? '' ), (string) $item_uuid ) ) {
                if ( 'file_submission' !== (string) ( $item['item_type'] ?? '' ) ) return new WP_Error( 'assignment_file_not_supported', 'This assessment item does not accept file uploads.', [ 'status' => 400 ] );
                return [ $attempt, $item ];
            }
        }
        return new WP_Error( 'assessment_item_not_found', 'This item is not part of the delivered attempt.', [ 'status' => 404 ] );
    }

    private function validate_upload( array $file, array $settings ) {
        $error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
        if ( UPLOAD_ERR_OK !== $error ) return new WP_Error( 'assignment_upload_failed', 'The assignment file did not upload successfully.', [ 'status' => 400, 'upload_error' => $error ] );
        $tmp_name = (string) ( $file['tmp_name'] ?? '' );
        if ( '' === $tmp_name || ! is_file( $tmp_name ) || ! is_readable( $tmp_name ) ) return new WP_Error( 'assignment_upload_missing', 'The uploaded assignment file is unavailable.', [ 'status' => 400 ] );
        if ( ! is_uploaded_file( $tmp_name ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) return new WP_Error( 'assignment_upload_invalid', 'The assignment upload could not be verified.', [ 'status' => 400 ] );
        $filename = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
        $extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
        if ( '' === $filename || ! isset( self::MIME_BY_EXTENSION[ $extension ] ) ) return new WP_Error( 'assignment_file_type_rejected', 'This file type is not accepted for assignments.', [ 'status' => 415 ] );
        $accepted = array_values( array_filter( array_map( 'sanitize_key', (array) ( $settings['accepted_file_types'] ?? [] ) ) ) );
        if ( $accepted && ! in_array( sanitize_key( $extension ), $accepted, true ) ) return new WP_Error( 'assignment_file_type_rejected', 'This assessment does not accept that file type.', [ 'status' => 415, 'accepted' => $accepted ] );
        $bytes = (int) filesize( $tmp_name );
        $max_bytes = max( 1, min( 100, (int) ( $settings['max_file_size_mb'] ?? 20 ) ) ) * MB_IN_BYTES;
        if ( $bytes < 1 || $bytes > $max_bytes ) return new WP_Error( 'assignment_file_size_rejected', 'The assignment file is empty or exceeds the configured size limit.', [ 'status' => 413, 'max_bytes' => $max_bytes ] );
        $detected = '';
        if ( class_exists( 'finfo' ) ) {
            $finfo = new finfo( FILEINFO_MIME_TYPE );
            $detected = sanitize_mime_type( (string) $finfo->file( $tmp_name ) );
        }
        if ( '' === $detected ) $detected = sanitize_mime_type( (string) ( $file['type'] ?? '' ) );
        if ( ! in_array( $detected, self::MIME_BY_EXTENSION[ $extension ], true ) ) return new WP_Error( 'assignment_mime_mismatch', 'The file contents do not match the filename extension.', [ 'status' => 415 ] );
        if ( in_array( $extension, [ 'jpg', 'jpeg', 'png', 'webp' ], true ) && false === @getimagesize( $tmp_name ) ) return new WP_Error( 'assignment_image_invalid', 'The uploaded image could not be validated.', [ 'status' => 415 ] );
        $sha256 = hash_file( 'sha256', $tmp_name );
        if ( ! is_string( $sha256 ) || ! preg_match( '/^[a-f0-9]{64}$/', $sha256 ) ) return new WP_Error( 'assignment_checksum_failed', 'The assignment file could not be verified.', [ 'status' => 400 ] );
        return [ 'tmp_name' => $tmp_name, 'filename' => $filename, 'extension' => $extension, 'mime' => $detected, 'bytes' => $bytes, 'sha256' => $sha256 ];
    }

    /**
     * Fail closed unless the host provides a synchronous malware scanner.
     *
     * The `iarf_lms_assessment_artifact_scan` filter receives null, the
     * verified temporary path, and bounded metadata. It must return `clean`
     * (or [ 'status' => 'clean' ]) only after inspecting the bytes, a
     * WP_Error for a provider failure, or `infected` for rejected content.
     */
    private function scan_upload( array $validated, array $context ) {
        if ( ! has_filter( 'iarf_lms_assessment_artifact_scan' ) ) {
            return new WP_Error( 'assignment_scanner_unavailable', 'Assignment uploads are unavailable until the site malware scanner is configured.', [ 'status' => 503 ] );
        }
        /**
         * Lets the site's malware scanner check an assignment file; uploads are refused while none is hooked.
         * Return `clean` after checking the file, `infected` to reject it, or a WP_Error when the scan fails.
         */
        $result = apply_filters( 'iarf_lms_assessment_artifact_scan', null, (string) $validated['tmp_name'], [
            'filename' => (string) $validated['filename'],
            'mime' => (string) $validated['mime'],
            'bytes' => (int) $validated['bytes'],
            'sha256' => (string) $validated['sha256'],
            'context' => $context,
        ] );
        if ( is_wp_error( $result ) ) {
            error_log( sprintf( 'iarf-network: LMS assignment scan provider failed for %s: %s', (string) $validated['sha256'], $result->get_error_message() ) );
            return new WP_Error( 'assignment_scan_failed', 'The assignment file could not be security-scanned. Try again later.', [ 'status' => 503 ] );
        }
        $status = sanitize_key( (string) ( is_array( $result ) ? ( $result['status'] ?? '' ) : $result ) );
        if ( 'infected' === $status || 'rejected' === $status ) {
            return new WP_Error( 'assignment_file_rejected', 'The assignment file did not pass the site security scan.', [ 'status' => 422 ] );
        }
        if ( 'clean' !== $status ) {
            return new WP_Error( 'assignment_scan_failed', 'The assignment file could not be security-scanned. Try again later.', [ 'status' => 503 ] );
        }
        return true;
    }

    private function discard_ingest( array $ingested ) {
        if ( class_exists( 'IARF_Media_Registry' ) ) {
            $reference_id = (int) ( $ingested['reference_id'] ?? 0 );
            if ( $reference_id ) IARF_Media_Registry::delete_reference( $reference_id );
            $object_id = (int) ( $ingested['object']['id'] ?? 0 );
            $object = $object_id ? IARF_Media_Registry::get_object( $object_id ) : null;
            if ( $object ) IARF_Media_Registry::update_object( $object_id, [ 'state' => 'deleted', 'policy_generation' => (int) $object['policy_generation'] + 1 ] );
        }
    }

    private function attempt_projection( $course_id, $attempt_id, $user_id ) {
        return ( new IARF_LMS_Assessment_Attempt_Service() )->get( $course_id, $attempt_id, $user_id );
    }
}
