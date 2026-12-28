<?php

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}
/**
 * Isolated behavior fixture for the real meeting service and poll completion outbox.
 * Run with: php tests/meeting_read_store_test.php
 */

if ( PHP_SAPI !== 'cli' ) exit( 1 );

define( 'ABSPATH', __DIR__ . '/' );

final class WP_Error {
    private $code;
    private $message;
    private $data;

    public function __construct( $code = '', $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error( $value ) { return $value instanceof WP_Error; }
function absint( $value ) { return abs( (int) $value ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function current_time( $type ) { return 'mysql' === $type ? '2026-10-03 12:00:00' : time(); }
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags | JSON_UNESCAPED_SLASHES, $depth ); }
function get_current_user_id() { return 77; }
function do_action( ...$args ) {}
function wp_kses_post( $value ) { return (string) $value; }
function wpautop( $value ) { return '<p>' . $value . '</p>'; }

function groups_get_groupmeta( $group_id, $key, $single = true ) {
    return $GLOBALS['meeting_read_fixture']['enabled'] ?? '1';
}

function iarf_meetings_user_can_manage_group( $user_id, $group_id ) {
    $GLOBALS['meeting_read_fixture']['manage_checks']++;
    return $GLOBALS['meeting_read_fixture']['can_manage'];
}

function iarf_meetings_user_can_view_group( $user_id, $group_id ) {
    $GLOBALS['meeting_read_fixture']['group_view_checks']++;
    return $GLOBALS['meeting_read_fixture']['can_view'];
}

function iarf_meetings_user_is_participant( $user_id, $meeting_id, $group_id ) {
    $GLOBALS['meeting_read_fixture']['participant_checks']++;
    return in_array( [ (int) $user_id, (int) $meeting_id, (int) $group_id ], $GLOBALS['meeting_read_fixture']['participants'], true );
}

function wp_remote_get( ...$args ) {
    $GLOBALS['meeting_read_fixture']['provider_calls'][] = 'wp_remote_get';
    return new WP_Error( 'unexpected_provider_call', 'Provider access is outside this fixture.' );
}

function wp_remote_post( ...$args ) {
    $GLOBALS['meeting_read_fixture']['provider_calls'][] = 'wp_remote_post';
    return new WP_Error( 'unexpected_provider_call', 'Provider access is outside this fixture.' );
}

function wp_remote_request( ...$args ) {
    $GLOBALS['meeting_read_fixture']['provider_calls'][] = 'wp_remote_request';
    return new WP_Error( 'unexpected_provider_call', 'Provider access is outside this fixture.' );
}

function wp_schedule_single_event( $timestamp, $hook, $args = [] ) {
    $GLOBALS['meeting_read_fixture']['scheduled'][] = compact( 'timestamp', 'hook', 'args' );
    return true;
}

function wp_next_scheduled( $hook, $args = [] ) { return false; }

function meeting_read_fixture_assert( $condition, $message ) {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
    $GLOBALS['meeting_read_fixture']['checks']++;
}

final class Meeting_Read_Fake_Wpdb {
    public $prefix = 'wp_';
    public $last_error = '';
    public $prepare_calls = [];
    public $queries = [];
    public $rows = [];
    public $jobs = [];
    public $updates = [];
    public $next_meeting_fault = null;
    public $artifacts = [];
    public $next_artifact_fault = null;
    public $artifact_read_count = 0;
    public $fault_on_artifact_read = 0;
    public $meeting_update_result = 0;
    public $artifact_update_result = null;
    public $heartbeat_count = 0;
    public $fail_heartbeat_on = 0;

    public function __construct( array $rows = [] ) {
        foreach ( $rows as $row ) $this->rows[ (int) $row->id ] = $row;
    }

    public function prepare( $query, ...$args ) {
        if ( count( $args ) === 1 && is_array( $args[0] ) ) $args = $args[0];
        $this->prepare_calls[] = [ 'query' => $query, 'args' => $args ];
        $position = 0;
        return preg_replace_callback( '/(?<!%)%([dfsi])/', function( $matches ) use ( $args, &$position ) {
            $value = $args[ $position ] ?? null;
            $position++;
            if ( $matches[1] === 'i' ) return '`' . str_replace( '`', '``', (string) $value ) . '`';
            if ( $matches[1] === 'd' ) return (string) (int) $value;
            if ( $matches[1] === 'f' ) return (string) (float) $value;
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
    }

    public function esc_like( $text ) {
        return addcslashes( (string) $text, '_%\\' );
    }

    public function get_results( $query ) {
        $query = (string) $query;
        $this->queries[] = [ 'method' => 'get_results', 'sql' => $query ];
        $this->last_error = '';

        if ( strpos( $query, 'wp_iarf_poll_completion_outbox' ) !== false ) {
            if ( strpos( $query, 'WHERE call_identity =' ) !== false ) {
                preg_match( "/call_identity = '([^']*)'/", $query, $match );
                $identity = $match[1] ?? '';
                return array_values( array_filter( $this->jobs, static function( $job ) use ( $identity ) {
                    return (string) $job->call_identity === $identity;
                } ) );
            }
            return [];
        }

        if ( strpos( $query, 'wp_iarf_group_meeting_artifacts' ) !== false ) {
            if ( $this->artifact_fault_due() ) return $this->consume_artifact_fault();
            $rows = $this->matching_artifacts( $query );
            usort( $rows, static function( $a, $b ) {
                return [ (int) $a->sort_order, (int) $a->id ] <=> [ (int) $b->sort_order, (int) $b->id ];
            } );
            return $rows;
        }
        if ( strpos( $query, 'FROM wp_iarf_group_meetings m' ) === false ) return [];

        if ( null !== $this->next_meeting_fault ) return $this->consume_meeting_fault();
        $rows = array_values( array_filter( $this->rows, static function( $row ) use ( $query ) {
            if ( preg_match( '/m\.group_id\s*=\s*(\d+)/', $query, $match ) && (int) $row->group_id !== (int) $match[1] ) return false;
            if ( preg_match( '/m\.type_id\s*=\s*(\d+)/', $query, $match ) && (int) $row->type_id !== (int) $match[1] ) return false;
            return true;
        } ) );

        if ( preg_match( '/\bLIMIT\s+(\d+)\s+OFFSET\s+(\d+)/i', $query, $match ) ) {
            $rows = array_slice( $rows, (int) $match[2], (int) $match[1] );
        } elseif ( preg_match( '/\bLIMIT\s+(\d+)/i', $query, $match ) ) {
            $rows = array_slice( $rows, 0, (int) $match[1] );
        }
        return $rows;
    }

    public function get_row( $query ) {
        $query = (string) $query;
        $this->queries[] = [ 'method' => 'get_row', 'sql' => $query ];
        $this->last_error = '';

        if ( strpos( $query, 'wp_iarf_poll_completion_outbox' ) !== false ) {
            if ( preg_match( '/WHERE id\s*=\s*(\d+)/', $query, $match ) ) {
                $job = $this->jobs[ (int) $match[1] ] ?? null;
                return $job ? clone $job : null;
            }
            return null;
        }
        if ( strpos( $query, 'wp_iarf_group_meeting_artifacts' ) !== false ) {
            if ( $this->artifact_fault_due() ) return $this->consume_artifact_fault();
            $rows = $this->matching_artifacts( $query );
            return $rows ? clone $rows[0] : null;
        }
        if ( strpos( $query, 'wp_iarf_group_meetings' ) === false ) return null;
        if ( null !== $this->next_meeting_fault ) return $this->consume_meeting_fault();

        if ( preg_match( '/m\.id\s*=\s*(\d+)/', $query, $match ) ) {
            $meeting_id = (int) $match[1];
        } elseif ( preg_match( '/WHERE id\s*=\s*(\d+)/', $query, $match ) ) {
            $meeting_id = (int) $match[1];
        } else {
            return null;
        }
        $row = $this->rows[ $meeting_id ] ?? null;
        if ( $row && preg_match( '/m\.group_id\s*=\s*(\d+)/', $query, $match ) && (int) $row->group_id !== (int) $match[1] ) return null;
        return $row ? clone $row : null;
    }

    private function consume_meeting_fault() {
        $fault = $this->next_meeting_fault;
        $this->next_meeting_fault = null;
        $this->last_error = (string) ( $fault['error'] ?? '' );
        return $fault['result'] ?? null;
    }

    private function matching_artifacts( $query ) {
        return array_values( array_filter( $this->artifacts, static function( $row ) use ( $query ) {
            foreach ( meeting_read_fixture_parse_predicates( $query ) as $field => $expected ) if ( ! meeting_read_fixture_value_matches( $row, $field, $expected ) ) return false;
            return true;
        } ) );
    }

    private function artifact_fault_due() {
        $this->artifact_read_count++;
        return null !== $this->next_artifact_fault && ( 0 === $this->fault_on_artifact_read || $this->artifact_read_count === $this->fault_on_artifact_read );
    }

    private function consume_artifact_fault() {
        $fault = $this->next_artifact_fault;
        $this->next_artifact_fault = null;
        $this->last_error = (string) ( $fault['error'] ?? '' );
        if ( ! empty( $fault['throw'] ) ) throw new RuntimeException( 'private artifact driver exception' );
        return $fault['result'] ?? null;
    }

    public function get_var( $query ) {
        $query = (string) $query;
        $this->queries[] = [ 'method' => 'get_var', 'sql' => $query ];
        $this->last_error = '';
        if ( strpos( $query, 'SELECT COUNT(*)' ) !== false && $this->fail_heartbeat_on === $this->heartbeat_count ) return 0;
        return 1;
    }

    public function query( $query ) {
        $query = (string) $query;
        $this->queries[] = [ 'method' => 'query', 'sql' => $query ];
        $this->last_error = '';
        // Handle the real outbox's lease writes before the generic UPDATE
        // parser below; otherwise that parser's non-meeting fallback returns
        // zero and silently makes every worker claim appear busy.
        if ( strpos( $query, "SET state = 'running'" ) !== false && preg_match( '/WHERE id\s*=\s*(\d+)/', $query, $match ) ) {
            $job = $this->jobs[ (int) $match[1] ] ?? null;
            if ( ! $job || ! in_array( (string) $job->state, [ 'queued', 'retryable' ], true ) ) return 0;
            preg_match( "/lease_token = '([a-f0-9]+)'/", $query, $lease_match );
            $job->lease_token = $lease_match[1] ?? '';
            $job->state = 'running';
            $job->attempts++;
            return 1;
        }
        if ( strpos( $query, 'SET locked_at = UTC_TIMESTAMP()' ) !== false ) {
            $this->heartbeat_count++;
            return $this->heartbeat_count === $this->fail_heartbeat_on ? 0 : 1;
        }
        if ( preg_match( '/^\s*UPDATE\s+`?([\w]+)`?\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $query, $match ) ) {
            $table = $match[1];
            $data = meeting_read_fixture_parse_assignments( $match[2] );
            $where = meeting_read_fixture_parse_predicates( $match[3] );
            $this->updates[] = [ 'table' => $table, 'sql' => $query, 'data' => $data, 'where' => $where ];
            if ( strpos( $table, 'iarf_group_meeting_artifacts' ) !== false ) {
                if ( null !== $this->artifact_update_result ) return $this->artifact_update_result;
                foreach ( $this->artifacts as $artifact ) {
                    $matches = true;
                    foreach ( $where as $field => $expected ) if ( ! meeting_read_fixture_value_matches( $artifact, $field, $expected ) ) { $matches = false; break; }
                    if ( ! $matches ) continue;
                    $changed = false;
                    foreach ( $data as $field => $value ) if ( ! property_exists( $artifact, $field ) || $artifact->{$field} !== $value ) $changed = true;
                    if ( $changed ) foreach ( $data as $field => $value ) $artifact->{$field} = $value;
                    return $changed ? 1 : 0;
                }
                return 0;
            }
            if ( strpos( $table, 'iarf_group_meetings' ) !== false ) return $this->meeting_update_result;
            return 0;
        }
        if ( strpos( $query, 'UPDATE wp_iarf_group_meetings SET ' ) === 0 ) {
            $this->updates[] = [ 'table' => 'wp_iarf_group_meetings', 'sql' => $query ];
            return $this->meeting_update_result;
        }
        return 1;
    }

    public function update( $table, $data, $where ) {
        $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        if ( strpos( (string) $table, 'iarf_group_meeting_artifacts' ) !== false ) {
            foreach ( $this->artifacts as $artifact ) {
                $matches = true;
                foreach ( $where as $field => $expected ) if ( ! meeting_read_fixture_value_matches( $artifact, $field, $expected ) ) { $matches = false; break; }
                if ( ! $matches ) continue;
                if ( null !== $this->artifact_update_result ) return $this->artifact_update_result;
                $changed = false;
                foreach ( $data as $key => $value ) if ( ! property_exists( $artifact, (string) $key ) || $artifact->{$key} !== $value ) $changed = true;
                if ( ! $changed ) return 0;
                foreach ( $data as $key => $value ) $artifact->{$key} = $value;
                return 1;
            }
            return 0;
        }
        if ( strpos( (string) $table, 'iarf_poll_completion_outbox' ) !== false ) {
            $job = $this->jobs[ (int) ( $where['id'] ?? 0 ) ] ?? null;
            if ( ! $job ) return 0;
            foreach ( [ 'state', 'lease_token' ] as $key ) {
                if ( array_key_exists( $key, $where ) && (string) $job->{$key} !== (string) $where[ $key ] ) return 0;
            }
            foreach ( $data as $key => $value ) $job->{$key} = $value;
            return 1;
        }
        return $this->meeting_update_result;
    }
}

function meeting_read_fixture_parse_predicates( $sql ) {
    $predicates = [];
    if ( preg_match_all( '/CAST\s*\(\s*(?:(?:[a-z]+)\.)?`?([a-z_][a-z0-9_]*)`?\s+AS\s+BINARY\s*\)\s*=\s*CAST\s*\(\s*(NULL|-?\d+|\'(?:\'\'|[^\'])*\')\s+AS\s+BINARY\s*\)/i', (string) $sql, $matches, PREG_SET_ORDER ) ) {
        foreach ( $matches as $match ) $predicates[$match[1]] = meeting_read_fixture_decode_sql_value( $match[2] );
    }
    if ( preg_match_all( '/(?:(?:[a-z]+)\.)?`?([a-z_][a-z0-9_]*)`?\s*(?:=\s*(?:CAST\s*\()?|IS\s+)(NULL|-?\d+|\'(?:\'\'|[^\'])*\')/i', (string) $sql, $matches, PREG_SET_ORDER ) ) {
        foreach ( $matches as $match ) $predicates[$match[1]] = meeting_read_fixture_decode_sql_value( $match[2] );
    }
    return $predicates;
}

function meeting_read_fixture_parse_assignments( $sql ) {
    $data = [];
    if ( preg_match_all( '/`?([a-z_][a-z0-9_]*)`?\s*=\s*(NULL|-?\d+|\'(?:\'\'|[^\'])*\')/i', (string) $sql, $matches, PREG_SET_ORDER ) ) {
        foreach ( $matches as $match ) $data[$match[1]] = meeting_read_fixture_decode_sql_value( $match[2] );
    }
    return $data;
}

function meeting_read_fixture_decode_sql_value( $value ) {
    if ( 'NULL' === strtoupper( (string) $value ) ) return null;
    if ( preg_match( '/^-?\d+$/', (string) $value ) ) return (int) $value;
    if ( strlen( (string) $value ) >= 2 && "'" === $value[0] && "'" === substr( $value, -1 ) ) return str_replace( "''", "'", substr( $value, 1, -1 ) );
    return $value;
}

function meeting_read_fixture_value_matches( $row, $field, $expected ) {
    if ( ! is_object( $row ) || ! property_exists( $row, (string) $field ) ) return false;
    $actual = $row->{$field};
    if ( null === $expected ) return null === $actual;
    $numeric = [ 'id', 'meeting_id', 'group_id', 'size', 'shared_with_calendar', 'sort_order', 'created_by', 'media_job_attempt' ];
    if ( in_array( (string) $field, $numeric, true ) ) return null !== $actual && (int) $actual === (int) $expected;
    return is_scalar( $actual ) && (string) $actual === (string) $expected;
}

function meeting_read_fixture_row( $overrides = [] ) {
    return (object) array_merge( [
        'id' => 500,
        'group_id' => 42,
        'type_id' => 7,
        'type_name' => 'Weekly meeting',
        'type_slug' => 'weekly-meeting',
        'type_color' => '#336699',
        'title' => 'Weekly meeting',
        'description' => 'A complete meeting description.',
        'announcement' => 'A private schedule announcement.',
        'status' => 'scheduled',
        'start_at' => '2099-01-01 12:00:00',
        'timezone' => 'UTC',
        'duration_minutes' => 75,
        'scheduling_poll_id' => 81,
        'scheduled_poll_option' => 'Thursday noon',
        'zoom_meeting_id' => '998877',
        'zoom_join_url' => 'https://zoom.example.test/j/998877',
        'zoom_passcode' => 'locked',
        'zoom_created' => 1,
        'storage_provider' => 'local',
        'gdrive_parent_id' => 'parent-1',
        'gdrive_folder_id' => 'folder-1',
        'gdrive_folder_name' => 'Weekly meeting files',
        'activity_id' => 61,
        'calendar_event_id' => 71,
        'calendar_category_id' => 9,
        'export_to_calendar' => 1,
        'calendar_audience' => 'network_members',
        'share_zoom_with_calendar' => 1,
        'notify_all' => 0,
        'notification_audience' => 'group',
        'publish_activity' => 1,
        'created_by' => 77,
        'updated_by' => 77,
        'created_at' => '2026-10-01 12:00:00',
        'updated_at' => '2026-10-02 12:00:00',
    ], $overrides );
}

function meeting_read_fixture_artifact( $overrides = [] ) {
    return (object) array_merge( [
        'id' => 600, 'meeting_id' => 500, 'group_id' => 42, 'kind' => 'other', 'title' => '', 'provider' => 'local',
        'origin' => '', 'file_id' => '', 'file_name' => null, 'mime_type' => '', 'url' => null, 'path' => null,
        'size' => 0, 'media_object_uuid' => '', 'media_job_attempt' => 0, 'media_job_reason' => '',
        'derivative_status' => '', 'derivative_error' => null, 'derivative_registry' => null, 'derivative_updated_at' => null,
        'shared_with_calendar' => 0, 'sort_order' => 0, 'created_by' => 0, 'created_at' => '2026-10-03 12:00:00', 'updated_at' => '2026-10-03 12:00:00',
    ], $overrides );
}

function meeting_read_fixture_reset( array $rows = [] ) {
    $GLOBALS['meeting_read_fixture'] = [
        'enabled' => '1',
        'can_view' => true,
        'can_manage' => false,
        'group_view_checks' => 0,
        'manage_checks' => 0,
        'participant_checks' => 0,
        'participants' => [],
        'provider_calls' => [],
        'scheduled' => [],
        'checks' => $GLOBALS['meeting_read_fixture']['checks'] ?? 0,
    ];
    $GLOBALS['wpdb'] = new Meeting_Read_Fake_Wpdb( $rows );
}

function meeting_read_fixture_error_status( $error ) {
    $data = is_wp_error( $error ) ? $error->get_error_data() : null;
    return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
}

function meeting_read_fixture_detail_keys() {
    return [
        'id', 'group_id', 'type_id', 'type_name', 'type_slug', 'type_color', 'title', 'description', 'description_html',
        'announcement', 'status', 'start_at', 'timezone', 'duration_minutes', 'ends_at', 'phase', 'scheduling_poll_id',
        'scheduled_poll_option', 'zoom_meeting_id', 'zoom_join_url', 'zoom_passcode', 'zoom_created',
        'storage_provider', 'gdrive_parent_id', 'gdrive_folder_id', 'gdrive_folder_name',
        'gdrive_folder_url', 'activity_id', 'calendar_event_id', 'calendar_category_id',
        'export_to_calendar', 'calendar_audience', 'share_zoom_with_calendar', 'notify_all',
        'notification_audience', 'reminders', 'publish_activity', 'created_by', 'created_at', 'updated_at', 'can_manage', 'artifacts',
    ];
}

function meeting_read_fixture_assert_full_detail( $detail, $expected_id = 500 ) {
    meeting_read_fixture_assert( is_array( $detail ), 'detail request returns its formatted projection' );
    meeting_read_fixture_assert( array_keys( $detail ) === meeting_read_fixture_detail_keys(), 'detail keeps the complete projection shape' );
    meeting_read_fixture_assert( $detail['id'] === $expected_id && $detail['group_id'] === 42, 'detail keeps exact meeting and group identity' );
    meeting_read_fixture_assert( $detail['type_name'] === 'Weekly meeting' && $detail['type_slug'] === 'weekly-meeting' && $detail['type_color'] === '#336699', 'detail keeps its joined meeting type projection' );
    meeting_read_fixture_assert( $detail['title'] === 'Weekly meeting' && $detail['description'] === 'A complete meeting description.' && $detail['announcement'] === 'A private schedule announcement.', 'detail keeps title, description, and announcement' );
    meeting_read_fixture_assert( $detail['status'] === 'scheduled' && $detail['start_at'] === gmdate( 'c', strtotime( '2099-01-01 12:00:00' ) ) && $detail['timezone'] === 'UTC' && $detail['duration_minutes'] === 75, 'detail keeps scheduled time and timezone projection' );
    meeting_read_fixture_assert( $detail['scheduling_poll_id'] === 81 && $detail['scheduled_poll_option'] === 'Thursday noon', 'detail keeps the scheduling poll projection' );
    meeting_read_fixture_assert( $detail['zoom_meeting_id'] === '998877' && $detail['zoom_join_url'] === 'https://zoom.example.test/j/998877' && $detail['zoom_passcode'] === 'locked' && $detail['zoom_created'] === true, 'detail keeps Zoom projection fields' );
    meeting_read_fixture_assert( $detail['storage_provider'] === 'local' && $detail['gdrive_parent_id'] === 'parent-1' && $detail['gdrive_folder_id'] === 'folder-1' && $detail['gdrive_folder_name'] === 'Weekly meeting files' && $detail['gdrive_folder_url'] === '', 'detail keeps storage and Drive projection fields' );
    meeting_read_fixture_assert( $detail['activity_id'] === 61 && $detail['calendar_event_id'] === 71 && $detail['calendar_category_id'] === 9 && $detail['export_to_calendar'] === true, 'detail keeps activity and calendar projection fields' );
    meeting_read_fixture_assert( $detail['calendar_audience'] === 'network_members' && $detail['share_zoom_with_calendar'] === true && $detail['notify_all'] === false && $detail['notification_audience'] === 'group' && $detail['publish_activity'] === true, 'detail keeps calendar audience and notification flags' );
    meeting_read_fixture_assert( $detail['reminders'] === IARF_Meeting_Reminder_Service::defaults() && ! $detail['reminders']['enabled'], 'legacy meetings expose disabled reminder settings' );
    meeting_read_fixture_assert( $detail['created_by'] === 77 && $detail['created_at'] === gmdate( 'c', strtotime( '2026-10-01 12:00:00' ) ) && $detail['updated_at'] === gmdate( 'c', strtotime( '2026-10-02 12:00:00' ) ) && $detail['can_manage'] === false && $detail['artifacts'] === [], 'detail keeps authorship, dates, manager state, and artifact list' );
}

function meeting_read_fixture_scoped_bind_seen( $wpdb, $meeting_id, $group_id ) {
    foreach ( $wpdb->prepare_calls as $call ) {
        if ( strpos( $call['query'], 'm.id = %d AND m.group_id = %d' ) !== false && $call['args'] === [ $meeting_id, $group_id ] ) return true;
    }
    return false;
}

$meeting_read_service_path = getenv( 'IARF_MEETING_READ_SERVICE_PATH' );
$meeting_read_service_path = $meeting_read_service_path ?: __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
require_once $meeting_read_service_path;
require_once dirname( $meeting_read_service_path ) . '/class-poll-completion-outbox.php';

$service = new IARF_Meetings_Service();
$GLOBALS['meeting_read_fixture']['checks'] = 0;
$worker_only = in_array( '--case=worker_read_fault', $argv, true );

if ( ! $worker_only ) {
// Full detail must distinguish an artifact read failure from a healthy empty roster.
foreach ( [
    [ 'result' => null, 'error' => 'private SQL diagnostics' ],
    [ 'result' => false, 'error' => '' ],
    [ 'result' => [], 'error' => 'private SQL diagnostics' ],
    [ 'result' => [ null ], 'error' => '' ],
    [ 'throw' => true ],
] as $fault ) {
    meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
    $GLOBALS['wpdb']->next_artifact_fault = $fault;
    $error = $service->get_meeting( 42, 500 );
    meeting_read_fixture_assert( is_wp_error( $error ) && $error->get_error_code() === 'meeting_artifacts_read_failed' && meeting_read_fixture_error_status( $error ) === 503 && ( $error->get_error_data()['retryable'] ?? false ), 'artifact detail faults are retryable 503s rather than empty success' );
    meeting_read_fixture_assert( $error->get_error_message() === 'Could not load meeting artifacts.', 'artifact diagnostics and exceptions stay private' );
    meeting_read_fixture_assert( $GLOBALS['wpdb']->updates === [] && $GLOBALS['meeting_read_fixture']['provider_calls'] === [], 'failed artifact projection performs no writes or provider calls' );
}
if ( in_array( '--case=artifact_read_fault', $argv, true ) ) {
    echo "Artifact read fault checks passed.\n";
    exit( 0 );
}

foreach ( [ false, true ] as $validated_token ) {
    meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
    $GLOBALS['wpdb']->next_artifact_fault = [ 'result' => null, 'error' => 'private SQL diagnostics' ];
    $error = $service->get_meeting_for_ics( 42, 500, $validated_token );
    meeting_read_fixture_assert( is_wp_error( $error ) && $error->get_error_code() === 'meeting_artifacts_read_failed' && meeting_read_fixture_error_status( $error ) === 503, 'ordinary and validated ICS propagate artifact read failure' );
}

// Canonical metadata and ordering remain exact for healthy nonlocal artifacts.
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$artifact = meeting_read_fixture_artifact( [
    'id' => 601, 'meeting_id' => 500, 'group_id' => 42, 'kind' => 'resource',
    'title' => 'Agenda', 'provider' => 'gdrive', 'origin' => 'uploaded',
    'file_id' => 'file 1', 'file_name' => 'agenda.pdf', 'mime_type' => 'application/pdf',
    'url' => '', 'size' => 1234, 'shared_with_calendar' => 1, 'sort_order' => 2,
    'created_by' => 77, 'created_at' => '2026-10-03 10:00:00',
] );
$earlier = clone $artifact;
$earlier->id = 600;
$earlier->sort_order = 1;
$tie = clone $artifact;
$tie->id = 602;
$GLOBALS['wpdb']->artifacts = [ $tie, $artifact, $earlier ];
$detail_artifacts = $service->get_meeting( 42, 500 )['artifacts'];
meeting_read_fixture_assert( count( $GLOBALS['wpdb']->queries ) === 3 && $GLOBALS['wpdb']->artifact_read_count === 1, 'full detail retains its two scoped meeting SELECTs and one artifact SELECT' );
meeting_read_fixture_assert( array_column( $detail_artifacts, 'id' ) === [ 600, 601, 602 ], 'detail preserves sort order and ID tie break' );
meeting_read_fixture_assert( $detail_artifacts[1] === [
    'id' => 601, 'meeting_id' => 500, 'group_id' => 42, 'kind' => 'resource',
    'title' => 'Agenda', 'provider' => 'gdrive', 'origin' => 'uploaded',
    'file_id' => 'file 1', 'file_name' => 'agenda.pdf', 'mime_type' => 'application/pdf',
    'url' => 'https://drive.google.com/open?id=file%201', 'size' => 1234,
    'shared_with_calendar' => true, 'sort_order' => 2, 'created_by' => 77,
    'created_at' => '2026-10-03T10:00:00+00:00',
], 'healthy artifact projection preserves exact keys, casts, URL and timestamp' );
$foreign = clone $artifact;
$foreign->id = 603;
$foreign->group_id = 43;
$other_meeting = clone $artifact;
$other_meeting->id = 604;
$other_meeting->meeting_id = 501;
$GLOBALS['wpdb']->artifacts[] = $foreign;
$GLOBALS['wpdb']->artifacts[] = $other_meeting;
meeting_read_fixture_assert( array_column( $service->get_meeting( 42, 500 )['artifacts'], 'id' ) === [ 600, 601, 602 ], 'artifact collection scopes both canonical meeting and group' );
$artifact_binds = array_values( array_filter( $GLOBALS['wpdb']->prepare_calls, static function( $call ) {
    return preg_match( '/meeting_id = %d AND group_id = %d\s+ORDER BY/', $call['query'] ) === 1;
} ) );
meeting_read_fixture_assert( count( $artifact_binds ) === 2 && $artifact_binds[0]['args'] === [ 500, 42 ], 'collection explicitly prepares both canonical IDs' );

// Exact artifact lookup faults stop mutation before the write; genuine absence is 404.
foreach ( [
    [ 'result' => null, 'error' => 'private SQL diagnostics' ],
    [ 'result' => false, 'error' => '' ],
    [ 'result' => 'malformed', 'error' => '' ],
    [ 'throw' => true ],
] as $fault ) {
    meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'calendar_event_id' => 0 ] ) ] );
    $GLOBALS['meeting_read_fixture']['can_manage'] = true;
    $GLOBALS['wpdb']->next_artifact_fault = $fault;
    $error = $service->update_artifact( 42, 500, 601, [ 'title' => 'Changed' ] );
    meeting_read_fixture_assert( is_wp_error( $error ) && $error->get_error_code() === 'meeting_artifacts_read_failed' && meeting_read_fixture_error_status( $error ) === 503, 'exact artifact lookup faults are not false missing results' );
    meeting_read_fixture_assert( $GLOBALS['wpdb']->updates === [] && $GLOBALS['meeting_read_fixture']['provider_calls'] === [], 'artifact lookup failure exits before update or provider work' );
}
meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'calendar_event_id' => 0 ] ) ] );
$GLOBALS['meeting_read_fixture']['can_manage'] = true;
$GLOBALS['wpdb']->artifacts = [ $foreign, $other_meeting ];
foreach ( [ 601, 603, 604 ] as $missing_id ) {
    $missing = $service->update_artifact( 42, 500, $missing_id, [] );
    meeting_read_fixture_assert( is_wp_error( $missing ) && $missing->get_error_code() === 'artifact_not_found' && $missing->get_error_message() === 'Artifact not found.' && meeting_read_fixture_error_status( $missing ) === 404, 'absent or foreign artifact keeps exact 404 response' );
}
meeting_read_fixture_assert( $GLOBALS['wpdb']->updates === [], 'foreign artifact lookup never updates a row' );
$lookup_binds = array_values( array_filter( $GLOBALS['wpdb']->prepare_calls, static function( $call ) {
    return strpos( $call['query'], 'WHERE id = %d AND meeting_id = %d AND group_id = %d' ) !== false;
} ) );
meeting_read_fixture_assert( count( $lookup_binds ) === 3 && $lookup_binds[0]['args'] === [ 601, 500, 42 ], 'exact artifact lookup binds artifact, meeting and group IDs' );

meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['wpdb']->artifacts = [ clone $artifact ];
$denied_artifact_update = $service->update_artifact( 42, 500, 601, [ 'title' => 'Forbidden' ] );
meeting_read_fixture_assert( is_wp_error( $denied_artifact_update ) && meeting_read_fixture_error_status( $denied_artifact_update ) === 403 && $GLOBALS['wpdb']->artifact_read_count === 0, 'denied artifact mutation checks authority before artifact SQL' );
meeting_read_fixture_assert( $GLOBALS['wpdb']->updates === [], 'denied artifact mutation performs no write' );

meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'calendar_event_id' => 0 ] ) ] );
$GLOBALS['meeting_read_fixture']['can_manage'] = true;
$GLOBALS['wpdb']->artifacts = [ clone $artifact ];
$saved_artifact = $service->update_artifact( 42, 500, 601, [ 'title' => 'Saved title' ] );
meeting_read_fixture_assert( is_array( $saved_artifact ) && $saved_artifact['title'] === 'Saved title' && $saved_artifact['id'] === 601 && $saved_artifact['url'] === 'https://drive.google.com/open?id=file%201', 'healthy artifact update retains stored projection' );
meeting_read_fixture_assert( $GLOBALS['wpdb']->artifact_read_count === 2 && count( $GLOBALS['wpdb']->updates ) === 1, 'healthy update retains two scoped reads and one write' );

