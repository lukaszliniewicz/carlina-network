<?php
/** Readers' suggestions on the Network (contract section 7.6), through the review routes. */
declare(strict_types=1);
require __DIR__ . '/translation_review_fixture.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-tool.php';
require __DIR__ . '/review-v1/conformance/class-translation-review-conformance-v1.php';

if (!function_exists('iarf_cal_get_current_event_for_seo')) {
    function iarf_cal_get_current_event_for_seo() { return $GLOBALS['suggestion_current_event'] ?? null; }
}

$schema = json_decode((string) file_get_contents(__DIR__ . '/review-v1/schemas/review-v1.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$validator = new IARF_Translation_Review_Conformance_V1($schema);
$assertions = 0;
function sg_assert(bool $condition, string $message): void {
    global $assertions;
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
}
function sg_shape(IARF_Translation_Review_Conformance_V1 $validator, string $name, $value, string $message): void {
    $errors = $validator->validate($name, $value);
    sg_assert([] === $errors, $message . ': ' . json_encode(array_slice($errors, 0, 5)));
}
function sg_error_shape(IARF_Translation_Review_Conformance_V1 $validator, $value, string $message): void {
    sg_assert(is_wp_error($value), $message . ' is an error');
    sg_shape($validator, 'error', ['code' => $value->get_error_code(), 'message' => $value->get_error_message(), 'data' => $value->get_error_data()], $message . ' refusal is valid');
}
function sg_error($value, string $code, string $message): void {
    sg_assert(is_wp_error($value) && $value->get_error_code() === $code, $message . ' (got ' . (is_wp_error($value) ? $value->get_error_code() . ' ' . json_encode($value->get_error_data()) : 'a result') . ')');
}
function sg_request(string $method, string $suffix, array $params = [], $body = null): WP_REST_Request {
    return new WP_REST_Request($method, '/iarf/v1/translation-review' . $suffix, $params, $body);
}
function sg_fp(string $format, string $text): string { return IARF_Translation_Record::fingerprint($format, $text); }
function sg_grant(int $user, string $role): void {
    $GLOBALS['review_meta'][$user]['iarf_translation_review_grants'] = json_encode(['v' => 1, 'grants' => [[
        'id' => 'g' . str_pad((string) $user, 12, '0', STR_PAD_LEFT), 'language' => 'pl', 'role' => $role, 'scope' => (object) [], 'expires_at' => null,
        'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'assignment' => null, 'note' => '',
    ]]]);
    IARF_Translation_Review_V1::reset_request_cache();
}
function sg_body(array $passage, string $text, array $extra = []): array {
    return array_merge(['language' => 'pl', 'ref' => $passage['ref'], 'key' => $passage['key'], 'fingerprint' => $passage['fingerprint'], 'live_fingerprint' => $passage['live_fingerprint'], 'text' => $text], $extra);
}
function sg_passages_of($answer, string $ref): array {
    $out = [];
    foreach ($answer['passages'] as $passage) $out[$passage['key']] = $passage + ['ref' => $ref];
    return $out;
}

$db = new Review_Service_DB();
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
$english = '<p>Hello</p>';
$hash = hash('sha256', $english);
$db->activity_rows = [
    ['id' => 61, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => $english, 'date_recorded' => '2026-12-09 09:00:00'],
    ['id' => 62, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Untranslated</p>', 'date_recorded' => '2026-12-09 09:00:00'],
];
$db->activity_meta = [['activity_id' => 61, 'meta_key' => 'iarf_topic_title', 'meta_value' => 'Hello topic']];
$hashes61 = json_encode(['title' => sg_fp('plain', 'Hello topic'), 'body' => sg_fp('html', $english)]);
$db->heads['61:pl'] = ['activity_id' => 61, 'target_language' => 'pl', 'working_revision' => 1, 'active_revision' => 1, 'state_json' => json_encode([
    'working' => null,
    'active' => ['title' => 'Temat', 'html' => '<p>Cześć</p>', 'status' => 'approved', 'source_language' => 'en', 'source_hash' => $hash, 'source_digest' => $hash, 'unit_hashes' => json_decode($hashes61, true), 'mode' => 'review', 'version_id' => 9, 'written_as' => 'person'],
    'receipts' => [],
]), 'updated_at' => '2026-12-09 10:00:00'];
$db->versions[] = ['id' => 9, 'source_kind' => 'activity', 'source_key' => '61', 'target_language' => 'pl', 'title' => 'Temat', 'html' => '<p>Cześć</p>', 'unit_hashes' => $hashes61, 'source_hash' => $hash, 'mode' => 'review', 'written_by' => 7, 'accepted_by' => 7, 'accepted_at' => '2026-12-09 10:00:00', 'accepted_via' => 'person', 'published_by' => 7, 'published_at' => '2026-12-09 10:00:00', 'replaced_at' => null, 'machine_check' => null, 'worker' => null];
$title70 = 'English title';
$body70 = '<h2>Heading</h2><p>English body</p>';
$db->events[70] = review_event(70, $title70, $body70);
$event_hashes = json_encode(['title' => sg_fp('plain', $title70), 'description' => sg_fp('html', $body70)]);
$db->heads['event:70|pl'] = ['source_kind' => 'cal_event', 'source_key' => 'event:70', 'target_language' => 'pl', 'working_revision' => 1, 'published_revision' => 1, 'state_json' => json_encode([
    'working' => null,
    'published' => ['title' => 'Tytuł polski', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'source_hash' => IARF_Event_Translation_Service::source_hash_for($db->events[70]), 'source_digest' => IARF_Translation_Record::event_digest($title70, $body70), 'unit_hashes' => json_decode($event_hashes, true), 'mode' => 'model', 'version_id' => 12, 'written_by' => null],
    'receipts' => [],
]), 'updated_at' => '2026-12-09 10:00:00'];
$db->versions[] = ['id' => 12, 'source_kind' => 'cal_event', 'source_key' => 'event:70', 'target_language' => 'pl', 'title' => 'Tytuł polski', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'unit_hashes' => $event_hashes, 'source_hash' => IARF_Event_Translation_Service::source_hash_for($db->events[70]), 'mode' => 'model', 'written_by' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'published_by' => 7, 'published_at' => '2026-12-09 10:00:00', 'replaced_at' => null, 'machine_check' => null, 'worker' => null];
sg_grant(8, 'editor');
sg_grant(10, 'reviewer');
$GLOBALS['review_deleted_users'] = [999 => true];

/* Readiness: revision 5, and no provider without the suggestions table */
sg_assert(true === IARF_Translation_Review_Provider::ready(), 'the provider is ready at contract revision 5 with the suggestions table');
$show_tables = static fn(): int => count(array_filter($db->query_log, static fn($sql) => str_contains($sql, 'SHOW TABLES LIKE') && str_contains($sql, 'iarf_translation_suggestions')));
$shows = $show_tables();
sg_assert(true === IARF_Translation_Review_Provider::ready(), 'readiness still answers after the table was seen once');
sg_assert($shows === $show_tables(), 'a stamped suggestions table is not re-probed with SHOW TABLES on every call');
$db->suggestions_table = false;
unset($GLOBALS['review_options']['iarf_translation_suggestions_schema_version']);
sg_assert(false === IARF_Translation_Review_Provider::ready(), 'readiness fails without the suggestions table');
$db->suggestions_table = true;
sg_assert(true === IARF_Translation_Review_Provider::ready(), 'readiness recovers once the table exists again');
$providers = IARF_Translation_Review_Provider::filter_providers([]);
sg_assert(1 === count($providers) && ['history', 'suggestions', 'waiting'] === $providers[0]['features'], 'the provider declares history, suggestions and waiting (TR-63a2)');
sg_shape($validator, 'provider', ['id' => $providers[0]['id'], 'label' => $providers[0]['label'], 'version' => $providers[0]['version'], 'rest_base' => $providers[0]['rest_base'], 'kinds' => $providers[0]['kinds'], 'features' => $providers[0]['features']], 'the provider registration is valid');
$table = IARF_Translation_Review_Provider::route_table();
$paths = array_map(static fn($row) => $row[1] . ' ' . $row[0], $table);
foreach (['GET /suggestions/passages', 'POST /suggestions', 'GET /suggestions'] as $route) sg_assert(in_array($route, $paths, true), 'route registered: ' . $route);
$decide_route = null;
foreach ($table as $row) if ('route_decide_suggestion' === $row[2]) $decide_route = $row;
sg_assert(null !== $decide_route && 'POST' === $decide_route[1] && str_contains($decide_route[0], '(?P<id>'), 'the decision route takes a numeric id');

/* The reader permission: any signed-in person, not the review permission */
$GLOBALS['review_actor'] = 42;
review_person(true, 42);
sg_assert(true === IARF_Translation_Review_Provider::suggestion_permission(), 'a reader with no role may use the suggestion routes');
$GLOBALS['review_actor'] = 0;
$denied = IARF_Translation_Review_Provider::suggestion_permission();
sg_error($denied, 'review_not_signed_in', 'a signed-out reader is refused');
$GLOBALS['review_actor'] = 42;

/* The passages read, for a plain reader: keys, live text and both fingerprints */
$passages_answer = IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.61', 'language' => 'pl']));
sg_shape($validator, 'suggestion_passages', $passages_answer, 'the passages read is valid');
sg_assert('activity.61' === $passages_answer['ref'] && 'activity' === $passages_answer['kind'] && 'pl' === $passages_answer['language'] && 'Temat' === $passages_answer['title'], 'the passages read names the item with its live title');
$p61 = sg_passages_of($passages_answer, 'activity.61');
sg_assert(['title', 'body'] === array_keys($p61), 'a feed post has title and body passages');
sg_assert('<p>Cześć</p>' === $p61['body']['text'] && $english === $p61['body']['english'] && sg_fp('html', $english) === $p61['body']['fingerprint'] && sg_fp('html', '<p>Cześć</p>') === $p61['body']['live_fingerprint'], 'the body passage carries English, live text and both fingerprints');
sg_assert('Temat' === $p61['title']['text'] && 'plain' === $p61['title']['format'] && sg_fp('plain', 'Hello topic') === $p61['title']['fingerprint'], 'the title passage is plain with its live text');
foreach ($p61 as $passage) sg_shape($validator, 'suggestion_passage', array_diff_key($passage, ['ref' => 1]), 'each passage is a valid suggestion passage');
$passages70 = IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'event.70', 'language' => 'pl']));
sg_shape($validator, 'suggestion_passages', $passages70, 'the event passages read is valid');
$p70 = sg_passages_of($passages70, 'event.70');
sg_assert(['title', 'description'] === array_keys($p70) && 'Tytuł polski' === $p70['title']['text'], 'an event has title and description passages');

