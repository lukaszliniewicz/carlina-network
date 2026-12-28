<?php
/**
 * An event's activity card follows the event. The card is removed when its event is deleted, trashed, no longer
 * approved or restricted to some people, moves when the event changes group, and takes its group's privacy. A card
 * is never created by a change: the approval paths post one and notify, and a move does not notify again.
 *
 * The calendar bootstrap loads the whole module, so the card functions are read from the BuddyPress file by their
 * declaration and run as the file declares them. The BuddyPress activity table is an in-memory stand-in.
 */

$root = dirname(__DIR__);
$buddypress = getenv('IARF_CAL_BUDDYPRESS_FILE') ?: $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-buddypress.php';

function activity_card_load_functions(string $file, array $names): void {
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i]) || T_FUNCTION !== $tokens[$i][0]) {
            continue;
        }
        $j = $i + 1;
        while (is_array($tokens[$j]) && T_WHITESPACE === $tokens[$j][0]) {
            $j++;
        }
        $name = is_array($tokens[$j]) ? $tokens[$j][1] : '';
        if (!in_array($name, $names, true)) {
            continue;
        }
        $code = '';
        $depth = 0;
        $opened = false;
        for ($k = $i; $k < $count; $k++) {
            $text = is_array($tokens[$k]) ? $tokens[$k][1] : $tokens[$k];
            $code .= $text;
            if ('{' === $text) {
                $depth++;
                $opened = true;
            } elseif ('}' === $text) {
                $depth--;
                if ($opened && 0 === $depth) {
                    break;
                }
            }
        }
        if (!function_exists($name)) {
            eval(substr($code, 0));
        }
    }
}

$source = (string) file_get_contents($buddypress);
$names = array(
    'iarf_cal_activity_card_scope',
    'iarf_cal_post_event_activity',
    'iarf_cal_event_activity_cards',
    'iarf_cal_remove_event_activity_cards',
    'iarf_cal_sync_event_activity_card',
    'iarf_cal_sync_group_activity_cards',
);
activity_card_load_functions($buddypress, $names);

$GLOBALS['activity_card_assertions'] = 0;

function activity_card_assert(bool $ok, string $message): void {
    if (!$ok) {
        fwrite(STDERR, 'FAIL: ' . $message . "\n");
        exit(1);
    }
    $GLOBALS['activity_card_assertions']++;
}

// The hooks are registered at the top of the file, where they run when the module loads.
activity_card_assert(
    1 === preg_match("/add_action\\(\\s*'iarf_calendar_event_changed',\\s*'iarf_cal_sync_event_activity_card',\\s*20,\\s*1\\s*\\)/", $source),
    'an event change is followed by the card sync'
);
activity_card_assert(
    1 === preg_match("/add_action\\(\\s*'groups_group_after_save',\\s*'iarf_cal_sync_group_activity_cards',\\s*10,\\s*1\\s*\\)/", $source),
    'a group save re-scopes its events\' cards'
);

