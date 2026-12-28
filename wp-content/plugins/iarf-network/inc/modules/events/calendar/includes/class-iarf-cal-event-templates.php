<?php
/**
 * The events a person may load as the template of a new event: the approved events the edit-context rule lets them open,
 * one line per recurring series, their own events first and newest first. The rule is the one the template load applies,
 * so a listed event always loads.
 */

if (!defined('ABSPATH')) {
    exit;
}

class IARF_Cal_Event_Templates {
    const PAGE_SIZE = 50;
    const CHUNK_SIZE = 200;
    const SCAN_LIMIT = 2000;

    /**
     * The list for one person.
     *
     * @param int           $user_id     The person who opens the form.
     * @param string        $search      Text the title must contain; empty for the first list.
     * @param callable|null $fetch_chunk Returns the next candidate rows as fetch_chunk($search, $user_id, $offset, $limit).
     *                                   The database reads them when this is null.
     * @return array<int,array{id:int,title:string,when:string}>
     */
    public static function list_for_user($user_id, $search = '', $fetch_chunk = null) {
        $user_id = absint($user_id);
        $search = trim((string) $search);
        if ($user_id <= 0 || !IARF_Cal_Database::user_has_member_access($user_id)) {
            return array();
        }
        $fetch_chunk = $fetch_chunk ?? array(__CLASS__, 'fetch_candidates');

        $items = array();
        $series_listed = array();
        $scanned = 0;
        while ($scanned < self::SCAN_LIMIT && count($items) < self::PAGE_SIZE) {
            $rows = $fetch_chunk($search, $user_id, $scanned, self::CHUNK_SIZE);
            if (!is_array($rows) || empty($rows)) {
                break;
            }
            foreach ($rows as $row) {
                $scanned++;
                if (!IARF_Cal_Database::user_can_view_event($row, $user_id, 'edit')) {
                    continue;
                }
                $series = isset($row->recurrence_id) ? (string) $row->recurrence_id : '';
                if ('' !== $series) {
                    if (isset($series_listed[$series])) {
                        continue;
                    }
                    $series_listed[$series] = true;
                }
                $items[] = array(
                    'id'    => (int) $row->id,
                    'title' => (string) $row->title,
                    'when'  => self::when($row->start_date ?? ''),
                );
                if (count($items) >= self::PAGE_SIZE) {
                    break;
                }
            }
            if (count($rows) < self::CHUNK_SIZE) {
                break;
            }
        }
        return $items;
    }

    /**
     * The next candidate rows: approved events other than sessions, the person's own first, newest first. The visibility
     * rule is applied to each row by list_for_user, so a row is only a candidate here.
     *
     * @param string $search  Text the title must contain, or empty.
     * @param int    $user_id The person who opens the form.
     * @param int    $offset  Rows already read.
     * @param int    $limit   Rows to read.
     * @return array<int,object>
     */
    public static function fetch_candidates($search, $user_id, $offset, $limit) {
        global $wpdb;
        $table = $wpdb->prefix . 'iarf_cal_events';
        $like = '' === $search ? '' : '%' . $wpdb->esc_like($search) . '%';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, title, start_date, status, created_by, working_group_id, allowed_users, recurrence_id
             FROM $table
             WHERE status = 'approved' AND (event_type IS NULL OR event_type <> 'session') AND (%s = '' OR title LIKE %s)
             ORDER BY (created_by = %d) DESC, start_date DESC, id DESC
             LIMIT %d OFFSET %d",
            $search,
            $like,
            (int) $user_id,
            (int) $limit,
            (int) $offset
        ));
        return is_array($rows) ? $rows : array();
    }

    /** The month and year of an event, or the abbreviation for an event without a date yet. */
    private static function when($start_date) {
        /* translators: Abbreviation for "to be announced"; a date is not set yet. */
        return !empty($start_date) ? date_i18n('M Y', strtotime((string) $start_date)) : __('TBA', 'iarf-network');
    }
}
