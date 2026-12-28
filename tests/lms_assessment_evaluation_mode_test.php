<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code = '', string $message = '', array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $value ) ) ?? ''; }
function sanitize_text_field( string $value ): string { return trim( strip_tags( $value ) ); }
function wp_kses_post( string $value ): string { return $value; }
function wp_generate_uuid4(): string { return '123e4567-e89b-42d3-a456-426614174000'; }
function user_can( $user_id, $capability ): bool { return false; }
function absint( $value ): int { return abs( (int) $value ); }

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-grading-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/assessments/class-assessment-attempt-repository.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/learning/class-learning-audit-service.php';

$assert = static function ( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Assessment evaluation-mode test failed: {$message}\n" );
        exit( 1 );
    }
};

$assessment_reflection = new ReflectionClass( IARF_LMS_Assessment_Service::class );
$assessment_service = $assessment_reflection->newInstanceWithoutConstructor();
$normalize = $assessment_reflection->getMethod( 'normalize_assessment' );
$normalized = $normalize->invoke( $assessment_service, [
    'assessment_type' => 'assignment',
    'title' => 'Portfolio review',
    'settings' => [
        'evaluation_mode' => 'pass_fail',
        'attempt_policy' => [ 'passing_percent' => 80 ],
    ],
    'items' => [
        [
            'item_uuid' => '123e4567-e89b-42d3-a456-426614174001',
            'item_type' => 'file_submission',
            'prompt' => 'Upload the portfolio.',
            'points' => 100,
            'options' => [],
        ],
    ],
], null );
$assert( ! is_wp_error( $normalized ), 'pass/fail normalization returned an error' );
$assert( 'pass_fail' === $normalized['settings']['evaluation_mode'], 'pass/fail mode was not preserved' );
$assert( 1.0 === (float) $normalized['items'][0]['points'], 'pass/fail retained a hidden author-supplied point weight' );

$graded = $normalize->invoke( $assessment_service, [
    'assessment_type' => 'assignment',
    'title' => 'Scored portfolio',
    'settings' => [ 'evaluation_mode' => 'graded' ],
    'items' => [
        [
            'item_uuid' => '123e4567-e89b-42d3-a456-426614174002',
            'item_type' => 'file_submission',
            'prompt' => 'Upload the portfolio.',
            'points' => 100,
            'options' => [],
        ],
    ],
], null );
$assert( 100.0 === (float) $graded['items'][0]['points'], 'graded mode did not preserve points' );

$grading_reflection = new ReflectionClass( IARF_LMS_Assessment_Grading_Service::class );
$grading_service = $grading_reflection->newInstanceWithoutConstructor();
$decision = $grading_reflection->getMethod( 'pass_decision' );
$assert( true === $decision->invoke( $grading_service, [ 'pass_decision' => true ] ), 'boolean Pass was not accepted' );
$assert( false === $decision->invoke( $grading_service, [ 'pass_decision' => '0' ] ), 'serialized Not passed was not accepted' );
$missing = $decision->invoke( $grading_service, [] );
$assert( is_wp_error( $missing ) && 'pass_decision_required' === $missing->get_error_code(), 'a missing manual decision did not fail closed' );
$invalid = $decision->invoke( $grading_service, [ 'pass_decision' => 'pass' ] );
$assert( is_wp_error( $invalid ) && 'invalid_pass_decision' === $invalid->get_error_code(), 'an ambiguous decision was accepted' );

$attempt_reflection = new ReflectionClass( IARF_LMS_Assessment_Attempt_Service::class );
$attempt_service = $attempt_reflection->newInstanceWithoutConstructor();
$attempt_mode = $attempt_reflection->getMethod( 'evaluation_mode' );
$assert( 'graded' === $attempt_mode->invoke( $attempt_service, [ 'attempt_snapshot' => [] ] ), 'legacy attempts do not default to graded mode' );
$assert( 'pass_fail' === $attempt_mode->invoke( $attempt_service, [ 'attempt_snapshot' => [ 'assessment' => [ 'evaluation_mode' => 'pass_fail' ] ] ] ), 'immutable pass/fail mode was not read from the attempt snapshot' );

