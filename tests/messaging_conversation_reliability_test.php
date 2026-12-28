<?php

declare(strict_types=1);

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'IARF_CHAT_DB_VERSION', '1.2.0' );
define( 'MINUTE_IN_SECONDS', 60 );

final class WP_Error {
    public function __construct(
        private string $code,
        private string $message,
        private array $data = []
    ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

final class IARF_Media_Registry {
    public static int $attachment_lookup_calls = 0;
    public static function get_object_by_attachment_id( int $attachment_id ): array {
        self::$attachment_lookup_calls++;
        return [
            'state'               => 'ready',
            'id'                  => 91,
            'legacy_attachment_id'=> $attachment_id,
            'uuid'                => '11111111-1111-4111-8111-111111111111',
            'owner_user_id'       => 7,
            'mime_type'           => 'image/png',
            'original_name'       => 'fixture.png',
        ];
    }
    public static function upsert_reference( int $object_id, array $reference ): bool { return true; }
    public static function delete_references_by_context( string $context, int $reference_id, $sub_id = null, string $role = '' ): bool { return true; }
}
if ( ! function_exists( 'sanitize_mime_type' ) ) { function sanitize_mime_type( string $mime_type ): string { return $mime_type; } }

final class Messaging_Reliability_Claim {
    public function id(): int { return 701; }
    public function is_fresh(): bool { return true; }
}

final class IARF_Request_Idempotency_Store {
    public function claim( int $actor_id, string $operation, string $key, array $payload ): Messaging_Reliability_Claim {
        $GLOBALS['messaging_reliability_claim_calls']++;
        $GLOBALS['messaging_reliability_claim_payloads'][] = $payload;
        return new Messaging_Reliability_Claim();
    }
    public function replay( Messaging_Reliability_Claim $claim ) { return [ 'replayed' => true ]; }
    public function release( Messaging_Reliability_Claim $claim ): void { $GLOBALS['messaging_reliability_releases']++; }
    public function release_without_effects( Messaging_Reliability_Claim $claim ): bool {
        $GLOBALS['messaging_reliability_releases']++;
        return (bool) $GLOBALS['messaging_reliability_release_result'];
    }
    public function checkpoint( Messaging_Reliability_Claim $claim, array $response, int $status ): bool {
        return (bool) $GLOBALS['messaging_reliability_checkpoint_result'];
    }
    public function complete( Messaging_Reliability_Claim $claim, array $response, int $status ): bool { return true; }
}

final class Messaging_Reliability_WPDB {
    public string $prefix;
    public string $last_error = '';
    public bool $has_column = true;
    public bool $has_unique_index = true;
    public bool $thread_insert_fails = false;
    public bool $commit_fails = false;
    public bool $commit_throws = false;
    public bool $message_insert_fails = false;
    public bool $member_access = true;
    public bool $others_present = true;
    public bool $thread_present = true;
    public int $remaining_participants = 2;
    public array $updates = [];
    public array $deletes = [];
    public int $insert_id = 300;
    public array $queries = [];
    public array $inserts = [];
    public array $prepared_queries = [];
    public array $metadata_calls = [];
    public array $metadata_controls = [];
    public array $metadata_missing_tables = [];
    public array $metadata_engines = [];
    public array $metadata_duplicate_tables = [];

    public string $users;
    public array $inbox_rows = [];

    public function __construct( string $prefix ) {
        $this->prefix = $prefix;
        $this->users = $prefix . 'users';
    }
    public function prepare( string $query, ...$args ): string {
        $this->prepared_queries[] = [ 'query' => $query, 'args' => $args ];
        return $query;
    }
    public function get_results( string $query ) {
        $this->queries[] = $query;
        if ( str_contains( $query, 'information_schema.TABLES' ) ) {
            $prepared = end( $this->prepared_queries );
            $args = is_array( $prepared ) && $prepared['query'] === $query ? $prepared['args'] : [];
            // SQL IN returns a set even when bound names are repeated.
            $args = array_values( array_unique( $args ) );
            $this->metadata_calls[] = [ 'query' => $query, 'args' => $args ];
            $control = [];
            if ( [] !== $this->metadata_controls ) $control = array_shift( $this->metadata_controls );
            if ( ! empty( $control['throw'] ) ) throw new RuntimeException( 'private engine metadata driver diagnostic' );

            if ( array_key_exists( 'return', $control ) ) {
                if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
                return $control['return'];
            }

            $rows = [];
            foreach ( $args as $table_name ) {
                if ( ! is_string( $table_name ) || in_array( $table_name, $this->metadata_missing_tables, true ) ) continue;
                $row = (object) [
                    'TABLE_NAME' => $table_name,
                    'ENGINE'     => $this->metadata_engines[ $table_name ] ?? 'InnoDB',
                ];
                $copies = max( 1, (int) ( $this->metadata_duplicate_tables[ $table_name ] ?? 1 ) );
                for ( $copy = 0; $copy < $copies; $copy++ ) $rows[] = clone $row;
            }
            if ( isset( $control['error'] ) ) $this->last_error = (string) $control['error'];
            return $rows;
        }
        if ( str_contains( $query, 'SHOW COLUMNS FROM' ) ) {
            return $this->has_column ? [ (object) [ 'Field' => 'participant_key' ] ] : [];
        }
        if ( str_contains( $query, 'SHOW INDEX FROM' ) ) {
            return $this->has_unique_index ? [ (object) [
                'Key_name' => 'participant_key',
                'Non_unique' => 0,
                'Column_name' => 'participant_key',
                'Seq_in_index' => 1,
            ] ] : [];
        }
        if ( str_contains( $query, 'FROM ' . $this->prefix . 'iarf_chat_threads t' ) ) return $this->inbox_rows;
        return [];
    }
    public function esc_like( string $text ): string { return addcslashes( $text, '_%\\' ); }
    public function enqueue_metadata( array $control ): void { $this->metadata_controls[] = $control; }
    public function get_var( string $query ) {
        $this->queries[] = $query;
        if ( str_contains( $query, 'SELECT 1 FROM ' . $this->prefix . 'iarf_chat_participants' ) ) return $this->member_access ? 1 : 0;
        if ( str_contains( $query, 'COUNT(*) FROM ' . $this->prefix . 'iarf_chat_participants WHERE thread_id = %d AND user_id != %d' ) ) return $this->others_present ? 1 : 0;
        if ( str_contains( $query, 'FROM ' . $this->prefix . 'iarf_chat_threads WHERE id = %d FOR UPDATE' ) ) return $this->thread_present ? 55 : 0;
        if ( str_ends_with( $query, 'COUNT(*) FROM ' . $this->prefix . 'iarf_chat_participants WHERE thread_id = %d' ) ) return $this->remaining_participants;
        return 0;
    }
    public function get_col( string $query ): array { $this->queries[] = $query; return []; }
    public function query( string $query ) {
        $this->queries[] = $query;
        if ( $query === 'COMMIT' && $this->commit_throws ) throw new RuntimeException( 'private driver diagnostic' );
        if ( $query === 'COMMIT' && $this->commit_fails ) return false;
        return true;
    }
    public function insert( string $table, array $data, array $format = [] ) {
        $this->inserts[] = [ $table, $data ];
        if ( str_contains( $table, 'iarf_chat_threads' ) && $this->thread_insert_fails ) return false;
        if ( str_contains( $table, 'iarf_chat_messages' ) && $this->message_insert_fails ) return false;
        $this->insert_id++;
        return 1;
    }
    public function update( string $table, array $data, array $where, array $format = [], array $where_format = [] ) {
        $this->updates[] = [ $table, $data, $where ];
        return 1;
    }
    public function delete( string $table, array $where, array $format = [] ) {
        $this->deletes[] = [ $table, $where ];
        return 1;
    }
}

$GLOBALS['messaging_reliability_options'] = [
    'iarf_chat_db_version' => IARF_CHAT_DB_VERSION,
    'iarf_chat_schema_migration_pending' => '0',
];
$GLOBALS['messaging_reliability_transients'] = [];
$GLOBALS['messaging_reliability_deleted_transients'] = [];
$GLOBALS['messaging_reliability_telemetry'] = [];
$GLOBALS['messaging_reliability_checkpoint_result'] = true;
$GLOBALS['messaging_reliability_releases'] = 0;
$GLOBALS['messaging_reliability_release_result'] = true;
$GLOBALS['messaging_reliability_claim_calls'] = 0;
$GLOBALS['messaging_reliability_claim_payloads'] = [];
$GLOBALS['messaging_reliability_transient_get_calls'] = 0;
$GLOBALS['messaging_reliability_transient_set_calls'] = 0;
$GLOBALS['messaging_reliability_transient_delete_calls'] = 0;
$GLOBALS['messaging_reliability_current_time_calls'] = 0;

function get_option( string $key, $default = false ) { return $GLOBALS['messaging_reliability_options'][ $key ] ?? $default; }
$GLOBALS['messaging_reliability_rate_calls'] = [];
$GLOBALS['messaging_reliability_rate_result'] = false;
function iarf_rate_limit_identity( string $bucket, string $identity, int $limit, int $window_seconds ) {
    $GLOBALS['messaging_reliability_rate_calls'][] = [ $bucket, $identity, $limit, $window_seconds ];
    return $GLOBALS['messaging_reliability_rate_result'];
}
function __( string $text, string $domain = 'default' ): string { return $text; }
function get_transient( string $key ) { $GLOBALS['messaging_reliability_transient_get_calls']++; return $GLOBALS['messaging_reliability_transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl ): bool { $GLOBALS['messaging_reliability_transient_set_calls']++; $GLOBALS['messaging_reliability_transients'][ $key ] = $value; return true; }
function delete_transient( string $key ): bool {
    $GLOBALS['messaging_reliability_transient_delete_calls']++;
    $GLOBALS['messaging_reliability_deleted_transients'][] = $key;
    unset( $GLOBALS['messaging_reliability_transients'][ $key ] );
    return true;
}
function do_action( string $hook, ...$args ): void {
    if ( $hook === 'iarf_messaging_persistence_failure' ) $GLOBALS['messaging_reliability_telemetry'][] = $args;
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function rest_ensure_response( $value ) { return $value; }
function current_time( string $type, $gmt = false ): string { $GLOBALS['messaging_reliability_current_time_calls']++; return '2026-08-28 12:00:00'; }
function wp_kses_post( string $content ): string { return $content; }
function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
function current_user_can( string $capability ): bool { return false; }
function get_userdata( int $user_id ) { return (object) [ 'ID' => $user_id, 'display_name' => 'Ada Fixture' ]; }
function iarf_publish_socket_event( string $event, array $payload ): void { $GLOBALS['messaging_reliability_socket_events'][] = [ $event, $payload ]; }
function iarf_revoke_socket_thread_access( int $user_id, int $thread_id ): bool { return true; }
function bp_core_get_user_displayname( int $user_id ): string { return 'Ada Fixture'; }
function iarf_user_is_approved( int $user_id ): bool { return true; }
function iarf_chat_participant_key( array $user_ids ): string { sort( $user_ids, SORT_NUMERIC ); return hash( 'sha256', implode( ',', $user_ids ) ); }
function wp_strip_all_tags( string $text ): string { return trim( strip_tags( $text ) ); }
function wp_trim_words( string $text, int $num_words ): string { return $text; }
function apply_filters( string $hook, $value ) { return $value; }
function add_filter( string $hook, $callback, int $priority = 10 ): bool { return true; }
function remove_filter( string $hook, $callback, int $priority = 10 ): bool { return true; }

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-messaging-service.php';

function messaging_reliability_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Messaging reliability test failed: {$message}\n" );
        exit( 1 );
    }
}

function messaging_reliability_invoke_without_warnings( callable $callback ) {
    set_error_handler( static function( int $severity, string $message, string $file, int $line ): void {
        throw new ErrorException( $message, 0, $severity, $file, $line );
    } );
    try {
        return $callback();
    } catch ( Throwable $throwable ) {
        return $throwable;
    } finally {
        restore_error_handler();
    }
}

function messaging_reliability_reset( Messaging_Reliability_WPDB $wpdb ): void {
    $GLOBALS['wpdb'] = $wpdb;
    $GLOBALS['messaging_reliability_transients'] = [];
    $GLOBALS['messaging_reliability_deleted_transients'] = [];
    $GLOBALS['messaging_reliability_telemetry'] = [];
    $GLOBALS['messaging_reliability_rate_calls'] = [];
    $GLOBALS['messaging_reliability_rate_result'] = false;
    $GLOBALS['messaging_reliability_socket_events'] = [];
    $GLOBALS['messaging_reliability_checkpoint_result'] = true;
    $GLOBALS['messaging_reliability_releases'] = 0;
    $GLOBALS['messaging_reliability_release_result'] = true;
    $GLOBALS['messaging_reliability_claim_calls'] = 0;
    $GLOBALS['messaging_reliability_claim_payloads'] = [];
    $GLOBALS['messaging_reliability_transient_get_calls'] = 0;
    $GLOBALS['messaging_reliability_transient_set_calls'] = 0;
    $GLOBALS['messaging_reliability_transient_delete_calls'] = 0;
    $GLOBALS['messaging_reliability_current_time_calls'] = 0;
    IARF_Media_Registry::$attachment_lookup_calls = 0;
}

function messaging_reliability_transaction_readiness( IARF_Messaging_Service $service, bool $new_thread, bool $has_attachment ) {
    $method = new ReflectionMethod( IARF_Messaging_Service::class, 'message_transaction_readiness_error' );
    $method->setAccessible( true );
    return $method->invoke( $service, $new_thread, $has_attachment );
}

function messaging_reliability_assert_no_private_diagnostics( $result, string $label ): void {
    $surface = '';
    if ( $result instanceof WP_Error ) {
        $surface .= $result->get_error_message() . ' ' . json_encode( $result->get_error_data() );
    }
    $surface .= ' ' . json_encode( $GLOBALS['messaging_reliability_telemetry'] );
    foreach ( [ 'private engine metadata driver diagnostic', 'private SQL driver text', 'private read diagnostic' ] as $diagnostic ) {
        messaging_reliability_assert( ! str_contains( $surface, $diagnostic ), $label . ' exposed a private diagnostic' );
    }
}

$malformed_message_cases = [
    'missing_body' => [ 'invalid_message_parameters', static fn( $service ) => $service->send_message_custom( 7 ) ],
    'null_body' => [ 'invalid_message_parameters', static fn( $service ) => $service->send_message_custom( 7, null ) ],
    'scalar_body' => [ 'invalid_message_parameters', static fn( $service ) => $service->send_message_custom( 7, 'message=hello' ) ],
    'object_body' => [ 'invalid_message_parameters', static fn( $service ) => $service->send_message_custom( 7, (object) [ 'message' => 'hello' ] ) ],
    'list_body' => [ 'invalid_message_parameters', static fn( $service ) => $service->send_message_custom( 7, [ 'hello', [ 8 ] ] ) ],
    'empty_object_body' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [] ) ],
    'missing_recipients' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello' ] ) ],
    'null_recipients' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => null ] ) ],
    'empty_recipients' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [] ] ) ],
    'scalar_recipients' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => '8' ] ) ],
    'associative_recipients' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ 'primary' => 8 ] ] ) ],
    'nested_recipients' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ [ 8 ] ] ] ) ],
    'zero_recipient' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ 0 ] ] ) ],
    'negative_recipient' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ -8 ] ] ) ],
    'boolean_recipient' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ true ] ] ) ],
    'fractional_recipient' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ 8.5 ] ] ) ],
    'overflow_recipient' => [ 'invalid_message_recipients', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 0, 'message' => 'hello', 'recipients' => [ (string) PHP_INT_MAX . '0' ] ] ) ],
    'string_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 'not-an-id', 'message' => 'hello' ] ) ],
    'negative_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => -55, 'message' => 'hello' ] ) ],
    'boolean_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => false, 'message' => 'hello' ] ) ],
    'fractional_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55.5, 'message' => 'hello' ] ) ],
    'array_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => [ 55 ], 'message' => 'hello' ] ) ],
    'object_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => (object) [ 'id' => 55 ], 'message' => 'hello' ] ) ],
    'overflow_thread_id' => [ 'invalid_message_thread', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => (string) PHP_INT_MAX . '0', 'message' => 'hello' ] ) ],
    'thread_id_alias' => [ 'invalid_message_destination', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'thread_id' => 55, 'message' => 'hello' ] ) ],
    'recipient_ids_alias' => [ 'invalid_message_destination', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'recipient_ids' => [ 8 ], 'message' => 'hello' ] ) ],
    'null_message' => [ 'invalid_message_content', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => null ] ) ],
    'array_message' => [ 'invalid_message_content', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => [ 'hello' ] ] ) ],
    'empty_message_without_attachment' => [ 'missing_message_content', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => '' ] ) ],
    'whitespace_message_without_attachment' => [ 'missing_message_content', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => " \n\t" ] ) ],
    'empty_message_with_zero_attachment' => [ 'missing_message_content', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => '', 'attachment_id' => 0 ] ) ],
    'invalid_attachment_array' => [ 'attachment_invalid', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'attachment_id' => [] ] ) ],
    'invalid_attachment_boolean' => [ 'attachment_invalid', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'attachment_id' => false ] ) ],
    'invalid_attachment_float' => [ 'attachment_invalid', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'attachment_id' => 91.5 ] ) ],
    'invalid_attachment_negative' => [ 'attachment_invalid', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'attachment_id' => -1 ] ) ],
    'invalid_attachment_string' => [ 'attachment_invalid', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'attachment_id' => 'not-an-id' ] ) ],
    'invalid_key_boolean' => [ 'invalid_idempotency_key', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'idempotency_key' => false ] ) ],
    'invalid_key_integer' => [ 'invalid_idempotency_key', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'idempotency_key' => 123 ] ) ],
    'invalid_key_array' => [ 'invalid_idempotency_key', static fn( $service ) => $service->send_message_custom( 7, [ 'id' => 55, 'message' => 'hello', 'idempotency_key' => [ 'key' ] ] ) ],
];

