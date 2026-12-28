<?php
/** Pure lean run journal tests. No WordPress installation, SQL server or provider. */
declare(strict_types=1);
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
final class WP_Error {
    public function __construct( private string $code, private string $message = '', private $data = null ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function user_can( int $actor, string $capability ): bool { return ! empty( $GLOBALS['run_admins'][$actor] ) && 'manage_options' === $capability; }
function wp_salt( string $scheme ): string { return $GLOBALS['run_salt']; }
function iarf_network_enabled_registry_languages(): array { return $GLOBALS['run_languages'] ?? [ 'en', 'pl' ]; }
function wp_strip_all_tags( string $value ): string { return trim( strip_tags( $value ) ); }
function get_option( $name, $default = false ) { return $default; }
function apply_filters( $hook, $value, ...$args ) {
    if ( 'iarf_translation_glossary' === $hook && array_key_exists( 'run_glossary', $GLOBALS ) ) return $GLOBALS['run_glossary'];
    if ( 'iarf_network_default_target_language' === $hook ) return $GLOBALS['run_default_target'] ?? $value;
    return $value;
}
final class IARF_Activity_Translation_Schema {
    public static function tables( $db = null ): array { return [ 'runs' => 'test_runs', 'batches' => 'test_batches', 'translations' => 'test_translations' ]; }
    public static function status( $db = null ): array { return [ 'ready' => true, 'enabled' => $GLOBALS['run_enabled'] ]; }
}
final class IARF_Content_Translation_Schema {
    public static function status( $db = null ): array { return [ 'ready' => true, 'enabled' => $GLOBALS['run_event_enabled'] ?? true ]; }
}
final class IARF_Activity_Translation_Content {
    public static function validate( string $source, string $target ): string|WP_Error { return str_contains( $target, '<script' ) ? new WP_Error( 'unsafe_html', '', [ 'status' => 400 ] ) : $target; }
}
final class Run_Test_DB {
    public string $last_error = '';
    public array $rows = [ 'test_runs' => [], 'test_batches' => [] ];
    public bool $fail_write = false;
    public array $queries = [];
    public function prepare( string $query, ...$args ): string { return json_encode( [ $query, $args ], JSON_THROW_ON_ERROR ); }
    public function get_row( string $sql, $mode = null ): ?array {
        [ $query, $args ] = json_decode( $sql, true, 64, JSON_THROW_ON_ERROR );
        $this->queries[] = $query;
        $table = array_shift( $args );
        foreach ( $this->rows[$table] as $row ) {
            if ( str_contains( $query, 'start_key = ' ) ) $match = $row['actor_id'] === $args[0] && $row['resource_key'] === $args[1] && $row['start_key'] === $args[2];
            elseif ( str_contains( $query, 'actor_id = ' ) ) $match = $row['id'] === $args[0] && $row['actor_id'] === $args[1] && $row['resource_key'] === $args[2];
            else $match = $row['id'] === $args[0] && $row['run_id'] === $args[1];
            if ( $match ) return $row;
        }
        return null;
    }
    public function insert( string $table, array $data ): int|false { if ( $this->fail_write ) { $this->last_error = 'injected'; return false; } if ( isset( $this->rows[$table][$data['id']] ) ) return false; $this->rows[$table][$data['id']] = $data; run_retention( $this ); return 1; }
    public function update( string $table, array $data, array $where ): int|false {
        if ( $this->fail_write ) { $this->last_error = 'injected'; return false; }
        foreach ( $this->rows[$table] as &$row ) {
            foreach ( $where as $key => $value ) if ( $row[$key] !== $value ) continue 2;
            $row = array_replace( $row, $data ); run_retention( $this ); return 1;
        }
        return 0;
    }
    public function get_results( string $sql, $mode = null ): ?array {
        [ $query, $args ] = json_decode( $sql, true, 64, JSON_THROW_ON_ERROR );
        $table = array_shift( $args );
        $rows = array_values( $this->rows[$table] ?? [] );
        if ( str_contains( $query, 'actor_id = ' ) ) $rows = array_values( array_filter( $rows, static fn( $row ) => $row['actor_id'] === $args[0] && $row['resource_key'] === $args[1] ) );
        usort( $rows, static fn( $a, $b ) => [ $b['created_at'] ?? '', $b['id'] ] <=> [ $a['created_at'] ?? '', $a['id'] ] );
        $limit = (int) ( $args[count($args) - 2] ?? 0 );
        $offset = (int) ( $args[count($args) - 1] ?? 0 );
        return $limit > 0 ? array_slice( $rows, $offset, $limit ) : $rows;
    }
    public array $locks = [];
    public function get_var( string $sql ) {
        [ $query, $args ] = json_decode( $sql, true, 64, JSON_THROW_ON_ERROR );
        if ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) {
            $name = (string) ( $args[0] ?? '' );
            if ( str_contains( $query, 'RELEASE_LOCK' ) ) { unset( $this->locks[$name] ); return '1'; }
            if ( isset( $this->locks[$name] ) ) return '0';
            $this->locks[$name] = true;
            return '1';
        }
        $table = array_shift( $args );
        $rows = array_values( $this->rows[$table] ?? [] );
        if ( str_contains( $query, 'actor_id = ' ) ) $rows = array_values( array_filter( $rows, static fn( $row ) => $row['actor_id'] === $args[0] && $row['resource_key'] === $args[1] ) );
        return (string) count( $rows );
    }
    public function state( string $table, string $id ): array { return json_decode( $this->rows[$table][$id]['state_json'], true, 64, JSON_THROW_ON_ERROR ); }
    public function mutate( string $table, string $id, callable $callback ): void { $state = $callback( $this->state( $table, $id ) ); $this->rows[$table][$id]['state_json'] = json_encode( $state, JSON_THROW_ON_ERROR ); }
}
final class Run_Test_Domain {
    public array $sources = [];
    public array $heads = [];
    public array $calls = [];
    public array $denied = [];
    public array $person_versions_map = [];
    public array $review_writes = [];
    public int $version_seq = 0;
    public bool $fail_save = false;
    public bool $refuse_person = false;
    public int $depth = 0;
    public function __construct( public Run_Test_DB $db ) {
        for ( $id = 1; $id <= 20; $id++ ) $this->sources[$id] = [ 'activity_id' => $id, 'source_language' => 'en', 'source_hash' => hash( 'sha256', 'source' . $id ), 'source_html' => '<p>Source ' . $id . '</p>', 'binding' => [ 'group_status' => 'private' ], 'binding_hash' => hash( 'sha256', 'private' ), 'context_hash' => hash( 'sha256', 'context' ), 'context' => [ [ 'activity_id' => 100, 'source_hash' => hash( 'sha256', 'root' ), 'html' => '<p>Root context</p>' ] ] ];
    }
    public function guard( array $ids, callable $callback ) {
        run_check( 0 === $this->depth, 'service did not nest an owned transaction' );
        $rows = $this->db->rows; $heads = $this->heads; $this->depth++;
        try { $result = $callback(); } catch ( Throwable $error ) { $this->db->rows = $rows; $this->heads = $heads; throw $error; } finally { $this->depth--; }
        if ( is_wp_error( $result ) ) { $this->db->rows = $rows; $this->heads = $heads; }
        return $result;
    }
    public function run_live_versions( array $ids, string $target ): array {
        $out = [];
        foreach ( $ids as $id ) {
            $live = $this->heads[$id]['active'] ?? null;
            if ( is_array( $live ) && isset( $live['version_id'] ) ) $out[ (string) $id ] = [ 'id' => $live['version_id'], 'machine_check' => $live['machine_check'] ?? null ];
        }
        return $out;
    }
    public function run_person_versions( array $ids, string $target ): array { $out = []; foreach ( $ids as $id ) if ( isset( $this->person_versions_map[$id] ) ) $out[(string) $id] = $this->person_versions_map[$id]; return $out; }
    public function review_write( string $intent, int $id, string $target, array $args, int $actor ) {
        $this->review_writes[] = [ $intent, $args ];
        if ( $this->fail_save ) return new WP_Error( 'translation_database_unavailable', '', [ 'status' => 503 ] );
        $head = $this->heads[$id] ?? [ 'working_revision' => 0, 'active_revision' => 0, 'working' => null, 'active' => null ];
        $source = $this->sources[$id] ?? null;
        if ( null === $source ) return new WP_Error( 'review_not_found', '', [ 'status' => 404 ] );
        if ( ! hash_equals( (string) $source['source_hash'], (string) ( $args['source_hash'] ?? '' ) ) ) return new WP_Error( 'review_source_changed', '', [ 'status' => 409 ] );
        if ( 'check' !== $intent && (int) ( $args['revision'] ?? -1 ) !== (int) $head['working_revision'] + (int) $head['active_revision'] ) return new WP_Error( 'review_conflict', '', [ 'status' => 409 ] );
        $submitted = 'in_review' === (string) ( $head['working']['status'] ?? '' );
        if ( $submitted && 'save' === $intent && empty( $args['may_accept'] ) ) return new WP_Error( 'review_state_invalid', '', [ 'status' => 409 ] );
        if ( $submitted && 'submit' === $intent ) return new WP_Error( 'review_state_invalid', '', [ 'status' => 409 ] );
        $texts = [
            'title' => (string) ( $head['working']['title'] ?? $head['active']['title'] ?? '' ),
            'body' => (string) ( $head['working']['html'] ?? $head['active']['html'] ?? '' ),
        ];
        foreach ( (array) ( $args['passages'] ?? [] ) as $passage ) if ( isset( $texts[ (string) ( $passage['key'] ?? '' ) ] ) ) $texts[ (string) $passage['key'] ] = (string) $passage['text'];
        $has_title = isset( $source['title'] ) && is_string( $source['title'] ) && '' !== $source['title'];
        $unit_hashes = [ 'body' => IARF_Translation_Record::fingerprint( 'html', (string) $source['source_html'] ) ];
        if ( $has_title ) $unit_hashes = [ 'title' => IARF_Translation_Record::fingerprint( 'plain', (string) $source['title'] ) ] + $unit_hashes;
        $digest = IARF_Translation_Record::activity_digest( (string) $source['source_html'], (string) ( $source['title'] ?? '' ) );
        $slot_texts = static fn( array $slot ): array => [ 'title' => (string) ( $slot['title'] ?? '' ), 'body' => (string) ( $slot['html'] ?? '' ) ];
        if ( 'save' === $intent || 'submit' === $intent ) {
            if ( $this->refuse_person && 'save' === $intent ) return new WP_Error( 'review_person_version_present', '', [ 'status' => 409, 'passages' => [ [ 'key' => 'body', 'reason' => 'person_passage' ] ] ] );
            if ( 'save' === $intent && is_array( $head['working'] ?? null ) && $slot_texts( $head['working'] ) === $texts ) {
                // identical save: no-op
            } else {
                $head['working'] = [ 'html' => $texts['body'] ] + ( $has_title ? [ 'title' => $texts['title'] ] : [] ) + [ 'status' => 'submit' === $intent ? 'in_review' : 'draft', 'written_as' => 'model', 'unit_hashes' => $unit_hashes, 'source_digest' => $digest, 'handed_in' => 'submit' === $intent ? [ 'by' => $actor, 'worker' => $args['worker'] ?? null ] : null ];
                $head['working_revision']++;
            }
        } elseif ( 'publish' === $intent ) {
            if ( is_array( $head['active'] ?? null ) && $slot_texts( $head['active'] ) === $texts ) return new WP_Error( 'review_invalid_request', '', [ 'status' => 400, 'fields' => [ 'passages' ] ] );
            $head['active'] = [ 'html' => $texts['body'] ] + ( $has_title ? [ 'title' => $texts['title'] ] : [] ) + [ 'mode' => 'model', 'version_id' => ++$this->version_seq, 'worker' => $args['worker'] ?? null, 'unit_hashes' => $unit_hashes, 'source_digest' => $digest, 'machine_check' => null ];
            $head['active_revision']++;
        } elseif ( 'check' === $intent ) {
            if ( ! is_array( $head['active'] ?? null ) || (int) ( $head['active']['version_id'] ?? 0 ) !== (int) ( $args['version'] ?? 0 ) ) return new WP_Error( 'review_conflict', '', [ 'status' => 409 ] );
            if ( ! empty( $head['active']['machine_check'] ?? null ) || 'model' !== (string) ( $head['active']['mode'] ?? '' ) ) return new WP_Error( 'review_conflict', '', [ 'status' => 409 ] );
            $head['active']['machine_check'] = [ 'note' => $args['note'] ?? '', 'doubts' => $args['doubts'] ?? [], 'worker' => $args['worker'] ?? null ];
            $this->heads[$id] = $head;
            return [ 'result' => 'checked', 'working_revision' => $head['working_revision'], 'active_revision' => $head['active_revision'], 'state' => [ 'working' => $head['working'] ?? null, 'active' => $head['active'] ?? null ] ];
        }
        $this->heads[$id] = $head;
        return [ 'result' => 'saved', 'working_revision' => $head['working_revision'], 'active_revision' => $head['active_revision'], 'state' => [ 'working' => $head['working'] ?? null, 'active' => $head['active'] ?? null ] ];
    }
    public function execute( string $action, array $args, int $actor ) {
        $this->calls[] = [ $action, $args, $actor ];
        if ( 'sources' === $action ) {
            $units = []; $errors = [];
            foreach ( $args['activity_ids'] as $id ) {
                $item = $this->execute( 'list', [ 'activity_id' => $id ], $actor );
                if ( is_wp_error( $item ) ) { if ( $item->get_error_data()['status'] >= 500 ) return $item; $errors[$id] = [ 'code' => 'source_unavailable', 'status' => 404 ]; } else $units[$id] = $item;
            }
            return [ 'units' => $units, 'errors' => $errors ];
        }
        $id = $args['activity_id'];
        if ( $this->refuse_person && 'save_draft' === $action ) return new WP_Error( 'translation_person_version_present', '', [ 'status' => 409, 'passages' => [ 'body' ] ] );
        if ( isset( $this->denied[$id] ) ) return new WP_Error( 'source_denied', '', [ 'status' => $this->denied[$id] ] );
        if ( 'list' === $action ) return $this->sources[$id] + [ 'translations' => isset( $this->heads[$id] ) ? [ 'pl' => $this->heads[$id] ] : [], 'working_revision' => $this->heads[$id]['working_revision'] ?? 0, 'active_revision' => $this->heads[$id]['active_revision'] ?? 0 ];
        if ( $this->fail_save ) return new WP_Error( 'translation_database_unavailable', '', [ 'status' => 503 ] );
        $head = $this->heads[$id] ?? [ 'working_revision' => 0, 'active_revision' => 0 ];
        if ( 'save_draft' === $action ) { $head['working_revision']++; $head['html'] = $args['html']; }
        else { run_check( 'validated_private_run' === $args['activation_policy'], 'activation missing trusted policy' ); run_check( ! empty( $args['run_id'] ) && ! empty( $args['batch_id'] ), 'activation missing provenance identities' ); $head['active_revision']++; }
        $this->heads[$id] = $head;
        return $head;
    }
}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/translation-v1/class-translation-contract-v1.php';
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/localization/class-translation-run-service.php';
function run_check( bool $condition, string $message ): void { if ( ! $condition ) throw new RuntimeException( $message ); }
function run_retention( Run_Test_DB $db ): void {
    foreach ( $db->rows as $rows ) foreach ( $rows as $row ) {
        $json = $row['state_json'];
        foreach ( [ '<p>Source 1</p>', '<p>Source 2</p>', '<p>Root context</p>', '<p>Polski tekst</p>', '"source_html"', '"manifest"', '"instructions"' ] as $text ) run_check( ! str_contains( $json, $text ), 'journal persisted private HTML: ' . $text );
    }
}
function run_error( $value, string $reason ): void { run_check( is_wp_error( $value ) && $value->get_error_code() === 'translation_run_' . $reason, 'expected ' . $reason . ', got ' . json_encode( $value ) ); }
function run_setup(): array {
    $GLOBALS['run_admins'] = [ 1 => true, 2 => true ];
    $GLOBALS['run_salt'] = str_repeat( 'salt', 16 );
    $GLOBALS['run_enabled'] = true;
    $GLOBALS['run_event_enabled'] = true;
    unset( $GLOBALS['run_glossary'], $GLOBALS['run_languages'] );
    // The site names Polish as the target of a request that names none.
    $GLOBALS['run_default_target'] = 'pl';
    $db = new Run_Test_DB();
    $domain = new Run_Test_Domain( $db );
    return [ $db, $domain, new IARF_Translation_Run_Service( $db, $domain, $domain ) ];
}
function run_start( $service, array $extra = [] ): array {
    $result = $service->execute( 'start', $extra + [ 'activity_ids' => [ 1, 2 ], 'idempotency_key' => 'start' ], 1, 'resource-a' );
    run_check( ! is_wp_error( $result ), 'start failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
    return $result;
}
function run_claim( $service, array $start, string $key = 'claim', array $extra = [] ): array {
    $result = $service->execute( 'claim', $extra + [ 'run_id' => $start['run_id'], 'idempotency_key' => $key ], 1, 'resource-a' );
    run_check( ! is_wp_error( $result ), 'claim failed: ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
    return $result;
}
function run_args( array $packet, string $key ): array { return [ 'run_id' => $packet['run_id'], 'batch_id' => $packet['batch_id'], 'lease_token' => $packet['lease_token'], 'idempotency_key' => $key ]; }
function run_result( array $packet ): array { return [ 'kind' => 'activity_body_translation', 'items' => array_map( static fn( $unit ) => [ 'unit_id' => $unit['unit_id'], 'text' => '<p>Polski tekst</p>' ], $packet['units'] ) ]; }
function run_next( array $reply ): array { return [ 'run_id' => (string) $reply['run_id'] ] + (array) $reply['next']; }
function run_submit( $service, array $packet, string $key, array $result, array $extra = [] ) {
    return $service->execute( 'submit', $extra + run_args( $packet, $key ) + [ 'result' => $result ], 1, 'resource-a' );
}
function run_reflect( $service, string $method, ...$args ) { return ( new ReflectionMethod( $service, $method ) )->invoke( $service, ...$args ); }

/* A site that names no default target: a start must name its target -------- */
[ $db, $domain, $service ] = run_setup();
unset( $GLOBALS['run_default_target'] );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1, 2 ], 'idempotency_key' => 'no-target' ], 1, 'resource-a' ), 'invalid_request' );
$named = $service->execute( 'start', [ 'activity_ids' => [ 1, 2 ], 'target_language' => 'pl', 'idempotency_key' => 'named-target' ], 1, 'resource-a' );
run_check( ! is_wp_error( $named ) && 'pl' === $db->state( 'test_runs', $named['run_id'] )['lean']['target_language'], 'a start that names its target needs no default' );

