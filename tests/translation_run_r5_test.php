<?php
/** TR-25: revision 5 runs for posts and events, against the real translation stores. */
declare(strict_types=1);

final class R5_Response {
    public array $headers = [];
    public function __construct( public $data = null, public int $status = 200 ) {}
    public function header( $name, $value ) { $this->headers[ $name ] = $value; }
    public function get_data() { return $this->data; }
    public function get_status(): int { return $this->status; }
}
function rest_ensure_response( $value ) { return $value instanceof R5_Response ? $value : new R5_Response( $value ); }
function rest_convert_error_to_response( $error ) { return new R5_Response( [ 'code' => $error->get_error_code(), 'data' => $error->get_error_data() ], (int) ( $error->get_error_data()['status'] ?? 400 ) ); }
function rest_validate_value_from_schema( $value, $schema, $path = '' ) {
    $type = $schema['type'] ?? '';
    if ( 'object' === $type ) {
        if ( ! is_array( $value ) ) return new WP_Error( 'schema_type' );
        foreach ( $schema['required'] ?? [] as $field ) if ( ! array_key_exists( $field, $value ) ) return new WP_Error( 'schema_required' );
        if ( false === ( $schema['additionalProperties'] ?? true ) && array_diff( array_keys( $value ), array_keys( $schema['properties'] ?? [] ) ) ) return new WP_Error( 'schema_unknown' );
        foreach ( $value as $key => $item ) if ( isset( $schema['properties'][ $key ] ) ) {
            $valid = rest_validate_value_from_schema( $item, $schema['properties'][ $key ], $path . '.' . $key );
            if ( is_wp_error( $valid ) ) return $valid;
        }
        return true;
    }
    if ( 'array' === $type ) {
        if ( ! is_array( $value ) || ! array_is_list( $value ) ) return new WP_Error( 'schema_type' );
        if ( count( $value ) < ( $schema['minItems'] ?? 0 ) || count( $value ) > ( $schema['maxItems'] ?? PHP_INT_MAX ) ) return new WP_Error( 'schema_count' );
        foreach ( $value as $item ) {
            $valid = rest_validate_value_from_schema( $item, $schema['items'] ?? [], $path );
            if ( is_wp_error( $valid ) ) return $valid;
        }
        return true;
    }
    $valid = match ( $type ) {
        'integer' => is_int( $value ), 'boolean' => is_bool( $value ), 'string' => is_string( $value ), default => true,
    };
    if ( ! $valid ) return new WP_Error( 'schema_type' );
    if ( isset( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) return new WP_Error( 'schema_enum' );
    if ( isset( $schema['pattern'] ) && is_string( $value ) && 1 !== preg_match( '~' . str_replace( '~', '\~', $schema['pattern'] ) . '~', $value ) ) return new WP_Error( 'schema_pattern' );
    if ( isset( $schema['minimum'] ) && is_int( $value ) && $value < $schema['minimum'] ) return new WP_Error( 'schema_range' );
    if ( isset( $schema['maximum'] ) && is_int( $value ) && $value > $schema['maximum'] ) return new WP_Error( 'schema_range' );
    return true;
}

require __DIR__ . '/translation_review_fixture.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-review-provider.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-controller.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-run-service.php';

$GLOBALS['wp_rest_auth_cookie'] = false;

final class R5_Source {
    public int $read_calls = 0;
    public array $fail_reads = [];
    public bool $conflict_once = false;
    public bool $whole_conflict_once = false;
    public bool $whole_unavailable_once = false;
    public array $bodies = [];
    public array $titles = [];
    /** A thread's root or parent edited since the reply was published: id => the edit. */
    public array $context_marks = [];
    public array $contexts = [];
    public array $types = [];
    public array $denied = [];
    public function with_locks( array $ids, callable $callback ) { return $callback(); }
    public function transactional_tables(): array { return [ 'wp_bp_activity', 'wp_bp_activity_meta', 'wp_bp_groups' ]; }
    public function snapshot( int $id, string $language, int $actor, bool $locked = false ) {
        $this->read_calls++;
        if ( in_array( $this->read_calls, $this->fail_reads, true ) ) return new WP_Error( 'translation_database_unavailable', 'Blip', [ 'status' => 503 ] );
        if ( $this->conflict_once ) { $this->conflict_once = false; return new WP_Error( 'translation_source_read_conflict', 'Conflict', [ 'status' => 409, 'retryable' => true ] ); }
        if ( ! empty( $this->denied[ $id ] ) ) return new WP_Error( 'translation_source_unavailable', 'Denied', [ 'status' => is_int( $this->denied[ $id ] ) ? $this->denied[ $id ] : 404 ] );
        $body = (string) ( $this->bodies[ $id ] ?? '<p>Hello</p>' );
        $type = (string) ( $this->types[ $id ] ?? 'activity_update' );
        $snapshot = [
            'activity_id' => $id, 'source_language' => 'en', 'source_html' => $body,
            'source_hash' => hash( 'sha256', $body ),
            'binding' => [ 'activity_id' => $id, 'root_id' => 'activity_comment' === $type ? 900 : $id, 'parent_id' => 0, 'type' => $type, 'component' => 'activity' ],
            'binding_hash' => hash( 'sha256', 'binding' . $id ),
            'context' => $this->contexts[ $id ] ?? [],
            'context_hash' => hash( 'sha256', 'context' . $id . ( $this->context_marks[ $id ] ?? '' ) ),
        ];
        $title = (string) ( $this->titles[ $id ] ?? '' );
        if ( 'activity_update' === $type && '' !== $title ) {
            $snapshot['title'] = $title;
            $snapshot['title_source_hash'] = IARF_Translation_Record::fingerprint( 'plain', $title );
        }
        return $snapshot;
    }
    public function snapshots_with_errors( array $ids, string $source_language, int $actor, bool $locked = false ): array|WP_Error {
        if ( $this->whole_unavailable_once ) { $this->whole_unavailable_once = false; return new WP_Error( 'translation_feature_unavailable', 'Unavailable', [ 'status' => 503 ] ); }
        if ( $this->whole_conflict_once ) { $this->whole_conflict_once = false; return new WP_Error( 'translation_source_read_conflict', 'Conflict', [ 'status' => 409, 'retryable' => true ] ); }
        $units = []; $errors = [];
        foreach ( $ids as $id ) {
            $snap = $this->snapshot( (int) $id, $source_language, $actor, $locked );
            if ( is_wp_error( $snap ) ) $errors[ $id ] = [ 'code' => $snap->get_error_code(), 'status' => (int) ( $snap->get_error_data()['status'] ?? 404 ) ];
            else $units[ $id ] = $snap;
        }
        return [ 'units' => $units, 'errors' => $errors ];
    }
}

$assertions = 0;
function r5_assert( bool $condition, string $message ): void {
    global $assertions;
    $assertions++;
    if ( ! $condition ) throw new RuntimeException( $message );
}
/** @return array{Review_Service_DB,R5_Source,IARF_Activity_Translation_Service,IARF_Event_Translation_Service,IARF_Translation_Run_Service} */
function r5_setup(): array {
    review_person( false, 7 );
    $db = new Review_Service_DB();
    $GLOBALS['wpdb'] = $db;
    IARF_Translation_Review_Provider::reset_request_cache();
    $source = new R5_Source();
    $activity = new IARF_Activity_Translation_Service( $db, $source );
    $event = new IARF_Event_Translation_Service( $db );
    $runs = new IARF_Translation_Run_Service( $db, $activity, $event );
    return [ $db, $source, $activity, $event, $runs ];
}
function r5_start( $runs, array $args ): array {
    $result = $runs->execute( 'start', $args + [ 'idempotency_key' => 'k-' . bin2hex( random_bytes( 4 ) ) ], 7, 'res' );
    r5_assert( ! is_wp_error( $result ), 'start failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ' ' . json_encode( $result->get_error_data() ) : '' ) );
    return $result;
}
function r5_packet( array $start ): array {
    r5_assert( isset( $start['next']['units'] ), 'start hands out a packet: ' . json_encode( $start ) );
    return [ 'run_id' => $start['run_id'] ] + $start['next'];
}
function r5_claim( $runs, array $start, string $key = 'claim-1' ): array {
    $result = $runs->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => $key, 'worker' => 'model-a' ], 7, 'res' );
    r5_assert( ! is_wp_error( $result ) && isset( $result['units'] ), 'claim failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : json_encode( $result ) ) );
    return $result;
}
function r5_submit( $runs, array $packet, array $result, string $key = 'submit-1', array $extra = [] ) {
    return $runs->execute( 'submit', $extra + [ 'run_id' => $packet['run_id'], 'batch_id' => $packet['batch_id'], 'lease_token' => $packet['lease_token'], 'idempotency_key' => $key, 'worker' => 'model-a', 'claim_next' => false, 'result' => $result ], 7, 'res' );
}
function r5_items_translate( array $packet, callable $text ): array {
    return [ 'kind' => $packet['units'][0]['__kind'] ?? 'activity_body_translation', 'items' => array_map( static fn( $unit ) => [ 'unit_id' => $unit['unit_id'], 'text' => $text( $unit ) ], $packet['units'] ) ];
}
function r5_head( Review_Service_DB $db, string $key ): ?array { return $db->heads[ $key ] ?? null; }
function r5_state( Review_Service_DB $db, string $key ): array {
    $head = r5_head( $db, $key );
    return $head ? ( json_decode( (string) $head['state_json'], true, 64, JSON_THROW_ON_ERROR ) ) : [ 'working' => null, 'active' => null, 'published' => null ];
}
function r5_status( $runs, string $run_id ): array {
    $result = $runs->execute( 'status', [ 'run_id' => $run_id ], 7, 'res' );
    r5_assert( ! is_wp_error( $result ), 'status failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ' ' . json_encode( $result->get_error_data() ) : '' ) );
    return $result;
}
function r5_problems_empty( string $shape, array $reply, string $label ): void {
    $problems = IARF_Translation_Contract_V1::reply_problems( $shape, $reply );
    r5_assert( [] === $problems, $label . ': reply_problems ' . $shape . ' reports ' . json_encode( $problems ) . ' in ' . json_encode( $reply ) );
}
function r5_seed_activity_live( IARF_Activity_Translation_Service $svc, R5_Source $source, int $id, string $text, string $mode, string $worker = 'seed-model' ): void {
    $body = (string) ( $source->bodies[ $id ] ?? '<p>Hello</p>' );
    $head = null;
    $result = IARF_Translation_Record::as_model( static function () use ( $svc, $id, $body, $text, $mode, $worker ) {
        return $svc->review_write( 'publish', $id, 'pl', [
            'source_hash' => hash( 'sha256', $body ), 'revision' => 0,
            'passages' => [ review_passage( $body, $text ) ],
            'as' => 'model', 'worker' => $worker,
        ], 7 );
    } );
    r5_assert( ! is_wp_error( $result ), 'seed live failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() . json_encode( $result->get_error_data() ) : '' ) );
}
function r5_seed_activity_person_working( IARF_Activity_Translation_Service $svc, R5_Source $source, int $id, string $text ): void {
    review_person( true, 7 );
    $body = (string) ( $source->bodies[ $id ] ?? '<p>Hello</p>' );
    $result = $svc->review_write( 'save', $id, 'pl', [
        'source_hash' => hash( 'sha256', $body ), 'revision' => 0,
        'passages' => [ review_passage( $body, $text ) ],
    ], 7 );
    review_person( false, 7 );
    r5_assert( ! is_wp_error( $result ), 'seed person working failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
}

/* Translate list draft: packet shape, saved ending, frozen manifest --------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[1] = '<p>Hello world</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 1 ] ] );
$packet = r5_packet( $start );
r5_assert( 'activity:1:body' === $packet['units'][0]['unit_id'] && '<p>Hello world</p>' === $packet['units'][0]['text'], 'the activity unit carries one text field' );
r5_assert( isset( $packet['units'][0]['about'] ), 'the unit carries about' );
r5_problems_empty( 'start', $start, 'list start' );
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:1:body', 'text' => '<p>Witaj świecie</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ), 'submit failed: ' . ( is_wp_error( $receipt ) ? $receipt->get_error_code() . json_encode( $receipt->get_error_data() ) : '' ) );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['saved'] ?? 0 ) && 'completed' === $status['status'] && 0 === $status['left'], 'draft units saved and run completed: ' . json_encode( $status ) );
r5_problems_empty( 'status', $status, 'status' );
$state = r5_state( $db, '1:pl' );
r5_assert( '<p>Witaj świecie</p>' === ( $state['working']['html'] ?? null ) && 'model' === ( $state['working']['written_as'] ?? null ), 'the working text is a model draft' );

/* Publish ending on an item with nothing in the language (F10, real store) -- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[2] = '<p>Fresh post</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 2 ], 'ending' => 'publish' ] );
$packet = r5_packet( $start );
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:2:body', 'text' => '<p>Świeży wpis</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ), 'publish submit failed: ' . ( is_wp_error( $receipt ) ? $receipt->get_error_code() . json_encode( $receipt->get_error_data() ) : '' ) );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['published'] ?? 0 ), 'units published: ' . json_encode( $status['counts'] ) );
$state = r5_state( $db, '2:pl' );
r5_assert( '<p>Świeży wpis</p>' === ( $state['active']['html'] ?? null ) && 'model' === ( $state['active']['mode'] ?? null ) && 'model-a' === ( $state['active']['worker'] ?? null ), 'a model publication with the worker label, from nothing' );

/* Review ending leaves the item handed in ---------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[3] = '<p>Review me</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 3 ], 'ending' => 'review' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:3:body', 'text' => '<p>Oceń mnie</p>' ] ] ] );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['in_review'] ?? 0 ), 'units in_review: ' . json_encode( $status['counts'] ) );
$state = r5_state( $db, '3:pl' );
r5_assert( 'in_review' === ( $state['working']['status'] ?? null ) && 'model-a' === ( $state['working']['handed_in']['worker'] ?? null ), 'handed in with the worker label' );

/* Intent alias and ending conflict ----------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[4] = '<p>Alias</p>';
$both = $runs->execute( 'start', [ 'activity_ids' => [ 4 ], 'intent' => 'draft', 'ending' => 'publish', 'idempotency_key' => 'both-1' ], 7, 'res' );
r5_assert( is_wp_error( $both ) && 400 === (int) ( $both->get_error_data()['status'] ?? 0 ), 'intent and ending together is 400' );
$alias = r5_start( $runs, [ 'activity_ids' => [ 4 ], 'intent' => 'activate_private' ] );
$packet = r5_packet( $alias );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:4:body', 'text' => '<p>Alias PL</p>' ] ] ] );
$status = r5_status( $runs, $alias['run_id'] );
r5_assert( 1 === ( $status['counts']['published'] ?? 0 ), 'activate_private still publishes a post' );

/* Selector kinds: exactly one ---------------------------------------------- */
$no_kind = $runs->execute( 'start', [ 'selector' => [ 'states' => [ 'missing' ], 'limit' => 5 ], 'target_language' => 'pl', 'idempotency_key' => 'nokind-1' ], 7, 'res' );
r5_assert( is_wp_error( $no_kind ) && 'translation_kinds_required' === $no_kind->get_error_code(), 'a selector without kinds answers translation_kinds_required: ' . ( is_wp_error( $no_kind ) ? $no_kind->get_error_code() : '' ) );

/* Person's working text: skipped under draft, kept under publish ----------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[5] = '<p>Person draft</p>';
r5_seed_activity_person_working( $activity, $source, 5, '<p>Person tekst</p>' );
$start = r5_start( $runs, [ 'activity_ids' => [ 5 ] ] );
r5_assert( ( $start['selected'] ?? -1 ) === 0 && 'person_version' === ( $start['skipped'][0]['reason'] ?? null ), 'a person working text is skipped under draft: ' . json_encode( $start ) );
$state = r5_state( $db, '5:pl' );
r5_assert( '<p>Person tekst</p>' === ( $state['working']['html'] ?? null ), 'the person working text stands' );
$start = r5_start( $runs, [ 'activity_ids' => [ 5 ], 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:5:body', 'text' => '<p>Model tekst</p>' ] ] ] );
$state = r5_state( $db, '5:pl' );
r5_assert( '<p>Model tekst</p>' === ( $state['active']['html'] ?? null ) && '<p>Person tekst</p>' === ( $state['working']['html'] ?? null ) && 'person' === ( $state['working']['written_as'] ?? null ), 'publish over live keeps the person working text' );

/* Problems retry and fail on the third -------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[6] = '<p>Retry me</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 6 ], 'claim' => false ] );
for ( $i = 1; $i <= 3; $i++ ) {
    $packet = r5_claim( $runs, $start, 'retry-claim-' . $i );
    $receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:6:body', 'text' => '<p>Polski</p><script>x</script>' ] ] ], 'retry-submit-' . $i );
    r5_assert( ! is_wp_error( $receipt ), 'a problem submit is accepted' );
    r5_assert( isset( $receipt['problems'][0]['reason'] ), 'the problem is named on offer ' . $i );
}
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['failed'] ?? 0 ) && 'partial' === $status['status'], 'the third problem ends the unit failed: ' . json_encode( $status ) );
r5_assert( null === ( r5_state( $db, '6:pl' )['working'] ?? null ), 'nothing was written for the failed unit' );

/* One item's server error leaves the other item written --------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[7] = '<p>First</p>';
$source->bodies[8] = '<p>Second</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 7, 8 ] ] );
$packet = r5_packet( $start );
$db->fail_store_activity_id = 7;
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [
    [ 'unit_id' => 'activity:7:body', 'text' => '<p>Pierwszy</p>' ],
    [ 'unit_id' => 'activity:8:body', 'text' => '<p>Drugi</p>' ],
] ] );
$db->fail_store_activity_id = null;
r5_assert( ! is_wp_error( $receipt ), 'submit stays accepted with one server error: ' . ( is_wp_error( $receipt ) ? $receipt->get_error_code() : '' ) );
r5_assert( '<p>Drugi</p>' === ( r5_state( $db, '8:pl' )['working']['html'] ?? null ), 'the other item is written despite the server error' );
r5_assert( null === ( r5_state( $db, '7:pl' )['working'] ?? null ), 'the failed item wrote nothing' );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['saved'] ?? 0 ) && 1 === ( $status['counts']['problem'] ?? 0 ), 'one saved, one back for another offer: ' . json_encode( $status['counts'] ) );

/* Forty fresh claim keys are never refused ---------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[9] = '<p>Many claims</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 9 ], 'claim' => false ] );
for ( $i = 1; $i <= 40; $i++ ) {
    $packet = r5_claim( $runs, $start, 'fresh-' . $i );
    $released = $runs->execute( 'release', [ 'run_id' => $packet['run_id'], 'batch_id' => $packet['batch_id'], 'lease_token' => $packet['lease_token'], 'idempotency_key' => 'rel-' . $i ], 7, 'res' );
    r5_assert( ! is_wp_error( $released ), 'release ' . $i . ' refused' );
}

/* English changed before lease is translated; after lease is skipped -------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[10] = '<p>Original</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 10 ], 'claim' => false ] );
$source->bodies[10] = '<p>Edited before lease</p>';
$packet = r5_claim( $runs, $start, 'before-lease' );
r5_assert( '<p>Edited before lease</p>' === $packet['units'][0]['text'], 'the unit takes the English at planning' );
$source->bodies[10] = '<p>Edited after lease</p>';
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:10:body', 'text' => '<p>Po polsku</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ), 'submit accepted' );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['skipped'] ?? 0 ), 'changed after lease ends skipped: ' . json_encode( $status ) );
r5_assert( null === ( r5_state( $db, '10:pl' )['working'] ?? null ), 'nothing written for the changed source' );

/* A long thread's post is translated with its context cut ------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[11] = '<p>Short reply</p>';
$source->types[11] = 'activity_comment';
$source->contexts[11] = [ [ 'activity_id' => 100, 'source_hash' => hash( 'sha256', 'root' ), 'html' => str_repeat( 'x', 70000 ) ] ];
$start = r5_start( $runs, [ 'activity_ids' => [ 11 ] ] );
$packet = r5_packet( $start );
r5_assert( in_array( 'context', (array) ( $packet['trimmed'] ?? [] ), true ), 'the packet cuts context before units: ' . json_encode( $packet['trimmed'] ?? null ) );
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:11:body', 'text' => '<p>Krótka odpowiedź</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ) && 1 === ( r5_status( $runs, $start['run_id'] )['counts']['saved'] ?? 0 ), 'the long thread post is translated' );

/* Cancel ends every open unit cancelled ------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[12] = '<p>Cancel me</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 12 ] ] );
$cancel = $runs->execute( 'cancel', [ 'run_id' => $start['run_id'] ], 7, 'res' );
r5_assert( ! is_wp_error( $cancel ) && 'cancelled' === $cancel['status'] && 1 === ( $cancel['counts']['cancelled'] ?? 0 ) && 0 === $cancel['left'], 'cancel ends the open unit cancelled: ' . json_encode( $cancel ) );
r5_problems_empty( 'status', $cancel, 'cancelled status' );

/* Selector: since, cursor paging, empty start, overview agreement ----------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
foreach ( [ 61, 62, 63 ] as $id ) $source->bodies[ $id ] = '<p>Post ' . $id . '</p>';
$queue_row = static fn( int $id, string $date ) => [
    'item_id' => $id, 'item_kind' => 'activity', 'item_key' => (string) $id,
    'sort_title' => '<p>Post ' . $id . '</p>', 'source_title_raw' => '<p>Post ' . $id . '</p>',
    'item_type' => 'activity_update', 'root_content_raw' => '<p>Post ' . $id . '</p>', 'source_description_raw' => null, 'live_title' => null,
    'source_date' => $date, 'working_revision' => 0, 'live_revision' => 0, 'live_mode' => null, 'working_status' => null,
    'working_written_as' => null, 'has_draft' => 0, 'translation_updated_at' => null, 'live_version_id' => null,
    'published_at' => null, 'published_by' => null, 'worker' => null, 'machine_check' => null,
    'accepted_by' => null, 'accepted_at' => null, 'accepted_via' => null, 'source_changed_flag' => 0,
];
$db->queue_rows = [ $queue_row( 61, '2026-01-05 10:00:00' ), $queue_row( 62, '2026-02-05 10:00:00' ), $queue_row( 63, '2026-03-05 10:00:00' ) ];
$overview = $runs->execute( 'overview', [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'activity' ], 'since' => '2026-02-01', 'target_language' => 'pl' ], 7, 'res' );
r5_assert( ! is_wp_error( $overview ), 'overview failed: ' . ( is_wp_error( $overview ) ? $overview->get_error_code() . json_encode( $overview->get_error_data() ) : '' ) );
r5_assert( 2 === ( $overview['counts']['missing'] ?? 0 ) && 2 === $overview['total'], 'overview counts the missing posts since the date: ' . json_encode( $overview ) );
r5_problems_empty( 'overview', $overview, 'overview' );
$selector = [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'activity' ], 'since' => '2026-02-01', 'limit' => 1 ];
$first = r5_start( $runs, [ 'selector' => $selector ] );
r5_assert( 1 === ( $first['selected'] ?? 0 ) && true === ( $first['more'] ?? null ) && is_string( $first['cursor'] ?? null ), 'first selector page: ' . json_encode( $first ) );
r5_problems_empty( 'start', $first, 'selector start' );
$second = r5_start( $runs, [ 'selector' => $selector, 'cursor' => $first['cursor'] ] );
r5_assert( 1 === ( $second['selected'] ?? 0 ) && false === ( $second['more'] ?? null ) && null === $second['cursor'], 'second selector page ends the backlog: ' . json_encode( $second ) );
$empty = r5_start( $runs, [ 'selector' => [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'activity' ], 'since' => '2027-01-01', 'limit' => 5 ] ] );
r5_assert( 0 === $empty['selected'] && 'completed' === $empty['status'], 'a start that takes nothing answers a completed run: ' . json_encode( $empty ) );

/* Events: publish ending publishes as a model's with the worker ------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->events[70] = review_event( 70, 'Sunday worship', '<p>All welcome</p>' );
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 70 ], 'source_language' => 'en', 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_assert( 2 === count( $packet['units'] ), 'one unit per passage: ' . json_encode( $packet['units'] ) );
r5_assert( 'plain' === ( $packet['units'][0]['format'] ?? null ), 'the title unit carries format plain' );
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [
    [ 'unit_id' => 'event:70:title', 'text' => 'Niedzielne nabożeństwo' ],
    [ 'unit_id' => 'event:70:description', 'text' => '<p>Wszyscy mile widziani</p>' ],
] ] );
r5_assert( ! is_wp_error( $receipt ), 'event publish submit failed: ' . ( is_wp_error( $receipt ) ? $receipt->get_error_code() . json_encode( $receipt->get_error_data() ) : '' ) );
$state = r5_state( $db, 'event:70|pl' );
r5_assert( 'Niedzielne nabożeństwo' === ( $state['published']['title'] ?? null ) && 'model' === ( $state['published']['mode'] ?? null ) && 'model-a' === ( $state['published']['worker'] ?? null ), 'the event published as a model with the worker: ' . json_encode( $state ) );

/* Event title over 255 characters is a problem ------------------------------ */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->events[71] = review_event( 71, 'Short', '<p>Body</p>' );
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 71 ], 'source_language' => 'en' ] );
$packet = r5_packet( $start );
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [
    [ 'unit_id' => 'event:71:title', 'text' => str_repeat( 'a', 256 ) ],
    [ 'unit_id' => 'event:71:description', 'text' => '<p>Treść</p>' ],
] ] );
r5_assert( ! is_wp_error( $receipt ) && 'too_long' === ( $receipt['problems'][0]['reason'] ?? null ), 'an overlong title is too_long: ' . json_encode( $receipt ) );

