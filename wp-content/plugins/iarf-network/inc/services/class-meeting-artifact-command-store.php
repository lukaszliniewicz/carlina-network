<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-artifact-read-store.php';

/** Checked writes for canonical group meeting artifacts. */
final class IARF_Meeting_Artifact_Command_Store {
    private const CREATE_FIELDS = [
        'meeting_id', 'group_id', 'kind', 'title', 'provider', 'origin', 'file_id',
        'file_name', 'mime_type', 'url', 'path', 'size', 'shared_with_calendar',
        'sort_order', 'created_by', 'created_at', 'updated_at',
    ];

    private const WRITE_FIELDS = [
        'title', 'kind', 'shared_with_calendar', 'sort_order', 'updated_at',
        'media_object_uuid',
    ];

    private const INTEGER_FIELDS = [
        'meeting_id', 'group_id', 'size', 'shared_with_calendar', 'sort_order', 'created_by',
    ];

    private const RESOURCE_GUARDS = [
        'provider', 'origin', 'file_id', 'path', 'media_object_uuid', 'updated_at',
    ];

    private const DELETE_GUARDS = [
        'kind', 'title', 'provider', 'origin', 'file_id', 'file_name', 'mime_type',
        'url', 'path', 'size', 'media_object_uuid', 'shared_with_calendar', 'sort_order', 'updated_at',
    ];

