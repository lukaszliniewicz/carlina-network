<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Adds members to a course on a manager's word, and tells each of them once. */
final class IARF_LMS_Participant_Adding_Service {
    public const NOTICE_HOOK = 'iarf_lms_send_added_notice';
    private const NOTICE_KIND = 'course_added';

    private IARF_LMS_Enrollment_Service $enrollments;

    public function __construct( ?IARF_LMS_Enrollment_Service $enrollments = null ) {
        $this->enrollments = $enrollments ?: new IARF_LMS_Enrollment_Service();
    }

    public static function register_hooks(): void {
        add_action( 'iarf_lms_user_added', [ __CLASS__, 'queue_notice' ], 10, 3 );
        add_action( self::NOTICE_HOOK, [ __CLASS__, 'send_notice' ], 10, 4 );
    }

    /**
     * One answer per person, in the order they were named. A refusal carries its code, so that a screen can say why.
     *
     * @param int[] $user_ids
     * @return array{results: list<array{user_id: int, name: string, ok: bool, code?: string}>}|WP_Error
     */
    public function add( int $course_id, array $user_ids, int $added_by ) {
        $course = IARF_LMS_Access_Policy::course( $course_id );
        if ( ! $course ) return new WP_Error( 'not_found', 'Course not found.', [ 'status' => 404 ] );
        if ( ! self::is_open( $course ) ) {
            return new WP_Error( 'not_enrollable', 'Publish the course before you add people to it.', [ 'status' => 409 ] );
        }

        $results = [];
        foreach ( array_unique( array_map( 'intval', $user_ids ) ) as $user_id ) {
            // An account that is not an approved member is answered like one that does not exist, without its name.
            $user   = IARF_LMS_Access_Policy::is_network_member( $user_id ) ? get_userdata( $user_id ) : false;
            $answer = $user ? $this->add_one( $course, $user_id, $added_by ) : new WP_Error( 'user_not_found', 'Member not found.' );
            $result = [ 'user_id' => $user_id, 'name' => $user ? (string) $user->display_name : '', 'ok' => ! is_wp_error( $answer ) ];
            if ( is_wp_error( $answer ) ) $result['code'] = (string) $answer->get_error_code();
            $results[] = $result;
        }
        return [ 'results' => $results ];
    }

    /** @return array<string, mixed>|WP_Error */
    private function add_one( object $course, int $user_id, int $added_by ) {
        // The course's own team is not in the list of participants, except an administrator who only takes part.
        $runs_it = IARF_LMS_Access_Policy::is_course_manager( $course, $user_id )
            || ( ! user_can( $user_id, 'manage_options' ) && IARF_LMS_Access_Policy::can_manage( $course, $user_id ) );
        if ( $runs_it ) return new WP_Error( 'course_team', 'This member runs the course.' );

        return $this->enrollments->enroll_user( (int) $course->id, $user_id, $added_by );
    }

    /** Right after the enrolment is saved, so that nothing which follows it can leave the person untold. */
    public static function queue_notice( int $course_id, int $user_id, int $added_by ): void {
        if ( ! iarf_notification_schedule_action( self::NOTICE_HOOK, [ $course_id, $user_id, $added_by ] ) ) {
            error_log( sprintf( 'iarf-network: the notice for member %d, added to course %d, could not be queued', $user_id, $course_id ) );
        }
    }

    /** Sent later by the queue, and not at all to somebody who has left by then. */
    public static function send_notice( int $course_id, int $user_id, int $added_by, int $attempt = 0 ): void {
        $course = IARF_LMS_Access_Policy::course( $course_id );
        $user   = get_userdata( $user_id );
        if ( ! $user || ! self::is_open( $course ) || ! IARF_LMS_Access_Policy::is_network_member( $user_id ) || ! IARF_LMS_Access_Policy::is_enrolled( $course_id, $user_id ) ) return;

        if ( iarf_notification_channel_is_enabled( $user_id, 'email', 0, 'transactional' ) ) {
            $channel = 'email';
            $send    = static fn(): bool => IARF_Mail_Locale::in_locale( $user_id, static fn(): bool =>
                true === iarf_send_notification_email( self::notice( $course, $user, $added_by ) )
            );
        } elseif ( iarf_notification_channel_is_enabled( $user_id, 'in_app', 0, 'transactional' ) ) {
            $channel = 'in_app';
            $send    = static fn(): bool => false !== bp_notifications_add_notification( [
                'user_id'          => $user_id,
                'item_id'          => $course_id,
                'component_name'   => 'lms',
                'component_action' => 'course_added',
                'date_notified'    => bp_core_current_time(),
                'is_new'           => 1,
            ] );
        } else {
            return;
        }

        if ( ! iarf_notification_deliver_once( self::NOTICE_KIND, $course_id, $user_id, $channel, $send ) ) {
            iarf_notification_schedule_retry( self::NOTICE_HOOK, [ $course_id, $user_id, $added_by, $attempt + 1 ], $attempt );
        }
    }

    /** @return array<string, mixed> */
    private static function notice( object $course, WP_User $user, int $added_by ): array {
        $brand = iarf_email_effective_brand();
        $adder = get_userdata( $added_by );
        /* translators: %s: course title. */
        $subject = sprintf( __( 'You have been added to "%s"', 'iarf-network' ), $course->title );
        $who     = sprintf(
            /* translators: 1: the name of the person who added them, or "The course team", 2: course title. */
            __( '%1$s has added you to the course "%2$s".', 'iarf-network' ),
            $adder ? $adder->display_name : __( 'The course team', 'iarf-network' ),
            $course->title
        );
        $seen = __( 'The other participants can see your name in the list of participants. Your email address is not shown to them or to the course team.', 'iarf-network' );
        $out  = __( 'If you would rather not take part, you can leave at any time on the course page.', 'iarf-network' );

        return [
            'stream'             => 'activity',
            'to'                 => $user->user_email,
            'subject'            => $subject,
            'display_title'      => $subject,
            'header_label'       => __( 'Course', 'iarf-network' ),
            'preheader'          => $who,
            'content'            => '<p>' . esc_html( $who ) . '</p><p>' . esc_html( $seen ) . '</p><p>' . esc_html( $out ) . '</p>',
            'link'               => IARF_LMS_Permalink_Service::course_url( $course ),
            'button_text'        => __( 'Open the course', 'iarf-network' ),
            'target_user'        => $user,
            'show_author_header' => false,
            'footer_link'        => $brand['preference_center_url'],
            'footer_note'        => __( 'You receive this because somebody added you to this course.', 'iarf-network' ),
        ];
    }

    private static function is_open( ?object $course ): bool {
        return IARF_LMS_Access_Policy::is_published_lifecycle( $course ) && 'published' === $course->status;
    }
}