// A failure after the title write is reported; it does not imply the write rolled back.
meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'calendar_event_id' => 0 ] ) ] );
$GLOBALS['meeting_read_fixture']['can_manage'] = true;
$GLOBALS['wpdb']->artifacts = [ clone $artifact ];
$GLOBALS['wpdb']->next_artifact_fault = [ 'result' => null, 'error' => 'private readback SQL diagnostics' ];
$GLOBALS['wpdb']->fault_on_artifact_read = 2;
$readback_error = $service->update_artifact( 42, 500, 601, [ 'title' => 'Saved title' ] );
$readback_data = is_wp_error( $readback_error ) && is_array( $readback_error->get_error_data() ) ? $readback_error->get_error_data() : [];
meeting_read_fixture_assert(
    is_wp_error( $readback_error )
        && $readback_error->get_error_code() === 'meeting_artifact_write_failed'
        && meeting_read_fixture_error_status( $readback_error ) === 503
        && ( $readback_data['reconciliation_required'] ?? false ) === true
        && ( $readback_data['reconciliation_stage'] ?? '' ) === 'artifact_reference'
        && (int) ( $readback_data['meeting_id'] ?? 0 ) === 500
        && (int) ( $readback_data['group_id'] ?? 0 ) === 42
        && (int) ( $readback_data['artifact_id'] ?? 0 ) === 601
        && $GLOBALS['wpdb']->artifact_read_count === 2
        && ! str_contains( $readback_error->get_error_message(), 'private readback SQL diagnostics' ),
    'postwrite readback failure returns the command-safe reconciliation error without losing its scope'
);
meeting_read_fixture_assert( count( $GLOBALS['wpdb']->updates ) === 1 && $GLOBALS['wpdb']->artifacts[0]->title === 'Saved title', 'readback failure preserves the already stored title' );
meeting_read_fixture_assert( $GLOBALS['meeting_read_fixture']['provider_calls'] === [], 'readback fixture with no calendar performs no provider call' );

