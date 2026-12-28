<?php
/** TR-63a2: subtitle items in the review workbench. The `subtitle` kind, snapshot rows, the passage cache and item read, intents, the outbox and its job, N3 additions and N4 notices, replaying the recorded Pandrator fixtures and asserting every request. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require __DIR__ . '/translation_review_fixture.php';

if (!function_exists('wp_remote_request')) {
    function wp_remote_request($url, $args = []) {
        $GLOBALS['test_http_requests'][] = ['url' => $url, 'args' => $args];
        if (!empty($GLOBALS['pandrator_die_on_post']) && 'POST' === ($args['method'] ?? 'GET')) throw new RuntimeException('Simulated request death during the send.');
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $route = ($args['method'] ?? 'GET') . ' ' . $path . ($query ? '?' . $query : '');
        $pages = $GLOBALS['pandrator_replay_pages'] ?? [];
        if ([] !== $pages && 'GET' === ($args['method'] ?? 'GET') && str_contains($path, '/translation-branches/') && str_ends_with($path, '/passages')) {
            parse_str($query, $query_params);
            $offset = (int) ($query_params['offset'] ?? 0);
            if (isset($pages[$offset])) {
                $fixture = $pages[$offset];
                $body = $fixture['response']['body'];
                return [
                    'headers' => $fixture['response']['headers'] ?? [],
                    'body' => is_string($body) ? $body : json_encode($body),
                    'response' => ['code' => $fixture['response']['status'], 'message' => 'fixture'],
                    'cookies' => [],
                ];
            }
        }
        $map = $GLOBALS['pandrator_replay_map'] ?? [];
        if (isset($map[$route])) {
            $fixture = $map[$route];
            if (isset($GLOBALS['pandrator_replay_mutate'])) $fixture = ($GLOBALS['pandrator_replay_mutate'])($fixture);
            $body = $fixture['response']['body'];
            return [
                'headers' => $fixture['response']['headers'] ?? [],
                'body' => is_string($body) ? $body : json_encode($body),
                'response' => ['code' => $fixture['response']['status'], 'message' => 'fixture'],
                'cookies' => [],
            ];
        }
        if (!empty($GLOBALS['pandrator_replay_any'])) {
            $fixture = $GLOBALS['pandrator_replay_any'];
            if (isset($GLOBALS['pandrator_replay_mutate'])) $fixture = ($GLOBALS['pandrator_replay_mutate'])($fixture);
            $body = $fixture['response']['body'];
            return [
                'headers' => $fixture['response']['headers'] ?? [],
                'body' => is_string($body) ? $body : json_encode($body),
                'response' => ['code' => $fixture['response']['status'], 'message' => 'fixture'],
                'cookies' => [],
            ];
        }
        return new WP_Error('http_request_failed', 'No fixture for ' . $route);
    }
    function wp_remote_retrieve_response_code($response) { return is_array($response) ? (int) ($response['response']['code'] ?? 0) : 0; }
    function wp_remote_retrieve_body($response) { return is_array($response) ? (string) ($response['body'] ?? '') : ''; }
    function wp_remote_retrieve_headers($response) { return is_array($response) ? (array) ($response['headers'] ?? []) : []; }
}
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url) {
        $qs = http_build_query($args, '', '&', PHP_QUERY_RFC3986);
        return $url . (str_contains($url, '?') ? '&' : '?') . $qs;
    }
}
if (!function_exists('esc_url_raw')) { function esc_url_raw($url) { return trim((string) $url); } }

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-settings.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-client.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-tool.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-outbox.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-pandrator-binding-service.php';
require __DIR__ . '/review-v1/conformance/class-translation-review-conformance-v1.php';

final class Subtitle_Test_Secrets implements IARF_Secret_Provider {
    public function get($purpose, $slot = 'current') {
        $values = ['pandrator_token' => 'pan_test_token_for_the_subtitle_test_0123456789'];
        $material = $values[$purpose] ?? '';
        if ('' === $material) return new WP_Error('integration_not_configured', 'not configured', ['status' => 503]);
        return new IARF_Secret_Material($purpose, $slot, 'test-key', $material);
    }
    public function metadata($purpose) {
        $configured = $this->get($purpose) instanceof IARF_Secret_Material;
        return ['purpose' => $purpose, 'environment' => 'test', 'current' => ['configured' => $configured, 'key_id' => 'test-key'], 'next' => ['configured' => false, 'key_id' => '']];
    }
}

$assertions = 0;
function s_assert(bool $condition, string $message): void {
    global $assertions;
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
}
function s_fixture(string $name): array {
    $path = dirname(__DIR__) . '/wp-content/plugins/iarf-network/tests/fixtures/pandrator/' . $name . '.json';
    $decoded = json_decode((string) file_get_contents($path), true);
    s_assert(is_array($decoded), "fixture {$name} must decode");
    return $decoded;
}
function s_replay(array $names): void {
    $GLOBALS['pandrator_replay_any'] = null;
    $GLOBALS['pandrator_replay_pages'] = [];
    $GLOBALS['test_http_requests'] = [];
    $map = [];
    foreach ($names as $name) {
        $fixture = s_fixture($name);
        $map[$fixture['request']['method'] . ' ' . $fixture['request']['path']] = $fixture;
    }
    $GLOBALS['pandrator_replay_map'] = $map;
}
function s_replay_any(string $name): void {
    $GLOBALS['pandrator_replay_map'] = [];
    $GLOBALS['pandrator_replay_pages'] = [];
    $GLOBALS['test_http_requests'] = [];
    $GLOBALS['pandrator_replay_any'] = s_fixture($name);
}
function s_request(int $index = 0): array {
    $requests = $GLOBALS['test_http_requests'] ?? [];
    s_assert(isset($requests[$index]), 'an HTTP request was made at index ' . $index);
    return $requests[$index];
}
function s_assert_request(array $request, string $method, string $path, ?array $body = null, ?string $key = null): void {
    s_assert($method === ($request['args']['method'] ?? 'GET'), "request method is {$method} (got " . ($request['args']['method'] ?? '?') . ')');
    $url = parse_url($request['url']);
    $actual = ($url['path'] ?? '') . (isset($url['query']) ? '?' . $url['query'] : '');
    s_assert($path === $actual, "request path is {$path} (got {$actual})");
    $headers = $request['args']['headers'] ?? [];
    s_assert(isset($headers['Authorization']) && str_starts_with($headers['Authorization'], 'Bearer '), 'the bearer token header is sent');
    if (null !== $key) s_assert(($headers['Idempotency-Key'] ?? '') === $key, 'the stored Idempotency-Key header is sent');
    if (null !== $body) {
        $actual_body = isset($request['args']['body']) ? json_decode((string) $request['args']['body'], true) : null;
        s_assert($body === $actual_body, 'request body matches (got ' . json_encode($actual_body) . ')');
    }
}
function s_request_obj(string $method, string $suffix, array $params = [], $body = null): WP_REST_Request {
    return new WP_REST_Request($method, '/iarf/v1/translation-review' . $suffix, $params, $body);
}
function s_error($value, string $code, string $message): void {
    s_assert(is_wp_error($value) && $value->get_error_code() === $code, $message . ' (got ' . (is_wp_error($value) ? $value->get_error_code() : 'a result') . ')');
}
function s_shape($validator, string $name, $value, string $message): void {
    $errors = $validator->validate($name, $value);
    s_assert([] === $errors, $message . ': ' . json_encode(array_slice($errors, 0, 5)) . ' in ' . json_encode($value));
}

$schema = json_decode((string) file_get_contents(__DIR__ . '/review-v1/schemas/review-v1.schema.json'), true, 64, JSON_THROW_ON_ERROR);
$validator = new IARF_Translation_Review_Conformance_V1($schema);

$GLOBALS['review_options']['iarf_pandrator_settings'] = ['enabled' => true, 'origin' => 'https://pandrator.example.test', 'notify_user_ids' => [7], 'account_map' => ['luke-pandrator-id' => 7]];
$GLOBALS['iarf_pandrator_client'] = new IARF_Pandrator_Client(IARF_Pandrator_Settings::get(), new Subtitle_Test_Secrets());

/* Seed: one course, two sessions, each bound in Polish to the fixture branch. */
$db = new Review_Service_DB();
$db->lms_ready = true;
$db->lms_courses = [
    11 => ['id' => 11, 'title' => 'Alpha Course', 'slug' => 'alpha', 'published_revision_id' => 1101, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
    12 => ['id' => 12, 'title' => 'Beta Course', 'slug' => 'beta', 'published_revision_id' => 1201, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
];
$db->lms_course_languages = [
    ['course_id' => 11, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202],
    ['course_id' => 12, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 0],
];
$db->lms_syllabus = [
    ['id' => 21, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Alpha Session'],
    ['id' => 22, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Alpha Second'],
    ['id' => 23, 'course_id' => 12, 'parent_id' => 0, 'title' => 'Beta Session'],
];
$s1 = s_fixture('s1-get-translation-project');
$project = $s1['response']['body']['project'];
$project_id = $project['id'];
$branch = $project['branches'][0];
$db->p_bindings = [
    ['id' => 31, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'source_track_id' => 501, 'source_hash' => str_repeat('a', 64), 'main_track_id' => 61, 'main_source_id' => 71, 'main_library_version_id' => 0, 'main_source_hash' => str_repeat('b', 64), 'pandrator_project_id' => '5fd9dac2-dd86-4631-9350-921100bef28d', 'translation_project_id' => $project_id, 'translation_project_revision' => (int) $project['revision'], 'source_content_hash' => $project['source_content_hash']],
    ['id' => 32, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 22, 'timeline_group' => 'original', 'source_track_id' => 502, 'source_hash' => str_repeat('a', 64), 'main_track_id' => 62, 'main_source_id' => 72, 'main_library_version_id' => 0, 'main_source_hash' => str_repeat('b', 64), 'pandrator_project_id' => '5fd9dac2-dd86-4631-9350-921100bef28d', 'translation_project_id' => $project_id, 'translation_project_revision' => (int) $project['revision'], 'source_content_hash' => $project['source_content_hash']],
];
$db->p_languages = [
    ['id' => 41, 'binding_id' => 31, 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => $branch['id'], 'branch_session_id' => $branch['session_id'], 'last_import_json' => null],
    ['id' => 42, 'binding_id' => 32, 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => $branch['id'], 'branch_session_id' => $branch['session_id'], 'last_import_json' => null],
];
$GLOBALS['wpdb'] = $db;
IARF_Translation_Review_Provider::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();

/* The kind registers, with the waiting feature. */
$providers = IARF_Translation_Review_Provider::filter_providers([]);
s_assert(1 === count($providers), 'the network provider registers');
$kinds = array_column($providers[0]['kinds'], null, 'kind');
s_assert(isset($kinds['subtitle']) && 'editor' === $kinds['subtitle']['opens'], 'the subtitle kind registers opening in the editor');
s_assert(in_array('waiting', $providers[0]['features'], true), 'the provider declares the waiting feature');
s_assert(['kind' => 'subtitle', 'key' => '501'] === IARF_Translation_Review_Provider::parse_ref('subtitle.501'), 'a subtitle ref parses to its source track');

/* Staff list the queue: one S1 per bound project refreshes the snapshot rows. */
review_person(true, 7);
s_replay(['s1-get-translation-project']);
$page = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_assert(is_array($page) && 2 === ($page['total'] ?? null), 'staff see both bound subtitle items: ' . json_encode($page));
s_assert_request(s_request(0), 'GET', '/api/v1/translation-projects/' . $project_id);
s_assert(1 === count($GLOBALS['test_http_requests']), 'one S1 call per bound project refreshes the queue');
$rows = [];
foreach ($page['items'] as $row) {
    s_shape($validator, 'item_row', $row, 'subtitle row ' . $row['ref'] . ' is valid');
    $rows[$row['ref']] = $row;
}
$row = $rows['subtitle.501'] ?? null;
s_assert(null !== $row, 'the first bound track has a row');
s_assert('subtitle' === $row['kind'] && 'editor' === $row['opens'], 'the row is an editor subtitle item');
s_assert('Alpha Session' === $row['source_title'], 'the row names the session in English');
s_assert([['ref' => 'course.11', 'label' => 'Alpha Course'], ['ref' => 'session.21', 'label' => 'Alpha Session']] === $row['within'], 'the row sits within its course and session');
s_assert('to_review' === $row['state'] && 'model' === $row['live']['mode'], 'the fixture head is a model live text to review');
s_assert(is_int($row['live']['version']) && $row['live']['version'] >= 1, 'the live text carries a version');
s_assert(false === $row['flags']['waiting'] && false === $row['flags']['has_draft'] && false === $row['flags']['submitted'], 'a fresh snapshot carries no draft, hand-in or wait');
s_assert(2 === count($db->p_items), 'one snapshot row is stored per bound language');

$summary = IARF_Translation_Review_Provider::route_summary(s_request_obj('GET', '/summary'));
s_shape($validator, 'summary', $summary, 'the summary is valid');
s_assert(in_array('waiting', $summary['features'], true), 'the summary declares waiting');
$s_kinds = array_column($summary['languages'][0]['kinds'] ?? [], null, 'kind');
s_assert(isset($s_kinds['subtitle']) && 2 === $s_kinds['subtitle']['total'] && 2 === $s_kinds['subtitle']['counts']['to_review'], 'summary counts the subtitle kind');

$provider_rows = IARF_Translation_Review_Provider::rows('pl', ['subtitle.501', 'subtitle.502'], 7);
s_assert(isset($provider_rows['subtitle.501'], $provider_rows['subtitle.502']), 'rows() answers the readable subtitle refs');

/* A session grant sees only its session's subtitle item; an unrelated member none. */
$GLOBALS['review_meta'][4300] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000004300', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'refs' => ['session.21']], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
IARF_Translation_Review_V1::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
review_person(true, 4300);
s_replay(['s1-get-translation-project']);
$scoped = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_assert(is_array($scoped) && 1 === ($scoped['total'] ?? null) && 'subtitle.501' === ($scoped['items'][0]['ref'] ?? ''), 'a session grant sees only its session subtitle item: ' . json_encode($scoped));

$GLOBALS['review_meta'][4242] = [];
IARF_Translation_Review_V1::reset_request_cache();
review_person(true, 4242);
$unrelated = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_error($unrelated, 'review_forbidden', 'an unrelated member may not list subtitle items');
s_assert([] === IARF_Translation_Review_Provider::rows('pl', ['subtitle.501'], 4242), 'rows() answers nothing to an unrelated member');
review_person(true, 7);

/* ---- Slice 2: the passage cache and the item read ---- */
function s_fresh_db($seed): Review_Service_DB {
    $fresh = clone $seed;
    $fresh->p_items = [];
    $fresh->p_cache = [];
    $fresh->p_versions = [];
    $fresh->p_outbox = [];
    $fresh->p_imports = [];
    $fresh->lms_media_tracks = [
        ['id' => 61, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'role' => 'main', 'timeline_group' => 'original', 'language_code' => 'en'],
        ['id' => 62, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 22, 'role' => 'main', 'timeline_group' => 'original', 'language_code' => 'en'],
    ];
    $fresh->lms_media_sources = [
        ['id' => 71, 'track_id' => 61, 'provider' => 'youtube', 'provider_ref' => 'dQw4w9WgXcQ', 'library_version_id' => 0, 'source_url' => '', 'is_default' => 1, 'readiness_status' => 'ready'],
        ['id' => 72, 'track_id' => 62, 'provider' => 'gdrive', 'provider_ref' => '', 'library_version_id' => 77, 'source_url' => '', 'is_default' => 1, 'readiness_status' => 'ready'],
    ];
    $fresh->lms_library_versions = [
        77 => ['id' => 77, 'file_type' => 'video/mp4', 'version_role' => 'main', 'original_filename' => 'session.mp4'],
    ];
    $GLOBALS['wpdb'] = $fresh;
    IARF_Translation_Review_Provider::reset_request_cache();
    IARF_LMS_Translation_Access::reset_cache();
    IARF_Pandrator_Subtitle_Store::reset_cache();
    return $fresh;
}

$db = s_fresh_db($db);
review_person(true, 7);
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$GLOBALS['test_http_requests'] = [];
$item = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(is_array($item), 'the subtitle item opens: ' . json_encode($item));
s_shape($validator, 'item', $item, 'the subtitle item is valid');
s_assert(4 === $item['passages_total'] && 4 === count($item['passages']), 'all four passages are read across the S2 pages');
$first = $item['passages'][0];
s_assert('p000001' === $first['key'] && 500 === $first['start_ms'] && 2000 === $first['end_ms'], 'the first passage carries its times');
s_assert('Hello from the source.' === $first['source'] && 'Witaj ze źródła.' === $first['live'] && null === $first['working'], 'the first passage pairs English and live Polish');
s_assert(IARF_Translation_Record::fingerprint('text', 'Hello from the source.') === $first['fingerprint'], 'the fingerprint is of the English passage');
s_assert(false === $first['source_changed'] && false === $first['live_changed'], 'a fresh head passage is unchanged');
s_assert(1 === preg_match('/^[a-f0-9]{64}$/D', $item['source_hash']), 'the item carries a 64-hex source hash');
s_assert('en' === $item['source_language'] && 'pl' === $item['language'], 'the item names its languages');
s_assert(['kind' => 'youtube', 'youtube_id' => 'dQw4w9WgXcQ', 'src' => null, 'offset_ms' => 0] === $item['media'], 'the media descriptor is the course recording on YouTube');
s_assert(2 === count($GLOBALS['test_http_requests']), 'the first read pages through S2');
s_assert_request(s_request(0), 'GET', '/api/v1/translation-branches/' . $branch['id'] . '/passages?offset=0&limit=200');
s_assert_request(s_request(1), 'GET', '/api/v1/translation-branches/' . $branch['id'] . '/passages?offset=2&limit=200&artifact_id=f2637aba-d310-476d-9ac4-0587eff7217d');
s_assert(1 === count($db->p_cache), 'the head passages are cached');
$cached = json_decode((string) $db->p_cache[0]['passages_json'], true);
s_assert(4 === count($cached) && 'p000004' === $cached[3]['id'], 'the cache holds every passage of the head');
s_assert(1 === count($db->p_versions) && null !== $db->p_versions[0]['passages_json'], 'the live version records the head passages');

/* A later read asks only which artifact is the head (one S1), then serves the cache. */
s_replay(['s1-get-translation-project']);
$item2 = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl', 'from' => 2, 'limit' => 2]));
s_assert(is_array($item2) && 4 === $item2['passages_total'] && 2 === count($item2['passages']) && 'p000003' === $item2['passages'][0]['key'], 'passages page from the cache');
s_assert(1 === count($GLOBALS['test_http_requests']), 'a cached read asks only S1 for the head');
s_assert_request(s_request(0), 'GET', '/api/v1/translation-projects/' . $project_id);
s_assert($item['source_hash'] === $item2['source_hash'], 'the source hash is stable across reads');

/* Offline with a cache: the item opens as last read. */
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$GLOBALS['test_http_requests'] = [];
$item3 = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(is_array($item3) && 4 === $item3['passages_total'], 'offline with a cache the item still opens');

/* Offline and never read: review_unavailable. */
$db_off = s_fresh_db($db);
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$never = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_error($never, 'review_unavailable', 'offline and never read answers review_unavailable');

/* A Drive recording is served as a same-origin path; audio stays audio. */
$db_media = s_fresh_db($db);
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$media_item = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.502', ['ref' => 'subtitle.502', 'language' => 'pl']));
s_assert(is_array($media_item) && null !== $media_item['media'], 'the second item opens with media');
s_assert('video' === $media_item['media']['kind'] && null === $media_item['media']['youtube_id'], 'a Drive recording is video with no YouTube id');
s_assert(str_starts_with((string) $media_item['media']['src'], '/') && !str_starts_with((string) $media_item['media']['src'], '//') && str_contains((string) $media_item['media']['src'], 'free-library/v1/downloads/version/77'), 'the Drive source is a same-origin delivery path');
s_assert(0 === $media_item['media']['offset_ms'], 'the passage clock starts at the recording start');

/* ---- Slice 3: intents, working text, publishing and the outbox ---- */
function s_intent(string $ref, array $body) {
    return IARF_Translation_Review_Provider::route_intent(s_request_obj('POST', '/items/' . $ref, ['ref' => $ref], $body));
}
function s_sent(array $item, string $key, string $text): array {
    foreach ($item['passages'] as $passage) if ($passage['key'] === $key) return ['key' => $key, 'fingerprint' => $passage['fingerprint'], 'text' => $text];
    throw new RuntimeException('no passage ' . $key);
}
function s_seed_read($seed): array {
    $db = s_fresh_db($seed);
    $GLOBALS['review_meta'][201] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
        'id' => 'g000000000201', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'refs' => ['session.21', 'session.22']], 'expires_at' => null,
        'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
    ]]])];
    IARF_Translation_Review_V1::reset_request_cache();
    $GLOBALS['pandrator_replay_any'] = null;
    $GLOBALS['pandrator_replay_map'] = [];
    $GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
    review_person(true, 7);
    $item = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
    s_assert(is_array($item), 'seed read opens the item');
    return [$db, $item];
}
function s_working($db): ?array {
    $row = $db->p_items[0] ?? null;
    return null === $row || empty($row['working_json']) ? null : json_decode((string) $row['working_json'], true);
}

