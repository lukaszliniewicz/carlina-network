<?php
if ( defined( 'IARF_MEETING_CREATION_FIXTURE_LIBRARY' ) && IARF_MEETING_CREATION_FIXTURE_LIBRARY ) { require_once __DIR__ . '/fixtures/meeting_creation_legacy_backend.php'; return; }
/** Public legacy creation adapter against real stores and disposable SQL. */
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
$db = fixture_world();
$service = new IARF_Meetings_Service();
$params = fixture_ready_payload( [ 'idempotency_key' => 'fixture-direct-key-0001', 'notification_subject' => 'Frozen subject', 'send_notifications' => true, 'notify_all' => true ] );
$created = fixture_ok( $service->create_meeting( 42, $params ) );
fixture_assert( $created['id'] > 0 && 42 === $created['group_id'] && 'scheduled' === $created['status'], 'Legacy success response retains canonical scope and status.' );
fixture_assert( false === $created['publish_activity'] && 0 === $created['activity_id'] && false === $created['notify_all'], 'Silent meeting retains no published activity or expanded notify.' );
fixture_assert( false === $created['idempotency_replay'] && false === $created['replayed'], 'Fresh response replay flags remain compatible.' );
$operation = fixture_ok( ( new IARF_Meeting_Creation_Operation_Store() )->get_for_worker( 1 ) );
fixture_assert( 'Frozen subject' === $operation['plan']['effective_payload']['notification_subject'] && false === $operation['plan']['effective_payload']['send_notifications'] && false === $operation['plan']['effective_payload']['send_email_notifications'], 'Subject snapshot remains frozen; silent creation suppresses notification intents.' );
$replay = fixture_ok( $service->create_meeting( 42, $params ) );
fixture_assert( $created['id'] === $replay['id'] && true === $replay['replayed'], 'Synchronous replay reads same result.' );
fixture_assert( 1 === $db->count( 'iarf_group_meetings' ) && 1 === count( $GLOBALS['fixture_effects'] ), 'Legacy replay repeats no primary insertion or created hook.' );
$db->query( 'DELETE FROM wp_iarf_request_idempotency' );
fixture_assert( $created['id'] === fixture_ok( $service->create_meeting( 42, $params ) )['id'], 'Permanent request identity survives HTTP-ledger cleanup.' );
$params['title'] = 'Conflicting title';
$conflict = $service->create_meeting( 42, $params );
fixture_assert( is_wp_error( $conflict ) && 'idempotency_conflict' === $conflict->get_error_code() && 409 === $conflict->get_error_data()['status'], 'Same permanent request identity rejects different payload.' );
foreach ( [ [ 'title' => '' ], [ 'start_at' => '' ], [ 'timezone' => 'invalid-zone' ] ] as $index => $invalid ) {
    $result = $service->create_meeting( 42, array_replace( fixture_ready_payload(), $invalid ) );
    fixture_assert( is_wp_error( $result ) && [ 'missing_title', 'missing_start', 'invalid_timezone' ][$index] === $result->get_error_code(), 'Legacy pure validation code remains compatible.' );
}
fixture_assert( 1 === $db->count( 'iarf_meeting_creation_operations' ), 'Invalid requests start no operation.' );

$db = fixture_world();
$manual = fixture_ok( $service->create_meeting( 42, fixture_ready_payload( [ 'zoom_join_url' => 'https://example.invalid/manual', 'zoom_passcode' => 'pass', 'notification_audience' => 'selected', 'participant_user_ids' => [ 14, 99 ] ] ) ) );
fixture_assert( 'https://example.invalid/manual' === $manual['zoom_join_url'] && 'pass' === $manual['zoom_passcode'] && false === $manual['zoom_created'], 'Manual Zoom fields remain compatible.' );
fixture_assert( 'selected' === $manual['notification_audience'] && 2 === $db->count( 'iarf_group_meeting_participants' ), 'Selected group and outside member IDs persisted.' );
$empty = $service->create_meeting( 42, fixture_ready_payload( [ 'notification_audience' => 'selected', 'generate_zoom' => true ] ) );
fixture_assert( 'meeting_participants_required' === $empty->get_error_code() && [] === $GLOBALS['fixture_provider_calls'], 'Empty selected mode rejects before provider calls.' );
$bad_mode = $service->create_meeting( 42, fixture_ready_payload( [ 'notification_audience' => 'invalid' ] ) );
fixture_assert( 'meeting_notification_audience_invalid' === $bad_mode->get_error_code(), 'Invalid audience is never widened silently.' );
$null_mode = $service->create_meeting( 42, fixture_ready_payload( [ 'notification_audience' => null ] ) );
fixture_assert( 'meeting_notification_audience_invalid' === $null_mode->get_error_code(), 'Explicit null audience is not an omitted field.' );

