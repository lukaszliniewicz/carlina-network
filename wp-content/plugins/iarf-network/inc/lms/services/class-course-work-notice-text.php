<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The words of the coursework notices. They carry no score, no comment and no learner's name: they say that there is
 * something to see, and lead to it. Everything but bell() is called inside the recipient's own mail language.
 */
final class IARF_LMS_Course_Work_Notice_Text {
    /**
     * Work due within a day.
     *
     * @param array $course The course as id, slug and title.
     * @param array $entry  The entry of the learner's course work.
     */
    public static function due( array $course, array $entry, int $due, int $user_id ): array {
        $zone  = iarf_member_message_timezone( $user_id );
        $title = (string) $entry['title'];
        /* translators: 1: title of a quiz or assignment, 2: course title, 3: date and time. */
        $what  = sprintf( __( '"%1$s" in the course "%2$s" is due on %3$s.', 'iarf-network' ), $title, $course['title'], self::time( $due, $zone ) );
        $state = 'in_progress' === $entry['state']
            ? __( 'You have started it. Whatever you have saved by then is handed in for you.', 'iarf-network' )
            : __( 'You have not started it yet.', 'iarf-network' );
        return self::learner(
            /* translators: %s: title of a quiz or assignment. */
            sprintf( __( 'Due soon: "%s"', 'iarf-network' ), $title ),
            [ $what, $state ],
            self::work_url( $course, (int) $entry['placement_id'] ),
            'coursework-' . (int) $entry['placement_id'],
            $zone
        );
    }

    /** A result: graded, returned or reopened. */
    public static function result( array $course, array $attempt, int $user_id ): array {
        $title    = (string) ( $attempt['attempt_snapshot']['assessment']['title'] ?? '' );
        $deadline = 'reopened' === $attempt['status'] && ! empty( $attempt['server_deadline_at'] ) ? strtotime( $attempt['server_deadline_at'] . ' UTC' ) : false;
        $zone     = false === $deadline ? null : iarf_member_message_timezone( $user_id );
        switch ( $attempt['status'] ) {
            case 'reopened':
                /* translators: %s: title of a quiz or assignment. */
                $subject = sprintf( __( 'Open again: "%s"', 'iarf-network' ), $title );
                $lines   = [
                    /* translators: 1: title of a quiz or assignment, 2: course title. */
                    sprintf( __( 'Your work on "%1$s" in the course "%2$s" is open again. You can change your answers and hand it in once more.', 'iarf-network' ), $title, $course['title'] ),
                ];
                /* translators: %s: date and time. */
                if ( $zone ) $lines[] = sprintf( __( 'Please hand it in by %s.', 'iarf-network' ), self::time( (int) $deadline, $zone ) );
                break;
            case 'returned':
                /* translators: %s: title of a quiz or assignment. */
                $subject = sprintf( __( 'Returned to you: "%s"', 'iarf-network' ), $title );
                $lines   = [
                    /* translators: 1: title of a quiz or assignment, 2: course title. */
                    sprintf( __( 'Your work on "%1$s" in the course "%2$s" has been returned to you. Open it to see the result and any comments.', 'iarf-network' ), $title, $course['title'] ),
                ];
                break;
            default:
                /* translators: %s: title of a quiz or assignment. */
                $subject = sprintf( __( 'Graded: "%s"', 'iarf-network' ), $title );
                $lines   = [
                    /* translators: 1: title of a quiz or assignment, 2: course title. */
                    sprintf( __( 'Your work on "%1$s" in the course "%2$s" has been graded. Open it to see the result.', 'iarf-network' ), $title, $course['title'] ),
                ];
        }
        $placement_id = (int) $attempt['assessment_placement_id'];
        return self::learner( $subject, $lines, self::work_url( $course, $placement_id ), 'coursework-' . $placement_id, $zone );
    }

    /**
     * Work waiting to be graded.
     *
     * @param array<int,array{course:array,waiting:int}> $rows One row per course.
     */
    public static function to_grade( array $rows ): array {
        $waiting = array_sum( array_column( $rows, 'waiting' ) );
        $url     = 1 === count( $rows ) ? self::grading_url( $rows[0]['course'] ) : home_url( '/network/courses?view=mine' );
        $subject = sprintf(
            /* translators: %d: number of submissions. */
            _n( '%d submission is waiting for grading', '%d submissions are waiting for grading', $waiting, 'iarf-network' ),
            $waiting
        );
        $list  = '';
        $names = [];
        foreach ( $rows as $row ) {
            /* translators: %d: number of submissions. */
            $count   = sprintf( _n( '%d submission', '%d submissions', $row['waiting'], 'iarf-network' ), $row['waiting'] );
            $list   .= '<li><a href="' . esc_url( self::grading_url( $row['course'] ) ) . '">' . esc_html( $row['course']['title'] ) . '</a>: ' . esc_html( $count ) . '</li>';
            $names[] = $row['course']['title'];
        }
        return [
            'email' => [
                'subject'       => $subject,
                'display_title' => $subject,
                'header_label'  => __( 'Course', 'iarf-network' ),
                'preheader'     => implode( ', ', $names ),
                'content'       => '<p>' . esc_html__( 'Learners have handed in work in the courses you grade:', 'iarf-network' ) . '</p><ul>' . $list . '</ul>',
                'link'          => $url,
                'button_text'   => 1 === count( $rows ) ? __( 'Open the grading list', 'iarf-network' ) : __( 'Open My Learning', 'iarf-network' ),
                'footer_note'   => __( 'You receive this at most once a day, because you grade coursework.', 'iarf-network' ),
            ],
            'push'  => [ 'title' => $subject, 'body' => implode( ', ', $names ), 'url' => $url, 'tag' => 'coursework-grading' ],
        ];
    }