// Stand-ins for the WordPress, BuddyPress and calendar functions the card code calls.
if (!function_exists('__')) { function __($text, $domain = null) { return $text; } }
if (!function_exists('esc_url')) { function esc_url($url) { return $url; } }
if (!function_exists('esc_html')) { function esc_html($text) { return $text; } }
if (!function_exists('get_current_user_id')) { function get_current_user_id() { return 1; } }
if (!function_exists('bp_core_get_userlink')) { function bp_core_get_userlink($id) { return '<a>member ' . (int) $id . '</a>'; } }
if (!function_exists('bp_get_group_url')) { function bp_get_group_url($group) { return 'https://example.test/groups/' . (int) $group->id . '/'; } }
if (!function_exists('bp_core_current_time')) { function bp_core_current_time() { return '2026-12-25 10:00:00'; } }
if (!function_exists('groups_update_groupmeta')) { function groups_update_groupmeta($id, $key, $value) { return true; } }
if (!function_exists('groups_get_group')) {
    function groups_get_group($args) {
        return $GLOBALS['activity_card_groups'][(int) $args['group_id']] ?? false;
    }
}
if (!function_exists('do_action')) {
    function do_action($hook, ...$args) { $GLOBALS['activity_card_actions'][] = $hook; }
}
if (!function_exists('buddypress')) {
    function buddypress() {
        $bp = new stdClass();
        $bp->activity = new stdClass();
        $bp->activity->table_name = 'wp_bp_activity';
        return $bp;
    }
}
if (!function_exists('bp_activity_add')) {
    function bp_activity_add($args) {
        $GLOBALS['activity_card_adds'] = ($GLOBALS['activity_card_adds'] ?? 0) + 1;
        $store =& $GLOBALS['activity_card_rows'];
        $id = (int) ($args['id'] ?? 0);
        if ($id > 0 && isset($store[$id])) {
            $store[$id] = array_merge($store[$id], $args, array('id' => $id));
            return $id;
        }
        $id = ++$GLOBALS['activity_card_next_id'];
        $store[$id] = array_merge($args, array('id' => $id));
        return $id;
    }
}
if (!function_exists('bp_activity_get_activity_id')) {
    function bp_activity_get_activity_id($args) {
        foreach ($GLOBALS['activity_card_rows'] as $row) {
            if ($row['component'] === $args['component'] && $row['type'] === $args['type']
                && (int) $row['item_id'] === (int) $args['item_id'] && (int) $row['secondary_item_id'] === (int) $args['secondary_item_id']) {
                return (int) $row['id'];
            }
        }
        return 0;
    }
}
if (!function_exists('bp_activity_delete')) {
    function bp_activity_delete($args) {
        unset($GLOBALS['activity_card_rows'][(int) $args['id']]);
        return true;
    }
}
if (!function_exists('iarf_delete_resource_activities')) {
    // Mirrors the helper in inc/helpers.php: it removes the activities of one type that belong to one resource.
    function iarf_delete_resource_activities($type, $resource_id) {
        $removed = 0;
        foreach ($GLOBALS['activity_card_rows'] as $id => $row) {
            if ($row['type'] === $type && (int) $row['secondary_item_id'] === (int) $resource_id) {
                unset($GLOBALS['activity_card_rows'][$id]);
                $removed++;
            }
        }
        return $removed;
    }
}
if (!class_exists('IARF_Cal_Helpers')) {
    class IARF_Cal_Helpers {
        public static function get_event_url($event) { return 'https://example.test/events/' . (int) $event->id; }
    }
}
if (!class_exists('IARF_Cal_Database')) {
    class IARF_Cal_Database {
        public static $events = array();
        public static function get_event($event_id) {
            $event = self::$events[(int) $event_id] ?? null;
            return $event ? clone $event : null;
        }
    }
}

class Activity_Card_Test_DB {
    public $last_error = '';
    // The SQL in the card code takes its arguments in a fixed order; the stand-in reads them in that order.
    public function prepare($sql, ...$args) { return array('sql' => $sql, 'args' => $args); }
    public function get_results($prepared) {
        list($type_a, $type_b, $event_id) = $prepared['args'];
        $rows = array();
        foreach ($GLOBALS['activity_card_rows'] as $row) {
            if (in_array($row['type'], array($type_a, $type_b), true) && (int) $row['secondary_item_id'] === (int) $event_id) {
                $rows[] = (object) array('id' => $row['id'], 'component' => $row['component'], 'type' => $row['type'], 'item_id' => $row['item_id']);
            }
        }
        return $rows;
    }
    public function get_col($prepared) {
        $GLOBALS['activity_card_queries'] = ($GLOBALS['activity_card_queries'] ?? 0) + 1;
        list($type, $component, $group_id) = $prepared['args'];
        // The hide flag the query compares against is the fourth argument; without it, every card of the group is selected.
        $hide = $prepared['args'][3] ?? null;
        $ids = array();
        foreach ($GLOBALS['activity_card_rows'] as $row) {
            if ($row['type'] === $type && $row['component'] === $component && (int) $row['item_id'] === (int) $group_id
                && (null === $hide || (int) ($row['hide_sitewide'] ?? 0) !== (int) $hide)) {
                $ids[] = (int) $row['secondary_item_id'];
            }
        }
        return array_values(array_unique($ids));
    }
}

