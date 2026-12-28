<?php
/**
 * Actor-scoped timed reminders for the unified personal calendar.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class IARF_Personal_Calendar_Reminder_Service {
    /**
     * Item IDs that can carry a reminder: events, meetings, courses and the member's own
     * events and meetings. The reminders route validates against this too.
     */
    const ITEM_ID_PATTERN = '^(?:event|meeting|course|personal-meeting|personal):\d+$';

    const DB_VERSION = '1.1.0';
    const ACTION_HOOK = 'iarf_personal_calendar_deliver_reminder';
    const ACTION_GROUP = 'iarf-personal-calendar';
    const MAX_ACTIVE_REMINDERS = 500;
    const MAX_DELIVERY_ATTEMPTS = 5;

    public static function register_hooks() {
        add_action( 'init', array( __CLASS__, 'install_schema' ), 6 );
        add_action( self::ACTION_HOOK, array( __CLASS__, 'deliver_scheduled_reminder' ), 10, 3 );
        add_action( 'iarf_calendar_event_changed', array( __CLASS__, 'event_changed' ), 10, 2 );
        add_action( 'iarf_personal_calendar_event_changed', array( __CLASS__, 'personal_event_changed' ), 10, 2 );
        add_action( 'iarf_group_meeting_changed', array( __CLASS__, 'meeting_changed' ), 10, 2 );
        add_action( 'iarf_personal_meeting_changed', array( __CLASS__, 'personal_meeting_changed' ), 10, 2 );
        add_action( 'iarf_lms_course_created', array( __CLASS__, 'course_changed' ), 10, 1 );
        add_action( 'iarf_lms_course_updated', array( __CLASS__, 'course_changed' ), 10, 1 );
        add_action( 'iarf_lms_course_deleted', array( __CLASS__, 'course_changed' ), 10, 1 );
    }

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'iarf_personal_calendar_reminders';
    }

    public static function install_schema() {
        if ( get_option( 'iarf_personal_calendar_reminder_db_version' ) === self::DB_VERSION ) return;

        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL,
            item_key varchar(64) NOT NULL,
            event_id bigint(20) unsigned NOT NULL DEFAULT 0,
            meeting_id bigint(20) unsigned NOT NULL DEFAULT 0,
            course_id bigint(20) unsigned NOT NULL DEFAULT 0,
            syllabus_id bigint(20) unsigned NOT NULL DEFAULT 0,
            group_id bigint(20) unsigned NOT NULL DEFAULT 0,
            title varchar(255) NOT NULL DEFAULT '',
            action_url varchar(500) NOT NULL DEFAULT '',
            lead_minutes int(10) unsigned NOT NULL,
            notify_at datetime NOT NULL,
            start_at datetime NOT NULL,
            all_day tinyint(1) unsigned NOT NULL DEFAULT 0,
            timezone varchar(100) NOT NULL DEFAULT 'UTC',
            channels varchar(100) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'active',
            revision int(10) unsigned NOT NULL DEFAULT 1,
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            last_error text DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            sent_at datetime DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY actor_item_lead (user_id, item_key, lead_minutes),
            KEY due_status (status, notify_at),
            KEY event_status (event_id, status),
            KEY meeting_status (meeting_id, status),
            KEY course_status (course_id, status),
            KEY actor_status (user_id, status)
        ) {$charset_collate};";

        dbDelta( $sql );
        $installed = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
        if ( $installed === $table ) {
            update_option( 'iarf_personal_calendar_reminder_db_version', self::DB_VERSION, false );
        } else {
            error_log( 'iarf-network: personal calendar reminder schema installation failed.' );
        }
    }

    public static function allowed_lead_minutes() {
        return array( 15, 30, 60, 120, 1440, 2880, 10080 );
    }

    public function list_reminders( $user_id ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . '
             WHERE user_id = %d AND status IN (%s, %s)
             ORDER BY notify_at ASC, id ASC',
            absint( $user_id ),
            'active',
            'failed'
        ) );
        return array_map( array( $this, 'format_row' ), (array) $rows );
    }

    public function upsert_reminder( $user_id, array $params ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) {
            return new WP_Error( 'calendar_auth_required', 'Sign in to create a reminder.', array( 'status' => 401 ) );
        }

        $lead_minutes = absint( $params['lead_minutes'] ?? 0 );
        if ( ! in_array( $lead_minutes, self::allowed_lead_minutes(), true ) ) {
            return new WP_Error(
                'calendar_reminder_lead_invalid',
                'Choose one of the supported reminder times.',
                array( 'status' => 422, 'allowed' => self::allowed_lead_minutes() )
            );
        }

        $channels = self::normalize_channels( $params['channels'] ?? array() );
        if ( empty( $channels ) ) {
            return new WP_Error( 'calendar_reminder_channels_required', 'Select at least one notification channel.', array( 'status' => 422 ) );
        }

        $input_timezone = sanitize_text_field( (string) ( $params['timezone'] ?? '' ) );
        if ( '' !== $input_timezone ) {
            $timezone = iarf_canonical_iana_timezone( $input_timezone );
            if ( '' === $timezone ) {
                return new WP_Error( 'calendar_timezone_invalid', 'Choose a valid IANA time zone.', array( 'status' => 422 ) );
            }
        } else {
            $preferences = ( new IARF_Personal_Calendar_Preferences_Service() )->get_preferences( $user_id );
            $timezone = iarf_canonical_iana_timezone( (string) ( $preferences['timezone'] ?? '' ) );
            if ( '' === $timezone ) $timezone = 'UTC';
        }

        $item_key = sanitize_text_field( (string) ( $params['item_id'] ?? '' ) );
        $item = $this->resolve_item( $user_id, $item_key );
        if ( is_wp_error( $item ) ) return $item;

        $start_at = self::item_start_mysql( $item );
        if ( ! $start_at ) {
            return new WP_Error( 'calendar_reminder_undated', 'A reminder requires a dated calendar item.', array( 'status' => 409 ) );
        }
        $all_day = ! empty( $item['allDay'] );
        $notify_timestamp = self::notify_timestamp( $start_at, $lead_minutes, $all_day, iarf_calendar_member_zone( $user_id, (string) ( $item['timezone'] ?? '' ) ) );
        if ( $notify_timestamp <= time() ) {
            return new WP_Error(
                'calendar_reminder_time_passed',
                'That reminder time has already passed. Choose a shorter interval.',
                array( 'status' => 409 )
            );
        }

        $active_count = (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . self::table() . ' WHERE user_id = %d AND status = %s',
            $user_id,
            'active'
        ) );
        $existing = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND item_key = %s AND lead_minutes = %d',
            $user_id,
            $item_key,
            $lead_minutes
        ) );
        if ( ! $existing && $active_count >= self::MAX_ACTIVE_REMINDERS ) {
            return new WP_Error(
                'calendar_reminder_limit',
                'Remove a reminder before adding another.',
                array( 'status' => 409, 'maximum' => self::MAX_ACTIVE_REMINDERS )
            );
        }

        $now = current_time( 'mysql', true );
        $data = array(
            'event_id'    => absint( $item['event_id'] ?? 0 ),
            'meeting_id'  => absint( $item['meeting_id'] ?? 0 ),
            'course_id'   => absint( $item['course_id'] ?? 0 ),
            'syllabus_id' => absint( $item['syllabus_id'] ?? 0 ),
            'group_id'    => absint( $item['group_id'] ?? 0 ),
            'title'       => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
            'action_url'  => esc_url_raw( (string) ( $item['action_url'] ?? $item['url'] ?? '' ) ),
            'notify_at'   => gmdate( 'Y-m-d H:i:s', $notify_timestamp ),
            'start_at'    => $start_at,
            'all_day'     => $all_day ? 1 : 0,
            'timezone'    => $timezone,
            'channels'    => wp_json_encode( $channels ),
            'status'      => 'active',
            'attempts'    => 0,
            'last_error'  => null,
            'sent_at'     => null,
            'updated_at'  => $now,
        );

        if ( $existing ) {
            if ( self::row_matches_upsert( $existing, $data ) ) {
                if ( ! self::schedule_row( $existing ) ) {
                    return new WP_Error( 'calendar_reminder_schedule_failed', 'The reminder exists but could not be scheduled.', array( 'status' => 503 ) );
                }
                return $this->format_row( $existing );
            }
            $data['revision'] = (int) $existing->revision + 1;
            $updated = $wpdb->update( self::table(), $data, array( 'id' => (int) $existing->id ) );
            if ( false === $updated ) {
                return new WP_Error( 'calendar_reminder_save_failed', 'The reminder could not be saved.', array( 'status' => 500 ) );
            }
            $reminder_id = (int) $existing->id;
        } else {
            $data = array_merge( $data, array(
                'user_id'      => $user_id,
                'item_key'     => $item_key,
                'lead_minutes' => $lead_minutes,
                'revision'     => 1,
                'attempts'     => 0,
                'created_at'   => $now,
            ) );
            if ( ! $wpdb->insert( self::table(), $data ) ) {
                return new WP_Error( 'calendar_reminder_save_failed', 'The reminder could not be saved.', array( 'status' => 500 ) );
            }
            $reminder_id = (int) $wpdb->insert_id;
        }

        $row = self::get_row( $reminder_id );
        if ( ! $row || ! self::schedule_row( $row ) ) {
            return new WP_Error( 'calendar_reminder_schedule_failed', 'The reminder was saved but could not be scheduled.', array( 'status' => 503 ) );
        }
        if ( $existing ) {
            self::unschedule_row( $existing );
        }

        return $this->format_row( $row );
    }

    public function delete_reminder( $user_id, $reminder_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE id = %d AND user_id = %d',
            absint( $reminder_id ),
            absint( $user_id )
        ) );
        if ( ! $row ) {
            return new WP_Error( 'calendar_reminder_not_found', 'Reminder not found.', array( 'status' => 404 ) );
        }

        self::unschedule_row( $row );
        $deleted = $wpdb->delete( self::table(), array( 'id' => (int) $row->id, 'user_id' => absint( $user_id ) ) );
        if ( false === $deleted ) {
            return new WP_Error( 'calendar_reminder_delete_failed', 'The reminder could not be removed.', array( 'status' => 500 ) );
        }
        return array( 'deleted' => true, 'id' => (int) $row->id );
    }

    /**
     * Add one batch-computed notification map to each projected item.
     */
    public function decorate_items( $user_id, array $items ) {
        global $wpdb;
        $user_id = absint( $user_id );
        if ( ! $user_id || empty( $items ) ) return $items;

        $item_keys = array_values( array_unique( array_filter( wp_list_pluck( $items, 'id' ) ) ) );
        $personal_by_item = array();
        if ( $item_keys ) {
            $placeholders = implode( ',', array_fill( 0, count( $item_keys ), '%s' ) );
            $query_args = array_merge( array( $user_id, 'active', 'failed' ), $item_keys );
            $rows = $wpdb->get_results( $wpdb->prepare(
                'SELECT * FROM ' . self::table() . "
                 WHERE user_id = %d AND status IN (%s, %s) AND item_key IN ({$placeholders})
                 ORDER BY lead_minutes ASC",
                $query_args
            ) );
            foreach ( (array) $rows as $row ) {
                $personal_by_item[ (string) $row->item_key ][] = $this->format_row( $row );
            }
        }

        $event_ids = array_values( array_unique( array_filter( array_map(
            static function( $item ) { return absint( $item['event_id'] ?? 0 ); },
            $items
        ) ) ) );
        $legacy_by_event = array();
        $user = get_userdata( $user_id );
        if (
            $event_ids
            && $user
            && is_email( $user->user_email )
            && class_exists( 'IARF_Events_Repository' )
        ) {
            $rows = IARF_Events_Repository::actor_notification_coverage(
                $user_id,
                $user->user_email,
                $event_ids
            );
            foreach ( (array) $rows as $row ) {
                $legacy_by_event[ (int) $row->event_id ][] = array(
                    'origin'       => 'events',
                    'id'           => (int) $row->id,
                    'lead_minutes' => max( 0, (int) $row->remind_before ),
                    'channels'     => array( 'email' ),
                    'status'       => 'active',
                    'notify_at'    => self::mysql_to_iso( $row->notify_at ),
                    'type'         => sanitize_key( (string) $row->type ),
                );
            }
        }

        $course_ids = array_values( array_unique( array_filter( array_map(
            static function( $item ) { return absint( $item['course_id'] ?? 0 ); },
            $items
        ) ) ) );
        $course_reminders = array();
        if ( $course_ids && class_exists( 'IARF_Course_Service' ) ) {
            $enabled = IARF_Course_Service::reminder_enabled_course_ids( $course_ids );
            $course_reminders = array_fill_keys( array_map( 'intval', (array) $enabled ), true );
        }

        foreach ( $items as &$item ) {
            $timed = array();
            foreach ( (array) ( $personal_by_item[ (string) ( $item['id'] ?? '' ) ] ?? array() ) as $reminder ) {
                $timed[] = array_merge( array( 'origin' => 'personal_calendar' ), $reminder );
            }
            foreach ( (array) ( $legacy_by_event[ absint( $item['event_id'] ?? 0 ) ] ?? array() ) as $reminder ) {
                $timed[] = $reminder;
            }
            if (
                ! empty( $course_reminders[ absint( $item['course_id'] ?? 0 ) ] )
                && empty( $item['course_reminder_sent'] )
            ) {
                $timed[] = array(
                    'origin'       => 'course',
                    'id'           => 0,
                    'lead_minutes' => 1440,
                    'channels'     => self::enabled_channels_for_user( $user_id, absint( $item['group_id'] ?? 0 ) ),
                    'status'       => 'automatic',
                    'notify_at'    => '',
                    'type'         => 'course_session',
                );
            }

            $effective = array();
            foreach ( $timed as $reminder ) {
                $lead = absint( $reminder['lead_minutes'] ?? 0 );
                foreach ( (array) ( $reminder['channels'] ?? array() ) as $channel ) {
                    $key = $lead . ':' . sanitize_key( $channel );
                    if ( ! isset( $effective[ $key ] ) ) {
                        $effective[ $key ] = array(
                            'lead_minutes' => $lead,
                            'channel'      => sanitize_key( $channel ),
                            'origins'      => array(),
                        );
                    }
                    $effective[ $key ]['origins'][] = sanitize_key( (string) ( $reminder['origin'] ?? '' ) );
                    $effective[ $key ]['origins'] = array_values( array_unique( $effective[ $key ]['origins'] ) );
                }
            }

            $announcement = null;
            if ( in_array( 'meeting', (array) ( $item['sources'] ?? array() ), true ) ) {
                $announcement = array(
                    'kind' => 'meeting_published',
                    'label' => 'Meeting announcement',
                    'channels' => self::enabled_channels_for_user( $user_id, absint( $item['group_id'] ?? 0 ), 'activity' ),
                    'separate_from_timed_reminders' => true,
                );
            } elseif ( in_array( 'group_event', (array) ( $item['sources'] ?? array() ), true ) ) {
                $announcement = array(
                    'kind' => 'group_event_published',
                    'label' => 'Group event announcement',
                    'channels' => self::enabled_channels_for_user( $user_id, absint( $item['group_id'] ?? 0 ), 'activity' ),
                    'separate_from_timed_reminders' => true,
                );
            }

            $item['notification_coverage'] = array(
                'timed'       => $timed,
                'effective'   => array_values( $effective ),
                'announcement'=> $announcement,
                'deduplication' => 'canonical_source_start_lead_channel',
            );
        }
        unset( $item );

        return $items;
    }

    public static function deliver_scheduled_reminder( $reminder_id, $revision, $queue_attempt = 0 ) {
        unset( $queue_attempt );
        global $wpdb;
        $row = self::get_row( $reminder_id );
        if (
            ! $row
            || ! in_array( (string) $row->status, array( 'active', 'failed' ), true )
            || (int) $row->revision !== (int) $revision
        ) return;

        if ( IARF_Account_Suspension::is_suspended( (int) $row->user_id ) ) {
            // Held back, not cancelled: the calendar is closed to a suspended account, and opens again when it is restored.
            self::set_status( $row, 'suspended', 'The account is suspended, so the reminder is not sent.' );
            return;
        }

        $service = new self();
        $item = $service->resolve_item( (int) $row->user_id, (string) $row->item_key, self::row_source_ids( $row ) );
        if ( is_wp_error( $item ) ) {
            self::set_status( $row, 'cancelled', $item->get_error_message() );
            return;
        }

        $current_start = self::item_start_mysql( $item );
        if ( ! $current_start ) {
            self::set_status( $row, 'cancelled', 'The calendar item no longer has a start time.' );
            return;
        }
        // The item may have moved on or off the calendar; the key follows it without
        // changing the time, so a reminder that is due still goes out.
        if ( (string) $item['id'] !== (string) $row->item_key && ! self::move_to_item_key( $row, (string) $item['id'] ) ) return;
        // A reminder stored before the all-day flag existed is retimed here, as
        // a change of the item would retime it.
        $item_all_day = ! empty( $item['allDay'] ) ? 1 : 0;
        if ( $current_start !== (string) $row->start_at || $item_all_day !== (int) $row->all_day ) {
            self::reschedule_for_item( $row, $item );
            return;
        }

        $notify_timestamp = strtotime( (string) $row->notify_at . ' UTC' );
        if ( $notify_timestamp > time() + 30 ) {
            self::schedule_row( $row );
            return;
        }
        if ( strtotime( $current_start . ' UTC' ) <= time() ) {
            self::set_status( $row, 'expired', 'The calendar item has already started.' );
            return;
        }
        if ( self::member_declined( $item, (int) $row->user_id, $current_start ) ) {
            // Held back, not cancelled: at another start the "no" does not count, and the reminder follows the item there.
            self::set_status( $row, 'suspended', 'The member cannot come, so the reminder is not sent.' );
            return;
        }

        $channels = self::normalize_channels( json_decode( (string) $row->channels, true ) );
        // Saving a personal reminder is explicit channel consent, just like
        // the existing Events "notify me" action. Group publication
        // announcements and automatic LMS reminders continue to respect their
        // own general/group preference ceilings.
        $enabled_channels = $channels;

        $identity = self::delivery_identity_for_row( $row );
        $failed = false;
        foreach ( $enabled_channels as $channel ) {
            $sent = function_exists( 'iarf_notification_deliver_once' )
                ? iarf_notification_deliver_once(
                    $identity['source_type'],
                    $identity['source_id'],
                    (int) $row->user_id,
                    $channel,
                    static function() use ( $channel, $row, $item ) {
                        return self::send_channel( $channel, $row, $item );
                    }
                )
                : self::send_channel( $channel, $row, $item );
            if ( ! $sent ) $failed = true;
        }

        if ( $failed ) {
            $attempts = (int) $row->attempts + 1;
            $wpdb->query( $wpdb->prepare(
                'UPDATE ' . self::table() . "
                 SET status = 'failed', attempts = attempts + 1, last_error = %s, updated_at = %s
                 WHERE id = %d AND revision = %d",
                'One or more notification channels failed.',
                current_time( 'mysql', true ),
                (int) $row->id,
                (int) $row->revision
            ) );
            if ( $attempts < self::MAX_DELIVERY_ATTEMPTS && strtotime( $current_start . ' UTC' ) > time() + 30 ) {
                self::schedule_retry( $row, $attempts );
            }
            return;
        }

        $status = empty( $enabled_channels ) ? 'suppressed' : 'sent';
        $wpdb->query( $wpdb->prepare(
            'UPDATE ' . self::table() . "
             SET status = %s, attempts = attempts + 1, last_error = NULL, sent_at = %s, updated_at = %s
             WHERE id = %d AND revision = %d",
            $status,
            current_time( 'mysql', true ),
            current_time( 'mysql', true ),
            (int) $row->id,
            (int) $row->revision
        ) );
    }

    public static function event_changed( $event_id, $action = 'updated' ) {
        self::reconcile_rows( 'event_id', absint( $event_id ), $action );
    }

    /** Reconcile reminders by the actor-private event identity. */
    public static function personal_event_changed( $event_id, $action = 'updated' ) {
        $event_id = (string) $event_id;
        $item_key = preg_match( '/^personal:\d+$/', $event_id )
            ? $event_id
            : ( absint( $event_id ) > 0 ? 'personal:' . absint( $event_id ) : '' );
        if ( '' === $item_key ) return;
        self::reconcile_item_rows( $item_key, $action );
    }

    public static function meeting_changed( $meeting_id, $action = 'updated' ) {
        self::reconcile_rows( 'meeting_id', absint( $meeting_id ), $action );
    }

    /** Reconcile every actor's reminder after a private owner/invitee change. */
    public static function personal_meeting_changed( $meeting_id, $action = 'updated' ) {
        $meeting_id = absint( $meeting_id );
        if ( ! $meeting_id ) return;
        self::reconcile_item_rows( 'personal-meeting:' . $meeting_id, $action );
    }

    public static function course_changed( $course_id ) {
        self::reconcile_rows( 'course_id', absint( $course_id ), 'updated' );
    }

    public static function notification_snapshot( $reminder_id ) {
        $row = self::get_row( $reminder_id );
        if ( ! $row ) return null;
        return array(
            'title' => (string) $row->title,
            'url' => (string) $row->action_url,
            'item_key' => (string) $row->item_key,
        );
    }

    /**
     * The calendar item a reminder is for. An item keeps its id unless it moves on or
     * off the calendar; then the source ids the reminder was made from find the item
     * it has become.
     */
    private function resolve_item( $user_id, $item_key, array $source_ids = array() ) {
        if ( ! preg_match( '#' . self::ITEM_ID_PATTERN . '#', (string) $item_key ) ) {
            return new WP_Error( 'calendar_item_invalid', 'Choose a valid personal calendar item.', array( 'status' => 422 ) );
        }
        $calendar = ( new IARF_Personal_Calendar_Service() )->get_calendar( $user_id );
        if ( is_wp_error( $calendar ) ) return $calendar;
        $items = (array) ( $calendar['items'] ?? array() );
        foreach ( $items as $item ) {
            if ( (string) ( $item['id'] ?? '' ) === (string) $item_key ) return $item;
        }
        foreach ( array( 'event_id', 'meeting_id', 'syllabus_id' ) as $field ) {
            $source_id = absint( $source_ids[ $field ] ?? 0 );
            if ( $source_id <= 0 ) continue;
            foreach ( $items as $item ) {
                // A private item's ids come from the member's own tables, so they never match a group item.
                if ( preg_match( '/^personal/', (string) ( $item['id'] ?? '' ) ) ) continue;
                if ( absint( $item[ $field ] ?? 0 ) === $source_id ) return $item;
            }
        }
        return new WP_Error( 'calendar_item_not_found', 'The calendar item is no longer available to you.', array( 'status' => 404 ) );
    }

    /** The source ids a stored group reminder was made from. Private reminders are found by key only. */
    private static function row_source_ids( $row ) {
        if ( preg_match( '/^personal/', (string) $row->item_key ) ) return array();
        return array(
            'event_id'    => (int) $row->event_id,
            'meeting_id'  => (int) $row->meeting_id,
            'syllabus_id' => (int) $row->syllabus_id,
        );
    }

    private function format_row( $row ) {
        return array(
            'id'           => (int) $row->id,
            'item_id'      => (string) $row->item_key,
            'lead_minutes' => (int) $row->lead_minutes,
            'notify_at'    => self::mysql_to_iso( $row->notify_at ),
            'start_at'     => self::mysql_to_iso( $row->start_at ),
            'timezone'     => (string) $row->timezone,
            'channels'     => self::normalize_channels( json_decode( (string) $row->channels, true ) ),
            'status'       => sanitize_key( (string) $row->status ),
            'revision'     => (int) $row->revision,
        );
    }

    private static function get_row( $reminder_id ) {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE id = %d',
            absint( $reminder_id )
        ) );
    }

    private static function row_matches_upsert( $row, array $data ) {
        foreach ( array( 'event_id', 'meeting_id', 'course_id', 'syllabus_id', 'group_id', 'attempts', 'all_day' ) as $field ) {
            if ( (int) $row->{$field} !== (int) ( $data[ $field ] ?? 0 ) ) return false;
        }
        foreach ( array( 'title', 'action_url', 'notify_at', 'start_at', 'timezone', 'status' ) as $field ) {
            if ( (string) $row->{$field} !== (string) ( $data[ $field ] ?? '' ) ) return false;
        }
        if ( '' !== (string) $row->last_error || '' !== (string) $row->sent_at ) return false;
        return self::normalize_channels( json_decode( (string) $row->channels, true ) )
            === self::normalize_channels( json_decode( (string) ( $data['channels'] ?? '' ), true ) );
    }

    private static function schedule_row( $row ) {
        $timestamp = max( time() + 1, strtotime( (string) $row->notify_at . ' UTC' ) );
        $args = array( (int) $row->id, (int) $row->revision );
        if ( function_exists( 'as_schedule_single_action' ) ) {
            if (
                function_exists( 'as_has_scheduled_action' )
                && as_has_scheduled_action( self::ACTION_HOOK, $args, self::ACTION_GROUP )
            ) {
                return true;
            }
            // Action Scheduler's `unique` flag compares only hook + group in
            // this bundled version, so enabling it would allow just one
            // personal reminder across all actors. The exact-args check above
            // provides the intended per-row/revision idempotency.
            return (bool) as_schedule_single_action( $timestamp, self::ACTION_HOOK, $args, self::ACTION_GROUP, false );
        }
        if ( wp_next_scheduled( self::ACTION_HOOK, $args ) ) return true;
        return (bool) wp_schedule_single_event( $timestamp, self::ACTION_HOOK, $args );
    }

    private static function schedule_retry( $row, $attempt ) {
        $delay = min( HOUR_IN_SECONDS, 30 * ( 2 ** max( 0, (int) $attempt ) ) );
        $timestamp = time() + $delay;
        $args = array( (int) $row->id, (int) $row->revision, (int) $attempt );
        if ( function_exists( 'as_schedule_single_action' ) ) {
            if (
                function_exists( 'as_has_scheduled_action' )
                && as_has_scheduled_action( self::ACTION_HOOK, $args, self::ACTION_GROUP )
            ) {
                return true;
            }
            return (bool) as_schedule_single_action(
                $timestamp,
                self::ACTION_HOOK,
                $args,
                self::ACTION_GROUP,
                false
            );
        }
        return (bool) wp_schedule_single_event( $timestamp, self::ACTION_HOOK, $args );
    }

    private static function unschedule_row( $row ) {
        $argument_sets = array(
            array( (int) $row->id, (int) $row->revision ),
        );
        for ( $attempt = 1; $attempt < self::MAX_DELIVERY_ATTEMPTS; $attempt++ ) {
            $argument_sets[] = array( (int) $row->id, (int) $row->revision, $attempt );
        }
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            foreach ( $argument_sets as $args ) {
                as_unschedule_all_actions( self::ACTION_HOOK, $args, self::ACTION_GROUP );
            }
            return;
        }
        foreach ( $argument_sets as $args ) {
            while ( $timestamp = wp_next_scheduled( self::ACTION_HOOK, $args ) ) {
                wp_unschedule_event( $timestamp, self::ACTION_HOOK, $args );
            }
        }
    }

    private static function reconcile_rows( $column, $value, $action ) {
        global $wpdb;
        if ( ! in_array( $column, array( 'event_id', 'meeting_id', 'course_id' ), true ) || $value <= 0 ) return;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE {$column} = %d AND status IN (%s, %s, %s)",
            $value,
            'active',
            'failed',
            'suspended'
        ) );
        foreach ( (array) $rows as $row ) {
            if ( 'trashed' === (string) $action ) {
                self::set_status( $row, 'suspended', 'The source calendar item is in the trash.' );
                continue;
            }
            $item = ( new self() )->resolve_item( (int) $row->user_id, (string) $row->item_key, self::row_source_ids( $row ) );
            if ( is_wp_error( $item ) ) {
                self::cancel_unfound_item( $row, $action, 'deleted' === (string) $action ? 'The source calendar item was removed.' : $item->get_error_message() );
            } elseif ( self::move_to_item_key( $row, (string) $item['id'] ) ) {
                self::reschedule_for_item( $row, $item );
            }
        }
    }

    private static function reconcile_item_rows( $item_key, $action ) {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE item_key = %s AND status IN (%s, %s, %s)",
            (string) $item_key,
            'active',
            'failed',
            'suspended'
        ) );
        foreach ( (array) $rows as $row ) {
            if ( in_array( (string) $action, array( 'deleted', 'trashed' ), true ) ) {
                self::set_status(
                    $row,
                    'deleted' === (string) $action ? 'cancelled' : 'suspended',
                    'The private calendar item is no longer available.'
                );
                continue;
            }
            $item = ( new self() )->resolve_item( (int) $row->user_id, (string) $row->item_key );
            if ( is_wp_error( $item ) ) {
                self::cancel_unfound_item( $row, $action, $item->get_error_message() );
            } else {
                self::reschedule_for_item( $row, $item );
            }
        }
    }

    /**
     * A reminder whose item cannot be found is cancelled, except a suspended one. That item was only taken out of
     * view by a trash or by a restore as private, which members cannot see, so the reminder waits for it to return.
     * Only a deleted item cancels a suspended reminder. A suspended account finds nothing at all, which says nothing about
     * the item: its reminder stays as it is, and is brought up to date when it falls due.
     */
    private static function cancel_unfound_item( $row, $action, $error ) {
        if ( 'deleted' !== (string) $action && ( 'suspended' === (string) $row->status || IARF_Account_Suspension::is_suspended( (int) $row->user_id ) ) ) return;
        self::set_status( $row, 'cancelled', $error );
    }

    /**
     * Gives a reminder the key of the calendar item it now belongs to. A live reminder
     * already held there for the same lead time keeps it, and this one is cancelled. A
     * finished reminder gives up the key but keeps its record. Returns false when this
     * reminder did not take the key.
     */
    private static function move_to_item_key( $row, $item_key ) {
        global $wpdb;
        $item_key = (string) $item_key;
        if ( (string) $row->item_key === $item_key ) return true;

        $holder = $wpdb->get_row( $wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE user_id = %d AND item_key = %s AND lead_minutes = %d',
            (int) $row->user_id,
            $item_key,
            (int) $row->lead_minutes
        ) );
        if ( $holder && in_array( (string) $holder->status, array( 'active', 'failed', 'suspended' ), true ) ) {
            self::set_status( $row, 'cancelled', 'The item already has a reminder at this time.' );
            return false;
        }
        if ( $holder ) {
            $wpdb->update(
                self::table(),
                array( 'item_key' => 'retired:' . (int) $holder->id ),
                array( 'id' => (int) $holder->id, 'user_id' => (int) $row->user_id, 'status' => (string) $holder->status )
            );
        }

        $updated = $wpdb->update(
            self::table(),
            array( 'item_key' => $item_key ),
            array( 'id' => (int) $row->id, 'user_id' => (int) $row->user_id )
        );
        if ( false === $updated ) return false;
        $row->item_key = $item_key;
        return true;
    }

    private static function reschedule_for_item( $row, array $item ) {
        global $wpdb;
        $start_at = self::item_start_mysql( $item );
        if ( ! $start_at ) {
            self::set_status( $row, 'cancelled', 'The source calendar item is no longer dated.' );
            return false;
        }
        $all_day = ! empty( $item['allDay'] ) ? 1 : 0;
        $notify_timestamp = self::notify_timestamp( $start_at, (int) $row->lead_minutes, $all_day, iarf_calendar_member_zone( (int) $row->user_id, (string) ( $item['timezone'] ?? '' ) ) );
        if ( $notify_timestamp <= time() ) {
            // One held back by a "no" goes on waiting for another start when only the rest of the item changed.
            if ( 'suspended' === (string) $row->status && self::member_declined( $item, (int) $row->user_id, $start_at ) ) return false;
            self::set_status( $row, 'expired', 'The reminder time has already passed.' );
            return false;
        }
        $notify_at = gmdate( 'Y-m-d H:i:s', $notify_timestamp );

        $source_fields = array(
            'event_id'    => absint( $item['event_id'] ?? 0 ),
            'meeting_id'  => absint( $item['meeting_id'] ?? 0 ),
            'course_id'   => absint( $item['course_id'] ?? 0 ),
            'syllabus_id' => absint( $item['syllabus_id'] ?? 0 ),
            'group_id'    => absint( $item['group_id'] ?? 0 ),
            'title'       => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
            'action_url'  => esc_url_raw( (string) ( $item['action_url'] ?? $item['url'] ?? '' ) ),
        );
        // A suspended reminder goes through the update below, which makes it active again with a new revision.
        if (
            'suspended' !== (string) $row->status
            && $start_at === (string) $row->start_at
            && (int) $row->all_day === $all_day
            && $notify_at === (string) $row->notify_at
            && (int) $row->event_id === $source_fields['event_id']
            && (int) $row->meeting_id === $source_fields['meeting_id']
            && (int) $row->course_id === $source_fields['course_id']
            && (int) $row->syllabus_id === $source_fields['syllabus_id']
        ) {
            $wpdb->update(
                self::table(),
                array(
                    'group_id' => $source_fields['group_id'],
                    'title' => $source_fields['title'],
                    'action_url' => $source_fields['action_url'],
                    'updated_at' => current_time( 'mysql', true ),
                ),
                array( 'id' => (int) $row->id )
            );
            return self::schedule_row( self::get_row( (int) $row->id ) );
        }

        $next_revision = (int) $row->revision + 1;
        $updated = $wpdb->update(
            self::table(),
            array(
                'event_id'    => $source_fields['event_id'],
                'meeting_id'  => $source_fields['meeting_id'],
                'course_id'   => $source_fields['course_id'],
                'syllabus_id' => $source_fields['syllabus_id'],
                'group_id'    => $source_fields['group_id'],
                'title'       => $source_fields['title'],
                'action_url'  => $source_fields['action_url'],
                'start_at'    => $start_at,
                'all_day'     => $all_day,
                'notify_at'   => $notify_at,
                'status'      => 'active',
                'revision'    => $next_revision,
                'last_error'  => null,
                'updated_at'  => current_time( 'mysql', true ),
            ),
            array( 'id' => (int) $row->id, 'revision' => (int) $row->revision )
        );
        if ( false === $updated ) return false;
        $scheduled = self::schedule_row( self::get_row( (int) $row->id ) );
        if ( $scheduled ) {
            self::unschedule_row( $row );
        }
        return $scheduled;
    }

    private static function set_status( $row, $status, $error = '' ) {
        global $wpdb;
        self::unschedule_row( $row );
        $wpdb->update(
            self::table(),
            array(
                'status' => sanitize_key( $status ),
                'last_error' => sanitize_textarea_field( (string) $error ),
                'updated_at' => current_time( 'mysql', true ),
            ),
            array( 'id' => (int) $row->id )
        );
    }

    /**
     * When a reminder goes out. A timed item counts back from its start. An all-day
     * item counts from the start of its day in the member's zone: a lead of whole
     * days goes out at 9:00 that many days before, a lead of zero at 8:00 on the
     * day, and any other lead counts back from midnight.
     */
    private static function notify_timestamp( $start_at, $lead_minutes, $all_day, $zone ) {
        $lead_minutes = (int) $lead_minutes;
        if ( ! $all_day ) {
            return strtotime( $start_at . ' UTC' ) - ( $lead_minutes * MINUTE_IN_SECONDS );
        }

        $zone_object = new DateTimeZone( $zone );
        $day = substr( (string) $start_at, 0, 10 );
        if ( 0 === $lead_minutes ) {
            return ( new DateTimeImmutable( $day . ' 08:00:00', $zone_object ) )->getTimestamp();
        }
        if ( 0 === $lead_minutes % 1440 ) {
            return ( new DateTimeImmutable( $day . ' 09:00:00', $zone_object ) )->modify( '-' . intdiv( $lead_minutes, 1440 ) . ' days' )->getTimestamp();
        }
        return ( new DateTimeImmutable( $day . ' 00:00:00', $zone_object ) )->modify( '-' . $lead_minutes . ' minutes' )->getTimestamp();
    }

    /** Whether the member said they cannot come to what the item stands for, at its present start. */
    private static function member_declined( array $item, int $user_id, string $start_utc ): bool {
        // The kind comes from the item, not from its number: a meeting and a private meeting can share one.
        $attendance = $item['attendance'] ?? null;
        if ( ! is_array( $attendance ) || ! class_exists( 'IARF_Attendance_Replies' ) ) return false;
        if ( 'event' === $attendance['kind'] ) {
            // An all-day item carries a bare date, and the answer is kept for midnight in the event's own zone: ask with the event.
            $event = IARF_Cal_Database::get_event( (int) $attendance['id'] );
            return is_object( $event ) && IARF_Attendance_Replies::declined_event( $event, $user_id );
        }
        return IARF_Attendance_Replies::declined( (string) $attendance['kind'], (int) $attendance['id'], $user_id, $start_utc );
    }

    private static function item_start_mysql( array $item ) {
        $start = (string) ( $item['start'] ?? '' );
        if ( '' === $start ) return null;
        try {
            if ( ! empty( $item['allDay'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ) {
                $date = new DateTimeImmutable( $start . ' 00:00:00', new DateTimeZone( 'UTC' ) );
            } else {
                $date = new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) );
            }
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
        } catch ( Exception $error ) {
            return null;
        }
    }

    private static function delivery_identity_for_row( $row ) {
        $kind = 'meeting';
        $source_id = (int) $row->meeting_id;
        if ( ! empty( $row->event_id ) ) {
            $kind = 'event';
            $source_id = (int) $row->event_id;
        } elseif ( ! empty( $row->syllabus_id ) ) {
            $kind = 'course_session';
            $source_id = (int) $row->syllabus_id;
        } elseif ( preg_match( '/^personal:(\d+)$/', (string) $row->item_key, $matches ) ) {
            $kind = 'personal_event';
            $source_id = (int) $matches[1];
        } elseif ( preg_match( '/^personal-meeting:(\d+)$/', (string) $row->item_key, $matches ) ) {
            $kind = 'personal_meeting';
            $source_id = (int) $matches[1];
        }
        return iarf_calendar_timed_delivery_identity(
            $kind,
            $source_id,
            (string) $row->start_at,
            (int) $row->lead_minutes
        );
    }

    private static function send_channel( $channel, $row, $item ) {
        // The reminder is written in the member's language, with the member's time.
        return IARF_Mail_Locale::in_locale( (int) $row->user_id, static function() use ( $channel, $row, $item ) {
            return self::send_channel_in_locale( $channel, $row, $item );
        } );
    }

    private static function send_channel_in_locale( $channel, $row, $item ) {
        $user = get_userdata( (int) $row->user_id );
        if ( ! $user ) return false;
        $profile_url = self::calendar_url( $user );
        $action_url = esc_url_raw( (string) $row->action_url ) ?: $profile_url;
        $all_day = ! empty( $row->all_day );
        $when = iarf_calendar_time_wording(
            $all_day ? substr( (string) $row->start_at, 0, 10 ) : (string) $row->start_at,
            $all_day,
            (string) ( $item['timezone'] ?? '' ),
            (int) $row->user_id
        );
        $title = wp_strip_all_tags( (string) $row->title );

        if ( 'push' === $channel && function_exists( 'iarf_send_web_push' ) ) {
            return iarf_send_web_push( (int) $row->user_id, array(
                'title' => __( 'Upcoming calendar item', 'iarf-network' ),
                'body'  => sprintf( __( '%1$s starts %2$s.', 'iarf-network' ), $title, $when ),
                'url'   => $action_url,
                'icon'  => get_site_icon_url( 192 ),
            ) );
        }

        if ( 'in_app' === $channel && function_exists( 'bp_notifications_add_notification' ) ) {
            $notification_item_id = absint( $row->event_id ?: $row->meeting_id ?: $row->syllabus_id );
            if ( ! $notification_item_id && preg_match( '/^personal:(\d+)$/', (string) $row->item_key, $matches ) ) {
                $notification_item_id = absint( $matches[1] );
            }
            return false !== bp_notifications_add_notification( array(
                'user_id'           => (int) $row->user_id,
                'item_id'           => $notification_item_id,
                'secondary_item_id' => (int) $row->id,
                'component_name'    => 'members',
                'component_action'  => 'personal_calendar_reminder',
                'date_notified'     => function_exists( 'bp_core_current_time' ) ? bp_core_current_time() : current_time( 'mysql', true ),
                'is_new'            => 1,
            ) );
        }

        if ( 'email' === $channel && is_email( $user->user_email ) ) {
            $subject = sprintf( __( 'Reminder: %s', 'iarf-network' ), $title );
            $brand_name = self::email_brand_name();
            $content = sprintf(
                '<p>%s</p><p>%s</p><p><strong>%s</strong> %s</p>',
                sprintf( __( 'Hi %s,', 'iarf-network' ), esc_html( $user->display_name ) ),
                sprintf( __( 'This is your reminder for %s.', 'iarf-network' ), '<strong>' . esc_html( $title ) . '</strong>' ),
                esc_html( __( 'When:', 'iarf-network' ) ),
                esc_html( $when )
            );
            $content .= function_exists( 'iarf_build_html_email_cta_row' )
                ? iarf_build_html_email_cta_row( $action_url, __( 'View calendar item', 'iarf-network' ) )
                : '<p><a href="' . esc_url( $action_url ) . '">' . esc_html( __( 'View calendar item', 'iarf-network' ) ) . '</a></p>';
            $notice = sprintf( __( 'You received this reminder because you asked %s to notify you.', 'iarf-network' ), $brand_name );
            $content .= '<p>' . esc_html( $notice ) . '</p>';
            $html = function_exists( 'iarf_get_email_template' )
                ? iarf_get_email_template( array(
                    'title' => __( 'Upcoming calendar item', 'iarf-network' ),
                    'preheader' => sprintf( __( '%1$s starts %2$s.', 'iarf-network' ), $title, $when ),
                    'header_label' => __( 'Calendar', 'iarf-network' ),
                    'content' => $content,
                    'footer_link' => $profile_url,
                    'footer_text' => __( 'Manage calendar reminders', 'iarf-network' ),
                    'footer_note' => $notice,
                ) )
                : $content;
            if ( ! class_exists( 'IARF_Email_Delivery_Service' ) || ! class_exists( 'IARF_Outbound_Email' ) ) return false;
            $email = new IARF_Outbound_Email( array(
                'stream' => 'reminder',
                'to' => $user->user_email,
                'subject' => $subject,
                'html' => $html,
                'plain_text' => wp_strip_all_tags( $content ),
                'recipient_user_id' => (int) $user->ID,
                'metadata' => array(
                    'personal_calendar_reminder' => true,
                    'reminder_id' => (int) $row->id,
                    'source_type' => (string) ( self::delivery_identity_for_row( $row )['source_type'] ?? 'calendar_reminder' ),
                ),
            ) );
            return IARF_Email_Delivery_Service::dispatch( $email );
        }

        return false;
    }

    private static function email_brand_name() {
        if ( class_exists( 'IARF_Email_Brand' ) && method_exists( 'IARF_Email_Brand', 'organisation_name' ) ) {
            $name = trim( (string) IARF_Email_Brand::organisation_name() );
            if ( '' !== $name ) return $name;
        }
        $name = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
        return '' !== $name ? $name : 'Network';
    }

    private static function calendar_url( $user ) {
        $slug = function_exists( 'bp_members_get_user_slug' )
            ? bp_members_get_user_slug( (int) $user->ID )
            : $user->user_nicename;
        return home_url( '/network/members/' . rawurlencode( (string) $slug ) . '/calendar' );
    }

    private static function normalize_channels( $channels ) {
        return array_values( array_intersect(
            array( 'email', 'push', 'in_app' ),
            array_values( array_unique( array_map( 'sanitize_key', is_array( $channels ) ? $channels : array() ) ) )
        ) );
    }

    private static function enabled_channels_for_user( $user_id, $group_id = 0, $context = 'transactional' ) {
        $channels = array();
        foreach ( array( 'email', 'push', 'in_app' ) as $channel ) {
            if (
                ! function_exists( 'iarf_notification_channel_is_enabled' )
                || iarf_notification_channel_is_enabled( $user_id, $channel, $group_id, $context )
            ) {
                $channels[] = $channel;
            }
        }
        return $channels;
    }

    private static function mysql_to_iso( $value ) {
        if ( empty( $value ) ) return '';
        try {
            return ( new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s\Z' );
        } catch ( Exception $error ) {
            return '';
        }
    }
}