$repository = new IARF_LMS_Assessment_Repository();
$repository_reflection = new ReflectionClass( IARF_LMS_Assessment_Repository::class );
$decode_object = $repository_reflection->getMethod( 'decode_object' );
$settings = [ 'evaluation_mode' => 'pass_fail', 'attempt_policy' => [ 'max_attempts' => 2 ] ];
$assert( $settings === $decode_object->invoke( $repository, $settings ), 'already-decoded assessment settings were erased during hydration' );
$assert( $settings === $decode_object->invoke( $repository, json_encode( $settings, JSON_THROW_ON_ERROR ) ), 'stored JSON assessment settings were not decoded' );

// Capture only the SQL boundary; native acceptance owns actual persistence and
// rollback. The real method must choose delivered levels before touching SQL.
$wpdb = new class {
    public string $prefix = 'fixture_';
    public array $writes = [];
    public function delete( $table, $where, $format ): int { $this->writes[] = [ 'delete', $where ]; return 1; }
    public function prepare( $sql, ...$values ): string { $this->writes[] = [ 'values', $values ]; return $sql; }
    public function query( $sql ): int { return 1; }
};
$replace_rubric = $grading_reflection->getMethod( 'replace_rubric_scores' );
$rubric_attempt = [ 'id' => 1, 'attempt_snapshot' => [ 'rubric' => [ [ 'criterion_uuid' => 'criterion', 'item_uuid' => 'item', 'points' => 10, 'levels' => [] ] ] ] ];
$rubric_response = [ 'item' => [ 'id' => 1 ] ];
$score = [ 'criterion_uuid' => 'criterion', 'item_uuid' => 'item', 'points' => 'garbage' ];
$invalid_points = $replace_rubric->invoke( $grading_service, $rubric_attempt, $rubric_response, [ $score ], 1 );
$assert( is_wp_error( $invalid_points ) && 'invalid_rubric_points' === $invalid_points->get_error_code() && [] === $wpdb->writes, 'nonnumeric rubric points silently become zero or write a replacement' );
$rubric_attempt['attempt_snapshot']['rubric'][0]['levels'] = [ [ 'level_uuid' => 'delivered', 'points' => 8 ] ];
$score['level_uuid'] = 'delivered';
$score['points'] = 999;
$valid_level = $replace_rubric->invoke( $grading_service, $rubric_attempt, $rubric_response, [ $score ], 1 );
$assert( true === $valid_level && 8.0 === $wpdb->writes[1][1][4], 'browser-supplied points override the selected immutable rubric level' );

$audit_context = ( new ReflectionClass( IARF_LMS_Learning_Audit_Service::class ) )->getMethod( 'bounded_context' );
$grading_context = [ 'attempt_revision' => 9, 'evaluation_mode' => 'pass_fail', 'passed' => false, 'from' => 'graded', 'to' => 'returned' ];
$assert(
    $grading_context === $audit_context->invoke( null, $grading_context + [ 'responses' => [ 'private answer' ], 'feedback' => 'private feedback', 'pass_decision' => false ] ),
    'grading audit loses revision/result/transition context or includes private grading content'
);