/* Save, then publish as a person: applied in full through S3. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$rev = $item['revision'];
$saved = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $rev, 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]]);
s_assert(is_array($saved) && 'saved' === ($saved['result'] ?? ''), 'a save stores the working text: ' . json_encode($saved));
s_assert($rev + 1 === $saved['item']['revision'], 'a save raises the revision by one');
$working = s_working($db);
s_assert('person' === ($working['written_as'] ?? '') && 201 === (int) ($working['written_by'] ?? 0) && 'Witaj poprawione.' === ($working['texts']['p000001'] ?? ''), 'the working text is the person\'s');
s_replay(['s1-get-translation-project']);
$draft = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(true === $draft['flags']['has_draft'] && 'Witaj poprawione.' === $draft['passages'][0]['working'], 'the draft shows over the live text');

$GLOBALS['review_hooks'] = [];
s_replay(['s3-passages-applied']);
$published = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $rev + 1, 'passages' => []]);
s_assert(is_array($published) && 'published' === ($published['result'] ?? ''), 'publish as a person applies: ' . json_encode($published));
s_assert(!isset($published['passages']), 'a full application carries no refused passages');
s_assert(1 === count($GLOBALS['test_http_requests']), 'publish sends once at once');
$entry = $db->p_outbox[0];
s_assert('done' === $entry['state'] && 1 === (int) $entry['attempts'], 'the outbox entry is done after one attempt');
$body = json_decode($entry['body_json'], true);
s_assert_request(s_request(0), 'POST', '/api/v1/translation-branches/' . $branch['id'] . '/passages', $body, $entry['idempotency_key']);
s_assert('f2637aba-d310-476d-9ac4-0587eff7217d' === $body['expected_head_artifact_id'] && 1 === $body['expected_head_revision'] && 'passages' === $body['rebase'], 'the S3 body guards the head it was based on');
s_assert([['id' => 'p000001', 'expected_text_sha256' => '67d67928bc38e259905d394729bbc92426cfee329ac4b033c9c195a215a27c88'] + ['text' => 'Witaj poprawione.']] === $body['passages'] || '67d67928bc38e259905d394729bbc92426cfee329ac4b033c9c195a215a27c88' === ($body['passages'][0]['expected_text_sha256'] ?? ''), 'the passage guard is the live text hash');
s_assert('wp-user:201' === $body['on_behalf_of']['subject'] && 'person' === $body['on_behalf_of']['written_as'], 'attribution names the person');
s_assert('reviewed' === $published['item']['state'] && 'review' === $published['item']['live']['mode'] && 201 === ($published['item']['live']['reviewed_by']['id'] ?? null), 'the applied text is reviewed by its person');
s_assert(null === s_working($db), 'an applied publication clears the working text');
$last_hook = end($GLOBALS['review_hooks']);
s_assert('published' === ($last_hook[1][1] ?? '') && 201 === ($last_hook[1][2] ?? null), 'the item hook fires published for the publisher');

/* A person publish that cannot send is queued, waits, and can be taken back. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$GLOBALS['test_http_requests'] = [];
$queued_body = ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]];
$queued = s_intent('subtitle.501', $queued_body);
s_assert(is_array($queued) && 'queued' === ($queued['result'] ?? ''), 'offline publish is accepted and queued: ' . json_encode($queued));
s_assert(true === $queued['item']['flags']['waiting'] && false === $queued['item']['flags']['has_draft'], 'the queued item waits with no draft flag');
s_assert('waiting' === $db->p_outbox[0]['state'] && 1 === count($db->p_outbox), 'one waiting entry is stored');
$again = s_intent('subtitle.501', $queued_body);
s_assert(is_array($again) && 'queued' === ($again['result'] ?? '') && 1 === count($db->p_outbox), 'a resent identical publish queues again without a second entry');
$blocked = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'] + 1, 'passages' => [s_sent($item, 'p000002', 'Inne.')]]);
s_error($blocked, 'review_waiting', 'a waiting item takes no other writes');
$taken = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => $item['source_hash'], 'revision' => $queued['item']['revision']]);
s_assert(is_array($taken) && 'saved' === ($taken['result'] ?? ''), 'take_back returns the queued text: ' . json_encode($taken));
s_assert('cancelled' === $db->p_outbox[0]['state'], 'the entry is cancelled');
s_assert(false === $taken['item']['flags']['waiting'] && true === $taken['item']['flags']['has_draft'], 'the text is a draft again');

/* take_back while the entry is being sent is refused. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$queued = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]]);
$db->p_outbox[0]['state'] = 'sending';
$refused = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => $item['source_hash'], 'revision' => $queued['item']['revision']]);
s_error($refused, 'review_being_applied', 'take_back while sending is refused as being applied');

/* Applied in part: the rest goes in, the conflict stays as a draft. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay(['s3-passages-applied-in-part']);
$part = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Konfliktowa.'), s_sent($item, 'p000002', 'Druga poprawiona.')]]);
s_assert(is_array($part) && 'published' === ($part['result'] ?? ''), 'a partial application still publishes: ' . json_encode($part));
s_assert([['key' => 'p000001', 'reason' => 'live_changed', 'text' => 'Konfliktowa.', 'placed' => 'p000001']] === ($part['passages'] ?? null), 'the passage changed on both sides comes back');
s_assert(true === $part['item']['flags']['has_draft'], 'the item keeps its draft');
$working = s_working($db);
s_assert('Konfliktowa.' === ($working['texts']['p000001'] ?? '') && !isset($working['texts']['p000002']), 'only the returned passage stays in the working text');
s_assert('returned' === $db->p_outbox[0]['state'], 'a partial entry is returned');

/* Nothing applied: 409 review_conflict and nothing written live. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay(['s3-passages-head-moved']);
$nothing = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Konfliktowa.'), s_sent($item, 'p000002', 'Druga poprawiona.')]]);
s_error($nothing, 'review_conflict', 'nothing applied answers review_conflict');
$refused = $nothing->get_error_data()['passages'] ?? [];
s_assert([['key' => 'p000001', 'reason' => 'live_changed', 'text' => 'Konfliktowa.', 'placed' => 'p000001']] === $refused, 'the conflict names the passage that moved');
s_assert('returned' === $db->p_outbox[0]['state'], 'a nothing-applied entry is returned');

/* Hand in, return, accept. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$handed = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'submit', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'note' => 'Proszę sprawdzić.', 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]]);
s_assert(is_array($handed) && 'handed_in' === ($handed['result'] ?? '') && true === $handed['item']['flags']['submitted'], 'submit hands in: ' . json_encode($handed));
review_person(true, 7);
$returned = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'return', 'source_hash' => $item['source_hash'], 'revision' => $handed['item']['revision'], 'note' => 'Jeszcze raz.']);
s_assert(is_array($returned) && 'returned' === ($returned['result'] ?? '') && false === $returned['item']['flags']['submitted'] && 'Jeszcze raz.' === ($returned['item']['returned']['note'] ?? ''), 'return sends it back with its note');

[$db, $item] = s_seed_read($db);
review_person(true, 201);
$handed = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'submit', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Wtaj poprawione.')]]);
review_person(true, 7);
s_replay(['s3-passages-applied']);
$accepted = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'accept', 'source_hash' => $item['source_hash'], 'revision' => $handed['item']['revision'], 'passages' => []]);
s_assert(is_array($accepted) && 'accepted' === ($accepted['result'] ?? ''), 'accept publishes the hand-in: ' . json_encode($accepted));
s_assert(7 === ($accepted['item']['live']['reviewed_by']['id'] ?? null) && 201 === (int) ($db->p_versions[array_key_last($db->p_versions)]['written_by'] ?? 0), 'the accepted version names its writer and acceptor');
s_assert(false === $accepted['item']['flags']['submitted'], 'acceptance clears the hand-in');

/* A check records on the live version without moving the revision; a model's write over a person's passage is refused. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay(['s3-passages-applied']);
$published = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]]);
$live_version = $published['item']['live']['version'];
$rev_before = $published['item']['revision'];
review_person(false, 7);
$checked = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'check', 'source_hash' => $item['source_hash'], 'version' => $live_version, 'doubts' => ['p000002'], 'note' => 'Druga linijka.', 'worker' => 'drugi-model']);
s_assert(is_array($checked) && 'checked' === ($checked['result'] ?? ''), 'a check records: ' . json_encode($checked));
s_assert(['p000002'] === ($checked['item']['machine_checked']['doubts'] ?? null) && 'drugi-model' === ($checked['item']['machine_checked']['worker'] ?? ''), 'the check names its doubts');
s_assert($rev_before === $checked['item']['revision'], 'a check never moves the revision');
$model_blocked = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'model', 'source_hash' => $item['source_hash'], 'revision' => $rev_before, 'passages' => [s_sent($item, 'p000001', 'Modelowa.')]]);
s_error($model_blocked, 'review_person_version_present', 'a model cannot overwrite a person\'s passage');
s_replay(['s3-passages-applied']);
$model_ok = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'model', 'replace_person_version' => true, 'source_hash' => $item['source_hash'], 'revision' => $rev_before, 'passages' => [s_sent($item, 'p000001', 'Modelowa.')]]);
s_assert(is_array($model_ok) && 'published' === ($model_ok['result'] ?? '') && 'model' === ($model_ok['item']['live']['mode'] ?? '') && 'to_review' === $model_ok['item']['state'], 'with replace_person_version a model publishes over it');

/* Mark reviewed, discard and withdraw. */
[$db, $item] = s_seed_read($db);
review_person(true, 7);
$confirmed = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'mark_reviewed', 'source_hash' => $item['source_hash'], 'revision' => $item['revision']]);
s_assert(is_array($confirmed) && 'confirmed' === ($confirmed['result'] ?? '') && 'reviewed' === $confirmed['item']['state'] && 7 === ($confirmed['item']['live']['reviewed_by']['id'] ?? null), 'mark_reviewed confirms the live text');

