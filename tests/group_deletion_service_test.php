<?php
/**
 * A deleted group takes its meetings (through the normal meeting deletion), its drafts, types
 * and reminders, its guest access, topic index, calendar events with their tags, notifications
 * and worship links, its rosters and its scheduling polls with it. Other groups and events that
 * belong to no group stay. The rest is finished by a queued action keyed by the group's id, and
 * a repeat finds nothing left to delete. The confirmation screen lists the same counts before
 * anything is deleted, and nothing else on a page shows them.
 *
 * @package IARF_Network_Tests
 *
 * phpcs:disable WordPress.Files.FileName -- Established CLI fixture naming.
 */

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

$GLOBALS['gd_hooks'] = [];
$GLOBALS['gd_actions'] = [];
$GLOBALS['gd_scheduled'] = [];
$GLOBALS['gd_meeting_calls'] = [];
$GLOBALS['gd_meeting_shapes'] = [];
$GLOBALS['gd_meeting_fail'] = [];

function add_action( ...$args ): void {
    $GLOBALS['gd_hooks'][] = $args;
}

function add_filter( ...$args ): void {}

// The clock the counts read: "still to come" means starting after this moment, in UTC.
function current_time( string $type, bool $gmt = false ): string {
    return '2026-12-25 12:00:00';
}

function __( string $text, string $domain = 'default' ): string {
    return $text;
}

function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
    return 1 === $number ? $single : $plural;
}

/** Stands in for WordPress's list format: the items joined by commas, the last one by "and". */
function wp_sprintf( string $pattern, $items ): string {
    $items = array_values( (array) $items );
    $last = array_pop( $items );
    return $items ? implode( ', ', $items ) . ' and ' . $last : (string) $last;
}

function esc_html( $text ): string {
    return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function sanitize_key( $key ): string {
    return strtolower( (string) preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) );
}

function wp_unslash( $value ) {
    return $value;
}

function absint( $value ): int {
    return abs( (int) $value );
}

/** As WordPress reads a list of ids: a comma-separated string or an array, as positive unique ids. */
function wp_parse_id_list( $list ): array {
    if ( ! is_array( $list ) ) {
        $list = explode( ',', (string) $list );
    }
    return array_values( array_unique( array_filter( array_map( 'absint', $list ) ) ) );
}

/** As BuddyPress reads the action of a list screen: the bottom bulk action overrides the top one. */
function bp_admin_list_table_current_bulk_action(): string {
    $action = ! empty( $_REQUEST['action'] ) ? (string) $_REQUEST['action'] : '';
    if ( ! empty( $_REQUEST['action2'] ) && '-1' !== $_REQUEST['action2'] ) {
        $action = (string) $_REQUEST['action2'];
    }
    return $action;
}

function bp_current_user_can( string $capability ): bool {
    return $GLOBALS['gd_can_moderate'] && 'bp_moderate' === $capability;
}

function bp_get_group_name( $group ): string {
    return $group->name;
}

function groups_get_groups( array $args ): array {
    $found = [];
    foreach ( $args['include'] as $id ) {
        if ( isset( $GLOBALS['gd_groups'][ $id ] ) ) {
            $found[] = $GLOBALS['gd_groups'][ $id ];
        }
    }
    return [ 'groups' => $found ];
}

$GLOBALS['gd_groups'] = [];
$GLOBALS['gd_can_moderate'] = true;

function do_action( string $hook, ...$args ): void {
    $GLOBALS['gd_actions'][] = array_merge( [ $hook ], $args );
}

function wp_delete_post( $post_id, $force_delete = false ): bool {
    return true;
}

function iarf_cal_bump_public_cache_version(): void {}

function as_schedule_single_action( int $timestamp, string $hook, array $args = [], string $group = '', bool $unique = false ): int {
    $GLOBALS['gd_scheduled'][] = [ 'hook' => $hook, 'args' => $args, 'group' => $group, 'unique' => $unique ];
    return count( $GLOBALS['gd_scheduled'] );
}

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

/**
 * Stand-in for the normal meeting deletion: it removes the meeting's rows, as the real one does,
 * and can be told to fail in the two ways that matter (primary row left, or only cleanup failed).
 */
// The calendar's copy module records what it is asked to release; its own removal is tested on its own.
final class IARF_Cal_Protected_Media {
    /** @var array<int,array<int,int>> */
    public static array $released = [];

    public static function release_unused_pictures( array $attachment_ids ): void {
        self::$released[] = array_values( $attachment_ids );
    }
}

