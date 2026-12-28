<?php
/** Event runs: start, claim, submit, language gates, endings and the person rule. */
declare(strict_types=1);
define('ABSPATH', dirname(__DIR__) . '/');
define('ARRAY_A', 'ARRAY_A');

final class WP_Error {
    public function __construct(private string $code, private string $message = '', private $data = null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function user_can(int $actor, string $capability): bool { return 'manage_options' === $capability && !empty($GLOBALS['event_run_admins'][$actor]); }
function wp_salt(string $scheme): string { return str_repeat('salt', 16); }
/** The site names Polish as the target of a request that names none. */
function apply_filters($hook, $value, ...$args) { return 'iarf_network_default_target_language' === $hook ? 'pl' : $value; }
function iarf_network_enabled_registry_languages(): array { return ['en', 'pl', 'de']; }

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';

final class IARF_Activity_Translation_Schema {
    public static function tables($database = null): array { return ['runs' => 'test_runs', 'batches' => 'test_batches', 'translations' => 'test_translations']; }
    public static function status($database = null): array { return ['ready' => $GLOBALS['event_run_activity_ready'], 'enabled' => $GLOBALS['event_run_activity_enabled']]; }
}
final class IARF_Content_Translation_Schema {
    public static function status($database = null): array { return ['ready' => $GLOBALS['event_run_schema_ready'], 'enabled' => $GLOBALS['event_run_schema_enabled']]; }
}
/** The adapter validates saved HTML through this service; structure is covered elsewhere. */
final class IARF_Activity_Translation_Content {
    public static function validate(string $source, string $target, string $profile = 'activity'): string { return $target; }
}

final class Event_Run_Test_DB {
    public string $last_error = '';
    public array $rows = ['test_runs' => [], 'test_batches' => []];
    public array $locks = [];
    public function get_var(string $sql) {
        [$query, $args] = json_decode($sql, true, 64, JSON_THROW_ON_ERROR);
        if (str_contains($query, 'GET_LOCK') || str_contains($query, 'RELEASE_LOCK')) {
            $name = (string) ($args[0] ?? '');
            if (str_contains($query, 'RELEASE_LOCK')) { unset($this->locks[$name]); return '1'; }
            if (isset($this->locks[$name])) return '0';
            $this->locks[$name] = true;
            return '1';
        }
        return '0';
    }
    public function prepare(string $query, ...$args): string { return json_encode([$query, $args], JSON_THROW_ON_ERROR); }
    public function get_row(string $sql, $mode = null): ?array {
        [$query, $args] = json_decode($sql, true, 64, JSON_THROW_ON_ERROR);
        $table = array_shift($args);
        foreach ($this->rows[$table] as $row) {
            if (str_contains($query, 'start_key = ')) $match = $row['actor_id'] === $args[0] && $row['resource_key'] === $args[1] && $row['start_key'] === $args[2];
            elseif (str_contains($query, 'actor_id = ')) $match = $row['id'] === $args[0] && $row['actor_id'] === $args[1] && $row['resource_key'] === $args[2];
            else $match = $row['id'] === $args[0] && $row['run_id'] === $args[1];
            if ($match) return $row;
        }
        return null;
    }
    public function insert(string $table, array $data): int|false { if (isset($this->rows[$table][$data['id']])) return false; $this->rows[$table][$data['id']] = $data; return 1; }
    public function update(string $table, array $data, array $where): int|false {
        foreach ($this->rows[$table] as &$row) { foreach ($where as $key => $value) if ($row[$key] !== $value) continue 2; $row = array_replace($row, $data); return 1; }
        return 0;
    }
    public function state(string $table, string $id): array { return json_decode($this->rows[$table][$id]['state_json'], true, 64, JSON_THROW_ON_ERROR); }
    public function mutate(string $table, string $id, callable $callback): void { $row = $this->state($table, $id); $this->rows[$table][$id]['state_json'] = json_encode($callback($row), JSON_THROW_ON_ERROR); }
}

final class Event_Run_Test_Domain {
    public array $events = [];
    public array $heads = [];
    public array $saves = [];
    public array $transitions = [];
    public array $overviews = [];
    public int $depth = 0;
    public bool $refuse_person = false;
    public array $person_passages_map = [];
    public array $person_versions_map = [];
    public function __construct() {
        $this->events = [
            10 => ['key' => 'event:10', 'event_id' => 10, 'title' => 'Event ten', 'html' => '<h2>Ten</h2><p>Body</p>', 'language' => 'en'],
            11 => ['key' => 'event:11', 'event_id' => 11, 'title' => 'Pending', 'html' => '<p>Waiting</p>', 'language' => 'en', 'error' => ['code' => 'event_source_not_approved', 'status' => 409]],
            15 => ['key' => 'event:15', 'event_id' => 15, 'title' => 'Deutsch', 'html' => '<p>Text</p>', 'language' => 'de'],
        ];
    }
    public function key_map(array $ids): array {
        $map = [];
        foreach ($ids as $id) if (isset($this->events[$id])) $map[$id] = $this->events[$id]['key'];
        return $map;
    }
    public function guard(array $keys, callable $callback) {
        $rows = $this->heads; $this->depth++;
        try { $result = $callback(); } catch (Throwable $error) { $this->heads = $rows; throw $error; } finally { $this->depth--; }
        if (is_wp_error($result)) $this->heads = $rows;
        return $result;
    }
    public function overview(string $target_language): array {
        $this->overviews[] = $target_language;
        return ['target_language' => $target_language, 'eligible' => 3, 'missing' => 1, 'draft' => 1, 'published' => 1, 'stale' => 1];
    }
    public function execute(string $action, array $args, int $actor) {
        if ('sources' === $action && isset($args['event_ids'])) {
            $units = []; $errors = []; $keys = [];
            foreach ($args['event_ids'] as $id) {
                $event = $this->events[$id] ?? null;
                if (null === $event) { $errors[(string) $id] = ['code' => 'event_source_not_found', 'status' => 404]; continue; }
                $keys[(string) $id] = $event['key'];
                if (isset($event['error'])) { $errors[$event['key']] = $event['error']; continue; }
                $head = $this->heads[$event['key']][$args['target_language']] ?? ['working_revision' => 0, 'published_revision' => 0];
                $units[$event['key']] = [
                    'key' => $event['key'], 'event_id' => $event['event_id'], 'source_title' => $event['title'], 'source_html' => $event['html'],
                    'source_language' => $event['language'], 'source_hash' => hash('sha256', $event['key'] . '|' . $event['title'] . '|' . $event['html']),
                    'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision'],
                ];
            }
            return ['units' => $units, 'errors' => $errors, 'keys' => $keys];
        }
        if ('sources' === $action && isset($args['keys'])) {
            $units = []; $errors = [];
            foreach ($args['keys'] as $key) {
                $event = null;
                foreach ($this->events as $candidate) if ($candidate['key'] === $key) { $event = $candidate; break; }
                if (null === $event) { $errors[$key] = ['code' => 'event_source_not_found', 'status' => 404]; continue; }
                if (isset($event['error'])) { $errors[$key] = $event['error']; continue; }
                $head = $this->heads[$key][$args['target_language']] ?? ['working_revision' => 0, 'published_revision' => 0];
                $units[$key] = [
                    'key' => $key, 'event_id' => $event['event_id'], 'source_title' => $event['title'], 'source_html' => $event['html'],
                    'source_language' => $event['language'], 'source_hash' => hash('sha256', $key . '|' . $event['title'] . '|' . $event['html']),
                    'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision'],
                ];
            }
            return ['units' => $units, 'errors' => $errors, 'keys' => []];
        }
        if ('save_draft' === $action) {
            if ($this->refuse_person) return new WP_Error('translation_person_version_present', '', ['status' => 409, 'passages' => ['title', 'description']]);
            $this->saves[] = $args;
            $head = $this->heads[$args['key']][$args['target_language']] ?? ['working_revision' => 0, 'published_revision' => 0];
            $head['working_revision']++;
            $head['title'] = $args['title'];
            $this->heads[$args['key']][$args['target_language']] = $head;
            return ['key' => $args['key'], 'target_language' => $args['target_language'], 'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision'], 'working' => ['title' => $args['title'], 'status' => 'draft'], 'published' => null];
        }
        if ('transition' === $action) { $this->transitions[] = $args; return ['status' => 'published']; }
        return new WP_Error('unexpected', '', ['status' => 400]);
    }
    public function status(string $key, string $target) {
        $head = $this->heads[$key][$target] ?? ['working_revision' => 0, 'published_revision' => 0, 'working' => null, 'published' => null];
        return ['key' => $key, 'target_language' => $target, 'working' => $head['working'] ?? null, 'published' => $head['published'] ?? null, 'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision']];
    }
    public function run_heads(array $keys, string $target): array {
        $out = [];
        foreach ($keys as $key) {
            $head = $this->heads[$key][$target] ?? null;
            if (is_array($head)) $out[$key] = ['working' => $head['working'] ?? null, 'published' => $head['published'] ?? null, 'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision']];
        }
        return $out;
    }
    public function run_live_versions(array $keys, string $target): array {
        $out = [];
        foreach ($keys as $key) {
            $live = $this->heads[$key][$target]['published'] ?? null;
            if (is_array($live) && isset($live['version_id'])) $out[$key] = ['id' => $live['version_id'], 'machine_check' => $live['machine_check'] ?? null];
        }
        return $out;
    }
    public function run_person_versions(array $keys, string $target): array {
        $out = [];
        foreach ($keys as $key) if (isset($this->person_versions_map[$key])) $out[$key] = $this->person_versions_map[$key];
        return $out;
    }
    public function run_review_validate(array $texts, array $source) {
        $refused = [];
        $title = trim((string) ($texts['title'] ?? ''));
        if ('' === $title) $refused[] = ['key' => 'title', 'reason' => 'empty', 'text' => $title, 'placed' => 'title'];
        elseif (mb_strlen($title) > 255) $refused[] = ['key' => 'title', 'reason' => 'too_long', 'text' => $title, 'placed' => 'title'];
        $html = (string) ($texts['description'] ?? '');
        if (str_contains($html, '<script')) $refused[] = ['key' => 'description', 'reason' => 'markup_changed', 'text' => $html, 'placed' => 'description'];
        if ([] !== $refused) return new WP_Error('review_passages_invalid', '', ['status' => 422, 'passages' => $refused]);
        return ['title' => $title, 'description' => $html];
    }
    public function review_write(string $intent, string $key, string $target, array $args, int $actor) {
        $this->writes[] = [$intent, $args];
        $head = $this->heads[$key][$target] ?? ['working_revision' => 0, 'published_revision' => 0, 'working' => null, 'published' => null];
        $event = null;
        foreach ($this->events as $candidate) if ($candidate['key'] === $key) { $event = $candidate; break; }
        $hash = null !== $event ? hash('sha256', $key . '|' . $event['title'] . '|' . $event['html']) : '';
        if (!hash_equals($hash, (string) ($args['source_hash'] ?? ''))) return new WP_Error('review_source_changed', '', ['status' => 409]);
        if ('check' !== $intent && (int) ($args['revision'] ?? -1) !== (int) $head['working_revision'] + (int) $head['published_revision']) return new WP_Error('review_conflict', '', ['status' => 409]);
        $submitted = 'in_review' === (string) ($head['working']['status'] ?? '');
        if ($submitted && 'save' === $intent && empty($args['may_accept'])) return new WP_Error('review_state_invalid', '', ['status' => 409]);
        if ($submitted && 'submit' === $intent) return new WP_Error('review_state_invalid', '', ['status' => 409]);
        $texts = ['title' => $head['working']['title'] ?? $head['published']['title'] ?? '', 'html' => $head['working']['html'] ?? $head['published']['html'] ?? ''];
        foreach ((array) ($args['passages'] ?? []) as $passage) {
            $field = 'title' === $passage['key'] ? 'title' : 'html';
            $texts[$field] = $passage['text'];
        }
        $unit_hashes = [];
        if (null !== $event) {
            $unit_hashes = ['title' => hash('sha256', 'plain|' . $event['title']), 'description' => hash('sha256', 'html|' . $event['html'])];
        }
        if ('save' === $intent || 'submit' === $intent) {
            if ($this->refuse_person && 'save' === $intent) return new WP_Error('review_person_version_present', '', ['status' => 409, 'passages' => [['key' => 'title', 'reason' => 'person_passage']]]);
            $head['working'] = ['title' => $texts['title'], 'html' => $texts['html'], 'status' => 'submit' === $intent ? 'in_review' : 'draft', 'written_as' => 'model', 'unit_hashes' => $unit_hashes, 'source_digest' => $hash, 'handed_in' => 'submit' === $intent ? ['by' => $actor, 'worker' => $args['worker'] ?? null] : null];
            $head['working_revision']++;
        } elseif ('publish' === $intent) {
            if (null !== $head['published']) {
                $live_texts = ['title' => (string) ($head['published']['title'] ?? ''), 'description' => (string) ($head['published']['html'] ?? '')];
                $candidate_texts = ['title' => $texts['title'], 'description' => $texts['html']];
                foreach (($this->person_passages_map[$key] ?? []) as $passage) {
                    if (($candidate_texts[$passage] ?? '') !== ($live_texts[$passage] ?? '')) return new WP_Error('review_person_version_present', '', ['status' => 409, 'passages' => [['key' => $passage, 'reason' => 'person_passage']]]);
                }
            }
            if (null !== $head['published'] && ($head['published']['title'] ?? '') === $texts['title'] && ($head['published']['html'] ?? '') === $texts['html']) return new WP_Error('review_invalid_request', '', ['status' => 400, 'fields' => ['passages']]);
            $head['published'] = ['title' => $texts['title'], 'html' => $texts['html'], 'mode' => 'model', 'version_id' => ++$this->version_seq, 'worker' => $args['worker'] ?? null, 'unit_hashes' => $unit_hashes, 'source_digest' => $hash, 'machine_check' => null];
            $head['published_revision']++;
        } elseif ('check' === $intent) {
            if (null === $head['published'] || (int) ($head['published']['version_id'] ?? 0) !== (int) ($args['version'] ?? 0)) return new WP_Error('review_conflict', '', ['status' => 409]);
            if (!empty($head['published']['machine_check'] ?? null) || 'model' !== (string) ($head['published']['mode'] ?? '')) return new WP_Error('review_conflict', '', ['status' => 409]);
            $head['published']['machine_check'] = ['note' => $args['note'] ?? '', 'doubts' => $args['doubts'] ?? [], 'worker' => $args['worker'] ?? null];
        }
        $this->heads[$key][$target] = $head;
        return ['result' => 'saved', 'working_revision' => $head['working_revision'], 'published_revision' => $head['published_revision'], 'state' => ['working' => $head['working'], 'published' => $head['published']]];
    }
    public int $version_seq = 0;
    public array $writes = [];
}

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-run-service.php';