[$db, $item] = s_seed_read($db);
review_person(true, 201);
$saved = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000002', 'Szkic.')]]);
$discarded = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'discard', 'source_hash' => $item['source_hash'], 'revision' => $saved['item']['revision']]);
s_assert(is_array($discarded) && 'discarded' === ($discarded['result'] ?? '') && null === s_working($db), 'discard deletes the working text');
review_person(false, 7);
$withdraw_blocked = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'withdraw', 'source_hash' => $item['source_hash'], 'revision' => $discarded['item']['revision']]);
s_assert(is_array($withdraw_blocked) && 'withdrawn' === ($withdraw_blocked['result'] ?? '') && null === $withdraw_blocked['item']['live'] && 'missing' === $withdraw_blocked['item']['state'], 'withdraw takes the translation off: ' . json_encode($withdraw_blocked));

/* ---- Slice 4: the outbox job ---- */
function s_queue_publish($seed, string $text = 'Witaj poprawione.'): array {
    [$db, $item] = s_seed_read($seed);
    review_person(true, 201);
    $GLOBALS['pandrator_replay_map'] = [];
    $GLOBALS['pandrator_replay_pages'] = [];
    $GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
    $queued = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', $text)]]);
    s_assert(is_array($queued) && 'queued' === ($queued['result'] ?? ''), 'the seed publication queues offline');
    $db->p_outbox[0]['next_attempt_at'] = null; // The job runs after the retry interval.
    return [$db, $item, $db->p_outbox[0]];
}

