<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

/*
 * Isolated reconciliation fixture for the Meetings -> Events calendar seam.
 * It loads the real Meetings/Events services, repository, stores and poll
 * completion outbox, while replacing only the REST controller/provider edge
 * and wpdb with stateful in-memory doubles.
 */

$meetingCalendarRoot = getenv( 'IARF_MEETING_CALENDAR_SOURCE_ROOT' );
if ( ! is_string( $meetingCalendarRoot ) || $meetingCalendarRoot === '' ) {
    $meetingCalendarRoot = dirname( __DIR__ );
}
$meetingCalendarRoot = realpath( $meetingCalendarRoot ) ?: $meetingCalendarRoot;
$meetingCalendarCase = 'all';
$meetingCalendarReport = false;
foreach ( array_slice( $argv ?? [], 1 ) as $meetingCalendarArg ) {
    if ( str_starts_with( $meetingCalendarArg, '--case=' ) ) {
        $meetingCalendarCase = substr( $meetingCalendarArg, 7 );
    } elseif ( $meetingCalendarArg === '--report-case' ) {
        $meetingCalendarReport = true;
    }
}
if ( $meetingCalendarCase === 'all' ) {
    $envCase = getenv( 'IARF_MEETING_CALENDAR_CASE' );
    if ( is_string( $envCase ) && $envCase !== '' ) {
        $meetingCalendarCase = $envCase;
    }
}

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', $meetingCalendarRoot . DIRECTORY_SEPARATOR );
}

final class WP_Error {
    private string $code;
    private string $message;
    private $data;

    public function __construct( string $code = '', string $message = '', $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data() {
        return $this->data;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

final class WP_REST_Response {
    private $data;
    private int $status;
    private bool $error;

    public function __construct( $data = null, int $status = 200, bool $error = false ) {
        $this->data = $data;
        $this->status = $status;
        $this->error = $error;
    }

    public function is_error(): bool {
        return $this->error;
    }

    public function as_error() {
        return $this->error && $this->data instanceof WP_Error ? $this->data : null;
    }

    public function get_data() {
        return $this->data instanceof WP_Error ? [
            'code' => $this->data->get_error_code(),
            'message' => $this->data->get_error_message(),
            'data' => $this->data->get_error_data(),
        ] : $this->data;
    }

    public function get_status(): int {
        return $this->status;
    }
}

function rest_convert_error_to_response( WP_Error $error ): WP_REST_Response {
    $data = $error->get_error_data();
    return new WP_REST_Response( $error, (int) ( is_array( $data ) ? ( $data['status'] ?? 500 ) : 500 ), true );
}

function rest_ensure_response( $value ): WP_REST_Response {
    return $value instanceof WP_REST_Response ? $value : new WP_REST_Response( $value );
}

final class WP_REST_Request implements ArrayAccess {
    private string $method;
    private string $route;
    private array $params = [];

    public function __construct( string $method = 'GET', string $route = '' ) {
        $this->method = strtoupper( $method );
        $this->route = $route;
    }

    public function get_method(): string {
        return $this->method;
    }

    public function get_route(): string {
        return $this->route;
    }

    public function set_param( string $key, $value ): void {
        $this->params[$key] = $value;
    }

    public function get_param( string $key ) {
        return $this->params[$key] ?? null;
    }

    public function get_params(): array {
        return $this->params;
    }

    public function offsetExists( mixed $offset ): bool {
        return array_key_exists( (string) $offset, $this->params );
    }

    public function offsetGet( mixed $offset ): mixed {
        return $this->params[(string) $offset] ?? null;
    }

    public function offsetSet( mixed $offset, mixed $value ): void {
        $this->params[(string) $offset] = $value;
    }

    public function offsetUnset( mixed $offset ): void {
        unset( $this->params[(string) $offset] );
    }
}

function get_current_user_id(): int {
    return (int) ( $GLOBALS['meeting_calendar_user_id'] ?? 61 );
}

function wp_set_current_user( int $user_id ): int {
    $GLOBALS['meeting_calendar_user_id'] = $user_id;
    return $user_id;
}

function user_can( int $user_id, string $capability ): bool {
    return false;
}

function iarf_meetings_user_can_manage_group( int $user_id, int $group_id ): bool {
    return $group_id === 42 && in_array( $user_id, $GLOBALS['meeting_calendar_managers'] ?? [ 61, 77 ], true );
}

function iarf_meetings_user_can_view_group( int $user_id, int $group_id ): bool {
    return $group_id === 42;
}

function groups_get_groupmeta( int $group_id, string $key, bool $single = true ) {
    return $group_id === 42 ? '1' : '0';
}

function groups_get_group( array $args ): object {
    if ( ! empty( $GLOBALS['meeting_calendar_throw_on_group'] ) ) {
        throw new RuntimeException( 'Fixture private group lookup exception' );
    }
    $groupId = (int) ( $args['group_id'] ?? 0 );
    return (object) [ 'id' => $groupId, 'name' => $groupId === 42 ? 'Fixture Group' : 'Foreign Group' ];
}

function iarf_meetings_gdrive_folder_url( string $folderId ): string {
    return $folderId === '' ? '' : 'https://drive.example.test/folder/' . rawurlencode( $folderId );
}

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $value ) ?? '' );
}

function sanitize_text_field( $value ): string {
    return trim( strip_tags( (string) $value ) );
}

function absint( $value ): int {
    return abs( (int) $value );
}

