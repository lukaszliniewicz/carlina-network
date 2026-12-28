<?php

declare(strict_types=1);

if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value, ...$args ) {
        unset( $hook, $args );
        return $value;
    }
}
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = '' ) {
        unset( $domain );
        return $text;
    }
}

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );

$GLOBALS['meta_store'] = [];
$GLOBALS['mime_store'] = [];
$GLOBALS['attachment_meta_store'] = [];
$GLOBALS['next_attachment_id'] = 101;
$GLOBALS['bridge_seen_source'] = '';
$GLOBALS['bridge_seen_exists'] = false;
$GLOBALS['registry_object'] = null;
$GLOBALS['ingested_attachment_id'] = 0;

$tmp_base = sys_get_temp_dir() . '/iarf-protected-media-' . bin2hex( random_bytes( 6 ) );
$GLOBALS['test_tmp'] = $tmp_base;
$GLOBALS['test_uploads'] = $tmp_base . '/uploads';
$GLOBALS['test_work_base'] = $tmp_base . '/.iarf-network-media-work';
$GLOBALS['test_imports'] = $GLOBALS['test_work_base'] . '/imports';
mkdir( $GLOBALS['test_uploads'], 0700, true );
mkdir( $GLOBALS['test_imports'], 0700, true );

register_shutdown_function( static function() {
    $base = $GLOBALS['test_tmp'] ?? '';
    if ( '' === $base || ! is_dir( $base ) ) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ( $iterator as $item ) {
        $item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
    }
    @rmdir( $base );
} );

