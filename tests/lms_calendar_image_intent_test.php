<?php

// phpcs:ignoreFile WordPress.Files.FileName.NotHyphenatedLowercase,WordPress.Files.FileName.InvalidClassFileName -- Fixed standalone acceptance path.

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$GLOBALS['calendar_image_intent_state'] = array(
	'post_types' => array(),
	'post_mimes' => array(),
	'files' => array(),
	'meta' => array(),
	'resolver_projection' => null,
	'resolver_calls' => array(),
	'wpdb_queries' => array(),
);

/** Minimal uncached database reader for the registry-owner proof. */
final class Calendar_Image_Intent_Test_WPDB {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $rows = array();
	public array $prepared_queries = array();
	public bool $throw_query = false;
	public bool $fail_query = false;

	public function prepare( string $query, ...$arguments ): string {
		$this->prepared_queries[] = array( $query, $arguments );
		$argument_index = 0;
		$prepared = preg_replace_callback(
			'/%i|%d/',
			function ( array $match ) use ( &$argument_index, $arguments ): string {
				if ( ! array_key_exists( $argument_index, $arguments ) ) {
					throw new RuntimeException( 'Missing prepared registry argument.' );
				}
				$value = $arguments[$argument_index++];
				return '%i' === $match[0] ? '`' . str_replace( '`', '``', (string) $value ) . '`' : (string) (int) $value;
			},
			$query
		);
		if ( ! is_string( $prepared ) ) {
			throw new RuntimeException( 'Registry query could not be prepared.' );
		}
		return $prepared;
	}

	public function get_results( string $query, $output = null ): array {
		$this->last_error = '';
		$GLOBALS['calendar_image_intent_state']['wpdb_queries'][] = $query;
		if ( $this->throw_query ) {
			throw new RuntimeException( 'Synthetic registry lookup failure.' );
		}
		if ( $this->fail_query ) {
			$this->last_error = 'Synthetic SQL error.';
			return array();
		}
		if ( ! preg_match( '/legacy_attachment_id\s*=\s*([0-9]+)/i', $query, $matches ) || false === strpos( $query, 'LIMIT 2' ) ) {
			throw new RuntimeException( 'Registry query did not use the bounded owner lookup.' );
		}
		$attachment_id = (int) $matches[1];
		$rows = array_values( array_filter( $this->rows, static function ( $row ) use ( $attachment_id ): bool {
			return is_array( $row ) && (int) ( $row['legacy_attachment_id'] ?? 0 ) === $attachment_id;
		} ) );
		return array_slice( $rows, 0, 2 );
	}
}

/** Test double for the public, anonymous Calendar image projection. */
final class IARF_LMS_Published_Calendar_Image_Service {
	public static function resolve_snapshot_image( array $course, array $item ) {
		$GLOBALS['calendar_image_intent_state']['resolver_calls'][] = array( $course, $item );
		return $GLOBALS['calendar_image_intent_state']['resolver_projection'];
	}
}

/** WordPress image attachment metadata stubs. */
function get_post_type( $attachment_id ) {
	return $GLOBALS['calendar_image_intent_state']['post_types'][(int) $attachment_id] ?? null;
}

function get_post_mime_type( $attachment_id ) {
	return $GLOBALS['calendar_image_intent_state']['post_mimes'][(int) $attachment_id] ?? '';
}

function get_post_meta( $attachment_id, $key, $single = false ) {
	return $GLOBALS['calendar_image_intent_state']['meta'][(int) $attachment_id][(string) $key] ?? '';
}

function get_attached_file( $attachment_id ) {
	return $GLOBALS['calendar_image_intent_state']['files'][(int) $attachment_id] ?? false;
}

function wp_upload_dir() {
	return array( 'basedir' => $GLOBALS['calendar_image_intent_state']['upload_root'], 'error' => false );
}

function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', (string) $path );
}

