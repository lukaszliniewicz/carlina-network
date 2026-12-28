<?php

declare(strict_types=1);

/*
 * Isolated persistence fixture for the real Meetings service and command
 * store. The database and BuddyPress/Zoom side-effect boundaries are local
 * doubles; no provider, WordPress installation, or live database is used.
 * Run with: php tests/meeting_command_persistence_test.php
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );

$meetingCommandRoot = getenv( 'IARF_MEETING_COMMAND_TEST_ROOT' );
if ( ! is_string( $meetingCommandRoot ) || '' === $meetingCommandRoot ) {
    $meetingCommandRoot = dirname( __DIR__ );
}
$meetingCommandRoot = realpath( $meetingCommandRoot ) ?: $meetingCommandRoot;
$meetingCommandCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $meetingCommandArg ) {
    if ( str_starts_with( $meetingCommandArg, '--case=' ) ) {
        $meetingCommandCase = substr( $meetingCommandArg, 7 );
    }
}
if ( 'all' === $meetingCommandCase ) {
    $environmentCase = getenv( 'IARF_MEETING_COMMAND_CASE' );
    if ( is_string( $environmentCase ) && '' !== $environmentCase ) $meetingCommandCase = $environmentCase;
}

if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $meetingCommandRoot, '/\\' ) . DIRECTORY_SEPARATOR );

class Meeting_Command_Fixture_Error {
    public function __construct(
        private string $code = '',
        private string $message = '',
        private mixed $data = null
    ) {}

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}

if ( ! class_exists( 'WP_Error', false ) ) {
    class WP_Error extends Meeting_Command_Fixture_Error {}
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false { return json_encode( $value, $flags, $depth ); }
/** Stand-in for WordPress's paragraph function: blank lines split paragraphs, and text that is already a paragraph is left as it is. */
function wpautop( string $text ): string {
	if ( str_starts_with( trim( $text ), '<p' ) ) return $text;
	$paragraphs = preg_split( "/\n\s*\n/", trim( $text ) ) ?: [];
	return implode( "\n", array_map( static fn( string $paragraph ): string => '<p>' . $paragraph . '</p>', $paragraphs ) );
}
if ( ! function_exists( '__' ) ) { function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; } }
function wp_generate_uuid4(): string { return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( random_bytes( 16 ) ), 4 ) ); }
function wp_slash( mixed $value ): mixed { return is_string( $value ) ? addslashes( $value ) : $value; }
function wp_cache_delete( mixed $key, string $group = '' ): bool {
    $GLOBALS['meeting_command_effects']['cache_deletes'][] = [ 'key' => $key, 'group' => $group ];
    return true;
}
function get_current_user_id(): int { return (int) ( $GLOBALS['meeting_command_actor'] ?? 77 ); }
function wp_set_current_user( int $userId ): object {
    $GLOBALS['meeting_command_actor'] = $userId;
    return (object) [ 'ID' => $userId ];
}
function user_can( int $userId, string $capability ): bool { return false; }
function sanitize_key( mixed $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?? ''; }
function sanitize_text_field( mixed $value ): string { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ?? '' ); }
function wp_kses_post( mixed $value ): string { return (string) $value; }
function esc_url_raw( mixed $value ): string { return (string) $value; }
function esc_url( mixed $value ): string { return (string) $value; }
function esc_html( mixed $value ): string { return htmlspecialchars( (string) $value, ENT_QUOTES ); }
function wp_strip_all_tags( mixed $value ): string { return strip_tags( (string) $value ); }
function current_time( string $type, bool $gmt = false ): mixed {
    return 'timestamp' === $type ? 1791032400 : '2026-10-03 12:00:00';
}
function iarf_default_iana_timezone(): string { return 'UTC'; }
function iarf_is_valid_iana_timezone( mixed $timezone ): bool {
    return is_string( $timezone ) && in_array( $timezone, timezone_identifiers_list(), true );
}
function iarf_meetings_user_can_manage_group( int $userId, int $groupId ): bool {
    return 77 === $userId && in_array( $groupId, [ 5, 6 ], true );
}
function iarf_meetings_user_can_view_group( int $userId, int $groupId ): bool { return true; }
function groups_get_groupmeta( int $groupId, string $key, bool $single = true ): mixed {
    return 'iarf_forum_themes' === $key ? [] : '1';
}
function groups_get_group( array $args ): object {
    $groupId = (int) ( $args['group_id'] ?? 0 );
    return (object) [ 'id' => $groupId, 'name' => 'Fixture group ' . $groupId ];
}
function buddypress(): ?object { return (object) [ 'activity' => (object) [ 'table_name' => 'wp_bp_activity', 'table_name_meta' => 'wp_bp_activity_meta' ] ]; }
function bp_core_get_userlink( int $userId ): string { return '<a href="/member/' . $userId . '">Member</a>'; }
function bp_get_group_url( object $group ): string { return '/groups/' . (int) $group->id . '/'; }
function iarf_normalize_meeting_republish_occurrence_key( $occurrenceKey ): string {
    if ( ! is_string( $occurrenceKey ) ) return '';
    $occurrenceKey = trim( $occurrenceKey );
    return strlen( $occurrenceKey ) >= 16 && strlen( $occurrenceKey ) <= 128 && preg_match( '/\A[A-Za-z0-9][A-Za-z0-9_-]*\z/', $occurrenceKey ) ? $occurrenceKey : '';
}
function iarf_meeting_schedule_delivery_identity( int $meetingId, string $startAt, string $announcement, string $occurrenceKey = '' ): array {
    $identity = [ 'meeting_id' => $meetingId, 'start_at' => $startAt, 'announcement_sha256' => hash( 'sha256', $announcement ) ];
    if ( '' !== iarf_normalize_meeting_republish_occurrence_key( $occurrenceKey ) ) $identity['occurrence_key'] = iarf_normalize_meeting_republish_occurrence_key( $occurrenceKey );
    return $identity;
}
function iarf_activity_notification_occurrence_context_version(): int { return 3; }
function iarf_schedule_activity_notification_action( string $hook, int $activityId, int $arg2 = 0, int $arg3 = 0, array $context = [] ): bool {
    $GLOBALS['meeting_command_effects']['notifications'][] = [ 'hook' => $hook, 'activity_id' => $activityId ];
    $GLOBALS['meeting_command_effects']['schedule_occurrence_keys'][] = (string) ( $context['occurrence_key'] ?? '' );
    return true;
}
function bp_activity_get( array $args = [] ): array { return [ 'activities' => [] ]; }
function bp_activity_add( array $args ): int {
    $id = ++$GLOBALS['meeting_command_effects']['next_activity_id'];
    $row = (object) array_merge( [ 'id' => $id, 'date_recorded' => current_time( 'mysql' ), 'hide_sitewide' => 0 ], $args );
    $GLOBALS['meeting_command_effects']['activities'][$id] = clone $row;
    $GLOBALS['wpdb']->activities[$id] = clone $row;
    $GLOBALS['meeting_command_effects']['activity_adds'][] = $id;
    return $id;
}
function bp_activity_delete( array $args ): bool { return true; }
function bp_activity_update_meta( int $activityId, string $key, mixed $value ): bool {
    if ( is_string( $value ) ) $value = stripslashes( $value );
    $GLOBALS['meeting_command_effects']['activity_meta'][$activityId][$key] = $value;
    return true;
}
function bp_activity_delete_meta( int $activityId, string $key ): bool {
    unset( $GLOBALS['meeting_command_effects']['activity_meta'][$activityId][$key] );
    return true;
}
function bp_activity_get_meta( int $activityId, string $key, bool $single = true ): mixed {
    return $GLOBALS['meeting_command_effects']['activity_meta'][$activityId][$key] ?? '';
}
function do_action( string $hook, mixed ...$args ): void {
    $GLOBALS['meeting_command_effects']['hooks'][] = [ 'hook' => $hook, 'args' => $args ];
}
function iarf_trigger_index_sync_for_activity( int $activityId ): void {
    $GLOBALS['meeting_command_effects']['index_sync'][] = $activityId;
}

class Meeting_Command_Fixture_REST_Request {
    private array $params = [];
    public function __construct( public string $method, public string $route ) {}
    public function set_param( string $key, mixed $value ): void { $this->params[$key] = $value; }
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
    class WP_REST_Request extends Meeting_Command_Fixture_REST_Request {}
}

final class Meeting_Command_Fixture_REST_Response {
    public function __construct( private array $data, private ?WP_Error $error = null ) {}
    public function is_error(): bool { return null !== $this->error; }
    public function as_error(): ?WP_Error { return $this->error; }
    public function get_data(): array { return $this->data; }
}

if ( ! class_exists( 'IARF_Events_Service', false ) ) {
    final class IARF_Events_Service {
        public static function find_event_by_source( string $type, int $sourceId, int $subId, int $eventId = 0 ): int {
            $GLOBALS['meeting_command_effects']['calendar_calls'][] = [ 'method' => 'find', 'source_type' => $type ];
            return 0;
        }
        public static function dispatch_request( WP_REST_Request $request ): Meeting_Command_Fixture_REST_Response {
            $GLOBALS['meeting_command_effects']['calendar_calls'][] = [ 'method' => $request->method, 'route' => $request->route ];
            if ( ! empty( $GLOBALS['meeting_command_calendar_fail'] ) ) return new Meeting_Command_Fixture_REST_Response( [], new WP_Error( 'calendar_unavailable', 'The calendar could not be updated just now.' ) );
            return new Meeting_Command_Fixture_REST_Response( [ 'id' => 9901 ] );
        }
    }
}

