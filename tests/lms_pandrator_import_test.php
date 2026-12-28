<?php
/** TR-63a3: applied subtitles land in the course working revision, bound tracks read-only, and fetch_pandrator_outputs. Recorded Pandrator responses only, replayed through pre_http_request-style interception, asserting every request the client makes. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/email/class-email-brand.php';
require __DIR__ . '/translation_review_fixture.php';

if (!function_exists('wp_remote_request')) {
    function wp_remote_request($url, $args = []) {
        $GLOBALS['test_http_requests'][] = ['url' => $url, 'args' => $args];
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
            if (isset($GLOBALS['pandrator_replay_mutate'])) $fixture = ($GLOBALS['pandrator_replay_mutate'])($fixture, $route);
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
            if (isset($GLOBALS['pandrator_replay_mutate'])) $fixture = ($GLOBALS['pandrator_replay_mutate'])($fixture, $route);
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
if (!function_exists('sanitize_key')) { function sanitize_key($value) { return strtolower((string) $value); } }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($value) { return trim((string) $value); } }
if (!function_exists('wp_tempnam')) { function wp_tempnam($prefix = '') { return tempnam(sys_get_temp_dir(), $prefix); } }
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

require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-secret-provider.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-settings.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/integrations/class-pandrator-client.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-store.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-tool.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-outbox.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-pandrator-subtitle-import-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-subtitle-workspace-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-pandrator-binding-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/notifications/class-pandrator-subtitle-notices.php';

final class Import_Test_Secrets implements IARF_Secret_Provider {
    public function get($purpose, $slot = 'current') {
        $values = ['pandrator_token' => 'pan_test_token_for_the_import_test_0123456789'];
        $material = $values[$purpose] ?? '';
        if ('' === $material) return new WP_Error('integration_not_configured', 'not configured', ['status' => 503]);
        return new IARF_Secret_Material($purpose, $slot, 'test-key', $material);
    }
    public function metadata($purpose) {
        $configured = $this->get($purpose) instanceof IARF_Secret_Material;
        return ['purpose' => $purpose, 'environment' => 'test', 'current' => ['configured' => $configured, 'key_id' => 'test-key'], 'next' => ['configured' => false, 'key_id' => '']];
    }
}

/** A Library-version creator fake: stages the bytes as a new ready version. */
final class Import_Fake_Library {
    public array $calls = [];
    public int $next_id = 901;
    public function create(array $ctx): array {
        $this->calls[] = $ctx;
        $id = $this->next_id++;
        $hash = hash('sha256', (string) $ctx['bytes']);
        $GLOBALS['wpdb']->lms_library_versions[$id] = [
            'id' => $id, 'version_role' => 'subtitle', 'language_code' => $ctx['language'],
            'timeline_group' => $ctx['timeline_group'], 'readiness_status' => 'ready',
            'source_type' => 'local_file', 'source_hash' => $hash, 'file_type' => 'text/vtt',
            'original_filename' => $ctx['filename'],
        ];
        return ['library_version_id' => $id, 'source_hash' => $hash];
    }
}

/** A variant-writer fake honouring the guarded-replacement contract, on the fixture rows. */
final class Import_Fake_Writer {
    public array $calls = [];
    public int $conflicts_left = 0;
    public ?string $force_error = null;
    public function replace($course_id, array $params): array|WP_Error {
        $this->calls[] = [$course_id, $params];
        $db = $GLOBALS['wpdb'];
        if ($this->conflicts_left > 0) {
            --$this->conflicts_left;
            $db->lms_courses[$course_id]['content_revision'] = (int) $db->lms_courses[$course_id]['content_revision'] + 1;
            return new WP_Error('course_revision_conflict', 'The course changed.', ['status' => 409]);
        }
        if (null !== $this->force_error) return new WP_Error($this->force_error, 'forced', ['status' => 409]);
        $track = null;
        $track_index = null;
        if (!empty($params['track_id'])) {
            foreach ($db->lms_media_tracks as $i => $row) if ((int) $row['id'] === (int) $params['track_id']) { $track = $row; $track_index = $i; break; }
        }
        if (null === $track) {
            foreach ($db->lms_media_tracks as $i => $row) {
                if ((int) $row['course_id'] === $course_id && (string) $row['entity_type'] === $params['entity_type'] && (int) $row['entity_id'] === (int) $params['entity_id'] && 'subtitle' === $row['role'] && (string) $row['language_code'] === $params['language'] && (string) $row['timeline_group'] === $params['timeline_group']) { $track = $row; $track_index = $i; break; }
            }
        }
        $current_hash = '';
        $current_version = 0;
        if (null !== $track) {
            foreach ($db->lms_media_sources as $source) {
                if ((int) $source['track_id'] === (int) $track['id'] && !empty($source['is_default']) && 'ready' === ($source['readiness_status'] ?? '')) {
                    $current_version = (int) $source['library_version_id'];
                    $current_hash = (string) ($db->lms_library_versions[$current_version]['source_hash'] ?? $source['source_hash'] ?? '');
                }
            }
        }
        if ('' !== (string) ($params['expected_subtitle_hash'] ?? '') && !hash_equals($current_hash, (string) $params['expected_subtitle_hash'])) {
            return new WP_Error('subtitle_source_hash_conflict', 'The selected canonical subtitle changed before commit.', ['status' => 409, 'source_hash' => $current_hash]);
        }
        if ((int) $params['expected_revision'] !== (int) $db->lms_courses[$course_id]['content_revision']) {
            return new WP_Error('course_revision_conflict', 'The course changed.', ['status' => 409]);
        }
        if (null === $track) {
            $new_id = $db->lms_media_tracks ? max(array_map(static fn($r) => (int) $r['id'], $db->lms_media_tracks)) + 1 : 601;
            $track = ['id' => $new_id, 'course_id' => $course_id, 'entity_type' => $params['entity_type'], 'entity_id' => (int) $params['entity_id'], 'role' => 'subtitle', 'language_code' => $params['language'], 'timeline_group' => $params['timeline_group'], 'readiness_status' => 'ready', 'is_default' => 1];
            $db->lms_media_tracks[] = $track;
            $track_index = array_key_last($db->lms_media_tracks);
        }
        foreach ($db->lms_media_sources as $i => $source) {
            if ((int) $source['track_id'] === (int) $track['id']) $db->lms_media_sources[$i]['is_default'] = 0;
        }
        $version_hash = (string) ($db->lms_library_versions[(int) $params['library_version_id']]['source_hash'] ?? '');
        $new_source_id = $db->lms_media_sources ? max(array_map(static fn($r) => (int) $r['id'], $db->lms_media_sources)) + 1 : 611;
        $db->lms_media_sources[] = ['id' => $new_source_id, 'track_id' => (int) $track['id'], 'library_version_id' => (int) $params['library_version_id'], 'readiness_status' => 'ready', 'is_default' => 1, 'source_hash' => $version_hash];
        $db->lms_media_tracks[$track_index]['readiness_status'] = 'ready';
        $db->lms_courses[$course_id]['content_revision'] = (int) $db->lms_courses[$course_id]['content_revision'] + 1;
        return ['media_track' => $db->lms_media_tracks[$track_index] + ['sources' => array_values(array_filter($db->lms_media_sources, static fn($s) => (int) $s['track_id'] === (int) $track['id']))], 'content_revision' => (int) $db->lms_courses[$course_id]['content_revision']];
    }
}

