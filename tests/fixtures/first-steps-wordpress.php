<?php
/**
 * Stand-ins for the WordPress and BuddyPress functions the first-steps service and routes read. User meta and options fire the
 * same added and updated actions WordPress fires, and only when WordPress would, so the real security-core.php approval chain
 * runs on top of them. Groups follow BuddyPress's rules that matter here: hidden groups are listed only to their administrators
 * and to the member themselves, a join records a joined_group activity entry the way groups_join_group() does, and no mail or
 * notification is sent by a join.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
}

$GLOBALS['fs'] = [
    'meta' => [], 'options' => [], 'hooks' => [], 'users' => [], 'caps' => [], 'current' => 0, 'mid' => 1,
    'groups' => [], 'members' => [], 'joins' => [], 'join_result' => [], 'activity' => [], 'mails' => [],
    'avatars' => [], 'prefs' => [], 'bp_groups' => true, 'per_page_default' => 20,
];

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private string $code;
        private string $message;
        private array $data;

        public function __construct($code = '', $message = '', $data = [])
        {
            $this->code = (string) $code;
            $this->message = (string) $message;
            $this->data = is_array($data) ? $data : [];
        }

        public function get_error_code(): string
        {
            return $this->code;
        }

        public function get_error_message(): string
        {
            return $this->message;
        }

        public function get_error_data($code = ''): array
        {
            return $this->data;
        }
    }
}

function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

function add_filter($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['fs']['hooks'][$hook][$priority][] = [$callback, $accepted_args];
    return true;
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    return add_filter($hook, $callback, $priority, $accepted_args);
}

function do_action($hook, ...$args): void
{
    $priorities = $GLOBALS['fs']['hooks'][$hook] ?? [];
    ksort($priorities);
    foreach ($priorities as $callbacks) {
        foreach ($callbacks as [$callback, $accepted]) {
            call_user_func_array($callback, array_slice($args, 0, $accepted));
        }
    }
}

function get_user_meta($user_id, $key = '', $single = false)
{
    $value = $GLOBALS['fs']['meta'][(int) $user_id][$key] ?? null;
    if ($value === null) {
        return $single ? '' : [];
    }
    return $single ? $value : [$value];
}

/** WordPress adds a row, fires added_user_meta, and refuses a second row for a unique key without firing. */
function add_user_meta($user_id, $key, $value, $unique = false)
{
    $user_id = (int) $user_id;
    if ($unique && array_key_exists($key, $GLOBALS['fs']['meta'][$user_id] ?? [])) {
        return false;
    }
    do_action('add_user_meta', $user_id, $key, $value);
    $GLOBALS['fs']['meta'][$user_id][$key] = $value;
    $meta_id = $GLOBALS['fs']['mid']++;
    do_action('added_user_meta', $meta_id, $user_id, $key, $value);
    return $meta_id;
}

/** WordPress adds the key when it is absent, whatever the previous value; it returns false when nothing changes. */
function update_user_meta($user_id, $key, $value, $prev_value = '')
{
    $user_id = (int) $user_id;
    if (!array_key_exists($key, $GLOBALS['fs']['meta'][$user_id] ?? [])) {
        return add_user_meta($user_id, $key, $value);
    }
    $current = $GLOBALS['fs']['meta'][$user_id][$key];
    if (!empty($prev_value) && serialize($current) !== serialize($prev_value)) {
        return false;
    }
    if (serialize($current) === serialize($value)) {
        return false;
    }
    do_action('update_user_meta', $GLOBALS['fs']['mid']++, $user_id, $key, $value);
    $GLOBALS['fs']['meta'][$user_id][$key] = $value;
    do_action('updated_user_meta', $GLOBALS['fs']['mid']++, $user_id, $key, $value);
    return true;
}

function delete_user_meta($user_id, $key)
{
    unset($GLOBALS['fs']['meta'][(int) $user_id][$key]);
    return true;
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['fs']['options']) ? $GLOBALS['fs']['options'][$name] : $default;
}

function update_option($name, $value, $autoload = null): bool
{
    if (array_key_exists($name, $GLOBALS['fs']['options']) && serialize($GLOBALS['fs']['options'][$name]) === serialize($value)) {
        return false;
    }
    $GLOBALS['fs']['options'][$name] = $value;
    return true;
}

