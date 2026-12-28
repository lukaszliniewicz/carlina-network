<?php
/**
 * The world the report tests run in. It loads the production report classes and the parts of the Network they call, and stands
 * in for WordPress, BuddyPress and the app's own access rules. Those rules (who may see an activity, who is an approved member,
 * who may open a conversation) are answered from scenario tables here; the real rules have tests of their own. The database is
 * the SQLite stand-in in reports-test-database.php, with the production column names.
 *
 * A test file defines ABSPATH, then requires this file, then calls rw_reset() before each scenario.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
}
if (!defined('DB_NAME')) {
    define('DB_NAME', 'network');
}
if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
    define('HOUR_IN_SECONDS', 3600);
    define('DAY_IN_SECONDS', 86400);
}

require_once __DIR__ . '/reports-test-database.php';

const RW_PLUGIN = ABSPATH . 'wp-content/plugins/iarf-network/';

// The report classes, then the Network code they use: the plain text helper, the messaging service, the delivery ledger, the
// mail locale, the personal-data register and its support class.
require_once RW_PLUGIN . 'inc/plain-text.php';
require_once RW_PLUGIN . 'inc/notifications/class-mail-locale.php';
require_once RW_PLUGIN . 'inc/notifications/calendar-time.php';
require_once RW_PLUGIN . 'inc/notifications/delivery.php';
require_once RW_PLUGIN . 'inc/notifications/account-delivery.php';
require_once RW_PLUGIN . 'inc/privacy/class-personal-data-support.php';
require_once RW_PLUGIN . 'inc/privacy/class-personal-data-register.php';
require_once RW_PLUGIN . 'inc/services/class-messaging-service.php';
foreach (['class-report-text', 'class-report-locks', 'class-report-store', 'class-report-things', 'class-report-handlers',
    'class-report-cases', 'class-report-service', 'class-report-mail', 'class-report-lifecycle', 'class-report-privacy',
    'class-report-controller'] as $report_file) {
    require_once RW_PLUGIN . 'inc/moderation/' . $report_file . '.php';
}

/* ---------------------------------------------------------------- WordPress and BuddyPress stand-ins */

final class WP_Error
{
    public function __construct(public string $code = '', public string $message = '', public mixed $data = null)
    {
    }

    public function get_error_code(): string
    {
        return $this->code;
    }

    public function get_error_message(): string
    {
        return $this->message;
    }

    public function get_error_data(): mixed
    {
        return $this->data;
    }
}

final class WP_User
{
    public int $ID;
    public string $display_name;
    public string $user_email;
    public string $user_nicename;
    public array $roles = [];

    public function __construct(int $id, string $name, string $email, array $roles = [])
    {
        $this->ID = $id;
        $this->display_name = $name;
        $this->user_email = $email;
        $this->user_nicename = strtolower(str_replace(' ', '-', $name));
        $this->roles = $roles;
    }
}

final class WP_REST_Request
{
    private array $params;

    public function __construct(private string $method, private string $route, array $params = [])
    {
        $this->params = $params;
    }

    public function get_param(string $key): mixed
    {
        return $this->params[$key] ?? null;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function get_method(): string
    {
        return $this->method;
    }
}

final class WP_REST_Response
{
    /** @var array<string, string> */
    public array $headers = [];

    public function __construct(public mixed $data = null, public int $status = 200)
    {
    }

    public function header(string $name, string $value): void
    {
        $this->headers[$name] = $value;
    }

    public function get_data(): mixed
    {
        return $this->data;
    }

