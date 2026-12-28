<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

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

function sanitize_key( $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ?? '' );
}

function current_time( string $type, bool $gmt = false ): string {
    return '2026-07-22 10:00:00';
}

/** @var array<int,array<string,mixed>> */
$GLOBALS['iarf_retry_scheduled_actions'] = [];

function as_has_scheduled_action( string $hook, array $args, string $group ): bool {
    return false;
}

function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group, bool $unique = false ): int {
    $GLOBALS['iarf_retry_scheduled_actions'][] = compact( 'timestamp', 'hook', 'args', 'group', 'unique' );
    return 123;
}

final class IARF_Retry_Revival_Test_DB {
    public string $prefix = 'wp_';
    public string $selected_status;
    /** @var string[] */
    public array $queries = [];
    /** @var array<int,array{table:string,data:array,where:array}> */
    public array $updates = [];

    public function __construct( string $selected_status ) {
        $this->selected_status = $selected_status;
    }

    public function prepare( string $query, ...$args ): string {
        foreach ( $args as $arg ) {
            $query = (string) preg_replace_callback(
                '/%[dfs]/',
                static function( array $match ) use ( $arg ): string {
                    if ( '%d' === $match[0] ) return (string) (int) $arg;
                    if ( '%f' === $match[0] ) return (string) (float) $arg;
                    return "'" . str_replace( "'", "''", (string) $arg ) . "'";
                },
                $query,
                1
            );
        }
        return $query;
    }

    public function get_row( string $query, $output = null ) {
        if ( false !== strpos( $query, 'iarf_lms_sync_jobs' ) ) {
            return (object) [
                'id' => 44,
                'course_id' => 5,
                'revision_id' => 9,
                'job_type' => 'media_validate',
                'job_order' => 0,
                'job_status' => $this->selected_status,
            ];
        }
        if ( false !== strpos( $query, 'iarf_lms_course_revisions' ) ) {
            if ( ARRAY_A === $output ) {
                return [
                    'id' => '9',
                    'course_id' => '5',
                    'content_revision' => '2',
                    'revision_state' => 'candidate',
                    'checksum' => 'checksum',
                    'payload' => '{}',
                    'failure_code' => '',
                    'failure_message' => null,
                    'created_at' => '2026-07-22 09:00:00',
                    'published_at' => null,
                ];
            }
            return (object) [
                'id' => 9,
                'course_id' => 5,
                'content_revision' => 2,
                'revision_state' => 'failed',
            ];
        }
        if ( false !== strpos( $query, 'iarf_lms_courses' ) ) {
            if ( ARRAY_A === $output ) {
                return [
                    'content_revision' => '2',
                    'publication_state' => 'candidate',
                    'sync_state' => 'queued',
                    'published_revision_id' => '0',
                ];
            }
            return (object) [
                'id' => 5,
                'content_revision' => 2,
            ];
        }
        return null;
    }

    public function get_results( string $query, $output = null ): array {
        return [
            [
                'id' => '44',
                'job_type' => 'media_validate',
                'job_order' => '0',
                'job_status' => 'queued',
                'attempts' => '0',
                'next_attempt_at' => '2026-07-22 10:00:00',
                'last_error' => null,
                'completed_at' => null,
            ],
            [
                'id' => '45',
                'job_type' => 'promote',
                'job_order' => '1',
                'job_status' => 'queued',
                'attempts' => '0',
                'next_attempt_at' => '2026-07-22 10:00:00',
                'last_error' => null,
                'completed_at' => null,
            ],
        ];
    }

    public function query( string $query ): int {
        $this->queries[] = $query;
        return 1;
    }

    public function update( string $table, array $data, array $where ): int {
        $this->updates[] = compact( 'table', 'data', 'where' );
        return 1;
    }
}

function retry_revival_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS publication retry revival test failed: {$message}\n" );
        exit( 1 );
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

$retryable_db = new IARF_Retry_Revival_Test_DB( 'dead_letter' );
$GLOBALS['wpdb'] = $retryable_db;
$GLOBALS['iarf_retry_scheduled_actions'] = [];
$service = new IARF_LMS_Publication_Service();
$result = $service->retry_job( 5, 44 );

