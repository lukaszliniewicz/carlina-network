<?php
/** Participant materialization failure rolls back the complete operational unit. */
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';
$db = fixture_world();
$service = new IARF_Meetings_Service();
$params = fixture_ready_payload( [ 'participant_user_ids' => [ 14, 99 ], 'notification_audience' => 'selected', 'idempotency_key' => 'fixture-participants-0001' ] );
$db->fail_sql = 'INSERT INTO wp_iarf_group_meeting_participants';
$error = $service->create_meeting( 42, $params );
fixture_assert( is_wp_error( $error ) && 'meeting_participants_write_failed' === $error->get_error_code(), 'Legacy response retains participant persistence error.' );
fixture_assert( 0 === $db->count( 'iarf_group_meetings' ) && 0 === $db->count( 'iarf_group_meeting_participants' ), 'Failed participant materialization exposes no partial canonical meeting.' );
fixture_assert( [] === $GLOBALS['fixture_effects'] && [] === $GLOBALS['fixture_provider_calls'], 'No postcommit effects after participant rollback.' );
$op = $error->get_error_data()['operation_id'];
$result = fixture_ok( $service->create_meeting( 42, $params ) );
fixture_assert( $result['id'] > 0 && 1 === $db->count( 'iarf_group_meetings' ) && 2 === $db->count( 'iarf_group_meeting_participants' ), 'Same durable operation completes after safe rollback.' );
fixture_assert( 1 === $db->count( 'iarf_meeting_creation_operations' ) && $op > 0, 'Retry does not allocate another operation.' );
fixture_assert( 1 === count( $GLOBALS['fixture_effects'] ), 'Created hook occurs only on successful commit.' );
echo 'Meeting creation participant boundary passed (' . $GLOBALS['fixture_assertions'] . " assertions).\n";
