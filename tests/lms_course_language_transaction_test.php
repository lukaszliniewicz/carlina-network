<?php
declare(strict_types=1);

/**
 * Transaction behavior for the actual LMS course-language replacement method.
 *
 * The wpdb fixture models rows and transaction snapshots. It is not evidence
 * that a real MySQL server rolls a transaction back as expected.
 */

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', dirname( __DIR__ ) . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );
if ( ! defined( 'OBJECT_K' ) ) define( 'OBJECT_K', 'OBJECT_K' );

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
    function sanitize_key( $value ): string {
        return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ?: '';
    }
}

if ( ! function_exists( 'get_userdata' ) ) {
    function get_userdata( $user_id ) {
        $user_id = (int) $user_id;
        $GLOBALS['iarf_course_language_user_lookups'][] = $user_id;
        return in_array( $user_id, [ 501, 502, 503 ], true ) ? (object) [ 'ID' => $user_id ] : false;
    }
}

if ( ! function_exists( 'do_action' ) ) {
    function do_action( ...$arguments ): void {
        $GLOBALS['iarf_course_language_actions'][] = $arguments;
        $GLOBALS['iarf_course_language_timeline'][] = [ 'op' => 'hook', 'args' => $arguments ];
        if ( 'hook_exception' === ( $GLOBALS['iarf_course_language_postcommit_fault'] ?? '' ) ) throw new RuntimeException( 'Fixture postcommit hook failure.' );
    }
}

const IARF_COURSE_LANGUAGE_TABLE = 'wp_iarf_lms_course_languages';
const IARF_COURSE_TABLE = 'wp_iarf_lms_courses';
const IARF_LANGUAGE_REGISTRY_TABLE = 'wp_iarf_content_languages';

/** Strict fixture for only the queries and writes used by replace_course_languages(). */
final class IARF_Course_Language_Transaction_DB {
    public string $prefix = 'wp_';
    public array $events = [];
    public array $prepared_calls = [];
    public array $unknown_operations = [];
    public array $rows = [];
    public array $course = [];
    public string $last_error = '';

    private array $enabled_languages;
    private array $results;
    private ?array $pending_prepare = null;
    private ?array $transaction_snapshot = null;

    public function __construct( array $rows, array $enabled_languages, array $results = [] ) {
        $this->enabled_languages = array_fill_keys( $enabled_languages, true );
        $this->results = $results;
        $this->course = [
            'id' => 74,
            'source_language' => 'en',
            'content_revision' => 8,
            'status' => 'draft',
            'published_revision_id' => 0,
            'publication_state' => 'draft',
            'sync_state' => 'idle',
        ];
        foreach ( $rows as $row ) {
            $row = $this->language_row( $row );
            $this->rows[$row['language_code']] = $row;
        }
    }

    public function prepare( string $query, ...$arguments ): string {
        if ( null !== $this->pending_prepare ) $this->reject( 'wpdb prepare was called before its previous prepared query ran.' );
        $bindings = 1 === count( $arguments ) && is_array( $arguments[0] ) ? array_values( $arguments[0] ) : $arguments;
        $binding_index = 0;
        $prepared = preg_replace_callback(
            '/%([ds])/',
            static function ( array $match ) use ( $bindings, &$binding_index ): string {
                if ( ! array_key_exists( $binding_index, $bindings ) ) {
                    throw new RuntimeException( 'wpdb prepare received fewer arguments than placeholders.' );
                }
                $binding = $bindings[$binding_index++];
                return 'd' === $match[1]
                    ? (string) (int) $binding
                    : "'" . str_replace( "'", "''", (string) $binding ) . "'";
            },
            $query
        );
        if ( ! is_string( $prepared ) || $binding_index !== count( $bindings ) ) {
            throw new RuntimeException( 'wpdb prepare received unsupported placeholders or extra bindings.' );
        }
        $call = [ 'sql' => $this->normalize_sql( $query ), 'bindings' => $bindings ];
        $this->prepared_calls[] = $call;
        $this->pending_prepare = $call + [ 'prepared' => $this->normalize_sql( $prepared ) ];
        return $prepared;
    }

    public function get_col( string $query ): array {
        $prepared = $this->consume_prepare( $query );
        $expected = 'SELECT language_code FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = 74';
        if ( $this->normalize_sql( $query ) !== $expected || [ 74 ] !== $prepared['bindings'] ) {
            $this->reject( 'Unknown get_col operation: ' . $query );
        }
        $this->record( 'get_col', $query, $prepared['bindings'], [ 'kind' => 'existing_target_codes' ] );
        if ( array_key_exists( 'read_codes_failure', $this->results ) ) {
            $this->last_error = 'Fixture target-code read failure.';
            return [];
        }
        return array_keys( $this->rows );
    }

    public function get_var( string $query ) {
        $prepared = $this->consume_prepare( $query );
        $sql = $this->normalize_sql( $query );
        if ( preg_match( "/^SELECT COUNT\\(\\*\\) FROM " . preg_quote( IARF_LANGUAGE_REGISTRY_TABLE, '/' ) . " WHERE language_code = '([a-z0-9-]+)' AND enabled = 1$/", $sql, $matches ) ) {
            $language = $matches[1];
            if ( [ $language ] !== $prepared['bindings'] ) $this->reject( 'Language registry binding did not match its SQL.' );
            $this->record( 'get_var', $query, $prepared['bindings'], [ 'kind' => 'registry_enabled', 'language' => $language ] );
            if ( array_key_exists( 'read_registry_failure', $this->results ) ) {
                $this->last_error = 'Fixture language-registry read failure.';
                return null;
            }
            return isset( $this->enabled_languages[$language] ) ? 1 : 0;
        }

        if ( $sql === 'SELECT source_language FROM ' . IARF_COURSE_TABLE . ' WHERE id = 74' ) {
            if ( [ 74 ] !== $prepared['bindings'] ) $this->reject( 'Source-language query was not course-scoped.' );
            $this->record( 'get_var', $query, $prepared['bindings'], [ 'kind' => 'source_language' ] );
            if ( array_key_exists( 'read_source_failure', $this->results ) ) {
                $this->last_error = 'Fixture source-language read failure.';
                return null;
            }
            if ( array_key_exists( 'read_source_absent', $this->results ) ) return null;
            return $this->course['source_language'];
        }

        if ( $sql === 'SELECT content_revision FROM ' . IARF_COURSE_TABLE . ' WHERE id = 74' ) {
            if ( [ 74 ] !== $prepared['bindings'] ) $this->reject( 'Revision read was not course-scoped.' );
            $this->record( 'get_var', $query, $prepared['bindings'], [ 'kind' => 'content_revision' ] );
            return $this->course['content_revision'];
        }

        $this->reject( 'Unknown get_var operation: ' . $query );
    }

