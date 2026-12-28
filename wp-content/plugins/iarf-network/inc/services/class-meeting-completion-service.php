<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';

/** Validate and compose one immutable meeting-completion effect. */
final class IARF_Meeting_Completion_Service {
    private const EFFECTS = [ 'zoom', 'activity', 'calendar', 'notification' ];

    /**
     * Validate, scope, snapshot, and execute one completion effect.
     *
     * @return mixed|WP_Error The selected effect callback's unchanged outcome.
     */
    public function process( $meeting_id, $effect, array $intent, $lease_guard, array $effects ) {
        if ( ! is_scalar( $effect ) ) {
            return $this->effect_invalid_error();
        }
        $effect = sanitize_key( (string) $effect );
        if ( ! in_array( $effect, self::EFFECTS, true ) || ! isset( $effects[ $effect ] ) || ! is_callable( $effects[ $effect ] ) ) {
            return $this->effect_invalid_error();
        }
        $callback = $effects[ $effect ];

        if ( is_callable( $lease_guard ) && ! $lease_guard() ) {
            return $this->lease_lost_error();
        }

        $meeting_id = self::positive_integer_value( $meeting_id );
        if ( null === $meeting_id ) {
            return $this->meeting_not_found_error();
        }

        $meeting = $this->read_meeting( $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;

        $group_id = self::positive_integer_value( $meeting->group_id );
        $initial_start = $this->scheduled_start_timestamp( $meeting );
        if ( is_wp_error( $initial_start ) ) return $initial_start;

        $intent_start = $this->validate_intent( $meeting_id, $group_id, $intent );
        if ( is_wp_error( $intent_start ) ) return $intent_start;
        if ( null !== $intent_start && $intent_start !== $initial_start ) {
            return $this->completion_mismatch_error();
        }

        if ( 'zoom' === $effect ) {
            return $callback( $this->snapshot( $meeting, $intent ) );
        }

        $resource = 'calendar' === $effect ? 'calendar' : 'activity';
        return IARF_Meeting_Resource_Lock::run(
            $resource,
            $meeting_id,
            function() use ( $callback, $meeting_id, $group_id, $initial_start, $intent, $intent_start, $lease_guard ) {
                if ( is_callable( $lease_guard ) && ! $lease_guard() ) {
                    return $this->lease_lost_error();
                }

                $current = $this->read_meeting( $meeting_id, $group_id );
                if ( is_wp_error( $current ) ) return $current;

                $current_start = $this->scheduled_start_timestamp( $current );
                if ( is_wp_error( $current_start ) ) return $current_start;

                if ( null !== $intent_start ) {
                    if ( $intent_start !== $current_start ) return $this->completion_mismatch_error();
                } elseif ( $initial_start !== $current_start ) {
                    return $this->completion_mismatch_error();
                }

                $snapshot = $this->snapshot( $current, $intent );
                return $callback( $snapshot );
            }
        );
    }

    /** Apply only immutable completion-intent values to a cloned meeting row. */
    public function snapshot( $meeting, array $intent ) {
        $snapshot = clone $meeting;
        $strings = [
            'meeting_title' => 'title',
            'meeting_description' => 'description',
            'timezone' => 'timezone',
            'announcement' => 'announcement',
            'selected_start_at' => 'start_at',
        ];
        foreach ( $strings as $intent_key => $meeting_key ) {
            if ( array_key_exists( $intent_key, $intent ) && is_string( $intent[ $intent_key ] ) ) {
                $snapshot->{$meeting_key} = $intent[ $intent_key ];
            }
        }
        if ( isset( $intent['duration_minutes'] ) ) {
            $snapshot->duration_minutes = max( 1, (int) $intent['duration_minutes'] );
        }
        if ( array_key_exists( 'notify_all', $intent ) ) {
            $snapshot->notify_all = ! empty( $intent['notify_all'] ) ? 1 : 0;
        }
        if ( array_key_exists( 'publish_activity', $intent ) ) {
            $snapshot->publish_activity = ! empty( $intent['publish_activity'] ) ? 1 : 0;
        }
        if ( array_key_exists( 'actor_user_id', $intent ) ) {
            $snapshot->completion_actor_user_id = max( 0, (int) $intent['actor_user_id'] );
        }
        if ( ! empty( $intent['calendar'] ) && is_array( $intent['calendar'] ) ) {
            $calendar = $intent['calendar'];
            if ( array_key_exists( 'export_to_calendar', $calendar ) ) {
                $snapshot->export_to_calendar = ! empty( $calendar['export_to_calendar'] ) ? 1 : 0;
            }
            if ( array_key_exists( 'category_id', $calendar ) ) {
                $snapshot->calendar_category_id = (int) $calendar['category_id'];
            }
            if ( array_key_exists( 'audience', $calendar ) && is_string( $calendar['audience'] ) ) {
                $snapshot->calendar_audience = $calendar['audience'];
            }
            if ( array_key_exists( 'share_zoom', $calendar ) ) {
                $snapshot->share_zoom_with_calendar = ! empty( $calendar['share_zoom'] ) ? 1 : 0;
            }
        }
        return $snapshot;
    }

    private function read_meeting( $meeting_id, $group_id = null ) {
        global $wpdb;
        $wpdb->last_error = '';
        try {
            $store = new IARF_Meeting_Read_Store();
            $meeting = null === $group_id
                ? $store->find( $meeting_id )
                : $store->find_for_group( $group_id, $meeting_id );
        } catch ( Throwable $throwable ) {
            return $this->meeting_read_failed_error();
        }

        if ( is_wp_error( $meeting ) ) {
            if ( 'meeting_not_found' === $meeting->get_error_code() ) return $this->meeting_not_found_error();
            return $this->meeting_read_failed_error();
        }
        if ( ! empty( $wpdb->last_error ) || ! is_object( $meeting ) ) {
            return $this->meeting_read_failed_error();
        }

        foreach ( [ 'id', 'group_id', 'status', 'start_at' ] as $field ) {
            if ( ! property_exists( $meeting, $field ) ) return $this->meeting_read_failed_error();
        }
        if (
            self::positive_integer_value( $meeting->id ) !== $meeting_id
            || null === self::positive_integer_value( $meeting->group_id )
            || ! is_string( $meeting->status )
        ) {
            return $this->meeting_read_failed_error();
        }
        if ( null !== $group_id && self::positive_integer_value( $meeting->group_id ) !== $group_id ) {
            return $this->meeting_read_failed_error();
        }
        if ( null !== $meeting->start_at && ! is_string( $meeting->start_at ) ) {
            return $this->meeting_read_failed_error();
        }
        if ( is_string( $meeting->start_at ) && '' !== $meeting->start_at && false === strtotime( $meeting->start_at ) ) {
            return $this->meeting_read_failed_error();
        }

        return $meeting;
    }

    /** @return int|WP_Error */
    private function scheduled_start_timestamp( $meeting ) {
        if ( 'scheduled' !== $meeting->status || null === $meeting->start_at || '' === $meeting->start_at ) {
            return $this->meeting_not_scheduled_error();
        }
        $timestamp = strtotime( $meeting->start_at );
        if ( false === $timestamp ) return $this->meeting_read_failed_error();
        return $timestamp;
    }

    /** @return int|null|WP_Error */
    private function validate_intent( $meeting_id, $group_id, array $intent ) {
        foreach ( [ 'meeting_id' => $meeting_id, 'group_id' => $group_id ] as $key => $expected ) {
            if ( array_key_exists( $key, $intent ) ) {
                $value = self::positive_integer_value( $intent[ $key ] );
                if ( null === $value || $value !== $expected ) return $this->completion_intent_invalid_error();
            }
        }

        if ( ! array_key_exists( 'selected_start_at', $intent ) || null === $intent['selected_start_at'] || '' === $intent['selected_start_at'] ) {
            return null;
        }
        if ( ! is_string( $intent['selected_start_at'] ) ) return $this->completion_intent_invalid_error();
        $timestamp = strtotime( $intent['selected_start_at'] );
        if ( false === $timestamp ) return $this->completion_intent_invalid_error();
        return $timestamp;
    }

    private static function positive_integer_value( $value ) {
        if ( is_int( $value ) ) return $value > 0 ? $value : null;
        if ( ! is_string( $value ) || ! preg_match( '/^[0-9]+$/D', $value ) ) return null;

        $digits = ltrim( $value, '0' );
        if ( '' === $digits ) return null;
        $limit = (string) PHP_INT_MAX;
        if ( strlen( $digits ) > strlen( $limit ) || ( strlen( $digits ) === strlen( $limit ) && strcmp( $digits, $limit ) > 0 ) ) {
            return null;
        }
        return (int) $digits;
    }

    private function effect_invalid_error() {
        return new WP_Error( 'completion_effect_invalid', __( 'The requested meeting follow-up is invalid.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
    }

    private function lease_lost_error() {
        return new WP_Error( 'completion_lease_lost', __( 'Another worker now owns this follow-up.', 'iarf-network' ), [ 'status' => 409, 'retryable' => true ] );
    }

    private function meeting_not_found_error() {
        return new WP_Error( 'meeting_not_found', __( 'The linked meeting no longer exists.', 'iarf-network' ), [ 'status' => 404, 'retryable' => false ] );
    }

    private function meeting_not_scheduled_error() {
        return new WP_Error( 'meeting_not_scheduled', __( 'The linked meeting is no longer scheduled.', 'iarf-network' ), [ 'status' => 409, 'retryable' => false ] );
    }

    private function completion_mismatch_error() {
        return new WP_Error( 'meeting_completion_mismatch', __( 'The linked meeting no longer matches this called poll date.', 'iarf-network' ), [ 'status' => 409, 'retryable' => false ] );
    }

    private function completion_intent_invalid_error() {
        return new WP_Error( 'completion_intent_invalid', __( 'The meeting completion intent is invalid.', 'iarf-network' ), [ 'status' => 409, 'retryable' => false ] );
    }

    private function meeting_read_failed_error() {
        return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
    }
}
