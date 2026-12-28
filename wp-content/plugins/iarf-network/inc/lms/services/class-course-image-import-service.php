<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-cover-mutation-service.php';
require_once __DIR__ . '/class-session-header-layout-schema.php';

/**
 * Course adapter over the shared Network image-import service.
 */
final class IARF_LMS_Course_Image_Import_Service {
    public function import( $course_id, $params, $actor_user_id ) {
        $course_id = (int) $course_id;
        $params = is_array( $params ) ? $params : [];
        $actor_user_id = (int) $actor_user_id;
        $course_service = new IARF_Course_Service();
        $course = $course_service->get_course_record( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );

        $sources = array_values( array_filter( [
            ! empty( $params['attachment_id'] ) ? 'attachment' : '',
            ! empty( $params['gdrive_file_id'] ) ? 'gdrive' : '',
            ! empty( $params['source_url'] ) ? 'url' : '',
            ! empty( $params['content_base64'] ) ? 'base64' : '',
        ] ) );
        if ( 1 !== count( $sources ) ) {
            return new WP_Error(
                'course_image_source_required',
                'Provide exactly one of attachment_id, gdrive_file_id, source_url, or content_base64.',
                [ 'status' => 400, 'path' => '/source' ]
            );
        }

        $explicit_target = array_key_exists( 'assignment_target', $params );
        $target = $explicit_target ? $params['assignment_target'] : ( ( ! array_key_exists( 'attach_to_course', $params ) || (bool) $params['attach_to_course'] ) ? 'course_cover' : 'none' );
        if ( ! in_array( $target, [ 'course_cover', 'catalogue_image', 'session_cover', 'none' ], true ) ) {
            return new WP_Error( 'invalid_assignment_target', 'Invalid assignment_target.', [ 'status' => 400, 'path' => '/assignment_target' ] );
        }
        if ( $explicit_target && array_key_exists( 'attach_to_course', $params ) ) {
            if ( ! is_bool( $params['attach_to_course'] ) || (bool) $params['attach_to_course'] !== ( 'course_cover' === $target ) ) {
                return new WP_Error( 'conflicting_assignment_target', 'attach_to_course conflicts with assignment_target.', [ 'status' => 400 ] );
            }
        }
        if ( array_key_exists( 'image_fit', $params ) ) {
            if ( ! $explicit_target || 'session_cover' !== $target ) {
                return new WP_Error( 'image_fit_requires_session_cover', 'image_fit requires an explicit assignment_target of session_cover.', [ 'status' => 400, 'path' => '/image_fit' ] );
            }
            if ( null !== $params['image_fit'] && ( ! is_string( $params['image_fit'] ) || ! in_array( $params['image_fit'], [ 'contain', 'cover' ], true ) ) ) {
                return new WP_Error( 'invalid_session_image_fit', 'image_fit must be contain, cover, or null.', [ 'status' => 400, 'path' => '/image_fit' ] );
            }
        }
        if ( array_key_exists( 'header_layout', $params ) ) {
            if ( ! $explicit_target || 'session_cover' !== $target ) {
                return new WP_Error( 'header_layout_requires_session_cover', 'header_layout requires an explicit assignment_target of session_cover.', [ 'status' => 400, 'path' => '/header_layout' ] );
            }
            if ( null !== $params['header_layout'] && ( ! is_string( $params['header_layout'] ) || ! in_array( $params['header_layout'], [ 'immersive', 'split' ], true ) ) ) {
                return new WP_Error( 'invalid_session_header_layout', 'header_layout must be immersive, split, or null.', [ 'status' => 400, 'path' => '/header_layout' ] );
            }
        }
        $attach_to_course = 'course_cover' === $target;
        $syllabus_id = array_key_exists( 'syllabus_id', $params ) ? $params['syllabus_id'] : null;
        if ( 'none' === $target && null !== $syllabus_id ) return new WP_Error( 'unexpected_syllabus_id', 'syllabus_id requires session_cover.', [ 'status' => 400 ] );
        $mutation = new IARF_LMS_Cover_Mutation_Service( $course_service );
        if ( 'none' !== $target ) {
            $preflight = $mutation->preflight( $course_id, $target, $syllabus_id, $params['expected_revision'] ?? null );
            if ( is_wp_error( $preflight ) ) return $preflight;
        } else {
            $migration_error = IARF_LMS_Cover_Mutation_Service::migration_pending_error();
            if ( is_wp_error( $migration_error ) ) return $migration_error;
        }
        // A null header_layout is the column default and stays a no-op while
        // the column is missing; only a non-null override is refused here,
        // before any image asset is acquired.
        if ( array_key_exists( 'header_layout', $params ) && null !== $params['header_layout'] && ! IARF_LMS_Session_Header_Layout_Schema::column_ready() ) {
            return new WP_Error( 'session_header_layout_schema_unavailable', 'Session header layouts are unavailable until the syllabus column exists. Run `wp iarf-lms session-layout-schema apply --yes` first.', [ 'status' => 503, 'field' => 'header_layout' ] );
        }

        $source = $sources[0];
        $attachment_id = 0;
        $created = false;
        $shared = null;
        if ( 'attachment' === $source ) {
            $attachment_id = (int) $params['attachment_id'];
            $valid = $this->validate_existing_attachment( $attachment_id, $actor_user_id );
            if ( is_wp_error( $valid ) ) return $valid;
        } else {
            if ( ! class_exists( 'IARF_Image_Import_Service' ) ) {
                return new WP_Error( 'course_image_import_unavailable', 'The shared image importer is unavailable.', [ 'status' => 503 ] );
            }
            $import_params = array_replace( $params, [
                'usage'         => 'course_image',
                'course_id'     => $course_id,
                'visibility'    => 'user_private',
                'owner_user_id' => $actor_user_id,
            ] );
            if ( empty( $import_params['idempotency_key'] ) ) {
                $import_params['idempotency_key'] = $this->derived_idempotency_key( $course_id, $actor_user_id, $source, $params );
            }
            $importer = new IARF_Image_Import_Service();
            $shared = $importer->import(
                IARF_Image_Import_Service::DESTINATION_PROTECTED,
                $import_params,
                $actor_user_id
            );
            if ( is_wp_error( $shared ) ) return $shared;
            $attachment_id = (int) ( $shared['attachment_id'] ?? 0 );
            $created = empty( $shared['idempotency_replay'] );
            if ( $attachment_id <= 0 ) {
                return new WP_Error( 'course_image_attachment_failed', 'The shared importer did not return an attachment.', [ 'status' => 500 ] );
            }
        }

        $assignment = null;
        if ( 'none' !== $target ) {
            $assignment = [ 'target' => $target, 'expected_revision' => $params['expected_revision'], 'attachment_id' => $attachment_id ];
            if ( 'session_cover' === $target ) $assignment['syllabus_id'] = $syllabus_id;
            if ( array_key_exists( 'image_position', $params ) ) $assignment['image_position'] = $params['image_position'];
            if ( array_key_exists( 'image_fit', $params ) ) $assignment['image_fit'] = $params['image_fit'];
            if ( array_key_exists( 'header_layout', $params ) ) $assignment['header_layout'] = $params['header_layout'];
            $assigned = $mutation->update( $course_id, $assignment, $actor_user_id );
            if ( is_wp_error( $assigned ) ) {
                $error_data = $assigned->get_error_data();
                $definite_failure = is_array( $error_data ) && isset( $error_data['status'] ) && ( empty( $error_data['reconciliation_required'] )
                    && empty( $error_data['assignment_committed'] ) && empty( $error_data['rollback_failed'] ) );
                if ( $created && $definite_failure
                    && class_exists( 'IARF_Protected_Media_Ingest_Service' )
                    && method_exists( 'IARF_Protected_Media_Ingest_Service', 'compensate_attachment' )
                ) {
                    $compensated = IARF_Protected_Media_Ingest_Service::compensate_attachment( $attachment_id );
                    if ( is_wp_error( $compensated ) || true !== $compensated ) {
                        return new WP_Error(
                            'course_image_assignment_rollback_failed',
                            'The course image assignment failed and its incomplete protected media could not be fully removed.',
                            [
                                'status'      => 500,
                                'source_code' => $assigned->get_error_code(),
                                'retryable' => false,
                                'reconciliation_required' => true,
                                'assignment_committed' => false,
                                'attachment_id' => $attachment_id,
                                'rollback_code' => is_wp_error( $compensated )
                                    ? $compensated->get_error_code()
                                    : 'protected_media_compensation_failed',
                            ]
                        );
                    }
                }
                return $assigned;
            }
        }

        if ( ! is_array( $shared ) ) {
            $shared = $this->existing_attachment_response( $attachment_id, $source );
            if ( is_wp_error( $shared ) ) return $shared;
        }
        $fresh_course = $course_service->get_course_record( $course_id );
        $delivery = class_exists( 'IARF_LMS_Course_Image_Media_Service' )
            ? IARF_LMS_Course_Image_Media_Service::delivery_fields( $attachment_id )
            : null;
        $response = [
            'success'            => true,
            'created'            => $created,
            'idempotency_replay' => ! empty( $shared['idempotency_replay'] ),
            'attached_to_course' => $attach_to_course,
            'assignment_target'  => $target,
            'attachment'         => $this->compatibility_attachment_shape( $shared, $source ),
            'course'             => [
                'id'                  => $course_id,
                'image_attachment_id' => $attach_to_course ? $attachment_id : (int) ( $fresh_course->image_attachment_id ?? 0 ),
                'image_url'           => $attach_to_course && is_array( $delivery )
                    ? (string) ( $delivery['url'] ?? '' )
                    : (string) ( $fresh_course->image_url ?? '' ),
                'content_revision'    => is_array( $assigned ?? null )
                    ? (int) $assigned['content_revision']
                    : (int) ( $fresh_course->content_revision ?? $course->content_revision ),
            ],
        ];
        if ( is_array( $assignment ) && is_array( $assigned ) ) $response['assignment'] = $assigned;
        $response['source_checksum_sha256'] = $shared['source_checksum_sha256'] ?? null;
        $response['source_checksum_available'] = ! empty( $shared['source_checksum_available'] );
        $response['processed_checksum_sha256'] = $shared['processed_checksum_sha256'] ?? null;
        return $response;
    }

