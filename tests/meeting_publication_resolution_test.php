<?php
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';

// A publication that stopped before any outside step hands its draft back to editing.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_drive_active'] = false;
$stopped = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $stopped['state'] && 'retry' === $stopped['recommended_action'], 'A safe stop is still shown with its retry.' );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'draft' === $row['state'] && null === $row['publication_operation_id'], 'A stop before any outside step returns the draft to editing.' );
fixture_assert( 0 === $db->count( 'iarf_group_meetings' ) && [] === $GLOBALS['fixture_provider_calls'], 'The stopped attempt made no meeting and no provider call.' );
$GLOBALS['fixture_drive_active'] = true;
fixture_ok( $publisher->retry( 42, $draft['id'] ) );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'publishing' === $row['state'] && (int) $row['publication_operation_id'] === (int) $receipt['operation_id'], 'A retry takes the unchanged draft back for the same publication.' );
$queued = fixture_ok( $publisher->get_status( 42, $draft['id'] ) );
fixture_assert( 'queued' === $queued['state'] && 'queued' === $queued['state'], 'A retried publication is queued.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 1 === $db->count( 'iarf_group_meetings' ), 'A retried publication completes once.' );

// A stopped publication resumes at the step that stopped, which runs again.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_provider_failure'] = 'document';
$stopped = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$steps = array_column( $stopped['steps'], 'state', 'key' );
fixture_assert( 'started' === ( $steps['agenda'] ?? '' ) && 'done' === ( $steps['drive_folder'] ?? '' ), 'The receipt lists each step with its state.' );
fixture_assert( true === $stopped['can_resolve'] && 'needs_attention' === $stopped['state'], 'A manager may resolve a stopped publication.' );
$GLOBALS['fixture_provider_failure'] = '';
$resumed = fixture_ok( $publisher->resolve( 42, $draft['id'], 'resume' ) );
fixture_assert( 'queued' === $resumed['state'], 'Resume queues the publication again.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$documents = count( array_filter( $GLOBALS['fixture_provider_calls'], static function( $call ) { return 'document' === $call[0]; } ) );
fixture_assert( 'completed' === $done['state'] && 2 === $documents, 'Resume runs the interrupted step again and completes.' );
fixture_assert( false === $done['can_resolve'], 'A completed publication has nothing left to resolve.' );
fixture_assert( 1 === $db->count( 'iarf_group_meetings' ), 'The resumed publication creates one meeting.' );

// Abandoning removes what can be removed, keeps the Drive folder, and frees the draft for a new publication.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_provider_failure'] = 'document';
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$GLOBALS['fixture_provider_failure'] = '';
$abandoned = fixture_ok( $publisher->resolve( 42, $draft['id'], 'abandon' ) );
fixture_assert( 'abandoned' === $abandoned['state'] && null === $abandoned['draft_id'], 'The abandoned publication is no longer attached to its draft.' );
fixture_assert( in_array( 'drive_folder_kept', array_column( $abandoned['warnings'], 'code' ), true ), 'The Drive folder that stays is listed as a warning.' );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'draft' === $row['state'] && null === $row['publication_operation_id'], 'Abandoning returns the draft to editing.' );
$again = fixture_ok( $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 1, 'preview_hash' => $params['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0002' ] ) );
fixture_assert( $again['operation_id'] !== $receipt['operation_id'], 'The draft can be published again as a new publication.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $again['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 1 === $db->count( 'iarf_group_meetings' ), 'The new publication completes once.' );

// A draft changed after a stop is not taken back for the old publication.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_drive_active'] = false;
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$GLOBALS['fixture_drive_active'] = true;
$GLOBALS['wpdb']->query( 'UPDATE ' . IARF_Meeting_Draft_Store::table() . ' SET revision = 2 WHERE id = ' . (int) $draft['id'] );
$refused = $publisher->retry( 42, $draft['id'] );
fixture_assert( is_wp_error( $refused ) && 'meeting_draft_conflict' === $refused->get_error_code(), 'A retry of a draft changed since the stop is refused.' );

