<?php
/**
 * What the roster's mails say, and to whom.
 *
 * An approval or a rejection goes to the event's creator, in the creator's language. The other roster mails go to a
 * role address or a guest, who may have no account, so they are written in the site's English. Dates are in the zone
 * the roster item was given, in the site's formats, with the zone named.
 *
 * Run with: php tests/calendar_roster_mail_test.php
 */
declare(strict_types=1);

define('ABSPATH', __DIR__ . DIRECTORY_SEPARATOR);
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);

$GLOBALS['mail_test'] = array(
    'mail' => array(),
    'sent' => array(),
    'ledger' => array(),
);

function sanitize_email($email) { return trim((string) $email); }
function is_email($email) { return false !== filter_var($email, FILTER_VALIDATE_EMAIL); }
function sanitize_text_field($value) { return trim((string) $value); }
function sanitize_key($value) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $value)); }
function absint($value) { return abs((int) $value); }
function add_action(...$args) { unset($args); }
function add_filter(...$args) { unset($args); }
function apply_filters($hook, $value, ...$args) { unset($hook, $args); return $value; }
function do_action(...$args) { unset($args); }
function wp_generate_password($length = 12, $special = true, $extra = false) { unset($special, $extra); return str_repeat('k', (int) $length); }
function iarf_canonical_iana_timezone($timezone) { return (string) $timezone; }
function iarf_cal_bump_public_cache_version() {}
function maybe_unserialize($value) { return is_string($value) && preg_match('/^[aObidsN]:/', $value) ? unserialize($value) : $value; }
function get_option($name, $default = false) {
    $defaults = array('date_format' => 'F j, Y', 'time_format' => 'g:i a');
    $value = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
    if (null === $value || false === $value) {
        return $defaults[$name] ?? $default;
    }
    return maybe_unserialize($value);
}
function update_option($name, $value, $autoload = null) {
    unset($autoload);
    delete_option($name);
    $GLOBALS['wpdb']->insert('wp_options', array('option_name' => $name, 'option_value' => serialize($value), 'autoload' => 'no'));
    return true;
}
function delete_option($name) {
    $GLOBALS['wpdb']->delete('wp_options', array('option_name' => $name));
    return true;
}
function home_url($path = '') { return 'https://network.example.test' . $path; }
function site_url($path = '') { return 'https://network.example.test' . $path; }
function add_query_arg(...$args) { return 'https://network.example.test/?' . http_build_query($args[0] ?? array()); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function esc_html__($text, $domain = 'default') { unset($domain); return $text; }
function __($text, $domain = 'default') { unset($domain); return $text; }
function _x($text, $context = '', $domain = 'default') { unset($context, $domain); return $text; }
function iarf_member_message_timezone(int $user_id): array {
    $calendar_zones = array(1 => 'Europe/Warsaw');
    return isset($calendar_zones[$user_id]) ? array('zone' => $calendar_zones[$user_id], 'source' => 'calendar') : array('zone' => 'UTC', 'source' => 'utc');
}
function wp_strip_all_tags($text, $remove_breaks = false) { unset($remove_breaks); return trim(strip_tags((string) $text)); }
function wp_kses_post($text) { return (string) $text; }
function get_permalink($post = 0) { unset($post); return 'https://network.example.test/event/'; }
function current_time($type, $gmt = 0) { unset($type, $gmt); return gmdate('Y-m-d H:i:s'); }
function wp_timezone_string() { return 'UTC'; }
function trailingslashit($value) { return rtrim((string) $value, '/\\') . '/'; }
function get_bloginfo($show = '') { unset($show); return 'Network'; }
function wp_date($format, $timestamp = null, $timezone = null) {
    $date = new DateTime('@' . (int) ($timestamp ?? time()));
    $date->setTimezone($timezone instanceof DateTimeZone ? $timezone : new DateTimeZone('UTC'));
    return $date->format((string) $format);
}
function user_can($user_id, $capability) { unset($user_id, $capability); return false; }
function iarf_get_email_template($args) { return '<html>' . $args['content'] . '</html>'; }

/** Member preferences the mail reads: Ann's account is in Polish and her zone is Warsaw; Ben has neither. */
function get_user_meta($user_id, $key = '', $single = false) {
    unset($single);
    $meta = array(
        1 => array('locale' => 'pl_PL', 'timezone_string' => 'Europe/Warsaw'),
        2 => array('timezone_string' => ''),
    );
    return $GLOBALS['mail_test']['meta'][(int) $user_id][$key] ?? $meta[(int) $user_id][$key] ?? '';
}
function groups_is_user_member($user_id, $group_id) { return in_array((int) $user_id, array(1, 2), true) && 10 === (int) $group_id; }
function groups_get_group($args) {
    unset($args);
    return (object) array('id' => 10, 'name' => 'Working group', 'slug' => 'working');
}
function bp_get_group_url($group = 0, $path_chunks = array()) {
    unset($path_chunks);
    return 'https://network.example.test/groups/' . $group->slug . '/';
}
function get_userdata($user_id) {
    $users = array(
        1 => array('ID' => 1, 'user_email' => 'ann@example.test', 'display_name' => 'Ann'),
        2 => array('ID' => 2, 'user_email' => 'ben@example.test', 'display_name' => 'Ben'),
        3 => array('ID' => 3, 'user_email' => 'cara@example.test', 'display_name' => 'Cara'),
    );
    return isset($users[(int) $user_id]) ? (object) $users[(int) $user_id] : false;
}
function get_user_by($field, $value) {
    if ('id' === $field) {
        return get_userdata((int) $value);
    }
    foreach (array(1, 2, 3) as $id) {
        $user = get_userdata($id);
        if ('email' === $field && $user && $user->user_email === $value) {
            return $user;
        }
    }
    return false;
}
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    unset($hook, $args, $delay, $group);
    return true;
}
/** Runs the callback the first time a key is seen, as the real delivery ledger does. */
function iarf_notification_deliver_once($source_type, $source_id, $recipient_id, $channel, $callback) {
    $key = implode(':', array($source_type, $source_id, $recipient_id, $channel));
    if (isset($GLOBALS['mail_test']['ledger'][$key])) {
        return true;
    }
    $GLOBALS['mail_test']['ledger'][$key] = true;
    return (bool) $callback();
}