function wp_json_encode( $value ): string|false {
    return json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

/** Stand-in for WordPress's paragraph function: blank lines split paragraphs, and text that is already a paragraph is left as it is. */
function wpautop( string $text ): string {
	if ( str_starts_with( trim( $text ), '<p' ) ) return $text;
	$paragraphs = preg_split( "/\n\s*\n/", trim( $text ) ) ?: [];
	return implode( "\n", array_map( static fn( string $paragraph ): string => '<p>' . $paragraph . '</p>', $paragraphs ) );
}
function wp_kses_post( $value ): string {
    return (string) $value;
}

function wp_strip_all_tags( $value ): string {
    return strip_tags( (string) $value );
}

function esc_url( $value ): string {
    return (string) $value;
}

function esc_html( $value ): string {
    return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function esc_attr( $value ): string {
    return esc_html( $value );
}

function wp_create_nonce( string $action ): string {
    return 'fixture-nonce';
}

function rest_url( string $path = '' ): string {
    return 'https://network.example.test/wp-json/' . ltrim( $path, '/' );
}

function add_query_arg( string $key, $value, string $url ): string {
    return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurlencode( $key ) . '=' . rawurlencode( (string) $value );
}

function current_time( string $type ): string {
    return '2026-10-03 12:00:00';
}

function iarf_meetings_sanitize_audience( $value ): string {
    return $value === 'public' ? 'public' : 'network_members';
}

function wp_schedule_single_event( int $timestamp, string $hook, array $args = [] ): bool {
    $GLOBALS['meeting_calendar_scheduled'][] = [ $timestamp, $hook, $args ];
    return true;
}

function wp_next_scheduled( string $hook, array $args = [] ) {
    return false;
}

/**
 * Stateful wpdb fake: SQL is recorded with its bind arguments and persistence
 * behavior follows matched rows, changed values, and compare-and-set predicates.
 */
final class Meeting_Calendar_Fixture_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public int $insert_id = 0;
    public array $meetings = [];
    public array $artifacts = [];
    public array $events = [];
    public array $outbox = [];
    public array $queries = [];
    public array $updates = [];
    public array $prepared = [];
    public array $busy_locks = [];
    public array $held_locks = [];
    public array $lock_acquires = [];
    public array $lock_releases = [];
    public array $lock_max_depth = [];
    public array $lock_remaining_after_release = [];
    public array $release_connection_loss = [];
    public string|null $source_fault = null;
    public array $update_faults = [];
    public array $read_faults = [];
    public $before_update = null;
    public $after_update_noop = null;
    public int $next_event_id = 701;
    public int $next_outbox_id = 1;
    public int $transaction_calls = 0;

    public function prepare( string $query, ...$args ): string {
        $index = 0;
        $prepared = preg_replace_callback( '/%[dfs]/', function( array $match ) use ( &$index, $args ): string {
            $value = $args[$index] ?? null;
            $index++;
            $type = $match[0][1];
            if ( $type === 'd' ) {
                return (string) (int) $value;
            }
            if ( $type === 'f' ) {
                return (string) (float) $value;
            }
            return "'" . str_replace( [ '\\\\', "'" ], [ '\\\\\\\\', "\\\\'" ], (string) $value ) . "'";
        }, $query );
        $prepared = is_string( $prepared ) ? $prepared : $query;
        $this->prepared[$prepared] = [ 'template' => $query, 'args' => $args ];
        return $prepared;
    }

    private function info( string $query ): array {
        return $this->prepared[$query] ?? [ 'template' => $query, 'args' => [] ];
    }

    private function record( string $method, string $query ): array {
        $info = $this->info( $query );
        $this->queries[] = [ 'method' => $method, 'sql' => $query, 'bindargs' => $info['args'] ];
        $this->last_error = '';
        return $info;
    }

    public function get_var( string $query ) {
        $info = $this->record( 'get_var', $query );
        $sql = $info['template'];
        $args = $info['args'];

        if ( str_contains( $sql, 'GET_LOCK' ) ) {
            $name = (string) ( $args[0] ?? '' );
            $this->lock_acquires[$name] = ( $this->lock_acquires[$name] ?? 0 ) + 1;
            if ( ! empty( $this->busy_locks[$name] ) ) {
                return 0;
            }
            $this->held_locks[$name] = ( $this->held_locks[$name] ?? 0 ) + 1;
            $this->lock_max_depth[$name] = max( $this->lock_max_depth[$name] ?? 0, $this->held_locks[$name] );
            return 1;
        }
        if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
            $name = (string) ( $args[0] ?? '' );
            $this->lock_releases[$name] = ( $this->lock_releases[$name] ?? 0 ) + 1;
            if ( ! empty( $this->release_connection_loss[$name] ) ) {
                unset( $this->held_locks[$name] );
                $this->last_error = 'Fixture private connection-loss diagnostic';
                return null;
            }
            if ( empty( $this->held_locks[$name] ) ) {
                return 0;
            }
            $this->held_locks[$name]--;
            $this->lock_remaining_after_release[$name][] = $this->held_locks[$name];
            if ( $this->held_locks[$name] === 0 ) {
                unset( $this->held_locks[$name] );
            }
            return 1;
        }
        if ( stripos( $sql, 'SHOW TABLES LIKE' ) !== false ) {
            $table = trim( (string) ( $args[0] ?? '' ), "'" );
            return $table === $this->prefix . 'iarf_cal_events' ? $table : null;
        }
        if ( str_contains( $sql, 'SELECT group_id FROM' ) && str_contains( $sql, 'iarf_group_meetings' ) ) {
            $meetingId = (int) ( $args[0] ?? 0 );
            return isset( $this->meetings[$meetingId] ) ? (int) $this->meetings[$meetingId]->group_id : null;
        }
        if ( str_contains( $sql, 'source_type = %s' ) && str_contains( $sql, 'source_sub_id = %d' ) ) {
            return $this->sourceLookup( $info );
        }
        if ( str_contains( $sql, 'COUNT(*)' ) && str_contains( $sql, "state = 'running'" ) ) {
            $jobId = (int) ( $args[0] ?? 0 );
            $token = (string) ( $args[1] ?? '' );
            $job = $this->outbox[$jobId] ?? null;
            return $job && $job->state === 'running' && $job->lease_token === $token ? 1 : 0;
        }
        return null;
    }

    private function sourceLookup( array $info ) {
        if ( $this->source_fault !== null ) {
            return $this->applySourceFault( $this->source_fault );
        }
        $args = $info['args'];
        $sql = $info['template'];
        $exactEventId = 0;
        $sourceRevision = null;
        if ( str_contains( $sql, 'source_revision = %s' ) ) {
            $sourceType = (string) ( $args[0] ?? '' );
            $sourceId = (int) ( $args[1] ?? 0 );
            $sourceSubId = (int) ( $args[2] ?? 0 );
            $sourceRevision = (string) ( $args[3] ?? '' );
        } elseif ( preg_match( '/WHERE\\s+id\\s*=\\s*%d\\s+AND\\s+source_type\\s*=\\s*%s/i', $sql ) ) {
            $exactEventId = (int) ( $args[0] ?? 0 );
            $sourceType = (string) ( $args[1] ?? '' );
            $sourceId = (int) ( $args[2] ?? 0 );
            $sourceSubId = (int) ( $args[3] ?? 0 );
        } else {
            $sourceType = (string) ( $args[0] ?? '' );
            $sourceId = (int) ( $args[1] ?? 0 );
            $sourceSubId = (int) ( $args[2] ?? 0 );
        }
        $rootOnly = (bool) preg_match( '/parent_id\s*=\s*0/i', $sql );
        $matches = [];
        foreach ( $this->events as $event ) {
            if ( $exactEventId > 0 && (int) $event->id !== $exactEventId ) continue;
            if ( (string) ( $event->source_type ?? '' ) !== $sourceType ) continue;
            if ( (int) ( $event->source_id ?? 0 ) !== $sourceId ) continue;
            if ( (int) ( $event->source_sub_id ?? 0 ) !== $sourceSubId ) continue;
            if ( $rootOnly && (int) ( $event->parent_id ?? 0 ) !== 0 ) continue;
            if ( $sourceRevision !== null && (string) ( $event->source_revision ?? '' ) !== $sourceRevision ) continue;
            $matches[] = (int) $event->id;
        }
        sort( $matches );
        return $matches[0] ?? null;
    }

    private function applySourceFault( string $mode ) {
        if ( $mode === 'null_error' ) {
            $this->last_error = 'Fixture private source lookup diagnostic';
            return null;
        }
        if ( $mode === 'false_clean' ) {
            return false;
        }
        if ( $mode === 'malformed' ) {
            return (object) [ 'unexpected' => 'fixture result' ];
        }
        if ( $mode === 'throw' ) {
            throw new RuntimeException( 'Fixture private source lookup exception' );
        }
        return null;
    }

    private function takeReadFault( string $kind ) {
        if ( empty( $this->read_faults[$kind] ) ) return null;
        return array_shift( $this->read_faults[$kind] );
    }

    private function applyReadFault( string $mode ) {
        if ( $mode === 'error' ) {
            $this->last_error = 'Fixture private scoped read diagnostic';
            return null;
        }
        if ( $mode === 'false' ) return false;
        if ( $mode === 'malformed' ) return 'malformed row';
        if ( $mode === 'throw' ) throw new RuntimeException( 'Fixture private scoped read exception' );
        return null;
    }

    public function get_row( string $query ) {
        $info = $this->record( 'get_row', $query );
        $sql = $info['template'];
        $args = $info['args'];

        if ( str_contains( $sql, 'source_type = %s' ) && str_contains( $sql, 'source_sub_id = %d' ) ) {
            $fault = $this->source_fault;
            if ( $fault !== null ) return $this->applySourceFault( $fault );
            $id = $this->sourceLookup( $info );
            return $id === null ? null : (object) [ 'id' => $id ];
        }
        if ( str_contains( $sql, $this->prefix . 'iarf_cal_events' ) && $this->source_fault !== null ) {
            return $this->applySourceFault( $this->source_fault );
        }
        if ( str_contains( $sql, 'FROM ' . $this->prefix . 'iarf_cal_events' ) ) {
            $eventId = (int) ( $args[0] ?? 0 );
            return isset( $this->events[$eventId] ) ? clone $this->events[$eventId] : null;
        }
        if ( str_contains( $sql, 'FROM ' . $this->prefix . 'iarf_group_meetings' ) ) {
            $fault = $this->takeReadFault( 'meeting' );
            if ( $fault !== null ) return $this->applyReadFault( (string) $fault );
            $meetingId = (int) ( $args[0] ?? 0 );
            $meeting = $this->meetings[$meetingId] ?? null;
            if ( $meeting && str_contains( $sql, 'group_id = %d' ) ) {
                $expectedGroup = (int) ( $args[1] ?? 0 );
                if ( (int) $meeting->group_id !== $expectedGroup ) return null;
            }
            return $meeting ? clone $meeting : null;
        }
        if ( str_contains( $sql, 'FROM ' . $this->prefix . 'iarf_poll_completion_outbox' ) ) {
            $jobId = (int) ( $args[0] ?? 0 );
            return isset( $this->outbox[$jobId] ) ? clone $this->outbox[$jobId] : null;
        }
        if ( str_contains( $sql, 'FROM ' . $this->prefix . 'iarf_group_meeting_artifacts' ) ) {
            $artifactId = (int) ( $args[0] ?? 0 );
            $artifact = $this->artifacts[$artifactId] ?? null;
            if ( $artifact && isset( $args[1], $args[2] ) ) {
                if ( (int) $artifact->meeting_id !== (int) $args[1] || (int) $artifact->group_id !== (int) $args[2] ) {
                    return null;
                }
            }
            return $artifact ? clone $artifact : null;
        }
        return null;
    }

    public function get_results( string $query ) {
        $info = $this->record( 'get_results', $query );
        $sql = $info['template'];
        $args = $info['args'];
        if ( str_contains( $sql, 'FROM ' . $this->prefix . 'iarf_group_meeting_artifacts' ) ) {
            $meetingId = (int) ( $args[0] ?? 0 );
            $groupId = str_contains( $sql, 'group_id = %d' ) ? (int) ( $args[1] ?? 0 ) : null;
            $sharedOnly = str_contains( $sql, 'shared_with_calendar = 1' );
            $rows = [];
            foreach ( $this->artifacts as $artifact ) {
                if ( (int) $artifact->meeting_id !== $meetingId ) continue;
                if ( $groupId !== null && (int) $artifact->group_id !== $groupId ) continue;
                if ( $sharedOnly && empty( $artifact->shared_with_calendar ) ) continue;
                $rows[] = clone $artifact;
            }
            usort( $rows, static fn( object $a, object $b ): int => [ (int) $a->sort_order, (int) $a->id ] <=> [ (int) $b->sort_order, (int) $b->id ] );
            return $rows;
        }
        if ( str_contains( $sql, 'FROM ' . $this->prefix . 'iarf_poll_completion_outbox' ) && str_contains( $sql, 'WHERE call_identity = %s' ) ) {
            $identity = (string) ( $args[0] ?? '' );
            $rows = [];
            foreach ( $this->outbox as $job ) {
                if ( $job->call_identity === $identity ) {
                    $rows[] = (object) [ 'effect' => $job->effect, 'requested' => $job->requested, 'state' => $job->state ];
                }
            }
            return $rows;
        }
        return [];
    }

    public function get_col( string $query ): array {
        $this->record( 'get_col', $query );
        return [];
    }

    private function sameValue( $left, $right ): bool {
        if ( is_numeric( $left ) && is_numeric( $right ) ) {
            return (string) ( 0 + $left ) === (string) ( 0 + $right );
        }
        return $left === $right || (string) $left === (string) $right;
    }

    private function matches( object $row, array $where ): bool {
        foreach ( $where as $key => $expected ) {
            if ( ! property_exists( $row, (string) $key ) || ! $this->sameValue( $row->{$key}, $expected ) ) return false;
        }
        return true;
    }

    private function changed( object $row, array $data ): bool {
        foreach ( $data as $key => $value ) {
            if ( ! property_exists( $row, (string) $key ) || ! $this->sameValue( $row->{$key}, $value ) ) return true;
        }
        return false;
    }

    private function updateFault( string $table, array $data ): ?string {
        foreach ( array_keys( $data ) as $field ) {
            $key = $table . ':' . $field;
            if ( ! empty( $this->update_faults[$key] ) ) {
                return array_shift( $this->update_faults[$key] );
            }
        }
        return null;
    }

    public function update( string $table, array $data, array $where, array $format = [], array $whereFormat = [] ) {
        $this->last_error = '';
        $this->updates[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        if ( is_callable( $this->before_update ) ) {
            $callback = $this->before_update;
            $this->before_update = null;
            $callback( $this, $table, $data, $where );
        }

        $fault = $this->updateFault( $table, $data );
        if ( $fault === 'false' ) return false;
        if ( $fault === 'error' ) {
            $this->last_error = 'Fixture private update diagnostic';
            return false;
        }
        if ( $fault === 'throw' ) throw new RuntimeException( 'Fixture private update exception' );

        if ( $table === $this->prefix . 'iarf_group_meetings' ) {
            foreach ( $this->meetings as $meeting ) {
                if ( ! $this->matches( $meeting, $where ) ) continue;
                if ( ! $this->changed( $meeting, $data ) ) {
                    if ( is_callable( $this->after_update_noop ) ) {
                        $callback = $this->after_update_noop;
                        $this->after_update_noop = null;
                        $callback( $this, $table, $data, $where );
                    }
                    return 0;
                }
                foreach ( $data as $key => $value ) $meeting->{$key} = $value;
                return 1;
            }
            return 0;
        }
        if ( $table === $this->prefix . 'iarf_poll_completion_outbox' ) {
            foreach ( $this->outbox as $job ) {
                if ( ! $this->matches( $job, $where ) ) continue;
                if ( ! $this->changed( $job, $data ) ) return 0;
                foreach ( $data as $key => $value ) $job->{$key} = $value;
                return 1;
            }
            return 0;
        }
        return 0;
    }

    public function query( string $query ) {
        $info = $this->record( 'query', $query );
        $sql = $info['template'];
        $args = $info['args'];
        if ( in_array( strtoupper( trim( $sql ) ), [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], true ) ) {
            $this->transaction_calls++;
            return 1;
        }
        if ( str_starts_with( ltrim( $sql ), 'INSERT INTO ' . $this->prefix . 'iarf_poll_completion_outbox' ) ) {
            $identity = (string) ( $args[0] ?? '' );
            $effectIdentity = (string) ( $args[6] ?? '' );
            foreach ( $this->outbox as $existing ) {
                if ( $existing->effect_identity === $effectIdentity ) return 1;
            }
            $id = $this->next_outbox_id++;
            $this->outbox[$id] = (object) [
                'id' => $id,
                'call_identity' => $identity,
                'poll_id' => (int) ( $args[1] ?? 0 ),
                'meeting_id' => (int) ( $args[2] ?? 0 ),
                'selected_option' => (string) ( $args[3] ?? '' ),
                'selected_start_at' => (string) ( $args[4] ?? '' ),
                'effect' => (string) ( $args[5] ?? '' ),
                'effect_identity' => $effectIdentity,
                'intent' => (string) ( $args[7] ?? '' ),
                'requested' => (int) ( $args[8] ?? 0 ),
                'state' => (string) ( $args[9] ?? '' ),
                'attempts' => 0,
                'next_attempt_at' => ( (string) ( $args[9] ?? '' ) === 'queued' ) ? '2000-01-01 00:00:00' : null,
                'lease_token' => null,
                'locked_at' => null,
                'last_error_code' => '',
                'last_error' => '',
                'completed_at' => null,
                'updated_at' => '2026-10-03 12:00:00',
            ];
            return 1;
        }
        if ( str_contains( $sql, "SET state = 'running'" ) && str_contains( $sql, 'lease_token = %s' ) ) {
            $token = (string) ( $args[0] ?? '' );
            $jobId = (int) ( $args[1] ?? 0 );
            $job = $this->outbox[$jobId] ?? null;
            if ( ! $job || ! in_array( $job->state, [ 'queued', 'retryable' ], true ) ) return 0;
            if ( $job->next_attempt_at !== null && strtotime( (string) $job->next_attempt_at ) > time() ) return 0;
            $job->state = 'running';
            $job->lease_token = $token;
            $job->locked_at = '2026-10-03 12:00:00';
            $job->attempts++;
            return 1;
        }
        if ( str_contains( $sql, 'SET locked_at = UTC_TIMESTAMP()' ) ) {
            $jobId = (int) ( $args[0] ?? 0 );
            $token = (string) ( $args[1] ?? '' );
            $job = $this->outbox[$jobId] ?? null;
            if ( ! $job || $job->state !== 'running' || $job->lease_token !== $token ) return 0;
            $job->locked_at = '2026-10-03 12:00:00';
            return 1;
        }
        return 1;
    }

    public function delete( string $table, array $where = [], array $whereFormat = [] ): int {
        if ( $table === $this->prefix . 'iarf_group_meetings' ) {
            foreach ( $this->meetings as $id => $meeting ) {
                if ( $this->matches( $meeting, $where ) ) {
                    unset( $this->meetings[$id] );
                    return 1;
                }
            }
        }
        return 0;
    }
}

/**
 * Controller boundary double. It stores Calendar rows in the fake database,
 * records every dispatch, and validates meeting source writes through the real
 * Meetings service authorization method.
 */
final class IARF_Cal_REST_Events_Controller {
    public array $requests = [];
    public bool $delete_false_success = false;
    public ?string $failure = null;
    public $after_delete = null;

    private function log( string $method, int $eventId, array $params ): void {
        global $wpdb;
        $lockName = meeting_calendar_expected_lock_name();
        $this->requests[] = [
            'method' => $method,
            'event_id' => $eventId,
            'params' => $params,
            'lock_depth' => (int) ( $wpdb->held_locks[$lockName] ?? 0 ),
        ];
    }

    private function sourceAuthorized( array $params ): bool {
        if ( (string) ( $params['source_type'] ?? '' ) !== 'iarf_meeting' ) return false;
        $meetingId = (int) ( $params['source_id'] ?? $params['meeting_id'] ?? 0 );
        $groupId = (int) ( $params['source_sub_id'] ?? $params['working_group_id'] ?? 0 );
        return IARF_Meetings_Service::can_manage_calendar_source( $meetingId, $groupId, get_current_user_id() );
    }

    private function failIfConfigured() {
        if ( $this->failure === 'throw' ) throw new RuntimeException( 'Fixture private controller exception' );
        if ( $this->failure === 'error' ) return new WP_Error( 'fixture_calendar_failure', 'Calendar operation failed.', [ 'status' => 503, 'retryable' => true ] );
        return null;
    }

    public function create_item( WP_REST_Request $request ) {
        $params = $request->get_params();
        $this->log( 'POST', 0, $params );
        $failure = $this->failIfConfigured();
        if ( $failure ) return $failure;
        if ( ! $this->sourceAuthorized( $params ) ) {
            return new WP_Error( 'rest_invalid_source_owner', 'The meeting source could not be verified.', [ 'status' => 403 ] );
        }
        global $wpdb;
        $id = $wpdb->next_event_id++;
        $event = (object) array_merge( $params, [ 'id' => $id, 'parent_id' => 0 ] );
        $wpdb->events[$id] = $event;
        return [ 'id' => $id, 'title' => (string) ( $event->title ?? '' ), 'source_type' => (string) ( $event->source_type ?? '' ) ];
    }

    public function update_item( WP_REST_Request $request ) {
        $params = $request->get_params();
        $eventId = (int) $request->get_param( 'id' );
        $this->log( $request->get_method(), $eventId, $params );
        $failure = $this->failIfConfigured();
        if ( $failure ) return $failure;
        global $wpdb;
        $event = $wpdb->events[$eventId] ?? null;
        if ( ! $event || ! $this->sourceAuthorized( $params ) ) {
            return new WP_Error( 'rest_invalid_source_owner', 'The meeting source could not be verified.', [ 'status' => 403 ] );
        }
        if ( (string) ( $event->source_type ?? '' ) !== (string) ( $params['source_type'] ?? '' )
            || (int) ( $event->source_id ?? 0 ) !== (int) ( $params['source_id'] ?? 0 )
            || (int) ( $event->source_sub_id ?? 0 ) !== (int) ( $params['source_sub_id'] ?? 0 )
        ) {
            return new WP_Error( 'rest_source_owned', 'The target event belongs to another source.', [ 'status' => 403 ] );
        }
        foreach ( $params as $key => $value ) {
            if ( $key !== 'id' ) $event->{$key} = $value;
        }
        return [ 'id' => $eventId, 'title' => (string) ( $event->title ?? '' ), 'source_type' => (string) ( $event->source_type ?? '' ) ];
    }

    public function delete_item( WP_REST_Request $request ) {
        $eventId = (int) $request->get_param( 'id' );
        $this->log( 'DELETE', $eventId, $request->get_params() );
        $failure = $this->failIfConfigured();
        if ( $failure ) return $failure;
        global $wpdb;
        $event = $wpdb->events[$eventId] ?? null;
        if ( ! $event ) return [ 'deleted' => false, 'id' => $eventId ];
        $source = [
            'source_type' => (string) ( $event->source_type ?? '' ),
            'source_id' => (int) ( $event->source_id ?? 0 ),
            'source_sub_id' => (int) ( $event->source_sub_id ?? 0 ),
            'working_group_id' => (int) ( $event->working_group_id ?? 0 ),
        ];
        if ( ! $this->sourceAuthorized( $source ) ) {
            return new WP_Error( 'rest_source_owned', 'The target event belongs to another source.', [ 'status' => 403 ] );
        }
        if ( $this->delete_false_success ) {
            return [ 'deleted' => true, 'id' => $eventId ];
        }
        unset( $wpdb->events[$eventId] );
        if ( is_callable( $this->after_delete ) ) {
            $callback = $this->after_delete;
            $this->after_delete = null;
            $callback( $wpdb, $eventId );
        }
        return [ 'deleted' => true, 'id' => $eventId ];
    }

    public function get_item( WP_REST_Request $request ) {
        global $wpdb;
        $eventId = (int) $request->get_param( 'id' );
        return isset( $wpdb->events[$eventId] ) ? (array) $wpdb->events[$eventId] : new WP_Error( 'rest_event_not_found', 'Event not found.', [ 'status' => 404 ] );
    }

    public function get_items( WP_REST_Request $request ) {
        global $wpdb;
        return array_values( array_map( static fn( object $event ): array => (array) $event, $wpdb->events ) );
    }
}

final class Meeting_Calendar_Fixture_Failure extends RuntimeException {
    public array $report;

    public function __construct( string $message, array $report ) {
        parent::__construct( $message );
        $this->report = $report;
    }
}

final class Meeting_Calendar_Fixture {
    public int $assertions = 0;
    public array $reports = [];
    public string $root;

    public function __construct( string $root ) {
        $this->root = $root;
    }

    public function check( bool $condition, string $message, array $report = [] ): void {
        $this->assertions++;
        if ( ! $condition ) {
            throw new Meeting_Calendar_Fixture_Failure( $message, $report );
        }
    }

    public function same( $expected, $actual, string $message, array $report = [] ): void {
        $this->check( serialize( $expected ) === serialize( $actual ), $message, $report + [ 'expected' => $expected, 'actual' => $actual ] );
    }

    public function error( $result, string $message, array $report = [] ): WP_Error {
        $this->check( is_wp_error( $result ), $message, $report + [ 'result_type' => get_debug_type( $result ) ] );
        return $result;
    }

    public function reconciliationError( $result, array $report = [], int $expectedStatus = 503, int $expectedEventId = 0 ): WP_Error {
        $error = $this->error( $result, 'Expected a retryable reference reconciliation error.', $report );
        $data = $error->get_error_data();
        $this->same( $expectedStatus, (int) ( $data['status'] ?? 0 ), 'Reference reconciliation error used the wrong HTTP status.', $report );
        $this->same( true, (bool) ( $data['retryable'] ?? false ), 'Reference reconciliation error was not retryable.', $report );
        $this->same( true, (bool) ( $data['reconciliation_required'] ?? false ), 'Reference reconciliation context was not marked.', $report );
        $this->same( 500, (int) ( $data['meeting_id'] ?? 0 ), 'Reference reconciliation context has the wrong meeting id.', $report );
        $this->same( 42, (int) ( $data['group_id'] ?? 0 ), 'Reference reconciliation context has the wrong group id.', $report );
        if ( $expectedEventId > 0 ) {
            $this->same( $expectedEventId, (int) ( $data['calendar_event_id'] ?? 0 ), 'Reference reconciliation context omitted or changed the known Calendar id.', $report );
        } elseif ( ! empty( $data['calendar_event_id'] ) ) {
            $this->check( (int) $data['calendar_event_id'] > 0, 'Reference reconciliation context has an invalid Calendar id.', $report );
        }
        $stage = (string) ( $data['stage'] ?? '' );
        $this->check( $stage !== '', 'Reference reconciliation context omitted its stage.', $report );
        return $error;
    }

    public function seed( bool $existingEvent = false ): Meeting_Calendar_Fixture_DB {
        $db = new Meeting_Calendar_Fixture_DB();
        $db->meetings[500] = (object) [
            'id' => 500,
            'group_id' => 42,
            'type_id' => 3,
            'type_name' => 'Business',
            'type_slug' => 'business',
            'type_color' => '#234567',
            'title' => 'Board planning meeting',
            'description' => '<p>Review the winter programme.</p>',
            'announcement' => 'The board will meet.',
            'status' => 'scheduled',
            'start_at' => '2026-11-18 15:00:00',
            'timezone' => 'Europe/Warsaw',
            'duration_minutes' => 90,
            'calendar_event_id' => 0,
            'calendar_category_id' => 8,
            'export_to_calendar' => 1,
            'calendar_audience' => 'network_members',
            'share_zoom_with_calendar' => 1,
            'zoom_join_url' => 'https://zoom.example.test/join/meeting-500',
            'zoom_passcode' => 'private-passcode',
            'zoom_meeting_id' => 'zoom-500',
            'zoom_created' => 1,
            'activity_id' => 0,
            'scheduling_poll_id' => 0,
            'scheduled_poll_option' => '',
            'notify_all' => 0,
            'publish_activity' => 0,
            'created_by' => 77,
            'created_at' => '2026-10-01 10:00:00',
            'updated_at' => '2026-10-03 11:00:00',
            'gdrive_folder_id' => 'drive-folder-500',
            'gdrive_folder_name' => 'Meeting 500',
            'gdrive_folder_url' => 'https://drive.example.test/folder/500',
            'storage_provider' => 'gdrive',
            'gdrive_parent_id' => 'parent-42',
            'completion_actor_user_id' => 77,
        ];
        $db->meetings[501] = (object) [
            'id' => 501,
            'group_id' => 43,
            'type_id' => 3,
            'title' => 'Foreign meeting',
            'description' => '<p>Foreign content.</p>',
            'status' => 'scheduled',
            'start_at' => '2026-11-19 15:00:00',
            'timezone' => 'UTC',
            'duration_minutes' => 60,
            'calendar_event_id' => 990,
            'calendar_category_id' => 9,
            'export_to_calendar' => 1,
            'calendar_audience' => 'network_members',
            'share_zoom_with_calendar' => 0,
            'zoom_join_url' => '',
            'activity_id' => 0,
            'created_by' => 90,
            'created_at' => '2026-10-01 10:00:00',
            'updated_at' => '2026-10-03 11:00:00',
        ];
        $db->artifacts = [
            1 => (object) [
                'id' => 1, 'meeting_id' => 500, 'group_id' => 42,
                'title' => 'Shared agenda', 'provider' => 'gdrive',
                'url' => 'https://drive.example.test/file/agenda-500',
                'file_id' => 'agenda-500', 'file_name' => 'agenda.pdf',
                'mime_type' => 'application/pdf', 'kind' => 'document',
                'origin' => 'uploaded_gdrive', 'size' => 1234,
                'sort_order' => 1, 'shared_with_calendar' => 1, 'path' => '',
                'created_by' => 77, 'created_at' => '2026-10-01 10:00:00',
            ],
            2 => (object) [
                'id' => 2, 'meeting_id' => 500, 'group_id' => 42,
                'title' => 'Private notes', 'provider' => 'gdrive',
                'url' => 'https://drive.example.test/file/private-500',
                'file_id' => 'private-500', 'file_name' => 'notes.pdf',
                'mime_type' => 'application/pdf', 'kind' => 'document',
                'origin' => 'uploaded_gdrive', 'size' => 567,
                'sort_order' => 2, 'shared_with_calendar' => 0, 'path' => '',
                'created_by' => 77, 'created_at' => '2026-10-01 10:01:00',
            ],
            3 => (object) [
                'id' => 3, 'meeting_id' => 501, 'group_id' => 43,
                'title' => 'Foreign shared material', 'provider' => 'gdrive',
                'url' => 'https://drive.example.test/file/foreign-501',
                'file_id' => 'foreign-501', 'file_name' => 'foreign.pdf',
                'mime_type' => 'application/pdf', 'kind' => 'document',
                'origin' => 'uploaded_gdrive', 'size' => 999,
                'sort_order' => 1, 'shared_with_calendar' => 1, 'path' => '',
                'created_by' => 90, 'created_at' => '2026-10-01 10:02:00',
            ],
            4 => (object) [
                'id' => 4, 'meeting_id' => 500, 'group_id' => 42,
                'title' => 'Shared item without a URL', 'provider' => 'gdrive',
                'url' => '', 'file_id' => '', 'file_name' => 'empty.pdf',
                'mime_type' => 'application/pdf', 'kind' => 'document',
                'origin' => 'uploaded_gdrive', 'size' => 0,
                'sort_order' => 3, 'shared_with_calendar' => 1, 'path' => '',
                'created_by' => 77, 'created_at' => '2026-10-01 10:03:00',
            ],
        ];
        $db->events[990] = (object) [
            'id' => 990,
            'parent_id' => 0,
            'source_type' => 'foreign_source',
            'source_id' => 71,
            'source_sub_id' => 43,
            'working_group_id' => 43,
            'title' => 'Foreign event that must survive',
            'description' => '<p>Untouched foreign event.</p>',
            'start_date' => '2026-11-19T15:00',
            'event_timezone' => 'UTC',
            'category_id' => 9,
        ];
        if ( $existingEvent ) {
            $db->events[700] = (object) [
                'id' => 700,
                'parent_id' => 0,
                'source_type' => 'iarf_meeting',
                'source_id' => 500,
                'source_sub_id' => 42,
                'source_revision' => 'previous-revision',
                'working_group_id' => 42,
                'title' => 'Already persisted calendar event',
                'description' => '<p>Previously published.</p>',
                'start_date' => '2026-11-18T16:00',
                'event_timezone' => 'Europe/Warsaw',
                'category_id' => 8,
            ];
            $db->next_event_id = 701;
        }
        $GLOBALS['wpdb'] = $db;
        $GLOBALS['meeting_calendar_user_id'] = 61;
        $GLOBALS['meeting_calendar_managers'] = [ 61, 77 ];
        $GLOBALS['meeting_calendar_throw_on_group'] = false;
        $GLOBALS['meeting_calendar_scheduled'] = [];
        $GLOBALS['iarf_cal_events_controller'] = new IARF_Cal_REST_Events_Controller();
        $this->clearRepositoryCache();
        return $db;
    }

    private function clearRepositoryCache(): void {
        if ( ! class_exists( 'IARF_Events_Repository', false ) ) return;
        $property = new ReflectionProperty( IARF_Events_Repository::class, 'table_exists_cache' );
        $property->setAccessible( true );
        $property->setValue( null, [] );
    }

    public function loadServices( bool $loadEvents = true ): void {
        $base = $this->root . '/wp-content/plugins/iarf-network/inc/';
if ( ! function_exists( 'iarf_network_short_name' ) ) { eval( "function iarf_network_short_name(): string { return 'IARF'; }" ); }
        require_once $base . 'services/class-meetings-service.php';
        if ( $loadEvents ) {
            require_once $base . 'modules/events/class-events-repository.php';
            require_once $base . 'modules/events/class-events-service.php';
        }
        require_once $base . 'services/class-poll-completion-outbox.php';
    }

    public function db(): Meeting_Calendar_Fixture_DB {
        return $GLOBALS['wpdb'];
    }

    public function controller(): IARF_Cal_REST_Events_Controller {
        return $GLOBALS['iarf_cal_events_controller'];
    }

    public function foreignSnapshot(): array {
        $db = $this->db();
        return [
            'meeting' => clone $db->meetings[501],
            'artifact' => clone $db->artifacts[3],
            'event' => clone $db->events[990],
        ];
    }

    public function checkForeignUnchanged( array $before ): void {
        $db = $this->db();
        $this->same( $before['meeting'], $db->meetings[501], 'Foreign meeting row changed.' );
        $this->same( $before['artifact'], $db->artifacts[3], 'Foreign artifact row changed.' );
        $this->same( $before['event'], $db->events[990], 'Foreign event row changed.' );
    }

    public function resetRepositoryCache(): void {
        $this->clearRepositoryCache();
    }

    public function workerIntent( array $overrides = [] ): array {
        return array_replace( [
            'version' => 1,
            'meeting_id' => 500,
            'group_id' => 42,
            'selected_start_at' => '2026-11-18 15:00:00',
            'meeting_title' => 'Board planning meeting',
            'meeting_description' => '<p>Review the winter programme.</p>',
            'duration_minutes' => 90,
            'timezone' => 'Europe/Warsaw',
            'actor_user_id' => 77,
            'calendar' => [
                'export_to_calendar' => true,
                'category_id' => 8,
                'audience' => 'network_members',
                'share_zoom' => true,
            ],
            'effect_identity' => 'fixture-calendar-effect-500',
        ], $overrides );
    }
}

function meeting_calendar_expected_lock_name(): string {
    global $wpdb;
    return 'iarfpc-' . substr( hash( 'sha256', $wpdb->prefix . '|calendar|500' ), 0, 48 );
}

function meeting_calendar_source_query_count( Meeting_Calendar_Fixture_DB $db ): int {
    return count( array_filter( $db->queries, static function( array $query ): bool {
        return str_contains( (string) $query['sql'], 'source_type = %s' )
            && str_contains( (string) $query['sql'], 'source_sub_id = %d' );
    } ) );
}

function meeting_calendar_run_source_fault_case( Meeting_Calendar_Fixture $fixture, bool $report ): array {
    $db = $fixture->seed( true );
    $foreign = $fixture->foreignSnapshot();
    $beforeExistingEvent = clone $db->events[700];
    $db->source_fault = 'null_error';
    $service = new IARF_Meetings_Service();
    $result = $service->process_scheduled_poll_completion_effect(
        500,
        'calendar',
        $fixture->workerIntent(),
        static fn(): bool => true
    );
    $snapshot = [
        'result' => is_wp_error( $result ) ? [
            'code' => $result->get_error_code(),
            'message' => $result->get_error_message(),
            'data' => $result->get_error_data(),
        ] : $result,
        'calls' => array_map( static fn( array $call ): array => [ 'method' => $call['method'], 'event_id' => $call['event_id'] ], $fixture->controller()->requests ),
        'meeting_pointer' => (int) $db->meetings[500]->calendar_event_id,
        'events' => array_map( static fn( object $event ): array => [ 'id' => (int) $event->id, 'title' => (string) $event->title ], $db->events ),
        'actor' => get_current_user_id(),
        'locks' => [ 'held' => $db->held_locks, 'acquired' => $db->lock_acquires, 'released' => $db->lock_releases ],
        'queries' => count( $db->queries ),
    ];

    $error = $fixture->error( $result, 'Source lookup diagnostic was treated as a clean missing source.', $snapshot );
    $data = $error->get_error_data();
    $fixture->same( 'calendar_source_read_failed', $error->get_error_code(), 'Source lookup failure returned the wrong code.', $snapshot );
    $fixture->same( 503, (int) ( $data['status'] ?? 0 ), 'Source lookup failure did not return HTTP 503.', $snapshot );
    $fixture->same( true, (bool) ( $data['retryable'] ?? false ), 'Source lookup failure was not retryable.', $snapshot );
    $fixture->check( empty( $data['reconciliation_required'] ), 'Source lookup failure was mislabeled as post-provider reconciliation.', $snapshot );
    $fixture->check( ! str_contains( $error->get_error_message(), 'Fixture private' ), 'Source lookup exposed a private database diagnostic.', $snapshot );
    $fixture->same( [], $fixture->controller()->requests, 'Source lookup failure reached Calendar dispatch.', $snapshot );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Source lookup failure changed the meeting reference.', $snapshot );
    $fixture->same( $beforeExistingEvent, $db->events[700], 'Source lookup failure changed the existing event.', $snapshot );
    $fixture->same( 61, get_current_user_id(), 'Worker did not restore the original actor.', $snapshot );
    $lockName = meeting_calendar_expected_lock_name();
    $fixture->same( 0, (int) ( $db->held_locks[$lockName] ?? 0 ), 'Calendar lock remained held after source failure.', $snapshot );
    $fixture->same( (int) ( $db->lock_acquires[$lockName] ?? 0 ), (int) ( $db->lock_releases[$lockName] ?? 0 ), 'Calendar lock acquire/release counts diverged.', $snapshot );
    $fixture->checkForeignUnchanged( $foreign );
    return [ 'case' => 'source_fault', 'assertions' => $fixture->assertions, 'snapshot' => $snapshot, 'report_only' => $report ];
}

function meeting_calendar_run_source_matrix( Meeting_Calendar_Fixture $fixture ): array {
    $modes = [ 'false_clean', 'malformed', 'throw' ];
    $results = [];
    foreach ( $modes as $mode ) {
        $db = $fixture->seed( true );
        $db->source_fault = $mode;
        try {
            $result = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect(
                500,
                'calendar',
                $fixture->workerIntent(),
                static fn(): bool => true
            );
        } catch ( Throwable $throwable ) {
            $result = $throwable;
        }
        $report = [ 'mode' => $mode, 'provider_calls' => $fixture->controller()->requests, 'pointer' => (int) $db->meetings[500]->calendar_event_id ];
        $error = $fixture->error( $result, "Source lookup mode {$mode} did not fail closed.", $report );
        $fixture->same( 'calendar_source_read_failed', $error->get_error_code(), "Source lookup mode {$mode} returned the wrong error.", $report );
        $fixture->same( 503, (int) ( $error->get_error_data()['status'] ?? 0 ), "Source lookup mode {$mode} returned the wrong status.", $report );
        $fixture->same( true, (bool) ( $error->get_error_data()['retryable'] ?? false ), "Source lookup mode {$mode} was not retryable.", $report );
        $fixture->check( ! str_contains( $error->get_error_message(), 'Fixture private' ), "Source lookup mode {$mode} exposed a private diagnostic.", $report );
        $fixture->same( [], $fixture->controller()->requests, "Source lookup mode {$mode} dispatched a Calendar request.", $report );
        $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, "Source lookup mode {$mode} wrote a meeting pointer.", $report );
        $results[] = $report + [ 'code' => $error->get_error_code() ];
    }

    $db = $fixture->seed( true );
    $db->events[650] = clone $db->events[700];
    $db->events[650]->id = 650;
    $db->events[650]->parent_id = 700;
    $healthy = IARF_Events_Service::find_event_by_source( 'iarf_meeting', 500, 42 );
    $fixture->same( 700, (int) $healthy, 'Events service did not resolve a healthy source tuple.' );
    $childExact = IARF_Events_Service::find_event_by_source( 'iarf_meeting', 500, 42, 650 );
    $fixture->same( 0, (int) $childExact, 'Events service resolved a matching child event as the source root.' );
    $wrong = IARF_Events_Service::find_event_by_source( 'iarf_meeting', 500, 43 );
    $fixture->same( 0, (int) $wrong, 'Events service matched a source with the wrong group tuple.' );
    $db->source_fault = 'null_error';
    try {
        $private = IARF_Events_Service::find_event_by_source( 'iarf_meeting', 500, 42 );
    } catch ( Throwable $throwable ) {
        $private = $throwable;
    }
    $fixture->check( is_wp_error( $private ), 'Events service did not classify a source SQL error.' );
    $fixture->same( 'calendar_source_read_failed', $private->get_error_code(), 'Events service returned the wrong source read failure.' );
    $fixture->check( ! str_contains( $private->get_error_message(), 'Fixture private' ), 'Events service exposed its SQL diagnostic.' );
    return [ 'case' => 'source_matrix', 'modes' => $results, 'healthy_source_id' => (int) $healthy, 'wrong_tuple_id' => (int) $wrong ];
}

