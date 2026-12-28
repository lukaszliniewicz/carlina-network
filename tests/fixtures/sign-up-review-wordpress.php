<?php
/**
 * Stand-ins for the WordPress and BuddyPress functions the sign-up review service, its routes and the reviewers' mail read.
 * Accounts, capabilities, meta, options and xprofile values live in $GLOBALS['sur'], which a scenario sets up with sur_user()
 * and sur_reset(). User meta and the approval status behave as WordPress does for what the code relies on: an update with a
 * previous value is refused when the stored value differs, and an unchanged value is refused too. The real security-core.php
 * approval chain, the profile visibility levels and the address confirmation run on top of these stand-ins.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
}

$GLOBALS['sur'] = [
    'users' => [], 'meta' => [], 'caps' => [], 'current' => 0, 'options' => [], 'posts' => [],
    'race' => [], 'routes' => [], 'mails' => [], 'deleted' => [], 'xprofile_fields' => [], 'xprofile_values' => [],
    'visibility_rows' => [],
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

/** What get_userdata() returns: the fields the code reads, and add_cap()/remove_cap() as WordPress has them. */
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
        $row = $GLOBALS['sur']['users'][$id] ?? null;
        if ($row === null) {
            return;
        }
        foreach ($row as $key => $value) {
            $this->$key = $value;
        }
    }

    public function add_cap(string $capability, bool $grant = true): void
    {
        $GLOBALS['sur']['caps'][$this->ID][$capability] = true;
    }

    public function remove_cap(string $capability): void
    {
        unset($GLOBALS['sur']['caps'][$this->ID][$capability]);
    }
}

final class SUR_Database
{
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $last_error = '';

    public function prepare(string $query, ...$args): string
    {
        return $query;
    }

    /** The visibility field rows a scenario sets, read by IARF_Profile_Visibility::fields(). */
    public function get_results(string $query): array
    {
        return $GLOBALS['sur']['visibility_rows'];
    }

    public function get_col(string $query): array
    {
        return [];
    }

    public function get_row(string $query): ?object
    {
        return null;
    }
}

$GLOBALS['wpdb'] = new SUR_Database();

/** The BuddyPress profile tables, which the visibility code names. */
function buddypress(): object
{
    return (object) ['profile' => (object) ['table_name_fields' => 'wp_bp_xprofile_fields', 'table_name_meta' => 'wp_bp_xprofile_meta']];
}

function sur_add_user(int $id, array $caps = [], array $meta = [], string $registered = '2026-07-01 00:00:00', ?string $email = null, ?string $name = null): void
{
    $GLOBALS['sur']['users'][$id] = [
        'ID' => $id,
        'user_login' => 'user' . $id,
        'user_nicename' => 'user-' . $id,
        'user_email' => $email ?? "member{$id}@example.test",
        'display_name' => $name ?? "Member {$id}",
        'user_registered' => $registered,
    ];
    $GLOBALS['sur']['caps'][$id] = array_fill_keys($caps, true);
    $GLOBALS['sur']['meta'][$id] = $meta;
}

/** A waiting account: stored status pending, the sign-up complete, an ordinary subscriber. */
function sur_add_pending(int $id, string $registered = '2026-12-20 09:00:00', ?string $email = null, ?string $name = null, array $meta = []): void
{
    sur_add_user($id, [], array_merge(['iarf_approval_status' => 'pending', 'iarf_registration_incomplete' => '0'], $meta), $registered, $email, $name);
}

function sur_reset(): void
{
    $GLOBALS['sur'] = [
        'users' => [], 'meta' => [], 'caps' => [], 'current' => 0, 'options' => [], 'posts' => [],
        'race' => [], 'routes' => [], 'mails' => [], 'deleted' => [], 'xprofile_fields' => [], 'xprofile_values' => [],
        'visibility_rows' => $GLOBALS['sur']['visibility_rows'],
    ];
}

function get_userdata($user_id)
{
    $id = (int) $user_id;
    return isset($GLOBALS['sur']['users'][$id]) ? new WP_User($id) : false;
}

/** Keys are read as WordPress reads them: one value, or every key when none is named. */
function get_user_meta($user_id, $key = '', $single = false)
{
    $meta = $GLOBALS['sur']['meta'][(int) $user_id] ?? [];
    if ($key === '') {
        return array_map(static fn($value) => [$value], $meta);
    }
    if (!array_key_exists($key, $meta)) {
        return $single ? '' : [];
    }
    return $single ? $meta[$key] : [$meta[$key]];
}

