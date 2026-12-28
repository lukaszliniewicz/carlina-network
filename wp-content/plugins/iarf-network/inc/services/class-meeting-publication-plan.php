<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-meeting-draft-contract.php';
require_once __DIR__ . '/class-request-idempotency-store.php';
require_once dirname( __DIR__ ) . '/lms/services/class-lms-connections.php';

/** Read-only preparation shared by draft preview and operational creation. */
final class IARF_Meeting_Publication_Plan {
    private const TYPE_FIELDS = [
        'export_to_calendar' => 'default_export_to_calendar',
        'calendar_audience' => 'default_calendar_audience',
        'calendar_category_id' => 'default_calendar_category_id',
        'share_zoom_with_calendar' => 'default_share_zoom',
    ];

    /** The group's meeting Drive folder, or '' when the group has none. */
    public static function group_drive_folder( int $group_id ): string {
        $parent = groups_get_groupmeta( $group_id, 'iarf_meetings_gdrive_parent_id', true );
        if ( ! $parent ) {
            $folders = groups_get_groupmeta( $group_id, 'iarf_gdrive_folders', true );
            $parent = is_array( $folders ) && ! empty( $folders[0]['id'] ) ? $folders[0]['id'] : groups_get_groupmeta( $group_id, 'iarf_gdrive_folder_id', true );
        }
        return is_string( $parent ) ? $parent : '';
    }

    public function initial_payload( $group_id, array $raw ): array|WP_Error {
        $initial = $this->initial_settings( (int) $group_id, $raw );
        return is_wp_error( $initial ) ? $initial : $initial['payload'];
    }

    /** Canonical ID shape and current existence, shared by both publication paths. */
    public function validate_participants( $user_ids ): array|WP_Error {
        $normalized = IARF_Meeting_Draft_Contract::normalize( [ 'participant_user_ids' => $user_ids ] );
        if ( is_wp_error( $normalized ) ) return $this->invalid_participants();
        foreach ( $normalized['participant_user_ids'] as $id ) {
            if ( ! get_userdata( $id ) ) return $this->invalid_participants();
        }
        return $normalized['participant_user_ids'];
    }

    /** Fill omitted initial settings before the contract supplies complete defaults. */
    private function initial_settings( int $group_id, array $raw ): array|WP_Error {
        $type_id = IARF_Meeting_Draft_Contract::normalize( [ 'type_id' => $raw['type_id'] ?? 0 ] );
        if ( is_wp_error( $type_id ) ) return $type_id;
        $type = $this->type_defaults( $group_id, $type_id['type_id'] );
        if ( is_wp_error( $type ) ) return $type;
        if ( null !== $type ) {
            foreach ( self::TYPE_FIELDS as $field => $default ) {
                if ( ! array_key_exists( $field, $raw ) ) $raw[ $field ] = $type[ $default ];
            }
        }
        return [ 'payload' => $raw, 'type' => $type ];
    }

    private function type_defaults( int $group_id, int $type_id ): array|WP_Error|null {
        if ( $type_id < 1 ) return null;
        global $wpdb;
        $wpdb->last_error = '';
        $type = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND group_id = %d', $wpdb->prefix . 'iarf_group_meeting_types', $type_id, $group_id ) );
        if ( ! empty( $wpdb->last_error ) || ! is_object( $type ) || (int) ( $type->group_id ?? 0 ) !== $group_id || (int) ( $type->id ?? 0 ) !== $type_id ) {
            return new WP_Error( 'meeting_draft_invalid', __( 'Choose a meeting type of this group.', 'iarf-network' ), [ 'status' => 400, 'field' => 'type_id', 'path' => '/type_id' ] );
        }
        return [ 'id' => $type_id, 'default_export_to_calendar' => (int) $type->default_export_to_calendar, 'default_calendar_audience' => $type->default_calendar_audience, 'default_calendar_category_id' => (int) ( $type->default_calendar_category_id ?? 0 ), 'default_share_zoom' => (int) $type->default_share_zoom, 'default_shared_artifacts' => json_decode( $type->default_shared_artifacts ?: '[]', true ) ];
    }

