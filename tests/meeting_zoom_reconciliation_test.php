<?php

declare(strict_types=1);

// The reader's translation: the English source in these checks.
function __( $text, $domain = 'default' ) {
	return (string) $text;
}

/*
 * Isolated Meeting -> Zoom reconciliation fixture. The real Meetings service,
 * meeting read store, resource lock, adapter and LMS Zoom service run here;
 * only wpdb and WordPress HTTP transport are stateful local doubles.
 */

$meetingZoomRoot = getenv( 'IARF_MEETING_ZOOM_TEST_ROOT' );
if ( ! is_string( $meetingZoomRoot ) || $meetingZoomRoot === '' ) {
    $meetingZoomRoot = dirname( __DIR__ );
}
$meetingZoomRoot = realpath( $meetingZoomRoot ) ?: $meetingZoomRoot;
$meetingZoomCase = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $meetingZoomArg ) {
    if ( str_starts_with( $meetingZoomArg, '--case=' ) ) {
        $meetingZoomCase = substr( $meetingZoomArg, 7 );

    }
}
if ( $meetingZoomCase === 'all' ) {
    $envCase = getenv( 'IARF_MEETING_ZOOM_CASE' );
    if ( is_string( $envCase ) && $envCase !== '' ) $meetingZoomCase = $envCase;
}

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', rtrim( $meetingZoomRoot, '/\\' ) . DIRECTORY_SEPARATOR );

class Meeting_Zoom_Fixture_Error {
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
    class WP_Error extends Meeting_Zoom_Fixture_Error {}
}

function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }

function get_option( string $key, mixed $default = false ): mixed {
    $options = $GLOBALS['meeting_zoom_options'] ?? [];
    return array_key_exists( $key, $options ) ? $options[$key] : $default;
}

function iarf_get_config_secret( string $key ): string|WP_Error {
    return 'fixture-config-secret-never-output';
}

function get_transient( string $key ): mixed {
    $values = $GLOBALS['meeting_zoom_transients'] ?? [];
    return $values[$key] ?? false;
}

function set_transient( string $key, mixed $value, int $expiration = 0 ): bool {
    $GLOBALS['meeting_zoom_transients'][$key] = $value;
    return true;
}

function delete_transient( string $key ): bool {
    unset( $GLOBALS['meeting_zoom_transients'][$key] );
    return true;
}

function get_current_user_id(): int { return (int) ( $GLOBALS['meeting_zoom_user_id'] ?? 0 ); }
function wp_set_current_user( int $userId ): object {
    $GLOBALS['meeting_zoom_user_id'] = $userId;
    return (object) [ 'ID' => $userId ];
}

function sanitize_key( mixed $key ): string {
    return preg_replace( '/[^a-z0-9_\\-]/', '', strtolower( (string) $key ) ) ?? '';
}

function sanitize_text_field( mixed $value ): string {
    return trim( preg_replace( '/[\\r\\n\\t ]+/', ' ', strip_tags( (string) $value ) ) ?? '' );
}

function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string|false {
    return json_encode( $value, $flags, $depth );
}

function add_query_arg( array $args, string $url ): string {
    $separator = str_contains( $url, '?' ) ? '&' : '?';
    return $url . $separator . http_build_query( $args );
}

function wp_remote_post( string $url, array $args = [] ): mixed {
    return $GLOBALS['meeting_zoom_http']->request( 'POST', $url, $args );
}

function wp_remote_get( string $url, array $args = [] ): mixed {
    return $GLOBALS['meeting_zoom_http']->request( 'GET', $url, $args );
}

function wp_remote_request( string $url, array $args = [] ): mixed {
    return $GLOBALS['meeting_zoom_http']->request( strtoupper( (string) ( $args['method'] ?? 'GET' ) ), $url, $args );
}

function wp_remote_retrieve_response_code( mixed $response ): int {
    if ( ! is_array( $response ) ) return 0;
    return (int) ( $response['response']['code'] ?? $response['status'] ?? 0 );
}

function wp_remote_retrieve_body( mixed $response ): string {
    return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
}

function wp_remote_retrieve_header( mixed $response, string $header ): string {
    if ( ! is_array( $response ) ) return '';
    $headers = $response['headers'] ?? [];
    return is_array( $headers ) ? (string) ( $headers[strtolower( $header )] ?? '' ) : '';
}

require_once __DIR__ . '/fixtures/meeting_zoom_http.php';

/** Stateful wpdb fake. All CAS predicates, including raw NULL values, apply. */
final class Meeting_Zoom_Fixture_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $meetings = [];
    public array $queries = [];
    public array $updates = [];
    public array $update_results = [];
    public array $prepared = [];
    public array $read_faults = [];
    public array $update_faults = [];
    public array $busy_locks = [];
    public array $held_locks = [];
    public array $lock_acquires = [];
    public array $lock_releases = [];
    public array $lock_max_depth = [];
    public $before_update = null;
    public $after_update = null;
    public $on_lock_acquired = null;
    public int $read_calls = 0;
    public int $reads_at_lock = 0;

    public function prepare( string $sql, mixed ...$args ): string {
        $index = 0;
        $prepared = preg_replace_callback( '/%[dfs]/', static function( array $match ) use ( &$index, $args ): string {
            $value = $args[$index++] ?? null;
            if ( $value === null ) return 'NULL';
            if ( $match[0] === '%d' ) return (string) (int) $value;
            if ( $match[0] === '%f' ) return (string) (float) $value;
            return "'" . str_replace( [ '\\\\', "'" ], [ '\\\\\\\\', "\\\\'" ], (string) $value ) . "'";
        }, $sql );
        $prepared = is_string( $prepared ) ? $prepared : $sql;
        $this->prepared[$prepared] = [ 'template' => $sql, 'args' => $args ];
        return $prepared;
    }

    private function info( string $sql ): array {
        return $this->prepared[$sql] ?? [ 'template' => $sql, 'args' => [] ];
    }

    private function predicate_argument( string $sql, string $pattern, array $args ): array {
        if ( ! preg_match( $pattern, $sql, $matches, PREG_OFFSET_CAPTURE ) ) return [ false, null ];
        $offset = $matches[0][1];
        $before = substr( $sql, 0, $offset );
        $argumentIndex = preg_match_all( '/%[dfs]/', $before );
        if ( ! is_int( $argumentIndex ) || ! array_key_exists( $argumentIndex, $args ) ) return [ true, null ];
        return [ true, $args[$argumentIndex] ];
    }

    private function record( string $method, string $sql ): array {
        $info = $this->info( $sql );
        $this->queries[] = [ 'method' => $method, 'sql' => $info['template'], 'args' => $info['args'] ];
        $this->last_error = '';
        return $info;
    }

    public function get_row( string $sql ): mixed {
        $info = $this->record( 'get_row', $sql );
        $this->read_calls++;
        if ( isset( $this->read_faults[$this->read_calls] ) ) {
            $mode = array_shift( $this->read_faults[$this->read_calls] );
            if ( $mode === 'null_error' ) { $this->last_error = 'Fixture private scoped SQL diagnostic.'; return null; }
            if ( $mode === 'false' ) return false;
            if ( $mode === 'malformed' ) return 'malformed fixture row';
            if ( $mode === 'throw' ) throw new RuntimeException( 'Fixture private scoped read exception.' );
        }
        [ $hasIdPredicate, $id ] = $this->predicate_argument( $info['template'], '/\b(?:m\.)?id\s*=\s*%d/i', $info['args'] );
        [ $hasGroupPredicate, $groupId ] = $this->predicate_argument( $info['template'], '/\b(?:m\.)?group_id\s*=\s*%d/i', $info['args'] );
        foreach ( $this->meetings as $meeting ) {
            if ( $hasIdPredicate && ! $this->sameSqlValue( $meeting->id ?? null, $id, 'id' ) ) continue;
            if ( $hasGroupPredicate && ! $this->sameSqlValue( $meeting->group_id ?? null, $groupId, 'group_id' ) ) continue;
            return clone $meeting;
        }
        return null;
    }

    private function sameSqlValue( mixed $actual, mixed $expected, string $field ): bool {
        if ( $expected === null ) return $actual === null;
        if ( $actual === null ) return false;
        if ( in_array( $field, [ 'id', 'group_id', 'zoom_created' ], true ) && is_numeric( $actual ) && is_numeric( $expected ) ) {
            return (string) ( 0 + $actual ) === (string) ( 0 + $expected );
        }
        return (string) $actual === (string) $expected;
    }

    private function matches( object $row, array $where ): bool {
        foreach ( $where as $field => $expected ) {
            if ( ! property_exists( $row, (string) $field ) ) return false;
            if ( ! $this->sameSqlValue( $row->{$field}, $expected, (string) $field ) ) return false;
        }
        return true;
    }

    private function changed( object $row, array $data ): bool {
        foreach ( $data as $field => $value ) {
            if ( ! property_exists( $row, (string) $field ) ) return true;
            if ( ! $this->sameSqlValue( $row->{$field}, $value, (string) $field ) ) return true;
        }
        return false;
    }

    public function update( string $table, array $data, array $where, array $format = [], array $whereFormat = [] ): mixed {
        $this->last_error = '';
        $update = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        $this->updates[] = $update;
        $this->queries[] = [ 'method' => 'update', 'sql' => $table, 'args' => [ $data, $where ] ];
        if ( is_callable( $this->before_update ) ) {
            $callback = $this->before_update;
            $this->before_update = null;
            $callback( $this, $table, $data, $where );
        }
        if ( ! empty( $this->update_faults ) ) {
            $mode = array_shift( $this->update_faults );
            if ( $mode === 'false' ) { $this->last_error = 'Fixture private update SQL diagnostic.'; $this->update_results[] = false; return false; }
            if ( $mode === 'null' ) { $this->last_error = 'Fixture private update SQL diagnostic.'; $this->update_results[] = null; return null; }
            if ( $mode === 'malformed' ) { $this->update_results[] = 'malformed update result'; return 'malformed update result'; }
            if ( $mode === 'throw' ) { $this->update_results[] = 'thrown'; throw new RuntimeException( 'Fixture private update exception.' ); }
            if ( $mode === 'zero_drop' ) { $this->update_results[] = 0; return 0; }
        }
        if ( $table !== $this->prefix . 'iarf_group_meetings' ) { $this->update_results[] = false; return false; }
        foreach ( $this->meetings as $meeting ) {
            if ( ! $this->matches( $meeting, $where ) ) continue;
            if ( ! $this->changed( $meeting, $data ) ) { $this->update_results[] = 0; return 0; }
            foreach ( $data as $field => $value ) $meeting->{$field} = $value;
            if ( is_callable( $this->after_update ) ) {
                $callback = $this->after_update;
                $this->after_update = null;
                $callback( $this, $table, $data, $where );
            }
            $this->update_results[] = 1;
            return 1;
        }
        $this->update_results[] = 0;
        return 0;
    }

    public function get_var( string $sql ): mixed {
        $info = $this->record( 'get_var', $sql );
        if ( str_contains( $info['template'], 'GET_LOCK' ) ) {
            $name = (string) ( $info['args'][0] ?? '' );
            $this->lock_acquires[$name] = ( $this->lock_acquires[$name] ?? 0 ) + 1;
            if ( ! empty( $this->busy_locks[$name] ) ) return 0;
            $this->held_locks[$name] = ( $this->held_locks[$name] ?? 0 ) + 1;
            $this->lock_max_depth[$name] = max( $this->lock_max_depth[$name] ?? 0, $this->held_locks[$name] );
            if ( is_callable( $this->on_lock_acquired ) ) {
                $callback = $this->on_lock_acquired;
                $this->on_lock_acquired = null;
                $callback( $this, $name );
            }
            return 1;
        }
        if ( str_contains( $info['template'], 'RELEASE_LOCK' ) ) {
            $name = (string) ( $info['args'][0] ?? '' );
            $this->lock_releases[$name] = ( $this->lock_releases[$name] ?? 0 ) + 1;
            if ( empty( $this->held_locks[$name] ) ) return 0;
            $this->held_locks[$name]--;
            if ( $this->held_locks[$name] === 0 ) unset( $this->held_locks[$name] );
            return 1;
        }
        return null;
    }
}