foreach ( $malformed_message_cases as $case_name => [ $expected_code, $invoke ] ) {
    $invalid_db = new Messaging_Reliability_WPDB( 'wp_invalid_send_' . $case_name . '_' );
    messaging_reliability_reset( $invalid_db );
    $original_transients = [ 'preexisting' => 'keep-me' ];
    $GLOBALS['messaging_reliability_transients'] = $original_transients;
    $result = messaging_reliability_invoke_without_warnings( static function() use ( $invoke ) {
        return $invoke( new IARF_Messaging_Service() );
    } );

    messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === $expected_code && $result->get_error_data() === [ 'status' => 400 ], $case_name . ' returned a stable 400 WP_Error without throwing or warning' );
    messaging_reliability_assert( $invalid_db->queries === [] && $invalid_db->inserts === [], $case_name . ' reached the database before request validation' );
    messaging_reliability_assert( $GLOBALS['messaging_reliability_claim_calls'] === 0 && $GLOBALS['messaging_reliability_claim_payloads'] === [], $case_name . ' claimed idempotency before request validation' );
    messaging_reliability_assert(
        $GLOBALS['messaging_reliability_transient_get_calls'] === 0
        && $GLOBALS['messaging_reliability_transient_set_calls'] === 0
        && $GLOBALS['messaging_reliability_transient_delete_calls'] === 0
        && $GLOBALS['messaging_reliability_transients'] === $original_transients
        && $GLOBALS['messaging_reliability_deleted_transients'] === [],
        $case_name . ' accessed or changed transients before request validation'
    );
    messaging_reliability_assert( IARF_Media_Registry::$attachment_lookup_calls === 0 && $GLOBALS['messaging_reliability_current_time_calls'] === 0, $case_name . ' looked up an attachment or derived a timestamp before request validation' );
}

