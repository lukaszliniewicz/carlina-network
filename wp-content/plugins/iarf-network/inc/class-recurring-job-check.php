<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Asks whether each recurring Action Scheduler job is scheduled once a day, not on every request.
 * One autoloaded option holds the time each job was last asked. Activation and upgrade clear it,
 * so the next request asks again.
 */
final class IARF_Recurring_Job_Check {
    const OPTION = 'iarf_recurring_jobs_checked';

    /** True when this job was asked within the last day. */
    public static function fresh( string $job ): bool {
        $checked = get_option( self::OPTION, [] );
        return is_array( $checked ) && (int) ( $checked[ $job ] ?? 0 ) > time() - DAY_IN_SECONDS;
    }

    /** Records that this job is being asked now. Written before the question, so a failing request is not asked again that day. */
    public static function mark( string $job ): void {
        $checked = get_option( self::OPTION, [] );
        $checked = is_array( $checked ) ? $checked : [];
        $checked[ $job ] = time();
        update_option( self::OPTION, $checked, true );
    }

    /** Activation and upgrade: every job is asked again on the next request. */
    public static function forget_all(): void {
        update_option( self::OPTION, [], true );
    }
}
