<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );
if ( ! defined( 'ARRAY_A' ) ) define( 'ARRAY_A', 'ARRAY_A' );

function published_calendar_image_test_assert_same( $expected, $actual, string $message ): void {
    if ( $expected !== $actual ) {
        fwrite( STDERR, "Published Calendar image test failed: {$message}\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) . "\n" );
        exit( 1 );
    }
}

function published_calendar_image_test_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "Published Calendar image test failed: {$message}\n" );
        exit( 1 );
    }
}

class Published_Calendar_Image_Test_Wpdb {
    public $prefix = 'wp_';
    public $rows = [];
    public $reads = [];

    public function prepare( $query, ...$arguments ) {
        foreach ( $arguments as $argument ) {
            $query = preg_replace( '/%d/', (string) (int) $argument, $query, 1 );
        }
        return $query;
    }

    public function get_var( $query ) {
        $this->reads[] = $query;
        if ( ! preg_match( '/WHERE c\.id = (\d+)/', $query, $matches ) ) return null;
        $row = $this->rows[(int) $matches[1]] ?? null;
        if ( ! is_array( $row ) ) return null;
        if ( false !== strpos( $query, "c.status = 'published'" ) && 'published' !== (string) ( $row['status'] ?? '' ) ) return null;
        if ( 'published' !== (string) ( $row['revision_state'] ?? '' ) ) return null;
        return $row['payload'] ?? null;
    }
}

class IARF_LMS_Course_Image_Media_Service {
    public static $network_ids = [];
    public static $throw = false;
    public static function is_network_attachment( $attachment_id ) {
        if ( self::$throw ) throw new RuntimeException( 'bounded test helper failure' );
        return ! empty( self::$network_ids[(int) $attachment_id] );
    }
}

class IARF_Media_Registry {
    public static $objects = [];
    public static $references = [];
    public static $variants = [];
    public static $throw_attachment_lookup = false;
    public static function get_object_by_attachment_id( $attachment_id ) {
        if ( self::$throw_attachment_lookup ) throw new RuntimeException( 'bounded test registry failure' );
        return self::$objects[(int) $attachment_id] ?? null;
    }
    public static function get_references( $object_id ) { return self::$references[(int) $object_id] ?? []; }
    public static function get_variant( $object_id, $profile ) { return self::$variants[(int) $object_id][(string) $profile] ?? null; }
}

class IARF_Media_Access_Policy {
    public static $checks = [];
    public static function is_public( $object, $references ) {
        self::$checks[] = [ 'object' => $object, 'references' => $references ];
        return ! empty( $object['public'] );
    }
}

class IARF_Media_Delivery_Service {
    public static $urls = [];
    public static $calls = [];
    public static function url_for( $object, $profile = 'original', $user_id = null ) {
        self::$calls[] = [ 'object_id' => (int) $object['id'], 'profile' => (string) $profile, 'user_id' => $user_id ];
        return self::$urls[(int) $object['id']][(string) $profile] ?? '';
    }
}

function get_post_type( $attachment_id ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['type'] ?? '';
}

function get_post_mime_type( $attachment_id ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['mime'] ?? '';
}

function get_post_status( $attachment_id ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['status'] ?? '';
}

function get_post_meta( $attachment_id, $key, $single = false ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['meta'][$key] ?? '';
}

function get_attached_file( $attachment_id ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['file'] ?? '';
}

function wp_get_attachment_metadata( $attachment_id ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['attachment_metadata'] ?? null;
}

function wp_get_attachment_image_src( $attachment_id, $size = 'thumbnail' ) {
    $attachment = $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id] ?? [];
    return 'large' === $size ? ( $attachment['large'] ?? false ) : false;
}

function wp_get_attachment_url( $attachment_id ) {
    return $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id]['url'] ?? false;
}

function wp_upload_dir() {
    return $GLOBALS['published_calendar_image_uploads'];
}

function attachment_url_to_postid( $url ) {
    return (int) ( $GLOBALS['published_calendar_image_url_ids'][(string) $url] ?? 0 );
}

function wp_normalize_path( $path ) {
    return str_replace( '\\', '/', (string) $path );
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-published-snapshot-reader.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-published-calendar-image-service.php';

$wpdb = new Published_Calendar_Image_Test_Wpdb();
$GLOBALS['wpdb'] = $wpdb;
$test_root = sys_get_temp_dir() . '/iarf-published-calendar-image-' . getmypid();
$upload_root = $test_root . '/uploads';
if ( ! is_dir( $upload_root ) && ! mkdir( $upload_root, 0770, true ) && ! is_dir( $upload_root ) ) {
    fwrite( STDERR, "Published Calendar image test failed: could not create temporary uploads directory.\n" );
    exit( 1 );
}
$GLOBALS['published_calendar_image_uploads'] = [
    'basedir' => $upload_root,
    'baseurl' => 'https://example.test/wp-content/uploads',
    'error' => false,
];
$GLOBALS['published_calendar_image_attachments'] = [];
$GLOBALS['published_calendar_image_url_ids'] = [];

function published_calendar_image_test_register_native( $attachment_id, $filename, $large_url = null, $url = null, $meta = [], $create_file = true, $attachment_metadata = null ) {
    $upload_root = $GLOBALS['published_calendar_image_uploads']['basedir'];
    $path = $upload_root . '/' . $filename;
    if ( $create_file ) file_put_contents( $path, 'bounded test image source ' . (int) $attachment_id );
    $base = 'https://example.test/wp-content/uploads/' . $filename;
    $large_url = null === $large_url ? $base : $large_url;
    $url = null === $url ? $base : $url;
    $attachment_metadata = null === $attachment_metadata
        ? [ 'file' => $filename, 'sizes' => [], 'width' => 1920, 'height' => 1080 ]
        : $attachment_metadata;
    $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id] = [
        'type' => 'attachment',
        'mime' => 'image/jpeg',
        'status' => 'inherit',
        'file' => $path,
        'large' => [ $large_url, 640, 480 ],
        'url' => $url,
        'meta' => array_merge( [ '_wp_attached_file' => $filename, '_wp_attachment_metadata' => $attachment_metadata ], $meta ),
        'attachment_metadata' => $attachment_metadata,
    ];
    $GLOBALS['published_calendar_image_url_ids'][$base] = (int) $attachment_id;
    $GLOBALS['published_calendar_image_url_ids'][$url] = (int) $attachment_id;
    return $base;
}

