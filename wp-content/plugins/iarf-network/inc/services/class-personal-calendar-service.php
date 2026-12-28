<?php
/**
 * Actor-scoped calendar aggregation for the Network workspace.
 */

if ( ! defined( 'ABSPATH' ) ) exit;
require_once __DIR__ . '/class-ics-writer.php';

require_once dirname( __DIR__ ) . '/plain-text.php';

final class IARF_Personal_Calendar_Service {
    const SAVED_META_KEY = 'iarf_network_saved_calendar_events';
    const FEED_META_KEY = 'iarf_network_calendar_feed';
    const MAX_SAVED_EVENTS = 500;
    const MAX_EXPORT_ITEMS = 500;
    /**
     * Item IDs a member may download: events, meetings, courses, their own events and
     * meetings, and provider tasks. The export route validates against this too, so the
     * two cannot drift apart again.
     */
    const EXPORT_ITEM_ID_PATTERN = '^(?:event|meeting|course|personal|personal-meeting):\d+$|^task:[a-z0-9][a-z0-9_-]{0,47}:[A-Za-z0-9][A-Za-z0-9._-]{0,119}$';
    const MAX_RANGE_DAYS = 550;

    public function get_calendar( $user_id, $from = '', $to = '', $full_text = false ) {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 ) {
            return new WP_Error( 'calendar_auth_required', 'Sign in to view your calendar.', array( 'status' => 401 ) );
        }
        if ( ! class_exists( 'IARF_Cal_Database' ) || ! class_exists( 'IARF_Cal_Helpers' ) ) {
            return new WP_Error( 'calendar_unavailable', 'The Network Events module is unavailable.', array( 'status' => 503 ) );
        }

        $range = $this->normalize_range( $from, $to );
        if ( is_wp_error( $range ) ) return $range;

        $group_ids = $this->group_ids( $user_id );
        $saved_ids = self::saved_event_ids( $user_id );
        $courses = $this->courses_for_user( $user_id );
        $course_ids = array_map( 'intval', array_keys( $courses ) );

        $meetings = $this->meeting_rows( $user_id, $group_ids, $range );
        $personal_meetings = $this->personal_meeting_rows( $user_id, $range );
        $syllabus = $this->syllabus_rows( $course_ids, $range );
        $personal_events = $this->personal_event_rows( $user_id, $range );
        $task_deadlines = $this->task_deadline_rows( $user_id, $range );
        $linked_event_ids = array_values( array_unique( array_filter( array_merge(
            array_map( static function( $row ) { return (int) ( $row->calendar_event_id ?? 0 ); }, $meetings ),
            array_map( static function( $row ) { return (int) ( $row->calendar_event_id ?? 0 ); }, $syllabus )
        ) ) ) );

        $events = $this->event_rows(
            $group_ids,
            $saved_ids,
            $course_ids,
            $linked_event_ids,
            $range
        );

        $items = array();
        $source_event_keys = array();
        foreach ( $events as $event ) {
            if ( ! IARF_Cal_Database::user_can_view_event( $event, $user_id ) ) continue;
            $item = $this->calendar_event_item( $event, in_array( (int) $event->id, $saved_ids, true ) );
            $items[ $item['id'] ] = $item;
            $source_type = sanitize_key( (string) ( $event->source_type ?? '' ) );
            if ( $source_type && ! empty( $event->source_id ) ) {
                $source_event_keys[
                    $source_type . ':' . (int) $event->source_id . ':' . (int) ( $event->source_sub_id ?? 0 )
                ] = $item['id'];
            }
        }

        foreach ( $meetings as $meeting ) {
            $event_key = ! empty( $meeting->calendar_event_id ) ? 'event:' . (int) $meeting->calendar_event_id : '';
            if ( ! $event_key ) {
                $event_key = (string) ( $source_event_keys[
                    'iarf_meeting:' . (int) $meeting->id . ':' . (int) $meeting->group_id
                ] ?? '' );
            }
            $source = $this->meeting_source( $meeting );
            if ( $event_key && isset( $items[ $event_key ] ) ) {
                $items[ $event_key ] = $this->merge_source( $items[ $event_key ], $source, 'meeting' );
                $items[ $event_key ]['meeting_id'] = (int) $meeting->id;
                // The meeting's replies come first where an item stands for both a meeting and an event.
                $items[ $event_key ]['attendance'] = array( 'kind' => 'meeting', 'id' => (int) $meeting->id );
                $items[ $event_key ]['group_id'] = (int) $meeting->group_id;
                $items[ $event_key ]['action_url'] = $source['url'];
                continue;
            }
            $item = $this->meeting_item( $meeting );
            $items[ $item['id'] ] = $item;
        }

        foreach ( $personal_meetings as $meeting ) {
            $item = $this->personal_meeting_item( $meeting );
            $items[ $item['id'] ] = $item;
        }

        foreach ( $syllabus as $session ) {
            $event_key = ! empty( $session->calendar_event_id ) ? 'event:' . (int) $session->calendar_event_id : '';
            if ( ! $event_key ) {
                $event_key = (string) ( $source_event_keys[
                    'iarf_lms:' . (int) $session->course_id . ':' . (int) $session->id
                ] ?? '' );
            }
            $source = $this->course_source( $session );
            if ( $event_key && isset( $items[ $event_key ] ) ) {
                $items[ $event_key ] = $this->merge_source( $items[ $event_key ], $source, 'course' );
                $items[ $event_key ]['course_id'] = (int) $session->course_id;
                $items[ $event_key ]['syllabus_id'] = (int) $session->id;
                $items[ $event_key ]['course_reminder_sent'] = ! empty( $session->reminder_sent );
                $items[ $event_key ]['action_url'] = $source['url'];
                continue;
            }
            $item = $this->syllabus_item( $session );
            $items[ $item['id'] ] = $item;
        }

        foreach ( $personal_events as $personal_event ) {
            $item = $this->personal_event_item( $personal_event );
            if ( $item ) $items[ $item['id'] ] = $item;
        }

