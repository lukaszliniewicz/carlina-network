<?php
/**
 * Meeting drafts without the Library: a new draft keeps its files on this site, and a draft that asks for
 * Google Drive names the storage setting that is missing.
 *
 * The Library is deliberately absent here. The live site (Drive connected, group folder present) is pinned by
 * the shared meeting fixture, which declares the Library present.
 *
 * @package IARFNetwork
 */

$GLOBALS['meeting_fixture_without_library'] = true;
require_once __DIR__ . '/fixtures/meeting_draft_backend.php';

fixture_world();
fixture_assert( ! class_exists( 'Free_Library', false ) && ! class_exists( 'Free_Library_Google_Drive_API', false ), 'The Library and its Drive connection are absent in this run.' );

$without_storage = static function (): array {
	$payload = fixture_ready_payload();
	unset( $payload['storage_provider'] );
	return $payload;
};

// A new draft with no storage choice keeps its files on this site, with or without a group folder.
$draft = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, $without_storage() ) );
fixture_assert( 'local' === ( $draft['payload']['storage_provider'] ?? null ), 'A new draft without the Library starts with the site storage.' );

$GLOBALS['fixture_group_meta'][42]['iarf_meetings_gdrive_parent_id'] = 'folder-42';
$with_folder = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, $without_storage() ) );
fixture_assert( 'local' === ( $with_folder['payload']['storage_provider'] ?? null ), 'A group folder does not make Drive the default without the Library.' );

// A draft that asks for Drive is refused at preview, and the message names the storage setting.
$asks_for_drive = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, array_replace( $without_storage(), [ 'storage_provider' => 'gdrive', 'gdrive_parent_id' => 'folder-42' ] ) ) );
$preview        = fixture_ok( ( new IARF_Meeting_Draft_Publication_Service() )->preview( 42, $asks_for_drive['id'], $asks_for_drive['revision'] ) );
fixture_assert( false === $preview['ready'], 'A draft that asks for Google Drive is not ready without the Library.' );
$drive_errors = array_values( array_filter( $preview['errors'], static fn( $error ): bool => 'drive_unavailable' === ( $error['code'] ?? '' ) ) );
fixture_assert( 1 === count( $drive_errors ), 'The refusal names Google Drive as unavailable.' );
fixture_assert( 'storage_provider' === ( $drive_errors[0]['field'] ?? '' ), 'The refusal points at the storage setting.' );
fixture_assert( str_contains( (string) ( $drive_errors[0]['message'] ?? '' ), 'Store the files on this site instead' ), 'The refusal says where the files can go instead.' );

// The site storage draft is ready to publish, so the default is a working one.
$local = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, fixture_ready_payload() ) );
$local_preview = fixture_ok( ( new IARF_Meeting_Draft_Publication_Service() )->preview( 42, $local['id'], $local['revision'] ) );
fixture_assert( true === $local_preview['ready'], 'A draft on the site storage is ready without the Library.' );

echo 'Meeting draft storage without the Library passed: ', $GLOBALS['fixture_assertions'], " assertions\n";
