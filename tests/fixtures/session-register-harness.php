<?php
/**
 * Shared harness for the attendance register tests. The real register classes, and the learning classes they read,
 * run over an in-memory SQLite database that holds the course, enrolment, staff, rollup, snapshot, audit and user
 * tables. WordPress functions read the same tables or a small state array, so one scenario is one set of rows. The
 * clock is fixed by the test, so "one hour before" is exact.
 */
declare(strict_types=1);

$sr_root   = dirname(__DIR__, 2);
$sr_plugin = $sr_root . '/wp-content/plugins/iarf-network';

if (!defined('ABSPATH')) {
    define('ABSPATH', $sr_root . '/');
}
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}

// Refused and failed saves are logged; the log is not part of what these tests check.
ini_set('error_log', '/dev/null');

require_once __DIR__ . '/calendar-reminder-sqlite-database.php';

const SR_SCHEMA = <<<'SQL'
CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT NOT NULL DEFAULT '', user_email TEXT NOT NULL DEFAULT '', user_nicename TEXT NOT NULL DEFAULT '');
CREATE TABLE wp_iarf_lms_learning_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_uuid TEXT NOT NULL,
    event_version INTEGER NOT NULL DEFAULT 1,
    event_type TEXT NOT NULL,
    course_id INTEGER NOT NULL,
    enrollment_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    syllabus_id INTEGER NOT NULL DEFAULT 0,
    logical_media_key TEXT NOT NULL DEFAULT '',
    media_track_id INTEGER NOT NULL DEFAULT 0,
    assessment_id INTEGER NOT NULL DEFAULT 0,
    assessment_placement_id INTEGER NOT NULL DEFAULT 0,
    attempt_id INTEGER NOT NULL DEFAULT 0,
    session_uuid TEXT NOT NULL,
    sequence_no INTEGER NOT NULL,
    occurred_at TEXT NOT NULL,
    received_at TEXT DEFAULT CURRENT_TIMESTAMP,
    wall_active_ms INTEGER NOT NULL DEFAULT 0,
    media_delta_ms INTEGER NOT NULL DEFAULT 0,
    position_ms INTEGER NOT NULL DEFAULT 0,
    duration_ms INTEGER NOT NULL DEFAULT 0,
    range_start_ms INTEGER NOT NULL DEFAULT 0,
    range_end_ms INTEGER NOT NULL DEFAULT 0,
    payload TEXT,
    voided_at TEXT,
    voided_by INTEGER NOT NULL DEFAULT 0,
    void_reason TEXT NOT NULL DEFAULT '',
    UNIQUE (event_uuid),
    UNIQUE (session_uuid, sequence_no)
);
CREATE TABLE wp_usermeta (umeta_id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL DEFAULT 0, meta_key TEXT, meta_value TEXT);
CREATE TABLE wp_iarf_lms_courses (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft',
    manager_user_id INTEGER NOT NULL DEFAULT 0,
    instructor_id INTEGER NOT NULL DEFAULT 0,
    published_revision_id INTEGER NOT NULL DEFAULT 0,
    timezone TEXT NOT NULL DEFAULT 'UTC',
    content_revision INTEGER NOT NULL DEFAULT 1,
    created_at TEXT,
    updated_at TEXT
);
CREATE TABLE wp_iarf_lms_course_revisions (
    id INTEGER PRIMARY KEY,
    course_id INTEGER NOT NULL,
    revision_state TEXT NOT NULL,
    payload TEXT NOT NULL,
    author_user_id INTEGER NOT NULL DEFAULT 0,
    content_revision INTEGER NOT NULL DEFAULT 1,
    created_at TEXT,
    published_at TEXT
);
CREATE TABLE wp_iarf_lms_enrollment (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    date_enrolled TEXT,
    progress TEXT,
    UNIQUE (course_id, user_id)
);
CREATE TABLE wp_iarf_lms_participant_rollups (
    enrollment_id INTEGER PRIMARY KEY,
    course_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    required_items INTEGER NOT NULL DEFAULT 0,
    completed_required_items INTEGER NOT NULL DEFAULT 0,
    progress_percent TEXT NOT NULL DEFAULT '0.0000',
    active_learning_seconds INTEGER NOT NULL DEFAULT 0,
    video_active_seconds INTEGER NOT NULL DEFAULT 0,
    video_unique_seconds INTEGER NOT NULL DEFAULT 0,
    video_required_seconds INTEGER NOT NULL DEFAULT 0,
    assessments_required INTEGER NOT NULL DEFAULT 0,
    assessments_passed INTEGER NOT NULL DEFAULT 0,
    assessment_points_earned TEXT NOT NULL DEFAULT '0.0000',
    assessment_points_possible TEXT NOT NULL DEFAULT '0.0000',
    assignments_due INTEGER NOT NULL DEFAULT 0,
    assignments_submitted INTEGER NOT NULL DEFAULT 0,
    assignments_graded INTEGER NOT NULL DEFAULT 0,
    live_minutes_attended INTEGER NOT NULL DEFAULT 0,
    completion_status TEXT NOT NULL DEFAULT 'not_started',
    completion_decided_at TEXT,
    certificate_status TEXT NOT NULL DEFAULT 'none',
    last_activity_at TEXT,
    risk_code TEXT NOT NULL DEFAULT '',
    calculation_version INTEGER NOT NULL DEFAULT 1,
    updated_at TEXT
);
CREATE TABLE wp_iarf_lms_course_staff (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'active',
    can_edit_course_content INTEGER NOT NULL DEFAULT 0,
    can_manage_course_staff INTEGER NOT NULL DEFAULT 0,
    can_manage_assessments INTEGER NOT NULL DEFAULT 0,
    can_view_learning_analytics INTEGER NOT NULL DEFAULT 0,
    can_view_participant_identity INTEGER NOT NULL DEFAULT 0,
    can_grade_assessments INTEGER NOT NULL DEFAULT 0,
    can_manage_completion_rules INTEGER NOT NULL DEFAULT 0,
    can_manage_certificates INTEGER NOT NULL DEFAULT 0,
    can_export_learning_data INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT,
    UNIQUE (course_id, user_id)
);
CREATE TABLE wp_iarf_lms_learning_audit_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_uuid TEXT NOT NULL DEFAULT '' UNIQUE,
    event_type TEXT NOT NULL DEFAULT '',
    course_id INTEGER NOT NULL DEFAULT 0,
    actor_user_id INTEGER NOT NULL DEFAULT 0,
    target_type TEXT NOT NULL DEFAULT '',
    target_id INTEGER NOT NULL DEFAULT 0,
    reason TEXT NOT NULL DEFAULT '',
    before_checksum TEXT NOT NULL DEFAULT '',
    after_checksum TEXT NOT NULL DEFAULT '',
    context TEXT NOT NULL DEFAULT '',
    correlation_id TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE wp_iarf_lms_registers (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id INTEGER NOT NULL,
    session_id INTEGER NOT NULL,
    title TEXT NOT NULL DEFAULT '',
    session_start TEXT NOT NULL,
    planned_minutes INTEGER NOT NULL DEFAULT 60,
    revision INTEGER NOT NULL DEFAULT 1,
    taken_by INTEGER NOT NULL DEFAULT 0,
    updated_by INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL DEFAULT '',
    UNIQUE (course_id, session_id)
);
CREATE TABLE wp_iarf_lms_register_marks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    register_id INTEGER NOT NULL,
    course_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    present INTEGER NOT NULL DEFAULT 0,
    minutes INTEGER NOT NULL DEFAULT 0,
    typed_minutes INTEGER NOT NULL DEFAULT 0,
    updated_at TEXT NOT NULL DEFAULT '',
    UNIQUE (register_id, user_id)
);
SQL;

