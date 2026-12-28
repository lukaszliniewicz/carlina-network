<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-artifact-read-store.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';

/** Own the checked Calendar projection of canonical meeting rows. */
final class IARF_Meeting_Calendar_Service {
    public function publish( $meeting, array $preferences ) {
        return IARF_Meeting_Resource_Lock::run( 'calendar', (int) $meeting->id, function() use ( $meeting, $preferences ) {
            $fresh = $this->fresh_meeting( $meeting );
            if ( is_wp_error( $fresh ) ) return $fresh;

            $saved = $this->save_preferences( $fresh, $preferences );
            if ( is_wp_error( $saved ) ) return $saved;

            return $this->sync_locked( $saved );
        } );
    }

    public function sync( $meeting ) {
        return IARF_Meeting_Resource_Lock::run( 'calendar', (int) $meeting->id, function() use ( $meeting ) {
            $fresh = $this->fresh_meeting( $meeting );
            if ( is_wp_error( $fresh ) ) return $fresh;

            $snapshot = clone $meeting;
            $snapshot->calendar_event_id = (int) $fresh->calendar_event_id;
            return $this->sync_locked( $snapshot );
        } );
    }

    public function unpublish( $meeting ) {
        return IARF_Meeting_Resource_Lock::run( 'calendar', (int) $meeting->id, function() use ( $meeting ) {
            $fresh = $this->fresh_meeting( $meeting );
            if ( is_wp_error( $fresh ) ) return $fresh;

            $snapshot = clone $meeting;
            $snapshot->calendar_event_id = (int) $fresh->calendar_event_id;
            return $this->unpublish_locked( $snapshot );
        } );
    }

