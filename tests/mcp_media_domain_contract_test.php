<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$sources = [
    'controller' => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/api/class-image-import-controller.php' ),
    'importer'   => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php' ),
    'picture_limits' => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php' ),
    'ingest'     => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-protected-media-ingest-service.php' ),
    'bridge'     => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-attachment-bridge.php' ),
    'derivative' => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-derivative-service.php' ),
    'mcp'        => file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-mcp-server.php' ),
    'generator'  => file_get_contents( $root . '/ops/build-route-policy-inventory.php' ),
];
foreach ( $sources as $name => $source ) {
    if ( false === $source ) {
        fwrite( STDERR, "Cannot read {$name} source.\n" );
        exit( 1 );
    }
}

$checks = [
    'protected and editorial preview/write routes are registered' => [ $sources['controller'], "#'/image-import/preview'#" ],
    'JSON base64 is bounded before decode' => [ $sources['controller'], "/'content_base64'.*'maxLength'/s" ],
    'animated images have an expanded-pixel ceiling' => [ $sources['picture_limits'], "/image_import_animation_expansion_exceeded/" ],
    'writes require caller idempotency keys' => [ $sources['controller'], '~\'idempotency_key\'.*\'required\'\s*=>\s*\$write~s' ],
    'image idempotency uses atomic option claims' => [ $sources['importer'], '/add_option\\( \\$option_key, \\$claim/' ],
    'image idempotency fingerprints the complete normalized input' => [ $sources['importer'], '/\\$input = \\$this->stable_sort\\( \\$input \\)/' ],
    'protected attachments cannot cross into editorial storage' => [ $sources['importer'], "/'image_import_privacy_boundary'/" ],
    'generic protected imports cannot request public visibility' => [ $sources['importer'], "/\\[ 'admin_private', 'user_private', 'members' \\]/" ],
    'administrator protected imports require a registered usage policy' => [ $sources['importer'], "/iarf_image_import_admin_usage_policies[\\s\\S]*image_import_usage_invalid/" ],
    'private staging verifies both bytes and checksum' => [ $sources['ingest'], '/\\$staged_bytes[\\s\\S]*\\$staged_checksum[\\s\\S]*hash_equals/' ],
    'failed protected ingests expose true canonical compensation' => [ $sources['ingest'], '/public static function compensate_attachment/' ],
    'bridge removes canonical bytes if registry commit fails' => [ $sources['bridge'], '/is_wp_error\\( \\$updated \\)[\\s\\S]*\\$driver->delete/' ],
    'temporary derivative materializations are cleaned immediately' => [ $sources['derivative'], '/finally[\\s\\S]*cleanup_source_file/' ],
    'batch operations cannot bypass the explicit delete tool' => [ $sources['mcp'], '/in_array\\( \\$method, \\[ \'GET\', \'POST\', \'PUT\', \'PATCH\' \\], true \\)/' ],
    'route policy explicitly distinguishes Digest publisher permission' => [ $sources['generator'], "/postlib25_digest_controller::can_publish_item[\\s\\S]*publish_posts/" ],
    'route policy records image and Digest caller-key idempotency' => [ $sources['generator'], '/required-caller-key/' ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) $failures[] = $name;
}
if ( $failures ) {
    fwrite( STDERR, "MCP/media domain contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'MCP/media domain contract passed (' . count( $checks ) . " checks).\n";
