<?php
/**
 * IARF_Cal_Worship_Embed::communities_with_dates() for the worship source.
 *
 * The worship source calls it exactly as ::communities_with_dates() with no
 * arguments, guarded by is_callable, and expects a sorted int[]. The list is
 * the communities with at least one upcoming public, approved, eligible
 * worship event, cached in a five-minute transient and invalidated by the
 * existing calendar-event and worship-links change actions.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
define('MINUTE_IN_SECONDS', 60);

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        public $code;
        public $message;
        public $data;

        public function __construct($code = '', $message = '', $data = array())
        {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code()
        {
            return $this->code;
        }

        public function get_error_message()
        {
            return $this->message;
        }

        public function get_error_data()
        {
            return $this->data;
        }
    }
}
if (!function_exists('is_wp_error')) {
    function is_wp_error($thing)
    {
        return $thing instanceof WP_Error;
    }
}
if (!function_exists('__')) {
    function __($text, $domain = null)
    {
        return $text;
    }
}

$GLOBALS['communities_transients'] = array();
$GLOBALS['communities_transient_ttls'] = array();
$GLOBALS['communities_hooks'] = array();

if (!function_exists('get_transient')) {
    function get_transient($key)
    {
        return $GLOBALS['communities_transients'][$key] ?? false;
    }
}
if (!function_exists('set_transient')) {
    function set_transient($key, $value, $ttl = 0)
    {
        $GLOBALS['communities_transients'][$key] = $value;
        $GLOBALS['communities_transient_ttls'][$key] = $ttl;
        return true;
    }
}
if (!function_exists('delete_transient')) {
    function delete_transient($key)
    {
        unset($GLOBALS['communities_transients'][$key], $GLOBALS['communities_transient_ttls'][$key]);
        return true;
    }
}
if (!function_exists('add_action')) {
    function add_action($hook, $callback = null, $priority = 10, $accepted_args = 1)
    {
        $GLOBALS['communities_hooks'][$hook] = $callback;
        return true;
    }
}
if (!function_exists('current_time')) {
    function current_time($type, $gmt = false)
    {
        return '2026-12-13 10:00:00';
    }
}

/** Published catalogue double. */
final class IARF_Cal_Worship_Catalogue
{
    /** @var array<int,array<string,mixed>> */
    public static array $items = array();
    public static bool $audience_ok = true;

    public static function audience_check()
    {
        return self::$audience_ok ? true : new WP_Error('iarf_cal_worship_forbidden', 'denied', array('status' => 403));
    }

    public static function fetch()
    {
        if (!self::$audience_ok) {
            return new WP_Error('iarf_cal_worship_forbidden', 'denied', array('status' => 403));
        }
        return self::$items;
    }
}

/** Worship category double. */
final class IARF_Cal_Worship_Query
{
    public static int $category = 7;

    public static function category_id()
    {
        return self::$category;
    }

    public static function category_exists($category_id)
    {
        return (int) $category_id === self::$category;
    }
}

/** Relation store double. */
final class IARF_Cal_Worship_Relation
{
    public static bool $available = true;

    public static function table()
    {
        return 'wp_iarf_cal_worship_links';
    }

    public static function is_available()
    {
        return self::$available;
    }
}

/** wpdb double returning canned entity IDs and recording every query. */
final class Communities_Fake_Wpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    /** @var array<int,mixed> */
    public array $col_rows = array();
    /** @var array<int,string> */
    public array $queries = array();
    public int $col_calls = 0;

    public function prepare($query, ...$args)
    {
        if (1 === count($args) && is_array($args[0])) {
            $args = array_values($args[0]);
        }
        $index = 0;
        return (string) preg_replace_callback('/%[idsf]/', function ($matches) use (&$index, $args) {
            $value = $args[$index] ?? '';
            ++$index;
            switch (strtolower($matches[0][1])) {
                case 'i':
                    return '`' . str_replace('`', '``', (string) $value) . '`';
                case 'd':
                    return (string) (int) $value;
                case 'f':
                    return (string) (float) $value;
                default:
                    return "'" . str_replace("'", "''", (string) $value) . "'";
            }
        }, (string) $query);
    }

    public function get_col($query)
    {
        ++$this->col_calls;
        $this->queries[] = (string) $query;
        $this->last_error = '';
        return $this->col_rows;
    }
}

$GLOBALS['wpdb'] = new Communities_Fake_Wpdb();

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-worship-embed.php';

function communities_assert($condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "Communities with dates failed: {$message}\n");
        exit(1);
    }
}

function communities_reset(): void
{
    $GLOBALS['communities_transients'] = array();
    $GLOBALS['communities_transient_ttls'] = array();
    IARF_Cal_Worship_Catalogue::$items = array(
        array('entity_id' => 42, 'offering_id' => 'sunday'),
        array('entity_id' => 7, 'offering_id' => 'evening'),
        array('entity_id' => 42, 'offering_id' => 'sunday'),
        array('entity_id' => 0, 'offering_id' => 'broken'),
    );
    IARF_Cal_Worship_Catalogue::$audience_ok = true;
    IARF_Cal_Worship_Relation::$available = true;
    IARF_Cal_Worship_Query::$category = 7;
    $GLOBALS['wpdb']->col_rows = array('42', '7', '42', '0', '-3', 'abc');
    $GLOBALS['wpdb']->queries = array();
    $GLOBALS['wpdb']->col_calls = 0;
}

