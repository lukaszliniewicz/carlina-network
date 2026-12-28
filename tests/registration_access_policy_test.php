<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['policy_options'] = [];
$GLOBALS['policy_writes'] = [];
$GLOBALS['policy_filters'] = [];
$GLOBALS['policy_actor'] = 0;
$GLOBALS['policy_caps'] = [];
$GLOBALS['policy_meta'] = [];
$GLOBALS['policy_mail'] = 0;
$GLOBALS['policy_drop_write'] = false;
final class WP_Error {
    public array $errors = [];
    public function __construct(public string $code = '', public string $message = '', public array $data = []) {
        if ($code !== '') $this->errors[$code] = $message;
    }
    public function add($code, $message): void { $this->errors[$code] = $message; }
    public function get_error_code(): string { return $this->code; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function __($text, $domain = 'iarf-network'): string { return (string) $text; }
function get_option($key, $default = false) { return array_key_exists($key, $GLOBALS['policy_options']) ? $GLOBALS['policy_options'][$key] : $default; }
function add_option($key, $value, $deprecated = '', $autoload = null): bool {
    $GLOBALS['policy_writes'][] = [$key, $autoload];
    if (array_key_exists($key, $GLOBALS['policy_options'])) return false;
    $GLOBALS['policy_options'][$key] = $value;
    return true;
}
function add_filter($hook, $callback, $priority = 10, $args = 1): void { $GLOBALS['policy_filters'][$hook] = $callback; }
function add_action($hook, $callback, $priority = 10, $args = 1): void { $GLOBALS['policy_filters'][$hook] = $callback; }
function get_current_user_id(): int { return $GLOBALS['policy_actor']; }
function home_url($path = ''): string { return 'https://example.test' . $path; }
function current_user_can($cap): bool { return $GLOBALS['policy_caps'][$cap] ?? false; }
function get_userdata($id) { return in_array($id, [2,3], true) ? (object) ['ID' => $id] : false; }
function get_user_meta($id, $key, $single = false) { return $GLOBALS['policy_meta'][$id][$key] ?? ''; }
function update_user_meta($id, $key, $value, $previous_value = null): bool {
    $GLOBALS['policy_writes'][] = [$id, $key];
    if ($GLOBALS['policy_drop_write']) return false;
    if (func_num_args() >= 4 && get_user_meta($id, $key, true) !== $previous_value) return false;
    $GLOBALS['policy_meta'][$id][$key] = $value;
    return true;
}
function iarf_send_approval_welcome_email($id): bool { $GLOBALS['policy_mail']++; return true; }
function delete_user_meta($id, $key): bool { unset($GLOBALS['policy_meta'][$id][$key]); return true; }
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-sources.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/choices/class-profile-choice-policy.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-profile-configuration-store.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-registration-access-policy.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/identity/class-email-challenge.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-address-confirmation.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-member-service.php';
$assertions = 0;
function policy_assert(bool $condition, string $name): void {
    global $assertions;
    $assertions++;
    if (!$condition) throw new RuntimeException($name);
}
function policy_configuration(?string $active = null, bool $enabled = true): array {
    return ['schema_version' => 1, 'bindings' => [], 'policies' => [],
        'registration' => ['draft' => null, 'active_revision' => $active, 'enabled' => $enabled, 'history' => $active === null ? [] : [$active]]];
}
policy_assert(!IARF_Registration_Access_Policy::managed_authoritative(), 'missing configuration preserves Native signup');
$GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = json_encode(policy_configuration());
policy_assert(!IARF_Registration_Access_Policy::managed_authoritative(), 'valid unpublished configuration preserves Native signup');
foreach (['', false, [], '{', '{}', '{"registration":{}}', '{"registration":{"active_revision":null}}', str_repeat('x', 262145)] as $invalid) {
    $GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = $invalid;
    policy_assert(IARF_Registration_Access_Policy::managed_authoritative(), 'malformed configuration fails closed');
}
$GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = json_encode(policy_configuration(str_repeat('a',64), false));
policy_assert(IARF_Registration_Access_Policy::managed_authoritative(), 'published closed form remains authoritative');
policy_assert($GLOBALS['policy_writes'] === [] && $GLOBALS['policy_mail'] === 0, 'authority reads have no effects');
IARF_Registration_Access_Policy::register_hooks();
policy_assert($GLOBALS['policy_filters']['pre_option_users_can_register'](true) === 0, 'alternative Native public signup is closed');
$native_error = new WP_Error();
$GLOBALS['policy_filters']['registration_errors']($native_error);
policy_assert(isset($native_error->errors['registration_managed']), 'WordPress public registration is denied');
$bp_error = new WP_Error();
$bp_result = $GLOBALS['policy_filters']['bp_core_validate_user_signup'](['errors' => $bp_error]);
policy_assert(isset($bp_result['errors']->errors['registration_managed']), 'BuddyPress public registration is denied');
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('') === '', 'a closed form gives the theme no signup link');
$closed_form = $GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION];
$GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = json_encode(policy_configuration(str_repeat('a',64), true));
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('') === 'https://example.test/register/', 'an open published form gives the theme the managed signup page');
// The theme's button on a translated page asks Network for the signup page in that page's language.
if (!function_exists('trailingslashit')) { function trailingslashit($value): string { return rtrim((string) $value, '/\\') . '/'; } }
if (!function_exists('iarf_network_register_url')) { function iarf_network_register_url(): string { return $GLOBALS['policy_register_url']; } }
$GLOBALS['policy_register_url'] = 'https://example.test/pl/register/';
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('') === 'https://example.test/pl/register/', 'a translated page gets the signup page in its language');
$GLOBALS['policy_register_url'] = 'https://example.test/register';
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('') === 'https://example.test/register/', 'a bare page keeps the signup page with its trailing slash');
$GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = json_encode(policy_configuration(null, true));
$GLOBALS['policy_options']['users_can_register'] = '1';
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('https://example.test/wp-login.php?action=register') === 'https://example.test/wp-login.php?action=register', 'an unpublished form leaves the theme on core registration while WordPress allows sign-up');
$GLOBALS['policy_options']['users_can_register'] = '0';
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('https://example.test/wp-login.php?action=register') === '', 'an unpublished form with WordPress sign-up off gives the theme no signup link');
unset($GLOBALS['policy_options']['users_can_register']);
$GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = '{';
policy_assert($GLOBALS['policy_filters']['iarf_theme_registration_url']('') === '', 'a malformed configuration offers no signup link');
$GLOBALS['policy_options'][IARF_Profile_Configuration_Store::OPTION] = $closed_form;
foreach (['bp_rest_signup_create_item_permissions_check','bp_rest_signup_activate_item_permissions_check'] as $hook) {
    $result = $GLOBALS['policy_filters'][$hook](true);
    policy_assert(is_wp_error($result) && $result->data['status'] === 403, 'Native REST signup and activation are denied');
}
$meta_filter = $GLOBALS['policy_filters']['insert_user_meta'];
policy_assert($meta_filter([], (object)[], false, []) === [], 'approval does not initialize on an ordinary read');
policy_assert(IARF_Registration_Access_Policy::install() === true, 'explicit cutoff setup succeeds');
policy_assert(count($GLOBALS['policy_writes']) === 1 && $GLOBALS['policy_writes'][0][1] === false, 'explicit cutoff is non-autoloaded');
policy_assert(IARF_Registration_Access_Policy::install() === true && count($GLOBALS['policy_writes']) === 1, 'cutoff setup is idempotent');
policy_assert($meta_filter([], (object)[], false, [])['iarf_approval_status'] === 'pending', 'new public account is pending before callbacks');
policy_assert($meta_filter(['iarf_approval_status' => 'pending'], (object)[], false, [])['iarf_approval_status'] === 'pending', 'managed pending marker is preserved');
policy_assert($meta_filter([], (object)[], true, []) === [], 'existing account update does not change approval');
$GLOBALS['policy_actor'] = 1;
$GLOBALS['policy_caps']['create_users'] = true;
policy_assert($meta_filter([], (object)[], false, [])['iarf_approval_status'] === 'approved', 'trusted administrator-created account preserves its workflow');

