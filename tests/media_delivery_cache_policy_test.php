<?php

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php';

$cache_control = new ReflectionMethod( IARF_Media_Delivery_Service::class, 'cache_control' );
$cache_control->setAccessible( true );

$policy = static function ( array $object, array $references, string $mime_type, bool $is_public, bool $hash_verified = false ) use ( $cache_control ): string {
    return (string) $cache_control->invoke( null, $object, $references, $mime_type, $is_public, $hash_verified );
};

$failures = [];
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};

$assert(
    $policy(
        [ 'kind' => 'group_avatar' ],
        [ [ 'reference_type' => 'group_avatar', 'visibility' => 'group_public' ] ],
        'image/webp',
        true,
    ) === 'public, max-age=60, must-revalidate',
    'Public group-avatar delivery must be short-lived and revalidating after a privacy downgrade.',
);

$assert(
    $policy(
        [ 'kind' => 'group_avatar' ],
        [ [ 'reference_type' => 'group_avatar', 'visibility' => 'group_private' ] ],
        'image/webp',
        false,
    ) === 'private, max-age=300',
    'Private image delivery must retain its existing private cache policy.',
);

$assert(
    $policy(
        [ 'kind' => 'group_avatar' ],
        [ [ 'reference_type' => 'group_avatar', 'visibility' => 'group_private' ] ],
        'application/pdf',
        false,
    ) === 'private, no-store',
    'Private non-image delivery must remain no-store.',
);

$assert(
    $policy(
        [ 'kind' => 'user_avatar' ],
        [ [ 'visibility' => 'user_avatar_public' ] ],
        'image/webp',
        true,
    ) === 'public, max-age=60, must-revalidate',
    'An unversioned public user-avatar alias must revalidate after a privacy downgrade.',
);

$assert(
    $policy(
        [ 'kind' => 'user_avatar' ],
        [ [ 'visibility' => 'user_avatar_public' ] ],
        'image/webp',
        true,
        true,
    ) === 'public, max-age=31536000, s-maxage=600, immutable',
    'A verified-hash public user-avatar URL must retain its immutable cache policy.',
);

$assert(
    $policy(
        [ 'kind' => 'user_avatar' ],
        [
            [ 'visibility' => 'user_avatar_public' ],
            [ 'visibility' => 'group_public' ],
        ],
        'image/webp',
        true,
        true,
    ) === 'public, max-age=60, must-revalidate',
    'Mixed public references must remain short-lived even when the content hash verifies.',
);

$course_picture = [ [ 'visibility' => 'user_private' ], [ 'reference_type' => 'lms_course', 'visibility' => 'public' ] ];
$assert(
    $policy( [ 'kind' => 'image' ], $course_picture, 'image/webp', true, true ) === 'public, max-age=2592000, s-maxage=600, immutable',
    'A published course picture with a verified hash must stay in the browser.',
);
$assert(
    $policy( [ 'kind' => 'image' ], $course_picture, 'image/webp', true ) === 'public, max-age=60, must-revalidate',
    'A published course picture must be asked for again when its address does not name its content.',
);
$assert(
    $policy( [ 'kind' => 'video' ], $course_picture, 'video/mp4', true, true ) === 'public, max-age=60, must-revalidate',
    'Only pictures may be kept: a recording must be asked for again.',
);
$assert(
    $policy( [ 'kind' => 'image' ], [ [ 'reference_type' => 'activity', 'visibility' => 'group_public' ] ], 'image/webp', true, true ) === 'public, max-age=60, must-revalidate',
    'A picture in a group, which may turn private, must stay short-lived.',
);
$assert(
    $policy( [ 'kind' => 'image' ], $course_picture, 'image/webp', false, true ) === 'private, max-age=300',
    'A picture not open to everyone must never be kept by a shared cache.',
);

if ( $failures ) {
    fwrite( STDERR, "Media delivery cache policy test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Media delivery cache policy test passed (11 checks).\n";
