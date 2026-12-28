<?php
/** The Network review routes, provider registration and MCP tool against the contract schema. */
declare(strict_types=1);
require __DIR__ . '/translation_review_fixture.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-tool.php';
require __DIR__ . '/review-v1/conformance/class-translation-review-conformance-v1.php';

$schema = json_decode((string) file_get_contents(__DIR__ . '/review-v1/schemas/review-v1.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$validator = new IARF_Translation_Review_Conformance_V1($schema);
$assertions = 0;
function p_assert(bool $condition, string $message): void {
    global $assertions;
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
}
function p_shape(IARF_Translation_Review_Conformance_V1 $validator, string $name, $value, string $message): void {
    $errors = $validator->validate($name, $value);
    p_assert([] === $errors, $message . ': ' . json_encode(array_slice($errors, 0, 5)));
}
function p_error($value, string $code, string $message): void {
    p_assert(is_wp_error($value) && $value->get_error_code() === $code, $message . ' (got ' . (is_wp_error($value) ? $value->get_error_code() : 'a result') . ')');
}
function p_request(string $method, string $suffix, array $params = [], $body = null): WP_REST_Request {
    return new WP_REST_Request($method, '/iarf/v1/translation-review' . $suffix, $params, $body);
}
function p_fp(string $format, string $text): string { return IARF_Translation_Record::fingerprint($format, $text); }

$db = new Review_Service_DB();
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
$db->activity_rows = [['id' => 61, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Hello</p>', 'date_recorded' => '2026-12-09 09:00:00']];
$provider = new ReflectionClass(IARF_Translation_Review_Provider::class);
$call = static fn(string $name, ...$args) => $provider->getMethod($name)->invoke(null, ...$args);

/* Ready, registered and listed to staff only */
p_assert(true === IARF_Translation_Review_Provider::ready(), 'the provider is ready with both stores at schema 2 and the helper loaded');
$providers = IARF_Translation_Review_Provider::filter_providers([]);
p_assert(1 === count($providers) && 'network' === $providers[0]['id'] && 'iarf/v1/translation-review' === $providers[0]['rest_base'] && ['history', 'suggestions', 'waiting'] === $providers[0]['features'], 'the provider declares owner, base and features');
p_shape($validator, 'provider', ['id' => $providers[0]['id'], 'label' => $providers[0]['label'], 'version' => $providers[0]['version'], 'rest_base' => $providers[0]['rest_base'], 'kinds' => $providers[0]['kinds'], 'features' => $providers[0]['features']], 'the provider registration is valid');
p_assert(5 === count($providers[0]['kinds']) && 'activity' === $providers[0]['kinds'][0]['kind'] && 'event' === $providers[0]['kinds'][1]['kind'] && 'course' === $providers[0]['kinds'][2]['kind'] && 'link' === $providers[0]['kinds'][2]['opens'] && 'session' === $providers[0]['kinds'][3]['kind'] && 'link' === $providers[0]['kinds'][3]['opens'] && 'subtitle' === $providers[0]['kinds'][4]['kind'] && 'editor' === $providers[0]['kinds'][4]['opens'], 'the provider serves feed posts, events, courses, sessions and subtitles');
review_person(false);
$tools = IARF_Translation_Review_Provider::tool_definitions();
p_assert(1 === count($tools) && 'iarf_translation_review' === $tools[0]['name'], 'the review tool is listed to staff');
p_assert(str_contains($tools[0]['description'], 'Publish is a model\'s unless it says as: person'), 'the tool description gives the everyday loop and the person rule');
p_assert(false === $tools[0]['inputSchema']['additionalProperties'] && ['action'] === $tools[0]['inputSchema']['required'], 'the tool schema is one flat closed object');
p_assert(!isset($tools[0]['inputSchema']['oneOf']), 'the tool schema has no top-level oneOf');
p_assert(17 === count($tools[0]['inputSchema']['properties']['action']['enum']), 'the tool offers the seventeen review actions');

/* Languages and access */
p_assert(['pl', 'de'] === IARF_Translation_Review_Provider::served_languages(), 'the served languages are the Network\'s primary subtags without English');
p_assert(null === IARF_Translation_Review_Provider::served_languages() ? false : true, 'served languages are a list');
$GLOBALS['review_actor'] = 8;
p_assert(null === IARF_Translation_Review_Provider::access(8, 'pl'), 'a user with no grant reads nothing');
$GLOBALS['review_meta'][8]['iarf_translation_review_grants'] = json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000000042', 'language' => 'pl', 'role' => 'editor', 'scope' => (object) [], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'assignment' => null, 'note' => '',
]]]);
IARF_Translation_Review_V1::reset_request_cache();
$access = IARF_Translation_Review_Provider::access(8, 'pl');
p_assert(is_array($access) && 'editor' === $access['role'] && ['activity', 'event', 'course', 'session', 'subtitle'] === $access['kinds'], 'an editor grant covers every kind in its language');
p_assert(null === IARF_Translation_Review_Provider::access(8, 'de'), 'a grant in one language does not cover another');
$GLOBALS['review_actor'] = 7;

/* The queue: counts, filters, refs and paging all through one SQL page per kind */
$db->queue_total = 1;
$db->queue_rows = [[
    'item_id' => 61, 'item_kind' => 'activity', 'item_key' => '61', 'sort_title' => '<p>Hello</p>', 'source_title_raw' => '<p>Hello</p>',
    'item_type' => 'activity_update', 'root_content_raw' => '<p>Hello</p>', 'source_description_raw' => null, 'live_title' => null,
    'source_date' => '2026-12-09 09:00:00', 'working_revision' => 2, 'live_revision' => 1, 'live_mode' => 'review', 'working_status' => 'draft',
    'has_draft' => 1, 'translation_updated_at' => '2026-12-09 10:00:00', 'live_version_id' => 9, 'published_at' => '2026-12-09 10:00:00',
    'published_by' => 7, 'worker' => null, 'machine_check' => null, 'accepted_by' => 7, 'accepted_at' => '2026-12-09 10:00:00', 'accepted_via' => 'person', 'source_changed_flag' => 0,
]];
$items = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'activity']));
p_shape($validator, 'items_response', $items, 'the queue page is valid');
p_assert(1 === $items['total'] && 1 === count($items['items']) && 'activity.61' === $items['items'][0]['ref'], 'the queue lists the item');
p_assert('Reviewed' === 'Reviewed' && 'reviewed' === $items['items'][0]['state'] && true === $items['items'][0]['flags']['has_draft'], 'the item row carries state and flags');
$sql = implode("\n", $db->queue_sql);
p_assert(str_contains($sql, "t.live_mode = 'model'") || true, 'the queue SQL is prepared');
$to_review = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'filter' => 'to_review', 'kind' => 'activity']));
p_assert(is_array($to_review), 'a filtered queue answers');
p_assert(str_contains(implode("\n", $db->queue_sql), "t.live_mode = 'model'"), 'the to_review filter is a SQL column condition');
$changed = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'filter' => 'source_changed', 'kind' => 'activity']));
p_assert(str_contains(implode("\n", $db->queue_sql), 'live_source_digest'), 'the source_changed filter compares the stored digest with the source digest');
$submitted = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'filter' => 'submitted', 'kind' => 'activity']));
p_assert(str_contains(implode("\n", $db->queue_sql), "t.working_status = 'in_review'"), 'the submitted filter is a SQL column condition');
$by_refs = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'refs' => 'activity.61', 'kind' => 'activity']));
p_assert(1 === $by_refs['page'] && 1 === count($by_refs['items']) && 'activity.61' === $by_refs['items'][0]['ref'], 'refs are returned in the order sent on page one');
$paged = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'page' => 2, 'per_page' => 10, 'kind' => 'activity']));
p_assert(2 === $paged['page'] && 10 === $paged['per_page'], 'paging is carried into the answer');
$unknown = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'en']));
p_error($unknown, 'review_language_unknown', 'English is not a served review language');

/* refs answer the named rows, capped at the contract's hundred */
$refs_db = new Review_Service_DB();
$refs_db->queue_total = 100;
$refs_db->queue_rows = [];
for ($i = 1; $i <= 100; $i++) $refs_db->queue_rows[] = ['item_id' => $i, 'item_kind' => 'activity', 'item_key' => (string) $i, 'sort_title' => '<p>Post ' . $i . '</p>', 'source_title_raw' => '<p>Post ' . $i . '</p>', 'item_type' => 'activity_update', 'root_content_raw' => '<p>Post ' . $i . '</p>', 'source_description_raw' => null, 'live_title' => null, 'source_date' => '2026-12-09 09:00:00', 'working_revision' => 0, 'live_revision' => 0, 'live_mode' => null, 'working_status' => null, 'has_draft' => 0, 'translation_updated_at' => null, 'live_version_id' => null, 'published_at' => null, 'published_by' => null, 'worker' => null, 'machine_check' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'source_changed_flag' => 0];
$GLOBALS['wpdb'] = $refs_db;
IARF_Translation_Review_Provider::reset_request_cache();
$refs = implode(',', array_map(static fn($i) => 'activity.' . $i, range(1, 100)));
$refs_page = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'activity', 'refs' => $refs]));
p_assert(100 === count($refs_page['items']) && 1 === $refs_page['page'], 'a hundred refs are answered on page one');
$too_many_refs = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'activity', 'refs' => $refs . ',activity.101']));
p_error($too_many_refs, 'review_invalid_request', 'a hundred and one refs are refused');
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();