function published_calendar_image_test_register_network( $attachment_id ) {
    $GLOBALS['published_calendar_image_attachments'][(int) $attachment_id] = [
        'type' => 'attachment',
        'mime' => 'image/jpeg',
        'status' => 'inherit',
        'file' => '',
        'large' => false,
        'url' => 'https://example.test/wp-content/uploads/network-raw.jpg',
        'meta' => [ '_iarf_app_media' => '1' ],
    ];
}

function published_calendar_image_test_snapshot( $image_attachment_id = 0, $course_image_attachment_id = 0, $item_image_url = '', $course_image_url = '', $event_id = 501, $item_id = 41, $parent_id = 0, $publish_to_calendar = 1 ) {
    return [
        'course' => [
            'id' => 11,
            'image_attachment_id' => $course_image_attachment_id,
            'image_url' => $course_image_url,
        ],
        'syllabus' => [
            [
                'id' => $item_id,
                'parent_id' => $parent_id,
                'calendar_event_id' => $event_id,
                'publish_to_calendar' => $publish_to_calendar,
                'image_attachment_id' => $image_attachment_id,
                'image_url' => $item_image_url,
            ],
        ],
    ];
}

function published_calendar_image_test_seed( $snapshot, $status = 'published', $revision_state = 'published' ) {
    global $wpdb;
    $wpdb->rows[11] = [
        'status' => (string) $status,
        'revision_state' => (string) $revision_state,
        'payload' => json_encode( $snapshot ),
    ];
}

function published_calendar_image_test_reset_media() {
    IARF_LMS_Course_Image_Media_Service::$network_ids = [];
    IARF_LMS_Course_Image_Media_Service::$throw = false;
    IARF_Media_Registry::$objects = [];
    IARF_Media_Registry::$references = [];
    IARF_Media_Registry::$variants = [];
    IARF_Media_Registry::$throw_attachment_lookup = false;
    IARF_Media_Access_Policy::$checks = [];
    IARF_Media_Delivery_Service::$urls = [];
    IARF_Media_Delivery_Service::$calls = [];
}

function published_calendar_image_test_event( $changes = [] ) {
    return (object) array_merge( [
        'id' => 501,
        'source_type' => 'iarf_lms',
        'source_id' => 11,
        'source_sub_id' => 41,
    ], $changes );
}

function published_calendar_image_test_network_object( $attachment_id, $object_id, $source_generation = 7, $policy_generation = 3, $public = true ) {
    $object = [
        'id' => $object_id,
        'legacy_attachment_id' => $attachment_id,
        'uuid' => sprintf( 'aabbccdd-1111-2222-3333-%012d', $object_id ),
        'state' => 'ready',
        'mime_type' => 'image/jpeg',
        'source_generation' => $source_generation,
        'policy_generation' => $policy_generation,
        'width' => 2048,
        'height' => 1365,
        'public' => $public,
    ];
    IARF_Media_Registry::$objects[$attachment_id] = $object;
    IARF_Media_Registry::$references[$object_id] = [ [ 'role' => 'image_published', 'visibility' => 'public' ] ];
    return $object;
}

$passed = 0;
$native_item_url = published_calendar_image_test_register_native( 101, 'item.jpg' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 101 ) );
$native = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
$native_hash = hash_file( 'sha256', $upload_root . '/item.jpg' );
published_calendar_image_test_assert(
    1 === count( $wpdb->reads )
        && false !== strpos( $wpdb->reads[0], "c.status = 'published'" )
        && false !== strpos( $wpdb->reads[0], "r.revision_state = 'published'" ),
    'resolver did not use exactly one active-published snapshot read'
);
++ $passed;
published_calendar_image_test_assert_same( [
    'image_id' => 101,
    'attachment_id' => 101,
    'image_url' => $native_item_url,
    'image_identity' => 'native:101:' . $native_hash,
    'width' => 640,
    'height' => 480,
    'profiles' => [],
    'source_generation' => 0,
    'policy_generation' => 0,
], $native, 'published item native image did not resolve to its WordPress delivery and content identity' );
++ $passed;

