<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_Media_Access_Policy {
    /** The visibility of a picture in a text that is opened by the text's own rule (IARF_Text_Picture_Service). */
    const AS_TEXT = 'as_text';

    public static function can_view_object( $object, $references, $user_id = null ) {
        if ( ! is_array( $object ) || empty( $object['id'] ) || ( $object['state'] ?? '' ) === 'deleted' ) {
            return false;
        }

        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
        $references = (array) $references;
        if ( self::is_profile_cover( $object, $references ) ) {
            if ( ! self::profile_cover_owner_allowed( $object, $references ) ) {
                return false;
            }
            foreach ( $references as $reference ) {
                if ( self::reference_allows( $reference, $user_id ) ) {
                    return true;
                }
            }
            return false;
        }
        if ( ( self::is_media_administrator( $user_id ) && ! self::is_chat_attachment( $references ) ) || ( $user_id > 0 && (int) ( $object['owner_user_id'] ?? 0 ) === $user_id ) ) {
            return true;
        }

        // A published text figure decides first, so a reader of published
        // content never reaches the working rule (and its translator query).
        foreach ( $references as $reference ) {
            if ( self::is_published_figure( $reference ) && self::reference_allows( $reference, $user_id ) ) {
                return true;
            }
        }
        foreach ( $references as $reference ) {
            if ( self::is_published_figure( $reference ) ) {
                continue;
            }
            if ( self::reference_allows( $reference, $user_id ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $reference Media reference.
     * @return bool
     */
    private static function is_published_figure( $reference ) {
        return is_array( $reference )
            && 'lms_course' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
            && 'text_figure_published' === sanitize_key( (string) ( $reference['role'] ?? '' ) );
    }

    public static function is_public( $object, $references ) {
        return self::can_view_object( $object, $references, 0 );
    }

    /**
     * A file the site itself publishes to everyone: a course's picture or one on a page. A member's portrait
     * and a picture in a post are not, although a signed-out visitor may be able to open them.
     *
     * @param mixed $references The file's references.
     * @return bool
     */
    public static function is_site_publication( $references ) {
        foreach ( (array) $references as $reference ) {
            $type = is_array( $reference ) ? sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) : '';
            if ( in_array( $type, [ 'lms_course', 'wordpress_post' ], true ) && self::reference_allows( $reference, 0 ) ) {
                return true;
            }
        }
        return false;
    }

    private static function reference_allows( $reference, $user_id ) {
        if ( ! is_array( $reference ) ) {
            return false;
        }

        if ( 'activity' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) ) {
            $activity_id = (int) ( $reference['reference_id'] ?? 0 );
            if ( $activity_id <= 0 || ! function_exists( 'iarf_network_activity_media_context' ) ) {
                return false;
            }

            $context = iarf_network_activity_media_context( $activity_id );
            if ( ! is_array( $context ) ) {
                return false;
            }

            $reference['visibility'] = $context['visibility'] ?? 'user_private';
            $reference['group_id'] = (int) ( $context['group_id'] ?? 0 );
            $reference['owner_user_id'] = (int) ( $context['owner_user_id'] ?? 0 );
            $root_id = (int) ( $context['root_activity_id'] ?? 0 );
            // The media of a post is read by whoever may read the post: a course discussion, a hidden
            // post or a members-only post included. A context that failed closed keeps the owner's rule only.
            if ( $root_id > 0 && 'user_private' !== $reference['visibility']
                && ! self::activity_readable_by( $root_id, $user_id )
            ) {
                return false;
            }
            if ( 'group_private' === $reference['visibility'] && $user_id > 0 && $root_id > 0
                && function_exists( 'bp_activity_get_meta' ) && function_exists( 'iarf_can_view_group_topic' )
            ) {
                $topic_title = bp_activity_get_meta( $root_id, 'iarf_topic_title', true );
                $topic_title = function_exists( 'iarf_topic_access_normalize_title' )
                    ? iarf_topic_access_normalize_title( $topic_title )
                    : sanitize_text_field( (string) $topic_title );
                if ( '' !== $topic_title && iarf_can_view_group_topic( $user_id, $reference['group_id'], $topic_title ) ) {
                    return true;
                }
            }
        }

        if ( self::AS_TEXT === ( $reference['visibility'] ?? '' ) ) {
            return IARF_Text_Picture_Service::opens_for( $reference, (int) $user_id );
        }

        if ( 'lms_course' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
            && in_array( sanitize_key( (string) ( $reference['role'] ?? '' ) ), [ 'image_working', 'image_catalogue_working', 'image_session_working' ], true )
            && $user_id > 0
            && class_exists( 'IARF_LMS_Access_Policy' )
        ) {
            $course_id = (int) ( $reference['reference_id'] ?? 0 );
            if ( IARF_LMS_Access_Policy::can_work_with_course_id( $course_id, $user_id ) ) {
                return true;
            }
            // Named read-only draft preview renders the private working
            // cover and catalogue images. This widens media reads only:
            // course mutation, image import, and work grants are enforced
            // separately by the LMS controllers and never consult this path.
            if ( method_exists( 'IARF_LMS_Access_Policy', 'can_preview_draft' ) ) {
                $course = IARF_LMS_Access_Policy::course( $course_id );
                if ( $course && IARF_LMS_Access_Policy::can_preview_draft( $course, $user_id ) ) return true;
            }
        }

        if ( 'lms_course' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
            && 'text_figure_working' === sanitize_key( (string) ( $reference['role'] ?? '' ) )
            && class_exists( 'IARF_LMS_Access_Policy' )
        ) {
            $course_id = (int) ( $reference['reference_id'] ?? 0 );
            if ( $course_id < 1 ) {
                return false;
            }
            if ( $user_id > 0 && IARF_LMS_Access_Policy::can_work_with_course_id( $course_id, $user_id ) ) {
                return true;
            }
            $course = IARF_LMS_Access_Policy::course( $course_id );
            if ( ! $course ) {
                return false;
            }
            if ( $user_id > 0 && method_exists( 'IARF_LMS_Access_Policy', 'can_preview_draft' )
                && IARF_LMS_Access_Policy::can_preview_draft( $course, $user_id )
            ) {
                return true;
            }
            // A translator assigned to any language reads the working text (and
            // so its figures). This is the same assignment rule the working
            // text read uses, through its narrow helper rather than the whole
            // read source (which would decode the published snapshot).
            if ( $user_id > 0 && class_exists( 'IARF_LMS_Course_Projection_Service' ) ) {
                $languages = ( new IARF_LMS_Course_Projection_Service() )->working_read_languages( $course_id, $user_id );
                if ( is_array( $languages ) && array() !== $languages ) {
                    return true;
                }
            }
            return false;
        }

        if ( 'lms_course' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
            && 'text_figure_published' === sanitize_key( (string) ( $reference['role'] ?? '' ) )
            && class_exists( 'IARF_LMS_Access_Policy' )
        ) {
            $course = IARF_LMS_Access_Policy::course( (int) ( $reference['reference_id'] ?? 0 ) );
            return $course && IARF_LMS_Access_Policy::can_view_content( $course, $user_id );
        }

        if ( 'lms_course' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
            && 'assessment_submission' === sanitize_key( (string) ( $reference['role'] ?? '' ) )
            && $user_id > 0
            && class_exists( 'IARF_LMS_Access_Policy' )
        ) {
            $course = IARF_LMS_Access_Policy::course( (int) ( $reference['reference_id'] ?? 0 ) );
            if ( $course && IARF_LMS_Access_Policy::can_grade_assessments( $course, $user_id ) ) return true;
        }

        $visibility = sanitize_key( (string) ( $reference['visibility'] ?? 'user_private' ) );
        $group_id = (int) ( $reference['group_id'] ?? 0 );

        if ( in_array( $visibility, [ 'public', 'user_avatar_public' ], true ) ) {
            return true;
        }

        if ( 'group_public' === $visibility ) {
            return self::group_readable_by( $group_id, $user_id );
        }

        if ( in_array( $visibility, [ 'members', 'network_members' ], true ) ) {
            if ( 'members' === $visibility && 'profile_cover' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) ) {
                return self::profile_cover_account_allowed( $user_id )
                    && self::profile_cover_account_allowed( (int) ( $reference['reference_id'] ?? 0 ) );
            }
            return $user_id > 0;
        }

        if ( 'group_private' === $visibility ) {
            return $user_id > 0 && self::user_can_access_group( $user_id, $group_id );
        }

        if ( 'chat_private' === $visibility ) {
            return 'chat_thread' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) )
                && 'message_attachment' === sanitize_key( (string) ( $reference['role'] ?? '' ) )
                && (int) ( $reference['reference_sub_id'] ?? 0 ) > 0
                && 0 === (int) ( $reference['group_id'] ?? 0 )
                && $user_id > 0
                && (
                    ( function_exists( 'iarf_chat_user_can_access_thread' ) && iarf_chat_user_can_access_thread( $user_id, (int) ( $reference['reference_id'] ?? 0 ) ) )
                    || ( class_exists( 'IARF_Report_Handlers' ) && IARF_Report_Handlers::may_open_reported_file( $user_id, (int) $reference['reference_sub_id'] ) )
                );
        }

        if ( 'user_private' === $visibility ) {
            return $user_id > 0 && (int) ( $reference['owner_user_id'] ?? 0 ) === $user_id;
        }

        return 'admin_private' === $visibility && self::is_media_administrator( $user_id );
    }

    /**
     * Whether the viewer may read the post itself, by the activity rule. A missing rule answers no, so an
     * unloaded plugin file never widens access.
     */
    private static function activity_readable_by( $activity_id, $user_id ) {
        return function_exists( 'iarf_user_can_view_activity' )
            && iarf_user_can_view_activity( (int) $activity_id, (int) $user_id );
    }

    /**
     * A chat attachment opens only for those who take part in its conversation, so
     * the administrator shortcut does not reach it. A file that was reported opens for
     * an administrator while the report is open (see reference_allows()).
     */
    public static function is_chat_attachment( $references ) {
        foreach ( (array) $references as $reference ) {
            if ( is_array( $reference ) && 'chat_thread' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) ) {
                return true;
            }
        }
        return false;
    }

    private static function is_profile_cover( $object, $references ) {
        if ( 'profile_cover' === sanitize_key( (string) ( $object['kind'] ?? '' ) ) ) {
            return true;
        }
        foreach ( (array) $references as $reference ) {
            if ( is_array( $reference ) && 'profile_cover' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) ) {
                return true;
            }
        }
        return false;
    }

    private static function profile_cover_owner_allowed( $object, $references ) {
        $owner_id = (int) ( $object['owner_user_id'] ?? 0 );
        if ( $owner_id <= 0 ) {
            foreach ( (array) $references as $reference ) {
                if ( is_array( $reference ) && 'profile_cover' === sanitize_key( (string) ( $reference['reference_type'] ?? '' ) ) ) {
                    $owner_id = (int) ( $reference['reference_id'] ?? 0 );
                    break;
                }
            }
        }
        return self::profile_cover_account_allowed( $owner_id );
    }

    private static function profile_cover_account_allowed( $user_id ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 || ! function_exists( 'iarf_user_is_approved' ) || ! function_exists( 'get_userdata' ) ) {
            return false;
        }
        return false !== get_userdata( $user_id ) && iarf_user_is_approved( $user_id );
    }

    /** A public group's texts are for everybody, any other group's for those who take part in it. */
    public static function group_readable_by( $group_id, $user_id ): bool {
        return self::group_is_public( $group_id ) || self::user_can_access_group( $user_id, $group_id );
    }

    private static function group_is_public( $group_id ) {
        if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) {
            return false;
        }
        $group = groups_get_group( [ 'group_id' => (int) $group_id ] );
        return ! empty( $group->id ) && ( $group->status ?? '' ) === 'public';
    }

    private static function user_can_access_group( $user_id, $group_id ) {
        return $user_id > 0
            && $group_id > 0
            && function_exists( 'iarf_user_has_full_group_access' )
            && iarf_user_has_full_group_access( (int) $user_id, (int) $group_id );
    }

    /**
     * Site administrators (manage_options) may open any protected media object,
     * except a chat attachment: that opens only for those who take part in its conversation,
     * and for an administrator who has a report about it to decide.
     * This is the one moderation power over members' private files; the Editor
     * role does not carry it.
     */
    public static function is_media_administrator( $user_id = null ) {
        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
        return $user_id > 0 && user_can( $user_id, 'manage_options' );
    }
}