final class Meeting_Zoom_Fixture_Failure extends RuntimeException {
    public function __construct( string $message, public array $evidence = [] ) { parent::__construct( $message ); }
}

final class Meeting_Zoom_Fixture {
    public int $assertions = 0;
    public int $lease_guard_calls = 0;
    public string $root;

    public function __construct( string $root ) { $this->root = $root; }

    public function load_services(): void {
        $inc = rtrim( $this->root, '/\\' ) . '/wp-content/plugins/iarf-network/inc/';
        foreach ( [
            'services/class-meeting-read-store.php',
            'services/class-meeting-resource-lock.php',
            'lms/services/class-zoom-service.php',
        ] as $relative ) {
            $path = $inc . $relative;
            if ( is_file( $path ) ) require_once $path;
        }
        $adapter = $inc . 'services/class-meeting-zoom-service.php';
        if ( is_file( $adapter ) ) require_once $adapter;
        $service = $inc . 'services/class-meetings-service.php';
        if ( ! is_file( $service ) ) throw new RuntimeException( 'Meetings service fixture root is missing its backend service.' );
        require_once $service;
    }

    public function seed( array $overrides = [] ): Meeting_Zoom_Fixture_DB {
        $db = new Meeting_Zoom_Fixture_DB();
        $meeting = array_replace( [
            'id' => 500,
            'group_id' => 42,
            'title' => 'Mutable live title',
            'description' => '<p>Live source description.</p>',
            'announcement' => '',
            'status' => 'scheduled',
            'start_at' => '2099-05-06 14:30:00',
            'timezone' => 'Europe/Warsaw',
            'duration_minutes' => 60,
            'zoom_meeting_id' => null,
            'zoom_join_url' => null,
            'zoom_start_url' => null,
            'zoom_passcode' => null,
            'zoom_created' => null,
            'activity_id' => 0,
            'scheduling_poll_id' => 300,
            'scheduled_poll_option' => '2099-05-06 14:30:00',
            'completion_actor_user_id' => 77,
        ], $overrides );
        $db->meetings[500] = (object) $meeting;
        $db->meetings[501] = (object) [
            'id' => 501,
            'group_id' => 43,
            'title' => 'Foreign meeting must remain unchanged',
            'description' => '<p>Foreign fixture row.</p>',
            'status' => 'scheduled',
            'start_at' => '2099-05-07 14:30:00',
            'timezone' => 'UTC',
            'duration_minutes' => 60,
            'zoom_meeting_id' => null,
            'zoom_join_url' => null,
            'zoom_start_url' => null,
            'zoom_passcode' => null,
            'zoom_created' => null,
        ];
        $http = new Meeting_Zoom_Fixture_HTTP();
        $GLOBALS['wpdb'] = $db;
        $GLOBALS['meeting_zoom_http'] = $http;
        $GLOBALS['meeting_zoom_options'] = [
            'iarf_zoom_account_id' => 'fixture-account-id',
            'iarf_zoom_client_id' => 'fixture-client-id',
        ];
        $GLOBALS['meeting_zoom_transients'] = [ 'iarf_zoom_access_token' => 'fixture-access-token' ];
        $GLOBALS['meeting_zoom_user_id'] = 61;
        $this->lease_guard_calls = 0;
        return $db;
    }

    public function db(): Meeting_Zoom_Fixture_DB { return $GLOBALS['wpdb']; }
    public function http(): Meeting_Zoom_Fixture_HTTP { return $GLOBALS['meeting_zoom_http']; }

    public function expect( bool $condition, string $message, array $evidence = [] ): void {
        $this->assertions++;
        if ( ! $condition ) throw new Meeting_Zoom_Fixture_Failure( $message, $evidence );
    }

    public function same( mixed $expected, mixed $actual, string $message, array $evidence = [] ): void {
        $this->expect( $expected === $actual, $message, $evidence + [ 'expected' => $expected, 'actual' => $actual ] );
    }

    public function error( mixed $result, string $message, array $evidence = [] ): WP_Error {
        $this->expect( is_wp_error( $result ), $message, $evidence + [ 'result_type' => get_debug_type( $result ) ] );
        return $result;
    }

    public function worker( array $intentOverrides = [], ?callable $guardState = null ): mixed {
        $intent = array_replace( $this->intent(), $intentOverrides );
        $guard = function() use ( $guardState ): bool {
            $this->lease_guard_calls++;
            return $guardState ? (bool) $guardState() : true;
        };
        return ( new IARF_Meetings_Service() )->process_scheduled_poll_completion_effect(
            500,
            'zoom',
            $intent,
            $guard
        );
    }

    public function intent( array $overrides = [] ): array {
        return array_replace( [
            'version' => 1,
            'poll_id' => 300,
            'meeting_id' => 500,
            'group_id' => 42,
            'selected_option' => '2099-05-06 14:30:00',
            'selected_start_at' => '2099-05-06 14:30:00',
            'meeting_title' => 'Called poll immutable title',
            'meeting_description' => '<p>Immutable worker description.</p>',
            'duration_minutes' => 75,
            'timezone' => 'UTC',
            'effect_identity' => str_repeat( 'a', 64 ),
            'actor_user_id' => 77,
        ], $overrides );
    }

    public function lock_name( int $meetingId = 500 ): string {
        return 'iarfpc-' . substr( hash( 'sha256', $this->db()->prefix . '|zoom|' . $meetingId ), 0, 48 );
    }

    public function lock_balanced( string $message ): void {
        $name = $this->lock_name();
        $db = $this->db();
        $this->same( 0, (int) ( $db->held_locks[$name] ?? 0 ), $message . ' left the Zoom lock held.' );
        $acquired = (int) ( $db->lock_acquires[$name] ?? 0 );
        $released = (int) ( $db->lock_releases[$name] ?? 0 );
        $this->same( $acquired - ( ! empty( $db->busy_locks[$name] ) ? $acquired : 0 ), $released, $message . ' did not balance owned lock acquisitions.' );
    }

    public function safe_error( WP_Error $error, string $message ): void {
        $serialized = (string) wp_json_encode( [ $error->get_error_message(), $error->get_error_data() ] );
        foreach ( [
            'https://zoom.example.test/join/fixture-sensitive-join',
            'https://zoom.example.test/start/fixture-sensitive-start',
            'fixture-sensitive-password',
            'Fixture private scoped SQL diagnostic.',
            'Fixture private update SQL diagnostic.',
            'Fixture private provider exception.',
            'fixture-config-secret-never-output',
        ] as $secret ) {
            $this->expect( ! str_contains( $serialized, $secret ), $message . ' exposed private provider, credential, or SQL details.' );
        }
    }

    public function foreign_snapshot(): array { return (array) clone $this->db()->meetings[501]; }

    public function foreign_unchanged( array $before, string $context ): void {
        $this->same( $before, (array) $this->db()->meetings[501], $context . ' changed the foreign meeting.' );
        foreach ( $this->db()->updates as $update ) {
            $this->expect( (int) ( $update['where']['id'] ?? 0 ) !== 501, $context . ' issued a write for the foreign meeting.' );
        }
    }

