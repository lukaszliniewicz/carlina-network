<?php
/**
 * A cancelled occurrence stays in the trash, so its series can show it as cancelled. Only approved staff may read
 * that row in the edit context. An account that is not approved gets the same 404 as for an unknown event.
 *
 * Run with: php tests/calendar_trashed_occurrence_read_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$calendar_includes = $root . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes';

// Accounts. Approval is what the Network decides; site administrators are approved by policy.
$GLOBALS['to'] = array(
    'actor'       => 0,
    'approved'    => array(31, 50),
    'site_admins' => array(1),
    'editors'     => array(1, 24, 50),
);

function get_current_user_id() { return (int) $GLOBALS['to']['actor']; }
function is_user_logged_in() { return get_current_user_id() > 0; }
function user_can($user_id, $capability) {
    return in_array($capability, array('edit_posts', 'edit_others_posts'), true) && in_array((int) $user_id, $GLOBALS['to']['editors'], true);
}
function current_user_can($capability) { return user_can(get_current_user_id(), $capability); }
function iarf_user_is_approved($user_id) {
    $user_id = (int) $user_id;
    return in_array($user_id, $GLOBALS['to']['site_admins'], true) || in_array($user_id, $GLOBALS['to']['approved'], true);
}
function groups_is_user_member($user_id, $group_id) { return false; }
function groups_is_user_admin($user_id, $group_id) { return false; }
function groups_is_user_mod($user_id, $group_id) { return false; }
function groups_get_user_groups($user_id) { return array('groups' => array()); }
function get_option($name, $default = false) { return $default; }
function wp_unslash($value) { return $value; }
function apply_filters($hook, $value, ...$args) { return $value; }

require_once $root . '/tests/fixtures/calendar-multisession-database.php';

if (!class_exists('WP_REST_Server')) {
    final class WP_REST_Server {
        public const READABLE = 'GET';
        public const CREATABLE = 'POST';
        public const EDITABLE = 'POST, PUT, PATCH';
        public const DELETABLE = 'DELETE';
    }
}

// The series header the controller reads for the trashed row: its slot is a cancelled occurrence.
if (!class_exists('IARF_Cal_Worship_Series_Storage')) {
    final class IARF_Cal_Worship_Series_Storage {
        public static function find_for_series($recurrence_id) {
            return array('slots' => array(array('event_id' => 40, 'cancelled' => true)));
        }
    }
}

require_once $root . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require_once $calendar_includes . '/class-iarf-cal-database.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-store.php';
require_once $calendar_includes . '/class-iarf-cal-multisession-command.php';
require_once $calendar_includes . '/rest-api/class-iarf-cal-rest-events-controller.php';

final class Trashed_Read_Controller extends IARF_Cal_REST_Events_Controller {
}

function tr_check(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

calendar_save_reset();
$GLOBALS['wpdb']->tables['wp_iarf_cal_events'] = array(
    calendar_save_event_row(40, array(
        'title' => 'Cancelled session',
        'slug' => 'cancelled-session',
        'status' => 'trash',
        'event_type' => 'single',
        'parent_id' => 0,
        'recurrence_id' => 'series-1',
        'created_by' => 0,
        'allowed_users' => null,
        'working_group_id' => 0,
    )),
);

$controller = (new ReflectionClass(Trashed_Read_Controller::class))->newInstanceWithoutConstructor();

/** The permission answer for a single-event read: true, or the error the route returns. */
function tr_read(object $controller, int $viewer, string $context) {
    $GLOBALS['to']['actor'] = $viewer;
    return $controller->get_item_permissions_check(new Calendar_Save_Request(array('id' => 40, 'context' => $context)));
}

$cases = array(
    array(1, 'edit', true),    // site administrator
    array(50, 'edit', true),   // approved editor
    array(24, 'edit', false),  // editor whose account is not approved
    array(31, 'edit', false),  // approved member who is not staff
    array(0, 'edit', false),   // visitor
    array(50, 'view', false),  // staff read in the ordinary view context
);

foreach ($cases as [$viewer, $context, $expected]) {
    $result = tr_read($controller, $viewer, $context);
    $label = "viewer $viewer in the $context context";
    if ($expected) {
        tr_check(true === $result, "$label should be read");
    } else {
        tr_check($result instanceof WP_Error && 404 === ($result->get_error_data()['status'] ?? null), "$label should be the 404 for an unknown event");
    }
}

echo "calendar trashed occurrence read: ok\n";
