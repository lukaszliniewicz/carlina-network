<?php
/**
 * The leftovers command counts what deletions left behind and changes nothing unless it is given --apply. What it
 * counts is a public post, an activity card, a notification row or a tag row whose event no longer exists; rows of
 * events that still exist are never counted or removed.
 *
 * The command reads its tables through $wpdb. The stand-in below holds the rows in memory and answers the queries
 * the command makes by the table each one reads.
 */

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';
require_once $includes . '/class-iarf-cal-leftovers-command.php';

$GLOBALS['leftovers_assertions'] = 0;

function leftovers_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['leftovers_assertions']++;
}

class WP_CLI {
    public static $lines = array();
    public static function line($text) { self::$lines[] = (string) $text; }
}

function buddypress() {
    $bp = new stdClass();
    $bp->activity = new stdClass();
    $bp->activity->table_name = 'wp_bp_activity';
    return $bp;
}

function wp_delete_post($post_id, $force = false) {
    $GLOBALS['wpdb']->tables['posts'] = array_values(array_filter($GLOBALS['wpdb']->tables['posts'], static fn($p) => (int) $p['ID'] !== (int) $post_id));
    return true;
}

// Mirrors the helper in inc/helpers.php: it removes the activities of one type that belong to one resource.
function iarf_delete_resource_activities($type, $resource_id) {
    if ($GLOBALS['leftovers_cards_stay'] ?? false) return 0;
    $before = count($GLOBALS['wpdb']->tables['activity']);
    $GLOBALS['wpdb']->tables['activity'] = array_values(array_filter($GLOBALS['wpdb']->tables['activity'], static function ($a) use ($type, $resource_id) {
        return !($a['type'] === $type && (int) $a['secondary_item_id'] === (int) $resource_id);
    }));
    return $before - count($GLOBALS['wpdb']->tables['activity']);
}

class Leftovers_Test_DB {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $tables = array();

    private const CARD_TYPES = array('iarf_cal_new_event', 'iarf_cal_new_event_sitewide');

    public function get_var($sql) { return count($this->select($sql)); }

    public function get_col($sql) { return array_map(static fn($row) => (int) $row['ID'], $this->select($sql)); }

    public function get_results($sql) {
        $rows = $this->select($sql);
        if (str_contains($sql, 'DISTINCT')) {
            $seen = array();
            $rows = array_values(array_filter($rows, static function ($row) use (&$seen) {
                $key = $row['type'] . ':' . $row['secondary_item_id'];
                if (isset($seen[$key])) return false;
                $seen[$key] = true;
                return true;
            }));
        }
        return array_map(static fn($row) => (object) $row, $rows);
    }

    public function query($sql) {
        $table = str_contains($sql, 'wp_iarf_cal_notifications') ? 'notifications' : 'tags';
        $orphans = $this->orphans($table);
        $this->tables[$table] = array_values(array_filter($this->tables[$table], static fn($row) => !in_array($row, $orphans, true)));
        return count($orphans);
    }

    private function event_ids(): array {
        return array_map(static fn($e) => (int) $e['id'], $this->tables['events']);
    }

    private function orphans(string $table): array {
        $events = $this->event_ids();
        return array_values(array_filter($this->tables[$table], static fn($row) => !in_array((int) $row['event_id'], $events, true)));
    }

    private function select(string $sql): array {
        if (str_contains($sql, 'FROM wp_posts p')) {
            $post_ids = array_map(static fn($e) => (int) $e['wp_post_id'], $this->tables['events']);
            return array_values(array_filter($this->tables['posts'], static fn($p) => 'iarf_event' === $p['post_type'] && !in_array((int) $p['ID'], $post_ids, true)));
        }
        if (str_contains($sql, 'FROM wp_bp_activity a')) {
            $events = $this->event_ids();
            return array_values(array_filter($this->tables['activity'], static fn($a) => in_array($a['type'], self::CARD_TYPES, true) && ((int) $a['secondary_item_id'] > 0 || !str_contains($sql, 'a.secondary_item_id > 0')) && !in_array((int) $a['secondary_item_id'], $events, true)));
        }
        if (str_contains($sql, 'FROM wp_iarf_cal_notifications n')) {
            return $this->orphans('notifications');
        }
        if (str_contains($sql, 'FROM wp_iarf_cal_event_tags t')) {
            return $this->orphans('tags');
        }
        throw new RuntimeException('The leftovers test does not answer this query: ' . $sql);
    }
}