final class IARF_Outbound_Email {
    public array $args;
    public function __construct(array $args) { $this->args = $args; }
}
final class IARF_Email_Delivery_Service {
    /** Records what each mail says, and the locale it was written in. */
    public static function dispatch($email) {
        $args = $email->args;
        $GLOBALS['mail_test']['mail'][] = array(
            'to' => $args['to'],
            'subject' => $args['subject'],
            'plain' => $args['plain_text'],
            'html' => $args['html'],
            'locale' => IARF_Mail_Locale::active_locale(),
        );
        return true;
    }
}

function email_exists( $email ) { return $GLOBALS['mail_test']['accounts'][ $email ] ?? false; }
require_once __DIR__ . '/fixtures/calendar-reminder-sqlite-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/security/class-account-suspension.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/class-mail-locale.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/roster-share-redirect.php';

function mail_test_assert(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "Calendar roster mail test failed: {$message}\n");
        exit(1);
    }
}

/** The mails sent to one address with one subject, across every run of the test. */
function mail_test_sent(string $address, string $subject): array {
    return array_values(array_filter($GLOBALS['mail_test']['sent'], static fn($mail) => $mail['to'] === $address && $mail['subject'] === $subject));
}

$db = new Calendar_Reminder_Sqlite_Database();
$db->exec_schema(<<<'SQL'
CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, wp_post_id INTEGER NULL, title TEXT, description TEXT, start_date TEXT, event_timezone TEXT, status TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER, working_group_id INTEGER, allowed_users TEXT, created_by INTEGER NOT NULL DEFAULT 0, slug TEXT, online_link TEXT, organisers TEXT, recurrence_id TEXT, recurrence_type TEXT, all_day INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_iarf_cal_subscriptions (id INTEGER PRIMARY KEY, email TEXT NOT NULL UNIQUE, user_id INTEGER NULL, categories TEXT, organisers TEXT, token TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active', timezone TEXT NOT NULL DEFAULT 'UTC', created_at TEXT, updated_at TEXT);
CREATE TABLE wp_iarf_cal_unsubscribe_tokens (id INTEGER PRIMARY KEY, token_hash TEXT NOT NULL, action TEXT NOT NULL, subscription_id INTEGER NOT NULL, expires_at TEXT NOT NULL, consumed_at TEXT NULL, created_at TEXT);
CREATE TABLE wp_iarf_cal_event_tags (id INTEGER PRIMARY KEY, event_id INTEGER NOT NULL, tag TEXT);
CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY, claimed_at TEXT NULL, attempts INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL, status TEXT);
CREATE TABLE wp_bp_groups_members (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL, user_id INTEGER NOT NULL, is_confirmed INTEGER NOT NULL DEFAULT 1, is_banned INTEGER NOT NULL DEFAULT 0);
CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT);
SQL);
$GLOBALS['wpdb'] = $db;
final class IARF_Email_Identity {
    public static function has_line_break($value) { return 1 === preg_match('/[\r\n]/', (string) $value); }
    public static function is_valid_address($address) { return false !== filter_var($address, FILTER_VALIDATE_EMAIL); }
}