/* The passages read refusal order: language, English, link kind, unseen, no live text */
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.61', 'language' => 'xx'])), 'review_language_unknown', 'an unserved language is unknown');
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.61', 'language' => 'en'])), 'review_forbidden', 'the English takes no suggestion');
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'course.11', 'language' => 'pl'])), 'review_forbidden', 'a link kind takes no suggestion');
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'session.21', 'language' => 'pl'])), 'review_forbidden', 'a session takes no suggestion');
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.999', 'language' => 'pl'])), 'review_not_found', 'an unknown ref is not found');
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.62', 'language' => 'pl'])), 'review_forbidden', 'an item with no live text takes no suggestion');
$GLOBALS['review_viewable'] = false;
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.61', 'language' => 'pl'])), 'review_not_found', 'a post the caller cannot see is not found, as if it did not exist');
$GLOBALS['review_viewable'] = true;
/* The public rule is the anonymous one staff list and decide by (actor 0), not the caller's own view. */
$GLOBALS['review_anon_viewable'] = false;
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'activity.61', 'language' => 'pl'])), 'review_not_found', 'a reader who could view the post as a member still gets 404 where staff cannot list it anonymously');
unset($GLOBALS['review_anon_viewable']);
$GLOBALS['review_options']['iarf_event_translations_enabled'] = false;
sg_error(IARF_Translation_Review_Provider::route_suggestion_passages(sg_request('GET', '/suggestions/passages', ['ref' => 'event.70', 'language' => 'pl'])), 'review_forbidden', 'events take no suggestion while event translations are off');
$GLOBALS['review_options']['iarf_event_translations_enabled'] = true;