    /**
     * The one rule for an attachment becoming a course image: a cover, a catalogue
     * card, an author picture or a session cover. A registered object is usable by
     * its owner, when it is public already, and by someone who may edit it. A
     * Network file that is not registered yet is usable by its author and an
     * editor. A media-library file in the public uploads folder is public already.
     * A system context (actor 0) may therefore use only public images.
     */
    public static function may_use_as_course_image( $attachment_id, $actor_user_id ) {
        $attachment_id = absint( $attachment_id );
        $actor_user_id = (int) $actor_user_id;
        if ( $attachment_id < 1 || 'attachment' !== get_post_type( $attachment_id ) ) return false;

        $object = class_exists( 'IARF_Media_Registry' )
            ? IARF_Media_Registry::get_object_by_attachment_id( $attachment_id )
            : null;
        if ( is_array( $object ) ) {
            if ( $actor_user_id > 0 && (int) ( $object['owner_user_id'] ?? 0 ) === $actor_user_id ) return true;
            if ( IARF_Media_Access_Policy::is_public( $object, IARF_Media_Registry::get_references( (int) $object['id'] ) ) ) return true;
            return $actor_user_id > 0 && user_can( $actor_user_id, 'edit_post', $attachment_id );
        }

        // Not registered: a file in the protected Network store belongs to its author
        // and an editor, while an ordinary media-library file is public already.
        $protected = ! class_exists( 'IARF_LMS_Course_Image_Media_Service' )
            || IARF_LMS_Course_Image_Media_Service::is_network_attachment( $attachment_id );
        if ( ! $protected ) return true;
        return $actor_user_id > 0 && (
            (int) get_post_field( 'post_author', $attachment_id ) === $actor_user_id
            || user_can( $actor_user_id, 'edit_post', $attachment_id )
        );
    }

