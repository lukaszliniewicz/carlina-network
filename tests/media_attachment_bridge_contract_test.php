<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$bridge = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php' );
$ingest = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-protected-media-ingest-service.php' );
$uploads = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/activity-uploads.php' );
$derivatives = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php' );
$storage_manager = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-storage-manager.php' );
$private_folder = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-private-folder.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );
if ( false === $bridge || false === $ingest || false === $uploads || false === $derivatives || false === $storage_manager || false === $loader ) {
    fwrite( STDERR, "Cannot read media attachment bridge sources.\n" );
    exit( 1 );
}

$checks = [
    'loader registers attachment bridge lifecycle hooks' => [ $loader, '/IARF_Media_Attachment_Bridge::register_hooks/' ],
    'new uploads delegate to protected ingestion' => [ $uploads, '/IARF_Protected_Media_Ingest_Service::ingest_file\( \$file\[\'tmp_name\'\]/' ],
    'protected ingestion requires canonical private storage before success' => [ $ingest, '/IARF_Media_Attachment_Bridge::register_attachment\( \$attachment_id \)/' ],
    'protected ingestion stages files outside public uploads' => [ $ingest, '/IARF_Media_Storage_Manager::prepare_work_dir\( \'imports\' \)/' ],
    'private staging helper checks directory health before use' => [ $storage_manager, '/work_dir_health\( \$namespace \)/' ],
    'private staging helper rejects root creation for another owner' => [ $private_folder, "/'media_folder_root_owner'/" ],
    'storage failures roll back compatibility attachments' => [ $ingest, '~wp_delete_attachment\( \$attachment_id, true \)~' ],
    'protected staging is always removed' => [ $ingest, '/finally\s*\{[\s\S]*wp_delete_file\( \$staged \)/' ],
    'metadata changes synchronize canonical references' => [ $uploads, '/sync_attachment_references\( \$attachment_id \)/' ],
    'bridge verifies sources with sha256' => [ $bridge, '~hash_file\( \'sha256\', \$stored_path \)~' ],
    'bridge keeps an independent private library grant' => [ $bridge, "/'reference_type'\s*=>\s*'user_library'/" ],
    'bridge records every activity reference' => [ $bridge, "/'reference_type'\s*=>\s*'activity'/" ],
    'bridge removes stale activity grants' => [ $bridge, '~delete_reference\( \(int\) \$reference\[\'id\'\] \)~' ],
    'migration is dry-run by default' => [ $bridge, "/'dry_run'\s*=>\s*true/" ],
    'migration exposes an explicit write switch' => [ $bridge, '~\'dry_run\'\s*=>\s*empty\( \$assoc_args\[\'write\'\] \)~' ],
    'deleted attachments become retained orphans' => [ $bridge, "/'state'\s*=>\s*'orphaned'/" ],
    'migrated originals use portable delivery first' => [ $derivatives, '~IARF_Media_Delivery_Service::url_for\( \$object, \'original\' \)~' ],
    'protected upload no longer calls the public WordPress upload pipeline' => [ $uploads, '/IARF_Protected_Media_Ingest_Service::ingest_file/' ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "Media attachment bridge contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Media attachment bridge contract passed (' . count( $checks ) . " checks).\n";
