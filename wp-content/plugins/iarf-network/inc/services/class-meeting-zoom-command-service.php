<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-command-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';
require_once __DIR__ . '/class-meeting-zoom-service.php';
require_once __DIR__ . '/class-meeting-effect-identity.php';

/** Serialize checked meeting writes with Zoom generation or adoption. */
final class IARF_Meeting_Zoom_Command_Service {
    private const ZOOM_FIELDS = [
        'zoom_meeting_id',
        'zoom_join_url',
        'zoom_start_url',
        'zoom_passcode',
        'zoom_created',
    ];

    private const SEMANTIC_FIELDS = [
        'status',
        'start_at',
        'scheduling_poll_id',
        'scheduled_poll_option',
        'title',
        'duration_minutes',
        'timezone',
    ];

    /**
     * Generate or adopt the meeting's Zoom reference and persist checked primary changes.
     *
     * @return object|WP_Error
     */
    public function generate_and_save( $expected, array $data = [] ) {
        return $this->execute_and_save( $expected, $data, true );
    }

    /** Save metadata and sync an owned Zoom reference, without creating a meeting. */
    public function update_and_save( $expected, array $data = [] ) {
        return $this->execute_and_save( $expected, $data, false );
    }

    private function execute_and_save( $expected, array $data, $allow_generation ) {
        $meeting_id = is_object( $expected ) ? self::positive_integer_value( $expected->id ?? null ) : null;
        $group_id = is_object( $expected ) ? self::positive_integer_value( $expected->group_id ?? null ) : null;
        if ( null === $meeting_id || null === $group_id ) {
            return new WP_Error( 'meeting_write_invalid', __( 'The meeting update is invalid.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
        }

        $known_zoom_meeting_id = '';
        $resource_in_play = false;
        $provider_attempted = false;
        $command_store = new IARF_Meeting_Command_Store();
        $zoom_service = new IARF_Meeting_Zoom_Service();
        $result = null;

        try {
            $result = IARF_Meeting_Resource_Lock::run(
                'zoom',
                $meeting_id,
                function() use ( $expected, $data, $allow_generation, $meeting_id, $group_id, $command_store, $zoom_service, &$known_zoom_meeting_id, &$resource_in_play, &$provider_attempted ) {
                    try {
                        return $this->run_locked(
                            $expected,
                            $data,
                            $allow_generation,
                            $meeting_id,
                            $group_id,
                            $command_store,
                            $zoom_service,
                            $known_zoom_meeting_id,
                            $resource_in_play,
                            $provider_attempted
                        );
                    } catch ( Throwable $throwable ) {
                        return $this->unexpected_error(
                            $meeting_id,
                            $group_id,
                            $known_zoom_meeting_id,
                            $resource_in_play || $provider_attempted
                        );
                    }
                }
            );
        } catch ( Throwable $throwable ) {
            return $this->unexpected_error(
                $meeting_id,
                $group_id,
                $known_zoom_meeting_id,
                $resource_in_play || $provider_attempted
            );
        }

        if ( is_wp_error( $result ) && $this->is_release_failure( $result ) ) {
            if ( $resource_in_play ) {
                return $this->lock_release_error( $meeting_id, $group_id, $known_zoom_meeting_id, $result );
            }
            return $this->remove_optional_warning( $result );
        }

        return $result;
    }

    private function run_locked( $expected, array $data, $allow_generation, $meeting_id, $group_id, $command_store, $zoom_service, &$known_zoom_meeting_id, &$resource_in_play, &$provider_attempted ) {
        $validated = $command_store->validate_changes( $data );
        if ( is_wp_error( $validated ) ) return $validated;
        foreach ( self::ZOOM_FIELDS as $field ) {
            if ( ! $allow_generation && 'zoom_passcode' === $field ) continue;
            if ( array_key_exists( $field, $data ) ) {
                return new WP_Error( 'zoom_command_invalid', __( 'Zoom reference fields are managed by the Zoom command.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
            }
        }

        $fresh = $this->read_for_group( $group_id, $meeting_id );
        if ( is_wp_error( $fresh ) ) return $fresh;

        $primary_fields = array_values( array_unique( array_merge(
            self::SEMANTIC_FIELDS,
            array_values( array_diff( array_keys( $data ), [ 'updated_at', 'updated_by' ] ) )
        ) ) );
        $unchanged = $command_store->assert_unchanged( $expected, $fresh, $primary_fields );
        if ( is_wp_error( $unchanged ) ) return $unchanged;

        $tuple_result = $command_store->assert_unchanged( $expected, $fresh, self::ZOOM_FIELDS );
        $tuple_changed = is_wp_error( $tuple_result ) && 'meeting_write_conflict' === $tuple_result->get_error_code();
        if ( is_wp_error( $tuple_result ) && ! $tuple_changed ) return $tuple_result;

        $tuple = $this->zoom_tuple( $fresh );
        $owned_reference = $this->is_complete_owned_reference( $tuple );
        $generatable_reference = $this->is_generatable_reference( $tuple );
        $candidate_zoom_meeting_id = $this->usable_provider_id( $tuple['zoom_meeting_id'] ?? null )
            ? (string) $tuple['zoom_meeting_id']
            : '';

        if ( $tuple_changed && ! $owned_reference ) {
            return $this->reference_conflict_error( $meeting_id, $group_id, $candidate_zoom_meeting_id );
        }
        if ( $allow_generation && ! $tuple_changed && ! $owned_reference && ! $generatable_reference ) {
            return $this->reference_conflict_error( $meeting_id, $group_id, $candidate_zoom_meeting_id );
        }

        $desired = clone $fresh;
        foreach ( $data as $field => $value ) $desired->{$field} = $value;

        if ( $owned_reference ) {
            $known_zoom_meeting_id = (string) $tuple['zoom_meeting_id'];
            $resource_in_play = true;
            if ( $this->provider_fields_differ( $fresh, $desired ) ) {
                $provider_request = clone $desired;
                $provider_request->title = is_scalar( $desired->title ?? null ) ? (string) $desired->title : '';
                $provider_request->start_at = is_scalar( $desired->start_at ?? null ) ? (string) $desired->start_at : '';
                $provider_request->duration_minutes = is_numeric( $desired->duration_minutes ?? null ) ? (int) $desired->duration_minutes : null;
                $provider_request->timezone = is_scalar( $desired->timezone ?? null ) && '' !== (string) $desired->timezone
                    ? (string) $desired->timezone
                    : 'UTC';
                $provider_attempted = true;
                try {
                    $updated = $zoom_service->update_for_command( $provider_request );
                } catch ( Throwable $throwable ) {
                    return $this->uncertain_provider_error( $meeting_id, $group_id, $known_zoom_meeting_id );
                }
                if ( is_wp_error( $updated ) ) {
                    if ( $this->requires_reconciliation( $updated ) ) {
                        return $this->uncertain_provider_error( $meeting_id, $group_id, $known_zoom_meeting_id );
                    }
                    return $this->optional_adapter_error( $updated, $meeting_id, $group_id );
                }
                if ( true !== $updated ) {
                    return $this->uncertain_provider_error( $meeting_id, $group_id, $known_zoom_meeting_id );
                }
                $resource_in_play = true;
            }

            if ( empty( $data ) ) return $fresh;

            $save_data = $this->save_data( $data, $desired, $tuple );
            $saved = $command_store->save( $fresh, $save_data );
            if ( is_wp_error( $saved ) && $provider_attempted ) {
                return $this->post_provider_save_error( $saved, $meeting_id, $group_id, $known_zoom_meeting_id );
            }
            return $saved;
        }

        if ( ! $allow_generation ) {
            if ( ! empty( $tuple['zoom_created'] ) ) {
                return $this->reference_conflict_error( $meeting_id, $group_id, $candidate_zoom_meeting_id );
            }
            if ( empty( $data ) ) return $fresh;
            return $command_store->save( $fresh, $this->save_data( $data, $desired, $tuple ) );
        }

        $identity = IARF_Meeting_Effect_Identity::zoom_for_meeting( $desired, $this->site_scope() );
        if ( is_wp_error( $identity ) ) return $identity;

        $provider_title = is_scalar( $desired->title ?? null ) ? (string) $desired->title : '';
        $provider_start = is_string( $desired->start_at ?? null ) ? $desired->start_at : '';
        $provider_duration = is_numeric( $desired->duration_minutes ?? null ) ? (int) $desired->duration_minutes : null;
        $provider_timezone = is_scalar( $desired->timezone ?? null ) && '' !== (string) $desired->timezone
            ? (string) $desired->timezone
            : 'UTC';
        if ( '' === $provider_title || '' === $provider_start || null === $provider_duration ) {
            return new WP_Error( 'zoom_command_invalid', __( 'The meeting Zoom request is invalid.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
        }

        $provider_attempted = true;
        try {
            $zoom_data = $zoom_service->create_for_command(
                $provider_title,
                $provider_start,
                $provider_duration,
                $provider_timezone,
                $identity
            );
        } catch ( Throwable $throwable ) {
            $resource_in_play = true;
            return $this->uncertain_provider_error( $meeting_id, $group_id, '' );
        }
        if ( is_wp_error( $zoom_data ) ) {
            if ( $this->requires_reconciliation( $zoom_data ) ) {
                $known_zoom_meeting_id = $this->known_zoom_id_from_error( $zoom_data );
                $resource_in_play = true;
                return $this->uncertain_provider_error( $meeting_id, $group_id, $known_zoom_meeting_id );
            }
            return $this->optional_adapter_error( $zoom_data, $meeting_id, $group_id );
        }
        if ( ! is_array( $zoom_data ) || ! $this->valid_created_tuple( $zoom_data ) ) {
            $resource_in_play = true;
            return $this->uncertain_provider_error( $meeting_id, $group_id, '' );
        }

        $known_zoom_meeting_id = (string) $zoom_data['zoom_meeting_id'];
        $resource_in_play = true;
        $save_data = $this->save_data( $data, $desired, $zoom_data );
        return $zoom_service->save_created( $fresh, $save_data );
    }

    private function read_for_group( $group_id, $meeting_id ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $meeting = ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
        } catch ( Throwable $throwable ) {
            return $this->read_failed_error( $meeting_id, $group_id );
        }
        if ( is_wp_error( $meeting ) ) return $meeting;
        if (
            ! empty( $wpdb->last_error )
            || ! is_object( $meeting )
            || self::positive_integer_value( $meeting->id ?? null ) !== $meeting_id
            || self::positive_integer_value( $meeting->group_id ?? null ) !== $group_id
        ) {
            return $this->read_failed_error( $meeting_id, $group_id );
        }
        return $meeting;
    }

    private function save_data( array $data, $desired, array $zoom_fields ) {
        $save_data = $data;
        foreach ( self::SEMANTIC_FIELDS as $field ) $save_data[ $field ] = $desired->{$field};
        foreach ( self::ZOOM_FIELDS as $field ) {
            $save_data[ $field ] = array_key_exists( $field, $data ) ? $data[ $field ] : $zoom_fields[ $field ];
        }
        return $save_data;
    }

    private function zoom_tuple( $meeting ) {
        $tuple = [];
        foreach ( self::ZOOM_FIELDS as $field ) $tuple[ $field ] = $meeting->{$field};
        return $tuple;
    }

    private function is_complete_owned_reference( array $tuple ) {
        return isset( $tuple['zoom_meeting_id'] )
            && $this->usable_provider_id( $tuple['zoom_meeting_id'] )
            && is_string( $tuple['zoom_join_url'] ?? null )
            && '' !== trim( $tuple['zoom_join_url'] )
            && ( 1 === ( $tuple['zoom_created'] ?? null ) || '1' === ( $tuple['zoom_created'] ?? null ) )
            && ( null === ( $tuple['zoom_start_url'] ?? null ) || is_string( $tuple['zoom_start_url'] ) )
            && ( null === ( $tuple['zoom_passcode'] ?? null ) || is_string( $tuple['zoom_passcode'] ) );
    }

    /** Preserve explicit manual generation over an unchanged user-provided join URL. */
    private function is_generatable_reference( array $tuple ) {
        $id = $tuple['zoom_meeting_id'] ?? null;
        if ( null !== $id && ( ! is_string( $id ) || '' !== trim( $id ) ) ) return false;
        foreach ( [ 'zoom_join_url', 'zoom_start_url', 'zoom_passcode' ] as $field ) {
            if ( null !== $tuple[ $field ] && ! is_string( $tuple[ $field ] ) ) return false;
        }
        $created = $tuple['zoom_created'] ?? null;
        return null === $created || 0 === $created || '0' === $created;
    }

    private function valid_created_tuple( array $tuple ) {
        foreach ( self::ZOOM_FIELDS as $field ) {
            if ( ! array_key_exists( $field, $tuple ) ) return false;
        }
        return $this->is_complete_owned_reference( $tuple );
    }

    private function provider_fields_differ( $fresh, $desired ) {
        return (string) ( $fresh->title ?? '' ) !== (string) ( $desired->title ?? '' )
            || (string) ( $fresh->start_at ?? '' ) !== (string) ( $desired->start_at ?? '' )
            || (int) ( $fresh->duration_minutes ?? 0 ) !== (int) ( $desired->duration_minutes ?? 0 )
            || (string) ( $fresh->timezone ?? '' ) !== (string) ( $desired->timezone ?? '');
    }

    private function site_scope() {
        global $wpdb;
        return (string) home_url( '/' ) . '|' . (string) $wpdb->prefix;
    }

    private function optional_adapter_error( WP_Error $error, $meeting_id, $group_id ) {
        $original = $error->get_error_data();
        $data = [
            'status' => is_array( $original ) && isset( $original['status'] ) && is_numeric( $original['status'] ) ? (int) $original['status'] : 503,
            'retryable' => is_array( $original ) && array_key_exists( 'retryable', $original ) ? (bool) $original['retryable'] : true,
            'zoom_optional_warning' => true,
            'meeting_id' => (int) $meeting_id,
            'group_id' => (int) $group_id,
        ];
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }

    private function uncertain_provider_error( $meeting_id, $group_id, $zoom_meeting_id ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'zoom_provider',
            'meeting_id' => (int) $meeting_id,
            'group_id' => (int) $group_id,
        ];
        if ( $this->usable_provider_id( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        return new WP_Error( 'zoom_provider_failed', __( 'Zoom may have completed the meeting request, but its outcome could not be confirmed.', 'iarf-network' ), $data );
    }

    private function post_provider_save_error( WP_Error $error, $meeting_id, $group_id, $zoom_meeting_id ) {
        $original = $error->get_error_data();
        $data = [
            'status' => is_array( $original ) && isset( $original['status'] ) && is_numeric( $original['status'] ) ? (int) $original['status'] : 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'zoom_reference',
            'meeting_id' => (int) $meeting_id,
            'group_id' => (int) $group_id,
        ];
        if ( $this->usable_provider_id( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        return new WP_Error( $error->get_error_code(), __( 'Zoom was updated, but the meeting changes could not be saved. Manual reconciliation is required before retrying.', 'iarf-network' ), $data );
    }

    private function reference_conflict_error( $meeting_id, $group_id, $zoom_meeting_id ) {
        $data = [ 'status' => 409, 'retryable' => false, 'meeting_id' => (int) $meeting_id, 'group_id' => (int) $group_id ];
        if ( $this->usable_provider_id( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        return new WP_Error( 'zoom_reference_conflict', __( 'The meeting already has a different or incomplete Zoom reference.', 'iarf-network' ), $data );
    }

    private function read_failed_error( $meeting_id, $group_id ) {
        return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true, 'meeting_id' => (int) $meeting_id, 'group_id' => (int) $group_id ] );
    }

    private function unexpected_error( $meeting_id, $group_id, $zoom_meeting_id, $effect_uncertain ) {
        if ( $effect_uncertain ) return $this->uncertain_provider_error( $meeting_id, $group_id, $zoom_meeting_id );
        return new WP_Error( 'zoom_command_failed', __( 'The meeting Zoom request could not be completed.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true, 'meeting_id' => (int) $meeting_id, 'group_id' => (int) $group_id ] );
    }

    private function is_release_failure( WP_Error $error ) {
        $data = $error->get_error_data();
        return 'completion_resource_release_failed' === $error->get_error_code()
            || ( is_array( $data ) && ! empty( $data['resource_lock_release_failed'] ) );
    }

    private function remove_optional_warning( WP_Error $error ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) || ! array_key_exists( 'zoom_optional_warning', $data ) ) return $error;
        unset( $data['zoom_optional_warning'] );
        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }

    private function lock_release_error( $meeting_id, $group_id, $zoom_meeting_id, WP_Error $error ) {
        $data = [
            'status' => 503,
            'retryable' => false,
            'reconciliation_required' => true,
            'reconciliation_stage' => 'zoom_lock',
            'resource_lock_release_failed' => true,
            'meeting_id' => (int) $meeting_id,
            'group_id' => (int) $group_id,
        ];
        if ( $this->usable_provider_id( $zoom_meeting_id ) ) $data['zoom_meeting_id'] = (string) $zoom_meeting_id;
        return new WP_Error( $error->get_error_code(), __( 'The Zoom operation completed or may have completed, but its lock could not be released. Reconcile before retrying.', 'iarf-network' ), $data );
    }

    private function requires_reconciliation( WP_Error $error ) {
        $data = $error->get_error_data();
        return is_array( $data ) && ! empty( $data['reconciliation_required'] );
    }

    private function known_zoom_id_from_error( WP_Error $error ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) || ! isset( $data['zoom_meeting_id'] ) || ! $this->usable_provider_id( $data['zoom_meeting_id'] ) ) return '';
        return (string) $data['zoom_meeting_id'];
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
}
