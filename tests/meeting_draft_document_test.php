<?php
/** Behavioral document creation, retry, reconciliation, and draft race checks. */
if ( 'provider' === ( $argv[1] ?? '' ) ) {
    define( 'ABSPATH', __DIR__ );
    class WP_Error { public function __construct( public $code, public $message = '', public $data = [] ) {} }
    class Google_Service_Drive_DriveFile { public function __construct( public array $data ) {} }
    require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/gdrive-service.php';
    function provider_assert( $condition, $message ) { if ( ! $condition ) throw new RuntimeException( $message ); }
    $files = new class {
        public $creates = []; public $queries = []; public $results = []; public $next = null; public $incomplete = false; public $throws = false;
        public function create( $metadata, $options ) {
            $this->creates[] = [ $metadata->data, $options ];
            if ( $this->throws ) throw new RuntimeException( 'lost acknowledgement' );
            return (object) [ 'id' => 'doc-1', 'name' => 'Agenda', 'webViewLink' => 'https://docs.google.com/document/d/doc-1/edit' ];
        }
        public function listFiles( $options ) {
            $this->queries[] = $options;
            return new class( $this ) {
                public function __construct( private $owner ) {}
                public function getFiles() { return $this->owner->results; }
                public function getNextPageToken() { return $this->owner->next; }
                public function getIncompleteSearch() { return $this->owner->incomplete; }
            };
        }
    };
    $permissions = new class { public $calls = 0; public function create( ...$args ) { $this->calls++; throw new RuntimeException( 'No permission grants allowed.' ); } };
    $drive = ( new ReflectionClass( IARF_GDrive_Service::class ) )->newInstanceWithoutConstructor();
    $property = new ReflectionProperty( IARF_GDrive_Service::class, 'service' );
    $property->setValue( $drive, (object) [ 'files' => $files, 'permissions' => $permissions ] );
    $doc = $drive->create_draft_document( 'Agenda', 'group-root', 'effect-1' );
    provider_assert( 'doc-1' === $doc->id && 1 === count( $files->creates ), 'Exactly one native create.' );
    provider_assert( [ 'name' => 'Agenda', 'mimeType' => 'application/vnd.google-apps.document', 'parents' => [ 'group-root' ], 'appProperties' => [ 'iarf_meeting_draft_effect' => 'effect-1' ] ] === $files->creates[0][0], 'Native MIME, parent and stable app property.' );
    provider_assert( true === $files->creates[0][1]['supportsAllDrives'] && 0 === $permissions->calls, 'Shared-drive create without sharing grant.' );
    $files->results = [ $doc ];
    provider_assert( $doc === $drive->find_draft_document( "root'\\x", "effect'\\y" ), 'Unique lookup returns exact file.' );
    $query = $files->queries[0];
    provider_assert( 2 === $query['pageSize'] && $query['supportsAllDrives'] && $query['includeItemsFromAllDrives'], 'Bounded shared-drive search.' );
    provider_assert( str_contains( $query['q'], "'root\\'\\\\x' in parents" ) && str_contains( $query['q'], "value='effect\\'\\\\y'" ), 'Parent and effect escape quotes and backslashes.' );
    $files->results = [ $doc, $doc ];
    provider_assert( $drive->find_draft_document( 'root', 'effect' ) instanceof WP_Error, 'Multiple results fail closed.' );
    $files->results = []; $files->incomplete = true;
    provider_assert( $drive->find_draft_document( 'root', 'effect' ) instanceof WP_Error, 'Incomplete search fails closed.' );
    $files->incomplete = false;
    provider_assert( null === $drive->find_draft_document( 'root', 'effect' ), 'No search result is absence, never another create.' );
    $files->throws = true;
    provider_assert( 'gdrive_draft_document_ambiguous' === $drive->create_draft_document( 'Agenda', 'root', 'effect' )->code, 'Lost acknowledgement is explicitly ambiguous.' );
    echo "Draft document provider checks passed (10 assertions).\n";
    exit;
}

require_once __DIR__ . '/fixtures/meeting_draft_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meeting-draft-document-service.php';

/** The meeting's type; tests/meeting_type_sharing_test.php checks how it is read. */
function iarf_meetings_type_shares_artifact( $group_id, $type_id, $kind ): bool {
    return 42 === (int) $group_id && (int) $type_id === ( $GLOBALS['document_sharing_type'] ?? -1 ) && 'agenda' === $kind;
}

