<?php
/**
 * TR-32b: the feed's `suggestible` flag and the suggestion routes answer alike.
 * Both take their visibility rule from one helper
 * (IARF_Activity_Translation_Source::publicly_readable): a post an anonymous
 * visitor may read. The flag then needs an active translation, the route a live
 * one. Checked on a public post, a private-group post, a hidden post, a post
 * members see but visitors do not, and an untranslated post.
 */
declare(strict_types=1);
require __DIR__ . '/translation_review_fixture.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-projection.php';

if (!class_exists('WP_REST_Response', false)) {
    final class WP_REST_Response {
        private array $headers;
        public function __construct(private $data = null, private int $status = 200, array $headers = []) { $this->headers = $headers; }
        public function get_data() { return $this->data; }
        public function set_data($data): void { $this->data = $data; }
        public function get_status(): int { return $this->status; }
        public function get_headers(): array { return $this->headers; }
        public function set_headers(array $headers): void { $this->headers = $headers; }
        public function header(string $key, string $value): void { $this->headers[$key] = $value; }
    }
}

$failures = [];
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$failures, &$checks): void {
    $checks++;
    if (!$condition) $failures[] = $message;
};

$db = new Review_Service_DB();
$GLOBALS['wpdb'] = $db;
$GLOBALS['review_options'][IARF_Activity_Translation_Schema::SUGGESTIONS_STAMP_OPTION] = 1;
$fp = static fn(string $format, string $text): string => IARF_Translation_Record::fingerprint($format, $text);
$post = static fn(int $id, array $overrides = []): array => array_merge(['id' => $id, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Hello ' . $id . '</p>', 'date_recorded' => '2026-12-09 09:00:00'], $overrides);
$live = static function (int $id) use ($db, $fp): void {
    $english = '<p>Hello ' . $id . '</p>';
    $hash = hash('sha256', $english);
    // The guards a current translation carries, as the source computes them for a member.
    $unit = (new IARF_Activity_Translation_Source($db))->snapshots_with_errors([$id], 'en', 42)['units'][$id] ?? [];
    $db->heads[$id . ':pl'] = ['activity_id' => $id, 'target_language' => 'pl', 'working_revision' => 1, 'active_revision' => 1, 'state_json' => json_encode([
        'working' => null,
        'active' => ['html' => '<p>Cześć ' . $id . '</p>', 'status' => 'approved', 'source_language' => 'en', 'source_hash' => $hash, 'source_digest' => $hash, 'context_hash' => $unit['context_hash'] ?? null, 'binding_hash' => $unit['binding_hash'] ?? null, 'unit_hashes' => ['body' => $fp('html', $english)], 'mode' => 'review', 'version_id' => 900 + $id, 'written_as' => 'person'],
        'receipts' => [],
    ]), 'updated_at' => '2026-12-09 10:00:00'];
};
$cases = [
    61 => ['a public post with an active translation', $post(61), true],
    63 => ['a private-group post', $post(63, ['component' => 'groups', 'item_id' => 5, 'hide_sitewide' => 1]), true],
    64 => ['a post hidden from the feed', $post(64, ['hide_sitewide' => 1]), true],
    62 => ['an untranslated public post', $post(62), false],
];
$db->activity_rows = array_values(array_map(static fn($case) => $case[1], $cases));
foreach ($cases as $id => [, , $translated]) if ($translated) $live($id);

$GLOBALS['review_actor'] = 42;
review_person(true, 42);

/** The route's answer and the feed's flag, for every case at once. */
$compare = static function (string $when) use ($cases, $db, $assert): array {
    IARF_Translation_Review_Provider::reset_request_cache();
    $feed = array_map(static fn($id) => ['id' => $id, 'content' => ['rendered' => '<p>Hello ' . $id . '</p>']], array_keys($cases));
    $request = new WP_REST_Request('GET', '/buddypress/v1/activity', ['translation_language' => 'pl']);
    $projected = IARF_Activity_Translation_Projection::project(new WP_REST_Response($feed), null, $request, new IARF_Activity_Translation_Service($db));
    $flags = [];
    $states = [];
    foreach ($projected->get_data() as $node) {
        $flags[(int) $node['id']] = $node['content_translation']['suggestible'] ?? null;
        $states[(int) $node['id']] = $node['content_translation']['status'] ?? null;
    }
    $out = [];
    foreach ($cases as $id => [$what]) {
        $route = IARF_Translation_Review_Provider::route_suggestion_passages(new WP_REST_Request('GET', '/iarf/v1/translation-review/suggestions/passages', ['ref' => 'activity.' . $id, 'language' => 'pl']));
        $takes = !is_wp_error($route);
        $assert(is_bool($flags[$id] ?? null), "{$when}, {$what}: the feed carries the flag");
        $assert(($flags[$id] ?? null) === $takes, "{$when}, {$what}: flag " . json_encode($flags[$id] ?? null) . ' but route ' . ($takes ? 'takes suggestions' : $route->get_error_code()));
        $out[$id] = [$flags[$id] ?? null, $takes ? 'ok' : $route->get_error_code(), $states[$id] ?? null];
    }
    return $out;
};

$seen = $compare('as a visitor would see it');
$assert([true, 'ok', 'active'] === $seen[61], 'a public post with an active translation takes suggestions');
$assert([false, 'review_not_found'] === array_slice($seen[63], 0, 2), 'a private-group post: no flag, the route answers 404');
$assert([false, 'review_not_found'] === array_slice($seen[64], 0, 2), 'a hidden post: no flag, the route answers 404');
$assert([false, 'review_forbidden', 'unavailable'] === $seen[62], 'an untranslated post: no flag, the route answers 403');

// A post members may read but an anonymous visitor may not: the member sees the
// translation, and neither the flag nor the route offers suggestions on it.
$GLOBALS['review_anon_viewable'] = false;
$members = $compare('when visitors may not read it');
$assert([false, 'review_not_found', 'active'] === $members[61], 'a members-only post: the member reads the translation, with no flag, and the route answers 404');
unset($GLOBALS['review_anon_viewable']);

// Signed out, the feed never offers it (the routes refuse a visitor too).
$GLOBALS['review_actor'] = 0;
review_person(false, 0);
$feed = [['id' => 61, 'content' => ['rendered' => '<p>Hello 61</p>']]];
$projected = IARF_Activity_Translation_Projection::project(new WP_REST_Response($feed), null, new WP_REST_Request('GET', '/buddypress/v1/activity', ['translation_language' => 'pl']), new IARF_Activity_Translation_Service($db));
$assert(false === ($projected->get_data()[0]['content_translation']['suggestible'] ?? null), 'signed out: the flag is false');

if ($failures) {
    foreach ($failures as $failure) fwrite(STDERR, "FAIL: {$failure}\n");
    exit(1);
}
echo "Translation suggestible agreement test passed ({$checks} checks).\n";
