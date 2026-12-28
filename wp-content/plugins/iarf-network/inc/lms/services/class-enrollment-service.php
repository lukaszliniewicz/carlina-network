<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-unit-progression.php';
require_once __DIR__ . '/class-added-participants.php';

class IARF_LMS_Enrollment_Service {

    public const STATUS_ACTIVE = 'active';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PENDING = 'pending';
    public const STATUS_DROPPED = 'dropped';
    public const STATUS_WITHDRAWN = 'withdrawn';
    // 19 characters; fits the existing enrollment.status varchar(20).
    public const STATUS_WITHDRAWN_COMPLETED = 'withdrawn_completed';

    private const PARTICIPATING_STATUSES = [ self::STATUS_ACTIVE, self::STATUS_COMPLETED ];
    private const VOLUNTARY_REJOIN_STATUSES = [
        self::STATUS_WITHDRAWN => self::STATUS_ACTIVE,
        self::STATUS_WITHDRAWN_COMPLETED => self::STATUS_COMPLETED,
    ];

    /**
     * Enrol a member, or let them rejoin a course they left.
     *
     * @param int $course_id Course primary key.
     * @param int $user_id   The member who takes part.
     * @param int $added_by  Whoever adds them, or 0 when the member enrols alone. Adding never undoes a member's own
     *                       decision to leave, nor a removal, and it is recorded together with the enrolment.
     * @return array|WP_Error
     */
    public function enroll_user( $course_id, $user_id, int $added_by = 0 ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $user_id = (int) $user_id;

        if ( $course_id <= 0 || $user_id <= 0 ) {
            return new WP_Error( 'invalid_enrollment', 'A valid course and user are required.', [ 'status' => 400 ] );
        }
        if ( ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return new WP_Error( 'account_pending', 'Your account must be approved before you can enrol.', [ 'status' => 403 ] );
        }
        // A site may refuse an enrolment the rules would take, with its message and link. Asked before any write.
        $refusal = IARF_LMS_Access_Policy::enrolment_refusal( $course_id, $user_id );
        if ( null !== $refusal ) {
            return $refusal;
        }

        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        $enrollment_table = $wpdb->prefix . 'iarf_lms_enrollment';
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'enrollment_unavailable', 'Enrolment is temporarily unavailable.', [ 'status' => 503 ] );
        }

        $response = null;
        $notify = false;
        try {
            // The course row is the capacity mutex. Every enrollment for one
            // course therefore observes the same serialized count.
            $wpdb->last_error = '';
            $course = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$courses_table} WHERE id = %d FOR UPDATE",
                $course_id
            ) );
            if ( $this->read_failed( $course ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Course enrolment data could not be read.', 500 );
            }
            if ( ! $course ) {
                return $this->fail_transaction( 'not_found', 'Course not found.', 404 );
            }

            $wpdb->last_error = '';
            $existing = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$enrollment_table} WHERE user_id = %d AND course_id = %d FOR UPDATE",
                $user_id,
                $course_id
            ) );
            if ( $this->read_failed( $existing ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Enrolment data could not be read.', 500 );
            }

            if ( $existing ) {
                $outcome = $added_by > 0
                    ? $this->refusal_to_add( (string) ( $existing->status ?? '' ) )
                    : $this->existing_enrollment_outcome( $course, $existing, $course_id, $user_id );
                if ( is_wp_error( $outcome ) ) {
                    return $this->fail_transaction(
                        $outcome->get_error_code(),
                        $outcome->get_error_message(),
                        (int) ( $outcome->get_error_data()['status'] ?? 500 )
                    );
                }
                $response = $outcome['response'];
                $notify = $outcome['notify'];
            } else {
                if ( ! $this->open_for_enrolment( $course ) ) {
                    return $this->fail_transaction( 'not_enrollable', 'This course is not currently open for enrolment.', 403 );
                }

                $capacity_error = $this->capacity_error( $course, $enrollment_table, $course_id );
                if ( is_wp_error( $capacity_error ) ) {
                    return $this->fail_transaction(
                        $capacity_error->get_error_code(),
                        $capacity_error->get_error_message(),
                        (int) ( $capacity_error->get_error_data()['status'] ?? 500 )
                    );
                }

                $wpdb->last_error = '';
                $inserted = $wpdb->insert(
                    $enrollment_table,
                    [
                        'user_id'   => $user_id,
                        'course_id' => $course_id,
                        'status'    => self::STATUS_ACTIVE,
                        'progress'  => '',
                        'date_enrolled' => gmdate( 'Y-m-d H:i:s' ),
                    ],
                    [ '%d', '%d', '%s', '%s', '%s' ]
                );
                if ( 1 !== $inserted || ! empty( $wpdb->last_error ) ) {
                    // Preserve the existing unique-key retry behavior while
                    // applying the same finite status rules to its winner.
                    $wpdb->last_error = '';
                    $existing = $wpdb->get_row( $wpdb->prepare(
                        "SELECT * FROM {$enrollment_table} WHERE user_id = %d AND course_id = %d FOR UPDATE",
                        $user_id,
                        $course_id
                    ) );
                    if ( $this->read_failed( $existing ) || ! $existing ) {
                        return $this->fail_transaction( 'enrollment_failed', 'Enrolment could not be saved.', 500 );
                    }
                    $outcome = $added_by > 0
                    ? $this->refusal_to_add( (string) ( $existing->status ?? '' ) )
                    : $this->existing_enrollment_outcome( $course, $existing, $course_id, $user_id );
                    if ( is_wp_error( $outcome ) ) {
                        return $this->fail_transaction(
                            $outcome->get_error_code(),
                            $outcome->get_error_message(),
                            (int) ( $outcome->get_error_data()['status'] ?? 500 )
                        );
                    }
                    $response = $outcome['response'];
                    $notify = $outcome['notify'];
                } else {
                    if ( $added_by > 0 && ! IARF_LMS_Added_Participants::record( $course_id, (int) $wpdb->insert_id, $added_by ) ) {
                        return $this->fail_transaction( 'enrollment_failed', 'The addition could not be recorded.', 500 );
                    }
                    $response = [ 'success' => true, 'status' => self::STATUS_ACTIVE ];
                    $notify = true;
                }
            }

            $commit_error = $this->commit_transaction( 'enrollment_failed', 'Enrolment could not be committed.' );
            if ( is_wp_error( $commit_error ) ) {
                return $commit_error;
            }
        } catch ( Throwable $error ) {
            return $this->exception_transaction_error( 'Enrolment could not be saved.' );
        }

        if ( $added_by > 0 ) {
            /** Fires after somebody else has added a member to a course, before iarf_lms_user_enrolled. */
            do_action( 'iarf_lms_user_added', $course_id, $user_id, $added_by );
        }
        if ( $notify ) {
            /** Fires after a member enrols in a course, or rejoins one they left, once the enrolment is saved. */
            do_action( 'iarf_lms_user_enrolled', $course_id, $user_id );
        }
        return $response;
    }

    /**
     * Voluntarily leave a participating course without discarding learning data.
     *
     * Course locking serializes leave and rejoin with the capacity count. The
     * enrollment row is then locked in the same course-before-enrollment order
     * used by self-enrollment and contributor relationship synchronization.
     *
     * @param int $course_id Course primary key.
     * @param int $user_id Current participant primary key.
     * @return array|WP_Error Finite leave result or error.
     */
    public function leave_user( $course_id, $user_id ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $user_id = (int) $user_id;
        if ( $course_id <= 0 || $user_id <= 0 ) {
            return new WP_Error( 'invalid_enrollment', 'A valid course and user are required.', [ 'status' => 400 ] );
        }

        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        $enrollment_table = $wpdb->prefix . 'iarf_lms_enrollment';
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'enrollment_unavailable', 'Leaving this course is temporarily unavailable.', [ 'status' => 503 ] );
        }

        try {
            $wpdb->last_error = '';
            $course = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$courses_table} WHERE id = %d FOR UPDATE",
                $course_id
            ) );
            if ( $this->read_failed( $course ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Course enrolment data could not be read.', 500 );
            }
            if ( ! $course ) {
                return $this->fail_transaction( 'not_found', 'Course not found.', 404 );
            }

            $wpdb->last_error = '';
            $enrollment = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$enrollment_table} WHERE user_id = %d AND course_id = %d FOR UPDATE",
                $user_id,
                $course_id
            ) );
            if ( $this->read_failed( $enrollment ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Enrolment data could not be read.', 500 );
            }
            if ( ! $enrollment ) {
                return $this->fail_transaction( 'not_enrolled', 'No enrolment exists for this account.', 404 );
            }

            $status = (string) ( $enrollment->status ?? '' );
            if ( in_array( $status, [ self::STATUS_WITHDRAWN, self::STATUS_WITHDRAWN_COMPLETED ], true ) ) {
                $commit_error = $this->commit_transaction( 'enrollment_failed', 'Course leave could not be committed.' );
                if ( is_wp_error( $commit_error ) ) return $commit_error;
                return [ 'success' => true, 'status' => $status ];
            }

            if ( self::STATUS_ACTIVE === $status ) {
                $withdrawn_status = self::STATUS_WITHDRAWN;
            } elseif ( self::STATUS_COMPLETED === $status ) {
                $withdrawn_status = self::STATUS_WITHDRAWN_COMPLETED;
            } elseif ( self::STATUS_PENDING === $status ) {
                return $this->fail_transaction( 'enrollment_pending', 'A pending enrolment cannot be left as a participant.', 403 );
            } elseif ( self::STATUS_DROPPED === $status ) {
                return $this->fail_transaction( 'enrollment_removed', 'This enrolment was removed by course staff.', 403 );
            } else {
                return $this->fail_transaction( 'enrollment_not_participating', 'This account is not an active course participant.', 403 );
            }

            $wpdb->last_error = '';
            $updated = $wpdb->update(
                $enrollment_table,
                [ 'status' => $withdrawn_status ],
                [ 'id' => (int) $enrollment->id ],
                [ '%s' ],
                [ '%d' ]
            );
            if ( 1 !== $updated || ! empty( $wpdb->last_error ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Course leave could not be saved.', 500 );
            }

            $commit_error = $this->commit_transaction( 'enrollment_failed', 'Course leave could not be committed.' );
            if ( is_wp_error( $commit_error ) ) return $commit_error;
            return [ 'success' => true, 'status' => $withdrawn_status ];
        } catch ( Throwable $error ) {
            return $this->exception_transaction_error( 'Course leave could not be saved.' );
        }
    }

    /**
     * Resolve the existing-row self-enrollment behavior.
     *
     * @return array|WP_Error Response and post-commit notification flag, or a finite error.
     */
    private function existing_enrollment_outcome( $course, $existing, $course_id, $user_id ) {
        global $wpdb;
        $status = (string) ( $existing->status ?? '' );
        if ( in_array( $status, self::PARTICIPATING_STATUSES, true ) || self::STATUS_PENDING === $status ) {
            return [
                'response' => [ 'success' => true, 'status' => $status, 'message' => 'Already enrolled' ],
                'notify' => false,
            ];
        }
        if ( self::STATUS_DROPPED === $status ) {
            return new WP_Error( 'enrollment_removed', 'This enrolment was removed by course staff.', [ 'status' => 403 ] );
        }

        $restore_status = self::VOLUNTARY_REJOIN_STATUSES[ $status ] ?? null;
        if ( null === $restore_status ) {
            return new WP_Error( 'enrollment_state_invalid', 'This enrolment cannot be changed through self-enrolment.', [ 'status' => 403 ] );
        }
        if ( ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return new WP_Error( 'account_pending', 'Your account must be approved before you can rejoin.', [ 'status' => 403 ] );
        }
        if ( ! $this->open_for_enrolment( $course ) ) {
            return new WP_Error( 'not_enrollable', 'This course is not currently open for enrolment.', [ 'status' => 403 ] );
        }

        $capacity_error = $this->capacity_error( $course, $wpdb->prefix . 'iarf_lms_enrollment', $course_id );
        if ( is_wp_error( $capacity_error ) ) return $capacity_error;

        $wpdb->last_error = '';
        $updated = $wpdb->update(
            $wpdb->prefix . 'iarf_lms_enrollment',
            [ 'status' => $restore_status ],
            [ 'id' => (int) $existing->id ],
            [ '%s' ],
            [ '%d' ]
        );
        if ( 1 !== $updated || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'enrollment_failed', 'Enrolment could not be restored.', [ 'status' => 500 ] );
        }

        return [
            'response' => [ 'success' => true, 'status' => $restore_status, 'message' => 'Rejoined' ],
            'notify' => true,
        ];
    }

    /** Why somebody who already has an enrolment is not added again. */
    private function refusal_to_add( string $status ): WP_Error {
        if ( in_array( $status, [ self::STATUS_WITHDRAWN, self::STATUS_WITHDRAWN_COMPLETED ], true ) ) {
            return new WP_Error( 'left_course', 'This member left the course.', [ 'status' => 409 ] );
        }
        if ( self::STATUS_DROPPED === $status ) {
            return new WP_Error( 'enrollment_removed', 'This enrolment was removed by course staff.', [ 'status' => 409 ] );
        }
        return new WP_Error( 'already_enrolled', 'This member is already enrolled.', [ 'status' => 409 ] );
    }

    /** Return capacity failure, if any, while the course mutex is held. */
    private function capacity_error( $course, $enrollment_table, $course_id ) {
        global $wpdb;
        $maximum = (int) ( $course->max_enrollment ?? 0 );
        if ( $maximum <= 0 ) return null;

        $wpdb->last_error = '';
        $count = $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$enrollment_table} WHERE course_id = %d AND status IN ('active', 'completed')",
            $course_id
        ) );
        if ( ! empty( $wpdb->last_error ) || ! is_numeric( $count ) ) {
            return new WP_Error( 'enrollment_failed', 'Course capacity could not be checked.', [ 'status' => 500 ] );
        }
        if ( (int) $count >= $maximum ) {
            return new WP_Error( 'course_full', 'Course is full.', [ 'status' => 409 ] );
        }
        return null;
    }

    /** Check a read result and the database diagnostic together. */
    private function read_failed( $result ) {
        global $wpdb;
        return ! empty( $wpdb->last_error ) || false === $result || ( null !== $result && ! is_object( $result ) );
    }

    /** Commit and roll back a failed commit before returning its finite error. */
    private function commit_transaction( $code, $message ) {
        global $wpdb;
        try {
            if ( false !== $wpdb->query( 'COMMIT' ) ) return null;
        } catch ( Throwable $error ) {
            // A thrown commit failure receives the same rollback and response.
        }
        if ( ! $this->rollback_transaction() ) {
            return new WP_Error( 'enrollment_unavailable', 'Enrolment could not be safely completed.', [ 'status' => 503 ] );
        }
        return new WP_Error( $code, $message, [ 'status' => 500 ] );
    }

    /** Roll back the owned transaction without allowing a driver throw to leak. */
    private function rollback_transaction() {
        global $wpdb;
        try {
            return false !== $wpdb->query( 'ROLLBACK' );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    /** Abort an owned transaction and return the original finite error. */
    private function fail_transaction( $code, $message, $status ) {
        if ( ! $this->rollback_transaction() ) {
            return new WP_Error( 'enrollment_unavailable', 'Enrolment could not be safely completed.', [ 'status' => 503 ] );
        }
        return new WP_Error( $code, $message, [ 'status' => (int) $status ] );
    }

    /** Convert a thrown transaction operation without hiding rollback failure. */
    private function exception_transaction_error( $message ) {
        if ( ! $this->rollback_transaction() ) {
            return new WP_Error( 'enrollment_unavailable', 'Enrolment could not be safely completed.', [ 'status' => 503 ] );
        }
        return new WP_Error( 'enrollment_failed', $message, [ 'status' => 500 ] );
    }

    public function get_enrollments( $course_id, $viewer_id, $is_instructor_or_admin ) {
        global $wpdb;
        
        $historical_filter = $is_instructor_or_admin ? '' : " AND e.status IN ('active','completed')";
        $sql = $wpdb->prepare("
            SELECT e.*, u.display_name as user_name, u.user_email, u.user_nicename 
            FROM {$wpdb->prefix}iarf_lms_enrollment e
            JOIN {$wpdb->users} u ON e.user_id = u.ID
            WHERE e.course_id = %d{$historical_filter}
            ORDER BY e.date_enrolled DESC
        ", $course_id);
        
        $results = $wpdb->get_results($sql);
        $course = $wpdb->get_row($wpdb->prepare("SELECT manager_user_id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d", $course_id));
        $relationships = ( new IARF_LMS_Contributor_Service() )->get_for_course( $course_id );
        $contributor_roles = [];
        foreach ( $relationships['contributors'] as $contributor ) {
            if ( ! empty( $contributor['network_user_id'] ) ) {
                $contributor_roles[(int) $contributor['network_user_id']][] = $contributor['role'];
            }
        }

        // A manager may also have an old enrollment row. Management itself is
        // private and must never manufacture a participant.
        if ($course && $course->manager_user_id) {
            $results = array_filter($results, function($r) use ($course) {
                 return (int)$r->user_id !== (int)$course->manager_user_id;
            });
        }

        $addresses = $is_instructor_or_admin ? new IARF_LMS_Added_Participants( (int) $course_id, (int) $viewer_id ) : null;
        foreach ($results as $row) {
            $row->avatar_url = get_avatar_url($row->user_id);
            $row->is_course_instructor = isset( $contributor_roles[(int) $row->user_id] );
            $row->contributor_roles = $contributor_roles[(int) $row->user_id] ?? [];
            
            if ( ! $is_instructor_or_admin ) {
                unset($row->user_email);
                unset($row->progress);
                unset($row->status);
            } else {
                $row->progress_count = !empty($row->progress) ? count(json_decode($row->progress, true)) : 0;
                $row->was_added = $addresses->was_added( (int) $row->user_id );
                $row->user_email = $addresses->address( (int) $row->user_id, (string) $row->user_email );
            }
        }

        return array_values($results);
    }

    /**
     * Staff change of an existing enrollment's status.
     *
     * This never creates an enrollment: a member enrolls through enroll_user().
     * $wpdb->update() answers 0 both for "no such row" and for "value already
     * set", so 0 cannot be read as success; the row is read first and the write
     * is checked against it. Locks follow leave_user(): course, then enrollment.
     *
     * @param int    $course_id Course primary key.
     * @param int    $user_id   Participant primary key.
     * @param string $status    Requested status.
     * @return true|WP_Error True once the row holds the requested status.
     */
    public function update_enrollment_status( $course_id, $user_id, $status ) {
        global $wpdb;
        $course_id = (int) $course_id;
        $user_id = (int) $user_id;
        if ( $course_id <= 0 || $user_id <= 0 ) {
            return new WP_Error( 'invalid_enrollment', 'A valid course and user are required.', [ 'status' => 400 ] );
        }

        $courses_table = $wpdb->prefix . 'iarf_lms_courses';
        $enrollment_table = $wpdb->prefix . 'iarf_lms_enrollment';
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'enrollment_unavailable', 'Enrolment is temporarily unavailable.', [ 'status' => 503 ] );
        }

        try {
            $wpdb->last_error = '';
            $course = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$courses_table} WHERE id = %d FOR UPDATE",
                $course_id
            ) );
            if ( $this->read_failed( $course ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Course enrolment data could not be read.', 500 );
            }
            if ( ! $course ) {
                return $this->fail_transaction( 'not_found', 'Course not found.', 404 );
            }

            $wpdb->last_error = '';
            $enrollment = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$enrollment_table} WHERE user_id = %d AND course_id = %d FOR UPDATE",
                $user_id,
                $course_id
            ) );
            if ( $this->read_failed( $enrollment ) ) {
                return $this->fail_transaction( 'enrollment_failed', 'Enrolment data could not be read.', 500 );
            }
            if ( ! $enrollment ) {
                return $this->fail_transaction(
                    'not_enrolled',
                    'This account has no enrolment in this course, so there is no status to change. The member must enrol first.',
                    404
                );
            }

            if ( (string) ( $enrollment->status ?? '' ) !== $status ) {
                $wpdb->last_error = '';
                $updated = $wpdb->update(
                    $enrollment_table,
                    [ 'status' => $status ],
                    [ 'id' => (int) $enrollment->id ],
                    [ '%s' ],
                    [ '%d' ]
                );
                if ( 1 !== $updated || ! empty( $wpdb->last_error ) ) {
                    return $this->fail_transaction( 'enrollment_failed', 'Enrolment status could not be saved.', 500 );
                }
            }

            $commit_error = $this->commit_transaction( 'enrollment_failed', 'Enrolment status could not be committed.' );
            return is_wp_error( $commit_error ) ? $commit_error : true;
        } catch ( Throwable $error ) {
            return $this->exception_transaction_error( 'Enrolment status could not be saved.' );
        }
    }

    /** Published, not archived, and holding a published revision: the only state that takes new enrolments. */
    private function open_for_enrolment( $course ) {
        return 'published' === (string) ( $course->status ?? '' )
            && (int) ( $course->published_revision_id ?? 0 ) > 0;
    }

    /**
     * The locked-unit refusal for ticking one row complete, or null when open.
     *
     * Runs inside the progress transaction on the already locked enrollment
     * row: its decoded ticks are the state the lock is judged against. The
     * published snapshot decides for a published course, the working rows
     * otherwise, through the one progression service.
     *
     * @param int   $course_id Course identifier.
     * @param int   $user_id   Participant identifier.
     * @param int   $syllabus_id Syllabus row being ticked.
     * @param object $enrollment Locked enrollment row.
     * @return WP_Error|null
     */
    private function unit_lock_error_for_progress( $course_id, $user_id, $syllabus_id, $enrollment ) {
        global $wpdb;
        $columns = IARF_LMS_Course_Structure_Schema::units_open_ready() ? 'id,type,status,published_revision_id,units_open' : 'id,type,status,published_revision_id';
        $course  = $wpdb->get_row( $wpdb->prepare( "SELECT {$columns} FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d LIMIT 1", $course_id ), ARRAY_A );
        if ( ! is_array( $course ) ) return null;
        $course_object = (object) $course;
        if ( IARF_LMS_Unit_Progression::viewer_bypasses( $course_object, $user_id ) ) return null;

        $snapshot = null;
        if ( class_exists( 'IARF_LMS_Publication_Service' ) && in_array( (string) ( $course['status'] ?? '' ), [ 'published', 'archived' ], true ) && ! empty( $course['published_revision_id'] ) ) {
            try {
                $read = ( new IARF_LMS_Publication_Service() )->get_published_snapshot( $course_id );
            } catch ( Throwable $error ) {
                $read = null;
            }
            if ( is_array( $read ) && (int) ( $read['course']['id'] ?? 0 ) === $course_id ) $snapshot = $read;
        }

        $ticked = IARF_LMS_Unit_Progression::ticked_ids_from_progress( $enrollment->progress ?? array() );
        if ( null !== $snapshot ) {
            $assess = IARF_LMS_Unit_Progression::assess_for_course( (object) $snapshot['course'], $user_id, $snapshot, null, $ticked, false );
            $rows   = (array) ( $snapshot['syllabus'] ?? array() );
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id,parent_id FROM {$wpdb->prefix}iarf_lms_syllabus WHERE course_id = %d ORDER BY parent_id ASC,sort_order ASC,id ASC",
                $course_id
            ), ARRAY_A );
            if ( ! is_array( $rows ) ) return null;
            $assess = IARF_LMS_Unit_Progression::assess_for_course( $course_object, $user_id, null, null, $ticked, false );
        }
        $lock = IARF_LMS_Unit_Progression::lock_for_row( $assess, $rows, $syllabus_id );
        return null === $lock ? null : IARF_LMS_Unit_Progression::locked_error( $lock, 409 );
    }

    public function update_progress( $course_id, $user_id, $syllabus_id, $completed ) {
        global $wpdb;
        if ( ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return new WP_Error( 'account_pending', 'Your account must be approved before progress can be updated.', [ 'status' => 403 ] );
        }
        // A person the site refuses the course's content marks nothing complete in it. Asked before any write, as for an enrolment.
        $refusal = IARF_LMS_Access_Policy::learner_view_refusal( $course_id, $user_id );
        if ( null !== $refusal ) {
            return $refusal;
        }
        $table = $wpdb->prefix . 'iarf_lms_enrollment';
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return new WP_Error( 'progress_unavailable', 'Progress updates are temporarily unavailable.', [ 'status' => 503 ] );
        }
        $enrollment = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE user_id = %d AND course_id = %d FOR UPDATE", $user_id, $course_id));

        if ( ! $enrollment || ! in_array( $enrollment->status, [ 'active', 'completed' ], true ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error('not_enrolled', 'Not enrolled', ['status' => 403]);
        }

        if ( ! ( new IARF_LMS_Learning_Repository() )->course_has_item( $course_id, $syllabus_id ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'invalid_syllabus_item', 'Syllabus item not found.', [ 'status' => 404 ] );
        }

        // Ticking a locked unit complete is refused; unticking always works.
        if ( $completed ) {
            $locked = $this->unit_lock_error_for_progress( (int) $course_id, (int) $user_id, (int) $syllabus_id, $enrollment );
            if ( $locked ) {
                $wpdb->query( 'ROLLBACK' );
                return $locked;
            }
        }

        $progress = !empty($enrollment->progress) ? json_decode($enrollment->progress, true) : [];
        if (!is_array($progress)) $progress = [];
        
        $newly_completed = false;
        if ($completed) {
            if (!in_array($syllabus_id, $progress)) {
                $progress[] = $syllabus_id;
                $newly_completed = true;
            }
        } else {
            $progress = array_diff($progress, [$syllabus_id]);
        }
        
        $progress = array_values($progress);
        if ( false === $wpdb->update($table, ['progress' => wp_json_encode($progress)], ['id' => $enrollment->id]) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'progress_save_failed', 'Could not save progress.', [ 'status' => 500 ] );
        }

        if ( class_exists( 'IARF_LMS_Learning_Progress_Service' ) ) {
            $normalized = ( new IARF_LMS_Learning_Progress_Service() )->dual_write_manual_progress(
                (array) $enrollment,
                $syllabus_id,
                (bool) $completed
            );
            if ( is_wp_error( $normalized ) ) {
                $wpdb->query( 'ROLLBACK' );
                return $normalized;
            }
        }
        if ( false === $wpdb->query( 'COMMIT' ) ) {
            $wpdb->query( 'ROLLBACK' );
            return new WP_Error( 'progress_save_failed', 'Could not commit progress.', [ 'status' => 500 ] );
        }
        /**
         * Fires after a member marks a course unit complete and the progress is saved. Marking a unit that is already
         * complete does not fire it.
         */
        if ( $newly_completed ) do_action( 'iarf_lms_syllabus_completed', $course_id, $syllabus_id, $user_id );
        do_action( 'iarf_lms_learning_evidence_changed', $course_id, $user_id );

        return $progress;
    }
}
