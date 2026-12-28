<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Due dates of open Course Work in the learner's own personal calendar.
 *
 * A due date with a time of day is a deadline rather than an appointment: the personal calendar leaves it out of
 * the overlap warning and writes it as free time. A timed attempt is left out, because its deadline is the time
 * limit it runs against and not a due date. Copies outside the site carry "Coursework due" and no link.
 */
final class IARF_LMS_Course_Work_Calendar_Provider {
    const PROVIDER_KEY = 'coursework';

    public static function register_hooks(): void {
        if ( ! class_exists( 'IARF_Personal_Calendar_Task_Provider_Registry' ) ) return;
        add_action(
            IARF_Personal_Calendar_Task_Provider_Registry::REGISTER_ACTION,
            [ __CLASS__, 'register_deadline_provider' ],
            10,
            1
        );
    }

    public static function register_deadline_provider( $registry_class ): void {
        if ( ! is_string( $registry_class ) || ! is_callable( [ $registry_class, 'register_provider' ] ) ) return;
        $registry_class::register_provider(
            self::PROVIDER_KEY,
            [
                'label'         => __( 'Coursework', 'iarf-network' ),
                'list_callback' => [ __CLASS__, 'list_for_range' ],
            ]
        );
    }

    /**
     * The open items of the person whose due date falls inside the UTC range, as the personal calendar registry takes them.
     *
     * @return array<int,array<string,mixed>>|WP_Error
     */
    public static function list_for_range( $user_id, $from_mysql, $to_mysql ) {
        $user_id = absint( $user_id );
        $from    = self::utc_timestamp( $from_mysql );
        $to      = self::utc_timestamp( $to_mysql );
        if ( ! $user_id || null === $from || null === $to || $to <= $from ) return [];

        $open = ( new IARF_LMS_My_Course_Work_Service() )->open_work( $user_id );
        if ( is_wp_error( $open ) ) return $open;

        $rows = [];
        foreach ( $open['items'] as $item ) {
            if ( ! in_array( $item['kind'], [ 'in_progress', 'start', 'retry' ], true ) ) continue;
            if ( $item['timed'] || null === $item['effective_due_at'] ) continue;
            $due = strtotime( (string) $item['effective_due_at'] );
            if ( false === $due || $due < $from || $due >= $to ) continue;
            $rows[] = self::row( $user_id, $item );
        }
        return $rows;
    }

    /** One calendar row for an open item, with the course's own address for the activity. */
    private static function row( int $user_id, array $item ): array {
        $course = $item['course'];
        $course_url = IARF_LMS_Permalink_Service::course_url(
            (object) [ 'id' => (int) $course['id'], 'slug' => (string) $course['slug'] ],
            'work'
        );
        return [
            // Calendar files carry this number, so it does not name the course: its address would lead to it.
            'external_id'     => (string) $item['placement_id'],
            'user_id'         => $user_id,
            'title'           => '' !== $item['title'] ? $item['title'] : $course['title'],
            'description'     => $course['title'],
            'due_at'          => $item['effective_due_at'],
            'all_day'         => false,
            'timezone'        => 'UTC',
            'status'          => 'in_progress' === $item['kind'] ? 'in_progress' : 'open',
            'action_url'      => '' !== $course_url ? rtrim( $course_url, '/' ) . '/' . $item['placement_id'] : '',
            'external_title'  => __( 'Coursework due', 'iarf-network' ),
            'external_hidden' => false,
        ];
    }

    private static function utc_timestamp( $value ): ?int {
        $time = strtotime( (string) $value . ' UTC' );
        return false === $time ? null : $time;
    }
}