    public function validate_existing_attachment( $attachment_id, $actor_user_id ) {
        // A refused id gets the same answer as an id that does not exist, so a
        // refusal never shows that another member's file is there.
        if ( ! self::may_use_as_course_image( $attachment_id, $actor_user_id ) ) {
            return self::not_found_error();
        }
        $mime_type = strtolower( (string) get_post_mime_type( (int) $attachment_id ) );
        if ( 0 !== strpos( $mime_type, 'image/' ) || 'image/svg+xml' === $mime_type ) {
            return new WP_Error( 'course_image_invalid_type', 'The attachment must be a supported raster image.', [ 'status' => 400, 'path' => '/attachment_id', 'mime_type' => $mime_type ] );
        }
        if ( class_exists( 'IARF_LMS_Course_Image_Media_Service' )
            && ! is_array( IARF_LMS_Course_Image_Media_Service::delivery_fields( $attachment_id ) ) ) {
            return new WP_Error( 'course_image_unavailable', 'The image cannot be delivered to the current editor.', [ 'status' => 403 ] );
        }
        return true;
    }

    /**
     * Admission for the image identities a course write changes. A surface is
     * checked only when its resolved attachment changes, so an image that was set
     * before this rule still saves when the course is saved again unchanged. A new
     * course passes an empty $current.
     *
     * @return true|WP_Error
     */
    public static function admit_course_image_changes( $current, $next, $actor_user_id ) {
        $current = (object) $current;
        $next = (object) $next;
        $surfaces = [
            [ 'attachment' => 'image_attachment_id', 'url' => 'image_url' ],
            [ 'attachment' => 'catalogue_image_attachment_id', 'url' => 'catalogue_image_url' ],
            [ 'attachment' => 'instructor_image_attachment_id', 'url' => null ],
        ];
        foreach ( $surfaces as $surface ) {
            $before = self::surface_attachment_id( $current, $surface );
            $after = self::surface_attachment_id( $next, $surface );
            if ( $after < 1 || $after === $before ) continue;
            // The cover and catalogue paths also check that the image can be delivered, before the write.
            if ( ! self::may_use_as_course_image( $after, $actor_user_id ) ) return self::not_found_error();
        }
        return true;
    }