function leftovers_reset(): void {
    $GLOBALS['wpdb'] = new Leftovers_Test_DB();
    $GLOBALS['wpdb']->tables = array(
        'events' => array(
            array('id' => 10, 'wp_post_id' => 502),
            array('id' => 11, 'wp_post_id' => 0),
        ),
        'posts' => array(
            array('ID' => 501, 'post_type' => 'iarf_event'), // public post of event 99, which is gone
            array('ID' => 502, 'post_type' => 'iarf_event'), // public post of event 10
            array('ID' => 503, 'post_type' => 'post'),
        ),
        'activity' => array(
            array('id' => 1, 'type' => 'iarf_cal_new_event', 'secondary_item_id' => 99),
            array('id' => 2, 'type' => 'iarf_cal_new_event_sitewide', 'secondary_item_id' => 99),
            array('id' => 3, 'type' => 'iarf_cal_new_event', 'secondary_item_id' => 10),
            array('id' => 4, 'type' => 'activity_update', 'secondary_item_id' => 99),
            array('id' => 5, 'type' => 'iarf_cal_new_event_sitewide', 'secondary_item_id' => 0), // names no event
        ),
        'notifications' => array(array('event_id' => 99), array('event_id' => 10)),
        'tags' => array(array('event_id' => 98), array('event_id' => 99), array('event_id' => 10)),
    );
    WP_CLI::$lines = array();
}

function leftovers_counts(): array {
    return (new IARF_Cal_Leftovers_Command())::count();
}

// Counting finds what belongs to deleted events, and only that.
leftovers_reset();
leftovers_assert(array(
    'public posts of deleted events' => 1,
    'activity cards of deleted events' => 2,
    'notification rows of deleted events' => 1,
    'tag rows of deleted events' => 2,
) === leftovers_counts(), 'the leftovers of deleted events are counted, and nothing else');

// Running without --apply reports the counts and changes nothing.
leftovers_reset();
$command = new IARF_Cal_Leftovers_Command();
$command(array(), array());
leftovers_assert(in_array('public posts of deleted events: 1', WP_CLI::$lines, true), 'the report shows the public posts that would go');
leftovers_assert(in_array('Nothing was changed. Run again with --apply to remove them.', WP_CLI::$lines, true), 'the report says that nothing was changed');
leftovers_assert(3 === count($GLOBALS['wpdb']->tables['posts']) && 5 === count($GLOBALS['wpdb']->tables['activity']) && 3 === count($GLOBALS['wpdb']->tables['tags']), 'a count without --apply removes nothing');

// With --apply the leftovers go, through the functions the live deletion uses, and the rows of events that exist stay.
leftovers_reset();
$command(array(), array('apply' => true));
leftovers_assert(array(
    'Removed public posts of deleted events: 1',
    'Removed activity cards of deleted events: 2',
    'Removed notification rows of deleted events: 1',
    'Removed tag rows of deleted events: 2',
) === array_slice(WP_CLI::$lines, -4), 'an --apply run reports what it removed of each kind');
leftovers_assert(array_map(static fn($p) => (int) $p['ID'], $GLOBALS['wpdb']->tables['posts']) === array(502, 503), 'the public post of a deleted event goes, and the others stay');
leftovers_assert(array_map(static fn($a) => (int) $a['id'], $GLOBALS['wpdb']->tables['activity']) === array(3, 4, 5), 'the activity cards of deleted events go; the others stay, also one that names no event');
leftovers_assert(array_map(static fn($n) => (int) $n['event_id'], $GLOBALS['wpdb']->tables['notifications']) === array(10), 'the notification rows of deleted events go, and the others stay');
leftovers_assert(array_map(static fn($t) => (int) $t['event_id'], $GLOBALS['wpdb']->tables['tags']) === array(10), 'the tag rows of deleted events go, and the others stay');
leftovers_assert(array(
    'public posts of deleted events' => 0,
    'activity cards of deleted events' => 0,
    'notification rows of deleted events' => 0,
    'tag rows of deleted events' => 0,
) === leftovers_counts(), 'a second count after --apply finds nothing left');

// A leftover that stays is not reported as removed.
leftovers_reset();
$GLOBALS['leftovers_cards_stay'] = true;
$command(array(), array('apply' => true));
$GLOBALS['leftovers_cards_stay'] = false;
leftovers_assert(in_array('Removed activity cards of deleted events: 0', WP_CLI::$lines, true) && 'Some could not be removed. Run the command again to count them.' === end(WP_CLI::$lines), 'cards that could not be removed are reported as such');

echo 'Calendar leftovers command test passed (' . (int) $GLOBALS['leftovers_assertions'] . " assertions).\n";
