<?php
/**
 * Shadow posts of calendar events. WordPress lists an event to a viewer only when that viewer may
 * open the event's own page, whether the listing is a feed, an archive, a search or a singular
 * lookup. An oEmbed request for an event the viewer may not open gets no post.
 *
 * Run with: php tests/calendar_shadow_post_visibility_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['sp_actor'] = 0;
$GLOBALS['sp_admin'] = false;
$GLOBALS['sp_ajax'] = false;
$GLOBALS['sp_approved'] = array(31 => true, 41 => true, 50 => true, 77 => true);
$GLOBALS['sp_editors'] = array(50 => true);
$GLOBALS['sp_group_members'] = array(7 => array(31));
$GLOBALS['sp_post_types'] = array(701 => 'iarf_event', 702 => 'iarf_event', 703 => 'iarf_event', 704 => 'iarf_event', 799 => 'iarf_event', 900 => 'post');

function get_current_user_id() { return (int) $GLOBALS['sp_actor']; }
function is_admin() { return (bool) $GLOBALS['sp_admin']; }
function wp_doing_ajax() { return (bool) $GLOBALS['sp_ajax']; }
function user_can($user_id, $capability) { return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && !empty($GLOBALS['sp_editors'][(int) $user_id]); }
function current_user_can($capability) { return false; }
function iarf_user_is_approved($user_id) { return !empty($GLOBALS['sp_approved'][(int) $user_id]); }
function groups_is_user_member($user_id, $group_id) { return in_array((int) $user_id, $GLOBALS['sp_group_members'][(int) $group_id] ?? array(), true); }
function groups_is_user_admin($user_id, $group_id) { return false; }
function groups_is_user_mod($user_id, $group_id) { return false; }
function absint($value) { return abs((int) $value); }
function get_option($name, $default = false) { return $default; }
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function apply_filters($hook, $value, ...$args) { return $value; }
function get_post_type($post_id) { return $GLOBALS['sp_post_types'][(int) $post_id] ?? false; }
function is_wp_error($thing) { return false; }
function is_404() { return (bool) ($GLOBALS['sp_404'] ?? false); }
function untrailingslashit($value) { return rtrim((string) $value, '/'); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function get_page_by_path($slug, $output, $post_type) {
    $ids = array('open-talk' => 701, 'group-meeting' => 702);
    return 'iarf_event' === $post_type && isset($ids[$slug]) ? (object) array('ID' => $ids[$slug]) : null;
}
defined('OBJECT') || define('OBJECT', 'OBJECT');
function __($text, $domain = 'default') { return $text; }
function rest_url($path = '') { return 'https://calendar.test/wp-json/' . ltrim((string) $path, '/'); }

/** Answers the two lookups the visibility code makes: the event rows, and one row by its post ID. */
class Shadow_Post_Wpdb {
    public $prefix = 'wp_';
    public $posts = 'wp_posts';
    public $last_error = '';
    /** @var object[] Event rows, keyed by event ID. */
    public $rows = array();
    /** @var int Number of lookups, so a test can see whether an ordinary post query reached the table. */
    public $queries = 0;

    public function prepare($query, ...$args) {
        foreach ($args as $arg) {
            $query = preg_replace('/%[sd]/', (string) $arg, $query, 1);
        }
        return $query;
    }

    public function get_results($query) {
        $this->queries++;
        return array_values($this->rows);
    }

    public function get_row($query) {
        $this->queries++;
        if (preg_match('/wp_post_id = (\d+)/', (string) $query, $match)) {
            foreach ($this->rows as $row) {
                if ((int) $row->wp_post_id === (int) $match[1]) {
                    return $row;
                }
            }
            return null;
        }
        return null;
    }
}
$GLOBALS['wpdb'] = new Shadow_Post_Wpdb();

require_once $includes . '/class-iarf-cal-database.php';

