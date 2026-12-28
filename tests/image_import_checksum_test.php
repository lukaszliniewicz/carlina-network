<?php

declare(strict_types=1);

$root = dirname( __DIR__ );
$scratch_root = '/tmp/iarf-lms-cover-mcp-checks';
$scratch = $scratch_root . '/image-import-checksum-' . getmypid();

if ( ! is_dir( $scratch_root ) && ! mkdir( $scratch_root, 0700, true ) && ! is_dir( $scratch_root ) ) {
    fwrite( STDERR, "Could not create the designated image-import scratch root.\n" );
    exit( 1 );
}
if ( ! mkdir( $scratch, 0700 ) ) {
    fwrite( STDERR, "Could not create the image-import checksum fixture directory.\n" );
    exit( 1 );
}

define( 'ABSPATH', $scratch . '/wordpress/' );
define( 'DAY_IN_SECONDS', 86400 );

$include_dir = ABSPATH . 'wp-admin/includes';
mkdir( $include_dir, 0700, true );
foreach ( [ 'file.php', 'media.php', 'image.php' ] as $include ) {
    file_put_contents( $include_dir . '/' . $include, "<?php\n" );
}

$GLOBALS['image_import_test_scratch'] = $scratch;
$GLOBALS['image_import_test_options'] = [];
$GLOBALS['image_import_test_meta'] = [];
$GLOBALS['image_import_test_attachments'] = [];
$GLOBALS['image_import_test_filter_calls'] = [];
$GLOBALS['image_import_test_sideload_calls'] = 0;
$GLOBALS['image_import_test_next_attachment_id'] = 500;
$GLOBALS['image_import_test_sanitized_fixture_bytes'] = '';

final class WP_Error {
    private string $code;
    private string $message;
    private array $data;

    public function __construct( string $code, string $message = '', array $data = [] ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_code(): string {
        return $this->code;
    }

    public function get_error_message(): string {
        return $this->message;
    }

    public function get_error_data(): array {
        return $this->data;
    }
}

final class IARF_Media_Storage_Manager {
    public static function prepare_work_dir( string $purpose ): string {
        $path = $GLOBALS['image_import_test_scratch'] . '/work/' . $purpose;
        if ( ! is_dir( $path ) ) mkdir( $path, 0700, true );
        return $path;
    }
}

function is_wp_error( $value ): bool {
    return $value instanceof WP_Error;
}

function user_can( int $user_id, string $capability, ...$args ): bool {
    return $user_id > 0 && 'upload_files' === $capability;
}

function sanitize_key( string $value ): string {
    return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', $value ) );
}

function sanitize_file_name( string $value ): string {
    return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( $value ) );
}

function sanitize_mime_type( string $value ): string {
    return strtolower( trim( $value ) );
}

function sanitize_text_field( string $value ): string {
    return trim( strip_tags( $value ) );
}

function sanitize_textarea_field( string $value ): string {
    return trim( strip_tags( $value ) );
}

function wp_kses_post( string $value ): string {
    return strip_tags( $value );
}

function esc_url_raw( string $value, array $protocols = [] ): string {
    return $value;
}

function apply_filters( string $tag, $value ) {
    $GLOBALS['image_import_test_filter_calls'][] = $tag;
    return $value;
}

function trailingslashit( string $value ): string {
    return rtrim( $value, '/\\' ) . '/';
}

function wp_mkdir_p( string $path ): bool {
    return is_dir( $path ) || mkdir( $path, 0700, true );
}

function wp_delete_file( string $path ): void {
    if ( is_file( $path ) ) unlink( $path );
}

function wp_json_encode( $value ): string|false {
    return json_encode( $value );
}

function wp_generate_uuid4(): string {
    static $counter = 0;
    return sprintf( '00000000-0000-4000-8000-%012d', ++$counter );
}

function wp_generate_password( int $length = 12, bool $special_chars = true, bool $extra_special_chars = false ): string {
    return str_repeat( 'x', $length );
}

