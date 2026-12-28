<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A person's own open Course Work across their courses, and the work waiting in the courses they grade.
 *
 * Each course is read through the learner's Course Work, so a course the person has left, one that is no longer
 * published, one the site refuses and a unit that is still locked show nothing here either.
 */
final class IARF_LMS_My_Course_Work_Service {
    /** A returned attempt stays in the list for this many days. */
    const RETURNED_DAYS = 14;

    private $course_work;
    private $attempts;

    public function __construct( $course_work = null, $attempts = null ) {
        $this->course_work = $course_work ?: new IARF_LMS_Assessment_Attempt_Service();
        $this->attempts    = $attempts ?: new IARF_LMS_Assessment_Attempt_Repository();
    }

    /** The answer of GET /iarf-lms/v1/me/course-work: the person's open items and the work waiting in their courses. */
    public function for_user( $user_id ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || ! IARF_LMS_Access_Policy::is_network_member( $user_id ) ) {
            return new WP_Error( 'course_work_forbidden', 'An approved Network account is required.', [ 'status' => 403 ] );
        }
        $open = $this->open_work( $user_id );
        if ( is_wp_error( $open ) ) return $open;
        $grading = $this->grading_for_user( $user_id );
        if ( is_wp_error( $grading ) ) return $grading;
        return [
            'items'      => $open['items'],
            'incomplete' => $open['incomplete'],
            'grading'    => $grading,
            'server_now' => gmdate( 'Y-m-d\TH:i:s\Z' ),
        ];
    }

    /**
     * The person's open items, soonest due first. A course that cannot be read leaves its items out and sets
     * `incomplete`, so the rest of the list still stands. A failed database read is an error for the whole list.
     *
     * @return array{items: array<int,array<string,mixed>>, incomplete: bool}|WP_Error
     */
    public function open_work( $user_id ) {
        $course_ids = $this->course_ids_with_coursework( absint( $user_id ) );
        if ( is_wp_error( $course_ids ) ) return $course_ids;
        $items      = [];
        $incomplete = false;
        foreach ( $course_ids as $course_id ) {
            try {
                $work = $this->course_work->course_work( $course_id, $user_id );
            } catch ( Throwable $error ) {
                error_log( 'iarf-network: the open work of course ' . $course_id . ' could not be read: ' . $error->getMessage() );
                $incomplete = true;
                continue;
            }
            if ( is_wp_error( $work ) ) {
                if ( 'assessment_read_failed' === $work->get_error_code() ) return $work;
                // A refusal or a course with no published activities leaves it out quietly; a server error is reported.
                if ( self::is_server_error( $work ) ) {
                    error_log( 'iarf-network: the open work of course ' . $course_id . ' could not be read: ' . $work->get_error_code() );
                    $incomplete = true;
                }
                continue;
            }
            foreach ( (array) $work['groups'] as $entries ) {
                foreach ( (array) $entries as $entry ) {
                    $item = $this->item( (array) $work['course'], (array) $entry );
                    if ( null !== $item ) $items[] = $item;
                }
            }
        }
        usort( $items, static function ( array $left, array $right ): int {
            return self::compare_items( $left, $right );
        } );
        return [ 'items' => $items, 'incomplete' => $incomplete ];
    }

    /**
     * The courses the person manages or staffs and may grade, each with the work waiting there. A course with
     * nothing waiting is left out. The answer names no learner. The instructor stands in for the manager only where a
     * course has none, as in the access policy: an administrator may grade everywhere and would otherwise be shown
     * every course they teach.
     *
     * @return array<int,array<string,mixed>>|WP_Error
     */
    public function grading_for_user( $user_id ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id ) return [];
        $courses = $wpdb->get_results( $wpdb->prepare(
            "SELECT c.* FROM {$wpdb->prefix}iarf_lms_courses c
             WHERE COALESCE(NULLIF(c.manager_user_id,0),c.instructor_id)=%d
                OR EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_course_staff cs
                           WHERE cs.course_id=c.id AND cs.user_id=%d AND cs.status='active')
             ORDER BY c.id ASC",
            $user_id,
            $user_id
        ) );
        if ( '' !== (string) $wpdb->last_error ) return self::read_failed();
        $gradable = [];
        foreach ( (array) $courses as $course ) {
            if ( IARF_LMS_Access_Policy::can_grade_assessments( $course, $user_id ) ) $gradable[ (int) $course->id ] = $course;
        }
        if ( ! $gradable ) return [];
        $waiting = $this->attempts->waiting_for_grading( array_keys( $gradable ) );
        if ( null === $waiting ) return self::read_failed();
        $rows = [];
        foreach ( $gradable as $course_id => $course ) {
            $count = $waiting[ $course_id ] ?? null;
            if ( null === $count || $count['waiting'] < 1 ) continue;
            $rows[] = [
                'course'              => self::course_ref( $course ),
                'waiting'             => $count['waiting'],
                'oldest_submitted_at' => self::utc_iso( $count['oldest_submitted_at'] ),
            ];
        }
        usort( $rows, static function ( array $left, array $right ): int {
            return strcasecmp( $left['course']['title'], $right['course']['title'] ) ?: $left['course']['id'] <=> $right['course']['id'];
        } );
        return $rows;
    }

    /**
     * The courses in which the person is enrolled and that have any activity row, retired rows included: one
     * query, so a site without Course Work pays for nothing more.
     *
     * @return int[]|WP_Error
     */
    private function course_ids_with_coursework( $user_id ) {
        global $wpdb;
        $ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT en.course_id
             FROM {$wpdb->prefix}iarf_lms_enrollment en
             WHERE en.user_id=%d AND en.status IN ('active','completed')
               AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_assessment_placements p WHERE p.course_id=en.course_id)
             ORDER BY en.course_id ASC",
            $user_id
        ) );
        if ( '' !== (string) $wpdb->last_error ) return self::read_failed();
        return array_map( 'intval', (array) $ids );
    }

    /** One open item of a course, or null when the activity is not open work for the person. */
    private function item( array $course, array $entry ) {
        $kind = $this->kind( $entry );
        if ( null === $kind ) return null;
        $attempt = is_array( $entry['attempt'] ?? null ) ? $entry['attempt'] : null;
        return [
            'course'           => $course,
            'placement_id'     => (int) $entry['placement_id'],
            'title'            => (string) $entry['title'],
            'assessment_type'  => (string) $entry['assessment_type'],
            'required'         => (bool) $entry['required'],
            'kind'             => $kind,
            'effective_due_at' => $entry['effective_due_at'],
            'timed'            => (bool) $entry['timed'],
            'attempt_id'       => $attempt ? (int) $attempt['id'] : null,
            'returned_at'      => 'returned' === $kind && $attempt ? $attempt['returned_at'] : null,
        ];
    }

    /**
     * What the person can do with an activity now, or null when it is not open work: a locked unit, future work,
     * work awaiting a grade and closed work are all left out.
     */
    private function kind( array $entry ) {
        if ( null !== ( $entry['lock'] ?? null ) ) return null;
        if ( 'in_progress' === $entry['state'] ) return 'in_progress';
        if ( ! empty( $entry['can_retry'] ) ) return 'retry';
        if ( 'returned' === $entry['state'] && $this->returned_recently( $entry['attempt'] ?? null ) ) return 'returned';
        return 'available' === $entry['state'] ? 'start' : null;
    }

    private function returned_recently( $attempt ) {
        $returned = is_array( $attempt ) ? (string) ( $attempt['returned_at'] ?? '' ) : '';
        return '' !== $returned && strtotime( $returned ) >= time() - self::RETURNED_DAYS * DAY_IN_SECONDS;
    }

    /** Dated items first, soonest first; then the undated ones; ties by course title, then the activity's title. */
    private static function compare_items( array $left, array $right ): int {
        if ( $left['effective_due_at'] !== $right['effective_due_at'] ) {
            if ( null === $left['effective_due_at'] ) return 1;
            if ( null === $right['effective_due_at'] ) return -1;
            return strcmp( (string) $left['effective_due_at'], (string) $right['effective_due_at'] );
        }
        return strcasecmp( (string) $left['course']['title'], (string) $right['course']['title'] )
            ?: strcasecmp( $left['title'], $right['title'] )
            ?: $left['placement_id'] <=> $right['placement_id'];
    }

    /** A server error, or an error with no status, which the REST layer answers as one. */
    private static function is_server_error( $error ): bool {
        $data = $error->get_error_data();
        return ! is_array( $data ) || ! isset( $data['status'] ) || (int) $data['status'] >= 500;
    }

    private static function course_ref( $course ): array {
        return [
            'id'    => (int) $course->id,
            'slug'  => (string) ( $course->slug ?? '' ),
            'title' => (string) ( $course->title ?? '' ),
        ];
    }

    /** A UTC MySQL datetime as RFC 3339 with a Z, or null when there is none. */
    private static function utc_iso( $mysql ) {
        $time = null === $mysql || '' === (string) $mysql ? false : strtotime( (string) $mysql . ' UTC' );
        return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
    }

    private static function read_failed(): WP_Error {
        return new WP_Error( 'assessment_read_failed', 'Course Work could not be read.', [ 'status' => 500 ] );
    }
}