    /** Insert one artifact and verify the scoped canonical row. */
    public function create( array $data ) {
        $meeting_id = self::positive_integer_value( $data['meeting_id'] ?? null );
        $group_id = self::positive_integer_value( $data['group_id'] ?? null );
        $invalid = $this->validate_data( $data, self::CREATE_FIELDS );
        if ( is_wp_error( $invalid ) ) return $this->invalid_error( $meeting_id, $group_id );
        if ( null === $meeting_id || null === $group_id ) return $this->invalid_error( $meeting_id, $group_id );
        $now = current_time( 'mysql', true );
        if ( ! array_key_exists( 'created_at', $data ) ) $data['created_at'] = $now;
        if ( ! array_key_exists( 'updated_at', $data ) ) $data['updated_at'] = $now;

        foreach ( $data as $field => $value ) {
            if ( in_array( $field, self::INTEGER_FIELDS, true ) && null !== $value ) {
                $data[ $field ] = self::integer_value( $value );
            }
        }

        $formats = [];
        foreach ( $data as $field => $value ) {
            $formats[] = in_array( $field, self::INTEGER_FIELDS, true ) ? '%d' : '%s';
            if ( null !== $value && ! in_array( $field, self::INTEGER_FIELDS, true ) ) $data[ $field ] = (string) $value;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_group_meeting_artifacts';
        $wpdb->last_error = '';
        $wpdb->insert_id = 0;
        $threw = false;
        try {
            $inserted = $wpdb->insert( $table, $data, $formats );
        } catch ( Throwable $throwable ) {
            $inserted = null;
            $threw = true;
        }

        $artifact_id = self::positive_integer_value( $wpdb->insert_id ?? null );
        if ( $threw || 1 !== $inserted || ! empty( $wpdb->last_error ) || null === $artifact_id ) {
            return $this->create_failed_error( $meeting_id, $group_id, $artifact_id );
        }

        $artifact = $this->find_scoped( $artifact_id, $meeting_id, $group_id );
        if ( is_wp_error( $artifact ) || ! $this->same_scope( $artifact, $artifact_id, $meeting_id, $group_id ) ) {
            return $this->create_read_failed_error( $artifact_id, $meeting_id, $group_id );
        }
        foreach ( $data as $field => $expected ) {
            if ( ! property_exists( $artifact, $field ) || ! $this->values_match( $field, $expected, $artifact->{$field} ) ) {
                return $this->create_read_failed_error( $artifact_id, $meeting_id, $group_id );
            }
        }

        return $artifact;
    }

    /** Compare-and-save an artifact, then verify both requested values and its resource identity. */
    public function save( $expected, array $data ) {
        $ids = $this->scope_ids( $expected );
        if ( is_wp_error( $ids ) ) return $ids;
        [ $artifact_id, $meeting_id, $group_id ] = $ids;
        if ( empty( $data ) ) return $this->invalid_error( $meeting_id, $group_id, $artifact_id );

        $invalid = $this->validate_data( $data, self::WRITE_FIELDS );
        if ( is_wp_error( $invalid ) ) return $invalid;
        if ( ! array_key_exists( 'updated_at', $data ) ) $data['updated_at'] = current_time( 'mysql', true );
        $invalid = $this->validate_data( $data, self::WRITE_FIELDS );
        if ( is_wp_error( $invalid ) ) return $invalid;

        $guard_fields = array_values( array_unique( array_merge( array_keys( $data ), self::RESOURCE_GUARDS ) ) );
        foreach ( $guard_fields as $field ) {
            if ( ! property_exists( $expected, $field ) ) return $this->write_failed_error( $artifact_id, $meeting_id, $group_id, false );
            if ( ! $this->valid_guard_value( $field, $expected->{$field} ) ) return $this->write_failed_error( $artifact_id, $meeting_id, $group_id, false );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_group_meeting_artifacts';
        $set = [];
        $binds = [ $table ];
        foreach ( $data as $field => $value ) {
            if ( null === $value ) {
                $set[] = $field . ' = NULL';
            } elseif ( in_array( $field, self::INTEGER_FIELDS, true ) ) {
                $set[] = $field . ' = %d';
                $binds[] = self::integer_value( $value );
            } else {
                $set[] = $field . ' = %s';
                $binds[] = (string) $value;
            }
        }

        $where = [ 'id = %d', 'meeting_id = %d', 'group_id = %d' ];
        $binds[] = $artifact_id;
        $binds[] = $meeting_id;
        $binds[] = $group_id;
        foreach ( $guard_fields as $field ) {
            $value = $expected->{$field};
            $this->append_guard( $where, $binds, $field, $value );
        }

        $sql = 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where );
        $updated = $this->run_query( $sql, $binds );
        if ( is_wp_error( $updated ) ) return $this->write_failed_error( $artifact_id, $meeting_id, $group_id, true );

        $artifact = $this->find_scoped( $artifact_id, $meeting_id, $group_id );
        if ( is_wp_error( $artifact ) || ! $this->same_scope( $artifact, $artifact_id, $meeting_id, $group_id ) ) {
            return $this->write_failed_error( $artifact_id, $meeting_id, $group_id, 1 === $updated );
        }

        foreach ( $data as $field => $desired ) {
            if ( ! property_exists( $artifact, $field ) || ! $this->values_match( $field, $desired, $artifact->{$field} ) ) {
                return $this->write_conflict_error( $artifact_id, $meeting_id, $group_id, 1 === $updated );
            }
        }
        foreach ( self::RESOURCE_GUARDS as $field ) {
            if ( array_key_exists( $field, $data ) ) continue;
            if ( ! property_exists( $artifact, $field ) || ! $this->values_match( $field, $expected->{$field}, $artifact->{$field} ) ) {
                return $this->write_conflict_error( $artifact_id, $meeting_id, $group_id, 1 === $updated );
            }
        }

        return $artifact;
    }

    /** Delete only the exact observed artifact, then verify absence across all scopes. */
    public function delete( $expected ) {
        $ids = $this->scope_ids( $expected );
        if ( is_wp_error( $ids ) ) return $ids;
        [ $artifact_id, $meeting_id, $group_id ] = $ids;
        foreach ( self::DELETE_GUARDS as $field ) {
            if ( ! property_exists( $expected, $field ) ) return $this->delete_failed_error( $artifact_id, $meeting_id, $group_id, false );
            if ( ! $this->valid_guard_value( $field, $expected->{$field} ) ) return $this->delete_failed_error( $artifact_id, $meeting_id, $group_id, false );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_group_meeting_artifacts';
        $where = [ 'id = %d', 'meeting_id = %d', 'group_id = %d' ];
        $binds = [ $table, $artifact_id, $meeting_id, $group_id ];
        foreach ( self::DELETE_GUARDS as $field ) {
            $this->append_guard( $where, $binds, $field, $expected->{$field} );
        }

        $sql = 'DELETE FROM %i WHERE ' . implode( ' AND ', $where );
        $deleted = $this->run_query( $sql, $binds );
        if ( is_wp_error( $deleted ) ) return $this->delete_failed_error( $artifact_id, $meeting_id, $group_id, true );

        $still_exists = $this->find_global_id( $artifact_id );
        if ( is_wp_error( $still_exists ) ) return $this->delete_failed_error( $artifact_id, $meeting_id, $group_id, 1 === $deleted );
        if ( $still_exists ) return $this->delete_conflict_error( $artifact_id, $meeting_id, $group_id, 1 === $deleted );

        return true;
    }

    /** Verify that an artifact ID is absent globally after a separate deletion. */
    public function assert_absent( $expected ) {
        $ids = $this->scope_ids( $expected );
        if ( is_wp_error( $ids ) ) return $ids;
        [ $artifact_id, $meeting_id, $group_id ] = $ids;

        $still_exists = $this->find_global_id( $artifact_id );
        if ( is_wp_error( $still_exists ) ) {
            return $this->delete_failed_error( $artifact_id, $meeting_id, $group_id, false );
        }
        if ( $still_exists ) {
            return $this->delete_conflict_error( $artifact_id, $meeting_id, $group_id, false );
        }
        return true;
    }

    private function validate_data( array $data, array $allowed_fields ) {
        foreach ( $data as $field => $value ) {
            if (
                ! is_string( $field )
                || ! in_array( $field, $allowed_fields, true )
                || ( ! is_scalar( $value ) && null !== $value )
                || ( null !== $value && in_array( $field, self::INTEGER_FIELDS, true ) && null === self::integer_value( $value ) )
            ) {
                return $this->invalid_error( null, null );
            }
        }
        return true;
    }

    private function scope_ids( $artifact ) {
        if ( ! is_object( $artifact ) ) return $this->invalid_error( null, null );
        $artifact_id = self::positive_integer_value( $artifact->id ?? null );
        $meeting_id = self::positive_integer_value( $artifact->meeting_id ?? null );
        $group_id = self::positive_integer_value( $artifact->group_id ?? null );
        if ( null === $artifact_id || null === $meeting_id || null === $group_id ) return $this->invalid_error( $meeting_id, $group_id, $artifact_id );
        return [ $artifact_id, $meeting_id, $group_id ];
    }

    private function append_guard( array &$where, array &$binds, $field, $value ) {
        if ( null === $value ) {
            $where[] = $field . ' IS NULL';
        } elseif ( in_array( $field, self::INTEGER_FIELDS, true ) ) {
            $integer = self::integer_value( $value );
            $where[] = $field . ' = %d';
            $binds[] = $integer;
        } else {
            $where[] = 'CAST(' . $field . ' AS BINARY) = CAST(%s AS BINARY)';
            $binds[] = (string) $value;
        }
    }

    private function valid_guard_value( $field, $value ) {
        if ( null === $value ) return true;
        if ( ! is_scalar( $value ) ) return false;
        return ! in_array( $field, self::INTEGER_FIELDS, true ) || null !== self::integer_value( $value );
    }

    private function run_query( $sql, array $binds ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Only fixed whitelisted columns form SQL; table and non-NULL values have bound placeholders.
            $prepared = $wpdb->prepare( $sql, $binds );
            if ( ! is_string( $prepared ) ) return new WP_Error( 'meeting_artifact_sql_failed', __( 'Artifact storage could not be verified.', 'iarf-network' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed columns and every value are bound through prepare above.
            $result = $wpdb->query( $prepared );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'meeting_artifact_sql_failed', __( 'Artifact storage could not be verified.', 'iarf-network' ) );
        }
        if ( ! empty( $wpdb->last_error ) || ! is_int( $result ) || ! in_array( $result, [ 0, 1 ], true ) ) {
            return new WP_Error( 'meeting_artifact_sql_failed', __( 'Artifact storage could not be verified.', 'iarf-network' ) );
        }
        return $result;
    }

    private function find_scoped( $artifact_id, $meeting_id, $group_id ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $artifact = ( new IARF_Meeting_Artifact_Read_Store() )->find( $artifact_id, $meeting_id, $group_id );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'meeting_artifacts_read_failed', __( 'Could not load meeting artifacts.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
        }
        if ( ! empty( $wpdb->last_error ) ) return new WP_Error( 'meeting_artifacts_read_failed', __( 'Could not load meeting artifacts.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
        return $artifact;
    }

    private function find_global_id( $artifact_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_group_meeting_artifacts';
        $wpdb->last_error = '';
        try {
            $prepared = $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d LIMIT 1', $table, $artifact_id );
            if ( ! is_string( $prepared ) ) return new WP_Error( 'meeting_artifact_delete_read_failed', __( 'Could not verify artifact deletion.', 'iarf-network' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The fixed global existence query binds its table and primary key above.
            $found = $wpdb->get_var( $prepared );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'meeting_artifact_delete_read_failed', __( 'Could not verify artifact deletion.', 'iarf-network' ) );
        }
        if ( ! empty( $wpdb->last_error ) || ( null !== $found && null === self::positive_integer_value( $found ) ) ) {
            return new WP_Error( 'meeting_artifact_delete_read_failed', __( 'Could not verify artifact deletion.', 'iarf-network' ) );
        }
        return null !== $found;
    }

    private function same_scope( $artifact, $artifact_id, $meeting_id, $group_id ) {
        return is_object( $artifact )
            && self::positive_integer_value( $artifact->id ?? null ) === $artifact_id
            && self::positive_integer_value( $artifact->meeting_id ?? null ) === $meeting_id
            && self::positive_integer_value( $artifact->group_id ?? null ) === $group_id;
    }

    private function values_match( $field, $expected, $actual ) {
        if ( null === $expected || null === $actual ) return null === $expected && null === $actual;
        if ( ! is_scalar( $expected ) || ! is_scalar( $actual ) ) return false;
        if ( in_array( $field, self::INTEGER_FIELDS, true ) ) {
            $expected_integer = self::integer_value( $expected );
            $actual_integer = self::integer_value( $actual );
            return null !== $expected_integer && $expected_integer === $actual_integer;
        }
        return (string) $expected === (string) $actual;
    }

    private function invalid_error( $meeting_id, $group_id, $artifact_id = null ) {
        $data = [ 'status' => 400, 'retryable' => false ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_invalid', __( 'The meeting artifact data is invalid.', 'iarf-network' ), $data );
    }

    private function create_failed_error( $meeting_id, $group_id, $artifact_id ) {
        $data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'reconciliation_stage' => 'artifact_reference' ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_create_failed', __( 'Could not verify the meeting artifact after saving.', 'iarf-network' ), $data );
    }

    private function create_read_failed_error( $artifact_id, $meeting_id, $group_id ) {
        $data = [ 'status' => 503, 'retryable' => false, 'reconciliation_required' => true, 'reconciliation_stage' => 'artifact_reference' ];
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_create_read_failed', __( 'Could not verify the meeting artifact after saving.', 'iarf-network' ), $data );
    }

    private function write_failed_error( $artifact_id, $meeting_id, $group_id, $reconciliation_required ) {
        $data = [ 'status' => 503, 'retryable' => false ];
        if ( $reconciliation_required ) {
            $data['reconciliation_required'] = true;
            $data['reconciliation_stage'] = 'artifact_reference';
        }
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_write_failed', __( 'Could not save the meeting artifact.', 'iarf-network' ), $data );
    }

    private function write_conflict_error( $artifact_id, $meeting_id, $group_id, $reconciliation_required ) {
        $data = [ 'status' => 409, 'retryable' => false ];
        if ( $reconciliation_required ) {
            $data['reconciliation_required'] = true;
            $data['reconciliation_stage'] = 'artifact_reference';
        }
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_write_conflict', __( 'The meeting artifact changed while it was being saved.', 'iarf-network' ), $data );
    }

    private function delete_failed_error( $artifact_id, $meeting_id, $group_id, $reconciliation_required ) {
        $data = [ 'status' => 503, 'retryable' => false ];
        if ( $reconciliation_required ) {
            $data['reconciliation_required'] = true;
            $data['reconciliation_stage'] = 'artifact_reference';
        }
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_delete_failed', __( 'Could not verify meeting artifact deletion.', 'iarf-network' ), $data );
    }

    private function delete_conflict_error( $artifact_id, $meeting_id, $group_id, $reconciliation_required ) {
        $data = [ 'status' => 409, 'retryable' => false ];
        if ( $reconciliation_required ) {
            $data['reconciliation_required'] = true;
            $data['reconciliation_stage'] = 'artifact_reference';
        }
        $this->add_ids( $data, $meeting_id, $group_id, $artifact_id );
        return new WP_Error( 'meeting_artifact_delete_conflict', __( 'The meeting artifact could not be verified as deleted.', 'iarf-network' ), $data );
    }

    private function add_ids( array &$data, $meeting_id, $group_id, $artifact_id = null ) {
        if ( null !== $meeting_id && $meeting_id > 0 ) $data['meeting_id'] = (int) $meeting_id;
        if ( null !== $group_id && $group_id > 0 ) $data['group_id'] = (int) $group_id;
        if ( null !== $artifact_id && $artifact_id > 0 ) $data['artifact_id'] = (int) $artifact_id;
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
