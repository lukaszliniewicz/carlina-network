<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Notices about coursework: work due within a day, a result for the learner, and work waiting for those who grade.
 *
 * An hourly job finds the people there may be something to tell and queues one action for each. The action reads
 * that person's work again just before it sends, so nobody hears of work they have handed in or can no longer
 * open. The delivery ledger lets every notice out once per person and channel.
 */
final class IARF_LMS_Course_Work_Notification_Service {
    public const HOURLY_HOOK  = 'iarf_lms_course_work_notices';
    public const DUE_HOOK     = 'iarf_lms_course_work_due_notice';
    public const RESULT_HOOK  = 'iarf_lms_course_work_result_notice';
    public const GRADING_HOOK = 'iarf_lms_course_work_grading_notice';

    private const DUE_SOURCE     = 'coursework_due';
    private const RESULT_SOURCE  = 'coursework_result';
    private const GRADING_SOURCE = 'coursework_to_grade';

    /** The learner hears once about everything that happens to a result within this time. */
    private const RESULT_WAIT = 10 * MINUTE_IN_SECONDS;
    /** The daily notice to graders goes out from this hour, by the site's clock. */
    private const GRADING_HOUR = 8;
    /** The day and the time of the last daily notice to graders. */
    private const GRADING_RUN = 'iarf_lms_course_work_grading_run';
    /** Failed deliveries of one notice after which the hourly job stops asking for it. */
    private const MAXIMUM_ATTEMPTS = 5;
    /** The attempt statuses a learner is told about. */
    private const RESULTS = [ 'graded', 'returned', 'reopened' ];

    private $course_work;
    private $attempts;
    private $my_work;

    public function __construct( $course_work = null, $attempts = null, $my_work = null ) {
        $this->course_work = $course_work ?: new IARF_LMS_Assessment_Attempt_Service();
        $this->attempts    = $attempts ?: new IARF_LMS_Assessment_Attempt_Repository();
        $this->my_work     = $my_work ?: new IARF_LMS_My_Course_Work_Service( $this->course_work, $this->attempts );
    }

    public static function register_hooks() {
        add_action( 'init', [ __CLASS__, 'ensure_schedule' ] );
        add_action( self::HOURLY_HOOK, [ __CLASS__, 'run_hourly' ] );
        add_action( self::DUE_HOOK, [ __CLASS__, 'run_due' ], 10, 3 );
        add_action( self::RESULT_HOOK, [ __CLASS__, 'run_result' ], 10, 4 );
        add_action( self::GRADING_HOOK, [ __CLASS__, 'run_to_grade' ], 10, 3 );
        add_action( 'iarf_lms_assessment_result_changed', [ __CLASS__, 'queue_result' ], 10, 2 );
    }