/* The frozen lean run, its first packet and an exact replay ---------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$state = $db->state( 'test_runs', $start['run_id'] );
run_check( [ 'profile' => 'lean', 'pass' => 'translate', 'max_units' => 32, 'source_language' => 'en', 'target_language' => 'pl', 'glossary' => [] ] === $state['lean'], 'the run freezes its lean options: ' . json_encode( $state['lean'] ) );
run_check( '6e5bf32ade7f24e47d3732bf7894d63a4e52a6e8daf2d16a2a4ca96c23cf11d7' === $state['protocol_hash'], 'the lean activity protocol hash is pinned: ' );
run_check( $start['protocol_hash'] === $state['protocol_hash'], 'start names the frozen protocol' );
run_check( 32 === $state['limits']['max_units'] && 65536 === $state['limits']['max_packet_bytes'] && 32768 === $state['limits']['max_source_bytes'], 'the contract limits are frozen in the run state' );
run_check( isset( $start['next']['manifest'] ) && $start['next']['manifest']['protocol_hash'] === $start['protocol_hash'], 'start claims the first packet with its manifest' );
run_check( ! isset( $start['next']['run_id'] ), 'the handed-out packet takes run_id from its parent reply' );
run_check( ! isset( $start['next_action'] ) && ! isset( $start['next_error'] ), 'a handed-out packet omits next_action and next_error' );
$packet = run_next( $start );
run_check( [ 'unit_id', 'text', 'about' ] === array_keys( $packet['units'][0] ), 'a lean activity unit carries text and about' );
run_check( [ 'activity_id', 'html' ] === array_keys( $packet['context'][0] ) && 100 === $packet['context'][0]['activity_id'], 'context entries carry identity and text only, in recorded order' );
foreach ( [ 'source_kind', 'source_language', 'target_language', 'intent', 'limits', 'omissions', 'recovery', 'manifest_hash' ] as $legacy_key ) run_check( ! array_key_exists( $legacy_key, $packet ), 'packet still carries ' . $legacy_key );
run_check( 'lean' === $packet['profile'] && $packet['protocol_hash'] === $start['protocol_hash'], 'the packet names its manifest by protocol hash' );
run_retention( $db );
run_check( ! str_contains( json_encode( $db->rows ), $packet['lease_token'] ), 'lease secret persisted' );
$replayed_start = run_start( $service );
$d = 0; $ja = json_encode( $start ); $jb = json_encode( $replayed_start ); while ( isset( $ja[$d], $jb[$d] ) && $ja[$d] === $jb[$d] ) $d++;
run_check( $start === $replayed_start, 'a start replay returns the same summary and the same next while leased: first diff at ' . $d . ': ' . substr( $ja, max( 0, $d - 60 ), 160 ) . ' ||| ' . substr( $jb, max( 0, $d - 60 ), 160 ));
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'idempotency_key' => 'start' ], 1, 'resource-a' ), 'idempotency_conflict' );
run_error( $service->execute( 'status', [ 'run_id' => $start['run_id'] ], 2, 'resource-a' ), 'not_found' );
run_error( $service->execute( 'status', [ 'run_id' => $start['run_id'] ], 1, 'resource-b' ), 'not_found' );
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'second' ], 1, 'resource-a' ), 'lease_held' );

$get = $service->execute( 'get_batch', run_args( $packet, 'get' ) + [ 'known_manifest_hash' => $start['protocol_hash'] ], 1, 'resource-a' );
run_check( ! is_wp_error( $get ) && isset( $get['manifest'] ) && $get['manifest']['protocol_hash'] === $start['protocol_hash'], 'get_batch always returns the manifest' );
$full = $service->execute( 'get_batch', run_args( $packet, 'full' ), 1, 'resource-a' );
run_check( ! is_wp_error( $full ) && $full === $service->execute( 'get_batch', run_args( $packet, 'full' ), 1, 'resource-a' ), 'recovery replays unchanged' );
$renew = $service->execute( 'renew', run_args( $packet, 'renew' ), 1, 'resource-a' );
run_check( ! is_wp_error( $renew ) && $renew === $service->execute( 'renew', run_args( $packet, 'renew' ), 1, 'resource-a' ), 'renew replays unchanged' );
$wrong = run_args( $packet, 'wrong' ); $wrong['lease_token'] = str_repeat( '0', 64 );
run_error( $service->execute( 'renew', $wrong, 1, 'resource-a' ), 'lease_lost' );

/* Manifest acknowledgement only on an exact hash -------------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
run_check( ! isset( $start['next'] ) && 'claim' === $start['next_action'], 'claim:false hands out nothing but asks for a claim' );
$status = $service->execute( 'status', [ 'run_id' => $start['run_id'] ], 1, 'resource-a' );
run_check( 'claim' === $status['next_action'] && null === $status['batch_id'], 'status asks for a claim while units are pending' );
$claimed = run_claim( $service, $start, 'first' );
run_check( isset( $claimed['manifest'] ), 'a claim without the hash carries the manifest' );
run_error( $service->execute( 'submit', run_args( $claimed, 'not-yet' ) + [ 'result' => [] ], 1, 'resource-a' ), 'invalid_result' );
$release = $service->execute( 'release', run_args( $claimed, 'release-first' ), 1, 'resource-a' );
run_check( ! is_wp_error( $release ), 'release before re-claim' );
$compact = run_claim( $service, $start, 'second', [ 'known_manifest_hash' => $start['protocol_hash'] ] );
run_check( ! isset( $compact['manifest'] ), 'the exact known hash omits the manifest' );
run_check( $compact === run_claim( $service, $start, 'second', [ 'known_manifest_hash' => $start['protocol_hash'] ] ), 'a claim replay keeps the compactness it had' );
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'second', 'known_manifest_hash' => str_repeat( '0', 64 ) ], 1, 'resource-a' ), 'idempotency_conflict' );
$service->execute( 'release', run_args( $compact, 'release-second' ), 1, 'resource-a' );
$wrong_hash = run_claim( $service, $start, 'third', [ 'known_manifest_hash' => str_repeat( '0', 64 ) ] );
run_check( isset( $wrong_hash['manifest'] ), 'a non-exact hash still carries the manifest' );

/* Submit: both result forms, problems, next packet, replay ----------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'max_units' => 2, 'activity_ids' => [ 1, 2, 3 ] ] );
run_check( 2 === count( $start['next']['units'] ), 'the owner ceiling shapes the first packet' );
$receipt = run_submit( $service, run_next( $start ), 'submit-first', run_result( run_next( $start ) ) );
run_check( ! is_wp_error( $receipt ) && 'accepted' === $receipt['status'], 'a submit is accepted' );
run_check( isset( $receipt['next'] ), 'the submit reply hands out the next packet' );
run_check( ! isset( $receipt['next']['manifest'] ), 'the next packet omits the manifest the submitter already holds' );
foreach ( [ 'outcomes', 'atomicity', 'summary', 'problems' ] as $legacy_key ) run_check( ! array_key_exists( $legacy_key, $receipt ), 'submit still carries ' . $legacy_key );
run_check( 2 === $receipt['counts']['saved'] && 'open' === $receipt['run_status'], 'submit counts its saves and reports the run after the follow-up claim' );
run_check( 1 === count( $receipt['next']['units'] ) && 'activity:3:body' === $receipt['next']['units'][0]['unit_id'], 'the follow-up claim takes the remaining unit' );
$replay = run_submit( $service, run_next( $start ), 'submit-first', run_result( run_next( $start ) ) );
run_check( $replay === $receipt, 'a submit replay returns its receipt and the same next' );
run_retention( $db );
run_check( 1 === $domain->heads[1]['working_revision'], 'a submit replay did not reapply targets' );
run_error( $service->execute( 'submit', run_args( run_next( $start ), 'submit-first' ) + [ 'result' => [ 'kind' => 'activity_body_translation', 'items' => [] ] ], 1, 'resource-a' ), 'idempotency_conflict' );
$wrapped = run_submit( $service, run_next( $receipt ), 'submit-wrapped', [ 'result' => run_result( run_next( $receipt ) ) ] );
run_check( ! is_wp_error( $wrapped ) && 3 === $wrapped['counts']['saved'], 'the manifest-wrapped result form is unwrapped and accepted' );
run_check( 'none' === $wrapped['next_action'] && ! isset( $wrapped['next'] ) && 'completed' === $wrapped['run_status'], 'the last submit completes the run and asks for nothing' );

[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$result = run_result( run_next( $start ) );
$result['items'][1]['text'] = '<p>Polski</p><script>unsafe</script>';
$partial = run_submit( $service, run_next( $start ), 'submit-problems', $result );
run_check( ! is_wp_error( $partial ), 'a partially refused submit is still accepted' );
run_check( 1 === count( $partial['problems'] ) && 'activity:2:body' === $partial['problems'][0]['unit_id'] && 'skeleton' === $partial['problems'][0]['reason'], 'problems name only the units that were not saved' );
run_check( 1 === $partial['counts']['saved'] && 1 === $partial['counts']['leased'] && 'open' === $partial['run_status'], 'a problem unit goes back for another offer, not partial' );
run_check( isset( $partial['next'] ) && 'activity:2:body' === $partial['next']['units'][0]['unit_id'], 'the problem unit is offered again in the next packet' );
$detail = $service->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 1, 'resource-a' );
run_check( isset( $detail['units'] ) && 2 === count( $detail['units'] ) && 'saved' === $detail['units'][0]['status'], 'status detail lists the units' );
run_check( 'skeleton' === $detail['units'][1]['reason'], 'status detail carries a not-saved reason' );

$plain = $service->execute( 'status', [ 'run_id' => $start['run_id'] ], 1, 'resource-a' );
run_check( ! isset( $plain['units'] ), 'status without detail stays compact' );
run_check( $plain['counts'] === $detail['counts'] && $plain['next_action'] === $detail['next_action'], 'detail changes no other field' );
/* A run's save over a person's text ends with the run's own reason ---------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'activity_ids' => [ 1 ] ] );
$packet = run_next( $start );
$domain->refuse_person = true;
$refused = run_submit( $service, $packet, 'submit-person-version', run_result( $packet ) );
run_check( ! is_wp_error( $refused ) && 1 === ( $refused['counts']['skipped'] ?? 0 ), 'a run save over a person\'s text ends skipped person_version: ' . ( is_wp_error( $refused ) ? $refused->get_error_code() : json_encode( $refused ) ) );
$refused_detail = $service->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 1, 'resource-a' );
run_check( 'person_version' === ( $refused_detail['units'][0]['reason'] ?? null ), 'the skipped unit names person_version' );
$domain->refuse_person = false;

[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$quiet = run_submit( $service, run_next( $start ), 'submit-quiet', run_result( run_next( $start ) ), [ 'claim_next' => false ] );
run_check( ! is_wp_error( $quiet ) && ! isset( $quiet['next'] ) && ! isset( $quiet['next_action'] ), 'claim_next:false claims nothing' );
run_check( 'completed' === $quiet['run_status'], 'claim_next:false still reports the run status' );

/* Context drift before planning is taken as it is now (defect 3) ----------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'max_units' => 2, 'activity_ids' => [ 1, 2, 3 ] ] );
$domain->sources[3]['context_hash'] = hash( 'sha256', 'drifted before submit' );
$drifted = run_submit( $service, run_next( $start ), 'submit-drift-next', run_result( run_next( $start ) ) );
run_check( ! is_wp_error( $drifted ), 'a submit with a drifted next unit is still accepted' );
run_check( 'open' === $drifted['run_status'] && isset( $drifted['next'] ) && 'activity:3:body' === $drifted['next']['units'][0]['unit_id'], 'the next unit is planned against the English as it is now' );
run_check( 2 === $drifted['counts']['saved'] && 1 === $drifted['counts']['leased'], 'the submit reply counts the follow-up claim' );
$drifted_status = $service->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 1, 'resource-a' );
run_check( 'leased' === $drifted_status['units'][2]['status'], 'the replanned unit is leased, not retired' );

/* Status, cancel and the replay after the lease moved on ------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$receipt = run_submit( $service, run_next( $start ), 'submit-done', run_result( run_next( $start ) ) );
run_check( 'completed' === $receipt['run_status'] && 'none' === $receipt['next_action'], 'a completed run asks for nothing' );
$after = run_start( $service );
run_check( ! isset( $after['next'] ) && 'none' === $after['next_action'] && ! isset( $after['next_error'] ), 'a start replay hands out nothing once its lease was submitted' );
$cancel = $service->execute( 'cancel', [ 'run_id' => $start['run_id'] ], 1, 'resource-a' );
run_check( 'completed' === $cancel['status'] && 'none' === $cancel['next_action'] && ! isset( $cancel['units'] ), 'cancelling a finished run leaves it completed' );
run_check( $cancel === $service->execute( 'cancel', [ 'run_id' => $start['run_id'] ], 1, 'resource-a' ), 'cancel replays unchanged' );
$after_cancel_claim = $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'after-cancel' ], 1, 'resource-a' );
run_check( ! is_wp_error( $after_cancel_claim ) && 'completed' === $after_cancel_claim['status'], 'a claim on a completed run answers its summary' );

/* A run without frozen lean options answers status and cancel only -------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$db->mutate( 'test_runs', $start['run_id'], static function ( $run ) { unset( $run['v2'], $run['lean'], $run['protocol_hash'], $run['limits'] ); return $run; } );
$legacy_status = $service->execute( 'status', [ 'run_id' => $start['run_id'], 'detail' => true ], 1, 'resource-a' );
run_check( ! is_wp_error( $legacy_status ) && null === $legacy_status['protocol_hash'] && 'none' === $legacy_status['next_action'], 'a legacy run answers status without a protocol' );
run_check( isset( $legacy_status['units'] ), 'a legacy run still answers status detail' );
run_check( 'cancelled' === $service->execute( 'cancel', [ 'run_id' => $start['run_id'] ], 1, 'resource-a' )['status'], 'a legacy run answers cancel' );
$uuid = '00000000-0000-4000-8000-000000000000';
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'legacy-claim' ], 1, 'resource-a' ), 'protocol_changed' );
run_error( $service->execute( 'get_batch', [ 'run_id' => $start['run_id'], 'batch_id' => $start['next']['batch_id'], 'lease_token' => $start['next']['lease_token'], 'idempotency_key' => 'legacy-get' ], 1, 'resource-a' ), 'protocol_changed' );
run_error( $service->execute( 'submit', [ 'run_id' => $start['run_id'], 'batch_id' => $start['next']['batch_id'], 'lease_token' => $start['next']['lease_token'], 'idempotency_key' => 'legacy-submit', 'result' => run_result( $start['next'] ) ], 1, 'resource-a' ), 'protocol_changed' );
run_check( [] === $domain->heads, 'a legacy run never reaches a target' );

/* The owner ceiling: default, lowering and bounds ------------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'activity_ids' => range( 1, 5 ) ] );
run_check( 5 === count( $start['next']['units'] ) && 32 === $db->state( 'test_runs', $start['run_id'] )['lean']['max_units'], 'max_units defaults to the owner ceiling' );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'max_units' => 0, 'idempotency_key' => 'units-zero' ], 1, 'resource-a' ), 'invalid_request' );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'max_units' => 33, 'idempotency_key' => 'units-high' ], 1, 'resource-a' ), 'invalid_request' );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'max_units' => '2', 'idempotency_key' => 'units-string' ], 1, 'resource-a' ), 'invalid_request' );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'limits' => [ 'max_units' => 2 ], 'idempotency_key' => 'units-limits' ], 1, 'resource-a' ), 'invalid_request' );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'max_units' => 1, 'idempotency_key' => 'start' ], 1, 'resource-a' ), 'idempotency_conflict' );
$lowered = run_start( $service, [ 'max_units' => 1, 'activity_ids' => [ 1, 2, 3 ], 'idempotency_key' => 'lowered' ] );
run_check( 1 === count( $lowered['next']['units'] ) && 1 === $lowered['counts']['leased'] && 2 === $lowered['counts']['pending'], 'a lowered ceiling leaves the rest pending' );
$next = run_submit( $service, run_next( $lowered ), 'lowered-first', run_result( run_next( $lowered ) ) );
run_check( ! is_wp_error( $next ) && 1 === count( $next['next']['units'] ), 'a lowered ceiling applies to every packet' );

/* Glossary: frozen from the filter, refused when invalid ------------------- */
[ $db, $domain, $service ] = run_setup();
$GLOBALS['run_glossary'] = [ [ 'source' => 'Network', 'target' => 'Sieć' ] ];
$start = run_start( $service );
$state = $db->state( 'test_runs', $start['run_id'] );
run_check( [ [ 'source' => 'Network', 'target' => 'Sieć' ] ] === $state['lean']['glossary'], 'the glossary filter is frozen into the run' );
run_check( $state['protocol_hash'] !== '6e5bf32ade7f24e47d3732bf7894d63a4e52a6e8daf2d16a2a4ca96c23cf11d7', 'the glossary is part of the protocol hash' );
$glossary_packet = run_next( $start );
run_check( isset( $glossary_packet['manifest']['glossary'] ) && 'Sieć' === $glossary_packet['manifest']['glossary'][0]['target'], 'the packet manifest carries the frozen glossary' );
$GLOBALS['run_glossary'] = [ [ 'source' => 'Changed', 'target' => 'Zmienione' ] ];
$after = $service->execute( 'get_batch', run_args( $glossary_packet, 'glossary-get' ), 1, 'resource-a' );
run_check( ! is_wp_error( $after ) && $after['manifest'] === $glossary_packet['manifest'] && $after['units'] === $glossary_packet['units'], 'a later filter change leaves the frozen manifest and packets unchanged' );
$GLOBALS['run_glossary'] = [ [ 'source' => 'Network' ] ];
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'idempotency_key' => 'glossary-invalid' ], 1, 'resource-a' ), 'glossary_invalid' );
$GLOBALS['run_glossary'] = [ [ 'source' => 'Same', 'target' => 'One' ], [ 'source' => 'same', 'target' => 'Two' ] ];
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'idempotency_key' => 'glossary-duplicate' ], 1, 'resource-a' ), 'glossary_invalid' );
$GLOBALS['run_glossary'] = 'not a list';
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'idempotency_key' => 'glossary-shape' ], 1, 'resource-a' ), 'glossary_invalid' );
run_check( 1 === count( $db->rows['test_runs'] ), 'a refused glossary persisted no run' );
unset( $GLOBALS['run_glossary'] );