    public function get_row( string $query, $output = null ) {
        $prepared = $this->consume_prepare( $query );
        $expected = 'SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM ' . IARF_COURSE_TABLE . ' WHERE id = 74 FOR UPDATE';
        if ( $this->normalize_sql( $query ) !== $expected || [ 74 ] !== $prepared['bindings'] || null !== $output ) {
            $this->reject( 'Unknown get_row operation or revision lock: ' . $query );
        }
        $this->record( 'get_row', $query, $prepared['bindings'], [ 'kind' => 'locked_course_revision' ] );
        return (object) $this->course;
    }

    public function get_results( string $query, $output = null ): array {
        $prepared = $this->consume_prepare( $query );
        $expected = 'SELECT language_code, delivery_level, workflow_status, completion_percent, translator_user_id, reviewer_user_id FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = 74';
        if ( $this->normalize_sql( $query ) !== $expected || [ 74 ] !== $prepared['bindings'] || OBJECT_K !== $output ) {
            $this->reject( 'Unknown get_results operation or existing-target projection: ' . $query );
        }
        $rows = [];
        foreach ( $this->rows as $code => $row ) $rows[$code] = (object) $row;
        $this->record( 'get_results', $query, $prepared['bindings'], [ 'kind' => 'existing_target_rows' ] );
        if ( array_key_exists( 'read_existing_failure', $this->results ) ) {
            $this->last_error = 'Fixture existing-target read failure.';
            return [];
        }
        return $rows;
    }

    public function query( string $query ) {
        $this->last_error = '';
        if ( null !== $this->pending_prepare ) {
            $prepared = $this->consume_prepare( $query );
            return $this->run_prepared_query( $query, $prepared );
        }

        $sql = $this->normalize_sql( $query );
        if ( 'START TRANSACTION' === $sql ) {
            $result = $this->result( 'start', 1 );
            if ( false !== $result ) {
                $this->transaction_snapshot = [ 'course' => $this->course, 'rows' => $this->rows ];
            } else {
                $this->transaction_snapshot = null;
            }
            $this->record( 'query', $query, [], [ 'kind' => 'start', 'result' => $result ] );
            return $result;
        }
        if ( 'COMMIT' === $sql ) {
            $result = $this->result( 'commit', 1 );
            $this->record( 'query', $query, [], [ 'kind' => 'commit', 'result' => $result ] );
            if ( false !== $result ) {
                $this->transaction_snapshot = null;
            }
            return $result;
        }
        if ( 'ROLLBACK' === $sql ) {
            $this->record( 'query', $query, [], [ 'kind' => 'rollback', 'result' => 1 ] );
            if ( null !== $this->transaction_snapshot ) {
                $this->course = $this->transaction_snapshot['course'];
                $this->rows = $this->transaction_snapshot['rows'];
            }
            $this->transaction_snapshot = null;
            return 1;
        }
        $this->reject( 'Unknown query operation: ' . $query );
    }

    public function insert( string $table, array $data ) {
        if ( IARF_COURSE_LANGUAGE_TABLE !== $table || ! $this->valid_language_write_data( $data ) || isset( $this->rows[$data['language_code']] ) ) {
            $this->reject( 'Unknown course-language insert operation.' );
        }
        $result = $this->result( 'insert', 1 );
        $this->record( 'insert', $table, [], [ 'kind' => 'insert_target', 'table' => $table, 'data' => $data, 'where' => null, 'result' => $result ] );
        if ( false !== $result && 0 !== $result ) $this->rows[$data['language_code']] = $this->language_row( $data );
        return $result;
    }

    public function update( string $table, array $data, array $where ) {
        if (
            IARF_COURSE_LANGUAGE_TABLE !== $table
            || [ 'course_id', 'language_code' ] !== array_keys( $where )
            || 74 !== (int) $where['course_id']
            || ! isset( $this->rows[$where['language_code']] )
            || ! $this->valid_language_write_data( $data )
            || 74 !== (int) ( $data['course_id'] ?? 0 )
            || (string) $where['language_code'] !== (string) ( $data['language_code'] ?? '' )
        ) {
            $this->reject( 'Unknown course-language update operation or course constraint.' );
        }
        $result = $this->result( 'update', 1 );
        $this->record( 'update', $table, [], [ 'kind' => 'update_target', 'table' => $table, 'data' => $data, 'where' => $where, 'result' => $result ] );
        if ( false !== $result && 0 !== $result ) {
            $this->rows[$where['language_code']] = $this->language_row( array_merge( $this->rows[$where['language_code']], $data ) );
        }
        return $result;
    }

    public function delete( string $table, array $where ) {
        if ( IARF_COURSE_LANGUAGE_TABLE !== $table || [ 'course_id' ] !== array_keys( $where ) || 74 !== (int) $where['course_id'] ) {
            $this->reject( 'Unknown course-language delete operation or course constraint.' );
        }
        $result = $this->result( 'clear', count( $this->rows ) );
        $this->record( 'delete', $table, [], [ 'kind' => 'clear_targets', 'table' => $table, 'data' => null, 'where' => $where, 'result' => $result ] );
        if ( false !== $result && 0 !== $result ) $this->rows = [];
        return $result;
    }

    public function normalized_state(): array {
        $rows = $this->rows;
        ksort( $rows );
        return [ 'course' => $this->course, 'targets' => $rows ];
    }

    public function prepared_is_consumed(): bool { return null === $this->pending_prepare; }

    private function run_prepared_query( string $query, array $prepared ) {
        $sql = $this->normalize_sql( $query );
        $touch_sql = "UPDATE " . IARF_COURSE_TABLE . " SET content_revision = content_revision + 1, updated_at = UTC_TIMESTAMP(), sync_state = 'dirty', publication_state = CASE WHEN status = 'published' AND published_revision_id > 0 THEN 'published' ELSE 'draft' END WHERE id = 74";
        if ( $sql === $touch_sql ) {
            if ( [ 'dirty', 74 ] !== $prepared['bindings'] ) $this->reject( 'touch_course bindings differed or were not course-scoped.' );
            $result = $this->result( 'touch', 1 );
            $this->record( 'query', $query, $prepared['bindings'], [
                'kind' => 'touch_revision',
                'table' => IARF_COURSE_TABLE,
                'data' => [ 'content_revision' => 'content_revision + 1', 'sync_state' => 'dirty', 'publication_state' => 'draft for this fixture' ],
                'where' => [ 'id' => 74 ],
                'result' => $result,
            ] );
            if ( false !== $result && 0 !== $result ) {
                ++$this->course['content_revision'];
                $this->course['sync_state'] = 'dirty';
                $this->course['publication_state'] = 'published' === $this->course['status'] && (int) $this->course['published_revision_id'] > 0 ? 'published' : 'draft';
            }
            return $result;
        }

        $prune_prefix = 'DELETE FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = 74 AND language_code NOT IN (';
        if ( str_starts_with( $sql, $prune_prefix ) && str_ends_with( $sql, ')' ) ) {
            $encoded_codes = substr( $sql, strlen( $prune_prefix ), -1 );
            $codes = $this->parse_language_list( $encoded_codes );
            if ( ! $codes || [ 74, ...$codes ] !== $prepared['bindings'] ) $this->reject( 'Course-language prune SQL or bindings were malformed.' );
            $removed = array_values( array_diff( array_keys( $this->rows ), $codes ) );
            $result = $this->result( 'prune', count( $removed ) );
            $this->record( 'query', $query, $prepared['bindings'], [
                'kind' => 'prune_targets',
                'table' => IARF_COURSE_LANGUAGE_TABLE,
                'data' => null,
                'where' => [ 'course_id' => 74, 'language_code_not_in' => $codes ],
                'result' => $result,
            ] );
            if ( false !== $result && 0 !== $result ) foreach ( $removed as $language ) unset( $this->rows[$language] );
            return $result;
        }

        $this->reject( 'Unknown prepared query operation: ' . $query );
    }

