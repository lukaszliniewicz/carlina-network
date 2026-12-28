<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class IARF_LMS_Metrics_Service {
    private static function table_exists( $table ) {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
    }

    public static function record( $name, $duration_ms, $course_id = 0, $context = [] ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_lms_metrics';
        if ( ! self::table_exists( $table ) ) return;
        $duration_ms = max( 0, (int) $duration_ms );
        $wpdb->insert( $table, [
            'course_id' => (int) $course_id,
            'metric_name' => sanitize_key( $name ),
            'duration_ms' => $duration_ms,
            'context' => wp_json_encode( (array) $context ),
            'created_at' => current_time( 'mysql', true ),
        ] );
        /** Fires when the LMS records a timing metric, so that a plugin can send it to monitoring. */
        do_action( 'iarf_lms_metric', sanitize_key( $name ), $duration_ms, array_merge( [ 'course_id' => (int) $course_id ], (array) $context ) );
    }

    public static function elapsed_ms( $started_at ) {
        return (int) round( ( microtime( true ) - (float) $started_at ) * 1000 );
    }

    public function dashboard( $course_id = 0 ) {
        global $wpdb;
        if ( ! self::table_exists( $wpdb->prefix . 'iarf_lms_metrics' ) || ! self::table_exists( $wpdb->prefix . 'iarf_lms_sync_jobs' ) ) {
            return [ 'jobs_by_status' => [], 'oldest_overdue_seconds' => 0, 'p95_duration_ms' => [] ];
        }
        $job_where = $course_id ? $wpdb->prepare( ' WHERE course_id = %d', $course_id ) : '';
        $counts = $wpdb->get_results( "SELECT job_status, COUNT(*) AS total FROM {$wpdb->prefix}iarf_lms_sync_jobs{$job_where} GROUP BY job_status", ARRAY_A );
        $by_status = [];
        foreach ( $counts as $row ) $by_status[$row['job_status']] = (int) $row['total'];
        $overdue_where = $course_id ? $wpdb->prepare( 'course_id = %d AND ', $course_id ) : '';
        $oldest = $wpdb->get_var( "SELECT MIN(next_attempt_at) FROM {$wpdb->prefix}iarf_lms_sync_jobs WHERE {$overdue_where} job_status IN ('queued','failed') AND next_attempt_at < UTC_TIMESTAMP()" );
        $oldest_age = $oldest ? max( 0, time() - strtotime( $oldest . ' UTC' ) ) : 0;
        $p95 = [];
        foreach ( [ 'course_draft_save', 'syllabus_draft_save', 'publication_request', 'publication_job' ] as $name ) {
            $where = $wpdb->prepare( 'metric_name = %s', $name );
            if ( $course_id ) $where .= $wpdb->prepare( ' AND course_id = %d', $course_id );
            $values = array_map( 'intval', $wpdb->get_col( "SELECT duration_ms FROM {$wpdb->prefix}iarf_lms_metrics WHERE {$where} ORDER BY created_at DESC LIMIT 500" ) );
            sort( $values );
            $p95[$name] = $values ? $values[(int) min( count( $values ) - 1, ceil( count( $values ) * 0.95 ) - 1 )] : null;
        }
        return [ 'jobs_by_status' => $by_status, 'oldest_overdue_seconds' => $oldest_age, 'p95_duration_ms' => $p95 ];
    }
}
