<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Canonical LMS visibility and capability policy.
 *
 * Lifecycle (draft/published/archived), overview visibility, and content access
 * are deliberately separate decisions. Child syllabus rows and attachments
 * always inherit the access mode of their course.
 */
class IARF_LMS_Access_Policy {
    const ACCESS_ENROLLMENT = 'enrollment';
    const ACCESS_MEMBERS    = 'members';
    const ACCESS_PUBLIC     = 'public';

    public static function access_modes() {
        return [ self::ACCESS_ENROLLMENT, self::ACCESS_MEMBERS, self::ACCESS_PUBLIC ];
    }

    public static function normalize_access_mode( $course ) {
        $mode = is_object( $course ) && isset( $course->access_mode )
            ? sanitize_key( $course->access_mode )
            : '';

        if ( in_array( $mode, self::access_modes(), true ) ) {
            return $mode;
        }

        return ! empty( $course->requires_enrollment )
            ? self::ACCESS_ENROLLMENT
            : self::ACCESS_MEMBERS;
    }

    /**
     * Whether readers see the course as published: its lifecycle is published or
     * archived, and it holds a published revision. A course that was never
     * published stays private when archived, and a withdrawn course (a draft
     * that keeps its old revision pointer) is not published.
     */
    public static function is_published_lifecycle( $course ) {
        return is_object( $course )
            && in_array( $course->status ?? '', [ 'published', 'archived' ], true )
            && (int) ( $course->published_revision_id ?? 0 ) > 0;
    }

    public static function is_network_member( $user_id ) {
        if ( ! $user_id ) return false;
        if ( ! function_exists( 'get_user_meta' ) ) return true;

        // An account from before approvals has no stored state, and is a member.
        return ! in_array( get_user_meta( (int) $user_id, 'iarf_approval_status', true ), [ 'pending', 'rejected', 'suspended', 'deleted' ], true );
    }