$corrected_after_invalid = new Messaging_Reliability_WPDB( 'wp_corrected_after_invalid_' );
messaging_reliability_reset( $corrected_after_invalid );
$corrected_key = 'corrected-after-invalid-key-01';
$invalid_retry = ( new IARF_Messaging_Service() )->send_message_custom( 7, [
    'id' => 0,
    'message' => [ 'invalid' ],
    'recipients' => [ 8 ],
    'idempotency_key' => $corrected_key,
] );
messaging_reliability_assert( $invalid_retry instanceof WP_Error && $invalid_retry->get_error_code() === 'invalid_message_content' && $GLOBALS['messaging_reliability_claim_calls'] === 0, 'malformed request reserved its idempotency key' );
$canonical_legacy_payload = [
    'id' => '0',
    'recipients' => [ '08' ],
    'message' => ' <strong>hello</strong> ',
    'subject' => 'legacy optional subject',
    'context' => [ 'source' => 'legacy-client', 'keep' => null ],
    'idempotency_key' => $corrected_key,
];
$corrected_result = ( new IARF_Messaging_Service() )->send_message_custom( 7, $canonical_legacy_payload );
messaging_reliability_assert( ! ( $corrected_result instanceof WP_Error ) && $GLOBALS['messaging_reliability_claim_calls'] === 1, 'corrected request could not reuse the key from a malformed request' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_claim_payloads'] === [ $canonical_legacy_payload ], 'idempotency claim payload was normalized or modified before hashing' );

$existing_decimal_id = new Messaging_Reliability_WPDB( 'wp_existing_decimal_id_' );
messaging_reliability_reset( $existing_decimal_id );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => '55', 'message' => 'private text' ] );
messaging_reliability_assert( ! ( $result instanceof WP_Error ) && $result['thread_id'] === 55, 'decimal string id did not take the existing-conversation path' );
messaging_reliability_assert( ! array_filter( $existing_decimal_id->inserts, static fn( array $insert ): bool => str_contains( $insert[0], 'iarf_chat_threads' ) ), 'existing-conversation decimal string created a new thread' );