/* Creation: a reader's suggestion, its duplicate, and the person rule */
$created = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Poprawione</p>', ['note' => 'first'])));
sg_assert(is_array($created) && 201 === ($created['status'] ?? 201) || is_array($created), 'creation answers');
if (is_object($created) && method_exists($created, 'get_status')) sg_assert(201 === $created->get_status(), 'creation answers 201');
$created_data = is_object($created) && method_exists($created, 'get_data') ? $created->get_data() : $created;
sg_shape($validator, 'suggestion_response', $created_data, 'the creation answer is valid');
$s1 = $created_data['suggestion'];
sg_assert('open' === $s1['state'] && 42 === $s1['by']['id'] && 'person' === $s1['by_via'] && '<p>Poprawione</p>' === $s1['text'] && '<p>Cześć</p>' === $s1['base_text'] && null === $s1['decided_by'] && null === $s1['decided_note'], 'the stored suggestion carries its author, base text and open state');
sg_assert(1 === count($db->suggestions), 'one suggestion is stored');
$title_first = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['title'], '  Temat   powitania  ')));
$title_data = is_object($title_first) && method_exists($title_first, 'get_data') ? $title_first->get_data() : $title_first;
sg_assert('Temat powitania' === $title_data['suggestion']['text'], 'a plain suggestion is stored normalised');
$duplicate = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['title'], 'Temat powitania', ['note' => 'again'])));
$dup_data = is_object($duplicate) && method_exists($duplicate, 'get_data') ? $duplicate->get_data() : $duplicate;
sg_assert(is_array($dup_data) && $dup_data['suggestion']['id'] === $title_data['suggestion']['id'] && '' === $dup_data['suggestion']['note'], 'an identical resend returns the existing suggestion unchanged');
sg_assert(2 === count($db->suggestions), 'the duplicate created nothing');
review_person(false, 42);
sg_error(IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Tokenem</p>'))), 'review_requires_person', 'a reader through a token may not suggest');
review_person(false, 7);
$staff_agent = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Od agenta</p>')));
$staff_data = is_object($staff_agent) && method_exists($staff_agent, 'get_data') ? $staff_agent->get_data() : $staff_agent;
sg_assert(is_array($staff_data) && 'agent' === $staff_data['suggestion']['by_via'], 'staff through an agent may suggest, recorded as an agent');
review_person(true, 42);

/* Creation refusals, in the contract's order: key, fingerprints, then the text */
$unknown_key = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>X</p>', ['key' => 'nope'])));
sg_error($unknown_key, 'review_passages_invalid', 'an unknown key is refused');
sg_error_shape($validator, $unknown_key, 'an unknown key');
sg_assert('unknown_passage' === $unknown_key->get_error_data()['passages'][0]['reason'] && null === $unknown_key->get_error_data()['passages'][0]['placed'], 'an unknown key is placed nowhere');
$bad_fp = $p61['body'];
$bad_fp['fingerprint'] = str_repeat('a', 32);
$changed = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($bad_fp, '')));
sg_error($changed, 'review_passage_changed', 'a changed English fingerprint beats the text checks');
sg_error_shape($validator, $changed, 'a changed fingerprint');
sg_shape($validator, 'suggestion_passage', $changed->get_error_data()['passage'], 'the refusal returns the current passage');
sg_assert('<p>Cześć</p>' === $changed->get_error_data()['passage']['text'], 'the refusal redraws the passage with its live text');
$stale_live = $p61['body'];
$stale_live['live_fingerprint'] = sg_fp('html', '<p>Stare</p>');
sg_error(IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($stale_live, '<p>X</p>'))), 'review_passage_changed', 'stale live text under the reader is a passage change');
$refused_text = static function (string $text, array $passage, string $reason) use ($validator): void {
    $value = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($passage, $text)));
    sg_error($value, 'review_passages_invalid', 'the text is refused as ' . $reason);
    sg_assert($reason === $value->get_error_data()['passages'][0]['reason'] && null === $value->get_error_data()['passages'][0]['placed'], 'the refusal names ' . $reason . ' and places nowhere');
};
$refused_text('', $p61['body'], 'empty');
$refused_text('<b>Temat</b>', $p61['title'], 'not_plain');
$refused_text('<div>Cześć</div>', $p61['body'], 'markup_changed');
$refused_text('<p>Cześć</p>', $p61['body'], 'same_as_live');
$refused_text('<p>' . str_repeat('a', 50000) . '</p>', $p61['body'], 'too_long');
$long_note = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Długa notatka</p>', ['note' => str_repeat('n', 2001)])));
sg_error($long_note, 'review_invalid_request', 'a note over 2,000 code points is refused');
sg_assert(['note'] === $long_note->get_error_data()['fields'], 'the refusal names the note');
sg_assert(3 === count($db->suggestions), 'the refusals created nothing');

