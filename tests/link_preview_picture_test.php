<?php
declare(strict_types=1);

// Behaviour test for the copy of a link preview's picture. The safe HTTP client, the picture checks and the
// memory of which address a preview returned are the real classes; only the network and the upload store are fakes.

define( 'ABSPATH', __DIR__ . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'IARF_ACTIVITY_UPLOAD_PENDING_META', '_iarf_activity_upload_pending' );

final class WP_Error {
    public function __construct( public string $code = '', public string $message = '', public array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): array { return $this->data; }
}

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { unset( $domain ); return $text; }
function apply_filters( $hook, $value, ...$args ) { unset( $hook, $args ); return $value; }
function wp_parse_url( string $url ) { return parse_url( $url ); }
function wp_tempnam( string $prefix = '' ) { return tempnam( sys_get_temp_dir(), $prefix ); }
function wp_delete_file( $file ): void { if ( is_string( $file ) && is_file( $file ) ) unlink( $file ); }
// Attachments the stored copies answer from: the author and the pending mark, as the upload stores them.
function get_post( $attachment_id ) {
    $record = $GLOBALS['link_preview_attachments'][ (int) $attachment_id ] ?? null;
    return null === $record ? null : (object) [ 'ID' => (int) $attachment_id, 'post_type' => 'attachment', 'post_author' => $record['author'] ];
}
function get_post_meta( $attachment_id, $key, $single = false ) {
    unset( $single );
    $record = $GLOBALS['link_preview_attachments'][ (int) $attachment_id ] ?? null;
    return null !== $record && IARF_ACTIVITY_UPLOAD_PENDING_META === $key ? (string) $record['pending'] : '';
}
function get_transient( string $key ) { return $GLOBALS['link_preview_transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $ttl ): bool { unset( $ttl ); $GLOBALS['link_preview_transients'][ $key ] = $value; return true; }
function _wp_image_editor_choose( $args = [] ) { unset( $args ); return 'WP_Image_Editor_GD'; }
// The pending limit of the upload route: none unless a test sets a refusal.
function iarf_activity_upload_pending_limit_error( bool $mark_activity_pending ) { unset( $mark_activity_pending ); return $GLOBALS['link_preview_limit'] ?? null; }

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/integrations/class-safe-http-client.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-link-preview-picture.php';

$checks = 0;
$failures = [];
$check = static function ( bool $condition, string $message ) use ( &$checks, &$failures ): void {
    $checks++;
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$png = static function ( int $width, int $height ): string {
    $image = imagecreatetruecolor( $width, $height );
    ob_start();
    imagepng( $image );
    imagedestroy( $image );
    return (string) ob_get_clean();
};
$png_header = static function ( int $width, int $height ): string {
    $ihdr = 'IHDR' . pack( 'N', $width ) . pack( 'N', $height ) . "\x08\x02\x00\x00\x00";
    return "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . $ihdr . pack( 'N', crc32( $ihdr ) );
};

/** A safe client with the network replaced: a resolver that answers with the given addresses, and a transport that
 *  answers with the given response and records the addresses it was asked for. */
$client_for = static function ( array $addresses, array $response, array &$calls ): IARF_Safe_HTTP_Client {
    return new IARF_Safe_HTTP_Client(
        static fn( string $host ) => $addresses,
        static function ( string $url, array $resolved, array $options ) use ( &$calls, $response ) {
            unset( $resolved, $options );
            $calls[] = $url;
            return $response;
        },
        null,
        null,
        static function () {}
    );
};
$public = [ '93.184.216.34' ];
$url = 'https://images.example.test/photo.png';
$member = 7;

// 1. A picture address that no preview returned to this member is refused before anything is fetched.
$calls = [];
$stored = [];
$store = static function ( array $file, bool $pending ) use ( &$stored ): int {
    $stored[] = [ 'file' => $file, 'pending' => $pending, 'contents' => (string) file_get_contents( $file['tmp_name'] ) ];
    return 4242;
};
$refused = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png( 16, 16 ), 'duration_ms' => 1 ], $calls ), $store );
$check( is_wp_error( $refused ) && 403 === ( $refused->get_error_data()['status'] ?? null ), 'a picture that no preview returned to this member must be refused with status 403' );
$check( [] === $calls && [] === $stored, 'a refused picture address must not be fetched or stored' );