/* Partitioning against the contract budgets ------------------------------- */
[ $db, $domain, $service ] = run_setup();
$domain->sources[1]['context'] = [ [ 'activity_id' => 100, 'source_hash' => hash( 'sha256', 'huge' ), 'html' => str_repeat( 'c', 70000 ) ] ];
$start = run_start( $service );
run_check( 2 === count( $start['next']['units'] ), 'a long context no longer refuses its own unit' );
run_check( in_array( 'context', (array) ( $start['next']['trimmed'] ?? [] ), true ), 'the packet cuts the long context' );

[ $db, $domain, $service ] = run_setup();
$domain->sources[1]['source_html'] = str_repeat( 'ą', 16385 );
$start = run_start( $service );
$unit = $db->state( 'test_runs', $start['run_id'] )['units']['1:body'];
run_check( 'failed' === $unit['status'] && 'too_large' === $unit['reason'], 'a unit over its source budget ends failed too_large' );
run_check( 1 === $start['counts']['failed'] && 1 === count( $start['next']['units'] ), 'an over-budget unit leaves the rest claimable' );

[ $db, $domain, $service ] = run_setup();
$domain->denied[2] = 404;
$start = run_start( $service );
run_check( 1 === $start['skipped_count'] && 'unsupported' === $start['skipped'][0]['reason'], 'start names the items it skipped when it opened' );
run_check( 1 === count( $start['next']['units'] ) && 'activity:1:body' === $start['next']['units'][0]['unit_id'], 'a refused unit is never exported' );