/* The job probes once per project, then applies with the stored key. */
[$db, $item, $entry] = s_queue_publish($db);
$key = $entry['idempotency_key'];
$GLOBALS['review_hooks'] = [];
s_replay(['s1-get-translation-project', 's3-passages-applied']);
$round = IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert(1 === ($round['processed'] ?? null), 'the round processes the waiting entry: ' . json_encode($round));
s_assert(2 === count($GLOBALS['test_http_requests']), 'one S1 probe and one S3 send');
s_assert_request(s_request(0), 'GET', '/api/v1/translation-projects/' . $project_id);
s_assert_request(s_request(1), 'POST', '/api/v1/translation-branches/' . $branch['id'] . '/passages', json_decode($db->p_outbox[0]['body_json'], true), $key);
s_assert('done' === $db->p_outbox[0]['state'], 'the job applies the entry');
s_replay(['s1-get-translation-project']);
/* Pandrator now selects the head that the apply produced, as it does in life. */
$applied_project = s_fixture('s1-get-translation-project');
foreach ($applied_project['response']['body']['project']['branches'] as $i => $applied_branch) {
    if ((string) ($applied_branch['id'] ?? '') === (string) $branch['id']) $applied_project['response']['body']['project']['branches'][$i]['selected_translation']['artifact_id'] = 'cc9e8127-7af9-43ce-b651-db1e5b39c8cf';
}
$GLOBALS['pandrator_replay_map']['GET /api/v1/translation-projects/' . $project_id] = $applied_project;
$after = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(false === $after['flags']['waiting'] && 'reviewed' === $after['state'], 'the item leaves waiting once applied');
$published_hooks = array_values(array_filter($GLOBALS['review_hooks'], static fn($h) => ($h[1][1] ?? '') === 'published'));
s_assert(1 === count($published_hooks) && 201 === ($published_hooks[0][1][2] ?? null), 'the later application fires published for the publisher');
s_assert(isset($published_hooks[0][1][3]['at']) && $published_hooks[0][1][3]['at'] === IARF_Pandrator_Subtitle_Store::iso($entry['created_at']), 'the hook carries the original act time');

/* A replayed key after an unknown outcome creates no second version. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay(['s3-passages-replayed-key']);
$applied = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Konfliktowa.'), s_sent($item, 'p000002', 'Druga poprawiona.')]]);
s_assert('published' === ($applied['result'] ?? ''), 'the first send applies');
$versions_before = count($db->p_versions);
$db->p_outbox[0]['state'] = 'waiting';
$db->p_outbox[0]['finished_at'] = null;
s_replay(['s1-get-translation-project', 's3-passages-replayed-key']);
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('returned' === $db->p_outbox[0]['state'] && $versions_before === count($db->p_versions), 'the replayed key finishes without a second version');

/* 503 starting on the probe: Retry-After is honoured and nothing is sent. */
[$db, $item, $entry] = s_queue_publish($db);
$before = time();
s_replay_any('error-503-starting');
$round = IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert(0 === ($round['processed'] ?? -1), 'a starting Pandrator processes nothing');
s_assert(1 === count($GLOBALS['test_http_requests']), 'only the probe was sent');
$next = strtotime((string) $db->p_outbox[0]['next_attempt_at']);
s_assert($next >= $before && $next <= $before + 120, 'the next attempt honours Retry-After (got ' . $db->p_outbox[0]['next_attempt_at'] . ')');

/* A tunnel 5xx on the send leaves the entry waiting with its error. */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('s1-get-translation-project');
$GLOBALS['test_http_requests'] = [];
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('waiting' === $db->p_outbox[0]['state'] && '' !== (string) $db->p_outbox[0]['last_error_code'], 'a tunnel failure reschedules the entry');

/* 401 stops the outbox: the next entry is untouched. */
[$db, $item, $entry1] = s_queue_publish($db);
review_person(true, 201);
s_replay(['s1-get-translation-project']);
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$item502 = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.502', ['ref' => 'subtitle.502', 'language' => 'pl']));
s_assert(is_array($item502), 'the second item opens');
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$queued2 = s_intent('subtitle.502', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item502['source_hash'], 'revision' => $item502['revision'], 'passages' => [s_sent($item502, 'p000001', 'Druga.')]]);
s_assert('queued' === ($queued2['result'] ?? ''), 'the second publication queues behind the first');
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-401-invalid-token');
$GLOBALS['test_http_requests'] = [];
IARF_Pandrator_Subtitle_Outbox::process_round();
$sends = array_values(array_filter($GLOBALS['test_http_requests'], static fn($r) => ($r['args']['method'] ?? '') === 'POST'));
s_assert(1 === count($sends), 'a refused token stops the outbox after one send');
s_assert('authentication_required' === (string) $db->p_outbox[0]['last_error_code'], 'the refusal is recorded on the entry');
s_assert(0 === (int) $db->p_outbox[1]['attempts'], 'the later entry was never attempted');

/* 422 fails the entry and the text comes back as a draft. */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-422-passage-invalid');
$GLOBALS['review_hooks'] = [];
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('failed' === $db->p_outbox[0]['state'], 'a 422 fails the entry');
$working = s_working($db);
s_assert('Witaj poprawione.' === ($working['texts']['p000001'] ?? ''), 'the refused text is back as a draft');
$saved_hooks = array_values(array_filter($GLOBALS['review_hooks'], static fn($h) => ($h[1][1] ?? '') === 'saved'));
s_assert(1 === count($saved_hooks), 'the failure fires saved (activity only)');

/* Order per branch: entries are sent in the order they were queued. */
[$db, $item, $entry1] = s_queue_publish($db);
$key1 = $entry1['idempotency_key'];
review_person(true, 201);
s_replay(['s1-get-translation-project']);
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$item502 = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.502', ['ref' => 'subtitle.502', 'language' => 'pl']));
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$queued2 = s_intent('subtitle.502', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item502['source_hash'], 'revision' => $item502['revision'], 'passages' => [s_sent($item502, 'p000002', 'Druga poprawiona.')]]);
s_assert('queued' === ($queued2['result'] ?? ''), 'the second publication queues');
$key2 = $db->p_outbox[1]['idempotency_key'];
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_pages'] = [];
s_replay(['s1-get-translation-project', 's3-passages-applied']);
IARF_Pandrator_Subtitle_Outbox::process_round();
$sent_keys = array_map(static fn($r) => $r['args']['headers']['Idempotency-Key'] ?? null, array_values(array_filter($GLOBALS['test_http_requests'], static fn($r) => ($r['args']['method'] ?? '') === 'POST')));
s_assert([$key1, $key2] === $sent_keys, 'entries for one branch go in queue order');
s_assert('done' === $db->p_outbox[0]['state'] && 'done' === $db->p_outbox[1]['state'], 'both entries are applied in order');

/* A gone passage comes back under the passage now covering its start. */
[$db, $item, $entry] = s_queue_publish($db, 'Konfliktowa.');
// Queue a second passage on the same entry by hand: rebuild its body from the stored one plus p000002.
$body = json_decode($db->p_outbox[0]['body_json'], true);
$body['passages'][] = ['id' => 'p000002', 'expected_text_sha256' => '3e7e17d9de792d57757a4801d432553b59ecb801ceb2a9277d02843bcc9262fb', 'text' => 'Druga poprawiona.'];
$db->p_outbox[0]['body_json'] = json_encode($body);
$working = s_working($db);
$working['texts']['p000002'] = 'Druga poprawiona.';
$db->p_items[0]['working_json'] = json_encode($working);
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_any'] = s_fixture('s3-passages-applied-in-part');
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture) {
    $fixture['response']['body']['conflicts'][0]['reason'] = 'gone';
    $fixture['response']['body']['conflicts'][0]['current_text'] = null;
    $fixture['response']['body']['conflicts'][0]['current_sha256'] = null;
    return $fixture;
};
IARF_Pandrator_Subtitle_Outbox::process_round();
$GLOBALS['pandrator_replay_mutate'] = null;
s_assert('returned' === $db->p_outbox[0]['state'], 'the gone passage is returned');
$working = s_working($db);
s_assert('Konfliktowa.' === ($working['texts']['p000002'] ?? '') && !isset($working['texts']['p000001']), 'the gone text sits under the covering passage: ' . json_encode($working));

/* ---- Slice 5: N3 status waiting entries and pandrator_retry ---- */
[$db, $item, $entry] = s_queue_publish($db);
$binding_service = new IARF_LMS_Pandrator_Binding_Service($GLOBALS['iarf_pandrator_client']);
$status = $binding_service->status();
s_assert(is_array($status) && 1 === count($status['waiting_entries'] ?? []), 'status gains the waiting entries: ' . json_encode($status['waiting_entries'] ?? null));
$waiting_entry = $status['waiting_entries'][0];
s_assert(1 === (int) $waiting_entry['attempts'] && '' !== (string) $waiting_entry['last_error_code'] && (int) $entry['id'] === (int) $waiting_entry['id'], 'the waiting entry carries its attempts and last error');
s_assert('subtitle.501' === $waiting_entry['item_ref'] && 'pl' === $waiting_entry['language_code'], 'the waiting entry names its item and language');

$GLOBALS['test_http_requests'] = [];
$refused_retry = $binding_service->retry( (int) $entry['id'], 201 );
s_assert(is_wp_error($refused_retry) && 'forbidden' === $refused_retry->get_error_code(), 'retry is staff only');
s_assert([] === $GLOBALS['test_http_requests'] && 'waiting' === $db->p_outbox[0]['state'], 'a refused retry sends nothing');

$missing_retry = $binding_service->retry( 99999, 7 );
s_assert(is_wp_error($missing_retry) && 'pandrator_entry_not_found' === $missing_retry->get_error_code(), 'retry of an unknown entry is not found');

s_replay(['s1-get-translation-project', 's3-passages-applied']);
$retried = $binding_service->retry( (int) $entry['id'], 7 );
s_assert(is_array($retried) && 1 === ($retried['processed'] ?? null), 'retry sends at once: ' . json_encode($retried));
s_assert('done' === $db->p_outbox[0]['state'], 'the retried entry is applied');
s_assert([] === ($retried['waiting_entries'] ?? [1]), 'nothing waits after the retry');

/* ---- Slice 6: N4 notices ---- */
if (!function_exists('iarf_notification_schedule_action')) {
    function iarf_notification_schedule_action($hook, $args, $delay = 0, $group = 'iarf-notifications') {
        $GLOBALS['pandrator_notice_jobs'][] = [$hook, $args, (int) $delay];
        return true;
    }
}
if (!function_exists('iarf_notification_deliver_once')) {
    function iarf_notification_deliver_once($source_type, $source_id, $recipient_id, $channel, $callback) {
        $GLOBALS['pandrator_deliveries'][] = [$source_type, $source_id, $recipient_id, $channel];
        return (bool) $callback();
    }
}
if (!function_exists('bp_notifications_add_notification')) {
    function bp_notifications_add_notification($data) {
        $id = count($GLOBALS['pandrator_bp_notifications'] ?? []) + 1;
        $GLOBALS['pandrator_bp_notifications'][$id] = $data;
        return $id;
    }
    function bp_notifications_update_meta($id, $key, $value) { $GLOBALS['pandrator_bp_meta'][$id][$key] = $value; return true; }
    function bp_notifications_get_meta($id, $key, $single = false) { return $GLOBALS['pandrator_bp_meta'][$id][$key] ?? null; }
}
if (!function_exists('iarf_send_notification_email')) {
    function iarf_send_notification_email($args) { $GLOBALS['pandrator_emails'][] = $args; return true; }
}
if (!function_exists('is_email')) {
    function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : false; }
}
if (!function_exists('_n')) {
    function _n($single, $plural, $count, $domain = null) { return 1 === (int) $count ? $single : $plural; }
}
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/class-pandrator-subtitle-notices.php';
function s_notice_jobs(string $kind): array {
    return array_values(array_filter($GLOBALS['pandrator_notice_jobs'] ?? [], static fn($j) => ($j[0] ?? '') === 'iarf_pandrator_subtitle_deliver' && ($j[1][0]['kind'] ?? '') === $kind));
}
function s_notice_reset(): void {
    $GLOBALS['pandrator_notice_jobs'] = [];
    $GLOBALS['pandrator_emails'] = [];
    $GLOBALS['pandrator_bp_notifications'] = [];
    $GLOBALS['pandrator_bp_meta'] = [];
    $GLOBALS['pandrator_deliveries'] = [];
}

