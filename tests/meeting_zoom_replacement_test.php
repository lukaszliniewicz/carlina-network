<?php
/** Replacing or clearing the link of a generated Zoom meeting deletes that Zoom meeting, once, and only when the link changes. */
if ( PHP_SAPI !== 'cli' ) exit( 1 );

require_once __DIR__ . '/fixtures/meeting_draft_backend.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-meetings-service.php';

function zoom_replacement_deleted(): array {
    $deleted = [];
    foreach ( $GLOBALS['fixture_provider_calls'] as $call ) {
        if ( 'zoom-delete' === $call[0] ) $deleted[] = $call[2];
    }
    return $deleted;
}

$db = fixture_world();
$service = new IARF_Meetings_Service();

$generated = fixture_ok( $service->create_meeting( 42, fixture_ready_payload( [
    'generate_zoom' => true,
    'publish_activity' => false,
    'idempotency_key' => 'zoom-replacement-key-0001',
] ) ) );
fixture_assert( true === $generated['zoom_created'] && '123456789' === (string) $generated['zoom_meeting_id'], 'the meeting starts with a generated Zoom meeting' );
$generated_id = $generated['id'];

fixture_ok( $service->update_meeting( 42, $generated_id, [ 'zoom_join_url' => 'https://example.invalid/zoom' ] ) );
fixture_assert( [] === zoom_replacement_deleted(), 'sending the link the meeting already has deletes nothing at Zoom' );

$replaced = fixture_ok( $service->update_meeting( 42, $generated_id, [ 'zoom_join_url' => 'https://example.invalid/manual' ] ) );
fixture_assert( [ '123456789' ] === zoom_replacement_deleted(), 'replacing the link deletes the generated Zoom meeting once' );
fixture_assert( false === $replaced['zoom_created'] && 'https://example.invalid/manual' === $replaced['zoom_join_url'], 'the meeting now carries the link that was sent' );

fixture_ok( $service->update_meeting( 42, $generated_id, [ 'title' => 'Renamed meeting' ] ) );
fixture_assert( [ '123456789' ] === zoom_replacement_deleted(), 'an edit that leaves the link alone deletes nothing more' );

$second = fixture_ok( $service->create_meeting( 42, fixture_ready_payload( [
    'title' => 'Second generated meeting',
    'generate_zoom' => true,
    'publish_activity' => false,
    'idempotency_key' => 'zoom-replacement-key-0002',
] ) ) );
fixture_ok( $service->update_meeting( 42, $second['id'], [ 'zoom_join_url' => '' ] ) );
fixture_assert( [ '123456789', '123456789' ] === zoom_replacement_deleted(), 'clearing the link of a generated meeting deletes its Zoom meeting' );
fixture_assert( false === fixture_ok( $service->update_meeting( 42, $second['id'], [ 'title' => 'Second, without a link' ] ) )['zoom_created'], 'a cleared meeting no longer refers to Zoom' );

echo "Meeting Zoom replacement tests passed.\n";
