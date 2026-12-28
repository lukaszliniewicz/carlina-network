<?php
/**
 * The reviewers' sign-up notification: one mail to each reviewer under that reviewer's own locale, the pending
 * account mail sentence, and bounded retries for a failed reviewer delivery.
 *
 * The sign-up review fixture declares its own iarf_send_approval_welcome_email stand-in, which would collide with the
 * real emails.php declaration, so this file carries standalone WordPress stand-ins in the style of the mail language
 * and account delivery tests and loads the real production files explicitly.
 *
 * Run with: php tests/sign_up_review_mail_test.php
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__) . '/');
}

$GLOBALS['mail_users'] = [];
$GLOBALS['mail_meta'] = [];
$GLOBALS['mail_caps'] = [];
$GLOBALS['mail_options'] = [];
$GLOBALS['mail_locale'] = 'en_US';
$GLOBALS['mail_locale_stack'] = [];
$GLOBALS['mail_rows'] = [];
$GLOBALS['mail_scheduled'] = [];
$GLOBALS['mail_sent'] = [];
$GLOBALS['mail_fail_to'] = [];
$GLOBALS['mail_checks'] = 0;
$GLOBALS['mail_failures'] = 0;
$GLOBALS['mail_log'] = tempnam(sys_get_temp_dir(), 'sur-mail-log-');
ini_set('error_log', $GLOBALS['mail_log']);

if (!class_exists('WP_Error')) {
    class WP_Error
    {
        private string $code;
        private string $message;
        private array $data;

        /** The WordPress error stand-in. */
        public function __construct($code = '', $message = '', $data = [])
        {
            $this->code = (string) $code;
            $this->message = (string) $message;
            $this->data = is_array($data) ? $data : [];
        }

        /** The WordPress error code. */
        public function get_error_code(): string
        {
            return $this->code;
        }

        /** The WordPress error message. */
        public function get_error_message(): string
        {
            return $this->message;
        }

        /** The WordPress error data. */
        public function get_error_data($code = ''): array
        {
            return $this->data;
        }
    }
}

/** A stand-in account with the fields and capability actions the mail code reads. */
class WP_User
{
    public int $ID = 0;
    public string $user_login = '';
    public string $user_nicename = '';
    public string $user_email = '';
    public string $display_name = '';
    public string $user_registered = '';

    /** Load the stand-in account from the stored row. */
    public function __construct(int $id = 0)
    {
        $row = $GLOBALS['mail_users'][$id] ?? null;
        if ($row === null) {
            return;
        }
        foreach ($row as $key => $value) {
            $this->$key = $value;
        }
    }

    /** Add a capability to this account. */
    public function add_cap(string $capability, bool $grant = true): void
    {
        $GLOBALS['mail_caps'][$this->ID][$capability] = true;
    }

    /** Remove a capability from this account. */
    public function remove_cap(string $capability): void
    {
        unset($GLOBALS['mail_caps'][$this->ID][$capability]);
    }
}

/** The delivery ledger database stand-in, reading rows from the test store and accepting the query placeholders. */
final class Mail_Delivery_Database
{
    public string $prefix = 'wp_';
    public string $posts = 'wp_posts';
    public string $last_error = '';