function event_run_assert($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['event_run_assertions'] = ($GLOBALS['event_run_assertions'] ?? 0) + 1;
}
function event_run_error($value, string $reason): void {
    event_run_assert(is_wp_error($value) && $value->get_error_code() === 'translation_run_' . $reason, 'expected ' . $reason . ', got ' . (is_wp_error($value) ? $value->get_error_code() : json_encode($value)));
}
function event_run_setup(): array {
    $GLOBALS['event_run_admins'] = [1 => true];
    $GLOBALS['event_run_schema_ready'] = true;
    $GLOBALS['event_run_schema_enabled'] = true;
    $GLOBALS['event_run_activity_ready'] = true;
    $GLOBALS['event_run_activity_enabled'] = true;
    $db = new Event_Run_Test_DB();
    $domain = new Event_Run_Test_Domain();
    return [$db, $domain, new IARF_Translation_Run_Service($db, new stdClass(), $domain)];
}
function event_run_args(array $packet, string $key): array { return ['run_id' => $packet['run_id'], 'batch_id' => $packet['batch_id'], 'lease_token' => $packet['lease_token'], 'idempotency_key' => $key]; }
function event_run_next(array $reply): array { return ['run_id' => (string) $reply['run_id']] + (array) $reply['next']; }

[$db, $domain, $service] = event_run_setup();
$start = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10, 11], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-start'], 1, 'resource-e');
event_run_assert(!is_wp_error($start), 'an event run starts: ' . (is_wp_error($start) ? $start->get_error_code() : ''));
event_run_assert(1 === $start['selected'] && 1 === $start['skipped_count'] && 'unsupported' === $start['skipped'][0]['reason'], 'refused events are skipped by name, not hidden');
event_run_assert('cal_event' === $db->state('test_runs', $start['run_id'])['source_kind'], 'the run state records its source kind');
event_run_assert([10, 11] === $db->state('test_runs', $start['run_id'])['ids'], 'the run keeps the requested identities');
$packet = $start['next'];
event_run_assert(isset($packet['manifest']), 'the first event packet carries its manifest');
event_run_assert(!isset($packet['run_id']), 'the handed-out event packet takes run_id from its parent reply');
event_run_assert(2 === count($packet['units']), 'only the admitted event is in the batch, one unit per passage');
$unit = $packet['units'][0];
event_run_assert('event:10:title' === $unit['unit_id'], 'the event unit id is its store key and passage');
event_run_assert(['unit_id', 'text', 'format', 'about'] === array_keys($unit), 'a title unit carries text and format plain');
event_run_assert('plain' === $unit['format'] && 'Event ten' === $unit['text'], 'the title unit carries the plain title');
event_run_assert('<h2>Ten</h2><p>Body</p>' === $packet['units'][1]['text'], 'the description unit carries the HTML');
event_run_assert(['text' => 'html'] === $packet['manifest']['fields'], 'the event manifest declares one text field');
event_run_assert('cal_event_translation' === $packet['manifest']['response_schema']['properties']['result']['properties']['kind']['const'], 'the event manifest declares its result kind');
event_run_assert(!isset($packet['source_kind']) && !isset($packet['source_language']) && !isset($packet['intent']), 'the packet names no legacy source fields');
event_run_assert(!str_contains(json_encode($db->rows), 'Body</p>') && !str_contains(json_encode($db->rows), 'Event ten'), 'the journal retains no event text');
$result = ['kind' => 'cal_event_translation', 'items' => [['unit_id' => 'event:10:title', 'text' => 'Wydarzenie dziesięć'], ['unit_id' => 'event:10:description', 'text' => '<h2>Dziesięć</h2><p>Treść</p>']]];
$receipt = $service->execute('submit', event_run_args(event_run_next($start), 'event-submit') + ['result' => $result], 1, 'resource-e');
event_run_assert(!is_wp_error($receipt), 'an event batch submits: ' . (is_wp_error($receipt) ? $receipt->get_error_code() : ''));
event_run_assert('accepted' === $receipt['status'] && 2 === $receipt['counts']['saved'], 'event runs save drafts under the draft ending');
event_run_assert('completed' === $receipt['run_status'] && 'none' === $receipt['next_action'], 'a skipped item does not make the run partial');
event_run_assert('save' === $domain->writes[0][0] && 'Wydarzenie dziesięć' === $domain->writes[0][1]['passages'][0]['text'], 'the saved draft carries the title through review_write');
event_run_assert([] === $domain->transitions, 'a draft event run never calls a transition');