// 2. Only http and https addresses are remembered, and only for the member the preview was returned to.
IARF_Link_Preview_Picture::remember( $member, $url );
IARF_Link_Preview_Picture::remember( $member, 'ftp://images.example.test/photo.png' );
IARF_Link_Preview_Picture::remember( $member, 'javascript:alert(1)' );
$check( IARF_Link_Preview_Picture::allowed( $member, $url ), 'a picture address returned by a preview must be allowed for the member it was returned to' );
$check( ! IARF_Link_Preview_Picture::allowed( 8, $url ), 'a picture address returned to one member must not be allowed for another' );
$check( ! IARF_Link_Preview_Picture::allowed( $member, 'ftp://images.example.test/photo.png' ) && ! IARF_Link_Preview_Picture::allowed( $member, 'javascript:alert(1)' ), 'a picture address that is not http or https must never be allowed' );

// 3. A public PNG is fetched, checked by its content and handed to the upload store as the member's pending upload.
$calls = [];
$stored = [];
$body = $png( 16, 16 );
$copied = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $body, 'duration_ms' => 1 ], $calls ), $store );
$check( 4242 === $copied, 'a public PNG of a preview must be copied and answer with the attachment id of the store' );
$check( 1 === count( $stored ) && true === $stored[0]['pending'], 'the copy must be stored once, as a pending upload' );
if ( 1 === count( $stored ) ) {
    $check( 'image/png' === $stored[0]['file']['type'] && 'link-preview.png' === $stored[0]['file']['name'], 'the stored copy must carry the picture type from its content and a .png name' );
    $check( $body === $stored[0]['contents'] && strlen( $body ) === $stored[0]['file']['size'], 'the store must receive the fetched bytes, with their size' );
    $check( ! file_exists( $stored[0]['file']['tmp_name'] ), 'the temporary file must be removed once the copy is done' );
}

// 4. SVG and other types the client does not allow are refused by the client, not stored.
$calls = [];
$stored = [];
$svg = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/svg+xml' ], 'body' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'duration_ms' => 1 ], $calls ), $store );
$check( is_wp_error( $svg ) && 415 === ( $svg->get_error_data()['status'] ?? null ) && [] === $stored, 'an SVG picture must be refused with status 415 and not stored' );

// 5. A picture type in the headers but not a picture in the bytes is refused by its content.
$text = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => 'not a picture at all', 'duration_ms' => 1 ], $calls ), $store );
$check( is_wp_error( $text ) && 'link_preview_picture_type' === $text->get_error_code() && [] === $stored, 'bytes that are not a JPEG, PNG or WebP picture must be refused and not stored' );

// 6. A picture over the size limits keeps the refusal with its sentence.
$huge = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png_header( 12001, 1 ), 'duration_ms' => 1 ], $calls ), $store );
$check( is_wp_error( $huge ) && 'image_import_dimensions_exceeded' === $huge->get_error_code() && [] === $stored, 'a picture over the size limits must be refused with its code and not stored' );

// 7. An address that resolves to a private network is refused before the transport is asked for anything.
$calls = [];
$private = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( [ '10.0.0.5' ], [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png( 16, 16 ), 'duration_ms' => 1 ], $calls ), $store );
$check( is_wp_error( $private ) && [] === $calls && [] === $stored, 'a picture address that resolves to a private address must be refused before any request is made' );