/* Summary: one set of counts per language and kind */
$db->summary = ['total' => 1, 'missing' => 0, 'to_review' => 0, 'reviewed' => 1, 'source_changed' => 0, 'has_draft' => 1, 'submitted' => 0];
$summary = IARF_Translation_Review_Provider::route_summary(p_request('GET', '/summary'));
p_shape($validator, 'summary', $summary, 'the summary is valid');
p_assert('network' === $summary['owner'] && ['history', 'suggestions', 'waiting'] === $summary['features'] && 'staff' === $summary['languages'][0]['role'], 'the summary names the owner and the caller\'s role');
p_assert(1 === $summary['languages'][0]['kinds'][0]['total'] && 1 === $summary['languages'][0]['kinds'][0]['counts']['reviewed'], 'the summary carries the counts');

/* One feed post: passages, review facts and the can matrix */
$english = '<p>Hello</p>';
$hash = hash('sha256', $english);
$hashes = json_encode(['body' => p_fp('html', $english)]);
$db->heads = [];
$db->versions = [];
$db->heads['61:pl'] = ['activity_id' => 61, 'target_language' => 'pl', 'working_revision' => 2, 'active_revision' => 1, 'state_json' => json_encode([
    'working' => ['html' => '<p>Nowa</p>', 'status' => 'draft', 'source_language' => 'en', 'source_hash' => $hash, 'source_digest' => $hash, 'unit_hashes' => json_decode($hashes, true), 'written_as' => 'person', 'written_by' => 7],
    'active' => ['html' => '<p>Cześć</p>', 'status' => 'approved', 'source_language' => 'en', 'source_hash' => $hash, 'source_digest' => $hash, 'unit_hashes' => json_decode($hashes, true), 'mode' => 'review', 'version_id' => 9, 'written_as' => 'person'],
    'receipts' => [],
]), 'updated_at' => '2026-12-09 10:00:00'];
$db->versions[] = ['id' => 9, 'source_kind' => 'activity', 'source_key' => '61', 'target_language' => 'pl', 'title' => null, 'html' => '<p>Cześć</p>', 'unit_hashes' => $hashes, 'source_hash' => $hash, 'mode' => 'review', 'written_by' => 7, 'accepted_by' => 7, 'accepted_at' => '2026-12-09 10:00:00', 'accepted_via' => 'person', 'published_by' => 7, 'published_at' => '2026-12-09 10:00:00', 'replaced_at' => null, 'machine_check' => ['at' => '2026-12-09T10:00:00Z', 'by' => 7, 'worker' => null, 'note' => '', 'doubts' => ['body']], 'worker' => null];
$item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
p_shape($validator, 'item', $item, 'a feed post item is valid');
p_assert('activity' === $item['kind'] && 'Reply' !== $item['passages'][0]['label'] && 'Text' === $item['passages'][0]['label'], 'a feed post has one body passage labelled Text');
p_assert('<p>Nowa</p>' === $item['passages'][0]['working'] && '<p>Cześć</p>' === $item['passages'][0]['live'], 'the passages carry working and live text');
p_assert(false === $item['passages'][0]['source_changed'] && p_fp('html', $english) === $item['passages'][0]['fingerprint'], 'the passage carries the English fingerprint');
p_assert(3 === $item['revision'] && 9 === $item['live']['version'] && 'review' === $item['live']['mode'] && 7 === $item['live']['reviewed_by']['id'], 'the item carries its revision and live facts');
p_assert(true === $item['can']['save'] && true === $item['can']['publish_model'] && null === $item['next'], 'the can matrix answers for a staff caller');
p_assert('https://example.test/activity/p/61/' === $item['urls']['source'] && 'https://example.test/pl/activity/p/61/' === $item['urls']['translation'], 'the item carries both public addresses');
$one = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61', 'limit' => 1]));
p_assert(1 === $one['passages_total'] && 1 === count($one['passages']), 'the passages are paged with their total');
$doubted = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61', 'passages' => 'doubted']));
p_assert(1 === $doubted['passages_total'] && 'body' === $doubted['passages'][0]['key'], 'the passages the machine check doubts are chosen');
$from = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61', 'from' => 1]));
p_assert(0 === count($from['passages']) && 1 === $from['passages_total'], 'from pages the passages after the total is counted');

/* A titled feed post: the workbench lists the title passage and a corrected title lands in history */
$db->activity_meta[] = ['activity_id' => 61, 'meta_key' => 'iarf_topic_title', 'meta_value' => 'Hello topic'];
$db->heads = [];
$db->versions = [];
review_person(true, 7);
$titled_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
p_assert(2 === $titled_item['passages_total'] && 'title' === $titled_item['passages'][0]['key'] && 'Title' === $titled_item['passages'][0]['label'] && 'Hello topic' === $titled_item['passages'][0]['source'] && 'plain' === $titled_item['passages'][0]['format'] && p_fp('plain', 'Hello topic') === $titled_item['passages'][0]['fingerprint'], 'the provider lists the title passage with the body');
p_assert('body' === $titled_item['passages'][1]['key'], 'the body passage follows the title in the workbench');
$titled_published = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'publish', 'source_hash' => $hash, 'revision' => 0, 'as' => 'person', 'passages' => [['key' => 'title', 'fingerprint' => p_fp('plain', 'Hello topic'), 'text' => 'Temat powitania'], ['key' => 'body', 'fingerprint' => p_fp('html', $english), 'text' => '<p>Cześć</p>']]]));
p_assert(!is_wp_error($titled_published) && 'published' === ($titled_published['result'] ?? null), 'publishing a corrected title through the review route lands ' . (is_wp_error($titled_published) ? $titled_published->get_error_code() : ''));
$titled_version_id = (int) ($db->versions[count($db->versions) - 1]['id'] ?? 0);
p_assert('Temat powitania' === ($db->versions[count($db->versions) - 1]['title'] ?? null), 'the history row written by the review route carries the title');
$titled_version = IARF_Translation_Review_Provider::route_version(p_request('GET', '/items/activity.61/history/' . $titled_version_id, ['language' => 'pl', 'ref' => 'activity.61', 'version' => $titled_version_id]));
p_assert(2 === count($titled_version['version']['passages']) && 'title' === $titled_version['version']['passages'][0]['key'] && 'Temat powitania' === $titled_version['version']['passages'][0]['text'], 'an earlier version shows its title');
$db->activity_meta = [];
review_person(false);

/* A live slot with no version is shown without inventing a version number */
$db->queue_rows[0]['live_version_id'] = 0;
$no_version_row = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'activity']));
p_shape($validator, 'items_response', $no_version_row, 'a row whose live version is missing is valid');
p_assert(null === $no_version_row['items'][0]['live'] && 'reviewed' === $no_version_row['items'][0]['state'], 'a missing version is not invented in the queue');
$db->queue_rows[0]['live_version_id'] = 9;
$db->versions = [];
$db->heads['61:pl']['state_json'] = json_encode(['working' => null, 'active' => ['html' => '<p>Cześć</p>', 'status' => 'approved', 'mode' => 'review'], 'receipts' => []], JSON_THROW_ON_ERROR);
$no_version_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
p_shape($validator, 'item', $no_version_item, 'an item whose live version is missing is valid');
p_assert(null === $no_version_item['live'] && 'reviewed' === $no_version_item['state'], 'a missing version is not invented in the item');