$assertions = 0;
function i_assert(bool $condition, string $message): void {
    global $assertions;
    if (!$condition) throw new RuntimeException($message);
    $assertions++;
}
function i_fixture(string $name): array {
    $path = dirname(__DIR__) . '/wp-content/plugins/iarf-network/tests/fixtures/pandrator/' . $name . '.json';
    $decoded = json_decode((string) file_get_contents($path), true);
    i_assert(is_array($decoded), "fixture {$name} must decode");
    return $decoded;
}
function i_replay(array $names): void {
    $GLOBALS['pandrator_replay_any'] = null;
    $GLOBALS['pandrator_replay_pages'] = [];
    $GLOBALS['test_http_requests'] = [];
    $map = [];
    foreach ($names as $name) {
        $fixture = i_fixture($name);
        $map[$fixture['request']['method'] . ' ' . $fixture['request']['path']] = $fixture;
    }
    $GLOBALS['pandrator_replay_map'] = $map;
}
function i_requests(): array { return $GLOBALS['test_http_requests'] ?? []; }
function i_assert_request(array $request, string $method, string $path, ?array $body = null, ?string $key = null): void {
    i_assert($method === ($request['args']['method'] ?? 'GET'), "request method is {$method} (got " . ($request['args']['method'] ?? '?') . ')');
    $url = parse_url($request['url']);
    $actual = ($url['path'] ?? '') . (isset($url['query']) ? '?' . $url['query'] : '');
    i_assert($path === $actual, "request path is {$path} (got {$actual})");
    $headers = $request['args']['headers'] ?? [];
    i_assert(isset($headers['Authorization']) && str_starts_with($headers['Authorization'], 'Bearer '), 'the bearer token header is sent');
    if (null !== $key) i_assert(($headers['Idempotency-Key'] ?? '') === $key, 'the stored Idempotency-Key header is sent');
    if (null !== $body) {
        $actual_body = isset($request['args']['body']) ? json_decode((string) $request['args']['body'], true) : null;
        i_assert($body === $actual_body, 'request body matches (got ' . json_encode($actual_body) . ')');
    }
}
function i_request(string $method, string $suffix, array $params = [], $body = null): WP_REST_Request {
    return new WP_REST_Request($method, '/iarf/v1/translation-review' . $suffix, $params, $body);
}
function i_notice_jobs(string $kind): array {
    return array_values(array_filter($GLOBALS['pandrator_notice_jobs'] ?? [], static fn($j) => ($j[0] ?? '') === 'iarf_pandrator_subtitle_deliver' && ($j[1][0]['kind'] ?? '') === $kind));
}

$GLOBALS['review_options']['iarf_pandrator_settings'] = ['enabled' => true, 'origin' => 'https://pandrator.example.test', 'notify_user_ids' => [7], 'account_map' => ['luke-pandrator-id' => 7]];
$GLOBALS['iarf_pandrator_client'] = new IARF_Pandrator_Client(IARF_Pandrator_Settings::get(), new Import_Test_Secrets());

$H_SOURCE = hash('sha256', 'english-source-vtt');
$H_MAIN = hash('sha256', 'main-recording');
$H_OLD_TARGET = hash('sha256', 'old-polish-target');