$existing_float_id = new Messaging_Reliability_WPDB( 'wp_existing_float_id_' );
messaging_reliability_reset( $existing_float_id );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55.0, 'message' => 'private text' ] );
messaging_reliability_assert( ! ( $result instanceof WP_Error ) && $result['thread_id'] === 55, 'finite integral float id did not take the existing-conversation path' );

$attachment_only_empty_text = new Messaging_Reliability_WPDB( 'wp_attachment_only_empty_text_' );
messaging_reliability_reset( $attachment_only_empty_text );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => '', 'attachment_id' => 91 ] );
messaging_reliability_assert( ! ( $result instanceof WP_Error ) && IARF_Media_Registry::$attachment_lookup_calls === 1, 'positive attachment did not allow an empty existing-thread message' );

$attachment_only_omitted_text = new Messaging_Reliability_WPDB( 'wp_attachment_only_omitted_text_' );
messaging_reliability_reset( $attachment_only_omitted_text );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 0, 'recipients' => [ 8 ], 'attachment_id' => 91 ] );
messaging_reliability_assert( ! ( $result instanceof WP_Error ) && IARF_Media_Registry::$attachment_lookup_calls === 1, 'positive attachment did not allow an omitted new-thread message' );

$missing_column = new Messaging_Reliability_WPDB( 'wp_missing_column_' );
$missing_column->has_column = false;
messaging_reliability_reset( $missing_column );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ] ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'chat_migration_pending' && $result->get_error_data()['status'] === 503, 'options-ready schema without participant_key did not fail closed with stable 503' );
messaging_reliability_assert( ! array_filter( $missing_column->queries, static fn( string $query ): bool => str_contains( $query, 'WHERE participant_key' ) ), 'missing-column request reached a participant-key business lookup' );
messaging_reliability_assert( $missing_column->inserts === [], 'missing-column request attempted conversation creation' );