function calendar_image_intent_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Construct a valid one-pixel RGB PNG with deterministic content. */
function calendar_image_intent_png( int $red, int $green, int $blue ): string {
	$chunk = static function ( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
	};
	$header = pack( 'NNC5', 1, 1, 8, 2, 0, 0, 0 );
	$pixel = gzcompress( "\0" . chr( $red ) . chr( $green ) . chr( $blue ) );
	return "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', $header ) . $chunk( 'IDAT', $pixel ) . $chunk( 'IEND', '' );
}

/** Assign an ordinary native attachment to a real temporary PNG. */
function calendar_image_intent_set_native( int $attachment_id, string $path ): void {
	$GLOBALS['calendar_image_intent_state']['post_types'][$attachment_id] = 'attachment';
	$GLOBALS['calendar_image_intent_state']['post_mimes'][$attachment_id] = 'image/png';
	$GLOBALS['calendar_image_intent_state']['files'][$attachment_id] = $path;
	$GLOBALS['calendar_image_intent_state']['meta'][$attachment_id] = array( '_wp_attached_file' => basename( $path ) );
}

/** Safe Calendar helper dependencies for exercising the real payload builder. */
final class IARF_LMS_Contributor_Service {
	public function get_for_course( $course_id ) { return array(); }
	public function get_for_syllabus_ids( $course_id, $syllabus_ids ) { return array(); }
	public function calendar_snapshot( $course_id, $syllabus_id ) { return array(); }
}

final class IARF_LMS_Permalink_Service {
	public static function course_url( $course, $view = null, $item = null ): string {
		return 'https://network.example/course/' . (int) $course->id;
	}
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

$test_root = sys_get_temp_dir() . '/calendar-image-intent-' . bin2hex( random_bytes( 6 ) );
if ( ! mkdir( $test_root, 0700, true ) ) {
	throw new RuntimeException( 'Could not create the temporary image fixture directory.' );
}
$GLOBALS['calendar_image_intent_state']['upload_root'] = $test_root;
$GLOBALS['wpdb'] = new Calendar_Image_Intent_Test_WPDB();

if ( ! function_exists( 'get_option' ) ) {
	/** Course publication settings are unset in this test, so each read returns its default. */
	function get_option( $key, $default = false ) {
		return $default;
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-calendar-image-intent.php';
require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-course-publication-integration-service.php';

$png_one = calendar_image_intent_png( 10, 20, 30 );
$png_two = calendar_image_intent_png( 90, 80, 70 );
$native_item_path = $test_root . '/native-item.png';
$native_course_path = $test_root . '/native-course.png';
$fallback_path = $test_root . '/native-fallback.png';
file_put_contents( $native_item_path, $png_one );
file_put_contents( $native_course_path, $png_two );
file_put_contents( $fallback_path, $png_one );
calendar_image_intent_set_native( 101, $native_item_path );
calendar_image_intent_set_native( 102, $native_course_path );
calendar_image_intent_set_native( 103, $fallback_path );
calendar_image_intent_set_native( 104, $fallback_path );

// Root-only snapshot map, and no accidental use of independent catalogue art.
$catalogue_only = IARF_LMS_Calendar_Image_Intent::snapshot(
	array( 'catalogue_image_attachment_id' => 101 ),
	array(
		array( 'id' => 11, 'parent_id' => 0 ),
		array( 'id' => 12, 'parent_id' => 11, 'image_attachment_id' => 101 ),
	)
);
calendar_image_intent_assert( array() === $catalogue_only, 'Catalogue artwork or child-session artwork entered the Calendar intent map.' );
calendar_image_intent_assert( array() === $GLOBALS['wpdb']->prepared_queries, 'Native resolution queried the Network registry when its class was absent.' );

// An item-level native image wins over the course image; source bytes affect identity.
$course = array( 'id' => 55, 'image_attachment_id' => 102, 'image_url' => '' );
$item = array( 'id' => 11, 'parent_id' => 0, 'image_attachment_id' => 101, 'image_url' => '' );
$frozen = IARF_LMS_Calendar_Image_Intent::snapshot( $course, array( $item ) );
$item_identity_one = 'native:101:' . hash( 'sha256', $png_one );
calendar_image_intent_assert( array( 11 => $item_identity_one ) === $frozen, 'The item image did not override the course cover in the immutable intent map.' );
file_put_contents( $native_item_path, $png_two );
$item_identity_two = IARF_LMS_Calendar_Image_Intent::for_item( $course, $item );
calendar_image_intent_assert( 'native:101:' . hash( 'sha256', $png_two ) === $item_identity_two && $item_identity_one !== $item_identity_two, 'Replacing bytes at the same native attachment ID did not change source identity.' );
calendar_image_intent_assert( $item_identity_one === IARF_LMS_Calendar_Image_Intent::for_item( $course, $item, array( 'calendar_image_intents' => $frozen ) ), 'A new frozen snapshot read current media instead of its stored identity.' );

// Unsupported native item art can fall back to a valid course cover.
$GLOBALS['calendar_image_intent_state']['post_types'][201] = 'attachment';
$GLOBALS['calendar_image_intent_state']['post_mimes'][201] = 'image/gif';
$GLOBALS['calendar_image_intent_state']['files'][201] = $fallback_path;
$fallback = IARF_LMS_Calendar_Image_Intent::for_item(
	array( 'image_attachment_id' => 103 ),
	array( 'id' => 12, 'image_attachment_id' => 201 )
);
calendar_image_intent_assert( 'native:103:' . hash( 'sha256', $png_one ) === $fallback, 'An unsupported item image did not fall back to the course cover.' );

// Protected and symlinked native files are not frozen as public image sources.
$GLOBALS['calendar_image_intent_state']['meta'][104]['_iarf_cal_protected_media'] = array( 'public_removed' => true );
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 13, 'image_attachment_id' => 104 ) ), 'An actively protected native source was accepted.' );
$outside_path = $test_root . '-outside.png';
file_put_contents( $outside_path, $png_one );
$symlink_path = $test_root . '/linked.png';
if ( function_exists( 'symlink' ) && @symlink( $outside_path, $symlink_path ) ) {
	calendar_image_intent_set_native( 105, $symlink_path );
	calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 14, 'image_attachment_id' => 105 ) ), 'A symlinked native file was accepted.' );
	unlink( $symlink_path );
}
unlink( $outside_path );

