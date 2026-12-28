<?php
// phpcs:ignoreFile WordPress.Files.FileName.NotHyphenatedLowercase, WordPress.Files.FileName.InvalidClassFileName -- Standalone regression fixtures follow the repository's fixed underscore test entry names.
// phpcs:ignoreFile Universal.Files.SeparateFunctionsFromOO.Mixed, Generic.Files.OneObjectStructurePerFile.MultipleFound -- This inert fixture supplies WordPress shims and isolated reader spies in one independently executable file.
/**
 * Canonical media response ownership across text canary and authorization states.
 *
 * @package IARF_Network
 */

declare( strict_types=1 );

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

/** Standalone error value used by the real enrichment method. */
final class WP_Error {}

/** Identify the isolated WordPress error value.
 *
 * @param mixed $value Fixture result.
 * @return bool Whether the value is an error.
 */
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

/** Read only the explicitly seeded fixture options.
 *
 * @param string $name Option name.
 * @param mixed  $default_value Default value.
 * @return mixed Seeded option.
 */
function get_option( $name, $default_value = false ) {
	return $GLOBALS['canonical_media_options'][ $name ] ?? $default_value;
}

/** Normalize keys used by the real coverage code.
 *
 * @param mixed $value Fixture key.
 * @return string Sanitized key.
 */
function sanitize_key( $value ): string {
	return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
}

/** Supply the passive text-presence helper.
 *
 * @param mixed $value Text input.
 * @return string Plain text.
 */
function wp_strip_all_tags( $value ): string {
	return preg_replace( '/<[^>]*>/', '', (string) $value );
}

/**
 * Escape the standalone fixture result.
 *
 * @param mixed $value Fixture output.
 * @return string Escaped output.
 */