// Abandoning a failed attempt frees its draft, and a Zoom meeting made before the meeting row is removed.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_drive_active'] = false;
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$GLOBALS['fixture_drive_active'] = true;
$abandoned = fixture_ok( $publisher->resolve( 42, $draft['id'], 'abandon' ) );
fixture_assert( 'abandoned' === $abandoned['state'] && 'draft' === ( fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) ) )['state'], 'A failed attempt can be abandoned, and its draft is editable again.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true ] );
$GLOBALS['fixture_provider_failure'] = 'document';
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$GLOBALS['fixture_provider_failure'] = '';
$abandoned = fixture_ok( $publisher->resolve( 42, $draft['id'], 'abandon' ) );
$zoom_deletes = array_values( array_filter( $GLOBALS['fixture_provider_calls'], static function( $call ) { return 'zoom-delete' === $call[0]; } ) );
fixture_assert( 1 === count( $zoom_deletes ) && '123456789' === $zoom_deletes[0][2], 'The Zoom meeting made before the meeting row is removed.' );
fixture_assert( [] === array_values( array_filter( $abandoned['warnings'], static function( $warning ) { return 'zoom_unknown' === $warning['code']; } ) ), 'A removed Zoom meeting is not reported as left behind.' );

// A corrected draft settles the stopped attempt first: its Zoom meeting is removed as abandon removes it, the Drive
// folder stays and is listed, and the new publication carries that warning. A preview that no longer matches clears nothing.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true, 'participant_user_ids' => [ 14 ] ] );
$db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_participants';
$stopped = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $stopped['state'] && 'retry' === $stopped['recommended_action'], 'A stop after the outside steps is a failed attempt that can be retried.' );
fixture_ok( ( new IARF_Meeting_Draft_Service() )->update( 42, $draft['id'], [ 'expected_revision' => 1, 'title' => 'Corrected fixture meeting' ] ) );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'draft' === $row['state'] && 2 === (int) $row['revision'], 'The stopped attempt released the draft, and the correction makes revision 2.' );
$preview = fixture_ok( $publisher->preview( 42, $draft['id'], 2 ) );
fixture_assert( $preview['ready'], 'The corrected draft is ready to publish again.' );
$refused = $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 2, 'preview_hash' => str_repeat( '0', 64 ), 'idempotency_key' => 'fixture-publish-key-0002' ] );
fixture_assert( is_wp_error( $refused ) && 'meeting_draft_staleplan' === $refused->get_error_code(), 'A preview that no longer matches is refused before anything is settled.' );
fixture_assert( 0 === count( array_filter( $GLOBALS['fixture_provider_calls'], static function( $call ) { return 'zoom-delete' === $call[0]; } ) ) && 1 === $db->count( 'iarf_meeting_creation_operations' ), 'The refused publication removes nothing and leaves the attempt attached.' );
$again = fixture_ok( $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 2, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0003' ] ) );
fixture_assert( $again['operation_id'] !== $receipt['operation_id'] && 'queued' === $again['state'], 'A corrected draft starts a new publication.' );
fixture_assert( in_array( 'drive_folder_kept', array_column( $again['warnings'], 'code' ), true ), 'The new publication carries the warning of the attempt it replaces.' );
$old = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->get( $receipt['operation_id'], 42 ) );
fixture_assert( 'abandoned' === $old['state'] && null === $old['draft_id'], 'The stopped attempt is detached from its draft.' );
$zoom_deletes = array_values( array_filter( $GLOBALS['fixture_provider_calls'], static function( $call ) { return 'zoom-delete' === $call[0]; } ) );
fixture_assert( 1 === count( $zoom_deletes ) && '123456789' === $zoom_deletes[0][2] && false === $zoom_deletes[0][1], 'The Zoom meeting of the stopped attempt is removed outside the transaction.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $again['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 1 === $db->count( 'iarf_group_meetings' ) && in_array( 'drive_folder_kept', array_column( $done['warnings'], 'code' ), true ), 'The corrected publication completes once and keeps its warning.' );

