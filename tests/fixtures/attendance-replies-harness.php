<?php
/**
 * Shared stand-ins for the attendance replies tests. The real classes run over an in-memory SQLite database that holds
 * the group meeting, participant, membership, private meeting and calendar event tables those classes read. WordPress
 * and BuddyPress functions read the same tables or a small state array, so one scenario is one set of rows.
 */
declare(strict_types=1);

$att_root   = dirname(__DIR__, 2);
$att_plugin = $att_root . '/wp-content/plugins/iarf-network';

if (!defined('ABSPATH')) {
    define('ABSPATH', $att_root . '/');
}
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

require_once __DIR__ . '/attendance-replies-wordpress.php';
require_once __DIR__ . '/calendar-reminder-sqlite-database.php';

const ATT_SCHEMA = <<<'SQL'
CREATE TABLE wp_iarf_attendance_replies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL,
    object_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    answer TEXT NOT NULL,
    start_at TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE (kind, object_id, user_id)
);
CREATE TABLE wp_iarf_group_meetings (
    id INTEGER PRIMARY KEY,
    group_id INTEGER NOT NULL,
    type_id INTEGER NOT NULL DEFAULT 0,
    title TEXT NOT NULL DEFAULT '',
    status TEXT,
    start_at TEXT,
    notification_audience TEXT NOT NULL DEFAULT 'group',
    scheduling_poll_id INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE wp_iarf_group_meeting_types (id INTEGER PRIMARY KEY, name TEXT, color TEXT, slug TEXT);
CREATE TABLE wp_iarf_group_meeting_participants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    meeting_id INTEGER NOT NULL,
    group_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'invitee',
    status TEXT NOT NULL DEFAULT 'invited',
    invited_by INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE wp_bp_groups_members (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    group_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    is_confirmed INTEGER NOT NULL DEFAULT 1,
    is_banned INTEGER NOT NULL DEFAULT 0,
    is_admin INTEGER NOT NULL DEFAULT 0,
    is_mod INTEGER NOT NULL DEFAULT 0
);
CREATE TABLE wp_iarf_personal_meetings (
    id INTEGER PRIMARY KEY,
    owner_user_id INTEGER NOT NULL,
    status TEXT NOT NULL,
    start_at TEXT,
    title TEXT NOT NULL DEFAULT ''
);
CREATE TABLE wp_iarf_personal_meeting_participants (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    meeting_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role TEXT NOT NULL DEFAULT 'invitee',
    status TEXT NOT NULL DEFAULT 'invited',
    invited_by INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL DEFAULT ''
);
CREATE TABLE wp_iarf_cal_events (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'approved',
    start_date TEXT,
    event_type TEXT NOT NULL DEFAULT 'single',
    parent_id INTEGER NOT NULL DEFAULT 0,
    recurrence_id TEXT,
    source_type TEXT,
    source_id INTEGER NOT NULL DEFAULT 0,
    created_by INTEGER NOT NULL DEFAULT 0,
    working_group_id INTEGER,
    allowed_users TEXT,
    ask_attendance INTEGER NOT NULL DEFAULT 0
);
SQL;

/**
 * The stand-in $wpdb. It runs the SQL the production code builds over SQLite, and it writes the upsert clause in the SQLite
 * form, which is the only change made to a statement.
 */
final class Attendance_Test_Wpdb {
    public string $prefix = 'wp_';
    private Calendar_Reminder_Sqlite_Database $db;

    public function __construct() {
        $this->db = new Calendar_Reminder_Sqlite_Database();
        $this->db->exec_schema(ATT_SCHEMA);
    }

    public function __get(string $name) {
        return $this->db->$name;
    }

    public function __call(string $method, array $args) {
        if ('query' === $method && isset($args[0]) && is_string($args[0])) {
            $args[0] = str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT (kind, object_id, user_id) DO UPDATE SET', $args[0]);
        }
        return $this->db->$method(...$args);
    }

    /** The stand-in turns SHOW TABLES LIKE into an exact match, so the text must reach it unescaped. */
    public function esc_like(string $text): string {
        return $text;
    }

    public function sqlite(): Calendar_Reminder_Sqlite_Database {
        return $this->db;
    }
}

spl_autoload_register(static function (string $class) use ($att_plugin): void {
    if (strpos($class, 'IARF_') !== 0) {
        return;
    }
    $name = strtolower(str_replace('_', '-', substr($class, 5)));
    foreach (['inc/api', 'inc/services', 'inc/privacy', 'inc'] as $dir) {
        $path = $att_plugin . '/' . $dir . '/class-' . $name . '.php';
        if (is_file($path)) {
            require_once $path;
            return;
        }
    }
});

require_once $att_plugin . '/inc/meetings-core.php';
require_once $att_plugin . '/inc/personal-meetings-core.php';
require_once $att_plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-helpers.php';
require_once $att_plugin . '/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once $att_plugin . '/inc/modules/events/class-events-repository.php';
require_once $att_plugin . '/inc/services/class-attendance-replies.php';
require_once $att_plugin . '/inc/services/class-attendance-reply-store.php';

$GLOBALS['att_failures'] = 0;
$GLOBALS['att_checks']   = 0;

function att_reset(): void {
    $GLOBALS['wpdb'] = new Attendance_Test_Wpdb();
    att_wordpress_reset();
}

function att_check(bool $condition, string $label): void {
    $GLOBALS['att_checks']++;
    if (!$condition) {
        $GLOBALS['att_failures']++;
        fwrite(STDERR, "FAILED: {$label}\n");
    }
}

function att_finish(string $name): void {
    if ($GLOBALS['att_failures'] > 0) {
        fwrite(STDERR, "{$name}: {$GLOBALS['att_failures']} of {$GLOBALS['att_checks']} checks failed.\n");
        exit(1);
    }
    echo "{$name}: {$GLOBALS['att_checks']} checks passed.\n";
}

/** Inserts one row. Values are quoted for SQLite; null is NULL. */
function att_insert(string $table, array $row): void {
    $values = array_map(static function ($value): string {
        if (null === $value) {
            return 'NULL';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return "'" . str_replace("'", "''", (string) $value) . "'";
    }, array_values($row));
    $GLOBALS['wpdb']->sqlite()->exec_schema(
        'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', $values) . ')'
    );
}

function att_utc(int $timestamp): string {
    return gmdate('Y-m-d H:i:s', $timestamp);
}

function att_join(int $group_id, int $user_id, array $flags = []): void {
    att_insert('wp_bp_groups_members', array_merge(
        ['group_id' => $group_id, 'user_id' => $user_id, 'is_confirmed' => 1, 'is_banned' => 0, 'is_admin' => 0, 'is_mod' => 0],
        $flags
    ));
}

/** A group meeting. $start_ts null leaves it undated. Its group has meetings switched on unless $meetings_on is false. */
function att_group_meeting(int $id, int $group_id, string $status, ?int $start_ts, string $audience = 'group', bool $meetings_on = true): void {
    $GLOBALS['att']['groupmeta'][$group_id]['iarf_meetings_enabled'] = $meetings_on ? '1' : '';
    att_insert('wp_iarf_group_meetings', [
        'id' => $id,
        'group_id' => $group_id,
        'status' => $status,
        'start_at' => null === $start_ts ? null : att_utc($start_ts),
        'notification_audience' => $audience,
    ]);
}

function att_group_meeting_invite(int $meeting_id, int $group_id, int $user_id, string $status = 'invited'): void {
    att_insert('wp_iarf_group_meeting_participants', [
        'meeting_id' => $meeting_id,
        'group_id' => $group_id,
        'user_id' => $user_id,
        'status' => $status,
    ]);
}

function att_private_meeting(int $id, int $owner, string $status, ?int $start_ts): void {
    att_insert('wp_iarf_personal_meetings', [
        'id' => $id,
        'owner_user_id' => $owner,
        'status' => $status,
        'start_at' => null === $start_ts ? null : att_utc($start_ts),
    ]);
}

function att_private_invite(int $meeting_id, int $user_id, string $status = 'invited'): void {
    att_insert('wp_iarf_personal_meeting_participants', [
        'meeting_id' => $meeting_id,
        'user_id' => $user_id,
        'status' => $status,
    ]);
}

/** A calendar event row with the columns the rules read. Defaults are a single approved event that asks for replies. */
function att_event(int $id, array $overrides = []): void {
    att_insert('wp_iarf_cal_events', array_merge([
        'id' => $id,
        'title' => 'Event ' . $id,
        'status' => 'approved',
        'start_date' => att_utc(ATT_FUTURE),
        'event_type' => 'single',
        'parent_id' => 0,
        'recurrence_id' => null,
        'source_type' => '',
        'source_id' => 0,
        'created_by' => 900,
        'working_group_id' => 0,
        'allowed_users' => null,
        'ask_attendance' => 1,
    ], $overrides));
}

/** The answers as the table holds them, for reading back what was written. */
function att_rows(string $kind, int $object_id): array {
    return $GLOBALS['wpdb']->get_results($GLOBALS['wpdb']->prepare(
        'SELECT user_id, answer, start_at FROM wp_iarf_attendance_replies WHERE kind = %s AND object_id = %d ORDER BY user_id',
        $kind,
        $object_id
    ));
}

const ATT_GROUP = 10;
const ATT_CLOSED_GROUP = 20;
// Fixed starts for the scenario: a meeting or event on 1 January 2030 is open, and one on 1 January 2020 has started.
const ATT_FUTURE = 1893456000;
const ATT_PAST = 1577836800;

/** The people of the scenario: group members, a banned member, a site administrator who is no member, an outsider, and so on. */
function att_people(): array {
    return [
        'member' => 11, 'admin' => 12, 'mod' => 13, 'banned' => 14, 'site_admin' => 15,
        'outsider' => 16, 'invitee' => 17, 'owner' => 21, 'private_invitee' => 22,
        'private_accepted' => 23, 'private_revoked' => 24, 'author' => 900, 'stranger' => 99,
    ];
}

/**
 * One scenario for the replies tests: group 10 with meetings on (101 open, 102 selected audience, 103 polling, 104 cancelled,
 * 105 started), group 20 with meetings off (106), private meetings 201 (open), 202 (being created) and 203 (started), and
 * calendar events 301 to 311, each a case of the rules.
 */
function att_scenario(): void {
    att_reset();
    $p = att_people();
    $GLOBALS['att']['site_admins'] = [$p['site_admin']];
    $GLOBALS['att']['approved'] = [
        $p['member'], $p['admin'], $p['mod'], $p['banned'], $p['site_admin'], $p['outsider'], $p['invitee'],
        $p['owner'], $p['private_invitee'], $p['private_accepted'], $p['private_revoked'], $p['author'],
    ];
    att_join(ATT_GROUP, $p['member']);
    att_join(ATT_GROUP, $p['admin'], ['is_admin' => 1]);
    att_join(ATT_GROUP, $p['mod'], ['is_mod' => 1]);
    att_join(ATT_GROUP, $p['banned'], ['is_banned' => 1]);

    $future = ATT_FUTURE;
    $past   = ATT_PAST;
    att_group_meeting(101, ATT_GROUP, 'scheduled', $future);
    att_group_meeting(102, ATT_GROUP, 'scheduled', $future, 'selected');
    att_group_meeting(103, ATT_GROUP, 'polling', null);
    att_group_meeting(104, ATT_GROUP, 'cancelled', $future);
    att_group_meeting(105, ATT_GROUP, 'scheduled', $past);
    att_group_meeting(106, ATT_CLOSED_GROUP, 'scheduled', $future, 'group', false);
    att_group_meeting_invite(102, ATT_GROUP, $p['invitee']);
    att_group_meeting_invite(106, ATT_CLOSED_GROUP, $p['invitee']);

    att_private_meeting(201, $p['owner'], 'scheduled', $future);
    att_private_meeting(202, $p['owner'], 'creating', $future);
    att_private_meeting(203, $p['owner'], 'scheduled', $past);
    att_private_invite(201, $p['private_invitee']);
    att_private_invite(201, $p['private_accepted'], 'accepted');
    att_private_invite(201, $p['private_revoked'], 'revoked');

    att_event(301);
    att_event(302, ['ask_attendance' => 0]);
    att_event(303, ['event_type' => 'session', 'parent_id' => 301]);
    att_event(304, ['recurrence_id' => 'series-1']);
    att_event(305, ['source_type' => 'iarf_lms']);
    att_event(306, ['source_type' => 'iarf_meeting', 'source_id' => 101, 'ask_attendance' => 0, 'start_date' => att_utc($future)]);
    att_event(307, ['source_type' => 'iarf_meeting', 'source_id' => 106, 'ask_attendance' => 0]);
    att_event(308, ['working_group_id' => ATT_GROUP]);
    att_event(309, ['allowed_users' => $p['private_invitee'] . ',' . $p['private_accepted'], 'created_by' => $p['author']]);
    att_event(310, ['status' => 'pending']);
    att_event(311, ['start_date' => null]);
}

function att_store_answer(string $kind, int $object_id, int $user_id, string $answer, int $start_ts): void {
    att_insert('wp_iarf_attendance_replies', [
        'kind' => $kind,
        'object_id' => $object_id,
        'user_id' => $user_id,
        'answer' => $answer,
        'start_at' => att_utc($start_ts),
        'created_at' => att_utc(time()),
        'updated_at' => att_utc(time()),
    ]);
}