[ $db, $domain, $service ] = run_setup();
$domain->sources[1]['source_html'] = str_repeat( 'a', 30000 );
$domain->sources[2]['source_html'] = str_repeat( 'a', 30000 );
$domain->sources[3]['source_html'] = str_repeat( 'a', 30000 );
$start = run_start( $service, [ 'activity_ids' => [ 1, 2, 3 ] ] );
run_check( 2 === count( $start['next']['units'] ), 'the packet byte budget keeps packets inside the contract' );

/* A batch that still cannot be packed gives up its units ------------------ */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
[ $summary, $manifest ] = $domain->guard( [ 1, 2 ], static function () use ( $service, $start ) {
    $adapter = run_reflect( $service, 'adapter', 'activity' );
    $run = run_reflect( $service, 'read_run', $start['run_id'], 1, 'resource-a', true );
    $manifest = run_reflect( $service, 'manifest_for_run', $run, $adapter );
    // A stricter packet budget than the public start can ask for: the service
    // must still refuse the batch it cannot pack, unit by unit.
    $manifest['limits']['max_packet_bytes'] = 64;
    return [ run_reflect( $service, 'claim', $run, [ 'idempotency_key' => 'too-large' ], $adapter, $manifest ), $manifest ];
} );
run_check( ! is_wp_error( $summary ) && 'partial' === $summary['status'] && 2 === $summary['counts']['failed'], 'an unpackable selection gives up its units' );
$stored = $db->state( 'test_runs', $start['run_id'] );
foreach ( $stored['units'] as $unit ) run_check( 'too_large' === $unit['reason'], 'the unpackable units report too_large' );

