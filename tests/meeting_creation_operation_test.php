<?php
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true ] );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'], 'All required resources complete: ' . json_encode( $done ) );
fixture_assert( 5 === count( $GLOBALS['fixture_provider_calls'] ), 'One Zoom, two hierarchy folders, leaf folder and agenda.' );
foreach ( $GLOBALS['fixture_provider_calls'] as $call ) fixture_assert( false === $call[1], 'Every provider call outside transaction.' );
fixture_assert( 1 === $db->count( 'iarf_group_meeting_artifacts' ) && 1 === $db->count( 'iarf_group_meetings' ), 'Provider resources bound to one complete meeting.' );
$operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( 42, $draft['id'] ) );
fixture_assert( 'completed' === $operation['checkpoint']['steps']['agenda']['state'] && 'resource-5' === $operation['checkpoint']['steps']['agenda']['result']['id'], 'Known document ID durably checkpointed.' );
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 5 === count( $GLOBALS['fixture_provider_calls'] ), 'Completed replay never recreates providers.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true ] );
$GLOBALS['fixture_provider_failure'] = 'document';
$stopped = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $stopped['state'] && 0 === $db->count( 'iarf_group_meetings' ), 'Interrupted required doc creation exposes no incomplete meeting.' );
fixture_assert( 'meeting_draft_attention' === $publisher->retry( 42, $draft['id'] )->get_error_code(), 'Ambiguous provider start cannot be blindly retried.' );
$before = count( $GLOBALS['fixture_provider_calls'] );
fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( $before === count( $GLOBALS['fixture_provider_calls'] ), 'Attention worker replay has no duplicate provider call.' );
$operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( 42, $draft['id'] ) );
fixture_assert( 'completed' === $operation['checkpoint']['steps']['drive_folder']['state'] && 'started' === $operation['checkpoint']['steps']['agenda']['state'], 'Known folder preserved separately from ambiguous document.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'participant_user_ids' => [ 14 ] ] );
$db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_participants';
$failed = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $failed['state'] && 'retry' === $failed['recommended_action'] && 0 === $db->count( 'iarf_group_meetings' ) && 0 === $db->count( 'iarf_group_meeting_artifacts' ), 'Verified materialization rollback exposes no canonical partial resources.' );
$before = count( $GLOBALS['fixture_provider_calls'] );
fixture_ok( $publisher->retry( 42, $draft['id'] ) );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && $before === count( $GLOBALS['fixture_provider_calls'] ), 'Retry reuses immutable known provider results.' );
fixture_assert( 1 === $db->count( 'iarf_group_meetings' ) && 1 === $db->count( 'iarf_group_meeting_participants' ), 'Retry materializes complete meeting once.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish();
$GLOBALS['fixture_managers'][42] = [12];
$failed = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $failed['state'] && 'retry' === $failed['recommended_action'] && 0 === $db->count( 'iarf_group_meetings' ), 'Revoked worker actor cannot perform creation.' );
$GLOBALS['fixture_actor'] = 12;
fixture_ok( $publisher->retry( 42, $draft['id'] ) );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
$operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( 42, $draft['id'] ) );
fixture_assert( 'completed' === $done['state'] && 12 === (int) $operation['reauthorized_by'], 'Authorized organiser reauthorizes same operation.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'export_to_calendar' => true, 'calendar_category_id' => 7 ] );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 'calendar_warning' === $done['warnings'][0]['code'], 'Unavailable optional calendar remains explicit warning.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish();
$db->fail_commit = true;
$stopped = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $stopped['state'], 'Ambiguous commit blocks blind materialization retry.' );
fixture_assert( [] === $GLOBALS['fixture_effects'], 'No public hooks before verified commit.' );
$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true ] );
$GLOBALS['fixture_drive_active'] = false;
$disconnected = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'needs_attention' === $disconnected['state'] && 'retry' === $disconnected['recommended_action'], 'Known-safe inactive Drive exposes authorized retry.' );
fixture_assert( 'meeting_draft_provider_unavailable' === $disconnected['errors'][0]['code'] && true === $disconnected['errors'][0]['context']['retryable'] && false === $disconnected['errors'][0]['context']['reconciliation_required'], 'Inactive Drive records explicit safe-retry envelope.' );
fixture_assert( 'Google Drive is unavailable. Reconnect it and retry publication.' === $disconnected['errors'][0]['message'], 'Inactive Drive uses approved recovery message.' );
$operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->find_draft( 42, $draft['id'] ) );
fixture_assert( 'failed' === $operation['state'] && empty( $operation['checkpoint']['steps'] ?? [] ), 'Inactive Drive is refused before any step starts.' );
fixture_assert( [] === $GLOBALS['fixture_provider_calls'] && 0 === $db->count( 'iarf_group_meetings' ), 'Disconnection creates no Zoom resource, folder or meeting.' );
$GLOBALS['fixture_drive_active'] = true;
$retried = fixture_ok( $publisher->retry( 42, $draft['id'] ) );
fixture_assert( $receipt['operation_id'] === $retried['operation_id'] && $draft['id'] === $retried['draft_id'], 'Reconnect retries original draft and immutable operation.' );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'] && 1 === $db->count( 'iarf_meeting_creation_operations' ) && 1 === $db->count( 'iarf_group_meetings' ), 'Reconnected retry completes exactly one operational result.' );
fixture_assert( 1 === count( array_filter( $GLOBALS['fixture_provider_calls'], static fn( $call ) => 'zoom' === $call[0] ) ) && 5 === count( $GLOBALS['fixture_provider_calls'] ), 'Retry reuses Zoom and creates each Drive resource once.' );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true ] );
$GLOBALS['meeting_creation_drive']['outside']['fixture-root'] = true;
$refused = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' !== $refused['state'] && 'gdrive_object_unavailable' === ( $refused['errors'][0]['code'] ?? '' ), 'A parent folder outside the group is refused with the same answer as a missing one.' );
fixture_assert( [] === $GLOBALS['fixture_provider_calls'] && 0 === $db->count( 'iarf_group_meetings' ), 'A refused parent folder creates no Zoom meeting, no folder and no meeting.' );
unset( $GLOBALS['meeting_creation_drive']['outside'] );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'create_agenda' => true, 'generate_zoom' => true ] );
$GLOBALS['meeting_creation_drive']['unavailable']['fixture-root'] = true;
$unreachable = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'meeting_draft_provider_unavailable' === ( $unreachable['errors'][0]['code'] ?? '' ) && true === ( $unreachable['errors'][0]['context']['retryable'] ?? false ), 'A Drive that did not answer is retryable.' );
fixture_assert( [] === $GLOBALS['fixture_provider_calls'] && 0 === $db->count( 'iarf_group_meetings' ), 'An unreachable Drive creates nothing before the retry.' );
unset( $GLOBALS['meeting_creation_drive']['unavailable'] );