    public function get_status(): int
    {
        return $this->status;
    }
}

function rw(): array
{
    return $GLOBALS['rw'];
}

function rw_db(): Reports_Test_Database
{
    return $GLOBALS['wpdb'];
}

/** Empty the world: a new database with the tables the report code and its neighbours use, and no scenario state. */
function rw_reset(string $charset = 'utf8mb4'): void
{
    $GLOBALS['wpdb'] = new Reports_Test_Database($charset);
    rw_db()->exec_schema(<<<'SQL'
CREATE TABLE wp_bp_activity (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, component TEXT NOT NULL, type TEXT NOT NULL,
    item_id INTEGER NOT NULL DEFAULT 0, secondary_item_id INTEGER NOT NULL DEFAULT 0, hide_sitewide INTEGER NOT NULL DEFAULT 0,
    is_spam INTEGER NOT NULL DEFAULT 0, content TEXT NOT NULL, date_recorded TEXT NOT NULL);
CREATE TABLE wp_bp_groups (id INTEGER PRIMARY KEY, name TEXT NOT NULL, slug TEXT NOT NULL);
CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
    is_admin INTEGER NOT NULL DEFAULT 0, is_mod INTEGER NOT NULL DEFAULT 0, is_banned INTEGER NOT NULL DEFAULT 0,
    is_confirmed INTEGER NOT NULL DEFAULT 1);
CREATE TABLE wp_iarf_chat_threads (id INTEGER PRIMARY KEY, subject TEXT, type TEXT NOT NULL DEFAULT 'private',
    participant_key TEXT, updated_at TEXT, last_message_preview TEXT, last_sender_id INTEGER);
CREATE TABLE wp_iarf_chat_participants (thread_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_deleted INTEGER NOT NULL DEFAULT 0,
    last_read_at TEXT, unread_count INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (thread_id, user_id));
CREATE TABLE wp_iarf_chat_messages (id INTEGER PRIMARY KEY, thread_id INTEGER NOT NULL, sender_id INTEGER NOT NULL,
    content TEXT NOT NULL, type TEXT NOT NULL DEFAULT 'text', meta TEXT, created_at TEXT NOT NULL, is_edited INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_iarf_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, thing TEXT NOT NULL DEFAULT '',
    object_id INTEGER NOT NULL, group_id INTEGER NOT NULL DEFAULT 0, author_id INTEGER NOT NULL DEFAULT 0, reporter_id INTEGER NOT NULL DEFAULT 0,
    reason TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', words TEXT NOT NULL DEFAULT '', context TEXT NOT NULL DEFAULT '',
    state TEXT NOT NULL DEFAULT 'open', closed_by INTEGER NOT NULL DEFAULT 0, closed_at TEXT NULL, created_at TEXT NOT NULL);
CREATE INDEX wp_iarf_reports_state ON wp_iarf_reports (state, kind, object_id);
CREATE INDEX wp_iarf_reports_reporter ON wp_iarf_reports (reporter_id);
CREATE INDEX wp_iarf_reports_author ON wp_iarf_reports (author_id);
CREATE TABLE wp_iarf_notification_deliveries (id INTEGER PRIMARY KEY AUTOINCREMENT, source_type TEXT NOT NULL,
    source_id INTEGER NOT NULL, recipient_id INTEGER NOT NULL, channel TEXT NOT NULL, status TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0, locked_at TEXT NULL, created_at TEXT NULL, updated_at TEXT NULL, sent_at TEXT NULL,
    last_error TEXT NULL, UNIQUE (source_type, source_id, recipient_id, channel));
SQL);
    $GLOBALS['rw'] = [
        'users' => [], 'admins' => [], 'unapproved' => [], 'hidden_owners' => [], 'cannot_view' => [],
        'activity_meta' => [], 'current' => 0, 'options' => ['admin_email' => 'notices@example.test'],
        'actions' => [], 'routes' => [], 'scheduled' => [], 'mails' => [], 'mail_result' => true,
        'audit' => [], 'socket' => [], 'deleted_hooks' => [],
    ];
}

/** Register a member. Roles are 'admin' or none. An unapproved member is set with rw_unapprove(). */
function rw_user(int $id, string $name, bool $admin = false): void
{
    $GLOBALS['rw']['users'][$id] = new WP_User($id, $name, 'member' . $id . '@example.test', $admin ? ['administrator'] : ['subscriber']);
    if ($admin) {
        $GLOBALS['rw']['admins'][] = $id;
    }
}

