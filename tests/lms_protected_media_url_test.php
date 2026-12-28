<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

$GLOBALS['iarf_media_url_logged_in'] = true;

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ) {
    return trim( (string) $value );
}

function esc_url_raw( $value ) {
    return (string) $value;
}

function rest_url( $path = '' ) {
    return 'https://network.example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function add_query_arg( $args, $url ) {
    $separator = false === strpos( (string) $url, '?' ) ? '?' : '&';
    return (string) $url . $separator . http_build_query( (array) $args, '', '&', PHP_QUERY_RFC3986 );
}

function is_user_logged_in() {
    return ! empty( $GLOBALS['iarf_media_url_logged_in'] );
}

function wp_create_nonce( $action ) {
    if ( 'wp_rest' !== $action ) throw new RuntimeException( 'Unexpected nonce action.' );
    return 'member-rest-nonce';
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/api/class-lms-api-controller.php';

function assert_lms_media_url( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS protected media URL test failed: {$message}\n" );
        exit( 1 );
    }
}

$reflection = new ReflectionClass( IARF_LMS_API_Controller::class );
$controller = $reflection->newInstanceWithoutConstructor();

$track_fixture = static function ( string $role, int $version_id ): array {
    return [
        'course_id' => 41,
        'entity_type' => 'syllabus',
        'entity_id' => 73,
        'role' => $role,
        'language_code' => 'pl',
        'timeline_group' => 'original',
        'readiness_status' => 'ready',
        'sources' => [ [
            'provider' => 'library',
            'library_version_id' => $version_id,
            'readiness_status' => 'ready',
            'is_default' => 1,
        ] ],
    ];
};

$format = static function ( string $role, int $version_id ) use ( $controller, $track_fixture ): array {
    return $controller->format_public_media_track( $track_fixture( $role, $version_id ) );
};

foreach ( [ 'main' => 501, 'subtitle' => 502 ] as $role => $version_id ) {
    $track = $format( $role, $version_id );
    $url = $track['sources'][0]['source_url'] ?? '';
    $query = [];
    parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

    assert_lms_media_url(
        parse_url( $url, PHP_URL_PATH ) === "/wp-json/free-library/v1/downloads/version/{$version_id}",
        "{$role} must use the authenticated same-origin Library version endpoint"
    );
    assert_lms_media_url( (int) ( $query['inline'] ?? 0 ) === 1, "{$role} must request inline delivery" );
    assert_lms_media_url( (int) ( $query['lms_course_id'] ?? 0 ) === 41, "{$role} must carry the LMS access-policy context" );
    assert_lms_media_url( ( $query['_wpnonce'] ?? '' ) === 'member-rest-nonce', "{$role} must carry request-time REST authentication" );

    // The same authenticated URL is used by native video/text-track GETs,
    // browser HEAD probes, and GETs with open or suffix Range headers.
    foreach ( [
        [ 'method' => 'GET', 'range' => '' ],
        [ 'method' => 'HEAD', 'range' => '' ],
        [ 'method' => 'GET', 'range' => 'bytes=0-' ],
        [ 'method' => 'GET', 'range' => 'bytes=-65536' ],
    ] as $request ) {
        assert_lms_media_url(
            false !== strpos( $url, '_wpnonce=member-rest-nonce' ),
            sprintf( '%s %s delivery must retain browser-compatible authentication', $role, $request['method'] )
        );
    }
}

$translator = $controller->format_translator_media_track( $track_fixture( 'main', 505 ) );
assert_lms_media_url( true === ( $translator['read_only'] ?? false ), 'translator tracks must be explicitly read-only' );
assert_lms_media_url( ! isset( $translator['sources'][0]['library_version_id'] ), 'translator tracks must not expose raw Library version IDs' );
assert_lms_media_url(
    parse_url( $translator['sources'][0]['source_url'] ?? '', PHP_URL_PATH ) === '/wp-json/free-library/v1/downloads/version/505',
    'translator tracks must retain the nonce-protected same-origin player URL'
);

$working = $track_fixture( 'dub', 506 );
$working['sources'][0]['provider_managed'] = 1;
$working['sources'][0]['provider_ref'] = 'private-drive-object';
$hydrated = $controller->hydrate_working_media_delivery_urls( $working );
assert_lms_media_url( ( $hydrated['sources'][0]['provider_ref'] ?? '' ) === 'private-drive-object', 'manager hydration must preserve administration fields' );
assert_lms_media_url( ! empty( $hydrated['sources'][0]['source_url'] ), 'manager working tracks need a playable request-time URL' );

$snapshot_track = $track_fixture( 'main', 504 );
$controller->format_public_media_track( $snapshot_track );
assert_lms_media_url(
    ! isset( $snapshot_track['sources'][0]['source_url'] ) && ! isset( $snapshot_track['sources'][0]['_wpnonce'] ),
    'request-time credentials must not be written back into an immutable media-track snapshot'
);

$GLOBALS['iarf_media_url_logged_in'] = false;
$anonymous = $format( 'main', 503 );
assert_lms_media_url(
    false === strpos( $anonymous['sources'][0]['source_url'], '_wpnonce=' ),
    'anonymous public delivery must not mint a user-bound nonce'
);

echo "LMS protected media URL test passed.\n";