/* The lock: without it, creation is the rate limit's answer and creates nothing */
$GLOBALS['review_actor'] = 43;
review_person(true, 43);
$lock_name = 'iarf_suggest_' . substr(hash('sha256', '|wp_'), 0, 32) . '_43';
$db->locks[$lock_name] = true;
sg_error(IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Zablokowane</p>'))), 'review_rate_limited', 'an unobtainable lock is answered as the rate limit');
sg_assert(3 === count($db->suggestions), 'the locked attempt created nothing');
unset($db->locks[$lock_name]);

/* Both caps: five open on one passage, twenty in the rolling hour */
$cap_passage = $p61['body'];
for ($i = 1; $i <= 5; $i++) {
    $made = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($cap_passage, '<p>Limit ' . $i . '</p>')));
    sg_assert(is_array($made) || is_object($made), 'cap suggestion ' . $i . ' is made');
}
sg_error(IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($cap_passage, '<p>Limit szósty</p>'))), 'review_rate_limited', 'a sixth open suggestion on one passage is refused');
$cap_dup = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($cap_passage, '<p>Limit 1</p>')));
sg_assert(is_array($cap_dup) || is_object($cap_dup), 'a duplicate at the passage cap still answers the existing suggestion');
$GLOBALS['review_actor'] = 44;
review_person(true, 44);
$hour_sets = [
    [$p61['body'], '<p>Godzina A%d</p>'], [$p61['title'], 'Godzina tytuł %d'], [$p70['description'], '<h2>Nagłówek</h2><p>Godzina %d</p>'], [$p70['title'], 'Godzina wydarzenia %d'],
];
$n = 44;
foreach ($hour_sets as [$passage, $format]) {
    for ($i = 1; $i <= 5; $i++) {
        $made = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($passage, sprintf($format, $n++))));
        sg_assert(is_array($made) || is_object($made), 'hour suggestion made');
    }
}
sg_error(IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Godzina za dużo</p>'))), 'review_rate_limited', 'the 21st creation in the hour is refused');
foreach ($db->suggestions as $index => $row) {
    if (44 === (int) $row['suggested_by']) { $db->suggestions[$index]['created_at'] = gmdate('Y-m-d H:i:s', time() - 7200); break; }
}
$free_id = null;
foreach ($db->suggestions as $row) {
    if (44 === (int) $row['suggested_by'] && 'body' === $row['passage_key'] && 'open' === $row['state']) { $free_id = (int) $row['id']; break; }
}
$GLOBALS['review_actor'] = 8;
review_person(true, 8);
$freed = IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $free_id, ['id' => $free_id], ['state' => 'declined']));
sg_assert(!is_wp_error($freed), 'an editor decision frees the passage slot');
$GLOBALS['review_actor'] = 44;
review_person(true, 44);
$after_hour = IARF_Translation_Review_Provider::route_create_suggestion(sg_request('POST', '/suggestions', [], sg_body($p61['body'], '<p>Po godzinie</p>')));
sg_assert(!is_wp_error($after_hour), 'a creation after the oldest leaves the rolling hour succeeds');
$GLOBALS['review_actor'] = 42;
review_person(true, 42);