$service = new IARF_Member_Service();
$GLOBALS['policy_writes'] = [];
$result = $service->admin_approve_user(['id' => 2]);
policy_assert(is_wp_error($result) && $result->data['status'] === 403 && $GLOBALS['policy_writes'] === [], 'unauthorized approval has no effects');
$GLOBALS['policy_caps']['manage_options'] = true;
$result = $service->admin_approve_user(['id' => 0]);
policy_assert(is_wp_error($result) && $result->data['status'] === 404, 'approval requires an existing positive account');
$GLOBALS['policy_meta'][2] = ['iarf_registration_incomplete' => '1', 'iarf_approval_status' => 'pending'];
$result = $service->admin_approve_user(['id' => 2]);
policy_assert(is_wp_error($result) && $result->data['status'] === 409 && $GLOBALS['policy_writes'] === [] && $GLOBALS['policy_mail'] === 0, 'interrupted signup cannot be approved or emailed');
$GLOBALS['policy_meta'][2]['iarf_registration_incomplete'] = '0';
$GLOBALS['policy_drop_write'] = true;
$result = $service->admin_approve_user(['id' => 2]);
policy_assert(is_wp_error($result) && $result->data['status'] === 409 && $GLOBALS['policy_mail'] === 0, 'approval compare-and-swap loss sends no welcome');
$GLOBALS['policy_drop_write'] = false;
$result = $service->admin_approve_user(['id' => 2]);
policy_assert($result === ['success' => true, 'email_sent' => true, 'email_status' => ''] && $GLOBALS['policy_mail'] === 1, 'complete account can be approved after verified persistence');
$writes = count($GLOBALS['policy_writes']);
$result = $service->admin_approve_user(['id' => 2]);
policy_assert($result === ['success' => true, 'email_sent' => true, 'email_status' => ''] && count($GLOBALS['policy_writes']) === $writes && $GLOBALS['policy_mail'] === 2, 'approval replay invokes the idempotent welcome producer without rewriting status');
// A new installation confirms addresses from its first install. An existing installation keeps today's sign-up until an
// administrator turns the setting on, whether or not it has run the install step before.
$GLOBALS['policy_options'] = [];
policy_assert(!IARF_Registration_Access_Policy::confirms_email(), 'a site with no stored setting does not confirm addresses');
policy_assert(IARF_Registration_Access_Policy::install() === true && IARF_Registration_Access_Policy::confirms_email(), 'a new installation confirms addresses from its first install');
$GLOBALS['policy_options'] = [ IARF_Profile_Configuration_Store::OPTION => json_encode(policy_configuration()) ];
policy_assert(IARF_Registration_Access_Policy::install() === true && !IARF_Registration_Access_Policy::confirms_email(), 'an existing installation without the setting keeps today\'s sign-up');
policy_assert(!array_key_exists(IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION, $GLOBALS['policy_options']), 'an existing installation is not marked as new');
$GLOBALS['policy_options'] = [ IARF_Registration_Access_Policy::CUTOFF_OPTION => '2026-12-01 00:00:00' ];
policy_assert(IARF_Registration_Access_Policy::install() === true && !IARF_Registration_Access_Policy::confirms_email(), 'a site that ran the install step before keeps the setting off');
$GLOBALS['policy_options'] = [ IARF_Registration_Access_Policy::CONFIRM_EMAIL_OPTION => '0' ];
policy_assert(!IARF_Registration_Access_Policy::confirms_email(), 'an administrator turning the setting off is honoured');

// An administrator's approval also proves a waiting address, and the link stops working.
$GLOBALS['policy_meta'][3] = [
    'iarf_approval_status' => 'pending',
    'iarf_registration_incomplete' => '0',
    IARF_Address_Confirmation::STATE_META => 'unconfirmed',
    IARF_Address_Confirmation::LINK_META => IARF_Email_Challenge::record(str_repeat('A', 43), time() + 600),
];
$approved_by_hand = $service->admin_approve_user(['id' => 3]);
policy_assert($approved_by_hand === ['success' => true, 'email_sent' => true, 'email_status' => ''], 'approving a waiting member by hand succeeds');
policy_assert(get_user_meta(3, IARF_Address_Confirmation::STATE_META) === 'confirmed' && get_user_meta(3, IARF_Address_Confirmation::LINK_META) === '', 'approval by hand confirms the address and removes its link');
policy_assert(get_user_meta(3, 'iarf_approval_status') === 'approved', 'the member is approved after the approval by hand');
echo "Registration access and approval tests passed ($assertions assertions).\n";