/* Draft-only intent and registry languages */
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'intent' => 'activate_private', 'idempotency_key' => 'event-activate'], 1, 'resource-e'), 'invalid_intent');
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'ja', 'idempotency_key' => 'event-language'], 1, 'resource-e'), 'invalid_request');
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'fr', 'target_language' => 'pl', 'idempotency_key' => 'event-source-language'], 1, 'resource-e'), 'invalid_request');
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'activity_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-wrong-ids'], 1, 'resource-e'), 'invalid_ids');
event_run_error($service->execute('start', ['event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-no-kind'], 1, 'resource-e'), 'invalid_ids');
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'en', 'idempotency_key' => 'event-same-language'], 1, 'resource-e'), 'invalid_request');

/* A source-language mismatch is unavailable, never translated */
$GLOBALS['event_run_schema_enabled'] = false;
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-disabled'], 1, 'resource-e'), 'unavailable');
$GLOBALS['event_run_schema_enabled'] = true;

/* A missing event is explicit */
[$db, $domain, $service] = event_run_setup();
$missing = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [999], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-missing'], 1, 'resource-e');
event_run_assert(!is_wp_error($missing) && 0 === $missing['selected'] && 1 === $missing['skipped_count'] && 'unsupported' === $missing['skipped'][0]['reason'], 'a missing event is skipped by name');
event_run_assert(!isset($missing['next']) && 'completed' === $missing['status'], 'a wholly skipped start answers a completed empty run');