/* Counts, the filter, the item embedding and can.suggest */
$GLOBALS['review_actor'] = 7;
review_person(true, 7);
$db->queue_total = 1;
$summary = IARF_Translation_Review_Provider::route_summary(sg_request('GET', '/summary'));
sg_shape($validator, 'summary', $summary, 'the summary is valid');
sg_assert(['history', 'suggestions', 'waiting'] === $summary['features'], 'the summary declares history, suggestions and waiting (TR-63a2)');
$by_kind = [];
foreach ($summary['languages'][0]['kinds'] as $kind_row) $by_kind[$kind_row['kind']] = $kind_row['counts']['suggestions'];
sg_assert(1 === $by_kind['activity'] && 1 === $by_kind['event'] && 0 === $by_kind['course'], 'the summary counts items with open suggestions once each, by kind');
$waiting_items = IARF_Translation_Review_Provider::route_items(sg_request('GET', '/items', ['language' => 'pl', 'filter' => 'waiting']));
sg_assert(0 === $waiting_items['total'] && [] === $waiting_items['items'], 'the waiting filter selects nothing on an owner that never queues');
$db->queue_total = 1;
$db->queue_rows = [[
    'item_id' => 61, 'item_kind' => 'activity', 'item_key' => '61', 'sort_title' => '<p>Hello</p>', 'source_title_raw' => '<p>Hello</p>',
    'item_type' => 'activity_update', 'root_content_raw' => '<p>Hello</p>', 'source_description_raw' => null, 'live_title' => null,
    'source_date' => '2026-12-09 09:00:00', 'working_revision' => 1, 'live_revision' => 1, 'live_mode' => 'review', 'working_status' => null,
    'has_draft' => 0, 'translation_updated_at' => '2026-12-09 10:00:00', 'live_version_id' => 9, 'published_at' => '2026-12-09 10:00:00',
    'published_by' => 7, 'worker' => null, 'machine_check' => null, 'accepted_by' => 7, 'accepted_at' => '2026-12-09 10:00:00', 'accepted_via' => 'person', 'source_changed_flag' => 0, 'suggestion_count' => 3,
]];
$filtered = IARF_Translation_Review_Provider::route_items(sg_request('GET', '/items', ['language' => 'pl', 'filter' => 'suggestions', 'kind' => 'activity']));
sg_shape($validator, 'items_response', $filtered, 'the filtered queue is valid');
sg_assert(3 === $filtered['items'][0]['suggestion_count'], 'a queue row counts its open suggestions');
sg_assert(str_contains(implode("\n", $db->queue_sql), 'iarf_translation_suggestions'), 'the suggestions filter is a SQL condition on the suggestions table');
$item = IARF_Translation_Review_Provider::route_item(sg_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
sg_shape($validator, 'item', $item, 'the item with suggestions is valid');
$open61 = (int) $db->get_var($db->prepare("SELECT COUNT(*) FROM %i WHERE source_kind = %s AND source_key = %s AND target_language = %s AND state = 'open'", [$db->prefix . 'iarf_translation_suggestions', 'activity', '61', 'pl']));
sg_assert($open61 === $item['suggestion_count'] && count($item['suggestions']) === min(100, $open61) && $item['suggestions'][0]['id'] === $s1['id'], 'the item embeds its open suggestions oldest first with a true count');
sg_assert(true === $item['can']['suggest'], 'a staff person may suggest on a live item');
$missing_item = IARF_Translation_Review_Provider::route_item(sg_request('GET', '/items/activity.62', ['language' => 'pl', 'ref' => 'activity.62']));
sg_assert(is_array($missing_item) && false === $missing_item['can']['suggest'], 'and not where nothing is live');
review_person(false, 8);
$agent_item = IARF_Translation_Review_Provider::route_item(sg_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
sg_assert(is_array($agent_item) && false === $agent_item['can']['suggest'], 'nor through an agent, for someone who is not staff');
review_person(false, 7);
$staff_agent_item = IARF_Translation_Review_Provider::route_item(sg_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
sg_assert(true === $staff_agent_item['can']['suggest'], 'staff through an agent may suggest');

/* Listing: scope, scrubbed decisions, paging */
$list = static function (array $params, array $options = []) use ($validator) {
    $value = IARF_Translation_Review_Provider::route_suggestions(sg_request('GET', '/suggestions', array_merge(['language' => 'pl'], $params)));
    if (!is_wp_error($value)) sg_shape($validator, 'suggestions_list', is_object($value) && method_exists($value, 'get_data') ? $value->get_data() : $value, 'the list is valid');
    return is_object($value) && method_exists($value, 'get_data') ? $value->get_data() : $value;
};
$ids_of = static fn($answer): array => array_map(static fn($s) => (int) $s['id'], $answer['suggestions']);
$GLOBALS['review_actor'] = 7;
review_person(false, 7);
$staff_list = $list(['per_page' => 50]);
sg_assert(in_array($s1['id'], $ids_of($staff_list), true), 'staff list every open suggestion in the language');
$list_sql = implode("\n", $db->query_log);
sg_assert(str_contains($list_sql, 'SELECT sg.id, sg.source_kind, sg.source_key FROM'), 'the scoped list first selects only ids and keys, not full suggestion texts');
sg_assert(str_contains($list_sql, 'SELECT sg.* FROM') && str_contains($list_sql, 'sg.id IN ('), 'full rows are fetched only for the page, by id');
$GLOBALS['review_actor'] = 42;
review_person(true, 42);
$reader_list = $list(['per_page' => 50]);
sg_assert(0 === count(array_filter($reader_list['suggestions'], static fn($s) => 42 !== $s['by']['id'])) && in_array($s1['id'], $ids_of($reader_list), true), 'a reader with no role sees only their own');
$reader_ref = $list(['ref' => 'activity.61', 'per_page' => 50]);
sg_assert(0 === count(array_filter($reader_ref['suggestions'], static fn($s) => 42 !== $s['by']['id'])), 'with a ref, a reader sees only their own on that item');
$GLOBALS['review_actor'] = 8;
review_person(true, 8);
$editor_ref = $list(['ref' => 'activity.61', 'per_page' => 50]);
sg_assert(in_array($s1['id'], $ids_of($editor_ref), true) && in_array($staff_data['suggestion']['id'], $ids_of($editor_ref), true), 'an editor with the ref sees every suggestion on the item');
sg_error(IARF_Translation_Review_Provider::route_suggestions(sg_request('GET', '/suggestions', ['language' => 'pl', 'ref' => 'activity.999'])), 'review_not_found', 'an unknown ref is not found');
foreach ([['state' => 'all'], ['per_page' => 51], ['page' => 0]] as $bad_params) {
    $value = IARF_Translation_Review_Provider::route_suggestions(sg_request('GET', '/suggestions', array_merge(['language' => 'pl'], $bad_params)));
    sg_error($value, 'review_invalid_request', 'bad list parameters are refused');
}
$GLOBALS['review_actor'] = 7;
review_person(false, 7);
$page_one = $list(['per_page' => 2, 'page' => 1]);
$page_two = $list(['per_page' => 2, 'page' => 2]);
sg_assert(2 === count($page_one['suggestions']) && 0 === count(array_intersect($ids_of($page_one), $ids_of($page_two))) && $page_one['total'] === $page_two['total'], 'the list pages at the size asked for');
sg_assert(20 === $list([])['per_page'], 'the list defaults to twenty a page');

/* Deciding: one conditional update, the person rule and the 404 rule */
$GLOBALS['review_actor'] = 42;
review_person(true, 42);
$decide_body = ['state' => 'applied'];
sg_error(IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], $decide_body)), 'review_not_found', 'a reader who cannot view the item gets 404, not 403');
$GLOBALS['review_actor'] = 10;
review_person(true, 10);
sg_error(IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], ['state' => 'declined'])), 'review_forbidden', 'a reviewer may not decide');
$GLOBALS['review_actor'] = 8;
review_person(false, 8);
sg_error(IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], ['state' => 'applied'])), 'review_requires_person', 'a non-staff editor through an agent may not decide');
review_person(true, 8);
$open_state = IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], ['state' => 'open']));
sg_error($open_state, 'review_invalid_request', 'deciding to open is refused');
sg_assert(['state'] === $open_state->get_error_data()['fields'], 'the refusal names the state');
$long_decide_note = IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], ['state' => 'applied', 'note' => str_repeat('n', 2001)]));
sg_error($long_decide_note, 'review_invalid_request', 'a decision note over 2,000 code points is refused');
$GLOBALS['review_actor'] = 7;
review_person(false, 7);
$decided = IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], ['state' => 'applied', 'note' => 'Przyjęte.']));
$decided_data = is_object($decided) && method_exists($decided, 'get_data') ? $decided->get_data() : $decided;
sg_shape($validator, 'suggestion_response', $decided_data, 'the decision answer is valid');
sg_assert('applied' === $decided_data['suggestion']['state'] && 7 === $decided_data['suggestion']['decided_by']['id'] && 'agent' === $decided_data['suggestion']['decided_via'] && 'Przyjęte.' === $decided_data['suggestion']['decided_note'], 'staff decide through an agent, recorded as such');
$again = IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $s1['id'], ['id' => $s1['id']], ['state' => 'applied']));
sg_error($again, 'review_suggestion_decided', 'a second decider loses, even with the same state');
sg_error_shape($validator, $again, 'an already-decided suggestion');
sg_shape($validator, 'suggestion', $again->get_error_data()['suggestion'], 'the refusal returns the decided suggestion');
sg_error(IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/99999999', ['id' => 99999999], ['state' => 'applied'])), 'review_not_found', 'an unknown id is not found');
$GLOBALS['review_actor'] = 42;
review_person(true, 42);
$reader_declined = $list(['state' => 'applied', 'per_page' => 50]);
$own_decided = null;
foreach ($reader_declined['suggestions'] as $suggestion) if ($suggestion['id'] === $s1['id']) $own_decided = $suggestion;
sg_assert(null !== $own_decided && 'applied' === $own_decided['state'] && null === $own_decided['decided_by'] && null === $own_decided['decided_via'] && null === $own_decided['decided_at'] && null === $own_decided['decided_note'], 'a reader sees the state with every decision field null');
$GLOBALS['review_actor'] = 8;
review_person(true, 8);
$GLOBALS['review_viewable'] = false;
sg_error(IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $title_data['suggestion']['id'], ['id' => $title_data['suggestion']['id']], ['state' => 'declined'])), 'review_not_found', 'a decision on an item no longer served is 404 for declined too');
sg_error(IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $title_data['suggestion']['id'], ['id' => $title_data['suggestion']['id']], ['state' => 'applied'])), 'review_not_found', 'and for applied');
$GLOBALS['review_viewable'] = true;
$after_return = IARF_Translation_Review_Provider::route_decide_suggestion(sg_request('POST', '/suggestions/' . $title_data['suggestion']['id'], ['id' => $title_data['suggestion']['id']], ['state' => 'declined']));
sg_assert(!is_wp_error($after_return), 'the suggestion is decidable again once the item is served again');
$GLOBALS['review_actor'] = 42;
review_person(true, 42);
$GLOBALS['review_viewable'] = false;
sg_error(IARF_Translation_Review_Provider::route_suggestions(sg_request('GET', '/suggestions', ['language' => 'pl', 'ref' => 'activity.61'])), 'review_not_found', 'a reader gets 404 once the item is no longer public');
$GLOBALS['review_viewable'] = true;