/* Drift, rotations, failures and authority -------------------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$packet = run_next( $start );
$domain->sources[1]['source_html'] = '<p>Edited authoritative body</p>';
$domain->sources[1]['source_hash'] = hash( 'sha256', $domain->sources[1]['source_html'] );
run_error( $service->execute( 'get_batch', run_args( $packet, 'edited-source' ), 1, 'resource-a' ), 'source_drift' );

[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$GLOBALS['run_salt'] = str_repeat( 'changed', 16 );
run_error( $service->execute( 'get_batch', run_args( run_next( $start ), 'rotation' ), 1, 'resource-a' ), 'lease_recovery_required' );
run_error( $service->execute( 'submit', run_args( run_next( $start ), 'rotation-submit' ) + [ 'result' => run_result( run_next( $start ) ) ], 1, 'resource-a' ), 'lease_recovery_required' );

[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$domain->fail_save = true;
$failed = run_submit( $service, run_next( $start ), 'dbfailure', run_result( run_next( $start ) ) );
run_check( ! is_wp_error( $failed ) && 2 === count( $failed['problems'] ?? [] ) && 'server_error' === $failed['problems'][0]['reason'], 'a server error writing an item sends its units back as problems' );
run_check( [] === $domain->heads, 'infrastructure failure writes no target' );
$domain->fail_save = false;
$packet2 = run_next( $failed );
$db->fail_write = true;
$journal_rows = $db->rows;
$failed = run_submit( $service, $packet2, 'journalfailure', run_result( $packet2 ) );
run_check( is_wp_error( $failed ) && $journal_rows === $db->rows, 'journal failure leaves the journal unchanged for a replay' );
$db->fail_write = false;
$replayed = run_submit( $service, $packet2, 'journalfailure', run_result( $packet2 ) );
run_check( ! is_wp_error( $replayed ) && [] === ( $replayed['problems'] ?? [] ) && 2 === ( $replayed['counts']['saved'] ?? 0 ), 'a replay after a failed journal apply ends every unit as written, with no problem: ' . ( is_wp_error( $replayed ) ? $replayed->get_error_code() . json_encode( $replayed->get_error_data() ) : json_encode( $replayed ) ) );
run_check( 1 === $domain->heads[1]['working_revision'] && 1 === $domain->heads[2]['working_revision'], 'the replay made no second write' );

[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$domain->heads[1] = [ 'working_revision' => 4, 'active_revision' => 2 ];
$domain->sources[2]['context_hash'] = hash( 'sha256', 'edited context' );
$conflicted = run_submit( $service, run_next( $start ), 'drift', run_result( run_next( $start ) ) );
run_check( ! is_wp_error( $conflicted ) && [] === ( $conflicted['problems'] ?? [] ), 'a head moved before hand-in is written at its fresh revision, and context drift is replanned' );
run_check( 5 === $domain->heads[1]['working_revision'], 'the write landed on the fresh head revision' );

[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$GLOBALS['run_admins'][1] = false;
run_error( $service->execute( 'status', [ 'run_id' => $start['run_id'] ], 1, 'resource-a' ), 'forbidden' );
$GLOBALS['run_admins'][1] = true;

/* Output budget, invalid coverage and key grammar ------------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$huge = [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:1:body', 'text' => str_repeat( 'a', 262145 ) ], [ 'unit_id' => 'activity:2:body', 'text' => '<p>Ok</p>' ] ] ];
$oversize = run_submit( $service, run_next( $start ), 'oversize', $huge );
run_check( is_wp_error( $oversize ) && 413 === (int) $oversize->get_error_data()['status'], 'an oversized result is refused before parsing' );
run_error( $service->execute( 'submit', run_args( run_next( $start ), 'bad-coverage' ) + [ 'result' => [ 'kind' => 'activity_body_translation', 'items' => [ [ 'unit_id' => 'activity:1:body', 'text' => '<p>One</p>' ] ] ] ], 1, 'resource-a' ), 'invalid_result' );
run_error( $service->execute( 'submit', run_args( run_next( $start ), 'bad-kind' ) + [ 'result' => [ 'kind' => 'cal_event_translation', 'items' => [] ] ], 1, 'resource-a' ), 'invalid_result' );
run_check( [] === $domain->heads, 'an invalid result never reaches a target' );

[ $db, $domain, $service ] = run_setup();
foreach ( [ '', ' ', 'has space', "line\nbreak", 'żółć', str_repeat( 'x', 129 ), "\x7f" ] as $key ) run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'idempotency_key' => $key ], 1, 'resource-a' ), 'invalid_idempotency_key' );
run_check( [] === $db->rows['test_runs'], 'invalid keys persisted a run' );
run_start( $service, [ 'idempotency_key' => '!~ASCII:valid' ] );

/* Event kinds keep their own gate and lease semantics --------------------- */
[ $db, $domain, $service ] = run_setup();
$GLOBALS['run_event_enabled'] = false;
run_error( $service->execute( 'start', [ 'source_kind' => 'cal_event', 'event_ids' => [ 10 ], 'source_language' => 'en', 'target_language' => 'pl', 'idempotency_key' => 'event-off' ], 1, 'resource-a' ), 'unavailable' );
$GLOBALS['run_event_enabled'] = true;
run_error( $service->execute( 'start', [ 'source_kind' => 'cal_event', 'event_ids' => [ 10 ], 'source_language' => 'en', 'target_language' => 'pl', 'intent' => 'activate_private', 'idempotency_key' => 'event-intent' ], 1, 'resource-a' ), 'invalid_intent' );