/* Activity runs keep their own kind and protocol */
[$db, $domain, $service] = event_run_setup();
$activity_domain = new class {
    public function guard(array $ids, callable $callback) { return $callback(); }
    public function execute(string $action, array $args, int $actor) {
        if ('sources' === $action) return ['units' => [7 => ['activity_id' => 7, 'source_language' => 'en', 'source_hash' => hash('sha256', 's'), 'source_html' => '<p>Body</p>', 'binding' => [], 'binding_hash' => hash('sha256', 'b'), 'context' => [], 'context_hash' => hash('sha256', 'c'), 'working_revision' => 0, 'active_revision' => 0]], 'errors' => []];
        if ('save_draft' === $action) return ['working_revision' => 1];
        return ['active_revision' => 1];
    }
    public function review_write(string $intent, int $id, string $target, array $args, int $actor) {
        $this->review_writes[] = [$intent, $args];
        return ['result' => 'saved', 'working_revision' => 1, 'active_revision' => 1, 'state' => ['working' => ['html' => $args['passages'][0]['text'] ?? '', 'written_as' => 'model', 'unit_hashes' => ['body' => $args['passages'][0]['fingerprint'] ?? ''], 'source_digest' => hash('sha256', 'x')], 'active' => ['html' => $args['passages'][0]['text'] ?? '', 'mode' => 'model', 'version_id' => 1, 'unit_hashes' => ['body' => $args['passages'][0]['fingerprint'] ?? ''], 'source_digest' => hash('sha256', 'x')]]];
    }
    public function run_person_passages(int $id, string $target, array $snapshot): array { return []; }
    public function run_live_versions(array $ids, string $target): array { return []; }
    public function run_person_versions(array $ids, string $target): array { return []; }
    public function run_live_version(int $id, string $target): ?array { return null; }
    public array $review_writes = [];
};
$activity_service = new IARF_Translation_Run_Service($db, $activity_domain);
$activity_start = $activity_service->execute('start', ['activity_ids' => [7], 'idempotency_key' => 'activity-start'], 1, 'resource-a');
event_run_assert(!is_wp_error($activity_start), 'activity runs still start');
$activity_packet = $activity_start['next'];
event_run_assert('activity:7:body' === $activity_packet['units'][0]['unit_id'], 'activity unit ids are unchanged');
event_run_assert(['unit_id', 'text', 'about'] === array_keys($activity_packet['units'][0]), 'activity units keep one text field');
event_run_assert('activity' === $db->state('test_runs', $activity_start['run_id'])['source_kind'], 'activity runs default to the activity kind');
$activity_manifest = $activity_packet['manifest'];
event_run_assert('activity_body_translation' === $activity_manifest['response_schema']['properties']['result']['properties']['kind']['const'], 'the activity manifest keeps its kind');
event_run_assert(in_array('Context gives earlier posts of the same thread as read-only evidence for meaning; never translate or return it.', $activity_manifest['instructions'], true), 'the activity manifest explains read-only context');