$missing_index = new Messaging_Reliability_WPDB( 'wp_missing_index_' );
$missing_index->has_unique_index = false;
messaging_reliability_reset( $missing_index );
$result = ( new IARF_Messaging_Service() )->get_thread_by_participants( '8', 7 );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'chat_migration_pending' && $result->get_error_data()['status'] === 503, 'options-ready schema without unique participant_key index did not fail closed with stable 503' );
messaging_reliability_assert( ! array_filter( $missing_index->queries, static fn( string $query ): bool => str_contains( $query, 'WHERE participant_key' ) ), 'missing-index request reached a participant-key business lookup' );

$safe_failure = new Messaging_Reliability_WPDB( 'wp_safe_failure_' );
$safe_failure->thread_insert_fails = true;
messaging_reliability_reset( $safe_failure );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ] ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'thread_create_failed', 'safe pre-primary thread creation failure returned the wrong result' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_rate_calls'] === [ [ 'message_send', 'user:7', 20, 60 ] ], 'safe pre-primary failure did not count its one send attempt against the burst limit' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_telemetry'] === [ [ 'conversation_create', 'thread_insert', 'database_failure' ] ], 'thread persistence telemetry was not fixed-token only' );

$safe_idempotent_failure = new Messaging_Reliability_WPDB( 'wp_safe_idempotent_failure_' );
$safe_idempotent_failure->thread_insert_fails = true;
messaging_reliability_reset( $safe_idempotent_failure );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'idempotency_key' => 'safe-request-key-0001' ] );
messaging_reliability_assert( $result instanceof WP_Error && $GLOBALS['messaging_reliability_releases'] === 1, 'safe pre-primary failure did not release its idempotency claim' );

$failed_cleanup = new Messaging_Reliability_WPDB( 'wp_failed_cleanup_' );
$failed_cleanup->thread_insert_fails = true;
messaging_reliability_reset( $failed_cleanup );
$GLOBALS['messaging_reliability_release_result'] = false;
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'idempotency_key' => 'cleanup-failed-key-0001' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'idempotency_release_failed', 'failed retry cleanup did not return its stable 503 error' );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_message() === 'The message was not sent, but its retry record could not be released. Retry with the same key; if it remains blocked, request recovery.', 'failed retry cleanup returned an unexpected public message' );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_data() === [ 'status' => 503, 'claim_id' => 701, 'recovery_required' => true ], 'failed retry cleanup did not include only stable claim recovery data' );
messaging_reliability_assert( ! str_contains( $result instanceof WP_Error ? $result->get_error_message() : '', 'private' ), 'failed retry cleanup exposed a private diagnostic' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'failed claim cleanup did not count exactly one send attempt' );

$rate_limited = new Messaging_Reliability_WPDB( 'wp_rate_limited_' );
messaging_reliability_reset( $rate_limited );
$GLOBALS['messaging_reliability_rate_result'] = new WP_Error( 'rate_limited', 'Too many requests. Please try again shortly.', [ 'status' => 429, 'retry_after' => 60 ] );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'idempotency_key' => 'rate-limited-key-0001' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'rate_limited' && $result->get_error_data()['status'] === 429 && $result->get_error_data()['retry_after'] >= 1 && $result->get_error_data()['retry_after'] <= 60, 'rate-limited request did not return the 429 with the rest of the minute as its wait' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 1 && $GLOBALS['messaging_reliability_rate_calls'] === [ [ 'message_send', 'user:7', 20, 60 ] ], 'rate-limited request did not release its claim after one counted attempt' );
messaging_reliability_assert( $rate_limited->inserts === [], 'rate-limited request attempted a primary insert' );

$rate_limited_cleanup_failure = new Messaging_Reliability_WPDB( 'wp_rate_limited_cleanup_failure_' );
messaging_reliability_reset( $rate_limited_cleanup_failure );
$GLOBALS['messaging_reliability_rate_result'] = new WP_Error( 'rate_limited', 'Too many requests. Please try again shortly.', [ 'status' => 429, 'retry_after' => 60 ] );
$GLOBALS['messaging_reliability_release_result'] = false;
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'idempotency_key' => 'rate-limit-cleanup-0001' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'idempotency_release_failed' && $result->get_error_data() === [ 'status' => 503, 'claim_id' => 701, 'recovery_required' => true ], 'rate-limit cleanup failure did not return stable claim recovery data' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'failed rate-limit cleanup did not count exactly one attempt' );
messaging_reliability_assert( $rate_limited_cleanup_failure->inserts === [], 'failed rate-limit cleanup attempted a primary insert' );

$participant_denied = new Messaging_Reliability_WPDB( 'wp_participant_denied_' );
$participant_denied->member_access = false;
messaging_reliability_reset( $participant_denied );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => 'private text', 'idempotency_key' => 'participant-denial-key-01' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'not_found' && $result->get_error_data()['status'] === 404, 'participant denial did not preserve its original 404 error' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 1 && count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'participant denial released its claim after one counted attempt' );
messaging_reliability_assert( $participant_denied->inserts === [], 'participant denial attempted a primary insert' );

