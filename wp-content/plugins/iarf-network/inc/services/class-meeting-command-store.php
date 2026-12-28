<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';

/** Checked writes and scheduling-poll reads for canonical group meetings. */
final class IARF_Meeting_Command_Store {
    private const WRITE_FIELDS = [
        'updated_by',
        'updated_at',
        'title',
        'description',
        'announcement',
        'type_id',
        'start_at',
        'status',
        'duration_minutes',
        'timezone',
        'export_to_calendar',
        'calendar_audience',
        'share_zoom_with_calendar',
        'calendar_category_id',
        'notify_all',
        'notification_audience',
        'reminders_json',
        'zoom_meeting_id',
        'zoom_join_url',
        'zoom_start_url',
        'zoom_passcode',
        'zoom_created',
        'scheduled_poll_option',
        'scheduling_poll_id',
        'storage_provider',
        'local_storage_key',
        'gdrive_parent_id',
        'gdrive_folder_id',
        'gdrive_folder_name',
        'activity_id',
    ];

    private const NUMERIC_FIELDS = [
        'group_id',
        'updated_by',
        'created_by',
        'type_id',
        'duration_minutes',
        'export_to_calendar',
        'share_zoom_with_calendar',
        'calendar_category_id',
        'notify_all',
        'zoom_created',
        'publish_activity',
        'scheduling_poll_id',
        'activity_id',
    ];

    private const CREATE_FIELDS = [
        'group_id',
        'type_id',
        'title',
        'description',
        'announcement',
        'status',
        'start_at',
        'timezone',
        'duration_minutes',
        'zoom_meeting_id',
        'zoom_join_url',
        'zoom_start_url',
        'zoom_passcode',
        'zoom_created',
        'export_to_calendar',
        'calendar_audience',
        'share_zoom_with_calendar',
        'calendar_category_id',
        'notify_all',
        'notification_audience',
        'reminders_json',
        'publish_activity',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
    ];

    /** Insert and verify one canonical group meeting. */
    public function create( array $data ) {
        if ( array_key_exists( 'notification_audience', $data ) && ! in_array( $data['notification_audience'], [ 'group', 'selected' ], true ) ) return $this->create_invalid_error();
        foreach ( $data as $field => $value ) {
            if (
                ! is_string( $field )
                || ! in_array( $field, self::CREATE_FIELDS, true )
                || ( ! is_scalar( $value ) && null !== $value )
                || (
                    null !== $value
                    && in_array( $field, self::NUMERIC_FIELDS, true )
                    && null === self::integer_value( $value )
                )
            ) {
                return $this->create_invalid_error();
            }
        }

        $group_id = self::positive_integer_value( $data['group_id'] ?? null );
        if ( null === $group_id ) return $this->create_invalid_error();
        foreach ( [ 'created_by', 'updated_by' ] as $field ) {
            if ( array_key_exists( $field, $data ) && null === self::positive_integer_value( $data[ $field ] ) ) {
                return $this->create_invalid_error();
            }
        }

        $insert_data = $data;
        $now = current_time( 'mysql', true );
        if ( ! array_key_exists( 'created_at', $insert_data ) ) $insert_data['created_at'] = $now;
        if ( ! array_key_exists( 'updated_at', $insert_data ) ) $insert_data['updated_at'] = $now;
        $formats = [];
        foreach ( $insert_data as $field => $value ) {
            $numeric = in_array( $field, self::NUMERIC_FIELDS, true );
            $formats[] = $numeric ? '%d' : '%s';
            if ( $numeric && null !== $value ) {
                $insert_data[ $field ] = self::integer_value( $value );
            }
        }

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_group_meetings';
        $wpdb->last_error = '';
        $wpdb->insert_id = 0;
        $insert_threw = false;
        try {
            $inserted = $wpdb->insert( $table, $insert_data, $formats );
        } catch ( Throwable $throwable ) {
            $inserted = null;
            $insert_threw = true;
        }

        $meeting_id = self::positive_integer_value( $wpdb->insert_id ?? null );
        if ( $insert_threw || 1 !== $inserted || ! empty( $wpdb->last_error ) || null === $meeting_id ) {
            return $this->create_failed_error( $group_id, $meeting_id );
        }

        $wpdb->last_error = '';
        try {
            $canonical = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        } catch ( Throwable $throwable ) {
            return $this->create_read_failed_error( $group_id, $meeting_id );
        }
        if (
            ! empty( $wpdb->last_error )
            || is_wp_error( $canonical )
            || ! is_object( $canonical )
            || null === self::positive_integer_value( $canonical->id ?? null )
            || self::positive_integer_value( $canonical->id ) !== $meeting_id
            || self::positive_integer_value( $canonical->group_id ?? null ) !== $group_id
        ) {
            return $this->create_read_failed_error( $group_id, $meeting_id );
        }
        foreach ( $data as $field => $desired ) {
            if ( ! property_exists( $canonical, $field ) || ! $this->values_match( $field, $desired, $canonical->{$field} ) ) {
                return $this->create_read_failed_error( $group_id, $meeting_id );
            }
        }

        return $canonical;
    }