/**
 * The stand-in $wpdb. Every method the production code calls is declared, because the code checks method_exists() on
 * $wpdb before some reads. The statements run over SQLite through the shared shim. The one MySQL upsert the register
 * path reaches (ensure_rollup, which only re-writes the same values) becomes SQLite's do-nothing upsert.
 */
final class Session_Register_Test_Wpdb
{
    public string $prefix = 'wp_';
    public string $users = 'wp_users';
    public string $usermeta = 'wp_usermeta';
    /** UPDATE statements per table, so a test can check that a save writes only the marks it changes. */
    public array $updated = [];
    /** The columns those statements set, per table. */
    public array $columns = [];
    private Calendar_Reminder_Sqlite_Database $db;

    public function __construct()
    {
        $this->db = new Calendar_Reminder_Sqlite_Database();
        $this->db->exec_schema(SR_SCHEMA);
    }

    public function __get(string $name)
    {
        return $this->db->$name;
    }

    /** Without it isset( $wpdb->last_error ) is false and a failed read looks like an empty one. */
    public function __isset(string $name): bool
    {
        return isset($this->db->$name);
    }

    public function prepare($query, ...$args): string
    {
        return $this->db->prepare($query, ...$args);
    }

    public function query($sql)
    {
        return $this->db->query($this->sqlite_upsert($sql));
    }