        foreach ( $task_deadlines as $task_deadline ) {
            $item = $this->task_deadline_item( $task_deadline );
            if ( $item ) $items[ $item['id'] ] = $item;
        }

        foreach ( $items as &$item ) {
            // A list shows a short text. A calendar feed or export carries all of it.
            if ( ! $full_text ) $item['description'] = $this->list_text( $item['description'] ?? '' );
            $item['ics_uid'] = $this->ics_uid( $item );
            $item['google_calendar_url'] = $this->google_calendar_url( $item );
        }
        unset( $item );

        $items = array_values( $items );
        usort( $items, static function( $left, $right ) {
            $date_order = strcmp( (string) ( $left['start'] ?? '' ), (string) ( $right['start'] ?? '' ) );
            return 0 !== $date_order ? $date_order : strcasecmp( (string) $left['title'], (string) $right['title'] );
        } );

        $conflicts = $this->annotate_conflicts( $items );
        $preferences = ( new IARF_Personal_Calendar_Preferences_Service() )->get_preferences( $user_id );
        $items = ( new IARF_Personal_Calendar_Reminder_Service() )->decorate_items( $user_id, $items );
        $task_capabilities = class_exists( 'IARF_Personal_Calendar_Task_Provider_Registry' )
            ? IARF_Personal_Calendar_Task_Provider_Registry::capabilities()
            : array(
                'available' => false,
                'providers' => array(),
                'labels'    => array(),
                'source'    => 'registered_provider',
                'reason'    => 'Task deadline provider registry is unavailable.',
            );

        $counts = array(
            'total'       => count( $items ),
            'group_event' => 0,
            'meeting'     => 0,
            'course'      => 0,
            'personal'    => 0,
            'task'        => 0,
            'saved'       => 0,
        );
        foreach ( $items as $item ) {
            foreach ( array( 'group_event', 'meeting', 'course', 'personal', 'task' ) as $source_type ) {
                if ( in_array( $source_type, (array) $item['sources'], true ) ) $counts[ $source_type ]++;
            }
            if ( ! empty( $item['saved'] ) ) $counts['saved']++;
        }