$db = fixture_world();
$poll = fixture_ok( $service->create_meeting( 42, fixture_ready_payload( [ 'schedule_mode' => 'poll', 'poll' => [ 'poll_options' => [ '2099-01-15 10:00' ] ] ] ) ) );
fixture_assert( 'polling' === $poll['status'] && null === $poll['start_at'] && $poll['scheduling_poll_id'] > 0, 'Legacy polling response has linked scheduling poll and no called date.' );

$db = fixture_world();
$calendar = fixture_ok( $service->create_meeting( 42, fixture_ready_payload( [ 'export_to_calendar' => true, 'calendar_category_id' => 7 ] ) ) );
fixture_assert( ! empty( $calendar['calendar_warning'] ) && $calendar['id'] > 0, 'Optional calendar warning stays in legacy response.' );

$db = fixture_world();
$GLOBALS['fixture_provider_failure'] = 'leaf';
$failure = $service->create_meeting( 42, fixture_ready_payload( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'idempotency_key' => 'fixture-failed-drive-0001' ] ) );
fixture_assert( is_wp_error( $failure ) && 0 === $db->count( 'iarf_group_meetings' ), 'Required Drive failure leaves no incomplete canonical meeting.' );
$before = count( $GLOBALS['fixture_provider_calls'] );
$again = $service->create_meeting( 42, fixture_ready_payload( [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'fixture-root', 'idempotency_key' => 'fixture-failed-drive-0001' ] ) );
fixture_assert( is_wp_error( $again ) && $before === count( $GLOBALS['fixture_provider_calls'] ) && $failure->get_error_data()['operation_id'] === $again->get_error_data()['operation_id'], 'Legacy error replay retains operation without duplicate folders.' );
$db = fixture_world();
$invalid_selection = fixture_ready_payload( [ 'notification_audience' => 'selected', 'participant_user_ids' => [ 14, 998 ], 'generate_zoom' => true, 'idempotency_key' => 'fixture-invalid-selection-001' ] );
$invalid_direct = $service->create_meeting( 42, $invalid_selection );
fixture_assert( is_wp_error( $invalid_direct ) && 'meeting_draft_invalid' === $invalid_direct->get_error_code() && 400 === $invalid_direct->get_error_data()['status'] && 'participant_user_ids' === $invalid_direct->get_error_data()['field'], 'Direct selected publication rejects a valid-plus-deleted selection without trimming.' );
fixture_assert( 0 === $db->count( 'iarf_meeting_creation_operations' ) && 0 === $db->count( 'iarf_group_meetings' ) && [] === $GLOBALS['fixture_provider_calls'], 'Rejected direct selection starts no operation or provider effect.' );
$draft_service = new IARF_Meeting_Draft_Service();
$invalid_draft = fixture_ok( $draft_service->create( 42, $invalid_selection ) );
fixture_assert( [ 14, 998 ] === $invalid_draft['payload']['participant_user_ids'], 'Incomplete draft preserves shape-valid references for publication review.' );
$draft_publisher = new IARF_Meeting_Draft_Publication_Service();
$invalid_preview = fixture_ok( $draft_publisher->preview( 42, $invalid_draft['id'], 1 ) );
fixture_assert( ! $invalid_preview['ready'] && 'participant_user_ids' === $invalid_preview['errors'][0]['field'] && $invalid_direct->get_error_code() === $invalid_preview['errors'][0]['code'], 'Draft preview shares the direct selected participant rejection.' );
$invalid_publish = $draft_publisher->publish( 42, $invalid_draft['id'], [ 'expected_revision' => 1, 'preview_hash' => $invalid_preview['preview_hash'], 'idempotency_key' => 'fixture-invalid-draft-publish-001' ] );
fixture_assert( is_wp_error( $invalid_publish ) && 'meeting_draft_notready' === $invalid_publish->get_error_code() && 400 === $invalid_publish->get_error_data()['status'], 'Draft publication rejects invalid selected references with field report.' );
fixture_assert( 0 === $db->count( 'iarf_meeting_creation_operations' ) && 0 === $db->count( 'iarf_group_meetings' ) && [] === $GLOBALS['fixture_provider_calls'], 'Both publication paths reject mixed invalid IDs atomically.' );
$invalid_shape = $service->create_meeting( 42, fixture_ready_payload( [ 'notification_audience' => 'selected', 'participant_user_ids' => [ 14, 'not-an-id' ], 'generate_zoom' => true ] ) );
fixture_assert( is_wp_error( $invalid_shape ) && 'meeting_draft_invalid' === $invalid_shape->get_error_code(), 'Selected malformed IDs are rejected before integer filtering.' );

echo 'Meeting creation persistence passed (' . $GLOBALS['fixture_assertions'] . " assertions).\n";