    private function invalid_participants(): WP_Error {
        return new WP_Error( 'meeting_draft_invalid', __( 'Choose the people for this meeting again.', 'iarf-network' ), [ 'status' => 400, 'field' => 'participant_user_ids', 'path' => '/participant_user_ids' ] );
    }

    public function preview( $group_id, array $payload ) {
        $errors = [];
        $warnings = [];
        $initial = $this->initial_settings( (int) $group_id, $payload );
        $effective = is_wp_error( $initial ) ? $initial : IARF_Meeting_Draft_Contract::normalize( $initial['payload'] );
        if ( is_wp_error( $effective ) ) {
            return $this->report( [], [], [ [ 'code' => $effective->get_error_code(), 'field' => ltrim( (string) ( $effective->get_error_data()['path'] ?? '' ), '/' ), 'message' => $effective->get_error_message() ] ], [] );
        }
        $group_id = (int) $group_id;
        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( (int) ( $group->id ?? 0 ) !== $group_id ) $this->error( $errors, 'group_id', 'meeting_draft_missing', __( 'Meeting draft not found.', 'iarf-network' ) );
        $timezone = $effective['timezone'] ?? iarf_default_iana_timezone();
        if ( ! iarf_is_valid_iana_timezone( $timezone ) ) $this->error( $errors, 'timezone', 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ) );
        $effective['timezone'] = $timezone;
        if ( '' === trim( $effective['title'] ?? '' ) ) $this->error( $errors, 'title', 'missing_title', __( 'Meeting title is required.', 'iarf-network' ) );
        $mode = $effective['schedule_mode'] ?? 'undecided';
        if ( 'undecided' === $mode ) $this->error( $errors, 'schedule_mode', 'missing_schedule', __( 'Choose a date or a scheduling poll before publishing.', 'iarf-network' ) );
        if ( 'date' === $mode ) {
            $raw = $effective['start_at'] ?? '';
            $date = is_string( $raw ) && preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?(?:Z|[+-]\d{2}:?\d{2})?$/D', $raw ) ? date_parse( $raw ) : null;
            if ( ! $date || $date['error_count'] || $date['warning_count'] ) {
                $this->error( $errors, 'start_at', 'missing_start', __( 'Meeting date is required.', 'iarf-network' ) );
            } else {
                try {
                    $instant = new DateTimeImmutable( $raw, new DateTimeZone( $timezone ) );
                    $effective['start_at'] = $instant->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
                    if ( ! empty( $effective['generate_zoom'] ) && '' === ( $effective['zoom_join_url'] ?? '' ) && $instant->getTimestamp() <= time() ) $this->error( $errors, 'start_at', 'past_zoom', __( 'Zoom meetings can only be auto-created for future meetings.', 'iarf-network' ) );
                } catch ( Throwable $error ) {
                    $this->error( $errors, 'start_at', 'missing_start', __( 'Meeting date is required.', 'iarf-network' ) );
                }
            }
        } elseif ( 'poll' === $mode ) {
            $effective['start_at'] = null;
            if ( ! empty( $effective['generate_zoom'] ) ) {
                $effective['generate_zoom'] = false;
                $warnings[] = 'You can generate Zoom when choosing the final poll date.';
            }
            $options = $effective['poll']['poll_options'] ?? [];
            if ( ! $options ) $this->error( $errors, 'poll.poll_options', 'missing_poll_options', __( 'Scheduling poll options are required.', 'iarf-network' ) );
            foreach ( $options as $index => $option ) {
                $value = is_array( $option ) ? ( $option['value'] ?? $option['label'] ?? $option['start_at'] ?? '' ) : $option;
                $parsed = is_string( $value ) && preg_match( '/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/D', $value ) ? date_parse( $value ) : null;
                if ( ! $parsed || $parsed['error_count'] || $parsed['warning_count'] ) $this->error( $errors, 'poll.poll_options.' . $index, 'invalid_option', /* translators: %d: position of the option in the scheduling poll, counted from 1. */ sprintf( __( 'Scheduling poll option %d is not a valid date and time.', 'iarf-network' ), (int) $index + 1 ) );
            }
        }
        $effective = $this->further_dates( $effective, $errors );
        $ids = $effective['participant_user_ids'] ?? [];
        $participants = $this->validate_participants( $ids );
        if ( is_wp_error( $participants ) ) $this->error( $errors, 'participant_user_ids', $participants->get_error_code(), $participants->get_error_message() );
        if ( 'selected' === ( $effective['notification_audience'] ?? 'group' ) && ! $ids ) $this->error( $errors, 'participant_user_ids', 'meeting_participants_required', __( 'Select at least one participant.', 'iarf-network' ) );
        if ( ! empty( $effective['reminders']['enabled'] ) ) {
            if ( 'selected' === $effective['reminders']['audience'] && ! $ids ) $this->error( $errors, 'reminders.audience', 'meeting_participants_required', __( 'Select at least one participant for meeting reminders.', 'iarf-network' ) );
            if ( 'poll' === $mode ) $warnings[] = __( 'Automatic reminders will be scheduled after the final meeting date is chosen.', 'iarf-network' );
            if ( 'date' === $mode && ! empty( $effective['start_at'] ) ) {
                $start = strtotime( $effective['start_at'] . ' UTC' );
                foreach ( $effective['reminders']['days_before'] as $days ) {
                    if ( $start && $start - $days * 86400 <= time() ) $warnings[] = sprintf( __( 'The %d-day reminder time has passed and will be skipped.', 'iarf-network' ), $days );
                }
            }
        }

