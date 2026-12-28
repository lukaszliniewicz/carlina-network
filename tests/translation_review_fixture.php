<?php
/** The review intents of both translation services, against in-memory stores. */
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
function get_current_user_id(): int { return (int) ($GLOBALS['review_actor'] ?? 7); }
function user_can(int $actor, string $capability): bool { return 'manage_options' === $capability && !empty($GLOBALS['review_admins'][$actor]); }
function wp_strip_all_tags(string $value): string { return trim(strip_tags($value)); }
function wp_json_encode($value, $flags = 0) { return json_encode($value, (int) $flags); }
function wp_kses(string $value, array $allowed, array $protocols = []): string { return $value; }
function iarf_network_enabled_registry_languages(): array { return ['en', 'pl', 'de']; }
function get_option($name, $default = false) { return $GLOBALS['review_options'][$name] ?? $default; }
function get_locale() { return 'en_US'; }
if (!function_exists('update_option')) { function update_option($name, $value, $autoload = null) { $GLOBALS['review_options'][$name] = $value; return true; } }
function wp_salt(string $scheme = ''): string { return str_repeat('review-salt-', 4); }
function wp_is_serving_rest_request(): bool { return (bool) ($GLOBALS['review_person'] ?? false); }
function wp_validate_auth_cookie($cookie = '', $scheme = '') { return empty($GLOBALS['review_person']) ? 0 : (int) ($GLOBALS['review_actor'] ?? 7); }
function wp_verify_nonce($nonce, $action): bool { return 'wp_rest' === $action && 'review-nonce' === $nonce; }
function review_person(bool $person, int $actor = 7): void {
    $GLOBALS['review_person'] = $person;
    $GLOBALS['review_actor'] = $actor;
    $GLOBALS['wp_rest_auth_cookie'] = $person;
    $GLOBALS['wp_rest_application_password_uuid'] = $person ? '' : '00000000-0000-4000-8000-000000000001';
    $_SERVER['HTTP_X_WP_NONCE'] = 'review-nonce';
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['PHP_AUTH_USER']);
}
$GLOBALS['review_options'] = ['iarf_activity_translations_schema_version' => 2, 'iarf_activity_translations_enabled' => true, 'iarf_content_translations_schema_version' => 2, 'iarf_event_translations_enabled' => true];
$GLOBALS['review_admins'] = [7 => true, 9 => true];

require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/class-database-transaction-control.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-content.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-schema.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-content-translation-schema.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-event-translation-service.php';
require dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/localization/class-activity-translation-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/helpers/lms-db-installer.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-access-policy.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-access.php';
require_once dirname(__DIR__) . '/wp-content/plugins/iarf-network/inc/lms/services/class-translation-invitation-service.php';

