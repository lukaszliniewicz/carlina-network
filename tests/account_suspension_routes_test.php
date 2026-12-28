<?php
/**
 * The administrator's suspension and restore routes: their registration and arguments, the permissions, the list filter, the
 * service calls, the profile fields an administrator reads and the generated route-policy rows.
 *
 * The sign-up review fixture cannot be loaded beside the real profile reader, because both define IARF_Profile_Label_Localiser,
 * IARF_Profile_Manager_Module and IARF_BuddyPress_Field_Adapter. This file therefore carries its own WordPress stand-ins.
 *
 * Run with: php tests/account_suspension_routes_test.php
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
define('DB_NAME', 'network');

$GLOBALS['rs'] = [
    'users' => [], 'meta' => [], 'meta_ids' => [], 'next_meta' => 1, 'options' => [],
    'current' => 0, 'routes' => [], 'queries' => [], 'mails' => [], 'fired' => [],
    'membership' => [], 'group_admins' => [], 'groups' => [], 'now' => '2026-12-27 10:15:00',
];
$GLOBALS['rs_hooks'] = ['actions' => [], 'filters' => []];
$GLOBALS['rs_log'] = tempnam(sys_get_temp_dir(), 'rs-log-');
ini_set('error_log', $GLOBALS['rs_log']);
$GLOBALS['rs_checks'] = 0;
$GLOBALS['rs_failures'] = 0;

/** Record one check and print the label of a failure. */
function rs_check(bool $condition, string $label): void
{
    $GLOBALS['rs_checks']++;
    if (!$condition) {
        $GLOBALS['rs_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** Empty the scenario, keeping the routes the controller registered and the hooks the loaded files registered. */
function rs_reset(): void
{
    $GLOBALS['rs'] = [
        'users' => [], 'meta' => [], 'meta_ids' => [], 'next_meta' => 1, 'options' => [],
        'current' => 0, 'routes' => $GLOBALS['rs']['routes'] ?? [], 'queries' => [], 'mails' => [], 'fired' => [],
        'membership' => [], 'group_admins' => [], 'groups' => [], 'now' => '2026-12-27 10:15:00',
    ];
}

/** Add an account. A status of null leaves the row missing. */
function rs_user(int $id, ?string $status = null, array $caps = [], array $meta = []): void
{
    $GLOBALS['rs']['users'][$id] = [
        'ID' => $id,
        'user_login' => 'user' . $id,
        'user_nicename' => 'user-' . $id,
        'user_email' => "person{$id}@example.test",
        'display_name' => "Person {$id}",
        'user_registered' => '2020-01-01 00:00:00',
        'caps' => array_fill_keys($caps, true),
    ];
    if (null !== $status) {
        rs_put_meta($id, 'iarf_approval_status', $status);
    }
    foreach ($meta as $key => $value) {
        rs_put_meta($id, $key, $value);
    }
}

function rs_put_meta(int $id, string $key, $value): void
{
    if (!array_key_exists($key, $GLOBALS['rs']['meta'][$id] ?? [])) {
        $GLOBALS['rs']['meta_ids'][$id][$key] = $GLOBALS['rs']['next_meta']++;
    }
    $GLOBALS['rs']['meta'][$id][$key] = $value;
}

function rs_record(int $by, string $at, string $reason, bool $hide_posts, ?string $previous): array
{
    return ['previous' => $previous, 'by' => $by, 'at' => $at, 'reason' => $reason, 'hide_posts' => $hide_posts];
}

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

class WP_User
{
    public int $ID = 0;
    public string $user_login = '';
    public string $user_nicename = '';
    public string $user_email = '';
    public string $display_name = '';
    public string $user_registered = '';

    public function __construct(int $id = 0)
    {
        $row = $GLOBALS['rs']['users'][$id] ?? null;
        if (null === $row) {
            return;
        }
        $this->ID = (int) $row['ID'];
        $this->user_login = (string) $row['user_login'];
        $this->user_nicename = (string) $row['user_nicename'];
        $this->user_email = (string) $row['user_email'];
        $this->display_name = (string) $row['display_name'];
        $this->user_registered = (string) $row['user_registered'];
    }
}

function get_userdata($user_id)
{
    $id = (int) $user_id;
    return isset($GLOBALS['rs']['users'][$id]) ? new WP_User($id) : false;
}

function get_user_meta($user_id, $key = '', $single = false)
{
    $user_id = (int) $user_id;
    $meta = $GLOBALS['rs']['meta'][$user_id] ?? [];
    if ('' === (string) $key) {
        return array_map(static fn($value): array => [$value], $meta);
    }
    if (!array_key_exists($key, $meta)) {
        return $single ? '' : [];
    }
    return $single ? $meta[$key] : [$meta[$key]];
}

function metadata_exists($meta_type, $object_id, $meta_key): bool
{
    if ('user' !== $meta_type) {
        throw new RuntimeException('metadata_exists is only stubbed for users.');
    }
    return array_key_exists((string) $meta_key, $GLOBALS['rs']['meta'][(int) $object_id] ?? []);
}

function wp_slash($value)
{
    return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
}

function add_user_meta($user_id, $key, $value, $unique = false)
{
    $user_id = (int) $user_id;
    $value = wp_unslash($value);
    if ($unique && array_key_exists($key, $GLOBALS['rs']['meta'][$user_id] ?? [])) {
        return false;
    }
    do_action('add_user_meta', $user_id, $key, $value);
    $meta_id = $GLOBALS['rs']['next_meta']++;
    $GLOBALS['rs']['meta'][$user_id][$key] = $value;
    $GLOBALS['rs']['meta_ids'][$user_id][$key] = $meta_id;
    do_action('added_user_meta', $meta_id, $user_id, $key, $value);
    return $meta_id;
}

function update_user_meta($user_id, $key, $value, $prev_value = '')
{
    $user_id = (int) $user_id;
    $value = wp_unslash($value);
    if (!array_key_exists($key, $GLOBALS['rs']['meta'][$user_id] ?? [])) {
        return add_user_meta($user_id, $key, $value);
    }
    $current = $GLOBALS['rs']['meta'][$user_id][$key];
    if ('' !== $prev_value && $current !== $prev_value) {
        return false;
    }
    if ('' === $prev_value && $current === $value) {
        return false;
    }
    $meta_id = $GLOBALS['rs']['meta_ids'][$user_id][$key];
    do_action('update_user_meta', $meta_id, $user_id, $key, $value);
    $GLOBALS['rs']['meta'][$user_id][$key] = $value;
    do_action('updated_user_meta', $meta_id, $user_id, $key, $value);
    return true;
}

function delete_user_meta($user_id, $key, $value = '')
{
    $user_id = (int) $user_id;
    if (!array_key_exists($key, $GLOBALS['rs']['meta'][$user_id] ?? [])) {
        return false;
    }
    if ('' !== $value && $GLOBALS['rs']['meta'][$user_id][$key] !== $value) {
        return false;
    }
    $meta_id = $GLOBALS['rs']['meta_ids'][$user_id][$key] ?? 0;
    $old = $GLOBALS['rs']['meta'][$user_id][$key];
    unset($GLOBALS['rs']['meta'][$user_id][$key], $GLOBALS['rs']['meta_ids'][$user_id][$key]);
    do_action('deleted_user_meta', $meta_id, $user_id, $key, $old);
    return true;
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['rs_hooks']['actions'][$hook][(int) $priority][] = ['callback' => $callback, 'accepted' => (int) $accepted_args];
    return true;
}

function add_filter($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['rs_hooks']['filters'][$hook][(int) $priority][] = ['callback' => $callback, 'accepted' => (int) $accepted_args];
    return true;
}

function do_action($hook, ...$args): void
{
    $GLOBALS['rs']['fired'][] = ['hook' => (string) $hook, 'args' => $args];
    $callbacks = $GLOBALS['rs_hooks']['actions'][$hook] ?? [];
    ksort($callbacks, SORT_NUMERIC);
    foreach ($callbacks as $registered) {
        foreach ($registered as $entry) {
            call_user_func_array($entry['callback'], array_slice($args, 0, $entry['accepted']));
        }
    }
}

function apply_filters($hook, $value, ...$args)
{
    $callbacks = $GLOBALS['rs_hooks']['filters'][$hook] ?? [];
    ksort($callbacks, SORT_NUMERIC);
    foreach ($callbacks as $registered) {
        foreach ($registered as $entry) {
            $passed = array_slice(array_merge([$value], $args), 0, $entry['accepted']);
            $value = call_user_func_array($entry['callback'], $passed);
        }
    }
    return $value;
}

/** The lock around a change is always free here; account_suspension_test.php has two administrators at once. */
$GLOBALS['wpdb'] = new class {
    public string $usermeta = 'wp_usermeta';

    public function prepare(string $query, ...$args): string
    {
        return vsprintf(str_replace(['%s', '%d'], ["'%s'", '%d'], $query), $args);
    }

    public function get_var(string $sql): string
    {
        if (!preg_match('/^SELECT (?:GET|RELEASE)_LOCK\(/', $sql)) throw new RuntimeException('Unexpected SQL: ' . $sql);
        return '1';
    }
};

function wp_cache_delete($key, $group = ''): bool
{
    return true;
}

function current_time($type = 'mysql', $gmt = false): string
{
    return 'mysql' === $type ? (string) $GLOBALS['rs']['now'] : (string) time();
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['rs']['options']) ? $GLOBALS['rs']['options'][$name] : $default;
}

function update_option($name, $value, $autoload = null): bool
{
    $GLOBALS['rs']['options'][$name] = $value;
    return true;
}

function get_current_blog_id(): int
{
    return 1;
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['rs']['current'];
}

function user_can($user_id, $capability): bool
{
    if ($user_id instanceof WP_User) {
        $user_id = $user_id->ID;
    }
    return !empty($GLOBALS['rs']['users'][(int) $user_id]['caps'][(string) $capability]);
}

function current_user_can($capability): bool
{
    return user_can(get_current_user_id(), $capability);
}

function is_super_admin($user_id): bool
{
    return false;
}

function count_user_posts($user_id, $post_type = 'post', $public_only = false): int
{
    return 0;
}

function cache_users($ids): void
{
}

function update_meta_cache($type, $ids): void
{
}

function sanitize_key($key): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function sanitize_text_field($text): string
{
    return trim(strip_tags((string) $text));
}

function sanitize_textarea_field($text): string
{
    return trim(strip_tags((string) $text));
}

function esc_html($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function esc_attr($value): string
{
    return esc_html($value);
}

function esc_url($value): string
{
    return (string) $value;
}

function wp_specialchars_decode($value, $flags = ENT_QUOTES): string
{
    return html_entity_decode((string) $value, $flags, 'UTF-8');
}

function wp_strip_all_tags($value): string
{
    return strip_tags((string) $value);
}

function strip_shortcodes($value): string
{
    return (string) $value;
}

function wp_unslash($value)
{
    return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
}

function __($text, $domain = 'default'): string
{
    return (string) $text;
}

function wp_json_encode($value, $options = 0, $depth = 512)
{
    return json_encode($value, $options, $depth);
}

function is_email($email)
{
    return filter_var((string) $email, FILTER_VALIDATE_EMAIL) ? (string) $email : false;
}

function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

function wp_mail($to, $subject, $body, $headers = [], $attachments = []): bool
{
    $GLOBALS['rs']['mails'][] = ['to' => $to, 'subject' => $subject];
    return true;
}

function iarf_send_account_suspension_email($user_id, $reason = ''): bool
{
    $GLOBALS['rs']['mails'][] = ['to' => 'suspension:' . (int) $user_id, 'reason' => (string) $reason];
    return true;
}

function get_avatar_url($user_id, $args = []): string
{
    return 'https://example.test/avatar/' . (int) $user_id;
}

function get_bloginfo($show = ''): string
{
    return 'Example Network';
}

function groups_get_user_groups($user_id)
{
    return ['groups' => $GLOBALS['rs']['membership'][(int) $user_id] ?? []];
}

function groups_is_user_admin($user_id, $group_id): bool
{
    return in_array((int) $user_id, $GLOBALS['rs']['group_admins'][(int) $group_id] ?? [], true);
}

function groups_get_group_admins($group_id): array
{
    return array_map(static fn(int $id): object => (object) ['user_id' => $id], $GLOBALS['rs']['group_admins'][(int) $group_id] ?? []);
}

function groups_get_group($group_id)
{
    $group = $GLOBALS['rs']['groups'][(int) $group_id] ?? null;
    return null === $group ? false : (object) ['id' => (int) $group_id, 'name' => $group['name'], 'slug' => $group['slug']];
}

function bp_is_active($component): bool
{
    return 'friends' === $component;
}

/** The administrator list query: meta filters, search and registration order, returning user objects. */
class WP_User_Query
{
    private array $args;
    private array $ids;

    public function __construct($args = [])
    {
        $this->args = is_array($args) ? $args : [];
        $GLOBALS['rs']['queries'][] = $this->args;
        $ids = [];
        foreach (array_keys($GLOBALS['rs']['users']) as $id) {
            $row = $GLOBALS['rs']['users'][(int) $id];
            if (isset($this->args['meta_key'])) {
                $stored = $GLOBALS['rs']['meta'][(int) $id][$this->args['meta_key']] ?? null;
                if ($stored !== ($this->args['meta_value'] ?? null)) {
                    continue;
                }
            }
            if (isset($this->args['search']) && '' !== (string) $this->args['search']) {
                $needle = strtolower(trim((string) $this->args['search'], '*'));
                $haystack = strtolower($row['display_name'] . ' ' . $row['user_login'] . ' ' . $row['user_email']);
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }
            $ids[] = (int) $id;
        }
        usort($ids, static function (int $a, int $b): int {
            $left = $GLOBALS['rs']['users'][$a]['user_registered'];
            $right = $GLOBALS['rs']['users'][$b]['user_registered'];
            return $right <=> $left ?: $b <=> $a;
        });
        $offset = max(0, (int) ($this->args['offset'] ?? 0));
        $number = (int) ($this->args['number'] ?? 0);
        $this->ids = array_slice($ids, $offset, $number > 0 ? $number : null);
    }

    public function get_results(): array
    {
        return array_map(static fn(int $id): WP_User => new WP_User($id), $this->ids);
    }

    public function get_total(): int
    {
        return count($this->ids);
    }
}

final class WP_REST_Response
{
    public mixed $data;
    public int $status;

    public function __construct($data = null, int $status = 200)
    {
        $this->data = $data;
        $this->status = $status;
    }

    public function get_data(): mixed
    {
        return $this->data;
    }

    public function get_status(): int
    {
        return $this->status;
    }

    public function header(string $key, $value): void
    {
    }
}

final class WP_REST_Request implements ArrayAccess
{
    private array $params;
    private string $route;
    private string $method;

    public function __construct(string $route = '', array $params = [], string $method = 'GET')
    {
        $this->route = $route;
        $this->params = $params;
        $this->method = $method;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function get_method(): string
    {
        return $this->method;
    }

    public function get_param(string $key)
    {
        return $this->params[$key] ?? null;
    }

    public function get_json_params(): array
    {
        return $this->params;
    }

    public function offsetExists(mixed $offset): bool
    {
        return isset($this->params[$offset]);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->params[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->params[$offset] = $value;
    }

    public function offsetUnset(mixed $offset): void
    {
        unset($this->params[$offset]);
    }
}

function rest_ensure_response($value)
{
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response($value);
}

function register_rest_route($namespace, $route, $args = [], $override = false): bool
{
    $GLOBALS['rs']['routes'][$namespace . $route] = $args;
    return true;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security-core.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/api/class-member-controller.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';

IARF_Account_Suspension::register_hooks();

$GLOBALS['rs_service'] = new IARF_Member_Service();
$GLOBALS['rs_controller'] = new IARF_Member_Controller($GLOBALS['rs_service']);
$GLOBALS['rs_controller']->register_routes();

/** The registered route for this path, or null. */
function rs_route(string $path): ?array
{
    return $GLOBALS['rs']['routes']['iarf/v1' . $path] ?? null;
}

/** Whether a route argument carries the shape the schema promises. */
function rs_arg(array $route, string $name, string $type, bool $required, $default = null): bool
{
    $argument = $route['args'][$name] ?? null;
    if (!is_array($argument) || ($argument['type'] ?? null) !== $type || ($argument['required'] ?? false) !== $required) {
        return false;
    }
    if (null !== $default && ($argument['default'] ?? null) !== $default) {
        return false;
    }
    return isset($argument['description']) && is_string($argument['description']) && '' !== trim($argument['description']);
}

/** The two routes and their arguments. */
function rs_test_registration(): void
{
    rs_reset();
    $suspend = rs_route('/admin/users/(?P<id>\d+)/suspend');
    $restore = rs_route('/admin/users/(?P<id>\d+)/restore');
    rs_check(is_array($suspend) && 'POST' === $suspend['methods'], 'the suspend route is registered as POST');
    rs_check(is_array($restore) && 'POST' === $restore['methods'], 'the restore route is registered as POST');
    rs_check(is_array($suspend) && [$GLOBALS['rs_service'], 'admin_suspend_user'] === $suspend['callback'],
        'the suspend route calls the service suspension');
    rs_check(is_array($restore) && [$GLOBALS['rs_service'], 'admin_restore_user'] === $restore['callback'],
        'the restore route calls the service restore');

    foreach (['suspend' => $suspend, 'restore' => $restore] as $label => $route) {
        $callback = $route['permission_callback'] ?? null;
        $GLOBALS['rs']['current'] = 1;
        rs_user(1, 'approved', ['manage_options']);
        $as_admin = is_callable($callback) && true === $callback();
        $GLOBALS['rs']['current'] = 2;
        rs_user(2, 'approved');
        $as_member = is_callable($callback) && true === $callback();
        rs_check($as_admin && !$as_member, "the {$label} permission callback requires manage_options");
    }

    rs_check(is_array($suspend) && rs_arg($suspend, 'id', 'integer', false, null)
        && 1 === ($suspend['args']['id']['minimum'] ?? null),
        'the suspend route takes an id of at least one with a description');
    rs_check(is_array($suspend) && rs_arg($suspend, 'reason', 'string', true)
        && 3 === ($suspend['args']['reason']['minLength'] ?? null)
        && 1000 === ($suspend['args']['reason']['maxLength'] ?? null),
        'the suspend route requires a reason of 3 to 1000 characters with a description');
    rs_check(is_array($suspend) && rs_arg($suspend, 'notify', 'boolean', false, true),
        'notify is a boolean that defaults to true and is described');
    rs_check(is_array($suspend) && rs_arg($suspend, 'hide_posts', 'boolean', false, false),
        'hide_posts is a boolean that defaults to false and is described');
    rs_check(is_array($restore) && rs_arg($restore, 'id', 'integer', false, null)
        && 1 === ($restore['args']['id']['minimum'] ?? null),
        'the restore route takes an id of at least one with a description');
    rs_check(!isset($suspend['iarf_mcp']) && !isset($restore['iarf_mcp']),
        'neither route carries iarf_mcp metadata, so the MCP server cannot call them');
}

/** The list route and service accept the suspended status. */
function rs_test_list(): void
{
    rs_reset();
    $route = rs_route('/admin/users');
    rs_check(is_array($route) && in_array('suspended', $route['args']['status']['enum'] ?? [], true),
        'the administrator list accepts suspended as a status');

    $GLOBALS['rs']['current'] = 1;
    rs_user(1, 'approved', ['manage_options']);
    rs_user(20, 'approved');
    rs_user(21, 'suspended', [], ['iarf_suspension' => rs_record(1, '2026-12-27 10:15:00', 'Suspended', false, 'approved')]);
    $response = $GLOBALS['rs_service']->admin_get_users(new WP_REST_Request('/iarf/v1/admin/users', ['status' => 'suspended']));
    $data = $response instanceof WP_REST_Response ? $response->get_data() : null;
    $query = end($GLOBALS['rs']['queries']);
    rs_check(is_array($data) && is_array($data['users'] ?? null) && [21] === array_column($data['users'], 'id'),
        'listing suspended accounts returns only the suspended account');
    rs_check(is_array($query) && 'iarf_approval_status' === ($query['meta_key'] ?? null)
        && 'suspended' === ($query['meta_value'] ?? null),
        'the list query asks for the suspended approval status');
}

/** Suspending through the service, with and without the mail. */
function rs_test_suspend(): void
{
    rs_reset();
    $GLOBALS['rs']['current'] = 1;
    rs_user(1, 'approved', ['manage_options']);
    rs_user(30, 'approved');
    $result = $GLOBALS['rs_service']->admin_suspend_user(new WP_REST_Request('/iarf/v1/admin/users/30/suspend', [
        'id' => 30, 'reason' => '  Repeated disruption  ',
    ], 'POST'));
    rs_check(is_array($result) && true === ($result['success'] ?? null) && true === ($result['email_sent'] ?? null),
        'a suspension with notify omitted mails the member and reports email_sent true');
    rs_check(is_array($result) && ['at', 'by', 'by_name', 'reason', 'hide_posts'] === array_keys($result['suspension'] ?? [])
        && '2026-12-27 10:15:00' === ($result['suspension']['at'] ?? null)
        && 1 === ($result['suspension']['by'] ?? null) && 'Person 1' === ($result['suspension']['by_name'] ?? null)
        && 'Repeated disruption' === ($result['suspension']['reason'] ?? null)
        && false === ($result['suspension']['hide_posts'] ?? null),
        'the suspension answer carries the record with the actor and the trimmed reason');
    rs_check('suspended' === get_user_meta(30, 'iarf_approval_status', true)
        && [['to' => 'suspension:30', 'reason' => 'Repeated disruption']] === $GLOBALS['rs']['mails'],
        'the account is suspended and the suspension mail was attempted once');

    rs_user(31, 'approved');
    $quiet = $GLOBALS['rs_service']->admin_suspend_user(new WP_REST_Request('/iarf/v1/admin/users/31/suspend', [
        'id' => 31, 'reason' => 'A quiet suspension', 'notify' => false,
    ], 'POST'));
    rs_check(is_array($quiet) && false === ($quiet['email_sent'] ?? null) && 1 === count($GLOBALS['rs']['mails']),
        'notify false reports no mail and sends none');

    rs_user(32, 'approved');
    rs_user(33, 'approved');
    $GLOBALS['rs']['current'] = 32;
    $refused = $GLOBALS['rs_service']->admin_suspend_user(new WP_REST_Request('/iarf/v1/admin/users/32/suspend', [
        'id' => 33, 'reason' => 'Not allowed',
    ], 'POST'));
    rs_check($refused instanceof WP_Error && 'rest_forbidden' === $refused->get_error_code()
        && 403 === ($refused->get_error_data()['status'] ?? null)
        && 'approved' === get_user_meta(33, 'iarf_approval_status', true),
        'a non-administrator gets 403 rest_forbidden and the target keeps its state');
}

/** Restoring through the service. */
function rs_test_restore(): void
{
    rs_reset();
    $GLOBALS['rs']['current'] = 1;
    rs_user(1, 'approved', ['manage_options']);
    rs_user(30, 'approved');
    $GLOBALS['rs_service']->admin_suspend_user(new WP_REST_Request('/iarf/v1/admin/users/30/suspend', [
        'id' => 30, 'reason' => 'Suspend before restore', 'notify' => false,
    ], 'POST'));
    $restored = $GLOBALS['rs_service']->admin_restore_user(new WP_REST_Request('/iarf/v1/admin/users/30/restore', [
        'id' => 30,
    ], 'POST'));
    rs_check(['success' => true] === $restored, 'restoring answers success only');
    rs_check('approved' === get_user_meta(30, 'iarf_approval_status', true)
        && !metadata_exists('user', 30, 'iarf_suspension'),
        'the restore writes the previous state back and removes the record');
}

/** The profile an administrator reads. */
function rs_test_admin_get_user(): void
{
    rs_reset();
    $GLOBALS['rs']['current'] = 1;
    rs_user(1, 'approved', ['manage_options']);
    rs_user(40, 'approved');
    rs_user(41, 'suspended', [], ['iarf_suspension' => rs_record(1, '2026-12-27 10:15:00', 'Suspended reason', true, 'approved')]);
    rs_user(42, 'approved', ['manage_options']);
    $GLOBALS['rs']['membership'][40] = [5, 6];
    $GLOBALS['rs']['group_admins'][5] = [40];
    $GLOBALS['rs']['group_admins'][6] = [40, 44];
    $GLOBALS['rs']['groups'][5] = ['name' => 'Alpha &amp; Co', 'slug' => 'alpha'];
    $GLOBALS['rs']['groups'][6] = ['name' => 'Shared', 'slug' => 'shared'];

    $reader = new IARF_Member_Profile_Reader();
    $profile = static fn(array $request, bool $complete): array => ['xprofile_groups' => []];
    $read = static function (int $id) use ($reader, $profile): array {
        $response = $reader->admin_get_user(new WP_REST_Request('/iarf/v1/admin/users/' . $id, ['id' => $id]), $profile);
        return $response instanceof WP_REST_Response ? $response->get_data() : [];
    };

    $approved = $read(40);
    rs_check(array_key_exists('suspension', $approved) && null === $approved['suspension'],
        'an approved member has no suspension in the administrator profile');
    rs_check(true === ($approved['can_suspend'] ?? null), 'an approved other member can be suspended');
    rs_check(['Alpha & Co'] === ($approved['sole_admin_groups'] ?? null),
        'sole_admin_groups names only the group the member alone administers');

    $self = $read(1);
    rs_check(false === ($self['can_suspend'] ?? null), 'an administrator cannot suspend themself');
    $administrator = $read(42);
    rs_check(false === ($administrator['can_suspend'] ?? null), 'a site administrator cannot be suspended');

    $suspended = $read(41);
    rs_check(is_array($suspended['suspension'] ?? null) && 'Suspended reason' === ($suspended['suspension']['reason'] ?? null)
        && true === ($suspended['suspension']['hide_posts'] ?? null),
        'the suspended member carries the record in the administrator profile');
    rs_check(false === ($suspended['can_suspend'] ?? null), 'a suspended account cannot be suspended again');
}

/** The generated policy rows. */
function rs_test_route_policy(): void
{
    $policy = require dirname(__DIR__) . '/wp-content/plugins/iarf-network/config/route-policy-inventory.php';
    rs_check('2026-12-31.4' === ($policy['policy_version'] ?? null), 'the route policy version is 2026-12-31.4');
    $wanted = [
        '/iarf/v1/admin/users/(?P<id>\d+)/suspend' => 'IARF_Member_Service::admin_suspend_user',
        '/iarf/v1/admin/users/(?P<id>\d+)/restore' => 'IARF_Member_Service::admin_restore_user',
    ];
    foreach ($wanted as $path => $callback) {
        $found = null;
        foreach ((array) ($policy['entries'] ?? []) as $entry) {
            if (($entry['path'] ?? null) === $path && ($entry['namespace'] ?? null) === 'iarf/v1') {
                $found = $entry;
                break;
            }
        }
        $ok = is_array($found) && ['POST'] === ($found['methods'] ?? null)
            && $callback === ($found['callback'] ?? null)
            && 'Closure' === ($found['permission_callback'] ?? null)
            && 'manage_options' === ($found['required_capability'] ?? null);
        rs_check($ok, "the route policy has the POST {$path} row with the service callback, Closure permission and manage_options");
    }
}

rs_test_registration();
rs_test_list();
rs_test_suspend();
rs_test_restore();
rs_test_admin_get_user();
rs_test_route_policy();

@unlink($GLOBALS['rs_log']);
if ($GLOBALS['rs_failures'] > 0) {
    fwrite(STDERR, "FAIL account suspension routes: {$GLOBALS['rs_checks']} checks, {$GLOBALS['rs_failures']} failed\n");
    exit(1);
}
echo "Account suspension routes: {$GLOBALS['rs_checks']} checks, 0 failed.\n";