class Meeting_Command_Fixture_Activity {
    public int $id;
    public int $user_id = 77;
    public int $item_id = 5;
    public int $secondary_item_id = 41;
    public int $hide_sitewide = 0;
    public string $component = 'groups';
    public string $type = 'new_group_meeting';
    public string $content = '';
    public string $action = '';
    public string $date_recorded = '2026-10-03 12:00:00';

    public function __construct( int $activityId ) {
        $this->id = isset( $GLOBALS['meeting_command_effects']['activities'][$activityId] ) ? $activityId : 0;
        if ( $this->id > 0 ) {
            $stored = $GLOBALS['meeting_command_effects']['activities'][$activityId];
            $this->user_id = (int) ( $stored->user_id ?? 77 );
            $this->item_id = (int) ( $stored->item_id ?? 5 );
            $this->secondary_item_id = (int) ( $stored->secondary_item_id ?? 41 );
            $this->hide_sitewide = (int) ( $stored->hide_sitewide ?? 0 );
            $this->component = (string) ( $stored->component ?? 'groups' );
            $this->type = (string) ( $stored->type ?? 'new_group_meeting' );
            $this->content = (string) ( $stored->content ?? '' );
            $this->action = (string) ( $stored->action ?? '' );
            $this->date_recorded = (string) ( $stored->date_recorded ?? $this->date_recorded );
        }
    }

    public function save(): bool {
        if ( $this->id < 1 ) return false;
        $GLOBALS['meeting_command_effects']['activity_saves'][] = $this->id;
        $row = (object) [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'component' => $this->component,
            'type' => $this->type,
            'item_id' => $this->item_id,
            'secondary_item_id' => $this->secondary_item_id,
            'hide_sitewide' => $this->hide_sitewide,
            'content' => $this->content,
            'action' => $this->action,
            'date_recorded' => $this->date_recorded,
        ];
        $GLOBALS['meeting_command_effects']['activities'][$this->id] = clone $row;
        $GLOBALS['wpdb']->activities[$this->id] = clone $row;
        return true;
    }
}

if ( ! class_exists( 'BP_Activity_Activity', false ) ) {
    class BP_Activity_Activity extends Meeting_Command_Fixture_Activity {}
}

/**
 * A predicate-aware wpdb double. Query filtering follows predicates actually
 * emitted in SQL; update matching follows exactly the supplied WHERE array.
 */
final class Meeting_Command_Fixture_DB {
    public string $prefix = 'wp_';
    private array $named_locks = [];
    private int $connection_id = 701;
    public string $last_error = '';
    public array $meetings = [];
    public array $polls = [];
    public array $activities = [];
    public array $artifacts = [];
    public array $queries = [];
    public array $updates = [];
    public array $prepared = [];
    public array $read_modes = [];
    public array $poll_modes = [];
    public string $update_mode = 'normal';
    public string $update_error = '';
    public $before_update = null;
    public $after_update = null;
    public int $read_count = 0;
    public int $poll_read_count = 0;
    public int $transaction_starts = 0;
    public int $transaction_commits = 0;

    public function __construct( array $meetings = [] ) {
        foreach ( $meetings as $row ) $this->meetings[(int) $row->id] = clone $row;
    }

