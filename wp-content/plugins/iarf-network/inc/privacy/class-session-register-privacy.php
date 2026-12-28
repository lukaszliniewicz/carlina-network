<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/** Handlers of the attendance-register entries in config/personal-data-register.php. */
final class IARF_LMS_Session_Register_Privacy {
    /** Exports a member's register marks with the title and UTC start of each register row. */
    public static function export_marks( int $user_id, string $email, int $page ): array {
        global $wpdb;
        unset( $email );
        $marks     = $wpdb->prefix . 'iarf_lms_register_marks';
        $registers = $wpdb->prefix . 'iarf_lms_registers';
        if ( $user_id <= 0 || ! IARF_Personal_Data_Support::table_exists( $marks ) || ! IARF_Personal_Data_Support::table_exists( $registers ) ) {
            return IARF_Personal_Data_Support::export_result( [], true );
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.id, m.register_id, m.course_id, r.title, r.session_start, m.present, m.minutes, m.typed_minutes
             FROM {$marks} m
             INNER JOIN {$registers} r ON r.id = m.register_id
             WHERE m.user_id = %d
             ORDER BY m.id ASC
             LIMIT %d OFFSET %d",
            $user_id,
            IARF_Personal_Data_Register::PAGE_SIZE,
            ( max( 1, $page ) - 1 ) * IARF_Personal_Data_Register::PAGE_SIZE
        ), ARRAY_A );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
            throw new RuntimeException( 'Attendance register marks could not be read.' );
        }
        $items = [];
        $done  = true;
        IARF_Personal_Data_Support::append_export_rows( $items, $done, $rows, 'iarf-network-learning', iarf_network_name() . ' attendance registers', 'learning-register-mark-' );
        return IARF_Personal_Data_Support::export_result( $items, $done );
    }
}