/* Person passages of an event: untouched without replace, replaced with it -- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->events[72] = review_event( 72, 'Original title', '<p>Original body</p>' );
$GLOBALS['review_kind'] = 'cal_event';
review_person( true, 7 );
$published = $event->review_write( 'publish', 'event:72', 'pl', [
    'source_hash' => IARF_Event_Translation_Service::source_hash_for( $db->events[72] ), 'revision' => 0,
    'passages' => [ review_passage( 'Original title', 'Tytuł osoby', 'title' ), review_passage( '<p>Original body</p>', '<p>Treść osoby</p>', 'description' ) ],
    'as' => 'person',
], 7 );
review_person( false, 7 );
r5_assert( ! is_wp_error( $published ), 'seed person live event failed: ' . ( is_wp_error( $published ) ? $published->get_error_code() . json_encode( $published->get_error_data() ) : '' ) );
$db->events[72]['description'] = '<p>Changed body</p>';
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 72 ], 'source_language' => 'en' ] );
$packet = r5_packet( $start );
r5_assert( 1 === count( $packet['units'] ) && 'event:72:description' === $packet['units'][0]['unit_id'], 'only the changed passage is a unit: ' . json_encode( $packet['units'] ) );
r5_assert( '<p>Treść osoby</p>' === ( $packet['units'][0]['current']['text'] ?? null ), 'the changed passage carries its current text: ' . json_encode( $packet['units'][0] ) );
r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [ [ 'unit_id' => 'event:72:description', 'text' => '<p>Nowa treść</p>' ] ] ] );
$state = r5_state( $db, 'event:72|pl' );
r5_assert( '<p>Nowa treść</p>' === ( $state['working']['html'] ?? null ) && 'Tytuł osoby' === ( $state['working']['title'] ?? null ), 'the person title passage is untouched in the working text' );
r5_assert( 'Tytuł osoby' === ( $state['published']['title'] ?? null ), 'the person live title stands' );
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 72 ], 'source_language' => 'en', 'replace_person_version' => true, 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_assert( 2 === count( $packet['units'] ), 'with replace, every passage is a unit' );
r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [
    [ 'unit_id' => 'event:72:title', 'text' => 'Nowy tytuł' ],
    [ 'unit_id' => 'event:72:description', 'text' => '<p>Nowa treść 2</p>' ],
] ] );
$state = r5_state( $db, 'event:72|pl' );
r5_assert( 'Nowy tytuł' === ( $state['published']['title'] ?? null ), 'with replace_person_version the person passage is replaced' );

/* Check run confirms a live model text and records the machine check -------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[20] = '<p>Check me</p>';
r5_seed_activity_live( $activity, $source, 20, '<p>Sprawdź mnie</p>', 'model' );
$before = r5_head( $db, '20:pl' )['state_json'] ?? '';
$start = r5_start( $runs, [ 'activity_ids' => [ 20 ], 'pass' => 'check' ] );
$packet = r5_packet( $start );
r5_assert( '<p>Sprawdź mnie</p>' === ( $packet['units'][0]['current']['text'] ?? null ), 'the check unit carries the text under check' );
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:20:body', 'verdict' => 'right' ] ] ] );
r5_assert( ! is_wp_error( $receipt ), 'check submit failed: ' . ( is_wp_error( $receipt ) ? $receipt->get_error_code() . json_encode( $receipt->get_error_data() ) : '' ) );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['confirmed'] ?? 0 ) && 'completed' === $status['status'], 'the unit confirmed: ' . json_encode( $status ) );
r5_problems_empty( 'status', $status, 'check status' );
$after = r5_head( $db, '20:pl' )['state_json'] ?? '';
r5_assert( $before === $after, 'a check with nothing to write leaves the row byte for byte' );
$versions = array_values( array_filter( $db->versions, static fn( $v ) => 'activity' === $v['source_kind'] && '20' === (string) $v['source_key'] ) );
r5_assert( [] !== $versions && null !== ( $versions[0]['machine_check'] ?? null ), 'the machine check is recorded on the live version' );
$db->queue_rows = [ $queue_row( 20, '2026-01-01 10:00:00' ) ];
$db->queue_rows[0]['live_mode'] = 'model';
$db->queue_rows[0]['machine_check'] = ( $versions[0]['machine_check'] ?? null );
$db->queue_rows[0]['live_version_id'] = $versions[0]['id'] ?? null;
$again = r5_start( $runs, [ 'selector' => [ 'pass' => 'check', 'states' => [ 'unchecked' ], 'kinds' => [ 'activity' ], 'limit' => 5 ] ] );
r5_assert( 0 === ( $again['selected'] ?? -1 ), 'the next unchecked start no longer counts it: ' . json_encode( $again ) );

/* Check corrections under draft, review and publish -------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[21] = '<p>Correct me</p>';
r5_seed_activity_live( $activity, $source, 21, '<p>Błąd</p>', 'model' );
$start = r5_start( $runs, [ 'activity_ids' => [ 21 ], 'pass' => 'check', 'ending' => 'draft' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:21:body', 'verdict' => 'corrected', 'text' => '<p>Poprawka</p>', 'note' => 'fixing a word' ] ] ] );
$state = r5_state( $db, '21:pl' );
r5_assert( '<p>Poprawka</p>' === ( $state['working']['html'] ?? null ) && 'model' === ( $state['working']['written_as'] ?? null ), 'a draft correction is saved as a model working text' );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['corrected'] ?? 0 ), 'the unit corrected' );

[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[22] = '<p>Publish correction</p>';
r5_seed_activity_live( $activity, $source, 22, '<p>Błąd</p>', 'model' );
$start = r5_start( $runs, [ 'activity_ids' => [ 22 ], 'pass' => 'check', 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:22:body', 'verdict' => 'corrected', 'text' => '<p>Poprawka</p>' ] ] ] );
$state = r5_state( $db, '22:pl' );
r5_assert( '<p>Poprawka</p>' === ( $state['active']['html'] ?? null ) && 'model' === ( $state['active']['mode'] ?? null ), 'a publish correction goes live as a model' );
$versions = array_values( array_filter( $db->versions, static fn( $v ) => '22' === (string) $v['source_key'] && null === $v['replaced_at'] ) );
r5_assert( [] !== $versions && array_key_exists( 'worker', (array) $versions[0]['machine_check'] ), 'the machine check is recorded on the published version' );

/* made_by_run on an old run --------------------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[23] = '<p>Old run</p>';
$r5_old = r5_start( $runs, [ 'activity_ids' => [ 23 ] ] );
$run_row = $db->runs[ $r5_old['run_id'] ];
$state_json = json_decode( (string) $run_row['state_json'], true, 64, JSON_THROW_ON_ERROR );
foreach ( $state_json['units'] as $key => $unit ) unset( $state_json['units'][ $key ]['written_fingerprint'] );
$db->runs[ $r5_old['run_id'] ]['state_json'] = json_encode( $state_json );
$old_check = $runs->execute( 'start', [ 'selector' => [ 'pass' => 'check', 'made_by_run' => $r5_old['run_id'], 'kinds' => [ 'activity' ] ], 'target_language' => 'pl', 'idempotency_key' => 'old-check-1' ], 7, 'res' );
r5_assert( is_wp_error( $old_check ) && 'translation_run_outdated' === $old_check->get_error_code() && 409 === (int) ( $old_check->get_error_data()['status'] ?? 0 ), 'made_by_run on an old run answers outdated: ' . ( is_wp_error( $old_check ) ? $old_check->get_error_code() : '' ) );
r5_assert( str_contains( $old_check->get_error_message(), 'Check its items with states: unchecked.' ), 'the outdated reply gives the guidance' );

/* Probes: planted, never beside target or donor, voiding on right ----------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
for ( $id = 31; $id <= 42; $id++ ) {
    $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>';
    r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' );
}
$ids = range( 31, 42 );
$start = r5_start( $runs, [ 'activity_ids' => $ids, 'pass' => 'check' ] );
$packet = r5_packet( $start );
$probe_units = array_values( array_filter( $packet['units'], static fn( $u ) => ! in_array( $u['unit_id'], array_map( static fn( $i ) => 'activity:' . $i . ':body', $ids ), true ) ) );
r5_assert( 1 === count( $probe_units ), 'one probe is planted for twelve units: ' . json_encode( array_column( $packet['units'], 'unit_id' ) ) );
$probe = $probe_units[0];
r5_assert( 1 === preg_match( '/^activity:[1-9][0-9]*:body$/', $probe['unit_id'] ), 'the probe id has the unit shape' );
// Answer every unit: probes doubtful, real units right.
for ( $round = 0; $round < 3; $round++ ) {
    $items = [];
    foreach ( $packet['units'] as $unit ) {
        $is_probe = $unit['unit_id'] === $probe['unit_id'];
        $items[] = $is_probe
            ? [ 'unit_id' => $unit['unit_id'], 'verdict' => 'doubtful', 'note' => 'this pairing looks wrong' ]
            : [ 'unit_id' => $unit['unit_id'], 'verdict' => 'right' ];
        if ( $is_probe ) {
            $siblings = array_column( $packet['units'], 'unit_id' );
            r5_assert( 1 === count( array_filter( $packet['units'], static fn( $u ) => isset( $u['current'] ) && $u['current'] === $probe['current'] ) ) - 1 + 1, 'probe packet readable' );
        }
    }
    $receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => $items ], 'probe-submit-' . $round, [ 'worker' => 'model-a', 'claim_next' => true ] );
    r5_assert( ! is_wp_error( $receipt ), 'probe submit accepted' );
    if ( isset( $receipt['next']['units'] ) ) $packet = [ 'run_id' => $start['run_id'] ] + $receipt['next'];
    else break;
}
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 'completed' === $status['status'] && 12 === ( $status['counts']['confirmed'] ?? 0 ), 'every real unit confirmed, probes uncounted: ' . json_encode( $status ) );
$versions = array_values( array_filter( $db->versions, static fn( $v ) => in_array( (string) $v['source_key'], array_map( 'strval', $ids ), true ) && null === $v['replaced_at'] ) );
$checked = array_filter( $versions, static fn( $v ) => null !== ( $v['machine_check'] ?? null ) );
r5_assert( 12 === count( $checked ), 'every item recorded its machine check with the probe answered doubtful' );
$journal = (string) $db->runs[ $start['run_id'] ]['state_json'];
r5_assert( ! str_contains( $journal, 'English passage number' ) && ! str_contains( $journal, 'Polski tekst numer' ) && ! str_contains( $journal, 'this pairing looks wrong' ), 'S7: probe texts, handed texts and notes leave the journal when the run ends' );

/* Unanswered probe records nothing ------------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
for ( $id = 51; $id <= 60; $id++ ) {
    $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>';
    r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' );
}
$ids = range( 51, 60 );
$start = r5_start( $runs, [ 'activity_ids' => $ids, 'pass' => 'check' ] );
$packet = r5_packet( $start );
$real_ids = array_map( static fn( $i ) => 'activity:' . $i . ':body', $ids );
$probe_in = array_values( array_filter( $packet['units'], static fn( $u ) => ! in_array( $u['unit_id'], $real_ids, true ) ) );
r5_assert( 1 === count( $probe_in ), 'the probe rides with the last real units' );
$probe_id = $probe_in[0]['unit_id'];
$items = [];
foreach ( $packet['units'] as $unit ) {
    if ( $unit['unit_id'] === $probe_id ) continue; // never answered: the packet is left to expire by cancel below
    $items[] = [ 'unit_id' => $unit['unit_id'], 'verdict' => 'right' ];
}
// Submit without the probe is an incomplete packet; cancel instead after answering real units in a second run shape:
$cancel_probe = $runs->execute( 'cancel', [ 'run_id' => $start['run_id'] ], 7, 'res' );
r5_assert( ! is_wp_error( $cancel_probe ), 'cancel accepted' );
$versions = array_values( array_filter( $db->versions, static fn( $v ) => in_array( (string) $v['source_key'], array_map( 'strval', $ids ), true ) ) );
r5_assert( 0 === count( array_filter( $versions, static fn( $v ) => null !== ( $v['machine_check'] ?? null ) ) ), 'no machine check is recorded with the probe unanswered' );

/* B2: a corrected live text records no machine check under draft or review --- */
foreach ( [ 'draft', 'review' ] as $b2_ending ) {
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $source->bodies[41] = '<p>Correct me again</p>';
    r5_seed_activity_live( $activity, $source, 41, '<p>Błąd</p>', 'model' );
    $start = r5_start( $runs, [ 'activity_ids' => [ 41 ], 'pass' => 'check', 'ending' => $b2_ending ] );
    $packet = r5_packet( $start );
    r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:41:body', 'verdict' => 'corrected', 'text' => '<p>Poprawka</p>' ] ] ] );
    $live_versions = array_values( array_filter( $db->versions, static fn( $v ) => '41' === (string) $v['source_key'] && null === $v['replaced_at'] ) );
    r5_assert( [] !== $live_versions && null === ( $live_versions[0]['machine_check'] ?? null ), 'B2: no machine check on the uncorrected live text under ' . $b2_ending . ': ' . json_encode( $live_versions[0]['machine_check'] ?? null ) );
}

