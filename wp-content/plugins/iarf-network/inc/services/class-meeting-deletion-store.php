<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';

/** Owns checked atomic deletion of a meeting and its database children. */
final class IARF_Meeting_Deletion_Store {
    private const MEETING_NUMERIC_FIELDS = [
        'group_id', 'scheduling_poll_id', 'calendar_event_id', 'activity_id', 'zoom_created',
    ];

    private const MEETING_FIELDS = [
        'group_id', 'updated_at', 'title', 'status', 'start_at', 'scheduling_poll_id',
        'gdrive_folder_id', 'calendar_event_id', 'activity_id', 'zoom_meeting_id',
        'zoom_created', 'local_storage_key',
    ];

    /**
     * Delete the exact meeting snapshot and all of its database children atomically.
     *
     * @return array{meeting:object,artifacts:array,participants:array}|WP_Error
     */
    public function delete( $expected ) {
        $scope = $this->scope_ids( $expected );
        if ( is_wp_error( $scope ) ) return $scope;
        [ $meeting_id, $group_id ] = $scope;

        if ( ! $this->valid_expected( $expected ) ) {
            return $this->invalid_error( $meeting_id, $group_id );
        }

        global $wpdb;
        $connection_state = $this->transaction_state( $wpdb );
        if ( false !== $connection_state ) {
            return $this->verification_error( $meeting_id, $group_id, 'connection' );
        }
        if ( ! $this->tables_are_transactional( $wpdb ) ) {
            return $this->verification_error( $meeting_id, $group_id, 'engine' );
        }

        $start = $this->start_owned_transaction( $wpdb );
        if ( ! $start['started'] ) {
            $error = $this->verification_error( $meeting_id, $group_id, 'start' );
            if ( ! $start['rollback_verified'] ) {
                $error = $this->with_error_data( $error, [ 'rollback_failed' => true ] );
            }
            return $error;
        }

        $stage = 'lock';
        try {
            $meeting = $this->read_locked_meeting( $wpdb, $meeting_id, $group_id );
            if ( is_wp_error( $meeting ) ) {
                return $this->rollback_and_return( $wpdb, $meeting, $meeting_id, $group_id );
            }
            $snapshot_check = $this->verify_meeting_snapshot( $meeting, $expected, $meeting_id, $group_id );
            if ( is_wp_error( $snapshot_check ) ) {
                return $this->rollback_and_return( $wpdb, $snapshot_check, $meeting_id, $group_id );
            }

            $stage = 'children';
            $artifacts = $this->read_locked_children(
                $wpdb,
                $wpdb->prefix . 'iarf_group_meeting_artifacts',
                $meeting_id,
                $group_id
            );
            if ( is_wp_error( $artifacts ) ) {
                return $this->rollback_and_return( $wpdb, $artifacts, $meeting_id, $group_id );
            }
            $participants = $this->read_locked_children(
                $wpdb,
                $wpdb->prefix . 'iarf_group_meeting_participants',
                $meeting_id,
                $group_id
            );
            if ( is_wp_error( $participants ) ) {
                return $this->rollback_and_return( $wpdb, $participants, $meeting_id, $group_id );
            }

            $meeting_snapshot = clone $meeting;
            $artifact_snapshot = array_map( static function ( $row ) { return clone $row; }, $artifacts );
            $participant_snapshot = array_map( static function ( $row ) { return clone $row; }, $participants );

            $stage = 'delete';
            foreach (
                [
                    [ $wpdb->prefix . 'iarf_group_meeting_artifacts', count( $artifacts ) ],
                    [ $wpdb->prefix . 'iarf_group_meeting_participants', count( $participants ) ],
                ] as $table
            ) {
                [ $table_name, $max_rows ] = $table;
                $deleted = $this->scoped_delete( $wpdb, $table_name, $meeting_id, $group_id, $max_rows );
                if ( is_wp_error( $deleted ) ) {
                    return $this->rollback_and_return( $wpdb, $deleted, $meeting_id, $group_id );
                }
            }

            $deleted_meeting = $this->delete_meeting( $wpdb, $meeting_id, $group_id );
            if ( is_wp_error( $deleted_meeting ) ) {
                return $this->rollback_and_return( $wpdb, $deleted_meeting, $meeting_id, $group_id );
            }

            $stage = 'verify';
            $absence = $this->verify_all_absent( $wpdb, $meeting_id );
            if ( is_wp_error( $absence ) || true !== $absence ) {
                return $this->rollback_and_return(
                    $wpdb,
                    $this->verification_error( $meeting_id, $group_id, $stage ),
                    $meeting_id,
                    $group_id
                );
            }

            $stage = 'commit';
            if ( ! $this->commit_owned_transaction( $wpdb ) ) {
                $error = $this->verification_error( $meeting_id, $group_id, $stage, true );
                if ( ! $this->rollback_owned_transaction( $wpdb ) ) {
                    $error = $this->with_error_data( $error, [ 'rollback_failed' => true ] );
                }
                return $error;
            }
        } catch ( Throwable $throwable ) {
            $error = $this->verification_error( $meeting_id, $group_id, $stage );
            return $this->rollback_and_return( $wpdb, $error, $meeting_id, $group_id );
        }

        $stage = 'post_commit';
        $absence = $this->verify_all_absent( $wpdb, $meeting_id );
        if ( is_wp_error( $absence ) || true !== $absence ) {
            return $this->verification_error( $meeting_id, $group_id, $stage, true );
        }

        return [
            'meeting' => $meeting_snapshot,
            'artifacts' => $artifact_snapshot,
            'participants' => $participant_snapshot,
        ];
    }