final class IARF_Meetings_Service {
    public function delete_meeting_of_deleted_group( $meeting ) {
        $id = (int) $meeting->id;
        $GLOBALS['gd_meeting_calls'][] = $id;
        $GLOBALS['gd_meeting_shapes'][] = property_exists( $meeting, 'type_name' );
        $plan = $GLOBALS['gd_meeting_fail'][ $id ] ?? null;
        $mode = null;
        if ( null !== $plan && $plan['times'] > 0 ) {
            $GLOBALS['gd_meeting_fail'][ $id ]['times']--;
            $mode = $plan['mode'];
        }
        if ( 'primary' === $mode ) {
            return new WP_Error( 'meeting_deletion_failed', 'Could not verify meeting deletion.', [ 'retryable' => false ] );
        }

        $pdo = $GLOBALS['wpdb']->pdo;
        $pdo->prepare( 'DELETE FROM wp_iarf_group_meeting_artifacts WHERE meeting_id = ?' )->execute( [ $id ] );
        $pdo->prepare( 'DELETE FROM wp_iarf_group_meeting_participants WHERE meeting_id = ?' )->execute( [ $id ] );
        $pdo->prepare( 'DELETE FROM wp_iarf_group_meetings WHERE id = ?' )->execute( [ $id ] );
        if ( 'cleanup' === $mode ) {
            return new WP_Error( 'meeting_deletion_cleanup_failed', 'The meeting was deleted, but cleanup needs attention.', [ 'primary_deleted' => true ] );
        }
        return [ 'success' => true ];
    }
}

/** An in-memory stand-in for $wpdb with the placeholders and methods these queries use. */
final class GroupDeletionTestDB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public PDO $pdo;

    public function __construct() {
        $this->pdo = new PDO( 'sqlite::memory:', null, null, [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
        foreach ( [
            'CREATE TABLE wp_iarf_group_meetings (id INTEGER PRIMARY KEY, group_id INTEGER, title TEXT, type_id INTEGER)',
            'CREATE TABLE wp_iarf_group_meeting_types (id INTEGER PRIMARY KEY, group_id INTEGER, name TEXT, color TEXT, slug TEXT)',
            'CREATE TABLE wp_iarf_group_meeting_artifacts (id INTEGER PRIMARY KEY AUTOINCREMENT, meeting_id INTEGER, group_id INTEGER)',
            'CREATE TABLE wp_iarf_group_meeting_participants (id INTEGER PRIMARY KEY AUTOINCREMENT, meeting_id INTEGER, group_id INTEGER, user_id INTEGER, status TEXT)',
            'CREATE TABLE wp_iarf_group_meeting_drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER)',
            'CREATE TABLE wp_iarf_meeting_creation_operations (operation_id TEXT PRIMARY KEY, group_id INTEGER)',
            'CREATE TABLE wp_iarf_meeting_reminder_occurrences (id INTEGER PRIMARY KEY AUTOINCREMENT, meeting_id INTEGER, group_id INTEGER)',
            'CREATE TABLE wp_iarf_topic_access (id INTEGER PRIMARY KEY AUTOINCREMENT, group_id INTEGER, topic_title TEXT, user_id INTEGER, granted_by INTEGER, source_activity_id INTEGER, status TEXT, created_at TEXT, updated_at TEXT)',
            'CREATE TABLE wp_iarf_topics_index (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, group_id INTEGER)',
            "CREATE TABLE wp_iarf_cal_events (id INTEGER PRIMARY KEY, working_group_id INTEGER, title TEXT, event_type TEXT NOT NULL DEFAULT 'single', parent_id INTEGER NOT NULL DEFAULT 0, image_id INTEGER NOT NULL DEFAULT 0, wp_post_id INTEGER NOT NULL DEFAULT 0, start_date TEXT)",
            'CREATE TABLE wp_iarf_cal_event_tags (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER)',
            'CREATE TABLE wp_iarf_cal_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER)',
            'CREATE TABLE wp_iarf_cal_worship_links (id INTEGER PRIMARY KEY AUTOINCREMENT, event_id INTEGER)',
            'CREATE TABLE wp_iarf_cal_rosters (id INTEGER PRIMARY KEY, group_id INTEGER)',
            'CREATE TABLE wp_iarf_cal_roster_items (id INTEGER PRIMARY KEY, roster_id INTEGER)',
            'CREATE TABLE wp_iarf_polls (poll_id INTEGER PRIMARY KEY, bp_group_id INTEGER, meeting_id INTEGER)',
            'CREATE TABLE wp_iarf_poll_responses (response_id INTEGER PRIMARY KEY, poll_id INTEGER)',
            'CREATE TABLE wp_iarf_scheduling_poll_response_events (event_id INTEGER PRIMARY KEY, poll_id INTEGER, bp_group_id INTEGER)',
            'CREATE TABLE wp_iarf_poll_completion_outbox (id INTEGER PRIMARY KEY, poll_id INTEGER)',
        ] as $sql ) {
            $this->pdo->exec( $sql );
        }
    }

    public function prepare( string $sql, ...$args ): string {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) {
            $args = $args[0];
        }
        $index = 0;
        return (string) preg_replace_callback( '/%[dsi]/', function ( array $match ) use ( $args, &$index ): string {
            $value = $args[ $index++ ];
            return match ( $match[0] ) {
                '%d' => (string) (int) $value,
                '%i' => '"' . str_replace( '"', '""', (string) $value ) . '"',
                default => $this->pdo->quote( (string) $value ),
            };
        }, $sql );
    }

    public function get_var( string $sql ) {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_NUM );
        return $row ? $row[0] : null;
    }

    public function get_row( string $sql ) {
        $row = $this->pdo->query( $sql )->fetch( PDO::FETCH_OBJ );
        return $row ?: null;
    }

    public function get_col( string $sql ): array {
        return array_map( static fn( $row ) => $row[0], $this->pdo->query( $sql )->fetchAll( PDO::FETCH_NUM ) );
    }

    public function query( string $sql ): int {
        return $this->pdo->exec( $sql );
    }

    public function delete( string $table, array $where, array $formats = [] ): int {
        $conditions = [];
        $values = [];
        foreach ( $where as $column => $value ) {
            $conditions[] = $column . ' = ?';
            $values[] = $value;
        }
        $statement = $this->pdo->prepare( 'DELETE FROM ' . $table . ' WHERE ' . implode( ' AND ', $conditions ) );
        $statement->execute( $values );
        return $statement->rowCount();
    }
}