    private function parse_language_list( string $encoded ): array {
        $parts = explode( ',', $encoded );
        $codes = [];
        foreach ( $parts as $part ) {
            if ( ! preg_match( "/^'([a-z0-9-]+)'$/", $part, $match ) ) return [];
            $codes[] = $match[1];
        }
        return $codes;
    }

    private function consume_prepare( string $query ): array {
        $this->last_error = '';
        if ( null === $this->pending_prepare ) $this->reject( 'A database read/write did not use wpdb prepare().' );
        $prepared = $this->pending_prepare;
        $this->pending_prepare = null;
        if ( $this->normalize_sql( $query ) !== $prepared['prepared'] ) $this->reject( 'Prepared SQL changed between prepare and execution.' );
        return $prepared;
    }

    private function valid_language_write_data( array $data ): bool {
        $allowed = [ 'delivery_level', 'translator_user_id', 'reviewer_user_id', 'course_id', 'language_code', 'workflow_status', 'completion_percent', 'created_at', 'updated_at' ];
        return [] !== $data
            && [] === array_diff( array_keys( $data ), $allowed )
            && 74 === (int) ( $data['course_id'] ?? 0 )
            && isset( $data['language_code'], $data['delivery_level'] );
    }

    private function language_row( array $row ): array {
        return [
            'course_id' => (int) ( $row['course_id'] ?? 74 ),
            'language_code' => (string) ( $row['language_code'] ?? '' ),
            'delivery_level' => (string) ( $row['delivery_level'] ?? 'text' ),
            'workflow_status' => (string) ( $row['workflow_status'] ?? 'draft' ),
            'completion_percent' => (int) ( $row['completion_percent'] ?? 0 ),
            'translator_user_id' => (int) ( $row['translator_user_id'] ?? 0 ),
            'reviewer_user_id' => (int) ( $row['reviewer_user_id'] ?? 0 ),
        ];
    }

    private function result( string $operation, $default ) { return $this->results[$operation] ?? $default; }

    private function record( string $op, string $sql, array $bindings, array $extra = [] ): void {
        $event = array_merge( [ 'op' => $op, 'sql' => $this->normalize_sql( $sql ), 'bindings' => $bindings ], $extra );
        $this->events[] = $event;
        $GLOBALS['iarf_course_language_timeline'][] = $event;
    }

    private function reject( string $message ): never {
        $this->unknown_operations[] = $message;
        $event = [ 'op' => 'unknown_database_operation', 'message' => $message ];
        $this->events[] = $event;
        $GLOBALS['iarf_course_language_timeline'][] = $event;
        throw new RuntimeException( $message );
    }

    private function normalize_sql( string $sql ): string {
        return trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
    }
}

function iarf_course_language_assert( bool $condition, string $message ): void {
    if ( ! $condition ) throw new RuntimeException( $message );
}

function iarf_course_language_assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) );
    }
}

function iarf_course_language_cases(): array {
    return [
        'create', 'keep_target', 'delivery_change', 'assignments', 'disabled_existing',
        'remove_all', 'invalid_assignee', 'source_rejected', 'stale_revision', 'missing_revision',
        'zero_update', 'zero_prune', 'zero_start_commit', 'failed_start', 'failed_update',
        'failed_insert', 'failed_prune', 'failed_clear', 'failed_revision', 'failed_commit',
        'touch_success', 'touch_failure', 'hook_exception', 'readback_exception',
        'read_codes_failure', 'read_registry_failure', 'read_source_failure', 'read_source_absent',
        'read_existing_failure', 'empty_targets_create',
    ];
}

function iarf_course_language_initial_rows( bool $include_disabled_de = false ): array {
    $rows = [ [
        'course_id' => 74,
        'language_code' => 'pl',
        'delivery_level' => 'text',
        'workflow_status' => 'approved',
        'completion_percent' => 100,
        'translator_user_id' => 501,
        'reviewer_user_id' => 502,
    ] ];
    if ( $include_disabled_de ) {
        $rows[] = [
            'course_id' => 74,
            'language_code' => 'de',
            'delivery_level' => 'text',
            'workflow_status' => 'approved',
            'completion_percent' => 100,
            'translator_user_id' => 503,
            'reviewer_user_id' => 502,
        ];
    }
    return $rows;
}

