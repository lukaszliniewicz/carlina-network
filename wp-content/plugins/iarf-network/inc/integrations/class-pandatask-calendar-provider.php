<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Optional adapter from PandaTask's actor-scoped task service to the personal
 * calendar deadline-provider contract. PandaTask remains the owner of task
 * authorization and storage; Network only projects rows returned for the actor.
 */
final class IARF_Pandatask_Calendar_Provider {
    const PROVIDER_KEY = 'pandatask';

    public static function register_hooks() {
        add_action(
            IARF_Personal_Calendar_Task_Provider_Registry::REGISTER_ACTION,
            array( __CLASS__, 'register_deadline_provider' ),
            10,
            1
        );
    }

    public static function register_deadline_provider( $registry_class ) {
        if (
            ! class_exists( 'Pandatask\\Application\\Task\\TaskService' )
            || ! is_string( $registry_class )
            || ! is_callable( array( $registry_class, 'register_provider' ) )
        ) {
            return false;
        }

        return $registry_class::register_provider(
            self::PROVIDER_KEY,
            array(
                'label'         => 'PandaTask',
                'list_callback' => array( __CLASS__, 'list_deadlines' ),
            )
        );
    }

    /** Return actor-scoped open deadlines, narrowing before task hydration when supported. */
    public static function list_deadlines( $user_id, $from_mysql, $to_mysql ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 || ! class_exists( 'Pandatask\\Application\\Task\\TaskService' ) ) return array();
        $timezone = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
        if ( ! $timezone ) $timezone = 'UTC';
        try {
            $from = new DateTimeImmutable( (string) $from_mysql, new DateTimeZone( 'UTC' ) );
            $to = new DateTimeImmutable( (string) $to_mysql, new DateTimeZone( 'UTC' ) );
            if ( $to <= $from ) return array();
            $zone = new DateTimeZone( $timezone );
            $from_date = $from->setTimezone( $zone )->format( 'Y-m-d' );
            $local_to = $to->setTimezone( $zone );
            // Include every local all-day interval overlapping the UTC window.
            // The registry remains authoritative for exact UTC overlap.
            $to_date = ( '00:00:00' === $local_to->format( 'H:i:s' ) ? $local_to : $local_to->modify( '+1 day' ) )->format( 'Y-m-d' );
            $service = new \Pandatask\Application\Task\TaskService();
            $tasks = is_callable( array( $service, 'getCalendarTasksForUser' ) )
                ? $service->getCalendarTasksForUser( $user_id, $from_date, $to_date )
                : $service->getTasksForUserAcrossBoards( $user_id, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false );
        } catch ( Throwable $error ) {
            return array();
        }
        $rows = array();
        foreach ( (array) $tasks as $task ) {
            $task = (object) $task;
            $deadline = sanitize_text_field( (string) ( $task->deadline ?? '' ) );
            if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $deadline ) ) continue;
            if ( $deadline < $from_date || $deadline >= $to_date ) continue;

            $status = sanitize_key( (string) ( $task->status ?? '' ) );
            if ( ! in_array( $status, array( 'pending', 'in-progress' ), true ) ) continue;
            $task_id = absint( $task->id ?? 0 );
            if ( $task_id <= 0 ) continue;

            $action_url = '';
            if ( class_exists( 'Pandatask\\Infrastructure\\Notifications\\TaskBoardUrlResolver' ) ) {
                $resolved = \Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver::resolve(
                    sanitize_key( (string) ( $task->board_name ?? '' ) ),
                    $task_id
                );
                $action_url = $resolved ? esc_url_raw( (string) $resolved ) : '';
            }

            $rows[] = array(
                'external_id' => (string) $task_id,
                'user_id'     => $user_id,
                'authorized'  => true,
                'title'       => sanitize_text_field( (string) ( $task->name ?? '' ) ),
                'description' => wp_strip_all_tags( (string) ( $task->description ?? '' ) ),
                'deadline'    => $deadline,
                'all_day'     => true,
                'timezone'    => $timezone,
                'status'      => 'pending' === $status ? 'open' : 'in_progress',
                'action_url'  => $action_url,
            );
        }

        return $rows;
    }

}