$db = fixture_world();
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'artifacts' => [ [ 'kind' => 'other', 'title' => 'Minutes', 'gdrive_file_id' => 'fixture-outside-source', 'link_existing' => true ] ] ] );
$GLOBALS['meeting_creation_drive']['outside']['fixture-outside-source'] = true;
$linked = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'gdrive_object_unavailable' === ( $linked['errors'][0]['code'] ?? '' ) && [] === $GLOBALS['fixture_provider_calls'], 'A linked Drive file outside the group is refused even when the meeting is not kept in Drive.' );
unset( $GLOBALS['meeting_creation_drive']['outside'] );

$db = fixture_world();
$reminders = fixture_ok( IARF_Meeting_Reminder_Service::normalize( [ 'enabled' => true, 'days_before' => [ 3, 1 ], 'audience' => 'selected', 'channels' => [ 'email', 'in_app' ] ] ) );
[ $draft, $publisher, $params, $receipt ] = fixture_publish( [ 'participant_user_ids' => [ 14 ], 'reminders' => $reminders ] );
$done = fixture_ok( ( new IARF_Meeting_Creation_Service() )->run( $receipt['operation_id'] ) );
fixture_assert( 'completed' === $done['state'], 'Meeting publication with automatic reminders completes.' );
$stored = $db->pdo->query( 'SELECT reminders_json FROM wp_iarf_group_meetings' )->fetchColumn();
fixture_assert( $reminders === json_decode( $stored, true ), 'Publication persists the exact normalized reminder configuration on the canonical meeting.' );
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
$read = fixture_ok( ( new IARF_Meetings_Service() )->get_meeting( 42, $done['meeting_id'] ) );
fixture_assert( $reminders === $read['reminders'], 'Published meeting readback retains its reminder settings.' );
$reminders['enabled'] = false;
$updated = fixture_ok( ( new IARF_Meetings_Service() )->update_meeting( 42, $done['meeting_id'], [ 'reminders' => $reminders ] ) );
fixture_assert( $reminders === $updated['reminders'], 'Published meeting settings can disable reminders while retaining the selected lead times and channels.' );

echo 'Meeting creation operation passed (' . $GLOBALS['fixture_assertions'] . " assertions).\n";
