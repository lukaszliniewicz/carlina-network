<?php
/**
 * Attendance registers of a course's sessions: the list of sessions, one register with its marks, saves that must
 * name the revision they were made from, deletion, and the minutes each participant's total takes from the marks.
 *
 * The controller checks who may take a register before these methods run. They check it again, so no caller can
 * skip the check.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-session-register-store.php';

final class IARF_LMS_Session_Register_Service {
    const MAX_PEOPLE      = 1000;
    const MAX_MARKS       = 1000;
    const DEFAULT_MINUTES = 60;
    const MAX_MINUTES     = 1440;
    const OPEN_LEAD       = 3600;

    /** @var callable(): int */
    private $clock;

    /** @param callable|null $clock Returns the current Unix time. Tests pass a fixed one. */
    public function __construct( $clock = null ) {
        $this->clock = $clock ?: static function () {
            return time();
        };
    }

    /** The course's sessions with their registers, and the figures for the course as a whole. */
    public function list_registers( $course_id, $actor_user_id ) {
        $context = $this->context( $course_id, $actor_user_id );
        if ( is_wp_error( $context ) ) return $context;
        $course = $context['course'];
        $now    = $this->now();

        $registers = $this->registers_by_session( $course_id, $context['plan'] );
        $counts    = $this->counts_by_session( $course_id, $registers );

        return array(
            'published'             => is_array( $context['snapshot'] ),
            'people'                => $this->count_people( $course ),
            'typed_minutes'         => $this->count_typed_minutes( $course ),
            'counts_for_completion' => self::counts_for_completion( $course, $context['snapshot'] ),
            'sessions'              => $this->sessions( $context['plan'], $registers, $counts, $now ),
        );
    }

    /** One session with its register and the people it lists, or session_not_found. */
    public function get_register( $course_id, $session_id, $actor_user_id ) {
        $context = $this->context( $course_id, $actor_user_id );
        if ( is_wp_error( $context ) ) return $context;
        $plan     = $context['plan'][ $session_id ] ?? null;
        $register = $this->register_of( $course_id, $session_id, $context['plan'] );
        if ( ! $plan && ! $register ) return $this->not_found();
        return $this->detail( $context, $session_id, $plan, $register, $this->now() );
    }

    /**
     * Saves the marks of one session. Nothing is stored unless every check passes: the revision the caller read is the
     * current one, the register is open, and every person named is on its list.
     */
    public function save_register( $course_id, $session_id, array $params, $actor_user_id ) {
        global $wpdb;
        $context = $this->context( $course_id, $actor_user_id );
        if ( is_wp_error( $context ) ) return $context;
        $revision = self::int_value( $params['revision'] ?? null );
        if ( null === $revision || $revision < 0 ) return self::invalid( 'revision', 'Give the revision the register was read at.' );
        $marks = $this->marks_input( $params['marks'] ?? null );
        if ( is_wp_error( $marks ) ) return $marks;

        $actor = (int) $actor_user_id;
        $stamp = gmdate( 'Y-m-d H:i:s' );
        $wpdb->query( 'START TRANSACTION' );
        try {
            $this->lock_course( $course_id );
            $register = $this->register_of( $course_id, $session_id, $context['plan'], true );
            $plan     = $context['plan'][ $session_id ] ?? null;
            if ( ! $plan && ! $register ) return $this->rollback( $this->not_found() );

            $current = $register ? (int) $register['revision'] : 0;
            if ( $revision !== $current ) return $this->rollback( $this->changed() );

            $start = $plan ? $plan['start'] : self::utc( $register['session_start'] );
            if ( $this->now() < $start - self::OPEN_LEAD ) return $this->rollback( $this->not_open() );

            $register_id = $register ? (int) $register['id'] : 0;
            $foreign     = $this->foreign_people( $context['course'], $register_id, array_column( $marks, 'user_id' ) );
            if ( $foreign ) return $this->rollback( $this->unknown_person() );

            $before  = $register ? IARF_LMS_Session_Register_Store::marks_of_register( $register_id, true ) : array();
            $planned = $plan ? $plan['minutes'] : ( $register ? (int) $register['planned_minutes'] : self::DEFAULT_MINUTES );
            $writes  = $this->mark_writes( $marks, $before, $planned );
            $typed   = $this->typed_minutes( $course_id, $writes['users'] );
            $title   = $plan ? $plan['title'] : (string) $register['title'];
            $when    = gmdate( 'Y-m-d H:i:s', $start );

            if ( $register ) {
                IARF_LMS_Session_Register_Store::update_register( $register_id, array(
                    'session_id'      => (int) $session_id,
                    'revision'        => $current + 1,
                    'title'           => $title,
                    'session_start'   => $when,
                    'planned_minutes' => $planned,
                    'updated_by'      => $actor,
                    'updated_at'      => $stamp,
                ) );
            } else {
                $register_id = IARF_LMS_Session_Register_Store::insert_register( array(
                    'course_id'       => (int) $course_id,
                    'session_id'      => (int) $session_id,
                    'title'           => $title,
                    'session_start'   => $when,
                    'planned_minutes' => $planned,
                    // The time, so that a register taken again after a deletion never has a number somebody still holds.
                    'revision'        => max( 1, $this->now() ),
                    'taken_by'        => $actor,
                    'updated_by'      => $actor,
                    'created_at'      => $stamp,
                    'updated_at'      => $stamp,
                ) );
            }

            foreach ( $writes['insert'] as $row ) {
                IARF_LMS_Session_Register_Store::insert_mark( $row + array(
                    'register_id'   => $register_id,
                    'course_id'     => (int) $course_id,
                    'typed_minutes' => $typed[ $row['user_id'] ] ?? 0,
                    'updated_at'    => $stamp,
                ) );
            }
            foreach ( $writes['update'] as $mark_id => $row ) {
                IARF_LMS_Session_Register_Store::update_mark( $mark_id, $row + array( 'updated_at' => $stamp ) );
            }
            IARF_LMS_Session_Register_Store::delete_marks( $writes['delete'] );
            $this->refresh_totals( $course_id, $writes['users'], $typed, $stamp );

            $after = IARF_LMS_Session_Register_Store::marks_of_register( $register_id );
            IARF_LMS_Learning_Audit_Service::record(
                'session_register_saved',
                (int) $course_id,
                'session_register',
                (int) $session_id,
                array( 'from' => self::present_count( $before ), 'to' => self::present_count( $after ) ),
                '',
                null,
                null,
                $actor
            );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'The register could not be committed.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'iarf-network: session register save failed: ' . $error->getMessage() );
            return new WP_Error( 'session_register_save_failed', __( 'The register could not be saved. Nothing was stored.', 'iarf-network' ), array( 'status' => 500 ) );
        }

        $this->schedule_completion( $context );
        return $this->get_register( $course_id, $session_id, $actor );
    }

    /**
     * Removes a register and its marks, and works out again the totals of the people it named. Answers with the session
     * as it now stands, or with a null session when the plan no longer holds it.
     */
    public function delete_register( $course_id, $session_id, array $params, $actor_user_id ) {
        global $wpdb;
        $context = $this->context( $course_id, $actor_user_id );
        if ( is_wp_error( $context ) ) return $context;
        $revision = self::int_value( $params['revision'] ?? null );
        if ( null === $revision || $revision < 0 ) return self::invalid( 'revision', 'Give the revision the register was read at.' );

        $actor = (int) $actor_user_id;
        $stamp = gmdate( 'Y-m-d H:i:s' );
        $wpdb->query( 'START TRANSACTION' );
        try {
            $this->lock_course( $course_id );
            $register = $this->register_of( $course_id, $session_id, $context['plan'], true );
            if ( ! $register ) return $this->rollback( $this->not_found() );
            if ( $revision !== (int) $register['revision'] ) return $this->rollback( $this->changed() );

            $register_id = (int) $register['id'];
            $marks       = IARF_LMS_Session_Register_Store::marks_of_register( $register_id, true );
            $typed       = $this->typed_minutes( $course_id, array_keys( $marks ) );
            IARF_LMS_Session_Register_Store::delete_marks_of_register( $register_id );
            IARF_LMS_Session_Register_Store::delete_register( $register_id );
            $this->refresh_totals( $course_id, array_keys( $marks ), $typed, $stamp );
            IARF_LMS_Learning_Audit_Service::record(
                'session_register_deleted',
                (int) $course_id,
                'session_register',
                (int) $session_id,
                array( 'from' => self::present_count( $marks ), 'to' => 0 ),
                '',
                null,
                null,
                $actor
            );
            if ( false === $wpdb->query( 'COMMIT' ) ) throw new RuntimeException( 'The deletion could not be committed.' );
        } catch ( Throwable $error ) {
            $wpdb->query( 'ROLLBACK' );
            error_log( 'iarf-network: session register deletion failed: ' . $error->getMessage() );
            return new WP_Error( 'session_register_delete_failed', __( 'The register could not be deleted. Nothing was changed.', 'iarf-network' ), array( 'status' => 500 ) );
        }

        $this->schedule_completion( $context );
        if ( ! isset( $context['plan'][ $session_id ] ) ) return array( 'session' => null );
        return $this->get_register( $course_id, $session_id, $actor );
    }

    /**
     * The sessions a learner has marks in, for the learning record: session, title, start, present and minutes.
     *
     * @return array<int,array{session_id:int,title:string,start:string,present:bool,minutes:int}>
     */
    public function learner_attendance( $course_id, $user_id ) {
        return IARF_LMS_Session_Register_Store::attendance_of_user( $course_id, $user_id );
    }

    /**
     * Whether the published rules ask for attendance: a published course with a pass/fail profile and an
     * attendance_minutes condition in the completion rules. Only then does a save start the completion job again.
     */
    private static function counts_for_completion( $course, $snapshot ) {
        if ( 'published' !== (string) ( $course->status ?? '' ) ) return false;
        $learning = is_array( $snapshot ) ? (array) ( $snapshot['learning_operations'] ?? array() ) : array();
        $profile  = (array) ( $learning['profile'] ?? array() );
        if ( 'pass_fail' !== (string) ( $profile['progress_mode'] ?? '' ) ) return false;
        return self::has_attendance_rule( (array) ( $learning['completion_rule_set']['rules'] ?? array() ) );
    }

    private static function has_attendance_rule( array $group ) {
        foreach ( (array) ( $group['rules'] ?? array() ) as $rule ) {
            if ( ! is_array( $rule ) ) continue;
            if ( 'attendance_minutes' === ( $rule['type'] ?? '' ) ) return true;
            if ( self::has_attendance_rule( $rule ) ) return true;
        }
        return false;
    }

    /** The course, the published snapshot and the plan's sessions, after the course, feature and permission checks. */
    private function context( $course_id, $actor_user_id ) {
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'course_not_found', 'Course not found.', array( 'status' => 404 ) );
        if ( ! IARF_LMS_Learning_Feature_Gate::enabled( 'learning_rollups', $course_id ) ) {
            return new WP_Error( 'learning_rollups_disabled', 'Learning analytics are not enabled for this item.', array( 'status' => 503 ) );
        }
        if ( ! IARF_LMS_Access_Policy::can_take_register( $course, $actor_user_id ) ) {
            return new WP_Error( 'register_forbidden', __( 'You cannot take attendance in this course.', 'iarf-network' ), array( 'status' => 403 ) );
        }
        $snapshot = ( new IARF_LMS_Published_Snapshot_Reader() )->get( $course_id, false );
        return array( 'course' => $course, 'snapshot' => $snapshot, 'plan' => $this->plan( $snapshot ) );
    }

    /** The dated sessions of the published plan, keyed by id, with the title, start and planned minutes each one has. */
    private function plan( $snapshot ) {
        $rows_by_id = array();
        foreach ( is_array( $snapshot ) ? (array) ( $snapshot['syllabus'] ?? array() ) : array() as $row ) {
            if ( is_array( $row ) ) $rows_by_id[ (int) ( $row['id'] ?? 0 ) ] = $row;
        }
        $plan = array();
        foreach ( IARF_LMS_Published_Snapshot_Reader::leaf_rows( $snapshot ) as $row ) {
            $id        = (int) $row['id'];
            $parent_id = (int) ( $row['parent_id'] ?? 0 );
            // A repeated session's date is named as the series is, as the reminders name it.
            $series = $parent_id > 0 && isset( $rows_by_id[ $parent_id ] ) ? trim( (string) ( $rows_by_id[ $parent_id ]['title'] ?? '' ) ) : '';
            $title  = '' !== $series ? $series : trim( (string) ( $row['title'] ?? '' ) );
            // As long as a register can store it; the plan allows longer ones.
            $title  = mb_substr( $title, 0, 255 );
            $plan[ $id ] = array(
                'id'      => $id,
                'parent'  => $parent_id,
                'title'   => $title,
                'start'   => IARF_LMS_Published_Snapshot_Reader::start_timestamp( $row['start_date'] ?? null ),
                'minutes' => self::planned_minutes( $row['duration_minutes'] ?? null ),
            );
        }
        return $plan;
    }

    private static function planned_minutes( $value ) {
        $minutes = (int) $value;
        if ( $minutes < 1 ) return self::DEFAULT_MINUTES;
        return min( self::MAX_MINUTES, $minutes );
    }

    /** One session as the list and the detail show it. A session the plan no longer holds keeps what its register stored. */
    private function entry( $session_id, ?array $plan, ?array $register, array $counts, $now ) {
        $start   = null !== $plan ? (int) $plan['start'] : self::utc( $register['session_start'] );
        $title   = null !== $plan ? $plan['title'] : (string) $register['title'];
        $minutes = null !== $plan ? (int) $plan['minutes'] : (int) $register['planned_minutes'];
        $opens   = $start - self::OPEN_LEAD;
        return array(
            'session_id' => (int) $session_id,
            'title'      => $title,
            'start'      => self::iso( $start ),
            'minutes'    => $minutes,
            'in_plan'    => null !== $plan,
            'open'       => $now >= $opens,
            'opens_at'   => self::iso( $opens ),
            'taken'      => null !== $register,
            'present'    => (int) ( $counts['present'] ?? 0 ),
            'marked'     => (int) ( $counts['marked'] ?? 0 ),
            'updated_at' => $register ? self::iso( self::utc( $register['updated_at'] ) ) : null,
        );
    }

    private function sessions( array $plan, array $registers, array $counts, $now ) {
        $rows = array();
        foreach ( array_unique( array_merge( array_keys( $plan ), array_keys( $registers ) ) ) as $session_id ) {
            $session  = $plan[ $session_id ] ?? null;
            $register = $registers[ $session_id ] ?? null;
            $start    = null !== $session ? (int) $session['start'] : self::utc( $register['session_start'] );
            $rows[]   = array( $start, (int) $session_id, $this->entry( $session_id, $session, $register, $counts[ $session_id ] ?? array(), $now ) );
        }
        usort( $rows, static function ( $left, $right ) {
            return array( $left[0], $left[1] ) <=> array( $right[0], $right[1] );
        } );
        return array_map( static function ( $row ) {
            return $row[2];
        }, $rows );
    }

    /** The detail of one session: its entry, the revision, who took and last changed it, and the people it lists. */
    private function detail( array $context, $session_id, ?array $plan, ?array $register, $now ) {
        $course = $context['course'];
        $start  = null !== $plan ? (int) $plan['start'] : self::utc( $register['session_start'] );
        $marks  = $register ? IARF_LMS_Session_Register_Store::marks_of_register( (int) $register['id'] ) : array();
        $entry  = $this->entry( $session_id, $plan, $register, array(
            'present' => self::present_count( $marks ),
            'marked'  => count( $marks ),
        ), $now );
        $people = $this->people( $course, $register ? (int) $register['id'] : 0, $marks, $start );
        $names  = IARF_LMS_Session_Register_Store::display_names(
            $register ? array( (int) $register['taken_by'], (int) $register['updated_by'] ) : array()
        );
        return array(
            'session'               => $entry,
            'revision'              => $register ? (int) $register['revision'] : 0,
            'taken_by'              => $register ? ( $names[ (int) $register['taken_by'] ] ?? null ) : null,
            'updated_by'            => $register ? ( $names[ (int) $register['updated_by'] ] ?? null ) : null,
            'complete'              => $people['complete'],
            'typed_minutes'         => $this->count_typed_minutes( $course ),
            'counts_for_completion' => self::counts_for_completion( $course, $context['snapshot'] ),
            'people'                => $people['people'],
        );
    }

    /**
     * The people a register lists: everyone enrolled now (active or completed) except the course's manager and active
     * staff, and everyone with a mark in the register whatever their status. By display name, at most MAX_PEOPLE.
     *
     * @return array{people:array<int,array>,complete:bool}
     */
    private function people( $course, $register_id, array $marks, $start ) {
        global $wpdb;
        $enrolled = $wpdb->get_results( $wpdb->prepare(
            "SELECT e.user_id, e.date_enrolled, e.status, u.display_name
             FROM {$wpdb->prefix}iarf_lms_enrollment e
             INNER JOIN {$wpdb->users} u ON u.ID = e.user_id
             WHERE " . $this->enrolled_sql( $course ) . "
             ORDER BY u.display_name ASC, e.user_id ASC LIMIT %d",
            self::MAX_PEOPLE + 1
        ), ARRAY_A );
        IARF_LMS_Session_Register_Store::read_checked();

        // Everyone with a mark in this register is listed whatever their status now, so they can be unmarked and seen.
        $marked = $register_id ? $wpdb->get_results( $wpdb->prepare(
            "SELECT m.user_id, e.date_enrolled, e.status, u.display_name
             FROM " . IARF_LMS_Session_Register_Store::marks_table() . " m
             LEFT JOIN {$wpdb->prefix}iarf_lms_enrollment e ON e.course_id = m.course_id AND e.user_id = m.user_id
             LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id
             WHERE m.register_id = %d",
            $register_id
        ), ARRAY_A ) : array();
        IARF_LMS_Session_Register_Store::read_checked();

        $found = array();
        foreach ( array_merge( (array) $enrolled, (array) $marked ) as $row ) {
            $user_id = (int) $row['user_id'];
            if ( ! isset( $found[ $user_id ] ) ) $found[ $user_id ] = $row;
        }
        $complete = count( $found ) <= self::MAX_PEOPLE;
        // As the database orders them: neither capitals nor accents move a name.
        uasort( $found, static function ( $left, $right ) {
            return array( strtolower( remove_accents( (string) $left['display_name'] ) ), (int) $left['user_id'] )
                <=> array( strtolower( remove_accents( (string) $right['display_name'] ) ), (int) $right['user_id'] );
        } );
        $found = array_slice( $found, 0, self::MAX_PEOPLE, true );

        $user_ids = array_keys( $found );
        if ( $user_ids && function_exists( 'cache_users' ) ) cache_users( $user_ids );

        $people = array();
        foreach ( $found as $user_id => $row ) {
            $mark = $marks[ $user_id ] ?? null;
            $date = $row['date_enrolled'] ?? null;
            $people[] = array(
                'user_id'      => $user_id,
                'name'         => (string) ( $row['display_name'] ?? '' ),
                'avatar_url'   => function_exists( 'get_avatar_url' ) ? (string) get_avatar_url( $user_id ) : '',
                'joined_later' => is_string( $date ) && '' !== $date && self::utc( $date ) > $start,
                'left'         => ! in_array( (string) ( $row['status'] ?? '' ), array( 'active', 'completed' ), true ),
                'present'      => null === $mark ? null : $mark['present'],
                'minutes'      => null !== $mark && $mark['present'] ? $mark['minutes'] : 0,
            );
        }
        return array( 'people' => $people, 'complete' => $complete );
    }

    /** SQL for "enrolled now" on the list: active or completed, without the manager and active staff. */
    private function enrolled_sql( $course ) {
        $course_id = (int) $course->id;
        return "e.course_id = {$course_id} AND e.status IN ('active','completed') AND "
            . IARF_LMS_Learning_Repository::learner_exclusion_sql( $course_id, 'e.user_id', (int) ( $course->manager_user_id ?? 0 ) );
    }

    private function count_people( $course ) {
        global $wpdb;
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_enrollment e WHERE " . $this->enrolled_sql( $course ) );
        IARF_LMS_Session_Register_Store::read_checked();
        return $count;
    }

    /** People enrolled now with minutes typed by hand (more than zero) and no mark in this course. */
    private function count_typed_minutes( $course ) {
        global $wpdb;
        $without_marks = IARF_LMS_Session_Register_Store::available()
            ? 'AND NOT EXISTS (SELECT 1 FROM ' . IARF_LMS_Session_Register_Store::marks_table() . ' m WHERE m.course_id = e.course_id AND m.user_id = e.user_id)'
            : '';
        $count = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_participant_rollups r
             INNER JOIN {$wpdb->prefix}iarf_lms_enrollment e ON e.id = r.enrollment_id
             WHERE " . $this->enrolled_sql( $course ) . " AND r.live_minutes_attended > 0 {$without_marks}"
        );
        IARF_LMS_Session_Register_Store::read_checked();
        return $count;
    }

    /** The user ids among those given that are not on this register's list. */
    private function foreign_people( $course, $register_id, array $user_ids ) {
        global $wpdb;
        $user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
        if ( ! $user_ids ) return array();
        $placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
        $listed = $wpdb->get_col( $wpdb->prepare(
            "SELECT e.user_id FROM {$wpdb->prefix}iarf_lms_enrollment e WHERE " . $this->enrolled_sql( $course ) . " AND e.user_id IN ({$placeholders})",
            $user_ids
        ) );
        IARF_LMS_Session_Register_Store::read_checked();
        $listed = array_merge( array_map( 'intval', (array) $listed ), $register_id ? IARF_LMS_Session_Register_Store::marked_user_ids( $register_id, $user_ids ) : array() );
        return array_values( array_diff( $user_ids, $listed ) );
    }

    /**
     * Checks the marks as sent and returns them normalised: each user id once, present true, false or null, and minutes
     * as sent (null when the planned length applies). Minutes count only for a person who was present.
     */
    private function marks_input( $raw ) {
        if ( ! is_array( $raw ) || count( $raw ) < 1 || count( $raw ) > self::MAX_MARKS ) {
            return self::invalid( 'marks', 'Send between 1 and 1,000 marks.' );
        }
        $seen  = array();
        $marks = array();
        foreach ( $raw as $item ) {
            if ( ! is_array( $item ) ) return self::invalid( 'marks', 'Each mark must be an object.' );
            $user_id = self::int_value( $item['user_id'] ?? null );
            if ( null === $user_id || $user_id < 1 ) return self::invalid( 'marks', 'Each mark needs a user id.' );
            if ( isset( $seen[ $user_id ] ) ) {
                return new WP_Error( 'register_duplicate_person', 'A person is named twice in this register.', array( 'status' => 400 ) );
            }
            $seen[ $user_id ] = true;

            // A missing present would read as "take the mark away", so it has to be sent, as true, false or null.
            if ( ! array_key_exists( 'present', $item ) ) return self::invalid( 'present', 'Each mark needs present: true, false or null.' );
            $present = $item['present'];
            if ( null !== $present && ! is_bool( $present ) ) return self::invalid( 'present', 'Present must be true, false or null.' );

            $raw_minutes = $item['minutes'] ?? null;
            $minutes     = null === $raw_minutes ? null : self::int_value( $raw_minutes );
            if ( null !== $raw_minutes && null === $minutes ) return self::invalid( 'minutes', 'Minutes must be a whole number.' );
            // Minutes count only for a person who was present, so they are checked for that person alone.
            if ( true === $present && null !== $minutes && ( $minutes < 1 || $minutes > self::MAX_MINUTES ) ) {
                return self::invalid( 'minutes', 'Minutes must be from 1 to 1440 for a person who was present.' );
            }
            $marks[] = array( 'user_id' => $user_id, 'present' => $present, 'minutes' => $minutes );
        }
        return $marks;
    }

    /**
     * The changes the marks make against the stored ones. A mark that is null takes the person's mark away. A mark that
     * does not change is not written again.
     *
     * @return array{insert:array<int,array>,update:array<int,array>,delete:array<int,int>,users:array<int,int>}
     */
    private function mark_writes( array $marks, array $before, $planned ) {
        $writes = array( 'insert' => array(), 'update' => array(), 'delete' => array(), 'users' => array() );
        foreach ( $marks as $mark ) {
            $user_id = $mark['user_id'];
            $stored  = $before[ $user_id ] ?? null;
            if ( null === $mark['present'] ) {
                if ( null === $stored ) continue;
                $writes['delete'][] = $stored['id'];
                $writes['users'][]  = $user_id;
                continue;
            }
            $present = (bool) $mark['present'];
            $minutes = $present ? ( $mark['minutes'] ?? (int) $planned ) : 0;
            if ( null === $stored ) {
                $writes['insert'][] = array( 'user_id' => $user_id, 'present' => (int) $present, 'minutes' => (int) $minutes );
                $writes['users'][]  = $user_id;
            } elseif ( $stored['present'] !== $present || $stored['minutes'] !== (int) $minutes ) {
                $writes['update'][ $stored['id'] ] = array( 'present' => (int) $present, 'minutes' => (int) $minutes );
                $writes['users'][]                 = $user_id;
            }
        }
        $writes['users'] = array_values( array_unique( array_map( 'intval', $writes['users'] ) ) );
        return $writes;
    }

    /**
     * The total typed by hand that each of the given people had before their first mark in this course. While somebody
     * has marks, each of them carries it; without marks it is the total itself.
     *
     * @return array<int,int> User id to minutes.
     */
    private function typed_minutes( $course_id, array $user_ids ) {
        $marks       = IARF_LMS_Session_Register_Store::marks_by_user( $course_id, $user_ids );
        $enrollments = IARF_LMS_Session_Register_Store::enrollments_of_users( $course_id, $user_ids );
        $stored      = IARF_LMS_Session_Register_Store::live_minutes_of_enrollments( array_column( $enrollments, 'id' ) );
        $typed       = array();
        foreach ( $enrollments as $user_id => $enrollment ) {
            $typed[ $user_id ] = isset( $marks[ $user_id ] ) ? $marks[ $user_id ]['typed'] : ( $stored[ $enrollment['id'] ] ?? 0 );
        }
        return $typed;
    }

    /**
     * Brings the totals of the given people up to the minutes of their present marks in this course. A person whose last
     * mark is gone gets back the total typed by hand before the first one, or 0. A rollup row is made for a person who
     * has none yet.
     *
     * @param array<int,int> $typed The answer of typed_minutes() from before the marks changed.
     */
    private function refresh_totals( $course_id, array $user_ids, array $typed, $stamp ) {
        $user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
        if ( ! $user_ids ) return;
        $enrollments = IARF_LMS_Session_Register_Store::enrollments_of_users( $course_id, $user_ids );
        if ( ! $enrollments ) return;

        $stored   = IARF_LMS_Session_Register_Store::live_minutes_of_enrollments( array_column( $enrollments, 'id' ) );
        $marks    = IARF_LMS_Session_Register_Store::marks_by_user( $course_id, $user_ids );
        $learning = new IARF_LMS_Learning_Repository();

        $changes = array();
        foreach ( $enrollments as $user_id => $enrollment ) {
            $enrollment_id = $enrollment['id'];
            if ( ! array_key_exists( $enrollment_id, $stored ) ) {
                $ensured = $learning->ensure_rollup( $enrollment );
                if ( is_wp_error( $ensured ) ) throw new RuntimeException( $ensured->get_error_message() );
                $stored[ $enrollment_id ] = 0;
            }
            $total = isset( $marks[ $user_id ] ) ? $marks[ $user_id ]['minutes'] : (int) ( $typed[ $user_id ] ?? 0 );
            if ( $total !== $stored[ $enrollment_id ] ) $changes[ $enrollment_id ] = $total;
        }
        IARF_LMS_Session_Register_Store::set_live_minutes( $changes, $stamp );
    }

    /** The register of one session, or null. The course is locked before this is asked for a write. */
    private function register_of( $course_id, $session_id, array $plan, $lock = false ) {
        $register = IARF_LMS_Session_Register_Store::register_for_session( $course_id, $session_id, $lock );
        if ( $register || ! isset( $plan[ $session_id ] ) ) return $register;
        return $this->registers_by_session( $course_id, $plan )[ (int) $session_id ] ?? null;
    }

    /**
     * The registers of a course by session. A session that was split into dates, or deleted and added again, has a new id
     * in the plan: it takes over the register left outside the plan with the same start, if that was taken for the
     * session it is now a date of or has the same title. So nobody is asked to take it a second time and its minutes do
     * not count twice. The next save stores the new id.
     */
    private function registers_by_session( $course_id, array $plan ) {
        $registers = array();
        foreach ( IARF_LMS_Session_Register_Store::registers_of_course( $course_id ) as $row ) {
            $registers[ (int) $row['session_id'] ] = $row;
        }
        foreach ( array_diff_key( $plan, $registers ) as $session_id => $session ) {
            $same = array();
            foreach ( array_diff_key( $registers, $plan ) as $old_id => $row ) {
                if ( self::utc( $row['session_start'] ) !== $session['start'] ) continue;
                if ( $old_id === $session['parent'] || (string) $row['title'] === $session['title'] ) $same[] = $old_id;
            }
            if ( 1 !== count( $same ) ) continue;
            $registers[ $session_id ] = $registers[ $same[0] ];
            unset( $registers[ $same[0] ] );
        }
        return $registers;
    }

    /** Present and marked counts per session, from the counts of each register. */
    private function counts_by_session( $course_id, array $registers ) {
        $by_register = IARF_LMS_Session_Register_Store::counts_by_register( $course_id );
        $counts      = array();
        foreach ( $registers as $session_id => $register ) {
            $counts[ $session_id ] = $by_register[ (int) $register['id'] ] ?? array( 'present' => 0, 'marked' => 0 );
        }
        return $counts;
    }

    private function lock_course( $course_id ) {
        global $wpdb;
        $locked = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}iarf_lms_courses WHERE id = %d FOR UPDATE",
            (int) $course_id
        ) );
        IARF_LMS_Session_Register_Store::read_checked();
        if ( null === $locked ) throw new RuntimeException( 'The course could not be locked.' );
    }

    private function schedule_completion( array $context ) {
        if ( self::counts_for_completion( $context['course'], $context['snapshot'] ) ) IARF_LMS_Completion_Rule_Service::schedule_course_recalculation( (int) $context['course']->id );
    }

    private function rollback( WP_Error $error ) {
        global $wpdb;
        $wpdb->query( 'ROLLBACK' );
        return $error;
    }

    private function now() {
        return (int) call_user_func( $this->clock );
    }

    private static function present_count( array $marks ) {
        $count = 0;
        foreach ( $marks as $mark ) {
            if ( ! empty( $mark['present'] ) ) $count++;
        }
        return $count;
    }

    private static function int_value( $value ) {
        if ( is_int( $value ) ) return $value;
        if ( is_string( $value ) && preg_match( '/^\d+$/', $value ) ) return (int) $value;
        return null;
    }

    private static function utc( $value ) {
        $time = strtotime( (string) $value . ' UTC' );
        return false === $time ? 0 : $time;
    }

    private static function iso( $timestamp ) {
        return gmdate( 'Y-m-d\TH:i:s\Z', (int) $timestamp );
    }

    private static function invalid( $param, $message ) {
        return new WP_Error( 'rest_invalid_param', $message, array( 'status' => 400, 'params' => array( $param => $message ) ) );
    }

    private function not_found() {
        return new WP_Error( 'session_not_found', 'Session not found.', array( 'status' => 404 ) );
    }

    private function changed() {
        return new WP_Error( 'register_changed', __( 'Somebody else saved this register in the meantime. Load it again to see their version.', 'iarf-network' ), array( 'status' => 409 ) );
    }

    private function not_open() {
        return new WP_Error( 'register_not_open', __( 'This register opens one hour before the session starts.', 'iarf-network' ), array( 'status' => 409 ) );
    }

    private function unknown_person() {
        return new WP_Error( 'register_unknown_person', __( 'Somebody on this list is no longer in the course. Load the register again.', 'iarf-network' ), array( 'status' => 400 ) );
    }
}