/* Duplicate activity ids are refused and the kind stays out of the hash (F11) */
event_run_error($activity_service->execute('start', ['activity_ids' => [7, 7], 'idempotency_key' => 'activity-duplicate'], 1, 'resource-a'), 'invalid_ids');
[$db, $domain, $service] = event_run_setup();
$replay_service = new IARF_Translation_Run_Service($db, $activity_domain);
$replay_start = $replay_service->execute('start', ['activity_ids' => [7], 'idempotency_key' => 'activity-replay'], 1, 'resource-a');
event_run_assert(!is_wp_error($replay_start), 'the activity run is created for a replay');
$activity_hash = $db->rows['test_runs'][$replay_start['run_id']]['request_hash'];
$without_kind = IARF_Translation_Contract_V1::fingerprint(['ids' => [7], 'source_language' => 'en', 'target_language' => 'pl', 'intent' => 'draft', 'max_units' => 32, 'lease_seconds' => 900]);
$with_kind = IARF_Translation_Contract_V1::fingerprint(['source_kind' => 'activity', 'ids' => [7], 'source_language' => 'en', 'target_language' => 'pl', 'intent' => 'draft', 'max_units' => 32, 'lease_seconds' => 900]);
event_run_assert($activity_hash === $without_kind && $activity_hash !== $with_kind, 'an activity run keeps its kind out of the request identity');
$replayed = $replay_service->execute('start', ['activity_ids' => [7], 'idempotency_key' => 'activity-replay'], 1, 'resource-a');
event_run_assert(!is_wp_error($replayed), 'an activity start replays against that identity: ' . (is_wp_error($replayed) ? $replayed->get_error_code() : ''));