    /**
     * The sentence and link of a notice in the Network, in the language of the person reading it. Titles are the
     * published ones; the title of a graded activity is the one the learner worked under.
     *
     * @return array{text:string,link:string}|null
     */
    public static function bell( string $action, int $item_id, int $secondary_item_id ): ?array {
        $row      = $item_id ? IARF_LMS_Access_Policy::course( $item_id ) : null;
        $snapshot = $row ? (array) ( new IARF_LMS_Published_Snapshot_Reader() )->get( $item_id, false ) : [];
        $course   = $row ? [ 'id' => $item_id, 'slug' => (string) $row->slug, 'title' => (string) ( $snapshot['course']['title'] ?? $row->title ) ] : null;
        if ( 'coursework_to_grade' === $action ) {
            if ( ! $course ) return [ 'text' => __( 'Work is waiting for grading in your courses', 'iarf-network' ), 'link' => home_url( '/network/courses?view=mine' ) ];
            /* translators: %s: course title. */
            return [ 'text' => sprintf( __( 'Work is waiting for grading in "%s"', 'iarf-network' ), $course['title'] ), 'link' => self::grading_url( $course ) ];
        }
        $sentences = [
            /* translators: 1: title of a quiz or assignment, 2: course title. */
            'coursework_due'      => __( 'Coursework reminder: "%1$s" in "%2$s"', 'iarf-network' ),
            /* translators: 1: title of a quiz or assignment, 2: course title. */
            'coursework_graded'   => __( 'Your work on "%1$s" in "%2$s" has been graded', 'iarf-network' ),
            /* translators: 1: title of a quiz or assignment, 2: course title. */
            'coursework_returned' => __( 'Your work on "%1$s" in "%2$s" has been returned to you', 'iarf-network' ),
            /* translators: 1: title of a quiz or assignment, 2: course title. */
            'coursework_reopened' => __( 'Your work on "%1$s" in "%2$s" is open again', 'iarf-network' ),
        ];
        if ( ! $course || ! isset( $sentences[ $action ] ) ) return null;
        if ( 'coursework_due' === $action ) {
            $placement_id = $secondary_item_id;
            $titles       = array_column( (array) ( $snapshot['learning_operations']['placements'] ?? [] ), 'title', 'id' );
            $title        = (string) ( $titles[ $placement_id ] ?? '' );
        } else {
            $attempt      = ( new IARF_LMS_Assessment_Attempt_Repository() )->get( $item_id, $secondary_item_id );
            $placement_id = (int) ( $attempt['assessment_placement_id'] ?? 0 );
            $title        = (string) ( $attempt['attempt_snapshot']['assessment']['title'] ?? '' );
        }
        if ( ! $placement_id || '' === $title ) return [ 'text' => __( 'There is news about your coursework', 'iarf-network' ), 'link' => IARF_LMS_Permalink_Service::course_url( (object) $course, 'work' ) ];
        return [ 'text' => sprintf( $sentences[ $action ], $title, $course['title'] ), 'link' => self::work_url( $course, $placement_id ) ];
    }

    /** One notice to a learner, as mail and as push. The zone is named where the text has a time in it. */
    private static function learner( string $subject, array $lines, string $url, string $tag, ?array $zone ): array {
        $content = '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>';
        if ( $zone ) $content .= '<p style="font-size:12px;color:#777;">' . esc_html( IARF_LMS_Notification_Service::timezone_footer( $zone ) ) . '</p>';
        return [
            'email' => [
                'subject'       => $subject,
                'display_title' => $subject,
                'header_label'  => __( 'Course', 'iarf-network' ),
                'preheader'     => $lines[0],
                'content'       => $content,
                'link'          => $url,
                'button_text'   => __( 'Open the activity', 'iarf-network' ),
                'footer_note'   => __( 'You receive this because you take part in this course.', 'iarf-network' ),
            ],
            'push'  => [ 'title' => $subject, 'body' => $lines[0], 'url' => $url, 'tag' => $tag ],
        ];
    }

    private static function time( int $timestamp, array $zone ): string {
        return iarf_calendar_span_wording( new DateTimeImmutable( '@' . $timestamp ), null, new DateTimeZone( $zone['zone'] ) );
    }

    private static function work_url( array $course, int $placement_id ): string {
        return IARF_LMS_Permalink_Service::course_url( (object) $course, 'work', (string) $placement_id );
    }

    private static function grading_url( array $course ): string {
        return IARF_LMS_Permalink_Service::course_url( (object) $course, 'manage', 'grading' );
    }
}
