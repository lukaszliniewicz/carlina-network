<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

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

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

final class IARF_Publication_Lease_Characterization_DB {
    public string $prefix = 'wp_';
    public $query_result = 1;
    public $owned_result = 0;
    public $update_result = 1;
    public array $prepare_calls = [];
    public array $query_calls = [];
    public array $get_var_calls = [];
    public array $update_calls = [];

    public function prepare( string $query, ...$bindings ): string {
        $this->prepare_calls[] = [ 'template' => $query, 'bindings' => $bindings ];
        return $query;
    }

    public function query( string $query ) {
        $this->query_calls[] = $query;
        return $this->query_result;
    }

    public function get_var( string $query ) {
        $this->get_var_calls[] = $query;
        return $this->owned_result;
    }

    public function update( string $table, array $data, array $where ) {
        $this->update_calls[] = [ 'table' => $table, 'data' => $data, 'where' => $where ];
        return $this->update_result;
    }

    public function get_row( string $query ) { throw new RuntimeException( 'Unexpected wpdb::get_row: ' . $query ); }
    public function get_results( string $query ) { throw new RuntimeException( 'Unexpected wpdb::get_results: ' . $query ); }
    public function get_col( string $query ) { throw new RuntimeException( 'Unexpected wpdb::get_col: ' . $query ); }
    public function insert( ...$arguments ) { throw new RuntimeException( 'Unexpected wpdb::insert.' ); }
    public function delete( ...$arguments ) { throw new RuntimeException( 'Unexpected wpdb::delete.' ); }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

function publication_lease_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS publication job lease store test failed: {$message}\n" );
        exit( 1 );
    }
}

function publication_lease_setup( array $responses = [] ): array {
    $db = new IARF_Publication_Lease_Characterization_DB();
    foreach ( $responses as $key => $value ) $db->$key = $value;
    $GLOBALS['wpdb'] = $db;
    return [ $db, new IARF_LMS_Publication_Service() ];
}

function publication_lease_api( $kind, $object ) {
    return [ 'kind' => $kind, 'object' => $object ];
}

function publication_lease_invoke( array $api, string $operation, array $arguments ) {
    if ( 'service' === $api['kind'] ) {
        $method_names = [
            'claim' => 'claim_job',
            'heartbeat' => 'heartbeat_job_lease',
            'finish' => 'finish_leased_job',
        ];
        $method = new ReflectionMethod( IARF_LMS_Publication_Service::class, $method_names[$operation] );
        $method->setAccessible( true );
        return $method->invokeArgs( $api['object'], $arguments );
    }

    return call_user_func_array( [ $api['object'], $operation ], $arguments );
}

function publication_lease_error_assert( $value, string $code, string $message, array $data, string $case ): void {
    publication_lease_assert( is_wp_error( $value ), "{$case} did not return WP_Error." );
    publication_lease_assert( $code === $value->get_error_code(), "{$case} returned an unexpected error code." );
    publication_lease_assert( $message === $value->get_error_message(), "{$case} returned an unexpected error message." );
    publication_lease_assert( $data === $value->get_error_data(), "{$case} returned unexpected error data." );
}

function publication_lease_assert_fragments( string $query, array $fragments, string $case ): void {
    foreach ( $fragments as $fragment ) {
        publication_lease_assert( false !== strpos( $query, $fragment ), "{$case} query omitted predicate/statement fragment: {$fragment}" );
    }
}