        $resolved = [ 'group_id' => $group_id, 'type' => $initial['type'] ];
        if ( ! empty( $effective['export_to_calendar'] ) && (int) ( $effective['calendar_category_id'] ?? 0 ) < 1 ) $this->error( $errors, 'calendar_category_id', 'calendar_category_required', __( 'Choose a calendar category before publishing this meeting.', 'iarf-network' ) );
        $parent = $effective['gdrive_parent_id'] ?? '';
        if ( '' === $parent ) $parent = self::group_drive_folder( (int) $group_id );
        $requested = $effective['storage_provider'] ?? '';
        $drive = 'gdrive' === $requested || ( '' === $requested && ! empty( $parent ) && empty( $effective['use_local_storage'] ) );
        $resolved['storage_provider'] = $drive ? 'gdrive' : 'local';
        $resolved['gdrive_parent_id'] = $drive && is_string( $parent ) ? $parent : '';
        if ( $drive && '' === $resolved['gdrive_parent_id'] ) $this->error( $errors, 'gdrive_parent_id', 'missing_drive_folder', __( 'Choose a Google Drive folder for this meeting, or store its files on this site.', 'iarf-network' ) );
        if ( $drive && ( ! class_exists( 'IARF_GDrive_Service' ) || ! IARF_LMS_Connections::library() ) ) $this->error( $errors, 'storage_provider', 'drive_unavailable', __( 'Google Drive is not available on this site. Store the files on this site instead.', 'iarf-network' ) );
        // Do not instantiate Drive here: its credential accessor can refresh a token.
        $resolved['zoom_requested'] = 'date' === $mode && ! empty( $effective['generate_zoom'] ) && empty( $effective['zoom_join_url'] );
        if ( $resolved['zoom_requested'] && ! class_exists( 'IARF_LMS_Zoom_Service' ) && ! file_exists( dirname( __DIR__ ) . '/lms/services/class-zoom-service.php' ) ) $this->error( $errors, 'generate_zoom', 'zoom_unavailable', __( 'Zoom service is unavailable.', 'iarf-network' ) );
        if ( ! $drive && ! empty( $effective['create_agenda'] ) ) $this->error( $errors, 'create_agenda', 'agenda_needs_drive', __( 'An agenda needs a Google Drive folder. Turn off the agenda, or store the meeting files in Google Drive.', 'iarf-network' ) );
        foreach ( $effective['artifacts'] ?? [] as $index => $artifact ) {
            if ( ! $drive && ( ! empty( $artifact['create_google_file'] ) || ! empty( $artifact['create_shortcut'] ) || ( ! empty( $artifact['gdrive_file_id'] ) && empty( $artifact['link_existing'] ) ) ) ) $this->error( $errors, 'artifacts.' . $index, 'no_meeting_folder', __( 'This meeting does not have a Google Drive folder.', 'iarf-network' ) );
        }
        if ( empty( $effective['publish_activity'] ) ) $effective['send_notifications'] = false;
        if ( empty( $effective['send_notifications'] ) || ! empty( $effective['disable_email_notifications'] ) ) $effective['send_email_notifications'] = false;
        if ( ! empty( $effective['repeat'] ) && ! $errors && ! empty( $effective['publish_activity'] ) && self::post_text( $effective ) === (string) ( $effective['announcement'] ?? '' ) ) $warnings[] = __( 'The post text is too long to name the further dates as well. Shorten it, or mention them yourself.', 'iarf-network' );
        $effective['notify_all'] = ! empty( $effective['publish_activity'] ) && ! empty( $effective['send_notifications'] ) && ! empty( $effective['notify_all'] );
        return $this->report( $effective, $resolved, $errors, $warnings );
    }

    /** The further dates in UTC, each after the one before it. A meeting without a set date has none. */
    private function further_dates( array $effective, array &$errors ): array {
        if ( ! isset( $effective['repeat'] ) ) return $effective;
        if ( 'date' !== ( $effective['schedule_mode'] ?? '' ) || empty( $effective['start_at'] ) ) {
            unset( $effective['repeat'] );
            return $effective;
        }
        $before = $effective['start_at'];
        foreach ( $effective['repeat']['also_at'] as $index => $date ) {
            $date = gmdate( 'Y-m-d H:i:s', (int) strtotime( $date ) );
            if ( $date <= $before ) {
                $this->error( $errors, 'repeat', 'repeat_order', __( 'Each further date must be later than the one before it.', 'iarf-network' ) );
                break;
            }
            $effective['repeat']['also_at'][ $index ] = $before = $date;
        }
        return $effective;
    }

    /** The post text of the first meeting, with the further dates under it in the language of the site. Without them where they do not fit. */
    public static function post_text( array $payload ): string {
        $text  = (string) ( $payload['announcement'] ?? '' );
        $dates = $payload['repeat']['also_at'] ?? [];
        if ( ! $dates || empty( $payload['publish_activity'] ) ) return $text;
        $switched = switch_to_locale( get_locale() );
        $zone = new DateTimeZone( $payload['timezone'] );
        $days = array_map( static fn( $date ) => (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $date . ' UTC' ), $zone ), $dates );
        /* translators: %s: a list of dates, such as "17 January 2027, 21 February 2027". */
        $line = '<p class="iarf-further-dates">' . esc_html( sprintf( __( 'Further dates: %s', 'iarf-network' ), implode( ', ', $days ) ) ) . '</p>';
        if ( $switched ) restore_previous_locale();
        return mb_strlen( $text . $line ) > IARF_Meeting_Draft_Contract::announcement_limit() ? $text : $text . $line;
    }

    private function report( array $effective, array $resolved, array $errors, array $warnings ) {
        $effects = [ 'meeting' => true, 'poll' => 'poll' === ( $effective['schedule_mode'] ?? '' ), 'zoom' => ! empty( $resolved['zoom_requested'] ), 'storage' => $resolved['storage_provider'] ?? 'local', 'agenda' => ! empty( $effective['create_agenda'] ), 'artifacts' => count( $effective['artifacts'] ?? [] ), 'activity' => ! empty( $effective['publish_activity'] ), 'notifications' => ! empty( $effective['send_notifications'] ), 'calendar' => ! empty( $effective['export_to_calendar'] ) ];
        return [ 'ready' => ! $errors, 'errors' => $errors, 'blockers' => $errors, 'warnings' => $warnings, 'effects' => $effects, 'effective_payload' => $effective, 'resolved' => $resolved, 'preview_hash' => IARF_Request_Idempotency_Store::payload_hash( [ 'effective_payload' => $effective, 'resolved' => $resolved ] ) ];
    }

    private function error( array &$errors, $field, $code, $message ) {
        $errors[] = [ 'code' => $code, 'field' => $field, 'message' => $message ];
    }
}