function i_db(array $opts = []): Review_Service_DB {
    global $H_SOURCE, $H_MAIN, $H_OLD_TARGET;
    $s1 = i_fixture($opts['s1'] ?? 's1-get-translation-project');
    $project = $s1['response']['body']['project'];
    $branch = $project['branches'][0];
    $db = new Review_Service_DB();
    $db->lms_ready = true;
    $db->lms_courses = [
        11 => ['id' => 11, 'title' => 'Alpha Course', 'slug' => 'alpha', 'source_language' => 'en', 'content_revision' => 5, 'published_revision_id' => 42, 'manager_user_id' => 100, 'instructor_id' => 0, 'status' => 'published', 'access_mode' => 'members'],
    ];
    $db->lms_course_languages = [
        ['course_id' => 11, 'language_code' => 'pl', 'translator_user_id' => 201, 'reviewer_user_id' => 202],
    ];
    $db->lms_syllabus = [
        ['id' => 21, 'course_id' => 11, 'parent_id' => 0, 'title' => 'Alpha Session'],
    ];
    $db->p_bindings = [
        ['id' => 31, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'source_track_id' => 501, 'source_hash' => $H_SOURCE, 'main_track_id' => 61, 'main_source_id' => 71, 'main_library_version_id' => 0, 'main_source_hash' => $H_MAIN, 'bound_by' => 7, 'pandrator_project_id' => '5fd9dac2-dd86-4631-9350-921100bef28d', 'translation_project_id' => $project['id'], 'translation_project_revision' => (int) $project['revision'], 'source_content_hash' => $project['source_content_hash']],
    ];
    $db->p_languages = [
        ['id' => 41, 'binding_id' => 31, 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => $branch['id'], 'branch_session_id' => $branch['session_id'], 'last_import_json' => $opts['last_import_json'] ?? null],
    ];
    $db->lms_media_tracks = [
        ['id' => 501, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'role' => 'subtitle', 'timeline_group' => 'original', 'language_code' => 'en', 'readiness_status' => 'ready', 'is_default' => 1],
        ['id' => 61, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'role' => 'main', 'timeline_group' => 'original', 'language_code' => 'en', 'readiness_status' => 'ready', 'is_default' => 1],
    ];
    $db->lms_media_sources = [
        ['id' => 511, 'track_id' => 501, 'provider' => 'local', 'provider_ref' => '', 'library_version_id' => 801, 'source_url' => '', 'is_default' => 1, 'readiness_status' => 'ready', 'source_hash' => $H_SOURCE],
        ['id' => 71, 'track_id' => 61, 'provider' => 'youtube', 'provider_ref' => 'dQw4w9WgXcQ', 'library_version_id' => 0, 'source_url' => '', 'is_default' => 1, 'readiness_status' => 'ready', 'source_hash' => $H_MAIN],
    ];
    $db->lms_library_versions = [
        801 => ['id' => 801, 'file_type' => 'text/vtt', 'version_role' => 'subtitle', 'language_code' => 'en', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'source_type' => 'local_file', 'source_hash' => $H_SOURCE, 'original_filename' => 'source.vtt'],
    ];
    if (!empty($opts['target'])) {
        $target_hash = (string) ($opts['target_hash'] ?? $H_OLD_TARGET);
        $db->lms_media_tracks[] = ['id' => 601, 'course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'role' => 'subtitle', 'timeline_group' => 'original', 'language_code' => 'pl', 'readiness_status' => 'ready', 'is_default' => 1];
        $db->lms_media_sources[] = ['id' => 611, 'track_id' => 601, 'provider' => 'local', 'provider_ref' => '', 'library_version_id' => 802, 'source_url' => '', 'is_default' => 1, 'readiness_status' => 'ready', 'source_hash' => $target_hash];
        $db->lms_library_versions[802] = ['id' => 802, 'file_type' => 'text/vtt', 'version_role' => 'subtitle', 'language_code' => 'pl', 'timeline_group' => 'original', 'readiness_status' => 'ready', 'source_type' => 'local_file', 'source_hash' => $target_hash, 'original_filename' => 'old-pl.vtt'];
    }
    $GLOBALS['wpdb'] = $db;
    IARF_Translation_Review_Provider::reset_request_cache();
    IARF_LMS_Translation_Access::reset_cache();
    IARF_Pandrator_Subtitle_Store::reset_cache();
    $GLOBALS['review_meta'][201] = ['iarf_translation_review_grants' => json_encode(['v' => 1, 'grants' => [[
        'id' => 'g000000000201', 'language' => 'pl', 'role' => 'editor', 'scope' => ['owner' => 'network', 'refs' => ['session.21']], 'expires_at' => null,
        'granted_by' => 1, 'granted_at' => '2026-12-01T10:00:00Z', 'granted_via' => 'person', 'assignment' => null, 'note' => '',
    ]]])];
    IARF_Translation_Review_V1::reset_request_cache();
    $GLOBALS['pandrator_notice_jobs'] = [];
    $GLOBALS['pandrator_emails'] = [];
    $GLOBALS['pandrator_bp_notifications'] = [];
    $GLOBALS['pandrator_bp_meta'] = [];
    $GLOBALS['pandrator_deliveries'] = [];
    $GLOBALS['pandrator_replay_mutate'] = null;
    return $db;
}

function i_seed_read(): array {
    $GLOBALS['pandrator_replay_any'] = null;
    $GLOBALS['pandrator_replay_map'] = [];
    $GLOBALS['pandrator_replay_pages'] = [0 => i_fixture('s2-branch-passages-page-1'), 2 => i_fixture('s2-branch-passages-page-2')];
    review_person(true, 7);
    $item = IARF_Translation_Review_Provider::route_item(i_request('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
    i_assert(is_array($item), 'seed read opens the item');
    return $item;
}
function i_sent(array $item, string $key, string $text): array {
    foreach ($item['passages'] as $passage) if ($passage['key'] === $key) return ['key' => $key, 'fingerprint' => $passage['fingerprint'], 'text' => $text];
    throw new RuntimeException('no passage ' . $key);
}
function i_intent(array $body) {
    return IARF_Translation_Review_Provider::route_intent(i_request('POST', '/items/subtitle.501', ['ref' => 'subtitle.501'], $body));
}
function i_import_service(Import_Fake_Library $library, Import_Fake_Writer $writer): IARF_Pandrator_Subtitle_Import_Service {
    return new IARF_Pandrator_Subtitle_Import_Service(
        $GLOBALS['iarf_pandrator_client'],
        static fn(array $ctx) => $library->create($ctx),
        static fn($course_id, array $params) => $writer->replace($course_id, $params)
    );
}
function i_round(Import_Fake_Library $library, Import_Fake_Writer $writer): array {
    return IARF_Pandrator_Subtitle_Outbox::process_round(null, false, i_import_service($library, $writer));
}
function i_export_replay(): void {
    i_replay(['s1-get-translation-project', 'p8-operation-preview', 'p8-operation-execute', 'p9-get-operation', 'p10-operation-manifest', 'p12-artifact-content']);
}

/* ---- Slice 1: an applied publication queues exactly one import, and the job lands it ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
$part = i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
i_assert(is_array($part) && 'published' === ($part['result'] ?? ''), 'a partial publication applies: ' . json_encode($part));
i_assert(1 === count($db->p_imports), 'exactly one import is queued for the application: ' . json_encode($db->p_imports));
$queued = $db->p_imports[0];
i_assert('waiting' === $queued['state'] && 'application' === $queued['origin'] && '8000681d-2862-462b-8ccf-3bc789d4d83f' === $queued['expected_head_artifact_id'] && 3 === (int) $queued['expected_head_revision'], 'the queued import names the applied head');
i_assert((int) $db->p_outbox[0]['id'] === (int) $queued['outbox_entry_id'], 'the import records the application it came from');

$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
$round = i_round($library, $writer);
i_assert(1 === ($round['imports_processed'] ?? null), 'the round processes the queued import: ' . json_encode($round));
$done = $db->p_imports[0];
i_assert('done' === $done['state'], 'the import completes: ' . json_encode($done));
i_assert('b3a99fe4-7d4f-4e18-85be-6061e989032a' === $done['artifact_id'] && '96ac203fd8e13c390940e394ed22ea110e19f5dbbee210ccb3f082e6341963ff' === $done['artifact_sha256'], 'the import record keeps the Pandrator artifact and its sha256');
i_assert('8000681d-2862-462b-8ccf-3bc789d4d83f' === $done['expected_head_artifact_id'] && 3 === (int) $done['source_translation_revision'], 'the import record keeps the translation it came from');
i_assert(901 === (int) $done['library_version_id'] && '96ac203fd8e13c390940e394ed22ea110e19f5dbbee210ccb3f082e6341963ff' === $done['library_hash'], 'the import record keeps the Library version and hash it became');
$requests = i_requests();
i_assert(6 === count($requests), 'the import makes S1, preview, execute, poll, manifest and content calls: ' . count($requests));
$s1 = i_fixture('s1-get-translation-project')['response']['body']['project'];
$branch_id = d_branch_id($requests);
i_assert_request($requests[0], 'GET', '/api/v1/translation-projects/' . $s1['id']);
i_assert_request($requests[1], 'POST', '/api/v1/translation-projects/' . $s1['id'] . '/operations/preview', ['selected_branch_ids' => [$branch_id], 'expected_project_revision' => (int) $s1['revision'], 'action' => 'export', 'export_kind' => 'subtitles'], $done['preview_key']);
i_assert_request($requests[2], 'POST', '/api/v1/translation-project-operations/38008bc6-91f0-4229-8b93-5c5474edfb4f/execute', ['preview_digest' => '6140fdee5693833551dbfb90af942c71a9e4f2e1c837cd6051649c3dcecc4114', 'accepted_confirmations' => []], $done['execute_key']);
i_assert_request($requests[3], 'GET', '/api/v1/translation-project-operations/38008bc6-91f0-4229-8b93-5c5474edfb4f');
i_assert_request($requests[4], 'GET', '/api/v1/translation-project-operations/38008bc6-91f0-4229-8b93-5c5474edfb4f/exports/manifest');
i_assert_request($requests[5], 'GET', '/api/v1/artifacts/b3a99fe4-7d4f-4e18-85be-6061e989032a/content');
i_assert(1 === count($library->calls) && str_contains((string) $library->calls[0]['bytes'], 'Druga poprawiona.'), 'the Library version is created from the exported bytes');
i_assert(1 === count($writer->calls), 'the course track is written once');
[$writer_course, $writer_params] = $writer->calls[0];
i_assert(11 === $writer_course && 901 === (int) $writer_params['library_version_id'] && 'pl' === $writer_params['language'] && 5 === (int) $writer_params['expected_revision'] && '' === (string) $writer_params['expected_subtitle_hash'], 'the writer call lands the new version in the working revision, unguarded only as a first import');
i_assert(6 === (int) $db->lms_courses[11]['content_revision'] && 42 === (int) $db->lms_courses[11]['published_revision_id'], 'the course working revision advanced and the published revision is untouched');
$target_track = null;
foreach ($db->lms_media_tracks as $t) if ('subtitle' === $t['role'] && 'pl' === $t['language_code']) $target_track = $t;
i_assert(null !== $target_track, 'a target track now exists');
$target_sources = array_values(array_filter($db->lms_media_sources, static fn($s) => (int) $s['track_id'] === (int) $target_track['id']));
i_assert(1 === count($target_sources) && 901 === (int) $target_sources[0]['library_version_id'] && !empty($target_sources[0]['is_default']), 'the target track selects the imported Library version');
$last_import = json_decode((string) ($db->p_languages[0]['last_import_json'] ?? ''), true);
i_assert(is_array($last_import) && 'b3a99fe4-7d4f-4e18-85be-6061e989032a' === ($last_import['artifact_id'] ?? '') && 901 === (int) ($last_import['library_version_id'] ?? 0) && '8000681d-2862-462b-8ccf-3bc789d4d83f' === ($last_import['source_translation_artifact_id'] ?? ''), 'last_import_json records the import on the bound language: ' . json_encode($last_import));

/* A second round makes no import calls and queues nothing new. */
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['test_http_requests'] = [];
i_round($library, $writer);
i_assert(1 === count($db->p_imports) && 1 === count($writer->calls) && [] === i_requests(), 'a done import is never run again');

/* ---- Slice 1/2: a manifest from another translation is refused, nothing written ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied']);
$full = i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Witaj poprawione.')]]);
i_assert(is_array($full) && 'published' === ($full['result'] ?? ''), 'a full publication applies');
i_assert(1 === count($db->p_imports) && 'cc9e8127-7af9-43ce-b651-db1e5b39c8cf' === $db->p_imports[0]['expected_head_artifact_id'], 'the full application queues its import for its own head');
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
i_round($library, $writer);
i_assert('failed' === $db->p_imports[0]['state'] && 'source_translation_mismatch' === $db->p_imports[0]['error_code'], 'a manifest from another translation is refused: ' . json_encode($db->p_imports[0]));
i_assert([] === $library->calls && [] === $writer->calls, 'nothing is staged or written for a mismatched manifest');
i_assert(5 === (int) $db->lms_courses[11]['content_revision'], 'the course is unchanged by a refused import');
$held_jobs = i_notice_jobs('subtitles_import_held');
i_assert(1 === count($held_jobs) && 7 === ($held_jobs[0][1][0]['recipient_id'] ?? null), 'staff are told about the refused import');

/* ---- Slice 2: binding_out_of_date holds the import before any Pandrator call ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$db->lms_library_versions[801]['source_hash'] = hash('sha256', 'revised-english');
foreach ($db->lms_media_sources as $i => $s) if ((int) $s['id'] === 511) $db->lms_media_sources[$i]['source_hash'] = hash('sha256', 'revised-english');
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
i_round($library, $writer);
i_assert('held' === $db->p_imports[0]['state'] && 'binding_out_of_date' === $db->p_imports[0]['error_code'], 'revised course English holds the import as binding_out_of_date: ' . json_encode($db->p_imports[0]));
i_assert([] === i_requests() && [] === $library->calls && [] === $writer->calls, 'a held import makes no Pandrator calls and writes nothing');
i_assert(1 === count(i_notice_jobs('subtitles_import_held')), 'staff are told at once when the import is held');
$held_job = i_notice_jobs('subtitles_import_held')[0];
IARF_Pandrator_Subtitle_Notices::deliver($held_job[1][0]);
i_assert(str_contains((string) ($GLOBALS['pandrator_emails'][0]['content'] ?? ''), 'Alpha Session'), 'the held-import email names the session');

/* ---- Slice 2: network_changed_since_import holds the import ---- */
$last_import = wp_json_encode(['artifact_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'sha256' => hash('sha256', 'old-export'), 'source_translation_artifact_id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'source_translation_revision' => 1, 'library_version_id' => 802, 'library_hash' => $H_OLD_TARGET, 'import_id' => 1]);
$db = i_db(['last_import_json' => $last_import, 'target' => true, 'target_hash' => hash('sha256', 'changed-in-network')]);
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
i_round($library, $writer);
i_assert('held' === $db->p_imports[0]['state'] && 'network_changed_since_import' === $db->p_imports[0]['error_code'], 'a target changed in the Network holds the import: ' . json_encode($db->p_imports[0]));
i_assert([] === i_requests() && [] === $writer->calls, 'a network-changed import makes no calls and writes nothing');

/* ---- Slice 2: a guarded replacement passes the last-import hash to the writer ---- */
$db = i_db(['last_import_json' => $last_import, 'target' => true, 'target_hash' => $H_OLD_TARGET]);
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
i_round($library, $writer);
i_assert('done' === $db->p_imports[0]['state'], 'an import whose last-import hash still matches lands: ' . json_encode($db->p_imports[0]));
i_assert(1 === count($writer->calls) && $H_OLD_TARGET === (string) $writer->calls[0][1]['expected_subtitle_hash'], 'the writer guard is the hash recorded at the last import');
i_assert(601 === (int) ($writer->calls[0][1]['track_id'] ?? 0), 'the replacement targets the existing track');
$sources_601 = array_values(array_filter($db->lms_media_sources, static fn($s) => (int) $s['track_id'] === 601));
i_assert(2 === count($sources_601), 'the old Library version is kept beside the new one');
$old_source = $sources_601[0];
$new_source = $sources_601[1];
i_assert(802 === (int) $old_source['library_version_id'] && empty($old_source['is_default']) && 901 === (int) $new_source['library_version_id'] && !empty($new_source['is_default']), 'the old version stays unselected and the imported one is selected');

/* ---- Slice 2: a stale course revision is read again once, then held ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
$writer->conflicts_left = 1;
i_export_replay();
i_round($library, $writer);
i_assert('done' === $db->p_imports[0]['state'] && 2 === count($writer->calls), 'one stale course revision is read again and retried once');
i_assert(6 === (int) $writer->calls[1][1]['expected_revision'], 'the retry uses the re-read course revision');

$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
$writer->conflicts_left = 5;
i_export_replay();
i_round($library, $writer);
i_assert('held' === $db->p_imports[0]['state'] && 'course_revision_conflict' === $db->p_imports[0]['error_code'] && 2 === count($writer->calls), 'a second stale course revision holds the import: ' . json_encode($db->p_imports[0]));

/* ---- Slice 1: a hash mismatch is downloaded once more, then refused ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture, $route) {
    if (str_ends_with((string) $route, '/content')) $fixture['response']['body'] = "1\n00:00:00,500 --> 00:00:02,000\nUszkodzony.\n";
    return $fixture;
};
i_round($library, $writer);
$GLOBALS['pandrator_replay_mutate'] = null;
$content_calls = array_values(array_filter(i_requests(), static fn($r) => str_ends_with((string) parse_url($r['url'], PHP_URL_PATH), '/content')));
i_assert(2 === count($content_calls), 'a hash mismatch downloads the bytes once more');
i_assert('failed' === $db->p_imports[0]['state'] && 'artifact_hash_mismatch' === $db->p_imports[0]['error_code'], 'a second mismatch refuses the import: ' . json_encode($db->p_imports[0]));
i_assert([] === $library->calls && [] === $writer->calls, 'nothing is written for a hash-mismatched artifact');

/* ---- Slice 1: the subtitle parser limits refuse the file ---- */
$parser = new IARF_LMS_Subtitle_Workspace_Service();
$style = $parser->parse_subtitle_contents("WEBVTT\n\nSTYLE\n::cue { color: red }\n\n00:00:01.000 --> 00:00:02.000\nHello\n");
i_assert(is_wp_error($style) && 'subtitle_unsupported_block' === $style->get_error_code(), 'STYLE blocks are refused by the parser');
$many = "WEBVTT\n\n";
for ($n = 0; $n < 10001; $n++) $many .= sprintf("%02d:%02d:%02d.000 --> %02d:%02d:%02d.500\nLinijka %d\n\n", intdiv($n, 3600), intdiv($n % 3600, 60), $n % 60, intdiv($n, 3600), intdiv($n % 3600, 60), $n % 60, $n);
$too_many = $parser->parse_subtitle_contents($many);
i_assert(is_wp_error($too_many) && 'subtitle_cue_count_invalid' === $too_many->get_error_code(), 'more than 10000 cues are refused by the parser');
$too_big = $parser->parse_subtitle_contents(str_repeat('a', 2097153));
i_assert(is_wp_error($too_big) && 'subtitle_file_size_invalid' === $too_big->get_error_code(), 'more than 2 MiB is refused by the parser');

/* ---- Slice 1: a full application imports its own head (applied-run fixtures) ---- */
$db = i_db(['s1' => 's1-get-translation-project-applied-run']);
$GLOBALS['pandrator_replay_any'] = null;
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['pandrator_replay_pages'] = [0 => i_fixture('s2-branch-passages-applied-run')];
review_person(true, 7);
$item = IARF_Translation_Review_Provider::route_item(i_request('GET', '/items/subtitle.501', ['ref' => 'subtitle.501', 'language' => 'pl']));
i_assert(is_array($item), 'the applied-run item opens');
review_person(true, 201);
i_replay(['s3-passages-applied-run']);
$full_run = i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Witaj poprawione.')]]);
i_assert(is_array($full_run) && 'published' === ($full_run['result'] ?? ''), 'the full applied-run publication applies: ' . json_encode($full_run));
$applied_head = i_fixture('s3-passages-applied-run')['response']['body']['head']['artifact_id'];
i_assert(1 === count($db->p_imports) && $applied_head === $db->p_imports[0]['expected_head_artifact_id'], 'the full application queues exactly one import for its head');
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_replay(['s1-get-translation-project-applied-run', 'p8-operation-preview-applied-run', 'p8-operation-execute-applied-run', 'p9-get-operation-applied-run', 'p10-operation-manifest-applied-run', 'p12-artifact-content-applied-run']);
i_round($library, $writer);
$applied_manifest = i_fixture('p10-operation-manifest-applied-run')['response']['body']['manifest']['languages'][0]['artifacts'][0];
i_assert('done' === $db->p_imports[0]['state'], 'the full application import completes: ' . json_encode($db->p_imports[0]));
i_assert($applied_manifest['artifact_id'] === $db->p_imports[0]['artifact_id'] && $applied_manifest['sha256'] === $db->p_imports[0]['artifact_sha256'], 'the full import records the applied-run artifact');
i_assert(1 === count($writer->calls) && 6 === (int) $db->lms_courses[11]['content_revision'] && 42 === (int) $db->lms_courses[11]['published_revision_id'], 'the full import lands once in the working revision only');

/* ---- Slice 4: fetch_pandrator_outputs imports a Pandrator-made head and lists dubs ---- */
function i_fetch_service(): IARF_LMS_Pandrator_Binding_Service {
    return new IARF_LMS_Pandrator_Binding_Service($GLOBALS['iarf_pandrator_client']);
}
function i_s7_map(string $branch_id): void {
    foreach (['dub-audio' => 'dub_audio', 'dub-video' => 'dub_video'] as $name => $kind) {
        $fixture = i_fixture('s7-branch-outputs-' . $name);
        $GLOBALS['pandrator_replay_map']['GET /api/v1/translation-branches/' . $branch_id . '/outputs?kind=' . $kind] = $fixture;
    }
}

$db = i_db(['s1' => 's1-get-translation-project-applied-run']);
$project_run = i_fixture('s1-get-translation-project-applied-run')['response']['body']['project'];
$branch_run = $project_run['branches'][0]['id'];
$applied_head_run = (string) $project_run['branches'][0]['selected_translation']['artifact_id'];
i_replay(['s1-get-translation-project-applied-run']);
i_s7_map($branch_run);
$fetched = i_fetch_service()->fetch_pandrator_outputs(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'include' => ['subtitle', 'dub']], 7);
i_assert(is_array($fetched), 'fetch answers for staff: ' . json_encode($fetched));
i_assert('waiting' === ($fetched['subtitle_import']['state'] ?? '') && $applied_head_run === ($fetched['subtitle_import']['expected_head_artifact_id'] ?? '') && 'fetch' === ($fetched['subtitle_import']['origin'] ?? ''), 'fetch queues the selected Pandrator head');
i_assert([] === ($fetched['dub_outputs'] ?? null), 'fetch lists the branch dubs without importing them (none recorded for this project)');
$fetch_requests = i_requests();
i_assert(3 === count($fetch_requests), 'fetch made two S7 calls and one S1 call');
i_assert_request($fetch_requests[0], 'GET', '/api/v1/translation-branches/' . $branch_run . '/outputs?kind=dub_audio');
i_assert_request($fetch_requests[1], 'GET', '/api/v1/translation-branches/' . $branch_run . '/outputs?kind=dub_video');
i_assert_request($fetch_requests[2], 'GET', '/api/v1/translation-projects/' . $project_run['id']);
i_assert(1 === count($db->p_imports), 'fetch queued exactly one import');
i_assert('queued' === ($fetched['subtitle_import_outcome'] ?? ''), 'a first fetch says it queued the head: ' . json_encode($fetched['subtitle_import_outcome'] ?? null));

$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_replay(['s1-get-translation-project-applied-run', 'p8-operation-preview-applied-run', 'p8-operation-execute-applied-run', 'p9-get-operation-applied-run', 'p10-operation-manifest-applied-run', 'p12-artifact-content-applied-run']);
i_round($library, $writer);
i_assert('done' === $db->p_imports[0]['state'] && 1 === count($writer->calls), 'the fetched head lands in the working revision');

$again = i_fetch_service()->fetch_pandrator_outputs(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'include' => ['subtitle'], 'artifact_id' => $applied_head_run], 7);
i_assert(is_array($again) && 'done' === ($again['subtitle_import']['state'] ?? '') && 1 === count($db->p_imports), 'fetching a landed head returns its record without a second import');
i_assert('already_imported' === ($again['subtitle_import_outcome'] ?? ''), 'a fetch of a landed head answers that it is already imported: ' . json_encode($again['subtitle_import_outcome'] ?? null));

/* Fetch is staff only, and an unbound language is refused. */
$refused_fetch = i_fetch_service()->fetch_pandrator_outputs(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'include' => ['subtitle']], 201);
i_assert(is_wp_error($refused_fetch) && 'forbidden' === $refused_fetch->get_error_code(), 'fetch is administrator only');
$unbound_fetch = i_fetch_service()->fetch_pandrator_outputs(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'de', 'include' => ['subtitle']], 7);
i_assert(is_wp_error($unbound_fetch) && 'pandrator_binding_language_not_found' === $unbound_fetch->get_error_code(), 'fetch refuses an unbound language');

