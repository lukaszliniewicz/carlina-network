<?php
/**
 * One change at a time for each thing that is reported and for each reporter. Two handlers deciding at once, a handler and the
 * author deleting, and two reports from one person all run under a named lock, and the work inside it reads the state again.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Report_Locks {
    private const WAIT = 5;

    /**
     * Runs the work while the named lock is held. Answers 503 when the lock cannot be taken in time, so nothing is changed.
     *
     * @template T
     * @param callable(): T $work
     * @return T|WP_Error
     */
    public static function run( string $name, callable $work ): mixed {
        global $wpdb;
        $database = defined( 'DB_NAME' ) ? DB_NAME : '';
        $lock = 'iarf_report_' . substr( hash( 'sha256', $database . '|' . $wpdb->prefix . '|' . $name ), 0, 40 );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::WAIT ) ) ) {
            return new WP_Error(
                'report_unavailable',
                __( 'Reports are busy right now. Please try again in a moment.', 'iarf-network' ),
                [ 'status' => 503 ]
            );
        }
        try {
            return $work();
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    public static function thing( string $kind, int $object_id ): string {
        return 'thing:' . $kind . ':' . $object_id;
    }

    public static function reporter( int $reporter_id ): string {
        return 'reporter:' . $reporter_id;
    }
}
