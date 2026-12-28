<?php
/** E5 event translation review surface: REST permissions, 503 gating and CLI. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(private string $code, private string $message = '', private array $data = []) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
final class WP_REST_Response {
    public function __construct(private $data = null, private int $status = 200, private array $headers = []) {}
    public function get_data() { return $this->data; }
    public function get_status(): int { return $this->status; }
    public function get_headers(): array { return $this->headers; }
    public function header(string $name, string $value): void { $this->headers[$name] = $value; }
}
final class WP_REST_Request {
    public function __construct(private string $method, private string $route, private array $params = []) {}
    public function get_route(): string { return $this->route; }
    public function get_method(): string { return $this->method; }
    /** WordPress merges URL (route) parameters into get_params(), and they win. */
    public function get_params(): array {
        $url = [];
        if (preg_match('#/events/(?P<id>\d+)/translations(?:/(?P<lang>[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*))?#', $this->route, $matches)) {
            $url['id'] = (int) $matches['id'];
            if (!empty($matches['lang'])) $url['lang'] = $matches['lang'];
        }
        return array_merge($this->params, $url);
    }
    public function get_param($key) { return $this->get_params()[$key] ?? null; }
}
function rest_ensure_response($value) { return $value instanceof WP_REST_Response ? $value : new WP_REST_Response($value); }
function rest_convert_error_to_response($error) { return new WP_REST_Response(['code' => $error->get_error_code()], (int) ($error->get_error_data()['status'] ?? 400)); }
function rest_sanitize_boolean($value) { return filter_var($value, FILTER_VALIDATE_BOOLEAN); }
function register_rest_route(string $namespace, string $path, array $endpoints): void { $GLOBALS['event_surface_routes'][$namespace . $path] = $endpoints; }
function get_current_user_id(): int { return (int) ($GLOBALS['event_surface_actor'] ?? 1); }
function current_user_can(string $capability): bool { return 'manage_options' === $capability && !empty($GLOBALS['event_surface_admin']); }
function get_option($name, $default = false) { return $GLOBALS['event_surface_options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null): bool { $GLOBALS['event_surface_options'][$name] = $value; return true; }
function add_option($name, $value, $deprecated = '', $autoload = null): bool { if (array_key_exists($name, $GLOBALS['event_surface_options'])) return false; $GLOBALS['event_surface_options'][$name] = $value; return true; }
function wp_json_encode($value) { return json_encode($value, JSON_THROW_ON_ERROR); }

final class IARF_Cal_Database {
    public static function get_event($event_id) {
        if ((int) $event_id < 1) return null;
        return (object) ['id' => (int) $event_id, 'recurrence_id' => 7 === (int) $event_id ? 'rec-7' : ''];
    }
}
final class WP_CLI {
    public static array $lines = [];
    public static array $errors = [];
    public static function line($message): void { self::$lines[] = (string) $message; }
    public static function error($message): void { self::$errors[] = (string) $message; throw new RuntimeException('wp_cli_error'); }
}

final class Event_Surface_Service {
    public bool $enabled = true;
    public array $calls = [];
    public function key_for_event(array $row) { return 'event:' . (int) $row['id']; }
    private function unavailable(): WP_Error { return new WP_Error('event_translations_unavailable', 'Event translations are unavailable.', ['status' => 503]); }
    public function translations_for_key(string $key) {
        if (!$this->enabled) return $this->unavailable();
        return ['key' => $key, 'event_id' => 12, 'source_language' => 'en', 'source_hash' => str_repeat('a', 64), 'translations' => [
            ['key' => $key, 'target_language' => 'pl', 'working_revision' => 2, 'published_revision' => 1, 'working' => ['title' => 'Tytuł', 'html' => '<p>Treść</p>', 'status' => 'in_review'], 'published' => ['title' => 'Tytuł', 'html' => '<p>Treść</p>'], 'stale' => ['working' => false, 'published' => false]],
        ]];
    }
    public function status(string $key, string $language) {
        if (!$this->enabled) return $this->unavailable();
        return ['key' => $key, 'target_language' => $language, 'working_revision' => 2, 'published_revision' => 1, 'working' => ['title' => 'Tytuł', 'html' => '<p>Treść</p>', 'status' => 'in_review'], 'published' => null, 'stale' => ['working' => false, 'published' => true]];
    }
    public function execute(string $action, array $args, int $actor) {
        if (!$this->enabled) return $this->unavailable();
        $this->calls[] = [$action, $args, $actor];
        return ['key' => $args['key'], 'target_language' => $args['target_language'], 'published_revision' => 2];
    }
}

final class IARF_Activity_Translation_Schema {
    public static int $installs = 0;
    public static function install() { self::$installs++; $GLOBALS['event_surface_options']['iarf_activity_translations_schema_version'] = 2; return true; }
    public static function status() { return ['ready' => true, 'enabled' => true]; }
}
final class Event_Surface_Schema_DB {
    public string $last_error = '';
    public string $prefix = 'wp_';
    public bool $table_exists = false;
    public bool $in_transaction = false;
    public bool $suppressed = false;
    public array $last_args = [];
    public function prepare(string $query, ...$args): string {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $this->last_args = $args;
        $index = 0;
        return preg_replace_callback('/%([isd])/i', function ($matches) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            if ('i' === strtolower($matches[1])) return '`' . str_replace('`', '``', (string) $value) . '`';
            if ('d' === strtolower($matches[1])) return (string) (int) $value;
            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $query);
    }
    public function query(string $sql) {
        $this->last_error = '';
        $statement = strtoupper(trim($sql));
        if (str_starts_with($statement, 'SAVEPOINT ')) return 0;
        if (str_starts_with($statement, 'RELEASE SAVEPOINT ')) { if (!$this->in_transaction) { $this->last_error = 'SAVEPOINT does not exist'; return false; } return 0; }
        if ('START TRANSACTION' === $statement) { $this->in_transaction = true; return 0; }
        if (str_starts_with($statement, 'CREATE TABLE')) { $this->table_exists = true; return true; }
        if (str_starts_with($statement, 'ALTER TABLE')) return true;
        return 0;
    }
    public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }
    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, '@@session.autocommit')) return '1';
        if (str_contains($sql, 'SELECT ENGINE')) return $this->table_exists ? 'InnoDB' : null;
        if (str_contains($sql, 'SHOW COLUMNS') && str_contains($sql, 'LIKE')) {
            $name = (string) end($this->last_args);
            if (!$this->table_exists) return null;
            foreach ($this->columns() as $column) if ($column['Field'] === $name) return $name;
            return null;
        }
        if (str_contains($sql, 'SHOW TABLES LIKE')) return $this->table_exists ? (string) end($this->last_args) : null;
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return '1';
        return null;
    }
    public function get_results(string $sql, $output = null): array|false {
        $this->last_error = '';
        if (str_contains($sql, 'SHOW COLUMNS')) return $this->table_exists ? $this->columns() : [];
        if (str_contains($sql, 'SHOW INDEX')) {
            if (!$this->table_exists) return [];
            $rows = [];
            foreach (['source_kind', 'source_key', 'target_language'] as $index => $column) $rows[] = ['Key_name' => 'PRIMARY', 'Non_unique' => 0, 'Sub_part' => null, 'Seq_in_index' => (string) ($index + 1), 'Column_name' => $column];
            foreach (['target_language', 'live_mode', 'has_draft'] as $index => $column) $rows[] = ['Key_name' => 'queue', 'Non_unique' => 1, 'Sub_part' => null, 'Seq_in_index' => (string) ($index + 1), 'Column_name' => $column];
            return $rows;
        }
        return [];
    }
    public function get_row(string $sql, $output = null) { $this->last_error = ''; if (str_contains($sql, 'SHOW ERRORS')) return ['Code' => 1305]; return null; }
    public function columns(): array {
        return [
            ['Field' => 'source_kind', 'Type' => 'varchar(32)', 'Null' => 'NO'], ['Field' => 'source_key', 'Type' => 'varchar(64)', 'Null' => 'NO'], ['Field' => 'target_language', 'Type' => 'varchar(35)', 'Null' => 'NO'],
            ['Field' => 'working_revision', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO'], ['Field' => 'published_revision', 'Type' => 'bigint(20) unsigned', 'Null' => 'NO'], ['Field' => 'state_json', 'Type' => 'longtext', 'Null' => 'NO'], ['Field' => 'updated_at', 'Type' => 'datetime', 'Null' => 'NO'],
            ['Field' => 'working_status', 'Type' => 'varchar(16)', 'Null' => 'YES'], ['Field' => 'working_written_as', 'Type' => 'varchar(6)', 'Null' => 'YES'], ['Field' => 'working_source_digest', 'Type' => 'char(64)', 'Null' => 'YES'], ['Field' => 'has_draft', 'Type' => 'tinyint(1)', 'Null' => 'NO'], ['Field' => 'live_mode', 'Type' => 'varchar(6)', 'Null' => 'YES'], ['Field' => 'live_source_digest', 'Type' => 'char(64)', 'Null' => 'YES'], ['Field' => 'live_version_id', 'Type' => 'bigint unsigned', 'Null' => 'YES'],
        ];
    }
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-event-translation-controller.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-event-translation-command.php';

function event_surface_assert($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['event_surface_assertions'] = ($GLOBALS['event_surface_assertions'] ?? 0) + 1;
}
function event_surface_reset(): Event_Surface_Service {
    $GLOBALS['event_surface_admin'] = true;
    $GLOBALS['event_surface_actor'] = 1;
    $GLOBALS['event_surface_options'] = ['iarf_content_translations_schema_version' => 2, 'iarf_activity_translations_schema_version' => 2, 'iarf_event_translations_enabled' => true];
    $GLOBALS['event_surface_routes'] = [];
    WP_CLI::$lines = [];
    WP_CLI::$errors = [];
    return new Event_Surface_Service();
}

/* Route registration */
event_surface_reset();
IARF_Event_Translation_Controller::register_routes();
$routes = $GLOBALS['event_surface_routes'];
event_surface_assert(5 === count($routes), 'five event translation route templates');
event_surface_assert(array_sum(array_map('count', $routes)) === 6, 'six exact method variants');
foreach ($routes as $path => $endpoints) {
    foreach ($endpoints as $endpoint) {
        event_surface_assert($endpoint['permission_callback'][0] instanceof IARF_Event_Translation_Controller && 'authorize_admin' === $endpoint['permission_callback'][1], 'every route is administrator-gated: ' . $path);
        if (str_contains($path, '/translations/settings') && 'GET' === $endpoint['methods']) {
            event_surface_assert([] === $endpoint['args'], 'the settings read has no arguments');
            continue;
        }
        event_surface_assert([] !== $endpoint['args'], 'every event route declares typed arguments: ' . $path);
        if (isset($endpoint['args']['id'])) event_surface_assert('integer' === $endpoint['args']['id']['type'], 'the event identity is an integer: ' . $path);
        foreach (['expected_working_revision', 'expected_published_revision'] as $revision) {
            if (isset($endpoint['args'][$revision])) event_surface_assert('integer' === $endpoint['args'][$revision]['type'] && 0 === $endpoint['args'][$revision]['minimum'], $revision . ' is a non-negative integer: ' . $path);
        }
        if (isset($endpoint['args']['status'])) event_surface_assert(['draft', 'in_review', 'publish', 'unpublish'] === $endpoint['args']['status']['enum'], 'the transition status is its enum');
        foreach (['install', 'enabled', 'lms_event_equivalents_enabled', 'replace_person_version'] as $flag) {
            if (isset($endpoint['args'][$flag])) event_surface_assert('boolean' === $endpoint['args'][$flag]['type'], $flag . ' is a boolean: ' . $path);
        }
    }
}

/* Permissions */
$service = event_surface_reset();
$controller = new IARF_Event_Translation_Controller($service);
$GLOBALS['event_surface_admin'] = false;
event_surface_assert(403 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations'))->get_status(), 'non-administrators are refused');
$GLOBALS['event_surface_admin'] = true;

/* Enabled reads */
$response = $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations'));
event_surface_assert(200 === $response->get_status(), 'list reads return 200');
event_surface_assert(str_contains($response->get_headers()['Cache-Control'], 'no-store'), 'management reads are never cached');
event_surface_assert(!isset($response->get_data()['translations'][0]['working']['html']), 'list reads omit HTML by default');
$response = $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations', ['include' => 'html']));
event_surface_assert(isset($response->get_data()['translations'][0]['working']['html']), 'include=html returns the full working copy');
$response = $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations/pl'));
event_surface_assert(200 === $response->get_status() && 'pl' === $response->get_data()['target_language'], 'single-language reads are full');
$response = $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/7/translations/pl'));
event_surface_assert(200 === $response->get_status(), 'series events resolve through their row');

/* Unknown parameters and routes */
event_surface_assert(400 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations', ['include' => 'html', 'lang' => 'pl']))->get_status(), 'unknown read parameters are refused');
event_surface_assert(400 === $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/transition', ['status' => 'publish', 'expected_working_revision' => 1, 'expected_published_revision' => 1, 'force' => true]))->get_status(), 'unknown write parameters are refused');
event_surface_assert(404 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/abc/translations'))->get_status(), 'non-numeric identities are unknown routes');
event_surface_assert(404 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translation'))->get_status(), 'unknown paths are 404');

/* Transition */
$service->calls = [];
$response = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/transition', ['status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 1]));
event_surface_assert(200 === $response->get_status(), 'a transition is accepted');
event_surface_assert('transition' === $service->calls[0][0] && 'event:12' === $service->calls[0][1]['key'] && 'pl' === $service->calls[0][1]['target_language'], 'the transition targets the derived key and route language');
event_surface_assert(2 === $service->calls[0][1]['expected_working_revision'] && 1 === $service->calls[0][1]['expected_published_revision'], 'expected revisions reach the service');
event_surface_assert(1 === $service->calls[0][2], 'the current principal is the actor');

/* Off means 503 for every read and write, settings excepted */
$service = event_surface_reset();
$service->enabled = false;
$GLOBALS['event_surface_options']['iarf_event_translations_enabled'] = false;
$controller = new IARF_Event_Translation_Controller($service);
event_surface_assert(503 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations'))->get_status(), 'list is 503 when off');
event_surface_assert(503 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations/pl'))->get_status(), 'show is 503 when off');
event_surface_assert(503 === $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/transition', ['status' => 'unpublish', 'expected_working_revision' => 0, 'expected_published_revision' => 0]))->get_status(), 'transition is 503 when off');
event_surface_assert(503 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translations', ['include' => 'html', 'lang' => 'pl']))->get_status(), 'the gate precedes unknown parameters');
event_surface_assert(503 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/12/translation'))->get_status(), 'the gate precedes unknown routes');
event_surface_assert(200 === $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/translations/settings'))->get_status(), 'status stays available when off');

/* Settings writes are POST-only and sanitize their booleans */
$read_only = $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/translations/settings', ['enabled' => true]));
event_surface_assert(400 === $read_only->get_status(), 'settings reads accept no parameters');
event_surface_assert(false === $GLOBALS['event_surface_options']['iarf_event_translations_enabled'], 'a settings read never enables translations');
$enabled = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['enabled' => 'false']));
event_surface_assert(200 === $enabled->get_status() && false === $GLOBALS['event_surface_options']['iarf_event_translations_enabled'], 'the string "false" must not enable translations');
$enabled = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['enabled' => true]));
event_surface_assert(200 === $enabled->get_status() && true === $GLOBALS['event_surface_options']['iarf_event_translations_enabled'], 'the enable flag is written');
$GLOBALS['event_surface_options']['iarf_content_translations_schema_version'] = 0;
event_surface_assert(409 === $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['enabled' => true]))->get_status(), 'enable cannot precede installation');
$unknown = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['enabled' => true, 'force' => true]));
event_surface_assert(400 === $unknown->get_status(), 'unknown settings parameters are refused');

/* The switch for equivalents of LMS-published events: off by default, no store needed */
$GLOBALS['event_surface_options']['iarf_content_translations_schema_version'] = 0;
unset($GLOBALS['event_surface_options']['iarf_cal_lms_event_equivalents_enabled']);
$status = $controller->handle(new WP_REST_Request('GET', '/iarf-cal/v1/events/translations/settings'));
event_surface_assert(200 === $status->get_status() && false === ($status->get_data()['lms_event_equivalents_enabled'] ?? null), 'the LMS switch reads false by default');
$lms = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['lms_event_equivalents_enabled' => 'true']));
event_surface_assert(200 === $lms->get_status() && true === $GLOBALS['event_surface_options']['iarf_cal_lms_event_equivalents_enabled'] && true === $lms->get_data()['lms_event_equivalents_enabled'], 'the LMS switch is written without the store installed');
event_surface_assert(false === $lms->get_data()['ready'], 'switching LMS equivalents on installs nothing');
$lms = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['lms_event_equivalents_enabled' => 'false']));
event_surface_assert(200 === $lms->get_status() && false === $GLOBALS['event_surface_options']['iarf_cal_lms_event_equivalents_enabled'], 'the string "false" switches LMS equivalents off');

