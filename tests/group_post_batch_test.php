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
function get_user_meta(...$args) {
    if (($args[1] ?? '') === 'iarf_theme_subscriptions') return $GLOBALS['follows'][(int) $args[0]] ?? '';
    return ($args[1] ?? '') === 'locale' ? ($GLOBALS['test_locales'][(int) $args[0]] ?? '') : [];
}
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
function groups_get_groupmeta(...$args) { return 'iarf_forum_themes' === $args[1] ? [['slug' => 'education', 'label' => 'Education & youth']] : []; }
function groups_get_group_members($args) { return ['members' => array_map(static fn($id) => (object) ['id' => $id], $GLOBALS['group_members_override'] ?? [7, 8])]; }
function iarf_user_can_view_activity($activity, $user) {
    return !empty($activity->id) && empty($activity->is_spam)
        && (!isset($activity->allowed) || in_array((int) $user, $activity->allowed, true));
}
function iarf_notification_course_readers($course_id, array $user_ids) { return null; }
function iarf_notification_activity_course_readers($activity, array $user_ids) { return null; }
function iarf_notification_recipient_can_view_activity($user, $activity, $course_readers = null) {
    if (($GLOBALS['die_on'] ?? 0) === (int) $user) { $GLOBALS['die_on'] = 0; throw new RuntimeException('The worker died part-way through the batch.'); }
    return iarf_user_can_view_activity($activity, $user);
}
function iarf_notification_activity_is_suppressed($activity) { return false; }
function iarf_notification_email_is_suppressed($activity_id, $occurrence_kind = '') { return !in_array( $occurrence_kind, [ 'meeting_republish', 'meeting_schedule' ], true ) && (bool) bp_activity_get_meta( $activity_id, '_iarf_suppress_email', true ); }
function iarf_notification_activity_is_force_notify_all($activity) { return false; }
function iarf_notification_filter_audience_candidates($id, $users, ...$args) { return $users; }
function iarf_notification_get_activity_audience($id) { return ['mode' => 'normal']; }
function iarf_notification_get_preferences($id) { return ['courses' => [], 'email_frequency' => 'immediate']; }
function iarf_notification_resolve_channel_preferences($id, $group = 0) { return ['email_frequency' => 'immediate']; }
function iarf_notification_channel_is_enabled(...$args) { return ! in_array($args[0], $GLOBALS['silent'] ?? [], true); }
function iarf_notification_channel_is_allowed($user, $channel) { return ! in_array([$user, $channel], $GLOBALS['forbidden'] ?? [], true); }
function iarf_notification_schedule_retry(...$args) { throw new RuntimeException('Unexpected delivery retry'); }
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
function iarf_send_notification_email($args) { $GLOBALS['email_calls'][] = (int) $args['target_user']->ID; $GLOBALS['emails'][$args['target_user']->ID] = $args; return true; }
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
function iarf_handle_mentions($activity) {
    foreach (($GLOBALS['mention_targets'][(int) $activity->id] ?? []) as $user) {
        iarf_notification_deliver_once('mention', (int) $activity->id, (int) $user, 'push', function () use ($user) {
            $GLOBALS['mention_sends'][] = (int) $user;
            return true;
        });
    }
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
require $inc . 'activity-share-core.php';
require $inc . 'lms/services/class-notification-service.php';
require $inc . 'notifications/handlers-activity.php';
require $inc . 'notifications/digests.php';
require $inc . 'notifications/core.php';

// ---- Group post fan-out, planned in batches (see the header of this file for what the stubs model) ----
// The scheduler stubs follow the delivery ledger's contract: a pending job with the same hook, arguments and group is
// not queued twice, a created job returns its id, and a job that starts is taken off the queue, as Action Scheduler does.
// The watchdog helpers are the real delivery.php functions in production; tests/chat_notification_queue_test.php runs them.
$GLOBALS['q_jobs'] = [];
$GLOBALS['email_calls'] = [];
$GLOBALS['retries'] = [];
$GLOBALS['die_on'] = 0;
function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
    if (!empty($GLOBALS['die_on_batch']) && count($args) === 4) throw new RuntimeException('The run died');
    foreach ($GLOBALS['q_jobs'] as $job) {
        if ($job['hook'] === $hook && $job['args'] === $args && $job['group'] === $group) return true;
    }
    $GLOBALS['q_jobs'][] = ['hook' => $hook, 'args' => $args, 'group' => $group, 'delay' => (int) $delay];
    return count($GLOBALS['q_jobs']);
}
function as_unschedule_action($hook, $args = [], $group = '') {
    foreach ($GLOBALS['q_jobs'] as $index => $job) {
        if ($job['hook'] === $hook && $job['args'] === $args && $job['group'] === $group) { unset($GLOBALS['q_jobs'][$index]); return 1; }
    }
    return 0;
}
function iarf_notification_batch_watchdog_start($hook, $args, $group = 'iarf-notifications') {
    $id = iarf_notification_schedule_action($hook, $args, 1200, $group);
    return is_int($id) && $id > 0;
}
function iarf_notification_batch_watchdog_stop($hook, $args, $group = 'iarf-notifications') {
    as_unschedule_action($hook, $args, $group);
}
/** Runs a queued job the way Action Scheduler does: the job leaves the queue, then its callback runs. */
function gp_run(array $args, bool $expect_death = false): void {
    foreach ($GLOBALS['q_jobs'] as $index => $job) {
        if ($job['hook'] === 'iarf_async_group_notification' && $job['args'] === $args) { unset($GLOBALS['q_jobs'][$index]); break; }
    }
    try {
        ($GLOBALS['hooks']['iarf_async_group_notification'][0])(...$args);
    } catch (RuntimeException $error) {
        if (!$expect_death) throw $error;
    }
}
function gp_pending(array $args): int {
    return count(array_filter($GLOBALS['q_jobs'], static fn($job) => $job['hook'] === 'iarf_async_group_notification' && $job['args'] === $args));
}
function gp_batch_args(int $id): array {
    return array_values(array_map(static fn($job) => $job['args'][3], array_filter($GLOBALS['q_jobs'], static fn($job) => $job['hook'] === 'iarf_async_group_notification' && count($job['args']) === 4 && $job['args'][0] === $id)));
}
function gp_sent(array $members): array {
    return array_values(array_intersect($GLOBALS['email_calls'], $members));
}