$native_original_url = published_calendar_image_test_register_native(
    112,
    'native-original-dimensions.jpg',
    'https://example.test/private/native-large.jpg'
);
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 112 ) );
$native_original = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( [
    'attachment_id' => 112,
    'image_url' => $native_original_url,
    'width' => 1920,
    'height' => 1080,
    'profiles' => [],
], [
    'attachment_id' => $native_original['attachment_id'] ?? null,
    'image_url' => $native_original['image_url'] ?? null,
    'width' => $native_original['width'] ?? null,
    'height' => $native_original['height'] ?? null,
    'profiles' => $native_original['profiles'] ?? null,
], 'native original fallback did not report attachment metadata dimensions' );
++ $passed;

published_calendar_image_test_register_native( 102, 'course.jpg' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 999, 102 ) );
$course_fallback = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 102, $course_fallback['image_id'] ?? null, 'invalid item attachment did not fall through to the published course attachment' );
++ $passed;

$legacy_url = published_calendar_image_test_register_native( 103, 'legacy.jpg' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $legacy_url ) );
$legacy = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 103, $legacy['image_id'] ?? null, 'safe legacy uploads URL did not map to a native attachment' );
++ $passed;

$recorded_variant_base = published_calendar_image_test_register_native(
    106,
    'recorded-family.jpg',
    null,
    null,
    [],
    true,
    [ 'file' => 'recorded-family.jpg', 'sizes' => [ 'large' => [ 'file' => 'recorded-family-640x480.jpg' ] ] ]
);
$recorded_variant_url = str_replace( 'recorded-family.jpg', 'recorded-family-640x480.jpg', $recorded_variant_base );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $recorded_variant_url ) );
$recorded_variant = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 106, $recorded_variant['image_id'] ?? null, 'metadata-recorded image variant did not map to its native attachment' );
++ $passed;

published_calendar_image_test_register_native( 107, 'invented-family.jpg' );
$invented_variant_url = 'https://example.test/wp-content/uploads/invented-family-999x888.jpg';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $invented_variant_url ) );
$invented_variant = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $invented_variant['image_identity'] ?? null, 'unrecorded dimension-suffixed URL was accepted through canonical filename mapping' );
++ $passed;

$malformed_metadata_base = published_calendar_image_test_register_native(
    118,
    'malformed-family.jpg',
    null,
    null,
    [ '_wp_attachment_metadata' => [ 'sizes' => 'malformed' ] ],
    true,
    [ 'file' => 'malformed-family.jpg', 'sizes' => [ 'large' => [ 'file' => 'malformed-family-640x480.jpg' ] ] ]
);
$malformed_metadata_url = str_replace( 'malformed-family.jpg', 'malformed-family-640x480.jpg', $malformed_metadata_base );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $malformed_metadata_url ) );
$malformed_metadata = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $malformed_metadata['image_identity'] ?? null, 'malformed raw attachment metadata was replaced with the typed metadata projection' );
++ $passed;

$dimension_ending_original = published_calendar_image_test_register_native( 108, 'original-999x888.jpg' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $dimension_ending_original ) );
$exact_dimension_original = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 108, $exact_dimension_original['image_id'] ?? null, 'exact authoritative URL for a dimension-ending original was rejected' );
++ $passed;

published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, 'https://remote.example/private.jpg?token=secret', 0 ) );
$blank = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 0, $blank['image_id'] ?? null, 'unsafe legacy URL produced an image ID' );
published_calendar_image_test_assert_same( '', $blank['image_url'] ?? null, 'unsafe legacy URL was returned as a public image URL' );
published_calendar_image_test_assert_same( true, $blank['review_required'] ?? null, 'unmappable legacy image was silently treated as an explicit clear' );
published_calendar_image_test_assert_same( 'legacy_image_unresolved', $blank['review_reason'] ?? null, 'unmappable legacy image did not carry its stable review reason' );
++ $passed;

published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, 'https://example.test/wp-content/uploads/unmapped-native-cover.jpg' ) );
$unmapped_native_legacy = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( true, $unmapped_native_legacy['review_required'] ?? null, 'an unmappable legacy upload was treated as a default clear' );
published_calendar_image_test_assert_same( 'legacy_image_unresolved', $unmapped_native_legacy['review_reason'] ?? null, 'an unmappable legacy upload lost its review reason' );
++ $passed;

// A course cover taken from its Free Library item is a plain public upload, not an attachment.
$library_png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR4nGP4z8DwHwQZGBgAPOEH/7nhaxIAAAAASUVORK5CYII=' );
$library_items = $upload_root . '/free-library/items';
foreach ( [ '512_course-cover_fri', '513_item-cover_fri', '514_not-an-image_fri', 'outside-target' ] as $library_folder ) {
    if ( ! is_dir( $library_items . '/' . $library_folder ) ) mkdir( $library_items . '/' . $library_folder, 0770, true );
}
file_put_contents( $library_items . '/512_course-cover_fri/cover-thumb.webp', $library_png );
file_put_contents( $library_items . '/513_item-cover_fri/cover.jpg', $library_png . 'item' );
file_put_contents( $library_items . '/514_not-an-image_fri/cover.jpg', 'not an image at all' );
file_put_contents( $library_items . '/512_course-cover_fri/document.png', $library_png );
$library_base = 'https://example.test/wp-content/uploads/free-library/items/';
$course_cover_url = $library_base . '512_course-cover_fri/cover-thumb.webp';