// 8. A refusal of the store is passed on, and the temporary file is still removed.
$calls = [];
$failing_store = static function ( array $file, bool $pending ) use ( &$stored ): WP_Error {
    unset( $pending );
    $stored[] = $file['tmp_name'];
    return new WP_Error( 'private_storage_failed', 'Storage is unavailable.', [ 'status' => 503 ] );
};
$stored = [];
$failed = IARF_Link_Preview_Picture::copy( $member, $url, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png( 16, 16 ), 'duration_ms' => 1 ], $calls ), $failing_store );
$check( is_wp_error( $failed ) && 'private_storage_failed' === $failed->get_error_code() && 1 === count( $stored ) && ! file_exists( $stored[0] ), 'a refused store must be passed on, and the temporary file removed' );

// 9. A preview returned through the real controller, service and safe client makes its picture copyable by that member.
final class WP_REST_Response {
    public function __construct( private array $data ) {}
    public function get_data(): array { return $this->data; }
}
final class WP_REST_Request {
    public function __construct( private array $params ) {}
    public function get_param( string $name ) { return $this->params[ $name ] ?? null; }
}
function rest_ensure_response( $response ) { return is_wp_error( $response ) ? $response : new WP_REST_Response( (array) $response ); }
function get_current_user_id(): int { return (int) ( $GLOBALS['test_current_user'] ?? 0 ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function esc_url_raw( $url ): string { return (string) $url; }
function wp_strip_all_tags( $text ): string { return strip_tags( (string) $text ); }

require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-system-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/api/class-system-controller.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/safe-http-core.php';

$page = 'https://news.example.test/story';
$picture = 'https://images.example.test/photo.png';
$page_html = '<html><head><title>A story</title><meta property="og:image" content="' . $picture . '"></head><body></body></html>';
$GLOBALS['iarf_safe_http_client'] = $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'text/html; charset=utf-8' ], 'body' => $page_html, 'duration_ms' => 1 ], $calls );
$service = ( new ReflectionClass( IARF_System_Service::class ) )->newInstanceWithoutConstructor();
$controller = ( new ReflectionClass( IARF_System_Controller::class ) )->newInstanceWithoutConstructor();
( new ReflectionProperty( IARF_System_Controller::class, 'service' ) )->setValue( $controller, $service );

$GLOBALS['test_current_user'] = $member;
// Only the controller may remember the picture here: earlier sections remembered the same address.
$GLOBALS['link_preview_transients'] = [];
$preview = $controller->get_link_preview( new WP_REST_Request( [ 'url' => $page ] ) );
$check( $preview instanceof WP_REST_Response && $picture === ( $preview->get_data()['image'] ?? null ), 'the preview must carry the address of its picture' );
$check( IARF_Link_Preview_Picture::allowed( $member, $picture ), 'the picture of a preview returned to a member must be copyable by that member' );
$check( ! IARF_Link_Preview_Picture::allowed( 8, $picture ), 'the picture of a preview must not be copyable by another member' );

$stored = [];
$picture_calls = [];
$copied = IARF_Link_Preview_Picture::copy( $member, $picture, $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png( 16, 16 ), 'duration_ms' => 1 ], $picture_calls ), $store );
$check( 4242 === $copied && [ $picture ] === $picture_calls, 'a copy of a controller-returned picture must fetch that address and be stored' );

// 10. One copy per member and address, kept while it is still that member's pending upload.
$reuse_url = 'https://images.example.test/reuse.png';
$reuse_stored = [];
$reuse_next = 7000;
$reuse_store = static function ( array $file, bool $pending ) use ( &$reuse_stored, &$reuse_next ): int {
    unset( $file );
    $attachment_id = $reuse_next++;
    $GLOBALS['link_preview_attachments'][ $attachment_id ] = [
        'author'  => (int) $GLOBALS['test_current_user'],
        'pending' => $pending ? time() : 0,
    ];
    $reuse_stored[] = $attachment_id;
    return $attachment_id;
};
$reuse_calls = [];
$reuse_client = $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png( 16, 16 ), 'duration_ms' => 1 ], $reuse_calls );
$GLOBALS['link_preview_attachments'] = [];
$GLOBALS['test_current_user'] = 7;
IARF_Link_Preview_Picture::remember( 7, $reuse_url );
IARF_Link_Preview_Picture::remember( 8, $reuse_url );