/* Overview takes a selector ------------------------------------------------ */
[ $db, $domain, $service ] = run_setup();
run_check( 'translation_kinds_required' === $service->execute( 'overview', [ 'target_language' => 'pl' ], 1, 'resource-a' )->get_error_code(), 'overview without kinds answers translation_kinds_required' );
run_error( $service->execute( 'overview', [ 'kinds' => [ 'activity' ], 'states' => [ 'missing' ], 'since' => '2026-13-40', 'target_language' => 'pl' ], 1, 'resource-a' ), 'invalid_request' );
run_error( $service->execute( 'overview', [ 'kinds' => [ 'activity' ], 'states' => [ 'missing' ] ], 1, 'resource-a' ), 'invalid_request' );

/* The run's own state survives later settings and summaries -------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service );
$GLOBALS['run_glossary'] = [ [ 'source' => 'Broken' ] ];
$replayed = $service->execute( 'start', [ 'activity_ids' => [ 1, 2 ], 'idempotency_key' => 'start' ], 1, 'resource-a' );
run_check( ! is_wp_error( $replayed ) && $replayed['run_id'] === $start['run_id'], 'a start replay ignores a now-invalid glossary filter: ' . ( is_wp_error( $replayed ) ? $replayed->get_error_code() : '' ) );
unset( $GLOBALS['run_glossary'] );
$GLOBALS['run_languages'] = [ 'en' ];
$replayed = $service->execute( 'start', [ 'activity_ids' => [ 1, 2 ], 'idempotency_key' => 'start' ], 1, 'resource-a' );
run_check( ! is_wp_error( $replayed ) && $replayed['run_id'] === $start['run_id'], 'a start replay ignores a now-disabled target language' );
run_error( $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'target_language' => 'pl', 'idempotency_key' => 'disabled-target' ], 1, 'resource-a' ), 'invalid_request' );
$GLOBALS['run_languages'] = [ 'en', 'pl' ];

/* A unit's source budget is its text, not its JSON escaping --------------- */
[ $db, $domain, $service ] = run_setup();
$domain->sources[1]['source_html'] = str_repeat( '"', 20000 );
$start = run_start( $service, [ 'activity_ids' => [ 1 ] ] );
run_check( isset( $start['next']['units'][0] ) && str_repeat( '"', 20000 ) === $start['next']['units'][0]['text'], 'a quote-heavy unit inside its text budget is packed' );
run_check( 0 === $start['counts']['failed'], 'JSON escaping is not charged to the source text budget' );