published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, '', $course_cover_url ) );
$library_cover = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( $course_cover_url, $library_cover['image_url'] ?? null, 'a public Library course cover was not projected onto the event' );
published_calendar_image_test_assert_same( 0, $library_cover['image_id'] ?? null, 'a Library cover invented an attachment ID' );
published_calendar_image_test_assert_same( 'library-cover:' . hash( 'sha256', $library_png ), $library_cover['image_identity'] ?? null, 'a Library cover identity did not follow its bytes' );
published_calendar_image_test_assert_same( [ 2, 1 ], [ $library_cover['width'] ?? null, $library_cover['height'] ?? null ], 'a Library cover lost its real dimensions' );
published_calendar_image_test_assert( empty( $library_cover['review_required'] ), 'a public Library cover was still sent to review' );
++ $passed;

// A stray attachment left on the event from an earlier cover gives way to the published cover.
$stale_event_image = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 101 ] ) );
published_calendar_image_test_assert_same( [ 0, $course_cover_url ], [ $stale_event_image['image_id'] ?? null, $stale_event_image['image_url'] ?? null ], 'an old event attachment outranked the published Library cover' );
++ $passed;

$item_cover_url = $library_base . '513_item-cover_fri/cover.jpg';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $item_cover_url, $course_cover_url ) );
$item_cover = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( $item_cover_url, $item_cover['image_url'] ?? null, 'the item Library cover did not outrank the course cover' );
++ $passed;

$refused_library_urls = [
    'not an image' => $library_base . '514_not-an-image_fri/cover.jpg',
    'another file name' => $library_base . '512_course-cover_fri/document.png',
    'a missing file' => $library_base . '515_missing_fri/cover.jpg',
    'a query string' => $course_cover_url . '?token=secret',
    'another host' => 'https://elsewhere.test/wp-content/uploads/free-library/items/512_course-cover_fri/cover-thumb.webp',
    'a nested folder' => $library_base . '512_course-cover_fri/nested/cover.jpg',
    'a dot segment' => $library_base . '512_course-cover_fri/../512_course-cover_fri/cover-thumb.webp',
];
if ( function_exists( 'symlink' ) ) {
    $outside_cover = $test_root . '/outside-cover.png';
    file_put_contents( $outside_cover, $library_png );
    @symlink( $outside_cover, $library_items . '/outside-target/cover.png' );
    @symlink( $library_items . '/512_course-cover_fri', $library_items . '/516_linked-folder_fri' );
    if ( is_link( $library_items . '/outside-target/cover.png' ) ) $refused_library_urls['a symlinked file'] = $library_base . 'outside-target/cover.png';
    if ( is_link( $library_items . '/516_linked-folder_fri' ) ) $refused_library_urls['a symlinked folder'] = $library_base . '516_linked-folder_fri/cover-thumb.webp';
}
foreach ( $refused_library_urls as $label => $refused_url ) {
    published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, '', $refused_url ) );
    $refused = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
    published_calendar_image_test_assert_same( '', $refused['image_url'] ?? null, "a Library cover URL with {$label} was projected" );
    published_calendar_image_test_assert_same( true, $refused['review_required'] ?? null, "a Library cover URL with {$label} skipped review" );
}
++ $passed;

foreach ( [ '516_linked-folder_fri', 'outside-target/cover.png' ] as $library_link ) {
    if ( is_link( $library_items . '/' . $library_link ) ) unlink( $library_items . '/' . $library_link );
}
if ( isset( $outside_cover ) && is_file( $outside_cover ) ) unlink( $outside_cover );
foreach ( glob( $library_items . '/*/*' ) ?: [] as $library_file ) {
    if ( is_file( $library_file ) ) unlink( $library_file );
}
foreach ( glob( $library_items . '/*' ) ?: [] as $library_dir ) @rmdir( $library_dir );
@rmdir( $library_items );
@rmdir( $upload_root . '/free-library' );

published_calendar_image_test_seed( published_calendar_image_test_snapshot() );
$explicit_blank = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 113 ] ) );
published_calendar_image_test_assert_same( 'none', $explicit_blank['image_identity'] ?? null, 'explicit no-image did not stay blank' );
published_calendar_image_test_assert_same( false, array_key_exists( 'review_required', $explicit_blank ), 'explicit no-image incorrectly required manual review' );
++ $passed;

