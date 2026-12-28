<?php
/** Recipient-isolated shared-post rendering and notification worker regressions. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['viewer'] = 99;
$GLOBALS['rows'] = [];
$GLOBALS['meta'] = [];
$GLOBALS['attachments'] = [];
$GLOBALS['hooks'] = [];
$GLOBALS['emails'] = [];
$GLOBALS['pushes'] = [];
$GLOBALS['deliveries'] = [];
$GLOBALS['renders'] = [];
$GLOBALS['checks'] = 0;

#[AllowDynamicProperties]
class BP_Activity_Activity {
    public int $id = 0;
    public function __construct(int $id) {
        foreach ($GLOBALS['rows'][$id] ?? [] as $key => $value) $this->{$key} = $value;
    }
}
class ShareNotificationDatabase {
    public string $prefix = 'wp_';
    public string $usermeta = 'wp_usermeta';
    public string $users = 'wp_users';
    public string $last_error = '';
    public function prepare($sql, ...$args) { return $sql; }
    public function get_row($sql) { return (object) ['id' => 1, 'title' => 'Test course']; }
    public function get_col($sql) { return $GLOBALS['share_col_override'] ?? [7, 8]; }
    public function get_results($sql) {
        return array_map(static fn($id) => (object) ['user_id' => $id, 'meta_value' => serialize(['global:education'])], $GLOBALS['share_col_override'] ?? [7, 8]);
    }
    public function get_var($sql) { return str_contains($sql, 'SELECT title') ? 'Test course' : 0; }
    public function esc_like($value) { return $value; }
}
$GLOBALS['wpdb'] = new ShareNotificationDatabase();
class IARF_LMS_Contributor_Service {
    public function get_for_course($id) { return ['contributors' => []]; }
}
/** No site filter is registered here, so nobody is refused. */
class IARF_LMS_Access_Policy {
    public static function unrefused_user_ids($course_id, array $user_ids): array { return $user_ids; }
}
class IARF_LMS_Permalink_Service {
    public static function course_url($id, $tab = '') { return 'https://example.test/courses/' . $id . '/' . $tab; }
}
class IARF_Email_Delivery_Service {}
class IARF_Outbound_Email {}
function add_action($hook, $callback, ...$args) { $GLOBALS['hooks'][$hook][] = $callback; }
function do_action($hook, ...$args) { $GLOBALS['actions'][$hook][] = $args; }
function add_filter(...$args) {}
function __($text, $domain = '') {
    $GLOBALS['__counts'][$text] = ($GLOBALS['__counts'][$text] ?? 0) + 1;
    $prefixes = ['pl_PL' => '[pl]', 'en_US' => ''];
    return ($prefixes[$GLOBALS['test_locale'] ?? 'en_US'] ?? '') . $text;
}
$GLOBALS['test_locale'] = 'en_US';
$GLOBALS['test_locale_stack'] = [];
$GLOBALS['test_locales'] = [];
$GLOBALS['__counts'] = [];
function _x($text, $context, $domain = '') { return __($text, $domain); }
function get_locale() { return $GLOBALS['test_locale']; }
function switch_to_locale($locale) { $GLOBALS['test_locale_stack'][] = $GLOBALS['test_locale']; $GLOBALS['test_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $previous = array_pop($GLOBALS['test_locale_stack']); if (is_string($previous)) $GLOBALS['test_locale'] = $previous; }
function absint($value) { return abs((int) $value); }
function maybe_unserialize($value) { $data = @unserialize((string) $value); return (false === $data && 'b:0;' !== $value) ? $value : $data; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function home_url($path = '') { return 'https://example.test' . $path; }
function get_current_user_id() { return $GLOBALS['viewer']; }
function wp_set_current_user($id) { $GLOBALS['viewer'] = (int) $id; }
function get_option($name, $default = false) { return $default; }
function get_user_meta(...$args) { return ($args[1] ?? '') === 'locale' ? ($GLOBALS['test_locales'][(int) $args[0]] ?? '') : []; }
function wp_parse_args($args, $defaults) { return array_merge($defaults, $args); }
function wp_strip_all_tags($html) { return strip_tags((string) $html); }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function sanitize_key($value) { return strtolower((string) $value); }
function wp_trim_words($text, $limit, $more = '...') {
    $words = preg_split('/\s+/', trim(strip_tags((string) $text)), -1, PREG_SPLIT_NO_EMPTY);
    return implode(' ', array_slice($words, 0, $limit)) . (count($words) > $limit ? $more : '');
}
function wpautop($text) { return trim($text) === '' ? '' : '<p>' . $text . '</p>'; }
function bp_activity_get_meta($id, $key, $single = true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function bp_activity_update_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; }
function bp_core_get_user_displayname($id) { return "Member {$id}"; }
function bp_core_get_userlink($id) { return '<a href="/members/' . $id . '">Member ' . $id . '</a>'; }
function get_avatar_url($id) { return '/avatars/' . $id; }
function bp_core_current_time() { return '2026-09-05 10:00:00'; }
function get_userdata($id) { return (object) ['ID' => $id, 'user_email' => "member{$id}@example.test", 'user_nicename' => "member-{$id}"]; }
function groups_get_group($args) {
    $group_id = is_array($args) ? $args['group_id'] : $args;
    return (object) ['id' => $group_id, 'name' => 'Test group', 'slug' => 'test-group'];
}
function bp_get_group_url($group) { return 'https://example.test/groups/' . $group->slug . '/'; }
function groups_get_groupmeta(...$args) { return []; }
function groups_get_group_members($args) { return ['members' => array_map(static fn($id) => (object) ['id' => $id], $GLOBALS['group_members_override'] ?? [7, 8])]; }
function iarf_user_can_view_activity($activity, $user) {
    return !empty($activity->id) && empty($activity->is_spam)
        && (!isset($activity->allowed) || in_array((int) $user, $activity->allowed, true));
}
function iarf_notification_course_readers($course_id, array $user_ids) { return null; }
function iarf_notification_activity_course_readers($activity, array $user_ids) { return null; }
function iarf_notification_recipient_can_view_activity($user, $activity, $course_readers = null) { return iarf_user_can_view_activity($activity, $user); }
function iarf_notification_activity_is_suppressed($activity) { return false; }
function iarf_notification_email_is_suppressed($activity_id, $occurrence_kind = '') { return !in_array( $occurrence_kind, [ 'meeting_republish', 'meeting_schedule' ], true ) && (bool) bp_activity_get_meta( $activity_id, '_iarf_suppress_email', true ); }
function iarf_notification_activity_is_force_notify_all($activity) { return false; }
function iarf_notification_filter_audience_candidates($id, $users, ...$args) { return $users; }
function iarf_notification_get_activity_audience($id) { return ['mode' => 'normal']; }
function iarf_notification_get_preferences($id) { return ['courses' => [], 'email_frequency' => 'immediate']; }
function iarf_notification_resolve_channel_preferences($id, $group = 0) { return ['email_frequency' => 'immediate']; }
function iarf_notification_channel_is_enabled(...$args) { return true; }
function iarf_notification_schedule_retry(...$args) { throw new RuntimeException('Unexpected delivery retry'); }
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    if ($hook === 'iarf_async_group_notification') $GLOBALS['group_batches'][] = $args;
    return true;
}
function iarf_notification_batch_watchdog_start(...$args) { return false; }
function iarf_notification_batch_watchdog_stop(...$args) {}
/** Runs the planned group batches, as the queue would, until none are left. */
function drain_group_batches(): void {
    while (!empty($GLOBALS['group_batches'])) {
        $args = array_shift($GLOBALS['group_batches']);
        ($GLOBALS['hooks']['iarf_async_group_notification'][0])(...$args);
    }
}
function iarf_notification_activity_email_subject($activity_id, $fallback) {
    $subject = $GLOBALS['meta'][(int) $activity_id]['iarf_notification_subject'] ?? '';
    return is_string($subject) && $subject !== '' ? $subject : $fallback;
}
function iarf_notification_deliver_once($source, $id, $user, $channel, $callback) {
    $key = "$source:$id:$user:$channel";
    if (isset($GLOBALS['deliveries'][$key])) return true;
    $result = $callback();
    if ($result !== false) $GLOBALS['deliveries'][$key] = true;
    return $result !== false;
}
function bp_notifications_add_notification($args) { return 1; }
function iarf_send_web_push($user, $args) { $GLOBALS['pushes'][$user] = $args; return true; }
function iarf_send_notification_email($args) { $GLOBALS['emails'][$args['target_user']->ID] = $args; return true; }
/** The reply row is built by the real mail module (attendance_mail_test.php); here it stands in, and records who was asked, where and in which locale. */
function iarf_email_meeting_reply_row(int $meeting_id, int $user_id, string $meeting_url): string {
    $GLOBALS['reply_rows'][] = [$meeting_id, $user_id, $meeting_url, IARF_Mail_Locale::active_locale()];
    return IARF_Attendance_Replies::can_answer('meeting', $meeting_id, $user_id) ? '<p>' . __('Are you coming?', 'iarf-network') . '</p>' : '';
}
/** Meeting cards exist for the two meetings this test names; any other id has none, as in the pre-existing scenarios. */
function iarf_meetings_get_activity_card_data($meeting_id) { return $GLOBALS['cards'][(int) $meeting_id] ?? null; }
function wp_kses_post($html) { return (string) $html; }
if (!class_exists('IARF_Meetings_Service', false)) {
    final class IARF_Meetings_Service { public function generate_gcal_export_link($meeting) { return ''; } }
}
function wp_timezone() { return new DateTimeZone('UTC'); }
function wp_timezone_string() { return 'UTC'; }
function wp_date($format, $timestamp = null, $timezone = null) { return (new DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone($timezone ?? new DateTimeZone('UTC'))->format($format); }
function iarf_generate_reply_to(...$args) { return null; }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return [ 'activity_id' => (int) ( is_object( $activity ) ? $activity->id : $activity ), 'author_id' => (int) $author_id, 'author_name' => (string) $author_name ]; }
function iarf_get_activity_attachments($id) { return $GLOBALS['attachments'][$id] ?? []; }
function iarf_authorize_activity_inline_media_html($html) { return str_replace('forbidden-inline-media', '', $html); }
function iarf_notification_content_has_card_shortcode($html) { return str_contains($html, '[test-card]'); }
function iarf_clean_notification_snippet($html) { return trim(strip_tags(str_replace('[test-card]', 'Rendered card', $html))); }
function iarf_enrich_email_content($id, $html) {
    $GLOBALS['renders'][] = [$id, get_current_user_id()];
    if (($GLOBALS['throw_on_render'] ?? 0) === $id) throw new RuntimeException('Fixture rendering error');
    $html = str_replace('[test-card]', '<strong>Rendered card</strong>', $html);
    foreach (iarf_get_activity_attachments($id) as $attachment) $html .= '<a href="' . $attachment['url'] . '">' . $attachment['name'] . '</a>';
    return $html;
}
function reset_deliveries() {
    $GLOBALS['emails'] = $GLOBALS['pushes'] = $GLOBALS['deliveries'] = [];
}
function check(bool $condition, string $message) {
    ++$GLOBALS['checks'];
    if (!$condition) throw new RuntimeException($message);
}
function row(int $id, array $fields = [], string $tags = '') {
    $GLOBALS['rows'][$id] = array_merge([
        'id' => $id, 'user_id' => 9, 'type' => 'activity_update', 'component' => 'activity',
        'secondary_item_id' => 0, 'item_id' => 0, 'content' => '', 'action' => 'Shared a post',
        'is_spam' => 0, 'date_recorded' => '',
    ], $fields);
    $GLOBALS['meta'][$id]['iarf_activity_tags'] = $tags;
    return new BP_Activity_Activity($id);
}

$inc = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require $inc . 'activity-share-core.php';
require $inc . 'lms/services/class-notification-service.php';
require $inc . 'notifications/handlers-activity.php';
require $inc . 'notifications/digests.php';
require $inc . 'notifications/core.php';

$original = row(100, ['content' => 'Original content <strong>with formatting</strong>']);
$share = row(200, ['type' => 'activity_share', 'secondary_item_id' => 100, 'content' => 'A note from the sharer', 'allowed' => [7, 8, 99]], 'course-1');
$GLOBALS['attachments'][100] = [['url' => 'https://example.test/original.png', 'type' => 'image/png', 'name' => 'Original image']];
$payload = iarf_shared_post_notification_payload($share, 7);
check(str_contains($payload['html'], 'A note from the sharer') && str_contains($payload['html'], 'Original content'), 'Email includes both the note and original.');
check(str_contains($payload['html'], '<strong>with formatting</strong>') && str_contains($payload['html'], 'Original image'), 'Original formatting and attachments are preserved.');
check(str_starts_with($payload['text'], 'Original content'), 'Short previews prioritize original content.');
check($payload['preview_activity']->id === 100 && $payload['attachments'][0]['name'] === 'Original image', 'Digest media comes from the original.');
check($GLOBALS['renders'] === [[200, 7], [100, 7]] && get_current_user_id() === 99, 'Both posts render as the recipient and restore the worker identity.');
check(str_contains(iarf_activity_share_action($share), 'shared to a course.'), 'Course action uses the requested wording.');
check(iarf_activity_share_delivery_source_type($share) === 'course_activity', 'Course share notifications share one delivery identity.');

row(130, ['user_id' => 11, 'content' => 'Original by another member']);
$self_share = row(400, ['type' => 'activity_share', 'secondary_item_id' => 100, 'action' => 'Stored English headline']);
$other_share = row(401, ['type' => 'activity_share', 'secondary_item_id' => 130, 'action' => 'Stored English headline']);
$group_self_share = row(402, ['type' => 'activity_share', 'secondary_item_id' => 100, 'component' => 'groups', 'item_id' => 20, 'action' => 'Stored English headline']);
$group_other_share = row(403, ['type' => 'activity_share', 'secondary_item_id' => 130, 'component' => 'groups', 'item_id' => 20, 'action' => 'Stored English headline']);
$orphan_share = row(404, ['type' => 'activity_share', 'secondary_item_id' => 9999, 'action' => 'Stored English headline']);
$group_link = '<a href="https://example.test/groups/test-group/">Test group</a>';
check(
    iarf_activity_share_action($self_share) === '<a href="/members/9">Member 9</a> shared their post',
    'A read rebuilds a self-share headline instead of returning the stored English action.'
);
check(
    iarf_activity_share_action($other_share) === '<a href="/members/9">Member 9</a> shared <a href="/members/11">Member 11</a>\'s post',
    'A read rebuilds the headline for a share of another member\'s post.'
);
check(
    iarf_activity_share_action($group_self_share) === '<a href="/members/9">Member 9</a> shared their post in the group ' . $group_link,
    'A group self-share headline is rebuilt with the group link.'
);
check(
    iarf_activity_share_action($group_other_share) === '<a href="/members/9">Member 9</a> shared <a href="/members/11">Member 11</a>\'s post in the group ' . $group_link,
    'A group share of another member\'s post is rebuilt with both links.'
);
check(
    iarf_activity_share_action($orphan_share) === '<a href="/members/9">Member 9</a> shared a post',
    'A share whose original is missing still has a headline.'
);
$private_original = row(131, ['user_id' => 11, 'content' => 'Original in a private group', 'allowed' => [11]]);
$private_share = row(405, ['type' => 'activity_share', 'secondary_item_id' => 131, 'action' => 'Stored English headline']);
$previous_viewer = $GLOBALS['viewer'] ?? 0;
wp_set_current_user(8);
check(
    iarf_activity_share_action($private_share) === '<a href="/members/9">Member 9</a> shared a post',
    'A reader who cannot see the original is not told whose post was shared.'
);
wp_set_current_user(11);
check(
    iarf_activity_share_action($private_share) === '<a href="/members/9">Member 9</a> shared <a href="/members/11">Member 11</a>\'s post',
    'A reader who can see the original gets the author in the headline.'
);
wp_set_current_user($previous_viewer);
$write_shape = (object) ['user_id' => 9, 'component' => 'groups', 'item_id' => 20, 'secondary_item_id' => 130, 'type' => 'activity_share'];
check(
    iarf_activity_share_action($write_shape) === '<a href="/members/9">Member 9</a> shared <a href="/members/11">Member 11</a>\'s post in the group ' . $group_link,
    'The write path builds the same headline from an args object without an id.'
);

row(110, ['content' => 'PRIVATE ORIGINAL', 'allowed' => [7, 99]]);
$GLOBALS['attachments'][110] = [['url' => 'https://example.test/secret.pdf', 'type' => 'application/pdf', 'name' => 'SECRET ATTACHMENT']];
$private_share = row(210, ['type' => 'activity_share', 'secondary_item_id' => 110, 'allowed' => [7, 8, 99]], 'course-1');
$allowed = iarf_shared_post_notification_payload($private_share, 7);
$denied = iarf_shared_post_notification_payload($private_share, 8);
check(str_contains($allowed['html'], 'PRIVATE ORIGINAL') && str_contains($allowed['html'], 'SECRET ATTACHMENT'), 'Authorized recipients receive a private original and its attachment.');
check(!str_contains(json_encode($denied), 'PRIVATE') && !str_contains(json_encode($denied), 'secret.pdf'), 'Unauthorized recipients receive no original body or attachment metadata.');
check(str_contains($denied['text'], 'unavailable') && str_contains($denied['html'], 'unavailable'), 'Restricted originals have a clear fallback in every channel.');
check(iarf_shared_post_notification_payload($share, 6)['html'] === '', 'A recipient without access to the share receives no content.');
check(get_current_user_id() === 99, 'Alternating recipient access never changes worker identity.');

$nested = row(220, ['type' => 'activity_share', 'secondary_item_id' => 210]);
check(str_contains(iarf_shared_post_notification_payload($nested, 7)['html'], 'PRIVATE ORIGINAL'), 'Nested shares reach the underlying original.');
check(!str_contains(iarf_shared_post_notification_payload($nested, 8)['html'], 'PRIVATE ORIGINAL'), 'Nested shares recheck every source access boundary.');
$blocked_intermediate = row(221, ['type' => 'activity_share', 'secondary_item_id' => 200]);
check(str_contains(iarf_shared_post_notification_payload($blocked_intermediate, 6)['text'], 'unavailable'), 'An inaccessible intermediate share is not traversed.');
$missing = row(230, ['type' => 'activity_share', 'secondary_item_id' => 9999]);
check(str_contains(iarf_shared_post_notification_payload($missing, 7)['text'], 'unavailable'), 'Deleted originals do not yield an empty notification.');
row(111, ['content' => 'SPAM ORIGINAL', 'is_spam' => 1]);
$spam = row(231, ['type' => 'activity_share', 'secondary_item_id' => 111]);
check(!str_contains(json_encode(iarf_shared_post_notification_payload($spam, 7)), 'SPAM ORIGINAL'), 'Spam originals never enter previews.');
$cycle = row(240, ['type' => 'activity_share', 'secondary_item_id' => 240]);
check(str_contains(iarf_shared_post_notification_payload($cycle, 7)['text'], 'unavailable'), 'Cyclic shares terminate safely.');
for ($id = 300; $id < 312; $id++) row($id, ['type' => 'activity_share', 'secondary_item_id' => $id + 1]);
check(str_contains(iarf_shared_post_notification_payload(new BP_Activity_Activity(300), 7)['text'], 'unavailable'), 'Overlong share chains are bounded.');
row(120, ['content' => '[test-card]']);
$card_share = row(250, ['type' => 'activity_share', 'secondary_item_id' => 120]);
check(str_contains(iarf_shared_post_notification_payload($card_share, 7)['html'], '<strong>Rendered card</strong>'), 'Card-only originals are rendered, not sent as raw shortcodes.');
row(121);
$GLOBALS['attachments'][121] = $GLOBALS['attachments'][100];
$attachment_share = row(251, ['type' => 'activity_share', 'secondary_item_id' => 121]);
check(iarf_shared_post_notification_payload($attachment_share, 7)['text'] === 'Shared an attachment', 'Attachment-only originals have a useful preview.');

// TR-52a guard: share payload wording follows a mail switch, and
// stays English outside one (the LMS course-share path), even in a
// Polish request.
$GLOBALS['test_locale'] = 'pl_PL';
check(iarf_shared_post_notification_payload($attachment_share, 7)['text'] === 'Shared an attachment', 'Without a mail switch the share payload fallback stays English in a Polish request.');
$GLOBALS['test_locales'] = [7 => 'pl_PL'];
$switched_text = IARF_Mail_Locale::in_locale(7, static fn() => iarf_shared_post_notification_payload($attachment_share, 7)['text']);
check($switched_text === '[pl]Shared an attachment', 'Inside a mail switch the share payload fallback is Polish, got ' . json_encode($switched_text) . '.');
$GLOBALS['test_locale'] = 'en_US';
$GLOBALS['test_locales'] = [];
$GLOBALS['throw_on_render'] = 100;
try { iarf_shared_post_notification_payload($share, 7); check(false, 'Fixture must throw.'); }
catch (RuntimeException $error) { check(get_current_user_id() === 99, 'Rendering failures still restore the previous identity.'); }
unset($GLOBALS['throw_on_render']);

reset_deliveries();
$GLOBALS['meta'][210]['iarf_notification_subject'] = 'Course share subject';
(new IARF_LMS_Notification_Service())->notify_course_post(210, 1);
check(str_contains($GLOBALS['emails'][7]['content'], 'PRIVATE ORIGINAL'), 'Course email worker includes authorized original content.');
check(!str_contains($GLOBALS['emails'][8]['content'], 'PRIVATE ORIGINAL'), 'Course email worker does not reuse the previous recipient payload.');
check($GLOBALS['emails'][7]['display_title'] === 'Shared to a course' && $GLOBALS['emails'][7]['author_verb'] === 'shared to a course:', 'Course email describes a share rather than a new discussion.');

// Each recipient's course post email is written in that recipient's own locale: the Polish reader gets Polish labels, the English reader keeps English.
reset_deliveries();
$GLOBALS['test_locales'] = [7 => 'pl_PL'];
(new IARF_LMS_Notification_Service())->notify_course_post(210, 1);
$GLOBALS['test_locales'] = [];
check(($GLOBALS['emails'][7]['display_title'] ?? '') === '[pl]Shared to a course', 'A Polish recipient\'s course post label should be written in Polish, got ' . json_encode($GLOBALS['emails'][7]['display_title'] ?? null) . '.');
check(($GLOBALS['emails'][7]['header_label'] ?? '') === '[pl]Course' && ($GLOBALS['emails'][7]['author_verb'] ?? '') === '[pl]shared to a course:', 'A Polish recipient\'s course post header and author line should be written in Polish.');
check(str_starts_with((string) ($GLOBALS['emails'][7]['button_text'] ?? ''), '[pl]View ') && str_starts_with((string) ($GLOBALS['emails'][7]['context'] ?? ''), '[pl]Course: '), 'A Polish recipient\'s course post button and context should be written in Polish.');
check(str_starts_with((string) ($GLOBALS['emails'][7]['footer_note'] ?? ''), '[pl]'), 'A Polish recipient\'s course post footer should be written in Polish.');
check(($GLOBALS['emails'][7]['subject'] ?? '') === 'Course share subject', 'A subject the author wrote for the post should be used as written, whatever the reader\'s locale.');
check(($GLOBALS['emails'][8]['display_title'] ?? '') === 'Shared to a course' && ($GLOBALS['emails'][8]['button_text'] ?? '') === 'View Shared post', 'An English recipient should keep the English course post labels.');
check($GLOBALS['emails'][7]['subject'] === 'Course share subject', 'Course activity email uses the persisted activity subject override.');
check(str_contains($GLOBALS['pushes'][7]['body'], 'PRIVATE ORIGINAL') && !str_contains($GLOBALS['pushes'][8]['body'], 'PRIVATE ORIGINAL'), 'Course push previews follow original access rights.');

// TR-52b course mail has no mail switch: even in a Polish request
// its share payload wording stays English.
$GLOBALS['test_locale'] = 'pl_PL';
reset_deliveries();
(new IARF_LMS_Notification_Service())->notify_course_post(210, 1);
check(str_contains($GLOBALS['emails'][8]['content'] ?? '', 'The original post is unavailable') && !str_contains($GLOBALS['emails'][8]['content'] ?? '', '[pl]'), 'Course-share payload wording stays English without a mail switch.');
$GLOBALS['test_locale'] = 'en_US';
check($GLOBALS['emails'][7]['link'] === IARF_LMS_Permalink_Service::course_url(1, 'discussion'), 'Course share CTA still opens the destination discussion.');
reset_deliveries();
$GLOBALS['deliveries']['course_activity:210:7:email'] = true;
(new IARF_LMS_Notification_Service())->notify_course_post(210, 1);
check(!isset($GLOBALS['emails'][7]) && isset($GLOBALS['emails'][8]), 'Previously delivered mention/author emails deduplicate the course worker.');

// Only the whole tag type:announcement makes a course post an announcement, in any letter case.
// A tag that merely contains it must not reach the members who asked for announcements only.
row(300, ['user_id' => 9], 'course-1,xtype:announcement');
reset_deliveries();
(new IARF_LMS_Notification_Service())->notify_course_post(300, 1);
check(isset($GLOBALS['emails'][7]) && $GLOBALS['emails'][7]['display_title'] === 'Course discussion', 'A tag that merely contains type:announcement leaves the post an ordinary discussion.');
row(301, ['user_id' => 9], 'course-1,TYPE:ANNOUNCEMENT');
reset_deliveries();
(new IARF_LMS_Notification_Service())->notify_course_post(301, 1);
check(isset($GLOBALS['emails'][7]) && $GLOBALS['emails'][7]['display_title'] === 'Course announcement', 'The announcement label is recognised in any letter case.');

$group_share = row(260, ['type' => 'activity_share', 'secondary_item_id' => 110, 'component' => 'groups', 'item_id' => 20]);
$GLOBALS['meta'][260]['iarf_notification_subject'] = 'Group share subject';
reset_deliveries();
($GLOBALS['hooks']['iarf_async_group_notification'][0])(260); drain_group_batches();
check(str_contains($GLOBALS['emails'][7]['content'], 'PRIVATE ORIGINAL') && !str_contains($GLOBALS['emails'][8]['content'], 'PRIVATE ORIGINAL'), 'Group worker renders each recipient independently.');
check($GLOBALS['emails'][7]['author_verb'] === 'shared:' && str_contains($GLOBALS['pushes'][7]['body'], 'PRIVATE ORIGINAL'), 'Group share email and push use the correct action and original preview.');
check($GLOBALS['emails'][7]['subject'] === 'Group share subject', 'Group activity email uses the triggering activity subject override.');

// TR-52a: a group post and a meeting publication, each to a Polish
// and an English member, in their own languages with the same words.
$group_post = row(290, ['type' => 'activity_update', 'component' => 'groups', 'item_id' => 20, 'content' => 'Group post people wrote', 'user_id' => 9]);
$GLOBALS['group_members_override'] = [7, 12, 8];
$GLOBALS['test_locales'] = [7 => 'pl_PL', 12 => 'pl_PL', 8 => 'en_US'];
$GLOBALS['__counts'] = [];
reset_deliveries();
($GLOBALS['hooks']['iarf_async_group_notification'][0])(290); drain_group_batches();
check(str_contains($GLOBALS['emails'][7]['subject'], '[pl]New post in “Test group”'), 'TR-52a group: Polish subject is built in Polish, got ' . json_encode($GLOBALS['emails'][7]['subject'] ?? null) . '.');
check(str_contains($GLOBALS['emails'][7]['subject'], '[pl]') && !str_contains($GLOBALS['emails'][8]['subject'], '[pl]'), 'TR-52a group: only the Polish recipient subject is marked Polish.');
check($GLOBALS['emails'][8]['subject'] === 'New post in “Test group”', 'TR-52a group: English subject unchanged, got ' . json_encode($GLOBALS['emails'][8]['subject'] ?? null) . '.');
check(str_contains($GLOBALS['emails'][7]['content'], 'Group post people wrote') && str_contains($GLOBALS['emails'][8]['content'], 'Group post people wrote'), 'TR-52a group: the post words are the same for everyone.');
check(($GLOBALS['__counts']['New post in “%s”'] ?? 0) === 2, 'TR-52a group: the subject sentence is written once per language, not per recipient, got ' . json_encode($GLOBALS['__counts']['New post in “%s”'] ?? 0) . '.');
check(($GLOBALS['emails'][7]['reply_audience'] ?? null) === ['activity_id' => 290, 'author_id' => 9, 'author_name' => bp_core_get_user_displayname(9)] && ($GLOBALS['emails'][8]['reply_audience'] ?? null) === $GLOBALS['emails'][7]['reply_audience'], 'Group post email says who reads an email reply: the group of the post, with a private message to its author.');
$GLOBALS['group_members_override'] = null;
check(str_contains($GLOBALS['pushes'][7]['title'], '[pl]') && !str_contains($GLOBALS['pushes'][8]['title'], '[pl]'), 'TR-52a group: push titles share the mail switch.');
check('en_US' === $GLOBALS['test_locale'] && [] === $GLOBALS['test_locale_stack'], 'TR-52a group: the locale is restored after the fan-out.');

$meeting_post = row(291, ['type' => 'new_group_meeting', 'component' => 'groups', 'item_id' => 20, 'content' => 'Meeting announcement people wrote', 'user_id' => 9, 'action' => 'Created a meeting: Planning']);
$GLOBALS['meta'][291]['iarf_meeting_id'] = 55;
reset_deliveries();
($GLOBALS['hooks']['iarf_async_group_notification'][0])(291); drain_group_batches();
check(isset($GLOBALS['emails'][7], $GLOBALS['emails'][8]), 'TR-52a meeting: both members are mailed.');
check(($GLOBALS['emails'][7]['reply_audience']['activity_id'] ?? 0) === 291 && false === $GLOBALS['emails'][7]['show_reply_tip'], 'A meeting email hides the tip but still says who reads an email reply.');
check(str_contains($GLOBALS['emails'][7]['subject'], '[pl]') && str_contains($GLOBALS['emails'][7]['subject'], 'Planning'), 'TR-52a meeting: Polish subject keeps the meeting title, got ' . json_encode($GLOBALS['emails'][7]['subject'] ?? null) . '.');
check($GLOBALS['emails'][8]['subject'] === 'Meeting created: Planning - Test group', 'TR-52a meeting: English subject unchanged, got ' . json_encode($GLOBALS['emails'][8]['subject'] ?? null) . '.');
check(str_contains($GLOBALS['emails'][7]['content'], '[pl]Times in your local timezone') && str_contains($GLOBALS['emails'][7]['content'], 'Planning'), 'TR-52a meeting: the Polish meeting card is Polish with the same title.');
check('en_US' === $GLOBALS['test_locale'], 'TR-52a meeting: the locale is restored.');
$GLOBALS['test_locales'] = [];

// TR-52a: a like push is written in the liked author's language,
// even when the liking member writes in another.
$liked = row(295, ['type' => 'activity_update', 'component' => 'activity', 'user_id' => 9, 'content' => 'Liked post people wrote']);
$GLOBALS['test_locales'] = [9 => 'pl_PL'];
reset_deliveries();
($GLOBALS['hooks']['bp_activity_add_user_favorite'][0])(295, 5);
check(isset($GLOBALS['pushes'][9]) && str_contains($GLOBALS['pushes'][9]['title'], '[pl]New Like'), 'TR-52a like: the Polish author gets a Polish like push title, got ' . json_encode($GLOBALS['pushes'][9]['title'] ?? null) . '.');
check(str_contains($GLOBALS['pushes'][9]['body'] ?? '', '[pl]Member 5 liked your post: Liked post people wrote'), 'TR-52a like: the Polish like push body keeps the post words.');
check('en_US' === $GLOBALS['test_locale'] && [] === $GLOBALS['test_locale_stack'], 'TR-52a like: the locale is restored.');
$GLOBALS['test_locales'] = [];

$global_share = row(270, ['type' => 'activity_share', 'secondary_item_id' => 100]);
$GLOBALS['meta'][270]['iarf_theme_slug'] = 'education';
$GLOBALS['meta'][270]['iarf_notification_subject'] = 'Theme share subject';
reset_deliveries();
iarf_notify_theme_subscribers($global_share);
check(str_contains($GLOBALS['emails'][7]['content'], 'Original content') && $GLOBALS['emails'][7]['author_verb'] === 'shared:', 'Theme subscriber emails show the shared original.');
check($GLOBALS['emails'][7]['subject'] === 'Theme share subject', 'Theme subscriber email uses the activity subject override.');

// TR-52a: a Polish and an English theme subscriber of the same share
// each get their own language's subject and frame, with the same
// shared words, and the chrome is written once per language.
unset($GLOBALS['meta'][270]['iarf_notification_subject']);
$GLOBALS['test_locales'] = [7 => 'pl_PL', 12 => 'pl_PL', 8 => 'en_US'];
$GLOBALS['share_col_override'] = [7, 12, 8];
$GLOBALS['__counts'] = [];
reset_deliveries();
iarf_notify_theme_subscribers($global_share);
check(str_contains($GLOBALS['emails'][7]['subject'], '[pl]Shared post in Education by Member 9'), 'A Polish theme subscriber gets a Polish subject, got ' . json_encode($GLOBALS['emails'][7]['subject'] ?? null) . '.');
check($GLOBALS['emails'][8]['subject'] === 'Shared post in Education by Member 9', 'An English theme subscriber gets the English subject.');
check(str_contains($GLOBALS['emails'][7]['display_title'], '[pl]Shared post') && $GLOBALS['emails'][7]['button_text'] === '[pl]View Post' && $GLOBALS['emails'][7]['header_label'] === '[pl]Discussion', 'The Polish theme mail frame is Polish.');
check($GLOBALS['emails'][8]['button_text'] === 'View Post', 'The English theme mail button stays English.');
check(str_contains($GLOBALS['emails'][7]['content'], 'Original content') && str_contains($GLOBALS['emails'][12]['content'], 'Original content') && str_contains($GLOBALS['emails'][8]['content'], 'Original content'), 'Every theme subscriber gets the same shared words.');
check(str_contains($GLOBALS['pushes'][7]['title'], '[pl]Shared post') && $GLOBALS['pushes'][8]['title'] === 'Shared post in Education', 'Push titles share the mail subject builder and its locale.');
check(($GLOBALS['__counts']['View Post'] ?? 0) === 2, 'The button is written once per language, not per recipient.');
check(($GLOBALS['__counts']['Shared post in %s'] ?? 0) === 2, 'The theme title sentence is written once per language.');
check('en_US' === $GLOBALS['test_locale'] && [] === $GLOBALS['test_locale_stack'], 'The locale is restored after the theme fan-out.');
$GLOBALS['test_locales'] = [];
$GLOBALS['share_col_override'] = null;
reset_deliveries();
$GLOBALS['meta'][200]['iarf_theme_slug'] = 'education';
iarf_notify_theme_subscribers($share);
check($GLOBALS['emails'] === [] && $GLOBALS['pushes'] === [], 'Course shares do not send a duplicate global-theme notification.');

$digest = iarf_render_digest_activity_list([$share], 7);
check(str_contains($digest, 'Original content') && str_contains($digest, 'original.png'), 'Digests preview the original text and media.');
$private_digest = iarf_render_digest_activity_list([$private_share], 8);
check(!str_contains($private_digest, 'PRIVATE ORIGINAL') && !str_contains($private_digest, 'secret.pdf'), 'Digests do not disclose restricted original content or media.');
$course_notice = iarf_format_notification_manual('activity', 'new_course_update', 200, 9);
check(str_contains($course_notice['text'], 'shared to a course'), 'In-app course notices identify the share action.');
$author_notice = iarf_format_notification_manual('activity', 'post_shared', 200, 100);
check(str_contains($author_notice['text'], 'to a course') && !str_contains($author_notice['text'], 'profile'), 'Original-author notices distinguish course and profile destinations.');
$group_notice = iarf_format_notification_manual('activity', 'new_group_update', 260, 9);
check(str_contains($group_notice['text'], 'shared a post'), 'Group in-app notices do not label shares as new posts.');

$ordinary = row(280, ['content' => 'Ordinary course post', 'allowed' => [7, 8, 99]], 'course-1');
reset_deliveries();
(new IARF_LMS_Notification_Service())->notify_course_post(280, 1);
check($GLOBALS['emails'][7]['author_verb'] === 'posted:' && str_contains($GLOBALS['emails'][7]['content'], 'Ordinary course post'), 'Ordinary course posts retain existing content and action.');

$mentions = file_get_contents($inc . 'notifications/handlers-mentions.php');
$activity = file_get_contents($inc . 'notifications/handlers-activity.php');
$email = file_get_contents($inc . 'notifications/emails.php');
$write = file_get_contents($inc . 'services/activity/traits/trait-activity-write-operations.php');
check(str_contains($mentions, 'iarf_shared_post_notification_payload( $activity, $target_id )'), 'Mentions use recipient-scoped original content.');
check(str_contains($mentions, 'iarf_build_conversation_history_html( $history_with_dates( $target_id ), $target_id )') && str_contains($activity, 'iarf_build_conversation_history_html( $history_with_dates( $target_id ), $target_id )'), 'Mention and reply history use recipient-scoped rendering.');
check(str_contains($email, "'activity_share' === ( \$item['activity_type'] ?? '' )"), 'History only treats explicit activity entries as shares, not chat message IDs.');
check(str_contains($activity, 'iarf_shared_post_notification_payload( $share_activity, $share_target_id )') && str_contains($activity, 'iarf_activity_share_delivery_source_type( $share_activity )'), 'Author email worker uses the common renderer and delivery key.');
check(str_contains($mentions, 'iarf_notification_activity_email_subject'), 'Mention email worker applies the activity-local subject helper.');
check(str_contains($write, "'iarf_async_share_notification'"), 'Activity writes queue the author notification.');
check(get_current_user_id() === 99, 'All workers leave the original identity intact.');
// A new meeting's mail: the reply row for someone who may answer a dated meeting, in their language; none while a date poll is open.
require_once __DIR__ . '/fixtures/attendance-replies-stand-in.php';
IARF_Attendance_Replies::$may_answer = ['meeting:56:7' => true];
$dated_card = ['id' => 56, 'group_id' => 20, 'group_slug' => 'test-group', 'title' => 'Board', 'description' => '', 'announcement' => '', 'status' => 'scheduled', 'start_at' => '2027-01-15 12:30:00', 'timezone' => 'Europe/Warsaw', 'duration_minutes' => 60, 'scheduling_poll_id' => 0, 'zoom_join_url' => '', 'zoom_passcode' => '', 'gdrive_folder_id' => '', 'calendar_event_id' => 0, 'artifacts' => [], 'notification_audience' => 'group'];
$GLOBALS['cards'] = [56 => $dated_card, 57 => array_merge($dated_card, ['id' => 57, 'start_at' => null, 'scheduling_poll_id' => 9])];
$GLOBALS['test_locales'] = [7 => 'pl_PL', 8 => 'en_US'];
$GLOBALS['meta'][292]['iarf_meeting_id'] = 56;
row(292, ['type' => 'new_group_meeting', 'component' => 'groups', 'item_id' => 20, 'content' => 'Board meeting people wrote', 'user_id' => 9, 'action' => 'Created a meeting: Board']);
reset_deliveries();
$GLOBALS['reply_rows'] = [];
($GLOBALS['hooks']['iarf_async_group_notification'][0])(292); drain_group_batches();
check(isset($GLOBALS['emails'][7], $GLOBALS['emails'][8]), 'A dated meeting is mailed to both members.');
check('<p>[pl]Are you coming?</p>' === ($GLOBALS['emails'][7]['reply_html'] ?? null), 'A member who may answer a dated meeting gets its reply row in Polish, got ' . json_encode($GLOBALS['emails'][7]['reply_html'] ?? null) . '.');
check('' === ($GLOBALS['emails'][8]['reply_html'] ?? null), 'A member who may not answer the meeting gets no reply row.');
check([[56, 7, 'https://example.test/network/groups/test-group/meetings/56', 'pl_PL'], [56, 8, 'https://example.test/network/groups/test-group/meetings/56', 'en_US']] === $GLOBALS['reply_rows'], 'The row is asked for each member, with the meeting, its address and their locale, got ' . json_encode($GLOBALS['reply_rows']) . '.');

$GLOBALS['meta'][293]['iarf_meeting_id'] = 57;
row(293, ['type' => 'new_group_meeting', 'component' => 'groups', 'item_id' => 20, 'content' => 'Board poll people wrote', 'user_id' => 9, 'action' => 'Created a meeting: Board poll']);
reset_deliveries();
$GLOBALS['reply_rows'] = [];
($GLOBALS['hooks']['iarf_async_group_notification'][0])(293); drain_group_batches();
check(isset($GLOBALS['emails'][7]) && [] === $GLOBALS['reply_rows'] && '' === ($GLOBALS['emails'][7]['reply_html'] ?? null), 'While a date poll is open the meeting mail asks nobody.');
$GLOBALS['cards'] = [];
$GLOBALS['test_locales'] = [];
IARF_Attendance_Replies::$may_answer = [];

echo 'Shared-post notification tests passed (' . $GLOBALS['checks'] . " checks).\n";