function rw_unapprove(int $id): void
{
    $GLOBALS['rw']['unapproved'][] = $id;
}

function rw_as(int $id): void
{
    $GLOBALS['rw']['current'] = $id;
}

function rw_group(int $id, string $name): void
{
    rw_db()->insert('wp_bp_groups', ['id' => $id, 'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name))]);
}

/** A group membership. $role is member, mod, admin, banned or pending. */
function rw_join(int $group, int $user, string $role = 'member'): void
{
    rw_db()->insert('wp_bp_groups_members', [
        'group_id' => $group,
        'user_id' => $user,
        'is_admin' => 'admin' === $role ? 1 : 0,
        'is_mod' => 'mod' === $role ? 1 : 0,
        'is_banned' => 'banned' === $role ? 1 : 0,
        'is_confirmed' => 'pending' === $role ? 0 : 1,
    ]);
}

/** A post in a group, or in the public activity stream when $group is null. */
function rw_post(int $id, int $author, ?int $group = null, string $html = '<p>A post.</p>', bool $spam = false): void
{
    rw_db()->insert('wp_bp_activity', [
        'id' => $id, 'user_id' => $author, 'component' => null === $group ? 'activity' : 'groups', 'type' => 'activity_update',
        'item_id' => $group ?? 0, 'secondary_item_id' => 0, 'hide_sitewide' => 0, 'is_spam' => $spam ? 1 : 0,
        'content' => $html, 'date_recorded' => '2026-12-20 09:00:00',
    ]);
}

/** A reply under a post. $parent is the comment it answers, or the post itself for a reply to the post. */
function rw_reply(int $id, int $author, int $root, int $parent, string $html = '<p>A reply.</p>', bool $spam = false): void
{
    rw_db()->insert('wp_bp_activity', [
        'id' => $id, 'user_id' => $author, 'component' => (string) (rw_db()->scalar("SELECT component FROM wp_bp_activity WHERE id = {$root}") ?? 'activity'),
        'type' => 'activity_comment', 'item_id' => $root, 'secondary_item_id' => $parent, 'hide_sitewide' => 0,
        'is_spam' => $spam ? 1 : 0, 'content' => $html, 'date_recorded' => '2026-12-21 10:00:00',
    ]);
}

function rw_topic(int $activity, string $title): void
{
    $GLOBALS['rw']['activity_meta'][$activity]['iarf_topic_title'] = $title;
}

function rw_thread(int $id, string $type = 'private'): void
{
    rw_db()->insert('wp_iarf_chat_threads', ['id' => $id, 'type' => $type, 'participant_key' => 'k' . $id, 'updated_at' => '2026-12-20 08:00:00']);
}

/** A participant in a conversation. $deleted is 1 when they have removed it from their list. */
function rw_participant(int $thread, int $user, int $deleted = 0): void
{
    rw_db()->insert('wp_iarf_chat_participants', ['thread_id' => $thread, 'user_id' => $user, 'is_deleted' => $deleted]);
}

function rw_message(int $id, int $thread, int $sender, string $html = '<p>A message.</p>', string $type = 'text'): void
{
    rw_db()->insert('wp_iarf_chat_messages', [
        'id' => $id, 'thread_id' => $thread, 'sender_id' => $sender, 'content' => $html, 'type' => $type,
        'created_at' => '2026-12-22 12:00:00',
    ]);
}

/** The reports a test wrote directly, for states the report routes cannot reach by themselves. */
function rw_row(string $table, array $where): ?array
{
    $conditions = [];
    foreach ($where as $column => $value) {
        $conditions[] = rw_db()->prepare('`' . $column . '` = %s', (string) $value);
    }
    $row = rw_db()->get_row('SELECT * FROM `' . $table . '` WHERE ' . implode(' AND ', $conditions), ARRAY_A);
    return is_array($row) ? $row : null;
}

function rw_reports(): array
{
    return rw_db()->get_results('SELECT * FROM wp_iarf_reports ORDER BY id', ARRAY_A);
}

/** The mails the code queued for the hook, run now. Returns how many ran. */
function rw_run_scheduled(string $hook): int
{
    $ran = 0;
    foreach ($GLOBALS['rw']['scheduled'] as $key => $event) {
        if ($event['hook'] !== $hook) {
            continue;
        }
        unset($GLOBALS['rw']['scheduled'][$key]);
        do_action($hook, ...$event['args']);
        $ran++;
    }
    return $ran;
}

function __($text, $domain = ''): string
{
    return (string) $text;
}

function esc_html__($text, $domain = ''): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function esc_html($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function wp_strip_all_tags($text): string
{
    return trim(strip_tags((string) $text));
}

function wp_check_invalid_utf8($text): string
{
    return mb_check_encoding((string) $text, 'UTF-8') ? (string) $text : (string) mb_convert_encoding((string) $text, 'UTF-8', 'UTF-8');
}

function wp_json_encode($data, $options = 0, $depth = 512)
{
    return json_encode($data, $options, $depth);
}

function wp_specialchars_decode($text, $quote = ENT_QUOTES): string
{
    return htmlspecialchars_decode((string) $text, $quote);
}

function sanitize_key($key): string
{
    return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

function current_time($type, $gmt = false): string
{
    return gmdate('Y-m-d H:i:s');
}

function wp_date($format, $timestamp = null, $timezone = null): string
{
    return (new DateTimeImmutable('@' . (int) $timestamp))->setTimezone($timezone ?? new DateTimeZone('UTC'))->format((string) $format);
}

function _x($text, $context, $domain = ''): string
{
    return (string) $text;
}

function iarf_canonical_iana_timezone(string $zone): string
{
    return $zone;
}

function iarf_member_message_timezone(int $user_id): array
{
    return ['zone' => 'UTC', 'source' => 'profile'];
}

function home_url($path = ''): string
{
    return 'https://network.example.test' . $path;
}

function get_option($name, $default = false)
{
    return $GLOBALS['rw']['options'][$name] ?? $default;
}

function update_option($name, $value, $autoload = null): bool
{
    $GLOBALS['rw']['options'][$name] = $value;
    return true;
}

function get_userdata($id)
{
    return $GLOBALS['rw']['users'][(int) $id] ?? false;
}

function get_user_by($field, $value)
{
    foreach ($GLOBALS['rw']['users'] as $user) {
        if ('email' === $field && $user->user_email === $value) {
            return $user;
        }
    }
    return false;
}

/** The accounts that hold one of the capabilities asked for, as their IDs. Here only administrators hold any. */
function get_users($args = []): array
{
    return [] === array_diff($args['capability__in'], ['manage_options', 'bp_moderate']) && 'ID' === $args['fields'] ? array_map('strval', $GLOBALS['rw']['admins']) : [];
}

function is_multisite(): bool
{
    return false;
}

/** Files in private messages. An address names the file, the size and the member it was made for. */
final class IARF_Media_Registry
{
    public static function get_object(int $id): ?array
    {
        return $id > 0 ? ['id' => $id] : null;
    }
}

final class IARF_Media_Delivery_Service
{
    public static function url_for(array $object, string $profile, int $user_id): string
    {
        return "asset:{$object['id']}:{$profile}:{$user_id}";
    }
}

function get_user_meta($user_id, $key = '', $single = false)
{
    return '';
}

function get_available_languages(): array
{
    return ['en_GB'];
}

function cache_users($ids): void
{
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['rw']['current'];
}

function is_wp_error($value): bool
{
    return $value instanceof WP_Error;
}

function rest_ensure_response($data)
{
    return $data instanceof WP_Error ? $data : ($data instanceof WP_REST_Response ? $data : new WP_REST_Response($data));
}

function rest_convert_error_to_response($error): WP_REST_Response
{
    $status = (int) (is_array($error->data) ? ($error->data['status'] ?? 500) : 500);
    return new WP_REST_Response(['code' => $error->code, 'message' => $error->message, 'data' => ['status' => $status]], $status);
}

function register_rest_route($namespace, $route, $args = []): bool
{
    $GLOBALS['rw']['routes'][] = ['namespace' => $namespace, 'route' => $route, 'args' => $args];
    return true;
}

function add_action($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['rw']['actions'][$hook][] = ['callback' => $callback, 'priority' => $priority];
    return true;
}

function add_filter($hook, $callback, $priority = 10, $accepted_args = 1): bool
{
    $GLOBALS['rw']['actions'][$hook][] = ['callback' => $callback, 'priority' => $priority];
    return true;
}

function do_action($hook, ...$args): void
{
    $listeners = $GLOBALS['rw']['actions'][$hook] ?? [];
    usort($listeners, static fn(array $a, array $b): int => $a['priority'] <=> $b['priority']);
    foreach ($listeners as $listener) {
        call_user_func_array($listener['callback'], $args);
    }
}

function apply_filters($hook, $value, ...$args)
{
    return $value;
}

function wp_next_scheduled($hook, $args = [])
{
    foreach ($GLOBALS['rw']['scheduled'] as $event) {
        if ($event['hook'] === $hook && $event['args'] === $args) {
            return $event['time'];
        }
    }
    return false;
}

function wp_schedule_single_event($time, $hook, $args = []): bool
{
    $GLOBALS['rw']['scheduled'][] = ['time' => $time, 'hook' => $hook, 'args' => $args, 'recurrence' => 'single'];
    return true;
}

function wp_schedule_event($time, $recurrence, $hook, $args = []): bool
{
    $GLOBALS['rw']['scheduled'][] = ['time' => $time, 'hook' => $hook, 'args' => $args, 'recurrence' => $recurrence];
    return true;
}

function iarf_network_name(): string
{
    return 'Test Network';
}

function iarf_email_effective_brand(): array
{
    return ['organisation_name' => 'Test Network', 'support_email' => 'support@example.test'];
}

/** The transport. A test sets $GLOBALS['rw']['mail_result'] to false to see a failed send. */
function iarf_send_notification_email($args): bool
{
    $GLOBALS['rw']['mails'][] = $args;
    return (bool) $GLOBALS['rw']['mail_result'];
}

function iarf_publish_socket_event($type, $data): void
{
    $GLOBALS['rw']['socket'][] = [$type, $data];
}

function iarf_security_audit_event($event, $context = []): void
{
    $GLOBALS['rw']['audit'][] = ['event' => $event, 'context' => $context];
}

function iarf_rest_require_approved_user()
{
    return iarf_user_is_approved(get_current_user_id())
        ? true
        : new WP_Error('iarf_not_approved', 'Only approved members can do that.', ['status' => 403]);
}

/* The app's own rules, answered from the scenario tables. */

function iarf_user_is_approved($user_id): bool
{
    $id = (int) $user_id;
    return isset($GLOBALS['rw']['users'][$id]) && !in_array($id, $GLOBALS['rw']['unapproved'], true);
}

function iarf_user_is_site_administrator($user_id): bool
{
    return in_array((int) $user_id, $GLOBALS['rw']['admins'], true);
}

/** An activity is visible unless it is spam (its own or, for a reply, the root's), hidden from this viewer, or its root is. */
function iarf_user_can_view_activity($activity, $user_id = null): bool
{
    $viewer = (int) ($user_id ?? get_current_user_id());
    $root = $activity;
    if ('activity_comment' === (string) $activity->type) {
        $root = rw_db()->get_row(rw_db()->prepare('SELECT * FROM wp_bp_activity WHERE id = %d', (int) $activity->item_id));
        if (!is_object($root)) {
            return false;
        }
    }
    if (!empty($root->is_spam)) {
        return false;
    }
    $hidden = $GLOBALS['rw']['cannot_view'][$viewer] ?? [];
    return !in_array((int) $activity->id, $hidden, true) && !in_array((int) $root->id, $hidden, true);
}

function iarf_activity_owner_is_visible(int $owner_id, int $viewer_id): bool
{
    return $owner_id === $viewer_id || !in_array($owner_id, $GLOBALS['rw']['hidden_owners'], true);
}

/** A conversation the member takes part in. Administrators are not in it unless they are a participant. */
function iarf_chat_user_can_access_thread($user_id, $thread_id): bool
{
    return null !== rw_db()->get_var(rw_db()->prepare(
        'SELECT thread_id FROM wp_iarf_chat_participants WHERE thread_id = %d AND user_id = %d',
        (int) $thread_id,
        (int) $user_id
    ));
}

function buddypress(): object
{
    return (object) [
        'activity' => (object) ['table_name' => 'wp_bp_activity'],
        'groups' => (object) ['table_name' => 'wp_bp_groups', 'table_name_members' => 'wp_bp_groups_members'],
    ];
}

function bp_activity_get_meta($activity_id, $key = '', $single = false)
{
    return $GLOBALS['rw']['activity_meta'][(int) $activity_id][$key] ?? '';
}

function bp_core_fetch_avatar($args = []): string
{
    return 'https://avatars.example.test/' . (int) ($args['item_id'] ?? 0) . '.jpg';
}

function groups_get_group($args = []): ?object
{
    $row = rw_db()->get_row(rw_db()->prepare('SELECT id, name, slug FROM wp_bp_groups WHERE id = %d', (int) ($args['group_id'] ?? 0)));
    return is_object($row) ? $row : null;
}

/**
 * The deletion the app runs for a post: the post, its replies and their replies, in one call, with the hook BuddyPress fires for
 * every deletion. Returns the IDs removed, or false when nothing was there.
 */
function bp_activity_delete($args = '')
{
    if (!empty($GLOBALS['rw']['refuse_delete'])) {
        return false;
    }
    $id = (int) ($args['id'] ?? 0);
    $ids = rw_activity_tree($id);
    return rw_remove_activities($ids);
}

/** The deletion of one reply and the replies under it, as bp_activity_delete_comment() runs it. */
function bp_activity_delete_comment($activity_id, $comment_id): bool
{
    if (!empty($GLOBALS['rw']['refuse_delete'])) {
        return false;
    }
    $ids = rw_activity_tree((int) $comment_id);
    return false !== rw_remove_activities($ids);
}

/**
 * @return list<int> The ID and every reply under it. A reply hangs from the comment it answers (secondary_item_id), and a
 *                   top-level reply from the post, so one walk down that column finds the whole tree.
 */
function rw_activity_tree(int $id): array
{
    $found = [];
    $pending = [$id];
    while ([] !== $pending) {
        $current = array_shift($pending);
        if (in_array($current, $found, true) || !is_object(rw_db()->get_row(rw_db()->prepare('SELECT id FROM wp_bp_activity WHERE id = %d', $current)))) {
            continue;
        }
        $found[] = $current;
        foreach (rw_db()->get_col(rw_db()->prepare(
            "SELECT id FROM wp_bp_activity WHERE type = 'activity_comment' AND secondary_item_id = %d",
            $current
        )) as $child) {
            $pending[] = (int) $child;
        }
    }
    return $found;
}

/** @param list<int> $ids @return list<int>|false */
function rw_remove_activities(array $ids)
{
    if ([] === $ids) {
        return false;
    }
    foreach ($ids as $id) {
        rw_db()->delete('wp_bp_activity', ['id' => $id]);
    }
    do_action('bp_activity_deleted_activities', $ids);
    return $ids;
}

/* ---------------------------------------------------------------- Loading the test world */

rw_reset();