function meeting_calendar_run_healthy( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( false );
    $foreign = $fixture->foreignSnapshot();
    $service = new IARF_Meetings_Service();
    $first = $service->sync_calendar( 42, 500 );
    $firstReport = [
        'response_type' => get_debug_type( $first ),
        'response' => $first,
        'requests' => $fixture->controller()->requests,
        'meeting' => clone $db->meetings[500],
        'events' => array_map( static fn( object $event ): array => (array) $event, $db->events ),
    ];
    $fixture->check( is_array( $first ) && (int) ( $first['id'] ?? 0 ) === 500, 'First manual sync changed the legacy API response shape.', $firstReport );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'First sync did not create exactly one Calendar event.', $firstReport );
    $eventId = (int) $db->meetings[500]->calendar_event_id;
    $fixture->check( $eventId > 0, 'First sync did not persist the meeting reference.', $firstReport );

    $second = $service->sync_calendar( 42, 500 );
    $calls = $fixture->controller()->requests;
    $fixture->check( is_array( $second ) && (int) ( $second['id'] ?? 0 ) === 500, 'Second manual sync changed the legacy API response shape.', [ 'response' => $second ] );
    foreach ( [ 'first' => $first, 'second' => $second ] as $responseName => $response ) {
        $artifactTitles = array_map( static fn( array $artifact ): string => (string) ( $artifact['title'] ?? '' ), (array) ( $response['artifacts'] ?? [] ) );
        $fixture->check( in_array( 'Private notes', $artifactTitles, true ), "{$responseName} full API response omitted the private artifact.", [ 'response' => $response ] );
    }
    $fixture->same( 1, count( array_filter( $calls, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Repeated sync issued a second POST.', [ 'calls' => $calls ] );
    $fixture->same( 1, count( array_filter( $calls, static fn( array $r ): bool => $r['method'] === 'PUT' && $r['event_id'] === $eventId ) ), 'Repeated sync did not PUT the same event id.', [ 'calls' => $calls ] );

    $request = $calls[0]['params'];
    $fixture->same( 'Board planning meeting', (string) ( $request['title'] ?? '' ), 'Calendar request has the wrong title.' );
    $fixture->same( true, (bool) ( $request['_minimal'] ?? false ), 'Calendar request did not request the minimal response.' );
    $fixture->same( true, (bool) ( $request['source_sync'] ?? false ), 'Calendar request omitted source_sync.' );
    $fixture->same( 'iarf_meeting', (string) ( $request['source_type'] ?? '' ), 'Calendar request has the wrong source type.' );
    $fixture->same( 500, (int) ( $request['source_id'] ?? 0 ), 'Calendar request has the wrong source id.' );
    $fixture->same( 42, (int) ( $request['source_sub_id'] ?? 0 ), 'Calendar request has the wrong source group.' );
    $fixture->same( 42, (int) ( $request['working_group_id'] ?? 0 ), 'Calendar request has the wrong working group.' );
    $fixture->same( 8, (int) ( $request['category_id'] ?? 0 ), 'Calendar request has the wrong category.' );
    $fixture->same( 'Europe/Warsaw', (string) ( $request['event_timezone'] ?? '' ), 'Calendar request has the wrong timezone.' );
    $fixture->same( 'network_members', (string) ( $request['calendar_audience'] ?? '' ), 'Calendar request has the wrong audience.' );
    $fixture->same( 'network_members', (string) ( $request['visibility'] ?? '' ), 'Calendar request has the wrong visibility.' );
    $fixture->same( 'online', (string) ( $request['location_type'] ?? '' ), 'Calendar request has the wrong location type.' );
    $fixture->same( 'member_group', (string) ( $request['organiser_type'] ?? '' ), 'Calendar request has the wrong organiser type.' );
    $fixture->same( 'Fixture Group', (string) ( $request['organiser_detail'] ?? '' ), 'Calendar request has the wrong organiser name.' );
    $fixture->same( 0, (int) ( $request['online_link_pending'] ?? -1 ), 'Calendar request marked its existing online link as pending.' );
    $fixture->same( 'https://zoom.example.test/join/meeting-500', (string) ( $request['online_link'] ?? '' ), 'Calendar request has the wrong online link.' );
    $fixture->same( '2026-11-18T16:00', (string) ( $request['start_date'] ?? '' ), 'Calendar request has the wrong localized start.' );
    $fixture->same( '2026-11-18T17:30', (string) ( $request['end_date'] ?? '' ), 'Calendar request has the wrong localized end.' );
    $description = (string) ( $request['description'] ?? '' );
    $fixture->same(
        '<p>Review the winter programme.</p><h4>Meeting materials</h4><ul><li><a href="https://drive.example.test/file/agenda-500">Shared agenda</a></li></ul>',
        $description,
        'Calendar description did not preserve the exact shared-material projection.'
    );
    $fixture->check( str_contains( $description, 'Shared agenda' ) && str_contains( $description, 'https://drive.example.test/file/agenda-500' ), 'Shared artifact HTML was omitted from the Calendar description.' );
    $fixture->check( ! str_contains( $description, 'Private notes' ) && ! str_contains( $description, 'Foreign shared material' ) && ! str_contains( $description, 'Shared item without a URL' ), 'Calendar description exposed an unshared, foreign, or empty artifact.' );
    $revisionInput = [
        'title' => (string) $request['title'],
        'description' => (string) $request['description'],
        'start_at' => (string) $db->meetings[500]->start_at,
        'duration_minutes' => (int) $db->meetings[500]->duration_minutes,
        'timezone' => (string) $db->meetings[500]->timezone,
        'calendar_audience' => (string) $db->meetings[500]->calendar_audience,
        'category_id' => (int) $db->meetings[500]->calendar_category_id,
        'share_zoom' => (bool) $db->meetings[500]->share_zoom_with_calendar,
    ];
    $expectedRevision = hash( 'sha256', (string) wp_json_encode( $revisionInput ) );
    $fixture->same( $expectedRevision, (string) ( $request['source_revision'] ?? '' ), 'Calendar source revision did not hash the projected source fields.' );
    $fixture->same( $eventId, (int) $db->events[$eventId]->id, 'Calendar row id changed during reconciliation.' );
    $fixture->same( $eventId, (int) $db->meetings[500]->calendar_event_id, 'Meeting reference no longer points to the stored Calendar row.' );
    $fixture->checkForeignUnchanged( $foreign );

    return [
        'case' => 'healthy',
        'requests' => array_map( static fn( array $call ): array => [
            'method' => $call['method'],
            'event_id' => $call['event_id'],
            'params' => $call['params'],
        ], $calls ),
        'api_responses' => [ 'first' => $first, 'second' => $second ],
        'stored_rows' => [ 'meeting' => (array) $db->meetings[500], 'event' => (array) $db->events[$eventId] ],
        'measurements' => [ 'queries' => count( $db->queries ), 'provider_calls' => count( $calls ), 'posts' => 1, 'puts' => 1 ],
    ];
}

/** The calendar entry of a meeting without a post in its group is not announced, neither when it is made nor when it moves. */
function meeting_calendar_run_quiet( Meeting_Calendar_Fixture $fixture ): array {
    $sent = [];
    foreach ( [ 1, 0 ] as $post ) {
        $db = $fixture->seed( false );
        $db->meetings[500]->publish_activity = $post;
        $service = new IARF_Meetings_Service();
        $before = count( $fixture->controller()->requests );
        $service->sync_calendar( 42, 500 );
        $db->meetings[500]->start_at = '2026-11-25 15:00:00';
        $service->sync_calendar( 42, 500 );
        $calls = array_slice( $fixture->controller()->requests, $before );
        $sent[ $post ] = array_map( static fn( array $call ) => $call['method'] . ' ' . ( $call['params']['notification_policy']['announcements'] ?? 'as usual' ), $calls );
    }
    $fixture->same( [ 'POST as usual', 'PUT as usual' ], $sent[1], 'A meeting with a post is announced as before.', $sent );
    $fixture->same( [ 'POST suppress', 'PUT suppress' ], $sent[0], 'A meeting without a post was announced by its calendar entry.', $sent );
    return [ 'case' => 'quiet', 'sent' => $sent ];
}

function meeting_calendar_run_artifact_scope( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( false );
    $db->artifacts[5] = (object) [
        'id' => 5,
        'meeting_id' => 500,
        'group_id' => 43,
        'title' => 'Cross-group source leak',
        'provider' => 'gdrive',
        'url' => 'https://drive.example.test/file/cross-group',
        'file_id' => 'cross-group',
        'file_name' => 'cross-group.pdf',
        'mime_type' => 'application/pdf',
        'kind' => 'document',
        'origin' => 'uploaded_gdrive',
        'size' => 321,
        'sort_order' => 0,
        'shared_with_calendar' => 1,
        'path' => '',
        'created_by' => 90,
        'created_at' => '2026-10-01 10:04:00',
    ];
    $result = ( new IARF_Meetings_Service() )->sync_calendar( 42, 500 );
    $fixture->check( is_array( $result ), 'Scoped artifact projection prevented an otherwise valid sync.' );
    $description = (string) ( $fixture->controller()->requests[0]['params']['description'] ?? '' );
    $fixture->check( ! str_contains( $description, 'Cross-group source leak' ) && ! str_contains( $description, 'cross-group' ), 'Calendar description included an artifact attached to another group.' );
    return [ 'case' => 'artifact_scope', 'cross_group_artifact_excluded' => true ];
}

function meeting_calendar_run_reference_recovery( Meeting_Calendar_Fixture $fixture ): array {
    $results = [];
    foreach ( [ 'false', 'error', 'throw' ] as $failure ) {
        $db = $fixture->seed( false );
        $db->update_faults['wp_iarf_group_meetings:calendar_event_id'] = [ $failure ];
        $service = new IARF_Meetings_Service();
        try {
            $first = $service->sync_calendar( 42, 500 );
        } catch ( Throwable $throwable ) {
            $first = $throwable;
        }
        $report = [
            'fault' => $failure,
            'first' => $first instanceof Throwable ? [ 'throw' => get_class( $first ), 'message' => $first->getMessage() ] : ( is_wp_error( $first ) ? [ 'code' => $first->get_error_code(), 'data' => $first->get_error_data() ] : $first ),
            'calls' => $fixture->controller()->requests,
            'pointer' => (int) $db->meetings[500]->calendar_event_id,
            'events' => array_map( static fn( object $event ): int => (int) $event->id, $db->events ),
        ];
        $fixture->check( is_wp_error( $first ), "Reference update fault {$failure} was reported as a successful sync.", $report );
        $errorData = $first->get_error_data();
        $fixture->same( 503, (int) ( $errorData['status'] ?? 0 ), "Reference update fault {$failure} did not return HTTP 503.", $report );
        $fixture->same( true, (bool) ( $errorData['retryable'] ?? false ), "Reference update fault {$failure} was not retryable.", $report );
        $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Reference update fault {$failure} did not retain exactly one committed event.", $report );
        $eventId = (int) array_key_first( array_diff_key( $db->events, [ 990 => true ] ) );
        $fixture->check( $eventId > 0 && isset( $db->events[$eventId] ), "Reference update fault {$failure} rolled back or lost the Calendar event.", $report );
        $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, "Reference update fault {$failure} unexpectedly changed the meeting reference.", $report );
        $fixture->reconciliationError( $first, $report, 503, $eventId );

        $db->update_faults['wp_iarf_group_meetings:calendar_event_id'] = [];
        $retry = $service->sync_calendar( 42, 500 );
        $calls = $fixture->controller()->requests;
        $fixture->check( is_array( $retry ), "Retry after {$failure} did not converge.", [ 'retry' => $retry, 'calls' => $calls ] );
        $fixture->same( 1, count( array_filter( $calls, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Retry after {$failure} created a duplicate event.", [ 'calls' => $calls ] );
        $fixture->same( 1, count( array_filter( $calls, static fn( array $r ): bool => $r['method'] === 'PUT' && $r['event_id'] === $eventId ) ), "Retry after {$failure} did not adopt and update the committed event.", [ 'calls' => $calls ] );
        $fixture->same( $eventId, (int) $db->meetings[500]->calendar_event_id, "Retry after {$failure} did not save the existing event reference.", [ 'calls' => $calls ] );
        $results[] = [ 'fault' => $failure, 'event_id' => $eventId, 'calls' => array_column( $calls, 'method' ) ];
    }

    $db = $fixture->seed( false );
    $meetingRemovedAfterPost = false;
    $db->before_update = static function( Meeting_Calendar_Fixture_DB $db, string $table, array $data, array $where ) use ( &$meetingRemovedAfterPost ): void {
        if ( $table === 'wp_iarf_group_meetings'
            && array_key_exists( 'calendar_event_id', $data )
            && (int) ( $data['calendar_event_id'] ?? 0 ) > 0
            && (int) ( $where['id'] ?? 0 ) === 500
            && isset( $db->events[701] )
        ) {
            unset( $db->meetings[500] );
            $meetingRemovedAfterPost = true;
        }
    };
    $missingMeeting = ( new IARF_Meetings_Service() )->sync_calendar( 42, 500 );
    $missingError = $fixture->error( $missingMeeting, 'A missing meeting after Calendar POST was not reported as reconciliation work.' );
    $missingData = $missingError->get_error_data();
    $fixture->same( 'meeting_not_found', $missingError->get_error_code(), 'Post-POST missing meeting returned the wrong error code.' );
    $fixture->same( 404, (int) ( $missingData['status'] ?? 0 ), 'Post-POST missing meeting did not retain HTTP 404.' );
    $fixture->same( false, (bool) ( $missingData['retryable'] ?? true ), 'Post-POST missing meeting was incorrectly marked retryable.' );
    $fixture->same( true, (bool) ( $missingData['reconciliation_required'] ?? false ), 'Post-POST missing meeting omitted reconciliation context.' );
    $fixture->same( 500, (int) ( $missingData['meeting_id'] ?? 0 ), 'Post-POST missing meeting context has the wrong meeting id.' );
    $fixture->same( 42, (int) ( $missingData['group_id'] ?? 0 ), 'Post-POST missing meeting context has the wrong group id.' );
    $fixture->same( 701, (int) ( $missingData['calendar_event_id'] ?? 0 ), 'Post-POST missing meeting context omitted the created event id.' );
    $fixture->check( (string) ( $missingData['stage'] ?? '' ) !== '', 'Post-POST missing meeting context omitted its stage.' );
    $fixture->check( $meetingRemovedAfterPost && ! isset( $db->meetings[500] ), 'Missing-meeting fault did not occur after Calendar POST or recreated the primary row.' );
    $fixture->check( isset( $db->events[701] ), 'Post-POST missing meeting rolled back the committed Calendar event.' );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Post-POST missing meeting did not retain exactly one Calendar POST.' );
    $fixture->same( 1, count( $db->updates ), 'Post-POST missing meeting attempted unexpected additional primary writes.' );
    $results[] = [ 'fault' => 'meeting_missing_readback', 'event_id' => 701, 'code' => $missingError->get_error_code() ];
    return [ 'case' => 'reference_recovery', 'results' => $results ];
}

function meeting_calendar_run_pointer_cas( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( true );
    $db->before_update = static function( Meeting_Calendar_Fixture_DB $db, string $table, array $data, array $where ): void {
        if ( $table === 'wp_iarf_group_meetings'
            && array_key_exists( 'calendar_event_id', $data )
            && (int) ( $data['calendar_event_id'] ?? 0 ) === 700
            && (int) ( $where['calendar_event_id'] ?? -1 ) === 0
        ) {
            // Model an independent writer whose matching reference commit is
            // visible before our compare-and-set UPDATE reaches the database.
            $db->meetings[500]->calendar_event_id = 700;
            $db->meetings[500]->export_to_calendar = 1;
        }
    };
    $matchingZero = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->check( is_array( $matchingZero ), 'A matching concurrent reference update was not accepted after a zero-row compare-and-set.' );
    $fixture->same( 700, (int) $db->meetings[500]->calendar_event_id, 'Matching concurrent reference was not retained.' );
    $fixture->same( [ 'PUT' ], array_column( $fixture->controller()->requests, 'method' ), 'Matching concurrent reference did not adopt the existing event with exactly one PUT.' );
    $fixture->same( 700, (int) ( $fixture->controller()->requests[0]['event_id'] ?? 0 ), 'Matching concurrent reference updated the wrong event.' );
    $casWrites = array_values( array_filter( $db->updates, static fn( array $update ): bool => array_key_exists( 'calendar_event_id', $update['data'] ?? [] ) ) );
    $fixture->same( 1, count( $casWrites ), 'Matching concurrent reference used an unexpected number of reference writes.' );
    $fixture->same( 500, (int) ( $casWrites[0]['where']['id'] ?? 0 ), 'Reference compare-and-set omitted the meeting id predicate.' );
    $fixture->same( 42, (int) ( $casWrites[0]['where']['group_id'] ?? 0 ), 'Reference compare-and-set omitted the group id predicate.' );
    $fixture->same( 0, (int) ( $casWrites[0]['where']['calendar_event_id'] ?? -1 ), 'Reference compare-and-set omitted the expected empty-pointer predicate.' );

    $db = $fixture->seed( true );
    $db->before_update = static function( Meeting_Calendar_Fixture_DB $db, string $table, array $data, array $where ): void {
        if ( $table === 'wp_iarf_group_meetings' && array_key_exists( 'calendar_event_id', $data ) && (int) ( $data['calendar_event_id'] ?? 0 ) === 700 && (int) ( $where['calendar_event_id'] ?? -1 ) === 0 ) {
            $db->meetings[500]->calendar_event_id = 720;
        }
    };
    $result = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $error = $fixture->error( $result, 'A competing pointer was silently overwritten.' );
    $fixture->same( 409, (int) ( $error->get_error_data()['status'] ?? 0 ), 'A competing pointer did not return HTTP 409.' );
    $fixture->same( true, (bool) ( $error->get_error_data()['retryable'] ?? false ), 'A competing pointer conflict was not retryable.' );
    $fixture->same( 720, (int) $db->meetings[500]->calendar_event_id, 'A competing pointer was clobbered.' );
    $fixture->same( [], $fixture->controller()->requests, 'Pointer conflict dispatched a Calendar write.' );

    $db = $fixture->seed( true );
    $db->before_update = static function( Meeting_Calendar_Fixture_DB $db, string $table, array $data, array $where ): void {
        if ( $table === 'wp_iarf_group_meetings' && array_key_exists( 'calendar_event_id', $data ) && (int) ( $where['calendar_event_id'] ?? -1 ) === 0 ) {
            $db->meetings[500]->calendar_event_id = 720;
            $db->read_faults['meeting'][] = 'error';
        }
    };
    $result = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->reconciliationError( $result, [ 'pointer' => $db->meetings[500]->calendar_event_id, 'calls' => $fixture->controller()->requests ], 503, 700 );
    $fixture->same( 720, (int) $db->meetings[500]->calendar_event_id, 'Scoped readback failure clobbered a competing pointer.' );
    $fixture->same( 0, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Scoped readback failure issued a POST.' );

    return [ 'case' => 'pointer_cas', 'competing_pointer' => 720, 'scoped_readback' => 'retryable' ];
}

function meeting_calendar_run_publish_preferences( Meeting_Calendar_Fixture $fixture ): array {
    foreach ( [ 'false', 'error', 'throw' ] as $failure ) {
        $db = $fixture->seed( false );
        $db->update_faults['wp_iarf_group_meetings:export_to_calendar'] = [ $failure ];
        $result = ( new IARF_Meetings_Service() )->publish_calendar( 42, 500, [
            'calendar_category_id' => 18,
            'calendar_audience' => 'public',
            'share_zoom_with_calendar' => 0,
        ] );
        $fixture->check( is_wp_error( $result ), "Preference write fault {$failure} was reported as success." );
        $fixture->same( [], $fixture->controller()->requests, "Preference write fault {$failure} dispatched Calendar I/O." );
        $fixture->same( 8, (int) $db->meetings[500]->calendar_category_id, "Preference write fault {$failure} changed the old category." );
        $fixture->same( 'network_members', (string) $db->meetings[500]->calendar_audience, "Preference write fault {$failure} changed the old audience." );
    }

    $db = $fixture->seed( false );
    $same = ( new IARF_Meetings_Service() )->publish_calendar( 42, 500, [
        'calendar_category_id' => 8,
        'calendar_audience' => 'network_members',
        'share_zoom_with_calendar' => 1,
    ] );
    $fixture->check( is_array( $same ), 'Unchanged preferences did not accept an actual zero-row no-op.' );

    $db = $fixture->seed( false );
    $db->meetings[500]->calendar_category_id = 18;
    $db->meetings[500]->calendar_audience = 'public';
    $db->meetings[500]->share_zoom_with_calendar = 0;
    $db->after_update_noop = static function( Meeting_Calendar_Fixture_DB $db, string $table ): void {
        if ( $table === 'wp_iarf_group_meetings' ) {
            // The UPDATE was a genuine unchanged-fields zero. A separate
            // concurrent writer lands after it and before the readback.
            $db->meetings[500]->calendar_category_id = 19;
        }
    };
    $notStored = ( new IARF_Meetings_Service() )->publish_calendar( 42, 500, [
        'calendar_category_id' => 18,
        'calendar_audience' => 'public',
        'share_zoom_with_calendar' => 0,
    ] );
    $fixture->check( is_wp_error( $notStored ), 'Unstored requested preferences were treated as a zero-row no-op.' );
    $fixture->same( 409, (int) ( $notStored->get_error_data()['status'] ?? 0 ), 'Unstored preferences did not return HTTP 409.' );
    $fixture->same( 0, count( $fixture->controller()->requests ), 'Unstored preferences reached Calendar dispatch.' );

    $db = $fixture->seed( false );
    $foreign = $fixture->foreignSnapshot();
    $published = ( new IARF_Meetings_Service() )->publish_calendar( 42, 500, [
        'calendar_category_id' => 18,
        'calendar_audience' => 'public',
        'share_zoom_with_calendar' => 0,
    ] );
    $fixture->check( is_array( $published ), 'Changed Calendar preferences did not publish.' );
    $call = $fixture->controller()->requests[0] ?? [];
    $fixture->same( 18, (int) ( $call['params']['category_id'] ?? 0 ), 'Publish used stale category preferences.' );
    $fixture->same( 'public', (string) ( $call['params']['calendar_audience'] ?? '' ), 'Publish used stale audience preferences.' );
    $fixture->same( '', (string) ( $call['params']['online_link'] ?? '' ), 'Publish used stale Zoom sharing preference.' );
    $fixture->checkForeignUnchanged( $foreign );
    return [ 'case' => 'publish_preferences', 'new_category' => 18, 'new_audience' => 'public' ];
}

function meeting_calendar_run_unpublish( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $beforeEvent = clone $db->events[700];
    $controller = $fixture->controller();
    $controller->delete_false_success = true;
    $result = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_wp_error( $result ), 'False-success delete was accepted while the event row remained.' );
    $fixture->same( 700, (int) $db->meetings[500]->calendar_event_id, 'False-success delete cleared the meeting reference.' );
    $fixture->same( $beforeEvent, $db->events[700], 'False-success delete changed the stored event.' );

    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $db->source_fault = 'null_error';
    $result = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_wp_error( $result ), 'Source verification SQL fault was ignored during unpublish.' );
    $fixture->same( 700, (int) $db->meetings[500]->calendar_event_id, 'Source verification fault cleared the recorded reference.' );
    $fixture->same( [], $fixture->controller()->requests, 'Source verification fault dispatched DELETE.' );
    $fixture->same( 'Already persisted calendar event', $db->events[700]->title, 'Source verification fault changed the event.' );

    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $fixture->controller()->after_delete = static function( Meeting_Calendar_Fixture_DB $db, int $eventId ): void {
        if ( $eventId === 700 ) $db->source_fault = 'null_error';
    };
    $afterDeleteFault = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $verificationError = $fixture->error( $afterDeleteFault, 'Source verification fault after a successful DELETE was ignored.' );
    $verificationData = $verificationError->get_error_data();
    $fixture->same( 'calendar_source_read_failed', $verificationError->get_error_code(), 'Post-DELETE source verification fault returned the wrong code.' );
    $fixture->same( 503, (int) ( $verificationData['status'] ?? 0 ), 'Post-DELETE source verification fault returned the wrong status.' );
    $fixture->same( true, (bool) ( $verificationData['retryable'] ?? false ), 'Post-DELETE source verification fault was not retryable.' );
    $fixture->same( true, (bool) ( $verificationData['reconciliation_required'] ?? false ), 'Post-DELETE source verification fault omitted reconciliation context.' );
    $fixture->same( 500, (int) ( $verificationData['meeting_id'] ?? 0 ), 'Post-DELETE source verification fault has the wrong meeting id.' );
    $fixture->same( 42, (int) ( $verificationData['group_id'] ?? 0 ), 'Post-DELETE source verification fault has the wrong group id.' );
    $fixture->same( 700, (int) ( $verificationData['calendar_event_id'] ?? 0 ), 'Post-DELETE source verification fault omitted the event id.' );
    $fixture->check( (string) ( $verificationData['stage'] ?? '' ) !== '', 'Post-DELETE source verification fault omitted its stage.' );
    $fixture->check( ! isset( $db->events[700] ), 'Post-DELETE source verification fault did not preserve the committed DELETE.' );
    $fixture->same( 700, (int) $db->meetings[500]->calendar_event_id, 'Post-DELETE source verification fault cleared the recorded event pointer.' );
    $referenceClears = array_filter( $db->updates, static fn( array $update ): bool => array_key_exists( 'calendar_event_id', $update['data'] ?? [] ) && (int) $update['data']['calendar_event_id'] === 0 );
    $fixture->same( [], array_values( $referenceClears ), 'Post-DELETE source verification fault attempted to clear the meeting pointer.' );
    $fixture->same( [ 'DELETE' ], array_column( $fixture->controller()->requests, 'method' ), 'Post-DELETE source verification fault issued an unexpected Calendar operation.' );
    $db->source_fault = null;
    $afterDeleteRetry = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_array( $afterDeleteRetry ), 'Retry after post-DELETE source verification failure did not converge.' );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Retry after post-DELETE source verification failure did not clear the pointer.' );
    $fixture->same( [ 'DELETE' ], array_column( $fixture->controller()->requests, 'method' ), 'Retry after post-DELETE source verification failure issued a second DELETE.' );

    $db = $fixture->seed( false );
    $db->meetings[500]->calendar_event_id = 0;
    $result = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_array( $result ), 'Verified source absence could not clear an empty reference.' );
    $fixture->same( [], $fixture->controller()->requests, 'Verified source absence sent an unnecessary DELETE.' );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Verified absence left a stale reference.' );

    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $db->update_faults['wp_iarf_group_meetings:calendar_event_id'] = [ 'error' ];
    $result = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->reconciliationError( $result, [ 'calls' => $fixture->controller()->requests ], 503, 700 );
    $fixture->check( ! isset( $db->events[700] ), 'Successful DELETE did not persist before the clear failure.' );
    $fixture->same( 700, (int) $db->meetings[500]->calendar_event_id, 'Clear failure erased the recorded event id.' );
    $db->update_faults['wp_iarf_group_meetings:calendar_event_id'] = [];
    $retry = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_array( $retry ), 'Unpublish retry after DELETE did not converge.' );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'DELETE' ) ), 'Unpublish retry issued a second DELETE.' );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Unpublish retry did not clear the reference.' );

    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $db->events[700]->source_type = 'foreign_source';
    $foreignSource = clone $db->events[700];
    $result = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_array( $result ), 'Verified absence of the meeting source did not converge during unpublish.' );
    $fixture->same( $foreignSource, $db->events[700], 'Foreign source event was deleted or modified.' );
    $fixture->same( [], $fixture->controller()->requests, 'Unpublish dispatched DELETE for a foreign source event.' );

    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $db->before_update = static function( Meeting_Calendar_Fixture_DB $db, string $table, array $data, array $where ): void {
        if ( $table === 'wp_iarf_group_meetings' && array_key_exists( 'calendar_event_id', $data ) && (int) ( $data['calendar_event_id'] ?? -1 ) === 0 ) {
            $db->meetings[500]->calendar_event_id = 0;
            $db->meetings[500]->export_to_calendar = 0;
        }
    };
    $sameClear = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_array( $sameClear ), 'Readback did not accept an already-cleared matching state.' );

    $db = $fixture->seed( true );
    $db->meetings[500]->calendar_event_id = 700;
    $db->before_update = static function( Meeting_Calendar_Fixture_DB $db, string $table, array $data, array $where ): void {
        if ( $table === 'wp_iarf_group_meetings' && array_key_exists( 'calendar_event_id', $data ) && (int) ( $data['calendar_event_id'] ?? -1 ) === 0 ) {
            $db->meetings[500]->calendar_event_id = 720;
        }
    };
    $mismatchedClear = ( new IARF_Meetings_Service() )->unpublish_calendar( 42, 500 );
    $fixture->check( is_wp_error( $mismatchedClear ), 'Clear overwrote a pointer changed by a concurrent writer.' );
    $fixture->reconciliationError( $mismatchedClear, [ 'calls' => $fixture->controller()->requests ], 409, 700 );
    $fixture->same( 720, (int) $db->meetings[500]->calendar_event_id, 'Clear overwrote a competing event pointer.' );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'DELETE' ) ), 'Clear conflict unexpectedly repeated the event delete.' );

    return [ 'case' => 'unpublish', 'delete_false_success' => 'retained', 'delete_then_clear_retry' => 'converged' ];
}