/* A named artifact that is not the exported head is refused by the manifest check. */
$db = i_db(['s1' => 's1-get-translation-project-applied-run']);
$rev1_head = (string) i_fixture('s2-branch-passages-applied-run')['response']['body']['head']['artifact_id'];
$old_fetch = i_fetch_service()->fetch_pandrator_outputs(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'include' => ['subtitle'], 'artifact_id' => $rev1_head], 7);
i_assert(is_array($old_fetch) && $rev1_head === ($old_fetch['subtitle_import']['expected_head_artifact_id'] ?? ''), 'fetch queues the named artifact');
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_replay(['s1-get-translation-project-applied-run', 'p8-operation-preview-applied-run', 'p8-operation-execute-applied-run', 'p9-get-operation-applied-run', 'p10-operation-manifest-applied-run', 'p12-artifact-content-applied-run']);
i_round($library, $writer);
i_assert('failed' === $db->p_imports[0]['state'] && 'source_translation_mismatch' === $db->p_imports[0]['error_code'] && [] === $writer->calls, 'an export of another head is refused for the named artifact');

/* Status reports the waiting imports beside the waiting outbox entries. */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$status = i_fetch_service()->status();
i_assert(is_array($status) && 1 === count($status['waiting_imports'] ?? []) && 'waiting' === $status['waiting_imports'][0]['state'], 'pandrator_status reports waiting imports: ' . json_encode($status['waiting_imports'] ?? null));