function add_option( string $key, $value, string $deprecated = '', bool $autoload = true ): bool {
    if ( array_key_exists( $key, $GLOBALS['image_import_test_options'] ) ) return false;
    $GLOBALS['image_import_test_options'][ $key ] = $value;
    return true;
}

function get_option( string $key, $default = false ) {
    return $GLOBALS['image_import_test_options'][ $key ] ?? $default;
}

function update_option( string $key, $value, $autoload = null ): bool {
    $GLOBALS['image_import_test_options'][ $key ] = $value;
    return true;
}

function delete_option( string $key ): bool {
    unset( $GLOBALS['image_import_test_options'][ $key ] );
    return true;
}

function update_post_meta( int $attachment_id, string $key, $value ): bool {
    $GLOBALS['image_import_test_meta'][ $attachment_id ][ $key ] = $value;
    return true;
}

function delete_post_meta( int $attachment_id, string $key ): bool {
    unset( $GLOBALS['image_import_test_meta'][ $attachment_id ][ $key ] );
    return true;
}

function get_post_meta( int $attachment_id, string $key, bool $single = false ) {
    return $GLOBALS['image_import_test_meta'][ $attachment_id ][ $key ] ?? '';
}

function media_handle_sideload( array $file, int $parent_post_id, string $title, array $post_data ): int {
    $GLOBALS['image_import_test_sideload_calls']++;
    $attachment_id = $GLOBALS['image_import_test_next_attachment_id']++;
    $path = $GLOBALS['image_import_test_scratch'] . '/attachment-' . $attachment_id . '.png';
    if ( ! copy( $file['tmp_name'], $path ) ) throw new RuntimeException( 'Could not retain the sanitized fixture bytes.' );
    $GLOBALS['image_import_test_attachments'][ $attachment_id ] = [
        'path' => $path,
        'mime_type' => $file['type'],
        'title' => $title,
        'caption' => (string) ( $post_data['post_excerpt'] ?? '' ),
        'description' => (string) ( $post_data['post_content'] ?? '' ),
    ];
    return $attachment_id;
}

function get_post( int $attachment_id ) {
    $attachment = $GLOBALS['image_import_test_attachments'][ $attachment_id ] ?? null;
    if ( ! is_array( $attachment ) ) return null;
    return (object) [
        'ID' => $attachment_id,
        'post_type' => 'attachment',
        'post_title' => $attachment['title'],
        'post_excerpt' => $attachment['caption'],
        'post_content' => $attachment['description'],
    ];
}

function get_post_type( int $attachment_id ): string|false {
    return isset( $GLOBALS['image_import_test_attachments'][ $attachment_id ] ) ? 'attachment' : false;
}

function get_attached_file( int $attachment_id ): string|false {
    return $GLOBALS['image_import_test_attachments'][ $attachment_id ]['path'] ?? false;
}

function get_post_mime_type( int $attachment_id ): string {
    return (string) ( $GLOBALS['image_import_test_attachments'][ $attachment_id ]['mime_type'] ?? '' );
}

function wp_get_attachment_metadata( int $attachment_id ): array {
    $path = get_attached_file( $attachment_id );
    $info = is_string( $path ) ? getimagesize( $path ) : false;
    return [
        'filesize' => is_string( $path ) ? filesize( $path ) : 0,
        'width' => is_array( $info ) ? (int) $info[0] : 0,
        'height' => is_array( $info ) ? (int) $info[1] : 0,
        'sizes' => [],
    ];
}

function wp_get_attachment_url( int $attachment_id ): string {
    return 'https://example.test/media/' . $attachment_id . '.png';
}

function wp_get_attachment_image_src( int $attachment_id, string $size ) {
    return false;
}

function get_the_title( int $attachment_id ): string {
    return (string) ( $GLOBALS['image_import_test_attachments'][ $attachment_id ]['title'] ?? '' );
}