    public function prepare( string $query, mixed ...$args ): string {
        $originalArgs = $args;
        if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = $args[0];
        $this->prepared[] = [ 'query' => $query, 'args' => $args ?: $originalArgs ];
        $position = 0;
        return preg_replace_callback( '/(?<!%)%([dfsi])/', static function( array $match ) use ( $args, &$position ): string {
            $value = $args[$position] ?? null;
            $position++;
            if ( 'i' === $match[1] ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            if ( 'd' === $match[1] ) return (string) (int) $value;
            if ( 'f' === $match[1] ) return (string) (float) $value;
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query ) ?? $query;
    }

    public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }

    private function named_lock_name( string $query ): string {
        if ( ! preg_match( "/(?:GET_LOCK|RELEASE_LOCK|IS_USED_LOCK)\\('((?:''|[^'])*)'/", $query, $match ) ) {
            throw new RuntimeException( 'Unsupported fixture named-lock query' );
        }
        return str_replace( "''", "'", $match[1] );
    }

    private function from_table( string $query ): string {
        if ( preg_match( '/\bFROM\s+`?([a-zA-Z0-9_]+)`?/i', $query, $match ) ) return $match[1];
        return '';
    }

    private function format_row( mixed $row, mixed $output ): mixed {
        if ( null === $row ) return null;
        if ( ARRAY_A === $output && is_object( $row ) ) return (array) $row;
        if ( ARRAY_A !== $output && is_array( $row ) ) return (object) $row;
        return $row;
    }

    private function format_rows( array $rows, mixed $output ): array {
        return array_map( fn( mixed $row ): mixed => $this->format_row( $row, $output ), $rows );
    }

    private function matching_meta_rows( string $query ): array {
        if ( ! preg_match( '/\bactivity_id\s*=\s*(\d+)/i', $query, $activityMatch )
            || ! preg_match( "/\bmeta_key\s*=\s*'((?:''|[^'])*)'/i", $query, $keyMatch )
            || ! preg_match( '/^\s*SELECT\s+meta_value\s+FROM\s+/i', $query ) ) {
            throw new RuntimeException( 'Unsupported fixture activity metadata query' );
        }
        $activityId = (int) $activityMatch[1];
        $metaKey = str_replace( "''", "'", $keyMatch[1] );
        $metadata = $GLOBALS['meeting_command_effects']['activity_meta'][$activityId] ?? [];
        if ( ! is_array( $metadata ) || ! array_key_exists( $metaKey, $metadata ) ) return [];
        return [ (object) [ 'meta_value' => $metadata[$metaKey] ] ];
    }

    private function matching_topic_roots( string $query ): array {
        if ( ! preg_match( '/^\s*SELECT\s+DISTINCT\s+a\.id\s+FROM\s+/i', $query )
            || ! preg_match( '/\bJOIN\s+`?[a-zA-Z0-9_]*bp_activity_meta`?\s+m\s+ON\s+m\.activity_id\s*=\s*a\.id/i', $query )
            || ! preg_match( "/\bm\.meta_key\s*=\s*'((?:''|[^'])*)'/i", $query, $keyMatch )
            || ! preg_match( '/\bm\.meta_value\s+IN\s*\(([^)]*)\)/i', $query, $valuesMatch )
            || ! preg_match_all( "/'((?:''|[^'])*)'/", $valuesMatch[1], $titleMatches ) ) {
            throw new RuntimeException( 'Unsupported fixture activity topic discovery query' );
        }
        $metaKey = str_replace( "''", "'", $keyMatch[1] );
        $titles = array_map( static fn( string $value ): string => str_replace( "''", "'", $value ), $titleMatches[1] );
        $roots = [];
        foreach ( $this->matching_rows( $this->activities, $query, 'a' ) as $activity ) {
            $activityId = (int) ( $activity->id ?? 0 );
            $metadata = $GLOBALS['meeting_command_effects']['activity_meta'][$activityId] ?? [];
            if ( ! is_array( $metadata ) || ! array_key_exists( $metaKey, $metadata ) ) continue;
            if ( in_array( (string) $metadata[$metaKey], $titles, true ) ) $roots[$activityId] = (object) [ 'id' => $activityId ];
        }
        return array_values( $roots );
    }

    public function get_row( string $query, mixed $output = null ): mixed {
        $this->queries[] = [ 'method' => 'get_row', 'sql' => $query ];
        $this->last_error = '';
        if ( str_contains( $query, 'IS_USED_LOCK(' ) ) {
            $name = $this->named_lock_name( $query );
            return [ 'owner' => $this->named_locks[$name] ?? null, 'connection' => $this->connection_id ];
        }
        $this->read_count++;
        if ( str_contains( $query, 'iarf_group_meeting_artifacts' ) ) {
            foreach ( $this->matching_rows( $this->artifacts, $query, 'a' ) as $row ) return clone $row;
            return null;
        }
        $fromTable = $this->from_table( $query );
        if ( str_ends_with( $fromTable, 'bp_activity_meta' ) ) return null;
        if ( str_ends_with( $fromTable, 'bp_activity' ) ) {
            foreach ( $this->matching_rows( $this->activities, $query, '' ) as $row ) return $this->format_row( clone $row, $output );
            return null;
        }
        if ( ! str_contains( $query, 'iarf_group_meetings' ) ) return null;
        if ( $this->read_modes ) return $this->take_read_mode();
        foreach ( $this->matching_rows( $this->meetings, $query, 'm' ) as $row ) return $this->format_row( clone $row, $output );
        return null;
    }

    public function get_results( string $query, mixed $output = null ): mixed {
        $this->queries[] = [ 'method' => 'get_results', 'sql' => $query ];
        $this->last_error = '';
        $this->read_count++;
        if ( str_contains( $query, 'iarf_group_meeting_artifacts' ) ) {
            return $this->format_rows( $this->matching_rows( $this->artifacts, $query, 'a' ), $output );
        }
        $fromTable = $this->from_table( $query );
        if ( str_ends_with( $fromTable, 'bp_activity_meta' ) ) return $this->format_rows( $this->matching_meta_rows( $query ), $output );
        if ( str_ends_with( $fromTable, 'bp_activity' ) ) {
            if ( preg_match( '/\bJOIN\s+`?[a-zA-Z0-9_]*bp_activity_meta`?\s+m\s+ON\s+/i', $query ) ) {
                return $this->format_rows( $this->matching_topic_roots( $query ), $output );
            }
            return $this->format_rows( $this->matching_rows( $this->activities, $query, '' ), $output );
        }
        if ( str_contains( $query, 'iarf_group_meetings' ) ) {
            return $this->format_rows( $this->matching_rows( $this->meetings, $query, 'm' ), $output );
        }
        return [];
    }

    public function get_var( string $query ): mixed {
        $this->queries[] = [ 'method' => 'get_var', 'sql' => $query ];
        $this->last_error = '';
        if ( str_contains( $query, 'GET_LOCK(' ) ) {
            $this->named_locks[$this->named_lock_name( $query )] = $this->connection_id;
            return 1;
        }
        if ( str_contains( $query, 'RELEASE_LOCK(' ) ) {
            $name = $this->named_lock_name( $query );
            if ( ! isset( $this->named_locks[$name] ) ) return null;
            unset( $this->named_locks[$name] );
            return 1;
        }
        if ( str_contains( $query, 'FROM wp_iarf_polls' ) && str_contains( $query, 'SELECT status' ) ) {
            $this->poll_read_count++;
            if ( $this->poll_modes ) {
                $mode = array_shift( $this->poll_modes );
                $this->last_error = (string) ( $mode['error'] ?? '' );
                if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private poll driver failure' );
                return $mode['result'] ?? null;
            }
            $pollId = $this->sql_integer( $query, 'poll_id' );
            $meetingId = $this->sql_integer( $query, 'meeting_id' );
            $poll = $this->polls[$pollId] ?? null;
            if ( ! $poll || (int) ( $poll->meeting_id ?? 0 ) !== $meetingId ) return null;
            return $poll->status ?? null;
        }
        if ( str_ends_with( $this->from_table( $query ), 'bp_activity' ) ) {
            $this->read_count++;
            foreach ( $this->matching_rows( $this->activities, $query, '' ) as $row ) {
                if ( preg_match( '/SELECT\s+`?([a-z_][a-z0-9_]*)`?/i', $query, $selected ) && property_exists( $row, $selected[1] ) ) return $row->{$selected[1]};
                return $row->id ?? null;
            }
            return null;
        }
        return null;
    }

    public function update( string $table, array $data, array $where ): mixed {
        $mode = $this->update_mode;
        $this->update_mode = 'normal';
        $record = [ 'table' => $table, 'data' => $data, 'where' => $where, 'mode' => $mode, 'sql' => '' ];
        $this->updates[] = $record;
        $this->last_error = '';
        if ( is_callable( $this->before_update ) ) {
            $callback = $this->before_update;
            $this->before_update = null;
            $callback( $this, $table, $data, $where );
        }
        $result = $this->apply_update( $table, $data, $where, $mode );
        $this->updates[array_key_last( $this->updates )]['result'] = $result;
        return $result;
    }

    private function apply_update( string $table, array $data, array $where, string $mode ): mixed {
        if ( 'throw' === $mode ) throw new RuntimeException( 'private command driver exception' );
        if ( 'false' === $mode ) return false;
        if ( 'null' === $mode ) return null;
        if ( 'two' === $mode ) return 2;
        if ( 'malformed' === $mode ) return '1';
        if ( 'diagnostic' === $mode ) {
            $this->last_error = $this->update_error ?: 'private driver diagnostic';
            return 1;
        }
        if ( 'zero_drop' === $mode ) return 0;

        if ( str_ends_with( $table, 'iarf_group_meetings' ) ) {
            $id = array_key_exists( 'id', $where ) ? (int) $where['id'] : 0;
            $row = $this->meetings[$id] ?? null;
            if ( ! $row || ! $this->matches_where( $row, $where ) ) return 0;
            $changed = false;
            foreach ( $data as $field => $value ) {
                if ( ! property_exists( $row, (string) $field ) || $row->{$field} !== $value ) $changed = true;
            }
            if ( $changed ) {
                foreach ( $data as $field => $value ) $row->{$field} = $value;
                $this->meetings[$id] = $row;
            }
            if ( is_callable( $this->after_update ) ) {
                $callback = $this->after_update;
                $this->after_update = null;
                $callback( $this, $table, $data, $where, $changed );
            }
            return $changed ? 1 : 0;
        }
        if ( str_ends_with( $table, 'bp_activity' ) ) {
            foreach ( $this->activities as $id => $row ) {
                if ( ! $this->matches_where( $row, $where ) ) continue;
                $changed = false;
                foreach ( $data as $field => $value ) if ( ! property_exists( $row, (string) $field ) || $row->{$field} !== $value ) $changed = true;
                if ( $changed ) foreach ( $data as $field => $value ) $row->{$field} = $value;
                $this->activities[$id] = $row;
                return $changed ? 1 : 0;
            }
            return 0;
        }
        return 0;
    }

    public function query( string $query ): mixed {
        $this->queries[] = [ 'method' => 'query', 'sql' => $query ];
        if ( preg_match( '/^\s*START TRANSACTION/i', $query ) ) $this->transaction_starts++;
        if ( preg_match( '/^\s*COMMIT/i', $query ) ) $this->transaction_commits++;
        if ( preg_match( '/^\s*UPDATE\s+`?([a-zA-Z0-9_]+)`?\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $query, $match ) ) {
            $table = $match[1];
            $data = $this->parse_sql_assignments( $match[2] );
            $where = $this->parse_sql_predicates( $match[3] );
            $mode = $this->update_mode;
            $this->update_mode = 'normal';
            $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where, 'mode' => $mode, 'sql' => $query ];
            $this->last_error = '';
            if ( is_callable( $this->before_update ) ) {
                $callback = $this->before_update;
                $this->before_update = null;
                $callback( $this, $table, $data, $where );
            }
            $result = $this->apply_update( $table, $data, $where, $mode );
            $this->updates[array_key_last( $this->updates )]['result'] = $result;
            return $result;
        }
        return 1;
    }

    private function parse_sql_assignments( string $sql ): array {
        $data = [];
        if ( preg_match_all( '/`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s*=\s*(NULL|-?\d+|\'(?:\'\'|[^\'])*\')/i', $sql, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $match ) $data[$match[1]] = $this->decode_sql_value( $match[2] );
        }
        return $data;
    }

    private function parse_sql_predicates( string $sql ): array {
        $where = [];
        if ( preg_match_all( '/(?:CAST\s*\(\s*)?`?([a-zA-Z_][a-zA-Z0-9_]*)`?\s*(?:AS\s+BINARY\s*\))?\s*(?:=\s*(?:CAST\s*\(\s*)?(?:BINARY\s*)?|IS\s+)(NULL|-?\d+|\'(?:\'\'|[^\'])*\')(?:\s*AS\s+BINARY\s*\))?\s*\)?/i', $sql, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $match ) {
                $where[$match[1]] = $this->decode_sql_value( $match[2] );
            }
        }
        return $where;
    }

    private function decode_sql_value( string $value ): mixed {
        if ( 'NULL' === strtoupper( $value ) ) return null;
        if ( preg_match( '/^-?\d+$/', $value ) ) return (int) $value;
        if ( strlen( $value ) >= 2 && "'" === $value[0] && "'" === substr( $value, -1 ) ) {
            return str_replace( "''", "'", substr( $value, 1, -1 ) );
        }
        return $value;
    }

    private function take_read_mode(): mixed {
        $mode = array_shift( $this->read_modes );
        $this->last_error = (string) ( $mode['error'] ?? '' );
        if ( ! empty( $mode['throw'] ) ) throw new RuntimeException( 'private read driver failure' );
        return $mode['result'] ?? null;
    }

    private function matching_rows( array $rows, string $query, string $alias ): array {
        return array_values( array_filter( $rows, function( $row ) use ( $query, $alias ): bool {
            foreach ( [ 'id', 'group_id', 'meeting_id', 'poll_id', 'type_id', 'item_id', 'secondary_item_id', 'user_id' ] as $field ) {
                $prefix = $alias ? '(?:' . preg_quote( $alias . '.', '/' ) . ')?' : '';
                if ( preg_match( '/(?<![A-Za-z0-9_])' . $prefix . preg_quote( $field, '/' ) . '\s*=\s*(\d+)/i', $query, $match ) ) {
                    if ( ! property_exists( $row, $field ) || (int) $row->{$field} !== (int) $match[1] ) return false;
                }
            }
            foreach ( [ 'component', 'type' ] as $field ) {
                $prefix = $alias ? '(?:' . preg_quote( $alias . '.', '/' ) . ')?' : '';
                if ( preg_match( '/(?<![A-Za-z0-9_])' . $prefix . preg_quote( $field, '/' ) . '\s*(!=|=)\s*\'((?:\'\'|[^\'])*)\'/i', $query, $match ) ) {
                    if ( ! property_exists( $row, $field ) ) return false;
                    $value = str_replace( "''", "'", $match[2] );
                    if ( ( '=' === $match[1] && (string) $row->{$field} !== $value ) || ( '!=' === $match[1] && (string) $row->{$field} === $value ) ) return false;
                }
            }
            return true;
        } ) );
    }

    private function matches_where( object $row, array $where ): bool {
        foreach ( $where as $field => $expected ) {
            if ( ! property_exists( $row, (string) $field ) ) return false;
            $actual = $row->{$field};
            if ( null === $expected ) {
                if ( null !== $actual ) return false;
            } elseif ( in_array( (string) $field, [ 'id', 'group_id', 'type_id', 'duration_minutes', 'scheduling_poll_id', 'zoom_created', 'export_to_calendar', 'share_zoom_with_calendar', 'calendar_category_id', 'activity_id', 'updated_by', 'created_by', 'calendar_event_id', 'notify_all' ], true ) ) {
                if ( null === $actual || (int) $actual !== (int) $expected ) return false;
            } elseif ( (string) $actual !== (string) $expected ) {
                return false;
            }
        }
        return true;
    }

    private function sql_integer( string $query, string $field ): int {
        if ( preg_match( '/(?<![A-Za-z0-9_])' . preg_quote( $field, '/' ) . '\s*=\s*(\d+)/i', $query, $match ) ) return (int) $match[1];
        return 0;
    }
}

function home_url( string $path = '' ): string { return 'https://network.example.test' . $path; }

/** Local LMS Zoom edge used only by the real Meetings adapter. */
class Meeting_Command_Fixture_LMS_Zoom {
    public function create_meeting( string $title, string $startAt, int $duration, string $timezone, string $idempotencyKey = '' ): array|WP_Error {
        $GLOBALS['meeting_command_effects']['provider_calls'][] = [
            'method' => 'create',
            'title' => $title,
            'start_at' => $startAt,
            'duration' => $duration,
            'timezone' => $timezone,
            'identity_sha256' => hash( 'sha256', $idempotencyKey ),
        ];
        return $GLOBALS['meeting_command_zoom_result'] ?? [
            'id' => 'zoom-fixture-94001',
            'join_url' => 'https://zoom.example.test/join/private-fixture-value',
            'start_url' => 'https://zoom.example.test/start/private-fixture-value',
            'password' => 'private-fixture-password',
        ];
    }