    public static function enrollment_status( $course_id, $user_id ) {
        if ( ! $course_id || ! $user_id ) return '';

        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id = %d AND user_id = %d LIMIT 1",
            (int) $course_id,
            (int) $user_id
        ) );
    }

    /**
     * Batch enrollment projection for integrations such as Network Events.
     *
     * The LMS domain owns this query so consumers never couple themselves to
     * the enrollment table or its lifecycle vocabulary.
     */
    public static function enrollment_map( array $course_ids, $user_id ) {
        $course_ids = array_values( array_unique( array_filter( array_map( 'absint', $course_ids ) ) ) );
        $user_id = absint( $user_id );
        $result = array_fill_keys( $course_ids, false );
        if ( ! $course_ids || ! $user_id ) return $result;

        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
        $params = array_merge( array( $user_id ), $course_ids );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT course_id, status
             FROM {$wpdb->prefix}iarf_lms_enrollment
             WHERE user_id = %d AND course_id IN ({$placeholders})",
            $params
        ) );
        foreach ( (array) $rows as $row ) {
            $course_id = (int) $row->course_id;
            $result[ $course_id ] = in_array( (string) $row->status, array( 'active', 'completed' ), true );
        }
        return $result;
    }

    public static function is_enrolled( $course_id, $user_id ) {
        return in_array(
            self::enrollment_status( $course_id, $user_id ),
            [ 'active', 'completed' ],
            true
        );
    }

    /**
     * Resolve a course inside the LMS boundary for policy-only integrations.
     */
    public static function course( $course_id ) {
        $course_id = absint( $course_id );
        if ( ! $course_id ) return null;
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d LIMIT 1",
            $course_id
        ) );
    }

    public static function can_manage_course_id( $course_id, $user_id = null ) {
        $user_id = null === $user_id ? get_current_user_id() : absint( $user_id );
        return self::can_manage( self::course( $course_id ), $user_id );
    }

    /**
     * Editors, assigned translators, and assigned reviewers may resolve a
     * mutable course image. This is intentionally narrower than membership.
     */
    public static function can_work_with_course_id( $course_id, $user_id = null ) {
        $course_id = absint( $course_id );
        $user_id = null === $user_id ? get_current_user_id() : absint( $user_id );
        if ( $course_id < 1 || $user_id < 1 || ! self::is_network_member( $user_id ) ) return false;
        if ( self::can_manage_course_id( $course_id, $user_id ) ) return true;

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_course_languages';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return false;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table}
             WHERE course_id = %d AND (translator_user_id = %d OR reviewer_user_id = %d)",
            $course_id,
            $user_id,
            $user_id
        ) ) > 0;
    }

    /**
     * Courses that belong in an actor's personal calendar.
     *
     * Keeping discovery here prevents cross-domain consumers from coupling to
     * the LMS enrollment schema or lifecycle rules.
     */
    public static function calendar_courses_for_user( $user_id ) {
        $user_id = absint( $user_id );
        if ( ! $user_id ) return array();

        global $wpdb;
        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        $enrollment_table = $wpdb->prefix . 'iarf_lms_enrollment';
        if (
            $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $courses_table ) ) !== $courses_table
            || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $enrollment_table ) ) !== $enrollment_table
        ) {
            return array();
        }

        $staff_clause = '';
        if ( class_exists( 'IARF_LMS_Course_Staff_Repository' ) ) {
            $staff_repository = new IARF_LMS_Course_Staff_Repository();
            if ( $staff_repository->is_available() ) {
                $staff_clause = "
                OR EXISTS (
                    SELECT 1 FROM {$wpdb->prefix}iarf_lms_course_staff cs
                    WHERE cs.course_id = c.id AND cs.user_id = %d AND cs.status = 'active'
                )";
            }
        }
        $query_args = [ $user_id, $user_id, $user_id ];
        if ( $staff_clause ) $query_args[] = $user_id;
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT DISTINCT c.*
             FROM {$courses_table} c
             LEFT JOIN {$enrollment_table} en
               ON en.course_id = c.id
              AND en.user_id = %d
              AND en.status IN ('active', 'completed')
             WHERE en.user_id IS NOT NULL
                OR c.instructor_id = %d
                OR c.manager_user_id = %d{$staff_clause}",
            $query_args
        ) );
        $enrollment = self::enrollment_map(
            array_map( static function ( $course ) { return (int) $course->id; }, $rows ),
            $user_id
        );

        $courses = array();
        foreach ( $rows as $course ) {
            $course_id = (int) $course->id;
            if (
                ! self::can_view_content( $course, $user_id, $enrollment[ $course_id ] ?? false )
                && ! self::can_manage( $course, $user_id )
            ) {
                continue;
            }
            $courses[ $course_id ] = $course;
        }
        return $courses;
    }

    public static function is_course_instructor( $course, $user_id ) {
        return is_object( $course )
            && ! empty( $course->instructor_id )
            && (int) $course->instructor_id === (int) $user_id;
    }

    public static function is_course_manager( $course, $user_id ) {
        if ( ! is_object( $course ) || ! $user_id ) return false;
        $staff = self::staff_row( (int) ( $course->id ?? 0 ), $user_id );
        if ( $staff && ( 'course_manager' === ( $staff['role'] ?? '' ) || ! empty( $staff['can_manage_course_staff'] ) ) ) {
            return true;
        }
        if ( ! empty( $course->manager_user_id ) ) {
            return (int) $course->manager_user_id === (int) $user_id;
        }

        // Compatibility fallback until every legacy course has been reconciled.
        return self::is_course_instructor( $course, $user_id );
    }

	/**
	 * Apply manager policy, optionally retaining the current staff authority row.
	 *
	 * The current-read option is used by an owned prepared-source transaction.
	 * Existing readers keep their ordinary scoped relationship cache.
	 *
	 * @param mixed $course       Current course input.
	 * @param int   $user_id      Explicit WordPress principal.
	 * @param bool  $lock_staff   Whether to bypass snapshots/cache and retain the staff row.
	 * @return bool Whether the existing manager policy allows this actor.
	 */
	public static function can_manage( $course, $user_id, $lock_staff = false ) {
		if ( ! is_object( $course ) || ! $user_id ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		if ( ! self::is_network_member( $user_id ) ) {
			return false;
		}

		$staff = self::staff_row( (int) ( $course->id ?? 0 ), $user_id, $lock_staff );
		if (
			$staff
			&& (
				! empty( $staff['can_edit_course_content'] )
				|| 'course_manager' === ( $staff['role'] ?? '' )
				|| ! empty( $staff['can_manage_course_staff'] )
			)
		) {
			return true;
		}

		return self::is_course_manager_compatibility( $course, $user_id );
	}

    public static function is_course_staff( $course, $user_id ) {
        if ( ! is_object( $course ) || ! $user_id || ! self::is_network_member( $user_id ) ) return false;
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
        $staff = self::staff_row( (int) ( $course->id ?? 0 ), $user_id );
        if ( $staff ) return true;
        return self::is_course_manager_compatibility( $course, $user_id );
    }

    public static function can_manage_course_staff( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_manage_course_staff' );
    }

    /**
     * Read-only draft-preview grant check. This is potential permission only:
     * it never widens can_manage, is_course_staff, can_work_with_course_id,
     * or the global can_view_content gate. Preview intent is resolved only
     * in the explicit course/media/download read paths.
     */
    public static function has_active_preview_grant( $course_id, $user_id ) {
        $course_id = absint( $course_id );
        $user_id = absint( $user_id );
        if ( $course_id < 1 || $user_id < 1 || ! self::is_network_member( $user_id ) ) return false;
        if ( ! class_exists( 'IARF_LMS_Course_Preview_Grant_Repository' ) ) return false;
        return ( new IARF_LMS_Course_Preview_Grant_Repository() )->has_active_grant( $course_id, $user_id );
    }

    public static function can_preview_draft( $course, $user_id ) {
        if ( ! is_object( $course ) || ! absint( $user_id ) ) return false;
        if ( self::can_manage( $course, $user_id ) ) return true;
        return self::has_active_preview_grant( (int) ( $course->id ?? 0 ), $user_id );
    }

    /** Whoever manages the course may add members to it. Editing its content alone is not enough. */
    public static function can_add_participants( $course, $user_id ): bool {
        if ( ! is_object( $course ) || ! $user_id ) return false;
        return user_can( $user_id, 'manage_options' )
            || ( self::is_network_member( $user_id ) && self::is_course_manager( $course, $user_id ) );
    }

    public static function can_manage_preview_access( $course, $user_id ) {
        return self::can_manage_course_staff( $course, $user_id );
    }

    public static function can_manage_assessments( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_manage_assessments' );
    }

    public static function can_view_learning_analytics( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_view_learning_analytics' );
    }

    public static function can_view_participant_identity( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_view_participant_identity' );
    }

    public static function can_grade_assessments( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_grade_assessments' );
    }

    /** Who may take a session's attendance register: those who grade in the course and see its participants by name. */
    public static function can_take_register( $course, $user_id ) {
        return self::can_grade_assessments( $course, $user_id ) && self::can_view_participant_identity( $course, $user_id );
    }

    public static function can_manage_completion_rules( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_manage_completion_rules' );
    }

    public static function can_manage_certificates( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_manage_certificates' );
    }

    public static function can_export_learning_data( $course, $user_id ) {
        return self::operational_capability( $course, $user_id, 'can_export_learning_data' );
    }

    public static function can_view_overview( $course, $user_id ) {
        if ( ! is_object( $course ) ) return false;
        if ( self::can_manage( $course, $user_id ) ) return true;
        // Analysts, graders, and other explicitly assigned staff need the
        // private management shell even when an item is still a draft. Content
        // remains separately gated by can_view_content and each management API
        // enforces its own course-scoped capability.
        if ( self::is_course_staff( $course, $user_id ) ) return true;

        // Published metadata is public regardless of the course content mode.
        // Drafts remain available only to users who can manage the course.
        return self::is_published_lifecycle( $course );
    }

    public static function can_view_content( $course, $user_id, $is_enrolled = null ) {
        if ( ! is_object( $course ) ) return false;
        if ( self::can_manage( $course, $user_id ) ) return true;
        if ( ! self::is_published_lifecycle( $course ) ) return false;
        // Course staff see a published course's content in every access mode.
        // Drafts remain manager-only above, and translators or draft-preview
        // grantees have no staff row, so they gain nothing here.
        if ( self::is_course_staff( $course, $user_id ) ) return true;

        $mode = self::normalize_access_mode( $course );
        if ( $mode === self::ACCESS_PUBLIC ) return null === self::view_refusal( $course, $user_id );
        if ( $mode === self::ACCESS_MEMBERS ) return self::is_network_member( $user_id ) && null === self::view_refusal( $course, $user_id );
        if ( ! self::is_network_member( $user_id ) ) return false;

        if ( $is_enrolled === null ) {
            $is_enrolled = self::is_enrolled( $course->id, $user_id );
        }
        // A site's refusal is asked last: it can take access away, never give it.
        return (bool) $is_enrolled && null === self::view_refusal( $course, $user_id );
    }

    /**
     * The refusal a site gives a person for a course's content, or null when the site does not refuse. It is
     * for people who are not course staff: a caller that has not ruled staff out asks learner_view_refusal().
     *
     * @param object $course  The course row.
     * @param int    $user_id The member, or 0 for a visitor.
     * @return WP_Error|null The refusal, always with an HTTP status in its data.
     */
    public static function view_refusal( $course, $user_id ) {
        /**
         * Whether a person who is not course staff may open a course's content. A site can take away here what the
         * course's own rules give, never open what they keep closed. The filter is asked for the course page, its
         * files and its discussion, for starting, reading and answering attempts and course work, for marking an
         * item complete, for recording playback, and for each person a session reminder or another notice of the
         * course would go to.
         *
         * Return true to allow. Return a WP_Error to refuse: its message is shown to the member, and its data may
         * carry 'link' (a web address, http or https) and 'status' (the HTTP status of the answer, 403 when left
         * out). Anything else refuses with a generic message and status 403.
         *
         * Share links and staff previews do not call this filter, on purpose. A share link opens what its maker
         * chose to show to whoever holds it, and a preview shows a draft to the course's managers and the people
         * they named.
         *
         * @param bool|WP_Error $decision  True, unless another callback has refused.
         * @param int           $course_id The course.
         * @param int           $user_id   The member, or 0 for a visitor.
         */
        $decision = apply_filters( 'iarf_lms_may_view', true, (int) $course->id, (int) $user_id );
        if ( true === $decision ) return null;
        if ( is_wp_error( $decision ) ) return self::refusal_with_status( $decision );
        return new WP_Error( 'course_content_refused', 'You cannot open the content of this course.', [ 'status' => 403 ] );
    }

    /**
     * The refusal a site gives a person for the content of a course, or null. Course staff are recognised as
     * can_view_content() recognises them, and the site is not asked about them. The whole course row is read,
     * because an older course names its manager there and has no staff row. A course that cannot be read is refused.
     * Playback marks and reminders ask this often, so nothing is read while no callback is there to refuse.
     *
     * @param int $course_id The course.
     * @param int $user_id   The member, or 0 for a visitor.
     * @return WP_Error|null
     */
    public static function learner_view_refusal( $course_id, $user_id ) {
        if ( ! has_filter( 'iarf_lms_may_view' ) ) return null;
        $course = self::course( $course_id );
        if ( ! is_object( $course ) ) return new WP_Error( 'course_not_found', 'Course not found.', [ 'status' => 404 ] );
        return self::is_staff_viewer( $course, $user_id ) ? null : self::view_refusal( $course, $user_id );
    }

    /**
     * The people of $user_ids to whom the site does not refuse a course's content. Course staff stay. The course
     * and the active staff rows are each read once for the whole list. A course that cannot be read leaves nobody.
     *
     * @param int   $course_id The course.
     * @param int[] $user_ids
     * @return int[]
     */
    public static function unrefused_user_ids( $course_id, array $user_ids ): array {
        if ( ! has_filter( 'iarf_lms_may_view' ) ) return $user_ids;
        $course = self::course( $course_id );
        if ( ! is_object( $course ) || ! $user_ids ) return [];
        return self::filter_with_staff_rows(
            (int) $course->id,
            $user_ids,
            static fn( $user_id ) => self::is_staff_viewer( $course, $user_id ) || null === self::view_refusal( $course, $user_id )
        );
    }

    /** Whether can_view_content() lets this person see a published course as its staff. */
    private static function is_staff_viewer( $course, $user_id ): bool {
        return self::can_manage( $course, $user_id ) || self::is_course_staff( $course, $user_id );
    }

    /**
     * The refusal a site gives a member who asks to enrol in a course, or null when the site does not refuse.
     * It is asked after the membership check, so it can refuse an enrolment the rules would take, never allow one.
     *
     * @param int $course_id The course.
     * @param int $user_id   The member.
     * @return WP_Error|null The refusal, always with an HTTP status in its data.
     */
    public static function enrolment_refusal( $course_id, $user_id ) {
        /**
         * Whether a member may enrol in a course. A site can refuse here an enrolment the course's own rules would
         * take, never allow one they refuse.
         *
         * Return true to allow. Return a WP_Error to refuse: its message is shown to the member, and its data may
         * carry 'link' (a web address, http or https) and 'status' (the HTTP status of the answer, 403 when left
         * out). Anything else refuses with a generic message and status 403.
         *
         * @param bool|WP_Error $decision  True, unless another callback has refused.
         * @param int           $course_id The course.
         * @param int           $user_id   The member.
         */
        $decision = apply_filters( 'iarf_lms_may_enrol', true, (int) $course_id, (int) $user_id );
        if ( true === $decision ) return null;
        if ( is_wp_error( $decision ) ) return self::refusal_with_status( $decision );
        return new WP_Error( 'enrolment_refused', 'This course is not open to you for enrolment.', [ 'status' => 403 ] );
    }

    /**
     * A site's refusal with an HTTP status in its data: the one the site names, else 403. Without a status
     * WordPress answers 500, as if the server had failed.
     *
     * @param WP_Error $refusal
     * @return WP_Error
     */
    private static function refusal_with_status( $refusal ) {
        $data = $refusal->get_error_data();
        if ( is_array( $data ) && isset( $data['status'] ) ) return $refusal;
        return new WP_Error( $refusal->get_error_code(), $refusal->get_error_message(), [ 'status' => 403 ] + ( is_array( $data ) ? $data : [] ) );
    }

    /**
     * A refusal as the app receives it: its message, and its link when that is an http or https address.
     *
     * @param WP_Error|null $refusal
     * @return array{message:string,link:string}|null
     */
    private static function refusal_payload( $refusal ) {
        if ( ! is_wp_error( $refusal ) ) return null;
        $data = $refusal->get_error_data();
        $link = is_array( $data ) && is_string( $data['link'] ?? null ) ? $data['link'] : '';
        return [
            'message' => $refusal->get_error_message(),
            'link'    => ( '' !== $link && filter_var( $link, FILTER_VALIDATE_URL ) && preg_match( '#^https?://#i', $link ) ) ? $link : '',
        ];
    }

    public static function can_read_discussion( $course, $user_id, $is_enrolled = null ) {
        if ( ! self::is_network_member( $user_id ) ) return false;
        return self::can_view_content( $course, $user_id, $is_enrolled );
    }

    /**
     * The members of $user_ids who may read a course's discussion, decided by can_read_discussion(). The
     * course, the enrolments and the active staff rows are each read once for the whole list. A course
     * that cannot be read leaves nobody able to read it.
     *
     * @param int[] $user_ids
     * @return int[]
     */
    public static function discussion_readers( $course_id, array $user_ids ): array {
        $user_ids = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
        $course = self::course( $course_id );
        if ( ! is_object( $course ) || ! $user_ids ) return [];

        $enrolled = self::enrolled_user_ids( (int) $course->id, $user_ids );
        return self::filter_with_staff_rows(
            (int) $course->id,
            $user_ids,
            static fn( $user_id ) => self::can_read_discussion( $course, $user_id, in_array( $user_id, $enrolled, true ) )
        );
    }

    /**
     * The people of $user_ids that $keep answers true for, with the course's active staff rows read once for all of them.
     *
     * @param int[] $user_ids
     * @return int[]
     */
    private static function filter_with_staff_rows( int $course_id, array $user_ids, callable $keep ): array {
        $staff_repository = class_exists( 'IARF_LMS_Course_Staff_Repository' ) ? new IARF_LMS_Course_Staff_Repository() : null;
        if ( $staff_repository ) {
            IARF_LMS_Course_Staff_Repository::begin_read_scope();
            $staff_repository->prime_active( $course_id, $user_ids );
        }
        try {
            return array_values( array_filter( $user_ids, $keep ) );
        } finally {
            if ( $staff_repository ) IARF_LMS_Course_Staff_Repository::end_read_scope();
        }
    }

    /** @param int[] $user_ids @return int[] */
    private static function enrolled_user_ids( int $course_id, array $user_ids ): array {
        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
        $rows = $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_lms_enrollment
             WHERE course_id = %d AND status IN ('active', 'completed') AND user_id IN ({$placeholders})",
            array_merge( [ $course_id ], $user_ids )
        ) );
        return array_map( 'intval', (array) $rows );
    }

    /**
     * Posting in the course discussion. Staff analysts read the discussion
     * but cannot post in it. No staff capability flag expresses "may not
     * post", so the stored staff role decides this one distinction.
     */
    public static function can_join_discussion( $course, $user_id, $is_enrolled = null ) {
        if ( ! self::can_read_discussion( $course, $user_id, $is_enrolled ) ) return false;
        // Anyone who manages the course posts, whatever their staff row says.
        if ( self::can_manage( $course, $user_id ) ) return true;
        return ! self::is_analyst_staff( $course, $user_id );
    }

    public static function can_view_participants( $course, $user_id, $is_enrolled = null ) {
        if ( self::can_manage( $course, $user_id ) ) return true;
        if ( ! self::is_network_member( $user_id ) ) return false;
        if ( $is_enrolled === null ) {
            $is_enrolled = self::is_enrolled( $course->id, $user_id );
        }
        return (bool) $is_enrolled;
    }

    /**
     * Project actor capabilities from a known enrollment observation when one
     * is already available to the caller.
     *
     * Legacy callers may continue supplying only $is_enrolled; true is treated
     * as active and false as no enrollment. Supplying $stored_enrollment_status
     * avoids a database read and retains nonparticipating states such as
     * pending, dropped, and voluntary withdrawal.
     */
    public static function capabilities( $course, $user_id, $is_enrolled = null, $stored_enrollment_status = null ) {
        $course_id = (int) ( $course->id ?? 0 );
        $user_id = (int) $user_id;
        if ( null === $stored_enrollment_status && null === $is_enrolled ) {
            $stored_enrollment_status = self::enrollment_status( $course_id, $user_id );
        } elseif ( null === $stored_enrollment_status ) {
            // Backwards-compatible boolean-only callers cannot distinguish
            // historical states; treat true as participating and false as absent.
            $stored_enrollment_status = $is_enrolled ? 'active' : '';
        }
        $stored_enrollment_status = (string) $stored_enrollment_status;
        if ( $is_enrolled === null ) {
            $is_enrolled = in_array( $stored_enrollment_status, [ 'active', 'completed' ], true );
        }

        $can_manage = self::can_manage( $course, $user_id );
		$is_site_admin         = user_can( $user_id, 'manage_options' );
        $is_course_instructor = self::is_course_instructor( $course, $user_id );
        $can_view_content = self::can_view_content( $course, $user_id, $is_enrolled );
        $can_read_discussion = self::can_read_discussion( $course, $user_id, $is_enrolled );
        $can_join_discussion = self::can_join_discussion( $course, $user_id, $is_enrolled );
        $can_view_participants = self::can_view_participants( $course, $user_id, $is_enrolled );
        // Asked only of a member who could enrol, and only for a published course a member cannot yet view.
        $enrol_refusal = ( $user_id && self::is_network_member( $user_id ) && ! $is_enrolled )
            ? self::enrolment_refusal( (int) $course->id, (int) $user_id )
            : null;
        $view_refusal = ( ! $can_view_content && self::is_published_lifecycle( $course ) )
            ? self::view_refusal( $course, $user_id )
            : null;

        $capabilities = [
            'can_view_overview'          => self::can_view_overview( $course, $user_id ),
            'can_view_content'           => $can_view_content,
            'can_read_discussion'        => $can_read_discussion,
            'can_join_discussion'        => $can_join_discussion,
            'can_view_participants'      => $can_view_participants,
            'can_add_participants'       => self::is_published_lifecycle( $course ) && 'published' === $course->status && self::can_add_participants( $course, $user_id ),
            'can_manage_notifications'   => (bool) ( $can_manage || ( $is_enrolled && self::is_network_member( $user_id ) ) ),
            'can_track_progress'         => (bool) ( $is_enrolled && self::is_network_member( $user_id ) ),
            'can_manage_course'           => $can_manage,
            'can_manage_course_staff'     => self::can_manage_course_staff( $course, $user_id ),
            'can_manage_assessments'      => self::can_manage_assessments( $course, $user_id ),
            'can_view_learning_analytics' => self::can_view_learning_analytics( $course, $user_id ),
            'can_view_participant_identity' => self::can_view_participant_identity( $course, $user_id ),
            'can_grade_assessments'       => self::can_grade_assessments( $course, $user_id ),
            'can_take_register'           => self::can_take_register( $course, $user_id ),
            'can_manage_completion_rules' => self::can_manage_completion_rules( $course, $user_id ),
            'can_manage_certificates'     => self::can_manage_certificates( $course, $user_id ),
            'can_export_learning_data'    => self::can_export_learning_data( $course, $user_id ),
            'can_preview_draft'           => self::can_preview_draft( $course, $user_id ),
            'can_manage_preview_access'   => self::can_manage_preview_access( $course, $user_id ),
            'can_leave'                   => (bool) (
                $user_id
                && self::is_network_member( $user_id )
                && in_array( $stored_enrollment_status, [ 'active', 'completed' ], true )
            ),
            'can_enroll'                 => (bool) (
                $user_id
                && self::is_network_member( $user_id )
                && ! $is_enrolled
                && in_array( $stored_enrollment_status, [ '', 'withdrawn', 'withdrawn_completed' ], true )
                && (
                    in_array( $stored_enrollment_status, [ 'withdrawn', 'withdrawn_completed' ], true )
                    || ! $can_manage
                    || ( $is_site_admin && ! $is_course_instructor )
                )
                && empty( $course->is_full )
                && null === $enrol_refusal
                && self::is_published_lifecycle( $course )
                && 'published' === ( $course->status ?? '' )
            ),
            // A site's reason for a refusal, with its message and link, for the app to show; null when no site refuses.
            'enrol_refusal'              => self::refusal_payload( $enrol_refusal ),
            'view_refusal'               => self::refusal_payload( $view_refusal ),
            'login_required_for_content' => ! $user_id && ! $can_view_content,
            'login_required_for_discussion' => ! $user_id,
            'account_approval_required'  => (bool) ( $user_id && ! self::is_network_member( $user_id ) ),
        ];
        // A site's reason is sent only when it refuses, so a course with no refusal keeps the answer it always had.
        if ( null === $capabilities['enrol_refusal'] ) unset( $capabilities['enrol_refusal'] );
        if ( null === $capabilities['view_refusal'] ) unset( $capabilities['view_refusal'] );
        return $capabilities;
    }

    private static function operational_capability( $course, $user_id, $capability ) {
        if ( ! is_object( $course ) || ! $user_id ) return false;
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
        if ( ! self::is_network_member( $user_id ) ) return false;
        $staff = self::staff_row( (int) ( $course->id ?? 0 ), $user_id );
        if ( $staff ) return ! empty( $staff[ $capability ] );

        // Compatibility manager rows keep full operational access until the
        // controlled course-staff migration has been verified.
        return self::is_course_manager_compatibility( $course, $user_id );
    }

    private static function is_analyst_staff( $course, $user_id ) {
        if ( ! is_object( $course ) || ! $user_id || ! self::is_network_member( $user_id ) ) return false;
        $staff = self::staff_row( (int) ( $course->id ?? 0 ), $user_id );
        return null !== $staff && 'analyst' === ( $staff['role'] ?? '' );
    }

	private static function staff_row( $course_id, $user_id, $lock = false ) {
		if ( ! $course_id || ! $user_id || ! class_exists( 'IARF_LMS_Course_Staff_Repository' ) ) {
			return null;
		}
		$repository = new IARF_LMS_Course_Staff_Repository();
		// The repository read owns the missing-schema guard.
		return $repository->get( $course_id, $user_id, true, $lock );
	}

    private static function is_course_manager_compatibility( $course, $user_id ) {
        if ( ! is_object( $course ) || ! $user_id ) return false;
        if ( ! empty( $course->manager_user_id ) ) return (int) $course->manager_user_id === (int) $user_id;
        return self::is_course_instructor( $course, $user_id );
    }
}