// A read error must remain distinct from an absent meeting and retryable by workers.
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['wpdb']->next_meeting_fault = [ 'result' => null, 'error' => 'raw database details must stay private' ];
$detail_read_error = $service->get_meeting( 42, 500 );
meeting_read_fixture_assert(
    is_wp_error( $detail_read_error )
        && $detail_read_error->get_error_code() === 'meeting_read_failed'
        && $detail_read_error->get_error_message() === 'Could not load the meeting.'
        && meeting_read_fixture_error_status( $detail_read_error ) === 503
        && ( $detail_read_error->get_error_data()['retryable'] ?? false ) === true,
    'detail read failure is a stable retryable 503 instead of a false 404'
);
meeting_read_fixture_assert( $detail_read_error->get_error_message() !== 'raw database details must stay private', 'read error does not expose the database message' );

// The normal member and ICS paths retain every detail field and scope both IDs in SQL.
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$detail = $service->get_meeting( 42, 500 );
meeting_read_fixture_assert_full_detail( $detail );
meeting_read_fixture_assert( meeting_read_fixture_scoped_bind_seen( $GLOBALS['wpdb'], 500, 42 ), 'detail SQL binds both route IDs to the row lookup' );

meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'notification_audience' => 'selected' ] ) ] );
$selected_detail = $service->get_meeting( 42, 500 );
meeting_read_fixture_assert( is_array( $selected_detail ) && $selected_detail['notification_audience'] === 'selected', 'selected notification audience survives detail formatting' );

meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$ics = $service->get_meeting_for_ics( 42, 500, false );
meeting_read_fixture_assert_full_detail( $ics );
meeting_read_fixture_assert( meeting_read_fixture_scoped_bind_seen( $GLOBALS['wpdb'], 500, 42 ), 'ordinary ICS SQL binds both route IDs' );

// Exact participants can see their exact meeting; the route group is never authority.
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['meeting_read_fixture']['can_view'] = false;
$GLOBALS['meeting_read_fixture']['participants'] = [ [ 77, 500, 42 ] ];
$participant_detail = $service->get_meeting( 42, 500 );
meeting_read_fixture_assert( is_array( $participant_detail ) && $participant_detail['id'] === 500, 'an exact invited participant retains meeting detail access' );
meeting_read_fixture_assert( $GLOBALS['meeting_read_fixture']['participant_checks'] === 1, 'participant authority is checked only after the exact row is loaded' );
$wrong_group_detail = $service->get_meeting( 43, 500 );
meeting_read_fixture_assert( is_wp_error( $wrong_group_detail ) && $wrong_group_detail->get_error_code() === 'meeting_not_found' && meeting_read_fixture_error_status( $wrong_group_detail ) === 404, 'another route group cannot replay the participant meeting' );
meeting_read_fixture_assert( meeting_read_fixture_scoped_bind_seen( $GLOBALS['wpdb'], 500, 43 ), 'cross-group request remains scoped by the supplied group ID' );

meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['meeting_read_fixture']['can_view'] = false;
$GLOBALS['meeting_read_fixture']['participants'] = [ [ 77, 500, 42 ] ];
$denied_list = $service->list_meetings_page( 42 );
meeting_read_fixture_assert( is_wp_error( $denied_list ) && $denied_list->get_error_code() === 'rest_forbidden' && meeting_read_fixture_error_status( $denied_list ) === 403, 'group list access remains denied before any meeting query' );
meeting_read_fixture_assert( $GLOBALS['wpdb']->queries === [], 'group denial does not reach the read store' );

// A validated ICS token skips actor permission but still cannot widen row scope.
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['meeting_read_fixture']['can_view'] = false;
$validated_ics = $service->get_meeting_for_ics( 42, 500, true );
meeting_read_fixture_assert_full_detail( $validated_ics );
meeting_read_fixture_assert( $GLOBALS['meeting_read_fixture']['group_view_checks'] === 0 && $GLOBALS['meeting_read_fixture']['participant_checks'] === 0, 'validated ICS skips actor permission checks' );
meeting_read_fixture_assert( meeting_read_fixture_scoped_bind_seen( $GLOBALS['wpdb'], 500, 42 ), 'validated ICS still binds exact meeting and group IDs' );

// Search keeps escaped LIKE values as binds, caps at 120, and treats whitespace as no query.
meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'title' => 'Weekly 50%_schedule' ] ) ] );
$blank_search = $service->search_meetings( 42, " \t ", 40 );
meeting_read_fixture_assert( $blank_search === [] && $GLOBALS['wpdb']->queries === [], 'whitespace search returns healthy empty results without SQL' );
$search_rows = $service->search_meetings( 42, 'Weekly 50%_schedule', 500 );
meeting_read_fixture_assert( is_array( $search_rows ) && count( $search_rows ) === 1 && $search_rows[0]['title'] === 'Weekly 50%_schedule', 'search formats the raw store rows' );
$search_bind = null;
foreach ( $GLOBALS['wpdb']->prepare_calls as $call ) {
    if ( strpos( $call['query'], 'OR COALESCE(t.name' ) !== false ) $search_bind = $call;
}
meeting_read_fixture_assert( is_array( $search_bind ) && $search_bind['args'] === [ 42, '%Weekly 50\\%\\_schedule%', '%Weekly 50\\%\\_schedule%', '%Weekly 50\\%\\_schedule%', 120 ], 'search escapes literal percent and underscore and binds the capped limit' );
meeting_read_fixture_assert( strpos( $GLOBALS['wpdb']->queries[0]['sql'], 'Weekly 50%_schedule' ) === false, 'search term remains out of SQL text' );

