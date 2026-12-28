<?php
/** Exercise the real email enrichment and conversation-history renderers. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
$GLOBALS['viewer'] = 99;
$GLOBALS['rows'] = [
    10 => ['id' => 10, 'type' => 'activity_update', 'user_id' => 2, 'content' => '<strong>Original body</strong>', 'allowed' => [7, 99]],
    20 => ['id' => 20, 'type' => 'activity_share', 'user_id' => 3, 'secondary_item_id' => 10, 'content' => 'A sharing note'],
    30 => ['id' => 30, 'type' => 'activity_update', 'user_id' => 2, 'content' => '[free-library-activity-card id="42"]'],
    40 => ['id' => 40, 'type' => 'activity_share', 'user_id' => 3, 'secondary_item_id' => 30, 'content' => ''],
];
$GLOBALS['attachments'] = [10 => [
    ['url' => 'https://example.test/photo.png', 'type' => 'image/png', 'name' => 'Original photo', 'attachment_id' => 501],
    ['url' => 'https://example.test/document.pdf', 'type' => 'application/pdf', 'name' => 'Original document'],
]];
$GLOBALS['card_viewers'] = [];
$GLOBALS['checks'] = 0;
#[AllowDynamicProperties]
class BP_Activity_Activity {
    public int $id = 0;
    public function __construct(int $id) {
        foreach ($GLOBALS['rows'][$id] ?? [] as $key => $value) $this->{$key} = $value;
    }
}
function __($value, $domain = '') { return $value; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function esc_url($value) { return esc_html($value); }
function wpautop($value) { return trim($value) === '' ? '' : '<p>' . $value . '</p>'; }
function wp_strip_all_tags($value) { return strip_tags((string) $value); }
function strip_shortcodes($value) { return preg_replace('/\[[^\]]+\]/', '', (string) $value); }
function get_current_user_id() { return $GLOBALS['viewer']; }
function wp_set_current_user($id) { $GLOBALS['viewer'] = (int) $id; }
function bp_activity_get_meta($id, $key, $single = true) { return ''; }
function bp_core_get_user_displayname($id) { return 'Member ' . $id; }
function iarf_user_can_view_activity($activity, $id) {
    return !empty($activity->id) && (!isset($activity->allowed) || in_array((int) $id, $activity->allowed, true));
}
function iarf_get_activity_attachments($id) { return $GLOBALS['attachments'][$id] ?? []; }
function apply_filters($hook, $content, ...$args) {
    $GLOBALS['card_viewers'][] = get_current_user_id();
    return str_replace('[free-library-activity-card id="42"]', '<div><strong>Library card title</strong><p>Library card description</p></div>', $content);
}
function check(bool $condition, string $message) {
    ++$GLOBALS['checks'];
    if (!$condition) throw new RuntimeException($message);
}
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/emails.php';

$share = new BP_Activity_Activity(20);
$payload = iarf_shared_post_notification_payload($share, 7);
check(str_contains($payload['html'], 'A sharing note') && str_contains($payload['html'], '<strong>Original body</strong>'), 'Real email preserves commentary and original HTML.');
check(str_contains($payload['html'], "Member 2's original post:"), 'Real email attributes the original author.');
check(str_contains($payload['html'], 'Original document') && str_contains($payload['html'], 'document.pdf'), 'Real email includes original file links.');
check(str_contains($payload['html'], 'photo.png') && str_contains($payload['html'], 'data-iarf-attachment-id="501"'), 'Image galleries retain identities for the recipient-authorized media kernel.');
check($payload['text'] === 'Original body', 'Real text cleaner previews the original.');
$denied = iarf_shared_post_notification_payload($share, 8);
check(!str_contains($denied['html'], 'Original body') && !str_contains($denied['html'], 'document.pdf') && !str_contains($denied['html'], 'photo.png'), 'Real email never includes inaccessible original text, files or photos.');
check(str_contains($denied['html'], 'unavailable') && str_contains($denied['html'], 'A sharing note'), 'Denied originals retain the visible note and explain unavailability.');

$history_items = [['id' => 20, 'activity_type' => 'activity_share', 'name' => 'Member 3', 'content' => 'A sharing note', 'date' => '2026-09-05', 'is_root' => true]];
$history = iarf_build_conversation_history_html($history_items, 7);
check(str_contains($history, 'Original body') && str_contains($history, 'Original document'), 'Real reply/mention history includes original content and attachments.');
check(substr_count($history, 'Original document') === 1, 'History does not duplicate shared attachments.');
$private_history = iarf_build_conversation_history_html($history_items, 8);
check(!str_contains($private_history, 'Original body') && !str_contains($private_history, 'photo.png'), 'Real history respects each recipient independently.');
unset($history_items[0]['activity_type']);
check(!str_contains(iarf_build_conversation_history_html($history_items, 7), 'Original body'), 'Unmarked chat history never resolves unrelated activity IDs.');
check(!str_contains(iarf_build_conversation_history_html($history_items), 'Original body'), 'Existing history callers remain backward compatible.');

$card_payload = iarf_shared_post_notification_payload(new BP_Activity_Activity(40), 7);
check(str_contains($card_payload['html'], 'Library card title') && !str_contains($card_payload['html'], '[free-library-activity-card'), 'Real enrichment renders card-only originals.');
check($GLOBALS['card_viewers'] !== [] && array_unique($GLOBALS['card_viewers']) === [7], 'Rich card rendering occurs in the recipient context.');
check(get_current_user_id() === 99, 'Real email and history renderers restore the worker identity.');
echo 'Shared-post email rendering tests passed (' . $GLOBALS['checks'] . " checks).\n";