class WP_Error {
    public function __construct( private string $code, private string $message, private array $data = [] ) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

class IARF_Media_Storage_Manager {
    public static function prepare_work_dir( $namespace ) {
        return $GLOBALS['test_imports'];
    }
    public static function work_dir( $namespace = '' ) {
        return $GLOBALS['test_work_base'] . '/' . ( '' !== (string) $namespace ? (string) $namespace : 'general' );
    }
    public static function driver( $driver_id ) {
        return new class {
            public function exists( $key ): bool { return true; }
            public function is_available(): bool { return true; }
        };
    }
}

class IARF_Media_Attachment_Bridge {
    public static function register_attachment( $attachment_id, $force = false ) {
        $source = get_attached_file( $attachment_id );
        $GLOBALS['bridge_seen_source'] = (string) $source;
        $GLOBALS['bridge_seen_exists'] = is_string( $source ) && is_file( $source );
        if ( ! $GLOBALS['bridge_seen_exists'] ) {
            return new WP_Error( 'media_attachment_source_missing', 'The attachment source file is missing.' );
        }
        $GLOBALS['registry_object'] = [
            'id' => 55,
            'uuid' => 'a3b2c1d0-1234-4abc-9def-0123456789ab',
            'state' => 'ready',
            'original_name' => 'holiday.png',
            'metadata' => [],
            'policy_generation' => 1,
            'source_generation' => 1,
        ];
        return $GLOBALS['registry_object'];
    }
}

class IARF_Media_Registry {
    public static function get_object_by_attachment_id( $attachment_id ) {
        return (int) $attachment_id === (int) $GLOBALS['ingested_attachment_id'] ? $GLOBALS['registry_object'] : null;
    }
    public static function update_object( $id, $args ) {
        $GLOBALS['registry_object'] = array_merge( (array) $GLOBALS['registry_object'], (array) $args );
        $GLOBALS['registry_object']['id'] = (int) $id;
        if ( isset( $args['metadata'] ) ) $GLOBALS['registry_object']['metadata'] = $args['metadata'];
        return $GLOBALS['registry_object'];
    }
    public static function upsert_reference( $object_id, $args ) { return 77; }
    public static function get_references( $object_id ) { return []; }
    public static function get_variant( $object_id, $profile ) { return null; }
}

class IARF_Media_Delivery_Service {
    public static function url_for( $object, $profile = 'original', $user_id = null ) {
        return 'https://example.test/wp-json/iarf/v1/assets/' . $object['uuid'] . '/' . $profile;
    }
    public static function download_url_for( $object, $user_id = null ) {
        return self::url_for( $object, 'original', $user_id ) . '?download=1';
    }
}

class IARF_Network_Media_SVG_Helper {
    public static function is_svg_mime( $mime ): bool { return 'image/svg+xml' === $mime; }
}

class Fake_Wpdb {
    public string $postmeta = 'wp_postmeta';
    public string $prefix = 'wp_';
    public function prepare( $query, ...$args ) { return (string) $query; }
    public function esc_like( $value ): string { return addcslashes( (string) $value, '%_\\' ); }
    public function get_results( $query, $format = null ) {
        $rows = [];
        foreach ( $GLOBALS['meta_store'] as $id => $metas ) {
            if ( isset( $GLOBALS['meta_store'][ $id ]['_wp_attached_file'] ) ) {
                $rows[] = [ 'attachment_id' => (int) $id, 'attached_file' => $metas['_wp_attached_file'] ];
            }
        }
        return $rows;
    }
}
$GLOBALS['wpdb'] = new Fake_Wpdb();

function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_parse_args( $args, $defaults = [] ) { return array_merge( (array) $defaults, (array) $args ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function sanitize_mime_type( $value ) { return trim( (string) $value ); }
function sanitize_file_name( $value ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', basename( (string) $value ) ); }
function trailingslashit( $value ) { return rtrim( (string) $value, '/\\' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( (string) $value, '/\\' ); }
function wp_normalize_path( $value ) { return str_replace( '\\', '/', (string) $value ); }
function wp_basename( $value ) { return basename( str_replace( '\\', '/', (string) $value ) ); }
function wp_delete_file( $file ) { if ( is_file( $file ) ) unlink( $file ); return true; }
function wp_kses_post( $value ) { return (string) $value; }
function esc_url_raw( $value ) { return (string) $value; }
function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
function get_current_user_id() { return 7; }
function wp_salt( $scheme ) { return 'test-salt'; }
function absint( $value ) { return abs( (int) $value ); }
function add_query_arg( $args, $value, $url = null ) {
    if ( ! is_array( $args ) ) { $args = [ $args => $value ]; $value = $url; }
    return $value . ( str_contains( (string) $value, '?' ) ? '&' : '?' ) . http_build_query( (array) $args );
}
function get_post_type( $id ) { return 'attachment'; }
function get_post_mime_type( $id ) { return $GLOBALS['mime_store'][ (int) $id ] ?? ''; }
function wp_attachment_is_image( $id ) { return 0 === strpos( (string) get_post_mime_type( $id ), 'image/' ); }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta_store'][ (int) $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta_store'][ (int) $id ][ $key ] = $value; return true; }
function get_post_field( $field, $id ) { return 7; }
function get_attached_file( $id ) {
    $attached = (string) get_post_meta( $id, '_wp_attached_file', true );
    if ( '' === $attached ) return false;
    if ( '/' === $attached[0] ) return $attached;
    return $GLOBALS['test_uploads'] . '/' . ltrim( $attached, '/' );
}
function wp_insert_attachment( $data, $file, $parent = 0, $wp_error = false ) {
    $id = (int) $GLOBALS['next_attachment_id']++;
    $uploads_prefix = trailingslashit( $GLOBALS['test_uploads'] );
    $normalized = wp_normalize_path( (string) $file );
    $GLOBALS['meta_store'][ $id ]['_wp_attached_file'] = 0 === strpos( $normalized, $uploads_prefix )
        ? substr( $normalized, strlen( $uploads_prefix ) )
        : (string) $file;
    $GLOBALS['mime_store'][ $id ] = (string) ( $data['post_mime_type'] ?? '' );
    return $id;
}
function wp_update_attachment_metadata( $id, $metadata ) {
    $GLOBALS['attachment_meta_store'][ (int) $id ] = $metadata;
    return true;
}

$services = dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/services/';
require_once $services . 'class-media-image-normaliser.php';
require_once $services . 'class-protected-media-ingest-service.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-network-media-image-helper.php';
require_once __DIR__ . '/../wp-content/plugins/iarf-network/inc/services/class-media-picture-limits.php';
require_once $services . 'class-media-derivative-service.php';
require_once $services . 'class-protected-media-attached-file-repair.php';

function check_protected_media( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Protected media attached file test failed: {$message}\n" );
        exit( 1 );
    }
}

// 1. New ingests store no absolute path once canonical storage has verified.
$source_path = $GLOBALS['test_tmp'] . '/source.png';
$picture = imagecreatetruecolor( 16, 12 );
imagepng( $picture, $source_path );
imagedestroy( $picture );
$ingested = IARF_Protected_Media_Ingest_Service::ingest_file( $source_path, [
    'filename' => 'holiday.png',
    'mime_type' => 'image/png',
    'title' => 'Holiday',
    'owner_user_id' => 7,
    'width' => 800,
    'height' => 600,
] );
check_protected_media( is_array( $ingested ), 'ingest_file must succeed with stubbed canonical storage' );
$attachment_id = (int) $ingested['attachment_id'];
$GLOBALS['ingested_attachment_id'] = $attachment_id;
$stored = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
check_protected_media( true === $GLOBALS['bridge_seen_exists'], 'canonical registration must see the staged source before it is removed' );
check_protected_media( ! file_exists( (string) $GLOBALS['bridge_seen_source'] ), 'the staged source must be deleted after ingest' );
check_protected_media( 1 === preg_match( '/^(import|normalised)-[a-f0-9]{32}\.png$/', $stored ), 'attached file must be the staged basename only, got: ' . $stored );
check_protected_media( false === strpos( $stored, '/' ) && false === strpos( $stored, $GLOBALS['test_work_base'] ), 'attached file must contain no filesystem path' );
check_protected_media( ( $GLOBALS['attachment_meta_store'][ $attachment_id ]['file'] ?? '' ) === $stored, 'attachment metadata file and attached file must agree on the basename' );

// 2. The classic media library payload gets delivery URLs, never a server path.
$delivery_url = 'https://example.test/wp-json/iarf/v1/assets/a3b2c1d0-1234-4abc-9def-0123456789ab/original';
$filtered_url = IARF_Media_Derivative_Service::filter_attachment_url( 'https://example.org/wp-content/uploads/' . $stored, $attachment_id );
check_protected_media( $delivery_url === $filtered_url, 'protected attachment URL must come through the delivery service' );

$filtered_src = IARF_Media_Derivative_Service::filter_attachment_image_src(
    [ 'https://example.org/wp-content/uploads/' . $stored, 150, 150, true ],
    $attachment_id,
    'thumbnail'
);
check_protected_media( is_array( $filtered_src ) && $delivery_url === $filtered_src[0] && 150 === $filtered_src[1], 'protected thumbnail must come through the delivery service' );

$prepared = IARF_Media_Derivative_Service::filter_prepare_attachment_for_js( [
    'id' => $attachment_id,
    'url' => 'https://example.org/wp-content/uploads/' . $stored,
    'filename' => $stored,
    'sizes' => [
        'thumbnail' => [ 'url' => 'https://example.org/wp-content/uploads/import-thumb-150x150.png', 'width' => 150, 'height' => 150 ],
        'medium' => [ 'url' => 'https://example.org/wp-content/uploads/import-medium-480x480.png', 'width' => 480, 'height' => 480 ],
    ],
    'thumb' => [ 'src' => 'https://example.org/wp-content/uploads/import-thumb-150x150.png', 'width' => 150, 'height' => 150 ],
], (object) [ 'ID' => $attachment_id ] );
$prepared_json = (string) wp_json_encode( $prepared );
check_protected_media( $delivery_url === ( $prepared['url'] ?? '' ), 'media library url must be the delivery URL' );
check_protected_media( $delivery_url === ( $prepared['sizes']['thumbnail']['url'] ?? '' ), 'media library thumbnail size must be the delivery URL' );
check_protected_media( $delivery_url === ( $prepared['thumb']['src'] ?? '' ), 'media library thumb src must be the delivery URL' );
check_protected_media( 'holiday.png' === ( $prepared['filename'] ?? '' ), 'media library filename must be the original name, not the staged name' );
check_protected_media( false === strpos( $prepared_json, 'uploads' ) && false === strpos( $prepared_json, $GLOBALS['test_work_base'] ) && false === strpos( $prepared_json, $GLOBALS['test_tmp'] ), 'media library payload must contain no filesystem path' );

// Ordinary attachments are untouched.
$GLOBALS['meta_store'][9999] = [ '_wp_attached_file' => '2026/01/photo.png' ];
$GLOBALS['mime_store'][9999] = 'image/png';
check_protected_media(
    'https://example.org/wp-content/uploads/2026/01/photo.png' === IARF_Media_Derivative_Service::filter_attachment_url( 'https://example.org/wp-content/uploads/2026/01/photo.png', 9999 ),
    'ordinary attachment URLs must be unchanged'
);
$ordinary = IARF_Media_Derivative_Service::filter_prepare_attachment_for_js(
    [ 'id' => 9999, 'url' => 'https://example.org/wp-content/uploads/2026/01/photo.png' ],
    (object) [ 'ID' => 9999 ]
);
check_protected_media( 'https://example.org/wp-content/uploads/2026/01/photo.png' === ( $ordinary['url'] ?? '' ), 'ordinary media library payloads must be unchanged' );

// 3. The repair command changes exactly the affected rows, once.
$GLOBALS['meta_store'][201] = [ '_wp_attached_file' => $GLOBALS['test_work_base'] . '/imports/import-legacy-one.png' ];
$GLOBALS['meta_store'][202] = [ '_wp_attached_file' => $GLOBALS['test_work_base'] . '/imports/import-legacy-two.jpg' ];
$GLOBALS['meta_store'][203] = [ '_wp_attached_file' => '2026/01/photo.png' ];
$GLOBALS['meta_store'][204] = [ '_wp_attached_file' => '/var/www/elsewhere/file.png' ];
$GLOBALS['meta_store'][205] = [ '_wp_attached_file' => 'iarf-app-media/user-7/2026/01/photo.png' ];

$dry = IARF_Protected_Media_Attached_File_Repair::run( false );
check_protected_media( true === $dry['dry_run'] && 2 === $dry['count'] && [ 201, 202 ] === $dry['attachment_ids'], 'dry run must count exactly the work-dir absolute paths' );
check_protected_media( $GLOBALS['test_work_base'] . '/imports/import-legacy-one.png' === $GLOBALS['meta_store'][201]['_wp_attached_file'], 'dry run must not change rows' );

$applied = IARF_Protected_Media_Attached_File_Repair::run( true );
check_protected_media( false === $applied['dry_run'] && 2 === $applied['count'] && [ 201, 202 ] === $applied['attachment_ids'], 'apply must repair exactly the affected rows' );
check_protected_media( 'import-legacy-one.png' === $GLOBALS['meta_store'][201]['_wp_attached_file'], 'repair must store the basename new ingests store' );
check_protected_media( 'import-legacy-two.jpg' === $GLOBALS['meta_store'][202]['_wp_attached_file'], 'repair must store the basename new ingests store' );
check_protected_media( '2026/01/photo.png' === $GLOBALS['meta_store'][203]['_wp_attached_file'], 'repair must not touch ordinary attachments' );
check_protected_media( '/var/www/elsewhere/file.png' === $GLOBALS['meta_store'][204]['_wp_attached_file'], 'repair must not touch absolute paths outside the media work dir' );
check_protected_media( 'iarf-app-media/user-7/2026/01/photo.png' === $GLOBALS['meta_store'][205]['_wp_attached_file'], 'repair must not touch app-media uploads paths' );
check_protected_media( $stored === $GLOBALS['meta_store'][ $attachment_id ]['_wp_attached_file'], 'repair must not touch already-repaired ingests' );

$again = IARF_Protected_Media_Attached_File_Repair::run( true );
check_protected_media( 0 === $again['count'] && [] === $again['attachment_ids'], 'a second repair run must be a no-op' );

// Registration and filter wiring, in the neighbouring contract-test style.
$loader_source = (string) file_get_contents( dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/class-iarf-plugin-loader.php' );
$repair_source = (string) file_get_contents( $services . 'class-protected-media-attached-file-repair.php' );
$derivative_source = (string) file_get_contents( $services . 'class-media-derivative-service.php' );
check_protected_media( false !== strpos( $loader_source, "require_once __DIR__ . '/services/class-protected-media-attached-file-repair.php'" ), 'plugin loader must load the repair command under WP-CLI' );
check_protected_media( false !== strpos( $repair_source, "WP_CLI::add_command( 'iarf-network-media repair-protected-attached-files'" ), 'repair command must register its WP-CLI command' );
check_protected_media( false !== strpos( $derivative_source, "add_filter( 'wp_prepare_attachment_for_js'" ), 'derivative service must filter the media library payload' );
check_protected_media( false !== strpos( $derivative_source, "add_filter( 'wp_get_attachment_url'" ), 'derivative service must filter protected attachment URLs' );

echo "Protected media attached file test passed.\n";