    public function get_var($sql)
    {
        return $this->db->get_var($this->sqlite_upsert($sql));
    }

    public function get_row($sql, $output = OBJECT)
    {
        return $this->db->get_row($this->sqlite_upsert($sql), $output);
    }

    public function get_results($sql, $output = OBJECT)
    {
        return $this->db->get_results($this->sqlite_upsert($sql), $output);
    }

    public function get_col($sql)
    {
        return $this->db->get_col($this->sqlite_upsert($sql));
    }

    public function insert($table, $data, $format = null)
    {
        return $this->db->insert($table, $data, $format);
    }

    public function update($table, $data, $where, $format = null, $where_format = null)
    {
        $this->updated[$table] = ($this->updated[$table] ?? 0) + 1;
        $this->columns[$table] = array_merge($this->columns[$table] ?? [], array_keys($data));
        return $this->db->update($table, $data, $where, $format, $where_format);
    }

    public function delete($table, $where, $format = null)
    {
        return $this->db->delete($table, $where, $format);
    }

    /** The stand-in reads SHOW TABLES LIKE as an exact match, so the name reaches it unescaped. */
    public function esc_like(string $text): string
    {
        return $text;
    }

    public function get_charset_collate(): string
    {
        return '';
    }

    private function sqlite_upsert($sql)
    {
        return is_string($sql) ? (string) preg_replace('/ON DUPLICATE KEY UPDATE\s.*$/s', 'ON CONFLICT DO NOTHING', $sql) : $sql;
    }
}

final class WP_Error
{
    public function __construct(private string $code = '', private string $message = '', private mixed $data = null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

final class WP_REST_Response
{
    public mixed $data;
    /** @var array<string,string> */
    private array $headers = [];
    public function __construct($data = null) { $this->data = $data; }
    public function header(string $key, string $value): void { $this->headers[$key] = $value; }
    public function get_headers(): array { return $this->headers; }
    public function get_data(): mixed { return $this->data; }
}

/** A request as WordPress presents it: URL segments, query string and JSON body, read in that order of precedence. */
final class WP_REST_Request
{
    public function __construct(private array $url = [], private array $query = [], private ?array $json = null) {}
    public function get_url_params(): array { return $this->url; }
    public function get_query_params(): array { return $this->query; }
    public function get_json_params(): array { return $this->json ?? []; }
    public function get_params(): array { return array_merge($this->query, $this->json ?? [], $this->url); }
    public function get_param(string $name)
    {
        if (null !== ($this->json[$name] ?? null)) return $this->json[$name];
        if (array_key_exists($name, $this->query)) return $this->query[$name];
        return $this->url[$name] ?? null;
    }
}

function get_option($name, $default = false)
{
    return $GLOBALS['sr']['options'][$name] ?? $default;
}

function update_option($name, $value, $autoload = null): bool
{
    $GLOBALS['sr']['options'][$name] = $value;
    return true;
}

function get_user_meta($user_id, $key = '', $single = false)
{
    return $GLOBALS['sr']['meta'][(int) $user_id][$key] ?? '';
}

function get_user_by($field, $value)
{
    if ('email' !== $field) {
        return false;
    }
    $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare('SELECT ID, user_email FROM wp_users WHERE user_email = %s', (string) $value));
    return is_object($row) ? $row : false;
}

function iarf_network_name(): string
{
    return 'IARF Network';
}

function user_can($user_id, $capability): bool
{
    return 'manage_options' === $capability && in_array((int) $user_id, $GLOBALS['sr']['admins'], true);
}

function get_current_user_id(): int
{
    return (int) ($GLOBALS['sr']['current_user'] ?? 0);
}

function is_user_logged_in(): bool
{
    return get_current_user_id() > 0;
}

function get_userdata($user_id)
{
    return $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        'SELECT ID AS id, display_name, user_email, user_nicename FROM wp_users WHERE ID = %d',
        (int) $user_id
    ));
}