function group_deletion_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Group deletion test failed: {$message}\n" );
        exit( 1 );
    }
}

function group_deletion_count( string $sql ): int {
    return (int) $GLOBALS['wpdb']->get_var( $sql );
}

/** The ids of the events for which the calendar announced a deletion, in order. */
function group_deletion_event_notices(): array {
    $ids = [];
    foreach ( $GLOBALS['gd_actions'] as $action ) {
        if ( 'iarf_calendar_event_changed' === $action[0] && 'deleted' === $action[2] ) {
            $ids[] = (int) $action[1];
        }
    }
    sort( $ids );
    return $ids;
}

/** The rows of each kind a group owns, counted straight from the tables, as the deletion would find them. */
function group_deletion_snapshot( int $group_id ): array {
    return [
        'meetings' => group_deletion_count( "SELECT COUNT(*) FROM wp_iarf_group_meetings WHERE group_id = {$group_id}" ),
        'events' => group_deletion_count( "SELECT COUNT(*) FROM wp_iarf_cal_events WHERE working_group_id = {$group_id}" ),
        'events_to_come' => group_deletion_count( "SELECT COUNT(*) FROM wp_iarf_cal_events WHERE working_group_id = {$group_id} AND start_date >= '2026-12-25 12:00:00'" ),
        'rosters' => group_deletion_count( "SELECT COUNT(*) FROM wp_iarf_cal_rosters WHERE group_id = {$group_id}" ),
        'polls' => group_deletion_count( "SELECT COUNT(*) FROM wp_iarf_polls WHERE bp_group_id = {$group_id}" ),
        'guests' => group_deletion_count( "SELECT COUNT(DISTINCT user_id) FROM wp_iarf_topic_access WHERE group_id = {$group_id} AND status = 'active'" ),
    ];
}

/** Sets what the confirmation screen reads: $_GET for BuddyPress's own checks, $_REQUEST for its parsing. */
function group_deletion_request( array $request ): void {
    $_GET = $request;
    $_REQUEST = $request;
}

/** What the notice prints on the admin screen, as a string. */
function group_deletion_render(): string {
    ob_start();
    IARF_Group_Deletion_Notice::render();
    return (string) ob_get_clean();
}