$engine_failure_cases = [
    'myisam' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->metadata_engines[ $database->prefix . 'iarf_chat_messages' ] = 'MyISAM';
    },
    'missing' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->metadata_missing_tables[] = $database->prefix . 'iarf_chat_messages';
    },
    'duplicate' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->metadata_duplicate_tables[ $database->prefix . 'iarf_chat_messages' ] = 2;
    },
    'malformed' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->enqueue_metadata( [ 'return' => [
            (object) [ 'TABLE_NAME' => $database->prefix . 'iarf_chat_threads', 'ENGINE' => 'InnoDB' ],
            (object) [ 'TABLE_NAME' => $database->prefix . 'iarf_chat_participants', 'ENGINE' => 'InnoDB' ],
            (object) [ 'TABLE_NAME' => $database->prefix . 'iarf_chat_messages' ],
        ] ] );
    },
    'read_false' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->enqueue_metadata( [ 'return' => false ] );
    },
    'read_throw' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->enqueue_metadata( [ 'throw' => true ] );
    },
    'read_error' => static function( Messaging_Reliability_WPDB $database ): void {
        $database->enqueue_metadata( [ 'error' => 'private engine metadata driver diagnostic' ] );
    },
];
$transaction_unavailable_message = 'Messaging could not verify safe transactional storage. Please ask an administrator to check the chat database tables.';
foreach ( $engine_failure_cases as $case_name => $configure ) {
    $engine_failure = new Messaging_Reliability_WPDB( 'wp_engine_' . $case_name . '_' );
    messaging_reliability_reset( $engine_failure );
    $configure( $engine_failure );
    $engine_key = 'engine-check-' . $case_name . '-request-0001';
    $result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [
        'message'         => 'private text',
        'recipients'      => [ 8 ],
        'idempotency_key' => $engine_key,
    ] );
    messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'chat_transaction_unavailable' && $result->get_error_message() === $transaction_unavailable_message && $result->get_error_data() === [ 'status' => 503 ], 'engine_' . $case_name . '_returns_stable_503' );
    messaging_reliability_assert( count( $engine_failure->metadata_calls ) === 1, 'engine_' . $case_name . '_uses_one_metadata_read_for_the_attempt' );
    messaging_reliability_assert( ! in_array( 'START TRANSACTION', $engine_failure->queries, true ) && $engine_failure->inserts === [], 'engine_' . $case_name . '_fails_before_transaction_or_primary_writes' );
    messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 1 && count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'engine_' . $case_name . '_releases_claim_after_one_counted_attempt' );
    messaging_reliability_assert_no_private_diagnostics( $result, 'engine_' . $case_name );

    $metadata_call = $engine_failure->metadata_calls[0] ?? [];
    $expected_names = [
        $engine_failure->prefix . 'iarf_chat_threads',
        $engine_failure->prefix . 'iarf_chat_participants',
        $engine_failure->prefix . 'iarf_chat_messages',
    ];
    messaging_reliability_assert( ( $metadata_call['args'] ?? null ) === $expected_names, 'engine_' . $case_name . '_uses_bound_expected_table_names' );
    messaging_reliability_assert( is_string( $metadata_call['query'] ?? null ) && substr_count( $metadata_call['query'], '%s' ) >= count( $expected_names ), 'engine_' . $case_name . '_uses_one_bound_placeholder_per_expected_table' );
}

$readiness_sets = [
    'new_thread_text' => [ true, false, [ 'iarf_chat_threads', 'iarf_chat_participants', 'iarf_chat_messages' ] ],
    'new_thread_attachment' => [ true, true, [ 'iarf_chat_threads', 'iarf_chat_participants', 'iarf_chat_messages', 'iarf_media_references', 'iarf_media_objects' ] ],
    'existing_thread_attachment' => [ false, true, [ 'iarf_chat_messages', 'iarf_media_references', 'iarf_media_objects' ] ],
];
foreach ( $readiness_sets as $case_name => [ $new_thread, $has_attachment, $suffixes ] ) {
    $readiness_db = new Messaging_Reliability_WPDB( 'wp_readiness_' . $case_name . '_' );
    messaging_reliability_reset( $readiness_db );
    $readiness_result = messaging_reliability_transaction_readiness( new IARF_Messaging_Service(), $new_thread, $has_attachment );
    $expected_names = array_map( static fn( string $suffix ): string => $readiness_db->prefix . $suffix, $suffixes );
    $metadata_call = $readiness_db->metadata_calls[0] ?? [];
    messaging_reliability_assert( null === $readiness_result && count( $readiness_db->metadata_calls ) === 1, $case_name . '_readiness_has_one_successful_metadata_read' );
    messaging_reliability_assert( ( $metadata_call['args'] ?? null ) === $expected_names, $case_name . '_readiness_uses_exact_required_table_set' );
    messaging_reliability_assert( is_string( $metadata_call['query'] ?? null ) && substr_count( $metadata_call['query'], '%s' ) >= count( $expected_names ), $case_name . '_readiness_binds_every_table_name' );
    foreach ( $expected_names as $table_name ) messaging_reliability_assert( ! str_contains( (string) ( $metadata_call['query'] ?? '' ), $table_name ), $case_name . '_readiness_does_not_interpolate_table_names' );
}

$optional_media_db = new Messaging_Reliability_WPDB( 'wp_optional_media_' );
$optional_media_db->metadata_missing_tables = [
    $optional_media_db->prefix . 'iarf_media_references',
    $optional_media_db->prefix . 'iarf_media_objects',
];
messaging_reliability_reset( $optional_media_db );
$optional_media_result = messaging_reliability_transaction_readiness( new IARF_Messaging_Service(), true, false );
$optional_media_call = $optional_media_db->metadata_calls[0] ?? [];
messaging_reliability_assert( null === $optional_media_result && ( $optional_media_call['args'] ?? null ) === [ $optional_media_db->prefix . 'iarf_chat_threads', $optional_media_db->prefix . 'iarf_chat_participants', $optional_media_db->prefix . 'iarf_chat_messages' ], 'text_only_new_thread_does_not_require_media_tables' );

