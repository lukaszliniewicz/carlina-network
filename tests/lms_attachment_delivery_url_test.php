<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . DIRECTORY_SEPARATOR );

function sanitize_key( $value ) {
    return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) );
}

function rest_url( $path = '' ) {
    $GLOBALS['attachment_test_rest_url_calls'] = (int) ( $GLOBALS['attachment_test_rest_url_calls'] ?? 0 ) + 1;
    return 'https://network.example.test/wp-json/' . ltrim( (string) $path, '/' );
}

function add_query_arg( $key, $value = null, $url = null ) {
    $GLOBALS['attachment_test_query_arg_calls'] = (int) ( $GLOBALS['attachment_test_query_arg_calls'] ?? 0 ) + 1;
    if ( is_array( $key ) ) {
        $args = $key;
        $target = (string) $value;
    } else {
        $args = [ (string) $key => $value ];
        $target = (string) $url;
    }
    $separator = false === strpos( $target, '?' ) ? '?' : '&';
    return $target . $separator . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
}

function esc_url_raw( $url ) {
    return (string) $url;
}

function is_user_logged_in() {
    return true;
}

function wp_create_nonce( $action ) {
    if ( 'wp_rest' !== $action ) throw new RuntimeException( 'Unexpected nonce action.' );
    return 'fresh-rest-nonce';
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-service.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-publication-service.php';

function assert_attachment_delivery( $condition, string $message ): void {
    if ( ! $condition ) {
        fwrite( STDERR, "LMS attachment delivery URL test failed: {$message}\n" );
        exit( 1 );
    }
}

class AttachmentSelectorDBTrap {
    public int $reads = 0;
    public int $writes = 0;

    public function __call( $name, $arguments ) {
        if ( preg_match( '/^(insert|update|delete|replace|query)/i', (string) $name ) ) {
            $this->writes++;
        } else {
            $this->reads++;
        }
        throw new RuntimeException( 'The pure attachment source selector must not call the database.' );
    }
}

$projection_reflection = new ReflectionClass( IARF_LMS_Course_Projection_Service::class );
$projection = $projection_reflection->newInstanceWithoutConstructor();
$enrich = $projection_reflection->getMethod( 'enrich_attachment_file_data' );
$enrich->setAccessible( true );

$stale                       = (object) array(
	'id'              => 118,
	'course_id'       => 63,
	'library_item_id' => 651,
	'file_version_id' => 0,
	'context'         => 'resource',
	'url'             => 'https://network.example.test/wp-json/iarf-lms/v1/courses/63/attachments/118/download?_wpnonce=expired-rest-nonce',
);
$expired_url                 = $stale->url;
$canonical_attachment_tracks = array(
	array(
		'course_id'        => 63,
		'entity_type'      => 'attachment',
		'entity_id'        => 118,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'is_default'       => true,
		'sources'          => array(
			array(
				'library_version_id' => 898,
				'readiness_status'   => 'ready',
				'is_default'         => true,
			),
		),
	),
);
$hydrated                    = $enrich->invoke(
	$projection,
	$stale,
	array(
		898 => (object) array(
			'id'                => 898,
			'original_filename' => 'canonical.pdf',
		),
	),
	63,
	$canonical_attachment_tracks
);
assert_attachment_delivery(
    ( $hydrated->download_url ?? '' ) === 'https://network.example.test/wp-json/iarf-lms/v1/courses/63/attachments/118/download',
    'resource projection must also expose a stable nonce-free download identity for browser hydration'
);
assert_attachment_delivery( array() === array_intersect_key( (array) $hydrated, array_flip( array( 'file_version_id', 'subtitle_version_id', 'media_url', 'subtitle_url' ) ) ) && 'canonical.pdf' === $hydrated->original_filename, 'canonical filename and delivery must not emit flat media aliases' );

$link = (object) [
    'id' => 119,
    'course_id' => 63,
    'library_item_id' => 0,
    'file_version_id' => 0,
    'context' => 'link',
    'url' => 'https://example.org/reference.pdf?token=ordinary-link-data',
];
$link->download_url = 'https://network.example.test/stale-download';
$link_hydrated      = $enrich->invoke( $projection, $link, array(), 63, array() );
assert_attachment_delivery( ! isset( $link_hydrated->download_url ) && ! isset( $link_hydrated->file_version_id ) && 'link' === $link_hydrated->context, 'context link must not retain an obsolete file delivery alias' );
assert_attachment_delivery(
    ( $link_hydrated->url ?? '' ) === $link->url,
    'ordinary external resource links must remain untouched'
);

foreach ( array( array(), array( array_replace( $canonical_attachment_tracks[0], array( 'readiness_status' => 'failed' ) ) ) ) as $unavailable_tracks ) {
	$unavailable = $enrich->invoke(
		$projection,
		(object) array(
			'id'                => 118,
			'library_item_id'   => 651,
			'file_version_id'   => 898,
			'original_filename' => 'stale.pdf',
			'url'               => $expired_url,
			'download_url'      => 'https://network.example.test/stale-download',
		),
		array(),
		63,
		$unavailable_tracks
	);
	assert_attachment_delivery( ! isset( $unavailable->file_version_id ) && '' === $unavailable->original_filename && empty( $unavailable->url ) && ! isset( $unavailable->download_url ), 'missing or unready canonical attachment must not restore flat delivery mirrors' );
}

$service_reflection = new ReflectionClass( IARF_Course_Service::class );
$service = $service_reflection->newInstanceWithoutConstructor();
$resolve_version = $service_reflection->getMethod( 'attachment_media_library_version_id' );
$resolve_version->setAccessible( true );
$snapshot = [
    'media_tracks' => [
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'quarantined',
            'is_default' => false,
            'sources' => [ [ 'library_version_id' => 707, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 898, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'translated_document',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 999, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'course',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 1001, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 119,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 1002, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'failed',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 1003, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 1006, 'readiness_status' => 'failed', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => false,
            'sources' => [ [ 'library_version_id' => 1004, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 1005, 'readiness_status' => 'ready', 'is_default' => false ] ],
        ],
        [
            'entity_type' => 'attachment',
            'entity_id' => 118,
            'role' => 'main',
            'readiness_status' => 'ready',
            'is_default' => true,
            'sources' => [ [ 'library_version_id' => 897, 'readiness_status' => 'ready', 'is_default' => true ] ],
        ],
    ],
];
$previous_wpdb_exists = array_key_exists( 'wpdb', $GLOBALS );
$previous_wpdb = $GLOBALS['wpdb'] ?? null;
$wpdb = new AttachmentSelectorDBTrap();
$GLOBALS['wpdb'] = $wpdb;
$rest_url_calls_before_selector = (int) ( $GLOBALS['attachment_test_rest_url_calls'] ?? 0 );
$query_arg_calls_before_selector = (int) ( $GLOBALS['attachment_test_query_arg_calls'] ?? 0 );
assert_attachment_delivery(
    IARF_LMS_Attachment_Download_Source::version_id( 118, $snapshot['media_tracks'] ) === 898,
    'the selector must keep default track/source weighting and the first equal-score result'
);
assert_attachment_delivery(
    0 === $wpdb->reads && 0 === $wpdb->writes
        && $rest_url_calls_before_selector === (int) ( $GLOBALS['attachment_test_rest_url_calls'] ?? 0 )
        && $query_arg_calls_before_selector === (int) ( $GLOBALS['attachment_test_query_arg_calls'] ?? 0 ),
    'the pure source selector must not read, write, or construct request URLs'
);
$syllabus_tracks = array(
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'dub',
		'readiness_status' => 'ready',
		'is_default'       => false,
		'sources'          => array(
			array(
				'library_version_id' => 90,
				'readiness_status'   => 'failed',
				'is_default'         => true,
			),
			array(
				'library_version_id' => 91,
				'readiness_status'   => 'ready',
				'is_default'         => false,
			),
			array(
				'library_version_id' => 92,
				'readiness_status'   => 'ready',
				'is_default'         => true,
			),
		),
	),
	array(
		'course_id'        => 64,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 301,
				'readiness_status'   => 'ready',
			),
		),
	),
	array(
		'course_id'        => 63,
		'entity_type'      => 'course',
		'entity_id'        => 119,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 302,
				'readiness_status'   => 'ready',
			),
		),
	),
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 120,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 303,
				'readiness_status'   => 'ready',
			),
		),
	),
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'subtitle',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 304,
				'readiness_status'   => 'ready',
			),
		),
	),
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'main',
		'readiness_status' => 'failed',
		'sources'          => array(
			array(
				'library_version_id' => 305,
				'readiness_status'   => 'ready',
			),
		),
	),
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'is_default'       => true,
		'sources'          => array(
			array(
				'library_version_id' => 93,
				'readiness_status'   => 'ready',
				'is_default'         => true,
			),
		),
	),
);
assert_attachment_delivery(
	91 === IARF_LMS_Syllabus_Download_Source::version_id( 63, 119, 'media', $syllabus_tracks ),
	'syllabus media selection must use the first eligible track and first eligible source in input order'
);
$subtitle_tracks = array(
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'main',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 401,
				'readiness_status'   => 'ready',
			),
		),
	),
	array(
		'course_id'        => 63,
		'entity_type'      => 'syllabus',
		'entity_id'        => 119,
		'role'             => 'subtitle',
		'readiness_status' => 'ready',
		'sources'          => array(
			array(
				'library_version_id' => 51,
				'readiness_status'   => 'failed',
			),
			array(
				'library_version_id' => 0,
				'readiness_status'   => 'ready',
			),
			array(
				'library_version_id' => 52,
				'readiness_status'   => 'ready',
			),
			array(
				'library_version_id' => 53,
				'readiness_status'   => 'ready',
			),
		),
	),
);
assert_attachment_delivery(
	52 === IARF_LMS_Syllabus_Download_Source::version_id( 63, 119, 'subtitle', $subtitle_tracks ),
	'subtitle selection must require the subtitle role and skip non-positive versions'
);
assert_attachment_delivery(
	0 === IARF_LMS_Syllabus_Download_Source::version_id( 63, 119, 'media', array() )
		&& 0 === IARF_LMS_Syllabus_Download_Source::version_id( 63, 119, 'media', array( 'malformed' => true ) ),
	'syllabus source selection must return zero for empty or malformed track lists'
);
assert_attachment_delivery(
	0 === $wpdb->reads && 0 === $wpdb->writes,
	'the pure syllabus source selector must not read or write the database'
);