foreach ( [
    [ 'result' => null, 'error' => '' ],
    [ 'result' => false, 'error' => '' ],
    [ 'result' => [ meeting_read_fixture_row() ], 'error' => 'search rows arrived with a database error' ],
] as $fault ) {
    meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
    $GLOBALS['wpdb']->next_meeting_fault = $fault;
    $failed_search = $service->search_meetings( 42, 'Weekly', 40 );
    meeting_read_fixture_assert( is_wp_error( $failed_search ) && $failed_search->get_error_code() === 'meeting_search_read_failed' && meeting_read_fixture_error_status( $failed_search ) === 503, 'malformed or failed search reads return the explicit 503' );
}
meeting_read_fixture_reset( [] );
meeting_read_fixture_assert( $service->search_meetings( 42, 'No matches', 40 ) === [], 'healthy empty search is an empty array' );

// Scoped and worker raw facades reject each failure shape and preserve true absence.
$scoped_read = new ReflectionMethod( IARF_Meetings_Service::class, 'get_meeting_row' );
$scoped_read->setAccessible( true );
foreach ( [
    [ 'result' => null, 'error' => 'private SQL failure' ],
    [ 'result' => false, 'error' => '' ],
    [ 'result' => meeting_read_fixture_row(), 'error' => 'row returned with an error' ],
] as $fault ) {
    meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
    $GLOBALS['wpdb']->next_meeting_fault = $fault;
    $read_error = $scoped_read->invoke( $service, 42, 500 );
    meeting_read_fixture_assert( is_wp_error( $read_error ) && $read_error->get_error_code() === 'meeting_read_failed' && meeting_read_fixture_error_status( $read_error ) === 503 && ( $read_error->get_error_data()['retryable'] ?? false ) === true, 'scoped false, null-with-error, and object-with-error reads are retryable 503 failures' );
    meeting_read_fixture_assert( $read_error->get_error_message() === 'Could not load the meeting.', 'scoped read failure uses its stable generic message' );
}
meeting_read_fixture_reset( [] );
$healthy_missing = $scoped_read->invoke( $service, 42, 500 );
meeting_read_fixture_assert( is_wp_error( $healthy_missing ) && $healthy_missing->get_error_code() === 'meeting_not_found' && $healthy_missing->get_error_message() === 'Meeting not found.' && meeting_read_fixture_error_status( $healthy_missing ) === 404, 'a healthy scoped miss remains the original 404' );
meeting_read_fixture_assert( ! array_key_exists( 'retryable', (array) $healthy_missing->get_error_data() ), 'store not-found errors do not add retryability data' );

meeting_read_fixture_reset( [] );
$completion_missing = $service->process_scheduled_poll_completion_effect( 500, 'activity', [] );
meeting_read_fixture_assert( is_wp_error( $completion_missing ) && $completion_missing->get_error_code() === 'meeting_not_found' && $completion_missing->get_error_message() === 'The linked meeting no longer exists.' && meeting_read_fixture_error_status( $completion_missing ) === 404 && ( $completion_missing->get_error_data()['retryable'] ?? null ) === false, 'completion facade retains its legacy permanent 404 for a healthy miss' );
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['wpdb']->next_meeting_fault = [ 'result' => null, 'error' => 'private SQL failure' ];
$completion_failure = $service->process_scheduled_poll_completion_effect( 500, 'activity', [] );
meeting_read_fixture_assert( is_wp_error( $completion_failure ) && $completion_failure->get_error_code() === 'meeting_read_failed' && meeting_read_fixture_error_status( $completion_failure ) === 503 && ( $completion_failure->get_error_data()['retryable'] ?? false ) === true, 'completion facade propagates read failure without mapping it to not-found' );

// Schedule and completion stop before authority checks or writes when their initial row read fails.
meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['wpdb']->next_meeting_fault = [ 'result' => null, 'error' => 'schedule row read failed' ];
$schedule_read_failure = $service->mark_scheduled_from_poll( 500, '2099-01-01 12:00:00', '', [ 'defer_side_effects' => true ] );
meeting_read_fixture_assert( is_wp_error( $schedule_read_failure ) && $schedule_read_failure->get_error_code() === 'meeting_read_failed' && meeting_read_fixture_error_status( $schedule_read_failure ) === 503, 'failed schedule lock read propagates its retryable store error' );
meeting_read_fixture_assert( strpos( $GLOBALS['wpdb']->queries[0]['sql'], 'FOR UPDATE' ) !== false && $GLOBALS['wpdb']->updates === [] && $GLOBALS['meeting_read_fixture']['provider_calls'] === [], 'deferred schedule failure reads under the existing lock and causes no write or provider call' );

// This zero-row control must already contain every requested value. A dropped
// write with divergent saved state belongs to the command-persistence fixture.
meeting_read_fixture_reset( [ meeting_read_fixture_row( [
    'scheduled_poll_option' => '',
    'updated_at' => current_time( 'mysql' ),
] ) ] );
$GLOBALS['meeting_read_fixture']['can_manage'] = true;
$healthy_schedule = $service->mark_scheduled_from_poll( 500, '2099-01-01 12:00:00', '', [ 'defer_side_effects' => true ] );
meeting_read_fixture_assert( is_array( $healthy_schedule ) && $healthy_schedule['meeting_id'] === 500, 'healthy deferred scheduling accepts a verified matching no-op update' );
meeting_read_fixture_assert( strpos( $GLOBALS['wpdb']->queries[0]['sql'], 'FOR UPDATE' ) !== false, 'deferred scheduling preserves the FOR UPDATE clause' );

meeting_read_fixture_reset( [ meeting_read_fixture_row() ] );
$GLOBALS['wpdb']->next_meeting_fault = [ 'result' => false, 'error' => '' ];
$completion_initial_failure = $service->complete_scheduled_from_poll( 500 );
meeting_read_fixture_assert( is_wp_error( $completion_initial_failure ) && $completion_initial_failure->get_error_code() === 'meeting_read_failed' && meeting_read_fixture_error_status( $completion_initial_failure ) === 503, 'completion initial read failure returns before later effects' );
meeting_read_fixture_assert( $GLOBALS['wpdb']->updates === [] && $GLOBALS['meeting_read_fixture']['provider_calls'] === [], 'failed completion read causes no write or provider call' );
}