    public function create_meeting_with_outcome( string $title, string $startAt, int $duration, string $timezone, string $idempotencyKey = '' ): array|WP_Error {
        $result = $this->create_meeting( $title, $startAt, $duration, $timezone, $idempotencyKey );
        return is_wp_error( $result ) ? $result : [ 'meeting' => $result, 'created' => true ];
    }

    public function update_meeting( string $zoomId, string $title, string $startAt, int $duration, string $timezone ): bool {
        $GLOBALS['meeting_command_effects']['provider_calls'][] = [ 'method' => 'update', 'id_sha256' => hash( 'sha256', $zoomId ) ];
        return true;
    }

    public function delete_meeting( string $zoomId ): bool {
        $GLOBALS['meeting_command_effects']['provider_calls'][] = [ 'method' => 'delete', 'id_sha256' => hash( 'sha256', $zoomId ) ];
        return true;
    }
}

if ( ! class_exists( 'IARF_LMS_Zoom_Service', false ) ) {
    class IARF_LMS_Zoom_Service extends Meeting_Command_Fixture_LMS_Zoom {}
}

function meeting_command_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
    $GLOBALS['meeting_command_report']['assertions']++;
}

function meeting_command_row( array $overrides = [] ): object {
    return (object) array_merge( [
        'id' => 41,
        'group_id' => 5,
        'type_id' => 0,
        'type_name' => '',
        'type_slug' => '',
        'type_color' => '',
        'title' => 'Original meeting',
        'description' => 'Original description',
        'announcement' => 'Original announcement',
        'status' => 'scheduled',
        'start_at' => '2099-05-15 10:00:00',
        'timezone' => 'UTC',
        'duration_minutes' => 60,
        'scheduling_poll_id' => 0,
        'scheduled_poll_option' => '',
        'zoom_meeting_id' => '',
        'zoom_join_url' => '',
        'zoom_start_url' => '',
        'zoom_passcode' => '',
        'zoom_created' => 0,
        'storage_provider' => 'local',
        'local_storage_key' => 'group-5/meeting-41',
        'gdrive_parent_id' => '',
        'gdrive_folder_id' => '',
        'gdrive_folder_name' => '',
        'activity_id' => 777,
        'calendar_event_id' => 0,
        'calendar_category_id' => 0,
        'export_to_calendar' => 0,
        'calendar_audience' => 'network_members',
        'share_zoom_with_calendar' => 0,
        'notify_all' => 0,
        'publish_activity' => 1,
        'created_by' => 77,
        'updated_by' => 77,
        'created_at' => '2026-01-01 10:00:00',
        'updated_at' => '2026-10-03 12:00:00',
    ], $overrides );
}

function meeting_command_reset( array $overrides = [] ): void {
    $row = meeting_command_row( $overrides );
    $foreign = meeting_command_row( [ 'id' => 42, 'group_id' => 99, 'title' => 'Foreign meeting', 'activity_id' => 0 ] );
    $GLOBALS['wpdb'] = new Meeting_Command_Fixture_DB( [ $row, $foreign ] );
    $GLOBALS['wpdb']->activities[777] = (object) [
        'id' => 777,
        'user_id' => 77,
        'component' => 'groups',
        'type' => 'new_group_meeting',
        'item_id' => 5,
        'secondary_item_id' => 41,
        'hide_sitewide' => 0,
        'content' => $row->announcement,
        'action' => 'Prior activity',
        'date_recorded' => '2026-10-03 12:00:00',
    ];
    $GLOBALS['meeting_command_foreign_snapshot'] = clone $foreign;
    $GLOBALS['meeting_command_actor'] = 77;
    $GLOBALS['meeting_command_effects'] = [
        'schedule_occurrence_keys' => [],
        'provider_calls' => [],
        'calendar_calls' => [],
        'activity_saves' => [],
        'activity_adds' => [],
        'cache_deletes' => [],
        'activities' => [ 777 => clone $GLOBALS['wpdb']->activities[777] ],
        'activity_meta' => [ 777 => [ 'iarf_topic_title' => (string) $row->title ] ],
        'notifications' => [],
        'hooks' => [],
        'index_sync' => [],
        'next_activity_id' => 900,
    ];
    $GLOBALS['meeting_command_zoom_result'] = null;
}

function meeting_command_error_status( mixed $result ): int {
    if ( ! is_wp_error( $result ) ) return 0;
    $data = $result->get_error_data();
    return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}

function meeting_command_assert_foreign_unchanged(): void {
    $snapshot = $GLOBALS['meeting_command_foreign_snapshot'];
    $current = $GLOBALS['wpdb']->meetings[(int) $snapshot->id] ?? null;
    meeting_command_assert( is_object( $current ) && $snapshot == $current, 'an out-of-scope meeting changed during the command' );
}

function meeting_command_counts(): array {
    $db = $GLOBALS['wpdb'];
    $effects = $GLOBALS['meeting_command_effects'];
    return [
        'reads' => $db->read_count + $db->poll_read_count,
        'writes' => count( $db->updates ),
        'provider_calls' => count( $effects['provider_calls'] ),
        'calendar_calls' => count( $effects['calendar_calls'] ),
        'activity_saves' => count( $effects['activity_saves'] ) + count( $effects['activity_adds'] ),
        'notifications' => count( $effects['notifications'] ),
        'hooks' => count( array_filter( $effects['hooks'], static fn( array $hook ): bool => 'iarf_group_meeting_changed' === $hook['hook'] ) ),
        'transaction_starts' => $db->transaction_starts,
        'transaction_commits' => $db->transaction_commits,
    ];
}

function meeting_command_private_hashes( object $row ): array {
    return [
        'zoom_id' => hash( 'sha256', (string) $row->zoom_meeting_id ),
        'join_url' => hash( 'sha256', (string) $row->zoom_join_url ),
        'start_url' => hash( 'sha256', (string) $row->zoom_start_url ),
        'passcode' => hash( 'sha256', (string) $row->zoom_passcode ),
    ];
}

function meeting_command_assert_primary_cas(): void {
    if ( ! class_exists( 'IARF_Meeting_Command_Store', false ) ) return;
    $updates = $GLOBALS['wpdb']->updates;
    meeting_command_assert( 1 === count( $updates ), 'healthy primary update did not issue one persistence statement' );
    $where = $updates[0]['where'] ?? [];
    foreach ( [ 'id', 'group_id', 'status', 'start_at', 'scheduling_poll_id', 'title', 'timezone' ] as $field ) {
        meeting_command_assert( array_key_exists( $field, $where ), "primary command CAS omitted {$field}" );
    }
    $sql = (string) ( $updates[0]['sql'] ?? '' );
    meeting_command_assert( str_contains( $sql, 'CAST(title AS BINARY) = CAST(' ), 'title CAS did not use its byte-exact predicate' );
    meeting_command_assert( str_contains( $sql, 'CAST(timezone AS BINARY) = CAST(' ), 'timezone CAS did not use its byte-exact predicate' );
    $templates = array_values( array_filter( $GLOBALS['wpdb']->prepared, static fn( array $prepared ): bool => str_starts_with( ltrim( $prepared['query'] ), 'UPDATE ' ) ) );
    meeting_command_assert( 1 === count( $templates ), 'command save did not pass exactly one UPDATE template through prepare' );
    $template = $templates[0];
    meeting_command_assert( str_contains( $template['query'], 'CAST(title AS BINARY) = CAST(%s AS BINARY)' ), 'title CAS did not bind the original text value' );
    meeting_command_assert( str_contains( $template['query'], 'CAST(timezone AS BINARY) = CAST(%s AS BINARY)' ), 'timezone CAS did not bind the original text value' );
    meeting_command_assert( in_array( 'Original meeting', $template['args'], true ), 'the SQL bind list omitted the original title value' );
    meeting_command_assert( in_array( 'UTC', $template['args'], true ), 'the SQL bind list omitted the original timezone value' );
}