function sp_check($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function sp_event(int $id, int $post_id, array $extra = array()) {
    return array_merge(array(
        'id' => $id,
        'wp_post_id' => $post_id,
        'title' => 'Event ' . $id,
        'slug' => 'event-' . $id,
        'description' => 'Description of event ' . $id . ' that talks about the group.',
        'status' => 'approved',
        'event_type' => 'single',
        'created_by' => 80,
        'allowed_users' => '',
        'working_group_id' => 0,
    ), $extra);
}

// Rows are keyed by event ID, as the database lookup reads them. Post 799 has no row: an orphan.
$GLOBALS['wpdb']->rows = array(
    1 => (object) sp_event(1, 701),
    2 => (object) sp_event(2, 702, array('working_group_id' => 7, 'title' => 'Group meeting')),
    3 => (object) sp_event(3, 703, array('allowed_users' => '77', 'title' => 'Named users only')),
    4 => (object) sp_event(4, 704, array('status' => 'pending')),
);

/** The posts a query would return, as WordPress hands them to the the_posts filter. */
function sp_posts(array $ids) {
    $posts = array();
    foreach ($ids as $id) {
        $posts[] = (object) array('ID' => $id, 'post_type' => get_post_type($id) ?: 'post');
    }
    return $posts;
}

/** The IDs that remain listed for a viewer. */
function sp_visible(int $user_id, array $ids) {
    $GLOBALS['sp_actor'] = $user_id;
    $kept = IARF_Cal_Database::hide_unviewable_shadow_posts(sp_posts($ids));
    return array_map(static fn($post) => (int) $post->ID, $kept);
}

$all = array(701, 702, 703, 704, 799, 900);

// --- Feed, archive, search and singular lookups: a viewer sees what the event's own page shows them.
sp_check(sp_visible(0, $all) === array(701, 900), 'a visitor is listed something other than the open event and the ordinary post: ' . json_encode(sp_visible(0, $all)));
sp_check(sp_visible(41, $all) === array(701, 900), 'an approved member outside the group is listed something other than the open event');
sp_check(sp_visible(31, $all) === array(701, 702, 900), 'a group member is not listed the group meeting');
sp_check(sp_visible(77, $all) === array(701, 703, 900), 'a named user is not listed the named-user event');
sp_check(sp_visible(50, $all) === array(701, 702, 703, 704, 900), 'an editor is not listed every event, or is listed the orphan');

// A singular lookup of a hidden event gives no post, so the page is a 404, as the event page itself is.
sp_check(sp_visible(0, array(702)) === array(), 'a visitor is given the singular post of a group meeting');
sp_check(sp_visible(31, array(702)) === array(702), 'a group member is not given the singular post of the group meeting');

// Ordinary post lists do not touch the events table.
$GLOBALS['wpdb']->queries = 0;
sp_visible(0, array(900));
sp_check($GLOBALS['wpdb']->queries === 0, 'an ordinary post list reached the events table');

// Admin screens keep their own lists; front-end AJAX does not get that exemption.
$GLOBALS['sp_admin'] = true;
sp_check(sp_visible(0, $all) === $all, 'an admin screen was filtered for a visitor');
$GLOBALS['sp_ajax'] = true;
sp_check(sp_visible(0, $all) === array(701, 900), 'front-end AJAX was not filtered for a visitor');
$GLOBALS['sp_ajax'] = false;
$GLOBALS['sp_admin'] = false;

// --- oEmbed: an event the viewer may not open gets no post ID, so the request finds nothing.
$GLOBALS['sp_actor'] = 0;
sp_check(IARF_Cal_Database::hide_unviewable_shadow_post_oembed(702) === 0, 'a visitor can get an oEmbed for a group meeting');
sp_check(IARF_Cal_Database::hide_unviewable_shadow_post_oembed(701) === 701, 'a visitor cannot get an oEmbed for an open event');
sp_check(IARF_Cal_Database::hide_unviewable_shadow_post_oembed(900) === 900, 'an ordinary post was changed for oEmbed');
sp_check(IARF_Cal_Database::hide_unviewable_shadow_post_oembed(799) === 0, 'an orphan event was given an oEmbed');
sp_check(IARF_Cal_Database::hide_unviewable_shadow_post_oembed(0) === 0, 'a missing post ID was changed');
$GLOBALS['sp_actor'] = 31;
sp_check(IARF_Cal_Database::hide_unviewable_shadow_post_oembed(702) === 702, 'a group member cannot get an oEmbed for the group meeting');

// --- WordPress's guess at the address of a missing page: it must not spell out a hidden event's title.
$guess = static fn($slug) => IARF_Cal_Database::keep_unviewable_event_address('https://calendar.test/event/' . $slug . '/');
$GLOBALS['sp_404'] = true;
$GLOBALS['sp_actor'] = 0;
sp_check($guess('group-meeting') === false, 'a visitor is redirected to the address of a group meeting');
sp_check($guess('open-talk') === 'https://calendar.test/event/open-talk/', 'a visitor is not redirected to an open event');
sp_check($guess('about-us') === 'https://calendar.test/event/about-us/', 'an ordinary redirect was stopped');
sp_check(IARF_Cal_Database::keep_unviewable_event_address(false) === false, 'a cancelled redirect was changed');
$GLOBALS['sp_actor'] = 31;
sp_check($guess('group-meeting') === 'https://calendar.test/event/group-meeting/', 'a group member is not redirected to the group meeting');
$GLOBALS['sp_404'] = false;
$GLOBALS['sp_actor'] = 0;
sp_check($guess('group-meeting') === 'https://calendar.test/event/group-meeting/', 'a redirect away from a page that exists was stopped');

// The plugin's main file is what hooks these functions into WordPress.
$main = file_get_contents($root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/iarf-cal.php');
sp_check(str_contains($main, "add_filter('the_posts', array('IARF_Cal_Database', 'hide_unviewable_shadow_posts'));"), 'the_posts is not filtered by the plugin');
sp_check(str_contains($main, "add_filter('oembed_request_post_id', array('IARF_Cal_Database', 'hide_unviewable_shadow_post_oembed'), 10, 1);"), 'oEmbed requests are not filtered by the plugin');

sp_check(str_contains($main, "add_filter('redirect_canonical', array('IARF_Cal_Database', 'keep_unviewable_event_address'));"), 'the redirect is not filtered by the plugin');

echo "calendar shadow post visibility: all checks passed\n";