function get_userdata($user_id)
{
    return $GLOBALS['fs']['users'][(int) $user_id] ?? false;
}

function user_can($user_id, $capability): bool
{
    return in_array($capability, $GLOBALS['fs']['caps'][(int) $user_id] ?? [], true);
}

function is_super_admin($user_id): bool
{
    return false;
}

function current_user_can($capability): bool
{
    return user_can(get_current_user_id(), $capability);
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['fs']['current'];
}

function is_user_logged_in(): bool
{
    return get_current_user_id() > 0;
}

function sanitize_key($key): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function current_time($type, $gmt = 0): string
{
    return gmdate('Y-m-d H:i:s');
}

function wp_specialchars_decode($text, $flags = ENT_QUOTES): string
{
    return htmlspecialchars_decode((string) $text, $flags);
}

function sanitize_text_field($text): string
{
    return trim(strip_tags((string) $text));
}

function wp_json_encode($value, $options = 0, $depth = 512)
{
    return json_encode($value, $options, $depth);
}

function __($text, $domain = 'default'): string
{
    return $text;
}

function bp_is_active($component): bool
{
    return $GLOBALS['fs']['bp_groups'] && 'groups' === $component;
}

function bp_get_user_has_avatar($user_id): bool
{
    return (bool) ($GLOBALS['fs']['avatars'][(int) $user_id] ?? false);
}

function bp_core_current_time(): string
{
    return gmdate('Y-m-d H:i:s');
}

function iarf_notification_get_preferences($user_id, $persist_migration = true): array
{
    return ['email_frequency' => $GLOBALS['fs']['prefs'][(int) $user_id] ?? 'immediate'];
}

/** Why a member is in a group: of their own, or through the group above it. Nothing recorded reads as neither. */
final class IARF_Group_Hierarchy_Service
{
    public static function instance(): self
    {
        return new self();
    }

    public function has_direct_grant($group_id, $user_id): bool
    {
        return in_array('direct', $GLOBALS['fs']['grants'][(int) $group_id][(int) $user_id] ?? [], true);
    }

    public function has_inherited_grant($group_id, $user_id): bool
    {
        return in_array('parent', $GLOBALS['fs']['grants'][(int) $group_id][(int) $user_id] ?? [], true);
    }

    public function add_direct_grant($group_id, $user_id): bool
    {
        $GLOBALS['fs']['grants'][(int) $group_id][(int) $user_id][] = 'direct';
        return true;
    }
}

/** The group, or an object with id 0 when there is none, as groups_get_group() returns. */
function groups_get_group($group_id)
{
    $group = $GLOBALS['fs']['groups'][(int) $group_id] ?? null;
    return $group ? clone $group : (object) ['id' => 0, 'name' => '', 'slug' => '', 'status' => 'public'];
}

/** The listing: hidden groups only when asked for, alphabetical when asked, and a page of the default size unless per_page is false. */
function groups_get_groups($args = '')
{
    $args = is_array($args) ? $args : [];
    $groups = [];
    foreach ($GLOBALS['fs']['groups'] as $group) {
        if (empty($args['show_hidden']) && 'hidden' === $group->status) {
            continue;
        }
        $groups[] = clone $group;
    }
    if (($args['type'] ?? '') === 'alphabetical') {
        usort($groups, static fn(object $a, object $b): int => strcmp($a->name, $b->name));
    }
    $per_page = array_key_exists('per_page', $args) ? $args['per_page'] : $GLOBALS['fs']['per_page_default'];
    if (!empty($per_page)) {
        $groups = array_slice($groups, 0, (int) $per_page);
    }
    return ['groups' => $groups, 'total' => count($groups)];
}

/** The ids of the member's groups. As BP_Groups_Member::get_group_ids(), hidden groups show only to the member. */
function groups_get_user_groups($user_id = 0, $pag_num = 0, $pag_page = 0)
{
    $user_id = (int) $user_id;
    $ids = [];
    foreach ($GLOBALS['fs']['members'] as $group_id => $users) {
        if (!isset($users[$user_id])) {
            continue;
        }
        $group = $GLOBALS['fs']['groups'][$group_id] ?? null;
        if ($group && 'hidden' === $group->status && $user_id !== get_current_user_id()) {
            continue;
        }
        $ids[] = (int) $group_id;
    }
    return ['groups' => $ids, 'total' => count($ids)];
}