/* ---- Slice 1: a blocked manifest row and a parser-refused file write nothing ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture, $route) {
    if (str_ends_with((string) $route, '/exports/manifest')) {
        $fixture['response']['body']['manifest']['languages'][0]['state'] = 'blocked';
        $fixture['response']['body']['manifest']['languages'][0]['reason'] = 'session_busy';
    }
    return $fixture;
};
i_round($library, $writer);
$GLOBALS['pandrator_replay_mutate'] = null;
i_assert('failed' === $db->p_imports[0]['state'] && 'export_blocked' === $db->p_imports[0]['error_code'] && [] === $writer->calls, 'a blocked manifest row refuses the import: ' . json_encode($db->p_imports[0]));

$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
$style_body = "WEBVTT\n\nSTYLE\n::cue { color: red }\n\n00:00:01.000 --> 00:00:02.000\nTekst.\n";
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture, $route) use ($style_body) {
    if (str_ends_with((string) $route, '/exports/manifest')) {
        $sha = hash('sha256', $style_body);
        $fixture['response']['body']['manifest']['languages'][0]['artifacts'][0]['sha256'] = $sha;
        $fixture['response']['body']['manifest']['languages'][0]['artifacts'][0]['size_bytes'] = strlen($style_body);
        $fixture['response']['body']['manifest']['languages'][0]['sha256'] = $sha;
        $fixture['response']['body']['manifest']['languages'][0]['size_bytes'] = strlen($style_body);
    }
    if (str_ends_with((string) $route, '/content')) $fixture['response']['body'] = $style_body;
    return $fixture;
};
i_round($library, $writer);
$GLOBALS['pandrator_replay_mutate'] = null;
i_assert('failed' === $db->p_imports[0]['state'] && 'subtitle_file_invalid' === $db->p_imports[0]['error_code'] && [] === $library->calls && [] === $writer->calls, 'a file failing the parser limits writes nothing: ' . json_encode($db->p_imports[0]));

/* ---- Slice 1: a still-running export waits for the next round ---- */
$db = i_db();
$item = i_seed_read();
review_person(true, 201);
i_replay(['s3-passages-applied-in-part']);
i_intent(['language' => 'pl', 'intent' => 'publish', 'as' => 'person', 'source_hash' => $item['source_hash'], 'revision' => $item['revision'], 'passages' => [i_sent($item, 'p000001', 'Konfliktowa.'), i_sent($item, 'p000002', 'Druga poprawiona.')]]);
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
i_export_replay();
$running_calls = 0;
$GLOBALS['pandrator_replay_mutate'] = static function ($fixture, $route) use (&$running_calls) {
    if (str_ends_with((string) $route, '/translation-project-operations/38008bc6-91f0-4229-8b93-5c5474edfb4f') && !str_contains((string) $route, 'manifest')) {
        ++$running_calls;
        if (1 === $running_calls) {
            $fixture['response']['body']['status'] = 'running';
            $fixture['response']['body']['children'][0]['state'] = 'running';
        }
    }
    return $fixture;
};
$GLOBALS['test_http_requests'] = [];
$round = i_round($library, $writer);
i_assert('waiting' === $db->p_imports[0]['state'] && '38008bc6-91f0-4229-8b93-5c5474edfb4f' === $db->p_imports[0]['operation_id'], 'a running export waits with its operation kept: ' . json_encode($db->p_imports[0]));
i_assert(1 === ($round['imports_processed'] ?? null), 'the waiting round still counts the import attempt');
$GLOBALS['pandrator_replay_mutate'] = null;
$db->p_imports[0]['next_attempt_at'] = null;
i_export_replay();
i_round($library, $writer);
i_assert('done' === $db->p_imports[0]['state'], 'the next round finishes the import from the same operation');