published_calendar_image_test_reset_media();
$network_attachment = 701;
published_calendar_image_test_register_network( $network_attachment );
$GLOBALS['published_calendar_image_attachments'][$network_attachment]['meta']['_iarf_protected_source_quarantined'] = '1';
$network_object = published_calendar_image_test_network_object( $network_attachment, 2701 );
IARF_LMS_Course_Image_Media_Service::$network_ids[$network_attachment] = true;
IARF_Media_Registry::$variants[2701]['thumbnail'] = [ 'state' => 'ready', 'source_generation' => 7, 'width' => 120, 'height' => 120 ];
IARF_Media_Registry::$variants[2701]['card'] = [ 'state' => 'ready', 'source_generation' => 7, 'width' => 900, 'height' => 600 ];
IARF_Media_Registry::$variants[2701]['large'] = [ 'state' => 'ready', 'source_generation' => 7, 'width' => 1500, 'height' => 1000 ];
IARF_Media_Registry::$variants[2701]['medium'] = [ 'state' => 'ready', 'source_generation' => 7, 'width' => 480, 'height' => 320 ];
IARF_Media_Delivery_Service::$urls[2701]['thumbnail'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002701/thumbnail?policy=3&v=7';
IARF_Media_Delivery_Service::$urls[2701]['card'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002701/card?policy=3&v=7';
IARF_Media_Delivery_Service::$urls[2701]['large'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002701/large?policy=3&v=7&hash=abc';
IARF_Media_Delivery_Service::$urls[2701]['medium'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002701/medium?policy=3&v=7';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $network_attachment ) );
$managed = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( [
    'image_id' => 0,
    'attachment_id' => $network_attachment,
    'image_url' => IARF_Media_Delivery_Service::$urls[2701]['large'],
    'image_identity' => 'network:' . $network_object['uuid'] . ':7:3',
    'width' => 1500,
    'height' => 1000,
    'profiles' => [
        'list' => [ 'url' => IARF_Media_Delivery_Service::$urls[2701]['thumbnail'], 'width' => 120, 'height' => 120 ],
        'card' => [ 'url' => IARF_Media_Delivery_Service::$urls[2701]['card'], 'width' => 900, 'height' => 600 ],
        'hero' => [ 'url' => IARF_Media_Delivery_Service::$urls[2701]['large'], 'width' => 1500, 'height' => 1000 ],
    ],
    'source_generation' => 7,
    'policy_generation' => 3,
], $managed, 'public managed image did not use its ready current-generation large variant' );
published_calendar_image_test_assert_same( [ 0 ], array_values( array_unique( array_column( IARF_Media_Delivery_Service::$calls, 'user_id' ) ) ), 'managed delivery did not request anonymous access explicitly' );
++ $passed;

published_calendar_image_test_reset_media();
$private_attachment = 702;
published_calendar_image_test_register_network( $private_attachment );
$private_object = published_calendar_image_test_network_object( $private_attachment, 2702, 9, 4, false );
IARF_LMS_Course_Image_Media_Service::$network_ids[$private_attachment] = true;
IARF_Media_Delivery_Service::$urls[2702]['original'] = 'https://example.test/wp-json/iarf/v1/assets/private/original?sigv=1&viewer=99&signature=private';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $private_attachment, 0, 'https://example.test/wp-content/uploads/private-original.jpg' ) );
$private = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $private['image_identity'] ?? null, 'admin-visible private managed image leaked or fell back to its raw URL' );
published_calendar_image_test_assert_same( [], IARF_Media_Delivery_Service::$calls, 'private managed delivery was requested using the current viewer' );
published_calendar_image_test_assert_same( $private_object, IARF_Media_Access_Policy::$checks[0]['object'] ?? null, 'managed privacy check did not use the registry object' );
++ $passed;

published_calendar_image_test_seed( published_calendar_image_test_snapshot( $private_attachment ) );
$private_without_legacy_url = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( false, array_key_exists( 'review_required', $private_without_legacy_url ), 'a known private positive attachment alone was misclassified as an unresolved legacy image' );
++ $passed;

// An existing Calendar ID can bridge a missing attachment lookup only when the published URL exactly proves its family.
$bridge_url = published_calendar_image_test_register_native( 113, 'bridge-current.jpg' );
$GLOBALS['published_calendar_image_url_ids'][$bridge_url] = 0;
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $bridge_url ) );
$bridged = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 113 ] ) );
published_calendar_image_test_assert_same( 113, $bridged['image_id'] ?? null, 'exact published attachment-family proof did not recover the existing public Calendar image' );
published_calendar_image_test_assert_same( false, array_key_exists( 'review_required', $bridged ), 'a successfully bridged image still required review' );
++ $passed;

published_calendar_image_test_register_native( 114, 'bridge-lookalike.jpg' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, 'https://example.test/wp-content/uploads/not-the-attachment.jpg' ) );
$lookalike_bridge = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 114 ] ) );
published_calendar_image_test_assert_same( true, $lookalike_bridge['review_required'] ?? null, 'a lookalike legacy path bridged to an unrelated Calendar attachment' );
++ $passed;

$mismatch_url = published_calendar_image_test_register_native( 115, 'bridge-mismatch-source.jpg' );
$GLOBALS['published_calendar_image_url_ids'][$mismatch_url] = 0;
published_calendar_image_test_register_native( 116, 'bridge-mismatch-calendar.jpg' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $mismatch_url ) );
$mismatched_bridge = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 116 ] ) );
published_calendar_image_test_assert_same( true, $mismatched_bridge['review_required'] ?? null, 'an event attachment ID from a different legacy family was accepted' );
++ $passed;

$private_bridge_url = published_calendar_image_test_register_native( 117, 'bridge-private.jpg', null, null, [ '_iarf_cal_protected_media' => [ 'public_removed' => true ] ] );
$GLOBALS['published_calendar_image_url_ids'][$private_bridge_url] = 0;
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $private_bridge_url ) );
$private_bridge = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 117 ] ) );
published_calendar_image_test_assert_same( true, $private_bridge['review_required'] ?? null, 'an actively protected native Calendar attachment was bridged into public delivery' );
++ $passed;