/** Two groups: group 3 is deleted; group 4 must come through untouched. */
function group_deletion_seed(): void {
    $GLOBALS['wpdb'] = new GroupDeletionTestDB();
    $GLOBALS['gd_scheduled'] = [];
    $GLOBALS['gd_actions'] = [];
    $GLOBALS['gd_meeting_calls'] = [];
    $GLOBALS['gd_meeting_shapes'] = [];
    $GLOBALS['gd_meeting_fail'] = [];
    $pdo = $GLOBALS['wpdb']->pdo;
    $insert = static function ( string $sql, array $values = [] ) use ( $pdo ): void {
        $pdo->prepare( $sql )->execute( $values );
    };

    $insert( "INSERT INTO wp_iarf_group_meeting_types (id, group_id, name, color, slug) VALUES (1, 3, 'Plenary', '#123456', 'plenary')" );
    $insert( "INSERT INTO wp_iarf_group_meeting_types (id, group_id, name, color, slug) VALUES (2, 4, 'Study', '#654321', 'study')" );
    foreach ( [ [ 21, 3, 1 ], [ 22, 3, 1 ], [ 31, 4, 2 ] ] as [ $meeting_id, $group_id, $type_id ] ) {
        $insert( 'INSERT INTO wp_iarf_group_meetings (id, group_id, title, type_id) VALUES (?, ?, ?, ?)', [ $meeting_id, $group_id, 'Meeting ' . $meeting_id, $type_id ] );
        $insert( 'INSERT INTO wp_iarf_group_meeting_artifacts (meeting_id, group_id) VALUES (?, ?)', [ $meeting_id, $group_id ] );
        $insert( 'INSERT INTO wp_iarf_group_meeting_participants (meeting_id, group_id, user_id, status) VALUES (?, ?, 7, ?)', [ $meeting_id, $group_id, 'invited' ] );
        $insert( 'INSERT INTO wp_iarf_meeting_reminder_occurrences (meeting_id, group_id) VALUES (?, ?)', [ $meeting_id, $group_id ] );
    }
    foreach ( [ 3, 4 ] as $group_id ) {
        $insert( 'INSERT INTO wp_iarf_group_meeting_drafts (group_id) VALUES (?)', [ $group_id ] );
        $insert( 'INSERT INTO wp_iarf_meeting_creation_operations (operation_id, group_id) VALUES (?, ?)', [ 'op-' . $group_id, $group_id ] );
        $insert( "INSERT INTO wp_iarf_topic_access (group_id, topic_title, user_id, granted_by, source_activity_id, status, created_at, updated_at) VALUES (?, 'Topic', 7, 0, 0, 'active', '2026-12-01', '2026-12-01')", [ $group_id ] );
        $insert( "INSERT INTO wp_iarf_topics_index (title, group_id) VALUES ('Topic', ?)", [ $group_id ] );
    }

    // Three more guest rows for group 3: another guest, the first one in a second discussion, and one whose
    // access was withdrawn. The deletion removes every row; the count shown is of people with access, two here.
    $insert( "INSERT INTO wp_iarf_topic_access (group_id, topic_title, user_id, granted_by, source_activity_id, status, created_at, updated_at) VALUES (3, 'Topic B', 8, 0, 0, 'active', '2026-12-01', '2026-12-01')" );
    $insert( "INSERT INTO wp_iarf_topic_access (group_id, topic_title, user_id, granted_by, source_activity_id, status, created_at, updated_at) VALUES (3, 'Topic B', 7, 0, 0, 'active', '2026-12-01', '2026-12-01')" );
    $insert( "INSERT INTO wp_iarf_topic_access (group_id, topic_title, user_id, granted_by, source_activity_id, status, created_at, updated_at) VALUES (3, 'Topic C', 9, 0, 0, 'revoked', '2026-12-01', '2026-12-01')" );

    // More events than one batch, so the at-once pass cannot finish them all in one go. Events 1 to 40
    // start after the test's clock; the others started in 2001.
    for ( $id = 1; $id <= 120; $id++ ) {
        $start = $id <= 40 ? '2099-06-01 10:00:00' : '2001-06-01 10:00:00';
        $insert( 'INSERT INTO wp_iarf_cal_events (id, working_group_id, title, start_date, image_id) VALUES (?, 3, ?, ?, ?)', [ $id, 'Event ' . $id, $start, 1 === $id ? 77 : 0 ] );
    }
    $insert( "INSERT INTO wp_iarf_cal_events (id, working_group_id, title, start_date) VALUES (500, 4, 'Other group', '2099-06-01 10:00:00')" );
    $insert( 'INSERT INTO wp_iarf_cal_events (id, working_group_id, title) VALUES (501, 0, ?)', [ 'Network event' ] );
    foreach ( [ 1, 500 ] as $event_id ) {
        $insert( 'INSERT INTO wp_iarf_cal_event_tags (event_id) VALUES (?)', [ $event_id ] );
        $insert( 'INSERT INTO wp_iarf_cal_notifications (event_id) VALUES (?)', [ $event_id ] );
        $insert( 'INSERT INTO wp_iarf_cal_worship_links (event_id) VALUES (?)', [ $event_id ] );
    }

    // Rosters: group 3 has one with items and sixty more, so its rosters need two batches.
    $insert( 'INSERT INTO wp_iarf_cal_rosters (id, group_id) VALUES (1, 3)' );
    $insert( 'INSERT INTO wp_iarf_cal_roster_items (id, roster_id) VALUES (11, 1)' );
    $insert( 'INSERT INTO wp_iarf_cal_roster_items (id, roster_id) VALUES (12, 1)' );
    for ( $id = 100; $id < 160; $id++ ) {
        $insert( 'INSERT INTO wp_iarf_cal_rosters (id, group_id) VALUES (?, 3)', [ $id ] );
    }
    $insert( 'INSERT INTO wp_iarf_cal_rosters (id, group_id) VALUES (9, 4)' );
    $insert( 'INSERT INTO wp_iarf_cal_roster_items (id, roster_id) VALUES (91, 9)' );

    // Polls: poll 1 is group 3's meeting poll, poll 2 another of group 3's, poll 3 belongs to group 4.
    $insert( 'INSERT INTO wp_iarf_polls (poll_id, bp_group_id, meeting_id) VALUES (1, 3, 21)' );
    $insert( 'INSERT INTO wp_iarf_polls (poll_id, bp_group_id, meeting_id) VALUES (2, 3, 0)' );
    $insert( 'INSERT INTO wp_iarf_polls (poll_id, bp_group_id, meeting_id) VALUES (3, 4, 0)' );
    foreach ( [ [ 1, 1 ], [ 2, 2 ], [ 3, 3 ] ] as [ $response_id, $poll_id ] ) {
        $insert( 'INSERT INTO wp_iarf_poll_responses (response_id, poll_id) VALUES (?, ?)', [ $response_id, $poll_id ] );
    }
    $insert( 'INSERT INTO wp_iarf_scheduling_poll_response_events (event_id, poll_id, bp_group_id) VALUES (1, 1, 3)' );
    $insert( 'INSERT INTO wp_iarf_scheduling_poll_response_events (event_id, poll_id, bp_group_id) VALUES (3, 3, 4)' );
    $insert( 'INSERT INTO wp_iarf_poll_completion_outbox (id, poll_id) VALUES (1, 1)' );
    $insert( 'INSERT INTO wp_iarf_poll_completion_outbox (id, poll_id) VALUES (3, 3)' );
}

