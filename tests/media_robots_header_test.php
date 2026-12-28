<?php

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php';

function robots_header_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "FAIL: {$message}\n" );
        exit( 1 );
    }
}

$sent = [];
$removed = [];
$header = static function ( string $line ) use ( &$sent ): void {
    $sent[] = $line;
};
$remove = static function ( string $name ) use ( &$removed ): void {
    $removed[] = $name;
};

// A public file, such as a course cover, may be found in image search: no directive is sent,
// and the noindex that WordPress adds to REST answers is taken away.
IARF_Media_Delivery_Service::send_robots_headers( true, $header, $remove );
robots_header_assert( [] === $sent, 'a public file sends no robots directive' );
robots_header_assert( [ 'X-Robots-Tag' ] === $removed, 'a public file has WordPress\'s REST noindex removed' );

// Anything else, including a file opened through a share link, keeps the directive.
$sent = [];
$removed = [];
IARF_Media_Delivery_Service::send_robots_headers( false, $header, $remove );
robots_header_assert( [ 'X-Robots-Tag: noindex, noimageindex' ] === $sent, 'a file that is not public keeps noindex, noimageindex' );
robots_header_assert( [] === $removed, 'a file that is not public leaves WordPress\'s header alone' );

// Which files count as published by the site.
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
}
require dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-access-policy.php';
$published = static fn( string $type, string $visibility ): bool => IARF_Media_Access_Policy::is_site_publication( [ [ 'reference_type' => $type, 'reference_id' => 1, 'role' => 'image', 'visibility' => $visibility ] ] );
robots_header_assert( $published( 'lms_course', 'public' ), 'a published course cover may be found in image search' );
robots_header_assert( ! $published( 'lms_course', 'user_private' ), 'a private course picture may not' );
robots_header_assert( ! $published( 'user_library', 'user_avatar_public' ), 'a portrait that visitors can open stays out of image search' );
robots_header_assert( ! $published( 'group_media', 'public' ), 'a group picture stays out of image search' );

echo "Media robots header tests passed.\n";