function publication_lease_test_claim( array $api ): void {
    $job = (object) [ 'id' => '41' ];
    [ $db ] = publication_lease_setup( [ 'query_result' => 1 ] );
    $token = publication_lease_invoke( $api, 'claim', [ $job, true ] );
    publication_lease_assert( is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token ), 'claim did not return a 64-character lowercase hexadecimal lease token.' );
    publication_lease_assert( 1 === count( $db->prepare_calls ) && 1 === count( $db->query_calls ) && [] === $db->get_var_calls && [] === $db->update_calls, 'default claim did not issue exactly one prepared update and no reads/extra writes.' );
    $prepared = $db->prepare_calls[0];
    publication_lease_assert( [ $token, 41 ] === $prepared['bindings'], 'default claim binding order or integer job ID changed.' );
    publication_lease_assert( [ $prepared['template'] ] === $db->query_calls, 'claim executed a query other than its captured prepared template.' );
    publication_lease_assert_fragments( $prepared['template'], [
        'UPDATE wp_iarf_lms_sync_jobs',
        "SET job_status = 'running', lease_token = %s, locked_at = UTC_TIMESTAMP()",
        'started_at = UTC_TIMESTAMP(), attempts = attempts + 1',
        'WHERE id = %d AND job_status IN (\'queued\',\'failed\')',
        'AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())',
    ], 'default claim' );

    [ $db ] = publication_lease_setup( [ 'query_result' => '1' ] );
    $token = publication_lease_invoke( $api, 'claim', [ $job ] );
    publication_lease_assert( is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token ), 'claim default argument did not accept one affected row.' );
    publication_lease_assert( 1 === count( $db->prepare_calls ) && false !== strpos( $db->prepare_calls[0]['template'], 'next_attempt_at' ), 'omitted due-time argument did not retain the due-time predicate.' );

    [ $db ] = publication_lease_setup( [ 'query_result' => 1 ] );
    $token = publication_lease_invoke( $api, 'claim', [ $job, false ] );
    publication_lease_assert( is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $token ), 'claim with due-time enforcement disabled did not return its lease token.' );
    publication_lease_assert( 1 === count( $db->prepare_calls ) && 1 === count( $db->query_calls ) && [] === $db->get_var_calls, 'due-time bypass claim issued extra database calls.' );
    $without_due = $db->prepare_calls[0]['template'];
    publication_lease_assert( false === strpos( $without_due, 'next_attempt_at' ), 'explicit false did not omit the due-time predicate.' );
    publication_lease_assert( [ $token, 41 ] === $db->prepare_calls[0]['bindings'], 'due-time bypass changed claim binding order.' );
    $base_predicates = str_replace( ' AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())', '', $prepared['template'] );
    publication_lease_assert( $base_predicates === $without_due, 'disabling due-time enforcement changed SQL beyond removing the due-time predicate.' );

    foreach ( [ 0, false, 2 ] as $affected ) {
        [ $db ] = publication_lease_setup( [ 'query_result' => $affected ] );
        $result = publication_lease_invoke( $api, 'claim', [ $job, true ] );
        publication_lease_assert( null === $result, 'claim accepted affected-row result ' . var_export( $affected, true ) . '.' );
        publication_lease_assert( 1 === count( $db->prepare_calls ) && 1 === count( $db->query_calls ) && [] === $db->get_var_calls, 'unsuccessful claim did not stop after its single conditional update.' );
    }
}