/** Assert the group is gone everywhere and group 4 is whole. */
function group_deletion_assert_outcome( string $label ): void {
    $counts = [
        'meetings of group 3' => 'SELECT COUNT(*) FROM wp_iarf_group_meetings WHERE group_id = 3',
        'artifacts of group 3 meetings' => 'SELECT COUNT(*) FROM wp_iarf_group_meeting_artifacts WHERE group_id = 3',
        'participants of group 3 meetings' => 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE group_id = 3',
        'drafts of group 3' => 'SELECT COUNT(*) FROM wp_iarf_group_meeting_drafts WHERE group_id = 3',
        'creation operations of group 3' => 'SELECT COUNT(*) FROM wp_iarf_meeting_creation_operations WHERE group_id = 3',
        'types of group 3' => 'SELECT COUNT(*) FROM wp_iarf_group_meeting_types WHERE group_id = 3',
        'reminders of group 3' => 'SELECT COUNT(*) FROM wp_iarf_meeting_reminder_occurrences WHERE group_id = 3',
        'guests of group 3' => 'SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 3',
        'topic index of group 3' => 'SELECT COUNT(*) FROM wp_iarf_topics_index WHERE group_id = 3',
        'events of group 3' => 'SELECT COUNT(*) FROM wp_iarf_cal_events WHERE working_group_id = 3',
        'tags of a group 3 event' => 'SELECT COUNT(*) FROM wp_iarf_cal_event_tags WHERE event_id = 1',
        'notifications of a group 3 event' => 'SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id = 1',
        'worship links of a group 3 event' => 'SELECT COUNT(*) FROM wp_iarf_cal_worship_links WHERE event_id = 1',
        'rosters of group 3' => 'SELECT COUNT(*) FROM wp_iarf_cal_rosters WHERE group_id = 3',
        'roster items of group 3' => 'SELECT COUNT(*) FROM wp_iarf_cal_roster_items WHERE roster_id IN (1, 100, 101, 102, 103, 104, 105, 106, 107, 108, 109, 110, 111, 112, 113, 114, 115, 116, 117, 118, 119, 120, 121, 122, 123, 124, 125, 126, 127, 128, 129, 130, 131, 132, 133, 134, 135, 136, 137, 138, 139, 140, 141, 142, 143, 144, 145, 146, 147, 148, 149, 150, 151, 152, 153, 154, 155, 156, 157, 158, 159)',
        'polls of group 3' => 'SELECT COUNT(*) FROM wp_iarf_polls WHERE bp_group_id = 3',
        'responses of group 3 polls' => 'SELECT COUNT(*) FROM wp_iarf_poll_responses WHERE poll_id IN (1, 2)',
        'poll events of group 3' => 'SELECT COUNT(*) FROM wp_iarf_scheduling_poll_response_events WHERE bp_group_id = 3',
        'poll outbox of group 3 polls' => 'SELECT COUNT(*) FROM wp_iarf_poll_completion_outbox WHERE poll_id IN (1, 2)',
    ];
    foreach ( $counts as $what => $sql ) {
        group_deletion_assert( 0 === group_deletion_count( $sql ), "{$label}: {$what} remain" );
    }

    $kept = [
        'meeting of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_group_meetings WHERE id = 31', 1 ],
        'artifact of group 4 meeting' => [ 'SELECT COUNT(*) FROM wp_iarf_group_meeting_artifacts WHERE meeting_id = 31', 1 ],
        'participant of group 4 meeting' => [ 'SELECT COUNT(*) FROM wp_iarf_group_meeting_participants WHERE meeting_id = 31', 1 ],
        'reminder of group 4 meeting' => [ 'SELECT COUNT(*) FROM wp_iarf_meeting_reminder_occurrences WHERE group_id = 4', 1 ],
        'draft of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_group_meeting_drafts WHERE group_id = 4', 1 ],
        'creation operation of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_meeting_creation_operations WHERE group_id = 4', 1 ],
        'type of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_group_meeting_types WHERE group_id = 4', 1 ],
        'guest of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_topic_access WHERE group_id = 4', 1 ],
        'topic index of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_topics_index WHERE group_id = 4', 1 ],
        'event of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_events WHERE id = 500', 1 ],
        'tags of the group 4 event' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_event_tags WHERE event_id = 500', 1 ],
        'notifications of the group 4 event' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_notifications WHERE event_id = 500', 1 ],
        'worship links of the group 4 event' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_worship_links WHERE event_id = 500', 1 ],
        'network event with no group' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_events WHERE id = 501', 1 ],
        'roster of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_rosters WHERE group_id = 4', 1 ],
        'roster item of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_cal_roster_items WHERE roster_id = 9', 1 ],
        'poll of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_polls WHERE bp_group_id = 4', 1 ],
        'response of group 4 poll' => [ 'SELECT COUNT(*) FROM wp_iarf_poll_responses WHERE poll_id = 3', 1 ],
        'poll event of group 4' => [ 'SELECT COUNT(*) FROM wp_iarf_scheduling_poll_response_events WHERE bp_group_id = 4', 1 ],
        'poll outbox of group 4 poll' => [ 'SELECT COUNT(*) FROM wp_iarf_poll_completion_outbox WHERE poll_id = 3', 1 ],
    ];
    foreach ( $kept as $what => [ $sql, $expected ] ) {
        group_deletion_assert( $expected === group_deletion_count( $sql ), "{$label}: {$what} was removed" );
    }
}