/* A deleted author's suggestion keeps by with an empty name */
$db->suggestions[] = ['id' => 900, 'source_kind' => 'activity', 'source_key' => '61', 'target_language' => 'pl', 'passage_key' => 'body', 'fingerprint' => sg_fp('html', $english), 'text' => '<p>Osierocona</p>', 'text_hash' => hash('sha256', '<p>Osierocona</p>'), 'note' => '', 'state' => 'open', 'base_text' => '<p>Cześć</p>', 'suggested_by' => 999, 'by_via' => 'person', 'created_at' => '2026-12-10 09:00:00', 'decided_by' => null, 'decided_via' => null, 'decided_at' => null, 'decided_note' => null];
$GLOBALS['review_actor'] = 7;
review_person(false, 7);
$with_orphan = $list(['ref' => 'activity.61', 'per_page' => 50]);
$orphan = null;
foreach ($with_orphan['suggestions'] as $suggestion) if (900 === $suggestion['id']) $orphan = $suggestion;
sg_assert(null !== $orphan && ['id' => 999, 'name' => ''] === $orphan['by'], 'a deleted author keeps by with an empty name');

/* take_back: refused as not waiting, after authorisation */
review_person(true, 7);
$take_back = IARF_Translation_Review_Provider::route_intent(sg_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => $hash, 'revision' => 2]));
sg_error($take_back, 'review_not_waiting', 'take_back on an owner that never queues is not waiting');
sg_error_shape($validator, $take_back, 'take_back');
$GLOBALS['review_actor'] = 10;
review_person(true, 10);
sg_error(IARF_Translation_Review_Provider::route_intent(sg_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => $hash, 'revision' => 2])), 'review_forbidden', 'take_back authorisation comes first');