/* A run without frozen lean options answers status and cancel only (F1) --- */
[$db, $domain, $service] = event_run_setup();
$legacy_start = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'legacy-start'], 1, 'resource-legacy');
event_run_assert(!is_wp_error($legacy_start), 'the event run is created before the shape is rewritten');
$legacy_id = $legacy_start['run_id'];
$db->mutate('test_runs', $legacy_id, static function (array $state): array { unset($state['v2'], $state['lean'], $state['protocol_hash'], $state['limits']); return $state; });
$legacy_status = $service->execute('status', ['run_id' => $legacy_id], 1, 'resource-legacy');
event_run_assert(!is_wp_error($legacy_status) && null === $legacy_status['protocol_hash'] && 'none' === $legacy_status['next_action'], 'a pre-change run answers status without a protocol');
$legacy_cancel = $service->execute('cancel', ['run_id' => $legacy_id], 1, 'resource-legacy');
event_run_assert(!is_wp_error($legacy_cancel) && 'cancelled' === $legacy_cancel['status'], 'a pre-change run answers cancel');
$legacy_packet = $legacy_start['next'];
event_run_error($service->execute('claim', ['run_id' => $legacy_id, 'idempotency_key' => 'legacy-claim'], 1, 'resource-legacy'), 'protocol_changed');
event_run_error($service->execute('get_batch', event_run_args(event_run_next($legacy_start), 'legacy-get'), 1, 'resource-legacy'), 'protocol_changed');
event_run_error($service->execute('submit', event_run_args(event_run_next($legacy_start), 'legacy-submit') + ['result' => ['kind' => 'cal_event_translation', 'items' => []]], 1, 'resource-legacy'), 'protocol_changed');