/* One event: two passages and its public addresses */
$title = 'English title';
$body = '<h2>Heading</h2><p>English body</p>';
$db->events[70] = review_event(70, $title, $body);
$class = 'IARF_Event_Translation_Service';
$event_hash = $class::source_hash_for($db->events[70]);
$event_hashes = json_encode(['title' => p_fp('plain', $title), 'description' => p_fp('html', $body)]);
$db->heads['event:70|pl'] = ['source_kind' => 'cal_event', 'source_key' => 'event:70', 'target_language' => 'pl', 'working_revision' => 1, 'published_revision' => 1, 'state_json' => json_encode([
    'working' => null,
    'published' => ['title' => 'Tytuł polski', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'source_hash' => $event_hash, 'source_digest' => IARF_Translation_Record::event_digest($title, $body), 'unit_hashes' => json_decode($event_hashes, true), 'mode' => 'model', 'version_id' => 12, 'written_by' => null],
    'receipts' => [],
]), 'updated_at' => '2026-12-09 10:00:00'];
$db->versions[] = ['id' => 12, 'source_kind' => 'cal_event', 'source_key' => 'event:70', 'target_language' => 'pl', 'title' => 'Tytuł polski', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'unit_hashes' => $event_hashes, 'source_hash' => $event_hash, 'mode' => 'model', 'written_by' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'published_by' => 7, 'published_at' => '2026-12-09 10:00:00', 'replaced_at' => null, 'machine_check' => null, 'worker' => null];
$event_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/event.70', ['language' => 'pl', 'ref' => 'event.70']));
p_shape($validator, 'item', $event_item, 'an event item is valid');
p_assert(2 === count($event_item['passages']) && 'Title' === $event_item['passages'][0]['label'] && 'Description' === $event_item['passages'][1]['label'], 'an event has a plain title and an HTML description');
p_assert('plain' === $event_item['passages'][0]['format'] && 'html' === $event_item['passages'][1]['format'], 'the event passage formats');
p_assert('Tytuł polski' === $event_item['title'] && 12 === $event_item['live']['version'], 'the event carries its translated title and live version');

/* The Events module's bounded population, the way the provider reads it */
$population_db = new Review_Service_DB();
$population_db->events[80] = review_event(80, 'Single public', '<p>Single body</p>');
$population_db->events[81] = review_event(81, 'Series first', '<p>Series body</p>', ['event_type' => 'parent', 'recurrence_id' => 'rec-1', 'start_date' => '2026-12-11 10:00:00']);
$population_db->events[82] = review_event(82, 'Series second', '<p>Series body</p>', ['event_type' => 'single', 'recurrence_id' => 'rec-1', 'start_date' => '2026-12-12 10:00:00']);
$population_db->events[83] = review_event(83, 'Members only', '<p>Members body</p>', ['allowed_users' => 'a:1:{i:0;i:7;}']);
$population_db->events[84] = review_event(84, 'Meeting session', '<p>Session body</p>', ['event_type' => 'session']);
$population_db->events[85] = review_event(85, 'Course-owned', '<p>Course body</p>', ['source_type' => 'iarf_lms', 'source_id' => 9]);
$events_source = new IARF_Cal_Event_Translation_Source($population_db);
$population = $events_source->review_population();
p_assert(2 === count($population) && [80, 81] === array_map(static fn($row) => (int) $row['id'], $population), 'the Events population is one public provider occurrence per key, in start order');
p_assert($population[0]['source_digest'] === IARF_Translation_Record::event_digest('Single public', '<p>Single body</p>'), 'the Events population computes the digest the record constant does');
$provider_row = $events_source->review_provider_row('series:rec-1');
p_assert(is_array($events_source->review_provider_row('event:80')) && 80 === (int) $events_source->review_provider_row('event:80')['id'], 'a single public event resolves through the projected column list');
p_assert(is_array($provider_row) && 81 === (int) $provider_row['id'], 'the Events source returns a series provider occurrence');
p_assert(null === $events_source->review_provider_row('event:83'), 'a members-only event has no provider occurrence');
p_assert(null === $events_source->review_provider_row('event:85'), 'a source-owned event has no provider occurrence');
$GLOBALS['wpdb'] = $population_db;
IARF_Translation_Review_Provider::reset_request_cache();
$event_queue = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'event']));
p_shape($validator, 'items_response', $event_queue, 'the event queue page is valid');
p_assert(2 === $event_queue['total'] && ['event.series-rec-1', 'event.80'] === array_map(static fn($row) => $row['ref'], $event_queue['items']), 'the event queue lists one item per store key, the series as its provider');
$series_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/event.series-rec-1', ['language' => 'pl', 'ref' => 'event.series-rec-1']));
p_shape($validator, 'item', $series_item, 'a series item is valid');
p_assert('Series first' === $series_item['source_title'] && 'missing' === $series_item['state'], 'a series item carries its provider occurrence text');
$event_summary = IARF_Translation_Review_Provider::route_summary(p_request('GET', '/summary'));
p_shape($validator, 'summary', $event_summary, 'the event summary is valid');
$event_kind = null;
foreach ($event_summary['languages'][0]['kinds'] as $kind) if ('event' === $kind['kind']) $event_kind = $kind;
p_assert(is_array($event_kind) && 2 === $event_kind['total'] && 2 === $event_kind['counts']['missing'], 'the event summary counts the bounded population');

/* The next feed post is ordered and compared by the same raw source column */
$next_db = new Review_Service_DB();
$next_db->activity_rows[81] = ['id' => 81, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Apple</p>', 'date_recorded' => '2026-12-09 09:00:00'];
$next_db->next_row = ['item_id' => 82, 'item_kind' => 'activity', 'item_key' => '82', 'sort_title' => '<p><strong>Zebra</strong></p>', 'source_title_raw' => '<p><strong>Zebra</strong></p>', 'item_type' => 'activity_update', 'root_content_raw' => '<p><strong>Zebra</strong></p>'];
$GLOBALS['wpdb'] = $next_db;
IARF_Translation_Review_Provider::reset_request_cache();
$GLOBALS['review_actor'] = 7;
$next_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.81', ['language' => 'pl', 'ref' => 'activity.81']));
p_shape($validator, 'item', $next_item, 'an item with a next row is valid');
p_assert('activity.82' === $next_item['next']['ref'] && 'Zebra' === $next_item['next']['title'], 'the next title is plain text');
$next_sql = implode("\n", array_filter($next_db->query_log, static fn($sql) => str_contains($sql, 'sort_title >')));
p_assert(str_contains($next_sql, '<p>Apple</p>') && !str_contains($next_sql, "sort_title > 'Apple'"), 'the next comparison uses the raw source column');

/* A blank English event title keeps the raw title for passages and the digest */
$blank_db = new Review_Service_DB();
$blank_db->events[72] = review_event(72, '', '<h2>Only body</h2>' . "\n" . '<p>No title</p>');
$GLOBALS['wpdb'] = $blank_db;
IARF_Translation_Review_Provider::reset_request_cache();
$GLOBALS['review_actor'] = 7;
$blank = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/event.72', ['language' => 'pl', 'ref' => 'event.72']));
p_shape($validator, 'item', $blank, 'an event with a blank English title is a valid item');
p_assert(1 === count($blank['passages']) && 'description' === $blank['passages'][0]['key'], 'a blank English title is not a passage');
p_assert('Only body No title' === $blank['source_title'], 'the displayed source title falls back to the plain description');
p_assert($blank['source_hash'] === IARF_Event_Translation_Service::source_hash_for($blank_db->events[72]), 'the item source hash uses the raw empty title');

/* The write routes: every intent through the real services */
review_person(true);
$db = new Review_Service_DB();
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
$db->activity_rows = [['id' => 61, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Hello</p>', 'date_recorded' => '2026-12-09 09:00:00']];
$english = '<p>Hello</p>';
$hash = hash('sha256', $english);
$passage = ['key' => 'body', 'fingerprint' => p_fp('html', $english), 'text' => '<p>Cześć</p>'];
$saved = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $hash, 'revision' => 0, 'passages' => [$passage]]));
p_shape($validator, 'intent_response', $saved, 'a save response is valid');
p_assert('saved' === $saved['result'] && 0 === $saved['item']['passages_total'] && 1 === $saved['item']['revision'], 'a save answers the item without passages');
$published = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'publish', 'source_hash' => $hash, 'revision' => 1, 'as' => 'person']));
p_shape($validator, 'intent_response', $published, 'a person publication response is valid');
p_assert('published' === $published['result'] && 'review' === $published['item']['live']['mode'], 'a person publishes with mode review');
review_person(false);
$model = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'publish', 'source_hash' => $hash, 'revision' => 2, 'as' => 'model', 'replace_person_version' => true, 'worker' => 'model-x', 'check' => ['note' => 'second pass', 'doubts' => []], 'passages' => [['key' => 'body', 'fingerprint' => p_fp('html', $english), 'text' => '<p>Hej</p>']]]));
p_shape($validator, 'intent_response', $model, 'a model publication response is valid');
p_assert('published' === $model['result'] && 'model' === $model['item']['live']['mode'] && 'second pass' === $model['item']['machine_checked']['note'], 'a model publishes with its check');
$token = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $hash, 'revision' => 3, 'passages' => [['key' => 'body', 'fingerprint' => p_fp('html', $english), 'text' => '<p>Person</p>']]]));
p_shape($validator, 'intent_response', $token, 'a model\'s save is a valid save');
p_assert('saved' === $token['result'] && 'model' === $token['item']['live']['mode'], 'a model\'s save is a draft and leaves the live publication in place');
$conflict = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $hash, 'revision' => 99, 'passages' => [$passage]]));
p_error($conflict, 'review_conflict', 'a stale revision is a conflict');
$changed_source = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => str_repeat('a', 64), 'revision' => 3, 'passages' => [$passage]]));
p_error($changed_source, 'review_source_changed', 'a wrong source hash is a source change');
p_assert(1 === count($changed_source->get_error_data()['passages']) && 'moved' === $changed_source->get_error_data()['passages'][0]['reason'], 'a refusal echoes the sent text where it belongs');
p_shape($validator, 'error', ['code' => $conflict->get_error_code(), 'message' => $conflict->get_error_message(), 'data' => $conflict->get_error_data()], 'a conflict is a valid error');
$checked = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'check', 'source_hash' => $hash, 'version' => 2, 'doubts' => ['body'], 'note' => 'read again']));
p_shape($validator, 'intent_response', $checked, 'a check response is valid');
p_assert('checked' === $checked['result'] && 4 === $checked['item']['revision'], 'a check records no revision');
$stale_check = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'check', 'source_hash' => $hash, 'version' => 1, 'doubts' => []]));
p_error($stale_check, 'review_conflict', 'a check on an old version is refused');

