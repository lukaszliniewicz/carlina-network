<?php

declare(strict_types=1);
if ( ! function_exists( 'get_date_from_gmt' ) ) {
    function get_date_from_gmt( string $string, string $format = 'Y-m-d H:i:s' ): string {
        $datetime = date_create( $string, new DateTimeZone( 'UTC' ) );
        if ( false === $datetime ) return gmdate( $format, 0 );
        $datetime->setTimezone( new DateTimeZone( 'Europe/Warsaw' ) );
        return $datetime->format( $format );
    }
}

// The shadow post of an event shows the event's picture as its featured image only while the event is public.
$root = dirname(__DIR__);
$calendar_includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

define('ABSPATH', $root . '/');

class WP_Error {
    public function __construct($code = '', $message = '') {
    }
}

function is_wp_error($value) {
    return $value instanceof WP_Error;
}

function apply_filters($hook, $value, ...$args) {
    return $value;
}

function add_action(...$args) {
    return true;
}

function add_filter(...$args) {
    return true;
}

function wp_trim_words($text) {
    return (string) $text;
}

function get_post($post_id) {
    return (object) array('ID' => (int) $post_id, 'post_name' => 'shadow-slug');
}

function wp_update_post($post_data) {
    $GLOBALS['shadow_calls'][] = array('update_post', (int) $post_data['ID']);
    return (int) $post_data['ID'];
}

function wp_insert_post($post_data) {
    return 501;
}

function set_post_thumbnail($post_id, $image_id) {
    $GLOBALS['shadow_calls'][] = array('set_thumbnail', (int) $post_id, (int) $image_id);
    return true;
}

function delete_post_thumbnail($post_id) {
    $GLOBALS['shadow_calls'][] = array('delete_thumbnail', (int) $post_id);
    return true;
}

// The real rule from calendar helpers: approved, not a group event, not restricted to listed users.
function iarf_cal_event_image_is_public($event) {
    return isset($event->status)
        && 'approved' === (string) $event->status
        && empty($event->working_group_id)
        && empty($event->allowed_users);
}

class FakeShadowWpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $event = null;

    public function prepare($query, ...$args) {
        return (string) $query;
    }

    public function get_row($query) {
        return $this->event;
    }

    public function get_results($query) {
        return array();
    }

    public function update($table, $data, $where) {
        return 1;
    }
}

$wpdb = new FakeShadowWpdb();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['shadow_calls'] = array();

require_once $calendar_includes . '/class-iarf-cal-database.php';

function shadow_event($status, $image_id, $working_group_id = 0, $allowed_users = '') {
    return (object) array(
        'id' => 10,
        'event_type' => 'standalone',
        'parent_id' => 0,
        'title' => 'Event',
        'slug' => 'shadow-slug',
        'description' => '',
        'status' => $status,
        'image_id' => $image_id,
        'working_group_id' => $working_group_id,
        'allowed_users' => $allowed_users,
        'created_by' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'wp_post_id' => 500,
    );
}

function shadow_check($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "Calendar shadow thumbnail test failed: {$message}\n");
        exit(1);
    }
}

function shadow_sync($event) {
    $GLOBALS['wpdb']->event = $event;
    $GLOBALS['shadow_calls'] = array();
    IARF_Cal_Database::sync_shadow_post(10);
    return $GLOBALS['shadow_calls'];
}

$checks = 0;

$public = shadow_sync(shadow_event('approved', 40));
shadow_check(in_array(array('set_thumbnail', 500, 40), $public, true), 'a public event shows its picture on the shadow post');
$checks++;

$group = shadow_sync(shadow_event('approved', 40, 7));
shadow_check(in_array(array('delete_thumbnail', 500), $group, true) && !in_array('set_thumbnail', array_column($group, 0), true), 'a group event does not show its picture on the shadow post');
$checks++;

$restricted = shadow_sync(shadow_event('approved', 40, 0, 'member-list'));
shadow_check(in_array(array('delete_thumbnail', 500), $restricted, true) && !in_array('set_thumbnail', array_column($restricted, 0), true), 'a restricted event does not show its picture on the shadow post');
$checks++;

$pending = shadow_sync(shadow_event('pending', 40));
shadow_check(in_array(array('delete_thumbnail', 500), $pending, true) && !in_array('set_thumbnail', array_column($pending, 0), true), 'a pending event does not show its picture on the shadow post');
$checks++;

$no_picture = shadow_sync(shadow_event('approved', 0));
shadow_check(in_array(array('delete_thumbnail', 500), $no_picture, true), 'an event without a picture has no featured image');
$checks++;

echo "Calendar shadow thumbnail test passed ({$checks} checks).\n";
