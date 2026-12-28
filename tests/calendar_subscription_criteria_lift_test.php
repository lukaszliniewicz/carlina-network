<?php
/**
 * Saving calendar criteria lifts an earlier unsubscribe from the calendar stream first. When the lift is not stored,
 * the criteria are not saved and the member gets an error. The reconciliation read asks the suppression check about
 * the member the address belongs to.
 *
 * Run with: php tests/calendar_subscription_criteria_lift_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

class WP_REST_Controller {
    public function __construct() {}
}
class WP_REST_Response {
    public $data;
    public $status;
    public function __construct($data = null, $status = 200) {
        $this->data = $data;
        $this->status = $status;
    }
}
class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct($code = '', $message = '', $data = null) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}

$GLOBALS['lift_test'] = array(
    'lift_result' => true,
    'lift_calls' => array(),
    'check_calls' => array(),
    'user' => (object) array('ID' => 7, 'user_email' => 'ann@example.test'),
);

function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function iarf_notification_schedule_action(...$args) { unset($args); return true; }
function register_rest_route(...$args) { unset($args); }
function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function iarf_cal_bump_public_cache_version() {}
function wp_get_current_user() { return $GLOBALS['lift_test']['user']; }
function get_user_meta(...$args) { unset($args); return ''; }
function get_users($args = array()) {
    unset($args);
    return array($GLOBALS['lift_test']['user']);
}
function get_userdata($user_id) {
    return (int) $user_id === 7 ? $GLOBALS['lift_test']['user'] : false;
}

/** The stream lift as the mail-preferences branch defines it: an instance method behind a constructor. */
final class IARF_Email_Member_Subscription_Service {
    public function __construct($suppressions = null) { unset($suppressions); }
    public function lift_stream_unsubscribe($user_id, $stream) {
        $GLOBALS['lift_test']['lift_calls'][] = array((int) $user_id, (string) $stream);
        return $GLOBALS['lift_test']['lift_result'];
    }
}

/** The suppression check as the mail-preferences branch defines it, with the member as its third argument. */
final class IARF_Email_Suppression_Repository {
    public function check($email, $stream, $user_id = 0) {
        $GLOBALS['lift_test']['check_calls'][] = array($email, $stream, $user_id);
        return array('available' => true, 'suppressed' => false, 'reason' => '', 'scope' => '');
    }
    public static function valid_scope($scope) {
        return (string) $scope;
    }
}

final class Lift_Test_Request {
    private array $params;
    public function __construct(array $params) { $this->params = $params; }
    public function get_params() { return $this->params; }
    public function get_json_params() { return $this->params; }
}

require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-subscriptions-controller.php';

function lift_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar criteria lift test failed: {$message}\n");
        exit(1);
    }
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_reminder_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL, user_id INTEGER DEFAULT 0, categories TEXT, organisers TEXT, remind_before INTEGER NOT NULL DEFAULT 0, timezone TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
SQL);
$GLOBALS['wpdb'] = $db;

$controller = new IARF_Cal_REST_Subscriptions_Controller();
$criteria = new Lift_Test_Request(array('categories' => array(3), 'organisers' => array(), 'timezone' => 'UTC'));
$rows_for_ann = static fn() => (int) $db->get_var("SELECT COUNT(*) FROM wp_iarf_cal_subscriptions WHERE email = 'ann@example.test'");

// A lift that is not stored stops the save, and the member is told.
$GLOBALS['lift_test']['lift_result'] = false;
$response = $controller->create_subscription($criteria);
lift_assert($response instanceof WP_Error && 500 === ($response->data['status'] ?? null), 'A lift that is not stored must answer the member with an error.');
lift_assert(array(array(7, 'calendar_subscription')) === $GLOBALS['lift_test']['lift_calls'], 'The lift must be asked for the calendar subscription stream of the saving member.');
lift_assert(0 === $rows_for_ann(), 'Criteria must not be saved when the lift is not stored.');

// A stored lift lets the criteria be saved.
$GLOBALS['lift_test']['lift_result'] = true;
$response = $controller->create_subscription($criteria);
lift_assert($response instanceof WP_REST_Response && 200 === $response->status, 'A stored lift must let the criteria be saved.');
lift_assert(1 === $rows_for_ann() && 7 === (int) $db->get_var("SELECT user_id FROM wp_iarf_cal_subscriptions WHERE email = 'ann@example.test'"), 'The saved criteria must belong to the saving member.');

// Saving the automatic reminder rule lifts it in the same way.
$rule = new Lift_Test_Request(array('categories' => array(3), 'organisers' => array(), 'remind_before' => 60, 'timezone' => 'UTC'));
$rules_for_ann = static fn() => (int) $db->get_var("SELECT COUNT(*) FROM wp_iarf_cal_reminder_subscriptions WHERE email = 'ann@example.test'");
$GLOBALS['lift_test']['lift_calls'] = array();
$GLOBALS['lift_test']['lift_result'] = false;
$response = $controller->create_reminder_subscription($rule);
lift_assert($response instanceof WP_Error && 0 === $rules_for_ann(), 'A reminder rule must not be saved when the lift is not stored.');
$GLOBALS['lift_test']['lift_result'] = true;
$response = $controller->create_reminder_subscription($rule);
lift_assert($response instanceof WP_REST_Response && 1 === $rules_for_ann(), 'A stored lift must let the reminder rule be saved.');
lift_assert(array(array(7, 'calendar_subscription'), array(7, 'calendar_subscription')) === $GLOBALS['lift_test']['lift_calls'], 'The reminder rule must lift the calendar stream of the saving member.');

// The reconciliation read asks the suppression check about the member the address belongs to.
$reconciliation = $controller->get_reconciliation(new Lift_Test_Request(array('email' => 'ann@example.test')));
lift_assert($reconciliation instanceof WP_REST_Response, 'The reconciliation read must answer.');
lift_assert(array(array('ann@example.test', 'calendar_subscription', 7)) === $GLOBALS['lift_test']['check_calls'], 'The suppression check must receive the member of the address as its third argument.');

// A reminder from the rule stays in the stream that one click stops. One set by hand, or by a group, does not.
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/traits/trait-iarf-cal-notification-reminders.php';
final class Lift_Test_Reminders { use IARF_Cal_Notification_Reminders_Trait; }
$row = static fn(string $type, int $lead) => (object) array('type' => $type, 'remind_before' => $lead);
$active = (object) array('status' => 'active', 'remind_before' => 60);
$stopped = (object) array('status' => 'unsubscribed', 'remind_before' => 60);
lift_assert('calendar_subscription' === Lift_Test_Reminders::reminder_mail_stream($row('individual', 60), $active), 'A reminder from the rule belongs to the calendar stream.');
lift_assert('reminder' === Lift_Test_Reminders::reminder_mail_stream($row('individual', 1440), $active), 'A reminder set by hand with another lead is an ordinary reminder.');
lift_assert('reminder' === Lift_Test_Reminders::reminder_mail_stream($row('individual', 60), null), 'A reminder set by hand without a rule is an ordinary reminder.');
lift_assert('reminder' === Lift_Test_Reminders::reminder_mail_stream($row('individual', 60), $stopped), 'A stopped rule does not claim a reminder set by hand.');
lift_assert('reminder' === Lift_Test_Reminders::reminder_mail_stream($row('group', 60), $active), 'A group reminder is an ordinary reminder.');

echo "Calendar criteria lift test passed.\n";
