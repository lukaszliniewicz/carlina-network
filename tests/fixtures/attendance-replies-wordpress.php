<?php
/**
 * WordPress and BuddyPress functions for the attendance replies tests. Membership, administration and moderation are read
 * from the same wp_bp_groups_members rows as the stand-in database, so one scenario has one set of facts.
 */
declare(strict_types=1);

$GLOBALS['att'] = [];

function att_wordpress_reset(): void {
    $GLOBALS['att'] = [
        'user'        => 0,
        'site_admins' => [],
        'editors'     => [],
        'approved'    => [],
        'names'       => [],
        'groupmeta'   => [],
        'cache_calls' => 0,
        'cached_ids'  => [],
        'options'     => [ 'iarf_personal_meetings_db_version' => IARF_Personal_Meetings_Migration::VERSION ],
    ];
}

if (!class_exists('WP_Error')) {
    class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public $data = null) {}

        public function get_error_code(): string {
            return $this->code;
        }

        public function get_error_message(): string {
            return $this->message;
        }

        public function get_error_data() {
            return $this->data;
        }
    }
}

/** A request as the controller reads it: URL parameters and body parameters, by name. */
final class Attendance_Test_Request {
    public function __construct(private array $params = []) {}

    public function get_param(string $name) {
        return $this->params[$name] ?? null;
    }
}

function get_current_user_id(): int {
    return (int) $GLOBALS['att']['user'];
}

function is_user_logged_in(): bool {
    return get_current_user_id() > 0;
}

function att_as(int $user_id): void {
    $GLOBALS['att']['user'] = $user_id;
}

function get_option($name, $default = false) {
    return $GLOBALS['att']['options'][$name] ?? $default;
}

function update_option($name, $value, $autoload = null): bool {
    $GLOBALS['att']['options'][$name] = $value;
    return true;
}

function add_action(...$args): bool {
    $GLOBALS['att_hooks'][] = $args;
    return true;
}

function iarf_network_name(): string {
    return 'IARF Network';
}

/** The accounts of the scenario by email, for the personal data register. */
function get_user_by(string $field, $value) {
    $id = 'email' === $field ? (int) ( $GLOBALS['att_emails'][ $value ] ?? 0 ) : 0;
    return $id > 0 ? (object) [ 'ID' => $id ] : false;
}

function add_filter(...$args): bool {
    return true;
}

function do_action(...$args): void {
}

function apply_filters($hook, $value, ...$args) {
    return $value;
}

function current_time($type, $gmt = false): string {
    return gmdate('Y-m-d H:i:s');
}

function __($text, $domain = 'default'): string {
    return (string) $text;
}

function sanitize_key($value): string {
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value));
}

function absint($value): int {
    return abs((int) $value);
}

function sanitize_text_field($value): string {
    return trim((string) $value);
}

function rest_ensure_response($value) {
    return $value;
}

function is_wp_error($value): bool {
    return $value instanceof WP_Error;
}

function user_can($user_id, $capability): bool {
    $user_id = (int) $user_id;
    if (in_array($user_id, $GLOBALS['att']['site_admins'], true)) {
        return true;
    }
    return 'manage_options' !== $capability && in_array($user_id, $GLOBALS['att']['editors'], true);
}

function is_super_admin($user_id = 0): bool {
    return in_array((int) $user_id, $GLOBALS['att']['site_admins'], true);
}

function iarf_user_is_approved($user_id): bool {
    return in_array((int) $user_id, $GLOBALS['att']['approved'], true);
}

function bp_core_get_user_displayname($user_id): string {
    return $GLOBALS['att']['names'][(int) $user_id] ?? 'Member ' . (int) $user_id;
}

function get_avatar_url($user_id, $args = []): string {
    return 'https://example.test/avatar/' . (int) $user_id . '/' . (int) ($args['size'] ?? 96);
}

function cache_users($user_ids): void {
    $GLOBALS['att']['cache_calls']++;
    $GLOBALS['att']['cached_ids'] = array_merge($GLOBALS['att']['cached_ids'], array_map('intval', (array) $user_ids));
}

function buddypress(): object {
    return (object) ['groups' => (object) ['table_name_members' => 'wp_bp_groups_members']];
}

function groups_get_groupmeta($group_id, $key, $single = false) {
    return $GLOBALS['att']['groupmeta'][(int) $group_id][$key] ?? '';
}

/** One membership flag of a user in a group: 1 when the row says so and the member is not banned. */
function att_group_flag(int $user_id, int $group_id, string $column): bool {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        'SELECT is_confirmed, is_banned, is_admin, is_mod FROM wp_bp_groups_members WHERE group_id = %d AND user_id = %d',
        $group_id,
        $user_id
    ));
    if (!is_object($row) || 1 !== (int) $row->is_confirmed || 1 === (int) $row->is_banned) {
        return false;
    }
    return 1 === (int) $row->{$column};
}

function groups_is_user_member($user_id, $group_id): bool {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        'SELECT is_confirmed, is_banned FROM wp_bp_groups_members WHERE group_id = %d AND user_id = %d',
        (int) $group_id,
        (int) $user_id
    ));
    return is_object($row) && 1 === (int) $row->is_confirmed && 0 === (int) $row->is_banned;
}

function groups_is_user_admin($user_id, $group_id): bool {
    return att_group_flag((int) $user_id, (int) $group_id, 'is_admin');
}

function groups_is_user_mod($user_id, $group_id): bool {
    return att_group_flag((int) $user_id, (int) $group_id, 'is_mod');
}
