<?php
/**
 * New meeting drafts on the live site: Google Drive is the default only where the group has its meeting folder.
 *
 * The shared fixture declares the Library present, which is the live site. The Library-absent counterpart is
 * meeting_draft_storage_without_library_test.php.
 *
 * @package IARFNetwork
 */

require_once __DIR__ . '/fixtures/meeting_draft_backend.php';

fixture_world();
fixture_assert( class_exists( 'Free_Library', false ), 'The live fixture declares the Library present.' );

$without_storage = static function (): array {
	$payload = fixture_ready_payload();
	unset( $payload['storage_provider'] );
	return $payload;
};

$no_folder = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, $without_storage() ) );
fixture_assert( 'local' === ( $no_folder['payload']['storage_provider'] ?? null ), 'A group without its meeting folder starts with the site storage.' );

$GLOBALS['fixture_group_meta'][42]['iarf_meetings_gdrive_parent_id'] = 'folder-42';
$with_folder = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, $without_storage() ) );
fixture_assert( 'gdrive' === ( $with_folder['payload']['storage_provider'] ?? null ), 'With Drive connected and the meeting folder set, a new draft starts on Drive.' );

$chosen = fixture_ok( ( new IARF_Meeting_Draft_Service() )->create( 42, fixture_ready_payload() ) );
fixture_assert( 'local' === ( $chosen['payload']['storage_provider'] ?? null ), 'A storage choice sent by the author is kept.' );

echo 'Meeting draft storage default on the live site passed: ', $GLOBALS['fixture_assertions'], " assertions\n";