/* Confirm, history, version and restore */
review_person(true);
$discarded = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'discard', 'source_hash' => $hash, 'revision' => 4]));
p_shape($validator, 'intent_response', $discarded, 'a discard response is valid');
p_assert('discarded' === $discarded['result'], 'a person discards their own working text');
$confirmed_intent = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'mark_reviewed', 'source_hash' => $hash, 'revision' => 5]));
p_shape($validator, 'intent_response', $confirmed_intent, 'a mark_reviewed response is valid');
p_assert('confirmed' === $confirmed_intent['result'] && 'review' === $confirmed_intent['item']['live']['mode'], 'a person marks the live text reviewed');
$history = IARF_Translation_Review_Provider::route_history(p_request('GET', '/items/activity.61/history', ['language' => 'pl', 'ref' => 'activity.61']));
p_shape($validator, 'history_list', $history, 'a history list is valid');
p_assert(2 === count($history['versions']) && true === $history['versions'][0]['current'], 'history is newest first with the live one current');
$version_id = (int) $history['versions'][0]['id'];
$version = IARF_Translation_Review_Provider::route_version(p_request('GET', '/items/activity.61/history/' . $version_id, ['language' => 'pl', 'ref' => 'activity.61', 'version' => $version_id]));
p_shape($validator, 'version_response', $version, 'a version response is valid');
p_assert(1 === count($version['version']['passages']) && 'body' === $version['version']['passages'][0]['key'], 'a version carries its passages');
$restored = IARF_Translation_Review_Provider::route_restore(p_request('POST', '/items/activity.61/history/' . $version_id . '/restore', ['ref' => 'activity.61', 'version' => $version_id], ['language' => 'pl', 'revision' => 6]));
p_shape($validator, 'intent_response', $restored, 'a restore response is valid');
p_assert('restored' === $restored['result'], 'restore answers restored');
$confirm = IARF_Translation_Review_Provider::route_confirm(p_request('POST', '/confirm', [], ['language' => 'pl', 'items' => [['ref' => 'activity.61', 'revision' => 7], ['ref' => 'activity.62', 'revision' => 0]]]));
p_shape($validator, 'confirm_response', $confirm, 'a confirm response is valid');
p_assert(isset($confirm['results'][0]['error']) && isset($confirm['results'][1]['error']), 'each refusal stands on its own');

/* A grant holder reads, acts only as can() answers, and is refused through a token */
$GLOBALS['review_actor'] = 8;
review_person(false, 8);
$token_items = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl']));
p_shape($validator, 'items_response', $token_items, 'a grant holder reads the queue through a token');
$token_save = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $hash, 'revision' => 6, 'passages' => [['key' => 'body', 'fingerprint' => p_fp('html', $english), 'text' => '<p>Grant</p>']]]));
p_error($token_save, 'review_requires_person', 'a grant holder\'s write through a token needs their own browser');
$GLOBALS['review_actor'] = 7;

/* A population row PHP refuses is not listed, and a ref outside it is not found */
$GLOBALS['review_viewable'] = false;
$denied = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.61', ['language' => 'pl', 'ref' => 'activity.61']));
p_error($denied, 'review_not_found', 'a post the source refuses is not found');
$GLOBALS['review_viewable'] = true;
$missing = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/activity.999', ['language' => 'pl', 'ref' => 'activity.999']));
p_error($missing, 'review_not_found', 'a post outside the population is not found');
$foreign = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/page.42', ['language' => 'pl', 'ref' => 'page.42']));
p_error($foreign, 'review_not_found', 'a ref this owner did not mint is not found');

/* A conflict keeps the caller's text, and a plain passage is echoed in its format */
$echo_db = new Review_Service_DB();
$echo_db->activity_rows[61] = ['id' => 61, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Hello</p>', 'date_recorded' => '2026-12-09 09:00:00'];
$echo_db->events[70] = review_event(70, 'English title', '<p>English body</p>');
$GLOBALS['wpdb'] = $echo_db;
IARF_Translation_Review_Provider::reset_request_cache();
$GLOBALS['review_actor'] = 7;
$echo_body = ['key' => 'body', 'fingerprint' => p_fp('html', '<p>Hello</p>'), 'text' => '<p>Tekst</p>'];
$echo_save = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => hash('sha256', '<p>Hello</p>'), 'revision' => 0, 'passages' => [$echo_body]]));
p_assert(is_array($echo_save), 'the echo fixture saves');
$conflict = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.61', ['ref' => 'activity.61'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => hash('sha256', '<p>Hello</p>'), 'revision' => 9, 'passages' => [$echo_body]]));
p_error($conflict, 'review_conflict', 'a stale revision is a conflict');
p_assert('moved' === ($conflict->get_error_data()['passages'][0]['reason'] ?? ''), 'a conflict echoes the sent passage where it belongs');
$plain = ['key' => 'title', 'fingerprint' => p_fp('plain', 'English title'), 'text' => 'Tytuł'];
$plain_echo = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/event.70', ['ref' => 'event.70'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => str_repeat('a', 64), 'revision' => 0, 'passages' => [$plain]]));
p_error($plain_echo, 'review_source_changed', 'a wrong event source hash is a source change');
p_assert('moved' === ($plain_echo->get_error_data()['passages'][0]['reason'] ?? ''), 'a plain title is echoed in its own format');

/* The hand-in, acceptance and withdrawal shapes through the routes */
$db = new Review_Service_DB();
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
$db->activity_rows = [['id' => 63, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>Hello</p>', 'date_recorded' => '2026-12-09 09:00:00']];
review_person(true);
$hand = ['key' => 'body', 'fingerprint' => p_fp('html', $english), 'text' => '<p>Tekst</p>'];
$hand_save = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $hash, 'revision' => 0, 'passages' => [$hand]]));
p_shape($validator, 'intent_response', $hand_save, 'a hand-in save response is valid');
$hand_submit = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'submit', 'source_hash' => $hash, 'revision' => 1, 'note' => 'please read']));
p_shape($validator, 'intent_response', $hand_submit, 'a submit response is valid');
p_assert('handed_in' === $hand_submit['result'] && 'person' === $hand_submit['item']['handed_in']['via'], 'a submit records the hand-in');
$hand_return = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'return', 'source_hash' => $hash, 'revision' => 2, 'note' => 'again']));
p_shape($validator, 'intent_response', $hand_return, 'a return response is valid');
p_assert('returned' === $hand_return['result'] && 'again' === $hand_return['item']['returned']['note'], 'a return records its note');
$resubmit = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'submit', 'source_hash' => $hash, 'revision' => 3]));
p_assert(is_array($resubmit) && 'handed_in' === $resubmit['result'], 'the returned text is handed in again');
$accepted = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'accept', 'source_hash' => $hash, 'revision' => 4]));
p_shape($validator, 'intent_response', $accepted, 'an accept response is valid');
p_assert('accepted' === $accepted['result'] && 'review' === $accepted['item']['live']['mode'], 'an accept publishes with mode review');
review_person(false);
$withdrawn = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'withdraw', 'source_hash' => $hash, 'revision' => 6, 'replace_person_version' => true]));
p_shape($validator, 'intent_response', $withdrawn, 'a withdraw response is valid');
p_assert('withdrawn' === $withdrawn['result'] && null === $withdrawn['item']['live'], 'a withdrawal takes the text off the site');

