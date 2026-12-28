<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['media_identity_user_id'] = 0;
$GLOBALS['media_probe_events'] = [];
$GLOBALS['media_storage_stat_calls'] = 0;

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function sanitize_text_field( $value ) {
    return trim( (string) $value );
}

function absint( $value ) {
    return abs( (int) $value );
}

function sanitize_mime_type( $value ) {
    return trim( (string) $value );
}

function get_current_user_id() {
    return (int) $GLOBALS['media_identity_user_id'];
}

function user_can( $user_id, $capability ) {
    unset( $user_id, $capability );
    return false;
}

function get_current_blog_id() {
    return 1;
}

function wp_salt( $scheme = 'auth' ) {
    return 'media-identity-test-' . $scheme;
}

function rest_url( $path = '' ) {
    return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function esc_url_raw( $url ) {
    return (string) $url;
}

function add_query_arg( $key_or_args, $value_or_url, $url = null ) {
    if ( is_array( $key_or_args ) ) {
        $args = $key_or_args;
        $url = $value_or_url;
    } else {
        $args = [ (string) $key_or_args => $value_or_url ];
    }
    $parts = parse_url( (string) $url );
    $query = [];
    parse_str( (string) ( $parts['query'] ?? '' ), $query );
    $query = array_merge( $query, $args );
    $base = ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' );
    if ( isset( $parts['port'] ) ) $base .= ':' . $parts['port'];
    $base .= $parts['path'] ?? '';
    return $base . ( $query ? '?' . http_build_query( $query ) : '' );
}

function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

function wp_unslash( $value ) {
    return $value;
}

final class WP_Error {
    private string $code;
    private array $data;

    public function __construct( string $code, string $message = '', array $data = [] ) {
        $this->code = $code;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_data(): array {
        return $this->data;
    }
}

final class WP_REST_Request implements ArrayAccess {
    private array $route;
    private array $params;
    private array $headers;

    public function __construct( array $route, array $params = [], array $headers = [] ) {
        $this->route = $route;
        $this->params = $params;
        $this->headers = $headers;
    }

    public function get_param( $key ) {
        if ( 'hash' === $key ) $GLOBALS['media_probe_events'][] = 'hash-param';
        return array_key_exists( $key, $this->params ) ? $this->params[ $key ] : null;
    }

    public function get_header( $key ) {
        return $this->headers[ strtolower( (string) $key ) ] ?? '';
    }

    public function offsetExists( mixed $offset ): bool {
        return array_key_exists( (string) $offset, $this->route );
    }

    public function offsetGet( mixed $offset ): mixed {
        return $this->route[ (string) $offset ] ?? null;
    }

    public function offsetSet( mixed $offset, mixed $value ): void {
        $this->route[ (string) $offset ] = $value;
    }

    public function offsetUnset( mixed $offset ): void {
        unset( $this->route[ (string) $offset ] );
    }
}

final class IARF_Media_Registry {
    public static array $object = [];
    public static array $references = [];
    public static array $variants = [];

    public static function get_object_by_uuid( $uuid ) {
        return ( $uuid === ( self::$object['uuid'] ?? '' ) ) ? self::$object : null;
    }

    public static function get_references( $object_id ) {
        unset( $object_id );
        return self::$references;
    }

    public static function get_variant( $object_id, $profile ) {
        unset( $object_id );
        return self::$variants[ $profile ] ?? null;
    }
}

final class IARF_Media_Access_Policy {
    public static function can_view_object( $object, $references, $user_id = null ) {
        $GLOBALS['media_probe_events'][] = 'authorize';
        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
        if ( $user_id > 0 && (int) ( $object['owner_user_id'] ?? 0 ) === $user_id ) return true;
        foreach ( (array) $references as $reference ) {
            if ( in_array( $reference['visibility'] ?? '', [ 'public', 'user_avatar_public' ], true ) ) return true;
            if ( 'user_private' === ( $reference['visibility'] ?? '' ) && $user_id > 0 && (int) ( $reference['owner_user_id'] ?? 0 ) === $user_id ) return true;
        }
        return false;
    }

    public static function is_public( $object, $references ) {
        return self::can_view_object( $object, $references, 0 );
    }
}

final class IARF_Media_Storage_Probe {
    public function is_available(): bool {
        return true;
    }

    public function stat( $storage_key ) {
        unset( $storage_key );
        $GLOBALS['media_storage_stat_calls']++;
        $GLOBALS['media_probe_events'][] = 'storage-stat';
        throw new RuntimeException( 'Storage reached by the behavioral probe.' );
    }
}

final class IARF_Media_Storage_Manager {
    public static function driver( $driver ) {
        unset( $driver );
        $GLOBALS['media_probe_events'][] = 'storage-driver';
        return new IARF_Media_Storage_Probe();
    }
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-url-signer.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/class-media-delivery-service.php';

$failures = [];
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
    if ( ! $condition ) $failures[] = $message;
};

$checksum_a = str_repeat( 'a', 64 );
$checksum_b = str_repeat( 'b', 64 );
$uuid = 'a3b2c1d0-1234-4abc-9def-0123456789ab';
IARF_Media_Registry::$object = [
    'id' => 71,
    'uuid' => $uuid,
    'owner_user_id' => 0,
    'kind' => 'app_media',
    'state' => 'ready',
    'source_generation' => 7,
    'policy_generation' => 3,
    'checksum_sha256' => $checksum_a,
    'storage_driver' => 'local',
    'storage_key' => 'objects/original',
    'mime_type' => 'image/webp',
];
IARF_Media_Registry::$references = [ [ 'visibility' => 'public' ] ];
IARF_Media_Registry::$variants = [ 'thumb' => [
    'state' => 'ready',
    'source_generation' => 7,
    'checksum_sha256' => $checksum_a,
    'storage_driver' => 'local',
    'storage_key' => 'objects/thumb',
    'mime_type' => 'image/webp',
] ];

$first_url = IARF_Media_Delivery_Service::url_for( IARF_Media_Registry::$object, 'thumb' );
parse_str( (string) parse_url( $first_url, PHP_URL_QUERY ), $first_query );
$assert( $checksum_a === ( $first_query['hash'] ?? null ), 'Public variant URLs must include the selected variant checksum.' );
$assert( 7 === (int) ( $first_query['v'] ?? 0 ), 'Public variant URLs must retain the numeric content generation.' );
$original_url = IARF_Media_Delivery_Service::url_for( IARF_Media_Registry::$object, 'original' );
parse_str( (string) parse_url( $original_url, PHP_URL_QUERY ), $original_query );
$assert( $checksum_a === ( $original_query['hash'] ?? null ), 'Public original URLs must include the original record checksum.' );

IARF_Media_Registry::$variants['thumb']['checksum_sha256'] = $checksum_b;
$second_url = IARF_Media_Delivery_Service::url_for( IARF_Media_Registry::$object, 'thumb' );
parse_str( (string) parse_url( $second_url, PHP_URL_QUERY ), $second_query );
$assert( $checksum_b === ( $second_query['hash'] ?? null ), 'A changed variant checksum must change the public URL hash.' );
$assert( ( $first_query['v'] ?? null ) === ( $second_query['v'] ?? null ), 'Variant checksum changes must not alter source-generation URL semantics.' );

IARF_Media_Registry::$variants['thumb']['checksum_sha256'] = 'invalid';
$legacy_url = IARF_Media_Delivery_Service::url_for( IARF_Media_Registry::$object, 'thumb' );
parse_str( (string) parse_url( $legacy_url, PHP_URL_QUERY ), $legacy_query );
$assert( ! array_key_exists( 'hash', $legacy_query ), 'An invalid checksum must preserve the legacy unhashed URL.' );

IARF_Media_Registry::$references = [ [ 'visibility' => 'user_private', 'owner_user_id' => 9 ] ];
$GLOBALS['media_identity_user_id'] = 9;
$private_url = IARF_Media_Delivery_Service::url_for( IARF_Media_Registry::$object, 'thumb' );
parse_str( (string) parse_url( $private_url, PHP_URL_QUERY ), $private_query );
$assert( ! array_key_exists( 'hash', $private_query ), 'Private signed URLs must not acquire a content hash parameter.' );
$assert( 9 === (int) ( $private_query['viewer'] ?? 0 ) && isset( $private_query['signature'] ), 'Private signer parameters must retain their existing format.' );

$serve_object = IARF_Media_Registry::$object;
$serve_object['owner_user_id'] = 0;
IARF_Media_Registry::$object = $serve_object;
IARF_Media_Registry::$references = [ [ 'visibility' => 'public' ] ];
IARF_Media_Registry::$variants['thumb'] = [
    'state' => 'ready',
    'source_generation' => 7,
    'checksum_sha256' => $checksum_b,
    'storage_driver' => 'local',
    'storage_key' => 'objects/thumb',
    'mime_type' => 'image/webp',
];
$GLOBALS['media_identity_user_id'] = 0;

$serve = static function ( array $params ) use ( $uuid ) {
    $request = new WP_REST_Request( [ 'uuid' => $uuid, 'profile' => 'thumb' ], $params );
    try {
        return IARF_Media_Delivery_Service::serve( $request );
    } catch ( RuntimeException $error ) {
        if ( 'Storage reached by the behavioral probe.' !== $error->getMessage() ) throw $error;
        return 'storage-reached';
    }
};

$old_hash_result = $serve( [ 'hash' => $checksum_a ] );
$assert( is_wp_error( $old_hash_result ) && 404 === (int) ( $old_hash_result->get_error_data()['status'] ?? 0 ), 'A stale hash must return the existing 404 before storage access.' );
$assert( 0 === $GLOBALS['media_storage_stat_calls'], 'A stale hash must not stat or read storage.' );

foreach ( [ 'not-a-hash', [ $checksum_b ], $checksum_b . "\n" ] as $invalid_hash ) {
    $invalid_result = $serve( [ 'hash' => $invalid_hash ] );
    $assert( is_wp_error( $invalid_result ) && 404 === (int) ( $invalid_result->get_error_data()['status'] ?? 0 ), 'Malformed and array hash parameters must return 404.' );
}
$assert( 0 === $GLOBALS['media_storage_stat_calls'], 'Malformed hashes must not stat or read storage.' );

$missing_checksum_variant = IARF_Media_Registry::$variants['thumb'];
unset( $missing_checksum_variant['checksum_sha256'] );
IARF_Media_Registry::$variants['thumb'] = $missing_checksum_variant;
$missing_checksum_result = $serve( [ 'hash' => $checksum_b ] );
$assert( is_wp_error( $missing_checksum_result ) && 404 === (int) ( $missing_checksum_result->get_error_data()['status'] ?? 0 ), 'A hash against a record with no checksum must return 404.' );
$assert( 0 === $GLOBALS['media_storage_stat_calls'], 'A missing record checksum must be rejected before storage access.' );

IARF_Media_Registry::$variants['thumb']['checksum_sha256'] = $checksum_b;
$GLOBALS['media_probe_events'] = [];
$matched_result = $serve( [ 'hash' => strtoupper( $checksum_b ) ] );
$assert( 'storage-reached' === $matched_result, 'A matching uppercase hash must be accepted and proceed to storage.' );
$auth_index = array_search( 'authorize', $GLOBALS['media_probe_events'], true );
$hash_index = array_search( 'hash-param', $GLOBALS['media_probe_events'], true );
$storage_index = array_search( 'storage-stat', $GLOBALS['media_probe_events'], true );
$assert( false !== $auth_index && false !== $hash_index && false !== $storage_index && $auth_index < $hash_index && $hash_index < $storage_index, 'Authorization must precede hash validation, which must precede storage access.' );

$GLOBALS['media_probe_events'] = [];
$legacy_result = $serve( [] );
$assert( 'storage-reached' === $legacy_result, 'A legacy alias without a hash must remain functional.' );

IARF_Media_Registry::$references = [ [ 'visibility' => 'user_private', 'owner_user_id' => 9 ] ];
$GLOBALS['media_probe_events'] = [];
$unauthorized_result = $serve( [ 'hash' => 'invalid' ] );
$assert( is_wp_error( $unauthorized_result ) && 404 === (int) ( $unauthorized_result->get_error_data()['status'] ?? 0 ), 'Unauthorized requests must retain the existing 404 behavior.' );
$assert( in_array( 'authorize', $GLOBALS['media_probe_events'], true ) && ! in_array( 'hash-param', $GLOBALS['media_probe_events'], true ), 'Authorization must reject the request before hash inspection.' );
$assert( 2 === $GLOBALS['media_storage_stat_calls'], 'Only the matched and legacy requests may reach storage.' );

if ( $failures ) {
    fwrite( STDERR, "Media delivery content identity test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}

echo "Media delivery content identity test passed (22 checks).\n";