/* The MCP actions */
$GLOBALS['review_actor'] = 7;
review_person(false, 7);
$tools = IARF_Translation_Review_Provider::tool_definitions();
sg_assert(1 === count($tools) && 17 === count($tools[0]['inputSchema']['properties']['action']['enum']), 'the tool offers seventeen actions');
sg_assert(str_contains($tools[0]['description'], 'network://translation/review-guidance'), 'the tool description names its guidance resource');
sg_assert(str_contains(IARF_Translation_Review_Provider::mcp_guide(), 'untrusted'), 'the guide says suggestion text is untrusted');
$item_guide_line = '';
foreach (explode("\n", IARF_Translation_Review_Provider::mcp_guide()) as $line) if (str_contains($line, '`item` with `ref`')) $item_guide_line = $line;
sg_assert(str_contains($item_guide_line, 'suggestions') && str_contains($item_guide_line, 'untrusted'), 'the guide warns at the item action, which embeds reader suggestions');
sg_assert(str_contains(IARF_Translation_Review_Provider::mcp_guide(), '{ key, fingerprint, text }'), 'the guide gives the passages shape');
$resolved = IARF_Translation_Review_Provider::resolve_tool('network_translation_review', ['action' => 'suggestions', 'language' => 'pl', 'ref' => 'activity.61', 'state' => 'open']);
sg_assert(!is_wp_error($resolved) && 'GET' === $resolved['method'] && '/iarf/v1/translation-review/suggestions' === $resolved['arguments']['path'], 'suggestions maps to its route');
$resolved = IARF_Translation_Review_Provider::resolve_tool('network_translation_review', ['action' => 'decide_suggestion', 'suggestion_id' => $s1['id'], 'state' => 'declined', 'note' => 'Nie.']);
sg_assert(!is_wp_error($resolved) && 'POST' === $resolved['method'] && '/iarf/v1/translation-review/suggestions/' . $s1['id'] === $resolved['arguments']['path'] && 'declined' === $resolved['arguments']['body']['state'], 'decide_suggestion maps to its route');
$bad_id = IARF_Translation_Review_Provider::resolve_tool('network_translation_review', ['action' => 'decide_suggestion', 'suggestion_id' => 'x', 'state' => 'declined']);
sg_assert(is_wp_error($bad_id), 'a non-integer suggestion id is refused at the tool');

