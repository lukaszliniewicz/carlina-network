<?php
/** Isolated regression tests: no real Zoom requests or WordPress data writes. */
declare(strict_types=1);
define('ABSPATH', __DIR__ . '/');
class WP_Error {
    public function __construct(private string $code, private string $message, private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
class WP_REST_Response {
    public array $headers = [];
    public function __construct(public mixed $data, public int $status = 200) {}
    public function header(string $key, string $value): void { $this->headers[$key] = $value; }
}
function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
function current_user_can(string $v): bool { return $GLOBALS['admin'] ?? false; }
function get_option(string $key, mixed $default = false): mixed { return $key === 'iarf_zoom_host_user' ? 'host@example.test' : 'fixture'; }
function iarf_get_config_secret(string $key): string { return 'fixture-secret'; }
function get_transient(string $key): mixed { return $GLOBALS['token'] ?? 'fixture-token'; }
function delete_transient(string $key): bool { $GLOBALS['token'] = false; return true; }
function set_transient(string $key, mixed $value, int $ttl): bool { $GLOBALS['token'] = $value; return true; }
function sanitize_text_field(string $v): string { return trim(strip_tags($v)); }
function sanitize_key(string $v): string { return strtolower($v); }
function wp_parse_url(string $u, int $part = -1): mixed { return parse_url($u, $part); }
function add_query_arg(array $q, string $u): string { return $u . '?' . http_build_query($q); }
function register_rest_route(string $ns, string $path, array $args): void { $GLOBALS['routes'][$path] = $args; }
function wp_remote_get(string $url, array $args): mixed {
    $GLOBALS['http_calls'][] = [$url, $args];
    if (!$GLOBALS['responses']) throw new RuntimeException('Unexpected HTTP request: ' . $url);
    return array_shift($GLOBALS['responses']);
}
function wp_safe_remote_get(string $url, array $args): mixed { return wp_remote_get($url, $args); }
function wp_remote_post(string $url, array $args): mixed {
    $GLOBALS['auth_refreshes'] = ($GLOBALS['auth_refreshes'] ?? 0) + 1;
    return response(200, ['access_token' => 'refreshed-fixture', 'expires_in' => 3600]);
}
function wp_remote_retrieve_response_code(array $r): int { return $r['status']; }
function wp_remote_retrieve_body(array $r): string { return $r['body']; }
function wp_remote_retrieve_header(array $r, string $key): mixed { return $r['headers'][$key] ?? ''; }
function response(int $status, mixed $body, array $headers = []): array { return ['status' => $status, 'body' => is_string($body) ? $body : json_encode($body), 'headers' => $headers]; }
function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException('FAIL: ' . $label); $GLOBALS['checks'] = ($GLOBALS['checks'] ?? 0) + 1; }
function error_is(mixed $v, string $code): bool { return is_wp_error($v) && $v->get_error_code() === $code; }
$root = dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/';
foreach (['lms/services/class-zoom-service.php', 'services/class-zoom-transcript-processor.php', 'services/class-zoom-read-service.php', 'api/class-admin-zoom-read-controller.php', 'class-mcp-zoom-tools.php'] as $file) require $root . $file;
function cue(string $text, int $n = 1): string { return "$n\n00:00:01.000 --> 00:00:02.000\n$text\n\n"; }
$vtt = "\xEF\xBB\xBFWEBVTT\r\n\r\n" . str_replace("\n", "\r\n", cue('Luke: Hello &amp; welcome.') . cue('Luke: Second sentence.', 2) . cue('Emma: Thank you.', 3) . cue('Luke: Again.', 4));
$p = IARF_Zoom_Transcript_Processor::process($vtt);
check($p['text'] === "Luke: Hello & welcome. Second sentence.\n\nEmma: Thank you.\n\nLuke: Again.", 'VTT merging, boundaries, BOM, CRLF and entities');
check($p['cue_count'] === 4 && $p['turn_count'] === 3 && $p['speakers'] === ['Luke', 'Emma'], 'counts and speaker order');
$cases = [
    [cue('<v Luke>Hello <b>world</b>.</v><v Emma>Hi.</v>'), "Luke: Hello world.\n\nEmma: Hi."],
    [cue('Luke: A') . cue('Unlabelled') . cue('Luke: B'), "Luke: A\n\nUnlabelled\n\nLuke: B"],
    [cue("Łukasz: Cześć\nświecie.") . cue('Łukasz: Zażółć 😀'), 'Łukasz: Cześć świecie. Zażółć 😀'],
    [cue("Luke: A\nEmma: B"), "Luke: A\n\nEmma: B"],
    ["NOTE ignore metadata\n\nSTYLE\n::cue { color: red; }\n\n" . cue('Luke: 2 < 3 and <unknown> stay.'), 'Luke: 2 < 3 and <unknown> stay.'],
];
foreach ($cases as [$body, $expected]) { $p = IARF_Zoom_Transcript_Processor::process("WEBVTT\n\n" . $body); check($p['text'] === $expected, 'voice tags, unknown speakers, multiline, markup: ' . $expected); }
$p = IARF_Zoom_Transcript_Processor::process("1\n00:00:01,000 --> 00:00:02,000\nLuke: SRT.\n\n2\n00:00:02,000 --> 00:00:03,000\nLuke: Works.");
check($p['text'] === 'Luke: SRT. Works.', 'SRT support');
$p = IARF_Zoom_Transcript_Processor::process("[00:00:01] Luke: Plain\n00:00:02 Luke: text\n[00:00:03] Emma: Yes");
check($p['text'] === "Luke: Plain text\n\nEmma: Yes", 'timestamped plain text');
foreach ([["WEBVTT\n\ncorrupt block", 'zoom_transcript_format'], ["WEBVTT\n00:00:01.000 --> 00:00:02.000\nLost\n\n" . cue('Later'), 'zoom_transcript_format'], ['', 'zoom_transcript_empty'], ["\xff", 'zoom_transcript_encoding']] as [$body, $code]) check(error_is(IARF_Zoom_Transcript_Processor::process($body), $code), 'invalid transcript fails explicitly');
class FakeZoom {
    public array $calls = []; public array $queue = []; public string $raw = '';
    public function configured_meeting_host(): string { return 'host@example.test'; }
    public function read_resource(string $path, array $query = [], string $scope = ''): mixed {
        $this->calls[] = [$path, $query, $scope];
        if (!$this->queue) throw new RuntimeException('Unexpected provider request: ' . $path);
        return array_shift($this->queue);
    }
    public function download_transcript(string $url): string { return $this->raw; }
}
$f = new FakeZoom(); $s = new IARF_Zoom_Read_Service($f);
$f->queue = [['meetings' => [['id' => 12345678901, 'uuid' => 'abc==', 'topic' => 'Meeting', 'start_url' => 'secret', 'password' => 'secret', 'download_access_token' => 'secret']], 'next_page_token' => 'next', 'total_records' => 2]];
$r = $s->read(['action' => 'list_meetings']);
check($f->calls[0][0] === '/users/host%40example.test/meetings' && $f->calls[0][1]['type'] === 'upcoming_meetings', 'configured host and upcoming occurrences');
check($r['has_more'] && $r['next_page_token'] === 'next' && $r['meetings'][0]['id'] === '12345678901', 'pagination and string IDs');
check(!str_contains(json_encode($r), 'secret'), 'meeting credential redaction');
$today = gmdate('Y-m-d'); $yesterday = gmdate('Y-m-d', time() - 86400);
$f->queue = [['meetings' => []]];
$r = $s->read(['action' => 'list_meetings', 'period' => 'past', 'from' => $yesterday, 'to' => $today]);
check(str_starts_with(end($f->calls)[0], '/report/users/') && $r['source'] === 'meeting_reports' && str_contains($r['coverage'], 'two unique participants'), 'past reports and explicit limitations');
foreach ([['from' => '2026-02-30'], ['from' => '2025-01-01', 'to' => '2025-03-01'], ['to' => '2099-01-01'], ['page_size' => 0], ['page_size' => 101], ['next_page_token' => "bad\n"]] as $bad) check(is_wp_error($s->read(array_merge(['action' => 'list_meetings', 'period' => 'past'], $bad))), 'invalid list input');
check(is_wp_error($s->read(['action' => 'list_meetings', 'from' => $today])), 'upcoming dates not ignored');
check(IARF_Zoom_Read_Service::encode_identifier('/abc//==') === '%252Fabc%252F%252F%253D%253D', 'special UUID double encoding');
check(IARF_Zoom_Read_Service::encode_identifier('a/b+=') === 'a%2Fb%2B%3D', 'normal UUID encoding');
foreach (['https://zoom.us/x', '%2Fabc', '../abc', 'a?b', [], 123] as $bad) check(is_wp_error(IARF_Zoom_Read_Service::encode_identifier($bad)), 'invalid identifier');
$f->queue = [['meetings' => [['uuid' => 'old==', 'start_time' => '2026-08-01T12:00:00Z']]]];
$r = $s->read(['action' => 'list_instances', 'meeting_id' => '12345678901']);
check(end($f->calls)[0] === '/past_meetings/12345678901/instances' && $r['meetings'][0]['uuid'] === 'old==', 'past instance discovery');
check(is_wp_error($s->read(['action' => 'list_instances', 'meeting_id' => 'abc=='])), 'instance lookup requires series ID');
$file = ['id' => 'file-a', 'file_type' => 'TRANSCRIPT', 'file_extension' => 'VTT', 'recording_type' => 'audio_transcript', 'status' => 'completed', 'download_url' => 'https://us02web.zoom.us/rec/download/secret'];
$recording = ['uuid' => 'abc==', 'id' => 12345678901, 'recording_files' => [$file], 'password' => 'secret'];
$f->queue = [$recording]; $r = $s->read(['action' => 'get_recordings', 'meeting_id' => 'abc==']);
check($r['meeting']['transcript_status'] === 'available' && !str_contains(json_encode($r), 'secret'), 'recording metadata safe projection');
$f->raw = $vtt; $f->queue = [$recording]; $r = $s->transcript(['meeting_id' => 'abc==', 'mode' => 'raw']);
check($r['text'] === $vtt && $r['raw_sha256'] === hash('sha256', $vtt) && !$r['has_more'], 'raw byte preservation');
$f->queue = [$recording]; $r = $s->transcript(['meeting_id' => 'abc==']);
check($r['statistics']['turn_count'] === 3 && !str_contains($r['text'], '-->'), 'processed output');
$f->raw = str_repeat("Zażółć 😀\r\n", 50); $joined = ''; $offset = 0; $sha = '';
do {
    $f->queue = [$recording]; $page = $s->transcript(['meeting_id' => 'abc==', 'mode' => 'raw', 'offset' => $offset, 'limit' => 7, 'expected_sha256' => $sha]);
    if (is_wp_error($page)) throw new RuntimeException('Pagination failed');
    $joined .= $page['text']; $offset = $page['next_offset']; $sha = $page['sha256'];
} while ($page['has_more']);
check($joined === $f->raw, 'Unicode pages reconstruct exact raw bytes');
$f->queue = [$recording]; check(error_is($s->transcript(['meeting_id' => 'abc==', 'mode' => 'raw', 'expected_sha256' => str_repeat('0', 64)]), 'zoom_transcript_changed'), 'revision guard');
foreach ([['mode' => 'summary'], ['source' => 'url'], ['limit' => 16001], ['offset' => -1], ['recording_file_id' => '../secret'], ['expected_sha256' => 'x']] as $bad) check(is_wp_error($s->transcript(['meeting_id' => 'abc=='] + $bad)), 'invalid transcript input');
$two = array_replace($recording, ['recording_files' => [$file, array_replace($file, ['id' => 'file-b', 'status' => 'processing'])]]);
$f->queue = [$two]; check(error_is($s->transcript(['meeting_id' => 'abc==']), 'zoom_transcript_ambiguous'), 'multiple files, including unfinished, require selection');
$f->queue = [$two]; $r = $s->transcript(['meeting_id' => 'abc==', 'mode' => 'raw', 'recording_file_id' => 'file-a']);
check($r['recording_file_id'] === 'file-a', 'explicit file selection');
$f->queue = [$two]; check(error_is($s->transcript(['meeting_id' => 'abc==', 'recording_file_id' => 'file-b']), 'zoom_transcript_processing'), 'unfinished transcript');
$f->queue = [new WP_Error('zoom_not_found', 'none', ['status' => 404]), ['can_download' => true, 'download_url' => $file['download_url']]];
$r = $s->transcript(['meeting_id' => 'abc==', 'mode' => 'raw']); check($r['source'] === 'meeting_transcript', 'dedicated transcript fallback');
$f->queue = [new WP_Error('zoom_scope_or_plan_required', 'denied', ['status' => 403]), new WP_Error('zoom_not_found', 'none', ['status' => 404])];
check(error_is($s->transcript(['meeting_id' => 'abc==']), 'zoom_scope_or_plan_required'), 'permission errors not masked by fallback');
check(!IARF_Zoom_Read_Service::is_transcript(['file_extension' => 'VTT', 'recording_type' => 'timeline']), 'not every VTT is a transcript');
$f->queue = [['can_download' => false, 'download_restriction_reason' => 'NOT_READY']];
$r = $s->transcript(['meeting_id' => 'abc==', 'source' => 'meeting']);
check(error_is($r, 'zoom_transcript_unavailable') && $r->get_error_data()['status'] === 409 && $r->get_error_data()['retryable'], 'dedicated transcript readiness reported');
$f->queue = [['can_download' => false, 'download_url' => $file['download_url'], 'download_restriction_reason' => 'DELETED_OR_TRASHED']];
check(error_is($s->transcript(['meeting_id' => 'abc==', 'source' => 'meeting']), 'zoom_transcript_unavailable'), 'download prohibition respected even with URL');
$f->queue = [['id' => 123]];
check(error_is($s->read(['action' => 'get_recordings', 'meeting_id' => 'abc==']), 'zoom_invalid_response'), 'malformed recordings are not an empty result');
$f->queue = [['unexpected' => 'data']];
check(error_is($s->read(['action' => 'list_instances', 'meeting_id' => '12345678901']), 'zoom_invalid_response'), 'malformed instance response fails closed');
$f->queue = [array_replace($recording, ['recording_files' => [array_replace($file, ['status' => 'failed'])]])];
$r = $s->transcript(['meeting_id' => 'abc==']);
check(error_is($r, 'zoom_transcript_unavailable') && !$r->get_error_data()['retryable'], 'failed transcript is not reported as still processing');
check(is_wp_error($s->read(['action' => 'get_meeting', 'meeting_id' => 'abc==', 'period' => 'live'])), 'invalid detail period rejected');
$provider = new IARF_LMS_Zoom_Service();
$GLOBALS['http_calls'] = []; $GLOBALS['responses'] = [response(200, ['meetings' => []])];
check(is_array($provider->read_resource('/users/host/meetings')) && $GLOBALS['http_calls'][0][1]['redirection'] === 0, 'native read transport disables implicit redirects');
check(error_is($provider->read_resource('/users/host/settings'), 'zoom_invalid_resource'), 'transport path allowlist');
$GLOBALS['responses'] = [response(401, ['code' => 124]), response(200, ['meetings' => []])];
check(is_array($provider->read_resource('/users/host/meetings')) && $GLOBALS['auth_refreshes'] === 1, 'one OAuth refresh');

$refresh_before       = $GLOBALS['auth_refreshes'];
$calls_before         = count( $GLOBALS['http_calls'] );
$GLOBALS['responses'] = array( response( 401, array( 'code' => 124 ) ), response( 401, array( 'code' => 124 ) ) );
$expired_twice        = $provider->read_resource( '/users/host/meetings' );
check(
	error_is( $expired_twice, 'zoom_read_failed' )
	&& 503 === $expired_twice->get_error_data()['status']
	&& false === $expired_twice->get_error_data()['retryable']
	&& 1 === $GLOBALS['auth_refreshes'] - $refresh_before
	&& 2 === count( $GLOBALS['http_calls'] ) - $calls_before
	&& array() === $GLOBALS['responses'],
	'A second expired token stops after one refresh and two read attempts'
);

$GLOBALS['responses'] = [response(400, ['code' => 4711, 'message' => 'secret provider text'])];
$r = $provider->read_resource('/users/host/meetings', [], 'meeting:read:list_meetings:admin');
check(error_is($r, 'zoom_scope_or_plan_required') && !str_contains($r->get_error_message(), 'secret'), 'scope diagnostics redacted');
$GLOBALS['responses'] = [response(429, ['code' => 429], ['retry-after' => 30])];
$r = $provider->read_resource('/users/host/meetings'); check($r->get_error_data()['retry_after_seconds'] === 30, 'rate limit backoff');
$GLOBALS['responses'] = [response(200, '<html>login</html>')]; check(error_is($provider->read_resource('/users/host/meetings'), 'zoom_invalid_response'), 'invalid JSON fails closed');
foreach (['http://zoom.us/rec/x', 'https://zoom.us.evil.test/rec/x', 'https://evil.test/rec/x', 'https://zoom.us:444/rec/x', 'https://user:pass@zoom.us/rec/x', 'https://127.0.0.1/rec/x', 'https://zoom.us/oauth/token', 'file:///etc/passwd'] as $url) check(error_is($provider->download_transcript($url), 'zoom_unsafe_download'), 'unsafe transcript URL rejected');
$GLOBALS['responses'] = [response(302, '', ['location' => 'https://evil.test/rec/steal'])]; $before = count($GLOBALS['http_calls']);
check(error_is($provider->download_transcript($file['download_url']), 'zoom_unsafe_download') && count($GLOBALS['http_calls']) === $before + 1, 'redirect cannot exfiltrate bearer token');
$GLOBALS['responses'] = [response(302, '', ['location' => '/rec/download/next']), response(200, $vtt, ['content-type' => 'text/vtt'])];
check($provider->download_transcript($file['download_url']) === $vtt, 'safe relative redirect');
foreach ([response(200, '<html>login</html>', ['content-type' => 'text/html']), response(200, '{"error":"denied"}', ['content-type' => 'application/json']), response(200, "a\0b"), response(200, "\xff")] as $bad) {
    $GLOBALS['responses'] = [$bad]; check(error_is($provider->download_transcript($file['download_url']), 'zoom_invalid_transcript'), 'invalid download content rejected');
}
$GLOBALS['responses'] = [response(200, 'text', ['content-length' => 8388609])]; check(error_is($provider->download_transcript($file['download_url']), 'zoom_transcript_too_large'), 'bounded download');
$signed_url = 'https://ssrweb.zoom.us/object/fixture.vtt?Policy=fixture-policy&Signature=fixture-signature&Key-Pair-Id=fixture-key';
$GLOBALS['responses'] = [response(302, '', ['location' => $signed_url]), response(200, $vtt, ['content-type' => 'text/vtt'])];
$before = count($GLOBALS['http_calls']);
check($provider->download_transcript($file['download_url']) === $vtt, 'exact signed Zoom storage redirect supported');
check(isset($GLOBALS['http_calls'][$before][1]['headers']['Authorization']) && !isset($GLOBALS['http_calls'][$before + 1][1]['headers']['Authorization']), 'OAuth header never reaches another origin');
$GLOBALS['responses'] = [response(302, '', ['location' => $signed_url]), response(401, '')];
$refresh_before = $GLOBALS['auth_refreshes'];
check(is_wp_error($provider->download_transcript($file['download_url'])) && $GLOBALS['auth_refreshes'] === $refresh_before, 'storage 401 cannot trigger OAuth credential retry');
foreach ([$signed_url . '&access_token=fixture', $signed_url . '&ACCESS%5Ftoken=fixture', $signed_url . '&authorization=fixture', str_replace('ssrweb.zoom.us', 'd123.cloudfront.net', $signed_url), str_replace('ssrweb.zoom.us', 'ssrweb.zoom.us.evil.test', $signed_url), 'https://ssrweb.zoom.us/object/unsigned.vtt'] as $unsafe) {
    $GLOBALS['responses'] = [response(302, '', ['location' => $unsafe])]; $before = count($GLOBALS['http_calls']);
    check(error_is($provider->download_transcript($file['download_url']), 'zoom_unsafe_download') && count($GLOBALS['http_calls']) === $before + 1, 'unsafe redirect or credential-bearing query refused before fetch');
}
check(error_is($provider->download_transcript($signed_url), 'zoom_unsafe_download'), 'signed storage cannot be an initial credentialed URL');
$GLOBALS['responses'] = [response(302, '', ['location' => 'https://us03web.zoom.us/rec/download/next']), response(200, $vtt)];
$before = count($GLOBALS['http_calls']);
check($provider->download_transcript($file['download_url']) === $vtt && !isset($GLOBALS['http_calls'][$before + 1][1]['headers']['Authorization']), 'cross-origin Zoom recording redirect is also credential-free');
$controller = new IARF_Admin_Zoom_Read_Controller($s);
$request = new class { public function get_param(string $name): mixed { return ['action' => 'list_meetings', 'meeting_id' => 'abc=='][$name] ?? null; } };
$GLOBALS['admin'] = false; $before = count($f->calls);
check(error_is($controller->read($request), 'rest_forbidden') && error_is($controller->transcript($request), 'rest_forbidden') && count($f->calls) === $before, 'non-admin blocked before I/O');
$GLOBALS['admin'] = true; $f->queue = [['meetings' => []]]; $r = $controller->read($request);
check($r->headers['Cache-Control'] === 'private, no-store', 'private no-store responses');
$controller->register_routes(); check(count($GLOBALS['routes']) === 2 && $GLOBALS['routes']['/admin/zoom/transcript']['args']['meeting_id']['required'], 'route schemas');
$tools = IARF_MCP_Zoom_Tools::tool_definitions(); check(count($tools) === 3, 'existing creation plus two new tools');
foreach (array_slice($tools, 1) as $tool) check($tool['annotations']['readOnlyHint'] && !$tool['annotations']['destructiveHint'], 'read-only annotations');
$op = IARF_MCP_Zoom_Tools::resolve('iarf_zoom_transcript', ['meeting_id' => '/abc//==', 'mode' => 'raw', 'url' => 'https://evil.test']);
check($op['method'] === 'GET' && $op['arguments']['query']['meeting_id'] === '/abc//==' && !isset($op['arguments']['query']['url']), 'native dispatch and allowed fields');
$op = IARF_MCP_Zoom_Tools::resolve('iarf_zoom_meetings', ['action' => 'create', 'topic' => 'Test']); check($op['method'] === 'POST', 'create dispatch unchanged');
echo 'Zoom reads/transcripts: ' . $GLOBALS['checks'] . " checks passed.\n";
