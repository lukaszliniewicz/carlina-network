<?php
if ( ! defined( 'ABSPATH' ) ) exit;
require_once dirname( __DIR__, 5 ) . '/notifications/calendar-time.php';

require_once dirname( __DIR__, 5 ) . '/profiles/class-profile-public-biography.php';

/** actor context, mail setup, and temporal formatting. */
trait IARF_Cal_Context_Helpers_Trait {
    private static $lms_enrollment_cache = array();

    public static function prewarm_lms_enrollments($events) {
        if (!is_user_logged_in() || empty($events)) return;
        $course_ids = array();
        foreach ((array) $events as $event) {
            if (($event->source_type ?? '') === 'iarf_lms' && !empty($event->source_id)) {
                $course_ids[] = (int) $event->source_id;
            } elseif (!empty($event->course_link) && preg_match('/\/courses\/(\d+)/', $event->course_link, $matches)) {
                $course_ids[] = (int) $matches[1];
            }
        }
        $course_ids = array_values(array_unique(array_filter($course_ids)));
        if (empty($course_ids)) return;

        $user_id = get_current_user_id();
        $missing = array();
        foreach ($course_ids as $course_id) {
            $cache_key = $user_id . ':' . $course_id;
            if (!array_key_exists($cache_key, self::$lms_enrollment_cache)) {
                self::$lms_enrollment_cache[$cache_key] = false;
                $missing[] = $course_id;
            }
        }
        if (empty($missing)) return;

        if (!class_exists('IARF_LMS_Access_Policy')) return;
        foreach (IARF_LMS_Access_Policy::enrollment_map($missing, $user_id) as $course_id => $is_enrolled) {
            self::$lms_enrollment_cache[$user_id . ':' . (int) $course_id] = (bool) $is_enrolled;
        }
    }

    /** Read the authors of all events in a list at once. */
    public static function prewarm_contributors($events) {
        $rows = array();
        foreach ((array) $events as $event) {
            $stored = $event->contributors ?? null;
            if (is_string($stored)) $stored = json_decode($stored, true);
            if (is_array($stored)) $rows = array_merge($rows, array_values($stored));
        }
        IARF_Profile_Public_Biography::prime($rows);
    }

    private static function is_all_day_event($event) {
        return !empty($event->all_day);
    }

    private static function get_valid_timezone_string($timezone_string) {
        if (!empty($timezone_string)) {
            try {
                new DateTimeZone($timezone_string);
                return $timezone_string;
            } catch (Exception $e) {
                return 'UTC';
            }
        }

        return 'UTC';
    }

    private static function get_event_local_datetime($utc_date_string, $event_timezone_string = 'UTC') {
        if (empty($utc_date_string)) {
            return null;
        }

        $target_tz = new DateTimeZone(self::get_valid_timezone_string($event_timezone_string));
        $utc_date = new DateTime($utc_date_string, new DateTimeZone('UTC'));
        $utc_date->setTimezone($target_tz);
        return $utc_date;
    }

    private static function get_all_day_export_range($event) {
        if (empty($event->start_date)) {
            return array(null, null);
        }

        $event_timezone = !empty($event->event_timezone) ? $event->event_timezone : 'UTC';
        $start_local = self::get_event_local_datetime($event->start_date, $event_timezone);
        $end_source = (!empty($event->end_date) && $event->end_date !== $event->start_date) ? $event->end_date : $event->start_date;
        $end_local = self::get_event_local_datetime($end_source, $event_timezone);

        if ($end_local < $start_local) {
            $end_local = clone $start_local;
        }

        $end_exclusive = clone $end_local;
        $end_exclusive->modify('+1 day');

        return array($start_local, $end_exclusive);
    }

    /** The sessions of a parent event, earliest first. */
    private static function announcement_sessions($event) {
        global $wpdb;
        $events_table = $wpdb->prefix . 'iarf_cal_events';
        $sessions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM $events_table WHERE parent_id = %d AND event_type = 'session' ORDER BY start_date ASC",
            (int) $event->id
        ));
        return is_array($sessions) ? $sessions : array();
    }

    /**
     * A start for a mail, in the words of the recipient's locale. An all-day event gives its own calendar date, in its
     * own zone. A member reads a time in their own zone, with the event's zone in brackets when the two differ, as
     * iarf_calendar_time_wording() gives it. A subscriber without an account reads it in the zone they chose, and
     * 'event_local' means the event's own zone. Call it inside the recipient's mail locale.
     */
    private static function format_date_for_timezone($utc_date_string, $display_timezone_preference, $event_timezone_string, $all_day = false, $recipient_user_id = 0) {
        if (empty($utc_date_string)) {
            return __('To be announced', 'iarf-network');
        }

        $event_timezone = self::get_valid_timezone_string($event_timezone_string ?: 'UTC');
        try {
            if ($all_day) {
                $event_day = self::get_event_local_datetime($utc_date_string, $event_timezone)->format('Y-m-d');
                return iarf_calendar_day_wording($event_day);
            }
            if ((int) $recipient_user_id > 0 && 'event_local' !== $display_timezone_preference) {
                return iarf_calendar_time_wording($utc_date_string, false, $event_timezone, (int) $recipient_user_id);
            }
            $chosen_zone = 'event_local' === $display_timezone_preference
                ? $event_timezone
                : self::get_valid_timezone_string($display_timezone_preference ?: 'UTC');
            return iarf_calendar_time_wording($utc_date_string, false, $chosen_zone, 0);
        } catch (Exception $e) {
            // Fallback for an invalid date string
            return $utc_date_string . ' (UTC)';
        }
    }

    public static function format_date($date, $format = 'F j, Y g:i A') {
        if (empty($date)) {
            return 'TBA';
        }

        return date($format, strtotime($date));
    }

    private static function format_cover_date_ribbon($start_datetime_utc, $end_datetime_utc = null, $all_day = false) {
        $start = clone $start_datetime_utc;
        $end = $end_datetime_utc ? clone $end_datetime_utc : null;
        $has_end = $end && $end->format('Y-m-d H:i:s') !== $start->format('Y-m-d H:i:s');
        $has_date_range = $has_end && $start->format('Y-m-d') !== $end->format('Y-m-d');
        $start_zone = $start->format('T');
        $end_zone = $has_end ? $end->format('T') : '';
        $month_of = static function (DateTime $when) { return wp_date('M', $when->getTimestamp(), $when->getTimezone()); };
        $clock_of = static function (DateTime $when) { return wp_date(get_option('time_format'), $when->getTimestamp(), $when->getTimezone()); };

        return array(
            'day' => $has_date_range ? $start->format('j') . '-' . $end->format('j') : $start->format('j'),
            'month' => $has_date_range && $start->format('M') !== $end->format('M') ? $month_of($start) . '-' . $month_of($end) : $month_of($start),
            'time' => $all_day ? '' : ($has_end ? $clock_of($start) . ' - ' . $clock_of($end) : $clock_of($start)),
            'timezone' => $all_day ? '' : ($has_end && $end_zone && $end_zone !== $start_zone ? $start_zone . '/' . $end_zone : $start_zone),
            'is_range' => $has_date_range,
            'all_day' => $all_day,
        );
    }

}