$new_thread_attachment = new Messaging_Reliability_WPDB( 'wp_new_thread_attachment_' );
$new_thread_attachment->metadata_missing_tables[] = $new_thread_attachment->prefix . 'iarf_media_references';
messaging_reliability_reset( $new_thread_attachment );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'attachment_id' => 91, 'idempotency_key' => 'new-thread-attachment-key-01' ] );
$new_attachment_call = $new_thread_attachment->metadata_calls[0] ?? [];
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'chat_transaction_unavailable' && $GLOBALS['messaging_reliability_releases'] === 1, 'new_thread_attachment_engine_failure_uses_safe_cleanup' );
messaging_reliability_assert( ( $new_attachment_call['args'] ?? null ) === [ $new_thread_attachment->prefix . 'iarf_chat_threads', $new_thread_attachment->prefix . 'iarf_chat_participants', $new_thread_attachment->prefix . 'iarf_chat_messages', $new_thread_attachment->prefix . 'iarf_media_references', $new_thread_attachment->prefix . 'iarf_media_objects' ], 'new_thread_attachment_checks_media_objects_and_references' );
messaging_reliability_assert( ! in_array( 'START TRANSACTION', $new_thread_attachment->queries, true ) && $new_thread_attachment->inserts === [], 'new_thread_attachment_engine_failure_precedes_transaction_and_inserts' );
messaging_reliability_assert_no_private_diagnostics( $result, 'new_thread_attachment_engine_failure' );

$existing_thread_attachment = new Messaging_Reliability_WPDB( 'wp_existing_thread_attachment_' );
$existing_thread_attachment->metadata_missing_tables[] = $existing_thread_attachment->prefix . 'iarf_media_objects';
messaging_reliability_reset( $existing_thread_attachment );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => 'private text', 'attachment_id' => 91, 'idempotency_key' => 'existing-thread-attachment-01' ] );
$existing_attachment_call = $existing_thread_attachment->metadata_calls[0] ?? [];
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'chat_transaction_unavailable' && $GLOBALS['messaging_reliability_releases'] === 1, 'existing_thread_attachment_engine_failure_uses_safe_cleanup' );
messaging_reliability_assert( ( $existing_attachment_call['args'] ?? null ) === [ $existing_thread_attachment->prefix . 'iarf_chat_messages', $existing_thread_attachment->prefix . 'iarf_media_references', $existing_thread_attachment->prefix . 'iarf_media_objects' ], 'existing_thread_attachment_checks_message_and_media_tables' );
messaging_reliability_assert( ! in_array( 'START TRANSACTION', $existing_thread_attachment->queries, true ) && $existing_thread_attachment->inserts === [], 'existing_thread_attachment_engine_failure_precedes_transaction_and_insert' );
messaging_reliability_assert_no_private_diagnostics( $result, 'existing_thread_attachment_engine_failure' );

$existing_text_only = new Messaging_Reliability_WPDB( 'wp_existing_text_only_' );
messaging_reliability_reset( $existing_text_only );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => 'private text' ] );
messaging_reliability_assert( ! ( $result instanceof WP_Error ) && $existing_text_only->metadata_calls === [], 'ordinary_existing_thread_text_message_skips_engine_metadata_query' );

$ambiguous_commit = new Messaging_Reliability_WPDB( 'wp_ambiguous_commit_' );
$ambiguous_commit->commit_fails = true;
messaging_reliability_reset( $ambiguous_commit );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'idempotency_key' => 'ambiguous-commit-key-01' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'thread_create_failed', 'ambiguous commit failure returned the wrong result' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'ambiguous commit failure counted its send attempt once' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_telemetry'] === [ [ 'conversation_create', 'commit', 'commit_uncertain' ] ], 'ambiguous commit telemetry was not fixed-token only' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 0, 'ambiguous commit failure released its duplicate-prevention claim' );

$thrown_commit = new Messaging_Reliability_WPDB( 'wp_thrown_commit_' );
$thrown_commit->commit_throws = true;
messaging_reliability_reset( $thrown_commit );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'message' => 'private text', 'recipients' => [ 8 ], 'idempotency_key' => 'thrown-commit-key-0001' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'thread_create_failed', 'thrown commit returned the wrong result' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'thrown commit counted its send attempt once' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 0, 'thrown commit released its duplicate-prevention claim' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_telemetry'] === [ [ 'conversation_create', 'commit', 'exception' ] ], 'thrown commit telemetry exposed details or used the wrong stage' );

$ambiguous_message_insert = new Messaging_Reliability_WPDB( 'wp_ambiguous_message_insert_' );
$ambiguous_message_insert->message_insert_fails = true;
messaging_reliability_reset( $ambiguous_message_insert );
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => 'private text', 'idempotency_key' => 'ambiguous-request-0001' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'message_create_failed', 'ambiguous autocommit message failure returned the wrong result' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'ambiguous autocommit message failure counted its send attempt once' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_telemetry'] === [ [ 'message_send', 'message_insert', 'database_failure' ] ], 'message persistence telemetry was not fixed-token only' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 0, 'ambiguous autocommit failure released its duplicate-prevention claim' );

$durable_checkpoint = new Messaging_Reliability_WPDB( 'wp_durable_checkpoint_' );
messaging_reliability_reset( $durable_checkpoint );
$GLOBALS['messaging_reliability_checkpoint_result'] = false;
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => 'private text', 'idempotency_key' => 'request-key-1' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'idempotency_checkpoint_failed', 'post-durable checkpoint failure returned the wrong result' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_rate_calls'] ) === 1, 'durable message failure counted its send attempt once' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_telemetry'] === [], 'idempotency checkpoint failure emitted persistence database telemetry' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_releases'] === 0, 'durable checkpoint failure called the no-effects release path' );