final class IARF_LMS_Access_Policy {
    public static function course( $id ): object { return (object) [ 'id' => $id ]; }
    public static function can_grade_assessments( $course, $actor ): bool { return true; }
    public static function can_view_participant_identity( $course, $actor ): bool { return true; }
}
$attempt_store = new class {
    public int $reads = 0;
    public function get( ...$args ): void { ++$this->reads; throw new RuntimeException( 'Unexpected attempt access after failed begin.' ); }
};
$begin_guard_service = new IARF_LMS_Assessment_Grading_Service( $attempt_store, new stdClass(), new stdClass() );
foreach ( [ false, true ] as $throw_begin ) {
    foreach ( [ 'save_draft', 'finalize', 'reopen' ] as $method ) {
        $wpdb = new class( $throw_begin ) {
            public array $queries = [];
            private bool $throw_begin;
            public function __construct( bool $throw_begin ) { $this->throw_begin = $throw_begin; }
            public function query( string $sql ) {
                $this->queries[] = $sql;
                if ( 'START TRANSACTION' === $sql ) {
                    if ( $this->throw_begin ) throw new RuntimeException( 'Injected begin failure.' );
                    return false;
                }
                return 0;
            }
        };
        $failed_begin = $begin_guard_service->{$method}( 1, 1, [ 'expected_attempt_revision' => 7 ], 1 );
        $assert( is_wp_error( $failed_begin ) && 500 === $failed_begin->get_error_data()['status'] && 0 === $attempt_store->reads && [ 'START TRANSACTION', 'ROLLBACK' ] === $wpdb->queries, "{$method} accesses an attempt or escapes after failed transaction begin" );
    }
}

// The SQL double applies the real repository's prepared LIMIT and cursor;
// service results must traverse the whole queue without exposing the sentinel.
$wpdb = new class {
    public string $prefix = 'fixture_';
    public string $users = 'fixture_users';
    public string $last_error = '';
    public array $rows = [];
    public function get_var( string $sql ): ?string { return null; }
    public array $parameters = [];
    public int $reads = 0;
    public function prepare( string $sql, ...$parameters ): string { $this->parameters = $parameters; return $sql; }
    public function get_results( string $sql, $format ): array {
        ++$this->reads;
        $cursor = str_contains( $sql, 'AND t.id < %d' ) ? $this->parameters[ count( $this->parameters ) - 2 ] : PHP_INT_MAX;
        return array_slice( array_values( array_filter( $this->rows, static fn( array $row ): bool => $row['id'] < $cursor ) ), 0, end( $this->parameters ) );
    }
};
foreach ( range( 101, 1 ) as $id ) $wpdb->rows[] = [ 'id' => (string) $id, 'user_id' => '8', 'user_email' => 'person8@example.test', 'attempt_snapshot' => '{}', 'idempotency_key' => 'private' ];
$queue_service = new IARF_LMS_Assessment_Grading_Service( new IARF_LMS_Assessment_Attempt_Repository(), new stdClass(), new stdClass() );
$page = $queue_service->queue( 1, [ 'per_page' => 100 ], 1 );
$assert( 100 === count( $page['items'] ) && '2' === $page['next_cursor'], 'maximum-size queue loses its continuation cursor or exposes the sentinel' );
$last = $queue_service->queue( 1, [ 'per_page' => 100, 'cursor' => $page['next_cursor'] ], 1 );
$assert( [ 1 ] === array_column( $last['items'], 'id' ) && null === $last['next_cursor'] && 2 === $wpdb->reads, 'maximum-size queue does not reach its final item in two bounded reads' );
$assert( ! array_key_exists( 'attempt_snapshot', $page['items'][0] ) && ! array_key_exists( 'idempotency_key', $page['items'][0] ), 'grading queue exposes private snapshot or request key' );
$ordinary = $queue_service->queue( 1, [], 1 );
$assert( 30 === count( $ordinary['items'] ) && '72' === $ordinary['next_cursor'], 'default30 queue pagination changed' );
$oversized = $queue_service->queue( 1, [ 'per_page' => 999 ], 1 );
$assert( 100 === count( $oversized['items'] ) && '2' === $oversized['next_cursor'], 'oversized request exceeds public100 page bound or loses continuation' );
$wpdb->rows = array_slice( $wpdb->rows, 0, 100 );
$exact = $queue_service->queue( 1, [ 'per_page' => 100 ], 1 );
$assert( 100 === count( $exact['items'] ) && null === $exact['next_cursor'], 'exact100 queue reports a nonexistent next page' );

fwrite( STDOUT, "Assessment evaluation-mode and grading boundary behavior passed.\n" );