function meeting_calendar_run_access_guards( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( false );
    $result = ( new IARF_Meetings_Service() )->sync_calendar( 43, 500 );
    $fixture->check( is_wp_error( $result ), 'Wrong-group manual sync was accepted.' );
    $fixture->same( [], $fixture->controller()->requests, 'Wrong-group manual sync reached Calendar I/O.' );

    $db = $fixture->seed( false );
    unset( $db->meetings[500] );
    $result = ( new IARF_Meetings_Service() )->publish_calendar( 42, 500, [ 'calendar_category_id' => 8 ] );
    $fixture->check( is_wp_error( $result ), 'Missing meeting was accepted for publication.' );
    $fixture->same( [], $fixture->controller()->requests, 'Missing meeting reached Calendar I/O.' );

    $db = $fixture->seed( false );
    $GLOBALS['meeting_calendar_managers'] = [ 77 ];
    $result = ( new IARF_Meetings_Service() )->publish_calendar( 42, 500, [ 'calendar_category_id' => 8 ] );
    $fixture->check( is_wp_error( $result ), 'Denied actor was accepted for publication.' );
    $fixture->same( [], $fixture->controller()->requests, 'Denied actor reached Calendar I/O.' );
    return [ 'case' => 'access_guards', 'wrong_group' => true, 'missing_meeting' => true, 'denied_actor' => true ];
}