/* Applied by the job: the person hears in-app, staff hear ready by email. */
[$db, $item, $entry] = s_queue_publish($db);
s_notice_reset();
s_replay(['s1-get-translation-project', 's3-passages-applied']);
IARF_Pandrator_Subtitle_Outbox::process_round();
$applied_jobs = s_notice_jobs('subtitles_applied');
$ready_jobs = s_notice_jobs('subtitles_ready');
s_assert(1 === count($applied_jobs) && 201 === ($applied_jobs[0][1][0]['recipient_id'] ?? null), 'the publisher gets the applied notice');
s_assert(1 === count($ready_jobs) && 7 === ($ready_jobs[0][1][0]['recipient_id'] ?? null), 'the staff in notify_user_ids get the ready notice');
foreach (array_merge($applied_jobs, $ready_jobs) as $job) IARF_Pandrator_Subtitle_Notices::deliver($job[1][0]);
s_assert(1 === count($GLOBALS['pandrator_emails'] ?? []) && str_contains((string) $GLOBALS['pandrator_emails'][0]['content'], 'Alpha Session'), 'the ready email names the session');
s_assert(2 === count($GLOBALS['pandrator_bp_notifications'] ?? []), 'both notices arrive in-app');
$formatted = IARF_Pandrator_Subtitle_Notices::format_snapshot(1, 'pandrator_subtitle_subtitles_applied');
s_assert(str_contains($formatted['text'], 'Alpha Session') && str_contains($formatted['text'], 'now applied'), 'the in-app snapshot formats: ' . $formatted['text']);

/* Returned in part by the job: the person hears by email and in-app. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$queued = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Konfliktowa.'), s_sent($item, 'p000002', 'Druga poprawiona.')]]);
s_assert('queued' === ($queued['result'] ?? ''), 'the two-passage publish queues');
$db->p_outbox[0]['next_attempt_at'] = null;
s_notice_reset();
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_any'] = s_fixture('s3-passages-applied-in-part');
IARF_Pandrator_Subtitle_Outbox::process_round();
$returned_jobs = s_notice_jobs('subtitles_returned');
s_assert(1 === count($returned_jobs) && 201 === ($returned_jobs[0][1][0]['recipient_id'] ?? null), 'the publisher gets the returned notice');
IARF_Pandrator_Subtitle_Notices::deliver($returned_jobs[0][1][0]);
s_assert(1 === count($GLOBALS['pandrator_emails']) && str_contains((string) $GLOBALS['pandrator_emails'][0]['content'], 'changed 1 passage'), 'the returned email counts the passages: ' . ($GLOBALS['pandrator_emails'][0]['content'] ?? ''));

/* A 422 in the job fails the entry and tells the person and staff. */
[$db, $item, $entry] = s_queue_publish($db);
s_notice_reset();
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-422-passage-invalid');
IARF_Pandrator_Subtitle_Outbox::process_round();
$failed_jobs = s_notice_jobs('subtitles_returned');
$failed_recipients = array_map(static fn($j) => (int) ($j[1][0]['recipient_id'] ?? 0), $failed_jobs);
sort($failed_recipients);
s_assert([7, 201] === $failed_recipients && 'failed' === ($failed_jobs[0][1][0]['snapshot']['variant'] ?? ''), 'a failed entry tells the person and staff');

/* A refused token tells staff at once, by email only. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay_any('error-401-invalid-token');
s_notice_reset();
$token_queued = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]]);
s_assert('queued' === ($token_queued['result'] ?? ''), 'a refused token still queues');
$token_jobs = s_notice_jobs('pandrator_unreachable');
s_assert(1 === count($token_jobs) && 7 === ($token_jobs[0][1][0]['recipient_id'] ?? null) && 'token' === ($token_jobs[0][1][0]['snapshot']['variant'] ?? ''), 'staff are told at once when the token is refused');
$s_notice_reset_jobs = $GLOBALS['pandrator_notice_jobs'] ?? [];
IARF_Pandrator_Subtitle_Notices::deliver($token_jobs[0][1][0]);
s_assert(1 === count($GLOBALS['pandrator_emails'] ?? []) && [] === ($GLOBALS['pandrator_bp_notifications'] ?? []), 'the token notice is email only');

/* Unreachable for 24 hours with something waiting tells staff. */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['review_options']['iarf_pandrator_connection_state'] = ['last_contact' => gmdate('Y-m-d\TH:i:s\Z', time() - 90000), 'last_failure' => null, 'outage_since' => gmdate('Y-m-d\TH:i:s\Z', time() - 90000)];

s_notice_reset();
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
IARF_Pandrator_Subtitle_Outbox::process_round();
$day_jobs = array_values(array_filter(s_notice_jobs('pandrator_unreachable'), static fn($j) => ($j[1][0]['snapshot']['variant'] ?? '') === 'day'));
s_assert(1 === count($day_jobs) && 7 === ($day_jobs[0][1][0]['recipient_id'] ?? null), 'staff are told after 24 hours unreachable with work waiting');
unset($GLOBALS['review_options']['iarf_pandrator_connection_state']);

/* A quiet site that was last reached a day ago, and fails once now, has not been unreachable for 24 hours. */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['review_options']['iarf_pandrator_connection_state'] = ['last_contact' => gmdate('Y-m-d\TH:i:s\Z', time() - 90000), 'last_failure' => null];
s_notice_reset();
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert([] === s_notice_jobs('pandrator_unreachable'), 'one failure after a quiet day tells staff nothing: ' . json_encode(s_notice_jobs('pandrator_unreachable')));
unset($GLOBALS['review_options']['iarf_pandrator_connection_state']);

/* A request that dies during an immediate send leaves its entry 'sending', so a round is scheduled to reclaim it. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_die_on_post'] = true;
s_notice_reset();
try {
    s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Witaj poprawione.')]]);
} catch (RuntimeException $died) {
    s_assert('Simulated request death during the send.' === $died->getMessage(), 'the simulated death reached the caller');
}
unset($GLOBALS['pandrator_die_on_post']);
$reclaim_jobs = array_values(array_filter($GLOBALS['pandrator_notice_jobs'] ?? [], static fn($j) => 'iarf_pandrator_outbox_deliver' === $j[0]));
s_assert(1 === count($reclaim_jobs) && $reclaim_jobs[0][2] >= 600, 'an immediate send schedules a round to reclaim its entry: ' . json_encode($GLOBALS['pandrator_notice_jobs'] ?? []));

/* A round that finds only 'sending' entries schedules another, so the entry is reclaimed without a new publication. */
s_notice_reset();
$db->p_outbox[0]['state'] = 'sending';
$db->p_outbox[0]['sent_at'] = gmdate('Y-m-d H:i:s', time() - 60);
IARF_Pandrator_Subtitle_Outbox::process_round();
$sending_jobs = array_values(array_filter($GLOBALS['pandrator_notice_jobs'] ?? [], static fn($j) => 'iarf_pandrator_outbox_deliver' === $j[0]));
s_assert(1 === count($sending_jobs) && $sending_jobs[0][2] >= 600, 'a round with only sending entries schedules another: ' . json_encode($GLOBALS['pandrator_notice_jobs'] ?? []));

/* A project Pandrator does not know ends its waiting publication; an invalid answer ends it after three tries. */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-404-translation-project');
s_notice_reset();
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('failed' === $db->p_outbox[0]['state'] && '' !== (string) $db->p_outbox[0]['last_error_code'], 'a project that is not found ends its waiting publication: ' . json_encode($db->p_outbox[0]));
s_assert([] === array_values(array_filter($GLOBALS['pandrator_notice_jobs'] ?? [], static fn($j) => 'iarf_pandrator_outbox_deliver' === $j[0])), 'a project that is not found is not probed again');
$not_found_recipients = array_map(static fn($j) => (int) ($j[1][0]['recipient_id'] ?? 0), s_notice_jobs('subtitles_returned'));
sort($not_found_recipients);
s_assert([7, 201] === $not_found_recipients, 'the person and staff are told the publication failed: ' . json_encode($not_found_recipients));

[$db, $item, $entry] = s_queue_publish($db);
$db->p_outbox[0]['attempts'] = 0;
$GLOBALS['pandrator_replay_any'] = s_fixture('error-422-passage-invalid');
for ($try = 1; $try <= 3; $try++) {
    $db->p_outbox[0]['next_attempt_at'] = null;
    IARF_Pandrator_Subtitle_Outbox::process_round();
    if ($try < 3) s_assert('waiting' === $db->p_outbox[0]['state'] && $try === (int) $db->p_outbox[0]['attempts'], "an invalid project answer is tried again, try {$try}");
}
s_assert('failed' === $db->p_outbox[0]['state'], 'an invalid project answer ends the publication after three tries');

/* A failed read of the bindings ends no entry: nothing is probed or sent, and the round runs again. */
[$db, $item, $entry] = s_queue_publish($db);
$before_read = $db->p_outbox[0];
$db->pandrator_fail_bindings = true;
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$GLOBALS['test_http_requests'] = [];
s_notice_reset();
IARF_Pandrator_Subtitle_Outbox::process_round();
$db->pandrator_fail_bindings = false;
s_assert('waiting' === $db->p_outbox[0]['state'] && (int) $before_read['attempts'] === (int) $db->p_outbox[0]['attempts'] && (string) $before_read['last_error_code'] === (string) $db->p_outbox[0]['last_error_code'], 'a failed binding read ends no entry: ' . json_encode($db->p_outbox[0]));
s_assert([] === $GLOBALS['test_http_requests'], 'a failed binding read calls nothing');
$retry_jobs = array_values(array_filter($GLOBALS['pandrator_notice_jobs'] ?? [], static fn($j) => 'iarf_pandrator_outbox_deliver' === $j[0]));
s_assert(1 === count($retry_jobs), 'a failed binding read schedules the next round');