$GLOBALS['group_members_override'] = range(1, 120);
row(500, ['type' => 'activity_update', 'component' => 'groups', 'item_id' => 20, 'content' => 'A post for everyone', 'user_id' => 999]);
$batch_1 = range(1, 50);
$batch_2 = range(51, 100);
$batch_3 = range(101, 120);

// 1. The planning run sends nothing: it splits the 120 members into batches of at most fifty and queues each one.
gp_run([500, 0, []]);
check([] === $GLOBALS['email_calls'], 'the planning run sends nothing itself, got ' . count($GLOBALS['email_calls']) . ' mails');
$planned = array_values(array_map(static fn($job) => $job['args'], array_filter($GLOBALS['q_jobs'], static fn($job) => $job['hook'] === 'iarf_async_group_notification')));
check([[500, 0, [], $batch_1], [500, 0, [], $batch_2], [500, 0, [], $batch_3]] === $planned, 'the 120 members are planned as batches of 50, 50 and 20, got ' . json_encode(array_map('count', array_column(array_map(static fn($a) => ['n' => $a[3]], $planned), 'n'))));

// 2. A batch that runs to the end mails its members once and leaves no watchdog behind.
gp_run([500, 0, [], $batch_1]);
check($batch_1 === gp_sent($batch_1) && count($GLOBALS['email_calls']) === 50, 'batch one mails each of its 50 members once, got ' . count($GLOBALS['email_calls']));
check(0 === gp_pending([500, 0, [], $batch_1]), 'a finished batch leaves no watchdog queued');

// 3. A batch that dies part-way: the members before the death are mailed, the rest are still owed, and the batch's watchdog is queued.
$GLOBALS['die_on'] = 70;
gp_run([500, 0, [], $batch_2], true);
check(range(51, 69) === gp_sent($batch_2), 'the members before the death are mailed, got ' . json_encode(gp_sent($batch_2)));
check(1 === gp_pending([500, 0, [], $batch_2]), 'a batch that dies leaves its watchdog queued, got ' . gp_pending([500, 0, [], $batch_2]));
check([] === $GLOBALS['retries'], 'a dying batch schedules no delivery retry');

// 4. The watchdog takes the batch up: the members still owed are mailed, nobody is mailed twice, and nothing is left queued.
gp_run([500, 0, [], $batch_2]);
check($batch_2 === gp_sent($batch_2) && count(gp_sent($batch_2)) === 50, 'after the watchdog runs, each member of batch two is mailed exactly once, got ' . count(gp_sent($batch_2)));
check(0 === gp_pending([500, 0, [], $batch_2]), 'the watchdog is removed once the batch finishes');

