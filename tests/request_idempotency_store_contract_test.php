<?php
/** Executable contract tests for the durable request idempotency ledger. */
declare( strict_types=1 );

define( 'ABSPATH', __DIR__ . '/fixtures/wp/' );
define( 'HOUR_IN_SECONDS', 3600 );

final class WP_Error {
    private $code; private $message; private $data;
    public function __construct( $code, $message = '', $data = [] ) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action() {}
function get_option() { return false; }
function update_option() { return true; }
function wp_next_scheduled() { return false; }
function wp_schedule_event() { return true; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_generate_uuid4() { static $i = 0; return '00000000-0000-4000-8000-' . str_pad( (string) ++$i, 12, '0', STR_PAD_LEFT ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }

final class Request_Idempotency_Test_Request {
    private $headers = [];
    public function __construct( array $headers = [] ) {
        foreach ( $headers as $name => $value ) $this->headers[ strtolower( (string) $name ) ] = (string) $value;
    }
    public function get_header( $name ) { return $this->headers[ strtolower( (string) $name ) ] ?? ''; }
}

final class Request_Idempotency_Test_WPDB {
    public $prefix = 'wp_'; public $insert_id = 0; public $rows = []; public $last_error = '';
    private $next_id = 1;
    public function get_charset_collate() { return ''; }
    public function esc_like( $value ) { return $value; }
    public function prepare( $query, ...$args ) {
        $i = 0;
        return preg_replace_callback( '/%[dis]/', static function( $match ) use ( &$i, $args ) {
            $v = $args[ $i++ ] ?? '';
            if ( '%i' === $match[0] ) return '`' . str_replace( '`', '``', (string) $v ) . '`';
            return $match[0] === '%d' ? (string) (int) $v : "'" . str_replace( "'", "''", (string) $v ) . "'";
        }, $query );
    }
    public function insert( $table, $data ) {
        unset( $table );
        foreach ( $this->rows as $row ) if ( $row['actor_id'] === $data['actor_id'] && $row['operation'] === $data['operation'] && $row['key_hash'] === $data['key_hash'] ) return false;
        $this->insert_id = $this->next_id++; $data['id'] = $this->insert_id; $this->rows[ $this->insert_id ] = $data; return 1;
    }
    public function get_row( $query ) {
        if ( preg_match( '/WHERE id = (\d+)$/', $query, $id ) ) return isset( $this->rows[ (int) $id[1] ] ) ? (object) $this->rows[ (int) $id[1] ] : null;
        preg_match( '/actor_id = (\d+)/', $query, $actor ); preg_match( "/operation = '([^']+)'/", $query, $operation ); preg_match( "/key_hash = '([^']+)'/", $query, $key );
        foreach ( $this->rows as $row ) if ( (int) $row['actor_id'] === (int) ( $actor[1] ?? 0 ) && $row['operation'] === ( $operation[1] ?? '' ) && $row['key_hash'] === ( $key[1] ?? '' ) ) return (object) $row;
        return null;
    }
    public function update( $table, $data, $where ) {
        unset( $table ); $id = (int) $where['id'];
        if ( ! isset( $this->rows[ $id ] ) ) return 0;
        if ( ! $this->matches( $this->rows[ $id ], $where ) ) return 0;
        $this->rows[ $id ] = array_merge( $this->rows[ $id ], $data ); return 1;
    }
    public function delete( $table, $where ) {
        unset( $table ); $id = (int) $where['id'];
        if ( ! isset( $this->rows[ $id ] ) || ! $this->matches( $this->rows[ $id ], $where ) ) return 0;
        unset( $this->rows[ $id ] ); return 1;
    }
    private function matches( $row, $where ) {
        foreach ( $where as $field => $value ) {
            if ( ! array_key_exists( $field, $row ) ) return false;
            if ( in_array( $field, [ 'id', 'actor_id', 'http_status' ], true ) ) {
                if ( (int) $row[ $field ] !== (int) $value ) return false;
            } elseif ( $row[ $field ] !== $value ) return false;
        }
        return true;
    }
    public function query( $query ) {
        if ( ! preg_match( '/DELETE FROM .* WHERE id = (\d+)/', $query, $id ) ) {
            $removed = 0;
            foreach ( $this->rows as $id => $row ) {
                if ( (string) $row['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) ) { unset( $this->rows[ $id ] ); $removed++; }
            }
            return $removed;
        }
        $id = (int) $id[1]; if ( ! isset( $this->rows[ $id ] ) ) return 0;
        $where = [ 'id' => $id ];
        preg_match_all( "/\\b([a-z_]+)\\s*=\\s*'((?:''|[^'])*)'/", $query, $predicates, PREG_SET_ORDER );
        foreach ( $predicates as $predicate ) $where[ $predicate[1] ] = str_replace( "''", "'", $predicate[2] );
        if ( ! $this->matches( $this->rows[ $id ], $where ) ) return 0;
        if ( preg_match( "/expires_at\\s*<=\\s*'([^']+)'/", $query, $expiry ) && (string) $this->rows[ $id ]['expires_at'] > $expiry[1] ) return 0;
        unset( $this->rows[ $id ] ); return 1;
    }
    public function get_var() { return 'wp_iarf_request_idempotency'; }
}
$GLOBALS['wpdb'] = new Request_Idempotency_Test_WPDB();
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-request-idempotency-store.php';

function request_idempotency_assert( $condition, $message ) { if ( ! $condition ) { fwrite( STDERR, "Request idempotency test failed: {$message}\n" ); exit( 1 ); } }

$store = new IARF_Request_Idempotency_Store();
$body_key = 'request-idempotency-body-v1';
$header_key = 'request-idempotency-header-v1';
$matching_key = 'request-idempotency-matching-v1';
$mismatch_body_key = 'request-idempotency-mismatch-body-v1';
$mismatch_header_key = 'request-idempotency-mismatch-header-v1';
request_idempotency_assert( IARF_Request_Idempotency_Store::key_from_request( new Request_Idempotency_Test_Request(), [ 'idempotency_key' => $body_key ] ) === $body_key, 'body-only idempotency key is accepted' );
request_idempotency_assert( IARF_Request_Idempotency_Store::key_from_request( new Request_Idempotency_Test_Request( [ 'Idempotency-Key' => $header_key ] ) ) === $header_key, 'header-only idempotency key is accepted' );
request_idempotency_assert( IARF_Request_Idempotency_Store::key_from_request( new Request_Idempotency_Test_Request( [ 'Idempotency-Key' => $matching_key ] ), [ 'idempotency_key' => $matching_key ] ) === $matching_key, 'matching body and header idempotency keys are accepted' );
$mismatch = IARF_Request_Idempotency_Store::key_from_request( new Request_Idempotency_Test_Request( [ 'Idempotency-Key' => $mismatch_header_key ] ), [ 'idempotency_key' => $mismatch_body_key ] );
request_idempotency_assert( is_wp_error( $mismatch ) && 'idempotency_key_mismatch' === $mismatch->get_error_code() && 400 === $mismatch->get_error_data()['status'], 'mismatching body and header idempotency keys are rejected' );
$key = 'request-idempotency-test-v1';
$first = $store->claim( 7, 'POST:/iarf/v1/messages', $key, [ 'message' => 'Hello', 'idempotency_key' => $key ] );
request_idempotency_assert( $first instanceof IARF_Request_Idempotency_Claim && $first->is_fresh(), 'first actor/operation/key claim is fresh' );
$inflight = $store->claim( 7, 'POST:/iarf/v1/messages', $key, [ 'message' => 'Hello' ] );
request_idempotency_assert( is_wp_error( $inflight ) && 409 === $inflight->get_error_data()['status'], 'equivalent in-flight request is retryable conflict' );
request_idempotency_assert( $store->complete( $first, [ 'success' => true, 'id' => 42, 'created' => [ [ 'id' => 42 ] ] ], 201 ), 'first response is persisted' );
$replay = $store->claim( 7, 'POST:/iarf/v1/messages', $key, [ 'message' => 'Hello' ] );
request_idempotency_assert( $replay instanceof IARF_Request_Idempotency_Claim && ! $replay->is_fresh() && 201 === $replay->status() && 42 === $replay->response()['id'], 'completed request replays original status and body' );
request_idempotency_assert( $store->replay( $replay )['created'][0]['id'] === 42, 'generic replay preserves endpoint-specific created response shapes' );
$conflict = $store->claim( 7, 'POST:/iarf/v1/messages', $key, [ 'message' => 'Different' ] );
request_idempotency_assert( is_wp_error( $conflict ) && 409 === $conflict->get_error_data()['status'], 'changed body conflicts' );
$other_actor = $store->claim( 8, 'POST:/iarf/v1/messages', $key, [ 'message' => 'Hello' ] );
$other_operation = $store->claim( 7, 'POST:/iarf/v1/activity', $key, [ 'message' => 'Hello' ] );
request_idempotency_assert( $other_actor->is_fresh() && $other_operation->is_fresh(), 'actor and operation are isolated' );
$checkpoint = $store->claim( 9, 'POST:/iarf/v1/messages', 'request-idempotency-checkpoint-v1', [ 'message' => 'Checkpoint' ] );
request_idempotency_assert( $store->checkpoint( $checkpoint, [ 'success' => true, 'id' => 77, 'thread_id' => 8 ] ), 'durable primary result is checkpointed' );
$checkpoint_replay = $store->claim( 9, 'POST:/iarf/v1/messages', 'request-idempotency-checkpoint-v1', [ 'message' => 'Checkpoint' ] );
$checkpoint_value = $store->replay( $checkpoint_replay );
request_idempotency_assert( ! $checkpoint_replay->is_fresh() && $checkpoint_replay->is_checkpoint() && 77 === $checkpoint_value['id'] && true === $checkpoint_value['idempotency_checkpoint'], 'same payload replays checkpoint rather than rerunning effects' );
request_idempotency_assert( $store->complete( $checkpoint, [ 'success' => true, 'id' => 77, 'thread_id' => 8, 'final' => true ] ), 'checkpoint is promoted to completed result' );
$completed = $store->claim( 9, 'POST:/iarf/v1/messages', 'request-idempotency-checkpoint-v1', [ 'message' => 'Checkpoint' ] );
request_idempotency_assert( ! $completed->is_checkpoint() && true === $completed->response()['final'], 'completed result retains replay state after checkpoint promotion' );
$resume = $store->claim( 9, 'POST:/iarf/v1/documents', 'request-idempotency-resume-v1', [ 'title' => 'Agenda' ] );
request_idempotency_assert( $store->retain_provider_effect( $resume ), 'external file guard is retained before the provider is called' );
request_idempotency_assert( $GLOBALS['wpdb']->rows[ $resume->id() ]['expires_at'] === '9999-12-31 23:59:59', 'file operation survives generic seven day expiry cleanup' );
request_idempotency_assert( $store->checkpoint( $resume, [ 'document' => [ 'id' => 'doc-1' ] ] ), 'known provider file is checkpointed before attachment' );
$resume_replay = $store->claim( 9, 'POST:/iarf/v1/documents', 'request-idempotency-resume-v1', [ 'title' => 'Agenda' ] );
$attached = [ 'document' => [ 'id' => 'doc-1' ], 'attached' => true ];
request_idempotency_assert( $store->complete_checkpoint( $resume_replay, $attached ), 'replayed checkpoint can complete its verified local attachment' );
request_idempotency_assert( $store->complete_checkpoint( $resume_replay, $attached ), 'concurrent equivalent completion is idempotent' );
request_idempotency_assert( ! $store->complete_checkpoint( $resume_replay, [ 'document' => [ 'id' => 'doc-2' ], 'attached' => true ] ), 'completed checkpoint cannot be overwritten with a different result' );
request_idempotency_assert( ! $store->complete_checkpoint( $resume, $attached ), 'fresh request must retain the original owner completion path' );
$after_resume = $store->claim( 9, 'POST:/iarf/v1/documents', 'request-idempotency-resume-v1', [ 'title' => 'Agenda' ] );
request_idempotency_assert( ! $after_resume->is_checkpoint() && $after_resume->response() === $attached, 'future replay cannot repeat the local attachment after completion' );
$abandoned = $store->claim( 10, 'POST:/iarf/v1/activity', 'request-idempotency-abandoned-v1', [ 'content' => 'Unfinished' ] );
$GLOBALS['wpdb']->rows[ $abandoned->id() ]['lease_expires_at'] = '2000-01-01 00:00:00';
$recovery = $store->claim( 10, 'POST:/iarf/v1/activity', 'request-idempotency-abandoned-v1', [ 'content' => 'Unfinished' ] );
request_idempotency_assert( is_wp_error( $recovery ) && 'idempotency_recovery_required' === $recovery->get_error_code() && $recovery->get_error_data()['claim_id'] === $abandoned->id(), 'expired incomplete claim requires explicit recovery rather than duplicate execution' );
$ordinary_recovery = $store->recover_ambiguous( 10, 'POST:/iarf/v1/activity', 'request-idempotency-abandoned-v1', [ 'content' => 'Unfinished' ] );
request_idempotency_assert( is_wp_error( $ordinary_recovery ) && 'idempotency_recovery_required' === $ordinary_recovery->get_error_code(), 'ordinary expired processing claims cannot be automatically recovered' );
$ambiguous_claim = $store->claim( 11, 'POST:/iarf/v1/admin/zoom/meetings', 'request-ambiguous-zoom-v1', [ 'topic' => 'Reconcile me' ] );
request_idempotency_assert( $store->mark_ambiguous( $ambiguous_claim ), 'provider ambiguity is recorded by the original claim owner' );
$ambiguous_inflight = $store->claim( 11, 'POST:/iarf/v1/admin/zoom/meetings', 'request-ambiguous-zoom-v1', [ 'topic' => 'Reconcile me' ] );
request_idempotency_assert( is_wp_error( $ambiguous_inflight ) && 'idempotency_in_progress' === $ambiguous_inflight->get_error_code(), 'ambiguous effects remain blocked during their reconciliation lease' );
$GLOBALS['wpdb']->rows[ $ambiguous_claim->id() ]['lease_expires_at'] = '2000-01-01 00:00:00';
$ambiguous_ready = $store->claim( 11, 'POST:/iarf/v1/admin/zoom/meetings', 'request-ambiguous-zoom-v1', [ 'topic' => 'Reconcile me' ] );
request_idempotency_assert( is_wp_error( $ambiguous_ready ) && 'idempotency_recovery_required' === $ambiguous_ready->get_error_code(), 'expired ambiguity asks the caller to enter the explicit recovery path' );
$ambiguous_mismatch = $store->recover_ambiguous( 11, 'POST:/iarf/v1/admin/zoom/meetings', 'request-ambiguous-zoom-v1', [ 'topic' => 'Different' ] );
request_idempotency_assert( is_wp_error( $ambiguous_mismatch ) && 'idempotency_conflict' === $ambiguous_mismatch->get_error_code(), 'ambiguous recovery still enforces the original payload hash' );
$ambiguous_recovery = $store->recover_ambiguous( 11, 'POST:/iarf/v1/admin/zoom/meetings', 'request-ambiguous-zoom-v1', [ 'topic' => 'Reconcile me' ] );
request_idempotency_assert( $ambiguous_recovery instanceof IARF_Request_Idempotency_Claim && $ambiguous_recovery->is_fresh() && $ambiguous_recovery->is_recovery() && $ambiguous_recovery->token() !== $ambiguous_claim->token(), 'expired ambiguous provider effect can be atomically reclaimed with a new owner token and explicit recovery state' );
$GLOBALS['wpdb']->rows[ $other_actor->id() ]['expires_at'] = '2000-01-01 00:00:00';
$after_expiry = $store->claim( 8, 'POST:/iarf/v1/messages', $key, [ 'message' => 'Hello' ] );
request_idempotency_assert( $after_expiry->is_fresh(), 'expired request identity can be claimed again' );
request_idempotency_assert( preg_match( '/^[A-Za-z0-9_.:-]{16,128}$/', $after_expiry->effect_key( 'zoom' ) ) === 1, 'provider effect identity is stable and safe' );
$GLOBALS['wpdb']->rows[ $other_operation->id() ]['expires_at'] = '2000-01-01 00:00:00';
request_idempotency_assert( IARF_Request_Idempotency_Store::cleanup() >= 1 && ! isset( $GLOBALS['wpdb']->rows[ $other_operation->id() ] ), 'cleanup removes expired retained records' );

echo "Request idempotency store tests passed.\n";