    /** Delete a source projection after verified primary deletion, without a pointer write. */
    public function unpublish_deleted( $meeting ) {
        if ( ! is_object( $meeting ) || (int) ( $meeting->id ?? 0 ) <= 0 || (int) ( $meeting->group_id ?? 0 ) <= 0 ) {
            return new WP_Error( 'calendar_delete_invalid', __( 'Could not verify meeting deletion.', 'iarf-network' ), [ 'status' => 400, 'retryable' => false ] );
        }
        return IARF_Meeting_Resource_Lock::run( 'calendar', (int) $meeting->id, function() use ( $meeting ) {
            global $wpdb;
            $wpdb->last_error = '';
            try {
                $current = ( new IARF_Meeting_Read_Store() )->find( (int) $meeting->id );
            } catch ( Throwable $throwable ) {
                $current = null;
            }
            if ( ! empty( $wpdb->last_error ) || ! is_wp_error( $current ) || 'meeting_not_found' !== $current->get_error_code() ) {
                return new WP_Error( 'calendar_delete_primary_unverified', __( 'Could not verify meeting deletion.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
            }
            return $this->unpublish_locked( $meeting, false );
        } );
    }

    /** Caller already owns the calendar resource lock. */
    public function resolve_reference( $meeting ) {
        if ( (int) ( $meeting->calendar_event_id ?? 0 ) > 0 ) return $meeting;

        $event_id = $this->source_event_id( $meeting );
        if ( is_wp_error( $event_id ) ) return $event_id;
        if ( $event_id <= 0 ) return $meeting;

        $saved = $this->write_reference( $meeting, 0, $event_id, 1, 'reference_adoption', $event_id );
        if ( is_wp_error( $saved ) ) return $saved;

        $snapshot = clone $meeting;
        $snapshot->calendar_event_id = $event_id;
        $snapshot->export_to_calendar = 1;
        return $snapshot;
    }

    private function fresh_meeting( $meeting ) {
        try {
            $fresh = ( new IARF_Meeting_Read_Store() )->find_for_group(
                (int) $meeting->group_id,
                (int) $meeting->id
            );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        if ( is_wp_error( $fresh ) ) return $fresh;
        if ( ! is_object( $fresh ) ) {
            return new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }
        return $fresh;
    }

    private function source_event_id( $meeting, $event_id = 0 ) {
        if ( ! class_exists( 'IARF_Events_Service' ) ) {
            return new WP_Error( 'calendar_unavailable', __( 'The calendar source lookup is unavailable.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        try {
            $found = IARF_Events_Service::find_event_by_source(
                'iarf_meeting',
                (int) $meeting->id,
                (int) $meeting->group_id,
                (int) $event_id
            );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'calendar_source_read_failed', __( 'Could not resolve the calendar event source.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        if ( is_wp_error( $found ) ) return $found;
        if ( is_int( $found ) && $found >= 0 ) return $found;
        if ( is_string( $found ) && ctype_digit( $found ) ) return (int) $found;

        return new WP_Error( 'calendar_source_read_failed', __( 'Could not resolve the calendar event source.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
    }

    private function reconciliation_context( $stage, $meeting, $event_id = 0 ) {
        $context = [
            'stage' => (string) $stage,
            'meeting_id' => (int) $meeting->id,
            'group_id' => (int) $meeting->group_id,
            'reconciliation_required' => true,
        ];
        if ( (int) $event_id > 0 ) $context['calendar_event_id'] = (int) $event_id;
        return $context;
    }

    private function error_with_context( WP_Error $error, array $context ) {
        $data = $error->get_error_data();
        if ( ! is_array( $data ) ) {
            $data = null === $data ? [] : [ 'original_data' => $data ];
        }
        return new WP_Error(
            $error->get_error_code(),
            $error->get_error_message(),
            array_merge( $data, $context )
        );
    }

    private function readback_meeting( $meeting, $stage, $event_id = 0 ) {
        try {
            $current = ( new IARF_Meeting_Read_Store() )->find_for_group(
                (int) $meeting->group_id,
                (int) $meeting->id
            );
        } catch ( Throwable $throwable ) {
            $current = new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        if ( is_wp_error( $current ) ) {
            $context = $this->reconciliation_context( $stage, $meeting, $event_id );
            if ( 'meeting_not_found' === $current->get_error_code() ) {
                $context['retryable'] = false;
            }
            return $this->error_with_context( $current, $context );
        }
        if ( ! is_object( $current ) ) {
            $error = new WP_Error( 'meeting_read_failed', __( 'Could not load the meeting.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
            return $this->error_with_context( $error, $this->reconciliation_context( $stage, $meeting, $event_id ) );
        }
        return $current;
    }

    private function write_reference( $meeting, $expected_event_id, $event_id, $export, $stage, $context_event_id = 0 ) {
        global $wpdb;
        $context = $this->reconciliation_context( $stage, $meeting, $context_event_id );
        $values = [ 'calendar_event_id' => (int) $event_id, 'export_to_calendar' => (int) $export ];
        if ( (int) $expected_event_id !== (int) $event_id || (int) ( $meeting->export_to_calendar ?? 0 ) !== (int) $export ) {
            $values['updated_at'] = current_time( 'mysql', true );
        }
        try {
            $saved = $wpdb->update(
                $wpdb->prefix . 'iarf_group_meetings',
                $values,
                [
                    'id' => (int) $meeting->id,
                    'group_id' => (int) $meeting->group_id,
                    'calendar_event_id' => (int) $expected_event_id,
                ]
            );
        } catch ( Throwable $throwable ) {
            return new WP_Error(
                'calendar_reference_save_failed',
                __( 'Could not save the meeting calendar reference.', 'iarf-network' ),
                array_merge( [ 'status' => 503, 'retryable' => true ], $context )
            );
        }

        if ( false === $saved || null === $saved || ! is_int( $saved ) || $saved < 0 || ! empty( $wpdb->last_error ) ) {
            return new WP_Error(
                'calendar_reference_save_failed',
                __( 'Could not save the meeting calendar reference.', 'iarf-network' ),
                array_merge( [ 'status' => 503, 'retryable' => true ], $context )
            );
        }

        $current = $this->readback_meeting( $meeting, $stage, $context_event_id );
        if ( is_wp_error( $current ) ) return $current;
        if (
            (int) ( $current->calendar_event_id ?? 0 ) !== (int) $event_id
            || (int) ( $current->export_to_calendar ?? 0 ) !== (int) $export
        ) {
            return new WP_Error(
                'calendar_reference_conflict',
                __( 'The meeting calendar reference changed during reconciliation.', 'iarf-network' ),
                array_merge( [ 'status' => 409, 'retryable' => true ], $context )
            );
        }

        return $current;
    }

    private function save_preferences( $meeting, array $preferences ) {
        global $wpdb;
        $values = [
            'export_to_calendar' => (int) ( $preferences['export_to_calendar'] ?? 1 ),
            'calendar_audience' => (string) ( $preferences['calendar_audience'] ?? '' ),
            'share_zoom_with_calendar' => (int) ( $preferences['share_zoom_with_calendar'] ?? 0 ),
            'calendar_category_id' => (int) ( $preferences['calendar_category_id'] ?? 0 ),
        ];
        if (
            (int) ( $meeting->export_to_calendar ?? 0 ) !== $values['export_to_calendar']
            || (string) ( $meeting->calendar_audience ?? '' ) !== $values['calendar_audience']
            || (int) ( $meeting->share_zoom_with_calendar ?? 0 ) !== $values['share_zoom_with_calendar']
            || (int) ( $meeting->calendar_category_id ?? 0 ) !== $values['calendar_category_id']
        ) {
            $values['updated_at'] = current_time( 'mysql', true );
        }

        try {
            $saved = $wpdb->update(
                $wpdb->prefix . 'iarf_group_meetings',
                $values,
                [ 'id' => (int) $meeting->id, 'group_id' => (int) $meeting->group_id ]
            );
        } catch ( Throwable $throwable ) {
            return new WP_Error( 'calendar_preferences_save_failed', __( 'Could not save the meeting calendar preferences.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        if ( false === $saved || null === $saved || ! is_int( $saved ) || $saved < 0 || ! empty( $wpdb->last_error ) ) {
            return new WP_Error( 'calendar_preferences_save_failed', __( 'Could not save the meeting calendar preferences.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
        }

        $current = $this->fresh_meeting( $meeting );
        if ( is_wp_error( $current ) ) return $current;
        if (
            (int) ( $current->export_to_calendar ?? 0 ) !== $values['export_to_calendar']
            || (string) ( $current->calendar_audience ?? '' ) !== $values['calendar_audience']
            || (int) ( $current->share_zoom_with_calendar ?? 0 ) !== $values['share_zoom_with_calendar']
            || (int) ( $current->calendar_category_id ?? 0 ) !== $values['calendar_category_id']
        ) {
            return new WP_Error( 'calendar_preferences_conflict', __( 'The meeting calendar preferences changed while publishing.', 'iarf-network' ), [ 'status' => 409, 'retryable' => true ] );
        }
        return $current;
    }

    private function sync_locked( $meeting ) {
        if ( empty( $meeting->export_to_calendar ) && empty( $meeting->calendar_event_id ) ) {
            return [ 'success' => true ];
        }
        if ( empty( $meeting->start_at ) ) {
            return new WP_Error( 'meeting_not_scheduled', __( 'Choose a meeting date before publishing to the calendar.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $resolved = $this->resolve_reference( $meeting );
        if ( is_wp_error( $resolved ) ) return $resolved;
        $meeting = $resolved;

        $payload = $this->build_calendar_payload( $meeting );
        if ( is_wp_error( $payload ) ) return $payload;

        $event_id = (int) ( $meeting->calendar_event_id ?? 0 );
        // A meeting without a post in the group is not announced by its calendar entry either, now or when it moves.
        if ( isset( $meeting->publish_activity ) && ! (int) $meeting->publish_activity ) $payload['notification_policy'] = [ 'announcements' => 'suppress' ];
        try {
            $request = new WP_REST_Request(
                $event_id > 0 ? 'PUT' : 'POST',
                $event_id > 0 ? '/iarf-cal/v1/events/' . $event_id : '/iarf-cal/v1/events'
            );
            $request->set_param( '_minimal', true );
            foreach ( $payload as $key => $value ) {
                $request->set_param( $key, $value );
            }

            $response = IARF_Events_Service::dispatch_request( $request );
            if ( $response->is_error() ) {
                $error = $response->as_error();
                if ( is_wp_error( $error ) ) return $error;
                return $this->invalid_response( $meeting, 'dispatch_error', $event_id );
            }
            $data = $response->get_data();
        } catch ( Throwable $throwable ) {
            return new WP_Error(
                'calendar_sync_failed',
                __( 'The meeting could not be synchronized with the calendar.', 'iarf-network' ),
                array_merge( [ 'status' => 503, 'retryable' => true ], $this->reconciliation_context( 'dispatch', $meeting, $event_id ) )
            );
        }

        $response_event_id = is_array( $data ) ? $this->positive_id( $data['id'] ?? null ) : 0;
        if ( $response_event_id <= 0 || ( $event_id > 0 && $response_event_id !== $event_id ) ) {
            return $this->invalid_response( $meeting, 'response', $event_id );
        }

        if ( $event_id <= 0 ) {
            $saved = $this->write_reference( $meeting, 0, $response_event_id, 1, 'post_reference_save', $response_event_id );
            if ( is_wp_error( $saved ) ) return $saved;
        }

        return [ 'success' => true, 'event' => $data ];
    }

    private function unpublish_locked( $meeting, $clear_reference = true ) {
        $pointer_id = (int) ( $meeting->calendar_event_id ?? 0 );
        $event_id = 0;
        if ( $pointer_id > 0 ) {
            $found = $this->source_event_id( $meeting, $pointer_id );
            if ( is_wp_error( $found ) ) return $found;
            $event_id = $found;
        }
        if ( $event_id <= 0 ) {
            $found = $this->source_event_id( $meeting );
            if ( is_wp_error( $found ) ) return $found;
            $event_id = $found;
        }

        $context_event_id = $event_id > 0 ? $event_id : $pointer_id;
        if ( $event_id > 0 ) {
            try {
                $request = new WP_REST_Request( 'DELETE', '/iarf-cal/v1/events/' . $event_id );
                $request->set_param( 'force', true );
                $response = IARF_Events_Service::dispatch_request( $request );
                if ( $response->is_error() ) {
                    $error = $response->as_error();
                    if ( is_wp_error( $error ) ) return $error;
                    return $this->delete_failed( $meeting, 'delete_error', $event_id );
                }
            } catch ( Throwable $throwable ) {
                return $this->delete_failed( $meeting, 'delete', $event_id );
            }

            $remaining = $this->source_event_id( $meeting, $event_id );
            if ( is_wp_error( $remaining ) ) {
                return $this->error_with_context( $remaining, $this->reconciliation_context( 'delete_verify', $meeting, $event_id ) );
            }
            if ( $remaining > 0 ) {
                return new WP_Error(
                    'calendar_delete_incomplete',
                    __( 'The calendar event remains after deletion.', 'iarf-network' ),
                    array_merge( [ 'status' => 503, 'retryable' => true ], $this->reconciliation_context( 'delete_verify', $meeting, $event_id ) )
                );
            }
        }

        if ( ! $clear_reference ) return [ 'success' => true ];
        $cleared = $this->write_reference( $meeting, $pointer_id, 0, 0, 'unpublish_reference_clear', $context_event_id );
        if ( is_wp_error( $cleared ) ) return $cleared;
        return [ 'success' => true ];
    }

    private function invalid_response( $meeting, $stage, $event_id = 0 ) {
        return new WP_Error(
            'calendar_response_invalid',
            __( 'The calendar returned an invalid event response.', 'iarf-network' ),
            array_merge( [ 'status' => 503, 'retryable' => true ], $this->reconciliation_context( $stage, $meeting, $event_id ) )
        );
    }

    private function delete_failed( $meeting, $stage, $event_id ) {
        return new WP_Error(
            'calendar_delete_failed',
            __( 'The meeting could not be removed from the calendar.', 'iarf-network' ),
            array_merge( [ 'status' => 503, 'retryable' => true ], $this->reconciliation_context( $stage, $meeting, $event_id ) )
        );
    }

    private function positive_id( $value ) {
        if ( is_int( $value ) && $value > 0 ) return $value;
        if ( is_string( $value ) && ctype_digit( $value ) ) {
            $value = (int) $value;
            if ( $value > 0 ) return $value;
        }
        return 0;
    }

    private function build_calendar_payload( $meeting ) {
        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        $start_local = $this->utc_to_local_input( $meeting->start_at, $meeting->timezone );
        $end_local = $this->utc_to_local_input( gmdate( 'Y-m-d H:i:s', strtotime( $meeting->start_at ) + ( (int) $meeting->duration_minutes * 60 ) ), $meeting->timezone );

        $description = $this->build_calendar_description( $meeting );
        if ( is_wp_error( $description ) ) return $description;
        if ( trim( wp_strip_all_tags( $description ) ) === '' ) {
            $description = '<p>Group meeting.</p>';
        }

        if ( empty( $meeting->calendar_category_id ) ) {
            return new WP_Error( 'calendar_category_required', __( 'Choose a calendar category before publishing this meeting.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $share_zoom_link = ! empty( $meeting->share_zoom_with_calendar ) && ! empty( $meeting->zoom_join_url );
        $payload = [
            'title' => $meeting->title,
            'description' => $description,
            'start_date' => $start_local,
            'end_date' => $end_local,
            'event_timezone' => $meeting->timezone ?: 'UTC',
            'location_type' => 'online',
            'online_link' => $share_zoom_link ? $meeting->zoom_join_url : '',
            'online_link_pending' => $share_zoom_link ? 0 : 1,
            'working_group_id' => (int) $meeting->group_id,
            'organiser_type' => 'member_group',
            'organiser_detail' => ! empty( $group->name ) ? $group->name : '',
            'calendar_audience' => $meeting->calendar_audience ?: 'network_members',
            'visibility' => $meeting->calendar_audience === 'public' ? 'public' : 'network_members',
            'meeting_id' => (int) $meeting->id,
            'source_type' => 'iarf_meeting',
            'source_id' => (int) $meeting->id,
            'source_sub_id' => (int) $meeting->group_id,
            'source_sync' => true,
            'source_revision' => hash( 'sha256', wp_json_encode( [
                'title' => (string) $meeting->title,
                'description' => (string) $description,
                'start_at' => (string) $meeting->start_at,
                'duration_minutes' => (int) $meeting->duration_minutes,
                'timezone' => (string) $meeting->timezone,
                'calendar_audience' => (string) $meeting->calendar_audience,
                'category_id' => (int) $meeting->calendar_category_id,
                'share_zoom' => (bool) $share_zoom_link,
            ] ) ),
            'category_id' => (int) $meeting->calendar_category_id,
        ];

        return $payload;
    }

    private function build_calendar_description( $meeting ) {
        $html = wp_kses_post( $meeting->description );
        $artifacts = ( new IARF_Meeting_Artifact_Read_Store() )->rows(
            (int) $meeting->id,
            (int) $meeting->group_id,
            true
        );
        if ( is_wp_error( $artifacts ) ) return $artifacts;

        if ( ! empty( $artifacts ) ) {
            $html .= '<h4>Meeting materials</h4><ul>';
            foreach ( $artifacts as $artifact ) {
                // A file stored here is reached through the meeting's page, where each member's own access is checked.
                $url = $artifact->url;
                if ( $artifact->provider === 'local' ) {
                    $url = $meeting->calendar_audience !== 'public' ? iarf_meeting_reminder_url( $meeting ) : '';
                }
                if ( $url ) {
                    $html .= sprintf( '<li><a href="%s">%s</a></li>', esc_url( $url ), esc_html( $artifact->title ) );
                }
            }
            $html .= '</ul>';
        }

        return $html;
    }

    private function utc_to_local_input( $utc, $timezone ) {
        try {
            $dt = new DateTime( $utc, new DateTimeZone( 'UTC' ) );
            $dt->setTimezone( new DateTimeZone( $timezone ?: 'UTC' ) );
            return $dt->format( 'Y-m-d\TH:i' );
        } catch ( Exception $e ) {
            return gmdate( 'Y-m-d\TH:i', strtotime( $utc ) );
        }
    }
}