$private_source_url = published_calendar_image_test_register_native( 119, 'bridge-private-source.jpg' );
$GLOBALS['published_calendar_image_url_ids'][$private_source_url] = 0;
published_calendar_image_test_register_native( 118, 'bridge-private-binding.jpg', null, null, [ '_iarf_cal_protected_media' => [ 'public_removed' => true ] ] );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 118, 0, $private_source_url ) );
$private_binding_bridge = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'image_id' => 119 ] ) );
published_calendar_image_test_assert_same( false, array_key_exists( 'review_required', $private_binding_bridge ), 'a positive private source binding was misclassified as unresolved legacy media' );
published_calendar_image_test_assert_same( 0, $private_binding_bridge['image_id'] ?? null, 'the old event image bypassed a known-private published attachment binding' );
++ $passed;

$unbound_bridge = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( [ 'source_sub_id' => 999, 'image_id' => 113 ] ) );
published_calendar_image_test_assert_same( null, $unbound_bridge, 'an unbound event reached legacy attachment bridging' );
++ $passed;

published_calendar_image_test_reset_media();
$unmarked_private_attachment = 705;
$unmarked_private_url = published_calendar_image_test_register_native( $unmarked_private_attachment, 'unmarked-private-raw.jpg' );
$unmarked_private_object = published_calendar_image_test_network_object( $unmarked_private_attachment, 2705, 15, 8, false );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $unmarked_private_attachment, 0, $unmarked_private_url ) );
$unmarked_private = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $unmarked_private['image_identity'] ?? null, 'unmarked private registry object fell through to its raw public-upload attachment' );
published_calendar_image_test_assert_same( [], IARF_Media_Delivery_Service::$calls, 'unmarked private object requested a managed delivery URL' );
published_calendar_image_test_assert_same( $unmarked_private_object, IARF_Media_Access_Policy::$checks[0]['object'] ?? null, 'registry ownership was not checked after the marker helper returned false' );
++ $passed;

published_calendar_image_test_reset_media();
$bad_registry_url = published_calendar_image_test_register_native( 706, 'registry-error-raw.jpg' );
IARF_Media_Registry::$throw_attachment_lookup = true;
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $bad_registry_url ) );
$registry_error = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $registry_error['image_identity'] ?? null, 'registry lookup failure downgraded an attachment to a native raw URL' );
++ $passed;

published_calendar_image_test_reset_media();
$bad_helper_url = published_calendar_image_test_register_native( 707, 'helper-error-raw.jpg' );
IARF_LMS_Course_Image_Media_Service::$throw = true;
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 0, 0, $bad_helper_url ) );
$helper_error = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $helper_error['image_identity'] ?? null, 'marker-helper failure fell through to a native raw URL' );
++ $passed;

published_calendar_image_test_reset_media();
$marker_attachment = 708;
published_calendar_image_test_register_network( $marker_attachment );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $marker_attachment ) );
$marker_only = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $marker_only['image_identity'] ?? null, 'Network attachment marker was ignored without a registry object' );
++ $passed;