/** Run every queued action until none is left, as the queue runner would; the limit catches a loop. */
function group_deletion_drain_queue( string $label ): int {
    $runs = 0;
    while ( $GLOBALS['gd_scheduled'] ) {
        group_deletion_assert( ++$runs < 500, "{$label}: the queued work does not finish" );
        $action = array_shift( $GLOBALS['gd_scheduled'] );
        group_deletion_assert( IARF_Group_Deletion_Service::JOB_HOOK === $action['hook'], "{$label}: the queued action has the job's hook" );
        group_deletion_assert( 'iarf-network-groups' === $action['group'], "{$label}: the queued action is in the network's group" );
        group_deletion_assert( 3 === $action['args'][0], "{$label}: every queued action is keyed by the deleted group's id" );
        IARF_Group_Deletion_Service::run_remainder( ...$action['args'] );
    }
    return $runs;
}

if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/topic-access-core.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-meeting-read-store.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/modules/events/calendar/includes/class-iarf-cal-database.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-deletion-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-group-deletion-notice.php';

// The hooks: the group is handled once BuddyPress has deleted it, and the job has its own hook.
IARF_Group_Deletion_Service::register_hooks();
$hooks = array_map( static fn( $args ) => $args[0], $GLOBALS['gd_hooks'] );
group_deletion_assert( in_array( 'groups_delete_group', $hooks, true ), 'the group is handled when BuddyPress has deleted it' );
group_deletion_assert( in_array( IARF_Group_Deletion_Service::JOB_HOOK, $hooks, true ), 'the remainder has a job hook' );