/* ---- Fixes 1: a crashed import is reclaimed, never stuck running ---- */
final class Import_Scripted_Client {
    public array $ops = [];
    public string $current_head = '';
    public array $calls = [];
    public $on_content = null;
    public string $default_status = 'completed';
    public string $branch_id = '';
    public function get_translation_project($tp, $mode = 'long') { $this->calls[] = 'S1'; return ['id' => $tp, 'revision' => 2, 'branches' => []]; }
    public function preview_operation($tp, $body, $key, $mode = 'long') {
        $this->calls[] = 'P8 preview';
        $id = 'op-' . substr(md5($this->current_head . $key), 0, 8);
        $this->ops[$id] = $this->ops[$id] ?? ['head' => $this->current_head, 'art' => 'art-' . $this->current_head, 'bytes' => self::srt($this->current_head), 'status' => $this->default_status];
        return ['id' => $id, 'status' => 'preview', 'preview_digest' => str_repeat('a', 64)];
    }
    public function execute_operation($op, $body, $key, $mode = 'long') { $this->calls[] = 'P8 execute ' . $op; return ['id' => $op, 'status' => 'running', 'expired' => false, 'children' => []]; }
    public function get_operation($op, $mode = 'long') { $this->calls[] = 'P9 ' . $op; return ['id' => $op, 'status' => $this->ops[$op]['status'] ?? 'failed', 'expired' => $this->ops[$op]['expired'] ?? false, 'children' => []]; }
    public function get_operation_manifest($op, $mode = 'long') {
        $this->calls[] = 'P10 ' . $op;
        $o = $this->ops[$op];
        $artifacts = $o['artifacts'] ?? [[
            'artifact_id' => $o['art'], 'sha256' => hash('sha256', $o['bytes']), 'size_bytes' => strlen($o['bytes']),
            'output_kind' => 'srt', 'filename' => 'pl.srt', 'source_translation_artifact_id' => $o['head'], 'source_translation_revision' => 1,
        ]];
        return ['complete' => true, 'languages' => [[
            'branch_id' => $this->branch_id, 'language' => 'pl', 'state' => 'completed', 'reason' => null,
            'artifacts' => $artifacts,
        ]]];
    }
    public function get_artifact_content($art, $mode = 'long') {
        $this->calls[] = 'P12 ' . $art;
        if (is_callable($this->on_content)) ($this->on_content)();
        foreach ($this->ops as $o) {
            if (($o['art'] ?? '') === $art) return ['body' => $o['bytes'], 'etag' => '', 'sha256' => hash('sha256', $o['bytes'])];
            foreach ((array) ($o['artifacts'] ?? []) as $a) if ($a['artifact_id'] === $art) return ['body' => $a['_bytes'], 'etag' => '', 'sha256' => hash('sha256', $a['_bytes'])];
        }
        return new WP_Error('artifact_missing', 'gone', ['status' => 410]);
    }
    public static function srt(string $label): string { return "1\n00:00:01,000 --> 00:00:02,000\nWersja {$label}\n"; }
}
function i_scripted_db(): Review_Service_DB {
    global $H_OLD_TARGET;
    $last = wp_json_encode(['artifact_id' => str_repeat('0', 8) . '-0000-4000-8000-000000000000', 'sha256' => hash('sha256', 'x'), 'source_translation_artifact_id' => str_repeat('9', 8) . '-0000-4000-8000-000000000000', 'library_version_id' => 802, 'library_hash' => $H_OLD_TARGET, 'import_id' => 0]);
    return i_db(['last_import_json' => $last, 'target' => true, 'target_hash' => $H_OLD_TARGET]);
}
function i_queue_head(string $head): array {
    $db = $GLOBALS['wpdb'];
    $row = IARF_Pandrator_Subtitle_Store::queue_import([
        'binding_id' => 31, 'item_id' => null, 'language_code' => 'pl', 'branch_id' => (string) $db->p_languages[0]['branch_id'],
        'translation_project_id' => (string) $db->p_bindings[0]['translation_project_id'], 'expected_head_artifact_id' => $head,
        'expected_head_revision' => 1, 'origin' => 'application', 'outbox_entry_id' => null, 'actor_user_id' => 7,
    ]);
    i_assert(is_array($row), 'scripted import queued');
    return $row;
}
function i_scripted_service(Import_Scripted_Client $client, Import_Fake_Library $library, Import_Fake_Writer $writer, ?callable $wrap = null): IARF_Pandrator_Subtitle_Import_Service {
    $write = static fn($course_id, array $params) => $writer->replace($course_id, $params);
    return new IARF_Pandrator_Subtitle_Import_Service($client, static fn(array $ctx) => $library->create($ctx), $wrap ? $wrap($write) : $write);
}
$HEAD_A = str_repeat('a', 8) . '-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$HEAD_B = str_repeat('b', 8) . '-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

/* Crash before any write: the stale running row is reclaimed at round start and lands. */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$client->on_content = static function () { throw new RuntimeException('simulated fatal during P12'); };
$queued = i_queue_head($HEAD_A);
try {
    i_scripted_service($client, new Import_Fake_Library(), new Import_Fake_Writer())->attempt_import($queued);
    i_assert(false, 'the crashed attempt should throw');
} catch (RuntimeException $e) {
    i_insert_assert($e);
}
function i_insert_assert(RuntimeException $e): void { i_assert(str_contains($e->getMessage(), 'simulated fatal'), 'the crash propagates'); }
$row_now = IARF_Pandrator_Subtitle_Store::import_entry((int) $queued['id']);
i_assert('running' === $row_now['state'], 'a crashed attempt leaves the row running (before the fix)');
$db->p_imports[0]['updated_at'] = gmdate('Y-m-d H:i:s', time() - 960);
$client->on_content = null;
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
IARF_Pandrator_Subtitle_Outbox::process_round($client, false, i_scripted_service($client, $library, $writer));
i_assert('done' === $db->p_imports[0]['state'], 'a stale running import is reclaimed and lands: ' . json_encode($db->p_imports[0]));
i_assert(1 === count($writer->calls), 'the reclaimed import writes exactly once');

/* Crash after the writer committed: recognised on retry, completes without a hold. */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$writer = new Import_Fake_Writer();
$crash_after_write = static fn(callable $write) => static function ($course_id, array $params) use ($write) {
    $write($course_id, $params);
    throw new RuntimeException('simulated fatal after the writer committed');
};
$queued = i_queue_head($HEAD_A);
try {
    i_scripted_service($client, new Import_Fake_Library(), $writer, $crash_after_write)->attempt_import($queued);
    i_assert(false, 'the crashed attempt should throw');
} catch (RuntimeException $e) {
    i_assert(str_contains($e->getMessage(), 'after the writer committed'), 'the crash after write propagates');
}
i_assert('running' === $db->p_imports[0]['state'] && 1 === count($writer->calls), 'the writer committed and the row stuck running');
$db->p_imports[0]['updated_at'] = gmdate('Y-m-d H:i:s', time() - 960);
IARF_Pandrator_Subtitle_Outbox::process_round($client, false, i_scripted_service($client, new Import_Fake_Library(), $writer));
i_assert('done' === $db->p_imports[0]['state'], 'the crash-after-write import completes on reclaim without a network_changed hold: ' . json_encode($db->p_imports[0]));
i_assert(1 === count($writer->calls), 'the writer is not called again for the already-landed import');
$landed_last = json_decode((string) $db->p_languages[0]['last_import_json'], true);
i_assert(($landed_last['source_translation_artifact_id'] ?? '') === $HEAD_A && (int) ($landed_last['import_id'] ?? 0) === (int) $db->p_imports[0]['id'], 'last_import names the completed import');