/* The event draft route saves corrected text by hand ----------------------- */
$service = event_surface_reset();
$controller = new IARF_Event_Translation_Controller($service);
$draft = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/draft', ['title' => 'Tytuł', 'html' => '<p>Treść</p>', 'source_hash' => str_repeat('a', 64), 'expected_working_revision' => 0, 'idempotency_key' => 'event-draft-key']));
event_surface_assert(200 === $draft->get_status(), 'the event draft route saves text');
event_surface_assert('save_draft' === $service->calls[0][0] && 'event:12' === $service->calls[0][1]['key'] && 'pl' === $service->calls[0][1]['target_language'], 'the draft targets the derived key and route language');
event_surface_assert(0 === $service->calls[0][1]['expected_working_revision'] && 'event-draft-key' === $service->calls[0][1]['idempotency_key'], 'the draft passes its revision and key');
$unknown_draft = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/draft', ['title' => 'Tytuł', 'html' => '<p>Treść</p>', 'source_hash' => str_repeat('a', 64), 'expected_working_revision' => 0, 'idempotency_key' => 'event-draft-key', 'force' => true]));
event_surface_assert(400 === $unknown_draft->get_status(), 'the draft route refuses unknown keys');
$GLOBALS['event_surface_admin'] = false;
event_surface_assert(403 === $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/draft', ['title' => 'Tytuł', 'html' => '<p>Treść</p>', 'source_hash' => str_repeat('a', 64), 'expected_working_revision' => 0, 'idempotency_key' => 'event-draft-key']))->get_status(), 'a non-administrator cannot use the draft route');
$GLOBALS['event_surface_admin'] = true;

/* Revisions sent as digit strings are revisions, not conflicts ------------- */
$service = event_surface_reset();
$controller = new IARF_Event_Translation_Controller($service);
$string_revision = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/transition', ['status' => 'publish', 'expected_working_revision' => '2', 'expected_published_revision' => '1']));
event_surface_assert(200 === $string_revision->get_status(), 'string revisions are accepted');
event_surface_assert(2 === $service->calls[0][1]['expected_working_revision'] && 1 === $service->calls[0][1]['expected_published_revision'], 'string revisions reach the service as integers');
$bad_revision = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/transition', ['status' => 'publish', 'expected_working_revision' => 'two', 'expected_published_revision' => 1]));
event_surface_assert(400 === $bad_revision->get_status() && 'translation_invalid_parameter' === ($bad_revision->get_data()['code'] ?? ''), 'a non-numeric revision is an input error, not a conflict');
$bad_draft_revision = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/12/translations/pl/draft', ['title' => 'Tytuł', 'html' => '<p>Treść</p>', 'source_hash' => str_repeat('a', 64), 'expected_working_revision' => 'x', 'idempotency_key' => 'event-draft-bad']));
event_surface_assert(400 === $bad_draft_revision->get_status(), 'a non-numeric draft revision is an input error');

/* Event settings install both stores --------------------------------------- */
$service = event_surface_reset();
$GLOBALS['event_surface_options'] = ['iarf_activity_translations_schema_version' => 0, 'iarf_content_translations_schema_version' => 0];
$GLOBALS['wpdb'] = new Event_Surface_Schema_DB();
IARF_Activity_Translation_Schema::$installs = 0;
$controller = new IARF_Event_Translation_Controller($service);
$installed = $controller->handle(new WP_REST_Request('POST', '/iarf-cal/v1/events/translations/settings', ['install' => true, 'enabled' => true]));
event_surface_assert(200 === $installed->get_status(), 'the event settings install both stores: ' . json_encode($installed->get_data()));
event_surface_assert(1 === IARF_Activity_Translation_Schema::$installs, 'the event install installs the activity store too');
event_surface_assert(2 === $GLOBALS['event_surface_options']['iarf_content_translations_schema_version'], 'the event install records version 2');
event_surface_assert(true === $GLOBALS['event_surface_options']['iarf_event_translations_enabled'], 'the event install enables the store');

/* CLI happy paths */
$service = event_surface_reset();
$command = new IARF_Event_Translation_Command($service);
$command(['publish', '12', 'pl'], ['expected-working-revision' => 2, 'expected-published-revision' => 1]);
event_surface_assert([] === WP_CLI::$errors, 'publish must not fail');
event_surface_assert('transition' === $service->calls[0][0] && 'publish' === $service->calls[0][1]['status'], 'publish maps to the publish transition');
event_surface_assert(2 === $service->calls[0][1]['expected_working_revision'] && 1 === $service->calls[0][1]['expected_published_revision'], 'CLI passes expected revisions');
$decoded = json_decode(WP_CLI::$lines[0], true, 64, JSON_THROW_ON_ERROR);
event_surface_assert('event:12' === $decoded['key'], 'CLI prints the service reply');
$command(['review', '12', 'pl'], ['expected-working-revision' => 1, 'expected-published-revision' => 0]);
event_surface_assert('in_review' === $service->calls[1][1]['status'], 'review maps to in_review');
$command(['unpublish', '7', 'pl'], ['expected-working-revision' => 0, 'expected-published-revision' => 1]);
event_surface_assert('event:7' === $service->calls[2][1]['key'], 'series identities resolve through the row');
$command(['list', '12'], []);
$listed = json_decode(end(WP_CLI::$lines), true, 64, JSON_THROW_ON_ERROR);
event_surface_assert(!isset($listed['translations'][0]['working']['html']), 'CLI list omits HTML by default');
$command(['list', '12'], ['include' => 'html']);
$listed = json_decode(end(WP_CLI::$lines), true, 64, JSON_THROW_ON_ERROR);
event_surface_assert(isset($listed['translations'][0]['working']['html']), 'CLI list can include HTML');
$command(['show', '12', 'pl'], []);
event_surface_assert('pl' === json_decode(end(WP_CLI::$lines), true, 64, JSON_THROW_ON_ERROR)['target_language'], 'CLI show is full');
$service->enabled = false;
WP_CLI::$errors = [];
try { $command(['show', '12', 'pl'], []); } catch (RuntimeException $error) {}
event_surface_assert([] !== array_filter(WP_CLI::$errors, static fn($line) => str_contains($line, '(event_translations_unavailable)')), 'CLI failures name the error code');
$service->enabled = true;
try { $command(['arbitrary', '12'], []); event_surface_assert(false, 'unknown CLI actions must fail'); } catch (RuntimeException $error) { event_surface_assert(true, 'unknown CLI actions must fail'); }
try { $command(['show'], []); event_surface_assert(false, 'missing arguments must fail'); } catch (RuntimeException $error) { event_surface_assert(true, 'missing arguments must fail'); }

echo 'Event translation surface test passed (', $GLOBALS['event_surface_assertions'] ?? 0, " assertions).\n";