        return array(
            'items' => $items,
            'meta'  => array(
                'from'            => $range['from_iso'],
                'to'              => $range['to_iso'],
                'timezone'        => (string) ( $preferences['timezone'] ?: ( wp_timezone_string() ?: 'UTC' ) ),
                'preferences'     => $preferences,
                'counts'          => $counts,
                'conflicts'       => $conflicts,
                'saved_event_ids' => $saved_ids,
                'task_deadlines'  => $task_capabilities,
                'capabilities'    => array( 'task_deadlines' => $task_capabilities ),
                'filters'         => array(
                    'sources' => array_values( array_filter( array( 'group_event', 'meeting', 'course', 'personal', 'task' ), static function( $source ) use ( $counts ) {
                        return ! empty( $counts[ $source ] );
                    } ) ),
                ),
                'deduplication'   => 'calendar_event_id_or_source_reference',
                'notification_deduplication' => 'canonical_source_start_lead_channel',
                'notification_semantics' => array(
                    'announcements' => 'Group-event and meeting publication announcements remain separate from pre-start reminders.',
                    'timed_reminders' => 'Equivalent Events, LMS, and personal-calendar reminders share one per-channel delivery identity.',
                ),
            ),
        );
    }

    /**
     * Build a bounded iCalendar download from the actor's current projection.
     */
    public function export_calendar( $user_id, array $item_ids, $from = '', $to = '' ) {
        $item_ids = array_values( array_unique( array_filter( array_map(
            static function( $item_id ) {
                $item_id = sanitize_text_field( (string) $item_id );
                return preg_match( '#' . self::EXPORT_ITEM_ID_PATTERN . '#', $item_id ) ? $item_id : '';
            },
            $item_ids
        ) ) ) );
        if ( empty( $item_ids ) ) {
            return new WP_Error( 'calendar_export_empty', 'Select at least one calendar item.', array( 'status' => 400 ) );
        }
        if ( count( $item_ids ) > self::MAX_EXPORT_ITEMS ) {
            return new WP_Error(
                'calendar_export_too_large',
                'Select fewer calendar items.',
                array( 'status' => 400, 'maximum' => self::MAX_EXPORT_ITEMS )
            );
        }

        $calendar = $this->get_calendar( $user_id, $from, $to, true );
        if ( is_wp_error( $calendar ) ) return $calendar;

        $wanted = array_fill_keys( $item_ids, true );
        $items = array_values( array_filter(
            (array) ( $calendar['items'] ?? array() ),
            static function( $item ) use ( $wanted ) {
                return isset( $wanted[ (string) ( $item['id'] ?? '' ) ] );
            }
        ) );
        if ( count( $items ) !== count( $wanted ) ) {
            return new WP_Error(
                'calendar_export_item_unavailable',
                'One or more selected items are no longer available in this date range.',
                array( 'status' => 409 )
            );
        }
        foreach ( $items as $item ) {
            if ( empty( $item['start'] ) ) {
                return new WP_Error(
                    'calendar_export_item_undated',
                    'Undated calendar items cannot be exported until a date is set.',
                    array( 'status' => 409 )
                );
            }
        }

        return array(
            'filename' => 'iarf-network-calendar-' . gmdate( 'Y-m-d' ) . '.ics',
            'mime_type' => 'text/calendar; charset=utf-8',
            'content' => $this->calendar_to_ics( $items, $this->calendar_name( $user_id ) ),
            'count' => count( $items ),
        );
    }

    /**
     * Return the current actor's revocable private subscription state.
     */
    public function feed_status( $user_id ) {
        $user_id = absint( $user_id );
        $state = $this->feed_state( $user_id );
        if ( ! $state ) {
            return array(
                'active' => false,
                'feed_url' => '',
                'webcal_url' => '',
                'created_at' => '',
            );
        }

        $url = $this->feed_url( $user_id, $state['version'] );
        return array(
            'active' => true,
            'feed_url' => $url,
            'webcal_url' => preg_replace( '#^https?://#i', 'webcal://', $url ),
            'created_at' => (string) ( $state['created_at'] ?? '' ),
        );
    }

    /**
     * Idempotently activate a subscription link.
     */
    public function activate_feed( $user_id ) {
        $user_id = absint( $user_id );
        if ( $user_id <= 0 ) {
            return new WP_Error( 'calendar_auth_required', 'Sign in to create a calendar sync link.', array( 'status' => 401 ) );
        }

        if ( ! $this->feed_state( $user_id ) ) {
            try {
                $version = bin2hex( random_bytes( 12 ) );
            } catch ( Exception $error ) {
                return new WP_Error( 'calendar_feed_unavailable', 'A secure calendar link could not be created.', array( 'status' => 503 ) );
            }
            $existing = get_user_meta( $user_id, self::FEED_META_KEY, true );
            if ( '' !== $existing && null === $this->feed_state( $user_id ) ) {
                delete_user_meta( $user_id, self::FEED_META_KEY );
            }
            add_user_meta( $user_id, self::FEED_META_KEY, array(
                'version' => $version,
                'created_at' => gmdate( DATE_ATOM ),
            ), true );
            if ( ! $this->feed_state( $user_id ) ) {
                return new WP_Error( 'calendar_feed_unavailable', 'A secure calendar link could not be created.', array( 'status' => 503 ) );
            }
        }

        return $this->feed_status( $user_id );
    }

    public function revoke_feed( $user_id ) {
        delete_user_meta( absint( $user_id ), self::FEED_META_KEY );
        return array(
            'active' => false,
            'feed_url' => '',
            'webcal_url' => '',
            'created_at' => '',
        );
    }

    /**
     * Resolve a token-authenticated feed without changing the WordPress actor.
     */
    public function feed_calendar( $user_id, $token ) {
        $user_id = absint( $user_id );
        if ( ! $this->validate_feed_token( $user_id, $token ) ) {
            return new WP_Error( 'calendar_feed_not_found', 'Calendar feed not found.', array( 'status' => 404 ) );
        }
        if ( function_exists( 'iarf_user_is_approved' ) && ! iarf_user_is_approved( $user_id ) ) {
            return new WP_Error( 'calendar_feed_not_found', 'Calendar feed not found.', array( 'status' => 404 ) );
        }

        $now = time();
        $calendar = $this->get_calendar(
            $user_id,
            gmdate( DATE_ATOM, $now - ( 30 * DAY_IN_SECONDS ) ),
            gmdate( DATE_ATOM, $now + ( 500 * DAY_IN_SECONDS ) ),
            true
        );
        if ( is_wp_error( $calendar ) ) return $calendar;

        return array(
            'filename' => 'iarf-network-calendar.ics',
            'content' => $this->calendar_to_ics(
                (array) ( $calendar['items'] ?? array() ),
                $this->calendar_name( $user_id ),
                true
            ),
        );
    }

    public function save_event( $user_id, $event_id ) {
        $user_id = (int) $user_id;
        $event_id = (int) $event_id;
        if ( $user_id <= 0 || $event_id <= 0 ) {
            return new WP_Error( 'calendar_event_invalid', 'A valid event is required.', array( 'status' => 400 ) );
        }
        if ( ! class_exists( 'IARF_Cal_Database' ) ) {
            return new WP_Error( 'calendar_unavailable', 'The Network Events module is unavailable.', array( 'status' => 503 ) );
        }

        $event = IARF_Cal_Database::get_event( $event_id );
        if ( ! $event || ! IARF_Cal_Database::current_user_can_view_event( $event ) ) {
            return new WP_Error( 'calendar_event_not_found', 'The event was not found.', array( 'status' => 404 ) );
        }

        $ids = self::saved_event_ids( $user_id );
        if ( ! in_array( $event_id, $ids, true ) ) {
            if ( count( $ids ) >= self::MAX_SAVED_EVENTS ) {
                return new WP_Error(
                    'calendar_saved_limit',
                    'Remove a saved event before adding another.',
                    array( 'status' => 409, 'maximum' => self::MAX_SAVED_EVENTS )
                );
            }
            $ids[] = $event_id;
            update_user_meta( $user_id, self::SAVED_META_KEY, array_values( $ids ) );
        }

        return array( 'saved' => true, 'event_id' => $event_id, 'saved_event_ids' => $ids );
    }

    public function unsave_event( $user_id, $event_id ) {
        $user_id = (int) $user_id;
        $event_id = (int) $event_id;
        if ( $user_id <= 0 || $event_id <= 0 ) {
            return new WP_Error( 'calendar_event_invalid', 'A valid event is required.', array( 'status' => 400 ) );
        }

        $ids = array_values( array_diff( self::saved_event_ids( $user_id ), array( $event_id ) ) );
        if ( $ids ) {
            update_user_meta( $user_id, self::SAVED_META_KEY, $ids );
        } else {
            delete_user_meta( $user_id, self::SAVED_META_KEY );
        }
        return array( 'saved' => false, 'event_id' => $event_id, 'saved_event_ids' => $ids );
    }

    public static function saved_event_ids( $user_id ) {
        $ids = array_values( array_unique( array_filter( array_map(
            'absint',
            (array) get_user_meta( (int) $user_id, self::SAVED_META_KEY, true )
        ) ) ) );
        return array_slice( $ids, 0, self::MAX_SAVED_EVENTS );
    }

    private function feed_state( $user_id ) {
        $state = get_user_meta( absint( $user_id ), self::FEED_META_KEY, true );
        if (
            ! is_array( $state )
            || ! preg_match( '/^[a-f0-9]{24}$/', (string) ( $state['version'] ?? '' ) )
        ) {
            return null;
        }
        return $state;
    }

    private function feed_url( $user_id, $version ) {
        $token = (string) $version . '.' . hash_hmac(
            'sha256',
            absint( $user_id ) . ':' . (string) $version,
            wp_salt( 'auth' )
        );
        return rest_url(
            'iarf/v1/calendar/feed/' . absint( $user_id ) . '/' . rawurlencode( $token ) . '.ics'
        );
    }

    private function validate_feed_token( $user_id, $token ) {
        $state = $this->feed_state( $user_id );
        if ( ! $state ) return false;

        $version = (string) $state['version'];
        $expected = $version . '.' . hash_hmac(
            'sha256',
            absint( $user_id ) . ':' . $version,
            wp_salt( 'auth' )
        );
        return hash_equals( $expected, (string) $token );
    }

    private function calendar_name( $user_id ) {
        $user = get_userdata( absint( $user_id ) );
        $brand = $this->calendar_identity_name();
        $name = $user && ! empty( $user->display_name )
            ? wp_strip_all_tags( (string) $user->display_name ) . ' — ' . $brand
            : $brand . ' Calendar';
        return $name;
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

    private function ics_uid( array $item ) {
        $key = preg_replace( '/[^a-z0-9.-]/i', '-', (string) ( $item['id'] ?? 'event' ) );
        $key = strtolower( trim( $key, '-' ) );
        return ( '' !== $key ? $key : 'event' ) . '@' . $this->calendar_ics_uid_domain();
    }

    private function google_calendar_url( array $item ) {
        if ( ! empty( $item['external_hidden'] ) ) return '';
        $dates = $this->google_calendar_dates( $item );
        if ( '' === $dates ) return '';

        $title = (string) ( $item['title'] ?? 'Event' );
        $description = trim( (string) ( $item['description'] ?? '' ) );
        $url = esc_url_raw( (string) ( $item['action_url'] ?? $item['url'] ?? '' ) );
        $external_title = (string) ( $item['external_title'] ?? '' );
        if ( '' !== $external_title ) {
            // A Google calendar link sends its contents to Google: the neutral
            // title only, with no description and no link to the record.
            $title = $external_title;
            $description = '';
            $url = '';
        }
        if ( $url ) $description = trim( $description . "\n\n" . $url );

        return add_query_arg(
            array_filter( array(
                'action' => 'TEMPLATE',
                'text' => $title,
                'dates' => $dates,
                'details' => $description,
                'location' => (string) ( $item['location'] ?? '' ),
                'ctz' => ! empty( $item['allDay'] ) ? '' : (string) ( $item['timezone'] ?? 'UTC' ),
            ), static function( $value ) { return '' !== $value; } ),
            'https://calendar.google.com/calendar/render'
        );
    }

    private function google_calendar_dates( array $item ) {
        $start = (string) ( $item['start'] ?? '' );
        $end = (string) ( $item['end'] ?? '' );
        if ( '' === $start ) return '';

        if ( ! empty( $item['allDay'] ) ) {
            $start_value = preg_replace( '/[^0-9]/', '', substr( $start, 0, 10 ) );
            $end_value = preg_replace( '/[^0-9]/', '', substr( $end ?: $start, 0, 10 ) );
            if ( $end_value === $start_value ) {
                $end_value = gmdate( 'Ymd', strtotime( $start_value . ' +1 day' ) );
            }
            return $start_value . '/' . $end_value;
        }

        try {
            $utc = new DateTimeZone( 'UTC' );
            $start_date = ( new DateTimeImmutable( $start ) )->setTimezone( $utc );
            $end_date = $end
                ? ( new DateTimeImmutable( $end ) )->setTimezone( $utc )
                : $start_date->modify( '+1 hour' );
            return $start_date->format( 'Ymd\THis\Z' ) . '/' . $end_date->format( 'Ymd\THis\Z' );
        } catch ( Exception $error ) {
            return '';
        }
    }

    private function calendar_to_ics( array $items, $name, $subscription = false ) {
        $envelope = array(
            'PRODID:-//' . $this->calendar_identity_name() . '//Calendar//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . IARF_ICS_Writer::text( (string) $name ),
            'X-WR-TIMEZONE:UTC',
        );
        if ( $subscription ) {
            $envelope[] = 'REFRESH-INTERVAL;VALUE=DURATION:PT6H';
            $envelope[] = 'X-PUBLISHED-TTL:PT6H';
        }

        $stamp  = gmdate( 'Ymd\THis\Z' );
        $events = array();
        foreach ( $items as $item ) {
            // Every ICS here leaves the site (subscription feed or download).
            if ( ! empty( $item['external_hidden'] ) ) continue;
            $start = (string) ( $item['start'] ?? '' );
            if ( '' === $start ) continue;

            if ( ! empty( $item['allDay'] ) ) {
                $start_value = preg_replace( '/[^0-9]/', '', substr( $start, 0, 10 ) );
                $end = (string) ( $item['end'] ?? $start );
                $end_value = preg_replace( '/[^0-9]/', '', substr( $end, 0, 10 ) );
                if ( $end_value === $start_value ) {
                    $end_value = gmdate( 'Ymd', strtotime( $start_value . ' +1 day' ) );
                }
                $dates = array( 'all_day' => true, 'start' => $start_value, 'end' => $end_value );
            } else {
                try {
                    $utc = new DateTimeZone( 'UTC' );
                    $start_date = ( new DateTimeImmutable( $start ) )->setTimezone( $utc );
                    $end_value = (string) ( $item['end'] ?? '' );
                    $end_date = $end_value
                        ? ( new DateTimeImmutable( $end_value ) )->setTimezone( $utc )
                        : $start_date->modify( '+1 hour' );
                } catch ( Exception $error ) {
                    // A date that cannot be read leaves the event out of the file.
                    continue;
                }
                $dates = array(
                    'all_day' => false,
                    'start'   => $start_date->format( 'Ymd\THis\Z' ),
                    'end'     => $end_date->format( 'Ymd\THis\Z' ),
                );
            }

            $external_title = (string) ( $item['external_title'] ?? '' );
            $description = null;
            $location = null;
            $url = null;
            if ( '' === $external_title ) {
                $text = trim( (string) ( $item['description'] ?? '' ) );
                $event_url = esc_url_raw( (string) ( $item['action_url'] ?? $item['url'] ?? '' ) );
                if ( $event_url ) $text = trim( $text . "\n\n" . $event_url );
                $description = '' !== $text ? $text : null;
                if ( ! empty( $item['location'] ) ) {
                    $location = html_entity_decode( (string) $item['location'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
                }
                $url = $event_url ? str_replace( array( "\r", "\n" ), '', $event_url ) : null;
            }

            $events[] = array(
                'uid'         => (string) ( $item['ics_uid'] ?? $this->ics_uid( $item ) ),
                'stamp'       => $stamp,
                'sequence'    => 0,
                'all_day'     => $dates['all_day'],
                'start'       => $dates['start'],
                'end'         => $dates['end'],
                'summary'     => '' !== $external_title ? $external_title : (string) ( $item['title'] ?? 'Event' ),
                'description' => $description,
                'location'    => $location,
                'url'         => $url,
                'categories'  => ! empty( $item['category'] ) ? (string) $item['category'] : null,
                'status'      => 'CONFIRMED',
                'transp'      => $this->is_task_item( $item ) ? 'TRANSPARENT' : 'OPAQUE',
            );
        }

        return IARF_ICS_Writer::calendar( $envelope, $events );
    }

    /** A deadline from a task provider is not an appointment: it never overlaps and never blocks time in other calendars. */
    private function is_task_item( array $item ) {
        return in_array( 'task', (array) ( $item['sources'] ?? array() ), true );
    }

    /** The short text a list shows. */
    private function list_text( $text ) {
        return wp_trim_words( (string) $text, 36, '…' );
    }


    private function normalize_range( $from, $to ) {
        try {
            $utc = new DateTimeZone( 'UTC' );
            $now = new DateTimeImmutable( 'now', $utc );
            $from_date = $from ? new DateTimeImmutable( (string) $from ) : $now->modify( '-90 days' );
            $to_date = $to ? new DateTimeImmutable( (string) $to ) : $now->modify( '+365 days' );
            $from_date = $from_date->setTimezone( $utc );
            $to_date = $to_date->setTimezone( $utc );
        } catch ( Exception $error ) {
            return new WP_Error( 'calendar_range_invalid', 'Use valid RFC3339 dates for from and to.', array( 'status' => 400 ) );
        }

        if ( $to_date <= $from_date ) {
            return new WP_Error( 'calendar_range_invalid', 'The calendar end must be after its start.', array( 'status' => 400 ) );
        }
        $days = (int) ceil( ( $to_date->getTimestamp() - $from_date->getTimestamp() ) / DAY_IN_SECONDS );
        if ( $days > self::MAX_RANGE_DAYS ) {
            return new WP_Error(
                'calendar_range_too_large',
                'The requested calendar range is too large.',
                array( 'status' => 400, 'maximum_days' => self::MAX_RANGE_DAYS )
            );
        }

        return array(
            'from_mysql' => $from_date->format( 'Y-m-d H:i:s' ),
            'to_mysql'   => $to_date->format( 'Y-m-d H:i:s' ),
            'from_iso'   => $from_date->format( DATE_ATOM ),
            'to_iso'     => $to_date->format( DATE_ATOM ),
        );
    }

    private function group_ids( $user_id ) {
        if ( ! function_exists( 'groups_get_user_groups' ) ) return array();
        $result = groups_get_user_groups( (int) $user_id );
        return array_values( array_unique( array_filter( array_map( 'absint', (array) ( $result['groups'] ?? array() ) ) ) ) );
    }

    private function courses_for_user( $user_id ) {
        return class_exists( 'IARF_LMS_Access_Policy' )
            ? IARF_LMS_Access_Policy::calendar_courses_for_user( $user_id )
            : array();
    }

    private function meeting_rows( $user_id, array $group_ids, array $range ) {
        if ( ! class_exists( 'IARF_Meetings_Service' ) ) return array();
        if ( method_exists( 'IARF_Meetings_Service', 'calendar_rows_for_user' ) ) {
            return IARF_Meetings_Service::calendar_rows_for_user(
                $user_id,
                $group_ids,
                $range['from_mysql'],
                $range['to_mysql']
            );
        }
        return IARF_Meetings_Service::calendar_rows_for_groups(
            $group_ids,
            $range['from_mysql'],
            $range['to_mysql']
        );
    }

    private function syllabus_rows( array $course_ids, array $range ) {
        return class_exists( 'IARF_Course_Service' )
            ? IARF_Course_Service::calendar_rows_for_courses(
                $course_ids,
                $range['from_mysql'],
                $range['to_mysql']
            )
            : array();
    }

    private function event_rows(
        array $group_ids,
        array $saved_ids,
        array $course_ids,
        array $linked_event_ids,
        array $range
    ) {
        if ( ! class_exists( 'IARF_Events_Repository' ) ) return array();
        return IARF_Events_Repository::personal_event_rows(
            $group_ids,
            $saved_ids,
            $course_ids,
            $linked_event_ids,
            $range['from_mysql'],
            $range['to_mysql'],
        );
    }

    private function personal_event_rows( $user_id, array $range ) {
        if ( ! class_exists( 'IARF_Personal_Calendar_Event_Service' ) ) return array();
        $service = new IARF_Personal_Calendar_Event_Service();
        if ( ! method_exists( $service, 'list_for_range' ) ) return array();
        $rows = $service->list_for_range( absint( $user_id ), $range['from_mysql'], $range['to_mysql'] );
        return is_wp_error( $rows ) || ! is_array( $rows ) ? array() : $rows;
    }

    private function personal_meeting_rows( $user_id, array $range ) {
        if ( ! class_exists( 'IARF_Personal_Meetings_Service' ) ) return array();
        return IARF_Personal_Meetings_Service::calendar_rows_for_user(
            absint( $user_id ),
            $range['from_mysql'],
            $range['to_mysql']
        );
    }

    private function task_deadline_rows( $user_id, array $range ) {
        if ( ! class_exists( 'IARF_Personal_Calendar_Task_Provider_Registry' ) ) return array();
        return IARF_Personal_Calendar_Task_Provider_Registry::list_for_range(
            absint( $user_id ),
            $range['from_mysql'],
            $range['to_mysql']
        );
    }

    private function personal_event_item( $event ) {
        $event = (array) $event;
        $id = absint( $event['id'] ?? 0 );
        if ( $id <= 0 ) return null;
        $all_day = ! empty( $event['all_day'] );
        $timezone = sanitize_text_field( (string) ( $event['timezone'] ?? 'UTC' ) ) ?: 'UTC';
        $start = $this->private_event_time( $event, 'starts_at', 'start_date', $timezone, $all_day );
        $end = $this->private_event_time( $event, 'ends_at', 'end_date', $timezone, $all_day );
        if ( ! $start ) return null;
        if ( ! $end ) {
            if ( $all_day ) {
                try {
                    $end = ( new DateTimeImmutable( $start, new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
                } catch ( Exception $error ) {
                    $end = $start;
                }
            } else {
                $end = gmdate( 'Y-m-d\\TH:i:s\\Z', strtotime( $start ) + HOUR_IN_SECONDS );
            }
        }
        return array(
            'id'              => 'personal:' . $id,
            'attendance'      => null,
            'event_id'        => 0,
            'meeting_id'      => 0,
            'course_id'       => 0,
            'personal_event_id' => $id,
            'revision'        => max( 1, (int) ( $event['revision'] ?? 1 ) ),
            'title'           => html_entity_decode( (string) ( $event['title'] ?? '' ), ENT_QUOTES, 'UTF-8' ),
            'description'     => iarf_plain_text_lines( $event['description'] ?? '' ),
            'start'           => $start,
            'end'             => $end,
            'allDay'          => $all_day,
            'timezone'        => $timezone,
            'url'             => '',
            'action_url'      => '',
            'location'        => sanitize_text_field( (string) ( $event['location'] ?? '' ) ),
            'category'        => 'Personal',
            'saved'           => false,
            'sources'         => array( 'personal' ),
            'source_refs'     => array( array(
                'type'  => 'personal',
                'id'    => $id,
                'label' => 'Personal event',
                'url'   => '',
            ) ),
            'owner_actions'   => array(
                'can_edit'   => true,
                'can_delete' => true,
                'revision'   => max( 1, (int) ( $event['revision'] ?? 1 ) ),
            ),
            'reminder_supported' => true,
        );
    }

    private function task_deadline_item( $deadline ) {
        $deadline = (array) $deadline;
        $id = (string) ( $deadline['id'] ?? '' );
        if ( ! preg_match( '/^task:[a-z0-9][a-z0-9_-]{0,47}:[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/', $id ) ) return null;
        $due = (string) ( $deadline['due_at'] ?? '' );
        if ( ! $due ) return null;
        $all_day = ! empty( $deadline['all_day'] );
        if ( $all_day ) {
            $start = (string) ( $deadline['due_date'] ?? substr( $due, 0, 10 ) );
            try {
                $end = ( new DateTimeImmutable( $start . ' 00:00:00', new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' );
            } catch ( Exception $error ) {
                return null;
            }
        } else {
            $start = $due;
            try {
                $end = ( new DateTimeImmutable( $due, new DateTimeZone( 'UTC' ) ) )->modify( '+1 hour' )->format( 'Y-m-d\\TH:i:s\\Z' );
            } catch ( Exception $error ) {
                return null;
            }
        }
        $provider = sanitize_key( (string) ( $deadline['provider'] ?? '' ) );
        $external_id = (string) ( $deadline['external_id'] ?? '' );
        return array(
            'id'                 => $id,
            'attendance'         => null,
            'event_id'           => 0,
            'meeting_id'         => 0,
            'course_id'          => 0,
            'title'              => html_entity_decode( (string) ( $deadline['title'] ?? 'Task deadline' ), ENT_QUOTES, 'UTF-8' ),
            'description'        => iarf_plain_text_lines( $deadline['description'] ?? '' ),
            'start'              => $start,
            'end'                => $end,
            'allDay'             => $all_day,
            'timezone'           => (string) ( $deadline['timezone'] ?? 'UTC' ),
            'url'                => esc_url_raw( (string) ( $deadline['action_url'] ?? '' ) ),
            'action_url'         => esc_url_raw( (string) ( $deadline['action_url'] ?? '' ) ),
            'location'           => '',
            'category'           => 'Task deadline',
            'saved'              => false,
            'sources'            => array( 'task' ),
            'source_refs'        => array( array(
                'type' => 'task',
                'id' => $external_id,
                'label' => $provider ? $provider . ' task' : 'Task deadline',
                'url' => esc_url_raw( (string) ( $deadline['action_url'] ?? '' ) ),
            ) ),
            'task_provider'      => $provider,
            'task_external_id'   => $external_id,
            'task_status'        => sanitize_key( (string) ( $deadline['status'] ?? '' ) ),
            'external_title'     => sanitize_text_field( (string) ( $deadline['external_title'] ?? '' ) ),
            'external_hidden'    => ! empty( $deadline['external_hidden'] ),
            'reminder_supported' => false,
        );
    }

    private function private_event_time( array $event, $instant_key, $date_key, $timezone, $all_day ) {
        $value = (string) ( $event[ $instant_key ] ?? $event[ $date_key ] ?? '' );
        if ( '' === $value ) return null;
        try {
            if ( $all_day ) return substr( $value, 0, 10 );
            $zone = new DateTimeZone( $timezone ?: 'UTC' );
            $date = preg_match( '/(?:Z|[+-]\\d{2}:?\\d{2})$/i', $value )
                ? new DateTimeImmutable( $value )
                : new DateTimeImmutable( $value, $zone );
            return $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\\TH:i:s\\Z' );
        } catch ( Exception $error ) {
            return null;
        }
    }

    private function calendar_event_item( $event, $saved ) {
        $all_day = ! empty( $event->all_day );
        $event_timezone = (string) ( $event->event_timezone ?: 'UTC' );
        $start = $this->mysql_utc( $event->start_date, $all_day, false, $event_timezone );
        $end = $this->mysql_utc( $event->end_date ?: $event->start_date, $all_day, $all_day, $event_timezone );
        $event_url = IARF_Cal_Helpers::get_event_url( $event );
        $sources = array( 'calendar_event' );
        $refs = array(
            array(
                'type' => 'calendar_event',
                'id'   => (int) $event->id,
                'label'=> 'Event',
                'url'  => $event_url,
            ),
        );
        if ( ! empty( $event->working_group_id ) ) {
            $sources[] = 'group_event';
            $refs[] = array(
                'type' => 'group_event',
                'id' => (int) $event->working_group_id,
                'label' => 'Group event',
                'url' => $event_url,
            );
        }
        if ( 'iarf_lms' === (string) ( $event->source_type ?? '' ) ) $sources[] = 'course';

        $attendance = class_exists( 'IARF_Attendance_Replies' ) ? IARF_Attendance_Replies::gathering_of_event( $event ) : null;

        return array(
            'id'            => 'event:' . (int) $event->id,
            'attendance'    => $attendance,
            'event_id'      => (int) $event->id,
            'title'         => html_entity_decode( (string) $event->title, ENT_QUOTES, 'UTF-8' ),
            'description'   => iarf_plain_text_lines( $event->description ),
            'start'         => $start,
            'end'           => $end,
            'allDay'        => $all_day,
            'timezone'      => $event_timezone,
            'url'           => $event_url,
            'action_url'    => $event_url,
            'location'      => (string) ( $event->location_detail ?: '' ),
            'category'      => (string) ( $event->category_name ?? 'Uncategorized' ),
            'group_id'      => (int) ( $event->working_group_id ?? 0 ),
            'course_id'     => 'iarf_lms' === (string) ( $event->source_type ?? '' ) ? (int) $event->source_id : 0,
            'source_type'   => sanitize_key( (string) ( $event->source_type ?? '' ) ),
            'source_id'     => (int) ( $event->source_id ?? 0 ),
            'source_sub_id' => (int) ( $event->source_sub_id ?? 0 ),
            'saved'         => (bool) $saved,
            'sources'       => array_values( array_unique( $sources ) ),
            'source_refs'   => $refs,
        );
    }

    private function meeting_item( $meeting ) {
        $source = $this->meeting_source( $meeting );
        $start = $this->mysql_utc( $meeting->start_at );
        $end_date = gmdate(
            'Y-m-d H:i:s',
            strtotime( $meeting->start_at . ' UTC' ) + max( 1, (int) $meeting->duration_minutes ) * MINUTE_IN_SECONDS
        );
        return array(
            'id'          => 'meeting:' . (int) $meeting->id,
            'attendance'  => array( 'kind' => 'meeting', 'id' => (int) $meeting->id ),
            'event_id'    => 0,
            'meeting_id'  => (int) $meeting->id,
            'group_id'    => (int) $meeting->group_id,
            'course_id'   => 0,
            'title'       => html_entity_decode( (string) $meeting->title, ENT_QUOTES, 'UTF-8' ),
            'description' => iarf_plain_text_lines( $meeting->description ),
            'start'       => $start,
            'end'         => $this->mysql_utc( $end_date ),
            'allDay'      => false,
            'timezone'    => (string) ( $meeting->timezone ?: 'UTC' ),
            'url'         => $source['url'],
            'action_url'  => $source['url'],
            'location'    => '',
            'category'    => 'Group meeting',
            'saved'       => false,
            'sources'     => array( 'meeting' ),
            'source_refs' => array( $source ),
        );
    }

    private function personal_meeting_item( $meeting ) {
        $source = $this->personal_meeting_source( $meeting );
        $end_date = gmdate( 'Y-m-d H:i:s', strtotime( $meeting->start_at . ' UTC' ) + max( 1, (int) $meeting->duration_minutes ) * MINUTE_IN_SECONDS );
        return array(
            'id'          => 'personal-meeting:' . (int) $meeting->id,
            'attendance'  => array( 'kind' => 'private_meeting', 'id' => (int) $meeting->id ),
            'event_id'    => 0,
            'meeting_id'  => (int) $meeting->id,
            'group_id'    => 0,
            'course_id'   => 0,
            'title'       => html_entity_decode( (string) $meeting->title, ENT_QUOTES, 'UTF-8' ),
            'description' => iarf_plain_text_lines( $meeting->description ),
            'start'       => $this->mysql_utc( $meeting->start_at ),
            'end'         => $this->mysql_utc( $end_date ),
            'allDay'      => false,
            'timezone'    => (string) ( $meeting->timezone ?: 'UTC' ),
            'url'         => $source['url'],
            'action_url'  => $source['url'],
            'location'    => '',
            'category'    => 'Private meeting',
            'saved'       => false,
            'reminder_supported' => true,
            'sources'     => array( 'meeting' ),
            'source_refs' => array( $source ),
        );
    }

    private function syllabus_item( $session ) {
        $source = $this->course_source( $session );
        $end_date = gmdate(
            'Y-m-d H:i:s',
            strtotime( $session->start_date . ' UTC' ) + max( 1, (int) $session->duration_minutes ) * MINUTE_IN_SECONDS
        );
        return array(
            'id'          => 'course:' . (int) $session->id,
            'attendance'  => null,
            'event_id'    => 0,
            'meeting_id'  => 0,
            'group_id'    => 0,
            'course_id'   => (int) $session->course_id,
            'syllabus_id' => (int) $session->id,
            'course_reminder_sent' => ! empty( $session->reminder_sent ),
            'title'       => html_entity_decode( (string) $session->course_title . ': ' . (string) $session->title, ENT_QUOTES, 'UTF-8' ),
            'description' => iarf_plain_text_lines( $session->description ),
            'start'       => $this->mysql_utc( $session->start_date ),
            'end'         => $this->mysql_utc( $end_date ),
            'allDay'      => false,
            'timezone'    => (string) ( $session->course_timezone ?: 'UTC' ),
            'url'         => $source['url'],
            'action_url'  => $source['url'],
            'location'    => '',
            'category'    => 'Course',
            'saved'       => false,
            'sources'     => array( 'course' ),
            'source_refs' => array( $source ),
        );
    }

    private function meeting_source( $meeting ) {
        $group = function_exists( 'groups_get_group' )
            ? groups_get_group( array( 'group_id' => (int) $meeting->group_id ) )
            : null;
        $slug = $group && ! empty( $group->slug ) ? (string) $group->slug : (string) (int) $meeting->group_id;
        return array(
            'type'  => 'meeting',
            'id'    => (int) $meeting->id,
            'label' => $group && ! empty( $group->name ) ? wp_strip_all_tags( $group->name ) . ' meeting' : 'Group meeting',
            'url'   => home_url( '/network/groups/' . rawurlencode( $slug ) . '/meetings/' . (int) $meeting->id ),
        );
    }

    private function personal_meeting_source( $meeting ) {
        return array(
            'type'  => 'personal_meeting',
            'id'    => (int) $meeting->id,
            'label' => 'Private meeting',
            // There is intentionally no public per-meeting permalink. The
            // actor's calendar is a valid private workspace entry point.
            'url'   => home_url( '/network/calendar' ),
        );
    }

    private function course_source( $session ) {
        $course_key = ! empty( $session->course_slug ) ? (string) $session->course_slug : (string) (int) $session->course_id;
        $session_key = ! empty( $session->slug ) ? (string) $session->slug : (string) (int) $session->id;
        return array(
            'type'  => 'course',
            'id'    => (int) $session->id,
            'label' => (string) $session->course_title,
            'url'   => home_url(
                '/network/courses/' . rawurlencode( $course_key ) . '/content/' . rawurlencode( $session_key )
            ),
        );
    }

    private function merge_source( array $item, array $source, $source_type ) {
        $item['sources'][] = (string) $source_type;
        $item['sources'] = array_values( array_unique( $item['sources'] ) );
        $existing = array();
        foreach ( (array) $item['source_refs'] as $ref ) {
            $existing[ (string) ( $ref['type'] ?? '' ) . ':' . (int) ( $ref['id'] ?? 0 ) ] = true;
        }
        $key = (string) $source['type'] . ':' . (int) $source['id'];
        if ( empty( $existing[ $key ] ) ) $item['source_refs'][] = $source;
        return $item;
    }

    /**
     * Annotate overlapping timed items after source de-duplication.
     *
     * All-day entries are excluded because their midnight storage boundary is
     * not a reliable statement that the member is occupied for 24 hours.
     */
    private function annotate_conflicts( array &$items ) {
        $timed = array();
        foreach ( $items as $index => &$item ) {
            $item['conflict_ids'] = array();
            $item['conflict_count'] = 0;
            if ( ! empty( $item['allDay'] ) || empty( $item['start'] ) || $this->is_task_item( $item ) ) continue;
            $start = strtotime( (string) $item['start'] );
            if ( false === $start ) continue;
            $end = ! empty( $item['end'] ) ? strtotime( (string) $item['end'] ) : false;
            if ( false === $end || $end <= $start ) $end = $start + 60;
            $timed[] = array(
                'index' => $index,
                'id'    => (string) ( $item['id'] ?? '' ),
                'start' => $start,
                'end'   => $end,
            );
        }
        unset( $item );

        usort( $timed, static function( $left, $right ) {
            return $left['start'] === $right['start']
                ? $left['end'] <=> $right['end']
                : $left['start'] <=> $right['start'];
        } );

        $active = array();
        $pair_count = 0;
        foreach ( $timed as $current ) {
            $active = array_values( array_filter(
                $active,
                static function( $candidate ) use ( $current ) {
                    return $candidate['end'] > $current['start'];
                }
            ) );
            foreach ( $active as $candidate ) {
                $left_index = (int) $candidate['index'];
                $right_index = (int) $current['index'];
                $items[ $left_index ]['conflict_count']++;
                $items[ $right_index ]['conflict_count']++;
                if ( count( $items[ $left_index ]['conflict_ids'] ) < 12 ) {
                    $items[ $left_index ]['conflict_ids'][] = $current['id'];
                }
                if ( count( $items[ $right_index ]['conflict_ids'] ) < 12 ) {
                    $items[ $right_index ]['conflict_ids'][] = $candidate['id'];
                }
                $pair_count++;
            }
            $active[] = $current;
        }

        return array(
            'items' => count( array_filter( $items, static function( $item ) {
                return ! empty( $item['conflict_count'] );
            } ) ),
            'pairs' => $pair_count,
            'all_day_excluded' => true,
        );
    }

    private function mysql_utc( $value, $date_only = false, $exclusive_all_day_end = false, $output_timezone = 'UTC' ) {
        if ( empty( $value ) ) return null;
        try {
            $date = new DateTimeImmutable( (string) $value, new DateTimeZone( 'UTC' ) );
            if ( $date_only ) $date = $date->setTimezone( new DateTimeZone( (string) $output_timezone ) );
            if ( $exclusive_all_day_end ) $date = $date->modify( '+1 day' );
            return $date_only ? $date->format( 'Y-m-d' ) : $date->format( 'Y-m-d\TH:i:s\Z' );
        } catch ( Exception $error ) {
            return null;
        }
    }
}