function get_avatar_url($user_id, $args = []): string
{
    return 'https://avatars.example.test/' . (int) $user_id;
}

function cache_users($user_ids): void
{
}

/** The letters the tests use; WordPress knows them all. */
function remove_accents($text): string
{
    return strtr((string) $text, ['Á' => 'A', 'á' => 'a', 'Ö' => 'O', 'ö' => 'o', 'Ł' => 'L', 'ł' => 'l']);
}

function wp_next_scheduled($hook, $args = [])
{
    return in_array([$hook, $args], $GLOBALS['sr']['scheduled'], true) ? time() : false;
}

function wp_schedule_single_event($timestamp, $hook, $args = []): bool
{
    $GLOBALS['sr']['scheduled'][] = [$hook, $args];
    return true;
}

function current_time($type, $gmt = false): string
{
    return gmdate('Y-m-d H:i:s');
}

function wp_generate_uuid4(): string
{
    return bin2hex(random_bytes(16));
}

function wp_json_encode($value, $flags = 0, $depth = 512)
{
    return json_encode($value, $flags, $depth);
}

function sanitize_text_field($value): string
{
    return trim((string) $value);
}

function sanitize_key($value): string
{
    return strtolower((string) preg_replace('/[^a-z0-9_\-]/i', '', (string) $value));
}

function absint($value): int
{
    return abs((int) $value);
}

function wp_unslash($value)
{
    return $value;
}

function __($text, $domain = 'default'): string
{
    return (string) $text;
}

function add_action(...$args): bool
{
    return true;
}

function add_filter(...$args): bool
{
    return true;
}

function do_action(...$args): void
{
}

/** The notification queue that rollup jobs are handed to. Rollup queueing is not under test here. */
function iarf_notification_schedule_action(...$args): void
{
}

function has_filter(...$args): bool
{
    return false;
}

function apply_filters($hook, $value, ...$args)
{
    return $value;
}

function is_wp_error($value): bool
{
    return $value instanceof WP_Error;
}

function rest_ensure_response($value)
{
    return new WP_REST_Response($value);
}

/** The register classes and the learning classes they read, in the order their own requires need. */
foreach ([
    'inc/lms/services/class-published-snapshot-reader.php',
    'inc/lms/learning/class-learning-feature-gate.php',
    'inc/lms/learning/class-learning-audit-service.php',
    'inc/lms/learning/class-learning-repository.php',
    'inc/lms/staff/class-course-staff-repository.php',
    'inc/lms/services/class-access-policy.php',
    'inc/lms/completion/class-completion-rule-repository.php',
    'inc/lms/completion/class-completion-rule-service.php',
    'inc/lms/register/class-session-register-store.php',
    'inc/lms/register/class-session-register-service.php',
    'inc/lms/register/class-session-register-controller.php',
    'inc/lms/learning/class-learning-profile-repository.php',
    'inc/lms/learning/class-learning-profile-service.php',
    'inc/lms/learning/class-learning-progress-service.php',
    'inc/lms/learning/class-learning-query-service.php',
    'inc/lms/learning/class-learning-event-service.php',
    'inc/lms/learning/class-learning-rollup-service.php',
    'inc/privacy/class-personal-data-lifecycle.php',
] as $sr_file) {
    require_once $sr_plugin . '/' . $sr_file;
}

/**
 * The publication service, reduced to the one call the learning repository makes. The real class is 4,500 lines and
 * needs the whole publication pipeline to load; the stand-in answers through the same snapshot reader.
 */
final class IARF_LMS_Publication_Service
{
    public function get_published_snapshots(array $course_ids, $include_archived = false): array
    {
        return (new IARF_LMS_Published_Snapshot_Reader())->get_many($course_ids, $include_archived);
    }