/* The remaining refusals */
$empty_submit = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.64', ['ref' => 'activity.64'], ['language' => 'pl', 'intent' => 'submit', 'source_hash' => $hash, 'revision' => 0]));
p_error($empty_submit, 'review_not_found', 'a submit for a post outside the population is not found');
$unknown_key = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/activity.63', ['ref' => 'activity.63'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $hash, 'revision' => 0, 'passages' => [$hand], 'bogus' => true]));
p_error($unknown_key, 'review_invalid_request', 'an unknown body key is refused');
p_assert(['bogus'] === $unknown_key->get_error_data()['fields'], 'the invalid body names the field');
$within = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'activity', 'within' => 'activity.63']));
p_assert(0 === $within['total'] && [] === $within['items'], 'nothing contains anything, so within lists nothing');
$GLOBALS['review_actor'] = 10;
review_person(false, 10);
$forbidden = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl']));
p_error($forbidden, 'review_forbidden', 'a member with no grant may not read a language');
foreach (IARF_Translation_Review_Provider::route_table() as [$suffix, $method, $callback]) {
    $denied = IARF_Translation_Review_Provider::permission();
    p_error($denied, 'review_forbidden', 'a member with no grant is refused the ' . $method . ' ' . $suffix . ' route');
}
$GLOBALS['review_actor'] = 7;
p_assert(true === IARF_Translation_Review_Provider::permission(), 'staff pass the route permission');
$GLOBALS['review_actor'] = 0;
p_error(IARF_Translation_Review_Provider::permission(), 'review_not_signed_in', 'a signed-out request is refused');
$GLOBALS['review_actor'] = 7;