$db->exec_schema('CREATE TABLE wp_iarf_cal_rosters (id INTEGER PRIMARY KEY, name TEXT, contact_email TEXT, notify_on_submission INTEGER NOT NULL DEFAULT 1, share_token TEXT NULL);');
$db->insert('wp_iarf_cal_rosters', array('id' => 5, 'name' => 'Guest roster', 'contact_email' => 'roster@example.test', 'notify_on_submission' => 1, 'share_token' => 'share-token'));

$roster = (object) array('id' => 5, 'name' => 'Guest roster', 'contact_email' => 'roster@example.test', 'notify_on_submission' => 1, 'share_token' => 'share-token');
$event = (object) array('id' => 30, 'title' => 'Study day', 'created_by' => 1, 'slug' => 'study-day', 'event_timezone' => 'Europe/Warsaw', 'start_date' => '2027-01-12 18:00:00');
$item = (object) array('id' => 40, 'roster_id' => 5, 'name' => 'Choir practice', 'item_type' => 'single', 'date' => '2027-01-12 18:00:00', 'timezone' => 'Europe/Warsaw', 'participants' => json_encode(array('lead' => array('id' => 1, 'name' => 'Ann'))), 'zoom_link' => '', 'notes' => '');

// Approval: to the creator, in the creator's language.
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_approval_notification($event);
$approved = $GLOBALS['mail_test']['mail'];
mail_test_assert(1 === count($approved) && 'ann@example.test' === $approved[0]['to'], 'The approval must go to the creator, once.');
mail_test_assert('Your Network event has been approved: Study day' === $approved[0]['subject'], 'The approval subject must name the event.');
mail_test_assert('pl_PL' === $approved[0]['locale'], "The approval must be written in the creator's account language, pl_PL, not " . var_export($approved[0]['locale'], true));

// Rejection: to the creator, with its reason, in the creator's language.
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_rejection_notification($event, 'Venue unclear');
$rejected = $GLOBALS['mail_test']['mail'];
mail_test_assert(1 === count($rejected) && 'ann@example.test' === $rejected[0]['to'] && str_contains($rejected[0]['html'], 'Venue unclear'), 'The rejection must go to the creator, with its reason.');
mail_test_assert('Your Network event submission: Study day' === $rejected[0]['subject'], 'The rejection subject must name the event.');
mail_test_assert('pl_PL' === $rejected[0]['locale'], "The rejection must be written in the creator's account language, pl_PL, not " . var_export($rejected[0]['locale'], true));