function esc_html( $value ): string {
	return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

/** Refuse every accidental live database query or write. */
final class IARF_Canonical_Media_Response_Test_DB {
	/**
	 * Table prefix.
	 *
	 * @var string
	 */
	public string $prefix = 'wp_';
	/**
	 * Attempted operations.
	 *
	 * @var array
	 */
	public array $calls = array();

	/**
	 * Capture and refuse an unexpected database operation.
	 *
	 * @param string $method Database method.
	 * @param array  $arguments Supplied arguments.
	 * @return void
	 * @throws RuntimeException For any unexpected database operation.
	 */
	public function __call( string $method, array $arguments ): void {
		$this->calls[] = array( $method, $arguments );
		throw new RuntimeException( 'Unexpected database operation in canonical media response.' );
	}
}

require_once dirname( __DIR__ ) . '/wp-content/plugins/iarf-network/inc/lms/services/class-localization-service.php';

/** Replace only mutable readers; execute the real enrichment and coverage code. */
final class IARF_Canonical_Media_Response_Test_Service extends IARF_LMS_Localization_Service {
	/**
	 * Current working media result.
	 *
	 * @var mixed
	 */
	public $working_tracks = array();
	/**
	 * Media reader calls.
	 *
	 * @var array
	 */
	public array $media_calls = array();
	/**
	 * Language reader calls.
	 *
	 * @var array
	 */
	public array $language_calls = array();
	/**
	 * Selected working media received by language coverage.
	 *
	 * @var array|null
	 */
	public ?array $last_language_media = null;
	/**
	 * Localization reader calls.
	 *
	 * @var array
	 */
	public array $localization_calls = array();

	/**
	 * Return the configured current media result.
	 *
	 * @param int  $course_id Course ID.
	 * @param bool $include_working Working read flag.
	 * @return mixed Fixture media result.
	 */
	public function get_media_tracks( $course_id, $include_working = false ) {
		$this->media_calls[] = array( $course_id, $include_working );
		return $this->working_tracks;
	}

	/**
	 * Record mutable language discovery without database I/O.
	 *
	 * @param int  $course_id Course ID.
	 * @param bool $include_working Working read flag.
	 * @param array|null $prefetched_media_tracks Selected media handed to coverage.
	 * @return array Source language.
	 */
	public function get_course_languages( $course_id, $include_working = false, ?array $prefetched_media_tracks = null ) {
		$this->language_calls[] = array( $course_id, $include_working );
		$this->last_language_media = $prefetched_media_tracks;
		return array(
			array(
				'language' => 'en',
				'source'   => true,
			),
		);
	}

	/**
	 * Record mutable localization discovery without database I/O.
	 *
	 * @param int   $course_id Course ID.
	 * @param array $filters Localization filters.
	 * @param bool  $include_working Working read flag.
	 * @return array Empty working localizations.
	 */
	public function get_localizations( $course_id, $filters = array(), $include_working = false ) {
		$this->localization_calls[] = array( $course_id, $filters, $include_working );
		return array();
	}
}

/**
 * Assert an observable response invariant.
 *
 * @param bool   $condition Verified condition.
 * @param string $message Failure description.
 * @return void
 * @throws RuntimeException When an observable invariant fails.
 */
function assert_canonical_media_response( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
	++$GLOBALS['canonical_media_assertions'];
}

/**
 * Build a source-text response with immutable media and stale flat aliases.
 *
 * @param array $tracks Prefetched canonical media.
 * @return object Course response.
 */
function canonical_media_response_course( array $tracks ): object {
	return (object) array(
		'id'                            => 7,
		'title'                         => 'Source title',
		'description'                   => 'Source description',
		'source_language'               => 'en',
		'capabilities'                  => array( 'can_view_content' => true ),
		'syllabus'                      => array(
			(object) array(
				'id'                  => 11,
				'title'               => 'Source session',
				'description'         => 'Source session description',
				'youtube_id'          => 'stale-youtube',
				'file_version_id'     => 91,
				'gdrive_file_id'      => 'stale-drive',
				'subtitle_version_id' => 92,
				'subtitle_language'   => 'de',
				'media_url'           => 'https://example.invalid/stale',
			),
		),
		'_iarf_published_languages'     => array(
			array(
				'language' => 'en',
				'source'   => true,
			),
		),
		'_iarf_published_localizations' => array(
			array(
				'entity_type' => 'course',
				'entity_id'   => 7,
				'language'    => 'de',
				'status'      => 'published',
				'title'       => 'Translated title',
				'description' => 'Translated description',
			),
		),
		'_iarf_published_syllabus'      => array(
			array(
				'id'          => 11,
				'title'       => 'Source session',
				'description' => 'Source session description',
			),
		),
		'_iarf_published_media_tracks'  => $tracks,
	);
}

/**
 * Assert public media never reaches mutable readers or database I/O.
 *
 * @param IARF_Canonical_Media_Response_Test_Service $service Real method harness.
 * @return void
 */
function assert_canonical_media_public_ownership( IARF_Canonical_Media_Response_Test_Service $service ): void {
	assert_canonical_media_response( array() === $service->media_calls, 'Public response consulted mutable media.' );
	assert_canonical_media_response( array() === $service->language_calls, 'Public response fell back to live language/media coverage.' );
	assert_canonical_media_response( array() === $service->localization_calls, 'Public response consulted mutable localizations.' );
	assert_canonical_media_response( array() === $GLOBALS['wpdb']->calls, 'Response performed database I/O.' );
}

$GLOBALS['canonical_media_assertions'] = 0;
// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standalone fixture injects a rejecting database spy; WordPress is not loaded.
$GLOBALS['wpdb']                       = new IARF_Canonical_Media_Response_Test_DB();
$fixture_tracks                        = array();
foreach ( array( array( 'main', 'en', '' ), array( 'dub', 'de', 'separate_video' ) ) as $index => $identity ) {
	$fixture_tracks[] = array(
		'id'               => 20 + $index,
		'course_id'        => 7,
		'entity_type'      => 'syllabus',
		'entity_id'        => 11,
		'role'             => $identity[0],
		'language_code'    => $identity[1],
		'dub_mode'         => $identity[2],
		'timeline_group'   => 'original',
		'readiness_status' => 'ready',
		'is_default'       => true,
		'sources'          => array(
			array(
				'library_version_id' => 101 + $index,
				'provider'           => 'library',
				'readiness_status'   => 'ready',
				'is_default'         => true,
			),
		),
	);
}

foreach ( array( '0', '1' ) as $canary_enabled ) {
	$GLOBALS['canonical_media_options'] = array( 'iarf_lms_localized_public_reads_enabled' => $canary_enabled );
	$service                            = new IARF_Canonical_Media_Response_Test_Service();
	$response                           = $service->enrich_course_response( canonical_media_response_course( $fixture_tracks ), 'en' );
	assert_canonical_media_response( $fixture_tracks === $response->media_tracks, 'Text canary discarded or changed published canonical tracks.' );
	assert_canonical_media_response( 'Source title' === $response->title && 'en' === $response->resolved_language && array() === $response->localizations, 'Source-language text selection changed.' );
	assert_canonical_media_public_ownership( $service );
	$overview                                   = canonical_media_response_course( $fixture_tracks );
	$overview->capabilities['can_view_content'] = false;
	$response                                   = $service->enrich_course_response( $overview, 'en' );
	assert_canonical_media_response( array() === $response->media_tracks, 'Overview-only response exposed injected published tracks.' );
	assert_canonical_media_public_ownership( $service );
}

$GLOBALS['canonical_media_options'] = array( 'iarf_lms_localized_public_reads_enabled' => '0' );
$service                            = new IARF_Canonical_Media_Response_Test_Service();
$response                           = $service->enrich_course_response( canonical_media_response_course( $fixture_tracks ), 'de' );
assert_canonical_media_response( 'en' === $response->requested_language && 'en' === $response->resolved_language && 'Source title' === $response->title && array() === $response->localizations, 'Disabled text canary applied translated text.' );
assert_canonical_media_response( $fixture_tracks === $response->media_tracks && ! isset( $response->_iarf_published_media_tracks ), 'Disabled text canary lost media or leaked internal prefetched fields.' );
assert_canonical_media_public_ownership( $service );

foreach ( array( '0', '1' ) as $canary_enabled ) {
	$GLOBALS['canonical_media_options'] = array( 'iarf_lms_localized_public_reads_enabled' => $canary_enabled );
	foreach ( array( null, false, 'malformed', new WP_Error(), (object) array( 'invalid' => true ) ) as $invalid_tracks ) {
		$course                               = canonical_media_response_course( $fixture_tracks );
		$course->_iarf_published_media_tracks = $invalid_tracks;
		$service                              = new IARF_Canonical_Media_Response_Test_Service();
		$response                             = $service->enrich_course_response( $course, 'en' );
		assert_canonical_media_response( array() === $response->media_tracks, 'Malformed public snapshot tracks became canonical media.' );
		assert_canonical_media_public_ownership( $service );
	}
	$course = canonical_media_response_course( array() );
	unset( $course->_iarf_published_media_tracks );
	$service  = new IARF_Canonical_Media_Response_Test_Service();
	$response = $service->enrich_course_response( $course, 'en' );
	assert_canonical_media_response( array() === $response->media_tracks, 'Legacy-only fields manufactured canonical media in localization.' );
	assert_canonical_media_public_ownership( $service );
}

$GLOBALS['canonical_media_options'] = array( 'iarf_lms_localized_public_reads_enabled' => '1' );
foreach ( array( null, 'malformed', new WP_Error() ) as $invalid_languages ) {
	$course                            = canonical_media_response_course( $fixture_tracks );
	$course->_iarf_published_languages = $invalid_languages;
	unset( $course->_iarf_published_localizations, $course->_iarf_published_syllabus );
	$service  = new IARF_Canonical_Media_Response_Test_Service();
	$response = $service->enrich_course_response( $course, 'en' );
	assert_canonical_media_response( array() === $response->available_languages && $fixture_tracks === $response->media_tracks, 'Missing public language metadata restored live coverage or hid canonical media.' );
	assert_canonical_media_public_ownership( $service );
}
foreach ( array( null, 'malformed', new WP_Error() ) as $invalid_ancillary ) {
	$course                                = canonical_media_response_course( $fixture_tracks );
	$course->_iarf_published_localizations = $invalid_ancillary;
	$course->_iarf_published_syllabus      = $invalid_ancillary;
	$service                               = new IARF_Canonical_Media_Response_Test_Service();
	$response                              = $service->enrich_course_response( $course, 'en' );
	assert_canonical_media_response( $fixture_tracks === $response->media_tracks, 'Missing public coverage inputs hid immutable media.' );
	assert_canonical_media_public_ownership( $service );
}

$service                 = new IARF_Canonical_Media_Response_Test_Service();
$service->working_tracks = array( array( 'id' => 999 ) );
$course                  = canonical_media_response_course( $fixture_tracks );
$response                = $service->enrich_course_response( $course, 'en', true );
assert_canonical_media_response( $fixture_tracks === $response->media_tracks && array() === $service->media_calls, 'Authorized working response ignored a prefetched snapshot.' );

foreach ( array( $fixture_tracks, new WP_Error(), false, 'malformed', (object) array() ) as $working_tracks ) {
	$service                 = new IARF_Canonical_Media_Response_Test_Service();
	$service->working_tracks = $working_tracks;
	$course                  = canonical_media_response_course( array() );
	unset( $course->_iarf_published_media_tracks );
	$response = $service->enrich_course_response( $course, 'en', true );
	assert_canonical_media_response( array( array( 7, true ) ) === $service->media_calls, 'Authorized working media was read more than once or with a public flag.' );
	assert_canonical_media_response( ( is_array( $working_tracks ) ? $working_tracks : array() ) === $response->media_tracks, 'Working media error was not normalized fail closed.' );
}
$service                 = new IARF_Canonical_Media_Response_Test_Service();
$service->working_tracks = $fixture_tracks;
$course                  = canonical_media_response_course( array() );
unset( $course->_iarf_published_languages, $course->_iarf_published_localizations, $course->_iarf_published_syllabus, $course->_iarf_published_media_tracks );
$response = $service->enrich_course_response( $course, 'en', true );
assert_canonical_media_response( $fixture_tracks === $response->media_tracks && array( array( 7, true ) ) === $service->media_calls && array( array( 7, true ) ) === $service->language_calls, 'Working null/live language coverage behavior or single media read changed.' );
assert_canonical_media_response( array( array( 7, array(), true ) ) === $service->localization_calls, 'Working localization fallback changed.' );
assert_canonical_media_response( $fixture_tracks === $service->last_language_media, 'Working language coverage did not receive selected media.' );

$service = new IARF_Canonical_Media_Response_Test_Service();
$course  = canonical_media_response_course( $fixture_tracks );
unset( $course->_iarf_published_languages, $course->_iarf_published_localizations, $course->_iarf_published_syllabus );
$response = $service->enrich_course_response( $course, 'en' );
assert_canonical_media_response( array() === $response->available_languages && $fixture_tracks === $response->media_tracks, 'Absent public language property restored live coverage.' );
assert_canonical_media_public_ownership( $service );

foreach ( array( $fixture_tracks, array(), null, false, 'malformed', new WP_Error() ) as $working_prefetch ) {
	$service = new IARF_Canonical_Media_Response_Test_Service();
	$course  = canonical_media_response_course( array() );
	unset( $course->_iarf_published_media_tracks );
	$course->_iarf_working_media_tracks = $working_prefetch;
	$response = $service->enrich_course_response( $course, 'en', true );
	assert_canonical_media_response( ( is_array( $working_prefetch ) ? $working_prefetch : array() ) === $response->media_tracks && array() === $service->media_calls, 'Present working prefetch retried or changed its canonical input.' );
	assert_canonical_media_response( ! property_exists( $response, '_iarf_working_media_tracks' ), 'Working response leaked private media prefetch.' );
}
foreach ( array( '0', '1' ) as $canary_enabled ) {
	$GLOBALS['canonical_media_options'] = array( 'iarf_lms_localized_public_reads_enabled' => $canary_enabled );
	$service = new IARF_Canonical_Media_Response_Test_Service();
	$course  = canonical_media_response_course( array() );
	unset( $course->_iarf_published_media_tracks );
	$course->_iarf_working_media_tracks = $fixture_tracks;
	$response = $service->enrich_course_response( $course, 'en' );
	assert_canonical_media_response( array() === $response->media_tracks && ! property_exists( $response, '_iarf_working_media_tracks' ), 'Public response consumed or leaked working prefetch.' );
	assert_canonical_media_public_ownership( $service );
}
$service = new IARF_Canonical_Media_Response_Test_Service();
$course  = canonical_media_response_course( $fixture_tracks );
$course->_iarf_working_media_tracks = array( array( 'id' => 999 ) );
$response = $service->enrich_course_response( $course, 'en', true );
assert_canonical_media_response( $fixture_tracks === $response->media_tracks && array() === $service->media_calls && ! property_exists( $response, '_iarf_working_media_tracks' ), 'Working cache displaced immutable snapshot preference or leaked.' );

assert_canonical_media_response( array() === $GLOBALS['wpdb']->calls, 'Canonical enrichment performed database reads/writes.' );
echo esc_html( 'Canonical media response tests passed (' . $GLOBALS['canonical_media_assertions'] . " assertions).\n" );