function wp_delete_attachment( int $attachment_id, bool $force_delete = false ): bool {
    $path = get_attached_file( $attachment_id );
    if ( is_string( $path ) && is_file( $path ) ) unlink( $path );
    unset( $GLOBALS['image_import_test_attachments'][ $attachment_id ] );
    return true;
}

function wp_get_image_editor( string $path ) {
    return new class {
        public function save( string $target, string $mime_type ) {
            $saved = file_put_contents( $target, $GLOBALS['image_import_test_sanitized_fixture_bytes'] );
            return false === $saved ? new WP_Error( 'fixture_save_failed' ) : [ 'path' => $target ];
        }
    };
}

function image_import_checksum_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Image import checksum test failed: {$message}\n" );
        exit( 1 );
    }
}

function image_import_png_chunk( string $type, string $data ): string {
    $payload = $type . $data;
    return pack( 'N', strlen( $payload ) ) . $payload . pack( 'N', crc32( $payload ) );
}

function image_import_test_png( bool $with_text ): string {
    $signature = "\x89PNG\r\n\x1a\n";
    $ihdr = pack( 'N', 1 ) . pack( 'N', 1 ) . "\x08\x06\x00\x00\x00";
    $text = $with_text ? image_import_png_chunk( 'tEXt', "Comment\0source-only metadata" ) : '';
    $pixel = "\x00\x2a\x64\x96\xff";
    return $signature
        . image_import_png_chunk( 'IHDR', $ihdr )
        . $text
        . image_import_png_chunk( 'IDAT', gzcompress( $pixel ) )
        . image_import_png_chunk( 'IEND', '' );
}

function image_import_remove_tree( string $path ): void {
    if ( ! is_dir( $path ) ) return;
    $items = scandir( $path );
    foreach ( $items ?: [] as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        $child = $path . '/' . $item;
        if ( is_dir( $child ) ) image_import_remove_tree( $child );
        elseif ( is_file( $child ) ) unlink( $child );
    }
    rmdir( $path );
}

require_once $root . '/wp-content/plugins/iarf-network/inc/services/class-image-import-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-image-normaliser.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';

$source_bytes = image_import_test_png( true );
$sanitized_fixture_bytes = image_import_test_png( false );
$source_checksum = hash( 'sha256', $source_bytes );
$GLOBALS['image_import_test_sanitized_fixture_bytes'] = $sanitized_fixture_bytes;
$service = new IARF_Image_Import_Service();
$source_base64 = base64_encode( $source_bytes );
$preview_params = [
    'content_base64' => $source_base64,
    'filename' => 'source.png',
    'mime_type' => 'image/png',
    'checksum_sha256' => $source_checksum,
];

$preview = $service->preview( 'editorial', $preview_params, 7 );
image_import_checksum_assert( ! is_wp_error( $preview ), 'a matching source checksum should pass preview validation' );
image_import_checksum_assert( $preview['source_checksum_sha256'] === $source_checksum, 'preview should return the inspected source checksum' );
image_import_checksum_assert( $preview['source_checksum_available'] === true, 'preview source checksum availability should be explicit' );
image_import_checksum_assert( $preview['processed_checksum_sha256'] === null && $preview['processing_pending'] === true, 'preview should identify processing as pending without labeling input bytes as processed' );

$GLOBALS['image_import_test_filter_calls'] = [];
$GLOBALS['image_import_test_sideload_calls'] = 0;
$mismatch = $service->import( 'editorial', [
    'content_base64' => $source_base64,
    'filename' => 'source.png',
    'mime_type' => 'image/png',
    'checksum_sha256' => hash( 'sha256', $sanitized_fixture_bytes ),
    'idempotency_key' => 'checksum-mismatch',
], 7 );
image_import_checksum_assert( is_wp_error( $mismatch ) && 'image_import_checksum_mismatch' === $mismatch->get_error_code(), 'a checksum for sanitized bytes must fail against the source bytes' );
image_import_checksum_assert( ! in_array( 'iarf_image_import_process_seconds', $GLOBALS['image_import_test_filter_calls'], true ), 'a source checksum mismatch must fail before sanitation starts' );
image_import_checksum_assert( 0 === $GLOBALS['image_import_test_sideload_calls'], 'a source checksum mismatch must fail before attachment creation' );