// Legacy URLs are passed only through the public projection and never stored raw.
$legacy_secret = 'https://media.example/image.png?viewer=secret-token';
$GLOBALS['calendar_image_intent_state']['resolver_projection'] = array(
	'image_id' => 0,
	'image_url' => 'https://media.example/public-image.png',
	'image_identity' => 'native:106:' . hash( 'sha256', $png_one ),
);
$legacy_identity = IARF_LMS_Calendar_Image_Intent::for_item(
	array( 'image_url' => '' ),
	array( 'id' => 15, 'image_url' => $legacy_secret )
);
$legacy_call = end( $GLOBALS['calendar_image_intent_state']['resolver_calls'] );
calendar_image_intent_assert( 'native:106:' . hash( 'sha256', $png_one ) === $legacy_identity, 'A safe public legacy projection identity was not retained.' );
calendar_image_intent_assert( ! str_contains( $legacy_identity, 'secret-token' ) && is_array( $legacy_call ) && $legacy_secret === ( $legacy_call[1]['image_url'] ?? null ), 'The legacy URL bypassed the public resolver or leaked into its stored identity.' );
$GLOBALS['calendar_image_intent_state']['resolver_projection'] = array(
	'image_id' => 0,
	'image_url' => 'https://media.example/wp-content/uploads/free-library/items/512_cover_fri/cover.jpg',
	'image_identity' => 'library-cover:' . hash( 'sha256', $png_one ),
);
calendar_image_intent_assert( 'library-cover:' . hash( 'sha256', $png_one ) === IARF_LMS_Calendar_Image_Intent::for_item( array( 'image_url' => 'https://media.example/wp-content/uploads/free-library/items/512_cover_fri/cover.jpg' ), array( 'id' => 17 ) ), 'A public Library cover identity was not retained.' );
$GLOBALS['calendar_image_intent_state']['resolver_projection']['image_identity'] = 'library-cover:https://media.example/cover.jpg';
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array( 'image_url' => 'https://media.example/cover.jpg' ), array( 'id' => 18 ) ), 'A Library identity carrying a URL was stored.' );
$GLOBALS['calendar_image_intent_state']['resolver_projection'] = null;
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 16, 'image_url' => $legacy_secret ) ), 'An unresolved legacy URL was stored directly.' );