    public function result_summary( mixed $result ): array {
        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            return [
                'kind' => 'error',
                'code' => $result->get_error_code(),
                'status' => is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0,
                'retryable' => is_array( $data ) ? ( $data['retryable'] ?? null ) : null,
                'reconciliation_required' => is_array( $data ) ? ( $data['reconciliation_required'] ?? null ) : null,
                'meeting_id' => is_array( $data ) ? (int) ( $data['meeting_id'] ?? 0 ) : 0,
                'group_id' => is_array( $data ) ? (int) ( $data['group_id'] ?? 0 ) : 0,
                'zoom_meeting_id' => is_array( $data ) ? (string) ( $data['zoom_meeting_id'] ?? '' ) : '',
            ];
        }
        if ( is_array( $result ) ) {
            return [
                'kind' => 'success',
                'status' => (string) ( $result['status'] ?? '' ),
                'success' => $result['success'] ?? null,
                'zoom_meeting_id' => (string) ( $result['zoom_meeting_id'] ?? '' ),
            ];
        }
        return [ 'kind' => get_debug_type( $result ) ];
    }

    public function meeting_summary( object $meeting ): array {
        return [
            'zoom_fields_sha256' => hash( 'sha256', (string) wp_json_encode( array_intersect_key( (array) $meeting, array_flip( [ 'zoom_meeting_id', 'zoom_join_url', 'zoom_start_url', 'zoom_passcode', 'zoom_created' ] ) ) ) ),
            'id' => (int) $meeting->id,
            'group_id' => (int) $meeting->group_id,
            'status' => (string) $meeting->status,
            'title' => (string) $meeting->title,
            'start_at' => (string) $meeting->start_at,
            'timezone' => (string) $meeting->timezone,
            'duration_minutes' => (int) $meeting->duration_minutes,
            'zoom_meeting_id' => (string) ( $meeting->zoom_meeting_id ?? '' ),
            'zoom_join_url' => (string) ( $meeting->zoom_join_url ?? '' ) !== '' ? '[private URL present]' : '',
            'zoom_start_url' => (string) ( $meeting->zoom_start_url ?? '' ) !== '' ? '[private URL present]' : '',
            'zoom_passcode' => (string) ( $meeting->zoom_passcode ?? '' ) !== '' ? '[private passcode present]' : '',
            'zoom_created' => (int) ( $meeting->zoom_created ?? 0 ),
            'join_url_present' => is_string( $meeting->zoom_join_url ?? null ) && ( $meeting->zoom_join_url ?? '' ) !== '',
            'start_url_present' => is_string( $meeting->zoom_start_url ?? null ) && ( $meeting->zoom_start_url ?? '' ) !== '',
            'passcode_present' => is_string( $meeting->zoom_passcode ?? null ) && ( $meeting->zoom_passcode ?? '' ) !== '',
        ];
    }

    public function measurement_summary(): array {
        $db = $this->db();
        $lock = $this->lock_name();
        return [
            'reads' => $db->read_calls,
            'writes' => count( $db->updates ),
            'locks' => [
                'acquired' => (int) ( $db->lock_acquires[$lock] ?? 0 ),
                'released' => (int) ( $db->lock_releases[$lock] ?? 0 ),
                'max_depth' => (int) ( $db->lock_max_depth[$lock] ?? 0 ),
            ],
            'http_calls' => count( $this->http()->requests ),
            'lease_guard_calls' => $this->lease_guard_calls,
        ];
    }
}

function meeting_zoom_provider_request_summary( Meeting_Zoom_Fixture_HTTP $http ): array {
    return array_map( static function( array $request ): array {
        return [ 'method' => $request['method'], 'path' => $request['path'], 'body' => $request['body'] ];
    }, $http->requests );
}

function meeting_zoom_expected_provider_start( string $startAt, string $timezone ): string {
    $instant = new DateTimeImmutable( $startAt, new DateTimeZone( 'UTC' ) );
    return $instant->setTimezone( new DateTimeZone( $timezone ) )->format( 'Y-m-d\\TH:i:s' );
}

function meeting_zoom_reconciliation_context( Meeting_Zoom_Fixture $fixture, WP_Error $error, int $eventId, int $status, bool $retryable ): void {
    $data = $error->get_error_data();
    $fixture->same( $status, (int) ( $data['status'] ?? 0 ), 'Reconciliation error had the wrong status.' );
    $fixture->same( $retryable, (bool) ( $data['retryable'] ?? ! $retryable ), 'Reconciliation error had the wrong retryable value.' );
    $fixture->same( true, (bool) ( $data['reconciliation_required'] ?? false ), 'Reconciliation error omitted its required flag.' );
    $fixture->same( 500, (int) ( $data['meeting_id'] ?? 0 ), 'Reconciliation error had the wrong meeting id.' );
    $fixture->same( 42, (int) ( $data['group_id'] ?? 0 ), 'Reconciliation error had the wrong group id.' );
    if ( $eventId > 0 ) $fixture->same( $eventId, (int) ( $data['zoom_meeting_id'] ?? 0 ), 'Reconciliation error omitted its known Zoom meeting id.' );
    $fixture->safe_error( $error, 'Reconciliation error' );
}

function meeting_zoom_required_adapter( Meeting_Zoom_Fixture $fixture ): object {
    $fixture->expect( class_exists( 'IARF_Meeting_Zoom_Service', false ), 'The current source root did not load the owned Meeting Zoom adapter.' );
    return new IARF_Meeting_Zoom_Service();
}

function meeting_zoom_assert_create_where( Meeting_Zoom_Fixture $fixture, array $update, object $before ): void {
    $where = $update['where'] ?? [];
    $expectedFields = [
        'id', 'group_id', 'start_at', 'status', 'title', 'duration_minutes',
        'timezone', 'scheduling_poll_id', 'scheduled_poll_option',
        'zoom_meeting_id', 'zoom_join_url', 'zoom_start_url', 'zoom_passcode', 'zoom_created',
    ];
    $actualFields = array_keys( $where );
    sort( $expectedFields );
    sort( $actualFields );
    $fixture->same( $expectedFields, $actualFields, 'Zoom create compare-and-set omitted or added a scoped state predicate.' );
    $fixture->same( 500, (int) $where['id'], 'Zoom create CAS used the wrong meeting id.' );
    $fixture->same( 42, (int) $where['group_id'], 'Zoom create CAS used the wrong group id.' );
    $fixture->same( $before->start_at, $where['start_at'], 'Zoom create CAS did not preserve the raw original start value.' );
    $fixture->same( $before->status, $where['status'], 'Zoom create CAS did not preserve the original status.' );
    foreach ( [ 'title', 'duration_minutes', 'timezone', 'scheduling_poll_id', 'scheduled_poll_option' ] as $field ) {
        $fixture->expect( property_exists( $before, $field ), "Zoom create CAS fixture omitted its {$field} baseline." );
        $fixture->same( $before->{$field}, $where[$field], "Zoom create CAS did not preserve the original {$field} metadata." );
    }
    foreach ( [ 'zoom_meeting_id', 'zoom_join_url', 'zoom_start_url', 'zoom_passcode', 'zoom_created' ] as $field ) {
        $fixture->expect( array_key_exists( $field, $where ), 'Zoom create CAS omitted one of the nullable pointer predicates.' );
        $fixture->same( $before->{$field}, $where[$field], "Zoom create CAS did not preserve raw {$field}." );
    }
}