// The exact no-argument call the worship source makes.
communities_reset();
communities_assert(is_callable(array('IARF_Cal_Worship_Embed', 'communities_with_dates')), 'communities_with_dates must be callable');
$result = IARF_Cal_Worship_Embed::communities_with_dates();
communities_assert(array(7, 42) === $result, 'must return sorted unique positive ints, got ' . json_encode($result));
communities_assert(1 === $GLOBALS['wpdb']->col_calls, 'exactly one bounded query expected');
$query = $GLOBALS['wpdb']->queries[0];
communities_assert(false !== strpos($query, "e.status = 'approved'"), 'query must require approved events');
communities_assert(false !== strpos($query, 'e.category_id = 7'), 'query must scope to the worship category');
communities_assert(false !== strpos($query, "e.start_date > '2026-12-13 10:00:00'"), 'upcoming cutoff must be the current time by default');
communities_assert(1 === preg_match('/\(r\.entity_id, r\.offering_id\) IN \(\(42, \'[^\']+\'\)/', $query), 'query must restrict to eligible catalogue tuples, as one row-value IN list');
communities_assert(false !== strpos($query, 'e.working_group_id'), 'query must exclude group-only events');
communities_assert(false !== strpos($query, 'e.allowed_users'), 'query must exclude member-only events');
communities_assert(false !== strpos($query, "e.event_type = 'single'"), 'query must require dated single events');
communities_assert(300 === ($GLOBALS['communities_transient_ttls']['iarf_cal_worship_community_dates'] ?? 0), 'result must be cached for five minutes');

// Second call is served from the transient without another query.
$cached = IARF_Cal_Worship_Embed::communities_with_dates();
communities_assert(array(7, 42) === $cached, 'cached call must return the same list');
communities_assert(1 === $GLOBALS['wpdb']->col_calls, 'cached call must not query again');

// The existing change actions invalidate the default entry.
communities_assert(isset($GLOBALS['communities_hooks']['iarf_calendar_event_changed']), 'event change hook must be registered');
communities_assert(isset($GLOBALS['communities_hooks']['iarf_calendar_worship_links_changed']), 'worship links change hook must be registered');
IARF_Cal_Worship_Embed::invalidate_communities_with_dates_cache();
communities_assert(!isset($GLOBALS['communities_transients']['iarf_cal_worship_community_dates']), 'invalidation must delete the default transient');
IARF_Cal_Worship_Embed::communities_with_dates();
communities_assert(2 === $GLOBALS['wpdb']->col_calls, 'call after invalidation must query again');

// An explicit cutoff is honoured and cached under its own key.
communities_reset();
$explicit = IARF_Cal_Worship_Embed::communities_with_dates('2027-01-01 00:00:00');
communities_assert(array(7, 42) === $explicit, 'explicit cutoff call must return the list');
communities_assert(false !== strpos($GLOBALS['wpdb']->queries[0], "e.start_date > '2027-01-01 00:00:00'"), 'explicit cutoff must reach the query');
communities_assert(!isset($GLOBALS['communities_transients']['iarf_cal_worship_community_dates']), 'explicit cutoff must not fill the default cache entry');

// Empty catalogue, denied audience and missing relation store all mean [].
communities_reset();
IARF_Cal_Worship_Catalogue::$items = array();
communities_assert(array() === IARF_Cal_Worship_Embed::communities_with_dates(), 'no eligible offerings must give an empty list');
communities_assert(0 === $GLOBALS['wpdb']->col_calls, 'no query without eligible offerings');

communities_reset();
IARF_Cal_Worship_Catalogue::$audience_ok = false;
communities_assert(array() === IARF_Cal_Worship_Embed::communities_with_dates(), 'denied audience must give an empty list');
communities_assert(!isset($GLOBALS['communities_transients']['iarf_cal_worship_community_dates']), 'a denied audience must not be cached for everyone');
IARF_Cal_Worship_Catalogue::$audience_ok = true;
communities_assert(array(7, 42) === IARF_Cal_Worship_Embed::communities_with_dates(), 'a permitted caller after a denied one must still get the list');

communities_reset();
IARF_Cal_Worship_Relation::$available = false;
communities_assert(array() === IARF_Cal_Worship_Embed::communities_with_dates(), 'unavailable relation store must give an empty list');
communities_assert(!isset($GLOBALS['communities_transients']['iarf_cal_worship_community_dates']), 'an unavailable store must not be cached');

communities_reset();
$GLOBALS['wpdb']->col_rows = array();
communities_assert(array() === IARF_Cal_Worship_Embed::communities_with_dates(), 'no upcoming dates must give an empty list');
foreach ($GLOBALS['wpdb']->queries as $statement) {
    communities_assert(!preg_match('/\b(?:[A-Za-z_]+\.)?(?:start_date|end_date)\s*(?:=|!=|<>)\s*\'\'|NULLIF\(\s*(?:[A-Za-z_]+\.)?(?:start_date|end_date)\s*,\s*\'\'\s*\)/', $statement), 'A communities statement compares a date column with an empty string.');
}

echo "Communities with dates: all assertions passed\n";
