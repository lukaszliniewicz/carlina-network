<?php
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');

$GLOBALS['ac'] = ['meta' => [], 'users' => [], 'mail' => [], 'limits' => [], 'mail_ok' => true, 'notices' => []];

final class WP_Error {
    public function __construct(public string $code = '', public string $message = '') {}
    public function get_error_code(): string { return $this->code; }
}
final class WP_User {
    public function __construct(public int $ID, public string $user_email, public string $display_name) {}
}
final class IARF_Mail_Locale {
    public static function in_locale(int $user_id, callable $callback) { return $callback(); }
}
final class IARF_Registration_Service {
    public const ADDRESS_BURST = 10;
    public const ADDRESS_WINDOW_SECONDS = 600;
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function __($text, $domain = 'iarf-network'): string { return (string) $text; }
function esc_html($text): string { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text): string { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url): string { return (string) $url; }
function esc_html__($text, $domain = 'iarf-network'): string { return (string) $text; }
function esc_attr__($text, $domain = 'iarf-network'): string { return (string) $text; }
function sanitize_text_field($value): string { return trim((string) $value); }
function sanitize_key($value): string { return strtolower(preg_replace('/[^a-z0-9_\-]/i', '', (string) $value)); }
function wp_unslash($value) { return $value; }
function home_url($path = ''): string { return 'https://example.test' . $path; }
function admin_url($path = ''): string { return 'https://example.test/wp-admin/' . $path; }
function wp_login_url(): string { return 'https://example.test/wp-login.php'; }
function wp_create_nonce($action): string { return 'nonce-' . $action; }
function add_query_arg(...$args): string {
    if (is_array($args[0])) { $params = $args[0]; $url = (string) $args[1]; }
    else { $params = [$args[0] => $args[1]]; $url = (string) $args[2]; }
    return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
}
function iarf_email_effective_brand(): array { return ['legal_name' => 'IARF Legal', 'organisation_name' => 'IARF']; }
function iarf_client_address(): string { return '203.0.113.9'; }
function iarf_rate_limit_address(string $address): string { return 'ip:' . $address; }
function get_user_meta($id, $key, $single = false) { return $GLOBALS['ac']['meta'][$id][$key] ?? ''; }
function update_user_meta($id, $key, $value, $previous = null) {
    if (func_num_args() >= 4 && get_user_meta($id, $key, true) !== $previous) return false;
    $GLOBALS['ac']['meta'][$id][$key] = $value;
    return true;
}
function delete_user_meta($id, $key): bool { unset($GLOBALS['ac']['meta'][$id][$key]); return true; }
function get_userdata($id) { return $GLOBALS['ac']['users'][$id] ?? false; }
function iarf_rate_limit_identity($bucket, $identity, $limit, $window) {
    $key = $bucket . '|' . $identity;
    $GLOBALS['ac']['limits'][$key] = ($GLOBALS['ac']['limits'][$key] ?? 0) + 1;
    return $GLOBALS['ac']['limits'][$key] > $limit ? new WP_Error('rate_limited') : false;
}
function iarf_send_notification_email(array $args): bool {
    $GLOBALS['ac']['mail'][] = ['subject' => $args['subject'], 'to' => $args['to'], 'link' => $args['link'], 'stream' => $args['stream'] ?? ''];
    return $GLOBALS['ac']['mail_ok'];
}
function iarf_send_pending_email($id): bool { $GLOBALS['ac']['notices'][] = ['pending', $id]; return true; }
function iarf_send_registration_admin_email($id): bool { $GLOBALS['ac']['notices'][] = ['admin', $id]; return true; }
function iarf_send_approval_welcome_email($id): bool { $GLOBALS['ac']['notices'][] = ['welcome', $id]; return true; }

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/identity/class-email-challenge.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/profiles/class-address-confirmation.php';

$assertions = 0;
function ac_assert(bool $condition, string $name): void {
    global $assertions;
    $assertions++;
    if (!$condition) throw new RuntimeException($name);
}
function ac_reset(): void {
    $GLOBALS['ac'] = ['meta' => [], 'users' => [], 'mail' => [], 'limits' => [], 'mail_ok' => true, 'notices' => []];
    $GLOBALS['ac']['users'][7] = new WP_User(7, 'ada@example.test', 'Ada');
    $GLOBALS['ac']['users'][8] = new WP_User(8, 'grace@example.test', 'Grace');
}
/** A new sign-up as the registration writes it: waiting for its address, with the given approval mode and mail policy. */
function ac_signup(int $id, string $approval, string $notifications): void {
    $GLOBALS['ac']['meta'][$id] = array_merge(
        ['iarf_registration_approval_mode' => $approval, 'iarf_approval_status' => 'pending'],
        IARF_Address_Confirmation::pending_meta($notifications)
    );
}

// The approval an account has at activation: pending under a manual review or while the address check holds it.
ac_assert(IARF_Address_Confirmation::expected_status('manual', false) === 'pending' && IARF_Address_Confirmation::expected_status('automatic', true) === 'pending', 'a waiting address keeps the account pending');
ac_assert(IARF_Address_Confirmation::expected_status('automatic', false) === 'approved' && IARF_Address_Confirmation::expected_status('manual', false) === 'pending', 'without the check the status rule is unchanged');
ac_assert(IARF_Address_Confirmation::pending_meta('review') === ['iarf_approval_status' => 'pending', 'iarf_address_state' => 'unconfirmed', 'iarf_registration_notifications' => 'review'], 'a new waiting account gets its state, mail policy and pending status');

// Issuing: one link at a time, hashed, expiring in 48 hours, and an old link stops working when a new one is issued.
ac_reset();
ac_signup(7, 'manual', 'review');
$first = IARF_Address_Confirmation::issue_link(7);
ac_assert(is_string($first) && 1 === preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $first), 'a link carries a 43-character token');
$record = get_user_meta(7, IARF_Address_Confirmation::LINK_META, true);
ac_assert($record['hash'] === hash('sha256', $first) && !str_contains(json_encode($record), $first), 'only the hash of the token is stored');
ac_assert(abs($record['expires_at'] - (time() + 172800)) <= 2, 'a link lasts 48 hours');
$second = IARF_Address_Confirmation::issue_link(7);
ac_assert(IARF_Address_Confirmation::confirm(7, $first)['outcome'] === 'invalid', 'a new link makes the old one useless');
ac_assert(IARF_Address_Confirmation::state(7) === 'unconfirmed', 'refused old links leave the account waiting');