// An unchanged draft after a failed attempt is published again as a retry of that attempt, which reuses its Zoom meeting.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true, 'participant_user_ids' => [ 14 ] ] );
$db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_participants';
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$again = fixture_ok( $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 1, 'preview_hash' => $params['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0002' ] ) );
fixture_assert( $again['operation_id'] === $receipt['operation_id'] && 'queued' === $again['state'], 'Publishing an unchanged draft again retries the stopped attempt.' );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'publishing' === $row['state'] && (int) $row['publication_operation_id'] === (int) $receipt['operation_id'], 'The retried attempt holds its draft again.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 1 === $db->count( 'iarf_group_meetings' ), 'The retried attempt completes once.' );
fixture_assert( 1 === count( array_filter( $GLOBALS['fixture_provider_calls'], static function( $call ) { return 'zoom' === $call[0]; } ) ), 'The Zoom meeting of the first attempt is reused, not made again.' );

// An attempt stopped in the middle of its outside steps is a decision for a person: publishing again changes nothing.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_provider_failure'] = 'document';
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$GLOBALS['fixture_provider_failure'] = '';
$calls = count( $GLOBALS['fixture_provider_calls'] );
$again = fixture_ok( $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 1, 'preview_hash' => $params['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0002' ] ) );
fixture_assert( $again['operation_id'] === $receipt['operation_id'] && 'needs_attention' === $again['state'] && true === $again['can_resolve'], 'A publication that needs attention is answered as it is.' );
fixture_assert( 1 === $db->count( 'iarf_meeting_creation_operations' ) && $calls === count( $GLOBALS['fixture_provider_calls'] ), 'Publishing again starts nothing and removes nothing.' );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'publishing' === $row['state'] && (int) $row['publication_operation_id'] === (int) $receipt['operation_id'], 'The draft stays with the attempt that needs a decision.' );

// When the stopped attempt cannot be cleared, the corrected draft is answered with the conflict and nothing changes.
// Once the lock is free, the same publication settles the attempt and starts the new one.
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true, 'participant_user_ids' => [ 14 ] ] );
$db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_participants';
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_ok( ( new IARF_Meeting_Draft_Service() )->update( 42, $draft['id'], [ 'expected_revision' => 1, 'title' => 'Corrected fixture meeting' ] ) );
$preview = fixture_ok( $publisher->preview( 42, $draft['id'], 2 ) );
$calls = count( $GLOBALS['fixture_provider_calls'] );
$ledger = $db->pdo->query( 'SELECT COUNT(*) FROM ' . IARF_Request_Idempotency_Store::table() )->fetchColumn();
$db->fail_sql = 'SET lease_token';
$refused = $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 2, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0002' ] );
fixture_assert( is_wp_error( $refused ) && 'meeting_draft_conflict' === $refused->get_error_code(), 'A stopped attempt that cannot be cleared is answered with the conflict.' );
$old = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->get( $receipt['operation_id'], 42 ) );
fixture_assert( 'failed' === $old['state'] && (int) $old['draft_id'] === (int) $draft['id'], 'The stopped attempt stays attached and unchanged.' );
fixture_assert( $calls === count( $GLOBALS['fixture_provider_calls'] ) && 1 === $db->count( 'iarf_meeting_creation_operations' ), 'Nothing is removed and nothing is started.' );
fixture_assert( (int) $ledger === (int) $db->pdo->query( 'SELECT COUNT(*) FROM ' . IARF_Request_Idempotency_Store::table() )->fetchColumn(), 'The refused publication leaves no idempotency record.' );
$row = fixture_ok( ( new IARF_Meeting_Draft_Service() )->get( 42, $draft['id'] ) );
fixture_assert( 'draft' === $row['state'] && null === $row['publication_operation_id'] && 2 === (int) $row['revision'], 'The corrected draft stays editable.' );
$again = fixture_ok( $publisher->publish( 42, $draft['id'], [ 'expected_revision' => 2, 'preview_hash' => $preview['preview_hash'], 'idempotency_key' => 'fixture-publish-key-0002' ] ) );
fixture_assert( $again['operation_id'] !== $receipt['operation_id'] && 'queued' === $again['state'], 'Publishing again settles the attempt once it can be cleared.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $again['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 1 === $db->count( 'iarf_group_meetings' ), 'The new publication completes once.' );

echo "Meeting publication resolution test passed (" . (int) ( $GLOBALS['fixture_assertions'] ?? 0 ) . " assertions).\n";
