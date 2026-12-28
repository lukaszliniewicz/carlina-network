<?php
declare(strict_types=1);

/**
 * Fixed contract for the actual LocalizationService revision-read facade.
 *
 * This strict wpdb double records the narrow SQL used by revision reads and
 * advances. It is not a SQL engine, transaction simulator, or WordPress test.
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );

if ( ! class_exists( 'WP_Error' ) ) {
    final class WP_Error {
        private string $code;
        private string $message;
        private $data;

        public function __construct( string $code = '', string $message = '', $data = null ) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
        }

        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}

if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: ''; }
}

if ( ! function_exists( 'do_action' ) ) {
    function do_action( ...$arguments ): void {
        global $wpdb;
        $GLOBALS['iarf_revision_read_hooks'][] = [
            'hook' => (string) ( $arguments[0] ?? '' ),
            'args' => array_slice( $arguments, 1 ),
            'state' => $wpdb instanceof IARF_Revision_Read_DB ? $wpdb->state() : null,
        ];
    }
}

const IARF_REVISION_READ_RECORD_SQL = 'SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM wp_iarf_lms_courses WHERE id = %d';
const IARF_REVISION_READ_ADVANCE_SQL = "UPDATE wp_iarf_lms_courses SET content_revision = content_revision + 1, updated_at = UTC_TIMESTAMP(), sync_state = %s, publication_state = CASE WHEN status = 'published' AND published_revision_id > 0 THEN 'published' ELSE 'draft' END WHERE id = %d";
const IARF_REVISION_READ_SCALAR_SQL = 'SELECT content_revision FROM wp_iarf_lms_courses WHERE id = %d';

final class IARF_Revision_Read_DB {
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $courses = [];
    public array $prepared_calls = [];
    public array $operations = [];
    public array $unknown_operations = [];
    private array $config;
    private ?array $pending_prepare = null;

    public function __construct( array $config = [] ) {
        $this->config = $config;
        $revision = array_key_exists( 'initial_revision', $config ) ? $config['initial_revision'] : 8;
        $this->courses = [
            9 => [
                'id' => 9,
                'source_language' => 'en',
                'content_revision' => $revision,
                'published_revision_id' => 41,
                'publication_state' => 'published',
                'sync_state' => 'clean',
                'status' => 'published',
                'type' => 'self-paced',
                'title' => 'Course nine',
                'description' => 'Course nine body',
                'sentinel' => 'course-nine-row',
            ],
            10 => [
                'id' => 10,
                'source_language' => 'fr',
                'content_revision' => 3,
                'published_revision_id' => 17,
                'publication_state' => 'published',
                'sync_state' => 'clean',
                'status' => 'published',
                'type' => 'self-paced',
                'title' => 'Foreign course',
                'description' => 'Foreign course body',
                'sentinel' => 'foreign-course-row',
            ],
        ];
    }

    private function reject( string $message ): never {
        $this->unknown_operations[] = $message;
        throw new RuntimeException( $message );
    }

    public function prepare( string $query, ...$arguments ): string {
        if ( null !== $this->pending_prepare ) $this->reject( 'prepare called before the prior query was consumed' );
        $bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
        $index = 0;
        $prepared = preg_replace_callback( '/%([ds])/', static function( array $match ) use ( $bindings, &$index ): string {
            if ( ! array_key_exists( $index, $bindings ) ) throw new RuntimeException( 'Too few prepared bindings.' );
            $value = $bindings[$index++];
            if ( 'd' === $match[1] ) return (string) (int) $value;
            return "'" . str_replace( "'", "''", (string) $value ) . "'";
        }, $query );
        if ( ! is_string( $prepared ) || $index !== count( $bindings ) ) $this->reject( 'Unsupported placeholder or prepared binding count.' );
        $call = [ 'sql' => $query, 'bindings' => $bindings ];
        $this->prepared_calls[] = $call;
        $this->pending_prepare = $call + [ 'prepared_sql' => $prepared ];
        return $prepared;
    }

    private function consume( string $query, string $method ): array {
        if ( null === $this->pending_prepare ) $this->reject( $method . ' received SQL that was not prepared' );
        $pending = $this->pending_prepare;
        $this->pending_prepare = null;
        if ( $pending['prepared_sql'] !== $query ) $this->reject( 'Prepared SQL changed before execution.' );
        return $pending;
    }

    private function selected_course_row( int $course_id ): ?object {
        if ( ! isset( $this->courses[$course_id] ) ) return null;
        $fields = [ 'id', 'source_language', 'content_revision', 'published_revision_id', 'publication_state', 'sync_state' ];
        return (object) array_intersect_key( $this->courses[$course_id], array_flip( $fields ) );
    }

    private function record_operation( string $method, array $pending, $result ): void {
        $this->operations[] = [
            'method' => $method,
            'sql' => $pending['sql'],
            'prepared_sql' => $pending['prepared_sql'],
            'bindings' => $pending['bindings'],
            'result' => is_object( $result ) ? (array) $result : $result,
            'last_error' => $this->last_error,
        ];
    }

    public function get_row( string $query, $output = null ) {
        $this->last_error = '';
        $pending = $this->consume( $query, 'get_row' );
        $locked_sql = IARF_REVISION_READ_RECORD_SQL . ' FOR UPDATE';
        if ( ! in_array( $pending['sql'], [ IARF_REVISION_READ_RECORD_SQL, $locked_sql ], true ) || 1 !== count( $pending['bindings'] ) ) {
            $this->reject( 'Unknown get_row SQL or bindings.' );
        }
        $course_id = (int) $pending['bindings'][0];
        $mode = $this->config['read_mode'] ?? '';
        if ( 'null_error' === $mode ) {
            $this->last_error = 'Fixture revision read failed.';
            $result = null;
        } elseif ( 'object_error' === $mode ) {
            $this->last_error = 'Fixture revision read failed after returning a row.';
            $result = $this->selected_course_row( $course_id );
        } else {
            $result = $this->selected_course_row( $course_id );
        }
        $this->record_operation( 'get_row', $pending, $result );
        return $result;
    }

    public function get_var( string $query ) {
        $this->last_error = '';
        $pending = $this->consume( $query, 'get_var' );
        if ( IARF_REVISION_READ_SCALAR_SQL !== $pending['sql'] || 1 !== count( $pending['bindings'] ) ) {
            $this->reject( 'Unknown get_var SQL or bindings.' );
        }
        $course_id = (int) $pending['bindings'][0];
        $result = $this->courses[$course_id]['content_revision'] ?? null;
        if ( array_key_exists( 'scalar_result', $this->config ) ) $result = $this->config['scalar_result'];
        if ( ! empty( $this->config['scalar_error'] ) ) $this->last_error = 'Fixture scalar revision read failed.';
        $this->record_operation( 'get_var', $pending, $result );
        return $result;
    }

    public function query( string $query ) {
        $this->last_error = '';
        $pending = $this->consume( $query, 'query' );
        if ( IARF_REVISION_READ_ADVANCE_SQL !== $pending['sql'] || 2 !== count( $pending['bindings'] ) ) {
            $this->reject( 'Unknown update SQL or bindings.' );
        }
        [ $sync_state, $course_id ] = $pending['bindings'];
        $result = array_key_exists( 'update_result', $this->config ) ? $this->config['update_result'] : 1;
        if ( false !== $result && 0 !== $result && isset( $this->courses[(int) $course_id] ) ) {
            ++$this->courses[(int) $course_id]['content_revision'];
            $this->courses[(int) $course_id]['sync_state'] = (string) $sync_state;
            $course = $this->courses[(int) $course_id];
            $this->courses[(int) $course_id]['publication_state'] = 'published' === $course['status'] && (int) $course['published_revision_id'] > 0 ? 'published' : 'draft';
        }
        $this->record_operation( 'query', $pending, $result );
        return $result;
    }

    public function state(): array {
        $courses = $this->courses;
        ksort( $courses );
        return [ 'courses' => $courses ];
    }

    public function prepared_queries_consumed(): bool { return null === $this->pending_prepare; }
}

function iarf_revision_read_services( string $service_dir ): void {
    $path = rtrim( $service_dir, '/' ) . '/class-localization-service.php';
    if ( ! is_file( $path ) ) throw new RuntimeException( 'Missing LocalizationService: ' . $path );
    require_once $path;
}

function iarf_revision_read_row_sql( bool $locked = false ): string {
    return IARF_REVISION_READ_RECORD_SQL . ( $locked ? ' FOR UPDATE' : '' );
}

function iarf_revision_read_expected_row( array $row ): array {
    return array_intersect_key( $row, array_flip( [ 'id', 'source_language', 'content_revision', 'published_revision_id', 'publication_state', 'sync_state' ] ) );
}

function iarf_revision_read_error_shape( $result ): ?array {
    if ( ! is_wp_error( $result ) ) return null;
    return [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ];
}

function iarf_revision_read_case_map(): array {
    return [
        'assert_healthy_unlocked' => [ 'operation' => 'assert', 'course_id' => 9, 'expected_revision' => 8, 'expected' => [ 'result' => true ] ],
        'assert_healthy_locked' => [ 'operation' => 'assert', 'course_id' => 9, 'expected_revision' => 8, 'lock' => true, 'expected' => [ 'result' => true ] ],
        'assert_zero_revision' => [ 'operation' => 'assert', 'course_id' => 9, 'initial_revision' => 0, 'expected_revision' => 0, 'expected' => [ 'result' => true ] ],
        'assert_missing_course' => [ 'operation' => 'assert', 'course_id' => 999, 'expected_revision' => 8, 'expected' => [ 'error' => 'course_not_found', 'data' => [ 'status' => 404 ] ] ],
        'assert_expected_revision_required' => [ 'operation' => 'assert', 'course_id' => 9, 'expected_revision' => null, 'expected' => [ 'error' => 'expected_revision_required', 'data' => [ 'status' => 428, 'content_revision' => 8 ] ] ],
        'assert_conflict_exact_data' => [ 'operation' => 'assert', 'course_id' => 9, 'expected_revision' => 7, 'expected' => [ 'error' => 'course_revision_conflict', 'data' => [ 'status' => 409, 'expected_revision' => 7, 'content_revision' => 8 ] ] ],
        'assert_failed_read_null_error' => [ 'operation' => 'assert', 'course_id' => 9, 'expected_revision' => 8, 'read_mode' => 'null_error', 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'assert_stale_row_with_error' => [ 'operation' => 'assert', 'course_id' => 9, 'expected_revision' => 8, 'read_mode' => 'object_error', 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'languages_failed_initial_read' => [ 'operation' => 'languages', 'course_id' => 9, 'read_mode' => 'null_error', 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'languages_missing_initial_course' => [ 'operation' => 'languages', 'course_id' => 999, 'expected' => [ 'error' => 'course_not_found', 'data' => [ 'status' => 404 ] ] ],
        'advance_successful_update' => [ 'operation' => 'advance', 'course_id' => 9, 'expected' => [ 'result' => 9 ] ],
        'advance_zero_update' => [ 'operation' => 'advance', 'course_id' => 9, 'update_result' => 0, 'expected' => [ 'result' => 8 ] ],
        'advance_update_false' => [ 'operation' => 'advance', 'course_id' => 9, 'update_result' => false, 'expected' => [ 'error' => 'course_revision_failed', 'data' => [ 'status' => 500 ] ] ],
        'advance_scalar_null' => [ 'operation' => 'advance', 'course_id' => 9, 'scalar_result' => null, 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'advance_scalar_null_error' => [ 'operation' => 'advance', 'course_id' => 9, 'scalar_result' => null, 'scalar_error' => true, 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'advance_scalar_false' => [ 'operation' => 'advance', 'course_id' => 9, 'scalar_result' => false, 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'advance_scalar_value_with_error' => [ 'operation' => 'advance', 'course_id' => 9, 'scalar_result' => 9, 'scalar_error' => true, 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ] ],
        'advance_scalar_string_zero' => [ 'operation' => 'advance', 'course_id' => 9, 'scalar_result' => '0', 'expected' => [ 'result' => 0 ] ],
        'touch_successful_notification' => [ 'operation' => 'touch', 'course_id' => 9, 'expected' => [ 'result' => 9 ], 'expected_hooks' => [ [ 'hook' => 'iarf_lms_course_revision_advanced', 'args' => [ 9, 9 ] ] ] ],
        'touch_scalar_failure_after_write' => [ 'operation' => 'touch', 'course_id' => 9, 'scalar_result' => null, 'expected' => [ 'error' => 'course_revision_read_failed', 'data' => [ 'status' => 503 ] ], 'expected_hooks' => [] ],
        'private_record_fresh_read' => [ 'operation' => 'record', 'course_id' => 9, 'expected' => [ 'fresh_record' => true ] ],
    ];
}

function iarf_revision_read_invoke( IARF_LMS_Localization_Service $service, array $case, IARF_Revision_Read_DB $db ): array {
    $id = (int) $case['course_id'];
    switch ( $case['operation'] ) {
        case 'assert':
            return [ 'result' => $service->assert_expected_revision( $id, $case['expected_revision'], (bool) ( $case['lock'] ?? false ) ) ];
        case 'languages':
            return [ 'result' => $service->get_course_languages( $id ) ];
        case 'advance':
            return [ 'result' => $service->advance_course_revision( $id, 'dirty' ) ];
        case 'touch':
            return [ 'result' => $service->touch_course( $id, 'dirty' ) ];
        case 'record':
            $method = new ReflectionMethod( IARF_LMS_Localization_Service::class, 'get_course_revision_record' );
            $method->setAccessible( true );
            $first = $method->invoke( $service, $id );
            $db->courses[$id]['source_language'] = 'pl';
            $db->courses[$id]['content_revision'] = 12;
            $db->courses[$id]['title'] = 'Changed after first read';
            $second = $method->invoke( $service, $id );
            return [ 'first_record' => $first, 'second_record' => $second ];
    }
    throw new RuntimeException( 'Unknown test operation: ' . (string) ( $case['operation'] ?? '' ) );
}

function iarf_revision_read_expected_prepared( string $name, array $case ): array {
    $id = (int) $case['course_id'];
    $row = [ 'sql' => iarf_revision_read_row_sql( 'assert_healthy_locked' === $name ), 'bindings' => [ $id ] ];
    if ( in_array( $case['operation'], [ 'assert', 'languages' ], true ) ) return [ $row ];
    if ( 'record' === $case['operation'] ) return [ $row, $row ];
    $update = [ 'sql' => IARF_REVISION_READ_ADVANCE_SQL, 'bindings' => [ 'dirty', $id ] ];
    $scalar = [ 'sql' => IARF_REVISION_READ_SCALAR_SQL, 'bindings' => [ $id ] ];
    if ( 'advance' === $case['operation'] && false === ( $case['update_result'] ?? null ) ) return [ $update ];
    return [ $update, $scalar ];
}

function iarf_revision_read_expected_operations( string $name, array $case ): array {
    $id = (int) $case['course_id'];
    $row = [ 'method' => 'get_row', 'sql' => iarf_revision_read_row_sql( 'assert_healthy_locked' === $name ), 'bindings' => [ $id ] ];
    if ( in_array( $case['operation'], [ 'assert', 'languages' ], true ) ) return [ $row ];
    if ( 'record' === $case['operation'] ) return [ $row, $row ];
    $update = [ 'method' => 'query', 'sql' => IARF_REVISION_READ_ADVANCE_SQL, 'bindings' => [ 'dirty', $id ] ];
    $scalar = [ 'method' => 'get_var', 'sql' => IARF_REVISION_READ_SCALAR_SQL, 'bindings' => [ $id ] ];
    if ( 'advance' === $case['operation'] && false === ( $case['update_result'] ?? null ) ) return [ $update ];
    return [ $update, $scalar ];
}

function iarf_revision_read_run_case( string $name, array $case ): array {
    $config = [];
    foreach ( [ 'initial_revision', 'read_mode', 'update_result', 'scalar_result', 'scalar_error' ] as $key ) if ( array_key_exists( $key, $case ) ) $config[$key] = $case[$key];
    $db = new IARF_Revision_Read_DB( $config );
    $before = $db->state();
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['iarf_revision_read_hooks'] = [];
    $service = new IARF_LMS_Localization_Service();
    $thrown = null;
    $observed = [];
    try {
        $observed = iarf_revision_read_invoke( $service, $case, $db );
    } catch ( Throwable $error ) {
        $thrown = get_class( $error ) . ': ' . $error->getMessage();
    }

    $after = $db->state();
    $hooks = $GLOBALS['iarf_revision_read_hooks'];
    $expected = $case['expected'];
    $checks = [];
    if ( array_key_exists( 'error', $expected ) ) {
        $error = iarf_revision_read_error_shape( $observed['result'] ?? null );
        $checks['error_code'] = ( $error['code'] ?? null ) === $expected['error'];
        $checks['error_data'] = ( $error['data'] ?? null ) === $expected['data'];
    } elseif ( array_key_exists( 'result', $expected ) ) {
        $checks['scalar_result'] = ( $observed['result'] ?? null ) === $expected['result'];
    }

    if ( 'private_record_fresh_read' === $name ) {
        $first = $observed['first_record'] ?? null;
        $second = $observed['second_record'] ?? null;
        $checks['first_exact_row'] = is_object( $first ) && (array) $first === iarf_revision_read_expected_row( $before['courses'][9] );
        $checks['changed_row_reread'] = is_object( $second ) && (array) $second === iarf_revision_read_expected_row( $after['courses'][9] );
        $checks['distinct_fresh_values'] = is_object( $first ) && is_object( $second ) && (int) $first->content_revision === 8 && (int) $second->content_revision === 12 && 'pl' === $second->source_language;
    }

    $expected_prepared = iarf_revision_read_expected_prepared( $name, $case );
    $checks['exact_prepared_sql_and_bindings'] = $db->prepared_calls === $expected_prepared;
    $checks['exact_consumed_operations'] = count( $db->operations ) === count( iarf_revision_read_expected_operations( $name, $case ) );
    foreach ( iarf_revision_read_expected_operations( $name, $case ) as $index => $expected_operation ) {
        $actual_operation = $db->operations[$index] ?? [];
        foreach ( $expected_operation as $field => $value ) {
            $checks['operation_' . $index . '_' . $field] = ( $actual_operation[$field] ?? null ) === $value;
        }
    }
    $checks['all_prepared_queries_consumed'] = $db->prepared_queries_consumed();
    $checks['no_unknown_sql'] = [] === $db->unknown_operations;
    $checks['foreign_course_unchanged'] = $after['courses'][10] === $before['courses'][10];

    $expected_courses = $before['courses'];
    if ( 'record' === $case['operation'] ) {
        $expected_courses[9]['source_language'] = 'pl';
        $expected_courses[9]['content_revision'] = 12;
        $expected_courses[9]['title'] = 'Changed after first read';
    } elseif ( in_array( $case['operation'], [ 'advance', 'touch' ], true ) && false !== ( $case['update_result'] ?? 1 ) && 0 !== ( $case['update_result'] ?? 1 ) ) {
        ++$expected_courses[9]['content_revision'];
        $expected_courses[9]['sync_state'] = 'dirty';
    }
    $checks['exact_expected_state'] = $after['courses'] === $expected_courses;

    $expected_hooks = $case['expected_hooks'] ?? [];
    $observed_hook_shapes = array_map( static fn( $hook ) => [ 'hook' => $hook['hook'], 'args' => $hook['args'] ], $hooks );
    $checks['exact_hooks'] = $observed_hook_shapes === $expected_hooks;
    if ( array_key_exists( 'error', $expected ) ) {
        $checks['failed_read_no_hook'] = [] === $hooks;
        if ( in_array( $case['operation'], [ 'assert', 'languages' ], true ) ) {
            $checks['failed_read_no_writes_or_later_reads'] = 1 === count( $db->operations ) && 'get_row' === ( $db->operations[0]['method'] ?? null );
        } elseif ( 'advance' === $case['operation'] && false === ( $case['update_result'] ?? null ) ) {
            $checks['failed_update_no_scalar_read'] = 1 === count( $db->operations ) && 'query' === ( $db->operations[0]['method'] ?? null );
        } elseif ( in_array( $case['operation'], [ 'advance', 'touch' ], true ) ) {
            $checks['read_failure_follows_one_stored_update'] = 2 === count( $db->operations ) && 'query' === ( $db->operations[0]['method'] ?? null ) && 'get_var' === ( $db->operations[1]['method'] ?? null ) && 9 === (int) $after['courses'][9]['content_revision'];
        }
    }
    if ( 'touch_scalar_failure_after_write' === $name ) {
        $checks['touch_write_persisted_before_failed_read'] = 9 === (int) $after['courses'][9]['content_revision'] && 8 === (int) $before['courses'][9]['content_revision'];
    }
    if ( 'touch_successful_notification' === $name ) {
        $checks['hook_observed_advanced_state'] = isset( $hooks[0]['state']['courses'][9] ) && 9 === (int) $hooks[0]['state']['courses'][9]['content_revision'];
    }
    if ( null !== $thrown ) $checks['no_unexpected_exception'] = false;

    $result_summary = [];
    foreach ( $observed as $key => $value ) {
        $error = iarf_revision_read_error_shape( $value );
        $result_summary[$key] = null !== $error ? [ 'type' => 'WP_Error' ] + $error : ( is_object( $value ) ? [ 'type' => 'object', 'value' => (array) $value ] : $value );
    }
    return [
        'name' => $name,
        'passed' => ! in_array( false, $checks, true ),
        'expected' => $expected,
        'checks' => $checks,
        'result' => $result_summary,
        'exception' => $thrown,
        'before' => $before,
        'final' => $after,
        'prepared' => $db->prepared_calls,
        'operations' => $db->operations,
        'hooks' => $hooks,
        'last_error' => $db->last_error,
        'unknown_operations' => $db->unknown_operations,
    ];
}

function iarf_revision_read_main(): int {
    $arguments = $_SERVER['argv'] ?? [];
    $options = [];
    foreach ( $arguments as $argument ) if ( preg_match( '/^--([^=]+)=(.*)$/', $argument, $match ) ) $options[$match[1]] = $match[2];
    $service_dir = $options['service-dir'] ?? dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services';
    try {
        iarf_revision_read_services( $service_dir );
    } catch ( Throwable $error ) {
        fwrite( STDERR, $error->getMessage() . "\n" );
        return 2;
    }

    $cases = iarf_revision_read_case_map();
    $results = [];
    foreach ( $cases as $name => $case ) $results[] = iarf_revision_read_run_case( $name, $case );
    $passed = count( array_filter( $results, static fn( $row ) => $row['passed'] ) );
    $report = [
        'schema' => 'iarf.course-revision-read.v1',
        'service_dir' => realpath( $service_dir ) ?: $service_dir,
        'case_count' => count( $results ),
        'passed' => $passed,
        'failed' => count( $results ) - $passed,
        'cases' => $results,
    ];

    if ( isset( $options['report'] ) ) {
        $path = $options['report'];
        if ( ! str_starts_with( $path, '/' ) ) {
            fwrite( STDERR, "--report must be an absolute path.\n" );
            return 2;
        }
        $json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        if ( false === $json || false === file_put_contents( $path, $json . "\n" ) ) {
            fwrite( STDERR, 'Could not write report: ' . $path . "\n" );
            return 2;
        }
        echo json_encode( [ 'report' => $path, 'case_count' => count( $results ), 'passed' => $passed, 'failed' => count( $results ) - $passed ], JSON_UNESCAPED_SLASHES ) . "\n";
    } else {
        echo sprintf( "Course revision reads: %d passed, %d failed.\n", $passed, count( $results ) - $passed );
        foreach ( $results as $result ) if ( ! $result['passed'] ) echo $result['name'] . ': ' . implode( ', ', array_keys( array_filter( $result['checks'], static fn( $ok ) => ! $ok ) ) ) . "\n";
    }
    return $passed === count( $results ) ? 0 : 1;
}

if ( isset( $_SERVER['SCRIPT_FILENAME'] ) && realpath( $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) exit( iarf_revision_read_main() );
