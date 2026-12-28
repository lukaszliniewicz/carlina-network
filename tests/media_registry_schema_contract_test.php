<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$core = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/media-core.php' );
$registry = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php' );
$loader = file_get_contents( $root . '/wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );

if ( false === $core || false === $registry || false === $loader ) {
    fwrite( STDERR, "Cannot read media registry sources.\n" );
    exit( 1 );
}

$checks = [
    'loader includes media schema bootstrap' => [ $loader, '~require_once \$base \. \'inc/media-core\.php\'~' ],
    'schema creates canonical object table' => [ $core, '/iarf_media_objects/' ],
    'schema creates variant table' => [ $core, '/iarf_media_variants/' ],
    'schema creates reference table' => [ $core, '/iarf_media_references/' ],
    'objects have opaque unique identifiers' => [ $core, '/UNIQUE KEY uuid \(uuid\)/' ],
    'objects preserve legacy attachment ids' => [ $core, '/legacy_attachment_id bigint/' ],
    'objects track source generations' => [ $core, '/source_generation bigint/' ],
    'objects track policy generations' => [ $core, '/policy_generation bigint/' ],
    'references allow multiple contexts per object' => [ $core, '/UNIQUE KEY object_reference/' ],
    'registry bumps policy when references change' => [ $registry, '/bump_policy_generation\( \$object_id \)/' ],
];

$failures = [];
foreach ( $checks as $name => [ $source, $pattern ] ) {
    if ( ! preg_match( $pattern, $source ) ) {
        $failures[] = $name;
    }
}

define( 'ABSPATH', __DIR__ . '/' );
require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-media-registry.php';
$normalize_key = new ReflectionMethod( IARF_Media_Registry::class, 'normalize_storage_key' );
foreach ( [ 'parent/../secret', '../secret', 'parent\\..\\secret', 'parent/..', 'parent/%2e%2e/secret' ] as $unsafe_key ) {
    if ( '' !== $normalize_key->invoke( null, $unsafe_key ) ) {
        $failures[] = 'storage keys reject traversal: ' . $unsafe_key;
    }
}
if ( 'media/valid-name_1.jpg' !== $normalize_key->invoke( null, './media//valid-name_1.jpg' ) ) {
    $failures[] = 'valid storage keys retain their segment bytes';
}

if ( $failures ) {
    fwrite( STDERR, "Media registry schema contract failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo 'Media registry schema contract passed (' . ( count( $checks ) + 6 ) . " checks).\n";