published_calendar_image_test_reset_media();
$stale_attachment = 703;
published_calendar_image_test_register_network( $stale_attachment );
published_calendar_image_test_network_object( $stale_attachment, 2703, 12, 5, true );
IARF_LMS_Course_Image_Media_Service::$network_ids[$stale_attachment] = true;
IARF_Media_Registry::$variants[2703]['large'] = [ 'state' => 'ready', 'source_generation' => 11, 'width' => 1600, 'height' => 1000 ];
IARF_Media_Registry::$variants[2703]['medium'] = [ 'state' => 'failed', 'source_generation' => 12 ];
IARF_Media_Delivery_Service::$urls[2703]['original'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002703/original?policy=5&v=12';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $stale_attachment ) );
$original = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( IARF_Media_Delivery_Service::$urls[2703]['original'], $original['image_url'] ?? null, 'stale or failed variants did not fall back to the managed original' );
published_calendar_image_test_assert_same( [ 'width' => 2048, 'height' => 1365 ], [ 'width' => $original['width'] ?? null, 'height' => $original['height'] ?? null ], 'managed original did not fall back to registry object dimensions' );
published_calendar_image_test_assert_same( [], $original['profiles'] ?? null, 'stale or failed managed variants appeared in profile data' );
++ $passed;

published_calendar_image_test_reset_media();
$signed_attachment = 704;
published_calendar_image_test_register_network( $signed_attachment );
published_calendar_image_test_network_object( $signed_attachment, 2704, 13, 6, true );
IARF_LMS_Course_Image_Media_Service::$network_ids[$signed_attachment] = true;
IARF_Media_Registry::$variants[2704]['large'] = [ 'state' => 'ready', 'source_generation' => 13, 'width' => 1600, 'height' => 1000 ];
IARF_Media_Delivery_Service::$urls[2704]['large'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002704/large?policy=6&v=13&viewer=12&signature=private';
IARF_Media_Delivery_Service::$urls[2704]['original'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002704/original?policy=6&v=13';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $signed_attachment ) );
$unsigned_fallback = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( IARF_Media_Delivery_Service::$urls[2704]['original'], $unsigned_fallback['image_url'] ?? null, 'token-dependent managed variant was not rejected in favor of anonymous canonical delivery' );
published_calendar_image_test_assert_same( [], $unsigned_fallback['profiles'] ?? null, 'token-dependent managed profile was included in anonymous profile data' );
++ $passed;

published_calendar_image_test_reset_media();
$dimension_attachment = 715;
published_calendar_image_test_register_network( $dimension_attachment );
published_calendar_image_test_network_object( $dimension_attachment, 2715, 20, 9, true );
IARF_LMS_Course_Image_Media_Service::$network_ids[$dimension_attachment] = true;
IARF_Media_Registry::$variants[2715]['thumbnail'] = [ 'state' => 'ready', 'source_generation' => 20, 'width' => 0, 'height' => 120 ];
IARF_Media_Registry::$variants[2715]['card'] = [ 'state' => 'ready', 'source_generation' => 19, 'width' => 900, 'height' => 600 ];
IARF_Media_Registry::$variants[2715]['large'] = [ 'state' => 'ready', 'source_generation' => 20, 'width' => 1200, 'height' => 800 ];
IARF_Media_Delivery_Service::$urls[2715]['thumbnail'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002715/thumbnail?policy=9&v=20';
IARF_Media_Delivery_Service::$urls[2715]['card'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002715/card?policy=9&v=20';
IARF_Media_Delivery_Service::$urls[2715]['large'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002715/large?policy=9&v=20';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $dimension_attachment ) );
$current_profile = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( [ 'width' => 1200, 'height' => 800 ], [ 'width' => $current_profile['width'] ?? null, 'height' => $current_profile['height'] ?? null ], 'current primary profile dimensions were not projected' );
published_calendar_image_test_assert_same( [
    'hero' => [ 'url' => IARF_Media_Delivery_Service::$urls[2715]['large'], 'width' => 1200, 'height' => 800 ],
], $current_profile['profiles'] ?? null, 'stale or zero-dimension profiles were included in managed profile data' );
++ $passed;

published_calendar_image_test_reset_media();
$medium_hero_attachment = 716;
published_calendar_image_test_register_network( $medium_hero_attachment );
published_calendar_image_test_network_object( $medium_hero_attachment, 2716, 21, 10, true );
IARF_LMS_Course_Image_Media_Service::$network_ids[$medium_hero_attachment] = true;
IARF_Media_Registry::$variants[2716]['medium'] = [ 'state' => 'ready', 'source_generation' => 21, 'width' => 480, 'height' => 320 ];
IARF_Media_Delivery_Service::$urls[2716]['medium'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002716/medium?policy=10&v=21';
IARF_Media_Delivery_Service::$urls[2716]['original'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002716/original?policy=10&v=21';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $medium_hero_attachment ) );
$medium_hero = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( IARF_Media_Delivery_Service::$urls[2716]['medium'], $medium_hero['image_url'] ?? null, 'medium was not selected when the large primary variant was missing' );
published_calendar_image_test_assert_same( [
    'hero' => [ 'url' => IARF_Media_Delivery_Service::$urls[2716]['medium'], 'width' => 480, 'height' => 320 ],
], $medium_hero['profiles'] ?? null, 'hero did not use the ready current-generation medium fallback when large was missing' );
++ $passed;

published_calendar_image_test_reset_media();
$stale_large_attachment = 717;
published_calendar_image_test_register_network( $stale_large_attachment );
published_calendar_image_test_network_object( $stale_large_attachment, 2717, 22, 11, true );
IARF_LMS_Course_Image_Media_Service::$network_ids[$stale_large_attachment] = true;
IARF_Media_Registry::$variants[2717]['large'] = [ 'state' => 'ready', 'source_generation' => 21, 'width' => 1600, 'height' => 1000 ];
IARF_Media_Registry::$variants[2717]['medium'] = [ 'state' => 'ready', 'source_generation' => 22, 'width' => 480, 'height' => 320 ];
IARF_Media_Delivery_Service::$urls[2717]['medium'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002717/medium?policy=11&v=22';
IARF_Media_Delivery_Service::$urls[2717]['original'] = 'https://example.test/wp-json/iarf/v1/assets/aabbccdd-1111-2222-3333-000000002717/original?policy=11&v=22';
published_calendar_image_test_seed( published_calendar_image_test_snapshot( $stale_large_attachment ) );
$stale_large = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( IARF_Media_Delivery_Service::$urls[2717]['medium'], $stale_large['image_url'] ?? null, 'primary medium fallback was not used after a stale large variant' );
published_calendar_image_test_assert_same( [], $stale_large['profiles'] ?? null, 'stale large variant incorrectly enabled the hero medium fallback' );
++ $passed;

foreach ( [ 'draft', 'withdrawn' ] as $inactive_status ) {
    published_calendar_image_test_seed( published_calendar_image_test_snapshot( 101 ), $inactive_status, 'published' );
    published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() ), "{$inactive_status} course history was exposed" );
    ++$passed;
}
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 101 ), 'published', 'candidate' );
published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() ), 'non-published revision history was exposed' );
++ $passed;

published_calendar_image_test_seed( published_calendar_image_test_snapshot( 101 ) );
foreach ( [
    published_calendar_image_test_event( [ 'source_type' => 'ordinary' ] ),
    published_calendar_image_test_event( [ 'source_id' => 12 ] ),
    published_calendar_image_test_event( [ 'source_sub_id' => 42 ] ),
    published_calendar_image_test_event( [ 'id' => 502 ] ),
] as $mismatched_event ) {
    published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( $mismatched_event ), 'event source tuple mismatch was accepted as current-bound' );
    ++$passed;
}
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 101, 0, '', '', 501, 41, 9, 1 ) );
published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() ), 'nested syllabus item was accepted as a root calendar binding' );
++ $passed;