// A valid stored map wins; malformed-present data fails closed instead of deriving draft/current state.
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( $course, $item, array( 'calendar_image_intents' => 'malformed' ) ), 'A malformed present intent map triggered a fallback.' );
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( $course, $item, array( 'calendar_image_intents' => array( '11' => 'https://secret.example/?token=x' ) ) ), 'A malformed stored identity was accepted.' );

// Enable the registry class only after native-only checks to exercise its uncached, bounded lookup path.
final class Calendar_Image_Intent_Test_Registry {}
class_alias( Calendar_Image_Intent_Test_Registry::class, 'IARF_Media_Registry' );

$network_attachment_id = 401;
$network_row = array(
	'id' => 77,
	'uuid' => '11223344-5566-7788-99aa-bbccddeeff00',
	'legacy_attachment_id' => $network_attachment_id,
	'source_generation' => 7,
	'checksum_sha256' => str_repeat( 'a', 64 ),
	'state' => 'ready',
	'reference_visibility' => 'private',
);
$GLOBALS['wpdb']->rows = array( $network_row );
$GLOBALS['calendar_image_intent_state']['meta'][$network_attachment_id] = array( '_iarf_app_media' => true );
$network_identity = IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 17, 'image_attachment_id' => $network_attachment_id ) );
calendar_image_intent_assert( 'network:11223344-5566-7788-99aa-bbccddeeff00:7:' . str_repeat( 'a', 64 ) === $network_identity, 'A private current Network reference did not use its source identity.' );
$last_registry_query = end( $GLOBALS['calendar_image_intent_state']['wpdb_queries'] );
$last_prepared_registry_query = end( $GLOBALS['wpdb']->prepared_queries );
calendar_image_intent_assert( is_string( $last_registry_query ) && str_contains( $last_registry_query, 'LIMIT 2' ) && is_array( $last_prepared_registry_query ) && false !== strpos( $last_prepared_registry_query[0], '%i' ), 'The registry owner proof was not a prepared, bounded uncached read.' );
$GLOBALS['wpdb']->rows[0]['source_generation'] = 8;
$GLOBALS['wpdb']->rows[0]['checksum_sha256'] = str_repeat( 'b', 64 );
$network_identity_changed = IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 17, 'image_attachment_id' => $network_attachment_id ) );
calendar_image_intent_assert( 'network:11223344-5566-7788-99aa-bbccddeeff00:8:' . str_repeat( 'b', 64 ) === $network_identity_changed && $network_identity !== $network_identity_changed, 'Network source-generation or checksum replacement was not captured.' );

// Duplicate ownership and database failure must never reinterpret a Network attachment as native.
$GLOBALS['wpdb']->rows[] = array_merge( $GLOBALS['wpdb']->rows[0], array( 'id' => 78 ) );
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 18, 'image_attachment_id' => $network_attachment_id ) ), 'Ambiguous registry ownership fell through to native identity.' );
$GLOBALS['wpdb']->rows = array( $network_row );
$GLOBALS['wpdb']->throw_query = true;
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 19, 'image_attachment_id' => $network_attachment_id ) ), 'A thrown registry read fell through to native identity.' );
$GLOBALS['wpdb']->throw_query = false;
$GLOBALS['wpdb']->fail_query = true;
calendar_image_intent_assert( '' === IARF_LMS_Calendar_Image_Intent::for_item( array(), array( 'id' => 20, 'image_attachment_id' => $network_attachment_id ) ), 'An SQL registry error fell through to native identity.' );
$GLOBALS['wpdb']->fail_query = false;