/* complete_import fails loudly when the record write fails, then recovers on fetch. */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$writer = new Import_Fake_Writer();
$drop_language = static fn(callable $write) => static function ($course_id, array $params) use ($write) {
    $result = $write($course_id, $params);
    $GLOBALS['wpdb']->p_languages = [];
    return $result;
};
$queued = i_queue_head($HEAD_A);
$result = i_scripted_service($client, new Import_Fake_Library(), $writer, $drop_language)->attempt_import($queued);
i_assert('failed' === ($result['status'] ?? '') && 'last_import_record_failed' === ($result['error_code'] ?? ''), 'a failed last-import record fails loudly instead of done: ' . json_encode($result));
i_assert('failed' === $db->p_imports[0]['state'], 'the row is failed, not done, when its record was not written');
$db->p_languages = [['id' => 41, 'binding_id' => 31, 'language_code' => 'pl', 'pandrator_target_language' => 'pl', 'branch_id' => $client->branch_id, 'branch_session_id' => '', 'last_import_json' => wp_json_encode(['library_version_id' => 802, 'library_hash' => hash('sha256', 'old-polish-target'), 'import_id' => 0])]];
$requeued = IARF_Pandrator_Subtitle_Store::import_requeue((int) $queued['id']);
i_assert('waiting' === ($requeued['state'] ?? ''), 'a failed import can be requeued for fetch');
$result2 = i_scripted_service($client, new Import_Fake_Library(), $writer)->attempt_import($requeued);
i_assert('done' === ($result2['status'] ?? '') && 1 === count($writer->calls), 'the requeued import completes from the already-landed track without writing again');

/* ---- Fixes 2: an older application's import never overwrites a newer one's ---- */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$library = new Import_Fake_Library();
$writer = new Import_Fake_Writer();
$svc = i_scripted_service($client, $library, $writer);
$client->current_head = $HEAD_A;
$row_a = i_queue_head($HEAD_A);
$client->default_status = 'running';
$first_a = $svc->attempt_import($row_a);
$op_a = (string) (IARF_Pandrator_Subtitle_Store::import_entry((int) $row_a['id'])['operation_id'] ?? '');
i_assert('waiting' === ($first_a['status'] ?? '') && '' !== $op_a, 'application A starts its export and waits for it');
$client->current_head = $HEAD_B;
$client->default_status = 'completed';
$row_b = i_queue_head($HEAD_B);
$res_b = $svc->attempt_import($row_b);
i_assert('done' === ($res_b['status'] ?? ''), 'application B lands while A is still exporting');
$notices_before = count(i_notice_jobs('subtitles_import_held'));
$client->ops[$op_a]['status'] = 'completed';
$res_a = $svc->attempt_import(IARF_Pandrator_Subtitle_Store::import_entry((int) $row_a['id']));
i_assert('superseded' === ($res_a['status'] ?? '') && 'superseded' === $db->p_imports[0]['state'], 'the older import finishes superseded instead of overwriting B: ' . json_encode($db->p_imports[0]));
i_assert(1 === count($writer->calls), 'only B was ever written to the course');
$last_b = json_decode((string) $db->p_languages[0]['last_import_json'], true);
i_assert(($last_b['source_translation_artifact_id'] ?? '') === $HEAD_B && (int) ($last_b['import_id'] ?? 0) === (int) $row_b['id'], 'last_import still names B');
i_assert(count(i_notice_jobs('subtitles_import_held')) === $notices_before, 'a superseded import sends no notice');
$requeued_superseded = IARF_Pandrator_Subtitle_Store::import_requeue((int) $row_a['id']);
i_assert('superseded' === ($requeued_superseded['state'] ?? ''), 'a superseded import cannot be requeued');

/* A queued older row behind a newer one is superseded without a notice either. */
$HEAD_C = str_repeat('c', 8) . '-cccc-4ccc-8ccc-cccccccccccc';
$HEAD_D = str_repeat('d', 8) . '-dddd-4ddd-8ddd-dddddddddddd';
$row_c = i_queue_head($HEAD_C);
$row_d = i_queue_head($HEAD_D);
$notices_before = count(i_notice_jobs('subtitles_import_held'));
$res_c = $svc->attempt_import($row_c);
i_assert('superseded' === ($res_c['status'] ?? '') && count(i_notice_jobs('subtitles_import_held')) === $notices_before, 'an older queued row is superseded silently');

/* ---- Fixes 5: the import key includes the binding, so a rebind fetches fresh ---- */
$db = i_scripted_db();
$old_row = i_queue_head($HEAD_A);
$db->update('wp_iarf_lms_pandrator_imports', ['state' => 'held', 'error_code' => 'network_changed_since_import'], ['id' => (int) $old_row['id']]);
$db->p_bindings[0]['id'] = 32;
$db->p_languages[0]['binding_id'] = 32;
$db->p_languages[0]['last_import_json'] = wp_json_encode(['import_id' => null, 'library_hash' => hash('sha256', 'old-polish-target'), 'library_version_id' => 802, 'baseline' => true]);
IARF_Pandrator_Subtitle_Store::reset_cache();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$fetch = i_fetch_service()->fetch_pandrator_outputs(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'include' => ['subtitle'], 'artifact_id' => $HEAD_A], 7);
i_assert(is_array($fetch), 'fetch after rebind answers: ' . json_encode($fetch));
i_assert(32 === (int) ($fetch['subtitle_import']['binding_id'] ?? 0) && (int) ($fetch['subtitle_import']['id'] ?? 0) !== (int) $old_row['id'], 'fetch after unbind and rebind makes a fresh import row for the new binding');
$fresh_row = IARF_Pandrator_Subtitle_Store::import_entry((int) $fetch['subtitle_import']['id']);
$res_fresh = i_scripted_service($client, new Import_Fake_Library(), new Import_Fake_Writer())->attempt_import($fresh_row);
i_assert('done' === ($res_fresh['status'] ?? ''), 'the fresh post-rebind import lands');

/* ---- Fixes 3: an unbind or rebind during an attempt stops the write ---- */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$client->on_content = static function () { $GLOBALS['wpdb']->p_languages = []; $GLOBALS['wpdb']->p_bindings = []; };
$writer = new Import_Fake_Writer();
$res = i_scripted_service($client, new Import_Fake_Library(), $writer)->attempt_import(i_queue_head($HEAD_A));
i_assert('failed' === ($res['status'] ?? '') && 'branch_unbound' === ($res['error_code'] ?? ''), 'an unbind during the attempt fails the import branch_unbound: ' . json_encode($res));
i_assert([] === $writer->calls, 'nothing is written after an unbind during the attempt');

$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$client->on_content = static function () { $GLOBALS['wpdb']->p_languages[0]['branch_id'] = str_repeat('c', 8) . '-cccc-4ccc-8ccc-cccccccccccc'; };
$writer = new Import_Fake_Writer();
$res = i_scripted_service($client, new Import_Fake_Library(), $writer)->attempt_import(i_queue_head($HEAD_A));
i_assert('failed' === ($res['status'] ?? '') && 'branch_unbound' === ($res['error_code'] ?? ''), 'a rebind to another branch during the attempt fails the import branch_unbound: ' . json_encode($res));
i_assert([] === $writer->calls, 'nothing is written after a rebind during the attempt');

/* Bind and unbind answer 409 while an import of that language is running. */
$db = i_scripted_db();
$running_row = i_queue_head($HEAD_A);
$db->update('wp_iarf_lms_pandrator_imports', ['state' => 'running'], ['id' => (int) $running_row['id']]);
$project_id_run = (string) $db->p_bindings[0]['translation_project_id'];
$branch_run_id = (string) $db->p_languages[0]['branch_id'];
$GLOBALS['pandrator_replay_map'] = [];
$GLOBALS['test_http_requests'] = [];
$bind_blocked = i_fetch_service()->bind(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'translation_project_id' => $project_id_run, 'branches' => [['language' => 'pl', 'branch_id' => $branch_run_id]], 'expected_revision' => 5], 7);
i_assert(is_wp_error($bind_blocked) && 'pandrator_import_running' === $bind_blocked->get_error_code() && 409 === ($bind_blocked->get_error_data()['status'] ?? null), 'bind answers pandrator_import_running while an import runs: ' . json_encode(is_wp_error($bind_blocked) ? $bind_blocked->get_error_code() : $bind_blocked));
$unbind_blocked = i_fetch_service()->unbind(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'language' => 'pl', 'expected_revision' => 5], 7);
i_assert(is_wp_error($unbind_blocked) && 'pandrator_import_running' === $unbind_blocked->get_error_code(), 'unbind answers pandrator_import_running while an import runs');
i_assert([] === i_requests(), 'a blocked bind or unbind makes no Pandrator calls');
$db->update('wp_iarf_lms_pandrator_imports', ['state' => 'waiting'], ['id' => (int) $running_row['id']]);
$bind_free = i_fetch_service()->bind(['course_id' => 11, 'entity_type' => 'syllabus', 'entity_id' => 21, 'timeline_group' => 'original', 'translation_project_id' => $project_id_run, 'branches' => [['language' => 'pl', 'branch_id' => $branch_run_id]], 'expected_revision' => 999], 7);
i_assert(is_wp_error($bind_free) && 'pandrator_import_running' !== $bind_free->get_error_code(), 'a waiting (not running) import does not block binding');