// 5. The same batch run again mails nobody new.
$before = count($GLOBALS['email_calls']);
gp_run([500, 0, [], $batch_1]);
gp_run([500, 0, [], $batch_2]);
check($before === count($GLOBALS['email_calls']), 'a batch that runs twice mails nobody twice, got ' . (count($GLOBALS['email_calls']) - $before) . ' more');

// 6. The last batch completes the fan-out: every member once, and the author is not mailed.
gp_run([500, 0, [], $batch_3]);
$everyone = range(1, 120);
sort($GLOBALS['email_calls']);
check($everyone === $GLOBALS['email_calls'], 'every member is mailed exactly once, got ' . count($GLOBALS['email_calls']) . ' mails');
check([] === array_values(array_filter($GLOBALS['q_jobs'], static fn($job) => $job['hook'] === 'iarf_async_group_notification')), 'nothing is left queued after the fan-out');

// 7. The planning run handles the mentions, then queues the batches. A run that dies between the two leaves its own
// watchdog queued. The watchdog runs the planning again: the ledger holds the mentions already sent, the batches are
// queued, and the watchdog goes.
$GLOBALS['mention_targets'][510] = [ 901, 902 ];
$GLOBALS['mention_sends'] = [];
row(510, ['type' => 'activity_update', 'component' => 'groups', 'item_id' => 20, 'content' => 'A post with mentions', 'user_id' => 999]);
$mark = count($GLOBALS['email_calls']);
$GLOBALS['die_on_batch'] = true;
gp_run([510, 0, []], true);
$GLOBALS['die_on_batch'] = false;
check([901, 902] === $GLOBALS['mention_sends'], 'the mentions are sent before the batches are queued, got ' . json_encode($GLOBALS['mention_sends']));
check(0 === count(gp_batch_args(510)), 'no batch is queued before the death, got ' . count(gp_batch_args(510)));
check(1 === gp_pending([510, 0, []]), 'a planning run that dies leaves its own watchdog queued, got ' . gp_pending([510, 0, []]));
gp_run([510, 0, []]);
sort($GLOBALS['mention_sends']);
check([901, 902] === $GLOBALS['mention_sends'], 'each mention is sent once across both runs, got ' . json_encode($GLOBALS['mention_sends']));
check(3 === count(gp_batch_args(510)), 'the watchdog queues the three batches, got ' . count(gp_batch_args(510)));
check(0 === gp_pending([510, 0, []]), 'the planning watchdog goes once the batches are queued');
foreach (gp_batch_args(510) as $batch) {
    gp_run([510, 0, [], $batch]);
}
$mailed = array_count_values(array_slice($GLOBALS['email_calls'], $mark));
check(120 === count($mailed) && [1] === array_values(array_unique(array_values($mailed))), 'every member is mailed once after the watchdog, got ' . count($mailed) . ' members');

// 8. Whoever follows the post's theme in this group hears of it although the group is silent for them, unless they have
// switched the channel off for the whole site. Following the theme of the main feed is another matter.
$GLOBALS['silent'] = [1, 2, 4, 5];
$GLOBALS['forbidden'] = [[4, 'email']];
$GLOBALS['follows'] = [1 => ['group_20:education'], 3 => ['group_20:education'], 4 => ['group_20:education'], 5 => ['global:education', 'group_21:education']];
$GLOBALS['emails'] = $GLOBALS['pushes'] = [];
row(520, ['type' => 'activity_update', 'component' => 'groups', 'item_id' => 20, 'content' => 'A post in a theme', 'user_id' => 999]);
$GLOBALS['meta'][520]['iarf_theme_slug'] = 'education';
gp_run([520, 0, [], [1, 2, 3, 4, 5]]);
check([1, 3] === array_keys($GLOBALS['emails']), 'mail goes to the follower and to who gets all of the group\'s mail, got ' . json_encode(array_keys($GLOBALS['emails'])));
check([1, 3, 4] === array_keys($GLOBALS['pushes']), 'a follower without mail still gets the push, got ' . json_encode(array_keys($GLOBALS['pushes'])));
check(str_contains($GLOBALS['emails'][1]['content'], 'subscribed to the <strong>Education &amp; youth</strong> theme'), 'the footer says why the mail came, with the name of the theme');
check(!str_contains($GLOBALS['emails'][3]['content'], 'subscribed to the'), 'and says nothing where the mail would have come anyway');

echo "Group post batch test passed.\n";