/* Two occurrences of one series stay one unit (F5) ----------------------- */
[$db, $domain, $service] = event_run_setup();
$domain->events[20] = ['key' => 'series:rec-abc', 'event_id' => 20, 'title' => 'Weekly', 'html' => '<p>W</p>', 'language' => 'en'];
$domain->events[21] = ['key' => 'series:rec-abc', 'event_id' => 20, 'title' => 'Weekly', 'html' => '<p>W</p>', 'language' => 'en'];
$series_args = ['source_kind' => 'cal_event', 'event_ids' => [20, 21], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'series-start'];
$series_start = $service->execute('start', $series_args, 1, 'resource-series');
event_run_assert(!is_wp_error($series_start) && 1 === $series_start['selected'], 'two occurrences of one series start as one item');
event_run_assert('series:rec-abc:title' === $series_start['next']['units'][0]['unit_id'], 'the batch carries the shared series units once');
$series_status = $service->execute('status', ['run_id' => $series_start['run_id']], 1, 'resource-series');
event_run_assert(!is_wp_error($series_status), 'the duplicated series reports status: ' . (is_wp_error($series_status) ? $series_status->get_error_code() : ''));
$series_replay = $service->execute('start', $series_args, 1, 'resource-series');
event_run_assert(!is_wp_error($series_replay) && $series_replay === $series_start, 'the duplicated series start replays exactly');

/* A regional source language is the language it belongs to (F9) ---------- */
[$db, $domain, $service] = event_run_setup();
$domain->events[16] = ['key' => 'event:16', 'event_id' => 16, 'title' => 'Regional', 'html' => '<p>R</p>', 'language' => 'en-GB'];
$regional_start = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [16], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'regional-en'], 1, 'resource-r');
event_run_assert(!is_wp_error($regional_start), 'a regional event starts an en run: ' . (is_wp_error($regional_start) ? $regional_start->get_error_code() : ''));
$regional_exact = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [16], 'source_language' => 'en-GB', 'target_language' => 'pl', 'idempotency_key' => 'regional-exact'], 1, 'resource-r');
event_run_assert(!is_wp_error($regional_exact), 'an en-GB event starts an en-GB run: ' . (is_wp_error($regional_exact) ? $regional_exact->get_error_code() : ''));
event_run_assert('en-GB' === $regional_exact['next']['manifest']['source_language'], 'the manifest keeps the full source language');

/* Each kind carries its own feature gate (F8) ---------------------------- */
[$db, $domain, $service] = event_run_setup();
$GLOBALS['event_run_activity_enabled'] = false;
$event_only = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-only'], 1, 'resource-g');
event_run_assert(!is_wp_error($event_only), 'an event run works with only the event flag on: ' . (is_wp_error($event_only) ? $event_only->get_error_code() : ''));
$event_only_receipt = $service->execute('submit', event_run_args(event_run_next($event_only), 'event-only-submit') + ['result' => ['kind' => 'cal_event_translation', 'items' => [['unit_id' => 'event:10:title', 'text' => 'Wydarzenie'], ['unit_id' => 'event:10:description', 'text' => '<h2>Dziesięć</h2><p>Treść</p>']]]], 1, 'resource-g');
event_run_assert(!is_wp_error($event_only_receipt) && 2 === $event_only_receipt['counts']['saved'], 'the event run saves with the activity flag off');
$activity_only_service = new IARF_Translation_Run_Service($db, $activity_domain, null);
event_run_error($activity_only_service->execute('start', ['activity_ids' => [7], 'idempotency_key' => 'activity-off'], 1, 'resource-g'), 'unavailable');
$GLOBALS['event_run_activity_enabled'] = true;
$activity_live = $activity_only_service->execute('start', ['activity_ids' => [7], 'idempotency_key' => 'activity-live'], 1, 'resource-g');
event_run_assert(!is_wp_error($activity_live), 'the activity run starts while its flag is on');
$GLOBALS['event_run_activity_enabled'] = false;
event_run_error($activity_only_service->execute('claim', ['run_id' => $activity_live['run_id'], 'idempotency_key' => 'activity-off-claim'], 1, 'resource-g'), 'unavailable');
$GLOBALS['event_run_activity_enabled'] = true;
$GLOBALS['event_run_activity_ready'] = false;
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'journal-missing'], 1, 'resource-g'), 'unavailable');
$GLOBALS['event_run_activity_ready'] = true;

