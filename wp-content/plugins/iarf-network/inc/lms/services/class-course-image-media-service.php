<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Owns the media-policy lifecycle for LMS course images.
 *
 * A course can have two different images at the same time: the image in its
 * mutable working row and the image frozen into its last published revision.
 * Only the latter is public. Keeping separate media-registry references avoids
 * leaking draft replacements while preserving the public published image.
 * The independent catalogue-card image follows the same working/published
 * split under its own reference roles.
 */
final class IARF_LMS_Course_Image_Media_Service {
    const REFERENCE_TYPE = 'lms_course';
    const WORKING_ROLE = 'image_working';
    const PUBLISHED_ROLE = 'image_published';
    const CATALOGUE_WORKING_ROLE = 'image_catalogue_working';
    const CATALOGUE_PUBLISHED_ROLE = 'image_catalogue_published';
    const SESSION_WORKING_ROLE = 'image_session_working';
    const SESSION_PUBLISHED_ROLE = 'image_session_published';

    private static $hooks_registered = false;

    public static function register_hooks() {
        if ( self::$hooks_registered ) return;
        self::$hooks_registered = true;

        add_action( 'iarf_lms_course_created', [ __CLASS__, 'handle_course_changed' ], 10, 1 );
        add_action( 'iarf_lms_course_updated', [ __CLASS__, 'handle_course_changed' ], 10, 1 );
        add_action( 'iarf_lms_course_revision_published', [ __CLASS__, 'handle_course_changed' ], 10, 1 );
        add_action( 'iarf_lms_course_syllabus_updated', [ __CLASS__, 'handle_course_changed' ], 10, 1 );
        add_action( 'iarf_lms_course_deleted', [ __CLASS__, 'handle_course_deleted' ], 10, 1 );
        add_action( 'iarf_lms_course_unpublished', [ __CLASS__, 'handle_course_changed' ], 10, 1 );

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            WP_CLI::add_command( 'iarf-lms course-image-media', [ __CLASS__, 'cli_reconcile' ] );
        }
    }

    /**
     * Hook adapter. A failed reconciliation never rolls back a committed LMS
     * write, but it remains observable and can be retried idempotently.
     */
    public static function handle_course_changed( $course_id ) {
        $result = self::sync_course( (int) $course_id );
        if ( is_wp_error( $result ) ) {
            error_log( sprintf(
                '[IARF LMS] Course %d image-media reconciliation failed: %s',
                (int) $course_id,
                $result->get_error_message()
            ) );
        } elseif ( ! empty( $result['withheld_public'] ) ) {
            error_log( sprintf(
                '[IARF LMS] Course %d: %d published image(s) were not made public. Their owner does not work on the course, and the person publishing may not use them.',
                (int) $course_id,
                (int) $result['withheld_public']
            ) );
        }
    }

    public static function handle_course_deleted( $course_id ) {
        $result = self::remove_course_references( (int) $course_id );
        if ( is_wp_error( $result ) ) {
            error_log( sprintf(
                '[IARF LMS] Course %d image-media cleanup failed: %s',
                (int) $course_id,
                $result->get_error_message()
            ) );
        }
    }

    /**
     * Reconcile one course to exactly one private working reference and, when
     * applicable, one public immutable-published reference.
     */
    public static function sync_course( $course_id ) {
        $course_id = absint( $course_id );
        if ( $course_id < 1 ) {
            return new WP_Error( 'lms_course_image_course_invalid', 'A positive course ID is required.' );
        }

        $context = self::course_context( $course_id );
        if ( is_wp_error( $context ) ) return $context;
        if ( empty( $context['course'] ) ) {
            return self::remove_course_references( $course_id );
        }

        $desired = [];
        $errors = [];
        $withheld_public = 0;
        $candidates = [
            [
                'attachment_id'   => (int) $context['working_attachment_id'],
                'reference_sub_id'=> 0,
                'role'            => self::WORKING_ROLE,
                'visibility'      => 'user_private',
            ],
            [
                'attachment_id'   => (int) $context['published_attachment_id'],
                'reference_sub_id'=> (int) $context['published_revision_id'],
                'role'            => self::PUBLISHED_ROLE,
                'visibility'      => 'public',
            ],
            [
                'attachment_id'   => (int) $context['working_catalogue_attachment_id'],
                'reference_sub_id'=> 0,
                'role'            => self::CATALOGUE_WORKING_ROLE,
                'visibility'      => 'user_private',
            ],
            [
                'attachment_id'   => (int) $context['published_catalogue_attachment_id'],
                'reference_sub_id'=> (int) $context['published_revision_id'],
                'role'            => self::CATALOGUE_PUBLISHED_ROLE,
                'visibility'      => 'public',
            ],
        ];
        foreach ( $context['working_sessions'] as $session ) {
            $candidates[] = [
                'attachment_id' => (int) $session['image_attachment_id'],
                'reference_sub_id' => (int) $session['id'],
                'role' => self::SESSION_WORKING_ROLE,
                'visibility' => 'user_private',
            ];
        }
        foreach ( $context['published_sessions'] as $session ) {
            $candidates[] = [
                'attachment_id' => (int) $session['image_attachment_id'],
                'reference_sub_id' => (int) $session['id'],
                'role' => self::SESSION_PUBLISHED_ROLE,
                'visibility' => 'public',
            ];
        }
        foreach ( $candidates as $candidate ) {
            if ( $candidate['attachment_id'] < 1 || ! self::is_network_attachment( $candidate['attachment_id'] ) ) {
                continue;
            }

            $object = self::ensure_media_object( $candidate['attachment_id'] );
            if ( is_wp_error( $object ) ) {
                $errors[] = sprintf(
                    'Attachment %d (%s): %s',
                    $candidate['attachment_id'],
                    $candidate['role'],
                    $object->get_error_message()
                );
                continue;
            }

            if ( 'public' === $candidate['visibility'] && ! self::may_publish_object( $object, $course_id ) ) {
                // Left out of $desired, so this course writes no published reference for it. A public reference
                // the course already holds keeps the object publishable, so a cover it published earlier is not
                // withheld here.
                $withheld_public++;
                continue;
            }
            $candidate['object_id'] = (int) $object['id'];
            $candidate['owner_user_id'] = (int) ( $object['owner_user_id'] ?? 0 );
            $desired[ self::reference_key( $candidate ) ] = $candidate;
        }

        $created_or_updated = 0;
        foreach ( $desired as $candidate ) {
            $reference_id = IARF_Media_Registry::upsert_reference( $candidate['object_id'], [
                'reference_type'   => self::REFERENCE_TYPE,
                'reference_id'     => $course_id,
                'reference_sub_id' => $candidate['reference_sub_id'],
                'role'             => $candidate['role'],
                'visibility'       => $candidate['visibility'],
                'owner_user_id'    => $candidate['owner_user_id'],
            ] );
            if ( is_wp_error( $reference_id ) ) {
                $errors[] = $reference_id->get_error_message();
            } else {
                $created_or_updated++;
            }
        }

        $removed = 0;
        if ( ! $errors ) {
            foreach ( self::course_references( $course_id ) as $reference ) {
                if ( ! in_array( (string) ( $reference['role'] ?? '' ), [
                    self::WORKING_ROLE, self::PUBLISHED_ROLE,
                    self::CATALOGUE_WORKING_ROLE, self::CATALOGUE_PUBLISHED_ROLE,
                    self::SESSION_WORKING_ROLE, self::SESSION_PUBLISHED_ROLE,
                ], true ) ) continue;
                if ( isset( $desired[ self::reference_key( $reference ) ] ) ) continue;
                if ( IARF_Media_Registry::delete_reference( (int) $reference['id'] ) ) {
                    $removed++;
                } else {
                    $errors[] = sprintf( 'Could not remove stale media reference %d.', (int) $reference['id'] );
                }
            }
        }

        $summary = [
            'course_id'                       => $course_id,
            'working_attachment_id'           => (int) $context['working_attachment_id'],
            'published_attachment_id'         => (int) $context['published_attachment_id'],
            'working_catalogue_attachment_id' => (int) $context['working_catalogue_attachment_id'],
            'published_catalogue_attachment_id' => (int) $context['published_catalogue_attachment_id'],
            'published_revision_id'           => (int) $context['published_revision_id'],
            'desired_references'              => count( $desired ),
            'created_or_updated'              => $created_or_updated,
            'removed'                         => $removed,
            'withheld_public'                 => $withheld_public,
        ];
        if ( $errors ) {
            return new WP_Error(
                'lms_course_image_media_sync_failed',
                implode( ' ', array_values( array_unique( $errors ) ) ),
                $summary
            );
        }
        return $summary;
    }

    /**
     * Reconcile every course. This is intentionally explicit rather than a
     * front-end migration so a large catalogue can be operated and observed.
     */
    public static function sync_all_courses() {
        global $wpdb;
        $course_ids = $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}iarf_lms_courses ORDER BY id ASC" );
        $result = [
            'courses' => count( (array) $course_ids ),
            'synced'  => 0,
            'errors'  => [],
        ];
        foreach ( array_map( 'intval', (array) $course_ids ) as $course_id ) {
            $synced = self::sync_course( $course_id );
            if ( is_wp_error( $synced ) ) {
                $result['errors'][ $course_id ] = [
                    'code'    => $synced->get_error_code(),
                    'message' => $synced->get_error_message(),
                    'data'    => $synced->get_error_data(),
                ];
            } else {
                $result['synced']++;
            }
        }
        $result['success'] = empty( $result['errors'] );
        return $result;
    }

    public static function remove_course_references( $course_id ) {
        $course_id = absint( $course_id );
        if ( $course_id < 1 ) {
            return new WP_Error( 'lms_course_image_course_invalid', 'A positive course ID is required.' );
        }
        $removed = 0;
        $errors = [];
        foreach ( self::course_references( $course_id ) as $reference ) {
            if ( IARF_Media_Registry::delete_reference( (int) $reference['id'] ) ) {
                $removed++;
            } else {
                $errors[] = (int) $reference['id'];
            }
        }
        if ( $errors ) {
            return new WP_Error(
                'lms_course_image_media_cleanup_failed',
                'Could not remove every course-image media reference.',
                [ 'course_id' => $course_id, 'reference_ids' => $errors ]
            );
        }
        return [ 'course_id' => $course_id, 'removed' => $removed ];
    }

    /**
     * Resolve browser-safe image URLs without returning protected upload paths.
     */
    public static function delivery_fields( $attachment_id ) {
        $attachment_id = absint( $attachment_id );
        if ( $attachment_id < 1 || 'attachment' !== get_post_type( $attachment_id ) ) return null;
        $mime_type = (string) get_post_mime_type( $attachment_id );
        if ( 0 !== strpos( $mime_type, 'image/' ) ) return null;

        $metadata = (array) wp_get_attachment_metadata( $attachment_id );
        // An upload's title is its file name, so only stored alternative text is returned here.
        // Callers fall back to the course or session title, which is what a reader needs.
        $alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );

        if ( ! self::is_network_attachment( $attachment_id ) ) {
            $image = wp_get_attachment_image_src( $attachment_id, 'large' );
            $original_url = (string) wp_get_attachment_url( $attachment_id );
            if ( ! $image && '' !== $original_url ) {
                $image = [
                    $original_url,
                    (int) ( $metadata['width'] ?? 0 ),
                    (int) ( $metadata['height'] ?? 0 ),
                ];
            }
            if ( ! $image ) return null;
            return [
                'url'          => (string) $image[0],
                'original_url' => $original_url ?: (string) $image[0],
                'srcset'       => (string) wp_get_attachment_image_srcset( $attachment_id, 'large' ),
                'sizes'        => (string) wp_get_attachment_image_sizes( $attachment_id, 'large' ),
                'width'        => (int) ( $image[1] ?? 0 ),
                'height'       => (int) ( $image[2] ?? 0 ),
                'alt'          => $alt,
                'profiles'     => [],
            ];
        }

        $object = IARF_Media_Registry::get_object_by_attachment_id( $attachment_id );
        if ( ! is_array( $object ) || ( $object['state'] ?? '' ) !== 'ready' ) {
            return null;
        }

        // An empty URL means the current viewer is not authorized. Do not
        // downgrade to a raw protected upload URL.
        $original_url = IARF_Media_Delivery_Service::url_for( $object, 'original' );
        if ( '' === $original_url ) return null;

        $profiles = [];
        foreach ( [ 'thumbnail', 'medium', 'card', 'large' ] as $profile ) {
            $variant = IARF_Media_Registry::get_variant( (int) $object['id'], $profile );
            if ( ! is_array( $variant )
                || ( $variant['state'] ?? '' ) !== 'ready'
                || (int) ( $variant['source_generation'] ?? 0 ) !== (int) $object['source_generation']
            ) {
                continue;
            }
            $url = IARF_Media_Delivery_Service::url_for( $object, $profile );
            if ( '' === $url ) continue;
            $profiles[ $profile ] = [
                'url'    => $url,
                'width'  => (int) ( $variant['width'] ?? 0 ),
                'height' => (int) ( $variant['height'] ?? 0 ),
            ];
        }

        $primary = $profiles['large']
            ?? $profiles['medium']
            ?? [ 'url' => $original_url, 'width' => (int) ( $metadata['width'] ?? 0 ), 'height' => (int) ( $metadata['height'] ?? 0 ) ];
        $primary_ratio = ! empty( $primary['width'] ) && ! empty( $primary['height'] )
            ? (float) $primary['width'] / (float) $primary['height']
            : 0.0;
        $srcset = [];
        // Cropped card/thumbnail variants have already discarded pixels.
        // Course-specific positioning needs the full source framing.
        foreach ( array_intersect_key( $profiles, array_flip( [ 'large', 'medium' ] ) ) as $profile ) {
            if ( empty( $profile['url'] ) || empty( $profile['width'] ) ) continue;
            $ratio = ! empty( $profile['height'] ) ? (float) $profile['width'] / (float) $profile['height'] : 0.0;
            if ( $primary_ratio > 0 && $ratio > 0 && abs( $ratio - $primary_ratio ) / $primary_ratio > 0.02 ) continue;
            $srcset[ (int) $profile['width'] ] = $profile['url'] . ' ' . (int) $profile['width'] . 'w';
        }
        ksort( $srcset, SORT_NUMERIC );

        return [
            'url'          => (string) $primary['url'],
            'original_url' => $original_url,
            'srcset'       => implode( ', ', array_values( $srcset ) ),
            'sizes'        => '(max-width: 1024px) 100vw, 1024px',
            'width'        => (int) ( $primary['width'] ?? 0 ),
            'height'       => (int) ( $primary['height'] ?? 0 ),
            'alt'          => $alt,
            'profiles'     => $profiles,
        ];
    }

    /**
     * WP-CLI reconciliation. It is a dry read unless --write is explicit.
     *
     * ## OPTIONS
     *
     * [--course-id=<id>]
     * : Limit the operation to one course.
     *
     * [--write]
     * : Apply the idempotent reconciliation.
     */
    public static function cli_reconcile( $args, $assoc_args ) {
        unset( $args );
        $course_id = isset( $assoc_args['course-id'] ) ? absint( $assoc_args['course-id'] ) : 0;
        $write = ! empty( $assoc_args['write'] );

        if ( ! $write ) {
            $result = $course_id > 0
                ? self::course_context( $course_id )
                : self::audit_all_courses();
            WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
            return;
        }

        $result = $course_id > 0 ? self::sync_course( $course_id ) : self::sync_all_courses();
        if ( is_wp_error( $result ) ) {
            WP_CLI::error( $result->get_error_message() );
        }
        WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
        if ( is_array( $result ) && isset( $result['success'] ) && ! $result['success'] ) {
            WP_CLI::error( 'One or more course images could not be reconciled.' );
        }
    }

    private static function audit_all_courses() {
        global $wpdb;
        $course_ids = array_map( 'intval', (array) $wpdb->get_col(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_courses ORDER BY id ASC"
        ) );
        return array_map( [ __CLASS__, 'course_context' ], $course_ids );
    }

    private static function course_context( $course_id ) {
        global $wpdb;
        $course = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, status, image_attachment_id, image_url, catalogue_image_attachment_id, catalogue_image_url, published_revision_id
             FROM {$wpdb->prefix}iarf_lms_courses
             WHERE id = %d",
            (int) $course_id
        ) );
        if ( ! $course ) {
            return [
                'course'                              => null,
                'working_attachment_id'               => 0,
                'published_attachment_id'             => 0,
                'working_catalogue_attachment_id'     => 0,
                'published_catalogue_attachment_id'   => 0,
                'published_revision_id'               => 0,
                'working_sessions'                    => [],
                'published_sessions'                  => [],
                'references'                          => self::course_references( $course_id ),
            ];
        }

        $working_attachment_id = self::attachment_id_from_values(
            (int) ( $course->image_attachment_id ?? 0 ),
            (string) ( $course->image_url ?? '' )
        );
        $working_catalogue_attachment_id = self::attachment_id_from_values(
            (int) ( $course->catalogue_image_attachment_id ?? 0 ),
            (string) ( $course->catalogue_image_url ?? '' )
        );
        $published_attachment_id = 0;
        $published_catalogue_attachment_id = 0;
        $published_revision_id = 0;
        $published_sessions = [];
        if ( in_array( (string) $course->status, [ 'published', 'archived' ], true )
            && ! empty( $course->published_revision_id )
        ) {
            $revision = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, revision_state, payload
                 FROM {$wpdb->prefix}iarf_lms_course_revisions
                 WHERE id = %d AND course_id = %d",
                (int) $course->published_revision_id,
                (int) $course_id
            ) );
            if ( $revision && 'published' === (string) $revision->revision_state ) {
                $payload = json_decode( (string) $revision->payload, true );
                $published_attachment_id = self::attachment_id_from_values(
                    (int) ( $payload['course']['image_attachment_id'] ?? 0 ),
                    (string) ( $payload['course']['image_url'] ?? '' )
                );
                // Snapshots predating the catalogue-image scope carry no
                // catalogue keys; the published cover identity then owns the
                // only public reference, matching the catalogue fallback.
                $published_catalogue_attachment_id = self::attachment_id_from_values(
                    (int) ( $payload['course']['catalogue_image_attachment_id'] ?? 0 ),
                    (string) ( $payload['course']['catalogue_image_url'] ?? '' )
                );
                $published_revision_id = (int) $revision->id;
                foreach ( (array) ( $payload['syllabus'] ?? [] ) as $session ) {
                    if ( ! is_array( $session ) || (int) ( $session['id'] ?? 0 ) < 1 ) continue;
                    $published_sessions[] = [
                        'id' => (int) $session['id'],
                        'image_attachment_id' => (int) ( $session['image_attachment_id'] ?? 0 ),
                    ];
                }
            }
        }
        $working_sessions = $wpdb->get_results( $wpdb->prepare(
            "SELECT id,image_attachment_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d",
            (int) $course_id
        ), ARRAY_A );
        if ( ! is_array( $working_sessions ) || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'lms_session_image_read_failed', 'Could not read working session images.' );
        }

        return [
            'course'                              => [
                'id'                    => (int) $course->id,
                'status'                => (string) $course->status,
                'published_revision_id' => (int) $course->published_revision_id,
            ],
            'working_attachment_id'               => $working_attachment_id,
            'published_attachment_id'             => $published_attachment_id,
            'working_catalogue_attachment_id'     => $working_catalogue_attachment_id,
            'published_catalogue_attachment_id'   => $published_catalogue_attachment_id,
            'published_revision_id'               => $published_revision_id,
            'working_sessions'                    => $working_sessions,
            'published_sessions'                  => $published_sessions,
            'references'                          => self::course_references( $course_id ),
        ];
    }

    public static function attachment_id_from_values( $attachment_id, $image_url ) {
        $attachment_id = absint( $attachment_id );
        if ( $attachment_id > 0 ) return $attachment_id;

        $image_url = esc_url_raw( trim( (string) $image_url ), [ 'http', 'https' ] );
        if ( '' === $image_url ) return 0;
        if ( preg_match( '#/iarf/v1/assets/([a-f0-9-]{36})/#i', (string) wp_parse_url( $image_url, PHP_URL_PATH ), $matches ) ) {
            $object = IARF_Media_Registry::get_object_by_uuid( strtolower( $matches[1] ) );
            if ( is_array( $object ) ) return (int) ( $object['legacy_attachment_id'] ?? 0 );
        }

        $attachment_id = (int) attachment_url_to_postid( $image_url );
        if ( $attachment_id > 0 ) return $attachment_id;
        $canonical_url = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+(?:\?.*)?$)/i', '', $image_url );
        return $canonical_url && $canonical_url !== $image_url
            ? (int) attachment_url_to_postid( $canonical_url )
            : 0;
    }

    private static function ensure_media_object( $attachment_id ) {
        $object = IARF_Media_Registry::get_object_by_attachment_id( (int) $attachment_id );
        if ( is_array( $object ) && ( $object['state'] ?? '' ) === 'ready' ) return $object;
        if ( ! class_exists( 'IARF_Media_Attachment_Bridge' ) ) {
            return new WP_Error( 'lms_course_image_media_bridge_unavailable', 'Network media storage is unavailable.' );
        }
        return IARF_Media_Attachment_Bridge::register_attachment( (int) $attachment_id );
    }

    /**
     * A published course image becomes public, so publishing needs one of three things.
     * The object is public already. A public reference this course holds counts, so a
     * cover it published earlier stays public when its owner has left the course or has
     * no account. Or the owner works on this course. Or the person publishing may use the
     * file as a course image, which an administrator or an editor who may edit the file
     * can do. Anything else is withheld: the course publishes without that image, and the
     * reconciliation counts it as withheld_public.
     */
    public static function may_publish_object( $object, $course_id ) {
        $course_id = absint( $course_id );
        if ( ! is_array( $object ) || empty( $object['id'] ) || $course_id < 1 ) return false;
        if ( IARF_Media_Access_Policy::is_public( $object, IARF_Media_Registry::get_references( (int) $object['id'] ) ) ) return true;
        $owner_id = (int) ( $object['owner_user_id'] ?? 0 );
        if ( $owner_id > 0 && class_exists( 'IARF_LMS_Access_Policy' ) && IARF_LMS_Access_Policy::can_work_with_course_id( $course_id, $owner_id ) ) return true;
        return class_exists( 'IARF_LMS_Course_Image_Import_Service' )
            && IARF_LMS_Course_Image_Import_Service::may_use_as_course_image( (int) ( $object['legacy_attachment_id'] ?? 0 ), get_current_user_id() );
    }

    private static function course_references( $course_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_media_references';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return [];
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE reference_type = %s AND reference_id = %d
             ORDER BY id ASC",
            self::REFERENCE_TYPE,
            (int) $course_id
        ), ARRAY_A );
        return array_map( [ 'IARF_Media_Registry', 'normalize_reference_row' ], (array) $rows );
    }

    private static function reference_key( $reference ) {
        return implode( ':', [
            (int) ( $reference['object_id'] ?? 0 ),
            sanitize_key( (string) ( $reference['role'] ?? '' ) ),
            (int) ( $reference['reference_sub_id'] ?? 0 ),
        ] );
    }

    public static function is_network_attachment( $attachment_id ) {
        $attachment_id = absint( $attachment_id );
        if ( $attachment_id < 1 || 'attachment' !== get_post_type( $attachment_id ) ) return false;
        if ( function_exists( 'iarf_is_network_app_media_attachment' ) ) {
            return (bool) iarf_is_network_app_media_attachment( $attachment_id );
        }
        if ( get_post_meta( $attachment_id, '_iarf_app_media', true ) ) return true;
        $attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
        return 0 === strpos( $attached_file, 'iarf-app-media/' )
            || 0 === strpos( $attached_file, 'iarf-activity/' );
    }
}
