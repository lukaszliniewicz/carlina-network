<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * JSON-safe image acquisition, validation, sanitation, and destination import.
 *
 * The service never accepts a local path from a request. Every external source
 * is copied into a Network-owned work directory before validation.
 */
final class IARF_Image_Import_Service {
    const DESTINATION_PROTECTED = 'protected';
    const DESTINATION_EDITORIAL = 'editorial';
    const DEFAULT_MAX_BYTES = 8388608; // 8 MiB decoded.
    const DEFAULT_PROCESS_SECONDS = 20;
    const IDEMPOTENCY_TTL = DAY_IN_SECONDS;
    const IDEMPOTENCY_OPTION_PREFIX = '_iarf_img_imp_';

    private static $mime_extensions = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
        'image/avif' => 'avif',
    ];

    public function preview( $destination, $params, $actor_user_id ) {
        $destination = $this->normalize_destination( $destination );
        if ( is_wp_error( $destination ) ) return $destination;
        $params = is_array( $params ) ? $params : [];
        $policy = $this->resolve_policy( $destination, $params, (int) $actor_user_id );
        if ( is_wp_error( $policy ) ) return $policy;

        $source = $this->acquire_source( $destination, $params, (int) $actor_user_id );
        if ( is_wp_error( $source ) ) return $source;
        try {
            $validated = $this->validate_image( $source, $params, false );
            if ( is_wp_error( $validated ) ) return $validated;
            return [
                'success'     => true,
                'preview'     => true,
                'mutated'     => false,
                'destination' => $destination,
                'source_type' => $source['source_type'],
                'source_checksum_sha256' => $validated['checksum_sha256'],
                'source_checksum_available' => true,
                'processed_checksum_sha256' => null,
                'processing_pending' => true,
                'image'       => $this->bounded_image_metadata( $validated ),
                'policy'      => $this->public_policy_summary( $policy ),
                'metadata'    => $this->normalize_editorial_metadata( $params ),
                'warnings'    => $this->validation_warnings( $validated, $params ),
            ];
        } finally {
            $this->cleanup_source( $source );
        }
    }

    public function import( $destination, $params, $actor_user_id ) {
        $destination = $this->normalize_destination( $destination );
        if ( is_wp_error( $destination ) ) return $destination;
        $params = is_array( $params ) ? $params : [];
        $actor_user_id = (int) $actor_user_id;
        $policy = $this->resolve_policy( $destination, $params, $actor_user_id );
        if ( is_wp_error( $policy ) ) return $policy;

        $idempotency = $this->prepare_idempotency( $destination, $params, $policy, $actor_user_id );
        if ( is_wp_error( $idempotency ) ) return $idempotency;
        if ( ! empty( $idempotency['replay'] ) ) {
            $response = $this->attachment_response(
                (int) $idempotency['attachment_id'],
                $destination,
                (string) ( $idempotency['source_type'] ?? 'unknown' ),
                $policy,
                true,
                (string) ( $idempotency['source_checksum_sha256'] ?? '' ),
                (string) ( $idempotency['processed_checksum_sha256'] ?? '' )
            );
            if ( ! is_wp_error( $response ) ) return $response;
            if ( 'image_import_checksum_storage_mismatch' === $response->get_error_code() ) return $response;
            if ( ! empty( $idempotency['option_key'] ) ) delete_option( $idempotency['option_key'] );
            $idempotency = $this->prepare_idempotency( $destination, $params, $policy, $actor_user_id );
            if ( is_wp_error( $idempotency ) ) return $idempotency;
        }

        $source = null;
        $sanitized = null;
        $attachment_id = 0;
        $completed = false;
        $source_checksum = '';
        $processed_checksum = '';
        try {
            $source = $this->acquire_source( $destination, $params, $actor_user_id );
            if ( is_wp_error( $source ) ) return $source;
            $validated = $this->validate_image( $source, $params, true );
            if ( is_wp_error( $validated ) ) return $validated;
            $source_checksum = $validated['checksum_sha256'];
            $sanitized = $this->sanitize_image( $validated );
            if ( is_wp_error( $sanitized ) ) return $sanitized;
            $validated = $this->validate_image( $sanitized + [
                'source_type' => $source['source_type'],
                'declared_mime_type' => $validated['declared_mime_type'],
            ], $params, true, false );
            if ( is_wp_error( $validated ) ) return $validated;
            $processed_checksum = $validated['checksum_sha256'];

            if ( self::DESTINATION_PROTECTED === $destination ) {
                $created = $this->create_protected_attachment( $validated, $params, $policy );
            } else {
                $created = $this->create_editorial_attachment( $validated, $params, $policy );
            }
            if ( is_wp_error( $created ) ) return $created;
            $attachment_id = (int) $created;
            update_post_meta( $attachment_id, '_iarf_media_source_checksum_sha256', $source_checksum );

            $response = $this->attachment_response(
                $attachment_id,
                $destination,
                $source['source_type'],
                $policy,
                false,
                $source_checksum,
                $processed_checksum
            );
            if ( is_wp_error( $response ) ) {
                $compensated = $this->compensate_attachment( $attachment_id, $destination );
                $attachment_id = 0;
                if ( is_wp_error( $compensated ) ) return $compensated;
                return $response;
            }

            $stored = $this->complete_idempotency(
                $idempotency,
                $attachment_id,
                $source['source_type'],
                $source_checksum,
                $processed_checksum
            );
            if ( is_wp_error( $stored ) ) {
                $compensated = $this->compensate_attachment( $attachment_id, $destination );
                $attachment_id = 0;
                if ( is_wp_error( $compensated ) ) return $compensated;
                return $stored;
            }
            $completed = true;
            return $response;
        } finally {
            if ( is_array( $sanitized ) ) $this->cleanup_source( $sanitized );
            if ( is_array( $source ) ) $this->cleanup_source( $source );
            if ( ! $completed ) $this->release_idempotency( $idempotency );
        }
    }

    /**
     * Validate a destination policy without reading the image source. This is
     * useful to owner services such as LMS before they call import().
     */
    public function policy( $destination, $params, $actor_user_id ) {
        $destination = $this->normalize_destination( $destination );
        return is_wp_error( $destination )
            ? $destination
            : $this->resolve_policy( $destination, is_array( $params ) ? $params : [], (int) $actor_user_id );
    }

    private function normalize_destination( $destination ) {
        $destination = sanitize_key( (string) $destination );
        if ( ! in_array( $destination, [ self::DESTINATION_PROTECTED, self::DESTINATION_EDITORIAL ], true ) ) {
            return new WP_Error( 'image_import_destination_invalid', 'The image destination is invalid.', [ 'status' => 400 ] );
        }
        return $destination;
    }

    private function resolve_policy( $destination, $params, $actor_user_id ) {
        if ( $actor_user_id <= 0 ) {
            return new WP_Error( 'rest_forbidden', 'Authentication is required to import images.', [ 'status' => 401 ] );
        }
        if ( self::DESTINATION_EDITORIAL === $destination ) {
            if ( ! user_can( $actor_user_id, 'upload_files' ) ) {
                return new WP_Error( 'rest_forbidden', 'You cannot add images to the WordPress Media Library.', [ 'status' => 403 ] );
            }
            $parent_post_id = max( 0, (int) ( $params['parent_post_id'] ?? 0 ) );
            if ( $parent_post_id > 0 && ! user_can( $actor_user_id, 'edit_post', $parent_post_id ) ) {
                return new WP_Error( 'rest_forbidden', 'You cannot attach an image to that post.', [ 'status' => 403, 'path' => '/parent_post_id' ] );
            }
            return [
                'owner_user_id' => $actor_user_id,
                'visibility'    => 'public_editorial',
                'usage'         => 'wordpress_media_library',
                'reference_type'=> 'wordpress_post',
                'reference_id'  => $parent_post_id,
                'group_id'      => 0,
                'role'          => 'attachment',
                'parent_post_id'=> $parent_post_id,
            ];
        }

        if ( ! user_can( $actor_user_id, 'upload_files' ) && ! user_can( $actor_user_id, 'read' ) ) {
            return new WP_Error( 'rest_forbidden', 'You cannot import protected Network images.', [ 'status' => 403 ] );
        }

        $usage = sanitize_key( (string) ( $params['usage'] ?? 'user_library' ) );
        $requested_owner = max( 0, (int) ( $params['owner_user_id'] ?? $actor_user_id ) );
        $is_admin = user_can( $actor_user_id, 'manage_options' );
        if ( $requested_owner <= 0 ) $requested_owner = $actor_user_id;
        if ( $requested_owner !== $actor_user_id && ! $is_admin ) {
            return new WP_Error( 'rest_forbidden', 'You cannot import media for another user.', [ 'status' => 403, 'path' => '/owner_user_id' ] );
        }

        $policy = [
            'owner_user_id' => $requested_owner,
            'visibility'    => 'user_private',
            'usage'         => $usage,
            'reference_type'=> 'user_library',
            'reference_id'  => $requested_owner,
            'group_id'      => 0,
            'role'          => 'attachment',
            'parent_post_id'=> 0,
        ];

        if ( 'user_library' === $usage ) {
            if ( ! empty( $params['visibility'] ) && 'user_private' !== sanitize_key( (string) $params['visibility'] ) ) {
                return new WP_Error( 'image_import_visibility_invalid', 'User-library images must remain user_private.', [ 'status' => 400, 'path' => '/visibility' ] );
            }
            return $policy;
        }

        if ( 'group_media' === $usage ) {
            $group_id = max( 0, (int) ( $params['group_id'] ?? $params['reference_id'] ?? 0 ) );
            if ( $group_id <= 0 ) {
                return new WP_Error( 'image_import_group_required', 'group_id is required for group media.', [ 'status' => 400, 'path' => '/group_id' ] );
            }
            if ( ! $is_admin && ( ! function_exists( 'iarf_user_has_full_group_access' ) || ! iarf_user_has_full_group_access( $actor_user_id, $group_id ) ) ) {
                return new WP_Error( 'rest_forbidden', 'You cannot add media to that group.', [ 'status' => 403 ] );
            }
            $visibility = sanitize_key( (string) ( $params['visibility'] ?? 'group_private' ) );
            if ( ! in_array( $visibility, [ 'group_private', 'group_public' ], true ) ) {
                return new WP_Error( 'image_import_visibility_invalid', 'Group media visibility must be group_private or group_public.', [ 'status' => 400, 'path' => '/visibility' ] );
            }
            return array_replace( $policy, [
                'visibility'     => $visibility,
                'reference_type' => 'group_media',
                'reference_id'   => $group_id,
                'group_id'       => $group_id,
            ] );
        }

        if ( 'course_image' === $usage ) {
            $course_id = max( 0, (int) ( $params['course_id'] ?? $params['reference_id'] ?? 0 ) );
            if ( $course_id <= 0 ) {
                return new WP_Error( 'image_import_course_required', 'course_id is required for a course image.', [ 'status' => 400, 'path' => '/course_id' ] );
            }
            if ( ! $is_admin
                && ( ! class_exists( 'IARF_LMS_Access_Policy' )
                    || ! IARF_LMS_Access_Policy::can_work_with_course_id( $course_id, $actor_user_id ) )
            ) {
                return new WP_Error( 'rest_forbidden', 'You cannot manage that course image.', [ 'status' => 403 ] );
            }
            $visibility = sanitize_key( (string) ( $params['visibility'] ?? 'user_private' ) );
            if ( 'user_private' !== $visibility ) {
                return new WP_Error( 'image_import_visibility_invalid', 'A mutable course image must remain user_private until its course revision is published.', [ 'status' => 400, 'path' => '/visibility' ] );
            }
            return array_replace( $policy, [
                'visibility'     => $visibility,
                'reference_type' => 'lms_course',
                'reference_id'   => $course_id,
                'group_id'       => max( 0, (int) ( $params['group_id'] ?? 0 ) ),
                'role'           => 'image_working',
            ] );
        }

        if ( 'lms_page_figure' === $usage ) {
            $course_id = max( 0, (int) ( $params['course_id'] ?? $params['reference_id'] ?? 0 ) );
            if ( $course_id <= 0 ) {
                return new WP_Error( 'image_import_course_required', 'course_id is required for a text figure.', [ 'status' => 400, 'path' => '/course_id' ] );
            }
            $may_work = class_exists( 'IARF_LMS_Access_Policy' )
                && IARF_LMS_Access_Policy::can_work_with_course_id( $course_id, $actor_user_id );
            if ( ! $may_work && class_exists( 'IARF_LMS_Page_Translation_Service' ) ) {
                // An invitation-granted translator may hold a text figure for
                // their own language even without a course-language row.
                $languages = ( new IARF_LMS_Page_Translation_Service() )->allowed_translation_languages( $course_id, $actor_user_id );
                $may_work  = is_array( $languages ) && array() !== $languages;
            }
            if ( ! $is_admin && ! $may_work ) {
                return new WP_Error( 'rest_forbidden', 'You cannot manage that course text figure.', [ 'status' => 403 ] );
            }
            $visibility = sanitize_key( (string) ( $params['visibility'] ?? 'user_private' ) );
            if ( 'user_private' !== $visibility ) {
                return new WP_Error( 'image_import_visibility_invalid', 'A working text figure must remain user_private until its course revision is published.', [ 'status' => 400, 'path' => '/visibility' ] );
            }
            return array_replace( $policy, [
                'visibility'     => $visibility,
                'reference_type' => 'lms_course',
                'reference_id'   => $course_id,
                'group_id'       => 0,
                'role'           => 'text_figure_working',
            ] );
        }

        if ( 'membership_application' === $usage ) {
            if ( ! $is_admin ) {
                return new WP_Error( 'rest_forbidden', 'Only administrators can import membership-application media.', [ 'status' => 403 ] );
            }
            $application_id = max( 0, (int) ( $params['application_id'] ?? $params['reference_id'] ?? 0 ) );
            if ( $application_id <= 0 ) {
                return new WP_Error( 'image_import_application_required', 'application_id is required.', [ 'status' => 400, 'path' => '/application_id' ] );
            }
            return array_replace( $policy, [
                'visibility'     => 'admin_private',
                'reference_type' => 'membership_application',
                'reference_id'   => $application_id,
                'role'           => sanitize_key( (string) ( $params['role'] ?? 'supporting_image' ) ),
            ] );
        }

        if ( 'activity_pending' === $usage ) {
            return array_replace( $policy, [
                'visibility'     => 'user_private',
                'reference_type' => 'activity_pending',
                'reference_id'   => max( 0, (int) ( $params['reference_id'] ?? 0 ) ),
            ] );
        }

        if ( ! $is_admin ) {
            return new WP_Error( 'image_import_usage_invalid', 'The protected media usage is not registered.', [ 'status' => 400, 'path' => '/usage' ] );
        }

        $registered = [
            'network_media' => [
                'visibility'     => sanitize_key( (string) ( $params['visibility'] ?? 'admin_private' ) ),
                'reference_type' => 'network_media',
                'reference_id'   => max( 0, (int) ( $params['reference_id'] ?? 0 ) ),
                'group_id'       => max( 0, (int) ( $params['group_id'] ?? 0 ) ),
                'role'           => sanitize_key( (string) ( $params['role'] ?? 'attachment' ) ),
            ],
        ];
        /**
         * Register an additional administrator-only protected-image usage.
         *
         * Each keyed definition must be an array containing a non-empty
         * reference_type. The importer still enforces its private visibility
         * allow-list and retains the already-authorized owner.
         */
        $registered = apply_filters(
            'iarf_image_import_admin_usage_policies',
            $registered,
            $params,
            $actor_user_id
        );
        $definition = is_array( $registered ) && isset( $registered[ $usage ] ) && is_array( $registered[ $usage ] )
            ? $registered[ $usage ]
            : null;
        if ( ! is_array( $definition ) ) {
            return new WP_Error( 'image_import_usage_invalid', 'The protected media usage is not registered.', [ 'status' => 400, 'path' => '/usage' ] );
        }

        $visibility = sanitize_key( (string) ( $definition['visibility'] ?? 'admin_private' ) );
        if ( ! in_array( $visibility, [ 'admin_private', 'user_private', 'members' ], true ) ) {
            return new WP_Error( 'image_import_visibility_invalid', 'The requested visibility is invalid.', [ 'status' => 400, 'path' => '/visibility' ] );
        }
        $reference_type = sanitize_key( (string) ( $definition['reference_type'] ?? '' ) );
        if ( '' === $reference_type ) {
            return new WP_Error( 'image_import_usage_policy_invalid', 'The registered usage policy has no reference type.', [ 'status' => 500 ] );
        }
        return array_replace( $policy, [
            'visibility'     => $visibility,
            'reference_type' => $reference_type,
            'reference_id'   => max( 0, (int) ( $definition['reference_id'] ?? 0 ) ),
            'group_id'       => max( 0, (int) ( $definition['group_id'] ?? 0 ) ),
            'role'           => sanitize_key( (string) ( $definition['role'] ?? 'attachment' ) ),
        ] );
    }

    private function acquire_source( $destination, $params, $actor_user_id ) {
        $source_types = array_values( array_filter( [
            ! empty( $params['attachment_id'] ) ? 'attachment' : '',
            ! empty( $params['gdrive_file_id'] ) ? 'gdrive' : '',
            ! empty( $params['source_url'] ) ? 'url' : '',
            ! empty( $params['content_base64'] ) ? 'base64' : '',
        ] ) );
        if ( 1 !== count( $source_types ) ) {
            return new WP_Error(
                'image_import_source_required',
                'Provide exactly one of attachment_id, gdrive_file_id, source_url, or content_base64.',
                [ 'status' => 400, 'path' => '/source' ]
            );
        }

        $source_type = $source_types[0];
        $maximum = $this->maximum_bytes();
        $claimed_filename = sanitize_file_name( (string) ( $params['filename'] ?? '' ) );
        $declared_mime = sanitize_mime_type( (string) ( $params['mime_type'] ?? '' ) );
        $path = $this->allocate_work_file( $claimed_filename ?: 'image-import.bin' );
        if ( is_wp_error( $path ) ) return $path;

        $result = null;
        if ( 'attachment' === $source_type ) {
            $result = $this->copy_attachment_source( (int) $params['attachment_id'], $path, $actor_user_id, $maximum, $destination );
        } elseif ( 'gdrive' === $source_type ) {
            $result = $this->copy_drive_source( (string) $params['gdrive_file_id'], $path, $maximum );
        } elseif ( 'url' === $source_type ) {
            $result = $this->copy_url_source( (string) $params['source_url'], $path, $maximum );
        } else {
            $result = $this->copy_base64_source( (string) $params['content_base64'], $path, $maximum );
        }
        if ( is_wp_error( $result ) ) {
            if ( is_file( $path ) ) wp_delete_file( $path );
            return $result;
        }

        $bytes = is_file( $path ) ? (int) filesize( $path ) : 0;
        if ( $bytes <= 0 ) {
            wp_delete_file( $path );
            return new WP_Error( 'image_import_empty', 'The image source was empty.', [ 'status' => 400 ] );
        }
        if ( $bytes > $maximum ) {
            wp_delete_file( $path );
            return $this->too_large( $maximum, $bytes );
        }

        $filename = $claimed_filename ?: sanitize_file_name( (string) ( $result['filename'] ?? 'image-import' ) );
        if ( ! $declared_mime ) $declared_mime = sanitize_mime_type( (string) ( $result['content_type'] ?? '' ) );
        return [
            'path'               => $path,
            'cleanup'            => true,
            'source_type'        => $source_type,
            'filename'           => $filename ?: 'image-import',
            'declared_mime_type' => $declared_mime,
            'bytes'              => $bytes,
        ];
    }

    private function copy_attachment_source( $attachment_id, $target, $actor_user_id, $maximum, $destination ) {
        if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
            return new WP_Error( 'image_import_attachment_not_found', 'The source attachment does not exist.', [ 'status' => 404, 'path' => '/attachment_id' ] );
        }
        $object = class_exists( 'IARF_Media_Registry' )
            ? IARF_Media_Registry::get_object_by_attachment_id( $attachment_id )
            : null;
        // An app-media file is protected whether or not it has a registry object yet.
        $protected = is_array( $object ) || IARF_Media_Derivative_Service::is_network_attachment( $attachment_id );
        if ( $protected && self::DESTINATION_EDITORIAL === $destination ) {
            return new WP_Error(
                'image_import_privacy_boundary',
                'A protected Network attachment cannot be copied into the public editorial library.',
                [ 'status' => 409, 'path' => '/attachment_id' ]
            );
        }
        if ( is_array( $object ) ) {
            $refs = IARF_Media_Registry::get_references( (int) $object['id'] );
            if ( ! class_exists( 'IARF_Media_Access_Policy' )
                || ! IARF_Media_Access_Policy::can_view_object( $object, $refs, $actor_user_id )
            ) {
                return new WP_Error( 'rest_forbidden', 'You cannot read the protected source attachment.', [ 'status' => 403 ] );
            }
        } elseif ( $protected ) {
            if ( ! IARF_Media_Derivative_Service::viewer_can_access_attachment( $attachment_id, $actor_user_id ) ) {
                return new WP_Error( 'rest_forbidden', 'You cannot read the protected source attachment.', [ 'status' => 403 ] );
            }
        } elseif ( ! user_can( $actor_user_id, 'read_post', $attachment_id ) && ! user_can( $actor_user_id, 'upload_files' ) ) {
            return new WP_Error( 'rest_forbidden', 'You cannot read the source attachment.', [ 'status' => 403 ] );
        }

        $source_path = get_attached_file( $attachment_id );
        $materialized = null;
        if ( ! $source_path || ! is_file( $source_path ) ) {
            if ( ! is_array( $object ) || empty( $object['storage_driver'] ) || empty( $object['storage_key'] ) ) {
                return new WP_Error( 'image_import_attachment_source_missing', 'The source attachment file is unavailable.', [ 'status' => 404 ] );
            }
            $driver = IARF_Media_Storage_Manager::driver( $object['storage_driver'] );
            if ( is_wp_error( $driver ) ) return $driver;
            $materialized = $driver->materialize( $object['storage_key'] );
            if ( is_wp_error( $materialized ) ) return $materialized;
            $source_path = (string) ( $materialized['path'] ?? '' );
        }
        try {
            $copied = $this->bounded_copy( $source_path, $target, $maximum );
            if ( is_wp_error( $copied ) ) return $copied;
        } finally {
            if ( is_array( $materialized ) && ! empty( $materialized['cleanup'] ) && is_file( $source_path ) ) {
                wp_delete_file( $source_path );
            }
        }
        return [
            'filename'     => basename( (string) get_attached_file( $attachment_id ) ) ?: get_the_title( $attachment_id ),
            'content_type' => (string) get_post_mime_type( $attachment_id ),
        ];
    }

    private function copy_drive_source( $file_id, $target, $maximum ) {
        $file_id = sanitize_text_field( $file_id );
        if ( '' === $file_id || ! class_exists( 'Free_Library_Google_Drive_API' ) ) {
            return new WP_Error( 'image_import_gdrive_unavailable', 'The Google Drive integration is unavailable.', [ 'status' => 503, 'path' => '/gdrive_file_id' ] );
        }
        $drive = Free_Library_Google_Drive_API::instance();
        $details = $drive->get_file_details( $file_id, 'id,name,mimeType,size' );
        if ( is_wp_error( $details ) ) return $this->source_error( 'image_import_gdrive_metadata_failed', $details, '/gdrive_file_id' );
        $size = method_exists( $details, 'getSize' ) ? (int) $details->getSize() : 0;
        if ( $size <= 0 ) {
            return new WP_Error( 'image_import_gdrive_size_unknown', 'The Google Drive image has no verifiable byte size.', [ 'status' => 400, 'path' => '/gdrive_file_id' ] );
        }
        if ( $size > $maximum ) return $this->too_large( $maximum, $size );
        $body = $drive->download_file_content( $file_id );
        if ( is_wp_error( $body ) ) return $this->source_error( 'image_import_gdrive_download_failed', $body, '/gdrive_file_id' );
        if ( ! is_string( $body ) || strlen( $body ) > $maximum ) return $this->too_large( $maximum, is_string( $body ) ? strlen( $body ) : 0 );
        if ( strlen( $body ) !== file_put_contents( $target, $body, LOCK_EX ) ) {
            return new WP_Error( 'image_import_write_failed', 'Could not stage the Google Drive image.', [ 'status' => 503 ] );
        }
        return [
            'filename'     => method_exists( $details, 'getName' ) ? sanitize_file_name( (string) $details->getName() ) : '',
            'content_type' => method_exists( $details, 'getMimeType' ) ? sanitize_mime_type( (string) $details->getMimeType() ) : '',
        ];
    }

    private function copy_url_source( $url, $target, $maximum ) {
        $url = esc_url_raw( trim( $url ), [ 'https' ] );
        if ( ! $url || 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
            return new WP_Error( 'image_import_invalid_url', 'source_url must be an HTTPS URL.', [ 'status' => 400, 'path' => '/source_url' ] );
        }
        $safe_http = isset( $GLOBALS['iarf_safe_http_client'] )
            && $GLOBALS['iarf_safe_http_client'] instanceof IARF_Safe_HTTP_Client
                ? $GLOBALS['iarf_safe_http_client']
                : ( class_exists( 'IARF_Safe_HTTP_Client' ) ? new IARF_Safe_HTTP_Client() : null );
        if ( ! $safe_http ) {
            return new WP_Error( 'image_import_transport_unavailable', 'The safe image transport is unavailable.', [ 'status' => 503 ] );
        }

        $response = $safe_http->get_public_resource( $url, [
            'maximum_bytes'     => $maximum,
            'maximum_redirects' => 3,
            'timeout_ms'        => 20000,
            'content_types'     => [ 'image/*' ],
        ] );
        if ( is_wp_error( $response ) ) {
            return $this->source_error( 'image_import_url_download_failed', $response, '/source_url' );
        }
        $body = (string) ( $response['body'] ?? '' );
        if ( strlen( $body ) !== file_put_contents( $target, $body, LOCK_EX ) ) {
            return new WP_Error( 'image_import_write_failed', 'Could not stage the remote image.', [ 'status' => 503 ] );
        }
        return [
            'filename'     => sanitize_file_name( basename( (string) wp_parse_url( $response['url'], PHP_URL_PATH ) ) ),
            'content_type' => sanitize_mime_type( (string) $response['content_type'] ),
        ];
    }

    private function copy_base64_source( $encoded, $target, $maximum ) {
        $encoded = trim( $encoded );
        $declared = '';
        if ( preg_match( '#^data:([^;,]+);base64,#i', $encoded, $match ) ) {
            $declared = sanitize_mime_type( strtolower( $match[1] ) );
            $encoded = substr( $encoded, strlen( $match[0] ) );
        }
        $encoded = preg_replace( '/\s+/', '', $encoded );
        $maximum_encoded = 4 * (int) ceil( $maximum / 3 ) + 4;
        if ( '' === $encoded || strlen( $encoded ) > $maximum_encoded || ! preg_match( '/^[A-Za-z0-9+\/]*={0,2}$/', $encoded ) ) {
            return new WP_Error( 'image_import_invalid_base64', 'content_base64 is invalid or exceeds the decoded limit.', [ 'status' => 400, 'path' => '/content_base64' ] );
        }
        $bytes = base64_decode( $encoded, true );
        if ( false === $bytes ) {
            return new WP_Error( 'image_import_invalid_base64', 'content_base64 is not valid base64.', [ 'status' => 400, 'path' => '/content_base64' ] );
        }
        if ( strlen( $bytes ) > $maximum ) return $this->too_large( $maximum, strlen( $bytes ) );
        if ( strlen( $bytes ) !== file_put_contents( $target, $bytes, LOCK_EX ) ) {
            return new WP_Error( 'image_import_write_failed', 'Could not stage the base64 image.', [ 'status' => 503 ] );
        }
        return [ 'filename' => 'image-import', 'content_type' => $declared ];
    }

    private function bounded_copy( $source, $target, $maximum ) {
        if ( ! is_string( $source ) || ! is_file( $source ) || ! is_readable( $source ) ) {
            return new WP_Error( 'image_import_source_missing', 'The image source file is unavailable.', [ 'status' => 404 ] );
        }
        $known_size = (int) filesize( $source );
        if ( $known_size > $maximum ) return $this->too_large( $maximum, $known_size );
        $input = fopen( $source, 'rb' );
        $output = fopen( $target, 'wb' );
        if ( false === $input || false === $output ) {
            if ( is_resource( $input ) ) fclose( $input );
            if ( is_resource( $output ) ) fclose( $output );
            return new WP_Error( 'image_import_write_failed', 'Could not stage the image source.', [ 'status' => 503 ] );
        }
        $total = 0;
        while ( ! feof( $input ) ) {
            $chunk = fread( $input, min( 1024 * 1024, $maximum + 1 - $total ) );
            if ( false === $chunk ) break;
            $total += strlen( $chunk );
            if ( $total > $maximum || fwrite( $output, $chunk ) !== strlen( $chunk ) ) {
                fclose( $input );
                fclose( $output );
                return $total > $maximum
                    ? $this->too_large( $maximum, $total )
                    : new WP_Error( 'image_import_write_failed', 'Could not stage the complete image.', [ 'status' => 503 ] );
            }
        }
        fclose( $input );
        fclose( $output );
        return $total;
    }

    private function validate_image( $source, $params, $for_import, $check_expected_checksum = true ) {
        $path = (string) ( $source['path'] ?? '' );
        if ( '' === $path || ! is_file( $path ) ) {
            return new WP_Error( 'image_import_source_missing', 'The staged image is unavailable.', [ 'status' => 500 ] );
        }
        $bytes = (int) filesize( $path );
        if ( $bytes <= 0 || $bytes > $this->maximum_bytes() ) return $this->too_large( $this->maximum_bytes(), $bytes );

        $info = @getimagesize( $path );
        if ( ! is_array( $info ) || empty( $info['mime'] ) ) {
            return new WP_Error( 'image_import_invalid_content', 'The source is not a decodable raster image.', [ 'status' => 400, 'path' => '/source' ] );
        }
        $mime = strtolower( sanitize_mime_type( (string) $info['mime'] ) );
        if ( ! isset( self::$mime_extensions[ $mime ] ) ) {
            return new WP_Error( 'image_import_invalid_type', 'Supported image types are JPEG, PNG, GIF, WebP, and AVIF.', [ 'status' => 400, 'mime_type' => $mime ] );
        }
        $declared = strtolower( sanitize_mime_type( (string) ( $source['declared_mime_type'] ?? $params['mime_type'] ?? '' ) ) );
        if ( $declared && $declared !== $mime ) {
            return new WP_Error( 'image_import_mime_mismatch', 'The declared MIME type does not match the image bytes.', [
                'status' => 400,
                'path' => '/mime_type',
                'declared_mime_type' => $declared,
                'detected_mime_type' => $mime,
            ] );
        }

        $measured = IARF_Media_Picture_Limits::inspect( $path );
        if ( is_wp_error( $measured ) ) return $measured;
        $width = $measured['width'];
        $height = $measured['height'];
        $pixels = $width * $height;
        $frames = $measured['frames'];
        if ( $for_import && $frames > 1 && ! class_exists( 'Imagick' ) ) {
            return new WP_Error( 'image_import_animation_processor_unavailable', 'Animated images require the configured image sanitation processor.', [ 'status' => 503 ] );
        }

        $expected_checksum = $check_expected_checksum
            ? strtolower( trim( (string) ( $params['checksum_sha256'] ?? '' ) ) )
            : '';
        $checksum = hash_file( 'sha256', $path );
        if ( ! is_string( $checksum ) || ! preg_match( '/^[a-f0-9]{64}$/', $checksum ) ) {
            return new WP_Error(
                'image_import_checksum_failed',
                'The staged image could not be checksummed.',
                [ 'status' => 500 ]
            );
        }
        if ( $check_expected_checksum && $expected_checksum && ( ! preg_match( '/^[a-f0-9]{64}$/', $expected_checksum ) || ! hash_equals( $expected_checksum, $checksum ) ) ) {
            return new WP_Error( 'image_import_checksum_mismatch', 'checksum_sha256 does not match the acquired image.', [ 'status' => 409, 'path' => '/checksum_sha256' ] );
        }

        $base = sanitize_file_name( pathinfo( (string) ( $source['filename'] ?? 'image-import' ), PATHINFO_FILENAME ) );
        return [
            'path'               => $path,
            'cleanup'            => ! empty( $source['cleanup'] ),
            'source_type'        => sanitize_key( (string) ( $source['source_type'] ?? 'processed' ) ),
            'filename'           => ( $base ?: 'image-import' ) . '.' . self::$mime_extensions[ $mime ],
            'mime_type'          => $mime,
            'declared_mime_type' => $declared,
            'bytes'              => $bytes,
            'width'              => $width,
            'height'             => $height,
            'pixels'             => $pixels,
            'frames'             => max( 1, $frames ),
            'checksum_sha256'    => $checksum,
        ];
    }

    private function sanitize_image( $validated ) {
        $started = microtime( true );
        $target = $this->allocate_work_file( 'sanitized-' . $validated['filename'] );
        if ( is_wp_error( $target ) ) return $target;

        $saved = false;
        if ( class_exists( 'Imagick' ) ) {
            $previous_limits = IARF_Media_Picture_Limits::apply_imagick_limits();
            try {
                $image = new Imagick( $validated['path'] );
                if ( $image->getNumberImages() > 1 ) $image = $image->coalesceImages();
                foreach ( $image as $frame ) {
                    // Turn the photo upright before stripping the tag that says how. PHP's
                    // Imagick names this autoOrient(); autoOrientImage() is ImageMagick's C name.
                    if ( method_exists( $frame, 'autoOrient' ) ) {
                        $frame->autoOrient();
                    } elseif ( method_exists( $frame, 'autoOrientImage' ) ) {
                        $frame->autoOrientImage();
                    }
                    // Only the colour profile survives the strip: a wide-gamut photo keeps its colours, and the
                    // profile is restored as the same bytes, without a colour conversion.
                    $colour_profiles = array_intersect_key( $frame->getImageProfiles( '*', true ), [ 'icc' => true, 'icm' => true ] );
                    $frame->stripImage();
                    foreach ( $colour_profiles as $profile_name => $profile ) {
                        $frame->setImageProfile( $profile_name, $profile );
                    }
                    $frame->setImagePage( 0, 0, 0, 0 );
                }
                $saved = $image->getNumberImages() > 1
                    ? $image->writeImages( $target, true )
                    : $image->writeImage( $target );
                $image->clear();
                $image->destroy();
            } catch ( Throwable $error ) {
                $saved = false;
            } finally {
                IARF_Media_Picture_Limits::restore_imagick_limits( $previous_limits );
            }
        }
        if ( ! $saved ) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            $editor = wp_get_image_editor( $validated['path'] );
            if ( is_wp_error( $editor ) ) {
                wp_delete_file( $target );
                return new WP_Error( 'image_import_sanitizer_unavailable', 'The image sanitation processor could not open this image.', [ 'status' => 415 ] );
            }
            // WordPress's own EXIF rotation, as for any upload (5.3+), before the re-encode drops the tag.
            if ( method_exists( $editor, 'maybe_exif_rotate' ) ) $editor->maybe_exif_rotate();
            $result = $editor->save( $target, $validated['mime_type'] );
            $saved = ! is_wp_error( $result ) && is_file( $target );
        }
        /**
         * Sets how many seconds sanitising one imported image may take before the import is refused.
         * Values below one are raised to one.
         */
        $maximum_seconds = max( 1, (int) apply_filters( 'iarf_image_import_process_seconds', self::DEFAULT_PROCESS_SECONDS ) );
        if ( ! $saved || ! is_file( $target ) || ( microtime( true ) - $started ) > $maximum_seconds ) {
            if ( is_file( $target ) ) wp_delete_file( $target );
            return new WP_Error( 'image_import_sanitize_failed', 'The image could not be safely sanitized within the processing limit.', [ 'status' => 422 ] );
        }
        @chmod( $target, 0600 );
        return [
            'path'               => $target,
            'cleanup'            => true,
            'filename'           => $validated['filename'],
            'declared_mime_type' => $validated['mime_type'],
        ];
    }

    private function create_protected_attachment( $validated, $params, $policy ) {
        if ( ! class_exists( 'IARF_Protected_Media_Ingest_Service' ) ) {
            return new WP_Error( 'protected_media_unavailable', 'Protected media ingestion is unavailable.', [ 'status' => 503 ] );
        }
        $meta = $this->normalize_editorial_metadata( $params );
        $created = IARF_Protected_Media_Ingest_Service::ingest_file( $validated['path'], [
            'filename'         => $validated['filename'],
            'mime_type'        => $validated['mime_type'],
            'title'            => $meta['title'],
            'caption'          => $meta['caption'],
            'description'      => $meta['description'],
            'alt_text'         => $meta['alt_text'],
            'owner_user_id'    => $policy['owner_user_id'],
            'kind'             => 'image',
            'usage'            => $policy['usage'],
            'visibility'       => $policy['visibility'],
            'group_id'         => $policy['group_id'],
            'reference_type'   => $policy['reference_type'],
            'reference_id'     => $policy['reference_id'],
            'role'             => $policy['role'],
            'width'            => $validated['width'],
            'height'           => $validated['height'],
            'checksum_sha256'  => $validated['checksum_sha256'],
            'metadata'         => array_replace( $meta, [
                'frames'        => $validated['frames'],
                'pixels'        => $validated['pixels'],
                'import_source' => $validated['source_type'],
            ] ),
        ] );
        return is_wp_error( $created ) ? $created : (int) $created['attachment_id'];
    }

    private function create_editorial_attachment( $validated, $params, $policy ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $meta = $this->normalize_editorial_metadata( $params );
        $attachment_id = media_handle_sideload( [
            'name'     => $validated['filename'],
            'type'     => $validated['mime_type'],
            'tmp_name' => $validated['path'],
            'error'    => 0,
            'size'     => $validated['bytes'],
        ], (int) $policy['parent_post_id'], $meta['title'], [
            'post_author'  => (int) $policy['owner_user_id'],
            'post_excerpt' => $meta['caption'],
            'post_content' => $meta['description'],
        ] );
        if ( is_wp_error( $attachment_id ) ) return $attachment_id;
        delete_post_meta( $attachment_id, '_iarf_app_media' );
        update_post_meta( $attachment_id, '_wp_attachment_image_alt', $meta['alt_text'] );
        $this->save_rights_metadata( $attachment_id, $meta, $validated );
        return (int) $attachment_id;
    }

    private function save_rights_metadata( $attachment_id, $meta, $validated ) {
        foreach ( [
            '_iarf_media_creator'       => 'creator',
            '_iarf_media_source_label'  => 'source_label',
            '_iarf_media_source_url'    => 'source_url_attribution',
            '_iarf_media_licence'       => 'licence',
            '_iarf_media_rights_note'   => 'rights_note',
        ] as $meta_key => $field ) {
            if ( '' === (string) $meta[ $field ] ) {
                delete_post_meta( $attachment_id, $meta_key );
            } else {
                update_post_meta( $attachment_id, $meta_key, $meta[ $field ] );
            }
        }
        update_post_meta( $attachment_id, '_iarf_media_checksum_sha256', $validated['checksum_sha256'] );
        update_post_meta( $attachment_id, '_iarf_media_import_source', $validated['source_type'] );
    }

    private function attachment_response( $attachment_id, $destination, $source_type, $policy, $replay, $source_checksum = '', $processed_checksum = '' ) {
        $post = get_post( $attachment_id );
        if ( ! $post || 'attachment' !== $post->post_type ) {
            return new WP_Error( 'image_import_attachment_missing', 'The imported image attachment could not be read.', [ 'status' => 500 ] );
        }
        $metadata = (array) wp_get_attachment_metadata( $attachment_id );
        $protected = self::DESTINATION_PROTECTED === $destination;
        $url = $protected && class_exists( 'IARF_Media_Derivative_Service' )
            ? IARF_Media_Derivative_Service::get_file_url( $attachment_id )
            : (string) wp_get_attachment_url( $attachment_id );
        $object = $protected && class_exists( 'IARF_Media_Registry' )
            ? IARF_Media_Registry::get_object_by_attachment_id( $attachment_id )
            : null;
        $sizes = [];
        if ( ! $protected ) {
            foreach ( (array) ( $metadata['sizes'] ?? [] ) as $name => $size ) {
                $image = wp_get_attachment_image_src( $attachment_id, $name );
                if ( ! empty( $image[0] ) ) {
                    $sizes[ sanitize_key( $name ) ] = [
                        'url' => esc_url_raw( $image[0] ),
                        'width' => (int) $image[1],
                        'height' => (int) $image[2],
                    ];
                }
                if ( count( $sizes ) >= 12 ) break;
            }
        }
        $stored_checksum = (string) ( $object['checksum_sha256'] ?? get_post_meta( $attachment_id, '_iarf_media_checksum_sha256', true ) );
        if ( $processed_checksum && $stored_checksum && ! hash_equals( $processed_checksum, $stored_checksum ) ) {
            return new WP_Error( 'image_import_checksum_storage_mismatch', 'The stored image checksum does not match the sanitized image.', [ 'status' => 500 ] );
        }
        if ( '' === $processed_checksum ) $processed_checksum = $stored_checksum;
        if ( '' === $source_checksum ) {
            $source_checksum = (string) get_post_meta( $attachment_id, '_iarf_media_source_checksum_sha256', true );
        }
        $source_checksum_available = (bool) preg_match( '/^[a-f0-9]{64}$/', $source_checksum );
        return [
            'success'            => true,
            'preview'            => false,
            'idempotency_replay' => (bool) $replay,
            'destination'        => $destination,
            'visibility'         => $policy['visibility'],
            'attachment_id'      => (int) $attachment_id,
            'media_object_id'    => is_array( $object ) ? (int) ( $object['id'] ?? 0 ) : 0,
            'url'                => esc_url_raw( $url ),
            'mime_type'          => (string) get_post_mime_type( $attachment_id ),
            'filename'           => sanitize_file_name( (string) ( $object['original_name'] ?? basename( (string) get_attached_file( $attachment_id ) ) ) ),
            'bytes'              => is_array( $object ) ? (int) ( $object['bytes'] ?? 0 ) : (int) ( $metadata['filesize'] ?? 0 ),
            'width'              => (int) ( $metadata['width'] ?? ( $object['metadata']['width'] ?? 0 ) ),
            'height'             => (int) ( $metadata['height'] ?? ( $object['metadata']['height'] ?? 0 ) ),
            'title'              => (string) $post->post_title,
            'alt_text'           => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
            'caption'            => (string) $post->post_excerpt,
            'description'        => (string) $post->post_content,
            'creator'            => (string) get_post_meta( $attachment_id, '_iarf_media_creator', true ),
            'source_label'       => (string) get_post_meta( $attachment_id, '_iarf_media_source_label', true ),
            'source_url_attribution' => (string) get_post_meta( $attachment_id, '_iarf_media_source_url', true ),
            'licence'            => (string) get_post_meta( $attachment_id, '_iarf_media_licence', true ),
            'rights_note'        => (string) get_post_meta( $attachment_id, '_iarf_media_rights_note', true ),
            'checksum_sha256'    => $stored_checksum,
            'source_checksum_sha256' => $source_checksum_available ? $source_checksum : null,
            'source_checksum_available' => $source_checksum_available,
            'processed_checksum_sha256' => $processed_checksum ?: null,
            'source_type'        => sanitize_key( $source_type ),
            'reference'          => $protected ? [
                'type' => $policy['reference_type'],
                'id' => (int) $policy['reference_id'],
                'role' => $policy['role'],
                'group_id' => (int) $policy['group_id'],
            ] : [
                'type' => 'wordpress_post',
                'id' => (int) $policy['parent_post_id'],
            ],
            'sizes'              => $sizes,
            'derivative_state'   => $protected
                ? sanitize_key( (string) get_post_meta( $attachment_id, '_iarf_network_media_derivative_status', true ) )
                : 'wordpress_generated',
        ];
    }

    private function normalize_editorial_metadata( $params ) {
        $decorative = ! empty( $params['decorative'] );
        $alt = $decorative ? '' : sanitize_text_field( (string) ( $params['alt_text'] ?? '' ) );
        return [
            'title'                  => sanitize_text_field( (string) ( $params['title'] ?? '' ) ),
            'alt_text'               => $alt,
            'decorative'             => $decorative,
            'caption'                => sanitize_textarea_field( (string) ( $params['caption'] ?? '' ) ),
            'description'            => wp_kses_post( (string) ( $params['description'] ?? '' ) ),
            'creator'                => sanitize_text_field( (string) ( $params['creator'] ?? '' ) ),
            'source_label'           => sanitize_text_field( (string) ( $params['source_label'] ?? '' ) ),
            'source_url_attribution' => esc_url_raw( (string) ( $params['source_url_attribution'] ?? '' ), [ 'http', 'https' ] ),
            'licence'                => sanitize_text_field( (string) ( $params['licence'] ?? '' ) ),
            'rights_note'            => sanitize_textarea_field( (string) ( $params['rights_note'] ?? '' ) ),
        ];
    }

    private function validation_warnings( $validated, $params ) {
        $warnings = [];
        if ( empty( $params['decorative'] ) && '' === trim( (string) ( $params['alt_text'] ?? '' ) ) ) {
            $warnings[] = [
                'code' => 'alt_text_missing',
                'message' => 'Provide meaningful alt_text or set decorative to true before import.',
            ];
        }
        if ( (int) $validated['frames'] > 1 ) {
            $warnings[] = [
                'code' => 'animated_image',
                'message' => 'The source is animated and will be sanitized frame by frame.',
            ];
        }
        return $warnings;
    }

    private function bounded_image_metadata( $validated ) {
        return [
            'filename'        => $validated['filename'],
            'mime_type'       => $validated['mime_type'],
            'bytes'           => (int) $validated['bytes'],
            'width'           => (int) $validated['width'],
            'height'          => (int) $validated['height'],
            'pixels'          => (int) $validated['pixels'],
            'frames'          => (int) $validated['frames'],
            'checksum_sha256' => $validated['checksum_sha256'],
        ];
    }

    private function public_policy_summary( $policy ) {
        return [
            'visibility'     => $policy['visibility'],
            'usage'          => $policy['usage'],
            'owner_user_id'  => (int) $policy['owner_user_id'],
            'reference_type' => $policy['reference_type'],
            'reference_id'   => (int) $policy['reference_id'],
            'group_id'       => (int) $policy['group_id'],
            'parent_post_id' => (int) $policy['parent_post_id'],
        ];
    }

    private function prepare_idempotency( $destination, $params, $policy, $actor_user_id, $retry_expired = true ) {
        $key = trim( (string) ( $params['idempotency_key'] ?? '' ) );
        if ( '' === $key ) return [ 'replay' => false, 'claimed' => false, 'option_key' => '', 'fingerprint' => '' ];
        if ( strlen( $key ) > 128 || ! preg_match( '/^[A-Za-z0-9._:-]+$/', $key ) ) {
            return new WP_Error( 'image_import_idempotency_invalid', 'idempotency_key has an invalid format.', [ 'status' => 400, 'path' => '/idempotency_key' ] );
        }
        $scope = [
            'destination' => $destination,
            'actor' => (int) $actor_user_id,
            'owner' => (int) $policy['owner_user_id'],
            'visibility' => $policy['visibility'],
            'usage' => $policy['usage'],
            'reference_type' => $policy['reference_type'],
            'reference_id' => (int) $policy['reference_id'],
            'group_id' => (int) $policy['group_id'],
            'role' => (string) $policy['role'],
            'parent_post_id' => (int) $policy['parent_post_id'],
            'key' => $key,
        ];
        $input = $params;
        unset( $input['idempotency_key'] );
        if ( array_key_exists( 'content_base64', $input ) ) {
            $input['content_base64'] = [
                'sha256' => hash( 'sha256', (string) $input['content_base64'] ),
                'bytes_encoded' => strlen( (string) $input['content_base64'] ),
            ];
        }
        $input = $this->stable_sort( $input );
        $option_key = self::IDEMPOTENCY_OPTION_PREFIX . hash( 'sha256', wp_json_encode( $scope ) );
        $fingerprint = hash( 'sha256', wp_json_encode( [ $scope, $input ] ) );
        $claim_token = wp_generate_uuid4();
        $claim = [
            'fingerprint' => $fingerprint,
            'claim_token' => $claim_token,
            'state' => 'processing',
            'created_at' => time(),
            'expires_at' => time() + self::IDEMPOTENCY_TTL,
        ];
        if ( add_option( $option_key, $claim, '', false ) ) {
            return [
                'replay' => false,
                'claimed' => true,
                'option_key' => $option_key,
                'fingerprint' => $fingerprint,
                'claim_token' => $claim_token,
            ];
        }

        $existing = get_option( $option_key, null );
        if ( is_array( $existing ) ) {
            if ( empty( $existing['fingerprint'] ) || ! hash_equals( $existing['fingerprint'], $fingerprint ) ) {
                return new WP_Error( 'image_import_idempotency_conflict', 'The idempotency key was already used for different input.', [ 'status' => 409 ] );
            }
            if ( (int) ( $existing['expires_at'] ?? 0 ) < time() && $retry_expired ) {
                delete_option( $option_key );
                return $this->prepare_idempotency( $destination, $params, $policy, $actor_user_id, false );
            }
            if ( 'complete' === ( $existing['state'] ?? '' )
                && (int) ( $existing['attachment_id'] ?? 0 ) > 0
                && 'attachment' === get_post_type( (int) $existing['attachment_id'] )
            ) {
                return [
                    'replay' => true,
                    'claimed' => false,
                    'option_key' => $option_key,
                    'fingerprint' => $fingerprint,
                    'attachment_id' => (int) $existing['attachment_id'],
                    'source_type' => sanitize_key( (string) ( $existing['source_type'] ?? 'unknown' ) ),
                    'source_checksum_sha256' => (string) ( $existing['source_checksum_sha256'] ?? '' ),
                    'source_checksum_available' => ! empty( $existing['source_checksum_available'] ),
                    'processed_checksum_sha256' => (string) ( $existing['processed_checksum_sha256'] ?? '' ),
                ];
            }
            return new WP_Error(
                'image_import_idempotency_in_progress',
                'An import with this idempotency key is already in progress.',
                [ 'status' => 409, 'retry_after' => 5 ]
            );
        }
        return new WP_Error(
            'image_import_idempotency_unavailable',
            'The idempotency key could not be claimed.',
            [ 'status' => 503 ]
        );
    }

    private function complete_idempotency( $idempotency, $attachment_id, $source_type, $source_checksum, $processed_checksum ) {
        if ( empty( $idempotency['claimed'] ) || empty( $idempotency['option_key'] ) ) return true;
        $current = get_option( $idempotency['option_key'], null );
        if ( ! is_array( $current )
            || 'processing' !== ( $current['state'] ?? '' )
            || empty( $current['claim_token'] )
            || ! hash_equals( (string) ( $idempotency['claim_token'] ?? '' ), (string) $current['claim_token'] )
        ) {
            return new WP_Error(
                'image_import_idempotency_claim_lost',
                'The image was not committed because its idempotency claim expired.',
                [ 'status' => 409 ]
            );
        }
        $record = [
            'fingerprint' => (string) $idempotency['fingerprint'],
            'state' => 'complete',
            'attachment_id' => (int) $attachment_id,
            'source_type' => sanitize_key( (string) $source_type ),
            'source_checksum_sha256' => (string) $source_checksum,
            'source_checksum_available' => true,
            'processed_checksum_sha256' => (string) $processed_checksum,
            'created_at' => time(),
            'expires_at' => time() + self::IDEMPOTENCY_TTL,
        ];
        update_option( $idempotency['option_key'], $record, false );
        $stored = get_option( $idempotency['option_key'], null );
        if ( ! is_array( $stored )
            || 'complete' !== ( $stored['state'] ?? '' )
            || (int) ( $stored['attachment_id'] ?? 0 ) !== (int) $attachment_id
            || ! hash_equals( (string) $idempotency['fingerprint'], (string) ( $stored['fingerprint'] ?? '' ) )
            || ! hash_equals( (string) $source_checksum, (string) ( $stored['source_checksum_sha256'] ?? '' ) )
            || empty( $stored['source_checksum_available'] )
            || ! hash_equals( (string) $processed_checksum, (string) ( $stored['processed_checksum_sha256'] ?? '' ) )
        ) {
            return new WP_Error(
                'image_import_idempotency_store_failed',
                'The image was not committed because its idempotency result could not be stored.',
                [ 'status' => 503 ]
            );
        }
        return true;
    }

    private function release_idempotency( $idempotency ) {
        if ( empty( $idempotency['option_key'] ) ) return;
        $stored = get_option( $idempotency['option_key'], null );
        if ( ! is_array( $stored )
            || 'processing' !== ( $stored['state'] ?? '' )
            || empty( $stored['fingerprint'] )
            || ! hash_equals( (string) ( $idempotency['fingerprint'] ?? '' ), (string) $stored['fingerprint'] )
            || empty( $stored['claim_token'] )
            || ! hash_equals( (string) ( $idempotency['claim_token'] ?? '' ), (string) $stored['claim_token'] )
        ) {
            return;
        }
        delete_option( $idempotency['option_key'] );
    }

    private function compensate_attachment( $attachment_id, $destination ) {
        if ( $attachment_id <= 0 ) return true;
        if ( self::DESTINATION_PROTECTED === $destination
            && class_exists( 'IARF_Protected_Media_Ingest_Service' )
            && method_exists( 'IARF_Protected_Media_Ingest_Service', 'compensate_attachment' )
        ) {
            return IARF_Protected_Media_Ingest_Service::compensate_attachment( $attachment_id );
        }
        return false !== wp_delete_attachment( $attachment_id, true )
            ? true
            : new WP_Error( 'image_import_compensation_failed', 'The incomplete image attachment could not be removed.', [ 'status' => 500 ] );
    }

    private function stable_sort( $value ) {
        if ( ! is_array( $value ) ) return $value;
        $is_list = [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
        if ( ! $is_list ) ksort( $value, SORT_STRING );
        foreach ( $value as $key => $item ) $value[ $key ] = $this->stable_sort( $item );
        return $value;
    }

    private function allocate_work_file( $filename ) {
        if ( ! class_exists( 'IARF_Media_Storage_Manager' ) ) {
            return new WP_Error( 'image_import_storage_unavailable', 'Private image-import staging is unavailable.', [ 'status' => 503 ] );
        }
        $dir = IARF_Media_Storage_Manager::prepare_work_dir( 'imports' );
        if ( is_wp_error( $dir ) ) return $dir;
        @file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" );
        @file_put_contents( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" );
        try {
            $random = bin2hex( random_bytes( 16 ) );
        } catch ( Throwable $error ) {
            $random = wp_generate_password( 32, false, false );
        }
        $extension = sanitize_key( pathinfo( sanitize_file_name( $filename ), PATHINFO_EXTENSION ) );
        $path = trailingslashit( $dir ) . 'image-' . $random . ( $extension ? '.' . $extension : '' );
        $handle = fopen( $path, 'xb' );
        if ( false === $handle ) {
            return new WP_Error( 'image_import_stage_failed', 'Could not allocate private image-import staging.', [ 'status' => 503 ] );
        }
        fclose( $handle );
        @chmod( $path, 0600 );
        return $path;
    }

    private function cleanup_source( $source ) {
        if ( is_array( $source ) && ! empty( $source['cleanup'] ) && ! empty( $source['path'] ) && is_file( $source['path'] ) ) {
            wp_delete_file( $source['path'] );
        }
    }

    private function maximum_bytes() {
        return max( 1024, min( 32 * 1024 * 1024, (int) apply_filters( 'iarf_image_import_max_bytes', self::DEFAULT_MAX_BYTES ) ) );
    }

    private function source_error( $code, $error, $path ) {
        return new WP_Error( $code, is_wp_error( $error ) ? $error->get_error_message() : 'The image source could not be read.', [
            'status' => 502,
            'path' => $path,
            'source_code' => is_wp_error( $error ) ? $error->get_error_code() : '',
        ] );
    }

    private function too_large( $maximum, $actual ) {
        return new WP_Error( 'image_import_too_large', 'The image exceeds the configured decoded-byte limit.', [
            'status' => 413,
            'maximum_bytes' => (int) $maximum,
            'actual_bytes' => max( 0, (int) $actual ),
        ] );
    }
}