/* ---- History, restore and bulk confirm for subtitles ---- */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay(['s3-passages-applied']);
$published = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Wtaj poprawione.')]]);
s_assert('published' === ($published['result'] ?? ''), 'the history seed publication applies');
$history = IARF_Translation_Review_Provider::route_history(s_request_obj('GET', '/items/subtitle.501/history', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(is_array($history) && 2 === count($history['versions'] ?? []), 'history lists both versions: ' . json_encode($history));
s_shape($validator, 'history_list', $history, 'the subtitle history is valid');
$newest = $history['versions'][0];
s_assert(true === $newest['current'] && 'review' === $newest['mode'] && 201 === ($newest['written_by']['id'] ?? null), 'the newest version is current and the person\'s');
$oldest = $history['versions'][1];
s_assert('model' === $oldest['mode'] && false === $oldest['current'], 'the first version is the model original');
$version_view = IARF_Translation_Review_Provider::route_version(s_request_obj('GET', '/items/subtitle.501/history/' . $newest['id'], ['ref' => 'subtitle.501', 'version' => $newest['id'], 'language' => 'pl']));
s_assert(is_array($version_view) && 'Wtaj poprawione.' === ($version_view['version']['passages'][0]['text'] ?? ''), 'the version view carries its passages');

/* Restore loads an earlier version as a draft, placed against the current English. */
review_person(true, 7);
$restored = IARF_Translation_Review_Provider::route_restore(s_request_obj('POST', '/items/subtitle.501/history/' . $oldest['id'] . '/restore', ['ref' => 'subtitle.501', 'version' => $oldest['id']], ['language' => 'pl', 'revision' => $published['item']['revision']]));
s_assert(is_array($restored) && 'restored' === ($restored['result'] ?? ''), 'restore answers restored: ' . json_encode($restored));
$working = s_working($db);
s_assert('Witaj ze źródła.' === ($working['texts']['p000001'] ?? ''), 'the restored draft holds the earlier text');

[$db, $item] = s_seed_read($db);
review_person(true, 7);
$confirmed = IARF_Translation_Review_Provider::route_confirm(s_request_obj('POST', '/confirm', [], ['language' => 'pl', 'items' => [['ref' => 'subtitle.501', 'revision' => $item['revision']]]]));
s_assert(is_array($confirmed) && 'confirmed' === ($confirmed['results'][0]['result'] ?? ''), 'bulk confirm confirms a subtitle item: ' . json_encode($confirmed));

/* A waiting item is skipped by bulk confirm with review_waiting. */
[$db, $item, $entry] = s_queue_publish($db);
review_person(true, 7);
$waiting_item = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$skipped = IARF_Translation_Review_Provider::route_confirm(s_request_obj('POST', '/confirm', [], ['language' => 'pl', 'items' => [['ref' => 'subtitle.501', 'revision' => $waiting_item['revision']]]]));
s_assert(is_array($skipped) && 'review_waiting' === ($skipped['results'][0]['error']['code'] ?? ''), 'bulk confirm skips a waiting item by name');

/* ---- Fixes 1: a queued publication that applies nothing keeps its text ---- */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('s3-passages-head-moved');
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('returned' === $db->p_outbox[0]['state'], 'the nothing-applied entry is returned by the job');
$working = s_working($db);
s_assert('Witaj poprawione.' === ($working['texts']['p000001'] ?? ''), 'the job keeps the published text when nothing applies (fix 1)');

/* take_back of a queued accept brings the editor's own changes back. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$handed = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'submit', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Wtaj poprawione.')]]);
review_person(true, 7);
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$GLOBALS['pandrator_replay_pages'] = [];
$queued_accept = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'accept', 'source_hash' => $item['source_hash'], 'revision' => $handed['item']['revision'], 'passages' => [s_sent($item, 'p000002', 'Redaktora.')]]);
s_assert('queued' === ($queued_accept['result'] ?? ''), 'the accept queues offline');
$taken = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => $item['source_hash'], 'revision' => $queued_accept['item']['revision']]);
s_assert('saved' === ($taken['result'] ?? '') && true === $taken['item']['flags']['submitted'], 'take_back of an accept resubmits the item');
$working = s_working($db);
s_assert('Redaktora.' === ($working['texts']['p000002'] ?? '') && 'Wtaj poprawione.' === ($working['texts']['p000001'] ?? ''), 'the editor\'s changes come back with the hand-in (fix 1)');

/* Another 409 in the job fails the entry, keeps the text, bumps and hooks. */
[$db, $item, $entry] = s_queue_publish($db);
$rev_before_job = (int) $db->p_items[0]['revision'];
$GLOBALS['review_hooks'] = [];
s_notice_reset();
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_any'] = s_fixture('s3-passages-key-conflict');
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('failed' === $db->p_outbox[0]['state'], 'another 409 in the job fails the entry (fix 1)');
s_assert('Witaj poprawione.' === (s_working($db)['texts']['p000001'] ?? ''), 'the text is kept on another 409 in the job');
s_assert((int) $db->p_items[0]['revision'] === $rev_before_job + 1, 'the failure bumps the revision');
$saved_hooks = array_values(array_filter($GLOBALS['review_hooks'], static fn($h) => ($h[1][1] ?? '') === 'saved'));
s_assert(1 === count($saved_hooks), 'the failure fires saved');
s_assert(1 === count(s_notice_jobs('subtitles_returned')), 'the failure notifies the person');

/* ---- Fixes 2: conditional transitions survive a take_back; one round at a time ---- */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture) {
    $GLOBALS['wpdb']->p_outbox[0]['state'] = 'cancelled';
    return s_fixture('error-502-tunnel');
};
IARF_Pandrator_Subtitle_Outbox::process_round();
$GLOBALS['pandrator_replay_mutate'] = null;
s_assert('cancelled' === $db->p_outbox[0]['state'], 'a taken-back entry stays cancelled whatever the probe does (fix 2)');

[$db, $item, $entry] = s_queue_publish($db);
$lock_name = IARF_Pandrator_Subtitle_Outbox::lock_name();
$db->get_var($db->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
$GLOBALS['test_http_requests'] = [];
$binding_service = new IARF_LMS_Pandrator_Binding_Service($GLOBALS['iarf_pandrator_client']);
$busy = $binding_service->retry( (int) $entry['id'], 7 );
s_assert(is_wp_error($busy) && 'pandrator_busy' === $busy->get_error_code() && 409 === ($busy->get_error_data()['status'] ?? null), 'retry answers pandrator_busy while a round runs (fix 2)');
$round = IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert(0 === ($round['processed'] ?? -1) && [] === $GLOBALS['test_http_requests'], 'a second round does not run while the lock is held');
$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));

/* ---- Fixes 4 and 17: stale sending is reclaimed; a project ends at its first offline answer ---- */
[$db, $item, $entry] = s_queue_publish($db);
$db->p_outbox[0]['state'] = 'sending';
$db->p_outbox[0]['sent_at'] = gmdate('Y-m-d H:i:s', time() - 3600);
s_replay(['s1-get-translation-project', 's3-passages-applied']);
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('done' === $db->p_outbox[0]['state'], 'a sending entry older than ten minutes is reclaimed and sent (fix 4)');

[$db, $item, $entry] = s_queue_publish($db);
$db->p_outbox[0]['state'] = 'sending';
$db->p_outbox[0]['sent_at'] = gmdate('Y-m-d H:i:s');
s_replay(['s1-get-translation-project', 's3-passages-applied']);
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('sending' === $db->p_outbox[0]['state'], 'a fresh claim is not reclaimed');

/* The round skips the probe while every next attempt is still in the future. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$GLOBALS['pandrator_replay_pages'] = [];
$queued = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Wtaj poprawione. wątpliwości')]]);
s_assert('queued' === ($queued['result'] ?? '') && null !== $db->p_outbox[0]['next_attempt_at'], 'the queued entry waits for its retry time');
$GLOBALS['test_http_requests'] = [];
s_notice_reset();
$round = IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert(0 === ($round['processed'] ?? -1) && [] === $GLOBALS['test_http_requests'], 'the round skips the probe while nothing is due (fix 17)');

/* ---- Fixes 7, 12 and 16: conditional revision bumps, the item lock, failed inserts, take_back checks ---- */
[$db, $item] = s_seed_read($db);
$item_id = (int) $db->p_items[0]['id'];
$rev0 = (int) $db->p_items[0]['revision'];
s_assert(false === IARF_Pandrator_Subtitle_Store::update_item_if_revision($item_id, $rev0 + 9, ['source_title' => 'Changed?']), 'a conditional update on a stale revision writes nothing (fix 7)');
s_assert(true === IARF_Pandrator_Subtitle_Store::update_item_if_revision($item_id, $rev0, ['source_title' => 'Alpha Session']), 'a conditional update on the current revision writes and bumps');
s_assert($rev0 + 1 === (int) $db->p_items[0]['revision'], 'the conditional update raised the revision by one');

[$db, $item] = s_seed_read($db);
review_person(true, 201);
$lock_name = IARF_Pandrator_Subtitle_Service::item_lock_name((int) $db->p_items[0]['id']);
$db->get_var($db->prepare('SELECT GET_LOCK(%s, 0)', $lock_name));
$locked_out = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Zablokowane.')]]);
s_error($locked_out, 'review_unavailable', 'a write under a held item lock is refused (fix 7)');
s_assert(null === s_working($db), 'the locked-out write stored nothing');
$db->get_var($db->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));

/* A stale revision save is a conflict, and a second different publish sees the waiting item. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$rev = $item['revision'];
$saved = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $rev, 'passages' => [s_sent($item, 'p000001', 'Pierwszy zapis.')]]);
s_assert('saved' === ($saved['result'] ?? ''), 'the first save lands');
$stale = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $rev, 'passages' => [s_sent($item, 'p000001', 'Drugi zapis.')]]);
s_error($stale, 'review_conflict', 'a save on a stale revision conflicts');
s_assert('Pierwszy zapis.' === (s_working($db)['texts']['p000001'] ?? ''), 'the winning save stands');

[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$first = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Pierwsza.')]]);
s_assert('queued' === ($first['result'] ?? ''), 'the first publish queues');
$second = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $first['item']['revision'], 'passages' => [s_sent($item, 'p000001', 'Druga.')]]);
s_error($second, 'review_waiting', 'a second different publish meets the waiting item');
s_assert(1 === count($db->p_outbox), 'one entry only (fix 7)');

/* A failed outbox insert answers an error and restores the working text. */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
$GLOBALS['pandrator_replay_pages'] = [];
$db->pandrator_fail_outbox_insert = true;
$failed_insert = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Zgubiona.')]]);
s_error($failed_insert, 'review_unavailable', 'a failed insert is an error, never queued (fix 12)');
s_assert(null === s_working($db) && [] === $db->p_outbox, 'the working text is restored and no entry stands');
$db->pandrator_fail_outbox_insert = false;

/* take_back checks source and revision before cancelling. */
[$db, $item, $entry] = s_queue_publish($db);
review_person(true, 201);
$wrong_rev = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => $item['source_hash'], 'revision' => 999]);
s_error($wrong_rev, 'review_conflict', 'take_back on a stale revision conflicts (fix 16)');
s_assert('waiting' === $db->p_outbox[0]['state'], 'the entry still waits after the refused take_back');
$wrong_source = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'take_back', 'source_hash' => str_repeat('e', 64), 'revision' => (int) $db->p_items[0]['revision']]);
s_error($wrong_source, 'review_source_changed', 'take_back on a changed source is refused (fix 16)');
s_assert('waiting' === $db->p_outbox[0]['state'], 'the entry still waits after the source refusal');

