<?php
/** Exercise the actual reply worker, with transport/WordPress boundaries mocked. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['checks'] = 0;
#[AllowDynamicProperties]
class BP_Activity_Activity {
    public int $id = 0;
    public function __construct(int $id) { foreach ($GLOBALS['rows'][$id] ?? [] as $key => $value) $this->{$key} = $value; }
}
class ReplyTestDatabase {
    public string $prefix = 'wp_';
    public function update(...$args) { return 1; }
}
$GLOBALS['wpdb'] = new ReplyTestDatabase();
function add_action(...$args) {}
function add_filter(...$args) {}
$GLOBALS['test_locale'] = 'en_US';
$GLOBALS['test_locale_stack'] = [];
$GLOBALS['test_locales'] = [];
$GLOBALS['__counts'] = [];
function __($text, $domain = '') {
    $GLOBALS['__counts'][$text] = ($GLOBALS['__counts'][$text] ?? 0) + 1;
    $prefixes = ['pl_PL' => '[pl]', 'en_US' => ''];
    return ($prefixes[$GLOBALS['test_locale']] ?? '') . $text;
}
function get_locale() { return $GLOBALS['test_locale']; }
function switch_to_locale($locale) { $GLOBALS['test_locale_stack'][] = $GLOBALS['test_locale']; $GLOBALS['test_locale'] = (string) $locale; return true; }
function restore_previous_locale() { $previous = array_pop($GLOBALS['test_locale_stack']); if (is_string($previous)) $GLOBALS['test_locale'] = $previous; }
function get_user_meta($id, $key, $single = true) { return $key === 'locale' ? ($GLOBALS['test_locales'][(int) $id] ?? '') : ''; }
function do_action(...$args) {}
function wp_cache_delete(...$args) {}
function bp_activity_reset_cache_incrementor() {}
function bp_activity_get_meta($id, $key, $single = true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function bp_activity_update_meta($id, $key, $value) { $GLOBALS['meta'][$id][$key] = $value; return true; }
function buddypress() { return (object) ['activity' => (object) ['table_name' => 'wp_bp_activity']]; }
function bp_core_current_time() { return '2026-09-14 10:00:00'; }
function current_time(...$args) { return bp_core_current_time(); }
function bp_core_get_user_displayname($id) { return 'Member ' . $id; }
function groups_get_group($args) { return (object) ['id' => $args['group_id'], 'name' => 'Test group']; }
function groups_get_groupmeta(...$args) { return []; }
function groups_get_group_members($args) { return ['members' => array_map(fn($id) => (object) ['id' => $id], [8, 9, 10, 11, 12])]; }
// The worker reads the thread in the approval guard's signed-out scope (member-view.php).
class IARF_Activity_Approval_Guard {
    public static function as_signed_out_reader(callable $callback) {
        $GLOBALS['signed_out'] = true;
        try { return $callback(); } finally { $GLOBALS['signed_out'] = false; }
    }
}
function bp_activity_get($args) {
    $GLOBALS['history_read_signed_out'] = !empty($GLOBALS['signed_out']);
    return ['activities' => array_map(fn($id) => new BP_Activity_Activity($id), array_keys($GLOBALS['rows']))];
}
function iarf_activity_owner_is_visible(int $owner, int $viewer) { return !in_array($owner, $GLOBALS['hidden_owners'], true); }
function get_option($key, $default = false) { return ['date_format' => 'Y-m-d', 'time_format' => 'H:i'][$key] ?? $default; }
function date_i18n($format, $timestamp) { return date($format, $timestamp); }
function home_url($path = '') { return 'https://example.test' . $path; }
function get_avatar_url($id) { return 'https://example.test/avatar/' . $id; }
function get_userdata($id) { return (object) ['ID' => $id, 'user_email' => 'member' . $id . '@example.test']; }
function wp_strip_all_tags($content) { return strip_tags((string) $content); }
function wp_trim_words($content, $limit, $more = '...') { return implode(' ', array_slice(explode(' ', strip_tags($content)), 0, $limit)); }
function iarf_clean_notification_snippet($content) { return strip_tags($content); }
function iarf_build_conversation_history_html($items, $recipient = null) { $GLOBALS['history_ids'] = array_column($items, 'id'); return '<p>History</p>'; }
function iarf_enrich_email_content($id, $content) { return $content; }
function iarf_generate_reply_to(...$args) { return 'reply@example.test'; }
function iarf_email_reply_audience( $activity, $author_id, $author_name ) { return [ 'activity_id' => (int) ( is_object( $activity ) ? $activity->id : $activity ), 'author_id' => (int) $author_id, 'author_name' => (string) $author_name ]; }
function iarf_notification_defer_until_activity_quiet(...$args) { return 'ready'; }
function iarf_notification_activity_is_suppressed($activity) { return 'none' === ($GLOBALS['meta'][$activity->id]['_iarf_notification_mode_requested'] ?? ''); }
function iarf_notification_email_is_suppressed($activity_id, $occurrence_kind = '') { return !in_array( $occurrence_kind, [ 'meeting_republish', 'meeting_schedule' ], true ) && (bool) bp_activity_get_meta( $activity_id, '_iarf_suppress_email', true ); }
function iarf_notification_activity_course_readers($activity, array $user_ids) { return null; }
function iarf_notification_recipient_can_view_activity($id, $activity, $course_readers = null) { return !in_array($id, $GLOBALS['denied'], true); }
function iarf_notification_channel_is_enabled($id, $channel, $group = 0, $context = 'activity', $force = false) { return $force || !in_array("$id:$channel", $GLOBALS['disabled'], true); }
function iarf_notification_filter_audience_candidates($id, $targets, $force = false, $replace = true) {
    if ($force || $GLOBALS['audience'] === null) return $targets;
    return $GLOBALS['audience']['mode'] === 'only' ? $GLOBALS['audience']['ids'] : array_values(array_diff($targets, $GLOBALS['audience']['ids']));
}
function iarf_notification_deliver_once($source, $id, $user, $channel, $callback) {
    $key = "$source:$id:$user:$channel";
    if (isset($GLOBALS['ledger'][$key])) return true;
    $ok = $callback();
    if ($ok !== false) $GLOBALS['ledger'][$key] = true;
    return $ok !== false;
}
function iarf_send_notification_email($args) { $GLOBALS['emails'][] = $args; return true; }
function iarf_send_web_push($user, $args) { $GLOBALS['pushes'][] = $user; return true; }
function bp_notifications_add_notification($args) { $GLOBALS['in_app'][] = $args; return 1; }
function iarf_notification_schedule_retry(...$args) { throw new RuntimeException('Unexpected delivery failure.'); }
function iarf_notification_activity_email_subject($activity_id, $fallback) {
    $subject = $GLOBALS['meta'][(int) $activity_id]['iarf_notification_subject'] ?? '';
    return is_string($subject) && $subject !== '' ? $subject : $fallback;
}
function check(bool $ok, string $message): void { ++$GLOBALS['checks']; if (!$ok) throw new RuntimeException($message); }
function recipients(): array { $ids = array_column(array_column($GLOBALS['emails'], 'target_user'), 'ID'); sort($ids); return $ids; }
function fixture(string $scope, int $parent = 100, int $actor = 10): void {
    foreach (['emails', 'pushes', 'in_app', 'ledger', 'disabled', 'denied', 'meta', 'rows', 'hidden_owners', 'history_ids'] as $key) $GLOBALS[$key] = [];
    $GLOBALS['history_read_signed_out'] = null;
    $GLOBALS['audience'] = null;
    $base = ['content' => '<p>Discussion text</p>', 'date_recorded' => '2026-09-14 09:00:00', 'component' => 'activity', 'secondary_item_id' => 0];
    $GLOBALS['rows'][100] = array_merge($base, ['id' => 100, 'type' => 'activity_update', 'user_id' => 8, 'item_id' => $scope === 'group' ? 7 : 0, 'component' => $scope === 'group' ? 'groups' : 'activity']);
    $GLOBALS['rows'][101] = array_merge($base, ['id' => 101, 'type' => 'activity_comment', 'user_id' => 9, 'item_id' => 100, 'secondary_item_id' => 100]);
    $GLOBALS['rows'][102] = array_merge($base, ['id' => 102, 'type' => 'activity_comment', 'user_id' => 11, 'item_id' => 100, 'secondary_item_id' => 101]);
    $GLOBALS['rows'][200] = array_merge($base, ['id' => 200, 'type' => 'activity_comment', 'user_id' => $actor, 'item_id' => 100, 'secondary_item_id' => $parent, 'date_recorded' => '2026-09-14 10:00:00']);
    $GLOBALS['meta'][100]['iarf_activity_subscribers'] = [11, 8, 8, 10];
    if ($scope === 'lms') $GLOBALS['meta'][100]['iarf_activity_tags'] = 'type:discussion,course-63';
}
$inc = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/';
require_once __DIR__ . '/fixtures/mail-reader-clock.php';
require $inc . 'handlers-activity.php';

foreach (['activity', 'group', 'lms'] as $scope) {
    foreach ([100 => [8, 11], 101 => [8, 9, 11], 102 => [8, 11]] as $parent => $expected) {
        fixture($scope, $parent);
        iarf_process_reply_notifications(200);
        check(recipients() === $expected, "$scope parent $parent: root author receives every reply without notify-all; unrelated participants are not added.");
        check(count(array_filter($GLOBALS['emails'], fn($email) => $email['target_user']->ID === 8)) === 1, "$scope parent $parent: root/subscriber overlap delivers once.");
        check(in_array(8, $GLOBALS['pushes'], true) && in_array(8, array_column($GLOBALS['in_app'], 'user_id'), true), "$scope parent $parent: author is eligible on all enabled channels.");
        check($GLOBALS['emails'][0]['link'] === 'https://example.test/network/activity/100/', 'Reply notification links to the root discussion.');
        check(($GLOBALS['emails'][0]['reply_audience']['activity_id'] ?? 0) === 100 && ($GLOBALS['emails'][0]['reply_audience']['author_id'] ?? 0) === 10, 'Reply email says who reads an email reply: the root thread, written to the commenter.');
        iarf_process_reply_notifications(200);
        check(recipients() === $expected, 'A repeated worker invocation must not duplicate deliveries.');
    }
}
fixture('activity', 101, 8);
iarf_process_reply_notifications(200);
check(!in_array(8, recipients(), true), 'An author must not be notified of their own reply.');
fixture('group', 101);
$GLOBALS['rows'][101]['user_id'] = 8;
iarf_process_reply_notifications(200);
check(recipients() === [8, 11], 'Root and immediate-parent author overlap delivers once.');
fixture('lms', 101);
$GLOBALS['disabled'] = ['8:email'];
iarf_process_reply_notifications(200);
check(!in_array(8, recipients(), true) && in_array(8, $GLOBALS['pushes'], true), 'Author eligibility must still honor a disabled email channel.');
fixture('lms', 101);
$GLOBALS['denied'] = [8];
iarf_process_reply_notifications(200);
check(!in_array(8, recipients(), true) && !in_array(8, $GLOBALS['pushes'], true), 'No longer authorized authors must not receive private content.');
foreach (['only', 'except'] as $mode) {
    fixture('activity', 101);
    $GLOBALS['audience'] = ['mode' => $mode, 'ids' => $mode === 'only' ? [9] : [8]];
    iarf_process_reply_notifications(200);
    check(!in_array(8, recipients(), true), 'Explicit selective notification audiences remain respected.');
}
fixture('group', 101);
$GLOBALS['meta'][200]['_iarf_notification_mode_requested'] = 'none';
iarf_process_reply_notifications(200);
check($GLOBALS['emails'] === [] && $GLOBALS['pushes'] === [] && $GLOBALS['in_app'] === [], 'Explicitly silent replies must not be sent.');
fixture('group', 101);
$GLOBALS['meta'][100]['_iarf_notification_mode_requested'] = 'none';
iarf_process_reply_notifications(200);
check(in_array(8, recipients(), true), 'A silently published root does not silence future normal replies.');
fixture('group', 101);
$GLOBALS['meta'][100]['_iarf_notify_all'] = 1;
iarf_process_reply_notifications(200);
check(recipients() === [8, 9, 11, 12], 'Notify-all expands the audience without duplicating the main author.');

// Subject metadata is persisted on the triggering reply and read by the
// worker at delivery time. Root metadata must not bleed into the reply.
fixture('group', 101);
iarf_process_reply_notifications(200);
$default_reply_subject = $GLOBALS['emails'][0]['subject'];
check(str_contains($default_reply_subject, 'Member 10 replied'), 'Replies without an override retain their generated subject.');

fixture('group', 101);
$GLOBALS['rows'][100]['type'] = 'new_group_meeting';
$GLOBALS['meta'][100]['iarf_notification_subject'] = 'Meeting root subject';
$GLOBALS['meta'][200]['iarf_notification_subject'] = 'Reply override ✓';
iarf_process_reply_notifications(200);
check(
    array_values(array_unique(array_column($GLOBALS['emails'], 'subject'))) === ['Reply override ✓'],
    'A reply override is used even when the root is a meeting and is read from the persisted reply metadata.'
);

fixture('group', 101);
$GLOBALS['meta'][100]['iarf_notification_subject'] = 'Root only subject';
iarf_process_reply_notifications(200);
check(
    ! in_array('Root only subject', array_column($GLOBALS['emails'], 'subject'), true)
    && str_contains($GLOBALS['emails'][0]['subject'], 'Member 10 replied'),
    'A root subject is not inherited by a reply without its own override.'
);

// The conversation history is what an approved member sees, whoever runs the queue: a pending or
// rejected author's reply goes, with the replies under it.
fixture('group', 100);
iarf_process_reply_notifications(200);
check($GLOBALS['history_read_signed_out'] === true, 'The history is read in the signed-out scope, not as whoever runs the job.');
check($GLOBALS['history_ids'] === [100, 101, 102, 200], 'With nobody hidden the history is complete.');
fixture('group', 100);
$GLOBALS['hidden_owners'] = [9];
iarf_process_reply_notifications(200);
check($GLOBALS['history_ids'] === [100, 200], 'A hidden author\'s reply and the reply under it are left out of the history.');
fixture('group', 101);
$GLOBALS['hidden_owners'] = [9];
iarf_process_reply_notifications(200);
check($GLOBALS['history_ids'] === [100], 'A new reply under a hidden reply is not quoted either.');

// TR-52a: two Polish recipients and one English recipient of the same
// reply each get their own language's subject and frame, with the
// same people's words, and the shared words are written once per
// language rather than once per recipient.
fixture('group', 101);
$GLOBALS['test_locales'] = [8 => 'pl_PL', 9 => 'pl_PL', 11 => 'en_US'];
$GLOBALS['__counts'] = [];
iarf_process_reply_notifications(200);
$by_recipient = [];
foreach ($GLOBALS['emails'] as $email) $by_recipient[$email['target_user']->ID] = $email;
check(isset($by_recipient[8], $by_recipient[9], $by_recipient[11]), 'TR-52a reply: all three recipients are mailed.');
check(str_contains($by_recipient[9]['subject'], '[pl]Member 10 replied to your comment'), 'TR-52a reply: the Polish parent author gets the Polish your-comment subject, got ' . json_encode($by_recipient[9]['subject']) . '.');
check(str_contains($by_recipient[8]['subject'], '[pl]Member 10 replied to Member 9’s comment'), 'TR-52a reply: the Polish root author gets the Polish other-comment subject, got ' . json_encode($by_recipient[8]['subject']) . '.');
check($by_recipient[11]['subject'] === 'Member 10 replied to Member 9’s comment “Discussion text” in the group “Test group”', 'TR-52a reply: the English subscriber gets the English subject, got ' . json_encode($by_recipient[11]['subject']) . '.');
check($by_recipient[9]['display_title'] === '[pl]New reply' && $by_recipient[9]['button_text'] === '[pl]Reply to Member 10' && $by_recipient[9]['author_verb'] === '[pl]replied:', 'TR-52a reply: the Polish frame words are Polish.');
check($by_recipient[11]['display_title'] === 'New reply' && $by_recipient[11]['button_text'] === 'Reply to Member 10', 'TR-52a reply: the English frame words stay English.');
check(str_contains($by_recipient[9]['content'], 'Discussion text') && str_contains($by_recipient[11]['content'], 'Discussion text'), 'TR-52a reply: the comment words are the same for everyone.');
check(($GLOBALS['__counts']['New reply'] ?? 0) === 2, 'TR-52a reply: the display title is written once per language, got ' . json_encode($GLOBALS['__counts']['New reply'] ?? 0) . '.');
check('en_US' === $GLOBALS['test_locale'] && [] === $GLOBALS['test_locale_stack'], 'TR-52a reply: the locale is restored after the fan-out.');
$GLOBALS['test_locales'] = [];
echo 'Reply author notification tests passed (' . $GLOBALS['checks'] . " checks).\n";