[$db, $domain, $service] = event_run_setup();
$GLOBALS['event_run_schema_enabled'] = false;
$activity_flag_only = new IARF_Translation_Run_Service($db, $activity_domain, null);
$only_activity = $activity_flag_only->execute('start', ['activity_ids' => [7], 'idempotency_key' => 'only-activity'], 1, 'resource-g');
event_run_assert(!is_wp_error($only_activity), 'an activity run works with only the activity flag on');
event_run_error($service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-off'], 1, 'resource-g'), 'unavailable');
$GLOBALS['event_run_schema_enabled'] = true;

/* Overview takes a selector and counts what a start would take ------------- */
[$db, $domain, $service] = event_run_setup();
event_run_assert(is_wp_error($service->execute('overview', ['target_language' => 'pl'], 1, 'resource-o')) && 'translation_kinds_required' === $service->execute('overview', ['target_language' => 'pl'], 1, 'resource-o')->get_error_code(), 'overview without kinds answers translation_kinds_required');
event_run_assert('translation_kinds_required' === $service->execute('overview', ['kinds' => ['activity', 'event'], 'states' => ['missing'], 'target_language' => 'pl'], 1, 'resource-o')->get_error_code(), 'overview with two kinds answers translation_kinds_required');
event_run_error($service->execute('overview', ['kinds' => ['activity'], 'target_language' => 'en'], 1, 'resource-o'), 'invalid_request');
$GLOBALS['event_run_schema_enabled'] = false;
event_run_error($service->execute('overview', ['kinds' => ['event'], 'states' => ['missing'], 'target_language' => 'pl'], 1, 'resource-o'), 'unavailable');
$GLOBALS['event_run_schema_enabled'] = true;

$person_db_check = true;
[$db, $domain, $service] = event_run_setup();
$start = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-person-start'], 1, 'resource-e');
event_run_assert(!is_wp_error($start), 'the person-version event run starts');
$domain->refuse_person = true;
$result = ['kind' => 'cal_event_translation', 'items' => [['unit_id' => 'event:10:title', 'text' => 'Wydarzenie'], ['unit_id' => 'event:10:description', 'text' => '<h2>Dziesięć</h2><p>Treść</p>']]];
$person_receipt = $service->execute('submit', event_run_args(event_run_next($start), 'event-person-submit') + ['result' => $result], 1, 'resource-e');
event_run_assert(!is_wp_error($person_receipt) && 2 === ($person_receipt['counts']['skipped'] ?? 0), 'an event run save over a person\'s text ends skipped person_version: ' . (is_wp_error($person_receipt) ? $person_receipt->get_error_code() : json_encode($person_receipt)));
$person_detail = $service->execute('status', ['run_id' => $start['run_id'], 'detail' => true], 1, 'resource-e');
event_run_assert('person_version' === ($person_detail['units'][0]['reason'] ?? null) && 'person_version' === ($person_detail['units'][1]['reason'] ?? null), 'the skipped event units name person_version');
$domain->refuse_person = false;
/* A person's live passage engages the person rule through the double too ----- */
[$db, $domain, $service] = event_run_setup();
$person_hashes = ['title' => IARF_Translation_Record::fingerprint('plain', 'Event ten'), 'description' => IARF_Translation_Record::fingerprint('html', '<h2>Ten</h2><p>Body</p>')];
$domain->heads['event:10']['pl'] = ['working_revision' => 0, 'published_revision' => 1, 'working' => null, 'published' => ['title' => 'Tytuł osoby', 'html' => '<p>Treść osoby</p>', 'mode' => 'review', 'version_id' => 5, 'unit_hashes' => $person_hashes, 'source_digest' => IARF_Translation_Record::event_digest('Event ten', '<h2>Ten</h2><p>Body</p>'), 'machine_check' => null]];
$domain->person_versions_map['event:10'] = ['title' => 'Tytuł osoby', 'html' => '<p>Treść osoby</p>', 'unit_hashes' => $person_hashes];
$person_start = $service->execute('start', ['source_kind' => 'cal_event', 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-person-live'], 1, 'resource-e');
event_run_assert(!is_wp_error($person_start) && 0 === $person_start['selected'] && 'person_version' === ($person_start['skipped'][0]['reason'] ?? null), 'a person live passage from the double is skipped person_version: ' . json_encode($person_start['skipped'] ?? null));

echo 'Event translation run test passed (', $GLOBALS['event_run_assertions'] ?? 0, " assertions).\n";