/* ---- Fix 3: can is computed per caller ---- */
$GLOBALS['review_filters']['iarf_translation_review_ledger'] = ['version' => 1, 'live' => static fn(int $assignment, int $user): bool => false];
IARF_Translation_Review_V1::reset_request_cache();
[$db, $item] = s_seed_read($db);
s_replay(['s1-get-translation-project']);
review_person(true, 201);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$can = $read['can'];
s_assert(true === $can['view'] && true === $can['save'] && true === $can['submit'] && true === $can['publish'], 'an editor who took the item may save, submit and publish (fix 3): ' . json_encode($can));
s_assert(false === $can['publish_model'] && false === $can['check'] && false === $can['withdraw'] && false === $can['accept'], 'an editor may not publish as a model, check or withdraw');
s_assert(true === $can['confirm'] && true === $can['restore'], 'an editor may confirm and restore');

review_person(true, 202);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$can = $read['can'];
s_assert(true === $can['view'] && false === $can['save'] && false === $can['submit'] && true === $can['publish'] && true === $can['confirm'], 'the declared reviewer approves as the LMS access service allows, but does not save (fix 3): ' . json_encode($can));

$GLOBALS['review_meta'][460] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000000460', 'language' => 'pl', 'role' => 'reviewer', 'scope' => (object) [], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
IARF_Translation_Review_V1::reset_request_cache();
review_person(true, 460);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$can = $read['can'];
s_assert(true === $can['view'] && false === $can['save'] && false === $can['publish'] && false === $can['confirm'], 'a read-only grant holder may only view (fix 3): ' . json_encode($can));

review_person(true, 7);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$can = $read['can'];
s_assert(true === $can['save'] && true === $can['publish'] && true === $can['publish_model'] && true === $can['check'] && true === $can['withdraw'], 'staff may save, publish as a person or model, check and withdraw (fix 3)');

review_person(false, 7);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$can = $read['can'];
s_assert(true === $can['publish_model'] && true === $can['check'], 'staff through an agent keep the model route (fix 3)');

/* Waiting: writes close, take_back opens for its publisher and staff only. */
[$db, $item, $entry] = s_queue_publish($db);
s_replay(['s1-get-translation-project']);
review_person(true, 201);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
$can = $read['can'];
s_assert(true === $can['view'] && false === $can['save'] && false === $can['publish'] && true === $can['take_back'], 'a waiting item is read-only except take_back for its publisher (fix 3): ' . json_encode($can));
review_person(true, 202);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(false === $read['can']['take_back'], 'another person may not take it back');
review_person(true, 7);
$read = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(true === $read['can']['take_back'] && false === $read['can']['save'], 'staff may take back, and writes stay closed while waiting');

/* ---- Fix 8: rows() never calls Pandrator; probes are access-filtered and failure-aware ---- */
[$db, $item] = s_seed_read($db);
IARF_Translation_Review_Provider::reset_request_cache();
s_replay(['s1-get-translation-project']);
$hook_rows = IARF_Translation_Review_Provider::rows('pl', ['subtitle.501'], 201);
s_assert(isset($hook_rows['subtitle.501']) && [] === $GLOBALS['test_http_requests'], 'rows() answers from snapshots with no Pandrator call (fix 8)');

/* A queue load probes only projects the caller may read. */
$db2 = s_fresh_db($db);
$project2 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$db2->p_bindings[] = ['id' => 33, 'course_id' => 12, 'entity_type' => 'syllabus', 'entity_id' => 23, 'timeline_group' => 'original', 'source_track_id' => 503, 'source_hash' => str_repeat('a', 64), 'main_track_id' => 63, 'main_source_id' => 73, 'main_library_version_id' => 0, 'main_source_hash' => str_repeat('b', 64), 'pandrator_project_id' => '5fd9dac2-dd86-4631-9350-921100bef28d', 'translation_project_id' => $project2, 'translation_project_revision' => 1, 'source_content_hash' => str_repeat('c', 64)];
$db2->p_languages[] = ['id' => 43, 'binding_id' => 33, 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'branch_session_id' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'last_import_json' => null];
$GLOBALS['review_meta'][4300] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
    'id' => 'g000000004300', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'refs' => ['session.21']], 'expires_at' => null,
    'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
]]])];
IARF_Translation_Review_V1::reset_request_cache();
IARF_LMS_Translation_Access::reset_cache();
review_person(true, 4300);
s_replay(['s1-get-translation-project']);
$scoped = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_assert(1 === ($scoped['total'] ?? null) && 1 === count($GLOBALS['test_http_requests']), 'a scoped queue probes only the readable project (fix 8)');
s_assert(str_contains($GLOBALS['test_http_requests'][0]['url'], $project_id), 'the probe is for the readable project');
review_person(true, 7);
IARF_Translation_Review_Provider::reset_request_cache();
s_replay(['s1-get-translation-project']);
$staff_page = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_assert(2 === count($GLOBALS['test_http_requests']), 'staff probe every bound project');

/* A failure newer than the last contact within 60 seconds skips the probe. */
$db = $db2;
$GLOBALS['review_options']['iarf_pandrator_connection_state'] = [
    'last_contact' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
    'last_failure' => ['classification' => 'offline', 'pandrator_code' => '', 'status' => 503, 'at' => gmdate('Y-m-d\TH:i:s\Z')],
];
IARF_Translation_Review_Provider::reset_request_cache();
s_replay(['s1-get-translation-project']);
$cached_page = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_assert([] === $GLOBALS['test_http_requests'] && 3 === ($cached_page['total'] ?? null), 'a fresh failure skips S1 and the snapshot rows still list (fix 8)');
unset($GLOBALS['review_filters']['iarf_translation_review_ledger']);
IARF_Translation_Review_V1::reset_request_cache();

/* ---- Fixes 5 and 13: the cache holds only the head's own text; gone keys are dropped ---- */
[$db, $item] = s_seed_read($db);
review_person(true, 201);
s_replay(['s3-passages-applied-in-part']);
$part = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Konfliktowa.'), s_sent($item, 'p000002', 'Druga poprawiona.')]]);
s_assert('published' === ($part['result'] ?? ''), 'the rebased partial applies');
$cached = json_decode((string) ($db->p_cache[0]['passages_json'] ?? ''), true);
s_assert([] === $cached, 'a rebased application clears the passage cache instead of editing it (fix 5)');
$version = $db->p_versions[array_key_last($db->p_versions)];
s_assert(null === $version['passages_json'], 'a rebased application records no guessed passages (fix 5)');

[$db, $item] = s_seed_read($db);
review_person(true, 201);
$saved = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Zapis do usuniętego.'), s_sent($item, 'p000002', 'Druga zapisana.')]]);
s_assert('saved' === ($saved['result'] ?? ''), 'the save lands before the head moves');
$cached = json_decode((string) $db->p_cache[0]['passages_json'], true);
$cached = array_values(array_filter($cached, static fn($p) => $p['id'] !== 'p000001'));
$db->p_cache[0]['passages_json'] = json_encode($cached);
$new_hash = IARF_Pandrator_Subtitle_Store::english_hash($cached);
$GLOBALS['test_http_requests'] = [];
s_replay(['s3-passages-applied']);
$gone_publish = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $new_hash, 'revision' => $saved['item']['revision'], 'passages' => []]);
s_assert(is_array($gone_publish) && 'published' === ($gone_publish['result'] ?? ''), 'the surviving passage publishes');
$sent_ids = array_map(static fn($p) => $p['id'] ?? null, json_decode((string) ($GLOBALS['test_http_requests'][0]['args']['body'] ?? ''), true)['passages'] ?? []);
s_assert(['p000002'] === $sent_ids, 'the gone key is not sent in the next publish (fix 13)');
s_assert(!isset((s_working($db)['texts'] ?? [])['p000001']), 'the gone key is dropped from the working text');

/* ---- Fix 6: entries that can never be sent end, with the text kept ---- */
[$db, $item, $entry] = s_queue_publish($db);
$binding_service = new IARF_LMS_Pandrator_Binding_Service($GLOBALS['iarf_pandrator_client']);
$bind_params = ['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'translation_project_id' => $project_id, 'branches' => [['language' => 'pl', 'branch_id' => $branch['id']]], 'expected_revision' => 7];
$blocked_bind = $binding_service->bind($bind_params, 7);
s_assert(is_wp_error($blocked_bind) && 'pandrator_entries_waiting' === $blocked_bind->get_error_code() && 409 === ($blocked_bind->get_error_data()['status'] ?? null), 'bind answers 409 while entries wait (fix 6)');
$blocked_unbind = $binding_service->unbind(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'expected_revision' => 7], 7);
s_assert(is_wp_error($blocked_unbind) && 'pandrator_entries_waiting' === $blocked_unbind->get_error_code(), 'unbind answers 409 while entries wait (fix 6)');

/* The job fails an entry whose branch is no longer bound, keeping the text. */
s_notice_reset();
$saved_languages = $db->p_languages;
$db->p_languages = [];
$GLOBALS['review_hooks'] = [];
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('failed' === $db->p_outbox[0]['state'], 'an unbound entry fails in the job (fix 6)');
s_assert('Witaj poprawione.' === (s_working($db)['texts']['p000001'] ?? ''), 'its text is kept');
$failed_recipients = array_map(static fn($j) => (int) ($j[1][0]['recipient_id'] ?? 0), s_notice_jobs('subtitles_returned'));
sort($failed_recipients);
s_assert([7, 201] === $failed_recipients, 'the person and staff are told');
$db->p_languages = $saved_languages;

/* The job fails an entry whose branch is trashed. */
[$db, $item, $entry] = s_queue_publish($db);
s_notice_reset();
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('s1-branch-trashed');
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('failed' === $db->p_outbox[0]['state'], 'a trashed branch\'s entry fails in the job (fix 6)');

/* An S3 404 in the job fails the entry keeping the text. */
[$db, $item, $entry] = s_queue_publish($db);
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-404-translation-project');
IARF_Pandrator_Subtitle_Outbox::process_round();
s_assert('failed' === $db->p_outbox[0]['state'] && 'Witaj poprawione.' === (s_working($db)['texts']['p000001'] ?? ''), 'an S3 404 fails the entry keeping the text (fix 6)');

/* Publish and accept on a trashed branch are refused at once. */
[$db, $item] = s_seed_read($db);
$db->p_items[0]['branch_trashed'] = 1;
review_person(true, 201);
$GLOBALS['test_http_requests'] = [];
$trashed_publish = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [s_sent($item, 'p000001', 'Wtaj poprawione.')]]);
s_error($trashed_publish, 'review_unavailable', 'publish on a trashed branch is refused at once (fix 6)');
s_assert([] === $db->p_outbox && [] === $GLOBALS['test_http_requests'], 'nothing was stored or sent');