// A time slot shows its session's picture, not the course's and not one of its own.
$slot_snapshot = published_calendar_image_test_snapshot( 101, 102 );
$slot_snapshot['syllabus'][] = [ 'id' => 42, 'parent_id' => 41, 'calendar_event_id' => 0, 'publish_to_calendar' => 1, 'image_attachment_id' => 102, 'image_url' => '' ];
published_calendar_image_test_seed( $slot_snapshot );
$slot_event = [ 'id' => 502, 'parent_id' => 501, 'source_sub_id' => 42 ];
$slot = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( $slot_event ) );
published_calendar_image_test_assert_same( 'native:101:' . $native_hash, $slot['image_identity'] ?? null, 'a time slot did not take its session picture' );
++ $passed;
foreach ( [ [ 'parent_id' => 0 ], [ 'parent_id' => 503 ] ] as $detached ) {
    published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( array_merge( $slot_event, $detached ) ) ), 'a slot outside its session event was accepted' );
    ++ $passed;
}
$hidden_slot = $slot_snapshot;
$hidden_slot['syllabus'][0]['publish_to_calendar'] = 0;
published_calendar_image_test_seed( $hidden_slot );
published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event( $slot_event ) ), 'a slot of a session kept off the calendar was accepted' );
++ $passed;
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 101, 0, '', '', 501, 41, 0, 0 ) );
published_calendar_image_test_assert_same( null, IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() ), 'calendar-disabled published item was accepted' );
++ $passed;

published_calendar_image_test_register_native( 104, 'missing.jpg', null, null, [], false );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 104 ) );
$missing = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $missing['image_identity'] ?? null, 'missing native attachment file was delivered' );
++ $passed;

$outside_source = $test_root . '/outside-native.jpg';
file_put_contents( $outside_source, 'symlinked native source must not be delivered' );
published_calendar_image_test_register_native( 109, 'symlinked.jpg', null, null, [], false );
published_calendar_image_test_assert( symlink( $outside_source, $upload_root . '/symlinked.jpg' ), 'could not create bounded symlink test fixture' );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 109 ) );
$symlinked = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $symlinked['image_identity'] ?? null, 'native attachment source symlink was delivered' );
++ $passed;

$private_delivery_url = 'https://example.test/private/native-filtered.jpg';
published_calendar_image_test_register_native( 110, 'native-filtered.jpg', $private_delivery_url, $private_delivery_url );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 110 ) );
$filtered_native_delivery = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $filtered_native_delivery['image_identity'] ?? null, 'off-base native delivery URL was accepted' );
++ $passed;

$protected_url = published_calendar_image_test_register_native( 105, 'protected.jpg', null, null, [ '_iarf_cal_protected_media' => [ 'public_removed' => true ] ] );
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 105, 0, $protected_url ) );
$protected = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert_same( 'none', $protected['image_identity'] ?? null, 'actively protected Calendar attachment was delivered as a native upload' );
published_calendar_image_test_assert_same( 0, $protected['image_id'] ?? null, 'actively protected native attachment retained a public image ID' );
published_calendar_image_test_assert_same( '', $protected['image_url'] ?? null, 'actively protected native attachment leaked its upload URL' );
published_calendar_image_test_assert_same( false, array_key_exists( 'review_required', $protected ), 'a positive protected attachment binding was misclassified as unresolved legacy media' );
++ $passed;

published_calendar_image_test_assert_same( false, class_exists( 'IARF_Platform' ), 'test unexpectedly introduced a Platform dependency' );
published_calendar_image_test_assert_same( 'native:101:' . $native_hash, $native['image_identity'] ?? null, 'standalone resolution required Platform services' );
++ $passed;

foreach ( glob( $upload_root . '/*' ) ?: [] as $path ) {
    if ( is_file( $path ) ) unlink( $path );
}
if ( is_file( $outside_source ) ) unlink( $outside_source );
@rmdir( $upload_root );
@rmdir( $test_root );

// --- A calendar listing reads its course's published snapshot once and resolves each event from that read. ---
published_calendar_image_test_seed( published_calendar_image_test_snapshot( 112 ) );
$wpdb->reads = array();
$direct      = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert( 1 === count( $wpdb->reads ), 'a direct resolution should read the snapshot once' );
++ $passed;

$listing_events = array( published_calendar_image_test_event(), published_calendar_image_test_event(), published_calendar_image_test_event() );
$wpdb->reads    = array();
IARF_LMS_Published_Calendar_Image_Service::remember_listing_snapshots( $listing_events );
$listed = array();
foreach ( $listing_events as $listing_event ) {
	$listed[] = IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( $listing_event );
}
published_calendar_image_test_assert( 1 === count( $wpdb->reads ), 'a listing should read its course snapshot once, not once per event (read ' . count( $wpdb->reads ) . ' times)' );
published_calendar_image_test_assert_same( array( $direct, $direct, $direct ), $listed, 'events resolved from a listing read should match a direct resolution' );
++ $passed;

IARF_LMS_Published_Calendar_Image_Service::forget_listing_snapshots();
$wpdb->reads = array();
IARF_LMS_Published_Calendar_Image_Service::resolve_bound_event( published_calendar_image_test_event() );
published_calendar_image_test_assert( 1 === count( $wpdb->reads ), 'once the listing ends, a resolution should read the snapshot again' );
++ $passed;

echo "Published Calendar image resolver passed {$passed} bounded checks.\n";
