<?php
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-meeting-artifact-media-service.php';
require_once __DIR__ . '/class-ics-writer.php';
require_once __DIR__ . '/class-meeting-artifact-read-store.php';
require_once __DIR__ . '/class-meeting-artifact-command-service.php';
require_once __DIR__ . '/class-meeting-calendar-service.php';
require_once __DIR__ . '/class-meeting-resource-lock.php';
require_once __DIR__ . '/class-meeting-zoom-service.php';
require_once __DIR__ . '/class-meeting-zoom-command-service.php';
require_once __DIR__ . '/class-meeting-storage-service.php';
require_once __DIR__ . '/class-meeting-activity-service.php';
require_once __DIR__ . '/class-meeting-activity-publication-service.php';
require_once __DIR__ . '/class-meeting-completion-service.php';
require_once __DIR__ . '/class-meeting-command-store.php';
require_once __DIR__ . '/class-meeting-creation-service.php';
require_once __DIR__ . '/class-meeting-publication-plan.php';
require_once __DIR__ . '/class-meeting-deletion-service.php';
require_once __DIR__ . '/class-meeting-read-store.php';
require_once __DIR__ . '/class-meeting-participant-store.php';

class IARF_Meetings_Service {
    /**
     * Authorize an Events projection through the Meetings domain boundary.
     */
    public static function can_manage_calendar_source( $meeting_id, $expected_group_id = 0, $user_id = null ) {
        $meeting_id = absint( $meeting_id );
        $expected_group_id = absint( $expected_group_id );
        $user_id = null === $user_id ? get_current_user_id() : absint( $user_id );
        if ( ! $meeting_id || ! $user_id ) return false;
        if ( user_can( $user_id, 'manage_options' ) ) return true;

        global $wpdb;
        $group_id = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT group_id FROM {$wpdb->prefix}iarf_group_meetings WHERE id = %d LIMIT 1",
            $meeting_id
        ) );
        if ( ! $group_id || ( $expected_group_id && $expected_group_id !== $group_id ) ) return false;

        return function_exists( 'iarf_meetings_user_can_manage_group' )
            && iarf_meetings_user_can_manage_group( $user_id, $group_id );
    }

    /**
     * Scheduled meeting projection for an actor's canonical group IDs.
     */
    public static function calendar_rows_for_groups( array $group_ids, $from_mysql, $to_mysql ) {
        return self::calendar_rows_for_user( 0, $group_ids, $from_mysql, $to_mysql );
    }

    /**
     * Scheduled meetings visible to one actor.
     *
     * Group membership is the normal source of visibility. A meeting creator
     * and an explicitly invited/accepted/active participant are also valid
     * calendar audiences, even when the actor is not a member of the group.
     */
    public static function calendar_rows_for_user( $user_id, array $group_ids, $from_mysql, $to_mysql ) {
        $user_id = absint( $user_id );
        $group_ids = array_values( array_unique( array_filter( array_map( 'absint', $group_ids ) ) ) );
        if ( ! $group_ids && ! $user_id ) return array();

        global $wpdb;
        $table = $wpdb->prefix . 'iarf_group_meetings';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) return array();

        $scope = array();
        if ( $group_ids ) {
            $scope[] = 'm.group_id IN (' . implode( ',', $group_ids ) . ')';
        }
        if ( $user_id ) {
            $scope[] = 'm.created_by = ' . $user_id;

            $participants = $wpdb->prefix . 'iarf_group_meeting_participants';
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $participants ) ) === $participants ) {
                $scope[] = $wpdb->prepare(
                    "EXISTS (
                        SELECT 1 FROM {$participants} p
                        WHERE p.meeting_id = m.id
                          AND p.user_id = %d
                          AND LOWER(COALESCE(p.status, '')) IN ('invited', 'accepted', 'active')
                          AND " . iarf_meetings_not_banned_sql( 'p' ) . "
                    )",
                    $user_id
                );
            }
        }
        if ( ! $scope ) return array();

        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT m.*
             FROM {$table} m
             WHERE m.start_at IS NOT NULL
               AND m.start_at < %s
               AND TIMESTAMPADD(MINUTE, GREATEST(COALESCE(m.duration_minutes, 60), 1), m.start_at) >= %s
               AND LOWER(COALESCE(m.status, '')) NOT IN ('cancelled', 'draft', 'trash')
               AND (" . implode( ' OR ', $scope ) . ")
             ORDER BY m.start_at ASC, m.id ASC
             LIMIT 2000",
            (string) $to_mysql,
            (string) $from_mysql
        ) );

        // Keep a stable one-row-per-meeting contract even if a future query
        // adds joins for participant metadata.
        $unique = array();
        foreach ( $rows as $row ) {
            $id = absint( $row->id ?? 0 );
            if ( $id > 0 ) $unique[ $id ] = $row;
        }
        return array_values( $unique );
    }

    public static function register_artifact_media_hooks() {
        IARF_Meeting_Artifact_Media_Service::register_artifact_media_hooks();
    }

    public static function process_artifact_job( $artifact_id, $reason = 'updated', $attempt = 0 ) {
        return IARF_Meeting_Artifact_Media_Service::process_artifact_job( $artifact_id, $reason, $attempt );
    }

    public static function queue_local_image_artifact( $artifact_id, $reason = 'updated', $force = false ) {
        return IARF_Meeting_Artifact_Media_Service::queue_local_image_artifact( $artifact_id, $reason, $force );
    }

    public static function audit_meeting_artifacts( $args = [] ) {
        return IARF_Meeting_Artifact_Media_Service::audit_meeting_artifacts( $args );
    }

    public static function migrate_local_artifacts( $args = [] ) {
        return IARF_Meeting_Artifact_Media_Service::migrate_local_artifacts( $args );
    }

    public static function register_local_artifact( $artifact_id, $force = false ) {
        return IARF_Meeting_Artifact_Media_Service::register_local_artifact( $artifact_id, $force );
    }

    public static function get_artifact_job_state( $artifact_id ) {
        return IARF_Meeting_Artifact_Media_Service::get_artifact_job_state( $artifact_id );
    }

    public static function set_artifact_job_state( $artifact_id, $attempt = null, $reason = null ) {
        IARF_Meeting_Artifact_Media_Service::set_artifact_job_state( $artifact_id, $attempt, $reason );
    }

    public static function clear_artifact_job_state( $artifact_id ) {
        IARF_Meeting_Artifact_Media_Service::clear_artifact_job_state( $artifact_id );
    }

    private function meetings_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_group_meetings';
    }

    private function types_table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_group_meeting_types';
    }

    public function can_view_group_meetings( $group_id, $user_id = null ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        $enabled = groups_get_groupmeta( (int) $group_id, 'iarf_meetings_enabled', true );
        if ( $enabled !== '1' && ! iarf_meetings_user_can_manage_group( $user_id, (int) $group_id ) ) {
            return false;
        }
        return iarf_meetings_user_can_view_group( $user_id, (int) $group_id );
    }

    public function can_manage_group_meetings( $group_id, $user_id = null ) {
        $user_id = $user_id ? (int) $user_id : get_current_user_id();
        return iarf_meetings_user_can_manage_group( $user_id, (int) $group_id );
    }

    public function can_view_meeting( $group_id, $meeting_id, $user_id = null ) {
        $group_id = (int) $group_id;
        $meeting_id = (int) $meeting_id;
        $user_id = $user_id ? (int) $user_id : get_current_user_id();

        // Route group IDs are not authority. Resolve the exact meeting before
        // considering either group visibility or an invitation so a valid
        // participant record can never be replayed through another group.
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return false;

        if ( $this->can_view_group_meetings( (int) $meeting->group_id, $user_id ) ) return true;
        return function_exists( 'iarf_meetings_user_is_participant' )
            && iarf_meetings_user_is_participant( $user_id, (int) $meeting->id, (int) $meeting->group_id );
    }

    public function list_participants( $group_id, $meeting_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_view_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this meeting.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $rows = ( new IARF_Meeting_Participant_Store() )->rows( (int) $meeting->id, (int) $meeting->group_id );
        if ( is_wp_error( $rows ) ) return $rows;
        return $this->format_participant_rows( $rows );
    }

    public function replace_participants( $group_id, $meeting_id, $user_ids, $notify_new = true, $notification_audience = null ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can manage meeting participants.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $actor_id = get_current_user_id();
        $requested = array_values( array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) ) );
        $requested = array_values( array_filter( $requested, function( $user_id ) {
            return $user_id > 0 && get_userdata( $user_id );
        } ) );

        $replacement = ( new IARF_Meeting_Participant_Store() )->replace(
            (int) $meeting->group_id,
            (int) $meeting->id,
            $requested,
            $actor_id,
            $notification_audience
        );
        if ( is_wp_error( $replacement ) ) return $replacement;

        // The store returns the fresh locked meeting and verified committed
        // rows, so post-commit effects and the response use one snapshot.
        $meeting = $replacement['meeting'];
        $new_ids = $replacement['new_ids'];
        $removed_ids = $replacement['removed_ids'];
        $new_participant_record_ids = $replacement['new_participant_record_ids'];
        if ( $removed_ids ) {
            /** Fires when people were taken off the participants of a group meeting. */
            do_action( 'iarf_group_meeting_participants_removed', (int) $meeting->id, (int) $meeting->group_id, $removed_ids );
        }

        $root_id = (int) ( $meeting->activity_id ?? 0 );
        if ( $root_id > 0 && $removed_ids ) {
            $subscribers = bp_activity_get_meta( $root_id, 'iarf_activity_subscribers', true );
            if ( is_array( $subscribers ) ) {
                $subscribers = array_values( array_diff( array_map( 'intval', $subscribers ), $removed_ids ) );
                bp_activity_update_meta( $root_id, 'iarf_activity_subscribers', $subscribers );
            }
        }
        if ( $root_id > 0 && function_exists( 'iarf_topic_access_subscribe_user_to_root' ) ) {
            foreach ( $requested as $user_id ) {
                iarf_topic_access_subscribe_user_to_root( $root_id, $user_id );
            }
        }

        if ( $notify_new && $new_ids && $root_id > 0 && function_exists( 'iarf_notify_cohort' ) ) {
            $activity = new BP_Activity_Activity( $root_id );
            if ( ! empty( $activity->id ) ) {
                foreach ( $new_ids as $new_user_id ) {
                    $participant_record_id = (int) ( $new_participant_record_ids[ (int) $new_user_id ] ?? 0 );
                    if ( $participant_record_id <= 0 ) continue;
                    $delivery_identity = function_exists( 'iarf_meeting_invitation_delivery_identity' )
                        ? iarf_meeting_invitation_delivery_identity( (int) $meeting->id, $participant_record_id )
                        : null;
                    // The fallback wording is built in the invitee's language, as the invitation mail is.
                    IARF_Mail_Locale::in_locale( (int) $new_user_id, function () use ( $new_user_id, $actor_id, $activity, $meeting, $delivery_identity ) {
                        iarf_notify_cohort(
                            [ (int) $new_user_id ],
                            $actor_id,
                            $activity,
                            __( 'Invited to a meeting', 'iarf-network' ),
                            __( 'You were invited to a meeting', 'iarf-network' ),
                            'meeting_invite',
                            $this->meeting_invitation_url( $meeting ),
                            $delivery_identity
                        );
                    } );
                }
            }
        }

        if ( ! $this->can_view_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this meeting.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        return $this->format_participant_rows( $replacement['rows'] );
    }

    /** Format raw participant rows using the existing profile projection. */
    private function format_participant_rows( array $rows ) {
        return array_map( function( $row ) {
            $user_id = (int) $row->user_id;
            return [
                'user_id' => $user_id,
                'name' => bp_core_get_user_displayname( $user_id ),
                'mention_name' => bp_activity_get_user_mentionname( $user_id ),
                'avatar_urls' => [
                    'thumb' => get_avatar_url( $user_id, [ 'size' => 48 ] ),
                    'full' => get_avatar_url( $user_id, [ 'size' => 150 ] ),
                ],
                'role' => (string) $row->role,
                'status' => (string) $row->status,
                'invited_by' => (int) $row->invited_by,
                'created_at' => $row->created_at ? gmdate( 'c', strtotime( $row->created_at ) ) : null,
            ];
        }, $rows );
    }

    private function meeting_invitation_url( $meeting ) {
        if ( ! is_object( $meeting ) || empty( $meeting->id ) || empty( $meeting->group_id ) ) {
            return '';
        }

        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        if ( ! $group || empty( $group->slug ) ) return '';

        $path = '/network/groups/' . rawurlencode( (string) $group->slug ) . '/meetings/' . (int) $meeting->id;
        if ( ! empty( $meeting->scheduling_poll_id ) && (string) ( $meeting->status ?? '' ) === 'polling' ) {
            $path .= '/scheduling';
        }

        return home_url( $path );
    }

    public function list_meetings( $group_id, $params = [] ) {
        $page = $this->list_meetings_page( $group_id, $params );
        if ( is_wp_error( $page ) ) return $page;
        return $page['items'];
    }

    public function list_meetings_page( $group_id, $params = [] ) {
        $group_id = (int) $group_id;
        if ( ! $this->can_view_group_meetings( $group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view meetings for this group.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $page = ( new IARF_Meeting_Read_Store() )->page( $group_id, $params );
        if ( is_wp_error( $page ) ) return $page;
        $items = array_map( function( $row ) {
            return $this->format_meeting( $row, false );
        }, $page['rows'] );

        return [
            'items' => $items,
            'has_more' => $page['has_more'],
            'page' => $page['page'],
            'per_page' => $page['per_page'],
        ];
    }

    /**
     * Bounded canonical search used by the shared group-search surface.
     */
    public function search_meetings( $group_id, $term, $limit = 40 ) {
        $group_id = (int) $group_id;
        if ( ! $this->can_view_group_meetings( $group_id ) ) {
            return new WP_Error(
                'rest_forbidden',
                __( 'You do not have permission to view meetings for this group.', 'iarf-network' ),
                [ 'status' => 403 ]
            );
        }

        $rows = ( new IARF_Meeting_Read_Store() )->search( $group_id, $term, $limit );
        if ( is_wp_error( $rows ) ) return $rows;
        return array_map( function( $row ) {
            return $this->format_meeting( $row, false );
        }, $rows );
    }

    public function get_meeting( $group_id, $meeting_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_view_meeting( (int) $meeting->group_id, (int) $meeting->id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this meeting.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        return $this->format_meeting( $meeting, true );
    }

    public function get_meeting_for_ics( $group_id, $meeting_id, $validated_token = false ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $validated_token && ! $this->can_view_meeting( (int) $meeting->group_id, (int) $meeting->id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view this meeting.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        return $this->format_meeting( $meeting, true );
    }

    public function create_meeting( $group_id, $params ) {
        global $wpdb;
        $group_id = (int) $group_id;
        $user_id = get_current_user_id();
        $idempotency_key = trim( (string) ( $params['idempotency_key'] ?? '' ) );
        if ( $idempotency_key !== '' ) {
            $idempotency_key = IARF_Request_Idempotency_Store::validate_key( $idempotency_key );
            if ( is_wp_error( $idempotency_key ) ) return $idempotency_key;
            $params['idempotency_key'] = $idempotency_key;
        }

        if ( ! $this->can_manage_group_meetings( $group_id, $user_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can create meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $group = groups_get_group( [ 'group_id' => $group_id ] );
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'group_not_found', __( 'Group not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $title = sanitize_text_field( $params['title'] ?? '' );
        if ( $title === '' ) {
            return new WP_Error( 'missing_title', __( 'Meeting title is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $schedule_mode = sanitize_key( $params['schedule_mode'] ?? 'date' );
        $is_polling = $schedule_mode === 'poll' || ! empty( $params['create_poll'] );
        $start_at = $is_polling ? null : $this->normalize_start_at( $params['start_at'] ?? '' );
        if ( ! $is_polling && ! $start_at ) {
            return new WP_Error( 'missing_start', __( 'Meeting date is required.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( $is_polling && ( empty( $params['poll'] ) || empty( $params['poll']['poll_options'] ) || ! is_array( $params['poll']['poll_options'] ) ) ) {
            return new WP_Error( 'missing_poll_options', __( 'Scheduling poll options are required.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $timezone = sanitize_text_field( $params['timezone'] ?? iarf_default_iana_timezone() );
        if ( ! iarf_is_valid_iana_timezone( $timezone ) ) {
            return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $type_id = isset( $params['type_id'] ) ? (int) $params['type_id'] : 0;
        if ( $type_id > 0 && ! $this->get_type_for_group( $group_id, $type_id ) ) return new WP_Error( 'invalid_meeting_type', __( 'Choose a meeting type of this group.', 'iarf-network' ), [ 'status' => 400 ] );
        $type_defaults = $this->get_type_defaults( $group_id, $type_id );

        $export_to_calendar = array_key_exists( 'export_to_calendar', $params )
            ? ! empty( $params['export_to_calendar'] )
            : ! empty( $type_defaults['default_export_to_calendar'] );

        $share_zoom = array_key_exists( 'share_zoom_with_calendar', $params )
            ? ! empty( $params['share_zoom_with_calendar'] )
            : ! empty( $type_defaults['default_share_zoom'] );

        $calendar_audience = array_key_exists( 'calendar_audience', $params )
            ? iarf_meetings_sanitize_audience( $params['calendar_audience'] )
            : iarf_meetings_sanitize_audience( $type_defaults['default_calendar_audience'] );

        $calendar_category_id = array_key_exists( 'calendar_category_id', $params )
            ? (int) $params['calendar_category_id']
            : (int) $type_defaults['default_calendar_category_id'];

        $duration = isset( $params['duration_minutes'] ) ? max( 1, (int) $params['duration_minutes'] ) : 60;
        if ( $duration > IARF_Meeting_Draft_Contract::MAX_DURATION_MINUTES ) return self::meeting_too_long();
        $description = wp_kses_post( $params['description'] ?? '' );
        $announcement = $this->prepare_announcement_value( $params['announcement'] ?? '' );
        if ( is_wp_error( $announcement ) ) return $announcement;

        $publish_activity = ! array_key_exists( 'publish_activity', $params ) || ! empty( $params['publish_activity'] );
        $send_notifications = ! array_key_exists( 'send_notifications', $params ) || ! empty( $params['send_notifications'] );
        $send_email_notifications = ! array_key_exists( 'send_email_notifications', $params ) || ! empty( $params['send_email_notifications'] );
        if ( array_key_exists( 'disable_email_notifications', $params ) && ! empty( $params['disable_email_notifications'] ) ) {
            $send_email_notifications = false;
        }
        if ( ! $publish_activity ) {
            $send_notifications = false;
        }
        if ( ! $send_notifications ) {
            $send_email_notifications = false;
        }
        $notify_all = $publish_activity && $send_notifications && ! empty( $params['notify_all'] );

        // Optional per-send email subject override. Blank means the normal
        // generated subject; it never changes the meeting title or post text.
        $notification_subject = '';
        if ( array_key_exists( 'notification_subject', $params ) ) {
            $notification_subject = function_exists( 'iarf_normalize_meeting_notification_subject' )
                ? iarf_normalize_meeting_notification_subject( $params['notification_subject'] )
                : '';
            if ( is_wp_error( $notification_subject ) ) return $notification_subject;
        }

        $notification_audience = array_key_exists( 'notification_audience', $params ) ? $params['notification_audience'] : 'group';
        if ( ! in_array( $notification_audience, [ 'group', 'selected' ], true ) ) {
            return new WP_Error( 'meeting_notification_audience_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        if ( 'selected' === $notification_audience ) {
            $selected_ids = ( new IARF_Meeting_Publication_Plan() )->validate_participants( $params['participant_user_ids'] ?? [] );
            if ( is_wp_error( $selected_ids ) ) return $selected_ids;
            if ( ! $selected_ids ) return new WP_Error( 'meeting_participants_required', __( 'Select at least one participant.', 'iarf-network' ), [ 'status' => 400 ] );
            $params['participant_user_ids'] = array_values( $selected_ids );
        }

        // Further dates start from a draft's publication; ignoring them here would look like success.
        if ( ! empty( $params['repeat'] ) ) return new WP_Error( 'meeting_repeat_needs_draft', __( 'Save the meeting as a draft to plan it for several dates.', 'iarf-network' ), [ 'status' => 400 ] );

        // Legacy transport adapter: preparation is pure, orchestration belongs
        // to the same durable creation owner used by draft publication.
        $source = array_intersect_key( $params, IARF_Meeting_Draft_Contract::defaults() );
        $source['title'] = $title;
        $source['description'] = $description;
        $source['announcement'] = $announcement;
        $source['type_id'] = $type_id;
        $source['schedule_mode'] = $is_polling ? 'poll' : 'date';
        $source['start_at'] = $is_polling ? null : gmdate( 'c', strtotime( $start_at . ' UTC' ) );
        $source['timezone'] = $timezone;
        $source['duration_minutes'] = $duration;
        $source['export_to_calendar'] = $export_to_calendar;
        $source['share_zoom_with_calendar'] = $share_zoom;
        $source['calendar_audience'] = $calendar_audience;
        $source['calendar_category_id'] = $calendar_category_id;
        $source['publish_activity'] = $publish_activity;
        $source['send_notifications'] = $send_notifications;
        $source['send_email_notifications'] = $send_email_notifications;
        $source['notification_subject'] = $notification_subject;
        $source['notification_audience'] = $notification_audience;
        $source['notify_all'] = $notify_all;
        if ( ! empty( $params['use_local_storage'] ) || 'local' === ( $params['storage_provider'] ?? '' ) ) {
            $source['storage_provider'] = 'local';
        } elseif ( ! isset( $source['storage_provider'] ) ) {
            $folders = groups_get_groupmeta( $group_id, 'iarf_gdrive_folders', true );
            $has_parent = ! empty( $params['gdrive_parent_id'] ) || groups_get_groupmeta( $group_id, 'iarf_meetings_gdrive_parent_id', true ) || ( is_array( $folders ) && ! empty( $folders[0]['id'] ) ) || groups_get_groupmeta( $group_id, 'iarf_gdrive_folder_id', true );
            $source['storage_provider'] = $has_parent ? 'gdrive' : 'local';
        }
        $plan = ( new IARF_Meeting_Publication_Plan() )->preview( $group_id, $source );
        if ( ! $plan['ready'] ) {
            $first = $plan['errors'][0];
            return new WP_Error( $first['code'], $first['message'], [ 'status' => 400, 'errors' => $plan['errors'] ] );
        }
        $plan['source_payload'] = $source;
        $owner = new IARF_Meeting_Creation_Service();
        $operation = $owner->start( $plan, [ 'group_id' => $group_id, 'actor_id' => $user_id, 'key' => $idempotency_key ] );
        if ( is_wp_error( $operation ) ) return $operation;
        $replayed = 'completed' === $operation['state'];
        $receipt = $owner->run( $operation['operation_id'] );
        if ( is_wp_error( $receipt ) ) return $receipt;
        if ( 'completed' !== $receipt['state'] ) {
            $error = $receipt['errors'][0] ?? [ 'code' => 'meeting_draft_attention', 'message' => __( 'Publication requires attention before it can continue.', 'iarf-network' ) ];
            $context = $error['context'] ?? [];
            return new WP_Error( $error['code'], $error['message'], array_merge( $context, [ 'status' => (int) ( $context['status'] ?? 503 ), 'operation_id' => $receipt['operation_id'], 'group_id' => $group_id, 'meeting_id' => $receipt['meeting_id'], 'retryable' => false, 'reconciliation_required' => 'needs_attention' === $receipt['state'] ] ) );
        }
        $response = $this->get_meeting( $group_id, $receipt['meeting_id'] );
        if ( is_wp_error( $response ) ) return $response;
        $response['idempotency_replay'] = $replayed;
        $response['replayed'] = $replayed;
        foreach ( $receipt['warnings'] as $warning ) {
            if ( 'calendar_warning' === $warning['code'] ) $response['calendar_warning'] = $warning['message'];
        }
        return $response;
    }

    public function update_meeting( $group_id, $meeting_id, $params ) {
        global $wpdb;
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can update meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        if ( array_key_exists( 'notification_audience', $params ) && ! in_array( $params['notification_audience'], [ 'group', 'selected' ], true ) ) return new WP_Error( 'meeting_notification_audience_invalid', __( 'Invalid meeting draft.', 'iarf-network' ), [ 'status' => 400 ] );
        $send_schedule_notification = ! empty( $params['send_schedule_notification'] );

        // Optional per-send email subject override. It is only honored when
        // this update actually sends the schedule notification; otherwise it
        // is ignored rather than persisted on the meeting or its activity.
        $notification_subject = '';
        if ( $send_schedule_notification && array_key_exists( 'notification_subject', $params ) ) {
            $notification_subject = function_exists( 'iarf_normalize_meeting_notification_subject' )
                ? iarf_normalize_meeting_notification_subject( $params['notification_subject'] )
                : '';
            if ( is_wp_error( $notification_subject ) ) return $notification_subject;
        }

        // A deliberate schedule send carries the key made for that click, so a
        // later send for the same start time is delivered again. A send without
        // a key gets a server-generated one, as republish does.
        $schedule_occurrence_key = '';
        if ( $send_schedule_notification ) {
            if ( array_key_exists( 'notification_occurrence_key', $params ) ) {
                $schedule_occurrence_key = function_exists( 'iarf_normalize_meeting_republish_occurrence_key' )
                    ? iarf_normalize_meeting_republish_occurrence_key( $params['notification_occurrence_key'] )
                    : '';
                if ( '' === $schedule_occurrence_key ) {
                    return new WP_Error( 'invalid_notification_occurrence_key', __( 'The notification occurrence key must be 16-128 URL-safe characters.', 'iarf-network' ), [ 'status' => 400 ] );
                }
            } else {
                $schedule_occurrence_key = wp_generate_uuid4();
            }
        }

        $poll_controls_schedule = ( new IARF_Meeting_Command_Store() )->poll_controls_schedule( $meeting );
        if ( is_wp_error( $poll_controls_schedule ) ) return $poll_controls_schedule;
        $poll_owned_fields = array_intersect( [ 'start_at', 'timezone', 'duration_minutes' ], array_keys( (array) $params ) );
        if ( $poll_controls_schedule && ! empty( $poll_owned_fields ) ) {
            return new WP_Error(
                'meeting_poll_controls_schedule',
                __( 'Call a winning scheduling poll option before changing the meeting date, timezone, or duration.', 'iarf-network' ),
                [ 'status' => 409, 'fields' => array_values( $poll_owned_fields ) ]
            );
        }

        $data = [ 'updated_by' => get_current_user_id(), 'updated_at' => current_time( 'mysql', true ) ];
        if ( array_key_exists( 'title', $params ) ) {
            $title = sanitize_text_field( $params['title'] );
            if ( $title === '' ) return new WP_Error( 'missing_title', __( 'Meeting title is required.', 'iarf-network' ), [ 'status' => 400 ] );
            $data['title'] = $title;
        }
        if ( array_key_exists( 'description', $params ) ) $data['description'] = wp_kses_post( $params['description'] );
        if ( array_key_exists( 'announcement', $params ) ) {
            $announcement = $this->prepare_announcement_value( $params['announcement'] );
            if ( is_wp_error( $announcement ) ) return $announcement;
            $data['announcement'] = $announcement;
        }
        if ( array_key_exists( 'type_id', $params ) ) {
            $type_id = (int) $params['type_id'];
            if ( $type_id > 0 && ! $this->get_type_for_group( $group_id, $type_id ) ) return new WP_Error( 'invalid_meeting_type', __( 'Choose a meeting type of this group.', 'iarf-network' ), [ 'status' => 400 ] );
            $data['type_id'] = $type_id;
        }
        if ( array_key_exists( 'start_at', $params ) ) {
            $start_at = $this->normalize_start_at( $params['start_at'] );
            if ( ! $start_at ) return new WP_Error( 'missing_start', __( 'Meeting date is required.', 'iarf-network' ), [ 'status' => 400 ] );
            $data['start_at'] = $start_at;
            $data['status'] = 'scheduled';
        }
        if ( array_key_exists( 'timezone', $params ) ) {
            $timezone = sanitize_text_field( $params['timezone'] );
            if ( ! iarf_is_valid_iana_timezone( $timezone ) ) {
                return new WP_Error( 'invalid_timezone', __( 'Choose a valid IANA timezone.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $data['timezone'] = $timezone;
        }
        if ( array_key_exists( 'duration_minutes', $params ) ) $data['duration_minutes'] = max( 1, (int) $params['duration_minutes'] );
        if ( ( $data['duration_minutes'] ?? 0 ) > IARF_Meeting_Draft_Contract::MAX_DURATION_MINUTES ) return self::meeting_too_long();
        if ( array_key_exists( 'export_to_calendar', $params ) ) $data['export_to_calendar'] = ! empty( $params['export_to_calendar'] ) ? 1 : 0;
        if ( array_key_exists( 'calendar_audience', $params ) ) $data['calendar_audience'] = iarf_meetings_sanitize_audience( $params['calendar_audience'] );
        if ( array_key_exists( 'share_zoom_with_calendar', $params ) ) $data['share_zoom_with_calendar'] = ! empty( $params['share_zoom_with_calendar'] ) ? 1 : 0;
        if ( array_key_exists( 'calendar_category_id', $params ) ) $data['calendar_category_id'] = (int) $params['calendar_category_id'];
        if ( array_key_exists( 'notify_all', $params ) ) $data['notify_all'] = ! empty( $params['notify_all'] ) ? 1 : 0;
        if ( array_key_exists( 'reminders', $params ) ) {
            $reminders = IARF_Meeting_Reminder_Service::normalize( $params['reminders'] );
            if ( is_wp_error( $reminders ) ) return $reminders;
            if ( $reminders['enabled'] && 'selected' === $reminders['audience'] && ! iarf_meetings_get_participant_user_ids( (int) $meeting_id, (int) $group_id ) ) {
                return new WP_Error( 'meeting_participants_required', __( 'Select at least one participant for meeting reminders.', 'iarf-network' ), [ 'status' => 400 ] );
            }
            $data['reminders_json'] = wp_json_encode( $reminders );
        }

        $generated_zoom_for_manual_update = false;
        $zoom_url_changed = array_key_exists( 'zoom_join_url', $params ) && (string) $params['zoom_join_url'] !== (string) $meeting->zoom_join_url;
        $zoom_pass_changed = array_key_exists( 'zoom_passcode', $params ) && (string) $params['zoom_passcode'] !== (string) $meeting->zoom_passcode;

        if ( $zoom_url_changed || $zoom_pass_changed ) {
            $data['zoom_join_url'] = array_key_exists( 'zoom_join_url', $params )
                ? esc_url_raw( $params['zoom_join_url'] ?? '' )
                : $meeting->zoom_join_url;
            $data['zoom_passcode'] = array_key_exists( 'zoom_passcode', $params )
                ? sanitize_text_field( $params['zoom_passcode'] ?? '' )
                : '';
            if ( $zoom_url_changed ) {
                $data['zoom_created'] = 0;
                $data['zoom_meeting_id'] = '';
                $data['zoom_start_url'] = '';
            }
        } elseif ( ! empty( $params['generate_zoom'] ) && empty( $meeting->zoom_meeting_id ) ) {
            $generated_zoom_for_manual_update = true;
        }

        $sync_zoom_metadata = ! $zoom_url_changed
            && ! empty( array_intersect( [ 'title', 'start_at', 'duration_minutes', 'timezone' ], array_keys( $data ) ) );
        if ( $generated_zoom_for_manual_update ) {
            $saved_meeting = ( new IARF_Meeting_Zoom_Command_Service() )->generate_and_save( $meeting, $data );
        } elseif ( $sync_zoom_metadata ) {
            // The command guards the unchanged reference tuple under the Zoom lock.
            unset( $data['zoom_join_url'] );
            $saved_meeting = ( new IARF_Meeting_Zoom_Command_Service() )->update_and_save( $meeting, $data );
        } else {
            $saved_meeting = ( new IARF_Meeting_Command_Store() )->save( $meeting, $data );
        }
        if ( is_wp_error( $saved_meeting ) ) return $saved_meeting;
        if ( $zoom_url_changed && ! empty( $meeting->zoom_created ) ) {
            $this->delete_generated_zoom( $meeting, 'group_meeting_link_replaced' );
        }

        if ( array_key_exists( 'storage_provider', $params ) ) {
            $new_provider = sanitize_key( $params['storage_provider'] );
            if ( $new_provider !== $meeting->storage_provider ) {
                $storage_params = $params;
                $storage_group = (object) [ 'id' => $group_id ];
                $shared_defaults = [];
                if ( 'gdrive' !== $new_provider ) {
                    $storage_params['storage_provider'] = 'local';
                } elseif ( empty( $saved_meeting->gdrive_folder_id ) ) {
                    $storage_group = groups_get_group( [ 'group_id' => $group_id ] );
                    $type_defaults = $this->get_type_defaults( $group_id, (int) ( $params['type_id'] ?? $saved_meeting->type_id ) );
                    $shared_defaults = $type_defaults['default_shared_artifacts'];
                } else {
                    unset( $storage_params['use_local_storage'] );
                }
                $storage = $this->setup_meeting_storage( $storage_group, $meeting_id, $storage_params, $shared_defaults );
                if ( is_wp_error( $storage ) ) return $storage;
            }
        }

        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! empty( $meeting->activity_id ) || ! isset( $meeting->publish_activity ) || ! empty( $meeting->publish_activity ) ) {
            $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
            if ( ! $group || empty( $group->id ) ) {
                return new WP_Error( 'group_not_found', __( 'Group not found.', 'iarf-network' ), [ 'status' => 404 ] );
            }
            $prepared_activity = $this->create_meeting_activity(
                $group, (int) $meeting->id, ! empty( $meeting->notify_all ), false, [], empty( $meeting->activity_id ), 0, null, '',
                [ 'allow_create' => ! isset( $meeting->publish_activity ) || ! empty( $meeting->publish_activity ) ]
            );
            if ( is_wp_error( $prepared_activity ) ) return $prepared_activity;
            $meeting = $prepared_activity['meeting'];
        }

        $calendar_warning = null;
        if ( ! empty( $meeting->calendar_event_id ) && empty( $meeting->export_to_calendar ) ) {
            $unpublish = $this->unpublish_calendar_event_for_row( $meeting );
            if ( is_wp_error( $unpublish ) ) {
                $calendar_warning = $unpublish->get_error_message();
            }
        } elseif ( ! empty( $meeting->export_to_calendar ) || ! empty( $meeting->calendar_event_id ) ) {
            $sync = $this->sync_calendar_event_for_row( $meeting );
            if ( is_wp_error( $sync ) ) {
                $calendar_warning = $sync->get_error_message();
            }
        }

        if ( $send_schedule_notification ) {
            $notification = $this->send_meeting_schedule_notification( $meeting, $notification_subject, false, $schedule_occurrence_key );
            if ( is_wp_error( $notification ) ) return $notification;
        }

        $response = $this->get_meeting( $group_id, $meeting_id );
        if ( is_wp_error( $response ) ) return $response;
        if ( is_array( $response ) ) $response['calendar_warning'] = $calendar_warning;
        do_action( 'iarf_group_meeting_changed', (int) $meeting_id, 'updated' );
        return $response;
    }

    public function delete_meeting( $group_id, $meeting_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can delete meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        return $this->delete_meeting_row( $meeting, false );
    }

    /**
     * A meeting of a group that is being deleted. Its scheduling poll goes with the group's
     * other polls, and its Google Drive folder stays in Google.
     */
    public function delete_meeting_of_deleted_group( $meeting ) {
        return $this->delete_meeting_row( $meeting, true );
    }

    /** The meeting of a publication that was stopped and abandoned; its Google Drive folder stays in Google. */
    public function abandon_publication_meeting( $group_id, $meeting_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        return $this->delete_meeting_row( $meeting, false, true );
    }

    private function delete_meeting_row( $meeting, $group_deleted, $keep_folder = false ) {
        $result = ( new IARF_Meeting_Deletion_Service() )->delete( $meeting, [
            'poll' => function( $deleted ) use ( $group_deleted ) { return $group_deleted || $this->cleanup_deleted_meeting_poll( $deleted ); },
            'folder' => function( $deleted ) use ( $group_deleted, $keep_folder ) { return $group_deleted || $keep_folder || $this->trash_meeting_drive_folder( $deleted ); },
            'calendar' => static function( $deleted ) {
                if ( empty( $deleted->calendar_event_id ) ) return true;
                $cleaned = ( new IARF_Meeting_Calendar_Service() )->unpublish_deleted( $deleted );
                return is_array( $cleaned ) && true === ( $cleaned['success'] ?? false );
            },
            'activity' => static function( $deleted ) {
                if ( empty( $deleted->activity_id ) ) return true;
                return ( new IARF_Meeting_Activity_Service() )->delete_for_deleted_meeting( $deleted );
            },
            'zoom' => function( $deleted ) { return $this->delete_generated_zoom( $deleted ); },
        ] );
        $data = is_wp_error( $result ) ? $result->get_error_data() : null;
        if ( ! is_wp_error( $result ) || ( is_array( $data ) && true === ( $data['primary_deleted'] ?? false ) ) ) {
            do_action( 'iarf_group_meeting_changed', (int) $meeting->id, 'deleted' );
        }
        return $result;
    }

    public function republish_meeting_activity( $group_id, $meeting_id, $params = [] ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can republish meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'group_not_found', __( 'Group not found.', 'iarf-network' ), [ 'status' => 404 ] );
        }

        $send_email_notifications = ! empty( $params['send_email_notifications'] );
        if ( array_key_exists( 'disable_email_notifications', $params ) && ! empty( $params['disable_email_notifications'] ) ) {
            $send_email_notifications = false;
        }

        // Optional per-send email subject override. Blank means the normal
        // generated subject; it never changes the meeting title or post text.
        $notification_subject = '';
        if ( $send_email_notifications && array_key_exists( 'notification_subject', $params ) ) {
            $notification_subject = function_exists( 'iarf_normalize_meeting_notification_subject' )
                ? iarf_normalize_meeting_notification_subject( $params['notification_subject'] )
                : '';
            if ( is_wp_error( $notification_subject ) ) return $notification_subject;
        }

        $republish_occurrence_context = [];
        if ( $send_email_notifications ) {
            if ( array_key_exists( 'notification_occurrence_key', $params ) ) {
                $occurrence_key = function_exists( 'iarf_normalize_meeting_republish_occurrence_key' )
                    ? iarf_normalize_meeting_republish_occurrence_key( $params['notification_occurrence_key'] )
                    : '';
                if ( '' === $occurrence_key ) {
                    return new WP_Error(
                        'invalid_notification_occurrence_key',
                        __( 'The republish notification occurrence key must be 16-128 URL-safe characters.', 'iarf-network' ),
                        [ 'status' => 400 ]
                    );
                }
            } else {
                // Stale cached clients did not send a key. A server-generated
                // key preserves a distinct occurrence, but cannot coalesce a
                // client-side network retry into the original request.
                $occurrence_key = wp_generate_uuid4();
            }

            $republish_occurrence_context = function_exists( 'iarf_meeting_republish_delivery_identity' )
                ? iarf_meeting_republish_delivery_identity( (int) $meeting->id, $occurrence_key, (string) ( $meeting->announcement ?? '' ) )
                : null;
            if ( ! is_array( $republish_occurrence_context ) ) {
                return new WP_Error(
                    'notification_occurrence_unavailable',
                    __( 'The meeting republish notification occurrence could not be prepared.', 'iarf-network' ),
                    [ 'status' => 503 ]
                );
            }
            // The subject travels with this occurrence only. It is excluded
            // from the canonical/ledger identity so retries converge on one
            // delivery while the queued subject is preserved.
            if ( '' !== $notification_subject ) {
                $republish_occurrence_context['notification_subject'] = $notification_subject;
            }
        }

        $prepared_activity = $this->create_meeting_activity(
            $group,
            (int) $meeting->id,
            ! empty( $meeting->notify_all ),
            ! $send_email_notifications,
            [],
            false,
            0,
            null,
            '',
            [
                'reference_data' => [ 'updated_by' => get_current_user_id(), 'updated_at' => current_time( 'mysql', true ) ],
                'after_projection' => function( $prepared, $projected_meeting ) use ( $send_email_notifications, $republish_occurrence_context ) {
                    $activity_id = $prepared['activity_id'];
                    if ( ! $prepared['created'] ) {
                        $activity = new BP_Activity_Activity( $activity_id );
                        $bumped = $this->bump_activity_to_top( $activity, $projected_meeting );
                        if ( is_wp_error( $bumped ) ) return $bumped;
                    }
                    if ( $send_email_notifications ) {
                        bp_activity_delete_meta( $activity_id, '_iarf_suppress_email' );
                    } else {
                        bp_activity_update_meta( $activity_id, '_iarf_suppress_email', 1 );
                    }
                    return $this->dispatch_meeting_activity_notification( $activity_id, $republish_occurrence_context );
                },
            ]
        );
        if ( is_wp_error( $prepared_activity ) ) return $prepared_activity;
        $activity_id = $prepared_activity['activity_id'];
        $created_new_activity = $prepared_activity['created'];

        $response = $this->get_meeting( (int) $meeting->group_id, (int) $meeting->id );
        if ( is_array( $response ) ) {
            $response['activity_id'] = (int) $activity_id;
            $response['activity_republished'] = true;
            $response['activity_created'] = $created_new_activity;
            $response['email_notification_requested'] = $send_email_notifications;
        }
        return $response;
    }

    public function list_types( $group_id ) {
        global $wpdb;
        $group_id = (int) $group_id;
        if ( ! $this->can_view_group_meetings( $group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to view meeting types.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$this->types_table()} WHERE group_id = %d ORDER BY sort_order ASC, name ASC",
            $group_id
        ) );
        return array_map( [ $this, 'format_type' ], (array) $rows );
    }

    public function save_type( $group_id, $params, $type_id = 0 ) {
        global $wpdb;
        $group_id = (int) $group_id;
        $type_id = (int) $type_id;
        if ( ! $this->can_manage_group_meetings( $group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can manage meeting types.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $params = (array) $params;
        if ( $type_id > 0 ) {
            $current = $this->get_type_for_group( $group_id, $type_id );
            if ( ! $current ) return new WP_Error( 'meeting_type_not_found', __( 'Meeting type not found.', 'iarf-network' ), [ 'status' => 404 ] );
            $renames = array_key_exists( 'name', $params ) && ! array_key_exists( 'slug', $params );
            $params = array_merge( $this->format_type( $current ), $params );
            if ( $renames ) unset( $params['slug'] );
        }

        $name = sanitize_text_field( $params['name'] ?? '' );
        if ( $name === '' ) return new WP_Error( 'missing_name', __( 'Type name is required.', 'iarf-network' ), [ 'status' => 400 ] );
        $slug = sanitize_title( $params['slug'] ?? $name );
        if ( $slug === '' ) $slug = sanitize_title( $name );

        $shared = isset( $params['default_shared_artifacts'] ) && is_array( $params['default_shared_artifacts'] )
            ? array_values( array_unique( array_map( 'iarf_meetings_sanitize_artifact_kind', $params['default_shared_artifacts'] ) ) )
            : [];

        $data = [
            'group_id' => $group_id,
            'name' => $name,
            'slug' => $slug,
            'color' => sanitize_hex_color( $params['color'] ?? '' ) ?: '#246FBD',
            'description' => sanitize_textarea_field( $params['description'] ?? '' ),
            'default_export_to_calendar' => ! empty( $params['default_export_to_calendar'] ) ? 1 : 0,
            'default_calendar_audience' => iarf_meetings_sanitize_audience( $params['default_calendar_audience'] ?? 'network_members' ),
            'default_calendar_category_id' => isset( $params['default_calendar_category_id'] ) ? (int) $params['default_calendar_category_id'] : 0,
            'default_share_zoom' => ! empty( $params['default_share_zoom'] ) ? 1 : 0,
            'default_shared_artifacts' => wp_json_encode( $shared ),
            'sort_order' => isset( $params['sort_order'] ) ? (int) $params['sort_order'] : 0,
            'updated_at' => current_time( 'mysql', true ),
        ];

        if ( $type_id > 0 ) {
            $written = $wpdb->update( $this->types_table(), $data, [ 'id' => $type_id, 'group_id' => $group_id ] );
        } else {
            $data['created_by'] = get_current_user_id();
            $data['created_at'] = current_time( 'mysql', true );
            $written = $wpdb->insert( $this->types_table(), $data );
            $type_id = (int) $wpdb->insert_id;
        }
        if ( false === $written ) {
            return str_contains( (string) $wpdb->last_error, 'Duplicate entry' )
                ? new WP_Error( 'meeting_type_name_used', __( 'A meeting type with this name already exists in this group.', 'iarf-network' ), [ 'status' => 409 ] )
                : new WP_Error( 'meeting_type_save_failed', __( 'Could not save the meeting type.', 'iarf-network' ), [ 'status' => 500 ] );
        }

        $saved = $this->get_type_for_group( $group_id, $type_id );
        return $saved ? $this->format_type( $saved ) : new WP_Error( 'meeting_type_not_found', __( 'Meeting type not found.', 'iarf-network' ), [ 'status' => 404 ] );
    }

    private function get_type_for_group( $group_id, $type_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->types_table()} WHERE id = %d AND group_id = %d", (int) $type_id, (int) $group_id ) );
    }

    public function delete_type( $group_id, $type_id ) {
        global $wpdb;
        $group_id = (int) $group_id;
        $type_id = (int) $type_id;
        if ( ! $this->can_manage_group_meetings( $group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can manage meeting types.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $wpdb->update( $this->meetings_table(), [ 'type_id' => 0, 'updated_at' => current_time( 'mysql', true ) ], [ 'group_id' => $group_id, 'type_id' => $type_id ] );
        $wpdb->delete( $this->types_table(), [ 'group_id' => $group_id, 'id' => $type_id ] );
        return [ 'success' => true ];
    }

    public function create_artifact( $group_id, $meeting_id, $params ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can manage artifacts.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $result = ( new IARF_Meeting_Artifact_Command_Service() )->create( $meeting, $this->with_sharing_default( $meeting, $params ) );
        if ( is_wp_error( $result ) ) return $result;
        $response = $this->format_artifact( $result );
        $response['calendar_warning'] = $this->calendar_warning_after_document_change( $meeting );
        return $response;
    }

    /** Whether the calendar shows a new document follows the meeting's type where the request does not say. */
    private function with_sharing_default( $meeting, $params ) {
        if ( ! is_array( $params ) || isset( $params['shared_with_calendar'] ) || ! is_scalar( $params['kind'] ?? '' ) ) return $params;
        $params['shared_with_calendar'] = iarf_meetings_type_shares_artifact( $meeting->group_id, $meeting->type_id ?? 0, $params['kind'] ?? 'other' );
        return $params;
    }

    public function upload_artifact( $group_id, $meeting_id, $files, $params = [] ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can upload artifacts.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $result = ( new IARF_Meeting_Artifact_Command_Service() )->upload( $meeting, $files, $this->with_sharing_default( $meeting, $params ) );
        if ( is_wp_error( $result ) ) return $result;
        $response = $this->format_artifact( $result );
        $response['calendar_warning'] = $this->calendar_warning_after_document_change( $meeting );
        return $response;
    }

    public function update_artifact( $group_id, $meeting_id, $artifact_id, $params ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can update artifacts.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $artifact = $this->get_artifact_row( $meeting, $artifact_id );
        if ( is_wp_error( $artifact ) ) return $artifact;
        $result = ( new IARF_Meeting_Artifact_Command_Service() )->update( $artifact, $params );
        if ( is_wp_error( $result ) ) return $result;
        $response = $this->format_artifact( $result );
        $response['calendar_warning'] = $this->calendar_warning_after_document_change( $meeting );
        return $response;
    }

    public function delete_artifact( $group_id, $meeting_id, $artifact_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can delete artifacts.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $artifact = $this->get_artifact_row( $meeting, $artifact_id );
        if ( is_wp_error( $artifact ) ) return $artifact;
        $result = ( new IARF_Meeting_Artifact_Command_Service() )->delete( $artifact );
        if ( is_wp_error( $result ) ) return $result;
        return [ 'success' => true, 'calendar_warning' => $this->calendar_warning_after_document_change( $meeting ) ];
    }

    public function publish_calendar( $group_id, $meeting_id, $params = [] ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can publish meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $preferences = [
            'export_to_calendar' => 1,
            'calendar_audience' => iarf_meetings_sanitize_audience( $params['calendar_audience'] ?? $meeting->calendar_audience ),
            'share_zoom_with_calendar' => array_key_exists( 'share_zoom_with_calendar', $params ) ? ( ! empty( $params['share_zoom_with_calendar'] ) ? 1 : 0 ) : (int) $meeting->share_zoom_with_calendar,
            'calendar_category_id' => isset( $params['calendar_category_id'] ) ? (int) $params['calendar_category_id'] : (int) $meeting->calendar_category_id,
        ];

        $sync = ( new IARF_Meeting_Calendar_Service() )->publish( $meeting, $preferences );
        if ( is_wp_error( $sync ) ) return $sync;
        return $this->get_meeting( $group_id, $meeting_id );
    }

    public function sync_calendar( $group_id, $meeting_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can sync meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $sync = $this->sync_calendar_event_for_row( $meeting );
        if ( is_wp_error( $sync ) ) return $sync;
        return $this->get_meeting( $group_id, $meeting_id );
    }

    public function unpublish_calendar( $group_id, $meeting_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can unpublish meetings.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $res = $this->unpublish_calendar_event_for_row( $meeting );
        if ( is_wp_error( $res ) ) return $res;
        return $this->get_meeting( $group_id, $meeting_id );
    }

    public function download_local_artifact( $group_id, $meeting_id, $artifact_id ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_view_meeting( (int) $meeting->group_id, (int) $meeting->id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to download this file.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        $artifact = $this->get_artifact_row( $meeting, $artifact_id );
        if ( is_wp_error( $artifact ) ) return $artifact;
        if ( $artifact->provider !== 'local' || empty( $artifact->path ) ) {
            return new WP_Error( 'not_local', __( 'This artifact is not a local file.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $path = realpath( $artifact->path );
        if ( ! $path || ! IARF_Meeting_Artifact_Media_Service::is_safe_local_path( $path ) || ! file_exists( $path ) ) {
            // The local copy is removed once its stored copy reads back the same; the stored copy then serves the download.
            $path = IARF_Meeting_Artifact_Media_Service::stored_original( $artifact );
            if ( is_wp_error( $path ) ) {
                return new WP_Error( 'file_missing', __( 'File not found.', 'iarf-network' ), [ 'status' => 404 ] );
            }
        }

        $name = $artifact->file_name ?: basename( $path );
        $mime = $artifact->mime_type ?: 'application/octet-stream';
        nocache_headers();
        header( 'Content-Type: ' . $mime );
        header( 'Content-Length: ' . filesize( $path ) );
        header( 'Content-Disposition: attachment; filename="' . basename( $name ) . '"' );
        readfile( $path );
        exit;
    }

    public function preview_local_artifact( $group_id, $meeting_id, $artifact_id, $profile ) {
        $meeting = $this->get_meeting_row( $group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_view_meeting( (int) $meeting->group_id, (int) $meeting->id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'You do not have permission to preview this file.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $artifact = $this->get_artifact_row( $meeting, $artifact_id );
        if ( is_wp_error( $artifact ) ) return $artifact;
        if ( ! IARF_Meeting_Artifact_Media_Service::artifact_supports_preview( $artifact ) ) {
            return new WP_Error( 'artifact_not_previewable', __( 'This artifact does not support image previews.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $source = IARF_Meeting_Artifact_Media_Service::get_artifact_source( $artifact );
        if ( is_wp_error( $source ) ) {
            return $source;
        }

        $profile = sanitize_key( (string) $profile );
        $profiles = IARF_Meeting_Artifact_Media_Service::artifact_profiles();
        if ( ! isset( $profiles[ $profile ] ) ) {
            return new WP_Error( 'invalid_preview_profile', __( 'This preview profile is not supported.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $audit = IARF_Meeting_Artifact_Media_Service::artifact_preview_audit_state( $artifact );
        $registry = IARF_Meeting_Artifact_Media_Service::get_artifact_registry( $artifact );
        $derivative_path = $registry['profiles'][ $profile ]['path'] ?? '';
        $has_file = $derivative_path && $audit['registry_fingerprint'] === $audit['fingerprint'] && file_exists( $derivative_path );

        // Opening a preview asks for it once. One that is waited for, or that could not be made, is asked for again by
        // a new upload or by the audit command.
        if ( ( ! $has_file || $audit['status'] !== 'ready' ) && ! in_array( $audit['meta_status'], [ 'queued', 'retrying', 'failed' ], true ) ) {
            self::queue_local_image_artifact( (int) $artifact->id, 'preview_requested' );
        }
        if ( $has_file ) {
            IARF_Meeting_Artifact_Media_Service::serve_artifact_file( $derivative_path, 'image/webp', 'private, max-age=300' );
        }
        IARF_Meeting_Artifact_Media_Service::serve_artifact_file( $source['path'], $source['mime'], 'private, max-age=60' );
    }

    private function get_meeting_row( $group_id, $meeting_id ) {
        return ( new IARF_Meeting_Read_Store() )->find_for_group( $group_id, $meeting_id );
    }

    private function get_artifact_row( $meeting, $artifact_id ) {
        return ( new IARF_Meeting_Artifact_Read_Store() )->find(
            (int) $artifact_id,
            (int) $meeting->id,
            (int) $meeting->group_id
        );
    }

    private function prepare_announcement_value( $announcement ) {
        $max_length = defined( 'IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH' )
            ? IARF_MEETING_ANNOUNCEMENT_MAX_LENGTH
            : 5000;
        if ( ! is_string( $announcement ) ) {
            return new WP_Error( 'invalid_announcement', __( 'Post text must be a string.', 'iarf-network' ), [ 'status' => 400 ] );
        }
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $announcement, 'UTF-8' ) : strlen( $announcement );
        if ( $length > $max_length ) {
            return new WP_Error( 'announcement_too_long', sprintf( __( 'Post text must be %d characters or fewer.', 'iarf-network' ), $max_length ), [ 'status' => 400 ] );
        }

        return function_exists( 'iarf_meetings_sanitize_announcement' )
            ? iarf_meetings_sanitize_announcement( $announcement )
            : trim( wp_kses_post( $announcement ) );
    }

    private static function meeting_too_long(): WP_Error {
        return new WP_Error( 'invalid_duration', __( 'A meeting can last 1440 minutes (a day) at most.', 'iarf-network' ), [ 'status' => 400, 'field' => 'duration_minutes' ] );
    }

    /** The same end the read store and the calendar use: a meeting without a duration lasts an hour. */
    private function meeting_end_timestamp( $row ) {
        $minutes = max( 1, (int) ( $row->duration_minutes ?? 60 ) );
        return strtotime( (string) $row->start_at ) + $minutes * 60;
    }

    /** upcoming before it starts, now while it runs or runs over, past after that; a meeting without a date is upcoming. */
    private function meeting_phase( $row ) {
        if ( empty( $row->start_at ) || time() < strtotime( (string) $row->start_at ) ) return 'upcoming';
        return time() < $this->meeting_end_timestamp( $row ) + IARF_Meeting_Read_Store::OVERRUN_MINUTES * 60 ? 'now' : 'past';
    }

    private function format_meeting( $row, $include_artifacts = true ) {
        if ( ! $row ) return null;
        $data = [
            'id' => (int) $row->id,
            'group_id' => (int) $row->group_id,
            'type_id' => (int) $row->type_id,
            'type_name' => $row->type_name ?? '',
            'type_slug' => $row->type_slug ?? '',
            'type_color' => $row->type_color ?? '',
            'title' => $row->title,
            'description' => $row->description,
            'description_html' => $this->description_html( $row->description ),
            'announcement' => $row->announcement ?? '',
            'status' => $row->status ?? ( empty( $row->start_at ) ? 'polling' : 'scheduled' ),
            'start_at' => ! empty( $row->start_at ) ? gmdate( 'c', strtotime( $row->start_at ) ) : null,
            'timezone' => $row->timezone,
            'duration_minutes' => (int) $row->duration_minutes,
            'ends_at' => ! empty( $row->start_at ) ? gmdate( 'c', $this->meeting_end_timestamp( $row ) ) : null,
            'phase' => $this->meeting_phase( $row ),
            'scheduling_poll_id' => (int) ( $row->scheduling_poll_id ?? 0 ),
            'scheduled_poll_option' => $row->scheduled_poll_option ?? '',
            'zoom_meeting_id' => $row->zoom_meeting_id,
            'zoom_join_url' => $row->zoom_join_url,
            'zoom_passcode' => $row->zoom_passcode,
            'zoom_created' => (bool) $row->zoom_created,
            'storage_provider' => $row->storage_provider,
            'gdrive_parent_id' => $row->gdrive_parent_id,
            'gdrive_folder_id' => $row->gdrive_folder_id,
            'gdrive_folder_name' => $row->gdrive_folder_name,
            'gdrive_folder_url' => function_exists( 'iarf_meetings_gdrive_folder_url' ) ? iarf_meetings_gdrive_folder_url( $row->gdrive_folder_id ) : '',
            'activity_id' => (int) $row->activity_id,
            'calendar_event_id' => (int) $row->calendar_event_id,
            'calendar_category_id' => (int) $row->calendar_category_id,
            'export_to_calendar' => (bool) $row->export_to_calendar,
            'calendar_audience' => $row->calendar_audience,
            'share_zoom_with_calendar' => (bool) $row->share_zoom_with_calendar,
            'notify_all' => (bool) $row->notify_all,
            'notification_audience' => property_exists( $row, 'notification_audience' ) ? $row->notification_audience : 'group',
            'reminders' => IARF_Meeting_Reminder_Service::decode( $row->reminders_json ?? null ),
            'publish_activity' => ! isset( $row->publish_activity ) || (bool) $row->publish_activity,
            'created_by' => (int) $row->created_by,
            'created_at' => gmdate( 'c', strtotime( $row->created_at ) ),
            'updated_at' => gmdate( 'c', strtotime( $row->updated_at ) ),
            'can_manage' => $this->can_manage_group_meetings( (int) $row->group_id ),
        ];

        if ( $include_artifacts ) {
            $artifacts = ( new IARF_Meeting_Artifact_Read_Store() )->rows( (int) $row->id, (int) $row->group_id );
            if ( is_wp_error( $artifacts ) ) return $artifacts;
            $data['artifacts'] = array_map( [ $this, 'format_artifact' ], $artifacts );
        }

        return $data;
    }

    /** Stored descriptions are plain text; their paragraphs are made here, once, where the text leaves the server. */
    private function description_html( $description ) {
        $text = (string) ( $description ?? '' );
        return '' === trim( $text ) ? '' : wpautop( wp_kses_post( $text ) );
    }

    public function get_artifact_payload( $artifact ) {
        return $this->format_artifact( $artifact );
    }

    private function format_artifact( $artifact ) {
        if ( ! $artifact ) return null;
        $data = [
            'id' => (int) $artifact->id,
            'meeting_id' => (int) $artifact->meeting_id,
            'group_id' => (int) $artifact->group_id,
            'kind' => $artifact->kind,
            'title' => $artifact->title,
            'provider' => $artifact->provider,
            'origin' => $artifact->origin,
            'file_id' => $artifact->file_id,
            'file_name' => $artifact->file_name,
            'mime_type' => $artifact->mime_type,
            'url' => $artifact->url ?: ( ( $artifact->provider === 'gdrive' && ! empty( $artifact->file_id ) ) ? 'https://drive.google.com/open?id=' . rawurlencode( $artifact->file_id ) : '' ),
            'size' => (int) $artifact->size,
            'shared_with_calendar' => (bool) $artifact->shared_with_calendar,
            'sort_order' => (int) $artifact->sort_order,
            'created_by' => (int) $artifact->created_by,
            'created_at' => gmdate( 'c', strtotime( $artifact->created_at ) ),
        ];

        if ( $artifact->provider === 'local' ) {
            $object = IARF_Meeting_Artifact_Media_Service::artifact_object( $artifact );
            $data['download_url'] = is_array( $object ) ? IARF_Media_Delivery_Service::url_for( $object, 'original' ) : '';
            if ( '' === $data['download_url'] ) $data['download_url'] = add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( sprintf(
                'iarf/v1/groups/%d/meetings/%d/artifacts/%d/download',
                (int) $artifact->group_id,
                (int) $artifact->meeting_id,
                (int) $artifact->id
            ) ) );
        }

        if ( IARF_Meeting_Artifact_Media_Service::artifact_supports_preview( $artifact ) ) {
            $preview = IARF_Meeting_Artifact_Media_Service::get_artifact_preview_payload( $artifact );
            $data['is_image'] = true;
            $data['preview_status'] = $preview['status'];
            $data['preview_profiles'] = array_keys( $preview['profiles'] );
            $data['preview_thumbnail_url'] = IARF_Meeting_Artifact_Media_Service::artifact_preview_url( $artifact, 'thumbnail' );
            $data['preview_url'] = IARF_Meeting_Artifact_Media_Service::artifact_preview_url( $artifact, 'large' );
        }
        return $data;
    }

    private function format_type( $type ) {
        if ( ! $type ) return null;
        $shared = json_decode( $type->default_shared_artifacts ?: '[]', true );
        if ( ! is_array( $shared ) ) $shared = [];
        return [
            'id' => (int) $type->id,
            'group_id' => (int) $type->group_id,
            'name' => $type->name,
            'slug' => $type->slug,
            'color' => $type->color,
            'description' => $type->description,
            'default_export_to_calendar' => (bool) $type->default_export_to_calendar,
            'default_calendar_audience' => $type->default_calendar_audience,
            'default_calendar_category_id' => isset( $type->default_calendar_category_id ) ? (int) $type->default_calendar_category_id : 0,
            'default_share_zoom' => (bool) $type->default_share_zoom,
            'default_shared_artifacts' => $shared,
            'sort_order' => (int) $type->sort_order,
        ];
    }

    private function normalize_start_at( $value ) {
        if ( empty( $value ) ) return null;
        $ts = strtotime( (string) $value );
        if ( ! $ts ) return null;
        return gmdate( 'Y-m-d H:i:s', $ts );
    }

    private function get_type_defaults( $group_id, $type_id ) {
        global $wpdb;
        $defaults = [
            'default_export_to_calendar' => 0,
            'default_calendar_audience' => 'network_members',
            'default_calendar_category_id' => 0,
            'default_share_zoom' => 1,
            'default_shared_artifacts' => [],
        ];
        if ( $type_id <= 0 ) return $defaults;
        $type = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$this->types_table()} WHERE id = %d AND group_id = %d",
            $type_id,
            $group_id
        ) );
        if ( ! $type ) return $defaults;
        $shared = json_decode( $type->default_shared_artifacts ?: '[]', true );
        if ( ! is_array( $shared ) ) $shared = [];
        return [
            'default_export_to_calendar' => (int) $type->default_export_to_calendar,
            'default_calendar_audience' => $type->default_calendar_audience,
            'default_calendar_category_id' => isset( $type->default_calendar_category_id ) ? (int) $type->default_calendar_category_id : 0,
            'default_share_zoom' => (int) $type->default_share_zoom,
            'default_shared_artifacts' => $shared,
        ];
    }

    private function setup_meeting_storage( $group, $meeting_id, $params, $shared_defaults ) {
        return ( new IARF_Meeting_Storage_Service() )->setup(
            $group,
            $meeting_id,
            $params,
            $shared_defaults,
            function( $agenda_meeting_id, $agenda_group_id, $folder_id, $shared ) {
                return $this->create_agenda_artifact( $agenda_meeting_id, $agenda_group_id, $folder_id, $shared );
            }
        );
    }

    private function cleanup_deleted_meeting_poll( $meeting ) {
        $poll_id = (int) ( $meeting->scheduling_poll_id ?? 0 );
        if ( $poll_id <= 0 ) return true;
        if ( ! class_exists( 'IARF_Polls_Service' ) ) require_once __DIR__ . '/class-polls-service.php';
        $deleted = ( new IARF_Polls_Service() )->delete_scheduler_poll( $poll_id, true );
        if ( is_wp_error( $deleted ) && 'poll_not_found' !== $deleted->get_error_code() ) return false;
        if ( ! is_wp_error( $deleted ) && ( ! is_array( $deleted ) || true !== ( $deleted['success'] ?? false ) ) ) return false;

        // The legacy poll owner has unchecked DELETE calls. Its returned success
        // alone cannot authorize cleanup of the meeting's remaining resources.
        global $wpdb;
        $wpdb->last_error = '';
        $poll = $wpdb->get_var( $wpdb->prepare( "SELECT poll_id FROM {$wpdb->prefix}iarf_polls WHERE poll_id = %d LIMIT 1", $poll_id ) );
        if ( null !== $poll || ! empty( $wpdb->last_error ) ) return false;
        $wpdb->last_error = '';
        $response = $wpdb->get_var( $wpdb->prepare( "SELECT response_id FROM {$wpdb->prefix}iarf_poll_responses WHERE poll_id = %d LIMIT 1", $poll_id ) );
        return null === $response && empty( $wpdb->last_error );
    }

    private function trash_meeting_drive_folder( $meeting ) {
        $folder_id = $meeting->gdrive_folder_id ?? '';
        if ( $folder_id === '' ) return true;
        if ( ! is_string( $folder_id ) || ! preg_match( '/^[A-Za-z0-9_-]{1,255}$/D', $folder_id ) ) return false;

        $gdrive = new IARF_GDrive_Service();
        $result = $gdrive->delete_file( $folder_id );
        // delete_file() returns the trashed Drive file, or true when the folder was already gone.
        return true === $result || ( is_object( $result ) && ! is_wp_error( $result ) );
    }

    /**
     * Delete the Zoom meeting the Network created for a deleted meeting. A Zoom link the organiser
     * pasted in (zoom_created 0) is theirs and stays. When Zoom cannot be reached, the durable
     * cleanup queue shared with private meetings retries the deletion.
     */
    private function delete_generated_zoom( $meeting, $reason = 'group_meeting_deleted' ) {
        if ( empty( $meeting->zoom_created ) ) return true;
        $zoom_id = is_scalar( $meeting->zoom_meeting_id ?? null ) ? trim( (string) $meeting->zoom_meeting_id ) : '';
        if ( '' === $zoom_id ) return true;
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $zoom_id ) ) return false;

        $deleted = class_exists( 'IARF_LMS_Zoom_Service' )
            ? ( new IARF_LMS_Zoom_Service() )->delete_meeting( $zoom_id )
            : new WP_Error( 'zoom_cleanup_unavailable', __( 'Zoom cleanup is unavailable.', 'iarf-network' ) );
        if ( ! is_wp_error( $deleted ) ) return true;

        $queued = class_exists( 'IARF_Personal_Meeting_Zoom_Cleanup_Service' )
            ? IARF_Personal_Meeting_Zoom_Cleanup_Service::enqueue( $zoom_id, $reason )
            : false;
        return is_int( $queued ) && $queued > 0;
    }

    private function create_agenda_artifact( $meeting_id, $group_id, $folder_id, $shared = false ) {
        return ( new IARF_Meeting_Artifact_Command_Service() )->create_agenda( $meeting_id, $group_id, $folder_id, $shared );
    }

    public function mark_scheduled_from_poll( $meeting_id, $start_at, $option_value = '', $options = [] ) {
        $meeting_id = (int) $meeting_id;
        $defer_side_effects = ! empty( $options['defer_side_effects'] );
        $meeting = ( new IARF_Meeting_Read_Store() )->find( $meeting_id, $defer_side_effects );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can call a meeting date.', 'iarf-network' ), [ 'status' => 403 ] );
        }
        if (
            ! empty( $options['scheduling_poll_id'] )
            && (int) $meeting->scheduling_poll_id !== (int) $options['scheduling_poll_id']
        ) {
            return new WP_Error( 'meeting_poll_mismatch', __( 'This scheduling poll is not linked to the meeting.', 'iarf-network' ), [ 'status' => 409 ] );
        }

        $normalized = $this->normalize_start_at( $start_at );
        if ( ! $normalized ) return new WP_Error( 'invalid_start', __( 'Selected poll option is missing a valid date.', 'iarf-network' ), [ 'status' => 400 ] );

        $update = [
            'status' => 'scheduled',
            'start_at' => $normalized,
            'scheduled_poll_option' => sanitize_text_field( $option_value ),
            'updated_by' => get_current_user_id(),
            'updated_at' => current_time( 'mysql', true ),
        ];
        if ( array_key_exists( 'announcement', $options ) ) {
            $announcement = $this->prepare_announcement_value( $options['announcement'] );
            if ( is_wp_error( $announcement ) ) return $announcement;
            $update['announcement'] = $announcement;
        }

        $meeting_updated = ( new IARF_Meeting_Command_Store() )->save( $meeting, $update );
        if ( is_wp_error( $meeting_updated ) ) return $meeting_updated;

        if ( $defer_side_effects ) {
            return [
                'meeting_id' => $meeting_id,
                'group_id' => (int) $meeting->group_id,
                'start_at' => $normalized,
            ];
        }

        return $this->complete_scheduled_from_poll( $meeting_id, $options );
    }

    public function complete_scheduled_from_poll( $meeting_id, $options = [] ) {
        $meeting_id = (int) $meeting_id;
        $meeting = ( new IARF_Meeting_Read_Store() )->find( $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;
        if ( ! $this->can_manage_group_meetings( (int) $meeting->group_id ) ) {
            return new WP_Error( 'rest_forbidden', __( 'Only group admins and moderators can finish scheduling a meeting.', 'iarf-network' ), [ 'status' => 403 ] );
        }

        $warnings = [];
        if (
            ! empty( $options['generate_zoom'] )
            && empty( $meeting->zoom_meeting_id )
            && empty( $meeting->zoom_join_url )
        ) {
            $saved = ( new IARF_Meeting_Zoom_Command_Service() )->generate_and_save( $meeting );
            if ( is_wp_error( $saved ) ) {
                $error_data = $saved->get_error_data();
                if ( ! is_array( $error_data ) || empty( $error_data['zoom_optional_warning'] ) ) return $saved;
                $warnings[] = [
                    'code' => $saved->get_error_code(),
                    'message' => $saved->get_error_message(),
                ];
            }
        }

        $meeting = $this->get_meeting_row( (int) $meeting->group_id, $meeting_id );
        if ( is_wp_error( $meeting ) ) return $meeting;

        if ( ! empty( $meeting->activity_id ) ) {
            $activity = $this->ensure_scheduled_poll_activity( $meeting );
            if ( is_wp_error( $activity ) ) return $activity;
        }
        if ( ! empty( $meeting->calendar_event_id ) || ! empty( $meeting->export_to_calendar ) ) {
            $calendar_result = $this->sync_calendar_event_for_row( $meeting );
            if ( is_wp_error( $calendar_result ) ) {
                $warnings[] = [
                    'code' => $calendar_result->get_error_code(),
                    'message' => $calendar_result->get_error_message(),
                ];
            }
        }
        if ( ! empty( $options['send_schedule_notification'] ) && ( ! isset( $meeting->publish_activity ) || ! empty( $meeting->publish_activity ) ) ) {
            $notification = $this->send_meeting_schedule_notification( $meeting, (string) ( $options['notification_subject'] ?? '' ) );
            if ( is_wp_error( $notification ) ) return $notification;
        }

        $response = $this->get_meeting( (int) $meeting->group_id, $meeting_id );
        if ( is_wp_error( $response ) ) return $response;
        if ( is_array( $response ) && ! empty( $warnings ) ) {
            $response['warnings'] = $warnings;
        }
        do_action( 'iarf_group_meeting_changed', $meeting_id, 'scheduled' );
        return $response;
    }

    /** Worker facade; the outbox retains lease, retry and outcome authority. */
    public function process_scheduled_poll_completion_effect( $meeting_id, $effect, array $intent, $lease_guard = null ) {
        return ( new IARF_Meeting_Completion_Service() )->process(
            $meeting_id,
            $effect,
            $intent,
            $lease_guard,
            [
                'zoom' => function( $meeting ) use ( $intent, $lease_guard ) {
                    return ( new IARF_Meeting_Zoom_Service() )->reconcile(
                        $meeting,
                        (string) ( $intent['effect_identity'] ?? '' ),
                        $lease_guard
                    );
                },
                'activity' => function( $meeting ) {
                    $activity = $this->ensure_scheduled_poll_activity( $meeting, false );
                    if ( is_wp_error( $activity ) ) return $activity;
                    // Personal reminders remain part of the durable activity effect.
                    /**
                     * Fires when a group meeting is scheduled, updated or deleted.
                     * The second argument says which change it was: 'scheduled', 'updated' or 'deleted'.
                     */
                    do_action( 'iarf_group_meeting_changed', (int) $meeting->id, 'scheduled' );
                    return $activity;
                },
                'calendar' => function( $meeting ) use ( $intent ) {
                    $actor_user_id = (int) ( $intent['actor_user_id'] ?? 0 );
                    if (
                        $actor_user_id <= 0
                        || ! self::can_manage_calendar_source( (int) $meeting->id, (int) $meeting->group_id, $actor_user_id )
                    ) {
                        return new WP_Error( 'completion_actor_forbidden', __( 'The saved meeting manager can no longer publish this calendar event.', 'iarf-network' ), [ 'status' => 403, 'retryable' => false ] );
                    }
                    if ( ! function_exists( 'wp_set_current_user' ) ) {
                        return new WP_Error( 'completion_actor_unavailable', __( 'The calendar worker cannot establish its saved manager context.', 'iarf-network' ), [ 'status' => 503, 'retryable' => true ] );
                    }
                    $previous_user_id = get_current_user_id();
                    wp_set_current_user( $actor_user_id );
                    try {
                        $locked_meeting = $this->resolve_completion_calendar_reference( $meeting );
                        if ( is_wp_error( $locked_meeting ) ) return $locked_meeting;
                        // The Calendar domain revalidates the canonical source actor.
                        return $this->sync_calendar_event_for_row( $locked_meeting );
                    } finally {
                        wp_set_current_user( $previous_user_id );
                    }
                },
                'notification' => function( $meeting ) use ( $intent ) {
                    return $this->send_meeting_schedule_notification( $meeting, (string) ( $intent['notification_subject'] ?? '' ), true );
                },
            ]
        );
    }

    /** Prepare a verified source link before projecting or dispatching its activity. */
    private function create_meeting_activity( $group, $meeting_id, $notify_all = false, $suppress_email = false, $occurrence_context = [], $dispatch_notification = true, $actor_user_id = 0, $meeting_snapshot = null, $notification_subject = '', array $preparation = [] ) {
        return ( new IARF_Meeting_Activity_Publication_Service() )->create( $group, $meeting_id, $notify_all, $suppress_email, $occurrence_context, $dispatch_notification, $actor_user_id, $meeting_snapshot, $notification_subject, $preparation );
    }

    /** Resolve/reuse the one activity card that represents this meeting. */
    private function ensure_scheduled_poll_activity( $meeting, $for_notification = false ) {
        if ( isset( $meeting->publish_activity ) && empty( $meeting->publish_activity ) ) {
            return [ 'activity_id' => 0, 'suppressed' => true ];
        }
        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'meeting_group_missing', __( 'The linked meeting group is unavailable.', 'iarf-network' ), [ 'status' => 404, 'retryable' => false ] );
        }
        return $this->create_meeting_activity(
            $group,
            (int) $meeting->id,
            ! empty( $meeting->notify_all ),
            ! $for_notification,
            [],
            false,
            (int) ( $meeting->completion_actor_user_id ?? 0 ),
            $meeting,
            '',
            [ 'retryable' => true ]
        );
    }

    /** Find a source-owned calendar record before issuing any create request. */
    private function resolve_completion_calendar_reference( $meeting ) {
        return ( new IARF_Meeting_Calendar_Service() )->resolve_reference( $meeting );
    }

    private function dispatch_meeting_activity_notification( $activity_id, $occurrence_context = [] ) {
        return ( new IARF_Meeting_Activity_Publication_Service() )->dispatch( $activity_id, $occurrence_context );
    }

    private function bump_activity_to_top( $activity, $meeting ) {
        if ( empty( $activity ) || empty( $activity->id ) ) {
            return new WP_Error( 'meeting_activity_missing', __( 'The linked meeting activity is missing.', 'iarf-network' ), [ 'status' => 503 ] );
        }

        $original_date = bp_activity_get_meta( (int) $activity->id, 'iarf_created_at', true );
        if ( ! $original_date && ! empty( $activity->date_recorded ) ) {
            bp_activity_update_meta( (int) $activity->id, 'iarf_created_at', $activity->date_recorded );
        }

        $now_mysql = current_time( 'mysql', true );
        $saved = ( new IARF_Meeting_Activity_Service() )->set_recorded_time(
            (int) $meeting->group_id, (int) $meeting->id, (int) $activity->id, $now_mysql
        );
        if ( is_wp_error( $saved ) ) return $saved;

        bp_activity_update_meta( (int) $activity->id, 'last_activity', $now_mysql );

        wp_cache_delete( (int) $activity->id, 'bp_activity' );
        wp_cache_delete( 'bp_activity_sitewide', 'bp_activity' );
        wp_cache_delete( 'bp_activity_user_' . (int) $activity->user_id, 'bp_activity' );
        if ( ! empty( $activity->item_id ) ) {
            wp_cache_delete( 'bp_activity_group_' . (int) $activity->item_id, 'bp_activity' );
        }

        if ( function_exists( 'bp_activity_reset_cache_incrementor' ) ) {
            bp_activity_reset_cache_incrementor();
        } elseif ( function_exists( 'bp_core_reset_incrementor' ) ) {
            bp_core_reset_incrementor( 'bp_activity' );
        }

        do_action( 'rest_cache_flush' );
        return true;
    }

    private function send_meeting_schedule_notification( $meeting, $notification_subject = '', $project_existing = false, $occurrence_key = '' ) {
        if ( isset( $meeting->publish_activity ) && empty( $meeting->publish_activity ) ) {
            return new WP_Error( 'meeting_activity_suppressed', __( 'This meeting is configured without a group-feed post, so activity-based notifications are unavailable.', 'iarf-network' ), [ 'status' => 409, 'retryable' => false ] );
        }
        if ( empty( $meeting ) || empty( $meeting->start_at ) ) {
            return new WP_Error( 'meeting_not_scheduled', __( 'Choose a meeting date before sending its update.', 'iarf-network' ), [ 'status' => 409, 'retryable' => false ] );
        }

        $notification_subject = is_string( $notification_subject ) ? $notification_subject : '';
        if ( '' !== $notification_subject && function_exists( 'iarf_normalize_meeting_notification_subject' ) ) {
            $normalized = iarf_normalize_meeting_notification_subject( $notification_subject );
            if ( is_wp_error( $normalized ) ) return $normalized;
            $notification_subject = $normalized;
        }

        if (
            ! function_exists( 'iarf_meeting_schedule_delivery_identity' )
            || ! function_exists( 'iarf_activity_notification_occurrence_context_version' )
            || iarf_activity_notification_occurrence_context_version() < 3
            || ! function_exists( 'iarf_schedule_activity_notification_action' )
        ) {
            return new WP_Error( 'notification_unavailable', __( 'The meeting notification worker is unavailable.', 'iarf-network' ), [ 'status' => 503, 'retryable' => false ] );
        }

        $occurrence_context = iarf_meeting_schedule_delivery_identity(
            (int) $meeting->id,
            (string) $meeting->start_at,
            (string) ( $meeting->announcement ?? '' ),
            (string) $occurrence_key
        );
        if ( ! is_array( $occurrence_context ) ) {
            return new WP_Error( 'notification_identity_invalid', __( 'The meeting notification identity could not be prepared.', 'iarf-network' ), [ 'status' => 500, 'retryable' => false ] );
        }
        // The subject travels with this occurrence only. It is excluded from
        // the canonical/ledger identity so retries converge on one delivery.
        if ( '' !== $notification_subject ) {
            $occurrence_context['notification_subject'] = $notification_subject;
        }

        $group = groups_get_group( [ 'group_id' => (int) $meeting->group_id ] );
        if ( ! $group || empty( $group->id ) ) {
            return new WP_Error( 'group_not_found', __( 'Group not found.', 'iarf-network' ), [ 'status' => 404, 'retryable' => false ] );
        }
        $prepared_activity = $this->create_meeting_activity(
            $group,
            (int) $meeting->id,
            ! empty( $meeting->notify_all ),
            false,
            [],
            false,
            (int) ( $meeting->completion_actor_user_id ?? 0 ),
            $meeting,
            '',
            [
                'retryable' => true,
                'project_existing' => $project_existing,
                'after_projection' => function( $prepared ) use ( $occurrence_context ) {
                    bp_activity_delete_meta( $prepared['activity_id'], '_iarf_suppress_email' );
                    return $this->dispatch_meeting_activity_notification( $prepared['activity_id'], $occurrence_context );
                },
            ]
        );
        if ( is_wp_error( $prepared_activity ) ) return $prepared_activity;
        return [ 'status' => 'accepted' ];
    }

    /** The calendar sentence after a document change, or null when the calendar is not exported or is up to date. */
    private function calendar_warning_after_document_change( $meeting ) {
        if ( empty( $meeting->calendar_event_id ) ) return null;
        $sync = $this->sync_calendar_event_for_row( $meeting );
        return is_wp_error( $sync ) ? $sync->get_error_message() : null;
    }

    private function sync_calendar_event_for_row( $meeting ) {
        return ( new IARF_Meeting_Calendar_Service() )->sync( $meeting );
    }

    private function unpublish_calendar_event_for_row( $meeting ) {
        return ( new IARF_Meeting_Calendar_Service() )->unpublish( $meeting );
    }

    public function generate_ics_file( $meeting ) {
        if ( empty( $meeting['start_at'] ) ) {
            return new WP_Error( 'no_start_time', __( 'This meeting does not have a scheduled date and time.', 'iarf-network' ), [ 'status' => 400 ] );
        }

        $start_ts = strtotime( $meeting['start_at'] );
        $duration = isset( $meeting['duration_minutes'] ) ? (int) $meeting['duration_minutes'] : 60;
        $end_ts = $start_ts + ( $duration * 60 );

        $dtstart = gmdate( 'Ymd\THis\Z', $start_ts );
        $dtend = gmdate( 'Ymd\THis\Z', $end_ts );
        $dtstamp = gmdate( 'Ymd\THis\Z' );

        $desc_text = ! empty( $meeting['description'] ) ? wp_strip_all_tags( html_entity_decode( $meeting['description'] ) ) : '';
        if ( ! empty( $meeting['zoom_join_url'] ) ) {
            $desc_text .= "\n\n" . sprintf(
                /* translators: %s: the Zoom join link of the meeting. */
                __( 'Zoom Link: %s', 'iarf-network' ),
                $meeting['zoom_join_url']
            );
            if ( ! empty( $meeting['zoom_passcode'] ) ) {
                $desc_text .= "\n" . sprintf(
                    /* translators: %s: the passcode of the meeting's Zoom room. */
                    __( 'Passcode: %s', 'iarf-network' ),
                    $meeting['zoom_passcode']
                );
            }
        }

        $uid = $this->meeting_ics_uid_prefix() . '-' . (int) $meeting['id'] . '@' . $this->calendar_ics_uid_domain();
        $product_name = $this->calendar_identity_name();

        return IARF_ICS_Writer::calendar(
            [
                'PRODID:-//' . $product_name . '//Meetings//EN',
                'CALSCALE:GREGORIAN',
                'METHOD:PUBLISH',
            ],
            [
                [
                    'uid'         => $uid,
                    'stamp'       => $dtstamp,
                    'start'       => $dtstart,
                    'end'         => $dtend,
                    'summary'     => (string) ( $meeting['title'] ?? __( 'Meeting', 'iarf-network' ) ),
                    'description' => $desc_text,
                    'location'    => (string) ( $meeting['zoom_join_url'] ?? '' ),
                    'status'      => 'cancelled' === strtolower( (string) ( $meeting['status'] ?? '' ) ) ? 'CANCELLED' : 'CONFIRMED',
                ],
            ]
        );
    }

    private function calendar_identity_name() {
        $name = class_exists( 'IARF_Email_Brand' )
            ? IARF_Email_Brand::organisation_name()
            : ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '' );
        $name = trim( wp_strip_all_tags( (string) $name ) );
        $name = preg_replace( '/[\r\n]+|\/{2,}/', ' ', $name );
        return '' !== $name ? $name : 'Network';
    }

    private function calendar_ics_uid_domain() {
        $domain = defined( 'IARF_CALENDAR_ICS_UID_DOMAIN' )
            ? (string) constant( 'IARF_CALENDAR_ICS_UID_DOMAIN' )
            : (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
        $domain = strtolower( rtrim( trim( $domain ), '.' ) );
        return preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain )
            ? $domain
            : 'invalid.invalid';
    }

    private function meeting_ics_uid_prefix() {
        $prefix = defined( 'IARF_MEETING_ICS_UID_PREFIX' )
            ? strtolower( trim( (string) constant( 'IARF_MEETING_ICS_UID_PREFIX' ) ) )
            : 'meeting';
        return preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $prefix )
            ? $prefix
            : 'meeting';
    }

    public function generate_gcal_export_link( $meeting ) {
        if ( empty( $meeting['start_at'] ) ) return '';
        $start_ts = strtotime( $meeting['start_at'] );
        $duration = isset( $meeting['duration_minutes'] ) ? (int) $meeting['duration_minutes'] : 60;
        $end_ts = $start_ts + ( $duration * 60 );

        $dates = gmdate( 'Ymd\THis\Z', $start_ts ) . '/' . gmdate( 'Ymd\THis\Z', $end_ts );
        $title = urlencode( $meeting['title'] ?? __( 'Meeting', 'iarf-network' ) );

        $desc_text = ! empty( $meeting['description'] ) ? wp_strip_all_tags( html_entity_decode( $meeting['description'] ) ) : '';
        if ( ! empty( $meeting['zoom_join_url'] ) ) {
            $desc_text .= "\n\n" . sprintf(
                /* translators: %s: the Zoom join link of the meeting. */
                __( 'Zoom Link: %s', 'iarf-network' ),
                $meeting['zoom_join_url']
            );
            if ( ! empty( $meeting['zoom_passcode'] ) ) {
                $desc_text .= "\n" . sprintf(
                    /* translators: %s: the passcode of the meeting's Zoom room. */
                    __( 'Passcode: %s', 'iarf-network' ),
                    $meeting['zoom_passcode']
                );
            }
        }
        $details = urlencode( $desc_text );
        $location = urlencode( $meeting['zoom_join_url'] ?? '' );

        return "https://calendar.google.com/calendar/render?action=TEMPLATE&text={$title}&dates={$dates}&details={$details}&location={$location}";
    }

}
