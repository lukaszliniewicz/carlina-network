<?php
/**
 * Suspending and restoring an account: the rules, the three stored states, the record, the sign-in and application-password
 * refusals, sessions, the audit log, the mail and push gates, post visibility and the member directory, the damaged-record
 * answers, the personal data register and the groups an account alone administers.
 *
 * Run with: php tests/account_suspension_test.php
 */
declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
define('DB_NAME', 'network');

/** The scenario data. A test replaces it with as_reset(). */
$GLOBALS['as'] = [
    'users' => [], 'meta' => [], 'meta_ids' => [], 'next_meta' => 1, 'options' => [],
    'sessions' => [], 'mails' => [], 'suspension_mails' => [], 'joins' => [],
    'fired' => [], 'meta_reads' => [], 'cache_deletes' => [], 'wpdb_sql' => [],
    'lie_state_writes' => false, 'race' => [], 'now' => '2026-12-27 10:15:00',
    'queries' => [], 'membership' => [], 'group_admins' => [], 'groups' => [],
];
/** Hook registrations survive a scenario reset; the production files register their hooks once. */
$GLOBALS['as_hooks'] = ['actions' => [], 'filters' => [], 'filter_calls' => []];
$GLOBALS['as_log'] = tempnam(sys_get_temp_dir(), 'as-log-');
ini_set('error_log', $GLOBALS['as_log']);
$GLOBALS['as_checks'] = 0;
$GLOBALS['as_failures'] = 0;