$import_params = $preview_params + [ 'idempotency_key' => 'checksum-valid-replay' ];
$GLOBALS['image_import_test_filter_calls'] = [];
$imported = $service->import( 'editorial', $import_params, 7 );
image_import_checksum_assert( ! is_wp_error( $imported ), 'a matching source checksum should pass even when sanitation changes bytes' );
$processed_checksum = hash_file( 'sha256', (string) get_attached_file( (int) $imported['attachment_id'] ) );
image_import_checksum_assert( $processed_checksum !== $source_checksum, 'the fixture sanitizer should change the source bytes' );
image_import_checksum_assert( $imported['source_checksum_sha256'] === $source_checksum && $imported['source_checksum_available'] === true, 'import should return the original source checksum and mark it available' );
image_import_checksum_assert( $imported['processed_checksum_sha256'] === $processed_checksum, 'import should return the stored sanitized checksum' );
image_import_checksum_assert( $imported['checksum_sha256'] === $processed_checksum, 'the legacy checksum field should remain the stored sanitized checksum' );
image_import_checksum_assert( count( array_filter( $GLOBALS['image_import_test_filter_calls'], static fn( $tag ) => 'iarf_image_import_max_dimension' === $tag ) ) === 2, 'source and sanitized bytes should both receive dimension validation' );

$replay = $service->import( 'editorial', $import_params, 7 );
image_import_checksum_assert( ! is_wp_error( $replay ) && true === $replay['idempotency_replay'], 'an identical retry should replay the stored attachment' );
image_import_checksum_assert( $replay['source_checksum_sha256'] === $source_checksum && $replay['source_checksum_available'] === true, 'replay should retain the original source checksum and availability' );
image_import_checksum_assert( $replay['processed_checksum_sha256'] === $processed_checksum, 'replay should retain the original processed checksum' );
image_import_checksum_assert( 1 === $GLOBALS['image_import_test_sideload_calls'], 'idempotent replay should not create another attachment' );

$complete_option_key = null;
foreach ( $GLOBALS['image_import_test_options'] as $key => $record ) {
    if ( 'complete' === ( $record['state'] ?? '' ) && (int) ( $record['attachment_id'] ?? 0 ) === (int) $imported['attachment_id'] ) {
        $complete_option_key = $key;
        break;
    }
}
image_import_checksum_assert( is_string( $complete_option_key ), 'the idempotency result should be stored for replay' );
unset(
    $GLOBALS['image_import_test_options'][ $complete_option_key ]['source_checksum_sha256'],
    $GLOBALS['image_import_test_options'][ $complete_option_key ]['source_checksum_available'],
    $GLOBALS['image_import_test_options'][ $complete_option_key ]['processed_checksum_sha256'],
    $GLOBALS['image_import_test_meta'][ $imported['attachment_id'] ]['_iarf_media_source_checksum_sha256']
);
$legacy_replay = $service->import( 'editorial', $import_params, 7 );
image_import_checksum_assert( ! is_wp_error( $legacy_replay ) && true === $legacy_replay['idempotency_replay'], 'a legacy checksum-less replay should remain usable' );
image_import_checksum_assert( null === $legacy_replay['source_checksum_sha256'] && false === $legacy_replay['source_checksum_available'], 'a legacy replay must disclose that its original source hash was not retained' );
image_import_checksum_assert( $legacy_replay['processed_checksum_sha256'] === $processed_checksum, 'a legacy replay should return its stored processed hash' );
image_import_checksum_assert( 1 === $GLOBALS['image_import_test_sideload_calls'], 'legacy replay should not create another attachment' );

image_import_remove_tree( $scratch );
echo "Image import checksum fixture passed.\n";