// Accounts without the check have no link to issue and nothing to confirm.
ac_reset();
ac_assert(IARF_Address_Confirmation::issue_link(8) instanceof WP_Error, 'an account without the check gets no link');
ac_assert(IARF_Address_Confirmation::confirm(8, str_repeat('A', 43))['outcome'] === 'invalid', 'an account without the check confirms nothing');

// A link opens only for the account it was issued for, only before it expires, and only once.
ac_reset();
ac_signup(7, 'manual', 'review');
$token = IARF_Address_Confirmation::issue_link(7);
ac_assert(IARF_Address_Confirmation::confirm(8, $token)['outcome'] === 'invalid', 'a link for one account does not open another');
ac_assert(IARF_Address_Confirmation::state(7) === 'unconfirmed', 'a refused link changes nothing');
$expired = get_user_meta(7, IARF_Address_Confirmation::LINK_META, true);
$expired['expires_at'] = time() - 1;
update_user_meta(7, IARF_Address_Confirmation::LINK_META, $expired);
ac_assert(IARF_Address_Confirmation::confirm(7, $token)['outcome'] === 'invalid', 'an expired link is refused');
$expired['expires_at'] = time() + 600;
update_user_meta(7, IARF_Address_Confirmation::LINK_META, $expired);
ac_assert(IARF_Address_Confirmation::confirm(7, substr($token, 0, 42) . 'x')['outcome'] === 'invalid', 'a changed token is refused');
$outcome = IARF_Address_Confirmation::confirm(7, $token);
ac_assert($outcome === ['outcome' => 'confirmed', 'approval' => 'manual'], 'a valid link confirms the address');
ac_assert(IARF_Address_Confirmation::state(7) === 'confirmed' && get_user_meta(7, IARF_Address_Confirmation::LINK_META, true) === '', 'confirming clears the link');
ac_assert(get_user_meta(7, 'iarf_approval_status', true) === 'pending', 'manual approval still waits for an administrator');
ac_assert($GLOBALS['ac']['notices'] === [['pending', 7], ['admin', 7]], 'manual review sends the review mails once the address is proven');
ac_assert(IARF_Address_Confirmation::confirm(7, $token)['outcome'] === 'already', 'a second opening changes nothing');
ac_assert(count($GLOBALS['ac']['notices']) === 2, 'a second opening sends no mail');