function update_user_meta($user_id, $key, $value, $prev_value = '')
{
    $user_id = (int) $user_id;
    if (isset($GLOBALS['sur']['race'][$user_id])) {
        // A second reviewer decides in the same moment: this change finds the value already moved on.
        $race = $GLOBALS['sur']['race'][$user_id];
        unset($GLOBALS['sur']['race'][$user_id]);
        $race();
    }
    $current = $GLOBALS['sur']['meta'][$user_id][$key] ?? null;
    if ($prev_value !== '' && $current !== $prev_value) {
        return false;
    }
    if ($current === $value) {
        return false;
    }
    $GLOBALS['sur']['meta'][$user_id][$key] = $value;
    return true;
}

function delete_user_meta($user_id, $key)
{
    unset($GLOBALS['sur']['meta'][(int) $user_id][$key]);
    return true;
}

function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['sur']['options']) ? $GLOBALS['sur']['options'][$name] : $default;
}

function update_option($name, $value, $autoload = null): bool
{
    $GLOBALS['sur']['options'][$name] = $value;
    return true;
}

function user_can($user_id, $capability): bool
{
    return !empty($GLOBALS['sur']['caps'][(int) $user_id][$capability]);
}

function current_user_can($capability): bool
{
    return user_can(get_current_user_id(), $capability);
}

function get_current_user_id(): int
{
    return (int) $GLOBALS['sur']['current'];
}

function is_super_admin($user_id): bool
{
    return false;
}

function count_user_posts($user_id, $post_type = 'post', $public_only = false): int
{
    return (int) ($GLOBALS['sur']['posts'][(int) $user_id][$post_type] ?? 0);
}

/**
 * The accounts a query names. The capability filter and the meta filter are the two the code uses; ordering is by
 * registration (the longest wait first) or by ID.
 */
function get_users($args = [])
{
    $ids = [];
    foreach ($GLOBALS['sur']['users'] as $id => $row) {
        if (isset($args['capability']) && !user_can($id, $args['capability'])) {
            continue;
        }
        if (isset($args['meta_key']) && (($GLOBALS['sur']['meta'][$id][$args['meta_key']] ?? null) !== ($args['meta_value'] ?? null))) {
            continue;
        }
        $ids[$id] = $row['user_registered'];
    }
    $order = ($args['orderby'] ?? 'ID') === 'registered' ? 'user_registered' : 'ID';
    $ascending = strtoupper((string) ($args['order'] ?? 'ASC')) !== 'DESC';
    uksort($ids, static function ($a, $b) use ($ids, $order, $ascending) {
        $left = $order === 'user_registered' ? $ids[$a] : $a;
        $right = $order === 'user_registered' ? $ids[$b] : $b;
        $result = $left <=> $right ?: $a <=> $b;
        return $ascending ? $result : -$result;
    });
    return array_map('strval', array_keys($ids));
}

function sur_xprofile_group(int $group_id, string $name, array $fields): void
{
    $GLOBALS['sur']['xprofile_fields'][$group_id] = ['name' => $name, 'fields' => $fields];
}

/**
 * The groups with their fields, as bp_xprofile_get_groups() gives them. Asked about a person, BuddyPress leaves out the fields
 * the reader may not see, and values come only with fetch_field_data.
 */
function bp_xprofile_get_groups($args = [])
{
    $user_id = (int) ($args['user_id'] ?? 0);
    $hidden = $user_id > 0 ? bp_xprofile_get_hidden_fields_for_user($user_id, get_current_user_id()) : [];
    $groups = [];
    foreach ($GLOBALS['sur']['xprofile_fields'] as $group_id => $group) {
        $fields = [];
        foreach ($group['fields'] as $field) {
            if (in_array($field['id'], $hidden, true)) continue;
            if (isset($field['member_type']) && !in_array($field['member_type'], (array) ($args['member_type'] ?? []), true)) continue;
            $row = (object) [
                'id' => $field['id'],
                'name' => $field['name'],
                'description' => $field['description'] ?? '',
                'type' => $field['type'] ?? 'textbox',
                'type_obj' => (object) [],
                'is_required' => false,
            ];
            if ($user_id > 0 && !empty($args['fetch_field_data'])) {
                $row->data = (object) ['value' => $GLOBALS['sur']['xprofile_values'][$user_id][$field['id']] ?? ''];
            }
            $fields[] = $row;
        }
        $groups[] = (object) ['id' => $group_id, 'name' => $group['name'], 'fields' => $fields];
    }
    return $groups;
}

/** The shared rule's answer, with what another plugin adds to it through the filter. */
function bp_xprofile_get_hidden_fields_for_user($displayed_user_id = 0, $current_user_id = 0): array
{
    $rule = IARF_Profile_Visibility::hidden_fields([(int) $displayed_user_id], (int) $current_user_id)[(int) $displayed_user_id] ?? [];
    return array_merge($rule, $GLOBALS['sur']['hidden_by_plugin'] ?? []);
}

