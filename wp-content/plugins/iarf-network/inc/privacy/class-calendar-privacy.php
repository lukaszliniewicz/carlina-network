<?php

if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-personal-data-support.php';

/**
 * Handlers of the calendar entries in config/personal-data-register.php. The events
 * repository holds the shared events, subscriptions, notifications and rosters; this class
 * adds the private reminders and events and cancels the scheduled reminders first.
 */
final class IARF_Calendar_Privacy {
    public static function export_calendar( int $user_id, string $email, int $page ): array {
        global $wpdb;
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::export_result( [], true );
        $page   = max( 1, $page );
        $offset = ( $page - 1 ) * IARF_Personal_Data_Register::PAGE_SIZE;
        $items  = [];
        $done   = true;
        $rows   = class_exists( 'IARF_Events_Repository' )
            ? IARF_Events_Repository::personal_data_rows( $user_id, $email, IARF_Personal_Data_Register::PAGE_SIZE, $offset )
            : [];

        IARF_Personal_Data_Support::append_export_rows(
            $items,
            $done,
            $rows['events'] ?? [],
            'iarf-network-calendar',
            iarf_network_name() . ' calendar event relationships',
            'calendar-event-'
        );
        foreach ( [
            [ 'subscriptions', 'Calendar subscriptions', 'calendar-subscription-' ],
            [ 'reminders', 'Calendar reminder preferences', 'calendar-reminder-' ],
            [ 'notifications', 'Calendar event notifications', 'calendar-notification-' ],
        ] as [ $key, $label, $prefix ] ) {
            IARF_Personal_Data_Support::append_export_rows(
                $items,
                $done,
                $rows[ $key ] ?? [],
                'iarf-network-calendar',
                $label,
                $prefix
            );
        }

        $roster_rows = $rows['roster_items'] ?? [];
        if ( count( $roster_rows ) >= IARF_Personal_Data_Register::PAGE_SIZE ) $done = false;
        foreach ( $roster_rows as $row ) {
            $participants = json_decode( (string) ( $row['participants'] ?? '' ), true );
            $own_roles    = [];
            foreach ( is_array( $participants ) ? $participants : [] as $role => $participant ) {
                if ( (int) ( $participant['id'] ?? 0 ) === $user_id ) {
                    $own_roles[ sanitize_text_field( (string) $role ) ] = $participant;
                }
            }
            unset( $row['participants'] );
            if ( $own_roles ) $row['participant_roles'] = $own_roles;
            $items[] = IARF_Personal_Data_Support::item(
                'iarf-network-calendar',
                iarf_network_name() . ' roster relationships',
                'calendar-roster-item-' . (int) $row['id'],
                IARF_Personal_Data_Support::row_data( $row )
            );
        }

        $reminder_table = $wpdb->prefix . 'iarf_personal_calendar_reminders';
        if ( IARF_Personal_Data_Support::table_exists( $reminder_table ) ) {
            $personal_reminders = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, item_key, event_id, meeting_id, course_id, syllabus_id, group_id,
                        title, lead_minutes, notify_at, start_at, timezone, channels, status,
                        revision, attempts, created_at, updated_at, sent_at
                 FROM {$reminder_table}
                 WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d",
                $user_id,
                IARF_Personal_Data_Register::PAGE_SIZE,
                $offset
            ), ARRAY_A );
            IARF_Personal_Data_Support::append_export_rows(
                $items,
                $done,
                $personal_reminders,
                'iarf-network-calendar',
                'Personal calendar timed reminders',
                'personal-calendar-reminder-'
            );
        }

        if ( class_exists( 'IARF_Personal_Calendar_Event_Service' ) ) {
            $personal_events = ( new IARF_Personal_Calendar_Event_Service() )->export_rows( $user_id, IARF_Personal_Data_Register::PAGE_SIZE, $offset );
            IARF_Personal_Data_Support::append_export_rows(
                $items,
                $done,
                $personal_events,
                'iarf-network-calendar',
                'Private personal calendar events',
                'personal-calendar-event-'
            );
        }

        return IARF_Personal_Data_Support::export_result( $items, $done );
    }

    /**
     * Saved views and feeds, the private events and reminders of the member, and the
     * member's shared attribution. The reminders' scheduled actions are cancelled first.
     */
    public static function erase_calendar( int $user_id, string $email, int $page ): array {
        global $wpdb;
        if ( $user_id <= 0 || $page > 1 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $removed = delete_user_meta( $user_id, 'iarf_network_saved_calendar_events' );
        $removed = delete_user_meta( $user_id, 'iarf_network_calendar_feed' ) || $removed;
        $removed = delete_user_meta( $user_id, 'iarf_network_personal_calendar_preferences' ) || $removed;
        $messages = [];
        $personal_events_failed = false;
        $reminders_failed       = false;

        // Erase private events first so their lifecycle actions can cancel any pending
        // personal reminders before reminder rows are removed.
        if ( class_exists( 'IARF_Personal_Calendar_Event_Service' ) ) {
            $personal_events = ( new IARF_Personal_Calendar_Event_Service() )->erase_user( $user_id );
            if ( is_wp_error( $personal_events ) ) {
                $personal_events_failed = true;
            } else {
                $removed = ! empty( $personal_events['removed'] ) || $removed;
            }
        }

        $reminder_table = $wpdb->prefix . 'iarf_personal_calendar_reminders';
        if ( IARF_Personal_Data_Support::table_exists( $reminder_table ) ) {
            $reminder_rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, revision FROM {$reminder_table} WHERE user_id = %d",
                $user_id
            ) );
            if ( '' !== (string) $wpdb->last_error ) $reminders_failed = true;
            foreach ( (array) $reminder_rows as $reminder_row ) {
                if ( function_exists( 'as_unschedule_all_actions' ) ) {
                    as_unschedule_all_actions(
                        IARF_Personal_Calendar_Reminder_Service::ACTION_HOOK,
                        array( (int) $reminder_row->id, (int) $reminder_row->revision ),
                        IARF_Personal_Calendar_Reminder_Service::ACTION_GROUP
                    );
                }
            }
            $deleted = $wpdb->delete( $reminder_table, array( 'user_id' => $user_id ), array( '%d' ) );
            if ( false === $deleted ) $reminders_failed = true;
            $removed = (int) $deleted > 0 || $removed;
        }

        $erased = class_exists( 'IARF_Events_Repository' )
            ? IARF_Events_Repository::erase_personal_data( $user_id, $email )
            : [ 'removed' => false, 'retained' => false ];
        $removed  = ! empty( $erased['removed'] ) || $removed;
        $retained = ! empty( $erased['retained'] );
        if ( $retained ) $messages[] = 'Shared public/group events and roster structure were retained; user attribution, attendee assignments, saved events, and notification/subscription identity were erased.';
        if ( $personal_events_failed ) {
            $retained   = true;
            $messages[] = __( 'Private personal calendar events could not be erased.', 'iarf-network' );
        }
        if ( $reminders_failed ) {
            $retained   = true;
            $messages[] = __( 'Personal calendar reminders could not be erased.', 'iarf-network' );
        }

        return IARF_Personal_Data_Support::erase_result( $removed, $retained, $messages, true );
    }

    /**
     * The public page of an event is a post that names its creator as author. The page stays, as the event does, without
     * the member: the author goes in batches of PAGE_SIZE pages, and the cache of each changed page is cleared.
     */
    public static function erase_event_pages( int $user_id, string $email, int $page, bool $account = false ): array {
        global $wpdb;
        unset( $email, $page, $account );
        if ( $user_id <= 0 ) return IARF_Personal_Data_Support::erase_result( false, false, [], true );
        $batch = IARF_Personal_Data_Support::PAGE_SIZE;
        $pages = $wpdb->get_col( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_author = %d ORDER BY ID LIMIT %d",
            'iarf_event',
            $user_id,
            $batch
        ) );
        if ( ! is_array( $pages ) || '' !== (string) $wpdb->last_error ) return self::event_pages_failed();
        foreach ( $pages as $page_id ) {
            $changed = $wpdb->update( $wpdb->posts, [ 'post_author' => 0 ], [ 'ID' => (int) $page_id ], [ '%d' ], [ '%d' ] );
            if ( false === $changed ) return self::event_pages_failed();
            clean_post_cache( (int) $page_id );
        }
        $found    = [] !== $pages;
        $messages = $found ? [ __( 'The public pages of the member\'s events stay, without the member as author.', 'iarf-network' ) ] : [];
        return IARF_Personal_Data_Support::erase_result( $found, $found, $messages, count( $pages ) < $batch );
    }

    private static function event_pages_failed(): array {
        $result           = IARF_Personal_Data_Support::erase_result( false, true, [ __( 'The public event pages could not be detached from the member.', 'iarf-network' ) ], true );
        $result['failed'] = true;
        return $result;
    }
}
