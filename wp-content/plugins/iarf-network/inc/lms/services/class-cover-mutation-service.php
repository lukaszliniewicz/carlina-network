<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Focused, revision-guarded writes to the three draft image surfaces. */
final class IARF_LMS_Cover_Mutation_Service {
    private $course_service;

    public function __construct( $course_service ) {
        $this->course_service = $course_service;
    }

    public static function schema_document() {
        $position = [ 'type' => 'object', 'required' => [ 'x', 'y' ], 'additionalProperties' => false,
            'properties' => [ 'x' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ], 'y' => [ 'type' => 'number', 'minimum' => 0, 'maximum' => 100 ] ] ];
        return [ 'type' => 'object', 'required' => [ 'target', 'expected_revision' ], 'additionalProperties' => false,
            'properties' => [
                'target' => [ 'type' => 'string', 'enum' => [ 'course_cover', 'catalogue_image', 'session_cover' ],
                    'description' => 'session_cover targets a parent session. Every occurrence inherits that session image, position, fit, and layout; use covers GET cover_syllabus_id to identify the writable owner.' ],
                'expected_revision' => [ 'type' => 'integer', 'minimum' => 1 ],
                'syllabus_id' => [ 'type' => 'integer', 'minimum' => 1 ],
                'attachment_id' => [ 'type' => 'integer', 'minimum' => 0 ],
                'image_position' => $position,
                'image_fit' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'contain', 'cover', null ],
                    'description' => 'Parent-session image fit override. Null inherits course.header_image_fit; omission preserves the current override. Occurrences always inherit their parent.' ],
                'cover_mode' => [ 'type' => 'string', 'enum' => [ 'fixed', 'schedule' ] ],
                'header_layout' => [ 'type' => [ 'string', 'null' ], 'enum' => [ 'immersive', 'split', null ],
                    'description' => 'Course header layout for course_cover (immersive or split; null is rejected there). For session_cover, null is only valid there and means inherit the course header layout; omission preserves the session override. Occurrences always inherit their parent.' ],
                'header_image_fit' => [ 'type' => 'string', 'enum' => [ 'contain', 'cover' ] ],
                'alt_text' => [ 'type' => 'string', 'maxLength' => 1000,
                    'description' => 'Alternative text for the target image: the attachment_id in this request, or the image the target already uses. It is stored on the image itself, so it applies wherever the image appears and needs no publication.' ],
            ] ];
    }

    public function preflight( $course_id, $target, $syllabus_id, $expected_revision ) {
        $course = $this->course_service->get_course_record( (int) $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! in_array( $target, [ 'course_cover', 'catalogue_image', 'session_cover' ], true ) ) {
            return new WP_Error( 'invalid_cover_target', 'Invalid cover target.', [ 'status' => 400, 'path' => '/target' ] );
        }
        $migration_error = self::migration_pending_error();
        if ( is_wp_error( $migration_error ) ) return $migration_error;
        if ( ! is_int( $expected_revision ) || $expected_revision < 1 ) {
            return new WP_Error( 'expected_revision_required', 'A positive integer expected_revision is required.', [ 'status' => 428, 'content_revision' => (int) $course->content_revision ] );
        }
        if ( $expected_revision !== (int) $course->content_revision ) {
            return new WP_Error( 'course_revision_conflict', 'The course changed after it was read.', [ 'status' => 409, 'content_revision' => (int) $course->content_revision ] );
        }
        if ( 'session_cover' !== $target ) {
            if ( null !== $syllabus_id ) return new WP_Error( 'unexpected_syllabus_id', 'syllabus_id is only valid for session_cover.', [ 'status' => 400 ] );
            return $course;
        }
        if ( ! is_int( $syllabus_id ) || $syllabus_id < 1 ) return new WP_Error( 'syllabus_id_required', 'A positive syllabus_id is required.', [ 'status' => 400 ] );
        $snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
        if ( is_wp_error( $snapshot ) ) return $snapshot;
        $session = self::session_row( $snapshot['items'], $syllabus_id );
        if ( null === $session ) return new WP_Error( 'foreign_syllabus_id', 'Syllabus item does not belong to this course.', [ 'status' => 400 ] );
        $parent_id = (int) ( $session['parent_id'] ?? 0 );
        if ( $parent_id > 0 ) {
            return new WP_Error( 'occurrence_cover_inherited', 'Occurrence covers inherit the parent session image, position, fit, and layout.', [
                'status' => 400, 'parent_session_id' => $parent_id, 'path' => '/syllabus_id',
            ] );
        }
        return $course;
    }

    /** Match the shared LMS write gate before an image asset or assignment is acquired. */
    public static function migration_pending_error() {
        if ( '1' !== (string) get_option( 'iarf_lms_localization_migration_pending', '1' ) ) return null;
        return new WP_Error( 'lms_migration_pending', 'LMS writes are paused until `wp iarf-lms migration apply --yes` completes.', [ 'status' => 503 ] );
    }

    public function update( $course_id, $params, $actor_user_id ) {
        $params = is_array( $params ) ? $params : [];
        $allowed = array_keys( self::schema_document()['properties'] );
        foreach ( array_keys( $params ) as $key ) {
            if ( ! in_array( $key, $allowed, true ) ) return new WP_Error( 'unknown_cover_field', 'Unknown cover field.', [ 'status' => 400, 'path' => '/' . $key ] );
        }
        $target = $params['target'] ?? null;
        $syllabus_id = array_key_exists( 'syllabus_id', $params ) ? $params['syllabus_id'] : null;
        $revision = $params['expected_revision'] ?? null;
        $course = $this->preflight( $course_id, $target, $syllabus_id, $revision );
        if ( is_wp_error( $course ) ) return $course;
        $is_session_cover = 'session_cover' === $target;
        if ( 'course_cover' !== $target && ( array_key_exists( 'cover_mode', $params ) || array_key_exists( 'header_image_fit', $params ) ) ) {
            return new WP_Error( 'invalid_cover_field', 'Mode and image fit are only valid for course_cover.', [ 'status' => 400 ] );
        }
        if ( 'catalogue_image' === $target && array_key_exists( 'header_layout', $params ) ) {
            return new WP_Error( 'invalid_cover_field', 'header_layout is only valid for course_cover or a parent session_cover.', [ 'status' => 400, 'path' => '/header_layout' ] );
        }
        if ( ! $is_session_cover && array_key_exists( 'image_fit', $params ) ) {
            return new WP_Error( 'image_fit_requires_session_cover', 'image_fit is only valid for a parent session cover.', [ 'status' => 400, 'path' => '/image_fit' ] );
        }
        if ( array_key_exists( 'image_fit', $params ) && null !== $params['image_fit']
            && ( ! is_string( $params['image_fit'] ) || ! in_array( $params['image_fit'], [ 'contain', 'cover' ], true ) ) ) {
            return new WP_Error( 'invalid_session_image_fit', 'image_fit must be contain, cover, or null.', [ 'status' => 400, 'path' => '/image_fit' ] );
        }
        if ( ! array_intersect( [ 'attachment_id', 'image_position', 'image_fit', 'cover_mode', 'header_layout', 'header_image_fit', 'alt_text' ], array_keys( $params ) ) ) {
            return new WP_Error( 'empty_cover_patch', 'Provide at least one cover change.', [ 'status' => 400 ] );
        }
        $alt_text = null;
        if ( array_key_exists( 'alt_text', $params ) ) {
            if ( ! is_string( $params['alt_text'] ) || mb_strlen( $params['alt_text'], 'UTF-8' ) > 1000 ) {
                return new WP_Error( 'invalid_alt_text', 'alt_text must be a string of at most 1000 characters.', [ 'status' => 400, 'path' => '/alt_text' ] );
            }
            $alt_text = sanitize_text_field( $params['alt_text'] );
        }
        if ( array_key_exists( 'attachment_id', $params ) ) {
            if ( ! is_int( $params['attachment_id'] ) || $params['attachment_id'] < 0 ) return new WP_Error( 'invalid_attachment_id', 'attachment_id must be a non-negative integer.', [ 'status' => 400 ] );
            // A course cover that changes is refused here, before any write. An image
            // already set is not checked again. A session cover is checked where it changes, in the plan save.
            $stored_attachment_id = (int) ( 'course_cover' === $target ? ( $course->image_attachment_id ?? 0 ) : ( $course->catalogue_image_attachment_id ?? 0 ) );
            if ( ! $is_session_cover && $params['attachment_id'] > 0 && $params['attachment_id'] !== $stored_attachment_id ) {
                $validation = ( new IARF_LMS_Course_Image_Import_Service() )->validate_existing_attachment( $params['attachment_id'], (int) $actor_user_id );
                if ( is_wp_error( $validation ) ) return $validation;
            }
        }
        if ( array_key_exists( 'image_position', $params ) ) {
            $position = $params['image_position'];
            if ( ! is_array( $position ) || count( $position ) !== 2 || array_diff( array_keys( $position ), [ 'x', 'y' ] ) ) {
                return new WP_Error( 'invalid_image_position', 'image_position requires only x and y.', [ 'status' => 400 ] );
            }
            foreach ( [ 'x', 'y' ] as $axis ) {
                $value = $position[$axis];
                if ( is_bool( $value ) || ! ( is_int( $value ) || is_float( $value ) ) || ! is_finite( (float) $value ) || $value < 0 || $value > 100 ) {
                    return new WP_Error( 'invalid_image_position', 'image_position axes must be finite numbers from 0 to 100.', [ 'status' => 400 ] );
                }
            }
        }
        if ( array_key_exists( 'cover_mode', $params ) && ! in_array( $params['cover_mode'], [ 'fixed', 'schedule' ], true ) ) return new WP_Error( 'invalid_cover_mode', 'Invalid cover_mode.', [ 'status' => 400 ] );
        if ( array_key_exists( 'header_layout', $params ) ) {
            if ( 'session_cover' === $target ) {
                if ( null !== $params['header_layout'] && ( ! is_string( $params['header_layout'] ) || ! in_array( $params['header_layout'], [ 'immersive', 'split' ], true ) ) ) {
                    return new WP_Error( 'invalid_session_header_layout', 'header_layout must be immersive, split, or null.', [ 'status' => 400, 'path' => '/header_layout' ] );
                }
            } elseif ( ! in_array( $params['header_layout'], [ 'immersive', 'split' ], true ) ) {
                return new WP_Error( 'invalid_header_layout', 'Invalid header_layout.', [ 'status' => 400 ] );
            }
        }
        if ( array_key_exists( 'header_image_fit', $params ) && ( ! is_string( $params['header_image_fit'] ) || ! in_array( $params['header_image_fit'], [ 'contain', 'cover' ], true ) ) ) return new WP_Error( 'invalid_header_image_fit', 'Invalid header_image_fit.', [ 'status' => 400 ] );
        $alt_attachment_id = 0;
        if ( null !== $alt_text ) {
            if ( array_key_exists( 'attachment_id', $params ) ) {
                $alt_attachment_id = (int) $params['attachment_id'];
            } elseif ( 'session_cover' === $target ) {
                $alt_snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
                if ( is_wp_error( $alt_snapshot ) ) return $alt_snapshot;
                $alt_session = self::session_row( $alt_snapshot['items'], $syllabus_id );
                $alt_attachment_id = (int) ( $alt_session['image_attachment_id'] ?? 0 );
            } else {
                $alt_attachment_id = (int) ( $course->{ 'course_cover' === $target ? 'image_attachment_id' : 'catalogue_image_attachment_id' } ?? 0 );
            }
            if ( $alt_attachment_id < 1 ) {
                return new WP_Error( 'cover_alt_text_without_image', 'alt_text needs an image: pass attachment_id or use a target that already has its own image.', [ 'status' => 400, 'path' => '/alt_text' ] );
            }
            if ( ! user_can( (int) $actor_user_id, 'edit_post', $alt_attachment_id ) ) {
                return new WP_Error( 'rest_forbidden', 'You cannot edit the alternative text of that image.', [ 'status' => 403, 'path' => '/alt_text' ] );
            }
            if ( ! array_intersect( [ 'attachment_id', 'image_position', 'image_fit', 'cover_mode', 'header_layout', 'header_image_fit' ], array_keys( $params ) ) ) {
                // Alt text lives on the image, not the course draft: no revision change.
                update_post_meta( $alt_attachment_id, '_wp_attachment_image_alt', $alt_text );
                $receipt = [ 'success' => true, 'target' => $target, 'course_id' => (int) $course_id, 'attachment_id' => $alt_attachment_id,
                    'alt_text' => (string) get_post_meta( $alt_attachment_id, '_wp_attachment_image_alt', true ),
                    'content_revision' => (int) $course->content_revision, 'save_state' => 'saved', 'publication_unchanged' => true,
                    'assignment_committed' => false ];
                if ( 'session_cover' === $target ) $receipt['syllabus_id'] = $syllabus_id;
                return $receipt;
            }
        }

        if ( 'session_cover' === $target ) {
            $snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
            if ( is_wp_error( $snapshot ) ) return $snapshot;
            $changes = [];
            if ( array_key_exists( 'attachment_id', $params ) ) $changes['image_attachment_id'] = $params['attachment_id'];
            if ( array_key_exists( 'image_position', $params ) ) $changes['image_position'] = $params['image_position'];
            if ( array_key_exists( 'image_fit', $params ) ) $changes['image_fit'] = $params['image_fit'];
            if ( array_key_exists( 'header_layout', $params ) ) $changes['header_layout'] = $params['header_layout'];
            $patch = IARF_LMS_Syllabus_Contract::build_patch_replacement( $changes + [ 'expected_revision' => $revision ], $snapshot['items'], $snapshot['revision_attachments'], $syllabus_id );
            if ( is_wp_error( $patch ) ) return $patch;
            $created_ids = null;
            $committed_revision = null;
            $result = $this->course_service->update_syllabus( (int) $course_id, $patch['items'], $patch['course_materials'], $revision, $created_ids, $committed_revision, null, (int) $actor_user_id );
        } else {
            $write = [ 'expected_revision' => $revision ];
            if ( array_key_exists( 'attachment_id', $params ) ) {
                $prefix = 'course_cover' === $target ? 'image_' : 'catalogue_image_';
                $write[$prefix . 'attachment_id'] = $params['attachment_id'];
                $write[$prefix . 'url'] = '';
                $write[$prefix . 'thumbnail_path'] = '';
            }
            if ( array_key_exists( 'image_position', $params ) ) $write['course_cover' === $target ? 'image_position' : 'catalogue_image_position'] = $params['image_position'];
            foreach ( [ 'cover_mode', 'header_layout', 'header_image_fit' ] as $field ) if ( array_key_exists( $field, $params ) ) $write[$field] = $params[$field];
            $committed_revision = null;
            $result = $this->course_service->update_course( (int) $course_id, $write, $committed_revision, (int) $actor_user_id );
        }
        if ( is_wp_error( $result ) ) {
            if ( 'session_cover' === $target ) {
                $error_data = $result->get_error_data();
                if ( is_array( $error_data ) && ( ! empty( $error_data['reconciliation_required'] )
                    || ! empty( $error_data['assignment_committed'] ) || ! empty( $error_data['rollback_failed'] ) ) ) {
                    $context = [
                        'target' => 'session_cover',
                        'course_id' => (int) $course_id,
                        'syllabus_id' => (int) $syllabus_id,
                        'requested_assignment' => array_intersect_key( $params, array_flip( [ 'attachment_id', 'image_position', 'image_fit', 'header_layout' ] ) ),
                    ];
                    return new WP_Error( $result->get_error_code(), method_exists( $result, 'get_error_message' ) ? $result->get_error_message() : '',
                        array_merge( $error_data, $context ) );
                }
            }
            return $result;
        }
        if ( true !== $result || ! is_int( $committed_revision ) || $committed_revision < 1 ) {
            return new WP_Error( 'course_cover_commit_unconfirmed', 'The cover assignment commit could not be confirmed.', [
                'status' => 503, 'retryable' => false, 'reconciliation_required' => true,
                'target' => $target, 'course_id' => (int) $course_id,
                'attachment_id' => isset( $params['attachment_id'] ) ? (int) $params['attachment_id'] : null,
                'syllabus_id' => 'session_cover' === $target ? (int) $syllabus_id : null,
                'image_fit' => array_key_exists( 'image_fit', $params ) ? $params['image_fit'] : null,
                'header_layout' => array_key_exists( 'header_layout', $params ) ? $params['header_layout'] : null,
                'requested_assignment' => array_intersect_key( $params, array_flip( [ 'attachment_id', 'image_position', 'image_fit', 'header_layout' ] ) ),
            ] );
        }
        // The cover write is committed: apply alt text before any read-back can fail.
        if ( null !== $alt_text ) update_post_meta( $alt_attachment_id, '_wp_attachment_image_alt', $alt_text );
        $fresh = $this->course_service->get_course_record( (int) $course_id );
        if ( ! $fresh ) return self::committed_readback_error( 'course_cover_readback_failed', 'The saved course could not be read back.', $target, $course_id, $syllabus_id, $params, $committed_revision );
        if ( (int) ( $fresh->content_revision ?? 0 ) < $committed_revision ) {
            return self::committed_readback_error( 'course_cover_readback_failed', 'The saved course revision could not be read back.', $target, $course_id, $syllabus_id, $params, $committed_revision );
        }
        $readback_revision = (int) $fresh->content_revision;
        $identity = $fresh;
        if ( 'session_cover' === $target ) {
            $applied_snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
            if ( is_wp_error( $applied_snapshot ) ) return self::committed_readback_error( 'session_cover_readback_failed', 'The saved session could not be read back.', $target, $course_id, $syllabus_id, $params, $committed_revision );
            $confirmed_course = $this->course_service->get_course_record( (int) $course_id );
            if ( ! $confirmed_course || (int) ( $confirmed_course->content_revision ?? 0 ) !== $readback_revision ) {
                return self::committed_readback_error( 'session_cover_readback_failed', 'The saved session could not be read back consistently.', $target, $course_id, $syllabus_id, $params, $committed_revision );
            }
            $identity = self::session_row( $applied_snapshot['items'], $syllabus_id );
            if ( null === $identity ) return self::committed_readback_error( 'session_cover_readback_failed', 'The saved session could not be read back.', $target, $course_id, $syllabus_id, $params, $committed_revision );
        }
        $prefix = 'catalogue_image' === $target ? 'catalogue_image_' : 'image_';
        $attachment_id = 'session_cover' === $target ? (int) ( $identity['image_attachment_id'] ?? 0 ) : (int) ( $identity->{$prefix . 'attachment_id'} ?? 0 );
        $position = 'session_cover' === $target ? [ 'x' => (float) ( $identity['image_position_x'] ?? 50 ), 'y' => (float) ( $identity['image_position_y'] ?? 50 ) ] : [ 'x' => (float) ( $identity->{$prefix . 'position_x'} ?? 50 ), 'y' => (float) ( $identity->{$prefix . 'position_y'} ?? 50 ) ];
        $receipt = [ 'success' => true, 'target' => $target, 'course_id' => (int) $course_id, 'attachment_id' => $attachment_id,
            'image_position' => $position, 'content_revision' => $committed_revision, 'save_state' => 'saved', 'publication_unchanged' => true,
            'assignment_committed' => true ];
        if ( 'session_cover' === $target ) {
            $receipt['syllabus_id'] = $syllabus_id;
            $receipt['image_fit'] = IARF_LMS_Syllabus_Contract::normalize_image_fit( $identity['image_fit'] ?? null );
            $receipt['effective_image_fit'] = $receipt['image_fit'] ?? ( (string) ( $fresh->header_image_fit ?? 'contain' ) === 'cover' ? 'cover' : 'contain' );
            $receipt['header_layout'] = IARF_LMS_Syllabus_Contract::normalize_header_layout( $identity['header_layout'] ?? null );
            $receipt['effective_header_layout'] = $receipt['header_layout'] ?? ( (string) ( $fresh->header_layout ?? 'immersive' ) === 'split' ? 'split' : 'immersive' );
            $receipt['requested_assignment'] = array_intersect_key( $params, array_flip( [ 'attachment_id', 'image_position', 'image_fit', 'header_layout' ] ) );
        }
        if ( 'catalogue_image' === $target ) {
            $manual_empty = $attachment_id < 1 && '' === trim( (string) ( $fresh->catalogue_image_url ?? '' ) )
                && '' === trim( (string) ( $fresh->catalogue_image_thumbnail_path ?? '' ) );
            if ( $manual_empty ) {
                $catalogue_snapshot = $this->course_service->get_syllabus_write_snapshot( (int) $course_id );
                if ( is_wp_error( $catalogue_snapshot ) ) {
                    return self::committed_readback_error( 'catalogue_cover_readback_failed', 'The saved catalogue fallback could not be read back.', $target, $course_id, $syllabus_id, $params, $committed_revision );
                }
                $confirmed_course = $this->course_service->get_course_record( (int) $course_id );
                if ( ! $confirmed_course || (int) ( $confirmed_course->content_revision ?? 0 ) !== $readback_revision ) {
                    return self::committed_readback_error( 'catalogue_cover_readback_failed', 'The saved catalogue fallback could not be read back consistently.', $target, $course_id, $syllabus_id, $params, $committed_revision );
                }
                $hero = self::effective_hero( $fresh, $catalogue_snapshot );
                $receipt['effective_attachment_id'] = (int) $hero['attachment_id'];
            } else {
                $receipt['effective_attachment_id'] = $attachment_id;
            }
        }
        if ( 'course_cover' === $target ) {
            $receipt['cover_mode'] = (string) ( $fresh->cover_mode ?? 'fixed' );
            $receipt['header_layout'] = (string) ( $fresh->header_layout ?? 'immersive' );
            $receipt['header_image_fit'] = (string) ( $fresh->header_image_fit ?? 'contain' ) === 'cover' ? 'cover' : 'contain';
        }
        $observed_revision = (int) ( $fresh->content_revision ?? 0 );
        if ( $observed_revision !== $committed_revision ) {
            $receipt['observed_content_revision'] = $observed_revision;
            $receipt['observed_state'] = [ 'attachment_id' => $attachment_id, 'image_position' => $position ];
            if ( 'session_cover' === $target ) {
                $receipt['observed_state']['image_fit'] = $receipt['image_fit'];
                $receipt['observed_state']['effective_image_fit'] = $receipt['effective_image_fit'];
                $receipt['observed_state']['header_layout'] = $receipt['header_layout'];
                $receipt['observed_state']['effective_header_layout'] = $receipt['effective_header_layout'];
            }
            if ( isset( $receipt['effective_attachment_id'] ) ) $receipt['observed_state']['effective_attachment_id'] = $receipt['effective_attachment_id'];
            if ( 'course_cover' === $target ) {
                $receipt['observed_state']['cover_mode'] = $receipt['cover_mode'];
                $receipt['observed_state']['header_layout'] = $receipt['header_layout'];
                $receipt['observed_state']['header_image_fit'] = $receipt['header_image_fit'];
                $receipt['cover_mode'] = $params['cover_mode'] ?? null;
                $receipt['header_layout'] = $params['header_layout'] ?? null;
                $receipt['header_image_fit'] = $params['header_image_fit'] ?? null;
            }
            $receipt['requested_assignment'] = array_intersect_key( $params, array_flip( [ 'attachment_id', 'image_position', 'image_fit', 'cover_mode', 'header_layout', 'header_image_fit' ] ) );
            $receipt['attachment_id'] = array_key_exists( 'attachment_id', $params ) ? (int) $params['attachment_id'] : null;
            $receipt['image_position'] = $params['image_position'] ?? null;
            if ( 'catalogue_image' === $target ) unset( $receipt['effective_attachment_id'] );
        }
        if ( null !== $alt_text ) $receipt['alt_text'] = (string) get_post_meta( $alt_attachment_id, '_wp_attachment_image_alt', true );
        return $receipt;
    }

    private static function committed_readback_error( $code, $message, $target, $course_id, $syllabus_id, $params, $revision ) {
        $data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true,
            'assignment_committed' => true, 'target' => $target, 'course_id' => (int) $course_id,
            'content_revision' => (int) $revision ];
        if ( 'session_cover' === $target ) $data['syllabus_id'] = (int) $syllabus_id;
        if ( array_key_exists( 'attachment_id', $params ) ) $data['attachment_id'] = (int) $params['attachment_id'];
        if ( 'session_cover' === $target && array_key_exists( 'image_fit', $params ) ) $data['image_fit'] = $params['image_fit'];
        if ( 'session_cover' === $target && array_key_exists( 'header_layout', $params ) ) $data['header_layout'] = $params['header_layout'];
        if ( 'session_cover' === $target ) $data['requested_assignment'] = array_intersect_key( $params, array_flip( [ 'attachment_id', 'image_position', 'image_fit', 'header_layout' ] ) );
        return new WP_Error( $code, $message, $data );
    }

    /** Match the course projection's delivered fixed/current/next hero selection. */
    public static function effective_hero( $course, $snapshot ) {
        $course_id = (int) ( $course->image_attachment_id ?? 0 );
        $course_url = trim( (string) ( $course->image_url ?? '' ) );
        $delivered_attachment = false;
        $lookup_id = $course_id;
        if ( $lookup_id < 1 && '' !== $course_url && function_exists( 'attachment_url_to_postid' ) ) {
            $lookup_id = (int) attachment_url_to_postid( $course_url );
            if ( $lookup_id < 1 ) {
                $canonical_url = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+(?:\?.*)?$)/i', '', $course_url );
                if ( $canonical_url && $canonical_url !== $course_url ) $lookup_id = (int) attachment_url_to_postid( $canonical_url );
            }
        }
        if ( $lookup_id > 0 && class_exists( 'IARF_LMS_Course_Image_Media_Service' ) ) {
            $delivery = IARF_LMS_Course_Image_Media_Service::delivery_fields( $lookup_id );
            if ( is_array( $delivery ) ) {
                $course_id = $lookup_id;
                $course_url = (string) ( $delivery['url'] ?? '' );
                $delivered_attachment = true;
            } elseif ( method_exists( 'IARF_LMS_Course_Image_Media_Service', 'is_network_attachment' )
                && IARF_LMS_Course_Image_Media_Service::is_network_attachment( $lookup_id ) ) {
                $course_url = '';
            }
        }
        $thumbnail_path = trim( (string) ( $course->image_thumbnail_path ?? '' ) );
        $delivered_thumbnail = false;
        if ( ! $delivered_attachment && '' !== $thumbnail_path && function_exists( 'free_library_get_thumbnail_image_data' ) ) {
            $thumbnail = (array) free_library_get_thumbnail_image_data( (object) [
                'id' => (int) ( $course->library_item_id ?? 0 ), 'visibility' => 'public',
                'thumbnail_path' => $thumbnail_path, 'thumbnail_id' => 0, 'thumbnail_gdrive_id' => '',
            ], 'large', '(max-width: 1024px) 100vw, 1024px' );
            if ( ! empty( $thumbnail['src'] ) ) {
                $course_url = (string) $thumbnail['src'];
                $delivered_thumbnail = true;
            }
        }
        if ( ! $delivered_attachment && ! $delivered_thumbnail && '' !== $thumbnail_path && function_exists( 'wp_upload_dir' ) ) {
            $path = function_exists( 'wp_normalize_path' ) ? wp_normalize_path( $thumbnail_path ) : $thumbnail_path;
            $path = trim( $path, '/' );
            if ( '' !== $path && ! str_contains( $path, '..' ) && ! preg_match( '/^[a-z]:/i', $path ) ) {
                $uploads = wp_upload_dir();
                if ( empty( $uploads['error'] ) && ! empty( $uploads['baseurl'] ) ) {
                    $course_url = rtrim( (string) $uploads['baseurl'], '/' ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
                }
            }
        }
        $header_fit = (string) ( $course->header_image_fit ?? 'contain' ) === 'cover' ? 'cover' : 'contain';
        $hero = [ 'source' => 'course_cover', 'attachment_id' => $course_id, 'url' => $course_url,
            'image_position' => [ 'x' => (float) ( $course->image_position_x ?? 50 ), 'y' => (float) ( $course->image_position_y ?? 50 ) ],
            'image_fit' => null, 'effective_image_fit' => $header_fit, 'header_layout' => null,
            'session_id' => 0, 'session_title' => '', 'phase' => 'fixed', 'changes_at' => null ];
        if ( ( 'schedule' !== (string) ( $course->cover_mode ?? 'fixed' ) && '' !== $course_url ) || is_wp_error( $snapshot ) ) return $hero;
        $rows = (array) ( $snapshot['items'] ?? [] );
        $selection = IARF_LMS_Course_Cover_Service::select_session( $rows, time() );
        $hero['phase'] = $selection['phase'];
        $hero['changes_at'] = $selection['changes_at'];
        $session = $selection['session'];
        if ( ! is_array( $session ) ) return $hero;
        if ( (int) ( $session['parent_id'] ?? 0 ) > 0 ) {
            $hero['session_id'] = (int) ( $session['id'] ?? 0 );
            $hero['session_title'] = (string) ( $session['title'] ?? '' );
        }
        $image = $session;
        if ( (int) ( $session['parent_id'] ?? 0 ) > 0 ) {
            $image = null;
            foreach ( $rows as $candidate ) {
                if ( (int) ( $candidate['id'] ?? 0 ) === (int) $session['parent_id'] ) { $image = $candidate; break; }
            }
        }
        $id = is_array( $image ) ? (int) ( $image['image_attachment_id'] ?? 0 ) : 0;
        $delivery = $id > 0 && class_exists( 'IARF_LMS_Course_Image_Media_Service' )
            ? IARF_LMS_Course_Image_Media_Service::delivery_fields( $id ) : null;
        if ( ! is_array( $delivery ) || '' === (string) ( $delivery['url'] ?? '' ) ) return $hero;
        $image_fit = IARF_LMS_Syllabus_Contract::normalize_image_fit( $image['image_fit'] ?? null );
        return [ 'source' => 'session_cover', 'attachment_id' => $id, 'url' => (string) $delivery['url'],
            'image_position' => self::position( $image, 'image_position_' ),
            'image_fit' => $image_fit, 'effective_image_fit' => $image_fit ?? $header_fit,
            'header_layout' => IARF_LMS_Syllabus_Contract::normalize_header_layout( $image['header_layout'] ?? null ),
            'session_id' => (int) $session['id'], 'session_title' => (string) ( $session['title'] ?? '' ),
            'phase' => $selection['phase'], 'changes_at' => $selection['changes_at'] ];
    }

    private static function session_row( $rows, $id ) {
        foreach ( (array) $rows as $row ) {
            $row = (array) $row;
            if ( (int) ( $row['id'] ?? 0 ) === $id ) return $row;
        }
        return null;
    }

    private static function position( $row, $prefix ) {
        $row = (array) $row;
        if ( 'image_position_' === $prefix && is_array( $row['image_position'] ?? null ) ) {
            return [ 'x' => (float) ( $row['image_position']['x'] ?? 50 ), 'y' => (float) ( $row['image_position']['y'] ?? 50 ) ];
        }
        return [ 'x' => (float) ( $row[$prefix . 'x'] ?? 50 ), 'y' => (float) ( $row[$prefix . 'y'] ?? 50 ) ];
    }
}