function meeting_zoom_run_healthy( Meeting_Zoom_Fixture $fixture ): array {
    // The worker retains its immutable marker/schedule intent while provider
    // metadata comes from the canonical row read under the Zoom lock.
    // Legacy SQL NULL pointer behavior is measured in its own current-only case.
    $db = $fixture->seed( [
        'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_start_url' => '',
        'zoom_passcode' => '', 'zoom_created' => 0,
    ] );
    $foreign = $fixture->foreign_snapshot();
    $before = clone $db->meetings[500];
    $result1 = $fixture->worker();
    $fixture->expect( is_array( $result1 ), 'Healthy Zoom create did not complete.' );
    $firstState = $fixture->meeting_summary( $db->meetings[500] );
    $zoomId = (string) ( $db->meetings[500]->zoom_meeting_id ?? '' );
    $fixture->expect( $zoomId !== '', 'Healthy Zoom create did not persist a provider meeting id.' );
    $fixture->same( 1, (int) $db->meetings[500]->zoom_created, 'Healthy Zoom create did not mark the provider meeting as created.' );
    $fixture->expect( (string) $db->meetings[500]->zoom_join_url !== '', 'Healthy Zoom create did not persist its join URL.' );
    $fixture->expect( isset( $fixture->http()->meetings[$zoomId] ), 'Healthy Zoom create did not retain provider state.' );

    $result2 = $fixture->worker();
    $fixture->expect( is_array( $result2 ), 'Healthy Zoom retry did not complete.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Healthy retry issued a second provider create.' );
    $patches = array_values( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'PATCH' ) );
    $fixture->same( 1, count( $patches ), 'Healthy worker replay did not revalidate the canonical provider projection.' );
    $fixture->expect( str_ends_with( $patches[0]['path'], '/meetings/' . rawurlencode( $zoomId ) ), 'Healthy retry updated a different provider meeting.' );
    $createRequest = null;
    foreach ( $fixture->http()->requests as $request ) if ( $request['method'] === 'POST' ) $createRequest = $request;
    $fixture->expect( is_array( $createRequest ), 'Healthy worker did not issue a provider create.' );
    if ( class_exists( 'IARF_Meeting_Zoom_Service', false ) ) {
        $createWrites = array_values( array_filter( $db->updates, static fn( array $update ): bool => array_key_exists( 'zoom_meeting_id', $update['data'] ?? [] ) ) );
        $fixture->same( 1, count( $createWrites ), 'Healthy create did not use one scoped reference write.' );
        meeting_zoom_assert_create_where( $fixture, $createWrites[0], $before );
    }
    $key = (string) $fixture->intent()['effect_identity'];
    $expectedMarker = 'IARF-PUBLISH:' . substr( preg_replace( '/[^a-f0-9]/i', '', $key ), 0, 64 );
    $fixture->same( $expectedMarker, (string) ( $createRequest['body']['agenda'] ?? '' ), 'Zoom create did not forward the exact immutable effect identity marker.' );
    $fixture->same( (string) $before->title, (string) ( $createRequest['body']['topic'] ?? '' ), 'Zoom create did not use the canonical title read under the Zoom lock.' );
    $fixture->same( meeting_zoom_expected_provider_start( (string) $before->start_at, (string) $before->timezone ), (string) ( $createRequest['body']['start_time'] ?? '' ), 'Zoom create did not use the canonical start/timezone projection.' );
    $fixture->same( (int) $before->duration_minutes, (int) ( $createRequest['body']['duration'] ?? 0 ), 'Zoom create did not use the canonical duration.' );
    $fixture->same( (string) $before->timezone, (string) ( $createRequest['body']['timezone'] ?? '' ), 'Zoom create did not use the canonical timezone.' );
    $fixture->foreign_unchanged( $foreign, 'Healthy Zoom sync' );
    if ( class_exists( 'IARF_Meeting_Zoom_Service', false ) ) $fixture->lock_balanced( 'Healthy Zoom sync' );

    return [
        'case' => 'healthy',
        'observations' => [
            'result' => [ $fixture->result_summary( $result1 ), $fixture->result_summary( $result2 ) ],
            'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ),
            'meeting_after_create' => $firstState,
            'meeting_after_retry' => $fixture->meeting_summary( $db->meetings[500] ),
        ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_run_zero_write( Meeting_Zoom_Fixture $fixture ): array {
    global $meetingZoomReport;
    $matchingDb = $fixture->seed( [
        'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_start_url' => '',
        'zoom_passcode' => '', 'zoom_created' => 0,
    ] );
    $matchingDb->before_update = static function( Meeting_Zoom_Fixture_DB $db, string $table, array $data, array $where ): void {
        if ( $table !== 'wp_iarf_group_meetings' || ! array_key_exists( 'zoom_meeting_id', $data ) ) return;
        // A distinct concurrent writer has already persisted exactly the
        // requested provider reference. Our original-value CAS then matches 0.
        foreach ( $data as $field => $value ) $db->meetings[500]->{$field} = $value;
    };
    $matching = $fixture->worker();
    $fixture->expect( is_array( $matching ), 'A zero-row CAS with matching persisted readback was not accepted.' );
    $matchingId = (string) ( $matchingDb->meetings[500]->zoom_meeting_id ?? '' );
    $fixture->expect( $matchingId !== '', 'Matching zero-row CAS did not preserve the other writer reference.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Matching zero-row CAS did not retain exactly one remote meeting.' );
    $fixture->same( 1, count( $matchingDb->updates ), 'Matching zero-row CAS performed more than the single scoped write attempt.' );
    $fixture->same( [ 0 ], $matchingDb->update_results, 'Matching zero-row CAS did not arise from a failed conditional write.' );
    $matchingWhere = $matchingDb->updates[0]['where'];
    $fixture->same( '', (string) ( $matchingWhere['zoom_meeting_id'] ?? 'not-empty' ), 'Matching zero-row CAS did not submit the original provider id in its predicate.' );

    $db = $fixture->seed( [
        'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_start_url' => '',
        'zoom_passcode' => '', 'zoom_created' => 0,
    ] );
    $db->update_faults = [ 'zero_drop' ];
    $result = $fixture->worker();
    $report = [
        'case' => 'zero_write',
        'status' => is_array( $result ) ? (string) ( $result['status'] ?? '' ) : 'error',
        'local_zoom_meeting_id' => (string) ( $db->meetings[500]->zoom_meeting_id ?? '' ),
        'retained_remote_meetings' => count( $fixture->http()->meetings ),
        'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ),
        'measurements' => $fixture->measurement_summary(),
    ];
    if ( $meetingZoomReport ) {
        echo 'MEETING_ZOOM_ZERO_WRITE_REPORT=' . wp_json_encode( $report, JSON_UNESCAPED_SLASHES ) . "\n";
        if ( function_exists( 'ob_flush' ) ) @ob_flush();
        flush();
    }
    $error = $fixture->error( $result, 'A dropped zero-row CAS was incorrectly reported as complete.', $report );
    meeting_zoom_reconciliation_context( $fixture, $error, (int) ( array_key_first( $fixture->http()->meetings ) ?? 0 ), 409, true );
    $fixture->same( '', (string) ( $db->meetings[500]->zoom_meeting_id ?? '' ), 'Dropped zero-row CAS unexpectedly changed the local provider id.', $report );
    $fixture->same( 1, count( $fixture->http()->meetings ), 'Dropped zero-row CAS rolled back or duplicated the retained provider meeting.', $report );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Dropped zero-row CAS did not retain exactly one provider create.', $report );
    return [
        'case' => 'zero_write',
        'observations' => [
            'matching_noop_result' => $fixture->result_summary( $matching ),
            'matching_noop_meeting' => $fixture->meeting_summary( $matchingDb->meetings[500] ),
            'dropped_write' => $report,
            'dropped_write_error' => $fixture->result_summary( $error ),
        ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_run_direct_create( Meeting_Zoom_Fixture $fixture ): array {
    $db = $fixture->seed();
    $adapter = meeting_zoom_required_adapter( $fixture );
    $noCreate = $adapter->create( 'No-op direct create', '2099-05-06 14:30:00', 45, 'UTC', false, str_repeat( 'b', 64 ) );
    $fixture->expect( ! is_wp_error( $noCreate ), 'Direct create=false returned an error.' );
    $fixture->same( [ 'zoom_meeting_id' => '', 'zoom_join_url' => '', 'zoom_start_url' => '', 'zoom_passcode' => '', 'zoom_created' => 0 ], $noCreate, 'Direct create=false changed the five-field empty projection.' );
    $fixture->same( [], $fixture->http()->requests, 'Direct create=false performed provider I/O.' );
    $fixture->same( [], $db->updates, 'Direct create=false wrote meeting state.' );

    $past = $adapter->create( 'Past meeting', '2000-01-01 00:00:00', 45, 'UTC', true, str_repeat( 'b', 64 ) );
    $pastError = $fixture->error( $past, 'Direct create accepted a past start time.' );
    $fixture->same( 400, (int) ( $pastError->get_error_data()['status'] ?? 0 ), 'Direct past create did not return HTTP 400.' );
    $fixture->same( [], $fixture->http()->requests, 'Past direct create performed provider I/O.' );
    $fixture->same( [], $db->updates, 'Past direct create wrote meeting state.' );

    $fixture->http()->plan( 'POST', [
        'path_contains' => '/users/me/meetings',
        'response' => meeting_zoom_http_response( 201, [
            'id' => 9400000001,
            'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
            'start_url' => null,
            'password' => null,
            'status' => 'waiting',
        ] ),
    ] );
    $created = $adapter->create( 'UTC direct meeting', '2099-05-06 14:30:00', 45, '', true, str_repeat( 'c', 64 ) );
    $fixture->expect( is_array( $created ), 'Valid direct UTC create did not return Zoom data.' );
    $fixture->same( [ 'zoom_meeting_id' => '9400000001', 'zoom_join_url' => 'https://zoom.example.test/join/fixture-sensitive-join', 'zoom_start_url' => '', 'zoom_passcode' => '', 'zoom_created' => 1 ], $created, 'Direct create changed the five-field projection or optional NULL defaults.' );
    $id = $created['zoom_meeting_id'];
    $start = $created['zoom_start_url'];
    $password = $created['zoom_passcode'];
    $post = null;
    foreach ( $fixture->http()->requests as $request ) if ( $request['method'] === 'POST' ) $post = $request;
    $fixture->expect( is_array( $post ), 'Direct UTC create did not issue a provider POST.' );
    $fixture->same( '2099-05-06T14:30:00', (string) ( $post['body']['start_time'] ?? '' ), 'Direct create did not preserve the UTC start time.' );
    $fixture->same( 'UTC', (string) ( $post['body']['timezone'] ?? '' ), 'Direct create did not forward UTC.' );
    $beforeLegacyCalls = count( $fixture->http()->requests );
    $legacy = $adapter->create( 'Legacy keyless direct meeting', '2099-05-06 15:30:00', 30, 'UTC', true, '' );
    $fixture->expect( is_array( $legacy ), 'Direct create with an empty key changed the legacy no-marker success contract.' );
    $legacyRequests = array_slice( $fixture->http()->requests, $beforeLegacyCalls );
    $fixture->same( 1, count( $legacyRequests ), 'Direct keyless create performed unexpected lookup traffic.' );
    $fixture->same( 'POST', $legacyRequests[0]['method'], 'Direct keyless create did not issue one ordinary provider create.' );
    $fixture->same( '', (string) ( $legacyRequests[0]['body']['agenda'] ?? '' ), 'Direct keyless create added a worker reconciliation marker.' );
    $fixture->same( 0, count( $db->updates ), 'Direct create modified the canonical meeting row.' );
    return [
        'case' => 'direct_create',
        'observations' => [
            'no_create_result_type' => get_debug_type( $noCreate ),
            'past_error' => $fixture->result_summary( $pastError ),
            'created' => [ 'id_type' => get_debug_type( $id ), 'join_url_present' => true, 'optional_start_present' => is_string( $start ) && $start !== '', 'optional_passcode_present' => is_string( $password ) && $password !== '' ],
            'keyless_direct_result' => $fixture->result_summary( $legacy ),
            'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ),
        ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_seed_provider_meeting( Meeting_Zoom_Fixture $fixture, string $id, array $overrides = [] ): array {
    $provider = array_replace( [
        'id' => $id,
        'agenda' => '',
        'topic' => 'Existing remote title',
        'start_time' => '2099-05-06T14:30:00',
        'duration' => 75,
        'timezone' => 'UTC',
        'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
        'start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
        'password' => 'fixture-sensitive-password',
        'status' => 'waiting',
    ], $overrides );
    $fixture->http()->meetings[$id] = $provider;
    return $provider;
}

function meeting_zoom_run_external_join_complete( Meeting_Zoom_Fixture $fixture ): array {
    $db = $fixture->seed( [
        'zoom_meeting_id' => null,
        'zoom_join_url' => 'https://external.example.test/join/manual',
        'zoom_start_url' => null,
        'zoom_passcode' => null,
        'zoom_created' => 0,
    ] );
    $before = (array) $db->meetings[500];
    $foreign = $fixture->foreign_snapshot();
    $result = $fixture->worker();
    $fixture->expect( is_array( $result ), 'External Zoom join URL was not treated as completed work.' );
    $fixture->same( [], $fixture->http()->requests, 'External Zoom join URL triggered provider I/O.' );
    $fixture->same( [], $db->updates, 'External Zoom join URL changed canonical state.' );
    $fixture->same( $before, (array) $db->meetings[500], 'External Zoom join URL changed meeting fields.' );
    $fixture->foreign_unchanged( $foreign, 'External Zoom completion' );
    if ( class_exists( 'IARF_Meeting_Zoom_Service', false ) ) $fixture->lock_balanced( 'External Zoom completion' );
    return [
        'case' => 'external_join_complete',
        'observations' => [ 'result' => $fixture->result_summary( $result ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => [] ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_run_fresh_pointer_adoption( Meeting_Zoom_Fixture $fixture ): array {
    $db = $fixture->seed();
    $remote = meeting_zoom_seed_provider_meeting( $fixture, 'zoom-current-winner' );
    $db->on_lock_acquired = static function( Meeting_Zoom_Fixture_DB $db, string $_name ) use ( $remote ): void {
        $db->reads_at_lock = $db->read_calls;
        $db->meetings[500]->zoom_meeting_id = $remote['id'];
        $db->meetings[500]->zoom_join_url = $remote['join_url'];
        $db->meetings[500]->zoom_start_url = $remote['start_url'];
        $db->meetings[500]->zoom_passcode = $remote['password'];
        $db->meetings[500]->zoom_created = 1;
    };
    $result = $fixture->worker();
    $fixture->expect( is_array( $result ), 'Fresh Zoom pointer after lock acquisition did not reconcile.' );
    $fixture->same( 1, $db->reads_at_lock ?? 0, 'Fresh-pointer race was not injected after the outer read and before the lock.' );
    $fixture->same( 'zoom-current-winner', (string) $db->meetings[500]->zoom_meeting_id, 'Fresh-pointer reconciliation replaced the current provider id.' );
    $fixture->same( 0, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Fresh-pointer reconciliation created a duplicate provider meeting.' );
    $patches = array_values( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'PATCH' ) );
    $fixture->same( 1, count( $patches ), 'Fresh-pointer reconciliation did not update exactly one provider meeting.' );
    $fixture->expect( str_ends_with( $patches[0]['path'], '/meetings/zoom-current-winner' ), 'Fresh-pointer reconciliation patched a stale provider id.' );
    $fixture->lock_balanced( 'Fresh-pointer adoption' );
    return [
        'case' => 'fresh_pointer_adoption',
        'observations' => [ 'result' => $fixture->result_summary( $result ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ) ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_run_lock_busy( Meeting_Zoom_Fixture $fixture ): array {
    $db = $fixture->seed();
    $name = $fixture->lock_name();
    $db->busy_locks[$name] = true;
    $result = $fixture->worker();
    $error = $fixture->error( $result, 'Busy Zoom resource lock reached or completed provider work.' );
    $fixture->same( 0, count( $fixture->http()->requests ), 'Busy Zoom lock performed provider I/O.' );
    $fixture->same( [], $db->updates, 'Busy Zoom lock wrote meeting state.' );
    $fixture->same( 1, (int) ( $db->lock_acquires[$name] ?? 0 ), 'Busy Zoom lock was not attempted once.' );
    $fixture->same( 0, (int) ( $db->lock_releases[$name] ?? 0 ), 'Busy Zoom lock released a lock it never owned.' );
    $fixture->same( [], $db->held_locks, 'Busy Zoom lock left fixture lock ownership behind.' );
    $fixture->safe_error( $error, 'Busy Zoom lock error' );
    return [
        'case' => 'lock_busy',
        'observations' => [ 'result' => $fixture->result_summary( $result ), 'provider_requests' => [] ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_empty_pointer_fixture( Meeting_Zoom_Fixture $fixture ): Meeting_Zoom_Fixture_DB {
    return $fixture->seed( [
        'zoom_meeting_id' => '',
        'zoom_join_url' => '',
        'zoom_start_url' => '',
        'zoom_passcode' => '',
        'zoom_created' => 0,
    ] );
}

function meeting_zoom_run_legacy_nulls( Meeting_Zoom_Fixture $fixture ): array {
    $db = $fixture->seed();
    $before = clone $db->meetings[500];
    $foreign = $fixture->foreign_snapshot();
    $result = $fixture->worker();
    $fixture->expect( is_array( $result ), 'Nullable legacy Zoom pointers did not reconcile.' );
    $fixture->same( [ 1 ], $db->update_results, 'Nullable legacy Zoom pointers did not match the submitted SQL predicate.' );
    meeting_zoom_assert_create_where( $fixture, $db->updates[0], $before );
    foreach ( [ 'zoom_meeting_id', 'zoom_join_url', 'zoom_start_url', 'zoom_passcode', 'zoom_created' ] as $field ) {
        $fixture->same( null, $db->updates[0]['where'][$field], "Nullable legacy {$field} predicate was normalized before compare-and-set." );
    }
    $fixture->expect( (string) $db->meetings[500]->zoom_meeting_id !== '', 'Nullable pointer reconciliation did not persist the provider id.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Nullable pointer reconciliation did not make exactly one provider create.' );
    $fixture->lock_balanced( 'Nullable pointer reconciliation' );
    $fixture->foreign_unchanged( $foreign, 'Nullable pointer reconciliation' );
    return [
        'case' => 'legacy_nulls',
        'observations' => [ 'result' => $fixture->result_summary( $result ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'initial_pointer_values' => [ 'id' => $before->zoom_meeting_id, 'join' => $before->zoom_join_url, 'start' => $before->zoom_start_url, 'passcode' => $before->zoom_passcode, 'created' => $before->zoom_created ], 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ) ],
        'measurements' => $fixture->measurement_summary(),
    ];
}

function meeting_zoom_run_identity_missing( Meeting_Zoom_Fixture $fixture ): array {
    $runs = [];
    foreach ( [ '', 'zzzz-!!!' ] as $identity ) {
        $db = meeting_zoom_empty_pointer_fixture( $fixture );
        $foreign = $fixture->foreign_snapshot();
        $result = $fixture->worker( [ 'effect_identity' => $identity ] );
        $error = $fixture->error( $result, 'An empty marker identity was allowed to create a Zoom meeting.' );
        $fixture->same( 'completion_effect_identity_missing', $error->get_error_code(), 'Missing marker identity returned the wrong error code.' );
        $fixture->same( 409, (int) ( $error->get_error_data()['status'] ?? 0 ), 'Missing marker identity returned the wrong status.' );
        $fixture->same( false, (bool) ( $error->get_error_data()['retryable'] ?? true ), 'Missing marker identity was marked retryable.' );
        $fixture->same( [], $fixture->http()->requests, 'Missing marker identity performed provider I/O.' );
        $fixture->same( [], $db->updates, 'Missing marker identity wrote Zoom pointers.' );
        $fixture->safe_error( $error, 'Missing marker identity error' );
        $fixture->lock_balanced( 'Missing marker identity rejection' );
        $fixture->foreign_unchanged( $foreign, 'Missing marker identity rejection' );
        $runs[] = [ 'identity_is_empty' => $identity === '', 'result' => $fixture->result_summary( $result ), 'measurements' => $fixture->measurement_summary() ];
    }
    return [ 'case' => 'identity_missing', 'observations' => $runs ];
}

function meeting_zoom_run_scoped_read_faults( Meeting_Zoom_Fixture $fixture ): array {
    $runs = [];
    foreach ( [ 'null_error', 'false', 'malformed', 'throw' ] as $mode ) {
        $db = meeting_zoom_empty_pointer_fixture( $fixture );
        $db->read_faults[2] = [ $mode ];
        $foreign = $fixture->foreign_snapshot();
        $result = $fixture->worker();
        $error = $fixture->error( $result, "Scoped pre-effect read fault {$mode} was not rejected." );
        $fixture->same( 'meeting_read_failed', $error->get_error_code(), "Scoped pre-effect read fault {$mode} returned the wrong code." );
        $fixture->same( 503, (int) ( $error->get_error_data()['status'] ?? 0 ), "Scoped pre-effect read fault {$mode} returned the wrong status." );
        $fixture->same( true, (bool) ( $error->get_error_data()['retryable'] ?? false ), "Scoped pre-effect read fault {$mode} was not retryable." );
        $fixture->same( [], $fixture->http()->requests, "Scoped pre-effect read fault {$mode} called the provider." );
        $fixture->same( [], $db->updates, "Scoped pre-effect read fault {$mode} wrote Zoom pointers." );
        $fixture->safe_error( $error, "Scoped pre-effect read fault {$mode}" );
        $fixture->lock_balanced( "Scoped pre-effect read fault {$mode}" );
        $fixture->foreign_unchanged( $foreign, "Scoped pre-effect read fault {$mode}" );
        $runs[] = [ 'fault' => $mode, 'result' => $fixture->result_summary( $result ), 'measurements' => $fixture->measurement_summary() ];
    }

    foreach ( [ 'null_error', 'false', 'malformed', 'throw' ] as $mode ) {
        $db = meeting_zoom_empty_pointer_fixture( $fixture );
        $db->read_faults[3] = [ $mode ];
        $foreign = $fixture->foreign_snapshot();
        $result = $fixture->worker();
        $error = $fixture->error( $result, "Scoped readback fault {$mode} after successful provider work was reported as complete." );
        $fixture->same( 'meeting_read_failed', $error->get_error_code(), "Scoped readback fault {$mode} returned the wrong code." );
        meeting_zoom_reconciliation_context( $fixture, $error, (int) array_key_first( $fixture->http()->meetings ), 503, true );
        $id = (string) $db->meetings[500]->zoom_meeting_id;
        $fixture->expect( $id !== '', "Readback fault {$mode} rolled back the persisted provider reference." );
        $fixture->same( 1, count( $fixture->http()->meetings ), "Readback fault {$mode} lost the committed provider meeting." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Readback fault {$mode} did not retain one provider create." );
        $retry = $fixture->worker();
        $fixture->expect( is_array( $retry ), "Retry did not converge after scoped readback fault {$mode}." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Readback recovery {$mode} created another provider meeting." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'PATCH' ) ), "Readback recovery {$mode} did not reconcile the retained provider meeting." );
        $fixture->same( $id, (string) $db->meetings[500]->zoom_meeting_id, "Readback recovery {$mode} replaced the retained provider id." );
        $fixture->lock_balanced( "Scoped readback recovery {$mode}" );
        $fixture->foreign_unchanged( $foreign, "Scoped readback recovery {$mode}" );
        $runs[] = [ 'fault' => 'readback_' . $mode, 'first_result' => $fixture->result_summary( $error ), 'retry_result' => $fixture->result_summary( $retry ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];
    }

    return [ 'case' => 'scoped_read_faults', 'observations' => $runs ];
}

function meeting_zoom_run_cas_write_faults( Meeting_Zoom_Fixture $fixture ): array {
    $runs = [];
    foreach ( [ 'false', 'null', 'malformed', 'throw' ] as $mode ) {
        $db = meeting_zoom_empty_pointer_fixture( $fixture );
        $db->update_faults = [ $mode ];
        $foreign = $fixture->foreign_snapshot();
        $result = $fixture->worker();
        $error = $fixture->error( $result, "Zoom reference write fault {$mode} was not reported." );
        $fixture->same( 'zoom_save_failed', $error->get_error_code(), "Zoom reference write fault {$mode} returned the wrong code." );
        meeting_zoom_reconciliation_context( $fixture, $error, (int) array_key_first( $fixture->http()->meetings ), 503, true );
        $fixture->same( '', (string) ( $db->meetings[500]->zoom_meeting_id ?? '' ), "Zoom reference write fault {$mode} changed the canonical provider pointer." );
        $fixture->same( 1, count( $fixture->http()->meetings ), "Zoom reference write fault {$mode} lost or duplicated the committed provider meeting." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Zoom reference write fault {$mode} did not retain exactly one create." );

        $firstId = (string) array_key_first( $fixture->http()->meetings );
        $retry = $fixture->worker();
        $fixture->expect( is_array( $retry ), "Retry did not adopt the retained Zoom meeting after {$mode} write failure." );
        $fixture->same( $firstId, (string) $db->meetings[500]->zoom_meeting_id, "Retry after {$mode} write failure adopted a different provider meeting." );
        $fixture->same( 1, count( $fixture->http()->meetings ), "Retry after {$mode} write failure duplicated remote state." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Retry after {$mode} write failure issued a second create." );
        $fixture->lock_balanced( "Zoom reference write recovery {$mode}" );
        $fixture->foreign_unchanged( $foreign, "Zoom reference write recovery {$mode}" );
        $runs[] = [ 'fault' => $mode, 'first_error' => $fixture->result_summary( $error ), 'retry_result' => $fixture->result_summary( $retry ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];
    }
    return [ 'case' => 'cas_write_faults', 'observations' => $runs ];
}

function meeting_zoom_run_create_state_conflicts( Meeting_Zoom_Fixture $fixture ): array {
    $runs = [];
    foreach ( [ 'external_url', 'date', 'group', 'numeric_passcode', 'primary_missing' ] as $drift ) {
        $db = meeting_zoom_empty_pointer_fixture( $fixture );
        if ( $drift === 'numeric_passcode' ) $db->meetings[500]->zoom_passcode = '000123';
        $foreign = $fixture->foreign_snapshot();
        $zoomFields = [ 'zoom_meeting_id', 'zoom_join_url', 'zoom_start_url', 'zoom_passcode', 'zoom_created' ];
        $originalZoomFields = array_intersect_key( (array) $db->meetings[500], array_flip( $zoomFields ) );
        $done = false;
        $fixture->http()->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $http ) use ( $db, $drift, &$done ): void {
            if ( $done || $method !== 'POST' || ! str_contains( $path, '/users/me/meetings' ) ) return;
            $done = true;
            if ( $drift === 'external_url' ) $db->meetings[500]->zoom_join_url = 'https://external.example.test/another-managed-link';
            if ( $drift === 'date' ) $db->meetings[500]->start_at = '2099-05-08 14:30:00';
            if ( $drift === 'group' ) $db->meetings[500]->group_id = 43;
            if ( $drift === 'numeric_passcode' ) $db->meetings[500]->zoom_passcode = '123';
            if ( $drift === 'primary_missing' ) unset( $db->meetings[500] );
        };
        $result = $fixture->worker();
        $error = $fixture->error( $result, "Concurrent {$drift} drift after provider create was reported as success." );
        if ( $drift === 'group' || $drift === 'primary_missing' ) {
            $fixture->same( 'meeting_not_found', $error->get_error_code(), "Post-create {$drift} loss returned the wrong scoped-read error." );
            meeting_zoom_reconciliation_context( $fixture, $error, (int) array_key_first( $fixture->http()->meetings ), 404, false );
        } else {
            $fixture->same( 'zoom_reference_conflict', $error->get_error_code(), "Post-create {$drift} drift returned the wrong conflict code." );
            meeting_zoom_reconciliation_context( $fixture, $error, (int) array_key_first( $fixture->http()->meetings ), 409, true );
        }
        $fixture->same( 1, count( $fixture->http()->meetings ), "Post-create {$drift} drift lost the committed provider meeting." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Post-create {$drift} drift did not issue exactly one provider create." );
        $fixture->same( 1, count( $db->updates ), "Post-create {$drift} drift did not make exactly one guarded reference-write attempt." );
        $fixture->same( [ 0 ], $db->update_results, "Post-create {$drift} drift did not result in a genuine failed conditional write." );
        if ( isset( $db->meetings[500] ) ) {
            $expectedZoomFields = $originalZoomFields;
            if ( $drift === 'external_url' ) $expectedZoomFields['zoom_join_url'] = 'https://external.example.test/another-managed-link';
            if ( $drift === 'numeric_passcode' ) $expectedZoomFields['zoom_passcode'] = '123';
            $actualZoomFields = array_intersect_key( (array) $db->meetings[500], array_flip( $zoomFields ) );
            $fixture->same( $expectedZoomFields, $actualZoomFields, "Post-create {$drift} compare-and-set overwrote or normalized a concurrent Zoom reference." );
        }
        if ( $drift === 'external_url' ) $fixture->same( 'https://external.example.test/another-managed-link', (string) $db->meetings[500]->zoom_join_url, 'CAS overwrote a concurrently persisted external Zoom URL.' );
        if ( $drift === 'date' ) $fixture->same( '2099-05-08 14:30:00', (string) $db->meetings[500]->start_at, 'CAS overwrote a concurrently changed meeting date.' );
        if ( $drift === 'group' ) $fixture->same( 43, (int) $db->meetings[500]->group_id, 'CAS overwrote a concurrently changed meeting group.' );
        if ( $drift === 'primary_missing' ) $fixture->expect( ! isset( $db->meetings[500] ), 'Post-create recovery recreated a deleted canonical meeting.' );
        $fixture->safe_error( $error, "Post-create {$drift} reconciliation error" );
        $fixture->lock_balanced( "Post-create {$drift} conflict" );
        $fixture->foreign_unchanged( $foreign, "Post-create {$drift} conflict" );
        $runs[] = [ 'drift' => $drift, 'result' => $fixture->result_summary( $error ), 'meeting' => isset( $db->meetings[500] ) ? $fixture->meeting_summary( $db->meetings[500] ) : null, 'retained_remote_count' => count( $fixture->http()->meetings ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];
    }
    return [ 'case' => 'create_state_conflicts', 'observations' => $runs ];
}

function meeting_zoom_seed_owned_meeting( Meeting_Zoom_Fixture $fixture, string $id = '9400000099' ): Meeting_Zoom_Fixture_DB {
    $db = $fixture->seed( [
        'zoom_meeting_id' => $id,
        'zoom_join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
        'zoom_start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
        'zoom_passcode' => 'fixture-sensitive-password',
        'zoom_created' => 1,
    ] );
    meeting_zoom_seed_provider_meeting( $fixture, $id );
    return $db;
}

function meeting_zoom_run_existing_meeting_lease_losses( Meeting_Zoom_Fixture $fixture ): array {
    $runs = [];

    $db = meeting_zoom_seed_owned_meeting( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $before = clone $db->meetings[500];
    $beforeUpdate = $fixture->worker( [], static function() use ( $fixture ): bool { return $fixture->lease_guard_calls < 3; } );
    $error = $fixture->error( $beforeUpdate, 'Lease loss before Zoom update reached the provider.' );
    $fixture->same( 'completion_lease_lost', $error->get_error_code(), 'Pre-update lease loss returned the wrong error.' );
    $fixture->same( 409, (int) ( $error->get_error_data()['status'] ?? 0 ), 'Pre-update lease loss returned the wrong status.' );
    $fixture->same( true, (bool) ( $error->get_error_data()['retryable'] ?? false ), 'Pre-update lease loss was not retryable.' );
    $fixture->same( [], $fixture->http()->requests, 'Pre-update lease loss performed provider I/O.' );
    $fixture->same( [], $db->updates, 'Pre-update lease loss wrote local references.' );
    $fixture->same( (array) $before, (array) $db->meetings[500], 'Pre-update lease loss changed the canonical row.' );
    $fixture->safe_error( $error, 'Pre-update lease loss' );
    $fixture->lock_balanced( 'Pre-update lease loss' );
    $fixture->foreign_unchanged( $foreign, 'Pre-update lease loss' );
    $runs[] = [ 'stage' => 'before_update', 'result' => $fixture->result_summary( $error ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'measurements' => $fixture->measurement_summary() ];

    $db = meeting_zoom_seed_owned_meeting( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $updateId = (string) $db->meetings[500]->zoom_meeting_id;
    $fixture->http()->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $http ) use ( $db ): void {
        if ( $method === 'PATCH' && str_contains( $path, '/meetings/' ) ) $db->meetings[500]->start_at = '2099-05-08 14:30:00';
    };
    $afterUpdate = $fixture->worker();
    $error = $fixture->error( $afterUpdate, 'Zoom update drift was reported as complete.' );
    $fixture->same( 'zoom_reference_conflict', $error->get_error_code(), 'Zoom update state drift returned the wrong error.' );
    meeting_zoom_reconciliation_context( $fixture, $error, (int) $updateId, 409, true );
    $fixture->same( '2099-05-08 14:30:00', (string) $db->meetings[500]->start_at, 'Post-PATCH verification overwrote a concurrent date change.' );
    $fixture->same( $updateId, (string) $db->meetings[500]->zoom_meeting_id, 'Post-PATCH drift replaced the durable Zoom id.' );
    $patches = array_values( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'PATCH' ) );
    $fixture->same( 1, count( $patches ), 'Post-PATCH drift did not retain exactly one provider update.' );
    $fixture->same( [], $db->updates, 'Existing Zoom update drift issued an unrelated canonical pointer write.' );
    $fixture->lock_balanced( 'Post-PATCH drift' );
    $fixture->foreign_unchanged( $foreign, 'Post-PATCH drift' );
    $runs[] = [ 'stage' => 'after_update_state_drift', 'result' => $fixture->result_summary( $error ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];

    // A same-schedule title change while PATCH is in flight fails closed. The
    // next attempt uses the fresh canonical title and converges on the same ID.
    $db = meeting_zoom_seed_owned_meeting( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $updateId = (string) $db->meetings[500]->zoom_meeting_id;
    $fixture->http()->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $http ) use ( $db ): void {
        if ( $method !== 'PATCH' || ! str_contains( $path, '/meetings/' ) ) return;
        $db->meetings[500]->title = 'Concurrent title winner during owned PATCH';
        $http->after_request = null;
    };
    $inFlightTitle = $fixture->worker();
    $error = $fixture->error( $inFlightTitle, 'An owned-reference metadata race was reported as complete.' );
    $fixture->same( 'zoom_reference_conflict', $error->get_error_code(), 'Owned metadata drift during PATCH returned the wrong error.' );
    meeting_zoom_reconciliation_context( $fixture, $error, (int) $updateId, 409, true );
    $fixture->same( 'Concurrent title winner during owned PATCH', (string) $db->meetings[500]->title, 'Owned metadata drift overwrote the live canonical title.' );
    $fixture->same( $updateId, (string) $db->meetings[500]->zoom_meeting_id, 'Owned metadata drift replaced the provider ID.' );
    $fixture->same( [], $db->updates, 'Owned metadata drift issued a local pointer write after the fresh post-provider read found a concurrent winner.' );
    $fixture->lock_balanced( 'Owned metadata race failure' );
    $retry = $fixture->worker();
    $fixture->expect( is_array( $retry ) && 'complete' === ( $retry['status'] ?? '' ), 'Owned metadata race retry did not complete.' );
    $fixture->same( $updateId, (string) $db->meetings[500]->zoom_meeting_id, 'Owned metadata race retry changed the provider ID.' );
    $fixture->same( 'Concurrent title winner during owned PATCH', (string) ( $fixture->http()->meetings[$updateId]['topic'] ?? '' ), 'Owned metadata race retry did not restore the current canonical title remotely.' );
    $fixture->same( 0, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Owned metadata race retry created another Zoom meeting.' );
    $fixture->same( 2, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'PATCH' ) ), 'Owned metadata race failure and retry did not each PATCH the canonical projection.' );
    $fixture->lock_balanced( 'Owned metadata race retry' );
    $fixture->foreign_unchanged( $foreign, 'Owned metadata race retry' );
    $runs[] = [ 'stage' => 'after_update_title_drift_retry', 'first_error' => $fixture->result_summary( $error ), 'retry_result' => $fixture->result_summary( $retry ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];

    $db = meeting_zoom_seed_owned_meeting( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $beforeUpdate = clone $db->meetings[500];
    $afterUpdateLease = $fixture->worker( [], static function() use ( $fixture ): bool { return $fixture->lease_guard_calls < 4; } );
    $error = $fixture->error( $afterUpdateLease, 'Lease loss after successful Zoom PATCH was not surfaced.' );
    $fixture->same( 'completion_lease_lost', $error->get_error_code(), 'Post-update lease loss returned the wrong error.' );
    meeting_zoom_reconciliation_context( $fixture, $error, (int) $beforeUpdate->zoom_meeting_id, 409, true );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'PATCH' ) ), 'Post-update lease loss did not retain the completed provider PATCH.' );
    $fixture->same( (array) $beforeUpdate, (array) $db->meetings[500], 'Post-update lease loss persisted state after its guard failed.' );
    $fixture->same( [], $db->updates, 'Post-update lease loss wrote the canonical reference row.' );
    $fixture->lock_balanced( 'Post-update lease loss' );
    $fixture->foreign_unchanged( $foreign, 'Post-update lease loss' );
    $runs[] = [ 'stage' => 'after_update_lease_loss', 'result' => $fixture->result_summary( $error ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];

    return [ 'case' => 'existing_meeting_lease_losses', 'observations' => $runs ];
}

function meeting_zoom_run_create_lease_losses( Meeting_Zoom_Fixture $fixture ): array {
    $db = meeting_zoom_empty_pointer_fixture( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $beforeCreate = $fixture->worker( [], static function() use ( $fixture ): bool { return $fixture->lease_guard_calls < 3; } );
    $error = $fixture->error( $beforeCreate, 'Lease loss before Zoom create reached the provider.' );
    $fixture->same( 'completion_lease_lost', $error->get_error_code(), 'Pre-create lease loss returned the wrong error.' );
    $fixture->same( 0, count( $fixture->http()->requests ), 'Pre-create lease loss performed provider I/O.' );
    $fixture->same( [], $db->updates, 'Pre-create lease loss wrote Zoom pointers.' );
    $fixture->safe_error( $error, 'Pre-create lease loss' );
    $fixture->lock_balanced( 'Pre-create lease loss' );
    $fixture->foreign_unchanged( $foreign, 'Pre-create lease loss' );
    $beforeRun = [ 'result' => $fixture->result_summary( $error ), 'measurements' => $fixture->measurement_summary() ];

    $db = meeting_zoom_empty_pointer_fixture( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $afterCreate = $fixture->worker( [], static function() use ( $fixture ): bool { return $fixture->lease_guard_calls < 4; } );
    $error = $fixture->error( $afterCreate, 'Lease loss after a successful Zoom POST was not surfaced.' );
    $fixture->same( 'completion_lease_lost', $error->get_error_code(), 'Post-create lease loss returned the wrong error.' );
    $firstId = (int) array_key_first( $fixture->http()->meetings );
    meeting_zoom_reconciliation_context( $fixture, $error, $firstId, 409, true );
    $fixture->same( '', (string) ( $db->meetings[500]->zoom_meeting_id ?? '' ), 'Post-create lease loss wrote the canonical pointer after the guard failed.' );
    $fixture->same( 1, count( $fixture->http()->meetings ), 'Post-create lease loss lost the remote Zoom meeting.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Post-create lease loss did not retain exactly one POST.' );
    $fixture->safe_error( $error, 'Post-create lease loss' );
    $fixture->lock_balanced( 'Post-create lease loss' );
    $retry = $fixture->worker();
    $fixture->expect( is_array( $retry ), 'Retry did not adopt the remotely created Zoom meeting after lease loss.' );
    $fixture->same( (string) $firstId, (string) $db->meetings[500]->zoom_meeting_id, 'Retry after lease loss did not adopt the exact retained provider id.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'Retry after lease loss issued a duplicate provider POST.' );
    $fixture->same( 1, count( $fixture->http()->meetings ), 'Retry after lease loss duplicated provider state.' );
    $fixture->lock_balanced( 'Post-create lease-loss retry' );
    $fixture->foreign_unchanged( $foreign, 'Post-create lease-loss retry' );
    $afterCreateError = $error;
    $afterCreateRetry = $retry;
    $afterCreateObservation = [
        'meeting' => $fixture->meeting_summary( $db->meetings[500] ),
        'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ),
        'measurements' => $fixture->measurement_summary(),
    ];

    // A title update during first POST must preserve the winner, retain the
    // created remote resource, and let the stable marker adopt it on retry.
    $db = meeting_zoom_empty_pointer_fixture( $fixture );
    $foreign = $fixture->foreign_snapshot();
    $fixture->http()->after_request = static function( string $method, string $path, array $body, Meeting_Zoom_Fixture_HTTP $http ) use ( $db ): void {
        if ( $method !== 'POST' || ! str_contains( $path, '/users/' ) ) return;
        $db->meetings[500]->title = 'Concurrent title winner during first create';
        $http->after_request = null;
    };
    $createRace = $fixture->worker();
    $raceError = $fixture->error( $createRace, 'A new-reference metadata race after POST was reported as complete.' );
    $raceId = (int) array_key_first( $fixture->http()->meetings );
    meeting_zoom_reconciliation_context( $fixture, $raceError, $raceId, 409, true );
    $fixture->same( 'Concurrent title winner during first create', (string) $db->meetings[500]->title, 'New-reference metadata drift overwrote the live canonical title.' );
    $fixture->same( '', (string) $db->meetings[500]->zoom_meeting_id, 'New-reference metadata drift wrote the local Zoom pointer.' );
    $fixture->same( 1, count( $fixture->http()->meetings ), 'New-reference metadata drift lost the committed provider effect.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'New-reference metadata drift did not retain exactly one POST.' );
    $fixture->same( 1, count( $db->updates ), 'New-reference metadata drift did not make one guarded reference-write attempt.' );
    $fixture->same( [ 0 ], $db->update_results, 'New-reference metadata drift did not fail the submitted compare-and-set against the concurrent title.' );
    $fixture->lock_balanced( 'New-reference metadata race failure' );
    $markerIntent = $fixture->intent();
    $expectedMarker = 'IARF-PUBLISH:' . substr( preg_replace( '/[^a-f0-9]/i', '', (string) $markerIntent['effect_identity'] ), 0, 64 );
    $fixture->same( $expectedMarker, (string) ( $fixture->http()->meetings[(string) $raceId]['agenda'] ?? '' ), 'New-reference metadata retry lost its immutable poll marker.' );
    $raceRetry = $fixture->worker();
    $fixture->expect( is_array( $raceRetry ) && 'complete' === ( $raceRetry['status'] ?? '' ), 'New-reference metadata race retry did not complete.' );
    $fixture->same( (string) $raceId, (string) $db->meetings[500]->zoom_meeting_id, 'New-reference metadata race retry did not adopt its original provider ID.' );
    $fixture->same( 'Concurrent title winner during first create', (string) ( $fixture->http()->meetings[(string) $raceId]['topic'] ?? '' ), 'New-reference metadata retry did not project the current canonical title.' );
    $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), 'New-reference metadata retry issued a duplicate POST.' );
    $fixture->lock_balanced( 'New-reference metadata race retry' );
    $fixture->foreign_unchanged( $foreign, 'New-reference metadata race retry' );

    return [ 'case' => 'create_lease_losses', 'observations' => [ 'before_create' => $beforeRun, 'after_create' => [ 'first_error' => $fixture->result_summary( $afterCreateError ), 'retry_result' => $fixture->result_summary( $afterCreateRetry ) ] + $afterCreateObservation, 'metadata_race' => [ 'first_error' => $fixture->result_summary( $raceError ), 'retry_result' => $fixture->result_summary( $raceRetry ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ] ] ];
}

function meeting_zoom_run_missing_remote_update( Meeting_Zoom_Fixture $fixture ): array {
    $db = $fixture->seed( [
        'zoom_meeting_id' => '9400000099',
        'zoom_join_url' => 'https://zoom.example.test/join/fixture-sensitive-join',
        'zoom_start_url' => 'https://zoom.example.test/start/fixture-sensitive-start',
        'zoom_passcode' => 'fixture-sensitive-password',
        'zoom_created' => 1,
    ] );
    $before = clone $db->meetings[500];
    $foreign = $fixture->foreign_snapshot();
    $effectCallbacks = 0;
    $fixture->http()->after_request = static function() use ( &$effectCallbacks ): void { $effectCallbacks++; };
    $result = $fixture->worker();
    $error = $fixture->error( $result, 'Unknown provider meeting id received a successful PATCH response.' );
    $fixture->same( 'zoom_update_failed', $error->get_error_code(), 'Unknown provider meeting id returned the wrong provider error code.' );
    $fixture->same( 404, (int) ( $error->get_error_data()['zoom_status'] ?? 0 ), 'Unknown provider meeting id did not return a realistic HTTP 404.' );
    $fixture->same( false, (bool) ( $error->get_error_data()['retryable'] ?? true ), 'Permanent provider 404 was incorrectly marked retryable.' );
    $fixture->same( true, (bool) ( $error->get_error_data()['reconciliation_required'] ?? false ), 'Unknown provider meeting id omitted durable source reconciliation context.' );
    $fixture->same( 500, (int) ( $error->get_error_data()['meeting_id'] ?? 0 ), 'Unknown provider meeting id omitted the canonical meeting id.' );
    $fixture->same( 42, (int) ( $error->get_error_data()['group_id'] ?? 0 ), 'Unknown provider meeting id omitted the canonical group id.' );
    $fixture->same( '9400000099', (string) ( $error->get_error_data()['zoom_meeting_id'] ?? '' ), 'Unknown provider meeting id omitted the retained provider reference.' );
    $fixture->same( (array) $before, (array) $db->meetings[500], 'Unknown provider PATCH changed canonical meeting state.' );
    $fixture->same( [], $db->updates, 'Unknown provider PATCH wrote canonical state.' );
    $fixture->same( [], $fixture->http()->meetings, 'Unknown provider PATCH created remote state.' );
    $fixture->same( 1, count( $fixture->http()->requests ), 'Unknown provider PATCH made extra HTTP requests.' );
    $fixture->same( 'PATCH', $fixture->http()->requests[0]['method'], 'Unknown provider update did not target the PATCH route.' );
    $fixture->same( 0, $effectCallbacks, 'Unknown provider PATCH ran a successful-effect callback.' );
    $fixture->safe_error( $error, 'Unknown provider meeting error' );
    $fixture->lock_balanced( 'Unknown provider meeting id' );
    $fixture->foreign_unchanged( $foreign, 'Unknown provider meeting id' );
    return [ 'case' => 'missing_remote_update', 'observations' => [ 'result' => $fixture->result_summary( $error ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'effect_callbacks' => $effectCallbacks ], 'measurements' => $fixture->measurement_summary() ];
}

function meeting_zoom_run_provider_ambiguity( Meeting_Zoom_Fixture $fixture ): array {
    $runs = [];
    $plans = [
        'wp_error_after_effect' => [
            'mode' => 'wp_error',
            'error' => new WP_Error( 'fixture_provider_transport', 'The provider transport ended after its request may have been accepted.', [ 'status' => 503, 'retryable' => true ] ),
        ],
        'throw_after_effect' => [ 'mode' => 'throw', 'message' => 'Fixture private provider exception.' ],
        'malformed_id' => [
            'response' => meeting_zoom_http_response( 201, [ 'id' => 0, 'join_url' => 'https://zoom.example.test/join/fixture-sensitive-join' ] ),
        ],
        'malformed_join' => [
            'response' => meeting_zoom_http_response( 201, [ 'id' => 9400000001, 'join_url' => '' ] ),
        ],
    ];
    foreach ( $plans as $name => $plan ) {
        $db = meeting_zoom_empty_pointer_fixture( $fixture );
        $foreign = $fixture->foreign_snapshot();
        $plan['path_contains'] = '/users/me/meetings';
        $fixture->http()->plan( 'POST', $plan );
        $result = $fixture->worker();
        $error = $fixture->error( $result, "Ambiguous or malformed provider outcome {$name} was reported as complete." );
        $fixture->same( 503, (int) ( $error->get_error_data()['status'] ?? 0 ), "Provider outcome {$name} returned the wrong status." );
        $fixture->same( true, (bool) ( $error->get_error_data()['retryable'] ?? false ), "Provider outcome {$name} was not retryable." );
        $fixture->same( true, (bool) ( $error->get_error_data()['reconciliation_required'] ?? false ), "Provider outcome {$name} omitted reconciliation context." );
        $fixture->same( 500, (int) ( $error->get_error_data()['meeting_id'] ?? 0 ), "Provider outcome {$name} omitted the source meeting id." );
        $fixture->same( 42, (int) ( $error->get_error_data()['group_id'] ?? 0 ), "Provider outcome {$name} omitted the source group id." );
        if ( $name === 'wp_error_after_effect' ) {
            $fixture->same( 'fixture_provider_transport', $error->get_error_code(), 'Raw provider WP_Error code was not preserved.' );
            $fixture->same( 'The provider transport ended after its request may have been accepted.', $error->get_error_message(), 'Raw provider WP_Error message was not preserved.' );
        } elseif ( $name === 'throw_after_effect' ) {
            $fixture->same( 'zoom_provider_failed', $error->get_error_code(), 'Provider Throwable was not converted to the generic safe error.' );
            $fixture->same( 'Zoom could not complete the meeting request.', $error->get_error_message(), 'Provider Throwable leaked or changed the generic error message.' );
        } else {
            $fixture->same( 'zoom_response_invalid', $error->get_error_code(), "Malformed provider outcome {$name} returned the wrong code." );
        }
        $fixture->safe_error( $error, "Provider outcome {$name}" );
        $fixture->same( '', (string) ( $db->meetings[500]->zoom_meeting_id ?? '' ), "Provider outcome {$name} wrote a partial local reference." );
        $fixture->same( 1, count( $fixture->http()->meetings ), "Provider outcome {$name} did not retain exactly one remote meeting." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Provider outcome {$name} did not persist one POST attempt." );

        $retry = $fixture->worker();
        $fixture->expect( is_array( $retry ), "Same-marker retry did not recover after provider outcome {$name}." );
        $remoteId = (string) array_key_first( $fixture->http()->meetings );
        $fixture->same( $remoteId, (string) $db->meetings[500]->zoom_meeting_id, "Same-marker retry adopted the wrong remote id after {$name}." );
        $fixture->same( 1, count( $fixture->http()->meetings ), "Same-marker retry duplicated provider state after {$name}." );
        $fixture->same( 1, count( array_filter( $fixture->http()->requests, static fn( array $r ): bool => $r['method'] === 'POST' ) ), "Same-marker retry issued a second POST after {$name}." );
        $fixture->lock_balanced( "Provider ambiguity recovery {$name}" );
        $fixture->foreign_unchanged( $foreign, "Provider ambiguity recovery {$name}" );
        $runs[] = [ 'fault' => $name, 'first_error' => $fixture->result_summary( $error ), 'retry_result' => $fixture->result_summary( $retry ), 'meeting' => $fixture->meeting_summary( $db->meetings[500] ), 'provider_requests' => meeting_zoom_provider_request_summary( $fixture->http() ), 'measurements' => $fixture->measurement_summary() ];
    }
    return [ 'case' => 'provider_ambiguity', 'observations' => $runs ];
}

function meeting_zoom_scrub_fixture_output( mixed $value ): mixed {
    $secrets = [
        'https://zoom.example.test/join/fixture-sensitive-join',
        'https://zoom.example.test/start/fixture-sensitive-start',
        'fixture-sensitive-password',
        'Fixture private scoped SQL diagnostic.',
        'Fixture private update SQL diagnostic.',
        'Fixture private provider exception.',
        'fixture-config-secret-never-output',
    ];
    if ( is_string( $value ) ) return str_replace( $secrets, '[redacted fixture value]', $value );
    if ( is_array( $value ) ) {
        foreach ( $value as $key => $item ) $value[$key] = meeting_zoom_scrub_fixture_output( $item );
    }
    return $value;
}

$meetingZoomFixture = new Meeting_Zoom_Fixture( $meetingZoomRoot );
$meetingZoomCurrentCase = 'bootstrap';
try {
    $meetingZoomFixture->load_services();
    $meetingZoomCases = [
        'healthy' => 'meeting_zoom_run_healthy',
        'zero_write' => 'meeting_zoom_run_zero_write',
        'direct_create' => 'meeting_zoom_run_direct_create',
        'external_join_complete' => 'meeting_zoom_run_external_join_complete',
        'fresh_pointer_adoption' => 'meeting_zoom_run_fresh_pointer_adoption',
        'lock_busy' => 'meeting_zoom_run_lock_busy',
        'legacy_nulls' => 'meeting_zoom_run_legacy_nulls',
        'identity_missing' => 'meeting_zoom_run_identity_missing',
        'scoped_read_faults' => 'meeting_zoom_run_scoped_read_faults',
        'cas_write_faults' => 'meeting_zoom_run_cas_write_faults',
        'create_state_conflicts' => 'meeting_zoom_run_create_state_conflicts',
        'existing_meeting_lease_losses' => 'meeting_zoom_run_existing_meeting_lease_losses',
        'create_lease_losses' => 'meeting_zoom_run_create_lease_losses',
        'missing_remote_update' => 'meeting_zoom_run_missing_remote_update',
        'provider_ambiguity' => 'meeting_zoom_run_provider_ambiguity',
    ];
    if ( $meetingZoomCase === 'all' ) {
        $meetingZoomSelectedCases = array_keys( $meetingZoomCases );
    } else {
        $meetingZoomSelectedCases = [ $meetingZoomCase ];
    }
    $meetingZoomResults = [];
    foreach ( $meetingZoomSelectedCases as $meetingZoomCurrentCase ) {
        if ( ! array_key_exists( $meetingZoomCurrentCase, $meetingZoomCases ) ) {
            throw new RuntimeException( 'Unknown Meeting Zoom fixture case selector.' );
        }
        $function = $meetingZoomCases[$meetingZoomCurrentCase];
        $meetingZoomResults[] = $function( $meetingZoomFixture );
    }
    echo wp_json_encode( [
        'ok' => true,
        'root' => $meetingZoomRoot,
        'cases' => $meetingZoomResults,
        'assertions' => $meetingZoomFixture->assertions,
    ], JSON_UNESCAPED_SLASHES ) . "\n";
} catch ( Meeting_Zoom_Fixture_Failure $failure ) {
    echo wp_json_encode( meeting_zoom_scrub_fixture_output( [
        'ok' => false,
        'root' => $meetingZoomRoot,
        'case' => $meetingZoomCurrentCase,
        'assertions' => $meetingZoomFixture->assertions,
        'error' => $failure->getMessage(),
        'evidence' => $failure->evidence,
    ] ), JSON_UNESCAPED_SLASHES ) . "\n";
    exit( 1 );
} catch ( Throwable $throwable ) {
    echo wp_json_encode( meeting_zoom_scrub_fixture_output( [
        'ok' => false,
        'root' => $meetingZoomRoot,
        'case' => $meetingZoomCurrentCase,
        'assertions' => $meetingZoomFixture->assertions,
        'error' => get_class( $throwable ) . ': ' . $throwable->getMessage(),
    ] ), JSON_UNESCAPED_SLASHES ) . "\n";
    exit( 1 );
}