function publication_lease_test_heartbeat( array $api ): void {
    [ $db ] = publication_lease_setup();
    $empty = publication_lease_invoke( $api, 'heartbeat', [ 73, '' ] );
    publication_lease_error_assert( $empty, 'publication_job_lease_lost', 'The publication worker has no lease.', [ 'status' => 409 ], 'empty-token heartbeat' );
    publication_lease_assert( [] === $db->prepare_calls && [] === $db->query_calls && [] === $db->get_var_calls && [] === $db->update_calls, 'empty-token heartbeat touched the database.' );

    [ $db ] = publication_lease_setup( [ 'query_result' => 1 ] );
    $changed = publication_lease_invoke( $api, 'heartbeat', [ '73', 'lease-current' ] );
    publication_lease_assert( true === $changed, 'one changed row did not prove heartbeat ownership.' );
    publication_lease_assert( 1 === count( $db->prepare_calls ) && 1 === count( $db->query_calls ) && [] === $db->get_var_calls && [] === $db->update_calls, 'changed-row heartbeat issued fallback reads or extra statements.' );
    publication_lease_assert( [ [ 73, 'lease-current' ] ] === array_column( $db->prepare_calls, 'bindings' ), 'heartbeat update binding order changed.' );
    publication_lease_assert_fragments( $db->prepare_calls[0]['template'], [
        'UPDATE wp_iarf_lms_sync_jobs',
        'SET locked_at = UTC_TIMESTAMP()',
        "WHERE id = %d AND lease_token = %s AND job_status = 'running'",
    ], 'heartbeat update' );

    [ $db ] = publication_lease_setup( [ 'query_result' => false, 'owned_result' => 1 ] );
    $failed = publication_lease_invoke( $api, 'heartbeat', [ 73, 'lease-current' ] );
    publication_lease_error_assert( $failed, 'publication_job_heartbeat_failed', 'The publication worker could not renew its lease. Please retry.', [ 'status' => 503, 'retryable' => true ], 'failed heartbeat write' );
    publication_lease_assert( 1 === count( $db->prepare_calls ) && 1 === count( $db->query_calls ) && [] === $db->get_var_calls && [] === $db->update_calls, 'failed heartbeat write must stop without an ownership read that can hide the renewal failure.' );

    foreach ( [ [ 0, 1, true, 'same-second zero' ], [ 0, 0, false, 'lost lease' ] ] as [ $query_result, $owned_result, $expected, $case ] ) {
        [ $db ] = publication_lease_setup( [ 'query_result' => $query_result, 'owned_result' => $owned_result ] );
        $result = publication_lease_invoke( $api, 'heartbeat', [ 73, 'lease-current' ] );
        if ( $expected ) {
            publication_lease_assert( true === $result, "{$case} ownership fallback did not return true." );
        } else {
            publication_lease_error_assert( $result, 'publication_job_lease_lost', 'Another worker now owns this publication job.', [ 'status' => 409 ], $case );
        }
        publication_lease_assert( 2 === count( $db->prepare_calls ) && 1 === count( $db->query_calls ) && 1 === count( $db->get_var_calls ) && [] === $db->update_calls, "{$case} did not perform exactly one update and one ownership read." );
        publication_lease_assert( [ [ 73, 'lease-current' ], [ 73, 'lease-current' ] ] === array_column( $db->prepare_calls, 'bindings' ), "{$case} update/read binding order changed." );
        publication_lease_assert_fragments( $db->prepare_calls[1]['template'], [
            'SELECT COUNT(*) FROM wp_iarf_lms_sync_jobs',
            "WHERE id = %d AND lease_token = %s AND job_status = 'running'",
        ], "{$case} ownership read" );
    }
}

/** The write stamp is checked separately: it must be the UTC time of the write, and every other column must match exactly. */
function publication_lease_without_stamp( array $calls ): array {
    foreach ( $calls as $i => $call ) unset( $calls[ $i ]['data']['updated_at'] );
    return $calls;
}

function publication_lease_stamped_utc( array $calls ): bool {
    if ( [] === $calls ) return false;
    foreach ( $calls as $call ) {
        $stamp = $call['data']['updated_at'] ?? null;
        if ( ! is_string( $stamp ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $stamp ) || abs( strtotime( $stamp . ' UTC' ) - time() ) > 120 ) return false;
    }
    return true;
}

function publication_lease_test_finish( array $api ): void {
    $data = [ 'job_status' => 'succeeded', 'next_attempt_at' => null, 'last_error' => 'complete' ];
    foreach ( [ [ 1, true ], [ 0, false ], [ false, false ], [ 2, false ] ] as [ $affected, $expected ] ) {
        [ $db ] = publication_lease_setup( [ 'update_result' => $affected ] );
        $result = publication_lease_invoke( $api, 'finish', [ '73', 'lease-current', $data ] );
        publication_lease_assert( $expected === $result, 'finish returned the wrong boolean for affected-row result ' . var_export( $affected, true ) . '.' );
        publication_lease_assert( [ [ 'table' => 'wp_iarf_lms_sync_jobs', 'data' => $data, 'where' => [ 'id' => 73, 'lease_token' => 'lease-current', 'job_status' => 'running' ] ] ] === publication_lease_without_stamp( $db->update_calls ) && publication_lease_stamped_utc( $db->update_calls ), 'finish changed the compare-and-set table, payload, key order, or fence values.' );
        publication_lease_assert( [] === $db->prepare_calls && [] === $db->query_calls && [] === $db->get_var_calls, 'finish issued an extra prepared query or read.' );
    }
}