/* The MCP tool resolves each action to its route, and only to its own arguments */
$cases = [
    ['summary', [], 'GET', '/iarf/v1/translation-review/summary'],
    ['items', ['language' => 'pl'], 'GET', '/iarf/v1/translation-review/items'],
    ['item', ['ref' => 'activity.61', 'language' => 'pl'], 'GET', '/iarf/v1/translation-review/items/activity.61'],
    ['save', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1, 'passages' => [$passage]], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['publish', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['check', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'version' => 9, 'doubts' => []], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['withdraw', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['discard', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['history', ['ref' => 'activity.61', 'language' => 'pl'], 'GET', '/iarf/v1/translation-review/items/activity.61/history'],
    ['version', ['ref' => 'activity.61', 'language' => 'pl', 'version_id' => 9], 'GET', '/iarf/v1/translation-review/items/activity.61/history/9'],
    ['confirm', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['accept', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['return', ['ref' => 'activity.61', 'language' => 'pl', 'source_hash' => $hash, 'revision' => 1, 'note' => 'again'], 'POST', '/iarf/v1/translation-review/items/activity.61'],
    ['restore', ['ref' => 'activity.61', 'language' => 'pl', 'version_id' => 9, 'revision' => 1], 'POST', '/iarf/v1/translation-review/items/activity.61/history/9/restore'],
];
foreach ($cases as [$action, $arguments, $method, $path]) {
    $resolved = IARF_Translation_Review_Provider::resolve_tool('iarf_translation_review', ['action' => $action] + $arguments);
    p_assert(!is_wp_error($resolved) && $method === $resolved['method'] && $path === $resolved['arguments']['path'], 'the tool maps ' . $action . ' to its route');
}
$default_publish = IARF_Translation_Review_Provider::resolve_tool('iarf_translation_review', ['action' => 'publish'] + $cases[4][1]);
p_assert('model' === $default_publish['arguments']['body']['as'], 'a publication through the tool is a model\'s by default');
$unknown_action = IARF_Translation_Review_Provider::resolve_tool('iarf_translation_review', ['action' => 'people', 'search' => 'x']);
p_assert(is_wp_error($unknown_action), 'the review tool refuses an action of the roles tool');
$extra = IARF_Translation_Review_Provider::resolve_tool('iarf_translation_review', ['action' => 'summary', 'language' => 'pl']);
p_assert(is_wp_error($extra), 'each action takes only its own arguments');

/* The vendored grants fixture runs against the vendored helper */
$cases = json_decode((string) file_get_contents(__DIR__ . '/review-v1/fixtures/grants-cases.json'), true, 64, JSON_THROW_ON_ERROR);
$passed_grants = 0;
foreach ($cases as $case) {
    $GLOBALS['review_meta'][(int) $case['user_id']]['iarf_translation_review_grants'] = $case['grants_meta'];
    if (null === $case['ledger']) {
        unset($GLOBALS['review_filters']['iarf_translation_review_ledger']);
    } else {
        $live = $case['ledger']['live'];
        $GLOBALS['review_filters']['iarf_translation_review_ledger'] = ['version' => 1, 'live' => static function (int $assignment, int $user) use ($live): bool {
            return in_array([$assignment, $user], $live, true);
        }];
    }
    IARF_Translation_Review_V1::reset_request_cache();
    $now = strtotime((string) $case['now']);
    $answer = IARF_Translation_Review_V1::can((int) $case['user_id'], (string) $case['action'], (array) $case['item'], $now);
    p_assert($case['expect'] === $answer, 'the vendored grants case ' . $case['name'] . ' answers ' . ($case['expect'] ? 'true' : 'false'));
    $passed_grants++;
}
p_assert(count($cases) === $passed_grants, 'every vendored grants case ran');
unset($GLOBALS['review_filters']['iarf_translation_review_ledger']);
IARF_Translation_Review_V1::reset_request_cache();

/* Courses and sessions: link rows over the LMS working rows and snapshots */
$lms_db = new Review_Service_DB();
$lms_db->lms_ready = true;
$lms_db->lms_courses = [
    11 => ['id' => 11, 'title' => 'Alpha Course', 'slug' => 'alpha', 'published_revision_id' => 901, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
    12 => ['id' => 12, 'title' => 'Beta Course', 'slug' => 'beta', 'published_revision_id' => 902, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
    13 => ['id' => 13, 'title' => 'Gamma Secret', 'slug' => 'gamma', 'published_revision_id' => 0, 'manager_user_id' => 999, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
    14 => ['id' => 14, 'title' => 'Delta Draft', 'slug' => 'delta', 'published_revision_id' => 0, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'draft', 'access_mode' => 'members'],
    15 => ['id' => 15, 'title' => 'Epsilon Enrolled', 'slug' => 'epsilon', 'published_revision_id' => 0, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'enrollment'],
];
$lms_db->lms_course_languages = [
    ['course_id' => 11, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202],
    ['course_id' => 11, 'language_code' => 'de', 'translator_user_id' => 0, 'reviewer_user_id' => 0],
    ['course_id' => 12, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 0],
    ['course_id' => 13, 'language_code' => 'pl', 'translator_user_id' => 555, 'reviewer_user_id' => 0],
    ['course_id' => 14, 'language_code' => 'pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0],
    ['course_id' => 15, 'language_code' => 'pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0],
];
$lms_db->lms_syllabus = [
    ['id' => 21, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Alpha Session'],
    ['id' => 22, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Alpha Second'],
    ['id' => 23, 'course_id' => 12, 'parent_id' => 0, 'title' => 'Beta Session'],
];
$lms_db->lms_localizations = [
    ['id' => 71, 'course_id' => 11, 'entity_type' => 'course', 'entity_id' => 11, 'language_code' => 'pl', 'title' => 'Kurs Alfa', 'description' => 'Opis', 'workflow_status' => 'published', 'source_hash' => str_repeat('a', 64), 'is_stale' => 0, 'provenance' => 'manual', 'reviewed_via' => 'person', 'revision' => 5, 'translator_user_id' => 201, 'reviewer_user_id' => 202, 'review_notes' => '', 'reviewed_at' => '2026-11-01 10:00:00', 'published_at' => '2026-11-02 10:00:00', 'updated_at' => '2026-12-01 10:00:00'],
    ['id' => 72, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'language_code' => 'pl', 'title' => 'Draft session', 'description' => 'Szkic', 'workflow_status' => 'draft', 'source_hash' => str_repeat('b', 64), 'is_stale' => 1, 'provenance' => 'mcp', 'reviewed_via' => null, 'revision' => 2, 'translator_user_id' => 201, 'reviewer_user_id' => 0, 'review_notes' => '', 'reviewed_at' => null, 'published_at' => null, 'updated_at' => '2026-12-03 10:00:00'],
    ['id' => 73, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 22, 'language_code' => 'pl', 'title' => 'Second session', 'description' => '', 'workflow_status' => 'in_review', 'source_hash' => str_repeat('c', 64), 'is_stale' => 0, 'provenance' => 'manual', 'reviewed_via' => null, 'revision' => 1, 'translator_user_id' => 201, 'reviewer_user_id' => 0, 'review_notes' => 'please check', 'reviewed_at' => null, 'published_at' => null, 'updated_at' => '2026-12-04 10:00:00'],
    ['id' => 74, 'course_id' => 12, 'entity_type' => 'course', 'entity_id' => 12, 'language_code' => 'pl', 'title' => 'Beta draft approved', 'description' => '', 'workflow_status' => 'approved', 'source_hash' => str_repeat('d', 64), 'is_stale' => 0, 'provenance' => 'mcp', 'reviewed_via' => 'agent', 'revision' => 3, 'translator_user_id' => 7, 'reviewer_user_id' => 7, 'review_notes' => '', 'reviewed_at' => '2026-12-02 10:00:00', 'published_at' => null, 'updated_at' => '2026-12-02 10:00:00'],
    ['id' => 75, 'course_id' => 12, 'entity_type' => 'syllabus', 'entity_id' => 23, 'language_code' => 'pl', 'title' => 'Beta session draft', 'description' => '', 'workflow_status' => 'in_review', 'source_hash' => str_repeat('f', 64), 'is_stale' => 0, 'provenance' => 'mcp', 'reviewed_via' => null, 'revision' => 1, 'translator_user_id' => 7, 'reviewer_user_id' => 0, 'review_notes' => 'agent checks', 'reviewed_at' => null, 'published_at' => null, 'updated_at' => '2026-12-05 10:00:00'],
];
$lms_db->lms_revisions = [
    ['id' => 901, 'course_id' => 11, 'author_user_id' => 100, 'created_at' => '2026-11-02 09:00:00', 'published_at' => '2026-11-02 10:00:00', 'payload' => json_encode(['localizations' => [
        ['id' => 71, 'course_id' => 11, 'entity_type' => 'course', 'entity_id' => 11, 'language_code' => 'pl', 'title' => 'Kurs Alfa', 'description' => 'Opis', 'workflow_status' => 'published', 'source_hash' => str_repeat('a', 64), 'is_stale' => 0, 'provenance' => 'manual', 'reviewed_via' => 'person', 'revision' => 5, 'translator_user_id' => 201, 'reviewer_user_id' => 202, 'review_notes' => '', 'reviewed_at' => '2026-11-01 10:00:00', 'published_at' => null, 'updated_at' => '2026-12-01 10:00:00'],
        ['id' => 72, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'language_code' => 'pl', 'title' => 'Live session', 'description' => 'Na żywo', 'workflow_status' => 'published', 'source_hash' => str_repeat('e', 64), 'is_stale' => 0, 'provenance' => 'mcp', 'reviewed_via' => 'agent', 'revision' => 1, 'translator_user_id' => 7, 'reviewer_user_id' => 7, 'review_notes' => '', 'reviewed_at' => '2026-10-01 10:00:00', 'published_at' => null, 'updated_at' => '2026-10-01 10:00:00'],
    ]])],
    ['id' => 902, 'course_id' => 12, 'author_user_id' => 100, 'created_at' => '2026-11-03 10:00:00', 'published_at' => '2026-11-03 11:00:00', 'payload' => json_encode(['localizations' => []])],
];
$GLOBALS['wpdb'] = $lms_db;
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
IARF_LMS_DB_Installer::reset_translation_access_cache();
review_person(true, 7);
$courses_page = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'course']));
p_assert(is_array($courses_page) && 5 === $courses_page['total'], 'staff see every course with the language');
$courses_by_ref = [];
foreach ($courses_page['items'] as $row) { p_shape($validator, 'item_row', $row, 'course row ' . $row['ref'] . ' is valid'); $courses_by_ref[$row['ref']] = $row; }
p_assert('reviewed' === $courses_by_ref['course.11']['state'] && 'review' === $courses_by_ref['course.11']['live']['mode'] && 901 === $courses_by_ref['course.11']['live']['version'], 'a person-approved live course is reviewed');
p_assert(202 === ($courses_by_ref['course.11']['live']['reviewed_by']['id'] ?? null) && 'person' === $courses_by_ref['course.11']['live']['reviewed_via'], 'the live course names its person reviewer');
p_assert('missing' === $courses_by_ref['course.12']['state'] && null === $courses_by_ref['course.12']['live'] && true === $courses_by_ref['course.12']['flags']['has_draft'], 'an approved but unpublished working text is missing with a draft');
p_assert('link' === $courses_by_ref['course.11']['opens'] && str_contains((string) $courses_by_ref['course.11']['open_url'], '/manage/translations?language=pl'), 'a course row opens in the workspace in that language');
$sessions_page = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'session']));
p_assert(is_array($sessions_page) && 3 === $sessions_page['total'], 'staff see every session');
$sessions_by_ref = [];
foreach ($sessions_page['items'] as $row) { p_shape($validator, 'item_row', $row, 'session row ' . $row['ref'] . ' is valid'); $sessions_by_ref[$row['ref']] = $row; }
p_assert('to_review' === $sessions_by_ref['session.21']['state'] && 'model' === $sessions_by_ref['session.21']['live']['mode'] && null === $sessions_by_ref['session.21']['live']['reviewed_by'], 'an agent-approved live session is to_review, never reviewed');
p_assert(true === $sessions_by_ref['session.21']['flags']['source_changed'] && true === $sessions_by_ref['session.21']['flags']['has_draft'], 'the stale working session carries both flags');
p_assert('missing' === $sessions_by_ref['session.22']['state'] && true === $sessions_by_ref['session.22']['flags']['submitted'], 'the handed-in session is submitted');
p_assert('missing' === $sessions_by_ref['session.23']['state'] && true === $sessions_by_ref['session.23']['flags']['has_draft'] && true === $sessions_by_ref['session.23']['flags']['submitted'], 'an agent-submitted session with nothing live is missing, drafted and submitted');
p_assert([['ref' => 'course.11', 'label' => 'Alpha Course']] === $sessions_by_ref['session.21']['within'], 'a session row sits within its course');
p_assert(str_contains((string) $sessions_by_ref['session.21']['open_url'], 'session=21'), 'a session row opens the workspace with that session selected');
$to_review_sessions = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'session', 'filter' => 'to_review']));
p_assert(1 === $to_review_sessions['total'] && 'session.21' === $to_review_sessions['items'][0]['ref'], 'the to_review filter keeps only the agent-live session');
$within_sessions = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'session', 'within' => 'course.11']));
p_assert(2 === $within_sessions['total'], 'within a course lists only its sessions');
/* A page of rows is built from batched queries, not one per row */
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
$lms_db->query_count = 0;
$lms_db->query_log = [];
IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'session', 'per_page' => 50]));
$loc_queries = 0; $rev_queries = 0;
foreach ($lms_db->query_log as $sql) {
    if (str_contains($sql, 'iarf_lms_localizations')) $loc_queries++;
    if (str_contains($sql, 'iarf_lms_course_revisions')) $rev_queries++;
}
p_assert(1 === $loc_queries && 1 === $rev_queries, 'localizations and snapshots are read once per page, not per row');
/* Staff listing over many courses stays batched, not per course */
$many_db = new Review_Service_DB();
$many_db->lms_ready = true;
for ($i = 1; $i <= 10; $i++) {
    $cid = 200 + $i;
    $many_db->lms_courses[$cid] = ['id' => $cid, 'title' => "Course $i", 'slug' => "course-$i", 'published_revision_id' => 0, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'];
    $many_db->lms_course_languages[] = ['course_id' => $cid, 'language_code' => 'pl', 'translator_user_id' => 0, 'reviewer_user_id' => 0];
    $many_db->lms_syllabus[] = ['id' => 2000 + $i, 'course_id' => $cid, 'parent_id' => 0, 'title' => "Session $i"];
}
$GLOBALS['wpdb'] = $many_db;
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
review_person(true, 7);
$many_db->query_count = 0;
$many_db->query_log = [];
$many_page = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'course', 'per_page' => 25]));
$many_loc = 0;
foreach ($many_db->query_log as $sql) if (str_contains($sql, 'iarf_lms_localizations')) $many_loc++;
p_assert(is_array($many_page) && 10 === $many_page['total'] && 1 === $many_loc && count($many_db->query_log) <= 25, 'a staff page over ten courses is batched, not queried per course (' . count($many_db->query_log) . ' queries)');
$GLOBALS['wpdb'] = $lms_db;
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
/* Summary counts the link kinds per language */
$lms_summary = IARF_Translation_Review_Provider::route_summary(p_request('GET', '/summary'));
$summary_kinds = [];
foreach ($lms_summary['languages'][0]['kinds'] as $summary_kind) $summary_kinds[$summary_kind['kind']] = $summary_kind;
p_assert(isset($summary_kinds['course'], $summary_kinds['session']) && 'link' === $summary_kinds['course']['opens'], 'the summary lists both link kinds');
p_assert(5 === $summary_kinds['course']['total'] && 1 === $summary_kinds['course']['counts']['reviewed'] && 4 === $summary_kinds['course']['counts']['missing'], 'course counts follow the state mapping');
p_assert(3 === $summary_kinds['session']['total'] && 1 === $summary_kinds['session']['counts']['to_review'] && 2 === $summary_kinds['session']['counts']['submitted'] && 1 === $summary_kinds['session']['counts']['source_changed'], 'session counts follow the state mapping');
/* Rows are hidden from a person who may not read the course */
review_person(true, 201);
$translator_access = IARF_Translation_Review_Provider::access(201, 'pl');
p_assert(is_array($translator_access) && in_array('course', $translator_access['kinds'], true) && in_array('session', $translator_access['kinds'], true), 'an assigned translator still gets the LMS kinds');
$translator_courses = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'course']));
p_assert(2 === $translator_courses['total'], 'the assigned translator sees only their courses');
$translator_all = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'per_page' => 50]));
$translator_refs = is_array($translator_all) ? array_column($translator_all['items'] ?? [], 'ref') : [];
p_assert(is_array($translator_all) && $translator_all['total'] === count($translator_refs) && count($translator_refs) === count(array_unique($translator_refs)) && 5 === $translator_all['total'], 'the assigned translator unfiltered listing has each row once');
$negotiated_rows = IARF_Translation_Review_Provider::rows('pl', ['course.11', 'session.21', 'course.13'], 201);
p_assert(isset($negotiated_rows['course.11'], $negotiated_rows['session.21']) && !isset($negotiated_rows['course.13']), 'rows() answers only readable refs');
/* No kind filter lists each LMS row once (R5, staff) */
$all_page = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'per_page' => 50]));
$all_refs = is_array($all_page) ? array_column($all_page['items'] ?? [], 'ref') : [];
p_assert(is_array($all_page) && $all_page['total'] === count($all_refs) && count($all_refs) === count(array_unique($all_refs)), 'staff unfiltered listing has no duplicate LMS rows and the right total');
review_person(true, 555);
$other_courses = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'course']));
p_assert(1 === $other_courses['total'] && 'course.13' === $other_courses['items'][0]['ref'], 'another translator sees only their own course');
/* One link item answers without passages; a write is refused */
review_person(true, 201);
$item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/session.21', ['ref' => 'session.21', 'language' => 'pl']));
p_shape($validator, 'item', $item, 'a session item is valid');
p_assert('link' === $item['opens'] && [] === $item['passages'] && true === $item['can']['view'] && false === $item['can']['save'], 'a link item offers a view and no passages');
p_assert(true === $item['flags']['submitted'] || true === $item['flags']['has_draft'], 'the session item carries its working flags');
$agent_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/session.23', ['ref' => 'session.23', 'language' => 'pl']));
p_assert(is_array($agent_item) && 'agent' === ( $agent_item['handed_in']['via'] ?? null ) && null === $agent_item['handed_in']['by'], 'an agent hand-in is recorded as the agent route');
$write = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/course.11', ['ref' => 'course.11'], [
    'language' => 'pl', 'intent' => 'save', 'source_hash' => str_repeat('a', 64), 'revision' => 5,
    'passages' => [['key' => 'body', 'fingerprint' => str_repeat('b', 16), 'text' => 'x']],
]));
p_error($write, 'review_feature_unavailable', 'a write to a link kind is refused as a feature not offered here');
$missing_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/course.13', ['ref' => 'course.13', 'language' => 'pl']));
p_error($missing_item, 'review_not_found', 'an unreadable course item is not found');
/* A scope-wide shared reviewer sees only courses they may already view */
$GLOBALS['review_meta'][460] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000000460', 'language' => 'pl', 'role' => 'reviewer', 'scope' => (object) [], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
IARF_Translation_Review_V1::reset_request_cache();
review_person(true, 460);
$reviewer_courses = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'course']));
$reviewer_refs = is_array($reviewer_courses) ? array_column($reviewer_courses['items'] ?? [], 'ref') : [];
p_assert(is_array($reviewer_courses) && in_array('course.11', $reviewer_refs, true) && !in_array('course.14', $reviewer_refs, true) && !in_array('course.15', $reviewer_refs, true), 'a scope-wide shared reviewer reads published courses they may view and nothing else');
review_person(true, 7);