// Automatic approval happens when the address is proven, with the welcome unless the mail is switched off.
ac_reset();
ac_signup(7, 'automatic', 'native');
$token = IARF_Address_Confirmation::issue_link(7);
ac_assert(IARF_Address_Confirmation::confirm(7, $token) === ['outcome' => 'confirmed', 'approval' => 'automatic'], 'automatic approval reports its mode');
ac_assert(get_user_meta(7, 'iarf_approval_status', true) === 'approved', 'automatic approval approves the account');
ac_assert($GLOBALS['ac']['notices'] === [['welcome', 7]], 'automatic approval sends the welcome once');
ac_reset();
ac_signup(7, 'automatic', 'none');
$token = IARF_Address_Confirmation::issue_link(7);
IARF_Address_Confirmation::confirm(7, $token);
ac_assert(get_user_meta(7, 'iarf_approval_status', true) === 'approved' && $GLOBALS['ac']['notices'] === [], 'with no mail policy the approval is silent');

// Approval by an administrator counts as proof of the address; the link is then of no use.
ac_reset();
ac_signup(7, 'manual', 'review');
$token = IARF_Address_Confirmation::issue_link(7);
IARF_Address_Confirmation::confirm_by_administrator(7);
ac_assert(IARF_Address_Confirmation::state(7) === 'confirmed' && get_user_meta(7, IARF_Address_Confirmation::LINK_META, true) === '', 'approving by hand confirms the address');
ac_assert(IARF_Address_Confirmation::confirm(7, $token)['outcome'] === 'already', 'after approval the old link confirms nothing new');

// Resending: three an hour for an account, and the sign-up budget for the network address.
ac_reset();
ac_signup(7, 'manual', 'review');
ac_assert(IARF_Address_Confirmation::resend(7) === 'sent' && count($GLOBALS['ac']['mail']) === 1, 'resend sends one new mail');
ac_assert(IARF_Address_Confirmation::resend(7) === 'sent' && IARF_Address_Confirmation::resend(7) === 'sent', 'three resends in an hour are allowed');
ac_assert(IARF_Address_Confirmation::resend(7) === 'limited' && count($GLOBALS['ac']['mail']) === 3, 'a fourth resend in an hour is refused without mail');
ac_reset();
ac_signup(7, 'manual', 'review');
$GLOBALS['ac']['limits']['registration|ip:203.0.113.9'] = 10;
ac_assert(IARF_Address_Confirmation::resend(7) === 'limited' && $GLOBALS['ac']['mail'] === [], 'the network address budget applies to resends too');
ac_reset();
ac_signup(7, 'manual', 'review');
$GLOBALS['ac']['mail_ok'] = false;
ac_assert(IARF_Address_Confirmation::resend(7) === 'failed', 'a mail that fails is reported as failed');
ac_reset();
ac_assert(IARF_Address_Confirmation::resend(7) === 'unavailable', 'resend for an account not waiting is unavailable');
ac_signup(7, 'manual', 'review');
$token = IARF_Address_Confirmation::issue_link(7);
IARF_Address_Confirmation::confirm(7, $token);
ac_assert(IARF_Address_Confirmation::resend(7) === 'unavailable', 'resend after confirmation is unavailable');