/* ---- Fixes 4: the first import respects Network changes made after binding ---- */
$db = i_db(['target' => true, 'target_hash' => hash('sha256', 'staff-upload-after-binding')]);
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$writer = new Import_Fake_Writer();
$res = i_scripted_service($client, new Import_Fake_Library(), $writer)->attempt_import(i_queue_head($HEAD_A));
i_assert('held' === ($res['status'] ?? '') && 'network_changed_since_import' === ($res['error_code'] ?? ''), 'a first import over a track uploaded after binding is held: ' . json_encode($res));
i_assert([] === $writer->calls, 'the held first import writes nothing');

/* A bind-time baseline (import_id null) passes the guard when the track is unchanged since binding. */
$GLOBALS['H_OLD_TARGET'] = hash('sha256', 'old-polish-target');
$baseline = wp_json_encode(['import_id' => null, 'library_hash' => hash('sha256', 'old-polish-target'), 'library_version_id' => 802, 'baseline' => true]);
$db = i_db(['last_import_json' => $baseline, 'target' => true, 'target_hash' => hash('sha256', 'old-polish-target')]);
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$writer = new Import_Fake_Writer();
$res = i_scripted_service($client, new Import_Fake_Library(), $writer)->attempt_import(i_queue_head($HEAD_A));
i_assert('done' === ($res['status'] ?? ''), 'a first import over the bind-time track lands: ' . json_encode($res));
i_assert(hash('sha256', 'old-polish-target') === (string) ($writer->calls[0][1]['expected_subtitle_hash'] ?? ''), 'the writer guard is the bind-time baseline hash');

/* ---- Fixes 7: a completed export is collected whatever its age ---- */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$queued = i_queue_head($HEAD_A);
$op_done = 'op-' . substr(md5($HEAD_A . (string) $queued['preview_key']), 0, 8);
$client->ops[$op_done] = ['head' => $HEAD_A, 'art' => 'art-' . $HEAD_A, 'bytes' => Import_Scripted_Client::srt($HEAD_A), 'status' => 'completed', 'expired' => true];
$db->update('wp_iarf_lms_pandrator_imports', ['operation_id' => $op_done, 'preview_digest' => str_repeat('a', 64)], ['id' => (int) $queued['id']]);
$res = i_scripted_service($client, new Import_Fake_Library(), new Import_Fake_Writer())->attempt_import(IARF_Pandrator_Subtitle_Store::import_entry((int) $queued['id']));
i_assert('done' === ($res['status'] ?? ''), 'a completed operation with expired=true is collected from its manifest: ' . json_encode($res));

/* ---- Fixes 8: only a subtitle artifact is chosen from the manifest ---- */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$queued = i_queue_head($HEAD_A);
$op_mixed = 'op-' . substr(md5($HEAD_A . (string) $queued['preview_key']), 0, 8);
$srt_a = Import_Scripted_Client::srt($HEAD_A);
$json_sidecar = '{"cues":1}';
$client->ops[$op_mixed] = ['head' => $HEAD_A, 'art' => 'unused', 'bytes' => $srt_a, 'status' => 'completed', 'artifacts' => [
    ['artifact_id' => 'art-json', 'sha256' => hash('sha256', $json_sidecar), 'size_bytes' => strlen($json_sidecar), 'output_kind' => 'json', 'filename' => 'pl.json', 'source_translation_artifact_id' => $HEAD_A, 'source_translation_revision' => 1, '_bytes' => $json_sidecar],
    ['artifact_id' => 'art-srt', 'sha256' => hash('sha256', $srt_a), 'size_bytes' => strlen($srt_a), 'output_kind' => 'srt', 'filename' => 'pl.srt', 'source_translation_artifact_id' => $HEAD_A, 'source_translation_revision' => 1, '_bytes' => $srt_a],
]];
$res = i_scripted_service($client, new Import_Fake_Library(), new Import_Fake_Writer())->attempt_import($queued);
i_assert('done' === ($res['status'] ?? ''), 'the subtitle artifact behind a JSON sidecar is imported: ' . json_encode($res));
i_assert(in_array('P12 art-srt', $client->calls, true) && !in_array('P12 art-json', $client->calls, true), 'only the subtitle artifact is downloaded');

/* ---- Fixes 6: staff see why an import is held, and are told each time ---- */
$db = i_scripted_db();
$client = new Import_Scripted_Client();
$client->branch_id = (string) $db->p_languages[0]['branch_id'];
$client->current_head = $HEAD_A;
$set_target_hash = static function (string $hash) use ($db): void {
    $db->lms_library_versions[802]['source_hash'] = $hash;
    foreach ($db->lms_media_sources as $i => $s) if ((int) $s['id'] === 611) $db->lms_media_sources[$i]['source_hash'] = $hash;
};
$set_target_hash(hash('sha256', 'changed-once'));
$queued = i_queue_head($HEAD_A);
$res = i_scripted_service($client, new Import_Fake_Library(), new Import_Fake_Writer())->attempt_import($queued);
i_assert('held' === ($res['status'] ?? '') && 'network_changed_since_import' === ($res['error_code'] ?? ''), 'the changed track holds the import');
$status = i_fetch_service()->status();
i_assert(is_array($status) && 1 === count($status['held_imports'] ?? []), 'pandrator_status lists held imports: ' . json_encode($status['held_imports'] ?? null));
$held_status = $status['held_imports'][0];
i_assert('network_changed_since_import' === ($held_status['error_code'] ?? '') && str_contains((string) ($held_status['reason'] ?? ''), 'changed in the Network'), 'the held import carries its code and a short reason');
$held_jobs_1 = i_notice_jobs('subtitles_import_held');
i_assert(1 === count($held_jobs_1), 'staff are told about the hold');
IARF_Pandrator_Subtitle_Notices::deliver($held_jobs_1[0][1][0]);
$mail1 = (string) ($GLOBALS['pandrator_emails'][0]['content'] ?? '');
i_assert(str_contains($mail1, 'changed in the Network') && str_contains($mail1, 'unbind and rebind'), 'the notice names the reason and what to do: ' . $mail1);
$set_target_hash(hash('sha256', 'old-polish-target'));
$requeued = IARF_Pandrator_Subtitle_Store::import_requeue((int) $queued['id']);
i_assert('waiting' === ($requeued['state'] ?? '') && '' === (string) ($requeued['error_code'] ?? '') && 'network_changed_since_import' === (string) ($requeued['last_error_code'] ?? ''), 'requeue keeps the last error in the row history: ' . json_encode($requeued));
$set_target_hash(hash('sha256', 'changed-twice'));
$res2 = i_scripted_service($client, new Import_Fake_Library(), new Import_Fake_Writer())->attempt_import($requeued);
i_assert('held' === ($res2['status'] ?? ''), 'the requeued import is held again on the new change');
$held_jobs_2 = i_notice_jobs('subtitles_import_held');
i_assert(2 === count($held_jobs_2), 'a requeued import held again is told again');
i_assert(($held_jobs_1[0][1][0]['seed'] ?? null) !== ($held_jobs_2[1][1][0]['seed'] ?? null), 'the second telling has its own ledger seed including attempts');

function d_branch_id(array $requests): string {
    foreach ($requests as $r) {
        if (isset($r['args']['body'])) {
            $body = json_decode((string) $r['args']['body'], true);
            if (is_array($body['selected_branch_ids'] ?? null)) return (string) $body['selected_branch_ids'][0];
        }
    }
    throw new RuntimeException('no preview request');
}

echo "Pandrator import test passed ({$assertions} assertions).\n";