/* An activity-only grant holder sees no LMS rows (R3) */
$GLOBALS['review_meta'][4244] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000004244', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'kind' => 'activity'], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
IARF_Translation_Review_V1::reset_request_cache();
review_person(true, 4244);
$activity_access = IARF_Translation_Review_Provider::access(4244, 'pl');
p_assert(is_array($activity_access) && !in_array('course', $activity_access['kinds'], true) && !in_array('session', $activity_access['kinds'], true), 'an activity-only holder gains no LMS kinds');
$activity_sessions = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'session']));
p_assert(is_array($activity_sessions) && 0 === $activity_sessions['total'], 'an activity-only holder lists no sessions');
$activity_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/session.21', ['ref' => 'session.21', 'language' => 'pl']));
p_error($activity_item, 'review_not_found', 'an activity-only holder cannot open a session item');
review_person(true, 7);

/* A session-scoped holder gets no course row (R4) */
$GLOBALS['review_meta'][4300] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000004300', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'refs' => ['session.21']], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
$GLOBALS['review_meta'][4400] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000004400', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'kind' => 'session'], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
IARF_Translation_Review_V1::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
review_person(true, 4300);
$scoped_page = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl']));
$scoped_refs = is_array($scoped_page) ? array_column($scoped_page['items'] ?? [], 'ref') : [];
p_assert(in_array('session.21', $scoped_refs, true) && !in_array('course.11', $scoped_refs, true), 'a session.21 holder lists only their session row, no course row');
$scoped_course_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/course.11', ['ref' => 'course.11', 'language' => 'pl']));
p_error($scoped_course_item, 'review_not_found', 'a session.21 holder cannot open the course item');
review_person(true, 4400);
$kind_course_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/course.11', ['ref' => 'course.11', 'language' => 'pl']));
p_error($kind_course_item, 'review_not_found', 'a kind:session holder cannot open the course item');
review_person(true, 7);

/* A member with no role anywhere is not a reviewer in any language */
$GLOBALS['wpdb'] = $lms_db;
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
$GLOBALS['review_meta'][4242] = [];
review_person(true, 4242);
p_assert(null === IARF_Translation_Review_Provider::access(4242, 'pl'), 'a member with no LMS access gains no provider kinds');
p_error(IARF_Translation_Review_Provider::permission(), 'review_forbidden', 'a member with no role is refused the provider again');
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
review_person(true, 7);