$first = IARF_Link_Preview_Picture::copy( 7, $reuse_url, $reuse_client, $reuse_store );
$again = IARF_Link_Preview_Picture::copy( 7, $reuse_url, $reuse_client, $reuse_store );
$check( is_int( $first ) && $first === $again, 'two previews of one address by one member must give one attachment' );
$check( 1 === count( $reuse_calls ) && 1 === count( $reuse_stored ), 'the second preview must neither fetch the picture nor store a second copy' );

$GLOBALS['test_current_user'] = 8;
$other = IARF_Link_Preview_Picture::copy( 8, $reuse_url, $reuse_client, $reuse_store );
$check( is_int( $other ) && $other !== $first && 8 === ( $GLOBALS['link_preview_attachments'][ $other ]['author'] ?? 0 ), 'another member must get a copy of their own' );

// Once a post holds the copy, its pending mark is gone, and a new preview makes a new copy.
$GLOBALS['link_preview_attachments'][ $first ]['pending'] = 0;
$GLOBALS['test_current_user'] = 7;
$after_post = IARF_Link_Preview_Picture::copy( 7, $reuse_url, $reuse_client, $reuse_store );
$check( is_int( $after_post ) && $after_post !== $first, 'a copy that is no longer pending must not be answered again' );

// A copy that was removed, or that now belongs to someone else, is not answered.
unset( $GLOBALS['link_preview_attachments'][ $after_post ] );
$removed = IARF_Link_Preview_Picture::copy( 7, $reuse_url, $reuse_client, $reuse_store );
$check( is_int( $removed ) && $removed !== $after_post, 'a copy that was removed must not be answered' );
$GLOBALS['link_preview_attachments'][ $removed ]['author'] = 9;
$reassigned = IARF_Link_Preview_Picture::copy( 7, $reuse_url, $reuse_client, $reuse_store );
$check( is_int( $reassigned ) && $reassigned !== $removed, 'a copy that belongs to someone else must not be answered' );

// 11. At the pending limit a new copy is refused, while a copy the member already has is still answered.
$limit_url = 'https://images.example.test/limit.png';
IARF_Link_Preview_Picture::remember( 7, $limit_url );
$limit_calls = [];
$limit_client = $client_for( $public, [ 'status' => 200, 'headers' => [ 'Content-Type' => 'image/png' ], 'body' => $png( 16, 16 ), 'duration_ms' => 1 ], $limit_calls );
$held = IARF_Link_Preview_Picture::copy( 7, $limit_url, $limit_client, $reuse_store );
$GLOBALS['link_preview_limit'] = new WP_Error( 'too_many_pending_uploads', 'Too many pending uploads.', [ 'status' => 429 ] );
$again = IARF_Link_Preview_Picture::copy( 7, $limit_url, $limit_client, $reuse_store );
$check( is_int( $again ) && $again === $held, 'at the pending limit a copy the member already has must still be answered' );
$GLOBALS['link_preview_attachments'][ $held ]['pending'] = 0;
$refused = IARF_Link_Preview_Picture::copy( 7, $limit_url, $limit_client, $reuse_store );
$check( is_wp_error( $refused ) && 'too_many_pending_uploads' === $refused->get_error_code(), 'at the pending limit a new copy must be refused' );
$check( 1 === count( $limit_calls ), 'a refused copy must not fetch the picture' );
unset( $GLOBALS['link_preview_limit'] );

if ( $failures ) {
    fwrite( STDERR, "Link preview picture test failed:\n- " . implode( "\n- ", $failures ) . "\n" );
    exit( 1 );
}
echo "Link preview picture test passed ({$checks} checks).\n";
