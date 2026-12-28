<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$artifact_media = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meeting-artifact-media-service.php' );
$deletion_service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meeting-deletion-service.php' );
$gdrive = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/gdrive-service.php' );
$frontend_paths = [
    '/frontend/src/features/groups/pages/GroupMeetings.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingFormModal.tsx',
    '/frontend/src/features/groups/components/meetings/drafts/meetingDraftValues.ts',
    '/frontend/src/features/groups/components/meetings/MeetingDetailModal.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingArtifacts.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingArtifactCreator.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingDraftDocuments.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingDocumentsPanel.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingSettingsPanel.tsx',
    '/frontend/src/features/groups/components/meetings/MeetingEditors.tsx',
];
$frontend = '';
foreach ( $frontend_paths as $frontend_path ) {
    $source = file_get_contents( $root . $frontend_path );
    if ( false === $source ) {
        $frontend = false;
        break;
    }
    $frontend .= "\n" . $source;
}
if ( false === $service || false === $artifact_media || false === $deletion_service || false === $gdrive || false === $frontend ) {
    fwrite( STDERR, "Cannot read meeting storage lifecycle sources.\n" );
    exit( 1 );
}

$creation = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meeting-creation-service.php' );
$prepare_position = strpos( $creation, '->prepare( $operation, $effect )' );
$materialize_position = strpos( $creation, '$this->materialize_operation( $operation, $prepared )' );

// Drive-link identity and no-folder behavior now execute through the real
// artifact command/facade in meeting_artifact_command_persistence_test.php.
// Whole-meeting delete ordering and partial cleanup outcomes now execute in
// meeting_deletion_persistence_test.php and the production browser fixture.
// The old cleanup-before-SQL/retry-copy assertions required unsafe behavior.
$checks = [
    'provider preparation precedes atomic canonical materialization' =>
        false !== $prepare_position && false !== $materialize_position && $prepare_position < $materialize_position,
    'Drive cleanup uses recoverable Google Drive Trash' =>
        (bool) preg_match( '/private function trash_meeting_drive_folder.*->delete_file\( \$folder_id \)/s', $service ),
    'an already missing Drive folder counts as cleaned' =>
        (bool) preg_match( '/public function delete_file.*getCode\(\) === 404.*return true/s', $gdrive ),
    'empty private local meeting directories are removed' =>
        str_contains( $deletion_service, 'IARF_Meeting_Artifact_Media_Service::remove_empty_local_meeting_dir(' )
        && str_contains( $artifact_media, 'public static function remove_empty_local_meeting_dir(' ),
    'meeting UI exposes an explicit no-copy Drive link source' =>
        1 === preg_match( '/value="drive_link">\s*\{__\(\'Link Drive file \(no copy\)\', \'iarf-network\'\)\}/', $frontend )
        && false !== strpos( $frontend, "link_existing: a.source === 'drive_link'" )
        && false !== strpos( $frontend, "draft.source === 'drive_link'" ),
    'deletion warning explains Drive and local cleanup behavior' =>
        false !== strpos( $frontend, 'Google Drive meeting folder will be moved to Trash' )
        && false !== strpos( $frontend, 'private local files will be permanently deleted' ),
];

$failures = [];
foreach ( $checks as $name => $passed ) {
    if ( ! $passed ) $failures[] = $name;
}

if ( $failures ) {
    fwrite( STDERR, "Meeting storage lifecycle contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Meeting storage lifecycle contract passed (' . count( $checks ) . " checks).\n";