    private function scope_ids( $expected ) {
        if ( ! is_object( $expected ) ) return $this->invalid_error( null, null );
        $meeting_id = self::positive_integer_value( $expected->id ?? null );
        $group_id = self::positive_integer_value( $expected->group_id ?? null );
        if ( null === $meeting_id || null === $group_id ) return $this->invalid_error( $meeting_id, $group_id );
        return [ $meeting_id, $group_id ];
    }

    private function valid_expected( $expected ) {
        foreach ( self::MEETING_FIELDS as $field ) {
            if ( ! property_exists( $expected, $field ) || ! $this->valid_meeting_value( $field, $expected->{$field} ) ) {
                return false;
            }
        }
        return true;
    }

    private function verify_meeting_snapshot( $meeting, $expected, $meeting_id, $group_id ) {
        if ( ! is_object( $meeting ) ) return $this->verification_error( $meeting_id, $group_id, 'lock' );
        $actual_id = self::positive_integer_value( $meeting->id ?? null );
        if ( null === $actual_id ) return $this->verification_error( $meeting_id, $group_id, 'lock' );
        if ( $actual_id !== $meeting_id ) return $this->conflict_error( $meeting_id, $group_id );
        $actual_group_id = self::positive_integer_value( $meeting->group_id ?? null );
        if ( null === $actual_group_id ) return $this->verification_error( $meeting_id, $group_id, 'lock' );
        if ( $actual_group_id !== $group_id ) return $this->conflict_error( $meeting_id, $group_id );

        foreach ( self::MEETING_FIELDS as $field ) {
            if ( ! property_exists( $meeting, $field ) || ! $this->valid_meeting_value( $field, $meeting->{$field} ) ) {
                return $this->verification_error( $meeting_id, $group_id, 'lock' );
            }
            if ( ! $this->meeting_values_match( $field, $expected->{$field}, $meeting->{$field} ) ) {
                return $this->conflict_error( $meeting_id, $group_id );
            }
        }

        return true;
    }

    private function valid_meeting_value( $field, $value ) {
        if ( null === $value ) return true;
        if ( in_array( $field, self::MEETING_NUMERIC_FIELDS, true ) ) {
            $integer = self::integer_value( $value );
            if ( null === $integer || $integer < 0 ) return false;
            return 'zoom_created' !== $field || in_array( $integer, [ 0, 1 ], true );
        }
        return is_string( $value );
    }

    private function meeting_values_match( $field, $expected, $actual ) {
        if ( null === $expected || null === $actual ) return null === $expected && null === $actual;
        if ( in_array( $field, self::MEETING_NUMERIC_FIELDS, true ) ) {
            return self::integer_value( $expected ) === self::integer_value( $actual );
        }
        return is_string( $expected ) && is_string( $actual ) && $expected === $actual;
    }