function activity_card_reset(): void {
    $GLOBALS['activity_card_rows'] = array();
    $GLOBALS['activity_card_next_id'] = 0;
    $GLOBALS['activity_card_actions'] = array();
    $GLOBALS['activity_card_groups'] = array(
        5 => (object) array('id' => 5, 'name' => 'Choir', 'status' => 'public'),
        6 => (object) array('id' => 6, 'name' => 'Board', 'status' => 'hidden'),
    );
    $GLOBALS['wpdb'] = new Activity_Card_Test_DB();
    IARF_Cal_Database::$events = array(
        100 => (object) array('id' => 100, 'title' => 'Choir rehearsal', 'status' => 'approved', 'created_by' => 7, 'working_group_id' => 5, 'allowed_users' => null),
        101 => (object) array('id' => 101, 'title' => 'Open lecture', 'status' => 'approved', 'created_by' => 7, 'working_group_id' => 0, 'allowed_users' => null),
    );
}

function activity_card_cards_for(int $event_id): array {
    return array_values(array_filter($GLOBALS['activity_card_rows'], static function ($row) use ($event_id) {
        return (int) $row['secondary_item_id'] === $event_id
            && in_array($row['type'], array('iarf_cal_new_event', 'iarf_cal_new_event_sitewide'), true);
    }));
}

// A new card posts and notifies, as the approval paths do.
activity_card_reset();
$card_id = iarf_cal_post_event_activity(IARF_Cal_Database::get_event(100));
activity_card_assert($card_id > 0 && 1 === count(activity_card_cards_for(100)), 'an approved group event posts one card');
activity_card_assert(in_array('iarf_new_activity', $GLOBALS['activity_card_actions'], true), 'a posted card goes through the notification pipeline');

// A change that keeps the card in place updates it, with no second card and no notification.
$GLOBALS['activity_card_actions'] = array();
IARF_Cal_Database::$events[100]->title = 'Choir rehearsal, moved';
iarf_cal_sync_event_activity_card(100);
$cards = activity_card_cards_for(100);
activity_card_assert(1 === count($cards) && (int) $cards[0]['id'] === $card_id, 'an edited event keeps its one card');
activity_card_assert(!in_array('iarf_new_activity', $GLOBALS['activity_card_actions'], true), 'an edit does not notify again');

// Trashed, unapproved, restricted and deleted events lose their card.
$cases = array(
    'a trashed event' => static function () { IARF_Cal_Database::$events[100]->status = 'trash'; },
    'an event that is no longer approved' => static function () { IARF_Cal_Database::$events[100]->status = 'pending'; },
    'an event restricted to some people' => static function () { IARF_Cal_Database::$events[100]->status = 'approved'; IARF_Cal_Database::$events[100]->allowed_users = '7,8'; },
    'a deleted event' => static function () { unset(IARF_Cal_Database::$events[100]); },
);
foreach ($cases as $label => $change) {
    activity_card_reset();
    iarf_cal_post_event_activity(IARF_Cal_Database::get_event(100));
    $change();
    iarf_cal_sync_event_activity_card(100);
    activity_card_assert(0 === count(activity_card_cards_for(100)), 'the card of ' . $label . ' is removed');
}

// A change never creates a card: an approved event without one stays without one.
activity_card_reset();
iarf_cal_sync_event_activity_card(100);
activity_card_assert(0 === count(activity_card_cards_for(100)), 'a change does not post a card for an event that has none');

