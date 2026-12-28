<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$service = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meetings-service.php' );
$media = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meeting-artifact-media-service.php' );
$command = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-meeting-artifact-command-service.php' );
$schema = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/meetings-core.php' );
if ( false === $service || false === $media || false === $command || false === $schema ) {
    fwrite( STDERR, "Cannot read meeting artifact media sources.\n" );
    exit( 1 );
}
$artifact_media = $service . "\n" . $command . "\n" . $media;

// Static packaging and portable-delivery guards only. Checked upload persistence,
// retained bytes after uncertainty, and deletion order are exercised through the
// real owners in meeting_artifact_command_persistence_test.php.
$checks = [
    'artifacts retain canonical object identifiers' => [ $schema, '/media_object_uuid char\(36\)/' ],
    'artifacts use private group references' => [ $artifact_media, "/'reference_type'\s*=>\s*'meeting_artifact'.*'visibility'\s*=>\s*'group_private'/s" ],
    'artifact copies are checksum verified' => [ $artifact_media, '/meeting_artifact_storage_verification_failed/' ],
    'artifact derivatives use durable jobs' => [ $artifact_media, '/schedule_meeting_artifact\s*\(/' ],
    'artifact variants are copied into canonical storage' => [ $artifact_media, '/sync_artifact_variants\s*\(/' ],
    'downloads use generic portable delivery' => [ $artifact_media, '/IARF_Media_Delivery_Service::url_for\( \$object, \'original\' \)/' ],
    'preview URLs use generic portable delivery' => [ $artifact_media, '/IARF_Media_Delivery_Service::url_for\( \$object, sanitize_key/' ],
    'existing local artifacts have a migration command' => [ $artifact_media, '/migrate-meeting-artifacts/' ],
    'meeting staging refuses public site directories' => [ $artifact_media, '/IARF_Media_Private_Folder::choose\s*\(/' ],
    'meeting derivatives use the private work directory' => [ $artifact_media, "/work_dir\( 'meeting-artifacts' \)/" ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "Meeting artifact media contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Meeting artifact media contract passed (' . count( $checks ) . " checks).\n";
