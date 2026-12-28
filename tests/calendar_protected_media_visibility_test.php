<?php
/**
 * Protected event images are for approved accounts that may open the event. A signed link keeps working only
 * while its account is approved, and an account that is not approved gets no protected image, as an anonymous
 * visitor does not.
 *
 * Run with: php tests/calendar_protected_media_visibility_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar';

if (!defined('ABSPATH')) {
    define('ABSPATH', $root . '/');
}

$GLOBALS['pm'] = array(
    'actor'       => 0,
    'approved'    => array(31, 41, 50, 60, 77, 80),
    'site_admins' => array(1),
    'editors'     => array(1, 24, 50),
    'members'     => array(7 => array(23, 31, 41)),
);

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function add_filter($hook, $callback, $priority = 10, $accepted_args = 1) { return true; }
function apply_filters($hook, $value, ...$args) { return $value; }
function get_option($name, $default = false) { return $default; }
function get_current_user_id() { return (int) $GLOBALS['pm']['actor']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can($user_id, $capability) {
    return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && in_array((int) $user_id, $GLOBALS['pm']['editors'], true);
}
function current_user_can($capability) { return user_can(get_current_user_id(), $capability); }
function iarf_user_is_approved($user_id) {
    $user_id = (int) $user_id;
    return in_array($user_id, $GLOBALS['pm']['site_admins'], true) || in_array($user_id, $GLOBALS['pm']['approved'], true);
}
function groups_is_user_member($user_id, $group_id) {
    return in_array((int) $user_id, $GLOBALS['pm']['members'][(int) $group_id] ?? array(), true);
}
function groups_is_user_admin($user_id, $group_id) { return false; }
function groups_is_user_mod($user_id, $group_id) { return false; }
function groups_get_user_groups($user_id) { return array('groups' => array()); }
function absint($value) { return abs((int) $value); }
function esc_sql($value) { return addslashes((string) $value); }

$GLOBALS['wpdb'] = new stdClass();
$GLOBALS['wpdb']->prefix = 'wp_';

require_once $calendar . '/includes/class-iarf-cal-database.php';
require_once $calendar . '/includes/class-iarf-cal-protected-media.php';

function pm_check(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function pm_event(int $id, string $status, array $extra = array()): object {
    return (object) array_merge(array(
        'id' => $id,
        'slug' => 'event-' . $id,
        'status' => $status,
        'event_type' => 'single',
        'created_by' => 0,
        'allowed_users' => '',
        'working_group_id' => 0,
    ), $extra);
}

/** Whether the protected image of the event may be served to the viewer. */
function pm_can_view(object $event, int $viewer): bool {
    $GLOBALS['pm']['actor'] = $viewer;
    $method = new ReflectionMethod('IARF_Cal_Protected_Media', 'viewer_can_view');
    return (bool) $method->invoke(null, $event, $viewer);
}

$group_approved = pm_event(10, 'approved', array('working_group_id' => 7));
$group_pending = pm_event(11, 'pending', array('working_group_id' => 7));
$named = pm_event(12, 'approved', array('allowed_users' => '31,77', 'created_by' => 80));
$trashed = pm_event(13, 'trash');
$public = pm_event(14, 'approved');

$cases = array(
    // Approved group event: approved members and editors may see the image.
    array($group_approved, 31, true),
    array($group_approved, 41, true),
    array($group_approved, 50, true),
    array($group_approved, 60, false),
    array($group_approved, 0, false),
    // An account that is not approved gets nothing, even as a member or an editor.
    array($group_approved, 23, false),
    array($group_approved, 24, false),

    // Pending group event: only approved editors and administrators.
    array($group_pending, 50, true),
    array($group_pending, 1, true),
    array($group_pending, 31, false),
    array($group_pending, 24, false),

    // Named users: the list and the author, as approved accounts.
    array($named, 31, true),
    array($named, 80, true),
    array($named, 41, false),
    array($named, 22, false),

    // Trashed events are for nobody.
    array($trashed, 50, false),
    array($trashed, 1, false),

    // Public approved event: an approved account may see the image; a visitor and an account that is not approved may not.
    array($public, 31, true),
    array($public, 22, false),
    array($public, 0, false),
);

foreach ($cases as [$event, $viewer, $expected]) {
    $label = "event {$event->id} as viewer $viewer";
    pm_check(pm_can_view($event, $viewer) === $expected, "$label should be " . ($expected ? 'served' : 'refused'));
}

// A signed link stops working when its account is withdrawn from approval.
pm_check(pm_can_view($named, 31) === true, 'the listed member should be served before withdrawal');
$GLOBALS['pm']['approved'] = array_values(array_diff($GLOBALS['pm']['approved'], array(31)));
pm_check(pm_can_view($named, 31) === false, 'a withdrawn account should lose the protected image');

echo "calendar protected media visibility: ok\n";