// Exercise the production Calendar payload builder with candidate-only inputs.
$integration = new IARF_LMS_Course_Publication_Integration_Service( static function () { return null; } );
$payload_method = new ReflectionMethod( IARF_LMS_Course_Publication_Integration_Service::class, 'calendar_payload_from_snapshot' );
$payload_method->setAccessible( true );
$course_array = array(
	'id' => 55,
	'title' => 'Course title',
	'timezone' => 'UTC',
	'type' => 'course',
	'requires_enrollment' => 0,
	'image_attachment_id' => 102,
	'image_url' => '',
);
$item_array = array(
	'id' => 21,
	'parent_id' => 0,
	'title' => 'Session title',
	'description' => 'Session description',
	'start_date' => '2026-10-21 10:00:00',
	'duration_minutes' => 45,
	'image_attachment_id' => 101,
	'image_url' => '',
);
$candidate = array(
	'course' => $course_array,
	'syllabus' => array( $item_array ),
	'calendar_image_intents' => array( '21' => $item_identity_one ),
	'course_relationships' => array( 'contributors' => array(), 'organisers' => array() ),
	'syllabus_relationships' => array(),
);
$GLOBALS['calendar_image_intent_state']['resolver_projection'] = array(
	'image_id' => 101,
	'image_url' => 'https://media.example/native.png',
	'image_identity' => $item_identity_one,
);
$query_count_before_payload = count( $GLOBALS['calendar_image_intent_state']['wpdb_queries'] );
$native_payload = $payload_method->invoke( $integration, (object) $course_array, (object) $item_array, array(), $candidate );
calendar_image_intent_assert( 101 === ( $native_payload['image_id'] ?? null ) && '' === ( $native_payload['image_url'] ?? null ), 'Native Calendar image did not use image_id and clear its URL.' );
calendar_image_intent_assert( ! array_key_exists( 'calendar_image_intent', $native_payload ) && $query_count_before_payload === count( $GLOBALS['calendar_image_intent_state']['wpdb_queries'] ), 'Calendar received internal identity data or the payload builder read draft/working state.' );

$GLOBALS['calendar_image_intent_state']['resolver_projection'] = array(
	'image_id' => 0,
	'image_url' => 'https://media.example/public/anonymous-image.webp',
	'image_identity' => $network_identity_changed,
);
$managed_payload = $payload_method->invoke( $integration, (object) $course_array, (object) $item_array, array(), $candidate );
calendar_image_intent_assert( 0 === ( $managed_payload['image_id'] ?? null ) && 'https://media.example/public/anonymous-image.webp' === ( $managed_payload['image_url'] ?? null ), 'Managed Calendar image did not use the anonymous URL and clear its native ID.' );

$GLOBALS['calendar_image_intent_state']['resolver_projection'] = array( 'image_id' => 0, 'image_url' => '', 'image_identity' => '' );
$blank_payload = $payload_method->invoke( $integration, (object) $course_array, (object) $item_array, array(), $candidate );
calendar_image_intent_assert( 0 === ( $blank_payload['image_id'] ?? null ) && '' === ( $blank_payload['image_url'] ?? null ), 'The blank Calendar image projection did not clear both fields.' );

// Identity changes revise source_revision without adding an identity field to Calendar.
$GLOBALS['calendar_image_intent_state']['resolver_projection'] = array( 'image_id' => 0, 'image_url' => '', 'image_identity' => '' );
$second_candidate = $candidate;
$second_candidate['calendar_image_intents']['21'] = $network_identity_changed;
$first_revision_payload = $payload_method->invoke( $integration, (object) $course_array, (object) $item_array, array(), $candidate );
$second_revision_payload = $payload_method->invoke( $integration, (object) $course_array, (object) $item_array, array(), $second_candidate );
calendar_image_intent_assert( $first_revision_payload['source_revision'] !== $second_revision_payload['source_revision'], 'A changed frozen image source did not change Calendar source_revision.' );
calendar_image_intent_assert( ! array_key_exists( 'calendar_image_intent', $first_revision_payload ) && ! array_key_exists( 'calendar_image_intent', $second_revision_payload ), 'The internal source identity was sent as a Calendar payload field.' );

foreach ( array( $native_item_path, $native_course_path, $fallback_path ) as $path ) {
	if ( is_file( $path ) ) {
		unlink( $path );
	}
}
rmdir( $test_root );

echo "LMS Calendar image intent tests passed.\n";