retry_revival_assert( ! is_wp_error( $result ), 'the causal dead-letter job was not accepted for retry' );
retry_revival_assert( $result['current'] === true && $result['terminal'] === false, 'revived publication status does not identify the current non-terminal candidate' );
retry_revival_assert( is_int( $result['poll_after'] ) && $result['recommended_action'] === 'poll', 'revived publication status does not provide bounded polling guidance' );
retry_revival_assert( $result['status_url'] === '/iarf-lms/v1/courses/5/publication-requests/9', 'publication status did not return a stable polling URL' );
retry_revival_assert( in_array( 'START TRANSACTION', $retryable_db->queries, true ), 'retry did not lock its state changes in a transaction' );
retry_revival_assert( in_array( 'COMMIT', $retryable_db->queries, true ), 'retry state changes were not committed' );
retry_revival_assert( ! in_array( 'ROLLBACK', $retryable_db->queries, true ), 'a valid retry unexpectedly rolled back' );

$selected_reset = array_values( array_filter(
    $retryable_db->updates,
    static fn( array $update ): bool => 'wp_iarf_lms_sync_jobs' === $update['table'] && 44 === (int) ( $update['where']['id'] ?? 0 )
) );
retry_revival_assert( 1 === count( $selected_reset ), 'the selected failed job was not reset exactly once' );
retry_revival_assert( 'queued' === ( $selected_reset[0]['data']['job_status'] ?? '' ), 'the selected failed job was not returned to queued' );
retry_revival_assert( 0 === ( $selected_reset[0]['data']['attempts'] ?? -1 ), 'manual retry did not reset the attempt budget' );

$revival_sql = implode( "\n", array_filter(
    $retryable_db->queries,
    static fn( string $query ): bool => false !== strpos( $query, "job_status = 'cancelled'" )
) );
retry_revival_assert( false !== strpos( $revival_sql, 'WHERE revision_id = 9' ), 'downstream revival is not scoped to the exact revision' );
retry_revival_assert( false !== strpos( $revival_sql, 'job_order > 0' ), 'downstream revival can restart an earlier or causal job' );
retry_revival_assert( false !== strpos( $revival_sql, "job_status = 'cancelled'" ), 'downstream cancelled jobs are not revived' );

$revision_reopened = array_values( array_filter(
    $retryable_db->updates,
    static fn( array $update ): bool => 'wp_iarf_lms_course_revisions' === $update['table'] && 'candidate' === ( $update['data']['revision_state'] ?? '' )
) );
$course_reopened = array_values( array_filter(
    $retryable_db->updates,
    static fn( array $update ): bool => 'wp_iarf_lms_courses' === $update['table'] && 'candidate' === ( $update['data']['publication_state'] ?? '' ) && 'queued' === ( $update['data']['sync_state'] ?? '' )
) );
retry_revival_assert( 1 === count( $revision_reopened ), 'the failed immutable revision was not reopened as the candidate' );
retry_revival_assert( 1 === count( $course_reopened ), 'the course publication state was not reopened revision-safely' );
retry_revival_assert( 2 === (int) ( $course_reopened[0]['where']['content_revision'] ?? 0 ), 'course reopen lacks the current-revision compare-and-set guard' );
retry_revival_assert( 1 === count( $GLOBALS['iarf_retry_scheduled_actions'] ), 'the accepted causal job was not scheduled exactly once' );
retry_revival_assert( [ 'job_id' => 44 ] === $GLOBALS['iarf_retry_scheduled_actions'][0]['args'], 'the scheduler received the wrong retry job' );

$cancelled_db = new IARF_Retry_Revival_Test_DB( 'cancelled' );
$GLOBALS['wpdb'] = $cancelled_db;
$GLOBALS['iarf_retry_scheduled_actions'] = [];
$cancelled_result = $service->retry_job( 5, 44 );

retry_revival_assert( is_wp_error( $cancelled_result ), 'a cancelled downstream job was accepted as a direct retry target' );
retry_revival_assert( 'sync_job_not_retryable' === $cancelled_result->get_error_code(), 'cancelled retry returned the wrong conflict code' );
retry_revival_assert( in_array( 'ROLLBACK', $cancelled_db->queries, true ), 'rejected cancelled retry did not roll back' );
retry_revival_assert( [] === $cancelled_db->updates, 'rejected cancelled retry mutated outbox or publication state' );
retry_revival_assert( [] === $GLOBALS['iarf_retry_scheduled_actions'], 'rejected cancelled retry reached the scheduler' );

echo "LMS publication retry revival test passed.\n";