    public function get_published_snapshot($course_id)
    {
        return (new IARF_LMS_Published_Snapshot_Reader())->get($course_id, true);
    }
}

$GLOBALS['sr_failures'] = 0;
$GLOBALS['sr_checks']   = 0;

/** A fresh database and state. Every test starts from here. */
function sr_reset(): void
{
    IARF_LMS_Session_Register_Store::forget_availability();
    $GLOBALS['wpdb'] = new Session_Register_Test_Wpdb();
    $GLOBALS['sr'] = [
        'now'          => sr_at('2030-01-10 16:30:00'),
        'options'      => [
            'iarf_lms_db_version'                => '1.13.2',
            'iarf_lms_learning_migration_pending' => '0',
            'iarf_lms_learning_rollups_enabled'  => '1',
        ],
        'meta'         => [],
        'admins'       => [1],
        'current_user' => 0,
        'scheduled'    => [],
    ];
}

/** Unix time of a UTC date and time. */
function sr_at(string $utc): int
{
    return (int) strtotime($utc . ' UTC');
}

function sr_check(bool $condition, string $label): void
{
    $GLOBALS['sr_checks']++;
    if (!$condition) {
        $GLOBALS['sr_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

function sr_finish(string $name): void
{
    if ($GLOBALS['sr_failures'] > 0) {
        fwrite(STDERR, "{$name}: {$GLOBALS['sr_failures']} of {$GLOBALS['sr_checks']} checks failed.\n");
        exit(1);
    }
    echo "{$name}: {$GLOBALS['sr_checks']} checks passed.\n";
}

/** Inserts one row with the given column values. */
function sr_insert(string $table, array $row): void
{
    if (false === $GLOBALS['wpdb']->insert($table, $row)) {
        throw new RuntimeException('The fixture row could not be inserted into ' . $table . ': ' . $GLOBALS['wpdb']->last_error);
    }
}

/** A published snapshot payload: the syllabus rows and the learning settings the completion engine reads. */
function sr_snapshot(array $learning = []): array
{
    $defaults = [
        'profile'              => ['progress_mode' => 'informational'],
        'completion_rule_set'  => ['id' => 0, 'rules' => ['version' => 1, 'operator' => 'all', 'rules' => []]],
    ];
    return [
        'course'             => ['id' => 100, 'title' => 'Course'],
        'syllabus'           => [
            ['id' => 1001, 'parent_id' => 0, 'title' => 'Introduction', 'start_date' => '2030-01-10T18:00:00Z', 'duration_minutes' => 90, 'sort_order' => 1],
            ['id' => 1002, 'parent_id' => 0, 'title' => 'Case study', 'start_date' => '2030-01-17T18:00:00Z', 'duration_minutes' => 0, 'sort_order' => 2],
            ['id' => 1100, 'parent_id' => 0, 'title' => 'Weekly clinic', 'start_date' => null, 'duration_minutes' => 0, 'sort_order' => 3],
            ['id' => 1101, 'parent_id' => 1100, 'title' => 'Clinic one', 'start_date' => '2030-01-24T18:00:00Z', 'duration_minutes' => 45, 'sort_order' => 4],
            ['id' => 1102, 'parent_id' => 1100, 'title' => 'Clinic two', 'start_date' => '2030-01-31T18:00:00Z', 'duration_minutes' => 2000, 'sort_order' => 5],
            ['id' => 1200, 'parent_id' => 0, 'title' => 'Past seminar', 'start_date' => '2020-01-01T10:00:00Z', 'duration_minutes' => 60, 'sort_order' => 6],
        ],
        'media_tracks'       => [],
        'learning_operations' => array_replace($defaults, $learning),
    ];
}

/** Puts the published snapshot of course 100 in place. */
function sr_publish(array $learning = []): void
{
    sr_insert('wp_iarf_lms_course_revisions', [
        'id'             => 1,
        'course_id'      => 100,
        'revision_state' => 'published',
        'payload'        => json_encode(sr_snapshot($learning)),
    ]);
}

function sr_enrol(int $course_id, int $user_id, string $status, string $date_enrolled = '2029-09-01 09:00:00'): void
{
    sr_insert('wp_iarf_lms_enrollment', [
        'course_id'     => $course_id,
        'user_id'       => $user_id,
        'status'        => $status,
        'date_enrolled' => $date_enrolled,
        'progress'      => '[]',
    ]);
}

function sr_staff(int $course_id, int $user_id, string $role): void
{
    $presets = [
        'course_manager'   => ['can_manage_course_staff', 'can_manage_assessments', 'can_view_learning_analytics', 'can_view_participant_identity', 'can_grade_assessments', 'can_manage_completion_rules', 'can_manage_certificates', 'can_export_learning_data', 'can_edit_course_content'],
        'instructor'       => ['can_edit_course_content', 'can_manage_assessments', 'can_view_learning_analytics', 'can_view_participant_identity', 'can_grade_assessments'],
        'teaching_assistant' => ['can_view_learning_analytics', 'can_view_participant_identity', 'can_grade_assessments'],
        'grader'           => ['can_view_participant_identity', 'can_grade_assessments'],
        'analyst'          => ['can_view_learning_analytics', 'can_export_learning_data'],
    ];
    $row = ['course_id' => $course_id, 'user_id' => $user_id, 'role' => $role, 'status' => 'active'];
    foreach (['can_edit_course_content', 'can_manage_course_staff', 'can_manage_assessments', 'can_view_learning_analytics', 'can_view_participant_identity', 'can_grade_assessments', 'can_manage_completion_rules', 'can_manage_certificates', 'can_export_learning_data'] as $column) {
        $row[$column] = in_array($column, $presets[$role], true) ? 1 : 0;
    }
    sr_insert('wp_iarf_lms_course_staff', $row);
}

/**
 * The scenario every register test starts from. Course 100 is published with the plan of sr_snapshot(), managed by user
 * 2 and taught by user 3. Staff are a teaching assistant (4), a grader (5) and an analyst (6). The learners are 11 to 16
 * and 19, 17 has left with a withdrawal, and 18 left before any register. The manager and the staff are enrolled too,
 * so the exclusion has something to exclude.
 */
function sr_scenario(array $learning = []): void
{
    sr_reset();
    foreach ([
        1 => 'Admin Person', 2 => 'Manager Person', 3 => 'Instructor Person', 4 => 'Assistant Person', 5 => 'Grader Person',
        6 => 'Analyst Person', 11 => 'Alice Learner', 12 => 'Bob Learner', 13 => 'Carla Learner', 14 => 'Dan Learner',
        15 => 'Eve Learner', 16 => 'Farid Learner', 17 => 'Gwen Leaver', 18 => 'Hugo Early', 19 => 'Ines Late',
        99 => 'Outsider Person',
    ] as $id => $name) {
        sr_insert('wp_users', ['ID' => $id, 'display_name' => $name, 'user_email' => "user{$id}@example.test", 'user_nicename' => "user-{$id}"]);
    }
    sr_insert('wp_iarf_lms_courses', [
        'id' => 100, 'title' => 'Course', 'status' => 'published', 'manager_user_id' => 2, 'instructor_id' => 3,
        'published_revision_id' => 1, 'timezone' => 'UTC',
    ]);
    sr_publish($learning);
    sr_staff(100, 3, 'instructor');
    sr_staff(100, 4, 'teaching_assistant');
    sr_staff(100, 5, 'grader');
    sr_staff(100, 6, 'analyst');
    foreach ([11, 12, 13, 14, 16] as $user_id) sr_enrol(100, $user_id, 'active');
    sr_enrol(100, 15, 'completed');
    sr_enrol(100, 17, 'withdrawn');
    sr_enrol(100, 18, 'withdrawn');
    sr_enrol(100, 19, 'active', '2030-01-10 19:00:00');
    sr_enrol(100, 2, 'active');
    sr_enrol(100, 4, 'active');
    sr_enrol(100, 5, 'active');
    sr_enrol(100, 6, 'active');
}

/** A text rendering of every register, mark, audit line and rollup minute of the database, for "stored nothing" checks. */
function sr_fingerprint(): string
{
    $db = $GLOBALS['wpdb'];
    return json_encode([
        'registers' => $db->get_results('SELECT * FROM wp_iarf_lms_registers ORDER BY id', ARRAY_A),
        'marks'     => $db->get_results('SELECT * FROM wp_iarf_lms_register_marks ORDER BY id', ARRAY_A),
        'rollups'   => $db->get_results('SELECT enrollment_id, live_minutes_attended, updated_at FROM wp_iarf_lms_participant_rollups ORDER BY enrollment_id', ARRAY_A),
        'audit'     => $db->get_results('SELECT * FROM wp_iarf_lms_learning_audit_events ORDER BY id', ARRAY_A),
    ]);
}

function sr_service(?int $now = null): IARF_LMS_Session_Register_Service
{
    $fixed = $now ?? (int) $GLOBALS['sr']['now'];
    return new IARF_LMS_Session_Register_Service(static function () use ($fixed): int {
        return $fixed;
    });
}

/** The user's enrolment id in course 100. */
function sr_enrollment_id(int $user_id): int
{
    return (int) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
        'SELECT id FROM wp_iarf_lms_enrollment WHERE course_id = 100 AND user_id = %d',
        $user_id
    ));
}

/** The live minutes the participant rollup holds for a user in course 100, or null when it has no row. */
function sr_rollup_minutes(int $user_id): ?int
{
    $value = $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare(
        'SELECT live_minutes_attended FROM wp_iarf_lms_participant_rollups WHERE enrollment_id = %d',
        sr_enrollment_id($user_id)
    ));
    return null === $value ? null : (int) $value;
}