// 1. Everything within the time budget: one run, nothing queued.
group_deletion_seed();
IARF_Group_Deletion_Service::on_group_deleted( 3 );
group_deletion_assert( [] === $GLOBALS['gd_scheduled'], 'a group that fits the time budget needs no queued work' );
group_deletion_assert( [ 21, 22 ] === $GLOBALS['gd_meeting_calls'], 'every meeting of the group goes through the normal meeting deletion' );
group_deletion_assert( ! in_array( false, $GLOBALS['gd_meeting_shapes'], true ), 'each meeting reaches the deletion in the shape a normal meeting read gives' );
group_deletion_assert( range( 1, 120 ) === group_deletion_event_notices(), 'the calendar is told of each of the group\'s events being deleted, and of no other' );
group_deletion_assert( in_array( 77, array_merge( ...IARF_Cal_Protected_Media::$released ), true ), 'a deleted group\'s event releases its picture to the calendar copy module' );
group_deletion_assert_outcome( 'within the budget' );

// 2. Over the budget: one batch at once, then the rest queued and finished by the job.
group_deletion_seed();
IARF_Group_Deletion_Service::$time_budget = 0;
IARF_Group_Deletion_Service::on_group_deleted( 3 );
group_deletion_assert( count( $GLOBALS['gd_scheduled'] ) === 1, 'the first batch runs at once and the rest is queued' );
group_deletion_assert( [ 3, 'events', 0, 0 ] === $GLOBALS['gd_scheduled'][0]['args'], 'the queued work starts where the first pass stopped' );
$runs = group_deletion_drain_queue( 'queued' );
group_deletion_assert( $runs >= 6, 'the queued batches are separate runs' );
group_deletion_assert( range( 1, 120 ) === group_deletion_event_notices(), 'the queued batches tell the calendar of each event once' );
group_deletion_assert_outcome( 'after the queue' );

// 3. A repeat finds nothing left to delete and touches no other group.
IARF_Group_Deletion_Service::run_remainder( 3, 'meetings', 0 );
group_deletion_drain_queue( 'repeat' );
group_deletion_assert_outcome( 'after a repeat' );
IARF_Group_Deletion_Service::$time_budget = 15;

// 4. A meeting that cannot be deleted is tried again a few times, then left and reported.
group_deletion_seed();
$GLOBALS['gd_meeting_fail'][22] = [ 'mode' => 'primary', 'times' => 99 ];
IARF_Group_Deletion_Service::on_group_deleted( 3 );
group_deletion_drain_queue( 'stubborn meeting' );
group_deletion_assert( 3 === count( array_filter( $GLOBALS['gd_meeting_calls'], static fn( $id ) => 22 === $id ) ), 'a meeting that keeps failing is tried three times in all' );
group_deletion_assert( 1 === group_deletion_count( 'SELECT COUNT(*) FROM wp_iarf_group_meetings WHERE id = 22' ), 'a meeting that could not be deleted is left for the owner to see' );
group_deletion_assert( 0 === group_deletion_count( 'SELECT COUNT(*) FROM wp_iarf_cal_events WHERE working_group_id = 3' ), 'a failing meeting does not stop the events from going' );

// 5. A meeting that fails once is deleted by its retry.
group_deletion_seed();
$GLOBALS['gd_meeting_fail'][22] = [ 'mode' => 'primary', 'times' => 1 ];
IARF_Group_Deletion_Service::on_group_deleted( 3 );
group_deletion_drain_queue( 'retried meeting' );
group_deletion_assert( 0 === group_deletion_count( 'SELECT COUNT(*) FROM wp_iarf_group_meetings WHERE group_id = 3' ), 'a meeting whose retry succeeds is deleted' );
group_deletion_assert( [ 21, 22, 22 ] === $GLOBALS['gd_meeting_calls'], 'the retry runs for the meeting that failed' );

// 6. A meeting whose own row is gone but whose cleanup failed is reported, not retried.
group_deletion_seed();
$GLOBALS['gd_meeting_fail'][21] = [ 'mode' => 'cleanup', 'times' => 99 ];
IARF_Group_Deletion_Service::on_group_deleted( 3 );
group_deletion_assert( [] === $GLOBALS['gd_scheduled'], 'a meeting that is gone is not retried when only its cleanup failed' );
group_deletion_assert( 0 === group_deletion_count( 'SELECT COUNT(*) FROM wp_iarf_group_meetings WHERE group_id = 3' ), 'a meeting whose cleanup failed is still removed' );