final class BP_XProfile_ProfileData
{
    /** One row for each field asked about, with an empty value where nothing is stored. */
    public static function get_data_for_user($user_id, $field_ids, $field_type_objects = []): array
    {
        return array_map(static fn(int $id): object => (object) [
            'field_id' => (string) $id,
            'user_id' => (string) $user_id,
            'value' => $GLOBALS['sur']['xprofile_values'][(int) $user_id][$id] ?? '',
        ], $field_ids);
    }
}

function bp_get_member_type($user_id, $single = true)
{
    $types = $GLOBALS['sur']['member_types'][(int) $user_id] ?? [];
    return $types === [] ? false : ($single ? $types[0] : $types);
}

function bp_xprofile_fullname_field_id(): int
{
    return 1;
}

function is_multisite(): bool
{
    return false;
}

function bp_get_profile_field_data($args = [])
{
    return $GLOBALS['sur']['xprofile_values'][(int) ($args['user_id'] ?? 0)][(int) ($args['field'] ?? 0)] ?? '';
}

function bp_is_active($component): bool
{
    return 'friends' === $component;
}

function friends_get_friend_user_ids($user_id): array
{
    return [];
}

function update_meta_cache($type, $ids): void
{
}

function bp_core_fetch_avatar($args = []): string
{
    return 'https://example.test/avatar/' . (int) ($args['item_id'] ?? 0);
}

/** The catalogue's projection, which has tests of its own: here it marks what went through it, or fails as a scenario asks. */
final class IARF_Profile_Manager_Module
{
    public function projections(): object
    {
        return new class {
            public function project_visible_groups(array $groups, int $owner_id, string $context): array|WP_Error
            {
                if (!empty($GLOBALS['sur']['projection_fails'])) return new WP_Error('profile_projection_unavailable', 'Unavailable.', ['status' => 503]);
                foreach ($groups as &$group) foreach ($group['fields'] as &$field) $field['projected_for'] = $context;
                return ['groups' => $groups];
            }
        };
    }
}

final class IARF_Profile_Label_Localiser
{
    public static function for_request(): self
    {
        return new self();
    }

    public function text(string $value): string
    {
        return $GLOBALS['sur']['labels'][$value] ?? $value;
    }
}

/** Stored values are returned as they are: the adapter's conversions are not what these tests check. */
final class IARF_BuddyPress_Field_Adapter
{
    public static function canonical_stored_value(string $type, mixed $value): mixed
    {
        return $value;
    }
}

function maybe_unserialize($value)
{
    return $value;
}

function home_url($path = ''): string
{
    return 'https://example.test' . (string) $path;
}

function esc_html($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function sanitize_key($key): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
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
    return (string) $text;
}

function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

function add_filter(...$args): bool
{
    return true;
}

function add_action(...$args): bool
{
    return true;
}

function do_action(...$args): void
{
}

function register_rest_route($namespace, $route, $args = [], $override = false): bool
{
    $GLOBALS['sur']['routes'][$namespace . $route] = $args;
    return true;
}

/** Records a mail as sent, so a test can read who was written to. */
function sur_record_mail(string $to, string $subject): void
{
    $GLOBALS['sur']['mails'][] = ['to' => $to, 'subject' => $subject];
}

function iarf_send_approval_welcome_email($user_id): bool
{
    sur_record_mail('welcome:' . (int) $user_id, 'Welcome');
    return true;
}

function wp_delete_user($user_id): bool
{
    $id = (int) $user_id;
    $GLOBALS['sur']['deleted'][] = $id;
    unset($GLOBALS['sur']['users'][$id], $GLOBALS['sur']['meta'][$id], $GLOBALS['sur']['caps'][$id]);
    return true;
}

final class WP_REST_Response
{
    public array $headers = [];
    public mixed $data;
    public int $status;

    public function __construct($data = null, int $status = 200)
    {
        $this->data = $data;
        $this->status = $status;
    }

    public function header(string $key, $value): void
    {
        $this->headers[$key] = $value;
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

function rest_ensure_response($value)
{
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response($value);
}

function rest_convert_error_to_response($error)
{
    return new WP_REST_Response(
        ['code' => $error->get_error_code(), 'message' => $error->get_error_message(), 'data' => $error->get_error_data()],
        (int) ($error->get_error_data()['status'] ?? 500)
    );
}

/** The request the routes read: numbered parameters, the route they were matched on, and nothing else. */
final class WP_REST_Request implements ArrayAccess
{
    private array $params;
    private string $route;

    public function __construct(string $route = '', array $params = [])
    {
        $this->route = $route;
        $this->params = $params;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function get_param(string $key)
    {
        return $this->params[$key] ?? null;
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

/** Errors that reach the security log are captured here, so a test can read what was written. */
$GLOBALS['sur_log'] = tempnam(sys_get_temp_dir(), 'sur-log-');
ini_set('error_log', $GLOBALS['sur_log']);

require_once dirname(__DIR__, 2) . '/wp-content/plugins/iarf-network/inc/security-core.php';