function publication_lease_test_delegate_parity(): void {
    $job = (object) [ 'id' => 41 ];

    [ $service_db, $service ] = publication_lease_setup( [ 'query_result' => 1 ] );
    $service_token = publication_lease_invoke( publication_lease_api( 'service', $service ), 'claim', [ $job ] );
    [ $store_db ] = publication_lease_setup( [ 'query_result' => 1 ] );
    $store = new IARF_LMS_Publication_Job_Lease_Store();
    $store_token = $store->claim( $job );
    publication_lease_assert( is_string( $service_token ) && is_string( $store_token ), 'service and store default claim results have different types.' );
    publication_lease_assert( 1 === preg_match( '/^[a-f0-9]{64}$/', $service_token ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $store_token ), 'service/store claim parity returned a malformed token.' );
    publication_lease_assert( $service_db->prepare_calls[0]['template'] === $store_db->prepare_calls[0]['template'], 'service claim delegate changed the SQL template.' );
    publication_lease_assert( $service_db->prepare_calls[0]['bindings'][1] === $store_db->prepare_calls[0]['bindings'][1] && $service_db->query_calls === $store_db->query_calls, 'service claim delegate changed bindings other than its random fence.' );

    [ $service_db, $service ] = publication_lease_setup( [ 'query_result' => 0, 'owned_result' => 1 ] );
    $service_heartbeat = publication_lease_invoke( publication_lease_api( 'service', $service ), 'heartbeat', [ 73, 'lease-current' ] );
    [ $store_db ] = publication_lease_setup( [ 'query_result' => 0, 'owned_result' => 1 ] );
    $store_heartbeat = ( new IARF_LMS_Publication_Job_Lease_Store() )->heartbeat( 73, 'lease-current' );
    publication_lease_assert( $service_heartbeat === $store_heartbeat && $service_db->prepare_calls === $store_db->prepare_calls && $service_db->query_calls === $store_db->query_calls && $service_db->get_var_calls === $store_db->get_var_calls, 'service heartbeat delegate differs from the public store behavior.' );

    $data = [ 'job_status' => 'succeeded', 'last_error' => 'complete' ];
    [ $service_db, $service ] = publication_lease_setup( [ 'update_result' => 1 ] );
    $service_finish = publication_lease_invoke( publication_lease_api( 'service', $service ), 'finish', [ 73, 'lease-current', $data ] );
    [ $store_db ] = publication_lease_setup( [ 'update_result' => 1 ] );
    $store_finish = ( new IARF_LMS_Publication_Job_Lease_Store() )->finish( 73, 'lease-current', $data );
    publication_lease_assert( $service_finish === $store_finish && $service_db->update_calls === $store_db->update_calls && $service_db->query_calls === $store_db->query_calls, 'service finish delegate differs from the public store behavior.' );
}

$service_api = null;
if ( '--baseline' === ( $argv[1] ?? null ) ) {
    [ , $service ] = publication_lease_setup();
    $service_api = publication_lease_api( 'service', $service );
    publication_lease_test_claim( $service_api );
    publication_lease_test_heartbeat( $service_api );
    publication_lease_test_finish( $service_api );
    echo "LMS publication job lease store baseline characterization passed.\n";
    exit( 0 );
}

[ , $service ] = publication_lease_setup();
$service_api = publication_lease_api( 'service', $service );
publication_lease_test_claim( $service_api );
publication_lease_test_heartbeat( $service_api );
publication_lease_test_finish( $service_api );

$store_api = publication_lease_api( 'store', new IARF_LMS_Publication_Job_Lease_Store() );
publication_lease_test_claim( $store_api );
publication_lease_test_heartbeat( $store_api );
publication_lease_test_finish( $store_api );
publication_lease_test_delegate_parity();

echo "LMS publication job lease store test passed.\n";