final class Draft_Document_Test_Drive {
    public $creates = []; public $finds = []; public $files = []; public $mode = ''; public $on_create = null; public $on_find = null; public $folder = true; public $active = true;
    public function is_active() { return $this->active; }
    public function get_group_folders( $group ) { return $GLOBALS['document_roots'] ?? [ [ 'id' => 'group-root' ] ]; }
    public function object_is_within_roots( $id, $roots, $allow_root = true ) { return in_array( $id, $roots, true ) || 'group-child' === $id; }
    public function get_file_metadata( $id ) { return (object) [ 'id' => $id, 'mimeType' => $this->folder ? 'application/vnd.google-apps.folder' : 'text/plain' ]; }
    public function create_draft_document( $name, $parent, $effect ) {
        $this->creates[] = [ $name, $parent, $effect ];
        $file = (object) [ 'id' => 'created-' . count( $this->creates ), 'name' => $name, 'webViewLink' => 'https://docs.google.com/document/d/created-' . count( $this->creates ) . '/edit' ];
        if ( 'ambiguous_missing' !== $this->mode ) $this->files[ $parent . ':' . $effect ] = $file;
        if ( $this->on_create ) ( $this->on_create )();
        return str_starts_with( $this->mode, 'ambiguous' ) ? new WP_Error( 'gdrive_draft_document_ambiguous', 'Lost ack' ) : $file;
    }
    public function find_draft_document( $parent, $effect ) {
        $this->finds[] = [ $parent, $effect ];
        if ( $this->on_find ) ( $this->on_find )();
        return $this->files[ $parent . ':' . $effect ] ?? null;
    }
}

final class Draft_Document_Test_Drafts {
    public $before_update = null; public $fail_updates = false; public $updates = 0;
    public function __construct( private $inner ) {}
    public function get( $group, $id ) { return $this->inner->get( $group, $id ); }
    public function update( $group, $id, $params ) {
        $this->updates++;
        if ( $this->before_update ) { $callback = $this->before_update; $this->before_update = null; $callback( $group, $id, $params ); }
        if ( $this->fail_updates ) return new WP_Error( 'meeting_draft_conflict', 'Concurrent edit', [ 'status' => 409 ] );
        return $this->inner->update( $group, $id, $params );
    }
}

final class Draft_Document_Test_Ledger {
    public $retentions = [];
    public $fail_retention = false;
    public function __construct( private $inner ) {}
    public function retain_provider_effect( $claim ) {
        $this->retentions[] = [ 'id' => $claim->id(), 'recovery' => $claim->is_recovery() ];
        return $this->fail_retention ? false : $this->inner->retain_provider_effect( $claim );
    }
    public function __call( $method, $arguments ) { return $this->inner->$method( ...$arguments ); }
}

function document_world( array $patch = [] ) {
    unset( $GLOBALS['document_roots'] );
    $db = fixture_world();
    $drafts = new IARF_Meeting_Draft_Service();
    $draft = fixture_ok( $drafts->create( 42, $patch ) );
    $proxy = new Draft_Document_Test_Drafts( $drafts );
    $drive = new Draft_Document_Test_Drive();
    $ledger = new Draft_Document_Test_Ledger( new IARF_Request_Idempotency_Store() );
    return [ $db, $drafts, $draft, $proxy, $drive, $ledger, new IARF_Meeting_Draft_Document_Service( $proxy, $ledger, $drive ) ];
}
function document_params( $key = 'document-fixture-key-001' ) { return [ 'expected_revision' => 1, 'title' => 'Collaborative agenda', 'kind' => 'agenda', 'idempotency_key' => $key ]; }
function document_expire_lease( $db ) { $db->query( "UPDATE wp_iarf_request_idempotency SET lease_expires_at = '2000-01-01 00:00:00'" ); }
function document_no_operational_effects( $db ) {
    foreach ( [ 'iarf_group_meetings', 'iarf_group_meeting_artifacts', 'iarf_group_meeting_participants', 'iarf_polls', 'iarf_meeting_creation_operations' ] as $table ) fixture_assert( 0 === $db->count( $table ), 'No operational materialization: ' . $table );
    fixture_assert( [] === $GLOBALS['fixture_effects'] && [] === $GLOBALS['fixture_queue'] && [] === $GLOBALS['fixture_provider_calls'], 'No publication hooks, queue, or meeting provider effects.' );
}