/* A claim replay reports the batch's current expiry ---------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
$first = run_claim( $service, $start, 'expiry' );
$claim_key = hash( 'sha256', 'expiry' );
$db->mutate( 'test_batches', $first['batch_id'], static function ( $batch ) { $batch['expires_at'] = time() + 60; return $batch; } );
$db->mutate( 'test_runs', $start['run_id'], static function ( $run ) use ( $claim_key ) { $run['claims'][ $claim_key ]['expires_at'] = time() + 60; return $run; } );
$renewed = $service->execute( 'renew', run_args( $first, 'expiry-renew' ), 1, 'resource-a' );
run_check( ! is_wp_error( $renewed ), 'renew extends the shortened lease' );
$replay = run_claim( $service, $start, 'expiry' );
run_check( $replay['expires_at'] === $renewed['expires_at'] && $replay['expires_at'] > time() + 600, 'a claim replay reports the renewed batch expiry' );

/* A claim replay never reaches a newer lease generation ------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
$first = run_claim( $service, $start, 'generation-first' );
$service->execute( 'release', run_args( $first, 'generation-release' ), 1, 'resource-a' );
$second = run_claim( $service, $start, 'generation-second' );
run_check( $second['batch_id'] === $first['batch_id'] && $second['lease_token'] !== $first['lease_token'], 'a new claim key re-leases the same batch' );
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'generation-first' ], 1, 'resource-a' ), 'stale_retry' );

/* An altered frozen manifest is refused on claim -------------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
$db->mutate( 'test_runs', $start['run_id'], static function ( $run ) { $run['protocol_hash'] = str_repeat( 'f', 64 ); return $run; } );
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'altered-hash' ], 1, 'resource-a' ), 'protocol_changed' );
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
$db->mutate( 'test_runs', $start['run_id'], static function ( $run ) { $run['lean']['max_units'] = 7; return $run; } );
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'altered-lean' ], 1, 'resource-a' ), 'protocol_changed' );

/* An expired lease cannot be replayed from its claim receipt ------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
$expired = run_claim( $service, $start, 'expired-claim' );
$db->mutate( 'test_batches', $expired['batch_id'], static function ( $batch ) { $batch['expires_at'] = time() - 1; return $batch; } );
run_error( $service->execute( 'claim', [ 'run_id' => $start['run_id'], 'idempotency_key' => 'expired-claim' ], 1, 'resource-a' ), 'stale_retry' );

/* A held lease is not a claim error on a start replay --------------------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'claim' => false ] );
$holder = run_claim( $service, $start, 'current-holder' );
$replayed = $service->execute( 'start', [ 'activity_ids' => [ 1, 2 ], 'idempotency_key' => 'start' ], 1, 'resource-a' );
run_check( ! is_wp_error( $replayed ) && ! isset( $replayed['next'] ) && ! isset( $replayed['next_error'] ) && 'get_batch' === $replayed['next_action'], 'a held lease asks for the batch instead of reporting a claim error' );
run_check( isset( $holder['run_id'] ), 'the holder keeps its packet' );

/* A claim-free start still names the units it refused -------------------- */
[ $db, $domain, $service ] = run_setup();
$domain->denied[2] = 404;
$start = run_start( $service, [ 'claim' => false ] );
run_check( 1 === $start['skipped_count'] && 'unsupported' === $start['skipped'][0]['reason'], 'a claim-free start names its skipped items' );

/* One submit key over two batches keeps two distinct follow-ups ----------- */
[ $db, $domain, $service ] = run_setup();
$start = run_start( $service, [ 'activity_ids' => [ 1, 2, 3, 4, 5, 6 ], 'max_units' => 2 ] );
$first_submit = run_submit( $service, run_next( $start ), 'shared-submit-key', run_result( run_next( $start ) ) );
run_check( isset( $first_submit['next'] ) && 2 === count( $first_submit['next']['units'] ), 'the first submit hands out the second batch' );
$second_submit = run_submit( $service, run_next( $first_submit ), 'shared-submit-key', run_result( run_next( $first_submit ) ) );
run_check( ! is_wp_error( $second_submit ) && isset( $second_submit['next'] ) && 2 === count( $second_submit['next']['units'] ), 'the second submit with the same key hands out the third batch' );
run_check( $second_submit['next']['batch_id'] !== $first_submit['next']['batch_id'], 'each submit follow-up claims a distinct batch' );
$first_replay = run_submit( $service, run_next( $start ), 'shared-submit-key', run_result( run_next( $start ) ) );
run_check( $first_replay['batch_id'] === $first_submit['batch_id'] && ! isset( $first_replay['next'] ), 'replaying the first submit never returns the second batch packet' );