/** Record one check and print the label of a failure. */
function as_check(bool $condition, string $label): void
{
    $GLOBALS['as_checks']++;
    if (!$condition) {
        $GLOBALS['as_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** Empty every scenario value, keeping hook registrations and the log path. */
function as_reset(): void
{
    $GLOBALS['as'] = [
        'users' => [], 'meta' => [], 'meta_ids' => [], 'next_meta' => 1, 'options' => [],
        'sessions' => [], 'mails' => [], 'suspension_mails' => [], 'joins' => [],
        'fired' => [], 'meta_reads' => [], 'cache_deletes' => [], 'wpdb_sql' => [],
        'lie_state_writes' => false, 'race' => [], 'now' => '2026-12-27 10:15:00',
        'queries' => [], 'membership' => [], 'group_admins' => [], 'groups' => [],
    ];
}

/** Add an account. A status of null leaves the row missing, as an account from before states has it. */
function as_user(int $id, ?string $status = null, array $extra = [], array $caps = []): void
{
    $GLOBALS['as']['users'][$id] = [
        'ID' => $id,
        'user_login' => 'user' . $id,
        'user_nicename' => 'user-' . $id,
        'user_email' => "person{$id}@example.test",
        'display_name' => "Person {$id}",
        'user_registered' => '2020-01-01 00:00:00',
    ];
    if ($caps) {
        foreach ($caps as $cap) {
            $GLOBALS['as']['users'][$id]['caps'][$cap] = true;
        }
    }
    if (null !== $status) {
        as_put_meta($id, 'iarf_approval_status', $status);
    }
    foreach ($extra as $key => $value) {
        as_put_meta($id, $key, $value);
    }
}

/** Store a meta value without running a hook, as a scenario sets up its starting point. */
function as_put_meta(int $id, string $key, $value): void
{
    if (!array_key_exists($key, $GLOBALS['as']['meta'][$id] ?? [])) {
        $GLOBALS['as']['meta_ids'][$id][$key] = $GLOBALS['as']['next_meta']++;
    }
    $GLOBALS['as']['meta'][$id][$key] = $value;
}

/** A valid suspension record as the class writes one. */
function as_record(int $by, string $at, string $reason, bool $hide_posts, ?string $previous): array
{
    return ['previous' => $previous, 'by' => $by, 'at' => $at, 'reason' => $reason, 'hide_posts' => $hide_posts];
}

function as_clear_fired(): void
{
    $GLOBALS['as']['fired'] = [];
}

/** Ask the unapproved-list cache to drop what it holds, as a profile change would. */
function as_clear_unapproved_cache(): void
{
    do_action('profile_update', 0, null);
}

/** How often the record meta was read in this scenario. */
function as_record_reads(): int
{
    return (int) ($GLOBALS['as']['meta_reads']['iarf_suspension'] ?? 0);
}

/** The decoded security log entries written so far. */
function as_audit_entries(): array
{
    $entries = [];
    foreach (file($GLOBALS['as_log'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $marker = '[IARF security] ';
        $position = strpos($line, $marker);
        if (false === $position) {
            continue;
        }
        $decoded = json_decode(substr($line, $position + strlen($marker)), true);
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }
    return $entries;
}

/** The first security log entry with this event name, or null. */
function as_audit_entry(string $event): ?array
{
    foreach (as_audit_entries() as $entry) {
        if (($entry['event'] ?? null) === $event) {
            return $entry;
        }
    }
    return null;
}

/** Whether an error carries exactly this code and status. */
function as_error($value, string $code, int $status): bool
{
    return $value instanceof WP_Error
        && $value->get_error_code() === $code
        && $status === ($value->get_error_data()['status'] ?? null);
}

/** Whether a route filter was registered with these arguments. */
function as_filter_registered(string $hook, int $priority, int $accepted): bool
{
    foreach ($GLOBALS['as_hooks']['filter_calls'] as $call) {
        if ($call['hook'] === $hook && $call['priority'] === $priority && $call['accepted'] === $accepted) {
            return true;
        }
    }
    return false;
}

/** Whether a fired action carried this meta key for the account. */
function as_fired_meta(string $hook, int $user_id, string $key): bool
{
    foreach ($GLOBALS['as']['fired'] as $action) {
        if ($action['hook'] === $hook && (int) ($action['args'][1] ?? 0) === $user_id && ($action['args'][2] ?? null) === $key) {
            return true;
        }
    }
    return false;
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
        $row = $GLOBALS['as']['users'][$id] ?? null;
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
    return isset($GLOBALS['as']['users'][$id]) ? new WP_User($id) : false;
}

/** Reads one value, or every key when none is named. Missing rows read as WordPress reads them. */
function get_user_meta($user_id, $key = '', $single = false)
{
    $user_id = (int) $user_id;
    $meta = $GLOBALS['as']['meta'][$user_id] ?? [];
    if ('' === (string) $key) {
        return array_map(static fn($value): array => [$value], $meta);
    }
    $GLOBALS['as']['meta_reads'][(string) $key] = (int) ($GLOBALS['as']['meta_reads'][(string) $key] ?? 0) + 1;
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
    return array_key_exists((string) $meta_key, $GLOBALS['as']['meta'][(int) $object_id] ?? []);
}

function wp_slash($value)
{
    return is_array($value) ? array_map('wp_slash', $value) : (is_string($value) ? addslashes($value) : $value);
}

function add_user_meta($user_id, $key, $value, $unique = false)
{
    $user_id = (int) $user_id;
    $value = wp_unslash($value);
    if ($unique && array_key_exists($key, $GLOBALS['as']['meta'][$user_id] ?? [])) {
        return false;
    }
    do_action('add_user_meta', $user_id, $key, $value);
    $meta_id = $GLOBALS['as']['next_meta']++;
    $GLOBALS['as']['meta'][$user_id][$key] = $value;
    $GLOBALS['as']['meta_ids'][$user_id][$key] = $meta_id;
    do_action('added_user_meta', $meta_id, $user_id, $key, $value);
    return $meta_id;
}

/**
 * WordPress semantics: a matching previous value is required when one is named, an unchanged value is refused when it is
 * not, and a missing row is added (the new value wins over the named previous one there).
 */
function update_user_meta($user_id, $key, $value, $prev_value = '')
{
    $user_id = (int) $user_id;
    $value = wp_unslash($value);
    if ('iarf_approval_status' === $key && !empty($GLOBALS['as']['lie_state_writes'])) {
        // A store that claims success but keeps the old value, to exercise the read-back guard.
        return true;
    }
    if (!array_key_exists($key, $GLOBALS['as']['meta'][$user_id] ?? [])) {
        return add_user_meta($user_id, $key, $value);
    }
    if ('iarf_approval_status' === $key && isset($GLOBALS['as']['race'][$user_id])) {
        $race = $GLOBALS['as']['race'][$user_id];
        unset($GLOBALS['as']['race'][$user_id]);
        $race();
    }
    $current = $GLOBALS['as']['meta'][$user_id][$key];
    if ('' !== $prev_value && $current !== $prev_value) {
        return false;
    }
    if ('' === $prev_value && $current === $value) {
        return false;
    }
    $meta_id = $GLOBALS['as']['meta_ids'][$user_id][$key];
    do_action('update_user_meta', $meta_id, $user_id, $key, $value);
    $GLOBALS['as']['meta'][$user_id][$key] = $value;
    $GLOBALS['as']['meta_ids'][$user_id][$key] = $meta_id;
    do_action('updated_user_meta', $meta_id, $user_id, $key, $value);
    return true;
}

function delete_user_meta($user_id, $key, $value = '')
{
    $user_id = (int) $user_id;
    if (!array_key_exists($key, $GLOBALS['as']['meta'][$user_id] ?? [])) {
        return false;
    }
    if ('' !== $value && $GLOBALS['as']['meta'][$user_id][$key] !== $value) {
        return false;
    }
    $meta_id = $GLOBALS['as']['meta_ids'][$user_id][$key] ?? 0;
    $old = $GLOBALS['as']['meta'][$user_id][$key];
    unset($GLOBALS['as']['meta'][$user_id][$key], $GLOBALS['as']['meta_ids'][$user_id][$key]);
    do_action('deleted_user_meta', $meta_id, $user_id, $key, $old);
    return true;
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['as_hooks']['actions'][$hook][(int) $priority][] = ['callback' => $callback, 'accepted' => (int) $accepted_args];
    return true;
}

function add_filter($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['as_hooks']['filters'][$hook][(int) $priority][] = ['callback' => $callback, 'accepted' => (int) $accepted_args];
    $GLOBALS['as_hooks']['filter_calls'][] = ['hook' => (string) $hook, 'priority' => (int) $priority, 'accepted' => (int) $accepted_args];
    return true;
}

function do_action($hook, ...$args): void
{
    $GLOBALS['as']['fired'][] = ['hook' => (string) $hook, 'args' => $args];
    $callbacks = $GLOBALS['as_hooks']['actions'][$hook] ?? [];
    ksort($callbacks, SORT_NUMERIC);
    foreach ($callbacks as $registered) {
        foreach ($registered as $entry) {
            call_user_func_array($entry['callback'], array_slice($args, 0, $entry['accepted']));
        }
    }
}

function apply_filters($hook, $value, ...$args)
{
    $callbacks = $GLOBALS['as_hooks']['filters'][$hook] ?? [];
    ksort($callbacks, SORT_NUMERIC);
    foreach ($callbacks as $registered) {
        foreach ($registered as $entry) {
            $passed = array_slice(array_merge([$value], $args), 0, $entry['accepted']);
            $value = call_user_func_array($entry['callback'], $passed);
        }
    }
    return $value;
}

function wp_cache_delete($key, $group = ''): bool
{
    $GLOBALS['as']['cache_deletes'][] = [$key, $group];
    return true;
}

function current_time($type = 'mysql', $gmt = false): string
{
    return 'mysql' === $type ? (string) $GLOBALS['as']['now'] : (string) time();
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['as']['options']) ? $GLOBALS['as']['options'][$name] : $default;
}

function update_option($name, $value, $autoload = null): bool
{
    $GLOBALS['as']['options'][$name] = $value;
    return true;
}

function get_current_blog_id(): int
{
    return 1;
}

function user_can($user_id, $capability): bool
{
    if ($user_id instanceof WP_User) {
        $user_id = $user_id->ID;
    }
    return !empty($GLOBALS['as']['users'][(int) $user_id]['caps'][(string) $capability]);
}

function current_user_can($capability): bool
{
    return user_can((int) ($GLOBALS['as']['current'] ?? 0), $capability);
}

function get_current_user_id(): int
{
    return (int) ($GLOBALS['as']['current'] ?? 0);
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

function wp_unslash($value)
{
    return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
}

function esc_html($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function wp_specialchars_decode($value, $flags = ENT_QUOTES): string
{
    return html_entity_decode((string) $value, $flags, 'UTF-8');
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
    $GLOBALS['as']['mails'][] = ['to' => $to, 'subject' => $subject];
    return true;
}

function iarf_send_account_suspension_email($user_id, $reason = ''): bool
{
    $GLOBALS['as']['suspension_mails'][] = ['user_id' => (int) $user_id, 'reason' => (string) $reason];
    return empty($GLOBALS['as']['mail_fails']);
}

function iarf_send_notification_email($user_id, $subject = '', $body = ''): bool
{
    $GLOBALS['as']['mails'][] = ['to' => 'notification:' . (int) $user_id, 'subject' => $subject];
    return true;
}

function groups_get_user_groups($user_id)
{
    return ['groups' => $GLOBALS['as']['membership'][(int) $user_id] ?? []];
}

function groups_is_user_admin($user_id, $group_id): bool
{
    return in_array((int) $user_id, $GLOBALS['as']['group_admins'][(int) $group_id] ?? [], true);
}

function groups_get_group_admins($group_id): array
{
    return array_map(static fn(int $id): object => (object) ['user_id' => $id], $GLOBALS['as']['group_admins'][(int) $group_id] ?? []);
}

function groups_get_group($group_id)
{
    $group = $GLOBALS['as']['groups'][(int) $group_id] ?? null;
    return null === $group ? false : (object) ['id' => (int) $group_id, 'name' => $group['name'], 'slug' => $group['slug']];
}

function groups_join_group($group_id, $user_id): bool
{
    $GLOBALS['as']['joins'][] = [(int) $group_id, (int) $user_id];
    return true;
}

function bp_is_active($component): bool
{
    return 'groups' === $component;
}

function wp_login_url($redirect = '', $force_reauth = false): string
{
    return 'https://example.test/wp-login.php';
}

function add_query_arg($key, $value, $url)
{
    $separator = str_contains((string) $url, '?') ? '&' : '?';
    return (string) $url . $separator . rawurlencode((string) $key) . '=' . rawurlencode((string) $value);
}

function get_avatar_url($user_id, $args = []): string
{
    return 'https://example.test/avatar/' . (int) $user_id;
}

final class WP_Session_Tokens
{
    private int $user_id;

    private function __construct(int $user_id)
    {
        $this->user_id = $user_id;
    }

    public static function get_instance($user_id): self
    {
        return new self((int) $user_id);
    }

    public function destroy_all(): void
    {
        $GLOBALS['as']['sessions'][] = $this->user_id;
    }
}

/** The user query the unapproved list runs: meta conditions, an optional registration window, and a limit. */
class WP_User_Query
{
    private array $args;
    private array $ids;

    public function __construct($args = [])
    {
        $this->args = is_array($args) ? $args : [];
        $GLOBALS['as']['queries'][] = $this->args;
        $ids = [];
        foreach (array_keys($GLOBALS['as']['users']) as $id) {
            if ($this->matches((int) $id)) {
                $ids[] = (int) $id;
            }
        }
        sort($ids, SORT_NUMERIC);
        if (isset($this->args['number']) && (int) $this->args['number'] > 0) {
            $ids = array_slice($ids, 0, (int) $this->args['number']);
        }
        $this->ids = $ids;
    }

    private function matches(int $id): bool
    {
        $meta = $GLOBALS['as']['meta'][$id] ?? [];
        if (isset($this->args['meta_query'])) {
            if (!$this->matches_meta_query($meta, (array) $this->args['meta_query'])) {
                return false;
            }
        }
        if (isset($this->args['date_query'])) {
            foreach ((array) $this->args['date_query'] as $clause) {
                $after = (string) ($clause['after'] ?? '');
                $registered = (string) ($GLOBALS['as']['users'][$id]['user_registered'] ?? '');
                if ('' !== $after && strcmp($registered, $after) < 0) {
                    return false;
                }
            }
        }
        return true;
    }

    private function matches_meta_query(array $meta, array $query): bool
    {
        $relation = strtoupper((string) ($query['relation'] ?? 'AND'));
        $results = [];
        foreach ($query as $key => $clause) {
            if ('relation' === $key || !is_array($clause)) {
                continue;
            }
            $results[] = $this->matches_clause($meta, $clause);
        }
        if ([] === $results) {
            return true;
        }
        return 'OR' === $relation ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    private function matches_clause(array $meta, array $clause): bool
    {
        $key = (string) ($clause['key'] ?? '');
        $compare = strtoupper((string) ($clause['compare'] ?? '='));
        $value = $clause['value'] ?? null;
        $exists = array_key_exists($key, $meta);
        $stored = $exists ? (string) $meta[$key] : null;

        if ('NOT EXISTS' === $compare) {
            return !$exists;
        }
        if ('EXISTS' === $compare) {
            return $exists;
        }
        if ('NOT IN' === $compare) {
            // WordPress joins the meta table for this comparison, so an account with no row is not returned either.
            return $exists && !in_array($stored, array_map('strval', (array) $value), true);
        }
        if ('IN' === $compare) {
            return $exists && in_array($stored, array_map('strval', (array) $value), true);
        }
        if ('!=' === $compare || 'NOT LIKE' === $compare) {
            return $exists && $stored !== (string) $value;
        }
        if ('LIKE' === $compare) {
            return $exists && str_contains($stored, trim((string) $value, '%'));
        }
        return $exists && $stored === (string) $value;
    }

    public function get_results(): array
    {
        return $this->ids;
    }

    public function get_total(): int
    {
        return count($this->ids);
    }
}

/** Exactly the two statements the empty-string state path runs, against the scenario store. */
final class AS_Database
{
    public string $prefix = 'wp_';
    public string $usermeta = 'wp_usermeta';
    public string $last_error = '';

    public function prepare(string $query, ...$args): string
    {
        return (string) preg_replace_callback('/%[sd]/', static function (array $match) use (&$args): string {
            $arg = array_shift($args);
            return '%s' === $match[0] ? "'" . addslashes((string) $arg) . "'" : (string) (int) $arg;
        }, $query);
    }

    public function query(string $sql)
    {
        $GLOBALS['as']['wpdb_sql'][] = $sql;
        if (preg_match('/^UPDATE\s+\S+\s+SET\s+meta_value\s*=\s*\'([^\']*)\'\s+WHERE\s+user_id\s*=\s*(\d+)\s+AND\s+meta_key\s*=\s*\'([^\']*)\'\s+AND\s+meta_value\s*=\s*\'\'$/i', $sql, $match)) {
            $user_id = (int) $match[2];
            $key = stripslashes($match[3]);
            if (isset($GLOBALS['as']['race'][$user_id])) {
                $race = $GLOBALS['as']['race'][$user_id];
                unset($GLOBALS['as']['race'][$user_id]);
                $race();
            }
            if (!array_key_exists($key, $GLOBALS['as']['meta'][$user_id] ?? []) || '' !== $GLOBALS['as']['meta'][$user_id][$key]) {
                return 0;
            }
            $GLOBALS['as']['meta'][$user_id][$key] = stripslashes($match[1]);
            return 1;
        }
        throw new RuntimeException('Unexpected SQL in the suspension test: ' . $sql);
    }

    public function get_var(string $sql)
    {
        if (!str_contains($sql, '_LOCK(')) $GLOBALS['as']['wpdb_sql'][] = $sql;
        if (preg_match('/^SELECT\s+umeta_id\s+FROM\s+\S+\s+WHERE\s+user_id\s*=\s*(\d+)\s+AND\s+meta_key\s*=\s*\'([^\']*)\'\s+LIMIT\s+1$/i', $sql, $match)) {
            return $GLOBALS['as']['meta_ids'][(int) $match[1]][stripslashes($match[2])] ?? null;
        }
        // One lock a name, as MySQL has it. A test may run another administrator's change while the lock is waited for.
        if (preg_match('/^SELECT GET_LOCK\(\'([^\']+)\', \d+\)$/', $sql, $match)) {
            if (isset($GLOBALS['as']['locks'][$match[1]]) || !empty($GLOBALS['as']['lock_refused'])) return '0';
            if (isset($GLOBALS['as']['before_lock'])) {
                $first = $GLOBALS['as']['before_lock'];
                unset($GLOBALS['as']['before_lock']);
                $first();
            }
            $GLOBALS['as']['locks'][$match[1]] = true;
            return '1';
        }
        if (preg_match('/^SELECT RELEASE_LOCK\(\'([^\']+)\'\)$/', $sql, $match)) {
            unset($GLOBALS['as']['locks'][$match[1]]);
            return '1';
        }
        throw new RuntimeException('Unexpected SQL in the suspension test: ' . $sql);
    }
}

$GLOBALS['wpdb'] = new AS_Database();

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security-core.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-new-member-groups.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/identity/class-identity-presentation.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/helpers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';

$email_base = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/';
require_once $email_base . 'interface-email-transport.php';
require_once $email_base . 'class-email-transport-result.php';
require_once $email_base . 'class-email-identity.php';
require_once $email_base . 'class-outbound-email.php';
require_once $email_base . 'class-email-delivery-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/push.php';

IARF_Account_Suspension::register_hooks();
IARF_New_Member_Groups::register_hooks();
IARF_Identity_Presentation::register_hooks();

if (!class_exists('IARF_Push_Device_Service')) {
    /** Counts the calls the push gate must not make for a suspended account. */
    final class IARF_Push_Device_Service
    {
        public static int $transport_calls = 0;

        public function transport_devices($user_id, $device_ids = []): array
        {
            self::$transport_calls++;
            return [];
        }
    }
}

/** A transport that accepts everything and counts the messages. */
final class AS_Transport implements IARF_Email_Transport
{
    public int $sends = 0;
    public array $sent = [];

    public function send(IARF_Outbound_Email $email)
    {
        $this->sends++;
        $this->sent[] = $email->to();
        return IARF_Email_Transport_Result::accepted();
    }

    public function key()
    {
        return 'as-test';
    }

    public function capabilities()
    {
        return [];
    }
}

/** A valid envelope naming its recipient account. */
function as_email(int $recipient_user_id, array $metadata = [], string $to = 'member@example.test'): IARF_Outbound_Email
{
    return new IARF_Outbound_Email([
        'stream' => 'account',
        'to' => $to,
        'subject' => 'A message',
        'html' => '<p>Hello.</p>',
        'recipient_user_id' => $recipient_user_id,
        'metadata' => $metadata,
        'identity' => new IARF_Email_Identity('account', 'Example Network', 'network@example.test'),
    ]);
}

/** The rules of suspend() and refusal(). */
function as_test_rules(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(10, 'approved');
    as_user(11, 'pending');
    as_user(12, 'rejected');
    as_user(13, 'suspended');
    as_user(14, 'approved', [], ['manage_options']);
    $GLOBALS['as']['current'] = 1;

    $result = IARF_Account_Suspension::suspend(10, 1, '  Repeated disruption  ', false);
    $record = get_user_meta(10, 'iarf_suspension', true);
    as_check(is_array($result) && true === ($result['success'] ?? null) && false === ($result['email_sent'] ?? null),
        'an approved account is suspended and no mail is claimed without notify');
    as_check('suspended' === get_user_meta(10, 'iarf_approval_status', true),
        'the suspended account reads back as suspended');
    as_check(is_array($record) && 'approved' === ($record['previous'] ?? null) && 1 === ($record['by'] ?? null)
        && '2026-12-27 10:15:00' === ($record['at'] ?? null) && 'Repeated disruption' === ($record['reason'] ?? null)
        && false === ($record['hide_posts'] ?? null),
        'the record holds the previous state, the actor, the fixed time, the trimmed reason and hide_posts');
    $shown = IARF_Account_Suspension::details(10);
    as_check(is_array($shown) && ['at', 'by', 'by_name', 'reason', 'hide_posts'] === array_keys($shown)
        && 'Person 1' === ($shown['by_name'] ?? null) && 'Repeated disruption' === ($shown['reason'] ?? null),
        'details gives the administrator the record with the actor name');

    $refusals = [
        'the actor themself' => [1, 1, 'user_suspend_forbidden', 403],
        'a site administrator' => [14, 1, 'user_suspend_forbidden', 403],
        'a pending account' => [11, 1, 'suspension_state_conflict', 409],
        'a rejected account' => [12, 1, 'suspension_state_conflict', 409],
        'an already suspended account' => [13, 1, 'suspension_state_conflict', 409],
        'an unknown user' => [999, 1, 'member_not_found', 404],
    ];
    foreach ($refusals as $label => [$target, $actor, $code, $status]) {
        $refused = IARF_Account_Suspension::suspend($target, $actor, 'A valid reason', false);
        as_check(as_error($refused, $code, $status) && !metadata_exists('user', $target, 'iarf_suspension'),
            "suspend refuses {$label} with {$status} {$code} and writes no record");
    }
    as_user(15, 'approved');
    as_check(null === IARF_Account_Suspension::refusal(15, 1), 'refusal is null for an approved person who is not the actor');
    as_user(16, 'approved');
    $own = IARF_Account_Suspension::suspend(16, 16, 'A valid reason', false);
    as_check(as_error($own, 'user_suspend_forbidden', 403) && 'approved' === get_user_meta(16, 'iarf_approval_status', true),
        'a non-administrator cannot suspend their own account and keeps the approved state');

    as_user(20, 'approved');
    as_user(21, 'approved');
    as_user(22, 'approved');
    foreach (['ab', '   ', str_repeat('x', 1001)] as $bad_reason) {
        $refused = IARF_Account_Suspension::suspend(20, 1, $bad_reason, false);
        as_check(as_error($refused, 'suspension_reason_invalid', 400) && !metadata_exists('user', 20, 'iarf_suspension'),
            'a reason outside 3 to 1000 characters after trimming is refused with 400 and writes no record');
    }
    $shortest = IARF_Account_Suspension::suspend(21, 1, 'abc', true);
    $stored = get_user_meta(21, 'iarf_suspension', true);
    as_check(is_array($shortest) && true === ($shortest['success'] ?? null) && true === ($stored['hide_posts'] ?? null),
        'a three-character reason is accepted and hide_posts is recorded');

    // A failed mail is reported as email_sent false and does not undo the suspension or its record.
    as_reset();
    as_user(40, 'approved');
    $GLOBALS['as']['mail_fails'] = true;
    $failed = IARF_Account_Suspension::suspend(40, 1, 'A valid reason', false, true);
    as_check(is_array($failed) && true === ($failed['success'] ?? null) && false === ($failed['email_sent'] ?? null)
        && 'suspended' === get_user_meta(40, 'iarf_approval_status', true) && is_array(get_user_meta(40, 'iarf_suspension', true)),
        'a failed suspension mail reports email_sent false and leaves the suspension and its record in place');
    as_check(1 === count($GLOBALS['as']['suspension_mails']), 'the suspension mail is attempted once when it is asked for');
}

/** The three stored states, each suspended and then restored. */
function as_test_states(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(40, null);
    $GLOBALS['as']['current'] = 1;

    $suspended = IARF_Account_Suspension::suspend(40, 1, 'No stored state', false);
    $record = get_user_meta(40, 'iarf_suspension', true);
    as_check(is_array($suspended) && metadata_exists('user', 40, 'iarf_approval_status')
        && 'suspended' === get_user_meta(40, 'iarf_approval_status', true)
        && is_array($record) && array_key_exists('previous', $record) && null === $record['previous'],
        'an account with no state row is suspended through the add path and its record says previous null');
    as_check([40] === $GLOBALS['as']['sessions'], 'suspension ends the sign-in sessions of the suspended account');
    $GLOBALS['as']['sessions'] = [];
    as_clear_fired();
    $version_before = iarf_socket_token_version(40);
    $restored = IARF_Account_Suspension::restore(40, 1);
    as_check(is_array($restored) && true === ($restored['success'] ?? null)
        && !metadata_exists('user', 40, 'iarf_approval_status') && !metadata_exists('user', 40, 'iarf_suspension'),
        'restoring an account that had no state row deletes the row and the record');
    as_check(iarf_socket_token_version(40) > $version_before, 'restoring a deleted state row cuts live connections');
    as_check([] === $GLOBALS['as']['sessions'], 'restore ends no session');
    as_check(as_fired_meta('deleted_user_meta', 40, 'iarf_approval_status'),
        'the delete path fires deleted_user_meta for the approval state');

    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(41, '');
    $GLOBALS['as']['current'] = 1;
    $suspended = IARF_Account_Suspension::suspend(41, 1, 'Empty state row', false);
    $record = get_user_meta(41, 'iarf_suspension', true);
    as_check(is_array($suspended) && 'suspended' === get_user_meta(41, 'iarf_approval_status', true)
        && is_array($record) && '' === ($record['previous'] ?? 'missing'),
        'an account whose state row holds the empty string is suspended through the SQL path and keeps previous empty');
    as_check(2 === count($GLOBALS['as']['wpdb_sql']), 'the empty-string path runs one update and one id lookup');
    as_clear_fired();
    $version_before = iarf_socket_token_version(41);
    $restored = IARF_Account_Suspension::restore(41, 1);
    as_check(is_array($restored) && metadata_exists('user', 41, 'iarf_approval_status')
        && '' === get_user_meta(41, 'iarf_approval_status', true) && !metadata_exists('user', 41, 'iarf_suspension'),
        'restoring the empty-state account writes the empty string back and keeps the row');
    as_check(iarf_socket_token_version(41) > $version_before, 'restoring into the empty string cuts live connections');
    as_check(as_fired_meta('updated_user_meta', 41, 'iarf_approval_status'),
        'the update path fires updated_user_meta for the approval state');

    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(42, 'approved');
    $GLOBALS['as']['current'] = 1;
    IARF_Account_Suspension::suspend(42, 1, 'Approved state row', false);
    $record = get_user_meta(42, 'iarf_suspension', true);
    as_check(is_array($record) && 'approved' === ($record['previous'] ?? 'missing'),
        'an approved account keeps approved as the previous value');
    $restored = IARF_Account_Suspension::restore(42, 1);
    as_check(is_array($restored) && 'approved' === get_user_meta(42, 'iarf_approval_status', true)
        && !metadata_exists('user', 42, 'iarf_suspension'),
        'restoring the approved account writes approved back and removes the record');
}

/** Restore side effects: no welcome, no mail, no group joins, no approval stamp, hooks and the socket cut. */
function as_test_restore_side_effects(): void
{
    as_reset();
    $GLOBALS['as']['options']['iarf_new_member_groups'] = [7];
    $GLOBALS['as']['groups'][7] = ['name' => 'Welcome group', 'slug' => 'welcome-group'];
    $GLOBALS['as']['group_admins'][7] = [500];
    as_user(1, 'approved', [], ['manage_options']);
    as_user(50, 'approved');
    as_user(51, 'approved', ['iarf_approved_at' => '2026-01-10 09:00:00']);
    as_user(52, null, ['iarf_approved_at' => '2026-01-10 09:00:00']);
    $GLOBALS['as']['current'] = 1;
    as_put_meta(51, 'iarf_registration_incomplete', '0');
    as_put_meta(52, 'iarf_registration_incomplete', '0');

    IARF_Account_Suspension::suspend(50, 1, 'Restore side effects A', false);
    $GLOBALS['as']['mails'] = [];
    $GLOBALS['as']['suspension_mails'] = [];
    $GLOBALS['as']['joins'] = [];
    as_clear_fired();
    IARF_Account_Suspension::restore(50, 1);
    as_check(!metadata_exists('user', 50, 'iarf_approved_at'),
        'restore of an account that never had an approval time writes none');
    as_check([] === $GLOBALS['as']['suspension_mails'] && [] === $GLOBALS['as']['mails'] && [] === $GLOBALS['as']['joins'],
        'restore sends no suspension mail, no other mail and joins no group');
    as_check(as_fired_meta('updated_user_meta', 50, 'iarf_approval_status'),
        'the restore through the update path fires the approval-state update hook');

    IARF_Account_Suspension::suspend(51, 1, 'Restore side effects, first steps', false);
    IARF_Account_Suspension::restore(51, 1);
    as_check('approved' === get_user_meta(51, 'iarf_approval_status', true) && !metadata_exists('user', 51, 'iarf_first_steps'),
        'a new member who had not finished the first steps is still offered them after a restore');

    IARF_Account_Suspension::suspend(52, 1, 'Restore side effects B', false);
    $GLOBALS['as']['mails'] = [];
    $GLOBALS['as']['suspension_mails'] = [];
    $GLOBALS['as']['joins'] = [];
    as_clear_fired();
    $version_before = iarf_socket_token_version(52);
    IARF_Account_Suspension::restore(52, 1);
    as_check('2026-01-10 09:00:00' === get_user_meta(52, 'iarf_approved_at', true),
        'restore keeps the approval time the account already had');
    as_check([] === $GLOBALS['as']['suspension_mails'] && [] === $GLOBALS['as']['mails'] && [] === $GLOBALS['as']['joins'],
        'restore of a historical account joins no group and sends nothing');
    as_check(as_fired_meta('deleted_user_meta', 52, 'iarf_approval_status'),
        'restoring a historical account removes its state through the delete path');
    as_check(iarf_socket_token_version(52) > $version_before, 'a written restore still cuts live connections');

    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(53, null);
    $GLOBALS['as']['current'] = 1;
    IARF_Account_Suspension::suspend(53, 1, 'Delete path', false);
    as_clear_fired();
    IARF_Account_Suspension::restore(53, 1);
    as_check(!metadata_exists('user', 53, 'iarf_approved_at'), 'the delete-path restore writes no approval time either');
}

/** A second administrator moves the state between the read and the write. */
function as_test_race(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(60, 'approved');
    $GLOBALS['as']['current'] = 1;
    $GLOBALS['as']['race'][60] = static function (): void {
        $GLOBALS['as']['meta'][60]['iarf_approval_status'] = 'rejected';
    };
    $raced = IARF_Account_Suspension::suspend(60, 1, 'A raced suspension', false);
    as_check(as_error($raced, 'suspension_state_conflict', 409)
        && !metadata_exists('user', 60, 'iarf_suspension')
        && 'rejected' === $GLOBALS['as']['meta'][60]['iarf_approval_status'],
        'a suspension that loses the race answers 409, leaves no record and keeps the other decision');

    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(61, 'suspended');
    $GLOBALS['as']['current'] = 1;
    $again = IARF_Account_Suspension::suspend(61, 1, 'Suspend it twice', false);
    as_check(as_error($again, 'suspension_state_conflict', 409), 'a second suspension of a suspended account answers 409');

    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(62, '');
    $GLOBALS['as']['current'] = 1;
    $GLOBALS['as']['race'][62] = static function (): void {
        $GLOBALS['as']['meta'][62]['iarf_approval_status'] = 'approved';
    };
    $raced_sql = IARF_Account_Suspension::suspend(62, 1, 'A raced empty state', false);
    as_check(as_error($raced_sql, 'suspension_state_conflict', 409)
        && !metadata_exists('user', 62, 'iarf_suspension')
        && 'approved' === $GLOBALS['as']['meta'][62]['iarf_approval_status'],
        'a raced empty-string state answers 409, leaves no record and keeps the other value');
}

/** A write that claims success but does not stick is undone and answered with 503. */
function as_test_read_back_failure(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(70, 'approved');
    $GLOBALS['as']['current'] = 1;
    $GLOBALS['as']['lie_state_writes'] = true;
    $failed = IARF_Account_Suspension::suspend(70, 1, 'A write that does not stick', false);
    as_check(as_error($failed, 'suspension_unavailable', 503),
        'a suspension whose read-back differs answers 503 suspension_unavailable');
    as_check('approved' === get_user_meta(70, 'iarf_approval_status', true)
        && !metadata_exists('user', 70, 'iarf_suspension'),
        'a failed read-back leaves the previous state and removes the record');
    $GLOBALS['as']['lie_state_writes'] = false;
}

/** Sign-in, application passwords and the login notice. */
function as_test_sign_in(): void
{
    as_reset();
    as_user(80, 'suspended');
    as_user(81, 'approved');
    $suspended_user = new WP_User(80);
    $approved_user = new WP_User(81);
    $fallback = IARF_Account_Suspension::sign_in_message();
    as_check('Your account is suspended. Please contact the site administrator.' === $fallback,
        'without a support contact the message is the fallback sentence');
    $refused = IARF_Account_Suspension::refuse_suspended_sign_in($suspended_user, 'user80', 'right-password');
    as_check($refused instanceof WP_Error && 'account_suspended' === $refused->get_error_code()
        && $fallback === $refused->get_error_message(),
        'a suspended account with the right password is refused with account_suspended and the fallback message');
    $wrong = new WP_Error('incorrect_password', 'The password is incorrect.');
    as_check(IARF_Account_Suspension::refuse_suspended_sign_in($wrong, 'user80', 'wrong') === $wrong,
        'a wrong-password error passes through unchanged, so a stranger learns nothing');
    as_check(IARF_Account_Suspension::refuse_suspended_sign_in($approved_user, 'user81', 'right') === $approved_user,
        'an approved account passes through sign-in');
    as_check(false === apply_filters('determine_current_user', 80) && 81 === apply_filters('determine_current_user', 81)
        && false === apply_filters('determine_current_user', false),
        'a session opened during the suspension belongs to nobody, and other sessions are left alone');

    add_filter('iarf_account_support_contact', static fn(): array => ['email' => 'support@example.test', 'label' => 'Contact the office']);
    $message = IARF_Account_Suspension::sign_in_message();
    $named = IARF_Account_Suspension::refuse_suspended_sign_in($suspended_user);
    as_check('Your account is suspended. To find out why, write to support@example.test.' === $message
        && $named instanceof WP_Error && $named->get_error_message() === esc_html($message),
        'the sign-in message names the e-mail address of the support contact, without the label of its link');

    as_check(as_filter_registered('authenticate', 100, 3),
        'register_hooks adds the authenticate filter at priority 100 with three arguments');
    as_check(as_filter_registered('wp_is_application_passwords_available_for_user', 100, 2),
        'register_hooks adds the application-passwords filter');
    as_check(false === IARF_Account_Suspension::application_passwords_for_user(true, $suspended_user)
        && false === IARF_Account_Suspension::application_passwords_for_user(true, 80),
        'application passwords are refused for a suspended account whether it arrives as an object or a number');
    as_check(true === IARF_Account_Suspension::application_passwords_for_user(true, $approved_user)
        && true === IARF_Account_Suspension::application_passwords_for_user(true, 81),
        'application passwords pass through for other accounts');
    as_check(false === IARF_Account_Suspension::application_passwords_for_user(false, 81),
        'an unavailable answer stays unavailable');

    // Pandatask calls this exactly so: its own answer first, then the user ID.
    $question = 'pandatask_account_receives_email';
    as_check(false === apply_filters($question, true, 80) && false === apply_filters($question, true, '80'),
        'a suspended account gets no mail from Pandatask');
    as_check(true === apply_filters($question, true, 81) && true === apply_filters($question, true, 0),
        'everybody else gets it');
    as_check(false === apply_filters($question, false, 81), 'a no from the plugin stays a no');

    $_GET['network_identity'] = 'suspended';
    $notice = apply_filters('login_message', '');
    unset($_GET['network_identity']);
    as_check(str_contains($notice, 'support@example.test') && str_contains($notice, 'class="message"'),
        'the login page shows the suspended notice from the filter');
    as_check(str_contains(IARF_Identity_Presentation::login_url('suspended'), 'network_identity=suspended')
        && !str_contains(IARF_Identity_Presentation::login_url('not-a-notice'), 'network_identity'),
        'login_url carries the suspended notice and only a known outcome');
}

/** Sessions are ended on suspension only, never on restore or on a refused suspension. */
function as_test_sessions(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(90, 'approved');
    as_user(91, 'pending');
    $GLOBALS['as']['current'] = 1;
    IARF_Account_Suspension::suspend(90, 1, 'Sessions on suspension', false);
    as_check([90] === $GLOBALS['as']['sessions'], 'destroy_all is called for the suspended user on suspension');
    $GLOBALS['as']['sessions'] = [];
    IARF_Account_Suspension::restore(90, 1);
    as_check([] === $GLOBALS['as']['sessions'], 'destroy_all is not called on restore');
    $refused = IARF_Account_Suspension::suspend(91, 1, 'A refused suspension', false);
    as_check($refused instanceof WP_Error && [] === $GLOBALS['as']['sessions'],
        'destroy_all is not called when a suspension is refused');
}

/** The security log holds the numbers and the source, never the reason or the person. */
function as_test_audit(): void
{
    as_reset();
    file_put_contents($GLOBALS['as_log'], '');
    as_user(1, 'approved', [], ['manage_options']);
    as_user(100, 'approved', [], []);
    $GLOBALS['as']['users'][100]['user_email'] = 'hidden100@example.test';
    $GLOBALS['as']['users'][100]['display_name'] = 'Hidden Hundred';
    $GLOBALS['as']['current'] = 1;
    IARF_Account_Suspension::suspend(100, 1, 'Repeated disruption of meetings', false);
    IARF_Account_Suspension::restore(100, 1);
    $suspended_entry = as_audit_entry('account_suspended');
    $restored_entry = as_audit_entry('account_restored');
    as_check(is_array($suspended_entry) && '1' === (string) ($suspended_entry['context']['actor_id'] ?? '')
        && '100' === (string) ($suspended_entry['context']['target_user_id'] ?? '')
        && 'administrator' === ($suspended_entry['context']['source'] ?? ''),
        'the suspension audit names the actor, target and administrator source');
    as_check(is_array($restored_entry) && '1' === (string) ($restored_entry['context']['actor_id'] ?? '')
        && '100' === (string) ($restored_entry['context']['target_user_id'] ?? '')
        && 'administrator' === ($restored_entry['context']['source'] ?? ''),
        'the restore audit names the actor, target and administrator source');
    $log = (string) file_get_contents($GLOBALS['as_log']);
    as_check(!str_contains($log, 'Repeated disruption of meetings') && !str_contains($log, 'hidden100@example.test')
        && !str_contains($log, 'Hidden Hundred'),
        'the audit log contains no reason, e-mail address or display name');
    as_check(1 === count(array_filter(as_audit_entries(), static fn(array $entry): bool => 'account_suspended' === ($entry['event'] ?? ''))),
        'one suspension writes one suspension event');
}

/** The mail gate: a suspended recipient is skipped except for the suspension notice itself. */
function as_test_mail_gate(): void
{
    as_reset();
    as_user(110, 'suspended');
    as_user(111, 'approved');
    $transport = new AS_Transport();
    IARF_Email_Delivery_Service::instance()->set_transport($transport);

    $skipped = IARF_Email_Delivery_Service::deliver_static(as_email(110));
    as_check($skipped instanceof IARF_Email_Transport_Result && $skipped->is_skipped()
        && 'skipped' === $skipped->code() && 'account_suspended' === ($skipped->metadata()['suppression_reason'] ?? null)
        && 0 === $transport->sends,
        'mail to a suspended account is skipped as account_suspended and the transport is not called');

    $notice = IARF_Email_Delivery_Service::deliver_static(as_email(110, [IARF_Account_Suspension::NOTICE_MARKER => true]));
    as_check($notice instanceof IARF_Email_Transport_Result && $notice->is_success() && !$notice->is_skipped()
        && 1 === $transport->sends,
        'the suspension notice itself is sent to the suspended account');

    $approved = IARF_Email_Delivery_Service::deliver_static(as_email(111));
    as_check($approved instanceof IARF_Email_Transport_Result && $approved->is_success() && 2 === $transport->sends,
        'mail to an approved account is sent');

    $visitor = IARF_Email_Delivery_Service::deliver_static(as_email(0, [], 'visitor@example.test'));
    as_check($visitor instanceof IARF_Email_Transport_Result && $visitor->is_success() && 3 === $transport->sends,
        'mail with no recipient account is sent');
}

/** The push gate returns the empty result before any device is read. */
function as_test_push_gate(): void
{
    as_reset();
    as_user(120, 'suspended');
    as_user(121, 'approved');
    IARF_Push_Device_Service::$transport_calls = 0;
    $suspended = iarf_web_push_deliver(120, ['title' => 'x']);
    as_check(['accepted' => [], 'failed' => []] === $suspended && 0 === IARF_Push_Device_Service::$transport_calls,
        'a suspended account gets the empty push result and its devices are never read');
    $approved = iarf_web_push_deliver(121, ['title' => 'x']);
    as_check(['accepted' => [], 'failed' => []] === $approved && 1 === IARF_Push_Device_Service::$transport_calls,
        'an approved account with no devices gets the same empty result without error');
}

/** Post visibility through the real unapproved list. */
function as_test_visibility(): void
{
    as_reset();
    as_user(200, 'approved');
    as_user(201, 'approved');
    as_user(202, 'suspended', ['iarf_suspension' => as_record(1, '2026-12-27 10:15:00', 'Kept visible', false, 'approved')]);
    as_user(203, 'suspended', ['iarf_suspension' => as_record(1, '2026-12-27 10:15:00', 'Hidden posts', true, 'approved')]);
    as_user(204, 'pending');
    as_user(205, 'rejected');
    as_user(206, 'suspended');
    as_user(207, 'suspended', ['iarf_suspension' => ['previous' => 'approved', 'by' => 1, 'at' => '2026-12-27 10:15:00', 'reason' => 'Damaged', 'hide_posts' => 'no']]);
    as_user(208, 'suspended', ['iarf_suspension' => ['by' => 1, 'at' => '2026-12-27 10:15:00', 'reason' => 'Damaged', 'hide_posts' => false]]);
    as_user(209, 'suspended', ['iarf_suspension' => as_record(1, '2026-12-27 10:15:00', 'ab', false, 'approved')]);
    as_clear_unapproved_cache();

    $hidden = iarf_activity_hidden_owner_ids(200);
    as_check(is_array($hidden) && !in_array(201, $hidden, true) && !in_array(202, $hidden, true),
        'an approved author and a suspended author whose posts stay visible are not hidden');
    as_check(is_array($hidden) && in_array(203, $hidden, true), 'a suspended author asking for hidden posts is hidden');
    as_check(is_array($hidden) && in_array(204, $hidden, true) && in_array(205, $hidden, true),
        'pending and rejected authors are hidden');
    as_check(is_array($hidden) && in_array(206, $hidden, true) && in_array(207, $hidden, true)
        && in_array(208, $hidden, true) && in_array(209, $hidden, true),
        'a missing or damaged record hides a suspended author');
    as_check(true === iarf_activity_owner_is_visible(202, 200) && true === iarf_activity_owner_is_visible(201, 200),
        'the visible suspended author and the approved author are visible to a member');
    as_check(false === iarf_activity_owner_is_visible(203, 200) && false === iarf_activity_owner_is_visible(204, 200)
        && false === iarf_activity_owner_is_visible(205, 200),
        'hidden authors are not visible to a member');
    $unapproved = iarf_unapproved_user_ids();
    as_check(is_array($unapproved) && in_array(202, $unapproved, true) && in_array(203, $unapproved, true),
        'the unapproved list still includes suspended accounts, so people pickers are unchanged');

    as_reset();
    as_user(200, 'approved');
    as_user(210, 'pending');
    as_user(211, 'pending');
    as_user(212, 'pending');
    as_user(213, 'suspended', ['iarf_suspension' => as_record(1, '2026-12-27 10:15:00', 'Suspended one', false, 'approved')]);
    as_user(214, 'suspended', ['iarf_suspension' => as_record(1, '2026-12-27 10:15:00', 'Suspended two', false, 'approved')]);
    iarf_unapproved_user_ids();
    as_clear_unapproved_cache();
    $GLOBALS['as']['meta_reads'] = [];
    $hidden = iarf_activity_hidden_owner_ids(200);
    as_check(is_array($hidden) && $hidden === [210, 211, 212], 'a member sees the hidden list hold only the pending authors');
    as_check(2 === as_record_reads(), 'the hidden list reads the suspension record once for each suspended author, not once per author');
}

/** An account can lose its record while it is suspended, for example when its personal data is erased. */
function as_test_damaged(): void
{
    foreach ([[], ['iarf_suspension' => 'nonsense']] as $record) {
        as_reset();
        as_user(1, 'approved', [], ['manage_options']);
        as_user(300, 'suspended', $record);
        $GLOBALS['as']['current'] = 1;
        as_check(['at' => '', 'by' => 0, 'by_name' => '', 'reason' => '', 'hide_posts' => true] === IARF_Account_Suspension::details(300),
            'a suspended account without a readable record is shown as suspended, with nothing known about it');
        as_check(false === IARF_Account_Suspension::keeps_posts_visible(300), 'its posts stay hidden');
        as_check(['success' => true] === IARF_Account_Suspension::restore(300, 1)
            && 'approved' === get_user_meta(300, 'iarf_approval_status', true),
            'it can be restored, to the only state that can be suspended');
        as_check('' === get_user_meta(300, 'iarf_approved_at', true), 'that restore stamps no approval time');
        as_check('' === get_user_meta(300, 'iarf_suspension', true), 'the unreadable record is gone');
    }
}

/** A restore that could not remove its record must not stand in the way of a later suspension. */
function as_test_left_record(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(310, 'approved', ['iarf_suspension' => as_record(1, '2026-11-01 08:00:00', 'An old reason', true, 'approved')]);
    as_user(311, 'approved');
    $GLOBALS['as']['current'] = 1;
    as_check(null === IARF_Account_Suspension::details(310), 'a record on an account that is not suspended is not shown');
    $answer = IARF_Account_Suspension::suspend(310, 1, 'A new reason', false);
    as_check('Wrote "it\'s fine" to C:\\Users' === (IARF_Account_Suspension::suspend(311, 1, 'Wrote "it\'s fine" to C:\\Users', false)['suspension']['reason'] ?? ''),
        'quotes and backslashes in the reason are kept as they were typed');
    as_check(is_array($answer) && 'A new reason' === $answer['suspension']['reason'] && false === $answer['suspension']['hide_posts'],
        'the account can be suspended again, and the new record replaces the old one');
}

/** Two administrators at once: the record belongs to the one who came first. */
function as_test_two_administrators(): void
{
    as_reset();
    as_user(1, 'approved', [], ['manage_options']);
    as_user(2, 'approved', [], ['manage_options']);
    as_user(320, 'approved');
    $GLOBALS['as']['current'] = 1;
    $first = null;
    $GLOBALS['as']['before_lock'] = static function () use (&$first): void {
        $first = IARF_Account_Suspension::suspend(320, 2, 'The first reason', false);
    };
    $second = IARF_Account_Suspension::suspend(320, 1, 'The second reason', true);
    as_check(is_array($first) && true === $first['success'], 'the first administrator suspends the account');
    as_check(as_error($second, 'suspension_state_conflict', 409), 'the second is told that the state has changed');
    $details = IARF_Account_Suspension::details(320);
    as_check('The first reason' === $details['reason'] && 2 === $details['by'], 'the record of the first is untouched');

    $GLOBALS['as']['before_lock'] = static function () use (&$first): void {
        $first = IARF_Account_Suspension::restore(320, 2);
    };
    $second = IARF_Account_Suspension::restore(320, 1);
    as_check(['success' => true] === $first && as_error($second, 'suspension_state_conflict', 409), 'only one of two restores counts');
    as_check('approved' === get_user_meta(320, 'iarf_approval_status', true), 'the account is back');
    as_check([] === ($GLOBALS['as']['locks'] ?? []), 'no lock is left behind');

    $GLOBALS['as']['lock_refused'] = true;
    as_check(as_error(IARF_Account_Suspension::suspend(320, 1, 'A reason', false), 'suspension_state_conflict', 409)
        && 'approved' === get_user_meta(320, 'iarf_approval_status', true)
        && '' === get_user_meta(320, 'iarf_suspension', true),
        'without the lock nothing is written');
}

/** is_suspended answers for every stored state. */
function as_test_is_suspended(): void
{
    as_reset();
    as_user(400, 'approved');
    as_user(401, 'pending');
    as_user(402, '');
    as_user(403, null);
    as_user(404, 'suspended', ['iarf_suspension' => as_record(1, '2026-12-27 10:15:00', 'Suspended', false, 'approved')]);
    as_check(!IARF_Account_Suspension::is_suspended(400) && !IARF_Account_Suspension::is_suspended(401)
        && !IARF_Account_Suspension::is_suspended(402) && !IARF_Account_Suspension::is_suspended(403)
        && !IARF_Account_Suspension::is_suspended(0),
        'is_suspended is false for approved, pending, empty, missing and id zero');
    as_check(IARF_Account_Suspension::is_suspended(404), 'is_suspended is true for a stored suspended state');
    as_check(true === IARF_Account_Suspension::keeps_posts_visible(404)
        && false === IARF_Account_Suspension::keeps_posts_visible(400),
        'keeps_posts_visible is true only for a suspended account whose record says so');
    as_check([404] === IARF_Account_Suspension::ids_keeping_posts_visible([400, 404, 401]),
        'ids_keeping_posts_visible answers for the suspended account only');
    as_check(false === iarf_user_can_manage_own_app_media(404) && true === iarf_user_can_manage_own_app_media(400),
        'the app media helper refuses a suspended account and allows an approved one');
    as_check(false === IARF_LMS_Access_Policy::is_network_member(404)
        && true === IARF_LMS_Access_Policy::is_network_member(400)
        && false === IARF_LMS_Access_Policy::is_network_member(0),
        'the LMS membership rule refuses a suspended account, allows an approved one and refuses id zero');
}

/** Only a group the account alone administers is named. */
function as_test_sole_admin_groups(): void
{
    as_reset();
    as_user(500, 'approved');
    as_user(501, 'approved');
    $GLOBALS['as']['membership'][500] = [1, 2, 3, 4];
    $GLOBALS['as']['group_admins'][1] = [500];
    $GLOBALS['as']['group_admins'][2] = [500, 501];
    $GLOBALS['as']['group_admins'][3] = [500];
    $GLOBALS['as']['group_admins'][4] = [501];
    $GLOBALS['as']['groups'][1] = ['name' => 'Alpha &amp; Co', 'slug' => 'alpha'];
    $GLOBALS['as']['groups'][2] = ['name' => 'Shared', 'slug' => 'shared'];
    $GLOBALS['as']['groups'][3] = ['name' => 'Gamma', 'slug' => 'gamma'];
    $GLOBALS['as']['groups'][4] = ['name' => 'Other', 'slug' => 'other'];
    as_check(['Alpha & Co', 'Gamma'] === IARF_Account_Suspension::sole_admin_groups(500),
        'sole_admin_groups names only the groups the account alone administers, decoded');
    as_check([] === IARF_Account_Suspension::sole_admin_groups(0), 'sole_admin_groups of id zero is empty');
    as_user(501, 'suspended');
    as_check(['Alpha & Co', 'Shared', 'Gamma'] === IARF_Account_Suspension::sole_admin_groups(500),
        'a group whose other administrator is suspended is named as well');
}

/** The personal data register holds two readable entries and exports no actor or previous state. */
function as_test_personal_data_register(): void
{
    $entries = require dirname(__DIR__) . '/wp-content/plugins/iarf-network/config/personal-data-register.php';
    $suspension = array_values(array_filter($entries, static fn(array $entry): bool => 'iarf_suspension' === ($entry['meta'] ?? null)));
    as_check(2 === count($suspension), 'the register has exactly two entries for the suspension record');
    $keys = array_map(static fn(array $entry): string => (string) ($entry['export']['key'] ?? ''), $suspension);
    sort($keys);
    as_check(['at', 'reason'] === $keys, 'the two entries export the time and the reason');
    $complete = true;
    foreach ($suspension as $entry) {
        $complete = $complete && 'delete' === ($entry['erase'] ?? null) && 'settings' === ($entry['export']['item'] ?? null);
    }
    as_check($complete, 'both entries are erased with the account and written into the settings item');
    $no_hidden_keys = true;
    foreach ($suspension as $entry) {
        $no_hidden_keys = $no_hidden_keys && in_array($entry['export']['key'] ?? null, ['at', 'reason'], true);
    }
    as_check($no_hidden_keys, 'no suspension entry exports the actor or the previous state');
}

as_test_rules();
as_test_states();
as_test_restore_side_effects();
as_test_race();
as_test_read_back_failure();
as_test_sign_in();
as_test_sessions();
as_test_audit();
as_test_mail_gate();
as_test_push_gate();
as_test_visibility();
as_test_damaged();
as_test_left_record();
as_test_two_administrators();
as_test_is_suspended();
as_test_sole_admin_groups();
as_test_personal_data_register();

@unlink($GLOBALS['as_log']);
if ($GLOBALS['as_failures'] > 0) {
    fwrite(STDERR, "FAIL account suspension: {$GLOBALS['as_checks']} checks, {$GLOBALS['as_failures']} failed\n");
    exit(1);
}
echo "Account suspension: {$GLOBALS['as_checks']} checks, 0 failed.\n";