// 7. The counts shown for a group are the rows the deletion then removes, kind by kind.
group_deletion_seed();
$expected = [ 'meetings' => 2, 'events' => 120, 'events_to_come' => 40, 'rosters' => 61, 'polls' => 2, 'guests' => 2 ];
group_deletion_assert( $expected === IARF_Group_Deletion_Service::impact( 3 ), 'the counts are the rows of each kind that group 3 owns' );
group_deletion_assert( [ 'meetings' => 1, 'events' => 1, 'events_to_come' => 1, 'rosters' => 1, 'polls' => 1, 'guests' => 1 ] === IARF_Group_Deletion_Service::impact( 4 ), 'the counts for group 4 are its own rows' );
group_deletion_assert( 0 === array_sum( IARF_Group_Deletion_Service::impact( 0 ) ), 'no group id counts anything' );
$before = group_deletion_snapshot( 3 );
$before_other = group_deletion_snapshot( 4 );
group_deletion_assert( $expected === $before, 'the rows in the database match the counts before anything is deleted' );
IARF_Group_Deletion_Service::on_group_deleted( 3 );
$after = group_deletion_snapshot( 3 );
foreach ( $expected as $kind => $count ) {
    group_deletion_assert( $before[ $kind ] - $after[ $kind ] === $count, "the deletion removes exactly the {$kind} that the count reported" );
}
group_deletion_assert( 0 === array_sum( $after ), 'nothing of the group is left after the deletion' );
group_deletion_assert( $before_other === group_deletion_snapshot( 4 ), 'the deletion leaves the other group as it was' );

// 8. The confirmation screen lists what goes, group by group, with the numbers, and deletes nothing.
group_deletion_seed();
$GLOBALS['gd_groups'] = [
    3 => (object) [ 'id' => 3, 'name' => 'Garden' ],
    4 => (object) [ 'id' => 4, 'name' => 'Tea & <Cake>' ],
    5 => (object) [ 'id' => 5, 'name' => 'Empty' ],
];
$GLOBALS['gd_can_moderate'] = true;
$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_iarf_cal_rosters WHERE group_id = 4' );
group_deletion_request( [ 'page' => 'bp-groups', 'action' => 'delete', 'gid' => '3,4,5,999' ] );
$before = group_deletion_snapshot( 3 );
$html = group_deletion_render();
group_deletion_assert( str_contains( $html, 'notice-warning' ), 'the confirmation screen shows a warning notice' );
group_deletion_assert( 3 === substr_count( $html, '<li>' ), 'each group that exists gets one line, and an id that is no group gets none' );
group_deletion_assert( str_contains( $html, '<li>Garden has 2 meetings, 120 calendar events (40 still to come), 61 rosters, 2 polls and 2 guests.</li>' ), 'the line for a group gives its numbers' );
group_deletion_assert( str_contains( $html, '<li>Tea &amp; &lt;Cake&gt; has 1 meeting, 1 calendar event (1 still to come), 1 poll and 1 guest.</li>' ), 'the group name is escaped, and a count of zero is left out of the line' );
group_deletion_assert( str_contains( $html, '<li>Empty has no meetings, calendar events, rosters, polls or guests.</li>' ), 'a group with nothing to remove gets one line that says so' );
group_deletion_assert( str_contains( $html, 'The posts and these records are deleted for good, and files in the group' ) && str_contains( $html, 'Google Drive folder stay in Google.' ), 'the closing sentence says the posts and records go for good, and the Drive files stay' );
group_deletion_assert( ! str_contains( $html, '<Cake>' ), 'the group name is not printed as markup' );
group_deletion_assert( $before === group_deletion_snapshot( 3 ), 'the confirmation screen deletes nothing' );
group_deletion_request( [ 'page' => 'bp-groups', 'action' => '-1', 'action2' => 'delete', 'gid' => [ '3', '4' ] ] );
group_deletion_assert( 2 === substr_count( group_deletion_render(), '<li>' ), 'a bulk delete from the list names each of its groups' );

// 9. Any other page shows nothing, and so does the confirmation for someone who may not delete groups.
$other_pages = [
    'the delete is submitted' => [ 'page' => 'bp-groups', 'action' => 'do_delete', 'gid' => '3' ],
    'the group is edited' => [ 'page' => 'bp-groups', 'action' => 'edit', 'gid' => '3' ],
    'another admin page is open' => [ 'page' => 'bp-members', 'action' => 'delete', 'gid' => '3' ],
    'no group is named' => [ 'page' => 'bp-groups', 'action' => 'delete' ],
];
foreach ( $other_pages as $label => $request ) {
    group_deletion_request( $request );
    group_deletion_assert( '' === group_deletion_render(), "nothing is shown when {$label}" );
}
$GLOBALS['gd_can_moderate'] = false;
group_deletion_request( [ 'page' => 'bp-groups', 'action' => 'delete', 'gid' => '3' ] );
group_deletion_assert( '' === group_deletion_render(), 'a person who may not delete groups sees no notice' );
$GLOBALS['gd_can_moderate'] = true;
IARF_Group_Deletion_Notice::register_hooks();
$hooks = array_map( static fn( $args ) => $args[0], $GLOBALS['gd_hooks'] );
group_deletion_assert( in_array( 'admin_notices', $hooks, true ), 'the notice is shown with the admin notices' );

echo "Group deletion test passed.\n";