/* Protocol pins sit next to the legacy ones ------------------------------- */
$legacy_activity = IARF_Translation_Contract_V1::manifest();
run_check( '7a597979468d1fd98379acbf2ef3431931eb2a10288bc608c0a3c8ccacfc874f' === $legacy_activity['protocol_hash'], 'the legacy activity protocol hash stays pinned' );
$legacy_event = IARF_Translation_Contract_V1::manifest_for( 'cal_event_translation', IARF_Event_Translation_Adapter::UNIT_ID_PATTERN, [ 'title', 'html' ], [ 'The title is plain text. The description keeps the source HTML skeleton; translate text only.' ] );
run_check( '3164cc5b73345b3b245f4cdbe1d519f95113c8d88251228f3c93d449b5ad522b' === $legacy_event['protocol_hash'], 'the legacy event protocol hash stays pinned' );

/* Contract revision 2 is refused, never a crash --------------------------- */
$fixture = __DIR__ . '/translation_run_readiness_fixture.php';
$output = []; $status = 0;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture ) . ' 2>&1', $output, $status );
run_check( 0 === $status, 'a revision-2 contract does not report translation_run_unavailable: ' . implode( "\n", $output ) );

/* A fresh request builds the activity service it lacks --------------------- */
if ( ! class_exists( 'IARF_Activity_Translation_Service', false ) ) {
    final class IARF_Activity_Translation_Service { public function guard( array $ids, callable $callback ) { return $callback(); } }
}
$lazy = new IARF_Translation_Run_Service( new Run_Test_DB(), null );
$adapter = run_reflect( $lazy, 'adapter', 'activity' );
$held = new ReflectionProperty( $adapter, 'service' );
$held->setAccessible( true );
run_check( $held->getValue( $adapter ) instanceof IARF_Activity_Translation_Service, 'activity adapter built without a service' );

/* A regional target is refused for both kinds; a bare target is accepted --- */
[ $db, $domain, $service ] = run_setup();
$regional_run = $service->execute( 'start', [ 'activity_ids' => [ 1 ], 'target_language' => 'pl-PL', 'idempotency_key' => 'regional-target' ], 1, 'resource-a' );
run_check( is_wp_error( $regional_run ) && 'translation_language_unsupported' === $regional_run->get_error_code() && str_contains( $regional_run->get_error_message(), '"pl"' ), 'a regional activity target is refused and names the bare tag' );
$regional_event = IARF_Translation_Language_Policy::kind_pair( 'cal_event', 'en', 'pl-PL' );
run_check( is_wp_error( $regional_event ) && 'translation_language_unsupported' === $regional_event->get_error_code(), 'a regional event target is refused' );
$bare = run_start( $service, [ 'activity_ids' => [ 1 ], 'target_language' => 'pl', 'idempotency_key' => 'bare-target' ] );
run_check( isset( $bare['run_id'] ), 'a bare target is accepted' );

/* The double's person version engages the person rule in run planning -------- */
[ $db, $domain, $service ] = run_setup();
$domain->heads[3] = [ 'working_revision' => 0, 'active_revision' => 1, 'working' => null, 'active' => [ 'html' => '<p>Person live text</p>', 'mode' => 'review', 'version_id' => 9, 'unit_hashes' => [ 'body' => IARF_Translation_Record::fingerprint( 'html', $domain->sources[3]['source_html'] ) ], 'source_digest' => IARF_Translation_Record::activity_digest( $domain->sources[3]['source_html'] ) ] ];
$domain->person_versions_map[3] = [ 'html' => '<p>Person live text</p>', 'unit_hashes' => [ 'body' => IARF_Translation_Record::fingerprint( 'html', $domain->sources[3]['source_html'] ) ] ];
$person_run = run_start( $service, [ 'activity_ids' => [ 3 ] ] );
run_check( 0 === $person_run['selected'] && 'person_version' === ( $person_run['skipped'][0]['reason'] ?? null ), 'a person live passage from the double is skipped person_version: ' . json_encode( $person_run['skipped'] ?? null ) );

/* The adapter: one native title key, frozen without its text, validated per passage ---------------- */
$title_adapter = new IARF_Activity_Translation_Adapter( null );
$title_shape = [ 'activity_id' => 71, 'source_language' => 'en', 'source_hash' => hash( 'sha256', '<p>Body</p>' ), 'source_html' => '<p>Body</p>', 'title' => 'Faith > Fear', 'title_source_hash' => IARF_Translation_Record::fingerprint( 'plain', 'Faith > Fear' ), 'binding' => [ 'group_status' => 'private' ], 'binding_hash' => hash( 'sha256', 'binding' ), 'context' => [], 'context_hash' => hash( 'sha256', 'context' ) ];
$title_snap = IARF_Activity_Translation_Adapter::snapshot( $title_shape );
run_check( ! is_wp_error( $title_snap ) && 'Faith > Fear' === ( $title_snap['title'] ?? null ) && $title_shape['title_source_hash'] === ( $title_snap['title_source_hash'] ?? null ), 'the adapter snapshot keeps the source title under the one native key' );
$title_item = [ 'english' => [ 'title' => 'Faith > Fear', 'body' => '<p>Body</p>' ] ];
$title_ok = $title_adapter->validate_texts( $title_item, [ 'title' => 'Wiara > strach', 'body' => '<p>Treść</p>' ] );
run_check( ! is_wp_error( $title_ok ) && 'Wiara > strach' === ( $title_ok['title'] ?? null ), 'a title with a bare greater-than validates per passage' );
$title_long = $title_adapter->validate_texts( $title_item, [ 'title' => str_repeat( 'ą', 201 ), 'body' => '<p>Treść</p>' ] );
run_check( is_wp_error( $title_long ) && 'title' === ( $title_long->get_error_data()['passages'][0]['key'] ?? null ) && 'too_long' === ( $title_long->get_error_data()['passages'][0]['reason'] ?? null ), 'a 201-code-point title is too_long for its own passage: ' . json_encode( $title_long instanceof WP_Error ? $title_long->get_error_data() : $title_long ) );
$title_control = $title_adapter->validate_texts( $title_item, [ 'title' => "Bad\x01title", 'body' => '<p>Treść</p>' ] );
run_check( is_wp_error( $title_control ) && 'invalid_text' === ( $title_control->get_error_data()['passages'][0]['reason'] ?? null ), 'a title with a control character is invalid_text for its own passage' );
$control_item = [ 'english' => [ 'title' => "Bad\x01title", 'body' => '<p>Body</p>' ] ];
$markup_after_control = $title_adapter->validate_texts( $control_item, [ 'title' => "Zła\x01<b>treść</b>", 'body' => '<p>Treść</p>' ] );
run_check( is_wp_error( $markup_after_control ) && 'not_plain' === ( $markup_after_control->get_error_data()['passages'][0]['reason'] ?? null ), 'markup behind an excused control fault is still refused, category by category' );
$entity_after_control = $title_adapter->validate_texts( $control_item, [ 'title' => "Zła\x01 &copy; treść", 'body' => '<p>Treść</p>' ] );
run_check( is_wp_error( $entity_after_control ) && 'not_plain' === ( $entity_after_control->get_error_data()['passages'][0]['reason'] ?? null ), 'an entity behind an excused control fault is still refused, category by category' );
$control_mirror = $title_adapter->validate_texts( $control_item, [ 'title' => "Zła\x01treść", 'body' => '<p>Treść</p>' ] );
run_check( ! is_wp_error( $control_mirror ) && "Zła\x01treść" === ( $control_mirror['title'] ?? null ), 'a control fault the English itself has is excused on its own' );

echo "Translation run pure service tests passed.\n";