function meeting_calendar_run_locks( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( false );
    $lockName = meeting_calendar_expected_lock_name();
    $db->busy_locks[$lockName] = true;
    $manual = ( new IARF_Meetings_Service() )->sync_calendar( 42, 500 );
    $fixture->check( is_wp_error( $manual ), 'Manual sync ignored the busy resource lock.' );
    $fixture->same( 409, (int) ( $manual->get_error_data()['status'] ?? 0 ), 'Manual busy lock did not return HTTP 409.' );
    $fixture->same( [], $fixture->controller()->requests, 'Manual busy lock reached Calendar I/O.' );

    $worker = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->check( is_wp_error( $worker ), 'Worker ignored the busy resource lock.' );
    $fixture->same( [], $fixture->controller()->requests, 'Worker busy lock reached Calendar I/O.' );
    $fixture->same( 2, (int) ( $db->lock_acquires[$lockName] ?? 0 ), 'Manual and worker did not use the shared calendar lock.' );
    $fixture->same( 0, (int) ( $db->lock_releases[$lockName] ?? 0 ), 'Busy lock path released a lock it did not own.' );

    $db = $fixture->seed( false );
    $service = new IARF_Meetings_Service();
    $ok = $service->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->check( ! is_wp_error( $ok ), 'Nested worker lock path failed a healthy calendar sync.' );
    $lockName = meeting_calendar_expected_lock_name();
    $fixture->same( (int) ( $db->lock_acquires[$lockName] ?? 0 ), (int) ( $db->lock_releases[$lockName] ?? 0 ), 'Nested worker lock count did not balance.' );
    $fixture->same( 0, (int) ( $db->held_locks[$lockName] ?? 0 ), 'Nested worker lock remained held.' );
    $fixture->check( (int) ( $db->lock_max_depth[$lockName] ?? 0 ) >= 2, 'Worker did not recursively acquire the shared Calendar lock at both boundaries.' );
    $fixture->check( in_array( 1, $db->lock_remaining_after_release[$lockName] ?? [], true ), 'Inner release did not leave the outer worker lock held.' );
    $fixture->check( ! empty( $fixture->controller()->requests[0]['lock_depth'] ) && (int) $fixture->controller()->requests[0]['lock_depth'] >= 2, 'Calendar dispatch ran without both worker and sync locks held.' );

    $db = $fixture->seed( false );
    $lockName = meeting_calendar_expected_lock_name();
    $db->release_connection_loss[$lockName] = true;
    $lost = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->check( is_wp_error( $lost ), 'Lost resource-lock release was reported as success.' );
    $fixture->same( true, (bool) ( $lost->get_error_data()['resource_lock_release_failed'] ?? false ), 'Lost release omitted its failure flag.' );
    $fixture->same( true, (bool) ( $lost->get_error_data()['reconciliation_required'] ?? false ), 'Lost release omitted reconciliation context.' );
    $fixture->check( (int) $db->meetings[500]->calendar_event_id > 0, 'Lost release erased the persisted event reference.' );
    $eventId = (int) $db->meetings[500]->calendar_event_id;
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Lost release did not persist exactly one event.' );
    $db->release_connection_loss[$lockName] = false;
    $retry = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->check( ! is_wp_error( $retry ), 'Retry after lost release did not converge.' );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Retry after lost release created a duplicate.' );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'PUT' && $r['event_id'] === $eventId ) ), 'Retry after lost release did not update the committed event.' );

    $db = $fixture->seed( false );
    $GLOBALS['meeting_calendar_throw_on_group'] = true;
    try {
        ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
        $fixture->check( false, 'Controller throwable did not escape the resource-locked callback.' );
    } catch ( RuntimeException $exception ) {
        $fixture->check( str_contains( $exception->getMessage(), 'Fixture private group lookup exception' ), 'Callback throwable changed before release.' );
    }
    $lockName = meeting_calendar_expected_lock_name();
    $fixture->same( (int) ( $db->lock_acquires[$lockName] ?? 0 ), (int) ( $db->lock_releases[$lockName] ?? 0 ), 'Callback throwable skipped lock release.' );
    $fixture->same( 0, (int) ( $db->held_locks[$lockName] ?? 0 ), 'Callback throwable left the lock held.' );

    $db = $fixture->seed( false );
    $controller = $fixture->controller();
    $controller->failure = 'error';
    $lockName = meeting_calendar_expected_lock_name();
    $db->release_connection_loss[$lockName] = true;
    $providerError = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $fixture->error( $providerError, 'Callback WP_Error was lost when release failed.' );
    $fixture->same( 'fixture_calendar_failure', $providerError->get_error_code(), 'Release failure replaced the original callback error.' );
    $fixture->same( 'Calendar operation failed.', $providerError->get_error_message(), 'Release failure replaced the original callback message.' );
    $fixture->same( 503, (int) ( $providerError->get_error_data()['status'] ?? 0 ), 'Release failure replaced the callback status.' );
    $fixture->same( true, (bool) ( $providerError->get_error_data()['resource_lock_release_failed'] ?? false ), 'Callback error did not carry the release failure flag.' );
    return [ 'case' => 'locks', 'lock_name' => $lockName, 'busy_calls' => true, 'release_recovery' => true ];
}

