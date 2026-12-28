<?php

declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);

function sanitize_email($email) { return strtolower(trim((string) $email)); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
// The worship query registers its cache-invalidation hooks at load time; this
// harness only exercises the projection, so the registrations are ignored.
function add_action(...$args) { unset($args); }

final class Calendar_Projection_Fake_Wpdb {
    public $prefix = 'wp_';
    public $rows = [];

    public function prepare($query, ...$args) {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        foreach ($args as $arg) {
            $replacement = "'" . addslashes((string) $arg) . "'";
            $query = preg_replace('/%[sd]/', $replacement, $query, 1);
        }
        return $query;
    }

    public function get_row($query) {
        preg_match("/email = '([^']+)'/i", $query, $matches);
        $email = stripslashes($matches[1] ?? '');
        foreach ($this->rows as $row) {
            if ((string) $row->email === $email) return $row;
        }
        return null;
    }
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';

function calendar_projection_assert($condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar subscription projection test failed: {$message}\n");
        exit(1);
    }
}

$wpdb = new Calendar_Projection_Fake_Wpdb();
$wpdb->rows[] = (object) [
    'email' => 'member@example.test',
    'status' => 'active',
    'categories' => '7,7,12,0,not-a-category',
    'organisers' => 'Working Group, Working Group, Board',
    'timezone' => 'Europe/Warsaw',
    'token' => str_repeat('T', 32),
];
$GLOBALS['wpdb'] = $wpdb;

$projection = IARF_Cal_Database::get_subscription_projection_by_email('MEMBER@example.test');
calendar_projection_assert($projection['present'] === true, 'matching row is projected');
calendar_projection_assert($projection['status'] === 'active' && $projection['criteria_active'] === true, 'active criteria are distinguished from delivery state');
calendar_projection_assert($projection['category_ids'] === [7, 12], 'category IDs are normalized, deduplicated, and invalid values removed');
calendar_projection_assert($projection['organiser_names'] === ['Working Group', 'Board'], 'organiser names are normalized and deduplicated');
calendar_projection_assert($projection['timezone'] === 'Europe/Warsaw', 'valid timezone is retained');
calendar_projection_assert($projection['selection_summary']['selected_count'] === 4, 'selection summary contains bounded counts');
calendar_projection_assert(!preg_match('/member@example|token|T{32}/i', json_encode($projection)), 'projection exposes neither recipient email nor unsubscribe token');

$missing = IARF_Cal_Database::get_subscription_projection_by_email('missing@example.test');
calendar_projection_assert($missing['present'] === false && $missing['criteria_active'] === false, 'missing row is safely represented as inactive criteria');
calendar_projection_assert($missing['category_ids'] === [] && $missing['organiser_names'] === [], 'missing row exposes no arbitrary subscription data');

$wpdb->rows[0]->status = 'unsubscribed';
$inactive = IARF_Cal_Database::get_subscription_projection_by_email('member@example.test');
calendar_projection_assert($inactive['present'] === true && $inactive['criteria_active'] === false, 'unsubscribed criteria remain present but inactive');

$controller = file_get_contents(dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/rest-api/class-iarf-cal-rest-subscriptions-controller.php');
calendar_projection_assert(false !== strpos($controller, "'/subscriptions/me'"), 'authenticated self-read route is registered separately');
calendar_projection_assert(false !== strpos($controller, "'permission_callback' => array(\$this, 'authenticated_permission_check')"), 'self-read route uses authenticated permission');
calendar_projection_assert(false !== strpos($controller, "'/subscriptions/reconciliation'"), 'admin reconciliation route is registered');
calendar_projection_assert(false !== strpos($controller, "'permission_callback' => array(\$this, 'admin_permission_check')"), 'reconciliation route remains admin-only');
calendar_projection_assert(false !== strpos($controller, "'methods' => WP_REST_Server::CREATABLE"), 'reconciliation uses a POST body rather than a recipient address in a GET URL');
calendar_projection_assert(false !== strpos($controller, "method_exists(\$request, 'get_json_params')"), 'reconciliation reads the recipient address only from the JSON body');
$reconciliation_start = strpos($controller, 'public function get_reconciliation');
$reconciliation_end = strpos($controller, 'private function unambiguous_user_id', $reconciliation_start ?: 0);
$reconciliation_source = false !== $reconciliation_start && false !== $reconciliation_end
    ? substr($controller, $reconciliation_start, $reconciliation_end - $reconciliation_start)
    : '';
calendar_projection_assert('' !== $reconciliation_source && false === strpos($reconciliation_source, "\$request->get_params()"), 'reconciliation does not merge recipient-bearing URL parameters');
calendar_projection_assert(false !== strpos($controller, "\$matched_user_id = \$this->unambiguous_user_id(\$email)") && false !== strpos($controller, "'matched_user_id' => \$matched_user_id"), 'reconciliation reports only an unambiguous matched user ID');
calendar_projection_assert(false === strpos($controller, "'token' => \$projection"), 'projection response does not expose Calendar token fields');

echo "Calendar subscription projection test passed.\n";