    /** Fill the delivery query placeholders. */
    public function prepare(string $query, ...$args): string
    {
        $index = 0;
        return (string) preg_replace_callback('/%[sdi]/', static function (array $match) use (&$index, $args): string {
            $value = $args[$index++] ?? '';
            if ('d' === $match[0][1]) {
                return (string) (int) $value;
            }
            if ('i' === $match[0][1]) {
                return '`' . str_replace('`', '``', (string) $value) . '`';
            }
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $query);
    }

    /** Read one delivery ledger row from the test store. */
    public function get_row(string $query)
    {
        $this->last_error = '';
        if (!preg_match("/WHERE source_type = '([^']+)' AND source_id = (\d+) AND recipient_id = (\d+) AND channel = '([^']+)'/s", $query, $matches)) {
            return null;
        }
        $key = implode(':', [$matches[1], (int) $matches[2], (int) $matches[3], $matches[4]]);
        return isset($GLOBALS['mail_rows'][$key]) ? (object) $GLOBALS['mail_rows'][$key] : null;
    }

    /** Read no attachment IDs. */
    public function get_col(string $query): array
    {
        return [];
    }

    /** Read no rows. */
    public function get_results(string $query): array
    {
        return [];
    }
}

$GLOBALS['wpdb'] = new Mail_Delivery_Database();

/** Record one check and print the label of a failure. */
function mail_check(bool $condition, string $label): void
{
    $GLOBALS['mail_checks']++;
    if (!$condition) {
        $GLOBALS['mail_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

/** Remember one sent or attempted mail with the locale switch it was written under. */
final class IARF_Email_Delivery_Service
{
    /** Record one mail attempt under the current locale switch. */
    public static function dispatch($email): bool
    {
        $GLOBALS['mail_sent'][] = [
            'email' => $email,
            'locale' => $GLOBALS['mail_locale'],
            'active' => IARF_Mail_Locale::active_locale(),
        ];
        return !in_array($email->to(), $GLOBALS['mail_fail_to'], true);
    }
}

/** Clear the mail test store between scenarios. */
function mail_reset(): void
{
    $GLOBALS['mail_users'] = [];
    $GLOBALS['mail_meta'] = [];
    $GLOBALS['mail_caps'] = [];
    $GLOBALS['mail_options'] = [];
    $GLOBALS['mail_locale'] = 'en_US';
    $GLOBALS['mail_locale_stack'] = [];
    $GLOBALS['mail_rows'] = [];
    $GLOBALS['mail_scheduled'] = [];
    $GLOBALS['mail_sent'] = [];
    $GLOBALS['mail_fail_to'] = [];
}

/** Queue the reviewers' mails, check that nothing has gone out yet, then run the queue as the scheduler would. */
function mail_queue_and_run(int $applicant_id): void
{
    $sent = count($GLOBALS['mail_sent']);
    iarf_send_sign_up_reviewer_emails($applicant_id);
    mail_check($sent === count($GLOBALS['mail_sent']), 'the person signing up does not wait for the reviewers\' mails');
    $queue = $GLOBALS['mail_scheduled'];
    $GLOBALS['mail_scheduled'] = [];
    foreach ($queue as $job) {
        if ('iarf_send_sign_up_reviewer_email' === $job['hook']) iarf_send_sign_up_reviewer_email(...$job['args']);
        else $GLOBALS['mail_scheduled'][] = $job;
    }
}

/** Add an account to the stand-in user table. */
function mail_add_user(int $id, string $status, string $locale = '', ?string $email = null, ?string $name = null): void
{
    $GLOBALS['mail_users'][$id] = [
        'ID' => $id,
        'user_login' => 'user' . $id,
        'user_nicename' => 'user-' . $id,
        'user_email' => $email ?? "member{$id}@example.test",
        'display_name' => $name ?? "Member {$id}",
        'user_registered' => '2026-12-20 09:00:00',
    ];
    $GLOBALS['mail_meta'][$id] = [
        'iarf_approval_status' => $status,
        'iarf_registration_incomplete' => '0',
        'locale' => $locale,
    ];
    $GLOBALS['mail_caps'][$id] = [];
}

/** Add an approved reviewer holding the reviewer capability. */
function mail_add_reviewer(int $id, string $locale, string $email, string $name): void
{
    mail_add_user($id, 'approved', $locale, $email, $name);
    $GLOBALS['mail_caps'][$id][IARF_Sign_Up_Reviewers::CAPABILITY] = true;
}

/** The recipients of the recorded mail attempts, in order. */
function mail_recipients(): array
{
    return array_map(static fn(array $record): string => (string) $record['email']->to(), $GLOBALS['mail_sent']);
}

/** The recorded mail to one address, or null when none was sent there. */
function mail_record_to(string $email): ?array
{
    foreach ($GLOBALS['mail_sent'] as $record) {
        if ((string) $record['email']->to() === $email) {
            return $record;
        }
    }
    return null;
}

/** Read an account as WordPress does. */
function get_userdata($user_id)
{
    $id = (int) $user_id;
    return isset($GLOBALS['mail_users'][$id]) ? new WP_User($id) : false;
}

/** Read user meta as WordPress does. */
function get_user_meta($user_id, $key = '', $single = false)
{
    $meta = $GLOBALS['mail_meta'][(int) $user_id] ?? [];
    if ('' === $key) {
        return array_map(static fn($value): array => [$value], $meta);
    }
    if (!array_key_exists($key, $meta)) {
        return $single ? '' : [];
    }
    return $single ? $meta[$key] : [$meta[$key]];
}

/** Update user meta with the previous-value guard. */
function update_user_meta($user_id, $key, $value, $prev_value = '')
{
    $user_id = (int) $user_id;
    $current = $GLOBALS['mail_meta'][$user_id][$key] ?? null;
    if ('' !== $prev_value && $current !== $prev_value) {
        return false;
    }
    if ($current === $value) {
        return false;
    }
    $GLOBALS['mail_meta'][$user_id][$key] = $value;
    return true;
}

/** Delete a user meta key. */
function delete_user_meta($user_id, $key)
{
    unset($GLOBALS['mail_meta'][(int) $user_id][$key]);
    return true;
}

/** Read a stored option. */
function get_option($name, $default = false)
{
    return array_key_exists($name, $GLOBALS['mail_options']) ? $GLOBALS['mail_options'][$name] : $default;
}

/** Store an option. */
function update_option($name, $value, $autoload = null): bool
{
    $GLOBALS['mail_options'][$name] = $value;
    return true;
}

/** Whether an account holds a capability. */
function user_can($user_id, $capability): bool
{
    return !empty($GLOBALS['mail_caps'][(int) $user_id][$capability]);
}

/** Whether the current account holds a capability. */
function current_user_can($capability): bool
{
    return user_can(get_current_user_id(), $capability);
}

/** The current account ID, which is nobody here. */
function get_current_user_id(): int
{
    return 0;
}

/** No account is a super administrator. */
function is_super_admin($user_id): bool
{
    return false;
}

/** Find an account by e-mail address. */
function get_user_by($field, $value)
{
    if ('email' !== $field) {
        return false;
    }
    foreach ($GLOBALS['mail_users'] as $id => $row) {
        if ((string) $row['user_email'] === (string) $value) {
            return new WP_User((int) $id);
        }
    }
    return false;
}

/** Whether a value is a WordPress error. */
function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

/** List stored accounts with the capability and meta filters. */
function get_users($args = [])
{
    $ids = [];
    foreach ($GLOBALS['mail_users'] as $id => $row) {
        if (isset($args['capability']) && !user_can($id, $args['capability'])) {
            continue;
        }
        if (isset($args['meta_key']) && (($GLOBALS['mail_meta'][$id][$args['meta_key']] ?? null) !== ($args['meta_value'] ?? null))) {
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

/** Sanitise a key as WordPress does. */
function sanitize_key($key): string
{
    return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
}

/** Sanitise a text field as WordPress does. */
function sanitize_text_field($text): string
{
    return trim(strip_tags((string) $text));
}

/** Encode JSON as WordPress does. */
function wp_json_encode($value, $options = 0, $depth = 512)
{
    return json_encode($value, $options, $depth);
}

/** Return the source string. */
function __($text, $domain = 'default'): string
{
    return (string) $text;
}

/** Accept a filter registration. */
function add_filter(...$args): bool
{
    return true;
}

/** Accept an action registration. */
function add_action(...$args): bool
{
    return true;
}

/** Run no hooks. */
function do_action(...$args): void
{
}

/** Return the unfiltered value. */
function apply_filters($hook, $value, ...$args)
{
    return $value;
}

/** Build a URL on the example site. */
function home_url($path = ''): string
{
    return 'https://example.test' . (string) $path;
}

/** Escape HTML text. */
function esc_html($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Trim a URL. */
function esc_url($value): string
{
    return trim((string) $value);
}

/** Escape an HTML attribute. */
function esc_attr($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Merge arguments with defaults. */
function wp_parse_args($args, $defaults = []): array
{
    return array_merge((array) $defaults, is_array($args) ? $args : []);
}

/** Strip tags. */
function wp_strip_all_tags($value, $remove_breaks = false): string
{
    return strip_tags((string) $value);
}

/** Leave shortcodes as written. */
function strip_shortcodes($value): string
{
    return (string) $value;
}

/** Pass post HTML through. */
function wp_kses_post($value): string
{
    return (string) $value;
}

/** Wrap text in a paragraph. */
function wpautop($value): string
{
    return '<p>' . $value . '</p>';
}

/** Answer the site name and current language. */
function get_bloginfo($field = ''): string
{
    if ('name' === $field) {
        return 'IARF Network';
    }
    if ('language' === $field) {
        return str_replace('_', '-', $GLOBALS['mail_locale']);
    }
    return '';
}

/** Check an e-mail address. */
function is_email($value): bool
{
    return false !== filter_var((string) $value, FILTER_VALIDATE_EMAIL);
}

/** No custom logo. */
function get_theme_mod($key)
{
    return 0;
}

/** No attachment image. */
function wp_get_attachment_image_src(...$args)
{
    return false;
}

/** Format a date in UTC. */
function wp_date($format, $timestamp = null, $timezone = null): string
{
    return gmdate((string) $format, (int) ($timestamp ?? time()));
}

/** The installed locales the reviewer mails may use. */
function get_available_languages(): array
{
    return ['pl_PL', 'de_DE', 'de_DE_formal', 'en_US'];
}

/** The current request locale. */
function get_locale(): string
{
    return $GLOBALS['mail_locale'];
}

/** Whether a locale switch is active. */
function is_locale_switched(): bool
{
    return [] !== $GLOBALS['mail_locale_stack'];
}

/** Switch the request locale and remember the previous one. */
function switch_to_locale($locale): bool
{
    $GLOBALS['mail_locale_stack'][] = $GLOBALS['mail_locale'];
    $GLOBALS['mail_locale'] = (string) $locale;
    return true;
}

/** Restore the previous request locale. */
function restore_previous_locale(): void
{
    $previous = array_pop($GLOBALS['mail_locale_stack']);
    if (is_string($previous)) {
        $GLOBALS['mail_locale'] = $previous;
    }
}

/** The short network name. */
function iarf_network_short_name(): string
{
    return 'IARF';
}

/** The network name. */
function iarf_network_name(): string
{
    return 'IARF Network';
}

/** The delivery ledger table name. */
function iarf_notification_delivery_table(): string
{
    return 'wp_iarf_notification_delivery';
}

/** Record one scheduled retry. */
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications'): bool
{
    $GLOBALS['mail_scheduled'][] = ['hook' => (string) $hook, 'args' => $args, 'delay' => (int) $delay, 'group' => $group];
    return true;
}

/** Deliver once through the test ledger and callback. */
function iarf_notification_deliver_once($source_type, $source_id, $recipient_id, $channel, $callback): bool
{
    $key = implode(':', [(string) $source_type, (int) $source_id, (int) $recipient_id, (string) $channel]);
    $row = $GLOBALS['mail_rows'][$key] ?? null;
    if (is_array($row) && in_array($row['status'], ['sent', 'skipped'], true)) {
        return true;
    }
    $attempts = (int) ($row['attempts'] ?? 0) + 1;
    $GLOBALS['mail_rows'][$key] = ['status' => 'processing', 'attempts' => $attempts];
    $result = call_user_func($callback);
    $GLOBALS['mail_rows'][$key] = ['status' => true === $result ? 'sent' : 'failed', 'attempts' => $attempts];
    return true === $result;
}

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security-core.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/services/class-sign-up-reviewers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-stream-registry.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-identity.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-outbound-email.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

/** The reviewer mails, skipping the site office and repeating sends, plus the no-reviewer case. */
function mail_test_reviewer_mails(): void
{
    mail_reset();
    $GLOBALS['mail_options']['admin_email'] = 'office@example.test';
    mail_add_user(301, 'pending', 'en_US', 'ada@example.test', 'Ada Lovelace');
    mail_add_reviewer(201, 'pl_PL', 'reviewer201@example.test', 'Reviewer 201');
    mail_add_reviewer(202, 'de_DE', 'reviewer202@example.test', 'Reviewer 202');
    mail_add_reviewer(203, 'en_US', 'office@example.test', 'Office Reviewer');
    mail_queue_and_run(301);
    mail_check(mail_recipients() === ['reviewer201@example.test', 'reviewer202@example.test'],
        'one mail goes to each reviewer and the reviewer using admin_email is skipped');
    $polish = mail_record_to('reviewer201@example.test');
    $german = mail_record_to('reviewer202@example.test');
    mail_check(is_array($polish) && 'pl_PL' === $polish['locale'] && 'pl_PL' === $polish['active']
        && is_array($german) && 'de_DE' === $german['locale'] && 'de_DE' === $german['active']
        && 'en_US' === $GLOBALS['mail_locale'] && [] === $GLOBALS['mail_locale_stack'],
        'each reviewer mail is written under that reviewer\'s own locale and the locale is restored');
    $html = is_array($polish) ? (string) $polish['email']->html() : '';
    mail_check(str_contains($html, 'Ada Lovelace') && str_contains($html, 'ada@example.test'),
        'the reviewer mail names the applicant and the applicant e-mail address');
    mail_check(!str_contains($html, 'user301'), 'the reviewer mail does not contain the applicant login');
    mail_check(str_contains($html, home_url('/network/sign-ups')), 'the reviewer mail link is the sign-ups page');

    $before = count($GLOBALS['mail_sent']);
    mail_queue_and_run(301);
    mail_check(count($GLOBALS['mail_sent']) === $before, 'a second call sends nothing more once the delivery is sent');

    mail_reset();
    mail_add_user(302, 'pending', 'en_US', 'nobody@example.test', 'No Reviewer Applicant');
    mail_queue_and_run(302);
    mail_check([] === $GLOBALS['mail_sent'] && [] === $GLOBALS['mail_scheduled'], 'with no reviewers no mail is sent');
}

/** A failed reviewer delivery schedules a three-argument retry that sends to that reviewer only. */
function mail_test_failed_retry(): void
{
    mail_reset();
    mail_add_user(310, 'pending', 'en_US', 'retry@example.test', 'Retry Applicant');
    mail_add_reviewer(210, 'en_US', 'reviewer210@example.test', 'Reviewer 210');
    mail_add_reviewer(211, 'en_US', 'reviewer211@example.test', 'Reviewer 211');
    $GLOBALS['mail_fail_to'] = ['reviewer211@example.test'];
    mail_queue_and_run(310);
    $schedule = end($GLOBALS['mail_scheduled']);
    mail_check(is_array($schedule)
        && 'iarf_retry_account_email' === $schedule['hook']
        && ['account_registration_reviewer', 310, 211] === $schedule['args'],
        'a failed reviewer delivery schedules the retry with kind, applicant and reviewer');

    $before = count($GLOBALS['mail_sent']);
    $old_form = iarf_retry_account_email('account_registration_reviewer', 310);
    mail_check(false === $old_form && count($GLOBALS['mail_sent']) === $before,
        'the old two-argument reviewer retry sends nothing');

    $GLOBALS['mail_fail_to'] = [];
    $retried = iarf_retry_account_email('account_registration_reviewer', 310, 211);
    $new_records = array_slice($GLOBALS['mail_sent'], $before);
    mail_check(true === $retried && 1 === count($new_records) && 'reviewer211@example.test' === $new_records[0]['email']->to(),
        'the three-argument retry sends to the failed reviewer only');

    mail_add_reviewer(212, 'en_US', 'reviewer212@example.test', 'Reviewer 212');
    $before = count($GLOBALS['mail_sent']);
    $no_row = iarf_retry_account_email('account_registration_reviewer', 310, 212);
    mail_check(false === $no_row && count($GLOBALS['mail_sent']) === $before,
        'a reviewer with no failed delivery row gets nothing from a retry');
}

/** Reviewers who lost the right, or an applicant already decided, receive no mail or retry. */
function mail_test_lost_right_and_lifecycle(): void
{
    mail_reset();
    mail_add_user(320, 'pending', 'en_US', 'lost@example.test', 'Lost Right Applicant');
    mail_add_reviewer(220, 'en_US', 'reviewer220@example.test', 'Reviewer 220');
    mail_add_reviewer(221, 'en_US', 'reviewer221@example.test', 'Reviewer 221');
    mail_add_reviewer(222, 'en_US', 'reviewer222@example.test', 'Reviewer 222');
    unset($GLOBALS['mail_caps'][220][IARF_Sign_Up_Reviewers::CAPABILITY]);
    $GLOBALS['mail_meta'][221]['iarf_approval_status'] = 'suspended';
    mail_queue_and_run(320);
    mail_check(['reviewer222@example.test'] === mail_recipients(),
        'a reviewer whose capability is removed or who is suspended is not sent to');

    mail_reset();
    mail_add_user(321, 'pending', 'en_US', 'lostretry@example.test', 'Lost Retry Applicant');
    mail_add_reviewer(230, 'en_US', 'reviewer230@example.test', 'Reviewer 230');
    mail_add_reviewer(231, 'en_US', 'reviewer231@example.test', 'Reviewer 231');
    $GLOBALS['mail_fail_to'] = ['reviewer230@example.test', 'reviewer231@example.test'];
    mail_queue_and_run(321);
    unset($GLOBALS['mail_caps'][230][IARF_Sign_Up_Reviewers::CAPABILITY]);
    $GLOBALS['mail_meta'][231]['iarf_approval_status'] = 'suspended';
    $before = count($GLOBALS['mail_sent']);
    $removed_retry = iarf_retry_account_email('account_registration_reviewer', 321, 230);
    $suspended_retry = iarf_retry_account_email('account_registration_reviewer', 321, 231);
    mail_check(false === $removed_retry && false === $suspended_retry && count($GLOBALS['mail_sent']) === $before,
        'a retry for a reviewer whose capability is removed or who is suspended sends nothing');

    mail_reset();
    mail_add_user(322, 'pending', 'en_US', 'decided@example.test', 'Decided Applicant');
    mail_add_reviewer(240, 'en_US', 'reviewer240@example.test', 'Reviewer 240');
    $GLOBALS['mail_fail_to'] = ['reviewer240@example.test'];
    mail_queue_and_run(322);
    $GLOBALS['mail_meta'][322]['iarf_approval_status'] = 'approved';
    $before = count($GLOBALS['mail_sent']);
    $stale_retry = iarf_retry_account_email('account_registration_reviewer', 322, 240);
    mail_check(false === $stale_retry && count($GLOBALS['mail_sent']) === $before,
        'a retry after the applicant is no longer pending sends nothing');
}

/** The applicant is never its own reviewer recipient, and the pending mail carries the new sentence. */
function mail_test_self_recipient_and_pending_mail(): void
{
    mail_reset();
    mail_add_user(330, 'pending', 'pl_PL', 'self@example.test', 'Self Applicant');
    $GLOBALS['mail_caps'][330][IARF_Sign_Up_Reviewers::CAPABILITY] = true;
    $called = false;
    $result = iarf_account_email_delivery(
        'account_registration_reviewer',
        330,
        330,
        static function () use (&$called): bool {
            $called = true;
            return true;
        }
    );
    mail_check(false === $result && !$called && [] === $GLOBALS['mail_sent'],
        'the applicant cannot be its own reviewer recipient');

    mail_reset();
    mail_add_user(340, 'pending', 'en_US', 'pending340@example.test', 'Pending Person');
    $sent = iarf_send_pending_email(340);
    $record = $GLOBALS['mail_sent'][0] ?? null;
    $html = is_array($record) ? (string) $record['email']->html() : '';
    mail_check(true === $sent && 1 === count($GLOBALS['mail_sent'])
        && str_contains($html, 'For security, every new account is reviewed before it is opened.'),
        'the pending mail carries the new security sentence');
    mail_check(!str_contains($html, 'For security, all new accounts are reviewed by an administrator.'),
        'the pending mail does not carry the old security sentence');
}

mail_test_reviewer_mails();
mail_test_failed_retry();
mail_test_lost_right_and_lifecycle();
mail_test_self_recipient_and_pending_mail();

@unlink($GLOBALS['mail_log']);
if ($GLOBALS['mail_failures'] > 0) {
    fwrite(STDERR, "FAIL Sign-up review mail: {$GLOBALS['mail_checks']} checks, {$GLOBALS['mail_failures']} failed\n");
    exit(1);
}
echo "Sign-up review mail checks passed ({$GLOBALS['mail_checks']} checks).\n";