function meeting_command_real_service(): IARF_Meetings_Service {
    static $loaded = false;
    if ( ! $loaded ) {
        require_once $GLOBALS['meeting_command_root'] . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
        $loaded = true;
    }
    return new IARF_Meetings_Service();
}

function meeting_command_run_healthy(): void {
    meeting_command_reset();
    $service = meeting_command_real_service();
    $result = $service->update_meeting( 5, 41, [
        'title' => 'Updated title',
        'start_at' => '2099-05-16T12:30:00Z',
        'timezone' => 'Europe/Warsaw',
        'send_schedule_notification' => true,
    ] );

    meeting_command_assert( is_array( $result ), 'healthy update returned an error' );
    meeting_command_assert( 41 === (int) ( $result['id'] ?? 0 ), 'healthy response did not preserve the meeting id' );
    meeting_command_assert( 'Updated title' === (string) ( $result['title'] ?? '' ), 'healthy response omitted the saved title' );
    meeting_command_assert( 'Europe/Warsaw' === (string) ( $result['timezone'] ?? '' ), 'healthy response omitted the saved timezone' );
    meeting_command_assert( 'Europe/Warsaw' === (string) $GLOBALS['wpdb']->meetings[41]->timezone, 'timezone was not persisted' );
    meeting_command_assert( '2099-05-16 12:30:00' === (string) $GLOBALS['wpdb']->meetings[41]->start_at, 'start time was not persisted in canonical UTC format' );
    meeting_command_assert( [ 777 ] === $GLOBALS['meeting_command_effects']['activity_saves'], 'the existing activity was not updated exactly once' );
    meeting_command_assert( 1 === count( $GLOBALS['meeting_command_effects']['notifications'] ), 'the schedule notification was not enqueued once' );
    meeting_command_assert( in_array( 'updated', array_map( static fn( array $hook ): string => (string) ( $hook['args'][1] ?? '' ), $GLOBALS['meeting_command_effects']['hooks'] ), true ), 'the meeting changed hook was not fired' );
    meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['provider_calls'], 'a normal update unexpectedly called Zoom' );
    meeting_command_assert_primary_cas();
    meeting_command_assert_foreign_unchanged();

    $row = $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['meeting_command_report']['cases']['healthy'] = [
        'result' => [ 'id' => (int) $result['id'], 'title' => (string) $result['title'], 'start_at' => (string) $result['start_at'], 'timezone' => (string) $result['timezone'] ],
        'stored' => [ 'status' => (string) $row->status, 'title' => (string) $row->title, 'start_at' => (string) $row->start_at, 'timezone' => (string) $row->timezone ],
        'private_sha256' => meeting_command_private_hashes( $row ),
        'measurements' => meeting_command_counts(),
    ];
}

