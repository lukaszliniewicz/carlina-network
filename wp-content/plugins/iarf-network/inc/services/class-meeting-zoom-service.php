<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';
require_once __DIR__ . '/class-meeting-command-store.php';

/** Own Zoom creation and durable reconciliation for scheduled group meetings. */
final class IARF_Meeting_Zoom_Service {
    private const COMPLETION_METADATA_FIELDS = [
        'title',
        'duration_minutes',
        'timezone',
        'scheduling_poll_id',
        'scheduled_poll_option',
    ];

    private const ZOOM_FIELD_DEFAULTS = [
        'zoom_meeting_id' => '',
        'zoom_join_url' => '',
        'zoom_start_url' => '',
        'zoom_passcode' => '',
        'zoom_created' => 0,
    ];

    /**
     * Preserve the legacy optional Zoom-creation adapter contract.
     *
     * @return array|WP_Error
     */
    public function create( $title, $start_at, $duration, $timezone, $should_create, $idempotency_key = '' ) {
        $effect_uncertain = false;
        $known_zoom_meeting_id = '';
        $result = $this->create_zoom_meeting(
            $title,
            $start_at,
            $duration,
            $timezone,
            $should_create,
            $idempotency_key,
            $effect_uncertain,
            $known_zoom_meeting_id
        );
        if ( ! is_wp_error( $result ) || ! $effect_uncertain ) return $result;

        $error_data = $result->get_error_data();
        if ( ! is_array( $error_data ) ) {
            $error_data = null === $error_data ? [] : [ 'original_data' => $error_data ];
        }
        $error_data['reconciliation_required'] = true;
        $error_data['retryable'] = false;
        if ( '' !== $known_zoom_meeting_id ) $error_data['zoom_meeting_id'] = $known_zoom_meeting_id;

        return new WP_Error( $result->get_error_code(), $result->get_error_message(), $error_data );
    }

    /** Create a meeting for a checked command, using the SDK outcome API strictly. */
    public function create_for_command( $title, $start_at, $duration, $timezone, $idempotency_key ) {
        $effect_uncertain = false;
        $known_zoom_meeting_id = '';
        $result = $this->create_zoom_meeting(
            $title,
            $start_at,
            $duration,
            $timezone,
            true,
            $idempotency_key,
            $effect_uncertain,
            $known_zoom_meeting_id,
            false,
            true
        );
        if ( ! is_wp_error( $result ) ) return $result;
        if ( ! $effect_uncertain ) return $result;

        $error_data = $result->get_error_data();
        if ( '' === $known_zoom_meeting_id && is_array( $error_data ) && $this->usable_provider_id( $error_data['zoom_meeting_id'] ?? null ) ) {
            $known_zoom_meeting_id = (string) $error_data['zoom_meeting_id'];
        }
        return $this->command_provider_error( $known_zoom_meeting_id );
    }

