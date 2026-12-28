<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/** Owns the database compare-and-set operations for publication job leases. */
final class IARF_LMS_Publication_Job_Lease_Store {
    /**
     * Atomically claim one transport delivery with an unguessable fence.
     * Runnable claims respect due times: a duplicate delivery that arrives
     * before next_attempt_at cannot claim, increment attempts, or reach
     * provider work. Stale/terminal convergence passes $enforce_due_time
     * false so it is never blocked by a future retry time.
     */
    public function claim( $job, $enforce_due_time = true ) {
        global $wpdb;
        try {
            $lease_token = bin2hex( random_bytes( 32 ) );
        } catch ( Throwable $error ) {
            $lease_token = hash( 'sha256', uniqid( 'iarf-lms-lease-', true ) . microtime( true ) );
        }
        if ( $enforce_due_time ) {
            $claimed = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
             SET job_status = 'running', lease_token = %s, locked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(),
                 started_at = UTC_TIMESTAMP(), attempts = attempts + 1
             WHERE id = %d AND job_status IN ('queued','failed') AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())",
                $lease_token,
                (int) $job->id
            ) );
        } else {
            $claimed = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
             SET job_status = 'running', lease_token = %s, locked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP(),
                 started_at = UTC_TIMESTAMP(), attempts = attempts + 1
             WHERE id = %d AND job_status IN ('queued','failed')",
                $lease_token,
                (int) $job->id
            ) );
        }
        return 1 === (int) $claimed ? $lease_token : null;
    }

    /** Refresh and prove ownership immediately before provider/state mutation. */
    public function heartbeat( $job_id, $lease_token ) {
        global $wpdb;
        if ( '' === (string) $lease_token ) return new WP_Error( 'publication_job_lease_lost', 'The publication worker has no lease.', [ 'status' => 409 ] );
        $heartbeat = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}iarf_lms_sync_jobs
             SET locked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
             WHERE id = %d AND lease_token = %s AND job_status = 'running'",
            (int) $job_id,
            (string) $lease_token
        ) );
        if ( false === $heartbeat ) return new WP_Error( 'publication_job_heartbeat_failed', 'The publication worker could not renew its lease. Please retry.', [ 'status' => 503, 'retryable' => true ] );
        if ( 1 === (int) $heartbeat ) return true;
        // MySQL can report zero changed rows for two heartbeats in the same
        // second. Re-read the fence before treating that as lease loss.
        $owned = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}iarf_lms_sync_jobs
             WHERE id = %d AND lease_token = %s AND job_status = 'running'",
            (int) $job_id,
            (string) $lease_token
        ) );
        return 1 === $owned ? true : new WP_Error( 'publication_job_lease_lost', 'Another worker now owns this publication job.', [ 'status' => 409 ] );
    }

    /** Final job writes are compare-and-set against the active fence. */
    public function finish( $job_id, $lease_token, array $data ) {
        global $wpdb;
        if ( ! array_key_exists( 'updated_at', $data ) ) $data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        $saved = $wpdb->update(
            $wpdb->prefix . 'iarf_lms_sync_jobs',
            $data,
            [ 'id' => (int) $job_id, 'lease_token' => (string) $lease_token, 'job_status' => 'running' ]
        );
        return 1 === (int) $saved;
    }

}