function meeting_command_run_update_false(): void {
    $service = meeting_command_real_service();
    $faults = [ 'false' => 503, 'null' => 503, 'two' => 503, 'malformed' => 503, 'diagnostic' => 503, 'throw' => 503, 'zero_drop' => 409 ];
    foreach ( $faults as $mode => $status ) {
        meeting_command_reset( [ 'export_to_calendar' => 1, 'calendar_category_id' => 12 ] );
        $db = $GLOBALS['wpdb'];
        $before = clone $db->meetings[41];
        $db->update_mode = $mode;
        $result = $service->update_meeting( 5, 41, [
            'title' => 'Faulted title',
            'timezone' => 'Europe/Warsaw',
            'send_schedule_notification' => true,
        ] );
        meeting_command_assert( is_wp_error( $result ), "{$mode} primary write was reported as success" );
        meeting_command_assert( $status === meeting_command_error_status( $result ), "{$mode} primary write returned the wrong HTTP class" );
        if ( 503 === $status ) {
            $data = $result->get_error_data();
            meeting_command_assert( is_array( $data ) && true === ( $data['retryable'] ?? false ), "{$mode} primary write was not marked retryable" );
        }
        $serializedError = wp_json_encode( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ] );
        meeting_command_assert( ! str_contains( (string) $serializedError, 'private driver' ), "{$mode} primary write leaked a database diagnostic" );
        meeting_command_assert( $before == $db->meetings[41], "{$mode} primary failure changed the canonical meeting" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], "{$mode} primary failure updated BuddyPress activity" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['notifications'], "{$mode} primary failure enqueued a notification" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['hooks'], "{$mode} primary failure fired a meeting hook" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['provider_calls'], "{$mode} primary failure called a provider" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['calendar_calls'], "{$mode} primary failure reached Calendar effects" );
        meeting_command_assert( 1 === count( $db->updates ), "{$mode} primary failure performed a follow-up database write" );
        meeting_command_assert_foreign_unchanged();
    }
    $GLOBALS['meeting_command_report']['cases']['update_false'] = [ 'fault_modes' => array_keys( $faults ), 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_noop_and_direct_store(): void {
    meeting_command_reset( [
        'title' => 'Already desired',
        'timezone' => 'Europe/Warsaw',
        'updated_by' => 77,
        'updated_at' => '2026-10-03 12:00:00',
    ] );
    $service = meeting_command_real_service();
    $result = $service->update_meeting( 5, 41, [ 'title' => 'Already desired', 'timezone' => 'Europe/Warsaw' ] );
    meeting_command_assert( is_array( $result ), 'a zero-row no-op with matching readback was not accepted' );
    meeting_command_assert( 'Already desired' === (string) $GLOBALS['wpdb']->meetings[41]->title, 'matching zero-row update changed canonical data' );
    meeting_command_assert( 0 === ( $GLOBALS['wpdb']->updates[0]['result'] ?? null ), 'the matching no-op did not exercise a genuine zero-row SQL result' );
    meeting_command_assert( 1 === count( $GLOBALS['meeting_command_effects']['activity_saves'] ), 'matching zero-row update skipped expected activity reconciliation' );
    meeting_command_assert_foreign_unchanged();

    $noOpMeasurements = meeting_command_counts();
    meeting_command_reset();

    if ( ! class_exists( 'IARF_Meeting_Command_Store', false ) ) {
        meeting_command_assert( false, 'the required meeting command store was not loaded by the real Meetings service' );
    }
    $store = new IARF_Meeting_Command_Store();
    $row = clone $GLOBALS['wpdb']->meetings[41];
    $inputSnapshot = clone $GLOBALS['wpdb']->meetings[41];
    foreach ( [
        [ 'data' => [], 'code' => 400 ],
        [ 'data' => [ 'made_up_command_field' => 'x' ], 'code' => 400 ],
        [ 'data' => [ 'title' => [ 'not', 'scalar' ] ], 'code' => 400 ],
        [ 'data' => [ 'duration_minutes' => 'not-numeric' ], 'code' => 400 ],
    ] as $invalid ) {
        $bad = $store->save( $row, $invalid['data'] );
        meeting_command_assert( is_wp_error( $bad ), 'invalid command-store input was accepted' );
        meeting_command_assert( $invalid['code'] === meeting_command_error_status( $bad ), 'invalid command-store input returned the wrong status' );
        meeting_command_assert( 0 === count( $GLOBALS['wpdb']->updates ), 'invalid command-store input reached SQL mutation' );
        meeting_command_assert( $inputSnapshot == $GLOBALS['wpdb']->meetings[41], 'invalid command-store input mutated the canonical row' );
    }
    meeting_command_assert( $GLOBALS['meeting_command_foreign_snapshot'] == $GLOBALS['wpdb']->meetings[42], 'invalid command-store input changed the foreign row' );
    $GLOBALS['meeting_command_report']['cases']['zero_noop'] = [ 'status' => 'accepted', 'sql_result' => 0, 'measurements' => $noOpMeasurements ];
    $GLOBALS['meeting_command_report']['cases']['store_input'] = [ 'invalid_inputs_rejected' => 4, 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_conflicts(): void {
    $service = meeting_command_real_service();
    $mutations = [
        'status' => static function( object $row ): void { $row->status = 'cancelled'; },
        'start_at' => static function( object $row ): void { $row->start_at = '2099-05-17 10:00:00'; },
        'scheduling_poll_id' => static function( object $row ): void { $row->scheduling_poll_id = 88; },
        'title' => static function( object $row ): void { $row->title = 'Concurrent title'; },
        'group_id' => static function( object $row ): void { $row->group_id = 6; },
    ];
    foreach ( $mutations as $field => $mutate ) {
        meeting_command_reset();
        $db = $GLOBALS['wpdb'];
        $db->before_update = static function( Meeting_Command_Fixture_DB $database ) use ( $mutate ): void { $mutate( $database->meetings[41] ); };
        $result = $service->update_meeting( 5, 41, [ 'title' => 'Requested title', 'timezone' => 'Europe/Warsaw' ] );
        meeting_command_assert( is_wp_error( $result ), "concurrent {$field} change was overwritten or reported as success" );
        $expectedStatus = 'group_id' === $field ? 404 : 409;
        meeting_command_assert( $expectedStatus === meeting_command_error_status( $result ), "concurrent {$field} change returned the wrong status" );
        meeting_command_assert( 'Requested title' !== (string) ( $db->meetings[41]->title ?? '' ) || 'title' === $field, "concurrent {$field} change allowed requested data to overwrite a conflicting row" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], "concurrent {$field} change reached activity effects" );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['notifications'], "concurrent {$field} change reached notification effects" );
        meeting_command_assert_foreign_unchanged();
    }

    meeting_command_reset();
    $GLOBALS['wpdb']->before_update = static function( Meeting_Command_Fixture_DB $database ): void { $database->meetings[41]->title = 'ORIGINAL MEETING'; };
    $caseRace = $service->update_meeting( 5, 41, [ 'title' => 'Requested title' ] );
    meeting_command_assert( is_wp_error( $caseRace ), 'case-only title race bypassed the exact-string compare-and-set' );
    meeting_command_assert( 'ORIGINAL MEETING' === $GLOBALS['wpdb']->meetings[41]->title, 'case-only title race was overwritten' );
    meeting_command_assert_foreign_unchanged();

    meeting_command_reset( [ 'timezone' => null ] );
    $GLOBALS['wpdb']->before_update = static function( Meeting_Command_Fixture_DB $database ): void { $database->meetings[41]->timezone = ''; };
    $nullToEmpty = $service->update_meeting( 5, 41, [ 'timezone' => 'Europe/Warsaw' ] );
    meeting_command_assert( is_wp_error( $nullToEmpty ), 'NULL-to-empty timezone race passed the compare-and-set' );
    meeting_command_assert( '' === $GLOBALS['wpdb']->meetings[41]->timezone, 'NULL-to-empty race was not preserved exactly' );
    meeting_command_assert_foreign_unchanged();

    meeting_command_reset( [
        'zoom_meeting_id' => 'zoom-owned-123',
        'zoom_join_url' => 'https://zoom.example.test/join/fixture-current',
        'zoom_start_url' => 'https://zoom.example.test/start/fixture-current',
        'zoom_passcode' => '000123',
        'zoom_created' => 1,
    ] );
    $GLOBALS['wpdb']->before_update = static function( Meeting_Command_Fixture_DB $database ): void { $database->meetings[41]->zoom_passcode = '123'; };
    $leadingZeroRace = $service->update_meeting( 5, 41, [ 'zoom_passcode' => 'changed-passcode' ] );
    meeting_command_assert( is_wp_error( $leadingZeroRace ), 'a leading-zero passcode race was normalized in the CAS' );
    meeting_command_assert( '123' === $GLOBALS['wpdb']->meetings[41]->zoom_passcode, 'numeric-looking passcode was not preserved byte-for-byte' );
    meeting_command_assert_foreign_unchanged();
    meeting_command_reset( [
        'zoom_meeting_id' => 'zoom-owned-123',
        'zoom_join_url' => 'https://zoom.example.test/join/fixture-current',
        'zoom_start_url' => 'https://zoom.example.test/start/fixture-current',
        'zoom_passcode' => 'abc ',
        'zoom_created' => 1,
    ] );
    $GLOBALS['wpdb']->before_update = static function( Meeting_Command_Fixture_DB $database ): void { $database->meetings[41]->zoom_passcode = 'abc'; };
    $trimSpaceRace = $service->update_meeting( 5, 41, [ 'zoom_passcode' => 'different-private-passcode' ] );
    meeting_command_assert( is_wp_error( $trimSpaceRace ), 'trailing-space passcode race bypassed the exact-string compare-and-set' );
    meeting_command_assert( 'abc' === $GLOBALS['wpdb']->meetings[41]->zoom_passcode, 'trailing-space passcode race was not preserved byte-for-byte' );
    meeting_command_assert_foreign_unchanged();
    $GLOBALS['meeting_command_report']['cases']['conflicts'] = [ 'race_fields' => array_merge( array_keys( $mutations ), [ 'case_only_title', 'null_to_empty_timezone', 'leading_zero_passcode', 'trailing_space_passcode' ] ), 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_poll_fault(): void {
    $service = meeting_command_real_service();
    foreach ( [ [ 'meeting' => 'scheduled', 'poll' => 'open' ], [ 'meeting' => 'polling', 'poll' => 'closed' ] ] as $states ) {
        meeting_command_reset( [ 'status' => $states['meeting'], 'scheduling_poll_id' => 8 ] );
        $GLOBALS['wpdb']->polls[8] = (object) [ 'poll_id' => 8, 'meeting_id' => 41, 'status' => $states['poll'] ];
        $result = $service->update_meeting( 5, 41, [ 'start_at' => '2099-05-16T12:00:00Z' ] );
        meeting_command_assert( is_wp_error( $result ), "meeting {$states['meeting']} with poll {$states['poll']} allowed a direct date update" );
        meeting_command_assert( 'meeting_poll_controls_schedule' === $result->get_error_code(), 'a poll-owned schedule change returned the wrong guard' );
        meeting_command_assert( 0 === count( $GLOBALS['wpdb']->updates ), 'a poll schedule guard reached a primary write' );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], 'a poll schedule guard reached activity effects' );
        meeting_command_assert_foreign_unchanged();
    }
    foreach ( [ [ 'result' => false ], [ 'result' => null, 'error' => 'private poll diagnostic' ], [ 'throw' => true ] ] as $fault ) {
        meeting_command_reset( [ 'scheduling_poll_id' => 8 ] );
        $GLOBALS['wpdb']->poll_modes[] = $fault;
        $result = $service->update_meeting( 5, 41, [ 'timezone' => 'Europe/Warsaw' ] );
        meeting_command_assert( is_wp_error( $result ), 'a failed linked-poll status read was treated as absence' );
        meeting_command_assert( 503 === meeting_command_error_status( $result ), 'a linked-poll read fault was not classified as a safe service error' );
        $errorData = $result->get_error_data();
        $serializedError = (string) wp_json_encode( [ 'message' => $result->get_error_message(), 'data' => $errorData ] );
        meeting_command_assert( ! str_contains( $serializedError, 'private poll driver' ), 'a linked-poll read fault leaked its driver error' );
        meeting_command_assert( ! str_contains( $serializedError, 'private poll diagnostic' ), 'a linked-poll read fault leaked its SQL diagnostic' );
        meeting_command_assert( 0 === count( $GLOBALS['wpdb']->updates ), 'a linked-poll read fault reached the primary write' );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], 'a linked-poll read fault reached activity effects' );
        meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['provider_calls'], 'a linked-poll read fault reached Zoom' );
        meeting_command_assert_foreign_unchanged();
    }
    meeting_command_reset( [ 'scheduling_poll_id' => 8 ] );
    $absence = $service->update_meeting( 5, 41, [ 'timezone' => 'Europe/Warsaw' ] );
    meeting_command_assert( is_array( $absence ), 'a healthy missing-poll read was not treated as absence' );
    meeting_command_assert( 1 === $GLOBALS['wpdb']->poll_read_count, 'healthy missing-poll case did not perform exactly one linked-poll read' );
    meeting_command_assert( 1 === count( $GLOBALS['wpdb']->updates ), 'healthy missing-poll case did not save the requested command' );
    meeting_command_assert_foreign_unchanged();
    $GLOBALS['meeting_command_report']['cases']['poll_fault'] = [ 'faults' => 3, 'healthy_absence' => true, 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_schedule_zero(): void {
    $service = meeting_command_real_service();
    meeting_command_reset( [ 'status' => 'polling', 'start_at' => null, 'scheduling_poll_id' => 8 ] );
    $GLOBALS['wpdb']->polls[8] = (object) [ 'poll_id' => 8, 'meeting_id' => 41, 'status' => 'open' ];
    $deferred = $service->mark_scheduled_from_poll( 41, '2099-05-15T10:00:00Z', 'option-a', [ 'defer_side_effects' => true, 'scheduling_poll_id' => 8 ] );
    meeting_command_assert( is_array( $deferred ), 'a valid poll-selected schedule did not defer successfully' );
    meeting_command_assert( 'scheduled' === (string) $GLOBALS['wpdb']->meetings[41]->status, 'deferred poll schedule was not persisted' );
    meeting_command_assert( 1 === count( $GLOBALS['wpdb']->updates ), 'deferred poll schedule performed unexpected writes' );
    meeting_command_assert_foreign_unchanged();
    meeting_command_assert( 1 === count( array_filter( $GLOBALS['wpdb']->queries, static fn( array $query ): bool => 'get_row' === $query['method'] && str_contains( $query['sql'], 'FOR UPDATE' ) ) ), 'deferred poll schedule did not retain the caller transaction row lock' );
    meeting_command_assert( 0 === $GLOBALS['wpdb']->transaction_starts && 0 === $GLOBALS['wpdb']->transaction_commits, 'mark_scheduled_from_poll opened a nested transaction' );
    meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], 'deferred scheduling ran activity effects before completion' );

    meeting_command_reset( [ 'status' => 'polling', 'start_at' => null, 'scheduling_poll_id' => 8 ] );
    $GLOBALS['wpdb']->polls[8] = (object) [ 'poll_id' => 8, 'meeting_id' => 41, 'status' => 'open' ];
    $before = clone $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['wpdb']->update_mode = 'zero_drop';
    $dropped = $service->mark_scheduled_from_poll( 41, '2099-05-15T10:00:00Z', 'option-a', [ 'defer_side_effects' => true, 'scheduling_poll_id' => 8 ] );
    meeting_command_assert( is_wp_error( $dropped ), 'a dropped schedule CAS was reported as scheduled' );
    meeting_command_assert( $before == $GLOBALS['wpdb']->meetings[41], 'a zero-drop schedule fake mutated the canonical row' );
    meeting_command_assert_foreign_unchanged();
    meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], 'a dropped schedule CAS reached activity effects' );
    meeting_command_assert( 0 === $GLOBALS['wpdb']->transaction_starts && 0 === $GLOBALS['wpdb']->transaction_commits, 'zero-drop scheduling changed transaction boundaries' );
    $GLOBALS['meeting_command_report']['cases']['schedule_zero'] = [ 'success' => 'deferred', 'dropped_write_status' => meeting_command_error_status( $dropped ), 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_passcode_only(): object {
    $service = meeting_command_real_service();
    meeting_command_reset( [
        'zoom_meeting_id' => 'zoom-owned-94001',
        'zoom_join_url' => 'https://zoom.example.test/join/current-private-value',
        'zoom_start_url' => 'https://zoom.example.test/start/current-private-value',
        'zoom_passcode' => '000123',
        'zoom_created' => 1,
        'publish_activity' => 0,
    ] );
    $passChanged = $service->update_meeting( 5, 41, [ 'zoom_passcode' => 'new-private-passcode' ] );
    meeting_command_assert( is_array( $passChanged ), 'passcode-only update failed' );
    $passRow = $GLOBALS['wpdb']->meetings[41];
    meeting_command_assert( 'zoom-owned-94001' === $passRow->zoom_meeting_id, 'passcode-only update cleared the owned Zoom ID' );
    meeting_command_assert( 'https://zoom.example.test/join/current-private-value' === $passRow->zoom_join_url, 'passcode-only update cleared the join URL' );
    meeting_command_assert( 'https://zoom.example.test/start/current-private-value' === $passRow->zoom_start_url, 'passcode-only update cleared the start URL' );
    meeting_command_assert( 1 === (int) $passRow->zoom_created, 'passcode-only update cleared the generated Zoom flag' );
    meeting_command_assert_foreign_unchanged();
    $GLOBALS['meeting_command_report']['cases']['passcode_only'] = [
        'private_sha256' => meeting_command_private_hashes( $passRow ),
        'measurements' => meeting_command_counts(),
    ];
    return $passRow;
}

function meeting_command_run_zoom_fields(): void {
    $passRow = meeting_command_run_passcode_only();
    $service = meeting_command_real_service();
    meeting_command_reset( [
        'zoom_meeting_id' => 'zoom-owned-94002',
        'zoom_join_url' => 'https://zoom.example.test/join/old-private-value',
        'zoom_start_url' => 'https://zoom.example.test/start/old-private-value',
        'zoom_passcode' => 'private-old-passcode',
        'zoom_created' => 1,
        'publish_activity' => 0,
    ] );
    $urlChanged = $service->update_meeting( 5, 41, [ 'zoom_join_url' => 'https://zoom.example.test/join/manual-private-value' ] );
    meeting_command_assert( is_array( $urlChanged ), 'manual Zoom URL update failed' );
    $urlRow = $GLOBALS['wpdb']->meetings[41];
    meeting_command_assert( 0 === (int) $urlRow->zoom_created, 'manual URL replacement retained the generated Zoom marker' );
    meeting_command_assert( '' === (string) $urlRow->zoom_meeting_id, 'manual URL replacement retained the provider meeting ID' );
    meeting_command_assert( '' === (string) $urlRow->zoom_start_url, 'manual URL replacement retained the provider start URL' );
    meeting_command_assert( '' === (string) $urlRow->zoom_passcode, 'URL-only replacement retained the old default passcode' );
    meeting_command_assert_foreign_unchanged();
    $zoomFieldMeasurements = meeting_command_counts();
    $GLOBALS['meeting_command_report']['cases']['zoom_fields'] = [
        'passcode_only' => meeting_command_private_hashes( $passRow ),
        'manual_url' => meeting_command_private_hashes( $urlRow ),
        'measurements' => $zoomFieldMeasurements,
    ];
}

function meeting_command_run_generated_zoom_failure(): void {
    $service = meeting_command_real_service();
    meeting_command_reset();
    $GLOBALS['wpdb']->update_mode = 'false';
    $result = $service->update_meeting( 5, 41, [ 'generate_zoom' => true ] );
    meeting_command_assert( is_wp_error( $result ), 'Zoom creation followed by failed canonical save was reported as success' );
    $data = $result->get_error_data();
    meeting_command_assert( is_array( $data ) && 'zoom_reference' === ( $data['reconciliation_stage'] ?? '' ), 'generated Zoom save failure omitted its reconciliation stage' );
    meeting_command_assert( false === ( $data['retryable'] ?? true ), 'generated Zoom save failure was incorrectly marked retryable' );
    meeting_command_assert( 'zoom-fixture-94001' === (string) ( $data['zoom_meeting_id'] ?? '' ), 'generated Zoom save failure omitted the known provider ID' );
    meeting_command_assert( 1 === count( $GLOBALS['meeting_command_effects']['provider_calls'] ), 'generated Zoom was not called exactly once' );
    meeting_command_assert( 'Original meeting' === (string) $GLOBALS['wpdb']->meetings[41]->title, 'failed Zoom persistence changed the meeting' );
    meeting_command_assert( [] === $GLOBALS['meeting_command_effects']['activity_saves'], 'failed Zoom persistence reached activity effects' );
    meeting_command_assert_foreign_unchanged();
    $serializedError = wp_json_encode( [ 'message' => $result->get_error_message(), 'data' => $data ] );
    foreach ( [ 'private-fixture-value', 'private-fixture-password', 'zoom.example.test' ] as $secret ) {
        meeting_command_assert( ! str_contains( (string) $serializedError, $secret ), 'generated Zoom failure exposed private provider material' );
    }
    $GLOBALS['meeting_command_report']['cases']['generated_zoom_failure'] = [
        'status' => meeting_command_error_status( $result ),
        'reconciliation_stage' => (string) ( $data['reconciliation_stage'] ?? '' ),
        'known_zoom_id_sha256' => hash( 'sha256', (string) ( $data['zoom_meeting_id'] ?? '' ) ),
        'measurements' => meeting_command_counts(),
    ];
}

function meeting_command_run_store_read_faults(): void {
    if ( ! class_exists( 'IARF_Meeting_Command_Store', false ) ) {
        meeting_command_assert( false, 'the required meeting command store was not loaded by the real Meetings service' );
    }
    foreach ( [
        [ 'result' => false ],
        [ 'result' => null, 'error' => 'private read diagnostic' ],
        [ 'result' => 'malformed' ],
        [ 'throw' => true ],
    ] as $fault ) {
        meeting_command_reset();
        $store = new IARF_Meeting_Command_Store();
        $meeting = clone $GLOBALS['wpdb']->meetings[41];
        $GLOBALS['wpdb']->after_update = static function( Meeting_Command_Fixture_DB $database ) use ( $fault ): void { $database->read_modes[] = $fault; };
        $result = $store->save( $meeting, [ 'title' => 'Readback title' ] );
        meeting_command_assert( is_wp_error( $result ), 'a scoped command readback failure was reported as success' );
        meeting_command_assert( 503 === meeting_command_error_status( $result ), 'a command readback fault was not returned as a safe service error' );
        meeting_command_assert( 1 === count( $GLOBALS['wpdb']->updates ), 'readback fault did not follow one attempted primary write' );
        meeting_command_assert( 'Readback title' === (string) $GLOBALS['wpdb']->meetings[41]->title, 'readback fault rolled back or lost an already-persisted command' );
        meeting_command_assert_foreign_unchanged();
    }
    meeting_command_reset();
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['wpdb']->after_update = static function( Meeting_Command_Fixture_DB $database ): void {
        $database->meetings[41]->group_id = 6;
    };
    $wrongScope = $store->save( $meeting, [ 'title' => 'Readback scope title' ] );
    meeting_command_assert( is_wp_error( $wrongScope ), 'a wrong-scope command readback was reported as success' );
    meeting_command_assert( 404 === meeting_command_error_status( $wrongScope ), 'a wrong-scope readback did not retain not-found classification' );
    meeting_command_assert_foreign_unchanged();
    meeting_command_reset();
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['wpdb']->after_update = static function( Meeting_Command_Fixture_DB $database ): void { $database->meetings[41]->title = 'Readback winner'; };
    $divergent = $store->save( $meeting, [ 'title' => 'Readback title' ] );
    meeting_command_assert( is_wp_error( $divergent ), 'divergent command readback was reported as success' );
    meeting_command_assert( 409 === meeting_command_error_status( $divergent ), 'divergent command readback was not classified as conflict' );
    meeting_command_assert( 'Readback winner' === $GLOBALS['wpdb']->meetings[41]->title, 'divergent readback winner was overwritten' );
    meeting_command_assert_foreign_unchanged();
    meeting_command_reset();
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['wpdb']->after_update = static function( Meeting_Command_Fixture_DB $database ): void { unset( $database->meetings[41] ); };
    $missing = $store->save( $meeting, [ 'title' => 'Missing readback title' ] );
    meeting_command_assert( is_wp_error( $missing ), 'missing command readback was reported as success' );
    meeting_command_assert( 404 === meeting_command_error_status( $missing ), 'missing command readback did not retain its 404 classification' );
    meeting_command_assert_foreign_unchanged();
    $GLOBALS['meeting_command_report']['cases']['store_read_faults'] = [ 'faults' => 7, 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_store_bad_original(): void {
    if ( ! class_exists( 'IARF_Meeting_Command_Store', false ) ) {
        meeting_command_assert( false, 'the required meeting command store was not loaded by the real Meetings service' );
    }
    meeting_command_reset();
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $beforeMissingTimezone = clone $GLOBALS['wpdb']->meetings[41];
    unset( $meeting->timezone );
    $missingOriginal = $store->save( $meeting, [ 'timezone' => 'Europe/Warsaw' ] );
    meeting_command_assert( is_wp_error( $missingOriginal ), 'command store accepted a missing raw original field' );
    meeting_command_assert( 503 === meeting_command_error_status( $missingOriginal ), 'missing raw original field did not fail safely' );
    meeting_command_assert( 0 === count( $GLOBALS['wpdb']->updates ), 'missing original field reached SQL mutation' );
    meeting_command_assert( $beforeMissingTimezone == $GLOBALS['wpdb']->meetings[41], 'missing timezone original mutated the canonical row' );
    meeting_command_assert_foreign_unchanged();
    meeting_command_reset();
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $beforeMissingStatus = clone $GLOBALS['wpdb']->meetings[41];
    unset( $meeting->status );
    $missingStatus = $store->save( $meeting, [ 'title' => 'Status guard required' ] );
    meeting_command_assert( is_wp_error( $missingStatus ), 'command store accepted a missing original status guard' );
    meeting_command_assert( 503 === meeting_command_error_status( $missingStatus ), 'missing original status guard did not fail safely' );
    meeting_command_assert( 0 === count( $GLOBALS['wpdb']->updates ), 'missing original status guard reached SQL mutation' );
    meeting_command_assert( $beforeMissingStatus == $GLOBALS['wpdb']->meetings[41], 'missing original status guard mutated the canonical row' );
    meeting_command_assert_foreign_unchanged();
    $GLOBALS['meeting_command_report']['cases']['store_missing_original'] = [
        'missing_timezone_status' => 503,
        'missing_status_guard_status' => meeting_command_error_status( $missingStatus ),
        'writes' => count( $GLOBALS['wpdb']->updates ),
    ];
}

function meeting_command_run_store_value_semantics(): void {
    meeting_command_reset( [ 'duration_minutes' => 60 ] );
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['wpdb']->after_update = static function( Meeting_Command_Fixture_DB $database ): void {
        // MySQL drivers commonly return numeric columns as strings.
        $database->meetings[41]->duration_minutes = '60';
    };
    $numeric = $store->save( $meeting, [ 'duration_minutes' => '060' ] );
    meeting_command_assert( ! is_wp_error( $numeric ), 'numeric persisted value was not compared as an integer-equivalent column' );
    meeting_command_assert( '60' === $GLOBALS['wpdb']->meetings[41]->duration_minutes, 'numeric persisted driver representation was changed by the fixture' );
    meeting_command_assert_foreign_unchanged();

    meeting_command_reset( [ 'timezone' => null ] );
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $nullValue = $store->save( $meeting, [ 'timezone' => null ] );
    meeting_command_assert( ! is_wp_error( $nullValue ), 'NULL-to-NULL readback was not accepted' );
    meeting_command_assert( null === $GLOBALS['wpdb']->meetings[41]->timezone, 'NULL command value was coerced to an empty string' );
    meeting_command_assert_foreign_unchanged();

    meeting_command_reset( [ 'zoom_passcode' => '000123' ] );
    $store = new IARF_Meeting_Command_Store();
    $meeting = clone $GLOBALS['wpdb']->meetings[41];
    $GLOBALS['wpdb']->after_update = static function( Meeting_Command_Fixture_DB $database ): void {
        $database->meetings[41]->zoom_passcode = '123';
    };
    $stringValue = $store->save( $meeting, [ 'zoom_passcode' => '000124' ] );
    meeting_command_assert( is_wp_error( $stringValue ), 'numeric-looking text readback was normalized as a number' );
    meeting_command_assert( 409 === meeting_command_error_status( $stringValue ), 'string readback divergence was not classified as conflict' );
    meeting_command_assert( '123' === $GLOBALS['wpdb']->meetings[41]->zoom_passcode, 'string readback race winner was overwritten' );
    meeting_command_assert_foreign_unchanged();
    $GLOBALS['meeting_command_report']['cases']['store_value_semantics'] = [ 'numeric_equivalent' => true, 'null_strict' => true, 'numeric_looking_string_strict' => true, 'measurements' => meeting_command_counts() ];
}

function meeting_command_run_schedule_keys(): void {
    $service = meeting_command_real_service();

    // The key made for a deliberate send is the one the queued e-mail carries.
    meeting_command_reset();
    $result = $service->update_meeting( 5, 41, [ 'title' => 'Second send', 'send_schedule_notification' => true, 'notification_occurrence_key' => 'schedule-click-0003' ] );
    meeting_command_assert( is_array( $result ), 'an update with a schedule key returned an error: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
    meeting_command_assert( [ 'schedule-click-0003' ] === $GLOBALS['meeting_command_effects']['schedule_occurrence_keys'], 'the queued schedule e-mail did not carry the key made for that send' );

    // A key that is not well formed stops the update before anything is saved.
    meeting_command_reset();
    $before = serialize( $GLOBALS['wpdb']->meetings[41] );
    $refused = $service->update_meeting( 5, 41, [ 'title' => 'Refused title', 'send_schedule_notification' => true, 'notification_occurrence_key' => 'short' ] );
    meeting_command_assert( is_wp_error( $refused ) && 'invalid_notification_occurrence_key' === $refused->get_error_code() && 400 === meeting_command_error_status( $refused ), 'a malformed schedule key was not refused with its own error' );
    meeting_command_assert( $before === serialize( $GLOBALS['wpdb']->meetings[41] ) && [] === $GLOBALS['meeting_command_effects']['notifications'], 'a refused schedule key saved the meeting or queued an e-mail' );

    // Without a key each send gets its own, so two sends for one start time are two occurrences.
    meeting_command_reset();
    $service->update_meeting( 5, 41, [ 'title' => 'First send', 'send_schedule_notification' => true ] );
    $service->update_meeting( 5, 41, [ 'title' => 'Second send', 'send_schedule_notification' => true ] );
    $keys = $GLOBALS['meeting_command_effects']['schedule_occurrence_keys'];
    meeting_command_assert( 2 === count( $keys ) && '' !== $keys[0] && $keys[0] !== $keys[1], 'sends without a key did not each get their own occurrence key' );
}

function meeting_command_run_calendar_warning(): void {
    $service = meeting_command_real_service();

    // A change without a calendar entry still answers calendar_warning, as null.
    meeting_command_reset();
    $result = $service->update_meeting( 5, 41, [ 'title' => 'No calendar' ] );
    meeting_command_assert( is_array( $result ) && array_key_exists( 'calendar_warning', $result ) && null === $result['calendar_warning'], 'a change without a calendar entry did not answer calendar_warning as null' );

    // A calendar entry that cannot be updated is reported in a sentence, and the meeting change is kept.
    meeting_command_reset( [ 'calendar_event_id' => 77, 'export_to_calendar' => 1, 'calendar_category_id' => 12 ] );
    $GLOBALS['meeting_command_calendar_fail'] = true;
    $result = $service->update_meeting( 5, 41, [ 'title' => 'Calendar refused' ] );
    $GLOBALS['meeting_command_calendar_fail'] = false;
    meeting_command_assert( is_array( $result ) && is_string( $result['calendar_warning'] ?? null ) && '' !== $result['calendar_warning'], 'a refused calendar update was not reported as a sentence' );
    meeting_command_assert( 'Calendar refused' === (string) $GLOBALS['wpdb']->meetings[41]->title, 'the meeting change was not kept when the calendar refused' );
}

function meeting_command_run_case( string $name ): void {
    $allowed = [ 'all', 'healthy', 'update_false', 'calendar_warning', 'schedule_keys', 'schedule_zero', 'poll_fault', 'passcode_only' ];
    if ( ! in_array( $name, $allowed, true ) ) throw new RuntimeException( 'unknown case selector' );
    $GLOBALS['meeting_command_report'] = [ 'assertions' => 0, 'cases' => [] ];
    if ( 'all' === $name || 'healthy' === $name ) meeting_command_run_healthy();
    if ( 'all' === $name || 'update_false' === $name ) meeting_command_run_update_false();
    if ( 'all' === $name || 'schedule_keys' === $name ) meeting_command_run_schedule_keys();
    if ( 'all' === $name || 'calendar_warning' === $name ) meeting_command_run_calendar_warning();
    if ( 'all' === $name ) {
        meeting_command_run_noop_and_direct_store();
        meeting_command_run_conflicts();
        meeting_command_run_zoom_fields();
        meeting_command_run_generated_zoom_failure();
        meeting_command_run_store_read_faults();
        meeting_command_run_store_bad_original();
        meeting_command_run_store_value_semantics();
    }
    if ( 'passcode_only' === $name ) meeting_command_run_passcode_only();
    if ( 'all' === $name || 'poll_fault' === $name ) meeting_command_run_poll_fault();
    if ( 'all' === $name || 'schedule_zero' === $name ) meeting_command_run_schedule_zero();
}

$GLOBALS['meeting_command_root'] = $meetingCommandRoot;
try {
    meeting_command_run_case( $meetingCommandCase );
    $output = [
        'fixture' => 'meeting_command_persistence',
        'root' => $meetingCommandRoot,
        'case' => $meetingCommandCase,
        'assertions' => $GLOBALS['meeting_command_report']['assertions'],
        'cases' => $GLOBALS['meeting_command_report']['cases'],
    ];
    echo wp_json_encode( $output, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . PHP_EOL;
} catch ( Throwable $throwable ) {
    fwrite( STDERR, 'Meeting command persistence fixture failed: ' . $throwable->getMessage() . PHP_EOL );
    exit( 1 );
}
