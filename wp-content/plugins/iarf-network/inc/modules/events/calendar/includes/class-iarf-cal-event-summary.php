<?php
/**
 * The summary of each event in the collection answer, for clients that draw only a card or a slide: a request with
 * fields=summary gets those keys of each event, with the values the full answer gives them. Without the parameter, or
 * with any other value, the answer is the full answer, unchanged.
 */

if (!defined('ABSPATH')) {
    exit;
}

class IARF_Cal_Event_Summary {
    const REQUEST_PARAM = 'fields';
    const SUMMARY = 'summary';

    /** The keys of an event that a summary keeps, in the order the full answer gives them. */
    const FIELDS = array(
        'id',
        'title',
        'event_type',
        'start_date',
        'end_date',
        'all_day',
        'event_timezone',
        'image_url',
        'sessions',
    );

    /**
     * Whether the request asks for the summary.
     *
     * @param mixed $request The REST request, or any object with get_param().
     * @return bool
     */
    public static function requested($request) {
        if (!is_object($request) || !method_exists($request, 'get_param')) {
            return false;
        }
        $value = $request->get_param(self::REQUEST_PARAM);
        return is_string($value) && self::SUMMARY === $value;
    }

    /**
     * The collection as the request asks for it. The same array comes back when no summary is asked for.
     *
     * @param array $items   The events as the full answer prepares them.
     * @param mixed $request The REST request.
     * @return array
     */
    public static function project_collection(array $items, $request) {
        if (!self::requested($request)) {
            return $items;
        }
        $keep = array_flip(self::FIELDS);
        return array_map(static function ($item) use ($keep) {
            return is_array($item) ? array_intersect_key($item, $keep) : $item;
        }, $items);
    }
}