if ( $previous_wpdb_exists ) $GLOBALS['wpdb'] = $previous_wpdb;
else unset( $GLOBALS['wpdb'] );
assert_attachment_delivery(
    $resolve_version->invoke( $service, 63, 118, $snapshot ) === 898,
    'attachment downloads must resolve the ready canonical typed-media Library version'
);

$canonical_target = IARF_LMS_Attachment_Download_Source::target( 898 );
assert_attachment_delivery(
    $canonical_target === [ 'route' => '/free-library/v1/downloads/version/898' ],
	'a ready typed source must route to its exact Library version'
);

assert_attachment_delivery(
    IARF_LMS_Attachment_Download_Source::is_derived_url( $stale->url, 63, 118 ) === true,
    'shared source selection must recognize its own request-scoped download URL'
);
assert_attachment_delivery(
    IARF_LMS_Attachment_Download_Source::is_derived_url( $link->url, 63, 119 ) === false,
    'shared source selection must not classify arbitrary external links as derived URLs'
);

$publication_builder_reflection = new ReflectionClass( IARF_LMS_Publication_Snapshot_Builder::class );
$publication_builder = $publication_builder_reflection->newInstanceWithoutConstructor();
$publication_is_derived = $publication_builder_reflection->getMethod( 'is_derived_attachment_download_url' );
$publication_is_derived->setAccessible( true );
assert_attachment_delivery(
    $publication_is_derived->invoke( $publication_builder, $stale->url, 63, 118 ) === true,
    'publication snapshots must identify request-scoped attachment URLs for removal'
);
echo "LMS attachment delivery URL test passed.\n";
