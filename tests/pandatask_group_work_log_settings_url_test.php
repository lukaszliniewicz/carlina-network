<?php
/**
 * Pandatask's group work-log settings link points at the Network group's
 * Manage page, where a group admin turns shared work logs on, instead of
 * the BuddyPress admin screen. Pandatask calls the filter as
 * apply_filters('pandatask_group_work_log_settings_url', $admin_url,
 * (int) $group_id) with a string BuddyPress URL or null, only for a viewer
 * who can manage the group, and keeps an empty or non-string answer as no
 * link. An unresolvable group must return the input unchanged.
 *
 * @package IARF_Network
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['wave5_filters'] = [];
$GLOBALS['wave5_actions'] = [];

function add_filter($tag, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['wave5_filters'][(string) $tag][] = [$callback, (int) $accepted_args];
    return true;
}
function add_action($tag, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['wave5_actions'][(string) $tag][] = [$callback, (int) $accepted_args];
    return true;
}
function apply_filters($tag, $value, ...$args) {
    foreach ($GLOBALS['wave5_filters'][(string) $tag] ?? [] as [$callback, $accepted]) {
        $value = call_user_func_array($callback, array_slice(array_merge([$value], $args), 0, $accepted));
    }
    return $value;
}
function groups_get_group($args) {
    $group_id = is_array($args) ? (int) ($args['group_id'] ?? 0) : (int) $args;
    return $group_id === 12 ? (object) ['id' => 12, 'slug' => 'fixture-group'] : null;
}
function home_url($path = '') {
    return 'https://example.test' . (string) $path;
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$root = dirname(__DIR__);
require $root . '/wp-content/plugins/iarf-network/inc/integrations/class-pandatask-work-provider.php';

IARF_Pandatask_Work_Provider::register_hooks();
$registered = $GLOBALS['wave5_filters']['pandatask_group_work_log_settings_url'] ?? [];
$assert(1 === count($registered) && 2 === $registered[0][1], 'The settings URL filter must be registered with 2 accepted args.');

$buddypress_url = 'https://example.test/groups/fixture-group/admin/work-log-settings';
$manage_url = 'https://example.test/network/groups/fixture-group/manage';

// Exactly as Pandatask calls it: a string default, then a null default.
$assert(
    $manage_url === apply_filters('pandatask_group_work_log_settings_url', $buddypress_url, (int) 12),
    'A string default for group 12 must become the Network group Manage URL.'
);
$assert(
    $manage_url === apply_filters('pandatask_group_work_log_settings_url', null, (int) 12),
    'A null default for group 12 must become the Network group Manage URL.'
);

// An unknown group returns the input unchanged, string or null.
$assert(
    $buddypress_url === apply_filters('pandatask_group_work_log_settings_url', $buddypress_url, (int) 999),
    'An unknown group must keep the incoming BuddyPress URL.'
);
$assert(
    null === apply_filters('pandatask_group_work_log_settings_url', null, (int) 999),
    'An unknown group must keep a null input null.'
);

echo "Pandatask group work log settings URL passed.\n";
