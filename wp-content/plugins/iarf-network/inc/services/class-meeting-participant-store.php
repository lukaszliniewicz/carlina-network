<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';

/**
 * Prepared participant persistence and standalone replacement transactions.
 * Authorization, profile lookup, formatting, caches, subscriptions, and
 * notifications remain owned by IARF_Meetings_Service.
 */
final class IARF_Meeting_Participant_Store {
    /**
     * Read the raw participant rows for one exact meeting and group.
     *
     * @return array|WP_Error
     */
    public function rows( $meeting_id, $group_id ) {
        global $wpdb;
        return $this->read_rows( $meeting_id, $group_id, 'read', $wpdb );
    }

    /**
     * Replace active participants atomically, returning the committed snapshot.
     *
     * @return array{meeting:object,rows:array,new_ids:array,removed_ids:array,new_participant_record_ids:array}|WP_Error
     */
    public function replace( $group_id, $meeting_id, array $requested, $actor_id, $notification_audience = null ) {
        global $wpdb;

        if ( null !== $notification_audience && ! in_array( $notification_audience, [ 'group', 'selected' ], true ) ) {
            return new WP_Error( 'meeting_notification_audience_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $group_id = (int) $group_id;
        $meeting_id = (int) $meeting_id;
        $actor_id = (int) $actor_id;
        $requested = array_values( array_map( 'intval', $requested ) );
        $stage = 'start';
        $transaction_started = false;

        try {
            $start_result = $wpdb->query( 'START TRANSACTION' );
            if ( $this->query_failed( $start_result, $wpdb ) ) {
                return $this->persistence_error( 'start' );
            }
            $transaction_started = true;

            $stage = 'lock';
            $meeting = ( new IARF_Meeting_Read_Store() )->find( $meeting_id, true );
            if ( is_wp_error( $meeting ) ) {
                return $this->rollback_error( $wpdb, $this->error_with_data( $meeting, [ 'stage' => 'lock' ] ) );
            }
            if ( ! is_object( $meeting ) || (int) ( $meeting->group_id ?? 0 ) !== $group_id ) {
                $error = new WP_Error( 'meeting_not_found', __( 'Meeting not found.', 'iarf-network' ), [ 'status' => 404, 'stage' => 'lock' ] );
                return $this->rollback_error( $wpdb, $error );
            }

            $effective_audience = null === $notification_audience ? ( property_exists( $meeting, 'notification_audience' ) ? $meeting->notification_audience : 'group' ) : $notification_audience;
            if ( ! in_array( $effective_audience, [ 'group', 'selected' ], true ) ) return $this->rollback_error( $wpdb, new WP_Error( 'meeting_notification_audience_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] ) );
            if ( 'selected' === $effective_audience && ! $requested ) {
                return $this->rollback_error( $wpdb, new WP_Error( 'meeting_participants_required', __( 'Select at least one participant.', 'iarf-network' ), [ 'status' => 400 ] ) );
            }
            if ( null !== $notification_audience ) {
                $stage = 'audience';
                $updated = $wpdb->update( $wpdb->prefix . 'iarf_group_meetings', [ 'notification_audience' => $notification_audience, 'updated_at' => current_time( 'mysql', true ) ], [ 'id' => $meeting_id, 'group_id' => $group_id ], [ '%s', '%s' ], [ '%d', '%d' ] );
                if ( ! in_array( $updated, [ 0, 1 ], true ) || ! empty( $wpdb->last_error ) ) {
                    return $this->rollback_error( $wpdb, $this->persistence_error( 'audience' ) );
                }
                $meeting = ( new IARF_Meeting_Read_Store() )->find( $meeting_id, true );
                if ( is_wp_error( $meeting ) || ! is_object( $meeting ) || (int) ( $meeting->group_id ?? 0 ) !== $group_id || ( $meeting->notification_audience ?? null ) !== $notification_audience ) {
                    return $this->rollback_error( $wpdb, $this->persistence_error( 'audience' ) );
                }
            }

            $stage = 'read';
            $old_rows = $this->read_rows( $meeting_id, $group_id, 'read', $wpdb );
            if ( is_wp_error( $old_rows ) ) {
                return $this->rollback_error( $wpdb, $old_rows );
            }

            $existing_ids = $this->active_user_ids( $old_rows );
            $new_ids = array_values( array_diff( $requested, $existing_ids ) );
            $removed_ids = array_values( array_diff( $existing_ids, $requested ) );

            $stage = 'write';
            foreach ( $requested as $user_id ) {
                $write_result = $wpdb->query( $wpdb->prepare(
                    "INSERT INTO {$wpdb->prefix}iarf_group_meeting_participants
                        (meeting_id, group_id, user_id, role, status, invited_by, created_at, updated_at)
                     VALUES (%d, %d, %d, 'invitee', 'invited', %d, %s, %s)
                     ON DUPLICATE KEY UPDATE status = 'invited', invited_by = VALUES(invited_by), updated_at = VALUES(updated_at)",
                    $meeting_id,
                    $group_id,
                    $user_id,
                    $actor_id,
                    current_time( 'mysql', true ),
                    current_time( 'mysql', true )
                ) );
                if ( $this->query_failed( $write_result, $wpdb ) ) {
                    return $this->rollback_error( $wpdb, $this->persistence_error( 'write' ) );
                }
            }

            if ( $removed_ids ) {
                $stage = 'delete';
                $placeholders = implode( ',', array_fill( 0, count( $removed_ids ), '%d' ) );
                $args = array_merge( [ $meeting_id, $group_id ], $removed_ids );
                // Only literal %d placeholders are interpolated; the array
                // binds both scope IDs and every removed integer user ID.
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
                $delete_result = $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$wpdb->prefix}iarf_group_meeting_participants
                     WHERE meeting_id = %d AND group_id = %d AND user_id IN ({$placeholders})",
                    $args
                ) );
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
                if ( $this->query_failed( $delete_result, $wpdb ) ) {
                    return $this->rollback_error( $wpdb, $this->persistence_error( 'delete' ) );
                }
            }

            $stage = 'readback';
            $committed_rows = $this->read_rows( $meeting_id, $group_id, 'readback', $wpdb );
            if ( is_wp_error( $committed_rows ) ) {
                return $this->rollback_error( $wpdb, $committed_rows );
            }

            $actual_active_ids = $this->active_user_ids( $committed_rows );
            if ( $this->sorted_ids( $actual_active_ids ) !== $this->sorted_ids( $requested ) ) {
                return $this->rollback_error( $wpdb, $this->persistence_error( 'readback' ) );
            }

            $requested_rows = [];
            foreach ( $committed_rows as $row ) {
                $user_id = (int) ( $row->user_id ?? 0 );
                if ( ! in_array( $user_id, $requested, true ) ) continue;
                $record_id = (int) ( $row->id ?? 0 );
                if ( strtolower( (string) ( $row->status ?? '' ) ) !== 'invited' || $record_id <= 0 ) {
                    return $this->rollback_error( $wpdb, $this->persistence_error( 'readback' ) );
                }
                $requested_rows[ $user_id ] = $record_id;
            }
            foreach ( $requested as $user_id ) {
                if ( empty( $requested_rows[ $user_id ] ) ) {
                    return $this->rollback_error( $wpdb, $this->persistence_error( 'readback' ) );
                }
            }

            $new_participant_record_ids = [];
            foreach ( $new_ids as $user_id ) {
                $new_participant_record_ids[ (int) $user_id ] = (int) $requested_rows[ (int) $user_id ];
            }

            $result = [
                'meeting' => $meeting,
                'rows' => $committed_rows,
                'new_ids' => $new_ids,
                'removed_ids' => $removed_ids,
                'new_participant_record_ids' => $new_participant_record_ids,
            ];

            $stage = 'commit';
            $commit_result = $wpdb->query( 'COMMIT' );
            if ( $this->query_failed( $commit_result, $wpdb ) ) {
                $error = $this->persistence_error( 'commit', [ 'reconciliation_required' => true ] );
                return $this->rollback_error( $wpdb, $error );
            }
            $transaction_started = false;
            return $result;
        } catch ( Throwable $throwable ) {
            $extra = 'commit' === $stage ? [ 'reconciliation_required' => true ] : [];
            $error = $this->persistence_error( $stage, $extra );
            if ( $transaction_started ) $error = $this->rollback_error( $wpdb, $error );
            return $error;
        }
    }

    /** SQL-only initial participants under the creation owner's transaction. */
    public function insert_initial( $group_id, $meeting_id, array $requested, $actor_id ) {
        global $wpdb;
        foreach ( $requested as $user_id ) {
            $wpdb->last_error = '';
            $written = $wpdb->insert( $wpdb->prefix . 'iarf_group_meeting_participants', [ 'meeting_id' => (int) $meeting_id, 'group_id' => (int) $group_id, 'user_id' => (int) $user_id, 'role' => 'invitee', 'status' => 'invited', 'invited_by' => (int) $actor_id, 'created_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ] );
            if ( 1 !== $written || ! empty( $wpdb->last_error ) ) return $this->persistence_error( 'write' );
        }
        $rows = $this->read_rows( $meeting_id, $group_id, 'readback', $wpdb );
        if ( is_wp_error( $rows ) ) return $rows;
        if ( $this->sorted_ids( $this->active_user_ids( $rows ) ) !== $this->sorted_ids( $requested ) ) return $this->persistence_error( 'readback' );
        return $rows;
    }

    private function read_rows( $meeting_id, $group_id, $stage, $wpdb ) {
        try {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}iarf_group_meeting_participants
                 WHERE meeting_id = %d AND group_id = %d ORDER BY id ASC",
                (int) $meeting_id,
                (int) $group_id
            ) );
        } catch ( Throwable $throwable ) {
            return $this->persistence_error( $stage, [], 'meeting_participants_read_failed' );
        }

        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return $this->persistence_error( $stage, [], 'meeting_participants_read_failed' );
        }
        return $rows;
    }

    private function active_user_ids( array $rows ) {
        $ids = [];
        $seen = [];
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) ) continue;
            $user_id = (int) ( $row->user_id ?? 0 );
            $status = strtolower( (string) ( $row->status ?? '' ) );
            if ( $user_id <= 0 || ! in_array( $status, [ 'invited', 'accepted', 'active' ], true ) || isset( $seen[ $user_id ] ) ) continue;
            $seen[ $user_id ] = true;
            $ids[] = $user_id;
        }
        return $ids;
    }

    private function sorted_ids( array $ids ) {
        $ids = array_values( array_map( 'intval', $ids ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    private function query_failed( $result, $wpdb ) {
        return false === $result || ! empty( $wpdb->last_error );
    }

    private function persistence_error( $stage, array $extra = [], $code = 'meeting_participants_write_failed' ) {
        return new WP_Error(
            $code,
            'meeting_participants_read_failed' === $code ? __( 'Could not load meeting participants.', 'iarf-network' ) : __( 'Could not save meeting participants.', 'iarf-network' ),
            array_merge( [ 'status' => 503, 'retryable' => true, 'stage' => (string) $stage ], $extra )
        );
    }

    private function error_with_data( $error, array $extra ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [ 'original_data' => $data ];
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), array_merge( $data, $extra ) );
    }

    private function rollback_error( $wpdb, $error ) {
        try {
            $rollback_result = $wpdb->query( 'ROLLBACK' );
            if ( ! $this->query_failed( $rollback_result, $wpdb ) ) return $error;
        } catch ( Throwable $throwable ) {
            // Preserve the original persistence failure; rollback details stay private.
        }

        return $this->error_with_data( $error, [ 'rollback_failed' => true ] );
    }
}