    /**
     * Admission for session covers in a plan save. $old maps each stored session id
     * to its stored attachment id; a session whose cover is unchanged keeps it.
     *
     * @return true|WP_Error
     */
    public static function admit_session_image_changes( $old, $items, $actor_user_id ) {
        $service = new self();
        $check = static function ( $item ) use ( &$check, $old, $service, $actor_user_id ) {
            if ( array_key_exists( 'image_attachment_id', $item ) ) {
                $id = $item['image_attachment_id'];
                if ( ! is_int( $id ) || $id < 0 ) return new WP_Error( 'invalid_session_image', 'Invalid session image attachment.', [ 'status' => 400 ] );
                $existing = (int) ( $old[ (int) ( $item['id'] ?? 0 ) ] ?? 0 );
                if ( $id > 0 && $id !== $existing ) {
                    $valid = $service->validate_existing_attachment( $id, $actor_user_id );
                    if ( is_wp_error( $valid ) ) return $valid;
                }
            }
            foreach ( (array) ( $item['occurrences'] ?? [] ) as $child ) {
                $result = $check( $child );
                if ( is_wp_error( $result ) ) return $result;
            }
            return true;
        };
        foreach ( (array) $items as $item ) {
            $result = $check( $item );
            if ( is_wp_error( $result ) ) return $result;
        }
        return true;
    }

    private static function surface_attachment_id( $course, array $surface ) {
        $attachment_id = absint( $course->{ $surface['attachment'] } ?? 0 );
        if ( null === $surface['url'] ) return $attachment_id;
        return IARF_LMS_Course_Image_Media_Service::attachment_id_from_values(
            $attachment_id,
            (string) ( $course->{ $surface['url'] } ?? '' )
        );
    }