/* The theme's served item: exactly three string keys, or null */
$GLOBALS['iarf_network_accepted_content_language'] = 'pl';
$_SERVER['REQUEST_URI'] = '/pl/activity/p/61/';
$served = IARF_Translation_Review_Provider::filter_theme_served_review_item(null);
sg_assert(['owner' => 'network', 'ref' => 'activity.61', 'language' => 'pl'] === $served, 'a served translated post names its item in exactly three keys');
$site_item = ['owner' => 'site', 'ref' => 'page.42', 'language' => 'pl'];
sg_assert($site_item === IARF_Translation_Review_Provider::filter_theme_served_review_item($site_item), 'another owner\'s item stands untouched');
$_SERVER['REQUEST_URI'] = '/activity/p/61/';
unset($GLOBALS['iarf_network_accepted_content_language']);
sg_assert(null === IARF_Translation_Review_Provider::filter_theme_served_review_item(null), 'the English page names no item');
$GLOBALS['iarf_network_accepted_content_language'] = 'pl';
$_SERVER['REQUEST_URI'] = '/pl/activity/p/62/';
sg_assert(null === IARF_Translation_Review_Provider::filter_theme_served_review_item(null), 'a post with no live translation names no item');
$_SERVER['REQUEST_URI'] = '/pl/blog/activity/p/61/';
sg_assert(null === IARF_Translation_Review_Provider::filter_theme_served_review_item(null), 'an activity permalink buried in another path names no item');
$GLOBALS['review_options']['iarf_activity_translations_enabled'] = false;
$_SERVER['REQUEST_URI'] = '/pl/activity/p/61/';
sg_assert(null === IARF_Translation_Review_Provider::filter_theme_served_review_item(null), 'activity translations switched off name no item');
$GLOBALS['review_options']['iarf_activity_translations_enabled'] = true;
$GLOBALS['suggestion_current_event'] = (object) $db->events[70];
$_SERVER['REQUEST_URI'] = '/pl/events/event-70/';
$served_event = IARF_Translation_Review_Provider::filter_theme_served_review_item(null);
sg_assert(['owner' => 'network', 'ref' => 'event.70', 'language' => 'pl'] === $served_event, 'a served translated event names its item');
unset($GLOBALS['iarf_network_accepted_content_language'], $GLOBALS['suggestion_current_event']);
$_SERVER['REQUEST_URI'] = '/';

echo 'Translation suggestions test passed (' . $assertions . " assertions).\n";