/* ---- Fixes 9, 10 and 14: confirmations survive sync; restore reads pinned; 24h from last contact ---- */
/* A confirmation is never erased by a later S2 sync's attribution. */
[$db, $item] = s_seed_read($db);
review_person(true, 7);
$confirmed = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'mark_reviewed', 'source_hash' => $item['source_hash'], 'revision' => $item['revision']]);
s_assert('confirmed' === ($confirmed['result'] ?? ''), 'the confirmation lands');
$version_row = $db->p_versions[0];
$doc = IARF_Pandrator_Subtitle_Store::cache_doc($db->p_cache[0]);
$doc['head']['attribution'] = ['actor' => ['user_id' => 'someone-else', 'via' => 'token', 'token_id' => 'x'], 'on_behalf_of' => ['system' => 'iarf-network', 'subject' => 'wp-user:201', 'name' => 'User 201', 'written_as' => 'model', 'accepted_by' => null, 'worker' => 'model-x'], 'note' => ''];
$db->p_versions[0]['attribution_json'] = null;
IARF_Pandrator_Subtitle_Store::sync_from_doc($db->p_items[0], $doc, []);
$after = $db->p_versions[0];
s_assert(7 === (int) ($after['accepted_by'] ?? 0) && 'review' === ($after['mode'] ?? ''), 'the sync does not clear a confirmation (fix 9)');

/* Bulk confirm checks the head first: it confirms the new head, not the stale cache. */
[$db, $item] = s_seed_read($db);
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture) {
    if (isset($fixture['response']['body']['project']['branches'][0])) {
        $fixture['response']['body']['project']['branches'][0]['selected_translation']['artifact_id'] = '99999999-9999-4999-8999-999999999999';
    }
    if (isset($fixture['response']['body']['head']['artifact_id'])) {
        $fixture['response']['body']['head']['artifact_id'] = '99999999-9999-4999-8999-999999999999';
    }
    return $fixture;
};
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$GLOBALS['pandrator_replay_map'] = ['GET /api/v1/translation-projects/' . $project_id => s_fixture('s1-get-translation-project')];
review_person(true, 7);
$rev_now = (int) $db->p_items[0]['revision'];
$bulk = IARF_Translation_Review_Provider::route_confirm(s_request_obj('POST', '/confirm', [], ['language' => 'pl', 'items' => [['ref' => 'subtitle.501', 'revision' => $rev_now]]]));
$GLOBALS['pandrator_replay_mutate'] = null;
s_assert('review_conflict' === ($bulk['results'][0]['error']['code'] ?? ''), 'bulk confirm cannot confirm a stale cache: ' . json_encode($bulk));
$new_version = null;
foreach ($db->p_versions as $candidate) if (($candidate['head_artifact_id'] ?? '') === '99999999-9999-4999-8999-999999999999') $new_version = $candidate;
s_assert(null !== $new_version && null === ($new_version['accepted_by'] ?? null), 'the new head\'s version exists unconfirmed (fix 9)');
s_assert(null === ($db->p_versions[0]['accepted_by'] ?? null), 'the stale cache version was not confirmed');

/* Restoring a version whose passages were never read pins S2 to its artifact. */
$db = s_fresh_db($db);
$GLOBALS['review_meta'][201] = $GLOBALS['review_meta'][201] ?? null;
s_replay(['s1-get-translation-project']);
review_person(true, 7);
$page = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
s_assert(3 === ($page['total'] ?? null), 'the queue listing creates snapshot versions without passages');
$null_version = $db->p_versions[0];
s_assert(null === $null_version['passages_json'] && '' !== (string) ($null_version['head_artifact_id'] ?? ''), 'the listed version has no passages yet');
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$restored = IARF_Translation_Review_Provider::route_restore(s_request_obj('POST', '/items/subtitle.501/history/' . $null_version['id'] . '/restore', ['ref' => 'subtitle.501', 'version' => $null_version['id']], ['language' => 'pl', 'revision' => (int) $db->p_items[0]['revision']]));
s_assert(is_array($restored) && 'restored' === ($restored['result'] ?? ''), 'restore reads the version pinned: ' . json_encode($restored));
$pinned = array_values(array_filter($GLOBALS['test_http_requests'], static fn($r) => str_contains($r['url'], 'artifact_id=' . $null_version['head_artifact_id'])));
s_assert([] !== $pinned, 'the restore read S2 pinned to the version artifact (fix 10)');
s_assert('Witaj ze źródła.' === (s_working($db)['texts']['p000001'] ?? ''), 'the restored draft holds the pinned head\'s text');

/* When Pandrator cannot answer, the restore is refused with its classification and writes nothing. */
$db = s_fresh_db($db);
s_replay(['s1-get-translation-project']);
review_person(true, 7);
$page = IARF_Translation_Review_Provider::route_items(s_request_obj('GET', '/items', ['language' => 'pl', 'kind' => 'subtitle']));
$null_version = $db->p_versions[0];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$refused_restore = IARF_Translation_Review_Provider::route_restore(s_request_obj('POST', '/items/subtitle.501/history/' . $null_version['id'] . '/restore', ['ref' => 'subtitle.501', 'version' => $null_version['id']], ['language' => 'pl', 'revision' => (int) $db->p_items[0]['revision']]));
s_assert(is_wp_error($refused_restore) && 'pandrator_offline' === $refused_restore->get_error_code(), 'an unanswered restore carries the client classification (fix 10)');
s_assert(null === s_working($db), 'nothing was written');

/* The 24-hour notice measures time since the last contact, not entry age. */
[$db, $item, $entry] = s_queue_publish($db);
$db->p_outbox[0]['created_at'] = gmdate('Y-m-d H:i:s', time() - 90000);
$GLOBALS['review_options']['iarf_pandrator_connection_state'] = ['last_contact' => gmdate('Y-m-d\TH:i:s\Z', time() - 120), 'last_failure' => null];
s_notice_reset();
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
IARF_Pandrator_Subtitle_Outbox::process_round();
$day_jobs = array_values(array_filter(s_notice_jobs('pandrator_unreachable'), static fn($j) => ($j[1][0]['snapshot']['variant'] ?? '') === 'day'));
s_assert([] === $day_jobs, 'a recent contact means no 24-hour notice however old the entry is (fix 14)');
$GLOBALS['review_options']['iarf_pandrator_connection_state']['last_contact'] = gmdate('Y-m-d\TH:i:s\Z', time() - 90000);
$GLOBALS['review_options']['iarf_pandrator_connection_state']['outage_since'] = gmdate('Y-m-d\TH:i:s\Z', time() - 90000);
$db->p_outbox[0]['next_attempt_at'] = null;
IARF_Pandrator_Subtitle_Outbox::process_round();
$day_jobs = array_values(array_filter(s_notice_jobs('pandrator_unreachable'), static fn($j) => ($j[1][0]['snapshot']['variant'] ?? '') === 'day'));
s_assert(1 === count($day_jobs), 'a last contact a day ago tells staff (fix 14)');
unset($GLOBALS['review_options']['iarf_pandrator_connection_state']);

/* ---- Fix 11: on_behalf_of is trusted only from the Network's own token ---- */
s_replay_any('auth-status-token');
$token_id = $GLOBALS['iarf_pandrator_client']->get_current_token_id();
s_assert('3a8efbd3-b613-4ff6-9599-a2f76060c2cc' === $token_id, 'the client reads its own token id from auth/status (fix 11)');
s_assert_request(s_request(0), 'GET', '/api/v1/auth/status');
IARF_Pandrator_Settings::record_token_id($token_id);
s_assert('3a8efbd3-b613-4ff6-9599-a2f76060c2cc' === IARF_Pandrator_Settings::connection_state()['token_id'], 'the token id is recorded in the connection state');
$attribution = ['actor' => ['user_id' => 'luke-pandrator-id', 'via' => 'token', 'token_id' => 'someone-elses-token'], 'on_behalf_of' => ['system' => 'iarf-network', 'subject' => 'wp-user:201', 'name' => 'User 201', 'written_as' => 'person', 'accepted_by' => null, 'worker' => null], 'note' => ''];
$facts = IARF_Pandrator_Subtitle_Store::attribution_facts($attribution, ['luke-pandrator-id' => 7], '3a8efbd3-b613-4ff6-9599-a2f76060c2cc');
s_assert(7 === $facts['written_by'] && 'review' === $facts['mode'], 'another token\'s on_behalf_of is not trusted (fix 11)');
$facts = IARF_Pandrator_Subtitle_Store::attribution_facts($attribution, ['luke-pandrator-id' => 7], 'someone-elses-token');
s_assert(201 === $facts['written_by'], 'the Network\'s own token is trusted');
$facts = IARF_Pandrator_Subtitle_Store::attribution_facts($attribution, ['luke-pandrator-id' => 7], null);
s_assert(201 === $facts['written_by'], 'with no recorded token id the recorded shape still reads (legacy)');

/* A cached head that a project refresh has moved past does not move the item back, and an intent never works from it. */
$db = s_fresh_db($db);
review_person(true, 7);
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [0 => s_fixture('s2-branch-passages-page-1'), 2 => s_fixture('s2-branch-passages-page-2')];
$moved_item = IARF_Translation_Review_Provider::route_item(s_request_obj('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
s_assert(is_array($moved_item) && '' !== (string) ($db->p_cache[0]['head_artifact_id'] ?? ''), 'the item is read and cached before its head moves');
$moved_branch = null;
foreach (IARF_Pandrator_Subtitle_Store::bound_languages() as $bound_row) {
    if ((int) ($bound_row['source_track_id'] ?? 0) === 501) { $moved_branch = $bound_row; break; }
}
$moved_project = s_fixture('s1-get-translation-project')['response']['body']['project'];
$moved_head = '5e0f1c2d-3a4b-4c5d-8e6f-7a8b9c0d1e2f';
foreach ($moved_project['branches'] as $i => $moved_branch_row) {
    if ((string) ($moved_branch_row['id'] ?? '') === (string) $moved_branch['branch_id']) {
        $moved_project['branches'][$i]['selected_translation']['artifact_id'] = $moved_head;
    }
}
IARF_Pandrator_Subtitle_Store::refresh_from_project($moved_project, [$moved_branch], []);
s_assert($moved_head === (string) ($db->p_items[0]['live_artifact_id'] ?? ''), 'the project refresh moves the item to its new head');
$GLOBALS['pandrator_replay_pages'] = [];
$GLOBALS['pandrator_replay_any'] = s_fixture('error-502-tunnel');
$no_passages = IARF_Translation_Review_Provider::build_item('subtitle.501', 'pl', ['passages' => 'none']);
s_assert(is_array($no_passages), 'an item built without passages still answers');
s_assert($moved_head === (string) ($db->p_items[0]['live_artifact_id'] ?? ''), 'the cached older head does not move the item back: ' . json_encode($db->p_items[0]['live_artifact_id'] ?? null));
$stale_write = s_intent('subtitle.501', ['language' => 'pl', 'intent' => 'save', 'source_hash' => $moved_item['source_hash'], 'revision' => (int) $db->p_items[0]['revision'], 'passages' => [s_sent($moved_item, 'p000001', 'Witaj poprawione.')]]);
s_assert(is_wp_error($stale_write) && 'review_unavailable' === $stale_write->get_error_code(), 'a write does not work from the cache of an older head while Pandrator is unreachable: ' . json_encode($stale_write));

echo "Pandrator subtitle items test passed ({$assertions} assertions).\n";