    private static function not_found_error() {
        return new WP_Error( 'course_image_attachment_not_found', 'The WordPress attachment does not exist.', [ 'status' => 404, 'path' => '/attachment_id' ] );
    }

    private function derived_idempotency_key( $course_id, $actor_user_id, $source, $params ) {
        $identity = [
            'course_id' => (int) $course_id,
            'actor_user_id' => (int) $actor_user_id,
            'source' => $source,
            'source_attachment_id' => (int) ( $params['attachment_id'] ?? 0 ),
            'assignment_target' => (string) ( $params['assignment_target'] ?? ( ( ! array_key_exists( 'attach_to_course', $params ) || $params['attach_to_course'] ) ? 'course_cover' : 'none' ) ),
            'syllabus_id' => (int) ( $params['syllabus_id'] ?? 0 ),
            'gdrive_file_id' => (string) ( $params['gdrive_file_id'] ?? '' ),
            'source_url' => (string) ( $params['source_url'] ?? '' ),
            'base64_hash' => ! empty( $params['content_base64'] ) ? hash( 'sha256', (string) $params['content_base64'] ) : '',
            'checksum' => (string) ( $params['checksum_sha256'] ?? '' ),
        ];
        return 'lms-course-image-' . substr( hash( 'sha256', wp_json_encode( $identity ) ), 0, 48 );
    }

    private function existing_attachment_response( $attachment_id, $source ) {
        $post = get_post( $attachment_id );
        if ( ! $post ) return new WP_Error( 'course_image_attachment_not_found', 'The image attachment could not be read.', [ 'status' => 500 ] );
        $metadata = (array) wp_get_attachment_metadata( $attachment_id );
        $delivery = class_exists( 'IARF_LMS_Course_Image_Media_Service' )
            ? IARF_LMS_Course_Image_Media_Service::delivery_fields( $attachment_id )
            : null;
        return [
            'attachment_id' => (int) $attachment_id,
            'source_type' => $source,
            'url' => is_array( $delivery ) ? (string) ( $delivery['original_url'] ?? $delivery['url'] ?? '' ) : (string) wp_get_attachment_url( $attachment_id ),
            'mime_type' => (string) get_post_mime_type( $attachment_id ),
            'filename' => basename( (string) get_attached_file( $attachment_id ) ),
            'bytes' => (int) ( $metadata['filesize'] ?? 0 ),
            'width' => (int) ( $metadata['width'] ?? 0 ),
            'height' => (int) ( $metadata['height'] ?? 0 ),
            'alt_text' => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
            'caption' => (string) $post->post_excerpt,
            'description' => (string) $post->post_content,
            'sizes' => [],
        ];
    }

    private function compatibility_attachment_shape( $result, $source ) {
        return [
            'id'          => (int) ( $result['attachment_id'] ?? 0 ),
            'source'      => $source,
            'url'         => (string) ( $result['url'] ?? '' ),
            'mime_type'   => (string) ( $result['mime_type'] ?? '' ),
            'filename'    => (string) ( $result['filename'] ?? '' ),
            'bytes'       => (int) ( $result['bytes'] ?? 0 ),
            'width'       => (int) ( $result['width'] ?? 0 ),
            'height'      => (int) ( $result['height'] ?? 0 ),
            'thumbnail'   => isset( $result['sizes']['thumbnail'] ) ? $result['sizes']['thumbnail'] : null,
            'alt_text'    => (string) ( $result['alt_text'] ?? '' ),
            'caption'     => (string) ( $result['caption'] ?? '' ),
            'description' => (string) ( $result['description'] ?? '' ),
            'metadata'    => [
                'checksum_sha256' => (string) ( $result['checksum_sha256'] ?? '' ),
                'destination' => (string) ( $result['destination'] ?? '' ),
                'visibility' => (string) ( $result['visibility'] ?? '' ),
            ],
        ];
    }
}