// The real outbox retries transient read errors, dead-letters healthy misses, and avoids repeat reads.
meeting_read_fixture_reset( [ meeting_read_fixture_row( [ 'zoom_created' => 0 ] ) ] );
$GLOBALS['wpdb']->jobs = [
    701 => (object) [
        'id' => 701, 'meeting_id' => 500, 'call_identity' => 'call-read-error', 'effect' => 'zoom', 'requested' => 1,
        'intent' => json_encode( [ 'selected_start_at' => '2099-01-01 12:00:00', 'effect_identity' => str_repeat( 'a', 64 ) ] ),
        'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
    ],
    702 => (object) [
        'id' => 702, 'meeting_id' => 501, 'call_identity' => 'call-missing', 'effect' => 'zoom', 'requested' => 1,
        'intent' => json_encode( [ 'selected_start_at' => '2099-01-01 12:00:00', 'effect_identity' => str_repeat( 'b', 64 ) ] ),
        'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
    ],
    703 => (object) [
        'id' => 703, 'meeting_id' => 500, 'call_identity' => 'call-already-complete', 'effect' => 'zoom', 'requested' => 1,
        'intent' => json_encode( [ 'selected_start_at' => '2099-01-01 12:00:00', 'effect_identity' => str_repeat( 'c', 64 ) ] ),
        'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
    ],
    704 => (object) [
        'id' => 704, 'meeting_id' => 500, 'call_identity' => 'call-lost-lease', 'effect' => 'zoom', 'requested' => 1,
        'intent' => json_encode( [ 'selected_start_at' => '2099-01-01 12:00:00', 'effect_identity' => str_repeat( 'd', 64 ) ] ),
        'state' => 'queued', 'attempts' => 0, 'lease_token' => '',
    ],
];
$GLOBALS['wpdb']->next_meeting_fault = [ 'result' => null, 'error' => 'worker read unavailable' ];
IARF_Poll_Completion_Outbox::process_scheduled_effect( 701 );
meeting_read_fixture_assert( $GLOBALS['wpdb']->jobs[701]->state === 'retryable' && $GLOBALS['wpdb']->jobs[701]->attempts === 1 && $GLOBALS['wpdb']->jobs[701]->last_error_code === 'meeting_read_failed', 'real worker records transient meeting read failure as retryable; observed ' . $GLOBALS['wpdb']->jobs[701]->state . '/' . $GLOBALS['wpdb']->jobs[701]->last_error_code );
$first_read_failure_state = $GLOBALS['wpdb']->jobs[701]->state;
$first_read_failure_code = $GLOBALS['wpdb']->jobs[701]->last_error_code;
meeting_read_fixture_assert( count( $GLOBALS['meeting_read_fixture']['scheduled'] ) === 1, 'real worker schedules retry after failed meeting read' );

IARF_Poll_Completion_Outbox::process_scheduled_effect( 702 );
meeting_read_fixture_assert( $GLOBALS['wpdb']->jobs[702]->state === 'dead_letter' && $GLOBALS['wpdb']->jobs[702]->attempts === 1 && $GLOBALS['wpdb']->jobs[702]->last_error_code === 'meeting_not_found', 'real worker dead-letters a healthy missing meeting without retry' );

$GLOBALS['wpdb']->jobs[701]->next_attempt_at = null;
$reads_before_701_retry = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
IARF_Poll_Completion_Outbox::process_scheduled_effect( 701 );
$reads_after_701_retry = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
meeting_read_fixture_assert( $GLOBALS['wpdb']->jobs[701]->state === 'succeeded' && $GLOBALS['wpdb']->jobs[701]->attempts === 2 && $reads_after_701_retry === $reads_before_701_retry + 2, 'the same retryable job recovers on attempt two after outer and locked canonical reads' );
IARF_Poll_Completion_Outbox::process_scheduled_effect( 701 );
$reads_after_701_repeat = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
meeting_read_fixture_assert( $reads_after_701_repeat === $reads_after_701_retry, 'repeated recovered job 701 does not issue another meeting select' );

$reads_before_control_703 = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
IARF_Poll_Completion_Outbox::process_scheduled_effect( 703 );
$reads_after_control_703 = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
meeting_read_fixture_assert( $GLOBALS['wpdb']->jobs[703]->state === 'succeeded' && $reads_after_control_703 === $reads_before_control_703 + 2, 'separate already-complete control succeeds after refreshing its scheduled Zoom URL under the lock' );
IARF_Poll_Completion_Outbox::process_scheduled_effect( 703 );
$reads_after_control_repeat = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
meeting_read_fixture_assert( $reads_after_control_repeat === $reads_after_control_703, 'separate succeeded control repeat does not read the meeting again' );

$GLOBALS['wpdb']->fail_heartbeat_on = $GLOBALS['wpdb']->heartbeat_count + 2;
$reads_before_lost_lease = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
IARF_Poll_Completion_Outbox::process_scheduled_effect( 704 );
$reads_after_lost_lease = count( array_filter( $GLOBALS['wpdb']->queries, static function( $query ) {
    return $query['method'] === 'get_row' && strpos( $query['sql'], 'wp_iarf_group_meetings' ) !== false;
} ) );
meeting_read_fixture_assert( $GLOBALS['wpdb']->jobs[704]->state === 'retryable' && $reads_after_lost_lease === $reads_before_lost_lease, 'lost lease exits before the worker reads a meeting row' );
meeting_read_fixture_assert( $GLOBALS['meeting_read_fixture']['provider_calls'] === [], 'all read and worker failure paths make no provider calls' );

echo wp_json_encode( [
    'status' => 'passed',
    'checks' => $GLOBALS['meeting_read_fixture']['checks'],
    'artifact_projection' => isset( $detail_artifacts ) ? [
        'rows' => count( $detail_artifacts ),
        'bytes' => strlen( wp_json_encode( $detail_artifacts ) ),
        'sha256' => hash( 'sha256', wp_json_encode( $detail_artifacts ) ),
        'full_detail_selects' => 3,
        'artifact_selects' => 1,
    ] : null,
    'queries' => [
        'scoped_detail_bind' => [ 500, 42 ],
        'scoped_cross_group_bind' => [ 500, 43 ],
        'search_escaped_like' => '%Weekly 50\\%\\_schedule%',
        'search_limit' => 120,
    ],
    'worker_states' => [
        'transient_read_error_first_attempt' => $first_read_failure_state . '/' . $first_read_failure_code,
        'same_job_recovery' => $GLOBALS['wpdb']->jobs[701]->state . '/attempts-' . $GLOBALS['wpdb']->jobs[701]->attempts,
        'healthy_missing' => $GLOBALS['wpdb']->jobs[702]->state,
        'separate_already_complete_control' => $GLOBALS['wpdb']->jobs[703]->state,
        'lost_lease' => $GLOBALS['wpdb']->jobs[704]->state,
    ],
], JSON_PRETTY_PRINT ) . "\n";