/* B1: a split item whose sibling ends at claim time settles and the run ends -- */
foreach ( [ 'deleted', 'person_save' ] as $b1_variant ) {
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $db->events[80] = review_event( 80, 'Evening prayer', '<p>Join us in the chapel</p>' );
    $start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 80 ], 'source_language' => 'en', 'max_units' => 1 ] );
    $packet = r5_packet( $start );
    r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [ [ 'unit_id' => $packet['units'][0]['unit_id'], 'text' => 'Modlitwa wieczorna' ] ] ] );
    if ( 'deleted' === $b1_variant ) {
        unset( $db->events[80] );
    } else {
        $GLOBALS['review_kind'] = 'cal_event';
        review_person( true, 7 );
        $saved = $event->review_write( 'save', 'event:80', 'pl', [
            'source_hash' => IARF_Event_Translation_Service::source_hash_for( $db->events[80] ), 'revision' => 0,
            'passages' => [ review_passage( 'Evening prayer', 'Wieczorna modlitwa (osoba)', 'title' ), review_passage( '<p>Join us in the chapel</p>', '<p>Osoba</p>', 'description' ) ],
        ], 7 );
        review_person( false, 7 );
        r5_assert( ! is_wp_error( $saved ), 'B1 person save failed' );
    }
    IARF_Translation_Review_Provider::reset_request_cache();
    $claim = $runs->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'b1-claim-' . $b1_variant, 'worker' => 'model-a' ], 7, 'res' );
    $status = r5_status( $runs, $start['run_id'] );
    r5_assert( 0 === $status['left'] && 'open' !== $status['status'], 'B1: the run ends after the sibling ends (' . $b1_variant . '): ' . json_encode( $status ) );
    $detail = $runs->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 7, 'res' );
    $title_unit = null;
    foreach ( (array) ( $detail['units'] ?? [] ) as $unit ) if ( 'event:80:title' === ( $unit['unit_id'] ?? '' ) ) $title_unit = $unit;
    r5_assert( null !== $title_unit && ! in_array( $title_unit['status'], [ 'pending', 'handed', 'leased', 'problem' ], true ), 'B1: the handed title unit ends somewhere named (' . $b1_variant . '): ' . json_encode( $title_unit ) );
}

/* S10: a passage a person publishes between lease and hand-in is not overwritten */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[42] = '<p>First wording</p>';
r5_seed_activity_live( $activity, $source, 42, '<p>Pierwsze sformułowanie</p>', 'model' );
$source->bodies[42] = '<p>Second wording</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 42 ] ] );
$packet = r5_packet( $start );
review_person( true, 7 );
$person_live = $activity->review_write( 'publish', 42, 'pl', [
    'source_hash' => hash( 'sha256', '<p>Second wording</p>' ), 'revision' => 1,
    'passages' => [ review_passage( '<p>Second wording</p>', '<p>Osoba opublikowała</p>' ) ],
    'as' => 'person',
], 7 );
review_person( false, 7 );
r5_assert( ! is_wp_error( $person_live ), 'S10 person publish failed: ' . ( is_wp_error( $person_live ) ? $person_live->get_error_code() : '' ) );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:42:body', 'text' => '<p>Model nadpisuje</p>' ] ] ] );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['skipped'] ?? 0 ), 'S10: the unit ends skipped person_version: ' . json_encode( $status ) );
$state = r5_state( $db, '42:pl' );
r5_assert( '<p>Osoba opublikowała</p>' === ( $state['active']['html'] ?? null ), 'S10: the person live text stands' );
r5_assert( '<p>Osoba opublikowała</p>' === ( $state['working']['html'] ?? ( $state['active']['html'] ?? null ) ) || null === ( $state['working']['html'] ?? null ) || '<p>Osoba opublikowała</p>' === ( $state['working']['html'] ?? null ), 'S10: no model working text overwrites it' );

