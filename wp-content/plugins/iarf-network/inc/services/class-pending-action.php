<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Keeps one pending Action Scheduler action per hook, group and arguments.
 *
 * The unique flag of as_schedule_single_action() is not used: its key also covers a running action, so a job
 * would refuse its own successor while it runs. Only pending actions count here, because a running action with
 * the same arguments is often the job that is planning the next step. An earlier request moves a later pending
 * action forward; a later request leaves an earlier pending action in place.
 *
 * A job that finds its action early must schedule again for its due time (see IARF_LMS_Publication_Service),
 * because the action that replaced a later one is then consumed without doing any work.
 */
final class IARF_Pending_Action {
    /**
     * @return int|false Action ID of the pending action (0 when Action Scheduler refused a new one), or false when
     *                   Action Scheduler is not available and the caller must use its own fallback.
     */
    public static function schedule( string $hook, array $args, string $group, int $timestamp ) {
        if ( ! function_exists( 'as_schedule_single_action' ) ) return false;

        // Without queue inspection a duplicate is kept rather than a job lost, as in iarf_notification_schedule_action().
        if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
            return as_schedule_single_action( $timestamp, $hook, $args, $group, false );
        }

        $pending = as_get_scheduled_actions( [
            'hook'     => $hook,
            'args'     => $args,
            'group'    => $group,
            'status'   => 'pending',
            'orderby'  => 'date',
            'order'    => 'ASC',
            'per_page' => 1,
        ], 'OBJECT' );

        if ( ! empty( $pending ) ) {
            $date = reset( $pending )->get_schedule()->get_date();
            // An async action has no date and is due as soon as it is claimed.
            $due = $date ? (int) $date->format( 'U' ) : 0;
            if ( $due <= $timestamp ) return (int) array_key_first( $pending );
            as_unschedule_all_actions( $hook, $args, $group );
        }

        return as_schedule_single_action( $timestamp, $hook, $args, $group, false );
    }
}