final class Review_Service_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $heads = [];
    public array $versions = [];
    public array $events = [];
    public array $activity_rows = [];
    public array $activity_meta = [];
    public array $queue_rows = [];
    public int $queue_total = 0;
    public array $summary = [];
    public array $queue_sql = [];
    public array $runs = [];
    public array $batches = [];
    public array $suggestions = [];
    public bool $suggestions_table = true;
    public ?int $fail_store_activity_id = null;
    public bool $fail_run_page = false;
    public bool $fail_event_reads = false;
    public array $locks = [];
    public int $query_count = 0;
    public array $query_log = [];
    public ?array $next_row = null;
    public array $hooks = [];
    public bool $lms_ready = false;
    public array $lms_courses = [];
    public array $lms_syllabus = [];
    public array $lms_attachments = [];
    public array $lms_course_languages = [];
    public array $lms_localizations = [];
    public array $lms_revisions = [];
    public array $lms_invites = [];
    public array $lms_grants = [];
    public array $lms_course_staff = [];
    public array $lms_columns = [
        'wp_iarf_lms_translation_invites' => ['recipient_user_id', 'access_until'],
        'wp_iarf_lms_localizations' => ['reviewed_via'],
    ];
    public bool $in_transaction = false;
    public bool $suppressed = false;
    /* Pandrator subtitle review tables (TR-63a2), seeded by its test. */
    public array $p_bindings = [];
    public array $p_languages = [];
    public array $p_items = [];
    public array $p_cache = [];
    public array $p_versions = [];
    public array $p_outbox = [];
    public array $p_imports = [];
    public bool $pandrator_ready = true;
    public bool $pandrator_fail_outbox_insert = false;
    public bool $pandrator_fail_bindings = false;
    public array $lms_media_tracks = [];
    public array $lms_media_sources = [];
    public array $lms_library_versions = [];
    public array $last = ['sql' => '', 'args' => []];
    private array $before = [];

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

    /** Real MariaDB refuses a statement that ends a condition list with a bare keyword. */
    private function shape(string $sql): void {
        if (preg_match('/\b(?:AND|OR|WHERE)\s*(?:$|\)|ORDER\b|LIMIT\b|GROUP\b)/i', $sql)) throw new RuntimeException('Dangling SQL keyword: ' . substr($sql, -120));
    }

    public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }

    public function suppress_errors(bool $suppress = true): bool { $previous = $this->suppressed; $this->suppressed = $suppress; return $previous; }

    public function get_var(string $sql) {
        $this->query_count++; $this->query_log[] = $sql;
        $this->shape($sql);
        $this->last_error = '';
        if (str_contains($sql, '@@session.autocommit')) return '1';
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) {
            $lock_name = '';
            if (preg_match("/GET_LOCK\(\s*'([^']+)'/", $sql, $m) || preg_match("/RELEASE_LOCK\(\s*'([^']+)'/", $sql, $m)) $lock_name = $m[1];
            if (str_contains($sql, 'RELEASE_LOCK')) { unset($this->locks[$lock_name]); return '1'; }
            if ('' !== $lock_name && isset($this->locks[$lock_name])) return '0';
            if ('' !== $lock_name) $this->locks[$lock_name] = true;
            return '1';
        }
        if (str_contains($sql, 'SHOW TABLES LIKE')) {
            preg_match("/'([^']+)'/", $sql, $m);
            $table = $m[1] ?? '';
            if (str_contains($table, 'pandrator')) return $this->pandrator_ready ? $table : null;
            if (str_ends_with($table, 'iarf_translation_suggestions')) return $this->suggestions_table ? $table : null;
            $suffixes = ['iarf_lms_courses', 'iarf_lms_course_languages', 'iarf_lms_syllabus', 'iarf_lms_attachments', 'iarf_lms_translation_invites', 'iarf_lms_translation_grants', 'iarf_lms_localizations', 'iarf_lms_course_revisions', 'iarf_content_languages'];
            foreach ($suffixes as $suffix) if (str_ends_with($table, $suffix)) return $this->lms_ready ? $table : null;
            return null;
        }
        // The reviewer flag's one LMS question (IARF_LMS_Translation_Access::may_grant_access).
        if (str_starts_with($sql, 'SELECT EXISTS (SELECT 1 FROM') && str_contains($sql, 'iarf_lms_course_languages')) {
            if (!$this->lms_ready) { $this->last_error = "Table 'wp_iarf_lms_course_languages' doesn't exist"; return null; }
            $user = (int) ($this->last['args'][0] ?? 0);
            foreach ($this->lms_course_languages as $row) if ((int) $row['translator_user_id'] === $user || (int) $row['reviewer_user_id'] === $user) return '1';
            foreach ($this->lms_courses as $row) if ((int) ($row['manager_user_id'] ?? 0) === $user || (int) ($row['instructor_id'] ?? 0) === $user) return '1';
            foreach ($this->lms_course_staff as $row) if ((int) $row['user_id'] === $user && 'active' === ($row['status'] ?? '')) return '1';
            foreach ($this->lms_grants as $row) if ((int) $row['user_id'] === $user && empty($row['revoked_at'])) return '1';
            return '0';
        }
        if (str_contains($sql, 'SHOW COLUMNS FROM')) {
            preg_match('/SHOW COLUMNS FROM `([^`]+)` LIKE \'([^\']+)\'/', $sql, $m);
            return in_array($m[2] ?? '', $this->lms_columns[$m[1] ?? ''] ?? [], true) ? $m[2] : null;
        }
        if (str_contains($sql, 'SELECT course_id FROM') && str_contains($sql, 'iarf_lms_syllabus')) {
            $args = $this->last['args'];
            $id = (int) ($args[count($args) - 1] ?? 0);
            foreach ($this->lms_syllabus as $row) if ((int) $row['id'] === $id) return (string) $row['course_id'];
            return null;
        }
        if ($this->suggestion_main_query($sql) && str_contains($sql, 'COUNT(*)')) {
            $rows = $this->suggestion_rows_for($sql);
            if (str_contains($sql, 'COUNT(DISTINCT')) {
                $keys = [];
                foreach ($rows as $row) $keys[(string) ($row['source_kind'] ?? '') . '|' . (string) ($row['source_key'] ?? '')] = true;
                return (string) count($keys);
            }
            return (string) count($rows);
        }
        if (str_contains($sql, 'COUNT(*) AS n')) { $this->queue_sql[] = $sql; return str_contains($sql, '1 = 0') ? '0' : (string) $this->queue_total; }
        if (str_contains($sql, 'COUNT(*)') && null !== ($ptable = $this->pandrator_table_of($sql))) return (string) count($this->pandrator_rows($ptable, $sql));
        return null;
    }

    /* Pandrator subtitle tables: simple equality conditions over seeded rows. */
    private function pandrator_table_of(string $sql): ?string {
        foreach (['iarf_lms_pandrator_items', 'iarf_lms_pandrator_passage_cache', 'iarf_lms_pandrator_versions', 'iarf_lms_pandrator_outbox', 'iarf_lms_pandrator_imports', 'iarf_lms_pandrator_binding_languages', 'iarf_lms_pandrator_bindings'] as $table) {
            if (str_contains($sql, $table)) return $table;
        }
        return null;
    }
    private function pandrator_conditions(string $sql): array {
        $conds = [];
        if (preg_match_all("/([a-z_]+)\\s*=\\s*(?:'((?:[^'\\\\]|\\\\.)*)'|(\\d+))/", $sql, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) $conds[$match[1]] = ($match[3] ?? '') !== '' ? $match[3] : stripcslashes($match[2] ?? '');
        }
        if (preg_match_all("/([a-z_]+)\\s+IN\\s*\\(([^)]*)\\)/", $sql, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'|(\\d+)/", $match[2], $vals, PREG_SET_ORDER);
                $values = [];
                foreach ($vals as $val) $values[] = ($val[2] ?? '') !== '' ? $val[2] : stripcslashes($val[1] ?? '');
                $conds[$match[1]] = $values;
            }
        }
        if (preg_match("/([a-z_]+)\\s*IS NULL/", $sql, $m)) $conds[$m[1] . '__isnull'] = true;
        if (preg_match("/([a-z_]+)\\s*IS NOT NULL/", $sql, $m)) $conds[$m[1] . '__notnull'] = true;
        return $conds;
    }
    private function pandrator_matches(array $row, array $conds): bool {
        foreach ($conds as $column => $value) {
            if (str_ends_with($column, '__isnull')) { if (null !== ($row[substr($column, 0, -9)] ?? null)) return false; continue; }
            if (str_ends_with($column, '__notnull')) { if (null === ($row[substr($column, 0, -10)] ?? null)) return false; continue; }
            $actual = $row[$column] ?? null;
            if (is_array($value)) { if (!in_array((string) $actual, $value, true)) return false; }
            elseif ((string) $actual !== (string) $value) return false;
        }
        return true;
    }
    private function pandrator_rows(string $table, string $sql): array {
        $source = match ($table) {
            'iarf_lms_pandrator_items' => $this->p_items,
            'iarf_lms_pandrator_passage_cache' => $this->p_cache,
            'iarf_lms_pandrator_versions' => $this->p_versions,
            'iarf_lms_pandrator_outbox' => $this->p_outbox,
            'iarf_lms_pandrator_imports' => $this->p_imports,
            'iarf_lms_pandrator_binding_languages' => $this->p_languages,
            'iarf_lms_pandrator_bindings' => $this->p_bindings,
            default => [],
        };
        $rows = array_values(array_filter($source, fn($row) => $this->pandrator_matches($row, $this->pandrator_conditions($sql))));
        if (str_contains($sql, 'ORDER BY id DESC')) usort($rows, static fn($a, $b) => (int) $b['id'] <=> (int) $a['id']);
        else if (str_contains($sql, 'ORDER BY id ASC')) usort($rows, static fn($a, $b) => (int) $a['id'] <=> (int) $b['id']);
        if (preg_match('/LIMIT (\d+)(?: OFFSET (\d+))?/', $sql, $m)) $rows = array_slice($rows, (int) ($m[2] ?? 0), (int) $m[1]);
        return $rows;
    }
    private function pandrator_joined(): array {
        $out = [];
        foreach ($this->p_languages as $language) {
            foreach ($this->p_bindings as $binding) {
                if ((int) $language['binding_id'] !== (int) $binding['id']) continue;
                $out[] = [
                    'binding_id' => (int) $binding['id'], 'course_id' => (int) $binding['course_id'],
                    'entity_type' => $binding['entity_type'], 'entity_id' => (int) $binding['entity_id'],
                    'timeline_group' => $binding['timeline_group'], 'source_track_id' => (int) $binding['source_track_id'],
                    'binding_source_hash' => $binding['source_hash'], 'main_track_id' => (int) ($binding['main_track_id'] ?? 0),
                    'main_source_id' => (int) ($binding['main_source_id'] ?? 0), 'main_library_version_id' => (int) ($binding['main_library_version_id'] ?? 0),
                    'main_source_hash' => $binding['main_source_hash'] ?? '', 'bound_by' => (int) ($binding['bound_by'] ?? 0), 'pandrator_project_id' => $binding['pandrator_project_id'],
                    'translation_project_id' => $binding['translation_project_id'], 'translation_project_revision' => (int) ($binding['translation_project_revision'] ?? 0),
                    'source_content_hash' => $binding['source_content_hash'],
                    'language_row_id' => (int) $language['id'], 'language_code' => $language['language_code'],
                    'pandrator_target_language' => $language['pandrator_target_language'], 'branch_id' => $language['branch_id'],
                    'branch_session_id' => $language['branch_session_id'], 'last_import_json' => $language['last_import_json'] ?? null,
                ];
            }
        }
        return $out;
    }

    /** Whether a statement's main FROM is the suggestions table (not a queue subquery naming it). */
    private function suggestion_main_query(string $sql): bool {
        if (1 !== preg_match('/\bFROM\s+`?([A-Za-z0-9_]+)`?/i', $sql, $m)) return false;
        return str_ends_with($m[1], 'iarf_translation_suggestions');
    }

    /** One equality or IN condition parsed from a prepared fixture statement. */
    private function suggestion_conditions(string $sql): array {
        $conditions = [];
        if (preg_match_all("/(?:sg\\.)?(suggested_by|source_kind|source_key|target_language|passage_key|state|text_hash|id)\\s*=\\s*(?:'((?:[^'\\\\]|\\\\.)*)'|(\\d+))/", $sql, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) $conditions[] = [$match[1], isset($match[3]) && '' !== $match[3] ? $match[3] : ($match[2] ?? '')];
        }
        if (preg_match_all("/(?:sg\\.)?(source_kind|source_key|id)\\s+IN\\s*\\(([^)]*)\\)/", $sql, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'|(\\d+)/", $match[2], $vals, PREG_SET_ORDER);
                $values = [];
                foreach ($vals as $val) $values[] = isset($val[2]) && '' !== $val[2] ? $val[2] : ($val[1] ?? '');
                $conditions[] = [$match[1], $values];
            }
        }
        if (preg_match("/created_at\\s*>\\s*'([^']*)'/", $sql, $m)) $conditions[] = ['created_at>', $m[1]];
        return $conditions;
    }

    private function suggestion_matches(array $row, array $conditions): bool {
        foreach ($conditions as [$column, $value]) {
            if ('created_at>' === $column) { if (!((string) ($row['created_at'] ?? '') > (string) $value)) return false; continue; }
            $actual = (string) ($row[$column] ?? '');
            if (is_array($value)) { if (!in_array($actual, $value, true)) return false; }
            elseif ($actual !== (string) $value) return false;
        }
        return true;
    }

    /** The suggestions a prepared fixture statement selects: sg equalities, an OR scope group, order and limit. */
    private function suggestion_rows_for(string $sql): array {
        $rows = array_values($this->suggestions);
        $scope_parts = null;
        $head = $sql;
        $pos = strpos($sql, 'AND (');
        if (false !== $pos && str_contains($sql, ' OR ')) {
            $tail = substr($sql, $pos + 5);
            $end = strpos($tail, ' ORDER BY');
            $group = false === $end ? $tail : substr($tail, 0, $end);
            $group = trim($group);
            if (str_ends_with($group, ')')) $group = substr($group, 0, -1);
            if (str_contains($group, ' OR ')) {
                $scope_parts = explode(' OR ', $group);
                $head = substr($sql, 0, $pos);
            }
        }
        $base = $this->suggestion_conditions($head);
        $rows = array_values(array_filter($rows, function ($row) use ($base, $scope_parts) {
            if (!$this->suggestion_matches($row, $base)) return false;
            if (null === $scope_parts) return true;
            foreach ($scope_parts as $part) if ($this->suggestion_matches($row, $this->suggestion_conditions($part))) return true;
            return false;
        }));
        usort($rows, static fn($a, $b) => [(string) ($a['created_at'] ?? ''), (int) ($a['id'] ?? 0)] <=> [(string) ($b['created_at'] ?? ''), (int) ($b['id'] ?? 0)]);
        if (str_contains($sql, 'LIMIT')) {
            if (preg_match('/LIMIT (\d+)(?: OFFSET (\d+))?/', $sql, $m)) $rows = array_slice($rows, (int) ($m[2] ?? 0), (int) $m[1]);
        }
        return $rows;
    }

    public function insert(string $table, array $data): int|false {
        $this->last_error = '';
        foreach (['iarf_lms_pandrator_items' => 'p_items', 'iarf_lms_pandrator_passage_cache' => 'p_cache', 'iarf_lms_pandrator_versions' => 'p_versions', 'iarf_lms_pandrator_outbox' => 'p_outbox', 'iarf_lms_pandrator_imports' => 'p_imports', 'iarf_lms_pandrator_binding_languages' => 'p_languages', 'iarf_lms_pandrator_bindings' => 'p_bindings'] as $suffix => $prop) {
            if (str_contains($table, $suffix)) {
                if ('p_outbox' === $prop && $this->pandrator_fail_outbox_insert) { $this->last_error = 'forced outbox failure'; return false; }
                $data['id'] = (max(array_column($this->$prop, 'id') ?: [0])) + 1;
                $this->$prop[] = $data;
                $this->insert_id = $data['id'];
                return 1;
            }
        }
        if (str_contains($table, 'translation_runs')) { $this->runs[(string) $data['id']] = $data; return 1; }
        if (str_contains($table, 'translation_batches')) { $this->batches[(string) $data['id']] = $data; return 1; }
        if (str_contains($table, 'iarf_translation_suggestions')) {
            $data['id'] = (max(array_column($this->suggestions, 'id') ?: [0])) + 1;
            $this->suggestions[] = $data;
            $this->insert_id = $data['id'];
            return 1;
        }
        return 0;
    }

    public function update(string $table, array $data, array $where): int|false {
        $this->last_error = '';
        foreach (['iarf_lms_pandrator_items' => 'p_items', 'iarf_lms_pandrator_passage_cache' => 'p_cache', 'iarf_lms_pandrator_versions' => 'p_versions', 'iarf_lms_pandrator_outbox' => 'p_outbox', 'iarf_lms_pandrator_imports' => 'p_imports', 'iarf_lms_pandrator_binding_languages' => 'p_languages', 'iarf_lms_pandrator_bindings' => 'p_bindings'] as $suffix => $prop) {
            if (str_contains($table, $suffix)) {
                $count = 0;
                foreach ($this->$prop as $index => $row) {
                    $match = true;
                    foreach ($where as $column => $value) if ((string) ($row[$column] ?? '') !== (string) $value) { $match = false; break; }
                    if (!$match) continue;
                    $this->{$prop}[$index] = array_merge($row, $data);
                    $count++;
                }
                return $count;
            }
        }
        if (str_contains($table, 'iarf_translation_suggestions')) {
            foreach ($this->suggestions as $index => $row) {
                $match = true;
                foreach ($where as $key => $value) if ((string) ($row[$key] ?? '') !== (string) $value) { $match = false; break; }
                if (!$match) continue;
                $this->suggestions[$index] = array_merge($row, $data);
                return 1;
            }
            return 0;
        }
        $store = str_contains($table, 'translation_runs') ? 'runs' : (str_contains($table, 'translation_batches') ? 'batches' : null);
        if (null === $store) return 0;
        foreach ($this->$store as $id => $row) {
            $match = true;
            foreach ($where as $key => $value) if ((string) ($row[$key] ?? '') !== (string) $value) { $match = false; break; }
            if (!$match) continue;
            $this->{$store}[$id] = array_merge($row, $data);
            return 1;
        }
        return 0;
    }

    /** The run selector's state conditions over the fixture queue rows. */
    private function run_row_matches(array $row, string $sql): bool {
        $missing_frag = "( t.live_mode IS NULL AND NOT ( t.working_written_as <=> 'model' ) )";
        $digest_sql = IARF_Translation_Record::activity_digest_sql('wp_bp_activity_meta');
        $changed_frag = "( ( t.live_mode IS NOT NULL AND NOT ( t.live_source_digest <=> {$digest_sql} ) ) OR ( t.live_mode IS NULL AND t.working_source_digest IS NOT NULL AND NOT ( t.working_source_digest <=> {$digest_sql} ) ) )";
        $unchecked_frag = "( ( t.has_draft = 1 AND t.working_written_as = 'model' AND ( t.working_source_digest <=> {$digest_sql} ) ) OR ( NOT ( t.has_draft = 1 AND t.working_written_as = 'model' ) AND t.live_mode = 'model' AND v.machine_check IS NULL AND ( t.live_source_digest <=> {$digest_sql} ) ) )";
        $live_empty = !isset($row['live_mode']) || '' === (string) $row['live_mode'];
        $ok = false;
        if (str_contains($sql, $missing_frag)) $ok = $ok || ($live_empty && 'model' !== (string) ($row['working_written_as'] ?? ''));
        if (str_contains($sql, $changed_frag)) $ok = $ok || 1 === (int) ($row['source_changed_flag'] ?? 0);
        if (str_contains($sql, $unchecked_frag)) {
            $working_candidate = 1 === (int) ($row['has_draft'] ?? 0) && 'model' === (string) ($row['working_written_as'] ?? '');
            $candidate = $working_candidate || (!$working_candidate && 'model' === (string) ($row['live_mode'] ?? '') && empty($row['machine_check']));
            $ok = $ok || ($candidate && 1 !== (int) ($row['source_changed_flag'] ?? 0));
        }
        return $ok;
    }

    private function run_rows_filtered(string $sql): array {
        $args = $this->last['args'];
        $rows = $this->queue_rows;
        if (str_contains($sql, 'a.date_recorded >=')) {
            $since = (string) ($args[1] ?? '');
            $rows = array_values(array_filter($rows, static fn($row) => (string) ($row['source_date'] ?? '') >= $since));
        }
        if (str_contains($sql, 'run_counts') && str_contains($sql, "t.working_written_as <=> 'person'")) {
            $rows = array_values(array_filter($rows, static fn($row) => 'person' !== (string) ($row['working_written_as'] ?? '') && 'in_review' !== (string) ($row['working_status'] ?? '')));
        }
        return $rows;
    }

    public function get_row(string $sql, $output = null) {
        $this->query_count++; $this->query_log[] = $sql;
        $this->shape($sql);
        $this->last_error = '';
        $args = $this->last['args'];
        if ($this->suggestion_main_query($sql)) {
            $rows = $this->suggestion_rows_for($sql);
            return $rows[0] ?? null;
        }
        if (str_contains($sql, 'iarf_lms_pandrator_binding_languages') && str_contains($sql, 'JOIN')) {
            $rows = $this->pandrator_joined();
            return $rows[0] ?? null;
        }
        if (str_contains($sql, 'iarf_lms_syllabus') && preg_match('/\bWHERE id\s*=\s*(\d+)/', $sql, $m)) {
            foreach ($this->lms_syllabus as $row) if ((int) $row['id'] === (int) $m[1]) return $row;
            return null;
        }
        if (null !== ($ptable = $this->pandrator_table_of($sql))) {
            $rows = $this->pandrator_rows($ptable, $sql);
            return $rows[0] ?? null;
        }
        if (str_contains($sql, 'iarf_lms_media_tracks') && str_contains($sql, 'iarf_lms_media_sources')) {
            $rows = $this->get_results($sql, ARRAY_A);
            return is_array($rows) && [] !== $rows ? $rows[0] : null;
        }
        if (str_contains($sql, 'iarf_lms_courses')) {
            $id = (int) ($args[count($args) - 1] ?? 0);
            $row = $this->lms_courses[$id] ?? null;
            return null === $row ? null : ('ARRAY_A' === $output ? $row : (object) $row);
        }
        if (str_contains($sql, 'iarf_lms_course_languages') && str_contains($sql, 'language_code')) {
            $course_id = (int) ($args[count($args) - 2] ?? 0);
            $language = (string) ($args[count($args) - 1] ?? '');
            foreach ($this->lms_course_languages as $row) {
                if ((int) $row['course_id'] === $course_id && $row['language_code'] === $language) return 'ARRAY_A' === $output ? $row : (object) $row;
            }
            return null;
        }
        if (str_contains($sql, 'iarf_lms_localizations') && str_contains($sql, 'entity_type') && str_contains($sql, 'entity_id')) {
            if (count($args) >= 5 && is_string($args[0]) && str_contains($args[0], 'iarf_lms')) $args = array_slice($args, 1);
            $course_id = (int) ($args[0] ?? 0); $entity_type = (string) ($args[1] ?? ''); $entity_id = (int) ($args[2] ?? 0); $language = (string) ($args[3] ?? '');
            foreach ($this->lms_localizations as $row) {
                if ((int) $row['course_id'] === $course_id && $row['entity_type'] === $entity_type && (int) $row['entity_id'] === $entity_id && $row['language_code'] === $language) return 'ARRAY_A' === $output ? $row : (object) $row;
            }
            return null;
        }
        if (str_contains($sql, 'iarf_translation_runs') && str_contains($sql, 'start_key')) {
            foreach ($this->runs as $row) if ((int) $row['actor_id'] === (int) $args[1] && (string) $row['resource_key'] === (string) $args[2] && (string) $row['start_key'] === (string) $args[3]) return $row;
            return null;
        }
        if (str_contains($sql, 'iarf_translation_runs') && str_contains($sql, 'FOR UPDATE') && !str_contains($sql, 'actor_id')) {
            foreach ($this->runs as $row) if ((string) $row['id'] === (string) $args[1]) return $row;
            return null;
        }
        if (str_contains($sql, 'iarf_translation_runs')) {
            foreach ($this->runs as $row) if ((string) $row['id'] === (string) $args[1] && (int) $row['actor_id'] === (int) $args[2] && (string) $row['resource_key'] === (string) $args[3]) return $row;
            return null;
        }
        if (str_contains($sql, 'iarf_translation_batches')) {
            foreach ($this->batches as $row) if ((string) $row['id'] === (string) $args[1] && (string) $row['run_id'] === (string) $args[2]) return $row;
            return null;
        }
        if (str_contains($sql, 'run_counts')) {
            $rows = $this->run_rows_filtered($sql);
            $counts = [];
            if (str_contains($sql, 'AS run_missing')) $counts['run_missing'] = (string) count(array_filter($rows, fn($row) => $this->run_row_matches($row, "( t.live_mode IS NULL AND NOT ( t.working_written_as <=> 'model' ) )")));
            if (str_contains($sql, 'AS run_source_changed')) $counts['run_source_changed'] = (string) count(array_filter($rows, static fn($row) => 1 === (int) ($row['source_changed_flag'] ?? 0)));
            if (str_contains($sql, 'AS run_unchecked')) $counts['run_unchecked'] = (string) count(array_filter($rows, fn($row) => $this->run_row_matches($row, "( ( t.has_draft = 1 AND t.working_written_as = 'model' AND ( t.working_source_digest <=> " . IARF_Translation_Record::activity_digest_sql('wp_bp_activity_meta') . " ) ) OR ( NOT ( t.has_draft = 1 AND t.working_written_as = 'model' ) AND t.live_mode = 'model' AND v.machine_check IS NULL AND ( t.live_source_digest <=> " . IARF_Translation_Record::activity_digest_sql('wp_bp_activity_meta') . " ) ) )")));
            if (str_contains($sql, 'AS run_total')) $counts['run_total'] = (string) count(array_filter($rows, fn($row) => $this->run_row_matches($row, $sql)));
            return $counts;
        }
        if (str_contains($sql, 'SHOW ERRORS')) return ['Code' => 1305];
        if (str_contains($sql, 'sort_title >') && null !== $this->next_row) return $this->next_row;
        if (str_contains($sql, 'state_json') && str_contains($sql, ' FROM ')) {
            $is_event = str_contains($sql, "source_kind='cal_event'");
            $key = $is_event ? (string) $args[1] : (int) $args[1];
            $language = (string) $args[2];
            foreach ($this->heads as $head) {
                if ($is_event ? ($head['source_kind'] ?? '') !== 'cal_event' : isset($head['source_kind'])) continue;
                $identity = $is_event ? (string) $head['source_key'] : (int) $head['activity_id'];
                if ($identity === $key && $head['target_language'] === $language) return $head;
            }
            return null;
        }
        if (str_contains($sql, 'SUM( CASE')) return $this->summary;
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`') && str_contains($sql, 'WHERE id=%d')) return $this->events[(int) ($args[1] ?? 0)] ?? null;
        if (str_contains($sql, 'FROM `wp_iarf_translation_versions`')) {
            if (str_contains($sql, 'written_by IS NOT NULL')) {
                [, $kind, $key, $language] = $args;
                $rows = $this->person_versions($kind, $key, $language);
                usort($rows, static fn($a, $b) => $b['id'] <=> $a['id']);
                return $rows[0] ?? null;
            }
            if (str_contains($sql, 'replaced_at IS NULL')) {
                [, $kind, $key, $language] = $args;
                $rows = array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language && null === $row['replaced_at']));
                usort($rows, static fn($a, $b) => $b['id'] <=> $a['id']);
                return $rows[0] ?? null;
            }
            [, $id, $kind, $key, $language] = $args;
            foreach ($this->versions as $row) if ((int) $row['id'] === (int) $id && $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language) return $row;
            return null;
        }
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`')) {
            $id = (int) ($args[1] ?? 0);
            return $this->events[$id] ?? null;
        }
        return null;
    }

    /** Project fixture event rows to the columns the SELECT names, as MySQL would. */
    private function project_event_rows(string $sql, array $rows): array {
        if (!preg_match('/^\s*SELECT (.*?) FROM /s', $sql, $match)) return $rows;
        $tokens = [];
        $current = '';
        $depth = 0;
        foreach (str_split($match[1]) as $char) {
            if ('(' === $char) ++$depth;
            if (')' === $char) --$depth;
            if (',' === $char && 0 === $depth) { $tokens[] = trim($current); $current = ''; continue; }
            $current .= $char;
        }
        $tokens[] = trim($current);
        $columns = [];
        foreach ($tokens as $token) {
            if (preg_match('/SHA2\(.*\)\s+AS\s+source_digest$/s', $token)) { $columns['source_digest'] = 'digest'; continue; }
            if (preg_match('/^(?:e\.)?([a-z_]+)$/', $token, $name)) $columns[$name[1]] = $name[1];
        }
        $out = [];
        foreach ($rows as $row) {
            $projected = [];
            foreach ($columns as $name => $kind) {
                if ('digest' === $kind) {
                    $projected['source_digest'] = hash('sha256', (string) ($row['title'] ?? '') . "\n" . (string) ($row['description'] ?? ''));
                } elseif (array_key_exists($name, $row)) {
                    $projected[$name] = $row[$name];
                }
            }
            $out[] = $projected;
        }
        return $out;
    }

    /** LMS table reads for the course/session provider kinds, by seeded rows. */
    public function lms_select(string $sql, array $args): ?array {
        if (!$this->lms_ready) return null;
        $ids_from_in = static function (string $sql): array {
            if (!preg_match('/IN \(([^)]+)\)/', $sql, $m)) return [];
            return array_map('intval', explode(',', $m[1]));
        };
        if (str_contains($sql, 'iarf_lms_translation_grants')) {
            // Invitation readers join grants to invites and course languages.
            $course_id = null; $language = null; $user_id = null;
            if (preg_match('/g\.course_id = (\d+)/', $sql, $m)) $course_id = (int) $m[1];
            if (preg_match("/g\.language_code = '([^']*)'/", $sql, $m)) $language = $m[1];
            if (preg_match('/g\.user_id = (\d+)/', $sql, $m)) $user_id = (int) $m[1];
            $out = [];
            foreach ($this->lms_grants as $grant) {
                $invite = $this->lms_invites[(int) $grant['invite_id']] ?? null;
                if (null === $invite) continue;
                if (null !== $course_id && (int) $grant['course_id'] !== $course_id) continue;
                if (null !== $language && $grant['language_code'] !== $language) continue;
                if (null !== $user_id && (int) $grant['user_id'] !== $user_id) continue;
                if (!empty($grant['revoked_at']) || !empty($invite['revoked_at'])) continue;
                if ('claimed' !== ($invite['status'] ?? '')) continue;
                $target = false;
                foreach ($this->lms_course_languages as $row) {
                    if ((int) $row['course_id'] === (int) $grant['course_id'] && $row['language_code'] === $grant['language_code']) { $target = true; break; }
                }
                if (!$target) continue;
                $out[] = array_merge($grant, ['access_until' => $invite['access_until'] ?? null]);
            }
            return $out;
        }
        if (str_contains($sql, 'SELECT DISTINCT c.id FROM') && str_contains($sql, 'iarf_lms_course_languages')) {
            $out = [];
            foreach ($this->lms_courses as $id => $course) {
                foreach ($this->lms_course_languages as $row) {
                    if ((int) $row['course_id'] !== (int) $id) continue;
                    $primary = strtolower((string) strtok(str_replace('_', '-', $row['language_code']), '-'));
                    // The prepared language is the last quoted string argument.
                    $quoted = [];
                    preg_match_all("/'([^']*)'/", $sql, $mm);
                    $wanted = $mm[1];
                    $hit = false;
                    foreach ($wanted as $candidate) {
                        if ($row['language_code'] === $candidate || $primary === rtrim($candidate, '-%')) $hit = true;
                    }
                    if ($hit) { $out[] = ['id' => (int) $id]; break; }
                }
            }
            return $out;
        }
        if (str_contains($sql, 'iarf_lms_courses')) {
            if (str_contains($sql, 'WHERE id IN')) {
                $ids = $ids_from_in($sql);
                $out = [];
                foreach ($ids as $id) if (isset($this->lms_courses[$id])) $out[] = $this->lms_courses[$id];
                return $out;
            }
            return [];
        }
        if (str_contains($sql, 'iarf_lms_syllabus')) {
            $ids = str_contains($sql, 'IN (') ? $ids_from_in($sql) : [];
            $course_id = (int) ($args[count($args) - 1] ?? 0);
            return array_values(array_filter($this->lms_syllabus, static fn($row) => [] !== $ids ? in_array((int) $row['course_id'], $ids, true) : (int) $row['course_id'] === $course_id));
        }
        if (str_contains($sql, 'iarf_lms_attachments')) {
            $course_id = null;
            if (preg_match('/course_id = (\d+)/', $sql, $m)) $course_id = (int) $m[1];
            return array_values(array_filter($this->lms_attachments, static fn($row) => null === $course_id || (int) $row['course_id'] === $course_id));
        }
        if (str_contains($sql, 'iarf_lms_localizations')) {
            $ids = $ids_from_in($sql);
            $language = '';
            if (preg_match("/language_code = '([^']*)'/", $sql, $m)) $language = $m[1];
            return array_values(array_filter($this->lms_localizations, static fn($row) => ('' === $language || $row['language_code'] === $language) && ([] === $ids || in_array((int) $row['course_id'], $ids, true))));
        }
        if (str_contains($sql, 'iarf_lms_course_revisions')) {
            $ids = $ids_from_in($sql);
            return array_values(array_filter($this->lms_revisions, static fn($row) => in_array((int) $row['id'], $ids, true)));
        }
        if (str_contains($sql, 'iarf_lms_course_languages')) {
            $course_id = null;
            if (preg_match('/course_id = (\d+)/', $sql, $m)) $course_id = (int) $m[1];
            if (null !== $course_id) return array_values(array_filter($this->lms_course_languages, static fn($row) => (int) $row['course_id'] === $course_id));
            return $this->lms_course_languages;
        }
        return null;
    }

    public function get_col(string $sql): array {
        $this->query_count++; $this->query_log[] = $sql;
        $this->last_error = '';
        if (!$this->lms_ready) return [];
        $args = $this->last['args'];
        if (str_contains($sql, 'iarf_lms_translation_grants')) {
            $rows = $this->lms_select($sql, $args) ?? [];
            if (str_contains($sql, 'capabilities_json')) return array_map(static fn($row) => $row['capabilities_json'], $rows);
            return array_map(static fn($row) => (string) $row['course_id'], $rows);
        }
        if (str_contains($sql, 'SELECT DISTINCT course_id FROM') && str_contains($sql, 'iarf_lms_course_languages')) {
            $translator = null; $reviewer = null;
            if (preg_match('/translator_user_id = (\d+)/', $sql, $m)) $translator = (int) $m[1];
            if (preg_match('/reviewer_user_id = (\d+)/', $sql, $m)) $reviewer = (int) $m[1];
            $out = [];
            foreach ($this->lms_course_languages as $row) {
                if (null !== $translator && (int) $row['translator_user_id'] === $translator) $out[] = (int) $row['course_id'];
                if (null !== $reviewer && (int) $row['reviewer_user_id'] === $reviewer) $out[] = (int) $row['course_id'];
            }
            return array_map('strval', array_values(array_unique($out)));
        }
        if (str_contains($sql, 'SELECT DISTINCT language_code FROM') && str_contains($sql, 'iarf_lms_course_languages')) {
            $out = [];
            foreach ($this->lms_course_languages as $row) $out[] = $row['language_code'];
            return array_values(array_unique($out));
        }
        if (str_contains($sql, 'SELECT language_code FROM') && str_contains($sql, 'iarf_lms_course_languages')) {
            $course_id = null;
            if (preg_match('/course_id = (\d+)/', $sql, $m)) $course_id = (int) $m[1];
            $out = [];
            foreach ($this->lms_course_languages as $row) if (null === $course_id || (int) $row['course_id'] === $course_id) $out[] = $row['language_code'];
            return $out;
        }
        if (str_contains($sql, 'FROM wp_iarf_lms_courses') && str_contains($sql, 'manager_user_id')) {
            $manager = null; $instructor = null;
            if (preg_match('/manager_user_id = (\d+)/', $sql, $m)) $manager = (int) $m[1];
            if (preg_match('/instructor_id = (\d+)/', $sql, $m)) $instructor = (int) $m[1];
            $out = [];
            foreach ($this->lms_courses as $row) {
                if ((int) ($row['manager_user_id'] ?? 0) === $manager || (int) ($row['instructor_id'] ?? 0) === $instructor) $out[] = (string) $row['id'];
            }
            return $out;
        }
        return [];
    }

    /** Ids of runs last saved before the cutoff whose stored state names the check pass, oldest first. */
    private function idle_run_rows(string $sql): array {
        preg_match("/updated_at < '([^']+)'/", $sql, $cutoff);
        preg_match("/state_json LIKE '([^']+)'/", $sql, $pattern);
        $needle = str_replace('%', '', $pattern[1] ?? '');
        $rows = [];
        foreach ($this->runs as $id => $run) {
            if ((string) $run['updated_at'] < ($cutoff[1] ?? '') && str_contains((string) $run['state_json'], $needle)) $rows[] = ['id' => $id, 'updated_at' => $run['updated_at']];
        }
        usort($rows, static fn($a, $b) => [$a['updated_at'], $a['id']] <=> [$b['updated_at'], $b['id']]);
        return array_slice($rows, 0, 100);
    }
    public function get_results(string $sql, $output = null): array|false {
        $this->query_count++; $this->query_log[] = $sql;
        if (str_contains($sql, 'iarf_lms_pandrator_binding_languages') && str_contains($sql, 'JOIN')) {
            if ($this->pandrator_fail_bindings) { $this->last_error = 'injected binding read failure'; return false; }
            return $this->pandrator_joined();
        }
        if (str_contains($sql, 'iarf_translation_runs') && str_contains($sql, 'updated_at <')) return $this->idle_run_rows($sql);
        if (str_contains($sql, 'iarf_lms_media_tracks') && str_contains($sql, 'iarf_lms_media_sources')) {
            $conds = $this->pandrator_conditions($sql);
            $tracks = array_values(array_filter($this->lms_media_tracks, function ($track) use ($conds) {
                foreach (['course_id', 'entity_type', 'entity_id', 'timeline_group', 'role', 'language_code'] as $field) {
                    if (isset($conds[$field]) && (string) ($track[$field] ?? '') !== (string) $conds[$field]) return false;
                }
                if (isset($conds['track_id']) && (int) $track['id'] !== (int) $conds['track_id']) return false;
                return true;
            }));
            $track_by_id = [];
            foreach ($tracks as $track) $track_by_id[(int) $track['id']] = $track;
            $track_ids = array_map(static fn($track) => (int) $track['id'], $tracks);
            $sources = array_values(array_filter($this->lms_media_sources, static fn($source) => in_array((int) $source['track_id'], $track_ids, true) && ($source['readiness_status'] ?? '') === 'ready'));
            usort($sources, static fn($a, $b) => ((int) ($b['is_default'] ?? 0) <=> (int) ($a['is_default'] ?? 0)) ?: ((int) $a['id'] <=> (int) $b['id']));
            $out = [];
            foreach ($sources as $source) {
                $version = $this->lms_library_versions[(int) ($source['library_version_id'] ?? 0)] ?? [];
                $track = $track_by_id[(int) ($source['track_id'] ?? 0)] ?? [];
                $out[] = $source + [
                    'source_id' => (int) ($source['id'] ?? 0),
                    'file_type' => $version['file_type'] ?? '', 'version_role' => $version['version_role'] ?? '', 'original_filename' => $version['original_filename'] ?? '',
                    'version_hash' => (string) ($version['source_hash'] ?? ''), 'projected_hash' => (string) ($source['source_hash'] ?? ''),
                    'source_hash' => (string) ($version['source_hash'] ?? ($source['source_hash'] ?? '')),
                    'version_language_code' => (string) ($version['language_code'] ?? ''), 'version_timeline_group' => (string) ($version['timeline_group'] ?? ''),
                    'version_readiness_status' => (string) ($version['readiness_status'] ?? ''), 'version_source_type' => (string) ($version['source_type'] ?? ''),
                    'track_language_code' => (string) ($track['language_code'] ?? ''), 'track_timeline_group' => (string) ($track['timeline_group'] ?? ''),
                    'track_role' => (string) ($track['role'] ?? ''), 'track_readiness_status' => (string) ($track['readiness_status'] ?? ''),
                    'track_course_id' => (int) ($track['course_id'] ?? 0), 'track_entity_type' => (string) ($track['entity_type'] ?? ''),
                    'track_entity_id' => (int) ($track['entity_id'] ?? 0), 'track_is_default' => (int) ($track['is_default'] ?? 0),
                ];
            }
            return $out;
        }
        if (null !== ($ptable = $this->pandrator_table_of($sql))) return $this->pandrator_rows($ptable, $sql);
        if ($this->fail_event_reads && str_contains($sql, 'FROM `wp_iarf_cal_events`')) { $this->last_error = 'injected event read failure'; return false; }
        $this->shape($sql);
        $this->last_error = '';
        $args = $this->last['args'];
        $lms = $this->lms_select($sql, $args);
        if (null !== $lms) return $lms;
        if ($this->suggestion_main_query($sql)) {
            $rows = $this->suggestion_rows_for($sql);
            if (str_contains($sql, 'GROUP BY')) {
                $grouped = [];
                foreach ($rows as $row) {
                    $key = (string) ($row['source_key'] ?? '');
                    $grouped[$key] = ['source_key' => $key, 'n' => (int) ($grouped[$key]['n'] ?? 0) + 1];
                }
                return array_values($grouped);
            }
            return $rows;
        }
        if (str_contains($sql, 'run_page')) {
            $this->queue_sql[] = $sql;
            if ($this->fail_run_page) { $this->last_error = 'injected page failure'; return false; }
            $args = $this->last['args'];
            $rows = $this->run_rows_filtered($sql);
            $rows = array_values(array_filter($rows, fn($row) => $this->run_row_matches($row, $sql)));
            if (str_contains($sql, 'a.id >')) {
                $after = (int) ($args[count($args) - 2] ?? 0);
                $rows = array_values(array_filter($rows, static fn($row) => (int) ($row['item_id'] ?? 0) > $after));
            }
            usort($rows, static fn($a, $b) => ((int) ($a['item_id'] ?? 0)) <=> ((int) ($b['item_id'] ?? 0)));
            $limit = (int) ($args[count($args) - 1] ?? 0);
            return $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
        }
        if (str_starts_with(ltrim($sql), 'SELECT * FROM (') || str_contains($sql, 'a.id AS item_id')) { $this->queue_sql[] = $sql; return $this->queue_rows; }
        if (str_contains($sql, 'FROM `wp_bp_activity` a LEFT JOIN')) {
            $ids = array_values(array_filter($args, 'is_int'));
            $rows = array_values(array_filter($this->activity_rows, static fn($row) => in_array((int) $row['id'], $ids, true)));
            // The real query also returns root and parent rows via subqueries.
            $seen = [];
            foreach ($rows as $row) $seen[(int) $row['id']] = true;
            for ($level = 0; $level < 3; $level++) {
                $extra = [];
                foreach ($rows as $row) {
                    foreach (['item_id', 'secondary_item_id'] as $ref) {
                        $ref_id = (int) ($row[$ref] ?? 0);
                        if ($ref_id > 0 && !isset($seen[$ref_id]) && isset($this->activity_rows[$ref_id])) { $extra[] = $this->activity_rows[$ref_id]; $seen[$ref_id] = true; }
                    }
                }
                if ([] === $extra) break;
                $rows = array_merge($rows, $extra);
            }
            usort($rows, static fn($a, $b) => ((int) $a['id']) <=> ((int) $b['id']));
            return $rows;
        }
        if (str_contains($sql, 'FROM `wp_bp_activity_meta`')) {
            $ids = array_values(array_filter($args, 'is_int'));
            return array_values(array_filter($this->activity_meta, static fn($row) => in_array((int) $row['activity_id'], $ids, true)));
        }
        if (str_contains($sql, 'iarf_translation_versions') && str_contains($sql, 'source_key IN')) {
            $args = $this->last['args'];
            $kind = str_contains($sql, "'cal_event'") ? 'cal_event' : 'activity';
            $target = (string) ($args[1] ?? '');
            $keys = array_map('strval', array_slice($args, 2));
            $rows = [];
            foreach ($this->versions as $version) {
                if ($version['source_kind'] !== $kind || $version['target_language'] !== $target) continue;
                if (!in_array((string) $version['source_key'], $keys, true)) continue;
                if (str_contains($sql, 'replaced_at IS NULL') && null !== $version['replaced_at']) continue;
                if (str_contains($sql, 'written_by IS NOT NULL') && null === $version['written_by'] && null === $version['accepted_by']) continue;
                $rows[] = $version;
            }
            return $rows;
        }
        if (str_contains($sql, 'FROM `wp_iarf_translation_versions`') && str_contains($sql, 'WHERE id IN (')) {
            $ids = array_values(array_filter($args, 'is_int'));
            return array_values(array_filter($this->versions, static fn($row) => in_array((int) $row['id'], $ids, true)));
        }
        if (str_contains($sql, 'FROM `wp_iarf_content_translations`') && !str_contains($sql, 'state_json')) {
            $keys = array_values(array_filter($args, 'is_string'));
            $language = array_pop($keys);
            $wanted = array_flip($keys);
            $rows = [];
            foreach ($this->heads as $head) {
                if (($head['source_kind'] ?? '') !== 'cal_event' || ($head['target_language'] ?? '') !== $language) continue;
                if (!isset($wanted[(string) $head['source_key']])) continue;
                $rows[] = $head;
            }
            return $rows;
        }
        if (str_contains($sql, 'FROM `wp_iarf_translation_versions`') && str_contains($sql, 'ORDER BY id DESC LIMIT 50')) {
            $kind = (string) ($args[1] ?? '');
            $key = (string) ($args[2] ?? '');
            $language = (string) ($args[3] ?? '');
            $rows = array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language));
            usort($rows, static fn($a, $b) => $b['id'] <=> $a['id']);
            return $rows;
        }
        if (str_contains($sql, 'information_schema.TABLES')) {
            $rows = [];
            foreach ($args as $table) if (is_string($table)) $rows[] = ['table_name' => $table, 'table_engine' => 'InnoDB'];
            return $rows;
        }
        if (str_contains($sql, 'state_json') && str_contains($sql, ' FROM ')) {
            $is_event = str_contains($sql, "source_kind='cal_event'");
            $keys = array_filter($args, static fn($value) => !is_string($value) || !str_contains((string) $value, 'iarf_'));
            $language = null;
            if (str_contains($sql, 'target_language=')) $language = (string) array_pop($keys);
            $rows = [];
            foreach ($this->heads as $head) {
                if ($is_event ? 'cal_event' !== ($head['source_kind'] ?? '') : 'cal_event' === ($head['source_kind'] ?? '')) continue;
                if (!in_array((string) ($is_event ? $head['source_key'] : $head['activity_id']), array_map('strval', $keys), true)) continue;
                if (null !== $language && $head['target_language'] !== $language) continue;
                $rows[] = $head;
            }
            return $rows;
        }
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`') && str_contains($sql, 'AS source_digest')) {
            $rows = array_values(array_filter($this->events, static fn($row) => 'approved' === ($row['status'] ?? '') && in_array(($row['event_type'] ?? ''), ['single', 'parent'], true) && '' === (string) ($row['allowed_users'] ?? '') && 0 === (int) ($row['working_group_id'] ?? 0) && '' === (string) ($row['source_type'] ?? '') && '' !== (string) ($row['slug'] ?? '')));
            usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
            // The provider occurrence of a series is its earliest approved occurrence.
            $providers = [];
            $kept = [];
            foreach ($this->events as $candidate) {
                $recurrence = (string) ($candidate['recurrence_id'] ?? '');
                if ('' === $recurrence || 'approved' !== ($candidate['status'] ?? '')) continue;
                if (!isset($providers[$recurrence])) $providers[$recurrence] = (int) $candidate['id'];
            }
            foreach ($rows as $row) {
                $recurrence = (string) ($row['recurrence_id'] ?? '');
                if ('' !== $recurrence && ($providers[$recurrence] ?? 0) !== (int) $row['id']) continue;
                $kept[] = $row;
            }
            return $this->project_event_rows($sql, $kept);
        }
        if (str_contains($sql, 'FROM `wp_iarf_cal_events`')) {
            if (str_contains($sql, 'recurrence_id =')) {
                $recurrence = (string) ($args[1] ?? '');
                $rows = array_values(array_filter($this->events, static fn($row) => (string) ($row['recurrence_id'] ?? '') === $recurrence));
                usort($rows, static fn($a, $b) => [$a['start_date'], $a['id']] <=> [$b['start_date'], $b['id']]);
                return $this->project_event_rows($sql, $rows);
            }
            $ids = array_values(array_filter($args, 'is_int'));
            $rows = [];
            foreach ($ids as $id) if (isset($this->events[$id])) $rows[] = $this->events[$id];
            usort($rows, static fn($a, $b) => $a['id'] <=> $b['id']);
            return $this->project_event_rows($sql, $rows);
        }
        return [];
    }

    public function query(string $sql) {
        $this->query_count++; $this->query_log[] = $sql;
        $this->shape($sql);
        $this->last_error = '';
        $statement = strtoupper(trim($sql));
        if (str_starts_with($statement, 'SAVEPOINT ')) return 0;
        if (str_starts_with($statement, 'RELEASE SAVEPOINT ')) {
            if (!$this->in_transaction) { $this->last_error = 'SAVEPOINT does not exist'; return false; }
            return 0;
        }
        if ('START TRANSACTION' === $statement) { $this->in_transaction = true; $this->before = [$this->heads, $this->versions]; return 0; }
        if (str_starts_with($statement, 'COMMIT') || str_starts_with($statement, 'ROLLBACK')) {
            $this->in_transaction = false;
            if (str_starts_with($statement, 'ROLLBACK')) [$this->heads, $this->versions] = $this->before;
            return 0;
        }
        if (str_contains($sql, 'iarf_lms_pandrator_imports') && str_contains($sql, "'running'")) {
            preg_match_all("/'(\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2})'/", $sql, $times);
            $now = $times[1][0] ?? null;
            $cutoff = end($times[1]);
            $count = 0;
            foreach ($this->p_imports as $index => $row) {
                if (($row['state'] ?? '') === 'running' && (string) ($row['updated_at'] ?? '') <= $cutoff) {
                    $this->p_imports[$index]['state'] = 'waiting';
                    if (null !== $now) $this->p_imports[$index]['updated_at'] = $now;
                    $count++;
                }
            }
            $this->last_error = '';
            return $count;
        }
        if (str_contains($sql, 'iarf_lms_pandrator_outbox') && str_contains($sql, "'sending'")) {
            preg_match_all("/'(\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2})'/", $sql, $times);
            $cutoff = end($times[1]);
            $count = 0;
            foreach ($this->p_outbox as $index => $row) {
                if (($row['state'] ?? '') === 'sending' && (string) ($row['sent_at'] ?? '') < $cutoff) { $this->p_outbox[$index]['state'] = 'waiting'; $count++; }
            }
            $this->last_error = '';
            return $count;
        }
        if (str_starts_with($statement, 'UPDATE') && str_contains($sql, 'iarf_translation_versions') && !str_contains($sql, 'replaced_at')) {
            $args = $this->last['args'];
            $id = (int) $args[ count($args) - 1 ];
            $values = array_slice($args, 1, count($args) - 2);
            foreach ($this->versions as &$version) {
                if ((int) $version['id'] !== $id) continue;
                foreach (['accepted_by', 'accepted_at', 'accepted_via', 'machine_check', 'worker'] as $column) {
                    if (str_contains($sql, $column . '=') && [] !== $values) {
                        $value = array_shift($values);
                        $version[$column] = 'machine_check' === $column && is_string($value) ? json_decode($value, true) : $value;
                    }
                }
            }
            unset($version);
            return 1;
        }
        if (str_starts_with($statement, 'UPDATE') && str_contains($sql, 'replaced_at')) {
            [, $at, $kind, $key, $language] = $this->last['args'];
            $closed = 0;
            foreach ($this->versions as &$version) {
                if ($version['source_kind'] === $kind && $version['source_key'] === $key && $version['target_language'] === $language && null === $version['replaced_at']) { $version['replaced_at'] = $at; ++$closed; }
            }
            unset($version);
            return $closed;
        }
        if (str_contains($sql, 'iarf_translation_versions') && str_starts_with($statement, 'INSERT')) {
            $this->versions[] = $this->version_row($sql);
            $this->insert_id = max(array_column($this->versions, 'id') ?: [0]);
            return 1;
        }
        if (str_starts_with($statement, 'INSERT INTO')) {
            $args = $this->last['args'];
            $is_event = str_contains($sql, "'cal_event'");
            if (!$is_event && null !== $this->fail_store_activity_id && (int) $args[1] === $this->fail_store_activity_id) { $this->last_error = 'injected store failure'; return false; }
            $decoded = json_decode((string) $args[5], true, 64, JSON_THROW_ON_ERROR);
            $key = $is_event ? (string) $args[1] : (int) $args[1];
            $language = (string) $args[2];
            $head = $is_event
                ? ['source_kind' => 'cal_event', 'source_key' => $key, 'target_language' => $language, 'working_revision' => (int) $args[3], 'published_revision' => (int) $args[4]]
                : ['activity_id' => $key, 'target_language' => $language, 'working_revision' => (int) $args[3], 'active_revision' => (int) $args[4]];
            $head['state_json'] = (string) $args[5];
            $head['updated_at'] = (string) $args[6];
            $head = array_merge($head, IARF_Translation_Record::columns($is_event ? 'cal_event' : 'activity', ['state' => $decoded]));
            $this->heads[$is_event ? $key . '|' . $language : $key . ':' . $language] = $head;
            return 1;
        }
        return 0;
    }

    /** @return list<array<string,mixed>> */
    private function person_versions(string $kind, string $key, string $language): array {
        return array_values(array_filter($this->versions, static fn($row) => $row['source_kind'] === $kind && $row['source_key'] === $key && $row['target_language'] === $language && (null !== $row['written_by'] || null !== $row['accepted_by'])));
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
        $row['machine_check'] = is_string($row['machine_check']) ? json_decode($row['machine_check'], true) : $row['machine_check'];
        return $row;
    }

    private function version_value(string $token) {
        if ('NULL' === $token) return null;
        if (preg_match('/^-?\d+$/', $token)) return (int) $token;
        if (str_starts_with($token, "'") && str_ends_with($token, "'")) return stripcslashes(substr($token, 1, -1));
        return $token;
    }
}

final class Review_Activity_Source {
    public string $body = '<p>Hello</p>';
    public ?string $title = null;
    public bool $denied = false;
    public function with_locks(array $ids, callable $callback) { return $callback(); }
    public function transactional_tables(): array { return ['wp_bp_activity', 'wp_bp_activity_meta', 'wp_bp_groups']; }
    public function snapshot(int $id, string $language, int $actor, bool $locked = false) {
        if ($this->denied) return new WP_Error('translation_source_unavailable', 'Denied', ['status' => 404]);
        $snapshot = ['activity_id' => $id, 'source_language' => 'en', 'source_html' => $this->body, 'source_hash' => hash('sha256', $this->body), 'binding' => ['type' => 'activity_update', 'root_id' => $id], 'binding_hash' => hash('sha256', 'binding'), 'context' => [], 'context_hash' => hash('sha256', 'context')];
        if (null !== $this->title && '' !== $this->title) {
            $snapshot['title'] = $this->title;
            $snapshot['title_source_hash'] = IARF_Translation_Record::fingerprint('plain', $this->title);
        }
        return $snapshot;
    }
    public function snapshots_with_errors(array $ids, string $language, int $actor, bool $locked = false): array|WP_Error {
        $units = []; $errors = [];
        foreach ($ids as $id) {
            $unit = $this->snapshot((int) $id, $language, $actor, $locked);
            if (is_wp_error($unit)) $errors[$id] = ['code' => $unit->get_error_code(), 'status' => $unit->get_error_data()['status']];
            else $units[$id] = $unit;
        }
        return ['units' => $units, 'errors' => $errors];
    }
}


/* WordPress doubles the review routes and provider need. */
function apply_filters($hook, $value, ...$args) { return $GLOBALS['review_filters'][$hook] ?? $value; }
function add_action($hook, $callback, $priority = 10, $accepted = 1): void {}
function add_filter($hook, $callback, $priority = 10, $accepted = 1): void {}
function do_action($hook, ...$args): void { $GLOBALS['review_hooks'][] = [$hook, $args]; }
function register_rest_route($namespace, $path, $args = []): void { $GLOBALS['review_routes'][$namespace . $path] = $args; }
if (!function_exists('rest_ensure_response')) { function rest_ensure_response($value) { return $value; } }
if (!function_exists('wp_unslash')) { function wp_unslash($value) { return is_array($value) ? array_map('wp_unslash', $value) : stripslashes((string) $value); } }
function is_user_logged_in(): bool { return (int) get_current_user_id() > 0; }
function current_user_can($capability): bool { return user_can((int) get_current_user_id(), (string) $capability); }
function home_url($path = '/'): string { return 'https://example.test' . (str_starts_with((string) $path, '/') ? $path : '/' . $path); }
function bp_activity_get_permalink($id, $activity = null): string { return 'https://example.test/activity/p/' . (int) $id . '/'; }
function iarf_user_can_view_activity($activity, $user_id = null): bool {
    if (0 === (int) $user_id && isset($GLOBALS['review_anon_viewable'])) return (bool) $GLOBALS['review_anon_viewable'];
    return $GLOBALS['review_viewable'] ?? true;
}
function wp_cache_set($key, $value, $group = '', $expire = 0) { return true; }
function get_userdata($id) { return (object) ['ID' => (int) $id, 'display_name' => 'User ' . (int) $id, 'user_login' => 'user' . (int) $id, 'user_email' => 'user' . (int) $id . '@example.test', 'spam' => 0, 'deleted' => 0, 'user_status' => 0]; }
function buddypress() {
    return (object) [
        'activity' => (object) ['table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta'],
        'groups' => (object) ['table_name' => 'wp_bp_groups'],
    ];
}
function iarf_network_public_content_languages(): array { return $GLOBALS['review_served_languages'] ?? ['pl', 'de']; }
function get_users(array $args = []): array {
    $users = [];
    foreach ((array) ($args['include'] ?? []) as $id) {
        if (!empty($GLOBALS['review_deleted_users'][(int) $id])) continue;
        $users[] = (object) ['ID' => (int) $id, 'display_name' => 'User ' . (int) $id];
    }
    return $users;
}
function get_user_meta($user_id, $key = '', $single = false) { return $GLOBALS['review_meta'][(int) $user_id][$key] ?? ''; }
function update_user_meta($user_id, $key, $value) { $GLOBALS['review_meta'][(int) $user_id][$key] = $value; return true; }
function wp_cache_delete($key, $group = '') { return true; }
function wp_slash($value) { return $value; }
function rest_url($path = ''): string { return 'https://example.test/wp-json/' . ltrim((string) $path, '/'); }

final class WP_REST_Request {
    private array $defaults = [];
    public function __construct(private string $method, private string $route, private array $params = [], private $body = null) {}
    public function get_route() { return $this->route; }
    public function get_method() { return $this->method; }
    public function set_default_params(array $params) { $this->defaults = $params; }
    public function get_params() { return array_merge($this->defaults, $this->params); }
    public function get_param($key) { return $this->get_params()[$key] ?? null; }
    public function get_json_params() { return $this->body; }
    public function get_body(): string { return is_string($this->body) ? $this->body : (string) json_encode($this->body); }
}
function __($text, $domain = null): string { return (string) ($GLOBALS['test_gettext'][$text] ?? $text); }
if (!function_exists('absint')) { function absint($value): int { return abs((int) $value); } }
if (!function_exists('sanitize_key')) { function sanitize_key($value): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $value)); } }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($value): string { return trim(strip_tags((string) $value)); } }
if (!function_exists('_x')) { function _x($text, $context, $domain = null): string { return (string) $text; } }
function esc_html($text): string { return htmlspecialchars((string) $text); }

function review_passage(string $english, string $text, string $key = 'body'): array {
    global $review_kind;
    $format = 'title' === $key ? 'plain' : 'html';
    return ['key' => $key, 'fingerprint' => IARF_Translation_Record::fingerprint($format, $english), 'text' => $text];
}
function review_event(int $id, string $title, string $description, array $overrides = []): array {
    return array_merge(['id' => $id, 'title' => $title, 'description' => $description, 'status' => 'approved', 'event_type' => 'single', 'recurrence_id' => '', 'parent_id' => 0, 'source_type' => '', 'source_id' => 0, 'content_language' => 'en', 'start_date' => '2026-12-10 10:00:00', 'slug' => 'event-' . $id, 'allowed_users' => '', 'working_group_id' => 0, 'updated_at' => '2026-12-09 10:00:00'], $overrides);
}

/* Activity: a person's save, a token's no-op, the person's working text and a model's publication */