    /** Validate primary changes without reading or writing a meeting. */
    public function validate_changes( array $data ) {
        if ( array_key_exists( 'notification_audience', $data ) && ! in_array( $data['notification_audience'], [ 'group', 'selected' ], true ) ) {
            return new WP_Error( 'meeting_write_invalid', __( 'The meeting update contains unsupported fields or values.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        foreach ( $data as $field => $value ) {
            if (
                ! is_string( $field )
                || ! in_array( $field, self::WRITE_FIELDS, true )
                || ( ! is_scalar( $value ) && null !== $value )
                || (
                    null !== $value
                    && in_array( $field, self::NUMERIC_FIELDS, true )
                    && ! is_numeric( $value )
                )
            ) {
                return new WP_Error(
                    'meeting_write_invalid',
                    __( 'The meeting update contains unsupported fields or values.', 'iarf-network' ),
                    [ 'status' => 400 ]
                );
            }
        }
        return true;
    }

    /** Check an observed command snapshot before an external resource effect. */
    public function assert_unchanged( $expected, $canonical, array $fields ) {
        $meeting_id = is_object( $expected ) ? self::positive_integer_value( $expected->id ?? null ) : null;
        $group_id = is_object( $expected ) ? self::positive_integer_value( $expected->group_id ?? null ) : null;
        if ( null === $meeting_id || null === $group_id || ! is_object( $canonical ) ) {
            return $this->write_failed_error( $meeting_id ?? 0, $group_id ?? 0 );
        }
        if (
            self::positive_integer_value( $canonical->id ?? null ) !== $meeting_id
            || self::positive_integer_value( $canonical->group_id ?? null ) !== $group_id
        ) {
            return $this->write_conflict_error( $meeting_id, $group_id );
        }
        foreach ( $fields as $field ) {
            if ( ! is_string( $field ) || ! in_array( $field, self::WRITE_FIELDS, true ) ) {
                return new WP_Error( 'meeting_write_invalid', __( 'The meeting update contains unsupported fields or values.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            if ( ! property_exists( $expected, $field ) || ! property_exists( $canonical, $field ) ) {
                return $this->write_failed_error( $meeting_id, $group_id );
            }
            if ( ! $this->values_match( $field, $expected->{$field}, $canonical->{$field} ) ) {
                return $this->write_conflict_error( $meeting_id, $group_id );
            }
        }
        return true;
    }

    /** Compare-and-save a scoped command, then verify canonical state.
     * @return object|WP_Error
     */
    public function save( $meeting, array $data ) {
        if ( ! is_object( $meeting ) ) {
            return new WP_Error( 'meeting_write_failed', __( 'Could not save the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        $meeting_id = (int) ( $meeting->id ?? 0 );
        $group_id = (int) ( $meeting->group_id ?? 0 );
        if ( $meeting_id < 1 || $group_id < 1 ) {
            return new WP_Error( 'meeting_write_failed', __( 'Could not save the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        $validated = $this->validate_changes( $data );
        if ( is_wp_error( $validated ) ) return $validated;
        if ( empty( $data ) ) {
            return new WP_Error(
                'meeting_write_invalid',
                __( 'The meeting update contains no writable fields.', 'iarf-network' ),
                [ 'status' => 400 ]
            );
        }

        $guard_fields = array_values( array_unique( array_merge(
            array_keys( $data ),
            [ 'status', 'start_at', 'scheduling_poll_id' ]
        ) ) );
        foreach ( $guard_fields as $field ) {
            if ( ! property_exists( $meeting, $field ) ) {
                return $this->write_failed_error( $meeting_id, $group_id );
            }
        }

        global $wpdb;
        $set_clauses = [];
        $bind_values = [];
        foreach ( $data as $field => $value ) {
            if ( null === $value ) {
                $set_clauses[] = $field . ' = NULL';
            } elseif ( in_array( $field, self::NUMERIC_FIELDS, true ) ) {
                $set_clauses[] = $field . ' = %d';
                $bind_values[] = (int) $value;
            } else {
                $set_clauses[] = $field . ' = %s';
                $bind_values[] = (string) $value;
            }
        }
        $changes = false;
        foreach ( $data as $field => $value ) {
            if ( ! $this->values_match( $field, $value, $meeting->{$field} ?? null ) ) $changes = true;
        }
        if ( $changes && ! array_key_exists( 'updated_at', $data ) ) {
            $set_clauses[] = 'updated_at = %s';
            $bind_values[] = current_time( 'mysql', true );
        }

        $where_clauses = [ 'id = %d', 'group_id = %d' ];
        $bind_values[] = $meeting_id;
        $bind_values[] = $group_id;
        foreach ( $guard_fields as $field ) {
            $value = $meeting->{$field};
            if ( null === $value ) {
                $where_clauses[] = $field . ' IS NULL';
            } elseif (
                'scheduling_poll_id' === $field
                || in_array( $field, self::NUMERIC_FIELDS, true )
            ) {
                if ( ! is_numeric( $value ) ) {
                    return $this->write_failed_error( $meeting_id, $group_id );
                }
                $where_clauses[] = $field . ' = %d';
                $bind_values[] = (int) $value;
            } else {
                if ( ! is_scalar( $value ) ) {
                    return $this->write_failed_error( $meeting_id, $group_id );
                }
                $where_clauses[] = 'CAST(' . $field . ' AS BINARY) = CAST(%s AS BINARY)';
                $bind_values[] = (string) $value;
            }
        }
        $sql = 'UPDATE ' . $wpdb->prefix . 'iarf_group_meetings'
            . ' SET ' . implode( ', ', $set_clauses )
            . ' WHERE ' . implode( ' AND ', $where_clauses );

        $wpdb->last_error = '';
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Identifiers come only from WRITE_FIELDS and fixed guards; every non-NULL value has a bound placeholder.
            $prepared = $wpdb->prepare( $sql, $bind_values );
            if ( ! is_string( $prepared ) ) return $this->write_failed_error( $meeting_id, $group_id );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The assembled statement was prepared with its complete bound-value array immediately above.
            $updated = $wpdb->query( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->write_failed_error( $meeting_id, $group_id );
        }
        if (
            ! is_int( $updated )
            || ! in_array( $updated, [ 0, 1 ], true )
            || ! empty( $wpdb->last_error )
        ) {
            return $this->write_failed_error( $meeting_id, $group_id );
        }

        try {
            $canonical = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        } catch ( Throwable $throwable ) {
            return $this->write_read_failed_error( $meeting_id, $group_id );
        }
        if ( is_wp_error( $canonical ) ) {
            if ( 'meeting_not_found' === $canonical->get_error_code() ) {
                return new WP_Error(
                    'meeting_not_found',
                    __( 'Meeting not found.', 'iarf-network' ),
                    [
                        'status' => 404,
                        'retryable' => false,
                        'meeting_id' => $meeting_id,
                        'group_id' => $group_id,
                        'reconciliation_required' => true,
                    ]
                );
            }
            return $this->write_read_failed_error( $meeting_id, $group_id );
        }
        if (
            ! is_object( $canonical )
            || ! property_exists( $canonical, 'id' )
            || ! property_exists( $canonical, 'group_id' )
            || (int) $canonical->id !== $meeting_id
            || (int) $canonical->group_id !== $group_id
        ) {
            return $this->write_read_failed_error( $meeting_id, $group_id );
        }

        foreach ( $data as $field => $desired ) {
            if ( ! property_exists( $canonical, $field ) ) {
                return $this->write_read_failed_error( $meeting_id, $group_id );
            }
            if ( ! $this->values_match( $field, $desired, $canonical->{$field} ) ) {
                return $this->write_conflict_error( $meeting_id, $group_id );
            }
        }

        return $canonical;
    }

    /** Verify and link a newly created open scheduling poll to its meeting. */
    public function link_scheduling_poll( $meeting, $poll_id ) {
        if ( ! is_object( $meeting ) ) return $this->poll_link_failed_error();
        $meeting_id = self::positive_integer_value( $meeting->id ?? null );
        $group_id = self::positive_integer_value( $meeting->group_id ?? null );
        $poll_id = self::positive_integer_value( $poll_id );
        if (
            null === $meeting_id
            || null === $group_id
            || null === $poll_id
            || ! property_exists( $meeting, 'status' )
            || 'polling' !== $meeting->status
            || ! property_exists( $meeting, 'scheduling_poll_id' )
            || 0 !== self::integer_value( $meeting->scheduling_poll_id )
        ) {
            return $this->poll_link_failed_error();
        }

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_polls';
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare(
                'SELECT poll_id, meeting_id, bp_group_id, status FROM %i WHERE poll_id = %d AND meeting_id = %d AND bp_group_id = %d LIMIT 1',
                $table,
                $poll_id,
                $meeting_id,
                $group_id
            );
            if ( ! is_string( $prepared ) ) return $this->poll_link_failed_error();
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The prepared statement is type-checked and binds its table identifier and all three scope IDs.
            $poll = $wpdb->get_row( $prepared );
        } catch ( Throwable $throwable ) {
            return $this->poll_link_failed_error();
        }
        if (
            ! empty( $wpdb->last_error )
            || ! is_object( $poll )
            || self::positive_integer_value( $poll->poll_id ?? null ) !== $poll_id
            || self::positive_integer_value( $poll->meeting_id ?? null ) !== $meeting_id
            || self::positive_integer_value( $poll->bp_group_id ?? null ) !== $group_id
            || ! isset( $poll->status )
            || ! is_string( $poll->status )
            || 'open' !== $poll->status
        ) {
            return $this->poll_link_failed_error();
        }

        return $this->save( $meeting, [ 'scheduling_poll_id' => $poll_id ] );
    }

    /**
     * Report whether an active linked poll owns this meeting's schedule.
     *
     * @return bool|WP_Error
     */
    public function poll_controls_schedule( $meeting ) {
        $poll_id = is_object( $meeting ) ? (int) ( $meeting->scheduling_poll_id ?? 0 ) : 0;
        if ( $poll_id < 1 ) return false;

        $meeting_id = (int) ( $meeting->id ?? 0 );
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $sql = $wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}iarf_polls WHERE poll_id = %d AND meeting_id = %d",
                $poll_id,
                $meeting_id
            );
            if ( ! is_string( $sql ) ) {
                return $this->poll_read_failed_error();
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- This fixed SELECT binds the poll and meeting IDs through prepare above and rejects a malformed prepared statement.
            $linked_status = $wpdb->get_var( $sql );
        } catch ( Throwable $throwable ) {
            return $this->poll_read_failed_error();
        }
        if ( ! empty( $wpdb->last_error ) || ( null !== $linked_status && ! is_string( $linked_status ) ) ) {
            return $this->poll_read_failed_error();
        }

        return 'polling' === (string) ( $meeting->status ?? '' ) || 'open' === $linked_status;
    }

    private function values_match( $field, $desired, $actual ) {
        if ( null === $desired || null === $actual ) return null === $desired && null === $actual;
        if ( ! is_scalar( $desired ) || ! is_scalar( $actual ) ) return false;
        if ( in_array( $field, self::NUMERIC_FIELDS, true ) ) {
            if ( ! is_numeric( $desired ) || ! is_numeric( $actual ) ) return false;
            return (int) $desired === (int) $actual;
        }
        return (string) $desired === (string) $actual;
    }

    private function write_failed_error( $meeting_id, $group_id ) {
        return new WP_Error(
            'meeting_write_failed',
            __( 'Could not save the meeting.', 'iarf-network' ),
            [
                'status' => 503,
                'retryable' => true,
                'meeting_id' => (int) $meeting_id,
                'group_id' => (int) $group_id,
            ]
        );
    }

    private function write_read_failed_error( $meeting_id, $group_id ) {
        return new WP_Error(
            'meeting_write_read_failed',
            __( 'Could not verify the meeting after saving.', 'iarf-network' ),
            [
                'status' => 503,
                'retryable' => true,
                'meeting_id' => (int) $meeting_id,
                'group_id' => (int) $group_id,
                'reconciliation_required' => true,
            ]
        );
    }

    private function write_conflict_error( $meeting_id, $group_id ) {
        return new WP_Error(
            'meeting_write_conflict',
            __( 'The meeting changed while the update was being saved.', 'iarf-network' ),
            [
                'status' => 409,
                'retryable' => false,
                'meeting_id' => (int) $meeting_id,
                'group_id' => (int) $group_id,
                'reconciliation_required' => true,
            ]
        );
    }

    private function poll_read_failed_error() {
        return new WP_Error(
            'meeting_poll_read_failed',
            __( 'Could not verify the linked scheduling poll.', 'iarf-network' ),
            [ 'status' => 503 ]
        );
    }

    private function create_invalid_error() {
        return new WP_Error(
            'meeting_create_invalid',
            __( 'The meeting creation data is invalid.', 'iarf-network' ),
            [ 'status' => 400 ]
        );
    }

    private function create_failed_error( $group_id, $meeting_id = null ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'group_id' => (int) $group_id,
        ];
        if ( null !== $meeting_id ) $data['meeting_id'] = (int) $meeting_id;
        return new WP_Error( 'create_failed', __( 'Could not create meeting.', 'iarf-network' ), $data );
    }

    private function create_read_failed_error( $group_id, $meeting_id ) {
        return new WP_Error(
            'meeting_create_read_failed',
            __( 'Could not verify the created meeting.', 'iarf-network' ),
            [
                'status' => 503,
                'retryable' => false,
                'reconciliation_required' => true,
                'group_id' => (int) $group_id,
                'meeting_id' => (int) $meeting_id,
            ]
        );
    }

    private function poll_link_failed_error() {
        return new WP_Error(
            'meeting_poll_link_failed',
            __( 'Could not verify the scheduling poll link.', 'iarf-network' ),
            [ 'status' => 503, 'retryable' => false ]
        );
    }

    private static function positive_integer_value( $value ) {
        $integer = self::integer_value( $value );
        return null !== $integer && $integer > 0 ? $integer : null;
    }

    private static function integer_value( $value ) {
        if ( is_int( $value ) ) return $value;
        if ( ! is_string( $value ) || ! preg_match( '/^-?[0-9]+$/D', $value ) ) return null;

        $negative = '-' === $value[0];
        $digits = ltrim( $negative ? substr( $value, 1 ) : $value, '0' );
        if ( '' === $digits ) $digits = '0';
        $normalized = $negative && '0' !== $digits ? '-' . $digits : $digits;
        $limit = $negative ? substr( (string) PHP_INT_MIN, 1 ) : (string) PHP_INT_MAX;
        $magnitude = $negative ? substr( $normalized, 1 ) : $normalized;
        if ( strlen( $magnitude ) > strlen( $limit ) || ( strlen( $magnitude ) === strlen( $limit ) && strcmp( $magnitude, $limit ) > 0 ) ) {
            return null;
        }
        return (int) $normalized;
    }
}
