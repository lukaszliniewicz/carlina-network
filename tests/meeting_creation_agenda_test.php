<?php
/** Initial agenda materialization recovery through real stores and disposable SQL. */
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';

$case = 'all';
foreach ( array_slice( $argv ?? [], 1 ) as $argument ) {
    if ( str_starts_with( $argument, '--case=' ) ) $case = substr( $argument, 7 );
}
if ( ! in_array( $case, [ 'all', 'agenda', 'external' ], true ) ) throw new RuntimeException( 'Unsupported initial artifact SQL fixture case.' );
$GLOBALS['fixture_assertions'] = 0;
$observations = [];
if ( in_array( $case, [ 'all', 'agenda' ], true ) ) {

    $db = fixture_world();
    [ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
    $db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_artifacts';
    $failed = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
    fixture_assert( 'needs_attention' === $failed['state'] && 'retry' === $failed['recommended_action'], 'Verified agenda insert rollback permits same-operation retry.' );
    fixture_assert( 0 === $db->count( 'iarf_group_meetings' ) && 0 === $db->count( 'iarf_group_meeting_artifacts' ) && [] === $GLOBALS['fixture_effects'], 'Agenda insert failure exposes no canonical meeting, artifact, or public effect.' );
    $operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( 42, $draft['id'] ) );
    $agenda_step = $operation['checkpoint']['steps']['agenda'] ?? [];
    $agenda_id = $agenda_step['result']['id'] ?? '';
    fixture_assert( 'completed' === ( $agenda_step['state'] ?? '' ) && '' !== $agenda_id, 'Operation durably retains completed agenda resource ID after SQL rollback.' );
    $provider_calls = $GLOBALS['fixture_provider_calls'];
    $retry = fixture_ok( $publisher->retry( 42, $draft['id'] ) );
    fixture_assert( $receipt['operation_id'] === $retry['operation_id'] && $draft['id'] === $retry['draft_id'], 'Authorized retry resumes the same operation and draft.' );
    $done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
    fixture_assert( 'completed' === $done['state'] && $receipt['operation_id'] === $done['operation_id'], 'Retried agenda materialization completes original operation.' );
    fixture_assert( 1 === $db->count( 'iarf_group_meetings' ) && 1 === $db->count( 'iarf_group_meeting_artifacts' ) && 1 === $db->count( 'iarf_meeting_creation_operations' ), 'Retry commits exactly one meeting, agenda artifact, and operation.' );
    $artifact = $db->get_row( 'SELECT meeting_id, group_id, kind, file_id FROM wp_iarf_group_meeting_artifacts' );
    fixture_assert( is_object( $artifact ) && 'agenda' === $artifact->kind && $agenda_id === $artifact->file_id && (int) $done['meeting_id'] === (int) $artifact->meeting_id && 42 === (int) $artifact->group_id, 'Committed agenda binds the retained provider ID to the correct meeting scope.' );
    fixture_assert( $provider_calls === $GLOBALS['fixture_provider_calls'], 'SQL retry repeats no completed provider calls.' );
    $observations = [ 'insert_failure' => [ 'state' => $failed['state'], 'recommended_action' => $failed['recommended_action'], 'retained_agenda_id' => $agenda_id, 'operation_id' => $done['operation_id'], 'meeting_id' => $done['meeting_id'], 'provider_calls' => count( $provider_calls ), 'retry_completed' => true ] ];

    $db = fixture_world();
    [ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
    $GLOBALS['fixture_provider_failure'] = 'document';
    $ambiguous = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
    fixture_assert( 'needs_attention' === $ambiguous['state'] && 'reconcile' === $ambiguous['recommended_action'], 'Ambiguous agenda provider call requires reconciliation.' );
    fixture_assert( 0 === $db->count( 'iarf_group_meetings' ) && 0 === $db->count( 'iarf_group_meeting_artifacts' ) && [] === $GLOBALS['fixture_effects'], 'Ambiguous agenda leaves no canonical meeting, artifact, or public effect.' );
    $operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( 42, $draft['id'] ) );
    fixture_assert( 'completed' === ( $operation['checkpoint']['steps']['drive_folder']['state'] ?? '' ) && '' !== ( $operation['checkpoint']['steps']['drive_folder']['result']['id'] ?? '' ) && 'started' === ( $operation['checkpoint']['steps']['agenda']['state'] ?? '' ), 'Completed folder and ambiguous started agenda remain distinct durable checkpoints.' );
    $rejected = $publisher->retry( 42, $draft['id'] );
    fixture_assert( is_wp_error( $rejected ) && 'meeting_draft_attention' === $rejected->get_error_code() && 409 === $rejected->get_error_data()['status'], 'Publisher rejects blind retry of ambiguous agenda creation.' );
    $provider_calls = $GLOBALS['fixture_provider_calls'];
    $repeat = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
    fixture_assert( 'needs_attention' === $repeat['state'] && 'reconcile' === $repeat['recommended_action'] && $receipt['operation_id'] === $repeat['operation_id'], 'Worker repeat retains original reconciliation receipt.' );
    fixture_assert( $provider_calls === $GLOBALS['fixture_provider_calls'] && 1 === $db->count( 'iarf_meeting_creation_operations' ) && [] === $GLOBALS['fixture_effects'], 'Worker repeat creates no provider resource, operation, or public effect.' );
    $observations['provider_failure'] = [ 'state' => $ambiguous['state'], 'recommended_action' => $ambiguous['recommended_action'], 'operation_id' => $ambiguous['operation_id'], 'retained_folder_id' => $operation['checkpoint']['steps']['drive_folder']['result']['id'], 'agenda_state' => 'started', 'provider_calls' => count( $provider_calls ), 'retry_rejected' => true ];

}
if ( in_array( $case, [ 'all', 'external' ], true ) ) {
    require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
    $db = fixture_world();
    $service = new IARF_Meetings_Service();
    $params = fixture_ready_payload( [ 'idempotency_key' => 'fixture-initial-external-0001', 'artifacts' => [ [ 'provider' => 'external', 'kind' => 'minutes', 'url' => 'https://example.invalid/initial-artifact' ] ] ] );
    $db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_artifacts';
    $failed = $service->create_meeting( 42, $params );
    fixture_assert( is_wp_error( $failed ) && 503 === $failed->get_error_data()['status'], 'Initial external artifact insert failure returns safe persistence error.' );
    fixture_assert( 0 === $db->count( 'iarf_group_meetings' ) && 0 === $db->count( 'iarf_group_meeting_artifacts' ) && [] === $GLOBALS['fixture_effects'], 'Initial external artifact failure rolls back all canonical materialization before effects.' );
    fixture_assert( 1 === $db->count( 'iarf_meeting_creation_operations' ), 'Failed direct creation retains one durable operation.' );
    $operation_id = $failed->get_error_data()['operation_id'];
    $operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->get_for_worker( $operation_id ) );
    fixture_assert( 'failed' === $operation['state'] && null === $operation['meeting_id'], 'Verified artifact rollback retains recoverable operation without canonical result.' );
    $retried = fixture_ok( $service->create_meeting( 42, $params ) );
    $operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->get_for_worker( $operation_id ) );
    fixture_assert( 'completed' === $operation['state'] && (int) $operation['meeting_id'] === $retried['id'] && 1 === $db->count( 'iarf_meeting_creation_operations' ), 'Same direct request completes the same permanent operation.' );
    fixture_assert( 1 === $db->count( 'iarf_group_meetings' ) && 1 === $db->count( 'iarf_group_meeting_artifacts' ), 'Safe retry commits one meeting and one external artifact.' );
    $artifact = $db->get_row( 'SELECT meeting_id, group_id, kind, provider, url FROM wp_iarf_group_meeting_artifacts' );
    fixture_assert( is_object( $artifact ) && (int) $artifact->meeting_id === $retried['id'] && 42 === (int) $artifact->group_id && 'external' === $artifact->provider && 'minutes' === $artifact->kind && 'https://example.invalid/initial-artifact' === $artifact->url, 'External artifact retains its source and exact meeting scope.' );
    $effects = $GLOBALS['fixture_effects'];
    $replayed = fixture_ok( $service->create_meeting( 42, $params ) );
    fixture_assert( $retried['id'] === $replayed['id'] && true === $replayed['replayed'] && 1 === $db->count( 'iarf_meeting_creation_operations' ), 'Completed replay retains same operation and canonical meeting.' );
    fixture_assert( 1 === $db->count( 'iarf_group_meetings' ) && 1 === $db->count( 'iarf_group_meeting_artifacts' ) && $effects === $GLOBALS['fixture_effects'] && 1 === count( $effects ) && [] === $GLOBALS['fixture_provider_calls'], 'Completed replay repeats no committed write, public effect, or provider work.' );
    $observations['initial_artifact_failure'] = [ 'error' => $failed->get_error_code(), 'status' => $failed->get_error_data()['status'], 'operation_id' => $operation_id, 'meeting_id' => $retried['id'], 'retry_completed' => true, 'replayed' => true, 'committed_meetings' => 1, 'committed_artifacts' => 1, 'public_effects' => count( $effects ) ];
}
echo json_encode( [ 'fixture' => 'meeting_creation_agenda', 'case' => $case, 'assertions' => $GLOBALS['fixture_assertions'], 'observations' => $observations, 'passed' => true ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . PHP_EOL;