    public static function ensure_schedule() {
        if ( ! wp_next_scheduled( self::HOURLY_HOOK ) ) wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOURLY_HOOK );
    }

    public static function run_hourly() {
        $service = new self();
        $service->queue_due( time() );
        $service->queue_to_grade( time() );
    }

    public static function run_due( $course_id, $user_id, $try = 0 ) {
        $sent = ( new self() )->send_due( (int) $course_id, (int) $user_id, time() );
        if ( ! $sent ) iarf_notification_schedule_retry( self::DUE_HOOK, [ (int) $course_id, (int) $user_id, (int) $try + 1 ], (int) $try );
    }

    public static function run_result( $course_id, $attempt_id, $try = 0, $source_id = 0 ) {
        $source_id = (int) $source_id;
        $sent = ( new self() )->send_result( (int) $course_id, (int) $attempt_id, $source_id );
        if ( ! $sent ) iarf_notification_schedule_retry( self::RESULT_HOOK, [ (int) $course_id, (int) $attempt_id, (int) $try + 1, $source_id ], (int) $try );
    }

    public static function run_to_grade( $user_id, $day, $try = 0 ) {
        $sent = ( new self() )->send_to_grade( (int) $user_id, (string) $day );
        if ( ! $sent ) iarf_notification_schedule_retry( self::GRADING_HOOK, [ (int) $user_id, (string) $day, (int) $try + 1 ], (int) $try );
    }

    /** A grade was finalised, or an attempt returned or reopened. What follows within the wait joins the same notice. */
    public static function queue_result( $course_id, $attempt_id ) {
        iarf_notification_schedule_action( self::RESULT_HOOK, [ (int) $course_id, (int) $attempt_id, 0, 0 ], self::RESULT_WAIT );
        ( new self() )->skip_reminder_when_reopened( (int) $course_id, (int) $attempt_id );
    }

    /** Queues a reminder for everybody with work that is due within a day and that they have not been told about. */
    public function queue_due( int $now ): void {
        global $wpdb;
        $course_ids = array_map( 'intval', (array) $wpdb->get_col(
            "SELECT c.id FROM {$wpdb->prefix}iarf_lms_courses c
             WHERE c.status='published' AND c.published_revision_id>0
               AND EXISTS (SELECT 1 FROM {$wpdb->prefix}iarf_lms_assessment_placements p WHERE p.course_id=c.id)
             ORDER BY c.id ASC"
        ) );
        $reader = new IARF_LMS_Published_Snapshot_Reader();
        foreach ( array_chunk( $course_ids, 50 ) as $ids ) {
            foreach ( $reader->get_many( $ids ) as $course_id => $snapshot ) {
                if ( ! is_array( $snapshot ) || 'suppress' === IARF_LMS_Publication_Notification_Policy::from_snapshot( $snapshot )['reminders'] ) continue;
                foreach ( $this->people_to_remind( (int) $course_id, self::placements_due( $snapshot, $now ), $now ) as $user_id ) {
                    iarf_notification_schedule_action( self::DUE_HOOK, [ (int) $course_id, $user_id, 0 ] );
                }
            }
        }
    }

    /** Reminds one learner of the work in one course that is due within a day. False when a delivery failed. */
    public function send_due( int $course_id, int $user_id, int $now ): bool {
        if ( 'active' !== IARF_LMS_Access_Policy::enrollment_status( $course_id, $user_id ) ) return true;
        if ( 'suppress' === IARF_LMS_Publication_Notification_Policy::for_course( $course_id )['reminders'] ) return true;
        $work = $this->course_work->course_work( $course_id, $user_id );
        if ( is_wp_error( $work ) ) return ! self::is_server_error( $work );
        $sent = true;
        foreach ( array_merge( ...array_values( (array) $work['groups'] ) ) as $entry ) {
            $due = self::reminder_due( $entry, $now );
            if ( null === $due ) continue;
            $messages = $this->in_locale( $user_id, static fn(): array => IARF_LMS_Course_Work_Notice_Text::due( $work['course'], $entry, $due, $user_id ) );
            $messages['in_app'] = self::bell( 'coursework_due', $course_id, (int) $entry['placement_id'] );
            $sent = $this->deliver( self::DUE_SOURCE, self::due_id( (int) $entry['placement_id'], $due ), $user_id, $this->for_course( $messages, $course_id, $user_id ) ) && $sent;
        }
        return $sent;
    }

    /**
     * Tells the learner where a result stands now. A retry passes the notice it belongs to, so that a change in the
     * meantime does not send the channels that worked a second time. False when a delivery failed.
     */
    public function send_result( int $course_id, int $attempt_id, int &$source_id ): bool {
        global $wpdb;
        $attempt = $this->attempts->get( $course_id, $attempt_id );
        if ( ! $attempt ) return '' === (string) $wpdb->last_error;
        $status = (string) $attempt['status'];
        // Work opened again whose new deadline has passed is about to be handed in: there is nothing left to do.
        if ( ! in_array( $status, self::RESULTS, true ) || IARF_LMS_Assessment_Attempt_Service::attempt_expired( $attempt ) ) return true;
        $user_id = (int) $attempt['user_id'];
        $context = $this->course_work->published_context( $course_id, $user_id );
        if ( is_wp_error( $context ) ) return ! self::is_server_error( $context );
        if ( ! $source_id ) $source_id = self::identity( $attempt_id . '|' . $status . '|' . (int) $attempt['attempt_revision'] );

        $course   = [ 'id' => $course_id, 'slug' => (string) $context['course']['slug'], 'title' => $context['published_title'] ];
        $messages = $this->in_locale( $user_id, static fn(): array => IARF_LMS_Course_Work_Notice_Text::result( $course, $attempt, $user_id ) );
        $messages['in_app'] = self::bell( 'coursework_' . $status, $course_id, $attempt_id );
        return $this->deliver( self::RESULT_SOURCE, $source_id, $user_id, $this->for_course( $messages, $course_id, $user_id ) );
    }

    /** The notice of a reopening names its deadline. Where that is within a day, a reminder would say the same again. */
    private function skip_reminder_when_reopened( int $course_id, int $attempt_id ): void {
        $attempt  = $this->attempts->get( $course_id, $attempt_id );
        $deadline = $attempt && 'reopened' === $attempt['status'] ? self::timestamp( $attempt['server_deadline_at'] ) : null;
        if ( ! self::is_soon( $deadline, time() ) ) return;
        $user_id = (int) $attempt['user_id'];
        $due_id  = self::due_id( (int) $attempt['assessment_placement_id'], (int) $deadline );
        foreach ( [ 'email', 'push', 'in_app' ] as $channel ) {
            if ( true !== iarf_notification_claim_delivery( self::DUE_SOURCE, $due_id, $user_id, $channel ) ) continue;
            iarf_notification_finish_delivery( self::DUE_SOURCE, $due_id, $user_id, $channel, true, 'told_when_reopened', 'skipped' );
        }
    }

    /**
     * Once a day, from the morning on, queues a notice for everybody who grades a course in which something was
     * handed in since the last one; the first time, for all that is waiting. A failed read is not a day without
     * work: nothing is noted, and the next hour asks again.
     */
    public function queue_to_grade( int $now ): void {
        global $wpdb;
        $local = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() );
        $day   = $local->format( 'Y-m-d' );
        $last  = (array) get_option( self::GRADING_RUN, [] );
        if ( (int) $local->format( 'G' ) < self::GRADING_HOUR || $day === ( $last['day'] ?? '' ) ) return;
        $course_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT DISTINCT course_id FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE status IN ('submitted','needs_grading') AND submitted_at>%s AND submitted_at<=%s",
            gmdate( 'Y-m-d H:i:s', (int) ( $last['at'] ?? 0 ) ),
            gmdate( 'Y-m-d H:i:s', $now )
        ) );
        if ( '' !== (string) $wpdb->last_error ) return;
        $graders = [];
        foreach ( (array) $course_ids as $course_id ) {
            $of_course = $this->graders_to_tell( (int) $course_id );
            if ( null === $of_course ) return;
            $graders = array_merge( $graders, $of_course );
        }
        foreach ( array_unique( $graders ) as $user_id ) iarf_notification_schedule_action( self::GRADING_HOOK, [ $user_id, $day, 0 ] );
        update_option( self::GRADING_RUN, [ 'day' => $day, 'at' => $now ], false );
    }

    /** Tells one grader how much work is waiting in the courses whose notices they receive. False when a delivery failed. */
    public function send_to_grade( int $user_id, string $day ): bool {
        $rows = $this->my_work->grading_for_user( $user_id );
        if ( is_wp_error( $rows ) ) return false;
        $mine = [];
        foreach ( $rows as $row ) {
            $graders = $this->graders_to_tell( (int) $row['course']['id'] );
            if ( null === $graders ) return false;
            if ( in_array( $user_id, $graders, true ) ) $mine[] = $row;
        }
        $rows = $mine;
        if ( ! $rows ) return true;
        $by_mail  = array_values( array_filter( $rows, fn( array $row ): bool => ! $this->course_mail_is_off( (int) $row['course']['id'], $user_id ) ) );
        $messages = $this->in_locale( $user_id, static fn(): array => [
            'email' => $by_mail ? IARF_LMS_Course_Work_Notice_Text::to_grade( $by_mail )['email'] : null,
            'push'  => IARF_LMS_Course_Work_Notice_Text::to_grade( $rows )['push'],
        ] );
        $messages['in_app'] = self::bell( 'coursework_to_grade', 1 === count( $rows ) ? (int) $rows[0]['course']['id'] : 0, count( $rows ) );
        return $this->deliver( self::GRADING_SOURCE, self::identity( $day ), $user_id, array_filter( $messages ) );
    }

    /** The placements of a published version that are open and due within a day: placement number to UTC due date. */
    private static function placements_due( array $snapshot, int $now ): array {
        $due = [];
        foreach ( (array) ( $snapshot['learning_operations']['placements'] ?? [] ) as $placement ) {
            if ( ! is_array( $placement ) || ! self::is_soon( self::timestamp( $placement['due_at'] ?? '' ), $now ) ) continue;
            if ( self::timestamp( $placement['available_at'] ?? '' ) > $now ) continue;
            $due[ (int) $placement['id'] ] = (int) self::timestamp( $placement['due_at'] );
        }
        return $due;
    }

    /**
     * The learners of a course who have something due and have not been told. What they have handed in, whether they
     * were told and which notices they want is read for the whole course at once; the rest is asked when it is sent.
     *
     * @param array<int,int> $placements Placement number to due time.
     * @return int[]
     */
    private function people_to_remind( int $course_id, array $placements, int $now ): array {
        global $wpdb;
        $attempts = $wpdb->get_results( $wpdb->prepare(
            "SELECT user_id,assessment_placement_id,status,server_deadline_at FROM {$wpdb->prefix}iarf_lms_assessment_attempts
             WHERE course_id=%d AND status<>'voided'",
            $course_id
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) return [];
        $begun = [];
        $open  = [];
        foreach ( (array) $attempts as $attempt ) {
            $user_id      = (int) $attempt['user_id'];
            $placement_id = (int) $attempt['assessment_placement_id'];
            $begun[ $placement_id ][ $user_id ] = true;
            $deadline = self::timestamp( $attempt['server_deadline_at'] );
            if ( in_array( $attempt['status'], [ 'in_progress', 'reopened' ], true ) && self::is_soon( $deadline, $now ) ) $open[ $user_id ][] = self::due_id( $placement_id, (int) $deadline );
        }
        if ( ! $placements && ! $open ) return [];

        $learners = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
            "SELECT user_id FROM {$wpdb->prefix}iarf_lms_enrollment WHERE course_id=%d AND status='active'",
            $course_id
        ) ) );
        $notices = [];
        foreach ( $learners as $user_id ) {
            $ids = $open[ $user_id ] ?? [];
            foreach ( $placements as $placement_id => $due ) if ( empty( $begun[ $placement_id ][ $user_id ] ) ) $ids[] = self::due_id( $placement_id, $due );
            if ( $ids ) $notices[ $user_id ] = $ids;
        }
        if ( ! $notices ) return [];
        $told = $this->told( array_values( array_unique( array_merge( ...array_values( $notices ) ) ) ) );
        if ( null === $told ) return [];
        update_meta_cache( 'user', array_keys( $notices ) );
        return array_values( array_filter( array_keys( $notices ), fn( int $user_id ): bool =>
            (bool) array_diff( $notices[ $user_id ], $told[ $user_id ] ?? [] ) && $this->can_be_reached( $user_id, $course_id )
        ) );
    }

    /**
     * Who has been told about which due dates, or has failed to be reached too often. Null when the read failed.
     *
     * @param int[] $source_ids
     * @return array<int,int[]>|null
     */
    private function told( array $source_ids ): ?array {
        global $wpdb;
        $placeholders = implode( ',', array_fill( 0, count( $source_ids ), '%d' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT recipient_id,source_id FROM ' . iarf_notification_delivery_table() . "
             WHERE source_type=%s AND (status IN ('sent','skipped') OR (status='failed' AND attempts>=%d)) AND source_id IN ({$placeholders})",
            self::DUE_SOURCE,
            self::MAXIMUM_ATTEMPTS,
            ...$source_ids
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) return null;
        $told = [];
        foreach ( (array) $rows as $row ) $told[ (int) $row['recipient_id'] ][] = (int) $row['source_id'];
        return $told;
    }

    /**
     * When the learner is to be reminded of an entry of their course work: the time it is due, or null when it is not
     * due within a day, is locked or not open yet, was handed in before, or runs against a time limit.
     */
    private static function reminder_due( array $entry, int $now ): ?int {
        $waiting = 'in_progress' === $entry['state'] || ( 'available' === $entry['state'] && 0 === (int) $entry['attempts_used'] );
        if ( ! $waiting || $entry['timed'] || null !== $entry['lock'] ) return null;
        $due = self::timestamp( $entry['effective_due_at'] ?? '' );
        if ( ! self::is_soon( $due, $now ) ) return null;
        return iarf_reminder_is_suppressed_by_recovery( gmdate( 'Y-m-d H:i:s', (int) $due - DAY_IN_SECONDS ) ) ? null : $due;
    }

    /**
     * Those who may grade a course and receive its notices: the staff for whom they are switched on, and its manager,
     * or the instructor where it has none, unless they are switched off for that person too. Null when a read failed.
     *
     * @return int[]|null
     */
    private function graders_to_tell( int $course_id ): ?array {
        global $wpdb;
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return '' === (string) $wpdb->last_error ? [] : null;
        $staff = $wpdb->get_results( $wpdb->prepare(
            "SELECT user_id,receive_notifications FROM {$wpdb->prefix}iarf_lms_course_staff WHERE course_id=%d AND status='active'",
            $course_id
        ), ARRAY_A );
        if ( '' !== (string) $wpdb->last_error ) return null;
        $wants   = array_map( 'intval', array_column( (array) $staff, 'receive_notifications', 'user_id' ) );
        $manager = (int) ( $course->manager_user_id ?: $course->instructor_id );
        if ( $manager ) $wants += [ $manager => 1 ];
        $ids = array_filter( array_keys( array_filter( $wants ) ), static fn( int $user_id ): bool => (bool) IARF_LMS_Access_Policy::can_grade_assessments( $course, $user_id ) );
        return array_map( 'intval', IARF_LMS_Access_Policy::unrefused_user_ids( $course_id, array_values( $ids ) ) );
    }

    /** "Off" for a course stops its email; push and the Network's own notices follow the general switches. */
    private function course_mail_is_off( int $course_id, int $user_id ): bool {
        return 'none' === iarf_notification_get_course_frequency( iarf_notification_get_preferences( $user_id ), $course_id );
    }

    private function for_course( array $messages, int $course_id, int $user_id ): array {
        if ( $this->course_mail_is_off( $course_id, $user_id ) ) unset( $messages['email'] );
        return $messages;
    }

    private function can_be_reached( int $user_id, int $course_id ): bool {
        return iarf_notification_coursework_channel_is_enabled( $user_id, 'in_app' )
            || iarf_notification_coursework_channel_is_enabled( $user_id, 'push' )
            || ( iarf_notification_coursework_channel_is_enabled( $user_id, 'email' ) && ! $this->course_mail_is_off( $course_id, $user_id ) );
    }

    /** Sends a notice by each channel it has a message for and the person has switched on. False when one failed. */
    private function deliver( string $source, int $source_id, int $user_id, array $messages ): bool {
        $sent = true;
        foreach ( $messages as $channel => $message ) {
            if ( ! iarf_notification_coursework_channel_is_enabled( $user_id, $channel ) ) continue;
            $sent = iarf_notification_deliver_once( $source, $source_id, $user_id, $channel, fn(): bool => $this->send( $channel, $user_id, $message ) ) && $sent;
        }
        return $sent;
    }

    private function send( string $channel, int $user_id, array $message ): bool {
        if ( 'push' === $channel ) return false !== iarf_send_web_push( $user_id, $message );
        if ( 'in_app' === $channel ) {
            return false !== bp_notifications_add_notification( $message + [
                'user_id'         => $user_id,
                'component_name'  => 'lms',
                'date_notified'   => bp_core_current_time(),
                'is_new'          => 1,
                // The ledger lets each notice out once; a later one about the same work is a new one.
                'allow_duplicate' => true,
            ] );
        }
        $user = get_userdata( $user_id );
        if ( ! $user || '' === (string) $user->user_email ) return true;
        return true === $this->in_locale( $user_id, static fn() => iarf_send_notification_email( $message + [
            'stream'             => 'coursework',
            'to'                 => $user->user_email,
            'target_user'        => $user,
            'show_author_header' => false,
            'show_reply_tip'     => false,
        ] ) );
    }

    private static function bell( string $action, int $item_id, int $secondary_item_id ): array {
        return [ 'component_action' => $action, 'item_id' => $item_id, 'secondary_item_id' => $secondary_item_id ];
    }

    private function in_locale( int $user_id, callable $compose ) {
        return IARF_Mail_Locale::in_locale( $user_id, $compose );
    }

    /** A due date that moves is a new notice; the same date set again is not. */
    private static function due_id( int $placement_id, int $due ): int {
        return self::identity( $placement_id . '|' . $due );
    }

    /** The ledger knows a notice by a number. */
    private static function identity( string $key ): int {
        return (int) hexdec( substr( hash( 'sha256', $key ), 0, 15 ) );
    }

    private static function is_soon( ?int $time, int $now ): bool {
        return null !== $time && $time > $now && $time <= $now + DAY_IN_SECONDS;
    }

    /** A stored UTC date, or one with its zone named, as a timestamp; null for none. */
    private static function timestamp( $value ): ?int {
        $value = IARF_LMS_Assessment_Service::rfc3339( $value );
        return null === $value ? null : (int) strtotime( $value );
    }

    /** An error that may be gone in a minute, unlike a refusal. */
    private static function is_server_error( WP_Error $error ): bool {
        return (int) ( $error->get_error_data()['status'] ?? 500 ) >= 500;
    }
}