    /** Update a known Zoom meeting and fail closed on every non-true provider result. */
    public function update_for_command( $desired ) {
        if (
            ! is_object( $desired )
            || self::positive_integer_value( $desired->id ?? null ) === null
            || self::positive_integer_value( $desired->group_id ?? null ) === null
            || ! $this->usable_provider_id( $desired->zoom_meeting_id ?? null )
            || ! is_string( $desired->title ?? null )
            || ! is_string( $desired->start_at ?? null )
            || ! is_numeric( $desired->duration_minutes ?? null )
            || ! is_string( $desired->timezone ?? null )
        ) {
            return new WP_Error( 'zoom_command_invalid', __( 'The meeting Zoom update is invalid.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
        }

        try {
            $zoom = $this->load_zoom_provider( true );
        } catch ( Throwable $throwable ) {
            return $this->provider_failed_error(
                false,
                (int) $desired->id,
                (int) $desired->group_id,
                (string) $desired->zoom_meeting_id
            );
        }
        if ( is_wp_error( $zoom ) ) return $zoom;

        try {
            $updated = $zoom->update_meeting(
                (string) $desired->zoom_meeting_id,
                $desired->title,
                $desired->start_at,
                (int) $desired->duration_minutes,
                $desired->timezone
            );
        } catch ( Throwable $throwable ) {
            return $this->command_provider_error(
                (string) $desired->zoom_meeting_id,
                (int) $desired->id,
                (int) $desired->group_id
            );
        }
        if ( true !== $updated ) {
            return $this->command_provider_error(
                (string) $desired->zoom_meeting_id,
                (int) $desired->id,
                (int) $desired->group_id
            );
        }
        return true;
    }

    /**
     * Save a generated Zoom reference together with any validated primary changes.
     *
     * Provider creation has already occurred. A failed canonical save must not
     * invite a plain retry that could create another provider meeting.
     *
     * @return object|WP_Error
     */
    public function save_created( $meeting, array $data ) {
        $saved = ( new IARF_Meeting_Command_Store() )->save( $meeting, $data );
        if ( ! is_wp_error( $saved ) ) return $saved;

        $error_data = $saved->get_error_data();
        if ( ! is_array( $error_data ) ) {
            $error_data = null === $error_data ? [] : [ 'original_data' => $error_data ];
        }
        $error_data['meeting_id'] = (int) ( $meeting->id ?? 0 );
        $error_data['group_id'] = (int) ( $meeting->group_id ?? 0 );
        $error_data['zoom_meeting_id'] = (string) ( $data['zoom_meeting_id'] ?? '' );
        $error_data['reconciliation_required'] = true;
        $error_data['reconciliation_stage'] = 'zoom_reference';
        $error_data['retryable'] = false;

        return new WP_Error(
            $saved->get_error_code(),
            __( 'Zoom may have been created, but its meeting reference could not be saved. Manual reconciliation is required before retrying.', 'iarf-network' ),
            $error_data
        );
    }

    /**
     * Reconcile one worker-owned Zoom effect while serializing on the meeting.
     *
     * @return array|WP_Error
     */
    public function reconcile( $meeting, $effect_identity = '', $lease_guard = null ) {
        if ( ! is_object( $meeting ) ) {
            return new WP_Error( 'meeting_not_found', __( 'Meeting not found.', 'iarf-network' ), [ 'status' => 404, 'retryable' => false ] );
        }

        $meeting_id = (int) ( $meeting->id ?? 0 );
        $group_id = (int) ( $meeting->group_id ?? 0 );
        if ( $meeting_id < 1 || $group_id < 1 ) {
            return new WP_Error( 'meeting_not_found', __( 'Meeting not found.', 'iarf-network' ), [ 'status' => 404, 'retryable' => false ] );
        }

        return IARF_Meeting_Resource_Lock::run(
            'zoom',
            $meeting_id,
            function() use ( $meeting, $meeting_id, $group_id, $effect_identity, $lease_guard ) {
                if ( ! $this->lease_is_valid( $lease_guard ) ) {
                    return $this->lease_lost_error( $meeting_id, $group_id );
                }

                $fresh = $this->find_for_group( $group_id, $meeting_id );
                if ( is_wp_error( $fresh ) ) return $fresh;
                if ( ! $this->same_scoped_meeting( $fresh, $meeting_id, $group_id ) ) {
                    return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
                }

                if (
                    'scheduled' !== (string) ( $fresh->status ?? '' )
                    || empty( $fresh->start_at )
                    || empty( $meeting->start_at )
                ) {
                    return new WP_Error(
                        'meeting_not_scheduled',
                        __( 'The linked meeting is no longer scheduled.', 'iarf-network' ),
                        [ 'status' => 409, 'retryable' => false ]
                    );
                }
                if ( ! $this->same_start_instant( $fresh->start_at, $meeting->start_at ) ) {
                    return new WP_Error(
                        'meeting_completion_mismatch',
                        __( 'The linked meeting no longer matches this called poll date.', 'iarf-network' ),
                        [ 'status' => 409, 'retryable' => false ]
                    );
                }

                $provider_fields = self::COMPLETION_METADATA_FIELDS;
                foreach ( $provider_fields as $field ) {
                    if ( ! property_exists( $fresh, $field ) ) {
                        return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
                    }
                }
                $original_zoom_fields = $this->zoom_fields_from_row( $fresh );
                $snapshot = clone $fresh;
                foreach ( $original_zoom_fields as $field => $value ) {
                    $snapshot->{$field} = $value;
                }

                $zoom_meeting_id = $original_zoom_fields['zoom_meeting_id'];
                $has_zoom_id = $this->has_value( $zoom_meeting_id );
                $has_join_url = $this->has_value( $original_zoom_fields['zoom_join_url'] );

                if ( $has_zoom_id && ! empty( $original_zoom_fields['zoom_created'] ) ) {
                    return $this->update_existing_meeting(
                        $snapshot,
                        $fresh,
                        $original_zoom_fields,
                        $meeting_id,
                        $group_id,
                        $lease_guard
                    );
                }

                if ( $has_join_url ) return [ 'status' => 'already_complete' ];
                if ( $has_zoom_id ) {
                    return $this->reference_conflict_error(
                        $meeting_id,
                        $group_id,
                        $zoom_meeting_id,
                        false
                    );
                }

                $identity = is_scalar( $effect_identity ) ? (string) $effect_identity : '';
                $marker_identity = preg_replace( '/[^a-f0-9]/i', '', $identity );
                if ( '' === $identity || ! is_string( $marker_identity ) || '' === $marker_identity ) {
                    return new WP_Error(
                        'completion_effect_identity_missing',
                        __( 'The Zoom follow-up has no stable effect identity.', 'iarf-network' ),
                        [ 'status' => 409, 'retryable' => false ]
                    );
                }

                if ( ! $this->lease_is_valid( $lease_guard ) ) {
                    return $this->lease_lost_error( $meeting_id, $group_id );
                }

                $effect_uncertain = false;
                $known_zoom_meeting_id = '';
                $zoom_data = $this->create_zoom_meeting(
                    (string) ( $snapshot->title ?? '' ),
                    (string) $snapshot->start_at,
                    (int) ( $snapshot->duration_minutes ?? 60 ),
                    (string) ( $snapshot->timezone ?? '' ),
                    true,
                    $identity,
                    $effect_uncertain,
                    $known_zoom_meeting_id,
                    true,
                    true
                );

                $lease_valid_after_provider = $this->lease_is_valid( $lease_guard );
                if ( ! $lease_valid_after_provider ) {
                    return $this->lease_lost_error(
                        $meeting_id,
                        $group_id,
                        $effect_uncertain,
                        $known_zoom_meeting_id
                    );
                }
                if ( is_wp_error( $zoom_data ) ) {
                    return $effect_uncertain
                        ? $this->with_reconciliation_context( $zoom_data, $meeting_id, $group_id, $known_zoom_meeting_id )
                        : $zoom_data;
                }

                if ( ! $this->lease_is_valid( $lease_guard ) ) {
                    return $this->lease_lost_error( $meeting_id, $group_id, true, $zoom_data['zoom_meeting_id'] );
                }

                global $wpdb;
                $table = $wpdb->prefix . 'iarf_group_meetings';
                $where = [
                    'id' => $meeting_id,
                    'group_id' => $group_id,
                    'status' => 'scheduled',
                    'start_at' => $fresh->start_at,
                ];
                foreach ( $provider_fields as $field ) {
                    $where[ $field ] = $fresh->{$field};
                }
                foreach ( $original_zoom_fields as $field => $value ) {
                    // Preserve raw NULL values so wpdb generates IS NULL in the CAS predicate.
                    $where[ $field ] = $value;
                }

                try {
                    $saved = $wpdb->update( $table, $zoom_data + [ 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ], $where );
                } catch ( Throwable $throwable ) {
                    return $this->save_failed_error( $meeting_id, $group_id, $zoom_data['zoom_meeting_id'] );
                }
                if (
                    ! is_int( $saved )
                    || ! in_array( $saved, [ 0, 1 ], true )
                    || ! empty( $wpdb->last_error )
                ) {
                    return $this->save_failed_error( $meeting_id, $group_id, $zoom_data['zoom_meeting_id'] );
                }

                $readback = $this->find_for_group( $group_id, $meeting_id );
                if ( is_wp_error( $readback ) ) {
                    return $this->with_reconciliation_context(
                        $readback,
                        $meeting_id,
                        $group_id,
                        $zoom_data['zoom_meeting_id']
                    );
                }
                if ( ! $this->same_scoped_meeting( $readback, $meeting_id, $group_id ) ) {
                    return $this->meeting_read_after_effect_error(
                        $meeting_id,
                        $group_id,
                        $zoom_data['zoom_meeting_id']
                    );
                }

                $metadata_match = ( new IARF_Meeting_Command_Store() )->assert_unchanged(
                    $fresh,
                    $readback,
                    self::COMPLETION_METADATA_FIELDS
                );
                if ( is_wp_error( $metadata_match ) ) {
                    return 'meeting_write_conflict' === $metadata_match->get_error_code()
                        ? $this->reference_conflict_error( $meeting_id, $group_id, $zoom_data['zoom_meeting_id'], true )
                        : $this->with_reconciliation_context( $metadata_match, $meeting_id, $group_id, $zoom_data['zoom_meeting_id'] );
                }

                if (
                    ! $this->zoom_fields_match( $readback, $zoom_data )
                    || 'scheduled' !== (string) ( $readback->status ?? '' )
                    || ! $this->same_start_instant( $readback->start_at ?? null, $fresh->start_at )
                ) {
                    return $this->reference_conflict_error(
                        $meeting_id,
                        $group_id,
                        $zoom_data['zoom_meeting_id'],
                        true
                    );
                }

                return [ 'status' => 'complete' ];
            }
        );
    }

    /**
     * Call the legacy LMS adapter and return the exact five-field meeting projection.
     *
     * @param bool   $effect_uncertain Set once provider work may need reconciliation.
     * @param string $known_zoom_meeting_id A safe provider ID, when one was returned.
     * @return array|WP_Error
     */
    private function create_zoom_meeting(
        $title,
        $start_at,
        $duration,
        $timezone,
        $should_create,
        $idempotency_key,
        &$effect_uncertain,
        &$known_zoom_meeting_id,
        $for_reconcile = false,
        $ensure_marker_payload = false
    ) {
        $effect_uncertain = false;
        $known_zoom_meeting_id = '';
        $provider_created = false;
        $empty = self::ZOOM_FIELD_DEFAULTS;
        if ( ! $should_create ) return $empty;
        if ( strtotime( $start_at ) <= time() ) {
            return new WP_Error( 'past_zoom', __( 'Zoom meetings can only be auto-created for future meetings.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( $ensure_marker_payload ) {
            $marker_identity = preg_replace( '/[^a-f0-9]/i', '', (string) $idempotency_key );
            if ( ! is_string( $marker_identity ) || '' === $marker_identity ) {
                return new WP_Error( 'completion_effect_identity_missing', __( 'The Zoom follow-up has no stable effect identity.', 'iarf-network' ), [ 'status' => 409, 'retryable' => false ] );
            }
        }

        try {
            $zoom = $this->load_zoom_provider( $for_reconcile );
        } catch ( Throwable $throwable ) {
            return $this->provider_failed_error( false );
        }
        if ( is_wp_error( $zoom ) ) return $zoom;

        try {
            $effect_uncertain = true;
            // Keep the original key untouched; the LMS service derives its agenda marker from it.
            $result = $ensure_marker_payload
                ? $zoom->create_meeting_with_outcome( $title, $start_at, $duration, $timezone ?: 'UTC', (string) $idempotency_key )
                : $zoom->create_meeting( $title, $start_at, $duration, $timezone ?: 'UTC', (string) $idempotency_key );
        } catch ( Throwable $throwable ) {
            return $this->provider_failed_error( true );
        }
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        if ( $ensure_marker_payload ) {
            if (
                ! is_array( $result )
                || ! array_key_exists( 'meeting', $result )
                || ! is_array( $result['meeting'] )
                || ! array_key_exists( 'created', $result )
                || ! is_bool( $result['created'] )
            ) {
                return $this->response_invalid_error();
            }
            $provider_created = $result['created'];
            $result = $result['meeting'];
        }

        if ( ! is_array( $result ) || ! array_key_exists( 'id', $result ) || ! $this->usable_provider_id( $result['id'] ) ) {
            return $this->response_invalid_error();
        }
        $known_zoom_meeting_id = (string) $result['id'];
        if ( ! isset( $result['join_url'] ) || ! is_string( $result['join_url'] ) || '' === trim( $result['join_url'] ) ) {
            return $this->response_invalid_error();
        }

        $start_url = $this->optional_provider_string( $result, 'start_url' );
        $password = $this->optional_provider_string( $result, 'password' );
        if ( is_wp_error( $start_url ) || is_wp_error( $password ) ) {
            return $this->response_invalid_error();
        }

        if ( $ensure_marker_payload && false === $provider_created ) {
            try {
                $updated = $zoom->update_meeting(
                    $known_zoom_meeting_id,
                    $title,
                    $start_at,
                    $duration,
                    $timezone ?: 'UTC'
                );
            } catch ( Throwable $throwable ) {
                return $this->command_provider_error( $known_zoom_meeting_id );
            }
            if ( true !== $updated ) return $this->command_provider_error( $known_zoom_meeting_id );
        }

        return [
            'zoom_meeting_id' => $result['id'],
            'zoom_join_url' => $result['join_url'],
            'zoom_start_url' => $start_url,
            'zoom_passcode' => $password,
            'zoom_created' => 1,
        ];
    }

    private function load_zoom_provider( $for_reconcile = false ) {
        if ( ! class_exists( 'IARF_LMS_Zoom_Service' ) ) {
            $path = dirname( __DIR__ ) . '/lms/services/class-zoom-service.php';
            if ( file_exists( $path ) ) require_once $path;
        }
        if ( ! class_exists( 'IARF_LMS_Zoom_Service' ) ) {
            $data = $for_reconcile
                ? [ 'status' => 503, 'retryable' => true ]
                : [ 'status' => 500 ];
            return new WP_Error( 'zoom_unavailable', __( 'Zoom service is unavailable.', 'iarf-network' ), $data );
        }
        return new IARF_LMS_Zoom_Service();
    }

    private function update_existing_meeting( $snapshot, $fresh, array $original_zoom_fields, $meeting_id, $group_id, $lease_guard ) {
        if ( ! $this->lease_is_valid( $lease_guard ) ) {
            return $this->lease_lost_error( $meeting_id, $group_id );
        }

        try {
            $zoom = $this->load_zoom_provider( true );
        } catch ( Throwable $throwable ) {
            return $this->provider_failed_error( false, $meeting_id, $group_id, $original_zoom_fields['zoom_meeting_id'] );
        }
        if ( is_wp_error( $zoom ) ) return $zoom;

        $provider_threw = false;
        try {
            $updated = $zoom->update_meeting(
                (string) $original_zoom_fields['zoom_meeting_id'],
                (string) $snapshot->title,
                (string) $snapshot->start_at,
                (int) $snapshot->duration_minutes,
                (string) $snapshot->timezone
            );
        } catch ( Throwable $throwable ) {
            $provider_threw = true;
            $updated = null;
        }

        $lease_valid_after_provider = $this->lease_is_valid( $lease_guard );
        if ( ! $lease_valid_after_provider ) {
            return $this->lease_lost_error(
                $meeting_id,
                $group_id,
                true,
                $original_zoom_fields['zoom_meeting_id']
            );
        }
        if ( $provider_threw ) {
            return $this->provider_failed_error(
                true,
                $meeting_id,
                $group_id,
                $original_zoom_fields['zoom_meeting_id']
            );
        }
        if ( is_wp_error( $updated ) ) {
            return $this->with_reconciliation_context(
                $updated,
                $meeting_id,
                $group_id,
                $original_zoom_fields['zoom_meeting_id']
            );
        }
        if ( true !== $updated ) {
            return $this->provider_failed_error(
                true,
                $meeting_id,
                $group_id,
                $original_zoom_fields['zoom_meeting_id']
            );
        }

        $readback = $this->find_for_group( $group_id, $meeting_id );
        if ( is_wp_error( $readback ) ) {
            return $this->with_reconciliation_context(
                $readback,
                $meeting_id,
                $group_id,
                $original_zoom_fields['zoom_meeting_id']
            );
        }
        if ( ! $this->same_scoped_meeting( $readback, $meeting_id, $group_id ) ) {
            return $this->meeting_read_after_effect_error(
                $meeting_id,
                $group_id,
                $original_zoom_fields['zoom_meeting_id']
            );
        }

        $metadata_match = ( new IARF_Meeting_Command_Store() )->assert_unchanged(
            $fresh,
            $readback,
            self::COMPLETION_METADATA_FIELDS
        );
        if ( is_wp_error( $metadata_match ) ) {
            return 'meeting_write_conflict' === $metadata_match->get_error_code()
                ? $this->reference_conflict_error(
                    $meeting_id,
                    $group_id,
                    $original_zoom_fields['zoom_meeting_id'],
                    true
                )
                : $this->with_reconciliation_context(
                    $metadata_match,
                    $meeting_id,
                    $group_id,
                    $original_zoom_fields['zoom_meeting_id']
                );
        }

        if (
            ! $this->zoom_fields_match( $readback, $original_zoom_fields )
            || 'scheduled' !== (string) ( $readback->status ?? '' )
            || ! $this->same_start_instant( $readback->start_at ?? null, $fresh->start_at )
        ) {
            return $this->reference_conflict_error(
                $meeting_id,
                $group_id,
                $original_zoom_fields['zoom_meeting_id'],
                true
            );
        }

        return [ 'status' => 'complete' ];
    }

    /**
     * Read canonical database state on every call.
     * @phpstan-impure
     */
    private function find_for_group( $group_id, $meeting_id ) {
        try {
            $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }
        if ( is_wp_error( $meeting ) ) {
            if ( 'meeting_not_found' !== $meeting->get_error_code() ) return $meeting;
            $data = $meeting->get_error_data();
            $data = is_array( $data ) ? $data : [];
            $data['status'] = 404;
            $data['retryable'] = false;
            return new WP_Error( $meeting->get_error_code(), $meeting->get_error_message(), $data );
        }
        if ( ! is_object( $meeting ) ) {
            return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }
        return $meeting;
    }

    private function same_scoped_meeting( $meeting, $meeting_id, $group_id ) {
        return is_object( $meeting )
            && property_exists( $meeting, 'id' )
            && property_exists( $meeting, 'group_id' )
            && (int) $meeting->id === (int) $meeting_id
            && (int) $meeting->group_id === (int) $group_id;
    }

    private function zoom_fields_from_row( $meeting ) {
        $fields = [];
        foreach ( self::ZOOM_FIELD_DEFAULTS as $field => $default ) {
            $fields[ $field ] = property_exists( $meeting, $field ) ? $meeting->{$field} : $default;
        }
        return $fields;
    }

    private function zoom_fields_match( $meeting, array $expected ) {
        if ( ! is_object( $meeting ) ) return false;
        foreach ( self::ZOOM_FIELD_DEFAULTS as $field => $default ) {
            if ( ! array_key_exists( $field, $expected ) ) return false;
            $actual = property_exists( $meeting, $field ) ? $meeting->{$field} : $default;
            if ( 'zoom_created' === $field ) {
                if ( (int) $actual !== (int) $expected[ $field ] ) return false;
            } elseif ( (string) ( $actual ?? '' ) !== (string) ( $expected[ $field ] ?? '' ) ) {
                return false;
            }
        }
        return true;
    }

    private function same_start_instant( $left, $right ) {
        if ( ! is_scalar( $left ) || ! is_scalar( $right ) ) return false;
        $left_timestamp = strtotime( (string) $left );
        $right_timestamp = strtotime( (string) $right );
        return false !== $left_timestamp && false !== $right_timestamp && $left_timestamp === $right_timestamp;
    }

    private function has_value( $value ) {
        return is_scalar( $value ) && ! is_bool( $value ) && '' !== trim( (string) $value ) && '0' !== trim( (string) $value );
    }

    private function usable_provider_id( $value ) {
        return is_scalar( $value )
            && ! is_bool( $value )
            && '' !== trim( (string) $value )
            && '0' !== trim( (string) $value );
    }

    private static function positive_integer_value( $value ) {
        if ( is_int( $value ) ) return $value > 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;

        $digits = ltrim( $value, '0' );
        if ( '' === $digits ) return null;
        $limit = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) return null;
        return (int) $digits;
    }

    private function command_provider_error( $zoom_meeting_id = '', $meeting_id = 0, $group_id = 0 ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'zoom_provider',
        ];
        if ( $meeting_id > 0 ) $data['meeting_id'] = (int) $meeting_id;
        if ( $group_id > 0 ) $data['group_id'] = (int) $group_id;
        if ( $this->has_value( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        return new WP_Error( 'zoom_provider_failed', __( 'Zoom may have completed the meeting request, but its outcome could not be confirmed.', 'iarf-network' ), $data );
    }

    private function optional_provider_string( array $result, $key ) {
        if ( ! array_key_exists( $key, $result ) || null === $result[ $key ] ) return '';
        return is_string( $result[ $key ] ) ? $result[ $key ] : new WP_Error( 'invalid', __( 'Invalid optional Zoom field.', 'iarf-network' ) );
    }

    /**
     * The callback checks and renews mutable outbox lease state.
     * @phpstan-impure
     */
    private function lease_is_valid( $lease_guard ) {
        if ( ! is_callable( $lease_guard ) ) return true;
        try {
            return (bool) $lease_guard();
        } catch ( Throwable $throwable ) {
            return false;
        }
    }

    private function lease_lost_error( $meeting_id, $group_id, $effect_happened = false, $zoom_meeting_id = '' ) {
        $data = [ 'status' => 409, 'retryable' => true ];
        if ( $effect_happened ) {
            $data['meeting_id'] = (int) $meeting_id;
            $data['group_id'] = (int) $group_id;
            if ( $this->has_value( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
            $data['reconciliation_required'] = true;
        }
        return new WP_Error( 'completion_lease_lost', __( 'Another worker now owns this follow-up.', 'iarf-network' ), $data );
    }

    private function provider_failed_error( $effect_uncertain, $meeting_id = 0, $group_id = 0, $zoom_meeting_id = '' ) {
        $data = [ 'status' => 503, 'retryable' => true ];
        if ( $effect_uncertain ) {
            $data['reconciliation_required'] = true;
            if ( $meeting_id > 0 ) $data['meeting_id'] = (int) $meeting_id;
            if ( $group_id > 0 ) $data['group_id'] = (int) $group_id;
            if ( $this->has_value( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        }
        return new WP_Error( 'zoom_provider_failed', __( 'Zoom could not complete the meeting request.', 'iarf-network' ), $data );
    }

    private function response_invalid_error() {
        return new WP_Error(
            'zoom_response_invalid',
            __( 'Zoom returned an invalid meeting response.', 'iarf-network' ),
            [ 'status' => 503, 'retryable' => true, 'reconciliation_required' => true ]
        );
    }

    private function save_failed_error( $meeting_id, $group_id, $zoom_meeting_id ) {
        return new WP_Error(
            'zoom_save_failed',
            __( 'The generated Zoom details could not be saved.', 'iarf-network' ),
            [
                'status' => 503,
                'retryable' => true,
                'meeting_id' => (int) $meeting_id,
                'group_id' => (int) $group_id,
                'zoom_meeting_id' => (string) $zoom_meeting_id,
                'reconciliation_required' => true,
            ]
        );
    }

    private function meeting_read_after_effect_error( $meeting_id, $group_id, $zoom_meeting_id ) {
        return new WP_Error(
            'meeting_read_failed',
            __( 'Could not verify the meeting after the Zoom request.', 'iarf-network' ),
            [
                'status' => 503,
                'retryable' => true,
                'meeting_id' => (int) $meeting_id,
                'group_id' => (int) $group_id,
                'zoom_meeting_id' => (string) $zoom_meeting_id,
                'reconciliation_required' => true,
            ]
        );
    }

    private function reference_conflict_error( $meeting_id, $group_id, $zoom_meeting_id, $effect_happened ) {
        $data = [ 'status' => 409, 'retryable' => $effect_happened ? true : false ];
        if ( $effect_happened ) {
            $data['meeting_id'] = (int) $meeting_id;
            $data['group_id'] = (int) $group_id;
            if ( $this->has_value( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
            $data['reconciliation_required'] = true;
        } elseif ( $this->has_value( $zoom_meeting_id ) ) {
            $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        }
        return new WP_Error(
            'zoom_reference_conflict',
            $effect_happened
                ? __( 'The meeting Zoom details could not be verified after reconciliation.', 'iarf-network' )
                : 'The meeting has an unexplained Zoom reference.',
            $data
        );
    }

    private function with_reconciliation_context( $error, $meeting_id, $group_id, $zoom_meeting_id = '' ) {
        $data = $error instanceof WP_Error ? $error->get_error_data() : null;
        if ( ! is_array( $data ) ) {
            $data = null === $data ? [] : [ 'original_data' => $data ];
        }
        $data['meeting_id'] = (int) $meeting_id;
        $data['group_id'] = (int) $group_id;
        if ( $this->has_value( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        $data['reconciliation_required'] = true;
        if ( 'meeting_not_found' === $error->get_error_code() ) {
            $data['status'] = 404;
            $data['retryable'] = false;
        }
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }
}