function meeting_calendar_run_outbox( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( false );
    $GLOBALS['meeting_calendar_user_id'] = 77;
    $poll = (object) [
        'poll_id' => 300,
        'meeting_id' => 500,
        'selected_option' => '2026-11-18 15:00:00',
        'selected_start_at' => '2026-11-18 15:00:00',
    ];
    $enqueued = IARF_Poll_Completion_Outbox::enqueue_call_intents( $poll, [ 'generate_zoom' => false ] );
    $fixture->check( is_array( $enqueued ), 'Outbox could not persist its calendar intent.' );
    $originalOutboxIds = array_keys( $db->outbox );
    $calendarJob = null;
    foreach ( $db->outbox as $job ) {
        if ( $job->effect === 'calendar' ) $calendarJob = $job;
    }
    $fixture->check( is_object( $calendarJob ), 'Outbox omitted the requested calendar effect.' );
    $fixture->same( 'queued', (string) $calendarJob->state, 'Calendar effect did not start queued.' );
    $intent = json_decode( (string) $calendarJob->intent, true );
    $fixture->same( 77, (int) ( $intent['actor_user_id'] ?? 0 ), 'Outbox did not persist the winning manager.' );
    $fixture->same( 'Board planning meeting', (string) ( $intent['meeting_title'] ?? '' ), 'Outbox did not snapshot the meeting title.' );
    $GLOBALS['meeting_calendar_user_id'] = 61;

    // A committed create followed by a reference-save error is retried by the
    // same effect row; that retry discovers and PUTs the event.
    $db->update_faults['wp_iarf_group_meetings:calendar_event_id'] = [ 'error' ];
    IARF_Poll_Completion_Outbox::process_scheduled_effect( (int) $calendarJob->id );
    $fixture->same( 'retryable', (string) $calendarJob->state, 'Failed first outbox attempt was not retryable.' );
    $fixture->same( 1, (int) $calendarJob->attempts, 'First outbox attempt count is wrong.' );
    $fixture->same( 1, count( array_filter( $fixture->controller()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'First outbox attempt did not commit one event.' );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Failed outbox reference write changed the meeting pointer.' );

    $db->meetings[500]->title = 'Live title changed after call';
    // Same instant with a different representation passes the immutable poll
    // date guard while proving the worker payload uses the frozen timestamp.
    $db->meetings[500]->start_at = '2026-11-18T16:00:00+01:00';
    $db->meetings[500]->timezone = 'UTC';
    $db->meetings[500]->calendar_category_id = 19;
    $db->meetings[500]->calendar_audience = 'public';
    $db->meetings[500]->share_zoom_with_calendar = 0;
    $calendarJob->next_attempt_at = '2000-01-01 00:00:00';
    $db->update_faults['wp_iarf_group_meetings:calendar_event_id'] = [];
    IARF_Poll_Completion_Outbox::process_scheduled_effect( (int) $calendarJob->id );
    $fixture->same( 'succeeded', (string) $calendarJob->state, 'Due outbox retry did not succeed.' );
    $fixture->same( 2, (int) $calendarJob->attempts, 'Outbox retry did not use attempt two.' );
    $calls = $fixture->controller()->requests;
    $fixture->same( 1, count( array_filter( $calls, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Outbox retry created a duplicate event.' );
    $fixture->same( 1, count( array_filter( $calls, static fn( array $r ): bool => $r['method'] === 'PUT' ) ), 'Outbox retry did not adopt the existing event.' );
    $retryPayload = $calls[1]['params'] ?? [];
    $fixture->same( 'Board planning meeting', (string) ( $retryPayload['title'] ?? '' ), 'Outbox retry used a live title instead of immutable intent.' );
    $fixture->same( '2026-11-18T16:00', (string) ( $retryPayload['start_date'] ?? '' ), 'Outbox retry used a live start instead of immutable intent.' );
    $fixture->same( 'Europe/Warsaw', (string) ( $retryPayload['event_timezone'] ?? '' ), 'Outbox retry used live timezone instead of immutable intent.' );
    $fixture->same( 8, (int) ( $retryPayload['category_id'] ?? 0 ), 'Outbox retry used live calendar category instead of immutable intent.' );
    $fixture->same( 'network_members', (string) ( $retryPayload['calendar_audience'] ?? '' ), 'Outbox retry used live calendar audience instead of immutable intent.' );
    $fixture->same( 'https://zoom.example.test/join/meeting-500', (string) ( $retryPayload['online_link'] ?? '' ), 'Outbox retry used live Zoom preference instead of immutable intent.' );
    $fixture->same( 61, get_current_user_id(), 'Outbox did not restore the worker actor.' );

    IARF_Poll_Completion_Outbox::process_scheduled_effect( (int) $calendarJob->id );
    $fixture->same( 2, count( $fixture->controller()->requests ), 'Terminal repeat performed another Calendar call.' );
    $fixture->same( $originalOutboxIds, array_keys( $db->outbox ), 'Retry created a new outbox row or retry authority.' );
    $fixture->same( 0, $db->transaction_calls, 'Calendar retries recreated or altered the primary call-date transaction.' );

    $db = $fixture->seed( true );
    $deniedIntent = $fixture->workerIntent( [ 'actor_user_id' => 88 ] );
    $denied = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $deniedIntent, static fn(): bool => true );
    $fixture->error( $denied, 'Denied saved actor was accepted by the calendar worker.' );
    $fixture->same( [], $fixture->controller()->requests, 'Denied saved actor reached Calendar dispatch.' );
    $fixture->same( 0, meeting_calendar_source_query_count( $db ), 'Denied saved actor reached source resolution.' );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Denied saved actor changed the meeting pointer.' );
    $fixture->same( 61, get_current_user_id(), 'Denied saved actor changed the request actor.' );

    $db = $fixture->seed( false );
    $leaseLost = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => false );
    $fixture->error( $leaseLost, 'Lost outbox lease was accepted.' );
    $fixture->same( 'completion_lease_lost', $leaseLost->get_error_code(), 'Lost outbox lease returned the wrong code.' );
    $fixture->same( [], $fixture->controller()->requests, 'Lost outbox lease reached Calendar dispatch.' );
    $fixture->same( [], $db->lock_acquires, 'Lost outbox lease acquired the calendar lock before its guard.' );

    return [ 'case' => 'outbox', 'calendar_attempts' => 2, 'terminal_replay_calls' => 0, 'immutable_intent' => true ];
}

function meeting_calendar_run_module_absence( Meeting_Calendar_Fixture $fixture ): array {
    $db = $fixture->seed( false );
    $fixture->loadServices( false );
    $fixture->check( ! class_exists( 'IARF_Events_Service', false ), 'Module-absence child loaded the Events service.' );
    $result = ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect( 500, 'calendar', $fixture->workerIntent(), static fn(): bool => true );
    $error = $fixture->error( $result, 'Missing Events module caused a fatal or apparent success.' );
    $fixture->same( 'calendar_unavailable', $error->get_error_code(), 'Missing Events module returned the wrong controlled error.' );
    $fixture->same( 503, (int) ( $error->get_error_data()['status'] ?? 0 ), 'Missing Events module did not return HTTP 503.' );
    $fixture->same( [], $fixture->controller()->requests, 'Missing Events module reached controller dispatch.' );
    $fixture->same( 0, (int) $db->meetings[500]->calendar_event_id, 'Missing Events module wrote a reference.' );
    return [ 'case' => 'module_absence', 'code' => $error->get_error_code() ];
}

function meeting_calendar_emit_report( array $report ): void {
    fwrite( STDOUT, (string) json_encode( $report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . PHP_EOL );
}

$fixture = new Meeting_Calendar_Fixture( $meetingCalendarRoot );
try {
    $fixture->seed( false );
    $fixture->loadServices( $meetingCalendarCase !== 'module_absence' );

    if ( $meetingCalendarCase === 'module_absence' ) {
        $result = meeting_calendar_run_module_absence( $fixture );
        meeting_calendar_emit_report( $result );
        exit( 0 );
    }

    if ( $meetingCalendarCase === 'source_fault' ) {
        $result = meeting_calendar_run_source_fault_case( $fixture, $meetingCalendarReport );
        if ( $meetingCalendarReport ) meeting_calendar_emit_report( $result );
        else echo "Meeting calendar source-fault case passed.\n";
        exit( 0 );
    }
    if ( $meetingCalendarCase === 'healthy' ) {
        $result = meeting_calendar_run_healthy( $fixture );
        meeting_calendar_emit_report( $result );
        exit( 0 );
    }
    $focusedCases = [
        'source_matrix' => 'meeting_calendar_run_source_matrix',
        'quiet' => 'meeting_calendar_run_quiet',
        'artifact_scope' => 'meeting_calendar_run_artifact_scope',
        'reference_recovery' => 'meeting_calendar_run_reference_recovery',
        'pointer_cas' => 'meeting_calendar_run_pointer_cas',
        'publish_preferences' => 'meeting_calendar_run_publish_preferences',
        'unpublish' => 'meeting_calendar_run_unpublish',
        'access_guards' => 'meeting_calendar_run_access_guards',
        'locks' => 'meeting_calendar_run_locks',
        'outbox' => 'meeting_calendar_run_outbox',
    ];
    if ( isset( $focusedCases[$meetingCalendarCase] ) ) {
        $runner = $focusedCases[$meetingCalendarCase];
        $result = $runner( $fixture );
        $fixture->check( is_array( $result ), 'Focused case did not return a compact report.' );
        $result['assertions'] = $fixture->assertions;
        meeting_calendar_emit_report( $result );
        exit( 0 );
    }
    if ( $meetingCalendarCase !== 'all' ) {
        fwrite( STDERR, "Unknown meeting-calendar case selector: {$meetingCalendarCase}\n" );
        exit( 2 );
    }

    $results = [];
    $results[] = meeting_calendar_run_source_fault_case( $fixture, $meetingCalendarReport );
    $results[] = meeting_calendar_run_source_matrix( $fixture );
    $results[] = meeting_calendar_run_healthy( $fixture );
    $results[] = meeting_calendar_run_quiet( $fixture );
    $results[] = meeting_calendar_run_artifact_scope( $fixture );
    $results[] = meeting_calendar_run_reference_recovery( $fixture );
    $results[] = meeting_calendar_run_pointer_cas( $fixture );
    $results[] = meeting_calendar_run_publish_preferences( $fixture );
    $results[] = meeting_calendar_run_unpublish( $fixture );
    $results[] = meeting_calendar_run_access_guards( $fixture );
    $results[] = meeting_calendar_run_locks( $fixture );
    $results[] = meeting_calendar_run_outbox( $fixture );
    if ( $meetingCalendarReport ) meeting_calendar_emit_report( [ 'cases' => $results, 'assertions' => $fixture->assertions ] );
    else echo 'Meeting calendar reconciliation fixture passed (' . $fixture->assertions . " assertions).\n";
} catch ( Meeting_Calendar_Fixture_Failure $failure ) {
    $report = [
        'status' => 'failed',
        'case' => $meetingCalendarCase,
        'assertions' => $fixture->assertions,
        'failure' => $failure->getMessage(),
        'evidence' => $failure->report,
    ];
    if ( $meetingCalendarReport || $meetingCalendarCase === 'all' || $meetingCalendarCase === 'source_fault' ) {
        meeting_calendar_emit_report( $report );
    } else {
        fwrite( STDERR, $failure->getMessage() . PHP_EOL );
    }
    exit( 1 );
} catch ( Throwable $throwable ) {
    $report = [
        'status' => 'exception',
        'case' => $meetingCalendarCase,
        'assertions' => $fixture->assertions,
        'class' => get_class( $throwable ),
        'message' => $throwable->getMessage(),
    ];
    meeting_calendar_emit_report( $report );
    exit( 1 );
}