// Submission: to the roster's contact address, which has no account, so the site's English; the item's date in its zone.
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_roster_submission_notification($roster, $item);
$submitted = $GLOBALS['mail_test']['mail'];
mail_test_assert(1 === count($submitted) && 'roster@example.test' === $submitted[0]['to'], 'A submission must go to the roster contact, once.');
mail_test_assert('New Submission: Choir practice (Guest roster)' === $submitted[0]['subject'], 'The submission subject must name the item and the roster.');
mail_test_assert(str_contains($submitted[0]['html'], 'Tue, Jan 12, 2027 7:00 PM CET'), 'The submission must give the item date in its zone, named, in the site format.');
mail_test_assert(IARF_Mail_Locale::site_english_locale() === $submitted[0]['locale'], 'A roster contact address has no account, so the submission must be written in the site English.');

// Guest confirmation: to the guest, who may have no account, so the site's English.
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_roster_guest_confirmation('guest@example.test', $item);
$guest = $GLOBALS['mail_test']['mail'];
mail_test_assert(1 === count($guest) && 'guest@example.test' === $guest[0]['to'], 'The guest confirmation must go to the guest, once.');
mail_test_assert('Submission Received: Choir practice' === $guest[0]['subject'], 'The guest confirmation subject must name the item.');
mail_test_assert(str_contains($guest[0]['html'], 'Dear Guest,') && str_contains($guest[0]['html'], 'Tue, Jan 12, 2027 7:00 PM CET'), 'The guest confirmation must greet the guest and give the date in its zone, named.');
mail_test_assert(IARF_Mail_Locale::site_english_locale() === $guest[0]['locale'], 'A guest has no account here, so the confirmation must be written in the site English.');

// Contact message: to the roster's contact address, in the site's English, with the sender as reply-to.
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_roster_contact_message($roster, 'Sam', 'sam@example.test', 'Hello there');
$contact = $GLOBALS['mail_test']['mail'];
mail_test_assert(1 === count($contact) && 'roster@example.test' === $contact[0]['to'], 'A contact message must go to the roster contact, once.');
mail_test_assert('New Contact Message from Roster: Guest roster' === $contact[0]['subject'], 'The contact subject must name the roster.');
mail_test_assert(IARF_Mail_Locale::site_english_locale() === $contact[0]['locale'], 'A contact message must be written in the site English.');

// A contact address that belongs to a suspended member gets nothing, and the guest is told that the message did not go.
$GLOBALS['mail_test']['mail'] = array();
$GLOBALS['mail_test']['accounts'] = array('roster@example.test' => 77);
$GLOBALS['mail_test']['meta'][77]['iarf_approval_status'] = 'suspended';
mail_test_assert(false === IARF_Cal_Helpers::send_roster_contact_message($roster, 'Sam', 'sam@example.test', 'Hello there') && array() === $GLOBALS['mail_test']['mail'], 'A message to a suspended contact must be refused, not dropped in silence.');
$GLOBALS['mail_test']['accounts'] = array();

// The guest's edit link goes to the guest page's address, built by the share-path helper, not to the old address that redirects.
$GLOBALS['mail_test']['mail'] = array();
IARF_Cal_Helpers::send_roster_guest_confirmation('guest@example.test', $item, 'edit-token-1');
$guest_edit = $GLOBALS['mail_test']['mail'];
$expected_edit_url = home_url(iarf_cal_roster_share_path('share-token', array('edit_item' => 40, 'token' => 'edit-token-1')));
mail_test_assert(1 === count($guest_edit) && str_contains($guest_edit[0]['html'], $expected_edit_url), 'The guest edit link must be the guest page address from the share-path helper: ' . $expected_edit_url);
mail_test_assert(!str_contains($guest_edit[0]['html'], 'https://network.example.test/roster/share/'), 'The guest edit link must not use the old share address, which only redirects.');

echo "Calendar roster mail test passed.\n";