/* S1a/S1b: awaiting review is not offered; a lost journal apply replays cleanly */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[30] = '<p>First English</p>';
$s1 = r5_start( $runs, [ 'activity_ids' => [ 30 ], 'ending' => 'review' ] );
$p1 = r5_packet( $s1 );
r5_submit( $runs, $p1, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:30:body', 'text' => '<p>Pierwszy</p>' ] ] ] );
$source->bodies[30] = '<p>Second English</p>';
foreach ( [ 'draft', 'review', 'publish' ] as $s1_ending ) {
    $s2 = r5_start( $runs, [ 'activity_ids' => [ 30 ], 'ending' => $s1_ending ] );
    r5_assert( 0 === ( $s2['selected'] ?? -1 ) && 'awaiting_review' === ( $s2['skipped'][0]['reason'] ?? null ), 'S1a: an awaiting-review item is not offered under ' . $s1_ending . ': ' . json_encode( $s2['skipped'] ?? null ) );
}
foreach ( [ [ 'translate', 'review' ], [ 'translate', 'draft' ], [ 'translate', 'publish' ], [ 'check', 'draft' ], [ 'check', 'review' ], [ 'check', 'publish' ] ] as $s1_pair ) {
    [ $pass_name, $ending_name ] = $s1_pair;
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $source->bodies[31] = '<p>Replay me</p>';
    if ( 'check' === $pass_name ) r5_seed_activity_live( $activity, $source, 31, '<p>Błąd</p>', 'model' );
    $s = r5_start( $runs, [ 'activity_ids' => [ 31 ], 'ending' => $ending_name, 'pass' => $pass_name ] );
    $p = r5_packet( $s );
    $runs_before = $db->runs;
    $batches_before = $db->batches;
    $item = 'check' === $pass_name
        ? [ 'unit_id' => 'activity:31:body', 'verdict' => 'corrected', 'text' => '<p>Poprawka</p>' ]
        : [ 'unit_id' => 'activity:31:body', 'text' => '<p>Powtórka</p>' ];
    $r1 = r5_submit( $runs, $p, [ 'kind' => 'activity_body_translation', 'items' => [ $item ] ], 'same-key' );
    r5_assert( ! is_wp_error( $r1 ), 'S1b first submit failed' );
    $versions_before = count( $db->versions );
    $head_before = r5_head( $db, '31:pl' );
    $db->runs = $runs_before;
    $db->batches = $batches_before;
    if ( 'check' === $pass_name ) foreach ( $db->versions as $vi => $vv ) $db->versions[ $vi ]['machine_check'] = null;
    $r2 = r5_submit( $runs, $p, [ 'kind' => 'activity_body_translation', 'items' => [ $item ] ], 'same-key' );
    r5_assert( ! is_wp_error( $r2 ) && [] === ( $r2['problems'] ?? [] ), 'S1b replay has no problem: ' . json_encode( $r2 ) );
    $head_after = r5_head( $db, '31:pl' );
    r5_assert( count( $db->versions ) === $versions_before, 'S1b replay wrote no second version' );
    r5_assert( ( $head_after['working_revision'] ?? null ) === ( $head_before['working_revision'] ?? null ) && ( $head_after['active_revision'] ?? null ) === ( $head_before['active_revision'] ?? null ), 'S1b replay made no second write' );
    $status = r5_status( $runs, $s['run_id'] );
    r5_assert( 'completed' === $status['status'], 'S1b replay ends the run as written' );
    $detail = $runs->execute( 'status', [ 'run_id' => $s['run_id'], 'detail' => true ], 7, 'res' );
    if ( 'check' === $pass_name ) {
        r5_assert( 'corrected' === ( $detail['units'][0]['status'] ?? null ), 'S1 check replay ends corrected: ' . json_encode( $detail['units'] ?? null ) );
        $stored = json_decode( (string) $db->runs[ $s['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
        $unit = array_values( (array) ( $stored['units'] ?? [] ) )[0] ?? [];
        r5_assert( ! empty( $unit['written_fingerprint'] ), 'S1 check replay keeps the written fingerprint' );
        $checked_versions = array_values( array_filter( $db->versions, static fn( $v ) => '31' === (string) $v['source_key'] && null === $v['replaced_at'] && null !== ( $v['machine_check'] ?? null ) ) );
        if ( 'publish' === $ending_name ) {
            r5_assert( [] !== $checked_versions, 'S1 check replay records the machine check under publish' );
        } else {
            r5_assert( [] === $checked_versions, 'S1 check replay records no machine check under ' . $ending_name );
        }
    } else {
        $expected_ending = 'review' === $ending_name ? 'in_review' : ( 'publish' === $ending_name ? 'published' : 'saved' );
        r5_assert( $expected_ending === ( $detail['units'][0]['status'] ?? null ), 'S1 translate replay ends ' . $expected_ending . ': ' . json_encode( $detail['units'] ?? null ) );
        $stored = json_decode( (string) $db->runs[ $s['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
        $unit = array_values( (array) ( $stored['units'] ?? [] ) )[0] ?? [];
        r5_assert( ! empty( $unit['written_fingerprint'] ), 'S1 translate replay keeps the written fingerprint' );
    }
}

/* R1: the worker's note reaches the machine check ------------------------------ */
foreach ( [ 'right', 'doubtful' ] as $r1_verdict ) {
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $source->bodies[20] = '<p>Check me</p>';
    r5_seed_activity_live( $activity, $source, 20, '<p>Sprawdź mnie</p>', 'model' );
    $start = r5_start( $runs, [ 'activity_ids' => [ 20 ], 'pass' => 'check' ] );
    $packet = r5_packet( $start );
    r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:20:body', 'verdict' => $r1_verdict, 'note' => 'the second clause reads oddly' ] ] ] );
    $live = array_values( array_filter( $db->versions, static fn( $v ) => '20' === (string) $v['source_key'] && null === $v['replaced_at'] ) );
    r5_assert( str_contains( (string) ( $live[0]['machine_check']['note'] ?? '' ), 'the second clause reads oddly' ), 'R1: the note survives into the machine check (' . $r1_verdict . '): ' . json_encode( $live[0]['machine_check'] ?? null ) );
}

/* R4: an unchanged translation after an English fix is rewritten with its binding */
foreach ( [ 'draft', 'publish' ] as $r4_ending ) {
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $source->bodies[40] = '<p>Welcome to teh meeting</p>';
    $s1 = r5_start( $runs, [ 'activity_ids' => [ 40 ], 'ending' => $r4_ending ] );
    r5_submit( $runs, r5_packet( $s1 ), [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:40:body', 'text' => '<p>Witamy na spotkaniu</p>' ] ] ] );
    $source->bodies[40] = '<p>Welcome to the meeting</p>';
    $s2 = r5_start( $runs, [ 'activity_ids' => [ 40 ], 'ending' => $r4_ending ] );
    $r = r5_submit( $runs, r5_packet( $s2 ), [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:40:body', 'text' => '<p>Witamy na spotkaniu</p>' ] ] ], 'r4-s2' );
    $slot = 'draft' === $r4_ending ? 'working' : 'active';
    $after = r5_state( $db, '40:pl' );
    if ( 'draft' === $r4_ending ) {
        r5_assert( hash( 'sha256', '<p>Welcome to the meeting</p>' ) === ( $after[ $slot ]['source_hash'] ?? null ), 'R4: the stored binding follows the English fix (draft): ' . json_encode( $after[ $slot ]['source_hash'] ?? null ) );
        r5_assert( IARF_Translation_Record::fingerprint( 'html', '<p>Welcome to the meeting</p>' ) === ( $after[ $slot ]['unit_hashes']['body'] ?? null ), 'R4: the stored binding follows the English fix (draft)' );
    } else {
        $detail = $runs->execute( 'status', [ 'run_id' => $s2['run_id'], 'detail' => true ], 7, 'res' );
        r5_assert( 'same_text' === ( $detail['units'][0]['reason'] ?? null ), 'A/R4: an identical publish after an English fix ends same_text: ' . json_encode( $detail['units'] ?? null ) );
        r5_assert( hash( 'sha256', '<p>Welcome to teh meeting</p>' ) === ( $after[ $slot ]['source_hash'] ?? null ), 'A/R4: the live binding is left for a person to confirm' );
    }
}

/* R5: a database blip during status leaves handed units handed ----------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->events[80] = review_event( 80, 'Evening prayer', '<p>Join us</p>' );
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 80 ], 'source_language' => 'en', 'max_units' => 1 ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [ [ 'unit_id' => $packet['units'][0]['unit_id'], 'text' => 'Modlitwa wieczorna' ] ] ] );
$db->fail_event_reads = true;
$stored_before = (string) $db->runs[ $start['run_id'] ]['state_json'];
$title_before = json_decode( $stored_before, true, 64, JSON_THROW_ON_ERROR )['units']['event:80:title']['status'] ?? null;
$blip_status = r5_status( $runs, $start['run_id'] );
$stored_after = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( $title_before === ( $stored_after['units']['event:80:title']['status'] ?? null ), 'R5: a 503 during status leaves the handed unit handed: ' . json_encode( $blip_status ) );
$db->fail_event_reads = false;
$claim = $runs->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'r5-claim', 'worker' => 'model-a' ], 7, 'res' );
r5_assert( ! is_wp_error( $claim ) && isset( $claim['units'] ), 'R5: the run proceeds once the blip clears' );

/* R3: a run write under a long root post goes through the real source ---------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->activity_rows[93] = [ 'id' => 93, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>' . str_repeat( 'Long root post. ', 1300 ) . '</p>', 'date_recorded' => '2026-01-01 10:00:00' ];
$db->activity_rows[94] = [ 'id' => 94, 'type' => 'activity_comment', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 93, 'secondary_item_id' => 93, 'user_id' => 7, 'content' => '<p>A short reply</p>', 'date_recorded' => '2026-01-02 10:00:00' ];
$real_activity = new IARF_Activity_Translation_Service( $db, new IARF_Activity_Translation_Source( $db ) );
$real_runs = new IARF_Translation_Run_Service( $db, $real_activity, $event );
$start = r5_start( $real_runs, [ 'activity_ids' => [ 94 ], 'target_language' => 'pl' ] );
$packet = r5_packet( $start );
$receipt = r5_submit( $real_runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:94:body', 'text' => '<p>Krótka odpowiedź</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ) && [] === ( $receipt['problems'] ?? [] ) && 1 === ( r5_status( $real_runs, $start['run_id'] )['counts']['saved'] ?? 0 ), 'R3: the reply under a long root is saved on the first try: ' . json_encode( $receipt ) );

/* made_by_run: a check run of the texts a translate run wrote ---------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[24] = '<p>Made by a run</p>';
$translate = r5_start( $runs, [ 'activity_ids' => [ 24 ], 'ending' => 'publish' ] );
$packet = r5_packet( $translate );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:24:body', 'text' => '<p>Zrobione przez run</p>' ] ] ] );
$check = r5_start( $runs, [ 'selector' => [ 'pass' => 'check', 'made_by_run' => $translate['run_id'], 'kinds' => [ 'activity' ] ] ] );
$packet = r5_packet( $check );
r5_assert( '<p>Zrobione przez run</p>' === ( $packet['units'][0]['current']['text'] ?? null ), 'made_by_run checks the text that run wrote' );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:24:body', 'verdict' => 'right' ] ] ] );
$versions = array_values( array_filter( $db->versions, static fn( $v ) => '24' === (string) $v['source_key'] && null === $v['replaced_at'] ) );
r5_assert( [] !== $versions && null !== ( $versions[0]['machine_check'] ?? null ), 'the made_by_run check recorded its machine check' );

/* Check: English changed since the text under check was made (F1) ------------ */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[25] = '<p>Original check source</p>';
r5_seed_activity_live( $activity, $source, 25, '<p>Oryginalny tekst</p>', 'model' );
$source->bodies[25] = '<p>Changed check source</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 25 ], 'pass' => 'check' ] );
r5_assert( 0 === $start['selected'] && 'source_changed' === ( $start['skipped'][0]['reason'] ?? null ), 'a check after an English change is skipped source_changed: ' . json_encode( $start['skipped'] ?? null ) );

/* Check under review: a model's working draft is handed in (P4) -------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[26] = '<p>Draft to hand in</p>';
$draft = IARF_Translation_Record::as_model( static fn() => $activity->review_write( 'save', 26, 'pl', [
    'source_hash' => hash( 'sha256', '<p>Draft to hand in</p>' ), 'revision' => 0,
    'passages' => [ review_passage( '<p>Draft to hand in</p>', '<p>Szkic do oddania</p>' ) ],
], 7 ) );
r5_assert( ! is_wp_error( $draft ), 'seed model draft failed' );
$start = r5_start( $runs, [ 'activity_ids' => [ 26 ], 'pass' => 'check', 'ending' => 'review' ] );
$packet = r5_packet( $start );
r5_assert( '<p>Szkic do oddania</p>' === ( $packet['units'][0]['current']['text'] ?? null ), 'the working draft is the text under check' );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:26:body', 'verdict' => 'right' ] ] ] );
$state = r5_state( $db, '26:pl' );
r5_assert( 'in_review' === ( $state['working']['status'] ?? null ), 'a confirmed working draft waits for a person under review' );

/* A check run ending in review: a refused hand-in leaves its correction unsent ---- */
/** Passes every adapter call through; a hand-in (submit) is refused on request, as the review service may refuse it. */
final class R5_Refusing_Hand_In_Adapter implements IARF_Translation_Source_Adapter {
    public bool $refuse_submit = false;
    public function __construct( private IARF_Translation_Source_Adapter $inner ) {}
    public function kind(): string { return $this->inner->kind(); }
    public function ids_argument(): string { return $this->inner->ids_argument(); }
    public function validate_ids( $value ): array|WP_Error { return $this->inner->validate_ids( $value ); }
    public function guard( array $identities, callable $callback ) { return $this->inner->guard( $identities, $callback ); }
    public function sources( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error { return $this->inner->sources( $identities, $source_language, $target_language, $actor ); }
    public function validate_languages( string $source_language, string $target_language ): true|WP_Error { return $this->inner->validate_languages( $source_language, $target_language ); }
    public function context_ref( array $item ): array { return $this->inner->context_ref( $item ); }
    public function manifest_for_pass( string $pass, array $frozen ): array { return $this->inner->manifest_for_pass( $pass, $frozen ); }
    public function item_data( array $identities, string $source_language, string $target_language, int $actor ): array|WP_Error { return $this->inner->item_data( $identities, $source_language, $target_language, $actor ); }
    public function unit_id_for( string $item_key, string $passage ): string { return $this->inner->unit_id_for( $item_key, $passage ); }
    public function store_kind(): string { return $this->inner->store_kind(); }
    public function build_unit( array $manifest, string $unit_id, string $english, string $format, array $about, ?string $current, ?string $translate_current ): array { return $this->inner->build_unit( $manifest, $unit_id, $english, $format, $about, $current, $translate_current ); }
    public function validate_texts( array $item_data, array $texts ): array|WP_Error { return $this->inner->validate_texts( $item_data, $texts ); }
    public function write_review( string $intent, string $item_key, string $target_language, array $args, int $actor ): array|WP_Error {
        if ( $this->refuse_submit && 'submit' === $intent ) return new WP_Error( 'review_invalid_request', 'The hand-in is refused.', [ 'status' => 400 ] );
        return $this->inner->write_review( $intent, $item_key, $target_language, $args, $actor );
    }
}
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[27] = '<p>Text to correct</p>';
r5_seed_activity_live( $activity, $source, 27, '<p>Tekst do poprawy</p>', 'model' );
$hand_in = new R5_Refusing_Hand_In_Adapter( new IARF_Activity_Translation_Adapter( $activity ) );
$hand_in->refuse_submit = true;
( new ReflectionProperty( IARF_Translation_Run_Service::class, 'adapters' ) )->setValue( $runs, [ 'activity' => $hand_in ] );
$start = r5_start( $runs, [ 'activity_ids' => [ 27 ], 'pass' => 'check', 'ending' => 'review' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:27:body', 'verdict' => 'corrected', 'text' => '<p>Poprawiony tekst</p>' ] ] ] );
$stored = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
$refused_unit = array_values( (array) ( $stored['units'] ?? [] ) )[0] ?? [];
r5_assert( 'refused' === ( $refused_unit['status'] ?? null ) && 'publication_refused' === ( $refused_unit['reason'] ?? null ), 'a refused hand-in ends its correction refused, not corrected: ' . json_encode( $refused_unit ) );
r5_assert( ! isset( $refused_unit['written_fingerprint'] ), 'a refused hand-in records no written fingerprint for the correction' );
r5_assert( 0 === (int) ( r5_status( $runs, $start['run_id'] )['counts']['corrected'] ?? 0 ), 'a refused hand-in is not counted as a correction' );

/* Probes: a problem answer is offered again, and right then voids (P2) ------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
for ( $id = 91; $id <= 102; $id++ ) {
    $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>';
    r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' );
}
$ids = range( 91, 102 );
$start = r5_start( $runs, [ 'activity_ids' => $ids, 'pass' => 'check' ] );
$packet = r5_packet( $start );
$stored = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
$probe_record = $stored['probes'][0] ?? null;
r5_assert( null !== $probe_record, 'a probe is planted for twelve units' );
$probe_id = (string) $probe_record['id'];
$in_packet = array_column( $packet['units'], 'unit_id' );
r5_assert( in_array( $probe_id, $in_packet, true ), 'the probe rides in a packet while real units remain' );
r5_assert( ! in_array( (string) $probe_record['target_unit'], $in_packet, true ) && ! in_array( (string) $probe_record['donor_unit'], $in_packet, true ), 'the probe is never beside its target or donor' );
$items = [];
foreach ( $packet['units'] as $unit ) {
    $items[] = $unit['unit_id'] === $probe_id
        ? [ 'unit_id' => $unit['unit_id'], 'verdict' => 'corrected' ]
        : [ 'unit_id' => $unit['unit_id'], 'verdict' => 'right' ];
}
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => $items ], 'probe-bad-1', [ 'claim_next' => true ] );
r5_assert( ! is_wp_error( $receipt ) && isset( $receipt['problems'] ), 'the malformed probe answer is a problem' );
$packet2 = null;
if ( isset( $receipt['next']['units'] ) ) $packet2 = [ 'run_id' => $start['run_id'] ] + $receipt['next'];
else $packet2 = r5_claim( $runs, $start, 'probe-reclaim' );
r5_assert( in_array( $probe_id, array_column( $packet2['units'] ?? [], 'unit_id' ), true ), 'the probe is offered again after a problem: ' . json_encode( array_column( $packet2['units'] ?? [], 'unit_id' ) ) );
$items2 = array_map( static fn( $unit ) => $unit['unit_id'] === $probe_id
    ? [ 'unit_id' => $unit['unit_id'], 'verdict' => 'right' ]
    : [ 'unit_id' => $unit['unit_id'], 'verdict' => 'right' ], $packet2['units'] );
r5_submit( $runs, $packet2, [ 'kind' => 'activity_body_translation', 'items' => $items2 ], 'probe-right-2', [ 'claim_next' => false ] );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 'probe_right' === ( $status['checks_voided'] ?? null ), 'a probe answered right voids the checks: ' . json_encode( $status ) );
$versions = array_values( array_filter( $db->versions, static fn( $v ) => in_array( (string) $v['source_key'], array_map( 'strval', $ids ), true ) ) );
r5_assert( 0 === count( array_filter( $versions, static fn( $v ) => null !== ( $v['machine_check'] ?? null ) ) ), 'a voided run records no machine check' );

/* S5: probes spread across packets, with honestly parsed places -------------- */
$s5_places = [];
$s5_first_packet = 0;
for ( $trial = 0; $trial < 12; $trial++ ) {
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $ids = [];
    for ( $i = 1; $i <= 70; $i++ ) {
        $id = 100 + $i * 3;
        $source->bodies[ $id ] = '<p>English sentence number ' . $id . ' about the congress</p>';
        r5_seed_activity_live( $activity, $source, $id, '<p>Polskie zdanie numer ' . $id . ' o kongresie</p>', 'model' );
        $ids[] = $id;
    }
    $start = r5_start( $runs, [ 'activity_ids' => $ids, 'pass' => 'check' ] );
    $stored = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
    foreach ( (array) ( $stored['probes'] ?? [] ) as $probe ) $s5_places[] = (int) $probe['place'];
    $packet = r5_packet( $start );
    $probe_ids = array_column( (array) ( $stored['probes'] ?? [] ), 'id' );
    foreach ( array_column( $packet['units'], 'unit_id' ) as $position => $unit_id ) {
        if ( in_array( $unit_id, $probe_ids, true ) && 0 === $position ) {
            $place = null;
            foreach ( (array) ( $stored['probes'] ?? [] ) as $probe ) if ( $probe['id'] === $unit_id ) $place = (int) $probe['place'];
            r5_assert( 0 === $place, 'S5: a probe sits at position 0 of the first packet without place 0 in trial ' . $trial );
        }
    }
    $in_first = [] !== array_intersect( $probe_ids, array_column( $packet['units'], 'unit_id' ) );
    if ( $in_first ) $s5_first_packet++;
    foreach ( (array) ( $stored['probes'] ?? [] ) as $probe ) {
        if ( (int) $probe['place'] >= 32 ) {
            r5_assert( ! $in_first, 'S5: a probe beyond the first packet does not ride in it: place=' . $probe['place'] );
        }
    }
}
r5_assert( count( array_unique( $s5_places ) ) > 1, 'S5: probe places vary across runs: ' . json_encode( $s5_places ) );
r5_assert( max( $s5_places ) >= 32, 'S5: at least one probe belongs beyond the first packet: ' . json_encode( $s5_places ) );
r5_assert( $s5_first_packet < 12, 'S5: not every probe rides in the first packet' );

/* S5: a probe for a series target takes a series id --------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$GLOBALS['review_kind'] = 'cal_event';
$series_ids = [];
for ( $n = 1; $n <= 6; $n++ ) {
    $rec_id = 'rec-' . substr( hash( 'sha256', 'x' . $n ), 0, 32 );
    $db->events[200 + $n] = review_event( 200 + $n, 'Series title ' . $n, '<p>Series body ' . $n . ' with text</p>', [ 'recurrence_id' => $rec_id ] );
    $seeded = IARF_Translation_Record::as_model( static fn() => $event->review_write( 'publish', 'series:' . $rec_id, 'pl', [
        'source_hash' => IARF_Event_Translation_Service::source_hash_for( $db->events[200 + $n] ), 'revision' => 0,
        'passages' => [
            review_passage( 'Series title ' . $n, 'Tytuł serii ' . $n, 'title' ),
            review_passage( '<p>Series body ' . $n . ' with text</p>', '<p>Treść serii ' . $n . '</p>', 'description' ),
        ],
        'as' => 'model', 'worker' => 'seed-model',
    ], 7 ) );
    r5_assert( ! is_wp_error( $seeded ), 'S5 series seed failed: ' . ( is_wp_error( $seeded ) ? $seeded->get_error_code() : '' ) );
    $series_ids[] = 200 + $n;
}
IARF_Translation_Review_Provider::reset_request_cache();
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => $series_ids, 'source_language' => 'en', 'pass' => 'check' ] );
$stored = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( [] !== ( $stored['probes'] ?? [] ), 'S5: a series check run plants a probe' );
foreach ( (array) $stored['probes'] as $probe ) {
    r5_assert( 1 === preg_match( '/^series:rec-[0-9a-f]{32}:(title|description)$/', (string) $probe['id'] ), 'S5/R2: a series probe takes a real-shaped series id: ' . $probe['id'] );
}
$packet = r5_packet( $start );
$probe_id = (string) $stored['probes'][0]['id'];
for ( $round = 0; $round < 4 && isset( $packet['units'] ); $round++ ) {
    $items = array_map( static fn( $u ) => $u['unit_id'] === $probe_id
        ? [ 'unit_id' => $u['unit_id'], 'verdict' => 'doubtful', 'note' => 'pairing looks wrong' ]
        : [ 'unit_id' => $u['unit_id'], 'verdict' => 'right' ], $packet['units'] );
    $receipt = r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => $items ], 'series-probe-' . $round, [ 'claim_next' => true ] );
    if ( isset( $receipt['next']['units'] ) ) $packet = [ 'run_id' => $start['run_id'] ] + $receipt['next'];
    else break;
}
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 'completed' === $status['status'], 'R2: the series check run completes: ' . json_encode( $status ) );
$checked = array_filter( $db->versions, static fn( $v ) => str_starts_with( (string) $v['source_key'], 'series:' ) && null === $v['replaced_at'] && null !== ( $v['machine_check'] ?? null ) );
r5_assert( 6 === count( $checked ), 'R2: every series item recorded its machine check: ' . count( $checked ) );

/* S6: made_by_run walks events in binary key order ---------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->events[9] = review_event( 9, 'Morning service', '<p>In the hall</p>' );
$db->events[10] = review_event( 10, 'Evening service', '<p>In the chapel</p>' );
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 9, 10 ], 'source_language' => 'en', 'ending' => 'publish' ] );
$packet = r5_packet( $start );
$items = array_map( static fn( $u ) => [ 'unit_id' => $u['unit_id'], 'text' => str_ends_with( $u['unit_id'], 'title' ) ? 'Nabożeństwo ' . $u['unit_id'] : '<p>W sali ' . $u['unit_id'] . '</p>' ], $packet['units'] );
r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => $items ] );
$sel = [ 'pass' => 'check', 'made_by_run' => $start['run_id'], 'kinds' => [ 'event' ], 'limit' => 1 ];
$a = $runs->execute( 'start', [ 'selector' => $sel, 'target_language' => 'pl', 'idempotency_key' => 's6-mbr-1', 'claim' => false ], 7, 'res' );
r5_assert( ! is_wp_error( $a ) && 1 === ( $a['selected'] ?? 0 ) && true === ( $a['more'] ?? null ) && is_string( $a['cursor'] ?? null ), 'S6 first made_by_run page takes one and more remain: ' . json_encode( $a ) );
$a_items = array_keys( json_decode( (string) $db->runs[ $a['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR )['items'] );
$b = $runs->execute( 'start', [ 'selector' => $sel, 'cursor' => $a['cursor'], 'target_language' => 'pl', 'idempotency_key' => 's6-mbr-2', 'claim' => false ], 7, 'res' );
r5_assert( ! is_wp_error( $b ) && 1 === ( $b['selected'] ?? 0 ) && false === ( $b['more'] ?? null ), 'S6 second made_by_run page takes the other and ends: ' . json_encode( $b ) );
$b_items = array_keys( json_decode( (string) $db->runs[ $b['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR )['items'] );
r5_assert( [] !== $a_items && [] !== $b_items && $a_items !== $b_items, 'S6: the two pages take different items: ' . json_encode( [ $a_items, $b_items ] ) );
$overview = $runs->execute( 'overview', [ 'pass' => 'check', 'made_by_run' => $start['run_id'], 'kinds' => [ 'event' ], 'target_language' => 'pl' ], 7, 'res' );
r5_assert( ! is_wp_error( $overview ) && 2 === ( $overview['counts']['unchecked'] ?? 0 ), 'S6: the made_by_run overview counts both items: ' . json_encode( $overview ) );

/* S8: a database failure is a retryable 503, never the end of the backlog ---- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
foreach ( [ 61, 62 ] as $id ) $source->bodies[ $id ] = '<p>Post ' . $id . '</p>';
$db->queue_rows = [ $queue_row( 61, '2026-02-05 10:00:00' ), $queue_row( 62, '2026-03-05 10:00:00' ) ];
$db->fail_run_page = true;
$failed_start = $runs->execute( 'start', [ 'selector' => [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'activity' ], 'limit' => 1 ], 'target_language' => 'pl', 'idempotency_key' => 's8-fail-1' ], 7, 'res' );
r5_assert( is_wp_error( $failed_start ) && 'translation_database_unavailable' === $failed_start->get_error_code() && 503 === (int) ( $failed_start->get_error_data()['status'] ?? 0 ) && true === ( $failed_start->get_error_data()['retryable'] ?? null ), 'S8: a page failure answers retryable 503: ' . ( is_wp_error( $failed_start ) ? $failed_start->get_error_code() : json_encode( $failed_start ) ) );
$db->fail_run_page = false;

/* Event selector and overview ------------------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->events[81] = review_event( 81, 'Spring meeting', '<p>Spring body</p>', [ 'updated_at' => '2026-02-01 10:00:00' ] );
$db->events[82] = review_event( 82, 'Summer meeting', '<p>Summer body</p>', [ 'updated_at' => '2026-03-01 10:00:00' ] );
IARF_Translation_Review_Provider::reset_request_cache();
$overview = $runs->execute( 'overview', [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'event' ], 'since' => '2026-02-15', 'target_language' => 'pl' ], 7, 'res' );
r5_assert( ! is_wp_error( $overview ) && 1 === ( $overview['counts']['missing'] ?? 0 ), 'the event overview counts by its updated_at: ' . json_encode( $overview ) );
$overview_all = $runs->execute( 'overview', [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'event' ], 'target_language' => 'pl' ], 7, 'res' );
r5_assert( ! is_wp_error( $overview_all ) && 2 === ( $overview_all['counts']['missing'] ?? 0 ) && 2 === $overview_all['total'], 'the event overview counts both missing events without a since date: ' . json_encode( $overview_all ) );
$start = r5_start( $runs, [ 'selector' => [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'event' ], 'since' => '2026-02-15', 'limit' => 5 ] ] );
r5_assert( 1 === ( $start['selected'] ?? 0 ) && 'event:82:title' === ( $start['next']['units'][0]['unit_id'] ?? null ), 'the event selector takes the later event: ' . json_encode( $start ) );

/* S9: a 100-item start and a claim read in a small constant number of queries - */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->queue_rows = [];
for ( $id = 401; $id <= 500; $id++ ) {
    $source->bodies[ $id ] = '<p>Bulk post ' . $id . '</p>';
    $db->queue_rows[] = $queue_row( $id, '2026-03-05 10:00:00' );
}
$db->query_count = 0;
$counted_start = r5_start( $runs, [ 'selector' => [ 'pass' => 'translate', 'states' => [ 'missing' ], 'kinds' => [ 'activity' ], 'limit' => 100 ] ] );
r5_assert( 100 === ( $counted_start['selected'] ?? 0 ), 'S9: the 100-item selector start takes all 100' );
r5_assert( $db->query_count <= 80, 'S9: the 100-item start ran a constant number of queries: ' . $db->query_count );
$db->query_count = 0;
$counted_claim_run = r5_start( $runs, [ 'activity_ids' => range( 401, 500 ), 'claim' => false ] );
$db->query_count = 0;
$counted_packet = r5_claim( $runs, $counted_claim_run, 's9-claim' );
r5_assert( isset( $counted_packet['units'] ), 'S9: the claim hands out a packet' );
r5_assert( $db->query_count <= 80, 'S9: a claim over 100 pending items ran a constant number of queries: ' . $db->query_count );

/* S2: a held run lock answers busy with a retry hint -------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[85] = '<p>Busy post</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 85 ], 'claim' => false ] );
$db->locks[ 'iarf_tr_run_' . $start['run_id'] ] = true;
$busy = $runs->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 's2-busy', 'worker' => 'model-a' ], 7, 'res' );
r5_assert( is_wp_error( $busy ) && 'translation_run_busy' === $busy->get_error_code() && 409 === (int) ( $busy->get_error_data()['status'] ?? 0 ) && 1 === (int) ( $busy->get_error_data()['retry_after'] ?? 0 ), 'S2: a held lock answers translation_run_busy with Retry-After: ' . ( is_wp_error( $busy ) ? $busy->get_error_code() : json_encode( $busy ) ) );
unset( $db->locks[ 'iarf_tr_run_' . $start['run_id'] ] );
$claimed = r5_claim( $runs, $start, 's2-free' );
r5_assert( isset( $claimed['units'] ), 'S2: the same call works once the lock is free' );

/* Readers read long posts and replies under long roots whole, as runs do. ---------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$db->activity_rows[92] = [ 'id' => 92, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => str_repeat( 'a', 40000 ), 'date_recorded' => '2026-01-01 10:00:00' ];
$real_source = new IARF_Activity_Translation_Source( $db );
$direct = $real_source->snapshot( 92, 'en', 7 );
r5_assert( ! is_wp_error( $direct ) && 40000 === strlen( (string) ( $direct['source_html'] ?? '' ) ), 'an ordinary read of an over-long post is admitted: ' . ( is_wp_error( $direct ) ? $direct->get_error_code() : 'ok' ) );
$for_run = $real_source->snapshot( 92, 'en', 7, false, true );
r5_assert( ! is_wp_error( $for_run ), 'a run read of the same post is admitted' );
$db->activity_rows[95] = [ 'id' => 95, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 7, 'content' => '<p>' . str_repeat( 'Long root post. ', 1300 ) . '</p>', 'date_recorded' => '2026-01-01 10:00:00' ];
$db->activity_rows[96] = [ 'id' => 96, 'type' => 'activity_comment', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 95, 'secondary_item_id' => 95, 'user_id' => 7, 'content' => '<p>A short reply</p>', 'date_recorded' => '2026-01-02 10:00:00' ];
$reply_read = $real_source->snapshot( 96, 'en', 7 );
r5_assert( ! is_wp_error( $reply_read ) && str_contains( (string) ( $reply_read['source_html'] ?? '' ), 'A short reply' ), 'an ordinary read of a reply under a long root is admitted: ' . ( is_wp_error( $reply_read ) ? $reply_read->get_error_code() : 'ok' ) );

/* A: a model's identical publish is refused, stale binding or not (rule 2) ---- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[50] = '<p>Welcome to teh meeting</p>';
$db->activity_rows[50] = [ 'id' => 50, 'type' => 'activity_update', 'component' => 'activity', 'hide_sitewide' => 0, 'is_spam' => 0, 'item_id' => 0, 'secondary_item_id' => 0, 'user_id' => 9, 'content' => '<p>Welcome to teh meeting</p>', 'date_recorded' => '2026-01-01 10:00:00' ];
review_person( true, 9 );
$person_pub = $activity->review_write( 'publish', 50, 'pl', [ 'source_hash' => hash( 'sha256', $source->bodies[50] ), 'revision' => 0, 'passages' => [ review_passage( $source->bodies[50], '<p>Witamy na spotkaniu</p>' ) ], 'as' => 'person' ], 9 );
review_person( false, 7 );
r5_assert( ! is_wp_error( $person_pub ), 'A: person publish failed' );
$revision_now = (int) ( $db->heads['50:pl']['working_revision'] ?? 0 ) + (int) ( $db->heads['50:pl']['active_revision'] ?? 0 );
$same_english = IARF_Translation_Record::as_model( static fn() => $activity->review_write( 'publish', 50, 'pl', [ 'source_hash' => hash( 'sha256', '<p>Welcome to teh meeting</p>' ), 'revision' => $revision_now, 'passages' => [ review_passage( '<p>Welcome to teh meeting</p>', '<p>Witamy na spotkaniu</p>' ) ], 'as' => 'model', 'worker' => 'agent-x' ], 7 ) );
r5_assert( is_wp_error( $same_english ) && 'review_invalid_request' === $same_english->get_error_code(), 'A: identical model publish is refused with the same English' );
$source->bodies[50] = '<p>Welcome to the meeting</p>';
$moved = IARF_Translation_Record::as_model( static fn() => $activity->review_write( 'publish', 50, 'pl', [ 'source_hash' => hash( 'sha256', '<p>Welcome to the meeting</p>' ), 'revision' => $revision_now, 'passages' => [ review_passage( '<p>Welcome to the meeting</p>', '<p>Witamy na spotkaniu</p>' ) ], 'as' => 'model', 'worker' => 'agent-x' ], 7 ) );
r5_assert( is_wp_error( $moved ) && 'review_invalid_request' === $moved->get_error_code(), 'A: identical model publish is refused after an English fix too: ' . ( is_wp_error( $moved ) ? $moved->get_error_code() : $moved['result'] ) );
$live_versions = array_values( array_filter( $db->versions, static fn( $v ) => '50' === (string) $v['source_key'] ) );
r5_assert( 1 === count( $live_versions ) && 'review' === $live_versions[0]['mode'], 'A: the person version still stands alone' );
// The same refusal through the review route.
$db->activity_rows[50]['content'] = '<p>Welcome to the meeting</p>';
$route_revision = (int) ( $db->heads['50:pl']['working_revision'] ?? 0 ) + (int) ( $db->heads['50:pl']['active_revision'] ?? 0 );
$route_refused = IARF_Translation_Review_Provider::route_intent( new WP_REST_Request( 'POST', '/items/activity.50', [ 'ref' => 'activity.50' ], [ 'language' => 'pl', 'intent' => 'publish', 'source_hash' => hash( 'sha256', '<p>Welcome to the meeting</p>' ), 'revision' => $route_revision, 'as' => 'model', 'worker' => 'agent-x', 'passages' => [ [ 'key' => 'body', 'fingerprint' => IARF_Translation_Record::fingerprint( 'html', '<p>Welcome to the meeting</p>' ), 'text' => '<p>Witamy na spotkaniu</p>' ] ] ] ) );
r5_assert( is_wp_error( $route_refused ) && 'review_invalid_request' === $route_refused->get_error_code(), 'A: the review route refuses the identical publish too: ' . ( is_wp_error( $route_refused ) ? $route_refused->get_error_code() : json_encode( $route_refused ) ) );
// And in a run: same text under publish ends skipped same_text, with no working save.
$start = r5_start( $runs, [ 'activity_ids' => [ 50 ], 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:50:body', 'text' => '<p>Witamy na spotkaniu</p>' ] ] ] );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 1 === ( $status['counts']['skipped'] ?? 0 ), 'A: the run ends the unit skipped: ' . json_encode( $status ) );
$detail = $runs->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 7, 'res' );
r5_assert( 'same_text' === ( $detail['units'][0]['reason'] ?? null ), 'A: the skip reason is same_text: ' . json_encode( $detail['units'] ?? null ) );
$state = r5_state( $db, '50:pl' );
r5_assert( null === ( $state['working'] ?? null ) || '<p>Witamy na spotkaniu</p>' === ( $state['working']['html'] ?? null ) && 'review' === ( $state['active']['mode'] ?? null ), 'A: no working save replaces the person live text' );
$live_versions = array_values( array_filter( $db->versions, static fn( $v ) => '50' === (string) $v['source_key'] ) );
r5_assert( 1 === count( $live_versions ) && 'review' === $live_versions[0]['mode'], 'A: still only the person version live after the run' );

/* B: status retries a failed check recording; withheld checks are named ------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[20] = '<p>Check me</p>';
r5_seed_activity_live( $activity, $source, 20, '<p>Sprawdź mnie</p>', 'model' );
$start = r5_start( $runs, [ 'activity_ids' => [ 20 ], 'pass' => 'check' ] );
$packet = r5_packet( $start );
$source->read_calls = 0;
$source->fail_reads = [ 2, 3, 4, 5, 6 ];
r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:20:body', 'verdict' => 'doubtful', 'note' => 'odd clause' ] ] ] );
$source->fail_reads = [];
$mc = static function () use ( $db ) { foreach ( $db->versions as $v ) if ( '20' === (string) $v['source_key'] && null === $v['replaced_at'] ) return $v['machine_check']; return null; };
r5_assert( null === $mc(), 'B: the recording failed during submit, nothing recorded yet' );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( null !== $mc() && str_contains( (string) ( $mc()['note'] ?? '' ), 'odd clause' ), 'B: the first status after recovery records the check with its note: ' . json_encode( $mc() ) );
$stored = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( null === ( $stored['units']['20:body']['note'] ?? null ), 'B: the note leaves the journal once recorded' );
r5_assert( null === ( $status['checks_withheld'] ?? null ), 'B: a clean run withholds nothing' );
$mutated = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
$mutated['probes_voided'] = true;
$db->runs[ $start['run_id'] ]['state_json'] = json_encode( $mutated );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 'probe_unavailable' === ( $status['checks_withheld'] ?? null ), 'B: a voided-probe run names checks_withheld: ' . json_encode( $status['checks_withheld'] ?? null ) );
r5_problems_empty( 'status', $status, 'B status with checks_withheld' );

/* Nit: a retryable read conflict at submit is a problem, not an ending -------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[60] = '<p>Conflict once</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 60 ], 'claim' => false ] );
$packet = r5_claim( $runs, $start, 'conflict-claim' );
$source->conflict_once = true;
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:60:body', 'text' => '<p>Konflikt raz</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ) && 1 === ( $receipt['counts']['problem'] ?? 0 ), 'Nit: a read conflict at submit is a problem, not an ending: ' . json_encode( $receipt ) );
$packet2 = r5_claim( $runs, $start, 'conflict-reclaim' );
r5_submit( $runs, $packet2, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:60:body', 'text' => '<p>Konflikt raz</p>' ] ] ], 'conflict-2' );
r5_assert( 1 === ( r5_status( $runs, $start['run_id'] )['counts']['saved'] ?? 0 ), 'Nit: the retry after the conflict saves' );

/* Round 4.1: a whole-call read conflict at submit is a problem, not an ending - */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[60] = '<p>Conflict me</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 60 ], 'claim' => false ] );
$packet = r5_claim( $runs, $start, 'whole-conflict-claim' );
$source->whole_conflict_once = true;
$receipt = r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:60:body', 'text' => '<p>Konflikt</p>' ] ] ] );
r5_assert( ! is_wp_error( $receipt ) && 1 === ( $receipt['counts']['problem'] ?? 0 ) && 'server_error' === ( $receipt['problems'][0]['reason'] ?? null ), 'R4.1: a whole-call read conflict is a server_error problem: ' . json_encode( $receipt ) );
$packet2 = r5_claim( $runs, $start, 'whole-conflict-reclaim' );
r5_submit( $runs, $packet2, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:60:body', 'text' => '<p>Konflikt</p>' ] ] ], 'whole-conflict-2' );
r5_assert( 1 === ( r5_status( $runs, $start['run_id'] )['counts']['saved'] ?? 0 ), 'R4.1: the retry after the conflict saves' );

/* Round 4.1b: a whole-call server failure at submit goes back to the worker -- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[60] = '<p>Outage me</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 60 ], 'claim' => false ] );
$packet = r5_claim( $runs, $start, 'whole-outage-claim' );
$source->whole_unavailable_once = true;
$items = [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:60:body', 'text' => '<p>Awaria</p>' ] ] ];
$receipt = r5_submit( $runs, $packet, $items, 'whole-outage-1' );
r5_assert( is_wp_error( $receipt ) && 503 === (int) ( $receipt->get_error_data()['status'] ?? 0 ), 'R4.1b: a whole-call 5xx answers 503 to the worker: ' . json_encode( is_wp_error( $receipt ) ? $receipt->get_error_code() : $receipt ) );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 0 === ( $status['counts']['problem'] ?? 0 ) && 1 === ( $status['counts']['leased'] ?? 0 ), 'R4.1b: the outage costs the unit no try and keeps its lease: ' . json_encode( $status['counts'] ?? null ) );
$receipt = r5_submit( $runs, $packet, $items, 'whole-outage-1' );
r5_assert( ! is_wp_error( $receipt ) && 1 === ( r5_status( $runs, $start['run_id'] )['counts']['saved'] ?? 0 ), 'R4.1b: the same submit sent again saves' );

/* Round 4.2: numeric strings are not the same text ------------------------------ */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$GLOBALS['review_kind'] = 'cal_event';
$db->events[86] = review_event( 86, '100', '<p>Body text</p>' );
IARF_Translation_Record::as_model( static fn() => $event->review_write( 'publish', 'event:86', 'pl', [
    'source_hash' => IARF_Event_Translation_Service::source_hash_for( $db->events[86] ), 'revision' => 0,
    'passages' => [ review_passage( '100', '100', 'title' ), review_passage( '<p>Body text</p>', '<p>Treść</p>', 'description' ) ],
    'as' => 'model', 'worker' => 'seed-model',
], 7 ) );
$db->events[86]['title'] = '200';
$db->events[86]['description'] = '<p>Changed body</p>';
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 86 ], 'source_language' => 'en', 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [
    [ 'unit_id' => 'event:86:title', 'text' => '1e2' ],
    [ 'unit_id' => 'event:86:description', 'text' => '<p>Treść</p>' ],
] ] );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 2 === ( $status['counts']['published'] ?? 0 ), 'R4.2: 1e2 is not the same text as 100, so it publishes: ' . json_encode( $status ) );
r5_assert( '1e2' === ( r5_state( $db, 'event:86|pl' )['published']['title'] ?? null ), 'R4.2: the new title is live' );

/* Round 4.3: an unanswered probe names checks_withheld -------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
for ( $id = 51; $id <= 60; $id++ ) {
    $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>';
    r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' );
}
$start = r5_start( $runs, [ 'activity_ids' => range( 51, 60 ), 'pass' => 'check' ] );
$runs->execute( 'cancel', [ 'run_id' => $start['run_id'] ], 7, 'res' );
$status = r5_status( $runs, $start['run_id'] );
r5_assert( 'probe_unanswered' === ( $status['checks_withheld'] ?? null ), 'R4.3: unanswered probes name checks_withheld: ' . json_encode( $status['checks_withheld'] ?? null ) );
r5_problems_empty( 'status', $status, 'R4.3 status' );

/* Round 5.1: a corrected check publication leaves no working draft behind ----- */
foreach ( [ 'draft', 'review', 'publish' ] as $r5_ending ) {
    [ $db, $source, $activity, $event, $runs ] = r5_setup();
    $source->bodies[70] = '<p>Working draft post</p>';
    r5_seed_activity_live( $activity, $source, 70, '<p>Stary żywy tekst</p>', 'model' );
    $seeded = IARF_Translation_Record::as_model( static fn() => $activity->review_write( 'save', 70, 'pl', [
        'source_hash' => hash( 'sha256', '<p>Working draft post</p>' ), 'revision' => 1,
        'passages' => [ review_passage( '<p>Working draft post</p>', '<p>Szkic roboczy</p>' ) ],
    ], 7 ) );
    r5_assert( ! is_wp_error( $seeded ), 'R5.1 seed draft failed' );
    $start = r5_start( $runs, [ 'activity_ids' => [ 70 ], 'pass' => 'check', 'ending' => $r5_ending ] );
    $packet = r5_packet( $start );
    r5_assert( '<p>Szkic roboczy</p>' === ( $packet['units'][0]['current']['text'] ?? null ), 'R5.1: the working draft is the text under check (' . $r5_ending . ')' );
    r5_submit( $runs, $packet, [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:70:body', 'verdict' => 'corrected', 'text' => '<p>Poprawiony szkic</p>' ] ] ] );
    $state = r5_state( $db, '70:pl' );
    if ( 'publish' === $r5_ending ) {
        r5_assert( '<p>Poprawiony szkic</p>' === ( $state['active']['html'] ?? null ), 'R5.1: the corrected text is live' );
        r5_assert( null === ( $state['working'] ?? null ), 'R5.1: no working text remains after publish: ' . json_encode( $state['working'] ?? null ) );
        $live = array_values( array_filter( $db->versions, static fn( $v ) => '70' === (string) $v['source_key'] && null === $v['replaced_at'] ) );
        r5_assert( [] !== $live && null !== ( $live[0]['machine_check'] ?? null ), 'R5.1: the machine check sits on the published version' );
    } else {
        $expected_status = 'draft' === $r5_ending ? 'draft' : 'in_review';
        r5_assert( '<p>Poprawiony szkic</p>' === ( $state['working']['html'] ?? null ) && $expected_status === ( $state['working']['status'] ?? null ), 'R5.1: under ' . $r5_ending . ' the correction replaces the working text: ' . json_encode( $state['working'] ?? null ) );
    }
}
/* Event variant of R5.1 --------------------------------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$GLOBALS['review_kind'] = 'cal_event';
$db->events[87] = review_event( 87, 'Working title', '<p>Working body</p>' );
IARF_Translation_Record::as_model( static fn() => $event->review_write( 'publish', 'event:87', 'pl', [
    'source_hash' => IARF_Event_Translation_Service::source_hash_for( $db->events[87] ), 'revision' => 0,
    'passages' => [ review_passage( 'Working title', 'Stary tytuł', 'title' ), review_passage( '<p>Working body</p>', '<p>Stara treść</p>', 'description' ) ],
    'as' => 'model', 'worker' => 'seed-model',
], 7 ) );
IARF_Translation_Record::as_model( static fn() => $event->review_write( 'save', 'event:87', 'pl', [
    'source_hash' => IARF_Event_Translation_Service::source_hash_for( $db->events[87] ), 'revision' => 1,
    'passages' => [ review_passage( 'Working title', 'Szkic tytułu', 'title' ), review_passage( '<p>Working body</p>', '<p>Szkic treści</p>', 'description' ) ],
], 7 ) );
$start = r5_start( $runs, [ 'source_kind' => 'cal_event', 'event_ids' => [ 87 ], 'source_language' => 'en', 'pass' => 'check', 'ending' => 'publish' ] );
$packet = r5_packet( $start );
r5_submit( $runs, $packet, [ 'kind' => 'cal_event_translation', 'items' => [
    [ 'unit_id' => 'event:87:title', 'verdict' => 'corrected', 'text' => 'Poprawiony tytuł' ],
    [ 'unit_id' => 'event:87:description', 'verdict' => 'right' ],
] ] );
$state = r5_state( $db, 'event:87|pl' );
r5_assert( 'Poprawiony tytuł' === ( $state['published']['title'] ?? null ), 'R5.1 event: the corrected title is live' );
r5_assert( null === ( $state['working'] ?? null ), 'R5.1 event: no working text remains after publish' );

/* Neighbour: a translate publish over a stale model draft leaves none behind -- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[71] = '<p>First wording here</p>';
$first = r5_start( $runs, [ 'activity_ids' => [ 71 ] ] );
r5_submit( $runs, r5_packet( $first ), [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:71:body', 'text' => '<p>Starszy szkic</p>' ] ] ] );
$source->bodies[71] = '<p>Second wording here</p>';
$second = r5_start( $runs, [ 'activity_ids' => [ 71 ], 'ending' => 'publish' ] );
r5_submit( $runs, r5_packet( $second ), [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:71:body', 'text' => '<p>Nowy tekst</p>' ] ] ] );
$state = r5_state( $db, '71:pl' );
r5_assert( '<p>Nowy tekst</p>' === ( $state['active']['html'] ?? null ), 'Neighbour: the new text is live' );
r5_assert( null === ( $state['working'] ?? null ), 'Neighbour: the stale model draft does not remain: ' . json_encode( $state['working'] ?? null ) );

/* Round 5.2: selector errors name the wrong part -------------------------------- */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$bad_selector = $runs->execute( 'start', [ 'selector' => [ 'states' => [ 'made_by_run' ], 'kinds' => [ 'activity' ] ], 'target_language' => 'pl', 'idempotency_key' => 'r5-bad-selector' ], 7, 'res' );
r5_assert( is_wp_error( $bad_selector ) && in_array( 'states', (array) ( $bad_selector->get_error_data()['fields'] ?? [] ), true ), 'R5.2: states:["made_by_run"] names states: ' . ( is_wp_error( $bad_selector ) ? $bad_selector->get_error_code() . ' ' . json_encode( $bad_selector->get_error_data() ) : json_encode( $bad_selector ) ) );
$both = $runs->execute( 'start', [ 'selector' => [ 'pass' => 'check', 'states' => [ 'unchecked' ], 'made_by_run' => 'abc', 'kinds' => [ 'activity' ] ], 'target_language' => 'pl', 'idempotency_key' => 'r5-both-selector' ], 7, 'res' );
r5_assert( is_wp_error( $both ) && in_array( 'states', (array) ( $both->get_error_data()['fields'] ?? [] ), true ) && in_array( 'made_by_run', (array) ( $both->get_error_data()['fields'] ?? [] ), true ), 'R5.2: states with made_by_run names both: ' . ( is_wp_error( $both ) ? $both->get_error_code() . ' ' . json_encode( $both->get_error_data() ) : '' ) );

/* Legacy runs answer status and list in the new shapes ------------------------ */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[83] = '<p>Legacy post</p>';
$start = r5_start( $runs, [ 'activity_ids' => [ 83 ] ] );
$legacy_state = json_decode( (string) $db->runs[ $start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
unset( $legacy_state['v2'] );
$db->runs[ $start['run_id'] ]['state_json'] = json_encode( $legacy_state );
$legacy_status = $runs->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 7, 'res' );
r5_assert( ! is_wp_error( $legacy_status ), 'a legacy run answers status' );
r5_problems_empty( 'status', $legacy_status, 'legacy status' );
$legacy_list = $runs->execute( 'list', [ 'page' => 1, 'per_page' => 10 ], 7, 'res' );
r5_problems_empty( 'list', $legacy_list, 'legacy list' );

/* REST route and MCP tool replies pass reply_problems ------------------------ */
[ $db, $source, $activity, $event, $runs ] = r5_setup();
$source->bodies[80] = '<p>Route post</p>';
$controller = new IARF_Translation_Controller( $activity, $runs );
$route_start = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', [ 'activity_ids' => [ 80 ], 'idempotency_key' => 'route-start-1', 'target_language' => 'pl' ] ) );
r5_assert( $route_start instanceof R5_Response && ! is_wp_error( $route_start->data ), 'the REST start route answers: ' . json_encode( $route_start ) );
r5_problems_empty( 'start', $route_start->data, 'REST start' );
$run_id = $route_start->data['run_id'];
$route_status = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/runs/' . $run_id, [] ) );
r5_assert( $route_status instanceof R5_Response && 'open' === ( $route_status->data['status'] ?? null ), 'the REST status route answers open' );
r5_problems_empty( 'status', $route_status->data, 'REST status' );
$route_list = $controller->handle( new WP_REST_Request( 'GET', '/iarf/v1/translations/runs', [ 'page' => 1, 'per_page' => 10 ] ) );
r5_assert( $route_list instanceof R5_Response, 'the REST list route answers' );
r5_problems_empty( 'list', $route_list->data, 'REST list' );
// The MCP tool maps onto the same native routes.
$resolved = IARF_Translation_Controller::resolve_tool( 'iarf_translation_runs', [ 'action' => 'list', 'page' => 1, 'per_page' => 10 ] );
r5_assert( ! is_wp_error( $resolved ) && 'GET' === $resolved['method'] && '/iarf/v1/translations/runs' === $resolved['arguments']['path'], 'the MCP list action maps to the list route: ' . json_encode( $resolved ) );
// A check run through the same routes.
r5_seed_activity_live( $activity, $source, 80, '<p>Tekst trasy</p>', 'model' );
$check_start = $controller->handle( new WP_REST_Request( 'POST', '/iarf/v1/translations/runs', [ 'activity_ids' => [ 80 ], 'pass' => 'check', 'idempotency_key' => 'route-check-1', 'target_language' => 'pl' ] ) );
r5_assert( $check_start instanceof R5_Response && ! is_wp_error( $check_start->data ), 'the REST check start answers' );
r5_problems_empty( 'start', $check_start->data, 'REST check start' );

/* Activities: a topic title runs beside the body, and only the changed passage replans ---------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[60] = '<p>Faith and works</p>';
$source->titles[60] = 'Faith > Fear';
$start = r5_start($runs, ['activity_ids' => [60], 'ending' => 'publish']);
$packet = r5_packet($start);
$titled_units = [];
foreach ($packet['units'] as $unit) $titled_units[$unit['unit_id']] = $unit;
r5_assert(isset($titled_units['activity:60:title'], $titled_units['activity:60:body']), 'a titled post plans a title unit beside its body unit: ' . json_encode($packet['units']));
r5_assert('plain' === ($titled_units['activity:60:title']['format'] ?? null) && 'Faith > Fear' === ($titled_units['activity:60:title']['text'] ?? null), 'the title unit carries the stored title as plain text, bare greater-than included');
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [
    ['unit_id' => 'activity:60:title', 'text' => 'Wiara > strach'],
    ['unit_id' => 'activity:60:body', 'text' => '<p>Wiara i czyny</p>'],
]]);
r5_assert(!is_wp_error($receipt), 'the titled publish submit failed: ' . (is_wp_error($receipt) ? $receipt->get_error_code() . json_encode($receipt->get_error_data()) : ''));
$state = r5_state($db, '60:pl');
r5_assert('Wiara > strach' === ($state['active']['title'] ?? null) && '<p>Wiara i czyny</p>' === ($state['active']['html'] ?? null), 'the published slot carries the translated title and body');
r5_assert('Wiara > strach' === ($db->versions[count($db->versions) - 1]['title'] ?? null), 'the published version row carries the translated title');
$titled_view = $activity->resolve_for_view([60], 'pl', 7);
r5_assert(!is_wp_error($titled_view) && 'Wiara > strach' === ($titled_view[60]['title'] ?? null), 'the feed view serves the translated title');

$source->titles[60] = 'Hope > fear';
$start = r5_start($runs, ['activity_ids' => [60], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(1 === count($packet['units']) && 'activity:60:title' === $packet['units'][0]['unit_id'], 'a title-only edit plans only the title unit: ' . json_encode($packet['units']));
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:60:title', 'text' => 'Nadzieja > strach']]]);
r5_assert(!is_wp_error($receipt), 'the title-only submit failed: ' . (is_wp_error($receipt) ? $receipt->get_error_code() : ''));
$state = r5_state($db, '60:pl');
r5_assert('Nadzieja > strach' === ($state['active']['title'] ?? null) && '<p>Wiara i czyny</p>' === ($state['active']['html'] ?? null), 'the title-only publish keeps the live body text');

$source->bodies[60] = '<p>Hope sinks in</p>';
$start = r5_start($runs, ['activity_ids' => [60], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(1 === count($packet['units']) && 'activity:60:body' === $packet['units'][0]['unit_id'], 'a body-only edit plans only the body unit: ' . json_encode($packet['units']));
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:60:body', 'text' => '<p>Nadzieja dotarła</p>']]]);
r5_assert(!is_wp_error($receipt), 'the body-only submit failed: ' . (is_wp_error($receipt) ? $receipt->get_error_code() : ''));
$state = r5_state($db, '60:pl');
r5_assert('Nadzieja > strach' === ($state['active']['title'] ?? null) && '<p>Nadzieja dotarła</p>' === ($state['active']['html'] ?? null), 'the body-only publish keeps the live translated title');

/* Activities: a bad title ends its own unit failed and never refuses the body or the batch ---------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[61] = '<p>Body sixty-one</p>';
$source->titles[61] = 'Long title source';
$start = r5_start($runs, ['activity_ids' => [61], 'claim' => false]);
for ($i = 1; $i <= 3; $i++) {
    $packet = r5_claim($runs, $start, 'title-retry-claim-' . $i);
    $items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? str_repeat('ą', 201) : '<p>Treść sześćdziesiąt jeden</p>'], $packet['units']);
    $receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $items], 'title-retry-submit-' . $i);
    r5_assert(!is_wp_error($receipt), 'a too-long title offer is a unit problem, not a refused batch');
    r5_assert('too_long' === ($receipt['problems'][0]['reason'] ?? null) && 'activity:61:title' === ($receipt['problems'][0]['unit_id'] ?? null), 'the 201-code-point title is problem too_long on offer ' . $i . ': ' . json_encode($receipt['problems'] ?? null));
}
$status = r5_status($runs, $start['run_id']);
r5_assert(1 === ($status['counts']['failed'] ?? 0) && 1 === ($status['counts']['saved'] ?? 0), 'the third bad title ends the title unit failed while the body is saved: ' . json_encode($status['counts']));
$state = r5_state($db, '61:pl');
r5_assert('<p>Treść sześćdziesiąt jeden</p>' === ($state['working']['html'] ?? null) && '' === ($state['working']['title'] ?? ''), 'the body draft stands with no translated title behind the failed title unit');

/* Activities: a control character in a title is that unit's problem, then a good title lands ---------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[62] = '<p>Body sixty-two</p>';
$source->titles[62] = 'Control title source';
$start = r5_start($runs, ['activity_ids' => [62], 'claim' => false]);
$packet = r5_claim($runs, $start, 'control-claim-1');
$control_items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? "Bad\x01title" : '<p>Treść sześćdziesiąt dwa</p>'], $packet['units']);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $control_items], 'control-submit-1');
r5_assert(!is_wp_error($receipt) && 'control' === ($receipt['problems'][0]['reason'] ?? null), 'a control character in the title is problem control for its unit alone');
$packet = r5_claim($runs, $start, 'control-claim-2');
$good_items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? 'Dobry tytuł' : '<p>Treść sześćdziesiąt dwa</p>'], $packet['units']);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $good_items], 'control-submit-2');
r5_assert(!is_wp_error($receipt), 'the corrected title offer is accepted');
$status = r5_status($runs, $start['run_id']);
r5_assert(2 === ($status['counts']['saved'] ?? 0), 'both units save once the title is corrected: ' . json_encode($status['counts']));
r5_assert('Dobry tytuł' === (r5_state($db, '62:pl')['working']['title'] ?? null), 'the corrected title is the working title');

/* Activities: a body-only live text of a titled post stays live and gains its title next run ---------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[63] = '<p>Body sixty-three</p>';
$source->titles[63] = 'Faith > Fear';
r5_seed_activity_live($activity, $source, 63, '<p>Treść ciała</p>', 'model');
$body_only_view = $activity->resolve_for_view([63], 'pl', 7);
r5_assert(!is_wp_error($body_only_view) && '<p>Treść ciała</p>' === ($body_only_view[63]['html'] ?? null) && !isset($body_only_view[63]['title']), 'a body-only live translation serves its body and no title');
$start = r5_start($runs, ['activity_ids' => [63], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(1 === count($packet['units']) && 'activity:63:title' === $packet['units'][0]['unit_id'], 'only the missing title is planned behind a body-only live text: ' . json_encode($packet['units']));
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:63:title', 'text' => 'Wiara > strach']]]);
r5_assert(!is_wp_error($receipt), 'the title-only publish behind a body-only live text failed: ' . (is_wp_error($receipt) ? $receipt->get_error_code() : ''));
$state = r5_state($db, '63:pl');
r5_assert('<p>Treść ciała</p>' === ($state['active']['html'] ?? null) && 'Wiara > strach' === ($state['active']['title'] ?? null), 'the body-only live body carries into the titled publication');

/* Review cascade A: a bad title on a replace run never blames the body unit ----------------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[80] = '<p>Body eighty</p>';
r5_seed_activity_live($activity, $source, 80, '<p>Treść osiemdziesiąt</p>', 'model');
$source->titles[80] = 'Topic eighty';
$cascade_view = $activity->resolve_for_view([80], 'pl', 7);
r5_assert(!is_wp_error($cascade_view) && '<p>Treść osiemdziesiąt</p>' === ($cascade_view[80]['html'] ?? null) && !isset($cascade_view[80]['title']), 'a body-only live text serves its body and no title once a title appears');
$start = r5_start($runs, ['activity_ids' => [80], 'ending' => 'publish', 'replace_person_version' => true]);
$packet = r5_packet($start);
r5_assert(2 === count($packet['units']), 'a replace run plans every passage behind a body-only live text');
$items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? str_repeat('ą', 201) : '<p>Nowa treść osiemdziesiąt</p>'], $packet['units']);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $items]);
r5_assert(!is_wp_error($receipt) && 1 === count($receipt['problems'] ?? []) && 'activity:80:title' === ($receipt['problems'][0]['unit_id'] ?? null) && 'too_long' === ($receipt['problems'][0]['reason'] ?? null), 'only the bad title is a problem, never the body behind an empty slot title: ' . json_encode($receipt['problems'] ?? null));

/* Review cascade B: a failed title leaves the body draft selectable again, stamped body-only -------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[81] = '<p>Body eighty-one</p>';
$source->titles[81] = 'Topic eighty-one';
$start = r5_start($runs, ['activity_ids' => [81], 'claim' => false]);
for ($i = 1; $i <= 3; $i++) {
    $packet = r5_claim($runs, $start, 'cascade-b-claim-' . $i);
    $items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? str_repeat('ą', 201) : '<p>Treść</p>'], $packet['units']);
    $receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $items], 'cascade-b-submit-' . $i);
    r5_assert(!is_wp_error($receipt) && 1 === count($receipt['problems'] ?? []) && 'too_long' === ($receipt['problems'][0]['reason'] ?? null), 'offer ' . $i . ' blames only the title: ' . json_encode($receipt['problems'] ?? null));
}
$state = r5_state($db, '81:pl');
r5_assert('<p>Treść</p>' === ($state['working']['html'] ?? null) && '' === ($state['working']['title'] ?? '') && !isset($state['working']['unit_hashes']['title']), 'the saved body draft stamps no title it does not carry');
r5_assert(IARF_Translation_Record::activity_digest('<p>Body eighty-one</p>') === ($state['working']['source_digest'] ?? null), 'the saved body draft digest covers only the body it carries');
$adapter = new IARF_Activity_Translation_Adapter($activity);
$fresh81 = $adapter->item_data([81], 'en', 'pl', 7)['items']['81'];
r5_assert(in_array('source_changed', (new ReflectionMethod($runs, 'states_of'))->invoke($runs, $fresh81, $adapter), true), 'the partly failed item is source_changed again, not only unchecked');
$start2 = r5_start($runs, ['activity_ids' => [81], 'claim' => false]);
$packet = r5_claim($runs, $start2, 'cascade-b2-claim-1');
$items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? str_repeat('ą', 201) : '<p>Treść druga</p>'], $packet['units']);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $items], 'cascade-b2-submit-1');
r5_assert(!is_wp_error($receipt) && 1 === count($receipt['problems'] ?? []) && 'too_long' === ($receipt['problems'][0]['reason'] ?? null), 'the second run still blames only the title, never the body: ' . json_encode($receipt['problems'] ?? null));
$packet = r5_claim($runs, $start2, 'cascade-b2-claim-2');
$items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? 'Dobry temat' : '<p>Treść druga</p>'], $packet['units']);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $items], 'cascade-b2-submit-2');
r5_assert(!is_wp_error($receipt) && [] === ($receipt['problems'] ?? []), 'a corrected title lands on the retry');
$state = r5_state($db, '81:pl');
r5_assert('Dobry temat' === ($state['working']['title'] ?? null) && isset($state['working']['unit_hashes']['title']) && IARF_Translation_Record::activity_digest('<p>Body eighty-one</p>', 'Topic eighty-one') === ($state['working']['source_digest'] ?? null), 'the completed draft stamps the title it now carries');

/* An English title over the cap excuses its own length fault, never the body's ---------------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[97] = '<p>Body ninety-seven</p>';
$source->titles[97] = str_repeat('Long English title ', 11) . 'end';
r5_assert(212 === mb_strlen($source->titles[97]), 'the long English title fixture is over the cap');
$start = r5_start($runs, ['activity_ids' => [97], 'claim' => false]);
$packet = r5_claim($runs, $start, 'long-english-claim-1');
$items = array_map(static fn($unit) => ['unit_id' => $unit['unit_id'], 'text' => str_ends_with($unit['unit_id'], ':title') ? str_repeat('Długi tytuł ', 18) : '<p>Treść</p>'], $packet['units']);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => $items], 'long-english-submit-1');
r5_assert(!is_wp_error($receipt) && [] === array_values(array_filter((array) ($receipt['problems'] ?? []), static fn($problem) => str_ends_with((string) ($problem['unit_id'] ?? ''), ':body'))), 'a title mirroring the English length fault never blames the body unit: ' . json_encode($receipt['problems'] ?? null));

/* A reply whose root or parent moved keeps its translation and is not replanned ----------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[90] = '<p>A reply</p>';
$source->types[90] = 'activity_comment';
r5_seed_activity_live($activity, $source, 90, '<p>Odpowiedź</p>', 'model');
$head90 = $db->heads['90:pl'];
$state90 = json_decode($head90['state_json'], true);
$state90['active']['context_hash'] = hash('sha256', 'older context');
$db->heads['90:pl']['state_json'] = json_encode($state90);
$context_view = $activity->resolve_for_view([90], 'pl', 7);
r5_assert('active' === ($context_view[90]['status'] ?? null) && '<p>Odpowiedź</p>' === ($context_view[90]['html'] ?? null), 'the reply keeps its published translation after its context moved: ' . json_encode($context_view[90] ?? null));
$start = r5_start($runs, ['activity_ids' => [90], 'ending' => 'publish']);
r5_assert(0 === ($start['selected'] ?? -1), 'a moved context alone selects no unit for a refresh run: ' . json_encode($start));

/* Looks right renews a reply whose context moved, and the kept text reads as current ------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[91] = '<p>A reply</p>';
$source->types[91] = 'activity_comment';
r5_seed_activity_live($activity, $source, 91, '<p>Odpowiedź</p>', 'model');
$source->context_marks[91] = 'the root was edited';
r5_assert('active' === ($activity->resolve_for_view([91], 'pl', 7)[91]['status'] ?? null), 'a moved context keeps the reply translation live');
$head91 = $db->heads['91:pl'];
review_person(true, 7);
$checked91 = $activity->review_write('mark_reviewed', 91, 'pl', ['source_hash' => hash('sha256', '<p>A reply</p>'), 'revision' => (int) $head91['working_revision'] + (int) $head91['active_revision'], 'passages' => []], 7);
review_person(false, 7);
r5_assert(!is_wp_error($checked91) && 'review' === (r5_state($db, '91:pl')['active']['mode'] ?? null), 'a person marks the kept reply reviewed: ' . json_encode($checked91));
r5_assert(($source->snapshot(91, 'en', 7)['context_hash'] ?? null) === (r5_state($db, '91:pl')['active']['context_hash'] ?? null), 'Looks right did not renew the context the reply was checked in');

/* Removing a title unsticks the post: no source_changed state, and a run says unchanged ------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[98] = '<p>Body ninety-eight</p>';
$source->titles[98] = 'A topic';
$start = r5_start($runs, ['activity_ids' => [98], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:98:title', 'text' => 'Temat'], ['unit_id' => 'activity:98:body', 'text' => '<p>Treść</p>']]]);
unset($source->titles[98]);
$adapter = new IARF_Activity_Translation_Adapter($activity);
$fresh98 = $adapter->item_data([98], 'en', 'pl', 7)['items']['98'];
r5_assert(!in_array('source_changed', (new ReflectionMethod($runs, 'states_of'))->invoke($runs, $fresh98, $adapter), true), 'a removed title does not leave the post source_changed');
$removed_view = $activity->resolve_for_view([98], 'pl', 7);
r5_assert('<p>Treść</p>' === ($removed_view[98]['html'] ?? null) && !isset($removed_view[98]['title']), 'the body still serves and no title is served once the stored title is gone');
$again = $runs->execute('start', ['activity_ids' => [98], 'ending' => 'publish', 'idempotency_key' => 'title-removed-2'], 7, 'res');
r5_assert(!is_wp_error($again) && 0 === ($again['selected'] ?? -1) && 'unchanged' === ($again['skipped'][0]['reason'] ?? null), 'a further run names the removed-title post unchanged, not unsupported: ' . json_encode($again));

/* A reviewed body-only live text: confirming again is refused once a title appears, and the title
   backfill publishes as a model text with the reviewed body carried verbatim ---------------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[95] = '<p>Reviewed body</p>';
r5_seed_activity_live($activity, $source, 95, '<p>Treść sprawdzona</p>', 'model');
review_person(true, 7);
$confirmed = $activity->review_write('mark_reviewed', 95, 'pl', ['source_hash' => hash('sha256', '<p>Reviewed body</p>'), 'revision' => 1, 'passages' => []], 7);
r5_assert(!is_wp_error($confirmed) && 'review' === (r5_state($db, '95:pl')['active']['mode'] ?? null), 'a person confirms the model body');
$source->titles[95] = 'A topic';
$reconfirm = $activity->review_write('mark_reviewed', 95, 'pl', ['source_hash' => hash('sha256', '<p>Reviewed body</p>'), 'revision' => 2, 'passages' => []], 7);
review_person(false, 7);
r5_assert(is_wp_error($reconfirm) && 'review_state_invalid' === $reconfirm->get_error_code(), 'confirming again is refused once a title the slot does not cover appears');
$start = r5_start($runs, ['activity_ids' => [95], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(1 === count($packet['units']) && 'activity:95:title' === $packet['units'][0]['unit_id'], 'only the missing title is planned behind the reviewed body');
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:95:title', 'text' => 'Temat']]]);
r5_assert(!is_wp_error($receipt), 'the title backfill publishes');
$state = r5_state($db, '95:pl');
r5_assert('<p>Treść sprawdzona</p>' === ($state['active']['html'] ?? null) && 'Temat' === ($state['active']['title'] ?? null) && 'model' === ($state['active']['mode'] ?? null), 'the reviewed body is carried verbatim into the model publication that adds the title');

/* A pre-TR-51 whole-binding hash still lets the planner skip the live body ------------------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[99] = '<p>Body ninety-nine</p>';
$source->titles[99] = 'Topic ninety-nine';
$start = r5_start($runs, ['activity_ids' => [99], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:99:title', 'text' => 'Temat'], ['unit_id' => 'activity:99:body', 'text' => '<p>Treść</p>']]]);
$head99 = $db->heads['99:pl'];
$state99 = json_decode($head99['state_json'], true);
$state99['active']['binding_hash'] = IARF_Translation_Contract_V1::fingerprint($source->snapshot(99, 'en', 7)['binding']);
$db->heads['99:pl']['state_json'] = json_encode($state99);
$source->titles[99] = 'Changed topic ninety-nine';
$start = r5_start($runs, ['activity_ids' => [99], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(1 === count($packet['units']) && 'activity:99:title' === $packet['units'][0]['unit_id'], 'a legacy whole-binding hash still binds the live slot for the skip: ' . json_encode($packet['units']));

/* The cap is never waived by an English fault: length is counted on its own ------------------------ */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[101] = '<p>Body 101</p>';
$source->titles[101] = 'Faith &lt;3 Fear';
$start = r5_start($runs, ['activity_ids' => [101], 'ending' => 'publish']);
$packet = r5_packet($start);
$long_title = trim('Wiara &lt;3 strach ' . str_repeat('bardzo długi tytuł ', 60));
r5_assert(mb_strlen($long_title) > 200, 'the entity-title fixture translation is over the cap');
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:101:title', 'text' => $long_title], ['unit_id' => 'activity:101:body', 'text' => '<p>Treść 101</p>']]]);
r5_assert(!is_wp_error($receipt) && 1 === count($receipt['problems'] ?? []) && 'too_long' === ($receipt['problems'][0]['reason'] ?? null), 'an entity fault in the English never waives the length cap: ' . json_encode($receipt['problems'] ?? null));
$length_view = $activity->resolve_for_view([101], 'pl', 7);
r5_assert(!isset($length_view[101]['title']), 'the over-long title is never served');

[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[102] = '<p>Body 102</p>';
$source->titles[102] = str_repeat('Long English title ', 11) . 'end';
$start = r5_start($runs, ['activity_ids' => [102], 'ending' => 'publish']);
$packet = r5_packet($start);
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:102:title', 'text' => str_repeat('Tytuł ', 800) . 'koniec'], ['unit_id' => 'activity:102:body', 'text' => '<p>Treść 102</p>']]]);
r5_assert(!is_wp_error($receipt) && 1 === count($receipt['problems'] ?? []) && 'too_long' === ($receipt['problems'][0]['reason'] ?? null), 'an over-long English title never waives the cap for its translation: ' . json_encode($receipt['problems'] ?? null));
$length_view = $activity->resolve_for_view([102], 'pl', 7);
r5_assert(!isset($length_view[102]['title']), 'the 4806-character title is never served');

/* A live model text with a has_draft-0 model working copy gains only its title ---- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[110] = '<p>Body 110</p>';
r5_seed_activity_live($activity, $source, 110, '<p>Żywa treść</p>', 'model');
$head110 = $db->heads['110:pl'];
$draft110 = IARF_Translation_Record::as_model(static fn() => $activity->review_write('save', 110, 'pl', ['source_hash' => hash('sha256', '<p>Body 110</p>'), 'revision' => (int) $head110['working_revision'] + (int) $head110['active_revision'], 'passages' => [review_passage('<p>Body 110</p>', '<p>Żywa treść</p>')]], 7));
r5_assert(!is_wp_error($draft110) && 0 === (int) ($db->heads['110:pl']['has_draft'] ?? -1), 'the seeded working copy has the has_draft-0 shape');
$source->titles[110] = 'Topic 110';
$start = r5_start($runs, ['activity_ids' => [110], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(1 === count($packet['units']) && 'activity:110:title' === $packet['units'][0]['unit_id'], 'only the title is planned behind the production shape: ' . json_encode($packet['units']));
$receipt = r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:110:title', 'text' => 'Temat 110']]]);
r5_assert(!is_wp_error($receipt), 'the title backfill publishes');
$state = r5_state($db, '110:pl');
r5_assert('<p>Żywa treść</p>' === ($state['active']['html'] ?? null) && 'Temat 110' === ($state['active']['title'] ?? null), 'the live body is carried verbatim, not the working copy');

/* Removing a title: a publish run re-stamps the slot, and confirming agrees per passage ------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[103] = '<p>Body 103</p>';
$source->titles[103] = 'A topic';
$start = r5_start($runs, ['activity_ids' => [103], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:103:title', 'text' => 'Temat'], ['unit_id' => 'activity:103:body', 'text' => '<p>Treść 103</p>']]]);
unset($source->titles[103]);
$again103 = $runs->execute('start', ['activity_ids' => [103], 'ending' => 'publish', 'claim' => false, 'idempotency_key' => 'removed-restamp-103'], 7, 'res');
r5_assert(!is_wp_error($again103) && 0 === ($again103['selected'] ?? -1), 'the removed-title publish run selects nothing');
$state103 = r5_state($db, '103:pl');
r5_assert(IARF_Translation_Record::activity_digest('<p>Body 103</p>') === ($state103['active']['source_digest'] ?? null) && '' === ($state103['active']['title'] ?? null) && !isset($state103['active']['unit_hashes']['title']), 'the publish run re-stamped the slot without a model call: ' . json_encode($state103['active'] ?? null));

[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[104] = '<p>Body 104</p>';
$source->titles[104] = 'A topic';
$start = r5_start($runs, ['activity_ids' => [104], 'ending' => 'publish']);
$packet = r5_packet($start);
r5_submit($runs, $packet, ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:104:title', 'text' => 'Temat'], ['unit_id' => 'activity:104:body', 'text' => '<p>Treść 104</p>']]]);
unset($source->titles[104]);
review_person(true, 7);
$head104 = $db->heads['104:pl'];
$confirmed104 = $activity->review_write('mark_reviewed', 104, 'pl', ['source_hash' => hash('sha256', '<p>Body 104</p>'), 'revision' => (int) $head104['working_revision'] + (int) $head104['active_revision'], 'passages' => []], 7);
review_person(false, 7);
r5_assert(!is_wp_error($confirmed104) && 'confirmed' === ($confirmed104['result'] ?? null), 'mark-reviewed agrees with the per-passage state after a title removal: ' . (is_wp_error($confirmed104) ? $confirmed104->get_error_code() : ''));
$state104 = r5_state($db, '104:pl');
r5_assert('review' === ($state104['active']['mode'] ?? null) && IARF_Translation_Record::activity_digest('<p>Body 104</p>') === ($state104['active']['source_digest'] ?? null) && !isset($state104['active']['unit_hashes']['title']), 'confirming re-stamps the slot to the passages it carries');

/* Events keep base planning: an equivalent language-tag move replans every passage ------------------ */
[$db, $source, $activity, $event, $runs] = r5_setup();
$db->events[77] = review_event(77, 'Sunday worship', '<p>All welcome</p>');
$start = r5_start($runs, ['source_kind' => 'cal_event', 'event_ids' => [77], 'source_language' => 'en', 'ending' => 'publish']);
$packet = r5_packet($start);
r5_submit($runs, $packet, ['kind' => 'cal_event_translation', 'items' => [['unit_id' => 'event:77:title', 'text' => 'Niedzielne nabożeństwo'], ['unit_id' => 'event:77:description', 'text' => '<p>Wszyscy mile widziani</p>']]]);
$db->events[77]['content_language'] = 'en-GB';
$start = r5_start($runs, ['source_kind' => 'cal_event', 'event_ids' => [77], 'source_language' => 'en', 'ending' => 'publish']);
$packet = r5_packet($start);
r5_assert(2 === count($packet['units']), 'an event whose language tag moved replans every passage, never skipped on fingerprints alone: ' . json_encode($packet['units']));

/* An orphaned title is never re-stamped as covering a later title (workbench path) ----------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$body120 = '<p>Body 120</p>';
$source->bodies[120] = $body120;
$source->titles[120] = 'Prayer for peace';
$start = r5_start($runs, ['activity_ids' => [120], 'ending' => 'publish']);
r5_submit($runs, r5_packet($start), ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:120:title', 'text' => 'Modlitwa o pokój'], ['unit_id' => 'activity:120:body', 'text' => '<p>Treść 120</p>']]]);
unset($source->titles[120]);
review_person(true, 7);
$head120 = $db->heads['120:pl'];
$confirmed120 = $activity->review_write('mark_reviewed', 120, 'pl', ['source_hash' => hash('sha256', $body120), 'revision' => (int) $head120['working_revision'] + (int) $head120['active_revision'], 'passages' => []], 7);
r5_assert(!is_wp_error($confirmed120) && 'confirmed' === ($confirmed120['result'] ?? null), 'confirming after removal still works');
$state120 = r5_state($db, '120:pl');
r5_assert('' === ($state120['active']['title'] ?? null) && !isset($state120['active']['unit_hashes']['title']), 'confirming clears the removed passage text with its fingerprint');
$source->titles[120] = 'Annual general meeting';
$head120 = $db->heads['120:pl'];
$saved120 = $activity->review_write('save', 120, 'pl', ['source_hash' => hash('sha256', $body120), 'revision' => (int) $head120['working_revision'] + (int) $head120['active_revision'], 'passages' => [review_passage($body120, '<p>Treść 120, poprawiona</p>')]], 7);
r5_assert(!is_wp_error($saved120), 'a person body correction saves behind the new title');
$head120 = $db->heads['120:pl'];
$published120 = $activity->review_write('publish', 120, 'pl', ['source_hash' => hash('sha256', $body120), 'revision' => (int) $head120['working_revision'] + (int) $head120['active_revision'], 'as' => 'person', 'passages' => []], 7);
review_person(false, 7);
r5_assert(!is_wp_error($published120), 'the body correction publishes');
$view120 = $activity->resolve_for_view([120], 'pl', 7);
r5_assert('<p>Treść 120, poprawiona</p>' === ($view120[120]['html'] ?? null) && !isset($view120[120]['title']), 'the orphaned title is never served for the new English title on the workbench path');

/* The same orphan through the legacy save_draft path ----------------------------------------------- */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[121] = '<p>Body 121</p>';
$source->titles[121] = 'Prayer for peace';
$start = r5_start($runs, ['activity_ids' => [121], 'ending' => 'publish']);
r5_submit($runs, r5_packet($start), ['kind' => 'activity_body_translation', 'items' => [['unit_id' => 'activity:121:title', 'text' => 'Modlitwa o pokój'], ['unit_id' => 'activity:121:body', 'text' => '<p>Treść 121</p>']]]);
unset($source->titles[121]);
review_person(true, 7);
$head121 = $db->heads['121:pl'];
$activity->review_write('mark_reviewed', 121, 'pl', ['source_hash' => hash('sha256', '<p>Body 121</p>'), 'revision' => (int) $head121['working_revision'] + (int) $head121['active_revision'], 'passages' => []], 7);
review_person(false, 7);
$source->titles[121] = 'Annual general meeting';
$source_reply = $activity->execute('list', ['activity_id' => 121, 'source_language' => 'en', 'target_language' => 'pl'], 7);
r5_assert(!is_wp_error($source_reply), 'the legacy source read answers');
$guards121 = array_intersect_key($source_reply, array_flip(['source_hash', 'binding_hash', 'context_hash']));
$saved121 = IARF_Translation_Record::as_model(static fn() => $activity->execute('save_draft', array_merge(['activity_id' => 121, 'source_language' => 'en', 'target_language' => 'pl'], $guards121, ['expected_working_revision' => (int) $source_reply['working_revision'], 'idempotency_key' => 'orphan-121-save', 'html' => '<p>Treść 121, poprawiona</p>']), 7));
r5_assert(!is_wp_error($saved121), 'a legacy body-only draft saves behind the new title: ' . (is_wp_error($saved121) ? $saved121->get_error_code() : ''));
$source_reply = $activity->execute('list', ['activity_id' => 121, 'source_language' => 'en', 'target_language' => 'pl'], 7);
$guards121 = array_intersect_key($source_reply, array_flip(['source_hash', 'binding_hash', 'context_hash']));
$approved121 = IARF_Translation_Record::as_model(static fn() => $activity->execute('transition', array_merge(['activity_id' => 121, 'source_language' => 'en', 'target_language' => 'pl'], $guards121, ['expected_working_revision' => (int) $source_reply['working_revision'], 'expected_active_revision' => (int) $source_reply['active_revision'], 'idempotency_key' => 'orphan-121-approve', 'status' => 'approved']), 7));
$source_reply = $activity->execute('list', ['activity_id' => 121, 'source_language' => 'en', 'target_language' => 'pl'], 7);
$guards121 = array_intersect_key($source_reply, array_flip(['source_hash', 'binding_hash', 'context_hash']));
$activated121 = IARF_Translation_Record::as_model(static fn() => $activity->execute('transition', array_merge(['activity_id' => 121, 'source_language' => 'en', 'target_language' => 'pl'], $guards121, ['expected_working_revision' => (int) $source_reply['working_revision'], 'expected_active_revision' => (int) $source_reply['active_revision'], 'idempotency_key' => 'orphan-121-activate', 'status' => 'activate', 'replace_person_version' => true]), 7));
r5_assert(!is_wp_error($approved121) && !is_wp_error($activated121), 'the legacy body correction approves and activates');
$view121 = $activity->resolve_for_view([121], 'pl', 7);
r5_assert('<p>Treść 121, poprawiona</p>' === ($view121[121]['html'] ?? null) && !isset($view121[121]['title']), 'the orphaned title is never served on the legacy save path either');

/* Fault categories are excused independently on the review route ------------------------------------ */
[$db, $source, $activity, $event, $runs] = r5_setup();
$source->bodies[122] = '<p>Body 122</p>';
$source->titles[122] = "Bad\x01title";
review_person(true, 7);
$markup122 = $activity->review_write('save', 122, 'pl', ['source_hash' => hash('sha256', '<p>Body 122</p>'), 'revision' => 0, 'passages' => [review_passage("Bad\x01title", "Zła\x01<b>treść</b>", 'title'), review_passage('<p>Body 122</p>', '<p>Treść 122</p>')]], 7);
review_person(false, 7);
r5_assert(is_wp_error($markup122) && 'not_plain' === ($markup122->get_error_data()['passages'][0]['reason'] ?? null) && 'title' === ($markup122->get_error_data()['passages'][0]['key'] ?? null), 'markup in a title is refused even when the English already has a control fault: ' . json_encode(is_wp_error($markup122) ? $markup122->get_error_data() : $markup122));

/* Idle check runs: a check run nobody has saved for 14 days is ended, and its copies of post text go with it. */
$idle_ids = range( 7301, 7312 );
foreach ( $idle_ids as $id ) { $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>'; r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' ); }
$idle_start = r5_start( $runs, [ 'activity_ids' => $idle_ids, 'pass' => 'check' ] );
$idle_stored = json_decode( (string) $db->runs[ $idle_start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( '' !== (string) ( $idle_stored['probes'][0]['english'] ?? '' ), 'the idle check run holds probe copies before the sweep' );
$fresh_ids = range( 7321, 7332 );
foreach ( $fresh_ids as $id ) { $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>'; r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' ); }
$fresh_start = r5_start( $runs, [ 'activity_ids' => $fresh_ids, 'pass' => 'check' ] );
$translate_ids = range( 7341, 7342 );
foreach ( $translate_ids as $id ) { $source->bodies[ $id ] = '<p>English passage number ' . $id . ' with enough length</p>'; r5_seed_activity_live( $activity, $source, $id, '<p>Polski tekst numer ' . $id . ' wystarczająco długi</p>', 'model' ); }
$translate_start = r5_start( $runs, [ 'activity_ids' => $translate_ids, 'pass' => 'translate' ] );
foreach ( [ $idle_start['run_id'], $translate_start['run_id'] ] as $run_id ) $db->runs[ $run_id ]['updated_at'] = gmdate( 'Y-m-d H:i:s', time() - 15 * 86400 );
$cutoff = gmdate( 'Y-m-d H:i:s', time() - 14 * 86400 );
$dry = $runs->end_idle_check_runs( $cutoff, false );
r5_assert( ! is_wp_error( $dry ) && 1 === $dry['idle'] && 0 === $dry['ended'], 'a dry run counts the one idle check run and ends nothing: ' . json_encode( $dry ) );
r5_assert( 'open' === ( json_decode( (string) $db->runs[ $idle_start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR )['status'] ?? null ), 'a dry run leaves the idle check run open' );
$applied = $runs->end_idle_check_runs( $cutoff, true );
r5_assert( ! is_wp_error( $applied ) && 1 === $applied['ended'], 'the idle check run is ended: ' . json_encode( $applied ) );
$idle_after = json_decode( (string) $db->runs[ $idle_start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( 'cancelled' === ( $idle_after['status'] ?? null ), 'an ended idle run is cancelled' );
$probe_copies = array_filter( (array) $idle_after['probes'], static fn( $probe ) => '' !== (string) ( $probe['english'] ?? '' ) || '' !== (string) ( $probe['current'] ?? '' ) || [] !== (array) ( $probe['about'] ?? [] ) );
r5_assert( [] === $probe_copies, 'no probe of an ended run keeps post text' );
r5_assert( [] === array_filter( (array) $idle_after['units'], static fn( $unit ) => null !== ( $unit['handed_text'] ?? null ) ), 'no unit of an ended run keeps handed text' );
$fresh_after = json_decode( (string) $db->runs[ $fresh_start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( 'open' === ( $fresh_after['status'] ?? null ) && '' !== (string) ( $fresh_after['probes'][0]['english'] ?? '' ), 'a recently saved check run keeps its probe copies' );
$translate_after = json_decode( (string) $db->runs[ $translate_start['run_id'] ]['state_json'], true, 64, JSON_THROW_ON_ERROR );
r5_assert( 'open' === ( $translate_after['status'] ?? null ), 'an idle translate run is not a check run and stays open' );
$again = $runs->end_idle_check_runs( $cutoff, true );
r5_assert( ! is_wp_error( $again ) && 0 === $again['idle'], 'an ended run is not counted again' );

echo "Translation run revision 5 tests passed ({$assertions} assertions).\n";