    private function read_locked_meeting( $wpdb, $meeting_id, $group_id ) {
        $wpdb->last_error = '';
        try {
            $meeting = ( new IARF_Meeting_Read_Store() )->find( $meeting_id, true );
        } catch ( Throwable $throwable ) {
            return $this->verification_error( $meeting_id, $group_id, 'lock' );
        }
        if ( ! empty( $wpdb->last_error ) ) return $this->verification_error( $meeting_id, $group_id, 'lock' );
        if ( is_wp_error( $meeting ) ) {
            if ( 'meeting_not_found' === $meeting->get_error_code() ) return $this->conflict_error( $meeting_id, $group_id );
            return $this->verification_error( $meeting_id, $group_id, 'lock' );
        }
        return $meeting;
    }

    private function read_locked_children( $wpdb, $table, $meeting_id, $group_id ) {
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                "SELECT * FROM %i WHERE meeting_id = %d ORDER BY id ASC FOR UPDATE",
                $table,
                $meeting_id
            );
            if ( ! is_string( $prepared ) ) return $this->verification_error( $meeting_id, $group_id, 'children' );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The table identifier and meeting ID are bound above.
            $rows = $wpdb->get_results( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->verification_error( $meeting_id, $group_id, 'children' );
        }

        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
            return $this->verification_error( $meeting_id, $group_id, 'children' );
        }

        $seen = [];
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) ) return $this->verification_error( $meeting_id, $group_id, 'children' );
            $row_id = self::positive_integer_value( $row->id ?? null );
            $row_meeting_id = self::positive_integer_value( $row->meeting_id ?? null );
            $row_group_id = self::positive_integer_value( $row->group_id ?? null );
            if ( null === $row_id || $row_meeting_id !== $meeting_id || $row_group_id !== $group_id || isset( $seen[ $row_id ] ) ) {
                return $this->verification_error( $meeting_id, $group_id, 'children' );
            }
            $seen[ $row_id ] = true;
        }

        return $rows;
    }

    private function scoped_delete( $wpdb, $table, $meeting_id, $group_id, $max_rows ) {
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'DELETE FROM %i WHERE meeting_id = %d AND group_id = %d',
                $table,
                $meeting_id,
                $group_id
            );
            if ( ! is_string( $prepared ) ) return $this->verification_error( $meeting_id, $group_id, 'delete' );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statement; table and scope values are bound above.
            $result = $wpdb->query( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->verification_error( $meeting_id, $group_id, 'delete' );
        }
        return $this->counted_result( $wpdb, $result, $meeting_id, $group_id, $max_rows );
    }

    private function delete_meeting( $wpdb, $meeting_id, $group_id ) {
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'DELETE FROM %i WHERE id = %d AND group_id = %d',
                $wpdb->prefix . 'iarf_group_meetings',
                $meeting_id,
                $group_id
            );
            if ( ! is_string( $prepared ) ) return $this->verification_error( $meeting_id, $group_id, 'delete' );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed statement; table and scope values are bound above.
            $result = $wpdb->query( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->verification_error( $meeting_id, $group_id, 'delete' );
        }
        return $this->counted_result( $wpdb, $result, $meeting_id, $group_id, 1 );
    }

    private function counted_result( $wpdb, $result, $meeting_id, $group_id, $max_rows ) {
        if ( ! empty( $wpdb->last_error ) || ! is_int( $result ) || $result < 0 || $result > $max_rows ) {
            return $this->verification_error( $meeting_id, $group_id, 'delete' );
        }
        return $result;
    }

    private function verify_all_absent( $wpdb, $meeting_id ) {
        $meeting_exists = $this->meeting_exists_globally( $wpdb, $meeting_id );
        if ( is_wp_error( $meeting_exists ) ) return $meeting_exists;
        if ( $meeting_exists ) return false;

        foreach (
            [
                $wpdb->prefix . 'iarf_group_meeting_artifacts',
                $wpdb->prefix . 'iarf_group_meeting_participants',
            ] as $table
        ) {
            $child_exists = $this->child_exists_globally( $wpdb, $table, $meeting_id );
            if ( is_wp_error( $child_exists ) ) return $child_exists;
            if ( $child_exists ) return false;
        }
        return true;
    }

    private function meeting_exists_globally( $wpdb, $meeting_id ) {
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'SELECT id FROM %i WHERE id = %d LIMIT 1',
                $wpdb->prefix . 'iarf_group_meetings',
                $meeting_id
            );
            if ( ! is_string( $prepared ) ) return $this->verification_error( $meeting_id, null, 'verify' );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed global ID lookup binds its table and meeting ID above.
            $found = $wpdb->get_var( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->verification_error( $meeting_id, null, 'verify' );
        }
        return $this->global_row_result( $wpdb, $found, $meeting_id );
    }

    private function child_exists_globally( $wpdb, $table, $meeting_id ) {
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'SELECT id FROM %i WHERE meeting_id = %d LIMIT 1',
                $table,
                $meeting_id
            );
            if ( ! is_string( $prepared ) ) return $this->verification_error( $meeting_id, null, 'verify' );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed global child lookup binds its table and meeting ID above.
            $found = $wpdb->get_var( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->verification_error( $meeting_id, null, 'verify' );
        }
        return $this->global_row_result( $wpdb, $found, $meeting_id );
    }

    private function global_row_result( $wpdb, $found, $meeting_id ) {
        if ( ! empty( $wpdb->last_error ) ) return $this->verification_error( $meeting_id, null, 'verify' );
        if ( null === $found ) return false;
        if ( null === self::positive_integer_value( $found ) ) return $this->verification_error( $meeting_id, null, 'verify' );
        return true;
    }

    private function tables_are_transactional( $wpdb ) {
        $tables = [
            $wpdb->prefix . 'iarf_group_meetings',
            $wpdb->prefix . 'iarf_group_meeting_artifacts',
            $wpdb->prefix . 'iarf_group_meeting_participants',
        ];
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'SELECT TABLE_NAME AS table_name, ENGINE AS table_engine
                 FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s)',
                $tables[0],
                $tables[1],
                $tables[2]
            );
            if ( ! is_string( $prepared ) ) return false;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The three fixed current-prefix table names are bound above.
            $rows = $wpdb->get_results( $prepared );
        } catch ( Throwable $throwable ) {
            return false;
        }
        if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) || 3 !== count( $rows ) ) return false;

        $engines = [];
        foreach ( $rows as $row ) {
            if ( ! is_object( $row ) || ! is_string( $row->table_name ?? null ) || ! is_string( $row->table_engine ?? null ) ) return false;
            if ( ! in_array( $row->table_name, $tables, true ) || isset( $engines[ $row->table_name ] ) ) return false;
            $engines[ $row->table_name ] = strtolower( $row->table_engine );
        }

        foreach ( $tables as $table ) {
            if ( 'innodb' !== ( $engines[ $table ] ?? null ) ) return false;
        }
        return true;
    }

    /** Return true for an active transaction, false for idle, or null when unknown. */
    private function transaction_state( $wpdb ) {
        $previous_suppression = null;
        try {
            $wpdb->last_error = '';
            $autocommit = $wpdb->get_var( 'SELECT @@session.autocommit' );
            if ( ! empty( $wpdb->last_error ) || ! in_array( $autocommit, [ 1, '1' ], true ) ) return null;

            $name = 'iarf_meeting_delete_probe_' . bin2hex( random_bytes( 16 ) );
            $previous_suppression = $wpdb->suppress_errors( true );
            $wpdb->last_error = '';
            $savepoint_sql = $wpdb->prepare( 'SAVEPOINT %i', $name );
            if ( ! is_string( $savepoint_sql ) ) return null;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only the generated safe identifier is bound above.
            $saved = $wpdb->query( $savepoint_sql );
            if ( ! is_int( $saved ) || $saved < 0 || ! empty( $wpdb->last_error ) ) return null;

            $wpdb->last_error = '';
            $release_sql = $wpdb->prepare( 'RELEASE SAVEPOINT %i', $name );
            if ( ! is_string( $release_sql ) ) return null;
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The same generated safe identifier is bound above.
            $released = $wpdb->query( $release_sql );
            if ( is_int( $released ) && $released >= 0 && empty( $wpdb->last_error ) ) return true;
            if ( false !== $released && empty( $wpdb->last_error ) ) return null;

            $wpdb->last_error = '';
            $diagnostic = $wpdb->get_row( 'SHOW ERRORS LIMIT 1', ARRAY_A );
            if ( ! empty( $wpdb->last_error ) || ! is_array( $diagnostic ) ) return null;
            return in_array( $diagnostic['Code'] ?? null, [ 1305, '1305' ], true ) ? false : null;
        } catch ( Throwable $throwable ) {
            return null;
        } finally {
            $wpdb->last_error = '';
            if ( is_bool( $previous_suppression ) ) {
                try {
                    $wpdb->suppress_errors( $previous_suppression );
                } catch ( Throwable $throwable ) {
                    $wpdb->last_error = '';
                }
            }
        }
    }

    /**
     * Start only from a proven idle connection. Any transaction now present is ours.
     *
     * @return array{started:bool,rollback_verified:bool}
     */
    private function start_owned_transaction( $wpdb ) {
        $wpdb->last_error = '';
        try {
            $result = $wpdb->query( 'START TRANSACTION' );
        } catch ( Throwable $throwable ) {
            $result = null;
        }
        $start_ok = is_int( $result ) && $result >= 0 && empty( $wpdb->last_error );
        $state = $this->transaction_state( $wpdb );
        if ( $start_ok && true === $state ) return [ 'started' => true, 'rollback_verified' => true ];

        // The connection was proven idle immediately before our START attempt,
        // so a rollback cannot cancel caller-owned work.
        $rollback_verified = $this->rollback_owned_transaction( $wpdb );
        return [ 'started' => false, 'rollback_verified' => $rollback_verified ];
    }

    private function commit_owned_transaction( $wpdb ) {
        $wpdb->last_error = '';
        try {
            $result = $wpdb->query( 'COMMIT AND NO CHAIN NO RELEASE' );
        } catch ( Throwable $throwable ) {
            $result = null;
        }
        $commit_ok = is_int( $result ) && $result >= 0 && empty( $wpdb->last_error );
        $state = $this->transaction_state( $wpdb );
        return $commit_ok && false === $state;
    }

    private function rollback_owned_transaction( $wpdb ) {
        $wpdb->last_error = '';
        try {
            $result = $wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
        } catch ( Throwable $throwable ) {
            $result = null;
        }
        $rollback_ok = is_int( $result ) && $result >= 0 && empty( $wpdb->last_error );
        $state = $this->transaction_state( $wpdb );
        return $rollback_ok && false === $state;
    }

    private function rollback_and_return( $wpdb, $error, $meeting_id, $group_id ) {
        if ( ! is_wp_error( $error ) ) $error = $this->verification_error( $meeting_id, $group_id, 'rollback' );
        if ( ! $this->rollback_owned_transaction( $wpdb ) ) {
            return $this->with_error_data( $error, [ 'rollback_failed' => true ] );
        }
        return $error;
    }

    private function invalid_error( $meeting_id, $group_id ) {
        $data = [ 'status' => 400, 'retryable' => false ];
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_deletion_invalid', __( 'The meeting deletion request is invalid.', 'iarf-network' ), $data );
    }

    private function conflict_error( $meeting_id, $group_id ) {
        $data = [ 'status' => 409, 'retryable' => false ];
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_deletion_conflict', __( 'The meeting changed during deletion. Refresh it before trying again.', 'iarf-network' ), $data );
    }

    private function verification_error( $meeting_id, $group_id, $stage, $primary_unknown = false ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'stage' => $stage,
        ];
        if ( $primary_unknown ) $data['primary_state'] = 'unknown';
        $this->add_ids( $data, $meeting_id, $group_id );
        return new WP_Error( 'meeting_deletion_failed', __( 'Could not verify meeting deletion.', 'iarf-network' ), $data );
    }

    private function with_error_data( WP_Error $error, array $extra ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) $data = [];
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), array_merge( $data, $extra ) );
    }

    private function add_ids( array &$data, $meeting_id, $group_id ) {
        if ( null !== $meeting_id && $meeting_id > 0 ) $data['meeting_id'] = (int) $meeting_id;
        if ( null !== $group_id && $group_id > 0 ) $data['group_id'] = (int) $group_id;
    }

    private static function integer_value( $value ) {
        if ( is_int( $value ) ) return $value;
        if ( ! is_string( $value ) || ! preg_match( '/^-?[0-9]+$/D', $value ) ) return null;
        $negative = '-' === $value[0];
        $digits = $negative ? substr( $value, 1 ) : $value;
        $digits = ltrim( $digits, '0' );
        if ( '' === $digits ) return 0;
        $limit = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) return null;
        $integer = (int) $digits;
        return $negative ? -$integer : $integer;
    }

    private static function positive_integer_value( $value ) {
        $integer = self::integer_value( $value );
        return null !== $integer && $integer > 0 ? $integer : null;
    }
}