[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$GLOBALS['fixture_actor'] = 99;
fixture_assert( 'meeting_draft_forbidden' === $service->create( 42, $draft['id'], document_params() )->get_error_code() && [] === $drive->creates, 'Unauthorized makes no provider write.' );
$GLOBALS['fixture_actor'] = 11;
fixture_assert( 'meeting_draft_not_found' === $service->create( 43, $draft['id'], document_params() )->get_error_code() && [] === $drive->creates, 'Foreign group makes no provider write.' );
foreach ( [ [ 'title' => '' ], [ 'title' => str_repeat( 'x', 201 ) ], [ 'kind' => 'invented' ], [ 'expected_revision' => 0 ], [ 'idempotency_key' => '' ], [ 'idempotency_key' => [] ] ] as $invalid ) {
    fixture_assert( is_wp_error( $service->create( 42, $draft['id'], array_replace( document_params(), $invalid ) ) ), 'Invalid input rejected.' );
}
fixture_assert( [] === $drive->creates && 0 === $db->count( 'iarf_request_idempotency' ), 'Invalid input has no provider writes or ledger claims.' );
$drive->on_create = function () use ( $db, $ledger ) {
    $row = $db->get_row( 'SELECT expires_at FROM wp_iarf_request_idempotency LIMIT 1' );
    fixture_assert( '9999-12-31 23:59:59' === $row->expires_at && 1 === count( $ledger->retentions ), 'Actual ledger identity is retained before provider creation.' );
};
$created = fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( 'draft' === $created['draft']['state'] && 2 === $created['draft']['revision'], 'Create keeps meeting an editable draft.' );
$artifact = $created['draft']['payload']['artifacts'][0];
fixture_assert( [ 'kind' => 'agenda', 'title' => 'Collaborative agenda', 'provider' => 'gdrive', 'gdrive_file_id' => $created['document']['id'], 'url' => $created['document']['webViewLink'], 'link_existing' => true, 'shared_with_calendar' => false ] === $artifact, 'Exact original-file link is immediately saved.' );
fixture_assert( 'group-root' === $drive->creates[0][1], 'Fallback uses first configured group root.' );
$replayed = fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( $created['document'] === $replayed['document'] && 1 === count( $drive->creates ), 'Lost response retry replays one file.' );
fixture_assert( 1 === count( $ledger->retentions ), 'Completed replay does not claim a new provider effect.' );
$changed = $service->create( 42, $draft['id'], array_replace( document_params(), [ 'title' => 'Different' ] ) );
fixture_assert( 'idempotency_conflict' === $changed->get_error_code(), 'Changed input cannot reuse key.' );
fixture_ok( $drafts->update( 42, $draft['id'], [ 'expected_revision' => 2, 'description' => 'Updated by colleague', 'artifacts' => [] ] ) );
$removed = fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( [] === $removed['draft']['payload']['artifacts'] && 'Updated by colleague' === $removed['draft']['payload']['description'] && 1 === count( $drive->files ), 'Completed replay returns current draft and never re-adds or deletes removed file.' );
$GLOBALS['fixture_managers'][42] = [];
fixture_assert( 'meeting_draft_forbidden' === $service->create( 42, $draft['id'], document_params() )->get_error_code(), 'Replay rechecks authorization.' );
document_no_operational_effects( $db );

foreach ( [ [ 'gdrive_parent_id' => 'foreign-root' ], [ 'gdrive_parent_id' => 'group-child' ] ] as $patch ) {
    [ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world( $patch );
    $result = $service->create( 42, $draft['id'], document_params() );
    if ( 'foreign-root' === $patch['gdrive_parent_id'] ) fixture_assert( 'meeting_draft_document_forbidden' === $result->get_error_code() && [] === $drive->creates, 'Foreign folder rejected before create.' );
    else fixture_assert( 'group-child' === $drive->creates[0][1] && ! is_wp_error( $result ), 'Saved in-root folder takes precedence.' );
}
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$GLOBALS['document_sharing_type'] = 0;
fixture_assert( true === fixture_ok( $service->create( 42, $draft['id'], document_params() ) )['draft']['payload']['artifacts'][0]['shared_with_calendar'], 'A type that shares its agendas shares this one.' );
unset( $GLOBALS['document_sharing_type'] );
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$GLOBALS['fixture_group_meta'][42]['iarf_meetings_gdrive_parent_id'] = 'group-child';
fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( 'group-child' === $drive->creates[0][1], 'Group meeting parent precedes root fallback.' );
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$GLOBALS['fixture_group_meta'][42]['iarf_meetings_gdrive_parent_id'] = false;
fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( 'group-root' === $drive->creates[0][1], 'Absent BuddyPress meta returned as false falls back to configured root.' );
foreach ( [ 'missing', 'not-folder', 'stale', 'published' ] as $case ) {
    [ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
    if ( 'missing' === $case ) $GLOBALS['document_roots'] = [];
    if ( 'not-folder' === $case ) $drive->folder = false;
    if ( 'stale' === $case ) fixture_ok( $drafts->update( 42, $draft['id'], [ 'expected_revision' => 1, 'title' => 'Concurrent edit' ] ) );
    if ( 'published' === $case ) $db->query( "UPDATE wp_iarf_group_meeting_drafts SET state='published'" );
    fixture_assert( is_wp_error( $service->create( 42, $draft['id'], document_params() ) ) && [] === $drive->creates && 0 === $db->count( 'iarf_request_idempotency' ), 'Pre-effect rejection releases claim: ' . $case );
}

// The provider finishes while a colleague changes a different field and artifacts.
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$existing = [ 'kind' => 'other', 'provider' => 'external', 'title' => 'Colleague link', 'url' => 'https://example.invalid/colleague' ];
$proxy->before_update = function ( $group, $id ) use ( $db, $drafts, $existing ) {
    $checkpoint = $db->get_row( 'SELECT state, response_json FROM wp_iarf_request_idempotency LIMIT 1' );
    fixture_assert( 'checkpointed' === $checkpoint->state && 'created-1' === json_decode( $checkpoint->response_json, true )['document']['id'], 'Exact known file is durably checkpointed before draft attachment.' );
    fixture_assert( ! $db->pdo->inTransaction(), 'No database transaction spans provider or attachment workflow.' );
    fixture_ok( $drafts->update( $group, $id, [ 'expected_revision' => 1, 'description' => 'Keep me', 'artifacts' => [ $existing ] ] ) );
};
$concurrent = fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( 2 === $proxy->updates && 'Keep me' === $concurrent['draft']['payload']['description'] && $existing === $concurrent['draft']['payload']['artifacts'][0] && 2 === count( $concurrent['draft']['payload']['artifacts'] ), 'Optimistic retry preserves unrelated edit and existing artifacts.' );

// A durable checkpoint survives an interrupted attachment, then becomes completed.
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$proxy->fail_updates = true;
$failed = $service->create( 42, $draft['id'], document_params() );
fixture_assert( 'meeting_draft_document_attachment' === $failed->get_error_code() && 'created-1' === $failed->get_error_data()['document']['id'] && 3 === $proxy->updates, 'Bounded attach conflict returns known file metadata.' );
$proxy->fail_updates = false;
$resumed = fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( 1 === count( $drive->creates ) && 1 === count( $resumed['draft']['payload']['artifacts'] ), 'Checkpoint resumes only attachment.' );
fixture_ok( $drafts->update( 42, $draft['id'], [ 'expected_revision' => 2, 'artifacts' => [] ] ) );
fixture_assert( [] === fixture_ok( $service->create( 42, $draft['id'], document_params() ) )['draft']['payload']['artifacts'], 'Resumed checkpoint durably completes so later unlink stays removed.' );

foreach ( [ 'ambiguous_found', 'ambiguous_missing' ] as $mode ) {
    [ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
    $drive->mode = $mode;
    fixture_assert( 'meeting_draft_document_reconciliation' === $service->create( 42, $draft['id'], document_params() )->get_error_code(), 'Provider ambiguity is retained.' );
    fixture_assert( 'idempotency_in_progress' === $service->create( 42, $draft['id'], document_params() )->get_error_code() && 1 === count( $drive->creates ), 'Unexpired ambiguous retry cannot create.' );
    document_expire_lease( $db );
    $drive->on_find = function () use ( $db, $ledger ) {
        $row = $db->get_row( 'SELECT expires_at FROM wp_iarf_request_idempotency LIMIT 1' );
        fixture_assert( '9999-12-31 23:59:59' === $row->expires_at && 2 === count( $ledger->retentions ) && $ledger->retentions[1]['recovery'], 'Durable identity is retained before the recovery provider search.' );
    };
    $reconciled = $service->create( 42, $draft['id'], document_params() );
    fixture_assert( 1 === count( $drive->creates ) && 1 === count( $drive->finds ), 'Expired ambiguous recovery searches and never creates again.' );
    fixture_assert( 2 === count( $ledger->retentions ) && $ledger->retentions[1]['recovery'], 'Recovery retains its provider identity before reconciliation search.' );
    fixture_assert( 'ambiguous_found' === $mode ? ! is_wp_error( $reconciled ) && 1 === count( $reconciled['draft']['payload']['artifacts'] ) : is_wp_error( $reconciled ) && ! empty( $reconciled->get_error_data()['reconciliation_required'] ), 'Only uniquely recovered file may be attached.' );
}

// An ordinary processing crash has no safe external-effect checkpoint.
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$input = document_params(); unset( $input['idempotency_key'] );
fixture_ok( $ledger->claim( 11, 'POST:/iarf/v1/groups/42/meeting-drafts/' . $draft['id'] . '/documents', document_params()['idempotency_key'], $input ) );
document_expire_lease( $db );
fixture_assert( 'idempotency_recovery_required' === $service->create( 42, $draft['id'], document_params() )->get_error_code() && [] === $drive->creates && [] === $drive->finds, 'Ordinary crashed ledger never calls provider.' );

// Retention failure cannot issue a provider request or discard an uncertain effect.
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$ledger->fail_retention = true;
$not_retained = $service->create( 42, $draft['id'], document_params() );
fixture_assert( 503 === $not_retained->get_error_data()['status'] && [] === $drive->creates && [] === $drive->finds && 1 === count( $ledger->retentions ), 'Fresh retention failure stops before any create or reconciliation call.' );
fixture_assert( 0 === $db->count( 'iarf_request_idempotency' ), 'A proven fresh no-effect claim may be released after retention failure.' );
$ledger->fail_retention = false;
$drive->mode = 'ambiguous_found';
fixture_assert( 'meeting_draft_document_reconciliation' === $service->create( 42, $draft['id'], document_params() )->get_error_code(), 'Retried fresh claim can preserve an ambiguous effect.' );
document_expire_lease( $db );
$ledger->fail_retention = true;
$not_retained = $service->create( 42, $draft['id'], document_params() );
$row = $db->get_row( 'SELECT state, expires_at FROM wp_iarf_request_idempotency LIMIT 1' );
fixture_assert( 503 === $not_retained->get_error_data()['status'] && 1 === count( $drive->creates ) && [] === $drive->finds, 'Recovery retention failure never searches or creates another file.' );
fixture_assert( 'ambiguous' === $row->state && '9999-12-31 23:59:59' === $row->expires_at, 'Recovery retention failure preserves the uncertain durable effect instead of releasing its claim.' );
$ledger->fail_retention = false;
document_expire_lease( $db );
$recovered = fixture_ok( $service->create( 42, $draft['id'], document_params() ) );
fixture_assert( 1 === count( $drive->creates ) && 1 === count( $drive->finds ) && 1 === count( $recovered['draft']['payload']['artifacts'] ), 'Later successful retention resumes recovery of the original file.' );

// Publication wins during provider HTTP; the created file remains discoverable.
[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$drive->on_create = function () use ( $db ) { $db->query( "UPDATE wp_iarf_group_meeting_drafts SET state='published'" ); };
$raced = $service->create( 42, $draft['id'], document_params() );
fixture_assert( 'meeting_draft_document_attachment' === $raced->get_error_code() && $draft['id'] === $raced->get_error_data()['draft_id'] && 'created-1' === $raced->get_error_data()['document']['id'] && 1 === count( $drive->files ), 'Published race returns surviving known file and draft identity.' );
document_no_operational_effects( $db );

[ $db, $drafts, $draft, $proxy, $drive, $ledger, $service ] = document_world();
$drive->on_create = function () { $GLOBALS['fixture_managers'][42] = []; };
$revoked = $service->create( 42, $draft['id'], document_params() );
fixture_assert( 'meeting_draft_forbidden' === $revoked->get_error_code() && 403 === $revoked->get_error_data()['status'] && ! isset( $revoked->get_error_data()['document'] ), 'Revocation during provider call propagates forbidden without document metadata.' );
fixture_assert( 1 === count( $drive->files ) && 0 === $proxy->updates, 'Revoked requester cannot attach or delete the existing provider file.' );
$GLOBALS['fixture_managers'][42] = [11];
fixture_assert( 1 === count( fixture_ok( $service->create( 42, $draft['id'], document_params() ) )['draft']['payload']['artifacts'] ) && 1 === count( $drive->creates ), 'Reauthorized checkpoint safely resumes attachment without another create.' );

passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' provider', $provider_status );
fixture_assert( 0 === $provider_status, 'Real provider methods pass isolated SDK checks.' );
echo 'Meeting draft document behavior passed (' . $GLOBALS['fixture_assertions'] . " assertions).\n";