function groups_is_user_member($user_id, $group_id): bool
{
    return isset($GLOBALS['fs']['members'][(int) $group_id][(int) $user_id]);
}

/**
 * As groups_join_group(): a join that is already in place returns true; a new member row is saved, a joined_group activity
 * entry is recorded (hidden from the whole site unless the group is public) and the groups_join_group action fires. A test
 * sets join_result to 'false' or 'throw' to make one group fail.
 */
function groups_join_group($group_id, $user_id = 0)
{
    $group_id = (int) $group_id;
    $user_id  = (int) $user_id;
    $GLOBALS['fs']['joins'][] = [$group_id, $user_id];

    $behaviour = $GLOBALS['fs']['join_result'][$group_id] ?? 'ok';
    if ('throw' === $behaviour) {
        throw new RuntimeException('The group refused the member.');
    }
    if ('false' === $behaviour || !isset($GLOBALS['fs']['groups'][$group_id])) {
        return false;
    }
    if (groups_is_user_member($user_id, $group_id)) {
        return true;
    }

    $GLOBALS['fs']['members'][$group_id][$user_id] = true;
    $group = $GLOBALS['fs']['groups'][$group_id];
    $GLOBALS['fs']['activity'][] = ['type' => 'joined_group', 'group_id' => $group_id, 'user_id' => $user_id, 'hide_sitewide' => 'public' !== $group->status];
    do_action('groups_join_group', $group_id, $user_id, $group);
    return true;
}

/** Removes a group and its memberships, then fires groups_delete_group as BuddyPress does. */
function groups_delete_group($group_id): void
{
    unset($GLOBALS['fs']['groups'][(int) $group_id], $GLOBALS['fs']['members'][(int) $group_id]);
    do_action('groups_delete_group', (int) $group_id);
}

/** Records a call that a join must never make: a mail, a notification or an invitation. */
function fs_record_mail(string $function): void
{
    $GLOBALS['fs']['mails'][] = $function;
}

function wp_mail(...$args): bool
{
    fs_record_mail('wp_mail');
    return true;
}

function bp_notifications_add_notification($args = []): int
{
    fs_record_mail('bp_notifications_add_notification');
    return 1;
}

function iarf_send_notification_email($args = []): bool
{
    fs_record_mail('iarf_send_notification_email');
    return true;
}

function iarf_send_approval_welcome_email($user_id): bool
{
    fs_record_mail('iarf_send_approval_welcome_email');
    return true;
}

function groups_send_invitation(...$args): bool
{
    fs_record_mail('groups_send_invitation');
    return true;
}

/** Clears everything a scenario may have written, keeping the functions above. */
function fs_reset(): void
{
    $GLOBALS['fs']['meta'] = [];
    $GLOBALS['fs']['options'] = [];
    $GLOBALS['fs']['users'] = [];
    $GLOBALS['fs']['caps'] = [];
    $GLOBALS['fs']['current'] = 0;
    $GLOBALS['fs']['groups'] = [];
    $GLOBALS['fs']['members'] = [];
    $GLOBALS['fs']['joins'] = [];
    $GLOBALS['fs']['join_result'] = [];
    $GLOBALS['fs']['activity'] = [];
    $GLOBALS['fs']['mails'] = [];
    $GLOBALS['fs']['avatars'] = [];
    $GLOBALS['fs']['prefs'] = [];
    $GLOBALS['fs']['bp_groups'] = true;
    $GLOBALS['fs']['per_page_default'] = 20;
}

function fs_user(int $id, array $meta = [], array $caps = [], string $registered = '2026-07-01 00:00:00'): void
{
    $GLOBALS['fs']['users'][$id] = (object) ['ID' => $id, 'user_email' => "member{$id}@example.test", 'display_name' => "Member {$id}", 'user_registered' => $registered];
    $GLOBALS['fs']['caps'][$id] = $caps;
    $GLOBALS['fs']['meta'][$id] = $meta;
}

function fs_group(int $id, string $name, string $status = 'public', ?string $slug = null): void
{
    $GLOBALS['fs']['groups'][$id] = (object) ['id' => $id, 'name' => $name, 'slug' => $slug ?? 'group-' . $id, 'status' => $status];
}

require_once dirname(__DIR__, 2) . '/wp-content/plugins/iarf-network/inc/security-core.php';
