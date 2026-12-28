<?php
/** E3 event translation service: refusals, guards, hashes, publication and cleanup. */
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
function get_current_user_id(): int { return (int) ($GLOBALS['event_translation_actor'] ?? 1); }
function user_can(int $actor, string $capability): bool {
    return 'manage_options' === $capability && !empty($GLOBALS['event_translation_admins'][$actor]);
}
function wp_strip_all_tags(string $value): string { return trim(strip_tags($value)); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, (int) $flags); }
function wp_kses(string $value, array $allowed, array $protocols = []): string { return $value; }
function iarf_network_enabled_registry_languages(): array { return ['en', 'pl', 'de']; }
function get_option($name, $default = false) { return $GLOBALS['event_translation_options'][$name] ?? $default; }
function wp_is_serving_rest_request(): bool { return (bool) ($GLOBALS['event_person'] ?? false); }
function wp_validate_auth_cookie($cookie = '', $scheme = '') { return empty($GLOBALS['event_person']) ? 0 : 1; }
function wp_verify_nonce($nonce, $action): bool { return 'wp_rest' === $action && 'event-nonce' === $nonce; }
function event_person(bool $person): void { $GLOBALS['event_person'] = $person; $GLOBALS['wp_rest_auth_cookie'] = $person; $GLOBALS['wp_rest_application_password_uuid'] = $person ? '' : '00000000-0000-4000-8000-000000000001'; $_SERVER['HTTP_X_WP_NONCE'] = 'event-nonce'; unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER']); }

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-content.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-content-translation-schema.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-event-translation-service.php';

final class Event_Translation_Test_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $events = [];
    public array $translations = [];
    public array $versions = [];
    public int $insert_id = 0;
    public bool $fail_version = false;
    public bool $versions_table = true;
    public bool $in_transaction = false;
    public bool $suppressed = false;
    public bool $fail_writes = false;
    public array $last = ['sql' => '', 'args' => []];
    public array $queries = [];
    public array $reads = [];
    private array $before_versions = [];

    public function prepare(string $query, ...$args): string {
        if (1 === count($args) && is_array($args[0])) $args = $args[0];
        $index = 0;
        $sql = preg_replace_callback('/%([isd])/i', function ($matches) use (&$index, $args) {
            $value = $args[$index++] ?? '';
            if ('i' === strtolower($matches[1])) return '`' . str_replace('`', '``', (string) $value) . '`';
            if ('d' === strtolower($matches[1])) return (string) (int) $value;
            return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value) . "'";
        }, $query);
        $this->last = ['sql' => $sql, 'args' => $args];
        return $sql;
    }

    public function query(string $sql) {
        $this->queries[] = $sql;
        $this->last_error = '';
        $statement = strtoupper(trim($sql));
        if (str_starts_with($statement, 'SAVEPOINT ')) return 0;
        if (str_starts_with($statement, 'RELEASE SAVEPOINT ')) {
            if (!$this->in_transaction) { $this->last_error = 'SAVEPOINT does not exist'; return false; }
            return 0;
        }
        if ('START TRANSACTION' === $statement) { $this->in_transaction = true; $this->before_versions = $this->versions; return 0; }
        if (str_starts_with($statement, 'COMMIT') || str_starts_with($statement, 'ROLLBACK')) { $this->in_transaction = false; if (str_starts_with($statement, 'ROLLBACK')) $this->versions = $this->before_versions; return 0; }
        $args = $this->last['sql'] === $sql ? $this->last['args'] : [];
        if (str_contains($sql, 'iarf_translation_versions') && str_starts_with($statement, 'DELETE')) {
            $key = (string) ($args[1] ?? ''); $removed = 0;
            foreach ($this->versions as $index => $version) if ($version['source_kind'] === 'cal_event' && $version['source_key'] === $key) { unset($this->versions[$index]); ++$removed; }
            return $removed;
        }
        if (str_starts_with($statement, 'UPDATE') && str_contains($sql, 'replaced_at')) {
            if ($this->fail_version) { $this->last_error = 'injected version failure'; return false; }
            [, $at, $kind, $key, $language] = $args;
            $closed = 0;
            foreach ($this->versions as &$version) {
                if ($version['source_kind'] === $kind && $version['source_key'] === $key && $version['target_language'] === $language && null === $version['replaced_at']) { $version['replaced_at'] = $at; ++$closed; }
            }
            unset($version);
            return $closed;
        }
        if (str_contains($sql, 'iarf_translation_versions') && str_starts_with($statement, 'INSERT')) {
            if ($this->fail_version) { $this->last_error = 'injected version failure'; return false; }
            $this->versions[] = $this->version_row($sql);
            $this->insert_id = max(array_column($this->versions, 'id') ?: [0]);
            return 1;
        }
        if (str_starts_with($statement, 'INSERT INTO')) {
            if ($this->fail_writes) { $this->last_error = 'injected'; return false; }
            [, $key, $language, $working, $published, $state, $updated] = $args;
            $decoded = json_decode((string) $state, true, 64, JSON_THROW_ON_ERROR);
            $this->translations[$key . '|' . $language] = array_merge([
                'source_kind' => 'cal_event', 'source_key' => (string) $key, 'target_language' => (string) $language,
                'working_revision' => (int) $working, 'published_revision' => (int) $published,
                'state_json' => (string) $state, 'updated_at' => (string) $updated,
            ], IARF_Translation_Record::columns('cal_event', ['state' => $decoded]));
            return 1;
        }
        if (str_starts_with($statement, 'DELETE')) {
            $key = (string) ($args[1] ?? '');
            foreach (array_keys($this->translations) as $identity) {
                if (str_starts_with($identity, $key . '|')) unset($this->translations[$identity]);
            }
            return 1;
        }
        return 0;
    }

    private function version_row(string $sql): array {
        $start = strpos($sql, 'VALUES (');
        $list = substr($sql, $start + 8, -1);
        $values = []; $current = ''; $quoted = false;
        for ($i = 0, $length = strlen($list); $i < $length; $i++) {
            $char = $list[$i];
            if ($quoted) { if ('\\' === $char && $i + 1 < $length) { $current .= $char . $list[++$i]; continue; } if ("'" === $char) $quoted = false; $current .= $char; continue; }
            if ("'" === $char) { $quoted = true; $current .= $char; continue; }
            if (',' === $char) { $values[] = $this->version_value(trim($current)); $current = ''; continue; }
            $current .= $char;
        }
        $values[] = $this->version_value(trim($current));
        $columns = ['source_kind','source_key','target_language','title','html','unit_hashes','source_hash','mode','written_by','accepted_by','accepted_at','accepted_via','published_by','published_at','replaced_at','machine_check','worker'];
        $row = array_combine($columns, $values);
        $row['id'] = (max(array_column($this->versions, 'id') ?: [0])) + 1;
        return $row;
    }
    private function version_value(string $token) {
        if ('NULL' === $token) return null;
        if (preg_match('/^-?\d+$/', $token)) return (int) $token;
        if (str_starts_with($token, "'") && str_ends_with($token, "'")) return stripcslashes(substr($token, 1, -1));
        return $token;
    }

    public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }

    public function get_var(string $sql) {
        $this->last_error = '';
        if (str_contains($sql, '@@session.autocommit')) return '1';
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) return '1';
        if (str_contains($sql, 'SHOW TABLES LIKE')) return $this->versions_table ? (string) ($this->last['args'][0] ?? '') : null;
        if (str_contains($sql, 'COUNT(*)')) {
            $recurrence = (string) ($this->last['args'][1] ?? '');
            $exclude = (int) ($this->last['args'][2] ?? 0);
            $count = 0;
            foreach ($this->events as $row) if ((string) ($row['recurrence_id'] ?? '') === $recurrence && (int) $row['id'] !== $exclude) $count++;
            return (string) $count;
        }
        return null;
    }

    public function get_row(string $sql, $output = null) {
        if (str_contains($sql, 'SHOW ERRORS')) return ['Code' => 1305];
        if (str_contains($sql, 'FROM `wp_iarf_translation_versions`')) {
            [, $kind, $key, $language] = $this->last['args'];
            $rows = array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language && (null !== $row['written_by'] || null !== $row['accepted_by'])));
            usort($rows, static fn($a, $b) => $b['id'] <=> $a['id']);
            return $rows[0] ?? null;
        }
        return null;
    }

    public function get_results(string $sql, $output = null): array|false {
        $this->last_error = '';
        $this->reads[] = $sql;
        if (str_contains($sql, 'information_schema.TABLES')) {
            return [
                ['table_name' => 'wp_iarf_cal_events', 'table_engine' => 'InnoDB'],
                ['table_name' => 'wp_iarf_content_translations', 'table_engine' => 'InnoDB'],
            ];
        }
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`')) {
            if (str_contains($sql, 'start_date >=')) {
                $since = (string) ($this->last['args'][1] ?? '');
                $rows = array_values(array_filter($this->events, static fn($row) => (string) $row['start_date'] >= $since));
                usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
                return $rows;
            }
            if (str_contains($sql, 'recurrence_id IN (')) {
                $recurrences = array_slice($this->last['args'], 1);
                $rows = array_values(array_filter($this->events, static fn($row) => in_array((string) ($row['recurrence_id'] ?? ''), $recurrences, true)));
                usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
                return $rows;
            }
            $ids = array_values(array_filter($this->last['args'], 'is_int'));
            if (str_contains($sql, 'recurrence_id =')) {
                $recurrence = (string) ($this->last['args'][1] ?? '');
                $rows = array_values(array_filter($this->events, static fn($row) => (string) ($row['recurrence_id'] ?? '') === $recurrence));
                usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
                return $rows;
            }
            $rows = [];
            foreach ($ids as $id) if (isset($this->events[$id])) $rows[] = $this->events[$id];
            usort($rows, static fn($a, $b) => $a['id'] <=> $b['id']);
            return $rows;
        }
        if (str_contains($sql, 'FROM `wp_iarf_content_translations`')) {
            $args = $this->last['args'];
            $keys = array_values(array_filter($args, 'is_string'));
            $language = null;
            if (str_contains($sql, 'target_language=')) $language = (string) end($keys);
            $rows = [];
            foreach ($this->translations as $row) {
                if (!in_array((string) $row['source_key'], $keys, true)) continue;
                if (null !== $language && (string) $row['target_language'] !== $language) continue;
                $rows[] = $row;
            }
            usort($rows, static fn($a, $b) => [$a['source_key'], $a['target_language']] <=> [$b['source_key'], $b['target_language']]);
            return $rows;
        }
        return [];
    }
}

function event_translation_assert($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
    $GLOBALS['event_translation_assertions'] = ($GLOBALS['event_translation_assertions'] ?? 0) + 1;
}
function event_translation_error($value, string $code): void {
    event_translation_assert(is_wp_error($value) && $value->get_error_code() === $code, 'expected ' . $code . ', got ' . (is_wp_error($value) ? $value->get_error_code() : json_encode($value)));
}
function event_translation_row(int $id, array $overrides = []): array {
    return array_merge([
        'id' => $id, 'title' => 'Event ' . $id, 'description' => '<h2>Heading</h2><p>Body ' . $id . '</p>',
        'status' => 'approved', 'event_type' => 'single', 'recurrence_id' => null, 'parent_id' => 0,
        'source_type' => null, 'source_id' => 0, 'content_language' => null, 'start_date' => '2026-12-0' . ($id % 9 + 1) . ' 10:00:00',
    ], $overrides);
}
function event_translation_hash(array $row, string $language = 'en'): string {
    return IARF_Translation_Contract_V1::fingerprint(['title' => $row['title'], 'description' => $row['description'], 'source_language' => $language]);
}
function event_translation_service(): array {
    $GLOBALS['event_translation_options'] = ['iarf_content_translations_schema_version' => 2, 'iarf_activity_translations_schema_version' => 2, 'iarf_event_translations_enabled' => true];
    $GLOBALS['event_translation_admins'] = [1 => true, 2 => true];
    $GLOBALS['event_translation_actor'] = 1;
    $db = new Event_Translation_Test_DB();
    $db->events = [
        10 => event_translation_row(10),
        11 => event_translation_row(11, ['status' => 'pending']),
        12 => event_translation_row(12, ['source_type' => 'iarf_lms', 'source_id' => 301]),
        13 => event_translation_row(13, ['event_type' => 'session', 'parent_id' => 10]),
        14 => event_translation_row(14, ['title' => '', 'description' => '']),
        15 => event_translation_row(15, ['content_language' => 'de']),
        16 => event_translation_row(16, ['content_language' => 'en-GB']),
        17 => event_translation_row(17),
        18 => event_translation_row(18),
        19 => event_translation_row(19, ['description' => '<p>Write to anna@example.test or visit www.example.test</p>']),
        20 => event_translation_row(20, ['recurrence_id' => 'rec-1', 'start_date' => '2026-12-02 10:00:00']),
        21 => event_translation_row(21, ['recurrence_id' => 'rec-1', 'start_date' => '2026-12-09 10:00:00']),
        30 => event_translation_row(30, ['recurrence_id' => 'rec-2', 'status' => 'pending']),
    ];
    return [$db, new IARF_Event_Translation_Service($db)];
}

/* Admission and refusal codes --------------------------------------------- */
[$db, $service] = event_translation_service();
$sources = $service->execute('sources', ['event_ids' => [10, 11, 12, 13, 14, 15, 999, 20, 21], 'source_language' => 'en', 'target_language' => 'pl'], 1);
event_translation_assert(!is_wp_error($sources), 'sources must answer');
event_translation_assert(isset($sources['units']['event:10']), 'an approved manual event is a source');
event_translation_assert('event_source_not_approved' === $sources['errors']['event:11']['code'], 'pending events are refused');
event_translation_assert('event_source_lms_owned' === $sources['errors']['event:12']['code'], 'LMS events are refused');
event_translation_assert('event_source_session' === $sources['errors']['13']['code'], 'session rows are refused');
event_translation_assert('event_source_empty' === $sources['errors']['event:14']['code'], 'empty events are refused');
event_translation_assert('event_source_language_mismatch' === $sources['errors']['event:15']['code'], 'language mismatch is refused');
event_translation_assert('event_source_not_found' === $sources['errors']['999']['code'], 'missing events are refused');
event_translation_assert(isset($sources['units']['series:rec-1']), 'a recurring series is one source');
event_translation_assert(!isset($sources['units']['event:20']) && !isset($sources['units']['event:21']), 'series rows collapse into the series key');
event_translation_assert(20 === $sources['units']['series:rec-1']['event_id'], 'the earliest approved occurrence provides the text');
event_translation_assert(event_translation_hash($db->events[10]) === $sources['units']['event:10']['source_hash'], 'the source hash covers title, description and language');
event_translation_assert('de' === $service->status('event:15', 'pl')['source_language'], 'stored language is honoured');
$pending_series = $service->execute('sources', ['event_ids' => [30], 'source_language' => 'en', 'target_language' => 'pl'], 1);
event_translation_assert('event_source_not_approved' === $pending_series['errors']['series:rec-2']['code'], 'a wholly pending series is refused');

/* A series provider is its earliest approved occurrence, not its first row - */
$db->events[22] = event_translation_row(22, ['recurrence_id' => 'rec-late', 'status' => 'pending', 'start_date' => '2026-12-03 10:00:00', 'title' => 'Pending first']);
$db->events[23] = event_translation_row(23, ['recurrence_id' => 'rec-late', 'start_date' => '2026-12-10 10:00:00', 'title' => 'Approved later']);
$late_series = $service->execute('sources', ['event_ids' => [23], 'source_language' => 'en', 'target_language' => 'pl'], 1);
event_translation_assert(!is_wp_error($late_series) && isset($late_series['units']['series:rec-late']), 'a series whose earliest occurrence is unapproved keeps its approved provider: ' . (is_wp_error($late_series) ? $late_series->get_error_code() : json_encode($late_series['errors'] ?? [])));
event_translation_assert(23 === $late_series['units']['series:rec-late']['event_id'] && 'Approved later' === $late_series['units']['series:rec-late']['source_title'], 'the run path takes the earliest approved occurrence');

/* A regional tag is the language it belongs to ------------------------------ */
$regional = $service->execute('sources', ['event_ids' => [16], 'source_language' => 'en', 'target_language' => 'pl'], 1);
event_translation_assert(!is_wp_error($regional) && isset($regional['units']['event:16']), 'an en-GB event is a source for an en run: ' . (is_wp_error($regional) ? $regional->get_error_code() : json_encode($regional['errors'])));
$regional_exact = $service->execute('sources', ['event_ids' => [16], 'source_language' => 'en-GB', 'target_language' => 'pl'], 1);
event_translation_assert(!is_wp_error($regional_exact) && isset($regional_exact['units']['event:16']), 'an en-GB event is a source for an en-GB run: ' . (is_wp_error($regional_exact) ? $regional_exact->get_error_code() : json_encode($regional_exact['errors'])));
event_translation_assert('en-GB' === $regional_exact['units']['event:16']['source_language'], 'the unit keeps the full source language');
event_translation_assert(event_translation_hash($db->events[16], 'en-GB') === $regional_exact['units']['event:16']['source_hash'], 'the hash covers the full source language');
$same_language = $service->execute('sources', ['event_ids' => [16], 'source_language' => 'en-GB', 'target_language' => 'en'], 1);
event_translation_error($same_language, 'translation_language_conflict');

/* Draft writes ------------------------------------------------------------- */
$snapshot = $service->execute('sources', ['event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:10'];
$hash = $snapshot['source_hash'];
$stale = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => hash('sha256', 'old'), 'expected_working_revision' => 0, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-1'], 1);
event_translation_error($stale, 'translation_source_stale');
$regional_target = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl-PL', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-regional'], 1);
event_translation_error($regional_target, 'translation_language_unsupported');
event_translation_assert(str_contains($regional_target->get_error_message(), '"pl"'), 'a regional event target names the bare tag to use');
$empty_title = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => '  ', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-empty'], 1);
event_translation_error($empty_title, 'translation_title_invalid');
$markup_title = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => '<b>Tytuł</b>', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-markup'], 1);
event_translation_error($markup_title, 'translation_title_invalid');
$long_title = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => str_repeat('a', 256), 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-long'], 1);
event_translation_error($long_title, 'translation_title_invalid');
$bad_html = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Tytuł', 'html' => '<p>Treść</p>', 'idempotency_key' => 'draft-structure'], 1);
event_translation_error($bad_html, 'translation_structure_changed');
$saved = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-ok'], 1);
event_translation_assert(!is_wp_error($saved) && 1 === $saved['working_revision'], 'a valid draft saves and bumps the working revision');
event_translation_assert('draft' === $saved['working']['status'] && 'Tytuł' === $saved['working']['title'], 'the working copy retains the draft');
event_translation_assert(false === $saved['stale']['working'] && false === $saved['stale']['published'], 'a fresh draft is not stale');
$replay = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-ok'], 1);
event_translation_assert(!is_wp_error($replay) && $saved == $replay, 'an exact retry is idempotent');
event_translation_assert(1 === $replay['working_revision'], 'an exact retry does not bump the revision');
$conflict = $service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Inny', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-conflict'], 1);
event_translation_error($conflict, 'translation_working_conflict');
$GLOBALS['event_translation_actor'] = 2;
$GLOBALS['event_translation_admins'][2] = false;
event_translation_error($service->execute('save_draft', ['key' => 'event:10', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 1, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'draft-nonadmin'], 2), 'translation_administrator_required');
$GLOBALS['event_translation_actor'] = 1;
$GLOBALS['event_translation_admins'][2] = true;

/* Review and publication --------------------------------------------------- */
$publish_too_early = $service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'publish-early'], 1);
event_translation_error($publish_too_early, 'translation_review_required');
$review = $service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'review'], 1);
event_translation_assert(!is_wp_error($review) && 'in_review' === $review['working']['status'] && 2 === $review['working_revision'], 'review moves the draft into review');
$published = $service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 0, 'idempotency_key' => 'publish'], 1);
event_translation_assert(!is_wp_error($published) && is_array($published['published']), 'publish copies the reviewed draft');
event_translation_assert(1 === $published['published_revision'] && 'Tytuł' === $published['published']['title'], 'publication records its own revision');
$GLOBALS['event_translation_actor'] = 2;
$GLOBALS['event_translation_admins'][2] = false;
event_translation_error($service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 2, 'expected_published_revision' => 1, 'idempotency_key' => 'unpublish-nonadmin'], 2), 'translation_administrator_required');
$GLOBALS['event_translation_actor'] = 1;
$GLOBALS['event_translation_admins'][2] = true;
$unpublished = $service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 2, 'expected_published_revision' => 1, 'idempotency_key' => 'unpublish'], 1);
event_translation_assert(!is_wp_error($unpublished) && null === $unpublished['published'] && 2 === $unpublished['published_revision'], 'unpublish clears the published copy');

/* Staleness blocks publication -------------------------------------------- */
$db->events[10]['description'] = '<h2>Heading</h2><p>Edited body</p>';
$stale_review = $service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 2, 'expected_published_revision' => 2, 'idempotency_key' => 'review-stale'], 1);
event_translation_assert(!is_wp_error($stale_review) && true === $stale_review['stale']['working'], 'edited sources mark the working copy stale');
$blocked = $service->execute('transition', ['key' => 'event:10', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 3, 'expected_published_revision' => 2, 'idempotency_key' => 'publish-stale'], 1);
event_translation_error($blocked, 'translation_source_stale');

/* Series reset and deletion ------------------------------------------------ */
$series_snapshot = $service->execute('sources', ['keys' => ['series:rec-1'], 'source_language' => 'en', 'target_language' => 'pl'], 1);
event_translation_assert(!is_wp_error($series_snapshot) && isset($series_snapshot['units']['series:rec-1']), 'keys resolve a series source');
event_translation_assert(21 === $series_snapshot['units']['series:rec-1']['event_id'] || 20 === $series_snapshot['units']['series:rec-1']['event_id'], 'a series source identifies its provider');
event_translation_error($service->execute('sources', ['keys' => ['event:10', 'series:rec-1'], 'event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl'], 1), 'translation_invalid_keys');

$service->execute('save_draft', ['key' => 'series:rec-1', 'target_language' => 'pl', 'source_hash' => $series_snapshot['units']['series:rec-1']['source_hash'], 'expected_working_revision' => 0, 'title' => 'Seria', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'idempotency_key' => 'series-draft'], 1);
event_translation_assert(isset($db->translations['series:rec-1|pl']), 'an admitted draft is stored under the series key');
$service->delete_for_event(21);
unset($db->events[21]);
event_translation_assert(isset($db->translations['series:rec-1|pl']), 'one remaining occurrence keeps the series row');
$service->delete_for_event(20);
unset($db->events[20]);
event_translation_assert(!isset($db->translations['series:rec-1|pl']), 'the last occurrence removes the series row');
event_translation_assert(isset($db->translations['event:10|pl']), 'single-event rows survive a series cleanup');
$service->execute('save_draft', ['key' => 'event:15', 'target_language' => 'pl', 'source_hash' => event_translation_hash($db->events[15], 'de'), 'expected_working_revision' => 0, 'title' => 'Titel', 'html' => '<h2>Überschrift</h2><p>Text</p>', 'idempotency_key' => 'before-uninstall'], 1);
event_translation_assert(isset($db->translations['event:15|pl']), 'a draft exists before the store is reported missing');
$GLOBALS['event_translation_options']['iarf_content_translations_schema_version'] = 0;
$queries_before_cleanup = count($db->queries);
$service->delete_for_event(15);
$service->delete_for_series('rec-9');
$service->delete_for_key('event:15');
event_translation_assert(isset($db->translations['event:15|pl']), 'cleanup does nothing before the store is installed');
event_translation_assert([] === array_filter(array_slice($db->queries, $queries_before_cleanup), static fn($sql) => str_contains((string) $sql, 'DELETE')), 'no DELETE reaches a store that is not installed');
$GLOBALS['event_translation_options']['iarf_content_translations_schema_version'] = 2;
$service->delete_for_event(10);
event_translation_assert(!isset($db->translations['event:10|pl']), 'deleting an event removes its rows');

/* Deleting a key removes its version rows, only where the table exists ------ */
[$db, $service] = event_translation_service();
$db->versions[] = ['id' => 1, 'source_kind' => 'cal_event', 'source_key' => 'event:10', 'target_language' => 'pl', 'written_by' => null, 'accepted_by' => null, 'published_by' => 1, 'title' => '', 'html' => '', 'unit_hashes' => null, 'source_hash' => str_repeat('a', 64), 'mode' => 'model', 'replaced_at' => null];
$service->delete_for_event(10);
event_translation_assert([] === $db->versions, 'deleting an event removes its version rows');
$db->versions[] = ['id' => 1, 'source_kind' => 'cal_event', 'source_key' => 'event:10', 'target_language' => 'pl', 'written_by' => null, 'accepted_by' => null, 'published_by' => 1, 'title' => '', 'html' => '', 'unit_hashes' => null, 'source_hash' => str_repeat('a', 64), 'mode' => 'model', 'replaced_at' => null];
$db->versions_table = false;
$service->delete_for_event(10);
event_translation_assert(1 === count($db->versions), 'a missing version table is left alone');
$db->versions_table = true;

/* Reads and unpublish survive a source that is no longer admissible (F10) -- */
$reopen = $service->execute('sources', ['event_ids' => [18], 'source_language' => 'en', 'target_language' => 'pl'], 1);
$reopen_hash = $reopen['units']['event:18']['source_hash'];
$service->execute('save_draft', ['key' => 'event:18', 'target_language' => 'pl', 'source_hash' => $reopen_hash, 'expected_working_revision' => 0, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść 18</p>', 'idempotency_key' => 'f10-draft'], 1);
$service->execute('transition', ['key' => 'event:18', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'f10-review'], 1);
$live = $service->execute('transition', ['key' => 'event:18', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 0, 'idempotency_key' => 'f10-publish'], 1);
event_translation_assert(!is_wp_error($live) && 1 === $live['published_revision'], 'the event translation publishes while the source is admitted');
$db->events[18]['status'] = 'pending';
$refused_read = $service->status('event:18', 'pl');
event_translation_assert(!is_wp_error($refused_read) && 'event_source_not_approved' === $refused_read['source_refusal'], 'a read reports the refusal code');
event_translation_assert(is_array($refused_read['published']) && 'Tytuł' === $refused_read['published']['title'], 'a refused source still exposes the stored publication');
$all_targets = $service->translations_for_key('event:18');
event_translation_assert(!is_wp_error($all_targets) && 'event_source_not_approved' === $all_targets['source_refusal'], 'listing targets reports the refusal code');
event_translation_assert('event_source_not_approved' === $all_targets['translations'][0]['source_refusal'], 'each stored target reports the refusal code');
$withdrawn = $service->execute('transition', ['key' => 'event:18', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 2, 'expected_published_revision' => 1, 'idempotency_key' => 'f10-unpublish'], 1);
event_translation_assert(!is_wp_error($withdrawn) && null === $withdrawn['published'] && 'event_source_not_approved' === $withdrawn['source_refusal'], 'unpublish works whatever the source state');
event_translation_error($service->execute('transition', ['key' => 'event:18', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 2, 'idempotency_key' => 'f10-republish'], 1), 'event_source_not_approved');
event_translation_error($service->execute('transition', ['key' => 'event:18', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 2, 'expected_published_revision' => 2, 'idempotency_key' => 'f10-rereview'], 1), 'event_source_not_approved');
event_translation_error($service->execute('transition', ['key' => 'event:18', 'target_language' => 'pl', 'status' => 'draft', 'expected_working_revision' => 2, 'expected_published_revision' => 2, 'idempotency_key' => 'f10-redraft'], 1), 'event_source_not_approved');
event_translation_error($service->execute('save_draft', ['key' => 'event:18', 'target_language' => 'pl', 'source_hash' => $reopen_hash, 'expected_working_revision' => 2, 'title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść 18</p>', 'idempotency_key' => 'f10-redraft-save'], 1), 'event_source_not_approved');

/* Titles are counted in characters, not bytes (F11) ----------------------- */
$wide_source = $service->execute('sources', ['event_ids' => [17], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:17'];
$too_wide = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $wide_source['source_hash'], 'expected_working_revision' => 0, 'title' => str_repeat('ż', 256), 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'f11-title-over'], 1);
event_translation_error($too_wide, 'translation_title_invalid');
$wide = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $wide_source['source_hash'], 'expected_working_revision' => 0, 'title' => str_repeat('ż', 254), 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'f11-title-wide'], 1);
event_translation_assert(!is_wp_error($wide) && 254 === mb_strlen($wide['working']['title']), 'a 254-character Polish title is accepted: ' . (is_wp_error($wide) ? $wide->get_error_code() : ''));

/* Event descriptions keep e-mail and www identities (F11) ----------------- */
$guard = $service->execute('sources', ['event_ids' => [19], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:19'];
$guarded = ['key' => 'event:19', 'target_language' => 'pl', 'source_hash' => $guard['source_hash'], 'expected_working_revision' => 0, 'title' => 'Tytuł'];
$swapped_email = $guarded + ['html' => '<p>Napisz do ewa@example.test lub odwiedź www.example.test</p>', 'idempotency_key' => 'f11-email'];
event_translation_error($service->execute('save_draft', $swapped_email, 1), 'translation_structure_changed');
$added_host = $guarded + ['html' => '<p>Napisz do anna@example.test lub odwiedź www.example.test i www.extra.test</p>', 'idempotency_key' => 'f11-www'];
event_translation_error($service->execute('save_draft', $added_host, 1), 'translation_structure_changed');
$faithful = $guarded + ['html' => '<p>Napisz do anna@example.test lub odwiedź www.example.test</p>', 'idempotency_key' => 'f11-faithful'];
event_translation_assert(!is_wp_error($service->execute('save_draft', $faithful, 1)), 'a faithful event draft keeps its identities');
event_translation_assert(!is_wp_error(IARF_Activity_Translation_Content::validate('<p>anna@example.test</p>', '<p>ewa@example.test</p>')), 'activity validation still ignores e-mail addresses');
event_translation_assert(!is_wp_error(IARF_Activity_Translation_Content::validate('<p>www.example.test</p>', '<p>www.example.test and www.extra.test</p>')), 'activity validation still ignores www host names');

/* Guard failures are closed ------------------------------------------------ */
$db->fail_writes = true;
$failed = $service->execute('save_draft', ['key' => 'event:15', 'target_language' => 'pl', 'source_hash' => event_translation_hash($db->events[15], 'de'), 'expected_working_revision' => 0, 'title' => 'Titel', 'html' => '<h2>Überschrift</h2><p>Text</p>', 'idempotency_key' => 'fail-write'], 1);
event_translation_assert(is_wp_error($failed), 'a failed write is refused');
$db->fail_writes = false;
$GLOBALS['event_translation_options']['iarf_event_translations_enabled'] = false;
event_translation_error($service->execute('sources', ['event_ids' => [10], 'source_language' => 'en', 'target_language' => 'pl'], 1), 'event_translations_unavailable');
event_translation_error($service->status('event:10', 'pl'), 'event_translations_unavailable');

/* Overview: the run's own population and eligibility ---------------------- */
$GLOBALS['event_translation_options']['iarf_event_translations_enabled'] = true;
[$db, $service] = event_translation_service();
$db->events = [];
$day = static fn(int $offset): string => gmdate('Y-m-d', time() + $offset * 86400);
$overview_row = static function (int $id, array $overrides = []) use ($day): array {
    return array_merge(event_translation_row($id), ['start_date' => $day(2) . ' 10:00:00'], $overrides);
};
$db->events[40] = $overview_row(40, ['start_date' => $day(-1) . ' 23:59:59']);
$db->events[41] = $overview_row(41);
$db->events[42] = $overview_row(42, ['recurrence_id' => 'rec-future', 'start_date' => $day(-30) . ' 10:00:00']);
$db->events[43] = $overview_row(43, ['recurrence_id' => 'rec-future', 'status' => 'pending']);
$db->events[44] = $overview_row(44, ['event_type' => 'session', 'parent_id' => 41]);
$db->events[45] = $overview_row(45, ['source_type' => 'iarf_lms', 'source_id' => 301]);
$db->events[46] = $overview_row(46, ['status' => 'pending']);
$db->events[47] = $overview_row(47, ['content_language' => 'pl']);
$db->events[48] = $overview_row(48);
$db->events[49] = $overview_row(49);
$db->events[50] = $overview_row(50, ['start_date' => $day(0) . ' 00:00:00']);
$stored = static function (int $working, ?int $published, string $hash): array {
    return ['working' => 0 === $working ? null : ['title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'source_hash' => $hash, 'status' => 'draft', 'revision' => $working], 'published' => null === $published ? null : ['title' => 'Tytuł', 'html' => '<h2>Nagłówek</h2><p>Treść</p>', 'source_hash' => $hash, 'revision' => $published, 'published_at' => '2026-01-01 00:00:00'], 'receipts' => []];
};
$translation_row = static fn(string $key, array $state, int $working, int $published): array => ['source_kind' => 'cal_event', 'source_key' => $key, 'target_language' => 'pl', 'working_revision' => $working, 'published_revision' => $published, 'state_json' => json_encode($state, JSON_THROW_ON_ERROR), 'updated_at' => '2026-01-01 00:00:00'];
$db->translations['event:48|pl'] = $translation_row('event:48', $stored(1, null, event_translation_hash($db->events[48])), 1, 0);
$db->translations['event:49|pl'] = $translation_row('event:49', $stored(1, 1, event_translation_hash($db->events[49])), 1, 1);
$db->translations['event:50|pl'] = $translation_row('event:50', $stored(1, 1, hash('sha256', 'an older source')), 1, 1);
$reads_before = count($db->reads);
$overview = $service->overview('pl');
event_translation_assert(!is_wp_error($overview), 'overview answers: ' . (is_wp_error($overview) ? $overview->get_error_code() : ''));
event_translation_assert('pl' === $overview['target_language'] && 5 === $overview['eligible'], 'overview counts one eligible key per event and once per series: ' . json_encode($overview));
event_translation_assert(2 === $overview['missing'] && 1 === $overview['draft'] && 2 === $overview['published'] && 1 === $overview['stale'], 'overview classifies stored text and staleness');
event_translation_assert(3 === count($db->reads) - $reads_before, 'overview reads upcoming rows, series occurrences and heads only: ' . json_encode(array_slice($db->reads, $reads_before)));
$in_target = $service->overview('pl');
event_translation_assert(!is_wp_error($in_target) && 5 === $in_target['eligible'], 'an event already in the target language is not eligible');
$de = $service->overview('de');
event_translation_assert(!is_wp_error($de) && 6 === $de['eligible'], 'another target counts the Polish event and excludes its own language');
event_translation_error($service->overview('xx'), 'translation_language_invalid');
$GLOBALS['event_translation_options']['iarf_event_translations_enabled'] = false;
event_translation_error($service->overview('pl'), 'event_translations_unavailable');
$GLOBALS['event_translation_options']['iarf_event_translations_enabled'] = true;

/* Overview staleness reads the published text when both copies exist ------ */
$stale_fixture = static function ( bool $working_current, bool $published_current ) use ( $overview_row, $translation_row ): array {
    [ $db, $service ] = event_translation_service();
    $db->events = [];
    $db->events[60] = $overview_row( 60 );
    $source_hash = event_translation_hash( $db->events[60] );
    $other = hash( 'sha256', 'another source' );
    $state = [
        'working' => [ 'title' => 'Tytuł', 'html' => '<p>Treść</p>', 'source_hash' => $working_current ? $source_hash : $other, 'status' => 'draft', 'revision' => 1 ],
        'published' => [ 'title' => 'Tytuł', 'html' => '<p>Treść</p>', 'source_hash' => $published_current ? $source_hash : $other, 'revision' => 1, 'published_at' => '2026-01-01 00:00:00' ],
        'receipts' => [],
    ];
    $db->translations['event:60|pl'] = $translation_row( 'event:60', $state, 1, 1 );
    return [ $db, $service ];
};
[ $db, $service ] = $stale_fixture( true, false );
$published_stale = $service->overview( 'pl' );
event_translation_assert( ! is_wp_error( $published_stale ) && 1 === $published_stale['published'] && 1 === $published_stale['stale'], 'a stale published copy is stale even when the working copy is current' );
[ $db, $service ] = $stale_fixture( false, true );
$working_stale = $service->overview( 'pl' );
event_translation_assert( ! is_wp_error( $working_stale ) && 1 === $working_stale['published'] && 0 === $working_stale['stale'], 'a current published copy is not stale because the working copy is old' );

/* Who wrote an event text, and which version went live ---------------------- */
[$db, $service] = event_translation_service();
$snapshot = $service->execute('sources', ['event_ids' => [17], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:17'];
$hash = $snapshot['source_hash'];
event_person(true);
$person_save = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Osoba', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'person-event-save'], 1);
event_translation_assert(!is_wp_error($person_save) && 'person' === $person_save['working']['written_as'] && 1 === $person_save['working']['written_by'], 'a browser event save is a person\'s');
$state = json_decode($db->translations['event:17|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR);
event_translation_assert(IARF_Translation_Record::unit_hashes('cal_event', ['title' => 'Event 17', 'description' => $db->events[17]['description']]) == $state['working']['unit_hashes'], 'an event save fingerprints the English title and description');
event_translation_assert(IARF_Translation_Record::event_digest('Event 17', $db->events[17]['description']) === $state['working']['source_digest'], 'an event save records the raw-column digest');
event_translation_assert('person' === $db->translations['event:17|pl']['working_written_as'] && 1 === $db->translations['event:17|pl']['has_draft'] && null === $db->translations['event:17|pl']['live_mode'], 'the event working columns describe a person draft');
event_person(false);
$noop = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 1, 'title' => 'Osoba', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'model-event-noop'], 1);
event_translation_assert(!is_wp_error($noop) && 1 === $noop['working_revision'] && 'person' === $noop['working']['written_as'], 'an identical event save writes nothing and cannot relabel a person\'s text');
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'person-event-review'], 1);
event_person(true);
$person_publish = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 0, 'idempotency_key' => 'person-event-publish'], 1);
event_translation_assert(!is_wp_error($person_publish) && 'review' === $person_publish['published']['mode'] && 1 === $person_publish['published']['accepted_by'] && 'person' === $person_publish['published']['accepted_via'], 'a person publication is a review');
event_translation_assert(1 === $person_publish['published']['written_by'], 'a person publication records the person who wrote the text');
event_translation_assert(1 === count($db->versions) && 'review' === $db->versions[0]['mode'] && 1 === $db->versions[0]['written_by'] && 1 === $db->versions[0]['accepted_by'] && 'Osoba' === $db->versions[0]['title'], 'a person publication inserts one review version with its title');
event_translation_assert('review' === $db->translations['event:17|pl']['live_mode'] && 1 === $db->translations['event:17|pl']['live_version_id'] && 0 === $db->translations['event:17|pl']['has_draft'], 'the live event columns point at the review version');
event_person(false);
$model_draft = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 2, 'title' => 'Model', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'model-event-draft', 'replace_person_version' => true], 1);
event_translation_assert(!is_wp_error($model_draft) && 'model' === $model_draft['working']['written_as'] && null === $model_draft['working']['written_by'], 'a token event save is a model\'s');
event_translation_assert(1 === $db->translations['event:17|pl']['has_draft'] && 'review' === $db->translations['event:17|pl']['live_mode'], 'a model draft beside a person version stays a draft');
$unpublish = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 3, 'expected_published_revision' => 1, 'idempotency_key' => 'person-event-unpublish', 'replace_person_version' => true], 1);
event_translation_assert(!is_wp_error($unpublish) && null === $unpublish['published'] && null !== $db->versions[0]['replaced_at'], 'unpublish closes the live version');
event_translation_assert(null === $db->translations['event:17|pl']['live_mode'] && null === $db->translations['event:17|pl']['live_version_id'], 'unpublish clears the live columns');
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 3, 'expected_published_revision' => 2, 'idempotency_key' => 'model-event-review'], 1);
$db->fail_version = true;
$failed_publish = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 4, 'expected_published_revision' => 2, 'idempotency_key' => 'failed-event-publish'], 1);
event_translation_assert(is_wp_error($failed_publish), 'a failed version insert refuses the publication');
event_translation_assert(null === json_decode($db->translations['event:17|pl']['state_json'], true, 64, JSON_THROW_ON_ERROR)['published'] && 1 === count($db->versions), 'a failed version insert rolls the publication back');
$db->fail_version = false;

/* A person's live event text is refused to a token unless it replaces it ---- */
[$db, $service] = event_translation_service();
$snapshot = $service->execute('sources', ['event_ids' => [17], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:17'];
$hash = $snapshot['source_hash'];
event_person(true);
$service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Osoba', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'guard-person-event-save'], 1);
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'guard-person-event-review'], 1);
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 0, 'idempotency_key' => 'guard-person-event-publish'], 1);
event_person(false);
$event_refused = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 2, 'title' => 'Model', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'guard-model-event-save'], 1);
event_translation_assert(is_wp_error($event_refused) && 'translation_person_version_present' === $event_refused->get_error_code() && in_array('title', $event_refused->get_error_data()['passages'] ?? [], true), 'a token cannot overwrite a person\'s event working text');
$event_replaced = $service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 2, 'title' => 'Model', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'guard-model-event-replace', 'replace_person_version' => true], 1);
event_translation_assert(!is_wp_error($event_replaced) && 'model' === $event_replaced['working']['written_as'], 'replace_person_version lets a token replace the event working text');
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 3, 'expected_published_revision' => 1, 'idempotency_key' => 'guard-model-event-review'], 1);
$publish_blocked = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 4, 'expected_published_revision' => 1, 'idempotency_key' => 'guard-model-event-publish'], 1);
event_translation_assert(is_wp_error($publish_blocked) && 'translation_person_version_present' === $publish_blocked->get_error_code() && in_array('title', $publish_blocked->get_error_data()['passages'] ?? [], true), 'a token cannot publish over a live person passage');
$publish_replaced = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 4, 'expected_published_revision' => 1, 'idempotency_key' => 'guard-model-event-publish-replace', 'replace_person_version' => true], 1);
event_translation_assert(!is_wp_error($publish_replaced) && 2 === $publish_replaced['published_revision'], 'replace_person_version lets a token publish over it');
event_translation_assert(2 === count($db->versions) && null !== $db->versions[0]['replaced_at'] && 'model' === $db->versions[1]['mode'], 'the person event version stays in the history');

[$db, $service] = event_translation_service();
$snapshot = $service->execute('sources', ['event_ids' => [17], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:17'];
$hash = $snapshot['source_hash'];
event_person(true);
$service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Osoba', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'unpublish-person-event-save'], 1);
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'unpublish-person-event-review'], 1);
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 0, 'idempotency_key' => 'unpublish-person-event-publish'], 1);
event_person(false);
$unpublish_blocked = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 2, 'expected_published_revision' => 1, 'idempotency_key' => 'unpublish-model-event'], 1);
event_translation_assert(is_wp_error($unpublish_blocked) && 'translation_person_version_present' === $unpublish_blocked->get_error_code(), 'a token cannot unpublish a person\'s live event text');
$unpublish_replaced = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 2, 'expected_published_revision' => 1, 'idempotency_key' => 'unpublish-model-event-replace', 'replace_person_version' => true], 1);
event_translation_assert(!is_wp_error($unpublish_replaced) && null === $unpublish_replaced['published'] && null !== $db->versions[0]['replaced_at'], 'replace_person_version allows the unpublish and keeps the version');

[$db, $service] = event_translation_service();
$snapshot = $service->execute('sources', ['event_ids' => [17], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:17'];
$hash = $snapshot['source_hash'];
event_person(true);
$service->execute('save_draft', ['key' => 'event:17', 'target_language' => 'pl', 'source_hash' => $hash, 'expected_working_revision' => 0, 'title' => 'Osoba', 'html' => '<h2>Nagłówek</h2><p>Treść 17</p>', 'idempotency_key' => 'drift-person-event-save'], 1);
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'in_review', 'expected_working_revision' => 1, 'expected_published_revision' => 0, 'idempotency_key' => 'drift-person-event-review'], 1);
$service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'publish', 'expected_working_revision' => 2, 'expected_published_revision' => 0, 'idempotency_key' => 'drift-person-event-publish'], 1);
$db->events[17]['title'] = 'Changed event';
$db->events[17]['description'] = '<h2>Heading</h2><p>Changed body</p>';
$snapshot = $service->execute('sources', ['event_ids' => [17], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:17'];
event_person(false);
$drift_unpublish = $service->execute('transition', ['key' => 'event:17', 'target_language' => 'pl', 'status' => 'unpublish', 'expected_working_revision' => 2, 'expected_published_revision' => 1, 'idempotency_key' => 'drift-model-event-unpublish'], 1);
event_translation_assert(!is_wp_error($drift_unpublish) && null === $drift_unpublish['published'], 'a person event passage whose English changed is not protected');

/* The same event text after an English change is a real save ---------------- */
[$db, $service] = event_translation_service();
$first = $service->execute('sources', ['event_ids' => [18], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:18'];
$same = $service->execute('save_draft', ['key' => 'event:18', 'target_language' => 'pl', 'source_hash' => $first['source_hash'], 'expected_working_revision' => 0, 'title' => 'Ten sam', 'html' => '<h2>Nagłówek</h2><p>Treść 18</p>', 'idempotency_key' => 'same-event-first'], 1);
event_translation_assert(!is_wp_error($same) && 1 === $same['working_revision'], 'the event text saves once');
$db->events[18]['description'] = '<h2>Heading</h2><p>Changed body 18</p>';
$second = $service->execute('sources', ['event_ids' => [18], 'source_language' => 'en', 'target_language' => 'pl'], 1)['units']['event:18'];
$again = $service->execute('save_draft', ['key' => 'event:18', 'target_language' => 'pl', 'source_hash' => $second['source_hash'], 'expected_working_revision' => 1, 'title' => 'Ten sam', 'html' => '<h2>Nagłówek</h2><p>Treść 18</p>', 'idempotency_key' => 'same-event-second'], 1);
event_translation_assert(!is_wp_error($again) && 2 === $again['working_revision'], 'the same event text after an English change is a real save');
event_translation_assert($second['source_hash'] === $again['working']['source_hash'], 'the re-saved event text is bound to the new English');

echo 'Event translation service test passed (', $GLOBALS['event_translation_assertions'] ?? 0, " assertions).\n";