// A conversation that others still share keeps the departure in it, published to those who stay.
$leave_with_others = new Messaging_Reliability_WPDB( 'wp_leave_others_' );
messaging_reliability_reset( $leave_with_others );
$leave_with_others->remaining_participants = 2;
$result = ( new IARF_Messaging_Service() )->leave_thread( 55, 7 );
$departures = array_values( array_filter( $leave_with_others->inserts, static fn( array $insert ): bool => $insert[0] === 'wp_leave_others_iarf_chat_messages' && ( $insert[1]['type'] ?? '' ) === 'system' ) );
messaging_reliability_assert( $result === [ 'success' => true ], 'leaving a shared conversation did not succeed' );
messaging_reliability_assert( count( $departures ) === 1 && IARF_Messaging_Notice::decode( $departures[0][1]['content'] ) === [ 'kind' => 'departure', 'values' => [ 'actor' => 'Ada Fixture' ] ] && $departures[0][1]['sender_id'] === 7 && $departures[0][1]['thread_id'] === 55, 'leaving did not write the departure line from the leaver' );
messaging_reliability_assert( $leave_with_others->deletes === [ [ 'wp_leave_others_iarf_chat_participants', [ 'thread_id' => 55, 'user_id' => 7 ] ] ], 'leaving removed more than the leaver from the conversation' );
messaging_reliability_assert( count( $GLOBALS['messaging_reliability_socket_events'] ) === 1 && $GLOBALS['messaging_reliability_socket_events'][0][0] === 'new_message' && $GLOBALS['messaging_reliability_socket_events'][0][1]['message']['type'] === 'system', 'the departure line was not published to those who stay' );

// The last member leaving removes the empty conversation and writes nothing into it.
$leave_alone = new Messaging_Reliability_WPDB( 'wp_leave_alone_' );
messaging_reliability_reset( $leave_alone );
$leave_alone->remaining_participants = 0;
$result = ( new IARF_Messaging_Service() )->leave_thread( 55, 7 );
messaging_reliability_assert( $result === [ 'success' => true ] && ! array_filter( $leave_alone->inserts, static fn( array $insert ): bool => ( $insert[1]['type'] ?? '' ) === 'system' ), 'the last member leaving wrote a departure line into the conversation being removed' );
messaging_reliability_assert( in_array( [ 'wp_leave_alone_iarf_chat_threads', [ 'id' => 55 ] ], $leave_alone->deletes, true ), 'the last member leaving did not remove the empty conversation' );
messaging_reliability_assert( $GLOBALS['messaging_reliability_socket_events'] === [], 'the last member leaving published a departure' );

// A message into a conversation nobody else is in is refused, not stored and reported as sent.
$closed = new Messaging_Reliability_WPDB( 'wp_closed_conversation_' );
messaging_reliability_reset( $closed );
$closed->others_present = false;
$result = ( new IARF_Messaging_Service() )->send_message_custom( 7, [ 'id' => 55, 'message' => 'private text', 'idempotency_key' => 'closed-conversation-key-1' ] );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'conversation_closed' && $result->get_error_data() === [ 'status' => 409 ], 'a message into a conversation nobody else is in was not refused with a stable 409' );
messaging_reliability_assert( $closed->inserts === [] && $GLOBALS['messaging_reliability_releases'] === 1, 'a refused message into a closed conversation was stored or kept its claim' );

// The inbox answers its first page as before, and pages and searches on the server.
$inbox_queries = static fn( Messaging_Reliability_WPDB $db ): array => array_values( array_filter( $db->prepared_queries, static fn( array $prepared ): bool => str_contains( $prepared['query'], 'FROM ' . $db->prefix . 'iarf_chat_threads t' ) ) );

$inbox = new Messaging_Reliability_WPDB( 'wp_inbox_' );
messaging_reliability_reset( $inbox );
$inbox->inbox_rows = [ (object) [ 'id' => 501, 'updated_at' => '2026-12-20 10:00:00', 'subject' => '', 'last_message_preview' => 'Hi', 'unread_count' => 0, 'last_sender_id' => 2 ] ];
$first_page = ( new IARF_Messaging_Service() )->get_all_threads( 7 );
$queries = $inbox_queries( $inbox );
messaging_reliability_assert( is_array( $first_page ) && count( $first_page ) === 1 && $first_page[0]->id === 501, 'the first inbox page did not return its conversations as a plain list' );
messaging_reliability_assert( count( $queries ) === 1 && $queries[0]['args'] === [ 7 ] && str_contains( $queries[0]['query'], 'LIMIT 50' ) && ! str_contains( $queries[0]['query'], 't.updated_at <' ), 'the first inbox page was not the newest fifty without a cursor or search' );

$paged = new Messaging_Reliability_WPDB( 'wp_inbox_paged_' );
messaging_reliability_reset( $paged );
( new IARF_Messaging_Service() )->get_all_threads( 7, '2026-12-20 10:00:00|501' );
$queries = $inbox_queries( $paged );
messaging_reliability_assert( count( $queries ) === 1 && $queries[0]['args'] === [ 7, '2026-12-20 10:00:00', '2026-12-20 10:00:00', 501 ] && str_contains( $queries[0]['query'], 't.id < %d' ), 'the cursor did not page past the last conversation of the previous page' );

$searched = new Messaging_Reliability_WPDB( 'wp_inbox_search_' );
messaging_reliability_reset( $searched );
( new IARF_Messaging_Service() )->get_all_threads( 7, '', 'Ada_%' );
$queries = $inbox_queries( $searched );
messaging_reliability_assert( count( $queries ) === 1 && $queries[0]['args'] === [ 7, '%Ada\\_\\%%', '%Ada\\_\\%%', '%Ada\\_\\%%' ] && str_contains( $queries[0]['query'], 'su.display_name LIKE %s' ), 'the search did not match the subject, the last message and member names with the term taken literally' );

$bad_cursor = new Messaging_Reliability_WPDB( 'wp_inbox_bad_cursor_' );
messaging_reliability_reset( $bad_cursor );
$result = ( new IARF_Messaging_Service() )->get_all_threads( 7, 'yesterday' );
messaging_reliability_assert( $result instanceof WP_Error && $result->get_error_code() === 'invalid_cursor' && $result->get_error_data() === [ 'status' => 400 ] && $inbox_queries( $bad_cursor ) === [], 'a malformed inbox cursor was not refused before the query ran' );

echo "Messaging conversation reliability test passed.\n";