// The mail: a service mail on the account stream, with the link carrying the account and the token.
ac_reset();
ac_signup(7, 'manual', 'review');
IARF_Address_Confirmation::resend(7);
$mail = $GLOBALS['ac']['mail'][0];
ac_assert($mail['stream'] === 'account' && $mail['to'] === 'ada@example.test' && $mail['subject'] === 'Confirm your e-mail address', 'the confirmation mail goes to the account on the account stream');
parse_str((string) parse_url($mail['link'], PHP_URL_QUERY), $query);
ac_assert(str_starts_with($mail['link'], 'https://example.test/wp-login.php?') && $query['action'] === 'iarf_confirm_address' && $query['user'] === '7' && 1 === preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $query['key']), 'the link opens the confirmation page for this account');
ac_assert(IARF_Address_Confirmation::confirm(7, $query['key'])['outcome'] === 'confirmed', 'the token in the mail confirms the account');

// An address in use is told to its owner once an hour; the sign-up answer does not depend on it.
ac_reset();
$owner = $GLOBALS['ac']['users'][8];
ac_assert(IARF_Address_Confirmation::notify_owner_of_address($owner) === true && count($GLOBALS['ac']['mail']) === 1, 'the owner of an address gets one notice');
$mail = $GLOBALS['ac']['mail'][0];
ac_assert($mail['subject'] === 'You already have an account' && $mail['to'] === 'grace@example.test' && $mail['link'] === 'https://example.test/network/', 'the owner notice points to the sign-in');
ac_assert(IARF_Address_Confirmation::notify_owner_of_address($owner) === false && count($GLOBALS['ac']['mail']) === 1, 'a second notice within the hour is not sent');

// What the Network shows a person who is waiting.
ac_reset();
ac_signup(7, 'manual', 'review');
ac_assert(IARF_Address_Confirmation::screen_for(8) === null, 'a member without a waiting address sees no confirmation screen');
$_GET['iarf_address'] = 'limited';
$screen = IARF_Address_Confirmation::screen_for(7);
ac_assert($screen['state'] === 'unconfirmed' && $screen['result'] === 'limited' && $screen['resend']['action'] === 'iarf_resend_address_confirmation', 'the waiting screen names its state and its resend action');
$_GET['iarf_address'] = '<script>';
ac_assert(IARF_Address_Confirmation::screen_for(7)['result'] === '', 'an unknown result from the address is ignored');
unset($_GET['iarf_address']);

// The link page: opening it changes nothing, and only the button's POST confirms.
ac_reset();
ac_signup(7, 'manual', 'review');
$token = IARF_Address_Confirmation::issue_link(7);
$page = IARF_Address_Confirmation_Page::screen('GET', 7, $token);
ac_assert($page['form'] === true && IARF_Address_Confirmation::state(7) === 'unconfirmed' && get_user_meta(7, IARF_Address_Confirmation::LINK_META, true)['hash'] === hash('sha256', $token), 'opening the link shows a button and changes nothing');
$done = IARF_Address_Confirmation_Page::screen('POST', 7, $token);
ac_assert($done['form'] === false && IARF_Address_Confirmation::state(7) === 'confirmed' && str_contains($done['message'], 'administrator'), 'the button confirms and says what happens next');
ac_assert(IARF_Address_Confirmation_Page::screen('POST', 7, $token)['message'] === 'This e-mail address is already confirmed.', 'a second POST says the address is already confirmed');

echo "Address confirmation fixtures passed ($assertions assertions).\n";