/** The register row of a session in course 100, or null. */
function sr_register(int $session_id): ?array
{
    $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        'SELECT * FROM wp_iarf_lms_registers WHERE course_id = 100 AND session_id = %d',
        $session_id
    ), ARRAY_A);
    return is_array($row) ? $row : null;
}

/** The mark of a person in the register of a session, or null. */
function sr_mark(int $session_id, int $user_id): ?array
{
    $row = $GLOBALS['wpdb']->get_row($GLOBALS['wpdb']->prepare(
        'SELECT m.present, m.minutes FROM wp_iarf_lms_register_marks m
         INNER JOIN wp_iarf_lms_registers r ON r.id = m.register_id
         WHERE r.course_id = 100 AND r.session_id = %d AND m.user_id = %d',
        $session_id,
        $user_id
    ), ARRAY_A);
    return is_array($row) ? ['present' => 1 === (int) $row['present'], 'minutes' => (int) $row['minutes']] : null;
}

/** Saves marks through the service as the given actor, for the tests that need a register in place. */
function sr_save(int $session_id, int $revision, array $marks, int $actor = 3)
{
    return sr_service()->save_register(100, $session_id, ['revision' => $revision, 'marks' => $marks], $actor);
}

/** The revision a register has now, which the next save has to name. 0 when there is none. */
function sr_revision(int $session_id): int
{
    return (int) (sr_register($session_id)['revision'] ?? 0);
}

/** A mark as the request body names it. */
function sr_mark_input(int $user_id, $present, $minutes = null): array
{
    return ['user_id' => $user_id, 'present' => $present, 'minutes' => $minutes];
}

/** Moves the fixed clock. Session starts are UTC, so "one hour before" is exact. */
function sr_set_now(string $utc): void
{
    $GLOBALS['sr']['now'] = sr_at($utc);
}

/** The error code of a WP_Error, or an empty string for any other value. */
function sr_error_code($value): string
{
    return is_wp_error($value) ? $value->get_error_code() : '';
}

/** The HTTP status a WP_Error carries, or 0. */
function sr_error_status($value): int
{
    if (!is_wp_error($value)) {
        return 0;
    }
    $data = $value->get_error_data();
    return is_array($data) ? (int) ($data['status'] ?? 0) : 0;
}

/** A REST request as WordPress presents a route call: URL segments as strings, query and JSON body apart. */
function sr_request(int $course_id, ?int $session_id = null, array $query = [], ?array $json = null): WP_REST_Request
{
    $url = ['id' => (string) $course_id];
    if (null !== $session_id) {
        $url['session_id'] = (string) $session_id;
    }
    return new WP_REST_Request($url, $query, $json);
}