// Moving an event to another group moves its card, without notifying the new group again.
activity_card_reset();
iarf_cal_post_event_activity(IARF_Cal_Database::get_event(100));
$GLOBALS['activity_card_actions'] = array();
IARF_Cal_Database::$events[100]->working_group_id = 6;
iarf_cal_sync_event_activity_card(100);
$cards = activity_card_cards_for(100);
activity_card_assert(1 === count($cards), 'a moved event keeps exactly one card');
activity_card_assert('groups' === $cards[0]['component'] && 6 === (int) $cards[0]['item_id'], 'the card moves to the new group');
activity_card_assert(true === $cards[0]['hide_sitewide'], 'the moved card takes the privacy of the new group');
activity_card_assert(!in_array('iarf_new_activity', $GLOBALS['activity_card_actions'], true), 'a moved card does not notify again');

// A sitewide event that becomes a group event moves from the author's feed into the group's.
activity_card_reset();
iarf_cal_post_event_activity(IARF_Cal_Database::get_event(101));
IARF_Cal_Database::$events[101]->working_group_id = 5;
iarf_cal_sync_event_activity_card(101);
$cards = activity_card_cards_for(101);
activity_card_assert(1 === count($cards) && 'groups' === $cards[0]['component'] && 5 === (int) $cards[0]['item_id'], 'a sitewide card moves into its new group');

// A group going private re-scopes its events' cards in place.
activity_card_reset();
$card_id = iarf_cal_post_event_activity(IARF_Cal_Database::get_event(100));
$GLOBALS['activity_card_groups'][5]->status = 'private';
iarf_cal_sync_group_activity_cards($GLOBALS['activity_card_groups'][5]);
$cards = activity_card_cards_for(100);
activity_card_assert(1 === count($cards) && (int) $cards[0]['id'] === $card_id, 'a group going private keeps its card in place');
activity_card_assert(true === $GLOBALS['activity_card_rows'][$card_id]['hide_sitewide'], 'a card of a private group is hidden from the sitewide stream');

// Saving a group whose cards already match its status costs one query and re-posts nothing.
activity_card_reset();
for ($id = 1000; $id < 1300; $id++) {
    IARF_Cal_Database::$events[$id] = (object) array('id' => $id, 'title' => 'Rehearsal ' . $id, 'status' => 'approved', 'created_by' => 7, 'working_group_id' => 5, 'allowed_users' => null);
    iarf_cal_post_event_activity(IARF_Cal_Database::get_event($id), false);
}
$GLOBALS['activity_card_queries'] = 0;
$GLOBALS['activity_card_adds'] = 0;
iarf_cal_sync_group_activity_cards($GLOBALS['activity_card_groups'][5]);
activity_card_assert(1 === $GLOBALS['activity_card_queries'] && 0 === $GLOBALS['activity_card_adds'], 'an unchanged public group costs one query and re-posts no card');
$GLOBALS['activity_card_groups'][5]->status = 'private';
$GLOBALS['activity_card_queries'] = 0;
$GLOBALS['activity_card_adds'] = 0;
iarf_cal_sync_group_activity_cards($GLOBALS['activity_card_groups'][5]);
activity_card_assert(300 === $GLOBALS['activity_card_adds'], 'a group going private re-scopes each of its cards once (re-posted ' . $GLOBALS['activity_card_adds'] . ')');
activity_card_assert(300 === count(array_filter($GLOBALS['activity_card_rows'], static function ($row) {
    return 1 === (int) $row['hide_sitewide'];
})), 'every card of the private group is hidden from the sitewide stream');
$GLOBALS['activity_card_queries'] = 0;
$GLOBALS['activity_card_adds'] = 0;
iarf_cal_sync_group_activity_cards($GLOBALS['activity_card_groups'][5]);
activity_card_assert(1 === $GLOBALS['activity_card_queries'] && 0 === $GLOBALS['activity_card_adds'], 'an unchanged private group costs one query and re-posts no card');

echo 'Calendar activity card follow test passed (' . (int) $GLOBALS['activity_card_assertions'] . " assertions).\n";