function iarf_course_language_case_spec( string $case ): array {
    $spec = [
        'input' => [ [ 'language' => 'pl', 'delivery_level' => 'text' ] ],
        'revision' => 8,
        'initial_de' => false,
        'db_results' => [],
        'error' => null,
    ];
    switch ( $case ) {
        case 'touch_success':
            break;
        case 'touch_failure':
            $spec['db_results'] = [ 'touch' => false ];
            $spec['error'] = [ 'course_revision_failed', 500 ];
            break;
        case 'create':
            $spec['input'] = [ [ 'language' => 'fr' ] ];
            break;
        case 'keep_target':
            break;
        case 'delivery_change':
            $spec['input'] = [ [ 'language' => 'pl', 'delivery_level' => 'subtitled' ] ];
            break;
        case 'assignments':
            $spec['input'] = [ [ 'language' => 'pl', 'delivery_level' => 'text', 'translator_user_id' => 503, 'reviewer_user_id' => 0 ] ];
            break;
        case 'disabled_existing':
            $spec['initial_de'] = true;
            $spec['input'] = [ [ 'language' => 'pl' ], [ 'language' => 'de' ] ];
            break;
        case 'remove_all':
            $spec['input'] = [];
            break;
        case 'invalid_assignee':
            $spec['input'] = [ [ 'language' => 'pl', 'translator_user_id' => 999 ] ];
            $spec['error'] = [ 'invalid_translation_assignee', 400 ];
            break;
        case 'source_rejected':
            $spec['input'] = [ [ 'language' => 'en' ] ];
            $spec['error'] = [ 'source_language_cannot_be_target', 400 ];
            break;
        case 'stale_revision':
            $spec['input'] = [ [ 'language' => 'fr' ] ];
            $spec['revision'] = 7;
            $spec['error'] = [ 'course_revision_conflict', 409 ];
            break;
        case 'missing_revision':
            $spec['input'] = [ [ 'language' => 'fr' ] ];
            $spec['revision'] = null;
            $spec['error'] = [ 'expected_revision_required', 428 ];
            break;
        case 'zero_update':
            $spec['db_results'] = [ 'update' => 0 ];
            break;
        case 'zero_prune':
            break;
        case 'zero_start_commit':
            $spec['db_results'] = [ 'start' => 0, 'commit' => 0 ];
            break;
        case 'failed_start':
            $spec['db_results'] = [ 'start' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        case 'failed_update':
            $spec['db_results'] = [ 'update' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        case 'failed_insert':
            $spec['input'] = [ [ 'language' => 'fr' ] ];
            $spec['db_results'] = [ 'insert' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        case 'failed_prune':
            $spec['db_results'] = [ 'prune' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        case 'failed_clear':
            $spec['input'] = [];
            $spec['db_results'] = [ 'clear' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        case 'failed_revision':
            $spec['db_results'] = [ 'touch' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        case 'failed_commit':
            $spec['db_results'] = [ 'commit' => false ];
            $spec['error'] = [ 'course_languages_save_failed', 500 ];
            break;
        default:
            throw new RuntimeException( 'Unknown course-language case: ' . $case );
    }
    return $spec;
}

function iarf_course_language_prepared_templates(): array {
    return [
        'target_codes' => 'SELECT language_code FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = %d',
        'registry_enabled' => 'SELECT COUNT(*) FROM ' . IARF_LANGUAGE_REGISTRY_TABLE . ' WHERE language_code = %s AND enabled = 1',
        'lock' => 'SELECT id, source_language, content_revision, published_revision_id, publication_state, sync_state FROM ' . IARF_COURSE_TABLE . ' WHERE id = %d FOR UPDATE',
        'source' => 'SELECT source_language FROM ' . IARF_COURSE_TABLE . ' WHERE id = %d',
        'existing' => 'SELECT language_code, delivery_level, workflow_status, completion_percent, translator_user_id, reviewer_user_id FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = %d',
        'prune' => 'DELETE FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = %d AND language_code NOT IN (%s)',
        'touch' => "UPDATE " . IARF_COURSE_TABLE . " SET content_revision = content_revision + 1, updated_at = UTC_TIMESTAMP(), sync_state = %s, publication_state = CASE WHEN status = 'published' AND published_revision_id > 0 THEN 'published' ELSE 'draft' END WHERE id = %d",
        'revision' => 'SELECT content_revision FROM ' . IARF_COURSE_TABLE . ' WHERE id = %d',
    ];
}

function iarf_course_language_expected_prepared_calls( string $case, array $spec ): array {
    $sql = iarf_course_language_prepared_templates();
    $expected = [ [ 'sql' => $sql['target_codes'], 'bindings' => [ 74 ] ] ];
    foreach ( $spec['input'] as $row ) {
        $language = IARF_LMS_Localization_Service::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
        $expected[] = [ 'sql' => $sql['registry_enabled'], 'bindings' => [ $language ] ];
    }

    if ( 'invalid_assignee' === $case ) return $expected;
    $expected[] = [ 'sql' => $sql['lock'], 'bindings' => [ 74 ] ];
    if ( in_array( $case, [ 'stale_revision', 'missing_revision' ], true ) ) return $expected;
    $expected[] = [ 'sql' => $sql['source'], 'bindings' => [ 74 ] ];
    if ( 'source_rejected' === $case ) return $expected;
    if ( 'failed_start' === $case ) return array_slice( $expected, 0, count( $expected ) - 2 );
    $expected[] = [ 'sql' => $sql['existing'], 'bindings' => [ 74 ] ];
    if ( in_array( $case, [ 'failed_update', 'failed_insert' ], true ) ) return $expected;
    if ( $spec['input'] ) {
        $expected[] = [
            'sql' => 'DELETE FROM ' . IARF_COURSE_LANGUAGE_TABLE . ' WHERE course_id = %d AND language_code NOT IN (' . implode( ',', array_fill( 0, count( $spec['input'] ), '%s' ) ) . ')',
            'bindings' => array_merge( [ 74 ], array_map( static function ( array $row ): string {
                return IARF_LMS_Localization_Service::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
            }, $spec['input'] ) ),
        ];
    }
    if ( in_array( $case, [ 'failed_prune', 'failed_clear' ], true ) ) return $expected;
    $expected[] = [ 'sql' => $sql['touch'], 'bindings' => [ 'dirty', 74 ] ];
    if ( 'failed_revision' !== $case ) $expected[] = [ 'sql' => $sql['revision'], 'bindings' => [ 74 ] ];
    return $expected;
}

function iarf_course_language_expected_trace( string $case, array $spec ): array {
    $trace = [ 'get_col:existing_target_codes' ];
    foreach ( $spec['input'] as $row ) {
        $language = IARF_LMS_Localization_Service::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
        $trace[] = 'get_var:registry_enabled:' . $language;
    }
    if ( 'invalid_assignee' === $case ) return $trace;
    $trace[] = 'query:start';
    if ( 'failed_start' === $case ) return $trace;
    $trace[] = 'get_row:locked_course_revision';
    if ( in_array( $case, [ 'stale_revision', 'missing_revision' ], true ) ) {
        $trace[] = 'query:rollback';
        return $trace;
    }
    $trace[] = 'get_var:source_language';
    if ( 'source_rejected' === $case ) {
        $trace[] = 'query:rollback';
        return $trace;
    }
    $trace[] = 'get_results:existing_target_rows';
    foreach ( $spec['input'] as $row ) {
        $language = IARF_LMS_Localization_Service::normalize_language( $row['language'] ?? $row['language_code'] ?? '' );
        $trace[] = in_array( $language, $spec['initial_de'] ? [ 'pl', 'de' ] : [ 'pl' ], true )
            ? 'update_target:' . $language
            : 'insert_target:' . $language;
        if ( in_array( $case, [ 'failed_update', 'failed_insert' ], true ) ) break;
    }
    if ( in_array( $case, [ 'failed_update', 'failed_insert' ], true ) ) {
        $trace[] = 'query:rollback';
        return $trace;
    }
    $trace[] = $spec['input'] ? 'query:prune_targets' : 'delete:clear_targets';
    if ( in_array( $case, [ 'failed_prune', 'failed_clear' ], true ) ) {
        $trace[] = 'query:rollback';
        return $trace;
    }
    $trace[] = 'query:touch_revision';
    if ( 'failed_revision' === $case ) {
        $trace[] = 'query:rollback';
        return $trace;
    }
    $trace[] = 'get_var:content_revision';
    $trace[] = 'query:commit';
    if ( 'failed_commit' === $case ) {
        $trace[] = 'query:rollback';
        return $trace;
    }
    $trace[] = 'hook:iarf_lms_course_revision_advanced:74:9';
    $trace[] = 'readback:74:working';
    return $trace;
}

function iarf_course_language_trace_tokens( array $timeline ): array {
    $tokens = [];
    foreach ( $timeline as $event ) {
        if ( 'hook' === ( $event['op'] ?? '' ) ) {
            $args = $event['args'];
            $tokens[] = 'hook:' . ( $args[0] ?? '' ) . ':' . ( $args[1] ?? '' ) . ':' . ( $args[2] ?? '' );
        } elseif ( 'readback' === ( $event['op'] ?? '' ) ) {
            $tokens[] = 'readback:' . $event['course_id'] . ':' . ( $event['include_working'] ? 'working' : 'published' );
        } elseif ( in_array( $event['kind'] ?? '', [ 'update_target', 'insert_target' ], true ) ) {
            $language = 'update_target' === $event['kind']
                ? ( $event['where']['language_code'] ?? '' )
                : ( $event['data']['language_code'] ?? '' );
            $tokens[] = $event['kind'] . ':' . $language;
        } elseif ( 'unknown_database_operation' === ( $event['op'] ?? '' ) ) {
            $tokens[] = 'unknown_database_operation';
        } else {
            $kind = $event['kind'] ?? '';
            $tokens[] = ( $event['op'] ?? '' ) . ':' . $kind . ( isset( $event['language'] ) ? ':' . $event['language'] : '' );
        }
    }
    return $tokens;
}

function iarf_course_language_write_payloads( array $timeline ): array {
    $writes = [];
    foreach ( $timeline as $event ) {
        if ( in_array( $event['kind'] ?? '', [ 'insert_target', 'update_target', 'prune_targets', 'clear_targets', 'touch_revision' ], true ) ) {
            $write = [
                'kind' => $event['kind'],
                'table' => $event['table'],
                'data' => $event['data'],
                'where' => $event['where'],
            ];
            if ( array_key_exists( 'bindings', $event ) && $event['bindings'] ) $write['bindings'] = $event['bindings'];
            $write['result'] = $event['result'];
            $writes[] = $write;
        }
    }
    return $writes;
}

/** Fixed expected states: do not reimplement input normalization or replacement here. */
function iarf_course_language_expected_rows( string $case, array $spec ): array {
    $initial = [];
    foreach ( iarf_course_language_initial_rows( $spec['initial_de'] ) as $row ) $initial[$row['language_code']] = $row;
    if ( null !== $spec['error'] ) return $initial;
    if ( 'remove_all' === $case ) return [];
    if ( 'create' === $case ) return [ 'fr' => [
        'course_id' => 74, 'language_code' => 'fr', 'delivery_level' => 'text',
        'workflow_status' => 'draft', 'completion_percent' => 0,
        'translator_user_id' => 0, 'reviewer_user_id' => 0,
    ] ];
    if ( 'delivery_change' === $case ) {
        $initial['pl']['delivery_level'] = 'subtitled';
        $initial['pl']['workflow_status'] = 'draft';
    }
    if ( 'assignments' === $case ) {
        $initial['pl']['translator_user_id'] = 503;
        $initial['pl']['reviewer_user_id'] = 0;
    }
    ksort( $initial );
    return $initial;
}

/** Omitted assignments must stay omitted from updates, even on failure. */
function iarf_course_language_assert_write_contract( string $case, array $writes ): void {
    foreach ( $writes as $write ) {
        if ( 'update_target' !== $write['kind'] ) continue;
        $data = $write['data'];
        if ( 'assignments' === $case ) {
            iarf_course_language_assert_same( 503, $data['translator_user_id'] ?? null, 'Explicit translator assignment was lost.' );
            iarf_course_language_assert_same( 0, $data['reviewer_user_id'] ?? null, 'Explicit reviewer removal was lost.' );
        } else {
            iarf_course_language_assert( ! array_key_exists( 'translator_user_id', $data ) && ! array_key_exists( 'reviewer_user_id', $data ), 'Omitted assignments were overwritten.' );
        }
        if ( 'delivery_change' === $case ) iarf_course_language_assert_same( 'draft', $data['workflow_status'] ?? null, 'A changed delivery promise did not require fresh review.' );
        else iarf_course_language_assert( ! array_key_exists( 'workflow_status', $data ), 'Unchanged delivery reset workflow status.' );
    }
}

function iarf_course_language_expected_state( string $case, array $spec ): array {
    $rows = iarf_course_language_expected_rows( $case, $spec );
    $course = [
        'id' => 74, 'source_language' => 'en',
        'content_revision' => null === $spec['error'] ? 9 : 8,
        'status' => 'draft', 'published_revision_id' => 0,
        'publication_state' => 'draft',
        'sync_state' => null === $spec['error'] ? 'dirty' : 'idle',
    ];
    return [ 'course' => $course, 'targets' => $rows ];
}

function iarf_course_language_expected_user_lookups( string $case ): array {
    if ( 'invalid_assignee' === $case ) return [ 999 ];
    if ( 'assignments' === $case ) return [ 503 ];
    return [];
}

function iarf_course_language_result_summary( $result, ?Throwable $thrown ): array {
    if ( $thrown ) return [ 'kind' => 'thrown', 'class' => get_class( $thrown ), 'message' => $thrown->getMessage() ];
    if ( is_wp_error( $result ) ) {
        $data = $result->get_error_data();
        return [ 'kind' => 'wp_error', 'code' => $result->get_error_code(), 'status' => is_array( $data ) ? ( $data['status'] ?? null ) : null ];
    }
    return [ 'kind' => 'success', 'content_revision' => is_array( $result ) ? ( $result['content_revision'] ?? null ) : null ];
}

/** Public touch_course keeps its signature, immediate notification and failure contract. */
function iarf_course_language_run_touch_case( string $case ): array {
    $spec = iarf_course_language_case_spec( $case );
    $db = new IARF_Course_Language_Transaction_DB( iarf_course_language_initial_rows(), [ 'en', 'pl', 'fr' ], $spec['db_results'] );
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['iarf_course_language_timeline'] = [];
    $GLOBALS['iarf_course_language_actions'] = [];
    $service = new IARF_LMS_Localization_Service();
    $result = $service->touch_course( 74 );
    $expected_steps = [ 'query:touch_revision' ];
    if ( 'touch_success' === $case ) {
        $expected_steps[] = 'get_var:content_revision';
        $expected_steps[] = 'hook:iarf_lms_course_revision_advanced:74:9';
        iarf_course_language_assert_same( 9, $result, 'Public touch_course lost the integer revision.' );
    } else {
        iarf_course_language_assert( is_wp_error( $result ), 'Failed public touch_course did not return WP_Error.' );
        iarf_course_language_assert_same( 'course_revision_failed', $result->get_error_code(), 'Public revision error code changed.' );
        iarf_course_language_assert_same( [ 'status' => 500 ], $result->get_error_data(), 'Public revision error status changed.' );
    }
    iarf_course_language_assert_same( $expected_steps, iarf_course_language_trace_tokens( $GLOBALS['iarf_course_language_timeline'] ), 'Public touch_course notification/SQL ordering changed.' );
    iarf_course_language_assert_same( [], $db->unknown_operations, 'Public touch_course performed an unknown operation.' );
    iarf_course_language_assert( $db->prepared_is_consumed(), 'Public touch_course did not consume its prepared query.' );
    iarf_course_language_assert_same( iarf_course_language_expected_state( $case, $spec ), $db->normalized_state(), 'Public touch_course state changed.' );
    return [ 'state' => $db->normalized_state(), 'steps' => $expected_steps ];
}

/** A notification/readback exception cannot turn a committed write into rollback. */
function iarf_course_language_run_postcommit_case( string $case ): array {
    $spec = iarf_course_language_case_spec( 'keep_target' );
    $db = new IARF_Course_Language_Transaction_DB( iarf_course_language_initial_rows(), [ 'en', 'pl', 'fr' ] );
    $GLOBALS['wpdb'] = $db;
    foreach ( [ 'timeline', 'actions', 'readbacks', 'user_lookups' ] as $name ) $GLOBALS['iarf_course_language_' . $name] = [];
    $GLOBALS['iarf_course_language_postcommit_fault'] = $case;
    $thrown = null;
    $result = null;
    try {
        $result = ( new IARF_Course_Language_Transaction_Readback_Service() )->replace_course_languages( 74, $spec['input'], 8 );
    } catch ( Throwable $error ) {
        $thrown = $error;
    } finally {
        unset( $GLOBALS['iarf_course_language_postcommit_fault'] );
    }
    $observation = [
        'result' => iarf_course_language_result_summary( $result, $thrown ),
        'steps' => iarf_course_language_trace_tokens( $GLOBALS['iarf_course_language_timeline'] ),
        'state' => $db->normalized_state(),
        'actions' => $GLOBALS['iarf_course_language_actions'],
    ];
    $GLOBALS['iarf_course_language_case_observations'][$case] = $observation;
    iarf_course_language_assert_same( [], $db->unknown_operations, 'Postcommit failure encountered an unknown database operation.' );
    iarf_course_language_assert( $db->prepared_is_consumed(), 'Postcommit failure did not consume its prepared query.' );
    $expected_steps = iarf_course_language_expected_trace( 'keep_target', $spec );
    if ( 'hook_exception' === $case ) array_pop( $expected_steps );
    iarf_course_language_assert( $thrown instanceof RuntimeException, 'Postcommit collaborator failure was not observed.' );
    iarf_course_language_assert_same( 'thrown', $observation['result']['kind'], 'Postcommit failure was converted into a save/rollback error.' );
    iarf_course_language_assert_same( 'Fixture postcommit ' . ( 'hook_exception' === $case ? 'hook' : 'readback' ) . ' failure.', $observation['result']['message'], 'Unexpected postcommit collaborator exception.' );
    iarf_course_language_assert_same( $expected_steps, $observation['steps'], 'Postcommit failure rolled back or continued unexpected work.' );
    iarf_course_language_assert_same( iarf_course_language_expected_state( 'keep_target', $spec ), $observation['state'], 'Postcommit failure lost committed course/target state.' );
    iarf_course_language_assert_same( [ [ 'iarf_lms_course_revision_advanced', 74, 9 ] ], $observation['actions'], 'Postcommit failure changed revision notification count.' );
    return $observation;
}

/** Database read failures stop replacement before any durable or postcommit work. */
function iarf_course_language_run_read_contract_case( string $case ): array {
    $input_languages = [
        'read_codes_failure' => 'pl',
        'read_registry_failure' => 'pl',
        'read_source_failure' => 'en',
        'read_source_absent' => 'en',
        'read_existing_failure' => 'fr',
        'empty_targets_create' => 'fr',
    ];
    if ( ! array_key_exists( $case, $input_languages ) ) throw new RuntimeException( 'Unknown course-language read case: ' . $case );

    $empty_create = 'empty_targets_create' === $case;
    $input = [ [ 'language' => $input_languages[$case] ] ];
    $initial_rows = $empty_create ? [] : iarf_course_language_initial_rows();
    $db_results = $empty_create ? [] : [ $case => true ];
    $db = new IARF_Course_Language_Transaction_DB( $initial_rows, [ 'en', 'pl', 'fr' ], $db_results );
    $GLOBALS['wpdb'] = $db;
    foreach ( [ 'timeline', 'actions', 'readbacks', 'user_lookups' ] as $name ) $GLOBALS['iarf_course_language_' . $name] = [];

    $result = null;
    $thrown = null;
    try {
        $result = ( new IARF_Course_Language_Transaction_Readback_Service() )->replace_course_languages( 74, $input, 8 );
    } catch ( Throwable $error ) {
        $thrown = $error;
    }

    $timeline = $GLOBALS['iarf_course_language_timeline'];
    $observed = [
        'result' => iarf_course_language_result_summary( $result, $thrown ),
        'steps' => iarf_course_language_trace_tokens( $timeline ),
        'state' => $db->normalized_state(),
        'write_payloads' => iarf_course_language_write_payloads( $timeline ),
        'bindings' => $db->prepared_calls,
        'unknown_operations' => $db->unknown_operations,
        'prepared_consumed' => $db->prepared_is_consumed(),
        'readbacks' => $GLOBALS['iarf_course_language_readbacks'],
        'actions' => $GLOBALS['iarf_course_language_actions'],
        'user_lookups' => $GLOBALS['iarf_course_language_user_lookups'],
    ];
    $GLOBALS['iarf_course_language_case_observations'][$case] = $observed;

    $templates = iarf_course_language_prepared_templates();
    $expected_bindings = [ [ 'sql' => $templates['target_codes'], 'bindings' => [ 74 ] ] ];
    if ( 'read_codes_failure' !== $case ) {
        $expected_bindings[] = [ 'sql' => $templates['registry_enabled'], 'bindings' => [ $input_languages[$case] ] ];
    }
    if ( in_array( $case, [ 'read_source_failure', 'read_source_absent', 'read_existing_failure', 'empty_targets_create' ], true ) ) {
        $expected_bindings[] = [ 'sql' => $templates['lock'], 'bindings' => [ 74 ] ];
        $expected_bindings[] = [ 'sql' => $templates['source'], 'bindings' => [ 74 ] ];
    }
    if ( in_array( $case, [ 'read_existing_failure', 'empty_targets_create' ], true ) ) {
        $expected_bindings[] = [ 'sql' => $templates['existing'], 'bindings' => [ 74 ] ];
    }

    $expected_error = [ 'kind' => 'wp_error', 'code' => 'course_languages_read_failed', 'status' => 503 ];
    if ( $empty_create ) {
        $empty_spec = [ 'input' => $input, 'revision' => 8, 'initial_de' => false, 'error' => null ];
        $expected_bindings = iarf_course_language_expected_prepared_calls( 'create', $empty_spec );
        $expected_steps = iarf_course_language_expected_trace( 'create', $empty_spec );
        $expected_state = [
            'course' => [
                'id' => 74, 'source_language' => 'en', 'content_revision' => 9,
                'status' => 'draft', 'published_revision_id' => 0,
                'publication_state' => 'draft', 'sync_state' => 'dirty',
            ],
            'targets' => [ 'fr' => [
                'course_id' => 74, 'language_code' => 'fr', 'delivery_level' => 'text',
                'workflow_status' => 'draft', 'completion_percent' => 0,
                'translator_user_id' => 0, 'reviewer_user_id' => 0,
            ] ],
        ];
        iarf_course_language_assert_same( [ 'kind' => 'success', 'content_revision' => 9 ], $observed['result'], 'Empty-target create did not return revision 9.' );
        iarf_course_language_assert_same( [ 'fixture' => 'working-language-readback' ], $result['languages'] ?? null, 'Empty-target create readback projection differed.' );
        iarf_course_language_assert_same( [ [ 'iarf_lms_course_revision_advanced', 74, 9 ] ], $observed['actions'], 'Empty-target create did not notify exactly once.' );
        iarf_course_language_assert_same( [ [ 74, true ] ], $observed['readbacks'], 'Empty-target create did not read back exactly once.' );
        iarf_course_language_assert_same( [ 'insert_target', 'prune_targets', 'touch_revision' ], array_column( $observed['write_payloads'], 'kind' ), 'Empty-target create used an unexpected write sequence.' );
    } else {
        $expected_steps = [ 'get_col:existing_target_codes' ];
        if ( 'read_codes_failure' !== $case ) $expected_steps[] = 'get_var:registry_enabled:' . $input_languages[$case];
        if ( in_array( $case, [ 'read_source_failure', 'read_source_absent', 'read_existing_failure' ], true ) ) {
            $expected_steps[] = 'query:start';
            $expected_steps[] = 'get_row:locked_course_revision';
            $expected_steps[] = 'get_var:source_language';
            if ( 'read_existing_failure' === $case ) $expected_steps[] = 'get_results:existing_target_rows';
            $expected_steps[] = 'query:rollback';
        }
        $failure_spec = [ 'initial_de' => false, 'error' => [ 'course_languages_read_failed', 503 ] ];
        $expected_state = iarf_course_language_expected_state( $case, $failure_spec );
        iarf_course_language_assert_same( $expected_error, $observed['result'], 'Database read failure did not return course_languages_read_failed/status 503.' );
        iarf_course_language_assert_same( [], $observed['write_payloads'], 'Database read failure performed a write.' );
        iarf_course_language_assert_same( [], $observed['actions'], 'Database read failure emitted a revision action.' );
        iarf_course_language_assert_same( [], $observed['readbacks'], 'Database read failure performed a readback.' );
    }

    iarf_course_language_assert_same( $expected_bindings, $observed['bindings'], 'Prepared SQL templates or bindings differed before the stopping read.' );
    iarf_course_language_assert_same( $expected_steps, $observed['steps'], 'Database, hook, or readback operation order differed.' );
    iarf_course_language_assert_same( $expected_state, $observed['state'], 'Modeled course or target state differed.' );
    iarf_course_language_assert_same( [], $observed['unknown_operations'], 'Strict wpdb fixture observed an unknown database operation.' );
    iarf_course_language_assert( $observed['prepared_consumed'], 'A prepared database query was not consumed.' );
    iarf_course_language_assert_same( [], $observed['user_lookups'], 'Unexpected WordPress user validation lookup occurred.' );
    return $observed;
}

function iarf_course_language_run_case( string $case ): array {
    if ( in_array( $case, [ 'read_codes_failure', 'read_registry_failure', 'read_source_failure', 'read_source_absent', 'read_existing_failure', 'empty_targets_create' ], true ) ) {
        return iarf_course_language_run_read_contract_case( $case );
    }
    if ( str_starts_with( $case, 'touch_' ) ) return iarf_course_language_run_touch_case( $case );
    if ( str_ends_with( $case, '_exception' ) ) return iarf_course_language_run_postcommit_case( $case );
    $spec = iarf_course_language_case_spec( $case );
    $initial_rows = iarf_course_language_initial_rows( $spec['initial_de'] );
    $enabled_languages = [ 'en', 'pl', 'fr' ];
    $db = new IARF_Course_Language_Transaction_DB( $initial_rows, $enabled_languages, $spec['db_results'] );
    $GLOBALS['wpdb'] = $db;
    $GLOBALS['iarf_course_language_timeline'] = [];
    $GLOBALS['iarf_course_language_actions'] = [];
    $GLOBALS['iarf_course_language_readbacks'] = [];
    $GLOBALS['iarf_course_language_user_lookups'] = [];

    $service = new IARF_Course_Language_Transaction_Readback_Service();
    $result = null;
    $thrown = null;
    try {
        $result = $service->replace_course_languages( 74, $spec['input'], $spec['revision'] );
    } catch ( Throwable $error ) {
        $thrown = $error;
    }

    $timeline = $GLOBALS['iarf_course_language_timeline'];
    $observed = [
        'result' => iarf_course_language_result_summary( $result, $thrown ),
        'steps' => iarf_course_language_trace_tokens( $timeline ),
        'state' => $db->normalized_state(),
        'write_payloads' => iarf_course_language_write_payloads( $timeline ),
        'bindings' => $db->prepared_calls,
        'unknown_operations' => $db->unknown_operations,
        'readbacks' => $GLOBALS['iarf_course_language_readbacks'],
        'actions' => $GLOBALS['iarf_course_language_actions'],
        'user_lookups' => $GLOBALS['iarf_course_language_user_lookups'],
    ];
    $GLOBALS['iarf_course_language_case_observations'][$case] = $observed;

    iarf_course_language_assert_same( [], $db->unknown_operations, 'Strict wpdb fixture observed an unknown or forbidden database operation.' );
    iarf_course_language_assert( $db->prepared_is_consumed(), 'A prepared database query was not consumed.' );
    iarf_course_language_assert_same( iarf_course_language_expected_prepared_calls( $case, $spec ), $db->prepared_calls, 'Prepared SQL templates or bindings differed.' );
    iarf_course_language_assert_same( iarf_course_language_expected_trace( $case, $spec ), $observed['steps'], 'Database, hook, or readback operation order differed.' );
    iarf_course_language_assert_write_contract( $case, $observed['write_payloads'] );
    iarf_course_language_assert_same( iarf_course_language_expected_state( $case, $spec ), $observed['state'], 'Modeled course or target state differed.' );
    iarf_course_language_assert_same( iarf_course_language_expected_user_lookups( $case ), $observed['user_lookups'], 'WordPress user validation lookups differed.' );

    if ( null !== $spec['error'] ) {
        iarf_course_language_assert( ! $thrown, 'Subject threw instead of returning its expected WP_Error.' );
        iarf_course_language_assert( is_wp_error( $result ), 'Expected the subject to return WP_Error.' );
        iarf_course_language_assert_same( $spec['error'][0], $result->get_error_code(), 'Unexpected WP_Error code.' );
        $error_data = $result->get_error_data();
        iarf_course_language_assert( is_array( $error_data ) && $spec['error'][1] === ( $error_data['status'] ?? null ), 'Unexpected WP_Error status.' );
    } else {
        iarf_course_language_assert( ! $thrown, 'Subject threw unexpectedly: ' . ( $thrown ? $thrown->getMessage() : '' ) );
        iarf_course_language_assert( ! is_wp_error( $result ) && is_array( $result ), 'Expected a successful language replacement result.' );
        iarf_course_language_assert_same( 9, $result['content_revision'] ?? null, 'Successful result did not return revision 9.' );
        iarf_course_language_assert_same( [ 'fixture' => 'working-language-readback' ], $result['languages'] ?? null, 'Readback projection differed from expected course-language state.' );
    }

    $expected_actions = in_array( $case, [ 'create', 'keep_target', 'delivery_change', 'assignments', 'disabled_existing', 'remove_all', 'zero_update', 'zero_prune', 'zero_start_commit' ], true )
        ? [ [ 'iarf_lms_course_revision_advanced', 74, 9 ] ]
        : [];
    iarf_course_language_assert_same( $expected_actions, $GLOBALS['iarf_course_language_actions'], 'Revision hook count or arguments differed.' );
    $expected_readbacks = null === $spec['error'] ? [ [ 74, true ] ] : [];
    iarf_course_language_assert_same( $expected_readbacks, $GLOBALS['iarf_course_language_readbacks'], 'Working-language readback count or arguments differed.' );
    if ( $GLOBALS['iarf_course_language_actions'] ) {
        $hook_position = array_search( 'hook:iarf_lms_course_revision_advanced:74:9', $observed['steps'], true );
        $commit_position = array_search( 'query:commit', $observed['steps'], true );
        iarf_course_language_assert( false !== $hook_position && false !== $commit_position && $commit_position < $hook_position, 'Revision hook was not observed after COMMIT.' );
    }
    if ( $GLOBALS['iarf_course_language_readbacks'] ) {
        $commit_position = array_search( 'query:commit', $observed['steps'], true );
        $readback_position = array_search( 'readback:74:working', $observed['steps'], true );
        iarf_course_language_assert( false !== $commit_position && false !== $readback_position && $commit_position < $readback_position, 'Working-language readback did not occur after COMMIT.' );
    }

    return $observed;
}

function iarf_course_language_parse_arguments( array $arguments ): array {
    $parsed = [ 'case' => null, 'service' => null, 'report' => null ];
    foreach ( $arguments as $argument ) {
        if ( str_starts_with( $argument, '--case=' ) ) $key = 'case';
        elseif ( str_starts_with( $argument, '--service=' ) ) $key = 'service';
        elseif ( str_starts_with( $argument, '--report=' ) ) $key = 'report';
        else throw new InvalidArgumentException( 'Unknown argument: ' . $argument );
        if ( null !== $parsed[$key] ) throw new InvalidArgumentException( 'Duplicate --' . $key . ' argument.' );
        $parsed[$key] = substr( $argument, strlen( '--' . $key . '=' ) );
    }
    return $parsed;
}

try {
    $arguments = iarf_course_language_parse_arguments( array_slice( $argv, 1 ) );
} catch ( Throwable $error ) {
    fwrite( STDERR, $error->getMessage() . "\n" );
    exit( 2 );
}

$service_path = $arguments['service'] ?? dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';
if ( ! str_starts_with( $service_path, DIRECTORY_SEPARATOR ) || ! is_file( $service_path ) ) {
    fwrite( STDERR, "--service must name an existing absolute PHP file.\n" );
    exit( 2 );
}
$service_path = realpath( $service_path );
if ( false === $service_path ) {
    fwrite( STDERR, "Could not resolve service file.\n" );
    exit( 2 );
}
require_once $service_path;
if ( ! class_exists( 'IARF_LMS_Localization_Service' ) ) {
    fwrite( STDERR, "The selected service file did not define IARF_LMS_Localization_Service.\n" );
    exit( 2 );
}

/** Only replaces the derived readback so this transaction test avoids unrelated media queries. */
final class IARF_Course_Language_Transaction_Readback_Service extends IARF_LMS_Localization_Service {
    public function get_course_languages( $course_id, $include_working = false, ?array $prefetched_media_tracks = null ) {
        if ( 74 !== (int) $course_id ) throw new RuntimeException( 'Readback used an unexpected course ID.' );
        $GLOBALS['iarf_course_language_readbacks'][] = [ (int) $course_id, (bool) $include_working ];
        $GLOBALS['iarf_course_language_timeline'][] = [ 'op' => 'readback', 'course_id' => (int) $course_id, 'include_working' => (bool) $include_working ];
        if ( 'readback_exception' === ( $GLOBALS['iarf_course_language_postcommit_fault'] ?? '' ) ) throw new RuntimeException( 'Fixture postcommit readback failure.' );
        return [ 'fixture' => 'working-language-readback' ];
    }
}

$case_names = iarf_course_language_cases();
if ( null !== $arguments['case'] ) {
    if ( ! in_array( $arguments['case'], $case_names, true ) ) {
        fwrite( STDERR, "Unknown --case. Supported cases: " . implode( ', ', $case_names ) . "\n" );
        exit( 2 );
    }
    $case_names = [ $arguments['case'] ];
}

if ( null !== $arguments['report'] ) {
    $report_path = $arguments['report'];
    if ( ! str_starts_with( $report_path, DIRECTORY_SEPARATOR ) || '' === basename( $report_path ) || ! is_dir( dirname( $report_path ) ) ) {
        fwrite( STDERR, "--report must name a file beneath an existing directory using an absolute path.\n" );
        exit( 2 );
    }
}

$GLOBALS['iarf_course_language_outcomes'] = [];
$GLOBALS['iarf_course_language_case_observations'] = [];
$counts = [ 'passed' => 0, 'failed' => 0 ];
foreach ( $case_names as $case ) {
    try {
        $observed = iarf_course_language_run_case( $case );
        $GLOBALS['iarf_course_language_outcomes'][$case] = [ 'status' => 'passed', 'observation' => $observed ];
        ++$counts['passed'];
        fwrite( STDOUT, "PASS {$case}\n" );
    } catch ( Throwable $error ) {
        $observation = $GLOBALS['iarf_course_language_case_observations'][$case] ?? null;
        $GLOBALS['iarf_course_language_outcomes'][$case] = [ 'status' => 'failed', 'error' => $error->getMessage(), 'observation' => $observation ];
        ++$counts['failed'];
        fwrite( STDERR, "FAIL {$case}: {$error->getMessage()}\n" );
    }
    unset( $observed );
}

$summary = [
    'service_path' => $service_path,
    'service_sha256' => hash_file( 'sha256', $service_path ),
    'php_version' => PHP_VERSION,
    'counts' => $counts,
    'cases' => $GLOBALS['iarf_course_language_outcomes'],
    'fixture_limit' => 'The strict wpdb fixture records SQL bindings and simulates row snapshots; it does not prove real database rollback or execute real SQL.',
];

if ( null !== $arguments['report'] ) {
    $encoded = json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
    if ( false === $encoded || false === file_put_contents( $arguments['report'], $encoded . "\n" ) ) {
        fwrite( STDERR, "Could not write the explicitly requested course-language trace report.\n" );
        exit( 2 );
    }
}

fwrite( STDOUT, 'Summary: ' . $counts['passed'] . ' passed, ' . $counts['failed'] . ' failed; service SHA-256 ' . $summary['service_sha256'] . "; PHP {$summary['php_version']}\n" );
exit( 0 === $counts['failed'] ? 0 : 1 );