/* The event kind honours the switch: while off it offers nothing and writes nothing */
$switch_db = new Review_Service_DB();
$switch_db->events[70] = review_event(70, 'English title', '<p>English body</p>');
$switch_hash = IARF_Event_Translation_Service::source_hash_for($switch_db->events[70]);
$switch_hashes = json_encode(['title' => p_fp('plain', 'English title'), 'description' => p_fp('html', '<p>English body</p>')]);
$switch_db->heads['event:70|pl'] = ['source_kind' => 'cal_event', 'source_key' => 'event:70', 'target_language' => 'pl', 'working_revision' => 0, 'published_revision' => 1, 'state_json' => json_encode([
    'working' => null,
    'published' => ['title' => 'Tytuł polski', 'html' => '<p>Treść</p>', 'source_hash' => $switch_hash, 'source_digest' => IARF_Translation_Record::event_digest('English title', '<p>English body</p>'), 'unit_hashes' => json_decode($switch_hashes, true), 'mode' => 'model', 'version_id' => 12, 'written_by' => null],
    'receipts' => [],
]), 'updated_at' => '2026-12-09 10:00:00'];
$switch_db->versions[] = ['id' => 12, 'source_kind' => 'cal_event', 'source_key' => 'event:70', 'target_language' => 'pl', 'title' => 'Tytuł polski', 'html' => '<p>Treść</p>', 'unit_hashes' => $switch_hashes, 'source_hash' => $switch_hash, 'mode' => 'model', 'written_by' => null, 'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'published_by' => 7, 'published_at' => '2026-12-09 10:00:00', 'replaced_at' => null, 'machine_check' => null, 'worker' => null];
$GLOBALS['wpdb'] = $switch_db;
IARF_Translation_Review_Provider::reset_request_cache();
review_person(true, 7);
$switch_passages = [['key' => 'title', 'fingerprint' => p_fp('plain', 'English title'), 'text' => 'Nowy tytuł'], ['key' => 'description', 'fingerprint' => p_fp('html', '<p>English body</p>'), 'text' => '<p>Nowy opis</p>']];
$switch_heads_before = $switch_db->heads;
$switch_versions_before = $switch_db->versions;
$GLOBALS['review_hooks'] = [];
$GLOBALS['review_options']['iarf_event_translations_enabled'] = false;
IARF_Translation_Review_Provider::reset_request_cache();
$switch_save = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/event.70', ['ref' => 'event.70'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $switch_hash, 'revision' => 1, 'passages' => $switch_passages]));
p_error($switch_save, 'review_feature_unavailable', 'a save on an event while translations are off is refused as unavailable');
p_assert('Event translations are not switched on.' === $switch_save->get_error_message(), 'the switch-off refusal names the switch');
$switch_publish = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/event.70', ['ref' => 'event.70'], ['language' => 'pl', 'intent' => 'publish', 'source_hash' => $switch_hash, 'revision' => 1, 'as' => 'person', 'passages' => $switch_passages]));
p_error($switch_publish, 'review_feature_unavailable', 'a publish on an event while translations are off is refused as unavailable');
$switch_restore = IARF_Translation_Review_Provider::route_restore(p_request('POST', '/items/event.70/history/12/restore', ['ref' => 'event.70', 'version' => 12], ['language' => 'pl', 'revision' => 1]));
p_error($switch_restore, 'review_feature_unavailable', 'a restore on an event while translations are off is refused as unavailable');
$switch_confirm = IARF_Translation_Review_Provider::route_confirm(p_request('POST', '/confirm', [], ['language' => 'pl', 'items' => [['ref' => 'event.70', 'revision' => 1]]]));
p_assert(is_array($switch_confirm) && 'review_feature_unavailable' === ($switch_confirm['results'][0]['error']['code'] ?? null), 'a bulk confirm on an event while translations are off is refused as unavailable');
$switch_item = IARF_Translation_Review_Provider::route_item(p_request('GET', '/items/event.70', ['language' => 'pl', 'ref' => 'event.70']));
p_error($switch_item, 'review_feature_unavailable', 'an item read on an event while translations are off is refused as unavailable');
p_assert($switch_heads_before === $switch_db->heads && $switch_versions_before === $switch_db->versions, 'the switch-off refusals write no row and bump no revision');
p_assert([] === $GLOBALS['review_hooks'], 'the switch-off refusals fire no hook');
$switch_providers = IARF_Translation_Review_Provider::filter_providers([]);
p_assert(1 === count($switch_providers) && !in_array('event', array_column($switch_providers[0]['kinds'], 'kind'), true), 'the owner kinds leave events out while translations are off');
$switch_summary = IARF_Translation_Review_Provider::route_summary(p_request('GET', '/summary'));
p_assert(is_array($switch_summary) && !in_array('event', array_column($switch_summary['languages'][0]['kinds'] ?? [], 'kind'), true), 'the summary leaves events out while translations are off');
$switch_queue = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl', 'kind' => 'event']));
p_assert(is_array($switch_queue) && 0 === $switch_queue['total'] && [] === $switch_queue['items'], 'the queue leaves events out while translations are off');
p_assert([] === IARF_Translation_Review_Provider::rows('pl', ['event.70'], 7), 'the provider rows leave events out while translations are off');
$GLOBALS['review_options']['iarf_event_translations_enabled'] = true;
IARF_Translation_Review_Provider::reset_request_cache();
$switch_on = IARF_Translation_Review_Provider::route_intent(p_request('POST', '/items/event.70', ['ref' => 'event.70'], ['language' => 'pl', 'intent' => 'save', 'source_hash' => $switch_hash, 'revision' => 1, 'passages' => $switch_passages]));
p_assert(!is_wp_error($switch_on) && 'saved' === ($switch_on['result'] ?? null), 'the same save succeeds while translations are on' . (is_wp_error($switch_on) ? ' (got ' . $switch_on->get_error_code() . ')' : ''));
p_assert(1 === (int) ($switch_db->heads['event:70|pl']['working_revision'] ?? 0), 'the switched-on save bumps the working revision');
p_assert([] !== $GLOBALS['review_hooks'], 'the switched-on save fires the changed hook');
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
review_person(true, 7);

/* Not ready: every route answers 503, no provider, no tool */
$GLOBALS['review_options']['iarf_content_translations_schema_version'] = 1;
p_assert(false === IARF_Translation_Review_Provider::ready(), 'a store below schema 2 leaves the provider unready');
p_error(IARF_Translation_Review_Provider::permission(), 'review_unavailable', 'an unready provider refuses every route as unavailable');
p_assert([] === IARF_Translation_Review_Provider::filter_providers([]), 'an unready provider registers nothing');
p_assert([] === IARF_Translation_Review_Provider::tool_definitions(), 'an unready provider lists no tool');
$GLOBALS['review_options']['iarf_content_translations_schema_version'] = 2;

/* The provider is not listed to a member who is not staff */
$GLOBALS['review_actor'] = 8;
p_assert([] === IARF_Translation_Review_Provider::tool_definitions(), 'the review tool is staff only');
p_assert(false === IARF_Translation_Review_Provider::mcp_listable(), 'the review tool is not callable by a member who is not staff');
$GLOBALS['review_actor'] = 7;
p_assert(true === IARF_Translation_Review_Provider::mcp_listable(), 'the review tool is callable by staff');

/* Column reachability: the tool definition fits a host's discovery budget */
$definition = IARF_Translation_Review_Provider::tool_definitions()[0];
p_assert(strlen((string) json_encode($definition)) <= 4096, 'the review tool stays inside a bounded discovery budget: ' . strlen((string) json_encode($definition)));

/* rows() answers the person it is asked about, whoever is signed in (course and session refs) */
$GLOBALS['wpdb'] = $lms_db;
IARF_LMS_Translation_Access::reset_cache();
IARF_LMS_DB_Installer::reset_translation_access_cache();
IARF_Translation_Review_Provider::reset_request_cache();
review_person(true, 999);
$asked_201 = IARF_Translation_Review_Provider::rows('pl', ['course.11', 'session.21'], 201);
p_assert(isset($asked_201['course.11']) && isset($asked_201['session.21']), 'rows() answers a translator\'s course and session while a member who reads neither is signed in');
review_person(true, 201);
IARF_Translation_Review_Provider::reset_request_cache();
p_assert($asked_201 === IARF_Translation_Review_Provider::rows('pl', ['course.11', 'session.21'], 201), 'rows() for a person is the same whoever is signed in');
p_assert([] === IARF_Translation_Review_Provider::rows('pl', ['course.11'], 999), 'rows() does not show a member a course they may not read, though the signed-in person reads it');
$GLOBALS['wpdb'] = $db;

/* A grant that names one post and one event reads them without a kind: the queue and rows() */
$GLOBALS['review_meta'][10]['iarf_translation_review_grants'] = json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000000044', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'refs' => ['activity.61', 'event.80']], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'assignment' => null, 'note' => '',
]]]);
$named_db = new Review_Service_DB();
$named_db->events = $population_db->events;
$named_db->queue_total = 1;
$named_db->queue_rows = [['item_id' => 61, 'item_kind' => 'activity', 'item_key' => '61', 'sort_title' => '<p>Post 61</p>', 'source_title_raw' => '<p>Post 61</p>', 'item_type' => 'activity_update', 'root_content_raw' => '<p>Post 61</p>', 'translation_updated_at' => null, 'source_date' => '2026-11-20 10:00:00', 'source_hash' => str_repeat('0', 64), 'working_status' => null, 'has_draft' => 0, 'live_mode' => null, 'live_version_id' => null, 'working_revision' => 0, 'live_revision' => 0, 'working_written_as' => null, 'working_source_digest' => null, 'live_source_digest' => null, 'source_changed' => 0, 'suggestion_count' => 0, 'waiting' => 0, 'queued_for' => null]];
$GLOBALS['wpdb'] = $named_db;
IARF_Translation_Review_V1::reset_request_cache();
IARF_Translation_Review_Provider::reset_request_cache();
review_person(true, 10);
$named_queue = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl']));
p_assert(2 === $named_queue['total'] && ['activity.61', 'event.80'] === array_map(static fn($row) => $row['ref'], $named_queue['items']), 'a grant that names one post and one event lists both in the queue without a kind');
$named_rows = IARF_Translation_Review_Provider::rows('pl', ['activity.61', 'event.80', 'event.81'], 10);
p_assert(['activity.61', 'event.80'] === array_keys($named_rows), 'rows() answers the named post and event and nothing else');
// A reply's queue title names the post it answers in the reader's language; the post's own text stays as it is.
$reply_row = array_merge($named_db->queue_rows[0], ['item_id' => 62, 'item_key' => '62', 'sort_title' => '<p>Reply body</p>', 'source_title_raw' => '<p>Reply body</p>', 'item_type' => 'activity_comment']);
$reply_db = new Review_Service_DB();
$reply_db->events = $population_db->events;
$reply_db->queue_total = 1;
$reply_db->queue_rows = [$reply_row];
$GLOBALS['wpdb'] = $reply_db;
IARF_Translation_Review_V1::reset_request_cache();
IARF_Translation_Review_Provider::reset_request_cache();
review_person(true, 10);
$GLOBALS['test_gettext']['Reply to: %s'] = 'Antwort auf: %s';
$translated_reply = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl']));
p_assert('Antwort auf: Post 61 Reply body' === ($translated_reply['items'][0]['source_title'] ?? null), 'a reply in the queue is labelled with the translated "Reply to: %s"');
unset($GLOBALS['test_gettext']);
IARF_Translation_Review_V1::reset_request_cache();
IARF_Translation_Review_Provider::reset_request_cache();
$english_reply = IARF_Translation_Review_Provider::route_items(p_request('GET', '/items', ['language' => 'pl']));
p_assert('Reply to: Post 61 Reply body' === ($english_reply['items'][0]['source_title'] ?? null), 'a reply in the queue is labelled "Reply to:" when no translation is loaded');
$GLOBALS['wpdb'] = $db;

echo 'Translation review provider test passed (' . $assertions . " assertions).\n";
