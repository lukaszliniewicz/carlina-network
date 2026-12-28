<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Prepared reads for canonical meeting artifact rows.
 *
 * This store owns SQL and read-failure classification only. Authorization,
 * caching, and formatting remain in the meeting service.
 */
final class IARF_Meeting_Artifact_Read_Store {
    /** Read every artifact for one exact meeting and group. */
    public function rows( $meeting_id, $group_id, $shared_only = false ) {
        global $wpdb;

        try {
            if ( $shared_only ) {
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts
                     WHERE meeting_id = %d AND group_id = %d AND shared_with_calendar = 1
                     ORDER BY sort_order ASC, id ASC",
                    (int) $meeting_id,
                    (int) $group_id
                ) );
            } else {
                $rows = $wpdb->get_results( $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts
                     WHERE meeting_id = %d AND group_id = %d
                     ORDER BY sort_order ASC, id ASC",
                    (int) $meeting_id,
                    (int) $group_id
                ) );
            }
        } catch ( Throwable $throwable ) {
            return $this->read_failure();
        }

        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return $this->read_failure();
        }
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) ) return $this->read_failure();
        }

        return $rows;
    }

    /** Read one artifact only within its exact meeting and group. */
    public function find( $artifact_id, $meeting_id, $group_id ) {
        global $wpdb;

        try {
            $artifact = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_artifacts
                 WHERE id = %d AND meeting_id = %d AND group_id = %d",
                (int) $artifact_id,
                (int) $meeting_id,
                (int) $group_id
            ) );
        } catch ( Throwable $throwable ) {
            return $this->read_failure();
        }

        if ( ! empty( $wpdb->last_error ) || ( null !== $artifact && ! is_object( $artifact ) ) ) {
            return $this->read_failure();
        }
        if ( null === $artifact ) {
            return new WP_Error( 'artifact_not_found', __( 'Artifact not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        return $artifact;
    }

    private function read_failure() {
        return new WP_Error(
            'meeting_artifacts_read_failed',
            __( 'Could not load meeting artifacts.', 'iarf-network' ),
            [ 'status' => 503, 'retryable' => true ]
        );
    }
}
